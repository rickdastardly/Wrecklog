<?php
/* An uploaded background picture (main site or a hosted board). Served from the main address with a long cache,
   so every board and visitor shares one copy. Only pictures Wrecklog checked on upload are ever stored. */
require __DIR__ . '/boot.php';
$f = (string)($_GET['f'] ?? '');
$path = WL_ROOT . '/data/backgrounds/' . basename($f);
if (!preg_match('/^[\w-]+\.(jpg|png|webp)$/', $f) || !is_file($path)) { http_response_code(404); header('Cache-Control: no-store'); exit; }
header('Content-Type: ' . ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][pathinfo($f, PATHINFO_EXTENSION)]);
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'");
header('Access-Control-Allow-Origin: *');
header('Cache-Control: public, max-age=31536000, immutable');   // each upload gets a new file name
header('Content-Length: ' . filesize($path));
readfile($path);
