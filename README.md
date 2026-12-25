# ArenaOS

**Book smarter. Play together.**

ArenaOS is a database-driven sports facility booking and player matching system for a single sports centre. Customers book courts, create or join community games, and manage their reservations. Administrators manage facilities, sports, game formats, customers, payments and reports. Payments are simulated; no real funds are transferred.

This `main` branch is the streamlined localhost distribution. It includes the complete application, bundled frontend libraries and a single clean-install SQL file. The development branch retains engineering notes, migration history and extended QA materials.

## 1. Requirements

- Laragon (Windows) or an equivalent local Apache 2.4 and PHP environment.
- PHP 8.2 or newer with PDO and `pdo_mysql` enabled.
- MySQL 8.x (8.4.3 is the project's local reference version; MariaDB is not the tested target).
- Apache `mod_rewrite`, `mod_dir` and `mod_authz_core`, with project-level `.htaccess` overrides enabled.
- A modern browser. No Composer, npm, Node.js, build step or external payment account is required.

## 2. Download and extract

1. Open the [ArenaOS repository](https://github.com/zafirhusaini/arenaos) on the `main` branch and select **Code → Download ZIP**.
2. Extract the ZIP into Laragon's document root (usually `C:\laragon\www\`).
3. Rename the extracted folder to `arenaos`. The path must be `<Laragon>\www\arenaos\index.php`, not a nested `arenaos-main\arenaos\index.php`.
4. Keep all hidden `.htaccess` files. Start Apache and MySQL in Laragon.

Before adding credentials, confirm that visiting `http://localhost/arenaos/includes/` and `http://localhost/arenaos/database/arenaos.sql` returns **403 Forbidden**. If not, fix Apache overrides before continuing. PHP's built-in server does not enforce these rules.

## 3. Install the database

**Fresh installations only.** Do not import this file into a database containing existing ArenaOS data.

1. Open phpMyAdmin using Laragon, or your local MySQL client.
2. Create a new database named `arenaos` with character set `utf8mb4`. For example:

   ```sql
   CREATE DATABASE arenaos CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
   ```

3. Select the new database and import [`database/arenaos.sql`](database/arenaos.sql). Use the database owner (for example, the local MySQL root account) to create tables, foreign keys, views, procedures and events. Allow the import to finish and stop if any errors occur. Do not use an option that ignores SQL errors.

   Alternatively, from Laragon Terminal (Command Prompt) in the project folder:

   ```bat
   mysql -u root -p arenaos < database\arenaos.sql
   ```

   Enter your local MySQL password when prompted (press Enter if your own local installation uses an empty root password).

The SQL includes the sanitized starting schema and the shared-game, seven-day community booking and hourly scheduling updates (004–006) in order. **Import it only once; no additional migrations are required.** It seeds five sports, nine game formats and thirteen facilities. It includes three localhost assessment accounts listed below, with hashed passwords. It does not contain existing customer data, bookings, participants, payment records or notifications.

If a fresh import fails, investigate the error and start again with a new empty database. Never drop or overwrite a database that contains real records. Existing installations must be backed up and upgraded separately; see the [development branch](https://github.com/zafirhusaini/arenaos/tree/dev/phase-4-professional-refinement) for historical migrations and upgrade notes.

## 4. Configure the PHP application

Copy `config/app.example.php` to `config/app.php`. Edit the copy with your own database settings. Example for a private local Laragon installation with root access and no configured password:

```php
<?php
return [
    'base_url' => '',
    'host' => '127.0.0.1',
    'port' => 3306,
    'database' => 'arenaos',
    'username' => 'root',
    'password' => '',
];
```

Use your actual username, password and port. For a shared or hosted environment, use a dedicated restricted application account, never root. An empty `base_url` detects the app path automatically. Your `config/app.php` is ignored by Git; do not commit it or share it.

## 5. Enable automatic scheduling

ArenaOS uses MySQL events to expire reservations, complete bookings and settle community games. Open the SQL tab on your `arenaos` database as its owner and run:

```sql
SHOW VARIABLES LIKE 'event_scheduler';
SELECT EVENT_NAME, STATUS, TIME_ZONE
FROM information_schema.EVENTS
WHERE EVENT_SCHEMA = DATABASE();
```

Expected: `evt_complete_bookings`, `evt_expire_bookings` and `evt_settle_games` are enabled; `evt_auto_recover` is disabled. All four use `+08:00` (Malaysia time). If the scheduler is OFF on your own local MySQL server, enable it:

```sql
SET GLOBAL event_scheduler = ON;
```

This affects the entire MySQL instance. On a shared server, ask the administrator instead. To persist it on your own local server, configure `event_scheduler=ON` under `[mysqld]` in MySQL's configuration and restart MySQL when appropriate. Do not run the CLI scheduler while the three MySQL events are enabled. If events are unavailable, the protected `bin/run-scheduler.php` supports a separate once-per-minute CLI setup with all four events disabled; consult the development branch's scheduler guide.

## 6. Create accounts and open ArenaOS

Open **http://localhost/arenaos/** in your browser. Register through the public interface to create a customer account.

The fresh SQL import includes these active assessment accounts:

| Name | Role | Email | Password |
|---|---|---|---|
| ArenaOS Administrator | Administrator | admin@arenaos.com | 12345678 |
| Adam Hakim | Customer | user1@arenaos.com | 12345678 |
| Aiman Faris | Customer | user2@arenaos.com | 12345678 |

**Localhost only:** these public passwords are intentionally weak. Change them before any shared or hosted deployment. The seeded administrator is an exception to the 12-character account creation policy; new administrator passwords must still meet that policy.

To create an additional administrator, open Laragon Terminal in the project folder and run:

```bat
php bin/create-account.php admin operator@example.com "ArenaOS Operator"
```

Replace the email and name with your own. Enter a new password (at least 12 characters) when prompted. The password may be visible while typing in the terminal. Sign in using the account you created. Customers use the normal public registration flow (minimum eight characters).

## 7. Verify the installation

From the same project folder:

```bat
php bin/check-rules.php
php bin/check-integrity.php
```

The integrity check is read-only and requires database metadata visibility, including routine parameters and events. Run it using a trusted local database owner configuration if using a restricted application account. The CLI can select a separate private configuration with `ARENAOS_CLI_CONFIG`.

Check that these workflows work in your local browser:

- Register a customer and sign in. Make a private court booking using the simulated checkout.
- Create and join a community game from separate customer accounts.
- Review booking history, payment receipts, cancellation and refund records.
- Sign in as the administrator. Open Overview, master-data pages, bookings, payments and reports.
- Confirm scheduled processing and check the database integrity again.

These checks are a starting point, not proof of commercial production readiness. Use a separate test database for destructive, load or integration testing.

## Structure

| File or folder | Purpose |
|---|---|
| Root PHP files | Homepage, Play, facilities, policies, authentication and public pages |
| `customer/` | Customer booking, checkout, payments and account pages |
| `admin/` | Administrator interface and reports |
| `api/` | JSON endpoints |
| `includes/` | Shared PHP logic, database access and rendering |
| `assets/` | Styles, scripts, sports imagery and bundled library licenses |
| `config/` | Local configuration template and access protection |
| `database/arenaos.sql` | Complete, sanitized fresh-install database |
| `bin/` | Account creation, scheduler and installation checks |

## System notes

- Eight physical database tables: users, sports, game formats, facilities, bookings, participants, payments and notifications.
- Malaysian Ringgit (RM) and Malaysia time (MYT, UTC+08:00).
- Private reservations: 15 minutes to 14 days ahead. Community game creation: 3 hours to 7 days ahead. Whole-hour starts and 1–3 hour durations; operating hours and availability apply.
- Community participants pay their maximum per-spot price up front. The system settles 90 minutes before play; it refunds excess when the minimum is reached, or cancels and refunds if the minimum is not reached.
- Reports use actual booking and payment records. Successful refunds reduce net collections.
- Built with native PHP, PDO, MySQL, HTML, CSS, JavaScript, Bootstrap, Chart.js and Lucide. The frontend libraries and their licenses are included.

Source baseline: development commit [`5d92633`](https://github.com/zafirhusaini/arenaos/commit/5d926331708e05670ccb135cd74fdfec833d5734). This is a localhost installation distribution, not a live-payment or production-deployment certification.
