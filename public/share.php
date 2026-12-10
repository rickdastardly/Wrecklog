<?php
/* Shareable links with previews. share.php?p=/kill/123 tells Discord, Slack and friends what the page is
   (title, a line of detail, a picture), then sends people on to the page itself. */
require __DIR__ . '/boot.php';
dt_gate('other');
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: public, max-age=300');
header('X-Content-Type-Options: nosniff');

$site = site_name();
$path = share_path((string)($_GET['p'] ?? '/'));
['title' => $title, 'desc' => $desc, 'image' => $image, 'big' => $big] = share_meta($path);

$base = rtrim((string)cfg('site_url', ''), '/');
// nothing of its own to show (a search, a place without a picture): the site's icon, as the front page's preview has
if (!$image) $image = main_icon_url() ?: ($base ? "$base/assets/icons/apple-180.png" : null);
$to = $base . (clean_urls() ? '' : '/#') . $path;   // the page's own address (clean where the server allows)
$self = $base . '/share.php?p=' . rawurlencode($path);
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);
?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8">
<title><?= $h($title) ?> · <?= $h($site) ?></title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="description" content="<?= $h($desc) ?>">
<meta property="og:site_name" content="<?= $h($site) ?>">
<meta property="og:type" content="website">
<meta property="og:title" content="<?= $h($title) ?>">
<meta property="og:description" content="<?= $h($desc) ?>">
<meta property="og:url" content="<?= $h($self) ?>">
<?php if ($image): ?><meta property="og:image" content="<?= $h($image) ?>">
<?php endif ?><meta name="twitter:card" content="<?= $big ? 'summary_large_image' : 'summary' ?>">
<meta name="theme-color" content="#d0533a">
<meta http-equiv="refresh" content="0; url=<?= $h($to) ?>">
<link rel="canonical" href="<?= $h($to) ?>">
</head><body style="background:#05070a;color:#c8d0d7;font:16px system-ui,sans-serif;padding:40px">
<p><a href="<?= $h($to) ?>" style="color:#5fb4d6"><?= $h($title) ?></a></p>
<script>location.replace(<?= json_encode($to) ?>);</script>
</body></html>
