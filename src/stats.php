<?php
/* Running totals for rankings and the stats box.

   `stat` holds one row per entity per calendar month (p = year * 12 + month - 1), plus p = 0 for all time:
   k kills, ki ISK destroyed, kp points, ks solo kills, kf final blows, l losses, li ISK lost.
   Kinds: pilots, corporations, alliances, ship types (as flown on kills, and lost), systems (kills there).
   Only public, non-NPC mails count, as on zKillboard. Rows are added as mails are stored; mails stored
   before this table existed are counted by stat_backfill() from the history job. */

const STAT_CHAR = 0, STAT_CORP = 1, STAT_ALLY = 2, STAT_SHIP = 3, STAT_SYS = 4;
/* Items (modules, charges, drones, cargo) lost on kills, kind 5, for the item pages. The columns mean:
   k kills it was on, ki ISK of it destroyed, kp how many destroyed, ks how many dropped, li ISK of it dropped. */
const STAT_ITEM = 5;
const STAT_KIND = ['character' => STAT_CHAR, 'corporation' => STAT_CORP, 'alliance' => STAT_ALLY, 'ship' => STAT_SHIP, 'system' => STAT_SYS];
const STAT_COLS = ['k', 'ki', 'kp', 'ks', 'kf', 'l', 'li'];

function stat_month(int $t): int {
    static $memo = [];   // by day: an import asks for the same few days over and over
    $d = intdiv($t, 86400);
    if (count($memo) > 4000) $memo = [];
    return $memo[$d] ??= (int)gmdate('Y', $t) * 12 + (int)gmdate('n', $t) - 1;
}

/** Count one mail into the buffer. $sign -1 takes it back out (when a mail is deleted). */
function stat_add(array $km, array $m, int $sign = 1, bool $items = true): void {
    global $STAT_BUF;
    if (!empty($m['npc']) || empty($m['public'])) return;
    $p = stat_month(strtotime($km['killmail_time']));
    $isk = (int)round((float)$m['value']) * $sign; $pts = (int)($m['points'] ?? 0) * $sign; $solo = !empty($m['solo']) ? $sign : 0;
    // this mail's counts first ("kind:eid" => the STAT_COLS), then into the buffer for its month and for all time
    // (plain loops: an import counts millions of mails, and this was a quarter of its time)
    $add = [];
    // attackers: each pilot, corp, alliance and ship type once per mail; rats, sentries and structures don't score
    foreach ($km['attackers'] ?? [] as $a) {
        if (empty($a['character_id'])) continue;
        $fb = !empty($a['final_blow']) ? $sign : 0;
        foreach ([STAT_CHAR => 'character_id', STAT_CORP => 'corporation_id', STAT_ALLY => 'alliance_id', STAT_SHIP => 'ship_type_id'] as $kind => $col) {
            $eid = (int)($a[$col] ?? 0);
            if ($eid <= 0) continue;
            $key = "$kind:$eid";
            if (isset($add[$key])) { if ($fb && $kind !== STAT_SHIP) $add[$key][4] += $fb; continue; }
            $add[$key] = $kind === STAT_SHIP ? [$sign, $isk, 0, 0, 0, 0, 0] : [$sign, $isk, $pts, $solo, $fb, 0, 0];
        }
    }
    $v = $km['victim'];
    foreach ([STAT_CHAR => 'character_id', STAT_CORP => 'corporation_id', STAT_ALLY => 'alliance_id', STAT_SHIP => 'ship_type_id'] as $kind => $col) {
        $eid = (int)($v[$col] ?? 0);
        if ($eid <= 0) continue;
        $key = "$kind:$eid";
        $add[$key] ??= [0, 0, 0, 0, 0, 0, 0];
        $add[$key][5] += $sign; $add[$key][6] += $isk;
    }
    if (($sys = (int)$km['solar_system_id']) > 0) $add[STAT_SYS . ":$sys"] = [$sign, $isk, 0, 0, 0, 0, 0];
    stat_buf($p, $add);
    if ($items && ($sign > 0 || item_counted($m))) stat_items($km, $sign, $p);
    if (count($STAT_BUF) > 20000 && !db_in_tx() && empty($GLOBALS['WL_STAT_HOLD'])) stat_flush();   // a history worker hands its counts to the writer instead
}
/** Move a counted mail's ISK from its old value to a new one (a revalued mail): kills, losses and points stay. */
function stat_isk_shift(array $km, array $m, float $old, float $new): void {
    if (!empty($m['npc']) || empty($m['public'])) return;
    $d = (int)round($new) - (int)round($old);
    if (!$d) return;
    $add = [];
    foreach ($km['attackers'] ?? [] as $a) {
        if (empty($a['character_id'])) continue;
        foreach ([STAT_CHAR => 'character_id', STAT_CORP => 'corporation_id', STAT_ALLY => 'alliance_id', STAT_SHIP => 'ship_type_id'] as $kind => $col)
            if (($eid = (int)($a[$col] ?? 0)) > 0) $add["$kind:$eid"] ??= [0, $d, 0, 0, 0, 0, 0];
    }
    $v = $km['victim'];
    foreach ([STAT_CHAR => 'character_id', STAT_CORP => 'corporation_id', STAT_ALLY => 'alliance_id', STAT_SHIP => 'ship_type_id'] as $kind => $col)
        if (($eid = (int)($v[$col] ?? 0)) > 0) { $add["$kind:$eid"] ??= [0, 0, 0, 0, 0, 0, 0]; $add["$kind:$eid"][6] += $d; }
    if (($sys = (int)$km['solar_system_id']) > 0) $add[STAT_SYS . ":$sys"] = [0, $d, 0, 0, 0, 0, 0];
    stat_buf(stat_month(strtotime($km['killmail_time'])), $add);
}
/** Add a mail's counts ("kind:eid" => the 7 STAT_COLS) to the buffer, for month $p and for all time. */
function stat_buf(int $p, array $add): void {
    global $STAT_BUF;
    foreach ($add as $key => $d) {
        foreach ([$p, 0] as $pp) {
            $k = "$pp:$key";
            if (!isset($STAT_BUF[$k])) { $STAT_BUF[$k] = $d; continue; }
            $r = &$STAT_BUF[$k];
            $r[0] += $d[0]; $r[1] += $d[1]; $r[2] += $d[2]; $r[3] += $d[3]; $r[4] += $d[4]; $r[5] += $d[5]; $r[6] += $d[6];
            unset($r);
        }
    }
}

/** Count a mail's items into the buffer: each type once per mail, with how many were destroyed and dropped. */
function stat_items(array $km, int $sign, ?int $p = null): void {
    $t = (int)strtotime($km['killmail_time']);
    $p ??= stat_month($t);
    $q = [];
    stat_items_walk($km['victim']['items'] ?? [], $q);
    if (!$q) return;
    item_bf();   // make sure the backfill knows where live counting began
    $add = [];
    foreach ($q as $tid => [$qd, $qx]) {
        $pr = price_at($tid, $t);
        $add[STAT_ITEM . ":$tid"] = [$sign, (int)round($pr * $qd) * $sign, $qd * $sign, $qx * $sign, 0, 0, (int)round($pr * $qx) * $sign];
    }
    stat_buf($p, $add);
}
function stat_items_walk(array $items, array &$q): void {
    foreach ($items as $i) {
        $t = (int)($i['item_type_id'] ?? 0);
        if ($t <= 0) continue;
        if (!isset($q[$t])) $q[$t] = [0, 0];
        $q[$t][0] += (int)($i['quantity_destroyed'] ?? 0);
        $q[$t][1] += (int)($i['quantity_dropped'] ?? 0);
        if (!empty($i['items'])) stat_items_walk($i['items'], $q);
    }
}
/** Where item counting stands: items of mails stored before it began are counted by item_backfill(). */
function item_bf(bool $fresh = false): array {
    static $s = null, $at = 0;
    if (!$fresh && $s !== null && (!empty($s['done']) || $at > time() - 30)) return $s;   // read once in a while, not for every mail
    $s = kv_get('item_bf'); $at = time();
    if (!$s) { $s = ['cur' => 0, 't0' => time(), 'n' => 0]; kv_set('item_bf', $s); }
    return $s;
}
/** Has this stored mail's items been counted yet? (Used before taking a deleted mail back out.) */
function item_counted(array $m): bool {
    $s = item_bf();
    return !empty($s['done']) || (int)($m['added'] ?? 0) >= (int)$s['t0'] || (int)($m['id'] ?? 0) <= (int)$s['cur'];
}
/** Count the items of mails stored before item counting began. Resumable, from the history job. */
function item_backfill(float $until): int {
    item_bf();
    $s = kv_get('item_bf');
    if (!empty($s['done'])) return 0;
    $sb = kv_get('stat_bf');
    $n = 0;
    while (microtime(true) < $until) {
        $rows = db_all('SELECT * FROM killmails WHERE id > ? ORDER BY id LIMIT 200', [$s['cur']]);
        if (!$rows) { $s['done'] = time(); wl_log("items: counted the items of {$s['n']} older mails"); break; }
        db_begin();
        try {
            foreach ($rows as $r) {
                $s['cur'] = (int)$r['id'];
                if ((int)$r['added'] >= (int)$s['t0'] || !empty($r['npc']) || empty($r['public'])) continue;   // counted live, or never counted
                // still waiting for the older stats backfill, which counts its items as it goes
                if ($sb && empty($sb['done']) && (int)$r['id'] > (int)$sb['cur'] && (int)$r['added'] < (int)$sb['t0']) continue;
                stat_items(km_unpack($r), 1);
                $n++; $s['n'] = ($s['n'] ?? 0) + 1;
            }
            stat_flush();
            kv_set('item_bf', $s);
            db_commit();
        } catch (Throwable $e) { db_rollback(); throw $e; }
        db_yield();
    }
    kv_set('item_bf', $s);
    item_bf(true);
    return $n;
}
function item_ready(): array {
    $s = item_bf();
    if (!empty($s['done'])) return ['ready' => true];
    $max = (int)db_val('SELECT MAX(id) FROM killmails'); $min = (int)db_val('SELECT MIN(id) FROM killmails');
    return ['ready' => false, 'pct' => $max > $min ? max(0, min(99, (int)round(($s['cur'] - $min) / ($max - $min) * 100))) : 0];
}

/** An item's page: what it is, what it's worth, how many were destroyed and dropped (all time and month by month), and recent kills with it. */
function item_page(int $tid): ?array {
    $t = types_map([$tid])[$tid] ?? null;
    if (!$t) return null;
    $c = kv_get('itempage:' . $tid);
    if ($c && $c['at'] > time() - 600) return $c['d'];
    $now = stat_month(time());
    $row = fn($r) => ['kills' => (int)($r['k'] ?? 0), 'destroyed' => (int)($r['kp'] ?? 0), 'dropped' => (int)($r['ks'] ?? 0), 'iskDestroyed' => (float)($r['ki'] ?? 0), 'iskDropped' => (float)($r['li'] ?? 0)];
    $all = db_one('SELECT * FROM stat WHERE p = 0 AND kind = ? AND eid = ?', [STAT_ITEM, $tid]);
    $months = [];
    $byP = [];
    foreach (db_all('SELECT * FROM stat WHERE kind = ? AND eid = ? AND p BETWEEN ? AND ?', [STAT_ITEM, $tid, $now - 11, $now]) as $r) $byP[(int)$r['p']] = $r;
    for ($p = $now - 11; $p <= $now; $p++) $months[] = ['month' => sprintf('%04d-%02d', intdiv($p, 12), $p % 12 + 1)] + $row($byP[$p] ?? []);
    // recent kills with it, and the hulls it is fitted to, from the newest mails (items are inside each mail, not indexed)
    $kids = []; $hulls = [];
    foreach (db_all('SELECT * FROM killmails WHERE public = 1 ORDER BY id DESC LIMIT 2500') as $k) {
        $km = km_unpack($k); $fit = false; $has = false;
        foreach ($km['victim']['items'] ?? [] as $i) if ((int)$i['item_type_id'] === $tid) { $has = true; if (fit_flag((int)$i['flag']) && str_contains((string)fit_flag((int)$i['flag']), 'Slot')) $fit = true; }
        if (!$has) continue;
        if (count($kids) < 12) $kids[] = $k;
        if ($fit) $hulls[(int)$k['ship_type_id']] = ($hulls[(int)$k['ship_type_id']] ?? 0) + 1;
    }
    arsort($hulls); $hulls = array_slice($hulls, 0, 8, true);
    $hm = types_map(array_keys($hulls));
    $d = ['id' => $tid, 'name' => $t['n'], 'group' => $t['g'], 'cat' => $t['c'], 'price' => price_at($tid), 'all' => $row($all ?? []), 'months' => $months,
        'hulls' => array_map(fn($id, $n) => ['id' => $id, 'name' => $hm[$id]['n'] ?? '', 'n' => $n], array_keys($hulls), $hulls),
        'kills' => kill_rows($kids), 'sample' => 2500, 'ready' => item_ready()];
    kv_set('itempage:' . $tid, ['at' => time(), 'd' => $d]);
    return $d;
}

/** Write the buffer. Callers that insert in a transaction flush before they commit. */
function stat_flush(): void {
    global $STAT_BUF;
    if (empty($STAT_BUF)) return;
    $buf = $STAT_BUF; $STAT_BUF = [];
    $cols = implode(', ', STAT_COLS);
    $sql = db_is_sqlite()
        ? "INSERT INTO stat (p, kind, eid, $cols) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT(p, kind, eid) DO UPDATE SET " . implode(', ', array_map(fn($c) => "$c = $c + excluded.$c", STAT_COLS))
        : "INSERT INTO stat (p, kind, eid, $cols) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE " . implode(', ', array_map(fn($c) => "$c = $c + VALUES($c)", STAT_COLS));
    $st = db()->prepare($sql);
    $own = !db_in_tx();
    if ($own) db_begin();
    try {
        foreach ($buf as $key => $row) { [$p, $kind, $eid] = explode(':', $key); $st->execute([(int)$p, (int)$kind, (int)$eid, ...$row]); }
        if ($own) db_commit();
    } catch (Throwable $e) { if ($own) db_rollback(); throw $e; }
}

/** Count mails that were stored before `stat` existed. Resumable; returns how many were read. */
function stat_backfill(float $until): int {
    $s = kv_get('stat_bf');
    if (!$s || !empty($s['done'])) return 0;
    $n = 0;
    while (microtime(true) < $until) {
        $rows = db_all('SELECT * FROM killmails WHERE id > ? ORDER BY id LIMIT 200', [$s['cur']]);
        if (!$rows) { $s['done'] = time(); wl_log("stats: counted {$s['n']} older mails"); break; }
        db_begin();
        try {
            foreach ($rows as $r) {
                $s['cur'] = (int)$r['id'];
                if ((int)$r['added'] >= (int)$s['t0']) continue;   // already counted when it arrived
                stat_add(km_unpack($r), $r);
                $n++; $s['n'] = ($s['n'] ?? 0) + 1;
            }
            stat_flush();
            kv_set('stat_bf', $s);
            db_commit();
        } catch (Throwable $e) { db_rollback(); throw $e; }
        db_yield();
    }
    kv_set('stat_bf', $s);
    return $n;
}
function stat_ready(): array {
    $s = kv_get('stat_bf');
    if (!$s || !empty($s['done'])) return ['ready' => true];
    $max = (int)db_val('SELECT MAX(id) FROM killmails');
    $min = (int)db_val('SELECT MIN(id) FROM killmails');
    return ['ready' => false, 'pct' => $max > $min ? (int)round(($s['cur'] - $min) / ($max - $min) * 100) : 0];
}

/* ---------- reading ---------- */
const RANK_PERIODS = ['week' => '7 days', 'month' => 'This month', 'last' => 'Last month', 'year' => 'This year', 'all' => 'All time'];
const RANK_METRICS = ['k' => 'Kills', 'ki' => 'ISK destroyed', 'kp' => 'Points', 'ks' => 'Solo kills', 'kf' => 'Final blows'];

/** The p range for a period, or null for the 7-day roll-up. */
function stat_range(string $per): ?array {
    $now = stat_month(time());
    return match ($per) { 'month' => [$now, $now], 'last' => [$now - 1, $now - 1], 'year' => [$now - (int)gmdate('n') + 1, $now], 'all' => [0, 0], 'recent' => [$now - 2, $now], default => null };
}

/** Top 100 for a period, kind and metric. Cached: 10 minutes for 7 days, an hour otherwise. */
function rankings(string $per, string $kind, string $metric): array {
    if (!isset(RANK_PERIODS[$per])) $per = 'week';
    if (!isset(STAT_KIND[$kind])) $kind = 'character';
    if (!isset(RANK_METRICS[$metric])) $metric = 'k';
    if ($per === 'week' && !in_array($metric, ['k', 'ki'], true)) $metric = 'k';
    $key = "rk:$per:$kind:$metric";
    $c = kv_get($key);
    if ($c && $c['at'] > time() - ($per === 'week' ? 600 : 3600)) return $c['d'];
    $code = STAT_KIND[$kind];
    if ($per === 'week') {
        $roll = [STAT_CHAR => ROLL_PILOT, STAT_CORP => ROLL_CORP, STAT_ALLY => ROLL_ALLY, STAT_SHIP => ROLL_SHIP, STAT_SYS => ROLL_SYSTEM][$code];
        $col = $metric === 'ki' ? 'v' : 'n';
        $rows = db_all("SELECT eid, SUM(n) k, SUM(v) ki FROM roll WHERE d >= ? AND c = ? GROUP BY eid ORDER BY SUM($col) DESC LIMIT 100", [intdiv(time(), 86400) - 6, $roll]);
    } else {
        [$a, $b] = stat_range($per);
        $sums = implode(', ', array_map(fn($c) => "SUM($c) $c", STAT_COLS));
        $rows = db_all("SELECT eid, $sums FROM stat WHERE p BETWEEN ? AND ? AND kind = ? GROUP BY eid HAVING SUM($metric) > 0 ORDER BY SUM($metric) DESC LIMIT 100", [$a, $b, $code]);
    }
    if ($kind === 'corporation') $rows = array_values(array_filter($rows, fn($r) => (int)$r['eid'] >= 98000000 || (int)$r['eid'] < 1000000));
    $ids = array_map(fn($r) => (int)$r['eid'], $rows);
    $nm = in_array($kind, ['character', 'corporation', 'alliance'], true) ? names_map($ids) : [];
    $tm = $kind === 'ship' ? types_map($ids) : [];
    $out = [];
    foreach ($rows as $i => $r) {
        $id = (int)$r['eid'];
        $row = ['rank' => $i + 1, 'id' => $id];
        foreach (STAT_COLS as $col) if (isset($r[$col])) $row[$col] = (float)$r[$col];
        if ($kind === 'ship') { $row['name'] = $tm[$id]['n'] ?? (string)$id; $row['group'] = $tm[$id]['g'] ?? ''; }
        elseif ($kind === 'system') { $sy = system_info($id); $row['name'] = $sy['name'] ?? (string)$id; $row['sec'] = (float)($sy['sec'] ?? 0); $row['region'] = $sy['region'] ?? ''; }
        else $row['name'] = $nm[$id] ?? (string)$id;
        $out[] = $row;
    }
    $d = ['per' => $per, 'kind' => $kind, 'metric' => $metric, 'rows' => $out, 'at' => time()];
    kv_set($key, ['at' => time(), 'd' => $d]);
    return $d;
}

/** zKillboard's stats box: destroyed and lost ships, points and ISK for all time, 90 days and 7 days, with ranks. */
function stat_box(string $kind, int $id): array {
    $code = STAT_KIND[$kind];
    $sum = function (int $a, int $b) use ($code, $id) {
        $r = db_one('SELECT ' . implode(', ', array_map(fn($c) => "COALESCE(SUM($c), 0) $c", STAT_COLS)) . ' FROM stat WHERE eid = ? AND kind = ? AND p BETWEEN ? AND ?', [$id, $code, $a, $b]);
        return array_map('floatval', $r ?: array_fill_keys(STAT_COLS, 0));
    };
    $all = $sum(0, 0);
    [$ra, $rb] = stat_range('recent');
    $recent = $sum($ra, $rb);
    // the last 7 days come straight from the mails: small, and exact
    $since = time() - 7 * 86400; $spec = ent_since(ent_spec($kind, $id), $since);
    $wk = db_one('SELECT COUNT(*) k, COALESCE(SUM(k.value), 0) ki, COALESCE(SUM(k.points), 0) kp FROM killmails k WHERE k.t >= ? AND k.public = 1 AND k.npc = 0 AND ' . inv_where($spec, 'kills'), [$since]);
    $wl = db_one('SELECT COUNT(*) l, COALESCE(SUM(k.value), 0) li FROM killmails k WHERE k.t >= ? AND k.public = 1 AND k.npc = 0 AND ' . inv_where($spec, 'losses'), [$since]);
    $week = array_map('floatval', $wk + $wl);
    // all-time rank: how many have more, from the table the sync job keeps (stat_rank_build). Counting it here read
    // every pilot ever (tens of millions of rows) five times over: two minutes on a cold disk for one stats box.
    $rk = ['d' => stat_ranks($code, $all)];
    $eff = fn($d, $l) => $d + $l > 0 ? round($d / ($d + $l) * 100, 1) : null;
    $block = fn($s, $ranks = null) => [
        'ships' => ['d' => (int)($s['k'] ?? 0), 'l' => (int)($s['l'] ?? 0), 'eff' => $eff($s['k'] ?? 0, $s['l'] ?? 0), 'rd' => $ranks['k'] ?? null, 'rl' => $ranks['l'] ?? null],
        'points' => ['d' => (int)($s['kp'] ?? 0), 'rd' => $ranks['kp'] ?? null],
        'isk' => ['d' => (float)($s['ki'] ?? 0), 'l' => (float)($s['li'] ?? 0), 'eff' => $eff($s['ki'] ?? 0, $s['li'] ?? 0), 'rd' => $ranks['ki'] ?? null, 'rl' => $ranks['li'] ?? null],
        'solo' => (int)($s['ks'] ?? 0), 'fb' => (int)($s['kf'] ?? 0),
    ];
    $out = ['all' => $block($all, $rk['d']), 'recent' => $block($recent), 'week' => $block($week)] + stat_ready();
    // Until the history import reaches someone's older kills, the stored ones undercount them: show zKillboard's
    // all-time totals instead (the same figures as the page header), and no ranks, which would be wrong.
    $z = in_array($kind, ['character', 'corporation', 'alliance'], true) ? zkb_stats($kind, $id, false) : null;
    $h = hist_state();
    $complete = !$h['enabled'] || ($h['cursor'] !== null && $h['cursor'] < $h['from']);
    if ($z && !$complete && ($z['shipsDestroyed'] + $z['shipsLost']) > ($all['k'] + $all['l'])) {
        $out['all'] = [
            'ships' => ['d' => $z['shipsDestroyed'], 'l' => $z['shipsLost'], 'eff' => $eff($z['shipsDestroyed'], $z['shipsLost']), 'rd' => null, 'rl' => null],
            'points' => ['d' => $z['pointsDestroyed'] ?? null, 'rd' => null],
            'isk' => ['d' => $z['iskDestroyed'], 'l' => $z['iskLost'], 'eff' => $eff($z['iskDestroyed'], $z['iskLost']), 'rd' => null, 'rl' => null],
            'solo' => $z['soloKills'], 'fb' => null,
        ];
        $out['allFrom'] = 'zkb';
        $out['stored'] = (int)($all['k'] + $all['l']);
    }
    return $out;
}

/*
 * All-time ranks without counting everyone each time. For each kind and column, stat_rank holds every value someone
 * has (ISK rounded down to 4 significant figures, so the table stays small) with how many have at least that much:
 * a rank is then 1 + that number for the next value up. One indexed row per rank. The sync job rebuilds it every
 * 6 hours from `stat` (a few scans of its all-time rows), so ranks can be up to that old; ISK ranks treat pilots within
 * 0.01% of each other as level.
 */
const RANK_COLS = ['k', 'kp', 'ki', 'l', 'li'];
const RANK_ISK = ['ki', 'li'];
/** The SQL expression (or PHP value) rounding ISK down to 4 significant figures. */
function rank_bucket_sql(string $c): string {
    $div = db_is_sqlite() ? '/' : 'DIV';   // whole-number division on both
    $sql = "CASE WHEN $c < 10000 THEN $c";
    for ($e = 4; $e <= 17; $e++) { $p = 10 ** ($e - 3); $sql .= ' WHEN ' . $c . ' < ' . (10 ** ($e + 1)) . " THEN (" . (db_is_sqlite() ? "CAST($c AS INTEGER)" : $c) . " $div $p) * $p"; }
    return $sql . " ELSE $c END";
}
function rank_bucket(float $v): int {
    $v = (int)floor($v);
    if ($v < 10000) return $v;
    $p = 10 ** (strlen((string)$v) - 4);
    return intdiv($v, $p) * $p;
}
function stat_rank_table(): void {
    static $done = false;
    if ($done) return;
    db()->exec('CREATE TABLE IF NOT EXISTS stat_rank (kind SMALLINT NOT NULL, c ' . (db_is_sqlite() ? 'TEXT' : 'VARCHAR(4)') . ' NOT NULL, v ' . (db_is_sqlite() ? 'INTEGER' : 'BIGINT') . ' NOT NULL, ge ' . (db_is_sqlite() ? 'INTEGER' : 'BIGINT') . ' NOT NULL, PRIMARY KEY (kind, c, v))' . (db_is_sqlite() ? ' WITHOUT ROWID' : ''));
    $done = true;
}
/** Ranks for one entity's all-time figures; null where they have none, or before the first build. */
function stat_ranks(int $code, array $all): array {
    $out = array_fill_keys(RANK_COLS, null);
    if (!kv_get('stat_rank_at')) return $out;
    foreach (RANK_COLS as $c) {
        $mine = (float)($all[$c] ?? 0);
        if ($mine <= 0) continue;
        $v = in_array($c, RANK_ISK, true) ? rank_bucket($mine) : (int)$mine;
        try { $out[$c] = 1 + (int)(db_val('SELECT ge FROM stat_rank WHERE kind = ? AND c = ? AND v > ? ORDER BY v LIMIT 1', [$code, $c, $v]) ?? 0); }
        catch (PDOException $e) { return array_fill_keys(RANK_COLS, null); }
    }
    return $out;
}
/** Rebuild stat_rank (sync job, every 6 hours). Returns the number of rows written. */
function stat_rank_build(): int {
    stat_rank_table();
    $n = 0;
    foreach ([STAT_CHAR, STAT_CORP, STAT_ALLY, STAT_SHIP, STAT_SYS] as $code) foreach (RANK_COLS as $c) {
        $e = in_array($c, RANK_ISK, true) ? rank_bucket_sql($c) : $c;
        $rows = db_all("SELECT v, COUNT(*) n FROM (SELECT $e AS v FROM stat WHERE p = 0 AND kind = ? AND $c > 0) x GROUP BY v ORDER BY v DESC", [$code]);
        db_begin();
        try {
            db_q('DELETE FROM stat_rank WHERE kind = ? AND c = ?', [$code, $c]);
            $ge = 0;
            foreach (array_chunk($rows, 200) as $chunk) {
                $vals = []; $args = [];
                foreach ($chunk as $r) { $ge += (int)$r['n']; $vals[] = '(?, ?, ?, ?)'; array_push($args, $code, $c, (int)$r['v'], $ge); }
                db_q('INSERT INTO stat_rank (kind, c, v, ge) VALUES ' . implode(',', $vals), $args);
            }
            db_commit();
        } catch (Throwable $ex) { db_rollback(); throw $ex; }
        $n += count($rows);
    }
    kv_set('stat_rank_at', time());
    return $n;
}

/** Kills per month for charts, straight from `stat`. */
function stat_months(string $kind, int $id, int $n = 12): array {
    $now = stat_month(time());
    $rows = db_all('SELECT p, k, l, ki, li FROM stat WHERE eid = ? AND kind = ? AND p BETWEEN ? AND ?', [$id, STAT_KIND[$kind], $now - $n + 1, $now]);
    $by = []; foreach ($rows as $r) $by[(int)$r['p']] = $r;
    $out = [];
    for ($p = $now - $n + 1; $p <= $now; $p++) $out[] = ['m' => sprintf('%04d-%02d', intdiv($p, 12), $p % 12 + 1), 'k' => (int)($by[$p]['k'] ?? 0), 'l' => (int)($by[$p]['l'] ?? 0), 'ik' => (float)($by[$p]['ki'] ?? 0), 'il' => (float)($by[$p]['li'] ?? 0)];
    return $out;
}

/** Kills and losses per day over the last year, for the activity calendar. */
function activity_days(string $kind, int $id, bool $private): array {
    $c = ent_spec($kind, $id);
    $pub = $private ? '' : ' AND k.public = 1';
    $since = time() - (time() % 86400) - 370 * 86400;
    $c = ent_since($c, $since);
    $out = [];
    // a big corp or alliance (tens of thousands of mails a year): count from the index alone, see activity_days_index
    $n = (int)db_val('SELECT COUNT(*) FROM (' . inv_sql($c, 'any') . ' LIMIT 20001) x');
    if ($n > 20000) return activity_days_index($c, $since);
    foreach (['k' => 'kills', 'l' => 'losses'] as $f => $side)
        foreach (db_all("SELECT (k.t - (k.t % 86400)) / 86400 d, COUNT(*) n FROM killmails k WHERE k.t >= ? AND k.npc = 0$pub AND " . inv_where($c, $side) . ' GROUP BY (k.t - (k.t % 86400)) / 86400', [$since]) as $r)
            $out[(int)$r['d']][$f] = (int)$r['n'];
    $rows = [];
    foreach ($out as $d => $v) $rows[] = ['d' => $d, 'k' => $v['k'] ?? 0, 'l' => $v['l'] ?? 0];
    return $rows;
}

/**
 * activity_days for someone with a lot of mails: reading a year of them off the disk ran a request out of time on a
 * home server. Their index rows (which mail, which side) are enough, with the first mail id of each day (km_day_starts)
 * to put each on its day. NPC and private mails count here too, so a day can read one or two higher than on the mails.
 */
function activity_days_index(array $c, int $since): array {
    $k = $c['code'];
    $d0 = intdiv($since, 86400); $d1 = intdiv(time(), 86400);
    $starts = km_day_starts($d0, $d1);
    $st = db_q('SELECT kid, r FROM inv WHERE eid IN ' . $c['in'] . ' AND r IN (' . ($k * 4) . ',' . ($k * 4 + 1) . ',' . ($k * 4 + 2) . ')'
        . (!empty($c['floor']) ? ' AND kid >= ' . (int)$c['floor'] : '') . ' ORDER BY kid');
    $att = []; $vic = [];
    while ($r = $st->fetch(PDO::FETCH_NUM)) { if ((int)$r[1] === $k * 4 + 2) $vic[(int)$r[0]] = 1; else $att[(int)$r[0]] = 1; }
    $out = [];
    $day = function (int $kid) use ($starts) {   // the last day whose first mail is at or before this one
        $lo = 0; $hi = count($starts) - 1; $ans = null;
        while ($lo <= $hi) { $m = ($lo + $hi) >> 1; if ($starts[$m][1] <= $kid) { $ans = $starts[$m][0]; $lo = $m + 1; } else $hi = $m - 1; }
        return $ans;
    };
    foreach ($vic as $kid => $_) if (($d = $day($kid)) !== null) $out[$d]['l'] = ($out[$d]['l'] ?? 0) + 1;
    foreach ($att as $kid => $_) if (!isset($vic[$kid]) && ($d = $day($kid)) !== null) $out[$d]['k'] = ($out[$d]['k'] ?? 0) + 1;
    ksort($out);
    $rows = [];
    foreach ($out as $d => $v) $rows[] = ['d' => $d, 'k' => $v['k'] ?? 0, 'l' => $v['l'] ?? 0];
    return $rows;
}
/** The first mail id of each day from $d0 to $d1 (days since 1970), as [[day, id], …] in order. Past days are kept in kv. */
function km_day_starts(int $d0, int $d1): array {
    $memo = (array)kv_get('kmday', []);
    $out = []; $new = false;
    for ($d = $d0; $d <= $d1; $d++) {
        if (isset($memo[$d])) { $out[] = [$d, (int)$memo[$d]]; continue; }
        $id = db_val('SELECT id FROM killmails WHERE t >= ? AND t < ? ORDER BY t LIMIT 1', [$d * 86400, ($d + 1) * 86400]);
        if ($id === null || $id === false) continue;
        $out[] = [$d, (int)$id];
        if ($d < $d1) { $memo[$d] = (int)$id; $new = true; }   // today can still gain earlier mails
    }
    if ($new) { $memo = array_filter($memo, fn($k) => $k >= $d1 - 800, ARRAY_FILTER_USE_KEY); db_soft(fn() => kv_set('kmday', $memo)); }
    usort($out, fn($a, $b) => $a[1] <=> $b[1]);
    return $out;
}

/** One day on the activity calendar: what happened, when, where, and the mails themselves. */
function entity_day(string $kind, int $id, int $day, bool $private): array {
    $c = ent_spec($kind, $id);
    $pub = $private ? '' : ' AND k.public = 1';
    $a = $day * 86400; $b = $a + 86400;
    $c = ent_window($c, $a, $b);
    $rows = db_all("SELECT k.* FROM killmails k WHERE k.t >= ? AND k.t < ? AND k.npc = 0$pub AND " . inv_where($c, 'all') . ' ORDER BY k.t DESC LIMIT 300', [$a, $b]);
    $lost = array_flip(array_map('intval', array_column(db_all("SELECT k.id FROM killmails k WHERE k.t >= ? AND k.t < ? AND " . inv_where($c, 'losses'), [$a, $b]), 'id')));
    $sum = ['k' => 0, 'l' => 0, 'ik' => 0.0, 'il' => 0.0, 'solo' => 0, 'hours' => array_fill(0, 24, 0), 'first' => null, 'last' => null];
    $sys = [];
    foreach ($rows as $r) {
        $isLoss = isset($lost[(int)$r['id']]);
        if ($isLoss) { $sum['l']++; $sum['il'] += (float)$r['value']; } else { $sum['k']++; $sum['ik'] += (float)$r['value']; if (!empty($r['solo'])) $sum['solo']++; }
        $sum['hours'][intdiv((int)$r['t'] % 86400, 3600)]++;
        $sum['first'] = $sum['first'] === null ? (int)$r['t'] : min($sum['first'], (int)$r['t']);
        $sum['last'] = max((int)$sum['last'], (int)$r['t']);
        $sys[(int)$r['system_id']] = ($sys[(int)$r['system_id']] ?? 0) + 1;
    }
    arsort($sys);
    $places = [];
    foreach (array_slice($sys, 0, 4, true) as $sid => $n) { $si = system_info($sid); $places[] = ['id' => $sid, 'name' => $si['name'] ?? (string)$sid, 'sec' => (float)($si['sec'] ?? 0), 'n' => $n]; }
    return ['day' => $day, 'sum' => $sum, 'systems' => $places, 'kills' => kill_rows($rows, [$kind, $id]), 'more' => count($rows) >= 300];
}

/* ---------- system, region and ship pages ---------- */
/** Header numbers, busy hours and top lists for a system, a region or a ship type. Cached for 10 minutes. */
function place_page(string $what, int $id): ?array {
    $key = "place:$what:$id";
    $c = kv_get($key);
    if ($c && $c['at'] > time() - 600) return $c['d'];
    $out = ['what' => $what, 'id' => $id];
    if ($what === 'system') {
        $s = system_info($id);
        if (!$s) return null;
        $out += ['name' => $s['name'], 'sec' => (float)$s['sec'], 'region' => $s['region'], 'rid' => (int)$s['region_id']];
        $w = 'k.system_id = ' . $id;
        $all = db_one('SELECT k, ki FROM stat WHERE p = 0 AND kind = ? AND eid = ?', [STAT_SYS, $id]) ?: ['k' => 0, 'ki' => 0];
    } elseif ($what === 'region') {
        $sys = array_map('intval', array_column(db_all('SELECT id FROM systems WHERE region_id = ?', [$id]), 'id'));
        $name = region_name($id);
        if ($name === (string)$id && !$sys) return null;
        $out += ['name' => $name, 'systems' => count($sys)];
        $in = $sys ? implode(',', $sys) : '0';
        $w = "k.system_id IN ($in)";
        $all = db_one("SELECT COALESCE(SUM(k), 0) k, COALESCE(SUM(ki), 0) ki FROM stat WHERE p = 0 AND kind = ? AND eid IN ($in)", [STAT_SYS]);
    } else {
        $t = types_map([$id])[$id] ?? null;
        if (!$t) return null;
        $out += ['name' => $t['n'], 'group' => $t['g'], 'cls' => hull_class_of($id)];
        $w = 'k.ship_type_id = ' . $id;
        $all = db_one('SELECT k, ki, l, li FROM stat WHERE p = 0 AND kind = ? AND eid = ?', [STAT_SHIP, $id]) ?: ['k' => 0, 'ki' => 0, 'l' => 0, 'li' => 0];
        $out['months'] = stat_months('ship', $id, 12);
    }
    $per = fn($d) => db_one("SELECT COUNT(*) n, COALESCE(SUM(k.value), 0) isk FROM killmails k WHERE k.public = 1 AND k.t >= ? AND $w", [time() - $d * 86400]);
    $out['n7'] = $per(7); $out['n30'] = $per(30);
    $out['all'] = array_map('floatval', $all);
    // busy hours over 90 days
    $h = array_fill(0, 24, 0);
    foreach (db_all("SELECT ((k.t % 86400) - (k.t % 3600)) / 3600 h, COUNT(*) n FROM killmails k WHERE k.public = 1 AND k.npc = 0 AND k.t >= ? AND $w GROUP BY ((k.t % 86400) - (k.t % 3600)) / 3600", [time() - 90 * 86400]) as $r) $h[(int)$r['h']] = (int)$r['n'];
    $out['hours'] = $h;
    // who fights there (or who kills this hull): attackers on the newest 2000 mails of the last 90 days
    $ids = array_map('intval', array_column(db_all("SELECT k.id FROM killmails k WHERE k.public = 1 AND k.npc = 0 AND k.t >= ? AND $w ORDER BY k.id DESC LIMIT 2000", [time() - 90 * 86400]), 'id'));
    $tal = ['pilots' => [], 'corps' => [], 'allys' => [], 'ships' => []]; $seen = [];
    foreach (att_rows($ids) as $a) {
        if (!$a['char_id']) continue;
        foreach ([['pilots', $a['char_id']], ['corps', $a['corp_id']], ['allys', $a['ally_id']], ['ships', $a['ship_type_id']]] as [$k, $e]) {
            if (!$e || isset($seen["$k:{$a['kill_id']}:$e"])) continue;
            $seen["$k:{$a['kill_id']}:$e"] = 1;
            $tal[$k][(int)$e] = ($tal[$k][(int)$e] ?? 0) + 1;
        }
    }
    $vic = [];
    if ($what !== 'ship') foreach (db_all("SELECT k.ship_type_id s, COUNT(*) n FROM killmails k WHERE k.public = 1 AND k.npc = 0 AND k.t >= ? AND $w GROUP BY k.ship_type_id ORDER BY COUNT(*) DESC LIMIT 10", [time() - 90 * 86400]) as $r) $vic[(int)$r['s']] = (int)$r['n'];
    $top = function (array $m, int $n = 10) { arsort($m); return array_slice($m, 0, $n, true); };
    foreach ($tal as $k => $m) $tal[$k] = $top($m);
    $nm = names_map(array_merge(array_keys($tal['pilots']), array_keys($tal['corps']), array_keys($tal['allys'])));
    $tm = types_map(array_merge(array_keys($tal['ships']), array_keys($vic)));
    $row = fn($m, $f) => array_map($f, array_keys($m), array_values($m));
    $out['tops'] = [
        'pilots' => $row($tal['pilots'], fn($i, $n) => ['id' => $i, 'n' => $n, 'name' => $nm[$i] ?? (string)$i]),
        'corps' => $row(array_filter($tal['corps'], fn($i) => $i >= 98000000 || $i < 1000000, ARRAY_FILTER_USE_KEY), fn($i, $n) => ['id' => $i, 'n' => $n, 'name' => $nm[$i] ?? (string)$i]),
        'allys' => $row($tal['allys'], fn($i, $n) => ['id' => $i, 'n' => $n, 'name' => $nm[$i] ?? (string)$i]),
        'ships' => $row($tal['ships'], fn($i, $n) => ['id' => $i, 'n' => $n, 'name' => $tm[$i]['n'] ?? (string)$i]),
        'victims' => $row($vic, fn($i, $n) => ['id' => $i, 'n' => $n, 'name' => $tm[$i]['n'] ?? (string)$i]),
    ];
    if ($what === 'region') {
        $sy = [];
        foreach (db_all("SELECT k.system_id s, COUNT(*) n FROM killmails k WHERE k.public = 1 AND k.npc = 0 AND k.t >= ? AND $w GROUP BY k.system_id ORDER BY COUNT(*) DESC LIMIT 12", [time() - 30 * 86400]) as $r) {
            $s = system_info((int)$r['s']);
            $sy[] = ['id' => (int)$r['s'], 'n' => (int)$r['n'], 'name' => $s['name'] ?? '', 'sec' => (float)($s['sec'] ?? 0)];
        }
        $out['systemsTop'] = $sy;
    }
    $out['sample'] = count($ids);
    kv_set($key, ['at' => time(), 'd' => $out]);
    return $out;
}

/* ---------- informative extras ---------- */
/** The front page's "right now": kills and ISK per hour for a day, fights in the last 3 hours, busy systems in the last hour. */
function now_panel(string $scope = '', string $ck = 'nowpanel'): array {
    $c = kv_get($ck);
    $sc = $scope !== '' ? " AND $scope" : '';
    if ($c && $c['at'] > time() - 60) return $c['d'];
    $now = time(); $h0 = $now - ($now % 3600) - 23 * 3600;
    $hours = [];
    for ($h = $h0; $h <= $now; $h += 3600) $hours[$h] = ['h' => $h, 'n' => 0, 'isk' => 0];
    $ix = km_tvix();   // see km_tvix: without it, "busiest systems in the last hour" read every kill ever stored
    foreach (db_all("SELECT (t - (t % 3600)) h, COUNT(*) n, COALESCE(SUM(value), 0) isk FROM killmails k$ix WHERE public = 1 AND npc = 0 AND t >= ?$sc GROUP BY (t - (t % 3600))", [$h0]) as $r)
        if (isset($hours[(int)$r['h']])) $hours[(int)$r['h']] = ['h' => (int)$r['h'], 'n' => (int)$r['n'], 'isk' => (float)$r['isk']];
    $rows = db_all("SELECT id, t, system_id, value FROM killmails k$ix WHERE public = 1 AND t >= ?$sc", [$now - 3 * 3600]);
    $fights = cluster($rows, 3);
    usort($fights, fn($a, $b) => [$b['end'] > $now - 1800, $b['isk']] <=> [$a['end'] > $now - 1800, $a['isk']]);
    $f = [];
    foreach (array_slice($fights, 0, 5) as $b) {
        $sy = system_info($b['sys']);
        $ships = array_map(fn($r) => (int)$r['ship_type_id'], db_all('SELECT ship_type_id FROM killmails WHERE id IN (' . implode(',', $b['ids']) . ') ORDER BY value DESC LIMIT 4'));
        $f[] = ['key' => $b['sys'] . '-' . $b['start'], 'sys' => ['id' => $b['sys'], 'name' => $sy['name'] ?? '?', 'sec' => (float)($sy['sec'] ?? 0), 'region' => $sy['region'] ?? ''],
            'count' => count($b['ids']), 'isk' => $b['isk'], 'start' => $b['start'], 'end' => $b['end'], 'live' => $b['end'] > $now - 1800, 'ships' => $ships];
    }
    $hot = [];
    foreach (db_all("SELECT system_id s, COUNT(*) n, SUM(value) isk FROM killmails k$ix WHERE public = 1 AND npc = 0 AND t >= ?$sc GROUP BY system_id ORDER BY COUNT(*) DESC LIMIT 5", [$now - 3600]) as $r) {
        $sy = system_info((int)$r['s']);
        $hot[] = ['id' => (int)$r['s'], 'name' => $sy['name'] ?? '?', 'sec' => (float)($sy['sec'] ?? 0), 'region' => $sy['region'] ?? '', 'n' => (int)$r['n'], 'isk' => (float)$r['isk']];
    }
    $d = ['hours' => array_values($hours), 'fights' => $f, 'hot' => $hot];
    if (!dt_import()) db_soft(fn() => kv_set($ck, ['at' => time(), 'd' => $d]));   // during a downtime import the history writer is the only writer
    return $d;
}

/** One line about how someone fights: usual hull, usual region, active hours, gang size. Cached for 6 hours. */
function entity_facts(string $kind, int $id, bool $private): array {
    $key = "facts:$kind:$id:" . (int)$private;
    $c = kv_get($key);
    if ($c && $c['at'] > time() - 21600) return $c['d'];
    $spec = ent_spec($kind, $id);
    $mine = array_flip($spec['ids']);
    $col = ['character' => 'char_id', 'corporation' => 'corp_id', 'alliance' => 'ally_id', 'account' => 'char_id'][$kind];
    $pub = $private ? '' : ' AND k.public = 1';
    [$jf, $jw] = inv_join($spec, 'kills');
    $rows = db_all("SELECT k.id, k.t, k.system_id, k.n_att, k.solo FROM $jf WHERE $jw AND k.npc = 0$pub GROUP BY i.kid ORDER BY i.kid DESC LIMIT 500");
    $d = ['n' => count($rows)];
    if (!$rows) { kv_set($key, ['at' => time(), 'd' => $d]); return $d; }
    $ships = [];
    foreach (att_rows(array_map(fn($r) => (int)$r['id'], $rows)) as $a)
        if ($a[$col] && isset($mine[(int)$a[$col]]) && $a['ship_type_id']) $ships[(int)$a['ship_type_id']] = ($ships[(int)$a['ship_type_id']] ?? 0) + 1;
    arsort($ships);
    $tm = types_map(array_slice(array_keys($ships), 0, 3));
    $d['ships'] = array_map(fn($t, $n) => ['id' => $t, 'name' => $tm[$t]['n'] ?? (string)$t, 'share' => round($n / max(1, array_sum($ships)) * 100)], array_slice(array_keys($ships), 0, 3), array_slice(array_values($ships), 0, 3));
    $reg = []; $hrs = array_fill(0, 24, 0);
    foreach ($rows as $r) {
        $s = system_info((int)$r['system_id']);
        $rn = ((int)$r['system_id'] >= 31000000 && (int)$r['system_id'] < 32000000) ? 'W-space' : ($s['region'] ?? null);
        if ($rn) $reg[$rn] = ($reg[$rn] ?? 0) + 1;
        $hrs[intdiv((int)$r['t'] % 86400, 3600)]++;
    }
    arsort($reg);
    $d['regions'] = array_map(fn($n, $c) => ['name' => $n, 'share' => round($c / count($rows) * 100)], array_slice(array_keys($reg), 0, 2), array_slice(array_values($reg), 0, 2));
    // busiest 4-hour window
    $best = 0; $bh = 0;
    for ($h = 0; $h < 24; $h++) { $s = 0; for ($j = 0; $j < 4; $j++) $s += $hrs[($h + $j) % 24]; if ($s > $best) { $best = $s; $bh = $h; } }
    $d['peak'] = ['from' => $bh, 'to' => ($bh + 4) % 24, 'share' => round($best / count($rows) * 100)];
    $gang = array_map(fn($r) => (int)$r['n_att'], $rows); sort($gang);
    $d['gang'] = $gang[intdiv(count($gang), 2)];
    $d['solo'] = round(count(array_filter($rows, fn($r) => (int)$r['solo'])) / count($rows) * 100);
    kv_set($key, ['at' => time(), 'd' => $d]);
    return $d;
}
