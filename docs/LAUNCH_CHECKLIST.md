# Brainy Clan — Launch checklist (accounts, keys, stores)

One list for Moe, in the order to do it. Each step says what the account is for, what to create,
the exact values the app expects, and **where each resulting key goes**. Details live in the linked
README / doc sections; this list does not repeat them.

**Markers**

- **[Moe]** only Moe can do it (owns the account, pays, signs, holds the secret).
- **[Lawyer]** needs the lawyer's review or decision.
- **[Claude]** Claude can do it once the account / ID exists (repo files, checks). Claude never sees
  or pastes secret values; secrets go straight from the provider into `.env.prod` or EAS by Moe.

**Where keys go (three places only)**

| Place | What | How |
| --- | --- | --- |
| Backend `.env.prod` | server secrets and ids | on the server, `chmod 600`, template `.env.prod.example`; apply with `$C up -d` ([DEPLOY.md §5](DEPLOY.md#5-code-and-configuration-server)) |
| Frontend EAS environment variables | app keys and ids (`EXPO_PUBLIC_*`, `ADMOB_*_APP_ID`, `SENTRY_*`) | expo.dev → project → Environment variables, per environment `development` / `preview` / `production` ([app handbook §4](../../Brainy-Clan-Frontend/docs/OPERATIONS_HANDBOOK.md#4-environment-variables-per-profile)) |
| Frontend repo files | non-secret ids | `eas.json` (`submit.production.ios`), `app.json` (`extra.eas.projectId`, `android.googleServicesFile`) |

`$C` below = `docker compose -f docker-compose.prod.yml --env-file .env.prod` on the server.

Prices are the ones the docs state (checked October 2026). Verify each price before you pay.

---

## Phase 0 — Company, legal details, domain, email, password manager

- [ ] **[Moe]** Set up a password manager first. Every secret, `.p8` key, recovery code and the
      review account password goes there, never in docs or chat
      ([DEPLOYMENT_GUIDE §3.3](DEPLOYMENT_GUIDE.md#33-secrets)).
- [ ] **[Moe]** Decide the legal seller: company or personal. An Apple **organisation** account needs
      a **D-U-N-S number** (the seller name shows on the store). Apply for D-U-N-S now; it can take
      days.
- [ ] **[Moe]** Collect the company details for the legal pages. They go into backend `.env.prod`:
      `LEGAL_COMPANY_NAME`, `LEGAL_POSTAL_ADDRESS`, `LEGAL_PRIVACY_OFFICER`
      ([README "Legal, consent and privacy"](../README.md#legal-consent-and-privacy-b9)).
- [ ] **[Moe]** Own the domain `brainyclan.com` at a registrar (≈ CA$20–25/year). Keep DNS on the
      registrar, or on Cloudflare **DNS-only (grey cloud)** — never proxied at launch
      ([DEPLOYMENT_GUIDE §2.2](DEPLOYMENT_GUIDE.md#22-stage-0--launch-up-to--2000-families)).
- [ ] **[Moe]** Create the **receiving** mailbox `support@brainyclan.com` (e.g. Google Workspace,
      Fastmail, Zoho, or registrar forwarding; ≈ $0–8/user/month). Add its MX + SPF records
      ([DEPLOY.md §4 "Email DNS"](DEPLOY.md#email-dns)). Send a test mail to it.
- [ ] **[Moe]** Decide the **server region**: US-East Ashburn (faster for North America) or EU
      Nuremberg/Falkenstein (cheaper) ([DEPLOYMENT_GUIDE §2.1](DEPLOYMENT_GUIDE.md#21-region-data-location-and-latency)).
      The privacy policy must name the location (Phase 10).

## Phase 1 — Server (Hetzner), DNS, SMTP, Sentry, monitoring

Detailed steps: [docs/DEPLOY.md](DEPLOY.md) §1–10, in order.

**Hetzner (hosting the API, admin and website)**

- [ ] **[Moe]** Hetzner Cloud account, project "Brainy Clan", SSH key
      ([DEPLOY.md §1](DEPLOY.md#1-hetzner-account-and-server-server)).
- [ ] **[Moe]** Create the server: Ubuntu 24.04, **8 GB RAM** recommended
      ([DEPLOYMENT_GUIDE §2.2](DEPLOYMENT_GUIDE.md#22-stage-0--launch-up-to--2000-families):
      CCX13 Ashburn €43.49/month, or CX33 / CAX21 EU €8.49–10.49/month), Backups on (+20 %), IPv6 on.
      Note the IPv4 and IPv6.
- [ ] **[Moe]** Hetzner Firewall (TCP 22, 80, 443, UDP 443), then base system + Docker
      ([DEPLOY.md §2–3](DEPLOY.md#2-firewall-and-base-system-server)).
- [ ] **[Moe]** Order a **Storage Box BX11** (≈ €3.20/month) in Hetzner Robot for off-site backups;
      SSH/SFTP on, a backup sub-account. Host/user → `RCLONE_CONFIG_STORAGEBOX_*`, obscured password →
      `RCLONE_CONFIG_STORAGEBOX_PASS` ([DEPLOY.md §9](DEPLOY.md#9-backups-and-restore)).

**DNS**

- [ ] **[Moe]** A + AAAA records for `@`, `www`, `api` → the server, TTL 300
      ([DEPLOY.md §4](DEPLOY.md#4-dns-hosts-and-email-server)). Check with `nslookup`.

**SMTP provider (sending `no-reply@brainyclan.com`)**

- [ ] **[Moe]** Pick a provider (e.g. Postmark $15/month for 10k mails, or Amazon SES ≈ $0.16 per
      1,000; [DEPLOYMENT_GUIDE §5](DEPLOYMENT_GUIDE.md#5-cost-summary-at-launch-prices-checked-october-2026--verify)).
      Add the domain, then DNS: **one** merged SPF, DKIM for both providers, DMARC `p=none`,
      Return-Path CNAME if asked ([DEPLOY.md "Email DNS"](DEPLOY.md#email-dns)).
- [ ] **[Moe]** SMTP credentials → `.env.prod` `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`,
      `MAIL_PASSWORD` (`MAIL_FROM_ADDRESS` is derived from `CENTRAL_DOMAIN`).

**First deploy**

- [ ] **[Moe]** Clone, `cp .env.prod.example .env.prod`, fill every `CHANGE_ME`: `CENTRAL_DOMAIN=brainyclan.com`,
      `APP_KEY`, DB/Redis passwords, `BACKUP_PASSPHRASE`, `HEALTH_DEEP_TOKEN` (`openssl rand -hex 32`),
      `LEGAL_DRAFT=true` for now ([DEPLOY.md §5](DEPLOY.md#5-code-and-configuration-server)).
      Copy `APP_KEY` and `BACKUP_PASSPHRASE` to the password manager, **separately** from backups.
- [ ] **[Moe]** First deploy with the production seeders only (never `DatabaseSeeder` or demo
      seeders), then create your admin user and `staff:role … admin`
      ([DEPLOY.md §6](DEPLOY.md#6-first-deploy-server)).
- [ ] **[Claude]** Run the §6 checks with you: `/api/v1/health` 200, website 200, `www` 301,
      `api…/privacy` 301, Horizon running, `schedule:list`.
- [ ] **[Moe]** First backup + restore drill ([DEPLOY.md §9](DEPLOY.md#9-backups-and-restore)).

**Sentry (error monitoring; free Developer plan, 5k errors/month)**

- [ ] **[Moe]** Sentry account, organisation "Brainy Clan". Two projects: **Laravel** (backend) and
      **React Native** `brainy-clan-app` (app). Backend project: Data Scrubber + Default Scrubbers on,
      "Store client IP addresses" off ([DEPLOY.md §10](DEPLOY.md#10-sentry)).
- [ ] **[Moe]** Backend DSN → `.env.prod` `SENTRY_LARAVEL_DSN`; then `$C exec app php artisan sentry:test`.
- [ ] **[Moe]** App DSN → EAS `EXPO_PUBLIC_SENTRY_DSN` (preview, production). EAS plain vars
      `SENTRY_ORG`, `SENTRY_PROJECT` (preview, production; **unset** for development). Organisation
      auth token → EAS **secret** `SENTRY_AUTH_TOKEN` (`--visibility secret`)
      ([app README "Error monitoring — Sentry setup"](../../Brainy-Clan-Frontend/README.md#error-monitoring--sentry-setup)).

**Uptime monitor**

- [ ] **[Moe]** A monitor that supports a custom request header (Better Stack free — verify; or
      UptimeRobot paid) on `https://api.brainyclan.com/api/v1/health/deep` with header
      `X-Health-Token: <HEALTH_DEEP_TOKEN>`, every 5 min; plus a plain monitor on
      `https://brainyclan.com/`. Alerts to Moe by email + SMS ([DEPLOY.md §8](DEPLOY.md#8-monitoring)).
- [ ] **[Moe]** Optional: Slack incoming webhook → `.env.prod` `OPS_ALERT_WEBHOOK_URL`.
      `OPS_ALERT_EMAIL` defaults to `support@brainyclan.com`.

## Phase 2 — Apple Developer + App Store Connect

- [ ] **[Moe]** Enrol in the **Apple Developer Program** (99 USD/year; organisation needs D-U-N-S).
      Note the **Team ID** (10 characters, Membership page)
      ([README "Sign in with Apple — setup"](../README.md#sign-in-with-apple--setup)).
- [ ] **[Moe]** App ID, explicit bundle ID **`app.brainyclan`**, capability **Sign in with Apple**
      (EAS also syncs it from `ios.usesAppleSignIn`). Push and In-App Purchase come with EAS / by default.
- [ ] **[Moe]** App Store Connect → new app: bundle `app.brainyclan`, SKU **`brainyclan-ios`**,
      primary language English (Canada or U.S.), add French
      ([STORE.md §10](../../Brainy-Clan-Frontend/docs/STORE.md#10-release-checklist-for-moe)).
- [ ] **[Claude]** Put the app's **Apple ID** (`ascAppId`) and **Team ID** (`appleTeamId`) into
      `eas.json` → `submit.production.ios` (replace both `REPLACE_WITH_…`).
- [ ] **[Moe]** Sign the **Paid Apps agreement**, tax and banking (products never load without it).
      Apply for the **Apple Small Business Program** (15 % commission).
- [ ] **[Moe]** Subscriptions: **one** subscription group "Brainy Clan plans" with these **9**
      auto-renewable products. Group levels: 1 = the three `classroom` products, 2 = `big_clan`,
      3 = `family`. 7-day free trial (Introductory Offer → Free) on every 6-month and annual product.
      Add display names and the review screenshot
      ([app README "Plan purchases — RevenueCat setup"](../../Brainy-Clan-Frontend/README.md#plan-purchases--revenuecat-setup),
      [STORE.md §11](../../Brainy-Clan-Frontend/docs/STORE.md#11-subscriptions-plans-products-and-offerings-b12-2026-11-20)).

      | Tier | Monthly | 6 months (7-day trial) | Annual (7-day trial) | USD mo / 6 mo / yr | CAD mo / 6 mo / yr |
      | --- | --- | --- | --- | --- | --- |
      | Family (6 members) | `brainyclan_family_monthly` | `brainyclan_family_6months` | `brainyclan_family_annual` | 6.99 / 29.99 / 49.99 | 8.99 / 39.99 / 64.99 |
      | Big Clan (12) | `brainyclan_big_clan_monthly` | `brainyclan_big_clan_6months` | `brainyclan_big_clan_annual` | 9.99 / 39.99 / 69.99 | 12.99 / 52.99 / 89.99 |
      | Classroom (37) | `brainyclan_classroom_monthly` | `brainyclan_classroom_6months` | `brainyclan_classroom_annual` | 14.99 / 69.99 / 119.99 | 19.99 / 89.99 / 159.99 |

- [ ] **[Moe]** Optional: the founding-families offer (50 % off the first year) as a paid
      introductory offer, and **Offer Codes** for affiliates (map each code in Admin → Billing →
      Affiliate codes) ([README "Affiliate program"](../README.md#affiliate-program--admin-guide)).
- [ ] **[Moe]** Users and Access → Integrations → **In-App Purchase key** (for RevenueCat, Phase 6).
      Keep the `.p8` in the password manager.
- [ ] **[Moe]** Users and Access → **Sandbox** → add a sandbox tester (for purchase tests).

## Phase 3 — Google Play Console

- [ ] **[Moe]** Play Console account (US$25 once). A **new personal account** must run a closed
      test with **≥ 12 testers for 14 days** before production: start it **at least 3 weeks** before
      launch ([DEPLOYMENT_GUIDE §4.2, §4.6](DEPLOYMENT_GUIDE.md#42-android-google-play)).
- [ ] **[Moe]** Create the app: default language en-US or en-CA, add fr-CA/fr-FR, **App**, **free**.
      Package **`app.brainyclan`**.
- [ ] **[Moe]** Google Cloud service account with Play access, JSON key. It is used twice: by EAS
      submit (upload in `eas credentials` → Android → Google Service Account) and by RevenueCat
      (Phase 6). Never in git.
- [ ] **[Moe]** Settings → **License testing** → add your Google account (purchase tests).
- [ ] **[Moe]** Subscriptions (Monetize → Subscriptions) — only possible **after a build is on a
      testing track** (Phase 4). Create the same **9 product ids** as the App Store table above, each
      with its base plan (monthly / 6 months / yearly). Free trials are **offers** on the 6-month and
      annual base plans (eligibility "New customer acquisition", phase "Free trial", 7 days).
      RevenueCat then lists them as `brainyclan_family_monthly:<base plan id>`; the app and the server
      ignore the `:<base plan>` part (backend README "RevenueCat" step 2).
- [ ] **[Moe]** Optional: **Promo codes** for affiliates (map them in Admin → Billing → Affiliate codes).

## Phase 4 — Expo / EAS (builds, push, OTA)

- [ ] **[Moe]** Expo account. Free plan: 15 iOS + 15 Android builds/month, 1,000 OTA monthly active
      users; Starter $19/month above that ([DEPLOYMENT_GUIDE §5](DEPLOYMENT_GUIDE.md#5-cost-summary-at-launch-prices-checked-october-2026--verify)).
- [ ] **[Moe]** In the frontend repo: `npx eas-cli@latest login`, then `npx eas-cli@latest init`.
      It writes `extra.eas.projectId` into `app.json` (turns on push and OTA updates).
- [ ] **[Claude]** Commit-ready check of the `app.json` change and `eas.json`; if EAS asks, run
      `npx eas-cli@latest build:version:set` once.
- [ ] **[Moe]** iOS push: `npx eas-cli@latest credentials` → iOS → Push Notifications → let EAS create
      the **APNs key** ([app README "Push notifications — setup"](../../Brainy-Clan-Frontend/README.md#push-notifications--setup)).
- [ ] **[Moe]** Android push: Firebase project, Android app `app.brainyclan`. Service account JSON →
      `eas credentials` → Android → FCM V1. Download **`google-services.json`**.
- [ ] **[Claude]** Add `google-services.json` and `android.googleServicesFile` to `app.json` (native
      change, needs a new build; the file holds no secrets).
- [ ] **[Moe]** Register your iPhone/iPad: `npx eas-cli@latest device:create`. First development
      build per platform: `npx eas-cli@latest build --profile development --platform ios|android`.
- [ ] **[Moe]** Get the Android **SHA-1** of each signing key (`eas credentials -p android`; later the
      Play **app signing key** SHA-1 from Play Console → App integrity). Needed in Phase 5.
- [ ] **[Moe]** Upload the **first production AAB by hand** in Play Console (Internal testing →
      Create release); enrol in Play App Signing; back up the upload keystore via `eas credentials`.
- [ ] **[Moe]** Optional: Expo "Enhanced push security" → access token → `.env.prod` `EXPO_ACCESS_TOKEN`.

## Phase 5 — Sign-in providers: Google, Meta (Facebook), Sign in with Apple

Console steps: [app README "Google and Facebook sign-in setup"](../../Brainy-Clan-Frontend/README.md#google-and-facebook-sign-in-setup);
which ID goes where: [backend README Step 2](../README.md#google-and-facebook-sign-in--setup).

**Google Cloud (Google sign-in; no Google secret is ever needed)**

- [ ] **[Moe]** Project "Brainy Clan" → Google Auth Platform: External, scopes `openid`, `email`,
      `profile`, branding (logo, home page `https://brainyclan.com`, privacy URL
      `https://brainyclan.com/privacy`, authorized domain). Add test users while in Testing.
- [ ] **[Moe]** OAuth client **Web application** "Brainy Clan web". Client ID → EAS
      `EXPO_PUBLIC_GOOGLE_WEB_CLIENT_ID` (all 3 environments) **and** `.env.prod` `GOOGLE_CLIENT_ID_WEB`.
- [ ] **[Moe]** OAuth client **Android**, package `app.brainyclan` + SHA-1, **one per signing key**
      (EAS dev keystore, Play app signing key). No env var.
- [ ] **[Moe]** OAuth client **iOS**, bundle `app.brainyclan`. Client ID → EAS
      `EXPO_PUBLIC_GOOGLE_IOS_CLIENT_ID` **and** `.env.prod` `GOOGLE_CLIENT_ID_IOS`. New build after.
- [ ] **[Moe]** When ready for everyone: **Publish app** on the consent screen.

**Meta for Developers (Facebook Login)**

- [ ] **[Moe]** App "Brainy Clan", use case "Authenticate and request data from users with Facebook
      Login", permissions `public_profile` + `email` (no App Review).
- [ ] **[Moe]** Platforms: Android (package `app.brainyclan`, class `app.brainyclan.MainActivity`,
      key hash = Base64 of each SHA-1), iOS (bundle `app.brainyclan`). Valid OAuth Redirect URI
      **`fb<APP_ID>://authorize`**. Client OAuth, Web OAuth, Enforce HTTPS, Strict Mode: Yes.
- [ ] **[Moe]** App ID → EAS `EXPO_PUBLIC_FACEBOOK_APP_ID` **and** `.env.prod` `FACEBOOK_CLIENT_ID`.
      App secret → `.env.prod` `FACEBOOK_CLIENT_SECRET` only (**never** in the app). New build after.
- [ ] **[Moe]** To go **Live**: privacy policy URL `https://brainyclan.com/privacy`, user data
      deletion URL `https://brainyclan.com/account/delete` (the public account deletion page),
      category, icon. Then switch the app to Live.

**Sign in with Apple (required on iOS because Google/Facebook are offered)**

- [ ] **[Moe]** Keys → **+** → "Brainy Clan SIWA", Sign in with Apple, App ID from Phase 2 →
      download the `.p8` **once**, note the **Key ID**
      ([README Step 4](../README.md#sign-in-with-apple--setup)).
- [ ] **[Moe]** `.env.prod`: `APPLE_CLIENT_IDS=app.brainyclan`, `APPLE_TEAM_ID`, `APPLE_KEY_ID`,
      `APPLE_PRIVATE_KEY` (the `.p8` contents, one line with `\n`). Without the key values sign-in
      works but Apple tokens are not revoked on account deletion. No app env var needed.
- [ ] Web Apple sign-in (Services ID) is not built — skip it.

## Phase 6 — RevenueCat (store subscriptions → server tier)

Free up to $2,500 monthly tracked revenue, then 1 %. Details:
[backend README "RevenueCat"](../README.md#revenuecat-plan-subscriptions-family-big-clan-classroom),
[app README "Plan purchases"](../../Brainy-Clan-Frontend/README.md#plan-purchases--revenuecat-setup).

- [ ] **[Moe]** Project "Brainy Clan". Add the **App Store app** (bundle `app.brainyclan` + the
      In-App Purchase key) and the **Play Store app** (package `app.brainyclan` + the service
      account JSON). Follow RevenueCat's wizard.
- [ ] **[Moe]** Product catalog → Products → **Import** the 9 products from both stores.
- [ ] **[Moe]** **Entitlements**, identifiers exactly `family`, `big_clan`, `classroom`. Attach each
      tier's 3 products (iOS + Android) to its own entitlement only.
- [ ] **[Moe]** **Offerings**, identifiers `family` (mark **Current**), `big_clan`, `classroom`. Each
      has packages **Monthly** (`$rc_monthly`), **Six month** (`$rc_six_month`), **Annual**
      (`$rc_annual`) with that tier's iOS and Android products.
- [ ] **[Moe]** Webhook (Project settings → Integrations → Webhooks): URL
      **`https://api.brainyclan.com/api/v1/webhooks/revenuecat`**, Authorization header
      `Bearer <secret>` (generate with `openssl rand -hex 32`), environment: sandbox and production.
      Same secret → `.env.prod` `REVENUECAT_WEBHOOK_SECRET`. **Send test event** → 200 `ignored`,
      visible in Admin → Billing → Webhook events.
- [ ] **[Moe]** Secret API key (v1, read) → `.env.prod` `REVENUECAT_API_KEY` (server only).
- [ ] Entitlement env vars: the defaults are already `family` / `big_clan` / `classroom`
      (`REVENUECAT_ENTITLEMENT_FAMILY|BIG_CLAN|CLASSROOM`); leave them unset unless you renamed one.
- [ ] **[Moe]** Public SDK keys → EAS `EXPO_PUBLIC_REVENUECAT_IOS_KEY` (`appl_…`) and
      `EXPO_PUBLIC_REVENUECAT_ANDROID_KEY` (`goog_…`), all 3 environments.

## Phase 7 — AdMob (rewarded ads for free-tier teens/adults; never children)

Details: [app README "Rewarded ads — AdMob setup"](../../Brainy-Clan-Frontend/README.md#rewarded-ads--admob-setup),
[backend README "AdMob"](../README.md#admob-rewarded-ads-free-tier-second-chance).

- [ ] **[Moe]** AdMob account. Add the iOS and Android apps (unpublished for now; link them once
      they are in the stores). App IDs (`ca-app-pub-…~…`) → EAS `ADMOB_IOS_APP_ID`,
      `ADMOB_ANDROID_APP_ID` (build-time: new build after).
- [ ] **[Moe]** One **Rewarded** ad unit per app (reward e.g. "Second chance", 1). Unit IDs → EAS
      `EXPO_PUBLIC_ADMOB_REWARDED_IOS`, `EXPO_PUBLIC_ADMOB_REWARDED_ANDROID` (preview, production).
- [ ] **[Moe]** Each unit → Server-side verification → callback
      **`https://api.brainyclan.com/api/v1/webhooks/admob-ssv`** → **Verify URL** (200 `ignored`).
      No secret.
- [ ] **[Moe]** Publisher id (`pub-…`, Settings → Account information) → `.env.prod`
      `ADMOB_PUBLISHER_ID`. The site then serves `https://brainyclan.com/app-ads.txt`.
- [ ] **[Moe]** Privacy & messaging → **European regulations** message: both apps, English + French,
      privacy URL `https://brainyclan.com/privacy`, Google's default partners → **Publish**. Do not
      create the IDFA/ATT message.
- [ ] **[Moe] [Lawyer]** Optional **US state regulations** message — decide with the lawyer.
- [ ] **[Moe]** Blocking controls: block every sensitive category you can; max ad content rating
      **G** for both apps; account-level child-directed tag **off**; mediation **off**.
- [ ] **[Moe]** Settings → **Test devices**: add your phones (never click your own live ads).

## Phase 8 — Paddle (web checkout; optional at launch)

Empty Paddle keys = the website shows "coming soon". Fee ≈ 5 % + 50¢ per transaction. Paddle's
**live** account needs the website, pricing, terms with refund policy, privacy and support email
**live and lawyer-reviewed** (`LEGAL_DRAFT=false`), so the live part comes after Phase 10 (lawyer).
Details: [README "Web checkout (Paddle) — setup"](../README.md#web-checkout-paddle--setup).

**Sandbox (now)**

- [ ] **[Moe]** Sandbox account at `sandbox-vendors.paddle.com`.
- [ ] **[Moe]** Catalog → 3 products (tax category *Standard digital goods*), 3 recurring prices
      each, with CAD overrides; 7-day trial on 6-month and yearly. Same prices as the stores table.
      Each `pri_…` id → `.env.prod`:

      | Product | Monthly | Every 6 months | Yearly |
      | --- | --- | --- | --- |
      | "Brainy Clan Family plan" | `PADDLE_PRICE_FAMILY_MONTHLY` | `PADDLE_PRICE_FAMILY_SEMIANNUAL` | `PADDLE_PRICE_FAMILY_ANNUAL` |
      | "Brainy Clan Big Clan plan" | `PADDLE_PRICE_BIG_CLAN_MONTHLY` | `PADDLE_PRICE_BIG_CLAN_SEMIANNUAL` | `PADDLE_PRICE_BIG_CLAN_ANNUAL` |
      | "Brainy Clan Classroom plan" | `PADDLE_PRICE_CLASSROOM_MONTHLY` | `PADDLE_PRICE_CLASSROOM_SEMIANNUAL` | `PADDLE_PRICE_CLASSROOM_ANNUAL` |

- [ ] **[Moe]** Optional: Discount "Founding families" 50 % for 12 periods (`dsc_…` → an affiliate code).
- [ ] **[Moe]** API key (transactions write, customers read/write + portal sessions, subscriptions
      read) → `PADDLE_API_KEY`. `PADDLE_ENVIRONMENT=sandbox`.
- [ ] **[Moe]** Hosted checkout "Web", return URL `https://brainyclan.com/subscribe/thanks` → link →
      `PADDLE_HOSTED_CHECKOUT_URL`. Or: default payment link `https://brainyclan.com/subscribe/pay`
      + client-side token → `PADDLE_CLIENT_TOKEN`. Turn on **PayPal** in Payment methods.
- [ ] **[Moe]** Notifications → new destination **`https://api.brainyclan.com/api/v1/webhooks/paddle`**,
      the 10 events listed in the README → secret → `PADDLE_WEBHOOK_SECRET`.
- [ ] **[Claude]** Walk the sandbox test with you (README Step 3: test card, webhook events
      `applied`, refund, cancel).
- [ ] Keep `WEB_CHECKOUT_LINK_STOREFRONTS` **empty** (no in-app web link) until the store rules are
      re-checked (see Open decisions).

**Live (after Phase 10)** — the README [Go-live checklist](../README.md#go-live-checklist):

- [ ] **[Moe]** Live account: business details, payout bank, identity checks, domain review of
      `brainyclan.com`.
- [ ] **[Moe]** Recreate products/prices/discount on live (sandbox ids don't carry over), live API key,
      webhook + secret, `PADDLE_ENVIRONMENT=production`.
- [ ] **[Moe]** One real purchase + refund with your own card. `GET /api/v1/pricing` shows
      `available: true` for each tier you sell on the web.

## Phase 9 — Anthropic API key (content generator; optional in production)

- [ ] **[Moe]** API key at `platform.claude.com` (Settings → API keys). **Set a monthly spend limit.**
      Key → `.env.prod` `ANTHROPIC_API_KEY` (optional `CONTENT_AI_*`). Cost ≈ US$0.10–0.20 per
      50-item batch ([README "AI batch generator"](../README.md#ai-batch-generator-filament--content--ai-batch-generator)).
- [ ] **[Moe]** Generate batches for thin categories in Admin → Content → AI batch generator; read and
      approve every item (facts, dates, quotes).

## Phase 9b — Lesson media: Cloudflare R2 + CDN (Watch & Learn videos)

- [ ] **[Moe]** Cloudflare account; move the `brainyclan.com` DNS zone to Cloudflare (or at least make it
      a Cloudflare zone) so `cdn.brainyclan.com` can be a custom domain ([DEPLOY.md §12](DEPLOY.md#12-lesson-media-cloudflare-r2)).
- [ ] **[Moe]** R2 → create the bucket `brainy-clan-media`; public `r2.dev` access **off**.
- [ ] **[Moe]** Bucket → Custom Domains → connect `cdn.brainyclan.com`.
- [ ] **[Moe]** Cache rule for `cdn.brainyclan.com`: eligible for cache, respect the origin
      `Cache-Control` (files are `public, max-age=31536000, immutable`).
- [ ] **[Moe]** R2 API token: **Object Read & Write**, scoped to **this bucket only**; Access Key ID + Secret
      → password manager.
- [ ] **[Moe]** `.env.prod`: `MEDIA_DISK=media`, `MEDIA_S3_KEY`, `MEDIA_S3_SECRET`, `MEDIA_S3_REGION=auto`,
      `MEDIA_S3_BUCKET=brainy-clan-media`, `MEDIA_S3_ENDPOINT=https://<account id>.r2.cloudflarestorage.com`,
      `MEDIA_S3_USE_PATH_STYLE=true`, `MEDIA_CDN_URL=https://cdn.brainyclan.com`; `$C up -d`, `$C restart horizon`.
- [ ] **[Moe]** Seed the lesson categories once: `$C run --rm app php artisan db:seed --force --class=LessonCategorySeeder`.
- [ ] **[Claude]** Check with you: upload a test picture in Admin → Lessons, `curl -I` its CDN URL (cache
      header, content type, `cf-cache-status: HIT` on the second call). CORS is not needed for pictures
      and audio (note: only a web `fetch()` of a file would need a bucket CORS rule).
- [ ] **[Moe]** Generate the starter lessons (Gemini key, see the generator docs), review each one in
      Admin → Lessons → Preview, then publish (the admin refuses lessons outside 30–180 s per language).
- [ ] **[Moe + Claude]** Ship the content made on dev (lessons, cast sheets, media, AI/admin content items)
      after the R2 keys above are live and the seeders ran: on dev `php artisan content:export
      storage/app/content-bundles/launch.zip`, copy it into the prod app container, then
      `content:import … --dry-run`, `content:import …`, and once more (must say "Nothing to change.").
      Publish the lessons that arrived in `review` ([DEPLOY.md §13](DEPLOY.md#13-shipping-content-from-dev)).
- Alternative if R2 is not wanted: DigitalOcean Spaces + its CDN (same env keys, DEPLOY.md §12).

## Phase 10 — Lawyer review
All texts are drafts with a "Draft" banner until `LEGAL_DRAFT=false`.

- [ ] **[Lawyer]** Terms and privacy policy, English and French (`resources/views/legal/{en,fr}/`):
      Canada (PIPEDA, Quebec Law 25), US (COPPA). Includes the family chat and its retention, Paddle
      as seller and referral codes, terms of 2026-11-20 (plans).
- [ ] **[Lawyer]** The privacy policy's data-centre placeholder: fill the server location (and the
      backup location if different). Quebec Law 25: privacy impact assessment before data leaves
      Quebec ([DEPLOYMENT_GUIDE §2.1](DEPLOYMENT_GUIDE.md#21-region-data-location-and-latency)).
- [ ] **[Lawyer]** Classroom terms page `/legal/classroom` (draft) and the teacher consent statement.
- [ ] **[Lawyer]** Refund policy in the terms (needed by Paddle).
- [ ] **[Lawyer]** Partner (affiliate) agreement summary on `/partners`.
- [ ] **[Lawyer]** Store privacy answers: [STORE.md §6/§7](../../Brainy-Clan-Frontend/docs/STORE.md#7-privacy-answers)
      (Apple App Privacy, Play Data safety, chat wording).
- [ ] **[Lawyer] [Moe]** Whether an external AI ops team may read support emails (DPA, privacy
      policy mention). Until decided, no personal data goes to external AI services.
- [ ] **[Moe]** Then set `.env.prod` `LEGAL_DRAFT=false` and the `LEGAL_*` company details; `$C up -d`.
- [ ] **[Moe]** Trademark search (CIPO, USPTO) for "Brainy Clan" (with the lawyer if you like).

## Phase 11 — Production environment: final pass

**Backend `.env.prod`** (template `.env.prod.example`, which has the per-tier B12 lines):

- [ ] Domains/core: `CENTRAL_DOMAIN`, `APP_KEY`, `APP_ENV=production`, `APP_DEBUG=false`, DB/Redis passwords.
- [ ] Mail: `MAIL_*`. Legal: `LEGAL_DRAFT`, `LEGAL_COMPANY_NAME`, `LEGAL_POSTAL_ADDRESS`, `LEGAL_PRIVACY_OFFICER`.
- [ ] Monitoring: `SENTRY_LARAVEL_DSN`, `HEALTH_DEEP_TOKEN`, optional `OPS_ALERT_WEBHOOK_URL`.
- [ ] Sign-in: `GOOGLE_CLIENT_ID_WEB`, `GOOGLE_CLIENT_ID_IOS`, `GOOGLE_CLIENT_ID_ANDROID`, `FACEBOOK_CLIENT_ID`,
      `FACEBOOK_CLIENT_SECRET`, `APPLE_CLIENT_IDS`, `APPLE_TEAM_ID`, `APPLE_KEY_ID`, `APPLE_PRIVATE_KEY`.
- [ ] Billing/ads/push: `REVENUECAT_WEBHOOK_SECRET`, `REVENUECAT_API_KEY`, `ADMOB_PUBLISHER_ID`,
      optional `EXPO_ACCESS_TOKEN`.
- [ ] Paddle (optional): `PADDLE_ENVIRONMENT`, `PADDLE_API_KEY`, `PADDLE_WEBHOOK_SECRET`, the 9
      `PADDLE_PRICE_{TIER}_{PERIOD}`, `PADDLE_HOSTED_CHECKOUT_URL` or `PADDLE_CLIENT_TOKEN`.
- [ ] AI (optional): `ANTHROPIC_API_KEY`. Backups: `BACKUP_PASSPHRASE`, `RCLONE_CONFIG_STORAGEBOX_*`.
- [ ] **[Moe]** `$C up -d`, then `$C exec app php artisan sentry:test`; deep health 200 with the token.

**Frontend EAS environment variables** (`preview` and `production`; development as needed)

- [ ] Already in `eas.json` (nothing to add): `EXPO_PUBLIC_API_URL=https://api.brainyclan.com`,
      `EXPO_PUBLIC_WEBSITE_URL`, `EXPO_PUBLIC_SUPPORT_EMAIL`, `EXPO_PUBLIC_TERMS_URL`, `EXPO_PUBLIC_PRIVACY_URL`.
- [ ] `EXPO_PUBLIC_GOOGLE_WEB_CLIENT_ID`, `EXPO_PUBLIC_GOOGLE_IOS_CLIENT_ID`, `EXPO_PUBLIC_FACEBOOK_APP_ID`.
- [ ] `EXPO_PUBLIC_REVENUECAT_IOS_KEY`, `EXPO_PUBLIC_REVENUECAT_ANDROID_KEY`.
- [ ] `ADMOB_IOS_APP_ID`, `ADMOB_ANDROID_APP_ID`, `EXPO_PUBLIC_ADMOB_REWARDED_IOS`, `EXPO_PUBLIC_ADMOB_REWARDED_ANDROID`.
- [ ] `EXPO_PUBLIC_SENTRY_DSN`, `SENTRY_ORG`, `SENTRY_PROJECT`, secret `SENTRY_AUTH_TOKEN`.
- [ ] **Never** in preview/production: `EXPO_PUBLIC_ADMOB_CONSENT_DEBUG_GEOGRAPHY`,
      `EXPO_PUBLIC_ADMOB_TEST_DEVICE_IDS`, `EXPO_PUBLIC_SOCIAL_FAKE`.

**Frontend files**

- [ ] **[Claude]** `eas.json` `submit.production.ios` filled; `app.json` has `extra.eas.projectId` and
      `android.googleServicesFile`. `development` profile `EXPO_PUBLIC_API_URL` is your LAN IP
      (don't commit a personal IP).
- [ ] **[Moe]** EAS credentials hold: APNs key, FCM V1 key, Play service account JSON, upload keystore.

**Webhooks point at production**

- [ ] RevenueCat → `https://api.brainyclan.com/api/v1/webhooks/revenuecat` (delivery log 200).
- [ ] AdMob SSV → `https://api.brainyclan.com/api/v1/webhooks/admob-ssv` ("Verify URL" OK).
- [ ] Paddle → `https://api.brainyclan.com/api/v1/webhooks/paddle` (only if live).

## Phase 12 — Review account and content

- [ ] **[Moe]** On **production**, create the review family (STORE.md §9 example: `review@brainyclan.com`):
      adult admin, child "Sam" (9), teen "Alex" (14), a few sessions, one active goal. Password in
      the password manager only; give it to Apple/Google **only** in the console fields
      ([STORE.md §9](../../Brainy-Clan-Frontend/docs/STORE.md#9-review-notes-app-review--play-app-access)).
- [ ] **[Moe]** Check that no demo/seed accounts exist on production.
- [ ] **[Moe]** `min_app_version` = `1.0.0` (Admin → Policy → Settings & flags).
- [x] Mascot "Ollie" answered 2026-10-22 (backend PLAN open questions; Ollie leads the Clan
      characters and is the app icon). The icons are rendered from `assets/brand/owl.svg`; **[Claude]**
      re-runs `npm run brand:render` only if the art changes.

## Phase 13 — Store listings, screenshots, privacy, age ratings, Families policy

Texts and answers are ready in [STORE.md](../../Brainy-Clan-Frontend/docs/STORE.md) §4–§9.

**Both stores**

- [ ] **[Moe]** URLs: website `https://brainyclan.com`, support `https://brainyclan.com/support`,
      privacy `https://brainyclan.com/privacy`, account deletion `https://brainyclan.com/account/delete`,
      contact `support@brainyclan.com`.
- [ ] **[Moe]** Listing texts English + French (STORE.md §4/§5).
- [ ] **[Moe]** Screenshots, same 8 scenes in English and French (STORE.md §8), taken with the
      review/demo family (never real families): **iPhone 6.9" 1320×2868**, **iPad 13" 2064×2752**
      (required, the app supports iPad), **Play phone** 1080×1920+, Play feature graphic
      `assets/images/store/play-feature-graphic.png` (1024×500), 512² Play icon. Include one new
      puzzle (Cross Math, Mazes or Code Breaker).

**Apple**

- [ ] **[Moe]** Category Education (secondary Games). **Not** in the Kids Category.
- [ ] **[Moe]** Age rating questionnaire per STORE.md §6. Expected 4+, but "Messaging and chat: Yes"
      may raise it: accept what App Store Connect computes; never soften answers.
- [ ] **[Moe]** App Privacy per STORE.md §7. Tracking: **No**. Check "Other User Content" vs
      "Emails or Text Messages" for the chat in the live form.
- [ ] **[Moe]** Attach the subscriptions to the version (first subscriptions ship with the app).
      Review notes from STORE.md §9 (account deletion, Sign in with Apple, chat report / parent
      controls for guideline 1.2).

**Google Play — App content**

- [ ] **[Moe]** Privacy policy URL; **App access** with the review family; **Ads: contains ads**.
- [ ] **[Moe]** Content rating (IARC): expected Everyone; "Users interact: yes" (private family chat),
      digital purchases yes, shares location no (STORE.md §6).
- [ ] **[Moe]** Target audience **6–8, 9–12, 13–15, 16–17, 18+** → **Families Policy**: confirm AdMob
      is Families-certified, ads rated G, none shown to children.
- [ ] **[Moe]** Data safety per STORE.md §7, deletion URL `https://brainyclan.com/account/delete`.
      Government/financial/health: no.

## Phase 14 — Submission

- [ ] **[Moe]** iOS: `npx eas-cli@latest build --platform ios --profile production` →
      `npx eas-cli@latest submit --platform ios --profile production --latest` → TestFlight (internal
      testers now, external after Beta App Review) → submit for review → release with **phased
      release (7 days)** ([STORE.md §10](../../Brainy-Clan-Frontend/docs/STORE.md#10-release-checklist-for-moe)).
- [ ] **[Moe]** Android: production build → `eas submit` (internal track, draft) → **closed test**
      (≥ 12 testers × 14 days for a new personal account) → apply for production access →
      **staged rollout** 20 % → 100 %.
- [ ] **[Moe]** Once live in the stores: link the AdMob apps to their store listings.
- [ ] Review timelines: App Store usually 24–48 h; first Play production release several days
      ([DEPLOYMENT_GUIDE §4.6](DEPLOYMENT_GUIDE.md#46-store-review-timelines-approximate--plan-buffers)).

## Phase 15 — Launch day and after

From [DEPLOYMENT_GUIDE §6.1](DEPLOYMENT_GUIDE.md#61-launch-day-checklist-order).

- [ ] T-1 day: last backup OK and a fresh one taken; restore drill done this month; `LEGAL_DRAFT=false`.
- [ ] Health 200, deep health 200 (with token), website 200, `www` 301, all containers healthy,
      Horizon running, `schedule:list` shows the jobs.
- [ ] Uptime monitors green; Sentry receives; `OPS_ALERT_EMAIL` delivers.
- [ ] `https://brainyclan.com/app-ads.txt` is live.
- [ ] **[Moe]** Smoke test from the **store builds**: sign-up, Apple/Google sign-in, invite + child
      sign-in code, every challenge type, goal, chat, a real purchase (then refund/cancel), rewarded
      ad as a free adult, push, French.
- [ ] Watch 48 h: Sentry (backend + app crash-free rate), Horizon waits, server CPU/RAM. No deploys on
      launch day without Moe.
- [ ] First weeks: AdMob Ad review center once a week; DMARC `p=none` → `p=quarantine` once reports
      pass; restore drill on schedule.

---

## Verify before submitting

Device test passes still open (frontend [PROGRESS "Next up"](../../Brainy-Clan-Frontend/docs/PROGRESS.md#next-up),
[app handbook §10](../../Brainy-Clan-Frontend/docs/OPERATIONS_HANDBOOK.md#10-phone-checklists-still-open),
[PROGRESS "How to test"](../../Brainy-Clan-Frontend/docs/PROGRESS.md#how-to-test)). Use development
or TestFlight/internal builds against the production backend with the review family.

**Real iPad**

- [ ] Every tab in portrait and landscape; rotation while playing.
- [ ] Split View / Slide Over at 1/3 and 1/2 width; Stage Manager resizing.
- [ ] Sudoku 9×9 and word search in landscape on an 11" iPad.
- [ ] Paywall and the invite / sign-in-code / goal wizard sheets; login with a hardware keyboard.

**Real iPhone and Android**

- [ ] iPhone stays portrait; Android phone/tablet portrait.
- [ ] Lockout: 5 wrong passwords → countdown; VoiceOver/TalkBack announce it once; resume after backgrounding.
- [ ] Forgot password with a real mailbox (en + fr mail, website page, other devices signed out).
- [ ] Profile → Help & support opens `https://brainyclan.com/support`; Contact support sends a message.
- [ ] F2–F5 play on a phone: Sudoku 9×9 on a 360 dp screen, word-search drag, missing-letter keyboard,
      app backgrounded mid-puzzle, VoiceOver/TalkBack on the word search, maximum OS font size.
- [ ] Chat on Android: keyboard avoidance, long-press delete, report → admin push `family_chat_report`.
- [ ] Data export share sheet on a phone; Sentry receives an app event with the DSN.

**Purchases (sandbox / license testing)**

- [ ] Paywall: three plans, store prices, "Save N%", trial badges; subscribe → "Activating…" → plan
      card shows the plan; RevenueCat customer `family-<id>`.
- [ ] Change plan (upgrade/downgrade sheet), cancel the store sheet, **Restore purchases** on a second
      device, slow webhook ("Almost there").
- [ ] Teen / child / non-admin adult: no paywall entry.
- [ ] Referral code at sign-up and on the paywall; iOS offer-code sheet; Play redeem link.
- [ ] A `paddle` plan shows "managed on the web" + Manage; no web link unless a storefront is enabled.

**Ads (real ad units, phone registered as a test device)**

- [ ] Free adult: lose all lives → Watch a short video → ad → "Checking your reward…" → game continues
      (SSV reached the server). Close early → "Watch the video to the end…".
- [ ] Child: the option never appears. Paid tier: no ads.
- [ ] UMP: EEA debug geography + hashed test device ID → consent message before the first video only;
      Profile → Privacy → Privacy choices for ads.

**Push**

- [ ] Profile → Notifications → allow → token registered; trigger a chat message and a goal; taps open
      Chat / the goal / Home / Play; sign-out removes the token. Both iOS (APNs) and Android (FCM).

**Sign-in**

- [ ] Sign in with Apple on an iPhone: first sign-in (name, birth step), repeat, cancel, Hide My Email,
      Connect/Disconnect in Profile.
- [ ] Google and Facebook with the real IDs (Android SHA-1 / key hashes registered for the build's key).

**Account deletion**

- [ ] Profile → Privacy → Delete account: owner blocker and "Delete family" flow (on production stop
      before confirming, except with a throwaway account); Apple token revoked (Apple keys set);
      `https://brainyclan.com/account/delete` works by email link.

**Family device and family round (real tablet)**

- [ ] Family device: "Who's playing?" picker, PIN pad, switch, auto-lock; `shared_device_invalid`
      after turning the device off from another phone; 12 h expiry; "Forgot PIN?" 10-minute window.
- [ ] Family round with 3+ players (one adult with a PIN): PIN rules, a missing child PIN when the
      starter is not an admin, Continue after closing the app, points in each player's own stats.

**Not yet run against a real server (app built against the contract)**

- [ ] Classroom tools (consent, roster, code cards, summary CSV, new school year), FTUE "Getting
      started" per flow, warm-up first game.

**Backend**

- [ ] Restore drill passed on the server; `sentry:test` arrives; deep health 200; alert mail arrives.

---

## Open decisions

Only items the docs still list as open.

1. **Server region** — Ashburn (US) or EU ([DEPLOYMENT_GUIDE §2.1](DEPLOYMENT_GUIDE.md#21-region-data-location-and-latency);
   backend PROGRESS "Next up"). Drives the privacy policy wording.
2. **Lawyer review** of terms/privacy (2026-10-24 and 2026-11-20), Classroom terms, partner agreement,
   company details, then `LEGAL_DRAFT=false` (backend PLAN "Still waiting for Moe" 2).
3. **External AI ops team** reading support emails — decide with the lawyer (PLAN item 5; handbook §14.1 #3).
4. **Paddle seller account** — once website, terms and refund policy are live (PLAN item 6).
5. **In-app web checkout link** — which storefronts (if any) go in `WEB_CHECKOUT_LINK_STOREFRONTS`,
   after re-checking Apple 3.1.1/3.1.3 and Google Play payments policy (PLAN B10; empty by default).
6. **Content audit** — 36 "keep" items in [CONTENT_AUDIT_2026-10-24.md](CONTENT_AUDIT_2026-10-24.md).
7. **When `/partners` goes public** (backend PROGRESS "Next up").
8. ~~**Mascot "Ollie"**~~ — answered 2026-10-22 (backend PLAN open questions); the frontend PLAN,
   STORE.md §3 and handbook §12.3 now say so.
9. **US state ads consent message** in AdMob — decide with the lawyer (app README AdMob step 7.2).
10. **Trademark search** (CIPO, USPTO) for "Brainy Clan" (backend PLAN open questions).
11. **Production hosting**: Docker on Hetzner (default) or Forge without Docker (backend PLAN open questions).
12. **Budgets**: ad spend, influencer compensation, alert channel (handbook §12.3 #7).
13. **Apple age rating and chat data type** — confirm in the live App Store Connect form (handbook §14.1 #5).
