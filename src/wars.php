<?php
/* Wars declared in game, from CCP's public ESI: who declared on whom, allies, and the kills ESI lists for each war. */

const WAR_DETAIL_PER_RUN = 120;   // ESI calls for war details per sync run
const WAR_KM_PAGES_PER_RUN = 20;  // killmail pages per sync run

/** Keep the wars table current. New wars first, then active wars every 6 hours, then their killmails. */
function war_sync(float $until): array {
    $done = ['details' => 0, 'kills' => 0];
    if (!cfg('wars', true)) return $done;
    // the newest war ids (ESI lists 2000 at a time, newest first)
    $last = kv_get('wars_list');
    if (!$last || $last['at'] < time() - 3600) {
        $ids = esi('GET', '/wars');
        if (is_array($ids)) {
            $known = array_flip(array_map('intval', array_column(db_all('SELECT id FROM wars WHERE id >= ?', [min($ids ?: [0])]), 'id')));
            foreach ($ids as $id) if (!isset($known[(int)$id])) db_insert_ignore('wars', ['id' => (int)$id, 'updated' => 0]);
            kv_set('wars_list', ['at' => time(), 'n' => count($ids)]);
        }
    }
    // details: never fetched, then running wars every 6 hours, then finished wars once more after they end
    $rows = db_all('SELECT id FROM wars WHERE updated = 0 OR ((finished IS NULL OR finished > ?) AND updated < ?) ORDER BY updated, id DESC LIMIT ' . WAR_DETAIL_PER_RUN, [time() - 86400, time() - 21600]);
    foreach ($rows as $r) {
        if (microtime(true) > $until) break;
        if (war_refresh((int)$r['id'])) $done['details']++;
    }
    // killmails for wars with fighting, oldest refresh first
    $pages = 0;
    foreach (db_all('SELECT id, km_page FROM wars WHERE updated > 0 AND (ag_ships + df_ships) > 0 AND (km_page > 0 OR (km_at < ? AND (finished IS NULL OR finished > km_at - 86400))) ORDER BY km_page DESC, km_at LIMIT 20', [time() - 21600]) as $w) {
        while ($pages < WAR_KM_PAGES_PER_RUN && microtime(true) < $until) {
            $page = max(1, (int)$w['km_page']);
            $hdr = [];
            $list = esi('GET', "/wars/{$w['id']}/killmails?page=$page", null, null, $hdr);
            $pages++;
            if (!is_array($list)) { db_q('UPDATE wars SET km_page = 0, km_at = ? WHERE id = ?', [time(), $w['id']]); break; }
            foreach ($list as $k) {
                db_insert_ignore('war_kills', ['war_id' => (int)$w['id'], 'kid' => (int)$k['killmail_id']]);
                if (!db_val('SELECT 1 FROM killmails WHERE id = ?', [(int)$k['killmail_id']])) { queue_add((int)$k['killmail_id'], (string)$k['killmail_hash'], null, 'war', 7); $done['kills']++; }
            }
            $last = (int)($hdr['x-pages'] ?? 1);
            // a page we already had means everything older is in too, unless this is the first full pass
            if ($page >= $last || !$list) { db_q('UPDATE wars SET km_page = 0, km_at = ? WHERE id = ?', [time(), $w['id']]); break; }
            db_q('UPDATE wars SET km_page = ? WHERE id = ?', [$page + 1, $w['id']]);
            $w['km_page'] = $page + 1;
        }
        if ($pages >= WAR_KM_PAGES_PER_RUN) break;
    }
    return $done;
}

function war_refresh(int $id): bool {
    $d = esi('GET', "/wars/$id");
    if (!is_array($d)) { db_q('UPDATE wars SET updated = ? WHERE id = ?', [time(), $id]); return false; }
    $side = function ($s) { return isset($s['alliance_id']) ? ['alliance', (int)$s['alliance_id']] : ['corporation', (int)($s['corporation_id'] ?? 0)]; };
    [$ak, $ai] = $side($d['aggressor'] ?? []); [$dk, $di] = $side($d['defender'] ?? []);
    $allies = array_map(fn($a) => array_combine(['kind', 'id'], $side($a)), $d['allies'] ?? []);
    $ts = fn($k) => isset($d[$k]) ? strtotime($d[$k]) : null;
    db_upsert('wars', ['id' => $id, 'ag_kind' => $ak, 'ag_id' => $ai, 'df_kind' => $dk, 'df_id' => $di, 'allies' => json_encode($allies),
        'declared' => $ts('declared'), 'started' => $ts('started'), 'finished' => $ts('finished'), 'retracted' => $ts('retracted'),
        'mutual' => !empty($d['mutual']) ? 1 : 0, 'open_allies' => !empty($d['open_for_allies']) ? 1 : 0,
        'ag_isk' => (float)($d['aggressor']['isk_destroyed'] ?? 0), 'ag_ships' => (int)($d['aggressor']['ships_killed'] ?? 0),
        'df_isk' => (float)($d['defender']['isk_destroyed'] ?? 0), 'df_ships' => (int)($d['defender']['ships_killed'] ?? 0), 'updated' => time()], ['id']);
    return true;
}

function war_status(array $w): string {
    $now = time();
    if ($w['finished'] && $w['finished'] <= $now) return 'finished';
    if ($w['retracted'] && $w['retracted'] <= $now) return 'ending';
    if ($w['started'] && $w['started'] > $now) return 'pending';
    return 'active';
}

/** Rows for lists, with names. */
function war_rows(array $rows): array {
    $ids = [];
    foreach ($rows as $w) { $ids[] = (int)$w['ag_id']; $ids[] = (int)$w['df_id']; }
    $nm = names_map($ids);
    $tick = [];
    foreach (array_chunk(array_values(array_unique($ids)), 500) as $c) if ($c) foreach (db_all('SELECT id, ticker FROM names WHERE id IN (' . implode(',', $c) . ')') as $r) $tick[(int)$r['id']] = $r['ticker'];
    return array_map(fn($w) => ['id' => (int)$w['id'], 'status' => war_status($w), 'declared' => (int)$w['declared'], 'started' => (int)$w['started'], 'finished' => $w['finished'] ? (int)$w['finished'] : null,
        'mutual' => (bool)$w['mutual'], 'allies' => count(json_decode((string)$w['allies'], true) ?: []),
        'ag' => ['kind' => $w['ag_kind'], 'id' => (int)$w['ag_id'], 'name' => $nm[(int)$w['ag_id']] ?? '?', 'ticker' => $tick[(int)$w['ag_id']] ?? null, 'isk' => (float)$w['ag_isk'], 'ships' => (int)$w['ag_ships']],
        'df' => ['kind' => $w['df_kind'], 'id' => (int)$w['df_id'], 'name' => $nm[(int)$w['df_id']] ?? '?', 'ticker' => $tick[(int)$w['df_id']] ?? null, 'isk' => (float)$w['df_isk'], 'ships' => (int)$w['df_ships']]], $rows);
}

/** Wars list: active by ISK destroyed, or finished most recent first. */
function wars_list(string $which, int $page = 0): array {
    $now = time();
    $sql = match ($which) {
        'finished' => 'SELECT * FROM wars WHERE updated > 0 AND finished IS NOT NULL AND finished <= ? ORDER BY finished DESC',
        'all' => 'SELECT * FROM wars WHERE updated > 0 AND ? > 0 ORDER BY id DESC',
        default => 'SELECT * FROM wars WHERE updated > 0 AND (finished IS NULL OR finished > ?) ORDER BY (ag_isk + df_isk) DESC, id DESC',
    };
    return war_rows(db_all($sql . ' LIMIT 50 OFFSET ' . max(0, $page) * 50, [$now]));
}
/** Wars one corporation or alliance fought, as aggressor, defender or ally. */
function wars_of(string $kind, int $id): array {
    $rows = db_all('SELECT * FROM wars WHERE ag_id = ? OR df_id = ? ORDER BY id DESC LIMIT 200', [$id, $id]);
    // allies are kept as JSON; a LIKE finds candidates, then check properly
    foreach (db_all('SELECT * FROM wars WHERE allies LIKE ? ORDER BY id DESC LIMIT 100', ['%"id":' . $id . '}%']) as $w)
        if (in_array($id, array_map(fn($a) => (int)$a['id'], json_decode((string)$w['allies'], true) ?: []), true)) $rows[] = $w;
    usort($rows, fn($a, $b) => $b['id'] <=> $a['id']);
    $out = war_rows($rows);
    foreach ($out as &$w) $w['role'] = $w['ag']['id'] === $id ? 'aggressor' : ($w['df']['id'] === $id ? 'defender' : 'ally');
    return $out;
}

function war_page(int $id): ?array {
    $w = db_one('SELECT * FROM wars WHERE id = ? AND updated > 0', [$id]);
    if (!$w) {
        if (!war_refresh($id)) return null;
        $w = db_one('SELECT * FROM wars WHERE id = ?', [$id]);
    }
    $row = war_rows([$w])[0];
    $allies = json_decode((string)$w['allies'], true) ?: [];
    $nm = names_map(array_column($allies, 'id'));
    $row['allyList'] = array_map(fn($a) => $a + ['name' => $nm[$a['id']] ?? (string)$a['id']], $allies);
    $row['openAllies'] = (bool)$w['open_allies'];
    $row['retracted'] = $w['retracted'] ? (int)$w['retracted'] : null;
    // from the mails stored here: which side lost what
    $agIds = array_merge([(int)$w['ag_id']], array_map(fn($a) => (int)$a['id'], $allies));
    $st = db_one('SELECT COUNT(*) n, COALESCE(SUM(value), 0) isk FROM killmails WHERE id IN (SELECT kid FROM war_kills WHERE war_id = ?)', [$id]);
    $dfLost = db_one('SELECT COUNT(*) n, COALESCE(SUM(value), 0) isk FROM killmails WHERE id IN (SELECT kid FROM war_kills WHERE war_id = ?) AND (v_corp = ? OR v_ally = ?)', [$id, $w['df_id'], $w['df_id']]);
    $row['stored'] = ['n' => (int)$st['n'], 'isk' => (float)$st['isk'], 'dfLost' => (int)$dfLost['n'], 'dfLostIsk' => (float)$dfLost['isk'],
        'listed' => (int)db_val('SELECT COUNT(*) FROM war_kills WHERE war_id = ?', [$id])];
    return $row;
}
function war_kills(int $id, int $before): array {
    $w = db_one('SELECT * FROM wars WHERE id = ?', [$id]);
    if (!$w) return [];
    $rows = db_all('SELECT * FROM killmails WHERE id IN (SELECT kid FROM war_kills WHERE war_id = ?)' . ($before ? ' AND id < ' . $before : '') . ' ORDER BY id DESC LIMIT 50', [$id]);
    $df = (int)$w['df_id'];
    // a loss here means the defender lost it
    return array_map(function ($r, $k) use ($df) { $r['loss'] = (int)$k['v_corp'] === $df || (int)$k['v_ally'] === $df; return $r; }, kill_rows($rows), $rows);
}
