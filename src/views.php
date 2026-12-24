<?php
/* Everything the JSON API returns: rows for lists, the kill page, entity pages, battles, the front page. */

const ENT_COL = [
    'character' => ['v' => 'v_char', 'a' => 'char_id', 'fb' => 'fb_char'],
    'corporation' => ['v' => 'v_corp', 'a' => 'corp_id', 'fb' => 'fb_corp'],
    'alliance' => ['v' => 'v_ally', 'a' => 'ally_id', 'fb' => 'fb_ally'],
];

/** Column names plus the id list for an entity. kind 'account' = all characters linked to one login. */
function ent_spec(string $kind, int $id): array {
    $c = ENT_COL[$kind === 'account' ? 'character' : $kind];
    $c['ids'] = $kind === 'account' ? account_ids_of($id) : [$id];
    $c['code'] = KIND_CODE[$kind];
    $c['in'] = '(' . implode(',', array_map('intval', $c['ids'])) . ')';
    return $c;
}

function ent_ref(array $names, $id): ?array {
    $id = (int)$id;
    return $id ? ['id' => $id, 'name' => $names[$id] ?? (string)$id] : null;
}

/** Compact rows for kill lists. $pov is [kind, id] so each row knows if it is a kill or a loss for that entity. */
function kill_rows(array $rows, ?array $pov = null): array {
    if (!$rows) return [];
    $ids = []; $types = []; $sys = [];
    foreach ($rows as $k) { array_push($ids, $k['v_char'], $k['v_corp'], $k['v_ally'], $k['fb_char'], $k['fb_corp'], $k['fb_ally']); array_push($types, $k['ship_type_id'], $k['fb_ship']); $sys[(int)$k['system_id']] = 1; }
    $n = names_map($ids); $t = types_map($types);
    $s = []; foreach (array_keys($sys) as $sid) $s[$sid] = system_info($sid);
    $out = [];
    $povSpec = $pov ? ent_spec($pov[0], (int)$pov[1]) : null;
    foreach ($rows as $k) {
        $sy = $s[(int)$k['system_id']] ?? null;
        $loss = null;
        if ($pov) $loss = in_array((int)$k[$povSpec['v']], $povSpec['ids'], true);
        $out[] = [
            'id' => (int)$k['id'], 't' => (int)$k['t'], 'value' => (float)$k['value'], 'n' => (int)$k['n_att'], 'solo' => (bool)$k['solo'], 'npc' => (bool)$k['npc'],
            'public' => (bool)$k['public'], 'loss' => $loss,
            'ship' => ['id' => (int)$k['ship_type_id'], 'name' => $t[(int)$k['ship_type_id']]['n'] ?? 'Unknown', 'group' => $t[(int)$k['ship_type_id']]['g'] ?? ''],
            'sys' => $sy ? ['id' => (int)$sy['id'], 'name' => $sy['name'], 'sec' => (float)$sy['sec'], 'region' => $sy['region'], 'rid' => (int)$sy['region_id']] : null,
            'v' => ['char' => ent_ref($n, $k['v_char']), 'corp' => ent_ref($n, $k['v_corp']), 'ally' => ent_ref($n, $k['v_ally'])],
            'fb' => ['char' => ent_ref($n, $k['fb_char']), 'corp' => ent_ref($n, $k['fb_corp']), 'ally' => ent_ref($n, $k['fb_ally']),
                'ship' => $k['fb_ship'] ? ['id' => (int)$k['fb_ship'], 'name' => $t[(int)$k['fb_ship']]['n'] ?? ''] : null],
        ];
    }
    return $out;
}

/* ---------- lists ---------- */
/* ---------- kill list filters: comma-separated tokens, one per group ---------- */
const HULL_CLASSES = [
    'frig' => ['Frigates', ['Frigate', 'Assault Frigate', 'Covert Ops', 'Interceptor', 'Stealth Bomber', 'Electronic Attack Ship', 'Expedition Frigate', 'Logistics Frigate', 'Prototype Exploration Ship', 'Corvette']],
    'dessie' => ['Destroyers', ['Destroyer', 'Interdictor', 'Tactical Destroyer', 'Command Destroyer']],
    'cruiser' => ['Cruisers', ['Cruiser', 'Heavy Assault Cruiser', 'Logistics', 'Force Recon Ship', 'Combat Recon Ship', 'Heavy Interdiction Cruiser', 'Strategic Cruiser', 'Flag Cruiser', 'Expedition Command Ship']],
    'bc' => ['Battlecruisers', ['Combat Battlecruiser', 'Attack Battlecruiser', 'Command Ship']],
    'bs' => ['Battleships', ['Battleship', 'Black Ops', 'Marauder']],
    'cap' => ['Capitals', ['Carrier', 'Dreadnought', 'Lancer Dreadnought', 'Force Auxiliary', 'Capital Industrial Ship']],
    'super' => ['Supercarriers', ['Supercarrier']],
    'titan' => ['Titans', ['Titan']],
    'freighter' => ['Freighters', ['Freighter', 'Jump Freighter']],
    'indy' => ['Industrials', ['Industrial', 'Hauler', 'Deep Space Transport', 'Blockade Runner', 'Transport Ship', 'Mining Barge', 'Exhumer', 'Industrial Command Ship']],
    'pod' => ['Capsules', ['Capsule']],
    'struct' => ['Structures', []],
];
const TZ_HOURS = ['au' => [8, 13], 'ru' => [13, 17], 'eu' => [17, 22], 'use' => [22, 3], 'usw' => [3, 8]];
const CONCORD_CORP = 1000125;

/** Ship and structure type ids per hull class, from ESI's category and group lists. Cached for 30 days. */
function hull_classes(bool $build = true): array {
    $c = kv_get('hullcls');
    if ($c && $c['at'] > time() - 30 * 86400) return $c['d'];
    if (!$build) return $c['d'] ?? [];
    $byName = [];
    foreach (HULL_CLASSES as $k => [, $names]) foreach ($names as $n) $byName[$n] = $k;
    $out = array_fill_keys(array_keys(HULL_CLASSES), []);
    foreach ([6 => null, 65 => 'struct', 23 => 'struct'] as $cat => $force) {
        $cd = esi('GET', "/universe/categories/$cat");
        foreach ($cd['groups'] ?? [] as $gid) {
            $g = esi('GET', "/universe/groups/$gid");
            if (!$g) continue;
            db_upsert('groups_', ['id' => $gid, 'name' => $g['name'], 'category_id' => $cat], ['id']);
            $cls = $force ?? ($byName[$g['name']] ?? null);
            if ($cls) foreach ($g['types'] ?? [] as $t) $out[$cls][] = (int)$t;
        }
    }
    if (array_sum(array_map('count', $out)) === 0) return $c['d'] ?? [];
    kv_set('hullcls', ['at' => time(), 'd' => $out]);
    return $out;
}
function hull_class_of(int $type, bool $reset = false): ?string {
    static $map = null;
    if ($reset) $map = null;
    if ($map === null) { $map = []; foreach (hull_classes(false) as $k => $ids) foreach ($ids as $i) $map[$i] = $k; }
    return $map[$type] ?? null;
}

/** Turn "solo,ns,10b" into SQL on alias k. Unknown tokens are ignored. */
function list_filter_sql(string $f): string {
    $sql = '';
    foreach (array_unique(array_filter(explode(',', $f))) as $t) {
        $sql .= match (true) {
            $t === 'solo' => ' AND k.solo = 1',
            $t === 'npc' => ' AND k.npc = 1',
            $t === 'pvp' => ' AND k.npc = 0',
            $t === 'awox' => ' AND k.npc = 0 AND k.v_corp >= 98000000 AND EXISTS (SELECT 1 FROM inv a WHERE a.eid = k.v_corp AND a.kid = k.id AND a.r IN (' . (INV_CORP * 4) . ',' . (INV_CORP * 4 + 1) . '))',
            $t === 'gank' => ' AND k.system_id IN (SELECT id FROM systems WHERE sec >= 0.45) AND EXISTS (SELECT 1 FROM inv a WHERE a.eid = ' . CONCORD_CORP . ' AND a.kid = k.id AND a.r IN (' . (INV_CORP * 4) . ',' . (INV_CORP * 4 + 1) . '))',
            $t === 'big', $t === '1b' => ' AND k.value >= 1000000000',
            $t === '5b' => ' AND k.value >= 5000000000',
            $t === '10b' => ' AND k.value >= 10000000000',
            $t === '100b' => ' AND k.value >= 100000000000',
            $t === 'hs' => ' AND k.system_id IN (SELECT id FROM systems WHERE sec >= 0.45)',
            $t === 'ls' => ' AND k.system_id IN (SELECT id FROM systems WHERE sec > 0 AND sec < 0.45 AND id < 31000000)',
            $t === 'ns' => ' AND k.system_id IN (SELECT id FROM systems WHERE sec <= 0 AND id < 31000000 AND region_id <> 10000070)',
            $t === 'wh' => ' AND k.system_id BETWEEN 31000000 AND 31999999',
            (bool)preg_match('/^sc:(\d{1,9})$/', $t, $gm) => ' AND k.ship_type_id IN (SELECT id FROM types WHERE group_id = ' . (int)$gm[1] . ')',   // one ship class, from the Summary box (g<n> is gang size)
            $t === 'pv' => ' AND k.system_id IN (SELECT id FROM systems WHERE region_id = 10000070)',
            $t === 'abyss' => ' AND k.system_id BETWEEN 32000000 AND 32999999',
            str_starts_with($t, 'c:') && isset(HULL_CLASSES[substr($t, 2)]) => (function () use ($t) {
                $ids = hull_classes()[substr($t, 2)] ?? [];
                return ' AND k.ship_type_id IN (' . ($ids ? implode(',', array_map('intval', $ids)) : '0') . ')';
            })(),
            preg_match('/^g(\d+)$/', $t, $m) === 1 => (function () use ($m) {
                $bands = [1 => [1, 1], 2 => [2, 4], 5 => [5, 9], 10 => [10, 24], 25 => [25, 49], 50 => [50, 99], 100 => [100, 999999]];
                [$lo, $hi] = $bands[(int)$m[1]] ?? [0, 999999];
                return " AND k.n_att BETWEEN $lo AND $hi";
            })(),
            str_starts_with($t, 'tz:') && isset(TZ_HOURS[substr($t, 3)]) => (function () use ($t) {
                [$a, $b] = TZ_HOURS[substr($t, 3)];
                $h = '((k.t % 86400) - (k.t % 3600)) / 3600';
                return $a < $b ? " AND $h >= $a AND $h < $b" : " AND ($h >= $a OR $h < $b)";
            })(),
            preg_match('/^e:(character|corporation|alliance):(\d+):(att|vic|any)$/', $t, $m) === 1 => (function () use ($m) {
                $c = KIND_CODE[$m[1]] * 4;
                $r = ['att' => [$c, $c + 1], 'vic' => [$c + 2], 'any' => [$c, $c + 1, $c + 2]][$m[3]];
                return ' AND k.id IN (SELECT kid FROM inv WHERE eid = ' . (int)$m[2] . ' AND r IN (' . implode(',', $r) . '))';
            })(),
            preg_match('/^ship:(\d+)$/', $t, $m) === 1 => ' AND k.ship_type_id = ' . (int)$m[1],
            preg_match('/^sys:(\d+)$/', $t, $m) === 1 => ' AND k.system_id = ' . (int)$m[1],
            preg_match('/^reg:(\d+)$/', $t, $m) === 1 => ' AND k.system_id IN (SELECT id FROM systems WHERE region_id = ' . (int)$m[1] . ')',
            preg_match('/^(from|to):(\d{4})(\d{2})(\d{2})$/', $t, $m) === 1 && checkdate((int)$m[3], (int)$m[4], (int)$m[2]) => (function () use ($m) {
                $d = gmmktime(0, 0, 0, (int)$m[3], (int)$m[4], (int)$m[2]);
                return $m[1] === 'from' ? " AND k.t >= $d" : ' AND k.t < ' . ($d + 86400);
            })(),
            preg_match('/^d(\d+)$/', $t, $m) === 1 && (int)$m[1] > 0 => ' AND k.t >= ' . (time() - min(3650, (int)$m[1]) * 86400),
            default => '',
        };
    }
    return $sql;
}

/** Fill in system names, security and region for systems seen on stored kills, so space filters cover them. */
function systems_fill(int $max = 300): int {
    $all = kv_get('sysids');
    if (!$all || $all['at'] < time() - 30 * 86400) {
        $ids = esi('GET', '/universe/systems');
        if (!is_array($ids)) return 0;
        $all = ['at' => time(), 'd' => array_map('intval', $ids)];
        kv_set('sysids', $all);
    }
    $have = array_flip(array_map('intval', array_column(db_all('SELECT id FROM systems'), 'id')));
    $n = 0;
    foreach ($all['d'] as $id) {
        if (isset($have[$id])) continue;
        if (system_info($id)) $n++;
        if ($n >= $max) break;
    }
    return $n;
}

/** Latest public kills, newest first, paged by timestamp. */
function feed(int $before, string $filter, int $limit = 50): array {
    $fs = list_filter_sql($filter);
    if ($fs !== '' && feed_by_index($fs) && ($ix = km_tvix())) {
        // Walking the mails newest first and reading each one to test the filter meant reading gigabytes for a rare
        // one (10b+, ganks, a date years back): 61 seconds. km_tv holds every column these filters need, a few dozen
        // bytes a mail, so walk that by time instead and read only the 50 that match.
        $bt = $before ? (int)db_val('SELECT t FROM killmails WHERE id = ?', [$before]) : 0;
        $w = $before ? " AND k.t <= $bt AND NOT (k.t = $bt AND k.id >= " . (int)$before . ')' : '';
        $ids = array_map(fn($r) => (int)$r['id'], db_all("SELECT k.id FROM killmails k$ix WHERE k.public = 1$fs$w ORDER BY k.t DESC, k.id DESC LIMIT $limit"));
        if (!$ids) return [];
        $by = []; foreach (db_all('SELECT * FROM killmails WHERE id IN (' . implode(',', $ids) . ')') as $r) $by[(int)$r['id']] = $r;
        return kill_rows(array_values(array_filter(array_map(fn($i) => $by[$i] ?? null, $ids))));
    }
    $sql = 'SELECT k.* FROM killmails k WHERE k.public = 1' . $fs . ($before ? ' AND k.id < ?' : '') . ' ORDER BY k.id DESC LIMIT ' . $limit;
    return kill_rows(db_all($sql, $before ? [$before] : []));
}
/** Can this filter be tested on the km_tv index alone? Not with columns it lacks, nor where a narrower index does better (one ship, one system, one pilot). */
function feed_by_index(string $fs): bool {
    preg_match_all('/\bk\.(\w+)/', $fs, $m);
    foreach (array_unique($m[1]) as $c) if (!in_array($c, ['id', 't', 'public', 'npc', 'value', 'ship_type_id', 'system_id', 'dropped', 'src'], true)) return false;
    return !preg_match('/k\.ship_type_id (=|IN \(\d)|k\.id IN|k\.system_id =/', $fs);
}

function entity_kills(string $kind, int $id, string $side, string $filter, int $before, bool $private, int $limit = 50): array {
    $c = ent_spec($kind, $id);
    $pub = $private ? '' : ' AND k.public = 1';
    $fs = list_filter_sql($filter);
    $bt = $before ? ' AND k.id < ' . (int)$before : '';
    [$from, $where] = inv_join($c, $side);
    $bt = $before ? ' AND i.kid < ' . (int)$before : '';
    $rows = db_all("SELECT k.* FROM $from WHERE $where$pub$fs$bt GROUP BY i.kid ORDER BY i.kid DESC LIMIT $limit");
    return kill_rows($rows, [$kind, $id]);
}

/* ---------- entity page ---------- */
function entity_page(string $kind, int $id, ?array $u): ?array {
    $info = entity_info($kind, $id);
    if (!$info) return null;
    $board = isset(KIND_OF[$kind]) ? board_get(KIND_OF[$kind], $id) : null;
    $canView = $board ? board_can_view($board, $u) : true;
    $private = $board && $canView;
    $pub = $private ? '' : ' AND public = 1';
    $local = local_totals($kind, $id, $private);
    // ESI didn't say (it was down, or slow): who they flew for on their newest kill stored here
    if (($kind === 'character' && empty($info['corp_id'])) || ($kind === 'corporation' && ($info['ticker'] ?? null) === null)) {
        [$cid, $aid] = aff_from_kills($kind, $id);
        if ($kind === 'character') $info['corp_id'] = $cid ?: null;
        $info['ally_id'] = $aid ?: ($info['ally_id'] ?? null);
    }
    $n = names_map([$info['corp_id'] ?? 0, $info['ally_id'] ?? 0]);
    $out = [
        'kind' => $kind, 'id' => $id, 'name' => $info['name'], 'ticker' => $info['ticker'],
        'corp' => ent_ref($n, $info['corp_id'] ?? 0), 'ally' => ent_ref($n, $info['ally_id'] ?? 0),
        'local' => $local,
        'zkb' => zkb_stats($kind, $id),
        'board' => null,
        'watching' => watching($u, $kind, $id),
    ];
    if ($kind === 'corporation') $out['members'] = corp_members($id);
    if ($kind === 'alliance') {
        $am = ally_members($id);
        if ($am) $out += ['members' => $am['members'], 'membersPartial' => $am['missing'] > 0, 'corps' => $am['corps'], 'membersSrc' => $am['src'] ?? 'esi', 'membersAt' => $am['at']];
        // not counted yet (the warm job is on it): zKillboard's figure until then
        elseif (isset($out['zkb']['memberCount'])) $out += ['members' => (int)$out['zkb']['memberCount'], 'membersPartial' => false, 'membersApprox' => true, 'corps' => $out['zkb']['corpCount'] ?? null];
    }
    // anyone looked up gets their recent zKillboard history pulled in (boards backfill on their own), unless the full
    // history is stored here already (pulls_wanted)
    if (pulls_wanted() && (!$board || $board['backfill_done'])) $out['pull'] = pull_request($kind, $id);
    $h = hist_state();
    if ($h['enabled'] && $h['oldest']) $out['history'] = ['oldest' => strtotime($h['oldest']), 'complete' => $h['cursor'] !== null && $h['cursor'] < $h['from']];
    if ($board) $out['board'] = [
        'id' => (int)$board['id'], 'visibility' => $board['visibility'], 'canView' => $canView, 'member' => board_is_member($board, $u),
        'admin' => board_can_admin($board, $u), 'blurb' => $board['blurb'], 'backfilling' => !$board['backfill_done'],
        'queued' => (int)db_val('SELECT COUNT(*) FROM queue'),
        'webhook' => board_can_admin($board, $u) ? $board['webhook'] : null, 'webhook_min' => (float)$board['webhook_min'], 'digest' => (bool)kv_get('digest:' . $board['id']),
    ];
    elseif ($u && isset(KIND_OF[$kind]) && (($kind === 'character' && in_array($id, account_ids($u), true)) || ($kind === 'corporation' && (int)$u['corp_id'] === $id)))
        $out['canCreate'] = KIND_OF[$kind];
    return $out;
}

/** [corp, alliance] of a character (or [0, alliance] of a corp) on the newest kill stored here that has them in it. */
function aff_from_kills(string $kind, int $id): array {
    $kid = (int)db_val('SELECT MAX(kid) FROM inv WHERE eid = ?', [$id]);
    $row = $kid ? db_one('SELECT * FROM killmails WHERE id = ?', [$kid]) : null;
    if (!$row) return [0, 0];
    $km = km_unpack($row);
    $key = $kind === 'character' ? 'character_id' : 'corporation_id';
    foreach (array_merge([$km['victim'] ?? []], $km['attackers'] ?? []) as $p)
        if ((int)($p[$key] ?? 0) === $id) return [(int)($p['corporation_id'] ?? 0), (int)($p['alliance_id'] ?? 0)];
    return [0, 0];
}
function local_totals(string $kind, int $id, bool $private): array {
    $c = ent_spec($kind, $id);
    $pub = $private ? '' : ' AND public = 1';
    $pub = $private ? '' : ' AND k.public = 1';
    // public totals are kept as they're stored (stat, all time): no need to count a big alliance's millions of mails
    if (!$private && isset(STAT_KIND[$kind]) && stat_ready()['ready']) {
        $s = db_one('SELECT k, ki, ks, kf, l, li FROM stat WHERE p = 0 AND kind = ? AND eid = ?', [STAT_KIND[$kind], $id]) ?: [];
        return ['kills' => (int)($s['k'] ?? 0), 'losses' => (int)($s['l'] ?? 0), 'iskK' => (float)($s['ki'] ?? 0), 'iskL' => (float)($s['li'] ?? 0), 'solo' => (int)($s['ks'] ?? 0), 'fb' => (int)($s['kf'] ?? 0)];
    }
    // a board's own page also counts its private mails: counted from the mails, kept for 5 minutes
    if ($kind !== 'account') return kv_cached("c:lt:$kind:$id:" . (int)$private, 300, fn() => local_count($c, $pub));
    return local_count($c, $pub);
}
function local_count(array $c, string $pub): array {
    [$fk, $wk] = inv_join($c, 'kills'); [$fl, $wl] = inv_join($c, 'losses'); [$ff, $wf] = inv_join($c, 'fb');
    $kills = db_one("SELECT COUNT(*) n, COALESCE(SUM(k.value),0) isk, COALESCE(SUM(k.solo),0) solo FROM $fk WHERE $wk$pub");
    $losses = db_one("SELECT COUNT(*) n, COALESCE(SUM(k.value),0) isk FROM $fl WHERE $wl$pub");
    $fbs = (int)db_val("SELECT COUNT(*) FROM $ff WHERE $wf AND NOT EXISTS (SELECT 1 FROM inv v WHERE v.eid IN {$c['in']} AND v.kid = i.kid AND v.r = " . ($c['code'] * 4 + 2) . ")$pub");
    return ['kills' => (int)$kills['n'], 'losses' => (int)$losses['n'], 'iskK' => (float)$kills['isk'], 'iskL' => (float)$losses['isk'], 'solo' => (int)$kills['solo'], 'fb' => $fbs];
}

/** The combined page for everything one login flies. Only its owner sees it. */
function account_page(array $u): array {
    $ids = account_ids($u);
    $rows = db_all('SELECT * FROM users WHERE character_id IN (' . implode(',', $ids) . ')');
    $nm = names_map(array_merge($ids, array_column($rows, 'corp_id')));
    $chars = [];
    foreach ($rows as $r) {
        $b = board_get('char', (int)$r['character_id']);
        $chars[] = ['id' => (int)$r['character_id'], 'name' => $r['name'], 'main' => (int)$r['character_id'] === (int)$u['character_id'],
            'corp' => ent_ref($nm, $r['corp_id']), 'sync' => !empty($r['refresh']), 'synced' => (int)$r['last_sync'],
            'board' => $b ? $b['visibility'] : null];
    }
    usort($chars, fn($a, $b) => $b['main'] <=> $a['main'] ?: strcmp($a['name'], $b['name']));
    // all-time numbers: add up zKillboard's stats for each character
    $z = ['shipsDestroyed' => 0, 'shipsLost' => 0, 'iskDestroyed' => 0, 'iskLost' => 0, 'soloKills' => 0, 'groups' => []];
    $any = false;
    foreach ($ids as $cid) {
        $s = zkb_stats('character', $cid);
        if (!$s) continue;
        $any = true;
        foreach (['shipsDestroyed', 'shipsLost', 'iskDestroyed', 'iskLost', 'soloKills'] as $k) $z[$k] += $s[$k];
        foreach ($s['groups'] as $g) {
            $z['groups'][$g['gid']] ??= ['gid' => $g['gid'], 'name' => $g['name'], 'cat' => $g['cat'], 'k' => 0, 'l' => 0, 'ik' => 0, 'il' => 0];
            foreach (['k', 'l', 'ik', 'il'] as $k) $z['groups'][$g['gid']][$k] += $g[$k];
        }
    }
    $z['groups'] = array_values($z['groups']);
    return ['kind' => 'account', 'id' => (int)$u['character_id'], 'name' => $u['name'], 'chars' => $chars,
        'local' => local_totals('account', (int)$u['character_id'], true), 'zkb' => $any ? $z : null];
}

/** Kills and losses per month for the last 12 months. */
function months(string $kind, int $id, bool $private): array {
    // public view: the monthly totals the stats box and rankings use (`stat`), not a year of mails. On a big alliance
    // that was 300,000 mails read off the disk, and the request ran out of time. (Like zKillboard, those leave NPC kills out.)
    if ($private || !isset(STAT_KIND[$kind])) return months_from_mails(ent_spec($kind, $id), $private);
    $out = months_empty();
    $first = months_first();
    $p0 = stat_month($first);
    foreach (db_all('SELECT p, k, ki, l, li FROM stat WHERE eid = ? AND kind = ? AND p BETWEEN ? AND ?', [$id, STAT_KIND[$kind], $p0, $p0 + 11]) as $r) {
        $m = sprintf('%04d-%02d', intdiv((int)$r['p'], 12), (int)$r['p'] % 12 + 1);
        if (isset($out[$m])) $out[$m] = ['m' => $m, 'k' => (int)$r['k'], 'ik' => (float)$r['ki'], 'l' => (int)$r['l'], 'il' => (float)$r['li']];
    }
    return array_values($out);
}
function months_first(): int { return strtotime(gmdate('Y-m-01', strtotime('-11 months', strtotime(gmdate('Y-m-15'))))); }
function months_empty(): array {
    $first = months_first(); $out = [];
    for ($i = 0; $i < 12; $i++) { $m = gmdate('Y-m', strtotime("+$i months", $first)); $out[$m] = ['m' => $m, 'k' => 0, 'ik' => 0.0, 'l' => 0, 'il' => 0.0]; }
    return $out;
}
/** The last 12 months read from the mails themselves: private views (members-only mails count) and combined accounts. */
function months_from_mails(array $c, bool $private): array {
    $first = months_first();
    $c = ent_since($c, $first);
    $out = months_empty();
    $pubk = $private ? '' : ' AND k.public = 1 AND k.npc = 0';
    foreach (db_all('SELECT k.t, k.value FROM killmails k WHERE k.t >= ? AND ' . inv_where($c, 'kills') . $pubk, [$first]) as $r) {
        $m = gmdate('Y-m', (int)$r['t']); if (isset($out[$m])) { $out[$m]['k']++; $out[$m]['ik'] += (float)$r['value']; }
    }
    foreach (db_all('SELECT k.t, k.value FROM killmails k WHERE k.t >= ? AND ' . inv_where($c, 'losses') . $pubk, [$first]) as $r) {
        $m = gmdate('Y-m', (int)$r['t']); if (isset($out[$m])) { $out[$m]['l']++; $out[$m]['il'] += (float)$r['value']; }
    }
    return array_values($out);
}

/** Who in a corp or alliance did what in one month: kills, final blows, solo, ISK, damage, losses. */
function leaderboard(string $kind, int $id, string $month, bool $private): array {
    if (!preg_match('/^\d{4}-\d{2}$/', $month)) $month = gmdate('Y-m');
    $c = ent_spec($kind, $id); $in = $c['in'];
    $from = strtotime("$month-01 00:00:00 UTC"); $to = strtotime('+1 month', $from) - 1;
    $c = ent_window($c, $from, $to);
    $pub = $private ? '' : ' AND k.public = 1';
    $rows = [];
    $blank = fn($id) => ['id' => $id, 'kills' => 0, 'fb' => 0, 'isk' => 0.0, 'solo' => 0, 'dmg' => 0, 'pts' => 0, 'losses' => 0, 'iskL' => 0.0];
    $kills = db_all('SELECT k.id, k.value, k.solo, k.points FROM killmails k WHERE k.t BETWEEN ? AND ? AND ' . inv_where($c, 'kills') . $pub . ' ORDER BY k.id DESC LIMIT 20000', [$from, $to]);
    $byKill = []; foreach ($kills as $k) $byKill[(int)$k['id']] = $k;
    $col = ['character' => 'char_id', 'corporation' => 'corp_id', 'alliance' => 'ally_id', 'account' => 'char_id'][$kind];
    foreach (att_rows(array_keys($byKill)) as $a) {
        if (!$a['char_id'] || !in_array((int)$a[$col], $c['ids'], true)) continue;
        $k = $byKill[$a['kill_id']]; $cid = (int)$a['char_id'];
        $rows[$cid] ??= $blank($cid);
        $rows[$cid]['kills']++; $rows[$cid]['fb'] += $a['final_blow']; $rows[$cid]['isk'] += (float)$k['value']; $rows[$cid]['solo'] += (int)$k['solo']; $rows[$cid]['dmg'] += $a['damage']; $rows[$cid]['pts'] += (int)$k['points'];
    }
    foreach (db_all('SELECT k.v_char id, COUNT(*) n, SUM(k.value) isk FROM killmails k WHERE k.t BETWEEN ? AND ? AND k.v_char IS NOT NULL AND ' . inv_where($c, 'losses') . $pub . ' GROUP BY k.v_char', [$from, $to]) as $r) {
        $rows[(int)$r['id']] ??= $blank((int)$r['id']);
        $rows[(int)$r['id']]['losses'] = (int)$r['n']; $rows[(int)$r['id']]['iskL'] = (float)$r['isk'];
    }
    $nm = names_map(array_keys($rows));
    foreach ($rows as &$r) $r['name'] = $nm[$r['id']] ?? (string)$r['id'];
    unset($r);
    $rows = array_values($rows);
    usort($rows, fn($a, $b) => $b['kills'] <=> $a['kills'] ?: $b['isk'] <=> $a['isk']);
    $monthsList = [];
    for ($i = 0; $i < 12; $i++) $monthsList[] = gmdate('Y-m', strtotime("-$i months", strtotime(gmdate('Y-m-15'))));
    return ['month' => $month, 'months' => $monthsList, 'rows' => $rows,
        'total' => ['kills' => count($kills),
            'pilots' => count(array_filter($rows, fn($r) => $r['kills'] > 0))]];
}

/** Top lists for an entity or for the whole site. $days 0 means everything stored. */
const TOPS_CAP = 10000;
function tops(?string $kind, ?int $id, int $days, bool $private): array {
    $since = $days ? time() - $days * 86400 : 0;
    $pub = $private ? '' : ' AND k.public = 1';
    $limit = 10;
    $res = [];
    if ($kind) {
        $c = $since ? ent_since(ent_spec($kind, $id), $since) : ent_spec($kind, $id);
        // a big alliance has millions of mails: these lists then come from the newest TOPS_CAP of them, found on the index
        // alone (the mail TOPS_CAP back), so a request never reads more than that off the disk. All of them ran out of time.
        $edge = db_val('SELECT kid FROM inv WHERE eid IN ' . $c['in'] . ' AND r IN (' . implode(',', [$c['code'] * 4, $c['code'] * 4 + 1, $c['code'] * 4 + 2]) . ')'
            . (!empty($c['floor']) ? ' AND kid >= ' . (int)$c['floor'] : '') . ' ORDER BY kid DESC LIMIT 1 OFFSET ' . TOPS_CAP);
        if ($edge) { $c['floor'] = (int)$edge; $res['capped'] = TOPS_CAP; }
        $kw = inv_where($c, 'kills') . " AND k.t >= ?$pub";
        $lw = inv_where($c, 'losses') . " AND k.t >= ?$pub";
        $kargs = [$since];
        $res['victims'] = db_all("SELECT k.ship_type_id id, COUNT(*) n FROM killmails k WHERE $kw GROUP BY k.ship_type_id ORDER BY n DESC LIMIT $limit", $kargs);
        $res['systems'] = db_all("SELECT k.system_id id, COUNT(*) n FROM killmails k WHERE (" . inv_where($c, 'all') . ") AND k.t >= ?$pub GROUP BY k.system_id ORDER BY n DESC LIMIT $limit", $kargs);
        $res['opponents'] = db_all("SELECT COALESCE(k.v_ally, k.v_corp) id, COUNT(*) n FROM killmails k WHERE $kw AND k.v_corp IS NOT NULL GROUP BY COALESCE(k.v_ally, k.v_corp) ORDER BY n DESC LIMIT $limit", $kargs);
        $res['hours'] = db_all("SELECT ((k.t % 86400) - (k.t % 3600)) / 3600 h, COUNT(*) n FROM killmails k WHERE $kw GROUP BY ((k.t % 86400) - (k.t % 3600)) / 3600", $kargs);
        // the rest needs each mail's attackers: read the newest few thousand mails
        $col = ['character' => 'char_id', 'corporation' => 'corp_id', 'alliance' => 'ally_id', 'account' => 'char_id'][$kind];
        $killIds = array_map('intval', array_column(db_all("SELECT k.id FROM killmails k WHERE $kw ORDER BY k.id DESC LIMIT 4000", $kargs), 'id'));
        $ships = []; $pilots = [];
        foreach (att_rows($killIds) as $a) {
            if (!in_array((int)$a[$col], $c['ids'], true)) continue;
            if ($a['ship_type_id']) $ships[$a['ship_type_id']] = ($ships[$a['ship_type_id']] ?? 0) + 1;
            if ($a['char_id']) $pilots[$a['char_id']] = ($pilots[$a['char_id']] ?? 0) + 1;
        }
        $top = function (array $m) use ($limit) { arsort($m); return array_map(fn($k, $v) => ['id' => $k, 'n' => $v], array_keys(array_slice($m, 0, $limit, true)), array_slice($m, 0, $limit, true)); };
        $res['ships'] = $top($ships);
        if ($c['code'] !== INV_CHAR) $res['pilots'] = $top($pilots);
        $lossIds = array_map('intval', array_column(db_all("SELECT k.id FROM killmails k WHERE $lw ORDER BY k.id DESC LIMIT 4000", $kargs), 'id'));
        $killers = [];
        $seen = [];
        foreach (att_rows($lossIds) as $a) {
            if (!$a['char_id'] || !$a['corp_id']) continue;
            $g = (int)($a['ally_id'] ?: $a['corp_id']);
            if (isset($seen[$a['kill_id'] . ':' . $g])) continue;
            $seen[$a['kill_id'] . ':' . $g] = 1;
            $killers[$g] = ($killers[$g] ?? 0) + 1;
        }
        $res['killers'] = $top($killers);
    } else {
        // site-wide: counters kept as kills arrive (see roll_add)
        $d0 = intdiv(time(), 86400) - min($days ?: ROLL_DAYS, ROLL_DAYS) + 1;
        $r = fn($c) => db_all("SELECT eid id, SUM(n) n FROM roll WHERE d >= ? AND c = ? GROUP BY eid ORDER BY n DESC LIMIT $limit", [$d0, $c]);
        $res['characters'] = $r(ROLL_PILOT);
        $res['corporations'] = array_values(array_filter($r(ROLL_CORP), fn($x) => $x['id'] >= 98000000 || $x['id'] < 1000000));
        $res['alliances'] = $r(ROLL_ALLY);
        $res['ships'] = $r(ROLL_SHIP);
        $res['systems'] = $r(ROLL_SYSTEM);
    }
    // resolve names
    $ent = []; $typ = [];
    $capped = $res['capped'] ?? null; unset($res['capped']);
    foreach ($res as $key => $rows) foreach ($rows as $r) {
        if (in_array($key, ['ships', 'victims'], true)) $typ[] = $r['id'];
        elseif (!in_array($key, ['systems', 'hours'], true)) $ent[] = $r['id'];
    }
    $nm = names_map($ent); $tm = types_map($typ);
    foreach ($res as $key => &$rows) {
        if ($key === 'hours') { $h = array_fill(0, 24, 0); foreach ($rows as $r) $h[(int)$r['h']] = (int)$r['n']; $rows = $h; continue; }
        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id']; $r['n'] = (int)$r['n'];
            if (in_array($key, ['ships', 'victims'], true)) { $r['name'] = $tm[$r['id']]['n'] ?? ''; $r['group'] = $tm[$r['id']]['g'] ?? ''; }
            elseif ($key === 'systems') { $s = system_info($r['id']); $r['name'] = $s['name'] ?? ''; $r['sec'] = (float)($s['sec'] ?? 0); $r['region'] = $s['region'] ?? ''; }
            else { $r['name'] = $nm[$r['id']] ?? ''; $r['cat'] = db_val("SELECT cat FROM names WHERE id = ? AND cat <> 'none'", [$r['id']]); }
        }
    }
    if ($capped) $res['capped'] = $capped;
    return $res;
}

/** Local summary by ship group, used when zKillboard's stats are unavailable or for private boards. */
function local_summary(string $kind, int $id, bool $private): array {
    $c = ent_spec($kind, $id); $in = $c['in'];
    $pub = $private ? '' : ' AND k.public = 1';
    [$fk, $wk] = inv_join($c, 'kills'); [$fl, $wl] = inv_join($c, 'losses');
    $k = db_all("SELECT k.ship_type_id id, COUNT(*) n, SUM(k.value) isk FROM $fk WHERE $wk$pub GROUP BY k.ship_type_id");
    $l = db_all("SELECT k.ship_type_id id, COUNT(*) n, SUM(k.value) isk FROM $fl WHERE $wl$pub GROUP BY k.ship_type_id");
    $tm = types_map(array_merge(array_column($k, 'id'), array_column($l, 'id')));
    $g = [];
    foreach ([[$k, 'k', 'ik'], [$l, 'l', 'il']] as [$rows, $f, $fi]) foreach ($rows as $r) {
        $t = $tm[(int)$r['id']] ?? ['gid' => 0, 'g' => 'Unknown', 'c' => 0];
        $g[$t['gid']] ??= ['gid' => $t['gid'], 'name' => $t['g'], 'cat' => $t['c'], 'k' => 0, 'l' => 0, 'ik' => 0, 'il' => 0];
        $g[$t['gid']][$f] += (int)$r['n']; $g[$t['gid']][$fi] += (float)$r['isk'];
    }
    return array_values($g);
}

/* ---------- kill page ---------- */
const SLOT_FLAGS = ['lo' => [11, 18], 'mid' => [19, 26], 'hi' => [27, 34], 'rig' => [92, 99], 'sub' => [125, 132]];
function slot_of(int $flag): string {
    foreach (SLOT_FLAGS as $s => [$a, $b]) if ($flag >= $a && $flag <= $b) return $s;
    return match ($flag) { 87 => 'drone', 158 => 'fighter', 5 => 'cargo', 89 => 'implant', 0 => 'other', default => 'hold' };
}

function kill_page(int $id, ?array $u): ?array {
    $k = db_one('SELECT * FROM killmails WHERE id = ?', [$id]);
    if (!$k) return null;
    if (!kill_visible($k, $u)) return ['denied' => true];
    $km = km_unpack($k);
    $v = $km['victim'];
    $ids = [$v['character_id'] ?? 0, $v['corporation_id'] ?? 0, $v['alliance_id'] ?? 0, $v['faction_id'] ?? 0];
    $types = [$v['ship_type_id']];
    foreach ($km['attackers'] as $a) { array_push($ids, $a['character_id'] ?? 0, $a['corporation_id'] ?? 0, $a['alliance_id'] ?? 0, $a['faction_id'] ?? 0); array_push($types, $a['ship_type_id'] ?? 0, $a['weapon_type_id'] ?? 0); }
    $flat = [];
    $walk = function ($items, $parent) use (&$walk, &$flat, &$types) {
        foreach ($items as $it) { $types[] = $it['item_type_id']; $flat[] = [$it, $parent]; if (!empty($it['items'])) $walk($it['items'], (int)$it['item_type_id']); }
    };
    $walk($v['items'] ?? [], null);
    // the victim's items need their meta group (Tech II, Faction, ...) for the tags on the fit; types stored before 1.29 get it now
    // (a second and a half at most, both together: the sync job fills in the rest in the background, types_meta_backfill)
    $metaUntil = microtime(true) + 1.5;
    types_need($types); types_meta(array_map(fn($f) => (int)$f[0]['item_type_id'], $flat), $metaUntil);
    // implants need their slot number (1-10), kept since 1.43: fetch it now for implants stored before
    $imps = array_map(fn($f) => (int)$f[0]['item_type_id'], array_filter($flat, fn($f) => !$f[1] && (int)$f[0]['flag'] === 89));
    if ($imps) types_meta($imps, $metaUntil, '"d2"');
    $nm = names_map($ids); $tm = types_map($types); $sys = system_info((int)$km['solar_system_id']);
    // (prices: kept fresh by the sync job. Fetching all of them here held a page up for the whole download and save.)

    $items = [];
    foreach ($flat as [$it, $parent]) {
        $tid = (int)$it['item_type_id']; $t = $tm[$tid] ?? ['n' => "Type $tid", 'g' => '', 'c' => 0];
        $flag = (int)$it['flag'];
        $slot = $parent ? 'cargo' : slot_of($flag);
        $ix = isset(SLOT_FLAGS[$slot]) ? $flag - SLOT_FLAGS[$slot][0] : null;
        if ($slot === 'implant' && ($is = (int)($t['a'][331] ?? 0)) >= 1 && $is <= 10) $ix = $is - 1;   // implant slot 1-10, as 0-9
        $items[] = ['id' => $tid, 'name' => $t['n'], 'group' => $t['g'], 'cat' => $t['c'], 'flag' => $flag, 'slot' => $slot, 'ix' => $ix,
            'qx' => (int)($it['quantity_destroyed'] ?? 0), 'qd' => (int)($it['quantity_dropped'] ?? 0), 'bpc' => ($it['singleton'] ?? 0) == 2,
            'price' => ($it['singleton'] ?? 0) == 2 ? 0.01 : price_at($tid, (int)$k['t']), 'charge' => $t['c'] === 8, 'in' => $parent ? ($tm[$parent]['n'] ?? '') : null,
            'meta' => (int)($t['a']['mg'] ?? 0)];
    }
    // slot layout from the hull's dogma, plus subsystem modifiers for strategic cruisers
    $ship = $tm[(int)$v['ship_type_id']] ?? ['n' => 'Unknown', 'g' => '', 'c' => 0, 'a' => []];
    $a = $ship['a'] ?? [];
    $lay = ['hi' => (int)($a[14] ?? 0), 'mid' => (int)($a[13] ?? 0), 'lo' => (int)($a[12] ?? 0), 'rig' => (int)($a[1137] ?? 0), 'sub' => (int)($a[1367] ?? 0)];
    foreach ($items as $it) if ($it['slot'] === 'sub') {
        $sa = $tm[$it['id']]['a'] ?? [];
        $lay['hi'] += (int)($sa[1374] ?? 0); $lay['mid'] += (int)($sa[1375] ?? 0); $lay['lo'] += (int)($sa[1376] ?? 0);
    }
    foreach ($items as $it) if (isset($lay[$it['slot']]) && $it['ix'] !== null) $lay[$it['slot']] = max($lay[$it['slot']], $it['ix'] + 1);
    $hull = [];
    foreach (['shield' => 263, 'armor' => 265, 'structure' => 9, 'cap' => 482, 'speed' => 37, 'sig' => 552, 'range' => 76, 'targets' => 192, 'cpu' => 48, 'pg' => 11, 'dronebay' => 283, 'bandwidth' => 1271, 'mass' => 4, 'turrets' => 102, 'launchers' => 101] as $key => $attr)
        if (isset($a[$attr])) $hull[$key] = (float)$a[$attr];
    if (isset($a['cargo'])) $hull['cargo'] = (float)$a['cargo'];
    $res = [];
    foreach (['shield' => [271, 274, 273, 272], 'armor' => [267, 270, 269, 268], 'structure' => [113, 110, 109, 111]] as $layer => $ra)
        if (isset($a[$ra[0]])) $res[$layer] = array_map(fn($x) => round((1 - (float)($a[$x] ?? 1)) * 100, 1), $ra);

    $atts = [];
    foreach ($km['attackers'] as $x) $atts[] = [
        'char' => ent_ref($nm, $x['character_id'] ?? 0), 'corp' => ent_ref($nm, $x['corporation_id'] ?? 0), 'ally' => ent_ref($nm, $x['alliance_id'] ?? 0),
        'faction' => ent_ref($nm, $x['faction_id'] ?? 0),
        'ship' => !empty($x['ship_type_id']) ? ['id' => (int)$x['ship_type_id'], 'name' => $tm[(int)$x['ship_type_id']]['n'] ?? ''] : null,
        'weapon' => !empty($x['weapon_type_id']) ? ['id' => (int)$x['weapon_type_id'], 'name' => $tm[(int)$x['weapon_type_id']]['n'] ?? ''] : null,
        'dmg' => (int)($x['damage_done'] ?? 0), 'fb' => !empty($x['final_blow']), 'sec' => $x['security_status'] ?? null,
    ];
    usort($atts, fn($p, $q) => $q['fb'] <=> $p['fb'] ?: $q['dmg'] <=> $p['dmg']);
    $fbI = array_search(true, array_column($atts, 'fb'), true);
    if ($fbI !== false && $fbI !== 0) array_unshift($atts, array_splice($atts, $fbI, 1)[0]);

    $hullPrice = price_at((int)$v['ship_type_id'], (int)$k['t']);   // what zKillboard values it at on the kill's date
    $loc = $k['location_id'] ? names_map([$k['location_id']])[(int)$k['location_id']] ?? null : null;
    return [
        'id' => $id, 'hash' => hash_hex($k['hash']), 't' => (int)$k['t'], 'public' => (bool)$k['public'], 'src' => $k['src'],
        'sys' => $sys ? ['id' => (int)$sys['id'], 'name' => $sys['name'], 'sec' => (float)$sys['sec'], 'region' => $sys['region'], 'rid' => (int)$sys['region_id']] : null,
        'near' => $loc,
        'ship' => ['id' => (int)$v['ship_type_id'], 'name' => $ship['n'], 'group' => $ship['g'], 'cat' => $ship['c']],
        'victim' => ['char' => ent_ref($nm, $v['character_id'] ?? 0), 'corp' => ent_ref($nm, $v['corporation_id'] ?? 0), 'ally' => ent_ref($nm, $v['alliance_id'] ?? 0), 'faction' => ent_ref($nm, $v['faction_id'] ?? 0), 'damage' => (int)($v['damage_taken'] ?? 0)],
        'value' => ['total' => (float)$k['value'], 'fitted' => (float)$k['fitted'], 'dropped' => (float)$k['dropped'], 'destroyed' => (float)$k['destroyed'], 'hull' => $hullPrice],
        'points' => (int)$k['points'], 'solo' => (bool)$k['solo'], 'npc' => (bool)$k['npc'],
        'layout' => $lay, 'hull' => $hull, 'resists' => $res, 'items' => $items, 'attackers' => $atts,
        'fight' => fight_around($k, $u), 'notes' => notes_for($id, $u), 'noteTags' => NOTE_TAGS, 'comments' => comments_for($id),
        'pos' => $v['position'] ?? null,
        // the older and newer kill buttons (← and →). Not 'prev': that's the "Previously" panel below (kill_prev)
        'older' => (int)db_val('SELECT MAX(id) FROM killmails WHERE id < ? AND public = 1', [$id]) ?: null,
        'next' => (int)db_val('SELECT MIN(id) FROM killmails WHERE id > ? AND public = 1', [$id]) ?: null,
        'tags' => kill_tags($k, $km, $sys),
        'prev' => kill_prev($k, $km, $u),
        'breakdown' => kill_breakdown($items, $hullPrice),
    ];
}

/** "Previously": the victim's other recent losses and the final blow pilot's other recent kills. */
function kill_prev(array $k, array $km, ?array $u): array {
    $out = ['victim' => [], 'fb' => []];
    $vc = (int)($km['victim']['character_id'] ?? 0);
    $fb = 0; foreach ($km['attackers'] as $a) if (!empty($a['final_blow'])) $fb = (int)($a['character_id'] ?? 0);
    $q = fn($cid, $side) => array_values(array_filter(db_all('SELECT k.* FROM ' . implode(' WHERE ', inv_join(ent_spec('character', $cid), $side === 'all' ? 'any' : $side)) . ' AND k.id <> ? GROUP BY i.kid ORDER BY i.kid DESC LIMIT 12', [$k['id']]), fn($r) => kill_visible($r, $u)));
    if ($vc) $out['victim'] = kill_rows(array_slice($q($vc, 'losses'), 0, 5));
    if ($fb) $out['fb'] = kill_rows(array_slice($q($fb, 'kills'), 0, 5));
    return $out;
}

/** Labels for the kill page, in the spirit of zKillboard's and EVE-KILL's. */
function kill_tags(array $k, array $km, ?array $sys): array {
    $t = [];
    $vc = (int)($km['victim']['corporation_id'] ?? 0);
    $corps = array_map(fn($a) => (int)($a['corporation_id'] ?? 0), array_filter($km['attackers'], fn($a) => !empty($a['character_id'])));
    if ((int)$k['solo']) $t[] = 'Solo';
    if ($vc >= 98000000 && in_array($vc, $corps, true)) $t[] = 'Awox';
    if (in_array(CONCORD_CORP, array_map(fn($a) => (int)($a['corporation_id'] ?? 0), $km['attackers']), true) && $sys && $sys['sec'] >= 0.45) $t[] = 'Gank';
    $cls = hull_class_of((int)$k['ship_type_id']);
    if (in_array($cls, ['cap', 'super', 'titan'], true)) $t[] = ['cap' => 'Capital', 'super' => 'Supercarrier', 'titan' => 'Titan'][$cls];
    if ($cls === 'struct') $t[] = 'Structure';
    if ((float)$k['value'] >= 1e10) $t[] = 'Big kill';
    $sid = (int)$k['system_id'];
    if ($sid >= 31000000 && $sid < 32000000) $t[] = 'W-space';
    if ($sid >= 32000000 && $sid < 33000000) $t[] = 'Abyssal';
    if ($sys && (int)$sys['region_id'] === 10000070) $t[] = 'Pochven';
    if ((int)$k['npc']) $t[] = 'NPC';
    if ((int)$k['n_att'] >= 100) $t[] = 'Blob';
    return $t;
}
/** Where the value sits: hull, fitted modules, everything else; and how much dropped. */
function kill_breakdown(array $items, float $hull): array {
    $mod = 0; $other = 0; $drop = 0; $all = $hull;
    foreach ($items as $it) {
        $v = $it['price'] * ($it['qx'] + $it['qd']);
        if (isset(SLOT_FLAGS[$it['slot']]) && !$it['charge']) $mod += $v; else $other += $v;
        $drop += $it['price'] * $it['qd']; $all += $v;
    }
    return ['hull' => $hull, 'modules' => $mod, 'other' => $other, 'dropped' => $drop, 'dropPct' => $all > 0 ? round($drop / $all * 100, 1) : 0];
}

/* ---------- battles ---------- */
const FIGHT_GAP = 900;

/** Cluster rows (sorted by time) into fights: same system, gaps of 15 minutes or less. */
function cluster(array $rows, int $min): array {
    $open = []; $done = [];
    usort($rows, fn($a, $b) => $a['t'] <=> $b['t']);
    foreach ($rows as $r) {
        $s = (int)$r['system_id'];
        if (isset($open[$s]) && $r['t'] - $open[$s]['end'] <= FIGHT_GAP) { $open[$s]['ids'][] = (int)$r['id']; $open[$s]['end'] = (int)$r['t']; $open[$s]['isk'] += (float)$r['value']; continue; }
        if (isset($open[$s])) $done[] = $open[$s];
        $open[$s] = ['sys' => $s, 'start' => (int)$r['t'], 'end' => (int)$r['t'], 'ids' => [(int)$r['id']], 'isk' => (float)$r['value']];
    }
    foreach ($open as $o) $done[] = $o;
    $done = array_values(array_filter($done, fn($b) => count($b['ids']) >= $min));
    usort($done, fn($a, $b) => $b['end'] <=> $a['end']);
    return $done;
}

function fight_around(array $k, ?array $u): ?array {
    // six hours of every mail's index entry (a few thousand, all in km_tv) beats reading a busy system's mails one by one off the disk
    $rows = db_all('SELECT id, t, system_id, value, public FROM killmails' . km_tvix() . ' WHERE t BETWEEN ? AND ? AND system_id = ?', [$k['t'] - 3 * 3600, $k['t'] + 3 * 3600, $k['system_id']]);
    $rows = array_values(array_filter($rows, fn($r) => $r['public'] || (int)$r['id'] === (int)$k['id']));
    foreach (cluster($rows, 2) as $b) if (in_array((int)$k['id'], $b['ids'], true)) {
        $list = db_all('SELECT * FROM killmails WHERE id IN (' . implode(',', $b['ids']) . ') ORDER BY value DESC LIMIT 9');
        return ['key' => $b['sys'] . '-' . $b['start'], 'count' => count($b['ids']), 'isk' => $b['isk'], 'kills' => kill_rows($list)];
    }
    return null;
}

/** Recent fights, either for one entity or across the site. */
function battles(?string $kind, ?int $id, bool $private, int $days = 30): array {
    $since = time() - $days * 86400;
    $pub = $private ? '' : ' AND public = 1';
    if ($kind) {
        $c = ent_since(ent_spec($kind, $id), $since);
        // their newest 400 mails, walking the index newest first (every mail in 30 days was tens of thousands on a big
        // alliance, and the page ran out of time), then the other mails in those systems from the oldest of them on
        [$sf, $sw] = inv_join($c, 'any');
        $seed = db_all("SELECT k.system_id, k.t FROM $sf WHERE $sw AND k.t >= ?" . str_replace('public', 'k.public', $pub) . ' GROUP BY i.kid ORDER BY i.kid DESC LIMIT 400', [$since]);
        if (!$seed) return [];
        $sys = array_unique(array_map(fn($r) => (int)$r['system_id'], $seed));
        $from = max($since, min(array_map(fn($r) => (int)$r['t'], $seed)) - 3600);
        $rows = db_all('SELECT id, t, system_id, value FROM killmails WHERE t >= ?' . $pub . ' AND system_id IN (' . implode(',', $sys) . ')', [$from]);
        // the fights they were in: any of its mails at one of their moments (one pass, not every row for every fight)
        $mine = []; foreach ($seed as $s) $mine[$s['system_id'] . ':' . $s['t']] = 1;
        $hit = []; foreach ($rows as $r) if (isset($mine[$r['system_id'] . ':' . $r['t']])) $hit[(int)$r['id']] = 1;
        $fights = array_filter(cluster($rows, 2), function ($b) use ($hit) {
            foreach ($b['ids'] as $kid) if (isset($hit[(int)$kid])) return true;
            return false;
        });
    } else {
        // (km_tv holds all four columns: a month of mails read from the index, not half a million rows off the disk)
        $rows = db_all('SELECT id, t, system_id, value FROM killmails' . km_tvix() . " WHERE t >= ?$pub", [$since]);
        $fights = cluster($rows, 3);
    }
    $fights = array_slice(array_values($fights), 0, 40);
    $out = [];
    foreach ($fights as $b) {
        $sy = system_info($b['sys']);
        $ships = db_all('SELECT ship_type_id FROM killmails WHERE id IN (' . implode(',', $b['ids']) . ') ORDER BY value DESC LIMIT 14');
        $pil = count(array_unique(array_filter(array_column(att_rows(array_slice($b['ids'], 0, 300)), 'char_id'))));
        $out[] = ['key' => $b['sys'] . '-' . $b['start'], 'sys' => ['id' => $b['sys'], 'name' => $sy['name'] ?? '?', 'sec' => (float)($sy['sec'] ?? 0), 'region' => $sy['region'] ?? ''],
            'start' => $b['start'], 'end' => $b['end'], 'count' => count($b['ids']), 'isk' => $b['isk'], 'pilots' => $pil + count($b['ids']),
            'ships' => array_map(fn($r) => (int)$r['ship_type_id'], $ships)];
    }
    return $out;
}

/** Full battle report: both sides, losses, pilots and a timeline. */
function battle_report(int $sys, int $start, ?array $u, ?string $povKind = null, ?int $povId = null, array $swap = []): ?array {
    $rows = db_all('SELECT * FROM killmails WHERE system_id = ? AND t BETWEEN ? AND ?', [$sys, $start - FIGHT_GAP, $start + 6 * 3600]);
    $rows = array_values(array_filter($rows, fn($r) => kill_visible($r, $u)));
    $fight = null;
    foreach (cluster($rows, 1) as $b) if ($b['start'] <= $start && $b['end'] >= $start || abs($b['start'] - $start) <= FIGHT_GAP) { $fight = $b; break; }
    if (!$fight) return null;
    $in = array_flip(array_map('intval', $fight['ids']));   // (a lookup, not a search per row: big fights have thousands)
    $kills = array_values(array_filter($rows, fn($r) => isset($in[(int)$r['id']])));
    $sy = system_info($sys);
    return ['key' => "$sys-{$fight['start']}", 'sys' => ['id' => $sys, 'name' => $sy['name'] ?? '?', 'sec' => (float)($sy['sec'] ?? 0), 'region' => $sy['region'] ?? ''], 'systems' => null,
        'windows' => [['sys' => $sys, 'from' => $fight['start'] - 600, 'to' => $fight['end'] + 600]],
        'start' => $fight['start'], 'end' => $fight['end'], 'isk' => $fight['isk']] + battle_build($kills, $u, $povKind, $povId, $swap);
}

/** A battle report over chosen systems and times: for fights that move between systems or last longer than one cluster. */
function battle_custom(array $systems, int $from, int $to, ?array $u, ?string $povKind = null, ?int $povId = null, array $swap = []): ?array {
    return battle_windows(array_map(fn($s) => [(int)$s, $from, $to], $systems), $u, $povKind, $povId, $swap);
}

/**
 * A battle report over up to 10 systems, each with its own time window (at most 48 hours each), like a fleet that
 * fights in one system, then moves on to the next.
 */
function battle_windows(array $wins, ?array $u, ?string $povKind = null, ?int $povId = null, array $swap = []): ?array {
    $ok = [];
    foreach ($wins as $w) {
        [$sy, $a, $b] = array_map('intval', array_values($w) + [0, 0, 0]);
        if ($sy <= 0 || $b <= $a) continue;
        $ok[$sy . ':' . $a] = [$sy, $a, min($b, $a + 48 * 3600)];
        if (count($ok) >= 10) break;
    }
    if (!$ok) return null;
    $rows = []; $seen = [];
    foreach ($ok as [$sy, $a, $b]) foreach (db_all('SELECT * FROM killmails WHERE system_id = ? AND t BETWEEN ? AND ? ORDER BY t LIMIT 3000', [$sy, $a, $b]) as $r) {
        if (isset($seen[(int)$r['id']]) || !kill_visible($r, $u)) continue;
        $seen[(int)$r['id']] = 1; $rows[] = $r;
    }
    if (!$rows) return null;
    usort($rows, fn($x, $y) => $x['t'] <=> $y['t']);
    $rows = array_slice($rows, 0, 3000);
    $sysIds = array_values(array_unique(array_map(fn($w) => $w[0], $ok)));
    $sys = array_map(function ($id) { $s = system_info($id); return ['id' => $id, 'name' => $s['name'] ?? '?', 'sec' => (float)($s['sec'] ?? 0), 'region' => $s['region'] ?? '']; }, $sysIds);
    return ['key' => 'custom', 'sys' => $sys[0], 'systems' => $sys, 'windows' => array_map(fn($w) => ['sys' => $w[0], 'from' => $w[1], 'to' => $w[2]], array_values($ok)),
        'start' => (int)$rows[0]['t'], 'end' => (int)$rows[count($rows) - 1]['t'],
        'isk' => array_sum(array_map(fn($r) => (float)$r['value'], $rows))] + battle_build($rows, $u, $povKind, $povId, $swap);
}

/** Sides, losses, pilots and timeline for a set of kills. $swap: groups (alliance, or corp) to move to the other side. */
function battle_build(array $kills, ?array $u, ?string $povKind, ?int $povId, array $swap = []): array {
    usort($kills, fn($a, $b) => $a['t'] <=> $b['t']);
    $ids = array_map(fn($r) => (int)$r['id'], $kills);
    $att = att_rows($ids);

    // group = alliance, or corp when there is no alliance
    $grp = fn($corp, $ally) => (int)($ally ?: $corp);
    $foe = []; $pal = []; $weight = [];
    $byKill = [];
    foreach ($att as $a) if ($a['char_id']) $byKill[(int)$a['kill_id']][] = $a;
    foreach ($kills as $k) {
        $vg = $grp($k['v_corp'], $k['v_ally']);
        $weight[$vg] = ($weight[$vg] ?? 0) + 1;
        $ag = array_unique(array_map(fn($a) => $grp($a['corp_id'], $a['ally_id']), $byKill[(int)$k['id']] ?? []));
        foreach ($ag as $g) {
            if ($g === $vg) continue;
            $foe[$g][$vg] = ($foe[$g][$vg] ?? 0) + 1; $foe[$vg][$g] = ($foe[$vg][$g] ?? 0) + 1;
            $weight[$g] = ($weight[$g] ?? 0) + 1;
            foreach ($ag as $h) if ($h !== $g) $pal[$g][$h] = ($pal[$g][$h] ?? 0) + 1;
        }
    }
    arsort($weight);
    $side = [];
    if ($povKind && $povId) {
        // put the board's own group on side A
        $ps = ent_spec($povKind, $povId);
        foreach ($kills as $k) {
            if (in_array((int)$k[$ps['v']], $ps['ids'], true)) { $side[$grp($k['v_corp'], $k['v_ally'])] = 'A'; break; }
            foreach ($byKill[(int)$k['id']] ?? [] as $a) if (in_array((int)$a[['character' => 'char_id', 'corporation' => 'corp_id', 'alliance' => 'ally_id', 'account' => 'char_id'][$povKind]], $ps['ids'], true)) { $side[$grp($a['corp_id'], $a['ally_id'])] = 'A'; break 2; }
        }
    }
    foreach (array_keys($weight) as $g) {
        if (isset($side[$g])) continue;
        if (!$side) { $side[$g] = 'A'; continue; }
        $score = ['A' => 0, 'B' => 0];
        foreach ($side as $h => $s) { $score[$s] += ($pal[$g][$h] ?? 0) * 2; $score[$s] -= ($foe[$g][$h] ?? 0) * 3; }
        $side[$g] = $score['A'] > $score['B'] ? 'A' : 'B';
    }
    foreach ($swap as $g) if (isset($side[(int)$g])) $side[(int)$g] = $side[(int)$g] === 'A' ? 'B' : 'A';

    $kr = kill_rows($kills);
    $teams = ['A' => ['isk' => 0, 'lost' => [], 'pilots' => [], 'groups' => []], 'B' => ['isk' => 0, 'lost' => [], 'pilots' => [], 'groups' => []]];
    $charIds = []; $shipIds = [];
    $blank = fn($corp, $ally) => ['ships' => [], 'dead' => [], 'losses' => [], 'pod' => null, 'corp' => (int)$corp, 'ally' => (int)$ally, 'dmg' => 0, 'kb' => 0, 'fb' => 0];
    foreach ($kills as $i => $k) {
        $s = $side[$grp($k['v_corp'], $k['v_ally'])] ?? 'B';
        $kr[$i]['side'] = $s; $kr[$i]['tanked'] = (int)$k['damage'];
        $teams[$s]['isk'] += (float)$k['value']; $teams[$s]['lost'][] = $i;
        $teams[$s]['groups'][$grp($k['v_corp'], $k['v_ally'])] = 1;
        $shipIds[] = (int)$k['ship_type_id'];
        if ($k['v_char']) {
            $p = &$teams[$s]['pilots'][(int)$k['v_char']];
            $p ??= $blank($k['v_corp'], $k['v_ally']);
            $loss = ['kill' => (int)$k['id'], 'ship' => (int)$k['ship_type_id'], 'value' => (float)$k['value'], 'tanked' => (int)$k['damage']];
            if (hull_class_of((int)$k['ship_type_id']) === 'pod' || (int)$k['ship_type_id'] === 670 || (int)$k['ship_type_id'] === 33328) $p['pod'] = $loss; else $p['losses'][] = $loss;
            $p['dead'][] = (int)$k['ship_type_id']; $charIds[] = (int)$k['v_char']; unset($p);
        }
        foreach ($byKill[(int)$k['id']] ?? [] as $a) {
            $as = $side[$grp($a['corp_id'], $a['ally_id'])] ?? 'A';
            $teams[$as]['groups'][$grp($a['corp_id'], $a['ally_id'])] = 1;
            $p = &$teams[$as]['pilots'][(int)$a['char_id']];
            $p ??= $blank($a['corp_id'], $a['ally_id']);
            if ($a['ship_type_id']) $p['ships'][(int)$a['ship_type_id']] = ($p['ships'][(int)$a['ship_type_id']] ?? 0) + 1;
            $p['dmg'] += (int)$a['damage']; $p['kb'] += 1; $p['fb'] += (int)$a['final_blow'];
            $charIds[] = (int)$a['char_id']; $shipIds[] = (int)$a['ship_type_id']; unset($p);
        }
    }
    $allGroups = array_merge(...array_map(fn($t) => array_keys($t['groups']), array_values($teams)));
    $corpAlly = [];
    foreach ($teams as $t) foreach ($t['pilots'] as $p) { $corpAlly[] = $p['corp']; $corpAlly[] = $p['ally']; }
    $nm = names_map(array_merge($charIds, $allGroups, array_filter($corpAlly)));
    $tm = types_map($shipIds);
    $cats = [];
    foreach (array_chunk(array_values(array_unique($allGroups)), 400) as $ch) foreach (db_all('SELECT id, cat FROM names WHERE id IN (' . implode(',', array_map('intval', $ch)) . ") AND cat <> 'none'") as $r) $cats[(int)$r['id']] = $r['cat'];
    // bigger hulls first, the way a fleet is read: titans down to frigates, pods last
    $rank = array_flip(['titan', 'super', 'cap', 'freighter', 'bs', 'bc', 'cruiser', 'dessie', 'frig', 'indy', 'struct', 'other', 'pod']);
    $clsOf = fn(int $t) => $t ? (hull_class_of($t) ?? ($t === 670 || $t === 33328 ? 'pod' : 'other')) : 'other';
    $outTeams = [];
    foreach ($teams as $s => $t) {
        $pil = []; $types = []; $gCount = []; $dmgAll = 0;
        foreach ($t['pilots'] as $cid => $p) {
            arsort($p['ships']);
            $flown = array_keys($p['ships']);
            // the hull they're listed in: the one they lost, else the one they were on most mails in
            $main = $p['losses'][0]['ship'] ?? ($flown[0] ?? ($p['pod']['ship'] ?? 0));
            $all = array_values(array_unique(array_merge([$main], $flown, array_column($p['losses'], 'ship'))));
            foreach ($all as $sh) if ($sh) {
                $ty = &$types[$sh]; $ty ??= ['id' => $sh, 'name' => $tm[$sh]['n'] ?? '', 'group' => $tm[$sh]['g'] ?? '', 'cls' => $clsOf($sh), 'n' => 0, 'lost' => 0, 'isk' => 0.0, 'dmg' => 0];
                $ty['n']++; $ty['dmg'] += $sh === $main ? $p['dmg'] : 0; unset($ty);
            }
            foreach (array_merge($p['losses'], $p['pod'] ? [$p['pod']] : []) as $l) {
                $ty = &$types[$l['ship']]; $ty ??= ['id' => $l['ship'], 'name' => $tm[$l['ship']]['n'] ?? '', 'group' => $tm[$l['ship']]['g'] ?? '', 'cls' => $clsOf($l['ship']), 'n' => 1, 'lost' => 0, 'isk' => 0.0, 'dmg' => 0];
                $ty['lost']++; $ty['isk'] += $l['value']; unset($ty);
            }
            $g = $grp($p['corp'], $p['ally']); $gCount[$g] = ($gCount[$g] ?? 0) + 1;
            $dmgAll += $p['dmg'];
            $pil[] = ['id' => $cid, 'name' => $nm[$cid] ?? (string)$cid, 'corp' => ent_ref($nm, $p['corp']), 'ally' => $p['ally'] ? ent_ref($nm, $p['ally']) : null,
                'ship' => $main ? ['id' => $main, 'name' => $tm[$main]['n'] ?? '', 'cls' => $clsOf($main)] : null,
                'ships' => array_map(fn($x) => ['id' => $x, 'name' => $tm[$x]['n'] ?? ''], array_values(array_filter($all, fn($x) => $x && $x !== $main))),
                'losses' => array_map(fn($l) => $l + ['name' => $tm[$l['ship']]['n'] ?? ''], $p['losses']), 'pod' => $p['pod'],
                'dead' => count($p['dead']), 'dmg' => $p['dmg'], 'mails' => $p['kb'], 'fb' => $p['fb']];
        }
        usort($pil, fn($a, $b) => ($rank[$a['ship']['cls'] ?? 'other'] ?? 11) <=> ($rank[$b['ship']['cls'] ?? 'other'] ?? 11) ?: strcmp($a['ship']['name'] ?? '', $b['ship']['name'] ?? '') ?: strcasecmp($a['name'], $b['name']));
        $types = array_values($types);
        usort($types, fn($a, $b) => ($rank[$a['cls']] ?? 11) <=> ($rank[$b['cls']] ?? 11) ?: $b['n'] <=> $a['n'] ?: strcmp($a['name'], $b['name']));
        $groups = array_map(fn($g) => ['id' => $g, 'name' => $nm[$g] ?? (string)$g, 'cat' => $cats[$g] ?? null, 'n' => $gCount[$g] ?? 0], array_keys($t['groups']));
        usort($groups, fn($a, $b) => $b['n'] <=> $a['n'] ?: strcasecmp($a['name'], $b['name']));
        // what each side brought: every ship a pilot flew or lost, by hull class
        $comp = [];
        foreach ($t['pilots'] as $p) foreach (array_unique(array_merge(array_keys($p['ships']), $p['dead'])) as $sh) { $cl = hull_class_of((int)$sh) ?? 'other'; $comp[$cl] = ($comp[$cl] ?? 0) + 1; }
        arsort($comp);
        $outTeams[$s] = ['isk' => $t['isk'], 'dmg' => $dmgAll, 'lost' => $t['lost'],   // places in the timeline (sending the rows twice doubled a big fight's size)
             'pilots' => $pil, 'groups' => $groups, 'comp' => $comp, 'types' => $types];
    }
    return ['count' => count($kills), 'teams' => $outTeams, 'timeline' => $kr];
}

/**
 * The best few kills by some measure, in two steps: pick the ids from the slim time-and-value index (km_tv), then
 * read only those rows. Asking for whole rows straight away makes the database read every full killmail in the period.
 */
/*
 * " INDEXED BY km_tv" when it exists: for "what happened since <time>" questions. Left to itself, on the full history
 * SQLite sometimes picked another index (km_ship for "structures since...", km_sysid for "busiest systems since...") and
 * read every kill ever stored, one at a time, to find the few from the last day: hours, and the front page never
 * finished building.
 */
function km_tvix(): string {
    static $ix = '';   // (asked again until it's there: the index is built after an import)
    if ($ix === '' && db_is_sqlite() && db_val("SELECT 1 FROM sqlite_master WHERE type = 'index' AND name = 'km_tv'")) $ix = ' INDEXED BY km_tv';
    return $ix;
}
function km_best(string $where, array $args, string $order, int $limit, bool $byTime = false): array {
    $ix = $byTime ? km_tvix() : '';
    $ids = array_map(fn($r) => (int)$r['id'], db_all("SELECT id FROM killmails$ix WHERE $where ORDER BY $order LIMIT $limit", $args));
    if (!$ids) return [];
    $by = [];
    foreach (db_all('SELECT * FROM killmails WHERE id IN (' . implode(',', $ids) . ')') as $r) $by[(int)$r['id']] = $r;
    return array_values(array_filter(array_map(fn($i) => $by[$i] ?? null, $ids)));
}

/* ---------- front page ---------- */
/**
 * The front page is never worked out while someone waits for it: the feed job builds it every minute, in the
 * background (front_refresh), into a file, and a visit only reads that file. Only the very first visit, before
 * there's a file, builds it on the spot. (Worked out on the page, it could take a minute on a big database with the
 * history import busy, and the page gave up: "The server sent something unexpected".)
 */
function front_file(): string { return WL_ROOT . '/data/cache/front.json.gz'; }
function front_read(): ?array {
    $raw = @file_get_contents(front_file());
    $d = $raw !== false ? json_decode((string)@gzdecode($raw), true) : null;
    return is_array($d) && isset($d['d']) ? $d : null;
}
function front_write(array $d, int $totalAt): void {
    $f = front_file();
    if (!is_dir(dirname($f))) @mkdir(dirname($f), 0775, true);
    $tmp = "$f." . getmypid() . '.tmp';
    if (@file_put_contents($tmp, gzencode(json_encode(['at' => time(), 'totalAt' => $totalAt, 'd' => $d], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 3)) !== false) @rename($tmp, $f) || @unlink($tmp);
}
function front(?array $u): array {
    if ($c = front_read()) return $c['d'];
    $d = front_build(null);
    front_write($d, time());
    return $d;
}
/** From the feed job: the front page again, if it's more than 50 seconds old. Reads only; nothing is saved in the database. */
function front_refresh(bool $force = false): bool {
    $c = front_read();
    if (!$force && $c && $c['at'] > time() - 50) return false;
    // never counted here: on the full history (96 million) a count reads gigabytes. The sync job counts it in the
    // background (km_total), and the mails stored since are added on (km_count_now); until it has, the history import's own tally
    $total = km_count_now();
    if (!$total) $total = (int)db_val('SELECT COUNT(*) FROM killmails');   // a small board, never counted yet
    /*
     * In pieces, each saved as soon as it's done, so a slow piece never keeps the rest of the page old: the first
     * piece (today's numbers) is on the page within seconds. A piece that was started and never finished (the run was
     * stopped, or it hit the time limit) is skipped for the next hour, keeping its last version, and the log says so,
     * with any piece that took over 5 seconds.
     */
    $d = $c['d'] ?? [];
    $pf = WL_ROOT . '/data/cache/front-pieces.json';
    $ps = json_decode((string)@file_get_contents($pf), true) ?: [];
    foreach (front_pieces($total, $d) as $name => $fn) {
        $p = $ps[$name] ?? [];
        if (($p['start'] ?? 0) > ($p['done'] ?? 0) && $p['start'] > time() - 3600 && isset($d[$name . '_at'])) continue;
        db_ckpt_wait();   // each piece is one long read: none starts while the write-ahead log waits to start over
        $ps[$name] = ['start' => time(), 'done' => $p['done'] ?? 0];
        @file_put_contents($pf, json_encode($ps));
        $t = microtime(true);
        $d = array_merge($d, $fn($d), [$name . '_at' => time()]);
        $ps[$name]['done'] = time();
        @file_put_contents($pf, json_encode($ps));
        if (($took = microtime(true) - $t) > 5) wl_log(sprintf('front page: "%s" took %.0f s', $name, $took));
        front_write($d, time());
    }
    return true;
}
/** The front page's pieces, quickest and most looked-at first. Each returns the keys it fills. */
function front_pieces(int $total, array $prev): array {
    $day = time() - 86400;
    $st = hull_classes(false)['struct'] ?? [];
    $stIn = $st ? implode(',', array_map('intval', $st)) : '0';
    return [
        'counts' => function () use ($day, $total) {
            $tot = db_one('SELECT COUNT(*) n, COALESCE(SUM(value),0) isk FROM killmails WHERE public = 1 AND t >= ?', [$day]);
            // the day before, to compare with: only kills that came in live, on both days (the history import fills in
            // whole past days from EVE Ref, which made yesterday look far busier than today)
            $live = db_one("SELECT COUNT(*) n, COALESCE(SUM(value),0) isk FROM killmails WHERE public = 1 AND t >= ? AND src <> 'everef'", [$day]);
            $prev = db_one("SELECT COUNT(*) n, COALESCE(SUM(value),0) isk FROM killmails WHERE public = 1 AND t >= ? AND t < ? AND src <> 'everef'", [$day - 86400, $day]);
            return ['day' => ['kills' => (int)$tot['n'], 'isk' => (float)$tot['isk']], 'total' => $total,
                'prev' => ['kills' => (int)$prev['n'], 'isk' => (float)$prev['isk'], 'liveKills' => (int)$live['n'], 'liveIsk' => (float)$live['isk']]];
        },
        'now' => fn() => ['now' => now_panel()],
        'best' => function () use ($day, $stIn) {
            // quiet boards: widen the window so the front page is never empty
            $days = 7;
            foreach ([7, 30, 90, 0] as $days) if ((int)db_val('SELECT COUNT(*) FROM killmails WHERE public = 1 AND npc = 0 AND t >= ?', [$days ? time() - $days * 86400 : 0]) >= 5) break;
            $week = $days ? time() - $days * 86400 : 0;
            $big = km_best("public = 1 AND t >= ? AND npc = 0 AND ship_type_id NOT IN ($stIn)", [$week], 'value DESC', 12, true);
            $bigS = km_best("public = 1 AND t >= ? AND npc = 0 AND ship_type_id IN ($stIn)", [$week], 'value DESC', 12, true);
            $drops = km_best('public = 1 AND t >= ? AND dropped > 0', [$week], 'dropped DESC', 8, true);
            // the kill of the day: the most valuable ship (not a structure) in the last 24 hours, or the best of the period when it's quiet
            $kotd = km_best("public = 1 AND t >= ? AND npc = 0 AND ship_type_id NOT IN ($stIn)", [$day], 'value DESC', 1, true)[0] ?? null;
            $kotdDay = (bool)$kotd;
            $kotd = $kotd ?: ($big[0] ?? null);
            return ['days' => $days, 'kotd' => $kotd ? kill_rows([$kotd])[0] + ['today' => $kotdDay] : null,
                'big' => kill_rows($big), 'bigStruct' => kill_rows($bigS),
                'drops' => array_map(fn($r, $k) => $r + ['dropped' => (float)$k['dropped']], kill_rows($drops), $drops)];
        },
        'boards' => function () {
            $boards = db_all("SELECT * FROM boards WHERE visibility = 'public' ORDER BY created DESC LIMIT 24");
            $nm = names_map(array_column($boards, 'entity_id'));
            return ['comments' => comments_recent(),
                'boards' => array_map(fn($b) => ['kind' => $b['kind'] === 'char' ? 'character' : 'corporation', 'id' => (int)$b['entity_id'], 'name' => $nm[(int)$b['entity_id']] ?? ''], $boards)];
        },
        'tops' => fn($d) => ['tops' => tops(null, null, (int)($d['days'] ?? 7), false)],
        'active' => fn() => ['active' => side_activity()],
        // on this day in earlier years: once a day
        'otd' => fn($d) => ($d['otdDay'] ?? '') === gmdate('Y-m-d') && isset($d['otd']) ? [] : ['otd' => on_this_day(), 'otdDay' => gmdate('Y-m-d')],
    ];
}
/** The feed job starts this in its own process (src/jobs/front.php), so building the page never holds up live kills. */
function front_refresh_start(): void {
    $c = front_read();
    // not during a downtime import: only the owner sees it then, and on a database that busy building it took over
    // 10 minutes, all of it one long read that kept the import's write-ahead log from being copied and started over
    // (it grew past 15 GB). The owner sees the one from before the import until it's over.
    if ($c && dt_import()) return;
    if ($c && $c['at'] > time() - 50) return;
    if ($c && upd_busy()) return;   // not while an update installs: the job's script would be in use
    if (!function_exists('proc_open')) { front_refresh(); return; }
    if (!job_spawn([PHP_BINARY, WL_ROOT . '/src/jobs/front.php'], WL_ROOT . '/data/logs/front-errors.log')) front_refresh();   // left to run otherwise; it ends by itself
}
/**
 * Refresh a cached answer in the background: the page that found it old serves the old one at once and leaves a note
 * (data/run/warm/<what>.want); the feed job starts src/jobs/warm.php, which works the noted ones out again. $what is
 * "fits:<ship>". A crawler walking ship pages leaves at most 200 notes.
 */
function warm_dir(): string { return WL_ROOT . '/data/run/warm'; }
/**
 * Note an answer for the warm job. $waiting: someone has a page open waiting on it (a big entity's first look), so it
 * goes ahead of every refresh of an answer that's only old, is never turned away by a full list, and a note already
 * there for it is moved up.
 */
function bg_refresh(string $what, bool $waiting = false): bool {
    if (!preg_match('/^[a-z]+(:[a-z]+)?(:\d{1,12}){1,4}$/', $what)) return false;
    $dir = warm_dir();
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $f = "$dir/" . str_replace(':', '-', $what) . '.want';
    if (is_file($f)) { if ($waiting && @file_get_contents($f) !== 'wait') @file_put_contents($f, 'wait'); return false; }
    // member counts are quick (a few ESI calls), and a page header waits on them: they get room past the panels' 200
    if (!$waiting && count(glob("$dir/*.want") ?: []) >= (preg_match('/^(ally|corp)mem:/', $what) ? 400 : 200)) return false;
    return $waiting ? @file_put_contents($f, 'wait') !== false : @touch($f);
}
/**
 * The heavy panels of pilot, corp and alliance pages (Intel, Top, the calendar, the member leaderboard, battles, the
 * stats box), kept as files in data/cache: kv rows were skipped whenever the database was busy (a history import keeps
 * it busy), so on a busy server every view worked them out again. An answer younger than its time is served as it
 * is; an older one (up to 2 days, file_cache_prune) is served too, and the warm job works it out again. Nobody has
 * looked yet: worked out here for a small entity; for a big one the warm job does it straight away and the page
 * gets {pending: true}, which app.js asks again for every 2 seconds. Before, a big alliance's first look held a PHP
 * worker for up to two minutes (and ran out of time), and every other page queued behind it.
 */
const SWR_TTL = ['intel' => 300, 'tops' => 300, 'cal' => 600, 'lb' => 300, 'battles' => 120, 'sb' => 300, 'months' => 600, 'facts' => 3600, 'lsum' => 600];
function swr_build(string $p, string $k, int $id, int $x, bool $pv) {
    return match ($p) {
        'intel' => intel($k, $id, $pv),
        'tops' => tops($k, $id, $x, $pv),
        'cal' => activity_days($k, $id, $pv),
        'lb' => leaderboard($k, $id, sprintf('%04d-%02d', intdiv($x, 100), $x % 100), $pv),
        'battles' => battles($k, $id, $pv, 90),
        'sb' => stat_box($k, $id),
        'months' => months($k, $id, $pv),
        'facts' => entity_facts($k, $id, $pv),
        'lsum' => local_summary($k, $id, $pv),
    };
}
function swr_path(string $what): string { return WL_ROOT . '/data/cache/swr-' . str_replace(':', '-', $what) . '.json.gz'; }
function swr_read(string $what): ?array {
    $f = swr_path($what);
    clearstatcache(true, $f);
    if (!is_file($f) || ($raw = @file_get_contents($f)) === false || ($txt = @gzdecode($raw)) === false) return null;
    $d = json_decode($txt, true);
    return is_array($d) && array_key_exists('d', $d) ? ['at' => (int)($d['at'] ?? filemtime($f)), 'd' => $d['d']] : null;
}
function swr_write(string $what, $d): void {
    $f = swr_path($what); $dir = dirname($f);
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $tmp = "$f." . getmypid() . '.tmp';
    if (@file_put_contents($tmp, gzencode(json_encode(['at' => time(), 'd' => $d], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 3)) !== false) @rename($tmp, $f) || @unlink($tmp);
}
/** Work one panel out now and keep it (the warm job, or a small entity's first look). */
function swr_fill(string $what) {
    if (!preg_match('/^([a-z]+):(character|corporation|alliance|account):(\d{1,12}):(\d{1,6}):([01])$/', $what, $m) || !isset(SWR_TTL[$m[1]])) return null;
    $d = swr_build($m[1], $m[2], (int)$m[3], (int)$m[4], (bool)$m[5]);
    swr_write($what, $d);
    return $d;
}
/** Over 20,000 index rows in all: their first look goes to the warm job. Counted on the index only, and stops there. */
function swr_big(string $kind, int $id): bool {
    if ($kind === 'account') return false;
    $c = ent_spec($kind, $id);
    return (int)db_val('SELECT COUNT(*) FROM (SELECT 1 FROM inv WHERE eid IN ' . $c['in'] . ' LIMIT 20001) x') > 20000;
}
function swr(string $p, string $kind, int $id, int $x, bool $pv) {
    $what = "$p:$kind:$id:$x:" . (int)$pv;
    $c = swr_read($what);
    $web = PHP_SAPI !== 'cli';
    if ($c) {
        if ($c['at'] > time() - SWR_TTL[$p] || !$web) return $c['d'];
        if (bg_refresh($what)) warm_now();   // already noted: the warm job is on it, so this page starts nothing
        return $c['d'];
    }
    if ($web && function_exists('proc_open') && swr_big($kind, $id)) { bg_refresh($what, true); warm_now(); return ['pending' => true]; }
    return swr_fill($what);
}
/**
 * The command-line PHP. From a page, PHP_BINARY can be php-cgi (IIS, Apache's CGI) or php-fpm, which don't run a job
 * script: the php or php.exe beside it, or in PHP_BINDIR, is the one. null when there's none.
 */
function php_cli(): ?string {
    if (PHP_SAPI === 'cli') return PHP_BINARY;
    $exe = PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php';
    foreach ([dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . $exe, PHP_BINDIR . DIRECTORY_SEPARATOR . $exe, '/usr/local/bin/php', '/usr/bin/php'] as $f) if (@is_file($f)) return $f;
    return null;
}
/** Start the warm job now, unless it is running (it holds data/warm.lock, and goes on until no notes are left). */
function warm_now(): void {
    $lock = @fopen(WL_ROOT . '/data/warm.lock', 'c');
    if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
        // running: it reads the notes again before it stops. Unless it's stuck past twice its limit in this container
        // (with Docker, one a page started runs beside the site, where no job starts to end it): the copy started now does
        $j = json_decode((string)@file_get_contents(job_dir() . '/warm.json'), true);
        fclose($lock);
        if (!$j || !job_here($j) || time() - (int)$j['start'] < 2 * JOB_LIMIT['warm']) return;
        warm_start(); return;
    }
    if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    warm_start();
}
/**
 * From the sync job: the busiest corps and alliances of this month and last (the stat table) get their panels worked
 * out ahead of time, so even the first person to open one after the warm job's last pass is answered from a file.
 * Only panels missing or past their time are noted; the warm job does them one at a time.
 */
function warm_popular(int $each = 10): int {
    $p = (int)gmdate('Y') * 12 + (int)gmdate('n') - 1;
    $mo = (int)gmdate('Ym'); $n = 0;
    foreach (['alliance' => STAT_ALLY, 'corporation' => STAT_CORP] as $kind => $sk) {
        $ids = db_all('SELECT eid FROM stat WHERE p IN (?, ?) AND kind = ? GROUP BY eid ORDER BY SUM(k + l) DESC LIMIT ' . (int)$each, [$p, $p - 1, $sk]);
        foreach ($ids as $r) {
            $id = (int)$r['eid'];
            if ($kind === 'corporation' && $id < 98000000) continue;   // NPC corps
            $pv = private_ok_any($kind, $id);
            foreach (['intel:0', 'cal:0', 'tops:0', "lb:$mo", 'battles:0', 'months:0', 'facts:0', 'lsum:0'] as $px) {
                [$pn, $x] = explode(':', $px);
                foreach ($pv ? [0, 1] : [0] as $b) {
                    $what = "$pn:$kind:$id:$x:$b";
                    $c = swr_read($what);
                    if ((!$c || $c['at'] <= time() - SWR_TTL[$pn]) && bg_refresh($what)) $n++;
                }
            }
            $what = "sb:$kind:$id:0:0";   // the stats box is the same for everyone
            $c = swr_read($what);
            if ((!$c || $c['at'] <= time() - SWR_TTL['sb']) && bg_refresh($what)) $n++;
        }
    }
    if ($n) warm_start();
    return $n;
}
/** Has this corp a killboard here whose members could see its private mails? Then those panels are warmed too. */
function private_ok_any(string $kind, int $id): bool { return $kind === 'corporation' && (bool)board_get('corp', $id); }
/** The old kv copies of these (1.54–1.55): no longer read. Run by the sync job. */
function swr_prune(): void { db_q("DELETE FROM kv WHERE k LIKE 'swr:%'"); }
/** The warm job: work one noted answer out again (the name of a note, as warm_wanted gives it). */
function warm_one(string $what): bool {
    if (preg_match('/^fits-(\d{1,12})$/', $what, $m)) { hull_fits((int)$m[1], true); return true; }
    if (preg_match('/^corpmem-(\d{1,12})$/', $what, $m)) { corp_members((int)$m[1]); return true; }
    if (preg_match('/^allymem-(\d{1,12})$/', $what, $m)) { ally_members((int)$m[1]); return true; }
    return swr_fill(str_replace('-', ':', $what)) !== null;
}
/** The noted answers: member counts, then what a page is waiting on, then the rest, oldest note first in each. */
function warm_wanted(): array {
    $fs = glob(warm_dir() . '/*.want') ?: [];
    // member counts first: they take seconds, where a big alliance's panels can take minutes. Then a page that's
    // waiting (bg_refresh $waiting): before, a first look went behind up to 200 refreshes the sync job had noted
    // for the busiest corps and alliances, and the page gave up first
    $rank = []; foreach ($fs as $f) $rank[$f] = preg_match('/^(ally|corp)mem-/', basename($f)) ? 0 : (@filesize($f) ? 1 : 2);
    usort($fs, fn($a, $b) => $rank[$a] <=> $rank[$b] ?: (int)@filemtime($a) <=> (int)@filemtime($b));
    return array_map(fn($f) => basename($f, '.want'), $fs);
}
/** From the feed job: start the warm job when there are notes. */
function warm_start(): void {
    if (!warm_wanted() || !function_exists('proc_open') || upd_busy()) return;
    $php = php_cli();
    if ($php === null) return;   // the feed job starts it within a minute instead
    job_spawn([$php, WL_ROOT . '/src/jobs/warm.php'], WL_ROOT . '/data/logs/front-errors.log');   // left to run; it ends by itself
}
function front_build(?int $total = null, ?array $prev = null): array {
    $d = $prev ?? [];
    foreach (front_pieces($total ?? (int)db_val('SELECT COUNT(*) FROM killmails'), $d) as $fn) $d = array_merge($d, $fn($d));
    return $d;
}

/**
 * On this day in earlier years: the most valuable kill stored for today's date (EVE time) in each past year, newest year
 * first, at most four. Worked out once a day.
 */
function on_this_day(): array {
    $key = 'otd:' . gmdate('Y-m-d');
    $c = kv_get('otd');
    if (is_array($c) && ($c['k'] ?? '') === $key) return $c['d'];
    $oldest = (int)db_val('SELECT MIN(t) FROM killmails WHERE public = 1');
    $out = [];
    $y = (int)gmdate('Y'); $m = (int)gmdate('n'); $dd = (int)gmdate('j');
    for ($back = 1; $back <= 20 && count($out) < 4; $back++) {
        if ($m === 2 && $dd === 29 && !checkdate(2, 29, $y - $back)) continue;
        $a = gmmktime(0, 0, 0, $m, $dd, $y - $back);
        if ($oldest && $a + 86400 < $oldest) break;
        $k = km_best('public = 1 AND npc = 0 AND t >= ? AND t < ?', [$a, $a + 86400], 'value DESC', 1, true)[0] ?? null;
        if ($k) $out[] = ['year' => $y - $back, 'kill' => kill_rows([$k])[0]];
    }
    if (!dt_import()) db_soft(fn() => kv_set('otd', ['k' => $key, 'd' => $out]));
    return $out;
}

/**
 * What happened since a visitor's last visit (they keep the time in their browser): how many kills, the ISK and the
 * biggest one. Looks back at most 3 days, and is worked out once a minute for any given minute.
 */
function since_visit(int $t): array {
    $now = time();
    $t = max($now - 3 * 86400, min($now, intdiv($t, 60) * 60));
    $key = "since:$t";
    $c = kv_get($key);
    if (is_array($c) && $c['at'] > $now - 60) return $c['d'];
    $r = db_one('SELECT COUNT(*) n, COALESCE(SUM(value),0) isk FROM killmails WHERE public = 1 AND t > ?', [$t]);
    $top = km_best('public = 1 AND npc = 0 AND t > ?', [$t], 'value DESC', 1)[0] ?? null;
    $d = ['from' => $t, 'n' => (int)$r['n'], 'isk' => (float)$r['isk'], 'top' => $top ? kill_rows([$top])[0] : null];
    kv_set($key, ['at' => $now, 'd' => $d]);
    return $d;
}

/** Forget "since your last visit" answers for times that are now too old to be asked about. Run by the sync job. */
function since_prune(): void {
    $cut = time() - 3 * 86400 - 3600;
    foreach (db_all("SELECT k FROM kv WHERE k LIKE 'since:%'") as $r) if ((int)substr($r['k'], 6) < $cut) db_q('DELETE FROM kv WHERE k = ?', [$r['k']]);
    db_q("DELETE FROM kv WHERE k LIKE 'battles:%' OR k LIKE 'c:%'");   // short-lived page caches (kv_cached): rebuilt on the next visit
    swr_prune();
}

/** A pilot's last 7 days against the 7 before: kills, losses, ISK both ways, solo kills and their best kill. Public mails only. */
function pilot_week(int $char): array {
    $c = ent_since(ent_spec('character', $char), time() - 14 * 86400);
    $span = function (int $a, int $b) use ($c) {
        $k = db_one('SELECT COUNT(*) n, COALESCE(SUM(k.value),0) isk, COALESCE(SUM(k.solo),0) solo FROM killmails k WHERE k.public = 1 AND k.npc = 0 AND k.t >= ? AND k.t < ? AND ' . inv_where($c, 'kills'), [$a, $b]);
        $l = db_one('SELECT COUNT(*) n, COALESCE(SUM(k.value),0) isk FROM killmails k WHERE k.public = 1 AND k.t >= ? AND k.t < ? AND ' . inv_where($c, 'losses'), [$a, $b]);
        return ['k' => (int)$k['n'], 'ik' => (float)$k['isk'], 'solo' => (int)$k['solo'], 'l' => (int)$l['n'], 'il' => (float)$l['isk']];
    };
    $now = time();
    $best = db_one('SELECT k.* FROM killmails k WHERE k.public = 1 AND k.npc = 0 AND k.t >= ? AND ' . inv_where($c, 'kills') . ' ORDER BY k.value DESC LIMIT 1', [$now - 7 * 86400]);
    return ['now' => $span($now - 7 * 86400, $now + 60), 'before' => $span($now - 14 * 86400, $now - 7 * 86400), 'best' => $best ? kill_rows([$best])[0] : null];
}

function search(string $q, bool $full = false): array {
    $q = trim($q);
    if (mb_strlen($q) < 2) return [];
    $lim = $full ? 40 : 12;
    $like = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';   // '!' escapes: a backslash means different things to SQLite and MySQL
    $out = [];
    foreach (db_all("SELECT id, name, cat FROM names WHERE name LIKE ? ESCAPE '!' AND cat IN ('character','corporation','alliance') ORDER BY LENGTH(name) LIMIT $lim", [$like]) as $r)
        $out[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'cat' => $r['cat']];
    foreach (db_all("SELECT t.id, t.name FROM types t JOIN groups_ g ON g.id = t.group_id WHERE g.category_id IN (6, 65) AND t.name LIKE ? ESCAPE '!' LIMIT 5", [$like]) as $r)
        $out[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'cat' => 'ship'];
    foreach (db_all("SELECT t.id, t.name FROM types t JOIN groups_ g ON g.id = t.group_id WHERE g.category_id NOT IN (6, 65) AND t.name LIKE ? ESCAPE '!' ORDER BY LENGTH(t.name) LIMIT 5", [$like]) as $r)
        $out[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'cat' => 'item'];
    foreach (db_all("SELECT id, name, sec FROM systems WHERE name LIKE ? ESCAPE '!' LIMIT 5", [$like]) as $r)
        $out[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'cat' => 'system'];
    foreach (db_all("SELECT region_id, MIN(region) region FROM systems WHERE region LIKE ? ESCAPE '!' AND region_id > 0 GROUP BY region_id LIMIT 3", [$like]) as $r)
        $out[] = ['id' => (int)$r['region_id'], 'name' => $r['region'], 'cat' => 'region'];
    // partial names nobody here has seen: ask zKillboard, then ESI for exact names
    if (count($out) < ($full ? 15 : 6) && mb_strlen($q) >= 3) {
        $have = array_flip(array_map(fn($r) => $r['cat'] . $r['id'], $out));
        foreach (zkb_autocomplete($q) as $r) {
            if (isset($have[$r['cat'] . $r['id']])) continue;
            if (in_array($r['cat'], ['character', 'corporation', 'alliance'], true)) db_upsert('names', ['id' => $r['id'], 'cat' => $r['cat'], 'name' => $r['name'], 'updated' => 0], ['id']);
            if ($r['cat'] === 'system' && !system_info($r['id'])) continue;
            $out[] = $r; $have[$r['cat'] . $r['id']] = 1;
        }
    }
    if (count($out) < 3 && mb_strlen($q) >= 3) {
        foreach (esi_ids($q) as $r) {
            if (in_array($r['cat'], ['character', 'corporation', 'alliance'], true)) db_upsert('names', ['id' => $r['id'], 'cat' => $r['cat'], 'name' => $r['name'], 'updated' => 0], ['id']);
            if (!in_array($r['id'], array_column($out, 'id'), true) && in_array($r['cat'], ['character', 'corporation', 'alliance', 'system'], true)) {
                if ($r['cat'] === 'system') system_info($r['id']);
                $out[] = $r;
            }
        }
    }
    return $out;
}

/** Kills in one system or of one ship type, for the system and ship pages. */
function where_rows(string $what, int $id, int $before, string $filter = ''): array {
    $bt = $before ? ' AND k.id < ' . (int)$before : '';
    $f = list_filter_sql($filter);
    if ($what === 'region') {
        // each system's newest 50 (straight from km_sysid), then the newest 50 of those. Asked as one query with
        // "system IN (the region's systems)", SQLite would walk the whole killmails table from the newest down
        // until it found 50: for a quiet region on a full history that was close to a minute
        $ids = [];
        foreach (db_all('SELECT id FROM systems WHERE region_id = ?', [$id]) as $sy)
            foreach (db_all("SELECT k.id FROM killmails k WHERE k.system_id = ? AND k.public = 1$f$bt ORDER BY k.id DESC LIMIT 50", [(int)$sy['id']]) as $r) $ids[] = (int)$r['id'];
        rsort($ids);
        $ids = array_slice($ids, 0, 50);
        return $ids ? kill_rows(db_all('SELECT k.* FROM killmails k WHERE k.id IN (' . implode(',', $ids) . ') ORDER BY k.id DESC')) : [];
    }
    $w = $what === 'system' ? 'k.system_id = ' . $id : 'k.ship_type_id = ' . $id;
    return kill_rows(db_all("SELECT k.* FROM killmails k WHERE $w AND k.public = 1$f$bt ORDER BY k.id DESC LIMIT 50"));
}

/*
 * Cloudflare's cache. A logged-out visitor's answers hold nothing about them, so Cloudflare can hand the same answer to
 * everyone asking for the same thing for a short while (seconds to minutes, below), and this server only works it out
 * once. Logged-in pages ask with u=1 (app.js), a different address, and are never kept. Browsers keep nothing either way
 * (Cache-Control: no-store). Cloudflare only does this for api.php once a Cache Rule says it may (README › Speed).
 */
const EDGE_TTL = ['front' => 30, 'feed' => 20, 'entity' => 120, 'entity_kills' => 60, 'intel' => 300, 'months' => 300, 'leaderboard' => 300,
    'entity_tops' => 300, 'summary' => 300, 'facts' => 300, 'calendar' => 300, 'entity_day' => 300, 'statbox' => 120, 'campaigns' => 60, 'campaign' => 60,
    'camp_kills' => 60, 'wars' => 300, 'war' => 300, 'war_kills' => 120, 'entity_wars' => 300, 'compare' => 300, 'trophies' => 300, 'ranks' => 300,
    'kill' => 300, 'battles' => 60, 'battle' => 60, 'where' => 120, 'report' => 300, 'wrapped' => 300, 'item' => 600, 'fits' => 600];
/** Seconds Cloudflare may keep this answer: 0 unless it's a public read, by a GET, for nobody logged in (site or board). */
function edge_ttl(string $a, ?array $u, ?array $v = null, bool $boardAdmin = false): int {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || !cfg('edge_cache', true) || $u || $v || $boardAdmin || !empty($_GET['u'])) return 0;
    return EDGE_TTL[$a] ?? 0;
}
