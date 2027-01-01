<?php
/* Link previews: what a page of the site is, for Discord, Slack and friends (index.php for clean addresses, share.php
   for the older share links). Only public things: a members-only board's mail is described as the site itself. */

/**
 * Can pages have clean addresses (/kill/123)? The web server must send them to index.php: Apache does (.htaccess,
 * mod_rewrite), and IIS only with Microsoft's URL Rewrite module. Without it, pages keep their #/ addresses.
 * 'clean_urls' => false in config.php turns them off.
 */
function clean_urls(): bool {
    static $ok = null;
    return $ok ??= cfg('clean_urls', true) !== false && (PHP_OS_FAMILY !== 'Windows' || is_file((getenv('windir') ?: 'C:\\Windows') . '\\system32\\inetsrv\\rewrite.dll'));
}
/** The address of a page of the main site, for links that leave it (Discord posts, saved fits): "/kill/123". */
function page_url(string $route): string {
    return rtrim((string)cfg('site_url', ''), '/') . (clean_urls() ? '/' : '/#/') . ltrim($route, '/#');
}
/** A page address ("/kill/123", "/battle/30000142-1700000000?swap=…") as it is safe to use, or "/" for anything odd. */
function share_path(string $p): string {
    $path = '/' . ltrim($p, '/#');
    return preg_match('~^/[\w\-/?=&,:.%|]*$~', $path) && strlen($path) <= 600 ? $path : '/';
}
/** ['title', 'desc', 'image' (or null), 'big' (a wide picture)] for a page address from share_path(). */
function share_meta(string $path): array {
    $site = site_name();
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
        } elseif ($what === 'wrapped' && (($parts[1] ?? '') === 'eve' || !isset($parts[1]) && !site_current() && eve_wrapped_banner())) {
            $w = eve_wrapped((int)($parts[2] ?? eve_wrapped_banner()));   // the plain address is all of EVE's too, 1 to 7 January
            $title = "All of EVE: {$w['year']} Wrapped";
            $desc = number_format($w['kills']) . ' kills · ' . isk_text($w['isk']) . ' ISK destroyed' . (isset($w['system']) ? ' · deadliest system: ' . $w['system']['name'] : '') . ". On $site.";
            if ($w['best']) { $image = "$img/types/{$w['best']['ship']['id']}/render?size=512"; $big = true; }
        } elseif ($what === 'wrapped' && in_array($parts[1] ?? 'me', ['me', ''], true)) {
            // the address everyone can use: it opens your own once you're logged in
            $title = ((int)($parts[2] ?? 0) ?: (int)gmdate('Y') - (gmdate('n') === '12' ? 0 : 1)) . ' Wrapped';
            $desc = "Your year in EVE: kills, losses and ships. Log in to see yours on $site.";
        } elseif ($what === 'wrapped' && $id) {
            $y = (int)($parts[2] ?? gmdate('Y'));
            $w = wrapped_build($id, $y);
            $title = "{$w['name']}: $y Wrapped";
            $bits = [number_format($w['kills']) . ' kills', isk_text($w['isk']) . ' ISK destroyed'];
            if ($w['ships']) $bits[] = 'ship of the year: ' . $w['ships'][0]['name'];
            if (isset($w['system'])) $bits[] = 'hunted in ' . $w['system']['name'];
            $desc = implode(' · ', $bits) . ". On $site.";
            $image = $w['ships'] ? "$img/types/{$w['ships'][0]['id']}/render?size=512" : "$img/characters/$id/portrait?size=256";
            $big = (bool)$w['ships'];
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
    return ['title' => $title, 'desc' => $desc, 'image' => $image, 'big' => $big];
}
