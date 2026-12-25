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

function sportTiles(string $route,array $args=[],bool $home=false): void
{
    $options=rows("SELECT s.sport_id,s.sport_name,MIN(LEAST(f.off_peak_rate,f.peak_rate)) rate, MIN(f.off_peak_rate) off_rate, MIN(f.peak_rate) peak_rate, MAX(f.off_peak_rate) off_max, MAX(f.peak_rate) peak_max
        FROM sports s JOIN facilities f USING(sport_id) WHERE s.status='active' AND f.status='active'
        AND (?='' OR f.booking_mode IN ('both',?))
        AND (?<>'community' OR EXISTS (SELECT 1 FROM game_formats g WHERE g.sport_id=s.sport_id
             AND g.status='active' AND g.min_players<=f.max_capacity))
        GROUP BY s.sport_id,s.sport_name ORDER BY s.sport_name",array_fill(0,3,$args['type']??''));
    if (!$options) { emptyState('No courts are open for booking right now. Please check again later.'); return; }
    echo '<div class="sports">';
    foreach ($options as $sport) {
        echo '<a class="sport-link"'.($route==='play'?' data-sport-dialog="sport-choice-'.e($sport['sport_id']).'"':'').' href="'.e(url($route,$args+['sport'=>$sport['sport_id']])).'">'.($home?homeSportImage($sport['sport_name']):sportImage($sport['sport_name'])).
            '<span><span>'.e($sport['sport_name']).'<small>From '.($home?homeHourlyRate($sport['rate']):money($sport['rate'])).'/hr</small></span>'.icon('arrow-up-right').'</span></a>';
    }
    echo '</div>';
    if ($route!=='play') return;
    foreach ($options as $sport) {
        $id='sport-choice-'.$sport['sport_id'];
        $params=['sport'=>$sport['sport_id']];
        echo '<dialog class="sport-dialog" id="'.e($id).'" aria-labelledby="'.e($id).'-title"><div class="sport-dialog-inner"><div class="sport-dialog-photo">'.($home?homeSportImage($sport['sport_name']):sportImage($sport['sport_name'])).'<form method="dialog"><button class="sport-dialog-close" aria-label="Close sport selection">'.icon('x').'</button></form></div><div class="sport-dialog-body"><h2 id="'.e($id).'-title">'.e($sport['sport_name']).'</h2><p class="muted">Choose how you want to play.</p><div class="sport-dialog-rates"><span>Off-peak <strong>'.money($sport['off_rate']).($sport['off_max']!=$sport['off_rate']?' – '.money($sport['off_max']):'').'/hr</strong></span><span>Peak <strong>'.money($sport['peak_rate']).($sport['peak_max']!=$sport['peak_rate']?' – '.money($sport['peak_max']):'').'/hr</strong></span></div><p class="muted">Final price depends on your court and session.</p><div class="sport-dialog-actions">';
        foreach ([['calendar-days','Book a Court','Reserve a court for your group','book',['type'=>'private'],'btn-lime'],['users','Find a Game','Join an open community game','community',[],'btn-outline-secondary'],['circle-plus','Create a Game','Start a shared game','book',['type'=>'community'],'btn-outline-secondary']] as [$symbol,$title,$description,$destination,$extra,$style]) {
            echo '<a class="btn '.e($style).'" href="'.e(url($destination,$params+$extra)).'">'.icon($symbol).'<span><strong>'.e($title).'</strong><small>'.e($description).'</small></span>'.icon('arrow-right').'</a>';
        }
        echo '</div></div></div></dialog>';
    }
}

// Homepage display only: retain fractional sen amounts when present.
function homeHourlyRate($rate): string
{
    $formatted=money($rate);
    return preg_replace('/\\.00$/','',$formatted) ?? $formatted;
}

// Only use a court photograph when a facility-specific local asset exists.
function homeFacilityImage(array $facility): string
{
    $path='images/facilities/'.(int)$facility['facility_id'].'.jpg';
    if (is_file(__DIR__.'/../assets/'.$path)) {
        return '<img loading="lazy" class="sport-photo" src="'.e(asset($path)).'" alt="">';
    }
    return '<div class="home-court-placeholder" aria-hidden="true">'.icon('map-pin').'</div>';
}

function homeSportImage(string $sport): string
{
    $photos=[
        'badminton'=>'photo-1626224583764-f87db24ac4ea',
        'futsal'=>'photo-1574629810360-7efbbe195018',
        
        'basketball'=>'photo-1546519638-68e109498ffc',
        'tennis'=>'photo-1595435934249-5df7ed86e1c0',
    ];
    $key=strtolower($sport);
    if (!isset($photos[$key])) return sportImage($sport);
    return '<img class="sport-photo home-online-photo" loading="lazy" referrerpolicy="no-referrer" src="https://images.unsplash.com/'.e($photos[$key]).'?auto=format&amp;fit=crop&amp;w=640&amp;q=80" alt="">';
}

function home(?array $user): void
{
    ?><div class="arena-home"><section class="court-hero">
        <img src="https://images.unsplash.com/photo-1546519638-68e109498ffc?auto=format&amp;fit=crop&amp;w=1600&amp;q=85" alt="" fetchpriority="high" referrerpolicy="no-referrer">
        <div class="hero-content">
            <p class="eyebrow">Book smarter. Play together.</p><h1>Your next game<br><span>starts here.</span></h1>
            <p>Reserve a court for your group or find other players to share a game with.</p>
            <div class="hero-actions">
                <a class="btn btn-lime" href="<?=e(url('book',['type'=>'private']))?>">Book a court <?=icon('arrow-right')?></a>
                <a class="btn btn-hero-outline" href="<?=e(url('community'))?>">Find a game</a>
            </div>
        </div>
    </section><?php
    if (($user['role']??'')==='customer' && ($next=myBookings((int)$user['user_id'],'upcoming')[0]??null)) {
        echo '<section class="block panel next-booking spread"><div><p class="eyebrow">Your next booking</p><h2>'.e($next['facility_name']).'</h2><p>'.e(when($next['start_datetime'])).' MYT</p></div>';
        linkTo('booking','View booking','btn btn-ink',['id'=>$next['booking_id']]); echo '</section>';
    }
    echo '<section class="block"><div class="section-head"><div><h2>Explore sports</h2></div>';
    echo '</div>'; sportTiles('play',[],true); echo '</section>';
    echo '<section class="block"><div class="section-head"><div><h2>Games looking for players</h2></div>';
    linkTo('community','Browse all games','btn btn-ink'); echo '</div>'; gameList(openGames([],3)); echo '</section>';
    ?><section class="block how"><div class="section-head"><div><h2>How ArenaOS works</h2></div><?php linkTo('help','Read the Help Centre','btn btn-outline-secondary'); ?></div><div class="steps-grid">
        <article><span class="step-number">01</span><?=icon('search')?><h3>Choose how to play</h3><p>Book a court for your group, find an open game or create your own.</p></article>
        <article><span class="step-number">02</span><?=icon('credit-card')?><h3>See your price first</h3><p>Choose a time and review the total before confirming payment.</p></article>
        <article><span class="step-number">03</span><?=icon('calendar-check')?><h3>You're ready to play</h3><p>Find your booking in My Bookings. For community games, check your final result before play.</p></article>
    </div></section></div><?php
}



function playHub(): void
{
    $args=[];
    if (isset($_GET['sport'])) $args['sport']=positive($_GET['sport']);
    $sport=array_column(sports(),'sport_name','sport_id')[$args['sport']??0]??null;
    heading('PLAY',$sport?'Play '.$sport:'How would you like to play?','Choose the option that suits you. You can review the price before paying.');
    $choices=[
        ['calendar-days','Book a Court','Reserve a whole court for your group and pay the full rental.','book',['type'=>'private'],'court.jpg','private','Book your court'],
        ['users','Find a Game','Join a community game. Pay only for the spots you reserve.','community',[],'badminton.jpg','join','Find open games'],
        ['circle-plus','Create a Game','Set up a shared game and let other players join.','book',['type'=>'community'],'futsal.jpg','create','Create your game'],
    ];
    echo '<div class="choices play-choices">';
    foreach ($choices as [$symbol,$title,$details,$route,$params,$picture,$variant,$action]) {
        echo '<a class="choice play-choice choice-'.e($variant).'" href="'.e(url($route,$args+$params)).'"><span class="choice-visual"><img loading="lazy" src="'.e(asset('images/'.$picture)).'" alt=""></span><span class="choice-copy"><span class="choice-icon">'.icon($symbol).'</span><strong>'.e($title).'</strong><span>'.e($details).'</span><span class="choice-action">'.e($action).' '.icon('arrow-right').'</span></span></a>';
    }
    echo '</div><section class="block"><div class="section-head"><div><p class="eyebrow">Prefer to start with a sport?</p><h2>Explore sports</h2></div></div>';
    sportTiles('play');echo '</section>';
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
    echo '<dl class="game-price-summary"><dt>Pay now / spot</dt><dd>'.money($s['upfront_price_per_player']).'</dd><dt>Final price / spot</dt><dd>'.money($s['estimated_price_per_player']).' – '.money($s['upfront_price_per_player']).'</dd></dl>';
}

function gameList(array $games): void
{
    if (!$games) {
        emptyState('No open games match right now. Try another date or sport, or start your own game.');
        echo '<div class="actions">';linkTo('book','Create a game','btn btn-lime',['type'=>'community']+array_intersect_key(array_filter($_GET),['sport'=>1]));linkTo('community','Explore all games','btn btn-outline-secondary');echo '</div>'; return;
    }
    echo '<div class="tiles">';
    foreach ($games as $s) {
        echo '<article class="panel game-card"><div class="game-card-body">'
            .'<p class="eyebrow">'.e($s['sport_name']).'</p><h3>'.e($s['format_name']).'</h3>'
            .'<p class="game-card-when">'.icon('map-pin').' '.e($s['facility_name']).'</p>'
            .'<p class="game-card-when">'.icon('calendar-days').' '.e(when($s['start_datetime'])).'–'.e(when($s['end_datetime'],'H:i')).' MYT</p>';
        echo '<div class="game-card-progress">';gameProgress($s);echo '</div>';
        echo '<div class="game-card-price">';priceRange($s);echo '</div>';
        echo '<p class="game-card-deadline">'.icon('clock').' Join before '.e(joinDeadline($s)).'</p>';
        linkTo('join','View game and join','btn btn-lime',['id'=>$s['booking_id']]+array_intersect_key($_GET,['sport'=>1,'date'=>1]));
        echo '</div></article>';
    }
    echo '</div>';
}

function catalogue(bool $community): void
{
    echo $community?'<div class="community-market">':'<div class="discipline-market">';
    heading($community?'COMMUNITY':'FACILITIES',$community?'Find a game':'Find your court',$community?'Discover open games, check the price and choose how many spots you need.':'Explore courts by sport, check prices and opening hours, then choose an available time.');
    if ($community) {
        echo '<div class="panel community-filters"><div class="game-sport-group"><span class="game-filter-label">Sport</span><nav class="game-sport-filters" aria-label="Filter by sport">';
        foreach ([''=>'All sports']+array_column(sports(),'sport_name','sport_id') as $id=>$label) {
            $selected=(string)$id===(string)($_GET['sport']??'');
            echo '<a class="btn '.($selected?'btn-ink':'btn-outline-secondary').'"'.($selected?' aria-current="true"':'').' href="'.e(url('community',array_filter(['sport'=>$id,'date'=>$_GET['date']??'']))).'">'.e($label).'</a>';
        }
        echo '</nav></div><form method="get" class="game-date-filter" aria-label="Filter by date">';
        if (!empty($_GET['sport'])) hidden('sport',positive($_GET['sport']));
        field('Date (optional)','date','date',$_GET['date']??'',false,['min'=>date('Y-m-d')]);
        echo '<div class="game-filter-actions">';cta('Apply','btn btn-ink');linkTo('community','Reset','btn btn-outline-secondary');echo '</div></form></div>';
    } else {
    if (!empty($_GET['sport'])) linkTo('facilities','Back to all sports','back-link');
    echo '<form method="get" class="panel inputs discover-filters" aria-label="'.($community?'Filter community games':'Filter facilities').'">';
    selectField('Sport','sport',[''=>'All sports']+array_column(sports(),'sport_name','sport_id'),$_GET['sport']??'');
    if ($community) field('Date (optional)','date','date',$_GET['date']??'',false,['min'=>date('Y-m-d')]);
    echo '<div class="actions">';cta('Show results','btn btn-ink');linkTo($community?'community':'facilities','Clear filters','btn btn-outline-secondary');echo '</div></form>';
    }
    echo '<section class="block"><div class="section-head"><div><p class="eyebrow">'.($community?'Join other players':'Browse by sport').'</p><h2>'.($community?'Upcoming open games':(empty($_GET['sport'])?'Explore sports':'Courts in this sport')).'</h2></div></div>';
    if ($community) {
        $games=openGames($_GET);
        echo '<div class="community-results"><p class="result-summary">'.count($games).' '.(count($games)===1?'open game':'open games').'</p>';
        linkTo('book','Create a game','btn btn-lime',['type'=>'community']+array_intersect_key(array_filter($_GET),['sport'=>1]));
        echo '</div>'; gameList($games);
    }
    else {
        $sport=($_GET['sport']??'')===''?0:positive($_GET['sport']);
        $courts=rows("SELECT f.*,s.sport_name,EXISTS(SELECT 1 FROM game_formats g WHERE g.sport_id=s.sport_id
            AND g.status='active' AND g.min_players<=f.max_capacity) AS game_possible
            FROM facilities f JOIN sports s USING(sport_id)
            WHERE s.status='active' AND f.status='active' AND (?=0 OR f.sport_id=?) ORDER BY s.sport_name,f.facility_name",[$sport,$sport]);
        if (!$courts) emptyState('No facilities match this sport. Try another sport.');
        elseif (!$sport) {
            $groups=[];
            foreach ($courts as $f) $groups[$f['sport_id']][]=$f;
            echo '<div class="discipline-grid">';
            foreach ($groups as $id=>$group) {
                $name=$group[0]['sport_name']; $rate=min(array_map(fn($f)=>min($f['off_peak_rate'],$f['peak_rate']),$group));
                echo '<article class="panel facility-card discipline-card">'.sportImage($name).'<div class="facility-card-body"><h3>'.e($name).'</h3><p class="facility-meta">'.icon('map-pin').' '.count($group).' '.(count($group)===1?'court':'courts').'</p><p class="facility-price"><strong>From '.money($rate).'/hr</strong></p>';
                linkTo('facilities','Explore courts','btn btn-ink',['sport'=>$id]); echo '</div></article>';
            }
            echo '</div>';
        } else {
            echo '<p class="result-summary">'.count($courts).' '.(count($courts)===1?'facility':'facilities').' to explore</p><div class="tiles">';
            foreach ($courts as $f) {
                $args=['sport'=>$f['sport_id'],'facility'=>$f['facility_id']];
                echo '<article class="panel facility-card">'.'<div class="facility-card-body"><p class="eyebrow">'.e($f['sport_name']).'</p><h3>'.e($f['facility_name']).'</h3><p class="facility-meta">'.icon('users').' Up to '.e($f['max_capacity']).' players</p><p class="facility-meta">'.icon('clock').' '.e(substr($f['opening_time'],0,5).'–'.substr($f['closing_time'],0,5)).' MYT</p>';
                echo '<p class="facility-meta">'.icon('calendar-check').' '.($f['booking_mode']==='both'?'Private &amp; community':($f['booking_mode']==='private'?'Private bookings':'Community games')).'</p>';
                echo '<p class="facility-price"><strong>From '.money(min($f['off_peak_rate'],$f['peak_rate'])).'/hr</strong><small>Rate depends on time of day</small></p><div class="facility-actions">';
                linkTo('facility','View details','btn btn-outline-secondary',['id'=>$f['facility_id']]);
                if ($f['booking_mode']!=='community') linkTo('book','Check availability','btn btn-ink',$args+['type'=>'private']);
                elseif ($f['game_possible']) linkTo('book','Create a game','btn btn-ink',$args+['type'=>'community']);
                echo '</div>';
                if ($f['booking_mode']==='community' && !$f['game_possible']) echo '<p class="muted">No eligible community game format is currently available.</p>';
                echo '</div></article>';
            }
            echo '</div>';
        }
    }
    echo '</section>';
    echo '</div>';
}



function helpCentre(): void
{
    echo '<div class="help-centre">';
    heading('HELP','How can we help?','Find answers about booking courts, joining games, payments and refunds.');
    echo '<div class="help-layout"><section class="panel help-faq" aria-labelledby="help-questions"><h2 id="help-questions">Frequently asked questions</h2>';
    foreach ([
        'How do I reserve a private court?'=>'Choose Play, then Book a court. Choose your sport, day and available time. Review the full rental before paying. Book 15 minutes to 14 days ahead.',
        'How do shared games work?'=>'Choose Create a game 3 hours to 7 days ahead, or Find a game to join one. One spot covers one person. Include yourself and any guests. The limit includes everyone, even players taking turns.',
        'How much will I pay?'=>'We divide the rental by the minimum spots and round up to the nearest sen. For RM 120 and 10 minimum spots you pay RM 12 each. If 15 join, you pay RM 8 each after a RM 4 refund. Individual shares may differ by one sen.',
        'When will I know if the game is on?'=>'Joining closes 90 minutes before play, even if the game fills earlier. If too few spots are paid for, everyone gets a full refund. Otherwise we confirm the game and refund any extra. Check My Bookings and Notifications.',
        'Can I cancel?'=>'Open My Bookings and select View booking more than two hours before play. Cancel a private court or withdraw your own spots for a refund. Even the person who created the game can only withdraw their own spots. The game closes if everyone leaves.',
        'Where is my refund?'=>'All payments are simulated. Open My Bookings and view your booking for the transaction history. If a refund is pending or failed, contact the centre with your booking number before retrying.'
    ] as $q=>$a) echo '<details><summary><span>'.e($q).'</span>'.icon('chevron-down').'</summary><p>'.e($a).'</p></details>';
    echo '</section><aside class="help-sidebar" aria-label="Useful links"><section class="panel">'.icon('book-open').'<h2>Booking policies</h2><p>Check booking windows, cancellation rules and refund conditions.</p>'; linkTo('policies','Read booking policies','btn btn-outline-secondary'); echo '</section><section class="panel help-play">'.icon('calendar-days').'<h2>Ready to play?</h2><p>Reserve a court or find a game to join.</p>'; linkTo('play','Go to Play','btn btn-ink'); echo '</section></aside></div></div>';
}


function facilityDetails(int $id): void
{
    $f=row("SELECT f.*,s.sport_name,EXISTS(SELECT 1 FROM game_formats g WHERE g.sport_id=s.sport_id
        AND g.status='active' AND g.min_players<=f.max_capacity) AS game_possible
        FROM facilities f JOIN sports s USING(sport_id)
        WHERE f.facility_id=? AND f.status='active' AND s.status='active'",[$id]);
    if (!$f) throw new DomainException('This facility is not available. Browse other courts.');
    linkTo('play','Back to Play','back-link');
    heading('FACILITIES',$f['facility_name'],$f['sport_name'].' · Times in Malaysia time (MYT)');
    echo '<div class="split facility-detail"><section class="panel facility-detail-main">'
        .sportImage($f['sport_name'],'facility-detail-image')
        .'<h2>About this court</h2><p>This facility is listed for '.e($f['sport_name']).'. Choose your date and time to check live availability and the exact rental price.</p>'
        .'<div class="facility-facts"><div>'.icon('users').'<span>Capacity</span><strong>Up to '.e($f['max_capacity']).' players</strong></div>'
        .'<div>'.icon('clock').'<span>Operating hours</span><strong>'.e(substr($f['opening_time'],0,5).'–'.substr($f['closing_time'],0,5)).' MYT</strong></div></div>'
        .'<p class="muted">Photo illustrates the sport; it may not show this exact court.</p></section>';
    echo '<aside class="panel facility-detail-aside"><p class="eyebrow">Court rental</p><h2>Hourly rates</h2>'
        .'<dl><dt>Off-peak</dt><dd>'.money($f['off_peak_rate']).'/hr</dd><dt>Peak</dt><dd>'.money($f['peak_rate']).'/hr</dd>'
        .'<dt>Peak hours</dt><dd>'.e(substr($f['peak_start'],0,5).'–'.substr($f['peak_end'],0,5)).' MYT</dd></dl>'
        .'<p>Exact prices are calculated for your chosen time, including sessions crossing peak hours.</p>';
    $args=['sport'=>$f['sport_id'],'facility'=>$id];
    if ($f['booking_mode']!=='community') linkTo('book','Check dates and times','btn btn-lime',['type'=>'private']+$args);
    if ($f['booking_mode']!=='private' && $f['game_possible']) linkTo('book','Create a community game','btn btn-outline-secondary mt-2',['type'=>'community']+$args);
    if ($f['booking_mode']==='community' && !$f['game_possible']) echo '<p class="muted">No eligible community game format is currently available for this court.</p>';
    echo '<small>Availability is confirmed when you finish booking.</small></aside></div>';
}

function aboutArena(): void
{
    echo '<div class="about-page">';
    heading('ARENAOS','About Us','One simple place to book courts, discover games and play together.');
    echo '<section class="about-intro"><div><p class="eyebrow">Book smarter. Play together.</p><h2>Made for the way people play</h2><p>Whether you have a full group or are looking for people to join, ArenaOS brings court reservations and community games together in a clear booking experience.</p></div>'
        .'<div class="about-image"><img src="'.e(asset('images/court.jpg')).'" alt="Sports court"></div></section>';
    echo '<section class="block"><div class="section-head"><h2>Three ways to play</h2></div><div class="steps-grid">'
        .'<article>'.icon('calendar-days').'<h3>Book a Court</h3><p>Choose a facility and time for a private group booking.</p></article>'
        .'<article>'.icon('users').'<h3>Find a Game</h3><p>Join an open game and reserve spots for yourself or guests.</p></article>'
        .'<article>'.icon('circle-plus').'<h3>Create a Game</h3><p>Start a shared booking and let others help fill the places.</p></article>'
        .'</div></section><section class="block"><div class="section-head"><h2>Explore our sports</h2></div>';
    sportTiles('play');echo '</section><div class="block actions">';linkTo('play','Find your next game','btn btn-ink');linkTo('help','Get help','btn btn-outline-secondary');echo '</div></div>';
}

function bookingPolicies(): void
{
    echo '<div class="policy-page">';
    linkTo('help','Back to Help Centre','back-link');
    heading('HELP CENTRE','Booking and refund policies','Know the booking rules, cancellation deadlines and refund terms. All times are MYT.');
    echo '<div class="policy-layout"><section class="panel"><h2>'.icon('calendar-days').' Booking windows</h2><dl>'
        .'<dt>Private court</dt><dd>15 minutes to 14 days before play</dd>'
        .'<dt>Community creation</dt><dd>3 hours to 7 days before play</dd>'
        .'<dt>Community joining</dt><dd>Until 90 minutes before play, subject to available spots</dd></dl>'
        .'<p>Operating hours, court capacity, game formats and actual prices depend on the selected facility.</p></section>'
        .'<section class="panel"><h2>'.icon('calendar-x').' Cancellations</h2><p>You can cancel a private booking or withdraw your own community spots more than two hours before play, subject to the booking status. After that, customer cancellation is closed.</p>'
        .'<p>A community game creator cannot cancel other customers’ reservations. If all participants leave, the game closes.</p></section>'
        .'<section class="panel"><h2>'.icon('users').' Community game payments</h2><p>You pay the upfront amount shown at checkout. When joining closes 90 minutes before play, the final cost is shared across paid spots.</p>'
        .'<p>If enough players have joined, your final share may be lower and the difference is refunded. If the minimum is not met, the game is cancelled and eligible successful payments are refunded in full. You will not be charged extra.</p>'
        .'<p>Fixed-size games must fill all required spots.</p></section>'
        .'<section class="panel"><h2>'.icon('receipt').' Payment records and refunds</h2><p>Payments and refunds in ArenaOS are simulated; no real money is transferred. Each transaction has a reference and a status. A pending or failed refund should not be treated as completed.</p>'
        .'<p>Check My Bookings and Payments for the latest record. Contact the sports centre with your booking reference if a transaction needs review.</p></section></div>';
    echo '<div class="block actions">';linkTo('play','Start a booking','btn btn-lime');linkTo('help','Help Centre','btn btn-outline-secondary');echo '</div></div>';
}
