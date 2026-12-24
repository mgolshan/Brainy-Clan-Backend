# Brainy Clan Backend — Plan

Laravel 13 (PHP 8.5) REST API under `/api/v1` plus the Filament 5 admin, run with Docker.
The full product and architecture design is in the design doc linked in `CLAUDE.md`; this file
turns it into ordered backend milestones. Track status in `docs/PROGRESS.md`.

The app ↔ API interface is defined in **`docs/API.md`** (the contract). Implement endpoints exactly
as written there; if something must change, update `docs/API.md` first and note it in its changelog.

## Decisions taken during development

- **Response format (2026-10-10):** plain Laravel `JsonResource` envelope `{ "data": ... }` with
  snake_case keys, not full JSON:API (`type`/`attributes`). Errors always carry a machine `code`.
  Reason: much simpler to type in the TypeScript client; still versioned and consistent.
- **Age-adaptive UI theme (2026-10-10):** each age band's policy JSON includes a `ui_theme`
  (`child → playful`, `teen → sleek`, `adult → modern`, `senior → classic`) plus accessibility
  defaults (seniors: larger text, calm timers). Editable in the admin like the rest of the policy.
  Members can pick another theme in their accessibility settings; it never changes rules.
- **Age bands seeded:** child 0–12, teen 13–17, adult 18–64, senior 65+ (`senior` added to the
  design doc's bands so the classic theme and calmer defaults have a home).
- **Adults joining by invite** may set email + password during join; children never do.
- **Minimum age 18 for every plan (Moe, 2026-11-21):** creating a family on any plan (Free, Family,
  Big Clan, Classroom) and self sign-up (email or Google / Apple / Facebook) need 18+, like
  Classroom. Replaces the 2026-11-20 rule "family 16+, Classroom 18+". The settings
  `family.owner_min_age` and `classroom.owner_min_age` (both 18) stay, so the age remains
  configurable; teens 13–17 only join by invite and never use social sign-in.
- **Goal progress from the ledger, targets snapshotted per period (2026-10-11):** progress is always
  computed from `point_entries` (window × scope subtrees × plan members), never cached per session,
  because one answer can count toward several plans. Each `goal_periods` row snapshots
  `target_points` and `member_targets` when it opens, so plan edits apply from the next period;
  scopes and member nicknames are read live. A closed period stores its full GoalProgress +
  `winner_member_ids` in `result`, so later ledger rows never change history.
- **Goal period windows (2026-10-11):** family timezone, weeks start Monday; the first period is
  clipped to `starts_on` and the last to `ends_on`. The scheduler catches up missed periods one by one.
  Competition winners = rank 1 with more than 0 points (ties all win); cooperation winners = every
  plan member when the team reached the target.
- **Malformed answers are 422, not mistakes (2026-10-11):** each challenge type validates the shape of
  a response (`ChallengeType::validateResponse`) before checking it.
- **Void redemption items (2026-10-11):** after a failed redemption round its unanswered items are
  hidden from `items` and can no longer be answered.
- **Parallel development:** the frontend is built in parallel against `docs/API.md`, so the
  contract is fixed before each milestone starts.
- **Member sign-in without email (2026-10-11, requested by Moe):** children have no email, so
  an admin issues a **one-time sign-in code** (15 min, single use) for any member from their own
  phone; the member types it on the new device (`POST /auth/code`) and gets a device-bound token.
  Chosen over "the parent's email + a per-child code" because nobody shares a password, the
  parent stays in control, and it also works for adults who never set a password. Admins can list
  and sign out a member's devices (lost tablet). Admins can add, change or remove a member's
  **email login** when the member's band allows it (policy `email_login_allowed`: child false,
  teen/adult/senior true), e.g. once a child turns 13; the member then sets a password on their own
  device (`PUT /me/password`). `collect_email` keeps meaning "may self-register". Milestone B2b.
- **No N+1 queries, ever (2026-10-11, requested by Moe):** `Model::preventLazyLoading()` outside
  production (on in tests, so a lazy load fails the suite); every API action/resource and every
  Filament table eager-loads what it shows (`modifyQueryUsing(...->with(...))`, `withCount`,
  `->counts()` columns); list endpoints and Filament list pages get query-count tests
  (constant number of queries for 1 vs. many rows). Part of every milestone's definition of done.
- **Generated challenge items and points (2026-10-11):** Sudoku and Math Sprint items are generated
  per session from a seed (`GeneratesItems` contract, generators declared per category in
  `categories.generators`; payload + answer snapshotted on the session item). Items carry
  `points` (Sudoku 3/5/8 by size, word search 3, others 1); batches are sized so the target stays
  reachable within the blunder cap. Free-tier category order: Geography, Science, Wisdom (free),
  then Math Sprint, Sudoku, Word Puzzles, History, Vocabulary.
- **Rewarded-ad verification (2026-10-16):** AdMob's `transaction_id` is only visible server-side,
  so the app generates its own `reward_ref` and passes it as SSV custom data; the SSV webhook stores
  the reward and the second chance must present a matching, unused `reward_ref` (409
  `ad_reward_pending` while the callback is in flight). See `docs/API.md` → Rewarded ads.
- **Tier switches only via the server (2026-10-16):** after a purchase the app polls; an admin-only
  `POST /family/subscription/sync` pulls the subscriber from the RevenueCat REST API when a key is
  configured, plus a scheduled reconciliation for subscriptions whose expiry passed without a webhook.
- **Unfinished games (2026-10-17):** leaving a game keeps it resumable; the app offers "Continue
  your game" (`GET /play/sessions/current`); a new game abandons older unfinished ones; idle games
  are abandoned after 24 h so sessions don't pile up.
- **Full API documentation with Scramble (2026-10-11, requested by Moe):** every endpoint is
  documented with [Scramble](https://scramble.dedoc.co) (`dedoc/scramble`, free, MIT). It
  generates an OpenAPI 3.1 spec from the code itself (routes, Form Requests, API Resources), so
  the docs can't drift from the code. UI at `/docs/api`, JSON at `/docs/api.json` (importable in
  Postman/Insomnia, usable for client generation). Local only for now; in production behind the
  `viewApiDocs` gate. `docs/API.md` stays the hand-written contract (design intent, error codes,
  rules); Scramble is the complete reference. Add PHPDoc summaries/descriptions on controllers
  where the generated docs are unclear.
- **Social sign-in: Google and Facebook (2026-10-11, requested by Moe):** adults only (children
  keep invite codes, no email). Backend uses Laravel Socialite; the app signs in natively with the
  provider and sends the provider token to the API, which verifies it, links or creates the user,
  and returns a Sanctum device token like `/auth/login`. Setup instructions (Google Cloud console,
  Meta for Developers, keys in `.env`) must ship in the README with the feature. See milestone B6b.

- **AI batch generator (2026-10-11):** Laravel AI SDK (`laravel/ai`), provider Anthropic, default model
  `claude-sonnet-5-5` (`CONTENT_AI_MODEL`), structured output per challenge type, run on Horizon's own `ai` queue
  (long timeout, no automatic retries). Every item passes the type handler's validation; duplicates (normalized
  question / card text / word, any category, including rejected items) are skipped; items land as drafts and are
  published only by a reviewer. Reject = archive, never delete. Wisdom-card quotes need author, source and an author
  who died 71+ years ago; everything else must be original text. Sudoku and Math Sprint stay code-generated.
- **Admin dashboard (2026-10-17, requested by Moe):** the Filament dashboard shows stat cards and
  widgets for the things an operator checks daily: families/members/active players, plays and
  points (today, 7 days, trend), subscriptions (active, trial, grace, churn), content (published per
  category and locale, drafts waiting for review, AI batches), notifications/push health, failed jobs
  and webhook errors, and recent sign-ups. Each widget is a fixed small number of aggregate queries
  (no per-row queries; query-count test), aggregates cached for 60 s at most (dashboard figures may
  be a minute old; every list/resource page stays live). Staff-only like the rest of the panel.
- **Caching (2026-10-17, requested by Moe):** cache only where it cannot serve wrong data:
  reference data that changes only through the admin (policies, category tree, challenge types,
  settings, age bands, legal versions…) is cached forever and invalidated on every write (model
  events / the saving Action, including imports and seeders); per-member data is cached only with
  explicit invalidation on the events that change it, never TTL-only. Scores, points, answers,
  sessions, subscriptions and anything security-related (tokens, codes, throttles) are never served
  from a cache. Redis is the store; tests prove invalidation. Mechanism (2026-10-17): one helper,
  `ReferenceCache` (versioned keys, version bumped after the transaction commits, nothing stored
  from inside a transaction); cached models use `ReferenceDataBuilder`, so every Eloquent write
  (saves, mass updates, Filament reorder, seeders under `withoutEvents`) invalidates; raw SQL needs
  `php artisan reference-cache:flush`; `migrate` flushes automatically. No per-family caches yet.
- **Decisions (2026-10-22, Moe's answers):**
  - **Domains:** website `https://brainyclan.com` (`www` redirects to it), API and admin
    `https://api.brainyclan.com` (replaces every `brainyclan.app` in config/docs). Support email
    `support@brainyclan.com`, mail from `no-reply@brainyclan.com`. The backend serves the website
    from the same app/server (Caddy host routing): a bilingual landing page, `/support`,
    `/privacy`, `/terms`, `/account/delete`, `/password/reset`. These are the store listing URLs.
  - **Audience:** parents and children under 13 can both find and install the app. Google Play
    target audience: ages 6–8, 9–12, 13–15, 16–17, 18+ (mixed audience under the Families Policy):
    Families-certified ad SDK only (AdMob), no ads ever for children (policy), child-directed and
    under-age-of-consent tags where they apply, IARC rating "Everyone", Data safety form, no
    advertising ID for children. Apple: not in the Kids Category (it forbids third-party ads, which
    teens/adults on the free tier see); primary category Education, age rating 4+. All content is
    reviewed before publishing (seed bank fact-checked; AI batches need a reviewer).
  - **Ads:** free-tier teens and adults see rewarded ads (opt-in second chance); children never.
    Every ad request is non-personalized with max content rating **G**; teens are also tagged
    under the age of consent. Moe additionally blocks sensitive ad categories in AdMob (README).
    Business reason (Moe): ads on the free tier nudge families to the paid plan.
  - **Login lockout:** progressive, per email+IP, per email and per IP (`docs/API.md` Auth →
    Lockout), 429 `login_locked`; plus `POST /auth/password/forgot` with a web reset page so a
    locked-out or forgetful adult can always get back in. Replaces the "per-email throttle"
    trade-off question.
  - **Devices:** iPhone and iPad (app milestone; layouts get a max content width on tablets).
- **Central domain, brand and emails (2026-10-25, Moe):** the domain is one env line,
  `CENTRAL_DOMAIN`; every domain-bearing env value (`APP_URL`, `WEBSITE_URL/HOST`, `API_DOMAIN`,
  `ACME_EMAIL`, `MAIL_FROM_ADDRESS`, support/contact/alert addresses) is `${CENTRAL_DOMAIN}`-derived
  and config defaults fall back to it. The logo has one source of truth (`config/brand.php` →
  `public/images/brand/logo.svg` for the web/admin, `logo.png` for emails, via `Core\Support\Brand`
  with `?v=` fingerprints); it is a copy of the app's `assets/brand/owl.svg` and is updated together.
  Every email uses one template: Markdown mailables in Laravel's customised mail components (owl +
  name header, website palette, footer with the reason, support address, website, ©; en/fr; plain
  text; no tracking). `mail:preview` sends every type to a sandbox inbox (Mailtrap in dev).
- **Mission (2026-10-24, Moe):** "The world of this application should be clean and happy. It
  focuses on one mission: kids use screen devices to learn and grow rather than waste their time
  and mind." Every feature, content item, design and marketing message is checked against it:
  positive, encouraging, educational, calm; no addictive dark patterns (no endless feeds, no
  loot boxes, no manipulative streak pressure or guilt messages, no social comparison beyond the
  family), rewards tied to learning, parents in control of time and chat.
- **Content neutrality rules (2026-10-24, Moe) — apply to ALL content (seed bank, AI batches,
  wisdom cards, help pages, marketing, store listings, partner material):** no ideological or
  activist messaging from any side ("no woke culture"); no hate and nothing demeaning about any
  group; no persuasion or moralising toward a worldview ("no brainwashing"); no political or
  cultural bias (facts, not judgments; no current politics or politicians); no misinformation
  (fact-check rules); no sexual content; no content about sexuality or gender identity topics;
  religion stays excluded (decided earlier). Plain, well-established historical facts stay
  allowed when stated neutrally. Enforced in the question-bank README rules, the AI generator
  prompt, reviewer guidance (Filament review page / handbook §8) and marketing rules (§10).
  Existing content is audited; borderline items are listed for Moe, not silently deleted.
- **Picture and people rules (2026-12-23, Moe) — apply to EVERY picture and person shown (AI
  lesson pictures, illustrations, store screenshots, marketing and ads, avatars, the Clan
  characters):** Moe: "Remember that I do not want any woke, religious, or cult ideology in my app.
  Everything should look natural. I don't want girls and females with Hijab. I don't want males
  with etnic cloths or big beards. I don't want any aggressive face (unless it matches the
  scenario). I don't want anything about sexuality or LGBTQ+. I don't want a black parent for a
  white kid or vice versa." So:
  - no woke, religious or cult ideology or symbols anywhere (no religious buildings, symbols,
    rituals, prayer, flags or slogans of any movement);
  - people look natural, in ordinary modern everyday clothes (t-shirts, sweaters, jeans, dresses,
    jackets);
  - no hijab, veil, turban or other religious head coverings (weather/safety gear such as winter
    hats, sun hats and bike helmets is fine);
  - no ethnic or traditional costumes;
  - adult men are ALWAYS clean-shaven with a smooth face: no beard, no stubble, no moustache, in
    every picture (Moe 2026-12-23: "being beardless has to be consistent");
  - friendly, natural faces; no aggressive or angry expressions unless the scene calls for it;
  - nothing about sexuality or LGBTQ+ (no rainbow/pride symbols, no couples as a message);
  - members of one family in a picture share the same ethnicity and skin tone (no parent of one
    ethnicity with a child of another).
  - **recurring cast (2026-12-23, Moe: "Let's make sure you added a persona definition for each
    possible character. And maybe with a base picture of each."):** lesson pictures show one family,
    the same in every lesson: Mia (girl ~7, the heroine), Leo (her little brother ~4), Dad, Mom,
    Grandma and Grandpa, all with the same warm light-tan skin tone, dark brown hair, ordinary modern
    clothes, friendly faces; Dad and Grandpa clean-shaven. Each persona has a precise description
    and outfits in `database/data/lessons/cast.php` and an approved reference sheet (front and
    three-quarter view; table `lesson_cast_members`, Admin → Lessons → Lesson cast). Picture
    prompts name family members only as tokens (`[mia]`, `[dad:winter]`); the generator injects
    the descriptions and sends the sheets of the scene's characters (plus the previous scene) with
    every picture request. People outside the family (dentist, teacher, crossing guard, friend)
    are described generically under the same rules.
  Enforced in the lesson generator's picture house style and script prompt
  (`ScriptPrompts`), the cast (`LessonCast`), the picture-prompt word check (`ScriptValidator`:
  rules above, family members only as cast tokens, no facial hair), the review checklists
  (handbook §8.6, §10.2) and both repos' CLAUDE.md "Content rules".
- **Partner (affiliate) instructions (2026-10-24, Moe: "add instructions for affiliate
  marketers too"):** a public `https://brainyclan.com/partners` page (en/fr, website style, no
  scripts) for influencers/affiliates: what Brainy Clan is (true claims only), how the program
  works (personal code + `/r/{code}` link, what their audience gets e.g. store offer codes / web
  discount, attribution rules: first code wins, set before the first payment), commission terms
  read from config/admin defaults (rate, months, 30-day refund hold, monthly payout, currency,
  minimum payout if any), how payouts happen (manual: PayPal / e-transfer / bank, invoice/tax info
  is the partner's responsibility), rules (FTC / Competition Bureau "#ad" disclosure in every post,
  promote to parents — never target or address children, no false or medical/educational-outcome
  claims, no spam, no bidding on "Brainy Clan" search ads, no fake reviews, no cookie stuffing,
  no incentivised installs), a brand kit (logo, Clan characters usage rules, approved one-liners
  and descriptions in en/fr, screenshots from the website), FAQ, how to apply (email
  partners@ or support@ with links to channels — admin creates the affiliate and code), and the
  partner agreement summary (draft, lawyer review). Linked from the website footer and the
  handbook §11. No partner portal yet (planned: read-only stats via magic link).
- **"How to play" help center (2026-10-24, Moe):** a parents' guide at `https://brainyclan.com/help`
  (en/fr), served by the website like the other pages: short, well-sectioned articles with real app
  screenshots, a sticky table of contents and an instant search box (small script under the
  existing CSP with a nonce; without JavaScript the page still works with the contents list and
  anchors; plus a server-side `?q=` search fallback). Sections: getting started (create a family,
  invite kids with a code, sign in on a new device), playing (categories, question types, brain
  games, second chances, lives/blunders, points), goals and rewards, worlds and unlocks, Clan
  characters, family chat and reports, parent controls (difficulty, chat off, notifications,
  quiet hours, accessibility), plans and payments, privacy and safety, troubleshooting (lockout,
  forgot password, offline). Each article: 2–6 short steps, one screenshot at most, collapsed
  details. The app links to it from Profile → "How to play" and from empty/help states (deep
  links to a section anchor). Content must stay true to the product; updated with each feature.
  **Built (2026-10-24):** one page `/help` with anchors (fast; no per-section routes); content in
  `resources/help/{en,fr}.php` with `{placeholders}` from live settings/catalog (HelpCenter); search
  folds accents and drops stop words, all terms must match, else any term; the script is allowed
  by a per-request CSP nonce (`SecurityHeaders:script`), page cached privately. Article ids are a
  contract with the app (`HELP_ANCHORS`).
- **Family chat (2026-10-23, Moe):** one group chat per family, emoji text only, safe against
  XSS/script injection (plain text end to end: validated + normalized on the server, rendered as
  plain text in the app; no HTML/Markdown/links/attachments), retention free 7 days / Family plan
  1 year, only family members can see it — not even staff in Filament (no message text in the
  admin, logs, Sentry, activity log or push payloads; encrypted at rest with the app key). No
  end-to-end encryption for now (Moe: optional if complicated; it would break multi-device
  history for kids signing in with codes). Polling first (Laravel Reverb later if needed).
  Parents can turn chat off per member and delete any message. Contract: `docs/API.md` "Family
  chat". Privacy policy draft must mention the chat and its retention (lawyer review).
  **Built (2026-10-24):** `Chat` module; read marker as `family_members.chat_last_read_id`; a member
  who leaves keeps the `family_member_id` link (shown as "Former member" because the membership is
  no longer active) instead of nulling it, so account erasure still deletes those messages and
  `/me/export` still finds them; non-members get 404 (not 409 `no_family`); privacy version bumped
  to `2026-10-23` (adults/teens re-accept).
- **More categories and brain games (2026-10-23, Moe: "8 categories is not enough"; picked all):**
  8 new knowledge categories (Logic & Riddles, Language Swap EN↔FR, Inventions & Technology, Our
  Planet, Art & Music, Food Around the World, Sports & Games, Life Skills & Safety) with
  hand-written, fact-checked bilingual banks (Language Swap is language-bound: each locale learns the
  other language), plus a 17th category **Brain Games** with four new server-generated challenge
  types (`memory_match`, `pattern_sequence`, `nonogram`, `spot_difference`; contract in
  `docs/API.md` "Brain games"). Free tier still unlocks the first 3 top-level categories; new
  categories go at the end. Avoided on purpose: pop culture, celebrities, brands, current events,
  religion.
- **Three more Family-plan worlds (2026-11-08, Moe: "3 more themes for the family plan… add the image
  to the worlds collection"):** `castle` Fairy-Tale Castle / Château enchanté (warm storybook: castle
  towers, banners, friendly dragon, stars), `arctic` Polar Lights / Aurores polaires (icy blues,
  aurora, snow, polar bear and penguin friends), `robot` Robot Lab / Labo des robots (clean tech look
  for teens: friendly robots, circuits, gears, teal + orange). Unlock type `family_plan`, sorted
  after `midnight`; each with full light/dark palettes, illustrations, sounds (kids on by default),
  celebration and category-art compatibility like the phase-2 worlds; real screenshots added to the
  landing page worlds gallery and the help center. Chosen to add a fantasy, a nature-cold and a tech
  look that none of the 13 existing worlds covers.
- **Support channel without a public mailto (2026-11-08, Moe: "Doesn't that help spam bots…? Is there a
  better way to get in touch with the support team?"):** the main channel is in-app "Contact support"
  for family admins (`docs/API.md` "Support messages"), plus a no-JavaScript contact form on the
  website's `/support` page (honeypot field, signed form-time token rejecting submissions under 3 s or
  older than 2 h, per-IP rate limit; silent success for bots). No acknowledgement mail to the sender of
  a web form (it would let anyone send our mail to any address). Every message is stored
  (`support_messages`) and mailed to the support inbox with Reply-To = sender; staff reply from the
  Filament "Support inbox" (reply mail in the shared template, history kept, status new/open →
  answered → closed) and a dashboard card shows new messages. `support@` stays visible only where
  required (privacy policy, terms, Google Play listing), as plain text with light HTML-entity
  obfuscation; every other "contact us" links to the form. Personal data: in `/me/export`, deleted
  with the account, retention 1 year after closing (2 years max).
- **Categories 18–20: level-up puzzles (2026-11-08, Moe: "I'd like to have 20… variable
  difficulty… from kids to adults"; suggested math crosswords, the rest left to Claude):**
  Cross Math (number-lattice math crossword, + − × ÷ with normal precedence), Mazes (perfect
  mazes 5×5 → 16×16 with stars to collect) and Code Breaker (Mastermind-style deduction with Clan
  avatar pegs). Each is a top-level category with four levels (Starter 1–3, Explorer 4–6, Expert
  7–8, Master 9–10), all server-generated and server-verified (contract in `docs/API.md`
  "Level-up puzzles"). Chosen because they scale cleanly from a 4–6-year-old to an adult, need no
  written content (no translation or content-audit load) and train different skills from the
  existing games: arithmetic fluency, spatial planning, logical deduction. Placed after Life
  Skills, so the free tier is unchanged. Considered and left out: KenKen (overlaps Sudoku + Cross
  Math), sliding tiles (little learning value), word ladders (needs per-language dictionaries).
- **Landing page v2 (2026-10-23, Moe: "too simple, not motivational… show what the game is and
  how it looks without reading"):** visual-first page: hero with real app screenshots in phone
  frames (several worlds), a swipeable worlds gallery (CSS scroll-snap, works without JS; tiny
  optional enhancement script allowed only under the existing CSP with a nonce), "How it works"
  in 4 illustrated steps, categories with the Clan category art, "Meet the Clan" character strip
  (kids + parents + grandparents), real game screens (question, Sudoku, word search, goals,
  leaderboard). Images are real screenshots of the app from the demo family (no personal data),
  optimized WebP with fallback, lazy-loaded, explicit sizes, total page weight ≤ 2.5 MB. No
  cookies, trackers or external hosts. All claims stay true to PLAN/API. en + fr.
- **Theme worlds (2026-10-23, Moe):** theme keys gain `jungle`, `space`, `neon` (app-side design
  in the frontend PLAN); member `accessibility.sound_effects` (null|bool) with policy default
  `accessibility_defaults.sound_effects` (child true, others false; editable per age band in the
  admin). **Phase 2 (2026-10-23):** keys `sea`, `dino`, `sticker`, `lofi`, `nature`, `midnight`;
  a world catalog (key, order, unlock type free/points/streak/family_plan, threshold) stored as
  reference data editable in Filament (cached via ReferenceCache, invalidated on write); unlock
  evaluation per member from lifetime points + longest streak + family tier in a fixed number of
  queries (not cached); `GET /me/worlds`, admin `GET /family/members/{member}/worlds`, 403
  `world_locked`, Member `theme_unlocked` (see `docs/API.md`).
- **Launch question bank and French content (2026-10-17):** while the AI generator waits for an API key, the
  launch bank is hand-written as seed data in `database/seeders/data/questions/*.php` (one file per area, stable
  `id` per entry, English plus an optional French version; language-specific items such as spelling or idioms may
  exist in one language only). Seeded items are published (source `seed`) after a separate fact-check pass; Moe can
  archive any item in Filament. Rules: well-established facts only (no records, populations, "current" holders,
  disputed facts), exactly one defensible answer, plausible but clearly wrong distractors, original wording,
  child-safe. Translations share a `translation_group`; a member whose locale is not `en` gets the item in their
  locale and the English item only when no translation of it is published (picker dedupe, one `NOT EXISTS`).
- **Goals that explain themselves + chat reactions (2026-11-11, Moe).**
  - **What Moe hit:** "Pizza Friday" stayed at 0 because it only counts World Geography, and
    Jordan joined after the goal was made.
  - **New goal options:**
    - Plans gain `everyone`: the whole family, and newcomers join every `everyone` plan, including
      its open period.
    - Plans gain `all_categories`: any category counts.
    - The migration sets `everyone = true` on existing plans and adds missing active members.
      This is pre-launch, so the only existing goals are demo and test data.
  - **Goal UI:**
    - Cards say what counts and who plays.
    - Category tiles and the results screen show which goals a game counts toward. The app works
      this out from the plans it already has; there is no new endpoint.
  - **Chat reactions:**
    - A fixed, kid-safe set of 6: ❤️ 👍 😂 😮 🎉 ⭐. Kept to a fixed set so moderation stays trivial.
    - One reaction per member per message.
    - No push.
    - Polled through a cursor endpoint next to `after`.

- **Shared devices and profile PINs (2026-12-12, Moe: "a family of 6 needs 6 devices").**
  - One tablet for everyone: an adult admin turns a device into a **shared device** ("Family device";
    "Class device" in a Classroom). It opens on a "Who's playing?" picker; picking a profile gives the
    device a normal token for that member only, so everything stays separate. Every plan, free included.
  - **PINs, not one shared pass key** (Claude's advice, Moe agreed): a single key would let a child
    become the parent or play as a sibling. PIN = 4–8 digits (Moe), never called a password.
    - Adults: always need a PIN, set by themselves.
    - Family plans: a child's or teen's profile is open unless an admin sets a PIN; a parent's PIN also
      unlocks it.
    - Classroom (Moe): students set and change their **own** PIN and no one else's PIN unlocks it, so
      "no one can play as them". A teacher can only clear a forgotten PIN; the student sets a new one
      with their code card or with a teacher's PIN typed for setup only.
  - Safety: per-member PIN lockout (5 wrong → 5 min, 15 min, 60 min), per-device limit, back to the
    picker after `shared_devices.auto_lock_minutes` (5) idle or in the background, 12 h profile tokens,
    one member signed in per shared device at a time. Contract: API.md "Shared devices and profile PINs".
  - **Family round ("Pass the tablet", 2026-12-13, Moe: "You can build it now"):** 2–6 players take turns
    on one device, each answering easy multiple-choice questions at their own level; a family scoreboard at
    the end; every player's points go to their own account (one hidden play session per player,
    `mode: "family_round"`). Joining uses the same PIN rules as the picker (an adult admin starting it covers
    family children; self-set PINs must be typed by their owner). No `family_activity` push. Contract: API.md
    "Family round".
- **Watch & Learn lessons (2026-12-22, Moe).** Short illustrated, narrated lessons followed by a few questions.
  - **Names:** the bottom tab **Play** becomes **Explore** (fr « Explorer »; first Learn, renamed 2026-12-23 by Moe) with a switch **Games | Videos**
    (fr « Jeux | Vidéos »); docs and website call the section "Watch & Learn" (fr « Regarde et apprends »).
  - **Length:** 30–180 seconds per language for now (Moe; settings `lessons.min_seconds` /
    `lessons.max_seconds`, checked when publishing). Some categories may get longer lessons later.
  - **Free plan:** 2 categories × 3 lessons (tier settings `lessons.max_categories` /
    `lessons.max_lessons_per_category`, editable in Settings); paid plans: everything. Locked ones are
    listed with an upgrade hint.
  - **Points only on the first completion** of a lesson (later runs are practice, 0 points; a restarted
    run never pays a question twice), through the normal ledger, so goals, leaderboard and streaks count
    them. Lesson questions are never used by games, warm-ups or family rounds.
  - **Storage = S3-compatible object storage, read only through a CDN.** Content-hashed paths
    (`lessons/{uuid}/{name}-{hash}.{ext}`) with `Cache-Control: public, max-age=31536000, immutable`, so
    caches keep files forever and a change is a new URL. The API only returns CDN URLs (`MEDIA_CDN_URL`).
    - **Production: Cloudflare R2** with the custom domain `cdn.brainyclan.com` (no egress fees, Cloudflare's
      CDN in front, S3 API for writes). **Alternative: DigitalOcean Spaces + its CDN** (same code, other env).
    - **Local: SeaweedFS** (`chrislusf/seaweedfs:4.59`) plus a small nginx "cdn" container (GET/HEAD only,
      cache headers, no listing). Why: MinIO stopped publishing community images (Oct 2025) and its open-source
      repository went into maintenance mode (Dec 2025); SeaweedFS is actively maintained (Apache-2.0), one
      light container (master + volume + filer + S3), works with Laravel's s3 driver (path-style), and has a
      filer UI to browse files. Garage needs an extra cluster-layout and key setup step; RustFS is newer and less proven.
  - Generation (Claude script + Gemini pictures and narration, `lessons:generate`) saves lessons as `review`;
    an admin reviews and publishes. Contract: API.md "Lessons".

## Working rules

- One milestone at a time. At the end of each, stop, summarize what was built and explain how to test it.
- Never commit. Moe reviews and commits from PhpStorm.
- Run every PHP, Composer, Artisan, Pest, Pint and PHPStan command through `docker compose exec app ...`.
- Check the current stable version of a package before adding it.
- Each milestone is done when: migrations, models, factories and seeders exist for new tables;
  Pest tests cover every Action and endpoint touched and pass; Pint and PHPStan (level 5) are clean;
  a Filament resource exists for any new content or settings table; every new or changed
  endpoint appears correctly in the Scramble docs (`/docs/api`); no N+1 queries (lazy loading is
  off in tests; list endpoints and Filament tables have query-count tests); `PROGRESS.md` is updated.

## Milestones

### B0 — Local environment
- Run `scripts\setup.ps1`: image build, Composer packages, Filament, Horizon, Sanctum, Pest, Larastan, IDE helper, Boost.
- Confirm `/up`, `/admin`, `/horizon` and Mailpit work; `pest`, `pint --test` and `phpstan` pass on the skeleton.
- Connect PhpStorm: remote PHP interpreter from the `app` service, database tool on `127.0.0.1:3307`, Boost MCP.

### B1 — Foundation
- Module layout `app/Modules/<Name>/{Models,Actions,Events,Listeners,Http,Policies}` with autoloading and a base module service provider.
- API versioning: `/api/v1` route group, JSON:API-style resources, consistent error format, rate limiting.
- `GET /api/v1/health` (JSON) for the app; `min_app_version` from settings.
- `HasApiTokens` on `User`; Sanctum device tokens.
- Activity log for the admin (audit trail).

### B2 — Identity, Family and invites
- Tables: `users` (birth year and month, locale, optional email/password), `devices`, `families`, `family_members`, `invites`.
- Age-band resolution and `PolicyResolver` (`age_bands`, `settings` tables) — ads allowed, difficulty range, data rules.
- Endpoints: adult sign-up and sign-in, create family, create invite (nickname + birth data), join with invite code (device-bound token, no password for children), list members, update member (difficulty override, accessibility).
- Filament: families and members (read-mostly, children by nickname), age bands, settings and feature flags.

### B3 — Content
- Tables: `categories` (tree, per-locale names, age range), `challenge_types`, `content_items` (payload and answer separated), `tags`, `content_batches`.
- `ChallengeType` interface and registry: validate payload, prepare for client (no answers), check answer, score.
- Filament: category tree editor, content items with filters and bulk actions, CSV import, content preview per age.
- Seed the 8 launch categories and their sub-scopes.

### B4 — First challenge types end to end
- Multiple Choice and Wisdom Card handlers with tests.
- About 50 seed items each.

### B5 — Play and Scoring
- Tables: `play_sessions`, `session_items`, `second_chances`, `member_item_history`, `point_entries`, `member_period_totals`, `streaks`.
- Start session (items without answers), submit answer (server checks), blunder cap, redemption round, free second chances for the Family tier.
- Append-only points ledger; events `AnswerSubmitted`, `SessionCompleted` with queued listeners for totals and streaks.

### B6 — Goals
- Tables: `goal_plans`, `goal_plan_scopes`, `goal_plan_members`, `goal_periods`.
- Periods in the family's timezone; scheduled job closes ended periods, writes results, opens the next one.
- Competition ranking vs cooperation team total; real-world reward text; history endpoints.

### B2b — Member sign-in without email
- Per `docs/API.md` (2026-10-11 changelog): `sign_in_codes` table, `POST /family/members/{member}/sign-in-codes`,
  `POST /auth/code`, member devices list/revoke, admin-managed member `email`, `PUT /me/password`,
  policy `email_login_allowed`. Filament: show a member's email login and devices; issue a code for support.

### B6a — API documentation (Scramble)
- Install `dedoc/scramble`, document all `/api/v1` endpoints with the Sanctum bearer scheme.
- Review the generated docs per module; add PHPDoc summaries, response examples and error codes
  where Scramble can't infer them. Keep it current in every later milestone (definition of done).

### B6b — Social sign-in (Google, Facebook)
- Contract first: add `POST /auth/social/{provider}` (`google` | `facebook`) to `docs/API.md`
  (body: provider token + device name; response like `/auth/login`; error codes for an invalid
  token, an email already used by a password account, and child accounts).
- Laravel Socialite (check the current version), a `social_accounts` table (user_id, provider,
  provider_user_id, email) so one user can link several providers; verify tokens server-side
  (Google ID token, Facebook access token via the Graph API); link by verified email or create
  a new adult user; never for children.
- Pest tests with faked provider responses; Filament shows linked providers on the user.
- **README setup guide** (step by step for Moe): Google Cloud console project, OAuth consent
  screen, client IDs for Android, iOS and web; Meta for Developers app, Facebook Login product,
  app ID/secret, Android key hashes and iOS bundle ID, app review for public use; the `.env` keys.
- Note: Apple requires **Sign in with Apple** when an iOS app offers third-party sign-in
  (App Store guideline 4.8) — plan it in the same milestone or before store submission.

### B6c — Sign in with Apple (requested by Moe, 2026-10-15)
- Status of the other providers: **Google and Facebook are done (B6b)**; Apple is added here so the
  iOS app can ship (App Store guideline 4.8: an app offering third-party sign-in must offer Sign in
  with Apple too).
- `POST /auth/social/apple` per `docs/API.md`: verify Apple's **identity token** (JWT signed with
  Apple's keys from `https://appleid.apple.com/auth/keys`, `iss` `https://appleid.apple.com`,
  `aud` = the iOS bundle ID or the web Services ID, `exp`, nonce when sent); `sub` is the stable
  user id; the email may be a private relay address; the name is only sent by the app on the very
  first sign-in. Link/unlink like Google/Facebook.
- **Account deletion** (App Store guideline 5.1.1(v), required for any app with account creation):
  `DELETE /me` for adults (and the owner deleting the family) plus Apple token revocation
  (`/auth/revoke` with the authorization code → refresh token, client secret JWT signed with the
  Sign in with Apple key). Plan it in this milestone or before store submission.
- **README setup guide** (step by step for Moe): Apple Developer account → App ID with the "Sign in
  with Apple" capability → Services ID + return URL for web → key (.p8, Key ID, Team ID) for
  token revocation → `.env` keys → test on a device/TestFlight.

### B7 — Remaining launch content
- Sudoku (seeded generator, verified on submit), Word Puzzles, Math Sprint (generated by code, age-scaled).
- AI batch generator page in Filament using the Laravel AI SDK; review and approve flow.
- Content for all 8 categories.

### B8 — Billing, ads and notifications
- RevenueCat webhooks (idempotent via `webhook_events`), `subscriptions`, entitlement checks, tier limits.
- Server-side verification of rewarded-ad second chances.
- Push tokens, reminders, family activity alerts, quiet hours.

### B9 — Production
- Production Docker image (multi-stage, OPcache on, no dev deps), `docker-compose.prod.yml` with
  Caddy (automatic HTTPS), MySQL, Redis, Horizon, scheduler; health checks and restart policies.
- Backups: nightly `mysqldump` (compressed, encrypted) to an off-site target (Hetzner Storage Box or
  S3-compatible), retention 14 days, restore drill documented.
- Sentry (`sentry/sentry-laravel`, approved in the design doc) with PII scrubbing (no child data).
- Step-by-step deploy guide for Moe: Hetzner VPS sizing (CX22 ≈ €5/month fits the budget), SSH keys,
  firewall, Docker install, DNS for brainyclan.com (website) and api.brainyclan.com, `.env` for production, first deploy, updates,
  rollbacks, monitoring.
- Privacy policy, terms and parental consent support in the API per `docs/API.md` "Legal, consent
  and privacy (B9)" — drafts must be reviewed by a lawyer before store submission.

### B10 — Pricing, affiliates and web checkout (Paddle) (planned 2026-10-24, Moe)
Decisions (Moe, 2026-10-24):
- **Pricing (Family plan, per family up to 7 members):** monthly US$6.99 / CA$8.99; 6 months
  US$29.99 / CA$39.99; annual US$49.99 / CA$64.99 (highlighted). 7-day free trial on 6-month and
  annual. Launch offer "founding families": 50% off the first year (store offer codes / Paddle
  discount). Store fee assumption: 15% (Google subscriptions; Apple Small Business Program). Prices
  live in the stores, in Paddle and in RevenueCat offerings — never hard-coded in the app; the
  website reads display prices from config.
- **Store product IDs (2026-10-24, docs fix):** the same IDs in App Store Connect and Google Play:
  `brainyclan_family_monthly`, `brainyclan_family_6months`, `brainyclan_family_annual`; all
  attached to the RevenueCat entitlement `family` (READMEs and the app's `docs/STORE.md` use these).
- **Web checkout = Paddle (merchant of record), not plain Stripe:** Moe does not want to handle
  sales tax; Paddle is the legal seller and collects/remits GST/HST/QST, US sales tax and VAT
  (fee ≈ 5% + 50¢). Same prices as the stores at launch. Rules: the website, emails and social
  posts may promote web checkout everywhere; inside the app, link to web checkout only where the
  store rules allow it (currently the US storefronts) — re-check Apple 3.1.1/3.1.3 and Google
  Play payments policy right before building; elsewhere the app only offers store purchases, and a
  plan bought on the web unlocks the app (multiplatform rule: the same plan is also sold in-app).
- **Affiliate program (in-house, commission-based):** influencer codes + links, commission on
  net revenue, monthly manual payouts; no third-party tracking/fingerprinting SDKs (kids app,
  Families Policy, ATT). Influencers promote to parents, with #ad disclosure.
Scope (backend):
1. **Billing sources:** the family's tier keeps one source of truth on our server. Add Paddle
   Billing: checkout created server-side for an adult admin (`POST /family/web-checkout` → Paddle
   checkout URL with `custom_data { family_id, affiliate_code? }`), Paddle webhooks
   (`/api/v1/webhooks/paddle`, signature-verified, idempotent like RevenueCat) for
   subscription.created/updated/canceled/past_due and transaction.completed/refunded, mapped to
   the same subscription states (active/trial/grace/expired) and `ApplyFamilyTier`. A family
   can't hold two active plans: block web checkout when a store plan is active and vice versa
   (paywall shows "managed in the App Store / Google Play / on the web"). If RevenueCat's Paddle
   integration is mature at build time, prefer routing Paddle through RevenueCat (one entitlement
   source); decide then and record it.
2. **Customer portal:** `GET /family/web-subscription/manage` → Paddle customer portal link
   (cancel, card update, invoices). Refunds/cancellations handled by Paddle.
3. **Affiliates:** tables `affiliates` (name, contact, payout method note, commission_rate default
   25%, commission_months default 12, status), `affiliate_codes` (code unique, case-insensitive,
   affiliate_id, optional store offer-code ids and Paddle discount id, active), `family_attributions`
   (family_id unique, code, source link|code|offer_code|web_checkout, first-touch, locked at the
   first paid transaction, editable only by staff), `commission_entries` (append-only ledger like
   points: family, affiliate, source event id unique, gross, store/Paddle fee, tax, net,
   commission, currency, status pending → payable after a 30-day refund window → paid; refunds and
   chargebacks add negative entries). Sources: RevenueCat webhooks (store purchases incl.
   `offer_code`) and Paddle webhooks. Endpoints: `POST /family/referral-code` (admin, once, before
   the first paid transaction), website `/r/{code}` landing variant (code banner + passes the code to
   web checkout; no cookies/fingerprinting). Filament: affiliates, codes, attributions, monthly
   payout report + CSV, "mark paid". Optional later: read-only influencer stats page via magic link
   (counts and amounts only, never family identities).
4. Privacy/legal: privacy policy + terms drafts mention Paddle as seller for web purchases and the
   referral code; Paddle seller onboarding needs the website, pricing, terms, refund policy and
   support email live.
Contract to be written in `docs/API.md` before building (coordinator).
Build decisions (backend, 2026-10-24):
- **Paddle directly, not through RevenueCat:** the contract defines our own signed Paddle webhook; it keeps
  one source of truth on our server without another RevenueCat product to configure. RevenueCat stays for the
  stores. Revisit only if the app needs RevenueCat's entitlement to include web purchases.
- **One subscription row per family and provider** (`unique(family_id, provider)`); the tier is `family` while
  any row is entitled, so the providers never overwrite each other; a double purchase (race) keeps both and is
  flagged for support. No website login: the subscribe form emails a one-time link (30 min) that creates one
  Paddle transaction (re-opening it returns to the same checkout). Hosted checkout preferred; `/subscribe/pay`
  (Paddle.js) is the fallback default payment link.
- **Commission** in minor units per currency (+ USD when the source gives it); RevenueCat net uses its
  estimated `tax_percentage` / `commission_percentage` (fallback 15% store fee), Paddle net = `earnings`.
  Refunds mirror the sale they reverse (same affiliate and rate) or add nothing. Payouts grouped by affiliate,
  month of the revenue event and currency; "mark paid" is admin-role only and logged.

### B11 — Ops hardening (from the operations handbook review, 2026-10-24)
- Horizon: route long-wait/failed-job notifications (mail to support@ or a webhook), schedule
  `horizon:snapshot` (metrics graphs), and add a scheduler heartbeat (a cache timestamp written every
  minute and checked by health).
- `/api/v1/health` deep mode for monitoring (MySQL, Redis, queue/scheduler freshness), still cheap,
  no secrets; the app keeps using the shallow check.
- Dashboard: count AdMob SSV rejections (and later Paddle webhook failures) next to RevenueCat
  webhook errors.
- Staff roles: a read-only "support" role in Filament (no edits, no chat — chat is never visible
  anyway) and a staff action to start a child's data export/deletion on a parent's verified request.
- App: `env` for EAS `preview`/`development` profiles so builds never fall back to localhost.
- **Backend done 2026-10-24.** Decisions: deep check is a separate route `GET /api/v1/health/deep`
  (token header `X-Health-Token`, 404 without a configured token; 503 on a critical failure);
  alerts by mail to `OPS_ALERT_EMAIL` plus an optional generic `{"text"}` webhook (Horizon's Slack
  channel would need a new package); failed-job alerts are our own listener (Horizon has none);
  SSV rejections are daily counters in `webhook_rejections` (no payloads), not `webhook_events`;
  `users.staff_role` (`admin`/`support`) replaces `is_staff`; Horizon is admin-only; the staff
  export goes only to the family owner's account email and is sent synchronously (never queued
  with the data); both staff privacy actions apply to child accounts (no own login) only.

### B12 — Plans: Family, Big Clan and Classroom (2026-11-20, Moe)
Moe's decision (2026-11-20): four plans, built now, before launch. This is pre-launch, so there
are no existing paying families to protect. Done in steps; after each step the docs are updated
and both repos are committed.

| Plan (`tier`) | For | Members | USD mo / 6 mo / yr | CAD mo / 6 mo / yr |
|---|---|---|---|---|
| Free (`free`) | trying it | 2 | – | – |
| Family (`family`) | parents + kids | 6 (was 7) | 6.99 / 29.99 / 49.99 | 8.99 / 39.99 / 64.99 |
| Big Clan (`big_clan`) | grandparents, cousins, homeschool groups | 12 | 9.99 / 39.99 / 69.99 | 12.99 / 52.99 / 89.99 |
| Classroom (`classroom`) | teachers, tutors, coaches | 37 (1 teacher + 1 co-teacher + 35 students) | 14.99 / 69.99 / 119.99 | 19.99 / 89.99 / 159.99 |

- **What each plan includes:**
  - All paid plans have the same features: categories, goals, second chances, no ads, 365-day chat and `family_plan` worlds.
  - 7-day trial on 6-month and annual.
  - Founding-family offer unchanged.
- **Why Big Clan rather than Classroom:**
  - Classroom is the most expensive plan and allows only **2 adults**.
  - Big Clan allows any number of adults and co-admins (grandparents each with their own account).
  - Classroom adds group-management tools that a family doesn't need.
- **Profanity filter is in every plan, on by default.** Safety is never a paid upsell. The
  Classroom-only chat tool is "Announcements only".
- **Steps:**
  1. **Plan tiers:**
     - Tier values, per-tier settings, and RevenueCat entitlements and offerings per tier.
     - Store product ids `brainyclan_{tier}_{monthly|6months|annual}`. The App Store puts them in
       one subscription group, so up- and downgrades are handled by Apple.
     - Paddle prices per tier, and the web subscribe flow with `tier`.
     - `GET /pricing` per tier; the app paywall gets a plan picker.
     - Website: plans section with 4 cards, a **use-case slider**, and the subscribe page with a tier picker.
     - Help center, READMEs, terms wording and admin.
  2. **Chat safety:**
     - Server-side profanity filter (en + fr word lists, masked with ★), a family setting, on by default.
     - Classroom chat modes: `normal`, `announcements` (only the teacher and co-teacher post;
       students read and react) and `off`.
  3. **Classroom tools:**
     - The 2-adult cap (teacher + co-teacher) with an "adult seats" limit.
     - Roster bulk add (paste names) and printable sign-in code cards.
     - Class summary export (CSV + PDF: nicknames, points, games, accuracy, streaks).
     - **"Archive & start new year"**: a guided reset with checkboxes for students, points and
       history, chat, and goals. The export is offered first. It cannot be undone; the teacher
       retypes the class name to confirm.
     - The teacher's consent statement at Classroom sign-up ("I'm authorised by my school, or I
       have parents' consent"), stored with a version.
     - A draft Classroom terms page. **The lawyer reviews it before launch.**
     - **Decisions written into the contract (API.md "Classroom tools"):**
       - "Clear points" starts a **season** (`season_started_at`). Family totals count from it.
         The ledger stays append-only, so this never deletes or rewrites point entries.
       - Roster students get one class-wide birth year, and each student can override it. This
         keeps age rules correct without asking for exact birthdays.
       - Code cards are one-time sign-in codes that last 14 days.
       - **Admins must be adults, on every plan.** This closes a gap: a child could be promoted to admin.
  4. **FTUE (first-time user experience) per plan.** Done 2026-11-21 (backend); contract in API.md "Onboarding (FTUE)".
- **Status (2026-11-21):**
  - Step 1 is done (backend `11a0d7d`, app `db88b31`).
  - Step 2 is done (app `e44b646`, backend in the "Chat safety" commit).
  - Step 3 is done (backend 2026-11-21: adult seats, consent statement, setup state, roster, code cards, class summary JSON + CSV, archive & new year with points seasons; decisions in API.md "Classroom tools" → "Built").
  - Step 4 is done (backend 2026-11-21: `GET /me/onboarding`, `POST /me/onboarding/{step}` and `/dismiss`, per-user progress, server-derived steps, server-picked flow; contract in API.md "Onboarding (FTUE)", from the app's FTUE-CONTRACT.md). B12 is done on the backend.
- **Later, not planned yet:** changing the tier of a plan bought on the web (Paddle). For now it
  is cancel and resubscribe; store plans change tier inside the store.

#### FTUE plan (step 4, built 2026-11-21)
Goal: nobody feels lost after signing up. These are the principles; each plan and role then has its own flow.

**Principles**
- Short and skippable.
- Never blocks play.
- Server-stored progress, so a second device doesn't repeat it.
- i18n en/fr.
- Respects reduced motion and the member's world.
- Measured only with our own counters, never a third-party SDK.

**Building blocks**
- **Server:** `GET /me/onboarding` → `{ steps: { key: done_at|null }, dismissed_at }`; `POST /me/onboarding/{step}` marks a step done; `POST /me/onboarding/dismiss`. Step keys are per flow.
- **App:**
  - A "Getting started" checklist card on Home (n / m, dismissible).
  - One-time coach marks the first time someone opens Play, Goals and Chat.
  - Celebration on the last step.

**Flows**
- **Family / Big Clan owner (and Free):**
  1. Welcome, three cards: play together, family goals, safe chat.
  2. Create the family.
  3. Pick your world.
  4. Add the first member: invite, or a child with a sign-in code.
  5. First quick game (5 questions).
  6. Suggested first goal: the "Pizza Friday" template, everyone, all categories.
  7. Say hi in chat.
  - Big Clan adds "invite another adult as co-admin".
- **Member joining by invite (kid / teen / adult / senior):**
  1. Welcome from the family's name.
  2. Avatar and world.
  3. First game.
  4. "Here's your family goal".
  - Seniors get larger text by default; kids get fewer words and icons.
- **Classroom teacher:**
  1. Classroom welcome.
  2. Class name, grade and the consent statement.
  3. Paste the roster.
  4. Print the code cards.
  5. Choose a chat mode (default: Announcements only).
  6. First class goal.
  7. "How the end of the year works" (export, then archive & new year).
  - Optional: invite a co-teacher.
- **Classroom student:**
  1. Sign in with a code card.
  2. Avatar.
  3. First game.
  4. The class goal.
  - There is no chat step when chat is in announcements or off mode.
- **Paid upgrade (any plan):**
  - A one-time "what's new for you" sheet after the tier switches, e.g. Big Clan: "invite up to 12".
- **Get ready for it in steps 1–3:**
  - Flows are keyed by `policy.tier` plus role and age band, so the app can choose the flow from
    `/me` alone.
  - Classroom setup state (consent done, roster added, codes printed) must be readable from
    the API so FTUE can tick those steps.
- **Built (2026-11-21) — decisions:**
  - The app wrote the exact contract (`Brainy-Clan-Frontend/docs/FTUE-CONTRACT.md`, 24 step keys);
    API.md "Onboarding (FTUE)" holds it now.
  - Progress is per user (one row, `onboarding_progress`). Facts the server can see (family created,
    member added, co-admin, first game, first goal, first chat message, Classroom consent, roster, code
    cards, signed in with a code) are **derived** from real data, never trusted from the app; POSTing one
    is 422. Once true they are stored and stay done.
  - The server also picks the flow from tier + role (`flow`, `required_steps`, `optional_steps`, additive).
  - Constant query count: at most one query for all derived checks.
  - Erased with the account, part of `/me/export`.
- **Warm-up first game (2026-12-12, Moe: "the first game takes too long"):** the `first_game` step starts
  `POST /play/sessions { mode: "warmup" }` — `play.warmup_items` (default 2) easy multiple-choice items
  (difficulty ≤ `play.warmup_max_difficulty`, 2) in a server-picked category (`play.warmup_categories`, first
  one the member may play by age and tier with enough items), completed after the last answer, right or wrong
  (never failed, so no second chance). Counts like a normal game (points, streak, goals, leaderboard) and
  completes `first_game`. Only while `first_game` is not done, else 409 `warmup_unavailable` (the app opens the
  category picker). Contract in API.md "Warm-up game (FTUE, 2026-12-12)".

### B13 — Shared devices and profile PINs (2026-12-12, Moe)
One tablet for the whole family or class, with a "Who's playing?" picker and profile PINs (decision
above, "Shared devices and profile PINs"). Contract: API.md "Shared devices and profile PINs".
- **Status (2026-12-12):** backend built (PINs and lockout, shared devices, picker, switch, teacher-PIN
  setup, device key on real sign-in, 12 h profile tokens, admin panel list + "Turn off"); clarifications in
  API.md "Built (2026-12-12)". Next: the app (picker, PIN pad, auto-lock) and Moe's device tests.
- **Family round "Pass the tablet" (2026-12-13):** backend built (`/family-rounds`: start with the picker's PIN
  rules, round-robin turns, one hidden `family_round` session per player, answers, abandon, current, hourly idle
  abandon; Policy `family_round`); clarifications in API.md "Built (2026-12-13)". Next: the app screens.

### B14 — Watch & Learn lessons (2026-12-22, Moe)
Short illustrated, narrated lessons (30–180 s) followed by questions (decision above, "Watch & Learn
lessons"). Contract: API.md "Lessons".
- **Status (2026-12-22):** backend built: tables, models, media disk + CDN helpers, SeaweedFS + nginx "cdn" in
  docker-compose, policy `lessons`, `/lesson-categories`, `/lessons/*`, lesson play sessions, family view,
  Filament "Lessons" group (categories, lessons with scenes, questions, preview, publishing rule), the 6 starter
  categories; clarifications in API.md "Built (2026-12-22)". In parallel: the generator (30+ starter lessons)
  and the app (Explore tab, Games | Videos).
- **Next:** create the R2 bucket, token and `cdn.brainyclan.com` (LAUNCH_CHECKLIST), review and publish the
  generated starter lessons, Moe's device tests.

## Open questions
- **Answered by Moe (2026-10-22)** — see "Decisions (2026-10-22)" above: iPhone + iPad; Play
  target audience includes children (Families Policy); website `brainyclan.com`, support
  `support@brainyclan.com`; teens on the free tier see rewarded ads (age-appropriate only); login
  lockout designed by Claude; UMP message set up by Moe with the AdMob account.
- **Still waiting for Moe:**
  1. ~~Norton~~ — done 2026-10-22 (root cert in `docker/php/extra-ca/`, container rebuilt, outbound HTTPS OK).
  2. Lawyer review of the legal drafts, company details (`LEGAL_*`), then `LEGAL_DRAFT=false`.
  3. Accounts (Moe, a weekend): Hetzner, Apple Developer, Google Play Console, RevenueCat, AdMob
     (+ UMP message), Sentry, SMTP provider, Anthropic API key; production review account.
  4. ~~Mascot~~ — answered 2026-10-22: the Clan characters with Ollie the owl as leader and app icon.
  5. External AI agent team (Grok Bot) at launch: if it reads support emails or user data, that is
     personal-data processing by a third party — decide with the lawyer (DPA, privacy policy
     mention, what data it may see); the handbook already forbids sending personal data to
     external AI services until this is decided.
  6. Paddle seller account (web checkout, B10) once the website, terms and refund policy are live.
- Production hosting: same Docker images on Hetzner (default) or Forge without Docker.
- CIPO and USPTO trademark search for "Brainy Clan".
