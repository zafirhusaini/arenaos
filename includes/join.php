<?php
function joinPage(int $id): void
{
    echo '<div class="wizard join-wizard">';
    linkTo('community','Back to games','back-link',array_intersect_key($_GET,['sport'=>1,'date'=>1]));
    $s=row('SELECT * FROM vw_community_sessions WHERE booking_id=? AND '.JOINABLE,[$id]);
    if (alreadyJoined($id)) {
        heading('My games','You already have spots in this game');
        linkTo('booking','View booking','btn btn-ink',['id'=>$id]);
    } elseif (!$s) {
        heading('Find a game','This game is no longer available','It may be full or registration may have closed.');
        linkTo('community','Find another game','btn btn-ink');
    } else {
        heading('Join a game',$s['sport_name'].' · '.$s['format_name'],'Join other players and share the court rental.');
        echo '<div class="join-layout"><section class="panel join-details"><h2>Game details</h2><div class="join-facts"><span>'.icon('map-pin').e($s['facility_name']).'</span><span>'.icon('calendar-days').e(when($s['start_datetime'])).'–'.e(when($s['end_datetime'],'H:i')).' MYT</span></div><div class="join-progress"><h3>Player availability</h3>';
        gameProgress($s);
        echo '</div><div class="join-policy">'.icon('info').'<div><strong>Join before '.e(joinDeadline($s)).'</strong><p>If too few players join, everyone gets a full refund.</p></div></div></section><section class="panel join-panel"><h2>Reserve your spots</h2>';
        priceRange($s);
        $spots=positive($_GET['spots']??1);
        if (isset($_GET['review']) && $spots<=$s['remaining_spots']) {
            $key=saveQuote('join',['id'=>$id,'spots'=>$spots,'fee'=>joinFee($s,$spots)]);
            go('checkout',['quote'=>$key]);
        }
        if ($spots>$s['remaining_spots']) echo '<p role="alert">Choose fewer spots. Only '.e($s['remaining_spots']).' left.</p>';
        echo '<form method="get" class="stack join-form"><p class="muted">One spot per person, including you and any guests.</p>';
        hidden('id',$id); hidden('review',1);
        field('Spots, including you','spots','number',min($spots,$s['remaining_spots']),true,['min'=>1,'max'=>$s['remaining_spots'],'step'=>1]);
        echo '<small>Next, check the price and payment terms before you confirm.</small>';
        cta('Review booking','btn btn-lime');
        echo '</form></section></div>';
    }
    echo '</div>';
}
