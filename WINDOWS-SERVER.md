# Running Wrecklog on Windows Server (kb.gurista.co.uk)

This sets Wrecklog up on Windows Server 2019, 2022 or 2025 with IIS and PHP, and publishes it through a Cloudflare Tunnel. The tunnel is an outbound connection from the server to Cloudflare: no ports are opened on your router, your home IP address isn't shown, and Cloudflare handles HTTPS. Docker Desktop doesn't run on Windows Server, which is why this uses IIS.

You need:
- An administrator account on the server.
- `gurista.co.uk` on Cloudflare (Cloudflare dashboard › your domain › DNS says it's active).
- Disk space for the history: about 5–6 GB per year imported, about 100 GB for everything since 2007.

It takes about 20 minutes. At any point, this command says what's working and what's left:

```powershell
C:\php\php.exe C:\wrecklog\cron\check.php
```

## 1. PHP

1. From <https://windows.php.net/download>, download **PHP 8.3, VS16 x64 Non Thread Safe** (the zip). Unzip it so that `C:\php\php.exe` exists.
2. Install the **Visual C++ 2015–2022 x64** runtime: <https://aka.ms/vs/17/release/vc_redist.x64.exe>.

## 2. The Wrecklog folder

Unzip `wrecklog.zip` to `C:\` so that you have `C:\wrecklog\public\index.php`. (Another drive is fine; use that path below instead.)

## 3. The EVE application

At <https://developers.eveonline.com/applications>, create an application, or edit the one you have:
- **Callback URL:** `https://kb.gurista.co.uk/callback.php`
- **Scopes:** `esi-killmails.read_killmails.v1`, `esi-killmails.read_corporation_killmails.v1`, `esi-characters.read_corporation_roles.v1`, `esi-fittings.write_fittings.v1`, `esi-wallet.read_character_wallet.v1`

Keep the page open: the next step asks for its **Client ID** and **Secret Key**.

## 4. Run the setup

Open **PowerShell as Administrator** and run:

```powershell
cd C:\wrecklog
powershell -ExecutionPolicy Bypass -File .\windows\setup.ps1
```

It turns on IIS, installs Microsoft's free **URL Rewrite** module for IIS (for page addresses like `kb.example.com/kill/123`), sets up PHP, creates the site on `127.0.0.1:8080` (only reachable from the server itself), gives IIS write access to `data\`, and adds three scheduled tasks: the live feed, the history import and the 15-minute sync.

The first time, it asks for the site address, the EVE Client ID and Secret Key, a contact (an email address or your character name) and the character that owns Site admin (Rick Dastardly, `825291091`, is the default). Your answers go into `C:\wrecklog\src\config.php` on this server and nowhere else; the Secret Key isn't shown as you type. It also makes a random `app_key` for you.

It finishes by running the check. The site answering on `127.0.0.1:8080` is what matters here: the public address only works after the next step.

The setup is safe to run again. It leaves an existing `config.php` alone.

**Already set up before URL Rewrite was part of this?** Install it once (PowerShell as Administrator), then update Wrecklog as usual:

```powershell
Invoke-WebRequest "https://download.microsoft.com/download/1/2/8/128E2E22-C1B9-44A4-BE2A-5859ED1D4592/rewrite_amd64_en-US.msi" -OutFile C:\rewrite.msi; (Start-Process msiexec.exe -ArgumentList '/i C:\rewrite.msi /qn /norestart' -Wait -PassThru).ExitCode; iisreset
```

Without it, pages keep their older `…/#/kill/123` addresses, and the updater leaves `public\web.config` as it was: IIS refuses every page of a site whose web.config has rewrite rules it can't read.

## 5. The Cloudflare Tunnel

1. In the Cloudflare dashboard, open **Networking › Tunnels** (in older dashboards, **Zero Trust › Networks › Tunnels**).
   - If you already have a tunnel for this server, open it and go to step 3.
   - Otherwise choose **Create Tunnel**, pick **Cloudflared**, and name it `wrecklog`.
2. Choose **Windows**. Cloudflare shows two things to do: download and install `cloudflared`, then run a `cloudflared.exe service install ...` command with a long token. Run that command in the Administrator PowerShell. It installs the connector as a Windows service, so it starts with the server.
3. Under **Routes** (or **Public Hostname**), add:
   - Hostname: subdomain `kb`, domain `gurista.co.uk`
   - Service: **HTTP**, URL `127.0.0.1:8080`

   Use `127.0.0.1`, not `localhost`. Windows may send `localhost` to IPv6, where the site isn't listening, and Cloudflare then shows error 502.
4. Wait for the tunnel to show **Healthy**, then run the check again. "The site answers at its public address" should now say `[ok]`.

## 6. First login

Open <https://kb.gurista.co.uk> and log in with EVE Online as Rick Dastardly. **Site admin** is in the account menu: its checks should all be green within a couple of minutes, and the history import starts by itself.

## 7. Hosted boards (stemp.gurista.co.uk and the like)

Wrecklog can set up Cloudflare for board subdomains itself:

1. In Cloudflare, go to **My Profile › API Tokens › Create Token › Custom token**, with these permissions:
   - Zone › Zone › Read
   - Zone › DNS › Edit
   - Account › Cloudflare Tunnel › Edit
2. Put it in `C:\wrecklog\src\config.php` as `'cf_api_token' => '...'`. Don't paste it anywhere else.
3. Within 15 minutes (the sync task), Site admin shows "Cloudflare is set up". The check says so too.
4. Then delete the token: empty it in `config.php` and delete it in Cloudflare. It's only needed once.

## 8. Updates from GitHub

Once the code is in a GitHub repository, set `'update_repo' => 'owner/name'` in `config.php` (plus `'update_token'` if the repo is private). Site admin › Updates then shows what's new, and **Update now** installs it. Updates never touch `config.php` or `data\`.

If an update changes `windows\setup.ps1`, the feed task runs it again by itself within a minute, with no questions and keeping the site's port, through a one-off **Wrecklog setup** task that runs as SYSTEM. Its output goes to `C:\wrecklog\data\logs\setup.log`, and Site admin › Updates says when it ran. Files that were in use during an update are installed again a couple of minutes later. Set `'auto_setup' => false` in `config.php` to run the setup yourself instead.

## No commands to run day to day

Once the setup has run, nothing needs starting from PowerShell:

- The three tasks start the jobs every minute (the sync every 15), end a run that hangs (feed after 15 minutes, sync after an hour, history after two) and try again when a start fails.
- If a task stops starting its job anyway, the other jobs notice and start it themselves within a few minutes. The server log in Site admin › Log says when.
- If a task gets turned off (Disabled in Task Scheduler), the jobs turn it back on once it has been off for 10 minutes, and the server log says so. While the site is stopped as well (the backup steps below), nothing runs, so nothing is turned back on under you.
- Site admin › Server › Jobs has **Run now** on a job that's late, and **Stop** on one that's stuck.
- Site admin › History import › **Import faster** speeds up the history import, instead of `php.exe cron\history.php 3600`.

## Everyday things

- **Speed up the first history import:** Site admin › History import › **Import faster**, or Site admin › Downtime to run it flat out. (By hand, `C:\php\php.exe cron\history.php 3600` in `C:\wrecklog` still works; the scheduled task skips its turn while it runs.)
- **See what it's doing:** Site admin, or `Get-Content C:\wrecklog\data\wrecklog.log -Tail 30 -Wait`.
- **Back up:**
  ```powershell
  Stop-Website Wrecklog; Get-ScheduledTask "Wrecklog*" | Disable-ScheduledTask
  Compress-Archive C:\wrecklog\data, C:\wrecklog\src\config.php D:\backup\wrecklog-$(Get-Date -f yyyy-MM-dd).zip
  Get-ScheduledTask "Wrecklog*" | Enable-ScheduledTask; Start-Website Wrecklog
  ```
  `config.php` holds your secrets, so keep the backup somewhere private.
- **Put it on your phone:** open the site on the phone, then Share › Add to Home Screen (iPhone) or the menu › Install app (Android).

## If something's wrong

Run the check first: `C:\php\php.exe C:\wrecklog\cron\check.php`. Each `[FIX]` line says what to do.

- **Cloudflare error 502 or 1033:** the tunnel route must be `http://127.0.0.1:8080`. Check that the site answers on the server itself: open `http://127.0.0.1:8080` in a browser on the server.
- **The tunnel shows as down:** open **Services** and check that **Cloudflared agent** is running. Reinstall it with the `service install` command from the dashboard if needed.
- **Login fails:** `site_url` in `config.php` and the callback URL at CCP must both be `https://kb.gurista.co.uk` exactly.
- **"Last ran never" for the jobs:** open **Task Scheduler**, find the three **Wrecklog** tasks and look at **Last Run Result**. To see an error, run the same command by hand: `cd C:\wrecklog` then `C:\php\php.exe cron\feed.php 20`.
- **A blank page or error 500:** look in `C:\wrecklog\data\wrecklog.log`, and in IIS Manager › Wrecklog › Failed Request Tracing if it's still unclear.
