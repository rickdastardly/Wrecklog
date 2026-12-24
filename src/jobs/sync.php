<?php
// Run every 15 minutes (crontab: */15 * * * * php /path/to/wrecklog/cron/sync.php)
// Private ESI killmails, corp membership, prices, Discord posts.
require __DIR__ . '/../bootstrap.php';
if (PHP_SAPI !== 'cli') exit("Run from the command line.\n");
$lock = fopen(WL_ROOT . '/data/sync.lock', 'ce');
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
donations_sync();   // ISK given to the donation character unlocks the faction themes (at most once an hour)
$mr = sites_monthly();
if ($mr) wl_log("sync: posted $mr monthly reports");
cf_setup_auto();
$dg = board_digests();
if ($dg) wl_log("sync: sent $dg weekly summaries");
$pruned = prune();
roll_prune();
scan_prune(); rate_prune(); srv_prune(); since_prune(); file_cache_prune();
$wp = warm_popular();   // the busiest corps and alliances: their panels ready before anyone asks
if ($wp) wl_log("sync: $wp panels of busy corps and alliances noted for the warm job");
systems_fill();
zkb_refresh_queued(microtime(true) + 60);   // zKillboard figures pages showed while they were old
$ws = dt_import() ? ['details' => 0, 'kills' => 0] : war_sync(microtime(true) + 90);   // not while the import runs flat out
if ($ws['details'] || $ws['kills']) wl_log("sync: wars {$ws['details']} updated, {$ws['kills']} war kills queued");
hull_classes();
// values as zKillboard works them out: Jita's daily price history, then the mails valued here before it was in (prices.php)
$ph = price_hist_refresh(microtime(true) + (int)cfg('price_seconds', 120));
if ($ph) wl_log("sync: Jita price history for $ph item types" . (($left = price_hist_pending()) ? ", $left to go" : ''));
if (!dt_import()) { $rv = price_revalue(microtime(true) + (int)cfg('revalue_seconds', 120)); if ($rv) wl_log("sync: $rv kills revalued at Jita prices"); }
$tm = types_meta_backfill(microtime(true) + 60);
if ($tm) wl_log("sync: meta groups for $tm item types");
$packed = pack_compact(microtime(true) + 60);
if ($packed) wl_log("sync: packed $packed mails");
// after the storage upgrade, give the space back once (SQLite only; MySQL: OPTIMIZE TABLE killmails)
// the number of killmails stored, for the front page: counted here, in the background, every 6 hours (it reads a whole index); Site admin uses it too
if (((kv_get('km_total')['at'] ?? 0) < time() - 6 * 3600) || empty(kv_get('km_total')['maxid'])) {   // (counts from before 1.53.2 lack the id they were taken at)
    $t = microtime(true); kv_set('km_total', km_count()); wl_log(sprintf('sync: counted the stored killmails in %.0f s', microtime(true) - $t)); }
// all-time ranks for the stats boxes (stat_rank_build): a few scans of the all-time totals, every 6 hours
if (!dt_import() && stat_ready()['ready'] && (int)kv_get('stat_rank_at', 0) < time() - 6 * 3600) { $t = microtime(true); $n = stat_rank_build(); wl_log(sprintf('sync: ranks rebuilt (%d rows) in %.0f s', $n, microtime(true) - $t)); }
// the year's top pilots for Wrapped (wrapped.php), so no page adds them up
if (!dt_import() && stat_ready()['ready']) wrapped_ranks_run();
// all of EVE's year, for the front page in the first week of January: a month at a time from 20 December (wrapped.php)
if (!dt_import() && stat_ready()['ready'] && eve_wrapped_run(microtime(true) + 60)) wl_log("sync: all of EVE's Wrapped is up to date");
if (kv_get('vacuum') && db_is_sqlite()) { kv_set('vacuum', false); db()->exec('VACUUM'); wl_log('sync: database compacted'); }
if ($pruned) wl_log("sync: pruned $pruned old kills");

// keep zKillboard summaries warm for boards
foreach (db_all('SELECT kind, entity_id FROM boards') as $b) zkb_stats($b['kind'] === 'char' ? 'character' : 'corporation', (int)$b['entity_id']);
if ($q || $stored) wl_log("sync: $q listed from ESI, $stored stored");

// last, the nightly backup, in its own process. This job's lock is let go first: a process started from here gets a
// copy of every file this one has open, the lock among them (on Windows as on Linux), and a backup holding sync.lock
// kept every sync out for the hours it ran. A sync that starts meanwhile can't start a second backup (backup.lock).
flock($lock, LOCK_UN); fclose($lock);
if (!dt_import()) backup_auto();   // a backup reads the whole database: after the import, not during it
