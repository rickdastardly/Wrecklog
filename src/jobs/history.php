<?php
// Run every minute (crontab: * * * * * php /path/to/wrecklog/cron/history.php)
// Imports the full killmail history from EVE Ref's daily archives, newest days first.
// For a faster first import over SSH, give it longer:  php cron/history.php 3600
require __DIR__ . '/../bootstrap.php';
if (PHP_SAPI !== 'cli') exit("Run from the command line.\n");
// downtime with the import (Site admin › Downtime): nobody is browsing, so run flat out. PHP's JIT makes the packing
// and counting about a tenth quicker; if it isn't on, run again with it (once; carry on here if that can't start)
if (dt_import() && !getenv('WL_JIT') && function_exists('proc_open') && !(function_exists('opcache_get_status') && (opcache_get_status(false)['jit']['on'] ?? false))) {
    $cmd = [PHP_BINARY, '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=tracing', '-d', 'opcache.jit_buffer_size=128M', $_SERVER['argv'][0] ?? __FILE__, ...array_slice($argv, 1)];
    $p = @proc_open($cmd, [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR], $pipes, null, getenv() + ['WL_JIT' => '1']);
    if (is_resource($p)) exit(proc_close($p));
}
$lock = fopen(WL_ROOT . '/data/history.lock', 'ce');
if (!flock($lock, LOCK_EX | LOCK_NB)) exit(0);
job_start('history');   // Site admin › Server shows it running, and can stop it
kv_set('cron_history_at', time());
@set_time_limit(0);
$budget = max(10, (int)($argv[1] ?? 50));
// php cron/history.php 50 --recheck: check the whole history for holes again, from the newest day
if (in_array('--recheck', $argv, true)) { hist_audit_restart(); echo "The history check starts again from the newest day.\n"; }
$before = hist_state();
if (dt_import() && !$before['paused'] && $before['enabled'] && !hist_status()['complete']) {
    // flat out: almost an hour at a time (the runs started meanwhile see the lock and leave), longer transactions, no
    // waiting for pages, a big database cache (import_cache_mb, 1 GB by default) and more days downloading ahead
    $GLOBALS['WL_HIST_FAST'] = true; $GLOBALS['WL_HIST_MAX'] = true;
    if (db_is_sqlite()) db()->exec('PRAGMA cache_size = -' . (hist_cache_mb() * 1024));   // a fifth of the machine's memory, unless import_cache_mb says otherwise
    // and its saves and checkpoints don't wait for the disk to confirm each write: the operating system writes them
    // out moments later. (If Windows crashed or the power failed mid-import, the database could be damaged and would
    // have to be restored from a backup; a PHP error or a stopped job can't do that.)
    if (db_is_sqlite()) db()->exec('PRAGMA synchronous = OFF');
    // with several worker processes preparing days (src/histpar.php), this one only writes; import_workers 1 turns that off
    $until = microtime(true) + max(5, (int)(getenv('WL_HIST_SECS') ?: 3300));
    hist_par_release_indexes();   // the page indexes stay: without them the site hung for the owner during the import
    $s = function_exists('proc_open') && (int)cfg('import_workers', 0) !== 1 ? hist_run_par($until) : hist_run($until);
} elseif (!empty($before['fast']) && !$before['paused'] && $before['enabled'] && !hist_status()['complete']) {
    // fast import: keep going for 10 minutes at a time (the runs started meanwhile see the lock and leave), give the
    // database a bigger memory cache, and leave the catch-up counting for later
    $GLOBALS['WL_HIST_FAST'] = true;
    if (db_is_sqlite()) db()->exec('PRAGMA cache_size = -262144');
    $s = hist_run(microtime(true) + 600);
    stat_backfill(microtime(true) + 5);
    item_backfill(microtime(true) + 3);
} else {
    $s = hist_run(microtime(true) + $budget * 0.7);
    // once the import is complete: look for days with kills missing, a few seconds a minute, and queue them to import again
    if (!dt_import()) { try { hist_audit(microtime(true) + max(3, $budget * 0.1)); } catch (Throwable $e) { wl_log('history check: ' . $e->getMessage()); } }
    // count mails stored before 1.7.0 into the rankings, a little every minute
    stat_backfill(microtime(true) + max(5, $budget * 0.3));
    // and the items of mails stored before item pages, for those pages
    item_backfill(microtime(true) + max(3, $budget * 0.15));
}
// downtime "until the import is complete": that's now
$dt = dt_get();
// the page indexes go back before anyone browses again: at the end of the import, or once the downtime is over
if (kv_get('late_ix_held') && (hist_status()['complete'] || !dt_import())) hist_par_release_indexes();
// and the pilot rows the import held back (inv_hold_on) go into place: all at once at the end of the import, while the
// site is still down; a slice every run if the downtime ended first
if (db_is_sqlite() && inv_hold_exists()) {
    try {
        if (dt_import() && hist_status()['complete']) inv_hold_merge(true);
        elseif (!dt_import()) inv_hold_merge(false, microtime(true) + max(5, $budget * 0.3));
    } catch (Throwable $e) { wl_log('history: held pilot rows: ' . $e->getMessage()); }
}
if ($dt && $dt['end'] === null && (int)$dt['start'] <= time() && hist_status()['complete'] && !inv_hold_exists()) dt_end('the history import is complete');
// the tables the last step set aside, emptied a little every minute once the site is back
// (gently: a few seconds a minute, and not while the feed still has kills queued from a downtime)
if (!dt_import() && !glob(WL_ROOT . '/data/history/live/*.json')) { try { inv_trash_clear(microtime(true) + 3); } catch (Throwable $e) { wl_log('history: clearing old pilot rows: ' . $e->getMessage()); } }
if ($s['kills'] > $before['kills']) wl_log('history: ' . ($s['kills'] - $before['kills']) . ' kills stored, now back to ' . ($s['oldest'] ?? '?'));
if (PHP_SAPI === 'cli' && in_array('-v', $argv, true)) echo json_encode(hist_status() + ['flatOut' => !empty($GLOBALS['WL_HIST_MAX']), 'jit' => function_exists('opcache_get_status') && (opcache_get_status(false)['jit']['on'] ?? false)], JSON_PRETTY_PRINT), "\n";

// last, the feed started again if it's late (src/keepalive.php). The lock is let go first: on Windows the new process
// would get a copy of history.lock, and keep the import out for as long as it ran.
flock($lock, LOCK_UN); fclose($lock);
keep_alive('history');
