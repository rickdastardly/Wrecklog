<?php
/* EVE Swagger Interface client and the caches that sit on top of it. */

const ESI = 'https://esi.evetech.net';

function esi(string $method, string $path, $payload = null, ?string $token = null, ?array &$hdrOut = null) {
    $h = ['X-Compatibility-Date: ' . cfg('esi_compat_date', '2026-05-19'), 'Accept: application/json'];
    if ($token) $h[] = 'Authorization: Bearer ' . $token;
    $body = null;
    if ($payload !== null) { $body = json_encode($payload); $h[] = 'Content-Type: application/json'; }
    for ($try = 0; $try < 3; $try++) {
        $r = http_req($method, ESI . $path, $h, $body);
        $hdrOut = $r['headers'];
        $left = $r['headers']['x-esi-error-limit-remain'] ?? null;
        if ($left !== null && (int)$left < 15) sleep(max(1, (int)($r['headers']['x-esi-error-limit-reset'] ?? 10)));
        if ($r['status'] === 420 || $r['status'] === 429) { sleep(max(2, (int)($r['headers']['retry-after'] ?? 5))); continue; }
        if ($r['status'] >= 500 || $r['status'] === 0) { usleep(400000 * ($try + 1)); continue; }
        if ($r['status'] < 200 || $r['status'] >= 300) { wl_log("ESI {$r['status']} $method $path " . substr($r['body'], 0, 160)); return null; }
        return json_decode($r['body'], true);
    }
    wl_log("ESI gave up on $method $path");
    return null;
}

/* ---------- names: characters, corporations, alliances ---------- */
/**
 * Look up names we don't have yet. ESI refuses a whole batch (404) when one id in it can't be named (a deleted
 * character, a made-up id on an old mail), and every refusal counts against ESI's error limit. So a refused batch is
 * split in halves until the bad ids are found, and those are remembered (cat 'none') for a week instead of being asked
 * about again on every page.
 */
function names_need(array $ids): void {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0)));
    if (!$ids) return;
    $known = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        foreach (db_all("SELECT id, cat, updated FROM names WHERE id IN ($in)", $chunk) as $r)
            if ($r['cat'] !== 'none' || (int)$r['updated'] > time() - 7 * 86400) $known[(int)$r['id']] = 1;
    }
    $miss = array_values(array_filter($ids, fn($i) => !isset($known[$i])));
    foreach (array_chunk($miss, 900) as $chunk) names_ask($chunk);
}
function names_ask(array $ids, int $depth = 0): void {
    $res = esi_quiet('POST', '/universe/names', $ids);
    if (is_array($res)) {
        // up to 1000 names: saved together, so a background job takes its turn at the database once, not once per name
        db_batch(function () use ($res) { foreach ($res as $r) db_upsert('names', ['id' => $r['id'], 'cat' => $r['category'], 'name' => $r['name'], 'updated' => time()], ['id']); });
        return;
    }
    if ($res === false) return;   // ESI is down or busy: try again another time
    if (count($ids) === 1) {
        // can't be named: remember that, so it isn't asked about on every page
        if (!db_val('SELECT 1 FROM names WHERE id = ?', [$ids[0]])) db_upsert('names', ['id' => $ids[0], 'cat' => 'none', 'name' => '', 'updated' => time()], ['id']);
        else db_q("UPDATE names SET updated = ? WHERE id = ? AND cat = 'none'", [time(), $ids[0]]);
        return;
    }
    if ($depth > 12) return;
    $half = (int)ceil(count($ids) / 2);
    names_ask(array_slice($ids, 0, $half), $depth + 1);
    names_ask(array_slice($ids, $half), $depth + 1);
}
/** ESI, for lookups where a 404 is an answer rather than a fault: returns the data, null for 404 (not logged), false otherwise. */
function esi_quiet(string $method, string $path, $payload = null) {
    $h = ['X-Compatibility-Date: ' . cfg('esi_compat_date', '2026-05-19'), 'Accept: application/json', 'Content-Type: application/json'];
    for ($try = 0; $try < 2; $try++) {
        $r = http_req($method, ESI . $path, $h, $payload === null ? null : json_encode($payload));
        $left = $r['headers']['x-esi-error-limit-remain'] ?? null;
        if ($left !== null && (int)$left < 15) return false;   // nearly out of errors: stop asking, don't sit and wait
        if ($r['status'] === 404) return null;
        if ($r['status'] >= 200 && $r['status'] < 300) return json_decode($r['body'], true);
        if ($r['status'] >= 500 || $r['status'] === 0) { usleep(300000); continue; }
        wl_log("ESI {$r['status']} $method $path " . substr($r['body'], 0, 160));
        return false;
    }
    return false;
}
function names_map(array $ids): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) return [];
    names_need($ids);
    $out = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        foreach (db_all("SELECT id, name, ticker FROM names WHERE id IN ($in) AND cat <> 'none'", $chunk) as $r) $out[(int)$r['id']] = $r['name'];
    }
    return $out;
}

/** Full public record for a character, corporation or alliance, refreshed once a day. */
function entity_info(string $kind, int $id): ?array {
    $row = db_one('SELECT * FROM names WHERE id = ?', [$id]);
    $full = $row && ($kind === 'character' ? $row['corp_id'] !== null : $row['ticker'] !== null);
    $fresh = $full && $row['updated'] > time() - 86400;
    if (!$fresh) {
        $path = ['character' => "/characters/$id", 'corporation' => "/corporations/$id", 'alliance' => "/alliances/$id"][$kind] ?? null;
        $d = $path ? esi('GET', $path) : null;
        if ($d) {
            $rec = ['id' => $id, 'cat' => $kind, 'name' => $d['name'], 'updated' => time(), 'ticker' => $d['ticker'] ?? null,
                'corp_id' => $d['corporation_id'] ?? null, 'ally_id' => $d['alliance_id'] ?? null];
            db_upsert('names', $rec, ['id']);
            // what ESI said, even if the save was skipped (a page doesn't wait while the history import is writing)
            $row = array_merge(db_one('SELECT * FROM names WHERE id = ?', [$id]) ?? [], $rec);
            if ($kind === 'corporation') corp_info_save($id, $d);
        }
    }
    return $row;
}

/* ---------- member counts ---------- */
/* ESI works a corporation's member count out again about once an hour; an alliance's is the sum over its corporations
   (ESI has no figure for the alliance itself, and zKillboard's can be months old). */
const CORP_MEMBERS_TTL = 3600;
const ALLY_MEMBERS_TTL = 3 * 3600;
function corp_info_save(int $id, ?array $d): void {
    if (!$d || !array_key_exists('member_count', $d)) return;
    kv_set("corpinfo:$id", ['members' => $d['member_count'] === null ? null : (int)$d['member_count'], 'ceo' => $d['ceo_id'] ?? null, 'at' => time()]);
}
/**
 * A corporation's member count as ESI last gave it. On a page an old one is shown while the warm job asks ESI again
 * (bg_refresh); only a corp never asked about waits for ESI. null when ESI has never said.
 */
function corp_members(int $id, bool $wait = true): ?int {
    $c = kv_get("corpinfo:$id");
    if (!$c || ($c['at'] ?? 0) < time() - CORP_MEMBERS_TTL) {
        // $wait false (Intel): never asks ESI itself, and the warm job does it next
        if (!$wait) { if (bg_refresh("corpmem:$id") && PHP_SAPI !== 'cli') warm_now(); }
        elseif (PHP_SAPI === 'cli' || !$c) { corp_info_save($id, esi('GET', "/corporations/$id")); $c = kv_get("corpinfo:$id") ?? $c; }
        elseif (bg_refresh("corpmem:$id")) warm_now();
    }
    return isset($c['members']) ? (int)$c['members'] : null;
}
/**
 * An alliance's members: ['members' => pilots in all its corporations, 'corps' => how many corporations, 'missing' =>
 * corporations ESI gave no count for (left out of the sum), 'at' => when]. A big alliance has hundreds of corporations,
 * so a page never counts: it shows the last count and the warm job counts again (null until the first count is in).
 */
function ally_members(int $id, bool $wait = true): ?array {
    $c = kv_get("allymem:$id");
    if (!$c || ($c['at'] ?? 0) < time() - ALLY_MEMBERS_TTL) {
        if (PHP_SAPI === 'cli' && $wait) return ally_members_count($id) ?? $c;
        if (bg_refresh("allymem:$id") && PHP_SAPI !== 'cli') warm_now();
    }
    return $c ?: null;
}
/**
 * For the page header's own request: an alliance never counted is counted right here, by one request at a time per
 * alliance (the rest get null and ask again), rather than waiting for the warm job, which may be busy with a big
 * panel for minutes. A count that is only old is shown as it is and the warm job counts again (ally_members).
 */
function ally_members_now(int $id): ?array {
    $c = ally_members($id);
    if ($c) return $c;
    $dir = WL_ROOT . '/data/run'; if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $lock = @fopen("$dir/allymem-$id.lock", 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return null;
    try {
        @set_time_limit(120); ignore_user_abort(true);
        return kv_get("allymem:$id") ?: ally_members_count($id);
    } finally { flock($lock, LOCK_UN); fclose($lock); @unlink("$dir/allymem-$id.lock"); }
}
function ally_members_count(int $id): ?array {
    // DOTLAN counts every member corp each day: one page to read, where ESI needs a request per corporation
    if ($r = ally_members_dotlan($id)) { kv_set("allymem:$id", $r); return $r; }
    $corps = esi('GET', "/alliances/$id/corporations");
    if (!is_array($corps)) return null;
    $corps = array_values(array_unique(array_map('intval', $corps)));
    $sum = 0; $missing = 0; $ask = []; $old = [];
    foreach ($corps as $cid) {
        $ci = kv_get("corpinfo:$cid");
        if ($ci && isset($ci['members']) && ($ci['at'] ?? 0) > time() - CORP_MEMBERS_TTL) $sum += (int)$ci['members'];
        else { $ask[$cid] = "/corporations/$cid"; $old[$cid] = $ci['members'] ?? null; }
    }
    $got = esi_many($ask);
    db_batch(function () use ($got, $old, &$sum, &$missing) {
        foreach ($got as $cid => $d) {
            if (is_array($d) && isset($d['member_count'])) { corp_info_save($cid, $d); $sum += (int)$d['member_count']; }
            elseif ($old[$cid] !== null) $sum += (int)$old[$cid];   // ESI didn't answer this time: the last count it gave
            else $missing++;
        }
    });
    $r = ['at' => time(), 'members' => $sum, 'corps' => count($corps), 'missing' => $missing, 'src' => 'esi'];
    kv_set("allymem:$id", $r);
    return $r;
}
/** An alliance's pilots and corporations from its DOTLAN page (evemaps.dotlan.net/alliance/<id>), or null if that fails. */
function ally_members_dotlan(int $id): ?array {
    $r = http_req('GET', "https://evemaps.dotlan.net/alliance/$id", ['Accept: text/html'], null, 15);
    if ($r['status'] === 200 && preg_match('~<b>Members</b>\s*</td>\s*<td>\s*([\d,.]+)\s*</td>~i', $r['body'], $m)
        && preg_match('~<b>Corporations</b>\s*</td>\s*<td>\s*([\d,.]+)\s*</td>~i', $r['body'], $c))
        return ['at' => time(), 'members' => (int)preg_replace('/\D/', '', $m[1]), 'corps' => (int)preg_replace('/\D/', '', $c[1]), 'missing' => 0, 'src' => 'dotlan'];
    wl_log("dotlan alliance $id: HTTP {$r['status']}" . ($r['status'] === 200 ? ' (no member count on the page)' : '') . ', adding up ESI instead');
    return null;
}
/**
 * GET several ESI paths, a few at a time: [key => decoded answer, or null]. When ESI says to slow down (its error
 * limit runs low, or it answers 420 or 429), the rest are asked one by one through esi(), which waits as ESI asks.
 */
function esi_many(array $paths, int $atOnce = 8): array {
    $out = array_fill_keys(array_keys($paths), null);
    if (!$paths) return $out;
    $one = function ($k) use ($paths, &$out) { $out[$k] = esi('GET', $paths[$k]); };
    if (getenv('WRECKLOG_FIXTURES') || !function_exists('curl_multi_init')) { foreach (array_keys($paths) as $k) $one($k); return $out; }
    $h = ['X-Compatibility-Date: ' . cfg('esi_compat_date', '2026-05-19'), 'Accept: application/json'];
    $todo = array_keys($paths); $later = []; $slow = false; $live = [];
    $mh = curl_multi_init();
    $start = function ($k) use ($paths, $h, $mh, &$live) {
        $ch = curl_init(ESI . $paths[$k]);
        $hd = new ArrayObject();
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => http_ua(), CURLOPT_HTTPHEADER => $h,
            CURLOPT_HEADERFUNCTION => function ($c, $line) use ($hd) { $p = strpos($line, ':'); if ($p) $hd[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1)); return strlen($line); }]);
        curl_multi_add_handle($mh, $ch);
        $live[spl_object_id($ch)] = [$k, $ch, $hd];
    };
    while ($live || ($todo && !$slow)) {
        while (!$slow && $todo && count($live) < $atOnce) $start(array_shift($todo));
        curl_multi_exec($mh, $running);
        if ($running) curl_multi_select($mh, 1.0);
        while ($info = curl_multi_info_read($mh)) {
            $ch = $info['handle']; [$k, , $hd] = $live[spl_object_id($ch)]; unset($live[spl_object_id($ch)]);
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $body = (string)curl_multi_getcontent($ch);
            curl_multi_remove_handle($mh, $ch); curl_close($ch);
            $left = $hd['x-esi-error-limit-remain'] ?? null;
            if ($status === 420 || $status === 429 || ($left !== null && (int)$left < 30)) $slow = true;
            if ($status >= 200 && $status < 300) $out[$k] = json_decode($body, true);
            elseif ($status === 404) $out[$k] = null;   // a closed corporation
            else $later[] = $k;
        }
    }
    curl_multi_close($mh);
    foreach (array_merge($later, $todo) as $k) $one($k);
    return $out;
}

/* ---------- types, groups, systems ---------- */
/* dogma attributes kept per type: slot counts, hardpoints, hull base stats, resonances, subsystem slot modifiers */
const DOGMA_KEEP = [14, 13, 12, 1137, 1367, 101, 102, 1374, 1375, 1376, 263, 265, 9, 482, 37, 552, 76, 192, 48, 11, 283, 1271, 4,
    271, 274, 273, 272, 267, 270, 269, 268, 113, 110, 111, 109, 1154, 633, 1692, 331];   // 331: which implant slot (1-10)
/* meta groups (attribute 1692): what kind of module it is, shown as a small tag on fits */
const META_GROUPS = [1 => 'Tech I', 2 => 'Tech II', 3 => 'Storyline', 4 => 'Faction', 5 => 'Officer', 6 => 'Deadspace', 14 => 'Tech III',
    15 => 'Abyssal', 17 => 'Premium', 19 => 'Limited Time', 52 => 'Structure Faction', 53 => 'Structure Tech II', 54 => 'Structure Tech I'];
/** A type's dogma, as stored: the attributes in DOGMA_KEEP, its cargo capacity, and 'mg' (meta group, 0 for none). */
function type_attrs(array $t): array {
    $attrs = [];
    foreach ($t['dogma_attributes'] ?? [] as $a) if (in_array((int)$a['attribute_id'], DOGMA_KEEP, true)) $attrs[(int)$a['attribute_id']] = $a['value'];
    if (isset($t['capacity'])) $attrs['cargo'] = $t['capacity'];
    $attrs['mg'] = (int)($attrs[1692] ?? 0);
    $attrs['d2'] = 1;   // stored with the implant slot (331) kept: types stored before 1.43 lack it
    return $attrs;
}
/**
 * Types stored before meta groups were kept don't know theirs yet: ask ESI again for those, until $until.
 * Returns how many were refreshed.
 */
function types_meta(array $ids, float $until, string $mark = '"mg"'): int {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) return 0;
    $in = implode(',', array_fill(0, count($ids), '?'));
    $n = 0;
    foreach (db_all("SELECT id, attrs FROM types WHERE id IN ($in)", $ids) as $r) {
        if ($r['attrs'] && str_contains($r['attrs'], $mark)) continue;
        if (microtime(true) >= $until) break;
        $t = esi('GET', "/universe/types/{$r['id']}");
        if (!$t) continue;
        db_q('UPDATE types SET attrs = ?, updated = ? WHERE id = ?', [json_encode(type_attrs($t)), time(), $r['id']]);
        $n++;
    }
    return $n;
}
/** From the sync job: fill in meta groups for stored types a little at a time, so fits show them without waiting on ESI. */
function types_meta_backfill(float $until): int {
    $ids = array_column(db_all("SELECT id FROM types WHERE attrs IS NULL OR attrs NOT LIKE '%\"mg\"%' ORDER BY id LIMIT 2000"), 'id');
    return types_meta($ids, $until);
}
function types_need(array $ids): void {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) return;
    $in = implode(',', array_fill(0, count($ids), '?'));
    $have = array_column(db_all("SELECT id FROM types WHERE id IN ($in)", $ids), 'id');
    $have = array_flip(array_map('intval', $have));
    $groups = [];
    foreach ($ids as $id) {
        if (isset($have[$id])) continue;
        $t = esi('GET', "/universe/types/$id");
        if (!$t) continue;
        db_upsert('types', ['id' => $id, 'name' => $t['name'], 'group_id' => $t['group_id'] ?? 0, 'attrs' => json_encode(type_attrs($t)), 'updated' => time()], ['id']);
        $groups[] = (int)($t['group_id'] ?? 0);
    }
    foreach (array_unique(array_filter($groups)) as $g) {
        if (db_val('SELECT 1 FROM groups_ WHERE id = ?', [$g])) continue;
        $d = esi('GET', "/universe/groups/$g");
        if ($d) db_upsert('groups_', ['id' => $g, 'name' => $d['name'], 'category_id' => $d['category_id'] ?? 0], ['id']);
    }
}
function groups_need(array $ids): array {
    $out = [];
    foreach (array_unique(array_filter(array_map('intval', $ids))) as $g) {
        $row = db_one('SELECT * FROM groups_ WHERE id = ?', [$g]);
        if (!$row && ($d = esi('GET', "/universe/groups/$g"))) {
            $row = ['id' => $g, 'name' => $d['name'], 'category_id' => $d['category_id'] ?? 0];
            db_upsert('groups_', $row, ['id']);
        }
        if ($row) $out[$g] = $row;
    }
    return $out;
}
function types_map(array $ids): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) return [];
    types_need($ids);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $out = [];
    foreach (db_all("SELECT t.id, t.name, t.group_id, t.attrs, g.name AS grp, g.category_id AS cat FROM types t LEFT JOIN groups_ g ON g.id = t.group_id WHERE t.id IN ($in)", $ids) as $r)
        $out[(int)$r['id']] = ['n' => $r['name'], 'g' => $r['grp'] ?? '', 'gid' => (int)$r['group_id'], 'c' => (int)($r['cat'] ?? 0), 'a' => $r['attrs'] ? json_decode($r['attrs'], true) : []];
    return $out;
}
function system_info(int $id): ?array {
    $row = db_one('SELECT * FROM systems WHERE id = ?', [$id]);
    if ($row) return $row;
    $s = esi('GET', "/universe/systems/$id");
    if (!$s) return null;
    $region = ''; $rid = 0;
    if (!empty($s['constellation_id']) && ($c = esi('GET', "/universe/constellations/{$s['constellation_id']}"))) {
        $rid = (int)$c['region_id'];
        $rc = kv_get("region:$rid");
        if (!$rc && ($r = esi('GET', "/universe/regions/$rid"))) { $rc = $r['name']; kv_set("region:$rid", $rc); }
        $region = (string)$rc;
    }
    $row = ['id' => $id, 'name' => $s['name'], 'sec' => (float)($s['security_status'] ?? 0), 'region_id' => $rid, 'region' => $region];
    db_upsert('systems', $row, ['id']);
    return $row;
}

/* ---------- ESI's all-regions prices: the fallback for items with no Jita history (prices.php) ---------- */
function prices_refresh(bool $force = false): void {
    if (!$force && (int)kv_get('prices_at', 0) > time() - 6 * 3600) return;
    $p = esi('GET', '/markets/prices');
    if (!is_array($p)) return;
    $pdo = db(); db_begin();
    foreach ($p as $r) {
        $v = $r['average_price'] ?? $r['adjusted_price'] ?? null;
        if ($v !== null) db_upsert('prices', ['type_id' => $r['type_id'], 'price' => (float)$v, 'adj' => (float)($r['adjusted_price'] ?? 0), 'updated' => time()], ['type_id']);
    }
    db_commit();
    kv_set('prices_at', time());
}
function price_of(int $type): float {
    if (isset($GLOBALS['WL_PRICE_MAP'])) return $GLOBALS['WL_PRICE_MAP'][$type] ?? 0.0;   // a history worker loads them all at once
    static $c = [];
    if (!empty($c[$type])) return $c[$type];
    $p = (float)(db_val('SELECT price FROM prices WHERE type_id = ?', [$type]) ?? 0);
    if ($p > 0) $c[$type] = $p;   // a missing price is looked up again: prices may arrive later in the same run
    return $p;
}

/* ---------- affiliation, used for corp membership ---------- */
function affiliation_refresh(array $charIds): void {
    foreach (array_chunk(array_values(array_unique($charIds)), 1000) as $chunk) {
        $r = esi('POST', '/characters/affiliation', $chunk);
        if (!is_array($r)) continue;
        foreach ($r as $a) {
            db_q('UPDATE users SET corp_id = ?, ally_id = ? WHERE character_id = ?', [$a['corporation_id'], $a['alliance_id'] ?? null, $a['character_id']]);
            db_q('UPDATE names SET corp_id = ?, ally_id = ? WHERE id = ?', [$a['corporation_id'], $a['alliance_id'] ?? null, $a['character_id']]);
        }
    }
}

/** Exact-name lookup for search. Returns [['id'=>, 'name'=>, 'cat'=>], ...] */
function esi_ids(string $name): array {
    $r = esi('POST', '/universe/ids', [$name]);
    $out = [];
    foreach (['characters' => 'character', 'corporations' => 'corporation', 'alliances' => 'alliance', 'inventory_types' => 'type', 'systems' => 'system'] as $k => $cat)
        foreach ($r[$k] ?? [] as $x) $out[] = ['id' => (int)$x['id'], 'name' => $x['name'], 'cat' => $cat];
    return $out;
}
