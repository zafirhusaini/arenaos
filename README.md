# ArenaOS

**Autonomous Sports Facility Booking and Player Matching System**  
*Book smarter. Play together.*

ArenaOS is a web application for a single sports centre. It lets customers reserve entire courts, create or join community sports sessions, and share rental costs. The system aims to recover incomplete community sessions automatically rather than relying on staff to approve each booking.

Developed for **IMS560 — Advanced Database Management System** as a university group project. The design emphasizes relational database integrity, automated business rules and a usable customer/admin interface.

## Project status

**Database foundation established; web application development is next.** Eight MySQL tables, five views, twelve stored procedures and three scheduled events have been created in the local development database according to the project work so far. Approximately 100 fictional historical bookings from 2024–2026 and additional test bookings are used for development.

Basic scenarios have been tested locally according to the developer. The latest export, remaining recovery logic, concurrency, security, website integration and deployment still require verification. This README describes the intended system; it does not imply that the web pages are already implemented.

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

A badminton doubles session costs RM60 and requires four players. Three players have paid RM15 each. Two hours before the session, ArenaOS warns the participants and opens an urgent player search. At 90 minutes before start, if the shortage remains and an acceptable recreational arrangement exists, the system offers each player an additional RM5 charge. If every registered participant consents and the payments succeed, the session is confirmed. If recovery fails, the system cancels and refunds by one hour before the session.

## Technology stack

| Component | Technology |
|---|---|
| Frontend | HTML5, CSS, JavaScript, Bootstrap 5 |
| Backend | Native PHP, PDO |
| Database | MySQL 8.x, InnoDB, utf8mb4 |
| Database management | phpMyAdmin |
| Local server | Laragon / Apache |
| Charts and icons | Chart.js / Lucide |
| Version control | GitHub |
| Development assistant | Codex |

Recommended environment: PHP 8.2 or later on a supported release, PDO MySQL extension, MySQL 8.0.16 or later (prefer a supported 8.x release), Apache, and Asia/Kuala_Lumpur timezone. Verify the actual server version and SQL import compatibility.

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

### 1. Obtain the project

From the GitHub repository, choose **Code → Download ZIP**, extract it, and place the repository contents directly in your Laragon project folder (avoid an extra nested `arenaos-main` directory).

Example current location:

```text
D:\app\laragon\www\arenaos
```

Alternatively, clone the repository and pull future updates using Git. The ZIP workflow is sufficient for local testing; Git is more convenient for ongoing group development.

### 2. Start Laragon

Start Apache and MySQL. Open phpMyAdmin through Laragon or your configured local phpMyAdmin URL. Confirm the database server is MySQL and check its version with `SELECT VERSION();`.

### 3. Prepare the database

**If you already have the current ArenaOS database in phpMyAdmin:** keep it. Do not import the full dump over existing data. Apply only required, reviewed migrations after backing up.

**For a fresh installation:** create an empty database named `arenaos` and import `database/arenaos.sql` using phpMyAdmin. Inspect the dump first for `CREATE DATABASE`, `USE`, `DROP`, `DEFINER` and event activation statements. Use an isolated development database and adjust database names/definers safely where necessary. Leave AutoRecover automation disabled until the recovery tests pass.

Useful verification queries (select the `arenaos` database first):

```sql
SHOW FULL TABLES;
SHOW PROCEDURE STATUS WHERE Db = DATABASE();
SHOW EVENTS;
SELECT COUNT(*) AS total_bookings FROM bookings;
SHOW VARIABLES LIKE 'event_scheduler';
```

Expected baseline: 8 base tables, 5 views, 12 procedures and 3 events, subject to documented future migrations. The exact booking count can exceed 100 after local tests.

### 4. Configure the web application

The planned application will include a PDO configuration example. After it is implemented, copy that example to the ignored local config file and enter your actual connection details. The usual local values are:

| Setting | Example |
|---|---|
| Host | `127.0.0.1` |
| Port | `3306` (verify in Laragon) |
| Database | `arenaos` |
| Username | Local MySQL user (often `root` on Laragon) |
| Password | Your local password (may be empty on a default installation) |
| Character set | `utf8mb4` |
| Time zone | `+08:00` / Asia/Kuala_Lumpur |

Use a restricted application database user for deployment. Never commit actual configuration secrets. Check the repository's actual config example and update these instructions as the application is built.

### 5. Open the application

After `index.php` and the application files are implemented, visit:

- `http://arenaos.test/` (Laragon automatic virtual hosts), or
- `http://localhost/arenaos/` (fallback, depending on your Apache configuration).

If only the SQL export and documentation exist, there is not yet a functioning website to open.

### Demo accounts (local development only)

The historical seed script defined the following example accounts with password `password`. Confirm they exist in your actual imported dataset before using them.

| Role | Email |
|---|---|
| Administrator | `admin@arenaos.test` |
| Customer | `amir@arenaos.test` |
| Customer | `sarah@arenaos.test` |

Never use these demo credentials on a publicly accessible system. Remove or disable seed admin accounts and create secure deployment credentials before going online.

## Planned repository layout

```text
arenaos/
├── AGENTS.md
├── README.md
├── .gitignore
├── database/
│   └── arenaos.sql
├── config/
├── includes/
├── assets/
│   ├── css/
│   ├── js/
│   └── images/
├── admin/
├── customer/
├── index.php
├── login.php
├── register.php
└── logout.php
```

Some directories and PHP files may not exist until development begins. SQL dumps, configuration files, migrations and logs must not be accessible over HTTP; configure and test web server protections, or keep them outside the public document root.

## Development roadmap

- [x] Project concept, business requirements and relational design
- [x] Eight database tables and sample data (reported local completion)
- [x] Five views, twelve procedures and three scheduled events created locally
- [ ] Review latest SQL export and run regression tests
- [ ] Project setup, PDO connection and authentication
- [ ] Public website and customer portal
- [ ] Community participation, cancellation and recovery refinement
- [ ] Administrator CRUD, monitoring and analytics
- [ ] Security, concurrency and end-to-end testing
- [ ] Online deployment and documentation

Known gaps include exact recovery fee rounding, valid alternative game formats, partial guest cancellation, safe rejoining, robust concurrency/idempotency and deployment configuration. Keep the AutoRecover scheduled event disabled until these recovery-related rules have been verified. See [AGENTS.md](AGENTS.md) for the detailed implementation instructions and acceptance tests.

## Deployment

Online hosting is planned after local testing. Choose a PHP/MySQL hosting provider that supports the required database objects, transactions, HTTPS and scheduled execution (MySQL Event Scheduler or a secure PHP CLI cron job). The provider has not yet been selected.

Export an updated sanitized database using phpMyAdmin's Custom SQL export, including routines and events. Use reviewed migrations for existing deployments. Configure production database credentials, restrict access to private files, disable demo credentials, check time zones and validate automation before enabling it. Do not run both the event scheduler and a cron runner for the same task unless their concurrency is intentionally controlled and tested.

## Academic scope

IMS560 group project deliverables: 10–15 minute presentation (10%), final report (15%), and complete working system/source code with database export (35%). Online deployment is an optional enhancement. The project is designed for a single centre, two user roles and simulated transactions; commercial operation is a potential future direction, not a claim of production readiness.
