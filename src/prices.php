<?php
/* ISK values, worked out the way zKillboard does, so a kill here shows the same value as there.

   zKillboard prices an item at the kill's date from The Forge's (Jita's region) daily market history: the averages of
   up to 34 days up to the day before the kill, the two cheapest and two dearest left out (the two dearest only, with
   fewer days), and never more than that day's own average. On top of that come a few rules: skins are worth nothing,
   capsules 10k, rare hulls with no real market have set prices, and titans and supercarriers are worth what they cost
   to build (here: CCP's adjusted price, which is that). ESI's all-regions average (/markets/prices) is only the
   fallback for items with no Jita history, as on zKillboard.

   Mails that come with zKillboard's own values keep them. Everything valued here (the history import, privately
   synced mails, added links, war kills) gets these prices, and the sync job revalues what was stored before. */

const PRICE_REGION = 10000002;   // The Forge
const PRICE_SKIN_CAT = 91;

/** zKillboard's set prices for items with no real market (or a manipulated one), by date where they changed. */
function price_fixed(int $type, string $date): ?float {
    switch ($type) {
        case 12478: case 34559: case 44265: case 34558: case 34556: case 34560: case 36902: case 34557: case 44264: return 0.01;
        case 55511: return 30e6;
        case 88001: return $date <= '2025-06-01' ? 10e9 : null;
        case 45645: return 35e9;                                        // Loggerhead
        case 87381: case 42124: return 45e9;                            // Sarathiel, Vehement-class
        case 47512: case 45647: case 47514: case 42242: return 60e9;    // 'Moreau', Caiman, 'Horizon', Dagon
        case 42243: return 70e9;                                        // Chemosh
        case 2834: case 3516: case 11375: return 80e9;                  // Utu, Malice, Freki
        case 3514: return $date <= '2023-12-01' ? 100e9 : 250e9;        // Revenant
        case 3518: case 32788: case 32790: case 32209: case 11942: case 33673: return 100e9;
        case 35779: case 42125: case 42246: case 74141: return 120e9;
        case 2836: case 33675: case 35781: case 45530: case 48636: case 60765: case 74316: case 78414: return 150e9;
        case 33397: case 42245: case 85062: return 200e9;
        case 45531: case 89808: case 48635: case 60764: case 77726: return 230e9;
        case 85229: return 250e9;                                       // Cobra
        case 89807: return 450e9;                                       // Anhinga
        case 45649: return 550e9;                                       // Komodo
        case 42126: return 650e9;                                       // Vanquisher
        case 42241: return $date <= '2019-07-01' ? 350e9 : 650e9;       // Molok
        case 635: case 11011: case 25560: case 33395: return 500e9;
        case 13202: case 11936: case 11938: case 26842: case 78576: return 750e9;
        case 9860: case 11019: return 1e12;                             // Polaris, Cockroach
        case 85236: return 1.25e12;                                     // Python
        case 26840: return 2.5e12;                                      // Raven State Issue
        case 11940: return $date <= '2020-01-25' ? 500e6 : 3.4e12;      // Gold Magnate
    }
    return null;
}

/** A type's group and category, from the stored types (0 when it isn't stored yet). */
function price_kind(int $type): array {
    static $c = [];
    if (isset($c[$type])) return $c[$type];
    $r = db_one('SELECT t.group_id, g.category_id FROM types t LEFT JOIN groups_ g ON g.id = t.group_id WHERE t.id = ?', [$type]);
    if (count($c) > 50000) $c = [];
    $k = [(int)($r['group_id'] ?? 0), (int)($r['category_id'] ?? 0)];
    if ($r && $r['category_id'] !== null) $c[$type] = $k;   // a type not stored yet is looked up again next time
    return $k;
}

/** The day zKillboard prices a kill at: the kill's date, an hour earlier (the day's market figures come out after downtime). */
function price_day(int $t): int { return intdiv($t - 3601, 86400); }

/** What one of $type was worth at time $t (a kill's time; now if 0). */
function price_at(int $type, int $t = 0): float {
    static $memo = [];
    if ($type <= 0) return 0.0;
    $t = $t ?: time();
    $day = price_day($t);
    $key = "$type:$day";
    if (isset($memo[$key])) return $memo[$key];
    if (count($memo) > 200000) $memo = [];
    $p = price_work($type, $day, $sure);
    if ($sure) $memo[$key] = $p;   // a fallback price isn't kept: prices may arrive later in the same run
    return $p;
}
function price_work(int $type, int $day, ?bool &$sure = null): float {
    $sure = true;
    $fixed = price_fixed($type, gmdate('Y-m-d', $day * 86400));
    if ($fixed !== null) return $fixed;
    [$group, $cat] = price_kind($type);
    if ($cat === PRICE_SKIN_CAT) return 0.01;
    if ($group === 29) return 10000.0;                     // capsules
    if ($group === 4513 || $group === 4759) return 200.0;
    if ($group === 30 || $group === 659) {                 // titans, supercarriers: their build cost
        $adj = (float)(db_val('SELECT adj FROM prices WHERE type_id = ?', [$type]) ?? 0);
        if ($adj > 1) return $adj;
    }
    $rows = db_all('SELECT d, avg FROM price_days WHERE type_id = ? AND d <= ? ORDER BY d DESC LIMIT 34', [$type, $day]);
    // older than the history we have (ESI keeps about 13 months): the oldest days we know are the nearest thing
    if (!$rows) $rows = db_all('SELECT d, avg FROM price_days WHERE type_id = ? ORDER BY d LIMIT 34', [$type]);
    if (!$rows) { $sure = false; return price_of($type); }
    $list = array_map(fn($r) => (float)$r['avg'], $rows);
    $onDay = (int)$rows[0]['d'] === $day ? (float)$rows[0]['avg'] : 0.0;
    return price_mean($list, $onDay);
}
/** zKillboard's average of a list of daily prices: the wild ends trimmed, and never above the day's own price. */
function price_mean(array $list, float $onDay = 0.0): float {
    sort($list);
    $n = count($list);
    if ($n >= 34) $list = array_slice($list, 2, $n - 4);
    elseif ($n > 6) $list = array_slice($list, 0, $n - 2);
    if (!$list) $list = [0.01];
    $avg = round(array_sum($list) / count($list), 2);
    if ($onDay > 0 && $onDay < $avg) $avg = $onDay;
    return $avg;
}

/**
 * Keep The Forge's daily history for every item on the market (the types in ESI's price list that kills have used).
 * Each is fetched once a day, after the day's figures are out (about 11:00 UTC). Runs from the sync job; at most
 * 2 requests a second so the rest of ESI stays free. Returns how many types were fetched.
 */
function price_hist_refresh(float $until): int {
    $since = intdiv(time() - 41400, 86400) * 86400 + 41400;   // 11:30 UTC today, or yesterday before then
    $todo = array_map('intval', array_column(db_all('SELECT p.type_id FROM prices p JOIN types t ON t.id = p.type_id LEFT JOIN price_hist h ON h.type_id = p.type_id
        WHERE h.type_id IS NULL OR (h.n > 0 AND h.fetched < ?) OR (h.n = 0 AND h.fetched < ?) ORDER BY h.fetched, p.type_id LIMIT 2000', [$since, time() - 7 * 86400]), 'type_id'));
    $n = 0; $last = 0.0;
    foreach ($todo as $type) {
        if (microtime(true) >= $until) break;
        $pace = (float)cfg('price_pace', 0.5); $gap = microtime(true) - $last; if ($gap < $pace) usleep((int)(($pace - $gap) * 1e6));
        $last = microtime(true);
        $h = esi_quiet('GET', '/markets/' . PRICE_REGION . "/history/?type_id=$type");
        if ($h === false) break;   // ESI is struggling, or its error limit is low: try again next run
        price_hist_store($type, is_array($h) ? $h : []);
        $n++;
    }
    if ($n && !price_hist_pending()) kv_set('price_hist_ready', kv_get('price_hist_ready') ?: time());
    return $n;
}
/** Store one type's daily history (only days newer than what's kept, plus the newest kept day, which can change). */
function price_hist_store(int $type, array $hist): void {
    $have = (int)(db_val('SELECT MAX(d) FROM price_days WHERE type_id = ?', [$type]) ?? 0);
    $n = 0;
    db_batch(function () use ($type, $hist, $have, &$n) {
        foreach ($hist as $r) {
            $d = intdiv((int)strtotime(substr((string)($r['date'] ?? ''), 0, 10) . ' UTC'), 86400);
            $avg = (float)($r['average'] ?? 0);
            if ($d <= 0 || $avg <= 0) continue;
            $n++;
            if ($d < $have) continue;
            db_upsert('price_days', ['type_id' => $type, 'd' => $d, 'avg' => $avg], ['type_id', 'd']);
        }
        db_upsert('price_hist', ['type_id' => $type, 'fetched' => time(), 'n' => max($n, $have ? 1 : 0)], ['type_id']);
    });
}
/** Market types whose history has never been fetched. */
function price_hist_pending(): int {
    return (int)db_val('SELECT COUNT(*) FROM prices p JOIN types t ON t.id = p.type_id LEFT JOIN price_hist h ON h.type_id = p.type_id WHERE h.type_id IS NULL');
}

/** Sum ISK of the items on a mail at the kill's date. Returns [hull, fitted, dropped, destroyed], as zKillboard counts them. */
function km_value(array $km): array {
    $t = (int)strtotime((string)($km['killmail_time'] ?? ''));
    $hull = price_at((int)$km['victim']['ship_type_id'], $t);
    $drop = 0.0; $dest = 0.0; $fit = 0.0;
    $walk = function (array $items) use (&$walk, &$drop, &$dest, &$fit, $t) {
        foreach ($items as $it) {
            $p = ($it['singleton'] ?? 0) == 2 ? 0.01 : price_at((int)$it['item_type_id'], $t);   // blueprint copies count for nothing
            $a = $p * (int)($it['quantity_dropped'] ?? 0);
            $b = $p * (int)($it['quantity_destroyed'] ?? 0);
            $drop += $a; $dest += $b;
            $f = (int)$it['flag'];
            if (($f >= 11 && $f <= 34) || ($f >= 92 && $f <= 99) || ($f >= 125 && $f <= 132)) $fit += $a + $b;
            if (!empty($it['items'])) $walk($it['items']);
        }
    };
    $walk($km['victim']['items'] ?? []);
    return [$hull, $fit + $hull, $drop, $dest + $hull];
}

/**
 * Give a stored mail new values, moving the ISK in the running totals and the front page roll-ups with it.
 * $v: value, fitted, dropped, destroyed (and points, solo, npc from zKillboard, when it has them).
 */
function km_set_values(array $row, array $km, array $v): void {
    $old = (float)$row['value'];
    $set = []; $args = [];
    foreach (['value', 'fitted', 'dropped', 'destroyed'] as $c) if (isset($v[$c])) { $set[] = "$c = ?"; $args[] = round((float)$v[$c]); }
    foreach (['points', 'solo', 'npc'] as $c) if (isset($v[$c])) { $set[] = "$c = ?"; $args[] = (int)$v[$c]; }
    if (!$set) return;
    // points, solo and npc decide who scores what: when they change, take the mail out of the totals and count it again
    $recount = (isset($v['points']) && (int)$v['points'] !== (int)$row['points']) || (isset($v['solo']) && (int)$v['solo'] !== (int)$row['solo'])
        || (isset($v['npc']) && (int)$v['npc'] !== (int)$row['npc']);
    $args[] = (int)$row['id'];
    db_q('UPDATE killmails SET ' . implode(', ', $set) . ' WHERE id = ?', $args);
    $new = (float)($v['value'] ?? $old);
    if ($recount) {
        stat_add($km, $row, -1, false);
        $row2 = array_merge($row, array_intersect_key($v, array_flip(['value', 'points', 'solo', 'npc'])));
        stat_add($km, $row2, 1, false);
    } else stat_isk_shift($km, $row, $old, $new);
    $t = (int)$row['t'];
    if ($t >= time() - ROLL_DAYS * 86400 && !(int)$row['npc'] && (int)round($new) !== (int)round($old)) roll_add($km, $t, round($new) - round($old), 0);
}

/**
 * Revalue the mails this board valued itself (everything but zKillboard's), newest first, with the prices above.
 * Starts once The Forge's history is in, and runs again whenever PRICE_VERSION changes. Resumable; returns how many
 * mails changed value.
 */
const PRICE_VERSION = 1;
function price_revalue(float $until): int {
    if (!kv_get('price_hist_ready')) return 0;
    $s = (array)kv_get('price_reval', []);
    if (($s['v'] ?? 0) !== PRICE_VERSION) $s = ['v' => PRICE_VERSION, 'cur' => PHP_INT_MAX, 'done' => 0, 'n' => 0, 'seen' => 0, 'from' => time()];
    if (!empty($s['done'])) return 0;
    $changed = 0;
    while (microtime(true) < $until) {
        $rows = db_all("SELECT * FROM killmails WHERE id < ? AND src <> 'zkb' ORDER BY id DESC LIMIT 200", [$s['cur']]);
        if (!$rows) { $s['done'] = time(); break; }
        db_begin();
        try {
            foreach ($rows as $row) {
                $km = km_unpack($row);
                [$hull, $fit, $drop, $dest] = km_value($km);
                $v = ['value' => $drop + $dest, 'fitted' => $fit, 'dropped' => $drop, 'destroyed' => $dest];
                if (abs(round($v['value']) - (float)$row['value']) >= 1 || abs(round($fit) - (float)$row['fitted']) >= 1) { km_set_values($row, $km, $v); $changed++; }
            }
            stat_flush();
            db_commit();
        } catch (Throwable $e) { db_rollback(); throw $e; }
        $s['cur'] = (int)end($rows)['id']; $s['seen'] += count($rows);
        db_yield(10);
    }
    $s['n'] += $changed;
    kv_set('price_reval', $s);
    if (!empty($s['done'])) wl_log("prices: revalued {$s['n']} of {$s['seen']} mails with Jita history prices");
    return $changed;
}
