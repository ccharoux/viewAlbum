<?php
// download.php - force download of a photo (mobile-friendly save).
// Usage: download.php?f=albums/.../photo.jpg

require __DIR__ . '/bootstrap.php';
require_auth();

$f = safe_path($_GET['f'] ?? '');
if (!$f || !is_file($f) || !verif_droits(dirname($f))) {
    http_response_code(404);
    exit;
}

$basename = basename($f);
$ascii    = preg_replace('/[^A-Za-z0-9._-]+/', '_', $basename);
$utf8     = function_exists('mb_check_encoding') && mb_check_encoding($basename, 'UTF-8')
            ? $basename
            : (function_exists('mb_convert_encoding')
                ? mb_convert_encoding($basename, 'UTF-8', 'ISO-8859-1')
                : utf8_encode($basename));

$mime = function_exists('mime_content_type') ? @mime_content_type($f) : null;
if (!$mime) $mime = 'application/octet-stream';

header("Content-Type: $mime");
header('Content-Disposition: attachment; filename="' . $ascii . '"; '
     . "filename*=UTF-8''" . rawurlencode($utf8));
header('Content-Length: ' . filesize($f));
header('Cache-Control: private, max-age=0');
header('X-Content-Type-Options: nosniff');
readfile($f);
