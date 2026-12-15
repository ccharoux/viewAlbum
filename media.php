<?php
// media.php - inline streaming of media files (videos in particular) with
// HTTP Range support so <video> can seek without downloading the whole file.
// Usage: media.php?f=albums/.../clip.mp4

require __DIR__ . '/bootstrap.php';
require_auth();

$f = safe_path($_GET['f'] ?? '');
if (!$f || !is_file($f) || !verif_droits(dirname($f))) {
    http_response_code(404);
    exit;
}

$mime = function_exists('mime_content_type') ? @mime_content_type($f) : null;
if (!$mime) {
    $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
    $map = [
        'mp4'  => 'video/mp4',  'm4v' => 'video/mp4',
        'mov'  => 'video/quicktime',
        'webm' => 'video/webm',
        'ogv'  => 'video/ogg',
        'mkv'  => 'video/x-matroska',
        'avi'  => 'video/x-msvideo',
        '3gp'  => 'video/3gpp',
    ];
    $mime = $map[$ext] ?? 'application/octet-stream';
}

$size   = filesize($f);
$start  = 0;
$end    = $size - 1;
$length = $size;
$status = 200;

if (isset($_SERVER['HTTP_RANGE'])) {
    if (preg_match('/bytes=(\d+)-(\d*)/', $_SERVER['HTTP_RANGE'], $m)) {
        $start = (int) $m[1];
        if ($m[2] !== '') $end = (int) $m[2];
        if ($end >= $size) $end = $size - 1;
        if ($start > $end || $start < 0) {
            http_response_code(416);
            header("Content-Range: bytes */$size");
            exit;
        }
        $length = $end - $start + 1;
        $status = 206;
        header("Content-Range: bytes $start-$end/$size");
    }
}

http_response_code($status);
header("Content-Type: $mime");
header('Accept-Ranges: bytes');
header("Content-Length: $length");
header('Cache-Control: private, max-age=3600');
header('X-Content-Type-Options: nosniff');

$fp = @fopen($f, 'rb');
if (!$fp) exit;
fseek($fp, $start);
$chunk = 64 * 1024;
$remaining = $length;
while ($remaining > 0 && !feof($fp)) {
    $read = ($remaining > $chunk) ? $chunk : $remaining;
    echo fread($fp, $read);
    flush();
    $remaining -= $read;
}
fclose($fp);
