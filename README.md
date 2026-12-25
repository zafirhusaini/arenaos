# ArenaOS

**Book smarter. Play together.**

ArenaOS is a database-driven sports facility booking and community game platform for a single sports centre. Customers can reserve courts, create or join games and manage bookings, while administrators oversee facilities, customers, payments and operational reports.

## Features

| Customer | Administrator |
|---|---|
| Court reservations and availability | Overview and operational analytics |
| Community game creation and joining | Sports, facilities and game formats |
| Booking history and cancellations | Booking and customer management |
| Checkout, payment history and receipts | Payment management and reports |
| Notifications and account management | Controlled deletion of eligible records |

## Technology stack

PHP (native PHP and PDO), MySQL, HTML, CSS, JavaScript, Bootstrap, Chart.js and Lucide.

## Database architecture

ArenaOS uses eight relational tables: `users`, `sports`, `game_formats`, `facilities`, `bookings`, `participants`, `payments` and `notifications`.

The database implements foreign keys, constraints, indexes, views, stored procedures, scheduled events and transactional booking operations. These support referential integrity, availability checks, reservation conflict prevention and automated community game settlement.

## Local installation

### Requirements

- Laragon or equivalent Apache 2.4 environment with project-level .htaccess overrides and mod_rewrite enabled.
- PHP 8.2+ with PDO and pdo_mysql.
- MySQL 8.x (reference version: 8.4.3).
- Modern web browser.

No Composer, npm or frontend build step is required.

### 1. Download and extract

Download the [main branch ZIP](https://github.com/zafirhusaini/arenaos/archive/refs/heads/main.zip), extract it into Laragon's document root and rename the extracted folder to `arenaos`. Ensure `arenaos/index.php` exists directly inside that folder. Retain hidden .htaccess files.

Start Apache and MySQL. Before adding credentials, verify that `http://localhost/arenaos/includes/` and `http://localhost/arenaos/database/arenaos.sql` return HTTP 403. Fix Apache access protection if they do not.

### 2. Import the database

Open phpMyAdmin, create an empty database named `arenaos` using utf8mb4, and import [database/arenaos.sql](database/arenaos.sql) as the database owner.

The SQL is a complete fresh-install snapshot with reference data and schema updates. Import it once only. Do not replay historical migrations or import over an existing database. Stop and investigate any SQL errors.

### 3. Configure the application

Copy `config/app.example.php` to `config/app.php` and adjust the settings for your local environment:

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

An empty base URL enables automatic path detection. Use your actual database credentials. Never commit config/app.php or use root for a shared deployment.

### 4. Enable scheduled processing

In phpMyAdmin, select the ArenaOS database and run:

```sql
SHOW VARIABLES LIKE 'event_scheduler';
SHOW EVENTS;
```

The expiry, completion and settlement events should be enabled; the legacy auto-recovery event should be disabled. If the scheduler is OFF on your private local MySQL server, run:

```sql
SET GLOBAL event_scheduler = ON;
```

This setting affects the entire MySQL instance. Do not run the CLI scheduler concurrently with enabled database scheduling events.

### 5. Open ArenaOS

Visit [http://localhost/arenaos/](http://localhost/arenaos/).

## Sample accounts

| Role | Email | Password |
|---|---|---|
| Administrator | admin@arenaos.com | 12345678 |
| Customer 1 | user1@arenaos.com | 12345678 |
| Customer 2 | user2@arenaos.com | 12345678 |

These credentials are for private localhost assessment only. Change or remove sample accounts before shared or public deployment. New administrator accounts require a password of at least 12 characters; the sample administrator is a local assessment exception.

If sample accounts are missing or cannot sign in, register customers through the website and create an administrator from Laragon Terminal in the project directory:

```bat
php bin/create-account.php admin operator@example.com "ArenaOS Operator"
```

Follow the password prompt.

## Booking rules

- Private reservations: 15 minutes to 14 days in advance.
- Community games: 3 hours to 7 days in advance.
- Whole-hour start times and durations of 1–3 hours, subject to availability and operating hours.
- Community settlement occurs 90 minutes before play. Excess payments are refunded when the minimum is reached; otherwise the game is cancelled and refunded.
- Currency: Malaysian Ringgit (RM). Time zone: Malaysia time (UTC+08:00).

## REST-style API

ArenaOS exposes JSON endpoints using HTTP GET and POST. Protected endpoints use PHP session authentication and role-based access.

| Method | Endpoint | Access |
|---|---|---|
| GET | /api/sports.php | Public |
| GET | /api/facilities.php | Public |
| GET | /api/formats.php | Public |
| GET | /api/availability.php | Public |
| GET | /api/community.php | Public |
| GET, POST | /api/bookings.php | Customer |
| GET, POST | /api/join-session.php | Customer |
| GET, POST | /api/cancellations.php | Customer |
| GET, POST | /api/notifications.php | Signed-in user |
| GET | /api/reports.php | Administrator |

### Test with Postman

Create a GET request to:

```http
http://localhost/arenaos/api/sports.php
```

Select No Auth, set the Accept header to application/json and click Send. Expected status: 200 OK.

Example response (abbreviated):

```json
{
  "ok": true,
  "data": [
    {"sport_id": 1, "sport_name": "Badminton"}
  ]
}
```

Other public examples: `/api/facilities.php?sport=1` and `/api/formats.php?sport=1`.

Protected requests require a valid session cookie. POST requests additionally require Content-Type: application/json and X-CSRF-Token from an authenticated API response. Booking, joining and cancellation POST requests require a server-issued quote; notification POST requests accept a notification ID.

Common response codes: 200 success, 400 invalid input, 401 authentication required, 403 forbidden, 405 unsupported method, 409 conflict, 413 oversized request, 415 unsupported media type, 500 internal error and 503 database service unavailable.

## Verification

From Laragon Terminal in the project folder:

```bat
php bin/check-rules.php
php bin/check-integrity.php
```

The integrity check requires database metadata access. Verify customer booking, community joining, cancellation, receipts and administrator reporting in the browser. Use a separate database for destructive or load testing.

## Project structure

| Path | Purpose |
|---|---|
| Root PHP files | Public pages and authentication |
| customer/ | Customer workflows |
| admin/ | Administration and reporting |
| api/ | JSON endpoints |
| includes/ | Shared application and database logic |
| assets/ | Styles, scripts, images and libraries |
| config/ | Local configuration template |
| database/ | Fresh-install SQL |
| bin/ | CLI verification and maintenance |

## Security and limitations

ArenaOS implements password hashing, prepared statements, session authentication, role-based authorization and CSRF protection. Payments are simulated; no real funds are transferred. This distribution is intended for localhost installation and assessment, not certified production deployment.

Development history and extended QA documentation are available on the [development branch](https://github.com/zafirhusaini/arenaos/tree/dev/phase-4-professional-refinement).

## Project information

IMS560 — Advanced Database Management System.
