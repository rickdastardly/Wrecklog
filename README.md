# Wrecklog

A killboard for EVE Online that you host yourself. Pilots log in with EVE Online and get their own board; corporations and alliances get shared boards, or a killboard of their own at their own address. It keeps every killmail since 2007, borrows the best parts of zKillboard and EVE-KILL (live feed, top lists, battle reports, the zKill Summary table) and adds a fitting wheel with a rotatable 3D hull, fitted stats, intel on every pilot, corp and alliance, members-only boards and Discord posts.

**See it running:** [kb.gurista.co.uk](https://kb.gurista.co.uk)

Plain PHP 8.1+, no Composer, no build step. SQLite by default, MySQL/MariaDB if you prefer. Runs on ordinary web hosting, at home on Linux with Docker and a Cloudflare Tunnel ([HOME-SERVER.md](HOME-SERVER.md)), or on Windows Server with IIS ([WINDOWS-SERVER.md](WINDOWS-SERVER.md)).

### Highlights

- **Every kill, kept for good:** the live zKillboard feed plus the full history from EVE Ref's daily archives, with ISK values worked out the way zKillboard does (Jita prices on the day of the kill).
- **Kill pages** with the victim first, a fitting wheel laid out like the game's, a 3D hull you can rotate with each turret marked where CCP's own hull data mounts it, and hull stats that switch between **Base values** and **With fit** (EHP, DPS, align time and capacitor, every skill at V).
- **Intel** on every pilot, corp and alliance: who they fly with, when they're active, how they fight, and a threat profile (capitals, hot drops, cynos, cloaks, ganks).
- **Battle reports, campaigns, rankings, trophies, monthly reports and a kill explorer.**
- **19 themes**, each with an animated EVE backdrop. Five are free; the rest unlock for pilots who donate 50m ISK in game to the site's donation character. Visitors can pick and save their own.
- **Front page sidebar** with links to EVE-Skillsheet, the sov map, guides and the Discord, and a box of current activity.
- **Hosted boards:** alliances and corps get their own killboard on a subdomain, served from one install, each with its own admin panel.
- **Updates from the website:** Site admin › Updates › **Update now** installs the newest version from GitHub. See [Updating](#updating).

## What it does

- **Log in with EVE Online** (EVE SSO). No passwords are stored. Site admin belongs to the one character set in `OWNER_ID` (see [Locking Site admin to your character](#locking-site-admin-to-your-character)).
- **Every kill, kept for good.**
  - Live kills arrive from zKillboard's feed.
  - The full history, every killmail since December 2007, is imported from EVE Ref's daily archives.
  - Nothing is deleted, so anyone's page is complete without fetching anything when you open it.
- **Look anyone up.** Search finds pilots, corps, alliances, ships and systems, including partial names, through zKillboard's search for anyone not seen yet.
- **Intel tab** on every pilot, corp and alliance page:
  - pilots: age, security status, corporation history, last seen (ship and system), how they fight (average gang size, solo, small gang, blob), when they're active (a weekday by hour heat map and their busiest four hours), ships flown, regions and their busiest systems, who they fly with most (pilots, and the corps and alliances outside their own), who they shoot most (corps and alliances with the ISK, pilots, ships), the weapons they use, final blows and their share of the damage, who kills them most and in what, the ships they lose, and their last six months in figures (kills, losses, ISK both ways, efficiency, solo kills)
  - corps: founding date, members (as ESI gives them, checked hourly), CEO, tax rate, active pilots and alliance history
  - alliances: founding date, members and number of corporations (read from DOTLAN, or added up from ESI when DOTLAN can't be read; checked again every 3 hours), executor and member corporations
  - corps and alliances: who they fly with, the other alliances and corps on their kills (outside their own) with how often and how many pilots
- **Watchlist.** Press **Watch** on anyone. Their kills are kept for good, their history is pulled in, and the Watchlist page shows when each was last seen, kills and losses this week, and a combined activity feed. Each pilot's watchlist is private.
- **Personal boards.** Start one from your own pilot page. Wrecklog pulls your history from zKillboard, then keeps it current from zKillboard's live feed.
- **Corp boards.** Any member of a player corp can start one. The creator, the CEO and directors can change its settings.
- **Public or members-only.** A members-only board hides its notes, battle write-ups and privately synced mails from outsiders. Kills that are already public on zKillboard stay visible, as they are everywhere else.
- **Private ESI sync.** A pilot can allow killmail access, and a director can allow corporation killmail access. Mails that never reach zKillboard are then read from ESI every 15 minutes and valued from CCP's market prices.
- **Kill pages** show:
  - the victim first: their portrait, corporation and alliance, and the ship they were flying (the owning corp's logo on a structure)
  - the fitting wheel laid out like the in-game fitting window; on a pod it holds the implants instead: attribute enhancers (slots 1–5) along the top, hardwirings (slots 6–10) along the bottom
  - a 3D hull you can rotate and zoom, with turret slots that fly the camera to the turret's real mount from CCP's hull data
  - hull stats and resists, switching between **Base values** (the bare hull) and **With fit**: what the ship did with its modules, rigs, subsystems, charges and drones, flown with every skill at V, plus effective HP, DPS, align time and capacitor stability. The choice is remembered.
  - items with values, and attackers with damage
  - same-fight kills, an EFT export, and notes
  - a **Previously** panel: the victim's last 5 losses and the final blow pilot's last 5 kills
- **Right now** on the front page: kills and ISK per hour over the last 24 hours, fights of 3 or more kills in the last 3 hours (a red dot means kills in the last 30 minutes), and the busiest systems in the last hour.
- **Quick facts** under every pilot, corp and alliance name: usual ship, usual region, active hours (EVE time), typical gang size and solo share, from their kills stored here.
- **Phone layout**: the menu is one line you can swipe, and kill rows take two lines.
- **Hosted boards.** Alliances and corps can have their own killboard at their own address, like `stemp.gurista.co.uk`, served from this one install. Each opens with its whole history, because every board reads the same killmail store. The **Get a killboard** page offers this, or the code for people who'd rather host their own. See [Hosted boards](#hosted-boards).
- **Pilot, corp and alliance pages** have:
  - the hideable zKillboard Summary table
  - Recent / Kills / Losses lists with filters
  - top lists (ships flown, ships killed, systems, opponents, killers, top pilots) and kills by hour
  - battles
- **Battle reports** group kills in the same system that are less than 15 minutes apart. Sides are worked out from who shot whom.
  Laid out like the reports fleet commanders use: the two sides next to each other, each with ISK lost, efficiency, ships lost, damage dealt and its alliances and corps (with how many pilots each brought, and an arrow to move one to the other side). Below are tabs:
  - **Involved**: every pilot in a row with their ship, the damage they did (and their share of their side's), how many killmails they're on, and, if they died, what it cost, how much damage they tanked and a link to their pod.
  - **Ship types**: how many of each hull flew, how many died and the ISK lost.
  - **Timeline**: losses in order, on their side of the page.
  - **Damage**: the pilots ranked by damage done.
  - **Composition**: each side's fleet by hull class, side against side.
- **Front page** opens with the day in numbers (kills and ISK in the last 24 hours, and how that compares with the day before) beside the **kill of the day**. Below that: the live feed (it refreshes itself, and while the tab is in the background new kills are counted in its title), the most valuable kills, one panel of top pilots, corps, alliances, ships and systems, and the boards on the site.
- **Sidebar** beside the kill feed on the main site's front page: a **More from us** box linking EVE-Skillsheet, the sov map, guides and the Discord, and a **Current activity** box (how many pilots, corporations, alliances, ships, systems and regions were on a kill in the last 7 days, and how many kills). Site admin › Sidebar sets each link's address (https only; empty uses the built-in one), hides a link, or turns the activity box off; Guides has no address yet, so it shows as *Coming soon*.
- **Since your last visit**: the browser remembers when it last opened the front page (only that time is kept, in the browser) and shows how many kills and how much ISK went by since then, up to 3 days, with the biggest kill.
- **Your week**: logged-in pilots see their last 7 days against the 7 before (kills, losses, ISK destroyed, efficiency and their best kill).
- **On this day**: the biggest kill stored for today's date in each earlier year, once the history goes back that far.
- **Alts**: log in with more characters (**Add a character**) and they join one account. **My board** combines every character's kills, losses, stats and battles, and only you see which characters are linked. Logging in with any of them lands on the main.
- **Members tab** on corp and alliance pages: a monthly leaderboard with kills, final blows, solo kills, ISK, damage, losses and efficiency, sortable, with a picker for the last 12 months.
- **Last 12 months chart** of kills and losses on every Top tab.
- **Space filters** on every kill list: high, low, null and W-space (next to No NPC, Solo and 1b+).
- **Site admin** (`#/admin`, for the `OWNER_ID` character only):
  - setup checks, including whether both cron jobs are running
  - counts, database size and the recent log
  - every board and pilot, with reload-history and remove buttons
  - **who can log in**: anyone, or only listed corporations and alliances. Pilots who leave are logged out after the next membership refresh.
- **Search** covers pilots, corps, alliances, ships and systems. Exact names nobody has seen yet are looked up on ESI.
- **Add a killmail** from an in-game external kill link, a zKillboard or EVE-KILL link, or a kill ID.
- **Discord**: each board can post its kills to a channel webhook, with a minimum value.
- **Kill explorer** (`#/kills`): slice every stored kill by activity (solo, awox, highsec ganks, NPC), space (high, low, null, W-space, Pochven, Abyssal), value (1b+ to 100b+), victim hull (frigates through titans, freighters, industrials, structures, pods), attacker count, timezone (AU, RU, EU, US East, US West) and period. Pick one option per row and combine rows freely; one-click presets cover the usual zKillboard and EVE-KILL categories.
- **Campaigns** (`#/campaigns`): a running scoreboard between two sides, each a list of pilots, corporations and alliances, from a start date (and optionally to an end date), optionally only in chosen systems or regions. It shows ISK and kills for each side, efficiency, ISK per day, what died by hull class, each side's top pilots, and every kill between them. Campaigns are public or private, and only the pilot who made one can edit it.
- **Advanced search** in the Kill explorer: add pilots, corps or alliances (as attacker, victim or either), a lost ship type, a system or a region, and a from/to date, on top of the other filters. The address keeps the whole search, so it can be shared. Every system, region and ship page has a **Search kills** link that starts one.
- **System, region and ship pages**: kills and ISK for 7 days, 30 days and all time; busy hours; who fights there most (pilots, corps, alliances and the ships they fly); what dies there; for regions, the busiest systems; for ships, losses and kills over 12 months, who kills that hull most, and the common fits. Kill lists there take the usual filters.
- **Threat profile** at the top of every Intel tab, for the last 60 days: kills flying a capital (and which hulls), how often capitals or black ops were on their kills (hot drops), losses fitted with a cyno (normal, covert or industrial) and which hulls carried it, cloaky fits, and losses to CONCORD in high-sec. Tags sum it up: Flies capitals, Hot-drops with capitals, Black ops dropper, Covert cyno, Cyno pilot, Flies cloaky, Suicide ganker. For corps and alliances it counts how many members fly capitals or carry cynos. Cynos and cloaks are read from the fits on losses, so they only show for pilots who have died in those fits.
- **Wars** (Battles › Wars, and a Wars tab on every corp and alliance): wars declared in game, from CCP's public ESI records: aggressor and defender, allies, mutual or open for allies, dates, and what each side destroyed. The kills ESI lists for each war are fetched and stored. The sync job pulls new wars every hour and running wars every 6 hours (set `wars` to `false`, Docker `WARS=false`, to turn it off).
- **Activity calendar** on every pilot, corp and alliance: a year of days, green for kills and red where losses outnumber kills.
- **Battle reports** show each side's fleet makeup by hull class; **kill pages** group the attackers by alliance or corp, with their share of the damage and the hulls they flew.
- **Link previews**: **Copy link** on kills, pilots, corps, alliances, battle reports and campaigns gives a `share.php` link. Pasted into Discord or Slack it unfolds into a card with the ship or portrait, the value and who was involved, then opens the page.
- **Battle report builder** (Battles › Build a battle report): pick up to 10 systems and a window of up to 48 hours. Every report has **Adjust systems and times**, where each system gets its own window (so a fight that moves from system to system is one report), and a ⇄ button on each corp or alliance to move it to the other side when the automatic split gets it wrong. The address keeps everything, so the corrected report can be shared.
- **Compare** (`#/compare`, or the Compare button on any pilot, corp or alliance): up to four side by side, all time, last 3 months and last 7 days, with the best figure in each row highlighted.
- **Weekly summary on Discord**: tick it in a board's settings and every Monday the board's webhook gets last week's kills, losses, efficiency, best kill, worst loss and (for corps) top pilots.
- **RSS feeds**: `rss.php` for the latest kills, `rss.php?kind=character&id=…` for anyone (also `corporation`, `alliance`, `system`, `region`, `ship`; add `&side=kills` or `&side=losses`). Pages link to their feed.
- **Comments on kills**: any logged-in pilot can comment; the author or a site admin can remove a comment. The front page shows the latest ones.
- **Rankings** (`#/ranks`): pilots, corporations, alliances, ships and systems ranked by kills, ISK destroyed, points, solo kills or final blows, for the last 7 days, this month, last month, this year or all time.
- **Stats box** on every pilot, corp and alliance page, laid out like zKillboard's: ships, points and ISK destroyed and lost, with efficiency, for all time, the last 3 months and the last 7 days, and all-time ranks.
- **Trophies** tab on every pilot: 31 levelled trophies worked out from their kills (each hull class hunted, solo kills, final blows, ISK destroyed, the biggest single kill, kills in each kind of space, every timezone, solo capital kills) plus battle scars for losses. Each has tiers from Common to Legendary and a points total.
- **Kill pages** also have: older and newer kill buttons (← and → keys); tags such as Solo, Awox, Gank, Capital, Titan, Structure, Big kill, W-space, Abyssal and Blob; a value bar splitting hull, modules and cargo with the share dropped; DOTLAN and EVEWho links; and DNA, in-game fitting link, ESI link and in-game killmail link exports next to **Copy fit (EFT)**.
- **Front page** also has a sideways strip of the 12 most valuable kills (with a Structures tab), the biggest loot drops, and day headings (Today, Yesterday, …) in every kill list.
- **Keyboard shortcuts**: `/` search, `j`/`k` move through a kill list, `←`/`→` older and newer kill, `?` shows them all.
- **Watchlist alerts**: post kills and losses of everyone on your watchlist to your own Discord webhook within a minute or two, with a minimum value and a test button.
- **Common fits** on every ship page: the modules people fit most, per slot, and the most common full fits with an example kill and **Copy EFT**.
- **Install it on your phone**: the site has an app manifest and icons, so Add to Home Screen (iPhone) or Install app (Android, Chrome, Edge) gives it its own icon and window. It needs https, which the Cloudflare Tunnel gives you.

**Hosting at home?** On Linux (or a NAS), HOME-SERVER.md sets it up with Docker and a Cloudflare Tunnel. On Windows Server, WINDOWS-SERVER.md walks through it: `windows\setup.ps1` sets up IIS, PHP, the settings and the background jobs natively (Docker Desktop doesn't run on Windows Server). Either way there are no open ports and no webhost storage limits. The steps below are for ordinary web hosting.

## 1. Register the app with CCP

1. Go to <https://developers.eveonline.com/applications> and create an application.
2. Connection type: **Authentication & API Access**.
3. Scopes:
   - `esi-killmails.read_killmails.v1`
   - `esi-killmails.read_corporation_killmails.v1`
   - `esi-characters.read_corporation_roles.v1`
4. Callback URL: `https://YOUR-SITE/callback.php`. Use your real address, with the same `https://` and the same path the site lives under.
5. Keep the **Client ID** and **Secret Key** for the next step.

## 2. Install

Upload the whole `wrecklog` folder. Only the `public/` folder should be reachable from the web.

- **Your own server or VPS (best):** point the site's document root at `wrecklog/public`.
- **Shared hosting with a fixed `public_html`:**
  1. Put the `wrecklog` folder next to `public_html`, not inside it.
  2. Copy the *contents* of `wrecklog/public` into `public_html` (or a subfolder such as `public_html/kills`).
  3. That's it: the copied files find `wrecklog/src` on their own (see `public/boot.php`).

  If you cannot avoid putting everything under the web root, the bundled `.htaccess` files block `src/`, `data/` and `cron/` on Apache. On nginx you must block those yourself.

Then:

```sh
cp src/config.sample.php src/config.php
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"   # paste the output as app_key
```

Fill in `src/config.php`:

- `site_url`: no trailing slash.
- `eve_client_id` and `eve_client_secret`.
- `contact`: CCP and zKillboard want a way to reach you.
- `app_key`: the value you generated above.

The `data/` folder must be writable by PHP. It holds the SQLite database, the 3D model cache and the log.

PHP needs the `curl`, `openssl`, `pdo_sqlite` (or `pdo_mysql`) and `mbstring` extensions. Most hosts have all of these.

**How big does it get?** See "Storage" below: live kills add roughly 15 MB a day, and the full history import adds much more. On small shared hosting, either set `history_from` to a recent date, or turn the import off (`history_import` => `false`) and set `keep_days` to trim old kills.

**MySQL instead of SQLite:** create an empty database, then set `db_dsn` to `mysql:host=localhost;dbname=wrecklog;charset=utf8mb4` with `db_user` and `db_pass`. The tables create themselves on the first request.

## 3. Cron jobs

```cron
* * * * *    php /path/to/wrecklog/cron/feed.php     # live feed, backfills, fetching queued mails
* * * * *    php /path/to/wrecklog/cron/history.php  # full history import (stops by itself when done)
*/15 * * * * php /path/to/wrecklog/cron/sync.php     # private ESI sync, corp membership, prices, Discord, Summary refresh
```

### Nothing to start by hand

The jobs keep each other going, so the data keeps coming in without anyone running commands on the server:

- **A late job is started by the others.** The feed job (every minute) starts the sync if it hasn't started for 20 minutes and the history import if it hasn't run for 3; the history job starts the feed the same way. Each still takes its own lock, so nothing runs twice, and each is started at most every 10 minutes from here. The server log (Site admin › Log) says when it happens. Set `keep_alive` to `false` in `src/config.php` to turn it off.
- **Run now:** Site admin › Server › Jobs has a **Run now** button on a job that's late. The next job to start carries it out within a minute, or the server starts it straight away when no job is running.
- **Updates finish themselves:** files that were in use during an update are installed again a couple of minutes later, and on Windows an update that changes `windows\setup.ps1` runs it again by itself (see [WINDOWS-SERVER.md](WINDOWS-SERVER.md)).
- **Going faster:** Site admin › History import › **Import faster** does what `php cron/history.php 3600` does, from the website.

### The full history import

`cron/history.php` downloads one day of killmails at a time from EVE Ref (`data.everef.net/killmails`). It starts with yesterday and works back to `history_from` (2007-12-05 by default), so recent years are there first. The site admin page shows its progress and has Pause and "Import back to" controls.

- **How long:** it depends mostly on the disk. The admin page shows the pace in killmails a minute and how long the rest will take at that pace.
- **Fastest:** take the site down for it (see [Downtime](#downtime)): the import then runs flat out with nobody waiting on the database.
- **Fast import:** Site admin › History import › **Import faster** lets the job work for 10 minutes at a time instead of about 40 seconds a minute, in bigger batches, with 256 MB of database cache. Pages still load meanwhile; saving something can take a moment longer. **Back to steady** returns to the normal pace. Live kills always come first: while the feed job is saving a kill, the import finishes its current row, steps aside and carries on once the kill is in (usually within a tenth of a second), so the newest kills keep arriving during an import. If pages start taking over a second, the import eases off to about half speed until they're quick again, and it keeps SQLite's write-ahead log (`wrecklog.sqlite-wal`) under control: without that, a big import with people browsing can grow it by gigabytes and slow every page. Each time the server does either, it writes a line to the **server log**, `data/logs/server-<year>-<month>.log` (a new file each month, never deleted, never inside `public/`); Site admin › Log shows this month's. Starting the write-ahead log over loses nothing: everything in it is copied into the database first. Over SSH you can also run it by hand for an hour at a time with `php cron/history.php 3600`.
- **Downloads ahead:** the next two days download while the current one is being stored.
- **Checking for holes:** once the import is complete, the same job counts the killmails stored for each day against EVE Ref's own count, newest first, a few seconds a minute, and imports any day that comes up short again (only the missing kills go in). After the whole history is checked once, it checks the last 30 days every 6 hours, which also fills in after the live feed was away longer than zKillboard keeps its files. Site admin › History import shows what it found; **Check everything again** there (or `php cron/history.php 50 --recheck`) starts a new full check.
- **On Windows:** Microsoft Defender scans every file Wrecklog writes, including the database. Excluding the data folder speeds the import up noticeably: `Add-MpPreference -ExclusionPath "C:\wrecklog\data"` in an administrator PowerShell. Only do this if nothing else puts files in that folder.
- **Rankings after upgrading to 1.7.0:** kills stored before 1.7.0 are counted into the rankings by the same job, a little each minute alongside the import. Until it finishes, pages say how far it has got.
- **How big:** see "Storage" below. Roughly 5–6 GB per year of recent history and on the order of 100 GB for everything since 2007. To start smaller, set `history_from` to something like `2024-01-01`; you can move it further back later from the admin page.
- **Values:** EVE Ref's archives are CCP's killmails without zKillboard's ISK values, so imported kills are valued at today's market prices. zKillboard "points" are blank for them.
- **Unpacking:** the archives are `.tar.bz2`, read straight from the archive as a stream (PHP's `bz2` extension, or the `bzip2` command), so a day of tens of thousands of killmails is never unpacked into files on disk. Without either, the `tar` command unpacks them instead. The admin page checks which one works.

On cPanel, add these under **Cron Jobs** and use the full path to PHP your host gives you (for example `/usr/local/bin/php`).

`feed.php` listens to zKillboard for about 55 seconds per run. If your host kills long jobs, pass a shorter time: `php cron/feed.php 25`.

## 4. Check the setup

`php cron/check.php` (Windows: `C:\php\php.exe cron\check.php`; Docker: `docker compose exec -u www-data web php cron/check.php`) goes through the settings, PHP, the database, the background jobs, every service Wrecklog talks to, and whether the site answers at its public address. Anything not working is marked `[FIX]` with what to do. It also prints the callback URL and scopes to register with CCP. It changes nothing and never prints your secrets. Add `--offline` to skip the internet checks.

## 5. First run

Open the site and log in with EVE Online. You land on your own pilot page. Press **Start my board**, then **Start corp board** on your corp's page. The history arrives over the next few minutes as the cron jobs run.

## Storage

Killmails are stored compactly; it's about 5 times smaller than storing them as JSON with a row per attacker. Measured on 20,000 kills averaging 22 attackers each: 862 bytes per kill, against 4,432 before.

- **Packed killmails.** Each mail is written as varints (small numbers take one byte) with a shared table for repeated corps, ships and weapons, then deflated. A 5 KB JSON killmail becomes about 330 bytes.
- **Packs of 32.** Once a mail is an hour old, it is deflated together with its 31 neighbours. Neighbouring mails are mostly from the same fights, so they share pilots, corps, ships and fits; this is about a third smaller again. History days are packed as they are imported.
- **One slim index.** Instead of a row per attacker with three indexes, there is one row per pilot on each mail, plus one per corp and alliance however many members were there, about 17 bytes each. Attacker details (ship, weapon, damage) live in the packed mail.
- **Front page counters.** Top lists for the last two weeks come from small daily counters, not from scanning every kill.

What that means for disk (indexes included): recent EVE years have roughly 6–7 million kills, so about 5–6 GB per year. Everything since 2007 (well over 100 million kills) is on the order of 100 GB. On MySQL/MariaDB, `ALTER TABLE inv ROW_FORMAT=COMPRESSED;` usually halves the index again.

Upgrading from an earlier Wrecklog converts the stored mails on the first page load (or run `php cron/sync.php` once from SSH for a big database), then gives the space back on the next sync run.

- **Rankings totals** (`stat`) add one small row per pilot, corp, alliance, ship type and system per month they were active: around 1–2 GB for the whole history, far less for recent years only.

## Updating

**From GitHub (recommended once the code is in a repo).** Set `update_repo` to `owner/name` in `src/config.php` (Docker: `UPDATE_REPO` in `.env`, then `docker compose up -d`). Also set `update_branch` if it isn't `main`, and `update_token` if the repo is private: a fine-grained token with read access to Contents.

- **Checks:** the site asks GitHub every 6 hours, or when you press **Check now** in Site admin › Updates.
- **When there's an update:** admins see a banner on every page, and Site admin lists each commit since your last update.
- **Installing:** **Update now** hands the job to the background jobs. They download that commit and copy it over the install within a minute, so the web server itself never writes code.
- **What's never touched:** `src/config.php`, `.env` and `data/`.
- **Files deleted upstream:** files that the previous update installed and the new commit no longer has are removed.
- **Docker or Windows setup changes:** if an update changes the Docker setup, the admin page tells you to run `docker compose up -d --build`. If it changes `windows/setup.ps1`, Windows runs it again by itself within a minute (set `auto_setup` to `false` to do it yourself instead).
- **From the command line:** `php cron/update.php` shows what's new, and `php cron/update.php --apply` installs it.

The first update after a zip install can't list changes (a zip has no commit). Every update after that can.

**Putting it on GitHub:** in the wrecklog folder, run `git init`, `git add .`, `git commit -m "Wrecklog"`, then push to a new repo. `.gitignore` already keeps your settings, `.env` and data out of it.

**By hand:** upload the new files over the old ones, keeping `src/config.php` and `data/`. The database upgrades itself on the next page load.

## Hosted boards

One install can serve killboards for other alliances and corps, each on its own subdomain of your domain: `stemp.gurista.co.uk`, `goons.gurista.co.uk` and so on. They run on your server and read your killmail store, so nobody else installs or hosts anything, and each board has the full history from the day it opens.

**What a hosted board shows:** the alliance or corp's name and logo at the top, an optional line of their own text, their kills and losses, biggest kills, worst losses, top pilots, the ships they fly, who they kill and who kills them, their record, and a live Right now panel. Explore and Battles show only their fights. Clicking any pilot, ship or system works as it does on the main site.

**Logins on boards:** each board has its own login, separate from the main site's. Logging in on a board goes through the main site's EVE login (so CCP only ever needs your one callback address) and comes back to the board with a one-time ticket that works once, for that board only, within a minute. The board then has its own session cookie for its own address; no cookie is ever shared between the main site, the boards, or anything else on your domain. Personal features (watchlists, notes, My board) stay on the main site.

### Who can have one

On the **Get a killboard** page, a CEO or director logs in and picks a name. Corporation boards are for that corp's CEO or directors; alliance boards are for the CEO or a director of the executor corporation. Their board is live straight away. If you'd rather approve each one under Site admin › Hosted boards, set `HOSTED_AUTO_APPROVE=false`. The pilot who asks becomes the board's owner; everything else is set from the board's own admin panel. Names like `www`, `mail`, `kb`, `api` and `admin` are reserved, so a board can never take an address you use.

### Each board's admin panel

At `stemp.gurista.co.uk/#/admin`, separate from your Site admin. It's locked the same way as your Site admin:

- **Who gets in:** the board's owner (the pilot who asked for it) and the admins the owner adds by name. Nobody else: CEOs and directors don't get in automatically, and being site admin gives you nothing.
- **Their own character only:** each must log in with that exact character, not an alt.
- **Still in the corp or alliance:** an owner or admin who leaves is locked out.
- **Tied to their EVE account:** each is pinned to the EVE account they first open the panel from. A character that's sold or transferred loses access.
- **Fresh logins:** the panel asks for a new login every 12 hours.
- **Handing over:** the owner can hand the board to one of their admins and stays on as an admin. If an owner quits EVE or leaves, you can give the board to someone new by name from your Site admin (Change owner). Admins can step down themselves.

From the panel they can:

- **Look:** board name, banner text, their own logo (PNG, JPEG or WebP, up to 1 MB, checked and served from the main address), a theme (any of the 19; supporter themes need the admin to have unlocked them), and their own accent colour. Themes preview live before saving.
- **Front page:** which sections show (biggest kills, Right now, record, top pilots, ships, targets, who kills us, systems, worst losses), what the kill feed shows by default, and an announcement bar with an optional link and end date.
- **Links:** up to 6 buttons under the name (Discord invite, recruitment, website). https links only.
- **Access:** public, or members only (pilots in the corp or alliance log in with EVE to see it).
- **Discord:** webhook, kills and/or losses, a minimum value, and a test post.
- **Admins:** the owner adds or removes admins by pilot name, or hands the board to one of them.
- **Activity:** who changed what, and when.

Everything a board admin types is checked on the server: no HTML, no script, https links only, real images only.

### Your Site admin

Under Site admin › Hosted boards you can approve boards, suspend one (with a reason its visitors see), reactivate it, move it to a new address, change its owner (for when an owner has quit or left), or delete it. That's moderation only: you can't open or change a board's own settings. You can also turn automatic approval on or off, and pick a theme for the main site.

### Turning it on: let Wrecklog set up Cloudflare (recommended)

You do this once. Wrecklog then adds the wildcard DNS record and the tunnel route itself.

1. In Cloudflare, go to My Profile › API Tokens › Create Token › **Create Custom Token**. Give it these three permissions:
   - Zone › **Zone** › Read
   - Zone › **DNS** › Edit
   - Account › **Cloudflare Tunnel** › Edit

   Under Zone Resources pick **Specific zone › gurista.co.uk**, and under Account Resources pick your account. Create it and copy the token.
2. Put it in `.env` as `CF_API_TOKEN=...` and run `docker compose up -d` (Windows setup: `'cf_api_token' => '...'` in `src/config.php`).
3. Within a few minutes the sync job finds your zone, works out your tunnel from the `kb` record, and adds `*.gurista.co.uk` to both DNS and the tunnel, pointing at the same service as `kb`. Site admin › Hosted boards shows what it did, or exactly what stopped it, with a button to run it again.
4. When Site admin says **Cloudflare is set up**, delete the token: remove the line from `.env` and delete it in Cloudflare. Boards keep working without it.

Wrecklog only ever adds. It never changes or deletes an existing record or route. If your domain already has a `*` record pointing somewhere else (some webhosts add one), it stops and tells you, rather than taking over addresses something else may use.

Use first-level names (`stemp.gurista.co.uk`), not `stemp.kb.gurista.co.uk`. Cloudflare's free certificate covers your domain and one level of subdomain, so deeper names would show certificate errors.

### Or set Cloudflare up by hand

1. **DNS:** add a record of type `CNAME`, name `*`, target `YOUR-TUNNEL-ID.cfargotunnel.com` (the same target as your `kb` record), proxy status **Proxied**. Existing records (`www`, `mail`, `kb`, your webhost's) keep working: a wildcard only answers for names with no record of their own. It doesn't use any of your webhost's subdomain allowance.
2. **Tunnel:** in Zero Trust › Networks › Tunnels › your tunnel › Public hostnames, add subdomain `*`, domain `gurista.co.uk`, with the same service as `kb`.
3. **Wrecklog:** set `HOSTED_DOMAIN=gurista.co.uk` in `.env` (or `hosted_domain` in `src/config.php`) and restart.

Optionally set `PUBLIC_REPO` (`public_repo`) to your public GitHub repo as `owner/name`, so the Get a killboard page can offer the code too.

### Caching

Cloudflare and browsers cache each address separately, so with many subdomains every new board would normally start with an empty cache. Wrecklog avoids that:

- Every hosted board loads Wrecklog's own files (CSS, JavaScript, icons, the 3D viewer and its decoder) and the 3D ship models from the main address, `kb.gurista.co.uk`. There is one cached copy for every board: a visitor who has seen one board, or the main site, already has them, and Cloudflare serves them for all boards from one copy.
- Ship pictures, portraits and logos come from CCP's image server, which every board shares anyway.
- What is per board is only the small page itself and its data, and neither of those is cached by Cloudflare for any address. Wrecklog caches the expensive work (pilot facts, front pages, rankings, intel) in its own database, which every board shares.

Nothing needs purging, on your side or Cloudflare's:

- The page itself is sent with `no-cache`, so a board's new name or banner, or a board that has just gone live, shows on the next visit.
- Killboard data (`api.php`) is never stored by browsers, Cloudflare or the service worker.
- CSS and JavaScript URLs change whenever the files change, including GitHub updates that don't change the version number, so nobody is left running an old copy.
- Wrecklog's own short caches (front pages for 90 seconds, Right now for 60 seconds, quick facts for 6 hours) are per board and are cleared when an owner saves changes.
- RSS, the app manifest and link previews are cached for a few minutes at most, separately for each address.

## Testing without the internet

`tests/run.php` runs the whole pipeline against fake ESI, zKillboard and EVE SSO, using 50 real killmails. It covers:

- login and token checks
- boards and their access rules
- backfill, ESI sync and manual adds
- every page builder
- notes and Discord posts

```sh
php tests/run.php --keep
cd public && WRECKLOG_CONFIG=/tmp/wrecklog-test/config.php WRECKLOG_FIXTURES=../tests/fixtures php -S 127.0.0.1:8099
```

Browse to <http://127.0.0.1:8099> to see the test data. Images and 3D models need internet access.

**On MySQL/MariaDB:** point the tests at an empty database you don't need. Every table in it is dropped first.

```sh
WRECKLOG_TEST_DSN='mysql:host=127.0.0.1;dbname=wltest;charset=utf8mb4' WRECKLOG_TEST_USER=wl WRECKLOG_TEST_PASS=wl php tests/run.php
```

Checks of SQLite-only machinery (the write-ahead log, `VACUUM INTO` backups, the downtime import's holding tables) are listed as skipped there. GitHub Actions runs the tests on both SQLite and MariaDB on every push (`.github/workflows/tests.yml`).

## Where things live

| Path | What |
|---|---|
| `public/index.php` | Page shell |
| `public/assets/app.js` | Front end (hash routes like `#/kill/123`, `#/character/456/top`) |
| `public/assets/viewer.js` | 3D viewer (three.js) |
| `public/assets/fitstats.js` | Fitted hull stats (EVEShip.fit's dogma engine, every skill at V) |
| `public/assets/i18n/*.json` | Translations, one file per language |
| `cron/check.php` | Setup check: what works and what's left to do |
| `public/api.php` | JSON API |
| `public/login.php`, `callback.php`, `logout.php` | EVE SSO |
| `public/model.php` | Serves hull models; downloads each once and caches it in `data/models` |
| `src/esi.php`, `src/sso.php` | ESI client and caches; SSO with JWT signature checks against CCP's keys |
| `src/ingest.php` | zKillboard backfill, Wreckwire and RedisQ, ESI sync, manual adds |
| `src/boards.php` | Who can see and run boards, notes, Discord |
| `src/views.php` | Everything the API returns |
| `src/admin.php` | Site admin: checks, login rules |
| `src/intel.php` | Intel, watchlists, zKillboard search |
| `src/history.php` | Full history import from EVE Ref |
| `src/stats.php` | Monthly totals behind rankings and the stats box |
| `src/trophies.php` | Trophies |
| `src/campaigns.php` | Campaigns |
| `src/comments.php` | Kill comments |
| `src/wars.php` | Wars from ESI |
| `src/sites.php` | Hosted boards: subdomains, requests, each board's front page and Discord |
| `src/boardadmin.php` | Each board's admin panel: settings, themes, logos, admins, activity log, board logins |
| `src/cloudflare.php` | One-off Cloudflare setup for hosted boards |
| `src/looks.php`, `public/bg.php`, `public/assets/bg/` | Themes, your own colours, backgrounds and uploaded background pictures |
| `src/fitsave.php` | Save a kill's fit into the pilot's fittings in EVE |
| `src/scan.php` | Scan: local chat and D-Scan, with shareable links |
| `src/push.php` | Notifications on phones and computers (web push, sent by Wrecklog itself) |
| `src/wrapped.php` | Wrapped: a pilot's year as cards, and all of EVE's |
| `src/reports.php` | Monthly reports and the hall of fame, and the monthly Discord report |
| `public/handoff.php`, `public/logo.php` | Board logins (one-time ticket); board logos |
| `src/update.php` | Updates from GitHub |
| `public/manifest.php`, `public/sw.js` | Installable app: manifest and a small service worker that keeps the page shell (never killboard data) |
| `cron/feed.php`, `cron/history.php`, `cron/sync.php` | The three cron jobs above |
| `cron/check.php`, `cron/update.php`, `cron/downtime.php` | Setup check, updates from the command line, downtime |
| `cron/reset-owner.php` | Re-pin Site admin after the owner character moves to another EVE account |
| `cron/importbench.php` | Times the history import's saves on a copy of the database, to find what slows them on a server |

## Themes and backgrounds

You set the main site's look under Site admin › Look of the main site. Each hosted board's owner and admins set their own under their admin panel › Look. Visitors can also pick a theme and backdrop for themselves in Display settings (see [Themes and supporters](#themes-and-supporters)).

- **19 themes:** Wrecklog's own, the four empires, 13 more factions and Photon (listed under [Themes and supporters](#themes-and-supporters)). Each can have its own accent colour.
- **Your own colours:** pick the background, panel, border and accent colours. Wrecklog checks the colours keep text readable (WCAG contrast ratios), warns while you pick, and refuses to save colours that would make the site hard to read.
- **Backgrounds:**
  - eight space scenes, original art made for Wrecklog at 2560 × 1440 (in `public/assets/bg/`, drawn by a script): Deep space, Amarr dawn, Crimson rift, Jove veil, Emerald drift, Grey void, Caldari frost and Minmatar rust
  - ship backdrops over a scene of your choice: one ship on the right, or two facing each other across the page (the second sits lower left, turned toward the first). 22 hulls: the titans (Avatar, Erebus, Leviathan, Ragnarok, Vanquisher, Molok, Komodo), the supercarriers (Aeon, Nyx, Wyvern, Hel, Revenant, Vendetta) and the pirate battleships (Machariel, Nightmare, Vindicator, Bhaalgorn, Rattlesnake, Barghest, Nestor, Leshak, Marshal). When the site admin opens Site admin › Look, their browser draws each ship from its 3D model on a clear background, seen from off its beam so a long hull shows its whole length with the bow toward the middle of the page, and stores it (`data/backgrounds/ship-<id>-2.webp`; needs PHP's GD extension with WebP). Cut-outs drawn by versions before 1.37 are replaced the same way. After that the ship sits in the scene itself, lit and shaded in the scene's colour, on the main site and every board. Until then, CCP's render is blended into the scene
  - your own picture: an EVE screenshot or wallpaper, JPEG, PNG or WebP, at least 1280 × 720, up to 6 MB. It's checked to be a real image, and served from the main address like logos.
- **Site icon:** the icon next to the site's name, in browser tabs and on phones' home screens. Wrecklog's own is a wreck with loot in it; upload your own (PNG, JPEG or WebP, square, 12 to 1024 pixels, up to 1 MB; small ones are scaled up pixel by pixel so they stay sharp) above the theme in Site admin, or go back to Wrecklog's. To give every copy of your code a different default, add `public/assets/icons/site-icon.png` (or `.webp`) to the repository; an upload in Site admin still overrides it. A big picture there is shrunk once to 192 px and served small (this needs PHP's GD extension, which `windows\setup.ps1` and the Docker image turn on; without it the original is used). Hosted boards show their corp or alliance logo instead.
- **Darkness:** a slider sets how dark the background is behind the panels. With a background, panels turn slightly see-through with a blur behind them, so the scene shows while text stays readable.

Everything previews live as you pick it; visitors see it once you save. EVE Online material is used as a non-commercial fan site, and the footer says the site isn't affiliated with CCP.

## Item pages

Every module, charge, drone and other item has its own page (`#/item/<id>`). Open one from the module panel on a kill page (the module's name), from the fit comparison, or by searching its name. Each page shows:

- How many were destroyed and dropped, the ISK of each, the drop rate, and how many kills it was lost on.
- Month by month for the last year.
- Which hulls it's fitted to.
- Recent kills with it.

Ships go to their ship page instead. Totals build up as kills arrive. Kills stored before this version are counted in the background by the history job, and the page says how far it has got.

## Save a fit to EVE

**Save to EVE** on a kill page puts that fit (modules, charges, drones and cargo) into the pilot's own saved fittings in game, named after the pilot and ship.

The first time, EVE asks the pilot to allow saving fittings. Wrecklog keeps that with the permissions they already gave.

**One step for you:** at developers.eveonline.com, open your Wrecklog application and add the scope **esi-fittings.write_fittings.v1**. Until then, EVE refuses the request and the pilot sees a message saying which scope the site admin needs to add.

## Themes and supporters

There are 19 themes, every one EVE-Skillsheet has plus Wrecklog's own: the four empires (Amarr, Caldari, Gallente, Minmatar), 13 more factions (Angel Cartel, Blood Raiders, CONCORD, Drifters, EDENCOM, Guristas, Jove, Mordu's Legion, ORE, Sansha's Nation, Serpentis, Sisters of EVE, Triglavian) and Photon, EVE-Skillsheet's original look. Each has its own colours, fonts, a stripe along the top of the header and its own panel edges.

Every theme also has its **animated backdrop** from EVE-Skillsheet: the faction's official EVE Online screenshot (from CCP's image service), slowly drifting, with engine light, a sun and ships fighting in the open space beside the panels, cynos lighting and jumps included. Wrecklog's own theme and your own colours use Photon's. It's **on by default** and covers any background picture (space scene, ship or upload), which becomes the still picture for visitors who turn animation off. In Site admin › Look › Background (or a board's admin panel) the admin picks the scene from a tile of each one: **Match the theme**, any faction's scene by name (supporter scenes are locked like their themes), or **Off**, which shows the picture instead. Each visitor can pick their own in Display settings (the site's, their theme's own, one by name, or off) and press **Save**: logged in, their theme and backdrop are kept on their login and follow them to every page, browser and board. **Less motion**, or the device's reduce-motion setting, stills it. The fight's warp and cyno effects (`public/assets/fx/`) are EVE University captures under CC BY-SA 4.0, credited in `fx/CREDITS.txt`; the Gallente theme's Exo 2 font is in `public/assets/fonts/` with its licence (SIL OFL 1.1).

- **Site admin › Look** sets the main site's theme, and each board's admin panel sets the board's.
- **Display settings** (the sliders button in the header) lets every visitor pick a theme for themselves. It replaces the site's colours for them only; the background picture stays.

Wrecklog's own and the four empire themes are free. The other factions and Photon are **supporter themes**: they unlock for a pilot once they have given 50m ISK in total, in game, to the site's donation character. Any character on their login counts, and every character on it gets the themes. The site owner always has them. A board admin needs to have unlocked them to pick one for a board (a board already using one keeps it).

**Site admin › Supporters:**

- **Connect the donation wallet:** log in with the character players give ISK to and allow Wrecklog to read its wallet. You stay logged in as yourself. The sync job then reads its wallet journal once an hour (**Check now** does it straight away) and keeps every donation it sees; EVE only shows the last 30 days.
- **Unlock every theme for them:** mark a pilot as a supporter by hand, for a gift made before the wallet was connected or any other reason. **Take back** undoes it.

**One step for you:** at developers.eveonline.com, open your Wrecklog application and add the scope **esi-wallet.read_character_wallet.v1**. Only the donation character is ever asked for it.

## Scan: local chat and D-Scan

**Scan** in the menu (on the main site and on every board) takes a paste from EVE and makes sense of it.

- **Local chat:** select the pilots in the chat's member list, copy, paste. Each pilot appears with their corp and alliance (checked with EVE right now), kills and losses over the last 30 days, and where, when and in what ship they were last seen. Pilots active in the last hour are marked. Everyone is grouped by alliance or corp, biggest group first; press a group to show only them. Names EVE doesn't know are listed separately. Up to 500 pilots at once.
- **D-Scan:** select the scanner's results, copy, paste. Ships are counted by class and type, with how many are on grid (within 10,000 km). Capitals, interdiction, logistics, and recons and covert ships are called out at the top, with structures, deployables and drones listed separately. Distances are read whatever language the client is in.
- **Share:** every scan gets a short link (Copy link) to drop in fleet chat or Discord. Opening the link shows the same paste with the pilots' latest activity. Scans are kept for a week.
- Activity comes from the kills stored on your Wrecklog, so the more it stores, the more a scan knows. To keep ESI calls in check, each address can run 12 scans a minute.

## Notifications on phones and computers

Logged-in pilots can turn on notifications under **Watchlist › Notifications on this device**. Kills and losses then pop up on that phone or computer within a minute or two, the way a chat app announces a message. Tapping one opens the kill.

- Each device is set up on its own. Pilots choose what to hear about: their own kills and losses, their whole corp (can be busy), and their watchlist. They can also set a minimum ISK value, and kills only, losses only, or both.
- Only kills from the last 3 hours are sent, so importing old history never sets phones off. More than three at once become one summary ("6 new kills and losses").
- **iPhone and iPad:** add the site to the Home Screen first (Share › Add to Home Screen), then turn notifications on from the app it adds. Android, Windows, Mac and Linux browsers work straight from the website.
- **No setup for you.** Wrecklog sends standard web push itself, with no outside service, accounts or keys to create. It makes its own signing key the first time someone turns notifications on. Messages are encrypted for the device that asked, and the server only sends to the browser makers' own push services (Google, Mozilla, Apple, Microsoft). Devices that are switched off or uninstalled are forgotten automatically.
- Notifications need the site's https address, which you already have through Cloudflare.

## Module tags on kill pages

On the fitting wheel and in the item list, module icons are shown whole, so CCP's own corner tag shows (Tech II, Faction, Storyline, Deadspace, Officer and so on), exactly as in the game. Hovering, tapping a slot or a screen reader gives the kind in words. The kind comes from ESI (each type's meta group). Types stored before 1.29 learn theirs when a kill page shows them, and the sync job fills in the rest within a few runs.

## Fit comparison on kill pages

Under the items on a kill page, Wrecklog compares the fit with what other pilots fly on the same hull, once at least 8 losses of that hull are stored. It says whether the fit is standard, mostly standard, its own twist or unusual. It names a common fit when the fit matches one exactly, lists modules few pilots use on that hull, and lists modules most pilots fit that this one left out. **Common fits** links to the ship's page with the full breakdown.

## Downtime

Site admin › **Downtime** takes the killboard offline for a while, typically to import the whole killmail history in one go instead of sharing the server with visitors for days.

- **Now or later.** Pick a start time (EVE time) and every page shows a notice until then. It lasts **until the history import is complete** (the site comes back by itself) or until a time you set.
- **Visitors** get a maintenance page with the import's progress: a ruler of EVE's years filling back from today, killmails imported, the rate and the time left. It reads two small files and never the database, refreshes itself every 20 seconds and opens the killboard when it's back. The API, RSS and share links answer 503 meanwhile.
- **You** still see the whole site while logged in as the site owner (`OWNER_ID`), with a notice that downtime is on. The maintenance page has a "Site admin? Log in" link.
- **The import runs flat out, in parallel,** while the site is down. SQLite has one writer, and most of importing a killmail isn't writing, so worker processes (the machine's threads less two, up to 8; `import_workers` to choose) each take a day: download it, unpack it, read, value and pack every mail, and work out its index rows and rankings counts, leaving them as ready-made chunks of 15,000 mails in `data/history/work`. The history job only inserts the chunks, in order, almost an hour per run, with a big database cache (a fifth of the machine's memory, 1 to 32 GB; `import_cache_mb` to set it yourself) and PHP's JIT. Its saves don't wait for the disk to confirm each write, and checkpoints are made by the importer every 128 MB of write-ahead log rather than after every save (if Windows crashed or the power failed mid-import, the database could be damaged and would need restoring from a backup; a PHP error or a stopped job can't do that). Measured on a 2-core test machine: about 2,800 mails a second per worker and 8,000–10,000 a second for the writer; on a 6-core server, around 5,000 a second overall. The list of who was on each kill (inv, kept in pilot order) is the biggest table and the slowest to add to on spinning disks, as each kill's rows land in a dozen far-apart places; during the import those rows go onto the end of a holding table instead and are put in order once, as the last step before the site comes back (it can take an hour or two on a full history, and the maintenance page says so). If the downtime is ended before the import is done, they go in a slice at a time afterwards. The last two weeks go the usual way, as they also feed the front page counters. Backups and war syncs wait until it's over; live kills keep arriving from zKillboard and still go first.
- **From the server:** `php cron/downtime.php on` (now, until the import is complete), `on --at "2026-12-08 19:00" --until "2026-12-09 07:00"`, `on --reason "…"`, `off`, `status`. Windows: `C:\php\php.exe cron\downtime.php on`.
- Every start and end goes in the server log.

## Wreckwire (the live feed)

Live kills come from **Wreckwire**, Wrecklog's reader for zKillboard's R2Z2 feed: every kill zKillboard gets is published as a numbered file (with the full killmail and its values), kept for at least a day. Wreckwire reads them in order and keeps its place in `data/stats/wreckwire.json`, so if the feed job or the whole server is down for a while it carries on where it stopped instead of missing what came in meanwhile. It follows zKillboard's rules: at most 8 requests a second (their limit is 15), at least 6 seconds before asking again for a kill that isn't out yet, and it stops if zKillboard refuses it. If it's refused or keeps failing, the feed uses RedisQ for an hour and says so in the server log; Site admin › Server shows which one is in use. To use RedisQ only, set `'live_source' => 'redisq'` in `src/config.php`.

## Speed

- **Cloudflare's cache (needs one rule in Cloudflare):** answers to logged-out visitors hold nothing about them, so api.php marks the public ones (kills, pilot/corp/alliance pages, rankings, battles, the front page and feed) as fine for Cloudflare to keep for 20 seconds to 10 minutes, depending on how fast each changes. Everyone asking for the same page in that time gets Cloudflare's copy and this server works it out once. Browsers never keep them, and anyone logged in asks at a different address (`u=1`), so nobody ever gets someone else's view; a shared answer never carries a cookie. Cloudflare only caches api.php once you add a Cache Rule: Cloudflare dashboard › your domain › **Caching › Cache Rules › Create rule**, name it "Wrecklog API", *Custom filter expression*: Hostname equals `kb.example.com` **and** URI Path equals `/api.php`; then **Eligible for cache**, Edge TTL **Use cache-control header if present, bypass cache if not**, Browser TTL **Respect origin**, and Deploy. Without the rule nothing changes. `'edge_cache' => false` in config.php turns it off.
- **Clean page addresses:** pages live at addresses like `kb.example.com/kill/123` (not `…/#/kill/123`), so a link copied straight from the address bar shows a proper preview in Discord or Slack: the ship that died, the pilot's record or the battle, with its picture. The web server sends these addresses to index.php (`.htaccess` on Apache, `web.config` on IIS, which needs Microsoft's free URL Rewrite module: see WINDOWS-SERVER.md). Old `#/` links still open the right page. Only link-preview fetchers (Discordbot and friends) get the page described, kept for 10 minutes, so people's page loads don't wait for it. `'clean_urls' => false` in config.php keeps the `#/` addresses.
- **The front page** is built by the feed job every minute into a file, and a visit only reads that file, so it opens at once however busy the database is.
- **Big databases:** the front page, "since your last visit" and the fight lists read a slim index of time, value and what died (`km_tv`) instead of whole killmail rows, and a hull's common fits find its losses through `km_ship`. These are built once by the feed job after updating, not by a page. Site admin's counts are made by the feed job every 5 minutes, and the fights list is kept for two minutes.
- **Pages that save while the import runs:** background jobs pause a little longer between their writes while pages are being asked for, so a page that needs to save something gets in quickly.
- **Names ESI can't give:** a deleted character or a made-up id on an old mail makes ESI refuse a whole batch of names. The batch is split until that id is found, and it's remembered for a week, instead of being asked about (and logged as an ESI 404) on every page.

- The 3D viewer and three.js (about 300 KB) load only on kill pages, and only after the page has been drawn. Every other page skips them.
- Pointing at a kill link starts fetching that killmail, so the page usually opens straight away when clicked.
- Web fonts load without holding up the first paint.
- Going back returns you to the same place on the page you left, instead of the top.
- While a page loads, a quiet outline of it shows instead of a blank screen. Long kill lists only draw the rows on screen.

## Display settings for visitors

Anyone can press the sliders button at the top (or **Display settings** at the bottom of any page) to make the site easier for them to read. Their choices are saved in their own browser, apply before the page draws, and don't change the site for anyone else. The theme and background stay as the admins chose them.

- **Text size:** Standard, Large or Larger. Text sizes follow the browser's own text size setting too.
- **Kill and loss colours:** green and red, or colour-blind friendly blue and orange. In that mode, and in high contrast, losses are also labelled "Loss" in words. Screen readers always hear it.
- **Contrast:** Standard or High, with brighter text and lines, and solid panels over any background picture.
- **Times:** EVE time or the visitor's own local time, for kill times and dates. Charts of busy hours stay in EVE time.
- **Kill lists:** Comfortable or Compact.
- **Motion:** follow the device's setting, or always reduce it (this also stops the 3D ship turning by itself).

On phones, **Copy link** buttons open the phone's share sheet instead, so a kill goes straight to Discord or a message.

## Languages

The site speaks every language the EVE client does: English, German, French, Russian, Spanish, Japanese, Simplified Chinese and Korean. Visitors get the first of these their browser asks for, and can pick another under **Display settings → Language**. Dates and "5 minutes ago" are written the way the browser writes them in that language.

- **What stays in English:** names of ships, items, systems and regions, as EVE gives them; pilot, corporation and alliance names; anything people wrote themselves (comments, notes, banners, campaign names); and Site admin, which only the site's owner sees. Board settings and hosted board admin pages are translated.
- **The dictionaries** are plain files in `public/assets/i18n/`, one per language (`de.json`, `fr.json`, `ru.json`, `es.json`, `ja.json`, `zh.json`, `ko.json`). Each line is the English text and its translation; `{0}` and `{1}` stand for a number or a name. To correct a translation, edit the file: the page picks the change up on the next load, past every cache.
- **New text** shows in English until a line for it is added to each file.

## Monthly reports and the hall of fame

Every pilot, corporation, alliance and hosted board has a monthly report: press **Report** on its page, or **Reports** in a board's menu.

- **The month at a glance:** kills, losses, ISK destroyed and lost, ISK efficiency and solo kills, each compared with the month before.
- **Awards:** pilot of the month, most ISK destroyed, most final blows and most solo kills (for corporations, alliances and boards).
- **Charts and lists:** kills and losses day by day, the most valuable kills and the worst losses, top pilots, ships flown and killed, favourite systems and the busiest hours.
- **Hall of fame:** the same page over all time, with the best month and best day on record.

Past months are worked out once and kept; the current month refreshes every ten minutes. Each report has its own link, so you can paste it anywhere.

Hosted boards can also post the report to their Discord channel: tick **Monthly report** under their admin panel › Discord. It goes out in the first days of each month, covering the month just finished.

## Wrapped

Every pilot has a Wrapped: their year as a set of cards to tap through, made for phones. Press **Wrapped** on a pilot's page. From 1 December it opens the year that's ending, and before that the last full one; any year works by its address (`#/wrapped/PILOT_ID/2026`). Through December the home page has a banner too, which goes by itself when the new year starts (EVE time): your own Wrapped when you're logged in, or a search for any pilot.

**One link for everyone:** `/wrapped` (or `/#/wrapped` without clean addresses) opens your own Wrapped when you're logged in. If you aren't, it asks you to log in and then opens it. From 1 to 7 January it opens all of EVE's year instead, once that's ready; `/wrapped/me` is always your own.

- **The cards:** how many ships they saw die, month by month and against the year before; the ISK bill; a question (which ship did you fly the most?) and its answer; somebody's worst day; a memorial for their own worst loss; the system they basically live in; the hour not to meet them; the people in their year; who they were (a name for what they fly most, such as The Fishhook for tacklers); and a summary to share. A card with nothing to say is left out. The words are in `viewWrapped` and `WRAP_ROLE` in `app.js`, translated in `assets/i18n`.
- **Public kills only,** as on the pilot's page, so anyone can open and share one. A link pasted into Discord or Slack shows the headline numbers and the ship.
- **Counts cover every kill of the year.** To see who flew what with whom, up to 500 mails spread over the year are opened, so for a pilot with more those cards give shares ("about 40% of your kills").

A finished year is worked out once and kept; the running one refreshes every six hours.

**All of EVE.** When the year is over, the home page swaps to the whole of New Eden's Wrapped for one week, 1 to 7 January (EVE time), and then takes it down by itself. Its address (`#/wrapped/eve/2026`) keeps working after that. A background job of its own (`src/jobs/wrapped.php`, started by the feed job) gets it ready from 20 December, a month of killmails at a time, and finishes it once December is over; the banner waits until it's ready. It covers the public kills this site has stored. If EVE Ref counts more for the year than are stored here, the first and last cards say what share the site holds.

## Backups

Every night (at 04:00 EVE time unless you set `backup_hour`) the sync job starts a backup, in its own process (`src/jobs/backup.php`, shown as "Backup" under Jobs in Site admin › Server) so the sync carries on meanwhile: on a full history the copy takes hours. Each goes in its own dated folder:

- `database.sqlite`: a copy of the database taken while the site keeps running (SQLite's `VACUUM INTO`), checked before it counts
- `config.php` (and `.env` if there is one): your settings, which hold your secrets, so keep backups somewhere private
- `logos/` and `backgrounds/`: boards' uploaded logos and backgrounds, and the ship cut-outs

A copy that never finished (the process was stopped part way) has no `done.txt`; the next backup deletes it, since each can be tens of GB. The newest 7 are kept, or 3 once the database passes 10 GB (a full history makes each copy tens of GB); set `backup_keep` to choose. A backup is skipped, with a note in Site admin, if it would leave less than a tenth of the drive free. By default they go to `data/backups`, on the same drive as the site; to survive a failed drive, set `backup_dir` to a folder on another one, for example `'backup_dir' => 'D:\backup\wrecklog'`. Wrecklog refuses any folder inside `public/`, where the web server would hand the files out. Site admin › Backups shows the backups, the free space where they go, and a **Back up now** button; it also explains how to restore one. Turn them off with `'backups' => false`. On MySQL, back the database up with `mysqldump`; the settings and uploads are still copied.

## Server statistics

Site admin opens with a **Server** panel that updates itself while it's open:

- **Live:** CPU, memory and requests for the last few minutes, updated every 5 seconds, and when each background job last ran. While the panel is open, the feed job reads the machine every 10 seconds; nobody watching, nothing is read. The rest of the panel refreshes every minute.
- **Reading the charts:** hover over any chart, or focus it and use the arrow keys, to see the time and values at that point.

- **The machine:** CPU, memory, free disk, database size and how long the server has been up, with 24-hour charts. The feed job takes a sample every 5 minutes (on Windows it asks PowerShell, on Linux and Docker it reads `/proc`).
- **The site:** requests per hour and how long they take (the average, and the time 95% of them finish under), the slowest kinds of request in the last hour, and anything that took over a second. Each page and API request adds one line to `data/stats/req-<hour>.tsv`; the sync job deletes them after two days.
- **The work:** killmails stored per hour, the background jobs' last runs, the history import's progress, PHP and OPcache, and mails waiting to load.

## Speed

- While the history import or the feed is saving killmails, a page that only reads never waits on them: small saves it would make on the way (caches, names fetched from ESI) are skipped if the database is busy, and made next time. The background jobs keep each save short (a quarter of a second) and pause between them.
- SQLite reads use memory-mapped pages and a larger cache.
- The browser keeps what it has just loaded for a short while (15 seconds to 2 minutes, depending on the page), so going back to a page is instant. Any change you make clears it.
- **Big pilots, corps and alliances:** kill lists read their index rows newest first and stop at 50, instead of collecting every row they have first. Anything over a time window (the last 7 days, a year's calendar, a month's report) reads only rows from mails in that window: killmail ids grow with time, so the window is also a range of ids. All-time totals on a page come from the running totals in `stat`. On a test database with an entity on 640,000 mails, a pilot or corp page went from several seconds to a few hundred milliseconds, and its kill list from a quarter of a second to a few milliseconds.
- **Short server-side caches:** a page's side panels (top lists, months, calendar, intel, local summary) are kept for 5–10 minutes, place headers for 5, trophies for an hour, and a filtered first page of the kill feed for 30 seconds, so the next visitor gets them at once. A finished battle report is kept for 6 hours as a gzipped file in `data/cache` (a minute while the fight is on); the sync job clears files older than 2 days. The panels of a pilot, corp or alliance page (Intel, Top, months, calendar, facts, summary, leaderboard, battles, stats box) are kept as files too, so they answer in a few milliseconds even while the history import is writing: an older copy is shown at once while the warm job works out a new one, and every 15 minutes the sync job has the warm job prepare them for the 10 busiest corps and alliances, before anyone asks. Rate limit counts are small files in `data/run/rl`, so no page waits on the database to count a visitor.
- **Smaller answers:** API answers go out gzipped (a kill list is roughly a sixth of the size), which matters most when the site runs over a tunnel from a home connection. A battle report no longer sends every lost ship twice.
- **zKillboard's figures:** a page whose zKillboard totals are older than 12 hours shows them straight away and the sync job fetches new ones. Once the whole history is stored here, no page waits for zKillboard at all, not even for a pilot nobody has looked at yet: it shows the totals from the stored mails meanwhile.
- **All-time ranks** in a stats box come from a small table (`stat_rank`) the sync job rebuilds every 6 hours, one indexed row per rank. Counting everyone with more kills on every view read tens of millions of rows: up to two minutes for one stats box. ISK ranks treat totals within 0.01% of each other as level. The whole stats box is kept for 5 minutes.
- **Answers that take a while to work out** (a hull's common fits) are shown as they are once older than their 6 hours, and the feed job starts a background job (`src/jobs/warm.php`, "Cache refresher" in Site admin › Server) that works them out again for the next visitor.
- **Filtered kill feeds** (10b+, null sec, ganks, a date years back) test the filter on the slim `km_tv` index and read only the 50 mails that match, instead of reading every mail newest first until 50 match.
- **Kill pages** never wait for the market price list (the sync job keeps it fresh) and wait at most a second and a half for ESI's module details.
- **Slow query log:** any database query a page waits over 300 ms for is written to `data/logs/slow-<date>.log` with the page that asked (kept 14 days), so a slow board can be looked into.
- **A system's kills** are listed through `km_sysid` (system, id), built once by the feed job like the others.

## Locking Site admin to your character

Set `OWNER_ID` in `.env` (or `owner_id` in `src/config.php`) to your character's ID: the number in its zKillboard address. For Rick Dastardly that's `OWNER_ID=825291091`. Then:

- Only that character can open Site admin. Nobody can be promoted, and editing the database to mark someone else as admin does nothing.
- It has to log in as itself. Logging in with an alt that's linked to it doesn't count.
- On its first login, Wrecklog pins the EVE account the character belongs to (CCP's owner hash). If the character is ever sold or transferred to another account, it loses Site admin. If you move it to another account of yours on purpose, run `docker compose exec web php cron/reset-owner.php` (Windows setup: `php cron\reset-owner.php`) on the server, then log in again.
- Site admin needs a login from the last 12 hours. After that it asks you to log in again, so an old or stolen session can't be used for it.
- Being site admin gives no access to anyone's board settings: hosted boards, corp boards and personal boards belong to their own leaders.

Turn on CCP's two-step verification for the EVE account that holds the character: Site admin is then as safe as that account.

Without `OWNER_ID`, the older rule applies: the first pilot to log in is admin and can make others admin.

## Privacy and security notes

- Refresh tokens are encrypted with `app_key` (AES-256-GCM). If you change `app_key`, everyone has to log in again for sync.
- If a character changes hands (a new owner hash at login), the old owner's token and personal board are dropped.
- All changes go through POST requests with a CSRF token. Sessions use HttpOnly, SameSite=Lax cookies, marked Secure when `site_url` is https.
- Anything that changes something refuses GET, checks the browser's Origin header and the page's token, and is rate limited (40 changes a minute per pilot or address; 30 new history pulls an hour per address). Cloudflare's visitor address is only trusted from the tunnel or the local network.
- Every database query takes visitors' values as parameters; ids are read as numbers only. Text from visitors, ESI and board admins is escaped before it reaches the page, and the page sends a Content Security Policy (scripts only from Wrecklog itself, three.js and the dogma engine from jsDelivr, and inline scripts with a per-page nonce), so a slip in escaping still couldn't run a script.
- Errors never show file paths, SQL or server versions: visitors get a plain sentence, the details go to `data/wrecklog.log`. On IIS, web.config hides the server's own error pages and refuses `.md`, `.sqlite`, `.log`, `.env` and `.git` files.
- On Cloudflare it's worth turning on "Always Use HTTPS" and leaving Rocket Loader off (it rewrites scripts, which the page's security policy blocks).

## Limits, honestly

- **Fitted stats.** **With fit** assumes every skill at V (the killmail doesn't say what the pilot had trained), leaves propulsion modules off like the fitting window does, and puts other modules in the state EVE gives a fit when it imports one. Boosts, links and implants beyond those on the mail aren't counted. The numbers are worked out in the visitor's browser by EVEShip.fit's dogma engine (WebAssembly, about 0.6 MB) with its copy of CCP's static data (about 10 MB), both loaded from jsDelivr the first time someone opens **With fit** and cached by the browser after that; the data follows EVE patches by itself.
- **Which kills are stored.** Only kills touching a board on your site are stored, plus anything added by hand. Battle reports therefore show the fights your boards were part of.
- **Turret mounts.** Turrets aren't part of the hull models. The markers come from CCP's own hull data: the ship's graphic (ESI) names its hull, and the game client's resource index (binaries.eveonline.com, checked once a day for a new build) says where that hull's file is on resources.eveonline.com. Its turret locators are read and kept in `data/sof`. CCP gives mount positions in metres and the converted models use their own scale and axes, so the 3D view fits one to the other and shows no markers at all for a hull where they don't line up. Launchers have no mount on the model. The first look at a hull after a new EVE build downloads the client's resource index once (tens of MB).

## Credits

- **Killmail data:** CCP's ESI and zKillboard (R2Z2, RedisQ and API). Full history comes from EVE Ref's killmail archives (data.everef.net, by Autonomous Logic). Pages link out to zKillboard and EVE-KILL.
- **Fitted stats:** EVEShip.fit's [dogma engine](https://github.com/EVEShipFit/dogma-engine) and [patched SDE](https://github.com/EVEShipFit/sde-patched) (MIT), from jsDelivr.
- **3D hulls:** EVE Online game assets converted to glTF by EstamelGG's [EVE Model Gallery](https://github.com/EstamelGG/EVE_Model_Gallery). © CCP, for non-commercial use, so keep the site non-commercial.
- **Images:** ship renders, icons, portraits and logos come from CCP's image server.
- **Libraries:** [three.js](https://threejs.org) (MIT), with the Draco decoder (Apache 2.0) bundled in `public/assets/draco`.

EVE Online and all related logos and assets are trademarks or registered trademarks of CCP hf. This project is not affiliated with or endorsed by CCP.
