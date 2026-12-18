<?php
// admin_api.php - super-admin only API for managing groups.
//
// Endpoints (require super-admin auth):
//   ?action=groups                     : list all groups (key + summary)
//   ?action=group&key=<k>              : full data for one group
//   ?action=group_save  (POST JSON)    : create or update a group
//   ?action=group_delete (POST JSON)   : delete a group
//   ?action=dir_tree                   : full albums/ directory tree (no count)
//   ?action=global                     : global settings (read)

require __DIR__ . '/bootstrap.php';
require_super();

// Bootstrap auth peut avoir injecte des groupes virtuels (_collection_*, _super)
// dans $_groups pour permettre verif_droits / db_group_path_clause de fonctionner
// quand on s'authentifie via une collection. Cote admin on ne veut JAMAIS les
// voir dans les listes ni dans les checks d'unicite : on les retire ici une
// bonne fois pour toutes (au lieu de filtrer dans chaque endpoint).
foreach (array_keys($_groups) as $_k) {
    if (is_string($_k) && strlen($_k) > 0 && $_k[0] === '_') {
        unset($_groups[$_k]);
    }
}

switch ($_GET['action'] ?? '') {
    case 'groups':       admin_groups();       break;
    case 'group':        admin_group();        break;
    case 'group_save':   admin_group_save();   break;
    case 'group_delete': admin_group_delete(); break;
    case 'dir_tree':     admin_dir_tree();     break;
    case 'global':       admin_global();       break;
    case 'global_save':  admin_global_save();  break;
    case 'icon_upload':  admin_icon_upload();  break;
    case 'unlock':       admin_unlock();       break;
    case 'enter_test_mode': admin_enter_test_mode(); break;
    case 'propagate_opts': admin_propagate_opts(); break;
    case 'collections':       admin_collections();       break;
    case 'collection':        admin_collection();        break;
    case 'collection_save':   admin_collection_save();   break;
    case 'collection_delete': admin_collection_delete(); break;
    case 'geneal_purge':      admin_geneal_purge();      break;
    default:             api_error('unknown action', 404);
}

// ---------------------------------------------------------------------------

function admin_groups() {
    global $_groups;
    $out = [];
    foreach ($_groups as $key => $G) {
        // Skip virtual groups (_super, _collection_*) added by bootstrap auth.
        if (strpos((string)$key, '_') === 0) continue;
        $out[] = [
            'key'         => $key,
            'title'       => $G['title']      ?? $key,
            'user_pass'   => $G['user_pass']  ?? '',
            'admin_pass'  => $G['admin_pass'] ?? '',
            'reps_count'  => count($G['reps'] ?? []),
        ];
    }
    usort($out, function($a, $b){ return strcasecmp($a['key'], $b['key']); });
    api_send(['groups' => $out]);
}

// ---------------------------------------------------------------------------

function admin_group() {
    global $_groups;
    $key = (string)($_GET['key'] ?? '');
    if (!isset($_groups[$key])) api_error('not found', 404);
    api_send(['key' => $key, 'data' => normalize_group($_groups[$key])]);
}

// ---------------------------------------------------------------------------

function admin_group_save() {
    global $_groups, $_global, $BASE_DIR;
    $body = read_json_body();

    $oldKey = (string)($body['old_key'] ?? '');   // empty = new group
    $newKey = clean_key((string)($body['new_key'] ?? ''));
    if ($newKey === '') api_error('invalid key');

    $data = $body['data'] ?? [];
    if (!is_array($data)) api_error('invalid data');

    // Validate / sanitize incoming fields
    $g = normalize_group_input($data);

    // Conflict check on rename / create
    if ($oldKey !== $newKey && isset($_groups[$newKey])) {
        api_error("key '$newKey' already exists", 409);
    }
    // Reject if user_pass collides with another group's user_pass or with super
    $v = $g['user_pass'] ?? '';
    if ($v !== '' && super_pass_ok($v)) {
        api_error('this password is reserved, choose another', 409);
    }
    foreach ($_groups as $k => $G) {
        if ($k === $oldKey) continue;
        if ($v !== '' && ($G['user_pass'] ?? '') === $v) {
            api_error("password '$v' already used by '$k'", 409);
        }
    }

    // Apply
    if ($oldKey !== '' && isset($_groups[$oldKey]) && $oldKey !== $newKey) {
        unset($_groups[$oldKey]);
    }
    $_groups[$newKey] = $g;

    if (!write_php_config("$BASE_DIR/config/groups.php", $_groups)) {
        api_error('cannot write groups.php', 500);
    }
    api_send(['ok' => true, 'key' => $newKey]);
}

// ---------------------------------------------------------------------------

function admin_group_delete() {
    global $_groups, $BASE_DIR;
    $body = read_json_body();
    $key  = (string)($body['key'] ?? '');
    if (!isset($_groups[$key])) api_error('not found', 404);
    unset($_groups[$key]);
    if (!write_php_config("$BASE_DIR/config/groups.php", $_groups)) {
        api_error('cannot write groups.php', 500);
    }
    api_send(['ok' => true]);
}

// Parcourt tous les groupes, retire de geneal_roots / geneal_forbidden
// les dirs qui ne sont plus dans geneal_persons (orphelins). Recalcule
// reps pour les albums genealogiques impactes. Ecrit groups.php une seule
// fois si quelque chose a change.
function admin_geneal_purge() {
    global $_groups, $BASE_DIR;
    $persons = function_exists('geneal_persons') ? geneal_persons() : [];
    $removed = 0;          // entrees retirees
    $touchedGroups = [];   // cles des groupes modifies
    foreach ($_groups as $gk => $G) {
        if (strpos((string)$gk, '_') === 0) continue;  // groupes virtuels
        $changed = false;
        foreach (['geneal_roots', 'geneal_forbidden'] as $opt) {
            $list = isset($G['opts'][$opt]) ? (array)$G['opts'][$opt] : [];
            if (!$list) continue;
            $kept = [];
            foreach ($list as $d) {
                if (isset($persons[$d])) $kept[] = $d;
                else                     $removed++;
            }
            if (count($kept) !== count($list)) {
                $_groups[$gk]['opts'][$opt] = $kept;
                $changed = true;
            }
        }
        if ($changed) {
            $touchedGroups[] = $gk;
            $opts = $_groups[$gk]['opts'];
            if (!empty($opts['geneal_tree']) && !empty($opts['geneal_roots'])) {
                $reach = geneal_reachable_dirs(
                    (array)$opts['geneal_roots'],
                    (array)($opts['geneal_forbidden'] ?? [])
                );
                $reps = [];
                foreach ($reach as $rd) {
                    $reps[] = (strncmp($rd, 'albums/', 7) === 0) ? substr($rd, 7) : $rd;
                }
                $_groups[$gk]['reps'] = $reps;
            }
        }
    }
    if ($touchedGroups) {
        if (!write_php_config("$BASE_DIR/config/groups.php", $_groups)) {
            api_error('cannot write groups.php', 500);
        }
    }
    api_send([
        'ok'            => true,
        'removed'       => $removed,
        'groups_clean'  => count($touchedGroups),
        'groups'        => $touchedGroups,
    ]);
}

// ---------------------------------------------------------------------------

function admin_dir_tree() {
    api_send(['tree' => walk_dirs('albums')]);
}

function walk_dirs($dir) {
    $out = [];
    if (!is_dir($dir)) return $out;
    $dh = @opendir($dir);
    if (!$dh) return $out;
    while (false !== ($f = readdir($dh))) {
        if ($f === '.' || $f === '..' || $f === 'm' || substr($f, 0, 1) === '.' || substr($f, 0, 1) === '@' || dir_ignored($f)) continue;
        $full = "$dir/$f";
        if (!is_dir($full)) continue;
        // Admin picker shows the raw filesystem name (just strip the ordering
        // prefix "NN:"), keeping underscores intact for clarity.
        $out[] = [
            'name' => preg_replace('#^[0-9]+:#', '', $f),
            'rel'  => substr($full, strlen('albums/')),  // path relative to albums/
            'path' => $full,                              // path complet avec prefixe albums/
            'kids' => walk_dirs($full),
        ];
    }
    closedir($dh);
    usort($out, function($a, $b){ return strcasecmp($a['rel'], $b['rel']); });
    return $out;
}

// ---------------------------------------------------------------------------

function admin_global() {
    global $_global;
    api_send([
        'super_admin_pass' => '',  // hache : jamais renvoye, champ vide = inchange
        'mail'            => $_global['mail']             ?? '',
        'video_ext'        => $_global['video_ext']        ?? [],
        'thumb_widths'     => $_global['thumb_widths']     ?? [240, 400, 600, 1600],
        'default_opts'     => normalize_opts($_global['default_opts'] ?? []),
        'birthdays'        => $_global['birthdays']        ?? [],
        'upload_max_w'     => (int)($_global['upload_max_w'] ?? 1200),
        'upload_max_h'     => (int)($_global['upload_max_h'] ?? 1000),
        'resize_mode'      => (($_global['resize_mode'] ?? 'height') === 'longest') ? 'longest' : 'height',
        'albums_dir'       => albums_dir_current(),
    ]);
}

// ---------------------------------------------------------------------------
// Dossier des photos : viewAlbum lit toujours BASE_DIR/albums. Pour des photos
// rangees ailleurs (autre dossier partage, autre disque), albums est un lien
// symbolique vers leur dossier. Le lien fait foi : rien n'est stocke en config.
// ---------------------------------------------------------------------------

// Cible du lien albums, ou '' si albums est un vrai dossier (ou absent).
function albums_dir_current() {
    global $BASE_DIR;
    $link = "$BASE_DIR/albums";
    return is_link($link) ? (string)@readlink($link) : '';
}

// Fait pointer albums vers $target. Renvoie un message pour l'admin, ou ''
// si rien n'a change. Appelle api_error() en cas de probleme.
function albums_dir_set($target) {
    global $BASE_DIR;
    $target = trim(str_replace('\\', '/', (string)$target));
    // read_json_body() a tout converti en Latin-1 ; les noms de fichiers du
    // serveur sont en UTF-8 (ex : un dossier avec accents).
    if (function_exists('mb_check_encoding') && !mb_check_encoding($target, 'UTF-8')) {
        $target = mb_convert_encoding($target, 'UTF-8', 'ISO-8859-1');
    }
    if (strlen($target) > 1) $target = rtrim($target, '/');
    // Vide ou identique : on ne touche a rien (jamais de suppression du lien
    // existant par un simple champ vide).
    if ($target === '' || $target === albums_dir_current()) return '';

    if (!preg_match('#^(/|[A-Za-z]:/)#', $target)) {
        api_error("Dossier des photos : indiquez un chemin complet sur le serveur, "
                . "par exemple /volume1/Photo/ALBUMS.");
    }
    if (!@is_dir($target) || !@is_readable($target)) {
        api_error("Dossier des photos introuvable ou illisible par le serveur web : $target. "
                . "V\u{e9}rifiez le chemin (vu depuis le serveur, pas depuis Windows), "
                . "les droits du dossier, et que le r\u{e9}glage open_basedir de PHP l'autorise.");
    }
    $base = @realpath($BASE_DIR);
    $real = @realpath($target);
    if ($base && $real && ($real === $base || strpos($real . '/', $base . '/') === 0)) {
        api_error("Dossier des photos : il doit \u{ea}tre en dehors du dossier de viewAlbum.");
    }
    if (!function_exists('symlink')) {
        api_error("Ce serveur PHP ne permet pas de cr\u{e9}er des liens (fonction symlink d\u{e9}sactiv\u{e9}e).");
    }

    $link = "$BASE_DIR/albums";
    $old  = is_link($link) ? (string)@readlink($link) : null;
    if ($old === null && file_exists($link)) {
        // Vrai dossier : on ne le remplace que s'il est vide.
        $entries = is_dir($link) ? array_diff((array)@scandir($link), ['.', '..']) : ['?'];
        if ($entries || !@rmdir($link)) {
            api_error("Le dossier albums/ de viewAlbum existe d\u{e9}j\u{e0} et contient des fichiers : "
                    . "d\u{e9}placez-les dans $target (ou videz-le), puis recommencez.");
        }
    }
    if ($old !== null && !@unlink($link)) {
        api_error("Impossible de remplacer le lien albums : le dossier de viewAlbum "
                . "doit \u{ea}tre accessible en \u{e9}criture par le serveur web.");
    }
    if (!@symlink($target, $link)) {
        if ($old !== null) @symlink($old, $link);  // on remet l'ancien lien
        api_error("Impossible de cr\u{e9}er le lien albums vers $target "
                . "(droits d'\u{e9}criture du dossier de viewAlbum, ou liens interdits sur ce serveur).");
    }
    return "Les photos sont maintenant lues dans $target. "
         . "Pensez \u{e0} relancer l'indexation (onglet Base de donn\u{e9}es).";
}

function admin_global_save() {
    global $_global, $BASE_DIR;
    $body = read_json_body();
    $g = is_array($body['data'] ?? null) ? $body['data'] : [];

    // Sanitize
    // Champ vide = garder le mot de passe actuel ; sinon on stocke son hash.
    $newPass = trim_str($g['super_admin_pass'] ?? '', 64);
    $newPass = $newPass === '' ? (string)($_global['super_admin_pass'] ?? '')
                               : password_hash($newPass, PASSWORD_DEFAULT);
    if ($newPass === '') api_error('super_admin_pass cannot be empty');

    $videoExt = [];
    foreach ((array)($g['video_ext'] ?? []) as $ext) {
        $ext = strtoupper(trim((string)$ext));
        if ($ext !== '' && $ext[0] !== '.') $ext = '.' . $ext;
        if (preg_match('/^\.[A-Z0-9]{2,5}$/', $ext)) $videoExt[] = $ext;
    }
    $videoExt = array_values(array_unique($videoExt));

    $birthdays = [];
    foreach ((array)($g['birthdays'] ?? []) as $name => $date) {
        $name = trim_str($name, 80);
        $date = trim_str($date, 10);
        if ($name !== '' && preg_match('/^\d{4}:\d{2}:\d{2}$/', $date)) {
            $birthdays[$name] = $date;
        }
    }

    $newGlobal = [
        'super_admin_pass' => $newPass,
        'mail'             => trim_str($g['mail'] ?? '', 200),
        'video_ext'        => $videoExt,
        'thumb_widths'     => [240, 400, 600, 1600],
        'default_opts'     => normalize_opts($g['default_opts'] ?? []),
        'birthdays'        => $birthdays,
        'upload_max_w'     => clamp_int($g['upload_max_w'] ?? 1200, 100, 8000),
        'upload_max_h'     => clamp_int($g['upload_max_h'] ?? 1000, 100, 8000),
        'resize_mode'      => (($g['resize_mode'] ?? 'height') === 'longest') ? 'longest' : 'height',
    ];
    // Dossier des photos d'abord : en cas d'erreur, rien n'est enregistre.
    $albumsMsg = array_key_exists('albums_dir', $g) ? albums_dir_set($g['albums_dir']) : '';
    if (!write_php_config("$BASE_DIR/config/global.php", $newGlobal)) {
        api_error('cannot write global.php', 500);
    }
    api_send(['ok' => true, 'albums_msg' => $albumsMsg]);
}

// Pre-set the admin-unlocked flag for a target group so the next request
// (e.g. opening the viewer in another tab) lands in admin mode.
function admin_unlock() {
    global $_groups;
    $key = (string)($_GET['key'] ?? '');
    if (!isset($_groups[$key])) api_error('not found', 404);
    if (!isset($_SESSION['admin_unlocked'])) $_SESSION['admin_unlocked'] = [];
    $_SESSION['admin_unlocked'][$key] = true;
    api_send(['ok' => true]);
}

// Active le mode "test viewer" : la session passe en mode utilisateur du
// groupe choisi (perd les droits super temporairement) pour voir le contenu
// comme un utilisateur ordinaire. Le flag est efface des que l'admin se
// reconnecte avec le pass super.
function admin_enter_test_mode() {
    $_SESSION['test_mode'] = true;
    api_send(['ok' => true]);
}

// Replace the opts of every group with the supplied opts. Used by the
// "Copier les options sur tous les groupes" action.
function admin_propagate_opts() {
    global $_groups, $BASE_DIR;
    $body = read_json_body();
    $opts = is_array($body['opts'] ?? null) ? $body['opts'] : [];
    $skip = (string)($body['skip'] ?? '');  // optional: don't overwrite source group
    $opts = normalize_opts($opts);

    $count = 0;
    foreach ($_groups as $k => $g) {
        if ($k === $skip) continue;
        if (!is_array($g)) continue;
        $_groups[$k]['opts'] = $opts;
        $count++;
    }
    if (!write_php_config("$BASE_DIR/config/groups.php", $_groups)) {
        api_error('cannot write groups.php', 500);
    }
    api_send(['ok' => true, 'count' => $count]);
}

function admin_icon_upload() {
    global $BASE_DIR;
    if (empty($_FILES['icon'])) api_error('no file');
    $f = $_FILES['icon'];
    if ($f['error'] !== UPLOAD_ERR_OK) api_error('upload error');
    $info = @getimagesize($f['tmp_name']);
    if (!$info) api_error('not an image');
    if (!in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF], true)) {
        api_error('jpg/png/gif only');
    }
    if (!@move_uploaded_file($f['tmp_name'], "$BASE_DIR/favicon.jpg")) {
        api_error('move failed', 500);
    }
    @chmod("$BASE_DIR/favicon.jpg", 0666);
    api_send(['ok' => true]);
}

// ===========================================================================
// Helpers
// ===========================================================================

function read_json_body() {
    $raw = file_get_contents('php://input');
    $j   = json_decode($raw, true);
    if (!is_array($j)) api_error('invalid JSON body');
    // JSON over the wire is UTF-8; convert to Latin-1 so what we write to disk
    // stays consistent with the rest of config/*.php.
    return _to_latin1($j);
}

function clean_key($k) {
    $k = trim($k);
    $k = preg_replace('#[^A-Za-z0-9_\-]#', '', $k);
    return substr($k, 0, 64);
}

// Build canonical group structure with all fields filled in.
function normalize_group($G) {
    return [
        'title'          => (string)($G['title']      ?? ''),
        'user_pass'      => (string)($G['user_pass']  ?? ''),
        'reps'           => array_values((array)($G['reps']           ?? [])),
        'reps_interdits' => array_values((array)($G['reps_interdits'] ?? [])),
        'opts'           => normalize_opts($G['opts'] ?? []),
    ];
}

// Same, but for incoming data (sanitize strings, clamp numbers).
// Note: admin_pass per group is deprecated. We don't write it any more
// (admin elevation goes through global super_admin_pass via auth_admin).
function normalize_group_input($d) {
    $opts = normalize_opts_input($d['opts'] ?? []);
    // En mode genealogie : reps & reps_interdits sont calcules automatiquement
    // depuis les personnes accessibles via les relations (BFS depuis chaque
    // geneal_roots). Le visiteur a acces a TOUS les dossiers des personnes
    // de l'arbre, et rien d'autre.
    if (!empty($opts['geneal_tree']) && !empty($opts['geneal_roots'])) {
        $reachable = geneal_reachable_dirs(
            (array)$opts['geneal_roots'],
            (array)($opts['geneal_forbidden'] ?? [])
        );
        // Strip prefixe 'albums/' pour la convention reps utilisee partout.
        $reps = [];
        foreach ($reachable as $rd) {
            if (strncmp($rd, 'albums/', 7) === 0) $reps[] = substr($rd, 7);
            else                                   $reps[] = $rd;
        }
        return [
            'title'          => trim_str($d['title'] ?? '', 80),
            'user_pass'      => trim_str($d['user_pass']  ?? '', 64),
            'reps'           => $reps,
            'reps_interdits' => [],
            'opts'           => $opts,
        ];
    }
    return [
        'title'          => trim_str($d['title'] ?? '', 80),
        'user_pass'      => trim_str($d['user_pass']  ?? '', 64),
        'reps'           => clean_path_list($d['reps']           ?? []),
        'reps_interdits' => clean_path_list($d['reps_interdits'] ?? []),
        'opts'           => $opts,
    ];
}

// geneal_reachable_dirs() est definie dans bootstrap.php (partagee entre
// api.php et admin_api.php).

function trim_str($v, $max = 200) {
    $v = (string)($v ?? '');
    $v = preg_replace('/[\x00-\x1F]+/', '', $v);
    return mb_substr(trim($v), 0, $max);
}

function clean_path_list($a) {
    if (!is_array($a)) return [];
    $out = [];
    foreach ($a as $p) {
        $p = (string)$p;
        $p = trim($p);
        if ($p === '') continue;
        // forbid traversal, leading slash, backslash
        if ($p[0] === '/' || strpos($p, '..') !== false || strpos($p, '\\') !== false) continue;
        // strip trailing slash
        $p = rtrim($p, '/');
        $out[] = $p;
    }
    return array_values(array_unique($out));
}

function normalize_opts($o) {
    // Backward-compat from intermediate booleans
    if (!isset($o['paDate']) && isset($o['show_dates'])) {
        $o['paDate'] = $o['show_dates'] ? 0 : 2;
    }
    if (!isset($o['paNew']) && isset($o['show_new'])) {
        $o['paNew'] = $o['show_new'] ? 0 : 1;
    }
    // Derive new independent date/age booleans from legacy paDate if absent.
    //   paDate=0 -> date on, age off
    //   paDate=1 -> date off, age on
    //   paDate=2 -> both off
    if (!isset($o['show_date']) || !isset($o['show_age'])) {
        $pd = $o['paDate'] ?? 0;
        if (!isset($o['show_date'])) $o['show_date'] = ($pd === 0);
        if (!isset($o['show_age']))  $o['show_age']  = ($pd === 1);
    }
    return [
        'sort'        => strtoupper((string)($o['sort'] ?? 'ASC')) === 'DESC' ? 'DESC' : 'ASC',
        'note_min'    => clamp_int($o['note_min']  ?? 0, 0, 5),
        // paNew: 0=show NEW badges, 1=hide
        'paNew'       => clamp_int($o['paNew']  ?? 0, 0, 1),
        // Spacing between tiles + border around each tile.
        'gap_miniature'    => clamp_int($o['gap_miniature']    ?? $o['marge_min'] ?? 4,  0, 60),
        'border_miniature' => clamp_int($o['border_miniature'] ?? 0,  0, 40),
        'border_view'      => clamp_int($o['border_view']      ?? $o['marge_max'] ?? 0, 0, 80),
        'border_color'     => preg_match('/^#[0-9a-fA-F]{3,8}$/', (string)($o['border_color'] ?? '')) ? $o['border_color'] : '#FFFFFF',
        'border_radius'    => clamp_int($o['border_radius'] ?? 4, 0, 40),
        'thumb_max'   => clamp_int($o['thumb_max'] ?? 240, 80, 600),
        'layout'      => in_array($o['layout'] ?? 'masonry', ['masonry','justified','square'], true) ? ($o['layout'] ?? 'masonry') : 'masonry',
        'skin'        => preg_replace('/[^a-z0-9_\-]/i', '', (string)($o['skin'] ?? 'dark')) ?: 'dark',
        'timeline'    => (bool)($o['timeline']  ?? false),
        'map'         => (bool)($o['map']       ?? false),
        'filter'      => (bool)($o['filter']    ?? false),
        'exif'        => (bool)($o['exif']      ?? $o['iptc'] ?? true),
        'zip'         => (bool)($o['zip']      ?? false),
        'user_sort'   => (bool)($o['user_sort'] ?? false),
        // Verrouille le filtre par mots-cles sur l'album du groupe (masque
        // l'option "toute la base" et refuse all=1 cote serveur).
        'filter_album_only' => (bool)($o['filter_album_only'] ?? false),
        // Mots-cles IPTC obligatoires : seules les photos portant tous ces
        // mots-cles seront visibles. Stocke comme array de strings.
        'mandatory_kw' => (function ($v) {
            if (is_array($v)) {
                return array_values(array_filter(array_map(function ($s) { return trim((string)$s); }, $v)));
            }
            return array_values(array_filter(array_map('trim', explode(',', (string)$v))));
        })($o['mandatory_kw'] ?? []),
        'tt_filename' => (bool)($o['tt_filename'] ?? $o['show_filename'] ?? true),
        'tt_date'     => (bool)($o['tt_date']     ?? $o['show_date'] ?? true),
        'tt_age'      => (bool)($o['tt_age']      ?? $o['show_age']  ?? true),
        'tt_note'     => (bool)($o['tt_note']     ?? true),
        'tt_iptc'     => (bool)($o['tt_iptc']     ?? false),
        'tt_url'      => (bool)($o['tt_url']      ?? false),
        // Genealogie : si active, l'album affiche un arbre a partir d'une ou
        // plusieurs personnes definies en config/genealogy.php. Les `reps`
        // (acces aux dossiers) sont auto-calcules depuis les personnes
        // accessibles via les relations - donc ce mode est mutuellement
        // exclusif avec la gestion manuelle des reps.
        //   geneal_roots     : personnes de depart pour le BFS
        //   geneal_forbidden : personnes a exclure (elles + leur descendance
        //                      par effet de coupe du graphe)
        'geneal_tree'      => (bool)($o['geneal_tree'] ?? false),
        // Filtre les entrees orphelines : un dir reference ici mais qui
        // n'existe plus dans geneal_persons (personne supprimee) doit etre
        // ignore pour ne pas s'afficher en "toto (?)" dans l'editeur.
        // O(N) lookups sur un hash deja en memoire : cout negligeable.
        'geneal_roots'     => geneal_filter_known($o['geneal_roots'] ?? $o['geneal_root'] ?? []),
        'geneal_forbidden' => geneal_filter_known($o['geneal_forbidden'] ?? []),
        // Layout manuel de l'arbre (drag & drop dans le viewer admin) :
        // map { gen_int -> [ dir | "" ] }. "" = spacer (case vide d'une
        // largeur de carte). Les gens non listes pour leur gen sont places
        // automatiquement en fin de rangee. Filtre les dirs inconnus.
        'geneal_layout'    => geneal_normalize_layout($o['geneal_layout'] ?? []),
    ];
}

// Normalise un layout manuel : enleve les dirs inconnus, garde les "" (spacers),
// enleve les entrees vides en fin de rangee, et enleve les rangees devenues
// entierement vides apres filtrage.
function geneal_normalize_layout($raw) {
    if (!is_array($raw)) return [];
    $persons = function_exists('geneal_persons') ? geneal_persons() : [];
    $out = [];
    foreach ($raw as $g => $slots) {
        if (!is_array($slots)) continue;
        $g = (int)$g;
        $clean = [];
        foreach ($slots as $s) {
            $s = trim((string)$s);
            if ($s === '') { $clean[] = ''; continue; }
            if (isset($persons[$s])) $clean[] = $s;
            // dir orphelin (personne supprimee) -> on retire silencieusement
        }
        // Trim trailing spacers
        while (!empty($clean) && end($clean) === '') array_pop($clean);
        if (!$clean) continue;
        $out[$g] = array_values($clean);
    }
    return $out;
}

function geneal_filter_known($v) {
    if (is_array($v)) {
        $list = array_values(array_filter(array_map(function ($s) {
            return trim((string)$s);
        }, $v)));
    } else {
        $list = array_values(array_filter(array_map('trim', explode(',', (string)$v))));
    }
    if (!$list) return [];
    $persons = function_exists('geneal_persons') ? geneal_persons() : [];
    if (!$persons) return $list;  // pas de filtre si DB persons vide (safeguard)
    $out = [];
    foreach ($list as $dir) {
        if (isset($persons[$dir])) $out[] = $dir;
    }
    return $out;
}

function normalize_opts_input($o) {
    return normalize_opts(is_array($o) ? $o : []);
}

function clamp_int($v, $min, $max) {
    $v = (int)$v;
    if ($v < $min) return $min;
    if ($v > $max) return $max;
    return $v;
}

// ===========================================================================
// Collections d'albums (config/collections.php)
// ===========================================================================

function admin_collections() {
    global $_collections;
    $out = [];
    foreach ($_collections as $key => $C) {
        $out[] = [
            'key'         => $key,
            'title'       => (string)($C['title'] ?? $key),
            'description' => (string)($C['description'] ?? ''),
            'groups'      => array_values((array)($C['groups'] ?? [])),
        ];
    }
    api_send($out);
}

function admin_collection() {
    global $_collections;
    $key = $_GET['key'] ?? '';
    if (!isset($_collections[$key])) api_error('collection not found', 404);
    $C = $_collections[$key];
    api_send([
        'key'         => $key,
        'title'       => (string)($C['title'] ?? $key),
        'user_pass'   => (string)($C['user_pass'] ?? ''),
        'description' => (string)($C['description'] ?? ''),
        'groups'      => array_values((array)($C['groups'] ?? [])),
    ]);
}

function admin_collection_save() {
    global $_collections, $_groups;
    $body = read_json_body();

    $key = trim((string)($body['key'] ?? ''));
    if ($key === '' || !preg_match('/^[A-Za-z0-9_\-]+$/', $key)) {
        api_error('cle invalide (alphanum, _, -)');
    }
    $oldKey = trim((string)($body['old_key'] ?? ''));

    $title = trim((string)($body['title'] ?? ''));
    if ($title === '') api_error('titre requis');
    $userPass = trim((string)($body['user_pass'] ?? ''));
    if ($userPass === '') api_error('mot de passe requis');

    // Verifie unicite du mot de passe (parmi groupes ET autres collections).
    // Skip virtual groups (_collection_*, _super) ajoutes par bootstrap.
    foreach ($_groups as $gk => $G) {
        if (strpos((string)$gk, '_') === 0) continue;
        if (($G['user_pass'] ?? '') === $userPass) {
            api_error('mot de passe deja utilise par le groupe "' . $gk . '"');
        }
    }
    foreach ($_collections as $ck => $C) {
        if ($ck === $oldKey) continue;
        if (($C['user_pass'] ?? '') === $userPass) {
            api_error('mot de passe deja utilise par la collection "' . $ck . '"');
        }
    }

    $description = trim((string)($body['description'] ?? ''));
    $groups = array_values(array_filter(array_map('strval', (array)($body['groups'] ?? []))));
    // Filtre les cles inexistantes
    $groups = array_values(array_filter($groups, function ($g) use ($_groups) {
        return isset($_groups[$g]);
    }));

    // Renommage : si oldKey existe et differe de la nouvelle cle, on supprime
    // l'ancienne entree.
    if ($oldKey !== '' && $oldKey !== $key && isset($_collections[$oldKey])) {
        unset($_collections[$oldKey]);
    }

    $_collections[$key] = [
        'title'       => $title,
        'user_pass'   => $userPass,
        'description' => $description,
        'groups'      => $groups,
    ];

    if (!save_collections()) api_error('echec ecriture config/collections.php', 500);
    api_send(['ok' => true, 'key' => $key]);
}

function admin_collection_delete() {
    global $_collections;
    $body = read_json_body();
    $key  = (string)($body['key'] ?? '');
    if (!isset($_collections[$key])) api_error('collection not found', 404);
    unset($_collections[$key]);
    if (!save_collections()) api_error('echec ecriture config/collections.php', 500);
    api_send(['ok' => true]);
}

function save_collections() {
    global $_collections, $BASE_DIR;
    return write_php_config("$BASE_DIR/config/collections.php", $_collections);
}
