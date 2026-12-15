<?php
/* Compact killmail storage.

   A killmail is kept as:
   - one row in `killmails` with the fields lists need (time, system, victim, final blow, value), and
     the rest packed into `raw`: varints for every number, a shared id table so repeated corps, ships and
     weapons cost one byte each, then raw deflate. About a fifth of the JSON size.
   - rows in `inv`, one per pilot, corp, alliance or faction on the mail (corps and alliances only once
     per mail, however many members took part). `inv` is the only index we need for "everything X did".
   - for recent days, counters in `roll` so the front page top lists never scan big tables. */

const INV_CHAR = 0, INV_CORP = 1, INV_ALLY = 2, INV_FACTION = 3;   // r = kind * 4 + role
const ROLE_ATT = 0, ROLE_FB = 1, ROLE_VICTIM = 2;
const KIND_CODE = ['character' => INV_CHAR, 'corporation' => INV_CORP, 'alliance' => INV_ALLY, 'account' => INV_CHAR];
const ROLL_DAYS = 15;
const ROLL_PILOT = 0, ROLL_CORP = 1, ROLL_ALLY = 2, ROLL_SHIP = 3, ROLL_SYSTEM = 4;

/* ---------- varints ---------- */
function vint(int $n): string { $s = ''; while ($n >= 0x80) { $s .= chr(($n & 0x7f) | 0x80); $n >>= 7; } return $s . chr($n); }
function rvint(string $b, int &$p): int { $n = 0; $sh = 0; do { $c = ord($b[$p++]); $n |= ($c & 0x7f) << $sh; $sh += 7; } while ($c & 0x80); return $n; }
function zz(int $n): int { return $n >= 0 ? $n << 1 : ((-$n) << 1) - 1; }
function unzz(int $n): int { return ($n & 1) ? -(($n + 1) >> 1) : $n >> 1; }

/* ---------- packing ---------- */
function km_pack(array $km): string {
    $b = km_pack_body($km);
    $z = gzdeflate($b, 9);
    return strlen($z) < strlen($b) ? "\x01" . $z : "\x02" . $b;
}
/** The packed body before deflating (km_body gives it back). A history import packs 32 at a time straight away. */
function km_pack_body(array $km): string {
    $v = $km['victim'];
    $att = $km['attackers'] ?? [];
    // every id the attackers use, sorted, so the deltas are small
    $ids = [];
    foreach ($att as $a) foreach (['character_id', 'corporation_id', 'alliance_id', 'faction_id', 'ship_type_id', 'weapon_type_id'] as $k) if (!empty($a[$k])) $ids[(int)$a[$k]] = 1;
    $ids = array_keys($ids); sort($ids);
    $ix = array_flip($ids);

    $b = vint((int)($v['damage_taken'] ?? 0)) . vint((int)($v['faction_id'] ?? 0));
    if (isset($v['position']['x'])) $b .= "\x01" . pack('g3', (float)$v['position']['x'], (float)$v['position']['y'], (float)$v['position']['z']);
    else $b .= "\x00";
    $b .= km_pack_items($v['items'] ?? []);
    $b .= vint(count($ids));
    $prev = 0;
    foreach ($ids as $id) { $b .= vint($id - $prev); $prev = $id; }
    $b .= vint(count($att));
    foreach ($att as $a) {
        $mask = 0; $refs = '';
        foreach (['character_id' => 1, 'corporation_id' => 2, 'alliance_id' => 4, 'faction_id' => 8, 'ship_type_id' => 16, 'weapon_type_id' => 32] as $k => $bit)
            if (!empty($a[$k])) { $mask |= $bit; $refs .= vint($ix[(int)$a[$k]]); }
        if (!empty($a['final_blow'])) $mask |= 64;
        $b .= chr($mask) . $refs . vint((int)($a['damage_done'] ?? 0)) . vint(zz((int)round(((float)($a['security_status'] ?? 0)) * 10)));
    }
    return $b;
}
/** Store bodies (km_pack_body) as one pack; returns each one's raw value, in order. */
function pack_bodies(array $bodies, int $level = 9): array {
    $data = gzdeflate(vint(count($bodies)) . implode('', array_map(fn($b) => vint(strlen($b)), $bodies)) . implode('', $bodies), $level);
    db_q('INSERT INTO packs (data) VALUES (?)', [$data]);
    $pid = (int)db()->lastInsertId();
    $out = [];
    foreach (array_keys($bodies) as $i) $out[] = "\x03" . vint($pid) . vint($i);
    return $out;
}
function km_pack_items(array $items): string {
    $s = vint(count($items));
    foreach ($items as $it) {
        $s .= vint((int)$it['item_type_id']) . vint((int)$it['flag']) . vint((int)($it['quantity_destroyed'] ?? 0)) . vint((int)($it['quantity_dropped'] ?? 0))
            . chr((int)($it['singleton'] ?? 0)) . km_pack_items($it['items'] ?? []);
    }
    return $s;
}

/** Rebuild the ESI-shaped killmail from a killmails row. Old rows (JSON) still read fine. */
function km_unpack(array $row): array {
    $raw = (string)$row['raw'];
    if ($raw === '') return [];
    if ($raw[0] === '{' || str_starts_with($raw, 'z:')) return raw_unpack($raw);
    $b = km_body($raw);
    $p = 0;
    $v = ['ship_type_id' => (int)$row['ship_type_id']];
    if ($row['v_char']) $v['character_id'] = (int)$row['v_char'];
    if ($row['v_corp']) $v['corporation_id'] = (int)$row['v_corp'];
    if ($row['v_ally']) $v['alliance_id'] = (int)$row['v_ally'];
    $v['damage_taken'] = rvint($b, $p);
    $f = rvint($b, $p); if ($f) $v['faction_id'] = $f;
    if ($b[$p++] === "\x01") { $xyz = unpack('g3', substr($b, $p, 12)); $p += 12; $v['position'] = ['x' => $xyz[1], 'y' => $xyz[2], 'z' => $xyz[3]]; }
    $v['items'] = km_unpack_items($b, $p);
    $n = rvint($b, $p); $ids = []; $prev = 0;
    for ($i = 0; $i < $n; $i++) { $prev += rvint($b, $p); $ids[] = $prev; }
    $na = rvint($b, $p); $att = [];
    for ($i = 0; $i < $na; $i++) {
        $mask = ord($b[$p++]); $a = [];
        foreach (['character_id' => 1, 'corporation_id' => 2, 'alliance_id' => 4, 'faction_id' => 8, 'ship_type_id' => 16, 'weapon_type_id' => 32] as $k => $bit)
            if ($mask & $bit) $a[$k] = $ids[rvint($b, $p)];
        $a['damage_done'] = rvint($b, $p);
        $a['security_status'] = unzz(rvint($b, $p)) / 10;
        $a['final_blow'] = (bool)($mask & 64);
        $att[] = $a;
    }
    return ['killmail_id' => (int)$row['id'], 'killmail_time' => gmdate('Y-m-d\TH:i:s\Z', (int)$row['t']), 'solar_system_id' => (int)$row['system_id'], 'victim' => $v, 'attackers' => $att];
}
/** Just the attackers of a killmails row: km_unpack without building the victim's items (a big fight reads thousands). */
function km_attackers(array $row): array {
    $raw = (string)$row['raw'];
    if ($raw === '') return [];
    if ($raw[0] === '{' || str_starts_with($raw, 'z:')) return raw_unpack($raw)['attackers'] ?? [];
    $b = km_body($raw);
    $p = 0;
    rvint($b, $p); rvint($b, $p);
    if ($b[$p++] === "\x01") $p += 12;
    km_skip_items($b, $p);
    $n = rvint($b, $p); $ids = []; $prev = 0;
    for ($i = 0; $i < $n; $i++) { $prev += rvint($b, $p); $ids[] = $prev; }
    $na = rvint($b, $p); $att = [];
    for ($i = 0; $i < $na; $i++) {
        $mask = ord($b[$p++]); $a = [];
        if ($mask & 1) $a['character_id'] = $ids[rvint($b, $p)];
        if ($mask & 2) $a['corporation_id'] = $ids[rvint($b, $p)];
        if ($mask & 4) $a['alliance_id'] = $ids[rvint($b, $p)];
        if ($mask & 8) $a['faction_id'] = $ids[rvint($b, $p)];
        if ($mask & 16) $a['ship_type_id'] = $ids[rvint($b, $p)];
        if ($mask & 32) $a['weapon_type_id'] = $ids[rvint($b, $p)];
        $a['damage_done'] = rvint($b, $p);
        $a['security_status'] = unzz(rvint($b, $p)) / 10;
        $a['final_blow'] = (bool)($mask & 64);
        $att[] = $a;
    }
    return $att;
}
function km_skip_items(string $b, int &$p): void {
    $n = rvint($b, $p);
    for ($i = 0; $i < $n; $i++) { rvint($b, $p); rvint($b, $p); rvint($b, $p); rvint($b, $p); $p++; km_skip_items($b, $p); }
}
/** The packed body of one mail: stored on its own (1 deflated, 2 plain) or inside a pack of 32 (3). */
function km_body(string $raw): string {
    if ($raw[0] === "\x01") return gzinflate(substr($raw, 1));
    if ($raw[0] === "\x02") return substr($raw, 1);
    $p = 1; $pack = rvint($raw, $p); $ix = rvint($raw, $p);
    $bodies = pack_read($pack);
    return $bodies[$ix] ?? '';
}

/* ---------- packs: 32 neighbouring mails deflated together ----------
   Mails next to each other by id are mostly from the same fights, so they share pilots, corps, ships and
   fits; deflating them together is about a third smaller again than one by one. */
const PACK_SIZE = 32;

function pack_read(int $id): array {
    static $cache = [];
    if (isset($cache[$id])) return $cache[$id];
    $data = db_val('SELECT data FROM packs WHERE id = ?', [$id]);
    if ($data === null) return [];
    $b = gzinflate((string)$data); $p = 0;
    $n = rvint($b, $p); $lens = [];
    for ($i = 0; $i < $n; $i++) $lens[] = rvint($b, $p);
    $out = [];
    foreach ($lens as $len) { $out[] = substr($b, $p, $len); $p += $len; }
    if (count($cache) > 400) $cache = array_slice($cache, -200, null, true);
    return $cache[$id] = $out;
}

/** Pack these mails (already stored one by one) in groups of PACK_SIZE, in id order. */
function pack_ids(array $ids, bool $partial = true): int {
    sort($ids);
    $packed = 0;
    foreach (array_chunk($ids, PACK_SIZE) as $chunk) {
        if (!$partial && count($chunk) < PACK_SIZE) break;
        $rows = db_all('SELECT id, raw FROM killmails WHERE id IN (' . implode(',', array_map('intval', $chunk)) . ') ORDER BY id');
        $rows = array_values(array_filter($rows, fn($r) => $r['raw'] !== '' && ($r['raw'][0] === "\x01" || $r['raw'][0] === "\x02")));
        if (count($rows) < 2) continue;
        $bodies = array_map(fn($r) => km_body((string)$r['raw']), $rows);
        $data = gzdeflate(vint(count($bodies)) . implode('', array_map(fn($b) => vint(strlen($b)), $bodies)) . implode('', $bodies), 9);
        db_q('INSERT INTO packs (data) VALUES (?)', [$data]);
        $pid = (int)db()->lastInsertId();
        foreach ($rows as $i => $r) db_q('UPDATE killmails SET raw = ? WHERE id = ?', ["\x03" . vint($pid) . vint($i), $r['id']]);
        $packed += count($rows);
    }
    return $packed;
}

/** Pack live mails once they are an hour old (they may still change in the first minutes). Runs from cron. */
function pack_compact(float $until, int $minAge = 3600): int {
    $n = 0;
    while (microtime(true) < $until) {
        $cursor = (int)kv_get('pack_cursor', 0);
        $rows = db_all('SELECT id, added, raw FROM killmails WHERE id > ? ORDER BY id LIMIT ' . (PACK_SIZE * 50), [$cursor]);
        if (!$rows) break;
        $ids = []; $seen = $cursor;
        foreach ($rows as $r) {
            $raw = (string)$r['raw'];
            if ($raw !== '' && $raw[0] !== "\x01" && $raw[0] !== "\x02") { if (!$ids) $seen = (int)$r['id']; continue; }   // already packed
            if ($r['added'] > time() - $minAge) break;
            $ids[] = (int)$r['id'];
        }
        $full = $minAge === 0 ? count($ids) : intdiv(count($ids), PACK_SIZE) * PACK_SIZE;   // upgrade packs everything
        if ($full === 0) { if ($seen > $cursor) { kv_set('pack_cursor', $seen); continue; } break; }
        $ids = array_slice($ids, 0, $full);
        $pdo = db(); db_begin();
        try { $n += pack_ids($ids); db_commit(); } catch (Throwable $e) { db_rollback(); throw $e; }
        db_yield();
        kv_set('pack_cursor', end($ids));
    }
    return $n;
}

function km_unpack_items(string $b, int &$p): array {
    $n = rvint($b, $p); $out = [];
    for ($i = 0; $i < $n; $i++) {
        $it = ['item_type_id' => rvint($b, $p), 'flag' => rvint($b, $p), 'quantity_destroyed' => rvint($b, $p), 'quantity_dropped' => rvint($b, $p), 'singleton' => ord($b[$p++])];
        $kids = km_unpack_items($b, $p);
        if ($kids) $it['items'] = $kids;
        if (!$it['quantity_destroyed']) unset($it['quantity_destroyed']);
        if (!$it['quantity_dropped']) unset($it['quantity_dropped']);
        $out[] = $it;
    }
    return $out;
}

/** Attackers of many kills at once, decoded from their packed rows. [kill_id => [attacker, ...]] */
function attackers_of(array $killIds): array {
    static $cache = [];
    $need = array_values(array_diff(array_unique(array_map('intval', $killIds)), array_keys($cache)));
    foreach (array_chunk($need, 400) as $chunk)
        foreach (db_all('SELECT id, t, system_id, ship_type_id, v_char, v_corp, v_ally, raw FROM killmails WHERE id IN (' . implode(',', $chunk) . ')') as $r)
            $cache[(int)$r['id']] = km_attackers($r);
    if (count($cache) > 20000) $cache = array_slice($cache, -10000, null, true);
    $out = [];
    foreach ($killIds as $id) $out[(int)$id] = $cache[(int)$id] ?? [];
    return $out;
}

/* ---------- involvement index ---------- */
function inv_rows(array $km): array {
    $rows = [];
    $put = function (int $id, int $kind, int $role, int $ship) use (&$rows) {
        if ($id <= 0) return;
        $key = "$id:$kind:" . ($role === ROLE_VICTIM ? 'v' : 'a');
        if (isset($rows[$key])) { if ($role === ROLE_FB) $rows[$key][1] = $kind * 4 + ROLE_FB; return; }
        $rows[$key] = [$id, $kind * 4 + $role, $ship];
    };
    $v = $km['victim'];
    $put((int)($v['character_id'] ?? 0), INV_CHAR, ROLE_VICTIM, (int)$v['ship_type_id']);
    $put((int)($v['corporation_id'] ?? 0), INV_CORP, ROLE_VICTIM, 0);
    $put((int)($v['alliance_id'] ?? 0), INV_ALLY, ROLE_VICTIM, 0);
    $put((int)($v['faction_id'] ?? 0), INV_FACTION, ROLE_VICTIM, 0);
    foreach ($km['attackers'] ?? [] as $a) {
        $role = !empty($a['final_blow']) ? ROLE_FB : ROLE_ATT;
        $put((int)($a['character_id'] ?? 0), INV_CHAR, $role, (int)($a['ship_type_id'] ?? 0));
        $put((int)($a['corporation_id'] ?? 0), INV_CORP, $role, 0);
        $put((int)($a['alliance_id'] ?? 0), INV_ALLY, $role, 0);
        $put((int)($a['faction_id'] ?? 0), INV_FACTION, $role, 0);
    }
    return array_values($rows);
}

/** SQL for the kill ids where these entities attacked / lost, e.g. "SELECT kid FROM inv WHERE ...". */
function inv_sql(array $spec, string $side): string {
    $k = $spec['code'];
    $in = $spec['in'];
    $f = (!empty($spec['floor']) ? ' AND kid >= ' . (int)$spec['floor'] : '') . (!empty($spec['ceil']) ? ' AND kid <= ' . (int)$spec['ceil'] : '');   // ent_since / ent_window
    return match ($side) {
        'att' => "SELECT kid FROM inv WHERE eid IN $in AND r IN (" . ($k * 4) . ',' . ($k * 4 + 1) . ")$f",
        'fb' => "SELECT kid FROM inv WHERE eid IN $in AND r = " . ($k * 4 + 1) . $f,
        'vic' => "SELECT kid FROM inv WHERE eid IN $in AND r = " . ($k * 4 + 2) . $f,
        'any' => "SELECT kid FROM inv WHERE eid IN $in AND r IN (" . ($k * 4) . ',' . ($k * 4 + 1) . ',' . ($k * 4 + 2) . ")$f",
    };
}
/*
 * Killmail ids grow with time (CCP hands them out in order), so "mails since $t" is also "ids from about here on".
 * km_floor() finds that id (with a day to spare), and ent_since() puts it on an entity spec: inv_sql() then reads only
 * the entity's recent index rows instead of every one they have. On a big alliance that's the difference between a
 * few hundred rows and a few million. Queries still check k.t, so the floor only ever saves work.
 */
function km_floor(int $t): int {
    static $memo = [];
    $h = $t - $t % 600;
    if (PHP_SAPI === 'cli') unset($memo[$h]);   // a page asks a few times; a job runs for long enough to see new mails
    return $memo[$h] ??= (int)(db_val('SELECT MIN(id) FROM (SELECT id FROM killmails WHERE t >= ? ORDER BY t LIMIT 2000) x', [$h - 86400]) ?? 0);
}
function ent_since(array $spec, int $t): array { $spec['floor'] = km_floor($t); return $spec; }
/** The highest id a mail from before $t can have (a day to spare); 0 when that's close to now. */
function km_ceil(int $t): int {
    static $memo = [];
    $h = $t - $t % 600 + 600;
    if ($h + 86400 >= time()) return 0;
    if (PHP_SAPI === 'cli') unset($memo[$h]);
    return $memo[$h] ??= (int)(db_val('SELECT MAX(id) FROM (SELECT id FROM killmails WHERE t <= ? ORDER BY t DESC LIMIT 2000) x', [$h + 86400]) ?? 0);
}
/** Mails from $a up to $b only (a month's report, a week's summary). */
function ent_window(array $spec, int $a, int $b): array { $spec['floor'] = $a > 0 ? km_floor($a) : 0; $spec['ceil'] = km_ceil($b); return $spec; }
/**
 * For newest-first lists: FROM [0] WHERE [1] ... GROUP BY i.kid ORDER BY i.kid DESC LIMIT n. It walks the entity's
 * index rows newest first and stops at the limit, where k.id IN (SELECT …) collects every row they have first.
 */
function inv_join(array $spec, string $side, string $alias = 'k'): array {
    $k = $spec['code']; $in = $spec['in'];
    $r = match ($side) { 'kills' => [$k * 4, $k * 4 + 1], 'losses', 'vic' => [$k * 4 + 2], 'fb' => [$k * 4 + 1], default => [$k * 4, $k * 4 + 1, $k * 4 + 2] };
    $w = "i.eid IN $in AND i.r IN (" . implode(',', $r) . ')' . (!empty($spec['floor']) ? ' AND i.kid >= ' . (int)$spec['floor'] : '') . (!empty($spec['ceil']) ? ' AND i.kid <= ' . (int)$spec['ceil'] : '');
    if ($side === 'kills') $w .= " AND NOT EXISTS (SELECT 1 FROM inv v WHERE v.eid IN $in AND v.kid = i.kid AND v.r = " . ($k * 4 + 2) . ')';
    return ["inv i CROSS JOIN killmails $alias ON $alias.id = i.kid", $w];
}
/** WHERE fragment on alias k: kills (attacked, did not lose), losses, or both. */
function inv_where(array $spec, string $side, string $alias = 'k'): string {
    $kills = "$alias.id IN (" . inv_sql($spec, 'att') . ") AND $alias.id NOT IN (" . inv_sql($spec, 'vic') . ')';
    $losses = "$alias.id IN (" . inv_sql($spec, 'vic') . ')';
    return match ($side) { 'kills' => $kills, 'losses' => $losses, default => "$alias.id IN (" . inv_sql($spec, 'any') . ')' };
}

/* ---------- writing ---------- */
/** Insert one killmail with its index rows. $m: value, fitted, dropped, destroyed, points, solo, npc, public, src, keep, hash, location. Caller holds the transaction. */
/** A mail's killmails row, all but raw (the packed body). */
function km_row(array $km, array $m): array {
    $v = $km['victim']; $att = $km['attackers'] ?? [];
    $fb = null; foreach ($att as $a) if (!empty($a['final_blow'])) { $fb = $a; break; }
    $fb ??= $att[0] ?? [];
    $t = strtotime($km['killmail_time']);
    $hash = (string)($m['hash'] ?? '');
    return [
        'id' => (int)$km['killmail_id'], 'hash' => preg_match('/^[0-9a-f]{40}$/', $hash) ? hex2bin($hash) : '', 't' => $t, 'system_id' => (int)$km['solar_system_id'],
        'ship_type_id' => (int)$v['ship_type_id'], 'v_char' => $v['character_id'] ?? null, 'v_corp' => $v['corporation_id'] ?? null, 'v_ally' => $v['alliance_id'] ?? null,
        'damage' => (int)($v['damage_taken'] ?? 0), 'value' => round((float)$m['value']), 'fitted' => round((float)$m['fitted']), 'dropped' => round((float)$m['dropped']), 'destroyed' => round((float)$m['destroyed']),
        'points' => (int)($m['points'] ?? 0), 'solo' => (int)$m['solo'], 'npc' => (int)$m['npc'], 'n_att' => count($att),
        'fb_char' => $fb['character_id'] ?? null, 'fb_corp' => $fb['corporation_id'] ?? null, 'fb_ally' => $fb['alliance_id'] ?? null, 'fb_ship' => $fb['ship_type_id'] ?? null,
        'public' => (int)$m['public'], 'src' => $m['src'], 'location_id' => $m['location'] ?? null, 'added' => time(), 'keep' => (int)$m['keep'],
    ];
}
function km_put(array $km, array $m): bool {
    $id = (int)$km['killmail_id'];
    $t = strtotime($km['killmail_time']);
    $row = km_row($km, $m);
    $row['raw'] = $m['raw'] ?? km_pack($km);
    if (!db_insert_ignore('killmails', $row)) return false;
    $rows = inv_rows($km);
    foreach (array_chunk($rows, 150) as $chunk) {
        $sql = (db_is_sqlite() ? 'INSERT OR IGNORE' : 'INSERT IGNORE') . ' INTO inv (eid, kid, r) VALUES ' . implode(',', array_fill(0, count($chunk), '(?,?,?)'));
        $args = [];
        foreach ($chunk as [$eid, $r]) array_push($args, $eid, $id, $r);
        db_q($sql, $args);
    }
    if ($t >= time() - ROLL_DAYS * 86400 && !$m['npc']) roll_add($km, $t, (float)$m['value']);
    stat_add($km, $m);
    if (!db_in_tx()) stat_flush();
    return true;
}

/** Count a recent kill into the front page roll-ups. */
function roll_add(array $km, int $t, float $value = 0, int $n = 1): void {   // $n 0: only the ISK moves (a revalued mail)
    $d = intdiv($t, 86400);
    $inc = [];
    $seen = [];
    foreach ($km['attackers'] ?? [] as $a) {
        if (!empty($a['character_id'])) { $inc[] = [ROLL_PILOT, (int)$a['character_id']]; if (!empty($a['ship_type_id'])) $inc[] = [ROLL_SHIP, (int)$a['ship_type_id']]; }
        foreach ([[ROLL_CORP, 'corporation_id'], [ROLL_ALLY, 'alliance_id']] as [$c, $k]) if (!empty($a[$k]) && !isset($seen["$c:{$a[$k]}"])) { $seen["$c:{$a[$k]}"] = 1; $inc[] = [$c, (int)$a[$k]]; }
    }
    $inc[] = [ROLL_SYSTEM, (int)$km['solar_system_id']];
    $v = (int)round($value);
    $sql = db_is_sqlite() ? 'INSERT INTO roll (d, c, eid, n, v) VALUES (?, ?, ?, ?, ?) ON CONFLICT(d, c, eid) DO UPDATE SET n = n + excluded.n, v = v + excluded.v'
        : 'INSERT INTO roll (d, c, eid, n, v) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE n = n + VALUES(n), v = v + VALUES(v)';
    foreach ($inc as [$c, $eid]) db_q($sql, [$d, $c, $eid, $n, $v]);
}
function roll_prune(): void { db_q('DELETE FROM roll WHERE d < ?', [intdiv(time(), 86400) - ROLL_DAYS]); }

function hash_hex($h): string { $h = (string)$h; return strlen($h) === 20 ? bin2hex($h) : (preg_match('/^[0-9a-f]{40}$/', $h) ? $h : ''); }

/** Attacker rows for kills, shaped like the old attackers table: kill_id, char_id, corp_id, ally_id, ship_type_id, weapon_type_id, damage, final_blow, t. */
function att_rows(array $killIds): array {
    $out = [];
    $ts = [];
    foreach (array_chunk(array_values(array_unique(array_map('intval', $killIds))), 500) as $chunk)
        foreach (db_all('SELECT id, t FROM killmails WHERE id IN (' . implode(',', $chunk) . ')') as $r) $ts[(int)$r['id']] = (int)$r['t'];
    foreach (attackers_of(array_keys($ts)) as $kid => $list) foreach ($list as $a) $out[] = [
        'kill_id' => $kid, 'char_id' => $a['character_id'] ?? null, 'corp_id' => $a['corporation_id'] ?? null, 'ally_id' => $a['alliance_id'] ?? null,
        'ship_type_id' => $a['ship_type_id'] ?? null, 'weapon_type_id' => $a['weapon_type_id'] ?? null, 'damage' => (int)$a['damage_done'], 'final_blow' => $a['final_blow'] ? 1 : 0, 't' => $ts[$kid],
    ];
    return $out;
}

/** Remove kills and their index rows. */
function kill_delete(array $ids): void {
    $ids = array_values(array_unique(array_map('intval', $ids)));
    foreach (array_chunk($ids, 500) as $chunk) {
        $in = implode(',', $chunk);
        // inv is keyed by entity, so find each mail's entities from the mail itself
        $bf = kv_get('stat_bf');
        foreach (db_all("SELECT * FROM killmails WHERE id IN ($in)") as $r) {
            $km = km_unpack($r);
            foreach (inv_rows($km) as [$eid, $role]) db_q('DELETE FROM inv WHERE eid = ? AND kid = ? AND r = ?', [$eid, $r['id'], $role]);
            // take it out of the totals, unless the backfill has not counted it yet
            if (!$bf || !empty($bf['done']) || (int)$r['added'] >= (int)$bf['t0'] || (int)$r['id'] <= (int)$bf['cur']) stat_add($km, $r, -1);
        }
        stat_flush();
        db_q("DELETE FROM killmails WHERE id IN ($in)");
    }
}
