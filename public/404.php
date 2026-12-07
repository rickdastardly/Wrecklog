<?php
/* IIS shows this for addresses that don't exist (see web.config). A hosted board's address that isn't set up gets the
   same "no killboard here" page the front page gives; anything else gets the plain page. */
http_response_code(404);
header('Cache-Control: no-store');
try {
    require __DIR__ . '/boot.php';
    $hs = site_current();
    if ($hs && isset($hs['missing'])) { require __DIR__ . '/index.php'; exit; }
} catch (Throwable $e) {
    error_log('404 page: ' . $e->getMessage());
}
header('Content-Type: text/html; charset=utf-8');
readfile(__DIR__ . '/404.html');
