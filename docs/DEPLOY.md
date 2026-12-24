# Deploying Brainy Clan backend (production)

One Hetzner Cloud VPS runs everything with Docker Compose (`docker-compose.prod.yml`): **Caddy**
(automatic HTTPS) → **php-fpm** (`app`), **Horizon** (queues), **scheduler**, **MySQL 8.4**, **Redis**
and a **backup** container (nightly encrypted dump off-site). Budget: well under 200 CAD/month
(see Costs). Only ports 22, 80 and 443 are open; MySQL and Redis are never exposed.

Everything below was built and tested locally (production image boots, `php artisan about`, php-fpm
health, backup → restore round trip). The steps that need the real server (DNS, certificates,
Storage Box) are marked **(server)** and have not been run yet.

---

## 1. Hetzner account and server (server)

1. Create an account at <https://console.hetzner.cloud> and a project "Brainy Clan".
2. **SSH key** (on your PC, PowerShell): `ssh-keygen -t ed25519 -C "moe@brainyclan"` → upload the
   content of `~/.ssh/id_ed25519.pub` under *Security → SSH keys*.
3. **Add server**: location *Hillsboro (US-West)* or *Ashburn (US-East)* for North-American users
   (or Falkenstein/Helsinki — then update the privacy policy's "where data is stored"); image
   **Ubuntu 24.04 LTS**; a type with **8 GB RAM** (recommended; 4 GB works but leaves no headroom).
   Types per location: `docs/DEPLOYMENT_GUIDE.md` §2.2 (US locations sell only CPX/CCX); tick your SSH
   key; enable **Backups** (+20 %, whole-server snapshots, an extra safety net) and IPv6.
4. Note the IPv4 and IPv6 addresses.

## 2. Firewall and base system (server)

In the Hetzner console create a **Firewall** (inbound TCP 22, 80, 443 and UDP 443; everything else
dropped) and attach it to the server. Then on the server:

```sh
ssh root@<IPv4>
apt update && apt -y full-upgrade && apt -y install ufw unattended-upgrades fail2ban git
adduser --disabled-password --gecos "" deploy && usermod -aG sudo deploy
rsync --archive --chown=deploy:deploy ~/.ssh /home/deploy
# SSH: keys only, no root login
sed -i 's/^#\?PasswordAuthentication .*/PasswordAuthentication no/; s/^#\?PermitRootLogin .*/PermitRootLogin no/' /etc/ssh/sshd_config
systemctl restart ssh
ufw default deny incoming && ufw allow 22/tcp && ufw allow 80/tcp && ufw allow 443/tcp && ufw allow 443/udp && ufw --force enable
dpkg-reconfigure -plow unattended-upgrades     # automatic security updates
```

Note: Docker publishes ports past ufw; that is fine here because only Caddy publishes ports.

## 3. Docker (server)

```sh
curl -fsSL https://get.docker.com | sh
usermod -aG docker deploy
```

Log in again as `deploy` (`ssh deploy@<IPv4>`) and check `docker compose version`.

## 4. DNS, hosts and email (server)

Three hosts point at the same server; one Laravel app serves them all (decision 2026-10-22):

| Host | What it serves |
| --- | --- |
| `brainyclan.com` | the public **website**: landing page `/`, `/support`, `/privacy`, `/terms`, `/account/delete`, `/password/reset`, `robots.txt`, `sitemap.xml` |
| `www.brainyclan.com` | 301 → `https://brainyclan.com` (same path) |
| `api.brainyclan.com` | the **API** `/api/v1`, the **admin** `/admin`, **Horizon** `/horizon`, `/docs/api` |

At the registrar of **brainyclan.com** add (keep a low TTL, e.g. 300, until everything works):

| Type | Name | Value |
| --- | --- | --- |
| A | `@` (brainyclan.com) | `<IPv4>` |
| AAAA | `@` | `<IPv6>` |
| A | `www` | `<IPv4>` |
| AAAA | `www` | `<IPv6>` |
| A | `api` | `<IPv4>` |
| AAAA | `api` | `<IPv6>` |

(`www` may also be a `CNAME` to `brainyclan.com`.) Wait until `nslookup brainyclan.com`,
`nslookup www.brainyclan.com` and `nslookup api.brainyclan.com` return the server. Caddy requests a
Let's Encrypt certificate for each host on first start (ports 80/443 must be reachable).

### Website and hosts

- **Caddy** (`docker/caddy/Caddyfile`): `{$API_DOMAIN}` and `{$WEBSITE_HOST}` both go to php-fpm;
  `www.{$WEBSITE_HOST}` is a permanent redirect to `https://{$WEBSITE_HOST}{uri}`.
- **Laravel** (`.env.prod`): `APP_URL=https://api.brainyclan.com`, `WEBSITE_URL=https://brainyclan.com`,
  `WEBSITE_HOST=brainyclan.com`. With `WEBSITE_HOST` set the app routes by host:
  website paths requested on the API host get a 301 to the website host (old links such as
  `https://api.brainyclan.com/account/delete` keep working; non-GET requests get a 308), and `/api`,
  `/admin`, `/horizon`, `/docs`, `/livewire` and `/up` requested on the website host get a 301 to
  the API host (`App\Modules\Core\Http\Middleware\RouteByHost` and `RedirectToWebsiteHost`).
  Links the app and the emails get (legal pages, account deletion confirmation, password reset)
  are built on `WEBSITE_URL` (`App\Modules\Core\Support\Website::route()`).
- `robots.txt` lets crawlers index the website host only (the API host answers `Disallow: /`) and
  points to `https://brainyclan.com/sitemap.xml`.
- **Local dev:** `WEBSITE_HOST` empty, `WEBSITE_URL` defaults to `APP_URL`: every page answers at
  the same path on `http://localhost:8080` (`/`, `/support`, `/privacy`, …) — no host routing.
- **Store listings:** website `https://brainyclan.com`, support URL `https://brainyclan.com/support`,
  privacy policy `https://brainyclan.com/privacy`, account deletion URL
  `https://brainyclan.com/account/delete`, support email `support@brainyclan.com`.

### Email DNS

Two addresses, two different services:

- **`support@brainyclan.com` (receiving)** — a real mailbox at your mail provider (e.g. Google
  Workspace, Fastmail, Zoho, or the registrar's email forwarding). Add the **MX** records the provider
  gives you for `brainyclan.com` (name `@`), plus its SPF include. Test by sending a mail to it.
- **`no-reply@brainyclan.com` (sending)** — the app's emails (password reset, account deletion,
  web checkout links, staff alerts; one branded template, README "Emails") go out through the SMTP provider in `.env.prod` (`MAIL_*`, e.g. Postmark, Mailgun, Amazon
  SES). In the provider add the domain `brainyclan.com` (or a subdomain it suggests) and create the
  DNS records it shows:
  - **SPF**: one `TXT` record on `@`, e.g. `v=spf1 include:<mail provider> include:<smtp provider> ~all`
    — only **one** SPF record per name: merge the includes of the mailbox provider and the SMTP
    provider into it.
  - **DKIM**: the `TXT`/`CNAME` record(s) the SMTP provider gives (e.g. `<selector>._domainkey`).
    Add the mailbox provider's DKIM too.
  - **DMARC**: `TXT` on `_dmarc`: start with `v=DMARC1; p=none; rua=mailto:support@brainyclan.com`,
    move to `p=quarantine` once reports show both providers pass.
  - Some providers also want a custom **Return-Path / bounce** `CNAME` — add it, it aligns SPF.
- Check with the provider's "verify domain" button, then send a test: request a password reset
  for your own account and look at the headers (`spf=pass`, `dkim=pass`, `dmarc=pass`).

## 5. Code and configuration (server)

```sh
sudo mkdir -p /srv/brainy-clan && sudo chown deploy: /srv/brainy-clan
git clone <repository URL> /srv/brainy-clan && cd /srv/brainy-clan
cp .env.prod.example .env.prod && chmod 600 .env.prod
nano .env.prod
```

**Production `.env.prod` checklist** — every `CHANGE_ME` replaced:

- [ ] `CENTRAL_DOMAIN=brainyclan.com` — the root domain, first line of the domains block. Every
  domain-bearing value is derived from it with `${CENTRAL_DOMAIN}` and needs no edit: `API_DOMAIN`
  (`api.${CENTRAL_DOMAIN}`), `WEBSITE_HOST` (`${CENTRAL_DOMAIN}`), `APP_URL` (`https://api.${CENTRAL_DOMAIN}`),
  `WEBSITE_URL` (`https://${CENTRAL_DOMAIN}`), `ACME_EMAIL`, `MAIL_FROM_ADDRESS`, `LEGAL_SUPPORT_EMAIL`,
  `LEGAL_CONTACT_EMAIL`, `OPS_ALERT_EMAIL` (section 4). Docker Compose (v2+, `--env-file` and
  `env_file:`) and Laravel's dotenv both expand `${VAR}` from earlier lines of the same file; keep
  those lines unquoted or in double quotes (single quotes switch expansion off). Because of that
  expansion a **secret containing `$`** must be wrapped in single quotes. Check the result with
  `docker compose -f docker-compose.prod.yml --env-file .env.prod config | grep -E 'DOMAIN|_URL|EMAIL|ADDRESS'`.
- [ ] `APP_KEY` — generate after the first build: `docker compose -f docker-compose.prod.yml --env-file .env.prod run --rm --no-deps --entrypoint php app artisan key:generate --show`
- [ ] `APP_ENV=production`, `APP_DEBUG=false` (the containers refuse to start with `APP_DEBUG=true`)
- [ ] `DB_PASSWORD`, `DB_ROOT_PASSWORD`, `REDIS_PASSWORD` — `openssl rand -base64 32` each
- [ ] Mail (SMTP provider) — needed for every app email (password reset, account deletion, web checkout, alerts); `MAIL_FROM_ADDRESS=no-reply@${CENTRAL_DOMAIN}` (SPF/DKIM/DMARC: section 4 "Email DNS"). After the first deploy, look at the template once: on a staging copy run `php artisan mail:preview you@example.com` (refused in production; README "Emails")
- [ ] `LEGAL_SUPPORT_EMAIL` / `LEGAL_CONTACT_EMAIL` (`support@${CENTRAL_DOMAIN}`, shown on the website, the legal pages and the footer of every email)
- [ ] `LEGAL_*` company details; `LEGAL_DRAFT=true` until the lawyer review is done
- [ ] `SENTRY_LARAVEL_DSN` (section 10)
- [ ] `HEALTH_DEEP_TOKEN` — `openssl rand -hex 32`; the uptime monitor's deep health check sends it (section 8). `OPS_ALERT_EMAIL` (default support@), `OPS_ALERT_WEBHOOK_URL` optional
- [ ] Google / Facebook / Apple sign-in keys — README "Google and Facebook sign-in — setup" and "Sign in with Apple — setup"
- [ ] `REVENUECAT_WEBHOOK_SECRET`, `REVENUECAT_API_KEY`, `EXPO_ACCESS_TOKEN` — README "Subscriptions, rewarded ads and push — setup". `REVENUECAT_ENTITLEMENT_FAMILY|BIG_CLAN|CLASSROOM` keep their defaults (`family`, `big_clan`, `classroom`)
- [ ] `ADMOB_PUBLISHER_ID` (`pub-…`) — served in `https://${CENTRAL_DOMAIN}/app-ads.txt` for AdMob app verification
- [ ] Paddle (optional at launch; empty = "coming soon"): `PADDLE_ENVIRONMENT=production`, `PADDLE_API_KEY`, `PADDLE_WEBHOOK_SECRET`, the 9 `PADDLE_PRICE_{FAMILY|BIG_CLAN|CLASSROOM}_{MONTHLY|SEMIANNUAL|ANNUAL}`, `PADDLE_HOSTED_CHECKOUT_URL` or `PADDLE_CLIENT_TOKEN`; `WEB_CHECKOUT_LINK_STOREFRONTS` stays empty — README "Web checkout (Paddle) — setup"
- [ ] `ANTHROPIC_API_KEY` — README "AI batch generator" (optional in production)
- [ ] `BACKUP_PASSPHRASE` + Storage Box `RCLONE_CONFIG_STORAGEBOX_*` (section 9). **Keep a copy of `BACKUP_PASSPHRASE` and `APP_KEY` in your password manager**: without them backups and encrypted columns (Apple tokens, **family chat messages**) cannot be restored.
  `APP_KEY` must be backed up **separately from the database backups** (never inside them): the chat is
  encrypted at rest so a leaked dump is unreadable without the key. Never rotate `APP_KEY` without
  putting the old key in `APP_PREVIOUS_KEYS`, or every stored chat message becomes undecryptable.

## 6. First deploy (server)

```sh
cd /srv/brainy-clan
C="docker compose -f docker-compose.prod.yml --env-file .env.prod"
$C build                                   # app, web (Caddy) and backup images
$C up -d mysql redis                       # databases first
$C run --rm app php artisan migrate --force
$C run --rm app php artisan db:seed --force --class=PolicySeeder
$C run --rm app php artisan db:seed --force --class=CategorySeeder
$C run --rm app php artisan db:seed --force --class=LessonCategorySeeder   # Watch & Learn categories (after CategorySeeder)
$C run --rm app php artisan db:seed --force --class=ChallengeTypeSeeder
$C run --rm app php artisan db:seed --force --class=ContentSeeder
$C run --rm app php artisan db:seed --force --class=WordPuzzleSeeder
$C up -d                                   # caddy, app, horizon, scheduler, backup
$C ps                                      # every service "healthy" / "running"
```

Never run `DatabaseSeeder` or the demo seeders in production (demo users with known passwords).

**Admin user** (Filament at `https://api.brainyclan.com/admin`):

```sh
$C exec app php artisan tinker --execute '$u = new App\Modules\Identity\Models\User(["display_name" => "Moe", "email" => "you@example.com", "locale" => "en"]); $u->password = "a-long-unique-password"; $u->save();'
$C exec app php artisan staff:role you@example.com admin   # staff roles: admin | support | none
```

**Checks:**

```sh
curl -s https://api.brainyclan.com/api/v1/health      # {"data":{"status":"ok",...}}
curl -sI https://brainyclan.com/                      # 200, the landing page
curl -sI https://www.brainyclan.com/                  # 301 → https://brainyclan.com/
curl -sI https://api.brainyclan.com/privacy           # 301 → https://brainyclan.com/privacy
curl -sI https://brainyclan.com/privacy               # 200, strict security headers
$C exec horizon php artisan horizon:status              # "Horizon is running."
$C exec app php artisan schedule:list                   # goals, reminders, reconciliation
$C logs --tail=50 caddy app horizon scheduler backup
```

Then point the webhooks at the server: RevenueCat → `https://api.brainyclan.com/api/v1/webhooks/revenuecat`,
AdMob SSV → `https://api.brainyclan.com/api/v1/webhooks/admob-ssv`. Store listing URLs (website,
support, privacy policy, Google Play "account deletion URL"): section 4 "Website and hosts" —
all on `https://brainyclan.com`.

## 7. Updates and rollbacks (server)

```sh
cd /srv/brainy-clan && C="docker compose -f docker-compose.prod.yml --env-file .env.prod"
git fetch && git log --oneline HEAD..origin/main     # what is coming
docker tag brainy-clan-app:latest brainy-clan-app:previous && docker tag brainy-clan-web:latest brainy-clan-web:previous
git pull
$C build
$C run --rm app php artisan migrate --force          # backward-compatible migrations only
$C up -d                                             # recreates app, horizon, scheduler, caddy
$C exec horizon php artisan horizon:terminate        # (up -d already restarts it; this is a safety net)
```

Downtime is a few seconds while php-fpm is recreated. **Rollback**: `git checkout <previous commit>`,
then `APP_IMAGE_TAG=previous $C up -d` (images tagged above). A migration is only rolled back with
`php artisan migrate:rollback --step=1` if it has a safe `down()`; otherwise restore the backup taken
before the deploy (`$C run --rm backup backup.sh` right before risky migrations).

**Caches (nothing to do by hand).** Every container start runs `php artisan optimize`
(`docker/prod/entrypoint.sh`): config, events, routes, views, plus Filament components and Blade
icons (`filament:optimize`, `icons:cache`, registered by the packages). OPcache is on with
`validate_timestamps=0` (`docker/prod/php.ini`); a deploy starts new containers, so OPcache starts
empty. Composer's autoloader is optimized in the image. Reference data (age bands, settings,
categories, challenge types, content availability) is cached in Redis and invalidated by every
Eloquent write and after each `migrate`; if you ever change those tables with raw SQL, run
`$C exec app php artisan reference-cache:flush` (it leaves throttles and other cache entries alone).

## 8. Monitoring

- **Errors:** Sentry (section 10). Personal data is scrubbed before sending (`SentryScrubber`).
- **Uptime (deep check):** an external monitor every 5 minutes on
  `https://api.brainyclan.com/api/v1/health/deep` with the request header
  `X-Health-Token: <HEALTH_DEEP_TOKEN>`. The monitor must support custom request headers: in
  UptimeRobot that is a paid feature (*Custom HTTP Headers*); check your plan or use another
  monitor whose plan includes request headers (e.g. Better Stack — verify on its current free
  plan). A free plan without headers can still watch the shallow `/api/v1/health`. Alert when the status is not 200: 503 means MySQL, Redis, the scheduler
  (heartbeat older than 3 minutes) or Horizon failed — the JSON body says which check
  (docs/API.md "Health"). Set `HEALTH_DEEP_TOKEN` in `.env.prod` first (`openssl rand -hex 32`),
  then `$C up -d`; without it the URL answers 404. Alert contacts: Moe (email + SMS) and the
  monitoring mailbox. Add a second, plain monitor on `https://brainyclan.com/` (website). The shallow
  `/api/v1/health` stays for the app; it only proves PHP answers.
- **Alert mail:** Horizon "long wait" notifications (thresholds `waits` in `config/horizon.php`:
  60 s `default`, 900 s `ai`; at most one per queue every 5 minutes) and failed-job alerts (one per
  job class per 15 minutes, job class and exception class only) go to `OPS_ALERT_EMAIL` (default
  `support@brainyclan.com`, needs working SMTP). Optional `OPS_ALERT_WEBHOOK_URL` (a Slack incoming
  webhook or anything accepting `{"text": "..."}`) receives the same alerts.
- **Scheduler heartbeat:** `ops:heartbeat` runs every minute (the deep check reads it);
  `horizon:snapshot` every 5 minutes fills the Horizon metrics graphs. `$C exec app php artisan schedule:list`.
- **Queues:** Horizon dashboard `https://api.brainyclan.com/horizon` (staff role `admin` only).
- **Server:** Hetzner console graphs (CPU, disk, network); `docker stats`; disk alert if `/` > 80 %.
- **Certificates:** renewed by Caddy automatically; Let's Encrypt mails `ACME_EMAIL` if something fails.

## 9. Backups and restore

The `backup` container runs `backup.sh` every night at 03:30 UTC (`BACKUP_CRON`):
`mariadb-dump --single-transaction` (consistent, no locks) → gzip → **AES-256 encryption** with
`BACKUP_PASSPHRASE` (openssl, PBKDF2) → upload with **rclone** to the off-site remote → delete
local and remote copies older than **14 days** (`BACKUP_RETENTION_DAYS`).

**Hetzner Storage Box (server):** order a BX11 (1 TB) in the Hetzner Robot console, enable SSH/SFTP
access, create a sub-account for backups, and put host/user into `RCLONE_CONFIG_STORAGEBOX_*`. The
password must be stored obscured: `$C run --rm backup rclone obscure 'the-password'` → paste the
output as `RCLONE_CONFIG_STORAGEBOX_PASS`. Check: `$C run --rm backup rclone lsd storagebox:`, then
`$C run --rm backup rclone mkdir storagebox:brainy-clan-backups`. (Any S3-compatible bucket works
too: set `RCLONE_CONFIG_<NAME>_TYPE=s3` and its keys.)

**Run a backup now:** `$C run --rm backup backup.sh`.

**Restore drill (do it once after setup, then every 3 months):**

```sh
$C run --rm backup rclone ls storagebox:brainy-clan-backups          # pick a file
$C run --rm backup restore.sh brainy_clan-20261016-033000.sql.gz.enc   # -> scratch DB brainy_clan_restore
$C exec mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "SELECT COUNT(*) FROM brainy_clan_restore.users; SELECT COUNT(*) FROM brainy_clan.users;"'
$C exec mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "DROP DATABASE brainy_clan_restore"'
```

**Real disaster recovery** (new server): sections 1–5, then `$C up -d mysql redis`, then
`$C run --rm backup restore.sh <file> brainy_clan` (replaces the live database — only on purpose),
then `$C up -d`. Users stay signed in (tokens are in the database) as long as `APP_KEY` is the same.

Tested locally (2026-10-16): backup of the dev database (84 KB encrypted) restored into a scratch
database with identical row counts (users, point_entries, content_items); a wrong passphrase fails
with "bad decrypt" and restores nothing.

## 10. Sentry

1. Create a free account at <https://sentry.io> (Developer plan: 5k errors/month), organization
   "Brainy Clan", project platform **Laravel**, data region of your choice.
2. In the project settings → *Security & Privacy*: enable **Data Scrubber** and **Use Default
   Scrubbers**, and turn off "Store client IP addresses".
3. Copy the DSN into `SENTRY_LARAVEL_DSN` in `.env.prod`, then `$C up -d` (containers re-cache config).
4. Test: `$C exec app php artisan sentry:test` → an event appears in Sentry.

What is sent: exception type, message and stack trace with emails, tokens and long random strings
masked; the request URL and method (tokens masked) and non-sensitive headers; the numeric user id
only. Never: request bodies, cookies, `Authorization`, names, nicknames, birth data, IPs.
Traces are sampled at 5 % (`SENTRY_TRACES_SAMPLE_RATE`). With an empty DSN Sentry is off.

## 11. Costs (estimate, October 2026)

> Hetzner raised prices and changed its server line-up in 2026; the table below is out of date.
> Use the researched, dated figures and the scaling stages in `docs/DEPLOYMENT_GUIDE.md`.

| Item | Monthly |
| --- | --- |
| Hetzner CX22 / CPX21 VPS (+ IPv4) | ≈ 6–10 CAD |
| Hetzner server backups (+20 %) | ≈ 1–2 CAD |
| Hetzner Storage Box BX11 (1 TB) | ≈ 6 CAD |
| Domain brainyclan.com (≈ 20 CAD/year) | ≈ 2 CAD |
| SMTP provider (low volume) | 0–15 CAD |
| Sentry Developer, UptimeRobot free, Let's Encrypt | 0 CAD |
| **Total** | **≈ 15–35 CAD** — far below the 200 CAD/month budget |

Scale up later by resizing the server in the Hetzner console (a reboot, same disk/IP).

## 12. Lesson media (Cloudflare R2)

Watch & Learn pictures and narration (docs/API.md "Lessons") are stored in an S3-compatible bucket and
**always read through the CDN**: the API returns `MEDIA_CDN_URL` + path, never a storage URL. Paths are
content-hashed (`lessons/{uuid}/{name}-{hash}.{ext}`) and uploaded with `Cache-Control: public,
max-age=31536000, immutable`, so the CDN may keep every file forever. Production uses **Cloudflare R2**
(no egress fees; pricing: check Cloudflare's R2 page) behind the custom domain `cdn.brainyclan.com`.

1. **Bucket** — Cloudflare dashboard → R2 → Create bucket `brainy-clan-media` (location: automatic, or
   "North America" hint; standard storage class). Keep **public access off** for the `r2.dev` URL.
2. **Custom domain** — bucket → Settings → Custom Domains → Connect `cdn.brainyclan.com` (the zone
   `brainyclan.com` must be on Cloudflare DNS; Cloudflare adds the record and the certificate). This
   makes the bucket readable only through that hostname, with Cloudflare's CDN in front.
3. **Cache rule** — zone `brainyclan.com` → Caching → Cache Rules → "Cache lesson media": hostname equals
   `cdn.brainyclan.com` → Eligible for cache, Edge TTL "use cache-control header if present" (the files
   carry 1 year, immutable), Browser TTL "respect origin". Optional: tiered cache on.
4. **API token** — R2 → Manage API tokens → Create **Account API token** (or user token) with permission
   **Object Read & Write**, applied to **this bucket only**, no expiry or a yearly rotation. Copy the
   Access Key ID and Secret Access Key (shown once) to the password manager.
5. **`.env.prod`** (template `.env.prod.example`): `MEDIA_DISK=media`, `MEDIA_S3_KEY`, `MEDIA_S3_SECRET`,
   `MEDIA_S3_REGION=auto`, `MEDIA_S3_BUCKET=brainy-clan-media`,
   `MEDIA_S3_ENDPOINT=https://<account id>.r2.cloudflarestorage.com`, `MEDIA_S3_USE_PATH_STYLE=true`,
   `MEDIA_CDN_URL=https://cdn.brainyclan.com`. Then `$C up -d` (config is cached on start) and
   `$C restart horizon` (the generator uploads from the `ai` queue).
6. **Check** — in Admin → Lessons upload a picture on a draft lesson, open the picture's URL: `curl -I
   https://cdn.brainyclan.com/lessons/...` shows `cache-control: public, max-age=31536000, immutable`, the
   right `content-type`, and `cf-cache-status: HIT` on the second request.

**CORS:** not needed — the app shows pictures with `<Image>` and plays audio natively, and the web build
uses `<img>`/`<audio>`, none of which need CORS. Only if a web page ever `fetch()`es a file, add a CORS
policy on the bucket (R2 → Settings → CORS: GET from `https://brainyclan.com`).

**Alternative: DigitalOcean Spaces + CDN** — same code: `MEDIA_S3_ENDPOINT=https://<region>.digitaloceanspaces.com`,
`MEDIA_S3_REGION=<region>`, enable the Spaces CDN (optionally on `cdn.brainyclan.com`) and set
`MEDIA_CDN_URL` to it. Files must then be public-read on the CDN; egress beyond the included transfer is billed.

**Backups:** the media is regenerable from the lessons in MySQL only by running the generator again (it costs
API credits), so keep R2's own durability as the backup; do not delete objects by hand (old paths may still
be cached or referenced).

## 13. Shipping content from dev

Quiz questions in `database/seeders/data/**` ship with the code (`ContentSeeder`). Everything made on
the dev machine lives only in its database and its `media` bucket: Watch & Learn lessons (scenes,
questions in both languages, thumbnails, pictures, narration), the lesson cast reference sheets, and
content items made in the admin (AI batch generator, hand-made items, CSV imports). They travel as a
**content bundle** (`app/Modules/Content/Support/ContentBundle.php`):

```text
manifest.json   format + version, created_at, app version, options, counts, sha256 of every file
data/*.json     categories, lesson_categories, cast_members, lessons, lesson_scenes,
                lesson_questions, content_items — stable keys only (slugs, persona, source_ref)
media/...       every referenced file of the media disk, under its own content-hashed path
```

**What goes in.** `--lessons`: lessons in the chosen statuses (default `published,review`) with all
their scenes and questions (every status, both locales, translation groups), all lesson categories,
the cast and every media file they point at. `--questions`: content items **outside lessons** in the
chosen statuses whose `source_ref` does **not** start with `seed:` (AI items `ai:…`, CSV refs, hand-made
items). Neither flag = both. An exported item without a `source_ref` gets a permanent `admin:{uuid}`
ref on dev, so later exports update the same row on production.

**Seed items edited in the admin are deliberately not shipped.** `ContentSeeder` upserts every seed item
by its `seed:…` ref and re-saves it from the seed files (published) on every deploy that runs it, so an
admin edit shipped to production would be silently undone by the next `db:seed` — importing it "after
the seeder" only works until the following deploy. The seed files are the single source of truth for
`seed:` items: the export detects edited seed items (an `updated` entry in the activity log; seeders
write without events) and lists each one as a warning in its output and in `manifest.json`, and the
import repeats those warnings. Before shipping, move every listed change into
`database/seeders/data/**` (a seed item archived on dev: fix or drop it in the seed file; the seeder never deletes, so a row already
on production is archived there by hand in the admin). Content categories the rows use are included and only **created** on the target
when missing (CategorySeeder owns them). Batch and reviewer ids are not shipped.

**1. Export on dev** (the export fails if a referenced media file is missing):

```sh
docker compose exec app php artisan content:export storage/app/content-bundles/2027-01-15.zip
#   options: --lessons | --questions | --status=published,review (draft, review, published, archived)
```

The table shows the counts; the bundle is on the host under `storage/app/content-bundles/` (gitignored).

**2. Copy it to the server** and into the app container's storage volume:

```sh
scp storage/app/content-bundles/2027-01-15.zip deploy@<IPv4>:/srv/brainy-clan/
cd /srv/brainy-clan && C="docker compose -f docker-compose.prod.yml --env-file .env.prod"
$C cp 2027-01-15.zip app:/var/www/html/storage/app/2027-01-15.zip
```

**3. Dry run, then import:**

```sh
$C exec app php artisan content:import storage/app/2027-01-15.zip --dry-run   # checks + exact report, writes nothing
$C exec app php artisan content:import storage/app/2027-01-15.zip
$C exec app php artisan content:import storage/app/2027-01-15.zip             # again: "Nothing to change."
$C exec app rm storage/app/2027-01-15.zip
```

The import refuses the whole bundle (nothing written) on: an unknown manifest format or a newer format
version (deploy the newer code first), a sha256 mismatch, a missing or unlisted file, a row that
references a slug neither the bundle nor production has, a media path not in the bundle, an invalid
item (challenge type validation), or a lesson whose uuid belongs to a production lesson with another
slug. Then it **uploads the media first** (only files production does not have yet, same paths, same
`Cache-Control`/content type), then upserts all rows **in one transaction** by stable keys: lesson
categories by slug (production's `is_active` is kept), cast by persona, lessons by slug, scenes by
lesson + position, questions and admin items by `source_ref` (tags added, never removed). It **never
deletes**: production-only rows stay (scenes or questions of an imported lesson that only production
has are listed as warnings). Lessons keep the **exported status** (a lesson in `review` on dev arrives
in `review`: publish it in Admin → Lessons; a lesson you took back to `review` on dev also goes back to
`review` on production). Reference caches are flushed after the commit.

**Order.** Deploy the code and run `migrate` (§6/§7) first, then the seeders (CategorySeeder and
LessonCategorySeeder before the first import, so the slugs exist; the bundle would create missing
categories anyway), then the import. **R2 first:** the `MEDIA_*` keys of §12 must be set in `.env.prod`
(and the containers restarted) before importing, or the media lands on the wrong disk. Back up the
database before a big import (`$C run --rm backup backup.sh`).

## Local test of the production image

```sh
# Behind a TLS-inspecting antivirus PECL downloads fail; reuse the dev image as the PHP base:
docker build -f docker/prod/Dockerfile --target prod --build-arg PHP_IMAGE=brainy-clan-backend-php -t brainy-clan-app:local .
docker run --rm --network brainy-clan-backend_default -e APP_ENV=production -e APP_KEY=base64:... \
  -e DB_CONNECTION=mysql -e DB_HOST=mysql -e DB_DATABASE=brainy_clan -e DB_USERNAME=brainy -e DB_PASSWORD=secret \
  brainy-clan-app:local php artisan about
cp .env.prod.example .env.prod && docker compose -f docker-compose.prod.yml --env-file .env.prod config -q && rm .env.prod
```
