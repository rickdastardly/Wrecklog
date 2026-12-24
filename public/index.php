<?php
require __DIR__ . '/boot.php';
dt_gate('page');   // downtime: visitors get the status page, nothing else runs
session_boot();
register_shutdown_function(fn() => req_log('page'));
$site = htmlspecialchars(site_name());
// asset version: the release plus the files' own timestamps, so an update from GitHub that changes app.js
// without a new release number still gets a fresh URL past browsers, the service worker and Cloudflare
$v = substr(md5(WL_VERSION . implode(',', array_map(fn($f) => (string)@filemtime(__DIR__ . "/assets/$f"), array_merge(['app.js', 'app.css', 'viewer.js', 'scene.js', 'fitstats.js'], array_map(fn($p) => 'i18n/' . basename($p), glob(__DIR__ . '/assets/i18n/*.json') ?: []))))), 0, 8);
// the page shell is tiny and says whose board this is: never keep a copy anywhere
header('Cache-Control: no-cache, private');
header('Vary: Host');
// Content Security Policy: only Wrecklog's own scripts (and, from jsDelivr, three.js for the 3D viewer and the dogma engine for fitted stats) can run, so even
// if some text slipped past escaping, a script hidden in it would not. Inline scripts carry this page's one-time nonce.
$nonce = base64_encode(random_bytes(16));
$mainO = rtrim((string)cfg('site_url', ''), '/');
$mainO = preg_match('~^https?://[^/\s]+$~', $mainO) ? ' ' . $mainO : '';
header("Content-Security-Policy: default-src 'self'; script-src 'self'$mainO 'nonce-$nonce' https://cdn.jsdelivr.net https://static.cloudflareinsights.com 'wasm-unsafe-eval'; "
    . "style-src 'self'$mainO 'unsafe-inline' https://fonts.googleapis.com; font-src 'self'$mainO https://fonts.gstatic.com data:; "
    . "img-src 'self'$mainO data: blob: https://images.evetech.net https://web.ccpgamescdn.com https://images.ctfassets.net https://content.eveonline.com; "
    . "connect-src 'self'$mainO blob: data: https://cdn.jsdelivr.net https://cloudflareinsights.com; worker-src 'self' blob:; manifest-src 'self'; "
    . "object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
if (str_starts_with((string)cfg('site_url', ''), 'https://')) header('Strict-Transport-Security: max-age=31536000');
// hosted boards load Wrecklog's own files from the main site, so every board shares one cached copy
// in Cloudflare and in browsers; a new subdomain never starts with an empty cache
$A = '';
// a hosted board's own subdomain: its name and logo instead of Wrecklog's
$hs = site_current();
if ($hs) $A = htmlspecialchars(rtrim((string)cfg('site_url', ''), '/') . '/');
if ($hs && isset($hs['missing'])) {
    http_response_code(404);
    $main = htmlspecialchars(rtrim((string)cfg('site_url', ''), '/'));
    $slug = htmlspecialchars($hs['missing']);
    $msg = !empty($hs['off'])
        ? "<h1>This board is switched off</h1><p>The killboard at <b>$slug</b> has been suspended by the site admin." . ($hs['note'] !== '' ? ' Reason: ' . htmlspecialchars($hs['note']) : '') . '</p>'
        : "<h1>No killboard here yet</h1><p>Nothing is set up at <b>$slug</b>. If you lead an alliance or corporation, you can ask for this address.</p>";
    echo "<!DOCTYPE html><html lang=\"en\"><head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width, initial-scale=1\"><title>No killboard here</title><link rel=\"stylesheet\" href=\"{$A}assets/app.css?v=$v\"></head><body><main class=\"wrap nohost\">$msg<p><a class=\"btn pri\" href=\"$main/#/getkb\">Get a killboard</a> <a class=\"btn\" href=\"$main/\">Go to $site</a></p></main></body></html>";
    exit;
}
// Clean page addresses (…/kill/123). The web server's rewrite rule (web.config on IIS, .htaccess on Apache) sends
// them here as ?_r=kill/123; anything that isn't one of the site's pages is a plain 404. <base> below keeps every
// relative address in the page (assets/, api.php) pointing at the site's folder, whatever page the address names.
const APP_ROUTES = ['kill', 'kills', 'character', 'corporation', 'alliance', 'ranks', 'add', 'admin', 'battle', 'battles', 'campaign', 'campaigns',
    'compare', 'corp', 'getkb', 'item', 'me', 'region', 'report', 'scan', 'search', 'ship', 'system', 'war', 'wars', 'watch', 'wrapped'];
$route = '/';
if (isset($_GET['_r'])) {
    $r = trim((string)$_GET['_r'], '/');
    if (!in_array(explode('/', $r)[0], APP_ROUTES, true)) { http_response_code(404); header('Content-Type: text/html; charset=utf-8'); readfile(__DIR__ . '/404.html'); exit; }
    $qs = $_GET; unset($qs['_r']);
    $route = share_path($r . ($qs ? '?' . http_build_query($qs) : ''));
}
$basePath = $hs ? '/' : rtrim((string)parse_url((string)cfg('site_url', ''), PHP_URL_PATH), '/') . '/';
$hp = $hs ? site_public($hs) : null;
$brand = $site;
if ($hp) $site = htmlspecialchars($hp['name']);
$logo = $hp ? ($hp['logo'] ?: 'https://images.evetech.net/' . ($hp['kind'] === 'alliance' ? 'alliances' : 'corporations') . '/' . $hp['id'] . '/logo?size=64') : null;
// theme and background: the board's own, or the main site's. Every value in it was checked when it was saved (looks.php)
$look = $hp ? $hp['look'] : look_body(main_look());
// the visitor's own theme from Display settings (a cookie), if it's a free one or they have unlocked the faction themes.
// It replaces the site's colours for them; the background picture stays as the site's admins chose it.
// Their own animated scene too. Both can be saved on their login, so they follow them to every board.
$who = $hs ? board_viewer($hs) : current_user();
$pt = viewer_theme($who); $ps = viewer_scene($who);
if ($pt || $ps !== null) {
    $raw = $hs ? site_settings($hs) : main_look();
    $look = look_body(($pt ? ['theme' => $pt, 'accent' => ''] : []) + ($ps !== null ? ['scene' => $ps] : []) + $raw);
}
$tfont = THEME_FONTS[$look['theme']] ?? '';
// the main site's icon: an uploaded one from Site admin, or Wrecklog's own (a wreck with loot in it)
$icon = $hp ? null : main_icon_url();
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<base href="<?= htmlspecialchars($basePath) ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php
// working out a page's preview reads the mail (or the pilot's record), so it's done for link-preview fetchers only
// (Discord, Slack, Telegram, iMessage…), and kept for 10 minutes; people get the page straight away and it fills in its title
$GLOBALS['WL_SOFT'] = true;   // a page that only reads: its cache save never waits on a busy database (db_soft)
$bot = (bool)preg_match('/bot|facebookexternalhit|embed|preview|slack|discord|telegram|whatsapp|skype|vkshare|mastodon|bluesky|matrix|synapse|iframely/i', (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
$meta = $route !== '/' && $bot ? kv_cached('c:og:' . ($hs ? $_SERVER['HTTP_HOST'] ?? '' : '') . md5($route), 600, fn() => share_meta($route)) : null;
?>
<title><?= $meta ? htmlspecialchars($meta['title']) . ' · ' : '' ?><?= $site ?></title>
<meta name="description" content="<?= $hp ? $site . ': kills and losses, live from EVE Online.' : $site . ': personal and corporation killboards for EVE Online.' ?>">
<?php
// link previews (Discord, Slack, iMessage): for a page address, what that page is (share_meta: the ship that died, the
// pilot's record, the battle); otherwise the site's name, a line about it and its icon. Old …/#/kill/123 links show
// the site's, because browsers never send the part after # to the server.
$base = rtrim((string)cfg('site_url', ''), '/');
$ogImg = $hp ? (string)$logo : ($icon ?: "$base/assets/icons/apple-180.png");
if ($ogImg !== '' && !preg_match('~^https?://~', $ogImg)) $ogImg = "$base/" . ltrim($ogImg, '/');
$origin = $hs && !empty($_SERVER['HTTP_HOST']) ? 'https://' . $_SERVER['HTTP_HOST'] : (string)preg_replace('~^(https?://[^/]+).*$~', '$1', $base);
?>
<meta property="og:site_name" content="<?= $hp ? $site . ' on ' . $brand : $site ?>">
<meta property="og:type" content="website">
<meta property="og:title" content="<?= $meta ? htmlspecialchars($meta['title']) : $site ?>">
<meta property="og:description" content="<?= $meta ? htmlspecialchars($meta['desc']) : ($hp ? $site . ': kills and losses, live from EVE Online.' : $site . ': personal and corporation killboards for EVE Online.') ?>">
<meta property="og:image" content="<?= htmlspecialchars($meta['image'] ?? $ogImg) ?>">
<?php if ($origin !== ''): ?><meta property="og:url" content="<?= htmlspecialchars($origin . $basePath . ltrim($route, '/')) ?>">
<?php endif ?><meta name="twitter:card" content="<?= !empty($meta['big']) ? 'summary_large_image' : 'summary' ?>">
<link rel="preconnect" href="https://images.evetech.net">
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link rel="preconnect" href="https://cdn.jsdelivr.net" crossorigin>
<!-- fonts load without holding up the first paint; text shows in a system font for a moment if they are slow -->
<link rel="preload" as="style" href="https://fonts.googleapis.com/css2?family=Barlow:wght@400;500;600&amp;family=Saira+Semi+Condensed:wght@500;600;700&amp;display=swap" id="wlfont"><noscript><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Barlow:wght@400;500;600&amp;family=Saira+Semi+Condensed:wght@500;600;700&amp;display=swap"></noscript>
<link rel="stylesheet" href="<?= $A ?>assets/app.css?v=<?= $v ?>">
<?php if ($tfont): ?><link rel="stylesheet" href="https://fonts.googleapis.com/css2?<?= htmlspecialchars($tfont) ?>&amp;display=swap" id="wlthf">
<?php endif ?><script nonce="<?= $nonce ?>">/* the visitor's display settings, applied before the page draws so nothing jumps */try{var d=JSON.parse(localStorage.getItem('wl-display')||'{}')||{},h=document.documentElement;if(d.fz)h.classList.add('fz'+d.fz);['cb','hc','dense','rm','nosc'].forEach(function(k){if(d[k])h.classList.add(k)});if(d.tz==='local')h.dataset.tz='local';
/* and their language: the one they picked, else the browser's first one Wrecklog has, else English. The words start loading now */
var L=d.lang||'',ns=navigator.languages||[navigator.language||''];for(var i=0;i<ns.length&&!L;i++){var c=String(ns[i]).slice(0,2).toLowerCase();if(/^(en|de|fr|ru|es|ja|zh|ko)$/.test(c))L=c}
if(L&&L!=='en'&&/^(de|fr|ru|es|ja|zh|ko)$/.test(L)){h.lang=L;window.WL_L10N=fetch('<?= $A ?>assets/i18n/'+L+'.json?v=<?= $v ?>').then(function(r){return r.ok?r.json():null}).catch(function(){return null})}}catch(e){}
/* fonts: switch the preload to a stylesheet once it's in, without holding up the first paint */
/* a picture that fails to load hides quietly (one listener instead of inline onerror, which the security policy forbids); the EVE login button falls back to a plain one */
addEventListener('error',function(e){var t=e.target;if(!(t instanceof HTMLImageElement))return;if(t.dataset.fb){var b=document.createElement('span');b.className='btn pri';b.textContent=t.dataset.fb;t.replaceWith(b)}else t.style.visibility='hidden'},true);
var wf=document.getElementById('wlfont');if(wf){var fl=document.createElement('link');fl.rel='stylesheet';fl.href=wf.href;document.head.appendChild(fl)}</script>
<meta name="theme-color" content="#05070a">
<link rel="manifest" href="manifest.php">
<link rel="alternate" type="application/rss+xml" title="<?= $site ?>: latest kills" href="rss.php">
<link rel="apple-touch-icon" href="<?= $icon ? htmlspecialchars($icon) : $A . 'assets/icons/apple-180.png' ?>">
<meta name="apple-mobile-web-app-capable" content="yes"><meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<link rel="icon" href="<?= $icon ? htmlspecialchars($icon) : "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Cpath d='M5 5h13l-2.5 4 3.5 2 1.5-3.5L27 10v17H5z' fill='none' stroke='%23c8d0d7' stroke-width='2.4' stroke-linejoin='round'/%3E%3Crect x='11' y='14' width='10' height='9' fill='%235fb4d6'/%3E%3C/svg%3E" ?>">
<script type="importmap" nonce="<?= $nonce ?>">{"imports":{"three":"https://cdn.jsdelivr.net/npm/three@0.169.0/build/three.module.js","three/addons/":"https://cdn.jsdelivr.net/npm/three@0.169.0/examples/jsm/"}}</script>
</head>
<body<?= clean_urls() ? ' data-clean="1"' : '' ?> data-theme="<?= htmlspecialchars($look['theme']) ?>"<?= !empty($look['scene']) ? ' data-scene="' . htmlspecialchars($look['scene']) . '"' : '' ?><?= $look['style'] ? ' style="' . htmlspecialchars($look['style']) . '"' : '' ?> class="<?= trim(($hp ? 'hosted ' : '') . $look['class']) ?>"<?= $hp ? ' data-assets="' . $A . '" data-site="' . htmlspecialchars(json_encode($hp, JSON_UNESCAPED_SLASHES)) . '"' : '' ?>>
<div id="bgl" aria-hidden="true"></div><?php if ($dtd = dt_get()): /* planned downtime, or the owner looking round during it: app.js shows a notice */ ?><script type="application/json" id="wldt" nonce="<?= $nonce ?>"><?= json_encode(['start' => (int)$dtd['start'], 'end' => $dtd['end'], 'reason' => $dtd['reason'], 'import' => !empty($dtd['import']), 'down' => dt_active()], JSON_HEX_TAG | JSON_HEX_AMP) ?></script><?php endif ?><a class="skip" href="#main">Skip to content</a>
<header class="top">
 <div class="wrap">
  <?php if ($hp): ?><a class="brand hb" href="#/" translate="no"><img src="<?= htmlspecialchars((string)$logo) ?>" width="40" height="40" alt=""><span><?= $site ?><small>on <?= $brand ?></small></span></a><?php else: ?><a class="brand" href="#/" translate="no"><?php if ($icon): ?><img class="bico<?= main_icon_small() ? ' px' : '' ?>" src="<?= htmlspecialchars($icon) ?>" width="40" height="40" alt=""><?php else: ?><svg class="bico" width="40" height="40" viewBox="0 0 32 32" aria-hidden="true"><path d="M5 5h13l-2.5 4 3.5 2 1.5-3.5L27 10v17H5z" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linejoin="round"/><rect x="11" y="14" width="10" height="9" style="fill:var(--ac)"/></svg><?php endif ?><?= $site ?></a><?php endif ?>
  <nav class="nav" aria-label="Main">
   <a href="#/" data-v="front">Kills</a>
   <a href="#/kills" data-v="kills">Explore</a>
   <a href="#/battles" data-v="battles">Battles</a>
   <a href="#/scan" data-v="scan">Scan</a>
<?php if ($hp): ?>
   <a href="#/<?= $hp['kind'] ?>/<?= $hp['id'] ?>" data-v="<?= $hp['kind'] ?>">Stats and intel</a>
   <a href="#/report" data-v="report">Reports</a>
<?php else: ?>
   <a href="#/ranks" data-v="ranks">Rankings</a>
   <a href="#/campaigns" data-v="campaigns">Campaigns</a>
   <a href="#/getkb" data-v="getkb" hidden id="nav-getkb">Get a killboard</a>
<?php endif ?>
   <a href="#/me" data-v="me" hidden id="nav-me">My board</a>
   <a href="#/corp" data-v="corp" hidden id="nav-corp">Corp board</a>
   <a href="#/watch" data-v="watch" hidden id="nav-watch">Watchlist</a>
  </nav>
  <div class="srch" role="search"><input id="sq" type="search" placeholder="Search pilots, corps, alliances, ships, systems" aria-label="Search" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" enterkeyhint="search"><button class="scx" type="button">Cancel</button><div class="sres" id="sres" hidden></div></div>
  <button class="sbtn" type="button" aria-label="Search" title="Search"><svg width="20" height="20" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="10.5" cy="10.5" r="6.5"/><path d="M15.5 15.5 21 21"/></svg></button>
  <div class="clock" aria-label="EVE time">EVE <b id="clk">--:--</b></div>
  <button class="dspbtn" type="button" data-dsp aria-haspopup="dialog" title="Display settings: text size, colours, contrast, times"><svg width="20" height="20" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M4 7h10M18 7h2M4 17h4M12 17h8"/><circle cx="16" cy="7" r="2.2"/><circle cx="10" cy="17" r="2.2"/></svg><span class="vh">Display settings</span></button>
  <div id="acct"><?php if ($hp): ?><a class="btn" href="<?= htmlspecialchars($hp['main']) ?>/#/<?= $hp['kind'] ?>/<?= $hp['id'] ?>">Full page on <?= $brand ?></a><?php endif ?></div>
 </div>
</header>
<div id="updbar" class="updbar" hidden></div>
<main id="main"><div class="skel">Loading…</div></main>
<footer class="wrap foot">
 <p><?= $site ?> runs on data from zKillboard, EVE-KILL and CCP's ESI. Ship models are EVE Online game assets from EstamelGG's EVE Model Gallery (non-commercial). Ship renders and icons come from CCP's image server.</p>
 <p><button class="lnk" type="button" data-dsp>Display settings</button> · text size, colour-blind friendly colours, high contrast, local times. Press <kbd>?</kbd> for keyboard shortcuts.</p>
 <p>Created by Rick Dastardly · <a href="https://github.com/rickdastardly" rel="noopener">GitHub</a> · <a href="https://gurista.co.uk" rel="noopener">Portfolio</a></p>
 <p id="ver"></p>
 <p>EVE Online and all related logos and assets are trademarks or registered trademarks of CCP hf. This site is not affiliated with or endorsed by CCP.</p>
</footer>
<!-- the 3D viewer and three.js load only when a kill page needs them -->
<script src="<?= $A ?>assets/app.js?v=<?= $v ?>" data-viewer="<?= $A ?>assets/viewer.js?v=<?= $v ?>" data-scene="<?= $A ?>assets/scene.js?v=<?= $v ?>" data-fitstats="<?= $A ?>assets/fitstats.js?v=<?= $v ?>"></script>
<script nonce="<?= $nonce ?>">if ('serviceWorker' in navigator && location.protocol === 'https:') addEventListener('load', () => navigator.serviceWorker.register('sw.js?v=<?= $v ?><?= $A ? '&shared=1' : '' ?>').catch(() => {}));</script>
</body>
</html>
