<?php
function joinPage(int $id): void
{
    echo '<div class="wizard">';
    linkTo('community','Back to games','back-link',array_intersect_key($_GET,['sport'=>1,'date'=>1]));
    $s=row('SELECT * FROM vw_community_sessions WHERE booking_id=? AND '.JOINABLE,[$id]);
    if (alreadyJoined($id)) {
        heading('My games','You already have spots in this game');
        linkTo('booking','View booking','btn btn-ink',['id'=>$id]);
    } elseif (!$s) {
        heading('Find a game','This game is no longer available','It may be full or registration may have closed.');
        linkTo('community','Find another game','btn btn-ink');
    } else {
        heading('Join a game',$s['sport_name'].' · '.$s['format_name'],$s['facility_name'].' · '.when($s['start_datetime']).'–'.when($s['end_datetime'],'H:i').' MYT');
        echo '<div class="panel stack join-panel"><p class="muted">One spot is for one person. Include yourself and any guests when choosing your spots.</p>';
        gameProgress($s);
        echo '<p>Join before '.e(joinDeadline($s)).'. If too few players join, everyone gets a full refund.</p>';
        priceRange($s);
        $spots=positive($_GET['spots']??1);
        if (isset($_GET['review']) && $spots<=$s['remaining_spots']) {
            $key=saveQuote('join',['id'=>$id,'spots'=>$spots,'fee'=>joinFee($s,$spots)]);
            go('checkout',['quote'=>$key]);
        }
        if ($spots>$s['remaining_spots']) echo '<p role="alert">Choose fewer spots. Only '.e($s['remaining_spots']).' left.</p>';
        echo '<form method="get" class="stack join-form">';
        hidden('id',$id); hidden('review',1);
        field('Spots, including you','spots','number',min($spots,$s['remaining_spots']),true,['max'=>$s['remaining_spots']]);
        echo '<small>Next, check the price and payment terms before you confirm.</small>';
        cta('Review booking','btn btn-ink');
        echo '</form></div>';
    }
    echo '</div>';
}
