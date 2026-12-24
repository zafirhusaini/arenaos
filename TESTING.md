# ArenaOS verification

## Phase 05 verification

Use the [current test record and reproduction steps](docs/phase-5/verification.md). The sections below record earlier versions. Their recovery, event and database instructions apply only to those revisions.

## Phase 4 verification

See the [phase 4 test matrix, upgrade notes and screenshots](docs/phase-4/README.md). Run `php bin/check-rules.php` without a database and `php bin/check-integrity.php` against a configured MySQL instance. Older results below describe earlier versions.

## Phase 2 verification

Executed on Linux with Apache 2.4.71, PHP 8.4/PDO, isolated MySQL 8.4 databases and Chromium. Apache served a normal web directory containing an `arenaos/` subfolder with project overrides enabled.

| Check | Observed result |
|---|---|
| PHP syntax and assets | All 45 tracked or proposed PHP files linted. CSS, JavaScript, hero image and Chart.js returned HTTP 200 under the project prefix. Another installation prefix also generated correct asset URLs. |
| Apache private paths | Requests for SQL, migrations, real config, internal PHP, CLI code, logs, Git metadata and an asset directory listing were denied or returned 404. |
| Public and portal navigation | Homepage, discovery, registration/login, role redirects, sign-out, customer pages and all admin routes loaded. Unauthorized cross-role and cross-customer requests failed. |
| Browser | Checked 1440, 820 and 390 pixel widths, mobile navigation, Lucide rendering, admin charts, notification fetch and sport-dependent facility fetch. |
| Transactions | Private booking, community creation and joining, duplicate confirmation, partial/full cancellation and rejoining passed via HTTP. MySQL tests covered contention for a court and the last spot, changed quotes, recovery warnings, offers, decline, deadline and refund idempotency. |
| API | Public listings and both quote types returned JSON. Authenticated booking/join POST and replay returned the same booking ID. Anonymous requests, incorrect roles, missing CSRF, invalid availability and unsupported methods were rejected. |
| BI | All six date presets returned nine chart series. All seven CSV reports matched the corresponding HTML rows for a custom range and sport filter. |
| Database baseline | A separate clean test database imported the existing export and migrations. Phase 2 does not change any SQL objects. |

On your Windows installation, confirm that `http://localhost/arenaos/` serves the homepage and a private path such as `/arenaos/includes/layout.php` returns 403. Test print preview / Save as PDF with the browser and paper size used for the assignment. Production hosting and scheduled AutoRecover execution are unverified.

## Original implementation checks

Tests used an isolated MySQL 8.4 container, PHP 8.4 with PDO MySQL, and headless Chromium. The original export and the user's Laragon database were preserved.

| Check | Result |
|---|---|
| Import baseline and apply migrations 001 and 002 | Passed. The baseline contained 105 bookings, 12 procedures and 3 events. The migrated recovery event remained disabled. |
| PHP syntax | Passed for the front controller, configuration example, all application modules and CLI commands. |
| Public routing and account access | Passed for catalogue, discovery, login, registration, anonymous redirect, role separation, and rejection of an invalid CSRF token. |
| Customer booking flow | Passed for a mixed-rate RM50 court booking, duplicate quote submission, community creation, joining to capacity, partial cancellation, full withdrawal, and rejoining. |
| Database concurrency | Passed. Two independent MySQL connections competed for the same court interval and for one remaining player spot. In each case one write succeeded and one was rejected. |
| Payment integrity | Passed for stale-quote rejection, exact community funding, refund reconciliation after recovery failure, and repeated recovery processing without a second refund. |
| Recovery routine | Passed using controlled fixture times for player search, early-response rejection, badminton singles offer, unanimous acceptance, exact odd-cent allocation, decline, the final deadline, and an unsupported three-player arrangement. The recovery event was disabled throughout. |
| Scheduled completion and expiry | Passed. The two enabled events ran in +08:00, expired a due hold and completed an elapsed reservation with one notification. The CLI runner rejected enabled events and completed a follow-up run after both were disabled. Global scheduling was switched off on the test instance after verification. |
| Administrator routes | Passed for login, each administrator page, report CSV, sport creation, and rejection of customer access to the administrator portal. |
| Protected HTTP paths | PHP development server returned 404 for the SQL export, real config path and Git config with the original public document root. Phase 2 Apache results appear above. |
| Responsive browser smoke check | Passed at 1440px, 820px and 390px. Verified public page render, Lucide icon replacement, no horizontal document overflow, and mobile menu opening. Also verified administrator login and Chart.js rendering, with no dashboard overflow at mobile width. |

## Recheck after a Laragon installation

- Use a fresh demo database or a verified copy of the existing database. Start with the README walkthrough.
- Run `php -l` against PHP files in `src`, `public`, `config`, and `bin`.
- Check that the application uses non-root credentials, preserves prior data, and returns no private file contents through any Apache hostname or alias.
- For concurrent checks, send two suitably priced requests from separate MySQL connections for the same court interval or last community spot. Check both resulting statuses, spot count, and the number of successful charges.
- Inspect a cancelled booking in `vw_payment_summary` and confirm successful refunds link to the original transactions and remaining net equals zero.
- Use disposable, time-shifted fixtures for recovery testing. Avoid moving dates on historical or live bookings.

## Scope and limitations

- Recovery offers are implemented for two paid spots in badminton doubles, converted to recreational singles as documented in the project rules. Other shortened arrangements need explicit approval. The deadline worker cancels and refunds when no valid arrangement is accepted.
- Recovery was exercised directly. Automated production recovery remains disabled. Hosting-specific restricted grants and scheduling configuration require verification in the target environment.
- The simulator records success synchronously. Failures can arise from rejected input or a transaction error. Separate declined-card simulation, a pending-payment checkout, and a real gateway are outside the current implementation.
- User accounts receive in-app notifications. The web app has no external delivery service. Historical reporting inherits the limitations of the seed data and current operating schedules. Booked utilization is an estimate, and there is no attendance or immutable historical recovery-entry log.
- Browser checks cover representative public pages and breakpoints. Windows Laragon and future hosting providers require local verification.

## Phase 3 verification

On an isolated Apache, PHP and MySQL installation under `/arenaos/`, Chromium exercised customer and administrator sign-in, cross-role denials, account settings, carousel image loading, automatic rotation and manual controls, facility creation, editing, deactivation and deletion, conditional custom dates, print output and mobile overflow checks. HTTP tests exercised registration, booking, cancellation, joining, simulated payments/refunds, CSRF denial and duplicate quote submission. All seven period presets returned nine API chart series. All seven filtered CSV reports matched their complete print tables. Direct requests to private files were denied. Scheduled AutoRecover execution and Windows Laragon were outside this test run.

Follow-up Chromium checks covered administrator account settings, rejection of an incorrect current password, saving with the correct password, the customer role boundary, and returning to the dashboard from the header logo. Sport and game format tests exercised creation, editing, deactivation, filtered lookup and reactivation. On the isolated fixture, all 129 booking report rows appeared in identical numeric rental order in print and CSV, in both directions.
