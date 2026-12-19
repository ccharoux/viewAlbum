<?php
// api.php - viewAlbum 2026 public JSON API.
//
// Endpoints (require ?p=<password> in URL or already in session):
//   ?action=info                          : current group info & options
//   ?action=tree                          : full directory tree (filtered by perms)
//   ?action=list&d=albums/...             : photos in directory (lightweight)
//   ?action=photo&f=<file>                : full metadata for ONE photo
//   ?action=rate&f=<file>&n=1..5  (POST)  : set rating (admin only)
//   ?action=note_min&n=1..5               : change session minimum rating filter

require __DIR__ . '/bootstrap.php';
require_auth();

switch ($_GET['action'] ?? '') {
    case 'info':         action_info();      break;
    case 'tree':         action_tree();      break;
    case 'list':         action_list();      break;
    case 'frise':        action_frise();     break;
    case 'iptc_kw':      action_iptc_kw();   break;
    case 'photo':        action_photo();     break;
    case 'rate':         action_rate();      break;
    case 'note_min':     action_note_min();  break;
    case 'auth_admin':   action_auth_admin();   break;
    case 'logout_admin': action_logout_admin(); break;
    case 'delete_photo': action_delete_photo(); break;
    case 'move_photo':   action_move_photo();   break;
    case 'rotate_photo': action_rotate_photo(); break;
    case 'upload_photo': action_upload_photo(); break;
    case 'bulk_delete':  action_bulk_delete();  break;
    case 'bulk_move':    action_bulk_move();    break;
    case 'bulk_copy':    action_bulk_copy();    break;
    case 'bulk_rate':    action_bulk_rate();    break;
    case 'set_exif_date':action_set_exif_date();break;
    case 'create_subdir':action_create_subdir();break;
    case 'link_browse':  action_link_browse();  break;
    case 'video_link':   action_video_link();   break;
    case 'rename_dir':   action_rename_dir();   break;
    case 'delete_dir':   action_delete_dir();   break;
    case 'set_text':     action_set_text();     break;
    case 'set_cover':    action_set_cover();    break;
    case 'unset_cover':  action_unset_cover();  break;
    case 'cover_ancestors': action_cover_ancestors(); break;
    case 'gps':          action_gps();           break;
    case 'set_gps':      action_set_gps();       break;
    case 'upload_cover': action_upload_cover(); break;
    case 'admin_reindex':action_admin_reindex();break;
    case 'admin_reindex_start': action_admin_reindex_start(); break;
    case 'admin_reindex_chunk': action_admin_reindex_chunk(); break;
    case 'admin_reindex_finalize': action_admin_reindex_finalize(); break;
    case 'admin_index_stats': action_admin_index_stats(); break;
    case 'admin_resize_scan': action_admin_resize_scan(); break;
    case 'admin_resize_chunk': action_admin_resize_chunk(); break;
    case 'admin_thumbs_scan': action_admin_thumbs_scan(); break;
    case 'admin_thumbs_chunk': action_admin_thumbs_chunk(); break;
    case 'admin_thumbs_clear': action_admin_thumbs_clear(); break;
    case 'admin_transcode_clear': action_admin_transcode_clear(); break;
    case 'admin_transcode_stats': action_admin_transcode_stats(); break;
    case 'reindex_dir':           action_reindex_dir();           break;
    case 'geneal_list':           action_geneal_list();           break;
    case 'geneal_view':           action_geneal_view();           break;
    case 'geneal_save_person':    action_geneal_save_person();    break;
    case 'geneal_remove_person':  action_geneal_remove_person();  break;
    case 'geneal_save_keyword':   action_geneal_save_keyword();   break;
    case 'geneal_remove_keyword': action_geneal_remove_keyword(); break;
    case 'geneal_set_relation':   action_geneal_set_relation();   break;
    case 'geneal_remove_relation':action_geneal_remove_relation();break;
    case 'geneal_layout_save':    action_geneal_layout_save();    break;
    case 'collection':   action_collection();   break;
    case 'search_kw':    action_search_kw();    break;
    case 'share_create': action_share_create(); break;
    default:             api_error('unknown action', 404);
}

// ---------------------------------------------------------------------------
// SQLite index : reindexation complete (super-admin uniquement). Walk tout
// albums/, importe les anciens caches si presents, repeuple la DB.

function action_admin_reindex() {
    global $_super;
    if (!$_super && empty($_SESSION['ever_super'])) api_error('super-admin required', 403);
    if (!db_available()) api_error('pdo_sqlite indisponible sur ce serveur', 500);
    @set_time_limit(0);
    $stats = index_full_rebuild();
    api_send($stats);
}

function action_admin_reindex_start() {
    global $_super;
    if (!$_super && empty($_SESSION['ever_super'])) api_error('super-admin required', 403);
    if (!db_available()) api_error('pdo_sqlite indisponible sur ce serveur', 500);
    api_send(index_rebuild_start());
}

function action_admin_reindex_chunk() {
    global $_super;
    if (!$_super && empty($_SESSION['ever_super'])) api_error('super-admin required', 403);
    if (!db_available()) api_error('pdo_sqlite indisponible sur ce serveur', 500);
    @set_time_limit(0);
    @ini_set('memory_limit', '512M');
    // Capture les erreurs fatales (memoire, timeout) pour renvoyer du JSON
    // exploitable cote client au lieu d'un 500 HTML.
    register_shutdown_function(function () {
        $err = error_get_last();
        if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
            if (!headers_sent()) {
                http_response_code(500);
                header('Content-Type: application/json');
            }
            echo json_encode([
                'error' => 'PHP fatal: ' . $err['message']
                          . ' @ ' . basename($err['file']) . ':' . $err['line'],
                'fatal' => true,
            ]);
        }
    });
    $batch = max(50, min(2000, (int)($_GET['batch'] ?? 300)));
    api_send(index_rebuild_chunk($batch));
}

function action_admin_reindex_finalize() {
    global $_super;
    if (!$_super && empty($_SESSION['ever_super'])) api_error('super-admin required', 403);
    if (!db_available()) api_error('pdo_sqlite indisponible sur ce serveur', 500);
    api_send(index_rebuild_finalize());
}

// Helper : determine le sens de tri effectif. Si l'option user_sort est
// activee ET l'utilisateur a pousse ?sort=ASC|DESC, on respecte son choix.
// Sinon : sort fixe par l'admin de l'album.
function effective_sort() {
    $admin = strtoupper((string)get_opt('sort', 'ASC'));
    $admin = ($admin === 'DESC') ? 'DESC' : 'ASC';
    if (!get_opt('user_sort', false)) return $admin;
    $u = strtoupper((string)($_GET['sort'] ?? ''));
    if ($u === 'ASC' || $u === 'DESC') return $u;
    return $admin;
}

// Detecte les photos qui depassent upload_max_h (hauteur ou plus grand cote
// selon resize_mode). Renvoie
// le compte et l'image la plus grosse (pour donner une idee a l'admin).
function action_admin_resize_scan() {
    global $_super, $_global;
    if (!$_super && empty($_SESSION['ever_super'])) api_error('super-admin required', 403);
    if (!db_available()) api_error('pdo_sqlite indisponible', 500);
    $db = db_get();
    if (!$db) api_error('SQLite indispo', 500);

    $maxH = (int)($_global['upload_max_h'] ?? 1000);
    // Detection : (a) hauteur ou plus grand cote d'affichage > maxH (a reduire) OU (b) orientation
    // EXIF != 1 (a "baker" dans les pixels). maybe_resize fait les deux dans
    // la meme passe.
    $whereDetect = "is_video=0 AND is_document=0 AND (
        (" . resize_too_big_sql() . ")
        OR (orientation IS NOT NULL AND orientation > 1)
    )";

    $st = $db->prepare("SELECT COUNT(*) FROM photo WHERE $whereDetect");
    $st->execute([$maxH]);
    $count = (int)$st->fetchColumn();

    // Compteurs detailles pour informer l'utilisateur.
    $stBoth = $db->prepare("SELECT
        SUM(CASE WHEN " . resize_too_big_sql() . " THEN 1 ELSE 0 END) AS too_big,
        SUM(CASE WHEN orientation > 1 THEN 1 ELSE 0 END) AS rotated
        FROM photo WHERE is_video=0 AND is_document=0
          AND ((" . resize_too_big_sql() . ") OR (orientation > 1))");
    $stBoth->execute([$maxH, $maxH]);
    $details = $stBoth->fetch(PDO::FETCH_ASSOC) ?: ['too_big' => 0, 'rotated' => 0];

    // Echantillon : le plus gros candidat
    $sample = null;
    if ($count > 0) {
        $st = $db->prepare("SELECT path, width, height, disp_h, orientation FROM photo
            WHERE $whereDetect
            ORDER BY (width * height) DESC LIMIT 1");
        $st->execute([$maxH]);
        $sample = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    api_send([
        'count'   => $count,
        'too_big' => (int)$details['too_big'],
        'rotated' => (int)$details['rotated'],
        'max_h'   => $maxH,
        'sample'  => $sample,
    ]);
}

// Redimensionne un lot de photos. Renvoie {processed, remaining, done}.
function action_admin_resize_chunk() {
    global $_super, $_global, $BASE_DIR;
    if (!$_super && empty($_SESSION['ever_super'])) api_error('super-admin required', 403);
    if (!db_available()) api_error('pdo_sqlite indisponible', 500);
    $db = db_get();
    if (!$db) api_error('SQLite indispo', 500);
    @set_time_limit(0);
    @ini_set('memory_limit', '512M');

    $maxH = (int)($_global['upload_max_h'] ?? 1000);
    $batch = max(5, min(100, (int)($_GET['batch'] ?? 20)));

    // Meme detection que scan : trop grandes OU rotation EXIF a baker.
    $whereDetect = "is_video=0 AND is_document=0 AND (
        (" . resize_too_big_sql() . ")
        OR (orientation IS NOT NULL AND orientation > 1)
    )";
    $st = $db->prepare("SELECT path, width, height FROM photo
        WHERE $whereDetect
        ORDER BY (width * height) DESC LIMIT ?");
    $st->bindValue(1, $maxH, PDO::PARAM_INT);
    $st->bindValue(2, $batch, PDO::PARAM_INT);
    $st->execute();
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    $processed = 0;
    $errors = [];
    foreach ($rows as $r) {
        try {
            $abs = "$BASE_DIR/" . $r['path'];
            if (!is_file($abs)) {
                // Fichier disparu : on retire de l'index pour ne plus le voir.
                if (function_exists('index_remove_file')) index_remove_file($r['path']);
                $errors[] = ['path' => $r['path'], 'why' => 'fichier disparu'];
                continue;
            }
            // Sauvegarde mtime initial pour detecter si maybe_resize a vraiment
            // modifie le fichier (cas d'echec silencieux : GD ne sait pas lire,
            // GD ne sait pas lire, etc.).
            $mtimeBefore = @filemtime($abs);
            $orientBefore = function_exists('exif_orientation') ? exif_orientation($abs) : 0;
            purge_thumbs($abs);
            maybe_resize($abs, $maxH);
            clearstatcache(true, $abs);
            $mtimeAfter  = @filemtime($abs);
            $orientAfter = function_exists('exif_orientation') ? exif_orientation($abs) : 0;

            // Diagnostic : si l'orient EXIF n'a pas baisse, on logge SANS
            // toucher la DB. Mentir a la DB ferait disparaitre la photo de la
            // selection alors que ses pixels sont peut-etre deja rotes (donc
            // un viewer EXIF-aware la rotera une 2e fois -> affichage casse).
            // Le filet JS (stuckCount) suffit a stopper la boucle si rien ne
            // progresse, on n'a pas besoin de saboter la DB.
            if ($orientBefore > 1 && $orientAfter > 1) {
                $orientFinal = function_exists('exif_orientation')
                    ? exif_orientation($abs) : 0;
                $errors[] = [
                    'path' => $r['path'],
                    'why'  => "orient bloque: before=$orientBefore after=$orientAfter "
                           . "final=$orientFinal "
                           . 'mtime=' . ($mtimeAfter !== $mtimeBefore ? 'CHANGE' : 'IDEM'),
                ];
                $processed++;
                continue;
            }

            if ($mtimeAfter === $mtimeBefore) {
                // maybe_resize n'a rien fait. Pour ne pas reselectionner cette
                // photo en boucle, on force la mise a jour de l'orientation
                // a 1 (= "deja considere comme corrige") en DB. Le fichier
                // garde son orientation EXIF d'origine mais on n'essaiera
                // plus de le corriger.
                $errors[] = [
                    'path' => $r['path'],
                    'why'  => 'maybe_resize n\'a pas pu modifier le fichier (GD ?)',
                ];
                // disp_h/disp_w=NULL pour l'exclure aussi du critere "trop grande"
                // et ne plus boucler sur ce fichier.
                $db->prepare("UPDATE photo SET orientation=1, disp_h=NULL, disp_w=NULL WHERE path=?")
                   ->execute([$r['path']]);
            } else {
                // Resync DB : nouveaux w/h, mtime, orientation, etc.
                $syncOk = function_exists('index_sync_file')
                    ? index_sync_file($abs) : false;
                if (!$syncOk) {
                    // index_sync_file a echoue silencieusement (db_relpath ko,
                    // is_image ko, mtime identique en DB, exception interne, etc.).
                    // On force la maj orientation=1 ET on log l'erreur, sinon
                    // la photo serait reselectionnee a l'infini.
                    $errors[] = [
                        'path' => $r['path'],
                        'why'  => 'index_sync_file a echoue (chemin rejete, type non reconnu, ou exception)',
                    ];
                    $db->prepare("UPDATE photo SET orientation=1, mtime=? WHERE path=?")
                       ->execute([$mtimeAfter, $r['path']]);
                }
            }
            $processed++;
        } catch (Throwable $e) {
            $errors[] = ['path' => $r['path'], 'error' => $e->getMessage()];
            // En cas d'exception, on marque aussi orientation=1 pour ne pas
            // boucler sur la meme photo.
            try {
                $db->prepare("UPDATE photo SET orientation=1 WHERE path=?")
                   ->execute([$r['path']]);
            } catch (Throwable $e2) {}
        }
    }

    // Compte restant.
    $stRem = $db->prepare("SELECT COUNT(*) FROM photo WHERE $whereDetect");
    $stRem->execute([$maxH]);
    $remaining = (int)$stRem->fetchColumn();

    api_send([
        'processed' => $processed,
        'remaining' => $remaining,
        'done'      => $remaining === 0,
        'errors'    => $errors,
    ]);
}

// Charge en memoire l'ensemble des keys md5 des miniatures existantes dans
// cache/thumbs/ (1 readdir). Permet de checker en O(1) si une miniature
// existe sans 1 stat par fichier.
function thumb_cache_keys() {
    global $BASE_DIR;
    $cacheDir = "$BASE_DIR/cache/thumbs";
    $set = [];
    if (is_dir($cacheDir)) {
        $dh = @opendir($cacheDir);
        if ($dh) {
            while (false !== ($f = readdir($dh))) {
                if (substr($f, -4) === '.jpg') $set[substr($f, 0, -4)] = true;
            }
            closedir($dh);
        }
    }
    return $set;
}

// Tailles a generer selon le type ET la largeur d'affichage source.
//   - Images : 120/240/600/1600. La 1600 sert au lightbox PhotoSwipe (vue
//     agrandie), pour eviter de servir l'original (souvent 4-8 Mo).
//   - Videos : 120/240/600. Les vidoes ne passent pas par le lightbox
//     (elles ouvrent un <video> qui lit le fichier source), donc pas besoin
//     de la 1600. Mais 120 est utile pour la grille en taille S.
//   - On exclut tous les buckets >= largeur source : pas de gain a creer un
//     thumb >= source, thumb.php sert l'original directement dans ce cas.
function thumb_sizes_for($name, $isVideo, $dispW = null) {
    $sizes = $isVideo ? [120, 240, 600] : [120, 240, 400, 600, 1600];
    if ($dispW === null || $dispW <= 0) return $sizes;
    return array_values(array_filter($sizes, function ($w) use ($dispW) { return $w < $dispW; }));
}

// Detecte les photos avec au moins UNE miniature manquante. Renvoie le compte
// et un echantillon (la 1ere trouvee).
function action_admin_thumbs_scan() {
    global $_super, $BASE_DIR;
    if (!$_super && empty($_SESSION['ever_super'])) api_error('super-admin required', 403);
    if (!db_available()) api_error('pdo_sqlite indisponible', 500);
    $db = db_get();
    if (!$db) api_error('SQLite indispo', 500);
    @set_time_limit(0);
    @ini_set('memory_limit', '512M');

    $existing = thumb_cache_keys();
    $count = 0;
    $sample = null;

    // Iteration streamee (PDO fetchAll serait gros sur 30k photos).
    $stmt = $db->query("SELECT path, name, is_video, disp_w FROM photo WHERE is_document=0");
    while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $abs = "$BASE_DIR/" . $r['path'];
        $rp = @realpath($abs);
        if (!$rp) continue;
        $dispW = $r['disp_w'] !== null ? (int)$r['disp_w'] : null;
        $sizes = thumb_sizes_for($r['name'], (int)$r['is_video'], $dispW);
        if (empty($sizes)) continue;  // photo plus petite que le plus petit bucket : pas de miniature a verifier
        $hasMissing = false;
        foreach ($sizes as $w) {
            $key = md5($rp . '|' . $w);
            if (!isset($existing[$key])) { $hasMissing = true; break; }
        }
        if ($hasMissing) {
            $count++;
            if (!$sample) $sample = ['path' => $r['path']];
        }
    }

    api_send([
        'count'  => $count,
        'sample' => $sample,
    ]);
}

// Genere les miniatures manquantes pour un lot de photos. Strategie : on
// scanne le cache une seule fois, puis on parcourt les photos en regardant
// celles avec des manquantes, jusqu'a atteindre la taille du batch.
function action_admin_thumbs_chunk() {
    global $_super, $BASE_DIR;
    if (!$_super && empty($_SESSION['ever_super'])) api_error('super-admin required', 403);
    if (!db_available()) api_error('pdo_sqlite indisponible', 500);
    $db = db_get();
    if (!$db) api_error('SQLite indispo', 500);
    @set_time_limit(0);
    @ini_set('memory_limit', '512M');

    $batch = max(5, min(100, (int)($_GET['batch'] ?? 20)));
    $existing = thumb_cache_keys();
    $processed = 0;
    $thumbsMade = 0;
    $errors = [];

    $stmt = $db->query("SELECT path, name, is_video, disp_w FROM photo WHERE is_document=0");
    while (($r = $stmt->fetch(PDO::FETCH_ASSOC)) && $processed < $batch) {
        $abs = "$BASE_DIR/" . $r['path'];
        if (!is_file($abs)) continue;
        $rp = @realpath($abs);
        if (!$rp) continue;
        $dispW = $r['disp_w'] !== null ? (int)$r['disp_w'] : null;
        $sizes = thumb_sizes_for($r['name'], (int)$r['is_video'], $dispW);
        if (empty($sizes)) continue;
        $missing = [];
        foreach ($sizes as $w) {
            $key = md5($rp . '|' . $w);
            if (!isset($existing[$key])) $missing[] = $w;
        }
        if (empty($missing)) continue;

        try {
            $cacheDir = "$BASE_DIR/cache/thumbs";
            if (!is_dir($cacheDir)) @mkdir($cacheDir, 0777, true);
            $cacheWritable = is_writable($cacheDir);
            foreach ($missing as $w) {
                $key = md5($rp . '|' . $w);
                $dst = "$cacheDir/$key.jpg";
                $ok = (int)$r['is_video']
                    ? generate_video_thumb($abs, $dst, $w)
                    : generate_thumb($abs, $dst, $w);
                if ($ok) {
                    $existing[$key] = true;  // mise a jour memoire
                    $thumbsMade++;
                } else {
                    // Diagnostic : on essaie de cerner le pourquoi.
                    $why = !$cacheWritable ? 'cache non inscriptible'
                         : (!function_exists('imagecreatetruecolor') ? 'GD non installe'
                         : (!@getimagesize($abs) ? 'getimagesize a echoue (corrompu?)'
                         : 'imagejpeg/ffmpeg a echoue'));
                    $errors[] = [
                        'path'  => $r['path'],
                        'size'  => $w,
                        'why'   => $why,
                        'video' => (bool)(int)$r['is_video'],
                    ];
                }
            }
            $processed++;
        } catch (Throwable $e) {
            $errors[] = ['path' => $r['path'], 'error' => $e->getMessage()];
        }
    }

    // Compte restant : rescan, mais cette fois on s'arrete des qu'on connait le
    // nombre. Pour 30k photos avec cache memoire, c'est rapide (~500ms).
    $remaining = 0;
    $stmt2 = $db->query("SELECT path, name, is_video, disp_w FROM photo WHERE is_document=0");
    while ($r = $stmt2->fetch(PDO::FETCH_ASSOC)) {
        $rp = @realpath("$BASE_DIR/" . $r['path']);
        if (!$rp) continue;
        $dispW = $r['disp_w'] !== null ? (int)$r['disp_w'] : null;
        $sizes = thumb_sizes_for($r['name'], (int)$r['is_video'], $dispW);
        if (empty($sizes)) continue;
        foreach ($sizes as $w) {
            if (!isset($existing[md5($rp . '|' . $w)])) { $remaining++; break; }
        }
    }

    api_send([
        'processed'  => $processed,
        'thumbs'     => $thumbsMade,
        'remaining'  => $remaining,
        'done'       => $remaining === 0,
        'errors'     => $errors,
    ]);
}

// Vide entierement cache/thumbs/. Renvoie le nombre de fichiers supprimes
// et l'espace libere. L'appelant peut ensuite chainer sur admin_thumbs_chunk
// pour tout regenerer.
function action_admin_thumbs_clear() {
    global $_super, $BASE_DIR;
    if (!$_super && empty($_SESSION['ever_super'])) api_error('super-admin required', 403);
    @set_time_limit(0);

    $cacheDir = "$BASE_DIR/cache/thumbs";
    $deleted = 0;
    $bytes = 0;
    if (is_dir($cacheDir)) {
        $dh = @opendir($cacheDir);
        if ($dh) {
            while (false !== ($f = readdir($dh))) {
                if ($f === '.' || $f === '..') continue;
                $full = "$cacheDir/$f";
                if (is_file($full)) {
                    $bytes += @filesize($full) ?: 0;
                    if (@unlink($full)) $deleted++;
                }
            }
            closedir($dh);
        }
    }
    api_send([
        'deleted' => $deleted,
        'bytes'   => $bytes,
    ]);
}

function action_admin_index_stats() {
    global $_super, $BASE_DIR;
    if (!$_super && empty($_SESSION['ever_super'])) api_error('super-admin required', 403);

    // Diagnostic detaille pour aider a debugger les soucis d'environnement.
    $hasPdo     = class_exists('PDO');
    $drivers    = $hasPdo ? PDO::getAvailableDrivers() : [];
    $hasSqlite  = $hasPdo && in_array('sqlite', $drivers, true);
    $cacheDir   = "$BASE_DIR/cache";
    $cacheOk    = is_dir($cacheDir) || @mkdir($cacheDir, 0777, true);
    $cacheWrite = $cacheOk && is_writable($cacheDir);

    if (!$hasSqlite || !$cacheWrite) {
        api_send([
            'available'   => false,
            'reason'      => !$hasPdo ? 'pas de PDO'
                            : (!$hasSqlite ? 'driver sqlite manquant' : 'cache/ non inscriptible'),
            'php_version' => PHP_VERSION,
            'sapi'        => php_sapi_name(),
            'pdo'         => $hasPdo,
            'drivers'     => $drivers,
            'cache_dir'   => $cacheDir,
            'cache_ok'    => $cacheOk,
            'cache_write' => $cacheWrite,
        ]);
        return;
    }
    $db = db_get();
    if (!$db) {
        api_send([
            'available' => false,
            'reason'    => 'db_get() a echoue (voir error_log PHP)',
        ]);
        return;
    }
    $photos = (int)$db->query("SELECT COUNT(*) FROM photo")->fetchColumn();
    $kwList = $db->query("SELECT kw, COUNT(*) AS c FROM photo_kw GROUP BY kw ORDER BY LOWER(kw)")
                 ->fetchAll(PDO::FETCH_ASSOC);
    $kwCount = count($kwList);
    $last   = $db->query("SELECT v FROM meta WHERE k='last_rebuild'")->fetchColumn() ?: '';

    // Stats du cache de transcoding video.
    $transcode = ['count' => 0, 'size' => 0];
    $transDir  = $BASE_DIR . '/cache/transcoded';
    if (is_dir($transDir)) {
        $files = @glob($transDir . '/*.mp4') ?: [];
        $transcode['count'] = count($files);
        $sum = 0;
        foreach ($files as $tf) $sum += (int)(@filesize($tf) ?: 0);
        $transcode['size'] = $sum;
    }

    api_send([
        'available'    => true,
        'photos'       => $photos,
        'kw'           => $kwCount,
        'kw_list'      => $kwList,
        'last_rebuild' => $last,
        'transcode'    => $transcode,
    ]);
}

// Renvoie la liste des albums (groupes) d'une collection avec leur cover
// auto-detectee depuis le 1er rep. Accessible uniquement quand l'utilisateur
// Recherche globale par mots-cles IPTC dans toute la base.
// Params GET : kw (virgule-separé), kwMode ('or'|'and'),
//              dateFrom, dateTo (YYYY-MM-DD), noDate=1, types (img,vid,...).
function action_search_kw() {
    global $BASE_DIR;
    $db = db_get();
    if (!$db) api_error('SQLite indispo', 500);

    $kwRaw  = trim($_GET['kw'] ?? '');
    $kwMode = ($_GET['kwMode'] ?? 'or') === 'and' ? 'and' : 'or';
    $kws    = $kwRaw !== '' ? array_values(array_filter(array_map('trim', explode(',', $kwRaw)))) : [];

    $G = current_group();
    // Scope : l'album du groupe par defaut. Les miniatures/photos cross-album
    // passent par &all=1 (thumb.php / action_photo l'honorent pour toute
    // session authentifiee, cf diaporama "toute la collection").
    // all=1 (toute la base) ouvert a TOUTE session authentifiee, sauf si le
    // groupe est verrouille sur son album (opts.filter_album_only) -> on ignore
    // alors all=1, pour cloisonner un partage externe.
    $allDb = !empty($_GET['all']) && !get_opt('filter_album_only', false);
    list($groupSql, $groupParams) = $allDb ? ['', []] : db_group_path_clause($G);
    $floor   = effective_note_floor();
    $effMin  = max($floor, note_min_session());

    $sql    = "SELECT p.path, p.name, p.note, p.mtime, p.size, p.width, p.height,
                      p.ts, p.lat, p.lng, p.is_video, p.is_animated, p.is_document,
                      p.duration, p.codec, p.orientation
               FROM photo p
               WHERE p.note >= ?";
    $params = [$effMin];
    if ($groupSql) { $sql .= " AND $groupSql"; foreach ($groupParams as $v) $params[] = $v; }
    // NB : db_mandatory_kw_clause volontairement omis — on cherche dans toute
    // la base sans restriction a la personne en cours de navigation.

    // Filtre mots-cles.
    if ($kws) {
        if ($kwMode === 'and') {
            foreach ($kws as $kw) {
                $sql .= " AND EXISTS (SELECT 1 FROM photo_kw k WHERE k.path=p.path AND k.kw=? COLLATE NOCASE)";
                $params[] = $kw;
            }
        } else {
            $placeholders = implode(',', array_fill(0, count($kws), '?'));
            $sql .= " AND EXISTS (SELECT 1 FROM photo_kw k WHERE k.path=p.path AND k.kw IN ($placeholders) COLLATE NOCASE)";
            foreach ($kws as $kw) $params[] = $kw;
        }
    }

    // Filtres dates.
    $dateFrom = $_GET['dateFrom'] ?? '';
    $dateTo   = $_GET['dateTo']   ?? '';
    $noDate   = !empty($_GET['noDate']);
    if ($noDate) {
        $sql .= " AND (p.ts IS NULL OR p.ts = 0)";
    } else {
        if ($dateFrom) { $sql .= " AND p.ts >= ?"; $params[] = strtotime($dateFrom . ' 00:00:00'); }
        if ($dateTo)   { $sql .= " AND p.ts <= ?"; $params[] = strtotime($dateTo   . ' 23:59:59'); }
    }

    // Sans localisation.
    if (!empty($_GET['noGps'])) $sql .= " AND (p.lat IS NULL OR p.lng IS NULL)";

    // Filtre types.
    $typesRaw = $_GET['types'] ?? '';
    if ($typesRaw !== '') {
        $types = array_flip(explode(',', $typesRaw));
        $conds = [];
        if (!isset($types['vid']))  $conds[] = "p.is_video = 0";
        if (!isset($types['anim'])) $conds[] = "p.is_animated = 0";
        if (!isset($types['img']))  $conds[] = "(p.is_video=1 OR p.is_animated=1 OR p.is_document=1)";
        if (!isset($types['doc']))  $conds[] = "p.is_document = 0";
        if ($conds) $sql .= " AND (" . implode(" OR ", $conds) . ")";
    }

    $sens   = get_opt('sort', 'ASC');
    $orderTs = ($sens === 'DESC') ? 'DESC' : 'ASC';
    $sql .= " ORDER BY COALESCE(NULLIF(p.ts,0), p.mtime) $orderTs, LOWER(p.name) ASC";
    $sql .= " LIMIT 2000";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    $kwSt = $db->prepare("SELECT kw FROM photo_kw WHERE path=? ORDER BY kw");
    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $entry = [
            'f'  => $r['path'],
            'n'  => $r['name'],
            'r'  => (int)$r['note'],
            't'  => (int)$r['mtime'],
            'sz' => (int)$r['size'],
            'w'  => $r['width']  !== null ? (int)$r['width']  : 0,
            'h'  => $r['height'] !== null ? (int)$r['height'] : 0,
            'ts' => $r['ts']     !== null ? (int)$r['ts']     : 0,
            'v'  => (int)$r['is_video'],
        ];
        if ($r['lat'] !== null && $r['lng'] !== null) {
            $entry['lat'] = (float)$r['lat'];
            $entry['lng'] = (float)$r['lng'];
        }
        if ((int)$r['is_animated']) $entry['anim'] = 1;
        if ((int)$r['is_document']) $entry['doc']  = 1;
        if ((int)$r['is_video'] && !empty($r['duration'])) $entry['dur'] = (float)$r['duration'];
        if ((int)$r['is_video'] && !empty($r['codec']))    $entry['codec'] = (string)$r['codec'];
        $kwSt->execute([$r['path']]);
        $entry['kw'] = $kwSt->fetchAll(PDO::FETCH_COLUMN);
        $items[] = $entry;
    }
    api_send(['items' => $items, 'total' => count($items)]);
}

// est authentifie via la collection.
function action_collection() {
    global $_collection_key, $_collections, $_groups;
    if ($_collection_key === '') api_error('not in a collection', 403);
    $C = $_collections[$_collection_key] ?? null;
    if (!$C) api_error('collection not found', 404);

    $items = [];
    foreach ((array)($C['groups'] ?? []) as $gk) {
        $G = $_groups[$gk] ?? null;
        if (!$G) continue;
        $reps = (array)($G['reps'] ?? []);
        if (!$reps) continue;
        $rootRep = trim((string)$reps[0], '/');
        if ($rootRep === '') continue;
        $rootDir = 'albums/' . $rootRep;
        $cover  = null;
        // 1. Couverture explicite (config/covers.php) : nouveau systeme.
        $coverEntry = cover_get_path($rootDir);
        if ($coverEntry !== null && $coverEntry !== '' && is_file($coverEntry)) {
            $cover = $coverEntry;
        }
        // 2. Sinon : on descend dans l'arborescence et on prend la 1ere cover
        // designee dans un sous-dossier (profondeur croissante = sous-dossier
        // le plus proche du root d'abord).
        if (!$cover && function_exists('collection_find_subdir_cover')) {
            $sub = collection_find_subdir_cover($rootDir);
            if ($sub) $cover = $sub;
        }
        // 3. Sinon, legacy : <basename>.JPG (ou .jpg) dans le rep racine.
        if (!$cover) {
            $base = strip_order(basename($rootRep));
            foreach (["$rootDir/$base.JPG", "$rootDir/$base.jpg"] as $c) {
                if (is_file($c)) { $cover = $c; break; }
            }
        }
        // 4. Sinon : la premiere image trouvee dans le rep racine.
        if (!$cover && is_dir($rootDir)) {
            $dh = @opendir($rootDir);
            if ($dh) {
                while (false !== ($f = readdir($dh))) {
                    if ($f === '.' || $f === '..') continue;
                    if (is_image($f)) { $cover = "$rootDir/$f"; break; }
                }
                closedir($dh);
            }
        }
        $items[] = [
            'key'        => $gk,
            'title'      => $G['title'] ?? $gk,
            'user_pass'  => (string)($G['user_pass'] ?? ''),
            'cover'      => $cover,
            'rep'        => $rootDir,
        ];
    }

    api_send([
        'collection' => [
            'key'         => $_collection_key,
            'title'       => $C['title'] ?? $_collection_key,
            'description' => $C['description'] ?? '',
        ],
        'items' => $items,
    ]);
}

// Force la resynchronisation DB <-> FS pour un dossier (force=true pour
// outrepasser le cache mtime du dir et re-scanner). Cible uniquement les
// admins. Retourne {added, updated, removed}.
function action_reindex_dir() {
    global $_admin, $_global, $BASE_DIR;
    if (!$_admin) api_error('admin required', 403);
    $d = safe_path($_GET['d'] ?? $_POST['d'] ?? '');
    if (!$d || !is_dir($d)) api_error('not a directory', 404);
    if (!verif_droits($d)) api_error('forbidden', 403);
    if (!function_exists('index_sync_dir')) api_error('index unavailable', 500);
    $stats = index_sync_dir($d, /*force*/ true);
    // Apres la sync, on resize les photos qui depassent la hauteur max
    // (cas typique : fichier ajoute en FTP, jamais passe par action_upload).
    // C'est fait apres pour que les nouvelles photos soient deja en DB.
    $resized = 0;
    $maxH = (int)($_global['upload_max_h'] ?? 1000);
    $db = db_get();
    if ($db && function_exists('maybe_resize')) {
        $st = $db->prepare("SELECT path FROM photo
            WHERE dir=? AND is_video=0 AND is_document=0
              AND ((" . resize_too_big_sql() . ")
                OR (orientation IS NOT NULL AND orientation > 1))");
        $st->execute([$d, $maxH]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $rel) {
            $abs = "$BASE_DIR/$rel";
            if (!is_file($abs)) continue;
            $mt0 = @filemtime($abs);
            purge_thumbs($abs);
            maybe_resize($abs, $maxH);
            $mt1 = @filemtime($abs);
            if ($mt0 !== $mt1) {
                if (function_exists('index_sync_file')) index_sync_file($abs, true);
                $resized++;
            }
        }
    }
    api_send([
        'ok'      => true,
        'added'   => (int)($stats['added']   ?? 0),
        'updated' => (int)($stats['updated'] ?? 0),
        'removed' => (int)($stats['removed'] ?? 0),
        'resized' => $resized,
    ]);
}

function action_admin_transcode_stats() {
    global $_super, $BASE_DIR;
    if (!$_super && empty($_SESSION['ever_super'])) api_error('super-admin required', 403);
    $dir = $BASE_DIR . '/cache/transcoded';
    $count = 0; $bytes = 0;
    if (is_dir($dir)) {
        foreach ((array)@glob($dir . '/*.mp4') as $f) {
            $count++;
            $bytes += @filesize($f) ?: 0;
        }
    }
    api_send(['count' => $count, 'bytes' => $bytes]);
}

function action_admin_transcode_clear() {
    global $_super, $BASE_DIR;
    if (!$_super && empty($_SESSION['ever_super'])) api_error('super-admin required', 403);
    $dir = $BASE_DIR . '/cache/transcoded';
    $deleted = 0;
    $bytes   = 0;
    if (is_dir($dir)) {
        foreach ((array)@glob($dir . '/*.mp4') as $f) {
            $bytes += @filesize($f) ?: 0;
            if (@unlink($f)) $deleted++;
        }
        // Aussi les .partial si presents (transcodings avortes).
        foreach ((array)@glob($dir . '/*.partial') as $f) @unlink($f);
    }
    api_send(['deleted' => $deleted, 'bytes' => $bytes]);
}

// ---------------------------------------------------------------------------

function action_info() {
    global $_gr, $_admin, $_super, $_collection_key, $_collections;
    $G = current_group();
    $payload = [
        'group' => $_gr,
        'title' => $G['title'] ?? $_gr,
        'admin' => (bool)$_admin,
        'super' => (bool)$_super,
        'ever_super' => !empty($_SESSION['ever_super']),
        // Pouvoir super EFFECTIF : faux en mode "Tester le viewer" (test_mode)
        // meme si ever_super est pose. Sert au client pour n'afficher l'option
        // "toute la base" que si le serveur l'honorera vraiment.
        'super_power' => $_super || (!empty($_SESSION['ever_super']) && empty($_SESSION['test_mode'])),
        'note_min' => note_min_session(),
    ];
    // Si l'utilisateur s'est authentifie via une collection : on l'expose
    // pour que le viewer affiche la page d'accueil collection.
    if ($_collection_key !== '') {
        $C = $_collections[$_collection_key] ?? null;
        if ($C) {
            $payload['collection'] = [
                'key'         => $_collection_key,
                'title'       => $C['title'] ?? $_collection_key,
                'description' => $C['description'] ?? '',
                'groups'      => array_values((array)($C['groups'] ?? [])),
            ];
        }
    }
    // Racines accessibles a l'utilisateur (les `reps` du groupe). Sert au
    // client a connaitre la portee de l'album, par ex. pour ne proposer que
    // des dossiers DE L'ALBUM dans le selecteur de "Couverture de quel
    // dossier ?".
    $payload['reps'] = array_values(array_map(
        function ($r) { return 'albums/' . trim((string)$r, '/'); },
        (array)($G['reps'] ?? [])
    ));

    $payload['opts'] = [
        'sort'        => get_opt('sort', 'ASC'),
        'note_min'    => (int) get_opt('note_min', 0),
        'paNew'       => (int) get_opt('paNew', 0),
        'gap_miniature'    => (int) get_opt('gap_miniature', 4),
        'border_miniature' => (int) get_opt('border_miniature', 0),
        'border_view'      => (int) get_opt('border_view', 0),
        'border_color'     => (string) (get_opt('border_color', '#FFFFFF') ?: '#FFFFFF'),
        'border_radius'    => (int) get_opt('border_radius', 4),
        'thumb_max'   => (int) get_opt('thumb_max', 240),
        'layout'      => (string) (get_opt('layout', 'masonry') ?: 'masonry'),
        'skin'        => (string) (get_opt('skin', 'dark') ?: 'dark'),
        'timeline'    => (bool)get_opt('timeline', false),
        'map'         => (bool)get_opt('map', false),
        'filter'      => (bool)get_opt('filter', false),
        'exif'        => (bool)(get_opt('exif', null) ?? get_opt('iptc', true)),
        'zip'         => (bool)get_opt('zip', false),
        'user_sort'   => (bool)get_opt('user_sort', false),
        // Filtre verrouille sur l'album de ce groupe : cache la ligne
        // "toute la base" du panneau de filtres et refuse all=1 cote serveur
        // (cf action_search_kw / action_iptc_kw), pour qu'un visiteur externe
        // ne puisse pas atteindre les photos d'autres familles via le filtrage.
        'filter_album_only' => (bool)get_opt('filter_album_only', false),
        'tt_filename' => (bool)(get_opt('tt_filename', null) ?? get_opt('show_filename', true)),
        'tt_date'     => (bool)(get_opt('tt_date', null) ?? get_opt('show_date', true)),
        'tt_age'      => (bool)(get_opt('tt_age', null) ?? get_opt('show_age', true)),
        'tt_note'     => (bool)get_opt('tt_note', true),
        'tt_iptc'     => (bool)get_opt('tt_iptc', false),
        'tt_url'      => (bool)get_opt('tt_url', false),
        'geneal_tree'      => (bool)get_opt('geneal_tree', false),
        'geneal_roots'     => array_values((array) get_opt('geneal_roots', [])),
        'geneal_forbidden' => array_values((array) get_opt('geneal_forbidden', [])),
        'geneal_layout'    => (array) get_opt('geneal_layout', []),
    ];
    api_send($payload);
}

// ---------------------------------------------------------------------------

function action_tree() {
    global $_admin, $_super;
    $filter = parse_filter_from_query();
    // ?all=1 : arbre COMPLET (toutes familles), pour proposer TOUS les
    // repertoires dans le dialogue de deplacement/copie. Reserve aux sessions
    // admin : le serveur autorise deja le move/copy d'un admin vers n'importe
    // quel dossier d'albums/ (cf. action_move_photo / bulk_move / bulk_copy).
    $all = !empty($_GET['all']) && ($_admin || $_super);
    // Pre-calcule les compteurs par dossier en UNE requete SQL (au lieu d'un
    // walk recursif + count_im par dir). Si SQLite indispo, build_tree retombe
    // sur l'ancien chemin (count_im FS). En mode all : pas de filtre par
    // groupe sur les compteurs (null).
    $countsMap = db_get() ? db_tree_counts_map($filter, $all ? null : current_group()) : null;
    api_send(['tree' => build_tree('albums', $filter, $countsMap, $all)]);
}

// Parse les paramètres de filtre depuis la query (?dateFrom=...&dateTo=...
// &noDate=1&kw=foo,bar&kwMode=and).
function parse_filter_from_query() {
    $hasAny = false;
    $f = ['dateFrom' => 0, 'dateTo' => 0, 'noDate' => false, 'kw' => [], 'kwMode' => 'or'];
    if (!empty($_GET['dateFrom'])) {
        $t = @strtotime($_GET['dateFrom']);
        if ($t) { $f['dateFrom'] = $t; $hasAny = true; }
    }
    if (!empty($_GET['dateTo'])) {
        $t = @strtotime($_GET['dateTo'] . ' 23:59:59');
        if ($t) { $f['dateTo'] = $t; $hasAny = true; }
    }
    if (!empty($_GET['noDate'])) { $f['noDate'] = true; $hasAny = true; }
    if (!empty($_GET['noGps']))  { $f['noGps']  = true; $hasAny = true; }
    if (!empty($_GET['kw'])) {
        $f['kw'] = array_values(array_filter(array_map('trim', explode(',', (string)$_GET['kw']))));
        if (count($f['kw'])) $hasAny = true;
    }
    if (($_GET['kwMode'] ?? '') === 'and') $f['kwMode'] = 'and';
    // Types : transmis sous forme types=img,anim,vid (les coches). Absent
    // = tous coches (no-op).
    if (isset($_GET['types'])) {
        $list = array_filter(array_map('trim', explode(',', (string)$_GET['types'])));
        $f['types'] = [
            'img'  => in_array('img',  $list, true),
            'anim' => in_array('anim', $list, true),
            'vid'  => in_array('vid',  $list, true),
            'doc'  => in_array('doc',  $list, true),
        ];
        // Considere comme "actif" si au moins un type est decoche.
        if (!($f['types']['img'] && $f['types']['anim'] && $f['types']['vid'] && $f['types']['doc'])) $hasAny = true;
    }
    return $hasAny ? $f : null;
}

function build_tree($dir, $filter = null, $countsMap = null, $allAccess = false) {
    $entries = [];
    if (!is_dir($dir)) return $entries;
    $dh = @opendir($dir);
    if (!$dh) return $entries;

    while (false !== ($f = readdir($dh))) {
        if ($f === '.' || $f === '..' || $f === 'm' || substr($f, 0, 1) === '.' || substr($f, 0, 1) === '@') continue;
        $full = "$dir/$f";
        // Arbre = uniquement des dossiers. is_dir() suit les symlinks, donc les
        // symlinks VERS UN DOSSIER (sous-albums lies) restent inclus, mais les
        // symlinks vers un FICHIER (ex: raccourcis video) sont exclus - sinon
        // ils apparaitraient a tort comme des sous-albums dans l'arbre.
        if (!is_dir($full)) continue;
        // Arbre normal : reflete TOUJOURS le groupe de l'URL (superBypass=false),
        // meme pour une session elevee (ever_super) ; le vrai login super
        // (?p=pass super) voit tout via ses reps ['*']. Mode $allAccess (?all=1,
        // admin) : TOUS les dossiers d'albums/ sont accessibles, sans egard au
        // groupe -> proposer tout l'arbre dans deplacer/copier (verif_droits ne
        // court-circuite pas pour un admin de famille, d'ou ce bypass explicite).
        if (!$allAccess && !verif_droits($full, -1, false)) continue;

        $access = $allAccess ? true : verif_droits($full, 0, false);
        $count  = 0; $newAge = 0; $newCount = 0;
        if ($access) {
            // Mode SQL : lookup O(1) dans le map precomputete.
            if (is_array($countsMap)) {
                $row = $countsMap[$full] ?? null;
                if ($row) {
                    $count = (int)$row['c'];
                    $newCount = (int)$row['rc'];
                    // newAge depuis max_mtime (bucket 1..6).
                    $mtime = (int)$row['m'];
                    if ($mtime) {
                        static $buckets = null;
                        if ($buckets === null) {
                            $buckets = [];
                            foreach ([1=>'-4 week',2=>'-8 week',3=>'-12 week',4=>'-16 week',5=>'-20 week',6=>'-24 week'] as $b => $ago) {
                                $buckets[$b] = strtotime($ago);
                            }
                        }
                        foreach ($buckets as $b => $threshold) {
                            if ($mtime >= $threshold) { $newAge = $b; break; }
                        }
                    }
                }
            } else {
                // Repli FS : ancien comportement (lent a 30k photos).
                $count = count_im($full, $newAge, true, $newCount, $filter);
            }
        }
        $children = build_tree($full, $filter, $countsMap, $allAccess);

        // Aggregate count + "newest age" + recent-count recursively from descendants.
        $total = $count;
        $newRec = $newAge;
        $newCountRec = $newCount;
        foreach ($children as $kid) {
            $total += $kid['total'] ?? ($kid['count'] ?? 0);
            $kidNew = $kid['new_rec'] ?? ($kid['new'] ?? 0);
            if ($kidNew && (!$newRec || $kidNew < $newRec)) $newRec = $kidNew;
            $newCountRec += $kid['new_count_rec'] ?? ($kid['new_count'] ?? 0);
        }

        if ($access || count($children)) {
            $entries[] = [
                'name'          => display_name($f),
                'path'          => $full,
                'open'          => (bool)$access,
                'count'         => $count,
                'total'         => $total,
                'new'           => $newAge,
                'new_rec'       => $newRec,
                'new_count'     => $newCount,
                'new_count_rec' => $newCountRec,
                'kids'          => $children,
            ];
        }
    }
    closedir($dh);
    usort($entries, function ($a, $b) { return strcasecmp($a['path'], $b['path']); });
    return $entries;
}

// ---------------------------------------------------------------------------
// Light list: just what the grid needs. EXIF/age fetched on demand via photo.

function action_list() {
    global $BASE_DIR;
    $d = safe_path($_GET['d'] ?? '');
    if (!$d || !is_dir($d)) api_error('not a directory', 404);
    if (!verif_droits($d, 1)) return;
    // Mode recursif : agrege les photos de TOUT le sous-arbre du dossier.
    // Utilise notamment en mode genealogie : clic sur "Maxine" -> voir
    // toutes ses photos meme reparties dans des sous-dossiers /1an /2an...
    $recursive = !empty($_GET['r']);

    // Auto-heal : sync ce dossier avec la DB (capte les uploads FTP, les
    // suppressions externes, etc.). Cible UN dossier (~30 fichiers typique).
    // Si des fichiers ont ete ajoutes, on redimensionne ceux qui depassent
    // upload_max_h (cas typique : photo deposee en FTP sans passer par l'upload).
    if (db_get()) {
        global $_global, $BASE_DIR;
        $syncStats = index_sync_dir($d);
        if ((!empty($syncStats['added']) || !empty($syncStats['updated'])) && function_exists('maybe_resize')) {
            $maxH = (int)($_global['upload_max_h'] ?? 1000);
            if ($maxH > 0) {
                $db2 = db_get();
                $relDir = db_relpath($d) ?? ltrim(str_replace('\\', '/', $d), '/');
                $st2 = $db2->prepare("SELECT path FROM photo
                    WHERE dir=? AND is_video=0 AND is_document=0
                      AND ((" . resize_too_big_sql() . ")
                        OR (orientation IS NOT NULL AND orientation > 1))");
                $st2->execute([$relDir, $maxH]);
                foreach ($st2->fetchAll(PDO::FETCH_COLUMN) as $rel) {
                    $abs = "$BASE_DIR/$rel";
                    if (!is_file($abs)) continue;
                    purge_thumbs($abs);
                    maybe_resize($abs, $maxH);
                    if (function_exists('index_sync_file')) index_sync_file($abs, true);
                }
            }
        }
    }

    $covName = strtoupper(strip_order(basename($d))) . '.JPG';
    $items     = [];
    $cover     = null;
    $total     = 0;
    $reachable = 0;
    // Plancher : 0 pour les admins (ils doivent voir/noter toutes les photos
    // y compris celles sous le plancher du groupe), opts.note_min sinon.
    $floor     = effective_note_floor();
    $noteMin   = note_min_session();

    $db = db_get();
    if ($db) {
        // 1. Detection couverture via config/covers.php (source de verite).
        // Ca peut etre un fichier dans $d, ou dans un sous-dossier (cas d'un
        // dossier "container" qui n'a pas de photos directes).
        $cover = null;
        $coverEntry = cover_get_path($d);  // null | '' | path
        if ($coverEntry !== null && $coverEntry !== '') {
            // Verifie que le fichier existe encore.
            if (is_file("$BASE_DIR/$coverEntry")) {
                $cover = $coverEntry;
            } else {
                // Fichier supprime -> on nettoie l'entree.
                cover_unset($d);
                covers_save();
            }
        }

        // 2. Fallback legacy : si AUCUNE entree dans covers.php (pas meme le
        // sentinel '' = retire explicitement), on cherche <base>.JPG sur le
        // disque dans $d. Si trouve, auto-migration vers covers.php.
        if (!$cover && cover_get($d) === null) {
            $opendir = @opendir($d);
            if ($opendir) {
                while (false !== ($e = readdir($opendir))) {
                    if ($e === '.' || $e === '..') continue;
                    if (!is_file("$d/$e")) continue;
                    if (strtoupper($e) === $covName) { $cover = "$d/$e"; break; }
                }
                closedir($opendir);
            }
            if ($cover) {
                // Auto-migration legacy -> config/covers.php (chemin relatif)
                cover_set($d, $cover);
                covers_save();
                if (function_exists('index_sync_file')) index_sync_file("$BASE_DIR/$cover");
            }
        }

        // Mots-cles obligatoires : appliques a TOUTES les requetes count/list.
        list($mandSql, $mandParams) = db_mandatory_kw_clause('');
        $mandClause = $mandSql ? " AND $mandSql" : '';

        // Selecteur de scope : recursif (sous-arbre) ou strict (ce dir uniquement).
        // En recursif : dir == $d OU dir LIKE "$d/%". On utilise ESCAPE '\\'
        // pour ne pas confondre _ et % qui peuvent apparaitre dans les chemins.
        if ($recursive) {
            // Primaire : photos dans le sous-arbre de $d, hors sous-arbres
            // d'autres personnes (en mode genealogie).
            $primarySql    = "(dir=? OR dir LIKE ? ESCAPE '\\')";
            $primaryParams = [$d, db_like_escape($d) . '/%'];
            if (get_opt('geneal_tree', false) && function_exists('geneal_persons')) {
                foreach (geneal_persons() as $otherDir => $_p) {
                    if ($otherDir === $d) continue;
                    if (strpos($otherDir, "$d/") !== 0) continue;
                    $primarySql .= " AND dir != ? AND dir NOT LIKE ? ESCAPE '\\'";
                    $primaryParams[] = $otherDir;
                    $primaryParams[] = db_like_escape($otherDir) . '/%';
                }
            }
            $scopeSql    = $primarySql;
            $scopeParams = $primaryParams;
        } else {
            $scopeSql    = "dir=?";
            $scopeParams = [$d];
        }

        // Exclusion couverture des items : SEULEMENT si la couverture est
        // dans le dossier courant ET que c'est la SEULE image (= mode "livre"
        // = juste une cover + des sous-dossiers, on l'affiche en banniere).
        // (En mode recursif, on ne retire jamais la cover : on veut TOUT voir.)
        $coverInThisDir = ($cover && dirname($cover) === $d);
        $excludeSql    = "1=1";
        $excludeParams = [];
        if ($coverInThisDir && !$recursive) {
            $stImgCount = $db->prepare("SELECT COUNT(*) FROM photo
                WHERE dir=? AND is_video=0 AND is_document=0");
            $stImgCount->execute([$d]);
            if ((int)$stImgCount->fetchColumn() === 1) {
                // Seule image = mode banniere -> on la retire des items.
                $excludeSql    = "path != ?";
                $excludeParams = [$cover];
            }
        }

        // Total brut + reachable (filtres au plancher du groupe).
        $stTotal = $db->prepare("SELECT COUNT(*) FROM photo WHERE $scopeSql AND $excludeSql" . $mandClause);
        $stTotal->execute(array_merge($scopeParams, $excludeParams, $mandParams));
        $total = (int)$stTotal->fetchColumn();

        // reachable : photos dont la note >= floor (avant filtre session)
        $stReach = $db->prepare("SELECT COUNT(*) FROM photo WHERE $scopeSql AND $excludeSql AND note >= ?" . $mandClause);
        $stReach->execute(array_merge($scopeParams, $excludeParams, [$floor], $mandParams));
        $reachable = (int)$stReach->fetchColumn();

        // Items affiches : note >= max(floor, session min).
        $effMin = max($floor, $noteMin);
        // Tri sur la "meilleure date" :
        //   1. EXIF (ts) si dispo = date de prise de vue reelle
        //   2. sinon `added` = date de 1er indexage (= depot sur le NAS, figee)
        //   3. sinon mtime (fallback pour les lignes pre-migration `added`)
        // `added` est preferable a `mtime` car `mtime` bouge si on retouche le
        // fichier, alors que `added` reste a la 1ere apparition dans l'index.
        // `ctime` (Linux) = changement d'inode, pas la creation, donc pas utile.
        $rows = $db->prepare("SELECT path, name, note, mtime, size, width, height, ts, exif_date, is_video, is_animated, is_document, duration, codec, is_cover, lat, lng, phash
                              FROM photo
                              WHERE $scopeSql AND note >= ? AND $excludeSql" . $mandClause . "
                              ORDER BY COALESCE(NULLIF(ts, 0), added, mtime) ASC, LOWER(name) ASC");
        $rows->execute(array_merge($scopeParams, [$effMin], $excludeParams, $mandParams));
        // Prepare la requete kw une seule fois (reutilisee dans la boucle).
        $kwStmt = get_opt('filter', false)
            ? $db->prepare("SELECT kw FROM photo_kw WHERE path=? ORDER BY kw")
            : null;
        // Construit une map path -> [dirs] pour savoir quel(s) dossier(s)
        // chaque photo couvre. Utilise pour le badge cover (tooltip + clic
        // pour retirer la designation depuis n'importe ou).
        global $_covers;
        $coverOwners = [];
        foreach (($_covers ?? []) as $cd => $entry) {
            if ($entry === '' || $entry === null) continue;
            $cpath = (strpos($entry, '/') !== false) ? $entry : "$cd/$entry";
            $coverOwners[$cpath][] = $cd;
        }
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $entry = [
                'f' => $r['path'],
                'n' => $r['name'],
                'r' => (int)$r['note'],
                't' => (int)$r['mtime'],
                'v' => (int)$r['is_video'],
                'a' => age_in_months("$BASE_DIR/" . $r['path']),
                'w' => $r['width']  !== null ? (int)$r['width']  : 0,
                'h' => $r['height'] !== null ? (int)$r['height'] : 0,
                'sz' => $r['size'] !== null ? (int)$r['size']  : 0,  // octets
            ];
            if (!empty($r['phash'])) $entry['ph'] = (string)$r['phash'];  // hash pixel pour dedup fiable
            if ((int)$r['is_animated']) $entry['anim'] = 1;
            if ((int)$r['is_document']) $entry['doc']  = 1;
            if ((int)$r['is_cover']) {
                $entry['cv']  = 1;
                // cof = liste des dossiers couverts par cette photo
                if (!empty($coverOwners[$r['path']])) {
                    $entry['cof'] = array_values($coverOwners[$r['path']]);
                }
            }
            if ($r['lat'] !== null && $r['lng'] !== null) {
                $entry['lat'] = (float)$r['lat'];
                $entry['lng'] = (float)$r['lng'];
            }
            if (!empty($r['ts'])) $entry['ts'] = (int)$r['ts'];
            if ((int)$r['is_video']) {
                if (!empty($r['duration'])) $entry['dur']   = (float)$r['duration'];
                if (!empty($r['codec']))    $entry['codec'] = (string)$r['codec'];
            }
            // Mots-cles : applicable aux images ET aux videos (XMP-dc:Subject
            // On les expose au client pour le filtre IPTC.
            if ($kwStmt) {
                $kwStmt->execute([$r['path']]);
                $kws = $kwStmt->fetchAll(PDO::FETCH_COLUMN);
                if (!empty($kws)) $entry['kw'] = $kws;
            }
            $items[] = $entry;
        }
        // Application du sens de tri album. Si l'option "user_sort" est ON,
        // l'utilisateur peut surcharger via ?sort=ASC|DESC.
        $sens = effective_sort();
        if ($sens === 'DESC') $items = array_reverse($items);
    } else {
        // Repli FS si SQLite indisponible (ancien comportement).
        $dh = @opendir($d);
        if (!$dh) api_error('cannot open dir', 500);
        while (false !== ($f = readdir($dh))) {
            if ($f === '.' || $f === '..' || $f === 'Thumbs.db' || $f === 'm') continue;
            $full = "$d/$f";
            if (is_dir($full)) continue;
            if (strtoupper($f) === $covName) { $cover = $full; continue; }
            $isImg = is_image($f); $isVid = is_video($f);
            if (!$isImg && !$isVid) continue;
            $total++;
            if (note_get($full) >= $floor) $reachable++;
            if (!note_passes($full)) continue;
            $st = @stat($full); $w=0; $h=0;
            if ($isImg) { $sz = @getimagesize($full); if ($sz) { $w=(int)$sz[0]; $h=(int)$sz[1]; } }
            $entry = [
                'f' => $full, 'n' => $f, 'r' => note_get($full),
                't' => $st ? (int)$st['mtime'] : 0,
                'v' => $isVid ? 1 : 0, 'a' => age_in_months($full),
                'w' => $w, 'h' => $h,
            ];
            if ($isImg) {
                $exifDate = exif_date_cached($full);
                if ($exifDate) {
                    $iso = str_replace(':', '-', substr($exifDate, 0, 10)) . substr($exifDate, 10);
                    $ts = (int)@strtotime($iso);
                    if ($ts) $entry['ts'] = $ts;
                }
            }
            if ($isImg && get_opt('filter', false)) {
                $kw = iptc_kw_cached($full);
                if (!empty($kw)) $entry['kw'] = $kw;
            }
            $items[] = $entry;
        }
        closedir($dh);
        // Tri : "meilleure date" = EXIF si dispo, sinon mtime (date de depot
        // du fichier). Meme regle que la branche SQL : pas de separateur
        // avec/sans date, pour eviter que les photos sans EXIF se retrouvent
        // au debut de la liste en DESC.
        $sens = effective_sort();
        usort($items, function ($a, $b) use ($sens) {
            $ta = (int)($a['ts'] ?? 0); if (!$ta) $ta = (int)($a['t'] ?? 0);
            $tb = (int)($b['ts'] ?? 0); if (!$tb) $tb = (int)($b['t'] ?? 0);
            if ($ta !== $tb) {
                $diff = $ta - $tb;
                return $sens === 'DESC' ? -$diff : $diff;
            }
            $cmp = strcasecmp($a['n'], $b['n']);
            return $sens === 'DESC' ? -$cmp : $cmp;
        });
    }

    // Note : le tri (date EXIF asc/desc + fallback nom) est applique dans
    // chacune des deux branches (SQL et FS) ci-dessus.

    // Calcule les ancetres valides pour le bouton "Couverture de..." (selon
    // la regle : pas le current, dans l'album, ET soit a deja une cover, soit
    // sans contenu direct).
    $coverAncestors = compute_cover_ancestors($d);

    // Info personne (si $d correspond a une personne en genealogie) :
    // exposee au frontend pour l'arbre, les ages et le filtre IPTC.
    $personInfo = null;
    if (function_exists('geneal_persons')) {
        $pp = geneal_persons();
        if (isset($pp[$d])) {
            $personInfo = $pp[$d];
            $personInfo['dir'] = $d;
        }
    }
    api_send([
        'title'     => display_name(basename($d)),
        'cover'     => $cover,
        'text'      => album_text($d),
        'items'     => $items,
        'total'     => $total,
        'reachable' => $reachable,
        'floor'     => $floor,
        'note_min'  => note_min_session(),
        'cover_ancestors' => $coverAncestors,
        'person'    => $personInfo,
    ]);
}

// Helper partage entre action_list et action_cover_ancestors.
function compute_cover_ancestors($d) {
    $G = current_group();
    $reps = array_values(array_map(
        function ($r) { return 'albums/' . trim((string)$r, '/'); },
        (array)($G['reps'] ?? [])
    ));
    $inAlbum = function ($x) use ($reps) {
        if (!$reps) return strpos($x, 'albums/') === 0;
        foreach ($reps as $r) if ($x === $r || strpos($x, $r . '/') === 0) return true;
        return false;
    };
    // On inclut le dossier courant comme premiere cible possible (cas standard :
    // "cette photo est la couverture de son propre dossier"). Puis on remonte
    // sur les ancetres dans l'album.
    $ancestors = [];
    if ($inAlbum($d)) $ancestors[] = $d;
    $p = $d;
    $slash0 = strrpos($p, '/');
    if ($slash0 === false || $slash0 <= strlen('albums')) {
        return $ancestors;
    }
    $p = substr($p, 0, $slash0);
    while ($p !== '' && $inAlbum($p)) {
        $ancestors[] = $p;
        $slash = strrpos($p, '/');
        if ($slash === false || $slash <= strlen('albums')) break;
        $p = substr($p, 0, $slash);
    }
    // On retourne TOUS les ancetres accessibles dans l'album. L'ancienne
    // regle "garder seulement si deja cover OU sans contenu direct" datait
    // de la philosophie "cover = banniere et donc unique image du dossier".
    // Maintenant que les covers peuvent etre designees dans n'importe quel
    // dossier (avec ou sans photos), l'utilisateur doit pouvoir choisir
    // librement n'importe quel ancetre comme cible.
    return $ancestors;
}

// ---------------------------------------------------------------------------
// Timeline view: photos of an album, sorted by EXIF date (mtime fallback)
// and grouped by year-month. Returns the same item shape as `list` plus a
// pre-built groups array.

function frise_collect($dir, array &$items) {
    $dh = @opendir($dir);
    if (!$dh) return;

    $covName = strtoupper(strip_order(basename($dir))) . '.JPG';
    // Only include files from this dir if the user has direct access here;
    // otherwise we still recurse (an ancestor of allowed) but skip files.
    $hasAccess = verif_droits($dir);

    while (false !== ($f = readdir($dh))) {
        if ($f === '.' || $f === '..' || $f === 'Thumbs.db' || $f === 'm'
            || substr($f, 0, 1) === '.' || substr($f, 0, 1) === '@') continue;
        $full = "$dir/$f";

        if (is_dir($full)) {
            if (verif_droits($full, -1)) frise_collect($full, $items);
            continue;
        }

        if (!$hasAccess) continue;
        if (strtoupper($f) === $covName) continue;

        $isImg = is_image($f);
        $isVid = is_video($f);
        // Frise = images uniquement (les vid&eacute;os n'ont pas d'EXIF
        // DateTimeOriginal). On inclut aussi les images SANS date EXIF avec
        // ts=0 : par d&eacute;faut le client les masque, mais le filtre
        // "Photos sans date" peut alors les afficher dans la frise.
        if (!$isImg) continue;
        if (!note_passes($full)) continue;

        $exifDate = exif_date_cached($full);
        $ts = 0;
        if ($exifDate) {
            $iso = str_replace(':', '-', substr($exifDate, 0, 10)) . substr($exifDate, 10);
            $ts = (int)@strtotime($iso);
        }

        $st = @stat($full);
        $w = 0; $h = 0;
        $sz = @getimagesize($full);
        if ($sz) { $w = (int)$sz[0]; $h = (int)$sz[1]; }

        $entry = [
            'f'  => $full,
            'n'  => $f,
            'r'  => note_get($full),
            't'  => $st ? (int)$st['mtime'] : 0,
            'sz' => $st ? (int)$st['size'] : 0,
            'v'  => 0,
            'a'  => age_in_months($full),
            'w'  => $w,
            'h'  => $h,
            'ts' => $ts,
        ];
        // Age : ancien systeme base sur folder name + anniversaires globaux,
        // retire au profit du calcul via Genealogie (geneal_age_for_keyword)
        // applique cote tooltip pour chaque IPTC matche.
        if (get_opt('filter', false)) {
            $kw = iptc_kw_cached($full);
            if (!empty($kw)) $entry['kw'] = $kw;
        }
        $items[] = $entry;
    }
    closedir($dh);
}

function action_frise() {
    global $BASE_DIR;
    // Mode SQL : une seule requete ramene toutes les photos accessibles, deja
    // triees. C'etait le walk recursif le goulot a 30k photos.
    $db = db_get();
    if ($db) {
        $G = current_group();
        $floor = effective_note_floor();
        $effMin = max($floor, note_min_session());

        $sens = get_opt('sort', 'ASC');
        $orderTs = ($sens === 'DESC') ? 'DESC' : 'ASC';
        $sql = "SELECT path, name, note, mtime, size, width, height, ts, exif_date, lat, lng, is_video, is_animated, is_document, duration, codec
                FROM photo p
                WHERE note >= ?";
        $params = [$effMin];

        // Mode "toute la collection" (?all=1) : diaporama TV global qui balaie
        // TOUT albums/ en ignorant le perimetre du groupe (et ses mots-cles
        // obligatoires). Ouvert a tous (choix assume : la "TV familiale"
        // montre toutes les familles depuis n'importe quel album).
        $allScope = !empty($_GET['all']);

        if ($allScope) {
            $sql .= " AND p.path LIKE 'albums/%'";
        } else {
            list($groupSql, $groupParams) = db_group_path_clause($G);
            if ($groupSql) { $sql .= " AND $groupSql"; foreach ($groupParams as $p) $params[] = $p; }

            // Mots-cles obligatoires (opts.mandatory_kw) - specifiques au groupe.
            list($mandSql, $mandParams) = db_mandatory_kw_clause('p.');
            if ($mandSql) { $sql .= " AND $mandSql"; foreach ($mandParams as $p) $params[] = $p; }

            // Scope optionnel : ?d=albums/X/Y -> frise limitee a ce sous-arbre
            // (recursif). Utile pour le bouton frise dans l'entete d'un dossier.
            $scopeDir = safe_path($_GET['d'] ?? '');
            if ($scopeDir && verif_droits($scopeDir, -1)) {
                $sql .= " AND p.path LIKE ? ESCAPE '\\'";
                $params[] = db_like_escape($scopeDir) . '/%';
            }
        }

        // Tri sur la "meilleure date" : EXIF si dispo, sinon date d'ajout
        // dans l'index (`added`, figee au 1er scan), sinon mtime.
        $sql .= " ORDER BY COALESCE(NULLIF(ts, 0), added, mtime) $orderTs, LOWER(name) ASC";

        $stmt = $db->prepare($sql);
        $stmt->execute($params);

        $items = [];
        $needKw = (bool)get_opt('filter', false);
        $kwSt = $db->prepare("SELECT kw FROM photo_kw WHERE path=? ORDER BY kw");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $entry = [
                'f'  => $r['path'],
                'n'  => $r['name'],
                'r'  => (int)$r['note'],
                't'  => (int)$r['mtime'],
                'sz' => (int)$r['size'],
                'v'  => (int)$r['is_video'],
                'a'  => age_in_months("$BASE_DIR/" . $r['path']),
                'w'  => $r['width']  !== null ? (int)$r['width']  : 0,
                'h'  => $r['height'] !== null ? (int)$r['height'] : 0,
                'ts' => $r['ts'] !== null ? (int)$r['ts'] : 0,
            ];
            if ($r['lat'] !== null && $r['lng'] !== null) {
                $entry['lat'] = (float)$r['lat'];
                $entry['lng'] = (float)$r['lng'];
            }
            if ((int)$r['is_animated']) $entry['anim'] = 1;
            if ((int)$r['is_document']) $entry['doc']  = 1;
            if ((int)$r['is_video']) {
                if (!empty($r['duration'])) $entry['dur']   = (float)$r['duration'];
                if (!empty($r['codec']))    $entry['codec'] = (string)$r['codec'];
            }
            // Age : retire (cf. action_photo) - calcul fait cote tooltip via
            // les ages des personnes mentionnees en IPTC.
            if ($needKw) {
                $kwSt->execute([$r['path']]);
                $kws = $kwSt->fetchAll(PDO::FETCH_COLUMN);
                if (!empty($kws)) $entry['kw'] = $kws;
            }
            $items[] = $entry;
        }
        api_send(['title' => 'Frise', 'items' => $items]);
        return;
    }

    // Repli FS : ancien comportement (lent a 30k+).
    $items = [];
    frise_collect('albums', $items);
    $sens = get_opt('sort', 'ASC');
    usort($items, function ($a, $b) use ($sens) {
        if ($a['ts'] === $b['ts']) return strcasecmp($a['n'], $b['n']);
        return $sens === 'DESC' ? ($b['ts'] - $a['ts']) : ($a['ts'] - $b['ts']);
    });
    api_send(['title' => 'Frise', 'items' => $items]);
}

// ---------------------------------------------------------------------------
// Liste de tous les mots-cles IPTC d'un repertoire (recursif optionnel).
// Param : ?d=albums/... (sinon balaie albums/ entier, comme la frise).

function action_iptc_kw() {
    $d = safe_path($_GET['d'] ?? '');
    if (!$d) $d = 'albums';
    if (!is_dir($d)) api_error('not a directory', 404);
    if ($d !== 'albums' && !verif_droits($d, -1)) api_error('forbidden', 403);

    // Mode "toute la base" : ignore mandatory_kw, droits de groupe et force
    // le scope a albums/. Les miniatures cross-album passent par &all=1
    // (thumb.php / action_photo l'honorent).
    // all=1 (toute la base) ouvert a TOUTE session authentifiee, sauf groupe
    // verrouille sur son album (opts.filter_album_only) -> all=1 ignore.
    $allDb = !empty($_GET['all']) && !get_opt('filter_album_only', false);
    if ($allDb) $d = 'albums';

    // Mode SQL : une requete agregee, ~10ms meme sur 30k photos.
    $db = db_get();
    if ($db) {
        $sql = "SELECT DISTINCT kw FROM photo_kw k
                JOIN photo p ON p.path = k.path
                WHERE p.path LIKE ? ESCAPE '\\'";
        $params = ['albums/' . db_like_escape(ltrim(substr($d, strlen('albums')), '/')) . '%'];
        // Si $d == 'albums', on prend tout (le LIKE devient 'albums/%' apres
        // ajustement pour eviter de matcher 'albums' tout seul).
        if ($d === 'albums') $params = ['albums/%'];

        // Restriction droits : ignoree en mode allDb (toute la base).
        // En mode normal, on intersecte avec les reps autorisees du groupe.
        $G = current_group();
        list($groupSql, $groupParams) = $allDb ? ['', []] : db_group_path_clause($G);
        if ($groupSql) {
            $sql .= " AND $groupSql";
            foreach ($groupParams as $p) $params[] = $p;
        }
        // Mots-cles obligatoires : ignores en mode allDb OU quand on est deja
        // restreint a un sous-repertoire (la restriction de chemin suffit).
        $mandSql = ''; $mandParams = [];
        if (!$allDb && $d === 'albums') {
            list($mandSql, $mandParams) = db_mandatory_kw_clause('p.');
            if ($mandSql) {
                $sql .= " AND $mandSql";
                foreach ($mandParams as $p) $params[] = $p;
            }
        }

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $kw = $stmt->fetchAll(PDO::FETCH_COLUMN);
        // Retire les mots-cles obligatoires de la liste retournee uniquement
        // en scope global (albums/) — en sous-repertoire ils sont utiles.
        $mandKws = (!$allDb && $d === 'albums') ? (array)get_opt('mandatory_kw', []) : [];
        if ($mandKws) {
            $kw = array_values(array_diff($kw, array_map('trim', $mandKws)));
        }
        sort($kw, SORT_NATURAL | SORT_FLAG_CASE);

        // Compteurs par type (img / anim / vid). Requete separee : NON jointe
        // a photo_kw (sinon on raterait les photos sans IPTC).
        $tSql = "SELECT
            SUM(CASE WHEN p.is_video=0 AND p.is_animated=0 AND p.is_document=0 THEN 1 ELSE 0 END) AS img,
            SUM(CASE WHEN p.is_animated=1 THEN 1 ELSE 0 END) AS anim,
            SUM(CASE WHEN p.is_video=1 THEN 1 ELSE 0 END) AS vid,
            SUM(CASE WHEN p.is_document=1 THEN 1 ELSE 0 END) AS doc
            FROM photo p
            WHERE p.path LIKE ? ESCAPE '\\'";
        $tParams = $params;
        if ($groupSql) $tSql .= " AND $groupSql";
        // mandSql doit etre re-applique au tSql aussi : sinon les compteurs
        // de types incluraient des photos qui ne portent pas les kw obligatoires.
        if ($mandSql)  $tSql .= " AND $mandSql";
        $tStmt = $db->prepare($tSql);
        $tStmt->execute($tParams);
        $tRow = $tStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $types = [
            'img'  => (int)($tRow['img']  ?? 0),
            'anim' => (int)($tRow['anim'] ?? 0),
            'vid'  => (int)($tRow['vid']  ?? 0),
            'doc'  => (int)($tRow['doc']  ?? 0),
        ];
        // Compteurs par mot-cle, sur le MEME perimetre que la liste : les
        // chiffres affiches doivent correspondre a ce que la recherche
        // search_kw peut effectivement retourner (album du groupe, ou toute
        // la base pour un super-admin en mode allDb).
        $kwCounts = [];
        if ($kw) {
            $cSql = "SELECT k.kw, COUNT(*) AS cnt FROM photo_kw k
                     JOIN photo p ON p.path = k.path
                     WHERE p.path LIKE ? ESCAPE '\\'";
            $cParams = [$params[0]];
            if ($groupSql) { $cSql .= " AND $groupSql"; foreach ($groupParams as $p) $cParams[] = $p; }
            if ($mandSql)  { $cSql .= " AND $mandSql";  foreach ($mandParams as $p) $cParams[] = $p; }
            $cSql .= " GROUP BY k.kw";
            $cStmt = $db->prepare($cSql);
            $cStmt->execute($cParams);
            foreach ($cStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $kwCounts[$row['kw']] = (int)$row['cnt'];
            }
        }
        api_send(['kw' => $kw, 'types' => $types, 'kwCounts' => $kwCounts ?: null]);
        return;
    }

    // Repli FS.
    $set = [];
    $walk = function ($dir) use (&$walk, &$set) {
        if (!verif_droits($dir, -1)) return;
        $dh = @opendir($dir);
        if (!$dh) return;
        while (false !== ($f = readdir($dh))) {
            if ($f === '.' || $f === '..' || $f === 'm' || substr($f, 0, 1) === '.' || substr($f, 0, 1) === '@') continue;
            $full = "$dir/$f";
            if (is_dir($full)) { $walk($full); continue; }
            if (!is_image($f)) continue;
            if (!verif_droits($dir)) continue;
            $kw = iptc_kw_cached($full);
            foreach ($kw as $k) $set[$k] = true;
        }
        closedir($dh);
    };
    $walk($d);
    $kw = array_keys($set);
    sort($kw, SORT_NATURAL | SORT_FLAG_CASE);
    api_send(['kw' => $kw]);
}

// ---------------------------------------------------------------------------
// Full metadata for ONE photo: EXIF + birthday-based age + comment + geo.

function action_photo() {
    $f = safe_path($_GET['f'] ?? '');
    // ?all=1 : legende d'une photo du diaporama "toute la collection" (hors
    // perimetre du groupe). Cf. thumb.php : ouvert a toute session authentifiee.
    $allScope = !empty($_GET['all']);
    if (!$f || !is_file($f) || (!$allScope && !verif_droits(dirname($f)))) api_error('forbidden', 403);

    $exif = is_image($f) ? exif_data($f) : null;
    // Fallbacks pour la date quand l'EXIF natif est vide :
    //   Fallback : parser du nom de fichier (ex: 2026-04-25 17-33-55_1.jpg)
    $date = $exif['date'] ?? null;
    if (!$date && is_image($f)) {
        if (!$date && function_exists('date_from_filename')) {
            $fn = date_from_filename(basename($f));
            if ($fn) {
                $date = $fn;
                if (is_array($exif)) $exif['date'] = $fn;
            }
        }
    }
    $kw = is_image($f) ? iptc_kw_cached($f) : [];
    // Ages des personnes mentionnees (via IPTC) a la date de la photo.
    // Map keyword -> { name, age:{y,m,d,neg} } pour affichage tooltip.
    $kwAges = [];
    if (function_exists('geneal_age_for_keyword')) {
        foreach ($kw as $k) {
            $ka = geneal_age_for_keyword($k, $date);
            if ($ka) $kwAges[$k] = $ka;
        }
    }

    // Ville de prise de vue : IPTC (City/Sub-location) si present, sinon
    // geocodage inverse des coords GPS (Nominatim, mis en cache).
    $city = (is_image($f) && function_exists('photo_city')) ? photo_city($f) : null;

    api_send([
        'file'    => $f,
        'name'    => basename($f),
        'note'    => note_get($f),
        'date'    => $date,
        'city'    => $city,
        'comment' => $exif['comment'] ?? null,
        'geo'     => $exif['geo']     ?? null,
        'kw_ages' => (object)$kwAges,
        'exif'    => $exif,
        'kw'      => $kw,
    ]);
}

// ---------------------------------------------------------------------------

function action_rate() {
    global $_admin;
    if (!$_admin) api_error('admin required', 403);

    $f = $_POST['f'] ?? $_GET['f'] ?? '';
    $n = (int)($_POST['n'] ?? $_GET['n'] ?? 0);
    if ($n < 1 || $n > 5) api_error('note must be 1..5');

    $f = safe_path($f);
    if (!$f || !is_file($f) || !verif_droits(dirname($f))) api_error('forbidden', 403);

    note_set($f, $n);
    if (!notes_save()) api_error('cannot write notes', 500);

    api_send(['ok' => true, 'file' => $f, 'note' => $n]);
}

// ---------------------------------------------------------------------------

function action_note_min() {
    global $_admin, $_super;
    $n = (int)($_GET['n'] ?? 0);
    // n=0 = "afficher tout" : autorise uniquement pour admin / super-admin
    // (sinon le visiteur lambda pourrait contourner le plancher du groupe).
    $minAllowed = ($_admin || $_super || !empty($_SESSION['ever_super'])) ? 0 : 1;
    if ($n > 5) api_error('note hors plage');
    if ($n < $minAllowed) $n = $minAllowed;
    $_SESSION['note_min'] = $n;
    api_send(['ok' => true, 'note_min' => note_min_session()]);
}

// ---------------------------------------------------------------------------
// Admin elevation (without changing the session's primary password)
// ---------------------------------------------------------------------------

function action_auth_admin() {
    global $_gr, $_super, $_global;
    if ($_super) api_send(['ok' => true]);  // already top-level
    if ($_gr === '') api_error('no group');

    $body = read_json_body_simple();
    $pass = trim((string)($body['pass'] ?? $body['password'] ?? ''));
    if ($pass === '') api_error('wrong password', 403);

    // Compare en clair OU contre un hash password_hash().
    $match = function ($expected) use ($pass) {
        $expected = trim((string)$expected);
        if ($expected === '') return false;
        if (preg_match('/^\$(2y|2a|argon2i|argon2id)\$/', $expected)) {
            return password_verify($pass, $expected);
        }
        return hash_equals($expected, $pass);
    };

    $G = current_group();
    $isSuper = $match($_global['super_admin_pass'] ?? '');
    $isAdmin = $isSuper || $match($G['admin_pass'] ?? '');

    if (!$isAdmin) api_error('wrong password', 403);

    if (!isset($_SESSION['admin_unlocked'])) $_SESSION['admin_unlocked'] = [];
    $_SESSION['admin_unlocked'][$_gr] = true;

    // Seul le mot de passe super ouvre la console admin et leve le test_mode.
    if ($isSuper) {
        $_SESSION['ever_super'] = true;
        unset($_SESSION['test_mode']);
    }
    api_send(['ok' => true, 'super' => $isSuper]);
}

function action_logout_admin() {
    global $_gr, $_super;
    if (!empty($_SESSION['admin_unlocked'][$_gr])) {
        unset($_SESSION['admin_unlocked'][$_gr]);
    }
    // Si l'utilisateur n'est pas super-admin via son mot de passe URL (=
    // _super=true vient seulement de la session apres saisie auth_admin),
    // on retire aussi ever_super pour vraiment "fermer le cadenas" sur
    // tous les albums (sinon il resterait admin partout via ever_super).
    if (!$_super) {
        unset($_SESSION['ever_super']);
    }
    api_send(['ok' => true]);
}

// ---------------------------------------------------------------------------
// Photo admin actions (delete, move) - require admin in current group
// ---------------------------------------------------------------------------

function action_delete_photo() {
    global $_admin;
    if (!$_admin) api_error('admin required', 403);
    $body = read_json_body_simple();
    $f = safe_path((string)($body['f'] ?? ''));
    // is_link : un raccourci video dont la cible est illisible/absente echoue a
    // is_file() mais doit rester supprimable.
    if (!$f || !(is_file($f) || is_link($f)) || !verif_droits(dirname($f))) api_error('forbidden', 403);

    purge_thumbs($f);
    if (!@unlink($f)) api_error('delete failed', 500);
    if (function_exists('index_remove_file')) index_remove_file($f);

    // Drop the rating if it had one
    global $_notes, $_notes_dirty;
    $key = strip_order($f);
    if (isset($_notes[$key])) { unset($_notes[$key]); $_notes_dirty = true; }

    api_send(['ok' => true]);
}

function action_move_photo() {
    global $_admin;
    if (!$_admin) api_error('admin required', 403);
    $body = read_json_body_simple();
    $f      = safe_path((string)($body['f']      ?? ''));
    $target = safe_path((string)($body['target'] ?? ''));
    if (!$f || !is_file($f))                 api_error('source not found', 404);
    if (!$target || !is_dir($target))        api_error('target not found', 404);
    if (!verif_droits(dirname($f)))          api_error('forbidden source', 403);
    // Cible : tout admin peut deplacer vers n'importe quel dossier d'albums/
    // (safe_path + is_dir garantissent deja un dossier valide sous albums/).
    // On ne verifie donc PAS l'appartenance de la cible au groupe.

    $dest = $target . '/' . basename($f);
    if (realpath(dirname($f)) === realpath($target)) api_error('same directory');
    if (file_exists($dest)) api_error('a file with that name already exists in target', 409);

    purge_thumbs($f);
    if (!@rename($f, $dest)) api_error('move failed', 500);
    if (function_exists('index_rename_file')) index_rename_file($f, $dest);

    // Migrate the note key
    global $_notes, $_notes_dirty;
    $oldKey = strip_order($f);
    $newKey = strip_order($dest);
    if (isset($_notes[$oldKey])) {
        $_notes[$newKey] = $_notes[$oldKey];
        unset($_notes[$oldKey]);
        $_notes_dirty = true;
    }

    api_send(['ok' => true, 'new_path' => $dest]);
}

// Tourne une photo de 90 degres EN PLACE (admin). Utile pour les images dont
// l'orientation EXIF a ete "cuite" a 1 lors d'un redimensionnement (le tag est
// perdu, la detection auto de action_admin_resize_scan ne les voit plus).
// dir = 'cw' (horaire) ou 'ccw' (anti-horaire).
// Preserve l'EXIF (APP1) et les mots-cles IPTC (APP13), qui seraient sinon
// effaces par le re-encodage GD.
function action_rotate_photo() {
    global $_admin;
    if (!$_admin) api_error('admin required', 403);
    if (!function_exists('imagerotate')) api_error('GD imagerotate indisponible', 500);

    $f   = $_POST['f']   ?? $_GET['f']   ?? '';
    $dir = $_POST['dir'] ?? $_GET['dir'] ?? 'cw';
    $f = safe_path($f);
    if (!$f || !is_file($f) || !verif_droits(dirname($f))) api_error('forbidden', 403);

    $info = @getimagesize($f);
    if (!$info) api_error('not an image', 415);
    $type = $info[2];
    switch ($type) {
        case IMAGETYPE_JPEG: $im = @imagecreatefromjpeg($f); break;
        case IMAGETYPE_PNG:  $im = @imagecreatefrompng($f);  break;
        case IMAGETYPE_GIF:  $im = @imagecreatefromgif($f);  break;
        default: api_error('format non supporte', 415);
    }
    if (!$im) api_error('lecture image echouee', 500);

    // Capture les mots-cles IPTC AVANT (GD efface tous les segments meta).
    $kw = [];
    if ($type === IMAGETYPE_JPEG) {
        $gi = [];
        if (@getimagesize($f, $gi) && !empty($gi['APP13'])) {
            $p = @iptcparse($gi['APP13']);
            if (!empty($p['2#025'])) $kw = array_values((array)$p['2#025']);
        }
    }

    // imagerotate : angle POSITIF = anti-horaire. 'cw' = -90, 'ccw' = +90.
    $angle = ($dir === 'ccw') ? 90 : -90;
    $rot = imagerotate($im, $angle, 0);
    imagedestroy($im);
    if (!$rot) api_error('rotation echouee', 500);
    $newW = imagesx($rot);
    $newH = imagesy($rot);

    $tmp = $f . '.rot.tmp.' . getmypid();
    if ($type === IMAGETYPE_PNG)      $okWrite = @imagepng($rot, $tmp);
    elseif ($type === IMAGETYPE_GIF)  $okWrite = @imagegif($rot, $tmp);
    else                              $okWrite = @imagejpeg($rot, $tmp, 88);
    imagedestroy($rot);
    if (!$okWrite || !is_file($tmp)) { @unlink($tmp); api_error('ecriture echouee', 500); }

    // Preserve l'EXIF (APP1) depuis l'original, dims corrigees + Orientation=1.
    if ($type === IMAGETYPE_JPEG) @copy_exif_app1_php($f, $tmp, $newW, $newH);

    purge_thumbs($f);
    if (!@rename($tmp, $f)) { @unlink($tmp); api_error('remplacement echoue', 500); }
    @chmod($f, 0666);

    // Re-injecte les mots-cles IPTC perdus au re-encodage.
    if ($kw) @iptc_set_keywords($f, $kw);

    // Force la resynchro base (dimensions inversees, orientation=1, mots-cles).
    if (function_exists('index_sync_file')) index_sync_file($f, true);

    clearstatcache(true, $f);
    api_send(['ok' => true, 'w' => $newW, 'h' => $newH, 'v' => @filemtime($f) ?: time()]);
}

function read_json_body_simple() {
    $raw = file_get_contents('php://input');
    $j   = json_decode($raw, true);
    if (!is_array($j)) api_error('invalid JSON body');
    return $j;
}

// ---------------------------------------------------------------------------
// Upload (admin only). Multipart form: target=<dir>, files[]=<File> ...
// ---------------------------------------------------------------------------

function action_bulk_delete() {
    global $_admin, $_notes, $_notes_dirty;
    if (!$_admin) api_error('admin required', 403);
    $body = read_json_body_simple();
    $files = is_array($body['files'] ?? null) ? $body['files'] : [];
    $ok = []; $errors = [];
    foreach ($files as $f) {
        $f = safe_path((string)$f);
        if (!$f || !(is_file($f) || is_link($f)) || !verif_droits(dirname($f))) {
            $errors[] = ['f' => $f, 'error' => 'forbidden'];
            continue;
        }
        purge_thumbs($f);
        if (!@unlink($f)) {
            $errors[] = ['f' => $f, 'error' => 'unlink failed'];
            continue;
        }
        if (function_exists('index_remove_file')) index_remove_file($f);
        $key = strip_order($f);
        if (isset($_notes[$key])) { unset($_notes[$key]); $_notes_dirty = true; }
        $ok[] = $f;
    }
    api_send(['ok' => true, 'deleted' => count($ok), 'errors' => $errors]);
}

function action_bulk_move() {
    global $_admin, $_notes, $_notes_dirty;
    if (!$_admin) api_error('admin required', 403);
    $body   = read_json_body_simple();
    $target = safe_path((string)($body['target'] ?? ''));
    $files  = is_array($body['files'] ?? null) ? $body['files'] : [];
    if (!$target || !is_dir($target))    api_error('target not found', 404);
    // Cible libre pour tout admin (n'importe quel dossier d'albums/) ; la
    // source reste verifiee par photo (verif_droits ci-dessous).

    $ok = []; $errors = [];
    foreach ($files as $f) {
        $f = safe_path((string)$f);
        if (!$f || !is_file($f) || !verif_droits(dirname($f))) {
            $errors[] = ['f' => $f, 'error' => 'forbidden'];
            continue;
        }
        if (realpath(dirname($f)) === realpath($target)) {
            $errors[] = ['f' => $f, 'error' => 'same dir'];
            continue;
        }
        $dest = $target . '/' . basename($f);
        if (file_exists($dest)) {
            $errors[] = ['f' => $f, 'error' => 'name conflict'];
            continue;
        }
        purge_thumbs($f);
        if (!@rename($f, $dest)) {
            $errors[] = ['f' => $f, 'error' => 'rename failed'];
            continue;
        }
        if (function_exists('index_rename_file')) index_rename_file($f, $dest);
        $oldKey = strip_order($f);
        $newKey = strip_order($dest);
        if (isset($_notes[$oldKey])) {
            $_notes[$newKey] = $_notes[$oldKey];
            unset($_notes[$oldKey]);
            $_notes_dirty = true;
        }
        $ok[] = ['from' => $f, 'to' => $dest];
    }
    api_send(['ok' => true, 'moved' => count($ok), 'errors' => $errors]);
}

function action_bulk_copy() {
    global $_admin, $_notes, $_notes_dirty;
    if (!$_admin) api_error('admin required', 403);
    $body   = read_json_body_simple();
    $target = safe_path((string)($body['target'] ?? ''));
    $files  = is_array($body['files'] ?? null) ? $body['files'] : [];
    if (!$target || !is_dir($target))    api_error('target not found', 404);
    // Cible libre pour tout admin (n'importe quel dossier d'albums/) ; la
    // source reste verifiee par photo (verif_droits ci-dessous).

    $ok = []; $errors = [];
    foreach ($files as $f) {
        $f = safe_path((string)$f);
        if (!$f || !is_file($f) || !verif_droits(dirname($f))) {
            $errors[] = ['f' => $f, 'error' => 'forbidden'];
            continue;
        }
        // Calcul du nom de destination : si meme dossier, suffixe _copie ;
        // sinon nom identique. Conflits resolus par incrementation.
        $sameDir = (realpath(dirname($f)) === realpath($target));
        if ($sameDir) {
            $base = pathinfo(basename($f), PATHINFO_FILENAME);
            $ext  = pathinfo(basename($f), PATHINFO_EXTENSION);
            $dest = $target . '/' . $base . '_copie' . ($ext !== '' ? '.' . $ext : '');
            $i = 2;
            while (file_exists($dest)) {
                $dest = $target . '/' . $base . '_copie' . $i . ($ext !== '' ? '.' . $ext : '');
                $i++;
            }
        } else {
            $dest = $target . '/' . basename($f);
            if (file_exists($dest)) {
                $errors[] = ['f' => $f, 'error' => 'name conflict'];
                continue;
            }
        }
        if (!@copy($f, $dest)) {
            $errors[] = ['f' => $f, 'error' => 'copy failed'];
            continue;
        }
        @chmod($dest, 0666);
        // Copie la note
        $oldKey = strip_order($f);
        $newKey = strip_order($dest);
        if (isset($_notes[$oldKey]) && !isset($_notes[$newKey])) {
            $_notes[$newKey] = $_notes[$oldKey];
            $_notes_dirty = true;
        }
        // Miniatures : copie les caches existants (rapide, contenu identique
        // a la source). Comble les manquantes via pre_generate_thumbs si
        // c'est une image. (Videos : pas de miniatures GD.)
        if (function_exists('copy_thumb_cache')) copy_thumb_cache($f, $dest);
        if (is_image(basename($dest))) pre_generate_thumbs($dest);
        // Index DB
        if (function_exists('index_sync_file')) index_sync_file($dest);
        $ok[] = ['from' => $f, 'to' => $dest];
    }
    if ($_notes_dirty) notes_save();
    api_send(['ok' => true, 'copied' => count($ok), 'errors' => $errors]);
}

function action_bulk_rate() {
    global $_admin;
    if (!$_admin) api_error('admin required', 403);
    $body  = read_json_body_simple();
    $files = is_array($body['files'] ?? null) ? $body['files'] : [];
    $n     = (int)($body['n'] ?? 0);
    if ($n < 1 || $n > 5) api_error('note must be 1..5');
    $ok = 0;
    foreach ($files as $f) {
        $f = safe_path((string)$f);
        if (!$f || !is_file($f) || !verif_droits(dirname($f))) continue;
        note_set($f, $n);
        $ok++;
    }
    if (!notes_save()) api_error('save failed', 500);
    api_send(['ok' => true, 'rated' => $ok]);
}

function action_set_exif_date() {
    global $_admin, $_notes, $_notes_dirty;
    if (!$_admin) api_error('admin required', 403);
    $body  = read_json_body_simple();
    $files = is_array($body['files'] ?? null) ? $body['files'] : [];
    // Renommage du fichier selon la nouvelle date (case cochee cote UI).
    $doRename = !empty($body['renameFile']);
    $date  = trim((string)($body['date'] ?? ''));
    $hasDate = $date !== '';
    if ($hasDate && !preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $date)) {
        api_error('bad date format (YYYY-MM-DD or YYYY-MM-DD HH:MM:SS)');
    }
    $exifDate = '';
    $ts = 0;
    if ($hasDate) {
        if (strlen($date) === 10) $date .= ' 00:00:00';
        elseif (strlen($date) === 16) $date .= ':00';
        $exifDate = str_replace('-', ':', substr($date, 0, 10)) . substr($date, 10);
        $ts = strtotime($date);
    }

    // Optional UserComment (free text). When present overwrite the comment
    // segment of "comment;geo"; when explicitly empty clear it (but keep geo).
    $hasComment = array_key_exists('comment', $body);
    $comment    = trim((string)($body['comment'] ?? ''));
    $comment    = preg_replace('/[\x00-\x1F]+/', ' ', $comment);
    // Drapeaux explicites pour vider la date / le commentaire des EXIF.
    $clearDate    = !empty($body['clearDate']);
    $clearComment = !empty($body['clearComment']);

    // IPTC : add/remove diff (utilisé par l'UI). On accepte aussi `iptc`
    // (legacy) qui est traité comme add seul.
    $cleanList = function($a) {
        if (!is_array($a)) return [];
        return array_values(array_filter(array_map(function($s) { return trim((string)$s); }, $a)));
    };
    $iptcAdd    = $cleanList($body['iptcAdd']    ?? $body['iptc'] ?? []);
    $iptcRemove = $cleanList($body['iptcRemove'] ?? []);

    $ok = 0; $errors = []; $exifApplied = false; $renamed = 0;
    foreach ($files as $f) {
        $f = safe_path((string)$f);
        if (!$f || !is_file($f) || !verif_droits(dirname($f))) {
            $errors[] = ['f' => $f, 'error' => 'forbidden'];
            continue;
        }
        $changed = false;
        // Mots-cles : applicable aux images (IPTC dans le JPEG) ET aux videos
        // iptc_set_keywords se charge de brancher sur le bon mecanisme selon le type.
        if (($iptcAdd || $iptcRemove) && (is_image($f) || is_video($f))) {
            $current = iptc_kw_cached($f);
            $set = array_flip($current);
            foreach ($iptcAdd    as $k) $set[$k] = true;
            foreach ($iptcRemove as $k) unset($set[$k]);
            $merged = array_keys($set);
            if ($merged !== $current) {
                if (!iptc_set_keywords($f, $merged)) {
                    $errors[] = ['f' => $f, 'error' => 'kw write failed'];
                    continue;
                }
                $changed = true;
            }
        }
        // Ecriture REELLE des 3 dates EXIF dans le JPEG (DateTimeOriginal +
        // CreateDate + ModifyDate) via exiftool. Sans ca, on ne changeait que
        // le mtime du fichier et la vraie DateTimeOriginal restait en place :
        // la date affichee ne bougeait pas. Limite aux JPEG (seul format dont
        // exif_read_data relit l'EXIF pour reconstruire l'index).
        $isJpeg = (bool)preg_match('/\.jpe?g$/i', basename($f));
        if (($hasDate || $clearDate) && $isJpeg) {
            $target = $clearDate ? '' : $exifDate;
            if (exif_set_all_dates($f, $target)) {
                $changed = true;
                $exifApplied = true;
            } else {
                $errors[] = ['f' => $f, 'error' => 'exif date write failed (pas de tag date + exiftool/perl absent)'];
            }
        }
        if ($hasDate) @touch($f, $ts);

        // Ecriture REELLE du commentaire (EXIF UserComment) dans le JPEG. Avant,
        // $comment/$clearComment etaient lus mais JAMAIS ecrits -> le bouton EXIF
        // ne mettait pas le commentaire a jour. On preserve la partie "geo" du
        // format historique "commentaire;geo" stocke dans UserComment.
        if (($hasComment || $clearComment) && $isJpeg) {
            $meta = function_exists('exif_data') ? exif_data($f) : null;
            $geo  = (is_array($meta) && isset($meta['geo'])) ? (string)$meta['geo'] : '';
            $newCmt = $clearComment ? '' : $comment;
            $value  = $newCmt;
            if ($geo !== '') $value .= ';' . $geo;
            if (exif_set_user_comment($f, $value)) {
                $changed = true;
            } else {
                $errors[] = ['f' => $f, 'error' => 'comment write failed (pas de bloc EXIF + exiftool/perl absent)'];
            }
        }

        // Renommage du fichier selon la nouvelle date (si demande). Independant
        // de l'ecriture EXIF : pour une photo SANS EXIF, c'est le nom qui porte
        // la date (date_from_filename), donc renommer suffit a la changer.
        $cur = $f;
        if ($doRename && $hasDate && !$clearDate && function_exists('filename_with_date')) {
            $newName = filename_with_date(basename($f), $exifDate);
            if ($newName && $newName !== basename($f)) {
                $dir  = dirname($f);
                $dest = "$dir/$newName";
                // Collision : insere un suffixe -2, -3... avant l'extension.
                if (file_exists($dest) && @realpath($dest) !== @realpath($f)) {
                    $ext    = pathinfo($newName, PATHINFO_EXTENSION);
                    $stem   = pathinfo($newName, PATHINFO_FILENAME);
                    $dotExt = $ext !== '' ? ".$ext" : '';
                    $n = 2;
                    do { $dest = "$dir/$stem-$n$dotExt"; $n++; }
                    while (file_exists($dest) && $n < 1000);
                }
                purge_thumbs($f);
                if (@rename($f, $dest)) {
                    if (function_exists('index_rename_file')) index_rename_file($f, $dest);
                    // Migre la cle de note (comme action_move_photo).
                    $oldKey = strip_order($f); $newKey = strip_order($dest);
                    if (isset($_notes[$oldKey])) {
                        $_notes[$newKey] = $_notes[$oldKey];
                        unset($_notes[$oldKey]);
                        $_notes_dirty = true;
                    }
                    $cur = $dest;
                    $renamed++;
                } else {
                    $errors[] = ['f' => $f, 'error' => 'rename failed'];
                }
            }
        }

        // Sync index DB pour ce fichier. FORCE obligatoire : apres une ecriture
        // IPTC, le @touch ci-dessus remet souvent le mtime a la date EXIF de la
        // photo (= le mtime deja en base), donc le garde-fou mtime de
        // index_sync_file sauterait la mise a jour et la base resterait perimee.
        if ($changed || $hasDate) {
            if (function_exists('index_sync_file')) index_sync_file($cur, true);
            $ok++;
        }
    }
    // exiftool : indique au client si l'ecriture EXIF reelle est possible
    // (sinon il n'y a eu qu'un touch du mtime -> "(mtime seul)").
    api_send([
        'ok'       => true,
        'updated'  => $ok,
        'errors'   => $errors,
        'exiftool' => $exifApplied,
        'renamed'  => $renamed,
    ]);
}


// Partage d'une selection filtree (bouton "Partager" du filtre) : enregistre
// la liste des fichiers dans cache/shares (valable SHARE_TTL = 30 jours) et
// renvoie un jeton. Le destinataire ouvre share.php?s=<jeton>, qui n'affiche
// que ces fichiers. Seuls les fichiers que la session a le droit de voir sont
// retenus : ceux de son groupe, ou toute la base si la grille venait d'une
// recherche "toute la base" (all) et que le groupe n'est pas verrouille sur
// son album (opts.filter_album_only), comme pour la recherche elle-meme.
function action_share_create() {
    global $BASE_DIR;
    require_auth();
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') api_error('POST required', 405);
    $body  = read_json_body_simple();
    $files = is_array($body['files'] ?? null) ? $body['files'] : [];
    $title = trim(preg_replace('/[\x00-\x1F]+/', ' ', (string)($body['title'] ?? '')));
    if (function_exists('mb_substr')) $title = mb_substr($title, 0, 120, 'UTF-8');
    else                              $title = substr($title, 0, 120);
    $allDb = !empty($body['all']) && !get_opt('filter_album_only', false);
    if (count($files) > 5000) api_error('trop de fichiers (5000 max)');

    $db = db_get();
    $st = $db ? $db->prepare("SELECT width, height, disp_w, disp_h, ts, is_video
                              FROM photo WHERE path=?") : null;
    $items = []; $seen = [];
    foreach ($files as $f) {
        $f = safe_path((string)$f);
        if (!$f || isset($seen[$f]) || !is_file("$BASE_DIR/$f")) continue;
        if (!(is_image($f) || is_video($f))) continue;
        if (!$allDb && !verif_droits(dirname($f))) continue;
        $seen[$f] = true;
        $it = ['f' => $f, 'n' => basename($f), 'v' => is_video($f) ? 1 : 0,
               'w' => 0, 'h' => 0, 'ts' => 0];
        if ($st) {
            $st->execute([$f]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if ($r) {
                $it['w']  = (int)($r['disp_w'] ?: $r['width']);
                $it['h']  = (int)($r['disp_h'] ?: $r['height']);
                $it['ts'] = (int)$r['ts'];
                if (!empty($r['is_video'])) $it['v'] = 1;
            }
        }
        if (!$it['ts']) $it['ts'] = (int)@filemtime("$BASE_DIR/$f");
        $items[] = $it;
    }
    if (!$items) api_error('aucun fichier partageable (droits ?)', 403);

    $dir = share_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0777, true)) api_error('cannot create cache/shares', 500);
    // Menage : supprime les partages expires.
    foreach ((@glob("$dir/*.json") ?: []) as $old) {
        $o = @json_decode((string)@file_get_contents($old), true);
        if (is_array($o) && (int)($o['expires'] ?? 0) < time()) @unlink($old);
    }
    $token   = bin2hex(random_bytes(12));   // 24 caracteres hexa (cf. share_load)
    $expires = time() + SHARE_TTL;
    // Infos visibles par le destinataire : celles de l'info-bulle du groupe.
    $opts = share_view_opts([
        'tt_date' => get_opt('tt_date', get_opt('show_date', true)),
        'tt_age'  => get_opt('tt_age',  get_opt('show_age', true)),
        'tt_iptc' => get_opt('tt_iptc', false),
        'map'     => get_opt('map', false),
    ]);
    $S = [
        'title'   => $title,
        'created' => time(),
        'expires' => $expires,
        'opts'    => $opts,
        'items'   => $items,
    ];
    $json = json_encode($S, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false || @file_put_contents("$dir/" . share_filename($token, $title, $expires), $json) === false) {
        api_error('cannot write share', 500);
    }
    api_send(['ok' => true, 'token' => $token, 'count' => count($items), 'expires' => $expires]);
}


function action_create_subdir() {
    global $_admin;
    if (!$_admin) api_error('admin required', 403);
    $body   = read_json_body_simple();
    $parent = safe_path((string)($body['parent'] ?? ''));
    $name   = trim((string)($body['name'] ?? ''));
    if (!$parent || !is_dir($parent)) api_error('parent not found', 404);
    if (!verif_droits($parent))       api_error('forbidden', 403);

    $clean = preg_replace('#[^A-Za-z0-9._\-]+#', '_', $name);
    if ($clean === '' || $clean === '.' || $clean === '..') api_error('invalid name');
    $newDir = "$parent/$clean";
    if (file_exists($newDir)) api_error('already exists', 409);
    if (!@mkdir($newDir, 0777)) api_error('mkdir failed', 500);
    api_send(['ok' => true, 'path' => $newDir]);
}

// ---------------------------------------------------------------------------
// Raccourcis video : lien symbolique vers une video stockee AILLEURS sur le
// NAS (autre partage), sans dupliquer le fichier. La video apparait dans
// l'album comme un media normal (miniature via ffmpeg, streaming via
// media.php) parce que is_file()/ffprobe suivent le symlink et que l'index
// preserve les chemins symlink (cf. db_relpath()).
// ---------------------------------------------------------------------------

// Racines autorisees pour les sources : les points de montage /volume* du NAS.
// Confine la navigation ET la creation de lien a l'interieur des volumes
// Synology (pas de traversee vers /etc, /usr, etc.).
function link_allowed_roots() {
    $roots = @glob('/volume*', GLOB_ONLYDIR) ?: [];
    return array_values(array_filter($roots, 'is_dir'));
}

// Valide qu'un chemin source absolu est bien sous un /volume*. Retourne le
// realpath canonique, ou null si hors perimetre / inexistant.
function link_resolve_source($p) {
    $p = (string)$p;
    if ($p === '' || strpos($p, "\0") !== false) return null;
    $rp = @realpath($p);
    if ($rp === false) return null;
    $rp = str_replace('\\', '/', $rp);
    foreach (link_allowed_roots() as $root) {
        $root = str_replace('\\', '/', $root);
        if ($rp === $root || strncmp($rp, $root . '/', strlen($root) + 1) === 0) {
            return $rp;
        }
    }
    return null;
}

// Comparateur de tri par 'name' (ordre naturel, insensible a la casse).
function link_cmp_name($a, $b) { return strnatcasecmp($a['name'], $b['name']); }

// Normalise les antislashs en slashs (paranoia multi-OS).
function link_norm_slash($p) { return str_replace('\\', '/', $p); }

// Entrees a ignorer lors du parcours (dossiers systeme Synology + speciales).
function link_skip_entry($name) {
    return $name === '.' || $name === '..' || $name === '' || $name[0] === '@'
        || $name === '#recycle' || $name === '#snapshot'
        || strcasecmp($name, 'Thumbs.db') === 0;
}

// Navigation cote serveur dans les partages du NAS (admin uniquement).
// ?d= vide      -> liste les partages (1er niveau sous chaque /volume*).
// ?d=<chemin>   -> liste sous-dossiers + fichiers video du dossier.
function action_link_browse() {
    global $_admin;
    if (!$_admin) api_error('admin required', 403);
    $d = (string)($_GET['d'] ?? '');

    if ($d === '') {
        $dirs = [];
        foreach (link_allowed_roots() as $root) {
            $dh = @opendir($root);
            if (!$dh) continue;
            while (false !== ($e = readdir($dh))) {
                if (link_skip_entry($e)) continue;
                if (is_dir("$root/$e")) $dirs[] = ['name' => $e, 'path' => "$root/$e"];
            }
            closedir($dh);
        }
        usort($dirs, 'link_cmp_name');
        api_send(['roots' => true, 'path' => '', 'parent' => null,
                  'dirs' => $dirs, 'files' => []]);
    }

    $rp = link_resolve_source($d);
    if ($rp === null || !is_dir($rp)) api_error('dossier hors perimetre ou introuvable', 404);

    $dirs = []; $files = [];
    $dh = @opendir($rp);
    if (!$dh) api_error('lecture impossible', 500);
    while (false !== ($e = readdir($dh))) {
        if (link_skip_entry($e)) continue;
        $full = "$rp/$e";
        if (is_dir($full)) {
            $dirs[] = ['name' => $e, 'path' => $full];
        } elseif (is_video($e)) {
            $files[] = ['name' => $e, 'path' => $full,
                        'size' => (int)(@filesize($full) ?: 0)];
        }
    }
    closedir($dh);
    usort($dirs,  'link_cmp_name');
    usort($files, 'link_cmp_name');

    // "Remonter" : si le dossier courant est un partage (parent = racine de
    // volume), on renvoie '' pour retomber sur la liste agregee des partages.
    $parent = str_replace('\\', '/', dirname($rp));
    $volRoots = array_map('link_norm_slash', link_allowed_roots());
    if (in_array($parent, $volRoots, true))      $parent = '';
    elseif (link_resolve_source($parent) === null) $parent = null;

    api_send(['roots' => false, 'path' => $rp, 'parent' => $parent,
              'dirs' => $dirs, 'files' => $files]);
}

// Cree des raccourcis (symlinks) vers des videos externes dans l'album cible,
// puis les indexe pour un affichage immediat.
function action_video_link() {
    global $_admin;
    if (!$_admin) api_error('admin required', 403);
    $body    = read_json_body_simple();
    $target  = safe_path((string)($body['target'] ?? ''));
    $sources = $body['sources'] ?? [];
    if (!$target || !is_dir($target))     api_error('album cible introuvable', 404);
    if (!verif_droits($target))           api_error('forbidden', 403);
    if (!is_array($sources) || !$sources) api_error('aucune source');
    if (!is_writable($target))
        api_error("dossier non inscriptible par le user web : $target", 500);
    if (!function_exists('symlink'))
        api_error('symlink() desactive dans ce PHP', 500);

    $linked = []; $errors = [];
    foreach ($sources as $src) {
        $rp = link_resolve_source((string)$src);
        if ($rp === null || !is_file($rp)) {
            $errors[] = ['src' => (string)$src, 'error' => 'hors perimetre ou introuvable'];
            continue;
        }
        if (!is_video(basename($rp))) {
            $errors[] = ['src' => (string)$src, 'error' => 'pas une video'];
            continue;
        }
        $name = trim(preg_replace('#[^A-Za-z0-9._\- ]+#', '_', basename($rp)));
        if ($name === '' || $name === '.' || $name === '..') {
            $errors[] = ['src' => (string)$src, 'error' => 'nom invalide'];
            continue;
        }
        $dest = "$target/$name";
        // is_link : file_exists() suit le lien et renvoie false si sa cible
        // est illisible -> symlink() echouerait ensuite en "File exists".
        if (file_exists($dest) || is_link($dest)) {
            $errors[] = ['src' => (string)$src, 'error' => 'existe deja : ' . $name];
            continue;
        }
        if (!@symlink($rp, $dest)) {
            $err = error_get_last();
            $errors[] = ['src' => (string)$src,
                         'error' => 'symlink echoue (' . ($err['message'] ?? '?') . ')'];
            continue;
        }
        if (function_exists('index_sync_file')) @index_sync_file($dest, true);
        $linked[] = ['name' => $name, 'src' => $rp];
    }
    api_send(['ok' => true, 'linked' => $linked, 'errors' => $errors]);
}

function action_rename_dir() {
    global $_admin, $_notes, $_notes_dirty;
    if (!$_admin) api_error('admin required', 403);
    $body    = read_json_body_simple();
    $dir     = safe_path((string)($body['dir'] ?? ''));
    $newName = trim((string)($body['new_name'] ?? ''));
    if (!$dir || !is_dir($dir))    api_error('not a dir', 404);
    if (!verif_droits($dir))       api_error('forbidden', 403);
    if ($dir === 'albums')         api_error('cannot rename root');

    $clean = preg_replace('#[^A-Za-z0-9._\-]+#', '_', $newName);
    if ($clean === '' || $clean === '.' || $clean === '..') api_error('invalid name');
    $parent  = dirname($dir);
    $newPath = "$parent/$clean";
    if (file_exists($newPath)) api_error('name conflict', 409);
    if (!@rename($dir, $newPath)) api_error('rename failed', 500);

    // Met a jour l'index DB pour toutes les photos sous l'ancien chemin.
    if (db_get()) {
        $db = db_get();
        $oldPrefix = $dir . '/';
        $rows = $db->prepare("SELECT path FROM photo WHERE path LIKE ? ESCAPE '\\'");
        $rows->execute([db_like_escape($dir) . '/%']);
        $up = $db->prepare("UPDATE photo SET path=?, dir=? WHERE path=?");
        $upKw = $db->prepare("UPDATE photo_kw SET path=? WHERE path=?");
        $db->beginTransaction();
        try {
            foreach ($rows->fetchAll(PDO::FETCH_COLUMN) as $oldP) {
                $newP = $newPath . '/' . substr($oldP, strlen($oldPrefix));
                $newD = dirname($newP); if ($newD === '.') $newD = '';
                $up->execute([$newP, $newD, $oldP]);
                $upKw->execute([$newP, $oldP]);
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            error_log('action_rename_dir: ' . $e->getMessage());
        }
    }

    // Migrate note keys whose path falls under this directory
    $oldPrefix = strip_order($dir) . '/';
    $newPrefix = strip_order($newPath) . '/';
    $newNotes = [];
    foreach ($_notes as $k => $v) {
        if (strpos($k, $oldPrefix) === 0) {
            $newNotes[$newPrefix . substr($k, strlen($oldPrefix))] = $v;
        } else {
            $newNotes[$k] = $v;
        }
    }
    $_notes = $newNotes;
    $_notes_dirty = true;

    api_send(['ok' => true, 'new_path' => $newPath]);
}

function action_delete_dir() {
    global $_admin;
    if (!$_admin) api_error('admin required', 403);
    $body = read_json_body_simple();
    $dir  = safe_path((string)($body['dir'] ?? ''));
    if (!$dir || !is_dir($dir)) api_error('not a dir', 404);
    if (!verif_droits($dir))    api_error('forbidden', 403);
    if ($dir === 'albums')      api_error('cannot delete root');

    // Check the dir is empty (ignore "." / ".." / hidden / "m" placeholder)
    $entries = @scandir($dir);
    if ($entries === false) api_error('cannot read dir', 500);
    foreach ($entries as $e) {
        if ($e === '.' || $e === '..' || $e === 'm' || $e === 'Thumbs.db') continue;
        api_error('directory not empty', 409);
    }
    if (!@rmdir($dir)) api_error('rmdir failed', 500);
    api_send(['ok' => true, 'parent' => dirname($dir)]);
}

function action_set_text() {
    global $_admin;
    if (!$_admin) api_error('admin required', 403);
    $body = read_json_body_simple();
    $dir  = safe_path((string)($body['dir'] ?? ''));
    $text = (string)($body['text'] ?? '');
    if (!$dir || !is_dir($dir)) api_error('not a dir', 404);
    if (!verif_droits($dir))    api_error('forbidden', 403);

    $base = strip_order(basename($dir));
    $file = "$dir/$base.txt";
    if (trim($text) === '') {
        if (is_file($file)) @unlink($file);
    } else {
        if (file_put_contents($file, $text) === false) api_error('write failed', 500);
        @chmod($file, 0666);
    }
    api_send(['ok' => true]);
}

function action_set_cover() {
    global $_admin;
    if (!$_admin) api_error('admin required', 403);

    $f = safe_path($_POST['f'] ?? $_GET['f'] ?? '');
    if (!$f || !is_file($f)) api_error('file not found', 404);
    if (!is_image(basename($f))) api_error('not an image');

    // Dossier cible : par defaut le dossier de la photo, mais l'utilisateur
    // peut designer un dossier ANCETRE (ex: photo dans Maxine/1an, cover de
    // Maxine).
    $targetDir = safe_path($_POST['dir'] ?? $_GET['dir'] ?? '');
    if (!$targetDir) $targetDir = dirname($f);
    if (!is_dir($targetDir)) api_error('target dir not found', 404);
    if (!verif_droits($targetDir)) api_error('forbidden', 403);

    // Validation : le dossier cible doit etre un ancetre (ou egal au) dossier
    // de la photo. On accepte aussi le meme dossier (cas legacy).
    $photoDir = dirname($f);
    if (strncmp($photoDir, $targetDir, strlen($targetDir)) !== 0) {
        api_error('target dir must be an ancestor of the photo dir', 400);
    }

    $rel = db_relpath($f);
    if (!$rel) api_error('file not under albums', 400);

    // Stocke le chemin RELATIF complet de la photo (pas juste son nom).
    cover_set($targetDir, $rel);
    covers_save();

    // Met a jour la DB : on RAZ d'abord toutes les is_cover qui pointaient
    // vers l'ancien chemin de couverture du targetDir (s'il y en avait une
    // qui n'est PLUS dans aucune entree covers.php), puis on flippe la
    // nouvelle.
    $db = db_get();
    if ($db) {
        // Calcule l'ensemble des paths effectivement marques cover dans
        // covers.php (un par dir). Tout path en DB avec is_cover=1 qui n'est
        // pas dans cet ensemble doit passer a 0.
        global $_covers;
        $stillCovers = [];
        foreach (($_covers ?? []) as $cd => $entry) {
            if ($entry === '' || $entry === null) continue;
            $cpath = (strpos($entry, '/') !== false) ? $entry : "$cd/$entry";
            $stillCovers[$cpath] = true;
        }
        if (count($stillCovers)) {
            $place = implode(',', array_fill(0, count($stillCovers), '?'));
            $sql = "UPDATE photo SET is_cover=0 WHERE is_cover=1 AND path NOT IN ($place)";
            $db->prepare($sql)->execute(array_keys($stillCovers));
        } else {
            $db->exec("UPDATE photo SET is_cover=0 WHERE is_cover=1");
        }
        $db->prepare("UPDATE photo SET is_cover=1 WHERE path=?")->execute([$rel]);
    }

    api_send(['ok' => true, 'cover' => $f, 'target_dir' => $targetDir]);
}

// Renvoie la liste des dossiers PARENTS ou l'on peut definir une couverture.
// Conditions cumulees : dans l'album, soit a deja une cover, soit aucun
// contenu direct. Le dossier courant n'est jamais inclus.
function action_cover_ancestors() {
    $d = safe_path($_GET['d'] ?? '');
    if (!$d) api_error('missing dir');
    api_send(['ancestors' => compute_cover_ancestors($d)]);
}

// Upload une image personnalisee comme couverture du dossier $dir (POST,
// multipart). L'image est sauvegardee en fichier cache <dir>/.cover.<ext>
// pour qu'elle ne pollue pas la galerie (l'indexer skip les fichiers
// cache). On stocke ".cover.<ext>" dans config/covers.php.
function action_upload_cover() {
    global $_admin;
    if (!$_admin) api_error('admin required', 403);

    $targetDir = safe_path($_POST['dir'] ?? '');
    if (!$targetDir || !is_dir($targetDir)) api_error('target dir invalid', 404);
    if (!verif_droits($targetDir)) api_error('forbidden', 403);

    if (empty($_FILES['file']) || ($_FILES['file']['error'] ?? -1) !== UPLOAD_ERR_OK) {
        api_error('upload failed: ' . ($_FILES['file']['error'] ?? 'no file'));
    }
    $tmp  = $_FILES['file']['tmp_name'];
    $orig = (string)$_FILES['file']['name'];
    if (!is_image($orig)) api_error('not an image');

    // Determine l'extension finale (jpg/jpeg/png/gif/webp). On normalise
    // jpeg -> jpg pour homogeneiser.
    $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION)) ?: 'jpg';
    if ($ext === 'jpeg') $ext = 'jpg';
    if (!in_array($ext, ['jpg', 'png', 'gif', 'webp'], true)) {
        api_error('extension non supportee : ' . $ext);
    }

    // Supprime les anciennes couvertures custom (toutes les .cover.* du dir).
    foreach (['jpg', 'png', 'gif', 'webp'] as $e) {
        $old = "$targetDir/.cover.$e";
        if (is_file($old)) {
            purge_thumbs($old);
            @unlink($old);
        }
    }

    $dest = "$targetDir/.cover.$ext";
    if (!@move_uploaded_file($tmp, $dest)) api_error('save failed', 500);
    @chmod($dest, 0666);

    // Pre-genere uniquement le 600 (taille des cartes de collection, ou la
    // cover est chargee en lot avec d'autres covers d'albums voisins, donc
    // ca evite des delais au 1er affichage). Le 1600 (hero, rare) sera
    // genere a la demande.
    $rp = @realpath($dest);
    if ($rp) {
        global $BASE_DIR;
        $cacheDir = "$BASE_DIR/cache/thumbs";
        if (!is_dir($cacheDir)) @mkdir($cacheDir, 0777, true);
        $key = md5($rp . '|600');
        $thumbDst = "$cacheDir/$key.jpg";
        if (!is_file($thumbDst) && function_exists('generate_thumb')) {
            generate_thumb($dest, $thumbDst, 600);
        }
    }

    // Met a jour covers.php (chemin RELATIF a BASE_DIR).
    cover_set($targetDir, "$targetDir/.cover.$ext");
    covers_save();

    // Met a jour la DB (si elle suit ce fichier - normalement pas, car les
    // fichiers caches sont skip par l'indexer).
    if (function_exists('index_sync_file')) index_sync_file($dest);

    api_send(['ok' => true, 'cover' => $dest]);
}

// Liste les photos avec GPS pour la vue carte. Param ?d=albums/... pour
// scoper a un dossier (recursif). Sans `d` : tout l'album du groupe courant.
// Renvoie {items: [{f, n, lat, lng, ts, w, h, v}]}.
// Set GPS coords on a batch of selected photos. POST body :
//   { files: ['albums/.../a.jpg', ...], lat: 48.85, lng: 2.35 }
// Met a jour photo.lat/lng en DB (DB only, sans écriture EXIF).
function action_set_gps() {
    global $_admin, $BASE_DIR;
    if (!$_admin) api_error('admin required', 403);
    $body  = read_json_body_simple();
    $files = (array)($body['files'] ?? []);
    $lat   = isset($body['lat']) ? (float)$body['lat'] : null;
    $lng   = isset($body['lng']) ? (float)$body['lng'] : null;
    if ($lat === null || $lng === null) api_error('lat/lng requis');
    if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) api_error('coords hors plage');
    if (!$files) api_error('files vide');

    $db = db_get();
    if (!$db) api_error('SQLite indispo', 500);

    $up = $db->prepare("UPDATE photo SET lat=?, lng=? WHERE path=?");
    $ok = 0; $errors = [];
    foreach ($files as $rel) {
        $rel = (string)$rel;
        if (strncmp($rel, 'albums/', 7) !== 0) {
            $errors[] = ['path' => $rel, 'why' => 'hors albums/'];
            continue;
        }
        $abs = "$BASE_DIR/$rel";
        if (!is_file($abs)) {
            $errors[] = ['path' => $rel, 'why' => 'fichier introuvable'];
            continue;
        }
        $up->execute([$lat, $lng, $rel]);
        $ok++;
    }
    api_send(['ok' => $ok, 'errors' => $errors]);
}

function action_gps() {
    $d = safe_path($_GET['d'] ?? '');
    $db = db_get();
    if (!$db) api_error('SQLite indispo', 500);

    $params = [];
    $where = "p.lat IS NOT NULL AND p.lng IS NOT NULL";
    if ($d) {
        // Sous-arbre du dossier demande. ESCAPE '\\' = 1 backslash en SQL
        // (caractere d'echappement utilise par db_like_escape).
        $where .= " AND p.path LIKE ? ESCAPE '\\'";
        $params[] = db_like_escape($d) . '/%';
    }
    // Restriction droits du groupe courant.
    list($groupSql, $groupParams) = db_group_path_clause(current_group());
    if ($groupSql) {
        $where .= " AND $groupSql";
        foreach ($groupParams as $gp) $params[] = $gp;
    }
    // Note minimum (plancher du groupe, 0 pour les admins).
    $floor = effective_note_floor();
    $where .= " AND p.note >= ?";
    $params[] = $floor;

    $sql = "SELECT p.path, p.name, p.lat, p.lng, p.ts, p.width, p.height, p.is_video
            FROM photo p
            WHERE $where
            ORDER BY p.ts ASC, p.name ASC";
    $st = $db->prepare($sql);
    $st->execute($params);
    $items = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $items[] = [
            'f'   => $r['path'],
            'n'   => $r['name'],
            'lat' => (float)$r['lat'],
            'lng' => (float)$r['lng'],
            'ts'  => $r['ts'] !== null ? (int)$r['ts'] : 0,
            'w'   => $r['width']  !== null ? (int)$r['width']  : 0,
            'h'   => $r['height'] !== null ? (int)$r['height'] : 0,
            'v'   => (int)$r['is_video'],
        ];
    }
    api_send(['items' => $items]);
}

function action_unset_cover() {
    global $_admin;
    if (!$_admin) api_error('admin required', 403);

    $d = safe_path($_POST['d'] ?? $_GET['d'] ?? '');
    if (!$d || !is_dir($d)) api_error('not a directory', 404);
    if (!verif_droits($d)) api_error('forbidden', 403);

    // Nouveau modele : on retire l'entree de config/covers.php et on flippe
    // is_cover=0 sur toutes les photos du dossier.
    cover_unset($d);
    covers_save();

    // Nettoie les eventuels fichiers caches .cover.* (couverture personnalisee
    // uploadee). Les autres types de cover (legacy <base>.JPG, ou photo
    // designee depuis un sous-dossier) ne sont pas touches.
    foreach (['jpg', 'png', 'gif', 'webp'] as $e) {
        $f = "$d/.cover.$e";
        if (is_file($f)) {
            purge_thumbs($f);
            @unlink($f);
        }
    }

    // Recalcule is_cover proprement : tout path encore reference par une
    // entree de covers.php doit garder is_cover=1, tout le reste passe a 0.
    // (l'ancien code ne traitait que les photos du dossier $d, ce qui laissait
    // is_cover=1 sur les covers designees depuis un sous-dossier vers $d.)
    $db = db_get();
    if ($db) {
        global $_covers;
        $stillCovers = [];
        foreach (($_covers ?? []) as $cd => $entry) {
            if ($entry === '' || $entry === null) continue;
            $cpath = (strpos($entry, '/') !== false) ? $entry : "$cd/$entry";
            $stillCovers[$cpath] = true;
        }
        if (count($stillCovers)) {
            $place = implode(',', array_fill(0, count($stillCovers), '?'));
            $db->prepare("UPDATE photo SET is_cover=0 WHERE is_cover=1 AND path NOT IN ($place)")
               ->execute(array_keys($stillCovers));
        } else {
            $db->exec("UPDATE photo SET is_cover=0 WHERE is_cover=1");
        }
    }

    api_send(['ok' => true]);
}

// ---------------------------------------------------------------------------
// Genealogie : endpoints REST-like
// ---------------------------------------------------------------------------

// Liste complete : toutes les personnes (avec leurs voisins calcules) + la
// cover de chaque dossier (pour les vignettes UI). Reserve aux admins.
function action_geneal_list() {
    global $_super;
    if (!$_super && empty($_SESSION['ever_super'])) api_error('super-admin required', 403);
    $persons = [];
    foreach (geneal_persons() as $dir => $p) {
        $entry = $p;
        $entry['dir']  = $dir;
        $entry['name'] = ($entry['name'] !== '') ? $entry['name']
                       : display_name(basename($dir));
        $entry['neighbors'] = geneal_neighbors($dir);
        $entry['cover']     = cover_get_path($dir);
        $entry['exists']    = is_dir($dir);
        $persons[] = $entry;
    }
    // Tri stable : par nom (insensible a la casse).
    usort($persons, function ($a, $b) { return strcasecmp($a['name'], $b['name']); });
    // Personnages connus uniquement par mot-cle IPTC (sans dossier).
    $keywords = [];
    foreach (geneal_keywords() as $key => $kp) {
        $kp['key'] = $key;
        $keywords[] = $kp;
    }
    usort($keywords, function ($a, $b) {
        return strcasecmp($a['name'] !== '' ? $a['name'] : $a['iptc'],
                          $b['name'] !== '' ? $b['name'] : $b['iptc']);
    });
    api_send([
        'persons'   => $persons,
        'relations' => geneal_relations(),
        'keywords'  => $keywords,
    ]);
}

// Endpoint PUBLIC : retourne persons + relations pour la vue arbre genealogique
// du viewer. Pas d'auth admin, mais filtre les personnes dont le dossier n'est
// pas accessible par le groupe courant. Les relations vers une personne non
// visible sont aussi filtrees.
function action_geneal_view() {
    // Filtre supplementaire : les personnes "interdites" (opts.geneal_forbidden)
    // sont coupees du graphe, ainsi que tous les descendants qui ne sont
    // accessibles QUE par cette branche.
    $roots = array_values((array) get_opt('geneal_roots', []));
    $forbidden = array_values((array) get_opt('geneal_forbidden', []));
    $reachable = function_exists('geneal_reachable_dirs')
        ? array_flip(geneal_reachable_dirs($roots, $forbidden))
        : null;

    $persons = [];
    foreach (geneal_persons() as $dir => $p) {
        // Filtre : dossier accessible pour le groupe courant.
        if (!is_dir($dir) || !verif_droits($dir)) continue;
        // Filtre genealogie : si on a des roots configures, on ne montre que
        // les personnes reachables (= dans le BFS depuis roots, hors interdits).
        if ($reachable !== null && !isset($reachable[$dir])) continue;
        $persons[$dir] = [
            'dir'    => $dir,
            'name'   => ($p['name'] !== '') ? $p['name'] : display_name(basename($dir)),
            'born'   => $p['born'] ?? '',
            'died'   => $p['died'] ?? '',
            'gender' => $p['gender'] ?? '',
            'cover'  => cover_get_path($dir) ?: collection_find_subdir_cover($dir),
        ];
    }
    // Relations : on filtre celles qui pointent vers des persons inaccessibles.
    $relations = [];
    foreach (geneal_relations() as $r) {
        $t = $r['type'] ?? '';
        if ($t === 'parent') {
            $a = $r['parent'] ?? ''; $b = $r['child'] ?? '';
            if (isset($persons[$a]) && isset($persons[$b])) $relations[] = $r;
        } elseif ($t === 'spouse' || $t === 'ex') {
            $a = $r['a'] ?? ''; $b = $r['b'] ?? '';
            if (isset($persons[$a]) && isset($persons[$b])) $relations[] = $r;
        }
    }
    api_send([
        'persons'   => array_values($persons),
        'relations' => $relations,
    ]);
}

function action_geneal_save_person() {
    global $_super;
    if (!$_super && empty($_SESSION['ever_super'])) api_error('super-admin required', 403);
    $body = read_json_body_simple();
    $dir  = trim((string)($body['dir'] ?? ''));
    if ($dir === '') api_error('dir required');
    // Securite : le dir doit etre sous albums/ et exister.
    if (strncmp($dir, 'albums/', 7) !== 0) api_error('dir must be under albums/');
    if (!is_dir($dir)) api_error('dir not found', 404);
    geneal_set_person($dir, [
        'name'   => $body['name']   ?? '',
        'born'   => $body['born']   ?? '',
        'died'   => $body['died']   ?? '',
        'gender' => $body['gender'] ?? '',
        'notes'  => $body['notes']  ?? '',
        'iptc'   => $body['iptc']   ?? '',
    ]);
    if (!geneal_save()) api_error('save failed', 500);
    api_send(['ok' => true]);
}

function action_geneal_remove_person() {
    global $_super, $_groups, $BASE_DIR;
    if (!$_super && empty($_SESSION['ever_super'])) api_error('super-admin required', 403);
    $body = read_json_body_simple();
    $dir  = trim((string)($body['dir'] ?? ''));
    if ($dir === '') api_error('dir required');
    geneal_remove_person($dir);
    if (!geneal_save()) api_error('save failed', 500);
    // Propagation : retire $dir des opts geneal_roots / geneal_forbidden de
    // tous les groupes / albums, sinon il reste affiche en "toto (?)" dans
    // l'editeur d'album genealogique. Recompose aussi reps pour les albums
    // genealogiques (reps = BFS depuis roots, donc change avec roots).
    $groupsDirty = false;
    foreach ($_groups as $gk => $G) {
        $touched = false;
        foreach (['geneal_roots', 'geneal_forbidden'] as $opt) {
            $list = isset($G['opts'][$opt]) ? (array)$G['opts'][$opt] : [];
            if (!$list) continue;
            $filtered = array_values(array_filter($list, function ($v) use ($dir) { return $v !== $dir; }));
            if (count($filtered) !== count($list)) {
                $_groups[$gk]['opts'][$opt] = $filtered;
                $touched = true;
            }
        }
        if ($touched) {
            $opts = $_groups[$gk]['opts'];
            if (!empty($opts['geneal_tree']) && !empty($opts['geneal_roots'])) {
                $reachable = geneal_reachable_dirs(
                    (array)$opts['geneal_roots'],
                    (array)($opts['geneal_forbidden'] ?? [])
                );
                $reps = [];
                foreach ($reachable as $rd) {
                    $reps[] = (strncmp($rd, 'albums/', 7) === 0) ? substr($rd, 7) : $rd;
                }
                $_groups[$gk]['reps'] = $reps;
            }
            $groupsDirty = true;
        }
    }
    if ($groupsDirty) {
        if (!write_php_config("$BASE_DIR/config/groups.php", $_groups)) {
            api_error('cannot write groups.php', 500);
        }
    }
    api_send(['ok' => true]);
}

// Cree/met a jour un "personnage" connu uniquement par son mot-cle IPTC, sans
// dossier associe. Sert a renseigner une date de naissance pour afficher l'age
// sur les photos taguees avec ce mot-cle. Cle = mot-cle normalise (minuscules).
function action_geneal_save_keyword() {
    global $_super;
    if (!$_super && empty($_SESSION['ever_super'])) api_error('super-admin required', 403);
    $body = read_json_body_simple();
    $iptc = trim((string)($body['iptc'] ?? ''));
    if ($iptc === '') api_error('iptc required');
    // Si on renomme le mot-cle, on retire l'ancienne entree (cle differente).
    $oldKey = trim((string)($body['key'] ?? ''));
    if ($oldKey !== '' && $oldKey !== geneal_keyword_key($iptc)) {
        geneal_remove_keyword($oldKey);
    }
    geneal_set_keyword([
        'iptc'   => $iptc,
        'name'   => $body['name']   ?? '',
        'born'   => $body['born']   ?? '',
        'died'   => $body['died']   ?? '',
        'gender' => $body['gender'] ?? '',
        'notes'  => $body['notes']  ?? '',
    ]);
    if (!geneal_save()) api_error('save failed', 500);
    api_send(['ok' => true]);
}

function action_geneal_remove_keyword() {
    global $_super;
    if (!$_super && empty($_SESSION['ever_super'])) api_error('super-admin required', 403);
    $body = read_json_body_simple();
    $iptc = trim((string)($body['key'] ?? $body['iptc'] ?? ''));
    if ($iptc === '') api_error('iptc required');
    geneal_remove_keyword($iptc);
    if (!geneal_save()) api_error('save failed', 500);
    api_send(['ok' => true]);
}

// Crée/retire une relation parent ou spouse.
// Body : { type: 'parent', parent: <dir>, child: <dir> }
//     ou { type: 'spouse', a: <dir>, b: <dir> }
function action_geneal_set_relation() {
    global $_super;
    if (!$_super && empty($_SESSION['ever_super'])) api_error('super-admin required', 403);
    $body = read_json_body_simple();
    $type = (string)($body['type'] ?? '');
    if ($type === 'parent') {
        $parent = trim((string)($body['parent'] ?? ''));
        $child  = trim((string)($body['child']  ?? ''));
        if ($parent === '' || $child === '') api_error('parent + child requis');
        geneal_set_parent($parent, $child);
    } elseif ($type === 'spouse') {
        $a = trim((string)($body['a'] ?? ''));
        $b = trim((string)($body['b'] ?? ''));
        if ($a === '' || $b === '') api_error('a + b requis');
        geneal_set_spouse($a, $b);
    } elseif ($type === 'ex') {
        $a = trim((string)($body['a'] ?? ''));
        $b = trim((string)($body['b'] ?? ''));
        if ($a === '' || $b === '') api_error('a + b requis');
        geneal_set_ex($a, $b);
    } else api_error('type inconnu');
    if (!geneal_save()) api_error('save failed', 500);
    api_send(['ok' => true]);
}

function action_geneal_remove_relation() {
    global $_super;
    if (!$_super && empty($_SESSION['ever_super'])) api_error('super-admin required', 403);
    $body = read_json_body_simple();
    $type = (string)($body['type'] ?? '');
    if ($type === 'parent') {
        geneal_remove_parent((string)($body['parent'] ?? ''), (string)($body['child'] ?? ''));
    } elseif ($type === 'spouse') {
        geneal_remove_spouse((string)($body['a'] ?? ''), (string)($body['b'] ?? ''));
    } elseif ($type === 'ex') {
        geneal_remove_ex((string)($body['a'] ?? ''), (string)($body['b'] ?? ''));
    } else api_error('type inconnu');
    if (!geneal_save()) api_error('save failed', 500);
    api_send(['ok' => true]);
}

// Sauvegarde le layout manuel de l'arbre (drag & drop par l'admin de l'album).
// Body : { layout: { "0": ["albums/A", "", "albums/B"], "1": [...] } }
// Stocke dans opts.geneal_layout du groupe courant. Re-utilise normalize_opts
// indirectement via une copie minimale.
function action_geneal_layout_save() {
    global $_admin, $_groups, $_gr, $BASE_DIR;
    if (!$_admin) api_error('admin required', 403);
    if ($_gr === '' || !isset($_groups[$_gr])) api_error('group not found', 404);
    $body = read_json_body_simple();
    $layout = $body['layout'] ?? [];
    if (!is_array($layout)) api_error('layout must be an object');
    // Normalisation : filtre dirs orphelins, trim spacers en queue, ne garde
    // que ce qui est connu dans geneal_persons.
    $persons = function_exists('geneal_persons') ? geneal_persons() : [];
    $clean = [];
    foreach ($layout as $g => $slots) {
        if (!is_array($slots)) continue;
        $g = (int)$g;
        $row = [];
        foreach ($slots as $s) {
            $s = trim((string)$s);
            if ($s === '') { $row[] = ''; continue; }
            if (isset($persons[$s])) $row[] = $s;
        }
        while (!empty($row) && end($row) === '') array_pop($row);
        if ($row) $clean[$g] = array_values($row);
    }
    if (!isset($_groups[$_gr]['opts']) || !is_array($_groups[$_gr]['opts'])) {
        $_groups[$_gr]['opts'] = [];
    }
    if ($clean) $_groups[$_gr]['opts']['geneal_layout'] = $clean;
    else        unset($_groups[$_gr]['opts']['geneal_layout']);
    if (!write_php_config("$BASE_DIR/config/groups.php", $_groups)) {
        api_error('cannot write groups.php', 500);
    }
    api_send(['ok' => true]);
}

function action_upload_photo() {
    global $_admin;
    if (!$_admin) api_error('admin required', 403);

    // When the POST body exceeds php.ini "post_max_size", PHP silently
    // discards $_POST AND $_FILES - the request looks empty even though the
    // client sent data. Detect this and return a clear error.
    $contentLen = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($contentLen > 0 && empty($_POST) && empty($_FILES)) {
        $maxBytes = parse_ini_size((string) ini_get('post_max_size'));
        $sentMb   = round($contentLen / 1048576, 1);
        $maxMb    = $maxBytes ? round($maxBytes / 1048576, 1) : '?';
        api_error("Upload trop gros : {$sentMb} Mo envoy?s, max autoris? {$maxMb} Mo (php.ini post_max_size). R?duis le nombre/poids des fichiers.", 413);
    }

    $rawTarget = (string)($_POST['target'] ?? '');
    $target    = safe_path($rawTarget);
    if (!$target) api_error('target rejected by safe_path: ' . $rawTarget, 400);
    if (!is_dir($target)) api_error('target not found on disk: ' . $target, 404);
    if (!verif_droits($target)) api_error('forbidden target: ' . $target, 403);

    if (empty($_FILES['files']) || empty($_FILES['files']['name'])) {
        api_error('no files');
    }
    $f     = $_FILES['files'];
    $names = is_array($f['name'])     ? $f['name']     : [$f['name']];
    $tmps  = is_array($f['tmp_name']) ? $f['tmp_name'] : [$f['tmp_name']];
    $errs  = is_array($f['error'])    ? $f['error']    : [$f['error']];
    $sizes = is_array($f['size'])     ? $f['size']     : [$f['size']];

    $saved    = [];
    $replaced = [];
    $errors   = [];
    for ($i = 0; $i < count($names); $i++) {
        $orig = (string)$names[$i];
        if ($errs[$i] !== UPLOAD_ERR_OK) {
            $errors[] = ['name' => $orig, 'error' => 'upload error ' . $errs[$i]];
            continue;
        }
        // Sanitize filename: keep only safe chars
        $clean = preg_replace('#[^A-Za-z0-9._\-]+#', '_', basename($orig));
        if ($clean === '' || $clean === '.' || $clean === '..') {
            $errors[] = ['name' => $orig, 'error' => 'invalid name'];
            continue;
        }
        // Only images (and videos if you want - start with images)
        if (!is_image($clean) && !is_video($clean)) {
            $errors[] = ['name' => $orig, 'error' => 'not an image/video'];
            continue;
        }
        // Detection de doublon par phash AVANT sauvegarde : si un fichier
        // de meme contenu existe deja dans le dossier (meme renomme), on
        // refuse l'upload. Evite : drag-drop de la meme photo cree un
        // doublon parce que le nom differe legerement (sanitization).
        if (is_image($clean) && function_exists('compute_pixel_hash')) {
            $ph = compute_pixel_hash($tmps[$i]);
            if ($ph) {
                $db = db_get();
                if ($db) {
                    $st = $db->prepare("SELECT path FROM photo
                        WHERE dir=? AND phash=? LIMIT 1");
                    $st->execute([$target, $ph]);
                    $existing = $st->fetchColumn();
                    if ($existing) {
                        $errors[] = [
                            'name'  => $orig,
                            'error' => 'doublon : meme contenu deja present sous ' . basename($existing),
                        ];
                        continue;
                    }
                }
            }
        }
        $dest = $target . '/' . $clean;
        $wasExisting = is_file($dest);
        if ($wasExisting) {
            global $_notes, $_notes_dirty;
            $key = strip_order($dest);
            if (isset($_notes[$key])) { unset($_notes[$key]); $_notes_dirty = true; }
            purge_thumbs($dest);
            @unlink($dest);
        }
        if (!@is_uploaded_file($tmps[$i])) {
            $errors[] = ['name' => $orig, 'error' => 'not an uploaded file (tmp=' . $tmps[$i] . ')'];
            continue;
        }
        if (!is_writable($target)) {
            $errors[] = ['name' => $orig, 'error' => "target dir not writable by web user: $target"];
            continue;
        }
        if (!@move_uploaded_file($tmps[$i], $dest)) {
            $err = error_get_last();
            $errors[] = ['name' => $orig, 'error' => 'move_uploaded_file failed -> ' . $dest
                         . ' (' . ($err['message'] ?? 'no PHP error') . ')'];
            continue;
        }
        @chmod($dest, 0666);
        // Auto-resize if oversized + ensure EXIF date is present
        if (is_image($clean)) {
            global $_global;
            $maxH = (int)($_global['upload_max_h'] ?? 1000);
            if ($maxH > 0) maybe_resize($dest, $maxH);
            // Pre-generate the 3 cached sizes so first view is instant. Done
            // after resize so we hash the final pixels.
            pre_generate_thumbs($dest);
        }
        // Indexation DB (apres tous les changements EXIF/dimensions).
        if (function_exists('index_sync_file')) index_sync_file($dest);
        if ($wasExisting) $replaced[] = $dest;
        else              $saved[]    = $dest;
    }
    api_send(['ok' => true, 'saved' => $saved, 'replaced' => $replaced, 'errors' => $errors]);
}

// Copie le segment APP1 EXIF de $src vers $dst (JPEG), en patchant
// Orientation=1 et ExifImageWidth/Height=$newW/$newH dans la foulée.
// Copie le bloc APP1 EXIF en pur-PHP.
// Retourne true si le fichier $dst a été réécrit avec succès.
function copy_exif_app1_php(string $src, string $dst, int $newW, int $newH): bool {
    $srcBytes = @file_get_contents($src);
    $dstBytes = @file_get_contents($dst);
    if (!$srcBytes || !$dstBytes) return false;
    if (substr($srcBytes, 0, 2) !== "\xFF\xD8") return false;
    if (substr($dstBytes, 0, 2) !== "\xFF\xD8") return false;

    // Extrait le premier segment APP1 EXIF (commence par "Exif\0\0") du fichier source.
    $app1Content = null; // contenu après les 2 octets de longueur
    $pos = 2;
    $srcLen = strlen($srcBytes);
    while ($pos + 3 < $srcLen) {
        if ($srcBytes[$pos] !== "\xFF") break;
        $marker = ord($srcBytes[$pos + 1]);
        if ($marker === 0xD9 || $marker === 0xDA) break;
        if ($marker === 0x00 || $marker === 0xFF) { $pos++; continue; }
        $segLen = (ord($srcBytes[$pos + 2]) << 8) | ord($srcBytes[$pos + 3]);
        if ($segLen < 2) break;
        if ($marker === 0xE1 && $segLen > 8
            && substr($srcBytes, $pos + 4, 6) === "Exif\x00\x00") {
            $app1Content = substr($srcBytes, $pos + 4, $segLen - 2);
            break;
        }
        $pos += 2 + $segLen;
    }
    if ($app1Content === null) return false;

    // Patche Orientation=1, ExifImageWidth=$newW, ExifImageHeight=$newH dans le TIFF.
    $tiff = substr($app1Content, 6); // saute "Exif\0\0"
    $tiff = exif_tiff_patch_tags($tiff, [0x0112 => 1, 0xA002 => $newW, 0xA003 => $newH]);
    $app1Content = "Exif\x00\x00" . $tiff;

    // Construit le segment APP1 patchÃ©.
    $segPayloadLen = strlen($app1Content) + 2; // +2 = les 2 octets de longueur eux-mêmes
    $app1Seg = "\xFF\xE1" . chr($segPayloadLen >> 8) . chr($segPayloadLen & 0xFF) . $app1Content;

    // Réassemble $dst : SOI + nouveau APP1 + tous les segments sauf l'ancien APP1.
    $out = "\xFF\xD8" . $app1Seg;
    $dpos = 2;
    $dlen = strlen($dstBytes);
    while ($dpos + 3 < $dlen) {
        if ($dstBytes[$dpos] !== "\xFF") { $out .= substr($dstBytes, $dpos); break; }
        $dm = ord($dstBytes[$dpos + 1]);
        if ($dm === 0xD9 || $dm === 0xDA) { $out .= substr($dstBytes, $dpos); break; }
        if ($dm === 0x00 || $dm === 0xFF) { $out .= substr($dstBytes, $dpos); break; }
        $dsegLen = (ord($dstBytes[$dpos + 2]) << 8) | ord($dstBytes[$dpos + 3]);
        if ($dsegLen < 2) { $out .= substr($dstBytes, $dpos); break; }
        if ($dm === 0xE1) { // saute l'éventuel APP1 original de imagejpeg
            $dpos += 2 + $dsegLen;
            continue;
        }
        $out .= substr($dstBytes, $dpos, 2 + $dsegLen);
        $dpos += 2 + $dsegLen;
    }

    return @file_put_contents($dst, $out) !== false;
}

// Modifie en place les tags SHORT/LONG listés dans $patches ([tag_id => valeur])
// pour le premier IFD (main) ET l'IFD EXIF subordonné (ExifIFD, tag 0x8769).
// Retourne le bloc TIFF modifié.
function exif_tiff_patch_tags(string $tiff, array $patches): string {
    if (strlen($tiff) < 8) return $tiff;
    $le = (substr($tiff, 0, 2) === 'II');

    $ru16 = function(int $o) use (&$tiff, $le): int {
        if ($o + 2 > strlen($tiff)) return 0;
        return unpack($le ? 'v' : 'n', substr($tiff, $o, 2))[1];
    };
    $ru32 = function(int $o) use (&$tiff, $le): int {
        if ($o + 4 > strlen($tiff)) return 0;
        return unpack($le ? 'V' : 'N', substr($tiff, $o, 4))[1];
    };

    $patch_ifd = function(int $ifdOff) use (&$tiff, $ru16, $ru32, $le, $patches, &$patch_ifd): void {
        if ($ifdOff + 2 > strlen($tiff)) return;
        $count = $ru16($ifdOff);
        $exifPtr = null;
        for ($i = 0; $i < $count; $i++) {
            $e = $ifdOff + 2 + $i * 12;
            if ($e + 12 > strlen($tiff)) break;
            $tag  = $ru16($e);
            $type = $ru16($e + 2);
            $cnt  = $ru32($e + 4);
            if ($tag === 0x8769 && $exifPtr === null) {
                $exifPtr = $ru32($e + 8); // pointeur vers ExifIFD
            }
            if (isset($patches[$tag]) && $cnt === 1) {
                $val = $patches[$tag];
                if ($type === 3) { // SHORT
                    $packed = pack($le ? 'v' : 'n', $val) . "\x00\x00";
                    $tiff = substr_replace($tiff, $packed, $e + 8, 4);
                } elseif ($type === 4) { // LONG
                    $tiff = substr_replace($tiff, pack($le ? 'V' : 'N', $val), $e + 8, 4);
                }
            }
        }
        if ($exifPtr !== null) $patch_ifd($exifPtr); // descend dans l'ExifIFD
    };

    $patch_ifd($ru32(4)); // offset du premier IFD
    return $tiff;
}

// Resize $file in place if it exceeds the max dimensions, preserving aspect
// AND preserving EXIF metadata (via PHP copy_exif_app1_php).
// If no resize is needed, still ensures EXIF dimensions are set.
// Reglage global resize_mode (admin.php, onglet General) :
//   'height'  (defaut) : seule la HAUTEUR d'affichage est limitee a $maxH, la
//              largeur suit le ratio (adapte aux grands ecrans) :
//              4000x3000 -> 1373x1030, 3000x4000 -> 773x1030
//   'longest' : le PLUS GRAND COTE est ramene a $maxH :
//              4000x3000 -> 1030x773, 3000x4000 -> 773x1030
function resize_mode() {
    global $_global;
    return (($_global['resize_mode'] ?? 'height') === 'longest') ? 'longest' : 'height';
}

// Condition SQL "trop grande" (table photo, dims d'affichage disp_w/disp_h),
// a comparer a un parametre maxH. CAST obligatoire : PDO lie le parametre en
// texte et MAX(...) n'a pas d'affinite -> la comparaison serait toujours fausse.
function resize_too_big_sql() {
    return resize_mode() === 'longest'
        ? "MAX(COALESCE(disp_w,0), COALESCE(disp_h,0)) > CAST(? AS INTEGER)"
        : "COALESCE(disp_h,0) > CAST(? AS INTEGER)";
}

// Redimensionne le fichier s'il depasse $maxH (hauteur d'affichage ou plus
// grand cote selon resize_mode, voir ci-dessus), en conservant le ratio.
// Une photo deja assez petite (800x600) reste telle quelle.
// Le 2e parametre est conserve pour compat ABI ($maxW). Il n'est plus utilise.
function maybe_resize($file, $maxH, $unused_maxW = null) {
    if (!function_exists('imagecreatetruecolor')) return;
    $info = @getimagesize($file);
    if (!$info) return;
    list($w, $h, $type) = $info;

    // Displayed dims account for EXIF orientation (5..8 swap W and H).
    $orient    = exif_orientation($file);
    $isRotated = ($orient === 5 || $orient === 6 || $orient === 7 || $orient === 8);
    $hasOrient = ($orient && $orient !== 1);  // 1 = pas de rotation a appliquer
    $byLongest = (resize_mode() === 'longest');
    // Cote mesure : plus grand cote (identique avant/apres rotation EXIF) ou
    // hauteur d'affichage (= largeur stockee si rotation 5..8).
    $measured  = $byLongest ? max($w, $h) : ($isRotated ? $w : $h);

    // Si la taille est deja OK ET qu'il n'y a pas de rotation EXIF a
    // "baker", on ne fait rien.
    if ($measured <= $maxH && !$hasOrient) {
        return;
    }

    switch ($type) {
        case IMAGETYPE_JPEG: $im = @imagecreatefromjpeg($file); break;
        case IMAGETYPE_PNG:  $im = @imagecreatefrompng($file);  break;
        case IMAGETYPE_GIF:  $im = @imagecreatefromgif($file);  break;
        default: return;
    }
    if (!$im) return;

    // Etape 1 : applique la rotation EXIF dans les pixels (si necessaire).
    // Apres ca, w/h dans GD sont les dimensions D'AFFICHAGE finales.
    if ($hasOrient) {
        switch ($orient) {
            case 2:  // flip horizontal
                imageflip($im, IMG_FLIP_HORIZONTAL);
                break;
            case 3:  // rotate 180
                $im = imagerotate($im, 180, 0);
                break;
            case 4:  // flip vertical
                imageflip($im, IMG_FLIP_VERTICAL);
                break;
            case 5:  // flip horizontal + rotate 270 CW (= 90 CCW)
                imageflip($im, IMG_FLIP_HORIZONTAL);
                $im = imagerotate($im, 90, 0);
                list($w, $h) = [$h, $w];
                break;
            case 6:  // rotate 90 CW
                $im = imagerotate($im, -90, 0);
                list($w, $h) = [$h, $w];
                break;
            case 7:  // flip horizontal + rotate 90 CW
                imageflip($im, IMG_FLIP_HORIZONTAL);
                $im = imagerotate($im, -90, 0);
                list($w, $h) = [$h, $w];
                break;
            case 8:  // rotate 270 CW (= 90 CCW)
                $im = imagerotate($im, 90, 0);
                list($w, $h) = [$h, $w];
                break;
        }
    }

    // Etape 2 : redimensionne si necessaire (apres rotation pixel, $h est la
    // hauteur d'affichage) : plus grand cote ou hauteur ramene a $maxH,
    // l'autre suit le ratio.
    $ref = $byLongest ? max($w, $h) : $h;
    $needsResize = ($ref > $maxH);
    $newW = $w; $newH = $h;
    if ($needsResize) {
        $r = $maxH / $ref;
        $newW = (int)round($w * $r);
        $newH = (int)round($h * $r);
    }

    $tmp = $file . '.resize.tmp.' . getmypid() . '.jpg';
    if ($needsResize) {
        $dst = imagecreatetruecolor($newW, $newH);
        imagecopyresampled($dst, $im, 0, 0, 0, 0, $newW, $newH, $w, $h);
        imagejpeg($dst, $tmp, 88);
        imagedestroy($dst);
    } else {
        // Pas de resize mais on a rotate -> on recrit quand meme le fichier
        // avec les pixels rotes.
        imagejpeg($im, $tmp, 88);
    }
    imagedestroy($im);

    if (!is_file($tmp)) return;

    // Copie le bloc APP1 EXIF brut depuis l'original vers le JPEG redimensionné
    // (préserve GPS, dates, tous les tags EXIF, Orientation=1, dimensions corrigées).
    copy_exif_app1_php($file, $tmp, $newW, $newH);

    if (!@rename($tmp, $file)) {
        @unlink($tmp);
        return;
    }
    @chmod($file, 0666);
}
