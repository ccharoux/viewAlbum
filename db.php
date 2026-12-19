<?php
// db.php - Index SQLite pour viewAlbum 2026.
// Remplace les anciens caches PHP fichier (cache/iptc.php, cache/exif_dates.php)
// pour les gros albums (30k+ photos). Schema simple, indexe les colonnes
// utiles aux requetes frequentes (par dossier, par mot-cle, par date EXIF).
//
// Conventions :
//  - Chemins stockes relatifs a BASE_DIR (ex: 'albums/foo/img.jpg').
//  - 'dir' = dirname(path), pour les filtres directs sur un dossier.
//  - Path-prefix LIKE 'albums/foo/%' pour les filtres recursifs (utilise idx).
//  - mtime = filemtime du fichier au moment de l'indexation (invalidation).

// ---------------------------------------------------------------------------
// Connexion (singleton lazy)
// ---------------------------------------------------------------------------

function db_available(): bool {
    return class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true);
}

// Extrait les coordonnees GPS (latitude, longitude en degres decimaux) du
// fichier. Renvoie [lat, lng] ou [null, null] si absent. Lit d'abord via
// exif_read_data (rapide), repli via la ligne "geo" stockee dans UserComment
// (legacy, format "lat,lng").
function db_extract_gps(string $file, ?array $exifData = null): array {
    $lat = null; $lng = null;
    if ($exifData === null && function_exists('exif_read_data')) {
        $exifData = @exif_read_data($file, 0, true);
    }
    if (is_array($exifData)) {
        $G = $exifData['GPS'] ?? null;
        if ($G && !empty($G['GPSLatitude']) && !empty($G['GPSLongitude'])) {
            $dms2dec = function ($parts) {
                if (!is_array($parts) || count($parts) < 3) return null;
                $eval = function ($x) {
                    if (!is_string($x) || strpos($x, '/') === false) return (float)$x;
                    list($n, $d) = explode('/', $x, 2);
                    $d = (float)$d; if ($d == 0) return 0.0;
                    return ((float)$n) / $d;
                };
                return $eval($parts[0]) + $eval($parts[1]) / 60 + $eval($parts[2]) / 3600;
            };
            $latDec = $dms2dec($G['GPSLatitude']);
            $lngDec = $dms2dec($G['GPSLongitude']);
            if ($latDec !== null && $lngDec !== null) {
                if (($G['GPSLatitudeRef']  ?? '') === 'S') $latDec = -$latDec;
                if (($G['GPSLongitudeRef'] ?? '') === 'W') $lngDec = -$lngDec;
                // Validation rapide des bornes.
                if ($latDec >= -90 && $latDec <= 90 && $lngDec >= -180 && $lngDec <= 180
                    && !($latDec == 0 && $lngDec == 0)) {
                    $lat = $latDec; $lng = $lngDec;
                }
            }
        }
        // Repli : lat,lng dans UserComment (format historique de viewAlbum).
        if ($lat === null) {
            $E = $exifData['EXIF'] ?? [];
            if (!empty($E['UserComment'])) {
                $c = (string)$E['UserComment'];
                $c = str_replace(['ASCII', 'UNICODE'], '', $c);
                $c = preg_replace('/[\x00-\x1F]+/', '', trim($c));
                $parts = explode(';', $c);
                $geo = $parts[1] ?? '';
                if ($geo !== '' && preg_match('/^\s*(-?\d+\.?\d*)\s*,\s*(-?\d+\.?\d*)\s*$/', $geo, $m)) {
                    $latDec = (float)$m[1]; $lngDec = (float)$m[2];
                    if ($latDec >= -90 && $latDec <= 90 && $lngDec >= -180 && $lngDec <= 180
                        && !($latDec == 0 && $lngDec == 0)) {
                        $lat = $latDec; $lng = $lngDec;
                    }
                }
            }
        }
    }
    return [$lat, $lng];
}

// Detecte un GIF anime (>=2 frames) en cherchant les marqueurs de Graphic
// Control Extension (\x00\x21\xF9\x04). Lecture par chunks pour tenir en
// memoire meme sur de tres gros GIFs.
function db_is_animated_gif(string $file): bool {
    if (!preg_match('/\.gif$/i', $file)) return false;
    $fh = @fopen($file, 'rb');
    if (!$fh) return false;
    $count = 0;
    $tail  = '';
    while (!feof($fh) && $count < 2) {
        $chunk = $tail . fread($fh, 1024 * 100);
        $count += substr_count($chunk, "\x00\x21\xF9\x04");
        // Garde les 4 derniers octets pour gerer un marqueur a cheval
        $tail = substr($chunk, -4);
    }
    fclose($fh);
    return $count > 1;
}

function db_get(): ?PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    global $BASE_DIR;
    if (!db_available()) return null;
    $dir = "$BASE_DIR/cache";
    if (!is_dir($dir) && !@mkdir($dir, 0777, true)) return null;
    $file = "$dir/index.sqlite";
    try {
        $pdo = new PDO('sqlite:' . $file);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        // WAL : meilleur que journal_mode=DELETE pour la concurrence (web).
        $pdo->exec('PRAGMA journal_mode=WAL');
        $pdo->exec('PRAGMA synchronous=NORMAL');
        $pdo->exec('PRAGMA temp_store=MEMORY');
        $pdo->exec('PRAGMA foreign_keys=ON');
        db_init($pdo);
        db_process_undate_queue($pdo);
        return $pdo;
    } catch (Throwable $e) {
        error_log('db_get: ' . $e->getMessage());
        $pdo = null;
        return null;
    }
}

// File d'attente "retirer la date de scan" : fichiers texte deposes dans
// cache/undate/ par Retirer-date-scan.bat (glisser-deposer d'une photo ou d'un
// dossier du partage Photo). Une ligne = un chemin relatif albums/... : une
// photo, ou un dossier = tout son sous-arbre. Les dates d'ajout / de mise a
// jour sont videes : la photo sort du filtre "date de mise a jour" (jusqu'a
// sa prochaine vraie modification). Resultat ajoute a cache/undate/journal.log.
function db_process_undate_queue(PDO $db): void {
    global $BASE_DIR;
    $qdir = "$BASE_DIR/cache/undate";
    $files = glob("$qdir/*.txt") ?: [];
    if (!$files) return;
    try {
        $st = $db->prepare("UPDATE photo SET added = NULL, updated = NULL
                            WHERE path = ? OR path LIKE ? ESCAPE '\\'");
        $seen = $db->prepare("SELECT 1 FROM meta WHERE k = ?");
        $mark = $db->prepare("INSERT OR REPLACE INTO meta (k, v) VALUES (?, ?)");
        foreach ($files as $f) {
            // Deja traite (fichier non supprimable) : on ne rejoue pas, sinon
            // une vraie modification posterieure serait effacee.
            $key = 'undate:' . basename($f) . ':' . (int)@filemtime($f);
            $seen->execute([$key]);
            if ($seen->fetchColumn()) { @unlink($f); continue; }
            $log = '';
            foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $p = preg_replace('/^\xEF\xBB\xBF/', '', $line);
                $p = trim(str_replace('\\', '/', $p), "/ \t\r");
                if (strpos($p, 'albums/') !== 0 || strpos($p, '..') !== false) {
                    $log .= date('Y-m-d H:i:s') . "  IGNORE  $p\n";
                    continue;
                }
                $st->execute([$p, db_like_escape($p) . '/%']);
                $log .= date('Y-m-d H:i:s') . '  ' . $st->rowCount() . " photo(s)  $p\n";
            }
            $mark->execute([$key, '1']);
            @file_put_contents("$qdir/journal.log", $log, FILE_APPEND);
            @unlink($f);
        }
    } catch (Throwable $e) {
        error_log('db_process_undate_queue: ' . $e->getMessage());
    }
}

// Cree le schema si manquant. Appele a chaque db_get(), idempotent.
function db_init(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS photo (
        path      TEXT PRIMARY KEY,
        dir       TEXT NOT NULL,
        name      TEXT NOT NULL,
        mtime     INTEGER NOT NULL,
        size      INTEGER NOT NULL DEFAULT 0,
        width     INTEGER,
        height    INTEGER,
        ts        INTEGER,
        exif_date TEXT,
        is_video  INTEGER NOT NULL DEFAULT 0,
        is_animated INTEGER NOT NULL DEFAULT 0,
        note      INTEGER NOT NULL DEFAULT 0
    )");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_photo_dir ON photo(dir)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_photo_ts  ON photo(ts)");
    // Migration : ajoute les colonnes recentes aux DB existantes (SQLite
    // leve une erreur si la colonne existe deja, on l'ignore silencieusement).
    try { $db->exec("ALTER TABLE photo ADD COLUMN is_animated INTEGER NOT NULL DEFAULT 0"); }
    catch (Throwable $e) { /* deja la */ }
    try { $db->exec("ALTER TABLE photo ADD COLUMN is_document INTEGER NOT NULL DEFAULT 0"); }
    catch (Throwable $e) { /* deja la */ }
    try { $db->exec("ALTER TABLE photo ADD COLUMN is_cover INTEGER NOT NULL DEFAULT 0"); }
    catch (Throwable $e) { /* deja la */ }
    $db->exec("CREATE INDEX IF NOT EXISTS idx_photo_cover ON photo(dir, is_cover) WHERE is_cover=1");
    // GPS : latitude / longitude en degres decimaux (NULL si pas de GPS).
    try { $db->exec("ALTER TABLE photo ADD COLUMN lat REAL"); }
    catch (Throwable $e) { /* deja la */ }
    try { $db->exec("ALTER TABLE photo ADD COLUMN lng REAL"); }
    catch (Throwable $e) { /* deja la */ }
    $db->exec("CREATE INDEX IF NOT EXISTS idx_photo_gps ON photo(lat, lng) WHERE lat IS NOT NULL");
    // disp_h / disp_w : dimensions d'affichage apres rotation EXIF. Permet
    // la detection fiable des photos a redimensionner (disp_h) et le choix
    // des tailles de miniatures a generer (disp_w : pas de bucket >= source).
    try { $db->exec("ALTER TABLE photo ADD COLUMN disp_h INTEGER"); }
    catch (Throwable $e) { /* deja la */ }
    try { $db->exec("ALTER TABLE photo ADD COLUMN disp_w INTEGER"); }
    catch (Throwable $e) { /* deja la */ }
    // orientation : valeur EXIF (1..8). 1 = pas de rotation a appliquer. Sert
    // a detecter les photos dont la rotation EXIF doit etre "bakee" dans les
    // pixels.
    try { $db->exec("ALTER TABLE photo ADD COLUMN orientation INTEGER"); }
    catch (Throwable $e) { /* deja la */ }
    // Metadonnees video : duree (secondes float), codec, fps, bitrate (b/s).
    try { $db->exec("ALTER TABLE photo ADD COLUMN duration REAL"); }
    catch (Throwable $e) { /* deja la */ }
    try { $db->exec("ALTER TABLE photo ADD COLUMN codec TEXT"); }
    catch (Throwable $e) { /* deja la */ }
    try { $db->exec("ALTER TABLE photo ADD COLUMN fps REAL"); }
    catch (Throwable $e) { /* deja la */ }
    try { $db->exec("ALTER TABLE photo ADD COLUMN bitrate INTEGER"); }
    catch (Throwable $e) { /* deja la */ }
    // MD5 du contenu "pixel" (sans EXIF/IPTC/XMP). Sert a la dedup.
    try { $db->exec("ALTER TABLE photo ADD COLUMN phash TEXT"); }
    catch (Throwable $e) { /* deja la */ }
    $db->exec("CREATE INDEX IF NOT EXISTS idx_photo_phash ON photo(phash) WHERE phash IS NOT NULL");
    // added : date d'ajout dans l'index (premier import). Contrairement a
    // mtime, elle ne bouge pas quand on retouche le fichier. Sert au filtre
    // "Filtrer sur la date de mise a jour" (lister les nouvelles photos).
    try {
        $db->exec("ALTER TABLE photo ADD COLUMN added INTEGER");
        // Colonne neuve : on ne connait pas la vraie date d'arrivee des
        // photos deja indexees, on prend leur mtime.
        $db->exec("UPDATE photo SET added = mtime WHERE added IS NULL");
    }
    catch (Throwable $e) { /* deja la */ }
    $db->exec("CREATE INDEX IF NOT EXISTS idx_photo_added ON photo(added)");
    // updated : date de mise a jour = dernier (re)indexage du fichier suite a
    // une modification (edition EXIF/mots-cles, rotation, retouche externe...).
    // Le mtime ne suffit pas : l'edition EXIF le remet a la date de prise de vue.
    try {
        $db->exec("ALTER TABLE photo ADD COLUMN updated INTEGER");
        // Valeur initiale : la plus recente de la date d'ajout et du mtime
        // indexe (attrape les modifications faites avant cette colonne).
        $db->exec("UPDATE photo SET updated = MAX(COALESCE(added, mtime), mtime) WHERE updated IS NULL");
    }
    catch (Throwable $e) { /* deja la */ }
    $db->exec("CREATE INDEX IF NOT EXISTS idx_photo_updated ON photo(updated)");

    $db->exec("CREATE TABLE IF NOT EXISTS photo_kw (
        path TEXT NOT NULL,
        kw   TEXT NOT NULL,
        PRIMARY KEY (path, kw)
    )");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_kw_value ON photo_kw(kw)");
    // Note: on stocke aussi un index sur path en plus de la PK pour les
    // jointures (la PK composite ne couvre pas toujours les recherches sur
    // path seul de maniere optimale en SQLite selon la version).
    $db->exec("CREATE INDEX IF NOT EXISTS idx_kw_path ON photo_kw(path)");

    // Table de meta : version du schema, date de derniere reindexation, etc.
    $db->exec("CREATE TABLE IF NOT EXISTS meta (
        k TEXT PRIMARY KEY,
        v TEXT
    )");
    // mtime du dossier vue lors du dernier sync. Si la mtime FS == valeur
    // stockee, le dossier n'a pas change (pas de fichier ajoute/supprime) ->
    // sync inutile. Optimisation cruciale pour thumb.php / action_list.
    $db->exec("CREATE TABLE IF NOT EXISTS dir_seen (
        dir   TEXT PRIMARY KEY,
        mtime INTEGER NOT NULL
    )");

    // Migration ponctuelle (2026-10-27) : vieux fichiers jamais indexes,
    // decouverts par la sync de la recherche avec added = maintenant -> ils
    // sortaient comme ajouts du jour. On les redate a la mtime du fichier.
    try {
        if ($db->query("SELECT v FROM meta WHERE k='late_index_redated'")->fetchColumn() === false) {
            $db->exec("UPDATE photo SET added = mtime, updated = mtime
                       WHERE added >= " . strtotime('2026-10-27 13:00:00') . "
                         AND updated = added AND mtime > 0
                         AND mtime < " . strtotime('2026-10-27 00:00:00'));
            $db->exec("INSERT OR REPLACE INTO meta (k, v) VALUES ('late_index_redated', '1')");
        }
    } catch (Throwable $e) {
        error_log('late_index_redated: ' . $e->getMessage());
    }

    // Migration ponctuelle (2026-10-27) : la numerisation commence le
    // 24/10/2026 ; les dates d'ajout / de mise a jour anterieures sont videes
    // (NULL) pour que le filtre "date de mise a jour" ne montre que ce travail.
    try {
        if ($db->query("SELECT v FROM meta WHERE k='dates_purged_20261024'")->fetchColumn() === false) {
            $t = strtotime('2026-10-24 00:00:00');
            $db->exec("UPDATE photo SET added = NULL WHERE added < $t");
            $db->exec("UPDATE photo SET updated = NULL WHERE updated < $t");
            $db->exec("INSERT OR REPLACE INTO meta (k, v) VALUES ('dates_purged_20261024', '1')");
        }
    } catch (Throwable $e) {
        error_log('dates_purged_20261024: ' . $e->getMessage());
    }

    // Migration ponctuelle (2026-10-27, suite) : photos non touchees datees du
    // 26/10 par les reindexations de ce jour (fichier anterieur au 24/10 :
    // deplace ou indexe en retard, pas numerise ni retouche) -> dates videes.
    try {
        if ($db->query("SELECT v FROM meta WHERE k='untouched_purged_20261027'")->fetchColumn() === false) {
            $t = strtotime('2026-10-24 00:00:00');
            $db->exec("UPDATE photo SET added = NULL, updated = NULL
                       WHERE mtime < $t AND (added >= $t OR updated >= $t)
                         AND COALESCE(updated, added) < " . strtotime('2026-10-27 00:00:00'));
            $db->exec("INSERT OR REPLACE INTO meta (k, v) VALUES ('untouched_purged_20261027', '1')");
        }
    } catch (Throwable $e) {
        error_log('untouched_purged_20261027: ' . $e->getMessage());
    }

    // Migration ponctuelle (2026-10-27) : photo du 03/09/1977 redimensionnee
    // automatiquement par la reindexation de dossier du 26/10 (pas modifiee
    // par l'utilisateur) -> date de mise a jour videe.
    try {
        if ($db->query("SELECT v FROM meta WHERE k='resized_1977_purged'")->fetchColumn() === false) {
            $db->prepare("UPDATE photo SET updated = NULL WHERE path = ? AND added IS NULL")
               ->execute(['albums/Famille/Pierrette/1975-1989/1977-09-03 14.38.52_1.jpg']);
            $db->exec("INSERT OR REPLACE INTO meta (k, v) VALUES ('resized_1977_purged', '1')");
        }
    } catch (Throwable $e) {
        error_log('resized_1977_purged: ' . $e->getMessage());
    }

    // Migration ponctuelle (2026-10-27, demande utilisateur) : 30 photos
    // anciennes (added NULL) reecrites le 26/10 au soir par les
    // reindexations / redimensionnements (Christian/Enfance, Claude, Nenette,
    // Alain_et_Roselyne) -> date de mise a jour videe.
    try {
        if ($db->query("SELECT v FROM meta WHERE k='resized_20261026_purged'")->fetchColumn() === false) {
            $db->exec("UPDATE photo SET updated = NULL
                       WHERE added IS NULL
                         AND updated >= " . strtotime('2026-10-26 18:00:00') . "
                         AND updated <  " . strtotime('2026-10-27 00:00:00'));
            $db->exec("INSERT OR REPLACE INTO meta (k, v) VALUES ('resized_20261026_purged', '1')");
        }
    } catch (Throwable $e) {
        error_log('resized_20261026_purged: ' . $e->getMessage());
    }

    // Migration ponctuelle (2026-10-27, demande utilisateur) : photos copiees
    // le 24/10 qui ne sont pas des numerisations (Paul, David/Compagnes)
    // -> dates videes.
    try {
        if ($db->query("SELECT v FROM meta WHERE k='copies_20261024_purged'")->fetchColumn() === false) {
            $db->prepare("UPDATE photo SET added = NULL, updated = NULL
                          WHERE path = ? OR dir = ?")
               ->execute(['albums/Famille_Corine_et_Paul/Paul/1970-06-06 15-14-04.JPG',
                          'albums/Famille_David/David/Compagnes']);
            $db->exec("INSERT OR REPLACE INTO meta (k, v) VALUES ('copies_20261024_purged', '1')");
        }
    } catch (Throwable $e) {
        error_log('copies_20261024_purged: ' . $e->getMessage());
    }

    // Migration ponctuelle (2026-10-27, demande utilisateur, suite) : 6 autres
    // photos qui ne sont pas des numerisations -> dates videes.
    try {
        if ($db->query("SELECT v FROM meta WHERE k='extras6_20261027_purged'")->fetchColumn() === false) {
            $st = $db->prepare("UPDATE photo SET added = NULL, updated = NULL WHERE path = ?");
            foreach ([
                'albums/Famille/Arlette/1955-05-23 11-32-52_2.JPG',
                'albums/Famille/Arlette/1955-05-23 11-32-52_3.JPG',
                'albums/Famille/Arlette/1974-05-26 12-26-28.jpg',
                'albums/Famille/Arlette/1975-07-26 11-52-45.jpg',
                'albums/Famille/Christian/Photos/1956-06-17 14-12-26.jpg',
                'albums/Famille_Hesse/Roxanna/IMG_2153.jpg',
            ] as $p) $st->execute([$p]);
            $db->exec("INSERT OR REPLACE INTO meta (k, v) VALUES ('extras6_20261027_purged', '1')");
        }
    } catch (Throwable $e) {
        error_log('extras6_20261027_purged: ' . $e->getMessage());
    }

    // Migration ponctuelle (2026-10-27, demande utilisateur, suite) : 10
    // photos numeriques copiees (Roxanna, Alienor, Claire/Jean-Luc), pas des
    // numerisations -> dates videes.
    try {
        if ($db->query("SELECT v FROM meta WHERE k='extras10_20261027_purged'")->fetchColumn() === false) {
            $st = $db->prepare("UPDATE photo SET added = NULL, updated = NULL WHERE path = ?");
            foreach ([
                'albums/Famille_Hesse/Roxanna/2024-05-05 13-25-05.jpg',
                'albums/Famille_Hesse/Roxanna/2022-06-05 18-02-19.jpg',
                'albums/Famille_Hesse/Roxanna/2022-06-05 17-58-54.jpg',
                'albums/Famille_Hesse/Roxanna/2008-02-02 18-36-18.jpg',
                'albums/Famille_Hesse/Roxanna/2009-04-05 13-52-02.JPG',
                'albums/Famille_Hesse/Roxanna/2021-07-08 12-12-33.jpg',
                'albums/Famille_Hesse/Roxanna/2021-12-26 20-02-30.jpg',
                'albums/Famille_Hesse/Aliénor/2021-08-20 12-14-48.jpg',
                'albums/Famille_Hesse/Claire/Jean-Luc/2021-08-23 11-33-40.jpg',
                'albums/Famille_Hesse/Claire/Jean-Luc/2021-12-28 12-49-45.jpg',
            ] as $p) $st->execute([$p]);
            $db->exec("INSERT OR REPLACE INTO meta (k, v) VALUES ('extras10_20261027_purged', '1')");
        }
    } catch (Throwable $e) {
        error_log('extras10_20261027_purged: ' . $e->getMessage());
    }

    // Migration ponctuelle : mots-cles IPTC stockes en Latin-1 (anciens
    // fichiers sans 1:90 = UTF-8) -> UTF-8, sinon doublons dans les filtres
    // ("Asnières" en Latin-1 et en UTF-8).
    try {
        if ($db->query("SELECT v FROM meta WHERE k='kw_utf8_fixed'")->fetchColumn() === false) {
            $db->beginTransaction();
            $upd = $db->prepare("UPDATE OR IGNORE photo_kw SET kw=? WHERE kw=?");
            $del = $db->prepare("DELETE FROM photo_kw WHERE kw=?");
            foreach ($db->query("SELECT DISTINCT kw FROM photo_kw")->fetchAll(PDO::FETCH_COLUMN) as $k) {
                $u = iptc_to_utf8((string)$k);
                if ($u === $k) continue;
                $upd->execute([$u, $k]);
                $del->execute([$k]);  // reste : photos ayant deja la version UTF-8
            }
            $db->exec("INSERT OR REPLACE INTO meta (k, v) VALUES ('kw_utf8_fixed', '1')");
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('db_init kw_utf8: ' . $e->getMessage());
    }
}

// Valeur texte IPTC -> UTF-8. iptcparse() renvoie les octets bruts : les
// fichiers anciens (sans jeu de caracteres 1:90) sont en Latin-1/CP1252.
// Une chaine deja UTF-8 valide est laissee telle quelle.
function iptc_to_utf8(string $s): string {
    if ($s === '' || preg_match('//u', $s)) return $s;
    if (function_exists('mb_convert_encoding')) {
        $u = @mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
        if (is_string($u) && $u !== '') return $u;
    }
    if (function_exists('iconv')) {
        $u = @iconv('Windows-1252', 'UTF-8//IGNORE', $s);
        if (is_string($u) && $u !== '') return $u;
    }
    $u = '';
    for ($i = 0, $n = strlen($s); $i < $n; $i++) {
        $c = ord($s[$i]);
        $u .= $c < 0x80 ? $s[$i] : chr(0xC0 | ($c >> 6)) . chr(0x80 | ($c & 0x3F));
    }
    return $u;
}

// ---------------------------------------------------------------------------
// Normalisation des chemins
// ---------------------------------------------------------------------------

// Dossiers ignores partout (arbre, index, recherche) : copies des originaux
// recreees par ACDSee a chaque retouche.
function dir_ignored(string $name): bool {
    return strcasecmp($name, '[Fichiers originaux]') === 0;
}

// Vrai si un des dossiers du chemin est ignore.
function path_ignored(string $path): bool {
    foreach (explode('/', str_replace('\\', '/', $path)) as $seg) {
        if (dir_ignored($seg)) return true;
    }
    return false;
}

// Rend un chemin relatif a BASE_DIR (ex: 'albums/foo/bar.jpg'). Retourne null
// si le chemin n'est pas sous BASE_DIR. Cela garantit que la DB est portable
// (le contenu ne depend pas de l'emplacement absolu).
//
// IMPORTANT: on tente d'abord un strip textuel du prefixe BASE_DIR (sans
// realpath) pour preserver les chemins via symlinks (cas courant : albums/
// est un symlink vers /volume1/photo). realpath() est utilise uniquement
// en repli si le strip textuel echoue.
function db_relpath(string $path): ?string {
    global $BASE_DIR;
    $p    = str_replace('\\', '/', $path);
    $base = str_replace('\\', '/', $BASE_DIR);

    if (preg_match('#^/|^[A-Za-z]:/#', $p)) {
        // 1. Strip textuel du prefixe BASE_DIR (preserve les symlinks).
        if (strncmp($p, $base . '/', strlen($base) + 1) === 0) {
            $p = substr($p, strlen($base) + 1);
        } else {
            // 2. Repli via realpath pour les chemins canonisables sous BASE_DIR.
            $rp = @realpath($path);
            if ($rp === false) return null;
            $rp   = str_replace('\\', '/', $rp);
            $rpBase = @realpath($BASE_DIR);
            if ($rpBase === false) return null;
            $rpBase = str_replace('\\', '/', $rpBase);
            if (strncmp($rp, $rpBase . '/', strlen($rpBase) + 1) === 0) {
                $p = substr($rp, strlen($rpBase) + 1);
            } else if (strncmp($p, $rpBase . '/', strlen($rpBase) + 1) === 0) {
                $p = substr($p, strlen($rpBase) + 1);
            } else {
                return null;
            }
        }
    }
    // Reject ".." uniquement comme SEGMENT de chemin (pour bloquer la traversee),
    // pas comme substring : un dossier nomme "D_apres_dessins_ou_..." contient
    // "..." et doit etre accepte.
    $p = ltrim($p, '/');
    foreach (explode('/', $p) as $seg) {
        if ($seg === '..') return null;
    }
    return $p === '' ? null : $p;
}

// ---------------------------------------------------------------------------
// Sync per-file : insere ou met a jour une seule photo dans l'index.
// ---------------------------------------------------------------------------
//
// Retourne true si une operation a eu lieu (insert/update), false si la photo
// etait deja a jour (mtime identique). Lit EXIF/IPTC depuis le disque.
//
// added (seule date lue par le filtre "date de mise a jour") : fixee a la
// PREMIERE arrivee du fichier dans l'index (copie par l'explorateur decouverte
// sur le disque, ou import viewAlbum), puis jamais modifiee : retouche, EXIF,
// mots-cles, rotation, redimensionnement, reindexation... ne la changent pas.
// updated : derniere modification reelle du fichier (= added a l'arrivee) ;
// une reindexation forcee d'un fichier inchange la conserve.
// Nouveau fichier : $addedAt, sinon date d'arrivee estimee (index_arrival_ts :
// maintenant pour un import viewAlbum, le fichier et son dossier venant
// d'etre ecrits), plafonnee a maintenant.

// Date d'arrivee estimee d'un fichier decouvert sur le disque : la plus
// ancienne de la mtime de son dossier (borne haute de l'arrivee : l'ajout
// d'une entree la met a jour) et de la sienne. Une vieille photo deplacee ou
// indexee en retard garde sa date ; une photo numerisee / copiee recemment
// est datee du jour.
function index_arrival_ts(string $abs): int {
    $d = (int)(@filemtime(dirname($abs)) ?: 0);
    $f = (int)(@filemtime($abs) ?: 0);
    return ($d > 0 && $f > 0) ? min($d, $f) : max($d, $f);
}

// Copie dans l'application (action_bulk_copy) : la copie reprend les dates de
// l'original (ce n'est pas une nouvelle photo).
function index_copy_dates(string $from, string $to): void {
    $db = db_get();
    if (!$db) return;
    $src = db_relpath($from) ?? $from;
    $dst = db_relpath($to) ?? $to;
    $db->prepare("UPDATE photo SET
                    added   = (SELECT added   FROM photo WHERE path = ?),
                    updated = (SELECT updated FROM photo WHERE path = ?)
                  WHERE path = ? AND EXISTS (SELECT 1 FROM photo WHERE path = ?)")
       ->execute([$src, $src, $dst, $src]);
}

function index_sync_file(string $path, bool $force = false, ?int $addedAt = null): bool {
    global $BASE_DIR;
    $db = db_get();
    if (!$db) return false;

    $rel = db_relpath($path);
    if ($rel === null) return false;
    $abs = "$BASE_DIR/$rel";
    if (!is_file($abs)) {
        // Fichier disparu -> on retire l'entree.
        index_remove_file($rel);
        return true;
    }

    $name = basename($rel);
    if (!is_image($name) && !is_video($name) && !is_document($name)) return false;

    $mtime = @filemtime($abs) ?: 0;

    $stmt = $db->prepare("SELECT mtime, size, updated FROM photo WHERE path=?");
    $stmt->execute([$rel]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    // Verifie si deja a jour (sauf en mode force).
    if (!$force && $row && (int)$row['mtime'] === $mtime) return false;

    $size  = @filesize($abs) ?: 0;

    // Dates (cf. en tete de fonction). added n'est pas dans le DO UPDATE : un
    // fichier deja indexe garde la sienne (NULL compris).
    $now = time();
    $at = $addedAt ?? index_arrival_ts($abs);
    $addedTs = $at > 0 ? min($now, $at) : $now;
    if (!$row) {
        $updatedTs = $addedTs;
    } elseif ((int)$row['mtime'] !== $mtime || (int)$row['size'] !== $size) {
        $updatedTs = $now;
    } else {
        $updatedTs = $row['updated'] !== null ? (int)$row['updated'] : null;
    }
    $isDoc = is_document($name) ? 1 : 0;
    $isVid = (!$isDoc && is_video($name)) ? 1 : 0;
    $isImg = is_image($name);
    $isAnim = ($isImg && db_is_animated_gif($abs)) ? 1 : 0;
    $w = null; $h = null;
    $disp_h = null;  // hauteur d'affichage apres rotation EXIF
    $disp_w = null;  // largeur d'affichage apres rotation EXIF
    $orientation = null;
    $exifDate = null;
    $ts = null;
    $kw = [];
    $lat = null; $lng = null;
    $duration = null;
    $codec    = null;
    $fps      = null;
    $bitrate  = null;

    // Probe video metadata (duree, codec, dimensions) via ffprobe.
    if ($isVid) {
        $info = probe_video($abs);
        if ($info) {
            if (!empty($info['duration'])) $duration = $info['duration'];
            if (!empty($info['codec']))    $codec    = $info['codec'];
            if (!empty($info['fps']))      $fps      = $info['fps'];
            if (!empty($info['bitrate']))  $bitrate  = $info['bitrate'];
            if (!empty($info['width']))    $w        = $info['width'];
            if (!empty($info['height']))   $h        = $info['height'];
        }
        // Videos : pas d'orientation EXIF.
        if ($h !== null) $disp_h = $h;
        if ($w !== null) $disp_w = $w;
        // Date de tournage (ffprobe creation_time, repli nom de fichier) : sans
        // elle, les videos n'avaient pas de ts (tri, frise, filtre par date).
        if (function_exists('video_date')) {
            $exifDate = video_date($abs);
            if ($exifDate) {
                $iso = str_replace(':', '-', substr($exifDate, 0, 10)) . substr($exifDate, 10);
                $t = @strtotime($iso);
                if ($t) $ts = (int)$t;
            }
        }
    }

    if ($isImg) {
        $sz = @getimagesize($abs);
        if ($sz) { $w = (int)$sz[0]; $h = (int)$sz[1]; }
        // EXIF date + GPS + orientation (un seul exif_read_data partage).
        $exif = function_exists('exif_read_data') ? @exif_read_data($abs, 0, true) : null;
        $orient = 1;
        if ($exif) {
            $E = $exif['EXIF'] ?? [];
            $cands = [
                $E['DateTimeOriginal']                ?? null,
                $E['DateTimeDigitized']               ?? null,
                $exif['IFD0']['DateTime']             ?? null,
                $exif['COMPUTED']['DateTimeOriginal'] ?? null,
            ];
            foreach ($cands as $d) {
                if ($d && preg_match('/\d{4}[:\-]\d{2}[:\-]\d{2}/', $d)) {
                    $exifDate = (string)$d;
                    break;
                }
            }
            // GPS : reutilise les donnees deja lues.
            list($lat, $lng) = db_extract_gps($abs, $exif);
            // Orientation : 5-8 = image stockee tournee 90 -> w/h swappes a l'affichage.
            if (isset($exif['IFD0']['Orientation'])) $orient = (int)$exif['IFD0']['Orientation'];
            elseif (isset($exif['Orientation']))     $orient = (int)$exif['Orientation'];
        }
        // Dimensions d'affichage : pour orient 5..8, l'image stockee est tournee
        // 90 degres, donc w et h sont permutes a l'affichage.
        if ($w !== null && $h !== null) {
            if ($orient >= 5 && $orient <= 8) {
                $disp_w = $h; $disp_h = $w;
            } else {
                $disp_w = $w; $disp_h = $h;
            }
        }
        $orientation = $orient;
        // Fallback final : tente d'extraire une date du NOM de fichier
        // (formats type "2026-04-25 17-33-55", "IMG_20260425_173355", etc.).
        if (!$exifDate && function_exists('date_from_filename')) {
            $fn = date_from_filename($name);
            if ($fn) $exifDate = $fn;
        }
        if ($exifDate) {
            $iso = str_replace(':', '-', substr($exifDate, 0, 10)) . substr($exifDate, 10);
            $t = @strtotime($iso);
            if ($t) $ts = (int)$t;
        }
        // IPTC keywords (JPEG via APP13 + iptcparse, rapide).
        $info = [];
        if (@getimagesize($abs, $info) && !empty($info['APP13'])) {
            $iptc = @iptcparse($info['APP13']);
            if (is_array($iptc) && !empty($iptc['2#025'])) {
                foreach ($iptc['2#025'] as $k) {
                    $k = trim(iptc_to_utf8((string)$k));
                    if ($k !== '') $kw[] = $k;
                }
            }
        }
    }

    // note_get utilise strip_order : on lui donne le chemin relatif (comme
    // partout ailleurs dans le code).
    $note = function_exists('note_get') ? (int)note_get($rel) : 0;
    $dir  = dirname($rel);
    if ($dir === '.') $dir = '';
    // is_cover : true si ce fichier est la couverture de l'un quelconque des
    // dossiers (cf. config/covers.php). On compare le chemin relatif complet.
    $isCover = 0;
    if (function_exists('cover_get_path')) {
        // On verifie si CE fichier figure comme couverture de N'IMPORTE quel
        // dossier (incluant ses ancetres : un photo en sous-dossier peut etre
        // la couverture du parent).
        global $_covers;
        foreach ($_covers as $cd => $entry) {
            if ($entry === '' || $entry === null) continue;
            $cpath = (strpos($entry, '/') !== false) ? $entry : "$cd/$entry";
            if ($cpath === $rel) { $isCover = 1; break; }
        }
    }

    // Hash "pixel" (md5 du contenu sans metadata) pour la dedup.
    // Calcule UNIQUEMENT pour les images (videos/docs : null).
    $phash = ($isImg && function_exists('compute_pixel_hash')) ? compute_pixel_hash($abs) : null;

    $db->beginTransaction();
    try {
        // added n'est PAS dans le DO UPDATE : il reste celui du premier import.
        // updated : calcule plus haut ($updatedTs).
        $up = $db->prepare("INSERT INTO photo
            (path, dir, name, mtime, size, width, height, disp_w, disp_h, orientation, ts, exif_date, is_video, is_animated, is_document, is_cover, note, duration, codec, fps, bitrate, lat, lng, phash, added, updated)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(path) DO UPDATE SET
              updated=excluded.updated,
              dir=excluded.dir, name=excluded.name, mtime=excluded.mtime,
              size=excluded.size, width=excluded.width, height=excluded.height,
              disp_w=excluded.disp_w, disp_h=excluded.disp_h, orientation=excluded.orientation,
              ts=excluded.ts, exif_date=excluded.exif_date,
              is_video=excluded.is_video, is_animated=excluded.is_animated,
              is_document=excluded.is_document, is_cover=excluded.is_cover,
              note=excluded.note,
              duration=excluded.duration, codec=excluded.codec,
              fps=excluded.fps, bitrate=excluded.bitrate,
              lat=excluded.lat, lng=excluded.lng,
              phash=excluded.phash");
        $up->execute([$rel, $dir, $name, $mtime, $size, $w, $h, $disp_w, $disp_h, $orientation, $ts, $exifDate, $isVid, $isAnim, $isDoc, $isCover, $note, $duration, $codec, $fps, $bitrate, $lat, $lng, $phash, $addedTs, $updatedTs]);

        // Reset les mots-cles pour ce fichier.
        $db->prepare("DELETE FROM photo_kw WHERE path=?")->execute([$rel]);
        if (!empty($kw)) {
            $ins = $db->prepare("INSERT OR IGNORE INTO photo_kw (path, kw) VALUES (?, ?)");
            foreach ($kw as $k) $ins->execute([$rel, $k]);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        error_log('index_sync_file: ' . $e->getMessage());
        return false;
    }
    return true;
}

// Retire une photo de l'index (utilise lors d'une suppression FS).
function index_remove_file(string $path): void {
    $db = db_get();
    if (!$db) return;
    $rel = db_relpath($path) ?? $path;
    $db->prepare("DELETE FROM photo_kw WHERE path=?")->execute([$rel]);
    $db->prepare("DELETE FROM photo    WHERE path=?")->execute([$rel]);
}

// Renomme/deplace une photo dans l'index.
function index_rename_file(string $oldPath, string $newPath): void {
    $db = db_get();
    if (!$db) return;
    $oldRel = db_relpath($oldPath) ?? $oldPath;
    $newRel = db_relpath($newPath);
    if (!$newRel) { index_remove_file($oldRel); return; }
    $newDir = dirname($newRel); if ($newDir === '.') $newDir = '';
    $newName = basename($newRel);
    try {
        $db->beginTransaction();
        $db->prepare("UPDATE photo SET path=?, dir=?, name=? WHERE path=?")
           ->execute([$newRel, $newDir, $newName, $oldRel]);
        $db->prepare("UPDATE photo_kw SET path=? WHERE path=?")
           ->execute([$newRel, $oldRel]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        error_log('index_rename_file: ' . $e->getMessage());
    }
}

// ---------------------------------------------------------------------------
// Sync per-directory : compare le contenu disque a la DB, fait les delta.
// ---------------------------------------------------------------------------
//
// Appele depuis action_list() pour s'auto-reparer : si quelqu'un a uploade
// par FTP, les nouveaux fichiers sont decouverts et indexes a la volee.
// Cible un dossier non recursif (les sous-dossiers seront synces a leur tour).

function index_sync_dir(string $dir, bool $force = false): array {
    global $BASE_DIR;
    $db = db_get();
    if (!$db) return ['added' => 0, 'updated' => 0, 'removed' => 0, 'skipped' => true];

    $relDir = db_relpath($dir);
    if ($relDir === null) {
        // dir peut-etre 'albums' lui-meme (relatif) ?
        $relDir = ltrim(str_replace('\\', '/', $dir), '/');
    }
    $absDir = "$BASE_DIR/$relDir";
    if (!is_dir($absDir) || path_ignored($relDir)) {
        // Dossier supprime hors application (ou ignore) : on retire ses photos
        // de l'index, sinon elles restent trouvables par la recherche / les partages.
        if (strpos($relDir, 'albums/') !== 0) return ['added' => 0, 'updated' => 0, 'removed' => 0, 'skipped' => true];
        $db->prepare("DELETE FROM photo_kw WHERE path IN (SELECT path FROM photo WHERE dir=?)")->execute([$relDir]);
        $st = $db->prepare("DELETE FROM photo WHERE dir=?");
        $st->execute([$relDir]);
        $db->prepare("DELETE FROM dir_seen WHERE dir=?")->execute([$relDir]);
        return ['added' => 0, 'updated' => 0, 'removed' => $st->rowCount(), 'skipped' => false];
    }

    // Court-circuit : si la mtime FS du dossier n'a pas change depuis la
    // derniere sync, rien n'a ete ajoute/supprime/renomme dans ce dossier
    // (c'est ce que fait l'OS quand on touche au listing). On evite alors
    // l'opendir + scan complet -> quasi gratuit (1 stat).
    $dirMtime = (int)(@filemtime($absDir) ?: 0);
    if (!$force && $dirMtime > 0) {
        $st = $db->prepare("SELECT mtime FROM dir_seen WHERE dir=?");
        $st->execute([$relDir]);
        $seen = $st->fetchColumn();
        if ($seen !== false && (int)$seen === $dirMtime) {
            return ['added' => 0, 'updated' => 0, 'removed' => 0, 'skipped' => true, 'cached' => true];
        }
    }

    // 1. Fichiers du disque
    $disk = [];  // name => mtime
    $dh = @opendir($absDir);
    if ($dh) {
        while (false !== ($f = readdir($dh))) {
            if ($f === '.' || $f === '..' || $f === 'Thumbs.db' || $f === 'm') continue;
            if (substr($f, 0, 1) === '.' || substr($f, 0, 1) === '@') continue;
            $full = "$absDir/$f";
            if (is_dir($full)) continue;
            if (!is_image($f) && !is_video($f)) continue;
            $disk[$f] = (int)(@filemtime($full) ?: 0);
        }
        closedir($dh);
    }

    // 2. Fichiers en DB pour ce dir
    $stmt = $db->prepare("SELECT name, mtime FROM photo WHERE dir=?");
    $stmt->execute([$relDir]);
    $known = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $known[$r['name']] = (int)$r['mtime'];
    }

    $added = 0; $updated = 0; $removed = 0;
    // Ajouts / mises a jour. En mode $force, on re-traite TOUS les fichiers
    // meme si leur mtime n'a pas change : utile apres un changement de logique
    // d'indexation (ex: ajout du fallback "date depuis nom de fichier") pour
    // que les fichiers deja en DB soient mis a jour avec la nouvelle logique.
    foreach ($disk as $name => $mtime) {
        if (!isset($known[$name])) {
            // Fichier copie hors application : date d'arrivee estimee.
            if (index_sync_file("$absDir/$name")) $added++;
        } elseif ($force || $known[$name] !== $mtime) {
            // Fichier deja indexe : ses dates ne bougent pas.
            if (index_sync_file("$absDir/$name", $force)) $updated++;
        }
    }
    // Suppressions
    foreach ($known as $name => $_m) {
        if (!isset($disk[$name])) {
            $rel = ltrim("$relDir/$name", '/');
            index_remove_file($rel);
            $removed++;
        }
    }
    // Memorise la mtime du dossier pour les prochains appels (court-circuit).
    if ($dirMtime > 0) {
        $db->prepare("INSERT OR REPLACE INTO dir_seen (dir, mtime) VALUES (?, ?)")
           ->execute([$relDir, $dirMtime]);
    }
    return ['added' => $added, 'updated' => $updated, 'removed' => $removed, 'skipped' => false];
}

// Liste les dossiers sous $roots (chemins absolus) dont la mtime differe de
// dir_seen ou qui n'y figurent pas : un fichier y a ete ajoute / supprime /
// renomme depuis la derniere sync (ex: copie hors application dans un dossier
// que personne n'a rouvert). Parcourt les dossiers seulement : les fichiers
// medias sont ecartes sur leur extension, sans stat.
function index_changed_dirs(array $roots): array {
    $db = db_get();
    if (!$db) return [];
    $seen = [];
    foreach ($db->query("SELECT dir, mtime FROM dir_seen")->fetchAll(PDO::FETCH_NUM) as $r) {
        $seen[$r[0]] = (int)$r[1];
    }
    $changed = [];
    $visited = [];
    $stack = $roots;
    while ($stack) {
        $d = array_pop($stack);
        if (!is_dir($d)) continue;
        $rel = db_relpath($d);
        if ($rel !== null) $visited[$rel] = true;
        $m = (int)(@filemtime($d) ?: 0);
        if ($rel !== null && $m > 0 && ($seen[$rel] ?? null) !== $m) $changed[] = $d;
        $dh = @opendir($d);
        if (!$dh) continue;
        while (false !== ($f = readdir($dh))) {
            if ($f === '.' || $f === '..' || $f === 'Thumbs.db' || $f === 'm') continue;
            $c = substr($f, 0, 1);
            if ($c === '.' || $c === '@' || $c === '#') continue;
            if (is_image($f) || is_video($f) || dir_ignored($f)) continue;
            if (is_dir("$d/$f")) $stack[] = "$d/$f";
        }
        closedir($dh);
    }
    // Dossiers indexes qui n'existent plus (supprimes / renommes dans
    // l'Explorateur) : places en tete, index_sync_dir purge leurs photos.
    global $BASE_DIR;
    $rootRels = array_filter(array_map('db_relpath', $roots));
    $gone = [];
    $dirs = $db->query("SELECT DISTINCT dir FROM photo UNION SELECT dir FROM dir_seen")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($dirs as $rel) {
        if (isset($visited[$rel])) continue;
        foreach ($rootRels as $rr) {
            if ($rel === $rr || strpos($rel, "$rr/") === 0) {
                if (!is_dir("$BASE_DIR/$rel") || path_ignored($rel)) $gone[] = "$BASE_DIR/$rel";
                break;
            }
        }
    }
    return array_merge($gone, $changed);
}

// ---------------------------------------------------------------------------
// Reindexation chunked : evite les timeouts HTTP sur les gros albums.
// ---------------------------------------------------------------------------
//
// Flux client :
//   1. POST admin_reindex_start  -> renvoie {total: N}
//   2. GET  admin_reindex_chunk  -> renvoie {processed, remaining, done}
//      (boucle jusqu'a done=true)
//   3. POST admin_reindex_finalize -> renvoie stats finales

// Dates d'ajout / de mise a jour d'un fichier lors d'un rebuild complet.
// $prev = ligne de l'index precedent (added, updated, old_mtime) ou null.
//  - fichier deja connu : added conservee telle quelle (NULL compris) ;
//    updated conservee, sauf si le fichier a change sur le disque depuis
//    (mtime different) -> maintenant (cf. index_sync_file).
//  - fichier inconnu : arrive depuis -> mtime du fichier (plafonnee a
//    maintenant) : une photo numerisee recemment est datee du jour, une
//    vieille photo jamais indexee garde sa date.
function db_rebuild_dates(?array $prev, int $mtime, bool $fresh): array {
    if ($prev === null) {
        $t = $mtime > 0 ? min(time(), $mtime) : time();
        return [$t, $t];
    }
    $updated = $prev['updated'] !== null ? (int)$prev['updated'] : null;
    if ($prev['old_mtime'] !== null && (int)$prev['old_mtime'] !== $mtime) $updated = time();
    return [$prev['added'] !== null ? (int)$prev['added'] : null, $updated];
}

function index_rebuild_start(): array {
    global $BASE_DIR;
    $db = db_get();
    if (!$db) return ['error' => 'pdo_sqlite indisponible'];
    @set_time_limit(0);

    // (Re)cree la queue. added / updated / old_mtime = valeurs de l'index
    // precedent (preservees a travers le rebuild, qui vide la table photo).
    $db->exec("DROP TABLE IF EXISTS reindex_queue");
    $db->exec("CREATE TABLE reindex_queue (
        path      TEXT PRIMARY KEY,
        done      INTEGER NOT NULL DEFAULT 0,
        added     INTEGER,
        updated   INTEGER,
        old_mtime INTEGER
    )");

    // Walk FS, peuple la queue. opendir/readdir est rapide meme pour 30k
    // fichiers (~1-2s).
    $files = [];
    $walk = function ($d) use (&$walk, &$files, $BASE_DIR) {
        $dh = @opendir($d);
        if (!$dh) return;
        while (false !== ($f = readdir($dh))) {
            if ($f === '.' || $f === '..' || $f === 'Thumbs.db' || $f === 'm') continue;
            if (substr($f, 0, 1) === '.' || substr($f, 0, 1) === '@' || dir_ignored($f)) continue;
            $full = "$d/$f";
            if (is_dir($full)) { $walk($full); continue; }
            if (!is_image($f) && !is_video($f)) continue;
            $rel = db_relpath($full);
            if ($rel !== null) $files[] = $rel;
        }
        closedir($dh);
    };
    $walk("$BASE_DIR/albums");

    // Insertion en lot.
    $db->beginTransaction();
    $st = $db->prepare("INSERT OR IGNORE INTO reindex_queue (path) VALUES (?)");
    foreach ($files as $p) $st->execute([$p]);
    $db->exec("UPDATE reindex_queue SET
        added     = (SELECT added   FROM photo WHERE photo.path = reindex_queue.path),
        updated   = (SELECT updated FROM photo WHERE photo.path = reindex_queue.path),
        old_mtime = (SELECT mtime   FROM photo WHERE photo.path = reindex_queue.path)");
    // Index vide = premier import : les fichiers inconnus prendront leur mtime
    // comme date d'ajout (sinon tout l'album paraitrait "nouveau").
    $fresh = (int)$db->query("SELECT COUNT(*) FROM photo")->fetchColumn() === 0;
    $db->prepare("INSERT OR REPLACE INTO meta (k, v) VALUES (?, ?)")
       ->execute(['reindex_fresh', $fresh ? '1' : '0']);
    $db->commit();

    // On vide aussi la table photo : on rebuild from scratch (pour eviter les
    // fantomes de fichiers disparus depuis le dernier rebuild). Les DELETE
    // sont rapides en transaction.
    $db->exec("DELETE FROM photo_kw");
    $db->exec("DELETE FROM photo");

    return ['total' => count($files)];
}

function index_rebuild_chunk(int $batchSize = 300): array {
    global $BASE_DIR;
    $db = db_get();
    if (!$db) return ['error' => 'pdo_sqlite indisponible'];
    @set_time_limit(0);

    $t0 = microtime(true);

    // Importe les anciens caches une seule fois pour optimiser les reads
    // EXIF/IPTC. On garde en static pour reutiliser entre chunks.
    static $exifMap = null, $iptcMap = null;
    if ($exifMap === null) {
        $oldExif = "$BASE_DIR/cache/exif_dates.php";
        $exifMap = is_file($oldExif) ? (array)@require $oldExif : [];
        $oldIptc = "$BASE_DIR/cache/iptc.php";
        $iptcMap = is_file($oldIptc) ? (array)@require $oldIptc : [];
    }

    $fresh = $db->query("SELECT v FROM meta WHERE k='reindex_fresh'")->fetchColumn() === '1';

    // Recupere le prochain lot (path => valeurs de l'index precedent ou null).
    $rows = $db->prepare("SELECT path, added, updated, old_mtime FROM reindex_queue WHERE done=0 LIMIT ?");
    $rows->bindValue(1, $batchSize, PDO::PARAM_INT);
    $rows->execute();
    $prevMap = [];
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) $prevMap[$r['path']] = $r;
    $batch = array_keys($prevMap);

    if (empty($batch)) {
        $remaining = 0;
        return ['processed' => 0, 'remaining' => 0, 'done' => true, 'duration' => 0];
    }

    $upPhoto = $db->prepare("INSERT OR REPLACE INTO photo
        (path, dir, name, mtime, size, width, height, disp_w, disp_h, orientation, ts, exif_date, is_video, is_animated, is_document, is_cover, note, duration, codec, fps, bitrate, lat, lng, phash, added, updated)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $upKw = $db->prepare("INSERT OR IGNORE INTO photo_kw (path, kw) VALUES (?, ?)");
    $markDone = $db->prepare("UPDATE reindex_queue SET done=1 WHERE path=?");

    $imported = 0;
    $errors   = [];
    $db->beginTransaction();
    foreach ($batch as $rel) {
      try {
        $abs = "$BASE_DIR/$rel";
        if (!is_file($abs)) { $markDone->execute([$rel]); continue; }
        $name  = basename($rel);
        $isDoc = is_document($name);
        $isImg = is_image($name);
        $isVid = !$isDoc && is_video($name);
        $mtime = @filemtime($abs) ?: 0;
        $size  = @filesize($abs) ?: 0;
        $dir   = dirname($rel); if ($dir === '.') $dir = '';

        $w = null; $h = null;
        $disp_h = null; $disp_w = null;
        $orientation = null;
        $exifDate = null;
        $ts = null;
        $kw = [];
        $lat = null; $lng = null;
        $isAnim = ($isImg && db_is_animated_gif($abs)) ? 1 : 0;
        $duration = null; $codec = null; $fps = null; $bitrate = null;
        $rp = @realpath($abs) ?: '';

        if ($isVid) {
            $vinfo = probe_video($abs);
            if ($vinfo) {
                if (!empty($vinfo['duration'])) $duration = $vinfo['duration'];
                if (!empty($vinfo['codec']))    $codec    = $vinfo['codec'];
                if (!empty($vinfo['fps']))      $fps      = $vinfo['fps'];
                if (!empty($vinfo['bitrate']))  $bitrate  = $vinfo['bitrate'];
                if (!empty($vinfo['width']))    $w        = $vinfo['width'];
                if (!empty($vinfo['height']))   $h        = $vinfo['height'];
            }
            if ($h !== null) $disp_h = $h;
            if ($w !== null) $disp_w = $w;
            // Date de tournage (ffprobe creation_time, repli nom de fichier) : sans
            // elle, les videos n'avaient pas de ts (tri, frise, filtre par date).
            if (function_exists('video_date')) {
                $exifDate = video_date($abs);
                if ($exifDate) {
                    $iso = str_replace(':', '-', substr($exifDate, 0, 10)) . substr($exifDate, 10);
                    $t = @strtotime($iso);
                    if ($t) $ts = (int)$t;
                }
            }
        }

        if ($isImg) {
            // EXIF date - reuse old cache si mtime identique
            $eEntry = $exifMap[$rp] ?? null;
            $exif = null;  // peut etre lu pour GPS si non utilise pour la date
            if (is_array($eEntry) && (int)($eEntry['m'] ?? 0) === $mtime) {
                $exifDate = $eEntry['d'] !== '' ? (string)$eEntry['d'] : null;
                $imported++;
            } else if (function_exists('exif_read_data')) {
                $exif = @exif_read_data($abs, 0, true);
                if ($exif) {
                    $E = $exif['EXIF'] ?? [];
                    $cands = [
                        $E['DateTimeOriginal']                ?? null,
                        $E['DateTimeDigitized']               ?? null,
                        $exif['IFD0']['DateTime']             ?? null,
                        $exif['COMPUTED']['DateTimeOriginal'] ?? null,
                    ];
                    foreach ($cands as $d) {
                        if ($d && preg_match('/\d{4}[:\-]\d{2}[:\-]\d{2}/', $d)) {
                            $exifDate = (string)$d; break;
                        }
                    }
                }
            }
            // GPS : si l'EXIF n'a pas ete lu pour la date (cache hit), on le
            // lit specifiquement pour le GPS. Sinon on reutilise.
            if ($exif === null && function_exists('exif_read_data')) {
                $exif = @exif_read_data($abs, 0, true);
            }
            list($lat, $lng) = db_extract_gps($abs, $exif);
            // Orientation (pour disp_h)
            $orient = 1;
            if ($exif) {
                if (isset($exif['IFD0']['Orientation'])) $orient = (int)$exif['IFD0']['Orientation'];
                elseif (isset($exif['Orientation']))     $orient = (int)$exif['Orientation'];
            }
            // Fallback : date dans le nom de fichier.
            if (!$exifDate && function_exists('date_from_filename')) {
                $fn = date_from_filename($name);
                if ($fn) $exifDate = $fn;
            }
            if ($exifDate) {
                $iso = str_replace(':', '-', substr($exifDate, 0, 10)) . substr($exifDate, 10);
                $t = @strtotime($iso);
                if ($t) $ts = (int)$t;
            }
            $sz = @getimagesize($abs);
            if ($sz) { $w = (int)$sz[0]; $h = (int)$sz[1]; }
            if ($w !== null && $h !== null) {
                if ($orient >= 5 && $orient <= 8) {
                    $disp_w = $h; $disp_h = $w;
                } else {
                    $disp_w = $w; $disp_h = $h;
                }
            }
            $orientation = $orient;

            // IPTC - reuse old cache si mtime identique
            $iEntry = $iptcMap[$rp] ?? null;
            if (is_array($iEntry) && (int)($iEntry['m'] ?? 0) === $mtime) {
                $kw = (array)($iEntry['kw'] ?? []);
                $imported++;
            } else {
                $info = [];
                if (@getimagesize($abs, $info) && !empty($info['APP13'])) {
                    $iptc = @iptcparse($info['APP13']);
                    if (is_array($iptc) && !empty($iptc['2#025'])) {
                        foreach ($iptc['2#025'] as $k) {
                            $k = trim(iptc_to_utf8((string)$k));
                            if ($k !== '') $kw[] = $k;
                        }
                    }
                }
            }
        }

        $note = function_exists('note_get') ? (int)note_get($rel) : 0;
        // is_cover : on cherche $rel dans toutes les entrees de covers.php
        // (un fichier peut etre la couverture du dossier courant OU d'un
        // ancetre, selon ce que l'utilisateur a defini).
        $isCover = 0;
        global $_covers;
        if (is_array($_covers ?? null)) {
            foreach ($_covers as $cd => $entry) {
                if ($entry === '' || $entry === null) continue;
                $cpath = (strpos($entry, '/') !== false) ? $entry : "$cd/$entry";
                if ($cpath === $rel) { $isCover = 1; break; }
            }
        }
        // Hash "pixel" pour la dedup (uniquement pour les images).
        $phash = ($isImg && function_exists('compute_pixel_hash')) ? compute_pixel_hash($abs) : null;
        // Date d'ajout : celle de l'index precedent, sinon maintenant (fichier
        // arrive depuis), sauf premier import (mtime).
        list($added, $updated) = db_rebuild_dates($prevMap[$rel], $mtime, $fresh);
        $upPhoto->execute([$rel, $dir, $name, $mtime, $size, $w, $h, $disp_w, $disp_h, $orientation, $ts, $exifDate, $isVid ? 1 : 0, $isAnim, $isDoc ? 1 : 0, $isCover, $note, $duration, $codec, $fps, $bitrate, $lat, $lng, $phash, $added, $updated]);
        foreach ($kw as $k) $upKw->execute([$rel, iptc_to_utf8((string)$k)]);
        $markDone->execute([$rel]);
      } catch (Throwable $e) {
        // Un fichier qui plante (EXIF corrompu, droits, etc.) ne doit pas
        // tuer toute la chunk : on le marque comme fait (sera re-tente au
        // prochain rebuild) et on continue.
        error_log('index_rebuild_chunk: ' . $rel . ' : ' . $e->getMessage());
        $errors[] = ['path' => $rel, 'error' => $e->getMessage()];
        try { $markDone->execute([$rel]); } catch (Throwable $e2) {}
      }
    }
    try { $db->commit(); }
    catch (Throwable $e) { /* deja commit ou rollback fait */ }

    $remaining = (int)$db->query("SELECT COUNT(*) FROM reindex_queue WHERE done=0")->fetchColumn();
    return [
        'processed' => count($batch),
        'remaining' => $remaining,
        'done'      => $remaining === 0,
        'imported'  => $imported,
        'errors'    => $errors,
        'duration'  => round(microtime(true) - $t0, 2),
    ];
}

function index_rebuild_finalize(): array {
    global $BASE_DIR;
    $db = db_get();
    if (!$db) return ['error' => 'pdo_sqlite indisponible'];

    // Vide la queue
    $db->exec("DROP TABLE IF EXISTS reindex_queue");
    // Vide aussi dir_seen (les mtimes des dossiers seront re-establies au fur
    // et a mesure des navigations).
    $db->exec("DELETE FROM dir_seen");

    $kwTotal = (int)$db->query("SELECT COUNT(DISTINCT kw) FROM photo_kw")->fetchColumn();
    $photoTotal = (int)$db->query("SELECT COUNT(*) FROM photo")->fetchColumn();

    $db->prepare("INSERT OR REPLACE INTO meta (k, v) VALUES (?, ?)")
       ->execute(['last_rebuild', date('c')]);

    // Supprime les anciens caches PHP devenus redondants.
    $deleted = [];
    foreach (['iptc.php', 'exif_dates.php'] as $name) {
        $f = "$BASE_DIR/cache/$name";
        if (is_file($f) && @unlink($f)) $deleted[] = $name;
    }

    return [
        'files'   => $photoTotal,
        'kw'      => $kwTotal,
        'deleted' => $deleted,
    ];
}

// ---------------------------------------------------------------------------
// Helpers SQL : construction de clauses WHERE pour les filtres et droits.
// ---------------------------------------------------------------------------

// Echappe une chaine pour usage dans LIKE (SQLite). On utilise '\' comme
// caractere d'echappement avec ESCAPE '\\' dans la requete.
function db_like_escape(string $s): string {
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
}

// Convertit un filtre (format de parse_filter_from_query) en fragment SQL.
// Retourne [whereSql, params, joinKw, distinctNeeded].
//   - whereSql   : conditions a inserer dans WHERE (sans le mot-cle WHERE).
//                  Vide si pas de filtre.
//   - params     : valeurs a binder dans l'ordre.
//   - joinKw     : true si la requete doit joindre photo_kw (kw OR mode).
//   - distinctNeeded : true si le resultat peut contenir des doublons.
//
// Pour le mode AND sur les kw, on utilise une sous-requete avec HAVING.
// Pour le mode OR, on peut soit joindre, soit utiliser IN avec sous-requete.
// On choisit la sous-requete IN pour ne pas multiplier les lignes.
function db_filter_sql(?array $filter): array {
    if (!$filter) return ['', [], false, false];
    $where = [];
    $params = [];

    if (!empty($filter['noDate'])) {
        $where[] = '(p.ts IS NULL OR p.ts = 0)';
    } else {
        // byUpdate : Du/Au portent sur la date d'ARRIVEE de la photo (added)
        // au lieu de la date EXIF de prise de vue ; updated n'est pas regarde.
        // NULL (dates videes avant le 24/10/2026) = exclue.
        $col = !empty($filter['byUpdate']) ? 'p.added' : 'p.ts';
        // CAST : PDO lie les parametres en TEXTE ; face a une expression
        // (COALESCE) SQLite ne convertit pas et compare entier < texte.
        if (!empty($filter['dateFrom'])) {
            $where[] = "$col >= CAST(? AS INTEGER)";
            $params[] = (int)$filter['dateFrom'];
        }
        if (!empty($filter['dateTo'])) {
            $where[] = "$col <= CAST(? AS INTEGER)";
            $params[] = (int)$filter['dateTo'];
        }
        // byUpdate : photos ajoutees OU modifiees dans la periode (une photo
        // neuve a updated = added).
    }
    if (!empty($filter['noGps'])) {
        $where[] = '(p.lat IS NULL OR p.lng IS NULL)';
    }
    if (!empty($filter['kw']) && is_array($filter['kw'])) {
        $kwList = array_values($filter['kw']);
        $place = implode(',', array_fill(0, count($kwList), '?'));
        $mode = ($filter['kwMode'] ?? 'or') === 'and' ? 'and' : 'or';
        if ($mode === 'and') {
            $where[] = "p.path IN (SELECT path FROM photo_kw WHERE kw IN ($place) GROUP BY path HAVING COUNT(*) = ?)";
            foreach ($kwList as $k) $params[] = $k;
            $params[] = count($kwList);
        } else {
            $where[] = "p.path IN (SELECT DISTINCT path FROM photo_kw WHERE kw IN ($place))";
            foreach ($kwList as $k) $params[] = $k;
        }
    }
    // Types de fichiers : par defaut tous inclus. Si l'un est decoche cote
    // client, on exclut sa categorie. Categories disjointes :
    //  - image fixe : is_video=0 AND is_animated=0 AND is_document=0
    //  - GIF anime  : is_animated=1
    //  - video      : is_video=1
    //  - document   : is_document=1 (PDF, etc.)
    if (isset($filter['types']) && is_array($filter['types'])) {
        $t = $filter['types'];
        $or = [];
        if (!empty($t['img']))  $or[] = "(p.is_video=0 AND p.is_animated=0 AND p.is_document=0)";
        if (!empty($t['anim'])) $or[] = "p.is_animated=1";
        if (!empty($t['vid']))  $or[] = "p.is_video=1";
        if (!empty($t['doc']))  $or[] = "p.is_document=1";
        if (count($or) === 0) {
            $where[] = "0";
        } elseif (count($or) < 4) {
            $where[] = '(' . implode(' OR ', $or) . ')';
        }
    }
    return [implode(' AND ', $where), $params, false, false];
}

// Construit un fragment SQL pour limiter aux chemins autorises d'un groupe.
// Retourne [sql, params] ; sql vide si pas de restriction (super-admin sans
// reps).
function db_group_path_clause(?array $G, bool $forSubquery = false): array {
    $alias = $forSubquery ? '' : 'p.';
    if (!$G) return ['', []];
    $reps     = $G['reps'] ?? [];
    $interdits = $G['reps_interdits'] ?? [];
    // Cas super-admin : reps contient '*' = tout albums/. On retourne une
    // clause qui matche tout (sans literalisation du * ce qui ne matchait rien).
    if (in_array('*', array_map(function ($r) { return trim((string)$r, '/'); }, $reps), true)) {
        return ["({$alias}path LIKE 'albums/%')", []];
    }
    $allow = [];
    $params = [];
    foreach ($reps as $r) {
        $r = trim((string)$r, '/');
        if ($r === '') continue;
        $allow[] = "{$alias}path LIKE ? ESCAPE '\\'";
        $params[] = 'albums/' . db_like_escape($r) . '/%';
    }
    if (!$allow) {
        // Pas de restriction explicite -> tout albums/.
        $allow[] = "{$alias}path LIKE ? ESCAPE '\\'";
        $params[] = 'albums/%';
    }
    $sql = '(' . implode(' OR ', $allow) . ')';
    foreach ($interdits as $r) {
        $r = trim((string)$r, '/');
        if ($r === '') continue;
        $sql .= " AND {$alias}path NOT LIKE ? ESCAPE '\\'";
        $params[] = 'albums/' . db_like_escape($r) . '/%';
    }
    return [$sql, $params];
}

// Helper : clause SQL pour les mots-cles obligatoires (opts.mandatory_kw).
// Restreint aux photos qui ont TOUS les kw listes (AND implicite). Retourne
// ['', []] si pas de mandatory_kw (no-op).
function db_mandatory_kw_clause(string $alias = 'p.'): array {
    $kws = (array)get_opt('mandatory_kw', []);
    $kws = array_values(array_filter(array_map(function ($s) { return trim((string)$s); }, $kws)));
    if (!$kws) return ['', []];
    $place = implode(',', array_fill(0, count($kws), '?'));
    $sql = "{$alias}path IN (SELECT path FROM photo_kw WHERE kw IN ($place) GROUP BY path HAVING COUNT(*) = ?)";
    $params = $kws;
    $params[] = count($kws);
    return [$sql, $params];
}

// Construit le tableau dir => ['c'=>count, 'm'=>maxMtime, 'rc'=>recentCount]
// pour TOUS les dossiers, eventuellement filtre. Une seule requete SQL.
function db_tree_counts_map(?array $filter, ?array $G = null): array {
    $db = db_get();
    if (!$db) return [];
    $now = time();
    $t24w = $now - 24 * 7 * 86400;  // bucket "recent" : 24 semaines max

    list($filterSql, $filterParams) = db_filter_sql($filter);
    list($groupSql, $groupParams)   = db_group_path_clause($G);
    list($mandSql, $mandParams)     = db_mandatory_kw_clause();

    $where = [];
    $params = [$t24w];
    if ($filterSql) { $where[] = $filterSql; foreach ($filterParams as $p) $params[] = $p; }
    if ($groupSql)  { $where[] = $groupSql;  foreach ($groupParams  as $p) $params[] = $p; }
    if ($mandSql)   { $where[] = $mandSql;   foreach ($mandParams   as $p) $params[] = $p; }

    $sql = "SELECT p.dir AS dir, COUNT(*) AS c, MAX(p.mtime) AS m,
                   SUM(CASE WHEN p.mtime >= ? THEN 1 ELSE 0 END) AS rc
            FROM photo p";
    if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
    $sql .= ' GROUP BY p.dir';

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $map = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $map[$row['dir']] = [
            'c'  => (int)$row['c'],
            'm'  => (int)$row['m'],
            'rc' => (int)$row['rc'],
        ];
    }
    return $map;
}

// ---------------------------------------------------------------------------
// Reindexation complete (migration initiale ou reparation manuelle)
// ---------------------------------------------------------------------------
//
// Walk recursif de albums/, indexe tout. Importe d'abord les anciens caches
// PHP s'ils existent (gain de temps : pas besoin de re-lire EXIF/IPTC).
// Renvoie ['files' => N, 'kw' => N, 'duration' => seconds].

function index_full_rebuild(?callable $progress = null): array {
    global $BASE_DIR;
    $db = db_get();
    if (!$db) return ['error' => 'pdo_sqlite indisponible'];

    @set_time_limit(0);
    $t0 = microtime(true);

    // 1. Import depuis les anciens caches si presents (rapide, pas d'I/O EXIF)
    $imported = 0;
    $oldExif = "$BASE_DIR/cache/exif_dates.php";
    $oldIptc = "$BASE_DIR/cache/iptc.php";
    $exifMap = is_file($oldExif) ? (array)@require $oldExif : [];
    $iptcMap = is_file($oldIptc) ? (array)@require $oldIptc : [];

    // 2. Walk filesystem
    $files = [];
    $walk = function ($d) use (&$walk, &$files, $BASE_DIR) {
        $dh = @opendir($d);
        if (!$dh) return;
        while (false !== ($f = readdir($dh))) {
            if ($f === '.' || $f === '..' || $f === 'Thumbs.db' || $f === 'm') continue;
            if (substr($f, 0, 1) === '.' || substr($f, 0, 1) === '@' || dir_ignored($f)) continue;
            $full = "$d/$f";
            if (is_dir($full)) { $walk($full); continue; }
            if (!is_image($f) && !is_video($f)) continue;
            $files[] = $full;
        }
        closedir($dh);
    };
    $walk("$BASE_DIR/albums");

    $total   = count($files);
    $done    = 0;
    $skipped = 0;  // fichiers rejetes par db_relpath (hors BASE_DIR)

    // Dates d'ajout connues, preservees a travers le rebuild. Index vide =
    // premier import : les fichiers inconnus prennent leur mtime.
    $prevMap = [];
    foreach ($db->query("SELECT path, added, updated, mtime AS old_mtime FROM photo")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $prevMap[$r['path']] = $r;
    }
    $fresh = empty($prevMap);

    // Vide la table photo (rebuild from scratch) pour eviter les fantomes.
    $db->exec("DELETE FROM photo_kw");
    $db->exec("DELETE FROM photo");

    // 3. Insertion par batch en transaction
    $db->beginTransaction();
    $upPhoto = $db->prepare("INSERT INTO photo
        (path, dir, name, mtime, size, width, height, ts, exif_date, is_video, is_animated, is_document, note, duration, codec, fps, bitrate, added, updated)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $upKw = $db->prepare("INSERT OR IGNORE INTO photo_kw (path, kw) VALUES (?, ?)");

    foreach ($files as $abs) {
        $rel = db_relpath($abs);
        if ($rel === null) { $skipped++; continue; }

        $name  = basename($rel);
        $isDoc = is_document($name);
        $isImg = is_image($name);
        $isVid = !$isDoc && is_video($name);
        $mtime = @filemtime($abs) ?: 0;
        $size  = @filesize($abs) ?: 0;
        $dir   = dirname($rel); if ($dir === '.') $dir = '';

        $w = null; $h = null;
        $exifDate = null;
        $ts = null;
        $kw = [];
        $duration = null; $codec = null; $fps = null; $bitrate = null;

        if ($isVid) {
            $vinfo = probe_video($abs);
            if ($vinfo) {
                if (!empty($vinfo['duration'])) $duration = $vinfo['duration'];
                if (!empty($vinfo['codec']))    $codec    = $vinfo['codec'];
                if (!empty($vinfo['fps']))      $fps      = $vinfo['fps'];
                if (!empty($vinfo['bitrate']))  $bitrate  = $vinfo['bitrate'];
                if (!empty($vinfo['width']))    $w        = $vinfo['width'];
                if (!empty($vinfo['height']))   $h        = $vinfo['height'];
            }
            // Date de tournage (ffprobe creation_time, repli nom de fichier) : sans
            // elle, les videos n'avaient pas de ts (tri, frise, filtre par date).
            if (function_exists('video_date')) {
                $exifDate = video_date($abs);
                if ($exifDate) {
                    $iso = str_replace(':', '-', substr($exifDate, 0, 10)) . substr($exifDate, 10);
                    $t = @strtotime($iso);
                    if ($t) $ts = (int)$t;
                }
            }
        }

        // Cle des anciens caches : realpath
        $rp = @realpath($abs) ?: '';

        if ($isImg) {
            // Reuse old caches when the mtime matches
            $exifEntry = $exifMap[$rp] ?? null;
            if (is_array($exifEntry) && (int)($exifEntry['m'] ?? 0) === $mtime) {
                $exifDate = $exifEntry['d'] !== '' ? (string)$exifEntry['d'] : null;
                $imported++;
            } else if (function_exists('exif_read_data')) {
                $exif = @exif_read_data($abs, 0, true);
                if ($exif) {
                    $E = $exif['EXIF'] ?? [];
                    $cands = [
                        $E['DateTimeOriginal']                ?? null,
                        $E['DateTimeDigitized']               ?? null,
                        $exif['IFD0']['DateTime']             ?? null,
                        $exif['COMPUTED']['DateTimeOriginal'] ?? null,
                    ];
                    foreach ($cands as $d) {
                        if ($d && preg_match('/\d{4}[:\-]\d{2}[:\-]\d{2}/', $d)) {
                            $exifDate = (string)$d; break;
                        }
                    }
                }
            }
            if ($exifDate) {
                $iso = str_replace(':', '-', substr($exifDate, 0, 10)) . substr($exifDate, 10);
                $t = @strtotime($iso);
                if ($t) $ts = (int)$t;
            }
            // Dimensions
            $sz = @getimagesize($abs);
            if ($sz) { $w = (int)$sz[0]; $h = (int)$sz[1]; }

            // IPTC
            $iptcEntry = $iptcMap[$rp] ?? null;
            if (is_array($iptcEntry) && (int)($iptcEntry['m'] ?? 0) === $mtime) {
                $kw = (array)($iptcEntry['kw'] ?? []);
                $imported++;
            } else {
                $info = [];
                if (@getimagesize($abs, $info) && !empty($info['APP13'])) {
                    $iptc = @iptcparse($info['APP13']);
                    if (is_array($iptc) && !empty($iptc['2#025'])) {
                        foreach ($iptc['2#025'] as $k) {
                            $k = trim(iptc_to_utf8((string)$k));
                            if ($k !== '') $kw[] = $k;
                        }
                    }
                }
            }
        }

        $note = function_exists('note_get') ? (int)note_get($rel) : 0;

        $isAnim = ($isImg && db_is_animated_gif($abs)) ? 1 : 0;
        list($added, $updated) = db_rebuild_dates($prevMap[$rel] ?? null, $mtime, $fresh);
        $upPhoto->execute([$rel, $dir, $name, $mtime, $size, $w, $h, $ts, $exifDate, $isVid ? 1 : 0, $isAnim, $isDoc ? 1 : 0, $note, $duration, $codec, $fps, $bitrate, $added, $updated]);
        foreach ($kw as $k) $upKw->execute([$rel, iptc_to_utf8((string)$k)]);

        $done++;
        // Commit intermediaire tous les 500 fichiers pour ne pas saturer la
        // memoire en cas de tres gros volume.
        if ($done % 500 === 0) {
            $db->commit();
            $db->beginTransaction();
            if ($progress) $progress($done, $total);
        }
    }
    $db->commit();

    // Stats finales
    $kwTotal = (int)$db->query("SELECT COUNT(DISTINCT kw) FROM photo_kw")->fetchColumn();
    $photoTotal = (int)$db->query("SELECT COUNT(*) FROM photo")->fetchColumn();

    $db->prepare("INSERT OR REPLACE INTO meta (k, v) VALUES (?, ?)")
       ->execute(['last_rebuild', date('c')]);

    // Les anciens caches PHP (cache/iptc.php, cache/exif_dates.php) sont
    // desormais redondants : tout est dans SQLite. On les supprime apres
    // un rebuild reussi pour ne pas avoir deux sources de verite.
    $deleted = [];
    foreach (['iptc.php', 'exif_dates.php'] as $name) {
        $f = "$BASE_DIR/cache/$name";
        if (is_file($f) && @unlink($f)) $deleted[] = $name;
    }

    return [
        'files'    => $photoTotal,
        'kw'       => $kwTotal,
        'imported' => $imported,
        'walked'   => $total,
        'skipped'  => $skipped,
        'duration' => round(microtime(true) - $t0, 2),
        'deleted'  => $deleted,
    ];
}
