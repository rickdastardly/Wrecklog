<?php
/* JSON API used by the front end. GET for reads, POST (with the CSRF header) for changes. */
require __DIR__ . '/boot.php';
dt_gate('api');   // downtime: visitors get its status, nothing else runs
session_boot();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
// answers go out gzipped (a kill list is about a sixth of the size): less to send up the Cloudflare tunnel from this
// machine, so pages fill sooner on a slow upload. ob_gzhandler only does it when the browser (or Cloudflare) asks.
if (extension_loaded('zlib') && !ini_get('zlib.output_compression')) ob_start('ob_gzhandler');

function out($data, int $code = 200): never {
    http_response_code($code);
    // a public answer for a logged-out visitor: Cloudflare may keep it for a short while (see EDGE_TTL); browsers never do
    // "still being worked out" (swr): asked again in 2 seconds, so never kept anywhere
    if (is_array($data) && !empty($data['pending'])) { $GLOBALS['EDGE'] = 0; header('Cache-Control: no-store'); }
    if ($code === 200 && !empty($GLOBALS['EDGE'])) {
        foreach (['Set-Cookie', 'Pragma', 'Expires'] as $h) header_remove($h);   // never a session cookie in a shared answer
        header('Cloudflare-CDN-Cache-Control: public, max-age=' . (int)$GLOBALS['EDGE']);
        header('CDN-Cache-Control: public, max-age=' . (int)$GLOBALS['EDGE']);
    }
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE); exit;
}
function fail(string $msg, int $code = 400): never { out(['error' => $msg], $code); }
function kind_arg(): string {
    $k = $_GET['kind'] ?? '';
    if ($k === 'account') {   // the combined view of one login's characters, for its owner only
        global $u;
        if (!$u || (int)($_GET['id'] ?? 0) !== (int)$u['character_id']) fail('That view is only for the pilot who owns it.', 403);
        return $k;
    }
    if (!isset(ENT_COL[$k])) fail('Unknown kind.');
    return $k;
}
function need_admin(?array $u): void {
    if (!$u || empty($u['is_admin'])) fail('Site admins only.', 403);
    if (!admin_fresh()) fail('For safety, Site admin needs a fresh EVE login every 12 hours. Log in again to carry on.', 401);
}
function int_arg(string $k): int { return max(0, (int)($_GET[$k] ?? 0)); }

$a = $_GET['a'] ?? '';
if (!is_string($a)) $a = '';   // ?a[]=x: an unknown request, not a type error on a board's address
$GLOBALS['WL_WHAT'] = 'api:' . (is_string($a) ? substr(preg_replace('/\W/', '', $a), 0, 24) : '');
register_shutdown_function(fn() => req_log('api:' . (is_string($a) ? $a : '')));   // timings for Site admin › Server
$u = current_user();
$body = [];
// a hosted board (stemp.gurista.co.uk): its own logins, only for its admin panel and members-only viewing.
// Everything else on a board reads public data, as a logged-out visitor would on the main site.
$SITE = site_current();
$V = null; $BADMIN = false;
if ($SITE) {
    if (isset($SITE['missing'])) fail('There is no killboard at this address.', 404);
    $V = board_viewer($SITE);
    $BADMIN = site_can_admin($SITE, $V);
    $u = null;
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !str_starts_with($a, 'b_') && $a !== 'scan') fail('Log in on the main site to do that.', 403);
    if ($a !== 'me' && site_settings($SITE)['visibility'] === 'members' && !board_member($SITE, $V)) fail('This board is for members only. Log in with a character in it.', 403);
}
// Reads may be GET; anything that changes something must be a POST with the page's token, so a link or a picture
// on another site can never make a logged-in visitor do it.
const API_READS = ['downtime', 'me', 'front', 'since', 'my_week', 'admin_live', 'feed', 'entity', 'intel', 'members', 'pull', 'entity_kills', 'account', 'months', 'leaderboard', 'entity_tops',
    'summary', 'facts', 'calendar', 'entity_day', 'statbox', 'campaigns', 'campaign', 'camp_kills', 'wars', 'war', 'war_kills', 'entity_wars', 'compare',
    'trophies', 'ranks', 'kill', 'battles', 'battle', 'where', 'report', 'wrapped', 'search', 'item', 'fits', 'alerts', 'scan_get', 'push_key', 'push_get',
    'watchlist', 'watch_feed', 'admin', 'admin_server', 'admin_update_status', 'get_kb', 'site_slug', 'admin_sites', 'b_admin', 'admin_look', 'admin_supporters', 'admin_side'];
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && !in_array($a, API_READS, true)) fail('Use POST.', 405);
$EDGE = edge_ttl($a, $u, $V, $BADMIN);   // Cloudflare's cache: see edge_ttl()
db_page_live();
// the reads that scan many kills (Intel, comparisons, battles, rankings, search): a person clicking around stays far
// below this; a script pulling them in a loop is told to slow down instead of keeping the database busy for everyone
const API_HEAVY = ['intel', 'compare', 'battle', 'battles', 'where', 'report', 'wrapped', 'search', 'item', 'fits', 'summary', 'leaderboard', 'entity_tops',
    'entity_kills', 'calendar', 'facts', 'ranks', 'trophies', 'war_kills', 'camp_kills', 'months', 'entity_day'];
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && in_array($a, API_HEAVY, true) && !rate_ok('read', $u ? 'u' . $u['character_id'] : 'ip' . client_ip(), $u ? 240 : 90))
    fail('That is a lot of pages in a minute. Wait a moment and try again.', 429);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') $GLOBALS['WL_SOFT'] = true;   // see db_soft(): reads never wait long on a busy database
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // a browser always says where a POST came from: refuse ones sent from another site
    $org = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($org !== '' && strcasecmp((string)parse_url($org, PHP_URL_HOST), preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? ''))) !== 0) fail('That came from another site.', 403);
    if (!hash_equals((string)($_SESSION['csrf'] ?? ''), (string)($_SERVER['HTTP_X_CSRF'] ?? ''))) fail('Your session expired. Reload the page and try again.', 403);
    // nobody needs more than this many changes a minute; a script hammering the site does
    if (!rate_ok('post', $u ? 'u' . $u['character_id'] : 'ip' . client_ip(), 40)) fail('Too many changes in a minute. Wait a moment and try again.', 429);
    $body = json_decode(file_get_contents('php://input') ?: '[]', true) ?: [];
    session_write_close();
} else session_write_close();

/** Can the viewer see an entity's private mails (a board they may open)? */
function private_ok(string $kind, int $id, ?array $u): bool {
    if ($kind === 'account') return true;
    if ($kind === 'alliance') return false;
    if (!isset(KIND_OF[$kind])) return false;
    $b = board_get(KIND_OF[$kind], $id);
    return $b && board_can_view($b, $u);
}

try {
    switch ($a) {
        case 'me':
            $vb = viewer_boards($u);
            out(['user' => $u ? ['id' => (int)$u['character_id'], 'name' => $u['name'], 'corp' => ent_ref(names_map([$u['corp_id']]), $u['corp_id']), 'ally' => $u['ally_id'] ? ent_ref(names_map([$u['ally_id']]), $u['ally_id']) : null,
                'scopes' => array_values(array_filter(explode(' ', (string)$u['scopes']))), 'synced' => (int)$u['last_sync'], 'director' => user_is_director($u), 'sync' => !empty($u['refresh']), 'admin' => !empty($u['is_admin']), 'alts' => count(account_ids($u)) - 1, 'waiting' => !empty($u['is_admin']) ? (int)db_val("SELECT COUNT(*) FROM sites WHERE status = 'pending'") : 0,
                'update' => !empty($u['is_admin']) && ($us = kv_get('update')) ? ['available' => upd_available($us), 'ahead' => $us['ahead'] ?? null, 'requested' => !empty($us['requested']) || !empty($us['running']), 'to' => preg_match('/^(\d+\.\d+\.\d+)/', (string)($us['head']['msg'] ?? ''), $vm) ? $vm[1] : null] : null,
                'corps' => array_map(fn($c) => ent_ref(names_map([$c]), $c), array_values(array_filter(account_corps($u), fn($c) => $c >= 98000000 && board_get('corp', $c))))] : null,
                'boards' => ['char' => (bool)$vb['char'], 'corp' => (bool)$vb['corp']], 'version' => $u && site_admin_ok($u) ? WL_VERSION : '', 'commit' => $u && site_admin_ok($u) ? substr((string)(upd_installed()['sha'] ?? ''), 0, 7) : '',
                // (the exact version is the site admin's business)
                'csrf' => $_SESSION['csrf'] ?? '', 'site' => site_name(), 'sso' => (bool)cfg('eve_client_id'),
                'hosted' => $SITE ? site_public($SITE) : null, 'hostedOn' => site_domain() !== '', 'theme' => main_theme(), 'themes' => theme_choices($u ?: $V), 'siteScene' => ($SITE ? site_settings($SITE) : main_look())['scene'],
                'viewer' => $V ? ['id' => (int)$V['character_id'], 'name' => $V['name'], 'admin' => $BADMIN, 'member' => board_member($SITE, $V)] : null]);

        case 'downtime':
            out(dt_status());

        case 'admin_downtime':
            need_admin($u);
            if (!site_owner_id() || (int)$u['character_id'] !== site_owner_id()) fail('Only the site owner (OWNER_ID) can take the site down.', 403);
            $do = (string)($body['do'] ?? '');
            try {
                if ($do === 'end') dt_end('ended by ' . $u['name']);
                elseif ($do === 'plan') {
                    $st = (int)($body['start'] ?? 0); $en = $body['end'] ?? null;
                    dt_plan($st, $en === null || $en === '' ? null : (int)$en, (string)($body['reason'] ?? ''), !empty($body['import']));
                } else fail('Unknown action.');
            } catch (RuntimeException $e) { fail(user_msg($e)); }
            out(dt_status());

        case 'front':
            // the sidebar's links are read each time, so a change in Site admin shows at once
            out($SITE ? site_front($SITE) : front($u) + ['side' => side_public()] + ['eveWrap' => eve_wrapped_banner()]);

        case 'since':
            if ($SITE) out(null);
            out(since_visit(int_arg('t')));

        case 'my_week':
            if (!$u) fail('Log in first.', 401);
            out(pilot_week((int)$u['character_id']));

        case 'feed':
            if ($SITE) out(['kills' => entity_kills($SITE['kind'], (int)$SITE['eid'], 'all', (string)($_GET['f'] ?? ''), int_arg('before'), false)]);
            $ff = (string)($_GET['f'] ?? '');
            // a filtered first page can mean reading a lot of mails to find 50 (awox, titans): shared for 30 seconds
            out(['kills' => !int_arg('before') && $ff !== '' && strlen($ff) < 300 ? kv_cached('c:feed:' . md5($ff), 30, fn() => feed(0, $ff)) : feed(int_arg('before'), $ff)]);

        case 'entity':
            $k = kind_arg(); $id = int_arg('id');
            $p = entity_page($k, $id, $u);
            if (!$p) fail('Nobody by that id.', 404);
            out($p);

        case 'members':
            // an alliance's member count for its page header, counted now if it never has been (the page asks again while pending)
            $id = int_arg('id');
            if (($_GET['kind'] ?? '') !== 'alliance' || !$id) fail('Unknown kind.');
            $am = ally_members_now($id);
            out($am ? ['members' => $am['members'], 'membersPartial' => $am['missing'] > 0, 'corps' => $am['corps'], 'membersSrc' => $am['src'] ?? 'esi', 'membersAt' => $am['at']] : ['pending' => true]);

        case 'intel':
            $k = kind_arg(); $id = int_arg('id');
            $pv = private_ok($k, $id, $u);
            out(swr('intel', $k, $id, 0, $pv));

        case 'pull':
            // the viewer's browser drives the first load of someone's history, a few seconds at a time
            $k = kind_arg(); $id = int_arg('id');
            if ($k === 'account') fail('Not for that view.');
            if (!pulls_wanted()) out(['done' => true, 'found' => 0, 'left' => 0]);   // the whole history is stored here: nothing to ask zKillboard for
            $tag = "$k:$id";
            $lock = fopen(WL_ROOT . '/data/pull.lock', 'c');
            if (!db_val('SELECT 1 FROM pulls WHERE tag = ?', [$tag])) {
                // starting someone's history asks zKillboard for a lot: plenty for people browsing, not for a script walking ids
                if (!rate_ok('pull', client_ip(), 30, 3600)) fail('Lots of new histories from here this hour. Try again later.', 429);
                pull_request($k, $id);
            }
            out(flock($lock, LOCK_EX | LOCK_NB) ? pull_step($tag, microtime(true) + 6) : pull_state($tag));

        case 'entity_kills':
            $k = kind_arg(); $id = int_arg('id');
            out(['kills' => entity_kills($k, $id, (string)($_GET['side'] ?? 'all'), (string)($_GET['f'] ?? ''), int_arg('before'), private_ok($k, $id, $u))]);

        case 'account':
            if (!$u) fail('Log in first.', 401);
            out(account_page($u));

        case 'months':
            $k = kind_arg(); $id = int_arg('id');
            $pv = private_ok($k, $id, $u);
            $m = swr('months', $k, $id, 0, $pv);
            out(isset($m['pending']) ? $m : ['months' => $m]);

        case 'leaderboard':
            $k = kind_arg(); $id = int_arg('id');
            if (!in_array($k, ['corporation', 'alliance'], true)) fail('Leaderboards are for corporations and alliances.');
            if ($k === 'corporation' && ($b = board_get('corp', $id)) && !board_can_view($b, $u)) fail('This corp board is for members only.', 403);
            $mo = (string)($_GET['month'] ?? ''); if (!preg_match('/^(\d{4})-(\d{2})$/', $mo)) $mo = gmdate('Y-m');
            out(swr('lb', $k, $id, (int)str_replace('-', '', $mo), private_ok($k, $id, $u)));

        case 'entity_tops':
            $k = kind_arg(); $id = int_arg('id');
            $pv = private_ok($k, $id, $u); $dy = min(int_arg('days'), 3650);
            out(swr('tops', $k, $id, $dy, $pv));

        case 'summary':
            $k = kind_arg(); $id = int_arg('id');
            $z = ($_GET['src'] ?? '') === 'local' ? null : ($k === 'account' ? account_page($u)['zkb'] : zkb_stats($k, $id));
            if ($z) out(['src' => 'zkb', 'groups' => $z['groups']]);
            $g = swr('lsum', $k, $id, 0, private_ok($k, $id, $u));
            out(isset($g['pending']) ? $g : ['src' => 'local', 'groups' => $g]);

        case 'facts':
            $k = kind_arg(); $id = int_arg('id');
            out(swr('facts', $k, $id, 0, private_ok($k, $id, $u)));
        case 'calendar':
            $k = kind_arg(); $id = int_arg('id');
            $pv = private_ok($k, $id, $u);
            $cal = swr('cal', $k, $id, 0, $pv);
            out(isset($cal['pending']) ? $cal : ['days' => $cal, 'today' => intdiv(time(), 86400)]);
        case 'entity_day':
            $k = kind_arg(); $id = int_arg('id');
            out(entity_day($k, $id, int_arg('d'), private_ok($k, $id, $u)));
        case 'statbox':
            $k = kind_arg(); $id = int_arg('id');
            if ($k === 'account') fail('Not for the combined view.');
            out(swr('sb', $k, $id, 0, false));   // shared by everyone
        case 'comment':
            if (!$u) fail('Log in to comment.', 401);
            try { out(['comments' => comment_add($u, (int)($body['kill'] ?? 0), (string)($body['body'] ?? ''))]); } catch (RuntimeException $e) { fail(user_msg($e)); }
        case 'comment_delete':
            if (!$u) fail('Log in first.', 401);
            try { $kid = comment_delete($u, (int)($body['id'] ?? 0)); out(['comments' => comments_for($kid)]); } catch (RuntimeException $e) { fail(user_msg($e)); }
        case 'campaigns':
            out(['list' => camp_list($u)]);
        case 'campaign':
            $c = camp_get(int_arg('id'));
            if (!$c || !camp_can_view($c, $u)) fail('No such campaign, or it is private.', 404);
            out(camp_report($c) + ['canEdit' => camp_can_edit($c, $u)]);
        case 'camp_kills':
            $c = camp_get(int_arg('id'));
            if (!$c || !camp_can_view($c, $u)) fail('No such campaign.', 404);
            out(['kills' => camp_kills($c, (string)($_GET['side'] ?? ''), int_arg('before'))]);
        case 'camp_save':
            if (!$u) fail('Log in first.', 401);
            $c = !empty($body['id']) ? camp_get((int)$body['id']) : null;
            if (!empty($body['id']) && (!$c || !camp_can_edit($c, $u))) fail('Only the pilot who made this campaign can change it.', 403);
            try { out(['id' => camp_save($c, $body, $u)]); } catch (RuntimeException $e) { fail(user_msg($e)); }
        case 'camp_delete':
            $c = camp_get((int)($body['id'] ?? 0));
            if (!$c || !camp_can_edit($c, $u)) fail('Only the pilot who made this campaign can delete it.', 403);
            db_q('DELETE FROM campaigns WHERE id = ?', [$c['id']]); db_q('DELETE FROM kv WHERE k = ?', ['camp:' . $c['id']]);
            out(['ok' => true]);
        case 'wars':
            out(['list' => wars_list((string)($_GET['which'] ?? 'active'), int_arg('page')), 'total' => (int)db_val('SELECT COUNT(*) FROM wars WHERE updated > 0')]);
        case 'war':
            $w = war_page(int_arg('id'));
            if (!$w) fail('No war by that number.', 404);
            out($w);
        case 'war_kills':
            out(['kills' => war_kills(int_arg('id'), int_arg('before'))]);
        case 'entity_wars':
            $k = kind_arg();
            if (!in_array($k, ['corporation', 'alliance'], true)) fail('Only corporations and alliances go to war.');
            out(['list' => wars_of($k, int_arg('id'))]);
        case 'compare':
            $out = [];
            foreach (array_slice(array_filter(explode(',', (string)($_GET['e'] ?? ''))), 0, 4) as $tok) {
                [$k, $i] = array_pad(explode(':', $tok), 2, 0); $i = (int)$i;
                if (!isset(ENT_COL[$k]) || $i <= 0 || !($info = entity_info($k, $i))) continue;
                $row = ['kind' => $k, 'id' => $i, 'name' => $info['name'], 'ticker' => $info['ticker'] ?? null, 'stats' => stat_box($k, $i), 'months' => stat_months($k, $i, 12)];
                if ($k === 'character') { $t = trophies($i); $row['trophies'] = ['points' => $t['points'], 'earned' => $t['earned'], 'total' => $t['total']]; }
                $out[] = $row;
            }
            out(['list' => $out]);
        case 'trophies':
            $id = int_arg('id');
            if (!$id) fail('Unknown pilot.');
            out(kv_cached("c:troph:$id", 3600, fn() => trophies($id)));
        case 'ranks':
            out(rankings((string)($_GET['per'] ?? 'week'), (string)($_GET['kind'] ?? 'character'), (string)($_GET['m'] ?? 'k')) + ['ready' => stat_ready(), 'periods' => RANK_PERIODS, 'metrics' => RANK_METRICS]);
        case 'kill':
            $p = kill_page(int_arg('id'), $u);
            if (!$p) fail('That killmail is not on this board yet.', 404);
            if (!empty($p['denied'])) fail('This killmail belongs to a members-only board.', 403);
            out($p);

        case 'battles':
            $k = !empty($_GET['kind']) ? kind_arg() : null; $id = int_arg('id');
            if (!$k && $SITE) { $k = $SITE['kind']; $id = (int)$SITE['eid']; }
            $priv = $k ? private_ok($k, $id, $u) : false;
            // the fights list takes a few seconds on a big database and changes slowly: kept for two minutes
            if ($k) { $bt = swr('battles', $k, $id, 0, $priv); out(isset($bt['pending']) ? $bt : ['battles' => $bt]); }
            out(['battles' => kv_cached('battles:all:0:0', 120, fn() => battles(null, null, false, 14))]);

        case 'battle':
            $pk = $_GET['pov'] ?? null; $pid = int_arg('povid');
            $okPov = isset(ENT_COL[$pk]) || ($pk === 'account' && $u && $pid === (int)$u['character_id']);
            $swap = array_slice(array_filter(array_map('intval', explode(',', (string)($_GET['swap'] ?? '')))), 0, 100);
            if (($_GET['key'] ?? '') !== 'custom' && !preg_match('/^\d+-\d+$/', (string)($_GET['key'] ?? ''))) fail('Bad battle id.');
            // a fight that ended over an hour ago doesn't change: kept for 6 hours (a minute while it's going on).
            // Per viewer, as members see their board's private mails.
            $bkey = 'br-' . sha1(json_encode([$_GET['key'] ?? '', $_GET['w'] ?? '', $_GET['sys'] ?? '', int_arg('from'), int_arg('to'), $okPov ? $pk : null, $pid, $swap, $u ? (int)$u['character_id'] : 0]));
            $r = file_cached($bkey, fn($d, $at) => $at > time() - 60 || (($d['end'] ?? time()) < time() - 3600 && $at > time() - 21600), function () use ($u, $okPov, $pk, $pid, $swap) {
                if (($_GET['key'] ?? '') === 'custom' && ($_GET['w'] ?? '') !== '')   // system:from:to, comma separated
                    return battle_windows(array_map(fn($x) => explode(':', $x), array_slice(explode(',', (string)$_GET['w']), 0, 10)), $u, $okPov ? $pk : null, $pid ?: null, $swap);
                if (($_GET['key'] ?? '') === 'custom') return battle_custom(explode(',', (string)($_GET['sys'] ?? '')), int_arg('from'), int_arg('to'), $u, $okPov ? $pk : null, $pid ?: null, $swap);
                preg_match('/^(\d+)-(\d+)$/', (string)$_GET['key'], $m);
                return battle_report((int)$m[1], (int)$m[2], $u, $okPov ? $pk : null, $pid ?: null, $swap);
            });
            if (!$r) fail('No fight found there.', 404);
            out($r);

        case 'where':
            $w = in_array($_GET['what'] ?? '', ['system', 'region', 'ship'], true) ? $_GET['what'] : 'ship';
            $id = int_arg('id');
            if (int_arg('before') || isset($_GET['f'])) out(['kills' => where_rows($w, $id, int_arg('before'), (string)($_GET['f'] ?? ''))]);
            $page = kv_cached("c:place:$w:$id", 300, fn() => place_page($w, $id));
            if (!$page) fail('Not found.', 404);
            out(['head' => $page, 'kills' => where_rows($w, $id, 0)]);

        case 'report':
            $k = $SITE && empty($_GET['kind']) ? $SITE['kind'] : kind_arg();
            $id = $SITE && empty($_GET['kind']) ? (int)$SITE['eid'] : int_arg('id');
            if ($k === 'account') fail('Reports are for pilots, corps and alliances.');
            $per = (string)($_GET['p'] ?? '');
            out(report_build($k, $id, $per === '' ? gmdate('Y-m') : $per));

        case 'wrapped':
            if (($_GET['id'] ?? '') === 'eve') out(eve_wrapped(int_arg('y')));
            out(wrapped_build(int_arg('id'), int_arg('y') ?: (int)gmdate('Y')));

        case 'search':
            out(['results' => search((string)($_GET['q'] ?? ''), !empty($_GET['full']))]);

        /* ---------- changes ---------- */
        case 'item':
            $it = item_page(int_arg('id'));
            if (!$it) fail('Not found.', 404);
            out($it);
        case 'fits':
            $id = int_arg('id');
            if (!(types_map([$id])[$id] ?? null)) fail('Not found.', 404);
            out(hull_fits($id));
        case 'alerts':
            if (!$u) fail('Log in first.', 401);
            out(alerts_get($u));
        case 'alerts_set':
            if (!$u) fail('Log in first.', 401);
            try { out(alerts_set($u, $body)); } catch (RuntimeException $e) { fail(user_msg($e)); }
        case 'alerts_test':
            if (!$u) fail('Log in first.', 401);
            try { out(['ok' => alerts_test($u)]); } catch (RuntimeException $e) { fail(user_msg($e)); }
        case 'fit_save':
            if (!$u) fail('Log in first.', 401);
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Use POST.', 405);
            try { out(fit_save($u, (int)($body['id'] ?? 0))); } catch (RuntimeException $e) { fail(user_msg($e)); }

        case 'scan':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Use POST.', 405);
            // a scan can ask ESI about hundreds of names: a few a minute from one address is plenty
            if (!rate_ok('scan', client_ip(), 12)) fail('That is a lot of scans. Wait a minute and try again.', 429);
            $txt = (string)($body['text'] ?? '');
            if (strlen($txt) > 120000) fail('That is too much to scan at once.');
            try { out(scan_save($txt)); } catch (RuntimeException $e) { fail(user_msg($e)); }
        case 'scan_get':
            try { out(scan_get((string)($_GET['id'] ?? ''))); } catch (RuntimeException $e) { fail(user_msg($e), 404); }

        case 'push_key':
            try { out(['key' => push_keys()['pub']]); } catch (RuntimeException $e) { fail(user_msg($e), 503); }
        case 'push_get':
            if (!$u) fail('Log in first.', 401);
            out(['device' => push_public(push_get($u, (string)($_GET['endpoint'] ?? '')))]);
        case 'push_set':
        case 'push_off':
        case 'push_test':
            if (!$u) fail('Log in first.', 401);
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Use POST.', 405);
            try {
                if ($a === 'push_set') out(['device' => push_subscribe($u, (array)($body['sub'] ?? []), (array)($body['prefs'] ?? []))]);
                if ($a === 'push_off') { push_unsubscribe($u, (string)($body['endpoint'] ?? '')); out(['ok' => true]); }
                out(['ok' => push_test($u, (string)($body['endpoint'] ?? ''))]);
            } catch (RuntimeException $e) { fail(user_msg($e)); }
        case 'board_create':
            if (!$u) fail('Sign in first.', 401);
            $b = board_create($u, ($body['kind'] ?? '') === 'corp' ? 'corp' : 'char');
            out(['ok' => true, 'kind' => $b['kind'] === 'char' ? 'character' : 'corporation', 'id' => (int)$b['entity_id']]);

        case 'board_update':
            $b = board_by_id((int)($body['board'] ?? 0));
            if (!$b || !board_can_admin($b, $u)) fail('Only the board owner, its creator or a director can change it.', 403);
            board_update($b, $body);
            out(['ok' => true]);

        case 'board_delete':
            $b = board_by_id((int)($body['board'] ?? 0));
            if (!$b || !board_can_admin($b, $u)) fail('Only the board owner, its creator or a director can remove it.', 403);
            db_q('DELETE FROM notes WHERE board_id = ?', [$b['id']]);
            db_q('DELETE FROM boards WHERE id = ?', [$b['id']]);
            out(['ok' => true]);

        case 'note':
            if (!$u) fail('Sign in first.', 401);
            note_save($u, (int)($body['kill'] ?? 0), (int)($body['board'] ?? 0), (string)($body['body'] ?? ''), (array)($body['tags'] ?? []));
            out(['ok' => true, 'at' => time()]);

        case 'add_kill':
            if (!$u) fail('Sign in first.', 401);
            $last = (int)kv_get("addkill:{$u['character_id']}", 0);
            if ($last > time() - 5) fail('One at a time, please. Try again in a few seconds.', 429);
            kv_set("addkill:{$u['character_id']}", time());
            $id = add_from_link((string)($body['link'] ?? ''));
            if (!$id) fail('Could not load that killmail. Paste an ESI link (with the hash) or a zKillboard kill link.');
            out(['ok' => true, 'id' => $id]);

        case 'watch':
            if (!$u) fail('Log in to keep a watchlist.', 401);
            $k = (string)($body['kind'] ?? '');
            watch_set($u, $k, (int)($body['id'] ?? 0), !empty($body['on']));
            out(['ok' => true, 'watching' => watching($u, $k, (int)($body['id'] ?? 0))]);

        case 'watchlist':
            if (!$u) fail('Log in to keep a watchlist.', 401);
            out(['list' => watch_list($u)]);

        case 'watch_feed':
            if (!$u) fail('Log in to keep a watchlist.', 401);
            out(['kills' => watch_feed($u, int_arg('before'), (string)($_GET['f'] ?? ''))]);

        case 'alt_unlink':
            if (!$u) fail('Log in first.', 401);
            unlink_alt($u, (int)($body['char'] ?? 0));
            out(['ok' => true]);

        /* ---------- site admin ---------- */
        case 'admin':
            need_admin($u);
            out(admin_status());

        case 'admin_access':
            need_admin($u);
            $missed = admin_set_access((string)($body['mode'] ?? 'any'), (string)($body['list'] ?? ''));
            out(['ok' => true, 'missed' => $missed]);

        case 'admin_server':
            need_admin($u);
            out(admin_server());
        case 'admin_live':   // the Server panel polls this every few seconds
            need_admin($u);
            out(admin_live());
        case 'admin_job':   // Site admin › Server: stop a stuck job, or run a late one now (both carried out by the next job to start)
            need_admin($u);
            $do = (string)($body['do'] ?? '');
            if ($do === 'run') {
                try { out(['ok' => true, 'state' => keep_request((string)($body['job'] ?? ''))]); } catch (RuntimeException $e) { fail(user_msg($e)); }
            }
            if ($do !== 'stop') fail('Unknown action.');
            try { job_stop_request((string)($body['job'] ?? '')); } catch (RuntimeException $e) { fail(user_msg($e)); }
            out(['ok' => true]);
        case 'admin_backup':
            need_admin($u);
            if (($body['do'] ?? '') !== 'now') fail('Unknown action.');
            kv_set('backup_req', time());
            out(['ok' => true, 'backup' => backup_status()]);

        case 'admin_history':
            need_admin($u);
            $s = hist_state();
            $do = (string)($body['do'] ?? '');
            if ($do === 'pause' || $do === 'resume') $s['paused'] = $do === 'pause';
            elseif ($do === 'fast' || $do === 'steady') $s['fast'] = $do === 'fast';
            elseif ($do === 'recheck') { hist_audit_restart(); out(['ok' => true]); }
            elseif ($do === 'from') {
                $f = (string)($body['from'] ?? '');
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) || $f < '2007-12-05' || $f > gmdate('Y-m-d')) fail('Pick a date between 2007-12-05 and today.');
                $s['from'] = $f;
            } else fail('Unknown action.');
            hist_save($s);
            out(['ok' => true]);

        case 'admin_update':
            need_admin($u);
            $do = (string)($body['do'] ?? '');
            if ($do === 'check') out(upd_check(true));
            if ($do === 'apply') {
                // the jobs may be holding the database for a while (a big write-ahead log, an import): wait for it
                // rather than failing with "database is locked" after the usual 10 s
                if (db_is_sqlite()) db()->exec('PRAGMA busy_timeout = 45000');
                upd_request(); out(['ok' => true]);
            }
            fail('Unknown action.');

        case 'admin_update_status':   // the progress bar polls this while an update installs: small and quick
            need_admin($u);
            $us = kv_get('update', []);
            out(['busy' => !empty($us['requested']) || !empty($us['running']), 'requested' => (int)($us['requested'] ?? 0), 'running' => (int)($us['running'] ?? 0),
                'to' => preg_match('/^(\d+\.\d+\.\d+)/', (string)($us['head']['msg'] ?? ''), $vm) ? $vm[1] : null, 'version' => WL_VERSION,
                'prog' => kv_get('update_prog'), 'last' => $us['last'] ?? null, 'now' => time()]);

        case 'admin_board':
            need_admin($u);
            $b = board_by_id((int)($body['board'] ?? 0));
            if (!$b) fail('No such board.', 404);
            if (($body['do'] ?? '') === 'delete') { db_q('DELETE FROM notes WHERE board_id = ?', [$b['id']]); db_q('DELETE FROM boards WHERE id = ?', [$b['id']]); }
            elseif (($body['do'] ?? '') === 'backfill') db_q('UPDATE boards SET backfill_page = 0, backfill_done = 0 WHERE id = ?', [$b['id']]);
            out(['ok' => true]);

        /* ---------- hosted boards ---------- */
        case 'get_kb':
            out(['domain' => site_domain(), 'repo' => (string)cfg('public_repo', ''), 'main' => site_main_host(), 'auto' => (bool)cfg('hosted_auto_approve', false),
                'options' => site_options($u, true), 'boards' => array_map(fn($s) => site_public($s) + ['since' => (int)$s['approved']], db_all("SELECT * FROM sites WHERE status = 'active' ORDER BY approved DESC LIMIT 60"))]);

        case 'site_slug':
            $sl = strtolower(trim((string)($_GET['slug'] ?? '')));
            out(['slug' => $sl, 'problem' => site_slug_problem($sl)]);

        case 'site_request':
            if (!$u) fail('Log in first.', 401);
            $by = (int)($_SESSION['login_char'] ?? 0) ? db_one('SELECT * FROM users WHERE character_id = ?', [(int)$_SESSION['login_char']]) : null;
            if (!$by) fail('Log in again first.', 401);
            // the character that logged in becomes the board's owner, not its main or another alt
            out(['site' => site_request($by + ['is_admin' => $u['is_admin']], (string)($body['kind'] ?? ''), (int)($body['id'] ?? 0), (string)($body['slug'] ?? ''))]);

        case 'admin_sites':
            need_admin($u);
            out(['sites' => sites_all(), 'domain' => site_domain(), 'token' => cf_token() !== '', 'cf' => kv_get('cfsetup'), 'auto' => hosted_auto_approve(), 'themes' => THEMES]);

        case 'admin_cfsetup':
            need_admin($u);
            out(['cf' => cf_setup()]);

        case 'admin_site':
            need_admin($u);
            if (($body['do'] ?? '') === 'owner') {
                $s = db_one('SELECT * FROM sites WHERE id = ?', [(int)($body['site'] ?? 0)]);
                if (!$s) fail('No such board.', 404);
                site_owner_set_by_name($s, (string)($body['name'] ?? ''));
                out(['ok' => true]);
            }
            site_admin_set((int)($body['site'] ?? 0), (string)($body['do'] ?? ''), (string)($body['note'] ?? ''), (string)($body['slug'] ?? ''));
            out(['ok' => true]);

        /* ---------- a board's own admin panel (on its own address) ---------- */
        case 'b_admin':
            if (!$SITE) fail('Open this on the board.', 404);
            if (!$BADMIN) fail($V ? "Only this board's owner and the admins they added can open its admin panel." : 'Log in first.', $V ? 403 : 401);
            if (!board_fresh()) fail('For safety, the admin panel needs a fresh EVE login every 12 hours. Log in again to carry on.', 401);
            out(site_admin_page($SITE, $V));

        case 'my_look': case 'b_my_look':   // a pilot's own theme and scene from Display settings, kept on their login
            $who = $SITE ? $V : $u;
            if (!$who) fail('Log in to keep your theme on your login.', 401);
            out(['mine' => my_look_save($who, $body)]);
        case 'b_save': case 'b_logo': case 'b_bg': case 'b_admin_add': case 'b_admin_remove': case 'b_owner': case 'b_discord_test':
            if (!$SITE || !$BADMIN) fail("Only this board's owner and admins can change it.", 403);
            if (!board_fresh()) fail('For safety, the admin panel needs a fresh EVE login every 12 hours. Log in again to carry on.', 401);
            if ($a === 'b_owner') { site_owner_set($SITE, $V, (int)($body['id'] ?? 0)); out(['ok' => true]); }
            if ($a === 'b_bg') { site_bg_set($SITE, $V, (string)($body['data'] ?? '')); out(['site' => site_public(db_one('SELECT * FROM sites WHERE id = ?', [$SITE['id']]))]); }
            if ($a === 'b_save') out(site_save($SITE, $V, $body));
            if ($a === 'b_logo') { site_logo_set($SITE, $V, !empty($body['reset']) ? null : (string)($body['data'] ?? '')); out(['site' => site_public(db_one('SELECT * FROM sites WHERE id = ?', [$SITE['id']]))]); }
            if ($a === 'b_admin_add') out(['added' => site_admin_add($SITE, $V, (string)($body['name'] ?? ''))]);
            if ($a === 'b_admin_remove') { site_admin_remove($SITE, $V, (int)($body['id'] ?? 0)); out(['ok' => true]); }
            if (!$SITE['webhook']) fail('Save a webhook first.');
            $k = db_one('SELECT * FROM killmails k WHERE k.public = 1 AND ' . site_scope($SITE) . ' ORDER BY k.id DESC LIMIT 1');
            if (!$k) fail('There are no kills on this board yet to test with.');
            $r = discord_post($SITE['webhook'], discord_embed($k, 'Test post: ', (int)$k[$SITE['kind'] === 'alliance' ? 'v_ally' : 'v_corp'] === (int)$SITE['eid']));
            if ($r['status'] >= 300) fail('Discord refused the post (' . $r['status'] . '). Check the webhook still exists.');
            site_log_add($SITE, $V, 'Sent a test post to Discord.');
            out(['ok' => true]);

        case 'admin_hosted':
            need_admin($u);
            if (array_key_exists('auto', $body)) kv_set('hosted_auto', (bool)$body['auto']);
            out(['ok' => true]);

        /* ---------- the main site's look ---------- */
        case 'admin_look':
            need_admin($u);
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                if (!empty($body['upload'])) out(['look' => main_bg_upload((string)$body['upload'])]);
                if (!empty($body['cut'])) { ship_cut_save((int)($body['cut']['id'] ?? 0), (string)($body['cut']['data'] ?? '')); out(['ships' => look_options()['ships']]); }
                if (array_key_exists('icon', $body)) { main_icon_set($body['icon'] === null ? null : (string)$body['icon']); out(['icon' => main_icon_url(), 'iconSmall' => main_icon_small(), 'iconFrom' => main_icon_info()['from'] ?? null]); }
                out(main_look_save($body));
            }
            out(['look' => main_look(), 'icon' => main_icon_url(), 'iconSmall' => main_icon_small(), 'iconFrom' => main_icon_info()['from'] ?? null] + look_options($u));

        /* ---------- the front page's sidebar links ---------- */
        case 'admin_side':
            need_admin($u);
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                try { out(side_links_save($body)); } catch (RuntimeException $e) { fail(user_msg($e)); }
            }
            out(['links' => side_links(), 'activity' => side_activity_on()]);

        /* ---------- supporters: who has unlocked the faction themes ---------- */
        case 'admin_supporters':
            need_admin($u);
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $do = (string)($body['do'] ?? '');
                if ($do === 'grant' || $do === 'ungrant') supporter_grant((string)($body['who'] ?? ''), $do === 'grant');
                elseif ($do === 'check') { if (!kv_get('donate_char')) fail('Connect the donation wallet first.'); donations_sync(true); }
                elseif ($do === 'disconnect') { kv_set('donate_char', 0); kv_set('donate_err', ''); }
                else fail('Unknown request.');
            }
            out(supporters_page());

        case 'admin_user':
            need_admin($u);
            $id = (int)($body['user'] ?? 0);
            if (site_owner_id()) fail('Site admin is locked to one character in the config file (OWNER_ID), so nobody else can be made admin here.');
            if ($id === (int)$u['character_id']) fail('You cannot change your own admin rights.');
            db_q('UPDATE users SET is_admin = ? WHERE character_id = ?', [($body['do'] ?? '') === 'admin' ? 1 : 0, $id]);
            out(['ok' => true]);

        default:
            fail('Unknown request.', 404);
    }
} catch (RuntimeException $e) {
    fail(user_msg($e));
} catch (Throwable $e) {
    wl_log('API error: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    // a site admin is told what it was (it's in their log anyway); everyone else gets the plain line
    fail('Something went wrong on the server.' . (!empty($u['is_admin']) ? ' (' . mb_substr($e->getMessage(), 0, 200) . ')' : ''), 500);
}
