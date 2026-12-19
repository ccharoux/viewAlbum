// app.js - viewAlbum public viewer logic. ESM module.
import PhotoSwipeLightbox from 'https://cdn.jsdelivr.net/npm/photoswipe@5.4.4/dist/photoswipe-lightbox.esm.min.js';
import PhotoSwipe from 'https://cdn.jsdelivr.net/npm/photoswipe@5.4.4/dist/photoswipe.esm.min.js';

const API = 'api.php?action=';
const $ = (sel) => document.querySelector(sel);
const $$ = (sel) => Array.from(document.querySelectorAll(sel));

let info = null;
let friseItems = [];
// Taille des miniatures pour la grille album (S=120 / M=240 / L=360). Defaut M.
// Layout utilisateur pour la grille album : surcharge l'opts.layout admin.
// Persiste en localStorage. null = utiliser le defaut admin de l'album.
let albumLayout = (() => {
  const v = localStorage.getItem('album.layout');
  return ['masonry', 'justified', 'square'].includes(v) ? v : null;
})();
let albumSize = (() => {
  const v = parseInt(localStorage.getItem('album.size') || '240', 10);
  return [120, 240, 360].includes(v) ? v : 240;
})();
// Tri utilisateur (ASC/DESC). '' = utilise le tri par defaut de l'album.
// Honore uniquement si opts.user_sort est ON. Persiste entre rechargements.
let userSort = (() => {
  const v = (localStorage.getItem('user.sort') || '').toUpperCase();
  return (v === 'ASC' || v === 'DESC') ? v : '';
})();
let friseDisplay = [];  // items effectivement rendus (apr?s d?dup ?ventuelle)

// ?tat du filtre (global, partag? entre album et frise).
const filterState = {
  dateFrom: '',  // 'YYYY-MM-DD'
  dateTo: '',
  noDate: false,
  noGps: false,   // fichiers sans coordonnees GPS uniquement
  // Du/Au portent sur la date d'ajout dans la base (repli mtime) au lieu de
  // la date EXIF : sert a lister les photos ajoutees recemment.
  // N'inclut que les photos modifiees apres leur ajout dans la base
  // (updated > added) : les simples nouveaux fichiers sont exclus.
  byUpdate: false,
  kw: new Set(),
  kwMode: 'or',  // 'or' | 'and'
  // Types de fichiers : par defaut tout est inclus. Le filtre est "actif"
  // (= contribue a filterIsActive) seulement quand au moins un type est decoche.
  // 4 categories disjointes : img (image fixe), anim (GIF anime), vid (video),
  // doc (PDF et autres documents).
  typeImg:  true,
  typeAnim: true,
  typeVid:  true,
  typeDoc:  true,
};
let treeData = null;
let currentDir = null;
let currentItems = [];
let currentHasCover = false;
let lightbox = null;

// Demarrage rapide : info et tree sont lances DES le chargement du module, en
// parallele (avant : info, puis tree en serie, une fois le DOM pret). Pas de
// tree en mode collection (page d'accueil sans arbre : inutile de parcourir
// albums/ cote serveur).
const _bootInfo = api('info');
const _bootTree = (window.VA && window.VA.collection) ? null : api('tree');
if (_bootTree) _bootTree.catch(() => {});  // erreur geree au await

// Cache local du tiroir (arbre), par groupe (+ admin) : au lancement on
// affiche tout de suite l'arbre de la visite precedente, puis on le remplace
// par l'arbre frais des qu'il arrive (s'il a change).
const _treeCacheKey = 'va.tree.' + ((window.VA && window.VA.group) || '')
                    + ((window.VA && window.VA.admin) ? '.a' : '');
function treeCacheLoad() {
  try { const s = localStorage.getItem(_treeCacheKey); return s ? JSON.parse(s) : null; }
  catch (_e) { return null; }
}
function treeCacheSave(tree) {
  try { localStorage.setItem(_treeCacheKey, JSON.stringify(tree)); } catch (_e) {}
}

document.addEventListener('DOMContentLoaded', async () => {
  // Si l'URL ne contient pas ?p=... mais que la session est authentifiee
  // (sharePass connu cote PHP), on injecte p= dans la barre d'URL via
  // replaceState pour que tout lien copie/partage soit auto-suffisant.
  ensurePassInUrl();
  $('#btn-menu').addEventListener('click', () => $('#sidebar').classList.toggle('open'));
  window.addEventListener('hashchange', () => {
    if (!$('#frise-overlay').hidden) closeTimeline();
    handleHash();
  });
  $('#btn-admin-lock').addEventListener('click', toggleAdminLock);
  $('#btn-edit-mode').addEventListener('click', toggleEditMode);
  // Filtre actif (dates / mots-cles / types, cf. shareFilterIsActive) : on
  // partage la selection affichee via share.php ; sinon, lien vers l'album.
  $('#btn-share').addEventListener('click', () => {
    if (shareFilterIsActive()) shareSelection(_gridShown, $('#album-title').textContent);
    else shareUrl(buildShareGroupURL());
  });
  { const be = $('#btn-exit'); if (be) be.addEventListener('click', onExitClick); }
  $('#btn-map').addEventListener('click', () => openMap(null));  // null = scope album
  $('#map-close').addEventListener('click', closeMap);
  $('#map-select-toggle').addEventListener('click', toggleMapSelectMode);
  $('#map-view-frise').addEventListener('click', openFriseFromMapSelection);
  $('#album-title').addEventListener('click', onTitleClick);
  $('#btn-filter').addEventListener('click', toggleFilterPanel);
  setupFilterPanelDrag();
  $('#filter-close').addEventListener('click', () => $('#filter-panel').hidden = true);
  $('#filter-clear').addEventListener('click', clearFilter);
  // Du/Au : la saisie ne relance rien ; les dates (donc la recherche et le
  // lien de partage) ne s'appliquent qu'au clic sur Go ou par Entree.
  for (const id of ['#filter-date-from', '#filter-date-to']) {
    const el = $(id);
    el.addEventListener('input',  () => setFilterDatePending(true));
    el.addEventListener('change', () => setFilterDatePending(true));
    el.addEventListener('keydown', (e) => {
      if (e.key === 'Enter') { e.preventDefault(); applyFilterDates(); }
    });
  }
  $('#filter-date-go').addEventListener('click', applyFilterDates);
  $('#filter-no-date').addEventListener('change', (e) => {
    filterState.noDate = e.target.checked;
    syncFilterDateState();
    applyFilter();
  });
  $('#filter-no-gps').addEventListener('change', (e) => {
    filterState.noGps = e.target.checked;
    applyFilter();
  });
  $('#filter-by-update').addEventListener('change', (e) => {
    filterState.byUpdate = e.target.checked;
    if (filterState.byUpdate) {
      // Coche : Du = 24/10/2026 (debut de la numerisation), Au = aujourd'hui.
      // On memorise les dates choisies avant pour les restituer au decochage.
      _datesBeforeByUpdate = { from: filterState.dateFrom, to: filterState.dateTo };
      filterState.dateFrom = '2026-10-24';
      filterState.dateTo   = dateToYMD(new Date());
    } else if (_datesBeforeByUpdate) {
      filterState.dateFrom = _datesBeforeByUpdate.from;
      filterState.dateTo   = _datesBeforeByUpdate.to;
      _datesBeforeByUpdate = null;
    }
    // Reaffiche Du/Au (valeurs choisies, sinon bornes de la bonne source).
    initFilterDateBounds();
    applyFilter();
  });
  $('#filter-type-img').addEventListener('change', (e) => {
    filterState.typeImg = e.target.checked;
    applyFilter();
  });
  $('#filter-type-anim').addEventListener('change', (e) => {
    filterState.typeAnim = e.target.checked;
    applyFilter();
  });
  $('#filter-type-vid').addEventListener('change', (e) => {
    filterState.typeVid = e.target.checked;
    applyFilter();
  });
  $('#filter-type-doc').addEventListener('change', (e) => {
    filterState.typeDoc = e.target.checked;
    applyFilter();
  });
  $('#filter-kw-search').addEventListener('input', (e) => {
    _filterKwSearch = e.target.value.trim();
    rebuildFilterKwList();
  });
  $('#filter-kw-scope-current').addEventListener('change', async (e) => {
    _filterKwScopeCurrent = e.target.checked;
    // Annule une recherche en attente (debounce) et invalide toute recherche
    // deja en vol : sinon une recherche "toute la base" lancee avant le
    // changement de scope se resout apres et ecrase la grille de l'album.
    if (_searchAllDbPending) { clearTimeout(_searchAllDbPending); _searchAllDbPending = null; }
    _searchGen++;
    // Invalide le cache pour forcer un nouveau fetch avec le bon scope.
    _albumKwCache = { dir: null, kw: [], types: null };
    // On attend la reconstruction (qui retire les mots-cles absents du nouveau
    // scope) AVANT d'appliquer le filtre, pour eviter une course ou applyFilter
    // relancerait une recherche avec des mots-cles devenus obsoletes.
    await rebuildFilterKwList(true);
    syncFilterTypesBox();
    applyFilter();
  });
  document.querySelectorAll('.filter-mode').forEach(b => b.addEventListener('click', () => {
    filterState.kwMode = b.dataset.kwmode;
    document.querySelectorAll('.filter-mode').forEach(x => x.classList.toggle('on', x.dataset.kwmode === filterState.kwMode));
    applyFilter();
  }));
  $('#btn-timeline').addEventListener('click', () => {
    if (friseIsOpen()) closeTimeline();
    else openTimeline();
  });
  // Diaporama : le bouton "lecture" ouvre un petit menu (dossier chrono /
  // dossier aleatoire / tout l'album aleatoire = mode TV).
  {
    const btnSs = $('#btn-slideshow');
    const ssMenu = $('#slideshow-menu');
    if (btnSs && ssMenu) {
      btnSs.addEventListener('click', (e) => { e.stopPropagation(); toggleSlideshowMenu(); });
      ssMenu.querySelectorAll('button[data-mode]').forEach(b => {
        b.addEventListener('click', () => { hideSlideshowMenu(); startSlideshow(b.dataset.mode); });
      });
      // Fermer le menu en cliquant ailleurs ou avec Echap.
      document.addEventListener('click', (e) => {
        if (!ssMenu.hidden && e.target !== btnSs && !ssMenu.contains(e.target) && !btnSs.contains(e.target)) {
          hideSlideshowMenu();
        }
      });
      document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !ssMenu.hidden) hideSlideshowMenu(); });
    }
  }
  // Bouton "Arbre" (icone sitemap) a gauche du titre : retour a la vue
  // arbre genealogique via la route dediee.
  const btnGen = $('#btn-geneal');
  if (btnGen) btnGen.addEventListener('click', () => {
    // "Retour a l'arbre" : on est entre dans le dossier d'une personne depuis
    // l'arbre (navigation empilee), donc history.back() y revient sans empiler
    // une nouvelle entree (sinon boucle arbre <-> personne avec la fleche
    // retour universelle). Repli : si pas d'historique exploitable (acces
    // direct par lien partage), on bascule sur l'arbre via le hash.
    if (window.history.length > 1) window.history.back();
    else if (location.hash !== '#/tree') location.hash = '#/tree';
    else handleHash();
  });
  // Fleche retour universelle : remonte d'un dossier (cf updateBackNav).
  const btnBackNav = $('#btn-back-nav');
  if (btnBackNav) btnBackNav.addEventListener('click', goBackNav);
  $('#frise-close').addEventListener('click', closeTimeline);
  // Bouton Partager du panneau Filtres : partage ce qui est affiche (frise
  // si elle est ouverte, sinon la grille).
  $('#filter-share').addEventListener('click', () => {
    if (friseIsOpen()) shareSelection(friseDisplay, 'Frise');
    else shareSelection(_gridShown, $('#album-title').textContent);
  });
  $('#frise-share').addEventListener('click', () => {
    if (shareFilterIsActive()) shareSelection(friseDisplay, 'Frise');
    else shareUrl(buildShareFriseURL());
  });
  $('#frise-unique').addEventListener('click', () => {
    friseUnique = !friseUnique;
    localStorage.setItem('frise.unique.v2', friseUnique ? '1' : '0');
    syncFriseControls();
    renderFrise();
  });
  document.addEventListener('keydown', (ev) => {
    if (ev.key === 'Escape' && !$('#frise-overlay').hidden) closeTimeline();
    if (ev.key === 'Escape' && !$('#map-overlay').hidden)   closeMap();
  });
  document.querySelectorAll('.frise-controls .frise-ctrl').forEach(btn => {
    btn.addEventListener('click', () => {
      if (btn.dataset.size) {
        friseSize = parseInt(btn.dataset.size, 10);
        localStorage.setItem('frise.size', String(friseSize));
      } else if (btn.dataset.group) {
        friseGroup = btn.dataset.group;
        localStorage.setItem('frise.group', friseGroup);
      } else if (btn.dataset.layout) {
        friseLayout = btn.dataset.layout;
        localStorage.setItem('frise.layout', friseLayout);
      }
      syncFriseControls();
      renderFrise();
    });
  });
  setupAdminAuthDialog();
  setupPhotoAdminDialog();
  setupAdminToolbar();
  setupUploadDropZone();

  try {
    info = await _bootInfo;
    applyOptsToCSS();
    applyAdminClass();
    renderNoteFilter();
    // Si on s'est authentifie via une collection : pas d'arbre, juste la
    // page d'accueil avec les album covers.
    if (info.collection) {
      await renderCollectionLanding();
      return;
    }
    $('#btn-timeline').hidden = !(info.opts && info.opts.timeline);
    // Bouton filtre : strictement gouverne par l'option "Filtrage" de l'album.
    // (Les notes etant integrees dans ce panneau, elles deviennent
    // inaccessibles quand le filtre est decoche — c'est voulu : l'admin qui
    // decoche Filtrage signifie "aucune UI de filtrage dans cet album".)
    $('#btn-filter').hidden = !(info.opts && info.opts.filter);
    $('#btn-map').hidden = !(info.opts && info.opts.map);
    const cachedTree = treeCacheLoad();
    if (Array.isArray(cachedTree)) {
      // Affichage immediat depuis le cache, rafraichissement en arriere-plan.
      treeData = cachedTree;
      (_bootTree || api('tree')).then(d => {
        treeCacheSave(d.tree);
        // Deja remplace entre-temps (upload, filtre...) : ne pas ecraser.
        if (treeData !== cachedTree) return;
        if (JSON.stringify(d.tree) === JSON.stringify(cachedTree)) return;
        treeData = d.tree;
        renderTree(treeData, $('#tree'));
        if (currentDir) highlightTree(currentDir);
      }).catch(() => {});
    } else {
      treeData = (await (_bootTree || api('tree'))).tree;
      treeCacheSave(treeData);
    }
    renderTree(treeData, $('#tree'));
    setupLightbox();
    handleHash();
    // Bouton "Retour a la collection" si on vient d'une collection (info
    // stockee en sessionStorage par le clic sur une cover).
    setupBackToCollectionUI();
  } catch (e) {
    showError(e.message);
  }
});

// ============================================================================
// Collection : page d'accueil + bouton retour
// ============================================================================

async function renderCollectionLanding() {
  // Cache tous les elements specifiques au mode "viewer normal" : pas
  // d'arbre, pas de filtres, pas d'admin, pas de filtre note.
  $('#sidebar').hidden = true;
  $('#btn-slideshow').hidden = true;
  $('#btn-timeline').hidden = true;
  $('#btn-filter').hidden = true;
  $('#btn-map').hidden = true;
  // Bouton partager : visible en mode collection pour partager l'URL de la
  // collection (avec son mot de passe). Le click handler existant utilise
  // buildShareGroupURL qui marche aussi pour une collection (sharePass = pass
  // de la collection).
  $('#btn-share').hidden = false;
  $('#btn-edit-mode').hidden = true;
  $('#btn-admin-lock').hidden = true;
  $('#btn-menu').hidden = true;
  // Fleche retour universelle : sur la page d'accueil d'une collection, elle
  // sort de viewAlbum (history.back -> portailCha). currentDir est nul ici,
  // donc goBackNav fait directement "page precedente".
  { const bn = $('#btn-back-nav'); if (bn) bn.hidden = false; }
  // Cache aussi le bouton "Arbre" (sitemap+fleche) qui n'a aucun sens sur
  // la page d'accueil d'une collection.
  const _btnGen = $('#btn-geneal');
  if (_btnGen) { _btnGen.hidden = true; _btnGen.style.display = 'none'; }
  // Filtre etoiles (note minimum) : aucune photo a filtrer, on cache.
  const nf = $('#note-filter'); if (nf) nf.hidden = true;
  // Console admin : visible si super-admin OU ever_super (super-admin qui
  // a teste la collection garde son flag ever_super en session). Le lien
  // pointe vers l'onglet Collections + selection de la collection courante.
  const adminBtn = $('#btn-admin-console');
  if (adminBtn) {
    const showAdmin = !!(info.admin || info.super || info.ever_super);
    adminBtn.hidden = !showAdmin;
    if (showAdmin) {
      // Reconstruit le href : on garde le ?p=... existant et on ajoute le hash.
      const u = new URL(adminBtn.href, location.href);
      u.hash = 'tab=collections&c=' + encodeURIComponent(info.collection.key);
      adminBtn.href = u.toString();
    }
  }
  $('#album-title').textContent = info.collection.title || info.title;
  document.title = info.collection.title || info.title;
  // Le body recoit une classe pour permettre un styling specifique
  document.body.classList.add('collection-mode');

  const content = $('#content');
  content.innerHTML = '<div class="collection-landing"><div class="collection-loading">Chargement...</div></div>';

  let data;
  try { data = await api('collection'); }
  catch (e) {
    content.innerHTML = '<div class="collection-landing"><div class="error">Erreur : '
      + escapeHtml(e.message) + '</div></div>';
    return;
  }

  const root = document.createElement('div');
  root.className = 'collection-landing';

  const head = document.createElement('div');
  head.className = 'collection-head';
  const h1 = document.createElement('h1');
  h1.textContent = data.collection.title || '';
  head.appendChild(h1);
  if (data.collection.description) {
    const p = document.createElement('p');
    p.className = 'collection-desc';
    p.textContent = data.collection.description;
    head.appendChild(p);
  }
  root.appendChild(head);

  const grid = document.createElement('div');
  grid.className = 'collection-grid';
  for (const item of data.items) {
    const card = document.createElement('a');
    card.className = 'collection-card';
    card.href = '?p=' + encodeURIComponent(item.user_pass);
    card.addEventListener('click', (ev) => {
      // Memorise la collection ET le pass de l'album cible : le bouton
      // "Retour collection" ne sera affiche que si l'utilisateur EST sur cet
      // album-la. Si plus tard il navigue ailleurs (autre album via lien
      // direct), pas de bouton fantome.
      sessionStorage.setItem('fromCollection', JSON.stringify({
        key:        data.collection.key,
        title:      data.collection.title,
        pass:       (window.VA && window.VA.sharePass) || '',  // pass courant = celui de la collection
        targetPass: item.user_pass || '',                       // pass de l'album cible
      }));
    });
    if (item.cover) {
      const img = document.createElement('img');
      img.loading = 'lazy';
      img.src = thumbUrl(item.cover, 600);
      img.alt = item.title;
      card.appendChild(img);
    } else {
      const ph = document.createElement('div');
      ph.className = 'collection-card-placeholder';
      ph.innerHTML = '<i class="fa-solid fa-folder"></i>';
      card.appendChild(ph);
    }
    const title = document.createElement('div');
    title.className = 'collection-card-title';
    title.textContent = item.title;
    card.appendChild(title);
    grid.appendChild(card);
  }
  root.appendChild(grid);

  content.innerHTML = '';
  content.appendChild(root);
}

// Remonte d'un dossier depuis le dossier courant. Au niveau racine d'un album
// (parent = "albums"), revient a la vue par defaut (hash vide).
function goBackNav() {
  // Toujours "page precedente" : chaque navigation (portail -> album ->
  // sous-dossier) a empile une entree d'historique, donc history.back() deroule
  // exactement le chemin inverse, sans boucle. Remonter via location.hash
  // empilerait au contraire une nouvelle entree (ping-pong entre 2 dossiers).
  history.back();
}

// Affiche/cache la fleche retour universelle. Visible des qu'on est dans un
// sous-dossier d'un album. En mode geneal, c'est btn-geneal (sitemap+fleche)
// qui sert de retour : on evite le doublon.
function updateBackNav(isGenealAlbum) {
  const btn = $('#btn-back-nav');
  if (!btn) return;
  if (isGenealAlbum) { btn.hidden = true; return; }
  // Si on vient d'une collection, c'est btn-back-collection (a gauche du titre)
  // qui sert de fleche retour : on evite le doublon.
  const col = $('#btn-back-collection');
  if (col && col.style.display !== 'none') { btn.hidden = true; return; }
  // Visible des qu'on est dans un album, racine incluse : la fleche remonte
  // d'un dossier, et au niveau racine fait "page precedente" (cf goBackNav).
  btn.hidden = !currentDir;
}

function setupBackToCollectionUI() {
  let stored = null;
  try {
    const raw = sessionStorage.getItem('fromCollection');
    if (raw) stored = JSON.parse(raw);
  } catch (_e) {}
  if (!stored || !stored.pass) return;
  // On verifie que l'utilisateur EST sur l'album cible memorise. Sinon
  // (= il navigue ailleurs apres etre passe par la collection, ou il a
  // ouvert un autre album via lien direct sans passer par la collection),
  // on retire l'entree obsolete et on n'affiche pas le bouton.
  const currentPass = (window.VA && window.VA.sharePass) || '';
  if (stored.targetPass && stored.targetPass !== currentPass) {
    sessionStorage.removeItem('fromCollection');
    return;
  }
  // Insere un bouton "Retour" a gauche du titre dans la topbar.
  const titleEl = $('#album-title');
  if (!titleEl) return;
  let back = $('#btn-back-collection');
  if (!back) {
    back = document.createElement('button');
    back.id = 'btn-back-collection';
    back.type = 'button';
    back.className = 'topbar-link btn-back-collection';
    back.innerHTML = '<i class="fa-solid fa-arrow-left"></i>';
    titleEl.parentNode.insertBefore(back, titleEl);
  }
  back.title = 'Retour : ' + (stored.title || 'collection');
  back.onclick = () => {
    // history.back() plutot que location.href : on est arrive ici depuis la
    // collection (clic sur une carte = navigation empilee), donc revenir en
    // arriere ramene a la liste des familles sans empiler une nouvelle entree
    // (sinon boucle familles <-> famille X). Fallback location.href si jamais
    // l'historique est vide (acces direct par lien partage).
    if (window.history.length > 1) window.history.back();
    else location.href = '?p=' + encodeURIComponent(stored.pass);
  };
  // On vient d'une collection : cette fleche fait office de retour, on masque
  // la fleche universelle pour eviter le doublon (cf updateBackNav).
  { const bn = $('#btn-back-nav'); if (bn) bn.hidden = true; }
}

// Toggle .is-admin class on body so CSS can show/hide admin-only UI bits
function applyAdminClass() {
  document.body.classList.toggle('is-admin', !!info.admin);
  const lock = $('#btn-admin-lock');
  if (info.super) {
    lock.style.display = 'none';  // super-admin doesn't need it
  } else if (info.admin) {
    lock.innerHTML = '<i class="fa-solid fa-lock-open"></i>';
    lock.classList.add('on');
    lock.title = 'Mode admin actif (cliquer pour quitter)';
  } else {
    lock.innerHTML = '<i class="fa-solid fa-lock"></i>';
    lock.classList.remove('on');
    lock.title = 'Activer le mode admin';
  }
  // Show the gear/edit-mode button only when admin
  $('#btn-edit-mode').hidden = !info.admin;
  // Liens partages (shares.php) : super-admin uniquement.
  { const bs = $('#btn-shares'); if (bs) bs.hidden = !(info.super || info.ever_super); }
  // Show the admin console shortcut whenever the user has admin rights
  const cons = $('#btn-admin-console');
  if (cons) cons.hidden = !info.admin;
  updateAdminConsoleLink();
  if (!info.admin) exitEditMode();
}

// Build the toolbox link href (#g=group&d=current-dir) so the admin console
// can pre-select the right group AND remember where to return.
function updateAdminConsoleLink() {
  const cons = $('#btn-admin-console');
  if (!cons || !info?.admin) return;
  const parts = [];
  const k = info.group && info.group !== '_super' ? info.group : '';
  if (k) parts.push('g=' + encodeURIComponent(k));
  if (currentDir) parts.push('d=' + encodeURIComponent(currentDir));
  cons.href = 'admin.php' + (parts.length ? '#' + parts.join('&') : '');
}

async function toggleAdminLock() {
  if (info.admin && !info.super) {
    // Revoke
    try {
      await api('logout_admin');
      info.admin = false;
      applyAdminClass();
      if (currentDir) loadAlbum(currentDir);
      // Re-rend l'arbre : le mode user cache les dossiers vides.
      if (treeData) renderTree(treeData, $('#tree'));
    } catch (e) { showError(e.message); }
    return;
  }
  // Open auth dialog
  $('#admin-auth-err').hidden = true;
  $('#admin-auth-input').value = '';
  $('#admin-auth-dlg').showModal();
  setTimeout(() => $('#admin-auth-input').focus(), 50);
}

// =============================================================================
// Edit mode (gear) + admin toolbar (bulk actions + checkboxes)
// =============================================================================

let editMode = false;
const selected = new Set();
// En mode edition, les tooltips forcent toutes les options a ON (voir tt() dans
// formatTooltipHTML). L'URL est la seule qu'on veut pouvoir "calmer" sans sortir
// du mode edition : ce drapeau passe a false quand on clique "Tout deselectionner"
// -> l'URL redevient pilotee par la config (tt_url). Remis a true a chaque entree
// en mode edition.
let ttUrlForced = true;

function toggleEditMode() {
  if (editMode) exitEditMode();
  else enterEditMode();
}
function enterEditMode() {
  editMode = true;
  ttUrlForced = true;   // a l'entree, l'URL est de nouveau montree pour l'edition
  document.body.classList.add('edit-mode');
  const isTreeView = document.body.classList.contains('geneal-tree-view');
  // En vue arbre : pas de toolbar (drag-drop direct sur les cartes), re-render
  // pour activer les handlers + boutons "+".
  $('#admin-toolbar').hidden = isTreeView;
  $('#btn-edit-mode').classList.add('on');
  selected.clear();
  if (isTreeView) {
    const roots = (info && info.opts && info.opts.geneal_roots) || [];
    if (roots.length) renderGenealogyTree(roots);
  } else {
    refreshTileSelection();
    updateToolbarCounts();
  }
}
function exitEditMode() {
  const wasTreeView = document.body.classList.contains('geneal-tree-view');
  editMode = false;
  document.body.classList.remove('edit-mode');
  $('#admin-toolbar').hidden = true;
  $('#btn-edit-mode').classList.remove('on');
  selected.clear();
  if (wasTreeView) {
    // Sauvegarde du layout custom (si modifie) + re-render pour retirer les
    // handlers de drag et les boutons "+".
    genealLayoutSaveIfDirty();
    const roots = (info && info.opts && info.opts.geneal_roots) || [];
    if (roots.length) renderGenealogyTree(roots);
  } else {
    refreshTileSelection();
  }
}

// =============================================================================
// Drag & drop des cartes dans l'arbre genealogique (mode edition uniquement)
// =============================================================================
// Snapshot mute par les handlers (drag/drop, "+", "X"). A la sortie du mode
// edition, si _genealLayoutDirty, on POST vers geneal_layout_save.
let _genealCurrentSlots  = null;   // { genInt: [dir|'', ...] }
let _genealLayoutDirty   = false;
let _genealRootDirsCache = null;   // pour re-render apres mutation

function genealCardDragStart(ev) {
  const card = ev.currentTarget;
  ev.dataTransfer.effectAllowed = 'move';
  ev.dataTransfer.setData('text/plain', JSON.stringify({
    dir: card.dataset.dir,
    gen: card.dataset.gen,
  }));
  card.classList.add('dragging');
}
function genealCardDragOver(ev) {
  ev.preventDefault();
  ev.dataTransfer.dropEffect = 'move';
}
function genealCardDragEnd(ev) {
  ev.currentTarget.classList.remove('dragging');
}
function genealCardDrop(ev) {
  ev.preventDefault();
  ev.stopPropagation();
  let payload;
  try { payload = JSON.parse(ev.dataTransfer.getData('text/plain')); }
  catch (_e) { return; }
  const target = ev.currentTarget;
  const fromGen = parseInt(payload.gen, 10);
  const toGen   = parseInt(target.dataset.gen, 10);
  // Pas de mouvement inter-generation : la generation est semantique.
  if (fromGen !== toGen) return;
  const fromDir = payload.dir;
  const slots   = _genealCurrentSlots[fromGen];
  if (!slots) return;
  const fromIdx = slots.indexOf(fromDir);
  if (fromIdx < 0) return;
  // 2 types de cibles : une carte (dir present) ou un spacer (data-idx).
  let toIdx;
  if (target.classList.contains('geneal-spacer')) {
    toIdx = parseInt(target.dataset.idx, 10);
    // Drop sur spacer : echange place avec le spacer
    [slots[fromIdx], slots[toIdx]] = [slots[toIdx], slots[fromIdx]];
  } else {
    // Drop sur une autre carte : swap (echange les 2 positions)
    const toDir = target.dataset.dir;
    toIdx = slots.indexOf(toDir);
    if (toIdx < 0 || toIdx === fromIdx) return;
    [slots[fromIdx], slots[toIdx]] = [slots[toIdx], slots[fromIdx]];
  }
  _genealLayoutDirty = true;
  _genealSyncOptsLayout();
  if (_genealRootDirsCache) renderGenealogyTree(_genealRootDirsCache);
}

// Reflete _genealCurrentSlots dans info.opts.geneal_layout pour que le
// prochain renderGenealogyTree() reconstruise un layout identique a l'etat
// muté par le drag-drop / les boutons "+ / -".
function _genealSyncOptsLayout() {
  if (!info || !info.opts || !_genealCurrentSlots) return;
  const out = {};
  for (const k of Object.keys(_genealCurrentSlots)) {
    out[k] = _genealCurrentSlots[k].slice();
  }
  info.opts.geneal_layout = out;
}

async function genealLayoutSaveIfDirty() {
  if (!_genealLayoutDirty || !_genealCurrentSlots) return;
  _genealLayoutDirty = false;
  try {
    const r = await fetch('api.php?action=geneal_layout_save', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ layout: _genealCurrentSlots }),
    });
    const j = await r.json().catch(() => ({}));
    if (!r.ok || j.error) throw new Error(j.error || ('HTTP ' + r.status));
    // Met a jour le cache local pour les futurs renders
    if (info && info.opts) info.opts.geneal_layout = _genealCurrentSlots;
  } catch (e) {
    alert('Erreur sauvegarde layout : ' + e.message);
  }
}

function setupAdminToolbar() {
  $('#tb-new-subdir').addEventListener('click', createSubdir);
  $('#tb-reindex-dir').addEventListener('click', reindexCurrentDir);
  $('#tb-geolocate-dir').addEventListener('click', geolocateDirRecursive);
  $('#tb-rename').addEventListener('click', renameDir);
  $('#tb-edit-text').addEventListener('click', editText);
  $('#tb-delete-dir').addEventListener('click', deleteDir);
  $('#tb-upload').addEventListener('click', () => {
    if (currentDir) triggerUpload(currentDir);
  });
  const vlBtn = $('#tb-video-link');
  if (vlBtn) vlBtn.addEventListener('click', openVideoLinkDlg);
  const vlCancel = $('#vlink-cancel');
  if (vlCancel) vlCancel.addEventListener('click', () => $('#vlink-dlg').close());
  const vlOk = $('#vlink-ok');
  if (vlOk) vlOk.addEventListener('click', vlinkSubmit);
  $('#tb-select-all').addEventListener('click', () => {
    // Selectionne UNIQUEMENT les items visibles (= filtres appliques).
    // Sans ca, un filtre etroit (6 photos visibles sur 18000) suivi d'un
    // "Select All" + Copy/Delete touche les 18000 -> catastrophe.
    const list = friseIsOpen() ? friseItems : currentItems;
    const visible = filterIsActive() ? list.filter(itemMatchesFilter) : list;
    for (const it of visible) selected.add(it.f);
    refreshTileSelection();
    updateToolbarCounts();
  });
  $('#tb-deselect-all').addEventListener('click', () => {
    selected.clear();
    // "Reset" de l'affichage : on cesse de forcer l'URL, qui repasse sous le
    // controle de la config (tt_url). Le tooltip visible est masque pour se
    // regenerer proprement au prochain survol.
    ttUrlForced = false;
    hideTooltip();
    refreshTileSelection();
    updateToolbarCounts();
  });
  $('#tb-rate').addEventListener('click', bulkRate);
  $('#tb-exif-date').addEventListener('click', bulkExifDate);
  $('#tb-delete').addEventListener('click', bulkDelete);
  const tbGeo = $('#tb-geolocate');
  if (tbGeo) tbGeo.addEventListener('click', openGeolocateDlg);
  const geoOk     = $('#geolocate-ok');     if (geoOk)     geoOk.addEventListener('click', applyGeolocate);
  const geoCancel = $('#geolocate-cancel'); if (geoCancel) geoCancel.addEventListener('click', () => $('#geolocate-dlg').close());
  const geoSearch = $('#geolocate-search'); if (geoSearch) geoSearch.addEventListener('click', searchGeolocateAddress);
  const geoAddr   = $('#geolocate-address');
  if (geoAddr) geoAddr.addEventListener('keydown', (ev) => {
    if (ev.key === 'Enter') { ev.preventDefault(); searchGeolocateAddress(); }
  });
  $('#tb-move').addEventListener('click', bulkMove);
  $('#tb-copy').addEventListener('click', bulkCopy);
  $('#tb-set-cover').addEventListener('click', setCover);
  $('#tb-upload-cover').addEventListener('click', uploadCustomCover);
  $('#tb-unset-cover').addEventListener('click', unsetCover);

  // Sub-dialogs
  $('#rate-cancel').addEventListener('click', () => $('#rate-dlg').close());
  $('#exif-date-cancel').addEventListener('click', () => $('#exif-date-dlg').close());
  $('#exif-iptc-add-btn').addEventListener('click', addIptcFromInput);
  // Boutons "Affecter" : toggle on/off. Clic ou edition du champ -> on.
  // Si le champ contient une valeur, le clic ne peut QUE activer (pas toggle
  // off, sinon piege UX : user tape -> auto-on -> clique pour "activer" ->
  // desactive sans le savoir -> "aucun changement" au submit).
  $('#exif-date-affect').addEventListener('click', () => {
    const btn = $('#exif-date-affect');
    const hasDate = $('#exif-date-input').value.trim() !== '';
    const hasTime = ($('#exif-time-input') && $('#exif-time-input').value.trim() !== '');
    if (hasDate || hasTime) btn.classList.add('on');
    else                    btn.classList.toggle('on');
    syncExifAffect();
  });
  $('#exif-comment-affect').addEventListener('click', () => {
    const btn = $('#exif-comment-affect');
    const hasValue = $('#exif-comment-input').value !== '';
    if (hasValue) btn.classList.add('on');
    else          btn.classList.toggle('on');
    syncExifAffect();
  });
  $('#exif-date-input').addEventListener('input', () => {
    $('#exif-date-affect').classList.add('on');
    syncExifAffect();
  });
  const _ti = document.getElementById('exif-time-input');
  if (_ti) _ti.addEventListener('input', () => {
    $('#exif-date-affect').classList.add('on');
    syncExifAffect();
  });
  $('#exif-comment-input').addEventListener('input', () => {
    $('#exif-comment-affect').classList.add('on');
    syncExifAffect();
  });
  $('#exif-iptc-new').addEventListener('keydown', (ev) => {
    if (ev.key === 'Enter') { ev.preventDefault(); addIptcFromInput(); }
  });
  $('#exif-date-apply').addEventListener('click', doBulkExifDate);
  $('#edit-text-cancel').addEventListener('click', () => $('#edit-text-dlg').close());
  $('#edit-text-save').addEventListener('click', doSaveText);
}

function refreshTileSelection() {
  $$('.grid .tile, .frise-tile').forEach(el => {
    el.classList.toggle('selected', selected.has(el.dataset.file));
  });
}

function friseIsOpen() {
  return document.body.classList.contains('frise-open');
}

function updateToolbarCounts() {
  $$('.tb-count').forEach(el => el.textContent = String(selected.size));
  const empty   = selected.size === 0;
  const list    = friseIsOpen() ? friseItems : currentItems;
  const allSel  = list.length > 0 && selected.size >= list.length;
  $('#tb-delete').disabled       = empty;
  $('#tb-move').disabled         = empty;
  $('#tb-copy').disabled         = empty;
  $('#tb-rate').disabled         = empty;
  $('#tb-exif-date').disabled    = empty;
  $('#tb-deselect-all').disabled = empty;
  $('#tb-select-all').disabled   = allSel;
  // Geolocaliser : visible uniquement si opts.map ET selection non vide.
  // (Le mode edit est deja l'enclosure du toolbar => pas besoin de tester.)
  const geo = $('#tb-geolocate');
  if (geo) geo.hidden = empty || !(info && info.opts && info.opts.map);
  // Cannot delete a directory that still contains photos.
  $('#tb-delete-dir').disabled   = currentItems.length > 0;

  // Cover-mode UI:
  //   - If folder is in "cover only" state (cover image, 0 photos), hide all
  //     bulk/upload buttons and show the "Sortir du mode couverture" button.
  //   - "Faire de la photo l'image de couverture" : visible des qu'EXACTEMENT
  //     une photo (image, pas video/doc) est selectionnee. Plus de contrainte
  //     "1 photo / 0 cover" : on flippe juste un flag DB, pas de rename.
  // En mode frise, on op?re sur les items de la frise, pas sur l'album
  // courant : on ignore la logique cover-only qui cacherait tout.
  const coverOnly = !friseIsOpen() && currentHasCover && currentItems.length === 0;
  // canSet : exactement 1 photo selectionnee, qui est une image (pas video/doc).
  let canSet = false;
  if (!friseIsOpen() && selected.size === 1) {
    const f = [...selected][0];
    const it = currentItems.find(x => x.f === f);
    if (it && !it.v && !it.doc) canSet = true;
  }
  const bulkIds = ['tb-upload','tb-select-all','tb-deselect-all','tb-rate','tb-exif-date','tb-move','tb-copy','tb-delete'];
  bulkIds.forEach(id => {
    const el = $('#' + id);
    if (el) el.hidden = coverOnly;
  });
  // Hide the separators that visually group bulk actions while in cover mode.
  $$('#admin-toolbar .tb-sep').forEach(el => { el.hidden = coverOnly; });
  // Couverture : visible UNIQUEMENT si une photo selectionnee ET au moins
  // un parent dans l'album. On ne couvre jamais le dossier courant.
  const ancestors = canSet ? collectAncestors(currentDir) : [];
  $('#tb-set-cover').hidden   = !canSet || ancestors.length === 0;
  // Bouton "Couverture perso" : visible UNIQUEMENT si le dossier courant
  // n'a aucun contenu direct (image/video/doc) OU s'il a deja une couverture
  // (cas du remplacement). Sinon le dossier est un "leaf" avec ses propres
  // photos -> la cover doit etre une de ces photos via "Couverture de...".
  const dirEmpty = currentItems.length === 0;
  $('#tb-upload-cover').hidden = !currentDir || friseIsOpen() ||
                                 (!dirEmpty && !currentHasCover);
  $('#tb-unset-cover').hidden = !currentHasCover;
  if (canSet && ancestors.length > 0) {
    const span = $('#tb-set-cover-dirname');
    if (span) {
      if (ancestors.length === 1) {
        const last = ancestors[0].split('/').filter(Boolean).pop() || '';
        span.textContent = '\xAB ' + last.replace(/^\d+:/, '').replace(/_/g, ' ') + ' \xBB';
      } else {
        span.textContent = '...';
      }
    }
  }
  // Bouton EXIF : visible seulement si l'option "EXIF" du groupe est activee.
  $('#tb-exif-date').hidden   = coverOnly || !(info && info.opts && info.opts.exif);
}

// Rafraichit la vue courante SANS changer l'affichage (suppression /
// deplacement / copie). On memorise la position de defilement, on rejoue la
// recherche/filtre si elle etait active (sinon on recharge le dossier courant),
// puis on restaure le scroll. Si la frise est ouverte, on rafraichit ses items.
// Evite le "saut en haut de grille" et le retour force au dossier quand une
// recherche ou la frise etait affichee.
async function refreshViewInPlace() {
  const _sc = $('#content');
  const _scrollY = _sc ? _sc.scrollTop : 0;
  if (_searchWasActive && !friseIsOpen()) {
    await runSearchNow();
  } else if (currentDir) {
    await loadAlbum(currentDir);
  }
  if (_sc) _sc.scrollTop = _scrollY;
  if (friseIsOpen()) {
    try {
      const data = await api('frise');
      friseItems = data.items || [];
      renderFrise();
    } catch (_e) {}
  }
}

async function bulkDelete() {
  if (!selected.size) return;
  if (!confirmBulkAction('Supprimer DEFINITIVEMENT', selected.size)) return;
  try {
    const r = await fetch('api.php?action=bulk_delete', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ files: [...selected] }),
    });
    const j = await r.json();
    if (!r.ok || j.error) throw new Error(j.error || 'failed');
    flashToast(j.deleted + ' photo' + (j.deleted > 1 ? 's' : '') + ' supprim\u00e9e' + (j.deleted > 1 ? 's' : '') + (j.errors.length ? ' / ' + j.errors.length + ' erreur' + (j.errors.length > 1 ? 's' : '') : ''));
    selected.clear();
    await refreshViewInPlace();
    treeData = (await api('tree')).tree;
    renderTree(treeData, $('#tree'));
    if (currentDir) highlightTree(currentDir);
  } catch (e) { flashToast('Erreur: ' + e.message); }
}

// =============================================================================
// Geolocaliser : modal Leaflet pour fixer lat/lng des photos selectionnees
// =============================================================================

let _geoMap = null, _geoMarker = null, _geoPicked = null;
// Items hors dossier courant (geoloc recursive) pour retrouver lat/lng.
let _geoExtraItems = null;

// Vignette d'une photo deja localisee, posee a sa position sur la mini-carte.
function addGeoPhotoMarker(it) {
  const icon = L.divIcon({
    className: 'geo-photo-icon',
    html: '<img src="' + thumbUrl(it.f, 120) + '" alt="">',
    iconSize: [52, 52],
    iconAnchor: [26, 52],
  });
  const m = L.marker([it.lat, it.lng], { icon, zIndexOffset: -100 })
    .bindTooltip((it.n || it.f.split('/').pop()).replace(/</g, '&lt;'), { direction: 'top', offset: [0, -52] })
    .addTo(_geoMap);
  m.on('click', () => setGeoMarker(it.lat, it.lng));
  return m;
}

async function openGeolocateDlg() {
  if (!selected.size) return;
  const dlg = $('#geolocate-dlg');
  $('#geolocate-count').textContent  = selected.size;
  $('#geolocate-count2').textContent = selected.size;
  $('#geolocate-ok').disabled        = true;
  $('#geolocate-coords').textContent = 'Cliquez sur la carte pour poser un rep\xE8re.';
  _geoPicked = null;
  dlg.showModal();

  try {
    await ensureLeaflet();
  } catch (e) {
    $('#geolocate-coords').textContent = 'Carte indisponible : ' + e.message;
    return;
  }

  // Recree l'instance a chaque ouverture (la modal peut etre dimensionnee
  // differemment, et leaflet stocke des refs sur le DOM).
  if (_geoMap) { try { _geoMap.remove(); } catch (_e) {} _geoMap = null; }
  _geoMarker = null;
  _geoMap = L.map('geolocate-map', { worldCopyJump: true });
  L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 19,
    attribution: '&copy; OpenStreetMap',
  }).addTo(_geoMap);

  // Photos deja localisees parmi la selection : on affiche leur vignette a
  // leur position. Un clic sur une vignette reprend sa position pour le
  // repere. Si aucune photo n'est localisee : comportement d'origine.
  const byPath = new Map();
  for (const it of (_geoExtraItems || [])) byPath.set(it.f, it);
  for (const it of currentItems) byPath.set(it.f, it);
  const located = [];
  for (const f of selected) {
    const it = byPath.get(f);
    if (it && typeof it.lat === 'number' && typeof it.lng === 'number') located.push(it);
  }
  _geoExtraItems = null;

  if (located.length) {
    const photoMarkers = located.map(it => addGeoPhotoMarker(it));
    if (located.length === 1) {
      _geoMap.setView([located[0].lat, located[0].lng], 14);
    } else {
      _geoMap.fitBounds(L.featureGroup(photoMarkers).getBounds().pad(0.2), { maxZoom: 16 });
    }
    // Repere pre-pose seulement si toutes les photos localisees sont au meme
    // endroit (evite d'ecraser par megarde des positions differentes).
    const same = located.every(it => it.lat === located[0].lat && it.lng === located[0].lng);
    if (same) {
      setGeoMarker(located[0].lat, located[0].lng);
    } else {
      $('#geolocate-coords').textContent = located.length
        + ' photo(s) d\xE9j\xE0 localis\xE9e(s) : cliquez sur une vignette pour reprendre sa position, ou sur la carte.';
    }
  } else {
    _geoMap.setView([46.5, 2.3], 5);  // France par defaut
  }

  // Force un resize une fois la modal pleinement visible (sinon carte grise).
  setTimeout(() => _geoMap && _geoMap.invalidateSize(), 50);

  _geoMap.on('click', (ev) => setGeoMarker(ev.latlng.lat, ev.latlng.lng));
}

function setGeoMarker(lat, lng) {
  _geoPicked = { lat, lng };
  if (_geoMarker) _geoMarker.setLatLng([lat, lng]);
  else _geoMarker = L.marker([lat, lng], { draggable: true }).addTo(_geoMap);
  _geoMarker.off('dragend');
  _geoMarker.on('dragend', () => {
    const p = _geoMarker.getLatLng();
    _geoPicked = { lat: p.lat, lng: p.lng };
    $('#geolocate-coords').textContent = `Position : ${p.lat.toFixed(6)}, ${p.lng.toFixed(6)} (marker deplace)`;
  });
  $('#geolocate-coords').textContent = `Position : ${lat.toFixed(6)}, ${lng.toFixed(6)}`;
  $('#geolocate-ok').disabled = false;
}

// Geocode une adresse via Nominatim (OpenStreetMap) et pose le marker.
// API gratuite, sans clé, mais avec rate-limit (1 req/sec). Pour un usage
// admin ponctuel c'est tres suffisant.
async function searchGeolocateAddress() {
  const inp = $('#geolocate-address');
  const q = (inp.value || '').trim();
  if (!q) return;
  const btn = $('#geolocate-search');
  if (btn) { btn.disabled = true; btn.textContent = 'Recherche...'; }
  try {
    const url = 'https://nominatim.openstreetmap.org/search'
              + '?format=json&limit=1&q=' + encodeURIComponent(q);
    const r = await fetch(url, { headers: { 'Accept-Language': 'fr' } });
    const arr = await r.json();
    if (!Array.isArray(arr) || !arr.length) {
      $('#geolocate-coords').textContent = 'Adresse non trouv\xE9e : ' + q;
      return;
    }
    const hit = arr[0];
    const lat = parseFloat(hit.lat), lng = parseFloat(hit.lon);
    if (Number.isFinite(lat) && Number.isFinite(lng) && _geoMap) {
      _geoMap.setView([lat, lng], 16);
      setGeoMarker(lat, lng);
      // Affiche aussi le libelle resolu (utile pour confirmer le bon hit)
      const label = hit.display_name || q;
      $('#geolocate-coords').textContent = label
        + ' → ' + lat.toFixed(6) + ', ' + lng.toFixed(6);
    }
  } catch (e) {
    $('#geolocate-coords').textContent = 'Erreur Nominatim : ' + e.message;
  } finally {
    if (btn) { btn.disabled = false; btn.textContent = 'Positionner'; }
  }
}

async function applyGeolocate() {
  if (!_geoPicked || !selected.size) return;
  const okBtn = $('#geolocate-ok');
  const total = selected.size;
  okBtn.disabled = true;
  // Chunking : exiftool prend ~1-2s par photo. Pour eviter le HTTP timeout
  // et donner du feedback visuel, on traite par lots de 5.
  const all = [...selected];
  const BATCH = 5;
  let done = 0, ok = 0, errs = 0;
  try {
    for (let i = 0; i < all.length; i += BATCH) {
      const chunk = all.slice(i, i + BATCH);
      okBtn.textContent = `Envoi ${done}/${total}...`;
      const r = await fetch('api.php?action=set_gps', {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          files: chunk,
          lat:   _geoPicked.lat,
          lng:   _geoPicked.lng,
        }),
      });
      const j = await r.json();
      if (!r.ok || j.error) throw new Error(j.error || 'failed');
      ok   += (j.ok || 0);
      errs += (Array.isArray(j.errors) ? j.errors.length : 0);
      done += chunk.length;
    }
    flashToast(ok + ' photo(s) g\xE9olocalis\xE9e(s)' + (errs ? ' / ' + errs + ' erreur(s)' : ''));
    $('#geolocate-dlg').close();
    if (currentDir) await loadAlbum(currentDir);
  } catch (e) {
    flashToast('Erreur : ' + e.message + ' (avancement ' + done + '/' + total + ')');
  } finally {
    okBtn.disabled = false;
    okBtn.innerHTML = 'Appliquer aux <span id="geolocate-count2">' + total + '</span> photo(s)';
  }
}

async function bulkMove() {
  if (!selected.size) return;
  if (!confirmBulkAction('D\xE9placer', selected.size)) return;
  // Reuse the move dialog but in bulk mode
  bulkMoveMode = true;
  bulkCopyMode = false;
  $('#move-dlg-title').textContent = 'D\xE9placer vers...';
  const container = $('#move-tree');
  container.innerHTML = '';
  const nodes = flattenInaccessible(await getMoveTree());
  container.appendChild(buildMoveTreeUL(nodes, currentDir || ''));
  $('#move-dlg').showModal();
}

// Confirmation centralisee pour les operations en masse. Le seuil est tres
// bas (5) car a partir de ce niveau, un faux clic sur Tout selectionner ou un
// filtre mal interprete peut causer un degat important (ex: deplacer toute
// une bibliotheque). En plus, on rappelle le compte "visible a l'ecran" si
// un filtre est actif - permet a l'utilisateur de detecter immediatement un
// ecart entre "ce qu'il croit avoir selectionne" et la realite.
function confirmBulkAction(verb, count) {
  if (count <= 5) return true;  // pas de friction pour 1-5 photos
  let msg = verb + ' ' + count + ' photo(s) ?';
  const list = friseIsOpen() ? friseItems : currentItems;
  const visList = filterIsActive() ? list.filter(itemMatchesFilter) : list;
  if (visList.length !== count) {
    msg += '\n\n[!] La selection (' + count + ') ne correspond pas aux ' +
           visList.length + ' photo(s) visible(s) actuellement a l\'ecran.';
  }
  return confirm(msg);
}

async function bulkCopy() {
  if (!selected.size) return;
  if (!confirmBulkAction('Copier', selected.size)) return;
  bulkCopyMode = true;
  bulkMoveMode = false;
  $('#move-dlg-title').textContent = 'Copier vers...';
  const container = $('#move-tree');
  container.innerHTML = '';
  const nodes = flattenInaccessible(await getMoveTree());
  // Pour la copie, le dossier source EST autorise (copie sur place avec
  // suffixe _copie). On passe une chaine vide comme "source" pour ne pas
  // griser le dossier courant.
  container.appendChild(buildMoveTreeUL(nodes, ''));
  $('#move-dlg').showModal();
}

// ---- Bulk rate ----
function bulkRate() {
  if (!selected.size) return;
  $('#rate-count').textContent = String(selected.size);
  const c = $('#rate-stars');
  c.innerHTML = '';
  for (let i = 1; i <= 5; i++) {
    const s = document.createElement('span');
    s.innerHTML = '<i class="fa-solid fa-star"></i>';
    s.addEventListener('click', () => doBulkRate(i));
    c.appendChild(s);
  }
  $('#rate-dlg').showModal();
}
async function doBulkRate(n) {
  try {
    const r = await fetch('api.php?action=bulk_rate', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ files: [...selected], n }),
    });
    const j = await r.json();
    if (!r.ok || j.error) throw new Error(j.error || 'failed');
    $('#rate-dlg').close();
    flashToast(j.rated + ' photo(s) not\xE9e(s) ' + n + '/5');
    if (currentDir) await loadAlbum(currentDir);
  } catch (e) { flashToast('Erreur: ' + e.message); }
}

// ---- Bulk EXIF date ----
function syncExifAffect() {
  $('#exif-date-input').closest('.exif-row').classList
    .toggle('affected', $('#exif-date-affect').classList.contains('on'));
  $('#exif-comment-input').closest('.exif-row').classList
    .toggle('affected', $('#exif-comment-affect').classList.contains('on'));
}

async function bulkExifDate() {
  if (!selected.size) return;
  const multi = selected.size > 1;
  let initialDate = { d: '', t: '' };
  let initialComment = '';
  let dateIsFallback = false;
  const firstFile = [...selected][0];
  if (!multi) {
    // Selection unique : on prefill avec les valeurs de la photo.
    // Multi : tout est laisse vide, l'utilisateur doit indiquer
    // explicitement ce qu'il veut appliquer a toutes les photos.
    try {
      const data = tooltipMetaCache.get(firstFile) || await api('photo', { f: firstFile });
      tooltipMetaCache.set(firstFile, data);
      if (data.date) {
        // Format EXIF "AAAA:MM:JJ HH:MM:SS" -> objet { date, time } pour les
        // 2 inputs <date> et <time>.
        const m = data.date.match(/^(\d{4}):(\d{2}):(\d{2})[ T](\d{2}:\d{2}:\d{2})/);
        if (m) initialDate = { d: `${m[1]}-${m[2]}-${m[3]}`, t: m[4] };
      }
      if (data.comment) initialComment = data.comment;
    } catch (_) {}
  }
  if (!multi && !initialDate.d) {
    dateIsFallback = true;
    // Fallback : si la photo n'a pas de date EXIF, on initialise avec sa
    // date de modification (mtime), r?cup?r?e depuis l'item de la grille
    // ou de la frise. Sinon "maintenant".
    let mtime = 0;
    const items = friseIsOpen() ? friseItems : currentItems;
    const it = items.find(x => x.f === firstFile);
    if (it && it.t) mtime = it.t;
    const d = mtime ? new Date(mtime * 1000) : new Date();
    const iso = new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString();
    initialDate = { d: iso.slice(0, 10), t: iso.slice(11, 19) };
  }
  $('#exif-date-input').value = initialDate.d;
  $('#exif-time-input').value = initialDate.t;
  $('#exif-comment-input').value = initialComment;
  $('#exif-iptc-new').value = '';
  // Case "Renommer selon la date" : DECOCHEE par defaut a chaque ouverture.
  if ($('#exif-rename')) $('#exif-rename').checked = false;
  // Mode mono / multi : ne pilote plus que la date/commentaire (pre-remplis +
  // boutons "Affecter" caches en mono). Les sections IPTC sont identiques.
  $('#exif-date-dlg').classList.toggle('exif-mono', !multi);
  $('#exif-date-dlg').classList.toggle('exif-multi', multi);
  $('#exif-date-affect').classList.toggle('on', !multi);
  $('#exif-comment-affect').classList.toggle('on', !multi);
  syncExifAffect();
  // Hint multi-selection : placeholders et legende explicite.
  $('#exif-date-input').placeholder    = multi ? 'Vide = ne pas toucher' : '';
  $('#exif-comment-input').placeholder = multi ? 'Vide = ne pas toucher' : 'Texte libre (UserComment)';
  const dlg = $('#exif-date-dlg');
  let hintEl = dlg.querySelector('.exif-multi-hint');
  if (multi) {
    if (!hintEl) {
      hintEl = document.createElement('p');
      hintEl.className = 'exif-multi-hint';
      hintEl.style.cssText = 'color:var(--accent);font-size:12px;margin:4px 0 12px;';
      dlg.querySelector('h3').after(hintEl);
    }
    hintEl.textContent = `${selected.size} photos sélectionnées : laisse un champ vide pour ne pas le toucher. Pour les IPTC, clique sur les mots-clés à retirer ou ajouter.`;
  } else if (hintEl) {
    hintEl.remove();
  }
  // Reset du DOM des sections IPTC avant rebuild : sinon les chips "on" de
  // la session precedente persistent (le dialog reste dans le DOM apres
  // close, et rebuildExifIptcSections lit l'etat .on des chips existantes
  // pour le restaurer).
  $('#exif-iptc-remove').innerHTML = '';
  $('#exif-iptc-add-list').innerHTML = '';
  // On affiche d'abord la liste sans surlignage, puis on r?cup?re les kw
  // d?j? associ?es aux photos s?lectionn?es (intersection) pour marquer
  // les chips correspondantes en bleu.
  rebuildExifIptcSections(new Set());
  $('#exif-date-dlg').dataset.initDate     = initialDate;
  $('#exif-date-dlg').dataset.initComment  = initialComment;
  $('#exif-date-dlg').dataset.dateFallback = dateIsFallback ? '1' : '0';
  $('#exif-date-dlg').showModal();
  setTimeout(() => $('#exif-date-input').focus(), 50);
  // Fetch parallele : (a) kw des photos selectionnees, (b) kw de l'album.
  // Les deux pour reconstruire les sections "Ne plus associer" / "Associer".
  Promise.all([
    fetchSelectedKw([...selected]),
    fetchAlbumIptcKw(),
  ]).then(([sel, albumKw]) => {
    rebuildExifIptcSections(new Set(sel.union), albumKw, new Set(sel.inter));
  });
}

// Recupere les kw de chaque fichier selectionne via api(photo) et renvoie
// { union, intersection } -- union = kw presents sur AU MOINS une photo,
// intersection = kw presents sur TOUTES.
async function fetchSelectedKw(files) {
  if (!files.length) return { union: [], inter: [] };
  try {
    const datas = await Promise.all(files.map(async (f) => {
      const cached = tooltipMetaCache.get(f);
      if (cached) return cached;
      const d = await api('photo', { f });
      tooltipMetaCache.set(f, d);
      return d;
    }));
    const union = new Set();
    for (const d of datas) for (const k of (d.kw || [])) union.add(k);
    let inter = new Set(datas[0]?.kw || []);
    for (let i = 1; i < datas.length; i++) {
      const kw = new Set(datas[i].kw || []);
      inter = new Set([...inter].filter(k => kw.has(k)));
      if (!inter.size) break;
    }
    return { union: [...union], inter: [...inter] };
  } catch (_e) { return { union: [], inter: [] }; }
}

// Cache du dernier fetch des kw d'album, pour ne pas re-fetcher trop souvent.
// dir = '__all__' : tout l'album (groupe entier)
// dir = 'albums/X/Y/Z' : un sous-arbre specifique
let _albumKwCache = { dir: null, kw: [], types: null };

// Si true (defaut), le filtre IPTC opere sur l'ALBUM du groupe entier (tous
// ses dossiers autorises). Decoche = toute la base, tous albums confondus
// (reserve aux sessions admin, le serveur retombe sur l'album sinon).
let _filterKwScopeCurrent = true;

// Vrai quand la grille affiche des resultats de recherche "toute la base"
// (scope decoche) : les photos peuvent etre hors du perimetre du groupe, on
// ajoute donc &all=1 aux URLs thumb.php / action_photo (qui l'honorent pour
// toute session authentifiee, cf diaporama "toute la collection"). Sans ca,
// une session admin qui n'a pas le bypass verif_droits (mode "Tester le
// viewer") verrait des miniatures 403. Remis a false des qu'on charge un
// dossier normal.
let _gridAllScope = false;

// Recupere les mots-cles IPTC selon le scope choisi (album du groupe ou
// toute la base). Toujours via le serveur : liste + compteurs + types sont
// calcules sur le meme perimetre que la recherche search_kw.
async function fetchAlbumIptcKw() {
  const key = _filterKwScopeCurrent ? '__group__' : '__alldb__';
  if (_albumKwCache.dir === key) return _albumKwCache.kw;
  try {
    const r = await api('iptc_kw', _filterKwScopeCurrent ? {} : { all: '1' });
    _albumKwCache = { dir: key, kw: r.kw || [], types: r.types || null, kwCounts: r.kwCounts || null };
    return _albumKwCache.kw;
  } catch (_e) { return []; }
}

// Affiche/masque le fieldset "Types de fichiers" selon ce que contient l'album.
// Visible seulement si au moins 2 types sont presents (sinon le filtre n'a
// pas de sens : tout l'album est de la meme nature).
function syncFilterTypesBox() {
  const box = $('#filter-types-box');
  if (!box) return;
  const t = _albumKwCache.types;
  if (!t) { box.style.display = 'none'; return; }
  const present = (t.img > 0 ? 1 : 0) + (t.anim > 0 ? 1 : 0) + (t.vid > 0 ? 1 : 0) + (t.doc > 0 ? 1 : 0);
  box.hidden = false;  // au cas ou, on lui retire le hidden initial
  box.style.display = (present < 2) ? 'none' : '';
  // Cache aussi les checkboxes individuelles si le type n'existe pas.
  // style.display inline = surcharge garantie face a n'importe quelle regle CSS.
  const setVis = (id, count) => {
    const el = $('#' + id);
    if (!el) return;
    el.parentElement.style.display = (count > 0) ? '' : 'none';
  };
  setVis('filter-type-img',  t.img);
  setVis('filter-type-anim', t.anim);
  setVis('filter-type-vid',  t.vid);
  setVis('filter-type-doc',  t.doc);
}

// Reconstruit les deux sections IPTC :
//  - "Ne plus associer" : kw deja sur (au moins une) photo selectionnee.
//    Cliquer marque pour retrait (red strike).
//  - "Associer" : kw connus de l'album mais absents des photos selectionnees.
//    Cliquer marque pour ajout (chip accent).
function rebuildExifIptcSections(selectedKw = new Set(), albumKwExtra = [], intersectKw = new Set()) {
  const dlg = $('#exif-date-dlg');
  const removeWrap = $('#exif-iptc-remove');
  const addWrap    = $('#exif-iptc-add-list');
  const removeOn = new Set();
  removeWrap.querySelectorAll('.exif-iptc-tag.on').forEach(t => removeOn.add(t.dataset.kw));
  const addOn = new Set();
  addWrap.querySelectorAll('.exif-iptc-tag.on').forEach(t => addOn.add(t.dataset.kw));

  removeWrap.innerHTML = '';
  addWrap.innerHTML = '';

  // Ensemble des mots-cles connus dans l'album courant.
  const source = friseIsOpen() ? friseItems : currentItems;
  const albumKw = new Set();
  for (const it of source) {
    if (!it.kw) continue;
    for (const k of it.kw) albumKw.add(k);
  }
  for (const k of albumKwExtra) albumKw.add(k);
  for (const k of selectedKw)   albumKw.add(k);

  const makeTag = (kw, on) => {
    const tag = document.createElement('button');
    tag.type = 'button';
    tag.className = 'exif-iptc-tag' + (on ? ' on' : '');
    tag.textContent = kw;
    tag.dataset.kw = kw;
    tag.addEventListener('click', () => {
      const turnedOn = tag.classList.toggle('on');
      // On evite la contradiction "ajouter ET retirer" le meme mot.
      // Si l'utilisateur active une chip dans une section, on desactive
      // automatiquement la chip de meme kw dans l'autre section.
      if (turnedOn) {
        const other = (tag.parentElement === removeWrap ? addWrap : removeWrap);
        const twin = other.querySelector('.exif-iptc-tag[data-kw="' + CSS.escape(kw) + '"]');
        if (twin && twin.classList.contains('on')) {
          twin.classList.remove('on');
          flashToast('Mot-clé « ' + kw + ' » : la sélection contradictoire de l\'autre section a été désactivée', 2800);
        }
      }
    });
    return tag;
  };

  // Deux listes (Ne plus associer / Associer) -- traitement unifie : le multi
  // englobe le cas d'une seule photo (plus de rendu "mono" separe).
  const sortedSelected = [...selectedKw].sort((a, b) => a.localeCompare(b));
  // "Associer" : kw de l'album SAUF ceux deja presents sur TOUTES les photos
  // (intersection) -- ajout redondant.
  const sortedAdd = [...albumKw]
    .filter(k => !intersectKw.has(k))
    .sort((a, b) => a.localeCompare(b));
  for (const kw of sortedSelected) removeWrap.appendChild(makeTag(kw, removeOn.has(kw)));
  for (const kw of sortedAdd)      addWrap.appendChild(makeTag(kw, addOn.has(kw)));
  for (const kw of addOn) if (!albumKw.has(kw)) addWrap.appendChild(makeTag(kw, true));
}

// Cr?e une chip "on" depuis l'input "Ajouter un mot-cl?". ?vite les doublons
// (d?j? pr?sent ? ne fait rien). Vide l'input apr?s ajout.
function addIptcFromInput() {
  const input = $('#exif-iptc-new');
  const kw = input.value.trim();
  if (!kw) return;
  // Cherche d'abord si la chip existe deja dans une des deux sections.
  const removeWrap = $('#exif-iptc-remove');
  const addWrap    = $('#exif-iptc-add-list');
  const sel = '.exif-iptc-tag[data-kw="' + CSS.escape(kw) + '"]';
  const existingAdd    = addWrap.querySelector(sel);
  const existingRemove = removeWrap.querySelector(sel);
  if (existingAdd) {
    existingAdd.classList.add('on');
  } else if (existingRemove) {
    // Le mot existe deja dans "Ne plus associer" : pas besoin de l'ajouter,
    // l'utilisateur peut juste laisser cette chip non cliquee (= on garde).
    existingRemove.classList.remove('on');
  } else {
    // Nouveau mot-cle : on l'ajoute dans la section "Associer" en on.
    const tag = document.createElement('button');
    tag.type = 'button';
    tag.className = 'exif-iptc-tag on';
    tag.textContent = kw;
    tag.dataset.kw = kw;
    tag.addEventListener('click', () => tag.classList.toggle('on'));
    addWrap.appendChild(tag);
  }
  input.value = '';
  input.focus();
}

// R?cup?re les kw de chaque fichier s?lectionn? via api(photo) (cach? par
// tooltipMetaCache). Calcule l'intersection et re-render les chips.
// M?morise l'intersection comme "?tat initial" pour calculer un diff
// add/remove ? l'application.
async function highlightExistingIptc(files) {
  if (!files.length) return;
  try {
    const datas = await Promise.all(files.map(async (f) => {
      const cached = tooltipMetaCache.get(f);
      if (cached) return cached;
      const d = await api('photo', { f });
      tooltipMetaCache.set(f, d);
      return d;
    }));
    if (!datas.length) return;
    // UNION des kw sur les photos selectionnees (chacune apparait dans la
    // section "Ne plus associer" ; les autres kw de l'album dans "Associer").
    const union = new Set();
    for (const d of datas) for (const k of (d.kw || [])) union.add(k);
    rebuildExifIptcSections(union);
  } catch (_e) { /* ignore */ }
}
async function doBulkExifDate() {
  const dlg = $('#exif-date-dlg');
  const dateAffect    = $('#exif-date-affect').classList.contains('on');
  const commentAffect = $('#exif-comment-affect').classList.contains('on');
  const dateRaw    = ($('#exif-date-input').value || '').trim();
  const timeRaw    = ($('#exif-time-input').value || '').trim();
  const commentRaw = $('#exif-comment-input').value;

  // isMono sert encore pour la date/commentaire (pre-remplis + effacement si
  // champ vide sur une seule photo). Les mots-cles IPTC sont traites de maniere
  // unifiee : add depuis "Associer" (.on), remove depuis "Ne plus associer" (.on).
  const isMono = dlg.classList.contains('exif-mono');
  let iptcAdd = [], iptcRemove = [];
  document.querySelectorAll('#exif-iptc-add-list .exif-iptc-tag.on').forEach(t => iptcAdd.push(t.dataset.kw));
  document.querySelectorAll('#exif-iptc-remove .exif-iptc-tag.on').forEach(t => iptcRemove.push(t.dataset.kw));

  // Date : "affecter" coche => on envoie la date.
  //   - En MONO : date vide + affect ON = effacement explicite (clearDate)
  //   - En MULTI : date vide + affect ON = NO-OP (pas de clearance accidentelle)
  //
  // Les 2 inputs (date + heure) sont des pickers natifs. Date toujours
  // requise pour appliquer. Heure optionnelle : si vide -> 00:00:00.
  let date = '';
  let clearDate = false;
  if (dateAffect) {
    if (dateRaw) {
      // dateRaw au format AAAA-MM-JJ (HTML5 date input).
      let t = timeRaw || '00:00:00';
      if (/^\d{2}:\d{2}$/.test(t)) t += ':00';   // HH:MM -> HH:MM:00
      if (/^\d{4}-\d{2}-\d{2}$/.test(dateRaw) && /^\d{2}:\d{2}:\d{2}$/.test(t)) {
        date = dateRaw + ' ' + t;
      } else {
        flashToast('Date invalide');
        return;
      }
    } else if (isMono) {
      clearDate = true;
    }
  }
  // Commentaire : meme logique.
  let commentToSend = null;
  let clearComment = false;
  if (commentAffect) {
    if (commentRaw === '') {
      if (isMono) clearComment = true;
    } else {
      commentToSend = commentRaw;
    }
  }

  // Skip si rien a faire.
  if (!date && !clearDate && commentToSend === null && !clearComment && !iptcAdd.length && !iptcRemove.length) {
    flashToast('Aucun changement', 1500);
    dlg.close();
    return;
  }

  const payload = { files: [...selected] };
  if (date) payload.date = date;
  // Renommage du fichier selon la date : seulement si une date est fournie et
  // la case cochee.
  const renameEl = $('#exif-rename');
  if (date && renameEl && renameEl.checked) payload.renameFile = true;
  if (clearDate)    payload.clearDate    = true;
  if (clearComment) payload.clearComment = true;
  if (commentToSend !== null) payload.comment = commentToSend;
  if (iptcAdd.length)    payload.iptcAdd    = iptcAdd;
  if (iptcRemove.length) payload.iptcRemove = iptcRemove;

  // Invalidate tooltip cache pour r?-fetch
  for (const f of selected) tooltipMetaCache.delete(f);

  // Indicateur d'attente persistant pendant l'?criture (peut ?tre long :
  // exiftool + iptcembed sur N fichiers).
  const wait = flashToast('Application des EXIF/IPTC...', 0);
  dlg.close();
  try {
    const r = await fetch('api.php?action=set_exif_date', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
    });
    const j = await r.json();
    if (!r.ok || j.error) throw new Error(j.error || 'failed');
    wait.remove();
    flashToast(j.updated + ' photo(s) ' + (j.exiftool ? '(EXIF)' : '(mtime seul)') + (j.renamed ? ' / ' + j.renamed + ' renomm\xE9e(s)' : '') + (j.errors.length ? ' / ' + j.errors.length + ' erreurs' : ''));
    // Invalidate les caches locaux : la liste des kw IPTC de l'album et les
    // metadonnees photo (sinon le panneau Filtre et les tooltips utilisent
    // d'anciennes valeurs jusqu'a un F5).
    _albumKwCache = { dir: null, kw: [] };
    for (const f of selected) tooltipMetaCache.delete(f);
    // Rester sur l'ecran affiche : on memorise la position de defilement et on
    // rafraichit la vue EN PLACE. Si une recherche/filtre etait active (la
    // grille montrait des resultats potentiellement hors du dossier courant),
    // on rejoue la recherche plutot que loadAlbum (qui basculerait sur le
    // contenu du dossier). Sinon on recharge le dossier courant.
    const _sc = $('#content');
    const _scrollY = _sc ? _sc.scrollTop : 0;
    if (_searchWasActive && !friseIsOpen()) {
      await runSearchNow();
    } else if (currentDir) {
      await loadAlbum(currentDir);
    }
    if (_sc) _sc.scrollTop = _scrollY;
    // Si la frise est ouverte, rafraichit aussi ses items (qui portent .kw).
    if (friseIsOpen()) {
      try {
        const data = await api('frise');
        friseItems = data.items || [];
        renderFrise();
      } catch (_e) {}
    }
    // Re-render le panneau filtre ouvert avec les nouveaux mots-cles.
    if (!$('#filter-panel').hidden) rebuildFilterKwList();
  } catch (e) { wait.remove(); flashToast('Erreur: ' + e.message); }
}

// ---- Create subdir / rename / edit text ----
async function createSubdir() {
  if (!currentDir) return;
  const name = prompt('Nom du nouveau sous-dossier :');
  if (!name) return;
  try {
    const r = await fetch('api.php?action=create_subdir', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ parent: currentDir, name }),
    });
    const j = await r.json();
    if (!r.ok || j.error) throw new Error(j.error || 'failed');
    flashToast('Sous-dossier cr\xE9\xE9');
    treeData = (await api('tree')).tree;
    renderTree(treeData, $('#tree'));
    if (currentDir) highlightTree(currentDir);
  } catch (e) { flashToast('Erreur: ' + e.message); }
}

async function reindexCurrentDir() {
  if (!currentDir) return;
  const btn = $('#tb-reindex-dir');
  if (btn) btn.disabled = true;
  try {
    const r = await fetch('api.php?action=reindex_dir&d=' + encodeURIComponent(currentDir),
                          { credentials: 'same-origin' });
    const j = await r.json();
    if (!r.ok || j.error) throw new Error(j.error || 'failed');
    const parts = [];
    if (j.added)   parts.push(j.added + ' ajout' + (j.added > 1 ? 's' : ''));
    if (j.updated) parts.push(j.updated + ' modifi' + (j.updated > 1 ? 'es' : 'e'));
    if (j.removed) parts.push(j.removed + ' supprim' + (j.removed > 1 ? 'es' : 'e'));
    if (j.resized) parts.push(j.resized + ' redimensionn' + (j.resized > 1 ? 'ees' : 'ee'));
    flashToast(parts.length ? 'Reindex : ' + parts.join(', ') : 'Reindex : aucun changement');
    // Recharge l'album pour refleter les changements eventuels.
    if (currentDir) await loadAlbum(currentDir);
  } catch (e) { flashToast('Erreur: ' + e.message); }
  finally { if (btn) btn.disabled = false; }
}

// ---------------------------------------------------------------------------
// Raccourci video : lie une video externe du NAS dans l'album courant (symlink
// cote serveur, aucune copie). Navigateur de fichiers borne aux volumes du NAS.
// ---------------------------------------------------------------------------
let vlinkPath = '';          // chemin serveur en cours de navigation ('' = partages)
const vlinkSel = new Map();  // path absolu -> nom (videos cochees)

async function openVideoLinkDlg() {
  if (!currentDir) return;
  vlinkSel.clear();
  vlinkPath = '';
  $('#vlink-target').textContent = '→ ' + currentDir.split('/').pop();
  $('#vlink-status').textContent = '';
  vlinkUpdateCount();
  $('#vlink-dlg').showModal();
  await vlinkBrowse('');
}

async function vlinkBrowse(path) {
  const list = $('#vlink-list');
  list.innerHTML = '<div class="vlink-empty">Chargement…</div>';
  let data;
  try {
    const r = await fetch('api.php?action=link_browse&d=' + encodeURIComponent(path),
                          { credentials: 'same-origin' });
    data = await r.json();
    if (!r.ok || data.error) throw new Error(data.error || 'HTTP ' + r.status);
  } catch (e) {
    list.innerHTML = '';
    $('#vlink-status').textContent = 'Erreur: ' + e.message;
    return;
  }
  vlinkPath = data.path || '';
  vlinkRenderCrumb(data);
  vlinkRenderList(data);
}

function vlinkRenderCrumb(data) {
  const crumb = $('#vlink-crumb');
  crumb.innerHTML = '';
  const home = document.createElement('a');
  home.innerHTML = '<i class="fa-solid fa-server"></i> Partages';
  home.addEventListener('click', () => vlinkBrowse(''));
  crumb.appendChild(home);
  if (data.path) {
    const sep = document.createElement('span');
    sep.className = 'sep'; sep.textContent = '/';
    crumb.appendChild(sep);
    const cur = document.createElement('span');
    cur.textContent = data.path.replace(/^\/volume\d+\//, '');
    crumb.appendChild(cur);
  }
}

function vlinkRenderList(data) {
  const list = $('#vlink-list');
  list.innerHTML = '';
  if (data.parent !== null && data.parent !== undefined) {
    const up = document.createElement('div');
    up.className = 'vlink-row dir';
    const i = document.createElement('i'); i.className = 'fa-solid fa-arrow-turn-up';
    const t = document.createElement('span'); t.textContent = ' ..';
    up.appendChild(i); up.appendChild(t);
    up.addEventListener('click', () => vlinkBrowse(data.parent || ''));
    list.appendChild(up);
  }
  for (const d of (data.dirs || [])) {
    const row = document.createElement('div');
    row.className = 'vlink-row dir';
    const i = document.createElement('i'); i.className = 'fa-solid fa-folder';
    const t = document.createElement('span'); t.textContent = ' ' + d.name;
    row.appendChild(i); row.appendChild(t);
    row.addEventListener('click', () => vlinkBrowse(d.path));
    list.appendChild(row);
  }
  for (const f of (data.files || [])) {
    const row = document.createElement('div');
    row.className = 'vlink-row vid';
    const label = document.createElement('label');
    const cb = document.createElement('input');
    cb.type = 'checkbox';
    cb.checked = vlinkSel.has(f.path);
    cb.addEventListener('change', () => {
      if (cb.checked) vlinkSel.set(f.path, f.name);
      else vlinkSel.delete(f.path);
      vlinkUpdateCount();
    });
    const icon = document.createElement('i'); icon.className = 'fa-solid fa-film';
    const nm = document.createElement('span'); nm.textContent = f.name;
    label.appendChild(cb); label.appendChild(icon); label.appendChild(nm);
    const size = document.createElement('span');
    size.className = 'vlink-size'; size.textContent = vlinkFmtSize(f.size);
    row.appendChild(label); row.appendChild(size);
    list.appendChild(row);
  }
  if (!(data.dirs || []).length && !(data.files || []).length) {
    const e = document.createElement('div');
    e.className = 'vlink-empty';
    e.textContent = 'Dossier vide (aucun sous-dossier ni vidéo).';
    list.appendChild(e);
  }
}

function vlinkFmtSize(bytes) {
  if (!bytes) return '';
  const mb = bytes / 1048576;
  if (mb >= 1024) return (mb / 1024).toFixed(1) + ' Go';
  return mb.toFixed(0) + ' Mo';
}

function vlinkUpdateCount() {
  const n = vlinkSel.size;
  $('#vlink-count').textContent = String(n);
  $('#vlink-ok').disabled = n === 0;
}

async function vlinkSubmit() {
  if (!currentDir || !vlinkSel.size) return;
  const btn = $('#vlink-ok');
  btn.disabled = true;
  $('#vlink-status').textContent = 'Cr\xE9ation des raccourcis…';
  try {
    const r = await fetch('api.php?action=video_link', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ target: currentDir, sources: [...vlinkSel.keys()] }),
    });
    const j = await r.json();
    if (!r.ok || j.error) throw new Error(j.error || 'HTTP ' + r.status);
    const okN  = (j.linked || []).length;
    const errN = (j.errors || []).length;
    let msg = okN + ' raccourci' + (okN > 1 ? 's' : '') + ' cr\xE9\xE9' + (okN > 1 ? 's' : '');
    if (errN) msg += ', ' + errN + ' erreur' + (errN > 1 ? 's' : '');
    flashToast(msg);
    $('#vlink-status').textContent = errN
      ? j.errors.map(e => (e.error + ' — ' + (e.src || '').split('/').pop())).join(' ; ')
      : '';
    vlinkSel.clear();
    vlinkUpdateCount();
    await loadAlbum(currentDir);
    if (!errN) $('#vlink-dlg').close();
  } catch (e) {
    $('#vlink-status').textContent = 'Erreur: ' + e.message;
  } finally {
    btn.disabled = vlinkSel.size === 0;
  }
}

// Geoloc en masse : recupere TOUTES les photos du dossier courant + ses
// sous-dossiers, les pose comme selection courante et ouvre le modal de
// geolocalisation. L'utilisateur pose un repere, applique aux N photos.
async function geolocateDirRecursive() {
  if (!currentDir) return;
  const btn = $('#tb-geolocate-dir');
  if (btn) btn.disabled = true;
  try {
    // Fetch recursif. r=1 = sous-arbre complet (= juste les photos
    // physiquement dans la zone).
    const data = await api('list', { d: currentDir, r: 1 });
    // Images uniquement (pas videos, pas docs).
    const photos = (data.items || []).filter(it => !it.v && !it.doc);
    if (!photos.length) {
      flashToast('Aucune photo dans ce dossier (recursif)');
      return;
    }
    const msg = 'G\xE9olocaliser ' + photos.length + ' photo(s) du dossier "'
              + currentDir.split('/').pop() + '" et ses sous-dossiers ?';
    if (!confirm(msg)) return;
    // Remplace la selection courante par les photos recursives.
    selected.clear();
    photos.forEach(p => selected.add(p.f));
    _geoExtraItems = photos;
    updateToolbarCounts();
    refreshTileSelection();
    // Ouvre le modal de geoloc (le meme que pour une selection manuelle).
    await openGeolocateDlg();
  } catch (e) {
    flashToast('Erreur: ' + e.message);
  } finally {
    if (btn) btn.disabled = false;
  }
}

async function renameDir() {
  if (!currentDir || currentDir === 'albums') return;
  const cur = currentDir.split('/').pop().replace(/^[0-9]+:/, '');
  const name = prompt('Nouveau nom :', cur);
  if (!name || name === cur) return;
  try {
    const r = await fetch('api.php?action=rename_dir', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ dir: currentDir, new_name: name }),
    });
    const j = await r.json();
    if (!r.ok || j.error) throw new Error(j.error || 'failed');
    flashToast('Dossier renomm\xE9');
    treeData = (await api('tree')).tree;
    renderTree(treeData, $('#tree'));
    // Navigate to the new path
    location.hash = '#/album/' + j.new_path.replace(/^albums\//, '').split('/').map(encodeURIComponent).join('/');
  } catch (e) { flashToast('Erreur: ' + e.message); }
}

async function setCover() {
  if (!currentDir || selected.size !== 1) return;
  const file = [...selected][0];
  // Construit la liste des ancetres du dossier courant (current d'abord,
  // puis parents jusqu'au plus haut groupe accessible). Si plusieurs, on
  // ouvre une boite de choix ; sinon action directe sur le dossier courant.
  const ancestors = collectAncestors(currentDir);
  if (ancestors.length <= 1) {
    return doSetCover(file, ancestors[0] || currentDir);
  }
  // Plusieurs ancetres -> dialogue de choix.
  const wrap = $('#cover-ancestors');
  wrap.innerHTML = '';
  for (const a of ancestors) {
    const last = a.split('/').filter(Boolean).pop() || '';
    const name = last.replace(/^\d+:/, '').replace(/_/g, ' ');
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'cover-ancestor-btn';
    btn.innerHTML = '<i class="fa-solid fa-folder"></i> ' + escapeHtml(name);
    btn.addEventListener('click', () => {
      $('#cover-dlg').close();
      doSetCover(file, a);
    });
    wrap.appendChild(btn);
  }
  $('#cover-dlg').showModal();
}

// Liste des dossiers ou on peut poser une couverture. Pre-calculee cote
// serveur dans action_list (champ data.cover_ancestors), filtree selon les
// regles : dans l'album, pas le dir courant, ET soit a deja une cover, soit
// pas de contenu direct.
let _coverAncestors = [];
function collectAncestors(_dir) {
  return _coverAncestors;
}

async function doSetCover(file, targetDir) {
  try {
    const r = await fetch('api.php?action=set_cover', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: 'f=' + encodeURIComponent(file) + '&dir=' + encodeURIComponent(targetDir),
    });
    const j = await r.json();
    if (!r.ok || j.error) throw new Error(j.error || 'failed');
    flashToast('Image d\xE9finie comme couverture');
    selected.clear();
    if (currentDir) await loadAlbum(currentDir);
  } catch (e) { flashToast('Erreur: ' + e.message); }
}

// Couverture personnalisee : ouvre un file picker, uploade l'image en
// fichier cache .cover.<ext> du dossier courant.
let _coverInput = null;
function uploadCustomCover() {
  if (!currentDir) return;
  if (!_coverInput) {
    _coverInput = document.createElement('input');
    _coverInput.type = 'file';
    _coverInput.accept = 'image/*';
    _coverInput.style.display = 'none';
    document.body.appendChild(_coverInput);
    _coverInput.addEventListener('change', () => doUploadCustomCover());
  }
  _coverInput.click();
}

async function doUploadCustomCover() {
  const file = _coverInput.files && _coverInput.files[0];
  if (!file || !currentDir) return;
  const fd = new FormData();
  fd.append('dir', currentDir);
  fd.append('file', file);
  try {
    const r = await fetch('api.php?action=upload_cover', {
      method: 'POST', credentials: 'same-origin', body: fd,
    });
    const j = await r.json();
    if (!r.ok || j.error) throw new Error(j.error || 'upload failed');
    flashToast('Couverture personnalis\xE9e d\xE9finie');
    if (currentDir) await loadAlbum(currentDir);
  } catch (e) {
    flashToast('Erreur: ' + e.message);
  } finally {
    _coverInput.value = '';  // reset pour permettre re-upload du meme fichier
  }
}

async function unsetCover() {
  if (!currentDir) return;
  try {
    const r = await fetch('api.php?action=unset_cover', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: 'd=' + encodeURIComponent(currentDir),
    });
    const j = await r.json();
    if (!r.ok || j.error) throw new Error(j.error || 'failed');
    flashToast('Couverture retir\xE9e');
    if (currentDir) await loadAlbum(currentDir);
  } catch (e) { flashToast('Erreur: ' + e.message); }
}

async function deleteDir() {
  if (!currentDir || currentDir === 'albums') return;
  if (!confirm('Supprimer le dossier ?\n(uniquement s\'il est vide)')) return;
  try {
    const r = await fetch('api.php?action=delete_dir', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ dir: currentDir }),
    });
    const j = await r.json();
    if (!r.ok || j.error) throw new Error(j.error || 'failed');
    flashToast('Dossier supprim\xE9');
    treeData = (await api('tree')).tree;
    renderTree(treeData, $('#tree'));
    // Navigate to parent
    const parent = j.parent;
    if (parent && parent !== 'albums') {
      location.hash = '#/album/' + parent.replace(/^albums\//, '').split('/').map(encodeURIComponent).join('/');
    } else {
      location.hash = '';
      showEmpty();
    }
  } catch (e) { flashToast('Erreur: ' + e.message); }
}

async function editText() {
  if (!currentDir) return;
  // Fetch current text via list (we already loaded it; can re-use)
  try {
    const data = await api('list', { d: currentDir });
    $('#edit-text-area').value = data.text || '';
    $('#edit-text-dlg').showModal();
  } catch (e) { flashToast('Erreur: ' + e.message); }
}
async function doSaveText() {
  const text = $('#edit-text-area').value;
  try {
    const r = await fetch('api.php?action=set_text', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ dir: currentDir, text }),
    });
    const j = await r.json();
    if (!r.ok || j.error) throw new Error(j.error || 'failed');
    $('#edit-text-dlg').close();
    flashToast('Texte enregistr\xE9');
    if (currentDir) await loadAlbum(currentDir);
  } catch (e) { flashToast('Erreur: ' + e.message); }
}

let bulkMoveMode = false;
let bulkCopyMode = false;

// Recapitulatif lisible des echecs d'un bulk move/copy. Distingue les
// conflits de nom (fichier deja present dans la cible = doublon, cas le plus
// frequent et le plus deroutant : "0 photo deplacee" sans explication) du
// reste. Renvoie {txt, hasErr}.
function bulkErrSummary(errors) {
  if (!Array.isArray(errors) || !errors.length) return { txt: '', hasErr: false };
  const nc = errors.filter(e => e && (e.error === 'name conflict' || e.error === 'same dir')).length;
  const other = errors.length - nc;
  const parts = [];
  if (nc)    parts.push(nc + ' déjà présente(s) dans la cible (même nom)');
  if (other) parts.push(other + ' erreur(s)');
  return { txt: ' — ' + parts.join(', '), hasErr: true };
}

async function doBulkCopy(target) {
  try {
    const r = await fetch('api.php?action=bulk_copy', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ files: [...selected], target }),
    });
    const j = await r.json();
    if (!r.ok || j.error) throw new Error(j.error || 'failed');
    $('#move-dlg').close();
    { const s = bulkErrSummary(j.errors); flashToast(j.copied + ' photo(s) copi\xE9e(s)' + s.txt, s.hasErr ? 8000 : 4500); }
    selected.clear();
    await refreshViewInPlace();
    treeData = (await api('tree')).tree;
    renderTree(treeData, $('#tree'));
    if (currentDir) highlightTree(currentDir);
  } catch (e) { flashToast('Erreur: ' + e.message); }
}

async function doBulkMove(target) {
  try {
    const r = await fetch('api.php?action=bulk_move', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ files: [...selected], target }),
    });
    const j = await r.json();
    if (!r.ok || j.error) throw new Error(j.error || 'failed');
    $('#move-dlg').close();
    { const s = bulkErrSummary(j.errors); flashToast(j.moved + ' photo(s) d\u00e9plac\u00e9e(s)' + s.txt, s.hasErr ? 8000 : 4500); }
    selected.clear();
    await refreshViewInPlace();
    treeData = (await api('tree')).tree;
    renderTree(treeData, $('#tree'));
    if (currentDir) highlightTree(currentDir);
  } catch (e) { flashToast('Erreur: ' + e.message); }
}

// =============================================================================
// Photo admin modal (rate / delete / move)
// =============================================================================

let photoAdminCurrent = null;

function setupPhotoAdminDialog() {
  $('#photo-admin-close').addEventListener('click', () => $('#photo-admin-dlg').close());
  $('#photo-admin-delete').addEventListener('click', async () => {
    if (!photoAdminCurrent) return;
    if (!confirm('Supprimer d\u00e9finitivement cette photo ?')) return;
    try {
      await fetch('api.php?action=delete_photo', {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ f: photoAdminCurrent.f }),
      }).then(r => r.ok || Promise.reject(r));
      $('#photo-admin-dlg').close();
      await refreshViewInPlace();
    } catch (_e) { setPhotoAdminStatus('Erreur suppression', 'err'); }
  });
  $('#photo-admin-move').addEventListener('click', () => openMoveDialog());
  $('#move-cancel').addEventListener('click', () => $('#move-dlg').close());
  if ($('#cover-cancel')) $('#cover-cancel').addEventListener('click', () => $('#cover-dlg').close());
}

function setPhotoAdminStatus(msg, kind = '') {
  const el = $('#photo-admin-status');
  el.textContent = msg;
  el.className = kind;
}

function openPhotoAdmin(it) {
  photoAdminCurrent = it;
  $('#photo-admin-title').textContent = it.n;
  setPhotoAdminStatus('');
  renderPhotoAdminStars(it.r || 0);
  $('#photo-admin-dlg').showModal();
}

function renderPhotoAdminStars(currentNote) {
  const c = $('#photo-admin-stars');
  c.innerHTML = '';
  for (let i = 1; i <= 5; i++) {
    const s = document.createElement('span');
    s.className = i <= currentNote ? 'on' : '';
    s.innerHTML = '<i class="fa-solid fa-star"></i>';
    s.addEventListener('click', async () => {
      try {
        await api('rate&f=' + encodeURIComponent(photoAdminCurrent.f) + '&n=' + i);
        photoAdminCurrent.r = i;
        renderPhotoAdminStars(i);
        // Reflect in the grid tile
        const tile = $('.tile[data-file="' + cssEscape(photoAdminCurrent.f) + '"]');
        if (tile) {
          const noteEl = tile.querySelector('.note');
          if (noteEl) {
            noteEl.dataset.r = i;
            noteEl.innerHTML = '<i class="fa-solid fa-star"></i> ' + i;
          }
        }
        setPhotoAdminStatus('Note enregistr?e.', 'ok');
      } catch (e) { setPhotoAdminStatus('Erreur: ' + e.message, 'err'); }
    });
    c.appendChild(s);
  }
}

// Arbre a proposer dans les dialogues Deplacer/Copier. Session ADMIN : arbre
// COMPLET (toutes familles) via ?all=1, pour pouvoir ranger une photo dans
// n'importe quel repertoire (le serveur autorise le move/copy d'un admin vers
// n'importe quel dossier d'albums/). Sinon : l'arbre du groupe courant. On ne
// touche PAS a treeData (colonne de gauche) : on renvoie une copie locale.
async function getMoveTree() {
  if (info && info.admin) {
    try {
      const d = await api('tree', { all: 1 });
      if (d && Array.isArray(d.tree)) return d.tree;
    } catch (_e) { /* repli silencieux sur l'arbre du groupe */ }
  }
  return treeData;
}

async function openMoveDialog() {
  if (!photoAdminCurrent) return;
  bulkMoveMode = false;  // single-photo mode
  bulkCopyMode = false;  // sinon un bulkCopy precedent detourne le clic vers doBulkCopy (selection vide -> "clic sans effet")
  $('#move-dlg-title').textContent = 'D\xE9placer vers...';
  const ms = $('#move-status'); if (ms) ms.textContent = '';
  const container = $('#move-tree');
  container.innerHTML = '';
  // Arbre (complet si super), aplati pour la clarte.
  const nodes = flattenInaccessible(await getMoveTree());
  container.appendChild(buildMoveTreeUL(nodes, dirname(photoAdminCurrent.f)));
  $('#move-dlg').showModal();
}

function dirname(p) { return p.substring(0, p.lastIndexOf('/')); }

function buildMoveTreeUL(nodes, sourceDir) {
  const ul = document.createElement('ul');
  for (const n of nodes) {
    const li = document.createElement('li');
    const row = document.createElement('div');
    row.className = 'row' + (n.open ? '' : ' no-access');
    row.innerHTML = '<i class="fa-solid fa-folder"></i> ' + escapeHtml(n.name);
    if (n.open && n.path !== sourceDir) {
      row.addEventListener('click', () => {
        if (bulkCopyMode)      doBulkCopy(n.path);
        else if (bulkMoveMode) doBulkMove(n.path);
        else                    doMove(n.path);
      });
    } else if (n.path === sourceDir) {
      row.style.opacity = '.4';
      row.title = 'Dossier source';
    }
    li.appendChild(row);
    if (n.kids && n.kids.length) li.appendChild(buildMoveTreeUL(n.kids, sourceDir));
    ul.appendChild(li);
  }
  return ul;
}

async function doMove(target) {
  if (!photoAdminCurrent) return;
  try {
    const r = await fetch('api.php?action=move_photo', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ f: photoAdminCurrent.f, target }),
    });
    if (!r.ok) {
      const j = await r.json().catch(() => ({}));
      throw new Error(j.error || ('HTTP ' + r.status));
    }
    $('#move-dlg').close();
    $('#photo-admin-dlg').close();
    await refreshViewInPlace();
  } catch (e) {
    // #move-dlg est au-dessus de #photo-admin-dlg : ecrire l'erreur DANS la
    // fenetre de deplacement, sinon elle est invisible (dialogue masque).
    const ms = $('#move-status');
    if (ms) ms.textContent = 'Erreur déplacement : ' + e.message;
    else setPhotoAdminStatus('Erreur déplacement : ' + e.message, 'err');
  }
}

// =============================================================================

// =============================================================================
// Upload (admin)
// =============================================================================

let uploadInput = null;
let uploadTarget = null;

function ensureUploadInput() {
  if (uploadInput) return uploadInput;
  uploadInput = document.createElement('input');
  uploadInput.type = 'file';
  uploadInput.multiple = true;
  uploadInput.accept = 'image/*,video/*';
  uploadInput.style.display = 'none';
  document.body.appendChild(uploadInput);
  // L'event handler recoit un Event (truthy) qui fausserait `filesArg ||
  // uploadInput.files` dans doUpload. On appelle sans argument pour qu'il
  // lise uploadInput.files comme prevu.
  uploadInput.addEventListener('change', () => doUpload());
  return uploadInput;
}

function triggerUpload(target) {
  uploadTarget = target;
  ensureUploadInput().click();
}

// Drag-and-drop upload: while in edit mode, dragging files over the content
// area shows an overlay; dropping uploads directly to the current folder.
function setupUploadDropZone() {
  const content = document.querySelector('#content');
  if (!content) return;
  const overlay = document.createElement('div');
  overlay.id = 'upload-overlay';
  overlay.innerHTML = '<div class="upload-overlay-inner">'
                    + '<i class="fa-solid fa-cloud-arrow-up"></i>'
                    + '<span>D\u00e9poser les fichiers pour les uploader</span>'
                    + '</div>';
  document.body.appendChild(overlay);

  let dragDepth = 0;
  const isUploadable = (ev) => {
    if (!editMode || !info?.admin || !currentDir) return false;
    // En frise, l'utilisateur peut ?tre sur des photos venant de plusieurs
    // dossiers : on n'a pas de cible d'upload claire. On d?sactive le drop.
    if (friseIsOpen()) return false;
    const dt = ev.dataTransfer;
    return !!(dt && dt.types && Array.from(dt.types).includes('Files'));
  };
  document.addEventListener('dragenter', (ev) => {
    if (!isUploadable(ev)) return;
    ev.preventDefault();
    if (dragDepth === 0) overlay.classList.add('on');
    dragDepth++;
  });
  document.addEventListener('dragleave', (ev) => {
    if (!isUploadable(ev)) return;
    dragDepth = Math.max(0, dragDepth - 1);
    if (dragDepth === 0) overlay.classList.remove('on');
  });
  document.addEventListener('dragover', (ev) => {
    if (!isUploadable(ev)) return;
    ev.preventDefault();  // required to allow drop
    ev.dataTransfer.dropEffect = 'copy';
  });
  document.addEventListener('drop', (ev) => {
    if (!isUploadable(ev)) return;
    ev.preventDefault();
    dragDepth = 0;
    overlay.classList.remove('on');
    const files = ev.dataTransfer.files;
    if (files && files.length) {
      uploadTarget = currentDir;
      doUpload(files);
    }
  });
}

async function doUpload(filesArg) {
  const files = filesArg || uploadInput.files;
  if (!files || !files.length || !uploadTarget) return;
  const target = uploadTarget;

  // PHP post_max_size and max_file_uploads can wreck big uploads (the whole
  // POST body gets discarded when oversized -> "target not found"). Send the
  // files in safe-sized batches: cap by file count AND by total bytes.
  const MAX_FILES_PER_BATCH = 8;
  // Synology DSM defaults to post_max_size = 32M. Stay well below.
  const MAX_BYTES_PER_BATCH = 24 * 1024 * 1024;  // 24 MB

  const batches = [];
  let cur = [], curSize = 0;
  for (const f of files) {
    const sz = f.size || 0;
    if (cur.length && (cur.length >= MAX_FILES_PER_BATCH || curSize + sz > MAX_BYTES_PER_BATCH)) {
      batches.push(cur);
      cur = []; curSize = 0;
    }
    cur.push(f);
    curSize += sz;
  }
  if (cur.length) batches.push(cur);

  const progressToast = flashToast('Upload en cours ...', 0);
  progressToast.classList.add('toast-blink');
  let totalAdded = 0, totalReplaced = 0, allErrors = [];
  try {
    for (let bi = 0; bi < batches.length; bi++) {
      if (batches.length > 1) {
        progressToast.textContent = 'Upload ' + (bi + 1) + '/' + batches.length + ' ...';
      }
      const fd = new FormData();
      fd.append('target', target);
      for (const f of batches[bi]) fd.append('files[]', f);
      const r = await fetch('api.php?action=upload_photo', {
        method: 'POST', credentials: 'same-origin', body: fd,
      });
      const j = await r.json().catch(() => ({}));
      if (!r.ok || j.error) throw new Error(j.error || ('HTTP ' + r.status));
      totalAdded    += (j.saved    || []).length;
      totalReplaced += (j.replaced || []).length;
      if (j.errors) allErrors = allErrors.concat(j.errors);
    }
    const parts = [];
    if (totalAdded)    parts.push(totalAdded    + ' photo' + (totalAdded    > 1 ? 's' : '') + ' ajout\u00e9e'  + (totalAdded    > 1 ? 's' : ''));
    if (totalReplaced) parts.push(totalReplaced + ' photo' + (totalReplaced > 1 ? 's' : '') + ' modifi\u00e9e' + (totalReplaced > 1 ? 's' : ''));
    let msg = parts.length ? parts.join(', ') : 'aucun changement';
    if (allErrors.length) {
      const first = allErrors[0];
      msg += ' / ' + allErrors.length + ' erreur: ' + (first.error || '?')
           + (first.name ? ' (' + first.name + ')' : '');
      console.warn('upload errors', allErrors);
    }
    progressToast.remove();
    flashToast(msg);
    if (currentDir === target) loadAlbum(currentDir);
    treeData = (await api('tree')).tree;
    renderTree(treeData, $('#tree'));
    if (currentDir) highlightTree(currentDir);
  } catch (e) {
    progressToast.remove();
    flashToast('Erreur upload: ' + e.message);
  } finally {
    uploadInput.value = '';
  }
}

// =============================================================================

let pendingAdminRedirect = false;

function setupAdminAuthDialog() {
  $('#admin-auth-cancel').addEventListener('click', () => {
    pendingAdminRedirect = false;
    $('#admin-auth-dlg').close();
  });
  $('#admin-auth-form').addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const pass = $('#admin-auth-input').value;
    try {
      const r = await fetch('api.php?action=auth_admin', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        credentials: 'same-origin',
        body: JSON.stringify({ pass }),
      });
      if (!r.ok) throw new Error('wrong password');
      info.admin = true;
      // Le deverrouillage prouve le mot de passe super : le serveur leve
      // test_mode, la session a donc le pouvoir super effectif.
      info.ever_super = true;
      info.super_power = true;
      applyAdminClass();
      $('#admin-auth-dlg').close();
      if (pendingAdminRedirect) {
        pendingAdminRedirect = false;
        window.location.href = $('#btn-admin-console').href;
        return;
      }
      if (currentDir) loadAlbum(currentDir);
      // Mode admin actif : re-rend l'arbre pour faire reapparaitre les
      // dossiers vides (utiles a l'admin pour ajouter des photos).
      if (treeData) renderTree(treeData, $('#tree'));
    } catch (_e) {
      $('#admin-auth-err').textContent = 'Mot de passe incorrect.';
      $('#admin-auth-err').hidden = false;
    }
  });

  // Clicking the toolbox while not admin should open the auth dialog and then
  // navigate to the admin console on success.
  const cons = $('#btn-admin-console');
  if (cons) {
    cons.addEventListener('click', (ev) => {
      if (!info?.admin) {
        ev.preventDefault();
        pendingAdminRedirect = true;
        $('#admin-auth-err').hidden = true;
        $('#admin-auth-input').value = '';
        $('#admin-auth-dlg').showModal();
        setTimeout(() => $('#admin-auth-input').focus(), 50);
      }
    });
  }
}

// Push group-specific opts into CSS variables (gap, etc.)
function applyOptsToCSS() {
  const root = document.documentElement;
  const o = info?.opts || {};
  // Spacing
  const gap = o.gap_miniature ?? o.marge_min ?? 4;
  root.style.setProperty('--grid-gap',   gap + 'px');
  root.style.setProperty('--grid-gap-v', gap + 'px');
  // Borders / frames
  root.style.setProperty('--tile-border-w',     (o.border_miniature ?? 0) + 'px');
  root.style.setProperty('--view-border-w',     (o.border_view ?? 0) + 'px');
  root.style.setProperty('--tile-border-color', o.border_color || 'transparent');
  root.style.setProperty('--tile-radius',       (o.border_radius ?? 4) + 'px');
  // La taille S/M choisie par l'utilisateur (persistee) prime sur le
  // thumb_max du groupe.
  root.style.setProperty('--thumb-max', albumSize + 'px');
}

// =============================================================================
// API
// =============================================================================

async function api(action, params = {}) {
  const qs = Object.entries(params).map(([k, v]) => `${k}=${encodeURIComponent(v)}`).join('&');
  const url = API + action + (qs ? '&' + qs : '');
  const r = await fetch(url, { credentials: 'same-origin' });
  if (!r.ok) {
    const j = await r.json().catch(() => ({}));
    throw new Error(j.error || `HTTP ${r.status}`);
  }
  return r.json();
}

// =============================================================================
// Filter panel
// =============================================================================

// Rend le panneau Filtre deplaceable via sa barre de titre. Position
// memorisee dans localStorage.
function setupFilterPanelDrag() {
  const panel  = $('#filter-panel');
  const handle = $('#filter-handle');
  if (!panel || !handle) return;
  // Restaure la derniere position si presente.
  const saved = localStorage.getItem('filter.pos');
  if (saved) {
    try {
      const { left, top } = JSON.parse(saved);
      panel.style.left = left + 'px';
      panel.style.top  = top  + 'px';
      panel.style.transform = 'none';
    } catch (_e) {}
  }
  let dragging = false;
  let startX = 0, startY = 0, startL = 0, startT = 0;
  handle.addEventListener('pointerdown', (ev) => {
    dragging = true;
    handle.setPointerCapture(ev.pointerId);
    // Bascule en coordonnees absolues si pas deja fait.
    const r = panel.getBoundingClientRect();
    panel.style.left = r.left + 'px';
    panel.style.top  = r.top  + 'px';
    panel.style.transform = 'none';
    startX = ev.clientX; startY = ev.clientY;
    startL = r.left;     startT = r.top;
    ev.preventDefault();
  });
  handle.addEventListener('pointermove', (ev) => {
    if (!dragging) return;
    const dx = ev.clientX - startX;
    const dy = ev.clientY - startY;
    let nl = startL + dx;
    let nt = startT + dy;
    // Clamp dans la viewport.
    const w = panel.offsetWidth, h = panel.offsetHeight;
    nl = Math.max(0, Math.min(window.innerWidth  - w, nl));
    nt = Math.max(0, Math.min(window.innerHeight - h, nt));
    panel.style.left = nl + 'px';
    panel.style.top  = nt + 'px';
  });
  const endDrag = (ev) => {
    if (!dragging) return;
    dragging = false;
    try { handle.releasePointerCapture(ev.pointerId); } catch (_e) {}
    localStorage.setItem('filter.pos', JSON.stringify({
      left: parseInt(panel.style.left, 10),
      top:  parseInt(panel.style.top,  10),
    }));
  };
  handle.addEventListener('pointerup', endDrag);
  handle.addEventListener('pointercancel', endDrag);
}

function filterIsActive() {
  // Types : actif si AU MOINS UN type est decoche (pas le defaut "tout coche").
  const typesActive = !(filterState.typeImg && filterState.typeAnim && filterState.typeVid && filterState.typeDoc);
  const noteActive  = !!(info && info.note_min && info.note_min > 0);
  return !!(filterState.dateFrom || filterState.dateTo || filterState.noDate || filterState.noGps || byUpdateActive() || filterState.kw.size || typesActive || noteActive);
}

// "Filtrer sur la date de mise a jour" filtre a lui seul (photos modifiees
// apres leur ajout), sauf si "sans date EXIF" desactive les criteres de date.
function byUpdateActive() {
  return !!(filterState.byUpdate && !filterState.noDate);
}

// Filtre "partageable" : criteres du panneau (dates, mots-cles, types). La
// note minimum (etoiles) est ignoree : elle vaut 3 par defaut, et sinon les
// boutons Partager de la topbar / frise ne donneraient jamais le lien normal
// de l'album (navigation dans la famille).
function shareFilterIsActive() {
  const typesActive = !(filterState.typeImg && filterState.typeAnim && filterState.typeVid && filterState.typeDoc);
  return !!(filterState.dateFrom || filterState.dateTo || filterState.noDate || filterState.noGps || byUpdateActive() || filterState.kw.size || typesActive);
}

// Met a jour le visuel "filtre actif" (or sur l'icone) sans rerendre la grille.
function refreshFilterActiveState() {
  const btn = $('#btn-filter');
  if (btn) btn.classList.toggle('active', filterIsActive());
}

async function toggleFilterPanel() {
  const p = $('#filter-panel');
  if (p.hidden) {
    p.hidden = false;
    // Affiche/cache le checkbox de scope selon qu'on est dans un dossier
    // (la frise n'a pas de dossier courant utile, on cache la case).
    syncFilterKwScopeUI();
    // Le filtre doit operer sur TOUT l'album (toutes les photos accessibles),
    // pas seulement sur le dossier courant. friseItems contient deja la
    // liste globale ; on la charge si elle est vide.
    if (!friseItems.length) {
      try {
        const data = await api('frise');
        friseItems = data.items || [];
      } catch (_e) { /* on continue avec ce qu'on a */ }
    }
    rebuildFilterKwList();
    initFilterDateBounds();
    syncFilterDateState();
    syncFilterTypesBox();
  } else {
    p.hidden = true;
  }
}

function syncFilterKwScopeUI() {
  const wrap = document.querySelector('.filter-kw-scope');
  if (!wrap) return;
  // Option de groupe "filtre seulement sur cet album" (opts.filter_album_only,
  // config admin) : la ligne "Seulement cet album / toute la base" reste
  // affichee mais cochee et grisee : le scope est verrouille sur l'album pour
  // TOUS (y compris admin). Le serveur ignore aussi all=1 pour ce groupe, de
  // sorte qu'un partage externe ne puisse pas atteindre les photos d'autres familles.
  const lockAlbum = !!(info && info.opts && info.opts.filter_album_only);
  // Sinon la ligne "toute la base" (decoche) est offerte a TOUTE session
  // authentifiee (admin comme non-admin) : un detenteur du mot de passe d'une
  // famille peut filtrer sur toute la collection, coherent avec le diaporama
  // "toute la collection" deja ouvert a tous. Le serveur (search_kw / iptc_kw)
  // ouvre le scope all=1 au meme public ; les miniatures cross-album passent
  // par &all=1. Le verrou par groupe (filter_album_only) est le seul garde-fou.
  const cb = $('#filter-kw-scope-current');
  wrap.style.display = '';
  wrap.classList.toggle('disabled', lockAlbum);
  wrap.title = lockAlbum ? 'Recherche limit\xE9e \xE0 cet album (option du groupe)' : '';
  cb.disabled = lockAlbum;
  if (lockAlbum && !_filterKwScopeCurrent) {
    // Groupe verrouille : on force le scope album.
    _filterKwScopeCurrent = true;
    cb.checked = true;
  }
}

// Grise les inputs Du/Au quand "Photos sans date EXIF uniquement" est coche
// (ces deux criteres sont exclusifs : on ne filtre pas par plage si on
// veut justement les images SANS date).
function syncFilterDateState() {
  const cb = $('#filter-no-date');
  if (!cb) return;
  const noDate = cb.checked;
  const fromEl = $('#filter-date-from');
  const toEl   = $('#filter-date-to');
  const updEl  = $('#filter-by-update');
  if (fromEl) fromEl.disabled = noDate;
  if (toEl)   toEl.disabled   = noDate;
  const goEl = $('#filter-date-go');
  if (goEl)   goEl.disabled   = noDate;
  if (updEl)  updEl.disabled  = noDate;
  document.querySelector('.filter-dates')?.classList.toggle('disabled', noDate);
  document.querySelector('.filter-by-update')?.classList.toggle('disabled', noDate);
}

// Bouton Go mis en evidence tant que Du/Au saisis ne sont pas appliques.
function setFilterDatePending(on) {
  $('#filter-date-go')?.classList.toggle('pending', !!on);
}

// Go / Entree : applique les dates saisies dans Du/Au.
function applyFilterDates() {
  if ($('#filter-no-date').checked) return;
  filterState.dateFrom = $('#filter-date-from').value;
  filterState.dateTo   = $('#filter-date-to').value;
  setFilterDatePending(false);
  applyFilter();
}

// Dates Du/Au (filterState) en place avant de cocher "Filtrer sur la date de
// mise a jour", restituees au decochage. null = rien a restituer.
let _datesBeforeByUpdate = null;

// Date locale (pas UTC) -> 'YYYY-MM-DD', format des inputs type=date.
function dateToYMD(d) {
  const m = String(d.getMonth() + 1).padStart(2, '0');
  const day = String(d.getDate()).padStart(2, '0');
  return `${d.getFullYear()}-${m}-${day}`;
}

// Date utilisee par le filtre "date de mise a jour" : date d'ARRIVEE de la
// photo dans la base (added), pas sa derniere modification. Pas de repli sur
// la mtime : les dates anterieures au 24/10/2026 ont ete videes expres (0 =
// exclue du filtre).
function itemUpdateTs(it) {
  return it.ad || 0;
}

// Pr?-remplit les inputs Du/Au avec la date min/max des items disponibles.
// N'?crase pas une valeur d?j? choisie par l'utilisateur (filterState.*).
// On NE pose PAS d'attributs min/max sur les inputs : sinon le navigateur
// bloque le date picker ? la plage (et si min==max seul le s?lecteur ann?e
// reste cliquable).
function initFilterDateBounds() {
  // Source globale : friseItems contient toutes les photos accessibles de
  // l'album (peu importe le dossier courant). Fallback sur currentItems si
  // pas encore charge.
  const source = friseItems.length ? friseItems : currentItems;
  // Si au moins une image a une date EXIF (ts), on calcule min/max sur ces
  // dates EXIF uniquement (les images sans EXIF sont ignorees). Sinon
  // fallback sur le mtime (t) pour toutes.
  // En mode "date de mise a jour", bornes sur la date d'ajout.
  const byUpdate = filterState.byUpdate;
  const hasExif = !byUpdate && source.some(it => it.ts);
  let minTs = Infinity, maxTs = -Infinity;
  for (const it of source) {
    const t = byUpdate ? itemUpdateTs(it) : hasExif ? it.ts : (it.t || 0);
    if (!t) continue;
    if (t < minTs) minTs = t;
    if (t > maxTs) maxTs = t;
  }
  const fromEl = $('#filter-date-from');
  const toEl   = $('#filter-date-to');
  fromEl.removeAttribute('min'); fromEl.removeAttribute('max');
  toEl.removeAttribute('min');   toEl.removeAttribute('max');
  let minStr = '', maxStr = '';
  if (minTs !== Infinity) {
    const tsToYMD = (ts) => {
      const d = new Date(ts * 1000);
      // Date locale (pas UTC) pour ne pas se d?caler ? cause du fuseau.
      const y = d.getFullYear();
      const m = String(d.getMonth() + 1).padStart(2, '0');
      const day = String(d.getDate()).padStart(2, '0');
      return `${y}-${m}-${day}`;
    };
    minStr = tsToYMD(minTs);
    maxStr = tsToYMD(maxTs);
  }
  // Si l'utilisateur a deja une valeur dans filterState, on la preserve
  // (ne pas ecraser son choix a chaque reouverture du panneau). Sinon on
  // initialise au min/max de l'album pour donner un point de depart visible.
  fromEl.value = filterState.dateFrom || minStr;
  toEl.value   = filterState.dateTo   || maxStr;
  // Les champs refletent de nouveau le filtre applique.
  setFilterDatePending(false);
}

// Limite par defaut : au-dela on cache derriere "Tout afficher" pour ne pas
// noyer l'utilisateur dans une liste de 200+ mots-cles.
const FILTER_KW_VISIBLE_DEFAULT = 50;
let _filterKwShowAll = false;
let _filterKwSearch = '';

// skipApply : ne PAS relancer applyFilter() apres avoir nettoye les mots-cles
// obsoletes. Le changement de scope (case "seulement cet album") s'en sert pour
// rester seul maitre de l'appel a applyFilter -- sinon un double applyFilter
// (celui-ci + celui du handler) provoque une course qui re-affiche la grille
// perimee au lieu de restaurer le dossier.
async function rebuildFilterKwList(skipApply = false) {
  // Source : TOUS les kw de l'album (groupe), pas juste le dossier courant.
  // Une seule requete SQL serveur (~10ms a 30k photos).
  const allKw = await fetchAlbumIptcKw();

  // Compteurs : toujours ceux du serveur, calcules sur le meme perimetre
  // que la recherche (album du groupe, ou toute la base en mode decoche).
  const counts = _albumKwCache.kwCounts
    ? new Map(Object.entries(_albumKwCache.kwCounts))
    : new Map();

  // Nettoyage : si un mot-cle coche dans le filtre n'existe plus nulle part
  // dans l'album (suppression IPTC bulk par ex), on le retire automatiquement
  // de filterState.kw -- sinon le filtre resterait actif et la grille
  // resterait vide. NB: on compare a allKw (scope album complet).
  let cleaned = false;
  const allKwSet = new Set(allKw);
  for (const k of [...filterState.kw]) {
    if (!allKwSet.has(k)) { filterState.kw.delete(k); cleaned = true; }
  }

  // Liste : tous les kw de l'album, tries alphabetiquement (insensible casse
  // et accents). Les kw selectionnes restent toujours en tete pour rester
  // visibles meme si la liste est tronquee.
  let list = allKw.map(kw => [kw, counts.get(kw) || 0])
                  .sort((a, b) => {
                    const sa = filterState.kw.has(a[0]) ? 1 : 0;
                    const sb = filterState.kw.has(b[0]) ? 1 : 0;
                    if (sa !== sb) return sb - sa;
                    return a[0].localeCompare(b[0], 'fr', { sensitivity: 'base' });
                  });

  // Filtre par texte (saisie de recherche).
  if (_filterKwSearch) {
    const q = _filterKwSearch.toLowerCase();
    list = list.filter(([kw]) => kw.toLowerCase().includes(q)
                                  || filterState.kw.has(kw));  // garde les coches
  }
  const totalCount = list.length;
  const truncated = !_filterKwShowAll && !_filterKwSearch && totalCount > FILTER_KW_VISIBLE_DEFAULT;
  const visibleList = truncated ? list.slice(0, FILTER_KW_VISIBLE_DEFAULT) : list;

  // Toggle OU/ET visible seulement si au moins 2 mots-cles disponibles.
  const modeWrap = document.querySelector('.filter-kw-mode');
  if (modeWrap) modeWrap.style.display = totalCount > 1 ? '' : 'none';
  const searchInput = $('#filter-kw-search');
  if (searchInput) searchInput.style.display = allKw.length > FILTER_KW_VISIBLE_DEFAULT ? '' : 'none';

  const wrap = $('#filter-kw-list');
  wrap.innerHTML = '';
  if (!visibleList.length) {
    wrap.innerHTML = '<span style="color:var(--fg3);font-size:12px;">'
      + (_filterKwSearch ? 'Aucun mot-cl\xE9 ne correspond' : 'Aucun mot-cle IPTC dans cet album')
      + '</span>';
  } else {
    for (const [kw, n] of visibleList) {
      const tag = document.createElement('button');
      tag.type = 'button';
      tag.className = 'filter-kw-tag' + (filterState.kw.has(kw) ? ' on' : '');
      tag.textContent = kw + (n > 0 ? ' (' + n + ')' : '');
      tag.dataset.kw = kw;
      tag.addEventListener('click', () => {
        if (filterState.kw.has(kw)) filterState.kw.delete(kw);
        else filterState.kw.add(kw);
        tag.classList.toggle('on');
        applyFilter();
      });
      wrap.appendChild(tag);
    }
    // Bouton "Tout afficher" si liste tronquee
    if (truncated) {
      const more = document.createElement('button');
      more.type = 'button';
      more.className = 'filter-kw-more';
      more.textContent = '+ ' + (totalCount - FILTER_KW_VISIBLE_DEFAULT) + ' autres...';
      more.addEventListener('click', () => {
        _filterKwShowAll = true;
        rebuildFilterKwList();
      });
      wrap.appendChild(more);
    } else if (_filterKwShowAll && totalCount > FILTER_KW_VISIBLE_DEFAULT) {
      // Bouton "Reduire"
      const less = document.createElement('button');
      less.type = 'button';
      less.className = 'filter-kw-more';
      less.textContent = 'Reduire';
      less.addEventListener('click', () => {
        _filterKwShowAll = false;
        rebuildFilterKwList();
      });
      wrap.appendChild(less);
    }
  }
  // Si on a nettoye des kw obsoletes, on rafraichit la grille pour refleter
  // le nouveau filtre (potentiellement vide). skipApply : l'appelant s'en charge.
  if (cleaned && !skipApply) applyFilter();
  // Maintenant que _albumKwCache.types est peuple, on (re)synchronise le
  // fieldset des types. C'est l'endroit le plus fiable pour le faire car
  // on est sur que le fetch est termine.
  syncFilterTypesBox();
}

function clearFilter() {
  filterState.dateFrom = '';
  filterState.dateTo = '';
  filterState.noDate = false;
  filterState.noGps = false;
  filterState.byUpdate = false;
  _datesBeforeByUpdate = null;
  filterState.kw.clear();
  filterState.typeImg = filterState.typeAnim = filterState.typeVid = filterState.typeDoc = true;
  _filterKwScopeCurrent = true;
  $('#filter-kw-scope-current').checked = true;
  _albumKwCache = { dir: null, kw: [], types: null };
  $('#filter-date-from').value = '';
  $('#filter-date-to').value = '';
  $('#filter-no-date').checked = false;
  $('#filter-no-gps').checked = false;
  $('#filter-by-update').checked = false;
  $('#filter-type-img').checked  = true;
  $('#filter-type-anim').checked = true;
  $('#filter-type-vid').checked  = true;
  $('#filter-type-doc').checked  = true;
  rebuildFilterKwList();
  // Repopule Du/Au avec min/max des items (pas vides apr?s reset).
  initFilterDateBounds();
  syncFilterDateState();
  syncFilterTypesBox();
  // Reinitialise aussi le filtre note (cote serveur + UI etoiles).
  if (info && info.note_min > 0) {
    api('note_min', { n: 0 }).then(r => {
      info.note_min = r.note_min;
      renderNoteFilter();
      refreshFilterActiveState();
      // Recharge album + tree (les compteurs depandent du filtre note).
      api('tree').then(d => { treeData = d.tree; renderTree(treeData, $('#tree')); });
      if (currentDir) loadAlbum(currentDir).then(() => highlightTree(currentDir));
      if (friseIsOpen()) api('frise').then(d => { friseItems = d.items || []; renderFrise(); });
    }).catch(e => showError(e.message));
  }
  applyFilter();
}

function itemMatchesFilter(it) {
  // Sans localisation : pas de lat/lng.
  if (filterState.noGps && typeof it.lat === 'number' && typeof it.lng === 'number') return false;
  // Date EXIF: on dispose de it.ts (timestamp UNIX) si dispo.
  if (filterState.noDate) {
    if (it.ts) return false;
  } else {
    // Date comparee a Du/Au : EXIF, ou date d'ajout si "date de mise a jour".
    const ts = filterState.byUpdate ? itemUpdateTs(it) : it.ts;
    if (filterState.dateFrom) {
      if (!ts) return false;
      const fromTs = Math.floor(new Date(filterState.dateFrom + 'T00:00:00').getTime() / 1000);
      if (ts < fromTs) return false;
    }
    if (filterState.dateTo) {
      if (!ts) return false;
      const toTs = Math.floor(new Date(filterState.dateTo + 'T23:59:59').getTime() / 1000);
      if (ts > toTs) return false;
    }
  }
  // Mots-cl?s IPTC.
  if (filterState.kw.size) {
    const kw = it.kw || [];
    if (filterState.kwMode === 'and') {
      for (const k of filterState.kw) if (!kw.includes(k)) return false;
    } else {  // or
      let any = false;
      for (const k of filterState.kw) if (kw.includes(k)) { any = true; break; }
      if (!any) return false;
    }
  }
  // Types de fichiers (4 categories disjointes : img / anim / vid / doc).
  const isVid  = !!it.v;
  const isAnim = !!it.anim;
  const isDoc  = !!it.doc;
  const isImg  = !isVid && !isAnim && !isDoc;
  if (isImg  && !filterState.typeImg)  return false;
  if (isAnim && !filterState.typeAnim) return false;
  if (isVid  && !filterState.typeVid)  return false;
  if (isDoc  && !filterState.typeDoc)  return false;
  return true;
}

function applyFilter() {
  $('#btn-filter').classList.toggle('active', filterIsActive());

  // Recherche serveur : mots-cles selectionnes (dans tout l'album du groupe si
  // "Seulement cet album" est coche, sinon toute la base), OU case decochee
  // avec n'importe quel autre critere (dates, sans date, types...) : le filtre
  // porte alors sur toute la base et pas seulement le dossier affiche. Les
  // groupes verrouilles (filter_album_only) ont la case forcee cochee.
  // En frise on garde le filtrage client (friseItems couvre deja l'album).
  const searchServer = filterState.kw.size || (!_filterKwScopeCurrent && shareFilterIsActive());
  if (searchServer && !friseIsOpen()) {
    searchAllDb();
    return;
  }

  // Apres une recherche par mots-cles : si plus aucun kw selectionne, on
  // recharge le dossier courant (la grille montrait les resultats de
  // recherche, pas le contenu du dossier).
  if (_searchWasActive && !friseIsOpen()) {
    _searchWasActive = false;
    // Le filtre n'est plus actif : on efface le compteur de recherche (sinon
    // il reste fige sur "N photo(s) trouvee(s) dans toute la base").
    $('#filter-count').textContent = '';
    if (currentDir) {
      loadAlbum(currentDir);
      refreshTreeWithFilter();
      return;
    }
  }

  // Album : re-render la grille avec items filtr?s.
  if (currentItems.length) {
    const filtered = filterIsActive() ? currentItems.filter(itemMatchesFilter) : currentItems;
    renderGrid(filtered);
  }
  // Frise : re-render avec items filtr?s.
  if (friseIsOpen() && friseItems.length) {
    renderFrise();
  }
  // Compteur du panneau.
  if (!$('#filter-panel').hidden) {
    const src = friseIsOpen() ? friseItems : currentItems;
    const filtered = filterIsActive() ? src.filter(itemMatchesFilter) : src;
    $('#filter-count').textContent = filterIsActive() ? `${filtered.length} / ${src.length}` : '';
  }
  // Arbre : recompte c?t? serveur en passant les param?tres du filtre.
  refreshTreeWithFilter();
}

let _searchAllDbPending = null;
// Compteur de "generation" des recherches : chaque runSearchNow capture la
// generation courante au demarrage ; si une operation plus recente survient
// (nouvelle recherche, changement de scope, chargement de dossier), on
// increment _searchGen et la reponse de la recherche en vol est ignoree a son
// retour — sinon une recherche "toute la base" lancee avant un re-cochage se
// resout apres et ecrase la grille de l'album (bug : impossible de revenir a
// l'album apres avoir decoche/coche "seulement cet album").
let _searchGen = 0;
// Vrai tant que la grille affiche des resultats de recherche (et non le
// contenu du dossier courant) — sert a restaurer le dossier au retrait du
// dernier mot-cle.
let _searchWasActive = false;
let _gridShown = [];  // items actuellement affiches dans la grille (cf. shareSelection)
async function searchAllDb() {
  if (_searchAllDbPending) clearTimeout(_searchAllDbPending);
  _searchAllDbPending = setTimeout(() => {
    _searchAllDbPending = null;
    runSearchNow();
  }, 300);
}

// Execute la recherche immediatement (sans le debounce de searchAllDb).
// Retourne une promesse pour pouvoir l'attendre (ex. apres une edition EXIF,
// on rejoue la recherche EN PLACE pour rester sur l'ecran affiche).
async function runSearchNow() {
  const gen = ++_searchGen;
  const params = {
    kw:     [...filterState.kw].join(','),
    kwMode: filterState.kwMode,
  };
  if (!_filterKwScopeCurrent) params.all = '1';
  if (filterState.dateFrom) params.dateFrom = filterState.dateFrom;
  if (filterState.dateTo)   params.dateTo   = filterState.dateTo;
  if (filterState.noDate)   params.noDate   = '1';
  if (filterState.noGps)    params.noGps    = '1';
  if (filterState.byUpdate) params.byUpdate = '1';
  if (!(filterState.typeImg && filterState.typeAnim && filterState.typeVid && filterState.typeDoc)) {
    const t = [];
    if (filterState.typeImg)  t.push('img');
    if (filterState.typeAnim) t.push('anim');
    if (filterState.typeVid)  t.push('vid');
    if (filterState.typeDoc)  t.push('doc');
    params.types = t.join(',');
  }
  try {
    $('#filter-count').textContent = 'Recherche…';
    const r = await api('search_kw', params);
    // Recherche superseded (nouveau scope / nouvelle recherche / chargement de
    // dossier entre-temps) : on ignore cette reponse pour ne pas ecraser la
    // grille avec un resultat perime.
    if (gen !== _searchGen) return;
    const items = r.items || [];
    currentItems = items;
    // La grille montre desormais un resultat de recherche ; en scope "toute la
    // base" les photos peuvent etre hors du groupe -> thumbs/photos via &all=1.
    _gridAllScope = !_filterKwScopeCurrent;
    _searchWasActive = true;
    renderGrid(items);
    $('#filter-count').textContent = `${items.length} photo(s) trouvée(s) dans `
      + (_filterKwScopeCurrent ? `l'album` : `toute la base`);
  } catch (e) {
    $('#filter-count').textContent = 'Erreur : ' + e.message;
  }
}

// Refait l'appel api/tree avec les param?tres du filtre courant pour que
// les comptes par dossier refl?tent le filtre actif.
let _treeFilterPending = null;
async function refreshTreeWithFilter() {
  // Debounce pour ?viter d'encha?ner les requ?tes pendant la frappe.
  if (_treeFilterPending) clearTimeout(_treeFilterPending);
  _treeFilterPending = setTimeout(async () => {
    _treeFilterPending = null;
    const params = {};
    if (filterState.dateFrom) params.dateFrom = filterState.dateFrom;
    if (filterState.dateTo)   params.dateTo   = filterState.dateTo;
    if (filterState.noDate)   params.noDate   = '1';
    if (filterState.noGps)    params.noGps    = '1';
    if (filterState.byUpdate) params.byUpdate = '1';
    if (filterState.kw.size) {
      params.kw = [...filterState.kw].join(',');
      params.kwMode = filterState.kwMode;
    }
    // Types : envoye uniquement si au moins un est decoche (sinon redondant).
    if (!(filterState.typeImg && filterState.typeAnim && filterState.typeVid && filterState.typeDoc)) {
      const t = [];
      if (filterState.typeImg)  t.push('img');
      if (filterState.typeAnim) t.push('anim');
      if (filterState.typeVid)  t.push('vid');
      if (filterState.typeDoc)  t.push('doc');
      params.types = t.join(',');
    }
    try {
      const r = await api('tree', params);
      treeData = r.tree;
      renderTree(treeData, $('#tree'));
      if (currentDir) highlightTree(currentDir);
    } catch (_e) {}
  }, 200);
}

// En mode admin, cliquer le titre du groupe ouvre un select listant tous les
// groupes (super-admin uniquement). S?lectionner un autre groupe navigue vers
// son URL avec son mot de passe utilisateur.
async function onTitleClick() {
  if (!info || !info.admin) return;
  const h1 = $('#album-title');
  if (h1.querySelector('select')) return;  // d?j? ouvert
  let groups;
  try {
    const r = await fetch('admin_api.php?action=groups', { credentials: 'same-origin' });
    if (!r.ok) {
      flashToast('R?serv? au super-admin');
      return;
    }
    groups = (await r.json()).groups || [];
  } catch (e) {
    flashToast('Erreur : ' + e.message);
    return;
  }
  const original = h1.textContent;
  const byKey = new Map();
  const sel = document.createElement('select');
  sel.className = 'title-select';
  for (const g of groups) {
    byKey.set(g.key, g);
    const o = document.createElement('option');
    o.value = g.key;
    o.textContent = g.title || g.key;
    if (g.key === info.group) o.selected = true;
    sel.appendChild(o);
  }
  sel.addEventListener('change', async () => {
    const g = byKey.get(sel.value);
    if (!g) return;
    // Pr?-?l?ve le mode admin sur le groupe cible (c?t? super-admin) afin de
    // ne pas reperdre le cadenas en arrivant.
    try { await fetch('admin_api.php?action=unlock&key=' + encodeURIComponent(g.key), { credentials: 'same-origin' }); } catch (_e) {}
    const cleanPath = location.pathname.replace(/index\.php$/, '');
    location.href = location.origin + cleanPath + '?p=' + encodeURIComponent(g.user_pass || '');
  });
  sel.addEventListener('blur', () => { h1.textContent = original; });
  sel.addEventListener('keydown', (ev) => {
    if (ev.key === 'Escape') { h1.textContent = original; }
  });
  h1.textContent = '';
  h1.appendChild(sel);
  sel.focus();
}

function showError(msg) {
  $('#empty').textContent = 'Erreur: ' + msg;
  $('#empty').hidden = false;
}

// =============================================================================
// Note filter (top-right stars)
// =============================================================================

function renderNoteFilter() {
  // Deux widgets synchronises sur info.note_min :
  //  - #note-filter : 5 etoiles dans le bandeau, a gauche du bouton filtre
  //    (acces rapide : cliquer l'etoile N = photos notees >= N uniquement).
  //  - #filter-note-stars : 5 etoiles dans le panneau de filtrage.
  const top = $('#note-filter');
  const row = $('#filter-note-row');
  const el  = $('#filter-note-stars');

  if (top) {
    top.innerHTML = '';
    // En mode collection : aucune photo a filtrer (renderCollectionLanding
    // le cache aussi, mais on couvre les re-renders ulterieurs).
    top.hidden = !!info.collection;
    if (!top.hidden) buildNoteStars(top, 5);
  }

  if (!el || !row) return;
  el.innerHTML = '';
  row.hidden = false;
  buildNoteStars(el, 5);
}

// Remplit `el` avec `max` etoiles cliquables refletant info.note_min.
function buildNoteStars(el, max) {
  for (let i = 1; i <= max; i++) {
    const s = document.createElement('span');
    s.className = 'nf-star' + (i <= info.note_min ? ' on' : '');
    s.innerHTML = '<i class="fa-solid fa-star"></i>';
    // Toggle = recliquer sur l'etoile active reduit le filtre. Pour les
    // admins, 0 = afficher TOUT (y compris les photos non notees). Pour
    // les non-admins, le niveau minimum reste 1.
    const canZero = !!(info && info.admin);
    s.title = 'Afficher les photos avec note >= ' + i
            + (info.note_min === i
                ? (canZero ? ' (recliquer = afficher tout)' : '')
                : '');
    s.addEventListener('click', async () => {
      const isActive = (info.note_min === i);
      const target = isActive ? (canZero ? 0 : i) : i;
      if (isActive && target === i) return;  // non-admin sur sa note active : no-op
      try {
        const r = await api('note_min', { n: target });
        info.note_min = r.note_min;
        renderNoteFilter();
        // Met a jour l'etat actif du bouton filtre (or si filtre actif).
        if (typeof refreshFilterActiveState === 'function') refreshFilterActiveState();
        treeData = (await api('tree')).tree;
        renderTree(treeData, $('#tree'));
        if (currentDir) {
          await loadAlbum(currentDir);
          highlightTree(currentDir);
        }
        if (friseIsOpen()) {
          const data = await api('frise');
          friseItems = data.items || [];
          renderFrise();
        }
      } catch (e) { showError(e.message); }
    });
    el.appendChild(s);
  }
}

// =============================================================================
// Tree
// =============================================================================

function renderTree(nodes, parent) {
  parent.innerHTML = '';
  // Promote accessible subtrees: skip nodes the user can't open and surface
  // their accessible descendants up to the root level.
  parent.appendChild(buildTreeUL(flattenInaccessible(nodes), 0));
  adjustSidebarWidth();
}

// Measure the natural width of the visible tree content and resize the
// sidebar grid track. We clone the tree off-DOM with no width constraint
// so the measurement reflects content's natural width regardless of grid.
function adjustSidebarWidth() {
  const tree = document.querySelector('#tree');
  if (!tree) return;
  requestAnimationFrame(() => {
    const clone = tree.cloneNode(true);
    // Drop hidden subtrees from the clone so we measure only what's visible.
    clone.querySelectorAll('ul').forEach(ul => {
      // Match the live tree's display state.
      const path = (() => {
        // Find the same UL in the live tree by its parent li's data-path.
        const liEl = ul.parentElement;
        return liEl && liEl.dataset ? liEl.dataset.path : null;
      })();
      if (!path) return;
      const live = tree.querySelector('li[data-path="' + CSS.escape(path) + '"] > ul');
      if (live && live.style.display === 'none') ul.remove();
    });
    // Style the clone so it expands to natural content width off-screen.
    clone.style.cssText = 'position:absolute;left:-9999px;top:0;visibility:hidden;width:max-content;max-width:none;';
    clone.querySelectorAll('.name').forEach(n => {
      n.style.overflow = 'visible';
      n.style.textOverflow = 'clip';
    });
    document.body.appendChild(clone);
    const w = Math.ceil(clone.getBoundingClientRect().width);
    clone.remove();
    if (w > 0) {
      const fw = Math.min(260, Math.max(150, w + 12));
      document.documentElement.style.setProperty('--sidebar-w', fw + 'px');
    }
  });
}

function flattenInaccessible(nodes) {
  // En mode utilisateur (cadenas ferme = pas admin) : on cache aussi les
  // dossiers dont le total recursif est 0 (rien a montrer suite au filtre,
  // a la note minimum, ou simplement vide). En mode admin on garde tout
  // pour permettre la navigation et l'ajout de photos dans les dossiers vides.
  const isAdmin = !!(info && info.admin);
  const out = [];
  for (const n of nodes) {
    const kids = flattenInaccessible(n.kids || []);
    if (n.open) {
      // Hors admin : ignore les dossiers vides (et leurs descendants vides,
      // deja filtres recursivement par cet appel sur kids).
      const total = (typeof n.total === 'number') ? n.total : (n.count || 0);
      if (!isAdmin && total === 0 && kids.length === 0) continue;
      out.push({ ...n, kids });
    } else {
      // Inaccessible parent: drop it, lift its accessible descendants up.
      out.push(...kids);
    }
  }
  return out;
}

// Breadcrumb that skips inaccessible ancestors. Returns an array of segment
// names from the topmost accessible ancestor down to (excluding) the leaf.
function visibleBreadcrumb(dir) {
  const segments = dir.replace(/^albums\//, '').split('/');
  // Find the index of the first ancestor (in path order) that's accessible
  // by walking the tree.
  let cursor = treeData || [];
  let pathSoFar = 'albums';
  let firstOpenIdx = -1;
  for (let i = 0; i < segments.length; i++) {
    pathSoFar += '/' + segments[i];
    const node = (cursor || []).find(n => n.path === pathSoFar);
    if (!node) break;
    if (node.open && firstOpenIdx === -1) firstOpenIdx = i;
    cursor = node.kids;
  }
  if (firstOpenIdx === -1) return [];
  return segments
    .slice(firstOpenIdx, segments.length - 1)
    .map(s => s.replace(/^[0-9]+:/, '').replace(/_/g, ' '));
}

function buildTreeUL(nodes, depth) {
  const ul = document.createElement('ul');
  for (const n of nodes) ul.appendChild(buildTreeNode(n, depth));
  return ul;
}

// Etat ouvert/ferme des branches, persiste pendant la session pour ne pas
// que l'utilisateur retrouve son arbre tout referme apres chaque
// rafraichissement (ex: filtre, suppression, ajout, etc.).
const _treeOpenPaths = new Set();

function buildTreeNode(n, depth) {
  const li = document.createElement('li');
  li.dataset.path = n.path;

  const row = document.createElement('div');
  row.className = 'row' + (n.open ? '' : ' no-access');

  const hasKids = n.kids && n.kids.length > 0;
  const toggle = document.createElement('span');
  toggle.className = 'toggle';
  toggle.innerHTML = hasKids ? '<i class="fa-solid fa-caret-right"></i>' : '';
  row.appendChild(toggle);

  const name = document.createElement('span');
  name.className = 'name';
  name.textContent = n.name;
  name.title = n.name;  // full name on hover when truncated
  row.appendChild(name);

  // NEW dot (after the name): use the recursive "newest" so a parent gets
  // the dot when any descendant has recent photos.
  const newAge = n.new_rec || n.new;
  if (newAge && !info?.opts?.paNew) {
    const dot = document.createElement('span');
    dot.className = 'new-dot new-' + newAge;
    const nc = n.new_count_rec || n.new_count || 0;
    dot.title = nc > 0
      ? (nc + ' photo' + (nc > 1 ? 's' : '') + ' r\u00e9cente' + (nc > 1 ? 's' : '') + ' (' + newAge + ' mois ou moins)')
      : ('Photos r\u00e9centes (' + newAge + ' mois ou moins)');
    row.appendChild(dot);
  }

  // Count: prefer the recursive total so closed parents reveal the size of
  // their subtree. Direct count is shown as a tooltip when it differs.
  const total = (typeof n.total === 'number') ? n.total : n.count;
  if (n.open && total > 0) {
    const c = document.createElement('span');
    c.className = 'count';
    c.textContent = total;
    if (total !== n.count) {
      c.title = n.count + ' direct, ' + total + ' avec sous-dossiers';
    }
    row.appendChild(c);
  }

  li.appendChild(row);

  let sub = null;
  if (hasKids) {
    sub = buildTreeUL(n.kids, depth + 1);
    // Etat initial : si l'utilisateur a deja ouvert ce noeud avant un
    // re-render (filtre, etc.), on le restaure. Sinon defaut : top-level
    // ouvert, le reste ferme.
    const wasOpen = _treeOpenPaths.has(n.path) || depth < 1;
    sub.style.display = wasOpen ? '' : 'none';
    toggle.innerHTML = wasOpen
      ? '<i class="fa-solid fa-caret-down"></i>'
      : '<i class="fa-solid fa-caret-right"></i>';
    li.appendChild(sub);
  }

  const toggleSub = (ev) => {
    if (ev) ev.stopPropagation();
    if (!sub) return;
    const open = sub.style.display !== 'none';
    sub.style.display = open ? 'none' : '';
    toggle.innerHTML = open
      ? '<i class="fa-solid fa-caret-right"></i>'
      : '<i class="fa-solid fa-caret-down"></i>';
    // Memorise l'etat pour les re-renders.
    if (open) _treeOpenPaths.delete(n.path);
    else      _treeOpenPaths.add(n.path);
    adjustSidebarWidth();
  };
  if (hasKids) toggle.addEventListener('click', toggleSub);

  row.addEventListener('click', (ev) => {
    // Le handler du toggle stoppe deja la propagation, donc on ne reprend
    // ici que les clics sur le nom/le badge.
    if (n.open && n.path) {
      navigateToAlbum(n.path);
      if (sub && sub.style.display === 'none') toggleSub();
      return;
    }
    if (sub) { toggleSub(); return; }
    // Cas residuel : noeud ouvert mais sans path (ne devrait pas arriver)
    // ou ferme sans sub (cas a diagnostiquer si "rien ne se passe").
    console.warn('Tree click: noeud non navigable', n);
  });

  return li;
}

function highlightTree(path) {
  $$('.tree .row.active').forEach(r => r.classList.remove('active'));
  const li = $$('#tree li').find(li => li.dataset.path === path);
  if (li) {
    li.querySelector(':scope > .row').classList.add('active');
    // Open all ancestor <ul>
    let p = li.parentElement;
    while (p && p.id !== 'tree') {
      if (p.tagName === 'UL' && p.style.display === 'none') {
        p.style.display = '';
        const parentLi = p.parentElement;
        if (parentLi) {
          const t = parentLi.querySelector(':scope > .row .toggle');
          if (t) t.innerHTML = '<i class="fa-solid fa-caret-down"></i>';
          // Persiste pour les re-renders (filtre, etc.).
          if (parentLi.dataset.path) _treeOpenPaths.add(parentLi.dataset.path);
        }
      }
      p = p.parentElement;
    }
    li.scrollIntoView({ block: 'nearest' });
  }
}

// =============================================================================
// Routing
// =============================================================================

function handleHash() {
  const h = decodeURIComponent(location.hash.replace(/^#\//, ''));
  // Si on quitte la vue arbre alors que le mode edition est actif avec un
  // layout modifie : sauvegarde silencieusement avant la navigation pour
  // ne pas perdre le travail. Ne renvoie pas de promise (best effort).
  if (editMode
      && document.body.classList.contains('geneal-tree-view')
      && _genealLayoutDirty) {
    genealLayoutSaveIfDirty();
  }
  // Vue arbre genealogique : route dediee (independante des reps qui en mode
  // genealogie sont auto-remplies avec toutes les personnes - on ne peut pas
  // s'en servir pour distinguer "racine de l'album" vs "sous-dossier d'une
  // personne").
  const isGenealAlbum = !!(info && info.opts && info.opts.geneal_tree
                           && Array.isArray(info.opts.geneal_roots)
                           && info.opts.geneal_roots.length);
  if (h === 'tree' || (!h && isGenealAlbum)) {
    return showGenealTreeView();
  }
  if (!h) {
    // Default: open the first accessible album in the tree
    const first = findFirstAccessibleAlbum(flattenInaccessible(treeData || []));
    if (first) return loadAlbum(first);
    return showEmpty();
  }

  // frise: ouvre la frise (en chargeant un album en arri?re-plan).
  if (h === 'frise') {
    const first = findFirstAccessibleAlbum(flattenInaccessible(treeData || []));
    const p = first ? loadAlbum(first) : Promise.resolve(showEmpty());
    return p.then(() => openTimeline());
  }
  // photo: open lightbox after loading album
  let m = h.match(/^photo\/(.+)$/);
  if (m) {
    const fullPath = 'albums/' + m[1];
    const dir = fullPath.substring(0, fullPath.lastIndexOf('/'));
    return loadAlbum(dir).then(() => openPhotoByFile(fullPath));
  }
  // album
  m = h.match(/^album\/(.+)$/);
  if (m) return loadAlbum('albums/' + m[1]);

  showEmpty();
}

// Affiche la vue arbre genealogique sans charger un dossier (independant de
// info.reps). Met les bons body classes pour cacher la sidebar et le header.
function showGenealTreeView() {
  const roots = (info && info.opts && info.opts.geneal_roots) || [];
  if (!roots.length) return showEmpty();
  currentDir = null;
  currentItems = [];
  document.body.classList.add('geneal-mode');
  document.body.classList.add('geneal-tree-view');
  // Fleche retour universelle sur la racine de l'arbre genealogique : sort de
  // l'album (history.back). On la masque seulement si la fleche "collection"
  // est deja la (on vient d'une collection), pour eviter le doublon.
  {
    const bn = $('#btn-back-nav');
    const col = $('#btn-back-collection');
    if (bn) bn.hidden = !!(col && col.style.display !== 'none');
  }
  $('#album-header').hidden = true;
  $('#empty').hidden = true;
  $('#btn-share').hidden = true;
  $('#btn-slideshow').hidden = true;
  $('#btn-timeline').hidden = !(info.opts && info.opts.timeline);
  $('#btn-filter').hidden   = true;   // pas pertinent a la racine arbre
  { const nf = $('#note-filter'); if (nf) nf.hidden = true; }  // idem etoiles
  $('#btn-map').hidden      = true;
  const btnGen = $('#btn-geneal');
  if (btnGen) {
    btnGen.hidden = true;
    btnGen.style.display = 'none';
  }
  // Sur la vue arbre : btn-geneal est cache (on est deja sur l'arbre), donc
  // btn-back-collection peut s'afficher sans doublon. On efface tout
  // display:none laisse par un passage anterieur dans un sous-dossier.
  const btnBackCol = $('#btn-back-collection');
  if (btnBackCol) btnBackCol.style.display = '';
  // En vue arbre, le mode edition (engrenage) sert a reorganiser les cartes
  // par drag & drop (cf renderGenealogyTree). Visible uniquement pour un
  // admin authentifie sur l'album. La toolbar admin classique (upload, etc.)
  // n'a pas de sens ici, on la cache.
  $('#btn-edit-mode').hidden = !info.admin;
  $('#admin-toolbar').hidden = true;
  renderGenealogyTree(roots);
}

function findFirstAccessibleAlbum(nodes) {
  for (const n of nodes) {
    if (n.open) return n.path;
    const fromKid = findFirstAccessibleAlbum(n.kids || []);
    if (fromKid) return fromKid;
  }
  return null;
}

function navigateToAlbum(path) {
  // path is "albums/<...>" -> hash "#/album/<...>"
  const sub = path.replace(/^albums\//, '');
  const newHash = '#/album/' + sub.split('/').map(encodeURIComponent).join('/');
  if (location.hash !== newHash) location.hash = newHash;
  else loadAlbum(path);
  // close mobile drawer
  $('#sidebar').classList.remove('open');
}

function buildShareGroupURL() {
  const cleanPath = location.pathname.replace(/index\.php$/, '');
  return location.origin + cleanPath + '?p=' + encodeURIComponent(window.VA.sharePass || '');
}

// Ajoute ?p=<sharePass> a la barre d'URL si manquant. Utilise replaceState
// pour ne pas creer d'entree d'historique. Preserve le hash (#/album/...).
// Bouton EXIT : comportement selon la provenance (SPA -> document.referrer est
// fige pour toute la vie de la page).
//   - arrivee depuis portailCha  -> retour sur le portail ;
//   - arrivee directe par ?p=...  -> page de deconnexion (message "fermez cet
//     onglet" ; le navigateur interdit a une page de fermer un onglet qu'il
//     n'a pas ouvert lui-meme, donc on ne peut pas fermer a sa place).
// Dans les deux cas la session serveur est detruite (index.php?logout=1).
function onExitClick(ev) {
  ev.preventDefault();
  const fromPortail = /portailcha/i.test(document.referrer || '');
  if (fromPortail) {
    // Detruit la session (best-effort, survit a la navigation) puis retour portail.
    try {
      if (navigator.sendBeacon) navigator.sendBeacon('index.php?logout=1');
      else fetch('index.php?logout=1', { credentials: 'same-origin', keepalive: true });
    } catch (_e) { /* no-op */ }
    location.href = '../portailCha/';
  } else {
    // Invite : la page ?logout=1 detruit la session ET affiche le message.
    location.href = 'index.php?logout=1';
  }
}

function ensurePassInUrl() {
  try {
    const pass = (window.VA && window.VA.sharePass) || '';
    if (!pass) return;
    const params = new URLSearchParams(location.search);
    if (params.get('p') === pass) return;
    params.set('p', pass);
    const newUrl = location.pathname + '?' + params.toString() + location.hash;
    history.replaceState(history.state, '', newUrl);
  } catch (_e) { /* no-op */ }
}

function buildShareFriseURL() {
  return buildShareGroupURL() + '#/frise';
}

function buildShareURL(path, file = null) {
  // Drop "index.php" from the path so shared URLs use the clean "/?p=..." form.
  const cleanPath = location.pathname.replace(/index\.php$/, '');
  const base = location.origin + cleanPath + '?p=' + encodeURIComponent(window.VA.sharePass || '');
  if (file) {
    const sub = file.replace(/^albums\//, '');
    return base + '#/photo/' + sub.split('/').map(encodeURIComponent).join('/');
  }
  const sub = path.replace(/^albums\//, '');
  return base + '#/album/' + sub.split('/').map(encodeURIComponent).join('/');
}

function showEmpty() {
  currentDir = null;
  currentItems = [];
  $('#album-header').hidden = true;
  $('#album-header').innerHTML = '';
  $('#grid').innerHTML = '';
  $('#btn-share').hidden = true;
  $('#btn-slideshow').hidden = true;
  $('#btn-timeline').hidden = !(info && info.opts && info.opts.timeline);
  { const bn = $('#btn-back-nav'); if (bn) bn.hidden = true; }
  $('#empty').hidden = false;
}

// =============================================================================
// Album loading
// =============================================================================

// Sens de tri actuel pour cet album (per-group, persiste en localStorage).
// Sert uniquement si l'option opts.user_sort est ON.
function getUserSort() {
  if (!info || !info.opts || !info.opts.user_sort) return null;
  const key = 'sort.' + (window.VA && window.VA.group ? window.VA.group : '_');
  const v = localStorage.getItem(key);
  if (v === 'ASC' || v === 'DESC') return v;
  return info.opts.sort || 'ASC';  // defaut album si rien stocke
}
function setUserSort(s) {
  const key = 'sort.' + (window.VA && window.VA.group ? window.VA.group : '_');
  localStorage.setItem(key, s);
}

async function loadAlbum(dir) {
  hideTooltip();
  try {
    const params = { d: dir };
    if (info && info.opts && info.opts.user_sort) {
      const s = getUserSort();
      if (s) params.sort = s;
    }
    // Mode genealogique : navigation = vue recursive (agrege le sous-arbre).
    // Sinon le clic sur "Maxine" affiche un dossier vide si elle range tout
    // dans /Maxine/1an, /Maxine/2an, etc. Avec r=1 on voit toutes ses photos.
    const isGenealAlbumNow = !!(info && info.opts && info.opts.geneal_tree
                                && Array.isArray(info.opts.geneal_roots)
                                && info.opts.geneal_roots.length);
    if (isGenealAlbumNow) {
      params.r = 1;
    }
    const data = await api('list', params);
    const dirChanged = (currentDir !== dir);
    currentDir = dir;
    // En mode genealogique recursif (album geneal), on dedupe les items :
    // priorite au phash (md5 du contenu pixel sans EXIF) - 100% fiable.
    // Si phash absent (photo non encore indexee avec cette fonctionnalite),
    // fallback heuristique (ts EXIF + dimensions + taille octets).
    if (params.r && Array.isArray(data.items)) {
      const seen = new Set();
      const dedup = [];
      for (const it of data.items) {
        const key = it.ph
          ? 'h:' + it.ph
          : 'k:' + (it.ts || 0) + '|' + (it.w || 0) + 'x' + (it.h || 0) + '|' + (it.sz || 0);
        if (seen.has(key)) continue;
        seen.add(key);
        dedup.push(it);
      }
      data.items = dedup;
    }
    currentItems = data.items;
    // Dossier normal (dans le perimetre du groupe) : plus de scope "toute la
    // base", les URLs thumb/photo repassent sans &all=1.
    _gridAllScope = false;
    currentHasCover = !!data.cover;
    _coverAncestors = Array.isArray(data.cover_ancestors) ? data.cover_ancestors : [];
    // Reset selection when navigating to a different album
    if (dirChanged) selected.clear();
    renderAlbumHeader(dir, data);
    // Body class : "geneal-mode" reste posee tant qu'on est dans un album
    // genealogique (cache la sidebar). "geneal-tree-view" est retiree des
    // qu'on est dans un dossier specifique (vue grid normale).
    const isGenealAlbum = !!(info && info.opts && info.opts.geneal_tree
                             && Array.isArray(info.opts.geneal_roots)
                             && info.opts.geneal_roots.length);
    document.body.classList.toggle('geneal-mode', isGenealAlbum);
    document.body.classList.remove('geneal-tree-view');
    renderGrid(filterIsActive() ? data.items.filter(itemMatchesFilter) : data.items);
    // Bouton "Arbre" a gauche du titre : visible des qu'on est dans un album
    // genealogique et qu'on n'est PAS sur la vue arbre. En mode geneal on
    // cache aussi le bouton "Retour collection" (redondant : la fleche dans
    // le bouton arbre fait office de retour).
    const btnGen = $('#btn-geneal');
    if (btnGen) {
      if (isGenealAlbum) {
        btnGen.hidden = false;
        btnGen.style.display = '';
      } else {
        btnGen.hidden = true;
        btnGen.style.display = 'none';
      }
    }
    // Restaure le bouton mode edition (reglages admin) cache par
    // showGenealTreeView quand on retourne dans un sous-dossier.
    $('#btn-edit-mode').hidden = !info.admin;
    // btn-back-collection : cache quand btn-geneal est visible (eviter le
    // doublon de fleches retour, l'utilisateur a deja sitemap+arrow). Sinon
    // (album normal ou vue arbre = btn-geneal cache), laisse setupBackToCollectionUI
    // decider (visible seulement si vient effectivement d'une collection).
    const btnBackCol = $('#btn-back-collection');
    if (btnBackCol) btnBackCol.style.display = isGenealAlbum ? 'none' : '';
    updateBackNav(isGenealAlbum);
    renderFilterHint(data);
    updateToolbarCounts();
    highlightTree(dir);
    updateAdminConsoleLink();
    // Le scope du filtre IPTC (album / toute la base) ne depend plus du
    // dossier courant : la liste de mots-cles reste valable en navigant.
    if (!$('#filter-panel').hidden) syncFilterKwScopeUI();
    // Bouton Partager de la topbar : toujours visible quand on est dans un
    // album (sert a partager le lien racine de l'album, peu importe le
    // sous-dossier courant et la presence ou non de photos directes).
    $('#btn-share').hidden = false;
    // Diaporama : toujours disponible des qu'on est dans un dossier d'album.
    $('#btn-slideshow').hidden = false;
    $('#btn-timeline').hidden = !(info.opts && info.opts.timeline);
    // Restaure le bouton filtre et les etoiles du bandeau, caches par
    // showGenealTreeView quand on passe par la racine arbre.
    $('#btn-filter').hidden = !(info.opts && info.opts.filter);
    { const nf = $('#note-filter'); if (nf) nf.hidden = false; }
    $('#empty').hidden = true;
  } catch (e) { showError(e.message); }
}

function renderAlbumHeader(dir, data) {
  const h = $('#album-header');
  h.hidden = false;
  h.innerHTML = '';
  // "Intro" mode: no direct photos in this folder, just a cover/text "title page"
  const introMode = data.items.length === 0 && (data.cover || data.text);
  h.classList.toggle('intro', introMode);

  // Renomme la variable locale en `infoBox` pour eviter de masquer le `info`
  // global (qui contient les options de l'album : info.opts.timeline, etc.).
  const infoBox = document.createElement('div');
  infoBox.className = 'info';

  // Breadcrumb (parents) + current title + actions all on the same line.
  const titleRow = document.createElement('div');
  titleRow.className = 'title-row';
  const crumbs = visibleBreadcrumb(dir);
  if (crumbs.length) {
    const cb = document.createElement('span');
    cb.className = 'breadcrumb';
    cb.textContent = crumbs.join(' > ') + ' >';
    titleRow.appendChild(cb);
  }
  // En mode compact (= dossier avec photos), si une cover est designee, on
  // l'affiche en mini-thumbnail inline juste avant le titre. Sans bordure.
  if (data.cover && !introMode) {
    const miniCover = document.createElement('img');
    miniCover.className = 'cover-mini';
    miniCover.loading = 'lazy';
    miniCover.src = thumbUrl(data.cover, 120);
    miniCover.alt = '';
    miniCover.title = 'Couverture de ce dossier';
    titleRow.appendChild(miniCover);
  }
  const h2 = document.createElement('h2');
  h2.textContent = data.title;
  titleRow.appendChild(h2);
  infoBox.appendChild(titleRow);

  // Inline actions (S/M size selector + share button) at the right end.
  const actions = document.createElement('div');
  actions.className = 'actions';

  // Boutons taille S/M/L : utiles seulement quand il y a des photos a afficher.
  if (data.items.length) {
    const sizeGrp = document.createElement('div');
    sizeGrp.className = 'frise-ctrl-group';
    [['S', 120], ['M', 240], ['L', 360]].forEach(([label, size]) => {
      const b = document.createElement('button');
      b.type = 'button';
      b.className = 'frise-ctrl' + (size === albumSize ? ' on' : '');
      b.textContent = label;
      b.dataset.albumSize = String(size);
      b.title = label === 'S' ? 'Petites miniatures' : (label === 'M' ? 'Miniatures normales' : 'Grandes miniatures');
      b.addEventListener('click', () => {
        albumSize = size;
        localStorage.setItem('album.size', String(size));
        document.documentElement.style.setProperty('--thumb-max', size + 'px');
        sizeGrp.querySelectorAll('.frise-ctrl').forEach(x =>
          x.classList.toggle('on', parseInt(x.dataset.albumSize, 10) === albumSize));
        if (currentDir) renderGrid(filterIsActive() ? currentItems.filter(itemMatchesFilter) : currentItems);
      });
      sizeGrp.appendChild(b);
    });
    actions.appendChild(sizeGrp);

    // Selecteur de disposition (Carre | Pinterest | Google) en surcharge
    // utilisateur. Persiste en localStorage, override de opts.layout admin.
    const adminLayout = (info && info.opts && info.opts.layout) || 'masonry';
    const currentLayout = albumLayout || adminLayout;
    const layoutGrp = document.createElement('div');
    layoutGrp.className = 'frise-ctrl-group';
    [['Carre', 'square'], ['Pinterest', 'masonry'], ['Google', 'justified']].forEach(([label, lay]) => {
      const b = document.createElement('button');
      b.type = 'button';
      b.className = 'frise-ctrl' + (lay === currentLayout ? ' on' : '');
      b.textContent = label;
      b.dataset.albumLayout = lay;
      b.title = label === 'Carre' ? 'Toutes les tuiles cropees au carre'
              : label === 'Pinterest' ? 'Masonry, hauteurs variables'
              : 'Lignes de hauteur egale (Google Photos)';
      b.addEventListener('click', () => {
        albumLayout = lay;
        localStorage.setItem('album.layout', lay);
        layoutGrp.querySelectorAll('.frise-ctrl').forEach(x =>
          x.classList.toggle('on', x.dataset.albumLayout === albumLayout));
        if (currentDir) renderGrid(filterIsActive() ? currentItems.filter(itemMatchesFilter) : currentItems);
      });
      layoutGrp.appendChild(b);
    });
    actions.appendChild(layoutGrp);
  }


  // Bouton frise scopee au repertoire courant (recursif). Visible si l'option
  // timeline est ON sauf a la racine de l'album : a la racine, la frise du
  // dossier serait equivalente a la frise globale (icone topbar) -> redondant.
  const isAlbumRoot = !!(info && Array.isArray(info.reps) && info.reps.includes(dir));
  if (info && info.opts && info.opts.timeline && !isAlbumRoot) {
    const friseDir = document.createElement('button');
    friseDir.innerHTML = '<i class="fa-solid fa-clock-rotate-left"></i> Frise du dossier';
    friseDir.title = 'Frise chronologique limitee a ce dossier (recursif)';
    friseDir.addEventListener('click', () => openTimeline(dir));
    actions.appendChild(friseDir);
  }
  // Bouton carte GPS scopee au dossier courant. Meme regle que la frise :
  // pas a la racine (le bouton topbar fait deja le scope album), et seulement
  // si l'option Carte est activee pour cet album.
  if (info && info.opts && info.opts.map && !isAlbumRoot) {
    const mapDir = document.createElement('button');
    mapDir.innerHTML = '<i class="fa-solid fa-map-location-dot"></i> Carte du dossier';
    mapDir.title = 'Carte GPS limitee a ce dossier (recursif)';
    mapDir.addEventListener('click', () => openMap(dir));
    actions.appendChild(mapDir);
  }

  // Bouton inversion du tri pour l'utilisateur (option opts.user_sort).
  if (data.items.length && info && info.opts && info.opts.user_sort) {
    const cur = getUserSort();
    const isAsc = cur === 'ASC';
    const sortBtn = document.createElement('button');
    sortBtn.innerHTML = isAsc
      ? '<i class="fa-solid fa-arrow-down-1-9"></i> Plus ancien en t&ecirc;te'
      : '<i class="fa-solid fa-arrow-down-9-1"></i> Plus r&eacute;cent en t&ecirc;te';
    sortBtn.title = isAsc
      ? 'Tri ASC - cliquer pour basculer en DESC'
      : 'Tri DESC - cliquer pour basculer en ASC';
    sortBtn.addEventListener('click', () => {
      setUserSort(isAsc ? 'DESC' : 'ASC');
      if (currentDir) loadAlbum(currentDir);
    });
    actions.appendChild(sortBtn);
  }

  // Bouton Partager : visible sauf a la racine de l'album (le bouton
  // Partager de la topbar joue ce role pour la racine ; en sous-dossier on
  // veut un bouton in-line qui partage le SOUS-DOSSIER).
  if (!isAlbumRoot) {
    const share = document.createElement('button');
    share.innerHTML = '<i class="fa-solid fa-share-nodes"></i> Partager';
    share.title = 'Partager le lien de ce sous-dossier';
    share.addEventListener('click', () => shareUrl(buildShareURL(dir)));
    actions.appendChild(share);
  }

  titleRow.appendChild(actions);

  // Cover : affichee UNIQUEMENT en mode intro (= dossier "livre" sans
  // photos directes, juste un cover + sous-dossiers). Quand le dossier a
  // ses propres photos, on n'affiche pas la cover dans l'entete : elle
  // reste designee comme metadata (cf. badge dore sur la tuile en mode
  // engrenage + utilisation pour les collections), mais ne pollue pas
  // visuellement le grid.
  let coverImg = null;
  if (data.cover && introMode) {
    coverImg = document.createElement('img');
    coverImg.className = 'cover';
    coverImg.loading = 'lazy';
    coverImg.src = thumbUrl(data.cover, 1600);
    coverImg.alt = '';
    infoBox.appendChild(coverImg);
  }

  if (data.text) {
    // First line of the .txt file becomes the fieldset legend (leave empty to
    // hide it). Remaining lines render as HTML (legacy markup like <a>, <b>...).
    const lines = data.text.split(/\r?\n/);
    const legendText = (lines[0] || '').trim();
    const bodyHTML = lines.slice(1).join('\n').replace(/\r?\n/g, '<br>');
    const fs = document.createElement('fieldset');
    fs.className = 'album-text';
    if (legendText) {
      const lg = document.createElement('legend');
      lg.innerHTML = legendText;
      fs.appendChild(lg);
    }
    const body = document.createElement('div');
    body.className = 'text';
    body.innerHTML = bodyHTML;
    fs.appendChild(body);
    infoBox.appendChild(fs);
  }

  h.appendChild(infoBox);
}

function renderGrid(items) {
  _gridShown = items;
  const g = $('#grid');
  g.innerHTML = '';
  // Layout : preference utilisateur (localStorage) si definie, sinon le
  // defaut de l'album fixe par l'admin.
  const layout = albumLayout
              || (info && info.opts && info.opts.layout)
              || 'masonry';
  g.className = 'grid layout-' + layout;
  // Reset des inline styles potentiels d'un layout precedent (masonry fige
  // une hauteur explicite, ce qui laisse des vides quand on bascule en
  // justified/square apres).
  g.style.height = '';
  for (const it of items) {
    g.appendChild(buildTile(it));
  }
  if (layout === 'justified') applyJustifiedLayout();
  if (layout === 'masonry')   applyMasonryLayout();
}

// Masonry "shortest-column" : items placés dans l'ordre, chacun va dans la
// colonne actuellement la plus courte (tie -> la plus à gauche). Les N
// premiers items remplissent la 1re ligne dans l'ordre ; les suivants
// remplissent naturellement vers le bas avec un calpinage compact.
function applyMasonryLayout(_pass) {
  const g = $('#grid');
  const tiles = [...g.querySelectorAll('.tile')];
  if (!tiles.length) { g.style.height = ''; return; }
  const cs = getComputedStyle(g);
  // clientWidth inclut les paddings ; on les soustrait pour obtenir la
  // largeur reellement disponible aux tuiles.
  const padL = parseFloat(cs.paddingLeft)  || 0;
  const padR = parseFloat(cs.paddingRight) || 0;
  const containerW = g.clientWidth - padL - padR;
  const gap = parseFloat(cs.getPropertyValue('--grid-gap')) || 6;
  const colW = parseFloat(cs.getPropertyValue('--thumb-max')) || 220;
  const cols = Math.max(1, Math.floor((containerW + gap) / (colW + gap)));
  const actualColW = (containerW - (cols - 1) * gap) / cols;
  const heights = new Array(cols).fill(0);
  for (const t of tiles) {
    let ar = parseFloat(t.dataset.ar) || 1;
    // Si la tuile a bascule en placeholder video (echec ffmpeg), force 4/3
    // pour avoir une hauteur lisible.
    if (t.querySelector('.video-thumb')) ar = 4 / 3;
    const tileH = actualColW / ar;
    let colIdx = 0;
    for (let i = 1; i < cols; i++) if (heights[i] < heights[colIdx]) colIdx = i;
    t.style.width = actualColW + 'px';
    t.style.left  = (padL + colIdx * (actualColW + gap)) + 'px';
    t.style.top   = heights[colIdx] + 'px';
    heights[colIdx] += tileH + gap;
  }
  g.style.height = (Math.max(...heights) - gap) + 'px';
}

// Re-layout sur resize (debouncé).
let _masonryResizeTimer = null;
window.addEventListener('resize', () => {
  if (_masonryResizeTimer) clearTimeout(_masonryResizeTimer);
  _masonryResizeTimer = setTimeout(() => {
    if ($('#grid').classList.contains('layout-masonry')) applyMasonryLayout();
    // Frise : re-applique le layout JS-driven si necessaire (square est CSS).
    if (friseIsOpen()) {
      if (friseLayout === 'google')    applyFriseGoogleLayout();
      if (friseLayout === 'pinterest') applyFrisePinterestLayout();
    }
  }, 80);
});

// =============================================================================
// Genealogie : vue arbre (remplace le grid au root d'un album geneal_tree)
// =============================================================================

// Taille des cards de l'arbre genealogique. S=120x150 / M=160x200 / L=220x270.
const GENEAL_SIZES = { S: [120, 150], M: [160, 200], L: [220, 270] };
let genealCardSize = localStorage.getItem('geneal.size') || 'M';
if (!GENEAL_SIZES[genealCardSize]) genealCardSize = 'M';
// "Ajuster a la largeur" : met l'arbre SVG a l'echelle pour tenir dans la
// largeur du conteneur (utile sur TV / petit ecran ou l'arbre deborde).
// Memorise par navigateur : on l'active une fois sur la TV.
let genealFitWidth = localStorage.getItem('geneal.fit') === '1';

async function renderGenealogyTree(rootDirs) {
  if (!Array.isArray(rootDirs)) rootDirs = [rootDirs];
  const grid = $('#grid');
  if (!grid) return;
  grid.innerHTML = '<p style="padding:20px;color:var(--fg3)">Chargement de l\'arbre...</p>';
  let data;
  try {
    const r = await fetch('api.php?action=geneal_view', { credentials: 'same-origin' });
    data = await r.json();
    if (data.error) throw new Error(data.error);
  } catch (e) {
    grid.innerHTML = '<p style="padding:20px;color:var(--danger)">Erreur arbre : ' + e.message + '</p>';
    return;
  }

  const persons = Array.isArray(data.persons) ? data.persons : [];
  const relations = Array.isArray(data.relations) ? data.relations : [];
  const byDir = new Map(persons.map(p => [p.dir, p]));
  const validRoots = rootDirs.filter(d => byDir.has(d));
  if (!validRoots.length) {
    grid.innerHTML = '<p style="padding:20px;color:var(--fg3)">Aucune personne de d&eacute;part valide.</p>';
    return;
  }
  const rootSet = new Set(validRoots);

  // Construit maps parents / children / partners pour acces O(1).
  // partners = conjoints ET separes confondus : meme semantique de couple
  // (meme generation, placement adjacent, etc.). Seule la couleur du trait
  // horizontal differe au moment du dessin (bleu = spouse, orange = ex).
  const parents  = new Map();
  const children = new Map();
  const partners = new Map();
  const add = (m, k, v) => { if (!m.has(k)) m.set(k, []); m.get(k).push(v); };
  for (const r of relations) {
    if (r.type === 'parent') {
      add(parents, r.child, r.parent);
      add(children, r.parent, r.child);
    } else if (r.type === 'spouse' || r.type === 'ex') {
      add(partners, r.a, r.b);
      add(partners, r.b, r.a);
    }
  }

  // BFS DESCENDANT depuis chaque racine. Les racines sont a la generation 0.
  // Partenaire (conjoint OU ex) = meme generation. Enfant = generation
  // suivante (positive ici : on numerote du haut vers le bas, gen 0 = parents).
  // PAS DE REMONTEE aux ancetres : on n'affiche jamais les parents des
  // racines (= elles sont les "tetes" de l'arbre, l'arbre descend).
  const gen = new Map();
  const queue = [];
  for (const r of validRoots) { gen.set(r, 0); queue.push(r); }
  while (queue.length) {
    const p = queue.shift();
    const g = gen.get(p);
    for (const s of (partners.get(p) || [])) {
      if (byDir.has(s) && !gen.has(s)) { gen.set(s, g); queue.push(s); }
    }
    for (const ch of (children.get(p) || [])) {
      if (byDir.has(ch) && !gen.has(ch)) { gen.set(ch, g + 1); queue.push(ch); }
    }
  }

  // Groupe par generation
  const tiers = new Map();
  gen.forEach((g, dir) => {
    if (!tiers.has(g)) tiers.set(g, []);
    tiers.get(g).push(dir);
  });
  // Tri stable a l'interieur de chaque generation : conjoints adjacents, racine au centre.
  // Tri croissant : gen 0 (racines) en haut, descendants en dessous.
  const sortedGens = [...tiers.keys()].sort((a, b) => a - b);

  // Layout : dimensions cards selon la taille choisie (S/M/L)
  const [CW, CH] = GENEAL_SIZES[genealCardSize] || GENEAL_SIZES.M;
  const HGAP = 24, VGAP = 60;   // gaps
  const ROW_H = CH + VGAP;

  // Pour chaque generation, attribue un x. On tente de regrouper les
  // conjoints (couples cote a cote). Ordre : DFS depuis la racine, qui
  // tend a garder les couples ensemble.
  const xPos = new Map();
  const placed = new Set();
  const tierIdx = new Map();   // gen -> index courant
  const placeInTier = (p) => {
    if (placed.has(p)) return;
    placed.add(p);
    const g = gen.get(p);
    const i = tierIdx.get(g) || 0;
    xPos.set(p, i);
    tierIdx.set(g, i + 1);
    // Partenaires (conjoints + ex) places immediatement apres pour rester
    // adjacents sur la rangee (couple cote a cote, trait horizontal court).
    for (const s of (partners.get(p) || [])) {
      if (byDir.has(s) && !placed.has(s) && gen.has(s)) placeInTier(s);
    }
  };
  // Place les ancetres d'abord (DFS par parents) pour qu'ils encadrent la racine.
  // Pour chaque parent, on traite ses enfants dans l'ordre : ceux sans
  // partenaire d'abord, ceux avec partenaire ensuite. Comme placeInTier
  // colle le conjoint juste apres l'enfant, ce tri garantit que la fratrie
  // reste groupee et que les conjoints "exterieurs" se placent en bout de
  // groupe (au lieu de s'intercaler entre les freres et soeurs).
  const placeBranch = (p) => {
    if (placed.has(p)) return;
    placeInTier(p);
    const kids = (children.get(p) || []).filter(ch => byDir.has(ch));
    kids.sort((a, b) => {
      const hasA = (partners.get(a) || []).length > 0 ? 1 : 0;
      const hasB = (partners.get(b) || []).length > 0 ? 1 : 0;
      return hasA - hasB;   // tri stable : sans partenaire d'abord
    });
    for (const ch of kids) {
      if (!placed.has(ch)) placeBranch(ch);
    }
  };
  // Place d'abord les racines (gen 0) dans l'ordre, puis le reste.
  for (const r of validRoots) if (!placed.has(r)) placeBranch(r);
  for (const g of sortedGens) {
    const ofGen = tiers.get(g);
    for (const p of ofGen) if (!placed.has(p)) placeBranch(p);
  }

  // === LAYOUT FINAL DES SLOTS ===
  // genSlots : gen -> [ dir | '' (spacer) ]. Cette structure unifie le
  // placement automatique (DFS, partners adjacents, fratrie groupee) avec
  // le layout manuel persiste (opts.geneal_layout). xPos est ensuite re-derive
  // de ces slots, et expose au drag & drop.
  const genSlots = new Map();
  for (const g of sortedGens) {
    const personsOfGen = (tiers.get(g) || []).slice().sort(
      (a, b) => (xPos.get(a) ?? 0) - (xPos.get(b) ?? 0)
    );
    genSlots.set(g, personsOfGen);
  }
  // Override custom : si opts.geneal_layout[g] existe, on l'applique en
  // filtrant les dirs inconnus pour cette gen (changements de relations
  // depuis la sauvegarde) puis on append les nouvelles personnes en queue.
  const customLayout = (info && info.opts && info.opts.geneal_layout) || {};
  for (const k of Object.keys(customLayout)) {
    const g = parseInt(k, 10);
    if (Number.isNaN(g) || !genSlots.has(g)) continue;
    const custom = customLayout[k];
    if (!Array.isArray(custom)) continue;
    const remaining = new Set(genSlots.get(g));
    const slots = [];
    for (const s of custom) {
      if (s === '' || s === null) { slots.push(''); continue; }
      if (remaining.has(s)) { slots.push(s); remaining.delete(s); }
    }
    for (const d of remaining) slots.push(d);   // nouvelles personnes
    genSlots.set(g, slots);
  }
  // Expose la copie courante (slots reels, sans ghost) au drag & drop.
  _genealCurrentSlots = {};
  for (const [g, slots] of genSlots) _genealCurrentSlots[g] = slots.slice();
  _genealRootDirsCache = rootDirs;

  // renderItems : gen -> [{type:'card'|'spacer', dir?, origIdx}]. On reflete
  // tel quel _genealCurrentSlots[g] sans intercaler quoi que ce soit ; les
  // boutons "+" du mode edition sont rendus PAR-DESSUS dans les gaps (overlay
  // discret), ils ne deplacent pas les cartes. L'utilisateur voit donc le
  // rendu reel meme en cours d'edition.
  const isEditing = editMode && document.body.classList.contains('geneal-tree-view');
  const renderItems = new Map();
  for (const [g, slots] of genSlots) {
    const items = slots.map((v, i) => v === ''
      ? { type: 'spacer', origIdx: i }
      : { type: 'card', dir: v, origIdx: i });
    renderItems.set(g, items);
  }
  // Largeur variable selon le type de slot : carte pleine = CW, spacer
  // (espace explicite) = CW/2 - 12px. Le layout devient irregulier, on
  // accumule les x au lieu de multiplier par un index constant.
  const HALF_W = Math.floor(CW / 2) - 12;
  const itemWidth = (it) => (it.type === 'spacer') ? HALF_W : CW;

  // Rebuild xPos depuis renderItems (xPos = index dans le tableau etendu).
  xPos.clear();
  for (const [g, items] of renderItems) {
    items.forEach((it, i) => { if (it.type === 'card') xPos.set(it.dir, i); });
  }
  // Premiere passe : largeur totale de chaque rangee.
  const rowTotalW = new Map();
  let maxRowW = 0;
  for (const [g, items] of renderItems) {
    let w = 0;
    items.forEach((it, i) => {
      w += itemWidth(it);
      if (i < items.length - 1) w += HGAP;
    });
    rowTotalW.set(g, w);
    if (w > maxRowW) maxRowW = w;
  }
  const svgW = maxRowW + 2 * HGAP;
  const svgH = sortedGens.length * ROW_H + VGAP;
  // Deuxieme passe : x absolu (debut) de chaque slot, par gen, en centrant
  // la rangee dans svgW.
  const slotX = new Map();
  for (const [g, items] of renderItems) {
    const totalW = rowTotalW.get(g);
    const x0 = (svgW - totalW) / 2;
    const xs = [];
    let x = x0;
    items.forEach(it => {
      xs.push(x);
      x += itemWidth(it) + HGAP;
    });
    slotX.set(g, xs);
  }

  // cx() : centre x absolu d'une carte (slot toujours plein CW). Pour les
  // spacers/ghosts (CW/2), on appelle slotX[g][i] + HALF_W/2 quand on rend.
  const cx = (p) => {
    const g = gen.get(p);
    const idx = xPos.get(p);
    return slotX.get(g)[idx] + CW / 2;
  };
  // Coordonnee y absolue (centre vertical du card)
  const cy = (p) => {
    const g = gen.get(p);
    const idx = sortedGens.indexOf(g);   // 0 = gen la plus haute
    return idx * ROW_H + VGAP / 2 + CH / 2;
  };

  // Render
  const ns = 'http://www.w3.org/2000/svg';
  const svg = document.createElementNS(ns, 'svg');
  svg.setAttribute('width',  svgW);
  svg.setAttribute('height', svgH);
  svg.setAttribute('viewBox', `0 0 ${svgW} ${svgH}`);
  svg.classList.add('geneal-tree-svg');

  // 1) Lignes parents -> enfants en layout "T-bus" : un seul trace par groupe
  // {meme jeu de parents -> leurs enfants communs}. Chaque coude n'est dessine
  // qu'une fois, donc on peut tous les arrondir sans collision visuelle.
  //   - Descente verticale depuis le milieu du couple parent
  //   - Bus horizontal etroitement borne aux enfants
  //   - Une remontee verticale par enfant
  const childToParents = new Map();
  for (const r of relations) {
    if (r.type !== 'parent') continue;
    if (!gen.has(r.parent) || !gen.has(r.child)) continue;
    if (!childToParents.has(r.child)) childToParents.set(r.child, []);
    childToParents.get(r.child).push(r.parent);
  }
  const groups = new Map();
  for (const [child, parents] of childToParents) {
    const key = [...parents].sort().join('|');
    if (!groups.has(key)) groups.set(key, { parents, children: [] });
    groups.get(key).children.push(child);
  }
  const addLineRaw = (x1, y1, x2, y2) => {
    const ln = document.createElementNS(ns, 'line');
    ln.setAttribute('x1', x1); ln.setAttribute('y1', y1);
    ln.setAttribute('x2', x2); ln.setAttribute('y2', y2);
    ln.setAttribute('stroke', 'var(--fg3, #777)');
    ln.setAttribute('stroke-width', '1.5');
    svg.appendChild(ln);
  };
  const addPath = (d) => {
    const p = document.createElementNS(ns, 'path');
    p.setAttribute('d', d);
    p.setAttribute('fill', 'none');
    p.setAttribute('stroke', 'var(--fg3, #777)');
    p.setAttribute('stroke-width', '1.5');
    svg.appendChild(p);
  };
  // Helper : path entre 2 points en L arrondi.
  const drawCorner = (x1, y1, x2, y2, midY) => {
    if (x1 === x2) { addLineRaw(x1, y1, x2, y2); return; }
    const dx = Math.abs(x2 - x1), dy = Math.abs(y2 - y1);
    const r = Math.min(10, dx / 2, dy / 4);
    const sx = x2 > x1 ? 1 : -1;
    addPath(
      `M ${x1} ${y1} L ${x1} ${midY - r}` +
      ` Q ${x1} ${midY} ${x1 + r * sx} ${midY}` +
      ` L ${x2 - r * sx} ${midY}` +
      ` Q ${x2} ${midY} ${x2} ${midY + r} L ${x2} ${y2}`
    );
  };
  for (const { parents, children } of groups.values()) {
    const parentXs = parents.map(p => cx(p));
    const parentMidX = parentXs.reduce((a, b) => a + b, 0) / parentXs.length;
    // Demarre la verticale au niveau de la barre conjoint (= centre vertical
    // des cartes). Elle passe dans le gap entre les 2 cartes du couple et
    // "touche" donc visuellement la ligne bleue du mariage.
    const parentY = cy(parents[0]);
    const childY  = cy(children[0]) - CH / 2;
    // Bus place a 85% du chemin parent->enfant : descente parent quasi
    // complete, montee vers l'enfant tres courte (~15%). Le bus est nettement
    // visible dans la zone inter-generations.
    const busY = parentY + 0.85 * (childY - parentY);
    const childXs = children.map(c => cx(c)).sort((a, b) => a - b);
    if (childXs.length === 1) {
      // Un seul enfant : path L arrondi simple du milieu couple vers l'enfant.
      drawCorner(parentMidX, parentY, childXs[0], childY, busY);
      continue;
    }
    // Plusieurs enfants : T-bus.
    // 1) Verticale unique descendant du milieu du couple jusqu'au bus.
    addLineRaw(parentMidX, parentY, parentMidX, busY);
    // 2) Bus arrondi a ses 2 extremites : (xL, childY) -> (xL, busY) -> (xR, busY) -> (xR, childY)
    const xL = childXs[0], xR = childXs[childXs.length - 1];
    const r  = Math.min(10, (xR - xL) / 2);
    addPath(
      `M ${xL} ${childY}` +
      ` L ${xL} ${busY + r}` +
      ` Q ${xL} ${busY} ${xL + r} ${busY}` +
      ` L ${xR - r} ${busY}` +
      ` Q ${xR} ${busY} ${xR} ${busY + r}` +
      ` L ${xR} ${childY}`
    );
    // 3) Verticales intermediaires (enfants entre les extremes) : du bus a la carte.
    for (let i = 1; i < childXs.length - 1; i++) {
      addLineRaw(childXs[i], busY, childXs[i], childY);
    }
    // 4) Si le milieu du couple est HORS de [xL, xR], etend le bus pour le rejoindre.
    if (parentMidX < xL) addLineRaw(parentMidX, busY, xL, busY);
    if (parentMidX > xR) addLineRaw(xR, busY, parentMidX, busY);
  }
  // 2) Lignes : conjoints (bleu) + separes (orange). Horizontale courte
  // entre les deux cards, avec la couleur appropriee.
  const drawnPair = new Set();
  for (const r of relations) {
    if (r.type !== 'spouse' && r.type !== 'ex') continue;
    const key = r.type + ':' + [r.a, r.b].sort().join('|');
    if (drawnPair.has(key)) continue;
    drawnPair.add(key);
    if (!gen.has(r.a) || !gen.has(r.b)) continue;
    const x1 = cx(r.a), x2 = cx(r.b);
    const y = cy(r.a);
    const line = document.createElementNS(ns, 'line');
    line.setAttribute('x1', Math.min(x1, x2) + CW / 2 - 4);
    line.setAttribute('x2', Math.max(x1, x2) - CW / 2 + 4);
    line.setAttribute('y1', y);
    line.setAttribute('y2', y);
    line.setAttribute('stroke', 'var(--accent, #4a9eff)');
    line.setAttribute('stroke-width', '2');
    if (r.type === 'ex') line.setAttribute('stroke-dasharray', '5,3');
    svg.appendChild(line);
  }
  // 3) Cards (via foreignObject pour HTML interactif)
  for (const p of persons) {
    if (!gen.has(p.dir)) continue;  // pas atteignable depuis la racine
    const x = cx(p.dir) - CW / 2;
    const y = cy(p.dir) - CH / 2;
    const fo = document.createElementNS(ns, 'foreignObject');
    fo.setAttribute('x', x);
    fo.setAttribute('y', y);
    fo.setAttribute('width',  CW);
    fo.setAttribute('height', CH);
    const card = document.createElement('div');
    card.className = 'geneal-card';
    if (rootSet.has(p.dir)) card.classList.add('root');
    card.dataset.dir = p.dir;
    card.dataset.gen = String(gen.get(p.dir));
    if (isEditing) {
      // Mode edition : draggable, pas de navigation au clic.
      card.classList.add('editing');
      card.draggable = true;
      card.addEventListener('dragstart', genealCardDragStart);
      card.addEventListener('dragover',  genealCardDragOver);
      card.addEventListener('drop',      genealCardDrop);
      card.addEventListener('dragend',   genealCardDragEnd);
    } else {
      // Clic sur une carte : on bascule en vue galerie classique du dossier
      // de la personne. Le bouton "Arbre" en topbar permet de revenir.
      card.addEventListener('click', () => navigateToAlbum(p.dir));
    }
    const img = document.createElement('div');
    img.className = 'geneal-card-cover';
    if (p.cover) {
      img.style.backgroundImage = 'url(\'thumb.php?w=240&f=' + encodeURIComponent(p.cover) + '\')';
    } else {
      img.classList.add('no-cover');
      img.innerHTML = '<i class="fa-regular fa-user"></i>';
    }
    card.appendChild(img);
    const name = document.createElement('div');
    name.className = 'geneal-card-name';
    name.textContent = p.name;
    card.appendChild(name);
    if (p.born || p.died) {
      const dates = document.createElement('div');
      dates.className = 'geneal-card-dates';
      const b = (p.born || '').slice(0, 4);
      const d = (p.died || '').slice(0, 4);
      dates.textContent = (b || '?') + (p.died ? ' - ' + (d || '?') : '');
      card.appendChild(dates);
    }
    fo.appendChild(card);
    svg.appendChild(fo);
  }

  // 4) Spacers reels (toujours visibles en mode edition pour la croix de
  //    suppression + indicateur ; en mode lecture ils sont juste un vide).
  //    Boutons "+" overlay dans les gaps (mode edition uniquement) pour
  //    inserer un nouveau spacer sans deplacer les cartes.
  if (isEditing) {
    for (const [g, items] of renderItems) {
      const gIdx = sortedGens.indexOf(g);
      const gy = gIdx * ROW_H + VGAP / 2;
      const xs = slotX.get(g);
      // Spacers reels : carte dashed CW/2 avec bouton X.
      items.forEach((it, i) => {
        if (it.type !== 'spacer') return;
        const fo = document.createElementNS(ns, 'foreignObject');
        fo.setAttribute('x', xs[i]);
        fo.setAttribute('y', gy);
        fo.setAttribute('width',  itemWidth(it));
        fo.setAttribute('height', CH);
        const div = document.createElement('div');
        div.className = 'geneal-spacer';
        div.dataset.gen = String(g);
        div.dataset.idx = String(it.origIdx);
        div.addEventListener('dragover', genealCardDragOver);
        div.addEventListener('drop',     genealCardDrop);
        const rm = document.createElement('button');
        rm.type = 'button';
        rm.className = 'geneal-spacer-remove';
        rm.title = 'Retirer cet espace';
        rm.innerHTML = '<i class="fa-solid fa-xmark"></i>';
        const origIdx = it.origIdx;
        rm.addEventListener('click', (ev) => {
          ev.stopPropagation();
          _genealCurrentSlots[g].splice(origIdx, 1);
          _genealLayoutDirty = true;
          _genealSyncOptsLayout();
          renderGenealogyTree(rootDirs);
        });
        div.appendChild(rm);
        fo.appendChild(div);
        svg.appendChild(fo);
      });
      // Petits boutons "+" overlay dans chaque gap (et aux 2 extremites de
      // la rangee). Cliquables sans deplacer les cartes -> l'utilisateur
      // voit le layout reel pendant qu'il edite. On omet le "+" qui serait
      // place entre deux spacers : ajouter un espace de plus la ne sert a
      // rien (les espaces consecutifs sont equivalents a un seul plus large).
      const PLUS_SZ = 28;
      const count = items.length;
      for (let i = 0; i <= count; i++) {
        const prev = i > 0      ? items[i - 1] : null;
        const next = i < count  ? items[i]     : null;
        if (prev && prev.type === 'spacer' && next && next.type === 'spacer') continue;
        // Position centrale du "gap" avant le slot i (ou apres le dernier
        // si i === count). Le gap a une largeur HGAP entre 2 slots ; aux
        // extremites, on place le bouton a HGAP/2 du bord du slot voisin.
        let gapCenter;
        if (i === 0) {
          gapCenter = xs[0] - HGAP / 2;
        } else if (i === count) {
          const last = items.length - 1;
          gapCenter = xs[last] + itemWidth(items[last]) + HGAP / 2;
        } else {
          gapCenter = xs[i - 1] + itemWidth(prev) + HGAP / 2;
        }
        const fo = document.createElementNS(ns, 'foreignObject');
        fo.setAttribute('x', gapCenter - PLUS_SZ / 2);
        fo.setAttribute('y', gy + CH / 2 - PLUS_SZ / 2);
        fo.setAttribute('width',  PLUS_SZ);
        fo.setAttribute('height', PLUS_SZ);
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'geneal-add-spacer';
        b.title = 'Ins&eacute;rer un espace ici';
        b.innerHTML = '<i class="fa-solid fa-plus"></i>';
        const insertAt = i;
        b.addEventListener('click', (ev) => {
          ev.stopPropagation();
          _genealCurrentSlots[g].splice(insertAt, 0, '');
          _genealLayoutDirty = true;
          _genealSyncOptsLayout();
          renderGenealogyTree(rootDirs);
        });
        fo.appendChild(b);
        svg.appendChild(fo);
      }
    }
  }

  grid.innerHTML = '';
  grid.className = 'geneal-tree-wrap' + (genealFitWidth ? ' fit-width' : '');  // override grid styles

  // Barre de controle S/M/L au-dessus de l'arbre
  const ctrlBar = document.createElement('div');
  ctrlBar.className = 'geneal-tree-controls';
  const sizeGrp = document.createElement('div');
  sizeGrp.className = 'frise-ctrl-group';
  ['S', 'M', 'L'].forEach(s => {
    const b = document.createElement('button');
    b.type = 'button';
    b.className = 'frise-ctrl' + (s === genealCardSize ? ' on' : '');
    b.textContent = s;
    b.title = 'Taille des cartes : ' + s;
    b.addEventListener('click', () => {
      genealCardSize = s;
      localStorage.setItem('geneal.size', s);
      renderGenealogyTree(rootDirs);  // re-render avec nouvelle taille
    });
    sizeGrp.appendChild(b);
  });
  ctrlBar.appendChild(sizeGrp);
  // Bouton "Ajuster a la largeur" : bascule l'echelle de l'arbre pour qu'il
  // tienne dans la largeur visible (pratique sur TV). Quand actif, S/M/L ne
  // changent plus que le rapport hauteur de l'arbre mis a l'echelle.
  const fitBtn = document.createElement('button');
  fitBtn.type = 'button';
  fitBtn.className = 'frise-ctrl' + (genealFitWidth ? ' on' : '');
  fitBtn.innerHTML = '<i class="fa-solid fa-arrows-left-right-to-line"></i> Ajuster';
  fitBtn.title = 'Ajuster l’arbre à la largeur de l’écran';
  fitBtn.addEventListener('click', () => {
    genealFitWidth = !genealFitWidth;
    localStorage.setItem('geneal.fit', genealFitWidth ? '1' : '0');
    renderGenealogyTree(rootDirs);
  });
  ctrlBar.appendChild(fitBtn);
  // En mode edition : hint + bouton "Reinitialiser" pour revenir au layout auto.
  if (isEditing) {
    const hint = document.createElement('span');
    hint.className = 'geneal-edit-hint';
    hint.innerHTML = '<i class="fa-solid fa-arrows-up-down-left-right"></i> Glissez les cartes pour les r&eacute;organiser';
    ctrlBar.appendChild(hint);
    const reset = document.createElement('button');
    reset.type = 'button';
    reset.className = 'frise-ctrl geneal-reset-layout';
    reset.innerHTML = '<i class="fa-solid fa-rotate-left"></i> R&eacute;initialiser';
    reset.title = 'Efface le layout manuel et revient au placement automatique';
    reset.addEventListener('click', () => {
      if (!confirm('Effacer le layout manuel et revenir au placement automatique ?')) return;
      _genealCurrentSlots = {};
      _genealLayoutDirty  = true;
      if (info && info.opts) info.opts.geneal_layout = {};
      renderGenealogyTree(rootDirs);
    });
    ctrlBar.appendChild(reset);
  }
  grid.appendChild(ctrlBar);
  grid.appendChild(svg);
}

function renderFilterHint(data) {
  let hint = $('#filter-hint');
  if (!hint) {
    hint = document.createElement('div');
    hint.id = 'filter-hint';
    hint.className = 'filter-hint';
    $('#grid').after(hint);
  }
  const items     = data.items || [];
  const reachable = data.reachable || 0;
  // Don't show in intro mode (the cover/text page is the content).
  const introMode = items.length === 0 && (data.cover || data.text);
  if (introMode) { hint.hidden = true; return; }

  // "Filter too high" hint only counts photos the user can actually see by
  // lowering the filter (i.e. note >= group floor). Photos rated below the
  // group floor are unreachable and would never be shown \u2014 treat them as
  // if absent.
  if (items.length === 0 && reachable > 0) {
    const n = data.note_min || info.note_min || 0;
    const stars = '\u2605'.repeat(n);
    hint.innerHTML =
      '<i class="fa-solid fa-circle-info"></i> ' +
      'Aucune photo n\u2019atteint le filtre <b>' + stars + '</b> (' + n + ' \u00e9toile' + (n > 1 ? 's' : '') + ' min) ' +
      'mais ce dossier contient <b>' + reachable + '</b> photo' + (reachable > 1 ? 's' : '') + ' accessible' + (reachable > 1 ? 's' : '') + '. ' +
      'Ouvrez le panneau <i class="fa-solid fa-filter"></i> Filtres pour baisser la note minimum.';
    hint.hidden = false;
  } else if (items.length === 0) {
    hint.innerHTML =
      '<i class="fa-solid fa-folder-open"></i> Aucune photo dans ce dossier, choisissez un sous-dossier.';
    hint.hidden = false;
  } else {
    hint.hidden = true;
  }
}

function applyJustifiedLayout() {
  const grid = $('#grid');
  const tiles = $$('.grid .tile');
  if (!tiles.length) return;
  const containerW = grid.clientWidth;
  const targetH = Math.max(80, Math.round(albumSize * 0.85));
  const gap = info.opts.marge_min || 6;

  let row = [], rowAR = 0;

  function flushRow(isLast) {
    if (!row.length) return;
    const naturalW = rowAR * targetH;
    const availW   = containerW - (row.length - 1) * gap;
    let scale = availW / naturalW;
    if (isLast && scale > 1.4) scale = 1;  // avoid stretching the last row too much
    const h = Math.round(targetH * scale);
    for (const t of row) {
      const ar = parseFloat(t.dataset.ar) || 1;
      t.style.width  = Math.round(ar * h) + 'px';
      t.style.height = h + 'px';
    }
    row = []; rowAR = 0;
  }

  for (const t of tiles) {
    const ar = parseFloat(t.dataset.ar) || 1;
    const projectedW = (rowAR + ar) * targetH + row.length * gap;
    if (row.length && projectedW > containerW * 1.05) flushRow(false);
    row.push(t);
    rowAR += ar;
  }
  flushRow(true);
}

// Re-justify on window resize
let justifyResizeTimer = null;
window.addEventListener('resize', () => {
  if (info?.opts?.layout !== 'justified') return;
  clearTimeout(justifyResizeTimer);
  justifyResizeTimer = setTimeout(applyJustifiedLayout, 150);
});

// Buckets de vignettes disponibles cote serveur (thumb.php). Le palier 400
// evite de sauter de 240 a 600 quand une colonne fait ~300-380 px.
const THUMB_BUCKETS = [120, 240, 400, 600, 1600];

// Choisit le plus petit bucket >= largeur AFFICHEE reelle x densite d'ecran,
// pour que le navigateur REDUISE toujours la vignette (net) plutot que de
// l'AGRANDIR (flou). C'est la clef de la nettete facon ACDSee.
function pickThumbBucket(displayWpx) {
  const dpr = window.devicePixelRatio || 1;
  const need = Math.ceil((displayWpx || 1) * dpr);
  return THUMB_BUCKETS.find(x => x >= need) || 1600;
}

// Largeur reelle d'une colonne dans le grid album (masonry/justified/square).
// Meme calcul que applyMasonryLayout : la largeur effective est presque
// toujours > albumSize (le reste de la division est reparti sur les colonnes),
// d'ou l'agrandissement/flou si on dimensionne d'apres albumSize seul.
// Mise en cache (clientWidth + albumSize) : getComputedStyle n'est appele
// qu'au miss, pas pour chacune des centaines de tuiles.
let _albumColWCache = { w: -1, size: -1, val: 0 };
function albumTileColW() {
  const g = document.getElementById('grid');
  if (!g) return albumSize;
  const cw = g.clientWidth;
  if (_albumColWCache.w === cw && _albumColWCache.size === albumSize && _albumColWCache.val) {
    return _albumColWCache.val;
  }
  const cs = getComputedStyle(g);
  const padL = parseFloat(cs.paddingLeft)  || 0;
  const padR = parseFloat(cs.paddingRight) || 0;
  const containerW = cw - padL - padR;
  if (!(containerW > 0)) return albumSize;
  const gap  = parseFloat(cs.getPropertyValue('--grid-gap'))  || 6;
  const colW = parseFloat(cs.getPropertyValue('--thumb-max')) || albumSize;
  const cols = Math.max(1, Math.floor((containerW + gap) / (colW + gap)));
  const val  = (containerW - (cols - 1) * gap) / cols;
  _albumColWCache = { w: cw, size: albumSize, val };
  return val;
}

function buildTile(it) {
  const el = document.createElement('div');
  el.className = 'tile';
  el.dataset.file = it.f;
  // Aspect ratio pour les layouts justified/masonry. Pour les videos sans
  // w/h connus on utilise 16/9 (format le plus courant), sinon 1.
  const ar = (it.w && it.h) ? (it.w / it.h) : (it.v ? (16/9) : 1);
  el.dataset.ar = ar.toFixed(4);

  // Selection checkbox (visible only when body has .edit-mode)
  const check = document.createElement('span');
  check.className = 'check';
  check.innerHTML = '<i class="fa-solid fa-check"></i>';
  check.addEventListener('click', (ev) => {
    ev.stopPropagation();
    toggleSelected(it.f);
    el.classList.toggle('selected', selected.has(it.f));
    updateToolbarCounts();
  });
  el.appendChild(check);
  if (selected.has(it.f)) el.classList.add('selected');

  // Avec ffmpeg, on peut maintenant generer une miniature JPG aussi pour
  // les videos (extraction d'une frame). thumb.php se charge de detecter
  // le type. En cas d'erreur (ffmpeg manquant), on retombe sur le placeholder.
  const bucket = pickThumbBucket(albumTileColW());
  const img = document.createElement('img');
  img.loading = 'lazy';
  // En scope "toute la base", la photo peut etre hors du groupe : &all=1 pour
  // que thumb.php la serve meme sans le bypass verif_droits.
  img.src = thumbUrl(it.f, bucket) + (_gridAllScope ? '&all=1' : '');
  img.alt = it.n;
  img.addEventListener('error', () => {
    // Repli : remplace l'img par un placeholder stylise selon le type.
    img.remove();
    const ph = document.createElement('div');
    ph.className = 'video-thumb';  // reuse du style placeholder
    let icon = 'fa-image';  // image generique (fichier image dont le thumb a echoue)
    if (it.doc)      icon = 'fa-file-pdf';
    else if (it.v)   icon = 'fa-film';
    else {
      // Image cassee : icone d'avertissement pour qu'on identifie le probleme.
      icon = 'fa-triangle-exclamation';
      ph.classList.add('thumb-broken');
    }
    ph.innerHTML = '<i class="fa-solid ' + icon + '"></i><span class="vname">' + escapeHtml(it.n) + '</span>';
    el.appendChild(ph);
    if (!it.v && !it.doc) reportThumbError(img.src);
  }, { once: true });
  el.appendChild(img);

  // Badge duree pour les videos (en bas a droite, type Synology Photos).
  if (it.v && it.dur) {
    const dur = document.createElement('span');
    dur.className = 'tile-duration';
    dur.textContent = formatDuration(it.dur);
    el.appendChild(dur);
  }

  if (!info.opts.paNew && it.a) {
    const dot = document.createElement('span');
    dot.className = 'new-dot new-' + it.a;
    dot.title = 'Photo r?cente';
    el.appendChild(dot);
  }

  // Stars on tile: visible only in admin mode (CSS gates this too).
  // Always rendered so we can update on rate change without rebuilding.
  const note = document.createElement('span');
  note.className = 'note';
  note.dataset.r = it.r || 0;
  note.innerHTML = '<i class="fa-solid fa-star"></i> ' + (it.r || 0);
  note.addEventListener('click', (ev) => {
    ev.stopPropagation();
    if (info.admin) openPhotoAdmin(it);
  });
  el.appendChild(note);

  if (it.v) {
    const vm = document.createElement('span');
    vm.className = 'video-mark';
    vm.innerHTML = '<i class="fa-solid fa-play"></i>';
    el.appendChild(vm);
  }

  // Badge "designee comme couverture" : visible uniquement en mode edit
  // (le CSS finit de gerer la visibilite). Affiche le nom du/des dossier(s)
  // couvert(s). Clic = retire la designation cover (avec confirm).
  if (it.cv) {
    const cb = document.createElement('span');
    cb.className = 'cover-badge';
    const owners = Array.isArray(it.cof) ? it.cof : [];
    // Affichage : bookmark + nom court du 1er dossier (ou "+N" si plusieurs)
    const shortName = (d) => {
      const last = d.split('/').filter(Boolean).pop() || d;
      return last.replace(/^\d+:/, '').replace(/_/g, ' ');
    };
    let label = 'cover';
    if (owners.length === 1) label = shortName(owners[0]);
    else if (owners.length > 1) label = shortName(owners[0]) + ' +' + (owners.length - 1);
    cb.innerHTML = '<i class="fa-solid fa-bookmark"></i> <span>' + escapeHtml(label) + '</span>';
    cb.title = owners.length === 1
      ? 'Couverture de \xAB ' + shortName(owners[0]) + ' \xBB (cliquer pour retirer)'
      : (owners.length > 1
          ? 'Couverture de :\n  - ' + owners.map(shortName).join('\n  - ') + '\n(cliquer pour retirer)'
          : 'Designee comme couverture (cliquer pour retirer)');
    cb.addEventListener('click', async (ev) => {
      ev.stopPropagation();
      if (!info.admin || owners.length === 0) return;
      // Si plusieurs dossiers, on demande lequel retirer.
      let target;
      if (owners.length === 1) {
        if (!confirm('Retirer la designation cover de \xAB ' + shortName(owners[0]) + ' \xBB ?')) return;
        target = owners[0];
      } else {
        const list = owners.map((d, i) => (i + 1) + '. ' + shortName(d)).join('\n');
        const ans = prompt('Cette photo est cover de plusieurs dossiers :\n' + list + '\n\nNumero a retirer (vide = annuler) :');
        if (!ans) return;
        const idx = parseInt(ans, 10) - 1;
        if (!Number.isInteger(idx) || idx < 0 || idx >= owners.length) return;
        target = owners[idx];
      }
      try {
        const r = await fetch('api.php?action=unset_cover', {
          method: 'POST', credentials: 'same-origin',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
          body: 'd=' + encodeURIComponent(target),
        });
        const j = await r.json();
        if (!r.ok || j.error) throw new Error(j.error || 'failed');
        flashToast('Couverture retir\xE9e de \xAB ' + shortName(target) + ' \xBB');
        if (currentDir) await loadAlbum(currentDir);
      } catch (e) { flashToast('Erreur: ' + e.message); }
    });
    el.appendChild(cb);
  }

  // Hover -> custom HTML tooltip with lazy-fetched EXIF.
  attachTooltip(el, it);
  // Clicking the tile (image area) always opens the lightbox.
  // In edit mode, selection is done by clicking the round checkbox only.
  el.addEventListener('click', () => openPhotoByFile(it.f));
  return el;
}

function toggleSelected(f) {
  if (selected.has(f)) selected.delete(f);
  else selected.add(f);
}

// =============================================================================
// Custom HTML tooltip
// =============================================================================

const tooltipMetaCache = new Map();
// ?l?ment actuellement survol? (utilis? pour annuler un fetch en cours quand
// la souris a quitt? la tuile avant la r?ponse).
let tooltipHoverEl = null;

function attachTooltip(el, it, extra = {}) {
  // On touch devices there is no hover. Instead of skipping the tooltip, wire a
  // long-press (press and hold) to reveal it; a normal tap still opens the tile.
  if (!window.matchMedia || !window.matchMedia('(hover: hover)').matches) {
    attachLongPressTooltip(el, it, extra);
    return;
  }
  el.addEventListener('pointerenter', async (ev) => {
    if (ev.pointerType && ev.pointerType !== 'mouse') return;
    tooltipHoverEl = el;
    let data = tooltipMetaCache.get(it.f);
    if (!data) {
      try {
        data = await api('photo', _gridAllScope ? { f: it.f, all: '1' } : { f: it.f });
        tooltipMetaCache.set(it.f, data);
      } catch (_e) { return; }
    }
    // Si la souris a quitt? la tuile pendant le fetch, on n'affiche rien.
    if (tooltipHoverEl !== el) return;
    const html = formatTooltipHTML(data, it, extra);
    if (html) showTooltip(ev, html);
  });
  el.addEventListener('pointermove', moveTooltip);
  el.addEventListener('pointerleave', () => {
    if (tooltipHoverEl === el) tooltipHoverEl = null;
    hideTooltip();
  });
}

// Touch equivalent of the hover tooltip: press and hold (~0.5s) on a tile to
// reveal the EXIF tooltip. A normal tap still opens the tile, because the click
// that ends the long-press is suppressed (one-shot, capture phase) so neither
// the grid nor the frise click handler fires. Scrolling (pointer move beyond a
// small tolerance) or an early release cancels the pending long-press. The
// tooltip is dismissed on the next tap or scroll anywhere.
function attachLongPressTooltip(el, it, extra = {}) {
  const LONG_MS = 500;
  const MOVE_TOL = 22;   // tolerance au micro-mouvement du doigt (etait 12)
  let timer = null, sx = 0, sy = 0;
  const clear = () => { if (timer) { clearTimeout(timer); timer = null; } };
  const removeKill = () => {
    if (el._lpKill) { el.removeEventListener('click', el._lpKill, true); el._lpKill = null; }
  };

  el.addEventListener('pointerdown', (ev) => {
    if (ev.pointerType === 'mouse') return;
    removeKill();              // drop any stale suppressor from a previous press
    sx = ev.clientX; sy = ev.clientY;
    clear();
    timer = setTimeout(async () => {
      timer = null;
      let data = tooltipMetaCache.get(it.f);
      if (!data) {
        try {
          data = await api('photo', _gridAllScope ? { f: it.f, all: '1' } : { f: it.f });
          tooltipMetaCache.set(it.f, data);
        } catch (_e) { return; }
      }
      const html = formatTooltipHTML(data, it, extra);
      if (!html) return;
      showTooltip({ clientX: sx, clientY: sy }, html);
      // Suppress the click that ends this long-press so the tile does not also
      // open the lightbox / frise item. One-shot, capture phase.
      el._lpKill = (e) => { e.stopPropagation(); e.preventDefault(); removeKill(); };
      el.addEventListener('click', el._lpKill, true);
      // Dismiss the tooltip on the next tap or scroll anywhere (deferred so the
      // current touch sequence does not immediately close it).
      setTimeout(() => {
        const dismiss = () => {
          hideTooltip();
          document.removeEventListener('pointerdown', dismiss, true);
        };
        document.addEventListener('pointerdown', dismiss, true);
      }, 0);
    }, LONG_MS);
  });

  el.addEventListener('pointermove', (ev) => {
    if (timer && (Math.abs(ev.clientX - sx) > MOVE_TOL || Math.abs(ev.clientY - sy) > MOVE_TOL)) clear();
  });
  el.addEventListener('pointerup', clear);
  // NB (repare la regression de l'appui long sur mobile) : on ne coupe PLUS le
  // timer sur 'pointercancel'. Les navigateurs Android recents emettent un
  // pointercancel pendant un appui long immobile (tentative de menu natif), ce
  // qui tuait l'info-bulle. Un vrai scroll est deja annule par 'pointermove'.
  // el.addEventListener('pointercancel', clear);   // <-- retire volontairement
  // Suppress the browser's native long-press image menu (open/save/copy/share)
  // so it does not hijack our long-press tooltip on touch devices.
  el.addEventListener('contextmenu', (e) => e.preventDefault());
}

// Filets de s?curit? : si pour une raison ou une autre le pointerleave n'est
// pas re?u (tuile retir?e du DOM, scroll qui d?place l'?l?ment sous la souris,
// changement d'onglet.), on cache le tooltip sur ces signaux globaux.
window.addEventListener('scroll', () => hideTooltip(), true);
window.addEventListener('blur', () => hideTooltip());
document.addEventListener('visibilitychange', () => { if (document.hidden) hideTooltip(); });

function showTooltip(ev, html) {
  const t = $('#tooltip');
  t.innerHTML = html;
  t.classList.add('show');
  positionTooltip(ev.clientX, ev.clientY);
}

function moveTooltip(ev) {
  if (!$('#tooltip').classList.contains('show')) return;
  positionTooltip(ev.clientX, ev.clientY);
}

function positionTooltip(x, y) {
  const t = $('#tooltip');
  const r = t.getBoundingClientRect();
  let left = x + 14;
  let top  = y + 14;
  if (left + r.width  > window.innerWidth  - 8) left = x - r.width - 14;
  if (top  + r.height > window.innerHeight - 8) top  = y - r.height - 14;
  t.style.left = Math.max(4, left) + 'px';
  t.style.top  = Math.max(4, top)  + 'px';
}

function hideTooltip() {
  tooltipHoverEl = null;
  $('#tooltip').classList.remove('show');
}

function formatTooltipHTML(data, it, extra = {}) {
  const o = info.opts || {};
  // En mode engrenage (?dition), toutes les options Tooltips sont forc?es ? ON
  // pour que l'admin voie tout pendant qu'il ?dite.
  const editMode = document.body.classList.contains('edit-mode');
  // tt_url est un cas a part : meme en edition, si l'utilisateur a clique
  // "Tout deselectionner" (ttUrlForced=false), l'URL redevient pilotee par la
  // config au lieu d'etre forcee a ON.
  const tt = (key) => {
    if (key === 'tt_url' && !ttUrlForced) return o[key] !== false;
    return editMode ? true : (o[key] !== false);
  };
  const html = [];
  if (tt('tt_filename')) {
    html.push('<div class="tt-name">' + escapeHtml(data.name) + '</div>');
  }
  // En mode frise, on affiche le(s) dossier(s) d'origine (chemins sans le
  // pr?fixe "albums/"). Si la photo a des doublons (mode unique), on liste
  // toutes les copies. On retire les pr?fixes d'ordre "NN:" et on remplace
  // les "_" par des espaces, comme c?t? serveur.
  const fmtDir = (path) => path.replace(/^albums\//, '').split('/').slice(0, -1)
    .map(s => s.replace(/^\d+:/, '').replace(/_/g, ' ')).join(' / ');
  if (extra.showDir && it && it.f) {
    const paths = (extra.dups && extra.dups.length > 1) ? extra.dups : [it.f];
    const dirs = paths.map(fmtDir).filter(Boolean);
    if (dirs.length === 1) {
      html.push('<div class="tt-dir">' + escapeHtml(dirs[0]) + '</div>');
    } else if (dirs.length > 1) {
      html.push('<div class="tt-dir"><b>Pr?sente dans :</b><br>' +
        dirs.map(d => '&bull; ' + escapeHtml(d)).join('<br>') + '</div>');
    }
  }
  if (data.note && tt('tt_note')) {
    html.push('<div class="tt-stars">' + '<i class="fa-solid fa-star"></i>'.repeat(data.note) + '</div>');
  }
  const metaParts = [];
  if (data.date && tt('tt_date')) {
    let d = '<span class="tt-date">' + escapeHtml(formatDate(data.date)) + '</span>';
    if (data.exif && data.exif.auto_date) d += ' <span class="tt-sep">(auto)</span>';
    metaParts.push(d);
  }
  // Ville de prise de vue (IPTC City, ou geocodage GPS cote serveur).
  if (data.city && tt('tt_date')) {
    metaParts.push('<span class="tt-city">📍 ' + escapeHtml(data.city) + '</span>');
  }
  // Donnees de prise de vue (ouverture, vitesse, ISO, focale, dimensions,
  // appareil) : pilotees par le meme toggle "Date" puisque c'est de la
  // metadonnee EXIF de la photo.
  if (data.exif && tt('tt_date')) {
    const e = data.exif;
    const sub = [];
    if (e.aperture) sub.push('f/' + e.aperture);
    if (e.shutter)  sub.push(formatShutter(e.shutter));
    if (e.iso)      sub.push('ISO ' + e.iso);
    if (e.focal)    sub.push(e.focal + 'mm');
    if (sub.length) metaParts.push(sub.join('<span class="tt-sep">\xB7</span>'));
    if (e.width && e.height) {
      let dim = e.width + '\xD7' + e.height;
      if (e.size_kb) dim += '<span class="tt-sep">\xB7</span>' + e.size_kb + ' Ko';
      metaParts.push(dim);
    }
    // Camera make + model
    const cam = formatCamera(e.make, e.model);
    if (cam) metaParts.push(escapeHtml(cam));
  }
  // Metadonnees video (duree, codec, dimensions). Utilise le toggle tt_date
  // comme les metadonnees photo.
  if (it && it.v && tt('tt_date')) {
    const vsub = [];
    if (it.dur) vsub.push(formatDuration(it.dur));
    if (it.codec) vsub.push(it.codec.toUpperCase());
    if (it.w && it.h) vsub.push(it.w + '\xD7' + it.h);
    if (vsub.length) metaParts.push(vsub.join('<span class="tt-sep">\xB7</span>'));
  }
  if (metaParts.length) html.push('<div class="tt-meta">' + metaParts.join('<br>') + '</div>');
  // Chemin/URL du fichier (option tt_url, OFF par defaut) : le chemin relatif
  // tel quel (ex. albums/Famille/IMG_1234.jpg), utile pour identifier ou
  // copier l'emplacement exact de la photo.
  if (tt('tt_url') && it && it.f) {
    html.push('<div class="tt-path">' + escapeHtml(it.f) + '</div>');
  }
  if (data.comment)     html.push('<div class="tt-comment">' + escapeHtml(data.comment) + '</div>');
  // Mots-cles IPTC + ages des personnes :
  //   - tt_iptc ON  : on liste TOUS les kw (chips libres + chips dores pour
  //                    les personnes matches avec leur age)
  //   - tt_iptc OFF + tt_age ON : on n'affiche QUE les chips personnes
  //                                (utile : on veut pas montrer les kw libres
  //                                mais on veut quand meme voir qui est sur
  //                                la photo et son age)
  //   - tt_iptc OFF + tt_age OFF : rien
  if (data.kw && data.kw.length) {
    const ages = data.kw_ages || {};
    const showAllIptc   = tt('tt_iptc');
    const showAgeOnly   = !showAllIptc && tt('tt_age');
    if (showAllIptc || showAgeOnly) {
      const parts = [];
      for (const k of data.kw) {
        const a = ages[k];
        if (a && a.age) {
          parts.push('<span class="tt-iptc-tag tt-iptc-person">'
                   + escapeHtml(a.name) + ' '
                   + '<span class="tt-iptc-age">(' + escapeHtml(ageStr(a.age)) + ')</span>'
                   + '</span>');
        } else if (showAllIptc) {
          // kw libre : visible uniquement si tt_iptc ON
          parts.push('<span class="tt-iptc-tag">' + escapeHtml(k) + '</span>');
        }
      }
      if (parts.length) html.push('<div class="tt-iptc">' + parts.join(' ') + '</div>');
    }
  }
  // Repli : si aucune metadonnee n'est disponible (image sans EXIF, sans note,
  // sans IPTC) ET que tt_filename est OFF, on affiche quand meme le nom de
  // fichier pour qu'il y ait toujours un tooltip.
  if (!html.length && data.name) {
    html.push('<div class="tt-name">' + escapeHtml(data.name) + '</div>');
  }
  return html.join('');
}

// Format MM:SS ou H:MM:SS pour une duree video en secondes.
function formatDuration(seconds) {
  const s = Math.floor(seconds);
  const h = Math.floor(s / 3600);
  const m = Math.floor((s % 3600) / 60);
  const sec = s % 60;
  const pad = (n) => String(n).padStart(2, '0');
  if (h > 0) return h + ':' + pad(m) + ':' + pad(sec);
  return m + ':' + pad(sec);
}

function formatDate(d) {
  // d is "YYYY:MM:DD HH:MM:SS"
  const [date, time] = d.split(' ');
  const [y, mo, day] = date.split(':');
  const months = ['janvier','f\u00e9vrier','mars','avril','mai','juin','juillet','ao\u00fbt','septembre','octobre','novembre','d\u00e9cembre'];
  const m = months[parseInt(mo, 10) - 1] || mo;
  let s = `${parseInt(day,10)} ${m} ${y}`;
  if (time) {
    const [h, mn] = time.split(':');
    s += ` (${h}h${mn})`;
  }
  return s;
}

function thumbUrl(file, w) {
  return 'thumb.php?w=' + w + '&f=' + encodeURIComponent(file);
}

// When an <img> fails to load a thumb, fetch the URL once to grab the
// server's text error and surface it as a toast. We only show the first
// error per page load to avoid spamming when many tiles fail at once.
let thumbErrorReported = false;
async function reportThumbError(url) {
  if (thumbErrorReported) return;
  thumbErrorReported = true;
  try {
    const r = await fetch(url, { credentials: 'same-origin' });
    const txt = await r.text();
    flashToast('Miniature: ' + (txt.trim() || ('HTTP ' + r.status)), 8000);
  } catch (_) {
    flashToast('Miniature: erreur r\u00e9seau');
  }
}

// =============================================================================
// Lightbox (PhotoSwipe v5)
// =============================================================================

function setupLightbox() {
  lightbox = new PhotoSwipeLightbox({
    pswpModule: () => Promise.resolve({ default: PhotoSwipe }),
    showHideAnimationType: 'fade',
    bgOpacity: 0.95,
  });

  // Custom UI: download button + share button
  lightbox.on('uiRegister', () => {
    // Rotation manuelle (admin) : pour les photos dont l'orientation EXIF a ete
    // "cuite" et qui restent couchees. ⟲ = anti-horaire, ⟳ = horaire.
    lightbox.pswp.ui.registerElement({
      name: 'rotate-ccw',
      order: 2,
      isButton: true,
      tagName: 'button',
      html: '<i class="fa-solid fa-rotate-left"></i>',
      onInit: (el, pswp) => {
        el.setAttribute('title', 'Tourner à gauche (90°)');
        el.style.color = 'white';
        el.style.fontSize = '18px';
        el.style.display = info.admin ? '' : 'none';
        pswp.on('change', () => {
          el.style.display = (info.admin && !pswp.currSlide.data.isVideo) ? '' : 'none';
        });
        el.addEventListener('click', () => rotateCurrentPhoto(pswp, 'ccw'));
      },
    });
    lightbox.pswp.ui.registerElement({
      name: 'rotate-cw',
      order: 3,
      isButton: true,
      tagName: 'button',
      html: '<i class="fa-solid fa-rotate-right"></i>',
      onInit: (el, pswp) => {
        el.setAttribute('title', 'Tourner à droite (90°)');
        el.style.color = 'white';
        el.style.fontSize = '18px';
        el.style.display = info.admin ? '' : 'none';
        pswp.on('change', () => {
          el.style.display = (info.admin && !pswp.currSlide.data.isVideo) ? '' : 'none';
        });
        el.addEventListener('click', () => rotateCurrentPhoto(pswp, 'cw'));
      },
    });
    lightbox.pswp.ui.registerElement({
      name: 'download',
      order: 8,
      isButton: true,
      tagName: 'button',
      onInit: (el, pswp) => {
        el.innerHTML = '<i class="fa-solid fa-download"></i>';
        el.setAttribute('title', 'T?l?charger');
        el.style.color = 'white';
        el.style.fontSize = '18px';
        el.addEventListener('click', async () => {
          const slide = pswp.currSlide.data;
          await downloadOrShareFile(slide.downloadUrl, slide.basename || 'photo.jpg');
        });
      },
    });
    lightbox.pswp.ui.registerElement({
      name: 'share',
      order: 9,
      isButton: true,
      tagName: 'button',
      html: '<i class="fa-solid fa-share-nodes"></i>',
      onInit: (el, pswp) => {
        el.setAttribute('title', 'Partager');
        el.style.color = 'white';
        el.style.fontSize = '18px';
        el.addEventListener('click', () => {
          const slide = pswp.currSlide.data;
          shareUrl(buildShareURL(currentDir, slide.fpath));
        });
      },
    });
    // --- Controles du diaporama : [plus lent] [play/pause] [delai] [plus rapide] ---
    lightbox.pswp.ui.registerElement({
      name: 'slideshow-slower',
      order: 4,
      isButton: true,
      tagName: 'button',
      html: '<i class="fa-solid fa-angles-left"></i>',
      onInit: (el) => {
        el.setAttribute('title', 'Plus lent');
        el.style.color = 'white';
        el.style.fontSize = '16px';
        el.addEventListener('click', () => slideshowChangeDelay(+1000));
      },
    });
    lightbox.pswp.ui.registerElement({
      name: 'slideshow',
      order: 5,
      isButton: true,
      tagName: 'button',
      onInit: (el, pswp) => {
        slideshowBtnEl = el;
        el.style.color = 'white';
        el.style.fontSize = '18px';
        updateSlideshowUI();
        el.addEventListener('click', () => slideshowSetOn(!slideshowOn));
        // Reprogramme l'avance a chaque changement de slide (auto ou manuel).
        pswp.on('change', () => slideshowScheduleNext());
        // Nettoyage a la fermeture : on coupe l'auto-defilement et le wake-lock.
        pswp.on('destroy', () => {
          slideshowSetOn(false);
          slideshowBtnEl = null;
          slideshowDelayEl = null;
        });
      },
    });
    lightbox.pswp.ui.registerElement({
      name: 'slideshow-delay',
      order: 6,
      isButton: false,
      tagName: 'div',
      onInit: (el) => {
        el.className = 'pswp__slideshow-delay';
        slideshowDelayEl = el;
        updateSlideshowUI();
      },
    });
    lightbox.pswp.ui.registerElement({
      name: 'slideshow-faster',
      order: 7,
      isButton: true,
      tagName: 'button',
      html: '<i class="fa-solid fa-angles-right"></i>',
      onInit: (el) => {
        el.setAttribute('title', 'Plus rapide');
        el.style.color = 'white';
        el.style.fontSize = '16px';
        el.addEventListener('click', () => slideshowChangeDelay(-1000));
      },
    });
    // Caption (filename + note + EXIF)
    lightbox.pswp.ui.registerElement({
      name: 'caption',
      order: 9,
      isButton: false,
      appendTo: 'root',
      html: '',
      onInit: (el, pswp) => {
        el.className = 'pswp__caption';
        pswp.on('change', () => updateCaption(el, pswp.currSlide.data));
      },
    });
  });

  // Videos integrees : lecture de la slide courante, pause des autres, arret
  // complet a la fermeture.
  lightbox.on('change', () => videoSlideActivate(lightbox.pswp));
  // A l'ouverture, le contenu html n'est insere qu'apres l'animation : on
  // active la video des que sa slide est ajoutee au DOM.
  lightbox.on('contentAppend', ({ content }) => {
    if (content.data && content.data.isVideo) setTimeout(() => videoSlideActivate(lightbox.pswp));
  });
  lightbox.on('close', () => {
    lightbox.pswp.element.querySelectorAll('.pswp-video-wrap video').forEach(v => {
      v.pause();
      v.removeAttribute('src');
      v.load();
    });
  });

  lightbox.init();
}

async function updateCaption(el, slide) {
  // En mode frise, on indique aussi le(s) dossier(s) d'origine. Si la photo
  // a des doublons, on affiche un badge ?N et on liste tous les chemins.
  let dirLine = '';
  let dupBadge = '';
  if (friseIsOpen() && slide.fpath) {
    const fmtDir = (path) => path.replace(/^albums\//, '').split('/').slice(0, -1)
      .map(s => s.replace(/^\d+:/, '').replace(/_/g, ' ')).join(' / ');
    const dups = (slide.dups && slide.dups.length > 1) ? slide.dups : null;
    if (dups) {
      dupBadge = ' <span class="dup-count">&times;' + dups.length + '</span>';
      const dirs = dups.map(fmtDir).filter(Boolean);
      dirLine = '<div class="dir"><b>Pr&eacute;sente dans :</b><br>' +
        dirs.map(d => '&bull; ' + escapeHtml(d)).join('<br>') + '</div>';
    } else {
      const dir = fmtDir(slide.fpath);
      if (dir) dirLine = '<div class="dir">' + escapeHtml(dir) + '</div>';
    }
  }
  el.innerHTML = '<div class="name">' + escapeHtml(slide.basename || '') + dupBadge + '</div>'
                + dirLine
                + '<div class="meta">Chargement...</div>';
  try {
    const data = await api('photo', slide.allScope ? { f: slide.fpath, all: 1 } : { f: slide.fpath });
    let meta = '';
    if (data.date && info.opts.tt_date !== false) {
      meta += escapeHtml(formatDate(data.date));
      if (data.exif && data.exif.auto_date) meta += ' <span style="color:#888">(auto)</span>';
    }
    if (data.exif) {
      const e = data.exif;
      const parts = [];
      if (e.aperture) parts.push('f/' + e.aperture);
      if (e.shutter)  parts.push(formatShutter(e.shutter));
      if (e.iso)      parts.push('ISO ' + e.iso);
      if (e.focal)    parts.push(e.focal + 'mm');
      if (parts.length) meta += '  &middot;  ' + parts.join(' &middot; ');
      if (e.width && e.height) meta += '  &middot;  ' + e.width + '\xD7' + e.height;
      const cam = formatCamera(e.make, e.model);
      if (cam) meta += '<br>' + escapeHtml(cam);
    }
    if (data.comment) meta += '<br>' + escapeHtml(data.comment);
    if (data.age && info.opts.tt_age !== false) {
      meta += '<br>' + escapeHtml(ageStr(data.age));
    }
    if (data.kw && data.kw.length && info.opts.tt_iptc) {
      meta += '<br>' + data.kw.map(k => '<span class="iptc-tag">' + escapeHtml(k) + '</span>').join(' ');
    }

    let stars = '';
    if (info.admin) {
      stars = '<span class="stars editable">';
      for (let i = 1; i <= 5; i++) {
        const on = i <= data.note ? 'fa-solid' : 'fa-regular';
        stars += `<span data-n="${i}"><i class="${on} fa-star"></i></span>`;
      }
      stars += '</span>';
    } else if (data.note) {
      stars = '<span class="stars">';
      for (let i = 1; i <= data.note; i++) stars += '<i class="fa-solid fa-star"></i>';
      stars += '</span>';
    }

    el.innerHTML = '<div class="name">' + escapeHtml(slide.basename || '') + dupBadge + stars + '</div>'
                  + dirLine
                  + '<div class="meta">' + meta + '</div>';

    if (info.admin) {
      el.querySelectorAll('.stars span').forEach(sp => {
        sp.addEventListener('click', async (ev) => {
          // Ne pas laisser le clic remonter a PhotoSwipe (sinon tap =
          // bascule/fermeture des controles : l'ecran ne reste pas en place).
          ev.stopPropagation();
          ev.preventDefault();
          const n = parseInt(sp.dataset.n, 10);
          try {
            await api('rate&f=' + encodeURIComponent(slide.fpath) + '&n=' + n);
            updateCaption(el, slide);
            // Also update the tile in grid
            const tile = $('.tile[data-file="' + cssEscape(slide.fpath) + '"]');
            if (tile) {
              let noteEl = tile.querySelector('.note');
              if (!noteEl) {
                noteEl = document.createElement('span');
                noteEl.className = 'note';
                tile.appendChild(noteEl);
              }
              noteEl.innerHTML = '<i class="fa-solid fa-star"></i> ' + n;
            }
          } catch (e) { console.error(e); }
        });
      });
    }
  } catch (e) {
    el.innerHTML = '<div class="name">' + escapeHtml(slide.basename || '') + '</div>'
                  + '<div class="meta">Erreur EXIF</div>';
  }
}

function openPhotoByFile(fpath) {
  if (!currentItems.length) return;
  const idx = currentItems.findIndex(it => it.f === fpath);
  if (idx < 0) return;
  openPhotoAt(idx);
}

// Native HTML5 player for video items. PhotoSwipe v5 only does still images.
function openVideo(it) {
  let dlg = document.getElementById('video-dlg');
  if (!dlg) {
    dlg = document.createElement('dialog');
    dlg.id = 'video-dlg';
    dlg.innerHTML = '<button class="video-close" aria-label="Fermer"><i class="fa-solid fa-xmark"></i></button><video controls preload="metadata" playsinline></video>';
    document.body.appendChild(dlg);
    dlg.querySelector('.video-close').addEventListener('click', () => dlg.close());
    dlg.addEventListener('close', () => {
      const v = dlg.querySelector('video');
      v.pause();
      v.removeAttribute('src');
      v.load();
      // Sortir du fullscreen si on y est encore.
      if (document.fullscreenElement) document.exitFullscreen().catch(() => {});
    });
    const v = dlg.querySelector('video');
    // Double-clic sur la video = bascule plein ecran (alternative aux
    // controles natifs, parfois bloques par certains navigateurs en
    // contexte <dialog>).
    v.addEventListener('dblclick', () => toggleVideoFullscreen(v));
    // Touche F = fullscreen, Escape = fermer (la dialog ferme deja sur Esc
    // mais pas si on est en fullscreen : on sort d'abord du fullscreen).
    dlg.addEventListener('keydown', (ev) => {
      if (ev.key === 'f' || ev.key === 'F') {
        ev.preventDefault();
        toggleVideoFullscreen(v);
      }
    });
  }
  const v = dlg.querySelector('video');
  // 1ere tentative : streaming direct du fichier original (rapide, sans CPU).
  v.src = 'media.php?f=' + encodeURIComponent(it.f);
  v.dataset.fallback = '0';
  // Si le navigateur ne sait pas decoder (HEVC, AV1, MPEG-2 etc.), on
  // bascule vers transcode.php qui re-encode en H.264/AAC a la volee.
  v.onerror = () => {
    if (v.dataset.fallback === '1') return;  // deja en mode fallback
    v.dataset.fallback = '1';
    console.warn('Lecture native echouee, passage en transcoding');
    // Reset complet de l'element video : apres une erreur de decodage il
    // reste en "error state" et v.play() est ignore. La sequence
    // removeAttribute + load() vide vide entierement son MediaSource.
    v.removeAttribute('src');
    v.load();
    // Maintenant on charge le flux transcode. autoplay declenche play()
    // automatiquement des que les premieres frames sont decodables.
    v.autoplay = true;
    v.src = 'transcode.php?f=' + encodeURIComponent(it.f);
    v.load();
    // Filet de securite si autoplay est bloque par le navigateur (cas rare
    // ici puisque l'utilisateur a deja interagi en cliquant sur la tuile).
    v.addEventListener('canplay', () => {
      if (v.paused) v.play().catch((e) => console.warn('play() rejete:', e));
    }, { once: true });
  };
  dlg.showModal();
  v.play().catch(() => {});
}

function toggleVideoFullscreen(v) {
  if (document.fullscreenElement) {
    document.exitFullscreen().catch(() => {});
  } else {
    // requestFullscreen direct sur <video> (plus fiable que sur <dialog>).
    const req = v.requestFullscreen
             || v.webkitRequestFullscreen
             || v.mozRequestFullScreen
             || v.msRequestFullscreen;
    if (req) req.call(v).catch(() => {});
  }
}

// Slide PhotoSwipe "html" pour une video : lecteur natif integre au
// visualiseur, pour garder suivant/precedent entre photos et videos. Le src
// n'est pose qu'a l'affichage (videoSlideActivate) : PhotoSwipe precharge les
// slides voisines et on ne veut pas lancer leur telechargement.
function videoSlide(it, opts = {}) {
  const src = 'media.php?f=' + encodeURIComponent(it.f);
  const fallback = 'transcode.php?f=' + encodeURIComponent(it.f);
  return {
    html: '<div class="pswp-video-wrap" style="position:absolute;inset:50px 0 60px;'
        + 'display:flex;align-items:center;justify-content:center">'
        + '<video controls playsinline preload="none" style="max-width:100%;max-height:100%"'
        + ' data-src="' + escapeHtml(src) + '" data-fallback-src="' + escapeHtml(fallback) + '"></video></div>',
    isVideo: true,
    basename: it.n,
    fpath: it.f,
    allScope: !!opts.all,
    downloadUrl: 'download.php?f=' + encodeURIComponent(it.f),
    dups: it._dups || [it.f],
  };
}

// Met en pause toutes les videos du visualiseur puis lance celle de la slide
// courante (si c'en est une).
function videoSlideActivate(pswp) {
  pswp.element.querySelectorAll('.pswp-video-wrap video').forEach(v => v.pause());
  const slide = pswp.currSlide;
  if (!slide || !slide.data.isVideo || !slide.container) return;
  const v = slide.container.querySelector('video');
  if (!v) return;
  if (!v.getAttribute('src')) {
    v.dataset.fallback = '0';
    // Si le navigateur ne sait pas decoder (HEVC, AV1...), bascule sur
    // transcode.php (meme logique que l'ancien lecteur openVideo).
    v.onerror = () => {
      if (v.dataset.fallback === '1') return;
      v.dataset.fallback = '1';
      v.removeAttribute('src');
      v.load();
      v.autoplay = true;
      v.src = v.dataset.fallbackSrc;
      v.load();
    };
    // Barre de controles du lecteur : on empeche PhotoSwipe d'interpreter le
    // glisser sur la barre de progression comme un swipe vers la slide voisine.
    v.addEventListener('pointerdown', (ev) => {
      const r = v.getBoundingClientRect();
      if (ev.clientY > r.bottom - 60) ev.stopPropagation();
    });
    v.addEventListener('dblclick', () => toggleVideoFullscreen(v));
    v.src = v.dataset.src;
  }
  v.play().catch(() => {});
}

// Construit les slides PhotoSwipe a partir d'une liste d'items (dossier ou
// frise). Partage entre l'ouverture normale d'une photo et le diaporama.
function buildSlides(items, opts = {}) {
  // En mode "toute la collection" (all), les photos sont hors du perimetre du
  // groupe : on ajoute &all=1 pour que thumb.php / action_photo les servent.
  const allFlag = opts.all ? '&all=1' : '';
  return items.map(it => {
    if (it.v) return videoSlide(it, { all: opts.all });
    // Fall back to a placeholder if the API didn't provide dims (videos, etc.)
    const w = it.w || 1600;
    const h = it.h || 1200;
    // Cap displayed size to thumb max width so PhotoSwipe doesn't upscale.
    const dispW = Math.min(w, 1600);
    const dispH = Math.round(h * (dispW / w));
    return {
      src: thumbUrl(it.f, 1600) + allFlag,
      width: dispW,
      height: dispH,
      basename: it.n,
      fpath: it.f,
      allScope: !!opts.all,
      downloadUrl: 'download.php?f=' + encodeURIComponent(it.f),
    };
  });
}

// Tourne la photo courante de 90 degres (admin). Met a jour la slide en place
// (nouvelles dimensions + cache-buster) sans fermer le visualiseur.
async function rotateCurrentPhoto(pswp, dir) {
  if (!info.admin) return;
  const slide = pswp && pswp.currSlide && pswp.currSlide.data;
  if (!slide || !slide.fpath) return;
  try {
    const res = await api('rotate_photo&f=' + encodeURIComponent(slide.fpath) + '&dir=' + dir);
    const v = res.v || Date.now();
    const baseSrc = thumbUrl(slide.fpath, 1600) + (slide.allScope ? '&all=1' : '');
    slide.src = baseSrc + '&v=' + v;
    // Dimensions inversees apres 90°, plafonnees a la largeur max des vignettes.
    const dispW = Math.min(res.w, 1600);
    slide.width  = dispW;
    slide.height = Math.round(res.h * (dispW / res.w));
    // Coherence a la reouverture / dans la grille.
    const it = currentItems && currentItems.find(x => x.f === slide.fpath);
    if (it) { it.w = res.w; it.h = res.h; }
    pswp.refreshSlideContent(pswp.currIndex);
    // Rafraichit la vignette correspondante dans la grille (bust cache navigateur).
    const tile = document.querySelector('.tile[data-file="' + (window.CSS && CSS.escape ? CSS.escape(slide.fpath) : slide.fpath) + '"]');
    const img = tile && tile.querySelector('img');
    if (img && img.src) img.src = img.src.split('&v=')[0] + '&v=' + v;
    flashToast('Photo tournée');
  } catch (e) {
    flashToast('Rotation : ' + (e.message || 'erreur'));
  }
}

async function openPhotoAt(index) {
  slideshowOn = false;  // ouverture manuelle d'une photo : pas d'auto-defilement
  // En scope "toute la base", buildSlides ajoute &all=1 pour que action_photo
  // serve l'image hors du perimetre du groupe.
  lightbox.loadAndOpen(index, buildSlides(currentItems, { all: _gridAllScope }));
}

// =============================================================================
// Diaporama (auto-defilement PhotoSwipe)
// =============================================================================
//
// 3 modes lances depuis le menu du bouton "lecture" de la topbar :
//   - dir-chrono    : photos du dossier courant, ordre chronologique
//   - dir-random    : photos du dossier courant, ordre aleatoire
//   - album-random  : toutes les photos de l'album, aleatoire (mode "TV")
// L'avance se fait via pswp.next() (PhotoSwipe boucle par defaut), reprogrammee
// a chaque changement de slide pour que la navigation manuelle relance le
// compte a rebours. Un wake-lock empeche la mise en veille de l'ecran (TV).

let slideshowOn = false;
let slideshowTimer = null;
let slideshowDelay = Math.min(60000, Math.max(1000,
  parseInt(localStorage.getItem('slideshow.delay') || '5000', 10) || 5000));
let slideshowWakeLock = null;
let slideshowBtnEl = null;     // bouton play/pause dans PhotoSwipe
let slideshowDelayEl = null;   // afficheur du delai dans PhotoSwipe
let slideshowRandom = false;   // le mode courant est-il aleatoire ?

function shuffleArray(a) {
  for (let i = a.length - 1; i > 0; i--) {
    const j = Math.floor(Math.random() * (i + 1));
    [a[i], a[j]] = [a[j], a[i]];
  }
  return a;
}

function slideshowScheduleNext() {
  clearTimeout(slideshowTimer);
  slideshowTimer = null;
  if (!slideshowOn || !lightbox || !lightbox.pswp) return;
  slideshowTimer = setTimeout(() => {
    if (!slideshowOn || !lightbox || !lightbox.pswp) return;
    const pswp = lightbox.pswp;
    // Fin d'un cycle aleatoire : on re-melange avant de reboucler, sinon
    // PhotoSwipe rejouerait indefiniment le meme ordre "aleatoire".
    if (slideshowRandom && pswp.getNumItems() >= 3
        && pswp.currIndex >= pswp.getNumItems() - 1) {
      slideshowReshuffle(pswp);
    } else {
      pswp.next();
    }
  }, slideshowDelay);
}

// Re-melange le dataSource pour le cycle suivant. PhotoSwipe lit dataSource[i]
// a la volee : muter le tableau en place suffit, il faut juste reconstruire les
// slides deja instanciees (holder courant + voisins, dont l'index 0 preloade
// par la boucle) qui pointent encore sur l'ancien ordre.
function slideshowReshuffle(pswp) {
  const ds = pswp.options.dataSource;
  if (!Array.isArray(ds) || ds.length < 3) { pswp.next(); return; }
  const shown = ds[pswp.currIndex];
  shuffleArray(ds);
  // Evite de rouvrir le nouveau cycle sur la photo qu'on vient d'afficher.
  if (ds[0] === shown) { [ds[0], ds[1]] = [ds[1], ds[0]]; }
  pswp.goTo(0);  // declenche 'change' -> reprogramme l'avance
  try {
    (pswp.mainScroll.itemHolders || []).forEach(h => {
      if (h && typeof h.index === 'number') pswp.refreshSlideContent(h.index);
    });
  } catch (e) { /* internals PhotoSwipe : best effort */ }
}

function updateSlideshowUI() {
  document.body.classList.toggle('slideshow-running', slideshowOn);
  if (slideshowBtnEl) {
    slideshowBtnEl.innerHTML = slideshowOn
      ? '<i class="fa-solid fa-pause"></i>'
      : '<i class="fa-solid fa-play"></i>';
    slideshowBtnEl.setAttribute('title', slideshowOn ? 'Pause' : 'Reprendre le diaporama');
  }
  if (slideshowDelayEl) slideshowDelayEl.textContent = Math.round(slideshowDelay / 1000) + 's';
}

function slideshowSetOn(on) {
  slideshowOn = on;
  if (on) {
    slideshowScheduleNext();
    slideshowAcquireWakeLock();
  } else {
    clearTimeout(slideshowTimer);
    slideshowTimer = null;
    slideshowReleaseWakeLock();
  }
  updateSlideshowUI();
}

function slideshowChangeDelay(deltaMs) {
  slideshowDelay = Math.min(60000, Math.max(1000, slideshowDelay + deltaMs));
  localStorage.setItem('slideshow.delay', String(slideshowDelay));
  updateSlideshowUI();
  if (slideshowOn) slideshowScheduleNext();  // relance le compte a rebours
}

async function slideshowAcquireWakeLock() {
  try {
    if ('wakeLock' in navigator && !slideshowWakeLock) {
      slideshowWakeLock = await navigator.wakeLock.request('screen');
      // Le wake-lock saute quand l'onglet repasse en arriere-plan : on le
      // reacquiert au retour si le diaporama tourne toujours.
      slideshowWakeLock.addEventListener('release', () => { slideshowWakeLock = null; });
    }
  } catch (e) { /* non supporte / refuse : tant pis */ }
}

function slideshowReleaseWakeLock() {
  try { if (slideshowWakeLock) slideshowWakeLock.release(); } catch (e) {}
  slideshowWakeLock = null;
}

// Reacquisition du wake-lock au retour de l'onglet (le navigateur le libere
// automatiquement quand la page passe en arriere-plan).
document.addEventListener('visibilitychange', () => {
  if (document.visibilityState === 'visible' && slideshowOn) slideshowAcquireWakeLock();
});

async function startSlideshow(mode) {
  let items;
  if (mode === 'album-random' || mode === 'all-random') {
    // album-random = perimetre du groupe courant ; all-random = toute la
    // collection (all=1, reserve au super cote serveur).
    try {
      const data = await api('frise', mode === 'all-random' ? { all: 1 } : {});
      items = data.items || [];
    } catch (e) { showError(e.message); return; }
  } else {
    items = currentItems.slice();
  }
  // PhotoSwipe ne gere que les images fixes : on exclut les videos.
  items = items.filter(it => !it.v);
  if (!items.length) {
    alert('Aucune photo a afficher dans ce diaporama.');
    return;
  }
  if (mode === 'dir-chrono') {
    // Ordre chronologique ascendant (date EXIF, repli date fichier puis nom).
    items.sort((a, b) =>
      ((a.ts || a.t || 0) - (b.ts || b.t || 0)) || a.n.localeCompare(b.n));
  } else {
    shuffleArray(items);  // dir-random et album-random
  }
  slideshowRandom = (mode !== 'dir-chrono');  // determine le re-melange en fin de cycle
  slideshowOn = true;  // arme avant l'ouverture (le 1er 'change' programmera l'avance)
  lightbox.loadAndOpen(0, buildSlides(items, { all: mode === 'all-random' }));
  slideshowSetOn(true);
}

// --- Menu du diaporama (popup ancre sous le bouton lecture) ---
function toggleSlideshowMenu() {
  const menu = $('#slideshow-menu');
  if (!menu) return;
  if (menu.hidden) showSlideshowMenu(); else hideSlideshowMenu();
}

function showSlideshowMenu() {
  const menu = $('#slideshow-menu');
  const btn = $('#btn-slideshow');
  if (!menu || !btn) return;
  menu.hidden = false;
  // Positionne sous le bouton, aligne a droite pour ne pas deborder a droite.
  const r = btn.getBoundingClientRect();
  menu.style.top = (r.bottom + 6) + 'px';
  // Mesure la largeur reelle puis aligne le bord droit sur le bouton.
  const mw = menu.offsetWidth;
  let left = r.right - mw;
  if (left < 8) left = 8;
  menu.style.left = left + 'px';
}

function hideSlideshowMenu() {
  const menu = $('#slideshow-menu');
  if (menu) menu.hidden = true;
}

// =============================================================================
// Helpers
// =============================================================================

// On iOS Safari, an anchor with `download` saves into Files only \u2014 never the
// Photos library. The Web Share API (with `files`) lets the user pick "Save
// Image" and write the picture into Photos. Fall back to the classic anchor
// download elsewhere.
async function downloadOrShareFile(url, filename) {
  const isIOS = /iPad|iPhone|iPod/.test(navigator.userAgent);
  const canShareFiles = !!(navigator.canShare && navigator.share);

  if (isIOS && canShareFiles) {
    try {
      const resp = await fetch(url, { credentials: 'same-origin' });
      if (!resp.ok) throw new Error('fetch failed');
      const blob = await resp.blob();
      const file = new File([blob], filename, { type: blob.type || 'image/jpeg' });
      if (navigator.canShare({ files: [file] })) {
        await navigator.share({ files: [file], title: filename });
        return;
      }
    } catch (e) {
      // User cancelled or share unsupported -> fall back to plain download.
      if (e && e.name === 'AbortError') return;
    }
  }
  const a = document.createElement('a');
  a.href = url;
  a.setAttribute('download', filename);
  a.style.display = 'none';
  document.body.appendChild(a);
  a.click();
  a.remove();
}

// Build "make model" without repeating the manufacturer when the model
// already includes it (e.g. make=Canon, model="Canon EOS 450D").
function formatCamera(make, model) {
  const ma = (make || '').trim();
  const mo = (model || '').trim();
  if (!ma) return mo;
  if (!mo) return ma;
  if (mo.toLowerCase().startsWith(ma.toLowerCase())) return mo;
  return ma + ' ' + mo;
}

function escapeHtml(s) {
  return String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function cssEscape(s) {
  return String(s).replace(/(["\\])/g, '\\$1');
}

function formatShutter(s) {
  if (s >= 1) return s.toFixed(1) + 's';
  return '1/' + Math.round(1 / s) + 's';
}

function ageStr(a) {
  if (!a) return '';
  const parts = [];
  if (a.y) parts.push(a.y + ' an' + (a.y > 1 ? 's' : ''));
  if (a.m && a.y < 20) parts.push(a.m + ' mois');
  if (!a.y && !a.m && a.d) parts.push(a.d + ' jour' + (a.d > 1 ? 's' : ''));
  // Cas special : photo prise le jour de naissance -> y=m=d=0 -> parts vide
  if (!parts.length) return a.neg ? '\xE0 naitre' : 'Naissance';
  return (a.neg ? '- ' : '') + parts.join(' et ');
}

// =============================================================================
// Frise chronologique (timeline overlay)
// =============================================================================

// Pr?f?rences locales pour la frise (persist?es par localStorage).
// Par d?faut : taille S (120) et regroupement par ann?e.
let friseSize = (() => {
  const v = parseInt(localStorage.getItem('frise.size') || '120', 10);
  return [120, 240, 360].includes(v) ? v : 120;
})();
let friseGroup = localStorage.getItem('frise.group') === 'month' ? 'month' : 'year';
// Cl? v2 : repart sur le default ON pour tous (l'ancienne pouvait ?tre '0').
let friseUnique = localStorage.getItem('frise.unique.v2') !== '0';
// Disposition des tuiles dans la frise : square (defaut, tout carre),
// pinterest (masonry hauteurs variables), google (lignes de hauteur egale).
let friseLayout = (() => {
  const v = localStorage.getItem('frise.layout');
  return ['square', 'pinterest', 'google'].includes(v) ? v : 'square';
})();

// Etat du scope frise. null = frise globale (tout l'album du groupe).
// String = frise limitee a ce sous-arbre (ex: 'albums/X/Y').
let friseScopeDir = null;

async function openTimeline(scopeDir) {
  hideTooltip();
  friseScopeDir = scopeDir || null;
  const overlay = $('#frise-overlay');
  const content = $('#frise-content');
  content.innerHTML = '<div class="frise-empty">Chargement...</div>';
  overlay.hidden = false;
  document.querySelector('.frise-controls').hidden = false;
  document.body.classList.add('frise-open');
  document.body.style.overflow = 'hidden';
  syncFriseControls();
  updateToolbarCounts();  // recalcul cover/visibilit? des boutons en mode frise
  try {
    const params = friseScopeDir ? { d: friseScopeDir } : {};
    const data = await api('frise', params);
    friseItems = data.items || [];
    // Si le panneau de filtrage etait deja ouvert, rafraichir les bornes
    // Du/Au pour qu'elles refletent les dates de la frise.
    if (!$('#filter-panel').hidden) initFilterDateBounds();
    // D?tection rapide de doublons sur la liste tri?e : on cherche un voisin
    // identique (nom + ts + sz). Si aucun, on cache le bouton "unique".
    let hasDup = false;
    for (let i = 1; i < friseItems.length; i++) {
      const a = friseItems[i - 1], b = friseItems[i];
      if (a.n === b.n && a.ts === b.ts && a.sz === b.sz) { hasDup = true; break; }
    }
    $('#frise-unique').hidden = !hasDup;
    renderFrise();
  } catch (e) {
    content.innerHTML = '<div class="frise-empty">Erreur : ' + escapeHtml(e.message) + '</div>';
  }
}

function closeTimeline() {
  hideTooltip();
  $('#frise-overlay').hidden = true;
  document.querySelector('.frise-controls').hidden = true;
  document.body.classList.remove('frise-open');
  document.body.style.overflow = '';
  // Reset du scope : prochaine ouverture via topbar = frise globale.
  friseScopeDir = null;
  // friseItems contient le scope precedent : on les vide pour que la
  // prochaine ouverture refasse l'appel API avec le bon scope.
  friseItems = [];
  // Nettoie le bouton "Retour a la carte" s'il existe.
  showFriseBackToMap(false);
  updateToolbarCounts();  // restaure la logique cover-only standard
  if (!$('#filter-panel').hidden) initFilterDateBounds();
}

// ===========================================================================
// Carte GPS (Leaflet, charge a la demande)
// ===========================================================================

let _leafletLoaded = false;
let _mapInstance = null;
let _mapMarkers = [];
let _mapItems = [];                 // items courants affiches sur la carte
let _mapSelectMode = false;         // mode rectangle de selection
let _mapSelectedPaths = new Set();  // paths des photos selectionnees
let _mapSelectionRect = null;       // rectangle Leaflet en cours
let _mapDragStart = null;           // point de depart du drag
let _friseFromMap = false;          // indique si la frise courante vient d'une selection carte

// Charge Leaflet (CSS + JS) une fois. Renvoie une promesse resolue quand
// window.L est dispo.
async function ensureLeaflet() {
  if (_leafletLoaded && window.L) return;
  // CSS
  if (!document.querySelector('link[data-leaflet]')) {
    const css = document.createElement('link');
    css.rel = 'stylesheet';
    css.href = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css';
    css.dataset.leaflet = '1';
    document.head.appendChild(css);
  }
  // JS
  await new Promise((resolve, reject) => {
    if (window.L) return resolve();
    const s = document.createElement('script');
    s.src = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js';
    s.onload = resolve;
    s.onerror = () => reject(new Error('Echec chargement Leaflet'));
    document.head.appendChild(s);
  });
  _leafletLoaded = true;
}

// Ouvre la carte. Si scopeDir est null, scope = tout l'album. Sinon scope
// limite au sous-arbre du dossier.
async function openMap(scopeDir) {
  const overlay = $('#map-overlay');
  const titleEl = $('#map-title');
  const countEl = $('#map-count');
  overlay.hidden = false;
  document.body.style.overflow = 'hidden';

  // Titre
  if (scopeDir) {
    const last = scopeDir.split('/').filter(Boolean).pop() || '';
    titleEl.textContent = 'Carte de \xAB ' + last.replace(/^\d+:/, '').replace(/_/g, ' ') + ' \xBB';
  } else {
    titleEl.textContent = 'Carte de l\'album';
  }
  countEl.textContent = 'Chargement...';

  try {
    await ensureLeaflet();
    const params = scopeDir ? { d: scopeDir } : {};
    const data = await api('gps', params);
    const items = data.items || [];
    _mapItems = items;
    _mapSelectedPaths.clear();
    countEl.textContent = items.length + ' photo' + (items.length > 1 ? 's' : '') + ' geolocalisee' + (items.length > 1 ? 's' : '');

    // Init / reset map
    if (!_mapInstance) {
      _mapInstance = L.map('map-canvas', { worldCopyJump: true });
      L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; OpenStreetMap',
      }).addTo(_mapInstance);
      setupMapSelectionHandlers();
    }
    // Vide les markers precedents et le rectangle de selection eventuel
    for (const m of _mapMarkers) _mapInstance.removeLayer(m);
    _mapMarkers = [];
    if (_mapSelectionRect) {
      _mapInstance.removeLayer(_mapSelectionRect);
      _mapSelectionRect = null;
    }
    updateMapSelectionUI();

    if (items.length === 0) {
      _mapInstance.setView([46.6, 2.5], 5);  // France par defaut
      return;
    }

    // Pose les markers
    for (const it of items) {
      const m = L.marker([it.lat, it.lng]);
      m._photoPath = it.f;  // pour retrouver lors de la selection
      const date = it.ts ? new Date(it.ts * 1000).toLocaleDateString('fr-FR') : '';
      const popupHtml = '<a href="#" class="map-popup-link" data-file="' + it.f.replace(/"/g, '&quot;') + '">'
        + '<img class="map-popup-thumb" src="' + thumbUrl(it.f, 240) + '" alt="">'
        + '</a>'
        + (date ? '<div class="map-popup-meta">' + date + '</div>' : '');
      m.bindPopup(popupHtml, { maxWidth: 200 });
      m.on('popupopen', (ev) => {
        const link = ev.popup.getElement().querySelector('.map-popup-link');
        if (link) link.addEventListener('click', (e) => {
          e.preventDefault();
          // Ouvre la photo directement par-dessus la carte (comme la frise) :
          // on peut defiler les photos geolocalisees, et fermer le viewer
          // ramene sur la carte.
          openMapItem(it.f);
        });
      });
      m.addTo(_mapInstance);
      _mapMarkers.push(m);
    }
    // Ajuste le viewport pour englober tous les markers
    const group = L.featureGroup(_mapMarkers);
    _mapInstance.fitBounds(group.getBounds().pad(0.15));
    // Force un recalcul de taille (Leaflet ne mesure pas bien dans un overlay
    // initialement hidden).
    setTimeout(() => _mapInstance.invalidateSize(), 100);
  } catch (e) {
    countEl.textContent = 'Erreur : ' + e.message;
  }
}

// Viewer lance depuis un popup de la carte : diaporama de toutes les photos
// de la carte (_mapItems), demarre sur la photo cliquee. Videos incluses.
function openMapItem(fpath) {
  const it = _mapItems.find(x => x.f === fpath);
  if (!it) return;
  const photos = _mapItems;
  const slides = photos.map(x => {
    if (x.v) return videoSlide(x);
    const w = x.w || 1600;
    const h = x.h || 1200;
    const dispW = Math.min(w, 1600);
    const dispH = Math.round(h * (dispW / w));
    return {
      src: thumbUrl(x.f, 1600),
      width: dispW,
      height: dispH,
      basename: x.n,
      fpath: x.f,
      downloadUrl: 'download.php?f=' + encodeURIComponent(x.f),
      dups: [x.f],
    };
  });
  const realIdx = photos.findIndex(x => x.f === fpath);
  if (realIdx < 0) return;
  lightbox.loadAndOpen(realIdx, slides);
}

function closeMap() {
  $('#map-overlay').hidden = true;
  document.body.style.overflow = '';
}

// Active/desactive le mode selection : drag = rectangle de selection au lieu
// du panoramique standard.
function toggleMapSelectMode() {
  _mapSelectMode = !_mapSelectMode;
  $('#map-select-toggle').classList.toggle('on', _mapSelectMode);
  if (!_mapInstance) return;
  if (_mapSelectMode) {
    _mapInstance.dragging.disable();
    _mapInstance.boxZoom.disable();
    _mapInstance.getContainer().style.cursor = 'crosshair';
  } else {
    _mapInstance.dragging.enable();
    _mapInstance.boxZoom.enable();
    _mapInstance.getContainer().style.cursor = '';
  }
  // Reset selection (et le rectangle)
  _mapSelectedPaths.clear();
  if (_mapSelectionRect) {
    _mapInstance.removeLayer(_mapSelectionRect);
    _mapSelectionRect = null;
  }
  refreshMarkerSelectionStyle();
  updateMapSelectionUI();
}

// Installe les listeners drag-rectangle (mousedown/move/up). Appele une seule
// fois lors de la creation de _mapInstance.
function setupMapSelectionHandlers() {
  _mapInstance.on('mousedown', (e) => {
    if (!_mapSelectMode) return;
    _mapDragStart = e.latlng;
    if (_mapSelectionRect) {
      _mapInstance.removeLayer(_mapSelectionRect);
      _mapSelectionRect = null;
    }
  });
  _mapInstance.on('mousemove', (e) => {
    if (!_mapSelectMode || !_mapDragStart) return;
    const bounds = L.latLngBounds(_mapDragStart, e.latlng);
    if (_mapSelectionRect) {
      _mapSelectionRect.setBounds(bounds);
    } else {
      _mapSelectionRect = L.rectangle(bounds, {
        color: '#3aa0ff',
        weight: 2,
        fillOpacity: 0.1,
        interactive: false,
      }).addTo(_mapInstance);
    }
  });
  _mapInstance.on('mouseup', (e) => {
    if (!_mapSelectMode || !_mapDragStart) return;
    const bounds = L.latLngBounds(_mapDragStart, e.latlng);
    _mapDragStart = null;
    // Trouve les pins dans le rectangle.
    _mapSelectedPaths.clear();
    for (const m of _mapMarkers) {
      if (bounds.contains(m.getLatLng())) {
        _mapSelectedPaths.add(m._photoPath);
      }
    }
    refreshMarkerSelectionStyle();
    updateMapSelectionUI();
  });
}

// Applique la classe CSS .map-pin-selected aux markers selectionnes.
function refreshMarkerSelectionStyle() {
  for (const m of _mapMarkers) {
    const el = m.getElement();
    if (!el) continue;
    el.classList.toggle('map-pin-selected', _mapSelectedPaths.has(m._photoPath));
  }
}

// Met a jour le bouton "Voir la frise (N)" + son label.
function updateMapSelectionUI() {
  const btn = $('#map-view-frise');
  const label = $('#map-view-frise-label');
  const n = _mapSelectedPaths.size;
  if (n > 0) {
    btn.hidden = false;
    if (label) label.textContent = 'Voir la frise (' + n + ' photo' + (n > 1 ? 's' : '') + ')';
  } else {
    btn.hidden = true;
  }
}

// Ouvre la frise avec uniquement les photos selectionnees sur la carte.
async function openFriseFromMapSelection() {
  if (_mapSelectedPaths.size === 0) return;
  // On construit la liste des items a partir de _mapItems, dans le sens de
  // tri de l'album (sinon la frise sortirait toujours en ascendant alors que
  // l'utilisateur peut etre en mode descendant).
  const selectedItems = _mapItems.filter(it => _mapSelectedPaths.has(it.f));
  const sortDesc = (function () {
    // user_sort prioritaire si defini, sinon opts.sort de l'album
    const userSort = (typeof getUserSort === 'function') ? getUserSort() : null;
    const eff = userSort || (info && info.opts && info.opts.sort) || 'ASC';
    return eff === 'DESC';
  })();
  selectedItems.sort((a, b) => {
    const ta = (a.ts || 0), tb = (b.ts || 0);
    if (ta !== tb) return sortDesc ? (tb - ta) : (ta - tb);
    return (a.n || '').localeCompare(b.n || '');
  });
  // Format attendu par renderFrise : f, n, ts, w, h, etc. _mapItems en a deja.
  // On enrichit avec quelques champs manquants pour la compat.
  for (const it of selectedItems) {
    if (!('r' in it))  it.r  = 3;
    if (!('t' in it))  it.t  = it.ts || 0;
    if (!('sz' in it)) it.sz = 0;
    if (!('a' in it))  it.a  = 0;
  }
  closeMap();
  _friseFromMap = true;
  friseItems = selectedItems;
  friseScopeDir = null;
  // Ouvre l'overlay frise et rend directement avec nos items.
  $('#frise-overlay').hidden = false;
  document.querySelector('.frise-controls').hidden = false;
  document.body.classList.add('frise-open');
  document.body.style.overflow = 'hidden';
  syncFriseControls();
  updateToolbarCounts();
  // Affiche le bouton "Retour a la carte" dans la toolbar frise.
  showFriseBackToMap(true);
  renderFrise();
}

// Affiche/masque un bouton "<- Retour a la carte" dans la toolbar frise.
function showFriseBackToMap(show) {
  let btn = $('#frise-back-to-map');
  if (show && !btn) {
    btn = document.createElement('button');
    btn.id = 'frise-back-to-map';
    btn.type = 'button';
    btn.className = 'frise-close';
    btn.title = 'Retour a la carte';
    btn.innerHTML = '<i class="fa-solid fa-arrow-left"></i>';
    btn.addEventListener('click', () => {
      // Ferme la frise et rouvre la carte avec la selection preservee.
      closeTimeline();
      _friseFromMap = false;
      // Reouvre la carte avec son etat precedent (pins + selection).
      $('#map-overlay').hidden = false;
      document.body.style.overflow = 'hidden';
      // Force un invalidateSize() pour eviter le bug d'affichage Leaflet,
      // et rafraichit les classes selectionne (les pins peuvent etre
      // re-rendus sans la classe map-pin-selected).
      if (_mapInstance) setTimeout(() => {
        _mapInstance.invalidateSize();
        refreshMarkerSelectionStyle();
      }, 100);
    });
    // L'inserer en premier dans .frise-controls
    const ctrls = document.querySelector('.frise-controls');
    if (ctrls) ctrls.insertBefore(btn, ctrls.firstChild);
  } else if (!show && btn) {
    btn.remove();
  }
}

function syncFriseControls() {
  document.querySelectorAll('.frise-controls .frise-ctrl').forEach(btn => {
    if (btn.dataset.size)   btn.classList.toggle('on', parseInt(btn.dataset.size, 10) === friseSize);
    if (btn.dataset.group)  btn.classList.toggle('on', btn.dataset.group === friseGroup);
    if (btn.dataset.layout) btn.classList.toggle('on', btn.dataset.layout === friseLayout);
  });
  $('#frise-unique').classList.toggle('on', friseUnique);
}

const FRISE_MONTHS = ['janvier','f\u00e9vrier','mars','avril','mai','juin','juillet','ao\u00fbt','septembre','octobre','novembre','d\u00e9cembre'];

function renderFrise() {
  const content = $('#frise-content');
  content.innerHTML = '';
  if (!friseItems.length) {
    content.innerHTML = '<div class="frise-empty">Aucune photo dat?e ? afficher.</div>';
    return;
  }
  // Filtre ?ventuel (panneau ouvert / actif).
  let baseItems = filterIsActive() ? friseItems.filter(itemMatchesFilter) : friseItems;
  // Les fichiers sans date EXIF (videos, GIF, docs, photos sans EXIF) sont
  // acceptes : on utilise leur mtime comme repli pour le groupement.
  // Filtre "Photos sans date EXIF uniquement" : on ne garde que ceux sans ts.
  if (filterState.noDate) baseItems = baseItems.filter(it => !it.ts);

  // Mode UNIQUE : la liste est d?j? tri?e par ts ; les vrais doublons (m?me
  // nom de fichier + m?me date EXIF + m?me taille) sont donc cons?cutifs.
  // Comparaison voisine O(n), aucun hash, aucun aller-retour serveur.
  let displayItems;
  if (friseUnique) {
    displayItems = [];
    for (const it of baseItems) {
      const prev = displayItems[displayItems.length - 1];
      if (prev && prev.n === it.n && prev.ts === it.ts && prev.sz === it.sz) {
        prev._dups.push(it.f);
      } else {
        displayItems.push({ ...it, _dups: [it.f] });
      }
    }
  } else {
    displayItems = baseItems;
  }
  friseDisplay = displayItems;

  // Bandeau "masque" : sticky en haut, z-index 2 (sous .frise-month=3, mais
  // au-dessus des tiles=0). Cache toute image qui pourrait depasser au-dessus
  // de la barre du mois/annee pendant le scroll.
  const mask = document.createElement('div');
  mask.className = 'frise-scroll-mask';
  content.appendChild(mask);
  const root = $('#frise-overlay');
  const onScroll = () => {
    if (root.scrollTop > 10) mask.classList.add('show');
    else mask.classList.remove('show');
  };
  root.addEventListener('scroll', onScroll);
  onScroll();

  // Titre + total en haut de la frise.
  const total = document.createElement('div');
  total.className = 'frise-total';
  let scopeLabel;
  if (friseScopeDir) {
    scopeLabel = friseScopeDir
      .replace(/^albums\//, '')
      .split('/').map(s => s.replace(/^\d+:/, '').replace(/_/g, ' ')).join(' / ');
  } else {
    scopeLabel = 'tout l\'album';
  }
  let countTxt = displayItems.length + ' photo' + (displayItems.length > 1 ? 's' : '');
  if (friseUnique && displayItems.length < friseItems.length) {
    countTxt += ' (sur ' + friseItems.length + ', doublons masques)';
  }
  total.innerHTML = '<span class="frise-total-title">Frise chronologique de '
    + escapeHtml(scopeLabel) + '</span> &mdash; '
    + '<span class="frise-total-count">' + escapeHtml(countTxt) + '</span>';
  content.appendChild(total);

  // Groupement client-side : Mois (YYYY-MM) ou Annees (YYYY).
  // Si l'option "Age" (tt_age) est ON, le label remplace la date par l'age
  // calcule depuis la 1ere photo du groupe (utile pour les albums centres
  // sur une personne avec une config birthdays).
  const ageMode = info && info.opts && info.opts.tt_age !== false;
  const groups = [];
  let lastKey = null;
  for (const it of displayItems) {
    // "Meilleure date" pour le groupement : EXIF si dispo, sinon mtime du
    // fichier (it.t). Si vraiment rien (rare), groupe special "Sans date".
    const dateTs = it.ts || it.t || 0;
    let key, dateLabel;
    if (!dateTs) {
      key = '__nodate__';
      dateLabel = 'Sans date';
    } else {
      const d = new Date(dateTs * 1000);
      const y = d.getFullYear();
      const m = d.getMonth();
      key = friseGroup === 'year' ? String(y) : (y + '-' + String(m).padStart(2, '0'));
      dateLabel = friseGroup === 'year' ? String(y) : (FRISE_MONTHS[m] + ' ' + y);
    }
    if (key !== lastKey) {
      groups.push({ label: dateLabel, dateLabel, items: [] });
      lastKey = key;
    }
    groups[groups.length - 1].items.push(it);
  }
  // En mode age, on garde le label date d'origine et on ajoute l'age de
  // la 1ere photo du groupe entre parentheses (en plus petit, pas gras).
  if (ageMode) {
    for (const g of groups) {
      const first = g.items.find(x => x.age);
      if (!first) continue;
      const a = first.age;
      const yAbs = a.y || 0;
      const mAbs = a.m || 0;
      const parts = [];
      if (yAbs) parts.push(yAbs + (yAbs > 1 ? ' ans' : ' an'));
      if (mAbs) parts.push(mAbs + ' mois');
      if (!parts.length) parts.push('0 mois');
      const ageTxt = (a.neg ? '-' : '') + parts.join(' et ');
      g.ageTxt = ageTxt;
    }
  }
  // Index par fpath dans displayItems (pour ouvrir le bon item depuis la tuile).
  const idxByPath = new Map();
  displayItems.forEach((it, i) => idxByPath.set(it.f, i));

  // Taille r?elle demand?e au cache : on multiplie par le DPR (?crans r?tina)
  // pour que les images restent nettes, et on choisit le bucket disponible
  // le plus proche.
  // Les layouts frise (google/pinterest) elargissent les colonnes au-dela de
  // friseSize : marge ~1.3 pour viser un bucket >= largeur reelle affichee
  // (evite l'agrandissement/flou). pickThumbBucket applique le DPR.
  const thumbW = pickThumbBucket(friseSize * 1.3);

  for (const g of groups) {
    const h = document.createElement('h2');
    h.className = 'frise-month';
    h.textContent = g.label;
    if (g.ageTxt) {
      const ageSpan = document.createElement('span');
      ageSpan.className = 'frise-month-age';
      ageSpan.textContent = '  ( ' + g.ageTxt + ' )';
      h.appendChild(ageSpan);
    }
    const count = document.createElement('span');
    count.className = 'frise-month-count';
    count.textContent = String(g.items.length);
    h.appendChild(count);
    content.appendChild(h);
    const grid = document.createElement('div');
    grid.className = 'frise-grid frise-size-' + friseSize + ' layout-' + friseLayout;
    for (const it of g.items) {
      const idx = idxByPath.get(it.f);
      const dups = it._dups || [it.f];  // chemins de toutes les copies
      const tile = document.createElement('a');
      tile.className = 'frise-tile' + (it.v ? ' is-video' : '');
      tile.href = '#';
      tile.dataset.idx = String(idx);
      tile.dataset.file = it.f;
      // Aspect-ratio (width/height) pour les layouts pinterest/google.
      const ar = (it.w && it.h) ? (it.w / it.h) : (it.v ? (16/9) : 1);
      tile.dataset.ar = ar.toFixed(3);
      // En mode unique, le tile est s?lectionn? si N'IMPORTE quelle copie
      // est dans `selected`.
      if (dups.some(p => selected.has(p))) tile.classList.add('selected');
      const check = document.createElement('span');
      check.className = 'check';
      check.innerHTML = '<i class="fa-solid fa-check"></i>';
      check.addEventListener('click', (ev) => {
        ev.preventDefault();
        ev.stopPropagation();
        // Multi : si l'une des copies est d?j? s?lectionn?e on d?s?lectionne
        // toutes ; sinon on s?lectionne toutes.
        const anySel = dups.some(p => selected.has(p));
        if (anySel) dups.forEach(p => selected.delete(p));
        else dups.forEach(p => selected.add(p));
        tile.classList.toggle('selected', !anySel);
        updateToolbarCounts();
      });
      tile.appendChild(check);
      const img = document.createElement('img');
      img.src = thumbUrl(it.f, thumbW);
      img.loading = 'lazy';
      img.alt = '';
      img.addEventListener('error', () => {
        img.remove();
        const ph = document.createElement('div');
        ph.className = 'video-thumb';
        let icon = 'fa-image';
        if (it.doc)    icon = 'fa-file-pdf';
        else if (it.v) icon = 'fa-film';
        else { icon = 'fa-triangle-exclamation'; ph.classList.add('thumb-broken'); }
        ph.innerHTML = '<i class="fa-solid ' + icon + '"></i><span class="vname">' + escapeHtml(it.n) + '</span>';
        tile.appendChild(ph);
        if (!it.v && !it.doc) reportThumbError(img.src);
      }, { once: true });
      tile.appendChild(img);
      if (it.v) {
        const badge = document.createElement('span');
        badge.className = 'frise-video-badge';
        badge.innerHTML = '<i class="fa-solid fa-circle-play"></i>';
        tile.appendChild(badge);
        if (it.dur) {
          const dur = document.createElement('span');
          dur.className = 'tile-duration';
          dur.textContent = formatDuration(it.dur);
          tile.appendChild(dur);
        }
      }
      // Badge "xN" pour signaler les doublons fusionnes (signe multiplication).
      if (dups.length > 1) {
        const dupBadge = document.createElement('span');
        dupBadge.className = 'frise-dup-badge';
        dupBadge.textContent = '×' + dups.length;
        tile.appendChild(dupBadge);
      }
      tile.addEventListener('click', (ev) => {
        ev.preventDefault();
        openFriseItem(idx);
      });
      attachTooltip(tile, it, { showDir: true, dups });
      grid.appendChild(tile);
    }
    content.appendChild(grid);
  }
  // Layouts JS-driven (square = pur CSS, donc rien a faire).
  if (friseLayout === 'google')    applyFriseGoogleLayout();
  if (friseLayout === 'pinterest') applyFrisePinterestLayout();
}

// Layout "Pinterest" : meme algo que le grid album (masonry shortest-column).
// Les tuiles sont placees dans la colonne actuellement la plus courte ;
// l'ordre des photos est respecte de gauche a droite, de haut en bas.
function applyFrisePinterestLayout() {
  document.querySelectorAll('.frise-grid.layout-pinterest').forEach(grid => {
    const tiles = [...grid.querySelectorAll('.frise-tile')];
    if (!tiles.length) { grid.style.height = ''; return; }
    const cs = getComputedStyle(grid);
    const containerW = grid.clientWidth;
    const gap = parseFloat(cs.getPropertyValue('gap')) || parseFloat(cs.columnGap) || 4;
    const colW = friseSize;  // largeur cible d'une colonne = friseSize courant
    const cols = Math.max(1, Math.floor((containerW + gap) / (colW + gap)));
    const actualColW = (containerW - (cols - 1) * gap) / cols;
    const heights = new Array(cols).fill(0);
    for (const t of tiles) {
      const ar = parseFloat(t.dataset.ar) || 1;
      const tileH = actualColW / ar;
      let colIdx = 0;
      for (let i = 1; i < cols; i++) if (heights[i] < heights[colIdx]) colIdx = i;
      t.style.width  = actualColW + 'px';
      t.style.height = tileH + 'px';
      t.style.left   = (colIdx * (actualColW + gap)) + 'px';
      t.style.top    = heights[colIdx] + 'px';
      heights[colIdx] += tileH + gap;
    }
    grid.style.height = (Math.max(...heights) - gap) + 'px';
  });
}

// Layout "Google Photos" : lignes de hauteur egale, largeurs variables selon
// l'aspect ratio de chaque image. Algo simple : on accumule des tuiles dans
// la ligne courante jusqu'a ce que leur largeur cumulee depasse le conteneur,
// puis on ajuste la hauteur de la ligne pour qu'elle remplisse exactement.
function applyFriseGoogleLayout() {
  document.querySelectorAll('.frise-grid.layout-google').forEach(grid => {
    const tiles = [...grid.querySelectorAll('.frise-tile')];
    if (!tiles.length) return;
    const cs = getComputedStyle(grid);
    const containerW = grid.clientWidth;
    const gap = parseFloat(cs.getPropertyValue('gap')) || parseFloat(cs.columnGap) || 4;
    const targetH = friseSize;  // hauteur visee = friseSize courant

    let row = [];
    let sumAR = 0;
    const flush = (lastRow) => {
      if (!row.length) return;
      const totalGaps = (row.length - 1) * gap;
      // Derniere ligne incomplete : on garde la hauteur cible (sinon on
      // zoomerait absurdement quelques tuiles isolees).
      const h = lastRow ? targetH : (containerW - totalGaps) / sumAR;
      for (const t of row) {
        const ar = parseFloat(t.dataset.ar) || 1;
        t.style.width  = (ar * h) + 'px';
        t.style.height = h + 'px';
      }
      row = [];
      sumAR = 0;
    };
    for (const t of tiles) {
      const ar = parseFloat(t.dataset.ar) || 1;
      row.push(t);
      sumAR += ar;
      const rowW = sumAR * targetH + (row.length - 1) * gap;
      if (rowW >= containerW) flush(false);
    }
    flush(true);
  });
}

function openFriseItem(index) {
  // En mode unique, on navigue dans les items d?dupliqu?s ; sinon dans la
  // liste compl?te. Chaque slide porte ses copies (`dups`) pour que la
  // caption puisse les afficher.
  const source = friseDisplay.length ? friseDisplay : friseItems;
  const it = source[index];
  if (!it) return;
  const photos = source;
  const slides = photos.map(x => {
    if (x.v) return videoSlide(x);
    const w = x.w || 1600;
    const h = x.h || 1200;
    const dispW = Math.min(w, 1600);
    const dispH = Math.round(h * (dispW / w));
    return {
      src: thumbUrl(x.f, 1600),
      width: dispW,
      height: dispH,
      basename: x.n,
      fpath: x.f,
      downloadUrl: 'download.php?f=' + encodeURIComponent(x.f),
      dups: x._dups || [x.f],
    };
  });
  const realIdx = photos.findIndex(x => x.f === it.f);
  if (realIdx < 0) return;
  lightbox.loadAndOpen(realIdx, slides);
}

// Partage d'une selection filtree : le serveur enregistre la liste des
// fichiers (valable 30 jours) et renvoie un jeton ; le destinataire ouvre
// share.php?s=<jeton>, qui n'affiche que ces photos/videos (pas viewAlbum).
async function shareSelection(items, defaultTitle) {
  const files = (items || []).filter(it => !it.doc).map(it => it.f);
  if (!files.length) { flashToast('Aucune photo \u00e0 partager avec ce filtre.'); return; }
  const title = prompt('Titre du partage (' + files.length + ' fichier(s), lien valable 30 jours) :',
                       defaultTitle || '');
  if (title === null) return;
  // Grille issue d'une recherche "toute la base" : les photos peuvent etre
  // hors du groupe -> all (le serveur l'ignore si le groupe est verrouille).
  const all = items === _gridShown && _gridAllScope;
  try {
    const r = await fetch('api.php?action=share_create', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ title, files, all }),
    });
    const j = await r.json();
    if (!r.ok || j.error) throw new Error(j.error || 'HTTP ' + r.status);
    if (j.count < files.length) {
      flashToast(`${j.count} fichier(s) partagé(s) sur ${files.length} (les autres sont hors de vos droits).`);
    }
    const base = location.origin + location.pathname.replace(/index\.php$/, '');
    await shareUrl(base + 'share.php?s=' + j.token);
  } catch (e) {
    flashToast('Partage : ' + e.message);
  }
}

async function shareUrl(url) {
  // Sur tactile (t\u00e9l\u00e9phone/tablette), on ouvre le menu natif de partage
  // (WhatsApp, Mail, etc.). Sur desktop, on copie juste dans le presse-papier.
  const isTouch = window.matchMedia
    && window.matchMedia('(pointer: coarse)').matches;
  if (isTouch && navigator.share) {
    try { await navigator.share({ url }); return; } catch (e) { /* annul\u00e9 : on retombe sur la copie */ }
  }
  try {
    await navigator.clipboard.writeText(url);
    flashToast('Lien copi\u00e9');
  } catch (e) {
    prompt('Lien :', url);
  }
}

// Show a toast. ms=0 means persistent (no auto-dismiss); returns the element
// so the caller can call .remove() when done.
function flashToast(msg, ms = 4500) {
  const t = document.createElement('div');
  t.textContent = msg;
  t.style.cssText = 'position:fixed;bottom:20px;left:50%;transform:translateX(-50%);background:rgba(0,0,0,.85);color:white;padding:10px 16px;border-radius:6px;z-index:9999;font-size:13px;cursor:pointer;max-width:90%;text-align:center;';
  t.title = 'Cliquer pour fermer';
  t.addEventListener('click', () => t.remove());
  document.body.appendChild(t);
  if (ms > 0) setTimeout(() => t.remove(), ms);
  return t;
}
