<?php
// Started by the sync job when a backup is due (backup_auto): copies the database in its own process, so the sync
// carries on meanwhile. A full history takes hours to copy, so there's no time limit; Site admin › Server shows it
// running and can stop it. One at a time.
require __DIR__ . '/../bootstrap.php';
if (PHP_SAPI !== 'cli') exit("Run from the command line.\n");
$lock = fopen(WL_ROOT . '/data/backup.lock', 'ce');
if (!flock($lock, LOCK_EX | LOCK_NB)) exit(0);
job_start('backup');
@set_time_limit(0);
backup_run();
