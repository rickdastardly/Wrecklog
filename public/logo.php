<?php
/* A hosted board's uploaded logo. Served from the main address with a versioned URL, so every board and every
   visitor share one cached copy. Only images the board admin uploaded and Wrecklog checked are ever stored. */
require __DIR__ . '/boot.php';
if (($_GET['main'] ?? '') === 'repo') { $r = icon_repo_default(); $f = $r && !empty($r['file']) ? WL_ROOT . '/data/logos/' . basename($r['file']) : ''; }   // the code's default, shrunk
elseif (!empty($_GET['main'])) { $i = main_icon(); $f = $i ? WL_ROOT . '/data/logos/' . basename($i['file']) : ''; }   // the main site's icon
else {
    $s = db_one('SELECT logo FROM sites WHERE id = ?', [max(0, (int)($_GET['b'] ?? 0))]);
    $f = $s && $s['logo'] ? WL_ROOT . '/data/logos/' . basename($s['logo']) : '';
}
if ($f === '' || !is_file($f)) { http_response_code(404); header('Cache-Control: no-store'); exit; }
$type = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'][pathinfo($f, PATHINFO_EXTENSION)] ?? null;
if (!$type) { http_response_code(404); exit; }
header("Content-Type: $type");
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'");
header('Access-Control-Allow-Origin: *');
header('Cache-Control: public, max-age=31536000, immutable');
header('Content-Length: ' . filesize($f));
readfile($f);
