<?php
/* Scan: paste local chat or D-Scan, see who and what is there.
   Local: each pilot's corp and alliance (fresh from ESI) and what they have done lately, from the kills stored here.
   D-Scan: ships counted by class, what is on grid, and the things that change a fight (capitals, dictors, logistics).
   Each scan keeps a short link for a week (kv scan:<id>), so it can be passed round a fleet. */

const SCAN_MAX_PILOTS = 500;
const SCAN_MAX_LINES = 1500;
const SCAN_DAYS = 30;
const SCAN_KEEP = 7 * 86400;
const SCAN_GRID_KM = 10000;   // closer than this counts as on grid
const SCAN_FLAGS = [
    'Capitals' => ['Carrier', 'Dreadnought', 'Lancer Dreadnought', 'Force Auxiliary', 'Supercarrier', 'Titan', 'Capital Industrial Ship', 'Jump Freighter', 'Freighter'],
    'Interdiction' => ['Interdictor', 'Heavy Interdiction Cruiser'],
    'Logistics' => ['Logistics', 'Logistics Frigate', 'Force Auxiliary'],
    'Recons and cynos' => ['Force Recon Ship', 'Combat Recon Ship', 'Recon Ship', 'Black Ops', 'Covert Ops'],
];

/** Lines of pasted text: local (one name a line) or D-Scan (tab-separated columns). */
function scan_kind(string $text): array {
    $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $text)), fn($l) => $l !== ''));
    $lines = array_slice($lines, 0, SCAN_MAX_LINES);
    $tabbed = count(array_filter($lines, fn($l) => str_contains($l, "\t")));
    return [$lines && $tabbed >= count($lines) / 2 ? 'dscan' : 'local', $lines];
}

/** Save a scan's text and give it a short id. */
function scan_save(string $text): array {
    [$kind, $lines] = scan_kind($text);
    if (!$lines) throw new RuntimeException('Paste the pilots from local chat, or the results of a directional scan.');
    $id = '';
    $abc = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    for ($i = 0; $i < 9; $i++) $id .= $abc[random_int(0, strlen($abc) - 1)];
    kv_set('scan:' . $id, ['kind' => $kind, 'lines' => $lines, 'at' => time()]);
    return ['id' => $id] + scan_run($kind, $lines, time());
}
/** A saved scan, worked out again (pilots' activity moves on; the pasted list does not). */
function scan_get(string $id): array {
    if (!preg_match('/^[A-Za-z0-9]{6,12}$/', $id)) throw new RuntimeException('Not a scan link.');
    $s = kv_get('scan:' . $id);
    if (!$s || $s['at'] < time() - SCAN_KEEP) { if ($s) db_q('DELETE FROM kv WHERE k = ?', ['scan:' . $id]); throw new RuntimeException('This scan has expired. Scans are kept for a week.'); }
    $c = kv_get('scanres:' . $id);
    if ($c && $c['at'] > time() - 300) return $c['d'];
    $d = ['id' => $id] + scan_run($s['kind'], $s['lines'], (int)$s['at']);
    kv_set('scanres:' . $id, ['at' => time(), 'd' => $d]);
    return $d;
}
function scan_run(string $kind, array $lines, int $at): array {
    return ['kind' => $kind, 'at' => $at] + ($kind === 'dscan' ? scan_dscan($lines) : scan_local($lines));
}
/** Old scans go after a week, and the per-minute counters that limit scanning go once their minute is over (from the sync job). */
function scan_prune(): void {
    $now = intdiv(time(), 60);
    foreach (db_all("SELECT k FROM kv WHERE k LIKE 'scanrl:%'") as $r) if ((int)substr(strrchr($r['k'], ':'), 1) < $now) db_q('DELETE FROM kv WHERE k = ?', [$r['k']]);
    foreach (db_all("SELECT k, v FROM kv WHERE k LIKE 'scan:%'") as $r) {
        $v = json_decode($r['v'], true);
        if (($v['at'] ?? 0) < time() - SCAN_KEEP) { db_q('DELETE FROM kv WHERE k = ?', [$r['k']]); db_q('DELETE FROM kv WHERE k = ?', ['scanres:' . substr($r['k'], 5)]); }
    }
}

/* ---------- local ---------- */
function scan_local(array $lines): array {
    $names = [];
    foreach ($lines as $l) { $n = trim(preg_replace('/\s+/', ' ', $l)); if (preg_match("/^[A-Za-z0-9 '.\-]{3,37}$/", $n)) $names[strtolower($n)] = $n; }
    $names = array_slice($names, 0, SCAN_MAX_PILOTS, true);
    if (!$names) throw new RuntimeException('No pilot names found. In local chat, select the pilots in the member list, copy, and paste them here.');
    // names to IDs: what is stored here first, ESI for the rest
    $ids = [];
    $in = implode(',', array_fill(0, count($names), '?'));
    foreach (db_all("SELECT id, name FROM names WHERE cat = 'character' AND LOWER(name) IN ($in)", array_keys($names)) as $r) $ids[strtolower($r['name'])] = (int)$r['id'];
    $miss = array_values(array_diff_key($names, $ids));
    foreach (array_chunk($miss, 500) as $chunk) {
        $r = esi('POST', '/universe/ids', $chunk);
        foreach ($r['characters'] ?? [] as $c) {
            $ids[strtolower($c['name'])] = (int)$c['id'];
            db_upsert('names', ['id' => (int)$c['id'], 'cat' => 'character', 'name' => $c['name']], ['id']);
        }
    }
    $unknown = array_values(array_diff_key($names, $ids));
    $cids = array_values($ids);
    // corp and alliance as of now
    $aff = [];
    foreach (array_chunk($cids, 1000) as $chunk) foreach ((array)esi('POST', '/characters/affiliation', $chunk) as $a) if (isset($a['character_id'])) $aff[(int)$a['character_id']] = [(int)$a['corporation_id'], (int)($a['alliance_id'] ?? 0)];
    foreach ($cids as $c) if (!isset($aff[$c])) { $n = db_one('SELECT corp_id, ally_id FROM names WHERE id = ?', [$c]); $aff[$c] = [(int)($n['corp_id'] ?? 0), (int)($n['ally_id'] ?? 0)]; }
    // what they have done lately, from the kills stored here
    $act = [];
    if ($cids) {
        $pin = implode(',', $cids);
        foreach (db_all("SELECT i.eid, CASE WHEN i.r % 4 = " . ROLE_VICTIM . " THEN 1 ELSE 0 END lost, COUNT(*) n, COALESCE(SUM(k.value),0) v, SUM(CASE WHEN k.solo = 1 THEN 1 ELSE 0 END) solo, MAX(i.kid) lastkid
            FROM inv i JOIN killmails k ON k.id = i.kid WHERE i.eid IN ($pin) AND k.t >= ? AND k.npc = 0 GROUP BY i.eid, lost", [time() - SCAN_DAYS * 86400]) as $r) {
            $a = &$act[(int)$r['eid']];
            $a[$r['lost'] ? 'l' : 'k'] = (int)$r['n']; $a[$r['lost'] ? 'lisk' : 'isk'] = (float)$r['v'];
            if (!$r['lost']) $a['solo'] = (int)$r['solo'];
            $a['lastkid'] = max($a['lastkid'] ?? 0, (int)$r['lastkid']);
            unset($a);
        }
    }
    // where each was last seen, and in what
    $lastk = array_values(array_unique(array_filter(array_map(fn($a) => $a['lastkid'] ?? 0, $act))));
    $km = [];
    if ($lastk) foreach (db_all('SELECT * FROM killmails WHERE id IN (' . implode(',', $lastk) . ')') as $k) $km[(int)$k['id']] = $k;
    $shipOf = []; $sys = [];
    foreach ($act as $cid => $a) {
        $k = $km[$a['lastkid'] ?? 0] ?? null; if (!$k) continue;
        $ship = 0;
        if ((int)$k['v_char'] === $cid) $ship = (int)$k['ship_type_id'];
        else foreach (km_unpack($k)['attackers'] ?? [] as $at) if ((int)($at['character_id'] ?? 0) === $cid) { $ship = (int)($at['ship_type_id'] ?? 0); break; }
        $shipOf[$cid] = $ship; $sys[(int)$k['system_id']] = 1;
    }
    $tm = types_map(array_values($shipOf));
    $si = []; foreach (array_keys($sys) as $s) $si[$s] = system_info($s);
    $orgs = []; foreach ($aff as [$co, $al]) { if ($co) $orgs[] = $co; if ($al) $orgs[] = $al; }
    $nm = names_map(array_merge($cids, $orgs));
    $tick = [];
    if ($orgs) foreach (db_all('SELECT id, ticker FROM names WHERE id IN (' . implode(',', array_unique($orgs)) . ')') as $r) $tick[(int)$r['id']] = $r['ticker'];
    $ref = fn($id) => $id ? ['id' => $id, 'name' => $nm[$id] ?? (string)$id, 'ticker' => $tick[$id] ?? null] : null;
    $pilots = []; $groups = [];
    foreach ($cids as $cid) {
        [$co, $al] = $aff[$cid]; $a = $act[$cid] ?? [];
        $k = $km[$a['lastkid'] ?? 0] ?? null; $s = $k ? ($si[(int)$k['system_id']] ?? null) : null; $sh = $shipOf[$cid] ?? 0;
        $kills = $a['k'] ?? 0; $losses = $a['l'] ?? 0;
        $pilots[] = ['id' => $cid, 'name' => $nm[$cid] ?? (string)$cid, 'corp' => $ref($co), 'ally' => $ref($al),
            'k' => $kills, 'l' => $losses, 'isk' => $a['isk'] ?? 0, 'lisk' => $a['lisk'] ?? 0, 'solo' => $a['solo'] ?? 0,
            'last' => $k ? ['t' => (int)$k['t'], 'kill' => (int)$k['id'], 'sys' => $s ? ['id' => (int)$s['id'], 'name' => $s['name'], 'sec' => (float)$s['sec']] : null, 'ship' => $sh ? ['id' => $sh, 'name' => $tm[$sh]['n'] ?? ''] : null] : null];
        $g = $al ? 'alliance:' . $al : 'corporation:' . $co;
        $groups[$g] ??= ['kind' => $al ? 'alliance' : 'corporation', 'id' => $al ?: $co] + ($ref($al ?: $co) ?? []) + ['n' => 0, 'k' => 0];
        $groups[$g]['n']++; $groups[$g]['k'] += $kills;
    }
    usort($pilots, fn($a, $b) => [$b['k'], $b['last']['t'] ?? 0] <=> [$a['k'], $a['last']['t'] ?? 0]);
    $groups = array_values($groups);
    usort($groups, fn($a, $b) => [$b['n'], $b['k']] <=> [$a['n'], $a['k']]);
    return ['pilots' => $pilots, 'groups' => $groups, 'unknown' => $unknown, 'days' => SCAN_DAYS];
}

/* ---------- D-Scan ---------- */
/** "1,234 km", "3.2 AU", "-": kilometres, or null when not known. */
function scan_km(string $d): ?float {
    $d = trim(str_replace(["\u{a0}", ' '], '', $d));
    if (!preg_match('/^([\d.,]+)(km|m|AU)$/i', $d, $m)) return null;
    $n = $m[1];
    // 1,234.5 or 1.234,5: whichever comes last is the decimal mark
    $dot = strrpos($n, '.'); $com = strrpos($n, ',');
    if ($dot !== false && $com !== false) $n = $dot > $com ? str_replace(',', '', $n) : str_replace(['.', ','], ['', '.'], $n);
    elseif ($com !== false) $n = preg_match('/,\d{3}$/', $n) ? str_replace(',', '', $n) : str_replace(',', '.', $n);
    $v = (float)$n;
    return match (strtolower($m[2])) { 'au' => $v * 149597870.7, 'm' => $v / 1000, default => $v };
}
function scan_dscan(array $lines): array {
    $rows = []; $byName = [];
    foreach ($lines as $l) {
        $c = array_map('trim', explode("\t", $l));
        if (count($c) < 2) continue;
        if (ctype_digit($c[0]) && count($c) >= 3) $rows[] = ['tid' => (int)$c[0], 'type' => $c[2], 'km' => scan_km($c[3] ?? '')];
        else { $rows[] = ['tid' => 0, 'type' => $c[1], 'km' => scan_km($c[2] ?? '')]; $byName[strtolower($c[1])] = $c[1]; }
    }
    if (!$rows) throw new RuntimeException('That doesn\'t look like a directional scan. In the scanner window, select the results, copy, and paste them here.');
    // older copies have no type IDs: find them by name
    $tidOf = [];
    if ($byName) {
        $in = implode(',', array_fill(0, count($byName), '?'));
        foreach (db_all("SELECT id, name FROM types WHERE LOWER(name) IN ($in)", array_keys($byName)) as $r) $tidOf[strtolower($r['name'])] = (int)$r['id'];
        $miss = array_values(array_diff_key($byName, $tidOf));
        foreach (array_chunk($miss, 500) as $chunk) foreach ((esi('POST', '/universe/ids', $chunk)['inventory_types'] ?? []) as $t) $tidOf[strtolower($t['name'])] = (int)$t['id'];
    }
    foreach ($rows as &$r) if (!$r['tid']) $r['tid'] = $tidOf[strtolower($r['type'])] ?? 0;
    unset($r);
    $tm = types_map(array_column($rows, 'tid'));
    $ships = []; $other = []; $total = 0; $grid = 0; $known = 0;
    foreach ($rows as $r) {
        $t = $tm[$r['tid']] ?? null;
        if (!$t) continue;
        $cat = $t['c'];
        if ($cat === 6) {
            $total++; if ($r['km'] !== null) { $known++; if ($r['km'] <= SCAN_GRID_KM) $grid++; }
            $g = &$ships[$t['g']]; $g['n'] = ($g['n'] ?? 0) + 1; $g['grid'] = ($g['grid'] ?? 0) + ($r['km'] !== null && $r['km'] <= SCAN_GRID_KM ? 1 : 0);
            $g['types'][$r['tid']] = ($g['types'][$r['tid']] ?? 0) + 1; unset($g);
        } elseif (in_array($cat, [65, 22, 18, 87, 23, 40], true)) {   // structures, deployables, drones, fighters, starbases, sovereignty
            $label = [65 => 'Structures', 22 => 'Deployables', 18 => 'Drones', 87 => 'Fighters', 23 => 'Starbases', 40 => 'Sovereignty'][$cat];
            $o = &$other[$label]; $o['n'] = ($o['n'] ?? 0) + 1; $o['types'][$r['tid']] = ($o['types'][$r['tid']] ?? 0) + 1; unset($o);
        }
    }
    $list = function (array $types) use ($tm) { arsort($types); return array_map(fn($id, $n) => ['id' => $id, 'name' => $tm[$id]['n'] ?? '', 'n' => $n], array_keys($types), $types); };
    $classes = [];
    foreach ($ships as $g => $s) $classes[] = ['group' => $g, 'n' => $s['n'], 'grid' => $s['grid'], 'types' => $list($s['types'])];
    usort($classes, fn($a, $b) => $b['n'] <=> $a['n']);
    $flags = [];
    foreach (SCAN_FLAGS as $label => $groups) {
        $hit = array_values(array_filter($classes, fn($c) => in_array($c['group'], $groups, true)));
        if ($hit) $flags[] = ['label' => $label, 'n' => array_sum(array_column($hit, 'n')), 'types' => array_merge(...array_map(fn($c) => $c['types'], $hit))];
    }
    $others = [];
    foreach ($other as $label => $o) $others[] = ['label' => $label, 'n' => $o['n'], 'types' => $list($o['types'])];
    return ['ships' => $total, 'grid' => $known ? $grid : null, 'classes' => $classes, 'flags' => $flags, 'other' => $others, 'gridKm' => SCAN_GRID_KM];
}
