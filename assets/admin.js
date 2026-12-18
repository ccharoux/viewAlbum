// admin.js - viewAlbum admin UI logic. Vanilla JS, no framework.
// Source: pure ASCII (non-ASCII chars use \uXXXX escapes).

const API = 'admin_api.php?action=';

let currentKey = null;     // currently edited group key (null = creating)
let dirTreeCache = null;   // lazy-loaded directory tree

const $ = (sel) => document.querySelector(sel);
const $$ = (sel) => Array.from(document.querySelectorAll(sel));

// ===========================================================================
// Boot
// ===========================================================================

let saveTimer = null;

document.addEventListener('DOMContentLoaded', async () => {
  // Si l'URL n'a pas ?p=..., on l'ajoute via replaceState (la session a deja
  // authentifie, on rend juste l'URL auto-suffisante pour copie/partage).
  try {
    const pass = (window.VA && window.VA.sessionPass) || '';
    if (pass) {
      const params = new URLSearchParams(location.search);
      if (params.get('p') !== pass) {
        params.set('p', pass);
        history.replaceState(history.state, '',
          location.pathname + '?' + params.toString() + location.hash);
      }
    }
  } catch (_e) { /* no-op */ }
  await loadGroups();
  // Read hash params: g=<group>&d=<dir>&tab=<tab>&c=<collection_key>
  const params = {};
  for (const seg of location.hash.replace(/^#/, '').split('&')) {
    const eq = seg.indexOf('=');
    if (eq > 0) params[seg.slice(0, eq)] = decodeURIComponent(seg.slice(eq + 1));
  }
  // Onglet a ouvrir (defaut : groups). Si tab=collections + c=<key>, on
  // bascule sur Collections et on selectionne cette collection.
  if (params.tab) {
    switchTab(params.tab);
    if (params.tab === 'collections' && params.c) {
      // Attend que la liste soit chargee puis selectionne
      const tryFocus = () => {
        const li = document.querySelector('#colls-list li[data-key="' + CSS.escape(params.c) + '"]');
        if (li) selectColl(params.c);
      };
      // Premier essai apres un tick (loadCollections est async)
      setTimeout(tryFocus, 100);
      setTimeout(tryFocus, 400);  // re-essai si la 1ere requete est lente
    }
  }
  if (params.g) selectGroup(params.g);
  if (params.d) {
    // Make the "Viewer" topbar link point back to that exact album
    const back = document.querySelector('.topbar-end a[href="./"]');
    if (back) {
      const sub = params.d.replace(/^albums\//, '').split('/').map(encodeURIComponent).join('/');
      back.href = './#/album/' + sub;
    }
  }
  $('#btn-new').addEventListener('click', newGroup);
  $('#btn-delete').addEventListener('click', deleteGroup);
  $('#btn-test').addEventListener('click', testGroup);
  $('#btn-reset-defaults').addEventListener('click', resetOptsToDefaults);
  if ($('#btn-maint-detect')) {
    $('#btn-maint-detect').addEventListener('click', refreshMaintStats);
  }
  if ($('#btn-maint-run')) {
    $('#btn-maint-run').addEventListener('click', () => {
      // Bouton bi-fonction : si une maintenance tourne, on demande l'arret
      // (verifie a chaque iteration de boucle). Sinon, on lance.
      if (window._maintRunning) {
        window._maintAborted = true;
        const btn = $('#btn-maint-run');
        if (btn) { btn.disabled = true; btn.textContent = 'Arret en cours...'; }
      } else {
        runMaintenance();
      }
    });
  }
  // Auto-coche "Refaire les miniatures manquantes" quand on coche "Corriger".
  const maintCorrect = $('#maint-correct');
  if (maintCorrect) {
    maintCorrect.addEventListener('change', () => {
      if (maintCorrect.checked) {
        const radios = document.querySelectorAll('input[name="maint-thumbs"]');
        const noneSelected = Array.from(radios).find(r => r.value === 'none' && r.checked);
        if (noneSelected) {
          const missing = Array.from(radios).find(r => r.value === 'missing');
          // N'auto-coche que si "missing" est dispo (sinon il n'y a rien a refaire).
          if (missing && !missing.disabled) missing.checked = true;
        }
      }
    });
  }
  // Collections : creation + delete + autosave sur edit
  if ($('#btn-coll-new'))    $('#btn-coll-new').addEventListener('click', collNew);
  if ($('#btn-coll-delete')) $('#btn-coll-delete').addEventListener('click', collDelete);
  if ($('#btn-coll-test'))   $('#btn-coll-test').addEventListener('click', collTest);
  if ($('#coll-form')) {
    $('#coll-form').addEventListener('input', scheduleCollSave);
    $('#coll-form').addEventListener('change', scheduleCollSave);
  }
  $('#btn-make-defaults').addEventListener('click', makeOptsDefaults);
  $('#btn-propagate-defaults').addEventListener('click', propagateDefaultsToAll);
  $('#groups-search').addEventListener('input', filterGroups);
  $('#picker-open').addEventListener('click', openPicker);
  $('#picker-apply').addEventListener('click', applyPicker);
  $('#picker-cancel').addEventListener('click', () => $('#picker').close());
  // Auto-save on any form change (debounced)
  $('#group-form').addEventListener('input', scheduleSave);
  $('#group-form').addEventListener('change', scheduleSave);
  // Drag the picker dialog by its title bar
  makeDraggable($('#picker'), $('#picker > h3'));
  // Tabs
  $$('.tab').forEach(t => t.addEventListener('click', () => switchTab(t.dataset.tab)));
  // G\u00e9n\u00e9ral form
  $('#global-form').addEventListener('submit', saveGlobal);
  $('#icon-upload-btn').addEventListener('click', uploadIcon);
  // Password visibility toggle (any .pass-toggle next to a password input)
  document.addEventListener('click', (ev) => {
    const btn = ev.target.closest('.pass-toggle');
    if (!btn) return;
    const inp = btn.previousElementSibling;
    if (!inp || inp.type !== 'password' && inp.type !== 'text') return;
    const show = inp.type === 'password';
    inp.type = show ? 'text' : 'password';
    const i = btn.querySelector('i');
    if (i) i.className = show ? 'fa-solid fa-eye-slash' : 'fa-solid fa-eye';
  });
});

function switchTab(name) {
  $$('.tab').forEach(t => t.classList.toggle('active', t.dataset.tab === name));
  $('#tab-groups').hidden      = (name !== 'groups');
  $('#tab-collections').hidden = (name !== 'collections');
  $('#tab-general').hidden     = (name !== 'general');
  $('#tab-db').hidden          = (name !== 'db');
  const tg = $('#tab-geneal'); if (tg) tg.hidden = (name !== 'geneal');
  if (name === 'general')     loadGlobal();
  if (name === 'db')          { loadIndexStats(); refreshMaintStats(); }
  if (name === 'collections') loadCollections();
  if (name === 'geneal')      loadGeneal();
}

// =============================================================================
// G\u00e9n\u00e9ral tab
// =============================================================================

async function loadGlobal() {
  try {
    const g = await api('global');
    const f = $('#global-form');
    f.elements['super_admin_pass'].value = g.super_admin_pass || '';
    f.elements['mail'].value = g.mail || '';
    if (f.elements['albums_dir']) f.elements['albums_dir'].value = g.albums_dir || '';
    f.elements['video_ext'].value = (g.video_ext || []).join(' ');
    if (f.elements['upload_max_w']) f.elements['upload_max_w'].value = String(g.upload_max_w ?? 1200);
    f.elements['upload_max_h'].value = String(g.upload_max_h ?? 1000);
    if (f.elements['resize_mode']) f.elements['resize_mode'].value = (g.resize_mode === 'longest') ? 'longest' : 'height';
    const o = g.default_opts || {};
    f.elements['default_opts.sort'].value = o.sort || 'ASC';
    f.elements['default_opts.note_min'].value = String(o.note_min ?? 0);
    f.elements['default_opts.thumb_max'].value = String(o.thumb_max ?? 240);
    f.elements['default_opts.layout'].value    = o.layout || 'masonry';
    f.elements['default_opts.skin'].value      = o.skin || 'dark';
    if (f.elements['default_opts.gap_miniature'])    f.elements['default_opts.gap_miniature'].value    = String(o.gap_miniature    ?? o.marge_min ?? 4);
    if (f.elements['default_opts.border_miniature']) f.elements['default_opts.border_miniature'].value = String(o.border_miniature ?? 0);
    if (f.elements['default_opts.border_view'])      f.elements['default_opts.border_view'].value      = String(o.border_view      ?? o.marge_max ?? 0);
    if (f.elements['default_opts.border_color'])     f.elements['default_opts.border_color'].value     = o.border_color || '#FFFFFF';
    if (f.elements['default_opts.border_radius'])    f.elements['default_opts.border_radius'].value    = String(o.border_radius ?? 4);
    f.elements['default_opts.paNew'].checked     = !!o.paNew;
    f.elements['default_opts.timeline'].checked  = !!o.timeline;
    if (f.elements['default_opts.map']) f.elements['default_opts.map'].checked = !!o.map;
    f.elements['default_opts.filter'].checked    = !!o.filter;
    f.elements['default_opts.exif'].checked      = o.exif !== false;
    f.elements['default_opts.zip'].checked       = !!o.zip;
    if (f.elements['default_opts.user_sort']) f.elements['default_opts.user_sort'].checked = !!o.user_sort;
    if (f.elements['default_opts.filter_album_only']) f.elements['default_opts.filter_album_only'].checked = !!o.filter_album_only;
    f.elements['default_opts.tt_filename'].checked = o.tt_filename !== false;
    f.elements['default_opts.tt_date'].checked     = (o.tt_date !== undefined ? o.tt_date !== false : o.show_date !== false);
    f.elements['default_opts.tt_age'].checked      = (o.tt_age  !== undefined ? o.tt_age  !== false : o.show_age  !== false);
    f.elements['default_opts.tt_note'].checked     = o.tt_note !== false;
    f.elements['default_opts.tt_iptc'].checked     = !!o.tt_iptc;
    if (f.elements['default_opts.tt_url']) f.elements['default_opts.tt_url'].checked = !!o.tt_url;
    // Birthdays retire de l'UI (champ remplace par la Genealogie). On
    // garde la valeur en config si presente mais on n'a plus a la peupler.
    buildSkinSwatches();
    document.querySelectorAll('select[name$=".skin"]').forEach(sel => sel.dispatchEvent(new Event('change')));
    setGlobalStatus('');
  } catch (e) { setGlobalStatus('Erreur: ' + e.message, 'err'); }
}

async function saveGlobal(ev) {
  ev.preventDefault();
  const f = $('#global-form');
  const data = {
    super_admin_pass: f.elements['super_admin_pass'].value,
    mail: f.elements['mail'].value,
    albums_dir: f.elements['albums_dir'] ? f.elements['albums_dir'].value : '',
    video_ext: f.elements['video_ext'].value.split(/[\s,]+/).filter(Boolean),
    upload_max_h: parseInt(f.elements['upload_max_h'].value, 10) || 1000,
    resize_mode: (f.elements['resize_mode'] && f.elements['resize_mode'].value === 'longest') ? 'longest' : 'height',
    default_opts: {
      sort: f.elements['default_opts.sort'].value,
      note_min: parseInt(f.elements['default_opts.note_min'].value, 10) || 0,
      thumb_max: parseInt(f.elements['default_opts.thumb_max'].value, 10) || 240,
      layout:    f.elements['default_opts.layout'].value || 'masonry',
      skin:      f.elements['default_opts.skin'].value || 'dark',
      gap_miniature:    parseInt(f.elements['default_opts.gap_miniature']?.value || '4', 10)    || 4,
      border_miniature: parseInt(f.elements['default_opts.border_miniature']?.value || '0', 10) || 0,
      border_view:      parseInt(f.elements['default_opts.border_view']?.value || '0', 10)     || 0,
      border_color:     f.elements['default_opts.border_color']?.value || '',
      border_radius:    parseInt(f.elements['default_opts.border_radius']?.value || '4', 10)   || 0,
      paNew: f.elements['default_opts.paNew'].checked ? 1 : 0,
      timeline: f.elements['default_opts.timeline'].checked,
      map: f.elements['default_opts.map'] ? f.elements['default_opts.map'].checked : false,
      filter: f.elements['default_opts.filter'].checked,
      exif:   f.elements['default_opts.exif'].checked,
      zip: f.elements['default_opts.zip'].checked,
      user_sort: f.elements['default_opts.user_sort']?.checked || false,
      filter_album_only: f.elements['default_opts.filter_album_only']?.checked || false,
      tt_filename: f.elements['default_opts.tt_filename'].checked,
      tt_date:     f.elements['default_opts.tt_date'].checked,
      tt_age:      f.elements['default_opts.tt_age'].checked,
      tt_note:     f.elements['default_opts.tt_note'].checked,
      tt_iptc:     f.elements['default_opts.tt_iptc'].checked,
      tt_url:      !!(f.elements['default_opts.tt_url'] && f.elements['default_opts.tt_url'].checked),
    },
    // birthdays retire : age calcule via Genealogie (champ born des personnes).
  };
  try {
    const r = await api('global_save', { body: { data } });
    setGlobalStatus(r && r.albums_msg ? 'Enregistr\u00e9. ' + r.albums_msg : 'Enregistr\u00e9.', 'ok');
  } catch (e) { setGlobalStatus('Erreur: ' + e.message, 'err'); }
}

function parseBirthdays(text) {
  const out = {};
  for (const line of text.split('\n')) {
    const m = line.match(/^\s*(.+?)\s*=\s*(\d{4}:\d{2}:\d{2})\s*$/);
    if (m) out[m[1]] = m[2];
  }
  return out;
}

function setGlobalStatus(msg, kind = '') {
  const el = $('#global-status');
  el.textContent = msg;
  el.className = kind;
  if (msg && kind === 'ok') {
    setTimeout(() => { if (el.textContent === msg) { el.textContent = ''; el.className = ''; } }, 2500);
  }
}

// ===========================================================================
// Index SQLite : stats + reindexation complete
// ===========================================================================

async function loadIndexStats() {
  const el = $('#reindex-stats');
  if (!el) return;
  el.textContent = 'Chargement des stats...';
  try {
    const r = await fetch('api.php?action=admin_index_stats', { credentials: 'same-origin' });
    const txt = await r.text();
    let j;
    try { j = JSON.parse(txt); }
    catch (_e) { throw new Error('Reponse non-JSON: ' + txt.slice(0, 200)); }
    if (j.error) throw new Error(j.error);
    if (!j.available) {
      const detail = j.reason ? ' (' + j.reason + ')' : '';
      const sapi   = j.sapi ? ' [SAPI=' + j.sapi + ']' : '';
      const drv    = j.drivers ? ' drivers=' + JSON.stringify(j.drivers) : '';
      el.textContent = 'Index inactif' + detail + sapi + drv;
      $('#btn-reindex').disabled = true;
      console.warn('admin_index_stats:', j);
      return;
    }
    const last = j.last_rebuild ? new Date(j.last_rebuild).toLocaleString('fr-FR') : 'jamais';
    el.innerHTML = '';
    const line1 = document.createElement('div');
    line1.textContent = 'Photos indexees : ' + j.photos.toLocaleString('fr-FR')
      + '  -  mots-cles IPTC uniques : ' + j.kw
      + '  -  derniere reconstruction : ' + last;
    el.appendChild(line1);
    if (Array.isArray(j.kw_list) && j.kw_list.length) {
      const line2 = document.createElement('div');
      line2.style.marginTop = '6px';
      line2.style.fontSize = '12px';
      line2.style.color = 'var(--fg2, #888)';
      line2.textContent = 'IPTC : ' + j.kw_list.map(k => k.kw + ' (' + k.c + ')').join(', ');
      el.appendChild(line2);
    }
    // Stats du cache transcoding (rendues dans son propre bloc)
    const tEl = $('#transcode-stats');
    if (tEl && j.transcode) {
      const t = j.transcode;
      if (t.count === 0) {
        tEl.textContent = 'Cache vide.';
      } else {
        tEl.textContent = t.count + ' vid\xE9o' + (t.count > 1 ? 's' : '')
          + ' transcod\xE9e' + (t.count > 1 ? 's' : '')
          + ' en cache, ' + formatBytes(t.size) + ' au total.';
      }
    }
  } catch (e) {
    el.textContent = 'Erreur stats : ' + e.message;
    console.error('loadIndexStats:', e);
  }
}

function formatBytes(b) {
  if (b < 1024) return b + ' o';
  if (b < 1024 * 1024) return (b / 1024).toFixed(1) + ' Ko';
  if (b < 1024 * 1024 * 1024) return (b / (1024 * 1024)).toFixed(1) + ' Mo';
  return (b / (1024 * 1024 * 1024)).toFixed(2) + ' Go';
}

async function runTranscodeClear() {
  const status = $('#transcode-status');
  const btn = $('#btn-transcode-clear');
  if (!status || !btn) return;
  if (!confirm('Vider le cache de transcoding vid\xE9o ? Les vid\xE9os seront retranscod\xE9es au prochain visionnage.')) return;
  btn.disabled = true;
  status.innerHTML = ' <i class="fa-solid fa-spinner fa-spin"></i> Suppression...';
  status.className = '';
  try {
    const r = await fetch('api.php?action=admin_transcode_clear', { credentials: 'same-origin' });
    const j = await r.json();
    if (j.error) throw new Error(j.error);
    status.textContent = ' ' + j.deleted + ' fichier(s) supprim\xE9(s), ' + formatBytes(j.bytes) + ' lib\xE9r\xE9s.';
    status.className = 'ok';
    loadIndexStats();
  } catch (e) {
    status.textContent = ' Erreur : ' + e.message;
    status.className = 'err';
  } finally {
    btn.disabled = false;
  }
}

async function runReindex() {
  const status = $('#reindex-status');
  const btn = $('#btn-reindex');
  if (!status || !btn) return;
  if (!confirm('Reconstruire l\'index complet ?\nParcourt toute l\'arborescence albums/.\nLa progression s\'affiche en direct (par lots de 300 photos).')) {
    return;
  }
  btn.disabled = true;
  status.className = '';
  const t0 = Date.now();

  let total = 0;
  let processed = 0;
  const render = () => {
    const elapsed = ((Date.now() - t0) / 1000).toFixed(1);
    let msg = ' <i class="fa-solid fa-spinner fa-spin"></i> ';
    if (total > 0) {
      const pct = Math.floor((processed / total) * 100);
      msg += 'Reindexation : ' + processed.toLocaleString('fr-FR')
           + ' / ' + total.toLocaleString('fr-FR')
           + ' (' + pct + '%) - ' + elapsed + 's';
    } else {
      msg += 'Initialisation... ' + elapsed + 's';
    }
    status.innerHTML = msg;
  };
  render();
  const tick = setInterval(render, 250);

  // Helper pour les fetchs JSON robustes
  const callApi = async (action, params = {}) => {
    const qs = new URLSearchParams(Object.assign({ action }, params)).toString();
    const r = await fetch('api.php?' + qs, { credentials: 'same-origin' });
    const txt = await r.text();
    let j;
    try { j = JSON.parse(txt); }
    catch (_e) { throw new Error('Reponse non-JSON (' + r.status + '): ' + txt.slice(0, 200)); }
    if (j.error) throw new Error(j.error);
    return j;
  };

  try {
    // 1. Init : walk FS, peuple la queue
    const start = await callApi('admin_reindex_start');
    total = start.total || 0;
    if (total === 0) {
      status.textContent = 'Aucun fichier a indexer dans albums/.';
      status.className = '';
      return;
    }

    // 2. Boucle des chunks. En cas d'erreur (chunk qui plante), on retente
    // une fois avec un batch divise par 2 pour isoler le fichier coupable.
    // Si ca replante, on abandonne ce batch et on continue au suivant : les
    // photos en queue seront retentees lors d'une prochaine reindexation.
    let consecutiveErrors = 0;
    let nextBatch = 300;
    while (true) {
      let c;
      try {
        c = await callApi('admin_reindex_chunk', { batch: nextBatch });
        nextBatch = 300;  // reset apres succes
        consecutiveErrors = 0;
      } catch (err) {
        consecutiveErrors++;
        console.warn('Chunk error', consecutiveErrors, ':', err.message);
        if (consecutiveErrors >= 3) {
          throw new Error('3 chunks consecutifs ont echoue, abandon : ' + err.message);
        }
        // Retente avec un batch plus petit pour isoler
        nextBatch = Math.max(50, Math.floor(nextBatch / 2));
        continue;
      }
      if (c.processed === 0 || c.done) {
        processed = total;
        break;
      }
      processed += c.processed;
      // Affiche les erreurs non-fatales (fichiers corrompus, etc.)
      if (Array.isArray(c.errors) && c.errors.length) {
        console.warn('Fichiers en erreur (sautes) :', c.errors);
      }
      render();
    }

    // 3. Finalize
    await callApi('admin_reindex_finalize');

    status.textContent = '';
    status.className = '';
    loadIndexStats();
  } catch (e) {
    status.textContent = ' Erreur : ' + e.message;
    status.className = 'err';
    console.error('runReindex:', e);
  } finally {
    clearInterval(tick);
    btn.disabled = false;
  }
}

// ===========================================================================
// Photos trop grandes : detection + reduction en lot
// ===========================================================================

async function loadResizeStats() {
  const el = $('#resize-stats');
  if (!el) return;
  el.textContent = 'Chargement...';
  try {
    const r = await fetch('api.php?action=admin_resize_scan', { credentials: 'same-origin' });
    const j = await r.json();
    if (j.error) throw new Error(j.error);
    renderResizeStats(j);
  } catch (e) {
    el.textContent = 'Erreur stats : ' + e.message;
  }
}

function renderResizeStats(j) {
  const el = $('#resize-stats');
  const runBtn = $('#btn-resize-run');
  if (!el || !runBtn) return;
  if (j.count === 0) {
    el.textContent = 'Aucune photo a corriger (toutes <= ' + j.max_h + ' px de haut et sans rotation EXIF).';
    runBtn.hidden = true;
  } else {
    const parts = [];
    if (j.too_big > 0) parts.push(j.too_big + ' trop hautes (> ' + j.max_h + ' px)');
    if (j.rotated > 0) parts.push(j.rotated + ' avec rotation EXIF a baker');
    let txt = j.count + ' photo' + (j.count > 1 ? 's' : '') + ' a corriger : ' + parts.join(' + ') + '.';
    if (j.sample) {
      const tag = (j.sample.orientation && j.sample.orientation > 1) ? ' [orient=' + j.sample.orientation + ']' : '';
      txt += ' Ex : ' + j.sample.path + ' (' + j.sample.width + 'x' + j.sample.height + tag + ').';
    }
    el.textContent = txt;
    runBtn.hidden = false;
    runBtn.textContent = 'Corriger ' + j.count + ' photo' + (j.count > 1 ? 's' : '');
  }
}

async function runResizeScan() {
  await loadResizeStats();
}

async function runResizeAll() {
  const status = $('#resize-status');
  const btn = $('#btn-resize-run');
  if (!status || !btn) return;
  if (!confirm('Reduire toutes les photos qui depassent la limite ?\nL\'operation est destructive (les originaux sont ecrases). Peut prendre plusieurs minutes.')) return;
  btn.disabled = true;
  const t0 = Date.now();

  // Recupere le total initial pour afficher la progression des le 1er tick,
  // au lieu de "0 faites 0 restantes" pendant le 1er chunk.
  let processed = 0;
  let remaining = 0;
  let initialTotal = 0;
  try {
    const s = await fetch('api.php?action=admin_resize_scan', { credentials: 'same-origin' });
    const sj = await s.json();
    initialTotal = sj.count || 0;
    remaining = initialTotal;
  } catch (_e) { /* on continue, le render initial sera 0 */ }

  const render = () => {
    const elapsed = ((Date.now() - t0) / 1000).toFixed(1);
    const denom = initialTotal || (processed + remaining) || 1;
    const pct = Math.min(100, Math.floor((processed / denom) * 100));
    status.innerHTML = ' <i class="fa-solid fa-spinner fa-spin"></i> '
      + processed + ' / ' + denom + ' faites (' + pct + '%) - ' + elapsed + 's';
  };
  render();
  const tick = setInterval(render, 250);

  try {
    while (true) {
      // Batch=5 : ~10s par requete max, bien sous les timeouts upstream.
      const r = await fetch('api.php?action=admin_resize_chunk&batch=5', { credentials: 'same-origin' });
      const txt = await r.text();
      let j;
      try { j = JSON.parse(txt); }
      catch (_e) { throw new Error('Reponse non-JSON (' + r.status + ') : ' + txt.slice(0, 200)); }
      if (j.error) throw new Error(j.error);
      processed += j.processed;
      remaining = j.remaining;
      render();
      if (Array.isArray(j.errors) && j.errors.length) {
        console.warn('Erreurs de redimensionnement :', j.errors);
      }
      if (j.done || j.processed === 0) break;
      await new Promise(res => setTimeout(res, 50));
    }
    status.textContent = ' ' + processed + ' photo(s) reduite(s).';
    status.className = 'ok';
    await loadResizeStats();
  } catch (e) {
    status.textContent = ' Erreur : ' + e.message;
    status.className = 'err';
    console.error('runResizeAll:', e);
  } finally {
    clearInterval(tick);
    btn.disabled = false;
  }
}

// ===========================================================================
// Miniatures manquantes : detection + generation en lot
// ===========================================================================

async function runThumbsScan() {
  const el = $('#thumbs-stats');
  const runBtn = $('#btn-thumbs-run');
  if (!el || !runBtn) return;
  el.textContent = 'Scan en cours (peut prendre 30s sur 30k photos)...';
  try {
    const r = await fetch('api.php?action=admin_thumbs_scan', { credentials: 'same-origin' });
    const j = await r.json();
    if (j.error) throw new Error(j.error);
    if (j.count === 0) {
      el.textContent = 'Toutes les miniatures sont presentes.';
      runBtn.hidden = true;
    } else {
      let txt = j.count + ' photo' + (j.count > 1 ? 's' : '') + ' avec au moins une miniature manquante.';
      if (j.sample) txt += ' Ex : ' + j.sample.path + '.';
      el.textContent = txt;
      runBtn.hidden = false;
      runBtn.textContent = 'Generer pour ' + j.count + ' photo' + (j.count > 1 ? 's' : '');
    }
  } catch (e) {
    el.textContent = 'Erreur : ' + e.message;
  }
}

async function runThumbsAll(skipConfirm = false) {
  const status = $('#thumbs-status');
  const btn = $('#btn-thumbs-run');
  if (!status || !btn) return;
  if (!skipConfirm && !confirm('Generer les miniatures manquantes ?\nPeut prendre plusieurs minutes selon le nombre de photos a traiter.')) return;
  btn.disabled = true;
  const t0 = Date.now();

  // Recupere le total initial pour la progression des le 1er tick.
  let processed = 0;
  let remaining = 0;
  let totalThumbs = 0;
  let initialTotal = 0;
  try {
    const s = await fetch('api.php?action=admin_thumbs_scan', { credentials: 'same-origin' });
    const sj = await s.json();
    initialTotal = sj.count || 0;
    remaining = initialTotal;
  } catch (_e) { /* fallback */ }

  const render = () => {
    const elapsed = ((Date.now() - t0) / 1000).toFixed(1);
    const denom = initialTotal || (processed + remaining) || 1;
    const pct = Math.min(100, Math.floor((processed / denom) * 100));
    status.innerHTML = ' <i class="fa-solid fa-spinner fa-spin"></i> '
      + processed + ' / ' + denom + ' photos (' + pct + '%), '
      + totalThumbs + ' miniatures - ' + elapsed + 's';
  };
  render();
  const tick = setInterval(render, 250);

  try {
    while (true) {
      // Batch=5 photos : ~5s par requete (4 tailles a GD-rendre), bien sous
      // les timeouts upstream typiques.
      const r = await fetch('api.php?action=admin_thumbs_chunk&batch=5', { credentials: 'same-origin' });
      const txt = await r.text();
      let j;
      try { j = JSON.parse(txt); }
      catch (_e) { throw new Error('Reponse non-JSON (' + r.status + ') : ' + txt.slice(0, 200)); }
      if (j.error) throw new Error(j.error);
      processed += j.processed;
      totalThumbs += j.thumbs;
      remaining = j.remaining;
      render();
      if (Array.isArray(j.errors) && j.errors.length) {
        console.warn('Erreurs de miniature :', j.errors);
      }
      if (j.done || j.processed === 0) break;
      await new Promise(res => setTimeout(res, 50));
    }
    status.textContent = ' ' + processed + ' photo(s), ' + totalThumbs + ' miniatures generees.';
    status.className = 'ok';
    await runThumbsScan();
  } catch (e) {
    status.textContent = ' Erreur : ' + e.message;
    status.className = 'err';
  } finally {
    clearInterval(tick);
    btn.disabled = false;
  }
}

// Vide cache/thumbs/ entierement puis chaine sur la generation complete.
// Utile apres un changement de strategie (orientation EXIF bakee, etc.)
// pour repartir sur des miniatures propres.
async function runThumbsRebuildAll() {
  const status = $('#thumbs-status');
  if (!status) return;
  if (!confirm('Vider TOUT le cache des miniatures puis tout regenerer ?\nLe cache sera reconstruit a partir de zero (peut prendre 30+ minutes pour un gros album).')) return;
  status.innerHTML = ' <i class="fa-solid fa-spinner fa-spin"></i> Suppression du cache...';
  try {
    const r = await fetch('api.php?action=admin_thumbs_clear', { credentials: 'same-origin' });
    const j = await r.json();
    if (j.error) throw new Error(j.error);
    const mb = (j.bytes / 1024 / 1024).toFixed(1);
    status.innerHTML = ' Cache vide (' + j.deleted + ' fichiers, ' + mb + ' Mo). Generation...';
    // Maintenant que le cache est vide, runThumbsAll re-detectera tout et
    // generera l'ensemble. skipConfirm=true : pas de seconde confirmation.
    await runThumbsAll(true);
  } catch (e) {
    status.textContent = ' Erreur : ' + e.message;
    status.className = 'err';
  }
}

// ===========================================================================
// Maintenance unifiee : 1 panneau, plusieurs actions cochables, lancement
// sequentiel avec log + barre de progression par etape.
// ===========================================================================

// Recupere les stats des differentes detections et les affiche en regard
// des cases a cocher.
async function refreshMaintStats() {
  const setInfo = (id, txt) => { const el = $(id); if (el) el.textContent = txt; };
  setInfo('#maint-reindex-info', '(L\'index sert pour tout le reste : couvertures, filtres, frise, carte GPS...)');
  setInfo('#maint-correct-info', 'Chargement...');
  setInfo('#maint-thumbs-missing-info', 'Chargement...');
  setInfo('#maint-transcode-info', '');

  // Stats reindex (juste le compte actuel)
  try {
    const r = await fetch('api.php?action=admin_index_stats', { credentials: 'same-origin' });
    const j = await r.json();
    if (j.available) {
      const last = j.last_rebuild ? new Date(j.last_rebuild).toLocaleString('fr-FR') : 'jamais';
      setInfo('#maint-reindex-info', `${j.photos.toLocaleString('fr-FR')} photos indexees, derniere reconstruction : ${last}.`);
    }
  } catch (_e) {}

  // Stats photos a corriger : desactive la case si rien a corriger.
  try {
    const r = await fetch('api.php?action=admin_resize_scan', { credentials: 'same-origin' });
    const j = await r.json();
    const cb = $('#maint-correct');
    if (j.count === 0) {
      setInfo('#maint-correct-info', `Aucune photo a corriger (toutes <= ${j.max_h} px de haut et sans rotation EXIF).`);
      if (cb) { cb.checked = false; cb.disabled = true; }
    } else {
      const parts = [];
      if (j.too_big > 0) parts.push(`${j.too_big} trop hautes`);
      if (j.rotated > 0) parts.push(`${j.rotated} avec rotation EXIF`);
      setInfo('#maint-correct-info', `${j.count} photo(s) a corriger : ${parts.join(' + ')}.`);
      if (cb) cb.disabled = false;
    }
  } catch (_e) { setInfo('#maint-correct-info', 'Stats non disponibles.'); }

  // Stats miniatures manquantes : desactive le radio "missing" si rien a faire,
  // et bascule sur "none" si "missing" etait coche. (peut prendre 5-30s)
  try {
    const r = await fetch('api.php?action=admin_thumbs_scan', { credentials: 'same-origin' });
    const j = await r.json();
    const rMissing = document.querySelector('input[name="maint-thumbs"][value="missing"]');
    const rNone    = document.querySelector('input[name="maint-thumbs"][value="none"]');
    if (j.count === 0) {
      setInfo('#maint-thumbs-missing-info', 'Aucune miniature manquante.');
      if (rMissing) {
        rMissing.disabled = true;
        if (rMissing.checked && rNone) { rMissing.checked = false; rNone.checked = true; }
      }
    } else {
      setInfo('#maint-thumbs-missing-info', `${j.count} photo(s) avec au moins une miniature manquante.`);
      if (rMissing) rMissing.disabled = false;
    }
  } catch (_e) { setInfo('#maint-thumbs-missing-info', 'Stats non disponibles.'); }

  // Stats cache transcoding : desactive la case si deja vide.
  try {
    const r = await fetch('api.php?action=admin_transcode_stats', { credentials: 'same-origin' });
    const j = await r.json();
    const cb = $('#maint-transcode');
    const mb = (j.bytes / 1024 / 1024).toFixed(1);
    if (j.count === 0) {
      setInfo('#maint-transcode-info', 'Cache deja vide.');
      if (cb) { cb.checked = false; cb.disabled = true; }
    } else {
      setInfo('#maint-transcode-info', `${j.count} fichier(s) transcode(s) en cache (${mb} Mo).`);
      if (cb) cb.disabled = false;
    }
  } catch (_e) {
    setInfo('#maint-transcode-info', 'Stats non disponibles.');
  }
}

function maintLog(line) {
  const pre = $('#maint-log');
  if (!pre) return;
  pre.style.display = 'block';
  const stamp = new Date().toLocaleTimeString('fr-FR');
  pre.textContent += `[${stamp}] ${line}\n`;
  pre.scrollTop = pre.scrollHeight;
}

async function runMaintenance() {
  const status = $('#maint-status');
  const btn = $('#btn-maint-run');
  if (!status || !btn) return;

  const doReindex   = $('#maint-reindex').checked;
  const doCorrect   = $('#maint-correct').checked;
  const thumbsMode  = (document.querySelector('input[name="maint-thumbs"]:checked') || {}).value || 'none';
  const doTranscode = $('#maint-transcode').checked;

  if (!doReindex && !doCorrect && thumbsMode === 'none' && !doTranscode) {
    status.textContent = ' Coche au moins une action.';
    status.className = 'err';
    return;
  }

  // Recap pour confirmation
  const steps = [];
  if (doReindex)   steps.push('Reconstruire l\'index SQLite');
  if (doCorrect)   steps.push('Corriger les photos detectees (resize + rotate)');
  if (thumbsMode === 'missing') steps.push('Refaire les miniatures manquantes');
  if (thumbsMode === 'all')     steps.push('Refaire TOUTES les miniatures (vide le cache d\'abord)');
  if (doTranscode) steps.push('Vider le cache de transcoding video');

  if (!confirm('Lancer la maintenance ?\n\nActions :\n  - ' + steps.join('\n  - ') + '\n\nPeut prendre plusieurs minutes selon le volume.')) return;

  // Bouton bascule en "Stopper" pendant l'execution.
  window._maintRunning = true;
  window._maintAborted = false;
  const originalLabel = btn.textContent;
  const originalClass = btn.className;
  btn.textContent = 'Stopper la maintenance';
  btn.className = 'btn-stop';
  btn.disabled = false;
  $('#maint-log').textContent = '';
  status.textContent = '';
  status.className = '';

  const t0 = Date.now();
  let stepNum = 0;
  const totalSteps = steps.length;

  // Empêche le navigateur de throttler ou suspendre l'onglet pendant la maintenance.
  let wakeLock = null;
  if ('wakeLock' in navigator) {
    try { wakeLock = await navigator.wakeLock.request('screen'); } catch (_) {}
  }

  try {
    // Etape 1 : Reconstruire l'index
    if (doReindex) {
      stepNum++;
      status.innerHTML = ` <i class="fa-solid fa-spinner fa-spin"></i> [${stepNum}/${totalSteps}] Reconstruction de l'index...`;
      maintLog(`Etape ${stepNum}/${totalSteps} : Reconstruction de l'index SQLite`);
      const start = await maintApi('admin_reindex_start');
      const total = start.total || 0;
      maintLog(`  Queue initialisee : ${total} fichiers a traiter.`);
      let processed = 0;
      let consecutiveErrors = 0;
      let nextBatch = 300;
      while (true) {
        if (window._maintAborted) { maintLog('  Interrompu par l\'utilisateur.'); throw new Error('Interrompu'); }
        let c;
        try {
          c = await maintApi('admin_reindex_chunk', { batch: nextBatch });
          nextBatch = 300;
          consecutiveErrors = 0;
        } catch (err) {
          consecutiveErrors++;
          if (consecutiveErrors >= 3) throw new Error('Reindex : 3 chunks consecutifs ont echoue.');
          nextBatch = Math.max(50, Math.floor(nextBatch / 2));
          continue;
        }
        if (c.processed === 0 || c.done) break;
        processed += c.processed;
        const pct = total > 0 ? Math.floor((processed / total) * 100) : 0;
        status.innerHTML = ` <i class="fa-solid fa-spinner fa-spin"></i> [${stepNum}/${totalSteps}] Reindex : ${processed.toLocaleString('fr-FR')} / ${total.toLocaleString('fr-FR')} (${pct}%)`;
      }
      await maintApi('admin_reindex_finalize');
      maintLog(`  Reindex termine : ${processed} fichiers traites.`);
    }

    // Etape 2 : Corriger les photos
    if (doCorrect) {
      stepNum++;
      status.innerHTML = ` <i class="fa-solid fa-spinner fa-spin"></i> [${stepNum}/${totalSteps}] Detection des photos a corriger...`;
      maintLog(`Etape ${stepNum}/${totalSteps} : Correction (resize + rotate)`);
      const scan = await maintApi('admin_resize_scan');
      const total = scan.count || 0;
      maintLog(`  ${total} photo(s) a corriger.`);
      let processed = 0;
      let remaining = total;
      let prevRemaining = total;
      let stuckCount = 0;
      let fetchErrors = 0;
      while (remaining > 0) {
        if (window._maintAborted) { maintLog('  Interrompu par l\'utilisateur.'); throw new Error('Interrompu'); }
        let c;
        try {
          c = await maintApi('admin_resize_chunk', { batch: 20 });
          fetchErrors = 0;
        } catch (err) {
          fetchErrors++;
          if (fetchErrors >= 20) { maintLog(`  ABANDON réseau : 20 erreurs consécutives (${err.message}).`); break; }
          maintLog(`  Erreur réseau (${fetchErrors}/20), nouvelle tentative dans 30s...`);
          await new Promise(r => setTimeout(r, 30000));
          continue;
        }
        processed += c.processed;
        remaining = c.remaining;
        if (c.processed === 0) break;
        // Safety net : si le compteur "restant" ne baisse pas malgre des chunks
        // qui declarent du processed (=la DB n'est pas mise a jour, fichiers
        // illisibles, exiftool absent, etc.), on stoppe pour ne pas boucler.
        if (c.remaining >= prevRemaining) {
          stuckCount++;
          if (stuckCount >= 2) {
            maintLog(`  ABANDON : ${c.remaining} photo(s) restent detectees mais ne se corrigent pas (fichiers illisibles ?).`);
            break;
          }
        } else {
          stuckCount = 0;
        }
        prevRemaining = c.remaining;
        const pct = total > 0 ? Math.min(100, Math.floor((processed / total) * 100)) : 0;
        status.innerHTML = ` <i class="fa-solid fa-spinner fa-spin"></i> [${stepNum}/${totalSteps}] Correction : ${processed} / ${total} (${pct}%)`;
        if (Array.isArray(c.errors) && c.errors.length) {
          console.warn('Erreurs correction :', c.errors);
          maintLog(`  Erreurs : ${c.errors.slice(0, 3).map(e => e.path + ' (' + (e.error || e.why) + ')').join(', ')}${c.errors.length > 3 ? ', +' + (c.errors.length - 3) + ' autres' : ''}`);
        }
      }
      maintLog(`  Correction terminee : ${processed} photo(s) traitee(s).`);
    }

    // Etape 3 : Miniatures
    if (thumbsMode === 'all' || thumbsMode === 'missing') {
      stepNum++;
      if (thumbsMode === 'all') {
        status.innerHTML = ` <i class="fa-solid fa-spinner fa-spin"></i> [${stepNum}/${totalSteps}] Suppression du cache miniatures...`;
        maintLog(`Etape ${stepNum}/${totalSteps} : Vider le cache miniatures + tout regenerer`);
        const clr = await maintApi('admin_thumbs_clear');
        maintLog(`  Cache vide : ${clr.deleted} fichiers (${(clr.bytes/1024/1024).toFixed(1)} Mo).`);
      } else {
        maintLog(`Etape ${stepNum}/${totalSteps} : Refaire les miniatures manquantes`);
      }
      const scan = await maintApi('admin_thumbs_scan');
      const total = scan.count || 0;
      maintLog(`  ${total} photo(s) avec miniature(s) a generer.`);
      let processed = 0;
      let totalThumbs = 0;
      let remaining = total;
      let fetchErrThumbs = 0;
      while (remaining > 0) {
        if (window._maintAborted) { maintLog('  Interrompu par l\'utilisateur.'); throw new Error('Interrompu'); }
        let c;
        try {
          c = await maintApi('admin_thumbs_chunk', { batch: 5 });
          fetchErrThumbs = 0;
        } catch (err) {
          fetchErrThumbs++;
          if (fetchErrThumbs >= 20) { maintLog(`  ABANDON réseau : 20 erreurs consécutives (${err.message}).`); break; }
          maintLog(`  Erreur réseau (${fetchErrThumbs}/20), nouvelle tentative dans 30s...`);
          await new Promise(r => setTimeout(r, 30000));
          continue;
        }
        processed += c.processed;
        totalThumbs += c.thumbs;
        remaining = c.remaining;
        if (c.processed === 0) break;
        const pct = total > 0 ? Math.floor((processed / total) * 100) : 0;
        status.innerHTML = ` <i class="fa-solid fa-spinner fa-spin"></i> [${stepNum}/${totalSteps}] Miniatures : ${processed} / ${total} (${pct}%), ${totalThumbs} faites`;
      }
      maintLog(`  Miniatures terminees : ${processed} photo(s), ${totalThumbs} miniatures generees.`);
    }

    // Etape 4 : Cache transcoding
    if (doTranscode) {
      stepNum++;
      status.innerHTML = ` <i class="fa-solid fa-spinner fa-spin"></i> [${stepNum}/${totalSteps}] Vidage du cache transcoding...`;
      maintLog(`Etape ${stepNum}/${totalSteps} : Vider le cache transcoding video`);
      try {
        const r = await fetch('api.php?action=admin_transcode_clear', { credentials: 'same-origin' });
        const j = await r.json();
        if (j.error) throw new Error(j.error);
        maintLog(`  Cache vide.`);
      } catch (e) {
        maintLog(`  Erreur : ${e.message}`);
      }
    }

    const elapsed = ((Date.now() - t0) / 1000).toFixed(1);
    status.innerHTML = ` <i class="fa-solid fa-check"></i> Maintenance terminee en ${elapsed}s.`;
    status.className = 'ok';
    maintLog(`Maintenance terminee en ${elapsed}s.`);
    // refreshMaintStats() et loadIndexStats() sont appeles dans le `finally`.
  } catch (e) {
    // "Interrompu" est traite comme un arret propre (pas une erreur rouge).
    if (e.message === 'Interrompu') {
      status.textContent = ' Maintenance interrompue.';
      status.className = '';
    } else {
      status.textContent = ' Erreur : ' + e.message;
      status.className = 'err';
      maintLog(`ERREUR : ${e.message}`);
    }
  } finally {
    if (wakeLock) try { wakeLock.release(); } catch (_) {}
    window._maintRunning = false;
    window._maintAborted = false;
    btn.disabled = false;
    btn.textContent = originalLabel;
    btn.className = originalClass;
    refreshMaintStats();
    loadIndexStats();
  }
}

// Helper : fetch JSON avec gestion d'erreur uniforme.
async function maintApi(action, params = {}) {
  const qs = new URLSearchParams(Object.assign({ action }, params)).toString();
  const r = await fetch('api.php?' + qs, { credentials: 'same-origin' });
  const txt = await r.text();
  let j;
  try { j = JSON.parse(txt); }
  catch (_e) { throw new Error(`Reponse non-JSON (${r.status}) : ${txt.slice(0, 200)}`); }
  if (j.error) throw new Error(j.error);
  return j;
}

async function uploadIcon() {
  const file = $('#icon-file').files[0];
  if (!file) { setGlobalStatus('Choisis une image', 'err'); return; }
  const fd = new FormData();
  fd.append('icon', file);
  try {
    const r = await fetch('admin_api.php?action=icon_upload', { method: 'POST', body: fd, credentials: 'same-origin' });
    const j = await r.json();
    if (!r.ok || j.error) throw new Error(j.error || 'failed');
    // Bust cache to show the new icon
    const img = $('#icon-preview');
    if (img) img.src = 'favicon.jpg?_=' + Date.now();
    $('#icon-file').value = '';
    setGlobalStatus('Ic\u00f4ne remplac\u00e9e.', 'ok');
  } catch (e) { setGlobalStatus('Erreur: ' + e.message, 'err'); }
}

function makeDraggable(dlg, handle) {
  if (!dlg || !handle) return;
  let dragging = false, dx = 0, dy = 0;
  handle.addEventListener('mousedown', (e) => {
    dragging = true;
    const r = dlg.getBoundingClientRect();
    dlg.style.transform = 'none';
    dlg.style.top  = r.top  + 'px';
    dlg.style.left = r.left + 'px';
    dx = e.clientX - r.left;
    dy = e.clientY - r.top;
    e.preventDefault();
  });
  document.addEventListener('mousemove', (e) => {
    if (!dragging) return;
    dlg.style.left = (e.clientX - dx) + 'px';
    dlg.style.top  = (e.clientY - dy) + 'px';
  });
  document.addEventListener('mouseup', () => { dragging = false; });
}

function scheduleSave() {
  clearTimeout(saveTimer);
  saveTimer = setTimeout(saveGroup, 800);
}

// Cancels any pending debounce and saves immediately. For explicit actions
// (delete a rep, apply picker) where 800ms feels broken.
function saveNow() {
  clearTimeout(saveTimer);
  saveGroup();
}

function filterGroups() {
  const q = $('#groups-search').value.trim().toLowerCase();
  $$('#groups-list li').forEach(li => {
    const txt = li.textContent.toLowerCase();
    li.classList.toggle('hide', q !== '' && !txt.includes(q));
  });
}

// ===========================================================================
// API helpers
// ===========================================================================

async function api(action, opts = {}) {
  const url = API + action + (opts.qs ? '&' + opts.qs : '');
  const init = { credentials: 'same-origin' };
  if (opts.body) {
    init.method = 'POST';
    init.headers = { 'Content-Type': 'application/json' };
    init.body = JSON.stringify(opts.body);
  }
  const r = await fetch(url, init);
  const j = await r.json();
  if (!r.ok || j.error) throw new Error(j.error || `HTTP ${r.status}`);
  return j;
}

function setStatus(msg, kind = '') {
  const el = $('#form-status');
  el.textContent = msg;
  el.className = kind;
  if (msg && kind === 'ok') {
    setTimeout(() => { if (el.textContent === msg) { el.textContent = ''; el.className = ''; } }, 2500);
  }
}

// =============================================================================
// Skin color swatches (clickable circles next to the Th\u00e8me <select>)
// =============================================================================

const SKIN_PALETTE = {
  dark:       { color: '#1a1a1d', label: 'Sombre' },
  gris:       { color: '#3a3d42', label: 'Gris' },
  light:      { color: '#f8f8fa', label: 'Clair' },
  beige:      { color: '#f1e7d5', label: 'Beige' },
  sepia:      { color: '#c8a878', label: 'S\u00e9pia' },
  sepia_dark: { color: '#4a3826', label: 'S\u00e9pia fonc\u00e9' },
  chocolat:   { color: '#1f1812', label: 'Chocolat' },
  bleu:       { color: '#1c2840', label: 'Bleu' },
};

function buildSkinSwatches() {
  document.querySelectorAll('select[name$=".skin"]').forEach(sel => {
    // Hide the underlying select; the swatches are the only UI now.
    sel.hidden = true;
    if (sel.dataset.swatchesBuilt) return;
    sel.dataset.swatchesBuilt = '1';
    const row = document.createElement('div');
    row.className = 'skin-swatches';
    for (const [key, info] of Object.entries(SKIN_PALETTE)) {
      const sw = document.createElement('span');
      sw.className = 'skin-swatch';
      sw.style.background = info.color;
      sw.title = info.label;
      sw.dataset.skin = key;
      sw.addEventListener('click', () => {
        sel.value = key;
        sel.dispatchEvent(new Event('change', { bubbles: true }));
        refresh();
      });
      row.appendChild(sw);
    }
    const refresh = () => {
      row.querySelectorAll('.skin-swatch').forEach(sw =>
        sw.classList.toggle('active', sw.dataset.skin === sel.value));
    };
    sel.addEventListener('change', refresh);
    refresh();
    sel.parentNode.insertBefore(row, sel.nextSibling);
  });
}

// ===========================================================================
// Groups list
// ===========================================================================

async function loadGroups() {
  try {
    const { groups } = await api('groups');
    renderGroups(groups);
  } catch (e) { setStatus('Erreur chargement: ' + e.message, 'err'); }
}

function renderGroups(groups) {
  const ul = $('#groups-list');
  ul.innerHTML = '';
  for (const g of groups) {
    const li = document.createElement('li');
    li.dataset.key = g.key;
    li.innerHTML = `<span>${escapeHtml(g.key)}<br><small>${escapeHtml(g.title || '')}</small></span><small>${g.reps_count} rep${g.reps_count > 1 ? 's' : ''}</small>`;
    li.addEventListener('click', () => selectGroup(g.key));
    if (g.key === currentKey) li.classList.add('active');
    ul.appendChild(li);
  }
}

async function selectGroup(key) {
  try {
    const { data } = await api('group&key=' + encodeURIComponent(key));
    currentKey = key;
    fillForm(key, data);
    highlightSidebar();
  } catch (e) { setStatus('Erreur: ' + e.message, 'err'); }
}

function highlightSidebar() {
  $$('#groups-list li').forEach(li => li.classList.toggle('active', li.dataset.key === currentKey));
}

function newGroup() {
  currentKey = null;
  fillForm('', {
    title: '', user_pass: '',
    reps: [], reps_interdits: [],
    opts: {
      sort: 'ASC', note_min: 0, paNew: 0,
      thumb_max: 240, marge_min: 4, marge_max: 12,
      timeline: false, filter: false, iptc: false, zip: false,
      tt_filename: true, tt_date: true, tt_age: true, tt_note: true, tt_iptc: false, tt_url: false,
    },
  });
  highlightSidebar();
  $('input[name="key"]').focus();
}

// ===========================================================================
// Form: serialize/deserialize
// ===========================================================================

function fillForm(key, data) {
  const f = $('#group-form');
  $('#empty-state').hidden = true;
  f.hidden = false;
  // Helpers tolerate missing fields (e.g. partial HTML upload)
  const setV = (n, v) => { const el = f.elements[n]; if (el) el.value = v; };
  const setC = (n, v) => { const el = f.elements[n]; if (el) el.checked = !!v; };
  setV('key', key);
  setV('title', data.title || '');
  setV('user_pass', data.user_pass || '');
  renderRepsList(data.reps || [], data.reps_interdits || []);
  const o = data.opts || {};
  setV('opts.sort',      o.sort || 'ASC');
  setV('opts.note_min',  String(o.note_min ?? 0));
  setV('opts.thumb_max', String(o.thumb_max ?? 240));
  setV('opts.layout',    o.layout || 'masonry');
  setV('opts.skin',      o.skin || 'dark');
  setV('opts.gap_miniature',    String(o.gap_miniature    ?? o.marge_min ?? 4));
  setV('opts.border_miniature', String(o.border_miniature ?? 0));
  setV('opts.border_view',      String(o.border_view      ?? o.marge_max ?? 0));
  setV('opts.border_color',     o.border_color || '#FFFFFF');
  setV('opts.border_radius',    String(o.border_radius ?? 4));
  setC('opts.paNew',       !!o.paNew);
  setC('opts.timeline',    !!o.timeline);
  setC('opts.map',         !!o.map);
  setC('opts.filter',      !!o.filter);
  setC('opts.exif',        o.exif !== false);
  setC('opts.zip',         !!o.zip);
  setC('opts.user_sort',   !!o.user_sort);
  setC('opts.filter_album_only', !!o.filter_album_only);
  // Mots-cles obligatoires : array -> chaine separee par ", "
  const mkInp = $('input[name="opts.mandatory_kw"]');
  if (mkInp) {
    const arr = Array.isArray(o.mandatory_kw) ? o.mandatory_kw
              : (typeof o.mandatory_kw === 'string' && o.mandatory_kw
                  ? o.mandatory_kw.split(',').map(s => s.trim()).filter(Boolean)
                  : []);
    mkInp.value = arr.join(', ');
    // Charge les suggestions IPTC du 1er rep de l'album dans le datalist.
    populateMandatoryKwSuggest();
  }
  setC('opts.tt_filename', o.tt_filename !== false);
  setC('opts.tt_date',     (o.tt_date !== undefined ? o.tt_date !== false : o.show_date !== false));
  setC('opts.tt_age',      (o.tt_age  !== undefined ? o.tt_age  !== false : o.show_age  !== false));
  setC('opts.tt_note',     o.tt_note     !== false);
  setC('opts.tt_iptc',     !!o.tt_iptc);
  setC('opts.tt_url',      !!o.tt_url);
  // Genealogie : checkbox + liste de chips personnes (3 etats cyclables)
  setC('opts.geneal_tree', !!o.geneal_tree);
  populateGenealRootsChips(
    Array.isArray(o.geneal_roots) ? o.geneal_roots
      : (o.geneal_root ? [o.geneal_root] : []),
    Array.isArray(o.geneal_forbidden) ? o.geneal_forbidden : []
  );
  applyGenealModeUI();
  // Reactive a chaque toggle (listener pose une seule fois, idempotent).
  const gt = document.querySelector('input[name="opts.geneal_tree"]');
  if (gt && !gt._wiredGeneal) {
    gt.addEventListener('change', applyGenealModeUI);
    gt._wiredGeneal = true;
  }
  buildSkinSwatches();
  // Refresh active state after the form has been filled
  document.querySelectorAll('select[name$=".skin"]').forEach(sel => sel.dispatchEvent(new Event('change')));
  setStatus('');
}

// Charge dans le datalist les IPTC presents dans le 1er rep de l'album courant
// (suggestions pour le champ "Mots clefs obligatoires"). Utilise l'API publique
// iptc_kw avec un parametre `d` qui pointe sur la 1re rep accessible.
async function populateMandatoryKwSuggest() {
  const dl = $('#opts-mandatory-kw-suggest');
  if (!dl) return;
  dl.innerHTML = '';
  // Lit le 1er rep de la liste (sinon pas de scope precis)
  const repsList = $('#reps-list');
  if (!repsList) return;
  const firstLi = repsList.querySelector('li');
  if (!firstLi) return;
  const rep = (firstLi.dataset.path || firstLi.textContent || '').trim();
  if (!rep) return;
  const dir = 'albums/' + rep.replace(/^albums\/?/, '');
  try {
    // L'admin est super-admin, utilise l'API api.php (pas admin_api.php)
    const r = await fetch('api.php?action=iptc_kw&d=' + encodeURIComponent(dir),
      { credentials: 'same-origin' });
    const j = await r.json();
    if (Array.isArray(j.kw)) {
      for (const kw of j.kw) {
        const o = document.createElement('option');
        o.value = kw;
        dl.appendChild(o);
      }
    }
  } catch (_e) { /* silencieux */ }
}

async function propagateDefaultsToAll() {
  if (!confirm('Recopier les options par d\u00e9faut vers TOUS les groupes ?\n(Les options actuelles de chaque groupe seront \u00e9cras\u00e9es.)')) return;
  try {
    // Pull values straight from the General form rather than re-fetching, so
    // any unsaved tweaks made just before clicking are honored.
    const f = $('#global-form');
    const ge = (n, d) => (f.elements[n] ? f.elements[n].value : d);
    const ce = (n)    => (f.elements[n] ? f.elements[n].checked : false);
    const opts = {
      sort: ge('default_opts.sort', 'ASC'),
      note_min: parseInt(ge('default_opts.note_min', '0'), 10) || 0,
      thumb_max: parseInt(ge('default_opts.thumb_max', '240'), 10) || 240,
      layout: ge('default_opts.layout', 'masonry') || 'masonry',
      skin:   ge('default_opts.skin',   'dark')    || 'dark',
      gap_miniature:    parseInt(ge('default_opts.gap_miniature', '4'), 10)    || 4,
      border_miniature: parseInt(ge('default_opts.border_miniature', '0'), 10) || 0,
      border_view:      parseInt(ge('default_opts.border_view', '0'), 10)     || 0,
      border_color:     ge('default_opts.border_color', ''),
      border_radius:    parseInt(ge('default_opts.border_radius', '4'), 10)   || 0,
      paNew:     ce('default_opts.paNew') ? 1 : 0,
      timeline: ce('default_opts.timeline'),
      map: ce('default_opts.map'),
      filter: ce('default_opts.filter'),
      exif:   ce('default_opts.exif'),
      zip:   ce('default_opts.zip'),
      user_sort: ce('default_opts.user_sort'),
      filter_album_only: ce('default_opts.filter_album_only'),
      tt_filename: ce('default_opts.tt_filename'),
      tt_date:     ce('default_opts.tt_date'),
      tt_age:      ce('default_opts.tt_age'),
      tt_note:     ce('default_opts.tt_note'),
      tt_iptc:     ce('default_opts.tt_iptc'),
      tt_url:      ce('default_opts.tt_url'),
    };
    const r = await api('propagate_opts', { body: { opts } });
    setGlobalStatus((r.count || 0) + ' groupe(s) mis \u00e0 jour.', 'ok');
  } catch (e) { setGlobalStatus('Erreur: ' + e.message, 'err'); }
}

async function makeOptsDefaults() {
  if (!confirm('Recopier les options de ce groupe vers les options par d\u00e9faut globales ?')) return;
  try {
    const g = await api('global');
    const { data } = readForm();
    const newGlobal = {
      ...g,
      default_opts: data.opts,
    };
    await api('global_save', { body: { data: newGlobal } });
    setStatus('Options par d\u00e9faut globales mises \u00e0 jour', 'ok');
  } catch (e) { setStatus('Erreur: ' + e.message, 'err'); }
}

async function resetOptsToDefaults() {
  if (!confirm('Recopier les options par d\u00e9faut globales dans ce groupe ?')) return;
  try {
    const g = await api('global');
    const o = g.default_opts || {};
    const f = $('#group-form');
    const setV = (n, v) => { const el = f.elements[n]; if (el) el.value = v; };
    const setC = (n, v) => { const el = f.elements[n]; if (el) el.checked = !!v; };
    setV('opts.sort',             o.sort || 'ASC');
    setV('opts.note_min',          String(o.note_min ?? 0));
    setV('opts.thumb_max',         String(o.thumb_max ?? 240));
    setV('opts.layout',            o.layout || 'masonry');
    setV('opts.skin',              o.skin || 'dark');
    setV('opts.gap_miniature',     String(o.gap_miniature    ?? o.marge_min ?? 4));
    setV('opts.border_miniature',  String(o.border_miniature ?? 0));
    setV('opts.border_view',       String(o.border_view      ?? o.marge_max ?? 0));
    setV('opts.border_color',      o.border_color || '#FFFFFF');
    setV('opts.border_radius',     String(o.border_radius ?? 4));
    setC('opts.paNew',             !!o.paNew);
    setC('opts.timeline',          !!o.timeline);
    setC('opts.map',               !!o.map);
    setC('opts.filter',            !!o.filter);
    setC('opts.exif',              o.exif !== false);
    setC('opts.zip',               !!o.zip);
    setC('opts.user_sort',         !!o.user_sort);
    setC('opts.filter_album_only', !!o.filter_album_only);
    setC('opts.tt_filename',       o.tt_filename !== false);
    setC('opts.tt_date',           (o.tt_date !== undefined ? o.tt_date !== false : o.show_date !== false));
    setC('opts.tt_age',            (o.tt_age  !== undefined ? o.tt_age  !== false : o.show_age  !== false));
    setC('opts.tt_note',           o.tt_note     !== false);
    setC('opts.tt_iptc',           !!o.tt_iptc);
    setC('opts.tt_url',            !!o.tt_url);
    document.querySelectorAll('#group-form select[name$=".skin"]').forEach(sel => sel.dispatchEvent(new Event('change')));
    saveNow();
    setStatus('Options par d\u00e9faut recopi\u00e9es', 'ok');
  } catch (e) { setStatus('Erreur: ' + e.message, 'err'); }
}

function readForm() {
  const f = $('#group-form');
  const v = (n, d = '') => { const e = f.elements[n]; return e ? e.value : d; };
  const c = (n)        => { const e = f.elements[n]; return e ? e.checked : false; };
  return {
    key: v('key').trim(),
    data: {
      title: v('title'),
      user_pass: v('user_pass'),
      ...readRepsList(),
      opts: {
        sort: v('opts.sort', 'ASC'),
        note_min: parseInt(v('opts.note_min', '0'), 10) || 0,
        thumb_max: parseInt(v('opts.thumb_max', '240'), 10) || 240,
        layout:    v('opts.layout', 'masonry') || 'masonry',
        skin:      v('opts.skin', 'dark')      || 'dark',
        gap_miniature:    parseInt(v('opts.gap_miniature', '4'), 10)    || 4,
        border_miniature: parseInt(v('opts.border_miniature', '0'), 10) || 0,
        border_view:      parseInt(v('opts.border_view', '0'), 10)      || 0,
        border_color:     v('opts.border_color', ''),
        border_radius:    parseInt(v('opts.border_radius', '4'), 10)    || 0,
        paNew: c('opts.paNew') ? 1 : 0,
        timeline: c('opts.timeline'),
        map: c('opts.map'),
        filter: c('opts.filter'),
        exif: c('opts.exif'),
        zip: c('opts.zip'),
        sans_min: c('opts.sans_min'),
        user_sort: c('opts.user_sort'),
        filter_album_only: c('opts.filter_album_only'),
        mandatory_kw: v('opts.mandatory_kw', '').split(',').map(s => s.trim()).filter(Boolean),
        tt_filename: c('opts.tt_filename'),
        tt_date:     c('opts.tt_date'),
        tt_age:      c('opts.tt_age'),
        tt_note:     c('opts.tt_note'),
        tt_iptc:     c('opts.tt_iptc'),
        tt_url:      c('opts.tt_url'),
        geneal_tree:      c('opts.geneal_tree'),
        geneal_roots:     collectGenealChips('selected'),
        geneal_forbidden: collectGenealChips('forbidden'),
      },
    },
  };
}

// Recupere les dirs des chips dans l'etat demande ('selected' ou 'forbidden').
function collectGenealChips(state) {
  return Array.from(document.querySelectorAll('#geneal-roots-list .gn-chip.' + state))
              .map(el => el.dataset.dir);
}

// Cycle d'etat sur un chip personne : neutre -> selected -> forbidden -> neutre.
function cycleGenealChip(chip) {
  const order = ['', 'selected', 'forbidden'];
  const current = chip.classList.contains('selected') ? 'selected'
                : chip.classList.contains('forbidden') ? 'forbidden' : '';
  const next = order[(order.indexOf(current) + 1) % order.length];
  chip.classList.remove('selected', 'forbidden');
  if (next) chip.classList.add(next);
  // Re-declenche l'auto-save (debounced).
  if (typeof scheduleSave === 'function') scheduleSave();
}

// Rend la liste des personnes comme chips cliquables.
async function populateGenealRootsChips(currentRoots, currentForbidden) {
  const root = document.getElementById('geneal-roots-list');
  if (!root) return;
  root.innerHTML = '<p class="hint" style="font-size:11px">Chargement...</p>';
  const rootSet = new Set(currentRoots || []);
  const forbSet = new Set(currentForbidden || []);
  try {
    const j = await genealApiGet('geneal_list');
    const persons = j.persons || [];
    root.innerHTML = '';
    if (!persons.length) {
      root.innerHTML = '<p class="hint" style="font-size:12px">Aucune personne d&eacute;clar&eacute;e. Cr&eacute;ez-les d\'abord dans l\'onglet <b>G&eacute;n&eacute;alogie</b>.</p>';
      return;
    }
    const mkChip = (dir, label, orphan) => {
      const c = document.createElement('span');
      c.className = 'gn-chip';
      if (rootSet.has(dir)) c.classList.add('selected');
      else if (forbSet.has(dir)) c.classList.add('forbidden');
      if (orphan) c.classList.add('orphan');
      c.dataset.dir = dir;
      c.textContent = label;
      c.title = dir;
      c.addEventListener('click', () => cycleGenealChip(c));
      root.appendChild(c);
    };
    persons.forEach(p => mkChip(p.dir, p.name, false));
    // Etats sur des dirs qui ne sont plus dans la liste des personnes (orphelins).
    [...rootSet, ...forbSet].forEach(d => {
      if (persons.some(p => p.dir === d)) return;
      const short = d.split('/').filter(Boolean).pop() || d;
      mkChip(d, short + ' (?)', true);
    });
  } catch (e) {
    root.innerHTML = '<p class="warn">Erreur : ' + e.message + '</p>';
  }
}

// Affiche/cache la liste des reps et la liste des personnes selon que
// geneal_tree est coche ou non. Appele a chaque toggle.
function applyGenealModeUI() {
  const on  = document.querySelector('input[name="opts.geneal_tree"]')?.checked;
  const repsList = document.getElementById('reps-list');
  const repsNote = document.getElementById('reps-geneal-note');
  const pickerBtn = document.getElementById('picker-open');
  const genealBox = document.getElementById('geneal-roots-box');
  if (repsList)  repsList.style.display  = on ? 'none' : '';
  if (repsNote)  repsNote.hidden         = !on;
  if (pickerBtn) pickerBtn.style.display = on ? 'none' : '';
  if (genealBox) genealBox.hidden        = !on;
}

// Remplit le <select name="opts.geneal_root"> avec la liste des personnes
// definies dans config/genealogy.php. Selectionne `current` si fourni.
async function populateGenealRootSelect(current) {
  const sel = document.querySelector('select[name="opts.geneal_root"]');
  if (!sel) return;
  sel.innerHTML = '<option value="">(choisir une personne)</option>';
  try {
    const j = await genealApiGet('geneal_list');
    const persons = j.persons || [];
    persons.forEach(p => {
      const opt = document.createElement('option');
      opt.value = p.dir;
      opt.textContent = p.name + ' (' + p.dir.split('/').filter(Boolean).pop() + ')';
      if (p.dir === current) opt.selected = true;
      sel.appendChild(opt);
    });
    if (current && !persons.some(p => p.dir === current)) {
      // Personne supprimee mais option restee : on l'ajoute pour ne pas perdre l'info
      const opt = document.createElement('option');
      opt.value = current;
      opt.textContent = current + ' (manquant)';
      opt.selected = true;
      sel.appendChild(opt);
    }
  } catch (_e) {}
}

// ===========================================================================
// Reps list (merged: allowed + forbidden paths in one UI list)
// ===========================================================================

function renderRepsList(reps, repsInterdits) {
  const ul = $('#reps-list');
  ul.innerHTML = '';
  const items = [
    ...reps.map(p => ({ path: p, forbidden: false })),
    ...repsInterdits.map(p => ({ path: p, forbidden: true })),
  ];
  items.sort((a, b) => a.path.localeCompare(b.path));
  if (!items.length) {
    const li = document.createElement('li');
    li.className = 'empty';
    li.textContent = '(aucun)';
    ul.appendChild(li);
    return;
  }
  for (const it of items) ul.appendChild(makeRepLi(it.path, it.forbidden));
}

function makeRepLi(path, forbidden) {
  const li = document.createElement('li');
  li.dataset.path = path;
  if (forbidden) li.classList.add('deny');
  const status = document.createElement('span');
  status.className = 'status';
  status.innerHTML = forbidden
    ? '<i class="fa-solid fa-ban"></i>'
    : '<i class="fa-solid fa-check"></i>';
  status.title = forbidden ? 'Interdit' : 'Autoris?';
  const span = document.createElement('span');
  span.className = 'path';
  span.textContent = path;
  const del = document.createElement('button');
  del.type = 'button';
  del.className = 'del';
  del.innerHTML = '<i class="fa-solid fa-xmark"></i>';
  del.title = 'Supprimer';
  del.addEventListener('click', () => {
    const ul = li.parentElement;
    li.remove();
    if (!ul.querySelector('li:not(.empty)')) {
      const empty = document.createElement('li');
      empty.className = 'empty';
      empty.textContent = '(aucun)';
      ul.appendChild(empty);
    }
    saveNow();
  });
  li.append(status, span, del);
  return li;
}

function readRepsList() {
  const ul = $('#reps-list');
  const reps = [];
  const interdits = [];
  ul.querySelectorAll('li:not(.empty)').forEach(li => {
    const path = li.dataset.path;
    if (!path) return;
    if (li.classList.contains('deny')) interdits.push(path);
    else reps.push(path);
  });
  return { reps, reps_interdits: interdits };
}

// ===========================================================================
// Save / Delete / Test
// ===========================================================================

async function saveGroup(ev) {
  if (ev && ev.preventDefault) ev.preventDefault();
  if ($('#group-form').hidden) return;
  const { key, data } = readForm();
  if (!/^[A-Za-z0-9_\-]+$/.test(key)) {
    setStatus('Cl? invalide (lettres, chiffres, _ et - uniquement)', 'err');
    return;
  }
  try {
    setStatus('Enregistrement...');
    const r = await api('group_save', { body: { old_key: currentKey || '', new_key: key, data } });
    currentKey = r.key;
    setStatus('Enregistr\u00e9.', 'ok');
    await loadGroups();
    highlightSidebar();
  } catch (e) { setStatus('Erreur: ' + e.message, 'err'); }
}

async function deleteGroup() {
  if (!currentKey) { setStatus('Rien ? supprimer (groupe non encore cr??).', 'err'); return; }
  if (!confirm(`Supprimer le groupe "${currentKey}" ? (les photos restent intactes)`)) return;
  // Cancel any pending auto-save so it doesn't resurrect the group right after.
  clearTimeout(saveTimer);
  const keyToDelete = currentKey;
  try {
    await api('group_delete', { body: { key: keyToDelete } });
    currentKey = null;
    $('#group-form').hidden = true;
    $('#empty-state').hidden = false;
    await loadGroups();
    setStatus(`Groupe "${keyToDelete}" supprim?.`, 'ok');
  } catch (e) { setStatus('Erreur: ' + e.message, 'err'); }
}

async function testGroup() {
  const { key, data } = readForm();
  const pass = data.user_pass;
  if (!pass) { setStatus('Pas de mot de passe utilisateur d\u00e9fini pour tester.', 'err'); return; }
  // 1) Active le mode "test viewer" cote session : ever_super est ignore
  //    -> le viewer affiche le contenu comme un utilisateur du groupe.
  //    Le flag s'efface des que l'admin se reconnecte avec le pass super.
  // 2) Pre-eleve admin pour ce groupe (mode edition disponible meme en test).
  try {
    await api('enter_test_mode');
    await api('unlock&key=' + encodeURIComponent(key));
  } catch (_) { /* non-fatal */ }
  location.href = './?p=' + encodeURIComponent(pass);
}

// ===========================================================================
// Directory picker (checkbox tree + per-node deny toggle)
// ===========================================================================

async function openPicker() {
  if (!dirTreeCache) {
    setStatus('Chargement de l\'arbre...');
    try {
      const { tree } = await api('dir_tree');
      dirTreeCache = tree;
    } catch (e) { setStatus('Erreur: ' + e.message, 'err'); return; }
    setStatus('');
  }

  const { reps, reps_interdits } = readRepsList();
  const allowedSet = new Set(reps);
  const denySet    = new Set(reps_interdits);

  const container = $('#picker-tree');
  container.innerHTML = '';
  container.appendChild(buildPickerTree(dirTreeCache, allowedSet, denySet));
  expandCheckedAncestors(container);

  $('#picker').showModal();
}

function buildPickerTree(nodes, allowedSet, denySet, ancestorChecked = false) {
  const ul = document.createElement('ul');
  for (const n of nodes) ul.appendChild(buildPickerNode(n, allowedSet, denySet, ancestorChecked));
  return ul;
}

function buildPickerNode(n, allowedSet, denySet, ancestorChecked) {
  const li = document.createElement('li');
  li.dataset.rel = n.rel;
  const hasKids = n.kids && n.kids.length > 0;

  const checked = allowedSet.has(n.rel) || denySet.has(n.rel);
  const denied  = denySet.has(n.rel);

  if (checked) li.classList.add('has-checked');
  if (denied) li.classList.add('is-deny');
  if (ancestorChecked) li.classList.add('under-checked');

  const row = document.createElement('div');
  row.className = 'row';

  // Expand toggle (chevron)
  const toggle = document.createElement('span');
  toggle.className = 'toggle';
  toggle.innerHTML = hasKids ? '<i class="fa-solid fa-chevron-right"></i>' : '';
  row.appendChild(toggle);

  // Checkbox: include this folder
  const cb = document.createElement('input');
  cb.type = 'checkbox';
  cb.checked = checked;
  cb.title = 'Inclure ce dossier et sa descendance';
  cb.addEventListener('change', () => updateLiState(li));
  row.appendChild(cb);

  // Deny toggle
  const deny = document.createElement('span');
  deny.className = 'deny' + (denied ? ' on' : '');
  deny.dataset.on = denied ? '1' : '0';
  deny.innerHTML = '<i class="fa-solid fa-ban"></i>';
  deny.title = 'Interdire un sous-r?pertoire';
  deny.addEventListener('click', () => {
    const on = deny.dataset.on === '1';
    deny.dataset.on = on ? '0' : '1';
    deny.classList.toggle('on', !on);
    li.classList.toggle('is-deny', !on);
    updateLiState(li);
  });
  row.appendChild(deny);

  // Name (clicking expands/collapses)
  const name = document.createElement('span');
  name.className = 'name';
  name.textContent = n.name;
  row.appendChild(name);

  li.appendChild(row);

  if (hasKids) {
    const sub = buildPickerTree(n.kids, allowedSet, denySet, ancestorChecked || checked);
    sub.style.display = 'none';
    li.appendChild(sub);
    const toggleFn = () => {
      const open = sub.style.display !== 'none';
      sub.style.display = open ? 'none' : '';
      toggle.innerHTML = open
        ? '<i class="fa-solid fa-chevron-right"></i>'
        : '<i class="fa-solid fa-chevron-down"></i>';
    };
    toggle.addEventListener('click', toggleFn);
    name.addEventListener('click', toggleFn);
  }

  return li;
}

function updateLiState(li) {
  const cb = li.querySelector(':scope > .row input[type="checkbox"]');
  li.classList.toggle('has-checked', cb.checked);
  // Re-evaluate under-checked on every descendant
  li.querySelectorAll('li').forEach(d => {
    d.classList.toggle('under-checked', hasCheckedAncestor(d));
  });
}

function hasCheckedAncestor(li) {
  let p = li.parentElement;
  while (p && p.id !== 'picker-tree') {
    if (p.tagName === 'LI' && p.classList.contains('has-checked')) return true;
    p = p.parentElement;
  }
  return false;
}

function expandCheckedAncestors(container) {
  container.querySelectorAll('li.has-checked').forEach(li => {
    // Also open the checked node's own children (so user can deny subdirs)
    const ownSub = li.querySelector(':scope > ul');
    if (ownSub && ownSub.style.display === 'none') {
      ownSub.style.display = '';
      const t = li.querySelector(':scope > .row .toggle');
      if (t) t.innerHTML = '<i class="fa-solid fa-chevron-down"></i>';
    }
    // Walk up: open every parent <ul> on the path
    let p = li.parentElement;
    while (p && p.id !== 'picker-tree') {
      if (p.tagName === 'UL' && p.style.display === 'none') {
        p.style.display = '';
        const parentLi = p.parentElement;
        if (parentLi && parentLi.tagName === 'LI') {
          const t = parentLi.querySelector(':scope > .row .toggle');
          if (t) t.innerHTML = '<i class="fa-solid fa-chevron-down"></i>';
        }
      }
      p = p.parentElement;
    }
  });
}

function applyPicker() {
  const treePaths = new Set();
  collectTreePaths(dirTreeCache, treePaths);

  const chosenA = new Set();
  const chosenD = new Set();
  $$('#picker-tree li[data-rel]').forEach(li => {
    // Skip nodes covered by an already-checked ancestor
    if (li.classList.contains('under-checked')) {
      // ...unless the user marked it as DENY (subdirectory exception)
      const deny = li.querySelector(':scope > .row .deny');
      if (deny && deny.dataset.on === '1') chosenD.add(li.dataset.rel);
      return;
    }
    const cb = li.querySelector(':scope > .row input[type="checkbox"]');
    if (!cb || !cb.checked) return;
    chosenA.add(li.dataset.rel);
  });

  // Preserve any current entry not exactly an existing tree dir
  // (this includes wildcard patterns like "Crea*" - user manages those manually).
  const { reps, reps_interdits } = readRepsList();
  const preservedA = reps.filter(p => !treePaths.has(p));
  const preservedD = reps_interdits.filter(p => !treePaths.has(p));

  renderRepsList(
    [...preservedA, ...chosenA].sort(),
    [...preservedD, ...chosenD].sort()
  );
  $('#picker').close();
  saveNow();
}

function collectTreePaths(nodes, out) {
  for (const n of nodes) {
    out.add(n.rel);
    if (n.kids) collectTreePaths(n.kids, out);
  }
}

// ===========================================================================
// Logout (best-effort: kill session by visiting with fake pass)
// ===========================================================================

function logout(ev) {
  ev.preventDefault();
  document.cookie = 'PHPSESSID=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/';
  location.href = 'admin.php';
  return false;
}

// ===========================================================================
// Utils
// ===========================================================================

function escapeHtml(s) {
  return String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

// ===========================================================================
// Collections (onglet admin)
// ===========================================================================

let currentCollKey = null;       // cle de la collection editee, null = aucune
let _collGroupsCache = null;     // cache de la liste des groupes existants

async function loadCollections() {
  // Charge en parallele : la liste des collections et celle des groupes
  // (pour la liste a cocher). admin_groups() renvoie {groups: [...]},
  // admin_collections() renvoie directement un array.
  try {
    const [colls, groupsResp] = await Promise.all([
      api('collections'),
      api('groups'),
    ]);
    _collGroupsCache = Array.isArray(groupsResp) ? groupsResp
                     : (groupsResp.groups || []);
    const collsArr = Array.isArray(colls) ? colls : [];
    renderCollList(collsArr);
  } catch (e) {
    setCollStatus('Erreur : ' + e.message, 'err');
  }
}

function renderCollList(colls) {
  const ul = $('#colls-list');
  ul.innerHTML = '';
  if (!colls.length) {
    const li = document.createElement('li');
    li.className = 'empty-li';
    li.textContent = 'Aucune collection.';
    li.style.padding = '8px';
    li.style.color = 'var(--fg2)';
    li.style.fontSize = '12px';
    ul.appendChild(li);
    return;
  }
  for (const C of colls) {
    const li = document.createElement('li');
    li.dataset.key = C.key;
    li.classList.toggle('active', C.key === currentCollKey);
    const t = document.createElement('span');
    t.className = 'gname';
    t.textContent = C.title || C.key;
    const k = document.createElement('span');
    k.className = 'gkey';
    k.textContent = C.key;
    li.appendChild(t);
    li.appendChild(k);
    li.addEventListener('click', () => selectColl(C.key));
    ul.appendChild(li);
  }
}

async function selectColl(key) {
  currentCollKey = key;
  document.querySelectorAll('#colls-list li').forEach(li =>
    li.classList.toggle('active', li.dataset.key === key));
  $('#coll-empty-state').hidden = true;
  $('#coll-form').hidden = false;
  try {
    const C = await api('collection', { qs: 'key=' + encodeURIComponent(key) });
    fillCollForm(C);
  } catch (e) {
    setCollStatus('Erreur : ' + e.message, 'err');
  }
}

function fillCollForm(C) {
  const f = $('#coll-form');
  f.elements['key'].value         = C.key || '';
  f.elements['key'].dataset.oldKey = C.key || '';
  f.elements['title'].value       = C.title || '';
  f.elements['user_pass'].value   = C.user_pass || '';
  f.elements['description'].value = C.description || '';
  renderCollGroupsList(C.groups || []);
}

// Construit la liste des groupes : ceux selectionnes (dans l'ordre) en haut,
// puis les non-selectionnes (alphabetique). Drag-and-drop pour reordonner les
// selectionnes. Decocher remonte/descend l'item dans la categorie.
function renderCollGroupsList(selectedKeys) {
  const ul = $('#coll-groups-list');
  ul.innerHTML = '';
  if (!_collGroupsCache) return;

  const all = _collGroupsCache;  // [{key, title}]
  const selSet = new Set(selectedKeys);
  // Selectionnes dans l'ordre demande
  const selectedItems = selectedKeys
    .map(k => all.find(g => g.key === k))
    .filter(Boolean);
  // Restants : alphabetique par titre
  const otherItems = all
    .filter(g => !selSet.has(g.key))
    .sort((a, b) => (a.title || a.key).localeCompare(b.title || b.key, 'fr', { sensitivity: 'base' }));

  for (const g of [...selectedItems, ...otherItems]) {
    const isIncl = selSet.has(g.key);
    const li = document.createElement('li');
    li.dataset.key = g.key;
    li.classList.toggle('included', isIncl);
    li.draggable = isIncl;  // seuls les inclus sont reordonnables

    const handle = document.createElement('span');
    handle.className = 'drag-handle' + (isIncl ? '' : ' disabled');
    handle.innerHTML = '<i class="fa-solid fa-grip-vertical"></i>';
    li.appendChild(handle);

    const cb = document.createElement('input');
    cb.type = 'checkbox';
    cb.checked = isIncl;
    cb.addEventListener('change', () => {
      // readCollGroupsFromList lit le DOM APRES le toggle, donc on retire
      // d'abord g.key pour eviter un doublon, puis on ajoute en fin si coche.
      const cur = readCollGroupsFromList().filter(k => k !== g.key);
      const next = cb.checked ? [...cur, g.key] : cur;
      renderCollGroupsList(next);
      scheduleCollSave();
    });
    li.appendChild(cb);

    const title = document.createElement('span');
    title.textContent = g.title || g.key;
    li.appendChild(title);

    const keySpan = document.createElement('span');
    keySpan.className = 'group-key';
    keySpan.textContent = g.key;
    li.appendChild(keySpan);

    if (isIncl) wireCollGroupDnd(li);
    ul.appendChild(li);
  }
}

function readCollGroupsFromList() {
  const out = [];
  document.querySelectorAll('#coll-groups-list li').forEach(li => {
    const cb = li.querySelector('input[type=checkbox]');
    if (cb && cb.checked) out.push(li.dataset.key);
  });
  return out;
}

let _collDragSrc = null;
function wireCollGroupDnd(li) {
  li.addEventListener('dragstart', (ev) => {
    _collDragSrc = li;
    li.classList.add('dragging');
    ev.dataTransfer.effectAllowed = 'move';
  });
  li.addEventListener('dragend', () => {
    li.classList.remove('dragging');
    document.querySelectorAll('#coll-groups-list li').forEach(x =>
      x.classList.remove('drop-before', 'drop-after'));
    _collDragSrc = null;
  });
  li.addEventListener('dragover', (ev) => {
    if (!_collDragSrc || _collDragSrc === li) return;
    if (!li.classList.contains('included')) return;  // pas de drop sur non-inclus
    ev.preventDefault();
    ev.dataTransfer.dropEffect = 'move';
    const r = li.getBoundingClientRect();
    const after = (ev.clientY - r.top) > r.height / 2;
    li.classList.toggle('drop-before', !after);
    li.classList.toggle('drop-after',   after);
  });
  li.addEventListener('dragleave', () => {
    li.classList.remove('drop-before', 'drop-after');
  });
  li.addEventListener('drop', (ev) => {
    if (!_collDragSrc || _collDragSrc === li) return;
    if (!li.classList.contains('included')) return;
    ev.preventDefault();
    const r = li.getBoundingClientRect();
    const after = (ev.clientY - r.top) > r.height / 2;
    const ul = li.parentNode;
    if (after) ul.insertBefore(_collDragSrc, li.nextSibling);
    else       ul.insertBefore(_collDragSrc, li);
    li.classList.remove('drop-before', 'drop-after');
    scheduleCollSave();
  });
}

function collNew() {
  currentCollKey = null;
  document.querySelectorAll('#colls-list li').forEach(li => li.classList.remove('active'));
  $('#coll-empty-state').hidden = true;
  $('#coll-form').hidden = false;
  // Genere une cle proposee
  const k = 'coll' + (Math.floor(Math.random() * 9000) + 1000);
  fillCollForm({
    key: k,
    title: 'Nouvelle collection',
    user_pass: '',
    description: '',
    groups: [],
  });
}

async function collDelete() {
  const f = $('#coll-form');
  const key = f.elements['key'].dataset.oldKey || f.elements['key'].value;
  if (!key) return;
  if (!confirm('Supprimer la collection "' + key + '" ? (Les albums ne sont pas affectes.)')) return;
  try {
    await api('collection_delete', { body: { key } });
    currentCollKey = null;
    $('#coll-form').hidden = true;
    $('#coll-empty-state').hidden = false;
    loadCollections();
  } catch (e) {
    setCollStatus('Erreur : ' + e.message, 'err');
  }
}

let _collSaveTimer = null;
function scheduleCollSave() {
  if (_collSaveTimer) clearTimeout(_collSaveTimer);
  _collSaveTimer = setTimeout(saveColl, 600);
}

async function saveColl() {
  const f = $('#coll-form');
  if (!f || f.hidden) return;
  // Validate
  const key = (f.elements['key'].value || '').trim();
  if (!key.match(/^[A-Za-z0-9_\-]+$/)) {
    setCollStatus('Cle invalide', 'err');
    return;
  }
  if (!(f.elements['title'].value || '').trim()) return;
  if (!(f.elements['user_pass'].value || '').trim()) return;

  const body = {
    key,
    old_key: f.elements['key'].dataset.oldKey || '',
    title:       (f.elements['title'].value || '').trim(),
    user_pass:   (f.elements['user_pass'].value || '').trim(),
    description: (f.elements['description'].value || '').trim(),
    groups:      readCollGroupsFromList(),
  };
  setCollStatus('Sauvegarde...', '');
  try {
    const r = await api('collection_save', { body });
    f.elements['key'].dataset.oldKey = r.key;
    currentCollKey = r.key;
    setCollStatus('Sauvegarde', 'ok');
    // Refresh la liste pour refleter la cle / le titre
    const colls = await api('collections');
    renderCollList(Array.isArray(colls) ? colls : []);
  } catch (e) {
    setCollStatus('Erreur : ' + e.message, 'err');
  }
}

// Ouvre le viewer en mode collection avec le mot de passe courant.
async function collTest() {
  const f = $('#coll-form');
  const pass = (f.elements['user_pass'].value || '').trim();
  if (!pass) {
    setCollStatus('Pas de mot de passe d\xE9fini pour tester.', 'err');
    return;
  }
  // Pre-elevate admin (utile si l'admin teste depuis super-admin) puis
  // bascule vers le viewer avec ?p=<collection_pass>.
  const key = f.elements['key'].dataset.oldKey || f.elements['key'].value;
  try {
    if (key) await api('unlock', { qs: 'key=' + encodeURIComponent(key) }).catch(() => {});
  } catch (_) {}
  location.href = './?p=' + encodeURIComponent(pass);
}

function setCollStatus(msg, kind = '') {
  const el = $('#coll-status');
  if (!el) return;
  el.textContent = msg;
  el.className = kind;
  if (msg && kind === 'ok') {
    setTimeout(() => { if (el.textContent === msg) { el.textContent = ''; el.className = ''; } }, 2000);
  }
}

// =============================================================================
// Genealogie : admin tab
// =============================================================================
//
// Donnees vivent dans config/genealogy.php cote serveur. Le module ici se
// limite a un CRUD simple :
//   - chargement de la liste (action=geneal_list)
//   - rendu d'une table editable
//   - dialog d'edition d'une personne (avec relations)
//   - dialog de selection d'un dossier (pour ajouter une personne)

let _genealData = { persons: [], relations: [], keywords: [] };
let _genealEditing = null;  // dir de la personne en cours d'edition (ou null)
let _genealKwEditing = null; // key du personnage mot-cle en cours d'edition (ou null)
let _genealTree = [];       // cache de l'arbre des dossiers (api?action=tree)
let _genealExpanded = new Set();  // dirs ouverts dans l'arbre du dialog combine
let _genealIptcKeywords = [];     // cache des keywords IPTC connus (pour datalist)

async function loadGeneal() {
  const status = $('#geneal-status');
  if (status) status.textContent = 'Chargement...';
  try {
    const j = await genealApiGet('geneal_list');
    _genealData.persons   = j.persons   || [];
    _genealData.relations = j.relations || [];
    _genealData.keywords  = j.keywords  || [];
    renderGenealList();
    renderGenealKeywordList();
    if (status) status.textContent = '';
  } catch (e) {
    if (status) status.textContent = 'Erreur : ' + e.message;
  }
}

// GET vers api.php (le `api()` du fichier va vers admin_api.php, pas adapte ici).
async function genealApiGet(action, params = {}) {
  const qs = new URLSearchParams(Object.assign({ action }, params)).toString();
  const r = await fetch('api.php?' + qs, { credentials: 'same-origin' });
  const txt = await r.text();
  let j;
  try { j = JSON.parse(txt); } catch (_e) { throw new Error('Reponse non-JSON : ' + txt.slice(0,150)); }
  if (j.error) throw new Error(j.error);
  return j;
}

// Nom court d'un dossier : derniere portion, sans prefixe d'ordre ni underscores.
function genealShort(dir) {
  if (!dir) return '';
  const last = dir.split('/').filter(Boolean).pop() || dir;
  return last.replace(/^\d+:/, '').replace(/_/g, ' ');
}

function genealPersonByDir(dir) {
  return _genealData.persons.find(p => p.dir === dir) || null;
}

function renderGenealList() {
  const root = $('#geneal-list');
  if (!root) return;
  root.innerHTML = '';
  if (!_genealData.persons.length) {
    root.innerHTML = '<p class="hint">Aucune personne enregistr&eacute;e. Cliquez sur <b>Ajouter une personne</b> pour commencer.</p>';
    return;
  }
  const tbl = document.createElement('table');
  tbl.className = 'geneal-table';
  tbl.innerHTML =
    '<thead><tr>' +
    '<th></th>' +
    '<th>Nom</th>' +
    '<th>N&eacute;(e)</th>' +
    '<th>Genre</th>' +
    '<th>Parents</th>' +
    '<th>Conjoint(s)</th>' +
    '<th>S&eacute;par&eacute;(s) de</th>' +
    '<th>Enfants</th>' +
    '<th>Dossier</th>' +
    '<th></th>' +
    '</tr></thead><tbody></tbody>';
  const tb = tbl.querySelector('tbody');
  for (const p of _genealData.persons) {
    const tr = document.createElement('tr');
    if (!p.exists) tr.classList.add('missing');

    // Mini-thumbnail cover si dispo
    const tdCv = document.createElement('td');
    if (p.cover) {
      const img = document.createElement('img');
      img.className = 'geneal-thumb';
      img.src = 'thumb.php?w=120&f=' + encodeURIComponent(p.cover);
      img.alt = '';
      tdCv.appendChild(img);
    } else {
      tdCv.innerHTML = '<span class="geneal-no-cover"><i class="fa-regular fa-user"></i></span>';
    }
    tr.appendChild(tdCv);

    const td = (txt) => { const c = document.createElement('td'); c.textContent = txt; return c; };
    tr.appendChild(td(p.name));
    tr.appendChild(td(p.born || '-'));
    tr.appendChild(td(p.gender || '-'));
    tr.appendChild(td((p.neighbors.parents  || []).map(genealShort).join(', ') || '-'));
    tr.appendChild(td((p.neighbors.spouses  || []).map(genealShort).join(', ') || '-'));
    tr.appendChild(td((p.neighbors.exes     || []).map(genealShort).join(', ') || '-'));
    tr.appendChild(td((p.neighbors.children || []).map(genealShort).join(', ') || '-'));
    const tdDir = document.createElement('td');
    tdDir.innerHTML = '<code>' + p.dir.replace(/</g, '&lt;') + '</code>' + (p.exists ? '' : ' <span class="warn">(dossier manquant)</span>');
    tr.appendChild(tdDir);
    const tdAct = document.createElement('td');
    const bEdit = document.createElement('button');
    bEdit.textContent = 'Editer';
    bEdit.addEventListener('click', () => openGenealEdit(p.dir));
    tdAct.appendChild(bEdit);
    tr.appendChild(tdAct);
    tb.appendChild(tr);
  }
  root.appendChild(tbl);
}

// Ouvre la modale combinee (arbre + form). Si `dir` fourni, charge la personne
// dans le panneau d'edition ; sinon, panneau vide en attente d'un clic sur
// un dossier de l'arbre.
async function openGenealEdit(dir) {
  const dlg = $('#geneal-edit-dlg');
  // Charge l'arbre une seule fois par session admin.
  if (!_genealTree.length) {
    const ttree = $('#geneal-edit-tree');
    ttree.innerHTML = 'Chargement...';
    try {
      // On utilise l'endpoint super-admin admin_api.php?action=dir_tree :
      // il retourne TOUS les dossiers sous albums/, independamment du groupe
      // courant. (api.php?action=tree filtre selon current_group(), qui peut
      // etre restreint si l'utilisateur etait dans un viewer specifique avant
      // d'ouvrir l'admin -> on ne verrait que les dossiers de ce groupe.)
      const j = await api('dir_tree');
      _genealTree = j.tree || [];
    } catch (e) {
      ttree.innerHTML = 'Erreur : ' + e.message;
      return;
    }
  }
  // Charge la liste des IPTC en arriere-plan pour alimenter la datalist
  // du champ "Mot-cle IPTC". Lazy : une fois par session admin.
  if (!_genealIptcKeywords.length) {
    try {
      const j = await genealApiGet('iptc_kw');
      _genealIptcKeywords = (j.kw || []).map(String);
    } catch (_) {}
    populateGenealIptcDatalist();
  }
  renderGenealEditTree();
  if (dir) loadGenealPersonIntoForm(dir);
  else clearGenealForm();
  dlg.showModal();
}

// Remplit le <datalist> avec tous les keywords IPTC connus, tries.
function populateGenealIptcDatalist() {
  const dl = document.getElementById('geneal-iptc-list');
  if (!dl) return;
  dl.innerHTML = '';
  const sorted = [..._genealIptcKeywords].sort((a, b) =>
    a.localeCompare(b, 'fr', { sensitivity: 'base' }));
  for (const kw of sorted) {
    const opt = document.createElement('option');
    opt.value = kw;
    dl.appendChild(opt);
  }
}

// Trouve le meilleur match entre `name` (ou nom du dossier) et la liste de
// keywords IPTC. Match insensible a la casse/accents (egalite OU sous-chaine).
function suggestIptcForPerson(personName, dir) {
  if (!_genealIptcKeywords.length) return '';
  const norm = (s) => (s || '').toString().toLowerCase()
    .normalize('NFD').replace(new RegExp('[\\u0300-\\u036f]', 'g'), '');
  // 1. tentative sur le nom affiche, 2. sur le nom du dossier.
  const candidates = [personName, genealShort(dir)].filter(Boolean).map(norm);
  for (const cand of candidates) {
    // Egalite exacte d'abord.
    for (const kw of _genealIptcKeywords) {
      if (norm(kw) === cand) return kw;
    }
    // Sinon : sous-chaine (kw contient le nom OU inversement).
    for (const kw of _genealIptcKeywords) {
      const k = norm(kw);
      if (k.includes(cand) || cand.includes(k)) return kw;
    }
  }
  return '';
}

// Charge une personne dans le panneau d'edition de droite. Si elle n'existe
// pas encore en DB (= simple dossier cliqué dans l'arbre), affiche un form
// vierge SANS sauvegarder. L'enregistrement effectif se fait via le bouton
// "Enregistrer". Tant que non sauvegardée, les relations sont desactivees
// (impossible de relier une personne qui n'existe pas).
function loadGenealPersonIntoForm(dir) {
  _genealEditing = dir;
  // Auto-expand tous les ancetres pour que la personne soit visible dans l'arbre.
  const segs = dir.split('/').filter(Boolean);
  for (let i = 1; i < segs.length; i++) {
    _genealExpanded.add(segs.slice(0, i).join('/'));
  }
  $('#geneal-edit-empty').hidden    = true;
  $('#geneal-person-form').hidden   = false;
  $('#geneal-person-dir').textContent = dir;

  const p = genealPersonByDir(dir);
  const isNew = !p;
  const short = genealShort(dir);

  if (isNew) {
    $('#geneal-person-title').textContent = 'Nouvelle personne : ' + short;
    // Pre-remplit le nom avec le nom du dossier (l'utilisateur peut le
    // modifier ou le valider tel quel).
    $('#geneal-person-name').value   = short;
    $('#geneal-person-born').value   = '';
    $('#geneal-person-died').value   = '';
    $('#geneal-person-gender').value = '';
    // Pre-remplit l'IPTC avec le meilleur match base sur le nom du dossier.
    $('#geneal-person-iptc').value   = suggestIptcForPerson(short, dir) || '';
    $('#geneal-person-notes').value  = '';
    // Pas de relations possibles avant la 1ere sauvegarde : on rend la
    // fieldset Relations en mode "lecture" + hint explicatif.
    renderGenealRelationsEmpty();
    const delBtn = $('#geneal-person-delete');
    if (delBtn) delBtn.hidden = true;
  } else {
    $('#geneal-person-title').textContent = 'Editer : ' + p.name;
    // Affiche le nom courant (= valeur stockee, ou nom du dossier si vide).
    $('#geneal-person-name').value   = p.name || short;
    $('#geneal-person-born').value   = p.born || '';
    $('#geneal-person-died').value   = p.died || '';
    $('#geneal-person-gender').value = p.gender || '';
    $('#geneal-person-iptc').value   = p.iptc || '';
    $('#geneal-person-notes').value  = p.notes || '';
    renderGenealRelations(p);
    const delBtn = $('#geneal-person-delete');
    if (delBtn) delBtn.hidden = false;
  }
  // Marque la ligne active dans l'arbre.
  renderGenealEditTree();
}

// Vide la zone Relations + affiche un hint expliquant pourquoi.
function renderGenealRelationsEmpty() {
  ['#geneal-parents-list', '#geneal-children-list', '#geneal-spouses-list', '#geneal-exes-list'].forEach(id => {
    const c = $(id);
    if (c) c.innerHTML = '<span class="hint" style="font-size:11px;color:var(--fg2)">enregistrez d\'abord pour ajouter des relations</span>';
  });
  ['#geneal-add-parent', '#geneal-add-child', '#geneal-add-spouse', '#geneal-add-ex'].forEach(id => {
    const sel = $(id);
    if (sel) { sel.disabled = true; sel.innerHTML = '<option>(enregistrer d\'abord)</option>'; }
  });
}

function clearGenealForm() {
  _genealEditing = null;
  $('#geneal-edit-empty').hidden  = false;
  $('#geneal-person-form').hidden = true;
}

// Rend l'arbre des dossiers dans le dialog combine, collapsible et tout
// ferme par defaut (sauf "albums" qui est ouvert). Les dossiers deja
// personne ont un badge.
function renderGenealEditTree() {
  const root = $('#geneal-edit-tree');
  if (!root) return;
  root.innerHTML = '';
  root.appendChild(buildGenealEditUL(_genealTree, 0));
}

function buildGenealEditUL(nodes, depth) {
  const ul = document.createElement('ul');
  for (const n of nodes) {
    const li = document.createElement('li');
    const row = document.createElement('div');
    row.className = 'gnrow';
    if (_genealEditing === n.path) row.classList.add('active');
    const isPerson = !!genealPersonByDir(n.path);
    if (isPerson) row.classList.add('is-person');

    const tog = document.createElement('span');
    tog.className = 'toggle';
    const hasKids = n.kids && n.kids.length > 0;
    if (!hasKids) tog.classList.add('no-kids');
    const open = _genealExpanded.has(n.path);
    tog.innerHTML = hasKids ? (open ? '&#9660;' : '&#9654;') : '';
    tog.addEventListener('click', (ev) => {
      ev.stopPropagation();
      if (!hasKids) return;
      if (open) _genealExpanded.delete(n.path);
      else      _genealExpanded.add(n.path);
      renderGenealEditTree();
    });
    row.appendChild(tog);

    const name = document.createElement('span');
    name.className = 'row-name';
    const label = (n.name || n.path.split('/').filter(Boolean).pop() || '').replace(/^\d+:/, '').replace(/_/g, ' ');
    name.textContent = label;
    row.appendChild(name);

    if (isPerson) {
      const b = document.createElement('span');
      b.className = 'person-badge';
      b.title = 'Deja personne';
      b.innerHTML = '<i class="fa-solid fa-bookmark"></i>';
      row.appendChild(b);
    }

    row.addEventListener('click', () => loadGenealPersonIntoForm(n.path));
    li.appendChild(row);

    if (hasKids && open) li.appendChild(buildGenealEditUL(n.kids, depth + 1));
    ul.appendChild(li);
  }
  return ul;
}

function renderGenealRelations(p) {
  // Helpers pour remplir les listes (chips) et les dropdowns d'ajout.
  const others = _genealData.persons.filter(q => q.dir !== p.dir);
  const fillChips = (containerId, dirs, onRemove) => {
    const c = $(containerId);
    c.innerHTML = '';
    dirs.forEach(d => {
      const chip = document.createElement('span');
      chip.className = 'geneal-chip';
      chip.textContent = genealShort(d);
      const x = document.createElement('button');
      x.type = 'button';
      x.className = 'geneal-chip-x';
      x.innerHTML = '&times;';
      x.title = 'Retirer cette relation';
      x.addEventListener('click', () => onRemove(d));
      chip.appendChild(x);
      c.appendChild(chip);
    });
  };
  const fillSelect = (selId, excludeDirs, onAdd) => {
    const sel = $(selId);
    sel.disabled = false;  // Reactive si on revient d'un mode "nouvelle personne"
    sel.innerHTML = '<option value="">+ Ajouter</option>';
    others.forEach(q => {
      if (excludeDirs.includes(q.dir)) return;
      const opt = document.createElement('option');
      opt.value = q.dir;
      opt.textContent = q.name + ' (' + genealShort(q.dir) + ')';
      sel.appendChild(opt);
    });
    sel.onchange = () => {
      if (sel.value) { onAdd(sel.value); sel.value = ''; }
    };
  };
  const parents  = p.neighbors.parents  || [];
  const children = p.neighbors.children || [];
  const spouses  = p.neighbors.spouses  || [];
  const exes     = p.neighbors.exes     || [];

  fillChips('#geneal-parents-list', parents, async d => {
    await genealApi('geneal_remove_relation', { type: 'parent', parent: d, child: p.dir });
    await reloadGenealAfterEdit();
  });
  fillSelect('#geneal-add-parent', parents, async d => {
    await genealApi('geneal_set_relation', { type: 'parent', parent: d, child: p.dir });
    await reloadGenealAfterEdit();
  });

  fillChips('#geneal-children-list', children, async d => {
    await genealApi('geneal_remove_relation', { type: 'parent', parent: p.dir, child: d });
    await reloadGenealAfterEdit();
  });
  fillSelect('#geneal-add-child', children, async d => {
    await genealApi('geneal_set_relation', { type: 'parent', parent: p.dir, child: d });
    await reloadGenealAfterEdit();
  });

  fillChips('#geneal-spouses-list', spouses, async d => {
    await genealApi('geneal_remove_relation', { type: 'spouse', a: p.dir, b: d });
    await reloadGenealAfterEdit();
  });
  fillSelect('#geneal-add-spouse', spouses, async d => {
    await genealApi('geneal_set_relation', { type: 'spouse', a: p.dir, b: d });
    await reloadGenealAfterEdit();
  });

  fillChips('#geneal-exes-list', exes, async d => {
    await genealApi('geneal_remove_relation', { type: 'ex', a: p.dir, b: d });
    await reloadGenealAfterEdit();
  });
  fillSelect('#geneal-add-ex', exes, async d => {
    await genealApi('geneal_set_relation', { type: 'ex', a: p.dir, b: d });
    await reloadGenealAfterEdit();
  });
}

async function reloadGenealAfterEdit() {
  await loadGeneal();
  const p = genealPersonByDir(_genealEditing);
  if (p) renderGenealRelations(p);
  // Rafraichit aussi l'arbre car de nouveaux dossiers peuvent etre devenus
  // "personne" (creation implicite lors d'ajout d'une relation, si jamais).
  renderGenealEditTree();
}

async function genealApi(action, body) {
  const r = await fetch('api.php?action=' + action, {
    method: 'POST', credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(body),
  });
  const txt = await r.text();
  let j;
  try { j = JSON.parse(txt); } catch (_e) { throw new Error('Reponse non-JSON : ' + txt.slice(0,150)); }
  if (j.error) throw new Error(j.error);
  return j;
}

async function saveGenealPerson(ev) {
  if (ev) ev.preventDefault();
  if (!_genealEditing) return;
  try {
    await genealApi('geneal_save_person', {
      dir:    _genealEditing,
      name:   $('#geneal-person-name').value.trim(),
      born:   $('#geneal-person-born').value,
      died:   $('#geneal-person-died').value,
      gender: $('#geneal-person-gender').value,
      iptc:   $('#geneal-person-iptc').value.trim(),
      notes:  $('#geneal-person-notes').value.trim(),
    });
    await loadGeneal();
    // On reste dans le dialog combine ; recharge l'arbre et rafraichit
    // le titre/relations en passant par loadGenealPersonIntoForm.
    if (_genealEditing) await loadGenealPersonIntoForm(_genealEditing);
    // Petit feedback visuel : badge "ok" temporaire sur le bouton submit.
    const btn = ev && ev.submitter;
    if (btn) {
      const old = btn.textContent;
      btn.textContent = 'OK - Enregistré';
      setTimeout(() => { btn.textContent = old; }, 1500);
    }
  } catch (e) { alert('Erreur : ' + e.message); }
}

async function deleteGenealPerson() {
  if (!_genealEditing) return;
  if (!confirm('Supprimer cette personne et toutes ses relations ?\nLe dossier reste intact.')) return;
  try {
    await genealApi('geneal_remove_person', { dir: _genealEditing });
    await loadGeneal();
    clearGenealForm();
    renderGenealEditTree();
  } catch (e) { alert('Erreur : ' + e.message); }
}

// --- Personnages connus par mot-cle seul (sans dossier) ---

function renderGenealKeywordList() {
  const root = $('#geneal-kw-list');
  if (!root) return;
  root.innerHTML = '';
  if (!_genealData.keywords.length) {
    root.innerHTML = '<p class="hint">Aucun personnage mot-cl&eacute;. Cliquez sur <b>Ajouter un personnage</b> pour en cr&eacute;er un.</p>';
    return;
  }
  const tbl = document.createElement('table');
  tbl.className = 'geneal-table';
  tbl.innerHTML =
    '<thead><tr>' +
    '<th>Mot-cl&eacute;</th>' +
    '<th>Nom</th>' +
    '<th>N&eacute;(e)</th>' +
    '<th>D&eacute;c&eacute;d&eacute;(e)</th>' +
    '<th>Genre</th>' +
    '<th></th>' +
    '</tr></thead><tbody></tbody>';
  const tb = tbl.querySelector('tbody');
  for (const k of _genealData.keywords) {
    const tr = document.createElement('tr');
    const td = (txt) => { const c = document.createElement('td'); c.textContent = txt; return c; };
    const tdKw = document.createElement('td');
    tdKw.innerHTML = '<code>' + (k.iptc || '').replace(/</g, '&lt;') + '</code>';
    tr.appendChild(tdKw);
    tr.appendChild(td(k.name || '-'));
    tr.appendChild(td(k.born || '-'));
    tr.appendChild(td(k.died || '-'));
    tr.appendChild(td(k.gender || '-'));
    const tdAct = document.createElement('td');
    const bEdit = document.createElement('button');
    bEdit.textContent = 'Editer';
    bEdit.addEventListener('click', () => openGenealKwEdit(k.key));
    tdAct.appendChild(bEdit);
    tr.appendChild(tdAct);
    tb.appendChild(tr);
  }
  root.appendChild(tbl);
}

// Ouvre la modale du personnage mot-cle. `key` = entree existante a editer,
// ou null/undefined pour creer un nouveau personnage.
async function openGenealKwEdit(key) {
  const dlg = $('#geneal-kw-dlg');
  if (!dlg) return;
  // Datalist des mots-cles IPTC connus (meme cache que l'editeur de personne).
  if (!_genealIptcKeywords.length) {
    try {
      const j = await genealApiGet('iptc_kw');
      _genealIptcKeywords = (j.kw || []).map(String);
    } catch (_e) { /* datalist optionnelle */ }
  }
  const dl = document.getElementById('geneal-kw-iptc-list');
  if (dl) {
    dl.innerHTML = '';
    [..._genealIptcKeywords].sort((a, b) => a.localeCompare(b, 'fr', { sensitivity: 'base' }))
      .forEach(kw => { const o = document.createElement('option'); o.value = kw; dl.appendChild(o); });
  }
  const k = key ? _genealData.keywords.find(x => x.key === key) : null;
  _genealKwEditing = k ? k.key : null;
  $('#geneal-kw-key').value    = k ? k.key : '';
  $('#geneal-kw-iptc').value   = k ? (k.iptc || '') : '';
  $('#geneal-kw-name').value   = k ? (k.name || '') : '';
  $('#geneal-kw-born').value   = k ? (k.born || '') : '';
  $('#geneal-kw-died').value   = k ? (k.died || '') : '';
  $('#geneal-kw-gender').value = k ? (k.gender || '') : '';
  $('#geneal-kw-notes').value  = k ? (k.notes || '') : '';
  $('#geneal-kw-delete').hidden = !k;
  if (dlg.showModal) dlg.showModal(); else dlg.setAttribute('open', '');
}

async function saveGenealKeyword(ev) {
  if (ev) ev.preventDefault();
  const iptc = $('#geneal-kw-iptc').value.trim();
  if (!iptc) { alert('Le mot-cl&eacute; IPTC est obligatoire.'); return; }
  try {
    await genealApi('geneal_save_keyword', {
      key:    $('#geneal-kw-key').value,
      iptc:   iptc,
      name:   $('#geneal-kw-name').value.trim(),
      born:   $('#geneal-kw-born').value,
      died:   $('#geneal-kw-died').value,
      gender: $('#geneal-kw-gender').value,
      notes:  $('#geneal-kw-notes').value.trim(),
    });
    $('#geneal-kw-dlg').close();
    await loadGeneal();
  } catch (e) { alert('Erreur : ' + e.message); }
}

async function deleteGenealKeyword() {
  if (!_genealKwEditing) return;
  if (!confirm('Supprimer ce personnage mot-cl&eacute; ?')) return;
  try {
    await genealApi('geneal_remove_keyword', { key: _genealKwEditing });
    $('#geneal-kw-dlg').close();
    await loadGeneal();
  } catch (e) { alert('Erreur : ' + e.message); }
}

// --- Wiring (au chargement du DOM) ---

document.addEventListener('DOMContentLoaded', () => {
  const bAdd = document.getElementById('btn-geneal-add');
  // "Ajouter" ouvre la modale combinee sans presaisie ; l'utilisateur clique
  // ensuite un dossier dans l'arbre de gauche pour creer la personne.
  if (bAdd) bAdd.addEventListener('click', () => openGenealEdit(null));
  const bPurge = document.getElementById('btn-geneal-purge');
  if (bPurge) bPurge.addEventListener('click', async () => {
    if (!confirm('Retirer de tous les albums les références vers des personnes supprimées ?')) return;
    try {
      const j = await api('geneal_purge', { body: {} });
      const status = document.getElementById('geneal-status');
      if (j.removed === 0) {
        if (status) { status.textContent = 'Rien à nettoyer.'; setTimeout(() => { status.textContent = ''; }, 3000); }
      } else {
        const msg = j.removed + ' référence(s) retirée(s) dans ' + j.groups_clean + ' album(s).';
        if (status) { status.textContent = msg; setTimeout(() => { status.textContent = ''; }, 5000); }
      }
    } catch (e) { alert('Erreur : ' + e.message); }
  });
  const bKwAdd = document.getElementById('btn-geneal-kw-add');
  if (bKwAdd) bKwAdd.addEventListener('click', () => openGenealKwEdit(null));
  const fKwForm = document.getElementById('geneal-kw-form');
  if (fKwForm) fKwForm.addEventListener('submit', saveGenealKeyword);
  const bKwDel = document.getElementById('geneal-kw-delete');
  if (bKwDel) bKwDel.addEventListener('click', deleteGenealKeyword);
  const bKwCloseX = document.getElementById('geneal-kw-close-x');
  if (bKwCloseX) bKwCloseX.addEventListener('click', () => document.getElementById('geneal-kw-dlg').close());

  const fForm = document.getElementById('geneal-person-form');
  if (fForm) fForm.addEventListener('submit', saveGenealPerson);
  const bDel = document.getElementById('geneal-person-delete');
  if (bDel) bDel.addEventListener('click', deleteGenealPerson);
  const bCloseX = document.getElementById('geneal-edit-close-x');
  if (bCloseX) bCloseX.addEventListener('click', () => {
    document.getElementById('geneal-edit-dlg').close();
    clearGenealForm();
  });
  // Auto-suggestion IPTC sur focus : si le champ est vide, on pre-remplit
  // avec le keyword qui matche le mieux le nom affiche ou le nom du dossier.
  // L'utilisateur peut accepter (Save) ou backspacer pour effacer.
  const iptcInput = document.getElementById('geneal-person-iptc');
  if (iptcInput) iptcInput.addEventListener('focus', () => {
    if (iptcInput.value.trim() !== '') return;
    if (!_genealEditing) return;
    const nameVal = (document.getElementById('geneal-person-name').value || '').trim();
    const p = genealPersonByDir(_genealEditing);
    const displayName = nameVal || (p ? p.name : '');
    const suggestion = suggestIptcForPerson(displayName, _genealEditing);
    if (suggestion) {
      iptcInput.value = suggestion;
      // Selectionne le texte pour que l'utilisateur le voie comme un brouillon
      // qu'il peut accepter (laisser tel quel) ou ecraser en tapant.
      iptcInput.select();
    }
  });
});
