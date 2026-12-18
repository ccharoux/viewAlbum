<?php
// index.php - viewAlbum public viewer.
require __DIR__ . '/bootstrap.php';

// ---------- Deconnexion (bouton EXIT) ----------
// Termine reellement la session courante. Utile notamment pour les invites
// hors famille qui arrivent directement par viewAlbum/?p=... : le bouton EXIT
// detruit la session serveur + le cookie, puis affiche une page vide (aucun
// retour possible sur l'album, et pas de formulaire de mot de passe propose).
if (isset($_GET['logout'])) {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $pp = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $pp['path'], $pp['domain'], $pp['secure'], $pp['httponly']);
    }
    session_destroy();
    header('Content-Type: text/html; charset=iso-8859-1');
    echo "<!doctype html>\n<html lang=\"fr\"><head><meta charset=\"iso-8859-1\">"
       . "<title>viewAlbum</title>"
       . "<meta name=\"viewport\" content=\"width=device-width,initial-scale=1\">"
       . "<style>html,body{margin:0;height:100%}"
       . "body{display:flex;align-items:center;justify-content:center;"
       . "background:#1a1a1d;color:#a0a0a8;"
       . "font:16px/1.6 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;"
       . "text-align:center;padding:24px}p{margin:0}</style>"
       . "</head><body><p>Vous &ecirc;tes d&eacute;connect&eacute;.<br>"
       . "Vous pouvez fermer cet onglet.</p></body></html>";
    exit;
}

$G = current_group();

// ---------- Premier lancement : direction admin.php ----------
if ($_gr === '' && super_pass_missing()) {
    header('Location: admin.php', true, 303);
    exit;
}

// ---------- Login form (when no auth) ----------
if ($_gr === '') {
    header('Content-Type: text/html; charset=iso-8859-1');
    ?><!doctype html>
<html lang="fr">
<head>
<meta charset="iso-8859-1">
<title>viewAlbum</title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link rel="stylesheet" href="assets/app.css?v=<?=filemtime(__DIR__.'/assets/app.css')?>">
</head>
<body class="login-page">
<form method="post" class="login-box">
  <h1>viewAlbum</h1>
  <input type="password" name="p" placeholder="Mot de passe" autofocus>
  <button type="submit">Entrer</button>
  <?php if (isset($_GET['p']) && $_GET['p'] !== ''): ?>
    <p class="err">Mot de passe incorrect.</p>
  <?php endif; ?>
</form>
</body>
</html>
    <?php
    exit;
}

// ---------- Viewer ----------
$pageTitle = $G['title'] !== '' ? $G['title'] : $_gr;

// Skin selection
$skin = preg_replace('/[^a-z0-9_\-]/i', '', (string) get_opt('skin', 'dark')) ?: 'dark';
if (!is_file(__DIR__ . "/assets/skins/$skin.css")) $skin = 'dark';

header('Content-Type: text/html; charset=iso-8859-1');
?><!doctype html>
<html lang="fr">
<head>
<meta charset="iso-8859-1">
<title><?=htmlspecialchars($pageTitle, ENT_QUOTES, 'ISO-8859-1')?></title>
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="#1a1a1d">
<link rel="icon" type="image/jpg" href="favicon.jpg">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/photoswipe@5.4.4/dist/photoswipe.css">
<link rel="stylesheet" href="assets/skins/<?=$skin?>.css">
<link rel="stylesheet" href="assets/app.css?v=<?=filemtime(__DIR__.'/assets/app.css')?>">
<!-- Precharge app.js et ses imports PhotoSwipe (CDN) en parallele du HTML :
     sans ca, le navigateur ne decouvre PhotoSwipe qu'apres avoir recu app.js,
     et le demarrage (arbre/tiroir) attend ces 2 allers-retours en serie. -->
<link rel="modulepreload" href="assets/app.js?v=<?=filemtime(__DIR__.'/assets/app.js')?>">
<link rel="modulepreload" href="https://cdn.jsdelivr.net/npm/photoswipe@5.4.4/dist/photoswipe-lightbox.esm.min.js">
<link rel="modulepreload" href="https://cdn.jsdelivr.net/npm/photoswipe@5.4.4/dist/photoswipe.esm.min.js">
<script>
  // Boot data injected by PHP
  window.VA = {
    group: <?=json_encode($_gr)?>,
    title: <?=json_encode(_to_utf8_str($pageTitle))?>,
    admin: <?=$_admin ? 'true' : 'false'?>,
    super: <?=$_super ? 'true' : 'false'?>,
    // Auth via une collection : page d'accueil sans arbre (app.js ne charge
    // alors pas l'arbre au demarrage).
    collection: <?=!empty($_collection_key) ? 'true' : 'false'?>,
    // Password used to share albums; falls back to current session pass.
    sharePass: <?=json_encode((string)($G['user_pass'] ?? $_SESSION['p'] ?? ''))?>
  };
</script>
</head>
<body>

<header class="topbar">
  <button id="btn-menu" type="button" title="Menu" aria-label="Menu">
    <i class="fa-solid fa-bars"></i>
  </button>
  <!-- Fleche retour universelle (zone navigation, gauche du titre) : remonte
       d'un dossier. Toujours presente des qu'on est dans un sous-dossier, pour
       ne pas dependre du bouton "precedent" du navigateur (absent sur TV/TVbro). -->
  <button id="btn-back-nav" type="button" class="topbar-link btn-back-collection" title="Retour au dossier parent" aria-label="Retour" hidden><i class="fa-solid fa-arrow-left"></i></button>
  <!-- Bouton arbre genealogique : place a GAUCHE du titre (zone navigation).
       Visible uniquement en mode geneal et hors de la racine arbre (i.e.
       dans un dossier d'une personne). Combinaison sitemap + arrow-left. -->
  <button id="btn-geneal" type="button" class="topbar-link btn-geneal-back" title="Retour &agrave; l'arbre g&eacute;n&eacute;alogique" hidden><i class="fa-solid fa-sitemap"></i><i class="fa-solid fa-arrow-left"></i></button>
  <h1 id="album-title"><?=htmlspecialchars($pageTitle, ENT_QUOTES, 'ISO-8859-1')?></h1>
  <!-- Etoiles "note minimum" : acces rapide a gauche du bouton filtre.
       Cliquer l'etoile N n'affiche que les photos notees >= N. -->
  <span id="note-filter" class="note-filter" title="Note minimum" hidden></span>
  <button id="btn-filter" type="button" class="topbar-link" title="Filtrer" hidden><i class="fa-solid fa-filter"></i></button>
  <div class="topbar-right">
    <a href="aide-boutons.php" target="_blank" rel="noopener" id="btn-aide" class="topbar-link" title="Aide : &agrave; quoi servent les boutons (viewAlbum v<?=htmlspecialchars($VA_VERSION)?>)"><i class="fa-solid fa-circle-question"></i></a>
    <button id="btn-slideshow" type="button" class="topbar-link" title="Diaporama" hidden><i class="fa-solid fa-play"></i></button>
    <button id="btn-timeline" type="button" class="topbar-link" title="Frise chronologique" hidden><i class="fa-solid fa-clock-rotate-left"></i></button>
    <button id="btn-map" type="button" class="topbar-link" title="Carte GPS de l'album" hidden><i class="fa-solid fa-map-location-dot"></i></button>
    <button id="btn-share" type="button" class="topbar-link" title="Partager" hidden><i class="fa-solid fa-share-nodes"></i></button>
    <button id="btn-admin-lock" type="button" class="topbar-link" title="Mode admin"><i class="fa-solid fa-lock"></i></button>
    <button id="btn-edit-mode" type="button" class="topbar-link" title="Mode &eacute;dition" hidden><i class="fa-solid fa-gear"></i></button>
    <a href="admin.php?p=<?=urlencode((string)($_SESSION['p'] ?? ''))?>" id="btn-admin-console" class="topbar-link" title="Console admin"<?php if (!$_admin && empty($_SESSION['ever_super'])): ?> hidden<?php endif; ?>><i class="fa-solid fa-toolbox"></i></a>
    <a href="shares.php" target="_blank" rel="noopener" id="btn-shares" class="topbar-link" title="Liens partag&eacute;s (copier / supprimer)"<?php if (!$_super && empty($_SESSION['ever_super'])): ?> hidden<?php endif; ?>><i class="fa-solid fa-link"></i></a>
    <!-- Bouton EXIT : termine la session (deconnexion) et revient au
         formulaire de mot de passe. Toujours visible. -->
    <a href="?logout=1" id="btn-exit" class="topbar-link btn-exit" title="Quitter (fermer la session)" aria-label="Quitter"><i class="fa-solid fa-right-from-bracket"></i></a>
  </div>
</header>

<main class="layout">
  <aside class="sidebar" id="sidebar">
    <nav id="tree" class="tree"><p class="tree-loading"><i class="fa-solid fa-spinner fa-spin"></i> Chargement&hellip;</p></nav>
  </aside>

  <section class="content" id="content">
    <div id="album-header" class="album-header" hidden></div>
    <div id="admin-toolbar" class="admin-toolbar" hidden>
      <button id="tb-upload"><i class="fa-solid fa-upload"></i> Uploader</button>
      <button id="tb-video-link" title="Ajouter un raccourci vers une vid&eacute;o du NAS (sans copier le fichier)"><i class="fa-solid fa-film"></i> Raccourci vid&eacute;o</button>
      <span class="tb-sep"></span>
      <button id="tb-select-all" title="Tout s&eacute;lectionner"><i class="fa-solid fa-check-double"></i></button>
      <button id="tb-deselect-all" title="Tout d&eacute;s&eacute;lectionner"><i class="fa-regular fa-square"></i></button>
      <span class="tb-sep"></span>
      <button id="tb-rate"><i class="fa-solid fa-star"></i> Noter (<span class="tb-count">0</span>)</button>
      <button id="tb-exif-date"><i class="fa-solid fa-pen-to-square"></i> EXIF (<span class="tb-count">0</span>)</button>
      <button id="tb-move"><i class="fa-solid fa-folder-tree"></i> D&eacute;placer (<span class="tb-count">0</span>)</button>
      <button id="tb-copy"><i class="fa-solid fa-copy"></i> Copier (<span class="tb-count">0</span>)</button>
      <button id="tb-delete" class="danger"><i class="fa-solid fa-trash"></i> Supprimer (<span class="tb-count">0</span>)</button>
      <button id="tb-geolocate" hidden title="D&eacute;finir la position GPS des photos s&eacute;lectionn&eacute;es"><i class="fa-solid fa-location-dot"></i> G&eacute;olocaliser (<span class="tb-count">0</span>)</button>
      <button id="tb-set-cover" hidden><i class="fa-solid fa-image"></i> Couverture de <span id="tb-set-cover-dirname">ce dossier</span></button>
      <button id="tb-upload-cover" hidden title="T&eacute;l&eacute;verser une image perso comme couverture du dossier courant"><i class="fa-solid fa-cloud-arrow-up"></i> Couverture perso</button>
      <button id="tb-unset-cover" hidden title="Retirer la couverture du dossier courant"><i class="fa-solid fa-image-portrait"></i> Retirer la couverture</button>
      <span class="tb-spacer"></span>
      <button id="tb-new-subdir" title="Nouveau sous-dossier"><i class="fa-solid fa-folder-plus"></i></button>
      <button id="tb-reindex-dir" title="R&eacute;indexer ce dossier (forcer la d&eacute;tection des fichiers ajout&eacute;s/modifi&eacute;s)"><i class="fa-solid fa-arrows-rotate"></i></button>
      <button id="tb-geolocate-dir" title="G&eacute;olocaliser en masse toutes les photos de ce dossier (r&eacute;cursif)"><i class="fa-solid fa-location-dot"></i><sup style="font-size:9px;margin-left:1px">*</sup></button>
      <button id="tb-rename" title="Renommer ce dossier"><i class="fa-solid fa-i-cursor"></i></button>
      <button id="tb-edit-text" title="&Eacute;diter le texte"><i class="fa-solid fa-file-pen"></i></button>
      <button id="tb-delete-dir" class="danger" title="Supprimer ce dossier (vide uniquement)"><i class="fa-solid fa-folder-minus"></i></button>
    </div>
    <div id="grid" class="grid"></div>
    <div id="empty" class="empty">
      <span class="empty-desktop">Choisissez un dossier dans l'arbre &agrave; gauche.</span>
      <span class="empty-mobile">Choisissez un dossier dans <i class="fa-solid fa-bars"></i> en haut &agrave; gauche.</span>
    </div>
  </section>
</main>

<div id="tooltip"></div>

<!-- Menu du diaporama : ouvert en cliquant le bouton "lecture" de la topbar.
     3 modes : dossier chrono, dossier aleatoire, tout l'album aleatoire (TV). -->
<div id="slideshow-menu" class="slideshow-menu" hidden>
  <button type="button" data-mode="dir-chrono"><i class="fa-solid fa-clock"></i> Ce dossier &mdash; ordre chronologique</button>
  <button type="button" data-mode="dir-random"><i class="fa-solid fa-shuffle"></i> Ce dossier &mdash; al&eacute;atoire</button>
  <button type="button" data-mode="album-random"><i class="fa-solid fa-tv"></i> Tout l'album &mdash; al&eacute;atoire (TV)</button>
  <button type="button" data-mode="all-random" id="ss-mode-all"><i class="fa-solid fa-earth-europe"></i> Toute la collection &mdash; al&eacute;atoire (TV)</button>
</div>

<!-- Frise chronologique overlay -->
<div id="frise-overlay" class="frise-overlay" hidden>
  <div id="frise-content" class="frise-content"></div>
</div>

<!-- Carte GPS overlay (Leaflet) -->
<div id="map-overlay" class="map-overlay" hidden>
  <div class="map-toolbar">
    <span class="map-title" id="map-title">Carte</span>
    <span class="map-count" id="map-count"></span>
    <span class="map-spacer"></span>
    <button id="map-select-toggle" type="button" class="frise-ctrl" title="Mode s&eacute;lection : tracer un rectangle pour s&eacute;lectionner les photos">
      <i class="fa-solid fa-vector-square"></i> S&eacute;lectionner
    </button>
    <button id="map-view-frise" type="button" class="frise-ctrl primary" hidden title="Voir les photos s&eacute;lectionn&eacute;es dans la frise">
      <i class="fa-solid fa-clock-rotate-left"></i> <span id="map-view-frise-label">Voir la frise</span>
    </button>
    <button id="map-close" type="button" class="frise-close" title="Fermer la carte">
      <i class="fa-solid fa-xmark"></i>
    </button>
  </div>
  <div id="map-canvas" class="map-canvas"></div>
</div>

<!-- Panneau de filtrage (option Filtrage). Affiché en cliquant le picto
     filtre dans la topbar. -->
<div id="filter-panel" class="filter-panel" hidden>
  <div id="filter-handle" class="filter-handle" title="Glisser pour d&eacute;placer">
    <span class="filter-handle-grip"><i class="fa-solid fa-grip-lines"></i></span>
    <span class="filter-handle-title">Filtres</span>
  </div>
  <div class="filter-row filter-note" id="filter-note-row" hidden>
    <span class="filter-note-label">Note minimum</span>
    <span id="filter-note-stars" class="note-filter" title="Note minimum"></span>
  </div>
  <div class="filter-row filter-dates">
    <label>Du <input type="date" id="filter-date-from"></label>
    <label>Au <input type="date" id="filter-date-to"></label>
    <button type="button" id="filter-date-go" class="filter-date-go" title="Appliquer les dates (ou Entr&eacute;e)">Go</button>
  </div>
  <div class="filter-row filter-by-update">
    <label class="check"><input type="checkbox" id="filter-by-update"> Filtrer sur la date de mise &agrave; jour</label>
  </div>
  <div class="filter-row filter-no-date">
    <label class="check"><input type="checkbox" id="filter-no-date"> Photos sans date EXIF uniquement</label>
  </div>
  <fieldset class="filter-types" id="filter-types-box" hidden>
    <legend>Types de fichiers</legend>
    <label class="check"><input type="checkbox" id="filter-type-img"  checked> Images</label>
    <label class="check"><input type="checkbox" id="filter-type-anim" checked> GIF anim&eacute;s</label>
    <label class="check"><input type="checkbox" id="filter-type-vid"  checked> Vid&eacute;os</label>
    <label class="check"><input type="checkbox" id="filter-type-doc"  checked> Documents</label>
  </fieldset>
  <fieldset class="filter-kw">
    <legend>
      <span>Mots-cl&eacute;s IPTC</span>
      <span class="filter-kw-mode">
        <button type="button" class="filter-mode on" data-kwmode="or">OU</button>
        <button type="button" class="filter-mode" data-kwmode="and">ET</button>
      </span>
    </legend>
    <label class="check filter-kw-scope">
      <input type="checkbox" id="filter-kw-scope-current" checked>
      <span>Seulement cet album (d&eacute;cocher = toute la base)</span>
    </label>
    <input id="filter-kw-search" type="search" placeholder="Rechercher..." autocomplete="off">
    <div id="filter-kw-list" class="filter-kw-list"></div>
  </fieldset>
  <div class="filter-row filter-actions">
    <button type="button" id="filter-clear">R&eacute;initialiser</button>
    <button type="button" id="filter-share" title="Partager les photos filtr&eacute;es (lien valable 30 jours)"><i class="fa-solid fa-share-nodes"></i> Partager</button>
    <span id="filter-count" class="filter-count"></span>
    <button type="button" id="filter-close" class="primary">Fermer</button>
  </div>
</div>

<!-- Contrôles frise : hors de l'overlay pour pouvoir passer au-dessus de la
     toolbar admin sans dépendre du stacking context de l'overlay. -->
<div class="frise-controls" hidden>
  <div class="frise-ctrl-group" role="radiogroup" aria-label="Taille des miniatures">
    <button type="button" class="frise-ctrl" data-size="120" title="Petites miniatures">S</button>
    <button type="button" class="frise-ctrl" data-size="240" title="Miniatures normales">M</button>
  </div>
  <div class="frise-ctrl-group" role="radiogroup" aria-label="Regroupement">
    <button type="button" class="frise-ctrl" data-group="month" title="Regrouper par mois">Mois</button>
    <button type="button" class="frise-ctrl" data-group="year" title="Regrouper par ann&eacute;e">Ann&eacute;es</button>
  </div>
  <div class="frise-ctrl-group" role="radiogroup" aria-label="Disposition">
    <button type="button" class="frise-ctrl" data-layout="square"    title="Toutes les tuiles au format carr&eacute;">Carr&eacute;</button>
    <button type="button" class="frise-ctrl" data-layout="pinterest" title="Masonry, hauteurs variables (style Pinterest)">Pinterest</button>
    <button type="button" class="frise-ctrl" data-layout="google"    title="Lignes de hauteur &eacute;gale (style Google Photos)">Google</button>
  </div>
  <button id="frise-unique" type="button" class="frise-close" title="N'afficher qu'une seule fois les photos en double">
    <i class="fa-solid fa-fingerprint"></i>
  </button>
  <button id="frise-share" type="button" class="frise-close" title="Partager la frise">
    <i class="fa-solid fa-share-nodes"></i>
  </button>
  <button id="frise-close" type="button" class="frise-close" title="Fermer la frise">
    <i class="fa-solid fa-xmark"></i>
  </button>
</div>

<!-- Admin auth modal -->
<dialog id="admin-auth-dlg">
  <h3>Mot de passe admin</h3>
  <form id="admin-auth-form">
    <input type="password" id="admin-auth-input" placeholder="Mot de passe" autofocus required>
    <p id="admin-auth-err" class="err" hidden></p>
    <div class="actions">
      <button type="submit" class="primary">Valider</button>
      <button type="button" id="admin-auth-cancel">Annuler</button>
    </div>
  </form>
</dialog>

<!-- Photo admin modal (rate / delete / move) -->
<dialog id="photo-admin-dlg">
  <h3 id="photo-admin-title">Photo</h3>
  <div id="photo-admin-stars" class="photo-admin-stars"></div>
  <div class="actions">
    <button type="button" id="photo-admin-move"><i class="fa-solid fa-folder-tree"></i> D&eacute;placer</button>
    <button type="button" id="photo-admin-delete" class="danger"><i class="fa-solid fa-trash"></i> Supprimer</button>
    <button type="button" id="photo-admin-close" style="margin-left:auto">Fermer</button>
  </div>
  <p id="photo-admin-status"></p>
</dialog>

<!-- Bulk rate dialog -->
<dialog id="rate-dlg">
  <h3>Noter les <span id="rate-count">0</span> photos s&eacute;lectionn&eacute;es</h3>
  <div id="rate-stars" class="photo-admin-stars"></div>
  <div class="actions">
    <button type="button" id="rate-cancel">Annuler</button>
  </div>
</dialog>

<!-- Bulk EXIF edit dialog -->
<dialog id="exif-date-dlg">
  <h3>Modifier les EXIF</h3>
  <div class="exif-row">
    <label>Date de prise de vue
      <span class="date-time-pair">
        <input type="date" id="exif-date-input">
        <input type="time" id="exif-time-input" step="1">
      </span>
    </label>
    <button type="button" id="exif-date-affect" class="affect-btn">Affecter</button>
  </div>
  <div class="exif-row exif-rename-row">
    <label class="exif-rename-lbl">
      <input type="checkbox" id="exif-rename">
      Renommer le fichier selon la date
    </label>
  </div>
  <div class="exif-row exif-rename-row">
    <label class="exif-rename-lbl">
      <input type="checkbox" id="exif-resize">
      Redimensionner &agrave; <?= (int)($_global['upload_max_h'] ?? 1000) ?> px (plus grand c&ocirc;t&eacute;)
    </label>
  </div>
  <div class="exif-row">
    <label>Commentaire
      <input type="text" id="exif-comment-input" maxlength="255" placeholder="Texte libre (UserComment)">
    </label>
    <button type="button" id="exif-comment-affect" class="affect-btn">Affecter</button>
  </div>
  <fieldset class="exif-iptc">
    <legend>Mots-cl&eacute;s IPTC</legend>
    <div class="exif-iptc-section">
      <div class="exif-iptc-section-title">Ne plus associer (cliquer pour marquer le retrait) :</div>
      <div id="exif-iptc-remove" class="exif-iptc-list"></div>
    </div>
    <div class="exif-iptc-section">
      <div class="exif-iptc-section-title">Associer (cliquer pour ajouter aux photos) :</div>
      <div id="exif-iptc-add-list" class="exif-iptc-list"></div>
    </div>
    <div class="exif-iptc-add">
      <input type="text" id="exif-iptc-new" maxlength="64" placeholder="Nouveau mot-cl&eacute;">
      <button type="button" id="exif-iptc-add-btn">Ajouter</button>
    </div>
  </fieldset>
  <div class="actions">
    <button type="button" id="exif-date-apply" class="primary">Appliquer</button>
    <button type="button" id="exif-date-cancel">Annuler</button>
  </div>
</dialog>

<!-- Edit text dialog -->
<dialog id="edit-text-dlg">
  <h3>Texte du dossier</h3>
  <p>HTML autoris&eacute; (legacy : <code>&lt;b&gt;</code>, <code>&lt;u&gt;</code>, <code>&lt;center&gt;</code>, <code>&lt;fieldset&gt;</code>...).</p>
  <textarea id="edit-text-area" rows="10" style="width:100%"></textarea>
  <div class="actions">
    <button type="button" id="edit-text-save" class="primary">Enregistrer</button>
    <button type="button" id="edit-text-cancel">Annuler</button>
  </div>
</dialog>

<!-- Move/Copy target picker -->
<dialog id="move-dlg">
  <h3 id="move-dlg-title">D&eacute;placer vers...</h3>
  <p>Choisis un r&eacute;pertoire de destination.</p>
  <div id="move-tree"></div>
  <div id="move-status" class="err"></div>
  <div class="actions">
    <button type="button" id="move-cancel">Annuler</button>
  </div>
</dialog>

<!-- Cover target picker (which dir does the selected photo cover ?) -->
<dialog id="cover-dlg">
  <h3>Couverture de quel dossier ?</h3>
  <p>S&eacute;lectionne le dossier dont cette photo doit &ecirc;tre la couverture.</p>
  <div id="cover-ancestors" class="cover-ancestors"></div>
  <div class="actions">
    <button type="button" id="cover-cancel">Annuler</button>
  </div>
</dialog>

<!-- Geolocaliser : modal avec mini-carte Leaflet pour fixer lat/lng -->
<dialog id="geolocate-dlg">
  <h3>G&eacute;olocaliser <span id="geolocate-count">0</span> photo(s)</h3>
  <p class="hint" style="margin:0 0 8px 0">Cliquez sur la carte pour poser un rep&egrave;re ou saisissez une adresse ci-dessous, puis validez.</p>
  <div style="display:flex; gap:6px; margin-bottom:8px">
    <input type="text" id="geolocate-address" placeholder="Adresse, ville, point d'int&eacute;r&ecirc;t..." style="flex:1; padding: 8px 10px; background:var(--bg); color:var(--fg); border:1px solid var(--border); border-radius:4px; font-size:13px">
    <button type="button" id="geolocate-search">Positionner</button>
  </div>
  <div id="geolocate-map" style="width: 100%; height: 60vh; min-height: 320px; border: 1px solid var(--border); border-radius: 4px"></div>
  <p id="geolocate-coords" class="hint" style="margin:8px 0 0 0; font-family: ui-monospace, monospace"></p>
  <div class="actions" style="margin-top: 10px; display: flex; gap: 8px">
    <button type="button" id="geolocate-ok" class="primary" disabled>Appliquer aux <span id="geolocate-count2">0</span> photo(s)</button>
    <button type="button" id="geolocate-cancel">Annuler</button>
  </div>
</dialog>

<!-- Raccourci video : navigateur de fichiers du NAS pour lier une video externe -->
<dialog id="vlink-dlg">
  <h3>Raccourci vid&eacute;o <span id="vlink-target" class="vlink-target"></span></h3>
  <p class="hint" style="margin:0 0 8px 0">Naviguez dans le NAS et cochez les vid&eacute;os &agrave; ajouter comme raccourcis. Aucune copie n'est faite : l'album pointe vers le fichier d'origine.</p>
  <div id="vlink-crumb" class="vlink-crumb"></div>
  <div id="vlink-list" class="vlink-list"></div>
  <div id="vlink-status" class="err"></div>
  <div class="actions" style="margin-top:10px; display:flex; gap:8px; align-items:center; flex-wrap:wrap">
    <button type="button" id="vlink-ok" class="primary" disabled>Cr&eacute;er les raccourcis (<span id="vlink-count">0</span>)</button>
    <button type="button" id="vlink-cancel">Fermer</button>
  </div>
</dialog>

<script type="module" src="assets/app.js?v=<?=filemtime(__DIR__.'/assets/app.js')?>"></script>
</body>
</html>
