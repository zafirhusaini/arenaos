# Phase 06 isolated integration tests

Use a fresh disposable local MySQL database named arenaos_qa, never the existing arenaos database. Back up first. Do not use a production server. Check the SQL files for schema selection before importing; ensure the selected database is arenaos_qa throughout. Import database/arenaos.sql then database/migrations/004_shared_games.sql once into the empty QA database. Do not replay 001–003. Use a dedicated QA-only account with permissions confined to arenaos_qa, including routine execution and event metadata visibility. Use a QA-only owner for importing routines/events; verify definers and routine bodies do not reference another schema.

Disable the four QA events (not the live events) before running fixtures:
```sql
ALTER EVENT arenaos_qa.evt_auto_recover DISABLE;
ALTER EVENT arenaos_qa.evt_complete_bookings DISABLE;
ALTER EVENT arenaos_qa.evt_expire_bookings DISABLE;
ALTER EVENT arenaos_qa.evt_settle_games DISABLE;
```
Do not change the global scheduler or live configuration. No external worker may target QA.

Copy config/app.example.php to a private file outside the repository and document root, e.g. D:/arenaos-qa-config.php. Set database to arenaos_qa, host to 127.0.0.1 and the QA-only credentials. Do not modify config/app.php.

In Laragon CMD:
```bat
set "ARENAOS_CLI_CONFIG=D:\arenaos-qa-config.php"
php -l bin/check-integration.php
php bin/check-integration.php --isolated
echo %ERRORLEVEL%
set "ARENAOS_CLI_CONFIG="
```

Exit 0 all scenarios pass, 1 scenario failure, 2 setup blocked. Fixtures are retained; repeat only with a newly prepared empty QA database. Never delete or reset the existing arenaos database. The suite exercises PHP quote generation and actual SQL routines, not HTTP or browser checkout. It checks private payment, retry, sequential overlap, four-day community creation, joining and sequential capacity, and connection timezone. A four-day community failure is expected on the unmodified migration 004 because the SQL limit is three days while PHP allows seven. Record it as a defect, not an expected pass. Settlement, cancellation, concurrent requests, authorization, browser, reports and independent full ledger reconciliation remain separate tests. No runtime execution by the author.
