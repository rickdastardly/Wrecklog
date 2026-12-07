<?php
/* Finds the rest of Wrecklog whether public/ is the web root or its files were copied into public_html. */
foreach ([__DIR__ . '/../src/bootstrap.php', __DIR__ . '/../wrecklog/src/bootstrap.php', __DIR__ . '/../../wrecklog/src/bootstrap.php'] as $wl_boot)
    if (is_file($wl_boot)) { require_once $wl_boot; return; }
http_response_code(500);
exit('Cannot find wrecklog/src/bootstrap.php. Put the wrecklog folder next to your web root (see README.md).');
