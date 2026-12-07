<?php
/*
 * Setup check: says what is working and what is left to do, in plain words.
 *   Windows:  C:\php\php.exe cron\check.php
 *   Docker:   docker compose exec -u www-data web php cron/check.php
 *   Linux:    php cron/check.php
 * Add --offline to skip the checks that go out to the internet.
 * Exit code 0 when nothing needs fixing, 1 otherwise. Nothing is changed.
 */
// This file only hands over to src/jobs/check.php. Keep it unchanged: Windows locks a running script,
// so an update could not replace it while the job runs. The work itself lives in src/jobs/ and updates freely.
require __DIR__ . '/../src/jobs/check.php';
