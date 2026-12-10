<?php
/* Shareable links with previews. share.php?p=/kill/123 tells Discord, Slack and friends what the page is
   (title, a line of detail, a picture), then sends people on to the page itself. */
require __DIR__ . '/boot.php';
dt_gate('other');
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: public, max-age=300');
header('X-Content-Type-Options: nosniff');

$site = site_name();
$path = '/' . ltrim((string)($_GET['p'] ?? '/'), '/#');
if (!preg_match('~^/[\w\-/?=&,:.%|]*$~', $path) || strlen($path) > 600) $path = '/';
[$route, $qs] = array_pad(explode('?', $path, 2), 2, '');
$parts = array_values(array_filter(explode('/', $route)));
parse_str($qs, $q);
$img = 'https://images.evetech.net';
$title = $site; $desc = 'EVE Online killboard: kills, losses, battle reports and intel.'; $image = null; $big = false;

try {
    [$what, $id] = [$parts[0] ?? '', (int)($parts[1] ?? 0)];
    if ($what === 'kill' && $id) {
        $k = kill_page($id, null);
        if ($k && empty($k['denied'])) {
            $v = $k['victim']; $who = $v['char']['name'] ?? $v['corp']['name'] ?? 'Someone';
            $title = "{$k['ship']['name']} destroyed · " . isk_text($k['value']['total']) . ' ISK';
            $fb = $k['attackers'][0] ?? null;
            $desc = "$who" . (isset($v['corp']['name']) && isset($v['char']) ? " ({$v['corp']['name']})" : '') . " lost a {$k['ship']['name']} in " . ($k['sys']['name'] ?? '?')
                . ' (' . number_format($k['sys']['sec'] ?? 0, 1) . ', ' . ($k['sys']['region'] ?? '') . ') on ' . gmdate('Y-m-d H:i', $k['t']) . ' EVE. '
                . ($fb && $fb['char'] ? "Final blow {$fb['char']['name']}" . ($fb['ship'] ? " in a {$fb['ship']['name']}" : '') . ', ' : '')
                . count($k['attackers']) . ' involved.' . ($k['tags'] ? ' ' . implode(' · ', $k['tags']) . '.' : '');
            $image = "$img/types/{$k['ship']['id']}/render?size=512"; $big = true;
        }
    } elseif (in_array($what, ['character', 'corporation', 'alliance'], true) && $id) {
        $e = entity_info($what, $id);
        if ($e) {
            $s = stat_box($what, $id)['all'];
            $title = $e['name'] . ($e['ticker'] ? " [{$e['ticker']}]" : '');
            $desc = number_format($s['ships']['d']) . ' kills, ' . number_format($s['ships']['l']) . ' losses · ' . isk_text($s['isk']['d']) . ' ISK destroyed'
                . ($s['isk']['eff'] !== null ? " · {$s['isk']['eff']}% efficiency" : '') . ($s['ships']['rd'] ? " · ranked #{$s['ships']['rd']} by kills" : '') . ". On $site.";
            $image = $what === 'character' ? "$img/characters/$id/portrait?size=256" : "$img/{$what}s/$id/logo?size=256";
        }
    } elseif ($what === 'battle') {
        $swap = array_filter(array_map('intval', explode(',', (string)($q['swap'] ?? ''))));
        $b = ($parts[1] ?? '') === 'custom' ? battle_custom(explode(',', (string)($q['sys'] ?? '')), (int)($q['from'] ?? 0), (int)($q['to'] ?? 0), null, null, null, $swap)
            : (preg_match('/^(\d+)-(\d+)$/', (string)($parts[1] ?? ''), $m) ? battle_report((int)$m[1], (int)$m[2], null, null, null, $swap) : null);
        if ($b) {
            $names = $b['systems'] ? implode(', ', array_column($b['systems'], 'name')) : $b['sys']['name'];
            $side = fn($t) => implode(', ', array_slice(array_column($t['groups'], 'name'), 0, 3)) ?: 'unknown';
            $title = "Battle in $names · {$b['count']} destroyed";
            $desc = gmdate('Y-m-d H:i', $b['start']) . '–' . gmdate('H:i', $b['end']) . ' EVE. ' . $side($b['teams']['A']) . ' lost ' . isk_text($b['teams']['A']['isk']) . ' ISK; '
                . $side($b['teams']['B']) . ' lost ' . isk_text($b['teams']['B']['isk']) . ' ISK.';
            $top = $b['timeline'] ? array_reduce($b['timeline'], fn($c, $k) => !$c || $k['value'] > $c['value'] ? $k : $c) : null;
            if ($top) { $image = "$img/types/{$top['ship']['id']}/render?size=512"; $big = true; }
        }
    } elseif ($what === 'campaign' && $id) {
        $c = camp_get($id);
        if ($c && $c['visibility'] === 'public') {
            $r = camp_report($c);
            $title = $c['name'];
            $desc = ($r['a']['members'][0]['name'] ?? 'Side A') . ' destroyed ' . isk_text($r['a']['isk']) . ' ISK (' . $r['a']['kills'] . ' kills), ' . ($r['b']['members'][0]['name'] ?? 'side B') . ' '
                . isk_text($r['b']['isk']) . ' ISK (' . $r['b']['kills'] . ' kills)' . ($r['a']['eff'] !== null ? ". Efficiency {$r['a']['eff']}%" : '') . '. Since ' . gmdate('Y-m-d', $r['start']) . '.';
            $lead = $r['a']['members'][0] ?? null;
            if ($lead) $image = $lead['kind'] === 'character' ? "$img/characters/{$lead['id']}/portrait?size=256" : "$img/{$lead['kind']}s/{$lead['id']}/logo?size=256";
        }
    } elseif (in_array($what, ['system', 'region', 'ship'], true) && $id) {
        $pg = place_page($what, $id);
        if ($pg) {
            $title = $pg['name'] . ($what === 'system' ? ' (' . number_format($pg['sec'], 1) . ')' : '');
            $desc = number_format($pg['n7']['n']) . ' kills in the last 7 days (' . isk_text($pg['n7']['isk']) . ' ISK), ' . number_format($pg['n30']['n']) . " in 30 days. On $site.";
            if ($what === 'ship') { $image = "$img/types/$id/render?size=512"; $big = true; }
        }
    }
} catch (Throwable $e) { wl_log('share: ' . $e->getMessage()); }

$base = rtrim((string)cfg('site_url', ''), '/');
// nothing of its own to show (a search, a place without a picture): the site's icon, as the front page's preview has
if (!$image) $image = main_icon_url() ?: ($base ? "$base/assets/icons/apple-180.png" : null);
$to = ($base ?: '.') . '/#' . $path;
$self = ($base ?: '.') . '/share.php?p=' . rawurlencode($path);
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
