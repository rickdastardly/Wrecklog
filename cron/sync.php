<?php
// Run every 15 minutes (crontab: */15 * * * * php /path/to/wrecklog/cron/sync.php)
// Private ESI killmails, corp membership, prices, Discord posts.
// This file only hands over to src/jobs/sync.php. Keep it unchanged: Windows locks a running script,
// so an update could not replace it while the job runs. The work itself lives in src/jobs/ and updates freely.
require __DIR__ . '/../src/jobs/sync.php';
