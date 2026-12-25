# Phase 05 deployment

Deploy the complete release together. Never deploy a partial sequence of workflow commits. The PHP entry points, MySQL objects, REST API and scheduler must agree. A GitHub update does not migrate Laragon.

## Before the switch

1. Keep customer traffic, administrative writes and private cron jobs paused. Record current scheduler state, schema version and the running code revision. Disable the application events during maintenance. Avoid changing global scheduler settings on a shared server.
2. Make an access-controlled backup including tables, views, routines, triggers, event definitions and the private configuration. Keep it outside the repository and document root. For example, run this as the database owner in a private directory and supply the password at the prompt.

   ```sh
   mysqldump -u OWNER -p --single-transaction --routines --events --triggers --no-tablespaces --result-file=arenaos-before-05.sql arenaos
   ```

3. Rehearse the restore and upgrade on a **separate private instance with its scheduler stopped**. Compare schema, constraints, routine signatures, definers, counts and payment totals to the original. The supplied December snapshot already has facility modes and booking settlement columns. Do not replay 001–003. Review custom format names and check for conflicts with Standard, 3v3 or 5v5. Inspect open legacy games.

   ```sql
   SELECT booking_id, status, start_datetime FROM bookings
   WHERE booking_type='community' AND status IN ('pending_payment','forming','at_risk','confirmed');
   SELECT s.sport_name,g.format_name,g.min_players,g.target_players
   FROM sports s JOIN game_formats g USING(sport_id) ORDER BY g.format_id;
   ```

4. Finish existing community games under their original terms before switching. Migration 004 rejects open legacy games, missing prerequisite fields and reapplication. Keep historical recovery rows for reporting. Earlier schemas need a separately reviewed upgrade to the December baseline. Never import the clean snapshot over live data.

## Install and verify

- **New database** — import `database/arenaos.sql` into the empty database, then import `database/migrations/004_shared_games.sql` once.
- **Matching December database** — import only `004_shared_games.sql`. Use the MySQL client without `--force` or phpMyAdmin with stop-on-error. Use an owner with view, event, routine and schema privileges. MySQL DDL can commit independently. Stop on any error.
- The migration preserves all IDs, historical payments and the eight entity tables. It standardizes the supplied futsal and basketball labels without changing physical capacity. Community minimum and limit, full rental and per-spot charge are frozen on the booking. The old extra-charge procedures are retired and the old event is disabled with an empty body. The old five-argument court recommendation now covers exclusive rentals. Shared selection uses the mode and format checks in the offer query and the locked creation procedure.
- Install the complete PHP release with the private configuration. Use separate restricted application and scheduler credentials. Grant execution only on required public routines. Do not grant the web user direct writes to booking or financial records or access to internal payment, refund or settlement routines.
- Run `php bin/check-rules.php` and `php bin/check-integrity.php`. Verify event status and zone, first and last IDs, counts, original-payment links and net totals. Smoke-test customer login, mobile Play, reports, checkout and refund on the private restore. Invalidate old sessions and clear any PHP opcode cache at cutover.
- Verify Apache protections, HTTPS and cookies on the actual host. Reopen only after the application and chosen worker pass verification.

## One scheduler

Run every minute in Malaysia time. Use +08:00 when altering event definitions. Migration 004 schedules the new game event and normalizes existing schedules. Check status before opening traffic.

```sql
SELECT @@event_scheduler;
SELECT event_name, status, time_zone, last_executed
FROM information_schema.events WHERE event_schema=DATABASE();
SELECT * FROM vw_pending_settlements WHERE settlement_deadline<=NOW();
```

**MySQL events** — use a server with the scheduler running. Enable only `evt_expire_bookings`, `evt_complete_bookings` and `evt_settle_games`. Keep `evt_auto_recover` disabled. Disable external cron. A recorded start alone does not prove successful processing.

**CLI alternative** — disable the three active events and keep the retired one disabled. Schedule `php bin/run-scheduler.php` every minute with a private CLI account able to see the events and execute the worker procedures. The runner checks the three active definitions and takes an advisory lock. Monitor nonzero exits and overdue games. Verify both approaches on a restore before changing scheduling methods.

## Customer and payment rules

- Private reservations charge the full rental. The legacy required count stores one exclusive reservation, never an attendance estimate. Eligibility and overlap checks run again under a court lock.
- Hosts reserve one or more spots including themselves. On a court larger than the minimum, the limit is minimum plus one through the lesser of format maximum and physical capacity. An exact-minimum court allows a fixed game with all spots required. Smaller courts are excluded. Slot and capacity constraints are rechecked on payment. Available times use whole-hour starts and durations of one, two or three hours, within facility opening hours.
- More than two hours before play, a private owner can cancel the court. A host or participant may withdraw only their own spots. A last withdrawal closes the game. Otherwise remaining participants stay enrolled and the released spots reopen. No withdrawals at or after the cutoff or after final pricing. A late joiner sees that cancellation is closed.
- Registration closes 90 minutes before play. A full game stops accepting joins and waits. Upfront cost per spot is rental divided by the minimum, rounded up to one sen. Below minimum the worker cancels, refunds eligible payments and releases the court. Otherwise divide rental in integer sen by paid spots and distribute any extra sen in participant ID order, one per spot until exhausted. Each payer receives the difference against the original successful charge. Exact payer totals are authoritative. The displayed average may differ by a sen.
- The worker locks each booking and checks funded active spots, pending transfers and net balances. A failed game transaction rolls back independently. A pending transfer blocks retry until reconciled. Inspect the original charge, all linked successful refunds, references and payer before resolving an uncertain status. Never assume a pending payment succeeded or issue a second transfer. Once the outcome is verified, rerun the worker for failed games or request a fresh cancellation preview. Review failed rows as history. All payments here are simulated.

## Recovery

For failed DDL or failed pre-opening checks, keep writers and workers stopped. Restore the verified full backup to a separate database and reconnect the previous PHP revision and configuration. Compare balances, counts, original charge links and event states before resuming the original worker. After new writes have been accepted, preserve the current database and reconcile those transactions before any rollback. Do not blindly restore over new payments, reset IDs or disable foreign keys.
