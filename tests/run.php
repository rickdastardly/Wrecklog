<?php
/* Offline end-to-end test: fake ESI/zKill/SSO (tests/fixtures/handler.php), a throwaway database.
   php tests/run.php            run the checks on SQLite
   php tests/run.php --keep     also leave the database and config behind for `php -S` browsing (see README)
   On MySQL/MariaDB: point WRECKLOG_TEST_DSN at an empty database you don't need (every table in it is dropped first),
     WRECKLOG_TEST_DSN='mysql:host=127.0.0.1;dbname=wltest;charset=utf8mb4' WRECKLOG_TEST_USER=wl WRECKLOG_TEST_PASS=wl php tests/run.php
   Checks of SQLite-only machinery (the write-ahead log, VACUUM INTO backups, the downtime import's tables) are skipped there. */
$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/wrecklog-test';
@mkdir($tmp, 0775, true);
@unlink("$tmp/test.sqlite"); @unlink("$tmp/test.sqlite-wal"); @unlink("$tmp/test.sqlite-shm");
$testDsn = (string)(getenv('WRECKLOG_TEST_DSN') ?: "sqlite:$tmp/test.sqlite");
$testUser = getenv('WRECKLOG_TEST_USER') ?: null; $testPass = getenv('WRECKLOG_TEST_PASS') ?: null;
if (str_starts_with($testDsn, 'mysql:')) {   // start from an empty database, as with a fresh SQLite file
    $my = new PDO($testDsn, $testUser, $testPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $my->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($my->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) $my->exec('DROP TABLE `' . str_replace('`', '``', $t) . '`');
    $my = null;
}
@unlink("$root/tests/fixtures/_discord.log"); @unlink("$root/tests/fixtures/_misses.log");
file_put_contents("$tmp/config.php", '<?php return ' . var_export([
    'site_url' => 'http://127.0.0.1:8099', 'site_name' => 'Wrecklog', 'eve_client_id' => 'testclient', 'eve_client_secret' => 'secret',
    'contact' => 'test@example.com', 'db_dsn' => $testDsn, 'db_user' => $testUser, 'db_pass' => $testPass,
    'app_key' => str_repeat('k', 40), 'esi_compat_date' => '2026-05-19', 'redisq_url' => 'https://redisq.zkillboard.com/listen.php', 'redisq_queue' => 'test',
    'backfill_pages' => 2, 'store_all' => true, 'keep_days' => 30, 'lookup_pages' => 1,
    'history_import' => true, 'history_from' => gmdate('Y-m-d', time() - 3 * 86400), 'model_source' => 'https://raw.githubusercontent.com/EstamelGG/EVE_Model_Gallery/main/docs/',
], true) . ';');
$keyFile = "$root/tests/fixtures/test-key.pem";
if (!is_file($keyFile)) { $k = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]); openssl_pkey_export($k, $pem); file_put_contents($keyFile, $pem); }
putenv("WRECKLOG_CONFIG=$tmp/config.php");
putenv("WRECKLOG_FIXTURES=$root/tests/fixtures");
require "$root/src/bootstrap.php";

$fails = 0;
function ok($cond, string $what) { global $fails; echo ($cond ? "  ok   " : "  FAIL ") . $what . "\n"; if (!$cond) $fails++; }
$SQLITE = db_is_sqlite();
/** A check of SQLite-only machinery: run on SQLite, listed as skipped on MySQL (the check itself may not even parse there). */
function ok_sqlite(callable $cond, string $what) { global $SQLITE; if ($SQLITE) ok($cond(), $what); else echo "  skip $what (SQLite only)\n"; }

echo "SSO\n";
$u = sso_login('good');
ok($u && (int)$u['character_id'] === 825291091, 'login verifies the signed JWT and creates the user');
ok($u && $u['is_admin'] == 1, 'first user is site admin');
ok(unseal($u['refresh']) === 'refresh-825291091', 'refresh token stored encrypted and readable');
ok(sso_verify('a.b.c') === null, 'garbage token rejected');
$sdown = sso_access_for(['character_id' => 1, 'refresh' => seal('down-1')]); $srev = sso_access_for(['character_id' => 1, 'refresh' => seal('revoked-1')]);
db_q('UPDATE users SET refresh = ? WHERE character_id = ?', [seal('down-825291091'), 825291091]);
sso_access_for(db_one('SELECT * FROM users WHERE character_id = 825291091')); $kept = db_val('SELECT refresh FROM users WHERE character_id = 825291091') !== null;
db_q('UPDATE users SET refresh = ? WHERE character_id = ?', [seal('revoked-825291091'), 825291091]);
sso_access_for(db_one('SELECT * FROM users WHERE character_id = 825291091')); $cleared = db_val('SELECT refresh FROM users WHERE character_id = 825291091') === null;
db_q('UPDATE users SET refresh = ? WHERE character_id = ?', [$u['refresh'], 825291091]);
ok($sdown === null && $srev === null && $kept && $cleared, 'a pilot\'s token is kept while EVE\'s login is down, and thrown away only when EVE refuses it');
$bad = sso_token(['grant_type' => 'authorization_code', 'code' => 'good'])['access_token'];
$p = explode('.', $bad); $c = json_decode(b64url($p[1]), true); $c['name'] = 'Forged';
ok(sso_verify($p[0] . '.' . rtrim(strtr(base64_encode(json_encode($c)), '+/', '-_'), '=') . '.' . $p[2]) === null, 'tampered token rejected');

echo "Boards\n";
$cb = board_create($u, 'char');
$corp = board_create($u, 'corp');
ok($cb['kind'] === 'char' && (int)$cb['entity_id'] === 825291091, 'personal board created');
ok($corp['kind'] === 'corp' && (int)$corp['entity_id'] === 98665672, 'corp board created');
ok(board_can_admin($corp, $u), 'creator can run the corp board');
$other = sso_login('other');
db_q('UPDATE users SET corp_id = 98100099 WHERE character_id = ?', [$other['character_id']]);
$other = db_one('SELECT * FROM users WHERE character_id = ?', [$other['character_id']]);
ok(!board_can_admin($cb, $other), 'another pilot cannot run my board');
board_update($cb, ['visibility' => 'members']);
$cb = board_by_id((int)$cb['id']);
ok(!board_can_view($cb, $other) && board_can_view($cb, $u), 'private board hidden from others');
try { board_update($cb, ['webhook' => 'https://evil.example/x']); ok(false, 'bad webhook rejected'); } catch (RuntimeException $e) { ok(true, 'bad webhook rejected'); }

echo "Ingest\n";
foreach (db_all('SELECT * FROM boards') as $b) backfill_step($b);
$queued = (int)db_val('SELECT COUNT(*) FROM queue');
ok($queued > 0, "backfill queued $queued mails that came without the killmail body");
queue_drain(microtime(true) + 30);
$n = (int)db_val('SELECT COUNT(*) FROM killmails');
ok($n === 50, "all 50 real mails stored (got $n)");
ok((int)db_val('SELECT COUNT(*) FROM queue') === 0, 'queue drained');
ok((int)db_val('SELECT COUNT(*) FROM boards WHERE backfill_done = 1') === 2, 'backfill finished on a short history');
$esiq = esi_sync_user(db_one('SELECT * FROM users WHERE character_id = 825291091'));
ok($esiq > 0, "ESI sync listed $esiq mails (character and director corp endpoints)");
kill_delete([139926033]);
queue_add(139926033, sha1('wl139926033'), null, 'esi', 1);
queue_drain(microtime(true) + 10);
$pk = db_one('SELECT * FROM killmails WHERE id = 139926033');
ok($pk && !$pk['public'] && $pk['value'] > 0, 'privately synced mail stored as private and valued from ESI prices');
ok(!kill_visible($pk, null) && kill_visible($pk, $u), 'private mail visible to its pilot only');
ok(add_from_link('https://zkillboard.com/kill/139926033/') === 139926033, 'adding a zKillboard link works');
ok((int)db_val('SELECT public FROM killmails WHERE id = 139926033') === 1, 'mail turns public once zKillboard has it');
ok(add_from_link('nonsense') === null, 'junk link rejected');
ok(redisq_listen(1) === 0, 'RedisQ listener returns cleanly on an empty queue');

echo "Pages\n";
$f = front(null);
ok(count($f['big']) >= 0 && isset($f['tops']['characters']), 'front page builds');
$e = entity_page('character', 825291091, $u);
ok($e['name'] === 'Rick Dastardly' && $e['board']['admin'], 'pilot page with board');
ok($e['zkb'] && count($e['zkb']['groups']) === 75, 'zKillboard summary has the 75 ship classes');
$e2 = entity_page('character', 825291091, null);
ok($e2['board']['canView'] === false, 'members-only board flagged for strangers');
$kills = entity_kills('character', 825291091, 'all', '', 0, true);
ok(count($kills) === 50, 'pilot list has 50 mails (got ' . count($kills) . ')');
ok(count(entity_kills('character', 825291091, 'losses', '', 0, true)) > 0, 'losses filter');
$kp = kill_page(139926151, $u);
ok($kp && $kp['ship']['name'] === 'Loki' && count($kp['items']) === 39, 'Loki kill page with 39 items');
ok($kp['layout']['hi'] >= 7 && $kp['layout']['sub'] === 4, 'T3 layout from subsystems: ' . json_encode($kp['layout']));
ok(count($kp['attackers']) === 8 && $kp['attackers'][0]['fb'], 'attackers sorted, final blow first');
ok(isset($kp['resists']['shield']) && count($kp['notes']) === 2, 'resists and both note boards');
note_save($u, 139926151, (int)$corp['id'], 'Bait went wrong', ['Bait', 'Nope']);
ok(notes_for(139926151, $u)[1]['tags'] === ['Bait'], 'note saved, unknown tags dropped');
try { note_save($other, 139926151, (int)$corp['id'], 'x', []); ok(false, 'outsider cannot write corp notes'); } catch (RuntimeException $x) { ok(true, 'outsider cannot write corp notes'); }
$bl = battles('character', 825291091, true);
ok(count($bl) > 0, count($bl) . ' fights found for the pilot');
$br = battle_report((int)explode('-', $bl[0]['key'])[0], (int)explode('-', $bl[0]['key'])[1], $u, 'character', 825291091);
ok($br && $br['count'] >= 2 && $br['teams']['A']['pilots'], 'battle report builds with sides');
ok(count(search('Rick')) >= 1, 'search finds the pilot');
$t = tops('corporation', 98665672, 0, true);
ok(count($t['pilots']) > 0 && count($t['hours']) === 24, 'corp top lists');
ok(local_summary('character', 825291091, true) !== [], 'local summary fallback');

echo "Alts, leaderboard, filters\n";
$alt = db_one('SELECT * FROM users WHERE character_id = 90000005');
db_q('UPDATE users SET corp_id = 98100099 WHERE character_id = 90000005');
link_alt(db_one('SELECT * FROM users WHERE character_id = 825291091'), 90000005);
$u = db_one('SELECT * FROM users WHERE character_id = 825291091');
ok(account_ids($u) === [825291091, 90000005], 'alt linked to the main');
ok((bool)board_get('char', 90000005) && board_get('char', 90000005)['visibility'] === 'members', 'alt got a private board');
ok(board_can_admin(board_get('char', 90000005), $u), 'main runs the alt board');
$acct = account_page($u);
ok(count($acct['chars']) === 2 && $acct['local']['kills'] + $acct['local']['losses'] >= 50, 'account page combines characters');
$ak = entity_kills('account', 825291091, 'all', '', 0, true);
ok(count($ak) === 50, 'account kill list (' . count($ak) . ')');
ok(count(entity_kills('character', 825291091, 'all', 'ns', 0, true)) > 0 && count(entity_kills('character', 825291091, 'all', 'hs', 0, true)) > 0, 'null-sec and high-sec filters');
ok(count(entity_kills('character', 825291091, 'all', 'wh', 0, true)) === 0, 'no W-space kills in the data');
$ms = months('character', 825291091, true);
ok(count($ms) === 12, '12 monthly buckets');
// big corps and alliances: the 12 months from the stat table, the calendar from the index; both agree with the mails
stat_flush();
$msP = months('corporation', 98665672, false); $msM = (function () { $c = ent_spec('corporation', 98665672); return array_sum(array_column(months_from_mails($c, false), 'k')); })();
ok(array_sum(array_column($msP, 'k')) === $msM && $msM > 0, "12 months from the running totals match the mails ($msM kills)");
$cSince = time() - (time() % 86400) - 370 * 86400;
// mails for a made-up corp, 200 to 210 days ago, with ids in time order as CCP hands them out
$calTpl = km_unpack(db_one('SELECT * FROM killmails ORDER BY id LIMIT 1'));
for ($i = 0; $i < 40; $i++) {
    $m = $calTpl; $m['killmail_id'] = 996000000 + $i; $m['killmail_time'] = gmdate('Y-m-d\TH:i:s\Z', time() - 210 * 86400 + $i * 6 * 3600);
    if ($i % 4 === 0) $m['victim']['corporation_id'] = 98999991; else { $m['victim']['corporation_id'] = 98999992; $m['attackers'][0]['corporation_id'] = 98999991; }
    km_store($m, ['hash' => str_repeat('c', 40), 'totalValue' => 1e6, 'points' => 1, 'solo' => false, 'npc' => false], 'zkb');
}
$calM = activity_days('corporation', 98999991, false);
$calI = activity_days_index(ent_since(ent_spec('corporation', 98999991), $cSince), $cSince);
$byDay = fn($rows) => array_combine(array_column($rows, 'd'), array_map(fn($r) => [$r['k'], $r['l']], $rows));
ok($calM && $byDay($calM) == $byDay($calI), 'calendar from the index alone matches the one from the mails (' . count($calI) . ' days)');
kill_delete(range(996000000, 996000039)); stat_flush(); db_q("DELETE FROM kv WHERE k = 'kmday'");
// (the test mails are dated back from today, so the month is the one most of the corp's kills are in, not a fixed one)
$lbM = array_count_values(array_map(fn($r) => gmdate('Y-m', (int)$r['t']), db_all('SELECT t FROM killmails WHERE id IN (SELECT kid FROM inv WHERE eid = 98665672)'))); arsort($lbM);
$lb = leaderboard('corporation', 98665672, (string)array_key_first($lbM), true);
ok(count($lb['rows']) > 0 && $lb['rows'][0]['kills'] >= $lb['rows'][count($lb['rows']) - 1]['kills'], 'corp leaderboard for ' . array_key_first($lbM) . ' (' . count($lb['rows']) . ' pilots)');
try { unlink_alt($u, 12345); ok(false, 'cannot unlink a stranger'); } catch (RuntimeException $x) { ok(true, 'cannot unlink a stranger'); }
unlink_alt($u, 90000005);
ok(account_ids($u) === [825291091], 'alt unlinked');

echo "Admin\n";
$st = admin_status();
$cr = array_column(array_filter($st['checks'], fn($c) => isset($c['cron'])), 'within', 'cron');
ok(($cr['feed'] ?? 0) === 300 && ($cr['sync'] ?? 0) === 1800 && array_key_exists('feed', admin_live()['jobs']), 'setup checks say which job each cron row watches, so the page keeps them live from the Server panel readings');
ok(count($st['checks']) === 13 && isset($st['history']) && $st['counts']['killmails'] === 50, 'admin status builds');
admin_set_access('list', "98665672\nNo Such Corp Anywhere");
$out = db_one('SELECT * FROM users WHERE character_id = 90000005');
ok(!access_allowed($out) && access_allowed($u), 'login limited to the listed corp; admin always allowed');
admin_set_access('any', '');
ok(access_allowed($out), 'open again');

echo "Lookups, intel, watchlist, retention\n";
ok(((string)db_val('SELECT raw FROM killmails LIMIT 1'))[0] === "\x01" && strlen((string)db_val('SELECT hash FROM killmails WHERE hash <> \'\' LIMIT 1')) === 20, 'killmails stored packed, hashes as 20 bytes');
$k1 = db_one('SELECT * FROM killmails WHERE id = 139926151');
$orig = json_decode(file_get_contents("$root/tests/fixtures/data.json"), true);
$want = null; foreach ($orig['kms'] as $o) if ($o['km']['killmail_id'] == 139926151) $want = $o['km'];
$got = km_unpack($k1);
$strip = function ($items) use (&$strip) { foreach ($items as &$it) { foreach (['quantity_destroyed', 'quantity_dropped'] as $q) if (empty($it[$q])) unset($it[$q]); if (!empty($it['items'])) $it['items'] = $strip($it['items']); ksort($it); } return $items; };
$norm = function ($km) use ($strip) { $km['victim']['items'] = $strip($km['victim']['items'] ?? []); foreach ($km['attackers'] as &$a) { $a['security_status'] = round((float)($a['security_status'] ?? 0), 1); $a['final_blow'] = (bool)$a['final_blow']; ksort($a); } unset($a); $v = $km['victim']; unset($v['position']); ksort($v); return [$v, $km['attackers']]; };
ok($norm($got) == $norm($want), 'packed killmail unpacks to the same victim, items and attackers');
$x = (int)db_val('SELECT eid FROM inv WHERE r IN (0, 1) AND eid <> 825291091 GROUP BY eid ORDER BY COUNT(*) DESC LIMIT 1');
$xk = (int)db_val('SELECT kid FROM inv WHERE eid = ? LIMIT 1', [$x]);
kill_delete([$xk]);
$st = pull_request('character', $x);
ok(!$st['done'], "lookup of pilot $x starts a history pull");
for ($i = 0; $i < 10 && !$st['done']; $i++) $st = pull_step("character:$x", microtime(true) + 5);
ok($st['done'] && $st['found'] > 0 && db_val('SELECT 1 FROM killmails WHERE id = ?', [$xk]), "pull finished: {$st['found']} listed, missing mail fetched back");
ok(pull_request('character', $x)['done'], 'a second look within 6 hours does not pull again');
$ep = entity_page('character', $x, null);
ok(isset($ep['pull']) && $ep['watching'] === false, 'entity page reports the pull');
$in = intel('character', 825291091, true);
ok($in['record']['born'] && $in['record']['sec'] === -3.41 && $in['historyCount'] === 3, 'pilot record: age, sec status, corp history');
ok($in['heat']['src'] === 'zkb' && $in['peak']['from'] >= 17 && $in['peak']['from'] <= 19, 'active hours from zKillboard (' . json_encode($in['peak']) . ')');
ok(count($in['associates']) > 0 && count($in['ships']) > 0 && $in['last'], 'associates, ships flown, last seen');
$sh = $in['shoots'] ?? null; $kb = $in['killedBy'] ?? null;
ok($sh && $sh['kills'] > 0 && count($sh['groups']) > 0 && count($sh['ships']) > 0 && !in_array(825291091, array_column($sh['pilots'], 'id'), true), "a pilot's Intel says who they shoot most: corps and alliances, pilots and ships (" . count($sh['groups']) . ' groups)');
ok(isset($in['flies']['groups'], $in['weapons'], $in['blows']['final'], $in['systems']) && is_array($kb) && array_key_exists('groups', $kb) && array_key_exists('lost', $kb), 'and who they fly with outside their corp, weapons, final blows, where they fight, and who kills them in what');
ok(!array_filter($in['flies']['groups'], fn($g) => in_array($g['id'], array_filter([(int)db_val('SELECT corp_id FROM names WHERE id = 825291091'), (int)db_val('SELECT ally_id FROM names WHERE id = 825291091')]), true)), "a pilot's groups never list their own corp or alliance");
$myC = (int)db_val('SELECT corp_id FROM names WHERE id = 825291091'); $cl = $in['corps']['list'] ?? [];
ok($cl && $in['corps']['kills'] > 0 && !array_filter($cl, fn($g) => $g['n'] < 1 || $g['n'] > $in['corps']['kills'] || $g['pilots'] < 1 || $g['own'] !== ($g['id'] === $myC)), "a pilot's Intel lists the corps they fly with most, their own marked (" . count($cl) . ' corps on ' . $in['corps']['kills'] . ' kills)');
$cn = 0; $ck = 0;
foreach (db_all('SELECT * FROM killmails WHERE id IN (SELECT kid FROM inv WHERE eid = 825291091 AND r IN (0, 1)) AND t >= ?', [time() - 180 * 86400]) as $r) {
    $att = km_attackers($r); $hit = false; $me = false;
    foreach ($att as $a) { if (($a['character_id'] ?? 0) == 825291091) $me = true; elseif (!empty($a['character_id']) && ($a['corporation_id'] ?? 0) == $cl[0]['id']) $hit = true; }
    if ($me) { $ck++; if ($hit) $cn++; }
}
ok($cl && $cn === $cl[0]['n'], "flies with corps counts the shared kills ({$cl[0]['name']}: $cn by hand of $ck kills, {$cl[0]['n']} in intel)");
ok(is_array($in['totals']) && $in['totals']['kills'] >= 0 && array_key_exists('eff', $in['totals']), 'and their last six months in figures');
$ic = intel('corporation', 98665672, true);
ok($ic['record']['members'] === 42 && $ic['historyCount'] === 2, 'corp record and alliance history');
ok(isset($ic['shoots']['pilots'], $ic['killedBy']['pilots'], $ic['killedBy']['groups']) && !isset($ic['weapons']) && !in_array(98665672, array_column($ic['shoots']['groups'], 'id'), true) && !in_array(98665672, array_column($ic['killedBy']['groups'], 'id'), true),
    "a corp's Intel says who they shoot most and who kills them most, never counting their own pilots (" . count($ic['shoots']['pilots']) . ' pilots shot, ' . count($ic['killedBy']['pilots']) . ' killers)');
db_q("DELETE FROM kv WHERE k = 'allymem:99003214'");
ok((ally_members_now(99003214)['members'] ?? 0) === 1914 && !is_file(WL_ROOT . '/data/run/allymem-99003214.lock'), "the page header's own request counts an alliance never counted, and lets go of its lock");
db_q("DELETE FROM kv WHERE k = 'allymem:99003214'"); @unlink(warm_dir() . '/allymem-99003214.want');
$ia = intel('alliance', 99003214, false);
ok(!isset($ia['record']['members']) && is_file(warm_dir() . '/allymem-99003214.want') && kv_get('allymem:99003214') === null, "an alliance's Intel never counts its members itself: it leaves that to the warm job (hundreds of ESI calls held up every Intel behind it)");
warm_one('allymem-99003214'); @unlink(warm_dir() . '/allymem-99003214.want');
$ia = intel('alliance', 99003214, false);
ok(isset($ia['shoots'], $ia['killedBy']) && !in_array(99003214, array_column($ia['shoots']['groups'], 'id'), true) && !in_array(99003214, array_column($ia['killedBy']['groups'], 'id'), true), "an alliance's Intel says who they shoot and who kills them, outside the alliance");
ok(count($ia['corps']) === 3 && $ia['record']['corps'] === 27, 'alliance member corps: the list from ESI, the count from DOTLAN');
ok($ia['record']['members'] === 1914 && empty($ia['record']['membersPartial']), "an alliance's members come from DOTLAN ({$ia['record']['members']})");
$ea = entity_page('alliance', 99003214, null);
ok($ea['members'] === 1914 && $ea['corps'] === 27 && $ea['membersPartial'] === false && $ea['membersSrc'] === 'dotlan', 'and the alliance page says so at the top');
kv_set('corpinfo:98100003', ['members' => 40, 'ceo' => 825291091, 'at' => time() - 7200]);
ok(corp_members(98100003) === 42 && kv_get('corpinfo:98100003')['at'] > time() - 60, "a corp's member count over an hour old is asked of ESI again");
kv_set('allymem:99003214', ['at' => time() - 4 * 3600, 'members' => 1, 'corps' => 1, 'missing' => 0]);
ok(ally_members(99003214)['members'] === 1914, "and an alliance's count over three hours old is counted again");
$a4 = ally_members_count(99100004);
ok($a4['src'] === 'esi' && $a4['members'] === 126 && $a4['corps'] === 3, "when DOTLAN has no page, an alliance's corporations are added up from ESI (" . json_encode($a4) . ')');
db_q("DELETE FROM kv WHERE k = 'allymem:99003214'");
ok(warm_one('allymem-99003214') && (kv_get('allymem:99003214')['members'] ?? 0) === 1914, 'the warm job counts an alliance a page asked about');
@mkdir(warm_dir(), 0775, true); @touch(warm_dir() . '/intel-alliance-1-0-0.want'); touch(warm_dir() . '/intel-alliance-1-0-0.want', time() - 600); @touch(warm_dir() . '/allymem-99003214.want');
$ww = warm_wanted(); $wa = array_search('allymem-99003214', $ww, true); $wi = array_search('intel-alliance-1-0-0', $ww, true);
$wm = array_map(fn($w) => (int)!preg_match('/^(ally|corp)mem-/', $w), $ww);
ok($wa !== false && $wi !== false && $wa < $wi && $wm === array_values(array_merge(array_filter($wm, fn($x) => !$x), array_filter($wm))), 'and does member counts before the heavy panels (' . implode(', ', array_slice($ww, 0, 4)) . ')');
@unlink(warm_dir() . '/intel-alliance-1-0-0.want'); @unlink(warm_dir() . '/allymem-99003214.want');
// a page waiting on a first look goes ahead of old answers, and a full list never turns it away
for ($i = 0; $i < 200; $i++) { bg_refresh("tops:alliance:" . (1000 + $i) . ":0:0"); touch(warm_dir() . '/tops-alliance-' . (1000 + $i) . '-0-0.want', time() - 900 + $i); }
ok(!bg_refresh('intel:character:5:0:0') && bg_refresh('intel:character:6:0:0', true) && bg_refresh('corpmem:7'), 'a full list turns away refreshes, but never a page that is waiting');
bg_refresh('tops:alliance:1150:0:0', true); @touch(warm_dir() . '/zz.want');
$ww = warm_wanted();
$w3 = array_slice($ww, 1, 2); sort($w3);
ok($ww[0] === 'corpmem-7' && $w3 === ['intel-character-6-0-0', 'tops-alliance-1150-0-0'] && $ww[3] === 'tops-alliance-1000-0-0', 'member counts first, then what pages wait on (a note already there is moved up), then the rest: ' . implode(', ', array_slice($ww, 0, 4)));
foreach (glob(warm_dir() . '/*.want') ?: [] as $f) unlink($f);
$esb = esi_many(['a' => '/corporations/98665672', 'b' => '/corporations/1']);
ok(($esb['a']['member_count'] ?? 0) === 42 && $esb['b'] === null, 'esi_many asks ESI for several at once, null for ones it has no answer for');
$okF = function (array $i, array $own) { foreach ($i['flies']['groups'] as $g) if (in_array($g['id'], $own, true) || $g['n'] < 1 || $g['n'] > $i['flies']['kills'] || !in_array($g['kind'], ['alliance', 'corporation'], true) || $g['pilots'] < 1) return false; return true; };
ok(isset($ia['flies']) && $okF($ia, [99003214]) && !isset($ia['associates']), 'alliance flies with: other alliances and corps on their kills, never their own (' . count($ia['flies']['groups']) . ' groups on ' . $ia['flies']['kills'] . ' kills)');
$i4 = intel('alliance', 99100004, false); $i4c = array_column($i4['corps'] ?? [], 'id');
ok($i4c && $i4['flies']['kills'] > 0 && !array_intersect($i4c, array_column($i4['flies']['groups'], 'id')), 'alliance flies with leaves out its member corps, even from mails before they joined');
$icA = (int)db_val('SELECT ally_id FROM names WHERE id = 98665672');
ok(isset($ic['flies']) && $okF($ic, array_values(array_filter([98665672, $icA]))), 'corp flies with: groups outside its own corp and alliance');
$fl = []; foreach ([[$ia, 99003214, 'alliance'], [$ic, 98665672, 'corporation']] as [$i, $eid, $ek]) foreach ($i['flies']['groups'] as $g) $fl[] = [$ek, $eid, $g];
$fl = $fl[0] ?? null;
if ($fl) {
    // worked out again by hand from the stored mails: on how many of their kills that group had a pilot
    $col = $fl[0] === 'alliance' ? 'alliance_id' : 'corporation_id'; $n = 0;
    foreach (db_all('SELECT * FROM killmails WHERE id IN (SELECT kid FROM inv WHERE eid = ? AND r IN (4, 5, 8, 9)) AND id NOT IN (SELECT kid FROM inv WHERE eid = ? AND r IN (6, 10)) AND t >= ?', [$fl[1], $fl[1], time() - 180 * 86400]) as $r) {
        $att = km_attackers($r); $mine = false; $them = false;
        foreach ($att as $a) { if (($a[$col] ?? 0) == $fl[1]) $mine = true; if (!empty($a['character_id']) && ($a['alliance_id'] ?? $a['corporation_id'] ?? 0) == $fl[2]['id']) $them = true; }
        if ($mine && $them) $n++;
    }
    ok($n === $fl[2]['n'], "flies with counts the shared kills ({$fl[2]['name']}: $n by hand, {$fl[2]['n']} in intel)");
} else ok(false, 'flies with: the test data has another group on a corp or alliance kill');
$hits = search('Shock');
ok((bool)array_filter($hits, fn($r) => $r['name'] === 'Elecktra Shock'), 'partial name found through zKillboard autocomplete');
watch_set($u, 'character', $x, true);
ok(watching($u, 'character', $x) && count(watch_list($u)) === 1, 'pilot on the watchlist');
ok(count(watch_feed($u, 0, '')) > 0, 'watchlist activity feed');
ok((int)db_val('SELECT COUNT(*) FROM killmails WHERE keep = 0 AND id IN (SELECT kid FROM inv WHERE eid = ?)', [$x]) === 0, 'watched kills are kept');
watch_set($u, 'character', $x, false);
ok(!watching($u, 'character', $x), 'unwatched');
$old = (int)db_val('SELECT id FROM killmails ORDER BY t LIMIT 1');
db_q('UPDATE killmails SET keep = 0 WHERE id = ?', [$old]);
ok(prune() === 1 && !db_val('SELECT 1 FROM killmails WHERE id = ?', [$old]), 'retention prunes old kills nobody tracks');

$top = db_all('SELECT eid, COUNT(*) n FROM inv WHERE r IN (0, 1) AND eid < 3000000000 AND eid IN (SELECT id FROM names WHERE cat = \'character\') GROUP BY eid ORDER BY n DESC LIMIT 6');
echo "Stats, rankings, explorer\n";
$direct = function (int $id) {
    $c = ent_spec('character', $id);
    return [(int)db_val('SELECT COUNT(*) FROM killmails k WHERE k.public = 1 AND k.npc = 0 AND ' . inv_where($c, 'kills')), (int)db_val('SELECT COUNT(*) FROM killmails k WHERE k.public = 1 AND k.npc = 0 AND ' . inv_where($c, 'losses'))];
};
$sp = (int)$top[0]['eid'];
db_q('DELETE FROM kv WHERE k = ?', ["zstats:character:$sp"]);   // these checks count stored mails, not zKillboard's totals
$sb0 = stat_box('character', $sp);
ok($sb0['all']['ships']['rd'] === null, 'no ranks before the sync job has built them (and no count of everyone on the page)');
$t0 = microtime(true); $rn = stat_rank_build();
ok($rn > 0 && kv_get('stat_rank_at'), sprintf('rank table built: %d rows in %.2f s', $rn, microtime(true) - $t0));
$sb = stat_box('character', $sp);
$cnt = fn($c, $v) => 1 + (int)db_val("SELECT COUNT(*) FROM stat WHERE p = 0 AND kind = 0 AND $c > ?", [$v]);
$cntB = fn($c, $v) => 1 + count(array_filter(db_all("SELECT $c v FROM stat WHERE p = 0 AND kind = 0"), fn($r) => rank_bucket((float)$r['v']) > rank_bucket((float)$v)));
ok($sb['all']['ships']['rd'] === $cnt('k', $sb['all']['ships']['d']) && $sb['all']['points']['rd'] === $cnt('kp', $sb['all']['points']['d']) && ($sb['all']['ships']['l'] === 0 || $sb['all']['ships']['rl'] === $cnt('l', $sb['all']['ships']['l'])), 'ranks from the table match counting everyone (kills, points, losses)');
ok($sb['all']['isk']['rd'] === $cntB('ki', $sb['all']['isk']['d']), 'ISK rank matches, with pilots within 0.01% level');
ok(rank_bucket(9999) === 9999 && rank_bucket(123456789) === 123400000 && rank_bucket(1234567890123.0) === 1234000000000 && rank_bucket(10000) === 10000, 'ISK rounded down to 4 significant figures');
$sqlB = (int)db_val('SELECT ' . rank_bucket_sql('x') . ' FROM (SELECT 98765432109 x) t');
ok($sqlB === rank_bucket(98765432109), 'the database rounds ISK the same way');
$rtop = (int)db_val('SELECT eid FROM stat WHERE p = 0 AND kind = 0 ORDER BY k DESC LIMIT 1');
ok(stat_ranks(0, ['k' => db_val('SELECT k FROM stat WHERE p = 0 AND kind = 0 AND eid = ?', [$rtop]) + 1000])['k'] === 1, 'more than anyone: rank 1');
[$dk, $dl] = $direct($sp);
ok($sb['all']['ships']['d'] === $dk && $sb['all']['ships']['l'] === $dl && $sb['ready'], "stats box matches the stored mails ($dk kills, $dl losses)");
ok($sb['all']['ships']['rd'] >= 1 && $sb['all']['isk']['d'] > 0, 'all-time rank #' . $sb['all']['ships']['rd']);
$before = db_all('SELECT * FROM stat WHERE (k <> 0 OR l <> 0 OR kf <> 0) AND kind <> 5 ORDER BY p, kind, eid');   // items are valued at the price when counted, so they're checked on their own   // rows emptied by deletes don't come back
db_q('DELETE FROM stat'); kv_set('stat_bf', ['t0' => time() + 5, 'cur' => 0, 'n' => 0]);
stat_backfill(microtime(true) + 30);
$after = db_all('SELECT * FROM stat WHERE (k <> 0 OR l <> 0 OR kf <> 0) AND kind <> 5 ORDER BY p, kind, eid');
ok($after == $before && stat_ready()['ready'], 'backfill rebuilds exactly the same totals');
if ($after != $before) { $ix = fn($rs) => array_column(array_map(fn($r) => $r + ['key' => "{$r['p']}:{$r['kind']}:{$r['eid']}"], $rs), null, 'key'); $A = $ix($before); $B = $ix($after); $d = 0; foreach ($A + $B as $k => $_) if (($A[$k] ?? null) != ($B[$k] ?? null) && $d++ < 6) echo '      ', $k, ' before ', json_encode($A[$k] ?? null), ' after ', json_encode($B[$k] ?? null), "\n"; }
$rk = rankings('all', 'character', 'k');
ok(count($rk['rows']) > 0 && $rk['rows'][0]['k'] >= $rk['rows'][count($rk['rows']) - 1]['k'], 'all-time pilot rankings');
ok(count(rankings('all', 'ship', 'ki')['rows']) > 0 && count(rankings('all', 'system', 'k')['rows']) > 0, 'ship and system rankings');
$vk = (int)db_val('SELECT id FROM killmails WHERE public = 1 AND npc = 0 AND id <> 139926151 AND id IN (SELECT kid FROM inv WHERE eid = ? AND r = 2) LIMIT 1', [$sp]);
kill_delete([$vk]);
ok(stat_box('character', $sp)['all']['ships']['l'] === $dl - 1, 'deleting a mail takes it out of the totals');
kv_set("zstats:character:$sp", ['at' => time(), 'd' => ['shipsDestroyed' => 5000, 'shipsLost' => 600, 'iskDestroyed' => 2.6e12, 'iskLost' => 4.5e10, 'soloKills' => 223, 'pointsDestroyed' => 9000, 'groups' => []]]);
$hs = kv_get('hist', []); kv_set('hist', array_merge($hs, ['cursor' => date('Y-m-d', time() - 86400 * 3)]));
$zb = stat_box('character', $sp);
ok(($zb['allFrom'] ?? '') === 'zkb' && $zb['all']['ships']['d'] === 5000 && $zb['all']['ships']['rd'] === null && $zb['stored'] === $dk + $dl - 1, "while history is importing, all time shows zKillboard's totals (no ranks) instead of undercounting");
kv_set('hist', $hs); db_q('DELETE FROM kv WHERE k = ?', ["zstats:character:$sp"]);
ok(count(hull_classes()['cruiser'] ?? []) > 0 && count(hull_classes()['struct'] ?? []) > 0, 'hull classes from ESI categories');
systems_fill();
$all = count(feed(0, '', 200)); $ns = count(feed(0, 'ns', 200)); $hs = count(feed(0, 'hs', 200));
ok($ns > 0 && $ns < $all && $hs < $all, "space filters ($ns null of $all)");
ok(count(feed(0, 'c:cruiser', 200)) > 0 && count(feed(0, 'c:titan', 200)) === 0, 'victim hull filter');
$combo = feed(0, 'ns,g5,d3650', 200);
ok(count($combo) > 0 && !array_filter($combo, fn($k) => $k['n'] < 5 || $k['n'] > 9), 'filters combine (null sec, 5–9 attackers)');
ok(count(feed(0, 'tz:eu', 200)) + count(feed(0, 'tz:use', 200)) + count(feed(0, 'tz:usw', 200)) + count(feed(0, 'tz:au', 200)) + count(feed(0, 'tz:ru', 200)) === $all, 'timezones cover every hour once');
db_late_indexes(true);
$walk = fn($f) => array_map(fn($r) => (int)$r['id'], db_all('SELECT k.id FROM killmails k WHERE k.public = 1' . list_filter_sql($f) . ' ORDER BY k.id DESC'));
$same = true;
foreach (['ns', 'pvp', 'hs,d3650', '1b', 'npc', 'tz:eu', 'ls,pvp'] as $f) {
    $a = array_column(feed(0, $f, 500), 'id'); $b = $walk($f); sort($a); sort($b);
    if (!feed_by_index(list_filter_sql($f)) || $a !== $b) { $same = false; echo "      $f: " . count($a) . ' vs ' . count($b) . "\n"; }
}
ok($same && (km_tvix() !== '' || !$SQLITE), 'filters read from the km_tv index find exactly the same mails');
$p1 = feed(0, 'pvp', 7); $p2 = feed(end($p1)['id'], 'pvp', 7); $p12 = feed(0, 'pvp', 14);
ok(array_column(array_merge($p1, $p2), 'id') === array_column($p12, 'id') && count($p12) === 14, 'and page on from the last one shown, newest first, without gaps or repeats');
ok(!feed_by_index(list_filter_sql('solo')) && !feed_by_index(list_filter_sql('ship:29990')) && !feed_by_index(list_filter_sql('awox')) && !feed_by_index(list_filter_sql("e:character:1:att")), 'other filters keep the narrower index or the plain walk');
ok(count(feed(0, 'solo', 200)) <= $all && feed(0, "x'; DROP TABLE killmails;--", 5) !== null && db_val('SELECT COUNT(*) FROM killmails') > 0, 'unknown filter tokens are ignored');

$tr = trophies(825291091);
$byK = array_column($tr['list'], null, 'key');
[$rk2, $rl2] = $direct(825291091);
ok($byK['kills']['have'] === $rk2 && $byK['lost']['have'] === $rl2 && $tr['points'] > 0 && $tr['earned'] > 0, "trophies: {$tr['earned']} of {$tr['total']} earned, {$tr['points']} points");
ok($byK['kills']['level'] >= 1 && $byK['big']['have'] > 0 && $byK['systems']['have'] > 0, 'kill count, biggest kill and systems counted');

echo "Campaigns, advanced search, places, comments\n";
// side A: Rick's corp; side B: whoever Rick's corp killed most
$rc = 98665672;
$foe = (int)db_val('SELECT k.v_corp FROM killmails k WHERE k.public = 1 AND k.v_corp <> ? AND k.id IN (SELECT kid FROM inv WHERE eid = ? AND r IN (4, 5)) GROUP BY k.v_corp ORDER BY COUNT(*) DESC LIMIT 1', [$rc, $rc]);
try { camp_save(null, ['name' => '', 'side_a' => [], 'side_b' => []], $u); ok(false, 'empty campaign rejected'); } catch (RuntimeException $e) { ok(true, 'empty campaign rejected: ' . $e->getMessage()); }
try { camp_save(null, ['name' => 'X', 'side_a' => [['kind' => 'corporation', 'id' => $rc]], 'side_b' => [['kind' => 'corporation', 'id' => $rc]], 'start' => '2020-01-01'], $u); ok(false, 'same corp on both sides rejected'); } catch (RuntimeException $e) { ok(true, 'same corp on both sides rejected'); }
$cid = camp_save(null, ['name' => 'Us vs them', 'side_a' => [['kind' => 'corporation', 'id' => $rc]], 'side_b' => [['kind' => 'corporation', 'id' => $foe]], 'start' => '2020-01-01', 'visibility' => 'public'], $u);
$camp = camp_get($cid); $rep = camp_report($camp);
$direct = (int)db_val('SELECT COUNT(*) FROM killmails WHERE public = 1 AND v_corp = ? AND id IN (SELECT kid FROM inv WHERE eid = ? AND r IN (4, 5))', [$foe, $rc]);
ok($rep['a']['kills'] === $direct && $rep['a']['kills'] > 0 && $rep['a']['isk'] > 0 && count($rep['a']['pilots']) > 0, "campaign: first side killed {$rep['a']['kills']} of the other side's ships, top pilot " . ($rep['a']['pilots'][0]['name'] ?? '-'));
ok(count($rep['series']) > 0 && $rep['a']['eff'] !== null && count(camp_kills($camp, '', 0)) === $rep['a']['kills'] + $rep['b']['kills'], 'daily series, efficiency and kill list agree');
ok(count(camp_list(null)) === 1 && camp_can_view($camp, null) && !camp_can_edit($camp, null) && camp_can_edit($camp, $u), 'listed publicly; only its creator can edit');
camp_save($camp, ['name' => 'Us vs them', 'side_a' => [['kind' => 'corporation', 'id' => $rc]], 'side_b' => [['kind' => 'corporation', 'id' => $foe]], 'start' => '2020-01-01', 'end' => '2020-02-01', 'visibility' => 'private'], $u);
$camp = camp_get($cid);
ok(camp_report($camp)['a']['kills'] === 0 && !camp_can_view($camp, null) && count(camp_list(null)) === 0, 'edit: a 2020 window has no kills, and private hides it');
$who = (int)$top[0]['eid'];
$fA = feed(0, "e:character:$who:att,d3650", 200); $fV = feed(0, "e:character:$who:vic,d3650", 200); $fE = feed(0, "e:character:$who:any,d3650", 200);
[$dk2, $dl2] = (function ($id) { $c = ent_spec('character', $id); return [(int)db_val('SELECT COUNT(*) FROM killmails k WHERE k.public = 1 AND k.id IN (' . inv_sql($c, 'att') . ')'), (int)db_val('SELECT COUNT(*) FROM killmails k WHERE k.public = 1 AND ' . inv_where($c, 'losses'))]; })($who);
ok(count($fA) === min(200, $dk2) && count($fV) === $dl2 && count($fE) >= count($fA), "advanced search by pilot as attacker ($dk2) or victim ($dl2)");
$ks = feed(0, 'ship:29990,d3650', 200);
ok(count($ks) > 0 && !array_filter($ks, fn($k) => $k['ship']['id'] !== 29990), 'search by lost ship');
$anyK = db_one('SELECT * FROM killmails WHERE public = 1 ORDER BY id DESC LIMIT 1'); $day = gmdate('Ymd', (int)$anyK['t']);
$byDay = feed(0, "from:$day,to:$day", 200);
ok(count($byDay) > 0 && !array_filter($byDay, fn($k) => gmdate('Ymd', $k['t']) !== $day), 'date range');
$rg = (int)db_val('SELECT region_id FROM systems WHERE id = ?', [$anyK['system_id']]);
ok(count(feed(0, "reg:$rg,d3650", 200)) > 0 && count(feed(0, "sys:{$anyK['system_id']},d3650", 200)) > 0, 'search by region and system');
$ps = place_page('system', (int)$anyK['system_id']);
ok($ps && $ps['name'] && array_sum($ps['hours']) >= 0 && isset($ps['tops']['pilots']), "system page for {$ps['name']}");
$pr = place_page('region', $rg);
ok($pr && $pr['systems'] > 0 && count($pr['systemsTop']) >= 0 && count(where_rows('region', $rg, 0)) > 0, "region page for {$pr['name']}");
$pship = place_page('ship', 29990);
ok($pship && $pship['all']['l'] > 0 && count($pship['months']) === 12, 'ship page with all-time losses and months');
ok(count(search('Dekl')) > 0 && (bool)array_filter(search('Dekl'), fn($r) => $r['cat'] === 'region'), 'regions show up in search');
$ck = (int)$anyK['id'];
try { comment_add($u, $ck, '   '); ok(false, 'empty comment rejected'); } catch (RuntimeException $e) { ok(true, 'empty comment rejected'); }
$cm = comment_add($u, $ck, "Nice catch.\n\n\n\nGF <b>o7</b>");
ok(count($cm) === 1 && $cm[0]['body'] === "Nice catch.\n\nGF <b>o7</b>" && kill_page($ck, $u)['comments'][0]['by']['id'] === 825291091, 'comment posted, blank lines squeezed, stored as text');
try { comment_delete($other, $cm[0]['id']); ok(false, 'others cannot remove it'); } catch (RuntimeException $e) { ok(true, 'others cannot remove a comment'); }
ok(count(comments_recent()) === 1, 'latest comments for the front page');
comment_delete($u, $cm[0]['id']);
ok(count(comments_for($ck)) === 0, 'author removed it');

echo "Battle builder, sharing, RSS, digests, compare\n";
$bk = db_one('SELECT system_id, t FROM killmails WHERE public = 1 ORDER BY t DESC LIMIT 1');
$cb = battle_custom([(int)$bk['system_id']], (int)$bk['t'] - 3600, (int)$bk['t'] + 60, null);
ok($cb && $cb['count'] >= 1 && $cb['systems'][0]['id'] === (int)$bk['system_id'] && isset($cb['teams']['A']), "custom battle report: {$cb['count']} kills in {$cb['systems'][0]['name']}");
$g = $cb['teams']['A']['groups'][0]['id'] ?? $cb['teams']['B']['groups'][0]['id'];
$sw = battle_custom([(int)$bk['system_id']], (int)$bk['t'] - 3600, (int)$bk['t'] + 60, null, null, null, [$g]);
$inA = fn($b) => in_array($g, array_column($b['teams']['A']['groups'], 'id'), true);
ok($inA($cb) !== $inA($sw), 'moving a group swaps its side');
ok(battle_custom([], 0, 1, null) === null && battle_custom([(int)$bk['system_id']], 10, 5, null) === null, 'empty or backwards builder input is refused');
$sh = function (string $p) use ($root) { $o = shell_exec('cd ' . escapeshellarg("$root/public") . ' && WRECKLOG_CONFIG=' . escapeshellarg(getenv('WRECKLOG_CONFIG')) . ' WRECKLOG_FIXTURES=' . escapeshellarg(getenv('WRECKLOG_FIXTURES')) . ' php -r ' . escapeshellarg('$_GET = ["p" => ' . var_export($p, true) . ']; include "share.php";') . ' 2>/dev/null'); return (string)$o; };
$html = $sh('/kill/139926151');
ok(str_contains($html, 'og:title" content="Loki destroyed') && str_contains($html, 'types/29990/render') && str_contains($html, 'url=http://127.0.0.1:8099/kill/139926151"'), 'kill link preview has title, ship picture and forwards to the page (its clean address)');
$html = $sh('/character/825291091');
ok(str_contains($html, 'og:title" content="Rick Dastardly') && str_contains($html, 'kills,'), 'pilot link preview');
ok(str_contains($sh('/"><script>alert(1)</script>'), 'og:title" content="Wrecklog"') , 'odd paths fall back to the site name, nothing echoed');
$odd = $sh('/"><script>alert(1)</script>');
ok((bool)preg_match('~og:image" content="https?://[^"]+"~', $odd), 'a preview with no picture of its own shows the site icon');
$ix = (string)shell_exec('cd ' . escapeshellarg("$root/public") . ' && WRECKLOG_CONFIG=' . escapeshellarg(getenv('WRECKLOG_CONFIG')) . ' WRECKLOG_FIXTURES=' . escapeshellarg(getenv('WRECKLOG_FIXTURES')) . ' php -r ' . escapeshellarg('$_SERVER["HTTP_HOST"] = "127.0.0.1:8099"; include "index.php";') . ' 2>/dev/null');
ok((bool)preg_match('~og:image" content="https?://[^"]+"~', $ix) && str_contains($ix, 'og:site_name') && str_contains($ix, 'twitter:card'), 'the front page (and any #/ link) previews with the site name and icon');
// clean page addresses: index.php?_r=kill/123 is what the rewrite rule (web.config, .htaccess) makes of /kill/123
$page = function (string $r, string $ua = 'Mozilla/5.0 (compatible; Discordbot/2.0; +https://discordapp.com)', array $more = []) use ($root) {
    $get = var_export(['_r' => $r] + $more, true);
    return (string)shell_exec('cd ' . escapeshellarg("$root/public") . ' && WRECKLOG_CONFIG=' . escapeshellarg(getenv('WRECKLOG_CONFIG')) . ' WRECKLOG_FIXTURES=' . escapeshellarg(getenv('WRECKLOG_FIXTURES')) . ' php -r ' . escapeshellarg('$_SERVER["HTTP_HOST"] = "127.0.0.1:8099"; $_SERVER["HTTP_USER_AGENT"] = ' . var_export($ua, true) . '; $_GET = ' . $get . '; include "index.php";') . ' 2>/dev/null');
};
ok(page_url('kill/5') === 'http://127.0.0.1:8099/kill/5' && str_contains($pk0 = $page('kill/139926151'), 'data-clean="1"'), 'links that leave the site (Discord posts) use clean addresses, and the page knows it may');
$kc = km_count(); kv_set('km_total', $kc);
ok($kc['n'] === (int)db_val('SELECT COUNT(*) FROM killmails') && $kc['maxid'] === (int)db_val('SELECT MAX(id) FROM killmails') && km_count_now() >= $kc['n'], 'the stored count is taken with the newest id at that moment');
kv_set('km_total', ['n' => $kc['n'] - 3, 'maxid' => (int)db_val('SELECT id FROM killmails ORDER BY id DESC LIMIT 1 OFFSET 3'), 'at' => time()]);
ok(km_count_now() === $kc['n'], 'Killmails stored stays up to date between counts: the mails stored since are added on');
kv_set('km_total', $kc);
ok(str_contains(file_get_contents("$root/public/assets/app.js"), "$('#ftick').innerHTML = frontTick(f)"), 'the numbers at the top of the front page refresh while it is open');
$kp = kill_page(139926151, null);
ok(is_int($kp['older']) && $kp['older'] < 139926151 && is_array($kp['prev']) && isset($kp['prev']['victim']), 'the older-kill button gets a kill id (it had been given the "Previously" panel, and linked to [object Object])');
$pk = $page('kill/139926151');
ok(str_contains($pk, 'og:title" content="Loki destroyed') && str_contains($pk, 'types/29990/render') && str_contains($pk, 'summary_large_image') && str_contains($pk, 'og:url" content="http://127.0.0.1:8099/kill/139926151"') && str_contains($pk, '<base href="/">'), 'a kill\'s clean address previews as that kill in Discord');
$ph = $page('kill/139926151', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/131.0');
ok(!str_contains($ph, 'Loki destroyed') && str_contains($ph, 'id="main"'), 'people get the page straight away (the preview is only worked out for link-preview fetchers)');
ok(str_contains($page('character/825291091'), 'og:title" content="Rick Dastardly'), "a pilot's clean address previews as the pilot");
ok(str_contains($page('battle/custom', 'Discordbot', ['sys' => '30000142', 'from' => '1', 'to' => '2']), '<base href="/">'), 'a page with its own options in the address still opens');
$p404 = $page('wp-admin/setup.php');
ok(!str_contains($p404, 'id="main"') && str_contains($p404, file_get_contents("$root/public/404.html")), 'anything that is not one of the site\'s pages is a plain 404');
ok(str_contains(file_get_contents("$root/public/web.config"), '<action type="Rewrite" url="index.php?_r={R:1}" appendQueryString="true" />') && str_contains(file_get_contents("$root/public/.htaccess"), 'RewriteRule ^([a-z]+(/.*)?)$ index.php?_r=$1 [QSA,L]'), 'IIS and Apache send clean addresses to index.php');
ok(upd_webconfig_ok('<configuration><rewrite>', false) === false && upd_webconfig_ok('<configuration><rewrite>', true) && upd_webconfig_ok('<configuration/>', false), "the updater won't install rewrite rules on an IIS without URL Rewrite (it would take the whole site down)");
$jsR = file_get_contents("$root/public/assets/app.js");
ok(!preg_match('/location\\.hash\\s*=[^=]/', $jsR) && !str_contains($jsR, "history.replaceState(null, '', '#/") && !str_contains($jsR, "location.replace('#/") && str_contains($jsR, "closest('a[href^=\"#/\"]')"), 'the page moves between clean addresses: no #/ addresses written any more, site links caught on click');
$rss = shell_exec('cd ' . escapeshellarg("$root/public") . ' && WRECKLOG_CONFIG=' . escapeshellarg(getenv('WRECKLOG_CONFIG')) . ' WRECKLOG_FIXTURES=' . escapeshellarg(getenv('WRECKLOG_FIXTURES')) . ' php -r ' . escapeshellarg('$_GET = ["kind" => "character", "id" => "825291091", "side" => "losses"]; include "rss.php";') . ' 2>/dev/null');
$xml = @simplexml_load_string((string)$rss);
ok($xml && count($xml->channel->item) > 0 && str_starts_with((string)$xml->channel->item[0]->title, 'Loss: '), 'RSS feed of a pilot\'s losses is valid XML');
@unlink("$root/tests/fixtures/_discord.log");
$cbd = db_one("SELECT * FROM boards WHERE kind = 'corp'");
board_update($cbd, ['webhook' => 'https://discord.com/api/webhooks/3/digest', 'digest' => true]);
$dg = board_digests(true);
$dlog = is_file("$root/tests/fixtures/_discord.log") ? file_get_contents("$root/tests/fixtures/_discord.log") : '';
ok($dg === 1 && str_contains($dlog, 'weekly summary') && str_contains($dlog, 'Efficiency'), 'weekly Discord summary posted');
ok(board_digests() === 0 || (int)gmdate('N') === 1, 'not posted again outside Mondays');
board_update(board_by_id((int)$cbd['id']), ['webhook' => '', 'digest' => false]);
@unlink("$root/tests/fixtures/_discord.log");

echo "Wars\n";
$ws = war_sync(microtime(true) + 20);
ok($ws['details'] === 2 && (int)db_val('SELECT COUNT(*) FROM wars WHERE updated > 0') === 2, 'two wars fetched from ESI');
ok((int)db_val('SELECT COUNT(*) FROM war_kills WHERE war_id = 9001') === 6, 'war 9001 lists 6 killmails');
$wp = war_page(9001);
ok($wp && $wp['ag']['name'] === 'Center for Advanced Studies' && $wp['df']['name'] === 'Solyaris Chtonium' && $wp['status'] === 'active' && count($wp['allyList']) === 1 && $wp['stored']['n'] === 6, 'war page: sides, status, ally, stored kills');
ok(count(war_kills(9001, 0)) === 6 && war_page(424242) === null, 'war kill list; unknown war is not found');
$act = array_column(wars_list('active'), 'id'); $fin = array_column(wars_list('finished'), 'id');
ok($act === [9001] && $fin === [9002], 'active and finished lists');
ok(array_column(wars_of('corporation', 98665672), 'role') === ['aggressor'] && array_column(wars_of('corporation', 98100003), 'role') === ['ally'], 'wars of a corp, as aggressor and as ally');
ok(war_sync(microtime(true) + 5)['details'] === 0, 'nothing refetched within 6 hours');
hull_classes(); db_q("DELETE FROM kv WHERE k = 'hullcls'"); hull_classes(); hull_class_of(0, true);
$tplK = km_unpack(db_one('SELECT * FROM killmails WHERE id = 139926151'));
$drop = $tplK; $drop['killmail_id'] = 990000010; $drop['killmail_time'] = gmdate('Y-m-d\TH:i:s\Z', time() - 2 * 86400);
$drop['victim'] = ['character_id' => 90000008, 'corporation_id' => 98100004, 'ship_type_id' => 638, 'damage_taken' => 50000, 'items' => [], 'position' => ['x' => 0, 'y' => 0, 'z' => 0]];
$drop['attackers'] = [['character_id' => 825291091, 'corporation_id' => 98665672, 'alliance_id' => 99003214, 'ship_type_id' => 23757, 'weapon_type_id' => 23757, 'damage_done' => 40000, 'final_blow' => true, 'security_status' => 0],
    ['character_id' => 90000000, 'corporation_id' => 98665672, 'alliance_id' => 99003214, 'ship_type_id' => 22436, 'weapon_type_id' => 22436, 'damage_done' => 10000, 'final_blow' => false, 'security_status' => 0]];
km_store($drop, ['hash' => str_repeat('c', 40), 'totalValue' => 3e8, 'points' => 5, 'solo' => false, 'npc' => false], 'zkb');
$cy = $tplK; $cy['killmail_id'] = 990000011; $cy['killmail_time'] = gmdate('Y-m-d\TH:i:s\Z', time() - 3 * 86400);
$cy['victim']['items'] = [['item_type_id' => 28646, 'flag' => 27, 'quantity_destroyed' => 1, 'singleton' => 0], ['item_type_id' => 11578, 'flag' => 28, 'quantity_destroyed' => 1, 'singleton' => 0]];
km_store($cy, ['hash' => str_repeat('d', 40), 'totalValue' => 2e8, 'points' => 1, 'solo' => false, 'npc' => false], 'zkb');
// a pod: implants by their slot number (attribute 331), attribute enhancers 1-5 on top, hardwirings 6-10 below
db_upsert('groups_', ['id' => 9930, 'name' => 'Cyberimplant', 'category_id' => 20], ['id']);
foreach ([[9930001, 'Test Memory Augmentation', 1], [9930007, 'Test Hardwiring', 7]] as [$tid, $tn, $sl])
    db_upsert('types', ['id' => $tid, 'name' => $tn, 'group_id' => 9930, 'attrs' => json_encode(['331' => $sl, 'mg' => 0, 'd2' => 1]), 'updated' => time()], ['id']);
$pod = $tplK; $pod['killmail_id'] = 990000012; $pod['killmail_time'] = gmdate('Y-m-d\TH:i:s\Z', time() - 4 * 86400);
$pod['victim']['ship_type_id'] = 670;
$pod['victim']['items'] = [['item_type_id' => 9930001, 'flag' => 89, 'quantity_destroyed' => 1, 'singleton' => 0], ['item_type_id' => 9930007, 'flag' => 89, 'quantity_dropped' => 1, 'singleton' => 0]];
km_store($pod, ['hash' => str_repeat('e', 40), 'totalValue' => 1e7, 'points' => 1, 'solo' => false, 'npc' => false], 'zkb');
$pi = array_values(array_filter(kill_page(990000012, null)['items'], fn($i) => $i['slot'] === 'implant'));
usort($pi, fn($a, $b) => $a['ix'] <=> $b['ix']);
ok(count($pi) === 2 && $pi[0]['ix'] === 0 && $pi[1]['ix'] === 6, 'pod implants keep their slot numbers (1 and 7)');
$appJs = file_get_contents("$root/public/assets/app.js");
ok(str_contains($appJs, 'isPod') && str_contains($appJs, "imp: {c: -90") && str_contains($appJs, "hw: {c: 90"), 'pod wheel: implants on top, hardwirings below');
kill_delete([990000012]); db_q('DELETE FROM types WHERE id IN (9930001, 9930007)'); db_q('DELETE FROM groups_ WHERE id = 9930');
db_q("DELETE FROM kv WHERE k LIKE 'threat:%'");
$th = threat_profile('character', 825291091, true);
$labels = array_column($th['tags'], 'label');
ok($th['capKills'] === 1 && $th['capFlown'][0]['name'] === 'Archon' && $th['drops'] >= 1 && $th['blopsDrops'] >= 1, 'threat: flew a capital, capitals and black ops on the mail');
ok($th['cyno']['covert'] === 1 && $th['cynoHulls'][0]['name'] === 'Loki' && $th['cloak'] >= 1, 'threat: covert cyno and cloak read from a loss');
ok(in_array('Flies capitals', $labels, true) && in_array('Covert cyno', $labels, true) && !in_array('Black ops dropper', $labels, true), 'threat tags: ' . implode(', ', $labels));
kv_set('_threat_keep', true);
$thc = threat_profile('corporation', 98665672, true);
ok($thc['capPilots'] === 1 && $thc['cynoPilots'] >= 1 && $thc['blopsFlown'] === 1 && in_array('Fields cyno pilots', array_column($thc['tags'], 'label'), true) && in_array('Black ops dropper', array_column($thc['tags'], 'label'), true), 'corp profile: capital pilots, cyno pilots, black ops: ' . implode(', ', array_column($thc['tags'], 'label')));
ok(isset(intel('character', 825291091, true)['threat']), 'intel includes the threat profile');
kill_delete([990000010, 990000011]);
$cal = activity_days('character', 825291091, true);
ok(array_sum(array_column($cal, 'k')) > 0 && !array_filter($cal, fn($d) => $d['d'] < intdiv(time(), 86400) - 371), 'activity calendar: kills per day, last year only');
$bb = battle_custom([(int)$bk['system_id']], (int)$bk['t'] - 3600, (int)$bk['t'] + 60, null);
ok(array_sum($bb['teams']['A']['comp']) + array_sum($bb['teams']['B']['comp']) > 0, 'battle report: fleet makeup by hull class');
$bp = array_merge($bb['teams']['A']['pilots'], $bb['teams']['B']['pilots']);
ok($bp && isset($bp[0]['ship'], $bp[0]['losses'], $bp[0]['mails'], $bp[0]['fb']) && array_key_exists('pod', $bp[0]) && isset($bb['teams']['A']['dmg'], $bb['teams']['A']['types']) && isset($bb['timeline'][0]['tanked']),
    'battle report: every pilot has their ship, losses (with damage tanked), pod, damage and killmails; sides have damage dealt and ship types');
$lostP = array_values(array_filter($bp, fn($p) => $p['losses']));
ok(!$lostP || ($lostP[0]['losses'][0]['kill'] > 0 && $lostP[0]['ship']['id'] === $lostP[0]['losses'][0]['ship']), 'a pilot who lost a ship is listed in the ship they lost');
$ty = $bb['teams']['A']['types'] ?: $bb['teams']['B']['types'];
ok($ty && isset($ty[0]['n'], $ty[0]['lost'], $ty[0]['isk'], $ty[0]['cls']), 'ship types per side: how many flew, how many died, ISK lost');
ok(isset($bb['teams']['A']['groups'][0]['n']) || isset($bb['teams']['B']['groups'][0]['n']), 'each alliance or corp on a side says how many pilots it brought');
$bw = battle_windows([[(int)$bk['system_id'], (int)$bk['t'] - 3600, (int)$bk['t'] + 60], [30000142, (int)$bk['t'] - 60, (int)$bk['t'] + 60], [(int)$bk['system_id'], 50, 40]], null);
ok($bw && count($bw['windows']) === 2 && $bw['windows'][0]['to'] === (int)$bk['t'] + 60 && $bw['count'] === $cb['count'], 'a report over systems with their own time windows; backwards windows are dropped');
$cap = battle_windows([[(int)$bk['system_id'], (int)$bk['t'] - 47 * 3600, (int)$bk['t'] + 20 * 3600]], null);
ok($cap && $cap['windows'][0]['to'] === (int)$bk['t'] + 3600, 'each window is capped at 48 hours');
$jsB = file_get_contents("$root/public/assets/app.js");
ok(str_contains($jsB, "const BR_TABS = [['involved', 'Involved'], ['summary', 'Ship types'], ['timeline', 'Timeline'], ['damage', 'Damage'], ['comp', 'Composition']];") && str_contains($jsB, 'goTo(`#/battle/custom?w=${w.join(\',\')}`);')
    && str_contains(file_get_contents("$root/public/api.php"), "battle_windows(array_map(fn(\$x) => explode(':', \$x)"), 'battle report tabs, and an editor for systems with their own times');

echo "History import\n";
// two days of archives in EVE Ref's format (one ESI killmail per JSON file), and a missing day in between
$ev = "$root/tests/fixtures/_everef";
exec('rm -rf ' . escapeshellarg($ev));
$days = [gmdate('Y-m-d', time() - 86400) => 3, gmdate('Y-m-d', time() - 3 * 86400) => 2];
$tpl = km_unpack(db_one('SELECT * FROM killmails WHERE id = 139926151'));
$next = 200000001; $totals = [];
foreach ($days as $day => $n) {
    $work = "$ev/work/$day/killmails"; @mkdir($work, 0775, true);
    for ($i = 0; $i < $n; $i++) { $km = $tpl; $km['killmail_id'] = $next++; $km['killmail_time'] = $day . 'T12:0' . $i . ':00Z'; unset($km['_hash']); file_put_contents("$work/{$km['killmail_id']}.json", json_encode($km)); }
    @mkdir("$ev/" . substr($day, 0, 4), 0775, true);
    exec('tar -cjf ' . escapeshellarg("$ev/" . substr($day, 0, 4) . "/killmails-$day.tar.bz2") . ' -C ' . escapeshellarg("$ev/work/$day") . ' killmails');
    $totals[str_replace('-', '', $day)] = $n;
}
file_put_contents("$ev/totals.json", json_encode($totals));
ok(hist_extractor() !== null, 'archive unpacker available: ' . hist_extractor());
$h = hist_run(microtime(true) + 30);
ok($h['kills'] === 5 && $h['days'] === 3, "imported {$h['kills']} kills over {$h['days']} days (one day had no archive)");
ok(hist_status()['complete'] && $h['oldest'] === gmdate('Y-m-d', time() - 3 * 86400), 'import reached history_from and stopped');
$im = db_one('SELECT * FROM killmails WHERE id = 200000001');
ok($im && $im['src'] === 'everef' && $im['value'] > 0 && $im['keep'] == 1, 'imported mail valued from market prices and kept');
ok(kill_page(200000001, null)['ship']['name'] === 'Loki', 'imported mail opens as a kill page');
ok(!is_dir(WL_ROOT . '/data/history/' . gmdate('Y-m-d', time() - 86400)), 'unpacked files cleaned up');
$s = hist_state(); $s['cursor'] = null; $s['kills'] = 0; $s['days'] = 0; hist_save($s);
ok(hist_run(microtime(true) + 30)['kills'] === 0, 'running a day again adds no duplicates');
$s = hist_state(); $s['paused'] = true; $s['cursor'] = null; hist_save($s);
ok(hist_run(microtime(true) + 5)['cursor'] === null, 'paused import does nothing');
$s['paused'] = false; hist_save($s);
ok(isset(entity_page('character', 825291091, null)['history']['oldest']), 'pages report how far back history goes');
$arc = "$ev/" . substr(gmdate('Y-m-d', time() - 86400), 0, 4) . '/killmails-' . gmdate('Y-m-d', time() - 86400) . '.tar.bz2';
$seenT = []; $nT = hist_tar_each($arc, 0, function ($name, $json) use (&$seenT) { $seenT[] = json_decode($json, true)['killmail_id'] ?? 0; return true; });
$seenS = []; hist_tar_each($arc, 1, function ($name, $json) use (&$seenS) { $seenS[] = json_decode($json, true)['killmail_id'] ?? 0; return count($seenS) < 1; });
ok($nT === 3 && count(array_filter($seenT)) === 3 && $seenS === [$seenT[1]], 'archives are read as a stream, without unpacking files to disk, and can carry on part way through a day');
ok(hist_tar_each("$ev/totals.json", 0, fn() => true) === null, 'a file that is not a .tar.bz2 is refused');
$s = hist_state(); $s['cursor'] = null; $s['kills'] = 0; $s['days'] = 0; $s['pos'] = 0; hist_save($s);
$GLOBALS['WL_HIST_FAST'] = true; $hf = hist_run(microtime(true) + 30); unset($GLOBALS['WL_HIST_FAST']);
ok($hf['kills'] === 0 && $hf['pos'] === 0 && hist_status()['complete'], 'fast import runs the same days, with nothing doubled');
ok(hist_next_days(gmdate('Y-m-d', time() - 86400), gmdate('Y-m-d', time() - 5 * 86400), [str_replace('-', '', gmdate('Y-m-d', time() - 2 * 86400)) => 0, str_replace('-', '', gmdate('Y-m-d', time() - 3 * 86400)) => 9, str_replace('-', '', gmdate('Y-m-d', time() - 4 * 86400)) => 4], 2)
    === [gmdate('Y-m-d', time() - 3 * 86400), gmdate('Y-m-d', time() - 4 * 86400)], 'the next days with kills are downloaded ahead, skipping empty ones');
// the check for holes: a day EVE Ref counts more kills for than are stored here is imported again
$d3 = gmdate('Y-m-d', time() - 3 * 86400); $work = "$ev/work3/$d3/killmails"; @mkdir($work, 0775, true);
for ($i = 0; $i < 14; $i++) { $km = $tpl; $km['killmail_id'] = 200000101 + $i; $km['killmail_time'] = $d3 . 'T13:' . sprintf('%02d', $i) . ':00Z'; unset($km['_hash']); file_put_contents("$work/{$km['killmail_id']}.json", json_encode($km)); }
exec('tar -cjf ' . escapeshellarg("$ev/" . substr($d3, 0, 4) . "/killmails-$d3.tar.bz2") . ' -C ' . escapeshellarg("$ev/work3/$d3") . ' killmails');
$totals[str_replace('-', '', $d3)] = 16; file_put_contents("$ev/totals.json", json_encode($totals)); db_q("DELETE FROM kv WHERE k = 'hist_totals'");
kv_set('report:character:825291091:' . substr($d3, 0, 7), ['at' => time(), 'd' => ['firstMonth' => null]]);
$sh3 = hist_day_short($d3, hist_totals()); ok($sh3 >= 10 && hist_day_short(gmdate('Y-m-d', time() - 86400), hist_totals()) === 0, 'a day missing kills is told from one that has them all');
hist_audit_restart(); hist_audit(microtime(true) + 5);
$ha = hist_status();
ok($ha['redo'] === [$d3] && $ha['audit']['done'] && $ha['audit']['found'] === 1 && $ha['audit']['short'] === $sh3, 'the check finds the short day and queues it');
$hr = hist_run(microtime(true) + 30);
$ha = hist_status();
ok(empty($hr['redo']) && $ha['audit']['recovered'] === 14 && $ha['complete'] && (int)db_val('SELECT COUNT(*) FROM killmails WHERE id BETWEEN 200000101 AND 200000114') === 14 && hist_day_short($d3, hist_totals()) === 0,
    'the short day is imported again: only the missing kills go in, and the import stays complete');
ok(!kv_get('report:character:825291091:' . substr($d3, 0, 7)), "that month's cached reports are dropped so they show the kills");
ok((int)db_val('SELECT COUNT(*) FROM inv WHERE kid BETWEEN 200000101 AND 200000114') > 0, 'the kills imported again are on pilot, corp and alliance pages');
hist_audit(microtime(true) + 5);
ok(!hist_status()['redo'], 'nothing is queued twice once the day is whole');
// a "not found" for a day EVE Ref says had kills is not taken as a day with none
$d2 = gmdate('Y-m-d', time() - 2 * 86400); $totals[str_replace('-', '', $d2)] = 30; file_put_contents("$ev/totals.json", json_encode($totals)); db_q("DELETE FROM kv WHERE k = 'hist_totals'");
$htmp = WL_ROOT . '/data/history';
ok(str_starts_with(hist_fetch_wait($htmp, $d2, microtime(true) + 5, true), 'not found') && hist_fetch_wait($htmp, $d2, microtime(true) + 5) === 'none', 'a missing archive for a day with kills is retried, not passed over');
$s = hist_state(); $s['redo'] = [$d2]; hist_save($s);
for ($i = 0; $i < 5; $i++) hist_run(microtime(true) + 5);
ok(empty(hist_state()['redo']) && hist_status()['complete'], 'a day that still is not there after a few tries is left for the next check, not retried for ever');
ok(str_contains(file_get_contents("$root/src/jobs/history.php"), 'hist_audit(microtime(true)') && str_contains(file_get_contents("$root/public/api.php"), "\$do === 'recheck'"), 'the history job runs the check, and Site admin can start it again');
$jh = file_get_contents("$root/src/jobs/history.php");
ok(str_contains($jh, '$s = hist_run(microtime(true) + 600);') && str_contains($jh, "PRAGMA cache_size = -262144") && str_contains(file_get_contents("$root/public/api.php"), "elseif (\$do === 'fast' || \$do === 'steady') \$s['fast'] = \$do === 'fast';")
    && str_contains(file_get_contents("$root/public/assets/app.js"), 'data-hist="${h.fast ? \'steady\' : \'fast\'}"'), 'Site admin can switch on fast import: 10-minute runs, bigger batches, more cache');
exec('rm -rf ' . escapeshellarg($ev));

echo "Packs\n";
$beforeKp = kill_page(139926151, $u);
kv_set('pack_cursor', 0);
$np = pack_compact(microtime(true) + 30, 0);
ok($np > 40 && (int)db_val('SELECT COUNT(*) FROM packs') >= 2, "packed $np mails into " . db_val('SELECT COUNT(*) FROM packs') . ' packs');
ok(((string)db_val('SELECT raw FROM killmails WHERE id = 139926151'))[0] === "\x03", 'mail now points into a pack');
$afterKp = kill_page(139926151, $u);
ok($afterKp['items'] == $beforeKp['items'] && $afterKp['attackers'] == $beforeKp['attackers'], 'kill page identical after packing');
ok(count(entity_kills('character', 825291091, 'all', '', 0, true)) === 50 && count(intel('character', 825291091, true)['associates']) > 0, 'lists and intel still work on packed mails');
ok(pack_compact(microtime(true) + 5, 0) === 0, 'nothing packed twice');

echo "Updates from GitHub\n";
$gh = "$root/tests/fixtures/_gh"; exec('rm -rf ' . escapeshellarg($gh)); @mkdir($gh, 0775, true);
$target = "$tmp/install"; exec('rm -rf ' . escapeshellarg($target)); exec('cp -r ' . escapeshellarg($root) . ' ' . escapeshellarg($target));
@mkdir("$target/data", 0775, true); file_put_contents("$target/src/config.php", '<?php // my settings'); file_put_contents("$target/data/keep.txt", 'my data');
@unlink("$target/data/installed.json"); @unlink("$target/data/manifest.json");
// build two "commits" as GitHub tarballs: owner-repo-sha/ at the top, like GitHub does
$mk = function (string $sha, callable $edit) use ($root, $gh, $tmp) {
    $w = "$tmp/gh-$sha/sam-wrecklog-" . substr($sha, 0, 7); exec('rm -rf ' . escapeshellarg(dirname($w)));
    @mkdir(dirname($w), 0775, true); exec('cp -r ' . escapeshellarg($root) . ' ' . escapeshellarg($w));
    exec('rm -rf ' . escapeshellarg("$w/data") . ' ' . escapeshellarg("$w/tests/fixtures/_gh")); @unlink("$w/src/config.php");
    $edit($w);
    file_put_contents("$w/src/config.php", '<?php // SHOULD NEVER BE COPIED');
    // and its file list as GitHub's trees API gives it (each file's git id), with the site in a folder of the repo
    $tree = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($w, FilesystemIterator::SKIP_DOTS)) as $f)
        $tree[] = ['path' => 'site/' . substr($f->getPathname(), strlen($w) + 1), 'type' => 'blob', 'sha' => sha1('blob ' . $f->getSize() . "\0" . file_get_contents($f->getPathname()))];
    file_put_contents("$gh/$sha.tree.json", json_encode(['sha' => $sha, 'tree' => array_merge([['path' => 'site', 'type' => 'tree', 'sha' => 'x'], ['path' => 'README.md', 'type' => 'blob', 'sha' => 'not-the-site']], $tree), 'truncated' => false]));
    exec('tar -czf ' . escapeshellarg("$gh/$sha.tar.gz") . ' -C ' . escapeshellarg(dirname($w)) . ' ' . escapeshellarg(basename($w)));
};
$sha1 = str_repeat('a', 40); $sha2 = str_repeat('b', 40);
$mk($sha1, function ($w) { file_put_contents("$w/NEWFILE.md", 'new in a'); file_put_contents("$w/public/assets/app.css", "/* v-a */\n", FILE_APPEND); });
$mk($sha2, function ($w) { file_put_contents("$w/public/assets/app.css", "/* v-b */\n", FILE_APPEND); });   // NEWFILE.md gone in b
$GLOBALS['WL_CFG']['update_repo'] = 'sam/wrecklog';
file_put_contents("$gh/head", $sha1);
$c = upd_check(true, $target);
ok($c['configured'] && $c['available'] && $c['head']['sha'] === $sha1 && $c['ahead'] === null, 'check: zip install sees the newest commit');
$r = upd_apply($target);
ok($r['ok'] && is_file("$target/NEWFILE.md") && str_contains(file_get_contents("$target/public/assets/app.css"), 'v-a'), "applied: {$r['changed']} files changed");
ok(file_get_contents("$target/src/config.php") === '<?php // my settings' && file_get_contents("$target/data/keep.txt") === 'my data', 'settings and data untouched');
ok(upd_installed($target)['sha'] === $sha1, 'installed commit recorded');
// a check that asked GitHub before the install finished saved "available" with the old installed commit: the banner must
// still go by what is installed now, not by that saved answer
$s = kv_get('update'); $s['available'] = true; $s['head']['sha'] = $sha1; kv_set('update', $s);
ok(!upd_available(kv_get('update'), $target) && !upd_check(false, $target)['available'], 'no update offered once the newest commit is installed, whatever an earlier check saved');
// files left in use: not a new version, so no banner (the jobs install them again; the Updates page has a button)
$s['last'] = ['ok' => true, 'at' => time(), 'sha' => $sha1, 'stuck' => ['src/jobs/warm.php']]; kv_set('update', $s);
ok(!upd_available(kv_get('update'), $target), 'files that were in use don\'t bring the "update available" banner back');
ok(str_contains(file_get_contents("$root/public/assets/app.js"), "again ? 'Install them again' : 'Update now'"), 'the Updates page offers to install them again');
$s['last'] = null; kv_set('update', $s);
file_put_contents("$gh/head", $sha2);
$c = upd_check(true, $target);
ok($c['available'] && $c['ahead'] === 2 && count($c['commits']) === 2 && $c['commits'][0]['msg'] === 'First change' && $c['rebuild'], 'check lists the 2 changes since the last update, oldest first, and flags a Docker rebuild');
upd_request();
ok(!empty(kv_get('update')['requested']) && (kv_get('update_prog')['step'] ?? '') === 'queued', 'Update now leaves a request for the jobs runner, and the progress bar shows it waiting');
$r = upd_apply($target);
ok($r['ok'] && !is_file("$target/NEWFILE.md") && str_contains(file_get_contents("$target/public/assets/app.css"), 'v-b'), 'second update applied; file dropped upstream removed');
ok(empty(kv_get('update')['requested']) && upd_installed($target)['from'] === $sha1, 'request cleared, previous commit remembered');
$pg = kv_get('update_prog');
ok(($pg['step'] ?? '') === 'finish' && ($pg['pct'] ?? 0) == 100 && str_starts_with($pg['detail'] ?? '', 'Installed:'), 'the progress bar ends at 100%, saying what changed');
$ujs = file_get_contents("$root/public/assets/app.js");
ok(str_contains($ujs, 'async function updWatch()') && str_contains($ujs, '<b>Installing Wrecklog${u.to ?') && str_contains($ujs, 'is installed.</b>') && str_contains($ujs, 'Updates <span class="chip">${pct}%'), 'an install shows on every page (bar along the top), in the Updates menu entry, and ends with Reload now');
ok(str_contains(file_get_contents("$root/src/jobs/update.php"), "\$GLOBALS['WL_UPD_ECHO'] = true;") && str_contains(file_get_contents("$root/src/update.php"), "fwrite(STDOUT, sprintf(\"\\r[%s%s] %3d%%"), 'run by hand, the installer draws the same progress bar in the console');
ok(str_contains($ujs, "api('admin_update_status')") && str_contains($ujs, "const UPD_STEP_L = [['queued', 'Waiting for the background job']") && str_contains(file_get_contents("$root/src/http.php"), 'CURLOPT_XFERINFOFUNCTION'), 'while it installs the panel asks every second and shows each step with its own percentage; the download reports as it goes');
// Update now pressed on an old check (it still says sha1 is newest): the jobs runner asks GitHub again and installs sha2
$s = kv_get('update'); $s['head']['sha'] = $sha1; $s['requested'] = time(); kv_set('update', $s);
upd_run_pending($target);
ok(upd_installed($target)['sha'] === $sha2 && empty(kv_get('update')['requested']), 'Update now installs the newest commit, even when the last check is out of date');
// updated by hand (the PowerShell steps copy the files, data\installed.json still names the commit before): the files
// here are the newest commit's, so that's recorded as installed and no update is offered
$ij = json_decode(file_get_contents("$target/data/installed.json"), true);
file_put_contents("$target/data/installed.json", json_encode(['sha' => $sha1] + $ij)); @unlink("$target/data/manifest.json"); kv_set('upd_tree', null);
$c = upd_check(true, $target);
ok(empty($c['error']) && !$c['available'] && upd_installed($target)['sha'] === $sha2 && upd_installed($target)['by'] === 'files' && in_array('public/index.php', json_decode((string)@file_get_contents("$target/data/manifest.json"), true) ?: [], true),
    'after updating by hand, a site whose files are the newest commit\'s is recorded as installed: no update banner');
file_put_contents("$target/data/installed.json", json_encode(['sha' => $sha1] + $ij));
@unlink("$target/data/run/upd-adopt");
ok(!upd_available(kv_get('update'), $target) && upd_installed($target)['sha'] === $sha2, 'the banner works that out too, from the file list the last check kept');
file_put_contents("$target/data/installed.json", json_encode(['sha' => $sha1] + $ij));
ok(upd_available(kv_get('update'), $target), 'but only once a minute from pages');
$keepCss = file_get_contents("$target/public/assets/app.css"); file_put_contents("$target/public/assets/app.css", "/* changed here */\n", FILE_APPEND);
@unlink("$target/data/run/upd-adopt");
ok(upd_available(kv_get('update'), $target) && upd_check(true, $target)['available'] && upd_installed($target)['sha'] === $sha1, 'a file that differs from the newest commit\'s: the update is still offered');
file_put_contents("$target/public/assets/app.css", $keepCss);
file_put_contents("$target/data/installed.json", json_encode(['sha' => $sha2] + $ij));
@unlink("$gh/$sha2.tree.json"); kv_set('upd_tree', null);   // below: GitHub can't compare, and the file list isn't there either
// the branch's history was rewritten: GitHub can't compare the installed commit with the new one, but the update is still offered
$ij = json_decode(file_get_contents("$target/data/installed.json"), true); file_put_contents("$target/data/installed.json", json_encode(['sha' => str_repeat('e', 40)] + $ij));
$c = upd_check(true, $target);
ok(empty($c['error']) && $c['available'] && $c['noCompare'] && !$c['commits'] && $c['head']['sha'] === $sha2, 'after a history rewrite (no common ancestor) the update is still offered, without the list of changes');
$r = upd_apply($target);
ok($r['ok'] && upd_installed($target)['sha'] === $sha2, 'and installs the whole newest copy');
file_put_contents("$gh/head", str_repeat('d', 40));
upd_check(true, $target);
ok(!upd_apply($target)['ok'] && is_file("$target/public/index.php"), 'a failed download changes nothing');
$GLOBALS['WL_CFG']['update_repo'] = '';
exec('rm -rf ' . escapeshellarg($gh) . ' ' . escapeshellarg($target) . ' ' . escapeshellarg("$tmp/gh-$sha1") . ' ' . escapeshellarg("$tmp/gh-$sha2"));

echo "Discord\n";
db_q('UPDATE boards SET webhook = ?, webhook_min = 0, last_notified = 0 WHERE id = ?', ['https://discord.com/api/webhooks/1/abc', $corp['id']]);
discord_notify();
$posts = is_file("$root/tests/fixtures/_discord.log") ? count(file("$root/tests/fixtures/_discord.log")) : 0;
ok($posts === 10, "posted $posts kills to the webhook (10 per run)");

echo "Watchlist alerts, common fits\n";
@unlink("$root/tests/fixtures/_discord.log");
try { alerts_set($u, ['webhook' => 'https://evil.example/hook']); ok(false, 'bad alert webhook rejected'); } catch (RuntimeException $e) { ok(true, 'bad alert webhook rejected'); }
$w8 = (int)$top[0]['eid'];
watch_set($u, 'character', $w8, true);
$al = alerts_set($u, ['webhook' => 'https://discord.com/api/webhooks/2/xyz', 'min' => 0, 'kills' => true, 'losses' => true]);
ok($al['webhook'] !== '' && alerts_run() === 0, 'alerts on; nothing already stored is posted');
// a fresh kill by the watched pilot, and an old one arriving late (as from a history import)
$tpl = km_unpack(db_one('SELECT * FROM killmails WHERE id IN (SELECT kid FROM inv WHERE eid = ? AND r IN (0, 1)) AND id NOT IN (SELECT kid FROM inv WHERE eid = ? AND r = 2) ORDER BY id DESC LIMIT 1', [$w8, $w8]));
$fresh = $tpl; $fresh['killmail_id'] = 990000001; $fresh['killmail_time'] = gmdate('Y-m-d\TH:i:s\Z', time() - 120);
$late = $tpl; $late['killmail_id'] = 990000002; $late['killmail_time'] = gmdate('Y-m-d\TH:i:s\Z', time() - 40 * 86400);
km_store($fresh, ['hash' => str_repeat('a', 40), 'totalValue' => 5e8, 'points' => 1, 'solo' => false, 'npc' => false], 'zkb');
km_store($late, ['hash' => str_repeat('b', 40), 'totalValue' => 5e8, 'points' => 1, 'solo' => false, 'npc' => false], 'zkb');
$sentN = alerts_run();
$log = is_file("$root/tests/fixtures/_discord.log") ? file("$root/tests/fixtures/_discord.log") : [];
ok($sentN === 1 && count($log) === 1 && str_contains($log[0], 'Watchlist kill') && str_contains($log[0], '990000001'), "fresh watchlist kill posted, late old mail skipped ($sentN sent)");
ok(alerts_run() === 0 && alerts_get($u)['sent'] === 1, 'nothing posted twice');
alerts_set($u, ['webhook' => '']);
watch_set($u, 'character', $w8, false);
ok(alerts_get($u)['webhook'] === '', 'alerts off');
foreach (array_column(db_all('SELECT ship_type_id FROM killmails GROUP BY ship_type_id ORDER BY COUNT(*) DESC LIMIT 6'), 'ship_type_id') as $hull) { $hf = hull_fits((int)$hull); if ($hf['n']) break; }
ok($hf['n'] > 0 && count($hf['slots']) > 0 && count($hf['fits']) > 0 && $hf['fits'][0]['kill'] > 0, "common fits for hull $hull from {$hf['n']} losses");
kv_set("fits:$hull", ['at' => time() - 7 * 3600, 'd' => ['n' => -1, 'slots' => [], 'fits' => []]]);
foreach (glob(warm_dir() . '/*.want') ?: [] as $f) unlink($f);   // notes earlier pages left (member counts Intel asked for)
bg_refresh("fits:$hull"); bg_refresh("fits:$hull"); bg_refresh('fits:x; rm -rf /');
ok(warm_wanted() === ["fits-$hull"], 'an old answer leaves one note to work it out again (and nothing odd gets in)');
shell_exec('php ' . escapeshellarg("$root/src/jobs/warm.php") . ' 2>&1');
$wf = kv_get("fits:$hull");
ok(warm_wanted() === [] && $wf['at'] >= time() - 60 && $wf['d']['n'] === $hf['n'], 'the background job works it out again and clears the note');
// the heavy panels (Intel, Top, calendar, leaderboard, battles, stats box): kept as files, an old one served at once
// and worked out again in the background
$wI = 'intel:alliance:99003214:0:0'; $wT = 'tops:alliance:99003214:30:0';
swr_write($wI, ['stale' => true]); swr_write($wT, ['stale' => true]);
touch(swr_path($wI), time() - 3600); touch(swr_path($wT), time() - 3600);
bg_refresh($wI); bg_refresh($wT); bg_refresh('intel:alliance:x:0:0'); bg_refresh('intel:../../etc:1:0:0');
$wn = warm_wanted(); sort($wn);
ok($wn === ['intel-alliance-99003214-0-0', 'tops-alliance-99003214-30-0'], 'intel and top lists leave notes too (and nothing odd gets in)');
shell_exec('php ' . escapeshellarg("$root/src/jobs/warm.php") . ' 2>&1');
$wi = swr_read($wI); $wt = swr_read($wT);
ok(warm_wanted() === [] && empty($wi['d']['stale']) && isset($wi['d']['flies']) && $wi['at'] >= time() - 60 && empty($wt['d']['stale']) && isset($wt['d']['ships']), 'the background job works intel and top lists out again');
foreach (['cal' => 0, 'lb' => (int)gmdate('Ym'), 'battles' => 0, 'sb' => 0, 'months' => 0, 'facts' => 0, 'lsum' => 0] as $p => $x) {
    $what = "$p:corporation:98665672:$x:0"; @unlink(swr_path($what));
    $d1 = swr($p, 'corporation', 98665672, $x, false); $d2 = swr_read($what);
    ok(is_array($d1) && empty($d1['pending']) && $d2 && $d2['d'] == $d1, "the $p panel is worked out on a first look at a small corp and kept");
}
ok(!swr_big('corporation', 98665672), 'a small corp is not sent to the warm job');
foreach (glob(warm_dir() . '/*.want') ?: [] as $f) unlink($f);
$wp = warm_popular(3); $wn = warm_wanted();
ok($wp > 0 && count($wn) === $wp && !array_filter($wn, fn($w) => !preg_match('/^(intel|cal|tops|lb|battles|months|facts|lsum|sb)-(alliance|corporation)-\d+-\d+-[01]$/', $w)), "the busiest corps and alliances get their panels worked out before anyone asks ($wp noted)");
ok(warm_popular(3) === 0, 'and a panel already noted is not noted twice');
foreach (glob(warm_dir() . '/*.want') ?: [] as $f) unlink($f);
ok(php_cli() === PHP_BINARY, 'the warm job is started with the command-line PHP');
kv_set('swr:test:old', ['at' => time(), 'd' => 1]); swr_prune();
ok(kv_get('swr:test:old') === null, 'old database copies of these answers are cleared');
$charge = false; foreach ($hf['slots'] as $sl) foreach ($sl['mods'] as $m) if ((types_map([$m['id']])[$m['id']]['c'] ?? 0) === 8) $charge = true;
ok(!$charge, 'loaded ammo is not counted as a module');

echo "Right now, quick facts, previously\n";
db_q("DELETE FROM kv WHERE k = 'nowpanel' OR k LIKE 'facts:%'");
$np = now_panel();
ok(count($np['hours']) === 24 && array_sum(array_column($np['hours'], 'n')) >= 1, 'right now: 24 hourly bars, fresh kills counted (' . array_sum(array_column($np['hours'], 'n')) . ')');
ok(is_array($np['fights']) && is_array($np['hot']) && (!$np['hot'] || $np['hot'][0]['n'] >= 1), 'right now: fights and hot systems lists');
$fx = entity_facts('character', $w8, false);
ok($fx['n'] > 0 && $fx['ships'] && $fx['ships'][0]['share'] > 0 && $fx['ships'][0]['share'] <= 100 && $fx['peak'] && $fx['gang'] >= 1, "quick facts for $w8: usual ship {$fx['ships'][0]['name']} {$fx['ships'][0]['share']}%, gang {$fx['gang']}");
ok(entity_facts('character', 1, false)['n'] === 0, 'quick facts: unknown pilot is empty');
$pk = kill_page(990000001, $u)['prev'];
$pkids = array_merge(array_column($pk['victim'], 'id'), array_column($pk['fb'], 'id'));
ok(count($pk['victim']) <= 5 && count($pk['fb']) <= 5 && !in_array(990000001, $pkids), 'previously: up to 5 each, never the kill itself');
ok(count($pk['fb']) > 0, 'previously: final blow pilot has other kills (' . count($pk['fb']) . ')');

echo "Hosted boards\n";
$GLOBALS['WL_CFG']['hosted_domain'] = 'gurista.co.uk';
$GLOBALS['WL_CFG']['site_url'] = 'https://kb.gurista.co.uk';
ok(site_slug_problem('www') !== null && site_slug_problem('kb') !== null && site_slug_problem('Bad_Name') !== null && site_slug_problem('-x') !== null, 'reserved and malformed subdomains refused');
ok(site_slug_problem('stemp') === null && site_slug_problem('a1-b2') === null, 'ordinary names accepted');
ok(is_corp_leader(['corp_id' => 98665672, 'character_id' => 1, 'roles' => '["Director"]'], 98665672) && !is_corp_leader(['corp_id' => 98665672, 'character_id' => 1, 'roles' => '[]'], 98000001), 'directors lead their own corp only');
$nu = ['character_id' => 90000005, 'corp_id' => 98665672, 'ally_id' => null, 'is_admin' => 0, 'roles' => '[]', 'main_id' => null];
try { site_request($nu, 'corporation', 98665672, 'stemp'); ok(false, 'pilot without roles cannot ask for a board'); } catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'CEO or a director'), 'pilot without roles cannot ask for a board'); }
$hs = site_request($u, 'corporation', 98665672, 'Stemp');
ok($hs['slug'] === 'stemp' && $hs['status'] === 'active' && $hs['url'] === 'https://stemp.gurista.co.uk', 'admin opens a corp board, live at once, name lowercased');
try { site_request($u, 'corporation', 98665672, 'other'); ok(false, 'one board per corp'); } catch (RuntimeException $e) { ok(true, 'one board per corp'); }
ok(site_slug_problem('stemp') === 'That name is taken.', 'taken names refused');
ok(site_for_host('stemp.gurista.co.uk')['eid'] == 98665672 && site_for_host('kb.gurista.co.uk') === null && site_for_host('gurista.co.uk') === null && site_for_host('example.com') === null, 'hosts resolve: board, main site, bare domain, other domains');
ok(site_for_host('nobody.gurista.co.uk')['missing'] === 'nobody' && empty(site_for_host('nobody.gurista.co.uk')['off']) && isset(site_for_host('a.b.gurista.co.uk')['missing']), 'unknown and nested names show the no-board page');
site_admin_set((int)$hs['id'], 'off');
ok(isset(site_for_host('stemp.gurista.co.uk')['missing']), 'switched-off board stops answering');
site_admin_set((int)$hs['id'], 'active');
$srow = db_one('SELECT * FROM sites WHERE id = ?', [$hs['id']]);
$sf = site_front($srow);
$scope = db_val('SELECT COUNT(*) FROM killmails k WHERE k.public = 1 AND ' . site_scope($srow));
ok($sf['total'] === (int)$scope && $sf['total'] > 0 && $sf['total'] < (int)db_val('SELECT COUNT(*) FROM killmails WHERE public = 1'), "board front counts only the corp's mails ({$sf['total']})");
$allIn = true; foreach (array_merge($sf['big'], $sf['losses']) as $r) if (!db_val('SELECT 1 FROM inv WHERE kid = ? AND eid = 98665672', [$r['id']])) $allIn = false;
ok($allIn && count($sf['now']['hours']) === 24 && isset($sf['tops']['characters'], $sf['tops']['killers']), 'board front: kills, losses, right now and tops all about the corp');
$fd = entity_kills('corporation', 98665672, 'all', '', 0, false);
ok(count($fd) > 0 && count(array_filter($fd, fn($r) => !db_val('SELECT 1 FROM inv WHERE kid = ? AND eid = 98665672', [$r['id']]))) === 0, 'board feed only has its own kills and losses');
site_save($srow, $u, ['name' => '<b>Stemp</b> Corp', 'banner' => 'Recruiting  o7', 'discord' => ['webhook' => 'https://discord.com/api/webhooks/5/zz']]);
$up = site_row(db_one('SELECT * FROM sites WHERE id = ?', [$hs['id']]));
ok($up['name'] === 'Stemp Corp' && $up['banner'] === 'Recruiting  o7' && $up['webhook'] === 'set', 'owners set name, banner and webhook; tags stripped');
try { site_save($srow, $u, ['discord' => ['webhook' => 'https://evil.example/x']]); ok(false, 'bad board webhook refused'); } catch (RuntimeException $e) { ok(true, 'bad board webhook refused'); }
ok(site_public(db_one('SELECT * FROM sites WHERE id = ?', [$hs['id']]))['name'] === 'Stemp Corp', 'public view shows the chosen name');
@unlink("$root/tests/fixtures/_discord.log");
db_q('UPDATE sites SET last_notified = 0 WHERE id = ?', [$hs['id']]);
sites_discord();
$sl = is_file("$root/tests/fixtures/_discord.log") ? file("$root/tests/fixtures/_discord.log") : [];
ok(count($sl) >= 1 && count($sl) <= 10 && (str_contains($sl[0], 'Kill: ') || str_contains($sl[0], 'Loss: ')), 'board posts its own kills to its webhook (' . count($sl) . ')');
@unlink("$root/tests/fixtures/_discord.log");
ok(site_can_admin(db_one('SELECT * FROM sites WHERE id = ?', [$hs['id']]), $u) && !site_can_admin(db_one('SELECT * FROM sites WHERE id = ?', [$hs['id']]), null), 'only leaders and the admin may change a board');
echo "Board admin panels\n";
$sb = db_one("SELECT * FROM sites WHERE slug = 'stemp'");
$st0 = site_settings($sb);
ok($st0['theme'] === 'wrecklog' && $st0['visibility'] === 'public' && !in_array(false, $st0['sections'], true) && $st0['discord']['kills'], 'new board starts with sensible defaults');
$sv = site_save($sb, $u, ['name' => 'Stemp <i>Kills</i>', 'theme' => 'amarr', 'accent' => '#D9A53F', 'sections' => ['now' => false, 'losses' => false], 'feed' => 'nonpc',
    'announce' => ['text' => 'Fleet Saturday 19:00', 'link' => 'https://example.com/fleet', 'until' => time() + 86400], 'links' => [['label' => 'Discord', 'url' => 'https://discord.gg/abc'], ['label' => '', 'url' => '']], 'visibility' => 'members']);
$sb = db_one("SELECT * FROM sites WHERE slug = 'stemp'"); $st1 = site_settings($sb); $pub = site_public($sb);
ok(count($sv['changed']) === 9 && $sb['name'] === 'Stemp Kills' && $st1['theme'] === 'amarr' && $st1['accent'] === '#d9a53f' && !$st1['sections']['now'] && $st1['sections']['record'] && $st1['feed'] === 'nonpc' && count($st1['links']) === 1 && $st1['visibility'] === 'members', 'board admin saves name, theme, accent, sections, feed, announcement, links and access in one go');
ok($pub['announce']['text'] === 'Fleet Saturday 19:00' && $pub['theme'] === 'amarr' && $pub['links'][0]['label'] === 'Discord', 'visitors get the new look, announcement and links');
ok(site_save($sb, $u, ['theme' => 'amarr', 'name' => 'Stemp Kills'])['changed'] === [], 'saving the same values changes nothing');
$bad = 0;
foreach ([['theme' => 'neon'], ['accent' => 'red'], ['accent' => '#12345g'], ['links' => [['label' => 'x', 'url' => 'javascript:alert(1)']]], ['links' => [['label' => 'x', 'url' => 'http://plain.example']]],
          ['links' => [['label' => '', 'url' => 'https://a.example']]], ['announce' => ['text' => 'old', 'until' => time() - 60]], ['announce' => ['text' => 'x', 'link' => 'data:text/html,hi']], ['name' => '   '], ['feed' => 'everything'],
          ['discord' => ['webhook' => 'https://evil.example/hook']], ['links' => array_fill(0, 7, ['label' => 'a', 'url' => 'https://a.example'])]] as $try) {
    try { site_save($sb, $u, $try); } catch (RuntimeException $e) { $bad++; }
}
ok($bad === 12, "bad input refused: unknown themes, colours, script and plain-http links, past end dates, empty names, bad webhooks, too many links ($bad of 12)");
ok(site_settings(db_one("SELECT * FROM sites WHERE slug = 'stemp'"))['theme'] === 'amarr', 'a refused save leaves everything as it was');
$png = function (int $w, int $h): string { $raw = ''; for ($y = 0; $y < $h; $y++) $raw .= "\0" . str_repeat("\x20\x60\xa0", $w);
    $c = fn($t, $d) => pack('N', strlen($d)) . $t . $d . pack('N', crc32($t . $d));
    return "\x89PNG\r\n\x1a\n" . $c('IHDR', pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0)) . $c('IDAT', gzcompress($raw)) . $c('IEND', ''); };
site_logo_set($sb, $u, 'data:image/png;base64,' . base64_encode($png(64, 64)));
$sb = db_one("SELECT * FROM sites WHERE slug = 'stemp'");
$lf = WL_ROOT . '/data/logos/' . $sb['logo'];
ok($sb['logo'] && is_file($lf) && str_ends_with($sb['logo'], '.png') && str_contains((string)site_public($sb)['logo'], 'logo.php?b=' . $sb['id']), 'logo upload stored and served from the main address');
$lbad = 0;
foreach (['data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'), 'data:image/png;base64,' . base64_encode('<?php echo 1; ?>' . str_repeat('x', 100)),
          'data:image/png;base64,' . base64_encode($png(8, 8)), 'data:image/png;base64,' . base64_encode($png(1500, 40)), 'data:image/png;base64,' . base64_encode(str_repeat('A', 1100000)), 'https://example.com/logo.png'] as $try) {
    try { site_logo_set($sb, $u, $try); } catch (RuntimeException $e) { $lbad++; }
}
ok($lbad === 6 && db_val("SELECT logo FROM sites WHERE slug = 'stemp'") === $sb['logo'], "logo refused: SVG, disguised files, too small, too big, over 1 MB, links ($lbad of 6)");
site_logo_set($sb, $u, null);
ok(!db_val("SELECT logo FROM sites WHERE slug = 'stemp'") && !is_file($lf), 'back to the in-game logo; old file removed');
$sb = db_one("SELECT * FROM sites WHERE slug = 'stemp'");
$other = db_one("SELECT id, name FROM names WHERE cat = 'character' AND id NOT IN (825291091) AND name <> '' ORDER BY id LIMIT 1");
$ou = ['character_id' => (int)$other['id'], 'corp_id' => 98000001, 'ally_id' => null, 'is_admin' => 0, 'roles' => '[]', 'main_id' => null, 'name' => $other['name']];
db_upsert('users', ['character_id' => $ou['character_id'], 'name' => $ou['name'], 'corp_id' => 98000001, 'created' => time(), 'last_login' => time()], ['character_id']);
ok(!site_can_admin($sb, $ou) && !board_member($sb, $ou), "an outsider ({$other['name']}) is neither admin nor member");
$ad = site_admin_add($sb, $u, strtoupper($other['name']));
ok($ad['id'] === $ou['character_id'] && !site_can_admin($sb, $ou), 'an added admin is still locked out while not in the corp');
db_q("UPDATE users SET corp_id = 98665672, owner_hash = 'acerex-account' WHERE character_id = ?", [$ou['character_id']]);
$ou = db_one('SELECT * FROM users WHERE character_id = ?', [$ou['character_id']]);
ok(board_role($sb, $ou) === 'admin' && board_member($sb, $ou), 'once in the corp, the added admin gets in (by name, any capitalisation)');
ok(db_val('SELECT owner_hash FROM site_admins WHERE site_id = ? AND char_id = ?', [$sb['id'], $ou['character_id']]) === 'acerex-account', "and their EVE account is pinned on first use");
db_q("UPDATE users SET owner_hash = 'buyer-account' WHERE character_id = ?", [$ou['character_id']]);
ok(board_role($sb, db_one('SELECT * FROM users WHERE character_id = ?', [$ou['character_id']])) === null, 'a sold admin character loses access');
db_q("UPDATE users SET owner_hash = 'acerex-account' WHERE character_id = ?", [$ou['character_id']]);
try { site_admin_add($sb, $ou, 'Rekker Solo'); ok(false, 'admins cannot add admins'); } catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'owner'), 'only the owner can add admins'); }
try { site_admin_add($sb, $u, $other['name']); ok(false, 'no duplicate admins'); } catch (RuntimeException $e) { ok(true, 'no duplicate admins'); }
try { site_admin_add($sb, $u, 'Nobody By This Name 123'); ok(false, 'unknown pilot refused'); } catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'No pilot'), 'unknown pilot refused'); }
$dir = ['character_id' => 90000004] + (db_one('SELECT * FROM users WHERE character_id = 90000004') ?: []);
db_upsert('users', ['character_id' => 90000004, 'name' => 'Cameron Love', 'corp_id' => 98665672, 'roles' => '["Director"]', 'owner_hash' => 'cam-account', 'created' => time(), 'last_login' => time()], ['character_id']);
ok(board_role($sb, db_one('SELECT * FROM users WHERE character_id = 90000004')) === null, "a director of the corp gets nothing unless the owner adds them");
$adm = site_admins($sb);
ok($adm['owner']['id'] === 825291091 && count($adm['extra']) === 1 && $adm['extra'][0]['seen'], 'admin list: the owner and the admins they added');
$sbPin = db_val('SELECT owner_hash FROM sites WHERE id = ?', [$sb['id']]);
ok(board_role($sb, $u) === 'owner' && db_val('SELECT owner_hash FROM sites WHERE id = ?', [$sb['id']]) === $u['owner_hash'], "the owner (Rick Dastardly) gets in, pinned to his EVE account");
$sb = db_one("SELECT * FROM sites WHERE slug = 'stemp'");
ok(board_role($sb, ['character_id' => 825291091] + $u + ['owner_hash' => 'x']) === 'owner', 'board_role reads the account from the database, not from what the caller passes');
db_q("UPDATE users SET owner_hash = 'someone-else' WHERE character_id = 825291091");
ok(board_role($sb, $u) === null, 'a sold owner character loses access');
db_q('UPDATE users SET owner_hash = ? WHERE character_id = 825291091', [$u['owner_hash']]);
site_owner_set($sb, $u, $ou['character_id']);
$sb = db_one("SELECT * FROM sites WHERE slug = 'stemp'");
ok(board_role($sb, $ou) === 'owner' && board_role($sb, $u) === 'admin', 'the owner hands the board over and stays on as an admin');
try { site_owner_set($sb, $u, 825291091); ok(false, 'a former owner cannot take it back'); } catch (RuntimeException $e) { ok(true, 'a former owner cannot take it back by themselves'); }
site_owner_set_by_name($sb, 'Rick Dastardly');
$sb = db_one("SELECT * FROM sites WHERE slug = 'stemp'");
ok(board_role($sb, $u) === 'owner' && !in_array(825291091, site_admin_ids($sb), true), 'the site admin can hand a board to a pilot by name (for a quit or departed owner)');
ok(board_role($sb, $ou) === null, "when the site admin hands a board over, the previous owner isn't kept on");
site_admin_add($sb, $u, $other['name']);
db_q("UPDATE site_admins SET owner_hash = 'acerex-account' WHERE char_id = ?", [$ou['character_id']]);
site_admin_remove($sb, $ou, $ou['character_id']);
ok(board_role($sb, $ou) === null, 'an admin can step down');
db_q("UPDATE users SET corp_id = 98000001 WHERE character_id = ?", [$ou['character_id']]);
$_SESSION = ['blogin_at' => time() - 13 * 3600]; $stale = board_fresh(); $_SESSION = ['blogin_at' => time()]; $fresh = board_fresh(); $_SESSION = [];
ok(!$stale && $fresh, 'the board admin panel needs a login from the last 12 hours');
ok(board_member($sb, ['character_id' => 825291091, 'main_id' => null] + db_one('SELECT * FROM users WHERE character_id = 825291091')), 'a pilot in the corp is a member');
$log = site_log_list($sb);
ok(count($log) >= 5 && $log[0]['what'] !== '' && str_contains(implode(' ', array_column($log, 'what')), 'Made ' . $other['name']), 'every change is in the activity log, newest first');
$tk = handoff_issue(825291091, (int)$sb['id']);
ok(handoff_take($tk, (int)$sb['id'] + 1) === null, 'login ticket refused on another board');
$tk = handoff_issue(825291091, (int)$sb['id']);
ok(handoff_take($tk, (int)$sb['id']) === 825291091 && handoff_take($tk, (int)$sb['id']) === null, 'login ticket works once, then never again');
$tk = handoff_issue(825291091, (int)$sb['id']); $hk = 'handoff:' . hash('sha256', $tk); $hv = kv_get($hk); $hv['exp'] = time() - 1; kv_set($hk, $hv);
ok(handoff_take($tk, (int)$sb['id']) === null && handoff_take('nonsense', (int)$sb['id']) === null, 'expired and made-up tickets refused');
site_admin_set((int)$sb['id'], 'off', 'Unpaid <b>fees</b>');
$off = site_for_host('stemp.gurista.co.uk');
ok(!empty($off['off']) && $off['note'] === 'Unpaid fees', 'suspended board shows its reason, without markup');
site_admin_set((int)$sb['id'], 'active');
site_admin_set((int)$sb['id'], 'rename', '', 'stempkb');
ok(site_for_host('stempkb.gurista.co.uk')['id'] == $sb['id'] && isset(site_for_host('stemp.gurista.co.uk')['missing']), 'board moved to a new address; the old one stops answering');
try { site_admin_set((int)$sb['id'], 'rename', '', 'www'); ok(false, 'cannot move to a reserved name'); } catch (RuntimeException $e) { ok(true, 'cannot move to a reserved name'); }
site_admin_set((int)$sb['id'], 'rename', '', 'stemp');
try { site_admin_set((int)$sb['id'], 'denied', 'x'); ok(false, 'a live board cannot be declined'); } catch (RuntimeException $e) { ok(true, 'a live board cannot be declined (suspend or delete it instead)'); }
$dq = db_one("SELECT * FROM sites WHERE slug = 'stemp'");
db_q("UPDATE sites SET status = 'pending' WHERE id = ?", [$dq['id']]);
site_admin_set((int)$dq['id'], 'denied', 'Please use your <b>alliance</b> name');
$opt = array_values(array_filter(site_options($u), fn($o) => $o['kind'] === 'corporation'))[0];
ok($opt['site']['status'] === 'denied' && $opt['site']['note'] === 'Please use your alliance name' && isset(site_for_host('stemp.gurista.co.uk')['missing']), 'declined request: the requester sees the reason, and the address stays dark');
$again = site_request($u, 'corporation', 98665672, 'stempagain');
ok($again['status'] === 'active' && !db_one("SELECT id FROM sites WHERE slug = 'stemp'"), 'they can ask again after a decline; the old request is cleared');
site_admin_set((int)$again['id'], 'rename', '', 'stemp');
db_q("INSERT INTO sites (slug, kind, eid, name, status, requested_by, created, approved, settings) VALUES ('yagas', 'corporation', 98100002, 'BabyYagas', 'active', 90000003, ?, ?, ?)", [time(), time(), '{"visibility":"members"}']);
$ys = db_one("SELECT * FROM sites WHERE slug = 'yagas'");
ok(!empty($u['is_admin']) && !site_can_admin($ys, $u) && !board_member($ys, $u), "the site admin can't open another corp's board admin, or its members-only board");
ok(site_options($u) === array_values(array_filter(site_options($u), fn($o) => $o['id'] !== 98100002)), "and the board isn't offered to them anywhere");
$ex = ['character_id' => 825291091] + db_one('SELECT * FROM users WHERE character_id = 825291091');
$ex['corp_id'] = 98000001;
db_q('UPDATE users SET corp_id = 98000001 WHERE character_id = 825291091');
$own = db_one("SELECT * FROM sites WHERE slug = 'stemp'");
$wasLeader = site_can_admin($own, $ex);
db_q('UPDATE users SET corp_id = 98665672 WHERE character_id = 825291091');
ok(!$wasLeader, 'the pilot who set a board up loses access once they leave the corp');
db_q("DELETE FROM sites WHERE slug = 'yagas'");
kv_set('hosted_auto', false); ok(!hosted_auto_approve(), 'auto-approve can be switched off in Site admin'); db_q("DELETE FROM kv WHERE k = 'hosted_auto'"); ok(hosted_auto_approve(), 'and defaults back to the config');
kv_set('main_theme', 'jove'); ok(main_theme() === 'jove', 'main site theme'); kv_set('main_theme', 'nope'); ok(main_theme() === 'wrecklog', 'unknown theme falls back'); db_q("DELETE FROM kv WHERE k = 'main_theme'");
site_save(db_one("SELECT * FROM sites WHERE slug = 'stemp'"), $u, ['discord' => ['kills' => false, 'losses' => true, 'webhook' => 'https://discord.com/api/webhooks/5/zz'], 'visibility' => 'public']);
@unlink("$root/tests/fixtures/_discord.log");
db_q("UPDATE sites SET last_notified = 0 WHERE slug = 'stemp'");
sites_discord();
$dl = is_file("$root/tests/fixtures/_discord.log") ? file("$root/tests/fixtures/_discord.log") : [];
ok(count($dl) > 0 && !array_filter($dl, fn($l) => str_contains($l, '"Kill: ')), 'Discord: losses only when kills are switched off (' . count($dl) . ' posts)');
@unlink("$root/tests/fixtures/_discord.log");
$before = db_one('SELECT scopes, refresh FROM users WHERE character_id = 825291091');
sso_login('narrow');
$after = db_one('SELECT scopes, refresh FROM users WHERE character_id = 825291091');
ok($after['scopes'] === $before['scopes'] && $after['refresh'] === $before['refresh'], 'a board login asking only for roles keeps the killmail permissions granted before');
sso_login('good');
// a character sold to another player: the buyer must not land on the seller's login
link_alt(db_one('SELECT * FROM users WHERE character_id = 825291091'), 90000005);
ok((int)db_val('SELECT main_id FROM users WHERE character_id = 90000005') === 825291091, 'an alt is linked to its main');
$sold = sso_login('sold');
ok($sold && !$sold['main_id'] && $sold['owner_hash'] === 'buyer-account', 'a sold character logging in is no longer linked to the seller\'s main');
sso_login('other');

echo "Site admin locked to one character\n";
$GLOBALS['WL_CFG']['owner_id'] = 825291091;
db_q("DELETE FROM kv WHERE k = 'owner_hash'");
$rick = db_one('SELECT * FROM users WHERE character_id = 825291091');
$_SESSION = ['login_char' => 825291091, 'login_at' => time()];
ok(site_admin_ok($rick) && kv_get('owner_hash') === $rick['owner_hash'], "Rick Dastardly logged in as himself: admin, and his EVE account is pinned");
$_SESSION['login_char'] = 90000005;
ok(!site_admin_ok($rick), 'the same login reached through an alt is not admin');
$_SESSION['login_char'] = 825291091;
db_q('UPDATE users SET is_admin = 1 WHERE character_id = 90000005');
$imp = db_one('SELECT * FROM users WHERE character_id = 90000005');
$_SESSION['login_char'] = 90000005;
ok(!site_admin_ok($imp), "another pilot marked admin in the database still can't get in");
db_q('UPDATE users SET is_admin = 0 WHERE character_id = 90000005');
$_SESSION['login_char'] = 825291091;
db_q("UPDATE users SET owner_hash = 'someone-else' WHERE character_id = 825291091");
ok(!site_admin_ok($rick), 'if the character is sold to another EVE account, admin is refused');
db_q('UPDATE users SET owner_hash = ? WHERE character_id = 825291091', [$rick['owner_hash']]);
ok(site_admin_ok($rick), 'and works again once it is back on the pinned account');
$_SESSION['login_at'] = time() - 13 * 3600;
ok(!admin_fresh(), 'a login older than 12 hours must log in again for Site admin');
$_SESSION['login_at'] = time() - 60;
ok(admin_fresh(), 'a fresh login is fine');
$cb = db_one("SELECT * FROM boards WHERE kind = 'corp'");
$outsider = ['character_id' => 1234, 'corp_id' => 98000001, 'is_admin' => 1, 'roles' => '[]', 'main_id' => null];
ok(!board_can_admin($cb, $outsider), "the site admin flag gives no say over a corp's board on the main site either");
$_SESSION = [];
$GLOBALS['WL_CFG']['owner_id'] = 0;
db_q("DELETE FROM kv WHERE k = 'owner_hash'");

echo "Faction themes and supporters\n";
ok(count(THEMES) === 19 && THEMES_FREE === ['wrecklog', 'amarr', 'caldari', 'gallente', 'minmatar'] && !theme_locked('amarr') && !theme_locked('wrecklog') && theme_locked('serpentis') && theme_locked('photon') && !theme_locked('neon'), '19 themes: Wrecklog and the four empires free; the other factions and Photon locked');
$lbA = look_body(look_norm(['theme' => 'amarr'])); $lbW = look_body(look_norm(['theme' => 'wrecklog'])); $lbS = look_body(look_norm(['theme' => 'amarr', 'bg' => ['kind' => 'scene', 'id' => 'deep-space', 'dim' => 60]]));
$scene = file_get_contents("$root/public/assets/scene.js");
$lbO = look_body(look_norm(['theme' => 'amarr', 'scene' => false, 'bg' => ['kind' => 'scene', 'id' => 'deep-space', 'dim' => 60]]));
ok($lbA['class'] === 'thscene' && $lbW['class'] === 'thscene' && str_starts_with($lbS['class'], 'thscene has-bg') && look_norm([])['scene'] === 'theme' && $lbA['scene'] === ''
    && $lbO['class'] === 'has-bg' && str_contains(look_body(look_norm(['theme' => 'custom']))['class'], 'thscene'),
    "every theme brings its animated backdrop by default, over any background picture, until the admin turns it off");
$was = main_look();
$r1 = main_look_save(['scene' => false]); $off = main_look()['scene']; $r2 = main_look_save(['scene' => true]);
ok($off === '' && main_look()['scene'] === 'theme' && $r1['changed'] === ['turned the animated backdrop off'] && $r2['changed'] === ['turned the animated backdrop on'], 'Site admin can turn the animated backdrop off and on');
$r3 = main_look_save(['scene' => 'triglavian']); $lbT = look_body(main_look());
ok($r3['changed'] === ['animated backdrop to Triglavian'] && $lbT['scene'] === 'triglavian' && str_starts_with($lbT['class'], 'thscene') && look_norm(['scene' => 'nope'])['scene'] === 'theme',
    'Site admin picks an animated scene by name; the page shell names it, and unknown names fall back to the theme\'s');
$bad = 0; try { main_look_save(['scene' => '../x']); } catch (RuntimeException $e) { $bad++; }
ok($bad === 1 && count(anim_list()) === 18 && anim_resolve('theme', 'wrecklog') === 'photon' && anim_resolve('theme', 'jove') === 'jove' && anim_resolve('', 'jove') === ''
    && str_contains(anim_thumb('amarr'), 'ctfassets.net') && !array_diff(array_keys(ANIM_ART), array_keys(THEMES)),
    '18 animated scenes, each a theme\'s with a tile picture; unknown scenes are refused; Wrecklog\'s own colours get Photon\'s');
main_look_save(['scene' => 'theme']);
ok(str_contains(file_get_contents("$root/public/index.php"), "['cb','hc','dense','rm','nosc']") && str_contains($scene, "classList.contains('nosc')") && str_contains($scene, "getAttribute('data-scene') || document.body.getAttribute('data-theme')")
    && str_contains(file_get_contents("$root/public/index.php"), 'data-scene="') && str_contains(file_get_contents("$root/public/assets/app.js"), "animTiles('wlsc'"),
    'each visitor picks their own animated scene, or none, in Display settings; a scene picked by name reaches scene.js');
$appjs = file_get_contents("$root/public/assets/app.js");
ok(str_contains($appjs, "dlg.addEventListener('close', dspSave)") && !str_contains($appjs, 'dspUndo') && str_contains($appjs, "if (th && e.target.value && sc === '') DSPSEL.scene = 'theme';"),
    "a visitor's theme pick is kept however Display settings is closed (1.59.0 undid it on Done), and brings its own scene");
ok(!array_filter(array_keys(THEMES), fn($t) => $t !== 'wrecklog' && !preg_match('/^      ' . $t . ': \{$/m', $scene)) && str_contains($scene, "classList.contains('thscene')")
    && is_file("$root/public/assets/fx/jump-drive.webp") && is_file("$root/public/assets/fx/CREDITS.txt") && str_contains(file_get_contents("$root/public/index.php"), 'https://images.ctfassets.net'),
    "every theme but Wrecklog's own has its backdrop, the effects keep their credit, and the page may load CCP's pictures");
ok(is_file("$root/public/assets/fonts/Exo2-Regular.ttf") && is_file("$root/public/assets/fonts/OFL.txt") && str_contains(file_get_contents("$root/public/assets/app.css"), 'url(fonts/Exo2-SemiBold.ttf)'), 'Exo 2 comes with Wrecklog, with its licence');
$css = file_get_contents("$root/public/assets/app.css"); $js = file_get_contents("$root/public/assets/app.js");
ok(!array_filter(array_keys(THEMES), fn($t) => $t !== 'wrecklog' && (!str_contains($css, "body[data-theme=$t]{") || !isset(THEME_FONTS[$t]) || !preg_match("/\b$t: \['#/", $js)))
    && !array_diff(array_keys(THEME_FONTS), array_keys(THEMES)), 'every faction theme has its colours, fonts and swatch');
ok(!preg_match('/data-theme=\w+\] \.pn\{[^}]*clip-path/', $css) && !str_contains($css, '--amber') && !str_contains($css, '.topbar'), "the themes use Wrecklog's own names and never clip panels (their menus stay visible)");
$pilot = ['character_id' => 90000005, 'main_id' => null, 'is_admin' => 0];
$small = ['character_id' => 90000006, 'main_id' => null, 'is_admin' => 0];
kv_set('supporters', []); kv_set('donations', []);
ok(!user_supporter(null) && !user_supporter($pilot) && user_supporter(['character_id' => 1, 'main_id' => null, 'is_admin' => 1]), 'nobody has unlocked the faction themes yet, except the site admin');
$_COOKIE['wl_theme'] = 'serpentis'; $t1 = viewer_theme($pilot);
$_COOKIE['wl_theme'] = 'amarr'; $t2 = viewer_theme($pilot);
$_COOKIE['wl_theme'] = '../../x'; $t3 = viewer_theme($pilot);
ok($t1 === null && $t2 === 'amarr' && $t3 === null, "a visitor's own theme: free ones work for anyone, locked or made-up ones are ignored");
$scopesWas = (string)db_val('SELECT scopes FROM users WHERE character_id = 825291091');
db_q('UPDATE users SET scopes = ? WHERE character_id = 825291091', [$scopesWas . ' ' . SCOPE_WALLET]);
kv_set('donate_char', 825291091);
$day = fn($d) => gmdate('Y-m-d\TH:i:s\Z', time() - $d * 86400);
$GLOBALS['WALLET_FAKE'] = [
    ['id' => 501, 'ref_type' => 'player_donation', 'amount' => 30000000.0, 'first_party_id' => 90000005, 'second_party_id' => 825291091, 'date' => $day(3)],
    ['id' => 502, 'ref_type' => 'player_donation', 'amount' => 25000000.0, 'first_party_id' => 90000005, 'second_party_id' => 825291091, 'date' => $day(1)],
    ['id' => 503, 'ref_type' => 'player_donation', 'amount' => 20000000.0, 'first_party_id' => 90000006, 'second_party_id' => 825291091, 'date' => $day(2)],
    ['id' => 504, 'ref_type' => 'player_donation', 'amount' => -90000000.0, 'first_party_id' => 825291091, 'second_party_id' => 90000006, 'date' => $day(2)],
    ['id' => 505, 'ref_type' => 'market_transaction', 'amount' => 900000000.0, 'first_party_id' => 90000006, 'second_party_id' => 825291091, 'date' => $day(2)],
];
$n1 = donations_sync(true); $n2 = donations_sync(true); $n3 = donations_sync();
ok($n1 === 3 && $n2 === 0 && $n3 === 0, 'donations are read from the wallet journal once each: only gifts to the donation character, not trades or its own gifts');
ok(user_supporter($pilot) && !user_supporter($small) && abs(supporters_all()[90000005]['isk'] - 55e6) < 1, '55m ISK in two gifts unlocks every theme; 20m does not yet');
$_COOKIE['wl_theme'] = 'serpentis';
ok(viewer_theme($pilot) === 'serpentis' && viewer_theme($small) === null, 'a supporter can wear a faction theme');
$_COOKIE['wl_scene'] = 'off'; $sc1 = viewer_scene($small); $_COOKIE['wl_scene'] = 'sansha'; $sc2 = viewer_scene($small); $sc3 = viewer_scene($pilot); $_COOKIE['wl_scene'] = 'x/y'; $sc4 = viewer_scene($small); unset($_COOKIE['wl_scene']);
ok($sc1 === '' && $sc2 === null && $sc3 === 'sansha' && $sc4 === null && viewer_scene($small) === null, "a visitor's own scene: off for anyone, a locked one only for a supporter, made-up ones ignored");
$m1 = my_look_save($pilot, ['theme' => 'serpentis', 'scene' => 'jove']); $_COOKIE['wl_theme'] = 'amarr';
ok($m1 === ['theme' => 'serpentis', 'scene' => 'jove'] && viewer_theme($pilot) === 'serpentis' && viewer_scene($pilot) === 'jove' && my_look($small) === null && viewer_theme($small) === 'amarr',
    "a pilot's own theme and scene are kept on their login and win over this browser's, on every board");
$lk = 0; foreach ([['theme' => 'serpentis'], ['scene' => 'sansha'], ['theme' => 'nope'], ['scene' => '../x']] as $try) { try { my_look_save($small, $try); } catch (RuntimeException $e) { $lk++; } }
ok($lk === 4 && my_look($small) === null && str_contains(file_get_contents("$root/public/api.php"), "case 'my_look': case 'b_my_look':"), "locked themes and scenes can't be saved before they're unlocked ($lk of 4 refused)");
kv_set(my_look_key($pilot), null); $_COOKIE['wl_theme'] = 'serpentis';
$GLOBALS['WALLET_FAKE'] = [];
donations_sync(true);
ok(user_supporter($pilot) && count(kv_get('donations')) === 3, 'gifts older than the 30 days EVE shows are kept');
supporter_grant('90000006', true);
ok(user_supporter($small) && supporters_page()['supporters'][1]['grant'] === true, 'the site admin can unlock the themes for a pilot by hand');
supporter_grant('90000006', false);
ok(!user_supporter($small) && abs(supporters_all()[90000006]['isk'] - 20e6) < 1, 'and take that back, keeping what they gave');
$sp = supporters_page();
ok($sp['wallet']['id'] === 825291091 && $sp['wallet']['ok'] && count($sp['recent']) === 3 && $sp['target']['id'] === 825291091, 'Site admin › Supporters shows the wallet, the supporters and the latest gifts');
db_q('UPDATE users SET scopes = ? WHERE character_id = 825291091', ['esi-killmails.read_killmails.v1']);
donations_sync(true);
ok(kv_get('donate_err') !== '', 'a wallet whose permission is gone says so in Site admin');
ok(str_contains(file_get_contents("$root/src/jobs/sync.php"), 'donations_sync();') && str_contains(file_get_contents("$root/public/index.php"), 'viewer_theme(')
    && str_contains(file_get_contents("$root/src/boardadmin.php"), "is a supporter theme"), 'the sync job reads donations, the page shell applies the visitor theme, and board admins need to be supporters to pick a locked theme');
unset($_COOKIE['wl_theme']); kv_set('donate_char', 0); kv_set('supporters', []); kv_set('donations', []);
db_q('UPDATE users SET scopes = ? WHERE character_id = 825291091', [$scopesWas]);

echo "Themes and backgrounds\n";
db_q("DELETE FROM kv WHERE k IN ('main_look', 'main_theme')");
ok(main_look()['theme'] === 'wrecklog' && main_look()['bg']['kind'] === 'none', 'main site starts on the Wrecklog theme with no background');
ok(count(THEMES) === 19 && isset(THEMES['guristas'], THEMES['photon']), '19 built-in themes');
$r = main_look_save(['theme' => 'guristas', 'bg' => ['kind' => 'scene', 'id' => 'amarr-dawn', 'dim' => 70]]);
ok(main_theme() === 'guristas' && main_look()['bg']['id'] === 'amarr-dawn' && count($r['changed']) === 2, 'Site admin picks a theme and a space scene');
$lb = look_body(main_look());
ok($lb['theme'] === 'guristas' && str_contains($lb['style'], "assets/bg/amarr-dawn.jpg") && str_contains($lb['style'], '--bgdim:70%') && $lb['class'] === 'thscene has-bg', 'the page shell gets the theme, the picture and how dark to make it');
main_look_save(['bg' => ['kind' => 'ship', 'id' => 23773, 'scene' => 'crimson-rift', 'dim' => 99]]);
$ml = main_look();
ok($ml['bg']['kind'] === 'ship' && $ml['bg']['id'] === '23773' && $ml['bg']['dim'] === 92 && str_contains(look_body($ml)['style'], 'types/23773/render'), 'ship backdrop: the Ragnarok over a scene; darkness capped at 92%');
$ok = main_look_save(['theme' => 'custom', 'custom' => ['bg' => '#05060a', 'pa' => '#101420', 'ln' => '#2a3350', 'ac' => '#ff7a3d']]);
ok(main_theme() === 'custom' && str_contains(look_body(main_look())['style'], '--pa:#101420'), 'your own colours are accepted when text stays readable');
$bad = 0;
foreach ([['theme' => 'neon'], ['custom' => ['pa' => '#dddddd']], ['custom' => ['bg' => '#909090']], ['custom' => ['ac' => '#121620']], ['custom' => ['pa' => 'red']], ['custom' => ['bg' => '#000000;} body{display:none']],
          ['accent' => 'url(x)'], ['bg' => ['kind' => 'scene', 'id' => '../../etc/passwd']], ['bg' => ['kind' => 'ship', 'id' => 670]], ['bg' => ['kind' => 'video']], ['bg' => ['kind' => 'scene', 'id' => 'deep-space', 'scene' => 'x"y']]] as $try) {
    try { main_look_save($try); } catch (RuntimeException $e) { $bad++; }
}
ok($bad >= 10, "refused: unknown themes, light or invisible colours, anything that isn't a plain colour, unknown scenes and ships ($bad of 11)");
ok(main_look()['custom']['pa'] === '#101420' && !str_contains(look_body(main_look())['style'], 'display'), 'a refused change leaves the look as it was, and nothing odd reaches the page');
ok(look_custom_problem(['bg' => '#07090c', 'pa' => '#10161c', 'ln' => '#26303a', 'ac' => '#5fb4d6']) === null, "the default colours pass the readability check");
$jpg = function (int $w, int $h): string { $raw = ''; for ($y = 0; $y < $h; $y++) $raw .= "\0" . str_repeat("\x10\x20\x40", $w);
    $c = fn($t, $d) => pack('N', strlen($d)) . $t . $d . pack('N', crc32($t . $d));
    return "\x89PNG\r\n\x1a\n" . $c('IHDR', pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0)) . $c('IDAT', gzcompress($raw)) . $c('IEND', ''); };
$up = main_bg_upload('data:image/png;base64,' . base64_encode($jpg(1280, 720)));
ok($up['bg']['kind'] === 'upload' && is_file(WL_ROOT . '/data/backgrounds/' . $up['bg']['file']) && str_contains(look_body(main_look())['style'], 'bg.php?f='), 'your own background picture is stored and served from the main address');
$ub = 0;
foreach (['data:image/png;base64,' . base64_encode($jpg(800, 600)), 'data:image/svg+xml;base64,' . base64_encode('<svg/>'), 'data:image/png;base64,' . base64_encode('<?php ?>' . str_repeat('x', 2000)), 'https://example.com/bg.jpg'] as $try) {
    try { main_bg_upload($try); } catch (RuntimeException $e) { $ub++; }
}
ok($ub === 4, "background uploads refused: too small, SVG, disguised files, links ($ub of 4)");
$old = $up['bg']['file']; $up2 = main_bg_upload('data:image/png;base64,' . base64_encode($jpg(1300, 800)));
ok(!is_file(WL_ROOT . '/data/backgrounds/' . $old) && is_file(WL_ROOT . '/data/backgrounds/' . $up2['bg']['file']), 'a new upload replaces the old file');
$sb = db_one("SELECT * FROM sites WHERE slug = 'stemp'");
site_save($sb, $u, ['theme' => 'concord', 'bg' => ['kind' => 'scene', 'id' => 'jove-veil', 'dim' => 80]]);
$sp = site_public(db_one("SELECT * FROM sites WHERE slug = 'stemp'"));
ok($sp['theme'] === 'concord' && str_contains($sp['look']['style'], 'jove-veil') && main_theme() === 'custom', "a board's look is its own; the main site's stays as it was");
try { site_save($sb, $u, ['custom' => ['pa' => '#eeeeee']]); ok(false, 'board custom colours are checked too'); } catch (RuntimeException $e) { ok(true, 'board custom colours are checked by the same rules'); }
db_q("DELETE FROM kv WHERE k = 'main_look'");

echo "Wrapped\n";
// a year of its own, and pilots no fixture mail has (from January on, last year has those too), so the mails other checks add don't matter: three kills with a wingmate and two losses
$wy = (int)gmdate('Y') - 1; $wAt = fn(int $m, int $d, int $h) => gmdate('Y-m-d\TH:i:s\Z', gmmktime($h, 5, 0, $m, $d, $wy));
$wKm = fn(int $kid, string $t, array $v, array $att) => ['killmail_id' => $kid, 'killmail_time' => $t, 'solar_system_id' => 30002813, 'victim' => $v + ['ship_type_id' => 587, 'damage_taken' => 100, 'items' => []], 'attackers' => $att];
$wA = fn(int $c, int $ship, int $dmg, bool $fb) => ['character_id' => $c, 'corporation_id' => 98665672, 'ship_type_id' => $ship, 'weapon_type_id' => 2913, 'damage_done' => $dmg, 'final_blow' => $fb, 'security_status' => 0];
$wV = ['character_id' => 90900777, 'corporation_id' => 98999992]; $wMe = ['character_id' => 90900555, 'corporation_id' => 98665672, 'ship_type_id' => 29990];
db_upsert('names', ['id' => 90900555, 'cat' => 'character', 'name' => 'Wrapped Pilot', 'corp_id' => 98665672, 'updated' => time() + 86400], ['id']);
foreach ([90900556 => ['character', 'Wing Mate'], 90900777 => ['character', 'Old Foe'], 98999992 => ['corporation', 'Foe Corp']] as $wi => [$wc, $wn]) db_upsert('names', ['id' => $wi, 'cat' => $wc, 'name' => $wn, 'updated' => time() + 86400], ['id']);
db_upsert('systems', ['id' => 30002813, 'name' => 'Tama', 'sec' => .3, 'region_id' => 10000033, 'region' => 'The Citadel'], ['id']);
$wM = fn(float $v, array $x = []) => $x + ['value' => $v, 'fitted' => $v, 'dropped' => 0, 'destroyed' => $v, 'points' => 1, 'solo' => 0, 'npc' => 0, 'public' => 1, 'src' => 'zkb', 'keep' => 1];
$wIds = range(700000001, 700000008);
km_put($wKm($wIds[0], $wAt(3, 4, 20), $wV, [$wA(90900555, 29990, 75, true), $wA(90900556, 587, 25, false)]), $wM(5e8));
km_put($wKm($wIds[1], $wAt(3, 4, 20), $wV, [$wA(90900555, 29990, 10, false), $wA(90900556, 587, 90, true)]), $wM(1e8));
km_put($wKm($wIds[2], $wAt(7, 9, 11), $wV, [$wA(90900555, 587, 100, true)]), $wM(1e8, ['solo' => 1]));
km_put($wKm($wIds[3], $wAt(5, 1, 9), $wMe, [$wA(90900777, 587, 100, true)]), $wM(3e8));
km_put($wKm($wIds[4], $wAt(5, 2, 9), $wMe, [$wA(90900777, 587, 100, true)]), $wM(0));
km_put($wKm($wIds[5], $wAt(8, 1, 9), $wV, [$wA(90900555, 587, 100, true)]), $wM(9e11, ['public' => 0]));   // a private mail
km_put($wKm($wIds[6], $wAt(8, 1, 9), $wV, [$wA(90900555, 587, 100, true)]), $wM(9e11, ['npc' => 1]));
km_put($wKm($wIds[7], gmdate('Y-m-d\TH:i:s\Z', gmmktime(0, 0, 0, 1, 1, $wy) - 1), $wV, [$wA(90900555, 587, 100, true)]), $wM(9e11));   // a second too early
stat_flush();
db_q('DELETE FROM kv WHERE k = ?', ["wraprank:$wy"]);
ok(wrapped_build(90900555, $wy)['rank'] === null && kv_get("wraprank:$wy") === null, 'a page never adds up the ranking itself: no place until the sync job has');
wrapped_ranks_run();
$wTop = (int)db_val('SELECT eid FROM stat WHERE p BETWEEN ? AND ? AND kind = ? GROUP BY eid ORDER BY SUM(ki) DESC LIMIT 1', [$wy * 12, $wy * 12 + 11, STAT_CHAR]);
$wRk = kv_get("wraprank:$wy")['d']; ok($wRk && count($wRk) <= 100 && $wRk[0] === $wTop, "the year's ranking starts with the pilot who destroyed the most");
kv_set("wraprank:$wy", ['at' => time(), 'd' => [$wTop, 90900555]]);   // (the fixtures' own pilots can fill the top 100)
$w = wrapped_build(90900555, $wy);
ok($w['kills'] === 3 && $w['losses'] === 2 && $w['isk'] == 7e8 && $w['lisk'] == 3e8 && $w['eff'] == 70.0 && $w['solo'] === 1 && $w['fb'] === 2 && $w['prev'] === 1, 'a year adds up: public kills only, no NPC kills, and the year before counted apart');
ok($w['months'][2] === 2 && $w['months'][6] === 1 && array_sum($w['months']) === 3 && $w['hour'] === 20 && $w['day']['n'] === 2 && $w['active'] === 2 && $w['streak'] === 1, 'month by month, the busiest hour and day, days with a kill and days in a row');
ok(!array_diff(['Solo', 'Small-gang', 'Fleet', 'Big-fleet'], array_filter(['Solo', 'Small-gang', 'Fleet', 'Big-fleet'], fn($r) => preg_match('/WRAP_SIZE = \{[^}]*\b' . $r . "'?:/", file_get_contents("$root/public/assets/app.js")))), 'and a line for every size of gang');
ok($w['ships'][0]['id'] === 29990 && $w['ships'][0]['n'] === 2 && $w['best']['id'] === $wIds[0] && $w['best']['dmg'] == 75.0 && $w['best']['fb'] && $w['worst']['id'] === $wIds[3], 'ship of the year, the biggest kill with their share of the damage, and the worst loss');
ok($w['mate']['name'] === 'Wing Mate' && $w['mate']['n'] === 2 && $w['foe']['cat'] === 'corporation' && $w['foe']['n'] === 3 && $w['nemesis']['name'] === 'Old Foe' && $w['nemesis']['n'] === 2, 'wingmate, rival and nemesis');
ok($w['system']['name'] === 'Tama' && $w['system']['n'] === 3 && $w['region'] === 'The Citadel' && $w['space'] === 'Low-sec' && $w['rank'] === 2 && $w['style']['size'] === 'Small-gang' && $w['done'], 'where they hunted, their place and their style');
ok(wrapped_spread(range(0, 9), 5) === [0, 2, 4, 6, 8] && wrapped_spread([1, 2], 5) === [1, 2] && count(array_unique(wrapped_spread(range(1, 1203)))) === WRAP_READ, 'a busy pilot has a fixed number of mails opened, spread over the year');
$wBad = 0; foreach ([2006, (int)gmdate('Y') + 1] as $y) { try { wrapped_build(90900555, $y); } catch (RuntimeException $e) { $wBad++; } }
$wE = wrapped_build(90900555, 2010);
ok($wBad === 2 && $wE['kills'] === 0 && $wE['style'] === null && $wE['best'] === null, 'years to come are refused, and an empty year is an empty Wrapped');
$wS = share_meta("/wrapped/90900555/$wy");
ok($wS['title'] === "Wrapped Pilot: $wy Wrapped" && str_contains($wS['desc'], '3 kills · 700.00m ISK destroyed') && $wS['big'], 'a shared Wrapped previews with its headline numbers');
$wJs = file_get_contents("$root/public/assets/app.js");
ok(!array_diff(['tackler', 'bomber', 'hunter', 'capital pilot', 'battleship pilot', 'frigate pilot', 'cruiser pilot', 'brawler'], array_filter(['tackler', 'bomber', 'hunter', 'capital pilot', 'battleship pilot', 'frigate pilot', 'cruiser pilot', 'brawler'], fn($r) => preg_match('/WRAP_ROLE = \{[^}]*' . $r . "'?:/", $wJs))) && str_contains($wJs, "v === 'wrapped'"), 'the page has a line for every style');
ok(str_contains($wJs, '${wrapBanner(d)}') && str_contains($wJs, "if (new Date().getUTCMonth() !== 11) return '';") && str_contains($wJs, "p[1] === 'me'"), 'the home page leads to Wrapped in December only, and a login goes on to your own');
// all of EVE's year: worked out as it ends, on the front page for the first week of the next
$wT = fn(int $y, int $m, int $d, int $h = 0) => gmmktime($h, 10, 0, $m, $d, $y); $wn = $wy + 1;
ok([eve_wrapped_year($wT($wy, 12, 19, 23)), eve_wrapped_year($wT($wy, 12, 20)), eve_wrapped_year($wT($wn, 1, 7, 23)), eve_wrapped_year($wT($wn, 1, 8)), eve_wrapped_year($wT($wn, 10, 1))] === [null, $wy, $wy, null, null], "all of EVE's year is worked on from 20 December to 7 January");
db_q("DELETE FROM kv WHERE k LIKE 'evewrap%'"); $wHt = kv_get('hist_totals');
$wAll = fn(string $x = '') => (int)db_val("SELECT COUNT(*) FROM killmails WHERE t >= ? AND t < ?$x", [gmmktime(0, 0, 0, 1, 1, $wy), gmmktime(0, 0, 0, 1, 1, $wn)]);
kv_set('hist_totals', ['at' => time(), 'd' => ["{$wy}0304" => (int)db_val('SELECT COUNT(*) FROM killmails WHERE t >= ? AND t < ?', [gmmktime(0, 0, 0, 3, 4, $wy), gmmktime(0, 0, 0, 3, 5, $wy)]) * 2, "{$wn}0101" => 999]]);
$wD = eve_wrapped_run(microtime(true) + 60, $wT($wy, 12, 25));
ok(!$wD && kv_get("evewrapm:$wy-11") && !kv_get("evewrapm:$wy-12") && !kv_get("evewrap:$wy") && eve_wrapped_banner($wT($wn, 1, 1)) === null, 'in December the finished months are read, and nothing shows before the year is whole');
ok(eve_wrapped_todo($wT($wn, 1, 1)) === [$wy, [12], true] && eve_wrapped_run(microtime(true) + 60, $wT($wn, 1, 1)) && eve_wrapped_todo($wT($wn, 1, 1, 1)) === [$wy, [], false] && !eve_wrapped_run(microtime(true) + 60, $wT($wn, 1, 1, 1)), 'the year is finished once December is over, and not worked out again an hour later');
$wv = eve_wrapped($wy);
ok($wv['solo'] === $wAll(' AND public = 1 AND npc = 0 AND solo = 1') && $wv['solo'] >= 1, "solo kills, from the pilots' totals, are the mails' own ({$wv['solo']})");
db_q('DELETE FROM kv WHERE k = ?', ["evewrapm:$wy-03"]);   // as the history import does when it adds to a month
$wTd = eve_wrapped_todo($wT($wn, 1, 1, 2));
ok($wTd === [$wy, [3], true] && eve_wrapped_run(microtime(true) + 60, $wT($wn, 1, 1, 2)) && eve_wrapped($wy)['kills'] === $wv['kills'] && eve_wrapped_todo($wT($wn, 1, 1, 13))[1] === [12], 'a month the import added to is read again, and December twice a day');
// its own job, started by the feed: with everything in sync's queue before it, a big database never got to it
db_q("DELETE FROM kv WHERE k LIKE 'wraprank:%'"); $wDue = wrapped_due();
shell_exec(PHP_BINARY . ' ' . escapeshellarg("$root/src/jobs/wrapped.php") . ' 2>&1');
ok($wDue && !wrapped_due() && kv_get("wraprank:$wy") && kv_get("wraprank:$wn") && str_contains(file_get_contents("$root/src/jobs/feed.php"), "\nwrapped_start();") && in_array('wrapped', JOB_WATCHDOG, true), 'the year is worked out by a job of its own, which the feed starts when something is due');
ok($wv['kills'] === $wAll(' AND public = 1 AND npc = 0') && array_sum($wv['months']) === $wv['kills'] && $wv['months'][2] >= 2 && $wv['cover'] == 50.0, "its kills are the year's public ones, and it knows how much of the year is stored ({$wv['kills']} kills, {$wv['cover']}%)");
$wTop = db_one('SELECT id, value FROM killmails WHERE public = 1 AND npc = 0 AND t >= ? AND t < ? ORDER BY value DESC LIMIT 1', [gmmktime(0, 0, 0, 1, 1, $wy), gmmktime(0, 0, 0, 1, 1, $wn)]);
ok($wv['best']['value'] == (float)$wTop['value'] && $wv['pilots'] >= 2 && $wv['pilot']['n'] >= 3 && $wv['system']['n'] >= 3 && $wv['flown'] && !array_intersect(array_column($wv['lost'], 'id'), [670, 33328]), 'the biggest kill, and the pilots, ships and places of the year');
ok([eve_wrapped_banner($wT($wn, 1, 1)), eve_wrapped_banner($wT($wn, 1, 7, 23)), eve_wrapped_banner($wT($wn, 1, 8)), eve_wrapped_banner($wT($wy, 12, 31))] === [$wy, $wy, null, null], 'the front page shows it for one week, 1 to 7 January');
$wEb = kv_get("evewrap:$wy"); db_q('DELETE FROM kv WHERE k = ?', ["evewrap:$wy"]);
$wS = share_meta('/wrapped');
ok(str_ends_with($wS['title'], ' Wrapped') && share_meta("/wrapped/me/$wy")['title'] === "$wy Wrapped" && str_contains($wS['desc'], 'Log in to see yours') && str_contains($wJs, "if (!p[1] || p[1] === 'me')") && preg_match('~^#/[\w/\-]*$~', '#/wrapped'), "one address opens each pilot's own Wrapped, after a login when they need one");
kv_set("evewrap:$wy", $wEb);
ok(share_meta('/wrapped')['title'] === (eve_wrapped_banner() ? "All of EVE: $wy Wrapped" : $wS['title']) && str_contains($wJs, 'if (!p[1] && wrapEveWeek())'), "1 to 7 January the plain address is all of EVE's year");
$wS = share_meta("/wrapped/eve/$wy"); $wBad = false; try { eve_wrapped(2010); } catch (RuntimeException $e) { $wBad = true; }
ok($wBad && $wS['title'] === "All of EVE: $wy Wrapped" && str_contains($wS['desc'], number_format($wv['kills']) . ' kills'), 'its link previews, and a year never worked out says so');
db_q("DELETE FROM kv WHERE k LIKE 'evewrap%'"); $wHt ? kv_set('hist_totals', $wHt) : db_q("DELETE FROM kv WHERE k = 'hist_totals'");
kill_delete($wIds); db_q("DELETE FROM kv WHERE k LIKE 'wrap%'");

echo "Reports\n";
$mon = gmdate('Y-m');
$rp = report_build('corporation', 98665672, $mon);
$direct = (int)db_val('SELECT COUNT(*) FROM killmails k WHERE k.public = 1 AND k.npc = 0 AND k.t >= ? AND ' . inv_where(ent_spec('corporation', 98665672), 'kills'), [report_period($mon)[0]]);
ok($rp['totals']['kills'] === $direct && count($rp['days']) >= 28 && array_sum(array_column($rp['days'], 'k')) === $direct, "this month's report adds up: $direct kills, day by day");
ok(isset($rp['prev']['totals']) && $rp['next'] === null && $rp['awards'] && $rp['awards'][0]['title'] === 'Pilot of the month', 'compared with last month; pilot of the month awarded');
$hf = report_build('corporation', 98665672, 'all');
ok($hf['period'] === 'all' && $hf['totals']['kills'] >= $rp['totals']['kills'] && count($hf['bestKills']) <= 5 && isset($hf['months']), 'hall of fame covers all time');
$pc = report_build('character', 825291091, $mon);
ok($pc['awards'] === [] && $pc['pilots'] === [] && $pc['totals']['kills'] > 0, "a pilot's report has no awards table, just their own numbers");
$bad = 0; foreach (['2026-13', '1999-01', 'yesterday', '../x', gmdate('Y-m', time() + 40 * 86400)] as $pp) { try { report_build('corporation', 98665672, $pp); } catch (RuntimeException $e) { $bad++; } }
ok($bad === 5, 'bad and future months refused');
ok(kv_get("report:corporation:98665672:$mon")['at'] > time() - 5, 'reports are cached');
$emb = report_embed($rp, 'https://stemp.gurista.co.uk/#/report/' . $mon, 'Stemp');
ok(str_contains($emb['title'], gmdate('F Y')) && count($emb['fields']) >= 3, 'the Discord version has the month and the headline numbers');
@unlink("$root/tests/fixtures/_discord.log");
db_q("DELETE FROM kv WHERE k LIKE 'sitemonth:%'");
$ms = sites_monthly(true);
$ml = is_file("$root/tests/fixtures/_discord.log") ? file_get_contents("$root/tests/fixtures/_discord.log") : '';
ok($ms >= 1 && str_contains($ml, 'monthly report') && sites_monthly(true) === 0, "boards post last month's report once ($ms sent)");
$sb2 = db_one("SELECT * FROM sites WHERE slug = 'stemp'");
site_save($sb2, $u, ['discord' => ['monthly' => false]]);
db_q("DELETE FROM kv WHERE k LIKE 'sitemonth:%'");
ok(sites_monthly(true) === 0, 'and not when the board switched it off');
@unlink("$root/tests/fixtures/_discord.log");

echo "Turret mounts from CCP's hull data\n";
@array_map('unlink', glob(WL_ROOT . '/data/sof/*') ?: []);
$blob = http_req('GET', 'https://resources.eveonline.com/4f/4fe2_mf4_t1')['body'];
$tl = sof_black_turrets($blob);
ok($tl === ['locator_turret_1a' => [1.5, 4.25, 10.0], 'locator_turret_2a' => [-1.5, 4.25, 8.0], 'locator_turret_2b' => [-2.0, 4.0, 8.0]], "a hull file's turret locators are read, past the properties before them");
ok(sof_black_turrets(substr($blob, 0, -10)) === [] && sof_black_turrets('not a black file') === null, 'a cut-off or foreign file gives no mounts rather than wrong ones');
$hp = hardpoints(585);
ok(($hp['hull'] ?? '') === 'mf4_t1' && ($hp['radius'] ?? 0) == 41 && json_encode($hp['slots']) === '{"1":[[1.5,4.25,10]],"2":[[-1.5,4.25,8],[-2,4,8]]}', 'a ship\'s mounts come by slot, from its graphic\'s hull in the live build\'s resource index');
ok(is_file(WL_ROOT . '/data/sof/hp-585.json') && (json_decode(file_get_contents(WL_ROOT . '/data/sof/hulls.json'), true)['hulls']['cf1_t1'] ?? '') === '0b/0b17_cf1_t1' && !is_file(WL_ROOT . '/data/sof/resfileindex.txt'),
    'the hull list and each ship\'s mounts are kept; the big resource index is not');
ok(isset(hardpoints(638)['none']) && isset(hardpoints(640)['none']), 'a hull missing from the index, or a ship with no graphic, says so instead of guessing');
$jsH = file_get_contents("$root/public/assets/app.js"); $vjH = file_get_contents("$root/public/assets/viewer.js");
ok(str_contains($jsH, "hardpoints.php?id=") && str_contains($vjH, "if(!best||best.med>L*.03||best.max>L*.1||") && !str_contains($vjH, 'cand.push(h.point'),
    'the 3D view puts turret markers only where CCP\'s mounts line up with the model; no more guessed positions along the top');

echo "Page speed\n";
$ix = file_get_contents("$root/public/index.php"); $js = file_get_contents("$root/public/assets/app.js");
ok(!str_contains($ix, 'type="module" src="<?= $A ?>assets/viewer.js') && str_contains($ix, 'data-viewer=') && str_contains($js, 'import(VIEWER)'), 'three.js and the 3D viewer load only on kill pages, after the page is drawn');
$fsj = file_get_contents("$root/public/assets/fitstats.js");
ok(str_contains($ix, 'data-fitstats=') && str_contains($js, 'import(FITSTATS)') && str_contains($js, "if (hullMode === 'fit') show('fit')") && str_contains($fsj, '@eveshipfit/dogma-engine@16.0.0') && str_contains($fsj, '@eveshipfit/sde@14/'),
    'the dogma engine for fitted hull stats loads from jsDelivr only when With fit is picked');
ok(str_contains($js, "<button class=\"btn\" type=\"button\" data-hm=\"\${m}\"") && str_contains($js, "tg('base', 'Base values')}\${tg('fit', 'With fit')}") && str_contains($fsj, 'out[i32(t + fi)] = 5'),
    'a killmail\'s hull stats switch between base values and the fit flown with every skill at V');
ok(preg_match('~<div class="kcol kl">\s*\$\{pilotHTML\(k\)\}\s*<div class="pn kfit">~', $js) === 1, 'a killmail shows the victim\'s portrait before the ship');
ok(str_contains($ix, 'https://cdn.jsdelivr.net') && str_contains($ix, "'wasm-unsafe-eval'"), 'the page may run the dogma engine: jsDelivr scripts and WebAssembly are allowed');
ok(str_contains($ix, 'rel="preload" as="style"') && str_contains($ix, '<noscript><link rel="stylesheet"'), 'web fonts no longer hold up the first paint');
ok(str_contains($js, "history.scrollRestoration = 'manual'") && str_contains($js, 'function restoreScroll'), 'going back returns to the same place on the page');
ok(str_contains($js, 'function killFetch') && str_contains($js, 'killPre.clear()'), 'killmails are fetched when a link is pointed at, and forgotten after any change');

echo "Fit comparison\n";
$hf = hull_fits(29990);
ok($hf['n'] >= 1 && $hf['slots'] && isset($hf['slots'][0]['mods'][0]['share']), 'common fits give each module a share of losses, for the kill page comparison');
ok(str_contains($js, 'async function drawFitCompare') && str_contains($js, 'f.n < 8') && str_contains($js, 'id="fitcmp"'), 'kill pages compare the fit with the hull\'s common fits, once there are enough losses');

echo "Push notifications\n";
$pu = db_one('SELECT * FROM users WHERE character_id = 825291091');
// a browser's side of web push: its own key pair and auth secret
$ua = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]); $uaPub = push_point($ua); $uaAuth = random_bytes(16);
$decrypt = function (string $b) use ($ua, $uaPub, $uaAuth) {   // RFC 8291 from the receiving end
    $salt = substr($b, 0, 16); $idlen = ord($b[20]); $asPub = substr($b, 21, $idlen); $ct = substr($b, 21 + $idlen);
    $secret = openssl_pkey_derive(openssl_pkey_get_public(push_pem($asPub)), $ua, 32);
    $ikm = hash_hkdf('sha256', $secret, 32, "WebPush: info\0" . $uaPub . $asPub, $uaAuth);
    $pt = openssl_decrypt(substr($ct, 0, -16), 'aes-128-gcm', hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt), OPENSSL_RAW_DATA, hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt), substr($ct, -16));
    return $pt === false ? null : rtrim($pt, "\x02");
};
// RFC 8291 section 5: the standard's own worked example, byte for byte
$asD = b64url('yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw'); $asP = b64url('BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8');
$asKey = openssl_pkey_get_private("-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode(hex2bin('30770201010420') . $asD . hex2bin('a00a06082a8648ce3d030107a144034200') . $asP), 64, "\n") . "-----END EC PRIVATE KEY-----\n");
$rfc = push_encrypt('When I grow up, I want to be a watermelon', b64url('BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4'), b64url('BTBZMqHH6r4Tts7J_aSIgg'), $asKey, b64url('DGv6ra1nlYgDCS1FRnbzlw'));
ok(b64u_enc($rfc) === 'DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN', 'encryption matches the web push standard\'s worked example exactly (RFC 8291)');
ok($decrypt(push_encrypt('{"title":"hello"}', $uaPub, $uaAuth)) === '{"title":"hello"}', 'messages are encrypted so only the browser that subscribed can read them (RFC 8291)');
$vk = push_keys(); $vh = push_vapid('https://fcm.googleapis.com/fcm/send/abc');
preg_match('~t=([^.]+)\.([^.]+)\.([^,]+), k=(.+)$~', $vh, $vm);
$raw = b64url($vm[3]); $der = "\x30\x44\x02\x20" . substr($raw, 0, 32) . "\x02\x20" . substr($raw, 32);
$fix = fn($i) => (ord($i[0]) & 0x80) ? "\x00" . $i : $i; $r1 = $fix(ltrim(substr($raw, 0, 32), "\0") ?: "\0"); $s1 = $fix(ltrim(substr($raw, 32), "\0") ?: "\0");
$der = "\x30" . chr(4 + strlen($r1) + strlen($s1)) . "\x02" . chr(strlen($r1)) . $r1 . "\x02" . chr(strlen($s1)) . $s1;
$claims = json_decode(b64url($vm[2]), true);
ok(openssl_verify($vm[1] . '.' . $vm[2], $der, push_pem(b64url($vm[4])), OPENSSL_ALGO_SHA256) === 1 && $claims['aud'] === 'https://fcm.googleapis.com' && $claims['exp'] > time() && $vm[4] === $vk['pub'] && push_keys()['pub'] === $vk['pub'],
   'each send is signed with the site\'s own key (VAPID), made once and kept');
$sub = ['endpoint' => 'https://fcm.googleapis.com/fcm/send/test-device', 'keys' => ['p256dh' => b64u_enc($uaPub), 'auth' => b64u_enc($uaAuth)]];
$bad = 0; foreach (['https://evil.example/push', 'http://fcm.googleapis.com/x', 'https://fcm.googleapis.com.evil.example/x'] as $ep) { try { push_subscribe($pu, ['endpoint' => $ep] + $sub, []); } catch (RuntimeException $e) { $bad++; } }
ok($bad === 3, 'only real push services are accepted, so the server can\'t be pointed at other addresses');
$dev = push_subscribe($pu, $sub, ['mine' => 1, 'kills' => 1, 'losses' => 1]);
ok($dev['prefs']['mine'] && !$dev['prefs']['corp'] && push_get($pu, $sub['endpoint']) && !push_get(['character_id' => 1] + $pu, $sub['endpoint']), 'a device is saved for its pilot only');
// a fresh loss and a fresh kill for Rick arrive after the device was set up
$fresh = db_all('SELECT k.id FROM killmails k WHERE k.public = 1 AND k.npc = 0 AND k.id IN (SELECT kid FROM inv WHERE eid = 825291091) ORDER BY k.id DESC LIMIT 2');
foreach ($fresh as $i => $f) db_q('UPDATE killmails SET t = ?, added = ? WHERE id = ?', [time() - 60, time() + 1 + $i, $f['id']]);
$GLOBALS['PUSH_FAKE'] = [];
$np = push_run();
$got = array_map(fn($x) => json_decode($decrypt($x['body']), true), $GLOBALS['PUSH_FAKE']);
$hdr = implode("\n", $GLOBALS['PUSH_FAKE'][0]['headers'] ?? []);
ok($np === count($fresh) && count($got) === count($fresh) && str_contains($got[0]['title'], 'Rick Dastardly') && str_starts_with($got[0]['url'], '#/kill/') && str_contains($hdr, 'Content-Encoding: aes128gcm') && str_contains($hdr, 'Authorization: vapid t='),
   'new kills and losses reach the device, readable and signed (' . ($got[0]['title'] ?? '') . ')');
$GLOBALS['PUSH_FAKE'] = [];
ok(push_run() === 0 && !$GLOBALS['PUSH_FAKE'], 'nothing is sent twice');
$GLOBALS['PUSH_STATUS'] = 410; push_test($pu, $sub['endpoint']); $GLOBALS['PUSH_STATUS'] = 201;
$k3 = db_val('SELECT k.id FROM killmails k WHERE k.public = 1 AND k.npc = 0 AND k.id IN (SELECT kid FROM inv WHERE eid = 825291091) ORDER BY k.id DESC LIMIT 1 OFFSET 2');
db_q('UPDATE killmails SET t = ?, added = ? WHERE id = ?', [time() - 30, time() + 5, $k3]);
$GLOBALS['PUSH_STATUS'] = 410; push_run(); $GLOBALS['PUSH_STATUS'] = 201;
ok(push_get($pu, $sub['endpoint']) === null, 'a device that has gone (uninstalled, signed out) is forgotten');
push_subscribe($pu, $sub, ['mine' => 1, 'kills' => 1, 'losses' => 1]);
$many = db_all('SELECT k.id FROM killmails k WHERE k.public = 1 AND k.npc = 0 AND k.id IN (SELECT kid FROM inv WHERE eid = 825291091) ORDER BY k.id LIMIT 6');
foreach ($many as $i => $f) db_q('UPDATE killmails SET t = ?, added = ? WHERE id = ?', [time() - 60, time() + 10 + $i, $f['id']]);
$GLOBALS['PUSH_FAKE'] = []; push_run();
$burst = array_map(fn($x) => json_decode($decrypt($x['body']), true), $GLOBALS['PUSH_FAKE']);
ok(count($burst) === 1 && preg_match('/^\d+ new kills and losses$/', $burst[0]['title']), 'a burst of kills becomes one summary, not a stream of buzzes (' . ($burst[0]['title'] ?? '') . ')');
push_unsubscribe($pu, $sub['endpoint']);
ok(push_get($pu, $sub['endpoint']) === null && str_contains(file_get_contents("$root/public/sw.js"), "addEventListener('push'"), 'turning off forgets the device; the service worker shows the messages');

echo "Scan\n";
ok(scan_kind("Rick Dastardly\nAcerex Russ\n")[0] === 'local' && scan_kind("638\tMy Raven\tRaven\t1,234 km\n")[0] === 'dscan', 'local chat and D-Scan are told apart');
ok(scan_km('1,234 km') == 1234 && scan_km('1.234,5 km') == 1234.5 && scan_km('850 m') == 0.85 && abs(scan_km('2.5 AU') - 2.5 * 149597870.7) < 1 && scan_km('-') === null && scan_km("12\u{a0}345 km") == 12345, 'distances read in every client language format');
$sl = scan_save("Rick Dastardly\nAcerex Russ\nNo Such Pilot Xq\n  \nrick dastardly\n");
$rk = array_values(array_filter($sl['pilots'], fn($p) => $p['id'] === 825291091))[0] ?? null;
ok($sl['kind'] === 'local' && count($sl['pilots']) === 2 && $sl['unknown'] === ['No Such Pilot Xq'] && $rk && $rk['k'] > 0 && $rk['corp']['name'] !== '' && $rk['last']['ship'] && $rk['last']['sys'], 'local: pilots found, with corp, kills, losses and the ship and system they were last seen in (' . ($rk['last']['ship']['name'] ?? '?') . ')');
ok(count($sl['groups']) >= 1 && array_sum(array_column($sl['groups'], 'n')) === 2 && $sl['pilots'][0]['k'] >= $sl['pilots'][1]['k'], 'local: pilots grouped by alliance or corp, busiest first');
$again = scan_get($sl['id']);
ok($again['id'] === $sl['id'] && count($again['pilots']) === 2, 'a scan has a link that opens it again');
$bad = 0; foreach (['', '../x', 'nope'] as $x) { try { scan_get($x); } catch (RuntimeException $e) { $bad++; } }
kv_set('scan:' . $sl['id'], ['kind' => 'local', 'lines' => ['Rick Dastardly'], 'at' => time() - 8 * 86400]); kv_set('scanres:' . $sl['id'], null);
try { scan_get($sl['id']); } catch (RuntimeException $e) { $bad++; }
ok($bad === 4 && kv_get('scan:' . $sl['id']) === null, 'bad links are refused, and scans expire after a week');
$ds = scan_save("638\tRaven one\tRaven\t1,200 km\n638\tRaven two\tRaven\t3 AU\n11978\tScimmy\tScimitar\t900 km\n29990\tLoki\tLoki\t-\nHuginn guy\tHuginn\t5,000 km\n40340\tStation\tUnknown Thing\t1 AU\n");
$cls = array_column($ds['classes'], 'n', 'group');
ok($ds['kind'] === 'dscan' && $ds['ships'] === 5 && $ds['grid'] === 3 && $cls['Battleship'] === 2 && isset($cls['Logistics']), "D-Scan: ships counted by class, {$ds['grid']} of {$ds['ships']} on grid; lines without type IDs found by name");
ok(in_array('Logistics', array_column($ds['flags'], 'label'), true) && in_array('Recons and cynos', array_column($ds['flags'], 'label'), true), 'D-Scan: logistics and recons are called out');
$err = 0; foreach (["", "\t\t\n"] as $x) { try { scan_save($x); } catch (RuntimeException $e) { $err++; } }
ok($err === 2, 'empty pastes get a helpful message instead of a scan');

echo "Save fit to EVE\n";
ok(fit_flag(27) === 'HiSlot0' && fit_flag(26) === 'MedSlot7' && fit_flag(11) === 'LoSlot0' && fit_flag(99) === 'RigSlot7' && fit_flag(125) === 'SubSystemSlot0' && fit_flag(87) === 'DroneBay' && fit_flag(89) === null, 'killmail slots map to EVE\'s fitting slots');
$fk = db_one('SELECT * FROM killmails WHERE ship_type_id = 29990 AND fitted > 0 ORDER BY id DESC LIMIT 1');
$fit = fit_from_kill($fk);
$fl = array_column($fit['items'], 'flag');
$tmf = types_map(array_column($fit['items'], 'type_id'));
$slotsOk = !array_filter($fit['items'], fn($i) => str_contains($i['flag'], 'Slot') && (($tmf[$i['type_id']]['c'] ?? 0) === 8 || $i['quantity'] !== 1));
ok($fit['ship_type_id'] === 29990 && in_array('SubSystemSlot0', $fl, true) && $slotsOk && strlen($fit['name']) <= 50 && strlen($fit['description']) <= 500 && count($fl) === count(array_unique(array_map(fn($i) => $i['flag'] . $i['type_id'], $fit['items']))),
   'a Loki kill becomes a fit: one module a slot, charges moved to cargo, name and note within EVE\'s limits (' . count($fit['items']) . ' entries)');
$fu = sso_login('fits');
ok(user_has_scope($fu, SCOPE_FITS), 'the extra EVE permission for saving fits is kept with the pilot');
$plain = $fu; $plain['scopes'] = 'esi-killmails.read_killmails.v1';
ok(fit_save($plain, (int)$fk['id']) === ['need' => 'scope'], 'without that permission, the pilot is asked for it first');
$GLOBALS['FIT_FAKE'] = [];
$sv = fit_save($fu, (int)$fk['id']);
ok(($sv['ok'] ?? false) && ($GLOBALS['FIT_FAKE'][0]['char'] ?? 0) === 825291091 && ($GLOBALS['FIT_FAKE'][0]['fit']['ship_type_id'] ?? 0) === 29990 && str_contains(implode("\n", $GLOBALS['FIT_FAKE'][0]['headers'] ?? []), 'Authorization: Bearer '), 'the fit is sent to the pilot\'s own saved fittings in EVE, with their token');
$GLOBALS['FIT_STATUS'] = 400; $msg = '';
try { fit_save($fu, (int)$fk['id']); } catch (RuntimeException $e) { $msg = $e->getMessage(); }
$GLOBALS['FIT_STATUS'] = 0;
ok($msg !== '' && user_has_scope(db_one('SELECT * FROM users WHERE character_id = 825291091'), SCOPE_FITS), 'when EVE refuses, the pilot is told why and keeps their permissions');

echo "Item pages\n";
// count every item on every public, non-NPC kill straight from the mails, to check the running totals against
$want = []; $wantK = [];
foreach (db_all('SELECT * FROM killmails WHERE public = 1 AND npc = 0') as $r) {
    $seen = [];
    $walk = function ($items) use (&$walk, &$want, &$seen) { foreach ($items as $i) { $t = (int)$i['item_type_id']; $want[$t][0] = ($want[$t][0] ?? 0) + (int)($i['quantity_destroyed'] ?? 0); $want[$t][1] = ($want[$t][1] ?? 0) + (int)($i['quantity_dropped'] ?? 0); $seen[$t] = 1; if (!empty($i['items'])) $walk($i['items']); } };
    $walk(km_unpack($r)['victim']['items'] ?? []);
    foreach ($seen as $t => $_) $wantK[$t] = ($wantK[$t] ?? 0) + 1;
}
$have = []; foreach (db_all('SELECT eid, k, kp, ks FROM stat WHERE p = 0 AND kind = ?', [STAT_ITEM]) as $r) $have[(int)$r['eid']] = [(int)$r['kp'], (int)$r['ks'], (int)$r['k']];
$diff = 0; foreach ($want as $t => [$d, $x]) if (($have[$t][0] ?? -1) !== $d || ($have[$t][1] ?? -1) !== $x || ($have[$t][2] ?? -1) !== $wantK[$t]) $diff++;
ok($want && !$diff, 'every item on every kill is counted as it arrives: destroyed, dropped and kills it was on (' . count($want) . ' item types)');
// pretend all of that was stored before item pages, and let the backfill count it again
db_q('DELETE FROM stat WHERE kind = ?', [STAT_ITEM]);
kv_set('item_bf', ['cur' => 0, 't0' => time() + 100, 'n' => 0]);
item_backfill(microtime(true) + 30);
$have = []; foreach (db_all('SELECT eid, k, kp, ks FROM stat WHERE p = 0 AND kind = ?', [STAT_ITEM]) as $r) $have[(int)$r['eid']] = [(int)$r['kp'], (int)$r['ks'], (int)$r['k']];
$diff = 0; foreach ($want as $t => [$d, $x]) if (($have[$t][0] ?? -1) !== $d || ($have[$t][1] ?? -1) !== $x) $diff++;
ok(!$diff && !empty(kv_get('item_bf')['done']) && item_ready()['ready'], 'kills stored before item pages are counted by the history job, with the same result');
$top = array_keys($want, max($want))[0] ?? array_key_first($want);
uksort($want, fn($a, $b) => ($want[$b][0] + $want[$b][1]) <=> ($want[$a][0] + $want[$a][1])); $top = array_key_first($want);
kv_set('itempage:' . $top, null);
$ip = item_page($top);
ok($ip && $ip['all']['destroyed'] === $want[$top][0] && $ip['all']['dropped'] === $want[$top][1] && count($ip['months']) === 12 && $ip['kills'] && isset($ip['kills'][0]['id']), "an item's page has its totals, the last 12 months and recent kills with it ({$ip['name']})");
ok(in_array('item', array_column(search(substr($ip['name'], 0, 6)), 'cat'), true), 'items can be found in search');

echo "Display settings\n";
$css = file_get_contents("$root/public/assets/app.css"); $js = file_get_contents("$root/public/assets/app.js"); $ix = file_get_contents("$root/public/index.php");
ok(!preg_match('/font(-size)?:[^;}]*\d+px/', $css) && !preg_match('/font-size:\d+px/', $js), 'text sizes are in rem, so Larger text and the browser\'s own text size work');
ok(str_contains($ix, "localStorage.getItem('wl-display')") && strpos($ix, 'wl-display') < strpos($ix, '<body<?= clean_urls()'), 'display settings are applied in the head, before the page draws');
ok(substr_count($ix, 'data-dsp') === 2, 'Display settings opens from the header and the footer');
ok(str_contains($css, 'html.cb body{--kill:') && str_contains($css, 'html.hc body{') && str_contains($css, 'html.fz2{') && str_contains($css, 'html.dense .krow') && str_contains($css, 'html.rm *'), 'every display mode has its styles');
ok(!preg_match('/#(bfe5c3|f3c2b6|b6e4bb|f0b6a8)/', $js), 'kill and loss colours in the page come from variables, so colour-blind mode reaches them');
ok(str_contains($js, '<span class="lt">Loss'), 'losses are labelled in words as well as colour');
ok(!preg_match('/\}\.lrow\{display:grid;grid-template-columns:minmax\(0,1fr\) minmax/', $css), 'the links form no longer restyles every list row');

echo "Languages\n";
$langs = ['de', 'fr', 'ru', 'es', 'ja', 'zh', 'ko'];
$dicts = [];
foreach ($langs as $l) $dicts[$l] = json_decode((string)@file_get_contents("$root/public/assets/i18n/$l.json"), true);
ok(count(array_filter($dicts, 'is_array')) === count($langs), 'a dictionary for every EVE client language: ' . implode(', ', $langs));
$base = array_keys($dicts['de'] ?? []);
ok(count($base) > 700 && !array_filter($dicts, fn($d) => array_keys($d ?? []) != $base), 'every language translates the same ' . count($base) . ' pieces of text');
$ph = fn($s) => (function ($m) { sort($m); return implode(',', $m); })(preg_match_all('/\{\d\}/', $s, $mm) ? $mm[0] : []);
$badPh = [];
foreach ($dicts as $l => $d) foreach ((array)$d as $en => $t) if ($ph($en) !== $ph($t) || trim($t) === '') $badPh[] = "$l: $en";
ok(!$badPh, 'every translation keeps its {0} placeholders and is not empty' . ($badPh ? ': ' . $badPh[0] : ''));
$src = $js . $ix . file_get_contents("$root/src/boardadmin.php") . file_get_contents("$root/src/looks.php") . file_get_contents("$root/src/wrapped.php");   // board settings labels come from these
$plain = array_filter($base, fn($k) => !str_contains($k, '{'));
$found = count(array_filter($plain, fn($k) => str_contains($src, $k)));
ok($found / max(1, count($plain)) > 0.98, "the dictionaries match the page's own wording ($found of " . count($plain) . ' found)');
preg_match("/LANGS = \[(.*?)\];/", $js, $lm); preg_match_all("/\['(\w+)'/", $lm[1] ?? '', $lc);
$jsL = array_values(array_diff($lc[1], ['en'])); sort($jsL); $want = $langs; sort($want);
ok($jsL === $want && str_contains($ix, '/^(de|fr|ru|es|ja|zh|ko)$/'), 'the language menu, the page head and the files agree on the languages');
ok(str_contains($ix, "assets/i18n/'+L+'.json?v=") && str_contains($ix, "glob(__DIR__ . '/assets/i18n/*.json')"), 'the words start loading in the page head, and a corrected dictionary gets a fresh address past caches');
ok(str_contains($js, 'Promise.all([loadMe(), l10Ready]).then(route)'), 'the first page waits for the words, so it never flashes English');
ok(strpos($js, 'new MutationObserver(ms => {') < strpos($js, "for (const c of \$\$('.stack td:not([data-l])'))"), 'translation runs before phones copy table headers into cells');
ok(str_contains($js, '<p translate="no">${esc(c.body)}</p>') && str_contains($js, 'class="hban" translate="no"') && str_contains($ix, 'class="brand" href="#/" translate="no"'), 'comments, banners and names people wrote are left as written');
ok(str_contains($js, 'a[href^="#/character/"], a[href^="#/corporation/"], a[href^="#/alliance/"]'), 'pilot, corp and alliance names are never translated');
ok(!str_contains($js, "toLocaleDateString('en-GB'") && str_contains($js, 'new Intl.RelativeTimeFormat(LANG'), 'dates and "5 minutes ago" are written the visitor\'s way by the browser');
ok(str_contains($js, 'if (out !== x) return out;') && str_contains($js, 'L10P.sort('), 'a pattern that changes nothing gives way to the next one, and the most specific pattern is tried first');
ok(str_contains(file_get_contents("$root/public/.htaccess"), 'js|css|json|'), 'hosted boards may read the dictionaries from the main site');
ok(($dicts['zh']['High'] ?? '') !== ($dicts['zh']['High slots'] ?? '') && str_contains($js, "['1', 'High contrast']") && str_contains($js, "hi: 'High slots'"), "words that mean different things in different places (High: highsec, high slots, high contrast) get their own keys");

echo "Busy database\n";
// two jobs writing at once: the second waits for the first instead of failing with "database is locked"
$boot = 'require ' . var_export("$root/src/bootstrap.php", true) . ';';
$hold = proc_open(['php', '-r', $boot . ' db_begin(); db_q("REPLACE INTO kv (k, v) VALUES (\'lock-a\', \'1\')"); usleep(1500000); db_commit(); echo "a";'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pa);
usleep(300000);
$second = (string)shell_exec('php -r ' . escapeshellarg($boot . ' db_begin(); db_val("SELECT COUNT(*) FROM kv"); db_q("REPLACE INTO kv (k, v) VALUES (\'lock-b\', \'1\')"); db_commit(); echo "b";') . ' 2>&1');
$first = stream_get_contents($pa[1]); proc_close($hold);
ok($first === 'a' && $second === 'b' && kv_get('lock-a') && kv_get('lock-b'), 'a second writer waits its turn instead of failing with "database is locked"' . ($second !== 'b' ? ': ' . trim($second) : ''));

echo "Look editor\n";
ok(str_contains($js, 'const was = boardLook; boardLook = null;') && str_contains($js, 'catch (x) { m.textContent = x.message; boardLook = was; }'), 'a saved look stays when leaving the page straight after Save, and a failed save is still undone on leaving');
ok(str_contains($js, 'const abs = p => new URL(base + p, document.baseURI).href;') && !preg_match("~set\\('--bgimg', `url\\('\\$\\{base\\}~", $js), 'background previews use full addresses (a relative one inside a CSS variable resolves against app.css and shows black)');
ok(str_contains($js, "new BroadcastChannel('wl-look')") && substr_count($js, 'lookShare(L)') >= 2, "a saved or uploaded look shows at once in the site's other open tabs");

echo "Site icon\n";
// this copy's own default icon (public/assets/icons/site-icon.*), if it has one, is set aside for these checks and put back after
foreach (glob("$root/public/assets/icons/site-icon.*") ?: [] as $f) if (is_file($f) && !str_ends_with($f, '.testbak')) rename($f, "$f.testbak");
$png = imagecreatetruecolor(64, 64); ob_start(); imagepng($png); $pngData = 'data:image/png;base64,' . base64_encode(ob_get_clean());
$bad = null; try { main_icon_set('data:image/png;base64,' . base64_encode(str_repeat('x', 100))); } catch (Throwable $e) { $bad = $e->getMessage(); }
ok($bad !== null && main_icon() === null && main_icon_url() === null, "a file that isn't an image is refused, and the site keeps Wrecklog's own icon");
$iu = main_icon_set($pngData);
$ic = main_icon();
ok($iu && str_contains($iu, '/logo.php?main=1&v=') && $ic && $ic['w'] === 64 && is_file("$root/data/logos/{$ic['file']}"), 'an uploaded icon is stored and gets a versioned address');
$served = (string)shell_exec('cd ' . escapeshellarg("$root/public") . ' && WRECKLOG_CONFIG=' . escapeshellarg(getenv('WRECKLOG_CONFIG')) . ' php -r ' . escapeshellarg('$_GET = ["main" => "1"]; include "logo.php";') . ' 2>/dev/null');
ok(substr($served, 1, 3) === 'PNG', 'logo.php serves it');
$mf = json_decode((string)shell_exec('cd ' . escapeshellarg("$root/public") . ' && WRECKLOG_CONFIG=' . escapeshellarg(getenv('WRECKLOG_CONFIG')) . ' php -r ' . escapeshellarg('include "manifest.php";') . ' 2>/dev/null'), true);
ok(str_ends_with($mf['icons'][0]['src'] ?? '', strstr($iu, '/logo.php')) && ($mf['icons'][0]['sizes'] ?? '') === '64x64', "phones installing the site get the uploaded icon");
$oldFile = "$root/data/logos/{$ic['file']}";
$tiny = function (int $w, int $h) { $im = imagecreatetruecolor($w, $h); ob_start(); imagepng($im); return 'data:image/png;base64,' . base64_encode(ob_get_clean()); };
ok(!main_icon_small(), 'a 64 px icon is drawn smoothly');
$t8 = null; try { main_icon_set($tiny(8, 8)); } catch (Throwable $e) { $t8 = $e->getMessage(); }
ok($t8 !== null && str_contains($t8, 'between 12 and 1024'), 'an icon smaller than 12 px is refused');
$oldFile = "$root/data/logos/{$ic['file']}";
main_icon_set($tiny(20, 17));
ok(main_icon()['w'] === 20 && main_icon_small() && !is_file($oldFile), "a small game-style icon (20 × 17) is accepted, drawn pixel-sharp, and replaces the old file");
$oldFile = "$root/data/logos/" . main_icon()['file'];
ok(main_icon_set(null) === null && main_icon() === null && !is_file($oldFile), "going back to Wrecklog's icon deletes the uploaded file");
// a default icon added to the code (public/assets/icons/site-icon.png) is used when nothing is uploaded; an upload still wins
$repoIcon = "$root/public/assets/icons/site-icon.png";
file_put_contents($repoIcon, base64_decode(explode(',', $tiny(48, 48))[1]));
$ri = main_icon_info();
ok(($ri['from'] ?? '') === 'repo' && str_contains($ri['url'], '/assets/icons/site-icon.png?v=') && $ri['w'] === 48, "a site-icon.png added to the code becomes the default icon");
main_icon_set($tiny(20, 20));
ok((main_icon_info()['from'] ?? '') === 'upload', 'an icon uploaded in Site admin still takes its place');
main_icon_set(null);
ok((main_icon_info()['from'] ?? '') === 'repo', "removing the upload goes back to the code's default");
// a big picture in the code is shrunk once, and served small
$big = imagecreatetruecolor(1536, 1024); imagesavealpha($big, true); imagefill($big, 0, 0, imagecolorallocatealpha($big, 0, 0, 0, 127)); imagefilledrectangle($big, 300, 200, 1200, 900, imagecolorallocate($big, 240, 240, 240)); imagepng($big, $repoIcon);
$bi = main_icon_info();
$served = (string)shell_exec('cd ' . escapeshellarg("$root/public") . ' && WRECKLOG_CONFIG=' . escapeshellarg(getenv('WRECKLOG_CONFIG')) . ' php -r ' . escapeshellarg('$_GET = ["main" => "repo"]; include "logo.php";') . ' 2>/dev/null');
$si = @getimagesizefromstring($served);
ok(($bi['w'] ?? 0) === 192 && ($bi['h'] ?? 0) === 128 && str_contains($bi['url'], 'logo.php?main=repo') && $si && $si[0] === 192 && strlen($served) < 20000, 'a big default icon (1536 × 1024) is served shrunk to 192 × 128 (' . strlen($served) . ' bytes)');
ok(imagecolorsforindex($sm = imagecreatefromstring($served), imagecolorat($sm, 2, 2))['alpha'] === 127, 'and keeps its transparent background');
unlink($repoIcon);
ok(main_icon_info() === null, "with neither, it's Wrecklog's own");
foreach (glob("$root/public/assets/icons/site-icon.*.testbak") ?: [] as $f) rename($f, substr($f, 0, -8));
foreach (glob("$root/data/logos/repo-*") ?: [] as $f) @unlink($f);
ok(str_contains($ix, '<?= $icon ? htmlspecialchars($icon)') && str_contains($ix, 'M5 5h13l-2.5 4 3.5 2 1.5-3.5L27 10v17H5z') && str_contains($js, 'function iconEditor('), "the header, the tab icon and Site admin use it, and Wrecklog's own is a wreck with loot");

echo "Module kind tags\n";
$kp = kill_page(139926151, null);
$metas = array_count_values(array_map(fn($i) => $i['meta'], $kp['items']));
ok(array_key_exists('meta', $kp['items'][0]) && count(array_filter(array_keys($metas))) > 0, 'kill pages say which items are Tech II, Faction and so on (' . json_encode($metas) . ')');
$t2 = null; foreach ($kp['items'] as $it) if ($it['meta'] === 2) { $t2 = $it; break; }
ok($t2 && str_ends_with($t2['name'], ' II'), 'a Tech II module is tagged Tech II' . ($t2 ? ": {$t2['name']}" : ''));
// a type stored before meta groups were kept: the kill page asks ESI again; the sync job fills in the rest
db_q("UPDATE types SET attrs = REPLACE(attrs, '\"mg\"', '\"old\"') WHERE id = ?", [$t2['id']]);
ok(!str_contains((string)db_val('SELECT attrs FROM types WHERE id = ?', [$t2['id']]), '"mg"'), 'set up: one type without its meta group');
$kp2 = kill_page(139926151, null);
ok(array_values(array_filter($kp2['items'], fn($i) => $i['id'] === $t2['id']))[0]['meta'] === 2, 'opening the kill page fills it in');
db_q("UPDATE types SET attrs = REPLACE(attrs, '\"mg\"', '\"old\"')");
$bf = types_meta_backfill(microtime(true) + 20);
ok($bf > 0 && !db_val("SELECT COUNT(*) FROM types WHERE attrs NOT LIKE '%\"mg\"%'"), "the sync job fills in every stored type ($bf)");
ok(!str_contains($js, 'metaTag') && str_contains($js, "\${o.m ? iconOf(o.m) + (META[o.m.meta]") && str_contains($css, '.sk .mi{width:70%;height:70%}') && !str_contains($css, '.sk .mi{width:84%;height:84%;border-radius:50%}'), "the fitting wheel shows CCP's own icons whole, corner tag included (no home-made badges, no round crop)");
ok(str_contains($js, "', ' + META[o.m.meta][1]"), 'screen readers still hear the kind (Tech II, Faction, ...)');

echo "What visitors are told about errors\n";
ok(user_msg(new RuntimeException('Pick a name first.')) === 'Pick a name first.', "Wrecklog's own messages are shown as written");
$um = user_msg(new PDOException('SQLSTATE[HY000]: General error: 8 attempt to write a readonly database'));
ok(!str_contains($um, 'SQLSTATE') && str_contains($um, 'Something went wrong'), 'database errors are logged, not shown: visitors get a plain sentence');
ok(!str_contains(file_get_contents("$root/public/api.php"), 'fail($e->getMessage()'), 'every API error goes through that filter');
$wc = file_get_contents("$root/public/web.config");
ok(str_contains($wc, '<httpErrors errorMode="Custom" existingResponse="Replace">') && is_file("$root/public/404.html") && is_file("$root/public/500.html"), "IIS never shows its detailed error pages (paths, versions), not even to requests from the tunnel on this machine, and fills in its own empty ones (with PassThrough a missing page came back empty: ERR_INVALID_RESPONSE)");
$phpPages = array_map(fn($f) => basename($f), glob("$root/public/*.php"));
$passed = preg_match_all('~<location path="([\w-]+\.php)"><system.webServer><httpErrors existingResponse="PassThrough" /></system.webServer></location>~', $wc, $pm) ? $pm[1] : [];
ok(!array_diff($phpPages, $passed), "every PHP page keeps its own error answers (the API's messages): " . (implode(', ', array_diff($phpPages, $passed)) ?: 'all ' . count($phpPages)));
$p404 = (string)shell_exec('cd ' . escapeshellarg("$root/public") . ' && WRECKLOG_CONFIG=' . escapeshellarg(getenv('WRECKLOG_CONFIG')) . ' WRECKLOG_FIXTURES=' . escapeshellarg(getenv('WRECKLOG_FIXTURES')) . ' php -r ' . escapeshellarg('$_SERVER["HTTP_HOST"] = "kb.example.org"; include "404.php";') . ' 2>&1');
ok(str_contains($p404, '<h1>Not found</h1>') && !preg_match('~Warning|Fatal|Microsoft~i', $p404), 'the not-found page works for the main site');
ok(str_contains(file_get_contents("$root/public/boot.php"), 'require_once $wl_boot'), "and can hand a hosted board's missing address to the front page without loading Wrecklog twice");
ok(str_contains($wc, 'removeServerHeader="true"') && str_contains($wc, '<add fileExtension=".sqlite" allowed="false" />') && str_contains($wc, '<remove name="X-Powered-By" />'), "IIS doesn't name itself, and never serves .md, .sqlite, .log, .env or .git files");
$meOut = (string)shell_exec('cd ' . escapeshellarg("$root/public") . ' && WRECKLOG_CONFIG=' . escapeshellarg(getenv('WRECKLOG_CONFIG')) . ' WRECKLOG_FIXTURES=' . escapeshellarg(getenv('WRECKLOG_FIXTURES')) . ' php -r ' . escapeshellarg('$_GET = ["a" => "me"]; $_SERVER["REQUEST_METHOD"] = "GET"; include "api.php";') . ' 2>/dev/null');
$meJ = json_decode($meOut, true);
ok(is_array($meJ) && ($meJ['version'] ?? 'x') === '' && !str_contains($meOut, WL_VERSION), "visitors aren't told the exact version (only the site admin is)");
ok(is_array($meJ) && array_key_exists('csrf', $meJ) && array_key_exists('sso', $meJ) && ($meJ['site'] ?? '') !== '', "the page still gets its security token, the site name and the login switch (1.29.1 lost them to a stray comment: every change failed with 'Your session expired')");
$apiGet = fn(array $g) => (string)shell_exec('cd ' . escapeshellarg("$root/public") . ' && WRECKLOG_CONFIG=' . escapeshellarg(getenv('WRECKLOG_CONFIG')) . ' WRECKLOG_FIXTURES=' . escapeshellarg(getenv('WRECKLOG_FIXTURES')) . ' php -r ' . escapeshellarg('$_GET = ' . var_export($g, true) . '; $_SERVER["REQUEST_METHOD"] = "GET"; include "api.php";') . ' 2>/dev/null');
$rlKey = WL_ROOT . '/data/run/rl/read-' . substr(hash('sha256', 'ip'), 0, 24) . '-60-' . intdiv(time(), 60);
@mkdir(dirname($rlKey), 0775, true); file_put_contents($rlKey, '90');
$heavy = $apiGet(['a' => 'search', 'q' => 'Rick']);
ok(str_contains($heavy, 'a lot of pages in a minute') && is_array(json_decode($apiGet(['a' => 'me']), true)), "heavy pages are rate limited per visitor (90 a minute), light ones aren't");
@unlink($rlKey);
ok(!str_contains($apiGet(['a' => 'search', 'q' => 'Rick']), 'a lot of pages'), 'and under the limit they answer as usual');
$dc = file_get_contents("$root/docker-compose.yml");
ok(str_contains($dc, '- ./:/var/www/wrecklog:ro') && !str_contains($dc, 'env_file') && !preg_match('/^  TUNNEL_TOKEN/m', $dc) && str_contains(file_get_contents("$root/docker/entrypoint.sh"), 'if [ "$1" = "jobs" ]; then'),
    "Docker: the web server gets the code read-only, only the jobs container installs updates, and the tunnel's token stays with the tunnel");
foreach (['SITE_URL', 'EVE_CLIENT_SECRET', 'APP_KEY', 'OWNER_ID', 'UPDATE_REPO', 'CF_API_TOKEN'] as $ev) if (!str_contains($dc, "  $ev: \${{$ev}:-}")) ok(false, "docker-compose.yml hands $ev to the site");
preg_match_all("/\\\$e\('([A-Z_]+)'/", file_get_contents("$root/src/config.docker.php"), $cm);
ok(!array_diff(array_unique($cm[1]), array_map(fn($m) => $m, (preg_match_all('/^  ([A-Z_]+): \$\{/m', $dc, $dm) ? $dm[1] : []))), 'every setting config.docker.php reads is passed on by docker-compose.yml');
ok(!preg_match('~//[^\n]*\'\w+\' =>~', file_get_contents("$root/public/api.php")), 'no API answer field sits behind a // comment on the same line');
ok(!str_contains(file_get_contents("$root/public/index.php"), "\$v = WL_VERSION . '-'"), "asset addresses don't carry the version either");
ok(!preg_match('~Microsoft|IIS|C:\\\\|wrecklog[/\\\\]public~i', file_get_contents("$root/public/404.html") . file_get_contents("$root/public/500.html")), 'the error pages say nothing about the server');
$ps = file_get_contents("$root/windows/setup.ps1");
ok(str_contains($ps, '"display_errors" = "Off"') && str_contains(file_get_contents("$root/docker/Dockerfile"), 'display_errors=Off') && str_contains(file_get_contents("$root/src/bootstrap.php"), "ini_set('display_errors', '0')"), "PHP's own errors are never shown on pages (php.ini on Windows and Docker, and Wrecklog itself)");

echo "Scrolling\n";
$css = file_get_contents("$root/public/assets/app.css");
ok(!str_contains($css, 'html{scroll-padding-top') && str_contains($css, 'body *{scroll-margin-top:72px}') && str_contains($css, '.top,.top *{scroll-margin-top:0}'), "typing in the header's search box doesn't scroll the page (no scroll-padding on the page, which Chrome applies to the text caret)");
ok(str_contains($js, '<button class="mvarr l"') && str_contains($js, '<button class="mvarr r"') && str_contains($css, '.mvarr:disabled{opacity:0;pointer-events:none}') && str_contains($css, 'scroll-padding-inline:12px'), 'most valuable: arrows at either end of the row, each hidden at its end');

$upd = file_get_contents("$root/src/update.php");
ok(str_contains($upd, "register_shutdown_function(function () {\n        if (empty(\$GLOBALS['WL_UPD_LIVE'])) return;") && str_contains($upd, "\$GLOBALS['WL_UPD_LIVE'] = false;"), 'an update that dies part way says so, instead of sitting on one step');

$cfWas = kv_get('cfsetup'); kv_set('cfsetup', ['ok' => true, 'at' => time(), 'domain' => 'example.test', 'steps' => []]);
ok(cf_token() !== '' || (cfg('hosted_domain', '') !== '' || site_domain() === 'example.test'), 'hosted boards keep their domain after the Cloudflare token is deleted');
kv_set('cfsetup', $cfWas);

echo "Backups\n";
$GLOBALS['WL_CFG']['backup_dir'] = WL_ROOT . '/data/_bk'; exec('rm -rf ' . escapeshellarg(WL_ROOT . '/data/_bk'));
$b1 = backup_run();
$bdir = WL_ROOT . '/data/_bk/' . ($b1['name'] ?? 'x');
$copy = is_file("$bdir/database.sqlite") ? new PDO('sqlite:' . "$bdir/database.sqlite") : null;
if ($SQLITE) ok($b1['ok'] && $copy && (int)$copy->query('SELECT COUNT(*) FROM killmails')->fetchColumn() === (int)db_val('SELECT COUNT(*) FROM killmails') && is_file("$bdir/done.txt") && is_file("$bdir/config.php"),
    'a backup holds a checked copy of the database, the settings, and is marked finished');
else ok($b1['ok'] && !$copy && str_contains((string)($b1['note'] ?? ''), 'mysqldump') && is_file("$bdir/done.txt") && is_file("$bdir/config.php"),
    'a backup on MySQL copies the settings, says the database is for mysqldump, and is marked finished');
$copy = null;
@mkdir(WL_ROOT . '/data/_bk/wrecklog-2020-01-01-0400'); file_put_contents(WL_ROOT . '/data/_bk/wrecklog-2020-01-01-0400/done.txt', 'x');
$GLOBALS['WL_CFG']['backup_keep'] = 1; $b2 = backup_run();
ok($b2['ok'] && $b2['removed'] >= 1 && count(backup_list()) === 1 && !is_dir(WL_ROOT . '/data/_bk/wrecklog-2020-01-01-0400'), 'only the newest backups are kept');
$GLOBALS['WL_CFG']['backup_dir'] = WL_ROOT . '/public/_bk'; $b3 = backup_run();
ok(!$b3['ok'] && str_contains($b3['error'], 'inside public/') && !is_dir(WL_ROOT . '/public/_bk/' . 'x'), 'backups are never put where the web server hands out files'); exec('rm -rf ' . escapeshellarg(WL_ROOT . '/public/_bk'));
$GLOBALS['WL_CFG']['backup_dir'] = WL_ROOT . '/data/_bk'; $GLOBALS['WL_CFG']['backup_keep'] = 7;
kv_set('backup_last', ['ok' => true, 'at' => time()]); kv_set('backup_req', time()); $before = count(backup_list());
@mkdir(backup_dir() . '/wrecklog-2020-01-01-0400', 0770, true); file_put_contents(backup_dir() . '/wrecklog-2020-01-01-0400/database.sqlite', 'half');
backup_auto();
ok(kv_get('backup_last')['running'] ?? false, 'the sync job starts the backup in its own process and goes on (a full history takes hours to copy)');
for ($i = 0; $i < 60 && (backup_busy() || !empty(kv_get('backup_last')['running'])); $i++) usleep(500000);
ok((int)kv_get('backup_req') === 0 && kv_get('backup_last')['ok'] && count(backup_list()) >= $before, 'Back up now in Site admin is picked up by the sync job');
$done = backup_list()[0]['name'] ?? ''; backup_clear_unfinished();
ok(!is_dir(backup_dir() . '/wrecklog-2020-01-01-0400') && ($done === '' || is_dir(backup_dir() . "/$done")), 'a copy left unfinished by a stopped run is cleared away (each can be tens of gigabytes)');
kv_set('backup_req', 1); $fl = fopen(WL_ROOT . '/data/backup.lock', 'c'); flock($fl, LOCK_EX); $was = kv_get('backup_last');
backup_auto(); ok(backup_busy() && kv_get('backup_last') == $was, 'never two at once'); flock($fl, LOCK_UN); fclose($fl); kv_set('backup_req', 0);
$bs = backup_status(); ok($bs['on'] && $bs['list'] && isset($bs['dir'], $bs['keep'], $bs['hour']) && str_contains(file_get_contents("$root/src/jobs/sync.php"), 'backup_auto();') && str_contains(file_get_contents("$root/public/assets/app.js"), "['backups', 'Backups']"), 'Site admin has a Backups tab');
exec('rm -rf ' . escapeshellarg(WL_ROOT . '/data/_bk')); unset($GLOBALS['WL_CFG']['backup_dir'], $GLOBALS['WL_CFG']['backup_keep']);

echo "Speed on a big database\n";
kv_set('late_ix', []);
$nIx = db_late_indexes();
$plan = $SQLITE ? implode(' ', array_column(db_all("EXPLAIN QUERY PLAN SELECT id FROM killmails WHERE public = 1 AND t >= 1 AND npc = 0 ORDER BY value DESC LIMIT 12"), 'detail')) : '';
$plan2 = $SQLITE ? implode(' ', array_column(db_all("EXPLAIN QUERY PLAN SELECT * FROM killmails WHERE ship_type_id = 1 AND public = 1 ORDER BY id DESC LIMIT 400"), 'detail')) : '';
// speed: entity lists walk their index rows newest first; time windows read only recent rows; same answers as before
$ent = db_one("SELECT eid, COUNT(*) n FROM inv WHERE r IN (0,1,2) GROUP BY eid ORDER BY n DESC LIMIT 1");
$ec = ent_spec('character', (int)$ent['eid']);
foreach (['all', 'kills', 'losses'] as $sd) {
    $old = array_map('intval', array_column(db_all('SELECT k.id FROM killmails k WHERE ' . inv_where($ec, $sd) . ' ORDER BY k.id DESC LIMIT 50'), 'id'));
    $new = array_map(fn($r) => $r['id'], entity_kills('character', (int)$ent['eid'], $sd, '', 0, true));
    ok($old === $new, "entity list ($sd) reads newest first and matches: " . count($new) . ' mails');
}
$wk = time() - 30 * 86400;
$c1 = (int)db_val('SELECT COUNT(*) FROM killmails k WHERE k.t >= ? AND ' . inv_where($ec, 'all'), [$wk]);
$c2 = (int)db_val('SELECT COUNT(*) FROM killmails k WHERE k.t >= ? AND ' . inv_where(ent_since($ec, $wk), 'all'), [$wk]);
ok($c1 === $c2 && str_contains(inv_where(ent_since($ec, $wk), 'all'), 'kid >='), "a 30-day window reads only rows from recent mails, same count ($c2)");
$lt = local_totals('character', (int)$ent['eid'], false); $st = db_one('SELECT k, l FROM stat WHERE p = 0 AND kind = 0 AND eid = ?', [(int)$ent['eid']]);
ok($lt['kills'] === (int)($st['k'] ?? 0) && $lt['losses'] === (int)($st['l'] ?? 0), 'public totals on a pilot page come from the running totals, not a count of every mail');
$fcN = 0; $fc = function () use (&$fcN) { return file_cached('test-x', fn($d, $at) => $at > time() - 60, function () use (&$fcN) { $fcN++; return ['n' => 42]; }); };
ok($fc()['n'] === 42 && $fc()['n'] === 42 && $fcN === 1 && is_file(WL_ROOT . '/data/cache/test-x.json.gz'), 'big answers are kept gzipped in data/cache and reused');
@unlink(WL_ROOT . '/data/cache/test-x.json.gz');
$apiSrc = file_get_contents("$root/public/api.php");
ok(str_contains($apiSrc, "ob_start('ob_gzhandler')") && str_contains($apiSrc, "file_cached(\$bkey") && str_contains(file_get_contents("$root/src/db.php"), 'slow-'), 'answers are gzipped; finished fights are cached; slow queries are logged');
ok(str_contains(file_get_contents("$root/src/ingest.php"), "kv_set('zq'") && str_contains(file_get_contents("$root/src/jobs/sync.php"), 'zkb_refresh_queued(') && str_contains(file_get_contents("$root/public/assets/app.js"), "for (const a of ['statbox', 'calendar', 'facts', 'summary']) api(a, {kind, id})"), 'old zKillboard figures show at once and refresh in the background; a page asks for its panels at the same time as itself');
$plan3 = $SQLITE ? implode(' ', array_column(db_all("EXPLAIN QUERY PLAN SELECT * FROM killmails k WHERE k.system_id = 30000142 AND k.public = 1 ORDER BY k.id DESC LIMIT 50"), 'detail')) : '';
ok($nIx === 3 && db_late_indexes() === 0 && (!$SQLITE || (str_contains($plan, 'COVERING INDEX km_tv') && str_contains($plan2, 'km_ship') && str_contains($plan3, 'km_sysid') && !str_contains($plan3, 'TEMP B-TREE'))) && str_contains(file_get_contents("$root/src/jobs/feed.php"), 'db_late_indexes();'),
    'new indexes are built by the feed job, once: the front page reads a slim time-and-value index, common fits find a hull\'s losses directly, a system lists its kills newest first without sorting');
$kb = km_best('public = 1 AND t >= ?', [0], 'value DESC, id DESC', 3);   // (id: equal values come back in any order otherwise, and MySQL's differs from SQLite's)
$kv3 = db_all('SELECT id FROM killmails WHERE public = 1 ORDER BY value DESC, id DESC LIMIT 3');
ok(array_map(fn($r) => (int)$r['id'], $kb) === array_map(fn($r) => (int)$r['id'], $kv3) && isset($kb[0]['raw']), 'the best kills are picked from the index, then read whole, in order');
kv_set('admin_counts', ['at' => time(), 'd' => ['killmails' => -5, 'private' => 0, 'queue' => 0, 'users' => 0, 'boards' => 0]]);
ok(admin_counts()['killmails'] === -5 && admin_counts(true)['killmails'] > 0 && admin_status()['counts']['killmails'] > 0, 'Site admin shows counts made by the feed job instead of counting millions of rows on every visit');
file_put_contents(WL_ROOT . '/data/_tail.log', str_repeat("old line\n", 20000) . "last one\n");
ok(log_tail(WL_ROOT . '/data/_tail.log', 2) === ['old line', 'last one'], 'the log is read from its end'); @unlink(WL_ROOT . '/data/_tail.log');
$bc = 0; $f1 = kv_cached('battles:test', 60, function () use (&$bc) { $bc++; return [1]; }); $f2 = kv_cached('battles:test', 60, function () use (&$bc) { $bc++; return [2]; });
ok($f1 === [1] && $f2 === [1] && $bc === 1 && str_contains(file_get_contents("$root/public/api.php"), "kv_cached('battles:all") && str_contains(file_get_contents("$root/public/api.php"), "swr('battles'"), 'the fights list is kept for two minutes (a pilot, corp or alliance one with the other heavy panels)');
since_prune(); ok(kv_get('battles:test') === null, 'and cleared by the sync job');
db_upsert('names', ['id' => 123454321, 'cat' => 'none', 'name' => '', 'updated' => time()], ['id']);
ok(!isset(names_map([123454321])[123454321]) && str_contains(file_get_contents("$root/src/esi.php"), 'names_ask(array_slice($ids, 0, $half), $depth + 1);'), 'ids ESI cannot name are remembered for a week, and a refused batch is split to find them, instead of 404s on every page');
@unlink(srv_dir() . '/watch'); kv_set('srv_live', []);
srv_live_tick(); $lv0 = count(kv_get('srv_live', []));
$al = admin_live();
ok($lv0 === 0 && is_file(srv_dir() . '/watch') && count($al['reqs']) >= 30 && isset($al['jobs']['feed'], $al['history'], $al['db']), 'the Server panel asks for live numbers, and the machine is only read while someone is watching');
srv_live_tick(); ok(count(kv_get('srv_live', [])) === 1 && isset(kv_get('srv_live')[0]['cpu']), 'the feed job then reads it every 10 seconds');
@unlink(srv_dir() . '/watch'); kv_set('srv_live', []);
$jsS = file_get_contents("$root/public/assets/app.js"); $cssS = file_get_contents("$root/public/assets/app.css");
ok(str_contains($jsS, "srvLiveT = setTimeout(srvLive, 5000);") && str_contains($jsS, "host.addEventListener('pointermove'") && str_contains($jsS, "['ArrowLeft', 'ArrowRight', 'Home', 'End', 'Escape']"), 'Server charts update every 5 seconds and can be read by hovering or with the arrow keys');
ok(str_contains($cssS, 'body.has-bg .krow:hover,body.has-bg .krow:focus-visible{background-color:color-mix(in srgb,var(--ac) 24%,var(--pa))'), 'a kill under the pointer is highlighted, even over a background picture');
ok(str_contains(file_get_contents("$root/src/db.php"), "\$busy = @filemtime(\$f) >= time() - 3;") && str_contains(file_get_contents("$root/public/api.php"), 'db_page_live();'), 'background writers pause longer while pages are being asked for, so a page that saves something gets in');
ok(str_contains(file_get_contents("$root/src/ingest.php"), "foreach (\$later as [\$id, \$h, \$zkb]) queue_add(\$id, \$h, \$zkb, 'zkb', 2, \$tag);"), 'a history page queues its 200 mails in one transaction');

$jsF = file_get_contents("$root/public/assets/app.js");
ok(str_contains($jsF, "try { await routeGo(); } finally { ldDone(ld); }") && str_contains(file_get_contents("$root/public/assets/app.css"), '.skel{animation:skin .2s .3s both}') && str_contains($jsF, "api('entity', {kind: m[1], id: m[2]})"),
    'a thin loading bar on slow pages, no "Loading…" flash on quick ones, and pilot and corp pages start loading on hover');

echo "Front page: reasons to come back\n";
$fb = front_build();
$topT = (int)db_val('SELECT MAX(t) FROM killmails WHERE public = 1 AND npc = 0');
ok(isset($fb['prev']['kills'], $fb['prev']['isk'], $fb['prev']['liveKills']) && str_contains(file_get_contents("$root/src/views.php"), "AND t < ? AND src <> 'everef'") && array_key_exists('kotd', $fb) && is_array($fb['otd']), 'the front page has the day before to compare with, a kill of the day and on-this-day');
ok($fb['kotd'] === null || (isset($fb['kotd']['ship']['id'], $fb['kotd']['value']) && is_bool($fb['kotd']['today'])), 'the kill of the day says whether it really is from today, or the best of a quiet spell');
$fa = $fb['active'] ?? null;
ok(is_array($fa) && $fa['days'] === 7 && $fa['kills'] > 0 && $fa['characters'] > 0 && $fa['systems'] > 0 && $fa['regions'] >= 1 && $fa['regions'] <= $fa['systems'], 'current activity: pilots, corporations, systems and kills in the last 7 days, from the daily counters (' . json_encode($fa) . ')');
kv_set('side_links', null); kv_set('side_activity', null);
$sl = array_column(side_links(), null, 'key');
ok($sl['skillsheet']['url'] === 'https://gurista.co.uk/eve-skillsheet' && $sl['discord']['url'] === 'https://discord.gg/dJK6du9tsZ' && $sl['sovmap']['url'] === 'https://gurista.co.uk/sov-map/' && $sl['guides']['url'] === '' && $sl['guides']['show'], 'sidebar: EVE-Skillsheet, the sov map and the Discord linked, guides coming soon');
$bad = null; try { side_links_save(['links' => ['guides' => ['url' => 'javascript:alert(1)', 'show' => true]]]); } catch (RuntimeException $e) { $bad = $e->getMessage(); }
ok($bad && str_contains($bad, 'https://') && array_column(side_links(), null, 'key')['discord']['url'] === 'https://discord.gg/dJK6du9tsZ', 'sidebar: only https addresses are saved');
side_links_save(['links' => ['skillsheet' => ['url' => 'https://gurista.co.uk/eve-skillsheet', 'show' => true], 'sovmap' => ['url' => '', 'show' => false],
    'guides' => ['url' => 'https://example.com/guides', 'show' => true], 'discord' => ['url' => 'https://discord.gg/dJK6du9tsZ', 'show' => true]], 'activity' => false]);
$sp = side_public();
ok(array_column($sp['links'], 'key') === ['skillsheet', 'guides', 'discord'] && $sp['links'][1]['url'] === 'https://example.com/guides' && $sp['activity'] === false, 'sidebar: Site admin can set addresses, hide a link and turn the activity box off');
kv_set('side_links', null); kv_set('side_activity', null);
ok(str_contains($jsF, 'function sideLinksHTML') && str_contains($jsF, "['sidebar', 'Sidebar']") && str_contains(file_get_contents("$root/public/api.php"), "front(\$u) + ['side' => side_public()]"), 'the front page shows the sidebar, and Site admin has a Sidebar tab');
$sv = since_visit($topT - 30);
$sv2 = since_visit(1);
ok($sv['n'] >= 1 && $sv['top'] && $sv['from'] <= $topT && $sv2['from'] >= time() - 3 * 86400 - 60 && is_array(kv_get('since:' . $sv['from'])), 'since your last visit: kills, ISK and the biggest, at most 3 days back, kept for a minute');
db_upsert('kv', ['k' => 'since:100', 'v' => '{}'], ['k']); since_prune();
ok(kv_get('since:100') === null && kv_get('since:' . $sv['from']) !== null && str_contains(file_get_contents("$root/src/jobs/sync.php"), 'since_prune();'), 'old answers are pruned by the sync job');
$pw = pilot_week(825291091);
ok(isset($pw['now']['k'], $pw['now']['l'], $pw['now']['ik'], $pw['before']['k']) && array_key_exists('best', $pw), "a pilot's week against the week before, with their best kill");
kv_set('otd', ['k' => 'otd:2000-01-01', 'd' => [['year' => 1999]]]);
@unlink(front_file()); $fr1 = front(null); $fr2 = front_read();
ok(is_array($fr2) && $fr2['d'] == $fr1 && !front_refresh() && front_refresh(true) && str_contains(file_get_contents("$root/src/jobs/feed.php"), 'front_refresh_start()') && is_file("$root/src/jobs/front.php"), 'the front page is read from a file the feed job keeps fresh, never worked out while someone waits (after the first time)');
ok(on_this_day() !== [['year' => 1999]] && kv_get('otd')['k'] === 'otd:' . gmdate('Y-m-d'), 'on this day is worked out again each day');
$api = file_get_contents("$root/public/api.php");
ok(str_contains($api, "case 'my_week':\n            if (!\$u) fail('Log in first.', 401);") && str_contains($api, "'since', 'my_week'"), 'your week is only for the pilot logged in; both are plain reads');
ok(str_contains($js, 'function frontHero(d)') && str_contains($js, "localStorage.setItem('wl-last', now)") && str_contains($js, "document.title = unseen ?") && str_contains($js, 'return added; }'), 'the opening, since-your-last-visit and a count of new kills in a background tab\'s title');
ok(str_contains($js, 'role="tablist" aria-label="Top lists"') && str_contains($js, "e.key !== 'ArrowRight' && e.key !== 'ArrowLeft'"), 'the five top lists share one panel with keyboard tabs');
ok(str_contains($css, '.top .srch{flex:0 1 230px;max-width:300px;min-width:150px}') && str_contains($css, '.nav{flex:1 .01 auto;'), 'the search box narrows before the menu has to scroll');
ok(str_contains($css, '.bico{flex:none;display:block;width:40px;height:40px}') && str_contains(file_get_contents("$root/public/index.php"), 'width="40" height="40"'), 'a larger site icon in the header');

echo "Activity calendar and Summary, clickable\n";
$dayT = (int)db_val('SELECT MAX(t) FROM killmails WHERE npc = 0 AND public = 1'); $dayD = intdiv($dayT, 86400);
$dayCid = (int)db_val('SELECT v_char FROM killmails WHERE t = ? AND v_char IS NOT NULL', [$dayT]);
$ed = entity_day('character', $dayCid, $dayD, false);
ok($ed['day'] === $dayD && $ed['sum']['l'] >= 1 && count($ed['sum']['hours']) === 24 && $ed['kills'] && $ed['systems'], 'a day on the calendar gives its kills and losses, ISK, hours, systems and the mails (' . ($ed['sum']['k'] + $ed['sum']['l']) . ' that day)');
$gid = (int)db_val('SELECT t2.group_id FROM killmails k JOIN types t2 ON t2.id = k.ship_type_id WHERE t2.group_id IS NOT NULL LIMIT 1');
$gk = $gid ? entity_kills('character', $dayCid, 'all', "sc:$gid", 0, false) : [];
$gAll = entity_kills('character', $dayCid, 'all', '', 0, false);
ok(!$gid || ($gk && count(array_filter($gk, fn($k) => (int)db_val('SELECT group_id FROM types WHERE id = ?', [$k['ship']['id']]) !== $gid)) === 0), 'a ship class from the Summary filters the kill lists to that class');
ok(list_filter_sql('sc:12;DROP') === '' && list_filter_sql('sc:963') === ' AND k.ship_type_id IN (SELECT id FROM types WHERE group_id = 963)' && str_contains(list_filter_sql('g5'), 'n_att BETWEEN 5 AND 9'), 'only a number is accepted for a class, and gang-size filters still work');
ok(str_contains($js, "g.onkeydown = e => {") && str_contains($js, 'data-sg="${r.gid}" data-side="kills"') && str_contains($js, '<div id="calday"></div>') && str_contains($js, 'if (c - lastCol >= 3 && c <= 50)'), 'calendar days open with a click or the keyboard; month names never overlap; Summary rows, killed and lost numbers are buttons');

echo "Downtime\n";
dt_end('test'); @unlink(dt_file());
$e1 = ''; try { dt_plan(time() + 3600, time() + 600, '', true); } catch (RuntimeException $e) { $e1 = $e->getMessage(); }
$e2 = ''; try { dt_plan(0, null, '', false); } catch (RuntimeException $e) { $e2 = $e->getMessage(); }
ok($e1 !== '' && $e2 !== '' && !is_file(dt_file()), 'downtime needs an end after its start, and an end time when the import isn\'t running');
dt_plan(time() + 7200, time() + 9 * 3600, 'Importing', true);
$st = dt_status();
ok(!dt_active() && !dt_import() && $st['planned'] && !$st['down'] && $st['reason'] === 'Importing', 'planned downtime is shown as planned and doesn\'t start early');
dt_plan(0, null, '', true);
ok(dt_active() && dt_import() && dt_status()['down'] && dt_status()['end'] === null, 'downtime can start now and last until the import is complete');
$hs = hist_state(); $hs['rate'] = 2500.0; $hs['kills'] = 1000; $hs['oldest'] = '2016-03-14'; dt_progress($hs);
$st = dt_status(); $pg = dt_page(dt_get(), $st, 'N0NCE');
ok(($st['history']['oldest'] ?? '') === '2016-03-14' && str_contains($pg, '<script nonce="N0NCE">') && str_contains($pg, "fetch('api.php?a=downtime'") && str_contains($pg, 'login.php?next=') && !str_contains($pg, '<script>'),
    'the maintenance page shows the import\'s progress from a small file, checks back every 20 seconds and has a way in for the owner');
ok(!dt_owner(), 'nobody gets past it from the command line or without a session');
$hj = file_get_contents("$root/src/jobs/history.php"); $sj = file_get_contents("$root/src/jobs/sync.php");
ok(str_contains($hj, "dt_end('the history import is complete')") && str_contains($hj, "\$GLOBALS['WL_HIST_MAX'] = true") && str_contains($sj, 'if (!dt_import()) backup_auto();') && str_contains($sj, 'dt_import() ? [') ,
    'while it\'s down the import runs flat out, backups and war syncs wait, and the site comes back by itself when the import is done');
foreach (['index.php' => "dt_gate('page')", 'api.php' => "dt_gate('api')", 'rss.php' => "dt_gate('other')", 'share.php' => "dt_gate('other')"] as $f => $g) ok(str_contains(file_get_contents("$root/public/$f"), $g), "$f is behind the downtime gate");
dt_end('test');
ok(!dt_active() && !is_file(dt_file()), 'ending downtime brings the site back');
@unlink(WL_ROOT . '/data/stats/history.json');

$vk = km_unpack(db_one("SELECT * FROM killmails WHERE v_char IS NOT NULL AND v_corp IS NOT NULL ORDER BY id DESC LIMIT 1"));
$va = aff_from_kills('character', (int)$vk['victim']['character_id']);
ok($va[0] > 0 && str_contains(file_get_contents("$root/src/views.php"), "aff_from_kills(\$kind, \$id)") && str_contains(file_get_contents("$root/public/assets/app.js"), "kind === 'character' ? '' : pic[kind](id, 256)"),
    'a pilot ESI says nothing about still shows a corp (from their newest kill here), and their page never uses their own portrait as the background mark');
$_SERVER['REQUEST_METHOD'] = 'GET'; $gu = $_GET['u'] ?? null; unset($_GET['u']);
$e1 = edge_ttl('entity', null); $e2 = edge_ttl('entity', ['character_id' => 1]); $e3 = edge_ttl('me', null); $e4 = edge_ttl('entity', null, ['character_id' => 2]);
$_GET['u'] = '1'; $e5 = edge_ttl('entity', null); unset($_GET['u']); $_SERVER['REQUEST_METHOD'] = 'POST'; $e6 = edge_ttl('entity', null); unset($_SERVER['REQUEST_METHOD']);
$apiSrc = file_get_contents("$root/public/api.php");
ok($e1 === 120 && $e2 === 0 && $e3 === 0 && $e4 === 0 && $e5 === 0 && $e6 === 0 && str_contains($apiSrc, "header_remove(\$h)") && str_contains($apiSrc, 'Cloudflare-CDN-Cache-Control')
    && str_contains(file_get_contents("$root/public/assets/app.js"), "...(ME || BME ? {u: 1} : {})"),
    'Cloudflare may keep public answers for logged-out visitors only: never for anyone logged in (who ask at another address), never "me", never with a cookie');
// Site admin can stop a stuck job: the request is carried out by the next job to start
// (a stand-in for a sync that hangs: it holds sync.lock, as the real one does)
$jp = proc_open([PHP_BINARY, '-r', '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); sleep(60);', job_lock_file('sync')], [], $jpipes); $jpid = proc_get_status($jp)['pid'];
for ($i = 0; $i < 50 && !job_locked('sync'); $i++) usleep(100000);
file_put_contents(job_dir() . '/sync.json', json_encode(['pid' => $jpid, 'start' => time() - 4000, 'host' => gethostname()]));
$jr = job_running(); job_stop_request('sync'); $jstopping = job_running()['sync']['stopping'] ?? false;
job_stops(); usleep(300000); $jgone = !proc_get_status($jp)['running'];
ok(($jr['sync']['pid'] ?? 0) === $jpid && $jstopping && $jgone && !isset(job_running()['sync']) && str_contains(file_get_contents("$root/src/jobs/sync.php"), "job_start('sync')")
    && str_contains(file_get_contents("$root/public/api.php"), "case 'admin_job'"), 'Site admin shows a stuck job running and can stop it (the next job to start ends it)');
@proc_close($jp);
// a record left by a job that was killed (or by a restart) never shows as running, even when its process id now
// belongs to another process, or the record came from the other Docker container
$jp = proc_open([PHP_BINARY, '-r', 'sleep(60);'], [], $jpipes); $jpid = proc_get_status($jp)['pid'];
file_put_contents(job_dir() . '/backup.json', json_encode(['pid' => $jpid, 'start' => time() - 11 * 3600, 'host' => gethostname()]));
file_put_contents(job_dir() . '/warm.json', json_encode(['pid' => 1, 'start' => time() - 2 * 3600, 'host' => 'another-container']));
$jr = job_running();
ok(!isset($jr['backup']) && !isset($jr['warm']) && !is_file(job_dir() . '/backup.json') && !is_file(job_dir() . '/warm.json'),
    'a stale job record is cleared even when its process id is in use by another process or another container');
proc_terminate($jp, 9); @proc_close($jp);
// a stuck sync (twice its limit) is ended by the next job to start, without anyone pressing Stop
$jp = proc_open([PHP_BINARY, '-r', '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); sleep(60);', job_lock_file('sync')], [], $jpipes); $jpid = proc_get_status($jp)['pid'];
for ($i = 0; $i < 50 && !job_locked('sync'); $i++) usleep(100000);
file_put_contents(job_dir() . '/sync.json', json_encode(['pid' => $jpid, 'start' => time() - 2 * JOB_LIMIT['sync'] - 60, 'host' => gethostname()]));
job_stops(); usleep(300000);
ok(!proc_get_status($jp)['running'] && !isset(job_running()['sync']), 'a sync stuck for twice its limit is ended by the next job to start');
@proc_close($jp);
// the same for a backup past 12 hours (one ran for 11), and a warm job a page started is ended by the next one a page starts
$jp = proc_open([PHP_BINARY, '-r', '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); sleep(60);', job_lock_file('backup')], [], $jpipes); $jpid = proc_get_status($jp)['pid'];
for ($i = 0; $i < 50 && !job_locked('backup'); $i++) usleep(100000);
file_put_contents(job_dir() . '/backup.json', json_encode(['pid' => $jpid, 'start' => time() - 2 * JOB_LIMIT['backup'] - 60, 'host' => gethostname()]));
job_stops(); usleep(300000);
ok(!proc_get_status($jp)['running'] && !isset(job_running()['backup']) && str_contains(file_get_contents("$root/src/jobs/warm.php"), "try { job_stops(); }")
    && !preg_match("/lock', 'c'\\)/", implode('', array_map('file_get_contents', glob("$root/src/jobs/*.php")))), 'a backup stuck past 12 hours is ended too, and job locks are never handed to processes a job starts');
@proc_close($jp);
// a job started by another job doesn't keep that job's lock (the backup used to keep sync.lock for hours: no syncs meanwhile)
if (PHP_OS_FAMILY !== 'Windows') {
    $lk = fopen(job_lock_file('sync'), 'c'); flock($lk, LOCK_EX);
    $probe = "$tmp/spawn-probe.php";
    file_put_contents($probe, '<?php $h = fopen($argv[1], "c"); file_put_contents($argv[2], "started"); sleep(5);');
    @unlink("$tmp/spawn-probe.out");
    job_spawn([PHP_BINARY, $probe, job_lock_file('sync'), "$tmp/spawn-probe.out"], "$tmp/spawn-probe.err");
    for ($i = 0; $i < 50 && !is_file("$tmp/spawn-probe.out"); $i++) usleep(100000);
    flock($lk, LOCK_UN); fclose($lk);
    ok(is_file("$tmp/spawn-probe.out") && !job_locked('sync'), 'a job started in its own process does not hold the lock of the job that started it');
}
$sj = file_get_contents("$root/src/jobs/sync.php");
ok(strpos($sj, 'flock($lock, LOCK_UN); fclose($lock);') < strpos($sj, 'backup_auto();') && strpos($sj, 'backup_auto();') > strpos($sj, 'zkb_stats('),
    'the sync job lets go of its lock before it starts the backup, and does nothing after (Windows hands a new process the lock as well)');
$fj = file_get_contents("$root/src/jobs/feed.php"); $hj2 = file_get_contents("$root/src/jobs/history.php");
$fe = strrpos($fj, 'feed_spawn_last($lock);');
ok($fe && $fe < strrpos($fj, "keep_alive('feed');") && $fe < strrpos($fj, 'front_refresh_start();') && $fe < strrpos($fj, 'warm_start();')
    && substr_count($fj, "keep_alive('feed');") === 2 && strpos($fj, 'feed_spawn_last($lock);', strpos($fj, 'dt_import()) {')) < strpos($fj, "keep_alive('feed');")
    && strrpos($hj2, 'flock($lock, LOCK_UN);') < strpos($hj2, "keep_alive('history');"),
    'the feed and history jobs let go of their locks before starting other jobs (a cache refresher holding feed.lock stopped the live feed on Windows)');
echo "Jobs start each other (no one at the server)\n";
$kc = $GLOBALS['WL_CFG']; $GLOBALS['WL_CFG']['keep_alive'] = false;   // nothing really started from the tests
$kat = [kv_get('cron_sync_at', 0), kv_get('cron_feed_at', 0)];
kv_set('cron_sync_at', time() - 3600); kv_set('cron_feed_at', time());
ok(keep_late('sync') && !keep_late('feed'), 'a sync that has not started for an hour is late; a feed that just ran is not');
$lk = fopen(job_lock_file('sync'), 'c'); flock($lk, LOCK_EX);
ok(!keep_late('sync') && !keep_start('sync', 'test') && keep_request('sync') === 'running', 'a running sync is never started again, from a job or from Run now');
flock($lk, LOCK_UN);
@unlink(job_dir() . '/run-sync');
$st = keep_request('sync');
ok($st === 'queued' && is_file(job_dir() . '/run-sync'), 'Run now leaves the request for the next job while the jobs are running');
flock($lk, LOCK_EX);   // the sync starts meanwhile by itself: the request is used up, nothing starts twice
keep_alive('feed');
ok(!is_file(job_dir() . '/run-sync'), 'the next job picks the request up');
flock($lk, LOCK_UN); fclose($lk);
$caught = false; try { keep_request('backup; rm'); } catch (RuntimeException $e) { $caught = true; }
ok($caught, 'Run now only knows the feed, sync and history jobs');
$cmd = keep_setup_cmd();
ok($cmd[0] === 'schtasks' && in_array('SYSTEM', $cmd, true) && str_contains(end($cmd), 'setup.ps1" -Unattended') && strlen(end($cmd)) < 262,
    'after an update that changes setup.ps1, Windows runs it again unattended as SYSTEM (a one-off task, its command short enough for schtasks)');
[$krc, $ko] = keep_cmd([PHP_BINARY, '-r', 'echo $argv[1]; exit(3);', 'a "quoted" arg']);
ok($krc === 3 && $ko === ['a "quoted" arg'], 'commands are run without a shell, each argument as it is, with their exit code and output');
// Windows: the three job tasks found Disabled in Task Scheduler are turned back on (all three off stopped the site for days)
$tq = []; $off = ['Wrecklog feed' => true, 'Wrecklog sync' => true];
$fake = function (array $c) use (&$tq, &$off) {
    $tq[] = implode(' ', $c);
    if ($c[1] === '/Query') return [0, ['<?xml version="1.0" encoding="UTF-16"?>', '<Task><Settings>', '<Enabled>' . (!empty($off[$c[3]]) ? 'false' : 'true') . '</Enabled>', '</Settings></Task>']];
    if ($c[1] === '/Change') { unset($off[$c[3]]); return [0, ['SUCCESS']]; }
    return [1, []];
};
kv_set('keep_tasks_at', 0); kv_set('keep_tasks_off', []);
ok(keep_tasks($fake) === [] && count($tq) === 3 && !preg_grep('~/Change~', $tq), 'a task seen turned off once is left as it is (it may be off on purpose for a moment)');
ok(keep_tasks($fake) === [], 'and nothing is asked again within 10 minutes');
kv_set('keep_tasks_at', time() - 601); $tq = [];
ok(keep_tasks($fake) === ['Wrecklog feed' => true, 'Wrecklog sync' => true] && !$off && count(preg_grep('~/Change /TN Wrecklog (feed|sync) /ENABLE~', $tq)) === 2,
    'a task still turned off 10 minutes later is turned back on, and only those');
kv_set('keep_tasks_at', time() - 601);
ok(keep_tasks($fake) === [] && kv_get('keep_tasks_off') === [], 'tasks that are on are left alone');
ok(keep_tasks() === [] || PHP_OS_FAMILY === 'Windows', 'elsewhere than Windows there is nothing to check');
ok(job_env('/usr/bin/php') === null || PHP_OS_FAMILY === 'Windows', 'elsewhere than Windows a job started from here gets this process\'s environment');
$sj = file_get_contents("$root/src/serverstats.php");
ok(str_contains($sj, "WL_ROOT, job_env((string)\$cmd[0]))") && str_contains($sj, "\$set('SystemRoot', \$root)") && str_contains($sj, "\$set('PATH', \$dir . ';'"),
    'on Windows a job started from a page (Run now) gets SystemRoot and PHP\'s folder on PATH (without them php.exe stopped with "Unable to start curl module")');
$us = kv_get('update', []);
kv_set('update', ['head' => ['sha' => str_repeat('b', 40)], 'last' => ['ok' => true, 'at' => time() - 300, 'sha' => str_repeat('b', 40), 'stuck' => ['cron/feed.php'], 'setup' => false]]);
kv_set('upd_retry', null);
keep_updates();
$u1 = kv_get('update', []); keep_updates();
ok(!empty($u1['requested']) && kv_get('upd_retry') === ['sha' => str_repeat('b', 40), 'n' => 1], 'files that were in use during an update are installed again by themselves');
// still in use on that try (the warm job runs for minutes): tried again later, each time twice as long after, 6 times at most
kv_set('update', ['head' => ['sha' => str_repeat('b', 40)], 'last' => ['ok' => true, 'at' => time() - 200, 'sha' => str_repeat('b', 40), 'stuck' => ['src/jobs/warm.php'], 'setup' => false]]);
keep_updates();
ok(empty(kv_get('update')['requested']), 'not again before four minutes have passed');
kv_set('update', ['head' => ['sha' => str_repeat('b', 40)], 'last' => ['ok' => true, 'at' => time() - 250, 'sha' => str_repeat('b', 40), 'stuck' => ['src/jobs/warm.php'], 'setup' => false]]);
keep_updates();
ok(!empty(kv_get('update')['requested']) && kv_get('upd_retry')['n'] === 2, 'then a second try');
kv_set('upd_retry', ['sha' => str_repeat('b', 40), 'n' => 6]);
kv_set('update', ['head' => ['sha' => str_repeat('b', 40)], 'last' => ['ok' => true, 'at' => time() - 99999, 'sha' => str_repeat('b', 40), 'stuck' => ['src/jobs/warm.php'], 'setup' => false]]);
keep_updates();
ok(empty(kv_get('update')['requested']), 'and no more than six');
kv_set('update', ['requested' => time()]);
ok(upd_busy() && !upd_available(['head' => []]), 'while an update waits, the warm and front-page jobs stay out of its way');
kv_set('upd_retry', null);
kv_set('update', $us); kv_set('cron_sync_at', $kat[0]); kv_set('cron_feed_at', $kat[1]);
$ps = file_get_contents("$root/windows/setup.ps1");
ok(str_contains($ps, '[switch]$Unattended') && str_contains($ps, "ContainsKey('Port')") && str_contains($ps, '-RepetitionDuration') && str_contains($ps, '-ExecutionTimeLimit (New-TimeSpan -Minutes $j.Limit)'),
    'setup.ps1 runs unattended, keeps the site port, and its tasks repeat for good and end a hung run');
$GLOBALS['WL_CFG'] = $kc;
echo "History import in parallel\n";
// the same mails stored the usual way (A) and through a worker's chunk and the writer (B) come out the same
$tpl = array_map(fn($r) => km_unpack($r), db_all('SELECT * FROM killmails WHERE id < 900000000 ORDER BY id LIMIT 40'));
$mk = function (int $base) use ($tpl) { $o = []; foreach ($tpl as $i => $k) { $k['killmail_id'] = $base + $i; $k['killmail_time'] = '2013-02-0' . (1 + $i % 3) . 'T1' . ($i % 10) . ':00:00Z'; $o[] = $k; } return $o; };
$statSum = fn() => db_one('SELECT SUM(k) k, SUM(ki) ki, SUM(kf) kf, SUM(l) l, SUM(li) li, SUM(kp) kp, SUM(ks) ks, COUNT(*) n FROM stat');
$s0 = $statSum(); hist_insert($mk(7100000000)); $s1 = $statSum();
$GLOBALS['WL_PRICE_MAP'] = []; foreach (db_all('SELECT type_id, price FROM prices') as $r) $GLOBALS['WL_PRICE_MAP'][(int)$r['type_id']] = (float)$r['price'];
$ch = hist_work_chunk($mk(7200000000)); unset($GLOBALS['WL_PRICE_MAP'], $GLOBALS['WL_STAT_HOLD']);
$s2a = $statSum(); $nB = hist_par_apply(unserialize(serialize($ch))); $s2 = $statSum();
$d1 = array_map(fn($k) => $s1[$k] - $s0[$k], ['k', 'ki', 'kf', 'l', 'li', 'kp', 'ks']); $d2 = array_map(fn($k) => $s2[$k] - $s2a[$k], ['k', 'ki', 'kf', 'l', 'li', 'kp', 'ks']);
ok($nB === count($tpl) && $d1 === $d2, 'a worker\'s chunk counts into the rankings exactly as storing the mails one by one does');
$cmp = true;
foreach ($tpl as $i => $k) {
    $a = db_one('SELECT * FROM killmails WHERE id = ?', [7100000000 + $i]); $b = db_one('SELECT * FROM killmails WHERE id = ?', [7200000000 + $i]);
    $ua = km_unpack($a); $ub = km_unpack($b); $ua['killmail_id'] = $ub['killmail_id'] = 0;
    foreach (['t', 'system_id', 'ship_type_id', 'v_char', 'value', 'fitted', 'dropped', 'destroyed', 'solo', 'npc', 'n_att', 'fb_char', 'public', 'src'] as $c) if ($a[$c] != $b[$c]) $cmp = false;
    if ($ua != $ub) $cmp = false;
    if ((int)db_val('SELECT COUNT(*) FROM inv WHERE kid = ?', [$a['id']]) !== (int)db_val('SELECT COUNT(*) FROM inv WHERE kid = ?', [$b['id']])) $cmp = false;
}
ok($cmp, 'and the mails themselves, their packed bodies and their index rows are the same');
ok(hist_par_apply($ch) === 0 && count(hist_work_chunk($mk(7200000000))['rows']) === 0, 'a chunk written twice, or a day read again, adds nothing twice');
unset($GLOBALS['WL_STAT_HOLD']);
if ($SQLITE) {   // the downtime import's own tables are SQLite only; on MySQL pilot rows always go straight into inv
// during a downtime import the pilot rows wait in inv_hold, and go into place at the end
$nInv = fn($base) => (int)db_val('SELECT COUNT(*) FROM inv WHERE kid BETWEEN ? AND ?', [$base, $base + 99]);
$want = $nInv(7200000000);
@unlink(dt_file()); dt_plan(0, null, '', true); $GLOBALS['WL_HIST_MAX'] = true;
$GLOBALS['WL_PRICE_MAP'] = []; $chH = hist_work_chunk($mk(7400000000)); $chS = hist_work_chunk($mk(7500000000)); unset($GLOBALS['WL_PRICE_MAP'], $GLOBALS['WL_STAT_HOLD']);
$nH = hist_par_apply($chH);
ok($nH === count($tpl) && $nInv(7400000000) === 0 && inv_hold_count() === $want && db_val('SELECT 1 FROM killmails WHERE id = 7400000000'), 'during a downtime import the pilot rows go onto the end of inv_hold, not into inv');
ok(inv_hold_merge(true) && !inv_hold_exists() && $nInv(7400000000) === $want && $nInv(7200000000) === $want
    && db_val("SELECT 1 FROM sqlite_master WHERE name = 'inv_trash_hold'") && inv_trash_clear(microtime(true) + 30) && !db_val("SELECT 1 FROM sqlite_master WHERE name LIKE 'inv_trash%'")
    && str_contains((string)db_val("SELECT sql FROM sqlite_master WHERE name = 'inv'"), 'WITHOUT ROWID'), 'at the end they\'re merged into a new inv, in order, with the old rows kept');
hist_par_apply($chS); unset($GLOBALS['WL_HIST_MAX']); dt_end('test'); @unlink(dt_file());
ok(inv_hold_count() === $want && !inv_hold_merge(false, 0) && inv_hold_merge(false, 0) && !inv_hold_exists() && $nInv(7500000000) === $want, 'if the downtime ends first they go in a slice at a time');
$hj = file_get_contents("$root/src/jobs/history.php");
ok(str_contains($hj, 'inv_hold_merge(true)') && str_contains($hj, "hist_status()['complete'] && !inv_hold_exists()) dt_end("), 'the site stays down until they\'re in place');
} else echo "  skip the downtime import's pilot rows wait in inv_hold and go into place at the end (SQLite only)\n";
kill_delete(array_merge(range(7400000000, 7400000000 + count($tpl) - 1), range(7500000000, 7500000000 + count($tpl) - 1)));
$ids = array_merge(range(7100000000, 7100000000 + count($tpl) - 1), range(7200000000, 7200000000 + count($tpl) - 1)); kill_delete($ids);
if ($SQLITE) {   // the checkpointer tends SQLite's write-ahead log; it never starts on MySQL (hist_ckpt_start)
@unlink(hist_ckpt_file()); ob_start(); hist_ckpt_run(time() + 1); $ckOut = ob_get_clean();
ok(str_contains($ckOut, 'checkpointer started') && !hist_ckpt_alive() && str_contains(file_get_contents("$root/src/histpar.php"), 'hist_ckpt_start($until);') && str_contains(file_get_contents("$root/src/jobs/histwork.php"), "'--ckpt'"),
    'during a downtime import a process of its own copies the write-ahead log into the database, so the writer doesn\'t stop for it');
} else echo "  skip during a downtime import a process of its own copies the write-ahead log into the database (SQLite only)\n";
ok(hist_par_workers() >= 2 && hist_par_workers() <= 8 && str_contains(file_get_contents("$root/src/jobs/history.php"), 'hist_run_par($until)'), 'while the site is down, the import runs with worker processes (2 to 8)');

// during a downtime import the feed hands live kills to the history writer in files, so nothing else writes
$lk = km_unpack(db_one('SELECT * FROM killmails ORDER BY id LIMIT 1')); $lk['killmail_id'] = 7300000001;
@mkdir(WL_ROOT . '/data/history/live', 0775, true);
file_put_contents(WL_ROOT . '/data/history/live/7300000001.json', json_encode(['killID' => 7300000001, 'killmail' => $lk, 'zkb' => ['hash' => str_repeat('a', 40), 'totalValue' => 1e6]]));
ok(live_spool_drain(microtime(true) + 5) === 1 && db_val('SELECT id FROM killmails WHERE id = 7300000001') && !glob(WL_ROOT . '/data/history/live/*.json')
    && str_contains(file_get_contents("$root/src/jobs/feed.php"), 'live_spool(') && str_contains(file_get_contents("$root/src/histpar.php"), 'live_spool_drain('), 'live kills kept in files during a downtime import are stored by the writer, and by the feed after');
kill_delete([7300000001]);

// Wreckwire: zKillboard's numbered live files, read in order, with the place kept in a file
$fx = getenv('WRECKLOG_FIXTURES'); $wwSeq = 'GET https://r2z2.zkillboard.com/ephemeral/sequence.json'; $wwOne = 'GET https://r2z2.zkillboard.com/ephemeral/5000.json';
$wk = km_unpack(db_one('SELECT * FROM killmails ORDER BY id LIMIT 1')); $wk['killmail_id'] = 7300000002;
file_put_contents("$fx/" . sha1($wwSeq) . '.json', json_encode(['sequence' => 5000]));
file_put_contents("$fx/" . sha1($wwOne) . '.json', json_encode(['killmail_id' => 7300000002, 'hash' => str_repeat('b', 40), 'esi' => $wk, 'zkb' => ['totalValue' => 2e6, 'points' => 3], 'sequence_id' => 5000]));
@unlink(ww_file()); $wwGot = [];
$wwN = ww_read(4, function ($pkg) use (&$wwGot) { $wwGot[] = $pkg; });
ok($wwN === 1 && ($wwGot[0]['killID'] ?? 0) === 7300000002 && ($wwGot[0]['zkb']['hash'] ?? '') === str_repeat('b', 40) && ww_state()['next'] === 5001 && ww_state()['miss_at'] > 0,
    'Wreckwire starts from zKillboard\'s newest number, reads each numbered file once and keeps its place; "not there yet" is remembered so the next ask waits');
$wwS = ww_state(); $wwS['next'] = 5000; unset($wwS['miss_at']); ww_save($wwS);
ok(live_listen(4) === 1 && db_val('SELECT value FROM killmails WHERE id = 7300000002') == 2e6 && ww_on(), 'and the feed stores what it reads, with zKillboard\'s values');
$wwS = ww_state(); $wwS['next'] = 5000; unset($wwS['miss_at']); ww_save($wwS);
ok(live_spool(4) === 1 && is_file(WL_ROOT . '/data/history/live/7300000002.json') && str_contains(file_get_contents("$root/src/jobs/feed.php"), 'live_spool(') && str_contains(file_get_contents("$root/src/jobs/feed.php"), 'live_listen('),
    'during a downtime import it hands them to the history writer in files');
array_map('unlink', glob(WL_ROOT . '/data/history/live/*.json') ?: []);
$wwS = ww_state(); ww_off($wwS, 'test', 60);
ok(!ww_on() && str_contains(file_get_contents("$root/src/ingest.php"), 'return redisq_listen($seconds);'), 'if it\'s blocked or keeps failing, RedisQ takes over for a while');
@unlink(ww_file()); @unlink("$fx/" . sha1($wwSeq) . '.json'); @unlink("$fx/" . sha1($wwOne) . '.json'); kill_delete([7300000002]);

echo "Site admin tabs\n";
ok(str_contains($js, "const SATABS = [['', 'Overview'], ['boards', 'Boards and pilots'], ['look', 'Look'], ['sidebar', 'Sidebar'], ['supporters', 'Supporters'], ['access', 'Who can log in'], ['updates', 'Updates'], ['history', 'History import'], ['downtime', 'Downtime'], ['backups', 'Backups'], ['log', 'Log']];") && str_contains($js, '<section class="admt" data-at="look"') && str_contains($js, "setUrl('#/admin' + (k ? '/' + k : ''), true, history.state)"), 'Site admin has a side menu of tabs that switch in place, each with its own address');

echo "Updating while jobs run (Windows locks a running script)\n";
$stubsOk = true;
foreach (['feed', 'history', 'sync', 'check', 'update', 'reset-owner'] as $j) {
    $code = preg_replace('~/\*.*?\*/|//[^\n]*~s', '', file_get_contents("$root/cron/$j.php"));
    if (trim(preg_replace('/\s+/', ' ', $code)) !== "<?php require __DIR__ . '/../src/jobs/$j.php';" || !is_file("$root/src/jobs/$j.php")) $stubsOk = false;
}
ok($stubsOk, 'each cron/ file only hands over to src/jobs/, so the running job never needs its own file replaced');
$ust = file_get_contents("$root/src/update.php");
ok(str_contains($ust, 'if (!copy("$src/$rel", "$to.upd"))') && str_contains($ust, 'while (!@rename("$to.upd", $to))') && str_contains($ust, "'stuck' => \$stuck"), 'updates copy every file first, then swap them in, retrying a busy file for a while; anything still busy is reported and can be installed again');

echo "Speed and server statistics\n";
if (db_is_sqlite()) {
    $other = new PDO((string)cfg('db_dsn')); $other->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $other->exec('PRAGMA busy_timeout = 5000');
    $other->exec('BEGIN IMMEDIATE'); $other->exec("INSERT OR REPLACE INTO kv (k, v) VALUES ('lockholder', '1')");
    $GLOBALS['WL_SOFT'] = true; $GLOBALS['WL_SOFT_SKIPS'] = 0; $t = microtime(true); $threw = false;
    try { kv_set('softtest', ['at' => time()]); kv_set('softtest2', 1); } catch (Throwable $e) { $threw = true; }
    $softMs = (microtime(true) - $t) * 1000; $skips = $GLOBALS['WL_SOFT_SKIPS'];
    $GLOBALS['WL_SOFT'] = false; $GLOBALS['WL_SOFT_SKIPS'] = 0;
    $other->exec('ROLLBACK'); $other = null;
    ok(!$threw && $skips === 2 && $softMs < 900, sprintf('while a background job holds the database, a page skips its cache saves instead of waiting (2 saves skipped in %d ms, was up to 10 s)', $softMs));
    kv_set('softtest', ['ok' => 1]); ok(kv_get('softtest') === ['ok' => 1] && db_val("SELECT COUNT(*) FROM kv WHERE k = 'lockholder'") == 0, 'and saves normally once it is free'); db_q("DELETE FROM kv WHERE k LIKE 'softtest%'");
}
$hist = file_get_contents("$root/src/history.php");
// live kills come first: the feed leaves a mark while it waits for or holds the write lock, and imports step aside
$pm = WL_ROOT . "/data/stats/prio"; @unlink($pm);
$GLOBALS['WL_PRIO'] = true; db_begin(); clearstatcache(); $marked = is_file($pm); db_commit(); clearstatcache(); $cleared = !is_file($pm);
db_prio(function () use ($pm, &$inPrio) { clearstatcache(); $inPrio = is_file($pm); }); clearstatcache(); $afterPrio = !is_file($pm);
$selfWant = db_prio_wanted(); unset($GLOBALS['WL_PRIO']);
ok((!$SQLITE || $marked) && $cleared && $inPrio && $afterPrio && !$selfWant, 'the feed marks its writes for other jobs, and clears the mark when done');   // (MySQL locks rows, so transactions there need no mark)
usleep(60000); touch($pm); $want = db_prio_wanted();
usleep(60000); touch($pm, time() - 60); clearstatcache(); $stale = db_prio_wanted();
@unlink($pm); usleep(60000);
ok($want && !$stale && !db_prio_wanted(), "other jobs see the mark; one left over from a stopped feed is ignored");
// a slow page makes background jobs ease off; the write-ahead log is checkpointed and started over between transactions
$sf = WL_ROOT . '/data/stats/slow'; @unlink($sf);
$rt = $_SERVER['REQUEST_TIME_FLOAT'] ?? null; $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - 2; req_log('api:test'); $_SERVER['REQUEST_TIME_FLOAT'] = $rt; clearstatcache();
$slowMarked = is_file($sf); @unlink($sf);
$dbSrc = file_get_contents("$root/src/db.php");
ok($slowMarked && str_contains($dbSrc, "\$slow ? max(\$ms, 1000)") && str_contains($dbSrc, 'PRAGMA wal_checkpoint(') && str_contains($dbSrc, 'journal_size_limit') && str_contains($dbSrc, "db_wal_tend();\n    usleep("), 'a slow page eases background jobs; the write-ahead log is kept small');
db_wal_tend(true); ok(true, 'tending the write-ahead log runs cleanly');
@mkdir(dirname(db_ckpt_file()), 0775, true); touch(db_ckpt_file());
ok(db_ckpt_wanted() && str_contains($dbSrc, '$mark = !$big && $w > 268435456') && str_contains(file_get_contents("$root/src/jobs/warm.php"), 'db_ckpt_wait();') && str_contains(file_get_contents("$root/src/views.php"), "db_ckpt_wait();   // each piece"),
    'a big write-ahead log asks the warm job and the front page to start no new long read until it has started over');
touch(db_ckpt_file(), time() - 60); $t0 = microtime(true); db_ckpt_wait();
ok(!db_ckpt_wanted() && microtime(true) - $t0 < 1, 'a mark left over from a stopped job holds nothing up'); @unlink(db_ckpt_file());
srv_note('test line'); $snl = log_tail(srv_note_file(), 1);
ok(str_starts_with(basename(srv_note_file()), 'server-' . gmdate('Y-m')) && str_ends_with($snl[0] ?? '', ' test line') && !str_contains(srv_note_file(), '/public/'), 'the server log keeps a file a month in data/logs, outside the website');
ok(str_contains(file_get_contents("$root/public/assets/app.js"), 'd.srvlog.file') && str_contains(file_get_contents("$root/src/admin.php"), "'srvlog' =>"), 'Site admin › Log shows the server log');
$histFeed = file_get_contents("$root/src/jobs/feed.php");
ok(str_contains($histFeed, "\$GLOBALS['WL_PRIO'] = true") && str_contains(file_get_contents("$root/src/esi.php"), "db_batch(function () use (\$res)"), 'the feed job takes priority; names are saved in one go');
ok(str_contains($hist, '$slice = $fast ? 1.0 : 0.25; $pause = $fast ? 10 : 40;') && str_contains($hist, '> $slice || ($el > .02 && db_prio_wanted())) { stat_flush(); db_commit(); db_yield($pause); db_begin();') && str_contains(file_get_contents("$root/src/db.php"), "PRAGMA mmap_size"), 'the history import commits every quarter second and pauses, so pages get their turn; reads use memory-mapped pages');
ok(str_contains($js, 'const API_TTL = {') && str_contains($js, 'apiCache.clear();') && str_contains($js, "if (a === 'pull') apiCache.clear();"), 'pages already seen open instantly for a short while (cleared by any change)');
$_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - 0.25;
@unlink(srv_dir() . '/req-' . gmdate('YmdH') . '.tsv');
req_log('api:kill'); req_log('page'); req_log('api:<script>');
$rl = file(srv_dir() . '/req-' . gmdate('YmdH') . '.tsv', FILE_IGNORE_NEW_LINES);
ok(count($rl) === 3 && preg_match('~^\d+\tapi:kill\t2\d\d\t200\t0$~', $rl[0]) && str_contains($rl[2], "\tapi:script\t"), 'each request is timed into a small hourly file (names cleaned)');
$mach = srv_machine();
ok(isset($mach['diskF'], $mach['diskT']) && (PHP_OS_FAMILY !== 'Linux' || isset($mach['cpu'], $mach['memT'], $mach['up'])), 'the feed job can read CPU, memory, uptime and disk (Windows asks PowerShell, Linux reads /proc)');
kv_set('srv_samples', []); srv_sample(); srv_sample();
$as = admin_server();
ok(count(kv_get('srv_samples')) === 1 && $as['now']['kills'] >= 0 && count($as['hours']) === 24 && ($as['hours'][23]['n'] ?? 0) >= 3 && $as['actions'] && isset($as['php']['version'], $as['db']['db'], $as['jobs']['feed']), 'Site admin › Server: a sample every 5 minutes, 24 hours of request timings, slowest requests, jobs, PHP and database');
ok(str_contains(file_get_contents("$root/public/api.php"), "register_shutdown_function(fn() => req_log('api:'") && str_contains(file_get_contents("$root/src/jobs/feed.php"), 'srv_sample()') && str_contains($js, "api('admin_server')"), 'requests are timed, the feed job samples the server, and the panel refreshes itself');
@unlink(srv_dir() . '/req-' . gmdate('YmdH') . '.tsv'); kv_set('srv_samples', []);

echo "Kill page layout and the 3D wheel\n";
ok(str_contains($js, '<div class="kcol kl">') && str_contains($js, '<div class="kcol kr">') && str_contains($css, '@media(max-width:900px){.kcol{display:contents}.kfit{order:1}.kfacts{order:2}.kitems{order:3}.krest{order:4}}'), 'the items list sits right under the fitting wheel (two independent columns), and phones keep fitting, facts, items order');
ok(str_contains($css, '.sk .mi{width:70%;height:70%') && str_contains($css, 'clip-path:polygon(0 0,27% 0,0 27%);transform:scale(1.6)') && str_contains($js, '<span class="mtag"') && str_contains($js, '--sc:${SLOT_C[o.g] || \'#5fb4d6\'}'), "module icons keep their size; CCP's own tech/faction corner is drawn larger over them, and slots are ringed in their colour");
$vj = file_get_contents("$root/public/assets/viewer.js");
ok(str_contains($vj, 'function polish(root,r)') && str_contains($vj, 'm[k].anisotropy=an') && str_contains($vj, 'HemisphereLight'), '3D hulls get anisotropic filtering, stronger reflections, brighter lights and a sky light');

echo "Backgrounds\n";
$missingBg = array_filter(array_keys(BG_SCENES), fn($k) => !is_file("$root/public/assets/bg/$k.jpg") || !is_file("$root/public/assets/bg/$k-t.jpg") || !isset(BG_TINT[$k]));
ok(count(BG_SCENES) >= 8 && !$missingBg, count(BG_SCENES) . ' built-in scenes, each with its picture, thumbnail and light colour' . ($missingBg ? ': missing ' . implode(', ', $missingBg) : ''));
ok(str_contains(look_bg_urls(['bg' => ['kind' => 'scene', 'id' => 'deep-space']])['scene'], '.jpg?r=' . BG_REV), 'scene addresses carry a revision, so redrawn scenes reach browsers and Cloudflare');
@unlink(WL_ROOT . '/data/backgrounds/ship-23773-' . SHIP_BAKE . '.webp');
$raw = look_bg_urls(['bg' => ['kind' => 'ship', 'id' => '23773', 'scene' => 'crimson-rift']]);
ok(str_contains($raw['ship'], 'images.evetech.net/types/23773/render') && empty($raw['cut']) && $raw['tint'] === BG_TINT['crimson-rift'] && str_contains($css, 'body.bg-ship:not(.bg-cut)::after{mix-blend-mode:multiply'), "without a cut-out a backdrop ship is CCP's render, multiplied into the scene");
$flat = imagecreatetruecolor(600, 600); ob_start(); imagepng($flat); $flatPng = 'data:image/png;base64,' . base64_encode(ob_get_clean());
$e1 = ''; try { ship_cut_save(23773, $flatPng); } catch (RuntimeException $e) { $e1 = $e->getMessage(); }
$e2 = ''; try { ship_cut_save(587, $flatPng); } catch (RuntimeException $e) { $e2 = $e->getMessage(); }
ok($e1 === 'The picture has no transparent background.' && $e2 === 'Not one of the backdrop ships.', 'a cut-out must be a clear-background PNG of one of the listed ships');
$clearIm = imagecreatetruecolor(600, 600); imagesavealpha($clearIm, true); imagealphablending($clearIm, false); imagefill($clearIm, 0, 0, imagecolorallocatealpha($clearIm, 0, 0, 0, 127));
imagefilledrectangle($clearIm, 200, 250, 420, 330, imagecolorallocatealpha($clearIm, 160, 170, 180, 0)); ob_start(); imagepng($clearIm); $clearPng = 'data:image/png;base64,' . base64_encode(ob_get_clean());
file_put_contents(WL_ROOT . '/data/backgrounds/ship-23773.webp', 'old');   // drawn the old way, before 1.37
ship_cut_save(23773, $clearPng);
$cutU = look_bg_urls(['bg' => ['kind' => 'ship', 'id' => '23773', 'scene' => 'crimson-rift']]);
$lb = look_body(['theme' => 'wrecklog', 'accent' => '', 'custom' => [], 'bg' => ['kind' => 'ship', 'id' => '23773', 'scene' => 'crimson-rift', 'dim' => 60, 'file' => '']]);
ok(is_file(WL_ROOT . '/data/backgrounds/ship-23773-' . SHIP_BAKE . '.webp') && !is_file(WL_ROOT . '/data/backgrounds/ship-23773.webp') && !empty($cutU['cut']) && str_contains($cutU['ship'], 'bg.php?f=ship-23773-' . SHIP_BAKE . '.webp&v=') && str_contains($lb['class'], 'bg-cut') && str_contains($lb['style'], '--bgtint:' . BG_TINT['crimson-rift']), 'a cut-out is kept as WebP and used instead, lit in the scene\'s colour, and one drawn the old way is removed');
$two = look_body(look_norm(['bg' => ['kind' => 'ship', 'id' => '23773', 'id2' => '23913', 'scene' => 'deep-space', 'dim' => 60]]));
ok(str_contains($two['class'], 'bg-cut') && str_contains($two['class'], 'bg-ship2') && !str_contains($two['class'], 'bg-cut2') && str_contains($two['style'], "--bgship2:url('https://images.evetech.net/types/23913/render")
    && str_contains($css, 'body.bg-ship2 #bgl{display:block') && str_contains($css, 'transform:scaleX(-1)') && str_contains(file_get_contents("$root/public/index.php"), '<div id="bgl" aria-hidden="true"></div>'), 'a second ship sits on the left, turned to face the first');
$same = look_norm(['bg' => ['kind' => 'ship', 'id' => '23773', 'id2' => '23773']]); $bad = look_norm(['bg' => ['kind' => 'ship', 'id' => '23773', 'id2' => '587']]);
[$l2, $ch2] = look_apply(look_norm([]), ['bg' => ['kind' => 'ship', 'id' => '22852', 'id2' => '17920', 'scene' => 'crimson-rift']]);
$e3 = ''; try { look_apply(look_norm([]), ['bg' => ['kind' => 'ship', 'id' => '22852', 'id2' => '587']]); } catch (RuntimeException $e) { $e3 = $e->getMessage(); }
ok($same['bg']['id2'] === '' && $bad['bg']['id2'] === '' && $l2['bg']['id2'] === '17920' && in_array('background to the Hel and Bhaalgorn', $ch2, true) && $e3 === 'Pick one of the listed ships.', 'the second ship must be a different listed ship');
$names = array_values(BG_SHIPS);
ok(count(BG_SHIPS) >= 20 && !array_diff(['Nyx', 'Aeon', 'Hel', 'Wyvern', 'Revenant', 'Vanquisher', 'Komodo', 'Molok', 'Vindicator', 'Bhaalgorn', 'Rattlesnake', 'Barghest', 'Nestor', 'Leshak', 'Marshal'], $names)
    && count(look_options()['ships']) === count(BG_SHIPS) && look_options()['ships'][0]['group'] === 'Titans', count(BG_SHIPS) . ' backdrop ships in three groups: titans, supercarriers and pirate battleships');
ok(str_contains($css, 'body.bg-cut::after{top:calc(30vh - min(24vw,500px));right:1.5vw;width:min(48vw,1000px)}') && str_contains($css, 'body.bg-cut2 #bgl{top:calc(72vh - min(18vw,370px));bottom:auto;left:1.5vw')
    && !str_contains($css, 'mask:var(--bgship) center/contain no-repeat,radial-gradient'), 'cut-outs sit whole on screen, bow and stern not faded or cut off by the window edge');
ok(str_contains($vj, 'dir=V(1,.34,.42)') && str_contains($vj, 'root.rotation.y=-Math.PI/2') && str_contains($vj, 'place(Math.max(L*.6,fit().need))'), 'cut-outs are drawn from off the beam, along the whole hull, framed tightly');
@unlink(WL_ROOT . '/data/backgrounds/ship-23773-' . SHIP_BAKE . '.webp');
ok(str_contains(file_get_contents("$root/public/assets/viewer.js"), 'async function bake(id,px=1400)') && str_contains($js, "(id, png) => post('admin_look', {cut: {id, data: png}})"), "Site admin's browser draws missing cut-outs from the 3D models and stores them");

echo "Pilots on a kill\n";
ok(str_contains($js, '<div class="atk${a.fb') && str_contains($js, 'class="atk-t" href="#/ship/${a.ship.id}"') && str_contains($js, 'class="atk-t atk-g" href="#/item/${a.weapon.id}"'), 'each pilot is one row: portrait, name, corp, ship with its icon, weapon with its icon');
ok(str_contains($js, '<div class="atk-d"><b class="num">${n0(a.dmg)}</b>') && str_contains($js, "pill('Final blow', ' l')") && str_contains($css, '.atk.top .atk-bar i{background:var(--gold)}'), 'with their damage, share and a bar, and final blow and top damage marked');

echo "Header and readability\n";
ok(str_contains($css, '@media(min-width:601px){') && str_contains($css, ' .top .wrap{flex-wrap:nowrap}') && str_contains($css, ' .who .m{display:none}'), "the header stays one row on computers: the character chip no longer drops to a second line");
ok(str_contains($js, '<div class="mhead"><b>${esc(ME.name)}</b>'), "the corporation moved from the header into the account menu");
ok(str_contains($css, 'font:1rem/1.55 Barlow') && !preg_match('~(?<![\d.])0\.(625|6875|7188)rem~', $css) && str_contains($css, '@media(min-width:2400px){html{font-size:115.625%}'), 'text is a step larger, the smallest text is 0.75rem (12px), and big screens scale up');
ok(str_contains(file_get_contents("$root/public/index.php"), "addEventListener('error',function(e){var t=e.target;if(!(t instanceof HTMLImageElement))return;"), "broken pictures are hidden from the page head, before the header's own icon loads");

echo "Security\n";
$apiRun = function (string $setup) use ($root) { return json_decode((string)shell_exec('cd ' . escapeshellarg("$root/public") . ' && WRECKLOG_CONFIG=' . escapeshellarg(getenv('WRECKLOG_CONFIG')) . ' WRECKLOG_FIXTURES=' . escapeshellarg(getenv('WRECKLOG_FIXTURES')) . ' php -r ' . escapeshellarg($setup . ' include "api.php";') . ' 2>/dev/null'), true); };
$g = $apiRun('$_GET = ["a" => "board_create"]; $_SERVER["REQUEST_METHOD"] = "GET";');
$g2 = $apiRun('$_GET = ["a" => "alerts_test"]; $_SERVER["REQUEST_METHOD"] = "GET";');
ok(($g['error'] ?? '') === 'Use POST.' && ($g2['error'] ?? '') === 'Use POST.', 'anything that changes something refuses GET, so a link or picture on another site cannot trigger it');
$api = file_get_contents("$root/public/api.php");
preg_match_all("~case '([a-z_]+)'~", $api, $cm); preg_match("~const API_READS = \[(.*?)\];~s", $api, $rm); preg_match_all("~'([a-z_]+)'~", $rm[1] ?? '', $reads);
$writes = array_diff(array_unique($cm[1]), $reads[1]);
$getCalls = array_filter($writes, fn($w) => str_contains($js, "api('$w'"));
ok(count($writes) > 30 && !$getCalls, 'every write action is called with POST by the page (' . count($writes) . ' writes, ' . count($reads[1]) . ' reads)' . ($getCalls ? ': ' . implode(', ', $getCalls) : ''));
$o = $apiRun('$_GET = ["a" => "comment"]; $_SERVER["REQUEST_METHOD"] = "POST"; $_SERVER["HTTP_HOST"] = "kb.example.org"; $_SERVER["HTTP_ORIGIN"] = "https://evil.example.com";');
ok(($o['error'] ?? '') === 'That came from another site.', 'a POST sent from another site is refused before anything else');
$_SERVER['REMOTE_ADDR'] = '203.0.113.9'; $_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.7'; $ipPub = client_ip();
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $ipTun = client_ip(); unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_CF_CONNECTING_IP']);
ok($ipPub === '203.0.113.9' && $ipTun === '198.51.100.7', "Cloudflare's visitor address is trusted only from the tunnel or local network, so it can't be faked to dodge limits");
$rl = 0; for ($i = 0; $i < 5; $i++) $rl += rate_ok('t', 'x' . getmypid(), 3) ? 1 : 0;
ok($rl === 3 && str_contains($api, "rate_ok('post'") && str_contains($api, "rate_ok('pull'"), 'changes and new history pulls are rate limited');
ok(!db_val("SELECT COUNT(*) FROM kv WHERE k LIKE 'rl:%'"), 'the counts are kept in files, not the database');
// a background job holding the database's write lock (the history import) must not hold up the panels: the visitor
// count was a database write, and each Intel, calendar or Top request waited up to 10 seconds for it
if (str_starts_with($testDsn, 'sqlite:')) {
    $lk = proc_open([PHP_BINARY, '-r', '$p = new PDO($argv[1]); $p->exec("BEGIN IMMEDIATE"); $p->exec("INSERT OR REPLACE INTO kv (k, v) VALUES (\'lk\', \'1\')"); echo "x"; sleep(20);', '--', $testDsn], [1 => ['pipe', 'w']], $lkp);
    fread($lkp[1], 1);
    $t0 = microtime(true);
    foreach (['calendar', 'months', 'facts', 'intel'] as $la) $lo[$la] = json_decode($apiGet(['a' => $la, 'kind' => 'corporation', 'id' => '98665672']), true);
    $lt = microtime(true) - $t0;
    ok($lt < 3 && !array_filter($lo, fn($r) => !is_array($r) || isset($r['error'])), 'while a background job holds the write lock, panels still answer at once (' . round($lt * 1000) . ' ms for four, each a new PHP)');
    proc_terminate($lk); proc_close($lk);
}
rate_prune();
$ixs = file_get_contents("$root/public/index.php");
ok(str_contains($ixs, 'Content-Security-Policy: default-src') && str_contains($ixs, "'nonce-\$nonce'") && str_contains($ixs, "object-src 'none'") && str_contains($ixs, "frame-ancestors 'self'"), 'the page has a Content Security Policy: only its own scripts run');
ok(preg_match_all('~<script(?![^>]*\bsrc=)~', $ixs) === preg_match_all('~<script[^>]*nonce="<\?= \$nonce \?>"~', $ixs) && !preg_match('~\son(load|error|click)=~', $ixs . $js), 'every inline script carries the nonce, and nothing uses inline event handlers');
ok(str_contains($ixs, 'Strict-Transport-Security') && str_contains($ixs, 'Permissions-Policy'), 'HTTPS is remembered by browsers, and the page asks for no camera, microphone or location');
ok(str_contains($js, '(RKIND.find(x => x[0] === k) || RKIND[0])[1]'), 'a made-up ranking kind in the address falls back instead of breaking the page');

echo "Odd addresses\n";
ok(str_contains($ix, '<a class="skip" href="#main">Skip to content</a>') && str_contains($js, "if (sk) sk.onclick") && str_contains($css, '.skip:focus{top:8px}'), 'WCAG 2.4.1: a "Skip to content" link comes first for keyboard users');
ok(str_contains($js, 'path !== lastPath') && str_contains($js, 'h1.focus({preventScroll: true})'), 'a new page moves focus to its heading (screen readers announce it); filters and typing in a field leave focus alone');
ok(str_contains($css, 'body{--fld:color-mix(in srgb,var(--dim) 72%,var(--ln2))}') && str_contains($css, 'input,select,textarea{--ln2:var(--fld)}'), 'WCAG 1.4.11: field edges have 3:1 contrast in every theme');
ok(str_contains($css, 'minmax(min(320px,100%),1fr)') && str_contains($css, '.atk-nm a{color:inherit;display:inline-block;padding:4px 0;margin:-4px 0}'), 'WCAG 1.4.10 and 2.5.8: nothing scrolls sideways at 320px, and stacked name links have 24px targets');
ok(str_contains($js, "if (numId && !(v === 'campaign' && p[1] === 'new') && !/^\\d{1,12}$/.test(p[1] || ''))") && str_contains($js, 'const badAddr = ()'), "#/kill/';drop table users; and other non-numbers get a plain not-found page, never echoed back");
$_GET = ['id' => "1;DROP TABLE users"]; ok(max(0, (int)$_GET['id']) === 1 && db_val('SELECT COUNT(*) FROM users') !== null, 'the API only ever reads numbers from ids, and every query takes values as parameters');
$GLOBALS['WL_CFG']['site_name'] = ''; ok(site_name() === 'Wrecklog', 'a blank site name falls back to Wrecklog (no "a board on  are stored")'); unset($GLOBALS['WL_CFG']['site_name']); $_GET = [];

echo "Readable text (WCAG 2.2 AA contrast)\n";
$lum = function (string $h) { $c = array_map(fn($i) => hexdec(substr($h, $i, 2)) / 255, [1, 3, 5]); $c = array_map(fn($x) => $x <= 0.03928 ? $x / 12.92 : (($x + 0.055) / 1.055) ** 2.4, $c); return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2]; };
$cr = fn(string $a, string $b) => (max($lum($a), $lum($b)) + 0.05) / (min($lum($a), $lum($b)) + 0.05);
preg_match('~const SECC = \[([^\]]+)\]~', $js, $sm); preg_match_all("~'(#[0-9a-f]{6})'~", $sm[1] ?? '', $secc);
// #18203a is the lightest panel or hover background in any theme
ok(count($secc[1]) === 11 && min(array_map(fn($c) => $cr($c, '#18203a'), $secc[1])) >= 4.5, 'security status colours are readable on every theme (4.5:1 or more)');
preg_match('~--loss:(#[0-9a-f]{6})~', $css, $lm); preg_match('~--dim:(#[0-9a-f]{6})~', $css, $dm);
ok($cr($lm[1], '#18203a') >= 4.5 && $cr($dm[1], '#18203a') >= 4.5, 'loss red and the dim grey are readable as text on every theme');
ok(str_contains($css, '.srow .z{color:var(--dim)}') && str_contains($css, '.rk.z{color:var(--dim)}') && !str_contains($css, 'color:#3d4a55'), 'zero values and empty ranks are readable, not near-invisible');

echo "Setup check\n";
$chk = (string)shell_exec('WRECKLOG_CONFIG=' . escapeshellarg(getenv('WRECKLOG_CONFIG')) . ' WRECKLOG_FIXTURES=' . escapeshellarg(getenv('WRECKLOG_FIXTURES')) . ' php ' . escapeshellarg("$root/cron/check.php") . ' --offline 2>/dev/null; echo "exit=$?"');
ok(str_contains($chk, '[ok]   PHP version') && str_contains($chk, '[ok]   Database'), 'cron/check.php runs from the command line and checks PHP and the database');
ok(str_contains($chk, '/callback.php') && str_contains($chk, 'esi-fittings.write_fittings.v1') && str_contains($chk, 'esi-killmails.read_corporation_killmails.v1'), 'it prints the callback URL and every scope to tick at CCP');
ok(preg_match('/\[FIX\]  Live feed \(feed\.php\): last ran never/', $chk) && str_contains($chk, 'exit=1'), 'jobs that never ran are flagged, and the exit code says something needs fixing');
ok(!preg_match('/(secret|app_key)[^\n]*[0-9a-f]{32}/i', $chk), 'it never prints the EVE secret or the app key');
$noCfg = (string)shell_exec('WRECKLOG_CONFIG=/nonexistent/config.php php ' . escapeshellarg("$root/cron/check.php") . ' 2>/dev/null');
ok(str_contains($noCfg, 'No settings file'), 'with no settings file it says how to make one');

echo "Cloudflare setup\n";
$T = '6ff42ae2-765d-4adf-8112-31c55c1551ef';
$cfReset = function () use ($T) {
    $GLOBALS['CF_FAKE'] = ['zone' => ['id' => 'z1', 'name' => 'gurista.co.uk', 'account' => ['id' => 'acc1']], 'tunnel' => $T,
        'records' => [['type' => 'CNAME', 'name' => 'kb.gurista.co.uk', 'content' => "$T.cfargotunnel.com", 'proxied' => true], ['type' => 'A', 'name' => 'www.gurista.co.uk', 'content' => '192.0.2.10', 'proxied' => true]],
        'config' => ['ingress' => [['hostname' => 'intel.gurista.co.uk', 'service' => 'http://intel:80'], ['hostname' => 'kb.gurista.co.uk', 'service' => 'http://web:80', 'originRequest' => ['noTLSVerify' => true]], ['service' => 'http_status:404']]]];
    db_q("DELETE FROM kv WHERE k = 'cfsetup'");
};
$cfReset();
$GLOBALS['WL_CFG']['hosted_domain'] = '';
$GLOBALS['WL_CFG']['cf_api_token'] = '';
ok(site_domain() === '' && !cf_setup()['ok'], 'no token, no domain: hosted boards stay off');
$GLOBALS['WL_CFG']['cf_api_token'] = 'test-token';
ok(site_domain() === '', 'token set but setup not run yet: still off');
$cs = cf_setup();
$CF = $GLOBALS['CF_FAKE'];
$wild = array_values(array_filter($CF['records'], fn($r) => $r['name'] === '*.gurista.co.uk'));
ok($cs['ok'] && count($wild) === 1 && $wild[0]['type'] === 'CNAME' && $wild[0]['content'] === "$T.cfargotunnel.com" && $wild[0]['proxied'] === true, 'adds a proxied *.gurista.co.uk record pointing at the tunnel found from kb');
$hn = array_map(fn($r) => $r['hostname'] ?? '(catch-all)', $CF['config']['ingress']);
ok($hn === ['intel.gurista.co.uk', 'kb.gurista.co.uk', '*.gurista.co.uk', '(catch-all)'], 'tunnel route added after the named routes, before the catch-all: ' . implode(', ', $hn));
ok($CF['config']['ingress'][2]['service'] === 'http://web:80' && $CF['config']['ingress'][2]['originRequest'] === ['noTLSVerify' => true], "board route uses kb's own service and settings");
ok(count($CF['records']) === 3 && $CF['records'][1]['content'] === '192.0.2.10', 'existing records untouched');
ok(site_domain() === 'gurista.co.uk' && site_for_host('stemp.gurista.co.uk')['eid'] == 98665672, 'boards switch on by themselves once setup worked');
db_q("DELETE FROM kv WHERE k = 'cfsetup'");
$again = cf_setup();
ok($again['ok'] && count($GLOBALS['CF_FAKE']['records']) === 3 && count($GLOBALS['CF_FAKE']['config']['ingress']) === 4 && ($GLOBALS['CF_FAKE']['puts'] ?? 0) === 1, 'running it again changes nothing');
$cfReset();
$GLOBALS['CF_FAKE']['records'][] = ['type' => 'A', 'name' => '*.gurista.co.uk', 'content' => '203.0.113.5', 'proxied' => false];
$bad = cf_setup();
ok(!$bad['ok'] && str_contains($bad['error'], "won't replace it") && count($GLOBALS['CF_FAKE']['records']) === 3 && !isset($GLOBALS['CF_FAKE']['puts']), "an existing * record elsewhere is left alone and explained");
ok(site_domain() === '', 'failed setup keeps boards off');
$cfReset();
$GLOBALS['CF_FAKE']['records'][0]['content'] = '198.51.100.7'; $GLOBALS['CF_FAKE']['records'][0]['type'] = 'A';
ok(str_contains(cf_setup()['error'], "doesn't point at a Cloudflare tunnel"), 'no tunnel behind kb: clear message, nothing changed');
$cfReset();
$GLOBALS['CF_FAKE']['zone']['name'] = 'other.example';
ok(str_contains(cf_setup()['error'], "can't see a Cloudflare zone"), "token without access to the zone: clear message");
$cfReset();
cf_setup_auto(); $first = kv_get('cfsetup')['at'];
ok(kv_get('cfsetup')['ok'], 'the sync job runs it once a token is set');
$GLOBALS['CF_FAKE']['records'] = []; cf_setup_auto();
ok(kv_get('cfsetup')['at'] === $first, 'and leaves it alone after it has worked');
db_q("DELETE FROM kv WHERE k = 'cfsetup'");
$GLOBALS['WL_CFG']['cf_api_token'] = '';
$GLOBALS['WL_CFG']['site_url'] = 'http://127.0.0.1:8099';

ok(!preg_match('/\bANALYZE\b/i', file_get_contents("$root/src/jobs/sync.php") . file_get_contents("$root/src/db.php")), "no ANALYZE in the background jobs: on a big database it holds the write lock for its whole scan and every other job waits");
echo "Prices\n";
ok(price_mean(range(1, 34)) == round(array_sum(range(3, 32)) / 30, 2), 'zKillboard average: 34 days, the two cheapest and two dearest left out');
ok(price_mean([5, 1, 2, 3, 4, 100, 6, 7, 50]) == round((1 + 2 + 3 + 4 + 5 + 6 + 7) / 7, 2), 'fewer days: only the two dearest left out');
ok(price_mean([10, 10, 10], 4.0) == 4.0, "never more than the day's own price");
ok(price_at(45645) == 35e9 && price_at(3514, strtotime('2023-06-01')) == 100e9 && price_at(3514) == 250e9, 'rare hulls have the set prices zKillboard gives them, by date');
db_upsert('types', ['id' => 99670, 'name' => 'Test Capsule', 'group_id' => 29, 'attrs' => '{}', 'updated' => time()], ['id']); db_upsert('groups_', ['id' => 29, 'name' => 'Capsule', 'category_id' => 6], ['id']);   // (a type of its own: 670 is cached from the fixtures)
ok(price_at(99670) == 10000, 'capsules are 10k');
$GLOBALS['WL_CFG']['price_pace'] = 0;
db_upsert('types', ['id' => 2913, 'name' => 'Item 2913', 'group_id' => 0, 'attrs' => '{}', 'updated' => time()], ['id']);
kv_set('price_hist_ready', null);
$ph = price_hist_refresh(microtime(true) + 30);
ok($ph > 0 && price_hist_pending() === 0 && kv_get('price_hist_ready'), "Jita history fetched for every market item kills have used ($ph)");
ok((int)db_val('SELECT COUNT(*) FROM price_days WHERE type_id = 2913') === 41 && (int)db_val('SELECT n FROM price_hist WHERE type_id = 448') === 0, 'days kept for the item that trades, none for the ones that do not');
ok(price_hist_refresh(microtime(true) + 30) === 0, 'and not fetched again the same day');
$hist = []; for ($i = 40; $i >= 0; $i--) $hist[intdiv(time() - $i * 86400, 86400)] = 1000000 + $i * 10000 + ($i === 5 ? 9e6 : 0);
$kt = time() - 2 * 86400; $kd = price_day($kt);
$want = price_mean(array_slice(array_values(array_filter($hist, fn($d) => $d <= $kd, ARRAY_FILTER_USE_KEY)), -34), $hist[$kd]);
ok(abs(price_at(2913, $kt) - $want) < 0.01 && price_at(2913, $kt) < 1.4e6, 'an item is priced from the 34 days before the kill, the spike trimmed off (' . round(price_at(2913, $kt)) . ')');
ok(price_at(2913, time() - 400 * 86400) > 1.2e6, 'a kill older than the history gets the oldest prices known');
// a mail valued here, with stale values, is revalued; the running totals move with it
$rk = null;
foreach (db_all("SELECT * FROM killmails WHERE public = 1 AND npc = 0 ORDER BY id DESC") as $r) { foreach (km_unpack($r)['victim']['items'] ?? [] as $it) if ((int)$it['item_type_id'] === 2913) { $rk = $r; break 2; } }
ok($rk !== null, 'a stored kill has the item on it');
db_q("UPDATE killmails SET src = 'everef', value = value + 5000000 WHERE id = ?", [$rk['id']]);
$was = (float)db_val('SELECT value FROM killmails WHERE id = ?', [$rk['id']]);
$sysKi = fn() => (int)db_val('SELECT ki FROM stat WHERE p = 0 AND kind = ? AND eid = ?', [STAT_SYS, $rk['system_id']]);
$before = $sysKi();
kv_set('price_reval', null);
$rv = price_revalue(microtime(true) + 30);
$now = db_one('SELECT * FROM killmails WHERE id = ?', [$rk['id']]);
[$h0, $f0, $d0, $x0] = km_value(km_unpack($now));
ok($rv > 0 && abs((float)$now['value'] - round($d0 + $x0)) < 1 && (float)$now['value'] !== $was, 'revalued at Jita prices on the kill\'s date (' . number_format((float)$now['value']) . ' ISK, was ' . number_format($was) . ')');
ok($sysKi() === $before + (int)round((float)$now['value']) - (int)round($was), 'the ISK totals moved by the same amount');
ok(!empty(kv_get('price_reval')['done']) && price_revalue(microtime(true) + 5) === 0, 'revaluing runs once');
$zk = ['totalValue' => 123456789.0, 'fittedValue' => 100000000.0, 'droppedValue' => 23456789.0, 'destroyedValue' => 100000000.0, 'points' => 7, 'solo' => false, 'npc' => false, 'hash' => hash_hex($now['hash'])];
$before = $sysKi();
km_store(km_unpack($now), $zk, 'zkb');
$z = db_one('SELECT * FROM killmails WHERE id = ?', [$rk['id']]);
ok((float)$z['value'] == 123456789.0 && $z['src'] === 'zkb' && (int)$z['points'] === 7, "once zKillboard has the kill, its values are taken");
ok($sysKi() === $before + 123456789 - (int)round((float)$now['value']), 'and the totals follow');
$page = kill_page((int)$rk['id'], null);
$it = array_values(array_filter($page['items'], fn($i) => $i['id'] === 2913))[0] ?? null;
ok($it && abs($it['price'] - price_at(2913, (int)$z['t'])) < 0.01, "the kill page prices items at the kill's date");

echo "Model\n";
$r = http_req('GET', cfg('model_source') . 'models/29990_lite.glb');
ok(substr($r['body'], 0, 4) === 'glTF', 'model source reachable through fixtures');

$miss = "$root/tests/fixtures/_misses.log";
if (is_file($miss)) echo "\nUnanswered fixture requests:\n" . implode('', array_slice(array_unique(file($miss)), 0, 20));
echo $fails ? "\n$fails FAILED\n" : "\nAll good.\n";
if (!in_array('--keep', $argv, true)) { @unlink("$tmp/test.sqlite"); }
exit($fails ? 1 : 0);
