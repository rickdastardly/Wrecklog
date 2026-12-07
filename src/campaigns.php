<?php
/* Campaigns: two sides, a date range and optionally some systems or regions. The scoreboard counts
   every stored kill where one side shot the other. */

const CAMP_MAX_SIDE = 50;
const CAMP_ATT_R = [0, 1, 4, 5, 8, 9];      // pilot, corp, alliance as attacker or final blow
const CAMP_VIC_R = [2, 6, 10];             // pilot, corp, alliance as victim

function camp_get(int $id): ?array {
    $c = db_one('SELECT * FROM campaigns WHERE id = ?', [$id]);
    if (!$c) return null;
    foreach (['side_a', 'side_b', 'places'] as $k) $c[$k] = json_decode((string)$c[$k], true) ?: [];
    return $c;
}
function camp_can_edit(array $c, ?array $u): bool { return $u && ((int)$c['created_by'] === (int)$u['character_id'] || !empty($u['is_admin'])); }
function camp_can_view(array $c, ?array $u): bool { return $c['visibility'] === 'public' || camp_can_edit($c, $u); }

/** Check and tidy what the form sent. */
function camp_clean(array $in): array {
    $name = trim(mb_substr((string)($in['name'] ?? ''), 0, 120));
    if ($name === '') throw new RuntimeException('Give the campaign a name.');
    $side = function ($list, $label) {
        $out = [];
        foreach ((array)$list as $e) {
            $kind = (string)($e['kind'] ?? ''); $id = (int)($e['id'] ?? 0);
            if (!isset(ENT_COL[$kind]) || $id <= 0) continue;
            if (!entity_info($kind, $id)) throw new RuntimeException("Could not find one of the $label.");
            $out["$kind:$id"] = ['kind' => $kind, 'id' => $id];
        }
        if (!$out) throw new RuntimeException("Add at least one pilot, corporation or alliance to $label.");
        if (count($out) > CAMP_MAX_SIDE) throw new RuntimeException('At most ' . CAMP_MAX_SIDE . " on each side.");
        return array_values($out);
    };
    $a = $side($in['side_a'] ?? [], 'your side'); $b = $side($in['side_b'] ?? [], 'the other side');
    $ak = array_map(fn($e) => $e['id'], $a);
    if (array_intersect($ak, array_map(fn($e) => $e['id'], $b))) throw new RuntimeException('Someone is on both sides.');
    $places = [];
    foreach ((array)($in['places'] ?? []) as $p) {
        $kind = ($p['kind'] ?? '') === 'region' ? 'region' : 'system'; $id = (int)($p['id'] ?? 0);
        if ($id > 0) $places["$kind:$id"] = ['kind' => $kind, 'id' => $id];
    }
    $day = fn($s) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$s) ? strtotime($s . ' 00:00:00 UTC') : null;
    $start = $day($in['start'] ?? '');
    if (!$start) throw new RuntimeException('Pick a start date.');
    $end = $day($in['end'] ?? '');
    if ($end !== null) { $end += 86399; if ($end < $start) throw new RuntimeException('The end date is before the start.'); }
    return ['name' => $name, 'blurb' => trim(mb_substr((string)($in['blurb'] ?? ''), 0, 600)) ?: null, 'side_a' => json_encode($a), 'side_b' => json_encode($b),
        'places' => json_encode(array_values(array_slice($places, 0, 100))), 'start' => $start, 'end_t' => $end, 'visibility' => ($in['visibility'] ?? '') === 'private' ? 'private' : 'public'];
}
function camp_save(?array $c, array $in, array $u): int {
    $row = camp_clean($in);
    if ($c) {
        db_q('UPDATE campaigns SET name = ?, blurb = ?, side_a = ?, side_b = ?, places = ?, start = ?, end_t = ?, visibility = ? WHERE id = ?', [...array_values($row), $c['id']]);
        db_q('DELETE FROM kv WHERE k = ?', ['camp:' . $c['id']]);
        return (int)$c['id'];
    }
    if ((int)db_val('SELECT COUNT(*) FROM campaigns WHERE created_by = ?', [$u['character_id']]) >= 25) throw new RuntimeException('You have 25 campaigns already. Delete an old one first.');
    db_insert_ignore('campaigns', $row + ['created_by' => $u['character_id'], 'created' => time()]);
    return (int)db()->lastInsertId();
}

/** SQL for the kills where side $x shot side $y, on alias k. */
function camp_where(array $c, string $x): string {
    $ids = fn($side) => implode(',', array_map(fn($e) => (int)$e['id'], $side));
    [$att, $vic] = $x === 'a' ? [$c['side_a'], $c['side_b']] : [$c['side_b'], $c['side_a']];
    $w = 'k.public = 1 AND k.t >= ' . (int)$c['start'] . ($c['end_t'] ? ' AND k.t <= ' . (int)$c['end_t'] : '')
        . ' AND k.id IN (SELECT kid FROM inv WHERE eid IN (' . $ids($vic) . ') AND r IN (' . implode(',', CAMP_VIC_R) . '))'
        . ' AND k.id IN (SELECT kid FROM inv WHERE eid IN (' . $ids($att) . ') AND r IN (' . implode(',', CAMP_ATT_R) . '))';
    $sys = []; $reg = [];
    foreach ($c['places'] as $p) { if ($p['kind'] === 'region') $reg[] = (int)$p['id']; else $sys[] = (int)$p['id']; }
    $or = [];
    if ($sys) $or[] = 'k.system_id IN (' . implode(',', $sys) . ')';
    if ($reg) $or[] = 'k.system_id IN (SELECT id FROM systems WHERE region_id IN (' . implode(',', $reg) . '))';
    if ($or) $w .= ' AND (' . implode(' OR ', $or) . ')';
    return $w;
}

/** The scoreboard. Cached for five minutes. */
function camp_report(array $c): array {
    $key = 'camp:' . $c['id'];
    $cache = kv_get($key);
    if ($cache && $cache['at'] > time() - 300) return $cache['d'];
    $sides = [];
    $nmIds = [];
    foreach (['a', 'b'] as $x) {
        $w = camp_where($c, $x);
        $tot = db_one("SELECT COUNT(*) n, COALESCE(SUM(k.value), 0) isk, COALESCE(SUM(k.points), 0) pts FROM killmails k WHERE $w");
        // per day, for the chart
        $days = [];
        foreach (db_all("SELECT (k.t - (k.t % 86400)) d, COUNT(*) n, SUM(k.value) isk FROM killmails k WHERE $w GROUP BY (k.t - (k.t % 86400))") as $r) $days[(int)$r['d']] = ['n' => (int)$r['n'], 'isk' => (float)$r['isk']];
        // what they killed, by hull class
        $cls = [];
        foreach (db_all("SELECT k.ship_type_id s, COUNT(*) n, SUM(k.value) isk FROM killmails k WHERE $w GROUP BY k.ship_type_id") as $r) {
            $cl = hull_class_of((int)$r['s']) ?? 'other';
            $cls[$cl] ??= ['n' => 0, 'isk' => 0]; $cls[$cl]['n'] += (int)$r['n']; $cls[$cl]['isk'] += (float)$r['isk'];
        }
        // who did the killing: the newest 3000 kills are read for pilots
        $mine = array_flip(array_map(fn($e) => (int)$e['id'], $x === 'a' ? $c['side_a'] : $c['side_b']));
        $ids = array_map('intval', array_column(db_all("SELECT k.id FROM killmails k WHERE $w ORDER BY k.id DESC LIMIT 3000"), 'id'));
        $pil = []; $seen = [];
        foreach (att_rows($ids) as $a) {
            if (!$a['char_id']) continue;
            if (!isset($mine[(int)$a['char_id']]) && !isset($mine[(int)$a['corp_id']]) && !isset($mine[(int)$a['ally_id']])) continue;
            $kk = $a['kill_id'] . ':' . $a['char_id'];
            if (isset($seen[$kk])) continue; $seen[$kk] = 1;
            $p = &$pil[(int)$a['char_id']];
            $p ??= ['k' => 0, 'fb' => 0, 'dmg' => 0];
            $p['k']++; $p['fb'] += $a['final_blow']; $p['dmg'] += $a['damage'];
            unset($p);
        }
        uasort($pil, fn($p, $q) => [$q['k'], $q['dmg']] <=> [$p['k'], $p['dmg']]);
        $pil = array_slice($pil, 0, 15, true);
        $nmIds = array_merge($nmIds, array_keys($pil));
        $sides[$x] = ['kills' => (int)$tot['n'], 'isk' => (float)$tot['isk'], 'points' => (int)$tot['pts'], 'days' => $days, 'classes' => $cls, 'pilots' => $pil];
    }
    $members = array_merge($c['side_a'], $c['side_b']);
    $nm = names_map(array_merge($nmIds, array_map(fn($e) => $e['id'], $members)));
    foreach (['a', 'b'] as $x) {
        $out = [];
        foreach ($sides[$x]['pilots'] as $id => $p) $out[] = ['id' => $id, 'name' => $nm[$id] ?? (string)$id] + $p;
        $sides[$x]['pilots'] = $out;
        $sides[$x]['members'] = array_map(fn($e) => $e + ['name' => $nm[$e['id']] ?? (string)$e['id']], $x === 'a' ? $c['side_a'] : $c['side_b']);
        // efficiency: ISK this side destroyed against ISK it lost to the other
        $o = $x === 'a' ? 'b' : 'a';
        $sides[$x]['eff'] = $sides[$x]['isk'] + $sides[$o]['isk'] > 0 ? round($sides[$x]['isk'] / ($sides[$x]['isk'] + $sides[$o]['isk']) * 100, 1) : null;
    }
    // one day list for both sides
    $from = (int)$c['start'] - ((int)$c['start'] % 86400);
    $to = min(time(), $c['end_t'] ? (int)$c['end_t'] : time());
    $series = [];
    $from = max($from, $to - ($to % 86400) - 399 * 86400);   // the last 400 days at most
    for ($d = $from; $d <= $to; $d += 86400)
        $series[] = ['d' => gmdate('Y-m-d', $d), 'a' => $sides['a']['days'][$d]['isk'] ?? 0, 'b' => $sides['b']['days'][$d]['isk'] ?? 0, 'an' => $sides['a']['days'][$d]['n'] ?? 0, 'bn' => $sides['b']['days'][$d]['n'] ?? 0];
    foreach (['a', 'b'] as $x) unset($sides[$x]['days']);
    $places = [];
    foreach ($c['places'] as $p) {
        if ($p['kind'] === 'system') { $s = system_info($p['id']); $places[] = ['kind' => 'system', 'id' => $p['id'], 'name' => $s['name'] ?? (string)$p['id'], 'sec' => (float)($s['sec'] ?? 0)]; }
        else $places[] = ['kind' => 'region', 'id' => $p['id'], 'name' => region_name($p['id'])];
    }
    $d = ['id' => (int)$c['id'], 'name' => $c['name'], 'blurb' => $c['blurb'], 'start' => (int)$c['start'], 'end' => $c['end_t'] ? (int)$c['end_t'] : null,
        'visibility' => $c['visibility'], 'places' => $places, 'a' => $sides['a'], 'b' => $sides['b'], 'series' => $series,
        'by' => ['id' => (int)$c['created_by'], 'name' => names_map([(int)$c['created_by']])[(int)$c['created_by']] ?? ''], 'at' => time()];
    kv_set($key, ['at' => time(), 'd' => $d]);
    return $d;
}
function camp_kills(array $c, string $side, int $before): array {
    $w = $side === 'b' ? camp_where($c, 'b') : ($side === 'a' ? camp_where($c, 'a') : '((' . camp_where($c, 'a') . ') OR (' . camp_where($c, 'b') . '))');
    $rows = db_all("SELECT k.* FROM killmails k WHERE $w" . ($before ? ' AND k.id < ' . $before : '') . ' ORDER BY k.id DESC LIMIT 50');
    // mark each row from side A's point of view: a loss when the victim is on side A
    $aIds = array_flip(array_map(fn($e) => (int)$e['id'], $c['side_a']));
    return array_map(function ($r, $k) use ($aIds) { $r['loss'] = isset($aIds[(int)$k['v_char']]) || isset($aIds[(int)$k['v_corp']]) || isset($aIds[(int)$k['v_ally']]); return $r; }, kill_rows($rows), $rows);
}
function camp_list(?array $u): array {
    $rows = db_all("SELECT * FROM campaigns WHERE visibility = 'public' OR created_by = ? ORDER BY COALESCE(end_t, 9999999999) DESC, start DESC LIMIT 100", [$u['character_id'] ?? 0]);
    $out = [];
    foreach ($rows as $r) {
        $c = camp_get((int)$r['id']);
        $rep = camp_report($c);
        $out[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'start' => (int)$r['start'], 'end' => $r['end_t'] ? (int)$r['end_t'] : null, 'visibility' => $r['visibility'],
            'mine' => $u && (int)$r['created_by'] === (int)$u['character_id'],
            'a' => ['kills' => $rep['a']['kills'], 'isk' => $rep['a']['isk'], 'eff' => $rep['a']['eff'], 'lead' => $rep['a']['members'][0] ?? null],
            'b' => ['kills' => $rep['b']['kills'], 'isk' => $rep['b']['isk'], 'lead' => $rep['b']['members'][0] ?? null]];
    }
    return $out;
}

function region_name(int $id): string {
    $n = db_val('SELECT region FROM systems WHERE region_id = ? LIMIT 1', [$id]);
    if ($n) return (string)$n;
    $c = kv_get("region:$id");
    if ($c) return (string)$c;
    $r = esi('GET', "/universe/regions/$id");
    if ($r) { kv_set("region:$id", $r['name']); return $r['name']; }
    return (string)$id;
}
