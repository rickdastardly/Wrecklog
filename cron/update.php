<?php
// Updates from the command line.
//   php cron/update.php          show what's new on GitHub
//   php cron/update.php --apply  install it now
// This file only hands over to src/jobs/update.php. Keep it unchanged: Windows locks a running script,
// so an update could not replace it while the job runs. The work itself lives in src/jobs/ and updates freely.
require __DIR__ . '/../src/jobs/update.php';
