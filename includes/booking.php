<?php
function quotes(): array
{
    $_SESSION['quotes'] = array_filter($_SESSION['quotes']??[], static fn($quote)=>$quote['expires']>=time());
    return $_SESSION['quotes'];
}
function saveQuote(string $type, array $data): string
{
    $key='Q-'.bin2hex(random_bytes(16));
    $_SESSION['quotes']=array_slice(quotes(),-89,null,true)+[$key=>['type'=>$type,'expires'=>time()+300]+$data];
    return $key;
}
function bookingQuote(array $input): array
{
    $sport=positive($input['sport']??null);
    $spots=positive($input['spots']??null);
    $type=$input['type']??'private';
    if (!in_array($type,['private','community'],true)) throw new DomainException('Invalid booking type.');
    $date=(string)($input['date']??'');
    $start=bookingTime($date,(string)($input['start']??''));
    $end=bookingTime($date,(string)($input['end']??''));
    $now=new DateTimeImmutable();
    $minimum=$type==='private'?'+15 minutes':'+3 hours';
    $maximum=$type==='private'?'+14 days':'+3 days';
    if ($start<$now->modify($minimum) || $start>$now->modify($maximum) || $end<=$start) {
        throw new DomainException('Choose a valid same-day interval within the booking window.');
    }
    if (!row("SELECT 1 FROM sports WHERE sport_id=? AND status='active'",[$sport])) throw new DomainException('Choose an active sport.');
    $format=null;
    $target=$spots;
    if ($type==='community') {
        $format=row("SELECT * FROM game_formats WHERE format_id=? AND sport_id=? AND status='active'",[positive($input['format']??null),$sport]);
        if (!$format || $spots>$format['target_players']) throw new DomainException('Select a valid format for this sport and spot count.');
        $target=(int)$format['target_players'];
    }
    $startSql=$start->format('Y-m-d H:i:s');
    $endSql=$end->format('Y-m-d H:i:s');
    $budget=(string)($input['budget']??'');
    if ($budget!=='' && (!preg_match('/^\d{1,8}(\.\d{1,2})?$/D',$budget) || $budget<=0)) throw new DomainException('Enter a valid RM budget.');
    $budget=$budget===''?'99999999.99':$budget;
    $auto=callRoutine('sp_allocate_facility',[$sport,$startSql,$endSql,$target,$budget]);
    $facilities=rows("SELECT f.*,s.sport_name FROM facilities f JOIN sports s USING(sport_id)
        WHERE f.sport_id=? AND f.status='active' AND s.status='active' AND f.max_capacity>=?
        AND f.opening_time<=TIME(?) AND f.closing_time>=TIME(?) ORDER BY f.facility_id",[$sport,$target,$startSql,$endSql]);
    $results=[];
    $preferred=($input['facility']??'')===''?0:positive($input['facility']);
    if ($preferred && !row("SELECT 1 FROM facilities WHERE facility_id=? AND sport_id=? AND status='active'",[$preferred,$sport])) {
        throw new DomainException('Choose an active preferred court for the selected sport.');
    }
    foreach ($facilities as $f) {
        rows('CALL sp_check_availability(?,?,?,@available)',[$f['facility_id'],$startSql,$endSql]);
        if (!row('SELECT @available AS ok')['ok']) continue;
        rows('CALL sp_calculate_price(?,?,?,@total)',[$f['facility_id'],$startSql,$endSql]);
        $cost=row('SELECT @total AS amount, ROUND(CAST(@total AS DECIMAL(10,2)) * CAST(? AS UNSIGNED) / CAST(? AS UNSIGNED),2) AS share',[$spots,$target]);
        if ($cost['amount']>$budget || $cost['share']<=0) continue;
        $peak=max(0,min($end->getTimestamp(),bookingTime($date,substr($f['peak_end'],0,5))->getTimestamp())
            -max($start->getTimestamp(),bookingTime($date,substr($f['peak_start'],0,5))->getTimestamp()))/60;
        $results[]=$f+$cost+[
            'format'=>$format['format_id']??null,'format_name'=>$format['format_name']??null,
            'target'=>$target,'minimum'=>$format['min_players']??null,'booking_type'=>$type,'start'=>$startSql,'end'=>$endSql,
            'spots'=>$spots,'peak_minutes'=>$peak,'off_minutes'=>($end->getTimestamp()-$start->getTimestamp())/60-$peak,
            'recommended'=>$auto && $f['facility_id']===$auto['facility_id'],
        ];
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
function bookPage(): void
{
    playTabs('book');
    heading('COURT BOOKINGS','Book Your Next Game','Choose your sport, pick your time and find the right court.');
    $sportOptions=array_column(sports(),'sport_name','sport_id');
    $selectedSport=(string)($_GET['sport']??array_key_first($sportOptions));
    $featured=rows("SELECT s.sport_id,s.sport_name,COUNT(f.facility_id) AS facility_count,
        MIN(LEAST(f.off_peak_rate,f.peak_rate)) AS starting_rate
        FROM sports s LEFT JOIN facilities f ON f.sport_id=s.sport_id AND f.status='active'
        WHERE s.status='active' GROUP BY s.sport_id,s.sport_name ORDER BY s.sport_name");
    echo '<section class="booking-discovery"><h2>What are you playing today?</h2><p class="muted">Explore sports and choose a court for your next game.</p><div class="booking-sports">';
    foreach ($featured as $sport) {
        echo '<button type="button" class="card booking-sport" data-booking-sport="'.e($sport['sport_id']).'" aria-pressed="'.($selectedSport===(string)$sport['sport_id']?'true':'false').'">'.sportImage($sport['sport_name']).'<span class="booking-sport-copy"><strong>'.e($sport['sport_name']).'</strong><small>'.e($sport['facility_count']).' active courts'.($sport['starting_rate']!==null?' · From '.money($sport['starting_rate']).'/hr':'').'</small></span></button>';
    }
    echo '</div></section>';
    $formats=rows("SELECT g.format_id,g.sport_id, CONCAT(s.sport_name,' · ',g.format_name,' (',g.target_players,' players, min ',g.min_players,')') AS name
        FROM game_formats g JOIN sports s USING(sport_id) WHERE g.status='active' AND s.status='active' ORDER BY s.sport_name,g.format_name");
    echo '<form method="get" class="panel filter-grid booking-search" data-booking data-formats="'.e(json_encode(array_column($formats,'sport_id','format_id'))).'">';
    echo '<h2 class="booking-wide">Choose your session</h2>';
    hidden('page','book'); hidden('search','1');
    selectField('Booking type','type',['private'=>'Private session','community'=>'Community game'],$_GET['type']??'private');
    selectField('Selected sport','sport',$sportOptions,$selectedSport);
    selectField('Game format','format',[''=>'Select a format']+array_column($formats,'name','format_id'),$_GET['format']??'');
    field('Date','date','date',$_GET['date']??date('Y-m-d',strtotime('+1 day')),true,
        ['min'=>date('Y-m-d'),'max'=>date('Y-m-d',strtotime('+14 days'))]);
    field('Start time','start','time',$_GET['start']??'18:00');
    field('End time','end','time',$_GET['end']??'19:00');
    echo '<label class="field" data-duration-field hidden><span>Duration</span><select class="form-select" data-duration><option value="30">30 minutes</option><option value="60">1 hour</option><option value="90">1 hour 30 minutes</option><option value="120">2 hours</option><option value="180">3 hours</option><option value="custom">Custom end time</option></select><small data-end-preview></small></label>';
    field('Number of players','spots','number',$_GET['spots']??1);
    echo '<p class="guide">Include yourself and everyone joining you. Times are in Malaysia (MYT). <span data-private-window>Private sessions: 15 minutes to 14 days ahead.</span> <span data-community-window>Community games: 3 hours to 3 days ahead.</span> <span data-shared-help>Games recruit until filled or 90 minutes before play. You pay only your share.</span></p>';
    echo '<details class="booking-wide booking-preferences"'.(!empty($_GET['facility'])||!empty($_GET['budget'])?' open':'').'><summary>Customise your booking (optional)</summary><p class="muted">Let AutoFlex find the lowest-priced eligible court, or choose a preferred court.</p><div class="booking-preference-grid">';
    echo '<label class="field"><span>Choose a facility</span><select class="form-select" name="facility" data-court-list="'.e(url().'api/facilities.php').'" data-selected="'.e((int)($_GET['facility']??0)).'"><option value="">Find the best court for me</option></select><small data-court-feedback role="status"></small></label>';
    field('Maximum budget (RM)','budget','number',$_GET['budget']??'',false);
    echo '</div></details><p class="guide"><strong>Let AutoFlex find your court.</strong> Compare eligible courts for your schedule and group. A preferred court is shown first when available.</p>';
    cta('Find Courts','btn btn-ink'); echo '</form>';
    if (!isset($_GET['search'])) return;
    echo '<section id="offers" tabindex="-1" aria-label="Court search results">';
    try { $results=bookingQuote($_GET); } catch (DomainException $ex) { http_response_code(400); echo '<p role="alert" class="alert alert-warning">'.e($ex->getMessage()).'</p></section>'; return; }
    if (!$results) { emptyState('No courts match your session. Try another time, fewer players or a higher budget.'); echo '</section>'; return; }
    echo '<h2>Choose your court</h2><p class="muted">'.count($results).' matching courts · '.e(when($results[0]['start'])).'–'.e(when($results[0]['end'],'g:i A')).' MYT</p><p>Review by '.e(date('g:i:s A',time()+300)).' MYT. Your court is reserved after you confirm the simulated payment.</p><div class="card-grid customer-offers">';
    foreach ($results as $f) {
        $quote=saveQuote('create',$f);
        echo '<article class="card offer">'.sportImage($f['sport_name']).'<div class="card-body">';
        if ($f['recommended']) echo '<p class="recommendation">'.icon('badge-check').' AutoFlex · lowest-priced eligible court</p>';
        echo '<h3>'.e($f['facility_name']).'</h3>';
        echo '<p>'.e($f['sport_name']).' · '.e($f['format_name']??'Private session').'</p><p class="muted">'.e($f['spots']).' player(s) · Court capacity '.e($f['max_capacity']).'</p>';
        if ($f['minimum']) echo '<p class="muted">Recovery requires at least '.e($f['minimum']).' spots and an eligible format.</p>';
        echo '<p>'.e(when($f['start'])).'–'.e(when($f['end'],'g:i A')).' · '.e($f['off_minutes']+$f['peak_minutes']).' min</p><p class="muted">'.e($f['off_minutes']).' min × '.money($f['off_peak_rate']).'/h · '.e($f['peak_minutes']).' min × '.money($f['peak_rate']).'/h</p><p>Rental <strong>'.money($f['amount']).'</strong><br>Your simulated payment <strong>'.money($f['share']).'</strong></p>';
        linkTo('checkout','Continue to checkout','btn btn-ink',['quote'=>$quote]);
        echo '</div></article>';
    }
    echo '</div></section>';
}
function paymentForm(string $key,string $start,string $fee): void
{
    $cutoff=(new DateTimeImmutable($start))->modify('-2 hours');
    echo '<p class="muted">'.($cutoff>new DateTimeImmutable()?'Cancel before '.e($cutoff->format('j M, g:i A')).' MYT for a refund.':'The cancellation window has closed. This payment is final.').'</p>';
    formOpen('confirm','stack'); hidden('quote',$key);
    echo '<label class="consent"><input type="checkbox" name="consent" value="yes" required> I agree to the timing, cancellation policy and simulated charge.</label>';
    cta('Simulate payment · '.money($fee)); echo '</form>';
}
function alreadyJoined(int $id): bool
{
    return (bool)row("SELECT 1 FROM participants WHERE booking_id=? AND user_id=? AND status IN ('active','pending_payment')",[$id,$_SESSION['uid']]);
}
function joinPage(int $id): void
{
    if (alreadyJoined($id)) {
        heading('COMMUNITY','You already have spots in this game');
        linkTo('booking','View booking','btn btn-ink',['id'=>$id]); return;
    }
    $session=row('SELECT * FROM vw_community_sessions WHERE booking_id=? AND '.JOINABLE,[$id]);
    if (!$session) { heading('COMMUNITY','Game unavailable'); emptyState('This game is no longer open for joining.'); linkTo('community','Find another game'); return; }
    heading($session['sport_name'],$session['format_name'].' at '.$session['facility_name'],when($session['start_datetime']));
    sessionCardSummary($session);
    echo '<p>Joining closes '.e(joinDeadline($session)).'. Your spot count includes guests.</p>';
    echo '<form method="get" class="panel filter-grid">'; hidden('page','join'); hidden('id',$id);
    field('Number of players','spots','number',$_GET['spots']??1,true,['max'=>$session['remaining_spots']]); cta('Review participation','btn btn-ink'); echo '</form>';
    if (!isset($_GET['spots'])) return;
    $spots=filter_var($_GET['spots'],FILTER_VALIDATE_INT);
    if (!$spots || $spots<1 || $spots>$session['remaining_spots']) { emptyState('Enter a spot count within the available spaces.'); return; }
    $fee=joinFee($session,$spots);
    if ($fee<=0) { emptyState('We could not calculate a joining fee. Try again or choose a different game.'); return; }
    $quote=saveQuote('join',['id'=>$id,'spots'=>$spots,'fee'=>$fee]);
    echo '<div class="panel"><h2>'.money($fee).'</h2><p>Simulated payment for '.e($spots).' spot(s). Quote valid for five minutes.</p>';
    linkTo('checkout','Continue to checkout','btn btn-ink',['quote'=>$quote]); echo '</div>';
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
    go('checkout',['quote'=>(string)($_POST['quote']??'')]);
}

function settleQuote(int $uid,string $key,?string $requiredType=null): array
{
    $quote=quotes()[$key]??null;
    if (!$quote || ($quote['type']==='create' && !isset($quote['target'])) || !in_array($quote['type'],['create','join'],true) || ($requiredType && $requiredType!==$quote['type'])) throw new DomainException('This quote expired. Request a new quote.');
    if ($quote['type']==='create') {
        $result=callRoutine('sp_create_booking',[$uid,$quote['facility_id'],$quote['format'],$quote['booking_type'],
            $quote['start'],$quote['end'],$quote['spots'],$quote['amount'],$quote['share'],$key,$quote['sport_id'],$quote['target'],$quote['minimum']]);
    } else {
        $result=callRoutine('sp_join_session',[$quote['id'],$uid,$quote['spots'],$quote['fee'],$key]);
    }
    return $result;
}

function checkoutPage(int $uid): void
{
    $key=(string)($_GET['quote']??'');
    heading('CHECKOUT','Review and pay','Complete your reservation with a simulated payment.');
    $payment=row('SELECT * FROM payments WHERE transaction_reference=? AND user_id=?',[$key,$uid]);
    if ($payment) {
        echo '<section class="panel checkout-result"><h2>'.e(match($payment['payment_status']) {'successful'=>'Payment successful','pending'=>'Payment pending',default=>'Payment failed'}).'</h2><p>'.badge($payment['payment_status']).' · '.e(label($payment['transaction_type'])).'</p><p class="checkout-total">'.money($payment['amount']).'</p><p>Booking #'.e($payment['booking_id']).'</p><p class="checkout-reference">Reference: '.e($payment['transaction_reference']).'</p>';
        linkTo('booking','View booking','btn btn-ink',['id'=>$payment['booking_id']]); echo ' ';
        linkTo('receipt','View transaction receipt','btn btn-outline-secondary',['id'=>$payment['payment_id']]); echo '</section>'; return;
    }
    $q=quotes()[$key]??null;
    if (!$q || !in_array($q['type'],['create','join'],true)) {
        emptyState('Your quote has expired. Search again for current availability and pricing.');
        linkTo('play','Return to Play','btn btn-ink'); return;
    }
    $create=$q['type']==='create';
    $s=$create?$q:row('SELECT * FROM vw_community_sessions WHERE booking_id=? AND '.JOINABLE,[$q['id']]);
    if (!$s) { emptyState('This game is no longer available.'); linkTo('community','Find another game','btn btn-ink'); return; }
    $start=$create?$q['start']:$s['start_datetime'];
    $end=$create?$q['end']:$s['end_datetime'];
    $fee=$create?$q['share']:$q['fee'];
    echo '<div class="checkout-grid"><section class="panel checkout-summary"><h2>Booking summary</h2>'.sportImage($s['sport_name']).'<h3>'.e($s['facility_name']).'</h3><p>'.e($s['sport_name']).' · '.e($create?label($q['booking_type']):'Community game').'</p><dl><dt>Date and time</dt><dd>'.e(when($start)).'–'.e(when($end,'g:i A')).' MYT</dd><dt>Players</dt><dd>'.e($q['spots']).'</dd><dt>Session rental</dt><dd>'.money($create?$q['amount']:$s['total_amount']).'</dd></dl>';
    if ($create && $q['format_name']) echo '<p>'.e($q['format_name']).'</p>';
    echo '<p class="muted">Availability and price are checked again when you confirm.</p></section><section class="panel checkout-payment"><h2>Payment details</h2><p>Simulated payment only. No real money is charged.</p><p class="muted">Quote expires at '.e(date('g:i:s A',$q['expires'])).' MYT.</p><p>Total payable</p><p class="checkout-total">'.money($fee).'</p>';
    paymentForm($key,$start,$fee);
    echo '<p class="muted">If confirmation fails, check your bookings before trying again.</p>';
    linkTo($create?'book':'join','Change selection','back-link',$create?['sport'=>$q['sport_id'],'type'=>$q['booking_type'],'date'=>substr($start,0,10),'start'=>substr($start,11,5),'end'=>substr($end,11,5),'spots'=>$q['spots'],'format'=>$q['format']??'']:['id'=>$q['id'],'spots'=>$q['spots']]);
    echo '</section></div>';
}
