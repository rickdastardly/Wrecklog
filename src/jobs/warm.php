<?php
// Started by the feed job when pages have asked for cached answers to be worked out again (bg_refresh): does them in the
// background, so the next visitor gets the fresh one and nobody waits. One at a time.
require __DIR__ . '/../bootstrap.php';
if (PHP_SAPI !== 'cli') exit("Run from the command line.\n");
try { job_stops(); } catch (Throwable $e) {}   // a stuck warm job started by a page (the site's own container with Docker, where no other job starts) is ended by the next one a page starts
$lock = fopen(WL_ROOT . '/data/warm.lock', 'ce');
if (!flock($lock, LOCK_EX | LOCK_NB)) exit(0);
job_start('warm');   // Site admin › Server shows it running, and can stop it
@set_time_limit(300);
$until = microtime(true) + 240;
$n = 0;
// pages add notes while this runs (a first look at a big alliance waits on it): the list is read again after each
// one, so a page that's waiting goes next, not after everything that was noted before it
$done = [];
while (microtime(true) < $until) {
    // an update is waiting: end, so this script isn't in use when it's replaced (Windows can't replace a running one)
    if (upd_busy()) break;
    db_ckpt_wait();   // the write-ahead log is waiting for long reads to end: start no new one until it has started over
    $what = null;
    foreach (warm_wanted() as $w) if (!isset($done[$w])) { $what = $w; break; }
    if ($what === null) break;
    $done[$what] = 1;   // once a run, even if its note can't be removed
    @unlink(warm_dir() . "/$what.want");
    try {
        if (warm_one($what)) $n++;
    } catch (Throwable $e) { wl_log("warm $what: " . $e->getMessage()); }
}
if ($n > 5) wl_log("warm: refreshed $n cached answers");
