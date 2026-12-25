<?php
function availableTimes(array $courts,string $date,int $duration,bool $shared): array
{
    $now=new DateTimeImmutable();
    $earliest=$now->modify($shared?'+3 hours':'+15 minutes');
    $latest=$now->modify($shared?'+7 days':'+14 days');
    $busy=[];
    foreach (rows("SELECT facility_id,TIME(start_datetime) begins,TIME(end_datetime) ends FROM bookings
        WHERE start_datetime>=? AND start_datetime<DATE_ADD(?,INTERVAL 1 DAY)
        AND (status IN ('confirmed','forming','at_risk') OR (status='pending_payment' AND payment_expiry_at>NOW()))",[$date,$date]) as $period) {
        $busy[$period['facility_id']][]=$period;
    }
    $times=[];
    foreach ($courts as $court) {
        $open=bookingTime($date,substr($court['opening_time'],0,5));
        $close=bookingTime($date,substr($court['closing_time'],0,5));
        $first=$open->setTime((int)$open->format('H'),0);
        if ($first<$open) $first=$first->modify('+1 hour');
        for ($time=$first;$time<$close;$time=$time->modify('+1 hour')) {
            $end=$time->modify("+$duration minutes");
            $key=$time->format('H:i');
            if (!array_key_exists($key,$times)) $times[$key]=null;
            if ($time<$earliest || $time>$latest || $end>$close) continue;
            foreach ($busy[$court['facility_id']]??[] as $period) {
                if ($time->format('H:i:s')<$period['ends'] && $end->format('H:i:s')>$period['begins']) continue 2;
            }
            $key=$time->format('H:i');
            rows('CALL sp_calculate_price(?,?,?,@total)',[$court['facility_id'],$time->format('Y-m-d H:i:s'),$end->format('Y-m-d H:i:s')]);
            $price=row('SELECT @total AS amount')['amount'];
            $peak=max(0,min($end->getTimestamp(),bookingTime($date,substr($court['peak_end'],0,5))->getTimestamp())-max($time->getTimestamp(),bookingTime($date,substr($court['peak_start'],0,5))->getTimestamp()));
            $band=$peak===0?'Off-peak':($peak>=($duration*60)?'Peak':'Mixed');
            if (!isset($times[$key]) || $price<$times[$key]['price']) $times[$key]=['price'=>$price,'band'=>$band];
        }
    }
    ksort($times);
    return $times;
}

function bookingProgress(int $step,bool $community): void
{
    $labels=['Sport','Schedule','Court','Review & Pay'];
    echo '<nav class="booking-progress" aria-label="'.($community?'Create a game':'Book a court').' progress"><ol>';
    foreach ($labels as $number=>$label) {
        $index=$number+1;
        $state=$index===$step?'current':($index<$step?'complete':'upcoming');
        echo '<li class="step-'.e($state).'"'.($index===$step?' aria-current="step"':'').'><span class="step-count">'.($index<$step?icon('check'):e($index)).'</span><span>'.e($label).'</span></li>';
    }
    echo '</ol></nav>';
}

function bookPage(): void
{
    $type=$_GET['type']??'private';
    if (!in_array($type,['private','community'],true)) throw new DomainException('Choose how to play.');
    $shared=$type==='community';
    $title=$shared?'Create a game':'Book a court';
    $args=['type'=>$type];
    $sport=isset($_GET['sport'])?positive($_GET['sport']):0;
    if (!$sport) {
        linkTo('play','Back to Play','back-link');
        bookingProgress(1,$shared);
        heading($title,'Choose a sport','Step 1 of 4 · Rates shown are for the whole court.');
        sportTiles('book',$args);
        return;
    }
    $args['sport']=$sport;
    $name=array_column(sports(),'sport_name','sport_id')[$sport]??null;
    if (!$name) throw new DomainException('This sport is no longer available.');
    $preferred=($_GET['facility']??'')!==''?positive($_GET['facility']):0;
    if ($preferred) $args['facility']=$preferred;
    $courts=rows("SELECT * FROM facilities WHERE sport_id=? AND status='active' AND booking_mode IN ('both',?) AND (?=0 OR facility_id=?)",[$sport,$type,$preferred,$preferred]);
    echo '<div class="wizard">';
    linkTo('book','Change sport','back-link',['type'=>$type]);
    $step=$_GET['step']??'date';
    $date=$_GET['date']??date('Y-m-d',strtotime('+1 day'));
    bookingTime($date,'00:00');
    if ($date<date('Y-m-d') || $date>date('Y-m-d',strtotime($shared?'+7 days':'+14 days'))) throw new DomainException('Choose a date within the booking window.');
    $duration=positive($_GET['duration']??60);
    $durations=[60=>'1 hour',120=>'2 hours',180=>'3 hours'];
    if (!isset($durations[$duration])) throw new DomainException('Choose a listed duration.');
    $ceiling=$courts?max(array_column($courts,'max_capacity')):0;
    $formats=$shared?rows("SELECT * FROM game_formats WHERE sport_id=? AND status='active' AND min_players<=LEAST(target_players,?) ORDER BY min_players",[$sport,$ceiling]):[];
    if (!$courts || ($shared && !$formats)) {
        heading($title,'No eligible courts','This selection cannot accommodate a game. Try another court or sport.');
        linkTo('play','Back to Play','btn btn-ink');echo '</div>';return;
    }
    if ($shared) {
        $formatId=positive($_GET['format']??$formats[0]['format_id']);
        $format=array_column($formats,null,'format_id')[$formatId]??null;
        if (!$format) throw new DomainException('This format needs a larger court. Choose another format.');
        [$min,$low,$max]=gameLimits($courts,$format);
    }
    $limit=$shared?positive($_GET['limit']??$max):1;
    $spots=$shared?positive($_GET['spots']??1):1;
    $start=$_GET['start']??'';
    if (in_array($step,['date','time','schedule'],true)) {
        bookingProgress(2,$shared);
        heading($title,'Choose your session',$name.' · '.($shared?'Book 3 hours to 7 days ahead.':'Book 15 minutes to 14 days ahead.'));
        if ($preferred) { echo '<p>'.e($courts[0]['facility_name']).' · ';linkTo('book','Compare all courts','',array_diff_key($args,['facility'=>1]));echo '</p>'; }
        echo '<form method="get" class="panel stack schedule-form">';
        foreach ($args as $key=>$value) hidden($key,$value);
        if ($shared) {
            echo '<fieldset><legend>Game format</legend><div class="format-options">';
            foreach ($formats as $g) {
                [$gmin,$glow,$gmax]=gameLimits($courts,$g);
                echo '<label><input type="radio" name="format" value="'.e($g['format_id']).'"'.($formatId==$g['format_id']?' checked':'').'><span><strong>'.e($g['format_name']).'</strong><small>'.e($gmin).' paid spots needed · Up to '.e($gmax).' players</small></span></label>';
            }
            echo '</div></fieldset><p class="muted">Your game goes ahead when the minimum number of spots is paid. </p>';
        }
        echo '<fieldset><legend>Date · MYT</legend><div class="schedule-date-nav"><button type="button" class="btn btn-outline-secondary" data-date-prev aria-label="Previous dates">'.icon('chevron-left').'</button><div class="schedule-dates">';
        for ($i=0;$i<=($shared?7:14);$i++) {
            $day=date('Y-m-d',strtotime("+$i days"));
            echo '<button type="button" class="btn btn-outline-secondary" data-schedule-date="'.e($day).'" aria-pressed="'.($day===$date?'true':'false').'">'.e(when($day,'D, j M')).'</button>';
        }
        echo '</div><button type="button" class="btn btn-outline-secondary" data-date-next aria-label="Next dates">'.icon('chevron-right').'</button></div></fieldset><div class="inputs">';
        hidden('date',$date);
        selectField('Duration','duration',$durations,$duration);echo '</div>';
        echo '<p class="schedule-status" role="status" aria-live="polite"></p><noscript><button type="submit" name="step" value="schedule" class="btn btn-outline-secondary" formnovalidate>Update schedule</button></noscript>';
        $available=array_filter($courts,fn($c)=>!$shared || $c['max_capacity']>=$min);
        $times=availableTimes($available,$date,$duration,$shared);
        $hasTimes=(bool)array_filter($times);
        $peakHours=array_unique(array_map(fn($c)=>substr($c['peak_start'],0,5).'–'.substr($c['peak_end'],0,5),$available));
        echo '<p class="muted">Peak hours (MYT): '.e(implode(', ',$peakHours)).'. Rates may vary by court.</p>';
        echo '<fieldset class="schedule-slot-section"><legend>Select start time</legend><div class="schedule-slot-meta"><span>'.e(when($date,'D, j M')).' · MYT</span><div class="schedule-slot-legend"><span>Available</span><span>Selected</span><span>Unavailable</span></div></div><p class="muted schedule-price-note">Prices shown are the lowest court rental for your selected duration.</p><div class="pick schedule-times">';
        foreach ($times as $time=>$offer) echo '<label><input type="radio" name="start" value="'.e($time).'" required'.(!$offer?' disabled':($start===$time?' checked':'')).'><span><strong>'.e($time).'</strong><small>'.($offer?money($offer['price']):'Unavailable').'</small></span></label>';
        echo '</div></fieldset>';
        if (!$hasTimes) emptyState('No available times. Try another date or shorter duration.');
        if ($shared) gameInputs($format,$min,$low,$max,min($spots,$max),max($low,min($limit,$max)));
        echo '<button type="submit" name="step" value="courts" class="btn btn-lime"'.(!$hasTimes?' disabled':'').'>Choose a court</button></form></div>';return;
    }
    $args+=['date'=>$date,'duration'=>$duration];
    if ($shared) $args['format']=$formatId;
    if ($step!=='courts') throw new DomainException('Choose a booking step.');
    $end=bookingTime($date,$start)->modify("+$duration minutes")->format('H:i');
    $args+=['start'=>$start,'end'=>$end];
    if ($shared) $args+=['spots'=>$spots,'limit'=>$limit];
    bookingProgress(3,$shared);
    heading($title.' · Step 3 of 4','Choose a court',$name.' · '.when($date,'D, j M').' · '.$start.'–'.$end.' MYT');
    linkTo('book',$shared?'Change time or spots':'Change time','back-link',$args+['step'=>'schedule']);
    try { $offers=bookingQuote($args); }
    catch (DomainException $ex) { echo '<p class="notice" role="alert">'.e($ex->getMessage()).'</p></div>';return; }
    if ($preferred) $offers=array_filter($offers,fn($f)=>$f['facility_id']==$preferred);
    if (!$offers) {
        emptyState($shared?'No court fits this time and game size. Choose another time or limit.':'No court is available. Choose another time.');
        if ($preferred) linkTo('book','Compare all courts','btn btn-ink',array_diff_key($args,['facility'=>1])+['step'=>'courts']);
    }
    if (count($offers)===1) echo '<p class="court-single-note">'.icon('check-circle').' One eligible court is available for your session.</p>';
    echo '<div class="flow-list">';
    $distinctPrices=array_unique(array_column($offers,'amount'));
    foreach ($offers as $offer) {
        $key=saveQuote('create',$offer+['back'=>$args+['step'=>'courts']]);
        echo '<article class="panel court-offer"><div class="spread"><h2>'.e($offer['facility_name']).'</h2>';
        if ($offer['recommended'] && count($distinctPrices)>1) echo '<span class="tag">Lowest price</span>';
        echo '</div><p class="court-meta">'.icon('users').' Up to '.e($offer['max_capacity']).' people · Whole court '.money($offer['amount']).'</p>';
        if ($shared) {
            echo '<p>'.e($format['format_name']).' · '.$min.' minimum · '.$limit.' maximum · '.$spots.' for you</p>';
            priceRange($offer);
        }
        echo '<div class="spread offer-bottom"><strong>Due now '.money($offer['share']).'</strong>';linkTo('checkout','Review booking','btn btn-lime',['quote'=>$key]);echo '</div></article>';
    }
    echo '</div></div>';
}
