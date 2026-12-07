<?php
/* Run every minute:  * * * * * php /path/to/wrecklog/cron/feed.php
   Listens to zKillboard's RedisQ for ~50 seconds, then fetches queued mails and backfills. */
// This file only hands over to src/jobs/feed.php. Keep it unchanged: Windows locks a running script,
// so an update could not replace it while the job runs. The work itself lives in src/jobs/ and updates freely.
require __DIR__ . '/../src/jobs/feed.php';
