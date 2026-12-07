<?php
/* Trophies: levelled milestones worked out from a pilot's stored killmails. Public, non-NPC mails only. */

const TROPHY_TIER = ['Common', 'Uncommon', 'Rare', 'Epic', 'Legendary'];
const TROPHY_PTS = [10, 25, 50, 100, 200];

/** [key, category, name, what it takes, thresholds, points weight, ship type for the icon] */
function trophy_defs(): array {
    $hull = [1, 10, 50, 250, 1000]; $cap = [1, 5, 25, 100, 250]; $super = [1, 3, 10, 25, 50];
    return [
        ['h_frig', 'Hull hunter', 'Small Fry', 'Destroy frigates', $hull, 1, 587],
        ['h_dessie', 'Hull hunter', 'Destroyer Breaker', 'Destroy destroyers', $hull, 1, 16236],
        ['h_cruiser', 'Hull hunter', 'Cruiser Crusher', 'Destroy cruisers', $hull, 1, 620],
        ['h_bc', 'Hull hunter', 'Battlecruiser Bane', 'Destroy battlecruisers', $hull, 1, 24702],
        ['h_bs', 'Hull hunter', 'Battleship Breaker', 'Destroy battleships', $hull, 1, 638],
        ['h_cap', 'Hull hunter', 'Capital Punishment', 'Destroy carriers, dreadnoughts and force auxiliaries', $cap, 2, 23757],
        ['h_super', 'Hull hunter', 'Super Slayer', 'Destroy supercarriers', $super, 3, 23919],
        ['h_titan', 'Hull hunter', 'Titan Toppler', 'Destroy titans', $super, 4, 671],
        ['h_freighter', 'Hull hunter', 'Cargo Claimer', 'Destroy freighters and jump freighters', $cap, 2, 20185],
        ['h_indy', 'Hull hunter', 'Hauler Harrier', 'Destroy industrials, barges and transports', $hull, 1, 648],
        ['h_struct', 'Hull hunter', 'Structure Wrecker', 'Destroy structures and starbases', $cap, 2, 35832],
        ['h_pod', 'Hull hunter', 'Egg Cracker', 'Destroy capsules', $hull, 1, 670],
        ['kills', 'Combat', 'Wrecking Crew', 'Take part in kills', [10, 100, 1000, 5000, 20000], 1, null],
        ['solo', 'Combat', 'Lone Wolf', 'Get solo kills', [1, 10, 50, 250, 1000], 1, null],
        ['fb', 'Combat', 'Last Word', 'Land final blows', [1, 25, 100, 500, 2500], 1, null],
        ['isk', 'High value', 'ISK Furnace', 'ISK destroyed, all kills together', [1e9, 1e10, 1e11, 1e12, 1e13], 1, null],
        ['big', 'High value', 'Big Game', 'One kill worth this much', [1e9, 1e10, 5e10, 1e11, 5e11], 2, null],
        ['hs', 'Space', 'Highsec Menace', 'Kills in high-sec', [10, 100, 500, 2500, 10000], 1, null],
        ['ls', 'Space', 'Lowsec Regular', 'Kills in low-sec', [10, 100, 500, 2500, 10000], 1, null],
        ['ns', 'Space', 'Null Roamer', 'Kills in null-sec', [10, 100, 500, 2500, 10000], 1, null],
        ['wh', 'Space', 'Hole Dweller', 'Kills in wormhole space', [10, 100, 500, 2500, 10000], 1, null],
        ['pv', 'Space', 'Pochven Raider', 'Kills in Pochven', [10, 100, 500, 2500], 1, null],
        ['systems', 'Space', 'Globetrotter', 'Kills in different systems', [10, 50, 150, 400, 1000], 1, null],
        ['tz', 'Special', 'Around the Clock', 'Kills in the AU, RU, EU, US East and US West timezones', [2, 3, 4, 5], 1, null],
        ['david', 'Special', 'Out of Your League', 'Solo kills on capitals, supers or titans', [1, 5, 25], 4, null],
        ['blob', 'Special', 'Part of the Blob', 'Kills with 100 or more pilots on the mail', [1, 10, 100], 1, null],
        ['lost', 'Battle scars', 'Ships Are Ammo', 'Lose ships', [1, 10, 100, 500, 2500], 0, null],
        ['lpod', 'Battle scars', 'Pod Express', 'Lose capsules', [1, 10, 100], 0, null],
        ['lbig', 'Battle scars', 'Expensive Lesson', 'One loss worth this much', [1e9, 1e10, 1e11], 0, null],
        ['concord', 'Battle scars', 'Police Record', 'Get destroyed by CONCORD', [1, 10], 0, null],
        ['outnum', 'Battle scars', 'Outnumbered', 'Die to 50 or more pilots', [1, 10, 100], 0, null],
    ];
}

function trophies(int $char): array {
    $key = "troph:$char";
    $c = kv_get($key);
    if ($c && $c['at'] > time() - 21600) return $c['d'];
    $vic = INV_CHAR * 4 + ROLE_VICTIM;
    $rows = db_all('SELECT i.r, k.id, k.ship_type_id, k.value, k.solo, k.system_id, k.n_att, k.t FROM inv i JOIN killmails k ON k.id = i.kid
        WHERE i.eid = ? AND i.r IN (?, ?, ?) AND k.public = 1 AND k.npc = 0', [$char, INV_CHAR * 4 + ROLE_ATT, INV_CHAR * 4 + ROLE_FB, $vic]);
    $sys = [];
    foreach (db_all('SELECT id, sec, region_id FROM systems') as $s) $sys[(int)$s['id']] = [(float)$s['sec'], (int)$s['region_id']];
    $n = array_fill_keys(array_column(trophy_defs(), 0), 0);
    $seenSys = []; $tz = []; $lossIds = []; $kills = [];
    foreach ($rows as $r) {
        $id = (int)$r['id']; $t = (int)$r['t']; $cls = hull_class_of((int)$r['ship_type_id']); $val = (float)$r['value'];
        if ((int)$r['r'] === $vic) {
            unset($kills[$id]);   // a pilot can be on both sides of one mail (rare); it's a loss
            $n['lost']++; $lossIds[] = $id;
            if ($cls === 'pod') $n['lpod']++;
            $n['lbig'] = max($n['lbig'], $val);
            if ((int)$r['n_att'] >= 50) $n['outnum']++;
            continue;
        }
        $kills[$id] = $r;
        if ((int)$r['r'] === INV_CHAR * 4 + ROLE_FB) $n['fb']++;
    }
    foreach ($kills as $id => $r) {
        $t = (int)$r['t']; $cls = hull_class_of((int)$r['ship_type_id']); $val = (float)$r['value']; $sid = (int)$r['system_id'];
        $n['kills']++; $n['isk'] += $val; $n['big'] = max($n['big'], $val);
        if ((int)$r['solo']) $n['solo']++;
        if ($cls && isset($n["h_$cls"])) $n["h_$cls"]++;
        if ((int)$r['solo'] && in_array($cls, ['cap', 'super', 'titan'], true)) $n['david']++;
        if ((int)$r['n_att'] >= 100) $n['blob']++;
        $seenSys[$sid] = 1;
        if ($sid >= 31000000 && $sid < 32000000) $n['wh']++;
        elseif (isset($sys[$sid])) {
            [$sec, $reg] = $sys[$sid];
            if ($reg === 10000070) $n['pv']++; elseif ($sec >= 0.45) $n['hs']++; elseif ($sec > 0) $n['ls']++; else $n['ns']++;
        }
        $h = intdiv($t % 86400, 3600);
        foreach (TZ_HOURS as $z => [$a, $b]) if ($a < $b ? ($h >= $a && $h < $b) : ($h >= $a || $h < $b)) $tz[$z] = 1;
    }
    $n['systems'] = count($seenSys); $n['tz'] = count($tz);
    foreach (array_chunk($lossIds, 500) as $chunk)
        $n['concord'] += (int)db_val('SELECT COUNT(DISTINCT kid) FROM inv WHERE eid = ' . CONCORD_CORP . ' AND r IN (' . (INV_CORP * 4) . ',' . (INV_CORP * 4 + 1) . ') AND kid IN (' . implode(',', $chunk) . ')');

    $out = []; $points = 0; $levels = 0; $maxLevels = 0;
    foreach (trophy_defs() as [$k, $cat, $name, $desc, $th, $w, $icon]) {
        $have = $n[$k]; $lvl = 0;
        foreach ($th as $i => $need) if ($have >= $need) $lvl = $i + 1;
        $pts = 0; for ($i = 0; $i < $lvl; $i++) $pts += TROPHY_PTS[$i] * $w;
        $points += $pts; $levels += $lvl; $maxLevels += count($th);
        $out[] = ['key' => $k, 'cat' => $cat, 'name' => $name, 'desc' => $desc, 'have' => $have, 'levels' => $th, 'level' => $lvl, 'max' => count($th),
            'next' => $th[$lvl] ?? null, 'prev' => $lvl ? $th[$lvl - 1] : 0, 'tier' => $lvl ? TROPHY_TIER[min(4, $lvl - 1 + (count($th) < 5 ? 5 - count($th) : 0))] : null,
            'points' => $pts, 'isk' => in_array($k, ['isk', 'big', 'lbig'], true), 'icon' => $icon, 'scar' => $cat === 'Battle scars'];
    }
    $d = ['points' => $points, 'levels' => $levels, 'maxLevels' => $maxLevels, 'earned' => count(array_filter($out, fn($x) => $x['level'] > 0)), 'total' => count($out), 'list' => $out, 'ready' => stat_ready()['ready']];
    kv_set($key, ['at' => time(), 'd' => $d]);
    return $d;
}
