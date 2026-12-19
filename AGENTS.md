# AGENTS.md — ArenaOS development instructions

## 1. Project identity and priorities

- **Project:** ArenaOS
- **Full title:** ArenaOS: Autonomous Sports Facility Booking and Player Matching System
- **Tagline:** Book smarter. Play together.
- **Course:** IMS560 — Advanced Database Management System, university group assignment (2–4 students).
- **Assessment:** working system and source code 35%, final report 15%, presentation 10% (60% of course assessment in total).
- **Goal:** a functional, database-driven sports facility booking application, with community sessions and automated session recovery. A possible future business model is B2B SaaS for sports centres; commercial market demand has not been validated.
- **Operating principle:** Customer initiates. System executes. Admin oversees.

Prioritize a working, understandable system over feature count. Demonstrate relational design, CRUD, JOINs, aggregates, views, stored procedures, transactions, locking, integrity constraints, indexing/query optimization and security. Keep implementation achievable for a small student team.

## 2. Before making changes

1. Read this file and `README.md`, inspect the repository and inspect the latest SQL export at `database/arenaos.sql` (or its actual location if different).
2. Read the export followed by migrations 001, 002 and 003 for the installed schema and signatures. These instructions define the intended business behavior. Do not assume that all existing SQL is correct; reconcile discrepancies explicitly.
3. Preserve existing data and useful code. Never silently drop/recreate tables, overwrite a live database, or replace the export with fabricated data. If a database change is necessary, provide a separate, non-destructive migration and explain how to apply and test it.
4. Keep exactly eight physical entities unless the project owner explicitly approves a change (eight is the strict maximum). Views and routines do not count as entities. Avoid unnecessary attributes.
5. If the export is missing or outdated, report the gap and avoid inventing procedure signatures or claiming integration was tested. Continue with safe, independent work where possible.
6. Work in small, coherent changes. Verify changes, explain any assumptions, and report actual tests and limitations. Do not mark incomplete features as working.

## 3. Technology and deployment

- The finalized stack is HTML5, custom CSS3, vanilla JavaScript, Bootstrap 5, Chart.js, Lucide Icons, native PHP, PHP PDO and MySQL. Prefer PHP 8.2+ on a supported release and a supported MySQL 8.x release (minimum 8.0.16) with InnoDB and utf8mb4.
- Bootstrap 5, Chart.js and Lucide Icons are the only approved external frontend libraries. Do not introduce Laravel, React, Vue, Tailwind CSS, jQuery, Node.js, npm, Composer or unnecessary dependencies.
- Local environment: Laragon on Windows with Apache and MySQL; phpMyAdmin for SQL administration; VS Code for editing. Current local project location: `D:\app\laragon\www\arenaos`. Use `http://localhost/arenaos/` with the project-level Apache protections.
- Target: a portable PHP/MySQL application that can be downloaded from GitHub as a ZIP and run directly in Laragon without a build process or package installation, then deployed to compatible online hosting. Use browser-ready assets and relative or configured URLs. Do not hard-code a local domain or Windows path in application logic.
- Use Malaysian Ringgit (MYR/RM), and consistently interpret booking and scheduler times in Asia/Kuala_Lumpur (+08:00). Set PHP and database connection time zones explicitly; document server/event timezone setup and test it.
- Provide a configuration example with placeholders; ignore actual credentials. No mandatory external service, paid API or real payment gateway. Prefer local assets or pinned dependencies with documented loading behavior.
- Keep SQL exports, migrations, secrets and logs outside public access. A suggested simple Laragon-compatible structure is below; if the web root is the repository root, add and test Apache access-denial rules for private directories/files (do not rely on `.gitignore` for HTTP security). Serve the project root in Apache with the committed access restrictions or equivalent server protections.

```text
arenaos/
  AGENTS.md
  README.md
  database/
    arenaos.sql
    migrations/
  config/
  includes/
  assets/
  admin/
  customer/
  api/
  index.php
  bin/
```

This layout is a recommendation, not a reason to restructure a working repository. Keep code modular without creating an elaborate framework.

## 4. Database baseline

The simplified v2 schema has eight tables and 66 baseline columns. Migration 001 adds bookings.recovery_arrangement (67 migrated columns). The expected baseline (verify against the export):

| Table | Columns | Purpose |
|---|---|---|
| `users` | `user_id`, `full_name`, `email`, `password_hash`, `phone`, `role`, `status` | Customer/admin accounts |
| `sports` | `sport_id`, `sport_name`, `status` | Sports categories |
| `game_formats` | `format_id`, `sport_id`, `format_name`, `target_players`, `min_players`, `status` | Valid game formats |
| `facilities` | `facility_id`, `sport_id`, `facility_name`, `max_capacity`, `peak_rate`, `off_peak_rate`, `peak_start`, `peak_end`, `opening_time`, `closing_time`, `status` | Courts and pricing |
| `bookings` | `booking_id`, `user_id`, `facility_id`, `format_id`, `booking_type`, `start_datetime`, `end_datetime`, `player_count`, `min_players`, `total_amount`, `recovery_status`, `status`, `created_at`, `payment_expiry_at` | Reservations |
| `participants` | `participant_id`, `booking_id`, `user_id`, `player_count`, `participant_fee`, `recovery_fee`, `recovery_decision`, `status`, `payment_expiry_at` | Community participation and guest spots |
| `payments` | `payment_id`, `booking_id`, `user_id`, `amount`, `transaction_type`, `payment_status`, `payment_date`, `original_payment_id`, `transaction_reference` | Simulated payments and refunds |
| `notifications` | `notification_id`, `user_id`, `booking_id`, `message`, `is_read`, `sent_at`, `deduplication_key` | Persistent in-app alerts |

Relationships: sports → facilities/game_formats; users → bookings/participants/payments/notifications; facilities → bookings; game_formats → bookings (optional for private); bookings → participants/payments/notifications; payments → payments (refund references original charge). Use existing primary/foreign keys, unique constraints and indexes. Do not add redundant stored participant totals or a time-slot table.

Important semantics:
- `bookings.player_count` = private group size OR community target player count. `participants.player_count` = spots reserved by one registered customer (including guests). Actual paid spots are calculated from active, paid participation; enforce this invariant transactionally.
- `bookings.min_players` and `total_amount` preserve the agreed minimum and rental price. Never change agreed prices when admin edits facility rates. `format_id` is required for community bookings.
- `participants` is unique by `(booking_id, user_id)`. Handle cancelled/expired participation and rejoining deliberately; never insert duplicate records.
- Payment amounts are positive. Refunds are separate successful/pending/failed transactions, linked to an original charge; subtract successful refunds when calculating net collections. Never delete or rewrite successful financial history.
- `users.role`: `customer`, `admin`; master-data status: `active`, `inactive`.
- Booking type: `private`, `community`. Booking status: `pending_payment`, `forming`, `at_risk`, `confirmed`, `completed`, `cancelled`, `expired`.
- Recovery status: `not_applicable`, `not_started`, `player_search`, `financial_offer`, `recovered`, `failed`.
- Participant status: `pending_payment`, `active`, `cancelled`, `expired`; recovery decision: `not_requested`, `pending`, `accepted`, `declined`.
- Payment type: `initial`, `recovery`, `refund`; payment status: `pending`, `successful`, `failed`.

### Existing database objects

Views expected: `vw_booking_details`, `vw_community_sessions`, `vw_payment_summary`, `vw_monthly_revenue`, `vw_facility_utilization`.

Routines expected (parameter order shown from the current design; verify exact definitions in the export and all three migrations):

| Routine | Parameters |
|---|---|
| `sp_calculate_price` | facility ID, start, end, OUT total |
| `sp_check_availability` | facility ID, start, end, OUT available |
| `sp_allocate_facility` | sport ID, start, end, players, budget |
| `sp_create_booking` | user ID, facility ID, format ID (nullable), type, start, end, players, accepted rental, accepted contribution, request key, quoted sport ID, target, minimum (nullable) |
| `sp_join_session` | booking ID, user ID, players, accepted fee, request key |
| `sp_process_payment` | booking ID, user ID, amount, type, request reference (internal helper) |
| `sp_process_refund` | original payment ID, amount (internal helper) |
| `sp_cancel_booking` | booking ID, user ID, cancelled spots, request key, latest successful payment ID, reviewed refund |
| `sp_auto_recover` | none |
| `sp_accept_recovery` | booking ID, user ID, decision |
| `sp_expire_bookings` | none |
| `sp_complete_bookings` | none |

Events expected: `evt_auto_recover`, `evt_expire_bookings`, `evt_complete_bookings`, scheduled every minute. **Keep `evt_auto_recover` disabled until the known issues in section 8 are fixed and tested.** Do not assume event scheduler privileges or availability on hosting. Use a protected CLI/cron runner as an alternative if necessary; avoid running both mechanisms concurrently.

## 5. Business rules and modules

Single sports centre, two roles only. Support badminton, futsal, pickleball, basketball and tennis through database-configured categories and formats. Private bookings and community sessions both reserve one facility. No manual approval of routine bookings, joins, payments, or cancellations.

### Fixed MVP policies

| Rule | Default |
|---|---|
| Private booking advance window | 15 minutes to 14 days |
| Community creation advance window | 3 hours to 3 days |
| Temporary unpaid reservation/spot expiry, if used | 5 minutes |
| Customer cancellation cutoff | 2 hours before start |
| Recovery warning and player-search phase | 2 hours before start |
| Financial recovery offer and joining cutoff | 90 minutes before start |
| Final recovery deadline | 1 hour before start |

These are fixed MVP policies, not per-facility editable cancellation settings. Keep them consistent across PHP and SQL. Same-day reservations within facility opening hours; back-to-back sessions are allowed. The seed examples use 08:00–23:00, peak 18:00–22:00, but actual facility rates and operating hours come from the database.

### AutoBook and AutoPrice

- Customer chooses sport, date, time, duration, facility and group size; alternatively uses AutoFlex. Validate customer, active sport/facility, capacity, booking window, operating hours and conflicts on the server.
- Calculate rental at each applicable hourly rate, prorated by minutes when a session crosses a peak boundary. Use exact money calculations (integer sen or DECIMAL), never binary floating point for settlement. Reject invalid or zero-priced transactions unless an explicit free-booking policy is introduced.
- Show the facility, date, times, total and payment summary before final confirmation. Revalidate price and availability at submission; if terms change, require renewed confirmation.
- A private booking is confirmed after successful full simulated payment. No participant records are required for a private booking.
- Community creation selects a matching valid game format and pays for the creator's reserved spots immediately. The creator is an initiating participant, not an administrator or owner of other participants' reservations.
- The current routines use atomic immediate simulated payment rather than a separate pending checkout. Keep this simple default for MVP; a failed attempt must not create a paid or confirmed reservation. Implement a five-minute hold only if a real pending checkout/spot flow is added, including expiry and race-safe payment completion.

### AutoFlex

Filter active facilities by sport, time, operating hours, capacity, availability and budget. Recommend the lowest-priced eligible facility; tie-break using facility ID. Treat the result as a recommendation, not a guaranteed reservation; use AutoBook to revalidate and reserve it atomically. No AI.

### AutoMatch

- Customers create and browse community sessions, with filters for sport/date/time/price/spots. Guests may be represented by the registered customer's player count; no guest accounts or preference entity.
- Charge each customer proportionally to reserved spots, allocating rounding differences deterministically so the final collection equals the rental cost exactly.
- Allow joins only for open future sessions (`forming`/`at_risk` in player-search stage), before the 90-minute cutoff and with sufficient remaining capacity. Exclude completed, cancelled, expired and financial-offer sessions from joinable results. Use views for display, not authoritative capacity checks.
- Confirm automatically when the target is filled and total net successful payments equal rental cost. Notify affected customers. A community booking reserves the court while forming; no competing private booking may displace it. The shorter creation window limits this risk.

### AutoRecover (signature feature)

1. At T−120 minutes: an incomplete community session becomes `at_risk` / `player_search`; send a deduplicated warning and highlight urgent vacancies.
2. Until T−90: allow new players to join; if target and full payment are achieved, confirm and record `recovered`.
3. At T−90: close joining; if the remaining paid spots satisfy a valid recreational alternative, freeze one proportional financial recovery offer. Communicate the actual alternative game arrangement and exact additional amount to each registered participant. No bidding, repricing or joining during the offer.
4. All active registered participants must explicitly consent to both arrangement and extra payment. Simulate additional payment only after consent. A decline or failed payment cannot confirm the session. A customer reserving multiple spots owes the corresponding proportional share.
5. Confirm only when the arrangement is playable, all active participants consent and successful net collections exactly equal the agreed rental. Otherwise cancel automatically by T−60, refund all unrefunded successful payments (including recovery payments), release the facility and notify participants. Keep booking and refund statuses separate.

Define explicit sport/format-specific recreational alternatives in a small shared rule mapping or equivalent SQL logic; minimum player count alone is insufficient. E.g., badminton doubles with 2 players can play singles; 3 players may rotate only if the agreed recovery policy permits it. Do not label reduced teams as official full-format matches. If no supported alternative exists, cancel/refund instead of offering recovery. Document the chosen mappings; do not introduce a ninth entity.

### Cancellations, refunds and notifications

- Private customer may cancel their own booking before the cutoff; community customers may cancel only their own participation, including a subset of guest spots before the cutoff (partial cancellation is an outstanding implementation task).
- Reopen a confirmed community session when an eligible cancellation causes a shortage; cancel the entire session only when no participants remain or automatic recovery fails. Preserve booking and payment history. Do not let the creator cancel other customers' participation.
- For the MVP, eligible cancellations receive refunds for the cancelled share. Track refunds against original charges, prevent over-refunds and duplicate settlement, and keep all operations atomic.
- In-app notification centre: unread count, history, mark own alerts read, warnings, offers, confirmations, cancellations and refunds. No SMS/email/push requirement. Explain that in-app alerts are only seen when customers visit the application.

## 6. Website requirements

### Public website

Landing page explaining private bookings, community play, shared cost and AutoRecover; sports/facility listing; browse joinable community sessions; login/register. Require login before any reservation or payment. Do not expose other customers' private information.

### Customer portal

Customer homepage with personalized greeting, sport carousel and account navigation; private booking/AutoFlex with price quote; create/join community session; My Bookings and booking details including status, player count, cancellation eligibility and payment history; recovery offer accept/decline; notification centre; profile management.

### Administrator portal

Administrator-only dashboard with read-only System Status, All time reporting by default and seven reports; CRUD for sports, game formats, facilities and customer account management; monitor private/community bookings, participants, recovery, payments and refunds. Admin manages business configuration and monitors operations; no routine approval queue. Use deactivation for referenced master records, cancellation for bookings, and append-only payment history. Do not allow unrestricted deletion of financial records to satisfy CRUD. Use safe CRUD demonstrations and explain integrity restrictions in the report. Admin cannot register through the public signup form.

Dashboard: booking counts by type/status, net successful collections, refunds, monthly collections, demand by sport/facility and peak/off-peak, completed and cancelled sessions, recovered sessions and recovery success rate (define denominator as sessions that entered recovery; if baseline cannot distinguish all cases, label the metric or document the limitation). Show booked hours and period-based booked utilization; do not claim actual attendance or accounting revenue recognition. Use SQL views and aggregates rather than an analytics table. Provide date filters and empty states; derive all displayed statistics from the database.

### ArenaOS visual direction

Use Bootstrap primarily for responsive layouts and functional components. Establish ArenaOS's distinctive visual identity with custom CSS. Use forest green (#101C17), electric lime (#C6F65B), off-white (#F4F6F3), white surfaces and muted grey-green secondary text. Follow the approved ArenaOS branding and preserve the existing booking policies.

Clean commercial sports-tech design, responsive desktop/mobile layouts, accessible contrast and keyboard focus, readable typography, clear booking cards, availability states and meaningful status labels. Apply the palette consistently through reusable CSS tokens. Customer screens should emphasize finding and joining a session; admin screens should emphasize data, tables, filters and charts. Avoid unnecessary animations, decorative clutter, fake statistics, fabricated reviews or unusable buttons. All main actions should work end-to-end. Preserve an existing approved visual design if present.

## 7. Security and integration rules

- Use PHP PDO prepared statements for all user-controlled SQL; configure exceptions and native prepares where supported. Drain/close result sets after `CALL` before running another query; handle OUT parameters on the same connection. Respect existing routine transaction boundaries; do not wrap a routine that starts/commits its own transaction in another transaction.
- Use `password_hash` / `password_verify`, regenerate session ID on login, secure session cookies (HttpOnly, SameSite, Secure under HTTPS), enforce active account and role on the server for every protected route. Registration always creates a customer; never trust a client-supplied role or user ID.
- All state-changing operations use POST and CSRF protection; check booking ownership/participation and notification recipient before every action. Escape output for its context. Validate input, use safe redirects, and display helpful user-facing SQL/business-rule errors without leaking stack traces or credentials.
- Derive amounts, eligibility and IDs from trusted server-side state; never trust client-supplied totals, availability, recovery fees or payment status. Prevent duplicate form submissions and retry-related duplicate charges with appropriate idempotency controls (a random UUID alone is not idempotency).
- Use least-privilege database credentials; avoid root outside local setup. Do not expose internal payment/refund helpers as general HTTP endpoints. Restrict routine privileges where practical; document SQL SECURITY/DEFINER implications and hosting import requirements.
- Do not publish live backups, real user data, secrets, or the demo administrator credentials on a public deployment. Protect database/config directories from HTTP requests even on local shared networks.

## 8. Known implementation gaps — fix before claiming completion

The local database has reportedly been populated and basic scenarios tested, but this repository's actual export and test results must be checked. Do not treat successful creation of SQL objects as proof of correct behavior. The initial routines are prototypes. Prioritize the following while building the website:

- **Concurrency:** Ensure facility and booking parent rows are locked in a consistent order before availability, capacity and payment checks. Under MySQL REPEATABLE READ, avoid stale consistent-read snapshots after waiting for locks (use appropriate locking reads or a documented isolation strategy). Test genuinely simultaneous bookings and joins with separate connections. Coordinate admin edits, expiry and scheduler jobs with the same invariants.
- **Financial correctness:** Allocate initial and recovery fees in integer sen/DECIMAL with deterministic residual distribution. Confirm only on exact net funding. Check refund ownership/original-charge consistency and aggregate refund limits transactionally. Prevent duplicate charges/refunds and handle failed attempts/rollback. Do not generate a successful payment based solely on an untrusted amount.
- **Recovery:** Implement valid alternative arrangement checks and show the arrangement before consent; freeze recovery terms; handle late scheduler runs, missing warning, decline and failed payments. Prevent new joins or cancellations from invalidating frozen terms; recheck all conditions before confirming. Keep recovery event disabled until regression tests pass.
- **Participation:** Implement partial guest cancellation and support safe rejoining when a previously cancelled record exists; account for rounding after cancellations. Ensure history and notification deduplication do not suppress legitimate later confirmation alerts. No unrestricted edits to paid participation.
- **Read models:** The existing community view includes historical sessions and counts active spots, not pending holds. Filter joinability and verify active paid invariant; avoid treating the original estimated per-player price as the revised recovery fee. Payment summary may mask outstanding refunds for cancelled sessions; distinguish cancellation from refund settlement. Views are not security barriers: filter by authenticated user/role.
- **Operational safety:** Audit historical seed and timestamp-manipulated test rows. Remove or isolate clearly identified artificial test bookings only after backup and explicit approval; never blindly delete history. Verify date/time, facility capacity, financial totals and foreign keys. Export/import routines and events with safe definers and keep test accounts out of live deployments.

## 9. Testing and deliverables

Recommended implementation sequence: inspect export → project config/PDO and safe routing → authentication → customer booking flow → community participation → recovery/cancellations → admin CRUD and dashboard → integration/security/deployment. Work in vertical slices with usable UI; don't implement a second competing booking engine in PHP. Where routine changes are necessary, include SQL migration(s) and integrate the actual resulting signatures.

Minimum tests: valid/invalid login and role/ownership access; registration uniqueness; mixed peak/off-peak pricing (RM20 + RM30 = RM50 for the example court); opening hours and booking windows; overlapping vs adjacent booking; concurrent reservation/join; valid game format and capacity; complete community session; partial cancellation and rejoin; successful recovery including uneven cents; insufficient playable players, decline, failed extra payment and deadline refund; expiry; duplicate processing; event execution/time zone; dashboard aggregate accuracy and empty results; responsive UI; import into a clean test database. Keep tests isolated from real data. Use `php -l` on PHP files and run SQL against a real compatible MySQL instance where available. If unavailable, document exactly what needs local testing; do not claim it passed.

Provide complete source code, reproducible database export/migrations, setup instructions, demo steps and a concise list of changes/known limitations. Preserve material useful for the IMS560 report (ERD/data dictionary, sample CRUD and advanced queries, EXPLAIN/index justification, security and test cases). The presentation is 10–15 minutes; prioritize a clear end-to-end demo of private booking, community session and AutoRecover.

## 10. Out of scope

No real payment gateway, AI/ML matching, personalized player profiling, extra user roles, multi-branch management, QR check-in, physical access control, automated lighting, external SMS/push, or routine admin approval. Do not add these without explicit approval. Online deployment is planned, but provider and capabilities are not yet confirmed.

## Phase 2 entry points

Use named root and portal pages, the shared handlers in includes/, and the JSON contracts in API.md. Keep API writes on the same session-bound quote settlement path as web forms. Phase 4 requires migration 003 after 001 and 002. See README.md for the safe upgrade sequence. Use the shared filtered report dataset for tables and CSV. Verify access restrictions under Apache at /arenaos/.
