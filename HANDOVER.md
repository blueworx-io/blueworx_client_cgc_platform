# HANDOVER

For the production dev team. Updated at the end of every milestone. Spec: `docs/BUILD_BRIEF.md`.

Current state: **M3 Regions, groups and draw engine, v0.4.0.** Checked: 186 PHPUnit tests and 12 Playwright tests for M3 (54 with the earlier milestones) pass.

## What is real vs mocked

| Area | Status |
|---|---|
| Custom tables, roles, Clock, Settings, audit logger | Real (M0) |
| Handicap engine, stroke allocation, handicap snapshots, course/tee/hole data with validation, Stableford and matchplay scorers | Real (M1) |
| Sign-up, sign-in link, teams, invites, entry rules, player profile and tier badge, handicap verification queue, registration funnel, audit of refunds and decisions | Real (M2) |
| Payments (`PaymentGateway`) | Mocked (M2): `MockGateway` |
| Email (`Notifier`) | Mocked (M2): demo mode logs to `cgc_email_log` and sends nothing |
| WHS handicap | Manual (M2): the player types the index and uploads a screenshot, an organiser decides. No lookup yet |
| Championship template (four stages, regions, Regional Final venues, 2027 date grid), group builder, draw (seeding, byes, preview, swap, publish), pre-linked Main and 2nd Chance fixtures | Real (M3) |
| Match lifecycle (proposals, results, auto-advance), results storage | Not built yet (M4+) |
| Wedge scoring link | Will be mocked (M5) |

## Mocks and the interface a real version must implement

- **Payments:** `Domain/Payment/PaymentGateway` has `createCheckout( team_id, amount_pence, currency )`, `refund( provider_ref, amount_pence, reason )` and `handleWebhook( raw_body, headers )`, each returning a `GatewayResult`. `Infrastructure/MockGateway` is the demo copy: no keys, no network, fake references `demo_pi_xxx` and `demo_re_xxx`, and the setting `mock_payment_fail` makes every payment fail. `PaymentService::gateway()` is the one place to choose a real provider. No URL calls `handleWebhook` yet.
- **Email:** `Infrastructure/Notifier::send( to, template, data )`. Templates are `templates/emails/<name>.php` (a theme can override with `cgc/emails/<name>.php`). In demo mode nothing is sent and the whole message, including sign-in links, is stored in `cgc_email_log` and shown on the Email outbox screen. Outside demo mode it uses `wp_mail` and stores no body.
- **WHS handicap:** the `ManualProvider` of the brief is the profile form plus the verification queue. The `MockLookupProvider` ("Check handicap" button) and the `HandicapProvider::lookup()` interface are **not built**.

## Known shortcuts and limits

- M2 forms post to `admin-post.php` handlers (`Http/PortalActions`, `Http/Admin`) instead of the REST routes in the brief. The rules live in `Infrastructure/Registration`, `PaymentService`, `HandicapService` and `TeamRepository`, so REST controllers can call the same code. Handlers check a nonce and a capability; the services check "is the captain".
- Handicap screenshots are saved as private media items with a random file name, but the file can still be opened by its address. Production should store them privately and serve them through a checked route.
- Password sign-up does not verify the email address. A sign-up without a password emails a sign-in link instead. Rate limits (`Infrastructure/RateLimiter`, in transients) are per address and per IP and are demo-grade. The filter `cgc_rate_limit` changes them (the test site raises them).
- The portal needs a page holding the `cgc/player-portal` block (page layout "Player portal page"). The plugin finds it when the page is saved and stores its id in the `portal_page_id` setting. Email links fall back to the home page if there is none. The plugin does not create or lock pages: the site's shared page lock must cover that page.
- Entry rules are checked when the captain pays, when someone accepts an invite (the roster with them in it must not break a rule it was not already breaking, and a guardian must be 18 or over), when a player is removed, and when a player of a paid team changes their date of birth or pro flag (refused if it would break a rule; ask an organiser). A team with an under-18 or a pro needs the guardian or amateur on it before it can pay.
- A draft team may still lack a guardian or an amateur partner while players join (those two rules are checked when it pays). A captain who is 18 or over says they are the parent or guardian of an under-18 on the team with the button "I am the parent or guardian of ..." (self-declared, no proof). Guardian and pro rules are strict on paid and approved teams.
- An invite can name the adult already on the team who is the invitee's parent or guardian (`team_members.intended_guardian_id`, database version 7). That lets an under-18 join a paid or approved team; accepting sets the player's `guardian_player_id`.
- The guardian named on an invite is only used for an invitee who is under 18 on the tournament start date, and never replaces a guardian who is already on the team. The invitee sees the name before accepting, and everyone on the team sees an under-18's named guardian. The named adult is not asked to confirm (self-declared, like the captain's "I am the parent or guardian" button); a production version should ask the adult to confirm.
- An approved team goes back to paid, with an audit row `team.approval_withdrawn`, when it no longer has a verified captain and second player or follows the rules (a removal, a join, a handicap change or a rejection). An organiser approves it again.
- Sign-in links are only for accounts whose one role is `cgc_player`. Administrators and organisers use the normal WordPress login. Invites are rate limited (20 a day per captain, 40 per IP, 3 per address).
- A refund withdraws the team, sets every member's `left_at` and frees the players to enter another team. Refunds are full only. The payment update, team withdrawal and audit row are saved in one transaction after the provider refunds. If that save fails, an audit row `payment.refund_unsaved` keeps the provider's reference and Refund again saves it without asking the provider a second time (a real gateway should also make `refund()` safe to repeat). `refund()` claims the payment first with a plain INSERT on the unique options row `cgc_refund_claim_<payment id>` (value `pending`, then the provider's reference), and checks that a transaction can start before it calls the provider. No database lock is used. After claiming, `refund()` reads the payment again and stops unless it is still paid, so two overlapping refunds ask the provider once. The claim holds `pending:<unix time>`. A claim under 5 minutes old says the refund is still going through (`cgc_refund_in_progress`); an older claim left at `pending` (the request died while the provider was being asked) refuses every later refund of that payment until a person has checked with the provider and deleted the row; a claim holding a reference is saved again without asking the provider. If the save fails and neither the claim nor an audit row holds the reference, the error says not to refund again and shows it.
- A second payment taken for a team that already paid is refunded straight away. If the provider refuses, the payment stays Paid, an audit row `payment.duplicate_not_refunded` is written and an organiser must refund it by hand (the Refund button refunds that payment alone and leaves the team entered, because the team has another paid payment; check with the provider first that the money is still held).
- Refunding a payment withdraws the team only when the team is entered (any status except draft, withdrawn and dq) and has no other payment that still holds money (so a leftover duplicate, or a payment left on a draft team by a failure, can be refunded alone). A payment the provider refunded but the site could not mark (audit row `payment.refund_unsaved`) does not count as holding money: `PaymentService::holds_money_sql()` is the one test used by the refund check, `Registration::approve_team()` (via `PaymentService::team_holds_money()`), `latest_for_team()`, the Registrations payment column and the funnel. The Payments list still shows such a row as Paid so Refund can finish saving it. `save_refund()` decides this inside its transaction after locking the team row with `FOR UPDATE`, so refunds of two payments of one team save one after the other. `PaymentService::latest_for_team()` and the payment column of the Registrations screen use the first paid payment, otherwise the newest. Approving and withdrawing an approval only change a team that still has the status they read (`TeamRepository::set_status( ..., $only_from )`).
- The registration funnel counts a step only for teams that passed the earlier steps. "Handicap verified" means the captain and the second player are both verified. "Approved" is a manual admin action (a paid team with two verified players). "Grouped" counts a team with a `group_id` (set by M3).
- The tournament start used for the age rules is the first stage's `starts_at`. The default tournament starts on 26 April 2027, the 2026 grid moved on a year (a placeholder).

- `CGC_DEMO_MODE` defaults to `false`. Set `define( 'CGC_DEMO_MODE', true );` in `wp-config.php` on the demo site.
- Schema is created with `dbDelta` from PHP arrays in `src/Infrastructure/Schema.php`. No foreign keys (dbDelta does not manage them); integrity is the code's job.
- `team_members.active_player_id` equals `player_id` while a member is active and is set to NULL when they leave. The unique key `(tournament_id, active_player_id)` then enforces "one active team per player per tournament".
- The first install creates tenant 1 (`default`, "Creator Golf Club"). Every table defaults `tenant_id` to 1.
- `cgc_group_manager` has the tournament admin capabilities for now. Scoping to assigned regions/groups through `map_meta_cap` comes later.
- `vendor/` is not committed. Run `composer install` (the plugin shows an admin notice if it is missing).
- Activation was tested on the Foundation test site (SQLite). Run it once on MySQL/MariaDB as well before relying on index behaviour.

## Regions, groups and the draw (M3)

- **Template.** `Domain/Championship/ChampionshipTemplate` holds the "CGC Championship" template as plain data: the four stages (group knockout, Regional Final, Group Final, Grand Final), the regions, and the 2026 round date grid. `Infrastructure/ChampionshipSetup::ensure()` writes it into a tournament (stages, regions, the four Regional Final courses and venues, and `locations.region_id`). It checks before every insert, so running it again changes nothing. `TournamentRepository::ensure_default()` calls it, and `CGC_DB_VERSION` 8 makes existing sites run it once on upgrade (no table changed in 8).
- **Dates.** The 2027 grid is the 2026 grid plus 364 days, so every round still starts on a Monday and Main Round 6 ends on 26 September 2027. It is a placeholder **[INFERRED]** until CGC publishes 2027. A round closes at 23:59:59 on its last day in `Europe/London`, stored in UTC. A group smaller than 64 uses the last windows of the grid, so every bracket ends on the same day. The Regional Final days are 30 September (South West), 11 October (North West), 14 October (Midlands) and 19 October (South East) 2027.
- **Regions.** South West, North West, Midlands and South East (UK, with Celtic Manor, Worsley Park, Breadsall Priory and The Grove), Europe, and Rest of World. Ireland, Belgium and the Netherlands share the Europe region, which has no venue yet; how they map to a Regional Final is **[OPEN]**. Every other country is its own Rest of World pool.
- **Group builder** (`Infrastructure/GroupService`, screen CGC > Groups). Every approved team goes into a group by location. A pool is cut into groups of at most 64, sizes kept even. There is no postcode data yet, so UK groups simply take South West, North West, Midlands and South East in turn: an organiser drags teams to fix it. Building again replaces the groups and any draft draw, and is refused once any draw is published. Moving a team (drag, or the "Move to" drop-down) writes `group.move_team` to the audit log and clears the draft draw of both groups. A published group cannot take or lose a team.
- **Bracket engine** (`Domain/Bracket/BracketEngine`, pure, no database). `seed_order()` is the standard order (1 v 64, 32 v 33, and so on). `P = next_pow2(n)`; seeds above n are byes, so byes go to seeds 1 to b and never meet. `structure()` builds every fixture pre-linked: winners to the next round (odd slot is side A), Main Round 1 match i drops its loser into 2nd Chance Round 1 match ceil(i/2) (side A when i is odd), and Main Round 2 and later losers have no `loser_next` link. A 64-team group makes 63 Main and 31 2nd Chance fixtures (94). A bye team is already placed in its Round 2 slot. The Round 1 home team is random from the stored draw seed; two bye teams meeting in Round 2 also get a random home team.
- **Seeding** is `random` (a Fisher-Yates shuffle from `Domain/Bracket/SeededRandom`, a SHA-256 counter, so the same seed gives the same draw on any server), `combined_index` (lowest combined index of the captain and second player first, no index last) or `manual` (the organiser types a position per team). The seed text is stored in `groups.draw_seed` and in the `draw.preview` audit row.
- **Draw flow** (`Infrastructure/DrawService`, screen CGC > Draw). Preview saves a draft (`matches.status = draft`, `teams.seed`, a `rounds` row per round with its dates, match codes such as `CGC27-SW-G1-M-R3-05`). It can be run again as often as wanted until publish. A swap exchanges two teams' seeds, needs a reason, writes `draw.swap` (before and after seeds) and is allowed on a draft or a published draw, but refused once any match of the group is not open, pending or a bye. Publish sets `groups.draw_published_at`, opens fixtures whose two teams are known (`open`) and leaves the rest `pending_opponent`, and writes `draw.publish`. After that, preview and the group builder refuse (the server checks inside a locked transaction; the button is also disabled).
- **Bye policy** is stored per group (`exact_size` by default). `exact_size` publishes only power-of-two groups; `late_entry` and `r1_losers_only` publish groups with byes and the screen shows a warning (how many byes, how many 2nd Chance places are reserved, or the two-match guarantee). Bye teams that lose in Round 2 are not linked into 2nd Chance yet, so the overflow decision (play-in, guarantee match) is for M4 (match lifecycle). Groups over 64 are refused because the date grid has six Main rounds.
- **Not built:** REST routes for groups and draws (the screens post to `admin-post.php`, like M2), regenerating only the not-yet-played rounds of a published draw (only swaps are allowed), and the `previous_stage_result` seeding source.
- Tests: `tests/Unit/BracketEngineTest` (94 fixtures, seeds 1 and 2 in opposite halves, byes to seeds 1 to b, links, seeds, swaps), `ChampionshipTemplateTest` (date grid, venues), `DrawServiceTest` (swap audit entry, no re-run after publish, rollback on failure). `tests/e2e/draw-m3.spec.js` runs the whole flow on a real site with 72 seeded teams (template, build, drag, preview, re-run, swap, publish, refusal). Its test-only endpoint is in `tests/e2e/global-setup.js`.

## Registration, teams and payment (M2)

- `Domain/Registration/Eligibility`: pure rules (age on the start day, guardian, pro pairing, team size). `TierBadge`: Tier 1 is 12 or more rounds, Tier 2 is 3 to 11, fewer than 3 is no tier (from `HandicapProfile::cgc()`).
- `Infrastructure`: `TournamentRepository` (default tournament and locations, created on install), `PlayerRepository`, `TeamRepository` (teams, members, invites; invite tokens are stored only as SHA-256 hashes), `Registration` (sign-up, team, invites, pay, approve), `PaymentService`, `HandicapService` (profile, upload, decisions), `MagicLink` (32 random bytes, hashed, single use, 10 minutes, `hash_equals`), `FunnelReport`, `Notifier`, `RateLimiter`.
- `team_members.invite_status` is `invited`, `accepted`, `declined` or `removed`. `guardian_of_player_id` marks an invite for the parent or guardian of a player; accepting it sets that player's `guardian_player_id`.
- If the provider takes a payment and the site cannot save the status, `checkout()` gives the charge back at once (`charge_not_saved()`); if that fails too, the audit row `payment.charge_stuck` keeps the provider's reference, the payment is marked paid again if possible, and `checkout()` refuses a second charge while it is unresolved (`has_stuck_charge()`). A still-pending stuck charge counts as holding money in `holds_money_sql()` (so every screen and the funnel agree), `list_for_tournament()` shows it as paid with its reference (`stuck_ref()`, which falls back to the option `cgc_stuck_charge_<payment id>` when no audit row could be written), and `refund()` saves it as paid first, so an organiser can refund it and free the team. `payment.charge_not_saved` is the row for a charge that was given back. `refund()` returns `team_withdrawn` so the Payments notice is accurate.
- Audit rows written: `payment.refund`, `handicap.approve`, `handicap.reject`, `handicap.adjust` and `team.approve`, each with the reason and before and after.
- Screens: the CGC menu (Registrations, Payments, Handicap queue, and Email outbox in demo mode), built from the shared design system (`assets/blueworx-admin-design.*`, `.claude/skills/blueworx-admin-design`).
- Tests: `tests/Unit/EligibilityTest`, `TierBadgeTest`, `PaymentGatewayTest`. `tests/e2e/registration-m2.spec.js` covers the acceptance tests: under-18 without a guardian blocked, a second team blocked, Paid (demo) in admin, funnel counts equal seeded data, refund writes an audit row and changes the status.
- Not run on real MySQL or MariaDB yet (only SQLite): the invite acceptance race (unique key `one_active_team`) and the conditional updates in `PaymentService` should be checked there.

## Handicap engine and scorers (M1)

- `Domain/Handicap/HandicapProfile`: every rule as a setting (`cgc()`, `whs_2024()`, `whs_old()` presets; `from_array()` for a stage's `handicap_profile_json`; `from_setting()` maps the global `handicap_method` setting). Bad values throw, they are never guessed.
- `HandicapEngine::calculate( players, profile, format )` returns a `PlayerHandicap` per player; `->to_snapshot( profile )` is the audit record. Formats: `singles_mp`, `fourball_mp` (off the lowest), `individual_sp`, `stableford` (no lowest). Foursomes uses `foursomes_side_strokes()`.
- `Infrastructure/LineupSnapshotRepository::snapshot_match()` stores one snapshot per player in `cgc_match_lineups.snapshot_json`. Replacing one needs a reason and writes an audit row (`handicap.snapshot_replace`).
- `Infrastructure/CourseRepository`: course, tee and hole CRUD, validated by `Domain/Course/CourseValidator` (slope 55 to 155, 18 holes, SI 1 to 18 once each, hole pars add up). It does not check capabilities: the REST controller that calls it must.
- `Domain/Scoring/MatchplayScorer` (hole result, "2 UP thru 12", margin "3&2", dormie, extra holes) and `StablefordScorer`.
- Checked by unit tests: worked example 0/7/15/20 (CGC) and 0/7/15/19 (allowance on index), WHS check cases 0/8/14/22 (2024) and 0/9/15/22 (old), +4 to +3 (Tier 1) and +3.6 to +4 (Tier 2), 20 strokes = 2 on SI 1 and 2, "3&2". `tests/e2e/handicap-m1.spec.js` checks the repositories on a real site.

Choices made where the brief was silent (easy to change in `HandicapEngine`; confirm with CGC):

- Allowance on the index (`allowance_applies_to = index`): the allowance is applied to the index, so `method` makes no difference.
- `diff_then_pct`: the percentage applies to the difference to the lowest rounded course handicap. With CGC tiers it uses each player's own tier percentage.
- Per-team penalty (`penalty_scope = per_team`): taken once per team, from the player with the highest playing handicap. Per-player takes it from every flagged player. Both are applied before the lowest is found.
- A player under `min_rounds_12m` is refused (an exception) unless an organiser sets a tier by hand. An index outside -10 to 54 is refused.
- Extra holes: a level match after 18 needs extra holes (the first hole won decides, margin text "19th hole"). A putt-off is not scored here (M5). Pass `allow_halved` for formats where a halved match is allowed.
- Holes entered after a match is decided are ignored and counted in `ignored_holes`.
- `freeze_at` only says when the index must be read (`HandicapEngine::freeze_instant()`). Reading the index at that moment is the caller's job.
- The database allows one snapshot per tenant, match and player (unique key on `cgc_match_lineups`, `CGC_DB_VERSION` 4, still enforced). A whole lineup is saved in one transaction; replacing a lineup removes players who are no longer in it and audits each removal (`handicap.snapshot_remove`).
- A snapshot freezes the tee's hole pars and stroke indexes, so later edits to a scorecard cannot change an old result.
- With `diff_then_pct` the penalty comes off the final shots (not off the number being scaled). Minimum rounds apply to every allowance source; an organiser tier skips them. In stroke-play formats the snapshot's playing handicap is the shots received.
- Four-ball Stableford is scored per player on that player's own tee (`score_fourball` takes a `tee` per player). Matchplay `holes_from_gross` still takes one tee for stroke indexes.
- A tee's course rating must be 40 to 90, its par 54 to 80, and each hole par 3 to 6.
- Saving a lineup takes a MySQL named lock (`GET_LOCK`, `Db::lock()`) for the match before it starts the transaction, and releases it after commit or rollback. If the lock, the engine check or the locked read fails, nothing is written. A wait that ran out says "another change in progress"; a lock query that itself fails gives `cgc_lock_failed` with the server's message in the error data (`Db::lock_failure()`). The cause may be passing (dropped connection) or lasting (a Galera/Percona cluster does not allow GET_LOCK, so lineups cannot be saved there until a different lock is built). On the SQLite test site the lock is skipped (one writer at a time already).
- `Db::is_sqlite()` checks that `$wpdb` is the `WP_SQLite_DB` class (the drop-in defines `SQLITE_DB_DROPIN_VERSION` even on MySQL sites). Lock names are prefixed with a hash of the database name and table prefix. `Db::begin()` records `CONNECTION_ID()`, and `Db::commit()` fails if WordPress reconnected since (a retried write would have run outside the transaction).
- While a lock or transaction is open, `Db` switches off wpdb's reconnect-and-retry (the protected `reconnect_retries` setting, by reflection) and puts it back after. Otherwise a write retried on a new connection would run outside the transaction. If the setting cannot be changed, `Db::lock()` and `Db::begin()` fail and nothing is written. A dropped connection then ends the request with WordPress's database error page, and MySQL undoes the open transaction. `Db::begin()` also checks `CONNECTION_ID()` before and after START TRANSACTION, and `Db::commit()` before and after COMMIT. Each upgrade delete names its own audit row id.
- `Db::begin()` fails closed: if the InnoDB check cannot be run, or a table is missing or not InnoDB, no transaction starts.
- `Infrastructure/Migrations` runs before dbDelta on every install or upgrade (`CGC_DB_VERSION` 5): converts non-InnoDB plugin tables to InnoDB and removes duplicate snapshot rows (newest kept, each removal audited as `handicap.snapshot_duplicate_removed`; the DELETE only matches while its audit row exists).
- A per-team penalty tie is decided on the rounded shots each player receives; the first listed pays on a tie.
- The lock, engine and upgrade code was only tested against a scripted database (`tests/Support/FakeWpdb.php`) and on SQLite. It has not run on real MySQL or MariaDB: do that before relying on it (two overlapping saves for one match, and an upgrade of a site whose tables are MyISAM).
- The repositories are only tested through `tests/e2e/handicap-m1.spec.js` on the SQLite test site. Run it once on MySQL/MariaDB too.

## Data model

All tables are `{prefix}cgc_*`, and each has `id`, `tenant_id`, `created_at`, `updated_at`, `is_demo`. The full list and key columns are in BUILD_BRIEF section 5; the code is `src/Infrastructure/Schema.php`.

Main relationships: tournament → stages → groups → rounds/matches; teams belong to a tournament and a group; team_members link players to teams; matches → match_lineups, match_proposals, match_results, disputes; payments → team; golden_ticket_draws → golden_tickets → team.

## Layout

`src/Domain` (rules engines: `Handicap`, `Course`, `Scoring`, `Payment`, `Registration`, `Bracket`, `Championship` so far), `src/Infrastructure` (Installer, Schema, Roles, AuditLogger, repositories and services), `src/Http` (player portal view and form handlers, admin screens), `blocks/player-portal` (the portal section block), `src/Jobs`, `src/Cli`, `src/Demo` (demo-only code), `assets/src` (React), `templates/emails`, `tests`.

Domain code takes "now" only from `CGC\Championship\Clock::now()`. Never call `time()` or `current_time()` there.

## Running things

- Install: `composer install` (and `npm install` when front-end code exists).
- Unit tests: `vendor/bin/phpunit`. Version check tests: `npm run test:version`. Browser tests: start the test site with the Foundation script, then `PLAYWRIGHT_BASE_URL=http://127.0.0.1:<port> npx playwright test --workers=1`. The test site runs in demo mode, set by a test-only mu-plugin that `tests/e2e/global-setup.js` writes.
- Coding standards: `vendor/bin/phpcs`. Static analysis: `vendor/bin/phpstan analyse`.
- Activation check on a real WordPress: `php tests/integration/activation-check.php <path-to-wordpress>`.
- Turn on the pre-commit version check once per clone: `npm run hooks`. It blocks a commit if the plugin `Version:` header is unchanged from HEAD, or if the header, `CGC_VERSION` and `package.json` disagree. In CI use `node scripts/check-version.mjs --base origin/main`.
- Demo commands (`wp cgc seed`, `simulate`, `reset`): not built yet (M7).

## Versioning

Bump `Version:` in `cgc-championship.php`, `CGC_VERSION` and `package.json` together. Change `CGC_DB_VERSION` when the schema changes, or when existing sites need a data step on upgrade (version 8: the championship template).

## Open questions (BUILD_BRIEF section 10) and the default used

Not yet wired. Unconfirmed rules are settings in `src/Settings.php`; current defaults: handicap method `cgc`, confirm window 48h, escalation 48h, 2nd Chance entry rule `first_played_match`, 2nd Chance Regionals penalty 1 shot.
