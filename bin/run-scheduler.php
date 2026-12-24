<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__.'/../includes/bootstrap.php';

try {
    $events=rows("SELECT STATUS FROM information_schema.EVENTS WHERE EVENT_SCHEMA=DATABASE()
        AND EVENT_NAME IN ('evt_complete_bookings','evt_expire_bookings','evt_settle_games')");
    if (count($events)!==3 || in_array('ENABLED',array_column($events,'STATUS'),true)) {
        throw new RuntimeException('All three database events must be visible and disabled.');
    }
    if ((int)row("SELECT GET_LOCK(CONCAT(DATABASE(),':arenaos_scheduler'),0) AS acquired")['acquired']!==1) exit;
    try {
        callRoutine('sp_expire_bookings',[]);
        callRoutine('sp_complete_bookings',[]);
        callRoutine('sp_settle_due',[]);
    } finally {
        row("SELECT RELEASE_LOCK(CONCAT(DATABASE(),':arenaos_scheduler'))");
    }
    fwrite(STDOUT,date(DATE_ATOM)." expiry, completion and game pricing finished\n");
} catch (Throwable $ex) {
    fwrite(STDERR,"Scheduler run failed. Verify event configuration, connection and routine permissions.\n");
    exit(1);
}
