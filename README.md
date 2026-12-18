# viewAlbum

> **English summary** — viewAlbum is a self-hosted PHP web app to share your
> family photos. Each branch of the family gets its own password and only sees
> its own albums, based on a family tree (one folder per person). It supports
> videos (ffmpeg), EXIF/IPTC metadata, people's ages on photos, share links
> and 8 themes.
>
> **The interface is in French only.** Requirements: PHP 7.4+ with pdo_sqlite,
> gd, exif and mbstring (ffmpeg optional). To install, copy the code to your
> web server, put your photos in `albums/` (or set their folder later in
> *Général → Dossier des photos*), then open `admin.php` to choose the
> super-admin password. MIT licensed.

Affichez facilement vos photos de famille sur votre propre serveur web.
Chaque branche de la famille a son mot de passe et ne voit que ses albums.

📖 **[Guide visuel de tous les boutons](https://ccharoux.github.io/viewAlbum/)**
(la même aide que le bouton ❓ de viewAlbum).

[![Aperçu du guide des boutons de viewAlbum](docs/aide-apercu.png)](https://ccharoux.github.io/viewAlbum/)

## Prérequis

- Un serveur web avec **PHP 7.4 ou plus récent**
- Extensions PHP : **pdo_sqlite**, **gd**, **exif**, **mbstring**
- Facultatif : **ffmpeg** et **ffprobe**, pour lire les vidéos

## Installation

1. Téléchargez le code (la dernière release, ou **Code → Download ZIP**)
   et copiez-le dans un dossier `viewAlbum/` de votre serveur web.
2. Le dossier `viewAlbum/` doit être accessible en écriture par le serveur web :
   viewAlbum y crée lui-même `config/` (réglages et mots de passe)
   et `cache/` (miniatures et index).
3. Rangez vos photos (voir « Ranger les photos » ci-dessous), au choix :
   - directement dans un dossier `viewAlbum/albums/` ;
   - ou ailleurs sur le serveur (autre dossier partagé, autre disque) : vous
     indiquerez leur chemin à l'étape suivante.
4. Ouvrez `viewAlbum/admin.php` dans votre navigateur. Au premier lancement,
   viewAlbum crée sa configuration et vous demande de choisir le mot de passe
   **super-admin**. Faites-le aussitôt l'installation terminée : tant qu'il
   n'est pas choisi, la première personne qui ouvre `admin.php` peut le faire.
   Si vos photos ne sont pas dans `viewAlbum/albums/`, ouvrez l'onglet
   **Général** et indiquez leur chemin sur le serveur dans **Dossier des photos**
   (par exemple `/volume1/Photo/ALBUMS` sur un NAS Synology). viewAlbum crée
   alors `albums` comme un lien vers ce dossier.
5. Déclarez ensuite la famille et créez les groupes dans `admin.php`
   (voir « Déclarer la famille » ci-dessous).

## Ranger les photos

Les photos se trouvent dans le dossier `albums/` de viewAlbum, ou dans le
dossier indiqué dans **Général → Dossier des photos**. Les exemples ci-dessous
partent de ce dossier.

### Un dossier par personne

Créez un dossier de famille, puis **un dossier par personne**, tous au même
niveau. Les couples et les enfants ne sont **pas** emboîtés : les liens de
parenté se déclarent ensuite dans l'administration.

```
albums/
└── Famille/
    ├── Louis/              ← couple ancêtre
    ├── Jeanne/             ←
    ├── Paul/               ← leurs enfants, avec leurs conjoints
    ├── Claire/
    ├── Marc/
    ├── Sophie/
    ├── Lucie/              ← petits-enfants
    └── Hugo/
```

Dans le dossier d'une personne, rangez les photos comme vous voulez :
directement, ou dans des sous-dossiers par période ou par thème.

```
albums/Famille/Jeanne/
├── Enfance/
├── Mariage/
├── 1980-1989/
├── 2010/
└── 2011/
```

Astuces :
- les `_` d'un nom de dossier s'affichent comme des espaces (`Jean_Pierre` → « Jean Pierre ») ;
- un préfixe `01:`, `02:`… au début d'un nom fixe l'ordre d'affichage ;
- une photo où apparaissent plusieurs personnes n'est rangée qu'une fois.
  Ajoutez-lui le mot-clé IPTC des autres personnes pour qu'elle apparaisse aussi chez elles.

### Déclarer la famille dans `admin.php`

1. Ouvrez `viewAlbum/admin.php` et connectez-vous en super-admin.
2. Onglet **Généalogie** : pour chaque dossier de personne, indiquez le nom,
   les dates de naissance et de décès, et les relations
   (parents, enfants, conjoints, séparations).
3. Onglet **Paramètres d'albums** : créez un groupe par branche de la famille, avec son
   mot de passe, et cochez **Arbre généalogique**. Dans la liste des personnes,
   cliquez une fois sur chacun des deux membres du **couple ancêtre** de cette
   branche (« tête d'arbre »). Un deuxième clic rend une personne « interdite »,
   un troisième la remet en neutre.

Les membres du groupe voient alors les dossiers du couple ancêtre, de ses
enfants et de leurs conjoints, des petits-enfants, et ainsi de suite.
Ils ne voient pas les ascendants du couple ancêtre.
Les personnes « interdites » sont exclues, avec leur descendance.

## Sécurité

- Ne publiez jamais le dossier `config/` : il contient les mots de passe.
- Les mots de passe des groupes sont stockés en clair dans `config/groups.php` :
  choisissez-en des différents de vos autres mots de passe.
- viewAlbum place un fichier `.htaccess` (`Require all denied`) dans `config/`
  pour en interdire l'accès depuis le web (serveurs Apache). Faites de même pour
  `cache/`, et sur un autre serveur web (nginx...), bloquez ces deux dossiers
  dans sa configuration.

## Licence

[MIT](LICENSE)
