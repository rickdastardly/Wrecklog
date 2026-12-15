<?php
/*
 * Wrecklog configuration.
 * Copy this file to config.php (same folder) and fill it in. Never commit config.php.
 */
return [
    // Public address of the site, no trailing slash. Must match the callback you register with CCP.
    'site_url' => 'https://killboard.example.com',
    'site_name' => 'Wrecklog',

    // EVE SSO application, from https://developers.eveonline.com/applications
    // Callback URL to register: <site_url>/callback.php
    'eve_client_id' => '',
    'eve_client_secret' => '',

    // CCP and zKillboard both ask for a way to reach you. Put your character name or an email address here.
    'contact' => 'you@example.com',

    // Database. SQLite needs no setup and is fine for personal and corp boards.
    // For MySQL/MariaDB use 'mysql:host=localhost;dbname=wrecklog;charset=utf8mb4' plus user and password.
    'db_dsn' => 'sqlite:' . __DIR__ . '/../data/wrecklog.sqlite',
    'db_user' => null,
    'db_pass' => null,

    // 32+ random characters. Used to encrypt stored SSO refresh tokens. Generate with:
    //   php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
    'app_key' => '',

    // ESI behaviour date (see https://developers.eveonline.com/blog/changing-versions-v42-was-getting-out-of-hand)
    'esi_compat_date' => '2026-05-19',

    // zKillboard RedisQ live feed. queueID should be unique to your site.
    // let Cloudflare keep public answers for logged-out visitors for a short while (needs a Cache Rule, see README › Speed)
    'edge_cache' => true,
    // live kills: 'wreckwire' (zKillboard's R2Z2 numbered files, picks up where it left off) or 'redisq'
    'live_source' => 'wreckwire',
    'redisq_url' => 'https://redisq.zkillboard.com/listen.php',
    'redisq_queue' => 'wrecklog-' . substr(md5(__DIR__), 0, 8),

    // Keep every kill from zKillboard's live feed (true), or only kills touching a board or watchlist (false).
    // Everything is roughly 20k kills (about 15 MB) a day. MySQL/MariaDB is recommended when this is on.
    'store_all' => true,
    // Days to keep kills that touch no board or watchlist. 0 = keep everything forever.
    'keep_days' => 0,
    // Import every killmail ever recorded, from EVE Ref's daily archives (data.everef.net/killmails),
    // working backwards from yesterday to history_from. Run cron/history.php for this (see README).
    'history_import' => true,
    // While the site is down for the history import (Site admin › Downtime): the database cache in MB (0: a fifth of
    // the machine's memory, 1 to 32 GB), and how many worker processes prepare days for it
    // (0: the machine's threads less two, up to 8; 1: no workers, one process does everything).
    'import_cache_mb' => 0,
    'import_workers' => 0,
    'history_from' => '2007-12-05',
    // zKillboard pages (200 kills each) pulled when someone opens a pilot, corp or alliance page, so anyone looked up
    // shows their recent kills straight away, board or not. Refreshed at most every 6 hours per page. 0 = never.
    'lookup_pages' => 3,

    // How many pages of zKillboard history to pull when a new board is created (200 kills per page).
    'backfill_pages' => 3,

    // pull declared wars and their kills from ESI
    'wars' => true,
    // the background jobs start each other when one is late (its scheduled task or cron line stopped starting it)
    'keep_alive' => true,
    // Windows: after an update that changes windows\setup.ps1, run it again by itself (as SYSTEM, no questions)
    'auto_setup' => true,
    // hosted boards: alliances and corps get NAME.hosted_domain (e.g. stemp.gurista.co.uk); '' switches them off
    // the one EVE character that can open Site admin: its character ID, from its zKillboard address
    'owner_id' => 0,
    'hosted_domain' => '',
    // let corp and alliance leaders open a board without waiting for the admin (false: you approve each one)
    'hosted_auto_approve' => true,
    // a Cloudflare API token lets Wrecklog set up the *.domain DNS record and tunnel route itself (README, Hosted boards)
    'cf_api_token' => '',
    // public GitHub repo (owner/name) offered for people who want to host their own copy
    'public_repo' => '',
    // Nightly backups (README, "Backups"): where they go (empty = data/backups; another drive is better, e.g. 'D:\backup\wrecklog'),
    // how many to keep (empty = 7, or 3 once the database passes 10 GB), and the hour (EVE time) they're made
    'backups' => true,
    'backup_dir' => '',
    'backup_keep' => null,
    'backup_hour' => 4,

    // Updates from GitHub: your repo as "owner/name" (empty = off), its branch, and a token only if the repo is private
    // (a fine-grained token with read access to Contents). Admins then see what's new and can update from Site admin.
    'update_repo' => '',
    'update_branch' => 'main',
    'update_token' => '',

    // Where hull models come from the first time a kill page asks for one. They are cached in data/models.
    // Models: EstamelGG's EVE Model Gallery, copyright CCP, non-commercial use only.
    'model_source' => 'https://raw.githubusercontent.com/EstamelGG/EVE_Model_Gallery/main/docs/',
];
