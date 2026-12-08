<?php
// Times the history import's saves on a copy of the database, a few ways, to find what makes them slow on this server.
//   php cron/importbench.php
// This file only hands over to src/jobs/importbench.php. Keep it unchanged: Windows locks a running script,
// so an update could not replace it while it runs.
require __DIR__ . '/../src/jobs/importbench.php';
