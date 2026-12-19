<?php
// aide-boutons.php - page d'aide de viewAlbum (ouverte par le bouton "?" de la
// topbar). Publique : n'inclut PAS bootstrap.php (pas d'auth), seulement le
// numero de version.
require __DIR__ . '/version.php';
header('Content-Type: text/html; charset=utf-8');
$v = htmlspecialchars($VA_VERSION, ENT_QUOTES, 'UTF-8');
?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Aide &mdash; viewAlbum v<?=$v?></title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<style>
  :root{
    --amber-bg:#e8cfa6; --amber-bg2:#dcbc8a; --amber-line:#cda368;
    --btn:#f0dcbb; --btn-line:#cba063; --active:#b5651d; --active-line:#8f4d14;
    --ink:#5a3a1a; --ink-soft:#7a5a37;
    --page:#faf5ec; --card:#ffffff; --card-line:#e6dcc9;
  }
  *{box-sizing:border-box}
  body{
    margin:0; background:var(--page); color:#3a2c1a;
    font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;
    line-height:1.6; padding:24px 16px 60px;
  }
  .wrap{max-width:920px;margin:0 auto}
  header.head{display:flex;align-items:baseline;gap:12px;flex-wrap:wrap;margin:0 0 4px}
  h1{font-size:1.6rem;margin:0}
  .version{
    display:inline-block;background:var(--active);color:#fff;border-radius:999px;
    padding:1px 10px;font-size:.8rem;font-weight:600;letter-spacing:.02em
  }
  .lede{color:var(--ink-soft);margin:0 0 20px}
  nav.toc{display:flex;flex-wrap:wrap;gap:6px 14px;font-size:.9rem;margin:0 0 8px}
  nav.toc a{color:var(--active);text-decoration:none}
  nav.toc a:hover{text-decoration:underline}
  h2{font-size:1.15rem;margin:36px 0 4px;color:var(--ink)}
  .h2note{color:var(--ink-soft);font-size:.9rem;margin:0 0 14px}

  /* Barre d'outils reconstituee */
  .toolbar{
    display:flex;flex-wrap:wrap;gap:8px;align-items:center;
    background:linear-gradient(var(--amber-bg),var(--amber-bg2));
    border:1px solid var(--amber-line);border-radius:12px;
    padding:10px 12px;margin-bottom:18px;
  }
  .toolbar .grow{flex:1 1 auto}
  .tb-btn{
    display:inline-flex;align-items:center;gap:6px;
    background:var(--btn);border:1px solid var(--btn-line);border-radius:8px;
    padding:6px 10px;color:var(--ink);font-size:.85rem;white-space:nowrap;
  }
  .tb-btn.icon{padding:6px 9px}
  .tb-btn.danger{color:#a12a1a}
  .seg{display:inline-flex;border-radius:8px;overflow:hidden;border:1px solid var(--btn-line)}
  .seg span{padding:6px 10px;background:var(--btn);color:var(--ink);font-size:.85rem;border-left:1px solid var(--btn-line)}
  .seg span:first-child{border-left:0}
  .seg span.on{background:var(--active);color:#fff}
  .tb-btn.on{background:var(--active);border-color:var(--active-line);color:#fff}
  .stars{color:var(--active);letter-spacing:1px}
  .stars .off{color:#c1a985}

  /* Cartes d'explication */
  .cards{display:grid;grid-template-columns:repeat(auto-fill,minmax(250px,1fr));gap:12px}
  .card{background:var(--card);border:1px solid var(--card-line);border-radius:10px;padding:14px 16px}
  .card .top{display:flex;align-items:center;gap:10px;margin-bottom:6px}
  .badge{
    flex:0 0 auto;min-width:34px;height:34px;padding:0 6px;border-radius:8px;
    background:var(--amber-bg);border:1px solid var(--amber-line);color:#6b3f1d;
    display:flex;align-items:center;justify-content:center;gap:3px;font-size:.95rem;
  }
  .badge b{font-size:.75rem}
  .card h3{margin:0;font-size:.98rem}
  .card p{margin:0;color:#4a3a26;font-size:.9rem}
  .card ul,.card ol{margin:4px 0 0;padding-left:18px;font-size:.9rem;color:#4a3a26}
  .card ol li{margin-bottom:4px}
  .card em{color:var(--ink-soft);font-style:normal;font-weight:500}
  .card.admin{border-left:3px solid var(--active)}
  .tip{
    margin-top:26px;background:#fff7e8;border:1px solid #f0dcae;border-left:4px solid var(--active);
    border-radius:8px;padding:12px 16px;font-size:.92rem;color:#4a3a26;
  }
  .tip b{color:var(--ink)}
  footer{margin-top:40px;color:#9a8666;font-size:.8rem;text-align:center}
</style>
</head>
<body>
<div class="wrap">

  <header class="head">
    <h1>Les boutons de viewAlbum</h1>
    <span class="version" title="Num&eacute;ro de version de viewAlbum">v<?=$v?></span>
  </header>
  <p class="lede">M&eacute;mo de toutes les barres d'outils : la barre du haut, la barre au-dessus des vignettes d'un dossier, les fen&ecirc;tres frise / carte / filtres, et la barre d'administration.</p>

  <nav class="toc">
    <a href="#haut">1. Barre du haut</a>
    <a href="#diapo">2. Diaporama</a>
    <a href="#filtres">3. Filtres</a>
    <a href="#dossier">4. Barre d'un dossier</a>
    <a href="#frise">5. Frise &amp; carte</a>
    <a href="#admin">6. Administration</a>
    <a href="#partage">7. Partager des photos filtr&eacute;es</a>
  </nav>

  <!-- ===================== BARRE DU HAUT ===================== -->
  <h2 id="haut">1. Barre du haut</h2>
  <p class="h2note">&Agrave; gauche la navigation, &agrave; droite les outils. La plupart des ic&ocirc;nes n'apparaissent que si l'option correspondante est activ&eacute;e pour l'album.</p>

  <div class="toolbar" role="img" aria-label="Barre du haut reconstitu&eacute;e">
    <span class="tb-btn icon" title="Menu"><i class="fa-solid fa-bars"></i></span>
    <span class="tb-btn icon" title="Retour"><i class="fa-solid fa-arrow-left"></i></span>
    <span class="tb-btn icon" title="Arbre g&eacute;n&eacute;alogique"><i class="fa-solid fa-sitemap"></i><i class="fa-solid fa-arrow-left"></i></span>
    <span class="tb-btn icon stars" title="Note minimum">&#9733;&#9733;&#9733;<span class="off">&#9733;&#9733;</span></span>
    <span class="tb-btn icon" title="Filtrer"><i class="fa-solid fa-filter"></i></span>
    <span class="grow"></span>
    <span class="tb-btn icon" title="Aide"><i class="fa-solid fa-circle-question"></i></span>
    <span class="tb-btn icon" title="Diaporama"><i class="fa-solid fa-play"></i></span>
    <span class="tb-btn icon" title="Frise"><i class="fa-solid fa-clock-rotate-left"></i></span>
    <span class="tb-btn icon" title="Carte"><i class="fa-solid fa-map-location-dot"></i></span>
    <span class="tb-btn icon" title="Partager"><i class="fa-solid fa-share-nodes"></i></span>
    <span class="tb-btn icon" title="Mode admin"><i class="fa-solid fa-lock"></i></span>
    <span class="tb-btn icon on" title="Mode &eacute;dition"><i class="fa-solid fa-gear"></i></span>
    <span class="tb-btn icon" title="Liens partag&eacute;s"><i class="fa-solid fa-link"></i></span>
    <span class="tb-btn icon" title="Console admin"><i class="fa-solid fa-toolbox"></i></span>
    <span class="tb-btn icon" title="Quitter"><i class="fa-solid fa-right-from-bracket"></i></span>
  </div>

  <div class="cards">
    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-bars"></i></span><h3>Menu</h3></div>
      <p>Affiche / masque l'arbre des dossiers (surtout utile sur t&eacute;l&eacute;phone, o&ugrave; l'arbre est repli&eacute;).</p></div>

    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-arrow-left"></i></span><h3>Retour</h3></div>
      <p>Remonte au dossier parent. Pr&eacute;sent d&egrave;s qu'on est dans un sous-dossier, pratique sur TV o&ugrave; il n'y a pas de bouton &laquo;&nbsp;pr&eacute;c&eacute;dent&nbsp;&raquo;.</p></div>

    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-sitemap"></i><i class="fa-solid fa-arrow-left"></i></span><h3>Arbre g&eacute;n&eacute;alogique</h3></div>
      <p>Albums g&eacute;n&eacute;alogiques uniquement : depuis le dossier d'une personne, revient &agrave; l'arbre.</p></div>

    <div class="card"><div class="top"><span class="badge stars">&#9733;&#9733;<span class="off">&#9733;</span></span><h3>Note minimum</h3></div>
      <p>Cliquer sur l'&eacute;toile <em>N</em> n'affiche que les photos not&eacute;es <em>N</em> ou plus. Cliquer &agrave; nouveau enl&egrave;ve le filtre.</p></div>

    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-filter"></i></span><h3>Filtrer</h3></div>
      <p>Ouvre le panneau de filtres (dates, type de fichier, mots-cl&eacute;s&hellip;). Voir <a href="#filtres">&sect;&nbsp;3</a>.</p></div>

    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-circle-question"></i></span><h3>Aide</h3></div>
      <p>Ouvre cette page dans un <em>nouvel onglet</em>. Toujours disponible ; son infobulle rappelle le num&eacute;ro de version.</p></div>

    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-play"></i></span><h3>Diaporama</h3></div>
      <p>Ouvre le menu du diaporama plein &eacute;cran (4 modes, voir <a href="#diapo">&sect;&nbsp;2</a>).</p></div>

    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-clock-rotate-left"></i></span><h3>Frise (album)</h3></div>
      <p>Frise chronologique de <em>tout l'album</em> : photos et vid&eacute;os rang&eacute;es par date de prise de vue, des plus anciennes aux plus r&eacute;centes. Le filtre en cours s'y applique. Boutons de la frise : voir <a href="#frise">&sect;&nbsp;5</a>.</p></div>

    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-map-location-dot"></i></span><h3>Carte GPS (album)</h3></div>
      <p>Affiche sur une carte toutes les photos g&eacute;olocalis&eacute;es de l'album. Un clic sur un rep&egrave;re montre la vignette ; un clic sur la vignette ouvre la photo (fl&egrave;ches pour passer aux autres, fermer = retour &agrave; la carte).</p></div>

    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-share-nodes"></i></span><h3>Partager (album)</h3></div>
      <p>Sans filtre : copie / partage le lien de la racine de l'album. <em>Avec un filtre actif</em> : partage uniquement les photos affich&eacute;es, via un lien valable 30 jours (voir <a href="#partage">&sect;&nbsp;7</a>).</p></div>

    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-lock"></i></span><h3>Mode admin</h3></div>
      <p>Demande le mot de passe administrateur, puis fait appara&icirc;tre les boutons &Eacute;dition et Console.</p></div>

    <div class="card admin"><div class="top"><span class="badge"><i class="fa-solid fa-gear"></i></span><h3>Mode &eacute;dition</h3></div>
      <p>Active la s&eacute;lection des vignettes et la barre d'administration au-dessus de la grille (voir <a href="#admin">&sect;&nbsp;6</a>).</p></div>

    <div class="card admin"><div class="top"><span class="badge"><i class="fa-solid fa-link"></i></span><h3>Liens partag&eacute;s</h3></div>
      <p>Super-admin : liste des partages de photos filtr&eacute;es en cours, avec <em>Copier le lien</em>, <em>Ouvrir</em> et <em>Supprimer</em> (voir <a href="#partage">&sect;&nbsp;7</a>).</p></div>

    <div class="card admin"><div class="top"><span class="badge"><i class="fa-solid fa-toolbox"></i></span><h3>Console admin</h3></div>
      <p>Ouvre la console de configuration : albums, groupes, mots de passe, options d'affichage.</p></div>

    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-right-from-bracket"></i></span><h3>Quitter</h3></div>
      <p>Ferme r&eacute;ellement la session (d&eacute;connexion). Il ne reste qu'&agrave; fermer l'onglet.</p></div>
  </div>

  <!-- ===================== DIAPORAMA ===================== -->
  <h2 id="diapo">2. Menu du diaporama</h2>
  <p class="h2note">Le bouton <i class="fa-solid fa-play"></i> propose quatre fa&ccedil;ons de faire d&eacute;filer les photos.</p>
  <div class="cards">
    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-clock"></i></span><h3>Ce dossier &mdash; chronologique</h3></div>
      <p>Les photos du dossier courant, dans l'ordre des dates.</p></div>
    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-shuffle"></i></span><h3>Ce dossier &mdash; al&eacute;atoire</h3></div>
      <p>Les photos du dossier courant, m&eacute;lang&eacute;es.</p></div>
    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-tv"></i></span><h3>Tout l'album (TV)</h3></div>
      <p>Toutes les photos de l'album au hasard : id&eacute;al en fond d'&eacute;cran sur la t&eacute;l&eacute;.</p></div>
    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-earth-europe"></i></span><h3>Toute la collection (TV)</h3></div>
      <p>Toutes les photos de tous les albums accessibles, au hasard.</p></div>
  </div>

  <!-- ===================== FILTRES ===================== -->
  <h2 id="filtres">3. Panneau de filtres</h2>
  <p class="h2note">Fen&ecirc;tre flottante, d&eacute;pla&ccedil;able par sa poign&eacute;e <i class="fa-solid fa-grip-lines"></i>. Les filtres se cumulent.</p>
  <div class="cards">
    <div class="card"><div class="top"><span class="badge"><i class="fa-regular fa-calendar"></i></span><h3>Dates</h3></div>
      <p><em>Du</em> / <em>Au</em> : limite aux photos prises dans cet intervalle. Avec la case <em>Filtrer sur la date de mise &agrave; jour</em>, seules les photos modifi&eacute;es apr&egrave;s leur ajout sont montr&eacute;es, et l'intervalle porte sur la date de leur derni&egrave;re modification (pratique pour voir les retouches r&eacute;centes). La case <em>Photos sans date EXIF</em> montre seulement celles qui n'ont pas de date. La case <em>Fichiers sans localisation</em> montre seulement ceux qui n'ont pas de position GPS (pratique avant d'utiliser <em>G&eacute;olocaliser</em>).</p></div>
    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-photo-film"></i></span><h3>Types de fichiers</h3></div>
      <p>Images, GIF anim&eacute;s, vid&eacute;os, documents : d&eacute;cocher pour masquer un type.</p></div>
    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-tags"></i></span><h3>Mots-cl&eacute;s</h3></div>
      <p>Cocher des mots-cl&eacute;s IPTC. <em>OU</em> = au moins un, <em>ET</em> = tous. D&eacute;cocher &laquo;&nbsp;Seulement cet album&nbsp;&raquo; pour chercher dans toute la base.</p></div>
    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-eraser"></i></span><h3>R&eacute;initialiser</h3></div>
      <p>Enl&egrave;ve tous les filtres. Le compteur indique combien de photos restent affich&eacute;es.</p></div>
    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-share-nodes"></i></span><h3>Partager</h3></div>
      <p>Envoie &agrave; quelqu'un <em>uniquement les photos filtr&eacute;es</em> (grille ou frise), sans acc&egrave;s au reste de viewAlbum. Mode d'emploi : <a href="#partage">&sect;&nbsp;7</a>.</p></div>
  </div>

  <!-- ===================== BARRE DU DOSSIER ===================== -->
  <h2 id="dossier">4. Barre d'un dossier</h2>
  <p class="h2note">Au-dessus des vignettes. Les boutons Frise / Carte / Partager n'apparaissent que <em>dans</em> un sous-dossier (jamais &agrave; la racine de l'album, o&ugrave; la barre du haut fait le m&ecirc;me travail).</p>

  <div class="toolbar" role="img" aria-label="Barre du dossier reconstitu&eacute;e">
    <span class="seg"><span class="on">S</span><span>M</span><span>L</span></span>
    <span class="seg"><span>Carr&eacute;</span><span>Pinterest</span><span class="on">Google</span></span>
    <span class="tb-btn"><i class="fa-solid fa-clock-rotate-left"></i>Frise du dossier</span>
    <span class="tb-btn"><i class="fa-solid fa-map-location-dot"></i>Carte du dossier</span>
    <span class="tb-btn"><i class="fa-solid fa-arrow-down-1-9"></i>Plus ancien en t&ecirc;te</span>
    <span class="tb-btn"><i class="fa-solid fa-share-nodes"></i>Partager</span>
  </div>

  <div class="cards">
    <div class="card"><div class="top"><span class="badge"><b>S M L</b></span><h3>Taille des vignettes</h3></div>
      <p>Petites, normales ou grandes. Le choix est m&eacute;moris&eacute; d'une visite &agrave; l'autre.</p></div>

    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-table-cells"></i></span><h3>Disposition</h3></div>
      <p><em>Carr&eacute;</em> : tuiles recadr&eacute;es au carr&eacute;. <em>Pinterest</em> : mosa&iuml;que &agrave; hauteurs variables. <em>Google</em> : lignes de hauteur &eacute;gale. Choix m&eacute;moris&eacute;, prioritaire sur le r&eacute;glage admin.</p></div>

    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-clock-rotate-left"></i></span><h3>Frise du dossier</h3></div>
      <p>Frise chronologique limit&eacute;e &agrave; <em>ce dossier</em> et ses sous-dossiers.</p></div>

    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-map-location-dot"></i></span><h3>Carte du dossier</h3></div>
      <p>Carte GPS limit&eacute;e &agrave; <em>ce dossier</em> et ses sous-dossiers.</p></div>

    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-arrow-down-1-9"></i></span><h3>Ordre de tri</h3></div>
      <p>Bascule entre &laquo;&nbsp;Plus ancien en t&ecirc;te&nbsp;&raquo; et &laquo;&nbsp;Plus r&eacute;cent en t&ecirc;te&nbsp;&raquo; (si l'option est activ&eacute;e pour l'album).</p></div>

    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-share-nodes"></i></span><h3>Partager</h3></div>
      <p>Partage le lien de <em>ce sous-dossier</em> pr&eacute;cis (et non de l'album entier).</p></div>
  </div>

  <!-- ===================== FRISE & CARTE ===================== -->
  <h2 id="frise">5. Dans la frise et la carte</h2>
  <p class="h2note">Boutons propres aux fen&ecirc;tres plein &eacute;cran de la frise chronologique et de la carte.</p>
  <div class="cards">
    <div class="card" style="grid-column:1/-1"><div class="top"><span class="badge"><i class="fa-solid fa-clock-rotate-left"></i></span><h3>La frise, comment &ccedil;a marche</h3></div>
      <ul>
        <li>Les photos <em>et les vid&eacute;os</em> sont class&eacute;es par date de prise de vue : date EXIF pour les photos, date de tournage pour les vid&eacute;os (raccourcis vid&eacute;o compris), &agrave; d&eacute;faut la date contenue dans le nom du fichier.</li>
        <li>Un clic sur une vignette l'ouvre en grand ; les fl&egrave;ches parcourent toute la frise, vid&eacute;os comprises.</li>
        <li>Le <i class="fa-solid fa-filter"></i> filtre (dates, mots-cl&eacute;s, types) s'applique aussi &agrave; la frise.</li>
        <li>Sous la photo agrandie, la frise indique le dossier d'o&ugrave; vient la photo.</li>
      </ul></div>
    <div class="card"><div class="top"><span class="badge"><b>S M</b></span><h3>Frise : taille</h3></div>
      <p>Petites ou normales miniatures dans la frise.</p></div>
    <div class="card"><div class="top"><span class="badge"><i class="fa-regular fa-calendar-days"></i></span><h3>Frise : Mois / Ann&eacute;es</h3></div>
      <p>Regroupe les photos par mois ou par ann&eacute;e.</p></div>
    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-table-cells"></i></span><h3>Frise : disposition</h3></div>
      <p>Carr&eacute; / Pinterest / Google, comme pour la grille d'un dossier.</p></div>
    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-fingerprint"></i></span><h3>Frise : doublons</h3></div>
      <p>N'affiche qu'une seule fois les photos pr&eacute;sentes dans plusieurs dossiers ; la photo agrandie indique le nombre de copies et leurs dossiers. N'appara&icirc;t que s'il y a des doublons.</p></div>
    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-share-nodes"></i></span><h3>Frise : partager</h3></div>
      <p>Sans filtre : partage un lien qui rouvre directement cette frise. <em>Avec un filtre actif</em> : partage uniquement les photos affich&eacute;es dans la frise (voir <a href="#partage">&sect;&nbsp;7</a>).</p></div>
    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-vector-square"></i></span><h3>Carte : s&eacute;lectionner</h3></div>
      <p>Tracer un rectangle sur la carte pour choisir des photos, puis <em>Voir la frise</em> pour les afficher dans la frise.</p></div>
    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-xmark"></i></span><h3>Fermer</h3></div>
      <p>Ferme la frise ou la carte et revient &agrave; la grille.</p></div>
  </div>

  <!-- ===================== ADMINISTRATION ===================== -->
  <h2 id="admin">6. Barre d'administration</h2>
  <p class="h2note">Visible seulement en <em>mode &eacute;dition</em> <i class="fa-solid fa-gear"></i>. Les boutons avec un compteur agissent sur les vignettes s&eacute;lectionn&eacute;es.</p>

  <div class="toolbar" role="img" aria-label="Barre d'administration reconstitu&eacute;e">
    <span class="tb-btn"><i class="fa-solid fa-upload"></i>Uploader</span>
    <span class="tb-btn"><i class="fa-solid fa-film"></i>Raccourci vid&eacute;o</span>
    <span class="tb-btn icon"><i class="fa-solid fa-check-double"></i></span>
    <span class="tb-btn icon"><i class="fa-regular fa-square"></i></span>
    <span class="tb-btn"><i class="fa-solid fa-star"></i>Noter (3)</span>
    <span class="tb-btn"><i class="fa-solid fa-pen-to-square"></i>EXIF (3)</span>
    <span class="tb-btn"><i class="fa-solid fa-folder-tree"></i>D&eacute;placer (3)</span>
    <span class="tb-btn"><i class="fa-solid fa-copy"></i>Copier (3)</span>
    <span class="tb-btn danger"><i class="fa-solid fa-trash"></i>Supprimer (3)</span>
    <span class="grow"></span>
    <span class="tb-btn icon"><i class="fa-solid fa-folder-plus"></i></span>
    <span class="tb-btn icon"><i class="fa-solid fa-arrows-rotate"></i></span>
    <span class="tb-btn icon"><i class="fa-solid fa-location-dot"></i><sup>*</sup></span>
    <span class="tb-btn icon"><i class="fa-solid fa-i-cursor"></i></span>
    <span class="tb-btn icon"><i class="fa-solid fa-file-pen"></i></span>
    <span class="tb-btn icon danger"><i class="fa-solid fa-folder-minus"></i></span>
  </div>

  <div class="cards">
    <div class="card admin"><div class="top"><span class="badge"><i class="fa-solid fa-upload"></i></span><h3>Uploader</h3></div>
      <p>Envoie des photos / vid&eacute;os depuis l'ordinateur ou le t&eacute;l&eacute;phone dans le dossier courant.</p></div>
    <div class="card admin"><div class="top"><span class="badge"><i class="fa-solid fa-film"></i></span><h3>Raccourci vid&eacute;o</h3></div>
      <p>Parcourt le NAS et ajoute un <em>lien</em> vers une vid&eacute;o rang&eacute;e ailleurs, sans la copier (aucune place perdue).</p></div>
    <div class="card admin"><div class="top"><span class="badge"><i class="fa-solid fa-check-double"></i></span><h3>Tout / rien s&eacute;lectionner</h3></div>
      <p>Coche ou d&eacute;coche toutes les vignettes du dossier.</p></div>
    <div class="card admin"><div class="top"><span class="badge"><i class="fa-solid fa-star"></i></span><h3>Noter</h3></div>
      <p>Donne une note (&eacute;toiles) aux photos s&eacute;lectionn&eacute;es.</p></div>
    <div class="card admin"><div class="top"><span class="badge"><i class="fa-solid fa-pen-to-square"></i></span><h3>EXIF</h3></div>
      <p>Modifie la date de prise de vue, le commentaire et les mots-cl&eacute;s IPTC des photos s&eacute;lectionn&eacute;es. Avec <em>Renommer le fichier selon la date</em>, la photo prend le nom <em style="white-space:nowrap">AAAA-MM-JJ HH-MM-SS</em> (ex.&nbsp;<span style="white-space:nowrap">2026-12-08 14-12-12.jpg</span>), quel que soit l'ancien nom&nbsp;; si plusieurs photos ont la m&ecirc;me date, elles re&ccedil;oivent -2, -3&hellip; Pour une photo sans date EXIF (WhatsApp, scan&hellip;), la date n'est &eacute;crite dans le fichier que si exiftool est install&eacute; sur le serveur.</p></div>
    <div class="card admin"><div class="top"><span class="badge"><i class="fa-solid fa-folder-tree"></i></span><h3>D&eacute;placer / Copier</h3></div>
      <p>Range les photos s&eacute;lectionn&eacute;es dans un autre dossier (d&eacute;placement ou copie).</p></div>
    <div class="card admin"><div class="top"><span class="badge"><i class="fa-solid fa-trash"></i></span><h3>Supprimer</h3></div>
      <p>Supprime les photos s&eacute;lectionn&eacute;es (confirmation demand&eacute;e).</p></div>
    <div class="card admin"><div class="top"><span class="badge"><i class="fa-solid fa-location-dot"></i></span><h3>G&eacute;olocaliser</h3></div>
      <p>Place sur la carte les photos s&eacute;lectionn&eacute;es. Celles qui sont d&eacute;j&agrave; localis&eacute;es apparaissent en vignette &agrave; leur position&nbsp;; un clic sur une vignette reprend sa position. Le bouton <i class="fa-solid fa-location-dot"></i><sup>*</sup> &agrave; droite le fait pour <em>tout le dossier</em> d'un coup.</p></div>
    <div class="card admin"><div class="top"><span class="badge"><i class="fa-solid fa-image"></i></span><h3>Couverture</h3></div>
      <p>Choisit la photo s&eacute;lectionn&eacute;e comme image du dossier, en t&eacute;l&eacute;verse une perso <i class="fa-solid fa-cloud-arrow-up"></i>, ou retire la couverture.</p></div>
    <div class="card admin"><div class="top"><span class="badge"><i class="fa-solid fa-folder-plus"></i></span><h3>Nouveau sous-dossier</h3></div>
      <p>Cr&eacute;e un dossier dans le dossier courant.</p></div>
    <div class="card admin"><div class="top"><span class="badge"><i class="fa-solid fa-arrows-rotate"></i></span><h3>R&eacute;indexer</h3></div>
      <p>Force la d&eacute;tection des fichiers ajout&eacute;s ou modifi&eacute;s directement sur le NAS.</p></div>
    <div class="card admin"><div class="top"><span class="badge"><i class="fa-solid fa-i-cursor"></i></span><h3>Renommer</h3></div>
      <p>Renomme le dossier courant.</p></div>
    <div class="card admin"><div class="top"><span class="badge"><i class="fa-solid fa-file-pen"></i></span><h3>&Eacute;diter le texte</h3></div>
      <p>Modifie le texte de pr&eacute;sentation affich&eacute; en t&ecirc;te du dossier.</p></div>
    <div class="card admin"><div class="top"><span class="badge"><i class="fa-solid fa-folder-minus"></i></span><h3>Supprimer le dossier</h3></div>
      <p>Supprime le dossier courant, uniquement s'il est vide.</p></div>
  </div>

  <!-- ===================== PARTAGE FILTRE ===================== -->
  <h2 id="partage">7. Partager des photos filtr&eacute;es</h2>
  <p class="h2note">Pour envoyer &agrave; quelqu'un <em>seulement</em> une s&eacute;lection de photos (une p&eacute;riode, une personne, un &eacute;v&eacute;nement&hellip;), sans lui donner acc&egrave;s au reste de viewAlbum ni au mot de passe.</p>

  <div class="toolbar" role="img" aria-label="Bas du panneau de filtres reconstitu&eacute;">
    <span class="tb-btn"><i class="fa-solid fa-eraser"></i>R&eacute;initialiser</span>
    <span class="tb-btn on"><i class="fa-solid fa-share-nodes"></i>Partager</span>
    <span class="grow"></span>
    <span class="tb-btn">Fermer</span>
  </div>

  <div class="cards">
    <div class="card"><div class="top"><span class="badge"><b>1&nbsp;2&nbsp;3</b></span><h3>Mode d'emploi</h3></div>
      <ol>
        <li>Ouvrir le <i class="fa-solid fa-filter"></i> filtre et choisir ses crit&egrave;res : dates, mots-cl&eacute;s (personnes, lieux&hellip;), types de fichiers. Fonctionne dans un album, dans <em>toute la base</em> (mots-cl&eacute;s) ou dans la frise.</li>
        <li>Cliquer sur <em>Partager</em> en bas du panneau de filtres (ou sur <i class="fa-solid fa-share-nodes"></i> dans la barre du haut ou dans la frise).</li>
        <li>Donner un titre au partage, par exemple &laquo;&nbsp;&Eacute;t&eacute; 2024&nbsp;&raquo;.</li>
        <li>Sur t&eacute;l&eacute;phone : choisir l'application (SMS, WhatsApp, mail&hellip;). Sur ordinateur : le lien est copi&eacute;, il suffit de le coller dans un message.</li>
      </ol></div>

    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-eye"></i></span><h3>Ce que voit le destinataire</h3></div>
      <ul>
        <li>Une page avec le titre et les vignettes des photos et vid&eacute;os partag&eacute;es.</li>
        <li>Un clic ouvre la photo en grand, avec les fl&egrave;ches et la date de prise de vue ; les vid&eacute;os se lisent directement.</li>
        <li>Le bouton <i class="fa-solid fa-download"></i> t&eacute;l&eacute;charge la photo affich&eacute;e.</li>
        <li><em>Rien d'autre</em> : ni les autres albums, ni les autres photos du m&ecirc;me dossier, ni le mot de passe.</li>
      </ul></div>

    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-hourglass-half"></i></span><h3>Dur&eacute;e du lien</h3></div>
      <p>Le lien est valable <em>30 jours</em> (la date limite est affich&eacute;e sur la page). Ensuite, la page indique que le lien a expir&eacute;.</p></div>

    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-camera"></i></span><h3>Une photo du filtre</h3></div>
      <p>Le partage contient les photos affich&eacute;es <em>au moment du partage</em>. Les photos ajout&eacute;es ensuite n'y figurent pas : refaire un partage pour les inclure.</p></div>

    <div class="card"><div class="top"><span class="badge"><i class="fa-solid fa-link"></i></span><h3>Sans filtre</h3></div>
      <p>Sans filtre actif, le bouton <i class="fa-solid fa-share-nodes"></i> de la barre du haut envoie le lien habituel de l'album, <em>avec</em> son mot de passe : &agrave; r&eacute;server &agrave; la famille, qui pourra naviguer dans tous ses albums. Les &eacute;toiles (note minimum) ne comptent pas comme un filtre ; seuls les crit&egrave;res du panneau <i class="fa-solid fa-filter"></i> (dates, mots-cl&eacute;s, types) d&eacute;clenchent un partage filtr&eacute;.</p></div>

    <div class="card admin"><div class="top"><span class="badge"><i class="fa-solid fa-link-slash"></i></span><h3>Retrouver ou supprimer un lien</h3></div>
      <p>Le bouton <i class="fa-solid fa-link"></i> <em>Liens partag&eacute;s</em> de la barre du haut (super-admin) liste les partages en cours : <em>Copier le lien</em> pour le renvoyer, <em>Ouvrir</em> pour le voir comme le destinataire, <em>Supprimer</em> pour le d&eacute;sactiver avant 30 jours.</p>
      <p style="margin-top:6px">Sur le NAS, les partages sont aussi visibles dans <em>cache/shares/</em> sous la forme <em>titre - jusqu'au date - code.json</em>.</p></div>
  </div>

  <div class="tip">
    <b>Bon &agrave; savoir.</b> Les cartes &agrave; liser&eacute; orange concernent l'administration : elles ne sont visibles qu'apr&egrave;s avoir d&eacute;verrouill&eacute; le <i class="fa-solid fa-lock"></i> mode admin. En visite simple, seuls les boutons de consultation apparaissent, selon les options choisies pour l'album.
  </div>

  <footer>viewAlbum v<?=$v?> &mdash; aide mise &agrave; jour le 18/12/2026</footer>

</div>
</body>
</html>
