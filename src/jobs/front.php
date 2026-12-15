<?php
// Started by the feed job: builds the front page into data/cache/front.json.gz (front_refresh), in its own process so
// the feed never waits for it. One at a time.
require __DIR__ . '/../bootstrap.php';
if (PHP_SAPI !== 'cli') exit("Run from the command line.\n");
$lock = fopen(WL_ROOT . '/data/front.lock', 'ce');
if (!flock($lock, LOCK_EX | LOCK_NB)) exit(0);
job_start('front');   // Site admin › Server shows it running, and can stop it
@set_time_limit(300);   // a piece that runs longer is skipped for an hour next time (front_refresh)
if (dt_import() && front_read() && !in_array('--now', $argv, true)) exit(0);   // see front_refresh_start
try { front_refresh(in_array('--now', $argv, true)); } catch (Throwable $e) { wl_log('front page: ' . $e->getMessage()); }
