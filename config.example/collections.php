<?php
// viewAlbum - collections (exemple, FACULTATIF).
// Une collection donne acces, avec un seul mot de passe, aux albums de
// plusieurs groupes reunis. Sans ce fichier, viewAlbum fonctionne quand meme.
// Copiez-le dans config/collections.php si vous en avez besoin.

return array (
  'toute_la_famille' => array (
    'title'       => 'Toute la famille',
    'description' => 'Les albums de tous les groupes de la famille',
    'user_pass'   => 'mot-de-passe-collection',
    'groups'      => array ( 'famille_dupont', 'amis' ),
  ),
);
