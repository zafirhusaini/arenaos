<?php
declare(strict_types=1);
// Destructive fixtures are retained for inspection; run only on a fresh disposable QA database.
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
$path=getenv('ARENAOS_CLI_CONFIG');
if (!$path || !is_file($path) || !in_array('--isolated', $argv,true)) {
    fwrite(STDERR,"Use an explicit QA config and --isolated. See docs/phase-6/integration.md.\n"); exit(2);
}
require __DIR__.'/../includes/bootstrap.php';
require __DIR__.'/../includes/booking.php';
$fail=0;
function verify(bool $ok,string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function scenario(string $id, callable $test): void {
    global $fail;
    try { $test(); echo "PASS $id\n"; }
    catch (Throwable $e) { $fail++; echo "FAIL $id: ".$e->getMessage()."\n"; }
}
function rejected(callable $test,string $message): void {
    try { $test(); } catch (PDOException $e) {
        verify($e->getCode()==='45000' && str_contains($e->getMessage(),$message),'Unexpected rejection: '.$e->getMessage()); return;
    }
    throw new RuntimeException('Expected rejection: '.$message);
}
function sen(mixed $v): int { return (int)round((float)$v*100); }
function ledger(int $id): array {
    return row("SELECT COUNT(*) AS n,COALESCE(SUM(IF(transaction_type='refund',-amount,amount)),0) AS net FROM payments WHERE booking_id=? AND payment_status='successful'",[$id]);
}
function requestKey(): string { return 'QA-'.bin2hex(random_bytes(16)); }
try {
    verify(($config['database']??'')==='arenaos_qa','QA database must be named arenaos_qa');
    verify(in_array($config['host']??'', ['localhost','127.0.0.1'],true),'Local QA server only');
    verify(row('SELECT DATABASE() AS db')['db']==='arenaos_qa','Wrong connected database');
    verify((int)row("SELECT COUNT(*) AS n FROM information_schema.events WHERE event_schema=DATABASE() AND status<>'DISABLED'")['n']===0,'Disable all QA events first');
    verify((int)row("SELECT COUNT(*) AS n FROM information_schema.events WHERE event_schema=DATABASE()")['n']===4,'Expected four QA events');
    verify((int)row("SELECT COUNT(*) AS n FROM information_schema.table_constraints WHERE constraint_schema=DATABASE() AND constraint_name='chk_shared_terms'")['n']===1,'Migration 004 required');
    foreach (['users','bookings','participants','payments','notifications'] as $table) {
        verify((int)row("SELECT COUNT(*) AS n FROM $table")['n']===0,"QA table $table must be empty; use a fresh database");
    }
    verify((int)row("SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE'")['n']===8,'Expected eight entities');
    $court=row("SELECT f.facility_id,f.sport_id,g.format_id,g.min_players,LEAST(g.target_players,f.max_capacity) AS cap FROM facilities f JOIN game_formats g USING(sport_id) JOIN sports s USING(sport_id) WHERE f.status='active' AND g.status='active' AND s.status='active' AND f.booking_mode='both' AND LEAST(g.target_players,f.max_capacity)>g.min_players AND f.opening_time<='12:00:00' AND f.closing_time>='13:00:00' ORDER BY f.facility_id,g.format_id LIMIT 1");
    verify($court!==null,'No suitable seeded court');
    $uids=[];
    for ($i=0;$i<3;$i++) {
        rows("INSERT INTO users(full_name,email,password_hash,role,status) VALUES(?,?,?,'customer','active')",["QA Customer $i","qa$i@example.invalid",password_hash(bin2hex(random_bytes(16)),PASSWORD_DEFAULT)]);
        $uids[]=(int)db()->lastInsertId();
    }
} catch(Throwable $e) { fwrite(STDERR,"BLOCKED: ".$e->getMessage()."\n"); exit(2); }
function offer(int $days,bool $shared): array {
    global $court;
    $input=['sport'=>$court['sport_id'],'facility'=>$court['facility_id'],'spots'=>1,'date'=>date('Y-m-d',strtotime("+$days days")),'start'=>'12:00','end'=>'13:00','type'=>$shared?'community':'private'];
    if ($shared) $input+=['format'=>$court['format_id'],'limit'=>$court['cap']];
    foreach (bookingQuote($input) as $q) if ((int)$q['facility_id']===(int)$court['facility_id']) return $q;
    throw new RuntimeException('No matching PHP quote');
}
function createArgs(array $q,int $uid,string $key): array {
    return [$uid,$q['facility_id'],$q['format'],$q['booking_type'],$q['start'],$q['end'],$q['spots'],$q['amount'],$q['share'],$key,$q['sport_id'],$q['target'],$q['minimum']];
}
scenario('DB-02 connection timezone',function(){
    verify(row("SELECT TIMEDIFF(NOW(),UTC_TIMESTAMP()) AS offset_value")['offset_value']==='08:00:00','Incorrect connection timezone');
});
scenario('BK-01/PAY-01 private quote, charge, retry and overlap',function() use($uids){
    $q=offer(1,false); $args=createArgs($q,$uids[0],requestKey());
    $id=(int)callRoutine('sp_create_booking',$args)['booking_id'];
    verify(row('SELECT status FROM bookings WHERE booking_id=?',[$id])['status']==='confirmed','Not confirmed');
    verify(sen(ledger($id)['net'])===sen($q['amount']) && (int)ledger($id)['n']===1,'Incorrect initial ledger');
    verify((int)callRoutine('sp_create_booking',$args)['booking_id']===$id && (int)ledger($id)['n']===1,'Duplicate charge');
    $args[0]=$uids[1]; $args[9]=requestKey();
    rejected(fn()=>callRoutine('sp_create_booking',$args),'Facility is already booked or unavailable');
});
scenario('BK-02 four-day community quote and payment',function() use($uids){
    $q=offer(4,true);
    $id=(int)callRoutine('sp_create_booking',createArgs($q,$uids[0],requestKey()))['booking_id'];
    verify(row('SELECT status FROM bookings WHERE booking_id=?',[$id])['status']==='forming','Not forming');
    verify(sen(ledger($id)['net'])===sen($q['share']),'Incorrect upfront charge');
});
scenario('CM-02/PAY-01 community join, retry and capacity (sequential)',function() use($uids){
    $q=offer(2,true);
    $id=(int)callRoutine('sp_create_booking',createArgs($q,$uids[0],requestKey()))['booking_id'];
    $spots=(int)$q['target']-1;
    $fee=sprintf('%.2f',sen($q['share'])*$spots/100);
    $args=[$id,$uids[1],$spots,$fee,requestKey()];
    callRoutine('sp_join_session',$args); callRoutine('sp_join_session',$args);
    verify((int)ledger($id)['n']===2,'Duplicate or missing payment');
    verify((int)row("SELECT SUM(player_count) AS n FROM participants WHERE booking_id=? AND status='active'",[$id])['n']===(int)$q['target'],'Wrong filled spots');
    rejected(fn()=>callRoutine('sp_join_session',[$id,$uids[2],1,$q['share'],requestKey()]),'Not enough player spots');
    verify(row('SELECT status FROM bookings WHERE booking_id=?',[$id])['status']==='forming','Full game should wait for settlement');
    verify(sen(ledger($id)['net'])===sen($q['share'])*(int)$q['target'],'Wrong upfront ledger');
});
echo $fail?"FAIL: $fail scenario(s)\n":"PASS: all integration scenarios\n";
echo "QA fixtures retained; do not rerun on this populated database.\n";
exit($fail?1:0);
