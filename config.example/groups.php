<?php
// viewAlbum - groupes de visiteurs (exemple).
// Copiez ce fichier dans config/groups.php puis adaptez-le.
// Vous pourrez ensuite gerer les groupes depuis admin.php.
//
// Chaque groupe (une famille, des amis...) a son propre mot de passe et ne
// voit que les dossiers de albums/ listes dans 'reps'.
//  - 'user_pass'      : mot de passe du groupe, DIFFERENT pour chaque groupe.
//                       Il est stocke en clair : n'utilisez pas un mot de
//                       passe qui sert ailleurs.
//  - 'reps'           : dossiers visibles, relatifs a albums/ (sous-dossiers inclus).
//                       Un * final autorise tout ce qui commence pareil.
//  - 'reps_interdits' : sous-dossiers a cacher malgre tout.
//  - 'opts'           : options d'affichage propres au groupe (voir
//                       default_opts dans global.php). Vide = valeurs par defaut.

return array (
  'famille_dupont' => array (
    'title'          => 'Famille Dupont',
    'user_pass'      => 'mot-de-passe-dupont',
    'reps'           => array ( 'Famille_Dupont' ),
    'reps_interdits' => array ( 'Famille_Dupont/Prive' ),
    'opts'           => array (),
  ),
  'amis' => array (
    'title'          => 'Les amis',
    'user_pass'      => 'mot-de-passe-amis',
    'reps'           => array ( 'Vacances/2025', 'Vacances/2026' ),
    'reps_interdits' => array (),
    'opts'           => array ( 'skin' => 'light' ),
  ),
);
