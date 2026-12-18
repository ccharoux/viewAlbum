<?php
// admin.php - super-admin web UI gate.
// Only super-admin (pass matches config/global.php : super_admin_pass) can enter.

require __DIR__ . '/bootstrap.php';

// Acceder a l'admin = sortir automatiquement du "test viewer". Sinon les
// miniatures et les checks de droits restent filtres par le test group,
// ce qui n'a aucun sens dans l'UI d'admin (notamment Genealogie).
unset($_SESSION['test_mode']);

// ---------------------------------------------------------------------------
// Premier lancement : aucun mot de passe super-admin -> on le fait choisir.
// ---------------------------------------------------------------------------
if (super_pass_missing()) {
    $setupErr = '';
    if (isset($_POST['new_pass'])) {
        $p1 = (string)$_POST['new_pass'];
        $p2 = (string)($_POST['new_pass2'] ?? '');
        if (strlen($p1) < 8) {
            $setupErr = 'Le mot de passe doit faire au moins 8 caract&egrave;res.';
        } elseif (strlen($p1) > 64) {
            $setupErr = 'Le mot de passe doit faire au plus 64 caract&egrave;res.';
        } elseif ($p1 !== $p2) {
            $setupErr = 'Les deux mots de passe sont diff&eacute;rents.';
        } else {
            $_global['super_admin_pass'] = password_hash($p1, PASSWORD_DEFAULT);
            if (write_php_config("$BASE_DIR/config/global.php", $_global)) {
                session_regenerate_id(true);
                $_SESSION['super'] = true;
                $_SESSION['ever_super'] = true;
                header('Location: admin.php', true, 303);
                exit;
            }
            $setupErr = 'Impossible d\'enregistrer config/global.php : le dossier config/ '
                      . 'doit &ecirc;tre accessible en &eacute;criture par le serveur web.';
        }
    }
    header('Content-Type: text/html; charset=iso-8859-1');
    ?><!doctype html>
<html lang="fr">
<head>
<meta charset="iso-8859-1">
<title>viewAlbum - premier lancement</title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="icon" type="image/jpg" href="favicon.jpg">
<link rel="stylesheet" href="assets/admin.css?v=<?=filemtime(__DIR__.'/assets/admin.css')?>">
</head>
<body class="login-page">
<form method="post" class="login-box">
  <h1>Bienvenue dans viewAlbum</h1>
  <p>Choisissez le mot de passe <strong>super-admin</strong>.
     Il donne acc&egrave;s &agrave; toutes les photos et &agrave; cette page d'administration.</p>
  <input type="password" name="new_pass" placeholder="Mot de passe (8 caract&egrave;res minimum)"
         minlength="8" maxlength="64" autocomplete="new-password" required autofocus>
  <input type="password" name="new_pass2" placeholder="Retapez le mot de passe"
         minlength="8" maxlength="64" autocomplete="new-password" required>
  <button type="submit">Enregistrer</button>
  <?php if ($setupErr !== ''): ?>
    <p class="err"><?= $setupErr ?></p>
  <?php endif; ?>
</form>
</body>
</html>
    <?php
    exit;
}

$superAccess = $_super || !empty($_SESSION['ever_super']);
if (!$superAccess) {
    // Login form
    header('Content-Type: text/html; charset=iso-8859-1');
    ?><!doctype html>
<html lang="fr">
<head>
<meta charset="iso-8859-1">
<title>viewAlbum admin</title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="icon" type="image/jpg" href="favicon.jpg">
<link rel="stylesheet" href="assets/admin.css?v=<?=filemtime(__DIR__.'/assets/admin.css')?>">
</head>
<body class="login-page">
<form method="post" class="login-box">
  <h1>viewAlbum admin</h1>
  <input type="password" name="p" placeholder="Mot de passe super-admin" autofocus>
  <button type="submit">Entrer</button>
  <?php if ($fresh !== '' && !$superAccess): ?>
    <p class="err">Mot de passe incorrect.</p>
  <?php endif; ?>
</form>
</body>
</html>
    <?php
    exit;
}

// ---------------------------------------------------------------------------

header('Content-Type: text/html; charset=iso-8859-1');
?><!doctype html>
<html lang="fr">
<head>
<meta charset="iso-8859-1">
<title>viewAlbum admin</title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="icon" type="image/jpg" href="favicon.jpg">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link rel="stylesheet" href="assets/admin.css?v=<?=filemtime(__DIR__.'/assets/admin.css')?>">
<script>
  // Mot de passe courant : sert a maintenir ?p=... dans la barre d'URL.
  window.VA = { sessionPass: <?=json_encode((string)($_SESSION['p'] ?? ''))?> };
</script>
</head>
<body class="admin-page">

<header class="topbar">
  <h1>viewAlbum admin</h1>
  <nav class="tabs">
    <button type="button" class="tab active" data-tab="groups">Param&egrave;tres d'albums</button>
    <button type="button" class="tab" data-tab="collections">Collections</button>
    <button type="button" class="tab" data-tab="general">G&eacute;n&eacute;ral</button>
    <button type="button" class="tab" data-tab="db">Base de donn&eacute;es</button>
    <button type="button" class="tab" data-tab="geneal">G&eacute;n&eacute;alogie</button>
  </nav>
  <nav class="topbar-end">
    <a href="./?p=<?=urlencode((string)($_SESSION['p'] ?? ''))?>">&larr; Viewer</a>
    <a href="?p=logout" onclick="return logout(event)">D&eacute;connexion</a>
  </nav>
</header>

<main class="layout layout-groups" id="tab-groups">
  <aside class="sidebar">
    <div class="sidebar-head">
      <h2>ALBUMS</h2>
      <button id="btn-new" type="button">+ Nouveau</button>
    </div>
    <div class="sidebar-search">
      <input id="groups-search" type="search" placeholder="Rechercher..." autocomplete="off">
    </div>
    <ul id="groups-list"></ul>
  </aside>

  <section class="content">
    <div id="empty-state" class="empty">
      S&eacute;lectionne un groupe &agrave; gauche, ou clique sur <b>+ Nouveau</b>.
    </div>

    <form id="group-form" hidden>
      <div class="row">
        <label>Cl&eacute; (identifiant)
          <input name="key" required pattern="[A-Za-z0-9_\-]+" maxlength="64" autocomplete="off">
        </label>
        <label>Titre
          <input name="title" required maxlength="80" autocomplete="off">
        </label>
      </div>

      <div class="row">
        <label>Mot de passe utilisateur
          <input name="user_pass" required maxlength="64" autocomplete="off">
        </label>
      </div>

      <fieldset id="reps-fieldset">
        <legend>R&eacute;pertoires concern&eacute;s
          <button type="button" id="picker-open">Ajouter / Modifier depuis l'arbre</button>
        </legend>
        <ul class="reps-list" id="reps-list"></ul>
        <p id="reps-geneal-note" class="hint" hidden style="margin-top:6px">
          <i class="fa-solid fa-circle-info"></i> Mode arbre g&eacute;n&eacute;alogique actif : les dossiers accessibles sont automatiquement d&eacute;duits des personnes coch&eacute;es ci-dessous.
        </p>
      </fieldset>

      <fieldset>
        <legend>Options
          <button type="button" id="btn-reset-defaults" class="legend-btn" title="Recopier les valeurs depuis les options par d&eacute;faut globales"><i class="fa-solid fa-rotate-left"></i> Options par d&eacute;faut</button>
          <button type="button" id="btn-make-defaults" class="legend-btn legend-btn-right" title="Recopier ces valeurs vers les options par d&eacute;faut globales"><i class="fa-solid fa-up-right-from-square"></i> En faire les options par d&eacute;faut</button>
        </legend>
        <div class="opts">
          <label>Note min
            <select name="opts.note_min">
              <option value="0">0 (toutes)</option>
              <option value="1">1+</option>
              <option value="2">2+</option>
              <option value="3">3+</option>
              <option value="4">4+</option>
              <option value="5">5</option>
            </select>
          </label>
          <label>Mots-cl&eacute;s IPTC obligatoires
            <input name="opts.mandatory_kw" type="text" placeholder="kw1, kw2, ..." autocomplete="off" list="opts-mandatory-kw-suggest">
            <datalist id="opts-mandatory-kw-suggest"></datalist>
            <small class="hint" style="display:block;font-size:11px;color:var(--fg2,#888);margin-top:4px">
              S&eacute;par&eacute;s par virgules. Seules les photos portant <b>tous</b> ces mots-cl&eacute;s seront visibles. Ces mots-cl&eacute;s sont cach&eacute;s du filtre utilisateur.
            </small>
          </label>
          <fieldset class="opts-look">
            <legend>Look</legend>
            <label>Largeur miniature max
              <input type="number" name="opts.thumb_max" min="80" max="600" step="10" value="240">
            </label>
            <label>Mise en page
              <select name="opts.layout">
                <option value="masonry">Masonry (Pinterest)</option>
                <option value="justified">Justifi&eacute; (Google Photos)</option>
                <option value="square">Carr&eacute; (Instagram)</option>
              </select>
            </label>
            <label>Th&egrave;me
              <select name="opts.skin">
                <option value="dark">Sombre</option>
                <option value="gris">Gris</option>
                <option value="light">Clair</option>
                <option value="beige">Beige</option>
                <option value="sepia">S&eacute;pia</option>
                <option value="sepia_dark">S&eacute;pia fonc&eacute;</option>
                <option value="chocolat">Chocolat</option>
                <option value="bleu">Bleu</option>
              </select>
            </label>
            <label>Espace entre miniatures (px)
              <input type="number" name="opts.gap_miniature" min="0" max="60" step="1" value="4">
            </label>
            <label>Cadre miniature (px)
              <input type="number" name="opts.border_miniature" min="0" max="40" step="1" value="0">
            </label>
            <label>Cadre vue agrandie (px)
              <input type="number" name="opts.border_view" min="0" max="80" step="1" value="0">
            </label>
            <label>Couleur du cadre
              <input type="color" name="opts.border_color" value="#FFFFFF">
            </label>
            <label>Arrondi des coins (px)
              <input type="number" name="opts.border_radius" min="0" max="40" step="1" value="4">
            </label>
          </fieldset>
          <fieldset class="opts-divers">
            <legend>Divers</legend>
            <label>Tri
              <select name="opts.sort">
                <option value="ASC">Croissant</option>
                <option value="DESC">D&eacute;croissant</option>
              </select>
            </label>
            <label class="check"><input type="checkbox" name="opts.paNew"> Masquer les badges "r&eacute;cent"</label>
            <label class="check"><input type="checkbox" name="opts.timeline"> Frise chronologique</label>
            <label class="check"><input type="checkbox" name="opts.map"> Carte GPS</label>
            <label class="check"><input type="checkbox" name="opts.filter"> Filtrage</label>
            <label class="check"><input type="checkbox" name="opts.exif" checked> EXIF (&eacute;dition de la date et des IPTC)</label>
            <label class="check"><input type="checkbox" name="opts.zip"> T&eacute;l&eacute;chargement ZIP autoris&eacute;</label>
            <label class="check"><input type="checkbox" name="opts.user_sort"> Changer le tri (bouton inversion ASC/DESC pour l'utilisateur)</label>
            <label class="check"><input type="checkbox" name="opts.filter_album_only"> Filtre seulement sur cet album <span class="hint" style="font-size:11px">(verrouille l'option "toute la base" &mdash; partage cloisonn&eacute;)</span></label>
            <label class="check"><input type="checkbox" name="opts.geneal_tree" id="opts-geneal-tree"> Arbre g&eacute;n&eacute;alogique <span class="hint" style="font-size:11px">(remplace la liste des dossiers ci-dessus)</span></label>
            <div id="geneal-roots-box" class="geneal-roots-box" hidden>
              <div class="hint" style="margin-bottom:6px">
                Cochez les personnes &agrave; partir desquelles votre arbre descend.
                Interdisez celles que vous ne voulez pas voir (elles et leur descendance).
                <br>
                <span class="gn-chip-demo selected">1&times; t&ecirc;te d'arbre</span>
                <span class="gn-chip-demo forbidden">2&times; interdit</span>
                <span class="gn-chip-demo">3&times; neutre</span>
              </div>
              <div id="geneal-roots-list" class="geneal-roots-list"></div>
            </div>
          </fieldset>
          <fieldset class="opts-tooltips">
            <legend>D&eacute;tails image</legend>
            <label class="check"><input type="checkbox" name="opts.tt_filename" checked> Nom du fichier</label>
            <label class="check"><input type="checkbox" name="opts.tt_date" checked> Date</label>
            <label class="check"><input type="checkbox" name="opts.tt_age" checked> &Acirc;ge</label>
            <label class="check"><input type="checkbox" name="opts.tt_note" checked> Note</label>
            <label class="check"><input type="checkbox" name="opts.tt_iptc"> IPTC</label>
            <label class="check"><input type="checkbox" name="opts.tt_url"> URL (chemin)</label>
          </fieldset>
        </div>
      </fieldset>

      <div class="actions">
        <button type="button" id="btn-test">Tester (ouvrir le viewer)</button>
        <button type="button" id="btn-delete" class="danger">Supprimer le groupe</button>
        <span id="form-status"></span>
      </div>
    </form>
  </section>
</main>

<dialog id="picker">
  <h3>R&eacute;pertoires concern&eacute;s</h3>
  <p>
    <i class="fa-solid fa-square-check"></i> inclure ce dossier et sa descendance &nbsp;
    <i class="fa-solid fa-ban" style="color:#e85a5a"></i> interdire un sous-r&eacute;pertoire
  </p>
  <div id="picker-tree"></div>
  <div class="actions">
    <button type="button" class="primary" id="picker-apply">Appliquer</button>
    <button type="button" id="picker-cancel">Annuler</button>
  </div>
</dialog>

<!-- ============== TAB: Collections ============== -->
<main class="layout layout-groups" id="tab-collections" hidden>
  <aside class="sidebar">
    <div class="sidebar-head">
      <h2>COLLECTIONS</h2>
      <button id="btn-coll-new" type="button">+ Nouvelle</button>
    </div>
    <ul id="colls-list"></ul>
  </aside>
  <section class="content">
    <div id="coll-empty-state" class="empty">
      S&eacute;lectionne une collection &agrave; gauche, ou clique sur <b>+ Nouvelle</b>.
      Une collection regroupe plusieurs albums sous un m&ecirc;me mot de passe.
      L'utilisateur authentifi&eacute; voit une page d'accueil avec les couvertures des albums.
    </div>
    <form id="coll-form" hidden>
      <div class="row">
        <label>Cl&eacute; (identifiant)
          <input name="key" required pattern="[A-Za-z0-9_\-]+" maxlength="64" autocomplete="off">
        </label>
        <label>Titre
          <input name="title" required maxlength="80" autocomplete="off">
        </label>
      </div>
      <div class="row">
        <label>Mot de passe utilisateur
          <input name="user_pass" required maxlength="64" autocomplete="off">
        </label>
      </div>
      <div class="row">
        <label style="flex:1">Description (optionnelle)
          <input name="description" maxlength="200" autocomplete="off">
        </label>
      </div>
      <fieldset>
        <legend>Albums de la collection (glisser pour r&eacute;ordonner)</legend>
        <p class="hint" style="font-size:12px;color:var(--fg2);margin:0 0 8px">
          Coche les albums &agrave; inclure dans la collection. Glisse-d&eacute;pose les pour les r&eacute;ordonner.
        </p>
        <ul class="coll-groups-list" id="coll-groups-list"></ul>
      </fieldset>
      <div class="actions">
        <button type="button" id="btn-coll-test">Tester (ouvrir le viewer)</button>
        <button type="button" id="btn-coll-delete" class="danger">Supprimer cette collection</button>
        <span id="coll-status"></span>
      </div>
    </form>
  </section>
</main>

<!-- ============== TAB: G?n?ral ============== -->
<main class="layout-general" id="tab-general" hidden>
  <form id="global-form" class="general-form">
    <div class="cols">
      <div class="col">
    <fieldset>
      <legend>Photos</legend>
      <label>Dossier des photos (chemin sur le serveur)
        <input name="albums_dir" maxlength="400" autocomplete="off" placeholder="ex : /volume1/Photo/ALBUMS">
      </label>
      <p class="hint" id="albums-dir-hint">
        viewAlbum lit les photos dans son dossier <code>albums/</code>. Si elles sont
        ailleurs (autre dossier partag&eacute;, autre disque), indiquez ici leur chemin
        sur le serveur : viewAlbum cr&eacute;e alors <code>albums</code> comme un lien
        vers ce dossier. Laissez vide si vos photos sont directement dans
        <code>viewAlbum/albums/</code>.
      </p>
    </fieldset>

    <fieldset>
      <legend>S&eacute;curit&eacute;</legend>
      <label>Mot de passe super-admin
        <div class="pass-row">
          <input type="password" name="super_admin_pass" maxlength="64" autocomplete="new-password" placeholder="Laisser vide pour ne pas changer">
          <button type="button" class="pass-toggle" aria-label="Afficher/masquer le mot de passe"><i class="fa-solid fa-eye"></i></button>
        </div>
      </label>
      <label>Email de contact
        <input name="mail" maxlength="200" autocomplete="off">
      </label>
    </fieldset>

    <fieldset>
      <legend>Upload</legend>
      <label>Redimensionner selon
        <select name="resize_mode">
          <option value="height">la hauteur (par d&eacute;faut)</option>
          <option value="longest">le plus grand c&ocirc;t&eacute;</option>
        </select>
      </label>
      <label>Taille max (px)
        <input type="number" name="upload_max_h" min="100" max="8000" step="10" value="1000">
      </label>
      <p class="hint">
        <b>La hauteur</b> : seule la hauteur est limit&eacute;e, la largeur suit
        les proportions (id&eacute;al pour les grands &eacute;crans). Avec 1030 :
        paysage 4000x3000 -&gt; 1373x1030, portrait 3000x4000 -&gt; 773x1030.<br>
        <b>Le plus grand c&ocirc;t&eacute;</b> : la largeur ou la hauteur, la plus
        grande des deux, est ramen&eacute;e &agrave; cette valeur. Avec 1030 :
        paysage 4000x3000 -&gt; 1030x773, portrait 3000x4000 -&gt; 773x1030.<br>
        S'applique &agrave; l'envoi, &agrave; l'ouverture d'un album contenant de
        nouvelles photos (d&eacute;pos&eacute;es par l'explorateur, FTP...), &agrave;
        la r&eacute;indexation et au bouton de correction de l'onglet Base de
        donn&eacute;es. Les photos d&eacute;j&agrave; assez petites ne sont pas
        touch&eacute;es. Le redimensionnement est d&eacute;finitif.
      </p>
    </fieldset>

    <fieldset>
      <legend>Extensions vid&eacute;o accept&eacute;es</legend>
      <input name="video_ext" placeholder=".MP4 .MOV .AVI ...">
      <p class="hint">S&eacute;par&eacute;es par espace ou virgule. Le point est ajout&eacute; auto.</p>
    </fieldset>

    <fieldset>
      <legend>Ic&ocirc;ne du site ( actuellement : <img id="icon-preview" src="favicon.jpg?_=<?=time()?>" alt=""> )</legend>
      <input type="file" id="icon-file" accept="image/jpeg,image/png,image/gif">
      <button type="button" id="icon-upload-btn">Uploader</button>
      <p class="hint">Image carr&eacute;e recommand&eacute;e (16-64px).</p>
    </fieldset>
      </div><!-- /col 1 -->

      <div class="col">
    <fieldset>
      <legend>Options par d&eacute;faut
        <button type="button" id="btn-propagate-defaults" class="legend-btn legend-btn-right" title="Recopier ces options dans tous les groupes existants"><i class="fa-solid fa-clone"></i> Copier sur tous les groupes</button>
      </legend>
      <p class="hint">H&eacute;rit&eacute;es par les nouveaux groupes.</p>
      <div class="opts">
        <label>Note min
          <select name="default_opts.note_min">
            <option value="0">0 (toutes)</option>
            <option value="1">1+</option>
            <option value="2">2+</option>
            <option value="3">3+</option>
            <option value="4">4+</option>
            <option value="5">5</option>
          </select>
        </label>
        <fieldset class="opts-look">
          <legend>Look</legend>
          <label>Largeur miniature max
            <input type="number" name="default_opts.thumb_max" min="80" max="600" step="10" value="240">
          </label>
          <label>Mise en page
            <select name="default_opts.layout">
              <option value="masonry">Masonry (Pinterest)</option>
              <option value="justified">Justifi&eacute; (Google Photos)</option>
              <option value="square">Carr&eacute; (Instagram)</option>
            </select>
          </label>
          <label>Th&egrave;me
            <select name="default_opts.skin">
              <option value="dark">Sombre</option>
              <option value="gris">Gris</option>
              <option value="light">Clair</option>
              <option value="beige">Beige</option>
              <option value="sepia">S&eacute;pia</option>
              <option value="sepia_dark">S&eacute;pia fonc&eacute;</option>
              <option value="chocolat">Chocolat</option>
              <option value="bleu">Bleu</option>
            </select>
          </label>
          <label>Espace entre miniatures (px)
            <input type="number" name="default_opts.gap_miniature" min="0" max="60" step="1" value="4">
          </label>
          <label>Cadre miniature (px)
            <input type="number" name="default_opts.border_miniature" min="0" max="40" step="1" value="0">
          </label>
          <label>Cadre vue agrandie (px)
            <input type="number" name="default_opts.border_view" min="0" max="80" step="1" value="0">
          </label>
          <label>Couleur du cadre
            <input type="color" name="default_opts.border_color" value="#FFFFFF">
          </label>
          <label>Arrondi des coins (px)
            <input type="number" name="default_opts.border_radius" min="0" max="40" step="1" value="4">
          </label>
        </fieldset>
        <fieldset class="opts-divers">
          <legend>Divers</legend>
          <label>Tri
            <select name="default_opts.sort">
              <option value="ASC">Croissant</option>
              <option value="DESC">D&eacute;croissant</option>
            </select>
          </label>
          <label class="check"><input type="checkbox" name="default_opts.paNew"> Masquer les badges "r&eacute;cent"</label>
          <label class="check"><input type="checkbox" name="default_opts.timeline"> Frise chronologique</label>
          <label class="check"><input type="checkbox" name="default_opts.map"> Carte GPS</label>
          <label class="check"><input type="checkbox" name="default_opts.filter"> Filtrage</label>
          <label class="check"><input type="checkbox" name="default_opts.exif" checked> EXIF (&eacute;dition de la date et des IPTC)</label>
          <label class="check"><input type="checkbox" name="default_opts.zip"> T&eacute;l&eacute;chargement ZIP autoris&eacute;</label>
          <label class="check"><input type="checkbox" name="default_opts.user_sort"> Changer le tri (bouton inversion ASC/DESC pour l'utilisateur)</label>
          <label class="check"><input type="checkbox" name="default_opts.filter_album_only"> Filtre seulement sur cet album <span class="hint" style="font-size:11px">(verrouille l'option "toute la base")</span></label>
        </fieldset>
        <fieldset class="opts-tooltips">
          <legend>D&eacute;tails image</legend>
          <label class="check"><input type="checkbox" name="default_opts.tt_filename" checked> Nom du fichier</label>
          <label class="check"><input type="checkbox" name="default_opts.tt_date" checked> Date</label>
          <label class="check"><input type="checkbox" name="default_opts.tt_age" checked> &Acirc;ge</label>
          <label class="check"><input type="checkbox" name="default_opts.tt_note" checked> Note</label>
          <label class="check"><input type="checkbox" name="default_opts.tt_iptc"> IPTC</label>
          <label class="check"><input type="checkbox" name="default_opts.tt_url"> URL (chemin)</label>
        </fieldset>
      </div>
    </fieldset>
      </div><!-- /col 2 -->

      <!-- Anniversaires retires : l'age est desormais calcule depuis les
           dates de naissance saisies dans l'onglet Genealogie (chaque
           personne avec un IPTC associe est detectee dans les tags des
           photos et son age est affiche au moment de la photo). -->
    </div><!-- /cols -->

    <div class="actions">
      <button type="submit" class="primary">Enregistrer les param&egrave;tres g&eacute;n&eacute;raux</button>
      <span id="global-status"></span>
    </div>
  </form>
</main>

<main class="layout-general" id="tab-db" hidden>
  <fieldset class="reindex-box" style="max-width:820px">
    <legend>&Eacute;tat de l'index SQLite</legend>
    <p class="reindex-info" id="reindex-stats">Chargement des stats...</p>
    <p class="hint">
      Index SQLite (<code>cache/index.sqlite</code>) parcourant
      <code>albums/</code>. Stats rafra&icirc;chies &agrave; chaque ouverture
      de cet onglet.
    </p>
  </fieldset>

  <fieldset class="reindex-box" style="max-width:820px;margin-top:24px">
    <legend>Maintenance</legend>
    <p class="hint" style="margin-top:0">
      Coche les actions &agrave; ex&eacute;cuter. Elles seront lanc&eacute;es
      s&eacute;quentiellement dans l'ordre affich&eacute;.
    </p>

    <div class="maint-actions" style="display:flex;flex-direction:column;gap:14px;margin:14px 0">
      <label class="check">
        <input type="checkbox" id="maint-reindex">
        <b>Reconstruire l'index SQLite</b> &mdash;
        parcourt <code>albums/</code>, calcule dimensions, EXIF, GPS, IPTC, orientation.
        <span id="maint-reindex-info" class="hint" style="display:block;margin-left:24px"></span>
      </label>

      <label class="check">
        <input type="checkbox" id="maint-correct">
        <b>Corriger les photos d&eacute;tect&eacute;es</b> (resize + rotate) &mdash;
        r&eacute;duit celles plus hautes que la limite, et bake la rotation EXIF
        dans les pixels (puis remet <code>Orientation=1</code>).
        <span id="maint-correct-info" class="hint" style="display:block;margin-left:24px"></span>
      </label>

      <div class="maint-thumbs-block" style="border-left:3px solid var(--border);padding-left:12px;margin-left:4px">
        <div style="font-weight:600;margin-bottom:6px">Miniatures</div>
        <label class="check" style="display:block">
          <input type="radio" name="maint-thumbs" value="none" checked>
          Ne rien faire
        </label>
        <label class="check" style="display:block">
          <input type="radio" name="maint-thumbs" value="missing">
          Refaire les miniatures <b>manquantes</b> seulement
          <span id="maint-thumbs-missing-info" class="hint" style="display:block;margin-left:24px"></span>
        </label>
        <label class="check" style="display:block">
          <input type="radio" name="maint-thumbs" value="all">
          Refaire <b>toutes</b> les miniatures (vide d'abord le cache)
        </label>
      </div>

      <label class="check">
        <input type="checkbox" id="maint-transcode">
        <b>Vider le cache de transcoding vid&eacute;o</b>
        <span id="maint-transcode-info" class="hint" style="display:block;margin-left:24px"></span>
      </label>
    </div>

    <div class="actions" style="display:flex;gap:12px;align-items:center;margin-top:16px;padding-top:14px;border-top:1px solid var(--border)">
      <button type="button" id="btn-maint-detect">Actualiser les stats</button>
      <button type="button" id="btn-maint-run" class="primary">Lancer la maintenance</button>
      <span id="maint-status"></span>
    </div>
    <pre id="maint-log" class="hint" style="margin-top:12px;max-height:300px;overflow:auto;background:var(--bg);padding:8px;border:1px solid var(--border);border-radius:4px;font-family:ui-monospace,SFMono-Regular,monospace;font-size:11px;white-space:pre-wrap;display:none"></pre>
  </fieldset>
</main>

<main class="layout-general" id="tab-geneal" hidden>
  <fieldset class="reindex-box">
    <legend>G&eacute;n&eacute;alogie : personnes &amp; relations</legend>
    <p class="hint">
      Une <b>personne</b> = un dossier sous <code>albums/</code>. D&eacute;clarez ici les
      dossiers qui repr&eacute;sentent des personnes, puis liez-les par
      <i>parent</i> ou <i>conjoint</i>. Plusieurs arbres distincts (familles diff&eacute;rentes)
      sont support&eacute;s.
    </p>
    <div class="actions" style="margin-bottom:12px">
      <button type="button" id="btn-geneal-add" class="primary"><i class="fa-solid fa-user-plus"></i> Ajouter une personne</button>
      <button type="button" id="btn-geneal-purge" title="Retire des albums les r&eacute;f&eacute;rences vers des personnes supprim&eacute;es"><i class="fa-solid fa-broom"></i> Nettoyer les r&eacute;f&eacute;rences orphelines</button>
      <span id="geneal-status" class="hint"></span>
    </div>
    <div id="geneal-list" class="geneal-list"></div>
  </fieldset>

  <fieldset class="reindex-box">
    <legend>Personnages connus par mot-cl&eacute; (sans dossier)</legend>
    <p class="hint">
      Pour les personnes qui apparaissent dans les photos via un <b>mot-cl&eacute; IPTC</b>
      mais qui n'ont <b>pas de dossier</b> sous <code>albums/</code>. Renseignez leur
      date de naissance pour afficher leur <b>&acirc;ge</b> sur les photos taggu&eacute;es.
      Ces personnages n'apparaissent pas dans l'arbre g&eacute;n&eacute;alogique.
    </p>
    <div class="actions" style="margin-bottom:12px">
      <button type="button" id="btn-geneal-kw-add" class="primary"><i class="fa-solid fa-tag"></i> Ajouter un personnage (mot-cl&eacute; seul)</button>
    </div>
    <div id="geneal-kw-list" class="geneal-list"></div>
  </fieldset>

  <!-- Modale unique : arbre des dossiers a gauche + edition de la personne
       a droite. S'ouvre via "Ajouter" (rien selectionne) ou "Editer" (personne
       preselectionnee). Le clic sur un dossier dans l'arbre cree la personne
       si necessaire et la charge dans le panneau de droite. -->
  <dialog id="geneal-edit-dlg" class="geneal-edit-dlg">
    <button type="button" id="geneal-edit-close-x" class="dlg-close-x" title="Fermer" aria-label="Fermer">&times;</button>
    <h3>G&eacute;n&eacute;alogie</h3>
    <div class="geneal-edit-layout">

      <!-- Panneau gauche : arbre collapsible -->
      <div class="geneal-edit-tree-panel">
        <h4>Dossiers <code>albums/</code></h4>
        <p class="hint" style="margin:4px 0 8px 0">Clic sur un dossier = ajouter/&eacute;diter cette personne. <i class="fa-solid fa-bookmark" style="color:var(--accent)"></i> = d&eacute;j&agrave; personne.</p>
        <div id="geneal-edit-tree" class="geneal-edit-tree"></div>
      </div>

      <!-- Panneau droit : formulaire d'edition (cache tant qu'aucune selection) -->
      <div class="geneal-edit-form-panel">
        <div id="geneal-edit-empty" class="hint" style="text-align:center;padding:40px 16px">
          S&eacute;lectionnez un dossier &agrave; gauche pour cr&eacute;er ou &eacute;diter une personne.
        </div>
        <form id="geneal-person-form" method="dialog" hidden>
          <h4 id="geneal-person-title" style="margin:0 0 8px 0">&Eacute;diter</h4>
          <p style="margin:0 0 10px 0;font-size:12px"><b>Dossier :</b> <code id="geneal-person-dir"></code></p>
          <label>Nom affich&eacute; <input type="text" id="geneal-person-name"></label>
          <div style="display:flex;gap:10px">
            <label style="flex:1">N&eacute;(e) le <input type="date" id="geneal-person-born"></label>
            <label style="flex:1">D&eacute;c&eacute;d&eacute;(e) le <input type="date" id="geneal-person-died"></label>
          </div>
          <label>Genre
            <select id="geneal-person-gender">
              <option value="">(non sp&eacute;cifi&eacute;)</option>
              <option value="M">Masculin</option>
              <option value="F">F&eacute;minin</option>
              <option value="X">Autre</option>
            </select>
          </label>
          <label>Mot-cl&eacute; IPTC (optionnel)
            <input type="text" id="geneal-person-iptc" placeholder="ex: maxine" list="geneal-iptc-list" autocomplete="off">
            <datalist id="geneal-iptc-list"></datalist>
            <span class="hint" style="font-size:11px">Permet d'afficher en bonus les photos taguees avec ce mot-cle (m&ecirc;me celles rang&eacute;es dans d'autres r&eacute;pertoires)</span>
          </label>
          <label>Notes <textarea id="geneal-person-notes" rows="3"></textarea></label>

          <fieldset style="margin-top:10px;border:1px solid var(--border);border-radius:4px;padding:8px 12px">
            <legend>Relations</legend>
            <div class="geneal-rel-row">
              <span class="geneal-rel-label">Parents</span>
              <div id="geneal-parents-list" class="geneal-chips"></div>
              <select id="geneal-add-parent"><option value="">+ Ajouter un parent</option></select>
            </div>
            <div class="geneal-rel-row">
              <span class="geneal-rel-label">Enfants</span>
              <div id="geneal-children-list" class="geneal-chips"></div>
              <select id="geneal-add-child"><option value="">+ Ajouter un enfant</option></select>
            </div>
            <div class="geneal-rel-row">
              <span class="geneal-rel-label">Conjoint(s)</span>
              <div id="geneal-spouses-list" class="geneal-chips"></div>
              <select id="geneal-add-spouse"><option value="">+ Ajouter un conjoint</option></select>
            </div>
            <div class="geneal-rel-row">
              <span class="geneal-rel-label">S&eacute;par&eacute;(e) de</span>
              <div id="geneal-exes-list" class="geneal-chips"></div>
              <select id="geneal-add-ex"><option value="">+ Ajouter une s&eacute;paration</option></select>
            </div>
          </fieldset>

          <div class="actions" style="margin-top:12px;display:flex;gap:8px;align-items:center">
            <button type="submit" class="primary">Enregistrer</button>
            <span style="flex:1"></span>
            <button type="button" id="geneal-person-delete" class="danger"><i class="fa-solid fa-trash"></i> Supprimer cette personne</button>
          </div>
        </form>
      </div>
    </div>
  </dialog>

  <!-- Modale : personnage connu uniquement par mot-cle IPTC (sans dossier). -->
  <dialog id="geneal-kw-dlg" class="geneal-edit-dlg">
    <button type="button" id="geneal-kw-close-x" class="dlg-close-x" title="Fermer" aria-label="Fermer">&times;</button>
    <h3>Personnage (mot-cl&eacute; seul)</h3>
    <form id="geneal-kw-form" method="dialog" style="max-width:420px">
      <input type="hidden" id="geneal-kw-key">
      <label>Mot-cl&eacute; IPTC <span style="color:var(--danger,#c0392b)">*</span>
        <input type="text" id="geneal-kw-iptc" placeholder="ex: Marcel" list="geneal-kw-iptc-list" autocomplete="off" required>
        <datalist id="geneal-kw-iptc-list"></datalist>
        <span class="hint" style="font-size:11px">Le mot-cl&eacute; tel qu'il appara&icirc;t dans les tags IPTC des photos (insensible &agrave; la casse).</span>
      </label>
      <label>Nom affich&eacute; <input type="text" id="geneal-kw-name" placeholder="(par d&eacute;faut : le mot-cl&eacute;)"></label>
      <div style="display:flex;gap:10px">
        <label style="flex:1">N&eacute;(e) le <input type="date" id="geneal-kw-born"></label>
        <label style="flex:1">D&eacute;c&eacute;d&eacute;(e) le <input type="date" id="geneal-kw-died"></label>
      </div>
      <label>Genre
        <select id="geneal-kw-gender">
          <option value="">(non sp&eacute;cifi&eacute;)</option>
          <option value="M">Masculin</option>
          <option value="F">F&eacute;minin</option>
          <option value="X">Autre</option>
        </select>
      </label>
      <label>Notes <textarea id="geneal-kw-notes" rows="3"></textarea></label>
      <div class="actions" style="margin-top:12px;display:flex;gap:8px;align-items:center">
        <button type="submit" class="primary">Enregistrer</button>
        <span style="flex:1"></span>
        <button type="button" id="geneal-kw-delete" class="danger" hidden><i class="fa-solid fa-trash"></i> Supprimer</button>
      </div>
    </form>
  </dialog>
</main>

<script src="assets/admin.js?v=<?=filemtime(__DIR__.'/assets/admin.js')?>"></script>
</body>
</html>
