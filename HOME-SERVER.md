# Running Wrecklog on your home server (kb.gurista.co.uk)

Wrecklog runs on your own machine in Docker, and a Cloudflare Tunnel publishes it at `https://kb.gurista.co.uk`. The tunnel is an outbound connection from your server to Cloudflare, so you don't open ports on your router, and your home IP address isn't shown. Cloudflare handles HTTPS.

You need:
- a machine that stays on, with Docker. This can be Linux, Windows with Docker Desktop, or a NAS with Docker such as Unraid, Synology Container Manager or TrueNAS.
- disk space for the history: about 5–6 GB per year imported, and about 100 GB for everything since 2007.
- `gurista.co.uk` using Cloudflare's nameservers (Cloudflare dashboard › your domain › DNS shows it's active).

## 1. Create the tunnel in Cloudflare

1. In the Cloudflare dashboard go to **Networking › Tunnels** and choose **Create Tunnel**. Name it `wrecklog`.
2. When it shows how to install the connector, copy the long token that follows `--token`. That token is all the tunnel needs. Keep it private.
3. Open the tunnel and, under **Routes**, choose **Add route › Published application**:
   - Hostname: subdomain `kb`, domain `gurista.co.uk`
   - Service: **HTTP**, URL `web:80`

   `web` is the name of the site's container. The tunnel container reaches it by that name inside Docker.

## 2. Register the EVE application

At <https://developers.eveonline.com/applications>, create an application (or edit your existing one):
- **Callback URL:** `https://kb.gurista.co.uk/callback.php`
- **Scopes:** `esi-killmails.read_killmails.v1`, `esi-killmails.read_corporation_killmails.v1`, `esi-characters.read_corporation_roles.v1`, `esi-fittings.write_fittings.v1`, `esi-wallet.read_character_wallet.v1`

## 3. Configure

Put the `wrecklog` folder on the server, then in that folder:

```sh
cp .env.example .env
openssl rand -hex 32        # paste the result as APP_KEY
```

Edit `.env` and fill in `EVE_CLIENT_ID`, `EVE_CLIENT_SECRET`, `CONTACT`, `APP_KEY` and `TUNNEL_TOKEN`. To start with a smaller history, set `HISTORY_FROM` to something like `2024-01-01`; you can move it back later from the admin page.

## 4. Start it

```sh
docker compose up -d --build
docker compose logs -f tunnel      # wait for "Registered tunnel connection", then Ctrl+C
```

Open <https://kb.gurista.co.uk> and log in. Only the character in `OWNER_ID` (set it in `.env` first: Rick Dastardly is `825291091`) can open Site admin. Open **Site admin** from the account menu: every setup check should be green within a couple of minutes, and the history import starts on its own. From the server, `docker compose exec -u www-data web php cron/check.php` runs the same checks and more, including whether the site answers at its public address.

There are three containers:
- `web`: the site.
- `jobs`: the live zKillboard feed, the history import and the 15-minute sync. This replaces cron.
- `tunnel`: the Cloudflare connector.

All data lives in the Docker volume `wrecklog-data` (a volume rather than a folder, because SQLite needs proper file locking, which folders shared from Windows don't give it). Docker Desktop keeps volumes inside its disk image; if C: is small, move it under Docker Desktop › Settings › Resources › Advanced › Disk image location.

## Everyday things

- **Speed up the first history import:** `docker compose exec -u www-data jobs php cron/history.php 3600` runs it flat out for an hour. You can run it again whenever you like.
- **See what it's doing:** the admin page, or `docker compose exec web tail -f /var/www/wrecklog/data/wrecklog.log`.
- **Update to a new version:** once the code is on GitHub, set `UPDATE_REPO=owner/name` in `.env` and run `docker compose up -d`. From then on, Site admin › Updates shows what's new and **Update now** installs it. The code folder is mounted into the containers, so no rebuild is needed unless the admin page says so. Without GitHub: copy the new files over the old ones (keep `.env`), then run `docker compose up -d --build`.
- **Back up:** `docker compose stop jobs web`, then `docker run --rm -v wrecklog_wrecklog-data:/data -v "$PWD":/backup alpine tar czf /backup/wrecklog-backup.tgz -C /data .`, then `docker compose start web jobs`. (The volume name is the folder name + `_wrecklog-data`; `docker volume ls` shows it.)
- **Try it on your network before going public:** uncomment the `ports` line under `web` in `docker-compose.yml` and open `http://SERVER-IP:8080`. Logins won't work on that address, because CCP only redirects to `SITE_URL`.
- **Put it on your phone:** open https://kb.gurista.co.uk on the phone, then Share › Add to Home Screen (iPhone) or the menu › Install app (Android).
- **Stop everything:** `docker compose down`. Your data stays in the volume (only `docker compose down -v` would delete it).

## If something's wrong

- **The tunnel shows as down in Cloudflare:** check `docker compose logs tunnel`. It's usually a token pasted with a space or line break.
- **Cloudflare shows a 502 or 1033 error:** the route's service must be `http://web:80`, not `localhost`. Run `docker compose ps` and check that `web` is running.
- **Login fails:** `SITE_URL` in `.env` and the callback URL at CCP must both be `https://kb.gurista.co.uk` exactly.
- **History is stuck:** the admin page shows the error. A failed day is retried automatically on the next run.
