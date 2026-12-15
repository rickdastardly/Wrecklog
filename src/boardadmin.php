<?php
/* Each hosted board's own admin panel: its look, front page, links, access, Discord and admins.
   Board admins are the corp's CEO and directors (or the alliance executor's), anyone they add, and the site admin.
   Logging in on a board goes through the main site's EVE login and comes back with a one-time ticket (handoff),
   so each address has its own session and no cookie is ever shared between them. */

/** Themes a board (or the main site) can pick. The CSS for each is in app.css under body[data-theme].
    Wrecklog's own and the four empire themes are free; the rest unlock for supporters (supporters.php).
    Every theme comes with its animated EVE-Skillsheet backdrop (assets/scene.js) unless the admin turns it off. */
const THEMES = [
    'wrecklog' => 'Wrecklog', 'amarr' => 'Amarr', 'caldari' => 'Caldari', 'gallente' => 'Gallente', 'minmatar' => 'Minmatar',
    'angel' => 'Angel Cartel', 'bloodraiders' => 'Blood Raiders', 'concord' => 'CONCORD', 'drifters' => 'Drifters', 'edencom' => 'EDENCOM',
    'guristas' => 'Guristas', 'jove' => 'Jove', 'mordus' => "Mordu's Legion", 'ore' => 'ORE', 'sansha' => "Sansha's Nation",
    'serpentis' => 'Serpentis', 'sisters' => 'Sisters of EVE', 'triglavian' => 'Triglavian', 'photon' => 'Photon',
];
const BOARD_SECTIONS = ['biggest' => 'Biggest kills', 'now' => 'Right now', 'record' => 'Record', 'pilots' => 'Top pilots', 'ships' => 'Ships we fly',
    'targets' => 'Favourite targets', 'killers' => 'Who kills us', 'systems' => 'Where we fight', 'losses' => 'Worst losses'];
const BOARD_FEEDS = ['all' => 'Everything', 'nonpc' => 'Hide NPC kills', 'big' => 'Only 1b+ kills'];
const LOGO_TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];
const LOGO_MAX = 1048576;

/** A board's settings with every default filled in. */
function site_settings(array $s): array {
    $d = json_decode((string)($s['settings'] ?? ''), true) ?: [];
    $sec = [];
    foreach (BOARD_SECTIONS as $k => $_) $sec[$k] = isset($d['sections'][$k]) ? (bool)$d['sections'][$k] : true;
    $an = $d['announce'] ?? [];
    $look = look_norm($d);
    return [
        'theme' => $look['theme'], 'accent' => $look['accent'], 'custom' => $look['custom'], 'bg' => $look['bg'], 'scene' => $look['scene'],
        'sections' => $sec,
        'feed' => isset(BOARD_FEEDS[$d['feed'] ?? '']) ? $d['feed'] : 'all',
        'announce' => ['text' => (string)($an['text'] ?? ''), 'link' => (string)($an['link'] ?? ''), 'until' => (int)($an['until'] ?? 0)],
        'links' => array_values(array_filter($d['links'] ?? [], fn($l) => is_array($l) && ($l['label'] ?? '') !== '' && ($l['url'] ?? '') !== '')),
        'visibility' => ($d['visibility'] ?? '') === 'members' ? 'members' : 'public',
        'discord' => ['kills' => (bool)($d['discord']['kills'] ?? true), 'losses' => (bool)($d['discord']['losses'] ?? true), 'monthly' => (bool)($d['discord']['monthly'] ?? true)],
    ];
}

/** Only https links, nothing that could run script, at most 300 characters. */
function clean_url(string $u): string {
    $u = trim($u);
    if ($u === '') return '';
    if (!preg_match('~^https://[^\s<>"\']+$~i', $u) || strlen($u) > 300) throw new RuntimeException('Links must start with https:// and contain no spaces.');
    $h = parse_url($u, PHP_URL_HOST);
    if (!$h || !str_contains($h, '.')) throw new RuntimeException("That link's address isn't valid.");
    return $u;
}

function site_logo_url(array $s): ?string {
    if (empty($s['logo'])) return null;
    return rtrim((string)cfg('site_url', ''), '/') . '/logo.php?b=' . (int)$s['id'] . '&v=' . substr(md5((string)$s['logo']), 0, 8);
}

/* ---------- who is looking at a board, and what they may do ---------- */

/** The pilot logged in on this board's own address (not the main site's session), or null. */
function board_viewer(?array $s): ?array {
    if (!$s || isset($s['missing']) || PHP_SAPI === 'cli') return null;
    if ((int)($_SESSION['bsite'] ?? 0) !== (int)$s['id'] || empty($_SESSION['bcid'])) return null;
    return db_one('SELECT * FROM users WHERE character_id = ?', [(int)$_SESSION['bcid']]);
}

/** Is this character in the board's corp or alliance right now? Only the character itself counts, not its alts. */
function site_in_entity(array $s, array $v): bool {
    $c = db_one('SELECT corp_id, ally_id FROM users WHERE character_id = ?', [(int)$v['character_id']]);
    return $c && (int)$c[$s['kind'] === 'alliance' ? 'ally_id' : 'corp_id'] === (int)$s['eid'];
}

/**
 * What this character may do on a board: 'owner', 'admin', or null. The same locks as the site owner's Site admin:
 *  - one owner (the pilot who set the board up, or whoever it was handed to), plus admins the owner adds by name;
 *  - only that exact character counts, never an alt or another pilot on the same EVE account;
 *  - it must be in the corp or alliance right now;
 *  - it must still be on the EVE account it was on the first time it opened this board's admin. CCP changes that
 *    account marker when a character is sold, so a sold character loses access;
 *  - the site admin gets nothing from being site admin. CEOs and directors get nothing automatically either.
 */
function board_role(array $s, ?array $v): ?string {
    if (!$v || !(int)$v['character_id']) return null;
    $cid = (int)$v['character_id'];
    $hash = (string)db_val('SELECT owner_hash FROM users WHERE character_id = ?', [$cid]);
    if ($hash === '' || !site_in_entity($s, $v)) return null;
    if ($cid === (int)$s['requested_by']) {
        if (empty($s['owner_hash'])) { db_q('UPDATE sites SET owner_hash = ? WHERE id = ?', [$hash, $s['id']]); return 'owner'; }
        if (hash_equals((string)$s['owner_hash'], $hash)) return 'owner';
        wl_log("board {$s['slug']}: owner refused, the character is on a different EVE account than when it was pinned");
        return null;
    }
    $a = db_one('SELECT * FROM site_admins WHERE site_id = ? AND char_id = ?', [$s['id'], $cid]);
    if (!$a) return null;
    if (empty($a['owner_hash'])) { db_q('UPDATE site_admins SET owner_hash = ? WHERE site_id = ? AND char_id = ?', [$hash, $s['id'], $cid]); return 'admin'; }
    if (hash_equals((string)$a['owner_hash'], $hash)) return 'admin';
    wl_log("board {$s['slug']}: admin $cid refused, the character is on a different EVE account than when it was pinned");
    return null;
}
function site_can_admin(array $s, ?array $v): bool { return board_role($s, $v) !== null; }

/** Board admin pages need a login on the board from the last 12 hours. */
function board_fresh(): bool { return (int)($_SESSION['blogin_at'] ?? 0) > time() - ADMIN_FRESH; }

/** Members: the logged-in character is in the corp or alliance, or is one of the board's admins. */
function board_member(array $s, ?array $v): bool {
    return $v && (site_in_entity($s, $v) || site_can_admin($s, $v));
}

/** Extra admins the owner added. */
function site_admin_ids(array $s): array {
    return array_map('intval', array_column(db_all('SELECT char_id FROM site_admins WHERE site_id = ?', [$s['id']]), 'char_id'));
}

/** The owner and the admins they added, with names, and whether each is in the corp or alliance now. */
function site_admins(array $s): array {
    $extra = db_all('SELECT * FROM site_admins WHERE site_id = ? ORDER BY added', [$s['id']]);
    $own = (int)$s['requested_by'];
    $nm = names_map(array_merge([$own], array_column($extra, 'char_id'), array_column($extra, 'added_by')));
    $inEnt = fn($id) => site_in_entity($s, ['character_id' => $id]);
    return [
        'owner' => ['id' => $own, 'name' => $nm[$own] ?? "Pilot $own", 'in' => $inEnt($own)],
        'extra' => array_map(fn($r) => ['id' => (int)$r['char_id'], 'name' => $nm[(int)$r['char_id']] ?? '', 'by' => $nm[(int)$r['added_by']] ?? '', 'added' => (int)$r['added'],
            'in' => $inEnt((int)$r['char_id']), 'seen' => !empty($r['owner_hash'])], $extra),
    ];
}

function site_log_add(array $s, ?array $v, string $what): void {
    db_q('INSERT INTO site_log (site_id, char_id, what, at) VALUES (?, ?, ?, ?)', [$s['id'], $v ? (int)$v['character_id'] : null, mb_substr($what, 0, 500), time()]);
    // keep the last 500 entries per board
    $cut = db_val('SELECT id FROM site_log WHERE site_id = ? ORDER BY id DESC LIMIT 1 OFFSET 500', [$s['id']]);
    if ($cut) db_q('DELETE FROM site_log WHERE site_id = ? AND id <= ?', [$s['id'], $cut]);
}
function site_log_list(array $s, int $n = 60): array {
    $rows = db_all("SELECT * FROM site_log WHERE site_id = ? ORDER BY id DESC LIMIT $n", [$s['id']]);
    $nm = names_map(array_filter(array_column($rows, 'char_id')));
    return array_map(fn($r) => ['who' => $r['char_id'] ? ($nm[(int)$r['char_id']] ?? '') : 'Site admin', 'id' => (int)$r['char_id'], 'what' => $r['what'], 'at' => (int)$r['at']], $rows);
}

/* ---------- changing a board ---------- */

/** Save what the board admin sent. Each part is optional; anything sent is checked first, then saved together. */
function site_save(array $s, ?array $v, array $in): array {
    $cur = site_settings($s);
    $set = $cur; $changed = [];
    $name = $s['name']; $banner = (string)($s['banner'] ?? '');
    if (array_key_exists('name', $in)) {
        $n = mb_substr(trim(strip_tags((string)$in['name'])), 0, 60);
        if ($n === '') throw new RuntimeException('The board needs a name.');
        if ($n !== $name) { $name = $n; $changed[] = "name to \"$n\""; }
    }
    if (array_key_exists('banner', $in)) {
        $b = mb_substr(trim(strip_tags((string)$in['banner'])), 0, 240);
        if ($b !== $banner) { $banner = $b; $changed[] = $b === '' ? 'removed the banner text' : 'banner text'; }
    }
    // theme, accent, own colours and background: checked by the same rules as the main site's (looks.php)
    if (isset($in['theme'], THEMES[(string)$in['theme']]) && (string)$in['theme'] !== $cur['theme'] && !theme_ok((string)$in['theme'], $v))
        throw new RuntimeException(THEMES[(string)$in['theme']] . ' is a supporter theme. ' . support_how());
    if (isset($in['scene']) && is_string($in['scene']) && isset(ANIM_ART[$in['scene']]) && $in['scene'] !== $cur['scene'] && !theme_ok($in['scene'], $v))
        throw new RuntimeException(THEMES[$in['scene']] . "'s scene is for supporters. " . support_how());
    [$look, $lch] = look_apply(['theme' => $cur['theme'], 'accent' => $cur['accent'], 'custom' => $cur['custom'], 'bg' => $cur['bg'], 'scene' => $cur['scene']], array_intersect_key($in, array_flip(['theme', 'accent', 'custom', 'bg', 'scene'])));
    foreach ($look as $lk => $lv) $set[$lk] = $lv;
    array_push($changed, ...$lch);
    if (isset($in['sections']) && is_array($in['sections'])) {
        foreach (BOARD_SECTIONS as $k => $label) if (array_key_exists($k, $in['sections'])) {
            $on = (bool)$in['sections'][$k];
            if ($on !== $cur['sections'][$k]) { $set['sections'][$k] = $on; $changed[] = ($on ? 'showed ' : 'hid ') . $label; }
        }
    }
    if (array_key_exists('feed', $in)) {
        if (!isset(BOARD_FEEDS[$in['feed']])) throw new RuntimeException('Unknown feed setting.');
        if ($in['feed'] !== $cur['feed']) { $set['feed'] = $in['feed']; $changed[] = 'kill feed to ' . BOARD_FEEDS[$in['feed']]; }
    }
    if (isset($in['announce']) && is_array($in['announce'])) {
        $t = mb_substr(trim(strip_tags((string)($in['announce']['text'] ?? ''))), 0, 200);
        $l = $t === '' ? '' : clean_url((string)($in['announce']['link'] ?? ''));
        $until = $t === '' ? 0 : max(0, (int)($in['announce']['until'] ?? 0));
        if ($until && $until < time()) throw new RuntimeException('The announcement would end in the past. Pick a later date, or leave it empty to keep it up.');
        $na = ['text' => $t, 'link' => $l, 'until' => $until];
        if ($na !== $cur['announce']) { $set['announce'] = $na; $changed[] = $t === '' ? 'removed the announcement' : 'announcement'; }
    }
    if (isset($in['links']) && is_array($in['links'])) {
        $ls = [];
        foreach (array_slice($in['links'], 0, 6) as $l) {
            $lab = mb_substr(trim(strip_tags((string)($l['label'] ?? ''))), 0, 30);
            $url = clean_url((string)($l['url'] ?? ''));
            if ($lab === '' && $url === '') continue;
            if ($lab === '' || $url === '') throw new RuntimeException('Each link needs both a label and an address.');
            $ls[] = ['label' => $lab, 'url' => $url];
        }
        if (count($in['links']) > 6) throw new RuntimeException('Up to 6 links.');
        if ($ls !== $cur['links']) { $set['links'] = $ls; $changed[] = 'links (' . count($ls) . ')'; }
    }
    if (array_key_exists('visibility', $in)) {
        $vi = $in['visibility'] === 'members' ? 'members' : 'public';
        if ($vi !== $cur['visibility']) { $set['visibility'] = $vi; $changed[] = $vi === 'members' ? 'made the board members-only' : 'made the board public'; }
    }
    $hook = (string)$s['webhook']; $min = (float)$s['webhook_min'];
    if (isset($in['discord']) && is_array($in['discord'])) {
        $dc = $in['discord'];
        if (array_key_exists('webhook', $dc)) {
            $h = trim((string)$dc['webhook']);
            if ($h !== '' && !preg_match(DISCORD_HOOK_RE, $h)) throw new RuntimeException('That does not look like a Discord webhook link.');
            if ($h !== $hook) { $hook = $h; $changed[] = $h === '' ? 'stopped Discord posts' : 'Discord webhook'; }
        }
        if (array_key_exists('min', $dc)) { $m = max(0, (float)$dc['min']); if ($m != $min) { $min = $m; $changed[] = 'Discord minimum ' . isk_text($m); } }
        foreach (['kills' => 'kills', 'losses' => 'losses', 'monthly' => 'the monthly report'] as $k => $what) if (array_key_exists($k, $dc) && (bool)$dc[$k] !== $cur['discord'][$k]) {
            $set['discord'][$k] = (bool)$dc[$k]; $changed[] = ($dc[$k] ? 'post ' : "don't post ") . $what . ' to Discord';
        }
    }
    if (!$changed) return ['changed' => []];
    db_q('UPDATE sites SET name = ?, banner = ?, settings = ?, webhook = ?, webhook_min = ? WHERE id = ?',
        [$name, $banner ?: null, json_encode($set, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $hook ?: null, $min, $s['id']]);
    if ($hook && !$s['webhook']) db_q('UPDATE sites SET last_notified = ? WHERE id = ?', [time(), $s['id']]);
    db_q('DELETE FROM kv WHERE k = ? OR k = ?', ['sitefront:' . $s['id'], 'sitefront:' . $s['id'] . ':now']);
    site_log_add($s, $v, 'Changed ' . implode(', ', $changed) . '.');
    return ['changed' => $changed];
}

/** A board's own background picture. Replaces any earlier upload. */
function site_bg_set(array $s, ?array $v, string $data): void {
    $set = site_settings($s);
    $file = look_bg_upload('b' . (int)$s['id'], $data);
    if ($set['bg']['file'] !== '') look_bg_remove($set['bg']['file']);
    $set['bg'] = ['kind' => 'upload', 'id' => '', 'scene' => $set['bg']['scene'], 'file' => $file, 'dim' => $set['bg']['dim']];
    db_q('UPDATE sites SET settings = ? WHERE id = ?', [json_encode($set, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $s['id']]);
    site_log_add($s, $v, 'Uploaded a background picture.');
}

/** An uploaded logo or icon (a data: URL): PNG, JPEG or WebP, up to 1 MB and 32–1024 px, checked by reading the image itself. */
function logo_check(string $data, string $what, int $min = 32): array {
    if (!preg_match('~^data:(image/(?:png|jpeg|webp));base64,([A-Za-z0-9+/=]+)$~', $data, $m)) throw new RuntimeException('Upload a PNG, JPEG or WebP image.');
    $bin = base64_decode($m[2], true);
    if ($bin === false || strlen($bin) < 64) throw new RuntimeException("That image couldn't be read.");
    if (strlen($bin) > LOGO_MAX) throw new RuntimeException("The $what must be 1 MB or smaller.");
    $info = @getimagesizefromstring($bin);
    if (!$info || !isset(LOGO_TYPES[$info['mime']])) throw new RuntimeException("That file isn't a PNG, JPEG or WebP image.");
    if ($info[0] < $min || $info[1] < $min || $info[0] > 1024 || $info[1] > 1024) throw new RuntimeException("The $what must be between $min and 1024 pixels on each side. Square works best.");
    return ['bin' => $bin, 'ext' => LOGO_TYPES[$info['mime']], 'mime' => $info['mime'], 'w' => (int)$info[0], 'h' => (int)$info[1]];
}

/** A logo upload: PNG, JPEG or WebP, up to 1 MB and 1024 px, checked by reading the image itself. Null removes it. */
function site_logo_set(array $s, ?array $v, ?string $data): void {
    $dir = WL_ROOT . '/data/logos';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $old = (string)($s['logo'] ?? '');
    if ($data === null) {
        db_q('UPDATE sites SET logo = NULL WHERE id = ?', [$s['id']]);
        if ($old !== '') @unlink("$dir/" . basename($old));
        site_log_add($s, $v, 'Went back to the in-game logo.');
        return;
    }
    $img = logo_check($data, 'logo');
    $file = $s['id'] . '-' . bin2hex(random_bytes(6)) . '.' . $img['ext'];
    file_put_contents("$dir/$file.tmp", $img['bin']);
    rename("$dir/$file.tmp", "$dir/$file");
    $info = [$img['w'], $img['h']];
    db_q('UPDATE sites SET logo = ? WHERE id = ?', [$file, $s['id']]);
    if ($old !== '') @unlink("$dir/" . basename($old));
    site_log_add($s, $v, "Uploaded a new logo ({$info[0]}×{$info[1]}).");
}

function site_admin_add(array $s, array $v, string $name): array {
    if (board_role($s, $v) !== 'owner') throw new RuntimeException('Only the board owner can add admins.');
    $name = trim($name);
    if ($name === '') throw new RuntimeException('Type a pilot name.');
    $row = db_one("SELECT id, name FROM names WHERE cat = 'character' AND LOWER(name) = LOWER(?)", [$name]);
    if (!$row) { foreach (esi_ids($name) as $r) if ($r['cat'] === 'character' && strcasecmp($r['name'], $name) === 0) $row = ['id' => $r['id'], 'name' => $r['name']]; }
    if (!$row) throw new RuntimeException("No pilot called \"$name\". Check the spelling.");
    if ((int)$row['id'] === (int)$s['requested_by']) throw new RuntimeException("{$row['name']} owns this board already.");
    if (count(site_admin_ids($s)) >= 25) throw new RuntimeException('Up to 25 admins.');
    if (in_array((int)$row['id'], site_admin_ids($s), true)) throw new RuntimeException("{$row['name']} is already an admin.");
    db_q('INSERT INTO site_admins (site_id, char_id, added_by, added) VALUES (?, ?, ?, ?)', [$s['id'], $row['id'], $v['character_id'], time()]);
    db_upsert('names', ['id' => (int)$row['id'], 'cat' => 'character', 'name' => $row['name']], ['id']);
    site_log_add($s, $v, "Made {$row['name']} an admin.");
    return ['id' => (int)$row['id'], 'name' => $row['name']];
}
function site_admin_remove(array $s, array $v, int $id): void {
    $role = board_role($s, $v);
    // the owner removes anyone; an admin may only step down themselves
    if ($role !== 'owner' && !($role === 'admin' && $id === (int)$v['character_id'])) throw new RuntimeException('Only the board owner can remove admins.');
    if (!in_array($id, site_admin_ids($s), true)) throw new RuntimeException('That pilot is not an admin here.');
    db_q('DELETE FROM site_admins WHERE site_id = ? AND char_id = ?', [$s['id'], $id]);
    site_log_add($s, $v, $id === (int)$v['character_id'] ? 'Stepped down as an admin.' : 'Removed ' . (names_map([$id])[$id] ?? "pilot $id") . ' as an admin.');
}
/**
 * Hand the board to another pilot. By the owner (to one of their admins), or by the site admin from Site admin when
 * an owner has quit or left. The new owner's EVE account is pinned the first time they open the admin panel.
 */
function site_owner_set(array $s, ?array $by, int $to, bool $siteAdmin = false): void {
    if (!$siteAdmin && board_role($s, $by) !== 'owner') throw new RuntimeException('Only the board owner can hand the board over.');
    $nm = names_map([$to]);
    if (!$to || !isset($nm[$to])) throw new RuntimeException('Unknown pilot.');
    $old = (int)$s['requested_by'];
    db_q('UPDATE sites SET requested_by = ?, owner_hash = NULL WHERE id = ?', [$to, $s['id']]);
    db_q('DELETE FROM site_admins WHERE site_id = ? AND char_id = ?', [$s['id'], $to]);
    if (!$siteAdmin && $old) db_q('INSERT INTO site_admins (site_id, char_id, added_by, added, owner_hash) VALUES (?, ?, ?, ?, ?)', [$s['id'], $old, $to, time(), $s['owner_hash']]);   // the old owner stays on as an admin
    site_log_add($s, $siteAdmin ? null : $by, 'Handed the board to ' . $nm[$to] . ($siteAdmin ? ' (by the site admin).' : '.'));
}
/** Site admin: hand a board to a pilot by name, for when its owner has quit EVE or left. */
function site_owner_set_by_name(array $s, string $name): void {
    $row = db_one("SELECT id FROM names WHERE cat = 'character' AND LOWER(name) = LOWER(?)", [trim($name)]);
    if (!$row) { foreach (esi_ids(trim($name)) as $r) if ($r['cat'] === 'character' && strcasecmp($r['name'], trim($name)) === 0) { $row = ['id' => $r['id']]; db_upsert('names', ['id' => (int)$r['id'], 'cat' => 'character', 'name' => $r['name']], ['id']); } }
    if (!$row) throw new RuntimeException('No pilot called "' . trim($name) . '".');
    site_owner_set($s, null, (int)$row['id'], true);
}

/** Everything the board's admin panel shows. */
function site_admin_page(array $s, ?array $v = null): array {
    $set = site_settings($s);
    $any = site_scope($s);
    return [
        'site' => site_public($s), 'settings' => $set, 'status' => $s['status'],
        'discord' => ['set' => (bool)$s['webhook'], 'min' => (float)$s['webhook_min']],
        'themes' => THEMES, 'sections' => BOARD_SECTIONS, 'feeds' => BOARD_FEEDS, 'lookOpts' => look_options($v),
        'admins' => site_admins($s), 'log' => site_log_list($s), 'role' => board_role($s, $v), 'me' => $v ? (int)$v['character_id'] : 0,
        'stats' => ['kills' => (int)db_val("SELECT COUNT(*) FROM killmails k WHERE k.public = 1 AND $any"), 'first' => (int)db_val("SELECT MIN(k.t) FROM killmails k WHERE $any"),
            'created' => (int)$s['created'], 'approved' => (int)$s['approved']],
    ];
}

/* ---------- logging in on a board: a one-time ticket from the main site ---------- */

/** Make a ticket that logs this pilot in on the board's own address. Good for one use within 60 seconds. */
function handoff_issue(int $cid, int $siteId): string {
    $t = bin2hex(random_bytes(24));
    kv_set('handoff:' . hash('sha256', $t), ['cid' => $cid, 'site' => $siteId, 'exp' => time() + 60]);
    foreach (db_all("SELECT k, v FROM kv WHERE k LIKE 'handoff:%' LIMIT 200") as $r)   // tidy up tickets nobody used
        if (((json_decode($r['v'], true)['exp'] ?? 0)) < time()) db_q('DELETE FROM kv WHERE k = ?', [$r['k']]);
    return $t;
}
/** Use a ticket on the board. Returns the pilot id, or null if it's wrong, used, expired, or for another board. */
function handoff_take(string $t, int $siteId): ?int {
    if (!preg_match('/^[0-9a-f]{48}$/', $t)) return null;
    $k = 'handoff:' . hash('sha256', $t);
    $h = kv_get($k);
    db_q('DELETE FROM kv WHERE k = ?', [$k]);
    if (!$h || (int)$h['site'] !== $siteId || (int)$h['exp'] < time()) return null;
    return (int)$h['cid'];
}
