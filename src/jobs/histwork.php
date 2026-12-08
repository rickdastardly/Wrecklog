<?php
// One day of the history import, prepared for the writer (see src/histpar.php). Started by the history job while
// the site is down for the import; not meant to be run by hand.
require __DIR__ . '/../bootstrap.php';
@set_time_limit(0);
if (PHP_SAPI === 'cli' && ($argv[1] ?? '') === '--warm') { hist_warm(); exit; }
if (PHP_SAPI === 'cli' && ($argv[1] ?? '') === '--ckpt') { hist_ckpt_run((int)($argv[2] ?? 0)); exit; }
if (PHP_SAPI !== 'cli' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $argv[1] ?? '')) exit("Usage: php src/jobs/histwork.php YYYY-MM-DD\n");
$t = microtime(true);
$n = hist_work_day($argv[1]);
echo gmdate('H:i:s'), " {$argv[1]}: $n kills prepared in ", round(microtime(true) - $t, 1), " s\n";
