<?php
// Run every minute (crontab: * * * * * php /path/to/wrecklog/cron/history.php)
// Imports the full killmail history from EVE Ref's daily archives, newest days first.
// For a faster first import over SSH, give it longer:  php cron/history.php 3600
// This file only hands over to src/jobs/history.php. Keep it unchanged: Windows locks a running script,
// so an update could not replace it while the job runs. The work itself lives in src/jobs/ and updates freely.
require __DIR__ . '/../src/jobs/history.php';
