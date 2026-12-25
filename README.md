# ArenaOS

**Book smarter. Play together.** ArenaOS is an IMS560 sports facility booking and player matching application for a single sports centre. Customers initiate reservations, MySQL processes them, and administrators oversee operations.

## Phase 05

**Run [migration 004](database/migrations/004_shared_games.sql) before serving this version.** Review the [upgrade, rollback and scheduler guide](docs/phase-5/README.md) and [customer interface](docs/phase-5/design.md). The new shared-price model supersedes the earlier recovery rules in historical project notes.

## Getting started locally

1. Download the development branch and extract its contents into `D:\app\laragon\www\arenaos`. The root should contain `index.php`. Include all hidden `.htaccess` files. Preserve your private `config/app.php`. When updating by ZIP, use a clean folder and copy your existing private configuration into it to avoid stale entry points.
2. Start Apache and MySQL in Laragon. Use supported PHP 8.2+ with PDO MySQL and MySQL 8.x. The project targets MySQL 8.4.3, InnoDB and utf8mb4.
3. For a **fresh installation**, create an empty database called `arenaos`, select it in phpMyAdmin and import `database/arenaos.sql` once. Then import `database/migrations/004_shared_games.sql` exactly once in the same database. The sanitized 24 December 2026 snapshot is the starting schema. **Do not apply migrations 001–003 to it.** Use a database owner for installation; routine, view and event definers default to the importing account. Verify event time zones and enablement before enabling scheduled execution. For an existing database, see [Existing installations and legacy upgrades](#existing-installations-and-legacy-upgrades). Never import the fresh-install snapshot over an existing database.
4. For a new configuration, copy `config/app.example.php` to `config/app.php`. Set MySQL host, port, database, username and password locally. An empty `base_url` discovers the install path automatically. A previous custom-domain value can be cleared. A fixed path such as `/arenaos` or an HTTPS application URL can also be configured.
5. Open **http://localhost/arenaos/**. The fresh-install snapshot seeds sports, game formats and facilities only; there are no default user accounts or passwords. Public registration creates a customer. To provision a new administrator from Laragon Terminal, use an unused email and enter a password at the prompt:
   ```bat
   php bin/create-account.php admin operator@example.com "ArenaOS Operator"
   ```

## Existing installations and legacy upgrades

For a matching December installation, back up first, pause all writers and apply only 004 after a successful rehearsal on a private restore. Finish open legacy community games before switching. The current snapshot is for clean installations. It includes additional settlement columns and routines beyond legacy migration 003. There is no incremental migration from every older schema to this snapshot in the repository; compare schema and routine definitions on a private restored copy and prepare a non-destructive migration before upgrading an existing database. Do not run 001–003 against the current snapshot.

### Historical Phase 4 upgrade (legacy schema only)

The following instructions apply only to the older Phase 3 baseline and matching historical PHP revision, not the December 24 snapshot. Deploy those PHP changes and migration 003 together. Back up data, routines, views, grants and events privately, verify restore into a disposable database, stop scheduled writers and put the application into maintenance before DDL. Never import the seed export into an existing installation.

1. Inspect the schema and routine definitions. A phase 3 installation has `bookings.recovery_arrangement`, 10 inputs to `sp_create_booking` and four to `sp_cancel_booking`. Do not repeat 001 on this installation.
2. Check `information_schema.EVENTS` for the application schema. Some exports recreate events with UTC timing. For the stock post-001 definitions, apply 002 if the event zones are not +08:00 or the updated completion routine is missing. Record prior enablement and verify it afterwards. Review custom event bodies and definers separately.
3. Apply `database/migrations/003_reviewed_terms.sql` as the installation owner. This replaces three procedures. No tables, rows, views or schedules change. MySQL DDL commits implicitly. Check definers and restore scoped EXECUTE grants that may have been removed. Refresh old tabs and request new quotes.
4. Run `php bin/check-rules.php` and `php bin/check-integrity.php` with PHP PDO MySQL and a trusted CLI configuration. The second command reads records and metadata only. Exit 1 calls for review and exit 2 indicates an execution failure. Investigate overdue games before any recovery run, which can trigger cancellations and refunds across the entire backlog.
5. Test a booking, join, cancellation and receipt on the disposable copy. Resume the previous expiry and completion mechanism only after review. **Leave evt_auto_recover disabled.** For rollback, keep maintenance enabled, restore the three previous procedure definitions and grants from backup and switch back to matching PHP. Preserve the transaction ledger. Restore schedule definitions separately if changed.

See [Phase 4 audit and verification](docs/phase-4/README.md) for evidence and the database contract.

### Apache and hosting requirements

The supported root layout requires Apache 2.4 with PHP, mod_dir, mod_rewrite, mod_authz_core and working project-level overrides for access, options, rewrites and directory index. The included rules disable listings and deny private directories, hidden paths, backups and SQL. Before placing credentials or an export on a new or shared host, verify a harmless probe such as `/arenaos/includes/layout.php` returns 403, and verify directory listing is denied. If overrides are ignored, keep private files outside the served tree until equivalent server protections are available. PHP's built-in file server ignores these rules.

For online hosting, verify HTTPS, session cookies, PDO MySQL, REST GET/POST with JSON and headers, transactions, row locks, foreign keys, views, stored procedures and migration privileges. Confirm database event support or private CLI cron capabilities with the provider, including InfinityFree. The web account needs scoped reads and account/master-data writes, notification read updates and EXECUTE on customer-facing routines. Reserve DDL, event management, internal payment helpers and scheduler privileges for trusted accounts.

Use Asia/Kuala_Lumpur in PHP, +08:00 database sessions and MYR. Choose MySQL events or the protected CLI once per minute for expiry, completion and shared game pricing. Leave `evt_auto_recover` disabled. See the [runbook](docs/phase-5/README.md) before enabling either method. `ARENAOS_CLI_CONFIG` selects a private configuration for CLI commands.

## Customer experience and discovery

The customer interface has five primary navigation destinations: **Home, Play, Facilities, Community and My Bookings** (My Bookings appears after sign-in). Visitors can explore facilities, community games, About ArenaOS, Booking Policies and the Help Centre without signing in. Play remains the central action hub for private court bookings, joining games and creating games.

- **Facility details:** open any listed facility to review database-backed sport, capacity, operating hours, peak/off-peak pricing and eligible booking actions. Actual availability is checked after the date and time are selected, not presumed from the facility card.
- **Booking guidance:** a visible four-step progress indicator, available-time selection and clear payment summary support the existing database-backed booking flow. Community checkout explains the upfront amount, settlement deadline, refunds and fixed-size games.
- **My Bookings:** shows 25 records per page, with next-page links only when another page exists. Booking details, receipt links, transaction records, cancellations and notification actions retain their existing server-side rules.
- **Responsive design:** public pages use the separate customer stylesheet. The Phase 04 administrator stylesheet remains separate. Images are local sports illustrations; a sports photograph does not claim to depict an exact facility.
- **UI smoke checks:** the new PHP smoke test checks route files, public/admin navigation separation and booking progress markup without needing a database. The new customer interface workflow defines PHP and JavaScript syntax checks. Run these after each deployment and perform browser/usability testing on an isolated installation.

For the design audit, accessibility checklist, manual validation requirements and outstanding checks, see [Customer experience implementation review](docs/customer-experience/README.md). These changes do **not** introduce database migrations or modify financial rules.

## Application

- **AutoBook, AutoPrice and AutoFlex** validate private or community bookings, calculate prorated rates and recommend the cheapest eligible court. Customers confirm server-issued quotes and pay through the simulator.
- **Community games** count paid spots. Pay the maximum per spot at checkout. At 90 minutes before play the game is confirmed with an exact split, or cancelled with a full refund below minimum. No additional payment is requested.
- **Administration** supports master data, customer status, booking and payment oversight, participant balances, charts and seven printable/exportable reports. All time is the default. It spans the earliest to latest booking, transaction or current date. Filters include date presets, custom dates, sport, facility and booking status. Reports support row search and sorting by a selected column. The preview, print view and CSV use the same ordering. Account Settings permits ordinary name and phone updates without re-verification; email and password changes require the current password. Customers use an 8-character minimum and administrators retain a 12-character minimum; both use the shared password policy. Print supports the browser's Save as PDF option.
- **REST API** uses the same customer sessions, quotes and procedures. The booking screens offer the available times and eligible courts for a sport. Customer navigation fetches the live unread notification count. See [API.md](API.md).
- **Stack** uses HTML5, custom CSS3, vanilla JavaScript, native PHP, PDO and MySQL. Bootstrap 5, Chart.js and Lucide Icons are bundled locally with their licenses. No application build or package installation is required.

Visitors can browse and choose a session before signing in. Sign-in returns customers to the selected action. The account menu provides settings, booking history, receipts and sign-out. The home page uses a static sports photograph and a single Play action.

Administrators can permanently delete an unused facility if the web database account has DELETE on facilities. Referenced courts can be deactivated after ongoing and upcoming reservations end.

## Structure

| Location | Purpose |
|---|---|
| Root PHP pages | Homepage, facilities, community, register, login and POST logout |
| `customer/`, `admin/` | Named portal pages |
| `api/` | Ten JSON endpoints |
| `includes/` | Shared page handlers, authentication, PDO, booking, reporting and layout |
| `assets/` | CSS, JavaScript, imagery and licensed libraries |
| `config/`, `bin/` | Private settings and CLI operations |
| `database/` | Sanitized current fresh-install snapshot and versioned migrations |

## Database and reporting

The current export contains eight physical tables, 73 columns, seven views, 13 stored procedures and three event definitions. It includes the facilities' booking mode, booking recovery and settlement fields, and settlement reporting views. The seed data preserves five sports, nine game formats and 13 facilities; customer, administrator, booking, participant, payment and notification records are not included. Legacy migrations 001–003 remain in source control for the historical baseline only. After 004 the database has eight physical tables, eight views, 14 procedures and four events, including one retired event.

Booking demand uses session start dates. Financial reports use transaction dates and count only successful movements in simulated collections. Utilization estimates confirmed/completed minutes against current opening hours. Participation counts funded active spots at query time. The settlement report distinguishes pending, settled, refunded and legacy outcomes. The active-customer KPI is a current snapshot. These historical records cannot establish attendance.

For an IMS560 demo, compare a mixed-rate quote, join a community game from a second account, cancel one guest spot and inspect the linked refund. Use the same filters in an admin report and its CSV. Compare `EXPLAIN` for availability and reporting queries against the facility/status/time and payment-status/date indexes. See [TESTING.md](TESTING.md) for verification and environment limitations.

### Community booking window update
Existing installations on migration 004 must back up the database and apply `database/migrations/005_community_booking_window.sql` in maintenance mode before using the seven-day community booking window. Fresh imports of the updated SQL export already include the revised procedure. No table changes are required.
