<?php
/* Run on the server only, if the site owner's character has moved to another EVE account on purpose:
     docker compose exec web php cron/reset-owner.php      (Docker)
     php cron\reset-owner.php                               (Windows setup)
   Site admin then pins the account the owner character next logs in from. */
// This file only hands over to src/jobs/reset-owner.php. Keep it unchanged: Windows locks a running script,
// so an update could not replace it while the job runs. The work itself lives in src/jobs/ and updates freely.
require __DIR__ . '/../src/jobs/reset-owner.php';
