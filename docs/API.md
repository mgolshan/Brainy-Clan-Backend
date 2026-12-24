# Brainy Clan API v1 — Contract

The single source of truth for the mobile/web app ↔ backend interface. The backend implements it,
the frontend (`Brainy-Clan-Frontend`) codes against it. Change it here first, then in both repos,
and add a line to the changelog at the bottom.

## Conventions

- Base path `/api/v1`. JSON only (`Accept: application/json`).
- Auth: Sanctum personal access token per device, `Authorization: Bearer <token>`.
- **Envelope:** every success body is `{ "data": ... }` (Laravel `JsonResource`). Lists are
  `{ "data": [ ... ] }`. Plain resources, not full JSON:API (no `type`/`attributes` nesting) —
  simpler to type in TypeScript.
- Keys are `snake_case`. Ids are integers. Timestamps are ISO 8601 UTC strings (`2026-10-10T14:00:00Z`).
- Localized strings (category names, content) are resolved server-side to the member's `locale`
  (fallback `en`); the API returns plain strings. A play session never holds the same question in
  two languages: an English item is used only when it has no published translation in the
  member's locale.
- **Errors:** `{ "message": "Human readable", "code": "snake_case_code", "errors": { "field": ["..."] } }`.
  `errors` only on 422. Status codes: 401 unauthenticated, 403 forbidden / limit, 404, 409 state
  conflict, 422 validation, 426 app too old, 429 rate limited.
- Optional header `X-App-Version: 1.0.0`. If lower than `min_app_version` the API answers
  **426** with `code: "app_update_required"` (health endpoint is exempt).
- Rate limits: `auth/*` 10/min per IP **and** 10/min per email (login), everything else 120/min per token → 429 `rate_limited`.
- **Sign-in lockout** (on top of the rate limits; see Auth → "Lockout"): 429 `login_locked` with
  `retry_after` (seconds) in the body and a `Retry-After` header.
- Request size limits (422 `validation_failed`): login `email`/`password` ≤ 255 chars, `current_password` ≤ 255;
  goals `category_ids` ≤ 200 and `members` ≤ 50; answer `response` ≤ 10 keys, `response.found` ≤ 100,
  `response.grid` ≤ 16 rows.

### Error codes

| code | status | meaning |
| --- | --- | --- |
| `validation_failed` | 422 | Field errors in `errors` |
| `unauthenticated` | 401 | Missing/invalid token |
| `invalid_credentials` | 401 | Wrong email/password |
| `forbidden` | 403 | Not allowed (e.g. non-admin calling an admin endpoint) |
| `member_limit_reached` | 403 | Tier member limit reached |
| `adult_limit_reached` | 403 | Tier adult-seat limit reached (Classroom: 2 adults) |
| `owner_too_young` | 403 | Too young to own this: a family (any plan) needs 18+ (`family.owner_min_age`; a Classroom also checks `classroom.owner_min_age`, 18); body has `min_age` |
| `classroom_consent_required` | 409 | An admin of the Classroom must accept the current Classroom consent statement first (`POST /family/classroom/consent`) |
| `category_not_allowed` | 403 | Category outside tier/age policy |
| `no_family` | 409 | Endpoint needs a family membership and the user has none |
| `already_in_family` | 409 | User already belongs to a family |
| `invite_invalid` | 422 | Invite code unknown, used or expired |
| `sign_in_code_invalid` | 422 | Sign-in code unknown, used or expired |
| `social_token_invalid` | 401 | Google/Facebook token could not be verified |
| `social_signup_incomplete` | 422 | New social account: birth year/month needed (adult check) |
| `social_account_taken` | 409 | That Google/Facebook account is linked to another user |
| `last_sign_in_method` | 409 | Can't unlink the only way this user can sign in |
| `family_owner_cannot_leave` | 409 | The family owner must delete the family (or be its only member) to delete their account |
| `warmup_unavailable` | 409 | Warm-up game not available: first game already done, or no warm-up content fits the member (see Play → "Warm-up game") |
| `session_not_active` | 409 | Play session is not in a state that allows this action |
| `item_already_answered` | 409 | Session item was already answered |
| `second_chance_unavailable` | 403 | No second chance of that method left / allowed |
| `goal_limit_reached` | 403 | Tier limit on active goal plans reached |
| `world_locked` | 403 | That theme world isn't unlocked for this member (see `GET /me/worlds`) |
| `chat_disabled` | 403 | A family admin turned off chat for this member |
| `chat_read_only` | 403 | Chat is in announcements mode; only family admins post |
| `chat_off` | 403 | A family admin turned the family chat off (Classroom chat mode) |
| `plan_required` | 403 | The feature needs a different plan (e.g. chat modes need Classroom) |
| `subscription_exists` | 409 | The family already has an active plan (store or web) |
| `web_checkout_unavailable` | 503 | Web checkout (Paddle) is not configured |
| `referral_code_invalid` | 422 | Unknown or inactive referral code |
| `referral_code_locked` | 409 | The family's referral code is already set or it already paid |
| `ad_reward_pending` | 409 | Rewarded-ad callback not received yet — retry shortly |
| `ssv_signature_invalid` | 400 | AdMob SSV callback signature could not be verified |
| `app_update_required` | 426 | App older than `min_app_version` |
| `rate_limited` | 429 | Too many requests (rate limit) |
| `login_locked` | 429 | Too many failed sign-in attempts; body has `retry_after` (seconds) |
| `pin_incorrect` | 422 | Wrong profile PIN; body has `attempts_left` (see "Shared devices and profile PINs") |
| `pin_locked` | 429 | Too many wrong PINs for that member (or that shared device); body has `retry_after` |
| `pin_setup_required` | 409 | That member needs a PIN first (shared device switch, or turning a device into a shared device) |
| `pin_setup_unavailable` | 409 | That profile can't be set up with a teacher's PIN |
| `pin_managed_by_admin` | 403 | A family admin manages this child's or teen's PIN |
| `pin_managed_by_member` | 403 | Classroom students set their own PIN; a teacher can only clear it |
| `shared_device_invalid` | 401 | Unknown or turned-off shared device key |
| `shared_device_limit_reached` | 403 | Tier limit on shared devices reached (`shared_devices.max`) |
| `already_shared_device` | 409 | This device is already a shared device |
| `round_content_unavailable` | 409 | No family-round questions fit that player (body has `member_id`) |
| `round_turn_mismatch` | 409 | That family-round item is not the current turn |
| `round_not_active` | 409 | The family round is completed or abandoned |
| `lesson_locked` | 403 | That Watch & Learn lesson is beyond the plan's lesson limits; body has `lesson` |
| `not_found` | 404 | |

## Shared objects

### User
```json
{ "id": 1, "display_name": "Mom", "avatar": "owl", "email": "mom@example.com",
  "locale": "en", "birth_year": 1988, "birth_month": 4 }
```
`email` is `null` for children. Birth data only appears for the user themself and to family admins.

**Avatars** are keys from a fixed set the app renders (the "Clan" characters, 2026-10-22):
`<species>` or `<species>-<variant>`.
- Species (22): `fox, owl, panda, lion, koala, penguin, tiger, rabbit, bear, frog, cat, dog,
  unicorn, dragon, turtle, octopus, elephant, giraffe, hedgehog, otter, raccoon, monkey`.
- Variants: none (the kid character), `teen`, `mom`, `dad`, `grandma`, `grandpa` — e.g. `tiger`,
  `tiger-teen`, `tiger-mom`, `tiger-dad`, `tiger-grandma`, `tiger-grandpa` (132 keys).
- Any member may pick any key (no age rule); the app only orders the picker. Old keys stay valid
  (they are the kid characters). Anything else → 422 `validation_failed`.

### Family
```json
{ "id": 1, "name": "The Golshans", "timezone": "America/Toronto", "country_code": "CA",
  "tier": "free", "owner_user_id": 1, "member_count": 4 }
```

### Member
```json
{ "id": 7, "user_id": 3, "nickname": "Sam", "avatar": "fox", "role": "member",
  "age_band": "child", "is_child": true, "birth_year": 2017, "birth_month": 3,
  "difficulty_override": null,
  "accessibility": { "text_scale": 1.0, "reduced_motion": false, "calm_timers": false, "theme": null, "sound_effects": null },
  "default_ui_theme": "playful", "status": "active", "joined_at": "2026-10-10T14:00:00Z",
  "email": null, "has_password": false, "email_login_allowed": false, "has_own_login": false,
  "chat_enabled": true }
```
- `role`: `admin` | `member`. The family owner is always `admin`.
- `age_band`: `child` | `teen` | `adult` | `senior` (codes come from the `age_bands` table).
- `default_ui_theme`: the theme the member's age band policy gives (what "Automatic" resolves to). Lets an admin preview another member's look.
- `accessibility.theme`: `null` (use the policy default) or a theme key (see Policy). Lets a member
  pick another look; it never changes rules. **Theme keys ("worlds"):** `playful`
  (shown as "Candy Land"), `sleek` (shown as "Glass"), `modern`, `classic`, `jungle`, `space`,
  `neon`, `sea`, `dino`, `sticker`, `lofi`, `nature`, `midnight`, `castle`, `arctic`, `robot`. Any member may pick any
  **unlocked** world (no age rule; see `GET /me/worlds`). Unknown key → 422 `validation_failed`;
  a locked world → 403 `world_locked`.
- `theme_unlocked`: `false` when the stored `accessibility.theme` is no longer unlocked for this
  member (e.g. the family plan ended); the app then shows `default_ui_theme`. The stored choice is
  kept so it comes back if the world unlocks again. `true` when `theme` is null.

#### Worlds and unlocks (2026-10-23, phase 2)
- `GET /me/worlds` (auth, needs family) → the catalog for the signed-in member, in display order:
```json
{ "data": [
  { "key": "playful", "unlock": { "type": "free" }, "unlocked": true },
  { "key": "jungle", "unlock": { "type": "points", "required": 50, "progress": 23 }, "unlocked": false },
  { "key": "sea", "unlock": { "type": "streak", "required": 3, "progress": 2 }, "unlocked": false },
  { "key": "dino", "unlock": { "type": "family_plan" }, "unlocked": false }
] }
```
- Unlock types: `free` (always); `points` — the member's lifetime points (`/me/stats` `points_total`;
  strictly the points earned, so a later correction entry never lowers it) ≥ `required`; `streak` — the member's longest streak in days (`streak.longest`) ≥ `required`;
  `family_plan` — the family is on any paid plan (`family`, `big_clan` or `classroom`; active, trial or grace; see "Plans and tiers"). `progress` is
  present for `points`/`streak`. Once a `points`/`streak` world is unlocked it stays unlocked
  (lifetime and longest values never go down; a corrected ledger does not re-lock). `family_plan`
  worlds lock again when the plan ends.
- Seeded catalog (editable in the admin; thresholds and types are server data, the app never
  hard-codes them): free `playful`, `sleek`, `modern`, `classic`; points `jungle` 50, `sticker`
  100, `space` 150, `nature` 200; streak `sea` 3, `lofi` 7; family plan `dino`, `neon`,
  `midnight`, `castle`, `arctic`, `robot`.
- `PATCH /me/accessibility` and the admin member PATCH reject a locked `theme` with 403
  `world_locked` (`null` always allowed). An admin can only pick worlds unlocked for that member:
  `GET /family/members/{member}/worlds` (admin) returns the same catalog for that member.
- Computing the catalog is a fixed number of queries (no per-world queries); it is not cached
  (points and streaks change during play).
- `accessibility.sound_effects`: `null` (use the policy default
  `accessibility_defaults.sound_effects`; seeded child `true`, teen/adult/senior `false`) or a bool.
- `birth_year` / `birth_month` only for the member themself and for admins.
- `has_own_login`: the member can sign in without the family (email login or a linked
  Google/Apple/Facebook account) — members without one are erased with the family.
- `email` / `has_password` / `email_login_allowed` / `has_own_login` (`email_login_allowed` from the member's band policy) only for the member themself and for admins (otherwise omitted).
  `email` is the member's email login, `null` when they sign in with codes only.

### Policy (resolved for the signed-in member)
```json
{
  "age_band": "child",
  "age": 9,
  "is_child": true,
  "ui_theme": "playful",
  "tier": "free",
  "ads_allowed": false,
  "purchases_allowed": false,
  "collect_email": false,
  "email_login_allowed": false,
  "difficulty": { "min": 1, "max": 4, "default": 2 },
  "second_chance": { "free_per_day": 0, "free_used_today": 0, "ad_allowed": false, "redemption_allowed": true },
  "ad_request": { "non_personalized": true, "under_age_of_consent": false, "max_ad_content_rating": "G" },
  "limits": { "max_members": 2, "max_adults": null, "max_categories": 3, "max_active_goals": 1 },
  "accessibility_defaults": { "text_scale": 1.0, "reduced_motion": false, "calm_timers": false, "sound_effects": true },
  "chat": { "retention_days": 7, "modes_allowed": false },
  "feature_flags": {}
}
```
- Produced by `PolicyResolver` from age band + tier + settings. The app **renders** from it and
  never computes these rules itself.
- `ui_theme` default per band (editable in the admin): `child → playful`, `teen → sleek`,
  `adult → modern`, `senior → classic`. Seniors also default to `calm_timers: true`. `accessibility_defaults.text_scale` stays `1.0` for every band: the `classic` theme already has a larger type scale, so a policy scale on top would compound (×1.44).
- Seed age bands: child 0–12, teen 13–17, adult 18–64, senior 65+.
- `ad_request`: how the app must request rewarded ads (AdMob `requestNonPersonalizedAdsOnly`,
  `tagForUnderAgeOfConsent`, `maxAdContentRating`), from the band policy (seeded: teen
  `under_age_of_consent: true`; everyone non-personalized, rating G). The app never decides these.
- Before a family exists the user still gets a policy (tier `free`).
- `collect_email`: the band may **self-register** with email + password (adults, seniors).
  `email_login_allowed`: an admin may give a member of this band an email login (seeded: child
  `false`, teen/adult/senior `true`), so a child who turns 13 can get one. Both editable in the admin.

## Endpoints

### Health
`GET /health` (public, exempt from the version check)
```json
{ "data": { "status": "ok", "api_version": "1", "min_app_version": "1.0.0", "time": "2026-10-10T14:00:00Z" } }
```
A liveness check only (the app uses it); it does not test MySQL, Redis or the workers.

`GET /health/deep` — **monitoring only, not for the app.** Header `X-Health-Token: <HEALTH_DEEP_TOKEN>`
(server env). Without a configured token → 404 `not_found`; missing/wrong token → 401
`unauthenticated`. Exempt from the version check; 30 requests/min per IP (429 `rate_limited`).
Checks MySQL (`select 1`), Redis (`PING`), the scheduler heartbeat (written every minute, must be
younger than 180 s) and Horizon (a master supervisor running, not paused) — these are critical —
and counts failed jobs in the last hour (warning only). **200** when every critical check is `ok`
(`status: "ok"`, or `"degraded"` when only `failed_jobs` warns), **503** with the same body when any
critical check fails (`status: "fail"`). Never contains error messages, hosts or versions.
```json
{ "data": { "status": "ok",
  "checks": { "database": { "status": "ok" }, "redis": { "status": "ok" },
              "scheduler": { "status": "ok", "age_seconds": 42 },
              "horizon": { "status": "ok", "state": "running" },
              "failed_jobs": { "status": "ok", "last_hour": 0 } },
  "time": "2026-10-24T14:00:00Z" } }
```
Check `status` values: `ok` | `fail` (`failed_jobs`: `ok` | `warn` | `fail`); Horizon `state`:
`running` | `paused` | `inactive` | `unknown`; `age_seconds` / `last_hour` are `null` when unreadable.

### Auth
All return `AuthPayload`:
```json
{ "data": { "token": "1|abc...", "user": { User }, "member": { Member } | null,
            "family": { Family } | null, "policy": { Policy } } }
```
Every auth call takes `device_name` (string) and `platform` (`ios` | `android` | `web`) and creates
a `devices` row bound to the new token.

- `POST /auth/register` — self sign-up (no invite). Body: `display_name, email, password (min 8), birth_year,
  birth_month, locale?, device_name, platform`. 422 `validation_failed` on `birth_year` if the
  computed age is below the **self sign-up age** = `family.owner_min_age` (18), unless the band
  collects email (adults). So only adults register on their own; children and teens join with an
  invite. Invited members are unchanged (`collect_email` per band). → **201**
- `POST /auth/login` — Body: `email, password, device_name, platform`. → 200, 401 `invalid_credentials`.
- `POST /auth/join` — join a family with an invite code. Body: `code, device_name, platform,
  email?, password?`. Creates the user from the invite (nickname, birth data) and the membership.
  `email`/`password` are accepted only when the invitee's band has `collect_email: true`
  (adults); children never send them. Codes are case-insensitive. → **201**, 422 `invite_invalid`.
- `POST /auth/code` — sign in on a new device with a one-time **sign-in code** an admin issued
  for a member (see Family → sign-in codes). Body: `code, device_name, platform`. Codes are
  case-insensitive, dashes/spaces ignored. → 200, 422 `sign_in_code_invalid`. This is how children
  (no email, no password) sign in again after a new phone, a reinstall or a sign-out.
- `POST /auth/logout` (auth) — revokes the current token and its device. → 204
- `POST /auth/password/forgot` — Body: `email, locale?` (`en`|`fr`). **Always 202**
  `{ "data": { "sent": true } }`, whether or not the email exists (no account discovery). When a
  user with that email exists, the server emails a one-time link to the web page
  `GET /password/reset?token=…` (website host, en/fr by the user's locale, link valid 60 min, a
  newer link replaces older ones). The page asks for the new password twice (min 8) and on success:
  sets the password (also for a social-only adult), signs the user out of **all** devices (all
  tokens revoked), clears every sign-in lockout for that email, and emails a "password changed"
  notice. Throttled to 3/hour per email and 10/hour per IP; over the limit the response is still
  202 and no email is sent (silently dropped, logged without the email).
- **Lockout** (password and code sign-in; never affects social sign-in or already signed-in devices):
  - `POST /auth/login`, per **email + IP**: 5 failed attempts in a row → locked 5 min; the next 5
    failures after that lock → 1 h; after that every 5 failures → 24 h. A successful login resets
    the count and the escalation; escalation also resets after 24 h without failures.
  - `POST /auth/login`, per **email** from all IPs: 20 failures within 1 h → locked 15 min (slows
    guessing spread over many IPs while keeping the owner's worst case short). The account's owner
    gets at most one "someone tried to sign in" email per 24 h when this lock starts.
  - Per **IP** across all emails and codes: 30 failures within 1 h → that IP is locked 1 h for
    `/auth/login`, `/auth/code` and `/auth/join`.
  - `POST /auth/code` and `POST /auth/join`, per **IP**: 5 invalid codes in a row → 5 min, then
    1 h, then 24 h (same escalation; a successful code sign-in resets it).
  - While locked the credentials are not checked at all, and the answer is the same whether the
    email exists or not: **429** `{ "message": "...", "code": "login_locked", "retry_after": 300 }`
    + `Retry-After: 300`. The failure that starts a lock (e.g. the 5th wrong password) already
    answers 429 `login_locked`. The `message` is English; the app translates by `code`. Unlock paths for the owner: wait, reset the password
    (`/auth/password/forgot`), social sign-in, or a sign-in code from a family admin.

- `POST /auth/social/{provider}` — sign in or sign up with `google` | `facebook` | `apple` (from the self sign-up age, 18: adults only).
  Body: `token` (Google: the **ID token**; Facebook: the **access token**), `device_name, platform`,
  plus for a first-time sign-up `birth_year, birth_month` and optionally `display_name, locale`.
  The server verifies the token with the provider, then: a linked account → sign in (**200**);
  no link but a user with the same provider-verified email → link and sign in (**200**); otherwise
  create a user (**201**). Without birth data on a would-be new user → 422
  `social_signup_incomplete` (the app asks for birth year/month and retries with the same token);
  an age below the self sign-up age (18) → 422 like `/auth/register`. An existing user below it
  (and not in an email band) → 403 `forbidden`, so an invited teen can't sign in with or link
  Google, Apple or Facebook. 401 `social_token_invalid`.
  Returns `AuthPayload`. Children and teens never use social sign-in.
  Google ID tokens are accepted when `aud` is any of the configured Google client IDs (web,
  Android, iOS — Android and web tokens carry the web client ID, iOS ones may carry the iOS ID).
  Facebook: the standard user access token (not iOS "Limited Login" tokens).
  Apple: `token` = the **identity token** (JWT); `aud` must be the iOS bundle ID or the web Services
  ID; optional `nonce` (the raw nonce whose SHA-256 the app passed to Apple). Apple sends the user's
  name only on the first authorization, so the app sends it as `display_name` then; the email may
  be a private relay address (`…@privaterelay.appleid.com`) and counts as verified. A new user's
  `display_name` defaults to the provider's name (first name) when not sent.
  SocialAccount: `{ "provider": "google", "email": "mom@gmail.com" | null, "linked_at": "..." }`
  (`email` is `null` when the provider shares none, e.g. a phone-only Facebook account).
  Further rules: if the provider email matches an existing non-adult user, sign-in is 403
  `forbidden` (linking from `/me/social-accounts` as a child/teen too). One link per provider:
  linking another account of the same provider replaces the old link. Unlinking a provider that is
  not linked → 404 `not_found`. Provider network errors or a server without keys → 401 `social_token_invalid`.

**How members sign in (summary):** adults with an email login use `/auth/login` or Google/Facebook (`/auth/social/{provider}`); anyone — and
always children — can be signed in on a device with an admin-issued sign-in code; first-time
members use their invite code (`/auth/join`). No shared passwords, no parent email reuse.

### Me
- `GET /me` (auth) → `{ "data": { "user", "member" | null, "family" | null, "policy" } }`. The app calls it on launch.
- `PATCH /me` (auth) — Body (all optional): `display_name, avatar, locale`. → `{ data: User }`
- `PATCH /me/accessibility` (auth, needs family) — Body (all optional): `text_scale (0.8–1.6),
  reduced_motion, calm_timers, theme (null | a theme key), sound_effects (null | bool)`. → `{ data: Member }`
- `GET /me/social-accounts` (auth) → `{ data: [ { "provider": "google", "email": "mom@gmail.com", "linked_at": "..." } ] }`
- `POST /me/social-accounts/{provider}` (auth) — Body: `token`, `nonce?` (Apple). Links Google/Facebook to the
  signed-in adult (e.g. after joining by invite). → **201** `{ data: SocialAccount }`, 409 `social_account_taken`.
- `DELETE /me/social-accounts/{provider}` (auth) → 204; 409 `last_sign_in_method` when the user has
  no password and no other linked provider.
- `PUT /me/password` (auth) — set or change the password of the user's email login. Body:
  `password (min 8), password_confirmation, current_password` (`current_password` required only
  when `has_password` is true). 422 when the user has no email. → 204
- `GET /me/stats` (auth, needs family) →
  `{ "data": { "points_today": 4, "points_week": 23, "points_total": 120, "streak": { "current": 3, "longest": 7 } } }`
- Onboarding / FTUE progress: `GET /me/onboarding`, `POST /me/onboarding/{step}`, `POST /me/onboarding/dismiss`, `POST /me/onboarding/restore` — see "Onboarding (FTUE)".

**Account deletion** (App Store guideline 5.1.1(v); also on Android/web):
- `GET /me/deletion-check` (auth) → `{ "data": { "can_delete": true, "blockers": [],
  "deletes_family": false, "active_subscription": false, "store": null } }`. `blockers`:
  `family_owner` (owner of a family with other members — delete the family instead), `child_account`
  (a member below the adult band — children and teens are managed by the family admin, who removes them).
  `deletes_family`: true when the caller is the owner and the only member (the family goes too).
  `active_subscription`: the family has an active/grace store subscription — the app must tell the
  user to cancel it in the App Store / Google Play (deleting the account does not cancel billing).
- `DELETE /me` (auth) — Body: `confirm: "DELETE"`. Deletes the account now: signs out every
  device, unlinks social accounts (Apple tokens are revoked with Apple), removes the membership,
  and erases personal data (display name → "Deleted player", email, password, birth data, avatar
  cleared). Points ledger rows stay (append-only) but no longer point to personal data; past goal
  results show the member as "Deleted player". → 204, 422 without `confirm`, 409 `family_owner_cannot_leave`, 403 `forbidden` for a `child_account`.
- `DELETE /family` (owner) — Body: `confirm: "<family name>"`. Deletes the family, erases every
  account in it **without its own login** (no email login and no linked Google/Apple/Facebook — e.g.
  children and code-only teens, who have no account outside the family), removes the other
  members' memberships (their accounts remain, without a family) and erases the owner's account too
  when Body `delete_my_account: true`. → 204, 422 on a wrong `confirm`, 403 `forbidden` for a
  non-owner. The family row is kept as "Deleted family" (`deleted_at`) so the points ledger stays intact.
  `active_subscription` / `store` in the deletion check describe the caller's family (any member).
- Children can't delete themselves; an admin removing a child (`DELETE /family/members/{member}`)
  also erases that child's account.
- **Apple revocation:** `POST /auth/social/apple` and `POST /me/social-accounts/apple` accept an
  optional `authorization_code` (from Apple's sign-in result). The server exchanges it for a
  refresh token (stored encrypted) and revokes it on unlink and deletion.

### Family
- `POST /families` (auth) — Body: `name, timezone (IANA), country_code (ISO-2)`. Creates the family
  (tier `free`), the caller becomes owner and `admin`. → **201** `{ data: Family }`, 409 `already_in_family`.
  The caller must be at least `family.owner_min_age` (global setting, **18**, every plan): else **403**
  `{ "message": "You need to be at least 18 to create a family. …", "code": "owner_too_young", "min_age": 18 }`
  (checked after `already_in_family`). A user without birth data counts as an adult (unknown age
  resolves to the adult band everywhere). See Plans and tiers → "Owner ages".
- `GET /family` (auth, needs family) → `{ data: { family: Family, members: Member[] } }`
- `PATCH /family` (admin) — `name?, timezone?` → `{ data: Family }`
- `PATCH /family/members/{member}` (admin) — Body (all optional): `nickname, avatar,
  difficulty_override (null | 1–10), birth_year, birth_month, role, accessibility { ... },
  email (null | email)`. An admin cannot demote the owner. `email` adds, changes or removes the
  member's email login: 422 on `email` when the member's policy has `email_login_allowed: false`
  or the address is taken; only the owner may change the owner's email (403 `forbidden`). Removing it (`null`) also clears the password (signed-in devices stay signed in; sign them out via devices). After an email is added
  the member sets a password on their own device (`PUT /me/password`). → `{ data: Member }`
- `POST /family/members/{member}/sign-in-codes` (admin) — issue a one-time sign-in code for that
  member's new device. → **201** `{ data: { "code": "K7QM4XPA", "member_id": 7, "expires_at": "..." } }`.
  Same alphabet as invites, valid **15 minutes**, single use; issuing a new one voids the member's
  older unused codes.
- `GET /family/members/{member}/devices` (admin, or the member themself) →
  `{ data: [ { "id": 5, "name": "Sam's iPad", "platform": "ios", "app_version": "1.0.0",
  "last_seen_at": "...", "is_current": false } ] }` — signed-in devices.
- `DELETE /family/members/{member}/devices/{device}` (admin, or the member themself) — signs that
  device out (revokes its token). → 204
- `DELETE /family/members/{member}` (admin, not the owner) → 204
- `POST /family/invites` (admin) — Body: `nickname, birth_year, birth_month, avatar?`.
  → **201** `{ data: Invite }`, 403 `member_limit_reached` (members + pending invites ≥ limit).
- `GET /family/invites` (admin) → pending (unused, unexpired) invites.
- `DELETE /family/invites/{invite}` (admin) → 204

Invite:
```json
{ "id": 3, "code": "K7QM4XPA", "nickname": "Sam", "avatar": "fox", "age_band": "child",
  "birth_year": 2017, "birth_month": 3, "expires_at": "2026-10-17T14:00:00Z", "created_at": "..." }
```
Codes: 8 characters from `ABCDEFGHJKLMNPQRSTUVWXYZ23456789` (no 0/O/1/I), valid 7 days, single use.

### Content
- `GET /categories` (auth, needs family) — the category tree visible to the member (active,
  age range contains the member's age). Each node:
```json
{ "id": 1, "slug": "world-geography", "name": "World Geography", "icon": "globe",
  "parent_id": null, "min_age": 6, "max_age": null, "is_locked": false,
  "challenge_types": ["multiple_choice"], "children": [ { ... } ] }
```
  `is_locked` is true for top-level categories beyond the tier's `max_categories` (free tier) — the
  app shows them with an upgrade hint instead of hiding them. `icon` is a short key
  (`grid, puzzle, quote, globe, landmark, leaf, calculator, book, bulb, language, rocket, earth,
  palette, restaurant, football, shield, sparkles, crossmath, maze, lock`; unknown keys → a generic icon) the app maps to an icon.

### Play
Session:
```json
{ "id": 12, "category_id": 4, "status": "active", "target_points": 10, "blunder_cap": 3,
  "mistakes": 1, "points": 6, "answered": 7, "second_chances_used": 0,
  "second_chance": { "free_remaining_today": 3, "ad_available": false, "redemption_available": true },
  "started_at": "...", "completed_at": null }
```
`status`: `active` | `redemption` (redemption round in progress) | `failed` (blunder cap hit; a
second chance may still be possible) | `completed` (target reached) | `abandoned`.
`second_chance` is meaningful when `status = failed`.
`answered` counts answered **regular** items only (redemption answers never change it, right or wrong).

Session item (answers stripped):
```json
{ "id": 55, "position": 1, "type": "multiple_choice", "is_redemption": false,
  "points": 1, "payload": { ... }, "answered": false }
```
`points`: what a correct answer is worth (1 for most types; bigger puzzles are worth more, see
Challenge payloads). A wrong answer is always 1 mistake.

- `POST /play/sessions` — Body: `category_id`. Server picks items (category subtree, member's
  difficulty range, least-seen first). Target and cap come from settings (default target 10,
  blunder cap 30% → 3). → **201** `{ data: { session: Session, items: SessionItem[] } }`
  (initial batch of `target_points + blunder_cap` items). 403 `category_not_allowed`.
- `GET /play/sessions/{session}` → `{ data: { session, items } }` (own sessions only).
- `POST /play/sessions/{session}/answers` — Body: `session_item_id, response, time_ms`.
  → `{ data: { is_correct: true, correct_response: { ... }, explanation: null | "...",
  points_awarded: 1, session: Session } }`. Answering an already answered item → 409 `item_already_answered`.
  A correct answer earns the item's `points`. Reaching `target_points` → `completed`; reaching `blunder_cap`
  mistakes → `failed`. A `response` that is malformed for the item (e.g. a `choice_id` that is not one
  of the item's choices) → **422** `validation_failed` on `response.choice_id`; it is not counted as a
  mistake. Answering while the session is not in the right state (regular item outside `active`,
  redemption item outside `redemption`) → 409 `session_not_active`.
- `POST /play/sessions/{session}/second-chance` — Body: `method: "free" | "ad"`, `reward_ref?`
  (AdMob reward id, verified server-side in B8). Only when `failed`. Resets `mistakes` to 0,
  status back to `active`, increments `second_chances_used`. → `{ data: { session, items } }`
  (always **all** session items, answered ones included, plus any fresh ones). 403 `second_chance_unavailable`;
  409 `session_not_active` when the session is not `failed`.
- `POST /play/sessions/{session}/redemption` — Only when `failed` and redemption is allowed.
  Status → `redemption`; adds 3 easier items with `is_redemption: true` and returns all session items.
  → `{ data: { session, items } }`. Answer them via `/answers`. All 3 correct → like a second chance
  (status `active`, mistakes 0, `second_chances_used` +1). Any wrong → status `failed` with
  `redemption_available: false`; the round's **unanswered** redemption items are void and are no longer
  listed in any `items` array (answered ones stay). 409 `session_not_active` when not `failed`;
  403 `second_chance_unavailable` when redemption is not allowed or already failed in this session.
- `POST /play/sessions/{session}/abandon` → `{ data: Session }`
- `GET /play/sessions/current` → `{ data: { session, items } | null }` — the member's most recent
  unfinished session (`active`, `failed` or `redemption`), so the app can offer "Continue your game".
  Starting a new session (`POST /play/sessions`) abandons the member's previous unfinished sessions.
  Sessions with no answer for **24 hours** are abandoned automatically (hourly job).

### Warm-up game (FTUE, 2026-12-12)
A very short, easy first game for the onboarding `first_game` step: **2 questions** (setting), so a new
user learns how playing works in a few seconds. It is a normal play session with `mode: "warmup"`; every
other play endpoint works on it unchanged.

**Request** — the existing start endpoint, one new optional field:
```
POST /play/sessions
{ "mode": "warmup" }
```
- `mode`: `"normal"` (default when absent) | `"warmup"`. Any other value → 422 `validation_failed` on `mode`.
- With `mode: "warmup"` the **server picks the category**: `category_id` is not needed and is ignored
  when sent. With `mode: "normal"` (or no `mode`) `category_id` stays required, exactly as before.
- Auth + family needed (same middleware as every `/play/*` route; without a family 409 `no_family`).

**Who may start one:** a member whose `first_game` is **not done yet**: the user's onboarding has no
stored `first_game` **and** the member has no `completed` or `failed` session. Otherwise →
**409 `warmup_unavailable`**. The app then simply opens the normal category picker (no retry).
Starting a warm-up abandons the member's other unfinished sessions, like any new game (so starting it
twice is fine).

**Response** — **201**, the normal shape `{ data: { session: Session, items: SessionItem[] } }`:
- `items`: **exactly N** items, N = setting `play.warmup_items` (default **2**, clamped 1–5; resolved by
  `PolicyResolver` like the other `play.*` settings: age band > tier > global). Never topped up.
- All items are **`multiple_choice`** (1 point each) — no puzzles, no wisdom cards — and **easy**:
  difficulty ≤ `play.warmup_max_difficulty` (default **2**), easiest first, least-seen first.
- Same content rules as a normal session: published items, item age range contains the member's age,
  the member's locale (English only without a translation), category visible for the member's age and
  **not tier-locked** (`category_not_allowed` rules).
- Category: the first slug in the setting `play.warmup_categories` (default
  `["science-nature", "world-geography", "food-world", "our-planet"]`) that the member may play and that
  has ≥ N such items. None fits (e.g. a very young child) → **409 `warmup_unavailable`**.
- Session: `mode: "warmup"`, `target_points: N`, `blunder_cap: N`, `category_id` = the picked category.

**Playing it:** answer with `POST /play/sessions/{id}/answers` as usual (the server checks every
answer). The session becomes **`completed` after the N-th answer, right or wrong** — a warm-up never
goes `failed`, so second chance and redemption do not apply (409 `session_not_active` if called).
`points` = the points of the correct answers (0..N). `abandon`, `GET /play/sessions/{id}` and
`GET /play/sessions/current` work as usual (the current session may be a warm-up; check `mode`).

**What it counts for** — exactly like a normal game: points go to the ledger (the user sees them),
streak, leaderboard, goal progress (the items' category), stats, item history, world unlocks and the
"family activity" notification. Completing it makes `first_game` done (derived, `GET /me/onboarding`).

**Session object** gains `mode` (`"normal"` | `"warmup"`) on **every** session (additive; older
sessions are `"normal"`).

**Errors:** 409 `warmup_unavailable` (first game already done, or no warm-up content fits the member),
422 `validation_failed` (`mode` invalid), plus the usual 401 / 409 `no_family` / 429. An older server
answers 422 on `category_id` (it does not know `mode`): the app falls back to the category picker.

### Family round ("Pass the tablet", contract 2026-12-13)
One device, 2–6 players taking turns: the app says "Sam's turn!", Sam answers a question at **their
own level**, then the device goes to the next player. It ends with a family scoreboard, and every
player's points go into **their own account**. Every plan (in a Classroom the app calls it "Class
round"). The app calls it "Family round" / "Partie en famille".

**How it is built:** a round holds one play session per player with `mode: "family_round"`. Each
answer is scored by the normal answer logic on that player's session, so points, streak,
leaderboard, goals, stats, item history and world unlocks work exactly like a normal game.
Family-round sessions are invisible to the normal play endpoints: they never abandon, and are never
abandoned by, the player's own games; `GET /play/sessions/current` never returns them;
`GET /play/sessions/{id}` and `/answers` on them → 404 for everyone (play them through the round).
They send **no** `family_activity` push (the family was there). They count for `first_game`.

Round:
```json
{ "id": 4, "status": "active", "turns_per_player": 3, "category_id": null,
  "started_by_member_id": 1,
  "current_turn": { "member_id": 7, "round_item_id": 31, "turn": 2, "of": 9 },
  "players": [
    { "member_id": 1, "nickname": "Mom", "avatar": "owl-mom", "theme": "modern",
      "answered": 1, "correct": 1, "points": 1 },
    { "member_id": 7, "nickname": "Sam", "avatar": "fox", "theme": "jungle",
      "answered": 0, "correct": 0, "points": 0 } ],
  "started_at": "...", "completed_at": null }
```
- `status`: `active` | `completed` | `abandoned`. `current_turn` is null unless `active`.
- Turn order: players in the order sent, round-robin (turn 1 = player 1's first item, turn 2 =
  player 2's first item, …). `turn` is 1-based; `of` = players × `turns_per_player`.
- `players[].theme`: the player's unlocked world, else their `default_ui_theme` (the app shows each
  turn in that player's world). `points` = points earned in this round.

Round item (answers stripped, like a session item):
```json
{ "id": 31, "turn": 2, "member_id": 7, "category_id": 4, "type": "multiple_choice", "points": 1,
  "payload": { ... }, "answered": false, "is_correct": null }
```
`is_correct` is set once answered.

**Endpoints** (auth, needs family; `/family-rounds/*`):
- `POST /family-rounds` — start. Body: `players: [{ "member_id": 7, "pin": "5931"? }]` (2 to
  `family_round.max_players` (6), distinct active members of my family; I may or may not play),
  `turns_per_player` (`3` | `5`, default 3), `category_id?` (null or absent = **Mix**).
  - **Who may join, and with what** (same rules as the shared-device picker): me → nothing; an open
    profile (family-plan child or teen without a PIN) → nothing; a family-plan child or teen whose
    PIN an admin set → nothing when **I am an adult admin**, else that player's `pin`; anyone whose
    PIN is self-set (adults, Classroom students) → that player's own `pin` (a parent's PIN never
    stands in for it). A player who needs a PIN but has none (an adult or a Classroom student
    without a PIN) → 409 `pin_setup_required` with `member_id`. A wrong PIN →
    422 `pin_incorrect` with `member_id`, `attempts_left` and `errors["players.N.pin"]`; a lock →
    429 `pin_locked` with `member_id` and `retry_after`. The same per-member lockout as everywhere
    (it counts against the player whose PIN was typed). Players are checked in order; nothing is
    created unless every player passes.
  - **Items:** for each player, `turns_per_player` easy-to-pass **`multiple_choice`** items, chosen
    like a normal session (published, the player's age, locale, difficulty range, least-seen first).
    With `category_id`: from that category's subtree when the player may play it (age and tier) and
    it has enough such items; otherwise (and for Mix) from the categories that player may play,
    one item per category where possible so turns feel varied. No content at all for a player →
    409 `round_content_unavailable` with `member_id`.
  - Starting a round abandons **my** previous active round (not anyone's normal games).
  - → **201** `{ data: { round: Round, items: RoundItem[] } }`. 422 `validation_failed` for a bad body
    (count, duplicates, not an active member, bad `turns_per_player`, unknown `category_id`).
- `GET /family-rounds/current` → `{ data: { round, items } | null }` — my latest `active` round (to
  offer "Continue the family round"). Rounds with no answer for 24 h are abandoned by the hourly job
  (with their sessions).
- `GET /family-rounds/{round}` → `{ data: { round, items } }` — only the member who started it
  (else 404).
- `POST /family-rounds/{round}/answers` — Body: `round_item_id, response, time_ms`. Only the starter.
  The item must be the **current turn** (else 409 `round_turn_mismatch`); round not `active` → 409
  `round_not_active`. Same response validation as play answers (malformed → 422, not counted).
  → `{ data: { is_correct, correct_response, explanation, points_awarded, round: Round } }`. The last
  answer completes the round (`completed_at`), and every player session completes (never `failed`,
  no second chance or redemption).
- `POST /family-rounds/{round}/abandon` — only the starter. Points already earned stay. → `{ data: Round }`.

**Policy** gains `"family_round": { "max_players": 6, "turns_per_player": [3, 5] }` (global setting
`family_round.max_players`, 2–6).

**Constant queries:** start, show and answer are a fixed number of queries whatever the player count.

**New error codes:** `round_content_unavailable` 409 (`member_id`), `round_turn_mismatch` 409,
`round_not_active` 409. `pin_incorrect` / `pin_locked` / `pin_setup_required` gain `member_id` here.

**Built (2026-12-13) — clarifications** (backend; the shapes above are unchanged):
- A round item `id` is the id of that player's session item (the hidden `family_round` session); `GET
  /play/sessions/{id}` and every other `/play/sessions/*` endpoint answer 404 on those sessions, also for the player.
- Start checks in this order: the body (422: `players` 2 to `family_round.max_players`, `players.*.member_id`
  distinct, `turns_per_player` 3 or 5 — `null` or absent = 3, `category_id` an existing category or null) →
  `players.N.member_id` an **active member of my family** (else 422 on that field) → the players in order (PINs) →
  the questions (409 `round_content_unavailable`). Nothing is created before all of them pass. `players.N.pin` is
  a string (`"0042"`, not a number), like the switch's `pin`.
- PINs: "adult admin" = role `admin` with an adult or senior band; the starter never types their own PIN. A `pin`
  sent for a player who needs none is ignored (not checked, never counted). A `pin` not sent (absent, `null` or `""`)
  for a player who needs one → 422 `pin_incorrect` with `member_id`, the **unchanged** `attempts_left` and
  `errors["players.N.pin"]`, never counted as a wrong try (the app cannot always tell who has a PIN: ask for it and
  retry); while that player is locked → 429 `pin_locked` instead. A wrong PIN → 422
  `pin_incorrect` with `member_id`, `attempts_left` and `errors["players.N.pin"]`; a lock → 429 `pin_locked` with
  `member_id`, `retry_after` and the `Retry-After` header. There is no per-device limit here (no device key). The
  PINs of the players **before** the first failing one are checked (a right one resets that member's count, like a
  switch). `pin_setup_required` (409, `member_id`): an adult or Classroom student without a PIN. Other endpoints'
  `pin_*` errors have no `member_id` (unchanged).
- `round_content_unavailable` also when a player has **fewer** fitting questions than `turns_per_player` (not only
  none), so every round has exactly players × `turns_per_player` turns. The first such player (in order) is named.
- Picking, per player: inside their difficulty range, least seen first, then questions up to their default
  difficulty before harder ones, then random; when the range runs dry, the nearest difficulties. "Enough" in the
  chosen category = at least `turns_per_player` fitting questions in its subtree (any difficulty). Mix spreads the
  turns over the top-level categories the player may play (one per category before a second one). English
  questions are used only without a translation in the player's locale (as in a session).
- Round `category_id` is what was asked (null = Mix), also when some players got Mix because the category did not
  fit them.
- Answers are taken one at a time per round (the round is locked). Order of checks: not my round → 404; round not
  `active` → 409 `round_not_active`; `round_item_id` that is not an item of this round → 422 on `round_item_id`;
  any item but the current turn (a later one or an answered one) → 409 `round_turn_mismatch`; malformed `response`
  → 422 (`response.choice_id`), nothing counted. The answer's `round` is the Round object (no `items`).
- `players[].answered` / `correct` / `points` count this round's answers only. A player's session completes after
  their last item (all wrong is fine), so every session is `completed` when the round is; `first_game` counts a
  completed round session, not an abandoned one.
- `POST …/abandon` → `{ data: Round }` (no `items`); its unfinished sessions become `abandoned`; the ledger is
  untouched. 409 `round_not_active` when already completed or abandoned.
- `GET /family-rounds/current`: my latest `active` round (by start). A round I did not start never shows there,
  also when I play in it.
- Hourly job: a round is idle when its last answer (or its start) is older than 24 h; it is abandoned with its
  unfinished sessions. A round's session is never abandoned on its own by the 24 h session rule.
- A member removed after the round started keeps their turns in it (members are checked at the start only).
- Policy `family_round.turns_per_player` is fixed `[3, 5]`; `max_players` is the global setting kept within 2–6.
- Start, show, current and answer are a fixed number of queries for 2–6 players (all PINs in one locked read; a
  reset write only for a PIN owner whose wrong-PIN count was not zero).

### Challenge payloads (`type` → `payload`, `response`, `correct_response`)

| type | payload | response | correct_response |
| --- | --- | --- | --- |
| `multiple_choice` | `{ "question": "Capital of Peru?", "choices": [ { "id": "a", "text": "Lima" }, ... ], "image_url": null }` | `{ "choice_id": "a" }` | `{ "choice_id": "a" }` |
| `wisdom_card` | `{ "card": { "text": "We suffer more in imagination than in reality.", "author": "Seneca", "source": "Letters to Lucilius" }, "question": "What is the main idea?", "choices": [ { "id": "a", "text": "..." } ] }` | `{ "choice_id": "b" }` | `{ "choice_id": "b" }` |
| `sudoku` | `{ "size": 4, "box": [2, 2], "grid": [[0,1,0,0], ...] }` — `size` 4, 6 or 9; `box` = [rows, cols] of a box (4→[2,2], 6→[2,3], 9→[3,3]); 0 = empty | `{ "grid": [[...]] }` (the full grid) | `{ "grid": [[...]] }` (the solution) |
| `math_sprint` | `{ "question": "7 × 8", "answer_format": "integer", "time_limit_ms": 10000 }` — `answer_format`: `integer` \| `decimal` \| `fraction` | `{ "value": "56" }` (string; fractions as `"3/4"`) | `{ "value": "56" }` |
| `word_puzzle` | by `variant`, see below | see below | see below |

**`sudoku`** — solved on the device, verified on submit: correct when the submitted grid keeps
every given and is a valid complete solution. Worth 3 points (4×4), 5 (6×6) or 8 (9×9). A wrong
or incomplete grid is a mistake and `correct_response` shows the solution. The app may check
rows/columns/boxes for duplicates locally (pure Sudoku rules) but never knows the solution.

**`math_sprint`** — generated per session by the server, age-scaled (times tables, mental math,
fractions). "Simplify …" questions accept only the fully reduced fraction (`"7/8"`, not `"14/16"` or `"0.875"`; anything else is a wrong answer, not a 422). Answers may be negative in every format (`"-12"`, `"-0.5"`, `"-3/4"`). Equivalent answers are accepted (`"0.5"` for `"1/2"` when the format allows, `"3/4"` =
`"6/8"`). `time_limit_ms` is **advisory** (a countdown bar; `null` = no timer): answering late
still counts; the app hides the bar when the member has `calm_timers`.

**`word_puzzle`** variants (`payload.variant`):
| variant | payload | response | correct_response | points |
| --- | --- | --- | --- | --- |
| `anagram` | `{ "variant": "anagram", "letters": ["T","A","C"], "hint": "An animal" }` | `{ "word": "cat" }` | `{ "word": "CAT" }` | 1 |
| `missing_letter` | `{ "variant": "missing_letter", "pattern": "EL_PHANT", "hint": null }` (`_` = one missing letter, maybe several) | `{ "word": "elephant" }` | `{ "word": "ELEPHANT" }` | 1 |
| `word_search` | `{ "variant": "word_search", "grid": [["C","A","T"], ...], "words": ["CAT", "DOG"] }` (words run in 8 directions) | `{ "found": [ { "word": "CAT", "start": [0,0], "end": [0,2] } ] }` ([row, col], zero-based) | `{ "found": [ ... ] }` (all placements) | 3 |
Words are compared case-insensitively and Unicode-aware (NFC-normalized, `mb_` case folding, so
French accents work); an anagram accepts any listed valid word made of exactly those letters. A word
search is correct when every word is found at a valid placement; `start`/`end` may be given in
either order (reading direction or reversed).

**Brain games (2026-10-23)** — four more server-generated types (category `brain-games`). Like
Sudoku, the app has what it needs to play (these are skill games, not secrets); the server
verifies the submitted moves and decides correctness and points. Positions are zero-based.

| type | payload | response | correct_response | points |
| --- | --- | --- | --- | --- |
| `memory_match` | `{ "cols": 4, "cards": ["fox","owl","fox","frog",…], "max_attempts": 12 }` — `cards` are face-down positions (row-major), each face is a Clan **kid** avatar key and appears exactly twice; 3–10 pairs by difficulty | `{ "attempts": [[0,2],[1,5],…] }` — every pair of positions the member turned over, in order | `{ "attempts": null, "cards": [ … ] }` | 2 (≤ 6 pairs), 3 (8–10 pairs) |
| `pattern_sequence` | `{ "pads": ["fox","owl","frog","panda"], "sequence": [2,0,3,1,…], "show_ms": 700 }` — 3–6 pads (Clan kid avatar keys); the app plays the sequence (highlight + the pad's sound when sounds are on), then the member repeats it; length 3–9 by difficulty | `{ "input": [2,0,3,1,…] }` | `{ "input": [ …the sequence ] }` | 1 (length ≤ 4), 2 (5–6), 3 (7+) |
| `nonogram` | `{ "rows": 5, "cols": 5, "row_clues": [[1,1],[5],…], "col_clues": [[2],[1,1],…] }` — every puzzle has exactly one solution (checked by the generator); 5×5, 8×8 or 10×10 by difficulty | `{ "grid": [[0,1,…],…] }` (1 = filled) | `{ "grid": [[…]], "title": "A heart" }` (`title` localized; the picture's name, revealed after) | 3 (5×5), 5 (8×8), 8 (10×10) |
| `spot_difference` | `{ "aspect": 1.25, "objects": [ { "id": "o1", "kind": "tree", "x": 0.2, "y": 0.6, "size": 0.18, "color": "green", "flip": false }, … ], "changes": [ { "id": "d1", "object_id": "o3", "change": "missing" \| "color" \| "size" \| "flip", "value": "red" \| 0.12 \| true \| null } ], "max_misses": 5 }` — `x`/`y`/`size` are fractions of the picture width; the app draws `objects` on the left and the same objects with `changes` applied on the right; `kind` is a fixed art key (Clan kid avatar keys plus `tree, sun, cloud, flower, house, ball, star, kite, boat, fish, bird, rock`), `color` a named palette key (`red, orange, yellow, green, blue, purple, pink, brown, white`); 3, 5 or 7 changes by difficulty | `{ "taps": [[0.71,0.22],…] }` — taps on either picture, normalized 0–1 within that picture | `{ "changes": [ …ids ] }` | 2 (3 changes), 3 (5), 5 (7) |

- **memory_match:** correct when replaying `attempts` matches every pair (each attempt = two
  different positions not yet matched) and the number of attempts ≤ `max_attempts`. Otherwise a
  mistake. Malformed attempts (out of range, same position twice, already matched) → 422
  `validation_failed`.
- **pattern_sequence:** correct when `input` equals `sequence` exactly.
- **nonogram:** correct when the grid satisfies every row and column clue (the solution is unique,
  so that is the solution). Wrong size → 422.
- **spot_difference:** all geometry is in **picture-width units**: object `x`, `y`, `size` are
  fractions of the width (the picture is 1 wide and `1 / aspect` tall). A tap `[tx, ty]` is
  normalized 0–1 in each axis, so its position in width units is `(tx, ty / aspect)`. A tap finds a
  change when that point is within the changed object's circle around (`x`, `y`) with radius
  `max(size, changed size) × 0.75`, at least 0.06 (`changed size` only for a `size` change; the
  larger one so the bigger version counts too); when two changes' circles overlap the nearest
  centre wins; each change counts once. Correct when
  every change is found with at most `max_misses` taps that hit nothing; extra taps after the last
  find are ignored. At most 60 taps (422 beyond).
- Difficulty comes from the member's difficulty range like Sudoku; the category's generators set
  the sizes (`database/seeders/data/categories.php`).
- Generator details (informative; the app must not rely on them, only on the payload):
  memory_match `max_attempts` = 2×pairs+2 (difficulty 1–4) or 2×pairs+1; pattern_sequence pads
  3/4/5/6, lengths 3–9, `show_ms` 900→500; nonogram 5×5 (≤5), 8×8 (6–8), 10×10 (9–10), pictures may
  be mirrored, `title` in the member's locale ("A mystery pattern" for the rare random fallback);
  spot_difference aspect 1.25, 8–14 objects, `max_misses` 5 (4 at 9–10), color changes only on props,
  flips only on asymmetric props. An empty pattern `input` is a wrong answer (not 422); a tap on an
  already-found change is neither a find nor a miss. Response caps: `attempts` ≤ 200, `input` ≤ 20,
  `taps` ≤ 60 (422 beyond).

**Level-up puzzles (2026-11-08)** — three more server-generated types, each with its own top-level
category whose four levels take a kid from a first easy round to puzzles that challenge adults.
Same rules as the brain games: the app gets what it needs to play (skill games, not secrets), the
server verifies the submitted moves and decides correctness and points. Positions are zero-based,
`[row, col]`.

| category (icon) | type | levels (children, difficulty) |
| --- | --- | --- |
| `cross-math` Cross Math / Maths croisés (`crossmath`), min age 6 | `cross_math` | `cross-math-starter` Starter / Débutant 1–3 · `cross-math-explorer` Explorer / Explorateur 4–6 · `cross-math-expert` Expert 7–8 (min age 8) · `cross-math-master` Master / Maître 9–10 (min age 10) |
| `mazes` Mazes / Labyrinthes (`maze`), min age 4 | `maze` | `mazes-starter` … `mazes-master` (same names, ranges and ages) |
| `code-breaker` Code Breaker / Casse-code (`lock`), min age 6 | `code_breaker` | `code-breaker-starter` … `code-breaker-master` (same names, ranges and ages) |

The three categories go at the end of the top-level order (after Life Skills), so the free tier is
unchanged (first 3 top-level categories). Difficulty is chosen like Sudoku: the member's difficulty
range intersected with the level's range.

| type | payload | response | correct_response | points |
| --- | --- | --- | --- | --- |
| `cross_math` | `{ "rows": 5, "cols": 5, "cells": [[4,"+","?","=",9],["-",null,"*",null,"-"],…], "bank": [3,5,6] }` — `cells` row-major; a cell is a number (given), `"?"` (a blank to fill), an operator `"+"`, `"-"`, `"*"`, `"/"`, `"="`, or `null` (empty square). The app shows `*` as ×, `/` as ÷. `bank` = the numbers to place, one per blank, sorted ascending (may repeat) | `{ "fills": [[0,2,5],…] }` — `[row, col, value]` per blank | `{ "fills": [ …the generator's solution ] }` | 2 (difficulty 1–3), 3 (4–6), 5 (7–8), 8 (9–10) |
| `maze` | `{ "rows": 8, "cols": 8, "cells": [[9,5,3,…],…], "start": [0,0], "goal": [7,7], "stars": [[2,5],…] }` — `cells[r][c]` is a wall bitmask: 1 north, 2 east, 4 south, 8 west (outer border always walled; neighbours agree). Perfect maze: exactly one route between any two cells. `stars` (0–4) must all be collected | `{ "path": [[0,0],[0,1],[1,1],…] }` — every cell the member walked through, in order, revisits allowed | `{ "path": [ …a shortest route through all stars ] }` | 1 (≤ 7×7), 2 (8–10), 3 (11–12), 5 (14+) |
| `code_breaker` | `{ "pegs": ["fox","owl","frog","panda"], "length": 3, "repeats": false, "max_guesses": 10, "code": [2,0,3] }` — `pegs` are Clan **kid** avatar keys (4–8); `code` = indices into `pegs`, distinct when `repeats` is false. The app scores every guess itself (feedback below) | `{ "guesses": [[0,1,2],[2,0,1],…] }` — every guess, in order (indices into `pegs`) | `{ "guesses": null, "code": [ … ] }` | 2 (length 3), 3 (length 4), 5 (length 5) |

- **cross_math:** the grid is a lattice: numbers on even rows and even columns, operators and `=`
  between them, `null` on odd row + odd column. Every even row and every even column is one
  equation, `a op b = c` (5×5 cells, difficulty 1–6) or `a op b op c = d` (7×7 cells, 7–10),
  evaluated with normal precedence (× and ÷ before + and −, then left to right). Every number in
  the grid (given, blank, result and any intermediate value) is a whole number from 0 up to the
  level's maximum; every division is exact and never by 0. Correct when every blank is filled,
  the filled values are exactly the `bank` (same multiset) and every equation holds — any
  arrangement that does is correct, even if it differs from the generator's. Fewer fills than
  blanks → wrong answer. A fill on a cell that is not `"?"`, out of range, the same cell twice, or
  more fills than blanks → 422 `validation_failed`.
  Generator (informative): 1: + only, ≤ 10, 3 blanks · 2: + −, ≤ 10, 4 · 3: + −, ≤ 20, 5 ·
  4: + − ×, ≤ 20, 5 · 5: + − ×, ≤ 50, 6 · 6: + − × ÷, ≤ 50, 7 · 7: 7×7, + −, ≤ 50, 8 ·
  8: 7×7, + − ×, ≤ 100, 10 · 9: 7×7, + − × ÷, ≤ 100, 12 · 10: 7×7, + − × ÷, ≤ 200, 14.
  The generator only emits puzzles where blanks can be deduced (it checks the solution count of
  the blank arrangement and keeps the puzzle when it is unique).
- **maze:** `path[0]` must equal `start`; each next cell must be an orthogonal neighbour with no
  wall between them. Correct when the path ends on `goal` and has visited every star. A path that
  stops early is a wrong answer. Not starting at `start`, a step through a wall or to a
  non-neighbour, a cell out of range, or more than `rows × cols × 4` entries → 422.
  Generator (informative): square mazes 5, 6, 7, 8, 9, 10, 11, 12, 14, 16 for difficulty 1–10;
  stars 0 (1–4), 1 (5), 2 (6), 3 (7–8), 4 (9–10); `start` top-left, `goal` the cell farthest from
  `start`.
- **code_breaker:** feedback for a guess (standard Mastermind): `exact` = positions where guess and
  code agree; `near` = (for each peg, min(count in guess, count in code)) summed, minus `exact`.
  Correct when a guess equals `code` within `max_guesses`. Each guess must have `length` entries,
  each `0 ≤ i < pegs.length` (repeats allowed in a guess even when the code has none); more than
  `max_guesses` guesses, or any guess after the one that matched → 422. Not solved → wrong answer.
  Generator (informative): (length, pegs, repeats, max_guesses) = 1: 3,4,no,10 · 2: 3,5,no,10 ·
  3: 4,4,no,10 · 4: 4,5,no,10 · 5: 4,6,no,10 · 6: 4,6,yes,10 · 7: 5,6,no,10 · 8: 5,7,yes,10 ·
  9: 5,8,yes,10 · 10: 5,8,yes,8.

**Sessions and generated items:** Sudoku and Math Sprint items are generated by the server from a
seed when a session starts (they are not content rows); the API shape is the same, and an
item's payload never changes once generated (re-fetching the session returns the same payload). A session in a
category with big puzzles still uses `target_points` (e.g. two 9×9 Sudokus reach 10 points); the
server sizes the initial batch so the target is reachable within the blunder cap.

### Leaderboard
- `GET /family/leaderboard?period=today|week|month|all` (default `week`, computed in the family's
  timezone from the points ledger) →
```json
{ "data": { "period": "week", "starts_at": "...", "ends_at": "...", "team_total": 57,
  "entries": [ { "member_id": 7, "nickname": "Sam", "avatar": "fox", "points": 23, "rank": 1 } ] } }
```
  Goal-plan leaderboards are under Goals below.

### Goals (B6)
A **goal plan** is what an admin configures; a **goal period** is one concrete window (a day, week
or month in the family's timezone). Progress is computed from the points ledger: points earned
inside the period window, in categories within the plan's scopes (a scope includes its subtree),
by the plan's members. One answer can count toward several plans.

GoalPlan:
```json
{ "id": 2, "name": "Pizza Friday", "mode": "cooperation", "period_type": "weekly",
  "target_points": 100, "reward_text": "Pizza night!", "starts_on": "2026-10-12", "ends_on": null,
  "is_active": true,
  "scopes": [ { "category_id": 4, "name": "World Geography" } ],
  "members": [ { "member_id": 7, "nickname": "Sam", "avatar": "fox", "target_override": 20 } ],
  "current_period": GoalProgress | null }
```
- 2026-11-11 additions (see the changelog):
  - `"everyone": true|false`: the team is the whole family. A member who joins later, or who is
    added later, joins every `everyone` plan of the family automatically. They get
    `target_override: null` and are added to the open period too, with target `target_points`.
    Only points earned after they joined count, because the ledger only has those.
    With `false`, `members` is the hand-picked list and newcomers are not added.
  - `"all_categories": true|false`: when `true`, points in **any** category count, and `scopes` is `[]`.
- `mode`: `competition` (members ranked; each member's target is `target_override ?? target_points`;
  the top scorer wins the reward) | `cooperation` (team total vs `target_points`).
- `period_type`: `daily` | `weekly` (weeks start Monday) | `monthly`.
- Policy gains `limits.max_active_goals` (free tier `1`, family `null` = unlimited).

GoalProgress:
```json
{ "period_id": 31, "starts_at": "...", "ends_at": "...", "status": "open",
  "team_total": 57, "target_points": 100, "reached": false,
  "entries": [ { "member_id": 7, "nickname": "Sam", "avatar": "fox", "points": 23,
                 "target": 20, "reached": true, "rank": 1 } ] }
```
`status`: `open` | `closed`. `entries` sorted by `rank` (ties share a rank). `starts_at` is inclusive,
`ends_at` **exclusive** (UTC instants of the family-timezone boundaries). The first period of a plan
starts at `starts_on` (so it can be shorter than a full week/month); the last ends after `ends_on`.
- `reached` (top level) is the **cooperation** result: team total ≥ `target_points`. In competition
  mode use each entry's `reached` (points ≥ that member's `target`); the top-level value there is just
  "at least one member reached their target".
- `target` per entry = the member's `target_override ?? target_points`, snapshotted when the period
  opened (plan edits apply from the next period).

- `GET /goals` (needs family) → `{ data: GoalPlan[] }` active plans first, each with `current_period`.
- `GET /goals/{plan}` → `{ data: GoalPlan }`
- `POST /goals` (admin) — Body: `name, mode, period_type, target_points (1–10000), reward_text?,
  starts_on (date, ≥ today in family tz), ends_on?, all_categories? (bool, default false),
  category_ids (≥1, top-level or sub-scope; required unless `all_categories` is true, then it must
  be absent or empty), everyone? (bool), members? ([{ member_id, target_override? }])`.
  - `everyone` defaults to `true` when `members` is absent.
  - With `everyone: true`, `members` may still be sent, but **only** to set `target_override`s.
    Every active member is on the team anyway.
  - With `everyone: false`, `members` (≥ 1) is the team.
  → **201** `{ data: GoalPlan }`. 403 `goal_limit_reached`; 403 `category_not_allowed` for locked categories.
- `PATCH /goals/{plan}` (admin) — same fields, all optional, plus `is_active`. Changes apply from the
  next period; the open period keeps its target. → `{ data: GoalPlan }`
  Exception: switching `everyone` to `true` adds the missing active members to the plan and to the
  open period immediately.
- `DELETE /goals/{plan}` (admin) → 204. Soft delete: the plan disappears from `GET /goals` and `GET /goals/{plan}` (404); its periods and ledger history are kept in the database. Pausing is `PATCH is_active: false` (stays listed).
- `GET /goals/{plan}/history?page=1` → closed periods, newest first, 20 per page:
```json
{ "data": [ { "period_id": 30, "starts_at": "...", "ends_at": "...", "status": "closed",
              "team_total": 112, "target_points": 100, "reached": true,
              "winner_member_ids": [7], "entries": [ ... ] } ],
  "meta": { "current_page": 1, "last_page": 3 } }
```
  `winner_member_ids`: competition → top rank (only members with more than 0 points; ties all win);
  cooperation → every plan member when `reached`, else `[]`.
- A scheduled job closes ended periods (writes `result`), opens the next one, and dispatches
  `PeriodClosed` / `GoalReached`.

### Plans and tiers (B12, 2026-11-20)
`tier` (Family, Policy, Subscription) is one of `free`, `family`, `big_clan`, `classroom`. Clients
must treat an unknown value like a paid plan named by `tier`, and never crash on it. Paid tiers
rank `family` < `big_clan` < `classroom`.

| Setting | free | family | big_clan | classroom |
|---|---|---|---|---|
| `limits.max_members` | 2 | 6 | 12 | 37 |
| `limits.max_adults` | null | null | null | 2 |
| `limits.max_categories` | 3 | 100 | 100 | 100 |
| `limits.max_active_goals` | 1 | null | null | null |
| `second_chance.free_per_day` | 0 | 3 | 3 | 3 |
| `ads.enabled` | true | false | false | false |
| `chat.retention_days` | 7 | 365 | 365 | 365 |

- **Owner ages (2026-11-20, changed 2026-11-21):** the minimum age is **18 for every plan**. Two
  global settings, read through the PolicyResolver, both **18**; they stay separate so either can
  be changed later without code.
  - `family.owner_min_age` = **18**: creating a family on any plan (`POST /families`) and self
    sign-up (`POST /auth/register`, social sign-up and social sign-in). Younger → 403
    `owner_too_young` with `"min_age": 18` on `POST /families`, 422 on sign-up, 403 `forbidden`
    on social sign-in or linking for an existing (invited) teen.
  - `classroom.owner_min_age` = **18**: the **family owner** (the teacher) of a Classroom; not the
    buyer — an adult admin may buy Classroom when the owner is 18+. While both settings are 18,
    this only catches an owner whose family was created before the rule (or a younger value of
    `family.owner_min_age`).
    - `GET /family/web-checkout/availability?tier=classroom` → 403 `owner_too_young`
      `{ "message": "...", "code": "owner_too_young", "min_age": 18 }` when the owner is younger.
    - Website: `POST /web/subscribe` with `tier=classroom` still shows the same "check your email"
      page; the email explains instead of sending a link (reason `owner_too_young`). An emailed
      Classroom link opened after that → the "can't subscribe" page with HTTP 403. No Paddle
      transaction is created.
    - **Store purchases (RevenueCat) are not refused**: the payment has already happened when the
      webhook arrives, so the webhook still grants `classroom`. The app must hide Classroom when
      the owner is too young (`GET /pricing` `min_owner_age`).
  - A user without birth data counts as an adult (unknown age → adult band, as everywhere).
  - `owner_too_young` bodies always carry `min_age` (int).
- **The `family_plan` world unlock** now means *any paid plan*: `family`, `big_clan` or
  `classroom`, active, trial or grace. The key is unchanged.
- **RevenueCat entitlements** are `family`, `big_clan` and `classroom`, one per tier, configured
  in the server as an entitlement → tier map.
  - With several active entitlements, the family gets the highest-ranked tier.
  - Events that carry none of the three entitlements are `ignored`.
  - `subscriptions.entitlement` stores the entitlement id.
- **Store product ids** follow `brainyclan_{tier}_{monthly|6months|annual}`, for example
  `brainyclan_big_clan_annual`. Each tier's products belong to its own entitlement.
- **RevenueCat offerings** have the identifiers `family`, `big_clan` and `classroom`. The
  *current* offering is `family`. The app reads `offerings.all[tier]`.
- **Changing tier:** store plans change tier inside the store. On the App Store all products are
  in one subscription group; on Google Play the app passes the old product for a plan change.
  Web (Paddle) plans change tier by cancelling and buying again, for now.
  `subscription_exists` (409) still blocks buying a plan from a second source.
- **`GET /family/subscription`:** `tier` is the entitled tier. The new
  `"entitlement": "big_clan" | null` field is the entitlement behind it.
- **`GET /pricing` (public) has a new shape:**
```json
{ "data": { "currency": "USD", "tiers": [
  { "id": "family", "members": 6, "min_owner_age": null, "highlighted": true, "available": true,
    "plans": [ { "id": "annual", "price": "49.99", "per_month": "4.17", "saving_percent": 40,
                 "trial_days": 7, "highlighted": true }, … ] },
  { "id": "big_clan", … }, { "id": "classroom", … } ] } }
```
  - `available` is false when web checkout isn't configured for that tier, meaning Paddle
    doesn't have all 3 prices for it.
  - `members` is that tier's `limits.max_members`.
  - `min_owner_age` (int | null, 2026-11-20): the family owner's minimum age for that tier —
    `classroom.owner_min_age` (18) for `classroom`, `null` for `family` and `big_clan` (only the
    general `family.owner_min_age`, 18, applies).
- **Web subscribe:**
  - `POST /web/subscribe` gains `tier` (`family` | `big_clan` | `classroom`, default `family`).
  - The page accepts `?tier=…&plan=…`.
  - The emailed link and Paddle transaction use that tier's price.
- **Paddle:**
  - Price ids are configured per tier and period: env `PADDLE_PRICE_{FAMILY|BIG_CLAN|CLASSROOM}_{MONTHLY|SEMIANNUAL|ANNUAL}`.
    The old `PADDLE_PRICE_MONTHLY|SEMIANNUAL|ANNUAL` still work as the Family prices.
  - Webhooks map the price → (tier, period). An unknown price is `ignored`.
- **In-app web-checkout link:**
  - `GET /family/web-checkout/availability?storefront=USA&tier=big_clan` takes `tier`
    (default `family`).
  - `url` carries `tier` and `plan=annual`.
- **Downgrades:** members over a smaller plan's limits keep their data. Limits apply to new
  members, goals and categories only (as before).

### Billing, push and notifications (B8)
**Subscriptions** are bought in the app through RevenueCat (F6); the server learns about them only
from RevenueCat webhooks and never trusts the app for the tier.
- RevenueCat `app_user_id` = `family-{family_id}` (one entitlement per family; the paying adult's
  purchase upgrades the whole family). Entitlement id `family`.
- `POST /api/v1/webhooks/revenuecat` (public, no Sanctum auth; `Authorization: Bearer <REVENUECAT_WEBHOOK_SECRET>`)
  — idempotent by `event.id` (`webhook_events`); updates `subscriptions` and the family's `tier`
  (`family` while the entitlement is active incl. grace period, else `free`). → 200 (also for
  duplicates and ignored event types) with `{ "data": { "event_id": "...", "outcome": "applied" | "ignored" | "stale" | "duplicate" } }`,
  401 on a wrong secret, 422 when `event.id` / `event.type` are missing.
- `GET /family/subscription` (admin) → `{ "data": { "tier": "family", "status": "active" | "grace" |
  "expired" | "none", "store": "app_store" | "play_store" | "stripe" | null, "product_id": "...",
  "expires_at": "...", "will_renew": true, "revenuecat_app_user_id": "family-1" } }`.
  The app passes `revenuecat_app_user_id` to `Purchases.logIn()`. Only adult admins see the paywall
  (`policy.purchases_allowed` and role `admin`). After a purchase the app polls
  `GET /family/subscription` (and refetches `/me`) for up to ~30 s until the webhook has switched the
  tier — the app never sets the tier itself.
- `POST /family/subscription/sync` (admin) — asks the server to fetch the subscriber from the
  RevenueCat REST API now (when `REVENUECAT_API_KEY` is configured) and apply it, for a faster tier
  switch after purchase/restore. → `{ data: Subscription }` (same shape as GET); without a key it
  just returns the current state.
- Family members over the free limits keep their data when a subscription ends; limits apply to
  new members/goals/categories only.

**Web checkout (Paddle) and pricing (B10, 2026-10-24)** — Paddle is the merchant of record (it
sells, collects and remits sales tax/VAT). A family has at most one active plan from one source.
- Plans: `monthly`, `semiannual`, `annual` (Family plan). `GET /pricing` (public; for the website)
  → `{ "data": { "currency": "USD", "plans": [ { "id": "annual", "price": "49.99", "per_month": "4.17",
  "saving_percent": 40, "trial_days": 7, "highlighted": true }, … ] } }` (`?currency=CAD` for CAD;
  values from server config, mirroring the store/Paddle prices). The app shows store prices from the
  RevenueCat offering instead.
- **Website subscribe flow (no password on the web):** `POST /web/subscribe` (website form, CSRF,
  throttled 5/h per IP and 3/h per email) with `email, plan, code?` → always the same "check your
  email" page. If the email belongs to an adult admin of a family with purchases allowed, no active
  store plan and no active Paddle plan, the server emails a one-time link (signed token, 30 min)
  to `GET /subscribe/checkout?token=…`, which creates the Paddle transaction (`custom_data`:
  `family_id`, `affiliate_code` if any) and redirects to Paddle's hosted checkout; after paying,
  Paddle returns to `/subscribe/thanks`. Otherwise the email explains why (e.g. "your plan is
  managed in the App Store"). Without Paddle keys configured the form shows "coming soon".
- **In-app link (only where the server allows it):** `GET /family/web-checkout/availability?storefront=USA`
  (admin) → `{ "data": { "link_allowed": false, "url": null } }`. `storefront` is the store
  country the app reads from StoreKit / Play Billing (ISO 3166-1 alpha-3). `link_allowed` is true
  only for storefronts in the server config `billing.web_checkout.link_storefronts` (**empty by
  default**; Moe enables e.g. `USA` after re-checking the store rules) and when the family could
  buy; `url` then points to `https://brainyclan.com/subscribe?plan=annual&src=app`. The app shows
  no web prices or links when `link_allowed` is false.
- `POST /api/v1/webhooks/paddle` (public; `Paddle-Signature` HMAC verified with
  `PADDLE_WEBHOOK_SECRET`, 5-minute timestamp tolerance) — idempotent by `event_id`
  (`webhook_events`); handles `subscription.created|activated|updated|past_due|paused|resumed|canceled`,
  `transaction.completed`, `adjustment.created|updated` (refunds/chargebacks). Maps to the same
  subscription states and family tier as RevenueCat (`past_due` → grace). → 200 `{ data: { event_id,
  outcome } }`; 401 bad signature.
- `GET /family/subscription` gains `"store": "paddle"`; `POST /family/subscription/manage-link`
  (admin) → `{ "data": { "url": "…" } }` — a Paddle customer-portal link for `paddle` plans,
  the store's subscription page URL for store plans (the app opens it).
- Errors: 409 `subscription_exists` (trying to buy a second plan), 503 `web_checkout_unavailable`
  (Paddle not configured).

**Referral / affiliate codes (B10)** — influencers get codes; commissions are computed on the
server from RevenueCat and Paddle revenue events (admin-only reports; no public API).
- `POST /family/referral-code` (admin) — Body `{ code }` (case-insensitive, letters/digits/dash,
  ≤ 20). Sets the family's referral code once, before its first paid transaction. → 200
  `{ "data": { "code": "MAYA", "source": "code" } }`; 422 `referral_code_invalid` (unknown or
  inactive), 409 `referral_code_locked` (already set, or the family already paid).
- The Family object gains `"referral_code": "MAYA" | null` — the real value only for family admins (`null` for other members), wherever the Family object is returned (e.g. `GET /family`, `/me`).
- Website `/r/{code}`: the landing page with a "Code MAYA" banner, store badges (and the store
  offer-code hint if the code has one) and the subscribe form pre-filled with the code; unknown
  codes show the normal page. No cookies, no fingerprinting.
- Store offer codes (Apple Offer Codes, Google Play promo codes) mapped to an affiliate code in the
  admin: a RevenueCat event carrying that offer code attributes the family (`source: offer_code`) if
  it has no code yet. Paddle checkouts carry `affiliate_code` (`source: web_checkout`).

**Rewarded ads:** (free tier, only when `policy.second_chance.ad_allowed`; never for children)
- The app generates a random `reward_ref` (UUID v4) before showing the rewarded ad and passes it to
  AdMob as server-side-verification custom data: `custom_data = "<reward_ref>:<session_id>"`, `user_id`
  = the member id. AdMob calls `GET /api/v1/webhooks/admob-ssv` (public) with the signed callback;
  the server verifies the ECDSA signature against Google's published keys
  (`https://www.gstatic.com/admob/reward/verifier-keys.json`, cached), stores the reward
  (`transaction_id` unique; `reward_ref`, session, member from the custom data) → 200
  `{ data: { transaction_id, outcome: "stored" | "duplicate" | "ignored" } }` (`ignored`: no usable
  custom data, e.g. AdMob's "Verify URL" test); 400 `ssv_signature_invalid`.
- After the ad is closed with the reward earned, the app calls
  `POST /play/sessions/{session}/second-chance` with `method: "ad", reward_ref` (422 without `reward_ref`). The reward must exist,
  belong to that member and session, and be unused (single use). If AdMob's callback hasn't arrived
  yet → **409 `ad_reward_pending`** (the app retries every 2 s for up to ~20 s, then shows an error);
  an unknown-after-timeout, used or foreign `reward_ref` → 403 `second_chance_unavailable`.

**Push notifications** (Expo push service):
- `PUT /me/push-token` (auth) — Body: `token` (Expo push token `ExponentPushToken[...]`), `platform`.
  Stored on the current device (and removed from any other device that had it). → 204; 422 when the token has no device. `DELETE /me/push-token` → 204 (also cleared on logout).
- `GET /me/notification-preferences` (auth, needs family) → `{ "data": { "types": { "goal_reached": true,
  "period_closed": true, "family_activity": true, "daily_reminder": false, "family_chat": true, "family_chat_report": true }, "quiet_from": "20:00",
  "quiet_to": "07:30", "reminder_time": "17:00" } }` (times in the family timezone; children default
  to quiet hours 19:30–07:30, everyone else 21:30–07:00; `quiet_from`/`quiet_to` both `null` = no quiet
  hours, only one of them → 422). `PATCH /me/notification-preferences` — same shape, all optional.
  Admins may also `GET` / `PATCH /family/members/{member}/notification-preferences` (e.g. children's quiet hours).
- Sent by the server (queued; never during quiet hours: delayed until quiet hours end, dropped
  when older than 12 h): `goal_reached` (cooperation target reached / race winner), `period_closed` (results),
  `family_activity` (a member finished a session, max 1 per member per hour, not to themself),
  `daily_reminder` (at `reminder_time` if the member hasn't played today). Push `data`:
  `{ "type": "goal_reached", "goal_id": 2, "period_id": 31 }` (goal types carry `goal_id` + `period_id`;
  `family_activity`: `{ type, member_id, session_id }`; `daily_reminder`: `{ type }`) so the app can deep-link.
  Push title/body are in the recipient's `locale` (en/fr; other locales get English), for every push type.

### Family chat (2026-10-23)
One group chat per family; only that family's active members can read or write it (every other
caller gets 404 — staff included: the admin panel never shows message text). Plain text with
emoji; no HTML, Markdown, links preview, images or attachments. Unlike other family endpoints, a
signed-in user without an active family membership gets **404 `not_found`** here (not 409 `no_family`).

**Message**
```json
{ "id": 812, "member_id": 7, "nickname": "Sam", "avatar": "fox", "body": "We won! 🎉",
  "deleted": false, "client_id": "6f1c…", "created_at": "2026-10-23T18:02:11Z", "reported": false }
```
- `body` is `null` when `deleted` is true (the app shows "Message deleted"). `nickname`/`avatar`
  are the author's current values; an author who left the family shows as "Former member"
  (`member_id` null, `nickname` "Former member" / "Ancien membre" in the viewer's locale, `avatar` null).
- `body`: 1–1000 characters after trimming — **characters = Unicode code points** (JS: `[...text].length`,
  not `text.length`; an emoji ZWJ sequence counts as several) — stored and returned as plain UTF-8 text (utf8mb4; any
  emoji). The server normalizes it (NFC), turns `\r\n`/`\r` into `\n`, removes control characters except `\n`, collapses more
  than 2 consecutive empty lines and rejects text that is empty after that (422). It never parses
  or renders it; **clients must render it as plain text** (never as HTML/Markdown, never inject it
  into a WebView or `innerHTML`).
- Stored encrypted at rest (application key); never written to logs, Sentry or the activity log.

**Endpoints** (auth, needs family; `chat_enabled` member required, else 403 `chat_disabled`)
- `GET /family/chat/messages?before=<id>&after=<id>&limit=50` (limit ≤ 100) → newest first for
  `before`/none, oldest first for `after` (polling):
  `{ "data": [Message], "meta": { "has_more": true, "retention_days": 7, "last_read_id": 790, "unread": 3 } }`.
  `before` and `after` together, or `limit` > 100 → 422. Messages past retention are never returned, even
  before the hourly job deletes them. `unread` counts other members' not-deleted messages after `last_read_id`.
- `POST /family/chat/messages` — Body `{ body, client_id }` (`client_id`: a UUID the app makes per
  message; re-sending the same `client_id` returns the existing message with 200 instead of 201, so
  retries never duplicate). → **201** `{ data: Message }`. Rate limit 20 messages/min per member
  (429 `rate_limited`).
- `DELETE /family/chat/messages/{id}` — the author, or a family admin, deletes a message (it stays
  as a tombstone). → 204. Others → 403 `forbidden`; another family's id → 404.
- `POST /family/chat/read` — Body `{ last_read_id }` (only moves forward; capped at the family's newest message id). → 204.
- `POST /family/chat/messages/{id}/report` (2026-10-24; Apple guideline 1.2) — any member with chat
  enabled reports another member's message → 204 (idempotent per reporter and message; own messages
  → 422; another family's id → 404). The report goes **only to the family's admins** (never to staff
  — chats stay family-only): a push `family_chat_report` ("Sam reported a message in the family
  chat", no message text; `data { type, message_id }`; normal preference and quiet-hours rules,
  preference key `family_chat_report`, default on, admins only) and the
  message gains `"reported": true` for admins (other members always see `false`). Admins then delete
  the message or turn chat off for that member (existing tools). Rate limit 10 reports/hour per member.
- `GET /family/chat/unread` → `{ "data": { "unread": 3 } }` (cheap; the app polls it for the tab badge).

**Reactions (2026-11-11).** Message gains a `reactions` field:
```json
"reactions": [ { "key": "heart", "count": 2, "mine": true, "member_ids": [7, 3] } ]
```
- The set is fixed: `heart` ❤️, `thumbs_up` 👍, `laugh` 😂, `wow` 😮, `party` 🎉, `star` ⭐.
  It is in this order, and only keys with a count above 0 are listed.
- `member_ids` is in reaction order. A member who left the family is not listed, and their
  reactions are not counted either.
- The app maps keys to emoji. Unknown keys are skipped.
- A deleted message has `reactions: []`, and its reactions are removed.

Endpoints:
- `PUT /family/chat/messages/{id}/reaction` — Body `{ "key": "heart" }`.
  - Sets the caller's single reaction on the message, replacing any earlier one.
  - → `{ data: Message }`.
  - 422 for an unknown key or a deleted message; another family's id → 404.
  - Reacting to your own message is allowed.
- `DELETE /family/chat/messages/{id}/reaction` → `{ data: Message }`. Idempotent: no reaction → 200.
- Rate limit for both: 60/min per member (429 `rate_limited`).
- Reactions send **no push** and do not change `unread`.
- `GET /family/chat/reactions?since=<cursor>` — reaction changes for polling.
  - → `{ "data": [ { "message_id": 812, "reactions": [ … ] } ], "meta": { "cursor": "…" } }`
  - Lists the messages whose reactions changed after `cursor`, including removals and changes on
    messages that were deleted since.
  - At most 200 rows, oldest change first. Call again with the new cursor until `data` is shorter than 200.
  - Without `since` → `data: []` and the current cursor. The app takes it when it loads the first page.
  - `cursor` is an opaque string; 422 when it is malformed.
  - Messages past retention are never listed.
- The app polls this together with `after`, every ~4 s while the chat is open.
- The app polls `after` every ~4 s while the chat screen is open and the unread count every ~60 s
  otherwise (plus a push). Real-time sockets may replace polling later without changing these shapes.

**Chat safety (B12 step 2, 2026-11-20)**
- **Profanity filter (every plan):**
  - The Family object gains `"chat_filter": true` (default `true`); a family admin changes it with `PATCH /family { chat_filter }`.
  - When it is on, the server masks blocked words in `body` before storing it: every letter of a
    match becomes `★`, so the length stays the same. The original text is never stored.
  - **What counts as a match:**
    - A whole word (or a listed phrase), case-insensitive and accent-insensitive.
    - Common disguises count too: `@→a`, `4→a`, `3→e`, `1/!→i`, `0→o`, `$/5→s`, `7→t`, letters
      repeated 3 or more times, and separators inside a word (`f.u.c.k`).
    - Never a substring inside a longer harmless word, so "class", "Scunthorpe" and "assassin" pass.
  - Word lists for English and French live on the server as data files, and both languages
    always apply. Staff maintain them in the repo, not in the admin.
  - The Message object gains `"filtered": true|false`, which is true when masking changed the
    body. The app tells the sender "Some words were hidden".
  - Masked messages still count, still notify, and still go through report and delete as usual.
  - Turning the filter off affects new messages only.
- **Chat modes (Classroom):**
  - The Family object gains `"chat_mode": "normal" | "announcements" | "off"` (default `normal`).
    `PATCH /family { chat_mode }` (admin) is allowed only when `policy.chat.modes_allowed` is true.
    Otherwise it is 403 `plan_required`.
  - Policy `chat` gains `"modes_allowed"`: the tier setting `chat.modes_allowed`, true for `classroom` only.
  - The **effective** mode is `normal` whenever `modes_allowed` is false, for example after a
    downgrade. The stored value is kept for a later upgrade. `chat_mode` on the Family object is
    always the effective mode.
  - **`announcements`:**
    - Only family admins (the teacher and co-teacher) post.
    - Other members still read, react and report. When they post, they get 403 `chat_read_only`.
    - Pushes work as usual.
  - **`off`:**
    - Every chat endpoint returns 403 `chat_off` for everyone, admins included.
    - `GET /family/chat/unread` returns `{ unread: 0 }` instead.
    - No pushes go out. The app hides the Chat tab.
    - Admins turn chat back on in the family settings.
  - Per-member `chat_enabled` still applies on top of the mode.
- New error codes: `plan_required` (403, "this needs a different plan"), `chat_read_only` (403) and `chat_off` (403).

**Retention:** messages older than the family's `policy.chat.retention_days` are deleted for good
(hourly job): **free 7 days, Family plan 365 days** (tier settings). After a downgrade the shorter
period applies from the next run (the app warns the admin on the paywall/chat screen). Account
deletion erases that user's messages; removing a member keeps their messages as "Former member"
until retention removes them; deleting the family deletes the chat. `/me/export` includes the
user's own messages that still exist.

**Members and policy:** Member gains `chat_enabled` (bool, default true); a family admin turns it
off/on for any member via `PATCH /family/members/{member}` (`chat_enabled`). Policy gains
`"chat": { "retention_days": 7 }`. A member with chat off neither reads nor posts (403
`chat_disabled`) and gets no chat pushes.

**Push:** new notification type `family_chat` (preference key, default on; quiet hours apply; at
most 1 push per member per 2 minutes, collapsed). The push **never contains message text** (it goes
through Expo/Apple/Google): title "Brainy Clan", body "Sam sent a message" (localized), `data`
`{ "type": "family_chat", "message_id": 812 }`.

### Classroom tools (B12 step 3, contract 2026-11-20; built 2026-11-21)
Classroom is a family whose `tier` is `classroom`. The family `name` is the class name. Family
admins are the teachers. Everything here returns 403 `plan_required` on any other tier, unless a
rule below says otherwise.

**Adult seats (every tier, built 2026-11-20):**
- Policy `limits` gains `"max_adults"` (tier setting `limits.max_adults`): `null` (unlimited) for
  free, family and big_clan, and **2** for classroom.
- An adult is a member whose age band has `purchases_allowed`, i.e. adult or senior.
- `POST /family/invites` for an adult, when active adults plus pending adult invites are already
  at or over the limit, returns 403 `adult_limit_reached`.
- Members over the limit after a plan change keep their seats; the limit applies to new invites only.
- **Admins must be adults (every tier):**
  - `PATCH /family/members/{member}` with `role: admin` for a child or teen returns 422 on `role`.
  - Existing child admins are left as they are; this is checked on change only.

**Consent statement:**
- `GET /legal` gains `classroom_consent: { version, text_url }`.
- `POST /family/classroom/consent` (admin, classroom) — Body `{ version }` → 200 `{ data: Family }`.
  It is stored per user: user, version and time, with the IP hashed like the other consents.
- A stale `version` → 422.
- The page `/legal/classroom` (en and fr) holds the statement and the Classroom terms. **Draft — the
  lawyer reviews it before launch.** The statement reads: "I'm a teacher, tutor or coach, and I am
  authorised by my school or organisation, or I have the parents' or guardians' consent, to add
  these students and their progress to Brainy Clan."

**Setup state (for FTUE):**
- The Family object gains `"classroom"`, set only on the classroom tier, else `null`:
```json
"classroom": { "consent_version": "2026-11-20" | null, "consent_accepted_at": "…" | null,
  "students_count": 28, "codes_issued_at": "…" | null, "season_started_at": "…" | null }
```
- Roster, code cards, export and new-year all return 409 `classroom_consent_required` until an
  admin of the family has accepted the current consent version.

**Roster:**
- `POST /family/classroom/roster` (admin) adds students in one go, with no invites.
  - Body: `{ "birth_year": 2016, "students": [ { "nickname": "Ava", "birth_year"?: 2015 } ] }`.
  - 1–35 students per call, nicknames 1–40 characters and unique in the family.
  - `birth_year` is the year most of the class was born, and a student may override it.
  - Birth month is taken as June (mid-year) when unknown.
- Students become active members with role `member` and no email or password. Each gets a user
  without an email, like children who join by invite.
- → 201 `{ data: Member[] }`.
- 403 `member_limit_reached` when the roster would pass `max_members`, counting pending invites.
- No `parental_consent` is needed per child: the teacher's consent statement covers them.

**Code cards:**
- `POST /family/classroom/sign-in-codes` (admin) — Body `{ member_ids?: [] }`, where the default
  is every non-admin member.
  - → `{ data: [ { member_id, nickname, avatar, code, expires_at } ] }`.
- The codes are the normal one-time sign-in codes (`POST /auth/code`), but with the tier setting
  `sign_in_codes.card_ttl_days` (14) instead of the minutes TTL. Issuing a code voids that
  member's older codes.
- Sets `classroom.codes_issued_at`.
- The app prints the cards (PDF); codes never go into URLs.
- Rate limit: 10 per hour per family.

**Class summary export:**
- `GET /family/classroom/summary?period=season|all` (admin) returns one row per member:
```json
{ "data": { "generated_at": "…", "season_started_at": "…" | null, "rows": [
  { "member_id": 9, "nickname": "Ava", "role": "member", "points": 412, "games": 37,
    "accuracy_percent": 81, "current_streak": 3, "longest_streak": 9, "last_played_at": "…" } ] } }
```
- `period` defaults to `season`, which counts from `season_started_at`, or everything when there
  is none.
- `GET /family/classroom/summary.csv?period=…` (Bearer auth; the app downloads it as a file)
  returns the same rows, with headers in the requester's locale. The app makes the PDF.
- Constant query count.

**Archive & start a new year:**
- `POST /family/classroom/new-year` (admin). Body:
  `{ "confirm_name": "Grade 4B", "clear": { "students": true, "points": true, "chat": true, "goals": true } }`.
  - At least one `clear` flag must be true.
  - `confirm_name` must equal the class name, ignoring case and surrounding spaces; otherwise 422.
- **What each flag clears:**
  - `students` removes every non-admin member through the normal member-removal path (their
    data goes as it does today). Roster-created student users with no other family are erased.
  - `points` starts a new **season**: `families.season_started_at = now`. The ledger stays
    append-only and nothing is deleted.
    - Family-scoped totals count only entries at or after the season start: leaderboards, member
      points on family screens, the class summary and goal progress.
    - Lifetime values (world unlocks, `/me/stats` lifetime) don't change.
  - `chat` deletes every message and reaction of the family for good.
  - `goals` deletes all goal plans (soft delete, as `DELETE /goals/{plan}` does).
- → 200 `{ data: Family }`. The action is written to the activity log, without names.
- It cannot be undone. The app offers the summary export first.
- New error codes: `adult_limit_reached` (403) and `classroom_consent_required` (409).

**Built (2026-11-21) — details and decisions:**
- **Gate order:** every `/family/classroom/*` route is `family:admin` (403 `forbidden` for others), then 403
  `plan_required` on another tier, then (all but `consent`) 409 `classroom_consent_required` — all before the
  body is validated, so a wrong body on a gated call still gets 403/409 first.
- **Consent:** counts when an **active admin** of the family (teacher or co-teacher) accepted the **current**
  version; a consent by someone who is no longer an admin, or of an older version, does not. Accepting a
  version the same user already accepted adds no second row. Consent rows have type `classroom` (in `/me/export`
  `consents` like the others). `GET /legal` `classroom_consent` also has `statement` (the localized statement
  text, for the checkbox); `text_url` is `https://brainyclan.com/legal/classroom` (`?lang=fr`).
- **Setup state:** `consent_version` / `consent_accepted_at` are the newest classroom consent of any active
  admin of the family (any version, `null` when none); the app compares `consent_version` with `GET /legal`
  `classroom_consent.version`. `students_count` = active members with role `member`.
- **Roster:** nicknames are trimmed, unique case-insensitively (in the family and in the list; 422 on
  `students.N.nickname`); `birth_year` 1900–this year; students old enough to be adults (18+ from the birth
  year + June) also count against `max_adults` (403 `adult_limit_reached`); users get the teacher's `locale`.
  Students join `everyone` goal plans like any newcomer. Response Members as in `GET /family` (admin view).
- **Code cards:** 201. `member_ids` (optional, distinct ids) must all be active members of the family (any
  member, admins too), else 422 on `member_ids`; no students → `{ data: [] }`, `codes_issued_at` unchanged.
  Sorted by nickname. Same code format and `POST /auth/code` redemption (and lockout) as other sign-in codes.
  The rate limit counts every call that passes the gates (429 `rate_limited` + `Retry-After`).
- **Summary:** one row per **active** member (teachers too), sorted by nickname. `points`: ledger sum in the
  family within the period (corrections included); `games`: play sessions with an answer in the period;
  `accuracy_percent`: correct ÷ answered regular items (redemption items left out), rounded, `null` without
  answers; `last_played_at`: latest answer in the period (`null` without); streaks are the member's current
  record (not period-bound; `current_streak` is 0 after a missed day, like `/me/stats`). `period` other than
  `season`/`all` → 422.
- **CSV:** `text/csv; charset=UTF-8` with a BOM, `Content-Disposition: attachment; filename=class-summary-YYYY-MM-DD.csv`,
  `Cache-Control: no-store`. Columns in this order: member_id, nickname, role, points, games, accuracy_percent,
  current_streak, longest_streak, last_played_at (headers en: "Member ID, Nickname, Role, Points, Games,
  Accuracy (%), Current streak (days), Longest streak (days), Last played (UTC)"; fr from the user's `locale`).
  Empty cell for `null`. A text cell starting with `= + - @`, tab or CR gets a leading `'` (formula injection).
- **New year:** `clear` flags are booleans (missing = false); no true flag → 422 on `clear`; a wrong name → 422
  on `confirm_name`. `students` removes members with role `member` only (teacher and co-teacher stay).
  `points` with a season already running moves the start to now. Response is the Family (with the new
  `classroom` state). Activity log: event `classroom_new_year` on the family, causer = the admin, properties
  `clear` + counts (`students_removed`, `chat_messages_deleted`, `goal_plans_deleted`), no names.
- **Seasons in other endpoints:** `GET /family/leaderboard` counts only entries at or after
  `season_started_at`, for every period; its `starts_at` is the later of the window start and the season start
  (for `all` it is the season start, `null` without a season). Goal progress of open periods counts from the
  later of the period start and the season start (closed periods keep their stored results). Unchanged:
  `/me/stats` (all of it), world unlocks, `/me/export`.
- **Teacher sign-up (app, 2026-11-21):** the app has a second sign-up door, "I'm a teacher — create a class".
  It is the same account and the same calls (`POST /auth/register` or social sign-up, then `POST /families`
  with the class name); the app then opens the paywall on Classroom. No API change.
- **Known limit (accepted for launch):** one login belongs to one family **or** one class. A teacher who
  also wants a family (or a second class) uses another login: `POST /families` answers 409
  `already_in_family` for a user who already has an active membership (joining by invite always creates
  a new account, so an existing email there is 422 on `email`).

### Onboarding (FTUE) (B12 step 4, contract 2026-11-21; built 2026-11-21)
The "Getting started" checklist, one-time coach marks and "what's new" sheets. The contract was written
by the app (`Brainy-Clan-Frontend/docs/FTUE-CONTRACT.md`); the backend adds `flow`, `required_steps` and
`optional_steps` (see "Built").

All three routes: auth (Bearer), **no family needed** (without a family the family-derived steps are
`null`), normal rate limit (120/min per token). Progress is stored **per user**, so a second device
never repeats it.

| Method + path | Body | Success |
|---|---|---|
| `GET /me/onboarding` | – | 200 `{ "data": Onboarding }` |
| `POST /me/onboarding/{step}` | none (empty / `{}`) | 200 `{ "data": Onboarding }` (the whole object, after the change) |
| `POST /me/onboarding/dismiss` | none | 200 `{ "data": Onboarding }` |
| `POST /me/onboarding/restore` | none | 200 `{ "data": Onboarding }` with `dismissed_at: null`; step progress kept; idempotent (2026-11-21) |

`dismiss` and `restore` are reserved path segments, never step keys.

**Onboarding object:**
```json
{
  "steps": {
    "welcome": "2026-11-21T10:00:00Z", "create_family": "2026-11-21T09:58:12Z", "pick_world": null,
    "add_member": null, "co_admin": null, "first_game": null, "first_goal": null, "say_hi": null,
    "welcome_family": null, "avatar_world": null, "family_goal": null,
    "classroom_welcome": null, "class_details": null, "roster": null, "code_cards": null,
    "chat_mode": null, "end_of_year": null, "code_sign_in": null,
    "tip_play": null, "tip_goals": null, "tip_chat": null,
    "upgrade_family": null, "upgrade_big_clan": null, "upgrade_classroom": null
  },
  "dismissed_at": null,
  "flow": "owner",
  "required_steps": ["welcome", "create_family", "pick_world", "add_member", "first_game", "first_goal", "say_hi"],
  "optional_steps": []
}
```
- `steps`: **every** key below, always present, in this order; value = ISO 8601 UTC `done_at` or `null`.
  The app treats a missing key as `null`, so adding keys later is safe.
- `dismissed_at`: when the user hid the checklist (`null` = shown). Dismissing hides the checklist and
  the welcome sheet only; tips and the upgrade sheet keep working.
- **manual** steps are set only by `POST /me/onboarding/{step}`. **derived** steps are computed by the
  server on every call from real data; the first time one is true the server stores `done_at` (= now)
  and it stays done, even if the data changes later (e.g. students removed by "new year").

| key | kind | done when (derived) / meaning (manual) |
|---|---|---|
| `welcome` | manual | owner saw the 3 welcome cards (play together, family goals, safe chat) |
| `create_family` | derived | the user has an active family membership |
| `pick_world` | manual | owner opened "pick your world" |
| `add_member` | derived | the family has ≥ 2 active members **or** ≥ 1 pending (unused, unexpired) invite |
| `co_admin` | derived | the family has ≥ 2 active members with role `admin` |
| `first_game` | derived | the user's member has ≥ 1 play session with status `completed` or `failed` |
| `first_goal` | derived | the family has ≥ 1 goal plan (any; deleted ones count too) |
| `say_hi` | derived | the user's member has posted ≥ 1 chat message (deleted ones count too) |
| `welcome_family` | manual | invited member saw "Welcome to {family}" |
| `avatar_world` | manual | member / student opened "avatar and world" |
| `family_goal` | manual | member / student opened "here's your family (class) goal" |
| `classroom_welcome` | manual | teacher saw the Classroom welcome |
| `class_details` | derived | the family is on `classroom` and an active admin accepted the **current** classroom consent version (`GET /legal` `classroom_consent.version`) |
| `roster` | derived | `classroom` tier and `family.classroom.students_count` ≥ 1 |
| `code_cards` | derived | `classroom` tier and `family.classroom.codes_issued_at` is not null |
| `chat_mode` | manual | teacher chose a chat mode in the FTUE sheet |
| `end_of_year` | manual | teacher read "how the end of the year works" |
| `code_sign_in` | derived | the user has an active family membership (same rule as `create_family`; label differs) |
| `tip_play` / `tip_goals` / `tip_chat` | manual | one-time coach mark on Play / Goals / Chat was shown |
| `upgrade_family` / `upgrade_big_clan` / `upgrade_classroom` | manual | the one-time "what's new for you" sheet for that tier was shown |

**Errors:**

| case | status | code |
|---|---|---|
| no / bad token | 401 | `unauthenticated` |
| `{step}` is not a key of the table, or is a derived key | 422 | `validation_failed` with `errors.step` ("Unknown onboarding step." / "This step is done automatically.") |
| too many requests | 429 | `rate_limited` |

- `POST /me/onboarding/{step}` is idempotent: a done step keeps its first `done_at` (still 200).
- `POST /me/onboarding/dismiss` is idempotent: keeps the first `dismissed_at`.
- Older servers answer 404 on all three routes: the app then hides the checklist, coach marks, welcome
  and upgrade sheets. No new error codes.

**Flows** (`flow`, picked by the server from tier + role; the same rules the app can apply to `GET /me`):

| flow | who | `required_steps` (in order) | `optional_steps` |
|---|---|---|---|
| `owner` | `user.id == family.owner_user_id`, tier ≠ `classroom`; also a user **without a family** | `welcome`, `create_family`, `pick_world`, `add_member`, `co_admin` (**big_clan only**), `first_game`, `first_goal`, `say_hi`¹ | – |
| `member` | any other member, tier ≠ `classroom` (co-admins too) | `welcome_family`, `avatar_world`, `first_game`, `family_goal` | – |
| `teacher` | tier `classroom`, role `admin` (teacher and co-teacher) | `classroom_welcome`, `class_details`, `roster`, `code_cards`, `chat_mode`, `first_goal`, `end_of_year` | `co_admin` |
| `student` | tier `classroom`, role `member` | `code_sign_in`, `avatar_world`, `first_game`, `family_goal`, `say_hi`² | – |

¹ only when the effective chat mode is not `off` and the member's `chat_enabled` is true (always listed without a family).
² only when the effective chat mode is `normal` and the member's `chat_enabled` is true.

- The welcome sheet = the flow's first manual step; students have none. On a paid tier the app also marks
  `upgrade_{tier}` when the welcome closes. "What's new for you": family admins only, paid tier, welcome
  done (or checklist dismissed) and no `upgrade_*` of the same or a higher tier done
  (`family` < `big_clan` < `classroom`). Celebration when every required step is done; closing it calls
  `dismiss`. Measured only with these server timestamps (no third-party SDK).

**Built (2026-11-21) — details and decisions:**
- **Additive fields:** `flow`, `required_steps`, `optional_steps`. The server picks the flow from tier +
  role, so the app does not have to compute it; the rules are the ones in the table above.
- **Query count:** the stored row (1), the active membership and family (as `GET /me`), at most **one**
  query for all derived checks (only the derived keys not stored yet are checked; none once all are
  stored), and a short locked write only when a step becomes done. Constant whatever the family size.
- **Storage:** one row per user (`onboarding_progress`: `steps` = done key → first `done_at`,
  `dismissed_at`). Derived steps are stored per user, so they stay done after leaving the family. Writes
  lock the row, so two devices at once never lose a step.
- **Privacy:** `/me/export` gains `onboarding: { "steps": { key: done_at }, "dismissed_at" } | null` (done
  steps only). The row is deleted with the account (`DELETE /me`, `DELETE /family`, child removal).
- `class_details` uses the same consent rule as the Classroom tools gate (an active admin, current
  version), so a co-teacher's checklist shows it done once the teacher consented.

### Shared devices and profile PINs (contract 2026-12-12)

One tablet for the whole family (or class): a **shared device** shows a "Who's playing?" picker and
signs in as the chosen member. Every plan (free, family, big_clan, classroom). Each switch gives the
device a normal Sanctum token for that member only, so points, streaks, goals, chat, worlds and
onboarding stay separate, exactly as on a personal device. The app calls it "Family device"
("Appareil familial"); in a Classroom "Class device" ("Appareil de classe").

#### Profile PINs
- A **PIN** is 4–8 digits (`^[0-9]{4,8}$`). Not all the same digit (`0000`, `777777`) and not a
  straight run up or down (`1234`, `987654`, `0123`): 422 `validation_failed` on `pin`. Stored
  hashed (never returned). The app never calls it a "password".
- Who needs one, and who manages it:

  | Member | Plan | PIN | Who sets / changes it | A parent's PIN unlocks it |
  | --- | --- | --- | --- | --- |
  | Adult or senior band | any | always required on a shared device | the member themself (`PUT /me/pin`) | no |
  | Child or teen | free / family / big_clan | optional (none = open profile) | a family admin (`PUT /family/members/{id}/pin`) | yes, when an admin set it |
  | Child or teen | classroom | always required on a shared device | the student themself (`PUT /me/pin`) | **no** |

  - "Adult" = band `adult` or `senior` (the bands with `purchases_allowed`, as for adult seats).
  - `managed_by` is stored with the PIN: `self` or `admin`. A PIN the member set themself is never
    unlocked by anyone else's PIN, also if a Classroom later becomes another plan.
  - Any admin can **clear** another member's PIN (`DELETE /family/members/{id}/pin`), e.g. a
    forgotten PIN. A cleared adult or Classroom student sets a new one the next time (see "Set up").
- **PIN lockout**, per PIN owner (the member whose PIN was typed), on every check (switch, setup,
  `current_pin`): 5 wrong in a row → locked 5 min; the next 5 wrong → 15 min; after that every 5
  wrong → 60 min. A right PIN resets the count; an admin clearing or setting the PIN also resets it.
  Plus per shared device: 30 wrong PINs within 1 h → that device's switching is locked 15 min.
  - Wrong PIN → **422** `{ "code": "pin_incorrect", "attempts_left": 3 }` (`attempts_left` until the
    next lock). The wrong PIN that starts a lock, and every check while locked (the PIN is not
    checked), → **429** `{ "code": "pin_locked", "retry_after": 300 }` + `Retry-After`.
- Member object gains (only for the member themself and for admins, like `email`):
  `"pin": { "set": true, "managed_by": "admin", "locked_until": null, "can_change_own": false }`
  (`managed_by` null when not set; `can_change_own`: adult band, or the family is a Classroom).

**Endpoints:**
- `PUT /me/pin` (auth, needs family) — set or change my PIN. Body: `pin`, `pin_confirmation`,
  `current_pin?`. 403 `pin_managed_by_admin` when `can_change_own` is false (a child or teen on a
  family plan). `current_pin` is required when I already have a PIN, **unless** this token is
  *fresh*: issued by a real sign-in (`/auth/login`, `/auth/social/*`, `/auth/code`, `/auth/join`,
  `/auth/register`) less than 10 min ago — not by a switch. That is the "Forgot PIN?" path: sign in
  again, then set a new PIN. Wrong `current_pin` → `pin_incorrect` / `pin_locked`. Sets
  `managed_by: self`. → `{ data: Member }`.
- `PUT /family/members/{member}/pin` (admin) — Body: `pin`, `pin_confirmation`. Only for a child or
  teen, never yourself, and not in a Classroom: Classroom → 403 `pin_managed_by_member`; an adult
  or yourself → 403 `forbidden`. Sets `managed_by: admin`, clears the lockout. → `{ data: Member }`.
- `DELETE /family/members/{member}/pin` (admin, not yourself, any plan, any member) — clears the
  PIN and its lockout. → `{ data: Member }`.

#### Shared devices
SharedDevice:
```json
{ "id": 2, "name": "Living room tablet", "platform": "android", "created_at": "...",
  "created_by_member_id": 1, "last_switch_at": "..." , "current_member_id": 7 }
```
`current_member_id`: the member signed in on it right now, or `null` (picker showing).

- `POST /family/shared-devices` (auth; an **adult admin**, else 403 `forbidden`) — turn this
  device into a shared device. Body: `name` (1–40), `current_pin`. The caller must have a PIN
  (409 `pin_setup_required` — the app has them create one first with `PUT /me/pin`) and confirm
  it (`pin_incorrect` / `pin_locked`). 403 `shared_device_limit_reached` at the tier setting
  `shared_devices.max` (free 3, family 3, big_clan 5, classroom 40). 409 `already_shared_device`
  when this token is already on a shared device. The caller's current token stays signed in and is
  now bound to the new shared device (the caller is its current member). → **201**
  `{ data: { "shared_device": SharedDevice, "device_key": "sdk_…" } }`. The **device key** (64
  random URL-safe chars after `sdk_`) is shown once; the server keeps only its SHA-256. The app
  keeps it in secure storage (web: local storage).
- `GET /family/shared-devices` (admin) → `{ data: SharedDevice[] }` (oldest first).
- `PATCH /family/shared-devices/{id}` (admin) — Body `name`. → `{ data: SharedDevice }`.
- `DELETE /family/shared-devices/{id}` (admin) — turn it off: the key stops working and every
  token bound to it is revoked (its members are signed out there). → 204. The device itself does
  this from "Turn off family device" (an admin signed in on it): the admin's token there is
  revoked too, the app forgets the key and goes to the welcome screen.

**Calls made with the device key** (header `X-Shared-Device-Key: sdk_…`, no bearer token;
throttled 30/min per key and per IP). An unknown or turned-off key → **401** `shared_device_invalid`
(the app forgets the key and goes back to the welcome screen).
- `GET /shared-device` → the picker:
```json
{ "data": {
  "shared_device": { SharedDevice },
  "family": { "id": 1, "name": "The Golshans", "tier": "family" },
  "auto_lock_minutes": 5,
  "profiles": [
    { "member_id": 1, "nickname": "Mom", "avatar": "owl-mom", "role": "admin", "age_band": "adult",
      "is_child": false, "theme": "modern", "lock": "pin", "setup_with": [],
      "admin_pin_unlocks": false, "locked_until": null },
    { "member_id": 7, "nickname": "Sam", "avatar": "fox", "role": "member", "age_band": "child",
      "is_child": true, "theme": "jungle", "lock": "open", "setup_with": [],
      "admin_pin_unlocks": false, "locked_until": null }
  ] } }
```
  - Active members only, admins first, then by `joined_at`. `theme`: the member's unlocked
    `accessibility.theme`, else `default_ui_theme` (the app tints the tile with it).
  - `lock`: `open` (no PIN; family-plan child or teen), `pin` (type a PIN), `setup` (needs a PIN
    first). `setup_with` (only for `setup`): `["sign_in"]` for an adult (sign in for real on this
    device: email, Google/Apple/Facebook or a sign-in code, then create the PIN);
    `["sign_in_code", "admin_pin"]` for a Classroom student (their code card through `/auth/code`,
    or a teacher's PIN through `POST /shared-device/setup-pin`, then the student creates the PIN).
  - `admin_pin_unlocks`: true for a family-plan child or teen whose PIN an admin set.
  - A fixed number of queries (no per-member queries).
- `POST /shared-device/switch` — Body: `member_id`, `pin?`, `unlock_member_id?`.
  - `open` profile: no PIN. `pin` profile: `pin` is that member's PIN, or, when
    `admin_pin_unlocks`, `unlock_member_id` (an active adult admin with a PIN) + that admin's PIN.
    `unlock_member_id` for anyone else → 422 on `unlock_member_id`. `setup` profile → 409
    `pin_setup_required`. Not an active member of this device's family → 404.
  - Success: every other token bound to this shared device is revoked (one member at a time),
    a new token is issued for the member (a `devices` row named like the shared device, bound to
    it), `last_switch_at` set. Profile tokens on shared devices **expire after**
    `shared_devices.profile_token_hours` (12): then 401, and the app shows the picker.
  - → `AuthPayload` (plus `shared_device`).
- `POST /shared-device/setup-pin` — Classroom student with no PIN, set up with a teacher's PIN.
  Body: `member_id`, `unlock_member_id` (an active adult admin), `unlock_pin` (that admin's PIN),
  `pin`, `pin_confirmation` (the student's new PIN). Only for a profile whose `setup_with` has
  `admin_pin` (else 409 `pin_setup_unavailable`). Sets the student's PIN (`managed_by: self`) and
  signs them in like a switch. → `AuthPayload` (plus `shared_device`).

**Real sign-in on a shared device:** `/auth/login`, `/auth/social/{provider}` and `/auth/code`
accept the same `X-Shared-Device-Key` header. With a valid key the signed-in user must be an
active member of that device's family (else 403 `forbidden`, nothing is issued); the token is bound
to the shared device like a switch (other tokens on it revoked, 12 h expiry) and the payload has
`shared_device`. An invalid key → 401 `shared_device_invalid`. The token is fresh, so `PUT /me/pin`
works without `current_pin` for 10 minutes. The app then asks for a PIN when the member needs one
and has none.

**AuthPayload and `GET /me`** gain `"shared_device": SharedDevice | null` (null on a personal device).
**Policy** gains `"shared_devices": { "auto_lock_minutes": 5, "max": 3 }` (global setting
`shared_devices.auto_lock_minutes`, 1–60; tier setting `shared_devices.max`).

**Signing out on a shared device:** `POST /auth/logout` with a profile token revokes only that
token (the picker shows again); the device key keeps working. The app calls it when the member
taps "Switch player", and after `auto_lock_minutes` without a touch or in the background.

**Devices list** (`GET /family/members/{member}/devices`) items gain `shared_device_id`
(`int | null`); signing such a device out revokes only that member's token there.

**Push:** only the member currently signed in on a shared device gets pushes there (the old
profile's device row goes with its token; the app registers the push token again after a switch).
Chat pushes never contain text already.

**Deletion and export:** shared devices are deleted with the family; removing a member revokes
their tokens (as today). `/me/export` member data gains `pin_set` (bool) and, for admins,
`shared_devices` (name, platform, created_at) of the family they created.

**New error codes:** `pin_incorrect` 422 (`attempts_left`), `pin_locked` 429 (`retry_after`),
`pin_setup_required` 409, `pin_setup_unavailable` 409, `pin_managed_by_admin` 403,
`pin_managed_by_member` 403, `shared_device_invalid` 401, `shared_device_limit_reached` 403,
`already_shared_device` 409.

**Built (2026-12-12) — clarifications** (backend; the shape above is unchanged):
- `pin_incorrect` also has `errors` on the field that held the PIN (`pin`, `current_pin` or `unlock_pin`),
  like any 422. A missing PIN where one is needed (`pin` for a `pin` profile, `current_pin` on
  `PUT /me/pin` or `POST /family/shared-devices`) is a plain 422 `validation_failed` and does not count
  as a wrong PIN. Validation (PIN format, `name`) runs before the 403/409 checks of these endpoints.
- `POST /family/shared-devices` checks in this order: adult admin (403) → `already_shared_device` (409)
  → `shared_device_limit_reached` (403) → `pin_setup_required` (409) → `current_pin`. The caller's token,
  now bound to the device, also gets the 12 h profile-token expiry (`expires_at`), like every token on a
  shared device; `last_switch_at` is set to the creation time.
- `PUT /family/members/{member}/pin` checks yourself → 403 `forbidden`, an adult (also a co-teacher in a
  Classroom) → 403 `forbidden`, then a Classroom student → 403 `pin_managed_by_member`.
- PIN lockout: the escalation level stays until a right PIN or an admin setting/clearing the PIN (it does
  not wear off with time). Setting your own new PIN (`PUT /me/pin`) also clears your lockout.
- The per-device limit counts only PINs typed through the device key (switch, setup-pin). While it is
  locked, **every** switch and setup-pin on that device answers 429 `pin_locked` (also open profiles);
  other devices are not affected.
- Switch: `unlock_member_id` for an `open` profile is 422 too (only `admin_pin_unlocks` profiles take it);
  a `setup` profile answers 409 `pin_setup_required` before that check. `unlock_member_id` that is not an
  active adult admin with a PIN (or not in the family) → 422 on `unlock_member_id`. Wrong unlock PINs
  count for the admin whose PIN was typed.
- Setup-pin: if the student got a PIN in the meantime → 409 `pin_setup_unavailable`. The setup token is
  not fresh (it is a switch).
- A switch/setup token's `devices` row: name = shared device name, platform = shared device platform. A
  real sign-in with the key keeps the request's `platform` and also uses the shared device's name.
- `current_member_id` is the active member whose token on the device has not expired (an expired 12 h
  token shows the picker: `null`).
- Social sign-in with a key for a user who is not a member (also a brand-new account): 403 `forbidden`
  and nothing is created or linked. Sign-in code with another family's key: 403 and the code stays unused.
- Removing a member (any age) also revokes their tokens on the family's shared devices; their personal
  devices are unchanged (as before). Push: a profile whose token on a shared device expired gets no
  pushes there.
- `/me/export`: `memberships[].pin_set` for every membership; `memberships[].shared_devices` only on
  admin memberships (the devices that membership turned on, still existing).

### Lessons ("Watch & Learn", contract 2026-12-22)

Short illustrated, narrated lessons (30–180 seconds for now) followed by a few questions. A lesson is a list of
**scenes**: one picture, one caption and one narration clip per scene. The app plays them like a short
video (slow pan/zoom on the picture, caption, voice) and then asks the questions. Nothing is bundled in
the app: pictures and audio are uploaded to object storage (S3-compatible) and **always read through the
CDN** (`MEDIA_CDN_URL`); the API returns absolute CDN URLs and never storage URLs.

Names: the bottom tab **Play** is renamed **Explore** (fr **Explorer**; first called Learn, renamed 2026-12-23); the tab has a two-way switch
**Games | Videos** (fr **Jeux | Vidéos**). Docs and the website call the section "Watch & Learn"
(fr « Regarde et apprends »).

#### Objects
LessonCategory:
```json
{ "id": 1, "slug": "health-body", "name": "Health & body", "icon": "heart",
  "sort": 1, "lesson_count": 5, "completed_count": 2, "is_locked": false }
```
- `name` in the member's locale. `icon` is a short key (`heart, paw, flask, rocket, shield, coins,
  gear, leaf, globe, book`; unknown → generic icon).
- `lesson_count` counts lessons the member can see (published, age fits, **locked ones included**).
  `completed_count` counts those the member has completed at least once.
- `is_locked`: the tier's `lessons.max_categories` is reached (categories in `sort` order; the first N
  are open). A locked category still lists its lessons (all locked) so the app can show what a paid
  plan unlocks.

Lesson (list item):
```json
{ "id": 7, "slug": "brushing-teeth", "category_id": 1, "title": "Why we brush our teeth",
  "summary": "Germs, sugar and a two-minute habit.", "duration_seconds": 95,
  "thumbnail_url": "https://cdn.example.com/lessons/3f1c…/thumb-1a2b3c.webp",
  "question_count": 3, "is_locked": false, "completed": true, "best_score": 2 }
```
- Visible lessons: `published`, and the member is at least `min_age` (null = no bound). `max_age` is the
  recommended upper age only and never hides a lesson (changed 2026-12-23: parents and older siblings watch too).
  Sorted by `sort`, then `id`.
- `is_locked`: the category is locked, or the lesson's position in its category (1-based, in sort
  order, among visible lessons) is beyond `lessons.max_lessons_per_category`.
- `thumbnail_url` is the first scene's picture when no thumbnail is set; `null` only if neither exists.
- `best_score`: the most correct answers in one completed run, `null` before the first completion.

Lesson detail (`scenes` only for an unlocked lesson):
```json
{ "lesson": { ...Lesson },
  "scenes": [ { "position": 1, "image_url": "https://cdn…/s1-9f8e.webp",
                "image_alt": "A child holding a toothbrush", "caption": "This is Sam…",
                "audio_url": "https://cdn…/s1-fr-77aa.mp3", "duration_ms": 8400,
                "motion": "zoom_in" } ] }
```
- `caption`, `image_alt` and `audio_url` are in the member's locale. `audio_url` may be `null`
  (no narration yet); the app then shows the caption for `duration_ms`.
- `duration_ms`: the narration length in that locale (plus a short pause), or a reading-time estimate
  when there is no audio. `duration_seconds` on the lesson is the sum, rounded.
- `motion`: `zoom_in | zoom_out | pan_left | pan_right | still`. With `reduced_motion` the app always
  uses `still`.
- Pictures are 16:9 WebP (1280×720), contain **no text**, and the app must still work if one fails to
  load (shows the caption on a plain background).
- Media paths are content-hashed (`lessons/{lesson uuid}/{name}-{hash}.{ext}`), so a changed picture
  or clip gets a new URL and CDN caches can keep files forever (`Cache-Control: public, max-age=31536000, immutable`).

#### Policy
`Policy` gains:
```json
"lessons": { "max_categories": 2, "max_lessons_per_category": 3 }
```
`null` means no limit. Seeded: `free` 2 / 3, every paid tier `null` / `null`. Editable in the admin
(tier settings, like the other limits).

#### Endpoints (auth, needs family; shared-device profile tokens work like everywhere else)
- `GET /lesson-categories` → `{ data: LessonCategory[] }` — active categories with at least one
  visible lesson, in `sort` order.
- `GET /lesson-categories/{category}/lessons` → `{ data: Lesson[] }`. 404 for an inactive category
  or one with no visible lesson.
- `GET /lessons/featured` → `{ data: Lesson | null }` — "Today's video" for Home: an unlocked lesson the
  member hasn't completed, picked deterministically per member per UTC day; falls back to any unlocked
  lesson; `null` when there is none.
- `GET /lessons/{lesson}` → `{ data: LessonDetail }`. A locked lesson → **403 `lesson_locked`**
  (body carries `lesson`, without scenes, so the app can show the upgrade hint). Not visible → 404.
- `POST /lessons/{lesson}/start` → **201** `{ data: { session: Session, items: SessionItem[] } }` — the
  lesson's questions as a play session (`Session` gains `"mode": "lesson"` and
  `"lesson_id": 7`; other sessions have `"mode": "play"`, `"lesson_id": null`). Locked → 403
  `lesson_locked`. Answer with the normal `POST /play/sessions/{session}/answers`.
  - All questions are `multiple_choice`, in the member's locale (English only without a translation),
    in the lesson's question order.
  - No blunder cap: the session is `completed` once every question is answered, whatever the
    mistakes. No second chance, no redemption (403 `second_chance_unavailable`).
  - `target_points` = the number of questions; `blunder_cap` = `null` for lesson sessions.
  - **Points:** each correct answer earns its points on the member's **first completion** of that
    lesson only. Later runs are practice: `"practice": true` on the session and `points_awarded: 0`
    on answers. Points count toward goals and the leaderboard like play points.
  - A lesson session never appears in `GET /play/sessions/current` and doesn't abandon the member's
    unfinished game (and starting a game doesn't abandon a lesson session). Starting the same lesson
    again abandons the member's previous unfinished run of it.
  - Lesson questions are never picked by normal sessions, family rounds or the warm-up game.

Error codes: `lesson_locked` (403).

#### Family view
`GET /family/members/{member}/lessons` (admins, and the member themself) →
`{ data: [ { "lesson": Lesson, "completed_at": "...", "best_score": 2, "question_count": 3 } ] }` —
the member's completed lessons, most recent first, up to 50. Shown on the member's page.

#### Storage and data model (server side)
- Disk `media` (S3 driver, `MEDIA_DISK`), bucket private to writes; reads only through
  `MEDIA_CDN_URL`. Local development: an S3-compatible emulator in Docker plus a small nginx "CDN"
  container in front of it (see README).
- Tables: `lesson_categories` (slug, name json, icon, sort, min_age, max_age, is_active),
  `lessons` (uuid, lesson_category_id, slug, sort, title json, summary json, min_age, max_age,
  status `draft|review|published|archived`, thumbnail_path, source `ai|manual`, generation_meta json,
  published_at), `lesson_scenes` (lesson_id, position, image_path, image_prompt, image_alt json,
  caption json, audio_paths json `{en, fr}`, audio_durations_ms json `{en, fr}`, motion), and
  `content_items.lesson_id` (nullable FK; lesson questions are ordinary multiple-choice content items
  with locale and translation group; `lesson_position` orders them).
- Publishing needs every scene to have a picture and an English and French caption, and at least one
  published question per locale. The admin reviews every generated lesson before it goes live.
- Generation (admin "AI lesson generator" and `php artisan lessons:generate`): Claude writes the
  script, captions (en + fr-CA), picture prompts and questions; Gemini draws the pictures and reads the
  narration. Generated lessons are saved as `review`, never published automatically.

**Built (2026-12-22) — clarifications** (backend; the shapes above are unchanged unless said):
- **Session `mode`:** game sessions keep the values they already had: `"normal"` (and `"warmup"`, `"family_round"`),
  not `"play"`. Lesson sessions are `"lesson"`. Every Session also gains `lesson_id` (null outside lessons) and
  `practice` (false outside lessons). The app should test `mode === "lesson"`.
- Lesson sessions are visible to `GET /play/sessions/{id}`, `/answers` and `/abandon` (own sessions), never to
  `GET /play/sessions/current`; second chance and redemption → 403 `second_chance_unavailable`; `second_chance.ad_available`
  and `redemption_available` are false. Idle runs are abandoned by the hourly 24 h rule like games.
- **Points:** a run started after the member's first completed run of that lesson is `practice` (every answer 0
  points, no ledger row). Before that, a correct answer earns its point unless an earlier (abandoned) run of the
  same lesson already earned the point of that question (same `lesson_position`, any language), so restarting never
  pays a question twice. Points go to the normal ledger (`correct_answer`), so streak, goals, leaderboard and stats
  count them like play points. The completion counts for `first_game` like any finished session. A run that earned
  0 points sends no `family_activity` push; a first completion with points sends it as usual.
- Lesson questions, sessions and point entries are filed under a **content category**: `lesson_categories.content_category_id`
  (added column; seeded: health-body → Human Body, animals → Animals, science-nature → Science & Nature, space → Space,
  safety and everyday-skills → Life Skills & Safety). Session `category_id` is that category. Goals limited to
  categories count lesson points of those categories (subtrees, as for games).
- Lists: categories also need the member to be at least their `lesson_categories.min_age` (their `max_age` never hides); `is_locked` counts the
  listed categories in sort order (then id). `question_count` = question positions with a published
  `multiple_choice` item in the member's locale or in English. `best_score` = most correct answers in one completed
  run (practice runs included); `completed` / `completed_count` count completed runs only.
- Detail: a scene's `caption` and `image_alt` fall back to English; `audio_url` is the locale's clip, else the English
  clip **only when the scene has no caption in that locale** (else `null`). `duration_ms` = clip length + 600 ms, or
  400 ms per caption word (at least 3000 ms) without a clip. An unknown `motion` is sent as `still`.
- `POST /lessons/{lesson}/start`: a visible lesson without any question in the member's locale or English → 422
  `validation_failed` on `lesson`. The previous unfinished run of the same lesson is abandoned (not the games).
- `GET /lessons/featured`: the candidate with the smallest sha256 of (`lessons.featured.salt`, member id, UTC date,
  lesson id) among unlocked, not completed lessons, else among all unlocked lessons.
- `GET /family/members/{member}/lessons`: strings in the viewer's language, locks and age as the member sees them; a
  completed lesson the member can no longer see (unpublished, age range) is left out. Another family's member → 404;
  a non-admin asking about someone else → 403 `forbidden`. `completed_at` = the latest completion.
- Every list endpoint is a fixed number of queries (categories, lessons, scenes, question counts, the member's runs).
- Media: disk `media` (env `MEDIA_DISK`, `MEDIA_S3_KEY`, `MEDIA_S3_SECRET`, `MEDIA_S3_REGION`, `MEDIA_S3_BUCKET`,
  `MEDIA_S3_ENDPOINT`, `MEDIA_S3_USE_PATH_STYLE`) and `MEDIA_CDN_URL`. Uploads carry `Cache-Control: public,
  max-age=31536000, immutable` and the file's content type; files are never overwritten or deleted by the admin
  (a replaced picture gets a new path). Length rule: publishing also needs each language version to be
  `lessons.min_seconds`..`lessons.max_seconds` (30–180) long.

### Support messages (2026-11-08)
Signed-in **family admins** can write to the Brainy Clan support team from the app (children and
other members cannot: support replies go to an email address, and we don't collect contact details
from children). Staff reply by email from the admin panel; the app shows each message's status.

SupportMessage:
```json
{ "id": 12, "topic": "billing", "message": "My Family plan shows Free after renewing.",
  "status": "open", "created_at": "2026-11-08T14:03:00Z", "answered_at": null }
```
`topic`: `account`, `billing`, `bug`, `content` (a question or answer looks wrong), `privacy`,
`idea`, `other`. `status`: `open` (received, not answered yet) · `answered` (staff replied by email) ·
`closed`.

- `POST /support/messages` (admins only; others 403 `forbidden`) body
  `{ "topic": "bug", "message": "…", "client_id": "uuid", "app_version": "1.0.0", "platform": "ios" | "android" | "web", "device": "iPad (iPadOS 18.1)" }`
  → 201 `{ "data": SupportMessage }`. `message` 10–5000 characters (Unicode code points, trimmed);
  `app_version` ≤ 20, `device` ≤ 80 (optional; the app sends model + OS, nothing else). `client_id`
  makes the call idempotent: sending the same `client_id` again returns the existing message (200).
  The reply goes to the admin's account email (shown in the app before sending). Limit: 5 messages
  per hour and 20 per day per user → 429 `rate_limited`.
- `GET /support/messages` (admins only) → `{ "data": [SupportMessage, …] }`, the caller's own
  messages, newest first, at most 50.
- Support messages are part of `/me/export` (`support_messages`) and are deleted with the account.
  Closed messages are deleted 1 year after closing; others 2 years after the last activity.

The website has the same channel for people without the app: a contact form on `/support`
(website only, not part of this API).

### Legal, consent and privacy (B9)
Drafts of the privacy policy and terms are served by the backend and **must be reviewed by a lawyer
before store submission** (the pages show a "Draft" banner until `LEGAL_DRAFT=false`).
- `GET /legal` (public, `?lang=fr` optional) → `{ "data": { "terms": { "version": "2026-10-16", "url": "https://brainyclan.com/terms",
  "summary": "What changed in this version" | null }, "privacy": { ... same } } }`. Versions are opaque
  strings (currently dates); `summary` is a short localized "what changed" text for re-acceptance. Pages at `/terms`
  and `/privacy` on the website host (HTML, `?lang=fr` for French; the old `/legal/terms` and `/legal/privacy` redirect there).
  Since 2026-11-21 the payload also has `classroom_consent: { version, text_url, statement }` (see "Classroom tools"; page `/legal/classroom`).
- `POST /auth/register` and adult `POST /auth/social/{provider}` sign-ups require `accept_terms: true`
  (422 on `accept_terms` otherwise); the server records a consent row (user, type `terms`+`privacy`,
  versions, time, IP hash). Joining by invite as an adult with email (`/auth/join` with email) also
  needs `accept_terms: true`.
- `GET /family/invites/preview?birth_year=2017&birth_month=3` (admin) → `{ "data": { "age_band": "child",
  "is_child": true, "parental_consent_required": true, "email_login_allowed": false } }` — lets the
  invite form show the parental-consent checkbox only when needed (the app never computes bands).
- **Parental consent:** `POST /family/invites` for a nickname/birth date in a band with `is_child`
  requires `parental_consent: true` (422 on `parental_consent` otherwise) — the admin confirms they are
  the parent/guardian (or have their permission) and agrees to the child's data being processed as
  described in the privacy policy. Recorded as a consent row (type `parental`, admin, child invite →
  member once joined, policy version, time).
- `GET /me` gains `legal: { "needs_acceptance": false, "terms_version": "<current>", "privacy_version": "<current>",
  "accepted_terms_version": "<user's last accepted>" | null, "accepted_privacy_version": ... | null }`
  — `needs_acceptance` is true for non-child users whose accepted versions differ from the current
  ones (always false for children). `POST /me/legal-acceptance` (auth) — Body: `terms_version, privacy_version` (must equal the
  current ones) → 204. Children never see this (their parent consented).
- **Account deletion web page** (Google Play requirement): public HTML page `/account/delete` (en/fr)
  explaining how to delete the account in the app (Profile → Privacy → Delete account; children:
  ask the family admin) and a request form (email of the account) for people who no longer have
  the app. A submitted request is stored (`account_deletion_requests`, rate-limited, honeypot) and
  emails a one-time confirmation link to that address if it belongs to an account; confirming runs
  the same deletion as `DELETE /me` (owner with other members → the page explains to delete the
  family in the app or contact support). Never reveals whether an email exists.
- `GET /me/export` (auth; any non-child user — children get 403, their parent exports via support)
  → `{ "data": { "exported_at": "...", "user": {...}, "memberships": [...], "point_entries": [...],
  "sessions": [...], "goals": [...], "chat_messages": [{ "id", "family_id", "member_id", "body", "created_at" }],
  "consents": [...], "devices": [...] } }` (`chat_messages`: the user's own not-deleted messages; `chat_reactions: [{ "message_id", "key", "created_at" }]`: the user's own chat reactions (2026-11-11); devices without tokens,
  social accounts without tokens; `onboarding: { "steps": { key: done_at }, "dismissed_at" } | null`, 2026-11-21) — right of access (PIPEDA / Quebec Law 25 / GDPR-style).
  Rate-limited: 1 per hour → 429.

## Changelog
- 2026-10-10 — Initial contract for B1–B5 / F1–F3.
- 2026-10-10 — Member gains `default_ui_theme`; senior `text_scale` default is 1.0 (classic theme carries the larger type); redemption returns all session items, like second-chance.
- 2026-10-10 — Goals (B6/F4): goal plans, progress, history; `limits.max_active_goals`; `goal_limit_reached`.
- 2026-10-10 — Error code `item_already_answered` (409) for answering a session item twice.
- 2026-10-11 — Clarifications (B5/B6): malformed answer `response` → 422 (not a mistake); `answered` counts regular items only; void unanswered redemption items are dropped from `items` after a failed round; 409 `session_not_active` listed for `/second-chance` and `/redemption`; GoalProgress `reached` is the cooperation result (competition: per-entry `reached`), `ends_at` exclusive, first period clipped to `starts_on`, targets snapshotted per period.
- 2026-10-11 — Member sign-in without email: `POST /auth/code` with admin-issued sign-in codes (`POST /family/members/{member}/sign-in-codes`), member devices list/revoke, admin-managed member `email` (`PATCH /family/members/{member}`), `PUT /me/password`; Member gains `email`, `has_password`; Policy gains `email_login_allowed`; error `sign_in_code_invalid`.
- 2026-10-11 — B7/F5 challenge types: `sudoku`, `math_sprint`, `word_puzzle` (variants `anagram`, `missing_letter`, `word_search`) payload/response shapes; SessionItem gains `points` (value of a correct answer); points per correct answer = item `points`.
- 2026-10-11 — Social sign-in (B6b/F4b): `POST /auth/social/{provider}` (google, facebook), `/me/social-accounts` list/link/unlink; errors `social_token_invalid`, `social_signup_incomplete`, `social_account_taken`, `last_sign_in_method`.
- 2026-10-11 — Member gains `email_login_allowed` (self/admin only); `DELETE /goals/{plan}` hides the plan (soft delete, 404 afterwards) instead of looking paused.
- 2026-10-11 — Only the family owner can change the owner's email login (403 `forbidden` for co-admins).
- 2026-10-11 — B7 clarifications: Unicode-aware case-insensitive word comparison; word-search placements accepted in either direction; math answers may be negative in any format; generated item payloads are stable for the session.
- 2026-10-11 — Social sign-in clarifications: Google `aud` = any configured client ID; Facebook standard access tokens only; `display_name` defaults from the provider; SocialAccount `email` nullable.
- 2026-10-11 — Social sign-in edge rules: non-adult email match → 403 `forbidden`; one link per provider (re-link replaces); unlink of an unlinked provider → 404; provider/network failure → 401 `social_token_invalid`.
- 2026-10-11 — Math Sprint: "Simplify" questions require the fully reduced fraction.
- 2026-10-11 — B8 contract: RevenueCat webhook + `GET /family/subscription` (`family-{id}` app user id), AdMob SSV `reward_ref`, push token + notification preferences, notification types.
- 2026-10-14 — Admins can `GET /family/members/{member}/notification-preferences` (was PATCH only).
- 2026-10-14 — RevenueCat webhook lives at `/api/v1/webhooks/revenuecat`; 200 body `{ event_id, outcome }`; 422 without `event.id`/`event.type`.
- 2026-10-15 — Sign in with Apple (B6c/F4c): provider `apple` for `/auth/social/{provider}` and `/me/social-accounts/{provider}`; identity token + optional `nonce`.
- 2026-10-15 — `POST /me/social-accounts/{provider}` accepts `nonce` (Apple). App bundle ID / Apple `aud`: `app.brainyclan`.
- 2026-10-15 — `nonce` is used for Apple only (ignored for Google/Facebook). Planned for account deletion (B6c): `DELETE /me` and an optional Apple `authorization_code` on sign-in (to revoke Apple tokens) — not implemented yet.
- 2026-10-15 — Notification preferences: adult default quiet hours 21:30–07:00; both quiet times `null` = off; push token moves to the current device; 422 without a device.
- 2026-10-15 — Push `data` for goal notifications includes `period_id`.
- 2026-10-15 — Account deletion: `GET /me/deletion-check`, `DELETE /me`, `DELETE /family`, child erasure on member removal, Apple `authorization_code` for token revocation; error `family_owner_cannot_leave`.
- 2026-10-16 — Account deletion: blocker `child_account` (children and teens; `DELETE /me` → 403); `DELETE /family` non-owner → 403; deleted families are kept as anonymised rows.
- 2026-10-16 — `DELETE /family` erases members without their own login (no email, no social account), not only children.
- 2026-10-16 — Member gains `has_own_login`; purchase flow notes; `POST /family/subscription/sync`.
- 2026-10-16 — Rewarded ads: app-generated `reward_ref` in AdMob SSV custom data (`<reward_ref>:<session_id>`), SSV webhook under `/api/v1/webhooks/admob-ssv`, 409 `ad_reward_pending`.
- 2026-10-16 — B9 legal: `GET /legal`, terms/privacy pages, `accept_terms` on sign-ups, `parental_consent` on child invites, `me.legal` + `POST /me/legal-acceptance`, `GET /me/export`.
- 2026-10-16 — Policy gains `ad_request` (non_personalized, under_age_of_consent, max_ad_content_rating).
- 2026-10-16 — SSV: `ssv_signature_invalid` (400), 200 body with `outcome`; ad second chance needs `reward_ref` (422); push `data` for `family_activity` / `daily_reminder`.
- 2026-10-16 — Legal clarifications: `GET /legal` `summary`; `GET /family/invites/preview`; `me.legal` current + accepted versions; `/me/export` shape and who may export.
- 2026-10-16 — Account deletion web page `/account/delete` with emailed confirmation (Play requirement).
- 2026-10-16 — B9 details: `POST /me/legal-acceptance` → 403 for children, 422 on a stale version; `/me/export` also has `social_accounts` and per-membership `notification_preferences` and is sent as an attachment (`no-store`); social sign-up checks `accept_terms` after birth/age checks; child invites check `parental_consent` before the member limit; webhooks rate-limited (600/min/IP).
- 2026-10-17 — Login throttled per email as well as per IP; documented request size limits.
- 2026-10-17 — `GET /play/sessions/current`; a new session abandons older unfinished ones; idle sessions auto-abandoned after 24 h.
- 2026-10-17 — Content locale: items in the member's `locale`, English only where no translation exists (no duplicates across languages). No shape change.
- 2026-10-22 — Sign-in lockout (429 `login_locked` + `retry_after`), `POST /auth/password/forgot` + web page `/password/reset`. Production hosts: website `https://brainyclan.com` (legal pages, support, account deletion, password reset), API `https://api.brainyclan.com/api/v1`; support email `support@brainyclan.com`.
- 2026-10-22 — Avatars: the Clan set, 22 species × (kid, teen, mom, dad, grandma, grandpa) = 132 keys (`tiger`, `tiger-mom`, …); existing keys unchanged.
- 2026-10-22 — Legal pages moved to `/terms` and `/privacy` on the website host; `GET /legal` URLs point there (`https://brainyclan.com/terms`), the old `/legal/terms` and `/legal/privacy` answer 301. No shape change.
- 2026-10-23 — Theme "worlds": new theme keys `jungle`, `space`, `neon`; member `accessibility.sound_effects` (null | bool) and policy `accessibility_defaults.sound_effects` (child true, others false).
- 2026-10-23 — Worlds phase 2: keys `sea`, `dino`, `sticker`, `lofi`, `nature`, `midnight`; `GET /me/worlds` (unlock catalog: free / points / streak / family_plan); 403 `world_locked`; Member `theme_unlocked`.
- 2026-10-23 — 8 new categories (logic-riddles, language-swap, inventions-technology, our-planet, art-music, food-world, sports-games, life-skills) and category icon keys `bulb, language, rocket, earth, palette, restaurant, football, shield`. No shape change.
- 2026-10-23 — Brain games: types `memory_match`, `pattern_sequence`, `nonogram`, `spot_difference` (server-generated), category `brain-games` (icon `sparkles`).
- 2026-10-23 — Family chat: `/family/chat/*` endpoints, Message object, Member `chat_enabled`, Policy `chat.retention_days` (free 7 / Family 365), push type `family_chat` (no message text), error `chat_disabled`.
- 2026-10-24 — Family chat clarifications (backend built): callers without an active membership get 404 on `/family/chat/*` (not 409); body length counted in Unicode code points; CRLF → LF; "Former member" `nickname` localized with `avatar` null; `before`+`after` or `limit` > 100 → 422; read marker capped at the newest id; notification preferences `types.family_chat`; `/me/export` gains `chat_messages`; Member `chat_enabled` and Policy `chat` in the shared-object examples. Privacy policy version bumped to `2026-10-23` (re-acceptance).
- 2026-10-24 — B10: `GET /pricing`, website subscribe flow with Paddle (merchant of record), `GET /family/web-checkout/availability`, Paddle webhook, `store: paddle`, `POST /family/subscription/manage-link`, referral codes (`POST /family/referral-code`, `/r/{code}`, offer codes), new error codes.
- 2026-10-24 — B11 (additive, monitoring only): `GET /health/deep` with `X-Health-Token` (MySQL, Redis, scheduler heartbeat, Horizon, failed jobs last hour; 200/503). `GET /health` unchanged.
- 2026-10-24 — B10 clarifications (backend built, no shape change): `POST /family/subscription/manage-link` → 404 `not_found` when the family has no subscription, 503 `web_checkout_unavailable` when Paddle isn't configured or reachable (portal links are temporary — open right away); `GET /family/web-checkout/availability` → 422 for a `storefront` that isn't 3 letters, `link_allowed: false` without one; `POST /family/referral-code` → a malformed code is also 422 `referral_code_invalid`; `GET /family/subscription` shows the entitled plan (store or web) first. Website: the emailed checkout link creates one Paddle transaction — opening it again within 30 min returns to the same checkout; without a Paddle hosted checkout the link goes to `/subscribe/pay` (Paddle.js). Terms and privacy versions bumped to `2026-10-24` (re-acceptance).
- 2026-10-24 — Chat report: `POST /family/chat/messages/{id}/report` (to family admins only), Message `reported` (admins), push/preference `family_chat_report`.
- 2026-10-24 — Chat report clarifications (backend built, no shape change): reporting an already deleted message → 204 no-op; a message past retention → 404; own message → 422 `validation_failed` (`errors.message`); the push goes to active admins with chat on, except the reporter; deleting a message (tombstone) clears its reports (`reported` false); reports are deleted with the message (retention, erasure, family deletion) and with the reporter's account; `types.family_chat_report` is in every member's preferences (only admins receive it). Message examples show `reported`.
- 2026-10-24 — Push texts for `goal_reached`, `period_closed`, `family_activity` and `daily_reminder` now follow the recipient's `locale` (en/fr), like the chat pushes; reworded `daily_reminder` / `family_activity` texts (content audit). No shape change.
- 2026-11-08 — Level-up puzzles: types `cross_math`, `maze`, `code_breaker` (server-generated), categories `cross-math` (icon `crossmath`), `mazes` (icon `maze`), `code-breaker` (icon `lock`), each with 4 level subcategories; 20 top-level categories.
- 2026-11-08 — Level-up puzzles clarifications (backend built, no shape change): **cross_math** — "out of range" means a fill whose `[row, col]` is outside the grid; a fill value that is not a JSON whole number → 422, a whole number that does not fit the bank → wrong answer; an equation holds when it is true in exact arithmetic with normal precedence (÷ 0 never holds) — the "whole numbers 0..max, exact division" rule is what the generator guarantees for its own grid, a member's other arrangement only has to make every equation true; the points follow the difficulty even when the generator had to use fewer blanks (rare; at least 2 on 5×5, 3 on 7×7). **maze** — an empty `path` → 422 (it does not start on `start`); a step to the same cell → 422 (not a neighbour); walking through the goal before the end is fine. **code_breaker** — an empty `guesses` list is a wrong answer; `repeats: true` means the code *may* repeat a peg. Request caps (422 beyond, the per-item limits still apply): `fills` ≤ 50, `path` ≤ 1024, `guesses` ≤ 20. Category `icon` keys list gains `crossmath, maze, lock`.
- 2026-11-08 — Support messages: `POST/GET /support/messages` (family admins), SupportMessage object, `/me/export` gains `support_messages`.
- 2026-11-08 — Theme keys `castle` ("Fairy-Tale Castle"), `arctic` ("Polar Lights"), `robot` ("Robot Lab"): three more worlds, unlock type `family_plan`, sorted after `midnight`.
- 2026-11-08 — Support messages clarifications (backend built, no shape change): `client_id` is required (UUID, case-insensitive) and unique per user — a retry returns the existing message with 200 and does not count against the limits; only created messages count (5 per rolling hour, 20 per rolling day) and the 429 `rate_limited` carries `retry_after` + `Retry-After`; the 403 check runs before validation (a non-admin gets 403 even with an invalid body), and a family admin whose account has no email also gets 403 `forbidden` (message says to add an email); `message` is normalized like chat text (NFC, CRLF → LF, control characters removed, at most 2 empty lines in a row, trimmed) before the 10–5000 code-point check; `app_version` / `device` are stored on one line (line breaks removed). `/me/export` `support_messages`: `[{ "id", "topic", "message", "status", "app_version", "platform", "device", "created_at", "answered_at", "closed_at", "replies": [{ "body", "sent_at" }] }]` (the user's app messages; staff names not included). Website form messages are not linked to an account: they are not in the export and not deleted with it (they follow the same retention).
- 2026-11-11 — Goals: GoalPlan gains `everyone` (whole family, newcomers join automatically, default when `members` is absent) and `all_categories` (any category counts, `scopes: []`); POST/PATCH accept both. Chat: Message gains `reactions`; `PUT`/`DELETE /family/chat/messages/{id}/reaction`; `GET /family/chat/reactions?since=` for polling. Clarifications (backend built, no shape change): **goals** — `everyone` defaults to `true` when `members` is absent, `null` or `[]`; `everyone: false` without members → 422 `members`; with `everyone: true` a sent `members` list is the full set of overrides (members not listed get `target_override: null`); newcomers also join paused (not deleted) `everyone` plans, so they are on the team when it resumes; switching `everyone` off keeps the current team until `members` is sent; `all_categories: true` with a non-empty `category_ids` → 422 `category_ids`; on PATCH, sending `category_ids` alone turns `all_categories` off, and `all_categories: false` on a plan without scopes needs `category_ids` (422 otherwise). **reactions** — `PUT` on a deleted message → 422 `validation_failed` (`errors.message`), `DELETE` there → 200 no-op (`reactions: []`); a message past retention → 404; setting the same key again changes nothing; the 60/min limit is shared by `PUT` and `DELETE`; `GET /family/chat/reactions` may list a message again for about 2 s after a change (rows are full snapshots, apply them idempotently; this catches changes that commit late), and the cursor without `since` is "now"; a member who leaves the family loses their reactions (the messages are listed as changed). `/me/export` gains `chat_reactions: [{ "message_id", "key", "created_at" }]` (the user's own reactions).
- 2026-11-20 — Plans (B12 step 1): tiers `big_clan` and `classroom` next to `free` / `family` (Family now 6 members, Big Clan 12, Classroom 37); per-tier settings table; RevenueCat entitlements and offerings per tier, product ids `brainyclan_{tier}_{period}`; `GET /family/subscription` gains `entitlement`; `GET /pricing` returns `tiers[]` (breaking, website-only consumer); `POST /web/subscribe` and `/family/web-checkout/availability` take `tier`; Paddle prices per tier; `family_plan` world unlock = any paid plan. Clarifications (backend built): `GET /family/subscription` `entitlement` is null unless the shown row is entitled; a RevenueCat event with an empty `entitlement_ids` keeps the stored entitlement (a new row takes the tier named in `product_id` — `brainyclan_{tier}_…` or Play's `brainyclan_{tier}:{base plan}` — else `family`); the RevenueCat sync picks the highest-ranked entitlement that is still on (else the one that ended last); a Paddle event with an unknown price is `ignored` unless it is for the family's stored Paddle subscription (it keeps its tier); `POST /web/subscribe` with an unknown `tier` → 422 (form error), with a tier that has no web prices → the "coming soon" page; the availability endpoint → 422 for an unknown `tier`, `link_allowed: false` for a tier without web prices; `url` is `/subscribe?tier=…&plan=annual&src=app`; `GET /pricing` keeps `currency` and lists the tiers in rank order (USD `per_month`/`saving_percent` computed as before). Terms version bumped to `2026-11-20` (re-acceptance; multiple plans, changing plans).
- 2026-11-20 — Chat safety (B12 step 2): Family gains `chat_filter` (profanity filter, default on, every plan) and `chat_mode` (`normal` | `announcements` | `off`, Classroom only via `policy.chat.modes_allowed`); Message gains `filtered`; errors `plan_required`, `chat_read_only`, `chat_off`. Clarifications (backend built): `PATCH /family { chat_mode: "normal" }` on a plan without modes is a 200 no-op (the stored mode is kept), any other `chat_mode` there is 403 `plan_required` and nothing in the request is saved; bad `chat_mode` / non-boolean `chat_filter` → 422. With chat `off`, `chat_off` comes before `chat_disabled` (unread is `{ unread: 0 }` for every member, chat-disabled ones too) and no `family_chat` / `family_chat_report` pushes go out. In `announcements`, a non-admin's post is 403 `chat_read_only` even when retrying an existing `client_id`. The filter runs on the normalized body; inside a match letters, digits and disguise symbols become `★` while separators, spaces and combining marks stay; a letter doubled (not 3+) is not a disguise, so "cul" never matches "cull"; a few listed phrases are never masked ("cul-de-sac", "cul sec").
- 2026-11-20 — Classroom tools contract (B12 step 3, **not built yet**): policy `limits.max_adults` (classroom 2) + 403 `adult_limit_reached`; admins must be adults; classroom consent statement (`POST /family/classroom/consent`, `GET /legal` `classroom_consent`, 409 `classroom_consent_required`); Family `classroom` setup state; roster bulk add; card sign-in codes (14 days); class summary JSON + CSV; `POST /family/classroom/new-year` (students / points season / chat / goals).
- 2026-11-20 — Adult seats (B12 step 3a, backend built): policy `limits.max_adults` (tier setting; `null` = unlimited for free / family / big_clan, `2` for classroom); `POST /family/invites` for an adult (band with `purchases_allowed`: adult, senior) → 403 `adult_limit_reached` when active adults + pending adult invites are at or over the limit (checked after `member_limit_reached`; members over the limit keep their seats); `PATCH /family/members/{member}` with `role: admin` for a child or teen → 422 on `role` ("Only adults can be family admins."), using the birth data sent in the same request, checked only when the role changes (existing child admins and `role: admin` sent for someone already admin are left alone).
- 2026-11-20 — Owner ages: global settings `family.owner_min_age` (16) and `classroom.owner_min_age` (18). Self sign-up (`POST /auth/register`, social sign-up) now from 16 (was: adult bands, 18+); `POST /families` under 16 → 403 `owner_too_young` with `min_age: 16`; Classroom web checkout for a family owner under 18 → 403 `owner_too_young` with `min_age: 18` on `GET /family/web-checkout/availability?tier=classroom` (website: reason emailed, emailed link page 403); `GET /pricing` tiers gain `min_owner_age` (classroom 18, others null). RevenueCat store purchases are still granted (can't be refused after payment). New error code `owner_too_young` (403).
- 2026-11-21 — Classroom tools (B12 step 3, backend built): `POST /family/classroom/consent`, `GET /legal` `classroom_consent` (`version`, `text_url`, plus `statement`), page `/legal/classroom` (en/fr draft), Family `classroom` setup state, 409 `classroom_consent_required`, `POST /family/classroom/roster`, `POST /family/classroom/sign-in-codes` (201, tier setting `sign_in_codes.card_ttl_days` 14, 10/h per family), `GET /family/classroom/summary` + `summary.csv`, `POST /family/classroom/new-year`, `families.season_started_at` (leaderboard and open goal periods count from the season). Clarifications in "Classroom tools" → "Built (2026-11-21)": gate order (403 `forbidden` → 403 `plan_required` → 409 before validation), `consent_version` is the newest version any active admin accepted, adult-aged roster students count against `max_adults`, `member_ids` must be active members (422), summary rows include admins, `accuracy_percent` null without answers, CSV format (BOM, headers en/fr, formula-safe cells), leaderboard `starts_at` clipped to the season.
- 2026-11-21 — Onboarding / FTUE (B12 step 4, backend built): `GET /me/onboarding`, `POST /me/onboarding/{step}`, `POST /me/onboarding/dismiss` (auth, no family needed), Onboarding object `{ steps, dismissed_at, flow, required_steps, optional_steps }` with 24 step keys (manual and server-derived; derived steps are stored once true and stay done), unknown or derived `{step}` → 422 `validation_failed` on `step`; contract from the app's FTUE-CONTRACT.md plus the additive `flow` / `required_steps` / `optional_steps`; `/me/export` gains `onboarding`; the progress is erased with the account. No new error codes.
- 2026-11-21 — Classroom notes (no shape change): the app's teacher sign-up door ("I'm a teacher — create a class") uses the same account and calls; known limit accepted for launch: one login belongs to one family or one class (`POST /families` → 409 `already_in_family`).
- 2026-11-21 — Owner ages: the minimum age is now **18 for every plan**. `family.owner_min_age` 16 → 18 (data migration), same as `classroom.owner_min_age`. Self sign-up (`POST /auth/register`, social sign-up) is again adults only (13–17 → 422 on `birth_year`); `POST /families` under 18 → 403 `owner_too_young` with `min_age: 18`; an invited teen signing in with or linking Google / Apple / Facebook → 403 `forbidden` (as before 2026-11-20). No shape change; both settings stay configurable.
- 2026-12-12 — Warm-up game (FTUE): `POST /play/sessions` accepts `mode: "warmup"` (no `category_id`; server picks an easy category) → exactly `play.warmup_items` (default 2) easy `multiple_choice` items; `completed` after the last answer, right or wrong (never `failed`); counts like a normal game and completes `first_game`; only while `first_game` is not done, else 409 `warmup_unavailable` (also when no warm-up content fits). Session gains `mode` (`normal` | `warmup`). New error code `warmup_unavailable` (409).
- 2026-12-12 — Shared devices and profile PINs (contract, **backend built**; clarifications in the section "Built (2026-12-12)"): profile PINs (4–8 digits; adults always, family-plan children/teens optional and set by an admin, Classroom students always and only by themselves; `PUT /me/pin`, `PUT|DELETE /family/members/{member}/pin`), Member `pin`, `POST|GET|PATCH|DELETE /family/shared-devices`, device-key calls `GET /shared-device`, `POST /shared-device/switch`, `POST /shared-device/setup-pin`, `X-Shared-Device-Key` on `/auth/login|social|code`, AuthPayload and `/me` gain `shared_device`, Policy `shared_devices`, devices list `shared_device_id`, 12 h profile tokens on shared devices; 9 new error codes.
- 2026-12-13 — Family round ("Pass the tablet", contract, **backend built**; clarifications in "Built (2026-12-13)"): `POST /family-rounds`, `GET /family-rounds/current`, `GET /family-rounds/{round}`, `POST /family-rounds/{round}/answers`, `POST /family-rounds/{round}/abandon`; Round and RoundItem objects; sessions `mode: "family_round"` (hidden from the normal play endpoints, no `family_activity` push); Policy `family_round`; errors `round_content_unavailable`, `round_turn_mismatch`, `round_not_active`; `pin_*` errors gain `member_id` in rounds.
- 2026-12-22 — Lessons ("Watch & Learn", contract, **backend built**; clarifications in "Built (2026-12-22)"): `GET /lesson-categories`, `GET /lesson-categories/{category}/lessons`, `GET /lessons/featured`, `GET /lessons/{lesson}`, `POST /lessons/{lesson}/start`, `GET /family/members/{member}/lessons`; LessonCategory, Lesson and LessonDetail objects (media as CDN URLs); Session gains `lesson_id` and `practice` (`mode: "lesson"`; game sessions keep `normal` / `warmup`), lesson sessions have `blunder_cap: null`; Policy `lessons`; error `lesson_locked` (403). Lessons are 30–180 seconds per language for now.
