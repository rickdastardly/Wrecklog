<?php
/* Site admin: setup checks, cron health, who may log in, boards and users. */

function admin_status(): array {
    $feed = (int)kv_get('cron_feed_at', 0); $sync = (int)kv_get('cron_sync_at', 0); $run = job_running();
    $dataDir = realpath(WL_ROOT . '/data') ?: WL_ROOT . '/data';
    $checks = [
        ['PHP 8.1 or newer', version_compare(PHP_VERSION, '8.1.0', '>='), PHP_VERSION],
        ['curl extension', extension_loaded('curl'), ''],
        ['openssl extension', extension_loaded('openssl'), ''],
        ['mbstring extension', extension_loaded('mbstring'), ''],
        ['Database driver', true, db()->getAttribute(PDO::ATTR_DRIVER_NAME)],
        ['data/ folder writable', is_writable($dataDir), $dataDir],
        ['app_key set', strlen((string)cfg('app_key')) >= 32, ''],
        ['EVE application configured', cfg('eve_client_id') && cfg('eve_client_secret'), ''],
        ['Site admin locked to one character (OWNER_ID)', site_owner_id() > 0, site_owner_id() ? (names_map([site_owner_id()])[site_owner_id()] ?? (string)site_owner_id()) : 'not set: anyone made admin can get in'],
        ['Feed cron ran in the last 5 minutes', $feed > time() - 300, $feed ? gmdate('Y-m-d H:i', $feed) . ' EVE' : 'never'],
        // a sync that's still busy (a long run skips the next ones) is running, not missing
        ['Sync cron ran in the last 30 minutes', $sync > time() - 1800 || isset($run['sync']), isset($run['sync']) ? 'running for ' . max(1, intdiv(time() - $run['sync']['start'], 60)) . ' min' : ($sync ? gmdate('Y-m-d H:i', $sync) . ' EVE' : 'never')],
    ];
    if (hist_state()['enabled']) {
        $hc = (int)kv_get('cron_history_at', 0);
        $checks[] = ['Can unpack history archives (.tar.bz2)', (bool)hist_extractor(), hist_extractor() ?? 'needs PHP bz2 or the tar command'];
        $checks[] = ['History cron ran in the last 5 minutes', $hc > time() - 300, $hc ? gmdate('Y-m-d H:i', $hc) . ' EVE' : 'never'];
    }
    $models = glob($dataDir . '/models/*.glb') ?: [];
    $dbFile = str_starts_with((string)cfg('db_dsn'), 'sqlite:') ? substr((string)cfg('db_dsn'), 7) : null;
    $counts = admin_counts() + [
        'models' => count($models),
        'modelMB' => round(array_sum(array_map('filesize', $models)) / 1048576, 1),
        'dbMB' => $dbFile && is_file($dbFile) ? round(filesize($dbFile) / 1048576, 1) : null,
    ];
    $boards = db_all('SELECT * FROM boards ORDER BY created DESC');
    $users = db_all('SELECT * FROM users ORDER BY last_login DESC LIMIT 300');
    $nm = names_map(array_merge(array_column($boards, 'entity_id'), array_column($boards, 'created_by'), array_column($users, 'corp_id'), array_column($users, 'main_id')));
    $rule = access_rule();
    $log = log_tail("$dataDir/wrecklog.log", 40);
    return [
        // the cron rows say which job they watch and how recent it must be, so the page can keep them live (srvLive)
        'checks' => array_map(fn($c) => ['name' => $c[0], 'ok' => (bool)$c[1], 'info' => $c[2]] + (preg_match('/^(Feed|Sync|History) cron ran in the last (\d+) minutes$/', $c[0], $m) ? ['cron' => strtolower($m[1]), 'within' => (int)$m[2] * 60] : []), $checks),
        'counts' => $counts,
        'access' => ['mode' => $rule['mode'], 'list' => array_map(fn($i) => ['id' => $i, 'name' => names_map([$i])[$i] ?? (string)$i, 'cat' => db_val('SELECT cat FROM names WHERE id = ?', [$i])], $rule['ids'])],
        'boards' => array_map(fn($b) => ['id' => (int)$b['id'], 'kind' => $b['kind'] === 'char' ? 'character' : 'corporation', 'entity' => (int)$b['entity_id'], 'name' => $nm[(int)$b['entity_id']] ?? '',
            'visibility' => $b['visibility'], 'by' => $nm[(int)$b['created_by']] ?? '', 'created' => (int)$b['created'], 'backfill' => $b['backfill_done'] ? 'done' : 'page ' . $b['backfill_page'], 'discord' => (bool)$b['webhook']], $boards),
        'users' => array_map(fn($u) => ['id' => (int)$u['character_id'], 'name' => $u['name'], 'corp' => $nm[(int)$u['corp_id']] ?? '', 'main' => $u['main_id'] ? ($nm[(int)$u['main_id']] ?? '') : null,
            'admin' => site_owner_id() ? (int)$u['character_id'] === site_owner_id() : (bool)$u['is_admin'], 'sync' => !empty($u['refresh']), 'last' => (int)$u['last_login']], $users),
        'log' => $log, 'srvlog' => ['file' => 'data/logs/' . basename(srv_note_file()), 'lines' => log_tail(srv_note_file(), 60)], 'ownerLocked' => site_owner_id() > 0,
        'history' => hist_status(),
        'backup' => backup_status(),
        'downtime' => dt_status() + ['owner' => site_owner_id() > 0],
        'update' => upd_check(),
    ];
}

/** The last $n lines of a log, read from its end: the log can grow to many megabytes. */
function log_tail(string $file, int $n): array {
    if (!is_file($file) || !($h = @fopen($file, 'rb'))) return [];
    $size = filesize($file); $take = min($size, 65536);
    fseek($h, $size - $take);
    $lines = explode("\n", rtrim((string)fread($h, $take), "\r\n"));
    fclose($h);
    if ($take < $size) array_shift($lines);   // the first one is probably cut
    return array_slice(array_map(fn($l) => rtrim($l, "\r"), $lines), -$n);
}

/** $list: names or ids of corporations and alliances, one per line or comma separated. */
function admin_set_access(string $mode, string $list): array {
    $ids = []; $missed = [];
    foreach (preg_split('/[\r\n,]+/', $list) as $item) {
        $item = trim($item);
        if ($item === '') continue;
        if (ctype_digit($item)) { $ids[] = (int)$item; continue; }
        $hit = null;
        foreach (esi_ids($item) as $r) if (in_array($r['cat'], ['corporation', 'alliance'], true)) { $hit = $r; break; }
        if ($hit) { $ids[] = $hit['id']; db_upsert('names', ['id' => $hit['id'], 'cat' => $hit['cat'], 'name' => $hit['name'], 'updated' => 0], ['id']); }
        else $missed[] = $item;
    }
    $ids = array_values(array_unique($ids));
    if ($mode === 'list' && !$ids) throw new RuntimeException('Add at least one corporation or alliance, or choose "Anyone".');
    kv_set('access', ['mode' => $mode === 'list' ? 'list' : 'any', 'ids' => $ids]);
    return $missed;
}

/* ---------- the front page's sidebar: links to the owner's other projects and the Discord, set in Site admin › Sidebar ---------- */
const SIDE_LINKS = [
    'skillsheet' => ['EVE-Skillsheet', 'Skill plans and character sheets', 'https://gurista.co.uk/eve-skillsheet'],
    'sovmap'     => ['Sov map', 'Who holds what in null-sec', 'https://gurista.co.uk/sov-map/'],
    'guides'     => ['Guides', 'How-tos for new and old pilots', ''],
    'discord'    => ['Discord', 'Come and say hello', 'https://discord.gg/dJK6du9tsZ'],
];
/** Every link with its saved address (or its built-in one) and whether it shows. A link with no address at all shows as "Coming soon". */
function side_links(): array {
    $saved = kv_get('side_links', []);
    $out = [];
    foreach (SIDE_LINKS as $k => [$label, $blurb, $def]) {
        $s = is_array($saved[$k] ?? null) ? $saved[$k] : [];
        $out[] = ['key' => $k, 'label' => $label, 'blurb' => $blurb,
            'url' => (string)($s['url'] ?? '') !== '' ? (string)$s['url'] : $def, 'show' => (bool)($s['show'] ?? true)];
    }
    return $out;
}
function side_activity_on(): bool { return (bool)(kv_get('side_activity') ?? true); }
/** What visitors get: the links that are switched on, and the activity box's setting. */
function side_public(): array {
    return ['links' => array_values(array_map(fn($l) => ['key' => $l['key'], 'label' => $l['label'], 'blurb' => $l['blurb'], 'url' => $l['url']],
        array_filter(side_links(), fn($l) => $l['show']))), 'activity' => side_activity_on()];
}
/** A link's address: https only (or empty), so nothing else can end up in the page's links. */
function side_url_ok(string $u): bool {
    return $u === '' || (strlen($u) <= 300 && preg_match('~^https://[^\s/?#<>"\']+(?:[/?#][^\s<>"\']*)?$~i', $u) === 1);
}
function side_links_save(array $in): array {
    $save = [];
    foreach (SIDE_LINKS as $k => [$label]) {
        $l = is_array($in['links'][$k] ?? null) ? $in['links'][$k] : [];
        $url = trim((string)($l['url'] ?? ''));
        if (!side_url_ok($url)) throw new RuntimeException("$label: use a full address starting with https://, or leave it empty.");
        $save[$k] = ['url' => $url, 'show' => !empty($l['show'])];
    }
    kv_set('side_links', $save);
    if (array_key_exists('activity', $in)) kv_set('side_activity', (bool)$in['activity']);
    return ['links' => side_links(), 'activity' => side_activity_on()];
}

/**
 * The "Current activity" box: how many pilots, corporations, alliances, ships, systems and regions were on a kill in
 * the last 7 days, and how many kills. From the daily counters kept as kills arrive (roll), so it never reads the mails.
 */
function side_activity(int $days = 7): array {
    $d0 = intdiv(time(), 86400) - $days + 1;
    $n = fn(int $c) => (int)db_val('SELECT COUNT(DISTINCT eid) FROM roll WHERE d >= ? AND c = ?', [$d0, $c]);
    $regions = (int)db_val('SELECT COUNT(DISTINCT s.region_id) FROM roll r JOIN systems s ON s.id = r.eid WHERE r.d >= ? AND r.c = ? AND s.region_id > 0', [$d0, ROLL_SYSTEM]);
    return ['days' => $days, 'characters' => $n(ROLL_PILOT), 'corporations' => $n(ROLL_CORP), 'alliances' => $n(ROLL_ALLY), 'ships' => $n(ROLL_SHIP),
        'systems' => $n(ROLL_SYSTEM), 'regions' => $regions,
        'kills' => (int)db_val('SELECT COALESCE(SUM(n), 0) FROM roll WHERE d >= ? AND c = ?', [$d0, ROLL_SYSTEM])];
}
