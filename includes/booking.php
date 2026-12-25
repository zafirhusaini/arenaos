<?php
require_once __DIR__.'/game-setup.php';
function quotes(): array
{
    $_SESSION['quotes'] = array_filter($_SESSION['quotes']??[], static fn($quote)=>$quote['expires']>=time());
    return $_SESSION['quotes'];
}
function saveQuote(string $type, array $data): string
{
    $key='Q-'.bin2hex(random_bytes(16));
    $_SESSION['quotes']=array_slice(quotes(),-89,null,true)+[$key=>['type'=>$type,'expires'=>time()+300,'owner'=>$_SESSION['uid']??null,'version'=>5]+$data];
    return $key;
}
function bookingQuote(array $input): array
{
    $sport=positive($input['sport']??null);
    $spots=($input['type']??'private')==='private'?1:positive($input['spots']??1);
    $type=$input['type']??'private';
    if (!in_array($type,['private','community'],true)) throw new DomainException('Invalid booking type.');
    $date=(string)($input['date']??'');
    $start=bookingTime($date,(string)($input['start']??''));
    $end=bookingTime($date,(string)($input['end']??''));
    if ($start->format('i')!=='00' || $end->format('i')!=='00' || !in_array($end->getTimestamp()-$start->getTimestamp(),[3600,7200,10800],true)) throw new DomainException('Choose an hourly start and a duration of 1, 2 or 3 hours.');
    $now=new DateTimeImmutable();
    $minimum=$type==='private'?'+15 minutes':'+3 hours';
    $maximum=$type==='private'?'+14 days':'+7 days';
    if ($start<$now->modify($minimum) || $start>$now->modify($maximum) || $end<=$start) {
        throw new DomainException('Choose a valid same-day interval within the booking window.');
    }
    if (!row("SELECT 1 FROM sports WHERE sport_id=? AND status='active'",[$sport])) throw new DomainException('Choose an active sport.');
    $format=null;
    $target=$spots;
    if ($type==='community') {
        $format=row("SELECT * FROM game_formats WHERE format_id=? AND sport_id=? AND status='active'",[positive($input['format']??null),$sport]);
        if (!$format || $spots>$format['target_players']) throw new DomainException('Select a valid format for this sport and spot count.');
        $eligible=rows("SELECT max_capacity FROM facilities WHERE sport_id=? AND status='active'
            AND booking_mode IN ('community','both') AND max_capacity>=?",[$sport,$format['min_players']]);
        if (!$eligible) return [];
        [, $low,$max]=gameLimits($eligible,$format);
        $target=positive($input['limit']??$max);
        if ($target<$low || $target>$max || $spots>$target) {
            throw new DomainException('Choose a limit that fits an available court. Include your spots in the limit.');
        }
    }
    $startSql=$start->format('Y-m-d H:i:s');
    $endSql=$end->format('Y-m-d H:i:s');
    $budget=(string)($input['budget']??'');
    if ($budget!=='' && (!preg_match('/^\d{1,8}(\.\d{1,2})?$/D',$budget) || $budget<=0)) throw new DomainException('Enter a valid RM budget.');
    $budget=$budget===''?'99999999.99':$budget;
    $minimumSpots=$format['min_players']??1;
    $facilities=rows("SELECT f.*,s.sport_name FROM facilities f JOIN sports s USING(sport_id)
        WHERE f.sport_id=? AND f.status='active' AND s.status='active' AND f.booking_mode IN ('both',?) AND f.max_capacity>=?
        AND f.opening_time<=TIME(?) AND f.closing_time>=TIME(?) ORDER BY f.facility_id",[$sport,$type,$target,$startSql,$endSql]);
    $results=[];
    $preferred=($input['facility']??'')===''?0:positive($input['facility']);
    if ($preferred && !row("SELECT 1 FROM facilities WHERE facility_id=? AND sport_id=? AND status='active'",[$preferred,$sport])) {
        throw new DomainException('Choose an active preferred court for the selected sport.');
    }
    foreach ($facilities as $f) {
        if ($format && $target===$minimumSpots && $f['max_capacity']!==$minimumSpots) continue;
        rows('CALL sp_check_availability(?,?,?,@available)',[$f['facility_id'],$startSql,$endSql]);
        if (!row('SELECT @available AS ok')['ok']) continue;
        rows('CALL sp_calculate_price(?,?,?,@total)',[$f['facility_id'],$startSql,$endSql]);
        $cost=row("SELECT CAST(@total AS DECIMAL(10,2)) amount,
            CAST(CEIL(@total*100/?)*?/100 AS DECIMAL(10,2)) share,
            CAST(CEIL(@total*100/?)/100 AS DECIMAL(10,2)) upfront_price_per_player,
            CAST(FLOOR(@total*100/?)/100 AS DECIMAL(10,2)) estimated_price_per_player",
            [$minimumSpots,$spots,$minimumSpots,$target]);
        if ($cost['amount']>$budget || $cost['share']<=0 || $cost['estimated_price_per_player']<=0) continue;
        $peak=max(0,min($end->getTimestamp(),bookingTime($date,substr($f['peak_end'],0,5))->getTimestamp())
            -max($start->getTimestamp(),bookingTime($date,substr($f['peak_start'],0,5))->getTimestamp()))/60;
        $results[]=$f+$cost+[
            'format'=>$format['format_id']??null,'format_name'=>$format['format_name']??null,
            'target'=>$target,'minimum'=>$format['min_players']??null,'booking_type'=>$type,'start'=>$startSql,'end'=>$endSql,
            'spots'=>$spots,'peak_minutes'=>$peak,'off_minutes'=>($end->getTimestamp()-$start->getTimestamp())/60-$peak,
            'recommended'=>false,
        ];
    }
    if ($results) {
        $lowest=min(array_map(static fn($f)=>[$f['amount'],$f['facility_id']],$results));
        foreach ($results as &$result) $result['recommended']=$result['facility_id']===$lowest[1];
        unset($result);
    }
    usort($results,static fn($a,$b)=>[$a['facility_id']!=$preferred,$a['amount'],$a['facility_id']]
        <=>[$b['facility_id']!=$preferred,$b['amount'],$b['facility_id']]);
    // Keep every offer in a single response within the session quote limit.
    return array_slice($results,0,30);
}
function bookingTime(string $date,string $time): DateTimeImmutable
{
    $value=$date.' '.$time;
    $parsed=DateTimeImmutable::createFromFormat('!Y-m-d H:i',$value);
    if (!$parsed || $date<'1000-01-01' || $parsed->format('Y-m-d H:i')!==$value) throw new DomainException('Enter a valid date and time.');
    return $parsed;
}
function confirmQuote(int $uid): never
{
    settleQuote($uid,(string)($_POST['quote']??''));
    go('checkout',['quote'=>(string)($_POST['quote']??'')]);
}

function settleQuote(int $uid,string $key,?string $requiredType=null): array
{
    $quote=quotes()[$key]??null;
    if (!$quote || ($quote['version']??0)!==5 || ($quote['owner']??null)!==$uid || ($quote['type']==='create' && !isset($quote['target'])) || !in_array($quote['type'],['create','join'],true) || ($requiredType && $requiredType!==$quote['type'])) throw new DomainException('This quote expired. Request a new quote.');
    if ($quote['type']==='create') {
        $result=callRoutine('sp_create_booking',[$uid,$quote['facility_id'],$quote['format'],$quote['booking_type'],
            $quote['start'],$quote['end'],$quote['spots'],$quote['amount'],$quote['share'],$key,$quote['sport_id'],$quote['target'],$quote['minimum']]);
    } else {
        $result=callRoutine('sp_join_session',[$quote['id'],$uid,$quote['spots'],$quote['fee'],$key]);
    }
    return $result;
}

function alreadyJoined(int $id): bool
{
    return isset($_SESSION['uid']) && (bool)row("SELECT 1 FROM participants WHERE booking_id=? AND user_id=? AND status IN ('active','pending_payment')",[$id,$_SESSION['uid']]);
}
function joinFee(array $s,int $spots): string
{
    $sen=(int)str_replace('.','',$s['upfront_price_per_player'])*$spots;
    return sprintf('%d.%02d',intdiv($sen,100),$sen%100);
}
