<?php
// Updates from the command line.
//   php cron/update.php          show what's new on GitHub
//   php cron/update.php --apply  install it now
require __DIR__ . '/../bootstrap.php';
if (PHP_SAPI !== 'cli') exit("Run from the command line.\n");
// a running import (or any background job) steps aside while this saves, like it does for the live feed: during a
// downtime import the writer barely lets go of the database, and the updater gave up with "database is locked"
$GLOBALS['WL_PRIO'] = true; db_prio_mark(true); register_shutdown_function(fn() => db_prio_mark(false));
$s = upd_check(true);
if (empty($s['configured'])) exit("Set update_repo (or UPDATE_REPO in .env) first.\n");
if ($s['error']) exit("Could not check: {$s['error']}\n");
$inst = $s['installed']['sha'] ? substr($s['installed']['sha'], 0, 7) : 'a zip (no commit yet)';
echo "Installed: $inst\nOn GitHub ({$s['repo']}, {$s['branch']}): " . substr($s['head']['sha'], 0, 7) . " - {$s['head']['msg']}\n";
if (!$s['available']) exit("Up to date.\n");
if ($s['ahead']) foreach ($s['commits'] as $c) echo "  {$c['sha']}  {$c['msg']}\n";
if (!in_array('--apply', $argv, true)) exit("Run with --apply to install.\n");
$lock = fopen(WL_ROOT . '/data/feed.lock', 'ce');   // close-on-exec: nothing this starts keeps the feed's lock
flock($lock, LOCK_EX);
$GLOBALS['WL_UPD_ECHO'] = true;   // show the progress bar in the console
$r = upd_apply();
$GLOBALS['WL_UPD_ECHO'] = false; echo "\n";
echo $r['ok'] ? "Updated: {$r['changed']} files changed, {$r['removed']} removed.\n" . ($r['rebuild'] ? "This update changed the Docker setup: run docker compose up -d --build\n" : '') . ($r['setup'] ? "This update changed windows\\setup.ps1: run it again\n" : '') : "Update failed: {$r['error']}\n";
