<?php
/* Web app manifest, so phones can install the site to the home screen. */
require __DIR__ . '/boot.php';
header('Content-Type: application/manifest+json');
header('Cache-Control: public, max-age=600');
header('Vary: Host');
$name = (string)cfg('site_name', 'Wrecklog');
$hs = site_current();
if ($hs && !isset($hs['missing'])) $name = site_public($hs)['name'];
echo json_encode([
    'name' => $name,
    'short_name' => mb_substr($name, 0, 12),
    'description' => "$name: EVE Online killboards and intel.",
    'start_url' => './#/',
    'scope' => './',
    'display' => 'standalone',
    'background_color' => '#05070a',
    'theme_color' => '#05070a',
    'icons' => ($mi = (!$hs || isset($hs['missing'])) ? main_icon_info() : null)
        ? [['src' => $mi['url'], 'sizes' => "{$mi['w']}x{$mi['h']}", 'type' => $mi['mime']]]   // uploaded in Site admin, or the repository's default
        : [
            ['src' => 'assets/icons/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png'],
            ['src' => 'assets/icons/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png'],
            ['src' => 'assets/icons/maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
        ],
    'shortcuts' => [
        ['name' => 'Latest kills', 'url' => './#/'],
        ['name' => 'Watchlist', 'url' => './#/watch'],
    ],
], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
