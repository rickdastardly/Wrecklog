<?php
// Started by the feed job when pages have asked for cached answers to be worked out again (bg_refresh): does them in the
// background, so the next visitor gets the fresh one and nobody waits. One at a time.
require __DIR__ . '/../bootstrap.php';
if (PHP_SAPI !== 'cli') exit("Run from the command line.\n");
$lock = fopen(WL_ROOT . '/data/warm.lock', 'c');
if (!flock($lock, LOCK_EX | LOCK_NB)) exit(0);
job_start('warm');   // Site admin › Server shows it running, and can stop it
@set_time_limit(300);
$until = microtime(true) + 240;
$n = 0;
foreach (warm_wanted() as $what) {
    if (microtime(true) > $until) break;
    @unlink(warm_dir() . "/$what.want");
    if (!preg_match('/^(fits)-(\d{1,12})$/', $what, $m)) continue;
    try {
        match ($m[1]) { 'fits' => hull_fits((int)$m[2], true) };
        $n++;
    } catch (Throwable $e) { wl_log("warm $what: " . $e->getMessage()); }
}
if ($n > 5) wl_log("warm: refreshed $n cached answers");
