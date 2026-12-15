# viewAlbum

Affichez facilement vos photos de famille sur votre propre serveur web.
Chaque groupe (famille, amis...) a son mot de passe et ne voit que ses albums.

## Prérequis

- Un serveur web avec **PHP 7.4 ou plus récent**
- Extensions PHP : **pdo_sqlite**, **gd**, **exif**, **mbstring**
- Facultatif : **ffmpeg** et **ffprobe**, pour lire les vidéos

## Installation

1. Téléchargez le code (bouton **Code → Download ZIP** ou la dernière release)
   et copiez-le dans un dossier de votre serveur web.
2. Créez à côté les dossiers suivants, accessibles en écriture par le serveur :
   - `albums/` : vos photos, rangées en sous-dossiers (un dossier par album) ;
   - `cache/` : miniatures et index, créés automatiquement ;
   - `config/` : la configuration.
3. Copiez les fichiers de `config.example/` dans `config/` :
   - `global.php` et `groups.php` sont **obligatoires** ;
   - `collections.php` est facultatif.
4. Ouvrez `config/global.php` et remplacez `changez-moi` par votre mot de passe
   super-admin. Il sera chiffré automatiquement à la première connexion.
5. Ouvrez `config/groups.php` et décrivez vos groupes : un mot de passe
   différent par groupe, et la liste des dossiers de `albums/` qu'il peut voir.
6. Ouvrez le site dans votre navigateur et connectez-vous avec le mot de passe
   super-admin. La page `admin.php` permet ensuite de gérer les groupes
   et les réglages sans modifier les fichiers à la main.

## Sécurité

- Ne publiez jamais votre dossier `config/` : il contient les mots de passe.
- Les mots de passe des groupes sont stockés en clair dans `config/groups.php` :
  choisissez-en des différents de vos autres mots de passe.
- Empêchez l'accès direct aux dossiers `config/` et `cache/` depuis le web
  (par exemple avec un fichier `.htaccess` contenant `Require all denied`).

## Licence

[MIT](LICENSE)
