<?php
/* Run every minute:  * * * * * php /path/to/wrecklog/cron/feed.php
   Reads live kills (Wreckwire, from zKillboard's R2Z2; RedisQ as a fallback) for ~50 seconds, then fetches queued mails and backfills. */
require __DIR__ . '/../bootstrap.php';
if (PHP_SAPI !== 'cli') exit("Run from the command line.\n");
$lock = fopen(WL_ROOT . '/data/feed.lock', 'c');
if (!flock($lock, LOCK_EX | LOCK_NB)) exit(0);
// Downtime import: the history writer is the database's only writer, so its memory cache stays good (any other
// process saving anything makes SQLite throw that cache away, and on this kind of disk reading it back is most of
// the import's time). Live kills are kept in files meanwhile and the writer stores them first, every few seconds.
if (dt_import()) {
    @touch(WL_ROOT . '/data/stats/feed_at');
    $GLOBALS['WL_PRIO'] = true; db_prio_mark(true); upd_run_pending(); db_prio_mark(false);   // an "Update now" gets its turn at the database
    $GLOBALS['WL_PRIO'] = false;
    $n = live_spool((int)($argv[1] ?? 55) - 8);
    if ($n) wl_log("feed: $n live kills handed to the history writer");
    front_refresh_start();   // for the owner (reads only, in its own process)
    exit(0);
}
live_spool_drain(microtime(true) + 20);   // any left from a downtime import
kv_set('cron_feed_at', time());
$start = microtime(true);
$GLOBALS['WL_PRIO'] = true;   // live kills come first: a running history import steps aside while this saves (db_prio_mark)
$budget = (int)($argv[1] ?? 55);

// an admin pressed "Update now": install it first, then carry on (the new code runs from the next request)
upd_run_pending();

// indexes added in later versions, built here rather than holding up a page
db_late_indexes();

// a board created moments ago gets its zKillboard history first
foreach (db_all('SELECT * FROM boards WHERE backfill_done = 0 ORDER BY created LIMIT 2') as $b) backfill_step($b);
foreach (db_all('SELECT tag FROM pulls WHERE done = 0 ORDER BY requested DESC LIMIT 3') as $p) pull_step($p['tag'], microtime(true) + 8);
$n = queue_drain($start + min(20, $budget / 2));
$live = (cfg('store_all', true) || db_val('SELECT COUNT(*) FROM boards') || db_val('SELECT COUNT(*) FROM watches')) ? live_listen((int)max(10, $budget - (microtime(true) - $start) - 8)) : 0;
$n += queue_drain($start + $budget);
front_refresh_start();   // the front page is read from a file this keeps fresh (built in its own process)
try { srv_sample(); } catch (Throwable $e) { wl_log('server sample: ' . $e->getMessage()); }   // Site admin › Server, every 5 minutes
$alerts = alerts_run();
$pushed = push_run();
if ($n || $live || $alerts || $pushed) wl_log("feed: stored $n queued, $live live" . ($alerts ? ", $alerts watchlist alerts" : '') . ($pushed ? ", $pushed notifications" : ''));
