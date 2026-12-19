<?php
function myBookings(int $uid, string $status = ''): array
{
    $query="SELECT d.booking_id,d.facility_name,d.sport_name,d.format_name,d.booking_type,
        d.start_datetime,d.end_datetime,d.player_count,d.status,d.recovery_status,d.total_amount,
        p.status participation_status,p.player_count my_spots
        FROM vw_booking_details d JOIN bookings b USING(booking_id)
        LEFT JOIN participants p ON p.booking_id=b.booking_id AND p.user_id=?
        WHERE (b.user_id=? OR p.participant_id IS NOT NULL)";
    $args=[$uid,$uid];
    if ($status==='upcoming') {
        $query.=" AND b.start_datetime>NOW() AND b.status IN ('forming','confirmed','at_risk')
            AND (b.booking_type='private' OR p.status='active')";
    } elseif ($status==='history') {
        $query.=" AND (b.end_datetime<=NOW() OR b.status IN ('cancelled','expired','completed') OR p.status IN ('cancelled','expired'))";
    } elseif ($status==='recovery') {
        $query.=" AND b.recovery_status IN ('player_search','financial_offer','recovered','failed')";
    } elseif ($status!=='') {
        if (!in_array($status,['forming','confirmed','at_risk','completed','cancelled','expired','pending_payment'],true)) throw new DomainException('Unknown booking status.');
        $query.=' AND b.status=?'; $args[]=$status;
    }
    $order=$status==='upcoming'?'ASC':'DESC';
    return rows($query." ORDER BY d.start_datetime $order,d.booking_id DESC LIMIT 100",$args);
}
function bookingTable(array $bookings): void
{
    table(['Reference','Facility','Session','Booking status','Your participation','Rental'],array_map(static fn($b)=>[
        '<a href="'.e(url(($_GET['page']??'')==='admin-bookings'?'admin-bookings':'booking',['id'=>$b['booking_id']])).'">#'.e($b['booking_id']).'</a>',
        e($b['facility_name']),e(when($b['start_datetime'],'j M Y, g:i A')),badge($b['status']),$b['participation_status']?badge($b['participation_status']):'Private',money($b['total_amount'])
    ],$bookings));
}
function customerPage(string $page, array $user): void
{
    $uid=(int)$user['user_id'];
    switch ($page) {
        case 'my-bookings':
            heading('YOUR RESERVATIONS','My bookings','Find your next session or review past bookings.');
            $status=(string)($_GET['status']??'upcoming');
            echo '<nav class="customer-booking-tabs" aria-label="Booking categories">';
            foreach (['upcoming'=>'Upcoming','history'=>'Past bookings',''=>'All bookings','recovery'=>'Recovery'] as $value=>$name) {
                echo '<a class="btn '.($status===$value?'btn-ink':'btn-outline-secondary').'"'.($status===$value?' aria-current="page"':'').' href="'.e(url('my-bookings',['status'=>$value])).'">'.e($name).'</a>';
            }
            echo '</nav>';
            $bookings=myBookings($uid,$status);
            if (!$bookings) { emptyState('No bookings in this category yet.'); linkTo('play','Explore Play','btn btn-ink'); }
            echo '<div class="customer-booking-list">';
            foreach ($bookings as $b) {
                echo '<article class="card customer-booking-card">'.sportImage($b['sport_name']).'<div class="card-body"><p class="muted">Booking #'.e($b['booking_id']).' · '.e($b['sport_name']).'</p><h2>'.e($b['facility_name']).'</h2><p>'.e(when($b['start_datetime'])).'–'.e(when($b['end_datetime'],'g:i A')).' MYT</p><p>'.badge($b['status']).' '.e(label($b['booking_type'])).'</p>';
                if ($b['participation_status']) echo '<p>Your participation '.badge($b['participation_status']).'</p>';
                echo '<p>Session rental <strong>'.money($b['total_amount']).'</strong></p>';
                linkTo('booking','View booking','btn btn-ink',['id'=>$b['booking_id']]); echo '</div></article>';
            }
            echo '</div>'; break;
        case 'booking': bookingDetail(positive($_GET['id']??null),$uid); break;
        case 'checkout': checkoutPage($uid); break;
        case 'book': bookPage(); break;
        case 'join': joinPage(positive($_GET['id']??null)); break;
        case 'payments':
            heading('SIMULATED TRANSACTIONS','Payments');
            paymentsTable(rows("SELECT * FROM payments WHERE user_id=? ORDER BY payment_date DESC,payment_id DESC LIMIT 200",[$uid]),true);
            break;
        case 'receipt':
            $p=row('SELECT p.*,f.facility_name,o.transaction_reference original FROM payments p LEFT JOIN payments o ON o.payment_id=p.original_payment_id AND o.user_id=p.user_id AND o.booking_id=p.booking_id JOIN bookings b ON b.booking_id=p.booking_id JOIN facilities f USING(facility_id) WHERE p.payment_id=? AND p.user_id=?',[positive($_GET['id']??null),$uid]);
            if (!$p) throw new DomainException('Receipt unavailable.');
            heading('SIMULATED TRANSACTION','Receipt '.$p['transaction_reference']);
            echo '<div class="panel"><p>'.e($p['facility_name']).' · Booking #'.e($p['booking_id']).'</p><p>'.e(when($p['payment_date'],'j M Y, g:i A')).'</p><p>'.e(label($p['transaction_type'])).' · '.money($p['amount']).' '.badge($p['payment_status']).'</p><button type="button" data-print class="btn btn-ink">Print receipt</button></div>';
            if ($p['original']) linkTo('receipt','Original charge · '.$p['original'],'btn btn-ink',['id'=>$p['original_payment_id']]);
            linkTo('booking','View booking and ledger','btn',['id'=>$p['booking_id']]);
            break;
        case 'notifications': heading('CUSTOMER PORTAL','Notifications'); notificationList($uid,100); break;
        case 'profile':
            accountSettings($user); break;
    }
}
function bookingDetail(int $id,int $uid): void
{
    $b=row("SELECT d.*,b.user_id,b.recovery_arrangement,p.status AS participation_status,p.player_count AS spots,
        p.participant_fee,p.recovery_fee,p.recovery_decision
        FROM vw_booking_details d JOIN bookings b USING(booking_id)
        LEFT JOIN participants p ON p.booking_id=b.booking_id AND p.user_id=?
        WHERE b.booking_id=? AND (b.user_id=? OR p.participant_id IS NOT NULL)",[$uid,$id,$uid]);
    if (!$b) throw new DomainException('Booking unavailable.');
    heading('BOOKING #'.$id,$b['facility_name'],when($b['start_datetime']).'–'.when($b['end_datetime'],'g:i A'));
    linkTo('my-bookings','← My bookings','back-link');
    echo '<div class="panel customer-booking-detail"><p>'.badge($b['status']).' '.e(label($b['booking_type'])).($b['format_name']?' · '.e($b['format_name']):'').'</p><h2>Your booking details</h2><p>'.e($b['sport_name']).' · '.e($b['facility_name']).'</p><p>Session rental <strong>'.money($b['total_amount']).'</strong></p>';
    if ($b['booking_type']==='private') echo '<p>Group size · '.e($b['player_count']).'</p>';
    if ($b['booking_type']==='community') {
        $session=row('SELECT * FROM vw_community_sessions WHERE booking_id=?',[$id]);
        if ($session) echo '<p>'.e($session['joined_players']).' of '.e($session['target_players']).' spots filled</p>';
        if ($b['participation_status']) echo '<p>Your participation '.badge($b['participation_status']).' · '.e($b['spots']).' spot(s)</p>';
    }
    echo '<p class="muted">Cancellation closes '.e(when((new DateTimeImmutable($b['start_datetime']))->modify('-2 hours')->format('Y-m-d H:i:s'))).' MYT.</p>';
    if ($b['booking_type']==='community') {
        echo '<p>Recovery '.badge($b['recovery_status']).' '.e($b['recovery_arrangement']).'</p>';
        if (row('SELECT booking_id FROM vw_community_sessions WHERE booking_id=? AND '.JOINABLE,[$id])) {
            echo '<p>Joining closes '.e(joinDeadline($b)).'. Share this ';
            linkTo('join','game link','',['id'=>$id]); echo ' with friends.</p>';
        }
    }
    $beforeCutoff=new DateTimeImmutable($b['start_datetime'])>new DateTimeImmutable('+2 hours');
    if ($beforeCutoff && in_array($b['status'],['forming','confirmed','at_risk'],true) && ($b['booking_type']==='private' || $b['participation_status']==='active')) {
        cancellationReview($b,$uid);
    }
    echo '</div>';
    if ($b['recovery_status']==='financial_offer' && $b['recovery_arrangement'] && $b['participation_status']==='active') {
        $deadline=(new DateTimeImmutable($b['start_datetime']))->modify('-1 hour');
        echo '<section class="panel"><h2>Recovery offer</h2><dl><dt>Original format</dt><dd>'.e($b['format_name']).'</dd><dt>Proposed arrangement</dt><dd>'.e($b['recovery_arrangement']).'</dd><dt>Original contribution</dt><dd>'.money($b['participant_fee']).'</dd><dt>Additional payment</dt><dd>'.money($b['recovery_fee']).'</dd><dt>Revised contribution</dt><dd>'.money($b['participant_fee']+$b['recovery_fee']).'</dd><dt>Response deadline</dt><dd>'.e($deadline->format('j M, g:i A')).'</dd></dl>';
        echo '<p>If anyone declines or misses the deadline, the system cancels the session and refunds eligible payments when recovery runs.</p>';
        if ($b['recovery_decision']==='pending' && $deadline>new DateTimeImmutable()) {
            $pending=row("SELECT COUNT(*) n FROM participants WHERE booking_id=? AND status='active' AND recovery_decision='pending'",[$id]);
            echo '<p>'.e($pending['n']).' participant account(s) still need to respond. All must accept.</p>';
            formOpen('recover','actions'); hidden('id',$id);
            hidden('offer',saveQuote('recovery',['id'=>$id,'fee'=>$b['recovery_fee'],'arrangement'=>$b['recovery_arrangement']]));
            echo '<label class="consent"><input type="checkbox" name="ack" value="yes" required> I understand the revised format and simulated charge if I accept.</label>';
            echo '<button class="btn btn-lime" name="decision" value="accepted">Accept and pay</button><button class="btn btn-outline-danger" name="decision" value="declined">Decline</button></form>';
        } else echo $b['recovery_decision']==='pending'?'Response closed. Awaiting resolution.':badge($b['recovery_decision']);
        echo '</section>';
    }
    echo '<h2>Your simulated transactions</h2><p class="muted">Select a reference to view or print its receipt.</p>';
    paymentsTable(rows('SELECT * FROM payments WHERE booking_id=? AND user_id=? ORDER BY payment_id DESC',[$id,$uid]),true);
}
function paymentsTable(array $payments,bool $receipts): void
{
    table(['Reference','Booking','Date','Type','Amount','Status'],array_map(static fn($p)=>[
        $receipts?'<a href="'.e(url('receipt',['id'=>$p['payment_id']])).'">'.e($p['transaction_reference']).'</a>':e($p['transaction_reference']),
        '#'.e($p['booking_id']),e(when($p['payment_date'],'j M Y, g:i A')),e(label($p['transaction_type'])),money($p['amount']),badge($p['payment_status'])
    ],$payments));
}
function notificationList(int $uid,int $limit): void
{
    echo '<p class="muted">Alerts appear here when you visit ArenaOS. Unread messages come first.</p>';
    $alerts=rows('SELECT * FROM notifications WHERE user_id=? ORDER BY is_read,sent_at DESC,notification_id DESC LIMIT '.$limit,[$uid]);
    if (!$alerts) { emptyState('You are all caught up.'); return; }
    foreach ($alerts as $n) {
        echo '<article class="panel notification"><div><p>'.e($n['message']).'</p><small class="muted">'.e(when($n['sent_at'])).'</small> · ';
        if ($n['booking_id']) linkTo('booking','View booking','',['id'=>$n['booking_id']]); echo '</div>';
        if (!$n['is_read']) { formOpen('read'); hidden('id',$n['notification_id']); cta('Mark read','btn btn-ink'); echo '</form>'; }
        echo '</article>';
    }
}
function customerAction(string $action,int $uid): void
{
    switch ($action) {
        case 'confirm':
            if (($_POST['consent']??'')!=='yes') throw new DomainException('Review the terms and confirm the simulated payment.');
            confirmQuote($uid);
        case 'cancel':
            $key=(string)($_POST['quote']??'');
            $quote=quotes()[$key]??null;
            if (!$quote || $quote['type']!=='cancel' || !isset($quote['last_payment'])) throw new DomainException('The cancellation form expired. Reload the booking.');
            callRoutine('sp_cancel_booking',[$quote['id'],$uid,$quote['spots'],$key,$quote['last_payment'],$quote['refund']]);
            flash('Cancellation processed. Simulated refund of '.money($quote['refund']).'. See your transactions below.');
            go('booking',['id'=>$quote['id']]);
        case 'recover':
            $id=positive($_POST['id']??null);
            $offer=quotes()[$_POST['offer']??'']??null;
            if (($offer['type']??'')!=='recovery' || $offer['id']!==$id || ($_POST['ack']??'')!=='yes'
                || !in_array($_POST['decision']??'',['accepted','declined'],true)
                || !row("SELECT 1 FROM participants p JOIN bookings b USING(booking_id)
                    WHERE p.user_id=? AND p.booking_id=? AND p.recovery_fee=? AND b.recovery_arrangement=?",
                    [$uid,$id,$offer['fee'],$offer['arrangement']])) {
                throw new DomainException('Review and acknowledge the current offer before responding.');
            }
            callRoutine('sp_accept_recovery',[$id,$uid,(string)($_POST['decision']??'')]);
            flash('Recovery response recorded.'); go('booking',['id'=>$id]);
        case 'read':
            $notification=positive($_POST['id']??null);
            if (!row('SELECT 1 FROM notifications WHERE notification_id=? AND user_id=?',[$notification,$uid])) throw new DomainException('Notification unavailable.');
            rows('UPDATE notifications SET is_read=1 WHERE notification_id=? AND user_id=?',[$notification,$uid]);
            go('notifications');
        case 'profile':
            updateAccount($uid);
            flash('Profile updated.'); go('profile');
    }
    throw new DomainException('Unknown customer action.');
}

// Preview against one ledger snapshot. The procedure checks the same version under lock.
function cancellationReview(array $booking,int $uid): void
{
    $id=(int)$booking['booking_id'];
    $private=$booking['booking_type']==='private';
    $count=(int)($private?$booking['player_count']:$booking['spots']);
    echo '<details class="cancel-review"'.(isset($_GET['cancel'])?' open':'').'><summary>Cancel '.($private?'reservation':'spots').'</summary>';
    echo '<form method="get" class="stack">';
    hidden('id',$id); hidden('page','booking'); hidden('cancel',1);
    if (!$private) field('Spots to cancel (up to '.$count.')','spots','number',$_GET['spots']??$count,true,['max'=>$count]);
    cta('Review refund','btn btn-outline-danger'); echo '</form>';
    if (isset($_GET['cancel'])) {
        $spots=$private?$count:positive($_GET['spots']??null);
        if ($spots>$count) {
            echo '<p role="alert">You have '.e($count).' spots left. Choose a smaller number.</p></details>';
            return;
        }
        $left=$count-$spots;
        $terms=row("SELECT MAX(payment_id) last_payment,
            SUM(IF(transaction_type='refund',-amount,amount)) -
            ROUND(CAST(? AS DECIMAL(10,2))*CAST(? AS UNSIGNED)/CAST(? AS UNSIGNED),2) refund
            FROM payments WHERE booking_id=? AND user_id=? AND payment_status='successful'",
            [$booking['participant_fee']??0,$left,$count,$id,$uid]);
        if ($terms['refund']<=0) {
            emptyState('Refund unavailable. Contact the centre to check your payments.');
        } else {
            $message="Cancel $spots spot(s), keep $left and receive ".money($terms['refund']).' as a simulated refund?';
            $key=saveQuote('cancel',$terms+['id'=>$id,'spots'=>$spots]);
            echo '<p>'.e($message).'</p><form method="post" data-confirm="'.e($message).'">';
            hidden('csrf',token()); hidden('action','cancel'); hidden('quote',$key);
            cta('Confirm cancellation','btn btn-danger'); echo '</form>';
        }
    }
    echo '</details>';
}
