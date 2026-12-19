# ArenaOS

**Book smarter. Play together.** ArenaOS is an IMS560 sports facility booking and player matching application for a single sports centre. Customers initiate reservations, MySQL processes them, and administrators oversee operations.

## Getting started locally

1. Download this branch (or main after merge) and extract its contents into `D:\app\laragon\www\arenaos`. The root should contain `index.php`. Include all hidden `.htaccess` files. For an existing Git checkout, switch branches or update after merge. Preserve your private `config/app.php`. When updating by ZIP, use a clean folder and copy your existing private configuration into it to avoid stale entry points.
2. Start Apache and MySQL in Laragon. Use supported PHP 8.2+ with PDO MySQL and MySQL 8.x. The project targets MySQL 8.4.3, InnoDB and utf8mb4.
3. For an **existing database**, read [Phase 4 upgrade](#phase-4-upgrade) first. For a **fresh installation**, create an empty database called `arenaos`, select it in phpMyAdmin and import these files once in order:
   1. `database/arenaos.sql`
   2. `database/migrations/001_booking_integrity.sql`
   3. `database/migrations/002_scheduler_timezone.sql`
   4. `database/migrations/003_reviewed_terms.sql`

   Use a database owner for installation. Check routine/event definers and scheduled writes on the target host. If migration state is uncertain, inspect `SHOW CREATE PROCEDURE sp_create_booking`, `SHOW COLUMNS FROM bookings LIKE 'recovery_arrangement'`, and `SHOW EVENTS` before applying SQL.
4. For a new configuration, copy `config/app.example.php` to `config/app.php`. Set MySQL host, port, database, username and password locally. An empty `base_url` discovers the install path automatically. A previous custom-domain value can be cleared. A fixed path such as `/arenaos` or an HTTPS application URL can also be configured.
5. Open **http://localhost/arenaos/**. Existing account passwords work. Public registration creates a customer. To provision a new administrator from Laragon Terminal, use an unused email and enter a password at the prompt:
   ```bat
   php bin/create-account.php admin operator@example.com "ArenaOS Operator"
   ```

## Phase 4 upgrade

Deploy the PHP changes and migration 003 together. Back up data, routines, views, grants and events privately, verify restore into a disposable database, stop scheduled writers and put the application into maintenance before DDL. Never import the seed export into an existing installation.

1. Inspect the schema and routine definitions. A phase 3 installation has `bookings.recovery_arrangement`, 10 inputs to `sp_create_booking` and four to `sp_cancel_booking`. Do not repeat 001 on this installation.
2. Check `information_schema.EVENTS` for the application schema. Some exports recreate events with UTC timing. For the stock post-001 definitions, apply 002 if the event zones are not +08:00 or the updated completion routine is missing. Record prior enablement and verify it afterwards. Review custom event bodies and definers separately.
3. Apply `database/migrations/003_reviewed_terms.sql` as the installation owner. This replaces three procedures. No tables, rows, views or schedules change. MySQL DDL commits implicitly. Check definers and restore scoped EXECUTE grants that may have been removed. Refresh old tabs and request new quotes.
4. Run `php bin/check-rules.php` and `php bin/check-integrity.php` with PHP PDO MySQL and a trusted CLI configuration. The second command reads records and metadata only. Exit 1 calls for review and exit 2 indicates an execution failure. Investigate overdue games before any recovery run, which can trigger cancellations and refunds across the entire backlog.
5. Test a booking, join, cancellation and receipt on the disposable copy. Resume the previous expiry and completion mechanism only after review. **Leave evt_auto_recover disabled.** For rollback, keep maintenance enabled, restore the three previous procedure definitions and grants from backup and switch back to matching PHP. Preserve the transaction ledger. Restore schedule definitions separately if changed.

See [Phase 4 audit and verification](docs/phase-4/README.md) for evidence and the database contract.

### Apache and hosting requirements

The supported root layout requires Apache 2.4 with PHP, mod_dir, mod_rewrite, mod_authz_core and working project-level overrides for access, options, rewrites and directory index. The included rules disable listings and deny private directories, hidden paths, backups and SQL. Before placing credentials or an export on a new or shared host, verify a harmless probe such as `/arenaos/includes/layout.php` returns 403, and verify directory listing is denied. If overrides are ignored, keep private files outside the served tree until equivalent server protections are available. PHP's built-in file server ignores these rules.

For online hosting, verify HTTPS, session cookies, PDO MySQL, REST GET/POST with JSON and headers, transactions, row locks, foreign keys, views, stored procedures and migration privileges. Confirm database event support or private CLI cron capabilities with the provider, including InfinityFree. The web account needs scoped reads and account/master-data writes, notification read updates and EXECUTE on customer-facing routines. Reserve DDL, event management, internal payment helpers and scheduler privileges for trusted accounts.

Use Asia/Kuala_Lumpur in PHP, +08:00 database sessions and MYR. Keep AutoRecover's event disabled pending scheduled lifecycle verification. Expiry and completion can run through database events or the private `bin/run-scheduler.php` runner. The existing runner requires both event definitions visible and disabled, takes a database lock and runs expiry and completion only. A host that cannot store event definitions needs a compatible database service. `ARENAOS_CLI_CONFIG` selects a private configuration for CLI commands.

## Application

- **AutoBook, AutoPrice and AutoFlex** validate private or community bookings, calculate prorated rates and recommend the cheapest eligible court. Customers confirm server-issued quotes and pay through the simulator.
- **AutoMatch and AutoRecover** handle shared spots, exact settlement, cancellations, refunds and eligible recovery offers. The supported reduced arrangement is two paid badminton doubles spots converted to recreational singles. Customer pages include receipts, profile and notifications.
- **Administration** supports master data, customer status, booking and payment oversight, read-only scheduler status on the dashboard, nine charts, and seven printable/exportable reports. All time is the default. It spans the earliest to latest booking, transaction or current date. Filters include date presets, custom dates, sport, facility and booking status. Reports support row search and sorting by a selected column. The preview, print view and CSV use the same ordering. Administrators can open Account Settings from the header and confirm changes with their current password. Print supports the browser's Save as PDF option.
- **REST API** uses the same customer sessions, quotes and procedures. The booking form fetches facilities when the sport changes. Customer navigation fetches the live unread notification count. See [API.md](API.md).
- **Stack** uses HTML5, custom CSS3, vanilla JavaScript, native PHP, PDO and MySQL. Bootstrap 5, Chart.js and Lucide Icons are bundled locally with their licenses. No application build or package installation is required.

Customers return to the homepage after sign-in. The account menu provides settings, booking history, receipts and sign-out. The five local sport images are illustrative, including generated scenes. The carousel rotates every three seconds and starts paused when reduced motion is requested.

Administrators can permanently delete an unused facility if the web database account has DELETE on facilities. Referenced courts can be deactivated after ongoing and upcoming reservations end.

## Structure

| Location | Purpose |
|---|---|
| Root PHP pages | Homepage, facilities, community, register, login and POST logout |
| `customer/`, `admin/` | Named portal pages |
| `api/` | Eight JSON endpoints |
| `includes/` | Shared page handlers, authentication, PDO, booking, reporting and layout |
| `assets/` | CSS, JavaScript, imagery and licensed libraries |
| `config/`, `bin/` | Private settings and CLI operations |
| `database/` | Original baseline and migrations 001–003 |

## Database and reporting

The baseline export contains eight tables and 66 columns. The migrated schema adds nullable `bookings.recovery_arrangement` for 67 columns. The five views, twelve procedures and three event definitions are retained. Migration 001 makes booking and joining quote-aware, supports idempotent payment and cancellation, and freezes recovery terms. Migration 002 aligns event time zones and completion notifications. Migration 003 checks reviewed booking and refund terms during settlement.

Booking demand uses session start dates. Financial reports use transaction dates and count only successful movements in simulated collections. Utilization estimates confirmed/completed minutes against current opening hours. Participation counts active spots at query time. Recovery outcomes use recorded statuses. The active-customer KPI is a current snapshot. These historical records cannot establish attendance or a reliable recovery-entry denominator.

For an IMS560 demo, compare a mixed-rate quote, join a community game from a second account, cancel one guest spot and inspect the linked refund. Use the same filters in an admin report and its CSV. Compare `EXPLAIN` for availability and reporting queries against the facility/status/time and payment-status/date indexes. See [TESTING.md](TESTING.md) for verification and environment limitations.
