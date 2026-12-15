<?php
// bootstrap.php - viewAlbum 2026
// Loads config (UTF-8 PHP files), resolves auth, exposes helpers.
// PHP 7.4+ compatible.

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Never inject PHP notices/warnings into JSON responses (they break json_decode
// on the JS side). They still go to the PHP error log.
@ini_set('display_errors', '0');
@ini_set('log_errors', '1');

// Locale UTF-8 pour LC_CTYPE uniquement : sous la locale "C" (defaut PHP-FPM
// Synology), escapeshellarg() SUPPRIME les caracteres accentues -> ffmpeg /
// ffprobe / exiftool recoivent un chemin faux ("Vidéos" -> "Vidos") et
// echouent (pas de miniature ni de duree). LC_CTYPE seul pour ne pas changer
// le format des nombres (LC_NUMERIC).
setlocale(LC_CTYPE, 'C.UTF-8', 'en_US.UTF-8', 'fr_FR.UTF-8');

// ---------------------------------------------------------------------------
// Config loading
// ---------------------------------------------------------------------------

$BASE_DIR = __DIR__;

// Numero de version (variable $VA_VERSION), voir version.php.
require_once __DIR__ . '/version.php';
$ALBUMS_DIR = $BASE_DIR . '/albums';

// Index SQLite (cache/index.sqlite) - remplace les anciens caches PHP fichier
// pour les gros albums (30k+ photos). Voir db.php pour le schema et l'API.
require_once __DIR__ . '/db.php';

// Premier lancement : global.php et groups.php sont crees automatiquement
// (reglages par defaut, aucun groupe, pas encore de mot de passe super-admin).
// admin.php demande alors de choisir ce mot de passe (voir super_pass_missing).
$_global = load_config('global', default_global_config(), true);
$_groups = load_config('groups', [], true);
$_collections = load_config('collections', []);
$_notes  = load_config('notes', []);
// Couvertures : map dir -> filename (relatif au dir). Permet de designer
// n'importe quelle photo comme couverture sans devoir la renommer en
// <base>.JPG. Survit aux reindexations grace a la persistence en config.
$_covers = load_config('covers', []);
$_covers_dirty = false;
$_notes_dirty = false;
// Genealogie : map des personnes (key = chemin de dossier dans albums/) et
// relations (liste plate). Voir geneal_*() pour l'API metier.
$_geneal = load_config('genealogy', ['persons' => [], 'relations' => [], 'keywords' => []]);
$_geneal_dirty = false;

// $create = true : si le fichier manque, il est cree avec $default.
function load_config($name, $default = null, $create = false) {
    global $BASE_DIR;
    $f = "$BASE_DIR/config/$name.php";
    if (!is_file($f)) {
        if ($create && $default !== null) {
            ensure_config_dir();
            if (!write_php_config($f, $default)) {
                bail_html("Impossible de creer config/$name.php : le dossier config/ "
                        . "doit etre accessible en ecriture par le serveur web.");
            }
            return $default;
        }
        if ($default !== null) return $default;
        bail_html("Missing config/$name.php.");
    }
    $data = require $f;
    return is_array($data) ? $data : ($default !== null ? $default : []);
}

// Reglages generaux d'une installation neuve (modifiables ensuite dans
// admin.php, onglet General). Mot de passe super-admin vide = premier
// lancement : admin.php le fait choisir.
function default_global_config() {
    return [
        'super_admin_pass' => '',
        'mail'             => '',
        'video_ext'        => ['.MP4', '.MOV', '.M4V', '.AVI', '.MKV', '.MTS', '.3GP'],
        'thumb_widths'     => [240, 400, 600, 1600],
        'default_opts'     => [],
        'birthdays'        => [],
        'upload_max_w'     => 1200,
        'upload_max_h'     => 1000,
    ];
}

// Cree config/ si besoin, avec un .htaccess qui en interdit l'acces depuis
// le web (le dossier contient les mots de passe).
function ensure_config_dir() {
    global $BASE_DIR;
    $dir = "$BASE_DIR/config";
    if (!is_dir($dir) && !@mkdir($dir, 0777, true)) {
        bail_html("Impossible de creer le dossier config/ : le dossier de viewAlbum "
                . "doit etre accessible en ecriture par le serveur web.");
    }
    if (!is_file("$dir/.htaccess")) {
        @file_put_contents("$dir/.htaccess", "Require all denied\n");
    }
}

// Vrai tant qu'aucun mot de passe super-admin n'a ete choisi (installation neuve).
function super_pass_missing() {
    global $_global;
    return (string)($_global['super_admin_pass'] ?? '') === '';
}

function bail_html($msg) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
    echo $msg;
    exit;
}

// ---------------------------------------------------------------------------
// Auth
// ---------------------------------------------------------------------------
//
// Resolution order for password $pass:
//   1. Matches global super_admin_pass     -> super-admin (all groups, admin)
//   2. Matches a group's admin_pass        -> that group, admin
//   3. Matches a group's user_pass         -> that group, viewer
//
// Globals set:
//   $_gr         = group key (or '_super' for super-admin), '' if unauth
//   $_admin      = bool, true if admin in that group
//   $_super      = bool, true if super-admin (all groups + admin UI)

$_gr    = '';
$_admin = false;
$_super = false;
$_collection_key = '';  // si auth via une collection, sa cle ; sinon ''

// Mot de passe super-admin : stocke hache (password_hash) dans global.php.
// Un ancien mot de passe en clair est encore accepte, puis remplace par son
// hash au premier login reussi.
function super_pass_ok($pass) {
    global $_global, $BASE_DIR;
    $stored = (string)($_global['super_admin_pass'] ?? '');
    $pass = (string)$pass;
    if ($pass === '' || $stored === '') return false;
    if (password_get_info($stored)['algo']) return password_verify($pass, $stored);
    if (!hash_equals($stored, $pass)) return false;
    $_global['super_admin_pass'] = password_hash($pass, PASSWORD_DEFAULT);
    write_php_config("$BASE_DIR/config/global.php", $_global);
    return true;
}

// Mot de passe saisi (formulaire POST ou ?p=...). Le pass super n'est jamais
// garde en session ni dans l'URL : on retient seulement $_SESSION['super'].
$fresh = (string)($_POST['p'] ?? $_GET['p'] ?? '');
$pass  = (string)($_SESSION['p'] ?? '');
if ($fresh !== '' && $fresh !== $pass) {
    if (super_pass_ok($fresh)) {
        $_SESSION['super'] = true;
        $_SESSION['p'] = $pass = '';
        // Re-entree avec le vrai pass super : sort du mode "test viewer".
        unset($_SESSION['test_mode']);
    } else {
        unset($_SESSION['super']);
        $_SESSION['p'] = $pass = $fresh;
    }
}

// Pages HTML : on retire le mot de passe de l'URL apres un login super, et on
// redirige apres un POST du viewer (pas de re-soumission, lien ?p= pour les
// groupes). Un echec sur admin.php n'est pas redirige : le pass tape ne doit
// pas finir dans l'URL.
if ($fresh !== '') {
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if ((!empty($_SESSION['super']) && in_array($script, ['index.php', 'admin.php'], true))
        || (isset($_POST['p']) && $script === 'index.php')) {
        $q = $_GET;
        unset($q['p']);
        if (empty($_SESSION['super'])) $q['p'] = $pass;
        $url = strtok((string)$_SERVER['REQUEST_URI'], '?') . ($q ? '?' . http_build_query($q) : '');
        header('Location: ' . $url, true, 303);
        exit;
    }
}

if (!empty($_SESSION['super']) || $pass !== '') {
    if (!empty($_SESSION['super'])) {
        $_gr = '_super';
        $_admin = true;
        $_super = true;
        $_SESSION['ever_super'] = true;  // remember for the rest of this session
    } else {
        foreach ($_groups as $key => $G) {
            if ($pass === ($G['user_pass'] ?? null)) {
                $_gr = $key; break;
            }
        }
        // Pas de groupe ? Essaie une collection. Une collection cree un groupe
        // virtuel "_collection_<key>" avec l'union des reps de ses groupes
        // membres - permet a verif_droits / db_group_path_clause de fonctionner
        // sans changement.
        if ($_gr === '') {
            foreach ($_collections as $ckey => $C) {
                if ($pass !== ($C['user_pass'] ?? null)) continue;
                $_collection_key = $ckey;
                $allReps = [];
                $allInter = [];
                foreach ((array)($C['groups'] ?? []) as $gk) {
                    $G = $_groups[$gk] ?? null;
                    if (!$G) continue;
                    foreach ((array)($G['reps'] ?? []) as $r) $allReps[] = $r;
                    foreach ((array)($G['reps_interdits'] ?? []) as $r) $allInter[] = $r;
                }
                $virtKey = '_collection_' . $ckey;
                $_groups[$virtKey] = [
                    'title'          => $C['title'] ?? $ckey,
                    'user_pass'      => $pass,
                    'reps'           => array_values(array_unique($allReps)),
                    'reps_interdits' => array_values(array_unique($allInter)),
                    'opts'           => [],
                ];
                $_gr = $virtKey;
                break;
            }
        }
    }
}

// Admin elevation via session :
//   - admin_unlocked[group] = true : auth_admin a reussi pour ce groupe
//     specifique (compat retroactive)
//   - ever_super = true : l'utilisateur a saisi le mot de passe super-admin
//     une fois dans la session (via auth_admin ou via ?p=super_pass).
//     Ce flag traverse les changements de groupe : on est admin de TOUS les
//     albums accessibles.
if (!$_admin && $_gr !== '' && $_gr !== '_super'
    && (!empty($_SESSION['admin_unlocked'][$_gr]) || !empty($_SESSION['ever_super']))) {
    $_admin = true;
}

// Lien de partage (share.php?s=<jeton>) : un invite sans mot de passe peut
// recuperer les miniatures / videos d'un partage, et UNIQUEMENT les fichiers
// listes dans ce partage. Limite aux scripts qui servent un fichier unique
// (?f=...) : api.php, index.php etc. restent fermes. On cree un groupe virtuel
// limite au dossier du fichier demande, ce qui fait passer require_auth() et
// verif_droits() dans thumb.php / media.php / transcode.php / download.php
// sans les modifier. Le mot de passe n'est jamais mis en session.
// Aussi pour une session connectee (lien ouvert par son auteur, ou par un
// membre d'un autre groupe) : un partage peut contenir des photos hors du
// groupe de la session ("toute la base"). Le groupe virtuel ne vaut que pour
// cette requete de fichier ; la session n'est pas modifiee.
$_share = null;
if (isset($_GET['s'], $_GET['f'])
    && in_array(basename((string)($_SERVER['SCRIPT_NAME'] ?? '')),
                ['thumb.php', 'media.php', 'transcode.php', 'download.php'], true)) {
    $S  = share_load((string)$_GET['s']);
    $sf = (string)$_GET['f'];
    if ($S && in_array($sf, array_column($S['items'], 'f'), true)) {
        $_share = $S;
        $_groups['_share'] = [
            'title'          => $S['title'] ?? '',
            'reps'           => [preg_replace('#^albums/#', '', dirname($sf))],
            'reps_interdits' => [],
            'opts'           => [],
        ];
        $_gr = '_share';
    }
}

function share_dir() {
    global $BASE_DIR;
    return "$BASE_DIR/cache/shares";
}

// Duree de validite d'un lien de partage.
const SHARE_TTL = 30 * 86400;

// Infos qu'un visiteur du partage peut voir sur chaque photo : celles que
// le groupe createur affiche dans son info-bulle (memes replis que
// action_info). Figees dans le partage a sa creation (cle 'opts').
// $o = opts du groupe fusionnees avec default_opts.
function share_view_opts(array $o) {
    return [
        'tt_date' => (bool)($o['tt_date'] ?? $o['show_date'] ?? true),
        'tt_age'  => (bool)($o['tt_age']  ?? $o['show_age']  ?? true),
        'tt_iptc' => (bool)($o['tt_iptc'] ?? false),
        'map'     => (bool)($o['map']     ?? false),
    ];
}

// Fichier d'un partage. Nom lisible dans cache/shares :
// "<titre> - jusqu'au AAAA-MM-JJ - <jeton>.json" (ancien format : "<jeton>.json").
// On le retrouve par le jeton en fin de nom.
function share_file($token) {
    $dir = share_dir();
    foreach ((@scandir($dir) ?: []) as $name) {
        if ($name === "$token.json" || substr($name, -strlen(" - $token.json")) === " - $token.json") {
            return "$dir/$name";
        }
    }
    return null;
}

// Nom de fichier lisible pour un nouveau partage (titre nettoye des
// caracteres interdits sous Windows, tronque a 60 caracteres).
function share_filename($token, $title, $expires) {
    $t = preg_replace('#[\\/:*?"<>|\x00-\x1F]+#u', ' ', (string)$title);
    $t = trim(preg_replace('/\s+/u', ' ', (string)$t), ' .');
    $t = preg_replace('/^(.{0,60}).*$/us', '$1', $t);
    $t = rtrim((string)$t, ' .');
    if ($t === '') $t = 'Partage';
    return "$t - jusqu'au " . date('Y-m-d', $expires) . " - $token.json";
}

// Charge un partage par son jeton (24 caracteres hexa). null si invalide.
function share_load($token) {
    if (!preg_match('/^[a-f0-9]{24}$/', (string)$token)) return null;
    $f = share_file($token);
    if ($f === null) return null;
    $S = @json_decode((string)@file_get_contents($f), true);
    if (!is_array($S) || !is_array($S['items'] ?? null)) return null;
    // Lien expire (30 jours) : on supprime le fichier au passage.
    if ((int)($S['expires'] ?? 0) < time()) { @unlink($f); return null; }
    return $S;
}

function require_auth() {
    global $_gr;
    if ($_gr === '') api_error('unauthorized', 401);
}

function require_super() {
    global $_super;
    if (!$_super && empty($_SESSION['ever_super'])) {
        api_error('super-admin required', 403);
    }
}

// ---------------------------------------------------------------------------
// Current group accessors (returns merged opts with default fallback)
// ---------------------------------------------------------------------------

function current_group() {
    global $_gr, $_groups, $_super;
    if ($_super) {
        // synthetic group: full access
        return [
            'title'          => 'Super-admin',
            'reps'           => ['*'],
            'reps_interdits' => [],
            'opts'           => [],
        ];
    }
    return $_groups[$_gr] ?? null;
}

function get_opt($key, $default = null) {
    global $_global;
    $G = current_group();
    if ($G && isset($G['opts'][$key])) return $G['opts'][$key];
    if (isset($_global['default_opts'][$key])) return $_global['default_opts'][$key];
    return $default;
}

// ---------------------------------------------------------------------------
// Path helpers
// ---------------------------------------------------------------------------

// Strip "NN:" ordering prefixes (used by directories on disk to enforce sort).
function strip_order($s) {
    return preg_replace('#[0-9]+:#', '', (string)$s);
}

// Display-friendly basename (no order prefix, underscores -> spaces).
function display_name($f) {
    $f = preg_replace('#^[0-9]+:#', '', (string)$f);
    return str_replace('_', ' ', $f);
}

// Validate a user-supplied path and return canonicalized form, or null.
// All accepted paths must live under albums/.
// Generate a single cached thumbnail for $src at width $maxW. Honors EXIF
// orientation so portraits don't end up sideways.
function generate_thumb($src, $dst, $maxW) {
    if (!function_exists('imagecreatetruecolor')) return false;
    $info = @getimagesize($src);
    if (!$info) return false;
    list($w, $h, $type) = $info;

    switch ($type) {
        case IMAGETYPE_JPEG: $im = @imagecreatefromjpeg($src); break;
        case IMAGETYPE_PNG:  $im = @imagecreatefrompng($src);  break;
        case IMAGETYPE_GIF:  $im = @imagecreatefromgif($src);  break;
        case IMAGETYPE_WEBP: $im = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($src) : false; break;
        default:             return false;
    }
    if (!$im) return false;

    $orient = exif_orientation($src);
    if ($orient) {
        switch ($orient) {
            case 3: $im = imagerotate($im, 180, 0); break;
            case 6: $im = imagerotate($im, -90, 0); list($w,$h) = [$h,$w]; break;
            case 8: $im = imagerotate($im,  90, 0); list($w,$h) = [$h,$w]; break;
        }
    }

    if ($w <= $maxW) {
        $newW = $w; $newH = $h;
    } else {
        $newW = $maxW;
        $newH = (int)round($h * $maxW / $w);
    }

    $thumb = imagecreatetruecolor($newW, $newH);
    imagecopyresampled($thumb, $im, 0, 0, 0, 0, $newW, $newH, $w, $h);

    // Renforcement de nettete (unsharp doux) apres reduction : compense le flou
    // du reechantillonnage GD et donne le rendu "croustillant" facon ACDSee.
    // Uniquement en cas de reduction reelle (pas d'interet a nettoyer un 1:1).
    // Noyau a somme = 1 (1.6 - 4*0.15) => luminosite globale preservee.
    if ($newW < $w && function_exists('imageconvolution')) {
        @imageconvolution($thumb, [
            [ 0.0, -0.15,  0.0],
            [-0.15,  1.6, -0.15],
            [ 0.0, -0.15,  0.0],
        ], 1.0, 0.0);
    }

    $tmp = $dst . '.tmp.' . getmypid();
    // Qualité 88 : compromis taille/netteté ; les petites miniatures (120 px
    // sur écrans rétina) sont sensibles aux artefacts de compression.
    $ok  = imagejpeg($thumb, $tmp, 88);
    imagedestroy($im);
    imagedestroy($thumb);

    if ($ok) {
        @rename($tmp, $dst);
        @chmod($dst, 0666);
    } else {
        @unlink($tmp);
    }
    return $ok;
}

// Pre-generate the 3 cached thumbnails for $file, so the first viewer hit
// doesn't pay the GD resize cost. Called right after upload.
function pre_generate_thumbs($file) {
    if (!is_file($file)) return;
    $rp = @realpath($file);
    if (!$rp) return;
    $cacheDir = __DIR__ . '/cache/thumbs';
    if (!is_dir($cacheDir)) @mkdir($cacheDir, 0777, true);
    $name = basename($file);
    $isImg = is_image($name);
    $isVid = is_video($name);
    // Tailles : images 4 (120/240/600/1600), videos 3 (pas de 1600, pas de
    // lightbox PhotoSwipe pour les videos).
    $sizes = $isVid ? [120, 240, 600] : [120, 240, 400, 600, 1600];
    // Determine la largeur d'affichage source pour skipper les buckets >= source
    // (pas de gain a creer un thumb plus grand que l'original).
    $dispW = null;
    if ($isImg) {
        $sz = @getimagesize($file);
        if ($sz) {
            $orient = function_exists('exif_orientation') ? exif_orientation($file) : 1;
            $dispW = ($orient >= 5 && $orient <= 8) ? (int)$sz[1] : (int)$sz[0];
        }
    }
    foreach ($sizes as $w) {
        // Skip si bucket >= source : thumb.php sert l'original directement.
        if ($dispW !== null && $w >= $dispW) continue;
        $key = md5($rp . '|' . $w);
        $dst = "$cacheDir/$key.jpg";
        if (is_file($dst)) continue;
        if ($isImg)      generate_thumb($file, $dst, $w);
        else if ($isVid) generate_video_thumb($file, $dst, $w);
    }
}

// ---------------------------------------------------------------------------
// ffmpeg : miniatures de videos (extraction d'une frame)
// ---------------------------------------------------------------------------

// Localise le binaire ffmpeg. Priorise les paquets Synocommunity (versions
// recentes), retombe sur le ffmpeg stock du DSM en repli.
function find_ffmpeg() {
    static $path = null;
    if ($path !== null) return $path ?: null;
    $candidates = [
        '/var/packages/ffmpeg7/target/bin/ffmpeg',
        '/var/packages/ffmpeg5/target/bin/ffmpeg',
        '/var/packages/ffmpeg4/target/bin/ffmpeg',
        '/usr/local/bin/ffmpeg',
        '/bin/ffmpeg',
        '/usr/bin/ffmpeg',
    ];
    foreach ($candidates as $c) {
        if (is_executable($c)) { $path = $c; return $c; }
    }
    if (function_exists('shell_exec')) {
        $w = trim((string)@shell_exec('which ffmpeg 2>/dev/null'));
        if ($w !== '' && is_executable($w)) { $path = $w; return $w; }
    }
    $path = false;
    return null;
}

// Equivalent pour ffprobe (toujours installe avec ffmpeg).
function find_ffprobe() {
    static $path = null;
    if ($path !== null) return $path ?: null;
    $candidates = [
        '/var/packages/ffmpeg7/target/bin/ffprobe',
        '/var/packages/ffmpeg5/target/bin/ffprobe',
        '/var/packages/ffmpeg4/target/bin/ffprobe',
        '/usr/local/bin/ffprobe',
        '/bin/ffprobe',
        '/usr/bin/ffprobe',
    ];
    foreach ($candidates as $c) {
        if (is_executable($c)) { $path = $c; return $c; }
    }
    if (function_exists('shell_exec')) {
        $w = trim((string)@shell_exec('which ffprobe 2>/dev/null'));
        if ($w !== '' && is_executable($w)) { $path = $w; return $w; }
    }
    $path = false;
    return null;
}

// Localise le binaire exiftool. PHP ne sait pas ecrire l'EXIF nativement ; on
// shell-execute exiftool (comme ffmpeg). Priorise Synocommunity/Entware, puis
// un chemin explicite en config, puis "which".
function find_exiftool() {
    static $path = null;
    if ($path !== null) return $path ?: null;
    // Override explicite via config admin (option 'exiftool_path').
    if (function_exists('get_opt')) {
        $cfg = trim((string)get_opt('exiftool_path', ''));
        if ($cfg !== '' && is_executable($cfg)) { $path = $cfg; return $cfg; }
    }
    $candidates = [
        '/var/packages/exiftool/target/bin/exiftool',
        '/opt/bin/exiftool',            // Entware
        '/usr/local/bin/exiftool',
        '/bin/exiftool',
        '/usr/bin/exiftool',
    ];
    foreach ($candidates as $c) {
        if (is_executable($c)) { $path = $c; return $c; }
    }
    if (function_exists('shell_exec')) {
        $w = trim((string)@shell_exec('which exiftool 2>/dev/null'));
        if ($w !== '' && is_executable($w)) { $path = $w; return $w; }
    }
    $path = false;
    return null;
}

// Ecrit les 3 dates EXIF (DateTimeOriginal, CreateDate/DateTimeDigitized,
// IFD0 DateTime) d'une JPEG. $exifDate au format "YYYY:MM:DD HH:MM:SS" ; passer
// '' pour EFFACER. Strategie :
//   1. Voie NATIVE (PHP pur, aucune dependance) : remplace la valeur des tags
//      date existants SUR PLACE. C'est le cas courant et ca marche partout.
//   2. Repli exiftool : seulement pour CREER des tags absents ou pour EFFACER
//      (necessite Perl + exiftool cote serveur ; sinon renvoie false).
function exif_set_all_dates($file, $exifDate) {
    if ($exifDate !== '' && exif_set_all_dates_native($file, $exifDate)) {
        return true;
    }
    // Repli exiftool (creation de tags absents / effacement).
    $ff = find_exiftool();
    if (!$ff) return false;
    if (!is_file($file)) return false;
    $rp = @realpath($file) ?: $file;
    $cmd = escapeshellarg($ff)
         . ' -overwrite_original -q -m '
         . escapeshellarg('-AllDates=' . $exifDate) . ' '
         . escapeshellarg($rp);
    if (function_exists('exec')) {
        $out = []; $ret = 1;
        @exec($cmd . ' 2>&1', $out, $ret);
        clearstatcache(true, $file);
        return $ret === 0;
    }
    @shell_exec($cmd . ' 2>/dev/null');
    clearstatcache(true, $file);
    return true;
}

// Reecriture NATIVE des dates EXIF, sans exiftool ni Perl. Les tags date EXIF
// (DateTimeOriginal 0x9003, DateTimeDigitized 0x9004, IFD0 DateTime 0x0132)
// sont des chaines ASCII de longueur FIXE : 19 caracteres "YYYY:MM:DD HH:MM:SS"
// + un NUL de fin. Quand ces tags existent deja, on remplace leur valeur SUR
// PLACE dans le segment APP1/Exif : meme longueur => aucun offset TIFF ne bouge.
// Renvoie true si au moins un tag a ete reecrit (ou etait deja bon), false si
// aucun tag date exploitable n'est present ou si le fichier n'est pas lisible.
function exif_set_all_dates_native($file, $exifDate) {
    if (!is_file($file)) return false;
    if (!preg_match('/^\d{4}:\d{2}:\d{2} \d{2}:\d{2}:\d{2}$/', $exifDate)) return false;
    if (!function_exists('exif_read_data')) return false;

    // Valeurs actuelles des 3 tags -> on saura quoi remplacer.
    $e = @exif_read_data($file, 0, true);
    if (!is_array($e)) return false;
    $olds = [];
    foreach ([
        $e['EXIF']['DateTimeOriginal']  ?? null,
        $e['EXIF']['DateTimeDigitized'] ?? null,
        $e['IFD0']['DateTime']          ?? null,
    ] as $v) {
        $v = is_string($v) ? trim($v) : '';
        if (preg_match('/^\d{4}:\d{2}:\d{2} \d{2}:\d{2}:\d{2}$/', $v)) $olds[$v] = true;
    }
    if (!$olds) return false;         // aucun tag date present -> voie native impossible
    unset($olds[$exifDate]);          // celui deja a la bonne valeur : rien a faire
    if (!$olds) return true;          // tout etait deja bon

    $data = @file_get_contents($file);
    if ($data === false || strlen($data) < 4) return false;
    if (substr($data, 0, 2) !== "\xFF\xD8") return false;   // pas un JPEG

    // Borne les remplacements au SEUL segment APP1 Exif (evite XMP, donnees image).
    list($segStart, $segLen) = jpeg_find_exif_app1($data);
    if ($segStart < 0) return false;
    $seg = substr($data, $segStart, $segLen);

    $changed = false;
    foreach (array_keys($olds) as $old) {
        // 19 caracteres remplaces par 19 : longueur conservee, NUL de fin intact.
        $seg = str_replace($old, $exifDate, $seg, $cnt);
        if ($cnt > 0) $changed = true;
    }
    if (!$changed) return false;

    $data = substr_replace($data, $seg, $segStart, $segLen);

    $tmp = $file . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, $data) === false) return false;
    if (!@rename($tmp, $file)) { @unlink($tmp); return false; }
    @chmod($file, 0666);
    clearstatcache(true, $file);
    return true;
}

// Localise le segment APP1 "Exif" d'un JPEG. Renvoie [offset, longueur_totale]
// (offset sur le FF E1, longueur = marqueur + payload), ou [-1, 0] si absent.
function jpeg_find_exif_app1($data) {
    $len = strlen($data);
    $i = 2;   // saute SOI (FF D8)
    while ($i + 4 <= $len) {
        if ($data[$i] !== "\xFF") break;
        $marker = ord($data[$i + 1]);
        if ($marker === 0xD8 || $marker === 0xD9) break;   // SOI/EOI : rien a faire ici
        $segLen = (ord($data[$i + 2]) << 8) | ord($data[$i + 3]);  // inclut ces 2 octets
        if ($segLen < 2) break;
        $total = 2 + $segLen;                              // FF marker + (len + payload)
        if ($i + $total > $len) break;
        if ($marker === 0xE1) {
            $payload = substr($data, $i + 4, $segLen - 2);
            if (strncmp($payload, "Exif\x00\x00", 6) === 0) return [$i, $total];
        }
        if ($marker === 0xDA) break;                       // SOS : debut donnees image
        $i += $total;
    }
    return [-1, 0];
}

// Ecrit (ou remplace) le tag EXIF UserComment (0x9286) d'un JPEG en PHP pur,
// sans exiftool ni Perl. Contrairement aux dates (longueur FIXE, str_replace en
// place), UserComment est de longueur VARIABLE : on ne peut pas remplacer sur
// place. Strategie sans casser les offsets TIFF : on RELOCALISE la sous-IFD Exif
// a la FIN du bloc TIFF, en y remettant toutes ses entrees existantes + la notre
// (UserComment), puis on ne reecrit qu'UN champ (le pointeur ExifIFD 0x8769 dans
// IFD0). Les offsets TIFF etant relatifs au debut du TIFF et on n'AJOUTE qu'a la
// fin, aucun offset existant ne bouge (dates, IPTC APP13, GPS... intacts). $text
// = texte deja nettoye (prefixe "ASCII" + octets bruts, comme le lit exif_data).
// Renvoie true si ok, false si structure non exploitable (pas d'APP1/sous-IFD).
function exif_set_user_comment_native($file, $text) {
    if (!is_file($file)) return false;
    $data = @file_get_contents($file);
    if ($data === false || substr($data, 0, 2) !== "\xFF\xD8") return false;

    list($segStart, $segTotal) = jpeg_find_exif_app1($data);
    if ($segStart < 0) return false;             // pas d'APP1 Exif -> repli
    $tiffStart = $segStart + 4 + 6;              // FFE1 + len(2) + "Exif\0\0"(6)
    $tiff = substr($data, $tiffStart, $segTotal - 4 - 6);
    if (strlen($tiff) < 8) return false;

    $bo = substr($tiff, 0, 2);
    if ($bo === 'II') $le = true; elseif ($bo === 'MM') $le = false; else return false;
    $u16 = function($off) use (&$tiff, $le) { $b = substr($tiff,$off,2); return $le ? (ord($b[0])|(ord($b[1])<<8)) : ((ord($b[0])<<8)|ord($b[1])); };
    $u32 = function($off) use (&$tiff, $le) { $b = substr($tiff,$off,4); return $le ? (ord($b[0])|(ord($b[1])<<8)|(ord($b[2])<<16)|(ord($b[3])<<24)) : ((ord($b[0])<<24)|(ord($b[1])<<16)|(ord($b[2])<<8)|ord($b[3])); };
    $p16 = function($v) use ($le) { $v&=0xFFFF; return $le ? chr($v&0xFF).chr(($v>>8)&0xFF) : chr(($v>>8)&0xFF).chr($v&0xFF); };
    $p32 = function($v) use ($le) { $v&=0xFFFFFFFF; return $le ? chr($v&0xFF).chr(($v>>8)&0xFF).chr(($v>>16)&0xFF).chr(($v>>24)&0xFF) : chr(($v>>24)&0xFF).chr(($v>>16)&0xFF).chr(($v>>8)&0xFF).chr($v&0xFF); };

    if ($u16(2) !== 0x2A) return false;          // magic TIFF (0x002A)
    $ifd0 = $u32(4);
    if ($ifd0 <= 0 || $ifd0 + 2 > strlen($tiff)) return false;

    // Trouver le pointeur ExifIFD (0x8769) dans IFD0.
    $n0 = $u16($ifd0);
    $exifPtrPos = -1; $exifIfd = -1;
    for ($k = 0; $k < $n0; $k++) {
        $ep = $ifd0 + 2 + $k*12;
        if ($ep + 12 > strlen($tiff)) return false;
        if ($u16($ep) === 0x8769) { $exifPtrPos = $ep + 8; $exifIfd = $u32($ep + 8); break; }
    }
    if ($exifIfd < 0 || $exifIfd + 2 > strlen($tiff)) return false;

    // Lire les entrees de la sous-IFD Exif (12o chacune), en retirant l'ancien
    // UserComment (on remettra le notre). Les autres entrees sont copiees telles
    // quelles : leurs eventuels offsets pointent vers des donnees qui NE bougent
    // pas (on n'ajoute qu'a la fin), donc restent valides.
    $ne = $u16($exifIfd);
    $entries = [];
    for ($k = 0; $k < $ne; $k++) {
        $ep = $exifIfd + 2 + $k*12;
        if ($ep + 12 > strlen($tiff)) return false;
        $tag = $u16($ep);
        if ($tag === 0x9286) continue;
        $entries[$tag] = substr($tiff, $ep, 12);
    }
    $nextOff = $exifIfd + 2 + $ne*12;
    $nextIfd = ($nextOff + 4 <= strlen($tiff)) ? $u32($nextOff) : 0;

    // Valeur UserComment : prefixe de jeu de caracteres (8o) + texte. On garde le
    // prefixe "ASCII" et les octets bruts UTF-8 : exif_data() strip "ASCII" et les
    // octets de controle, ce qui restitue exactement le texte (accents compris).
    $val = "ASCII\x00\x00\x00" . $text;   // type 7 = UNDEFINED
    $count = strlen($val);

    // Nouvelle sous-IFD relocalisee a la fin du TIFF (offset relatif au TIFF).
    $newIfdOff = strlen($tiff);
    if ($newIfdOff & 1) { $tiff .= "\x00"; $newIfdOff++; }   // alignement pair
    $numEntries = count($entries) + 1;
    $tableSize  = 2 + $numEntries*12 + 4;
    $valOff     = $newIfdOff + $tableSize;   // la valeur (>4o) vit apres la table

    $entries[0x9286] = $p16(0x9286) . $p16(7) . $p32($count) . $p32($valOff);
    ksort($entries);   // tags en ordre croissant (exige par TIFF)

    $table = $p16($numEntries);
    foreach ($entries as $e) $table .= $e;
    $table .= $p32($nextIfd);

    $tiff .= $table . $val;
    if (strlen($val) & 1) $tiff .= "\x00";   // padding pair (recommande TIFF)

    // Repointer ExifIFD (0x8769) vers la sous-IFD relocalisee (1 seul champ 4o).
    $tiff = substr_replace($tiff, $p32($newIfdOff), $exifPtrPos, 4);

    // Reassembler l'APP1 avec sa nouvelle longueur.
    $app1payload = "Exif\x00\x00" . $tiff;
    $app1len = strlen($app1payload) + 2;   // +2 pour les 2 octets de longueur
    if ($app1len > 0xFFFF) return false;   // segment APP1 trop gros (>64Ko)
    $app1 = "\xFF\xE1" . chr(($app1len>>8)&0xFF) . chr($app1len&0xFF) . $app1payload;

    $data = substr_replace($data, $app1, $segStart, $segTotal);

    $tmp = $file . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, $data) === false) return false;
    if (!@rename($tmp, $file)) { @unlink($tmp); return false; }
    @chmod($file, 0666);
    clearstatcache(true, $file);
    return true;
}

// Ecrit le UserComment via la voie native, repli exiftool si la structure n'est
// pas exploitable (ex. JPEG sans segment APP1 Exif a creer de zero). Sur le NAS
// (pas de Perl) le repli echoue silencieusement : seule la voie native marche,
// mais elle couvre tous les JPEG ayant deja un bloc EXIF (cas courant ici).
function exif_set_user_comment($file, $text) {
    if (exif_set_user_comment_native($file, $text)) return true;
    $ff = find_exiftool();
    if (!$ff || !is_file($file)) return false;
    $rp = @realpath($file) ?: $file;
    $cmd = escapeshellarg($ff) . ' -overwrite_original -q -m '
         . escapeshellarg('-UserComment=' . $text) . ' ' . escapeshellarg($rp);
    if (function_exists('exec')) {
        $out = []; $ret = 1;
        @exec($cmd . ' 2>&1', $out, $ret);
        clearstatcache(true, $file);
        return $ret === 0;
    }
    @shell_exec($cmd . ' 2>/dev/null');
    clearstatcache(true, $file);
    return true;
}

// Probe une video : duree, dimensions, codec, fps, bitrate.
// Retourne un tableau ou null si echec / ffprobe absent.
function probe_video($file) {
    $ff = find_ffprobe();
    if (!$ff) return null;
    if (!is_file($file)) return null;
    $cmd = escapeshellarg($ff)
         . ' -v error'
         . ' -select_streams v:0'
         . ' -show_entries format=duration,bit_rate'
         . ' -show_entries stream=codec_name,width,height,r_frame_rate'
         . ' -of json'
         . ' ' . escapeshellarg($file)
         . ' 2>/dev/null';
    $out = @shell_exec($cmd);
    if (!$out) return null;
    $j = @json_decode($out, true);
    if (!is_array($j)) return null;
    $stream = $j['streams'][0] ?? [];
    $format = $j['format']     ?? [];
    // r_frame_rate est sous forme "30000/1001" -> on calcule la division.
    $fps = null;
    if (!empty($stream['r_frame_rate']) && strpos($stream['r_frame_rate'], '/') !== false) {
        list($num, $den) = explode('/', $stream['r_frame_rate']);
        if ((float)$den > 0) $fps = round((float)$num / (float)$den, 2);
    }
    return [
        'duration' => isset($format['duration']) ? (float)$format['duration'] : null,
        'bitrate'  => isset($format['bit_rate']) ? (int)$format['bit_rate']   : null,
        'codec'    => $stream['codec_name'] ?? null,
        'width'    => isset($stream['width'])  ? (int)$stream['width']  : null,
        'height'   => isset($stream['height']) ? (int)$stream['height'] : null,
        'fps'      => $fps,
    ];
}

// Date de tournage d'une video, au format EXIF "YYYY:MM:DD HH:MM:SS" (heure
// locale), ou null. Lit les tags ffprobe dans l'ordre : Apple
// (com.apple.quicktime.creationdate, deja en heure locale avec decalage),
// puis creation_time du conteneur ou du flux (UTC). Les dates 1904/1970 sont
// des valeurs vides ecrites par certains logiciels : ignorees. Repli sur la
// date contenue dans le nom de fichier (VID_20260815_143022.mp4).
// Fonctionne aussi pour les raccourcis video : ffprobe suit le symlink.
function video_date($file) {
    $ff = find_ffprobe();
    if ($ff && is_file($file)) {
        $cmd = escapeshellarg($ff)
             . ' -v error'
             . ' -show_entries format_tags=creation_time,com.apple.quicktime.creationdate'
             . ' -show_entries stream_tags=creation_time'
             . ' -of json'
             . ' ' . escapeshellarg($file)
             . ' 2>/dev/null';
        $j = @json_decode((string)@shell_exec($cmd), true);
        if (is_array($j)) {
            $ftags = $j['format']['tags'] ?? [];
            $candidates = [
                $ftags['com.apple.quicktime.creationdate'] ?? null,
                $ftags['creation_time'] ?? null,
            ];
            foreach (($j['streams'] ?? []) as $s) {
                $candidates[] = $s['tags']['creation_time'] ?? null;
            }
            foreach ($candidates as $c) {
                if (!$c) continue;
                $ts = @strtotime((string)$c);
                if (!$ts || (int)date('Y', $ts) < 1971) continue;
                return date('Y:m:d H:i:s', $ts);
            }
        }
    }
    return date_from_filename(basename($file));
}

// Extrait une frame de la video (a 1s par defaut), redimensionne a $maxW de
// large (hauteur auto). Renvoie true en cas de succes.
function generate_video_thumb($src, $dst, $maxW) {
    $ff = find_ffmpeg();
    if (!$ff) return false;
    $maxW = (int)$maxW ?: 240;
    // Tente d'abord avec seek a 1s (rapide, frame plus interessante que la
    // toute premiere). Si echec (video trop courte), repli sans seek.
    foreach ([1.0, 0.0] as $ss) {
        @unlink($dst);
        $cmd = escapeshellarg($ff)
             . ' -y -loglevel error'
             . ($ss > 0 ? ' -ss ' . $ss : '')
             . ' -i ' . escapeshellarg($src)
             . ' -vframes 1'
             . ' -vf ' . escapeshellarg('scale=' . $maxW . ':-2')
             . ' -q:v 3'
             . ' ' . escapeshellarg($dst)
             . ' 2>&1';
        @exec($cmd, $out, $rc);
        if ($rc === 0 && is_file($dst) && filesize($dst) > 0) return true;
    }
    @unlink($dst);
    return false;
}

// Copie les miniatures cache de $src vers $dst (utile lors d'une copie de
// fichier : le contenu est identique donc les miniatures aussi). Beaucoup
// plus rapide que pre_generate_thumbs puisqu'on evite GD.
function copy_thumb_cache($src, $dst) {
    $rpSrc = @realpath($src);
    $rpDst = @realpath($dst);
    if (!$rpSrc || !$rpDst) return;
    $cacheDir = __DIR__ . '/cache/thumbs';
    if (!is_dir($cacheDir)) return;
    foreach ([120, 240, 400, 600, 1600] as $w) {
        $keySrc = md5($rpSrc . '|' . $w);
        $keyDst = md5($rpDst . '|' . $w);
        $fSrc = "$cacheDir/$keySrc.jpg";
        $fDst = "$cacheDir/$keyDst.jpg";
        if (is_file($fSrc) && !is_file($fDst)) @copy($fSrc, $fDst);
    }
}

// Remove the on-disk thumbnail cache entries for the given source file.
// Called BEFORE delete/move/rename so the cache key (md5 of realpath + width)
// can still be computed.
function purge_thumbs($file) {
    if (!is_file($file)) return;
    $rp = @realpath($file);
    if (!$rp) return;
    $cacheDir = __DIR__ . '/cache/thumbs';
    foreach ([120, 240, 400, 600, 1600] as $w) {
        $key = md5($rp . '|' . $w);
        $f   = "$cacheDir/$key.jpg";
        if (is_file($f)) @unlink($f);
    }
}

// Parse a php.ini shorthand size like "8M", "1G", "1024K" into bytes.
function parse_ini_size($s) {
    $s = trim((string)$s);
    if ($s === '') return 0;
    $unit = strtolower(substr($s, -1));
    $n = (float)$s;
    switch ($unit) {
        case 'g': return (int)($n * 1024 * 1024 * 1024);
        case 'm': return (int)($n * 1024 * 1024);
        case 'k': return (int)($n * 1024);
        default:  return (int)$n;
    }
}

function safe_path($p) {
    $p = (string)$p;
    if ($p === '' || strpos($p, "\0") !== false)         return null;
    if ($p[0] === '/')                                    return null;
    if (strpos($p, '\\') !== false)                       return null;
    // Refus du path traversal : on rejette '..' (et '.') uniquement comme
    // SEGMENT de chemin, pas comme sous-chaine. Sinon un dossier nomme
    // "Foo..." (avec des points) serait faussement rejete.
    foreach (explode('/', $p) as $seg) {
        if ($seg === '..' || $seg === '.') return null;
    }
    if ($p !== 'albums' && strpos($p, 'albums/') !== 0)   return null;
    return $p;
}

// ---------------------------------------------------------------------------
// Permissions
// ---------------------------------------------------------------------------
//
// $rep   : path to check, MUST start with "albums/"
// $stop  : 0 = strict membership | -1 = ancestor of allowed | 1 = die on fail

// $superBypass = false : ignore le passe-droit ever_super et ne juge que par
// les reps du groupe courant (le vrai login super garde tout via ses reps
// ['*']). Utilise par l'arbre : la colonne de gauche doit toujours refleter
// le groupe de l'URL (?p=...), meme si la session a deverrouille le cadenas.
function verif_droits($rep, $stop = 0, $superBypass = true) {
    global $_super;
    // Acces full pour les super-admins : $_super OU ever_super, sauf si le
    // flag de session "test_mode" est actif (= l'admin a clique "Tester le
    // viewer" pour voir le contenu comme un utilisateur du groupe X).
    $isAdminPower = $_super || (!empty($_SESSION['ever_super'])
                                && empty($_SESSION['test_mode']));
    if ($superBypass && $isAdminPower) return true;
    $G = current_group();
    if (!$G) {
        if ($stop === 1) api_error('forbidden', 403);
        return false;
    }
    $rep = strip_order($rep);
    if ($rep === '') return false;

    if (_match_any($rep, $G['reps'] ?? [], $stop)) {
        if (!_match_any($rep, $G['reps_interdits'] ?? [], 0)) {
            return true;
        }
    }
    if ($stop === 1) api_error('forbidden', 403);
    return false;
}

function _match_any($rep, array $patterns, $stop) {
    foreach ($patterns as $r) {
        $r   = strip_order($r);
        if ($r === '') continue;

        if (substr($r, -1) === '*') {
            // Wildcard pattern (legacy semantics): prefix-match anything.
            $pat = preg_quote($r, '#');
            $pat = str_replace('\\*', '.*', $pat);
            if (preg_match("#^albums/$pat\$#", $rep)) return true;
        } else {
            // Bare path: matches itself OR any descendant.
            if ("albums/$r" === $rep) return true;
            if (strpos($rep, "albums/$r/") === 0) return true;
        }
        // Tree-visibility: $rep is an ancestor of an allowed pattern
        if ($stop === -1 && strpos("albums/$r", $rep) === 0) return true;
    }
    return false;
}

// ---------------------------------------------------------------------------
// Notes (ratings)
// ---------------------------------------------------------------------------

function note_get($path) {
    global $_notes;
    $key = strip_order($path);
    return isset($_notes[$key]) ? (int)$_notes[$key] : 3;
}

function note_set($path, $n) {
    global $_notes, $_notes_dirty;
    $key = strip_order($path);
    $n   = max(1, min(5, (int)$n));
    if (($_notes[$key] ?? null) !== $n) {
        $_notes[$key] = $n;
        $_notes_dirty = true;
        // Synchronise la note dans l'index DB (colonne photo.note utilisee
        // pour les filtres de tri).
        if (function_exists('db_get') && function_exists('db_relpath')) {
            $db = db_get();
            if ($db) {
                $rel = db_relpath($path);
                if ($rel !== null) {
                    $st = $db->prepare("UPDATE photo SET note=? WHERE path=?");
                    @$st->execute([$n, $rel]);
                }
            }
        }
    }
    return $n;
}

function note_min_session() {
    global $_admin, $_super;
    // Defaut : 3 etoiles tant que l'utilisateur n'a pas choisi de niveau via
    // le widget etoiles (action note_min). Les photos non notees valent 3
    // (cf note_get), elles restent donc visibles par defaut.
    $sess = isset($_SESSION['note_min']) ? (int)$_SESSION['note_min'] : 3;
    $isAdmin = $_admin || $_super || !empty($_SESSION['ever_super']);
    // Plancher implicite : 1 etoile pour les visiteurs (les photos non
    // notees = 0 sont cachees par defaut). Les admins peuvent demander
    // explicitement 0 = afficher tout.
    if ($sess < 1 && !$isAdmin) $sess = 1;
    if ($sess < 0) $sess = 0;
    // Plancher du groupe (opts.note_min) : applique aux visiteurs
    // uniquement. Les admins doivent pouvoir tout voir, sinon impossible
    // de noter une photo qui n'atteint pas encore le plancher du groupe.
    if ($isAdmin) return $sess;
    $opt  = (int)get_opt('note_min', 0);
    return max($sess, $opt);
}

// Plancher de note effectif pour l'utilisateur courant (= opts.note_min du
// groupe pour les visiteurs, 0 pour les admins). A utiliser partout ou on
// veut filtrer les photos selon le plancher de l'album.
function effective_note_floor() {
    global $_admin, $_super;
    if ($_admin || $_super || !empty($_SESSION['ever_super'])) return 0;
    return (int) get_opt('note_min', 0);
}

function note_passes($path) {
    return note_get($path) >= note_min_session();
}

function notes_save() {
    global $_notes, $_notes_dirty, $BASE_DIR;
    if (!$_notes_dirty) return true;
    return write_php_config("$BASE_DIR/config/notes.php", $_notes);
}

// ---------------------------------------------------------------------------
// Couvertures : association explicite "dossier -> nom de fichier".
// ---------------------------------------------------------------------------
//
// Independant de la convention legacy <base>.JPG. Permet a l'utilisateur de
// designer N'IMPORTE QUELLE photo comme couverture sans renommer le fichier.
// Stocke en config/covers.php, applique a la DB lors de l'indexation
// (colonne photo.is_cover).

// Renvoie l'entree brute : nom de fichier OU chemin relatif a BASE_DIR (selon
// version), '' (sentinel = explicitement aucune couverture), ou null (aucune
// entree, fallback legacy autorise).
function cover_get($dir) {
    global $_covers;
    return array_key_exists($dir, $_covers) ? $_covers[$dir] : null;
}

// Renvoie le chemin RELATIF complet de la couverture (ex: 'albums/Foo/img.jpg')
// ou '' (explicitement aucune) ou null (pas d'entree).
// Gere les entrees legacy qui ne contiennent que le nom de fichier en
// preprendant $dir.
function cover_get_path($dir) {
    $entry = cover_get($dir);
    if ($entry === null || $entry === '') return $entry;
    // Si l'entree contient un '/', c'est deja un chemin complet relatif.
    if (strpos($entry, '/') !== false) return $entry;
    // Legacy : juste un nom de fichier -> on le prepend par $dir.
    return "$dir/$entry";
}

// $value peut etre soit le nom de fichier (legacy), soit le chemin relatif
// complet (recommande). On stocke tel quel ; cover_get_path gere les deux.
function cover_set($dir, $value) {
    global $_covers, $_covers_dirty;
    if (($_covers[$dir] ?? null) !== $value) {
        $_covers[$dir] = $value;
        $_covers_dirty = true;
    }
}

// Sentinel '' = explicitement pas de cover. Empeche la legacy fallback
// (<base>.JPG) de la repromouvoir automatiquement au prochain action_list.
function cover_unset($dir) {
    global $_covers, $_covers_dirty;
    if (($_covers[$dir] ?? null) !== '') {
        $_covers[$dir] = '';
        $_covers_dirty = true;
    }
}

function covers_save() {
    global $_covers, $_covers_dirty, $BASE_DIR;
    if (!$_covers_dirty) return true;
    return write_php_config("$BASE_DIR/config/covers.php", $_covers);
}

// Cherche la 1ere couverture designee dans un sous-dossier de $rootDir.
// Retourne le chemin relatif a BASE_DIR ou null si aucune trouvee.
// Tri : profondeur croissante (sous-dossier le plus proche en premier),
// puis ordre alphabetique des chemins -> stable et previsible.
function collection_find_subdir_cover($rootDir) {
    global $_covers;
    $prefix    = $rootDir . '/';
    $prefixLen = strlen($prefix);
    $cands = [];
    foreach (($_covers ?? []) as $cd => $entry) {
        if ($entry === '' || $entry === null) continue;
        if (strncmp($cd, $prefix, $prefixLen) !== 0) continue;
        $path = (strpos($entry, '/') !== false) ? $entry : "$cd/$entry";
        if (!is_file($path)) continue;
        $cands[] = [
            'path'  => $path,
            'dir'   => $cd,
            'depth' => substr_count(substr($cd, $prefixLen), '/'),
        ];
    }
    if (!$cands) return null;
    usort($cands, function ($a, $b) {
        if ($a['depth'] !== $b['depth']) return $a['depth'] - $b['depth'];
        return strcmp($a['dir'], $b['dir']);
    });
    return $cands[0]['path'];
}

// ---------------------------------------------------------------------------
// Genealogie : API metier
// ---------------------------------------------------------------------------
// Modele :
//   persons   : map dir -> { name, born, died, gender, notes }
//               dir = chemin relatif depuis BASE_DIR (ex: 'albums/Famille/David')
//   relations : liste plate de :
//               { type:'parent', parent:dir, child:dir }
//               { type:'spouse', a:dir, b:dir }      (symetrique, a<b par convention)
// Aucune contrainte d'integrite stricte : un dir peut etre dans relations sans
// etre dans persons (= simple "ombre"). Les UIs filtrent comme il faut.

function geneal_save() {
    global $_geneal, $_geneal_dirty, $BASE_DIR;
    if (!$_geneal_dirty) return true;
    $ok = write_php_config("$BASE_DIR/config/genealogy.php", $_geneal);
    if ($ok) $_geneal_dirty = false;
    return $ok;
}

function geneal_persons() {
    global $_geneal;
    return $_geneal['persons'] ?? [];
}

function geneal_relations() {
    global $_geneal;
    return $_geneal['relations'] ?? [];
}

// "Personnages" connus uniquement par leur mot-cle IPTC, sans dossier associe.
// Map : key (= mot-cle normalise en minuscules) -> { iptc, name, born, died,
// gender, notes }. Sert uniquement a calculer l'age sur les photos taguees
// avec ce mot-cle (geneal_age_for_keyword). N'apparait PAS dans l'arbre.
function geneal_keywords() {
    global $_geneal;
    return $_geneal['keywords'] ?? [];
}

// Cle stable d'un personnage mot-cle : le mot-cle normalise (trim + minuscules),
// coherent avec le matching insensible a la casse de geneal_age_for_keyword.
function geneal_keyword_key($iptc) {
    return trim(strtolower((string)$iptc));
}

function _geneal_clean_keyword($p) {
    $out = [];
    $out['iptc']   = trim((string)($p['iptc']   ?? ''));
    $out['name']   = trim((string)($p['name']   ?? ''));
    $out['born']   = trim((string)($p['born']   ?? ''));  // YYYY-MM-DD ou ''
    $out['died']   = trim((string)($p['died']   ?? ''));
    $g = strtoupper(trim((string)($p['gender'] ?? '')));
    $out['gender'] = in_array($g, ['M','F','X'], true) ? $g : '';
    $out['notes']  = trim((string)($p['notes']  ?? ''));
    return $out;
}

function geneal_set_keyword($person) {
    global $_geneal, $_geneal_dirty;
    $clean = _geneal_clean_keyword($person);
    $key = geneal_keyword_key($clean['iptc']);
    if ($key === '') return false;
    if (!isset($_geneal['keywords']) || !is_array($_geneal['keywords'])) $_geneal['keywords'] = [];
    $_geneal['keywords'][$key] = $clean;
    $_geneal_dirty = true;
    return true;
}

function geneal_remove_keyword($iptc) {
    global $_geneal, $_geneal_dirty;
    $key = geneal_keyword_key($iptc);
    if (isset($_geneal['keywords'][$key])) {
        unset($_geneal['keywords'][$key]);
        $_geneal_dirty = true;
    }
}

// Sanitize : trim, filter keys autorisees, force types.
function _geneal_clean_person($p) {
    $out = [];
    $out['name']   = trim((string)($p['name']   ?? ''));
    $out['born']   = trim((string)($p['born']   ?? ''));  // YYYY-MM-DD ou ''
    $out['died']   = trim((string)($p['died']   ?? ''));
    $g = strtoupper(trim((string)($p['gender'] ?? '')));
    $out['gender'] = in_array($g, ['M','F','X'], true) ? $g : '';
    $out['notes']  = trim((string)($p['notes']  ?? ''));
    // Mot-cle IPTC associe a cette personne (optionnel). Permet d'inclure
    // les photos "secondaires" (= ou la personne apparait mais qui sont
    // rangees dans le rep d'une autre personne) via un toggle dans le viewer.
    $out['iptc']   = trim((string)($p['iptc']   ?? ''));
    return $out;
}

function geneal_set_person($dir, $person) {
    global $_geneal, $_geneal_dirty;
    if (!isset($_geneal['persons']) || !is_array($_geneal['persons'])) $_geneal['persons'] = [];
    $_geneal['persons'][$dir] = _geneal_clean_person($person);
    $_geneal_dirty = true;
}

function geneal_remove_person($dir) {
    global $_geneal, $_geneal_dirty;
    if (!isset($_geneal['persons'][$dir])) {
        // On retire quand meme les eventuelles relations.
    } else {
        unset($_geneal['persons'][$dir]);
    }
    // Retire toute relation touchant ce dir.
    $rels = $_geneal['relations'] ?? [];
    $kept = [];
    foreach ($rels as $r) {
        $touches = false;
        $t = $r['type'] ?? '';
        if ($t === 'parent') {
            if (($r['parent'] ?? '') === $dir || ($r['child'] ?? '') === $dir) $touches = true;
        } elseif ($t === 'spouse' || $t === 'ex') {
            if (($r['a'] ?? '') === $dir || ($r['b'] ?? '') === $dir) $touches = true;
        }
        if (!$touches) $kept[] = $r;
    }
    $_geneal['relations'] = $kept;
    $_geneal_dirty = true;
}

function geneal_set_parent($parent, $child) {
    global $_geneal, $_geneal_dirty;
    if ($parent === $child || $parent === '' || $child === '') return false;
    $rels = $_geneal['relations'] ?? [];
    foreach ($rels as $r) {
        if (($r['type'] ?? '') === 'parent'
            && ($r['parent'] ?? '') === $parent
            && ($r['child']  ?? '') === $child) return true;  // deja la
    }
    $rels[] = ['type' => 'parent', 'parent' => $parent, 'child' => $child];
    $_geneal['relations'] = $rels;
    $_geneal_dirty = true;
    return true;
}

function geneal_remove_parent($parent, $child) {
    global $_geneal, $_geneal_dirty;
    $rels = $_geneal['relations'] ?? [];
    $kept = [];
    foreach ($rels as $r) {
        if (($r['type'] ?? '') === 'parent'
            && ($r['parent'] ?? '') === $parent
            && ($r['child']  ?? '') === $child) continue;
        $kept[] = $r;
    }
    $_geneal['relations'] = $kept;
    $_geneal_dirty = true;
}

function geneal_set_spouse($a, $b) {
    global $_geneal, $_geneal_dirty;
    if ($a === $b || $a === '' || $b === '') return false;
    if (strcmp($a, $b) > 0) { $t = $a; $a = $b; $b = $t; }  // canonical order
    $rels = $_geneal['relations'] ?? [];
    foreach ($rels as $r) {
        if (($r['type'] ?? '') === 'spouse'
            && ($r['a'] ?? '') === $a && ($r['b'] ?? '') === $b) return true;
    }
    $rels[] = ['type' => 'spouse', 'a' => $a, 'b' => $b];
    $_geneal['relations'] = $rels;
    $_geneal_dirty = true;
    return true;
}

function geneal_remove_spouse($a, $b) {
    global $_geneal, $_geneal_dirty;
    if (strcmp($a, $b) > 0) { $t = $a; $a = $b; $b = $t; }
    $rels = $_geneal['relations'] ?? [];
    $kept = [];
    foreach ($rels as $r) {
        if (($r['type'] ?? '') === 'spouse'
            && ($r['a'] ?? '') === $a && ($r['b'] ?? '') === $b) continue;
        $kept[] = $r;
    }
    $_geneal['relations'] = $kept;
    $_geneal_dirty = true;
}

// Relation "ex" / separe(e) : meme structure que spouse (paire ordonnee
// canonique a<b), affichee differemment dans l'arbre (ligne orange).
function geneal_set_ex($a, $b) {
    global $_geneal, $_geneal_dirty;
    if ($a === $b || $a === '' || $b === '') return false;
    if (strcmp($a, $b) > 0) { $t = $a; $a = $b; $b = $t; }
    $rels = $_geneal['relations'] ?? [];
    foreach ($rels as $r) {
        if (($r['type'] ?? '') === 'ex'
            && ($r['a'] ?? '') === $a && ($r['b'] ?? '') === $b) return true;
    }
    $rels[] = ['type' => 'ex', 'a' => $a, 'b' => $b];
    $_geneal['relations'] = $rels;
    $_geneal_dirty = true;
    return true;
}

function geneal_remove_ex($a, $b) {
    global $_geneal, $_geneal_dirty;
    if (strcmp($a, $b) > 0) { $t = $a; $a = $b; $b = $t; }
    $rels = $_geneal['relations'] ?? [];
    $kept = [];
    foreach ($rels as $r) {
        if (($r['type'] ?? '') === 'ex'
            && ($r['a'] ?? '') === $a && ($r['b'] ?? '') === $b) continue;
        $kept[] = $r;
    }
    $_geneal['relations'] = $kept;
    $_geneal_dirty = true;
}

// MD5 du contenu "pixel" d'une photo : pour les JPEG on hash le flux SAUF
// les segments metadata (APPn = EXIF/IPTC/XMP/JFIF, COM = commentaire).
// Resultat invariant a l'ajout/modif d'EXIF, IPTC keywords, GPS, comments.
// Pour les autres formats : md5 du fichier complet (fallback simple).
// Retourne un hex string de 32 chars, ou null en cas d'echec.
function compute_pixel_hash($path) {
    if (!is_file($path)) return null;
    $name = strtolower($path);
    if (preg_match('/\.(jpe?g|jfif)$/', $name)) {
        return jpeg_pixel_hash($path);
    }
    // Autres : md5 du fichier complet (PNG, GIF, WebP : les changements de
    // metadata sont rares en pratique).
    $m = @md5_file($path);
    return $m === false ? null : $m;
}

// Parse le JPEG segment par segment, hash uniquement DQT/SOF/DHT/SOS + data
// entropy. Skip les APPn (FFE0-FFEF) et COM (FFFE).
function jpeg_pixel_hash($path) {
    $fh = @fopen($path, 'rb');
    if (!$fh) return null;
    $hash = hash_init('md5');
    // SOI marker (0xFF D8)
    $soi = fread($fh, 2);
    if ($soi !== "\xFF\xD8") { fclose($fh); return null; }
    hash_update($hash, $soi);
    while (!feof($fh)) {
        $marker = fread($fh, 2);
        if (strlen($marker) < 2) break;
        $b0 = ord($marker[0]); $b1 = ord($marker[1]);
        if ($b0 !== 0xFF) break;  // pas un marker -> fichier corrompu
        // SOS (0xFFDA) : suivi par les donnees entropiques jusqu'a EOI.
        if ($b1 === 0xDA) {
            hash_update($hash, $marker);
            $len = fread($fh, 2);
            if (strlen($len) < 2) break;
            hash_update($hash, $len);
            $segLen = ((ord($len[0]) << 8) | ord($len[1])) - 2;
            if ($segLen > 0) hash_update($hash, fread($fh, $segLen));
            // Lit le reste jusqu'a EOI (FFD9).
            $tail = '';
            while (!feof($fh)) {
                $chunk = fread($fh, 32768);
                if ($chunk === false || $chunk === '') break;
                $tail .= $chunk;
            }
            // Truncate apres EOI si trouve (sinon hash tout).
            $eoi = strpos($tail, "\xFF\xD9");
            if ($eoi !== false) $tail = substr($tail, 0, $eoi + 2);
            hash_update($hash, $tail);
            break;
        }
        // EOI seule (cas rare) : termine.
        if ($b1 === 0xD9) {
            hash_update($hash, $marker);
            break;
        }
        // RSTn (0xFFD0 - 0xFFD7) : pas de longueur, on hash juste le marker.
        if ($b1 >= 0xD0 && $b1 <= 0xD7) {
            hash_update($hash, $marker);
            continue;
        }
        // Segment standard : 2 octets de longueur + data.
        $len = fread($fh, 2);
        if (strlen($len) < 2) break;
        $segLen = ((ord($len[0]) << 8) | ord($len[1])) - 2;
        $segData = $segLen > 0 ? fread($fh, $segLen) : '';
        // Skip metadata : APPn (FFE0-FFEF) + COM (FFFE).
        if (($b1 >= 0xE0 && $b1 <= 0xEF) || $b1 === 0xFE) continue;
        // Tout le reste : DQT, SOF0-SOF15, DHT, DRI, DAC, ... -> dans le hash.
        hash_update($hash, $marker);
        hash_update($hash, $len);
        if ($segData !== '') hash_update($hash, $segData);
    }
    fclose($fh);
    return hash_final($hash);
}

// Pour un IPTC keyword donne et une date photo, cherche la personne en
// genealogie dont le champ "iptc" matche (insensible a la casse) et
// retourne {name, age={y,m,d,neg}}. null si pas de match ou pas de date
// de naissance configuree.
function geneal_age_for_keyword($kw, $photoDate) {
    if (!$kw || !$photoDate) return null;
    $kw = trim(strtolower((string)$kw));
    if ($kw === '') return null;
    if (!preg_match('/^(\d{4})[:\-](\d{2})[:\-](\d{2})/', $photoDate, $pm)) return null;
    $when = $pm[1] . ':' . $pm[2] . ':' . $pm[3];
    foreach (geneal_persons() as $dir => $p) {
        $personKw = trim(strtolower((string)($p['iptc'] ?? '')));
        if ($personKw === '' || $personKw !== $kw) continue;
        $born = trim((string)($p['born'] ?? ''));
        if (!preg_match('/^(\d{4})[:\-](\d{2})[:\-](\d{2})/', $born, $bm)) return null;
        $birth = $bm[1] . ':' . $bm[2] . ':' . $bm[3];
        $age = function_exists('age_struct') ? age_struct($birth, $when) : null;
        if (!$age) return null;
        $name = (isset($p['name']) && $p['name'] !== '')
              ? $p['name'] : display_name(basename($dir));
        return ['name' => $name, 'age' => $age];
    }
    // Fallback : personnage connu uniquement par mot-cle (pas de dossier).
    $kp = geneal_keywords()[geneal_keyword_key($kw)] ?? null;
    if ($kp) {
        $born = trim((string)($kp['born'] ?? ''));
        if (!preg_match('/^(\d{4})[:\-](\d{2})[:\-](\d{2})/', $born, $bm)) return null;
        $age = function_exists('age_struct')
             ? age_struct($bm[1] . ':' . $bm[2] . ':' . $bm[3], $when) : null;
        if (!$age) return null;
        $name = (isset($kp['name']) && $kp['name'] !== '') ? $kp['name'] : $kp['iptc'];
        return ['name' => $name, 'age' => $age];
    }
    return null;
}

// Tente de detecter une date dans un nom de fichier (sans extension).
// Reconnait les formats courants :
//   2026-04-25 17-33-55, 2026-04-25_17-33-55, 2026.04.25_17.33.55,
//   IMG_20260425_173355, IMG-20260425-WA0001, 20260425_173355,
//   Screenshot_20260425-173355, 2026-04-25 (sans heure -> minuit), etc.
// Retourne 'YYYY:MM:DD HH:MM:SS' ou null.
function date_from_filename($name) {
    $base = pathinfo((string)$name, PATHINFO_FILENAME);
    // YYYY[-_.]?MM[-_.]?DD optionnellement suivi de [ ._-TWA]?HH[-:.]?MM[-:.]?SS
    // Le 1er groupe doit etre une annee plausible (1900-2099) sinon on rejette.
    if (preg_match(
        '/(?<!\d)(\d{4})[-_.]?(\d{2})[-_.]?(\d{2})(?:[ _.TWa\-]+(\d{2})[-:.]?(\d{2})[-:.]?(\d{2}))?/',
        $base, $m
    )) {
        $y = (int)$m[1]; $mo = (int)$m[2]; $d = (int)$m[3];
        if ($y < 1900 || $y > 2099) return null;
        if ($mo < 1 || $mo > 12) return null;
        if ($d < 1 || $d > 31) return null;
        $h  = isset($m[4]) ? (int)$m[4] : 0;
        $mi = isset($m[5]) ? (int)$m[5] : 0;
        $s  = isset($m[6]) ? (int)$m[6] : 0;
        if ($h > 23 || $mi > 59 || $s > 59) { $h = $mi = $s = 0; }
        return sprintf('%04d:%02d:%02d %02d:%02d:%02d', $y, $mo, $d, $h, $mi, $s);
    }
    return null;
}

// Calcule le nouveau nom de fichier refletant une date EXIF. $exifDate au
// format "YYYY:MM:DD HH:MM:SS". Deux cas :
//   - Le nom contient DEJA une date reconnue -> on remplace SEULEMENT la
//     portion date, en conservant les separateurs existants et le reste du nom
//     (suffixe "_1", texte...). Ex: "2019-11-11 13-26-12_1.jpg" -> "2019-11-12
//     13-26-12_1.jpg".
//   - Aucune date dans le nom -> on remplace tout le nom par la date au format
//     standard "YYYY-MM-DD HH-MM-SS". Ex: "IMG_1234.jpg" -> "2019-11-12
//     13-26-12.jpg".
// Renvoie le nouveau basename, ou null si $exifDate est invalide.
function filename_with_date($name, $exifDate) {
    if (!preg_match('/^(\d{4}):(\d{2}):(\d{2}) (\d{2}):(\d{2}):(\d{2})$/', $exifDate, $d)) return null;
    list(, $ny, $nm, $nd, $nH, $nM, $nS) = $d;
    $ext  = pathinfo((string)$name, PATHINFO_EXTENSION);
    $base = pathinfo((string)$name, PATHINFO_FILENAME);
    $dot  = ($ext !== '') ? '.' . $ext : '';

    // Meme motif que date_from_filename, mais on capture les separateurs pour
    // les preserver a la reecriture.
    $re = '/(?<!\d)(\d{4})([-_.]?)(\d{2})([-_.]?)(\d{2})(?:([ _.TWa\-]+)(\d{2})([-:.]?)(\d{2})([-:.]?)(\d{2}))?/';
    if (preg_match($re, $base, $m, PREG_OFFSET_CAPTURE)) {
        $y = (int)$m[1][0];
        if ($y >= 1900 && $y <= 2099) {
            $start    = $m[0][1];
            $matchLen = strlen($m[0][0]);
            $sep1 = $m[2][0]; $sep2 = $m[4][0];
            $rebuilt = $ny . $sep1 . $nm . $sep2 . $nd;
            // Bloc heure present ? (groupe 7 = HH capture).
            if (isset($m[7]) && is_array($m[7]) && $m[7][1] !== -1) {
                $rebuilt .= $m[6][0] . $nH . $m[8][0] . $nM . $m[10][0] . $nS;
            }
            $newBase = substr($base, 0, $start) . $rebuilt . substr($base, $start + $matchLen);
            return $newBase . $dot;
        }
    }
    // Pas de date dans le nom : nom entierement remplace par la date standard.
    return sprintf('%s-%s-%s %s-%s-%s', $ny, $nm, $nd, $nH, $nM, $nS) . $dot;
}

// BFS DESCENDANT sur le graphe genealogique : depuis chaque racine,
// on visite UNIQUEMENT les enfants (parent->child) et conjoint(s)
// (spouse-spouse). On NE REMONTE JAMAIS aux parents : un root est une
// "tete d'arbre", l'arbre descend ensuite.
// Les dirs dans $forbiddenDirs sont coupes : ni visites, ni traverses ->
// leurs descendants accessibles uniquement par cette branche sont exclus.
function geneal_reachable_dirs(array $rootDirs, array $forbiddenDirs = []) {
    $rels = geneal_relations();
    $forbidden = [];
    foreach ($forbiddenDirs as $f) {
        $f = trim((string)$f);
        if ($f !== '') $forbidden[$f] = true;
    }
    // map : enfants directs + conjoints (et ex). Pas de parents (pas de remontee).
    $down = [];      // dir -> [children]
    $spouse = [];    // dir -> [spouses / exes]
    foreach ($rels as $r) {
        $t = $r['type'] ?? '';
        if ($t === 'parent') {
            $down[$r['parent']][] = $r['child'];
        } elseif ($t === 'spouse' || $t === 'ex') {
            $spouse[$r['a']][] = $r['b'];
            $spouse[$r['b']][] = $r['a'];
        }
    }
    $visited = [];
    $queue = [];
    foreach ($rootDirs as $r) {
        $r = trim((string)$r);
        if ($r === '' || isset($visited[$r]) || isset($forbidden[$r])) continue;
        $visited[$r] = true;
        $queue[] = $r;
    }
    while (!empty($queue)) {
        $p = array_shift($queue);
        // Conjoints du noeud courant (cousidered visited pour l'affichage)
        foreach (($spouse[$p] ?? []) as $q) {
            if (isset($forbidden[$q]) || isset($visited[$q])) continue;
            $visited[$q] = true;
            $queue[] = $q;
        }
        // Enfants directs (descendance)
        foreach (($down[$p] ?? []) as $q) {
            if (isset($forbidden[$q]) || isset($visited[$q])) continue;
            $visited[$q] = true;
            $queue[] = $q;
        }
    }
    return array_keys($visited);
}

// Pour une personne donnee, retourne :
//   parents : [dir, ...]
//   children : [dir, ...]
//   spouses : [dir, ...]
function geneal_neighbors($dir) {
    $parents = []; $children = []; $spouses = []; $exes = [];
    foreach (geneal_relations() as $r) {
        $t = $r['type'] ?? '';
        if ($t === 'parent') {
            if (($r['child']  ?? '') === $dir) $parents[]  = $r['parent'];
            if (($r['parent'] ?? '') === $dir) $children[] = $r['child'];
        } elseif ($t === 'spouse') {
            if (($r['a'] ?? '') === $dir) $spouses[] = $r['b'];
            if (($r['b'] ?? '') === $dir) $spouses[] = $r['a'];
        } elseif ($t === 'ex') {
            if (($r['a'] ?? '') === $dir) $exes[] = $r['b'];
            if (($r['b'] ?? '') === $dir) $exes[] = $r['a'];
        }
    }
    return ['parents' => $parents, 'children' => $children, 'spouses' => $spouses, 'exes' => $exes];
}

// ---------------------------------------------------------------------------
// EXIF date cache
// ---------------------------------------------------------------------------
// Reading EXIF is expensive when scanning hundreds of files (timeline view).
// We persist a per-file (realpath -> {mtime, date}) cache to disk so subsequent
// runs only pay the cost for new or modified files.

function exif_cache_load() {
    global $_exif_cache, $_exif_cache_loaded, $BASE_DIR;
    if (!empty($_exif_cache_loaded)) return;
    $f = "$BASE_DIR/cache/exif_dates.php";
    $_exif_cache = is_file($f) ? @require $f : [];
    if (!is_array($_exif_cache)) $_exif_cache = [];
    $_exif_cache_loaded = true;
}

function exif_date_cached($file) {
    // Source primaire : SQLite. La mtime sert d'invalidation.
    $db = db_get();
    if ($db) {
        if (!is_file($file)) return null;
        $rel = db_relpath($file);
        if ($rel !== null) {
            $mtime = @filemtime($file) ?: 0;
            $stmt = $db->prepare("SELECT mtime, exif_date FROM photo WHERE path=?");
            $stmt->execute([$rel]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && (int)$row['mtime'] === $mtime) {
                return (string)($row['exif_date'] ?? '');
            }
            // Pas en DB ou mtime obsolete : on (re)indexe le fichier.
            index_sync_file($file);
            $stmt->execute([$rel]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ? (string)($row['exif_date'] ?? '') : '';
        }
    }
    // Fallback : ancien cache fichier (uniquement si SQLite indisponible).
    return exif_date_cached_legacy($file);
}

// Ancienne implementation, conservee comme repli si pdo_sqlite est absent.
function exif_date_cached_legacy($file) {
    global $_exif_cache, $_exif_cache_dirty;
    exif_cache_load();
    $rp = @realpath($file);
    if (!$rp) return null;
    $mtime = @filemtime($file) ?: 0;
    if (isset($_exif_cache[$rp]) && (int)$_exif_cache[$rp]['m'] === $mtime) {
        return $_exif_cache[$rp]['d'];
    }
    $date = '';
    if (function_exists('exif_read_data')) {
        $exif = @exif_read_data($file, 0, true);
        if ($exif) {
            $E = $exif['EXIF'] ?? [];
            $candidates = [
                $E['DateTimeOriginal']               ?? null,
                $E['DateTimeDigitized']              ?? null,
                $exif['IFD0']['DateTime']            ?? null,
                $exif['COMPUTED']['DateTimeOriginal'] ?? null,
            ];
            foreach ($candidates as $d) {
                if ($d && preg_match('/\d{4}[:\-]\d{2}[:\-]\d{2}/', $d)) {
                    $date = (string)$d; break;
                }
            }
        }
    }
    $_exif_cache[$rp] = ['m' => $mtime, 'd' => $date];
    $_exif_cache_dirty = true;
    return $date;
}

function exif_cache_save() {
    global $_exif_cache, $_exif_cache_dirty, $BASE_DIR;
    if (empty($_exif_cache_dirty)) return true;
    $dir = "$BASE_DIR/cache";
    if (!is_dir($dir) && !@mkdir($dir, 0777, true)) return false;
    return write_php_config("$dir/exif_dates.php", $_exif_cache);
}

// ---------------------------------------------------------------------------
// IPTC keywords cache (per-file)
// ---------------------------------------------------------------------------

function iptc_cache_load() {
    global $_iptc_cache, $_iptc_cache_loaded, $BASE_DIR;
    if (!empty($_iptc_cache_loaded)) return;
    $f = "$BASE_DIR/cache/iptc.php";
    $_iptc_cache = is_file($f) ? @require $f : [];
    if (!is_array($_iptc_cache)) $_iptc_cache = [];
    $_iptc_cache_loaded = true;
}

function iptc_kw_cached($file) {
    // Source primaire : SQLite.
    $db = db_get();
    if ($db) {
        if (!is_file($file)) return [];
        $rel = db_relpath($file);
        if ($rel !== null) {
            $mtime = @filemtime($file) ?: 0;
            $st = $db->prepare("SELECT mtime FROM photo WHERE path=?");
            $st->execute([$rel]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row || (int)$row['mtime'] !== $mtime) {
                index_sync_file($file);
            }
            $kwSt = $db->prepare("SELECT kw FROM photo_kw WHERE path=? ORDER BY kw");
            $kwSt->execute([$rel]);
            return $kwSt->fetchAll(PDO::FETCH_COLUMN);
        }
    }
    // Fallback : ancien cache fichier.
    return iptc_kw_cached_legacy($file);
}


function iptc_kw_cached_legacy($file) {
    global $_iptc_cache, $_iptc_cache_dirty;
    iptc_cache_load();
    $rp = @realpath($file);
    if (!$rp) return [];
    $mtime = @filemtime($file) ?: 0;
    if (isset($_iptc_cache[$rp]) && (int)$_iptc_cache[$rp]['m'] === $mtime) {
        return $_iptc_cache[$rp]['kw'];
    }
    $kw = [];
    $info = [];
    $sz = @getimagesize($file, $info);
    if ($sz && !empty($info['APP13'])) {
        $iptc = @iptcparse($info['APP13']);
        if (is_array($iptc) && !empty($iptc['2#025'])) {
            foreach ($iptc['2#025'] as $k) {
                $k = trim(iptc_to_utf8((string)$k));
                if ($k !== '') $kw[] = $k;
            }
        }
    }
    $_iptc_cache[$rp] = ['m' => $mtime, 'kw' => $kw];
    $_iptc_cache_dirty = true;
    return $kw;
}

function iptc_cache_save() {
    global $_iptc_cache, $_iptc_cache_dirty, $BASE_DIR;
    if (empty($_iptc_cache_dirty)) return true;
    $dir = "$BASE_DIR/cache";
    if (!is_dir($dir) && !@mkdir($dir, 0777, true)) return false;
    return write_php_config("$dir/iptc.php", $_iptc_cache);
}

// Génère un tag IPTC binaire (record 2 = Application2). Utilisé pour réécrire
// les mots-clés (2:25). Pas de tag de longueur > 32k pour les keywords.
function iptc_make_tag($rec, $tag, $value) {
    $length = strlen($value);
    $out = chr(0x1C) . chr($rec) . chr($tag);
    if ($length < 0x8000) {
        $out .= chr($length >> 8) . chr($length & 0xFF);
    } else {
        $out .= chr(0x80) . chr(0x04) . chr(($length >> 24) & 0xFF) . chr(($length >> 16) & 0xFF) . chr(($length >> 8) & 0xFF) . chr($length & 0xFF);
    }
    return $out . $value;
}

// Réécrit les mots-clés IPTC d'une JPEG (2:25). Conserve les autres tags IPTC
// existants (titre, description...). Invalide le cache au passage.
// ---------------------------------------------------------------------------
// Ecriture des mots-cles dans le XMP (dc:subject), en PHP PUR (aucune
// dependance exiftool/perl : indispensable pour un viewAlbum distribuable).
// Met a jour dc:subject dans le paquet XMP d'un JPEG, le cree si absent.
// ---------------------------------------------------------------------------
function xmp_build_subject(array $keywords) {
    $lis = '';
    foreach ($keywords as $kw) {
        $kw = trim((string)$kw);
        if ($kw === '') continue;
        $esc = htmlspecialchars($kw, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $lis .= "<rdf:li>$esc</rdf:li>";
    }
    return "<dc:subject><rdf:Bag>$lis</rdf:Bag></dc:subject>";
}

function xmp_apply_subject_xml($xml, $subject) {
    // 1. dc:subject existant (avec contenu) -> remplacement
    if (preg_match('#<dc:subject[\s>].*?</dc:subject>#s', $xml)) {
        return preg_replace('#<dc:subject[\s>].*?</dc:subject>#s', $subject, $xml, 1);
    }
    // 2. dc:subject auto-ferme
    if (preg_match('#<dc:subject\s*/>#', $xml)) {
        return preg_replace('#<dc:subject\s*/>#', $subject, $xml, 1);
    }
    // 3. Aucun dc:subject -> nouveau bloc rdf:Description dc avant </rdf:RDF>
    //    On reutilise le rdf:about existant (evite le warning "Different rdf:about").
    $about = '';
    if (preg_match('#<rdf:Description\b[^>]*\brdf:about\s*=\s*([\'"])(.*?)\1#s', $xml, $mm)) {
        $about = $mm[2];
    }
    $aboutEsc = htmlspecialchars($about, ENT_QUOTES | ENT_XML1, 'UTF-8');
    $desc = "\n <rdf:Description rdf:about='$aboutEsc'"
          . " xmlns:dc='http://purl.org/dc/elements/1.1/'>"
          . $subject
          . "</rdf:Description>\n";
    $pos = strripos($xml, '</rdf:RDF>');
    if ($pos === false) return false;
    return substr($xml, 0, $pos) . $desc . substr($xml, $pos);
}

function xmp_new_packet($subject) {
    return "<?xpacket begin='\xEF\xBB\xBF' id='W5M0MpCehiHzreSzNTczkc9d'?>"
      . "<x:xmpmeta xmlns:x='adobe:ns:meta/'>"
      . "<rdf:RDF xmlns:rdf='http://www.w3.org/1999/02/22-rdf-syntax-ns#'>"
      . "<rdf:Description rdf:about='' xmlns:dc='http://purl.org/dc/elements/1.1/'>"
      . $subject
      . "</rdf:Description></rdf:RDF></x:xmpmeta>"
      . "<?xpacket end='w'?>";
}

// Met a jour dc:subject dans un JPEG. Renvoie true si ok. N'ecrit que du JPEG.
function xmp_set_subject_jpeg($file, array $keywords) {
    $data = @file_get_contents($file);
    if ($data === false || strlen($data) < 4) return false;
    if (substr($data, 0, 2) !== "\xFF\xD8") return false;

    $subject = xmp_build_subject($keywords);
    $SIG = "http://ns.adobe.com/xap/1.0/\x00";

    $pos = 2; $len = strlen($data); $pre = []; $sos = null;
    while ($pos < $len) {
        if ($data[$pos] !== "\xFF") return false;
        $m = ord($data[$pos+1]);
        if ($m === 0xDA || $m === 0xD9) { $sos = $pos; break; }
        if ($m === 0x01 || ($m >= 0xD0 && $m <= 0xD7)) {
            $pre[] = ['m'=>$m, 'raw'=>substr($data,$pos,2)]; $pos += 2; continue;
        }
        if ($pos+4 > $len) return false;
        $slen = (ord($data[$pos+2])<<8) | ord($data[$pos+3]);
        if ($slen < 2 || $pos+2+$slen > $len) return false;
        $pre[] = ['m'=>$m, 'p'=>substr($data,$pos+4,$slen-2)];
        $pos += 2 + $slen;
    }
    if ($sos === null) return false;
    $rest = substr($data, $sos);

    $xi = null;
    foreach ($pre as $i=>$s) {
        if ($s['m'] === 0xE1 && isset($s['p']) && strncmp($s['p'], $SIG, strlen($SIG)) === 0) { $xi = $i; break; }
    }
    if ($xi !== null) {
        $xml = substr($pre[$xi]['p'], strlen($SIG));
        $xml = xmp_apply_subject_xml($xml, $subject);
        if ($xml === false) return false;
        $pre[$xi]['p'] = $SIG . $xml;
    } else {
        $newp = $SIG . xmp_new_packet($subject);
        $at = 0;
        foreach ($pre as $i=>$s) { if ($s['m'] >= 0xE0 && $s['m'] <= 0xEF) $at = $i+1; }
        array_splice($pre, $at, 0, [['m'=>0xE1, 'p'=>$newp]]);
    }

    $out = "\xFF\xD8";
    foreach ($pre as $s) {
        if (isset($s['raw'])) { $out .= $s['raw']; continue; }
        $p = $s['p']; $sl = strlen($p) + 2;
        if ($sl > 0xFFFF) return false;
        $out .= "\xFF" . chr($s['m']) . chr(($sl>>8)&0xFF) . chr($sl&0xFF) . $p;
    }
    $out .= $rest;

    $tmp = $file . '.xmptmp.' . getmypid();
    if (@file_put_contents($tmp, $out) === false) return false;
    if (!@rename($tmp, $file)) { @unlink($tmp); return false; }
    @chmod($file, 0666);
    return true;
}

// ---------------------------------------------------------------------------
// Ville d'une photo (pour l'info-bulle). Priorite :
//   1. Ville IPTC (record 2, dataset 90 = City ; repli Sub-location 92).
//   2. Sinon, geocodage inverse des coords GPS (Nominatim/OSM), mis en cache.
// ---------------------------------------------------------------------------
function iptc_city($file) {
    if (!is_file($file) || !function_exists('iptcparse')) return null;
    $info = [];
    if (!@getimagesize($file, $info) || empty($info['APP13'])) return null;
    $iptc = @iptcparse($info['APP13']);
    if (!is_array($iptc)) return null;
    $city = $iptc['2#090'][0] ?? $iptc['2#092'][0] ?? null;   // City, sinon Sub-location
    $city = is_string($city) ? trim(iptc_to_utf8($city)) : null;
    return ($city !== '' && $city !== null) ? $city : null;
}

// Langues d'affichage du nom de ville, d'apres la langue de l'appareil
// (en-tete Accept-Language envoye par le navigateur), puis francais, puis
// anglais en repli. Ex. "de-DE,de;q=0.9,en;q=0.8" -> "de,fr,en".
// Nominatim prend le premier nom disponible dans cet ordre, sinon le nom local.
function geocode_langs() {
    static $langs = null;
    if ($langs !== null) return $langs;
    $list = [];
    $hdr = (string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '');
    foreach (explode(',', $hdr) as $part) {
        $tag = strtolower(trim(explode(';', $part)[0]));
        $tag = explode('-', $tag)[0];                 // fr-FR -> fr
        if (preg_match('/^[a-z]{2,3}$/', $tag) && !in_array($tag, $list, true)) $list[] = $tag;
        if (count($list) >= 3) break;
    }
    foreach (['fr', 'en'] as $fb) if (!in_array($fb, $list, true)) $list[] = $fb;
    return $langs = implode(',', $list);
}

// Si la langue voulue s'ecrit en alphabet latin mais que le nom recu est dans
// un autre alphabet (aucune traduction dans OSM), on le translittere :
// "Χανιά" -> "Chania", "Москва" -> "Moskva". Necessite l'extension PHP intl ;
// sans elle, le nom est laisse tel quel.
function city_to_latin_if_needed($city, $langs) {
    if ($city === '' || $city === null) return $city;
    $primary = explode(',', $langs)[0];
    $nonLatin = ['ru','uk','be','bg','sr','mk','kk','ky','mn','el','ja','zh','ko',
                 'ar','fa','ur','he','yi','th','lo','km','my','ka','hy','am',
                 'hi','mr','ne','bn','pa','gu','ta','te','kn','ml','si'];
    if (in_array($primary, $nonLatin, true)) return $city;
    if (!preg_match('/[^\p{Latin}\p{Common}\p{Inherited}]/u', $city)) return $city;
    if (class_exists('Transliterator')) {
        $t = Transliterator::create('Any-Latin; Latin-ASCII');
        if ($t) {
            $out = $t->transliterate($city);
            if (is_string($out) && trim($out) !== '') return ucwords(trim($out));
        }
    }
    return $city;
}

// Geocodage inverse coords -> ville, avec cache SQLite (table geocache).
// Cache par langue + coords arrondies (~3 decimales ~110 m) pour partager entre
// photos proches et limiter les appels a Nominatim (politique d'usage : 1 req/s
// max, User-Agent obligatoire). Un resultat vide est aussi memorise.
function geocode_city_cached($lat, $lng) {
    if ($lat === null || $lng === null) return null;
    if (!function_exists('db_get')) return null;
    $pdo = db_get();
    if (!$pdo) return null;
    $langs = geocode_langs();
    // Cle prefixee par la langue (les anciennes entrees "lat,lng" sans langue,
    // parfois en alphabet local, ne sont plus utilisees).
    $key = $langs . '|' . round((float)$lat, 3) . ',' . round((float)$lng, 3);
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS geocache (k TEXT PRIMARY KEY, city TEXT, ts INTEGER)");
        $st = $pdo->prepare("SELECT city FROM geocache WHERE k=?");
        $st->execute([$key]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row !== false)                                         // cache hit
            return ($row['city'] !== '') ? city_to_latin_if_needed($row['city'], $langs) : null;
    } catch (Throwable $e) { return null; }

    $city = '';
    if (function_exists('curl_init')) {
        $url = 'https://nominatim.openstreetmap.org/reverse?format=jsonv2'
             . '&lat=' . rawurlencode((string)$lat) . '&lon=' . rawurlencode((string)$lng)
             . '&zoom=12&accept-language=' . rawurlencode($langs);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERAGENT      => 'viewAlbum/1.0 (personal family photo album)',
            CURLOPT_TIMEOUT        => 8,
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code === 200 && $resp) {
            $j = json_decode((string)$resp, true);
            $a = (is_array($j) && isset($j['address'])) ? $j['address'] : [];
            $city = (string)($a['city'] ?? $a['town'] ?? $a['village']
                          ?? $a['municipality'] ?? $a['hamlet'] ?? $a['county'] ?? '');
        }
    }
    try {
        $pdo->prepare("INSERT OR REPLACE INTO geocache (k, city, ts) VALUES (?, ?, ?)")
            ->execute([$key, $city, time()]);
    } catch (Throwable $e) { /* cache best-effort */ }
    return ($city !== '') ? city_to_latin_if_needed($city, $langs) : null;
}

// Ville a afficher pour une photo : IPTC d'abord, sinon geocodage GPS.
function photo_city($file) {
    $c = iptc_city($file);
    if ($c) return $c;
    // Coords GPS : d'abord la BASE (source de verite : inclut le GPS pose via
    // viewAlbum, qui met a jour photo.lat/lng SANS ecrire dans l'EXIF du
    // fichier), puis repli sur la lecture EXIF du fichier.
    $lat = null; $lng = null;
    if (function_exists('db_get') && function_exists('db_relpath')) {
        try {
            $pdo = db_get();
            if ($pdo) {
                $rel = db_relpath($file) ?? $file;
                $st = $pdo->prepare("SELECT lat, lng FROM photo WHERE path=?");
                $st->execute([$rel]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
                if ($row && $row['lat'] !== null && $row['lng'] !== null) {
                    $lat = (float)$row['lat']; $lng = (float)$row['lng'];
                }
            }
        } catch (Throwable $e) { /* ignore, on tentera l'EXIF */ }
    }
    if ($lat === null && function_exists('db_extract_gps')) {
        list($lat, $lng) = db_extract_gps($file);
    }
    if ($lat !== null && $lng !== null) return geocode_city_cached($lat, $lng);
    return null;
}

function iptc_set_keywords($file, array $keywords) {
    global $_iptc_cache, $_iptc_cache_dirty;
    if (!is_file($file)) return false;

    $name = basename($file);
    // Pour les fichiers non-JPEG (videos, GIF, PNG, WebP) ou sans iptcembed :
    // pas de support d'écriture sans exiftool.
    if (is_video($name)) return false;
    if (preg_match('/\.(gif|png|webp)$/i', $name)) return false;
    if (!function_exists('iptcembed')) return false;

    // JPEG : ancienne voie (rapide, sans process externe).
    // Lit la structure IPTC existante pour préserver les autres champs.
    $info = [];
    @getimagesize($file, $info);
    $existing = (!empty($info['APP13'])) ? (@iptcparse($info['APP13']) ?: []) : [];

    // Reconstruit le binaire en remplaçant 2:25 et en gardant le reste.
    // Les textes du record 2 sont reecrits en UTF-8 (anciens fichiers en
    // Latin-1) et le bloc est declare UTF-8 (1:90 = ESC % G) : en tete,
    // le record 1 doit preceder le record 2.
    $bin = iptc_make_tag(1, 90, "\x1B%G");
    foreach ($existing as $key => $vals) {
        if ($key === '2#025' || $key === '1#090') continue;  // on remplace
        if (!is_array($vals)) $vals = [$vals];
        // key au format "X#YYY" -> rec X, tag YYY
        if (preg_match('/^(\d+)#(\d+)$/', $key, $m)) {
            $rec = (int)$m[1]; $tag = (int)$m[2];
            $isText = ($rec === 2 && $tag > 0 && $tag < 200);  // 2:0 et 2:200+ binaires
            foreach ($vals as $v) {
                $v = (string)$v;
                $bin .= iptc_make_tag($rec, $tag, $isText ? iptc_to_utf8($v) : $v);
            }
        }
    }
    foreach ($keywords as $kw) {
        $kw = trim((string)$kw);
        if ($kw !== '') $bin .= iptc_make_tag(2, 25, $kw);
    }

    $newJpeg = @iptcembed($bin, $file);
    if ($newJpeg === false) return false;

    $tmp = $file . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, $newJpeg) === false) return false;
    if (!@rename($tmp, $file)) { @unlink($tmp); return false; }
    @chmod($file, 0666);

    // Sync des mots-cles dans le XMP (dc:subject) aussi, pour rester coherent
    // avec ACDSee (qui lit le XMP). PHP pur, best-effort (n'echoue pas l'IPTC).
    @xmp_set_subject_jpeg($file, $keywords);

    // Invalide l'entrée de cache pour ce fichier (mtime a changé).
    iptc_cache_load();
    $rp = @realpath($file);
    if ($rp && isset($_iptc_cache[$rp])) {
        unset($_iptc_cache[$rp]);
        $_iptc_cache_dirty = true;
    }
    return true;
}

// ---------------------------------------------------------------------------
// Atomic config writer (used by admin UI + note_set commit)
// ---------------------------------------------------------------------------

function write_php_config($file, $data) {
    $php = "<?php\n// Auto-generated. Edit via admin UI.\n// Encoding: ISO-8859-1\n\nreturn "
         . var_export($data, true) . ";\n";
    $tmp = $file . '.tmp.' . getmypid();
    if (file_put_contents($tmp, $php) === false) return false;
    if (!@rename($tmp, $file)) { @unlink($tmp); return false; }
    @chmod($file, 0666);
    // Bust PHP opcache so the next require sees the new content immediately.
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate($file, true);
    }
    return true;
}

// ---------------------------------------------------------------------------
// File typing
// ---------------------------------------------------------------------------

function is_image($f) {
    return (bool)preg_match('#\.(jpe?g|png|gif|webp)$#i', (string)$f);
}

// PDF/SCR/EXE etc. : "documents" = fichiers tolerable dans la galerie mais
// qui ne sont ni image ni vraie video.
function is_document($f) {
    return (bool)preg_match('#\.(pdf|scr|exe|swf|doc|docx|xls|xlsx|ppt|pptx|odt|ods|odp|txt|zip)$#i', (string)$f);
}

function is_video($f) {
    global $_global;
    $ext = strtoupper((string)strrchr((string)$f, '.'));
    if ($ext === '') return false;
    // Si c'est un document, ce n'est PAS une video meme si c'est dans la
    // liste video_ext historique (legacy : PDF/SCR/EXE y figurent encore).
    if (is_document($f)) return false;
    return in_array($ext, $_global['video_ext'] ?? [], true);
}

// ---------------------------------------------------------------------------
// Recency (NEW badges) - 1 = <4w, ..., 6 = <24w, 0 = older
// ---------------------------------------------------------------------------

function age_in_months($file) {
    static $buckets = [1=>'-4 week',2=>'-8 week',3=>'-12 week',4=>'-16 week',5=>'-20 week',6=>'-24 week'];
    $st = @stat($file);
    if (!$st) return 0;
    $mtime = $st['mtime'];
    foreach ($buckets as $b => $ago) {
        if ($mtime >= strtotime($ago)) return $b;
    }
    return 0;
}

// ---------------------------------------------------------------------------
// Counting / cover / album text
// ---------------------------------------------------------------------------

function count_im($dir, &$newAge, $with_cover = true, &$newCount = null, $filter = null) {
    $newAge = 0;
    $newCount = 0;
    if (!is_dir($dir)) return 0;
    $dh = @opendir($dir);
    if (!$dh) return 0;

    $covName = strtoupper(strip_order(basename($dir))) . '.JPG';
    $n = 0;
    while (false !== ($f = readdir($dh))) {
        if ($f === '.' || $f === '..' || $f === 'Thumbs.db' || $f === 'm') continue;
        $full = "$dir/$f";
        if (is_dir($full)) continue;

        $isCouv = (strtoupper($f) === $covName);
        $isText = (strtolower(substr($f, -4)) === '.txt');

        if (($isCouv || $isText) && !$with_cover) continue;
        if (!$isCouv && !$isText && !is_image($f) && !is_video($f)) continue;
        if (!$isCouv && !note_passes($full)) continue;
        // Quand un filtre est actif, on ne compte que les images filtrables :
        // exclure le .txt et la couverture (sinon chaque dossier parent
        // ajoute 1 au comptage). Vidéos exclues aussi (pas d'EXIF date).
        if ($filter) {
            if ($isCouv || $isText || !is_image($f)) continue;
            if (!filter_match_file($full, $filter)) continue;
        }

        $n++;
        $age = age_in_months($full);
        if ($age) {
            if (!$newAge || $age < $newAge) $newAge = $age;
            // age_in_months returns 1..6 for recent photos (color buckets);
            // anything truthy means the file is within the recent window.
            if ($age >= 1 && $age <= 6) $newCount++;
        }
    }
    closedir($dh);
    return $n;
}

// Vrai si $file passe le filtre (mêmes critères que côté JS itemMatchesFilter).
function filter_match_file($file, $filter) {
    $ts = 0;
    $exifDate = exif_date_cached($file);
    if ($exifDate) {
        $iso = str_replace(':', '-', substr($exifDate, 0, 10)) . substr($exifDate, 10);
        $ts = @strtotime($iso) ?: 0;
    }
    // Sans index SQLite pas de date d'ajout : "date de mise a jour" = mtime.
    if (!empty($filter['byUpdate']) && empty($filter['noDate'])) $ts = (int)(@filemtime($file) ?: 0);
    if (!empty($filter['noDate'])) {
        if ($ts) return false;
    } else {
        if (!empty($filter['dateFrom'])) {
            if (!$ts) return false;
            if ($ts < (int)$filter['dateFrom']) return false;
        }
        if (!empty($filter['dateTo'])) {
            if (!$ts) return false;
            if ($ts > (int)$filter['dateTo']) return false;
        }
    }
    if (!empty($filter['kw']) && is_array($filter['kw'])) {
        $kw   = iptc_kw_cached($file);
        $mode = ($filter['kwMode'] ?? 'or') === 'and' ? 'and' : 'or';
        if ($mode === 'and') {
            foreach ($filter['kw'] as $k) if (!in_array($k, $kw, true)) return false;
        } else {
            $any = false;
            foreach ($filter['kw'] as $k) if (in_array($k, $kw, true)) { $any = true; break; }
            if (!$any) return false;
        }
    }
    return true;
}

function album_text($dir) {
    $f = "$dir/" . strip_order(basename($dir)) . '.txt';
    return is_file($f) ? file_get_contents($f) : '';
}

function album_cover_path($dir) {
    $base = strip_order(basename($dir));
    foreach (["$dir/$base.JPG", "$dir/$base.jpg"] as $c) {
        if (is_file($c)) return $c;
    }
    return null;
}

// ---------------------------------------------------------------------------
// EXIF
// ---------------------------------------------------------------------------

function exif_data($file) {
    if (!is_file($file) || !function_exists('exif_read_data')) return null;
    $exif = @exif_read_data($file, 0, true);
    if (!$exif) return null;

    $E = $exif['EXIF'] ?? [];
    $out = [];

    // Try several EXIF date fields in priority order. Phone exports / edited
    // images often drop DateTimeOriginal but keep DateTimeDigitized or the
    // IFD0 DateTime ("file modified").
    $dateCandidates = [
        $E['DateTimeOriginal']             ?? null,
        $E['DateTimeDigitized']            ?? null,
        $exif['IFD0']['DateTime']          ?? null,
        $exif['COMPUTED']['DateTimeOriginal'] ?? null,
    ];
    foreach ($dateCandidates as $d) {
        if ($d && preg_match('/\d{4}[:\-]\d{2}[:\-]\d{2}/', $d)) {
            $out['date'] = $d;
            break;
        }
    }
    // No fallback to mtime: if the photo has no EXIF date at all, we show nothing.

    if (!empty($E['UserComment'])) {
        $c = (string)$E['UserComment'];
        $c = str_replace(['ASCII', 'UNICODE'], '', $c);
        $c = preg_replace('/[\x00-\x1F]+/', '', trim($c));
        if ($c !== '') {
            $parts = explode(';', $c);
            $cmt   = $parts[0] ?? '';
            $geo   = $parts[1] ?? '';
            if ($cmt !== '') $out['comment'] = ucfirst($cmt);
            if ($geo !== '') $out['geo']     = $geo;
        }
    }

    // Camera info lives in the IFD0 section, always cheap to expose.
    $IFD0 = $exif['IFD0'] ?? [];
    if (!empty($IFD0['Make']))  $out['make']  = trim((string)$IFD0['Make']);
    if (!empty($IFD0['Model'])) $out['model'] = trim((string)$IFD0['Model']);
    // Marker set by the upload flow when DateTimeOriginal had to be invented.
    if (!empty($IFD0['Software']) && $IFD0['Software'] === 'viewAlbum-autodate') {
        $out['auto_date'] = true;
    }

    if (get_opt('exif_detail', true)) {
        $frac = function ($s) {
            if (!$s || strpos((string)$s, '/') === false) return null;
            list($a, $b) = explode('/', $s, 2);
            $b = (float)$b;
            return $b ? ((float)$a) / $b : null;
        };
        if (($a = $frac($E['FNumber']      ?? null))) $out['aperture'] = round($a, 1);
        if (($s = $frac($E['ExposureTime'] ?? null))) $out['shutter']  = $s;
        if (($f = $frac($E['FocalLength']  ?? null)) && $f != 97) $out['focal'] = round($f);
        if (!empty($E['ISOSpeedRatings']))     $out['iso']     = (int)$E['ISOSpeedRatings'];
        if (!empty($E['ExifImageWidth']))      $out['width']   = (int)$E['ExifImageWidth'];
        if (!empty($E['ExifImageLength']))     $out['height']  = (int)$E['ExifImageLength'];
        if (!empty($exif['FILE']['FileSize'])) $out['size_kb'] = (int)round($exif['FILE']['FileSize'] / 1024);
        if (isset($E['Flash']) && $E['Flash'] != 16) $out['flash'] = (int)$E['Flash'];
    }
    return $out;
}

function exif_orientation($file) {
    if (function_exists('exif_read_data')) {
        $e = @exif_read_data($file, 0, true);
        if (isset($e['IFD0']['Orientation'])) return (int)$e['IFD0']['Orientation'];
        if (isset($e['Orientation']))         return (int)$e['Orientation'];
    }
    return 0;
}

// ---------------------------------------------------------------------------
// Birthday-based age for photos in /<NAME>/ subtrees
// ---------------------------------------------------------------------------

function _days_since_zero($dt) {
    static $jpm = [31,29,31,30,31,30,31,31,30,31,30,31];
    if (strlen((string)$dt) !== 10) return null;
    list($a,$m,$j) = sscanf($dt, '%d:%d:%d');
    $isB = ((($a%4)===0 && ($a%100)!==0) || ($a%400)===0);
    $ab  = floor((($a-1)/4)+1);
    $day = $ab*366 + ($a-$ab)*365;
    for ($i=0; $i<$m-1; $i++) $day += $jpm[$i];
    if ($m>2 && !$isB) $day--;
    return $day + $j;
}

function age_struct($birth, $when) {
    $n1 = _days_since_zero($birth);
    $n2 = _days_since_zero($when);
    if ($n1 === null || $n2 === null) return null;
    $neg = false;
    if ($n2 < $n1) { list($birth,$when) = [$when,$birth]; $neg = true; }
    list($a1,$m1,$j1) = sscanf($birth, '%d:%d:%d');
    list($a2,$m2,$j2) = sscanf($when,  '%d:%d:%d');
    $y = $a2-$a1; $m = $m2-$m1; $d = $j2-$j1;
    if ($d < 0) { $m--; $d += 30; }
    if ($m < 0) { $y--; $m += 12; }
    return ['y'=>$y, 'm'=>$m, 'd'=>$d, 'neg'=>$neg];
}

function age_for_photo($albumPath, $photoDate) {
    global $_global;
    if (!$photoDate) return null;
    $birthdays = $_global['birthdays'] ?? [];
    if (!$birthdays) return null;
    $tmp = strip_order(preg_replace('#^albums/#', '', $albumPath));
    $tmp = str_replace('_', ' ', $tmp);
    foreach ($birthdays as $name => $birth) {
        if (preg_match("#/$name\$#", $tmp)) {
            return age_struct($birth, substr($photoDate, 0, 10));
        }
    }
    return null;
}

// ---------------------------------------------------------------------------
// JSON output (handles Latin-1 -> UTF-8 if needed)
// ---------------------------------------------------------------------------

function _to_utf8($v) {
    if (is_array($v)) {
        $r = [];
        foreach ($v as $k => $val) {
            $rk = is_string($k) ? _to_utf8_str($k) : $k;
            $r[$rk] = _to_utf8($val);
        }
        return $r;
    }
    return is_string($v) ? _to_utf8_str($v) : $v;
}

function _to_utf8_str($s) {
    if ($s === '') return $s;
    if (function_exists('mb_check_encoding') && mb_check_encoding($s, 'UTF-8')) return $s;
    return function_exists('mb_convert_encoding')
         ? mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1')
         : utf8_encode($s);
}

// Convert recursively from (probably UTF-8) inputs to ISO-8859-1.
// Used at admin API intake so what we write to disk stays Latin-1.
function _to_latin1($v) {
    if (is_array($v)) {
        $r = [];
        foreach ($v as $k => $val) {
            $rk = is_string($k) ? _to_latin1_str($k) : $k;
            $r[$rk] = _to_latin1($val);
        }
        return $r;
    }
    return is_string($v) ? _to_latin1_str($v) : $v;
}

function _to_latin1_str($s) {
    if ($s === '') return $s;
    // Only convert if it's clearly UTF-8 (multi-byte chars present).
    if (function_exists('mb_check_encoding') && mb_check_encoding($s, 'UTF-8')) {
        if (function_exists('mb_convert_encoding')) {
            return mb_convert_encoding($s, 'ISO-8859-1', 'UTF-8');
        }
        return utf8_decode($s);
    }
    return $s;  // already not UTF-8 -> assume Latin-1, keep as-is
}

function api_send($data) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode(_to_utf8($data), JSON_UNESCAPED_SLASHES);
    exit;
}

function api_error($msg, $code = 400) {
    http_response_code($code);
    api_send(['error' => $msg]);
}

// Commit pending notes changes at script shutdown.
register_shutdown_function('notes_save');
register_shutdown_function('covers_save');
register_shutdown_function('exif_cache_save');
register_shutdown_function('iptc_cache_save');
