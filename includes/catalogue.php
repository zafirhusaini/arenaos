<?php
const JOINABLE = "status='forming' AND settlement_status='pending' AND eligible=1
    AND settlement_deadline>NOW() AND remaining_spots>0";

function sports(): array
{
    return rows("SELECT sport_id,sport_name FROM sports WHERE status='active' ORDER BY sport_name");
}

function sportImage(string $sport,string $class='sport-photo'): string
{
    $key=strtolower($sport);
    if (!in_array($key,['badminton','futsal','pickleball','basketball','tennis'],true)) return '';
    return '<img loading="lazy" class="'.e($class).'" src="'.e(asset('images/'.$key.'.jpg')).'" alt="">';
}

function sportTiles(string $route,array $args=[]): void
{
    $options=rows("SELECT s.sport_id,s.sport_name,MIN(LEAST(f.off_peak_rate,f.peak_rate)) rate
        FROM sports s JOIN facilities f USING(sport_id) WHERE s.status='active' AND f.status='active'
        AND (?='' OR f.booking_mode IN ('both',?))
        AND (?<>'community' OR EXISTS (SELECT 1 FROM game_formats g WHERE g.sport_id=s.sport_id
             AND g.status='active' AND g.min_players<=f.max_capacity))
        GROUP BY s.sport_id,s.sport_name ORDER BY s.sport_name",array_fill(0,3,$args['type']??''));
    if (!$options) { emptyState('No courts are open for booking right now. Please check again later.'); return; }
    echo '<div class="sports">';
    foreach ($options as $sport) {
        echo '<a class="sport-link" href="'.e(url($route,$args+['sport'=>$sport['sport_id']])).'">'.sportImage($sport['sport_name']).
            '<span><span>'.e($sport['sport_name']).'<small>From '.money($sport['rate']).'/hr</small></span>'.icon('arrow-up-right').'</span></a>';
    }
    echo '</div>';
}

function home(?array $user): void
{
    ?><section class="court-hero">
    <img src="<?=e(asset('images/court.jpg'))?>" alt="" fetchpriority="high">
    <h1>Book your court.<br><span>Find your game.</span></h1>
    <p>Reserve a court for your group or share the cost with players in your community.</p>
    <a class="btn btn-lime" href="<?=e(url('play'))?>">Play <?=icon('arrow-right')?></a>
    </section><?php
    if (($user['role']??'')==='customer' && ($next=myBookings((int)$user['user_id'],'upcoming')[0]??null)) {
        echo '<section class="block panel spread"><div><p class="eyebrow">Next booking</p><h2>'.e($next['facility_name']).'</h2><p>'.e(when($next['start_datetime'])).' MYT</p></div>';
        linkTo('booking','View booking','btn btn-ink',['id'=>$next['booking_id']]); echo '</section>';
    }
    echo '<section class="block"><div class="section-head"><h2>Explore sports</h2>';
    linkTo('facilities','All facilities'); echo '</div>'; sportTiles('play'); echo '</section>';
    echo '<section class="block"><div class="section-head"><h2>Games looking for players</h2>';
    linkTo('community','Find a game'); echo '</div>';
    gameList(openGames([],3)); echo '</section>';
    ?><section class="block how"><h2>How it works</h2><div class="tiles">
    <div><?=icon('calendar-days')?><h3>Choose when to play</h3><p>Pick your own court or join an open game.</p></div>
    <div><?=icon('wallet')?><h3>Review your price</h3><p>Check your time, costs and cancellation terms before paying. Payments are simulated.</p></div>
    <div><?=icon('bell')?><h3>Check your booking</h3><p>Private courts are confirmed at payment. For shared games, check your notifications 90 minutes before play.</p></div>
    </div></section><?php
}

function playHub(): void
{
    $args=[];
    if (isset($_GET['sport'])) $args['sport']=positive($_GET['sport']);
    $sport=array_column(sports(),'sport_name','sport_id')[$args['sport']??0]??'Play';
    heading($sport,'How would you like to play?');
    echo '<div class="choices">';
    foreach ([
        ['calendar-days','Book a court','Keep the whole court for your group. Pay the full rental.','book',['type'=>'private']],
        ['users','Find a game','Join other players and pay for your spots.','community',[]],
        ['circle-plus','Create a game','Choose a court and invite others to share the cost.','book',['type'=>'community']]
    ] as [$symbol,$title,$details,$route,$params]) {
        echo '<a class="choice" href="'.e(url($route,$args+$params)).'">'.icon($symbol).'<strong>'.$title.'</strong><span>'.$details.'</span>'.icon('arrow-right').'</a>';
    }
    echo '</div><section class="block"><h2>Choose a sport</h2>'; sportTiles('play'); echo '</section>';
}

function openGames(array $input,int $limit=100): array
{
    $query='SELECT * FROM vw_community_sessions WHERE '.JOINABLE;
    $args=[];
    if (($input['sport']??'')!=='') { $query.=' AND sport_id=?'; $args[]=positive($input['sport']); }
    if (($input['date']??'')!=='') {
        bookingTime($input['date'],'00:00');
        $query.=' AND DATE(start_datetime)=?'; $args[]=$input['date'];
    }
    return rows($query.' ORDER BY start_datetime,booking_id LIMIT '.$limit,$args);
}

function joinDeadline(array $session): string
{
    return when($session['settlement_deadline'],'j M, H:i').' MYT';
}

function gameProgress(array $s): void
{
    $filled=(int)$s['joined_players']; $limit=(int)$s['target_players']; $min=(int)$s['min_players'];
    echo '<progress aria-label="Paid spots" value="'.$filled.'" max="'.$limit.'"></progress><p><strong>'.$filled.' of '.$limit.' spots filled</strong> · '.e($s['remaining_spots']).' left</p>';
    echo '<p>'.($filled>=$min?'Minimum reached':'Need '.($min-$filled).' more') . ' · Minimum '.$min.' paid spots</p>';
}

function priceRange(array $s): void
{
    if (($s['min_players']??$s['minimum'])==($s['target_players']??$s['target'])) {
        echo '<p>Fixed size · <strong>'.money($s['upfront_price_per_player']).' per spot</strong> now. All spots must be filled.</p>';
        return;
    }
    echo '<p>Pay <strong>'.money($s['upfront_price_per_player']).' per spot</strong> now.<br>Final price per spot if the game goes ahead: '.money($s['estimated_price_per_player']).' – '.money($s['upfront_price_per_player']).'.</p>';
}

function gameList(array $games): void
{
    if (!$games) {
        emptyState('No open games match right now. Try a different date or start your own game.');
        linkTo('book','Create a game','btn btn-ink',['type'=>'community']+array_intersect_key(array_filter($_GET),['sport'=>1])); return;
    }
    echo '<div class="tiles">';
    foreach ($games as $s) {
        echo '<article class="panel">'.sportImage($s['sport_name']).'<h3>'.e($s['sport_name'].' · '.$s['format_name']).'</h3><p>'.e($s['facility_name']).'<br>'.e(when($s['start_datetime'])).'–'.e(when($s['end_datetime'],'H:i')).' MYT</p>';
        gameProgress($s); priceRange($s);
        echo '<p class="muted">Join before '.e(joinDeadline($s)).'</p>';
        linkTo('join','View game','btn btn-ink',['id'=>$s['booking_id']]+array_intersect_key($_GET,['sport'=>1,'date'=>1])); echo '</article>';
    }
    echo '</div>';
}

function catalogue(bool $community): void
{
    heading($community?'Play':'Courts',$community?'Find a game':'Facilities',$community?'Pick an open game and reserve spots for yourself and your guests.':'Check opening hours and hourly rates in Malaysia time.');
    echo '<form method="get" class="panel inputs">';
    selectField('Sport','sport',[''=>'All sports']+array_column(sports(),'sport_name','sport_id'),$_GET['sport']??'');
    if ($community) field('Date (optional)','date','date',$_GET['date']??'',false,['min'=>date('Y-m-d')]);
    echo '<div class="actions">'; cta('Apply','btn btn-ink'); linkTo($community?'community':'facilities','Reset','btn'); echo '</div></form>';
    echo '<section class="block"><h2>'.($community?'Open games':'Courts and rates').'</h2>';
    if ($community) gameList(openGames($_GET));
    else {
        $sport=($_GET['sport']??'')===''?0:positive($_GET['sport']);
        $courts=rows("SELECT f.*,s.sport_name,EXISTS(SELECT 1 FROM game_formats g WHERE g.sport_id=s.sport_id
            AND g.status='active' AND g.min_players<=f.max_capacity) AS game_possible
            FROM facilities f JOIN sports s USING(sport_id)
            WHERE s.status='active' AND f.status='active' AND (?=0 OR f.sport_id=?) ORDER BY s.sport_name,f.facility_name",[$sport,$sport]);
        if (!$courts) emptyState('No active courts for this sport. Choose another sport.');
        echo '<div class="tiles">';
        foreach ($courts as $f) {
            $args=['sport'=>$f['sport_id'],'facility'=>$f['facility_id']];
            echo '<article class="panel">'.sportImage($f['sport_name']).'<h3>'.e($f['facility_name']).'</h3><p>'.e($f['sport_name']).' · Capacity '.e($f['max_capacity']).'<br>Open '.e(substr($f['opening_time'],0,5).'–'.substr($f['closing_time'],0,5)).'</p><p>'.money($f['off_peak_rate']).'/hr off-peak<br>'.money($f['peak_rate']).'/hr peak ('.e(substr($f['peak_start'],0,5).'–'.substr($f['peak_end'],0,5)).')</p><div class="actions">';
            if ($f['booking_mode']!=='community') linkTo('book','Book a court','btn btn-ink',$args+['type'=>'private']);
            if ($f['booking_mode']!=='private' && $f['game_possible']) linkTo('book','Create a game','btn',$args+['type'=>'community']);
            echo '</div></article>';
        }
        echo '</div>';
    }
    echo '</section>';
}

function helpCentre(): void
{
    heading('Help','Booking questions');
    echo '<section class="panel">';
    foreach ([
        'How do I reserve a private court?'=>'Choose Play, then Book a court. Choose your sport, day and available time. Review the full rental before paying. Book 15 minutes to 14 days ahead.',
        'How do shared games work?'=>'Choose Create a game 3 hours to 3 days ahead, or Find a game to join one. One spot covers one person. Include yourself and any guests. The limit includes everyone, even players taking turns.',
        'How much will I pay?'=>'We divide the rental by the minimum spots and round up to the nearest sen. For RM 120 and 10 minimum spots you pay RM 12 each. If 15 join, you pay RM 8 each after a RM 4 refund. Individual shares may differ by one sen.',
        'When will I know if the game is on?'=>'Joining closes 90 minutes before play, even if the game fills earlier. If too few spots are paid for, everyone gets a full refund. Otherwise we confirm the game and refund any extra. Check My Bookings and Notifications.',
        'Can I cancel?'=>'Open My Bookings and select View booking more than two hours before play. Cancel a private court or withdraw your own spots for a refund. Even the person who created the game can only withdraw their own spots. The game closes if everyone leaves.',
        'Where is my refund?'=>'All payments are simulated. Open My Bookings and view your booking for the transaction history. If a refund is pending or failed, contact the centre with your booking number before retrying.'
    ] as $q=>$a) echo '<details><summary>'.e($q).'</summary><p>'.e($a).'</p></details>';
    echo '</section>'; linkTo('play','Go to Play','btn btn-ink mt-3');
}
