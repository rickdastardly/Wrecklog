<?php
// Run every minute (crontab: * * * * * php /path/to/wrecklog/cron/history.php)
// Imports the full killmail history from EVE Ref's daily archives, newest days first.
// For a faster first import over SSH, give it longer:  php cron/history.php 3600
require __DIR__ . '/../bootstrap.php';
if (PHP_SAPI !== 'cli') exit("Run from the command line.\n");
$lock = fopen(WL_ROOT . '/data/history.lock', 'c');
if (!flock($lock, LOCK_EX | LOCK_NB)) exit(0);
kv_set('cron_history_at', time());
@set_time_limit(0);
$budget = max(10, (int)($argv[1] ?? 50));
$before = hist_state();
if (!empty($before['fast']) && !$before['paused'] && $before['enabled'] && !hist_status()['complete']) {
    // fast import: keep going for 10 minutes at a time (the runs started meanwhile see the lock and leave), give the
    // database a bigger memory cache, and leave the catch-up counting for later
    $GLOBALS['WL_HIST_FAST'] = true;
    if (db_is_sqlite()) db()->exec('PRAGMA cache_size = -262144');
    $s = hist_run(microtime(true) + 600);
    stat_backfill(microtime(true) + 5);
    item_backfill(microtime(true) + 3);
} else {
    $s = hist_run(microtime(true) + $budget * 0.7);
    // count mails stored before 1.7.0 into the rankings, a little every minute
    stat_backfill(microtime(true) + max(5, $budget * 0.3));
    // and the items of mails stored before item pages, for those pages
    item_backfill(microtime(true) + max(3, $budget * 0.15));
}
if ($s['kills'] > $before['kills']) wl_log('history: ' . ($s['kills'] - $before['kills']) . ' kills stored, now back to ' . ($s['oldest'] ?? '?'));
if (PHP_SAPI === 'cli' && in_array('-v', $argv, true)) echo json_encode(hist_status(), JSON_PRETTY_PRINT), "\n";
