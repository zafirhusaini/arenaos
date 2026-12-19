<?php
const JOINABLE = "status IN ('forming','at_risk') AND recovery_status IN ('not_started','player_search')
    AND start_datetime > NOW()+INTERVAL 90 MINUTE AND remaining_spots>0
    AND EXISTS (SELECT 1 FROM bookings b JOIN facilities f ON f.facility_id=b.facility_id
        JOIN sports s ON s.sport_id=f.sport_id
        JOIN game_formats g ON g.format_id=b.format_id AND g.sport_id=f.sport_id
        WHERE g.status='active' AND f.max_capacity>=b.player_count AND b.booking_id=vw_community_sessions.booking_id
        AND f.status='active' AND s.status='active')";

function sports(): array
{
    return rows("SELECT sport_id,sport_name FROM sports WHERE status='active' ORDER BY sport_name");
}
const SPORT_IMAGES=['Badminton','Futsal','Pickleball','Basketball','Tennis'];
function sportImage(string $sport,string $class='sport-photo'): string
{
    $key=in_array($sport,SPORT_IMAGES,true)?strtolower($sport):'badminton';
    return '<img class="'.e($class).'" src="'.e(asset('images/'.$key.'.webp')).'" alt="'.e($sport).' sport illustration" data-fallback="'.e(asset('images/badminton.webp')).'">';
}
function facilityCard(array $f): void
{
    ?><article class="card facility-card"><?=sportImage($f['sport_name'])?><div class="card-body">
    <h3><?=e($f['facility_name'])?></h3><p class="muted"><?=e($f['max_capacity'])?> players max · <?=e(when($f['opening_time'],'g:i A'))?>–<?=e(when($f['closing_time'],'g:i A'))?></p>
    <p><strong><?=money($f['off_peak_rate'])?></strong> / hr off-peak · <?=money($f['peak_rate'])?> peak<br><small class="muted">Peak hours <?=e(when($f['peak_start'],'g:i A'))?>–<?=e(when($f['peak_end'],'g:i A'))?></small></p>
    <?php linkTo('book','Check availability','btn btn-ink',['sport'=>$f['sport_id'],'facility'=>$f['facility_id']]); ?></div></article><?php
}
function joinDeadline(array $session): string
{
    return (new DateTimeImmutable($session['start_datetime']))->modify('-90 minutes')->format('j M, g:i A').' MYT';
}
function sessionCard(array $s): void
{
    ?><article class="card session-card"><?=sportImage($s['sport_name'])?><div class="card-body"><div class="card-top"><span class="eyebrow"><?=e($s['sport_name'])?></span><?=badge($s['status'])?></div>
    <h3><?=e($s['format_name'])?></h3><p><?=e($s['facility_name'])?></p><p class="muted"><?=e(when($s['start_datetime']))?>–<?=e(when($s['end_datetime'],'g:i A'))?></p>
    <p class="deadline"><?=icon('clock')?> Join by <?=e(joinDeadline($s))?></p>
    <progress max="<?=e($s['target_players'])?>" value="<?=e($s['joined_players'])?>" aria-label="Reserved player spots"></progress>
    <p class="muted"><?=e($s['joined_players'])?> of <?=e($s['target_players'])?> spots filled · <?=e($s['remaining_spots'])?> open</p>
    <div class="card-top"><strong>Est. <?=money($s['estimated_price_per_player'])?> / spot</strong><?php linkTo('join','Join game','btn btn-lime',['id'=>$s['booking_id']]); ?></div></div></article><?php
}
function home(?array $user): void
{
    ?><section class="hero" data-carousel><div class="slides" aria-hidden="true"><?php foreach (SPORT_IMAGES as $i=>$sport) echo sportImage($sport,$i===0?'slide current':'slide'); ?></div><div class="container hero-content"><p class="eyebrow"><?= $user ? 'Welcome, '.e($user['full_name']) : 'Court bookings &amp; shared games' ?></p><h1>Book your court.<br><em>Find your game.</em></h1><p>Book a private court or join a shared game. Compare rates, choose your time and split the rental cost with other players.</p><div class="actions"><?php linkTo('book','Book a Court','btn btn-lime'); linkTo('community','Find a Game','btn btn-line-light'); ?></div><div class="slide-controls"><?php foreach (SPORT_IMAGES as $i=>$sport) echo '<button type="button" class="dot" data-slide="'.$i.'" aria-label="'.e($sport).'" aria-pressed="'.($i===0?'true':'false').'"></button>'; ?></div></div></section>
    <div class="container home-sections">
    <?php if (($user['role']??'')==='customer') {
        $upcoming=myBookings((int)$user['user_id'],'upcoming');
        echo '<section><div class="section-head"><h2>Next on your calendar</h2>';
        linkTo('my-bookings','All bookings →'); echo '</div>';
        if ($upcoming) bookingTable(array_slice($upcoming,0,3));
        else emptyState('No upcoming reservations. Book a court or join an open game.');
        echo '<div class="actions">';
        linkTo('book','Create a community game','btn btn-ink',['type'=>'community']);
        linkTo('notifications','Check notifications'); echo '</div></section>';
    } ?>
    <section><div class="section-head"><div><p class="eyebrow">SPORTS DIRECTORY</p><h2>Explore by sport</h2></div><?php linkTo('facilities','All facilities →'); ?></div>
    <div class="sport-grid"><?php foreach (sports() as $sport): ?><a class="sport-tile" href="<?=e(url('facilities',['sport'=>$sport['sport_id']]))?>"><?=sportImage($sport['sport_name'])?><strong><?=e($sport['sport_name'])?></strong><?=icon('arrow-up-right')?></a><?php endforeach; ?></div></section>
    <section><div class="section-head"><h2>Featured courts</h2><?php linkTo('facilities','Browse courts →'); ?></div><div class="card-grid"><?php foreach (rows("SELECT f.*,s.sport_name FROM facilities f JOIN sports s USING(sport_id) WHERE f.status='active' AND s.status='active' AND f.facility_id=(SELECT MIN(f2.facility_id) FROM facilities f2 WHERE f2.sport_id=f.sport_id AND f2.status='active') ORDER BY f.sport_id LIMIT 3") as $f) facilityCard($f); ?></div></section>
    <section><div class="section-head"><h2>Upcoming community games</h2><?php linkTo('community','Browse games →'); ?></div><?php $games=rows("SELECT * FROM vw_community_sessions WHERE ".JOINABLE." ORDER BY recovery_status='player_search' DESC,start_datetime LIMIT 3"); if (!$games) emptyState('No games are open for joining. Create a community game to get started.'); ?><div class="card-grid"><?php foreach ($games as $s) sessionCard($s); ?></div></section>
    <section class="how panel"><p class="eyebrow">HOW IT WORKS</p><h2>Plan your next game</h2><div class="card-grid"><div><?=icon('search')?><h3>Find a court or game</h3><p>Compare court rates and opening hours, or browse shared games with open spots.</p></div><div><?=icon('calendar-check')?><h3>Review and book</h3><p>Review your booking cost and confirm with a simulated payment. Availability is checked before confirmation.</p></div><div><?=icon('users')?><h3>Keep track</h3><p>Track your bookings and shared game progress. Check notifications for any available alternative arrangements.</p></div></div></section>
    <section><div class="section-head"><h2>Tools for easier booking</h2></div><dl class="automation-list panel">
    <div><dt>AutoBook</dt><dd>Checks court availability and confirms eligible reservations after simulated payment.</dd></div>
    <div><dt>AutoPrice</dt><dd>Calculates your rental using the applicable peak and off-peak rates.</dd></div>
    <div><dt>AutoFlex</dt><dd>Recommends the lowest-priced eligible court for your time, group and budget.</dd></div>
    <div><dt>AutoMatch</dt><dd>Tracks reserved spots and confirms shared games when fully funded.</dd></div>
    <div><dt>AutoRecover</dt><dd>When enabled, helps incomplete games find players or offers an eligible alternative.</dd></div>
    </dl></section>
    <section class="faq"><h2>Frequently asked questions</h2><details><summary>What is a community game?</summary><p>Reserve one or more spots in a shared game and split the court rental with other players.</p></details><details><summary>When can I book?</summary><p>Private courts can be booked 15 minutes to 14 days ahead. Community games can be created 3 hours to 3 days ahead.</p></details><details><summary>Will I be charged real money?</summary><p>All charges and refunds in ArenaOS are simulated. You do not need to enter card or banking details.</p></details><details><summary>What happens when a game is short of players?</summary><p>When recovery automation is enabled, ArenaOS notifies players and looks for additional participants. Eligible games may receive an alternative arrangement.</p></details></section></div><?php
}
function catalogue(bool $community): void
{
    $sport = in_array($_GET['sport']??'',['','0'],true)?0:positive($_GET['sport']);
    $search = trim((string)($_GET['q']??''));
    $date = (string)($_GET['date']??'');
    $budget = (string)($_GET['budget']??'');
    $spots = ($_GET['spots']??'')===''?0:positive($_GET['spots']);
    $sort = $_GET['sort']??'default';
    if (!in_array($sort,['price','default'],true)) throw new DomainException('Choose an available sort option.');
    if ($date!=='') bookingTime($date,'00:00');
    if ($budget!=='' && (!preg_match('/^\d{1,8}(\.\d{1,2})?$/D',$budget) || $budget<=0)) throw new DomainException('Enter a positive price with up to two decimal places.');
    $time=$_GET['time']??'';
    if ($time!=='') bookingTime('2000-01-01',$time);
    $options = [0=>'All sports']+array_column(sports(),'sport_name','sport_id');
    echo '<div class="container content">';
    if ($community) playTabs('community');
    heading($community?'COMMUNITY PLAY':'COURT DIRECTORY',$community?'Find Your Next Game':'Browse courts',$community?'Find players, join a shared game and split the court rental.':'Compare court rates and opening hours before checking availability.');
    if ($community) {
        $counts=openGameCounts();
        echo '<section class="booking-discovery"><h2>What are you playing today?</h2><p class="muted">Choose a sport or explore all upcoming games.</p><div class="booking-sports">';
        foreach ($options as $id=>$name) {
            $params=['sport'=>$id,'date'=>$date,'time'=>$time,'budget'=>$budget,'spots'=>$spots?:'','sort'=>$sort];
            $count=$id?($counts[$name]??0):array_sum($counts);
            echo '<a class="card booking-sport game-sport" href="'.e(url('community',$params)).'"'.((int)$id===$sport?' aria-current="true"':'').'>';
            if ($id) echo sportImage($name);
            else echo '<span class="game-all-icon" aria-hidden="true">'.icon('users').'</span>';
            echo '<span class="booking-sport-copy"><strong>'.e($name).'</strong><small>'.e($count).' open '.($count==1?'game':'games').'</small></span></a>';
        }
        echo '</div></section>';
        echo '<form method="get" class="panel filter-grid booking-search"><h2 class="booking-wide">Find a session that suits you</h2>';
        hidden('page','community'); hidden('sport',(string)$sport);
        field('Date','date','date',$date,false);
        field('Starts at or after','time','time',$time,false);
        selectField('Sort','sort',['default'=>'Soonest','price'=>'Lowest price'],$sort);
        echo '<details class="booking-wide booking-preferences"'.($budget!==''||$spots?' open':'').'><summary>Game preferences (optional)</summary><div class="booking-preference-grid">';
        field('Max. cost per spot (RM)','budget','number',$budget,false);
        field('Minimum open spots','spots','number',$spots?:'',false);
        echo '</div></details>';
        cta('Find Games','btn btn-ink'); echo '</form><div class="actions">';
        linkTo('community','Clear filters','back-link');
        linkTo('book','Create a community game','btn btn-ink',['type'=>'community']+($sport?['sport'=>$sport]:[]));
        echo '</div>';
        $sql="SELECT * FROM vw_community_sessions WHERE ".JOINABLE;
        $args=[];
        if ($sport) { $sql.=" AND booking_id IN (SELECT b.booking_id FROM bookings b JOIN facilities f USING(facility_id) WHERE f.sport_id=?)"; $args[]=$sport; }
        if ($spots) { $sql.=' AND remaining_spots>=?'; $args[]=$spots; }
        if ($date) { $sql.=' AND DATE(start_datetime)=?'; $args[]=$date; }
        if ($time!=='') { $sql.=' AND TIME(start_datetime)>=?'; $args[]=$time.':00'; }
        if (is_numeric($budget) && $budget>=0) { $sql.=' AND estimated_price_per_player<=?'; $args[]=$budget; }
        $data=rows($sql." ORDER BY ".($sort==='price'?'estimated_price_per_player,':'')."start_datetime LIMIT 100",$args);
    } else {
        echo '<form method="get" class="panel filter-grid">';
        hidden('page','facilities'); selectField('Sport','sport',$options,$sport);
        field('Court name','q','search',$search,false);
        selectField('Sort','sort',['default'=>'Name','price'=>'Lowest price'],$sort);
        cta('Apply filters','btn btn-ink'); echo '</form>';
        linkTo('facilities','Clear filters','back-link');
        $data=rows("SELECT f.*,s.sport_name FROM facilities f JOIN sports s USING(sport_id)
            WHERE f.status='active' AND s.status='active' AND (?=0 OR f.sport_id=?) AND f.facility_name LIKE ?
            ORDER BY ".($sort==='price'?'off_peak_rate, ':'')."facility_name LIMIT 100",[$sport,$sport,'%'.$search.'%']);
    }
    if ($community) {
        $filtered = $sport || $date!=='' || $time!=='' || $budget!=='' || $spots;
        echo '<div class="section-head game-results-heading"><h2>'.($filtered?'Matching community games':'Upcoming community games').'</h2><span class="muted">'.count($data).(count($data)===100?'+':'').' games shown</span></div>';
        if (!$data) emptyState($filtered?'No open games match your filters. Try clearing or changing your filters.':'No upcoming games are open for joining yet. Create a community game to get started.');
    } elseif (!$data) emptyState('No courts match your filters. Try another sport or court name.');
    echo '<div class="card-grid">';
    foreach ($data as $item) $community?sessionCard($item):facilityCard($item);
    echo '</div></div>';
}

function playHub(): void
{
    echo '<div class="container content play-hub">';
    heading('PLAY YOUR WAY','Ready to play?','Book your own court or connect with other players. Your next game starts here.');
    echo '<div class="play-options">';
    foreach ([
        ['book','Book a Court','Your court, your time, your game. Reserve a space for your next session.','Find a Court','calendar-check','Badminton'],
        ['community','Find a Game','Meet other players, discover open games and join a session that suits you.','Explore Games','users','Futsal']
    ] as [$route,$title,$description,$action,$symbol,$image]) {
        echo '<a class="card play-option" href="'.e(url($route)).'">'.sportImage($image).'<div class="card-body"><span class="play-option-icon">'.icon($symbol).'</span><h2>'.e($title).'</h2><p>'.e($description).'</p><span class="btn btn-ink">'.e($action).' '.icon('arrow-right').'</span></div></a>';
    }
    echo '</div><section class="play-explore"><h2>Explore Sports</h2><p class="muted">Find your favourite sport or try something new.</p><div class="booking-sports">';
    $counts=openGameCounts();
    foreach (sportDirectoryStats() as $sport) {
        $args=['sport'=>$sport['sport_id']];
        echo '<article class="card play-sport">'.sportImage($sport['sport_name']).'<div class="card-body"><h3>'.e($sport['sport_name']).'</h3><p class="muted">'.e($sport['facility_count']).' active courts · '.e($counts[$sport['sport_name']]??0).' open games</p>';
        if ($sport['starting_rate']!==null) echo '<p>From <strong>'.money($sport['starting_rate']).'/hr</strong></p>';
        echo '<div class="play-sport-actions">'; linkTo('book','Book a Court','btn btn-ink',$args); linkTo('community','Find a Game','btn btn-outline-secondary',$args); echo '</div></div></article>';
    }
    echo '</div></section></div>';
}

function helpCentre(): void
{
    echo '<div class="container content help-centre">';
    heading('CUSTOMER SUPPORT','How can we help?','Find answers about court bookings, community games and your ArenaOS account.');
    $groups=[
        ['calendar-check','Court bookings',[
            ['How do I book a court?','Open Play, choose Book a Court, select your sport and session details, then compare eligible courts. Sign in to continue with your reservation.'],
            ['How does AutoFlex work?','AutoFlex recommends the lowest-priced eligible court based on your schedule, group and preferences. You can also choose a preferred facility.'],
            ['When can I book?','Private sessions can be booked from 15 minutes to 14 days ahead, subject to availability and operating hours.']
        ],'book','Find a Court'],
        ['users','Community games',[
            ['How do I join a game?','Open Find a Game, browse upcoming sessions and choose an available player spot. Sign in to continue.'],
            ['How is the rental shared?','Community games split the court rental across player spots. Review your estimated share before confirming.'],
            ['What happens if a game is not filled?','When recovery automation is enabled, eligible games may receive alternative arrangements. Check your notifications for updates.']
        ],'community','Explore Games'],
        ['receipt','Payments and bookings',[
            ['Are payments real?','ArenaOS uses simulated payments. Review the displayed cost before confirming your reservation.'],
            ['Where can I manage my reservations?','Sign in and open My Bookings to review your reservations and available actions.'],
            ['Can I cancel a booking?','Open the relevant reservation in My Bookings to see the actions available under its current status and booking rules.']
        ],'my-bookings','My Bookings'],
        ['circle-user-round','Your account',[
            ['How do I create an account?','Choose Create account and complete the registration form.'],
            ['How do I sign in?','Use your registered email address and password. If you cannot access your account, check your details or contact the centre.']
        ],'login','Sign in']
    ];
    echo '<div class="help-grid">';
    foreach ($groups as [$symbol,$title,$questions,$route,$action]) {
        echo '<section class="panel help-topic"><h2>'.icon($symbol).' '.e($title).'</h2>';
        foreach ($questions as [$question,$answer]) echo '<details><summary>'.e($question).'</summary><p>'.e($answer).'</p></details>';
        echo '</section>';
    }
    echo '</div></div>';
}

function openGameCounts(): array
{
    $counts=[];
    foreach (rows("SELECT * FROM vw_community_sessions WHERE ".JOINABLE) as $game) {
        $name=$game['sport_name'];
        $counts[$name]=($counts[$name]??0)+1;
    }
    return $counts;
}
function sportDirectoryStats(): array
{
    $stats=[];
    foreach (sports() as $sport) {
        $stats[$sport['sport_id']]=$sport+['facility_count'=>0,'starting_rate'=>null];
    }
    foreach (rows("SELECT f.*,s.sport_name FROM facilities f JOIN sports s USING(sport_id) WHERE f.status='active' AND s.status='active'") as $facility) {
        $id=$facility['sport_id'];
        if (!isset($stats[$id])) continue;
        $stats[$id]['facility_count']++;
        $rate=min($facility['off_peak_rate'],$facility['peak_rate']);
        $stats[$id]['starting_rate']=$stats[$id]['starting_rate']===null?$rate:min($rate,$stats[$id]['starting_rate']);
    }
    return array_values($stats);
}
