# ArenaOS verification

## Executed in the development environment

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
| Protected HTTP paths | PHP development server returned 404 for the SQL export, real config path and Git config with the public document root. Apache/Laragon requires the same document-root configuration and local verification. |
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
- Browser checks cover representative public pages and breakpoints. Windows Apache/Laragon and a future hosting provider were not available in the development environment.
