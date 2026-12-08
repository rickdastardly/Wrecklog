<?php
/* Take the site down for maintenance (see Site admin › Downtime):
     php cron/downtime.php on                       now, until the history import is complete, importing flat out
     php cron/downtime.php on --until "2026-12-08 23:00"   ...or until then (EVE time)
     php cron/downtime.php on --at "2026-12-08 19:00"      start later; pages show a notice until then
     php cron/downtime.php on --no-import --until "..."    without the import
     php cron/downtime.php on --reason "What the page says"
     php cron/downtime.php off | status */
// This file only hands over to src/jobs/downtime.php. Keep it unchanged: Windows locks a running script,
// so an update could not replace it while it runs. The work itself lives in src/jobs/ and updates freely.
require __DIR__ . '/../src/jobs/downtime.php';
