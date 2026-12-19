# Phase 4 review

Based on phase 3 at `d8ccf2f`. The existing eight tables, 67 migrated columns, five views, 12 procedures and three events remain. See the [upgrade instructions](../../README.md#phase-4-upgrade) before deploying.

## Journey and rule decisions

| Area | Finding | Change and verification path |
|---|---|---|
| Public discovery | Estimated share alone did not explain when a customer could join. | Community cards show the Malaysian joining deadline. Filter by date, earliest start, budget and remaining spots. Final charges come from a fresh quote. |
| Identity | Registration lacked password confirmation. Several invalid forms lost safe inputs. | Confirm passwords, keep non-secret fields on errors and require the current password for account edits. Registration sets the customer role. Login cooldown is per session only. |
| Private booking | A payment button could remain visible after a search changed. | Edit a selection after review to hide stale results. Confirm the exact simulated charge and check the receipt from booking details. Eligibility, availability and money are rechecked in MySQL. |
| Community | A participant who left could still see an upcoming game. A customer API response included another person's name. | The home calendar requires active participation or a private booking. History shows participation separately. Joining checks current catalogue status and capacity. |
| Refunds | A second tab could apply an old spot choice to a new participation. | Review remaining spots and exact refund. The procedure locks the booking, checks the last successful ledger ID and expected amount, then appends linked refunds. A replay of a processed cancellation is a no-op. |
| Recovery | Financial consent needed clearer scope and timing. | Show the current arrangement, fee, deadline and pending account count. Bind acknowledgement to the offer and session. Only the existing two-spot badminton doubles to recreational singles alternative is supported. Declines remain unresolved until the deadline run. |
| Administration | Invalid states could activate a record. Changes could disrupt active bookings. | Validate exact states and active parent sport. Protect ongoing and future reservations when disabling a facility, sport, format or dependent customer. Block sport or format renames during those reservations because recovery eligibility depends on the names. |
| Monitoring | Event starts do not establish success. | Show event zone and up to ten unresolved games within or past the recovery window, independent of dashboard filters. The recovery ratio uses recovered divided by recovered plus failed, excluding unresolved games. |
| Reports | Filtered tables needed matching visual summaries. | Chart all matching rows before pagination. Compare print and CSV with the same filters. Booking demand uses start time, money uses transaction time, utilization uses current hours and scheduled completion cannot prove attendance. |

## Data and operations

The [schema inventory](../../AGENTS.md#4-database-baseline) lists fields and relationships. Browser pages and JSON routes share PHP session checks, PDO access and the same MySQL settlement routines. Scheduler operations are separate from web requests.

```mermaid
erDiagram
    sports ||--o{ facilities : provides
    sports ||--o{ game_formats : defines
    users ||--o{ bookings : initiates
    facilities ||--o{ bookings : hosts
    game_formats o|--o{ bookings : specifies
    bookings ||--o{ participants : includes
    users ||--o{ participants : reserves
    bookings ||--o{ payments : records
    users ||--o{ payments : pays
    payments o|--o{ payments : refunds
    users ||--o{ notifications : receives
    bookings o|--o{ notifications : concerns
```

003 replaces the phase 3 definitions of three routines. Direct SQL clients must append quoted sport, target and minimum to `sp_create_booking` (private uses group size and NULL minimum). Append latest successful payment ID for this customer and booking, then expected refund, to `sp_cancel_booking`. The five join arguments are unchanged. Existing quotes should be renewed. No write is needed to historical bookings.

On a populated isolated copy, MySQL selected range scans on `idx_availability` and `idx_payment_report` for these examples. Check again with local data and date ranges.

```sql
EXPLAIN SELECT booking_id FROM bookings
WHERE facility_id=1 AND status IN ('forming','confirmed','at_risk')
  AND start_datetime<'2027-01-02' AND end_datetime>'2027-01-01';

EXPLAIN SELECT SUM(amount) FROM payments
WHERE payment_status='successful' AND payment_date>='2026-11-01'
  AND payment_date<'2026-11-02';
```

## Verification

Linux Apache 2.4.72 served the project at /arenaos/ with PHP 8.4.29, PDO and isolated MySQL 8.4.13. Test accounts, modified timestamps, temporary payment failure trigger and private configuration stayed outside Git. Each row describes a check executed in this environment. The CLI checks are repeatable subsets. HTTP and Chromium scenarios below describe external test runs.

| Scenario | Observed outcome |
|---|---|
| Installation and structure | Fresh import followed by 001–003 succeeded. Also checked an existing migrated export in a separate schema. The procedure upgrade preserved booking, payment, participation and notification counts. |
| Validation and access | CLI rule checks passed. Tested mismatch, duplicate registration, incorrect login, inactive account, profile phone validation, sign-out, role separation, missing CSRF, media type and oversized JSON. Other customers could not access tested receipts, booking detail or mark another user's notification read. Apache denied tested private paths and directory listing. |
| Booking contention | Two sessions concurrently submitted quotes for one court. One succeeded and one returned 409. Back-to-back availability remained open. The example 17:00–19:00 rental was RM 50. Changed price and changed minimum returned 409. |
| Community and refunds | Two sessions competed for the final spot. One succeeded. Replays, partial refund, full withdrawal, rejoin and stale cancellation checks passed. Successful payments less refunds reconciled to rental on refill. |
| Recovery | Invoked the procedure twice at controlled T−120, T−90 and T−60 stages as applicable. Recruitment and unanimous acceptance each confirmed at RM 25.02. Decline, insufficient spots and an injected payment error resolved to cancelled with zero net. The failed payment rolled back consent. |
| Events | Actual scheduled expiry and completion changed dedicated fixtures to expired and completed. AutoRecover remained disabled. |
| Administration | Added, edited and deactivated test sports and formats. Created, edited and deleted an unused court. Referenced deletion, invalid hours and deactivation with live reservations were rejected. |
| Analytics | Six date presets matched independent SQL booking counts and net totals. Empty custom range checked. All seven report print datasets matched parsed CSV for the tested sport filter. For a custom date range and descending sort, chart totals also matched those exports. |
| Browser | Chromium checked 19 page and role combinations at 320, 375, 768, 1024 and 1440 pixels with no page-level horizontal overflow detected. A separate browser flow completed creation, joining, partial cancellation, linked receipt and report selection. Checked mobile menu and Escape on the facility dialog. |

### Screen evidence

[Mobile home](home-mobile.jpg) · [Mobile booking](booking-mobile.jpg) · [Court comparison](court-review.jpg) · [Admin dashboard](dashboard.jpg)

### Limits and demonstration

Windows Laragon, hosted HTTPS, production database grants, physical devices, assistive technology and print pagination still need environment-specific testing. Review rate limiting at the hosting layer. Administration loads filtered datasets in memory and court discovery checks candidates individually. Test performance again before scaling beyond the single-centre dataset.

For a 10–15 minute demonstration use an isolated install. Start with the mixed-rate quote and private receipt. Use two separate customer sessions to create and fill a game, withdraw one guest and inspect the linked refund. Show the administrator's ledger and export the filtered report. Finish with a prepared two-spot badminton recovery example in a disposable database and compare balances before and after consent. Do not run the recovery procedure against operational data for a demo.
