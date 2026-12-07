<?php
/* Run on the server only, if the site owner's character has moved to another EVE account on purpose:
     docker compose exec web php cron/reset-owner.php      (Docker)
     php cron\reset-owner.php                               (Windows setup)
   Site admin then pins the account the owner character next logs in from. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../src/bootstrap.php';
db_q("DELETE FROM kv WHERE k = 'owner_hash'");
wl_log('site owner account pin cleared from the command line');
echo "Cleared. Log in with the owner character to pin its account again.\n";
