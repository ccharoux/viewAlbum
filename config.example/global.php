<?php
// viewAlbum - reglages generaux (exemple).
// Copiez ce fichier dans config/global.php puis adaptez-le.
// Encodage : ISO-8859-1 (comme les fichiers ecrits par l'administration).

return array (
  // Mot de passe super-admin (acces a tout + page admin.php).
  // Vous pouvez l'ecrire en clair ici : viewAlbum le remplace
  // automatiquement par sa version chiffree a la premiere connexion.
  'super_admin_pass' => 'changez-moi',

  // Adresse affichee pour vous contacter (facultatif).
  'mail' => '',

  // Extensions traitees comme des videos (lues via ffmpeg).
  'video_ext' => array ( '.MP4', '.MOV', '.MKV', '.AVI', '.MTS', '.3GP' ),

  // Largeurs des miniatures generees (en pixels).
  'thumb_widths' => array ( 240, 400, 600, 1600 ),

  // Taille maximale des photos envoyees par l'interface.
  'upload_max_w' => 1200,
  'upload_max_h' => 1000,

  // Dates de naissance, pour afficher l'age sur les photos.
  // Cle = nom du dossier de la personne dans albums/ (les _ valent des espaces),
  // valeur = date au format AAAA:MM:JJ.
  'birthdays' => array (
    // 'Marie Dupont' => '1990:05:21',
  ),

  // Options d'affichage par defaut (chaque groupe peut les remplacer).
  'default_opts' => array (
    'skin'      => 'dark',      // dark, light, beige, bleu, chocolat, gris, sepia, sepia_dark
    'layout'    => 'masonry',   // masonry, justified, square
    'sort'      => 'ASC',       // ASC ou DESC
    'thumb_max' => 240,
    'show_date' => true,
    'show_age'  => false,
    'exif'      => true,
    'timeline'  => false,
    'map'       => false,
    'filter'    => false,
    'zip'       => false,
  ),
);
