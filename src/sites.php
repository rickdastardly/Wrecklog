<?php
/* Hosted boards: an alliance or corp gets its own subdomain (stemp.gurista.co.uk) served from this one install.
   Every board reads the same killmail store, so each one has the full history from day one.
   Boards are public views: logging in, notes and settings stay on the main site. */

const SITE_KINDS = ['corporation', 'alliance'];
const SITE_RESERVED = ['www', 'mail', 'webmail', 'smtp', 'imap', 'pop', 'pop3', 'ftp', 'sftp', 'cpanel', 'whm', 'webdisk', 'autodiscover', 'autoconfig',
    'ns', 'ns1', 'ns2', 'ns3', 'ns4', 'mx', 'api', 'admin', 'kb', 'static', 'cdn', 'assets', 'img', 'images', 'dev', 'test', 'staging', 'app', 'status', 'help', 'support',
    'login', 'auth', 'sso', 'blog', 'shop', 'docs', 'wiki', 'forum', 'forums', 'discord', 'intel', 'git', 'vpn', 'remote', 'home', 'server', 'wrecklog', 'localhost'];

/** The parent domain hosted boards live under, e.g. gurista.co.uk. Empty means the feature is off. */
function site_domain(): string {
    $d = strtolower(trim((string)cfg('hosted_domain', ''), " .\t"));
    // set automatically once the Cloudflare setup has worked (see cloudflare.php), and kept after the token is deleted
    if ($d === '') { $s = kv_get('cfsetup'); if ($s && $s['ok']) $d = (string)$s['domain']; }
    return $d;
}

/** The host of the main site, from site_url. */
function site_main_host(): string { return strtolower((string)parse_url((string)cfg('site_url', ''), PHP_URL_HOST)); }

/** Can this name be used as a subdomain? Returns an error message, or null when it's fine. */
function site_slug_problem(string $slug): ?string {
    if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,28}[a-z0-9])?$/', $slug)) return 'Use 1 to 30 lowercase letters, digits or hyphens, starting and ending with a letter or digit.';
    $mainLabel = explode('.', site_main_host())[0] ?? '';
    if (in_array($slug, SITE_RESERVED, true) || $slug === $mainLabel || str_starts_with($slug, 'xn--')) return 'That name is reserved. Pick another.';
    if (db_val('SELECT id FROM sites WHERE slug = ?', [$slug])) return 'That name is taken.';
    return null;
}

/**
 * The hosted board this request is for, from the Host header.
 * Returns null on the main site, an active site row on a board, or ['missing' => slug] for an unknown or switched-off name.
 */
function site_current(): ?array {
    static $done = false, $site = null;
    if ($done) return $site;
    $done = true;
    $host = strtolower(preg_replace('/:\d+$/', '', trim((string)($_SERVER['HTTP_HOST'] ?? ''))));
    return $site = site_for_host($host);
}
function site_for_host(string $host): ?array {
    $dom = site_domain();
    if ($dom === '' || $host === '' || $host === site_main_host() || $host === $dom || !str_ends_with($host, '.' . $dom)) return null;
    $slug = substr($host, 0, -strlen($dom) - 1);
    if (str_contains($slug, '.')) return ['missing' => $slug];
    $row = db_one('SELECT * FROM sites WHERE slug = ?', [$slug]);
    if ($row && $row['status'] === 'active') return $row;
    return ['missing' => $slug, 'off' => $row && $row['status'] === 'off', 'note' => $row && $row['status'] === 'off' ? (string)($row['note'] ?? '') : ''];
}

function site_url(array $s): string { return (str_starts_with((string)cfg('site_url', ''), 'http://') ? 'http://' : 'https://') . $s['slug'] . '.' . site_domain(); }

/** What the page and the front end need to know about a board. */
function site_public(array $s): array {
    $info = entity_info($s['kind'], (int)$s['eid']);
    $set = site_settings($s);
    $an = $set['announce'];
    return ['slug' => $s['slug'], 'kind' => $s['kind'], 'id' => (int)$s['eid'], 'name' => $s['name'] ?: ($info['name'] ?? $s['slug']),
        'ticker' => $info['ticker'] ?? null, 'banner' => (string)($s['banner'] ?? ''), 'url' => site_url($s), 'main' => rtrim((string)cfg('site_url', ''), '/'), 'brand' => site_name(),
        'logo' => site_logo_url($s), 'theme' => $set['theme'], 'accent' => $set['accent'], 'look' => look_body($set), 'sections' => $set['sections'], 'feed' => $set['feed'],
        'announce' => $an['text'] !== '' && (!$an['until'] || $an['until'] > time()) ? $an : null, 'links' => $set['links'], 'visibility' => $set['visibility']];
}

/** The alliance's executor corporation, cached for a day. */
function alliance_executor(int $ally): int {
    $c = kv_get("allyinfo:$ally");
    if ($c && $c['at'] > time() - 86400) return (int)$c['exec'];
    $d = esi('GET', "/alliances/$ally");
    $exec = (int)($d['executor_corporation_id'] ?? ($c['exec'] ?? 0));
    kv_set("allyinfo:$ally", ['at' => time(), 'exec' => $exec]);
    return $exec;
}

/** Is this pilot a leader of the corp: CEO or director? */
function is_corp_leader(array $u, int $corp): bool {
    if ((int)$u['corp_id'] !== $corp) return false;
    if (user_is_director($u)) return true;
    entity_info('corporation', $corp);
    $ci = kv_get("corpinfo:$corp");
    return $ci && (int)($ci['ceo'] ?? 0) === (int)$u['character_id'];
}

/**
 * Which hosted boards this login may ask for: their corp (CEO or director), and their alliance when
 * they lead its executor corp. Any of the login's characters counts.
 */
function site_options(?array $u, bool $asking = false): array {
    if (!$u) return [];
    $out = [];
    foreach (db_all('SELECT * FROM users WHERE character_id IN (' . implode(',', account_ids($u)) . ')') as $c) {
        $corp = (int)$c['corp_id'];
        if ($corp >= 98000000 && is_corp_leader($c, $corp)) {
            $out["corporation:$corp"] = ['kind' => 'corporation', 'id' => $corp];
            $ally = (int)$c['ally_id'];
            if ($ally && alliance_executor($ally) === $corp) $out["alliance:$ally"] = ['kind' => 'alliance', 'id' => $ally];
        }
    }
    // the site admin may ask for a board for their own corp or alliance; that gives no say over anyone else's board
    if ($asking && !empty($u['is_admin'])) foreach (['corporation' => (int)$u['corp_id'], 'alliance' => (int)$u['ally_id']] as $k => $id)
        if ($id && ($k !== 'corporation' || $id >= 98000000)) $out["$k:$id"] = ['kind' => $k, 'id' => $id];
    $nm = names_map(array_column($out, 'id'));
    return array_values(array_map(fn($o) => $o + ['name' => $nm[$o['id']] ?? '', 'site' => ($s = db_one('SELECT * FROM sites WHERE kind = ? AND eid = ?', [$o['kind'], $o['id']])) ? site_row($s) : null], $out));
}

/** A board as its owners and the admin see it. */
function site_row(array $s): array {
    return ['note' => in_array($s['status'], ['off', 'denied'], true) ? (string)($s['note'] ?? '') : '','id' => (int)$s['id'], 'slug' => $s['slug'], 'kind' => $s['kind'], 'eid' => (int)$s['eid'], 'name' => $s['name'], 'banner' => (string)($s['banner'] ?? ''),
        'webhook' => $s['webhook'] ? 'set' : '', 'webhook_min' => (float)$s['webhook_min'], 'status' => $s['status'], 'url' => site_url($s),
        'created' => (int)$s['created'], 'requested_by' => (int)$s['requested_by']];
}

/** Ask for a board. The site admin approves it, unless the admin is the one asking or hosted_auto_approve is on. */
function site_request(array $u, string $kind, int $id, string $slug): array {
    if (site_domain() === '') throw new RuntimeException('Hosted boards are switched off on this site.');
    if (!in_array($kind, SITE_KINDS, true)) throw new RuntimeException('Boards are for corporations and alliances.');
    $ok = false;
    foreach (site_options($u, true) as $o) if ($o['kind'] === $kind && $o['id'] === $id) $ok = true;
    if (!$ok) throw new RuntimeException($kind === 'alliance' ? 'Only the CEO or a director of the executor corporation can ask for an alliance board.' : 'Only the CEO or a director can ask for a corporation board.');
    $prev = db_one('SELECT * FROM sites WHERE kind = ? AND eid = ?', [$kind, $id]);
    if ($prev && $prev['status'] === 'denied') { foreach (['site_admins', 'site_log'] as $t) db_q("DELETE FROM $t WHERE site_id = ?", [$prev['id']]); db_q('DELETE FROM sites WHERE id = ?', [$prev['id']]); $prev = null; }   // asking again after a no
    if ($prev) throw new RuntimeException('This one already has a board.');
    $slug = strtolower(trim($slug));
    if ($p = site_slug_problem($slug)) throw new RuntimeException($p);
    $auto = !empty($u['is_admin']) || hosted_auto_approve();
    $info = entity_info($kind, $id);
    db_q('INSERT INTO sites (slug, kind, eid, name, status, requested_by, created, approved) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [$slug, $kind, $id, $info['name'] ?? null, $auto ? 'active' : 'pending', $u['character_id'], time(), $auto ? time() : null]);
    keep_mark($kind, $id);
    return site_row(db_one('SELECT * FROM sites WHERE slug = ?', [$slug]));
}

/** The site admin's choice wins over the config file, so it can be switched in Site admin. */
function hosted_auto_approve(): bool { $k = kv_get('hosted_auto'); return $k === null ? (bool)cfg('hosted_auto_approve', true) : (bool)$k; }

/** Site admin: approve, suspend (with a reason the board's visitors see), delete, or move a board to a new address. */
function site_admin_set(int $id, string $status, string $note = '', string $slug = ''): void {
    $s = db_one('SELECT * FROM sites WHERE id = ?', [$id]);
    if (!$s) throw new RuntimeException('No such board.');
    db_q('DELETE FROM kv WHERE k = ? OR k = ?', ["sitefront:$id", "sitefront:$id:now"]);
    if ($status === 'delete') {
        if (!empty($s['logo'])) @unlink(WL_ROOT . '/data/logos/' . basename($s['logo']));
        look_bg_remove(site_settings($s)['bg']['file']);
        foreach (['site_admins', 'site_log'] as $t) db_q("DELETE FROM $t WHERE site_id = ?", [$id]);
        db_q('DELETE FROM sites WHERE id = ?', [$id]);
        return;
    }
    if ($status === 'rename') {
        $slug = strtolower(trim($slug));
        if ($slug === $s['slug']) return;
        if ($p = site_slug_problem($slug)) throw new RuntimeException($p);
        db_q('UPDATE sites SET slug = ? WHERE id = ?', [$slug, $id]);
        site_log_add($s, null, "Moved the board from {$s['slug']} to $slug.");
        return;
    }
    if (!in_array($status, ['active', 'off', 'pending', 'denied'], true)) throw new RuntimeException('Unknown status.');
    if ($status === 'denied' && $s['status'] !== 'pending') throw new RuntimeException('Only a waiting request can be declined. Suspend or delete a live board instead.');
    $note = mb_substr(trim(strip_tags($note)), 0, 300);
    db_q('UPDATE sites SET status = ?, note = ?, approved = COALESCE(approved, ?) WHERE id = ?', [$status, in_array($status, ['off', 'denied'], true) ? ($note ?: null) : null, $status === 'active' ? time() : null, $id]);
    if ($status !== $s['status']) site_log_add($s, null, ['active' => 'Board approved and live.', 'off' => 'Board suspended' . ($note ? ": $note" : '.'), 'pending' => 'Board set back to waiting for approval.', 'denied' => 'Request declined' . ($note ? ": $note" : '.')][$status]);
}

function sites_all(): array {
    $rows = db_all("SELECT * FROM sites ORDER BY CASE status WHEN 'pending' THEN 0 WHEN 'active' THEN 1 WHEN 'off' THEN 2 ELSE 3 END, created DESC");
    $nm = names_map(array_merge(array_column($rows, 'eid'), array_column($rows, 'requested_by')));
    return array_map(fn($s) => site_row($s) + ['ent' => $nm[(int)$s['eid']] ?? '', 'by' => $nm[(int)$s['requested_by']] ?? '', 'note' => (string)($s['note'] ?? ''),
        'theme' => site_settings($s)['theme'], 'logo' => site_logo_url($s), 'admins' => count(site_admin_ids($s)), 'visibility' => site_settings($s)['visibility'],
        'kills' => (int)db_val('SELECT COUNT(*) FROM killmails k WHERE k.public = 1 AND ' . site_scope($s)), 'members' => (int)($s['kind'] === 'alliance' ? (ally_members((int)$s['eid'])['members'] ?? 0) : (corp_members((int)$s['eid']) ?? 0)), 'approved' => (int)$s['approved']], $rows);
}

/** SQL limiting killmails (alias k) to a board's alliance or corp. */
function site_scope(array $s, string $side = 'any'): string { return inv_where(ent_spec($s['kind'], (int)$s['eid']), $side); }

/** The board's front page: the same shape as the main front page, about one alliance or corp. Cached 90 seconds. */
function site_front(array $s): array {
    $ck = 'sitefront:' . $s['id'];
    $c = kv_get($ck);
    if ($c && $c['at'] > time() - 90) return $c['d'];
    $kind = $s['kind']; $id = (int)$s['eid'];
    $any = site_scope($s);
    $day = time() - 86400;
    $kd = db_one('SELECT COUNT(*) n, COALESCE(SUM(value),0) isk FROM killmails k WHERE k.public = 1 AND k.t >= ? AND ' . site_scope($s, 'kills'), [$day]);
    $ld = db_one('SELECT COUNT(*) n, COALESCE(SUM(value),0) isk FROM killmails k WHERE k.public = 1 AND k.t >= ? AND ' . site_scope($s, 'losses'), [$day]);
    $days = 7;
    foreach ([7, 30, 90, 365, 0] as $days) if ((int)db_val("SELECT COUNT(*) FROM killmails k WHERE k.public = 1 AND k.npc = 0 AND k.t >= ? AND $any", [$days ? time() - $days * 86400 : 0]) >= 5) break;
    $since = $days ? time() - $days * 86400 : 0;
    $st = hull_classes(false)['struct'] ?? [];
    $stIn = $st ? implode(',', array_map('intval', $st)) : '0';
    $kills = site_scope($s, 'kills');
    $big = db_all("SELECT * FROM killmails k WHERE k.public = 1 AND k.t >= ? AND k.npc = 0 AND k.ship_type_id NOT IN ($stIn) AND $kills ORDER BY k.value DESC LIMIT 12", [$since]);
    $bigS = db_all("SELECT * FROM killmails k WHERE k.public = 1 AND k.t >= ? AND k.npc = 0 AND k.ship_type_id IN ($stIn) AND $kills ORDER BY k.value DESC LIMIT 12", [$since]);
    $losses = db_all('SELECT * FROM killmails k WHERE k.public = 1 AND k.t >= ? AND ' . site_scope($s, 'losses') . ' ORDER BY k.value DESC LIMIT 6', [$since]);
    $t = tops($kind, $id, $days, false);
    $first = db_val("SELECT MIN(k.t) FROM killmails k WHERE $any");
    $d = [
        'day' => ['kills' => (int)$kd['n'], 'isk' => (float)$kd['isk'], 'losses' => (int)$ld['n'], 'lisk' => (float)$ld['isk']],
        'total' => (int)db_val("SELECT COUNT(*) FROM killmails k WHERE k.public = 1 AND $any"), 'since' => $first ? (int)$first : null,
        'big' => kill_rows($big, [$kind, $id]), 'bigStruct' => kill_rows($bigS, [$kind, $id]), 'losses' => kill_rows($losses, [$kind, $id]),
        'now' => now_panel($any, $ck . ':now'), 'days' => $days, 'comments' => [], 'drops' => [], 'boards' => [],
        'tops' => ['characters' => $t['pilots'] ?? [], 'ships' => $t['ships'] ?? [], 'targets' => $t['opponents'] ?? [], 'killers' => $t['killers'] ?? [], 'systems' => $t['systems'] ?? []],
    ];
    kv_set($ck, ['at' => time(), 'd' => $d]);
    return $d;
}

/** Post each board's new kills and losses to its own Discord webhook. */
function sites_discord(): void {
    foreach (db_all("SELECT * FROM sites WHERE webhook IS NOT NULL AND status = 'active'") as $s) {
        $col = ['corporation' => 'v_corp', 'alliance' => 'v_ally'][$s['kind']];
        $dc = site_settings($s)['discord'];
        if (!$dc['kills'] && !$dc['losses']) continue;
        $side = $dc['kills'] && $dc['losses'] ? 'any' : ($dc['kills'] ? 'kills' : 'losses');
        $rows = db_all('SELECT * FROM killmails k WHERE k.added > ? AND k.value >= ? AND k.public = 1 AND ' . site_scope($s, $side) . ' ORDER BY k.t LIMIT 10', [$s['last_notified'], $s['webhook_min']]);
        $last = (int)$s['last_notified'];
        foreach ($rows as $k) {
            $loss = (int)$k[$col] === (int)$s['eid'];
            $r = discord_post($s['webhook'], discord_embed($k, ($loss ? 'Loss: ' : 'Kill: '), $loss));
            if ($r['status'] === 429) break;
            $last = max($last, (int)$k['added']);
            usleep(600000);
        }
        if ($last > (int)$s['last_notified']) db_q('UPDATE sites SET last_notified = ? WHERE id = ?', [$last, $s['id']]);
    }
}
