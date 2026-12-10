<?php
// Run every 15 minutes (crontab: */15 * * * * php /path/to/wrecklog/cron/sync.php)
// Private ESI killmails, corp membership, prices, Discord posts.
require __DIR__ . '/../bootstrap.php';
if (PHP_SAPI !== 'cli') exit("Run from the command line.\n");
$lock = fopen(WL_ROOT . '/data/sync.lock', 'c');
if (!flock($lock, LOCK_EX | LOCK_NB)) exit(0);
job_start('sync');   // Site admin › Server shows it running, and can stop it
@set_time_limit(1800);   // never stuck for hours: on Windows this counts real time
kv_set('cron_sync_at', time());

prices_refresh();
upd_check();   // asks GitHub at most every 6 hours
$users = db_all('SELECT * FROM users');
affiliation_refresh(array_map(fn($u) => (int)$u['character_id'], $users));
$q = 0;
foreach (db_all('SELECT * FROM users WHERE refresh IS NOT NULL AND last_sync < ?', [time() - 600]) as $u) $q += esi_sync_user($u);
$stored = queue_drain(microtime(true) + 120);
discord_notify();
sites_discord();
$mr = sites_monthly();
if ($mr) wl_log("sync: posted $mr monthly reports");
cf_setup_auto();
$dg = board_digests();
if ($dg) wl_log("sync: sent $dg weekly summaries");
$pruned = prune();
roll_prune();
scan_prune(); rate_prune(); srv_prune(); since_prune(); file_cache_prune();
systems_fill();
zkb_refresh_queued(microtime(true) + 60);   // zKillboard figures pages showed while they were old
$ws = dt_import() ? ['details' => 0, 'kills' => 0] : war_sync(microtime(true) + 90);   // not while the import runs flat out
if ($ws['details'] || $ws['kills']) wl_log("sync: wars {$ws['details']} updated, {$ws['kills']} war kills queued");
hull_classes();
$tm = types_meta_backfill(microtime(true) + 60);
if ($tm) wl_log("sync: meta groups for $tm item types");
$packed = pack_compact(microtime(true) + 60);
if ($packed) wl_log("sync: packed $packed mails");
// after the storage upgrade, give the space back once (SQLite only; MySQL: OPTIMIZE TABLE killmails)
// the number of killmails stored, for the front page: counted here, in the background, every 6 hours (it reads a whole index); Site admin uses it too
if (((kv_get('km_total')['at'] ?? 0) < time() - 6 * 3600)) { $t = microtime(true); kv_set('km_total', ['n' => (int)db_val('SELECT COUNT(*) FROM killmails'), 'private' => (int)db_val('SELECT COUNT(*) FROM killmails WHERE public = 0'), 'at' => time()]); wl_log(sprintf('sync: counted the stored killmails in %.0f s', microtime(true) - $t)); }
// all-time ranks for the stats boxes (stat_rank_build): a few scans of the all-time totals, every 6 hours
if (!dt_import() && stat_ready()['ready'] && (int)kv_get('stat_rank_at', 0) < time() - 6 * 3600) { $t = microtime(true); $n = stat_rank_build(); wl_log(sprintf('sync: ranks rebuilt (%d rows) in %.0f s', $n, microtime(true) - $t)); }
// table statistics for SQLite's query planner, once a day. Without them it guesses which index to use, and on 96 million
// mails a wrong guess reads the whole history instead of a day of it. analysis_limit samples each index (seconds, not hours).
if (db_is_sqlite() && !dt_import() && (int)kv_get('analyze_at', 0) < time() - 86400) { $t = microtime(true); db_analyze(); kv_set('analyze_at', time()); wl_log(sprintf('sync: planner statistics updated in %.0f s', microtime(true) - $t)); }
if (kv_get('vacuum') && db_is_sqlite()) { kv_set('vacuum', false); db()->exec('VACUUM'); wl_log('sync: database compacted'); }
if ($pruned) wl_log("sync: pruned $pruned old kills");

// the nightly backup (it can take a while on a big database, so it comes last but one)
if (!dt_import()) backup_auto();   // a backup reads the whole database: after the import, not during it

// keep zKillboard summaries warm for boards
foreach (db_all('SELECT kind, entity_id FROM boards') as $b) zkb_stats($b['kind'] === 'char' ? 'character' : 'corporation', (int)$b['entity_id']);
if ($q || $stored) wl_log("sync: $q listed from ESI, $stored stored");
