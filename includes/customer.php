<?php
function myBookings(int $uid, string $status = ''): array
{
    $query="SELECT d.* FROM vw_booking_details d JOIN bookings b USING(booking_id)
        WHERE (b.user_id=? OR EXISTS(SELECT 1 FROM participants p WHERE p.booking_id=b.booking_id AND p.user_id=?))";
    $args=[$uid,$uid];
    if ($status==='upcoming') $query.=" AND b.start_datetime>NOW() AND b.status IN ('forming','confirmed','at_risk')";
    elseif ($status==='recovery') $query.=" AND b.recovery_status IN ('player_search','financial_offer','recovered','failed')";
    elseif ($status!=='') { $query.=' AND b.status=?'; $args[]=$status; }
    return rows($query.' ORDER BY d.start_datetime DESC LIMIT 100',$args);
}
function bookingTable(array $bookings): void
{
    table(['Booking','Facility','Session','Status','Rental'],array_map(static fn($b)=>[
        '<a href="'.e(url(($_GET['page']??'')==='admin-bookings'?'admin-bookings':'booking',['id'=>$b['booking_id']])).'">#'.e($b['booking_id']).'</a>',
        e($b['facility_name']),e(when($b['start_datetime'])),badge($b['status']),money($b['total_amount'])
    ],$bookings));
}
function customerPage(string $page, array $user): void
{
    $uid=(int)$user['user_id'];
    switch ($page) {
        case 'dashboard':
            heading('CUSTOMER PORTAL','Welcome, '.$user['full_name'],'Manage your court bookings and community games.');
            echo '<div class="actions">'; linkTo('book','Book a Court','btn btn-lime'); linkTo('community','Find a Game','btn btn-ink'); linkTo('book','Create a game','btn btn-ink',['type'=>'community']); echo '</div>';
            echo '<h2>Upcoming bookings</h2>'; bookingTable(myBookings($uid,'upcoming'));
            echo '<h2>Recent notifications</h2>'; notificationList($uid,4);
            $recommendations=rows('SELECT * FROM vw_community_sessions WHERE '.JOINABLE." ORDER BY recovery_status='player_search' DESC,start_datetime LIMIT 2");
            if ($recommendations) {
                echo '<h2>Open community games</h2><div class="card-grid">';
                foreach ($recommendations as $session) sessionCard($session);
                echo '</div>';
            }
            $summary=row("SELECT COALESCE(SUM(IF(transaction_type='refund',-amount,amount)),0) AS net FROM payments WHERE user_id=? AND payment_status='successful'",[$uid]);
            echo '<div class="panel"><h2>Net simulated payments</h2><p>'.money($summary['net']).'</p>'; linkTo('payments','View transactions'); echo '</div>';
            break;
        case 'my-bookings':
            heading('CUSTOMER PORTAL','My bookings');
            echo '<form method="get" class="panel filter-grid">'; hidden('page','my-bookings');
            selectField('Status','status',[''=>'All','upcoming'=>'Upcoming','forming'=>'Forming','confirmed'=>'Confirmed','at_risk'=>'At risk','recovery'=>'Recovery','completed'=>'Completed','cancelled'=>'Cancelled','expired'=>'Expired'],$_GET['status']??''); cta('Apply','btn btn-ink'); echo '</form>';
            bookingTable(myBookings($uid,(string)($_GET['status']??''))); break;
        case 'booking': bookingDetail(positive($_GET['id']??null),$uid); break;
        case 'book': bookPage(); break;
        case 'join': joinPage(positive($_GET['id']??null)); break;
        case 'payments':
            heading('SIMULATED TRANSACTIONS','Payments');
            paymentsTable(rows("SELECT * FROM payments WHERE user_id=? ORDER BY payment_date DESC,payment_id DESC LIMIT 200",[$uid]),true);
            break;
        case 'receipt':
            $p=row('SELECT p.*,f.facility_name FROM payments p JOIN bookings b USING(booking_id) JOIN facilities f USING(facility_id) WHERE p.payment_id=? AND p.user_id=?',[positive($_GET['id']??null),$uid]);
            if (!$p) throw new DomainException('Receipt unavailable.');
            heading('SIMULATED TRANSACTION','Receipt '.$p['transaction_reference']);
            echo '<div class="panel"><p>'.e($p['facility_name']).' · Booking #'.e($p['booking_id']).'</p><p>'.e(when($p['payment_date'],'j M Y, g:i A')).'</p><p>'.e(label($p['transaction_type'])).' · '.money($p['amount']).' '.badge($p['payment_status']).'</p><button type="button" data-print class="btn btn-ink">Print receipt</button></div>';
            break;
        case 'notifications': heading('CUSTOMER PORTAL','Notifications'); notificationList($uid,100); break;
        case 'profile':
            heading('CUSTOMER PORTAL','Profile');
            echo '<div class="panel narrow">'; formOpen('profile','stack');
            field('Full name','name','text',$user['full_name']); field('Email','email','email',$user['email']);
            field('Phone','phone','tel',$user['phone'],false); field('Current password','password','password');
            field('New password (optional, 12 characters minimum)','new_password','password','',false);
            cta('Save profile'); echo '</form></div>'; break;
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
    echo '<div class="panel"><p>'.badge($b['status']).' '.e(label($b['booking_type'])).' · '.e($b['format_name']).'</p><p>Agreed rental '.money($b['total_amount']).'</p>';
    if ($b['booking_type']==='community') {
        $session=row('SELECT * FROM vw_community_sessions WHERE booking_id=?',[$id]);
        if ($session) echo '<p>'.e($session['joined_players']).' of '.e($session['target_players']).' spots filled</p>';
        if ($b['participation_status']) echo '<p>Your participation '.badge($b['participation_status']).' · '.e($b['spots']).' spot(s)</p>';
    }
    $beforeCutoff=new DateTimeImmutable($b['start_datetime'])>new DateTimeImmutable('+2 hours');
    if ($beforeCutoff && in_array($b['status'],['forming','confirmed','at_risk'],true) && ($b['booking_type']==='private' || $b['participation_status']==='active')) {
        $key=saveQuote('cancel',['id'=>$id]);
        echo '<form method="post" class="stack" data-confirm="Cancel the selected reservation or spots?">';
        hidden('csrf',token()); hidden('action','cancel'); hidden('quote',$key);
        if ($b['booking_type']==='community') field('Number of spots to cancel','spots','number',$b['spots']);
        cta('Cancel reservation or spots','btn btn-outline-danger'); echo '</form>';
    }
    echo '</div>';
    if ($b['recovery_status']==='financial_offer' && $b['recovery_arrangement'] && $b['participation_status']==='active') {
        $deadline=(new DateTimeImmutable($b['start_datetime']))->modify('-1 hour');
        echo '<section class="panel"><h2>Recovery offer</h2><dl><dt>Original format</dt><dd>'.e($b['format_name']).'</dd><dt>Proposed arrangement</dt><dd>'.e($b['recovery_arrangement']).'</dd><dt>Original contribution</dt><dd>'.money($b['participant_fee']).'</dd><dt>Additional payment</dt><dd>'.money($b['recovery_fee']).'</dd><dt>Revised contribution</dt><dd>'.money($b['participant_fee']+$b['recovery_fee']).'</dd><dt>Response deadline</dt><dd>'.e($deadline->format('j M, g:i A')).'</dd></dl>';
        echo '<p>If anyone declines or misses the deadline, the system cancels the session and refunds eligible payments when recovery runs.</p>';
        if ($b['recovery_decision']==='pending' && $deadline>new DateTimeImmutable()) {
            formOpen('recover','actions'); hidden('id',$id);
            echo '<button class="btn btn-lime" name="decision" value="accepted">Accept and pay</button><button class="btn btn-outline-danger" name="decision" value="declined">Decline</button></form>';
        } else echo badge($b['recovery_decision']);
        echo '</section>';
    }
    echo '<h2>Your simulated transactions</h2>';
    paymentsTable(rows('SELECT * FROM payments WHERE booking_id=? AND user_id=? ORDER BY payment_id DESC',[$id,$uid]),true);
}
function paymentsTable(array $payments,bool $receipts): void
{
    table(['Reference','Booking','Date','Type','Amount','Status'],array_map(static fn($p)=>[
        $receipts?'<a href="'.e(url('receipt',['id'=>$p['payment_id']])).'">'.e($p['transaction_reference']).'</a>':e($p['transaction_reference']),
        '#'.e($p['booking_id']),e(when($p['payment_date'],'j M Y')),e(label($p['transaction_type'])),money($p['amount']),badge($p['payment_status'])
    ],$payments));
}
function notificationList(int $uid,int $limit): void
{
    $alerts=rows('SELECT * FROM notifications WHERE user_id=? ORDER BY is_read,sent_at DESC,notification_id DESC LIMIT '.$limit,[$uid]);
    if (!$alerts) { emptyState('You are all caught up.'); return; }
    foreach ($alerts as $n) {
        echo '<article class="panel notification"><div><p>'.e($n['message']).'</p><small class="muted">'.e(when($n['sent_at'])).'</small> · ';
        linkTo('booking','View booking','',['id'=>$n['booking_id']]); echo '</div>';
        if (!$n['is_read']) { formOpen('read'); hidden('id',$n['notification_id']); cta('Mark read','btn btn-ink'); echo '</form>'; }
        echo '</article>';
    }
}
function customerAction(string $action,int $uid): void
{
    switch ($action) {
        case 'confirm': confirmQuote($uid);
        case 'cancel':
            $key=(string)($_POST['quote']??'');
            $quote=quotes()[$key]??null;
            if (!$quote || $quote['type']!=='cancel') throw new DomainException('The cancellation form expired. Reload the booking.');
            $spots=isset($_POST['spots'])?positive($_POST['spots']):null;
            callRoutine('sp_cancel_booking',[$quote['id'],$uid,$spots,$key]);
            flash('Cancellation processed. Review your transactions for refunds.');
            go('booking',['id'=>$quote['id']]);
        case 'recover':
            $id=positive($_POST['id']??null);
            callRoutine('sp_accept_recovery',[$id,$uid,(string)($_POST['decision']??'')]);
            flash('Recovery response recorded.'); go('booking',['id'=>$id]);
        case 'read':
            rows('UPDATE notifications SET is_read=1 WHERE notification_id=? AND user_id=?',[positive($_POST['id']??null),$uid]);
            go('notifications');
        case 'profile':
            $name=trim((string)($_POST['name']??'')); $email=strtolower(trim((string)($_POST['email']??'')));
            $phone=trim((string)($_POST['phone']??'')); $new=(string)($_POST['new_password']??'');
            if (!$name || strlen($name)>100 || !filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>150 || strlen($phone)>20 || ($new!=='' && (strlen($new)<12 || strlen($new)>72 || str_contains($new,"\0")))) throw new DomainException('Check the profile fields and password length.');
            $current=row('SELECT password_hash FROM users WHERE user_id=?',[$uid])['password_hash'];
            if (!password_verify((string)($_POST['password']??''),$current)) throw new DomainException('Current password is incorrect.');
            rows('UPDATE users SET full_name=?,email=?,phone=?,password_hash=? WHERE user_id=?',[$name,$email,$phone?:null,$new!==''?password_hash($new,PASSWORD_DEFAULT):$current,$uid]);
            if ($new!=='') session_regenerate_id(true);
            flash('Profile updated.'); go('profile');
    }
    throw new DomainException('Unknown customer action.');
}
