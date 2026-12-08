<?php
/* Getting killmails in: zKillboard backfill, RedisQ live feed, ESI private sync, manual adds. */

const ZKB = 'https://zkillboard.com';

/** Ids with a board or on someone's watchlist. Their kills are kept forever; everything else ages out after keep_days. */
function tracked(bool $fresh = false): array {
    static $t = null;
    if ($t !== null && !$fresh) return $t;
    $t = ['char' => [], 'corp' => [], 'ally' => []];
    foreach (db_all('SELECT kind, entity_id FROM boards') as $b) $t[$b['kind']][(int)$b['entity_id']] = 1;
    foreach (db_all('SELECT DISTINCT kind, entity_id FROM watches') as $w) $t[['character' => 'char', 'corporation' => 'corp', 'alliance' => 'ally'][$w['kind']]][(int)$w['entity_id']] = 1;
    return $t;
}
function km_touches_tracked(array $km): bool {
    $t = tracked();
    $hit = fn($x) => isset($t['char'][$x['character_id'] ?? 0]) || isset($t['corp'][$x['corporation_id'] ?? 0]) || isset($t['ally'][$x['alliance_id'] ?? 0]);
    if ($hit($km['victim'] ?? [])) return true;
    foreach ($km['attackers'] ?? [] as $a) if ($hit($a)) return true;
    return false;
}

/** Mark everything already stored for an entity as kept (called when a board or watch starts). */
function keep_mark(string $kind, int $id): void {
    db_q('UPDATE killmails SET keep = 1 WHERE keep = 0 AND id IN (SELECT kid FROM inv WHERE eid = ?)', [$id]);
}

/* raw killmails are stored deflated: about a third of the size */
function raw_pack(array $km): string { return 'z:' . base64_encode(gzdeflate(json_encode($km), 6)); }
function raw_unpack(string $raw): array {
    if (str_starts_with($raw, 'z:')) $raw = gzinflate(base64_decode(substr($raw, 2)));
    return json_decode($raw, true) ?: [];
}

/** Delete old kills that touch no board or watchlist. Runs from cron/sync.php. */
function prune(): int {
    $days = (int)cfg('keep_days', 0);
    if ($days <= 0) return 0;
    $cut = time() - $days * 86400; $n = 0;
    for ($i = 0; $i < 40; $i++) {
        $ids = array_map('intval', array_column(db_all('SELECT id FROM killmails WHERE keep = 0 AND t < ? LIMIT 2000', [$cut]), 'id'));
        if (!$ids) break;
        kill_delete($ids);
        $n += count($ids);
    }
    return $n;
}

/** Sum ISK of the items on a mail from ESI market prices. Returns [hull, fitted, dropped, destroyed]. */
function km_value(array $km): array {
    $hull = price_of((int)$km['victim']['ship_type_id']);
    $drop = 0.0; $dest = 0.0; $fit = 0.0;
    $walk = function (array $items) use (&$walk, &$drop, &$dest, &$fit) {
        foreach ($items as $it) {
            $p = ($it['singleton'] ?? 0) == 2 ? 0.01 : price_of((int)$it['item_type_id']);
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

/** Store one ESI killmail. $zkb is zKillboard's block if we have it. Returns true if it was new. */
function km_store(array $km, ?array $zkb, string $src): bool {
    $id = (int)$km['killmail_id'];
    $exists = db_one('SELECT id, public, src FROM killmails WHERE id = ?', [$id]);
    if ($exists) {
        // a privately synced mail that later shows up on zKillboard becomes public, and takes zKill's values
        if ($src !== 'esi' && !$exists['public']) {
            db_q('UPDATE killmails SET public = 1, src = ? WHERE id = ?', [$src, $id]);
            if ($zkb) db_q('UPDATE killmails SET value = ?, fitted = ?, dropped = ?, destroyed = ?, points = ?, solo = ?, npc = ? WHERE id = ?',
                [(float)($zkb['totalValue'] ?? 0), (float)($zkb['fittedValue'] ?? 0), (float)($zkb['droppedValue'] ?? 0), (float)($zkb['destroyedValue'] ?? 0), (int)($zkb['points'] ?? 0), !empty($zkb['solo']) ? 1 : 0, !empty($zkb['npc']) ? 1 : 0, $id]);
            // now public, so it counts
            $row = db_one('SELECT * FROM killmails WHERE id = ?', [$id]);
            stat_add(km_unpack($row), $row);
            stat_flush();
        }
        return false;
    }
    $att = $km['attackers'] ?? [];
    $players = count(array_filter($att, fn($a) => !empty($a['character_id'])));
    if ($zkb && isset($zkb['totalValue'])) {
        $val = [(float)$zkb['totalValue'], (float)($zkb['fittedValue'] ?? 0), (float)($zkb['droppedValue'] ?? 0), (float)($zkb['destroyedValue'] ?? 0)];
    } else {
        prices_refresh();
        [$hull, $fit, $drop, $dest] = km_value($km);
        $val = [$drop + $dest, $fit, $drop, $dest];
    }
    $pdo = db();
    db_begin();
    try {
        km_put($km, ['hash' => $zkb['hash'] ?? ($km['_hash'] ?? ''), 'value' => $val[0], 'fitted' => $val[1], 'dropped' => $val[2], 'destroyed' => $val[3],
            'points' => (int)($zkb['points'] ?? 0), 'solo' => $zkb ? (!empty($zkb['solo']) ? 1 : 0) : ($players === 1 ? 1 : 0),
            'npc' => $zkb ? (!empty($zkb['npc']) ? 1 : 0) : ($players === 0 ? 1 : 0), 'public' => $src === 'esi' ? 0 : 1, 'src' => $src,
            'location' => $zkb['locationID'] ?? null, 'keep' => ($src === 'esi' || $src === 'link' || (int)cfg('keep_days', 0) <= 0 || km_touches_tracked($km)) ? 1 : 0]);
        db_q('DELETE FROM queue WHERE kill_id = ?', [$id]);
        stat_flush();
        db_commit();
    } catch (Throwable $e) { db_rollback(); throw $e; }
    db_yield(10);
    return true;
}

/** Fill the name, type and system caches for freshly stored mails so pages load without waiting on ESI. */
function km_warm(array $kms): void {
    $ids = []; $types = []; $sys = [];
    foreach ($kms as $km) {
        $v = $km['victim'];
        array_push($ids, $v['character_id'] ?? 0, $v['corporation_id'] ?? 0, $v['alliance_id'] ?? 0, $v['faction_id'] ?? 0);
        $types[] = $v['ship_type_id'];
        foreach ($v['items'] ?? [] as $it) { $types[] = $it['item_type_id']; foreach ($it['items'] ?? [] as $s) $types[] = $s['item_type_id']; }
        foreach ($km['attackers'] ?? [] as $a) {
            array_push($ids, $a['character_id'] ?? 0, $a['corporation_id'] ?? 0, $a['alliance_id'] ?? 0, $a['faction_id'] ?? 0);
            array_push($types, $a['ship_type_id'] ?? 0, $a['weapon_type_id'] ?? 0);
        }
        $sys[] = (int)$km['solar_system_id'];
    }
    names_need($ids);
    types_need($types);
    foreach (array_unique($sys) as $s) system_info($s);
}

function queue_add(int $id, string $hash, ?array $zkb, string $src, int $prio = 5, ?string $tag = null): void {
    if (!$id || !preg_match('/^[0-9a-f]{40}$/', $hash)) return;
    if (db_val('SELECT 1 FROM killmails WHERE id = ?', [$id])) {
        if ($src !== 'esi') db_q('UPDATE killmails SET public = 1 WHERE id = ? AND public = 0', [$id]);
        return;
    }
    db_insert_ignore('queue', ['kill_id' => $id, 'hash' => $hash, 'zkb' => $zkb ? json_encode($zkb) : null, 'src' => $src, 'prio' => $prio, 'added' => time(), 'tag' => $tag]);
}

/** Fetch queued mails from ESI until the time budget runs out. */
function queue_drain(float $until, ?string $tag = null): int {
    $n = 0; $got = [];
    while (microtime(true) < $until) {
        if ($tag === null && PHP_SAPI === 'cli') srv_live_tick();
        $rows = $tag === null ? db_all('SELECT * FROM queue ORDER BY prio, added LIMIT 25') : db_all('SELECT * FROM queue WHERE tag = ? ORDER BY added LIMIT 10', [$tag]);
        if (!$rows) break;
        foreach ($rows as $r) {
            if (microtime(true) >= $until) break 2;
            $km = esi('GET', "/killmails/{$r['kill_id']}/{$r['hash']}/");
            if (!$km) {
                if ($r['tries'] >= 3) db_q('DELETE FROM queue WHERE kill_id = ?', [$r['kill_id']]);
                else db_q('UPDATE queue SET tries = tries + 1, prio = prio + 1 WHERE kill_id = ?', [$r['kill_id']]);
                continue;
            }
            $km['_hash'] = $r['hash'];
            $zkb = $r['zkb'] ? json_decode($r['zkb'], true) : null;
            if ($zkb) $zkb['hash'] ??= $r['hash'];
            if (km_store($km, $zkb, $r['src'])) { $n++; $got[] = $km; }
            else db_q('DELETE FROM queue WHERE kill_id = ?', [$r['kill_id']]);
        }
    }
    if ($got) km_warm($got);
    return $n;
}

/* ---------- zKillboard ---------- */
function zkb_get(string $path) {
    usleep(1100000); // zKillboard asks for no more than about one request a second
    return http_json('GET', ZKB . $path, ['Accept-Encoding: gzip']);
}

/** Pull one page of zKillboard history for a board. */
function backfill_step(array $board): void {
    $page = (int)$board['backfill_page'] + 1;
    $kind = $board['kind'] === 'corp' ? 'corporationID' : 'characterID';
    $rows = zkb_get("/api/$kind/{$board['entity_id']}/page/$page/");
    if (!is_array($rows)) { wl_log("backfill {$board['id']} page $page failed"); return; }
    $fullMails = []; $later = [];
    foreach ($rows as $r) {
        $id = (int)($r['killmail_id'] ?? 0); $zkb = $r['zkb'] ?? null;
        if (!$id || !$zkb) continue;
        if (!empty($r['victim'])) { $r['_hash'] = $zkb['hash']; if (km_store($r, $zkb, 'zkb')) $fullMails[] = $r; }
        else $later[] = [$id, (string)$zkb['hash'], $zkb];
    }
    if ($later) { db_begin(); try { foreach ($later as [$id, $h, $zkb]) queue_add($id, $h, $zkb, 'zkb', 3); db_commit(); } catch (Throwable $e) { db_rollback(); throw $e; } }
    if ($fullMails) km_warm($fullMails);
    $done = count($rows) < 200 || $page >= (int)cfg('backfill_pages', 3);
    db_q('UPDATE boards SET backfill_page = ?, backfill_done = ? WHERE id = ?', [$page, $done ? 1 : 0, $board['id']]);
}

/* ---------- on-demand history for anyone someone looks up ---------- */
const ZKB_KIND = ['character' => 'characterID', 'corporation' => 'corporationID', 'alliance' => 'allianceID'];

/** Start (or refresh, after 6 hours) a pull of an entity's recent zKillboard history. */
function pull_request(string $kind, int $id, bool $force = false): array {
    $tag = "$kind:$id";
    $p = db_one('SELECT * FROM pulls WHERE tag = ?', [$tag]);
    if (!$p || $force || ($p['done'] && $p['requested'] < time() - 6 * 3600)) {
        db_upsert('pulls', ['tag' => $tag, 'kind' => $kind, 'entity_id' => $id, 'pages' => max(1, (int)cfg('lookup_pages', 1)), 'page' => 0, 'found' => 0, 'requested' => time(), 'done' => 0], ['tag']);
    }
    return pull_state($tag);
}
function pull_state(string $tag): array {
    $p = db_one('SELECT * FROM pulls WHERE tag = ?', [$tag]);
    if (!$p) return ['done' => true, 'found' => 0, 'left' => 0];
    $left = (int)db_val('SELECT COUNT(*) FROM queue WHERE tag = ?', [$tag]);
    return ['done' => (bool)$p['done'], 'found' => (int)$p['found'], 'left' => $left, 'listed' => (int)$p['page'] > 0, 'at' => (int)$p['requested']];
}
/** Do some of a pull's work: list the next zKillboard page, then fetch mails from ESI until $until. */
function pull_step(string $tag, float $until): array {
    $p = db_one('SELECT * FROM pulls WHERE tag = ?', [$tag]);
    if (!$p || $p['done']) return pull_state($tag);
    if ((int)$p['page'] < (int)$p['pages']) {
        $page = (int)$p['page'] + 1;
        $rows = zkb_get('/api/' . ZKB_KIND[$p['kind']] . "/{$p['entity_id']}/page/$page/");
        $found = 0; $full = []; $later = [];
        foreach (is_array($rows) ? $rows : [] as $r) {
            $id = (int)($r['killmail_id'] ?? 0); $zkb = $r['zkb'] ?? null;
            if (!$id || !$zkb) continue;
            $found++;
            if (!empty($r['victim'])) { $r['_hash'] = $zkb['hash']; if (km_store($r, $zkb, 'zkb')) $full[] = $r; }
            else $later[] = [$id, (string)$zkb['hash'], $zkb];
        }
        // up to 200 mails to fetch: queued in one go, so a page waits for the database once rather than 200 times
        if ($later) { db_begin(); try { foreach ($later as [$id, $h, $zkb]) queue_add($id, $h, $zkb, 'zkb', 2, $tag); db_commit(); } catch (Throwable $e) { db_rollback(); throw $e; } }
        if ($full) km_warm($full);
        $last = !is_array($rows) || count($rows) < 200;
        db_q('UPDATE pulls SET page = ?, pages = ?, found = found + ? WHERE tag = ?', [$page, $last ? $page : (int)$p['pages'], $found, $tag]);
        $p = db_one('SELECT * FROM pulls WHERE tag = ?', [$tag]);
    }
    queue_drain($until, $tag);
    if ((int)$p['page'] >= (int)$p['pages'] && !db_val('SELECT 1 FROM queue WHERE tag = ?', [$tag])) db_q('UPDATE pulls SET done = ? WHERE tag = ?', [time(), $tag]);
    return pull_state($tag);
}

/** Listen to RedisQ for up to $seconds and keep the kills that touch a board. */
/** Downtime import: RedisQ as usual, but each kill goes in a file (data/history/live) for the history writer to store. */
function redisq_spool(int $seconds): int {
    $end = time() + $seconds; $n = 0;
    $dir = WL_ROOT . '/data/history/live'; if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $url = cfg('redisq_url') . '?' . http_build_query(['queueID' => cfg('redisq_queue'), 'ttw' => 5]);
    while (time() < $end - 6) {
        $r = http_req('GET', $url, ['Accept: application/json'], null, 15);
        if ($r['status'] !== 200) { sleep(3); continue; }
        $pkg = json_decode($r['body'], true)['package'] ?? null;
        if (!$pkg) continue;
        $id = (int)($pkg['killID'] ?? $pkg['killmail']['killmail_id'] ?? 0);
        if ($id <= 0) continue;
        file_put_contents("$dir/$id.json.part", json_encode($pkg)); rename("$dir/$id.json.part", "$dir/$id.json");
        $n++;
    }
    return $n;
}
/** Store the live kills the feed kept in files during a downtime import (the history writer, or the feed after). */
function live_spool_drain(float $until): int {
    $n = 0;
    foreach (glob(WL_ROOT . '/data/history/live/*.json') ?: [] as $f) {
        if (microtime(true) > $until) break;
        $pkg = json_decode((string)@file_get_contents($f), true);
        $zkb = $pkg['zkb'] ?? [];
        $id = (int)($pkg['killID'] ?? $pkg['killmail']['killmail_id'] ?? 0);
        $km = $pkg['killmail'] ?? null;
        if (!$km && !empty($zkb['hash']) && $id) $km = esi('GET', "/killmails/$id/{$zkb['hash']}/");
        if (is_array($km) && (cfg('store_all', true) || km_touches_tracked($km))) { $km['_hash'] = $zkb['hash'] ?? ''; if (km_store($km, $zkb, 'zkb')) $n++; }
        @unlink($f);
    }
    return $n;
}
function redisq_listen(int $seconds): int {
    $end = time() + $seconds; $kept = 0; $batch = [];
    $url = cfg('redisq_url') . '?' . http_build_query(['queueID' => cfg('redisq_queue'), 'ttw' => 5]);
    while (time() < $end - 6) {
        srv_live_tick();   // live machine readings for an open Server panel
        $r = http_req('GET', $url, ['Accept: application/json'], null, 15);
        if ($r['status'] !== 200) { sleep(3); continue; }
        $pkg = json_decode($r['body'], true)['package'] ?? null;
        if (!$pkg) continue;
        $zkb = $pkg['zkb'] ?? [];
        $id = (int)($pkg['killID'] ?? $pkg['killmail']['killmail_id'] ?? 0);
        $km = $pkg['killmail'] ?? null;
        if (!$km && !empty($zkb['hash'])) $km = esi('GET', "/killmails/$id/{$zkb['hash']}/");
        if (!$km || (!cfg('store_all', true) && !km_touches_tracked($km))) continue;
        $km['_hash'] = $zkb['hash'] ?? '';
        if (km_store($km, $zkb, 'zkb')) { $batch[] = $km; $kept++; }
        if (count($batch) >= 20) { km_warm($batch); $batch = []; }
    }
    if ($batch) km_warm($batch);
    return $kept;
}

/** zKillboard's all-time stats for an entity (the Summary box), cached for 12 hours. */
/** Fetch the zKillboard figures pages asked for while showing older ones. Run by the sync job. */
function zkb_refresh_queued(float $until): int {
    $done = [];
    foreach (array_keys((array)kv_get('zq', [])) as $key) {
        if (microtime(true) > $until) break;
        $done[$key] = 1;
        [$kind, $id] = array_pad(explode(':', (string)$key), 2, 0);
        if (in_array($kind, ['character', 'corporation', 'alliance'], true) && (int)$id > 0) zkb_stats($kind, (int)$id);   // keeps the old figures if zKillboard fails
    }
    if ($done) kv_set('zq', array_diff_key((array)kv_get('zq', []), $done));   // anything pages added meanwhile stays
    return count($done);
}
function zkb_stats(string $kind, int $id, bool $allowFetch = true): ?array {
    $key = "zstats:$kind:$id";
    $c = kv_get($key);
    if ($c && $c['at'] > time() - 43200) return $c['d'];
    if (!$allowFetch) return $c['d'] ?? null;
    // a page with older figures shows those straight away (zKillboard can take seconds to answer) and the sync job
    // fetches fresh ones (zkb_refresh_queued); only a first look waits for zKillboard
    if ($c && PHP_SAPI !== 'cli') {
        db_soft(function () use ($kind, $id) { $q = (array)kv_get('zq', []); $q["$kind:$id"] = 1; kv_set('zq', array_slice($q, -300, null, true)); });
        return $c['d'];
    }
    $type = ['character' => 'characterID', 'corporation' => 'corporationID', 'alliance' => 'allianceID'][$kind];
    $r = http_req('GET', ZKB . "/api/stats/$type/$id/", ['Accept: application/json'], null, 8);
    $j = $r['status'] === 200 ? json_decode($r['body'], true) : null;
    if (!is_array($j)) return $c['d'] ?? null;
    $groups = [];
    foreach ($j['groups'] ?? [] as $g) $groups[(int)$g['groupID']] = [(int)($g['shipsDestroyed'] ?? 0), (int)($g['shipsLost'] ?? 0), (float)($g['iskDestroyed'] ?? 0), (float)($g['iskLost'] ?? 0)];
    $meta = groups_need(array_keys($groups));
    $rows = [];
    foreach ($groups as $gid => $g) $rows[] = ['gid' => $gid, 'name' => $meta[$gid]['name'] ?? "Group $gid", 'cat' => (int)($meta[$gid]['category_id'] ?? 0), 'k' => $g[0], 'l' => $g[1], 'ik' => $g[2], 'il' => $g[3]];
    $d = ['groups' => $rows, 'shipsDestroyed' => (int)($j['shipsDestroyed'] ?? 0), 'shipsLost' => (int)($j['shipsLost'] ?? 0),
        'iskDestroyed' => (float)($j['iskDestroyed'] ?? 0), 'iskLost' => (float)($j['iskLost'] ?? 0), 'soloKills' => (int)($j['soloKills'] ?? 0),
        'pointsDestroyed' => isset($j['pointsDestroyed']) ? (int)$j['pointsDestroyed'] : null,
        'activity' => is_array($j['activity'] ?? null) ? array_filter($j['activity'], fn($k) => is_numeric($k), ARRAY_FILTER_USE_KEY) : null,
        'dangerRatio' => $j['dangerRatio'] ?? null, 'gangRatio' => $j['gangRatio'] ?? null, 'secStatus' => $j['info']['secStatus'] ?? null];
    kv_set($key, ['at' => time(), 'd' => $d]);
    return $d;
}

/* ---------- ESI private sync ---------- */
function esi_sync_user(array $u): int {
    $n = 0;
    $tok = sso_access_for($u);
    if (!$tok) return 0;
    if (user_has_scope($u, 'esi-killmails.read_killmails.v1')) {
        $list = esi('GET', "/characters/{$u['character_id']}/killmails/recent", null, $tok);
        foreach ((array)$list as $r) { queue_add((int)$r['killmail_id'], (string)$r['killmail_hash'], null, 'esi', 4); $n++; }
    }
    if ($u['corp_id'] && user_has_scope($u, 'esi-killmails.read_corporation_killmails.v1')) {
        $roles = user_has_scope($u, 'esi-characters.read_corporation_roles.v1') ? esi('GET', "/characters/{$u['character_id']}/roles", null, $tok) : null;
        if (is_array($roles)) db_q('UPDATE users SET roles = ? WHERE character_id = ?', [json_encode($roles['roles'] ?? []), $u['character_id']]);
        if (in_array('Director', $roles['roles'] ?? [], true) && db_val("SELECT 1 FROM boards WHERE kind = 'corp' AND entity_id = ?", [$u['corp_id']])) {
            for ($p = 1; $p <= 5; $p++) {
                $hdr = null;
                $list = esi('GET', "/corporations/{$u['corp_id']}/killmails/recent?page=$p", null, $tok, $hdr);
                foreach ((array)$list as $r) { queue_add((int)$r['killmail_id'], (string)$r['killmail_hash'], null, 'esi', 4); $n++; }
                if ($p >= (int)($hdr['x-pages'] ?? 1)) break;
            }
        }
    }
    db_q('UPDATE users SET last_sync = ? WHERE character_id = ?', [time(), $u['character_id']]);
    return $n;
}

/* ---------- manual add from a link ---------- */
function add_from_link(string $s): ?int {
    $s = trim($s);
    if (preg_match('~killmails/(\d+)/([0-9a-f]{40})~', $s, $m) || preg_match('~^(\d+)[/ :]([0-9a-f]{40})$~', $s, $m)) {
        $id = (int)$m[1]; $hash = $m[2];
        if (db_val('SELECT 1 FROM killmails WHERE id = ?', [$id])) return $id;
        $km = esi('GET', "/killmails/$id/$hash/");
        if (!$km) return null;
        $km['_hash'] = $hash;
        km_store($km, null, 'link'); km_warm([$km]);
        return $id;
    }
    if (preg_match('~(?:zkillboard\.com|eve-kill\.com)/kill(?:mail)?/(\d+)~', $s, $m) || preg_match('~^(\d{6,})$~', $s, $m)) {
        $id = (int)$m[1];
        $have = db_one('SELECT public, raw FROM killmails WHERE id = ?', [$id]);
        if ($have && $have['public']) return $id;
        $r = zkb_get("/api/killID/$id/");
        $z = is_array($r) && $r ? ($r[0]['zkb'] ?? null) : null;
        if (!$z) return $have ? $id : null;
        if ($have) { km_store(km_unpack(db_one('SELECT * FROM killmails WHERE id = ?', [$id])), $z, 'zkb'); return $id; }
        $km = esi('GET', "/killmails/$id/{$z['hash']}/");
        if (!$km) return null;
        $km['_hash'] = $z['hash'];
        km_store($km, $z, 'zkb'); km_warm([$km]);
        return $id;
    }
    return null;
}
