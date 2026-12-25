<?php
function canCancel(array $b): bool
{
    return $b['can_withdraw'] && ($b['booking_type']==='private'
        || ($b['settlement_status']==='pending' && $b['participation_status']==='active'));
}

// Preview against one ledger snapshot. The procedure checks the version again under lock.
function cancellationQuote(array $b,int $uid,int $spots): array
{
    $private=$b['booking_type']==='private';
    $count=$private?1:(int)$b['spots'];
    if (!canCancel($b) || $spots<1 || $spots>$count) throw new DomainException('Check your remaining spots and the cancellation deadline.');
    $left=$count-$spots;
    $id=(int)$b['booking_id'];
    $terms=row("SELECT MAX(payment_id) last_payment,
        SUM(IF(transaction_type='refund',-amount,amount)) -
        ROUND(CAST(? AS DECIMAL(10,2))*CAST(? AS UNSIGNED)/CAST(? AS UNSIGNED),2) refund
        FROM payments WHERE booking_id=? AND user_id=? AND payment_status='successful'",
        [$b['participant_fee']??0,$left,$count,$id,$uid]);
    if ($terms['refund']<=0) throw new DomainException('Refund unavailable. Contact the centre to check your payments.');
    $message=$private?'Cancel the whole reservation and release the court.':
        ($left?"Give up $spots and keep $left of your spots.":'Leave this game. Other players keep their spots. If nobody remains, the court is released.');
    return ['refund'=>$terms['refund'],'consequence'=>$message,'quote'=>saveQuote('cancel',$terms+['id'=>$id,'spots'=>$spots])];
}
function cancelWithQuote(int $uid,string $key): array
{
    $q=quotes()[$key]??null;
    if (($q['version']??0)!==5 || $q['owner']!==$uid || $q['type']!=='cancel') throw new DomainException('Review your refund again. This form has expired.');
    callRoutine('sp_cancel_booking',[$q['id'],$uid,$q['spots'],$key,$q['last_payment'],$q['refund']]);
    return ['booking_id'=>$q['id'],'refund'=>$q['refund']];
}
function cancellationReview(array $b,int $uid): void
{
    $private=$b['booking_type']==='private';
    $count=$private?1:(int)$b['spots'];
    echo '<details id="withdraw"'.(isset($_GET['cancel'])?' open':'').'><summary class="btn btn-outline-secondary withdraw-toggle">'.($private?'Cancel booking':'Leave game or withdraw spots').'</summary>';
    echo '<form method="get" action="#withdraw" class="stack">';
    hidden('id',$b['booking_id']); hidden('cancel',1);
    if (!$private && $count>1) field('Spots to withdraw (up to '.$count.')','spots','number',$_GET['spots']??$count,true,['max'=>$count]);
    cta('Review refund','btn btn-outline-secondary'); echo '</form>';
    if (isset($_GET['cancel'])) {
        try {
            $review=cancellationQuote($b,$uid,positive($_GET['spots']??1));
            formOpen('cancel','stack mt-3');
            echo '<p>'.e($review['consequence']).' Simulated refund to your original payment: <strong>'.money($review['refund']).'</strong>.</p>';
            hidden('quote',$review['quote']);
            cta($private?'Confirm cancellation':'Confirm withdrawal','btn btn-danger'); echo '</form>';
        } catch (DomainException $ex) { echo '<p role="alert">'.e($ex->getMessage()).'</p>'; }
    }
    echo '</details>';
}
