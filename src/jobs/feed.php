<?php
/* Run every minute:  * * * * * php /path/to/wrecklog/cron/feed.php
   Reads live kills (Wreckwire, from zKillboard's R2Z2; RedisQ as a fallback) for ~50 seconds, then fetches queued mails and backfills. */
require __DIR__ . '/../bootstrap.php';
if (PHP_SAPI !== 'cli') exit("Run from the command line.\n");
$lock = fopen(WL_ROOT . '/data/feed.lock', 'ce');
if (!flock($lock, LOCK_EX | LOCK_NB)) exit(0);
/** Let go of the feed's lock, before starting other jobs (see the end of this file). */
function feed_spawn_last($lock): void { flock($lock, LOCK_UN); fclose($lock); }
job_start('feed');   // Site admin › Server shows it running, and can stop it
// Downtime import: the history writer is the database's only writer, so its memory cache stays good (any other
// process saving anything makes SQLite throw that cache away, and on this kind of disk reading it back is most of
// the import's time). Live kills are kept in files meanwhile and the writer stores them first, every few seconds.
if (dt_import()) {
    @touch(WL_ROOT . '/data/stats/feed_at');
    $GLOBALS['WL_PRIO'] = true; db_prio_mark(true); upd_run_pending(); db_prio_mark(false);   // an "Update now" gets its turn at the database
    $GLOBALS['WL_PRIO'] = false;
    $n = live_spool((int)($argv[1] ?? 55) - 8);
    if ($n) wl_log("feed: $n live kills handed to the history writer");
    feed_spawn_last($lock);
    keep_alive('feed');   // the sync and history jobs started if they're late, Run now from Site admin (src/keepalive.php)
    front_refresh_start();   // for the owner (reads only, in its own process)
    exit(0);
}
// any left from a downtime import: up to 30 s a run, said in the log, so the catch-up can be followed
$t = microtime(true); $dn = live_spool_drain(microtime(true) + 30);
if ($dn) wl_log(sprintf('feed: %d kills stored from the downtime queue in %.0f s, %d left', $dn, microtime(true) - $t, count(glob(WL_ROOT . '/data/history/live/*.json') ?: [])));
kv_set('cron_feed_at', time());
$start = microtime(true);
// each step's time, in the log when a run goes long, so a slow one can be found
$steps = []; $step = function (string $name) use (&$steps, &$tStep) { $now = microtime(true); $steps[$name] = round($now - ($tStep ?? $now), 1); $tStep = $now; };
$tStep = microtime(true);
$GLOBALS['WL_PRIO'] = true;   // live kills come first: a running history import steps aside while this saves (db_prio_mark)
$budget = (int)($argv[1] ?? 55);

// an admin pressed "Update now": install it first, then carry on (the new code runs from the next request)
upd_run_pending();

// indexes added in later versions, built here rather than holding up a page
db_late_indexes();
$step('start');

// a board created moments ago gets its zKillboard history first
foreach (db_all('SELECT * FROM boards WHERE backfill_done = 0 ORDER BY created LIMIT 2') as $b) backfill_step($b);
foreach (db_all('SELECT tag FROM pulls WHERE done = 0 ORDER BY requested DESC LIMIT 3') as $p) pull_step($p['tag'], microtime(true) + 8);
$step('boards and pulls');
$n = queue_drain($start + min(20, $budget / 2));
$step('queue');
$live = (cfg('store_all', true) || db_val('SELECT COUNT(*) FROM boards') || db_val('SELECT COUNT(*) FROM watches')) ? live_listen((int)max(10, $budget - (microtime(true) - $start) - 8)) : 0;
$step('live');
$n += queue_drain($start + $budget);
$step('queue again');
try { srv_sample(); } catch (Throwable $e) { wl_log('server sample: ' . $e->getMessage()); }   // Site admin › Server, every 5 minutes
$step('server sample');
$alerts = alerts_run();
$step('alerts');
$pushed = push_run();
$step('notifications');
if (microtime(true) - $start > $budget + 30) wl_log('feed: a long run (' . round(microtime(true) - $start) . ' s): ' . implode(', ', array_map(fn($k, $v) => "$k {$v} s", array_keys($steps), $steps)));
if ($n || $live || $alerts || $pushed) wl_log("feed: stored $n queued, $live live" . ($alerts ? ", $alerts watchlist alerts" : '') . ($pushed ? ", $pushed notifications" : ''));

// last, the jobs this one starts in their own processes. The lock is let go first: on Windows a new process gets a copy
// of every file this one has open, feed.lock among them, so a cache refresher or a sync started from here kept every
// feed out for as long as it ran, and live kills stopped coming in.
feed_spawn_last($lock);
// a job that's late (its scheduled task or cron line stopped starting it) or asked for in Site admin is started here
keep_alive('feed');
front_refresh_start();   // the front page is read from a file this keeps fresh (built in its own process)
wrapped_start();   // the year's top pilots and all of EVE's year, when they're due (wrapped.php)
warm_start();   // cached answers pages found old (bg_refresh), worked out again in their own process
