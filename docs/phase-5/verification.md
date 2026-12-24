# Phase 05 verification record

25 December 2026 · Isolated Linux environment · MySQL 8.4.9 InnoDB · PHP 8.4.28 with native PDO prepares · Chromium, Playwright and axe-core 4.10.3. All charges and refunds were simulated. Only disposable databases were used. The application and tests were reviewed together at the integrated release revision.

## Results by journey

| Workflow | What was checked | Result |
|---|---|---|
| 01 Private booking | Keyboard slot selection, no group size field, court comparison, exclusive payment and receipt. Mixed-rate rental, overlap rejection and concurrent attempts on the same court. | Passed |
| 02 Create a game | Badminton host with a flexible limit, fixed four-spot tennis doubles, physical capacity and a court restricted to private use. | Passed |
| 03 Join a game | Sport and date filters, guest registration, multiple spots, full game, duplicate join rejection and a race for the last places. | Passed |
| 04 Authentication | Autofill labels, password visibility, mismatched confirmation, duplicate registration, return to checkout, invalid and valid login. | Passed |
| 05 Checkout | Price and terms, interrupted payment rolled back by a test trigger, retry, payment replay, receipt ownership, expired quote and changed price. | Passed |
| 06 Game decision | Below, exactly at and above minimum, full games, original payer refunds, deadline, pending transfer hold, failed transfer retry, completion and repeat worker runs. | Passed |
| 07 My Bookings | Upcoming and cancelled records, paid spots, confirmation, personal cost and linked receipts. | Passed |
| 08 Cancellation | Private refund, partial withdrawal, stale review, host leaving with another payer still enrolled, rejoining, cancellation cutoff, post-confirmation refusal and replay. | Passed |
| 09 Notifications | Unread count, mark read in the interface and API, follow booking link, CSRF rejection. | Passed |
| 10 Account | Profile update, password change, sign out, rejection of previous password and login with replacement. | Passed |

The RM 120 futsal examples returned RM 4 per spot at 15 players and RM 6 at 20 players. The RM 20 three-spot game retained RM 6.67 and RM 13.33 for the two payers. Failed and uncertain transactions never counted as successful refunds.

## Technical results

- All 59 versioned PHP files and the isolated local configuration passed syntax checks. JavaScript passed Node syntax validation. All 14 CLI rule checks passed. The 10 integrity queries found zero exceptions after the browser run.
- The clean repository snapshot and a private copy of the supplied local export both accepted migration 004. The latter retained its three accounts. No account data or database configuration was added to the repository. The migration rejected reapplication and missing prerequisites. A separate dump and restore with a synthetic open game blocked the migration while preserving the old procedure. Once the fixture was closed the upgrade preserved its ID and row.
- The MySQL event scheduler executed all three active events at +08:00. A deliberately overdue, underfilled fixture was cancelled with zero net payment. The retired event did not run. The CLI fallback refused to run alongside enabled events and completed twice once they were disabled.
- The API rejected unauthenticated, wrong-role and missing-CSRF requests. Tests covered booking, game joining, cancellations, format limits, notifications and payments replayed with the same quote.
- Five browser-test reservations and fourteen transaction rows reconciled to RM 45 net. All seven admin reports and CSV downloads, an empty reporting period, overview totals, facility mode edits and conflict rejection passed. The administrator created and deactivated a test sport, verified Danger Zone access, deleted only that unused fixture and locked the area again.
- Apache 2.4 probes used a harmless copy of the access rules under `/arenaos/`. Configuration, includes, tests, SQL, CLI files, hidden paths and Markdown returned 403. A CSS file returned 200, and the asset directory did not list its contents. Browser tests ran separately on a loopback PHP server.
- Reviewed layout, hierarchy, pricing, focus, native controls, error feedback and action labels against the [design standards](design.md). The browser suite checked 23 customer page states at 320 × 820 and 1366 × 820. No horizontal overflow, uncaught page errors or violations of the selected automated WCAG A/AA rules were reported. Tested keyboard skip navigation, keyboard radio selection, mobile menu and offline feedback. Screenshots were inspected for representative mobile and desktop layouts. Automated scans do not establish full WCAG conformance.

## Reproduce on disposable test databases only

Run from the project root. Use the December seed courts and a clean, isolated MySQL 8.4 server with the event scheduler stopped during fixture tests. Import the snapshot followed by 004 separately into each empty schema. Never point the scripts at real accounts or a shared instance. Do not run Python with assertions disabled.

1. Create a disposable schema named `arenaos_test` for the ledger suite. Set `MYSQL_USER` and configure the MySQL client privately. Run `python3 tests/phase05/ledger.py`. It uses independent MySQL connections and advances only the session clock for deadlines.
2. Use another fresh database with no users for the browser suite. Point the web and CLI configurations at that same database. Use a test-only owner able to create and drop a temporary failure trigger. Keep this authority away from the deployed app. The test creates fixture accounts, transactions and a temporary sport.
3. Install Python Playwright and Chromium for testing. Set `ARENA_TEST_URL` to the local app root, for example `http://127.0.0.1:8090`. Set `ARENA_TEST_AXE` to a local copy of axe-core 4.10.3 for accessibility checks. Optional `ARENA_TEST_SHOTS` selects a private existing screenshot directory. Run `python3 tests/phase05/browser.py`. Generate fresh disposable databases for a repeat run.
4. Run `php bin/check-rules.php`, `php bin/check-integrity.php`, `node --check assets/js/arena.js` and `php -l` on every PHP file. Rehearse the [worker and recovery procedures](README.md) on an isolated restore. Never register a live payment gateway for these tests.

## Open acceptance checks

No representative users or physical assistive devices were available. No test was performed on the owner's Windows/Laragon installation or a live host. Human usability, screen reader and device checks remain open.

Recruit first-time users with low digital literacy. Give each person a phone and a fresh test account or registration option. Ask them to reserve a private court, start a shared game for two guests plus themselves and join someone else's game. Avoid naming the button to select. Before payment ask them to explain the amount due now, the minimum, the decision time and the refund outcome. Record completion without help, incorrect selections, assistance, price comprehension and where they hesitated for each task. Repeat with keyboard-only navigation and a screen reader, checking name, role, state, error association and announcement of changes. Use anonymous observations. Do not record passwords or contact details.

| Task | Participants | Completed independently | Errors and assistance | Price understood |
|---|---|---|---|---|
| Private court | 0 | Untested | Unobserved | Untested |
| Create a game | 0 | Untested | Unobserved | Untested |
| Join a game | 0 | Untested | Unobserved | Untested |
