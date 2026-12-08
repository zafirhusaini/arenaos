<?php
function quotes(): array
{
    $_SESSION['quotes'] = array_filter($_SESSION['quotes']??[], static fn($quote)=>$quote['expires']>=time());
    return $_SESSION['quotes'];
}
function saveQuote(string $type, array $data): string
{
    $key='Q-'.bin2hex(random_bytes(16));
    $_SESSION['quotes']=array_slice(quotes(),-30,null,true)+[$key=>['type'=>$type,'expires'=>time()+300]+$data];
    return $key;
}
function bookingQuote(array $input): array
{
    $sport=positive($input['sport']??null);
    $spots=positive($input['spots']??null);
    $type=($input['type']??'')==='community'?'community':'private';
    $date=(string)($input['date']??'');
    $start=bookingTime($date,(string)($input['start']??''));
    $end=bookingTime($date,(string)($input['end']??''));
    $now=new DateTimeImmutable();
    $minimum=$type==='private'?'+15 minutes':'+3 hours';
    $maximum=$type==='private'?'+14 days':'+3 days';
    if ($start<$now->modify($minimum) || $start>$now->modify($maximum) || $end<=$start) {
        throw new DomainException('Choose a valid same-day interval within the booking window.');
    }
    $format=null;
    $target=$spots;
    if ($type==='community') {
        $format=row("SELECT * FROM game_formats WHERE format_id=? AND sport_id=? AND status='active'",[(int)($input['format']??0),$sport]);
        if (!$format || $spots>$format['target_players']) throw new DomainException('Select a valid format for this sport and spot count.');
        $target=(int)$format['target_players'];
    }
    $startSql=$start->format('Y-m-d H:i:s');
    $endSql=$end->format('Y-m-d H:i:s');
    $budget=(string)($input['budget']??'');
    if ($budget!=='' && !preg_match('/^\d{1,8}(\.\d{1,2})?$/D',$budget)) throw new DomainException('Enter a valid RM budget.');
    $budget=$budget===''?'99999999.99':$budget;
    $auto=callRoutine('sp_allocate_facility',[$sport,$startSql,$endSql,$target,$budget]);
    $facilities=rows("SELECT f.*,s.sport_name FROM facilities f JOIN sports s USING(sport_id)
        WHERE f.sport_id=? AND f.status='active' AND s.status='active' AND f.max_capacity>=?
        AND f.opening_time<=TIME(?) AND f.closing_time>=TIME(?) ORDER BY f.facility_id",[$sport,$target,$startSql,$endSql]);
    $results=[];
    foreach ($facilities as $f) {
        rows('CALL sp_check_availability(?,?,?,@available)',[$f['facility_id'],$startSql,$endSql]);
        if (!row('SELECT @available AS ok')['ok']) continue;
        rows('CALL sp_calculate_price(?,?,?,@total)',[$f['facility_id'],$startSql,$endSql]);
        $cost=row('SELECT @total AS amount, ROUND(CAST(@total AS DECIMAL(10,2)) * CAST(? AS UNSIGNED) / CAST(? AS UNSIGNED),2) AS share',[$spots,$target]);
        if ($cost['amount']>$budget || $cost['share']<=0) continue;
        $peak=max(0,min($end->getTimestamp(),bookingTime($date,substr($f['peak_end'],0,5))->getTimestamp())
            -max($start->getTimestamp(),bookingTime($date,substr($f['peak_start'],0,5))->getTimestamp()))/60;
        $results[]=$f+$cost+[
            'format'=>$format['format_id']??null,'booking_type'=>$type,'start'=>$startSql,'end'=>$endSql,
            'spots'=>$spots,'peak_minutes'=>$peak,'off_minutes'=>($end->getTimestamp()-$start->getTimestamp())/60-$peak,
            'recommended'=>$auto && $f['facility_id']===$auto['facility_id'],
        ];
    }
    $preferred=(int)($input['facility']??0);
    usort($results,static fn($a,$b)=>[$a['facility_id']!=$preferred,$a['amount'],$a['facility_id']]
        <=>[$b['facility_id']!=$preferred,$b['amount'],$b['facility_id']]);
    return $results;
}
function bookingTime(string $date,string $time): DateTimeImmutable
{
    $value=$date.' '.$time;
    $parsed=DateTimeImmutable::createFromFormat('!Y-m-d H:i',$value);
    if (!$parsed || $parsed->format('Y-m-d H:i')!==$value) throw new DomainException('Enter a valid date and time.');
    return $parsed;
}
function bookPage(): void
{
    heading('RESERVATIONS','Book a Court','Choose a time, compare available facilities and review your simulated payment.');
    $sportOptions=array_column(sports(),'sport_name','sport_id');
    $formats=rows("SELECT g.format_id, CONCAT(s.sport_name,' · ',g.format_name,' (',g.target_players,' players)') AS name
        FROM game_formats g JOIN sports s USING(sport_id) WHERE g.status='active' AND s.status='active' ORDER BY s.sport_name,g.format_name");
    echo '<form method="get" class="panel filter-grid">'; hidden('page','book'); hidden('search','1');

    selectField('Booking type','type',['private'=>'Private booking','community'=>'Community session'],$_GET['type']??'private');
    selectField('Sport','sport',$sportOptions,$_GET['sport']??'');
    echo '<label class="field"><span>Preferred facility</span><select class="form-select" name="facility" data-court-list="'.e(url().'api/facilities.php').'" data-selected="'.e((int)($_GET['facility']??0)).'"><option value="">Any eligible facility</option></select><small data-court-feedback role="status"></small></label>';
    selectField('Format (community only)','format',[''=>'Select a format']+array_column($formats,'name','format_id'),$_GET['format']??'');
    field('Date','date','date',$_GET['date']??date('Y-m-d',strtotime('+1 day')));
    field('Start time','start','time',$_GET['start']??'18:00');
    field('End time','end','time',$_GET['end']??'19:00');
    field('Your player and guest spots','spots','number',$_GET['spots']??1);
    field('Rental budget (RM)','budget','text',$_GET['budget']??'',false);
    cta('Find available courts','btn btn-ink'); echo '</form>';
    if (!isset($_GET['search'])) return;
    try { $results=bookingQuote($_GET); } catch (DomainException $ex) { echo '<p role="alert" class="alert alert-warning">'.e($ex->getMessage()).'</p>'; return; }
    if (!$results) { emptyState('No eligible court is available for these details. Try a different time or budget.'); return; }
    echo '<div class="card-grid">';
    foreach ($results as $f) {
        $quote=saveQuote('create',$f);
        echo '<article class="panel">'.sportImage($f['sport_name']);
        if ($f['recommended']) echo '<p class="eyebrow">AUTOFLEX RECOMMENDATION</p>';
        echo '<h3>'.e($f['facility_name']).'</h3><p>'.e(when($f['start'])).'–'.e(when($f['end'],'g:i A')).'</p><p class="muted">'.e($f['off_minutes']).' min × '.money($f['off_peak_rate']).'/h · '.e($f['peak_minutes']).' min × '.money($f['peak_rate']).'/h</p><p>Rental <strong>'.money($f['amount']).'</strong><br>Your simulated payment <strong>'.money($f['share']).'</strong></p>';
        formOpen('confirm'); hidden('quote',$quote); cta('Confirm and simulate payment'); echo '</form></article>';
    }
    echo '</div>';
}
function joinPage(int $id): void
{
    $session=row('SELECT * FROM vw_community_sessions WHERE booking_id=? AND '.JOINABLE,[$id]);
    if (!$session) { heading('COMMUNITY','Game unavailable'); emptyState('This game is no longer open for joining.'); linkTo('community','Find another game'); return; }
    heading($session['sport_name'],$session['format_name'].' at '.$session['facility_name'],when($session['start_datetime']));
    sessionCardSummary($session);
    echo '<form method="get" class="panel filter-grid">'; hidden('page','join'); hidden('id',$id);
    field('Your player and guest spots','spots','number',$_GET['spots']??1); cta('Review joining fee','btn btn-ink'); echo '</form>';
    if (!isset($_GET['spots'])) return;
    $spots=filter_var($_GET['spots'],FILTER_VALIDATE_INT);
    if (!$spots || $spots<1 || $spots>$session['remaining_spots']) { emptyState('Enter a spot count within the available spaces.'); return; }
    $fee=joinFee($session,$spots);
    if ($fee<=0) { emptyState('A valid joining fee is unavailable.'); return; }
    $quote=saveQuote('join',['id'=>$id,'spots'=>$spots,'fee'=>$fee]);
    echo '<div class="panel"><h2>'.money($fee).'</h2><p>Simulated payment for '.e($spots).' spot(s).</p>';
    formOpen('confirm'); hidden('quote',$quote); cta('Join and simulate payment'); echo '</form></div>';
}
function joinFee(array $session,int $spots): string
{
    return row("SELECT ROUND(CAST(? AS DECIMAL(10,2))*(CAST(? AS UNSIGNED)+CAST(? AS UNSIGNED))/CAST(? AS UNSIGNED),2)-COALESCE(SUM(participant_fee),0) AS fee
        FROM participants WHERE booking_id=? AND status='active'",[$session['total_amount'],$session['joined_players'],$spots,$session['target_players'],$session['booking_id']])['fee'];
}
function sessionCardSummary(array $s): void
{
    echo '<p class="panel">'.e($s['joined_players']).' of '.e($s['target_players']).' spots filled · '.e($s['remaining_spots']).' available · Rental '.money($s['total_amount']).'</p>';
}
function confirmQuote(int $uid): never
{
    $result=settleQuote($uid,(string)($_POST['quote']??''));
    flash('Your simulated payment was processed.');
    go('booking',['id'=>$result['booking_id']]);
}

function settleQuote(int $uid,string $key,?string $requiredType=null): array
{
    $quote=quotes()[$key]??null;
    if (!$quote || !in_array($quote['type'],['create','join'],true) || ($requiredType && $requiredType!==$quote['type'])) throw new DomainException('This quote expired. Request a new quote.');
    if ($quote['type']==='create') {
        $result=callRoutine('sp_create_booking',[$uid,$quote['facility_id'],$quote['format'],$quote['booking_type'],
            $quote['start'],$quote['end'],$quote['spots'],$quote['amount'],$quote['share'],$key]);
    } else {
        $result=callRoutine('sp_join_session',[$quote['id'],$uid,$quote['spots'],$quote['fee'],$key]);
    }
    return $result;
}
