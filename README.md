# ArenaOS

**Autonomous Sports Facility Booking and Player Matching System**  
*Book smarter. Play together.*

ArenaOS is a web application for a single sports centre. It lets customers reserve entire courts, create or join community sports sessions, and share rental costs. The system aims to recover incomplete community sessions automatically rather than relying on staff to approve each booking.

Developed for **IMS560 — Advanced Database Management System** as a university group project. The design emphasizes relational database integrity, automated business rules and a usable customer/admin interface.

## Project status

**Native PHP application implemented.** The checkout includes public booking discovery, customer and administrator portals, and two migrations for the existing eight-table database. AutoRecover can be exercised manually in an isolated database. Its scheduled event is disabled by default.

## Main features

| Feature | Purpose |
|---|---|
| AutoBook | Automatically reserve a facility and confirm successful paid bookings |
| AutoFlex | Recommend an eligible available court within the customer's budget |
| AutoMatch | Create/join community sessions and reserve spots for friends |
| AutoPrice | Calculate peak and off-peak rental charges |
| AutoRecover | Warn about incomplete sessions, seek additional players, offer shared-cost recovery, or cancel/refund |
| Business intelligence | View booking, collection, refund, recovery and booked utilization reports |

Payments and refunds are simulated. Notifications are in-app. Player matching is rule-based rather than AI-driven.

### User roles

- **Customer:** Register/login, find facilities, make private bookings, create/join community sessions, manage eligible cancellations, respond to recovery offers, view bookings, payments and alerts.
- **Administrator:** Manage sports, game formats, facilities and customer accounts; monitor bookings, recovery, payments and business analytics. Routine reservations do not require admin approval.

### AutoRecover example

A badminton doubles session costs RM60 and requires four players. Two players have paid RM15 each. Two hours before the session, recovery warns the participants and opens an urgent player search. At 90 minutes before start, with two paid spots remaining, ArenaOS can offer recreational singles for an additional RM15 per spot. Both participants must consent and pay before T−60. Otherwise, the recovery worker cancels the session and refunds eligible charges.

## Technology stack

| Component | Technology |
|---|---|
| Frontend | HTML5, custom CSS3, vanilla JavaScript, Bootstrap 5 |
| Backend | Native PHP, PHP PDO |
| Database | MySQL 8.x, InnoDB, utf8mb4 |
| Database management | phpMyAdmin |
| Local server | Laragon / Apache |
| Charts and icons | Chart.js and Lucide Icons |
| Version control | GitHub |
| Development assistant | Codex |

Bootstrap 5, Chart.js and Lucide Icons are the only approved external frontend libraries. Bootstrap is primarily for responsive layouts and functional components. Custom CSS defines ArenaOS's visual identity.

The application must run directly in Laragon after standard PHP and database setup, without a build process or package installation. Laravel, React, Vue, Tailwind CSS, jQuery, Node.js, npm, Composer and unnecessary dependencies are out of scope.

The recommended environment includes PHP 8.2 or later on a supported release, the PDO MySQL extension, MySQL 8.0.16 or later (prefer a supported 8.x release), Apache, and the Asia/Kuala_Lumpur timezone. Verify the actual server version and SQL import compatibility.

## Database

The simplified relational design contains **8 entities and 66 attributes**:

| Table | Description |
|---|---|
| `users` | Customer/admin accounts |
| `sports` | Sports categories |
| `game_formats` | Target and minimum playable player counts |
| `facilities` | Courts, capacity, operating hours and rates |
| `bookings` | Private and community reservations |
| `participants` | Community player spots, including guests |
| `payments` | Initial payments, additional payments and refunds |
| `notifications` | Persistent in-app alerts |

Database name for local development: `arenaos`.

The intended database export location is `database/arenaos.sql`. It should contain table structures, fictional data, views, stored procedures and scheduled events. Inspect the actual export to confirm all objects are present. Keep real customer records, credentials and unsanitized backups out of GitHub.

Views and routines are used for retrieval, reporting and transactional booking operations. They do not add physical entities to the ERD. See [AGENTS.md](AGENTS.md) for the full rules and expected SQL interfaces.

## Getting started locally

1. Place the project in `D:\app\laragon\www\arenaos` and start Apache and MySQL in Laragon. Check that PHP has `pdo_mysql` enabled and that `SELECT VERSION();` reports a supported MySQL version. No build or package installation is required.
2. Give the Laragon Apache virtual host a document root ending in `arenaos/public`. Add or adapt the `arenaos.test` virtual host in Laragon, then reload Apache.

   ```apache
   <VirtualHost *:80>
       ServerName arenaos.test
       DocumentRoot "D:/app/laragon/www/arenaos/public"
       <Directory "D:/app/laragon/www/arenaos/public">
           AllowOverride Options Indexes
           Require all granted
       </Directory>
   </VirtualHost>
   ```

   Where Laragon also serves the parent `www` folder through localhost, deny HTTP access to the project directory in that host or keep the checkout outside that shared document root and adjust the virtual host path. Check that `/database/arenaos.sql`, `/config/app.php`, and `/.git/config` are inaccessible from every configured hostname and alias. For a protected subdirectory alias, set `base_url` to that prefix, such as `/arenaos`.
3. Use the procedure below to prepare the database. The existing Laragon database can be migrated directly after backup and isolated verification. For a fresh demo, create an empty `arenaos` database and import `database/arenaos.sql` once before applying the migrations.
4. Copy `config/app.example.php` to `config/app.php`. Set the MySQL host, port, database name, and actual application account credentials. Leave `base_url` empty for `http://arenaos.test/`. The config file is ignored by Git. PHP and MySQL connections use Malaysian wall-clock time.
5. Visit `http://arenaos.test/`. Register a customer through the site. For a development admin, run the following from Laragon Terminal with permission to create user rows, and enter a password of your choosing when prompted.

   ```bat
   php bin/create-account.php admin admin@arenaos.test "ArenaOS Demo Admin"
   ```

   Pick an unused email if the demo export already contains that account. You may also sign in with an existing active account if you know its valid password. Configure a restricted web account and provision online administrator accounts through a trusted operator. Demo accounts belong in local environments only.

### Apply the migrations

Back up your existing database and verify both migrations on an isolated copy first. Put the site in maintenance and stop scheduled writes while applying them through phpMyAdmin or the MySQL CLI. Routine and event DDL auto-commits. Use an account permitted to alter events and recreate the routines, and keep its definer permissions available afterwards.

| File | Purpose | Verification |
|---|---|---|
| `database/migrations/001_booking_integrity.sql` | Adds nullable `bookings.recovery_arrangement` and replaces eight routine definitions. Booking and join require a server-issued quote and an idempotency reference. Cancellation accepts a spot count and request reference. Recovery freezes a supported arrangement and exact fees. | Verify eight procedures were replaced, execute a mixed-rate quote and booking, and check that duplicate confirmation returns the same booking with one charge. Test joining, cancellation, and refunds. |
| `database/migrations/002_scheduler_timezone.sql` | Updates event schedules in the +08:00 session timezone and replaces completion processing with repeat-safe completion notifications. | Verify the three event time zones and that AutoRecover remains disabled. In isolation, check that due bookings complete once and receive one completion alert per recipient. |

Apply the files once in numerical order. The migrations do not reimport seed data or rewrite historical booking or payment rows. If a statement fails, inspect which DDL succeeded before continuing. A database restore from the verified backup is the fallback for a failed migration. Do not rerun either file blindly on a database whose migration state is unknown.

```sql
SHOW FULL TABLES;
SHOW PROCEDURE STATUS WHERE Db = DATABASE();
SHOW EVENTS;
SHOW VARIABLES LIKE 'event_scheduler';
```

Expect eight base tables, five views, twelve procedures and three events. Review the dump's original definers and grant an appropriate durable MySQL account when importing on a different host. For app access, grant scoped SELECT on the required records and views, INSERT/UPDATE on users and master data as required, UPDATE on notification read state, and EXECUTE on the customer-facing routines (`sp_check_availability`, `sp_calculate_price`, `sp_allocate_facility`, `sp_create_booking`, `sp_join_session`, `sp_cancel_booking`) plus `sp_accept_recovery`. The web account needs no direct payment writes, payment-helper execution, schema DDL, or EVENT rights. Scheduler execution needs its own routine permissions.

Use MySQL events for expiry and completion when supported. Alternatively disable both events in this database and run `php bin/run-scheduler.php` on a private minute schedule with a configuration granting access to the scheduler procedures and visibility of both events. The runner requires both events to be visible and disabled, serializes overlapping runs, and handles expiry and completion. Set the CLI-only `ARENAOS_CLI_CONFIG` environment variable to an absolute path to a separate private configuration when using a dedicated scheduler account. Keep `evt_auto_recover` disabled and use an isolated database for manual recovery testing.

## Repository layout

| Path | Purpose |
|---|---|
| `public/` | HTTP entry point and browser-ready CSS, JavaScript, icons, photos, and pinned library distributions |
| `src/` | PDO, authorization, shared layout, catalogue, booking, customer and admin features |
| `config/` | Private configuration and a committed example |
| `database/` | Original SQL export and numbered migrations |
| `bin/` | CLI account provisioning and optional expiry/completion runner |

Bootstrap 5.3.8, Chart.js 4.5.1 and Lucide 0.468.0 are served from the repository. Their license files are beside the distributions. The homepage uses a generated sports-centre photograph and the catalogue uses a CSS court treatment.

## Demo walkthrough

1. Register two customers and sign in with the first. Use **Book a Court** to select a future slot and compare prices. Confirm a mixed peak/off-peak booking and open its simulated receipt.
2. Create a badminton doubles community game at least three hours ahead. In a separate browser session, sign in with the second customer. Find the game, review the spot fee and join. Fill all four spots to demonstrate automatic confirmation. Cancel a guest spot while more than two hours remain to demonstrate reopening and a linked refund.
3. In an isolated database only, build a doubles fixture with two paid spots and an upcoming start. Call `sp_auto_recover()` at T−120 and T−90, using controlled fixture times. Follow each customer's notification and accept the singles offer. For a second run, decline and advance the fixture to T−60 to demonstrate cancellation and refund. Leave the event disabled.
4. Sign in as the admin. Review date-filtered collections, booked utilization, customer and booking details, the scheduler metadata, and CSV reports.

See [TESTING.md](TESTING.md) for checks performed and remaining limitations.

## Deployment

Online hosting is planned after local testing. Choose a PHP/MySQL hosting provider that supports the required database objects, transactions, HTTPS and scheduled execution (MySQL Event Scheduler or a secure PHP CLI cron job). The provider has not yet been selected.

Export an updated sanitized database using phpMyAdmin's Custom SQL export, including routines and events. Use reviewed migrations for existing deployments. Configure production database credentials, restrict access to private files, disable demo credentials, check time zones and validate automation before enabling it. Do not run both the event scheduler and a cron runner for the same task unless their concurrency is intentionally controlled and tested.

## Academic scope

IMS560 group project deliverables: 10–15 minute presentation (10%), final report (15%), and complete working system/source code with database export (35%). Online deployment is an optional enhancement. The project is designed for a single centre, two user roles and simulated transactions; commercial operation is a potential future direction, not a claim of production readiness.
