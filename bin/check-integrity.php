<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__.'/../includes/bootstrap.php';

// Read-only checks. No calls to settlement routines or scheduled operations.
$checks = [
    'Invalid intervals or excess capacity' =>
        'SELECT COUNT(*) FROM bookings b JOIN facilities f USING(facility_id)
         WHERE b.start_datetime>=b.end_datetime OR DATE(b.start_datetime)<>DATE(b.end_datetime)
            OR b.player_count<1 OR b.player_count>f.max_capacity',
    'Overlapping reservations' =>
        "SELECT COUNT(*) FROM bookings a JOIN bookings b
         ON a.facility_id=b.facility_id AND a.booking_id<b.booking_id
         AND a.start_datetime<b.end_datetime AND b.start_datetime<a.end_datetime
         WHERE (a.status IN ('forming','at_risk','confirmed','completed') OR
               (a.status='pending_payment' AND a.payment_expiry_at>NOW()))
           AND (b.status IN ('forming','at_risk','confirmed','completed') OR
               (b.status='pending_payment' AND b.payment_expiry_at>NOW()))",
    'Pending payments needing review' =>
        "SELECT COUNT(*) FROM payments WHERE payment_status='pending'",
    'Overdue game decisions' =>
        "SELECT COUNT(*) FROM vw_pending_settlements WHERE settlement_deadline<NOW()-INTERVAL 2 MINUTE",
    'Overfilled games' =>
        'SELECT COUNT(*) FROM vw_community_sessions WHERE remaining_spots<0',
    'Invalid active contributions' =>
        "SELECT COUNT(*) FROM participants p JOIN bookings b USING(booking_id)
         WHERE p.status='active' AND (b.booking_type<>'community' OR p.player_count<1
            OR p.participant_fee<=0 OR p.participant_fee + IF(p.recovery_decision='accepted',p.recovery_fee,0)
              <> (SELECT COALESCE(SUM(IF(transaction_type='refund',-amount,amount)),0)
                  FROM payments m WHERE m.user_id=p.user_id AND m.booking_id=p.booking_id
                    AND m.payment_status='successful'))",
    'Unexpected settled balances' =>
        "SELECT COUNT(*) FROM vw_payment_summary
         WHERE (booking_status IN ('confirmed','completed') AND net_payment<>total_amount)
            OR (booking_status IN ('cancelled','expired') AND net_payment<>0)",
    'Unmatched successful refunds' =>
        "SELECT COUNT(*) FROM payments r LEFT JOIN payments p ON p.payment_id=r.original_payment_id
         WHERE r.transaction_type='refund' AND r.payment_status='successful'
           AND (p.payment_id IS NULL OR p.transaction_type='refund' OR p.payment_status<>'successful'
                OR p.user_id<>r.user_id OR p.booking_id<>r.booking_id)",
    'Over-refunded charges' =>
        "SELECT COUNT(*) FROM payments p WHERE p.amount < (
            SELECT COALESCE(SUM(r.amount),0) FROM payments r
            WHERE r.original_payment_id=p.payment_id AND r.transaction_type='refund'
              AND r.payment_status='successful')",
    'Unresolved community games past start' =>
        "SELECT COUNT(*) FROM bookings WHERE booking_type='community'
         AND status IN ('forming','at_risk') AND start_datetime<=NOW()",
];
try {
    db()->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
    db()->beginTransaction();
    $failed=false;
    foreach ($checks as $label=>$sql) {
        $count=(int)db()->query($sql)->fetchColumn();
        printf("%s %s (%d)\n", $count?'REVIEW':'OK', $label, $count);
        $failed=$failed || $count>0;
    }
    db()->commit();
    $signatures=rows("SELECT SPECIFIC_NAME AS routine_name, COUNT(*) AS parameters_count
        FROM information_schema.PARAMETERS WHERE SPECIFIC_SCHEMA=DATABASE()
        AND SPECIFIC_NAME IN ('sp_create_booking','sp_join_session','sp_cancel_booking','sp_settle_game','sp_return_share')
        GROUP BY SPECIFIC_NAME");
    $actual=array_column($signatures,'parameters_count','routine_name');
    foreach (['sp_create_booking'=>13,'sp_join_session'=>5,'sp_cancel_booking'=>6,'sp_settle_game'=>1,'sp_return_share'=>3] as $name=>$required) {
        if ((int)($actual[$name]??0)!==$required) {
            echo "REVIEW $name signature or visibility\n";
            $failed=true;
        }
    }
    $events=rows("SELECT EVENT_NAME, STATUS, TIME_ZONE FROM information_schema.EVENTS
        WHERE EVENT_SCHEMA=DATABASE() AND EVENT_NAME IN ('evt_auto_recover','evt_complete_bookings','evt_expire_bookings','evt_settle_games')");
    if (count($events)!==4) {
        echo "REVIEW missing or inaccessible events\n";
        $failed=true;
    }
    foreach ($events as $event) {
        echo implode(' ', $event)."\n";
        if ($event['TIME_ZONE']!=='+08:00' ||
            ($event['STATUS']!==($event['EVENT_NAME']==='evt_auto_recover'?'DISABLED':'ENABLED') && !($event['EVENT_NAME']!=='evt_auto_recover' && $event['STATUS']==='DISABLED'))) $failed=true;
    }
    $active=array_filter($events,static fn($e)=>$e['EVENT_NAME']!=='evt_auto_recover');
    $enabled=count(array_filter($active,static fn($e)=>$e['STATUS']==='ENABLED'));
    if ($enabled!==0 && $enabled!==3) { echo "REVIEW mixed scheduler event configuration\n"; $failed=true; }
    if ($enabled===3 && strtoupper((string)db()->query('SELECT @@global.event_scheduler')->fetchColumn())!=='ON') {
        echo "REVIEW MySQL event scheduler is not ON\n"; $failed=true;
    }
    if ($enabled===0) echo "REVIEW external CLI scheduler execution separately\n";
    exit($failed?1:0);
} catch (Throwable $ex) {
    fwrite(STDERR,"Check failed. Verify database access, migrations and object visibility.\n");
    exit(2);
}
