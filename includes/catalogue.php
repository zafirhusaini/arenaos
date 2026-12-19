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
    return '<img class="'.e($class).'" src="'.e(asset('images/'.$key.'.webp')).'" alt="'.e($sport).' sporting illustration" data-fallback="'.e(asset('images/badminton.webp')).'">';
}
function facilityCard(array $f): void
{
    ?><article class="card facility-card"><?=sportImage($f['sport_name'])?><div class="card-body">
    <h3><?=e($f['facility_name'])?></h3><p class="muted"><?=e($f['max_capacity'])?> players · <?=e(when($f['opening_time'],'g:i A'))?>–<?=e(when($f['closing_time'],'g:i A'))?></p>
    <p><strong><?=money($f['off_peak_rate'])?></strong> / h off-peak · <?=money($f['peak_rate'])?> peak<br><small class="muted">Peak <?=e(when($f['peak_start'],'g:i A'))?>–<?=e(when($f['peak_end'],'g:i A'))?></small></p>
    <?php linkTo('book','Book now','btn btn-ink',['sport'=>$f['sport_id'],'facility'=>$f['facility_id']]); ?></div></article><?php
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
    <progress max="<?=e($s['target_players'])?>" value="<?=e($s['joined_players'])?>" aria-label="Filled player spots"></progress>
    <p class="muted"><?=e($s['joined_players'])?> of <?=e($s['target_players'])?> spots filled · <?=e($s['remaining_spots'])?> open</p>
    <div class="card-top"><strong>Est. <?=money($s['estimated_price_per_player'])?> / spot</strong><?php linkTo('join','Join game','btn btn-lime',['id'=>$s['booking_id']]); ?></div></div></article><?php
}
function home(?array $user): void
{
    ?><section class="hero" data-carousel><div class="slides" aria-hidden="true"><?php foreach (SPORT_IMAGES as $i=>$sport) echo sportImage($sport,$i===0?'slide current':'slide'); ?></div><div class="container hero-content"><p class="eyebrow"><?= $user ? 'Welcome, '.e($user['full_name']) : 'Court bookings &amp; community play' ?></p><h1>Book smarter.<br><em>Play together.</em></h1><p>Reserve a court or join a community game and share the rental cost.</p><div class="actions"><?php linkTo('book','Book a Court','btn btn-lime'); linkTo('community','Find a Game','btn btn-line-light'); ?></div><div class="slide-controls"><?php foreach (SPORT_IMAGES as $i=>$sport) echo '<button type="button" class="dot" data-slide="'.$i.'" aria-label="'.e($sport).'" aria-pressed="'.($i===0?'true':'false').'"></button>'; ?><button type="button" data-play>Pause</button></div></div></section>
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
    <section><div class="section-head"><div><p class="eyebrow">FIND YOUR COURT</p><h2>Explore by sport</h2></div><?php linkTo('facilities','All facilities →'); ?></div>
    <div class="sport-grid"><?php foreach (sports() as $sport): ?><a class="sport-tile" href="<?=e(url('facilities',['sport'=>$sport['sport_id']]))?>"><?=sportImage($sport['sport_name'])?><strong><?=e($sport['sport_name'])?></strong><?=icon('arrow-up-right')?></a><?php endforeach; ?></div></section>
    <section><div class="section-head"><h2>Featured facilities</h2><?php linkTo('facilities','Browse courts →'); ?></div><div class="card-grid"><?php foreach (rows("SELECT f.*,s.sport_name FROM facilities f JOIN sports s USING(sport_id) WHERE f.status='active' AND s.status='active' AND f.facility_id=(SELECT MIN(f2.facility_id) FROM facilities f2 WHERE f2.sport_id=f.sport_id AND f2.status='active') ORDER BY f.sport_id LIMIT 3") as $f) facilityCard($f); ?></div></section>
    <section><div class="section-head"><h2>Upcoming community games</h2><?php linkTo('community','Browse games →'); ?></div><?php $games=rows("SELECT * FROM vw_community_sessions WHERE ".JOINABLE." ORDER BY recovery_status='player_search' DESC,start_datetime LIMIT 3"); if (!$games) emptyState('No games are open right now. Create one and start recruiting players.'); ?><div class="card-grid"><?php foreach ($games as $s) sessionCard($s); ?></div></section>
    <section class="how panel"><p class="eyebrow">HOW IT WORKS</p><h2>From search to first serve</h2><div class="card-grid"><div><?=icon('search')?><h3>Find a court or game</h3><p>Compare suitable courts, see peak pricing, or find a community session with open spots.</p></div><div><?=icon('calendar-check')?><h3>Confirm your spot</h3><p>Review the exact cost. ArenaOS checks capacity again and processes your simulated payment.</p></div><div><?=icon('users')?><h3>Play together</h3><p>Follow recruitment and see offers in your notifications if a supported recovery arrangement is available.</p></div></div></section>
    <section><div class="section-head"><h2>What ArenaOS handles</h2></div><dl class="automation-list panel">
    <div><dt>AutoBook</dt><dd>Checks the court and confirms eligible paid reservations.</dd></div>
    <div><dt>AutoPrice</dt><dd>Prorates the rental when your booking crosses a rate boundary.</dd></div>
    <div><dt>AutoFlex</dt><dd>Finds the lowest-priced eligible court for your time, group and budget.</dd></div>
    <div><dt>AutoMatch</dt><dd>Tracks shared spots and confirms a fully funded game.</dd></div>
    <div><dt>AutoRecover</dt><dd>When enabled, searches for players and offers a supported alternative for incomplete games.</dd></div>
    </dl></section>
    <section class="faq"><h2>Frequently asked questions</h2><details><summary>What is a community game?</summary><p>Reserve your own spots in a shared session and split the court rental with other players.</p></details><details><summary>When can I book?</summary><p>Private courts can be booked 15 minutes to 14 days ahead. Community games can be created 3 hours to 3 days ahead.</p></details><details><summary>Will I be charged real money?</summary><p>All charges and refunds in ArenaOS are simulated. You do not need to enter card or banking details.</p></details><details><summary>What happens when a game is short of players?</summary><p>When recovery automation is enabled, ArenaOS alerts participants, searches for players and can offer a supported alternative before resolving the session.</p></details></section></div><?php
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
    heading($community?'COMMUNITY PLAY':'COURT DIRECTORY',$community?'Find a Game':'Find a facility',$community?'Join an open session and share the court rental.':'Compare prices and operating hours, then check a time that works for you.');
    echo '<form method="get" class="panel filter-grid">';
    hidden('page',$community?'community':'facilities'); selectField('Sport','sport',$options,$sport);
    if ($community) { field('Date','date','date',$date,false); field('Starts at or after','time','time',$time,false); field('Maximum estimated RM per spot','budget','number',$budget,false); field('Minimum open spots','spots','number',$spots?:'',false); }
    else field('Facility search','q','search',$search,false);
    selectField('Sort','sort',['default'=>$community?'Soonest':'Name','price'=>'Lowest price'],$sort);
    cta('Apply filters','btn btn-ink'); echo '</form>';
    linkTo($community?'community':'facilities','Clear filters','back-link');
    if ($community) {
        linkTo('book','Create a game','btn btn-ink mb-3',['type'=>'community']);
        $sql="SELECT * FROM vw_community_sessions WHERE ".JOINABLE;
        $args=[];
        if ($sport) { $sql.=" AND booking_id IN (SELECT b.booking_id FROM bookings b JOIN facilities f USING(facility_id) WHERE f.sport_id=?)"; $args[]=$sport; }
        if ($spots) { $sql.=' AND remaining_spots>=?'; $args[]=$spots; }
        if ($date) { $sql.=' AND DATE(start_datetime)=?'; $args[]=$date; }
        if ($time!=='') { $sql.=' AND TIME(start_datetime)>=?'; $args[]=$time.':00'; }
        if (is_numeric($budget) && $budget>=0) { $sql.=' AND estimated_price_per_player<=?'; $args[]=$budget; }
        $data=rows($sql." ORDER BY ".($sort==='price'?'estimated_price_per_player,':'')."start_datetime LIMIT 100",$args);
    } else {
        $data=rows("SELECT f.*,s.sport_name FROM facilities f JOIN sports s USING(sport_id)
            WHERE f.status='active' AND s.status='active' AND (?=0 OR f.sport_id=?) AND f.facility_name LIKE ?
            ORDER BY ".($sort==='price'?'off_peak_rate, ':'')."facility_name LIMIT 100",[$sport,$sport,'%'.$search.'%']);
    }
    if (!$data) emptyState($community?'No joinable games match your filters.':'No facilities match your filters.');
    echo '<div class="card-grid">';
    foreach ($data as $item) $community?sessionCard($item):facilityCard($item);
    echo '</div></div>';
}
