<?php
function myBookings(int $uid,string $status='',int $offset=0): array
{
    $query="SELECT d.booking_id,d.facility_name,d.sport_name,d.format_name,d.booking_type,
        d.start_datetime,d.end_datetime,d.player_count,d.status,d.total_amount,
        b.min_players,b.player_limit,b.upfront_price_per_player,b.final_price_per_player,b.settlement_status,
        v.joined_players,v.settlement_deadline,p.status participation_status,p.player_count my_spots,
        IF(p.status='active',p.participant_fee,NULL) my_share
        FROM vw_booking_details d JOIN bookings b USING(booking_id)
        LEFT JOIN vw_community_sessions v USING(booking_id)
        LEFT JOIN participants p ON p.booking_id=b.booking_id AND p.user_id=?
        WHERE (b.user_id=? OR p.participant_id IS NOT NULL)";
    $upcoming="b.end_datetime>NOW() AND b.status IN ('forming','confirmed','at_risk','pending_payment')
            AND (b.booking_type='private' OR COALESCE(p.status,'') IN ('active','pending_payment'))";
    if ($status==='upcoming') $query.=" AND ($upcoming)";
    elseif ($status==='history') $query.=" AND NOT ($upcoming)";
    elseif ($status!=='') throw new DomainException('Choose upcoming or past bookings.');
    $order=$status==='upcoming'?'ASC':'DESC';
    return rows($query." ORDER BY d.start_datetime $order,d.booking_id DESC LIMIT 26 OFFSET ?",[$uid,$uid,$offset]);
}
function customerBooking(int $id,int $uid): array
{
    $b=row("SELECT d.*,b.settlement_status,b.settled_at,
        (b.status IN ('confirmed','forming') AND b.start_datetime>NOW()+INTERVAL 2 HOUR) can_withdraw,
        p.status participation_status,p.player_count spots,p.participant_fee
        FROM vw_booking_details d JOIN bookings b USING(booking_id)
        LEFT JOIN participants p ON p.booking_id=b.booking_id AND p.user_id=?
        WHERE b.booking_id=? AND (b.user_id=? OR p.participant_id IS NOT NULL)",[$uid,$id,$uid]);
    if (!$b) throw new DomainException('Booking unavailable.');
    return $b;
}
function bookingStatus(array $b): string
{
    if ($b['status']!=='cancelled' && $b['participation_status']==='cancelled') return 'You left this game';
    if ($b['status']!=='forming') return label($b['status']);
    if (strtotime($b['start_datetime'])<=time()+5400) return 'Checking payments';
    return isset($b['joined_players']) && $b['joined_players']>=$b['player_count']?'Full · awaiting confirmation':'Finding players';
}
function bookingOutcome(array $b): void
{
    $id=(int)$b['booking_id'];
    $s=$b['booking_type']==='community'?row('SELECT * FROM vw_community_sessions WHERE booking_id=?',[$id]):null;
    echo '<p><strong class="tag">'.e(bookingStatus($b+($s??[]))).'</strong> · '.e(when($b['start_datetime'])).'–'.e(when($b['end_datetime'],'H:i')).' MYT</p>';
    if (!$s) { echo '<p>Private court · Whole rental '.money($b['total_amount']).'</p>';return; }
    if ($b['participation_status']!=='active') {
        echo '<p>You have no active spots. Check your booking for payment and refund history.</p>';return;
    }
    echo '<p>'.e($s['format_name']).' · Your spots: '.e($b['spots']).'</p>';
    if ($b['settlement_status']==='pending') {
        gameProgress($s);
        echo '<p>You paid '.money($b['participant_fee']).'.</p>';
        if (strtotime($s['settlement_deadline'])<=time()) {
            echo '<p>Registration is closed. Your game is awaiting a payment check. Contact the centre if confirmation is delayed.</p>';
        } else {
            echo '<p>At '.e(joinDeadline($s)).' we will confirm your game and refund any extra, or refund you in full if too few people join. Check Notifications for the result.</p>';
        }
    } elseif ($b['settlement_status']==='settled') {
        echo '<p>Final cost for your spots: <strong>'.money($b['participant_fee']).'</strong> · '.e($s['joined_players']).' paid spots overall.</p>';
    }
}
function bookingList(int $uid): void
{
    $status=$_GET['status']??'upcoming';
    $offset=positive($_GET['batch']??1)-1;
    $bookings=myBookings($uid,$status,$offset*25);
    $hasMore=count($bookings)>25;
    $bookings=array_slice($bookings,0,25);
    heading('MY BOOKINGS','Your court bookings and games','See what is coming up, review past games and manage payments. All times are in Malaysia time.');
    echo '<nav class="tabs mb-4" aria-label="Booking categories">';
    foreach (['upcoming'=>'Upcoming','history'=>'Past and cancelled'] as $value=>$name) {
        echo '<a'.($status===$value?' aria-current="page"':'').' href="'.e(url('my-bookings',['status'=>$value])).'">'.e($name).'</a>';
    }
    echo '</nav>';
    if (!$bookings) { emptyState('No bookings in this category.');linkTo('play','Explore Play','btn btn-ink'); }
    echo '<div class="flow-list">';
    foreach ($bookings as $b) {
        echo '<article class="panel spread booking-summary"><div><p class="eyebrow">Booking #'.e($b['booking_id']).' · '.e($b['sport_name']).' · '.e(label($b['booking_type'])).'</p><h2>'.e($b['facility_name']).'</h2><p>'.e(when($b['start_datetime'])).'–'.e(when($b['end_datetime'],'H:i')).'</p><span class="tag">'.e(bookingStatus($b)).'</span>';
        if ($b['settlement_status']==='pending' && $b['participation_status']==='active') echo ' '.e($b['joined_players']).' / '.e($b['player_limit']).' paid · Decision '.e(joinDeadline($b));
        echo '</div>'; linkTo('booking','View booking','btn btn-ink',['id'=>$b['booking_id']]); echo '</article>';
    }
    echo '</div>';
    if ($offset) linkTo('my-bookings','Previous','back-link',['status'=>$status,'batch'=>$offset]);
    if ($hasMore) linkTo('my-bookings','Next','back-link',['status'=>$status,'batch'=>$offset+2]);
}
function bookingDetail(int $id,int $uid): void
{
    $b=customerBooking($id,$uid);
    echo '<div class="customer-booking-detail">';
    linkTo('my-bookings','Back to My Bookings','back-link');
    heading('Booking #'.$id,$b['facility_name'],$b['sport_name'].' · '.label($b['booking_type']));
    echo '<div class="split booking-detail"><section class="panel booking-overview"><h2>Booking overview</h2>';
    bookingOutcome($b);
    if (canCancel($b)) {
        echo '<div class="booking-management"><h3>Manage booking</h3><p>Cancel before '.e(cutoff($b['start_datetime'])).' for a refund.</p>';
        cancellationReview($b,$uid);
        echo '</div>';
    } elseif (in_array($b['status'],['confirmed','forming'],true)) echo '<p>Cancellation is closed for this booking.</p>';
    echo '</section>';
    paymentList(rows('SELECT * FROM payments WHERE booking_id=? AND user_id=? ORDER BY payment_id DESC',[$id,$uid]));
    echo '</div></div>';
}
function paymentList(array $payments, bool $full=false): void
{
    echo '<section class="panel payment-history"><h2>Payments and refunds</h2><p class="muted">View your payment and refund records. Transactions are simulated.</p>';
    if ($full && $payments) echo '<p class="payment-record-count">'.count($payments).' recent transactions</p>';
    if (!$payments) emptyState('No transactions yet.');
    foreach ($payments as $p) {
        echo '<div class="ledger-row"><div class="ledger-info"><span class="ledger-icon" aria-hidden="true">'.icon($p['transaction_type']==='refund'?'undo-2':'credit-card').'</span><div class="ledger-copy"><strong>'.e($p['transaction_type']==='initial'?'Booking payment':label($p['transaction_type'])).'</strong><small>'.e(when($p['payment_date'])).' MYT · Booking #'.e($p['booking_id']).'</small>';
        echo '<small class="transaction-reference">'.e($p['transaction_reference']).'</small>';
        echo '</div></div><div class="ledger-amount"><strong>'.money($p['amount']).'</strong>'.badge($p['payment_status']).'</div><div class="ledger-actions">';
        linkTo('receipt','View receipt','btn btn-lime',['id'=>$p['payment_id']]);
        echo '</div></div>';
    }
    echo '</section>';
}
function customerPage(string $page,array $user): void
{
    $uid=(int)$user['user_id'];
    switch ($page) {
        case 'my-bookings': bookingList($uid); break;
        case 'booking': bookingDetail(positive($_GET['id']??null),$uid); break;
        case 'checkout': checkoutPage($uid); break;
        case 'book': bookPage(); break;
        case 'join': joinPage(positive($_GET['id']??null)); break;
        case 'payments':
            heading('MY ACCOUNT','Payments','Track your booking payments, refunds and receipts.');
            paymentList(rows("SELECT * FROM payments WHERE user_id=? ORDER BY payment_date DESC,payment_id DESC LIMIT 200",[$uid]),true);
            break;
        case 'receipt':
            $p=row('SELECT p.*,f.facility_name,o.transaction_reference original FROM payments p LEFT JOIN payments o ON o.payment_id=p.original_payment_id AND o.user_id=p.user_id AND o.booking_id=p.booking_id JOIN bookings b ON b.booking_id=p.booking_id JOIN facilities f USING(facility_id) WHERE p.payment_id=? AND p.user_id=?',[positive($_GET['id']??null),$uid]);
            if (!$p) throw new DomainException('Receipt unavailable.');
            echo '<div class="wizard receipt-page">';
            heading('PAYMENT RECORD','Receipt','View or print your transaction record.');
            echo '<article class="panel receipt-panel"><header class="receipt-head"><div><span class="receipt-brand">ArenaOS</span><h2>'.e($p['transaction_type']==='refund'?'Refund receipt':'Payment receipt').'</h2></div>'.badge($p['payment_status']).'</header><div class="receipt-total"><span>Transaction amount</span><strong>'.money($p['amount']).'</strong></div><dl class="receipt-details"><dt>Facility</dt><dd>'.e($p['facility_name']).'</dd><dt>Booking reference</dt><dd>#'.e($p['booking_id']).'</dd><dt>Transaction date</dt><dd>'.e(when($p['payment_date'])).' MYT</dd><dt>Transaction type</dt><dd>'.e(label($p['transaction_type'])).'</dd><dt>Transaction reference</dt><dd>'.e($p['transaction_reference']).'</dd>';
            if ($p['original']) echo '<dt>Original transaction</dt><dd>'.e($p['original']).'</dd>';
            echo '</dl><p class="receipt-notice">Payments and refunds are simulated; no real money is transferred.</p></article><div class="receipt-actions">';
            linkTo('booking','View booking','btn btn-outline-secondary',['id'=>$p['booking_id']]);
            if ($p['original']) linkTo('receipt','Original receipt','btn btn-outline-secondary',['id'=>$p['original_payment_id']]);
            echo '<button type="button" data-print class="btn btn-lime">'.icon('printer').' Print receipt</button></div></div>'; break;
        case 'notifications': notificationList($uid); break;
        case 'profile': accountSettings($user); break;
    }
}
function customerAction(string $action,int $uid): never
{
    switch ($action) {
        case 'confirm':
            if (($_POST['consent']??'')!=='yes') throw new DomainException('Review the terms and confirm the simulated payment.');
            confirmQuote($uid);
        case 'cancel':
            $result=cancelWithQuote($uid,(string)($_POST['quote']??''));
            flash('Cancellation complete. Simulated refund of '.money($result['refund']).'.');
            go('booking',['id'=>$result['booking_id']]);
        case 'read':
            markRead($uid,positive($_POST['id']??null));
            flash('Notification marked as read.');go('notifications');
        case 'profile':
            updateAccount($uid);
            flash('Profile updated.'); go('profile');
    }
    throw new DomainException('Unknown customer action.');
}
