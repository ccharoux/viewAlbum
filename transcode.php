<?php
// transcode.php - re-encode une video en H.264/AAC MP4 fragmente, streame
// directement vers le navigateur ET sauvegarde simultanement dans un cache
// disque. Les visionnages suivants servent le fichier cache (instantane,
// supporte le seek HTTP Range).
//
// Cache : cache/transcoded/<key>.mp4
// key   = md5(realpath_source + mtime_source + version_codec)
//   - mtime dans la cle = invalidation auto si la source change
//   - version_codec dans la cle = invalidation si on change les params

require __DIR__ . '/bootstrap.php';
require_auth();

@set_time_limit(0);
@ini_set('output_buffering', '0');
@ini_set('zlib.output_compression', '0');
while (ob_get_level()) ob_end_clean();

$f = safe_path($_GET['f'] ?? '');
if (!$f || !is_file($f) || !verif_droits(dirname($f))) {
    http_response_code(404);
    exit;
}
if (!is_video(basename($f))) {
    http_response_code(400);
    exit('not a video');
}

$ff = find_ffmpeg();
if (!$ff) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=iso-8859-1');
    exit('ffmpeg indisponible sur le serveur');
}

// Cle de cache stable et invalidee a la modification source / changement
// de parametres encodage.
$ENCODE_VERSION = 'h264-1280-v1';  // bump pour invalider tout le cache
$srcMtime = @filemtime($f) ?: 0;
$key = md5(@realpath($f) . '|' . $srcMtime . '|' . $ENCODE_VERSION);

$cacheDir = __DIR__ . '/cache/transcoded';
if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0777, true)) {
    http_response_code(500);
    exit('cache dir not writable');
}
$cacheFile = "$cacheDir/$key.mp4";

// ---------------------------------------------------------------------------
// Helper : sert un fichier video en supportant les requetes Range (seek)
// ---------------------------------------------------------------------------
function serve_video_range($path) {
    $size  = filesize($path);
    $start = 0;
    $end   = $size - 1;
    $code  = 200;

    if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d+)-(\d*)/', $_SERVER['HTTP_RANGE'], $m)) {
        $start = (int)$m[1];
        if (!empty($m[2])) $end = (int)$m[2];
        if ($start > $end || $start >= $size) {
            http_response_code(416);
            header("Content-Range: bytes */$size");
            exit;
        }
        $code = 206;
        header("Content-Range: bytes $start-$end/$size");
    }
    $length = $end - $start + 1;
    http_response_code($code);
    header('Content-Type: video/mp4');
    header('Accept-Ranges: bytes');
    header('Content-Length: ' . $length);
    header('Cache-Control: public, max-age=86400');

    $fh = fopen($path, 'rb');
    if (!$fh) exit;
    fseek($fh, $start);
    $remaining = $length;
    while ($remaining > 0 && !feof($fh)) {
        $chunk = fread($fh, min(1024 * 64, $remaining));
        if ($chunk === false) break;
        echo $chunk;
        @ob_flush(); @flush();
        $remaining -= strlen($chunk);
    }
    fclose($fh);
    exit;
}

// ---------------------------------------------------------------------------
// Cas 1 : cache present -> on sert directement avec Range support
// ---------------------------------------------------------------------------
if (is_file($cacheFile) && filesize($cacheFile) > 0) {
    serve_video_range($cacheFile);
}

// ---------------------------------------------------------------------------
// Cas 2 : cache absent -> transcode live ET ecrit dans le cache simultanement
// ---------------------------------------------------------------------------
$tmpFile = $cacheFile . '.partial';

// Si un .partial existe deja (autre process en cours), on stream sans cache
// pour ne pas le corrompre. Visionnage live mais pas de cache cette fois.
$alsoCache = !is_file($tmpFile);
if ($alsoCache) {
    // Cree le fichier vide pour signaler qu'on encode (lock simple).
    @touch($tmpFile);
}

ignore_user_abort(false);
header('Content-Type: video/mp4');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('X-Accel-Buffering: no');

// Construit la commande ffmpeg.
// Outputs:
//   - pipe:1 -> stdout (vers navigateur), MP4 fragmente streamable
//   - $tmpFile -> cache disque, aussi MP4 fragmente (compatible Range)
// Avec -f tee, les deux outputs partagent la meme passe d'encodage (CPU x1).
$encodeArgs = ' -i ' . escapeshellarg($f)
            . ' -c:v libx264 -preset ultrafast -tune zerolatency -crf 23 -pix_fmt yuv420p'
            . ' -vf ' . escapeshellarg("scale='min(1280,iw)':'-2'")
            . ' -c:a aac -b:a 128k -ac 2'
            . ' -map 0:v:0? -map 0:a:0?'  // 1ere piste video + audio si presentes
            . ' -loglevel error';

$movflags = 'frag_keyframe+empty_moov+default_base_moof';

if ($alsoCache) {
    // tee : 1 encode, 2 sorties. Format spec :
    //   "[f=mp4:movflags=...]pipe:1|[f=mp4:movflags=...]$tmpFile"
    // ffmpeg tee n'aime pas les '\' ni espaces non echapes dans les paths.
    // Le tmpFile est dans cache/transcoded/, sans espaces, donc OK.
    $tee = '[f=mp4:movflags=' . $movflags . ']pipe:1'
         . '|[f=mp4:movflags=' . $movflags . ']' . $tmpFile;
    $cmd = escapeshellarg($ff) . $encodeArgs . ' -f tee ' . escapeshellarg($tee);
} else {
    // Quelqu'un encode deja : on stream uniquement (pas de cache).
    $cmd = escapeshellarg($ff) . $encodeArgs
         . ' -movflags ' . $movflags
         . ' -f mp4 -';
}

// Execute, stdout du process -> stdout du PHP -> navigateur.
$rc = 0;
passthru($cmd, $rc);

// Apres encodage : si succes, rename .partial -> final pour activer le cache.
// Si echec, on supprime le partial pour permettre une nouvelle tentative.
if ($alsoCache) {
    if ($rc === 0 && is_file($tmpFile) && filesize($tmpFile) > 0) {
        @rename($tmpFile, $cacheFile);
    } else {
        @unlink($tmpFile);
    }
}
