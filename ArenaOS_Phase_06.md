# ArenaOS Phase 06 — System testing and release validation

Status: IN PROGRESS — release not approved. Audit-first; no application or database changes in this phase without approval.

## Baseline and safety
Record git rev-parse HEAD, PHP/MySQL versions, schema/migration 004 status, MYT connection and event zones, and test environment. Follow README and docs/phase-5/README.md for installation. Use a disposable private instance, synthetic accounts and data, and an isolated scheduler. Back up and rehearse restoration before any write tests. Never import the fresh snapshot over existing data or replay migrations 001–003 on the December snapshot. Do not invoke settlement on production for testing. Preserve eight entities and simulated payments.

## Initial source findings (2026-12-25)
- P06-01 High, confirmed source mismatch: bin/check-rules.php expects a community booking four days ahead to be rejected, while includes/booking.php permits up to seven days. The fixture also lacks a format; a rejection for a different reason does not prove the advance-window rule. Replace with isolated boundary tests in Phase 07.
- P06-02 High, review required: bin/check-integrity.php compares active participant fees plus legacy recovery fees to net ledger contributions. Validate its semantics against migration 004 shared-price settlement and historical records; do not interpret results as definitive until reconciled.
- P06-03 Medium, confirmed documentation drift: AGENTS.md describes legacy recovery; README and Phase 05 guide supersede it. Reconcile documentation with approved shared-price rules.
- P06-04 High, release gate: verify current report KPI/chart/CSV/print agreement against independent SQL totals, including refunds, empty periods and date boundaries. Not a confirmed runtime defect.
- P06-05 High, release gate: concurrency, scheduler and authorization tests not yet executed.
- P06-06 Medium, release gate: verify responsive layouts, keyboard focus, pagination and print output in a browser.

## Test register
All cases below NOT RUN. Record actual result, evidence path, environment, tester, date, defect ID and retest status. Never mark source inspection as a runtime pass.

| ID | Scenario | Expected |
|---|---|---|
| ENV-01 | Fresh install on isolated MySQL | Eight tables, views/routines/events installed, app opens |
| ENV-02 | Backup and restore | Counts, IDs, ledger and routines preserved |
| ENV-03 | PHP lint and JS syntax | No syntax errors |
| DB-01 | Integrity checker and independent queries | No unexplained overlaps, invalid contributions or refund links |
| DB-02 | MYT and midnight boundaries | PHP, SQL, scheduler and reports agree |
| AUTH-01 | Register, login, logout, invalid credentials | Valid access only, safe errors |
| AUTH-02 | Customer attempts admin routes and other user's receipt | Denied |
| AUTH-03 | CSRF, XSS, SQL injection, session rotation | Rejected or safely escaped |
| AUTH-04 | Personal, email and password updates | Correct reauthentication and policy |
| BK-01 | Private booking at 15-minute/14-day limits | Valid hourly slots only |
| BK-02 | Community creation at 3-hour/7-day limits | Correct acceptance/rejection |
| BK-03 | Hourly start and 1/2/3-hour durations | Invalid intervals rejected |
| BK-04 | Concurrent overlapping reservations | At most one conflicting reservation succeeds |
| BK-05 | Guest quote, login continuation, expired quote | Correct owner and expiry |
| CM-01 | Fixed-size and variable-size games | Capacity and minimum respected |
| CM-02 | Concurrent join of last spots | No overfill |
| CM-03 | Join cutoff 90 minutes | Late joins rejected |
| CM-04 | Minimum met at settlement | Correct confirmation and net rental |
| CM-05 | Above minimum | Correct proportional refunds and cent rounding |
| CM-06 | Below minimum | Cancellation, refund and released availability |
| CM-07 | Repeat scheduler run | No duplicate settlement/refunds/notifications |
| PAY-01 | Repeated payment submission | No duplicate successful payment |
| PAY-02 | Cancellation before/at cutoff | Approved rules enforced |
| PAY-03 | Original payment and refund relationships | Same user/booking, no excess refund |
| PAY-04 | Booking ledger reconciliation | Settled net matches rental; cancelled net zero where applicable |
| ADM-01 | All CRUD and protected dependencies | Valid changes only |
| ADM-02 | Danger Zone reauth and deletion | Protected records cannot be deleted |
| ADM-03 | Search, filters, sorting, pagination | Correct results, 20 per page, position preserved |
| ADM-04 | Overview periods and operational lists | Accurate KPIs, 8 per list, 24h monitor, current active accounts |
| REP-01 | All seven report types and filters | Independent totals match |
| REP-02 | CSV and print beyond first page | Complete matching dataset, MYT, no controls |
| REP-03 | Empty, negative net and boundary periods | Honest labels and charts |
| UX-01 | 320/390/768/1366/1920px and 200% zoom | Usable layout, no inaccessible controls |
| UX-02 | Keyboard, focus, contrast, screen reader | Accessible navigation and errors |
| PERF-01 | 100 synthetic users, 1000 bookings | Record p50/p95, errors, query plans; no integrity loss |
| PERF-02 | 5/10/20 simultaneous requests | Record latency and conflicts; no duplicate payments |
| UAT-01 | 5–10 unfamiliar users complete tasks | Record completion, errors, feedback and consent |

## Execution
From Laragon terminal in repository root, on the isolated test configuration:
```powershell
git rev-parse HEAD
php -v
mysql --version
Get-ChildItem -Recurse -Filter *.php | ForEach-Object { php -l $_.FullName; if ($LASTEXITCODE -ne 0) { throw "Lint failed" } }
php bin/check-rules.php
php bin/check-integrity.php
```
Use PowerShell for the lint command. Capture exit codes and redacted output. Existing checks require review as above. For scheduler tests use controlled fixtures and the documented Phase 05 mechanism on the isolated instance only.

## Release gate
Zero unresolved critical/high defects; all critical workflows pass; medium/low findings explicitly accepted; independent ledger reconciliation; backup restore, clean install, security, browser and UAT evidence. Academic release may use simulated payments; commercial payment readiness is not established. Phase 07 fixes approved defects and reruns affected tests. Phase 08 validates target hosting and approves release.

## Evidence status
Initial source inspection only: AGENTS.md, README.md, docs/phase-5/README.md, includes/booking.php, includes/admin.php, includes/reports.php, bin/check-rules.php, bin/check-integrity.php. No local database, browser, CLI, concurrency or UAT execution in this review. Full SQL routine and repository audit remains pending.
