<?php
// thumb.php - on-the-fly thumbnail generator with disk cache.
// Usage: thumb.php?f=albums/.../photo.jpg&w=240   (w in {120,240,400,600,1600})

require __DIR__ . '/bootstrap.php';
require_auth();

$f = safe_path($_GET['f'] ?? '');
$w = (int)($_GET['w'] ?? 240);
if (!in_array($w, [120, 240, 400, 600, 1600], true)) $w = 240;

// Diaporama "toute la collection" (?all=1) : on sert la miniature meme hors du
// perimetre du groupe (choix assume : la TV familiale montre toutes les
// familles). require_auth() ci-dessus garantit qu'on reste sur une session
// authentifiee, et safe_path() confine a albums/.
$allScope = !empty($_GET['all']);
if (!$f || !is_file($f) || (!$allScope && !verif_droits(dirname($f)))) {
    http_response_code(404);
    exit;
}

// Auto-heal du dossier : si la mtime du repertoire n'a pas change depuis le
// dernier sync, c'est NO-OP (1 stat). Sinon on detecte les ajouts/suppressions
// FTP et on les indexe. Cout typique : ~0.1ms cache hit, ~quelques ms si sync.
if (function_exists('index_sync_dir')) index_sync_dir(dirname($f));

// Sanity checks: GD is required to resize, and the cache dir must be
// writable. Surface clear messages instead of a vague 500.
if (!function_exists('imagecreatetruecolor')) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=iso-8859-1');
    exit("Extension PHP 'GD' manquante.");
}

$cacheDir = __DIR__ . '/cache/thumbs';
if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0777, true)) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=iso-8859-1');
    exit("Impossible de cr?er le dossier de cache : $cacheDir. V?rifiez que l'utilisateur web a les droits d'?criture sur la racine du projet.");
}
if (!is_writable($cacheDir)) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=iso-8859-1');
    exit("Le dossier de cache n'est pas accessible en ?criture : $cacheDir. (chmod / chown n?cessaire)");
}

$key   = md5(realpath($f) . '|' . $w);
$cache = "$cacheDir/$key.jpg";

// Optimisation : si la source est deja plus petite (en largeur d'affichage,
// apres prise en compte de l'EXIF Orientation) que la taille demandee, on
// sert l'original directement au lieu de gaspiller du disque avec un thumb
// qui aurait la meme taille. Concerne surtout la 1600 quand upload_max_h est
// bas (ex: 1000 -> photos ~1500x1000, source toujours plus petite que 1600).
// On ne fait pas ca pour les videos (le thumb video est une frame extraite,
// jamais identique a la source).
if (!is_file($cache) && !is_video(basename($f))) {
    $sz = @getimagesize($f);
    if ($sz) {
        $orient = function_exists('exif_orientation') ? exif_orientation($f) : 1;
        $dispW = ($orient >= 5 && $orient <= 8) ? (int)$sz[1] : (int)$sz[0];
        if ($dispW > 0 && $dispW <= $w) {
            // On sert l'original.
            $mtimeOrig = filemtime($f);
            $etagOrig  = '"src-' . md5(realpath($f)) . '-' . $mtimeOrig . '"';
            if ((isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim($_SERVER['HTTP_IF_NONE_MATCH']) === $etagOrig)
                || (isset($_SERVER['HTTP_IF_MODIFIED_SINCE']) && strtotime($_SERVER['HTTP_IF_MODIFIED_SINCE']) >= $mtimeOrig)) {
                http_response_code(304);
                exit;
            }
            // MIME selon le type detecte (gere JPEG/PNG/GIF/WebP).
            $mimes = [
                IMAGETYPE_JPEG => 'image/jpeg',
                IMAGETYPE_PNG  => 'image/png',
                IMAGETYPE_GIF  => 'image/gif',
                IMAGETYPE_WEBP => 'image/webp',
            ];
            $mime = $mimes[$sz[2] ?? 0] ?? 'application/octet-stream';
            header('Content-Type: ' . $mime);
            header('Cache-Control: public, max-age=31536000, immutable');
            header('ETag: ' . $etagOrig);
            header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtimeOrig) . ' GMT');
            header('Content-Length: ' . filesize($f));
            $baseName = preg_replace('/\.[^.]+$/', '', basename($f)) ?: 'image';
            $baseName = preg_replace('#[^A-Za-z0-9._\-]+#', '_', $baseName);
            $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'][$mime] ?? 'jpg';
            header('Content-Disposition: inline; filename="' . $baseName . '.' . $ext . '"');
            readfile($f);
            exit;
        }
    }
}

if (!is_file($cache)) {
    $ok = is_video(basename($f))
        ? generate_video_thumb($f, $cache, $w)
        : generate_thumb($f, $cache, $w);
    if (!$ok) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=iso-8859-1');
        exit("?chec de g?n?ration de la miniature pour $f. Format non support?, fichier corrompu, ou ffmpeg manquant pour les vid?os.");
    }
}

$mtime = filemtime($cache);
$etag  = '"' . $key . '"';

if ((isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim($_SERVER['HTTP_IF_NONE_MATCH']) === $etag)
    || (isset($_SERVER['HTTP_IF_MODIFIED_SINCE']) && strtotime($_SERVER['HTTP_IF_MODIFIED_SINCE']) >= $mtime)) {
    http_response_code(304);
    exit;
}

header('Content-Type: image/jpeg');
header('Cache-Control: public, max-age=31536000, immutable');
header('ETag: ' . $etag);
header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
header('Content-Length: ' . filesize($cache));
// Suggere un nom de fichier en .jpg pour eviter que Windows/Chrome propose
// .jfif (extension par defaut Windows pour image/jpeg, deroutante).
$baseName = preg_replace('/\.[^.]+$/', '', basename($f)) ?: 'image';
$baseName = preg_replace('#[^A-Za-z0-9._\-]+#', '_', $baseName);
header('Content-Disposition: inline; filename="' . $baseName . '_w' . $w . '.jpg"');
readfile($cache);

