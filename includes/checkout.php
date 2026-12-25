<?php
function cutoff(string $start): string
{
    return when((new DateTimeImmutable($start))->modify('-2 hours')->format('Y-m-d H:i:s')).' MYT';
}

function checkoutRecovery(bool $expired): void
{
    echo '<section class="panel checkout-recovery" aria-labelledby="checkout-recovery-title"><div class="recovery-symbol">'.icon($expired?'clock':'refresh-cw').'</div><p class="eyebrow">Checkout</p><h1 id="checkout-recovery-title">'.($expired?'Your booking session has expired':'Your selection has changed').'</h1><p class="recovery-copy">'.($expired?'Your selection is no longer held. You can choose a new time or game.':'The price or availability may have changed. Choose an available court or game to continue.').'</p><div class="recovery-note">'.icon('info').'<p>Already tried to pay? Check My Bookings before making another reservation.</p></div><div class="recovery-actions">';
    linkTo('play','Return to Play','btn btn-lime');
    linkTo('my-bookings','My Bookings','btn btn-outline-secondary');
    echo '</div></section>';
}

function checkoutPage(int $uid): void
{
    $key=(string)($_GET['quote']??'');
    $paid=row("SELECT payment_id,booking_id,amount FROM payments WHERE user_id=? AND transaction_reference=? AND payment_status='successful'",[$uid,$key]);
    echo '<div class="wizard checkout-wizard">';
    if ($paid) {
        $b=customerBooking((int)$paid['booking_id'],$uid);
        echo '<section class="panel payment-result"><div class="payment-result-icon">'.icon('check-circle').'</div><div><p class="eyebrow">Payment confirmation</p><h1>Payment successful</h1><p>Booking #'.e($paid['booking_id']).' · Payment recorded</p></div><div class="payment-result-amount"><small>Amount paid</small><strong>'.money($paid['amount']).'</strong></div></section>';
        echo '<div class="payment-result-layout"><section class="panel payment-result-booking"><h2>Booking details</h2><h3>'.e($b['facility_name']).'</h3>';
        bookingOutcome($b);
        echo '</section><section class="panel payment-result-next"><h2>What’s next?</h2><p>View your booking and keep track of any game or refund updates.</p>';
        linkTo('booking','View booking','btn btn-lime',['id'=>$paid['booking_id']]);
        linkTo('receipt','View receipt','btn btn-outline-secondary',['id'=>$paid['payment_id']]);
        linkTo('notifications','View notifications','btn btn-outline-secondary');
        echo '<small>Payment is simulated; no real money was transferred.</small></section></div></div>';return;
    }
    $q=quotes()[$key]??null;
    if (($q['version']??0)!==5 || $q['owner']!==$uid || !in_array($q['type'],['create','join'],true)) {
        checkoutRecovery(true);
        echo '</div>';return;
    }
    $joining=$q['type']==='join';
    if ($joining) {
        linkTo('join','Change spots','back-link',['id'=>$q['id'],'spots'=>$q['spots']]);
        $s=row('SELECT * FROM vw_community_sessions WHERE booking_id=? AND '.JOINABLE,[$q['id']]);
        $valid=$s && !alreadyJoined($q['id']) && $q['spots']<=$s['remaining_spots'] && joinFee($s,$q['spots'])===$q['fee'];
    } else {
        linkTo('book','Change court','back-link',$q['back']??['type'=>$q['booking_type']]);
        $input=['sport'=>$q['sport_id'],'facility'=>$q['facility_id'],'format'=>$q['format'],'limit'=>$q['target'],
            'type'=>$q['booking_type'],'date'=>substr($q['start'],0,10),'start'=>substr($q['start'],11,5),
            'end'=>substr($q['end'],11,5),'spots'=>$q['spots']];
        try { $fresh=bookingQuote($input)[0]??null; } catch (DomainException) { $fresh=null; }
        $valid=$fresh && !array_diff_assoc(array_intersect_key($q,array_flip(['facility_id','minimum','target','amount','share','format_name'])),$fresh);
        $s=$q+['start_datetime'=>$q['start'],'end_datetime'=>$q['end'],'total_amount'=>$q['amount'],
            'min_players'=>$q['minimum'],'target_players'=>$q['target'],
            'settlement_deadline'=>(new DateTimeImmutable($q['start']))->modify('-90 minutes')->format('Y-m-d H:i:s')];
    }
    if (!$valid) {
        checkoutRecovery(false); echo '</div>';return;
    }
    $shared=$joining || $q['booking_type']==='community';
    $due=$joining?$q['fee']:$q['share'];
    if (!$joining) bookingProgress(4,$shared);
    heading($shared?'Community game':'Private court','Review and pay',$s['sport_name'].' · '.$s['facility_name']);
    echo '<div class="checkout-layout"><section class="panel stack checkout-review"><h2 class="checkout-section-title">Booking summary</h2><dl><dt>When</dt><dd>'.e(when($s['start_datetime'])).'–'.e(when($s['end_datetime'],'H:i')).' MYT</dd><dt>Whole court</dt><dd>'.money($s['total_amount']).'</dd>';
    if ($shared) {
        echo '<dt>Game</dt><dd>'.e($s['format_name']).' · '.e($s['min_players']).' minimum · '.e($s['target_players']).' limit</dd><dt>Your spots</dt><dd>'.e($q['spots']).' × '.money($s['upfront_price_per_player']).'</dd></dl>';
        if ($joining) gameProgress($s);
        priceRange($s);
        echo '<p>At '.e(joinDeadline($s)).' we split the rental across paid spots and refund any difference. Too few players? You get a full refund. You never pay extra.</p>';
    } else echo '<dt>Capacity</dt><dd>'.e($q['max_capacity']).' people</dd></dl>';
    echo '<p>'.(strtotime($s['start_datetime'])>time()+7200
        ?($shared?'Withdraw your own spots':'Cancel the whole booking').' before '.e(cutoff($s['start_datetime'])).' for a refund. No cancellations after that.'
        :'The cancellation deadline has passed. You cannot cancel after payment.').'</p>';
    echo '</section><section class="panel stack checkout-payment"><h2>Payment details</h2><div class="checkout-total" role="group" aria-label="Payment amount"><strong>Amount due now</strong><div class="price">'.money($due).'</div><small>'.($shared?'This covers your reserved spots. You will never pay extra for this game.':'This covers the full court rental.').'</small></div>';
    formOpen('confirm','stack'); hidden('quote',$key);
    echo '<label class="consent"><input type="checkbox" name="consent" value="yes" required> I have reviewed the booking, price and cancellation terms. I understand this is a simulated payment and no real money will be taken.</label>';
    cta('Pay '.money($due),'btn btn-lime');
    echo '</form><small>Price valid until '.e(date('H:i:s',$q['expires'])).' MYT, subject to availability. If interrupted, check My Bookings before retrying.</small></section></div></div>';
}
