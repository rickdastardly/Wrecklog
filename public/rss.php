<?php
/* RSS feeds of public kills: rss.php (everything), rss.php?kind=character&id=123 (also corporation, alliance,
   system, region, ship), and &side=kills or &side=losses for pilots, corps and alliances. */
require __DIR__ . '/boot.php';
header('Content-Type: application/rss+xml; charset=utf-8');
header('Cache-Control: public, max-age=120');
header('Vary: Host');
$kind = (string)($_GET['kind'] ?? ''); $id = max(0, (int)($_GET['id'] ?? 0)); $side = (string)($_GET['side'] ?? 'all');
$site = (string)cfg('site_name', 'Wrecklog'); $base = rtrim((string)cfg('site_url', ''), '/');
$title = "$site: latest kills"; $page = '/';
$hs = site_current();
if ($hs && !isset($hs['missing']) && site_settings($hs)['visibility'] === 'members') { http_response_code(403); exit; }
if ($hs && !isset($hs['missing'])) { $hp = site_public($hs); $site = $hp['name']; $base = $hp['url']; if (!$kind) { $kind = $hs['kind']; $id = (int)$hs['eid']; } }
try {
    if (isset(ENT_COL[$kind]) && $id) {
        $e = entity_info($kind, $id);
        $side = in_array($side, ['kills', 'losses'], true) ? $side : 'all';
        $rows = $e ? entity_kills($kind, $id, $side, '', 0, false, 30) : [];
        $title = "$site: " . ($e['name'] ?? $id) . ($side === 'kills' ? ' kills' : ($side === 'losses' ? ' losses' : ''));
        $page = "/$kind/$id";
    } elseif (in_array($kind, ['system', 'region', 'ship'], true) && $id) {
        $rows = array_slice(where_rows($kind, $id, 0), 0, 30);
        $pg = place_page($kind, $id);
        $title = "$site: " . ($pg['name'] ?? $id); $page = "/$kind/$id";
    } else $rows = feed(0, '', 30);
} catch (Throwable $e) { $rows = []; }
$x = fn($s) => htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES);
echo '<?xml version="1.0" encoding="UTF-8"?>', "\n";
?><rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom"><channel>
<title><?= $x($title) ?></title>
<link><?= $x($base . '/#' . $page) ?></link>
<description><?= $x("Killmails from $site") ?></description>
<atom:link href="<?= $x($base . '/rss.php' . ($_SERVER['QUERY_STRING'] ?? '' ? '?' . $_SERVER['QUERY_STRING'] : '')) ?>" rel="self" type="application/rss+xml"/>
<?php foreach ($rows as $k):
    $who = $k['v']['char']['name'] ?? $k['v']['corp']['name'] ?? 'Unknown';
    $t = ($k['loss'] === true ? 'Loss: ' : ($k['loss'] === false ? 'Kill: ' : '')) . "{$k['ship']['name']} · $who · " . isk_text($k['value']) . ' ISK';
    $d = "$who lost a {$k['ship']['name']} in " . ($k['sys']['name'] ?? '?') . ' (' . ($k['sys']['region'] ?? '') . '). Final blow ' . ($k['fb']['char']['name'] ?? 'NPC') . ", {$k['n']} involved.";
    $link = $base . '/share.php?p=' . rawurlencode('/kill/' . $k['id']); ?>
<item><title><?= $x($t) ?></title><link><?= $x($link) ?></link><guid isPermaLink="false">kill-<?= (int)$k['id'] ?></guid><pubDate><?= gmdate('D, d M Y H:i:s', $k['t']) ?> +0000</pubDate><description><?= $x($d) ?></description><enclosure url="<?= $x("https://images.evetech.net/types/{$k['ship']['id']}/render?size=128") ?>" type="image/png" length="0"/></item>
<?php endforeach ?>
</channel></rss>
