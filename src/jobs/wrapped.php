<?php
// Started by the feed job when there's something to do (wrapped_start): the year's top pilots, and from 20 December to
// 7 January all of EVE's year, for the front page (src/wrapped.php). In its own process, so nothing else holds it up.
require __DIR__ . '/../bootstrap.php';
if (PHP_SAPI !== 'cli') exit("Run from the command line.\n");
$lock = fopen(WL_ROOT . '/data/wrapped.lock', 'ce');
if (!flock($lock, LOCK_EX | LOCK_NB)) exit(0);
job_start('wrapped');   // Site admin › Server shows it running, and can stop it
@set_time_limit(1800);
wrapped_run(microtime(true) + 900);
