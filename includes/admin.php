<?php
function adminPage(string $page): void
{
    $title=label(str_replace('admin-','',$page));
    $titles=['admin'=>'Overview','admin-danger'=>'Danger Zone','admin-bookings'=>'Bookings','admin-facilities'=>'Facilities','admin-customers'=>'Customers','admin-payments'=>'Payments','admin-formats'=>'Game Formats'];
    $descriptions=['admin'=>'Monitor upcoming bookings, community games and operational activity.','admin-facilities'=>'Manage court availability, rates and operating hours.','admin-sports'=>'Manage sports offered at the centre.','admin-formats'=>'Configure player requirements by sport.','admin-bookings'=>'Review reservations and their participants.','admin-customers'=>'Manage customer accounts and booking history.','admin-payments'=>'Review simulated transactions and settlement.','admin-reports'=>'Generate, print and export operational reports.'];
    heading('ADMINISTRATOR',$titles[$page]??$title,$descriptions[$page]??'');
    if (in_array($page,['admin-facilities','admin-sports','admin-formats'],true)) {
        echo '<nav class="admin-tabs facility-tabs" aria-label="Facility management">';
        foreach (['admin-facilities'=>'Facilities','admin-sports'=>'Sports','admin-formats'=>'Game Formats'] as $route=>$name) {
            echo '<a'.($route===$page?' aria-current="page"':'').' href="'.e(url($route)).'">'.e($name).'</a>';
        }
        echo '</nav>';
    }
    switch ($page) {
        case 'admin': adminReport(); break;
        case 'admin-reports': adminReport(); break;
        case 'admin-danger': dangerPage(); break;
        case 'admin-facilities': case 'admin-sports': case 'admin-formats': masterData(substr($page,6)); break;
        case 'admin-bookings': adminBookings(); break;
        case 'admin-customers': adminCustomers(); break;
        case 'admin-payments': adminPayments(); break;

    }
}
function chart(string $title,array $series,string $type='bar', array $options=[]): void
{
    echo '<section class="panel"><h2>'.e($title).'</h2>';
    if (!$series) { emptyState('No data for this period.'); echo '</section>'; return; }
    $data=['labels'=>array_keys($series),'values'=>array_values($series),'name'=>$title,'options'=>$options];
    echo '<div class="chart"><canvas role="img" aria-label="'.e($title).'" data-type="'.e($type).'" data-series="'.e(json_encode($data,JSON_THROW_ON_ERROR)).'"></canvas></div>';
    static $chartNumber=0;
    $dialogId='chart-values-'.(++$chartNumber);
    echo '<button type="button" class="btn chart-values-trigger" data-dialog="'.e($dialogId).'">'.icon('list').' View values</button>';
    echo '<dialog class="chart-values-dialog" id="'.e($dialogId).'" aria-labelledby="'.e($dialogId.'-title').'"><div class="chart-values-heading"><h2 id="'.e($dialogId.'-title').'">'.e($title).'</h2><form method="dialog"><button type="submit" class="btn chart-values-close" aria-label="Close">'.icon('x').'</button></form></div><div class="chart-values-body"><dl>';
    foreach ($series as $key=>$value) echo '<dt>'.e($key).'</dt><dd>'.e(($options['unit']??'')==='RM'?money($value):(($options['unit']??'')==='%'?number_format($value,2).'%':$value)).'</dd>';
    echo '</dl></div></dialog></section>';
}
function masterSpec(string $kind): array
{
    return match($kind) {
        'sports'=>['sports','sport_id',['sport_name'=>['Sport name','text']]],
        'formats'=>['game_formats','format_id',['sport_id'=>['Sport','sport'],'format_name'=>['Format name','text'],'target_players'=>['Maximum spots','number'],'min_players'=>['Minimum paid spots','number']]],
        'facilities'=>['facilities','facility_id',['sport_id'=>['Sport','sport'],'facility_name'=>['Facility name','text'],'max_capacity'=>['Capacity','number'],'booking_mode'=>['Booking mode','mode'],'peak_rate'=>['Peak rate (RM/hour)','decimal'],'off_peak_rate'=>['Off-peak rate (RM/hour)','decimal'],'peak_start'=>['Peak starts','time'],'peak_end'=>['Peak ends','time'],'opening_time'=>['Opens','time'],'closing_time'=>['Closes','time']]],
        default=>throw new DomainException('Unknown record type.'),
    };
}
function metrics(array $values): void
{
    $financial=($_GET['page']??'')==='admin-payments';
    echo '<dl class="'.($financial?'admin-financial-summary':'admin-record-summary').'" aria-label="'.($financial?'Financial summary':'Record summary').'">';
    foreach ($values as $label=>$value) echo '<div><dt>'.e($label).'</dt><dd>'.e($value).'</dd></div>';
    echo '</dl>';
}
function queryLink(string $text,array $args,string $page=''): string
{
    return '<a href="'.e(url($page?:$_GET['page'],$args)).'">'.e($text).'</a>';
}
function pagination(array $records): array
{
    $perPage=20;
    $total=count($records);
    $pages=max(1,(int)ceil($total/$perPage));
    $n=min($pages,positive($_GET['p']??1));
    $args=$_GET; unset($args['page'],$args['p'],$args['export']);
    $first=$total?($n-1)*$perPage+1:0;
    $last=min($n*$perPage,$total);
    echo '<nav class="pager admin-list-pager" aria-label="Results pages"><span class="pager-summary">Showing '.$first.'–'.$last.' of '.$total.' records</span>';
    if ($pages>1) {
        echo '<div class="pager-controls">';
        if ($n>1) echo queryLink('Previous',$args+['p'=>$n-1]);
        else echo '<span class="pager-disabled" aria-disabled="true">Previous</span>';
        echo '<span class="pager-current">Page '.$n.' of '.$pages.'</span>';
        if ($n<$pages) echo queryLink('Next',$args+['p'=>$n+1]);
        else echo '<span class="pager-disabled" aria-disabled="true">Next</span>';
        echo '</div>';
    }
    echo '</nav>';
    return array_slice($records,($n-1)*$perPage,$perPage);
}
function recordFilters(array $records,array $search,array $sort,array $filters=[],string $defaultDirection='asc',array $preserve=[]): array
{
    $booking=($_GET['page']??'')==='admin-bookings';
    echo '<form method="get" class="panel filter-grid admin-filter-toolbar"'.($booking?' id="booking-filters"':'').'>'; 
    hidden('page',$_GET['page']??'admin');
    $filterTitle=match($_GET['page']??'admin') {
        'admin-bookings'=>'Booking filters','admin-facilities'=>'Facility filters','admin-sports'=>'Sport filters',
        'admin-formats'=>'Game format filters','admin-customers'=>'Customer filters','admin-payments'=>'Payment record filters',
        default=>'Record filters',
    };
    adminFilterHeading($filterTitle);
    foreach ($preserve as $key=>$v) hidden($key,$v);
    $q=trim((string)($_GET['q']??'')); field('Search','q','search',$q,false);
    foreach ($filters as $column=>[$title,$options]) {
        if ($booking && $column==='facility_id') {
            echo '<label class="field"><span>Court</span><select class="form-select" name="facility_id"><option value="">All courts</option>';
            foreach ($options as $id=>$court) echo '<option value="'.e($id).'" data-sport="'.e($court['sport_id']).'"'.((string)$id===($_GET['facility_id']??'')?' selected':'').'>'.e($court['facility_name']).'</option>';
            echo '</select></label>';
        } else selectField($title,$column,[''=>'All']+$options,$_GET[$column]??'');
    }
    $q=trim((string)($_GET['q']??''));
    $order=$_GET['order']??array_key_first($sort);
    if (!isset($sort[$order]) || !in_array($_GET['direction']??$defaultDirection,['asc','desc'],true)) throw new DomainException('Choose a valid sort order.');
    $dir=($_GET['direction']??$defaultDirection)==='desc'?'desc':'asc';
    hidden('order',$order); hidden('direction',$dir); adminFilterActions($_GET['page']??'admin',$preserve); echo '</form>';
    $_GET['order']=$order; $_GET['direction']=$dir;
    $result=array_filter($records,static function($r) use($filters,$search,$q){
        foreach ($filters as $column=>$unused) if (($_GET[$column]??'')!=='' && (string)$r[$column]!==$_GET[$column]) return false;
        return $q==='' || stripos(implode(' ',array_intersect_key($r,array_flip($search))),$q)!==false;
    });
    usort($result,static fn($a,$b)=>($dir==='desc'?-1:1)*(is_numeric($a[$order]) && is_numeric($b[$order])?($a[$order]<=>$b[$order]):strnatcasecmp($a[$order],$b[$order])));
    return $result;
}
function stateMetrics(array $records): void
{
    $active=count(array_filter($records,static fn($r)=>$r['status']==='active'));
    metrics(['Total'=>count($records),'Active'=>$active,'Inactive'=>count($records)-$active]);
}
function rowActions(string $label,string $content): string
{
    static $number=0;
    $id='admin-actions-'.(++$number);
    return '<button type="button" class="btn booking-view-btn admin-actions-btn" aria-haspopup="dialog" data-dialog="'.e($id).'" aria-label="'.e('Actions for '.$label).'">'.icon('more-horizontal').' Actions</button><dialog class="chart-values-dialog admin-actions-dialog" id="'.e($id).'" aria-labelledby="'.e($id.'-title').'"><div class="chart-values-heading"><h2 id="'.e($id.'-title').'">'.e($label).'</h2><form method="dialog"><button class="btn chart-values-close" aria-label="Close">'.icon('x').'</button></form></div><div class="action-list">'.$content.'</div></dialog>';
}

function actionForm(string $action,array $args,string $text): string
{
    ob_start(); echo '<form method="post" data-confirm="'.e($text.'?').'">';
    hidden('action',$action); hidden('csrf',token());
    foreach ($args as $k=>$v) hidden($k,$v);
    cta($text,''); echo '</form>'; return ob_get_clean();
}
function adminViewLink(string $page,array $args,string $description): string
{
    return '<a class="btn booking-view-btn" aria-label="'.e($description).'" href="'.e(url($page,$args)).'">'.icon('eye').' View</a>';
}
function adminViewRecord(string $title,array $fields,string $actions=''): string
{
    static $number=0;
    $id='admin-record-view-'.(++$number);
    $html='<button type="button" class="btn booking-view-btn" aria-haspopup="dialog" data-dialog="'.e($id).'" aria-label="'.e('View '.$title).'">'.icon('eye').' View</button><dialog class="chart-values-dialog admin-record-dialog" id="'.e($id).'" aria-labelledby="'.e($id.'-title').'"><div class="chart-values-heading"><h2 id="'.e($id.'-title').'">'.e($title).'</h2><form method="dialog"><button class="btn chart-values-close" aria-label="Close">'.icon('x').'</button></form></div><div class="chart-values-body"><dl>';
    foreach ($fields as $label=>$value) {
        $status=in_array(strtolower($label),['status','booking status','payment status','recovery status'],true);
        $key=str_replace(' ','_',strtolower((string)$value));
        $display=$status && in_array($key,['active','inactive','confirmed','completed','cancelled','expired','forming','at_risk','pending_payment','successful','failed','pending','recovered','financial_offer','player_search','not_started','not_applicable'],true)?badge($key):e($value);
        $html.='<div class="admin-record-field"><dt>'.e($label).'</dt><dd>'.$display.'</dd></div>';
    }
    $parts=explode('<dialog',$html,2);
    return rowActions($title,$parts[0].$actions).'<dialog'.$parts[1].'</dl></div></dialog>';
}
function masterData(string $kind): void
{
    [$table,$pk,$spec]=masterSpec($kind);
    $id=isset($_GET['id'])?positive($_GET['id']):0;
    $item=$id?row("SELECT * FROM $table WHERE $pk=?",[$id]):[];
    if ($id && !$item) throw new DomainException('Record unavailable.');
    $sports=array_column(rows('SELECT sport_id,sport_name FROM sports ORDER BY sport_name'),'sport_name','sport_id');
    $singular=['facilities'=>'facility','sports'=>'sport','formats'=>'game format'][$kind];
    $name=['facilities'=>'facility_name','sports'=>'sport_name','formats'=>'format_name'][$kind];
    $records=$kind==='facilities'
        ? rows('SELECT f.*, EXISTS(SELECT 1 FROM bookings b WHERE b.facility_id=f.facility_id) AS has_bookings FROM facilities f ORDER BY f.facility_id')
        : rows("SELECT * FROM $table ORDER BY $pk");
    $filters=['status'=>['Status',['active'=>'Active','inactive'=>'Inactive']]];
    if ($kind!=='sports') $filters['sport_id']=['Sport',$sports];
    $sort=[$name=>'Name','status'=>'Status'];
    foreach ($records as &$r) $r['sport_name']=$sports[$r['sport_id']]??$r['sport_name']??'';
    unset($r);
    if ($kind==='formats') $sort+=['target_players'=>'Maximum spots'];
    if ($kind==='facilities') $sort+=['max_capacity'=>'Capacity','peak_rate'=>'Peak rate','opening_time'=>'Opening time'];
    echo '<div class="admin-list-heading"><h2>'.e(ucfirst($kind==='formats'?'game formats':$kind)).'</h2><button type="button" class="btn btn-lime" data-dialog="master-new" aria-haspopup="dialog">'.icon('plus').' Add '.e($singular).'</button></div>';
    stateMetrics($records);
    $filtered=recordFilters($records,[$name,'sport_name'],$sort,$filters);
    $records=$filtered;
    if (isset($_GET['view']) && $item) {
        echo '<section class="panel"><h2>'.e($item[$name]).'</h2><dl>';
        foreach ($spec as $k=>[$title,$type]) echo '<dt>'.e($title).'</dt><dd>'.e($type==='sport'?$sports[$item[$k]]:$item[$k]).'</dd>';
        echo '</dl></section>';
    }

    foreach (($item && !isset($_GET['view'])?['new'=>[],'edit'=>$item]:['new'=>[]]) as $mode=>$values) {
        $retry=($_POST['action']??'')==='master' && ($_POST['kind']??'')===$kind
            && ($_POST['id']??'')===(string)($values[$pk]??0);
        if ($retry) $values=array_replace($values,array_intersect_key($_POST,$spec+['status'=>true]));
        echo '<dialog id="master-'.$mode.'" aria-label="'.e($singular).' form"'.($retry || ($mode==='edit' && ($_POST['action']??'')!=='master')?' data-open':'').'><form method="dialog"><button class="btn float-end" aria-label="Close">×</button></form><h2>'.($mode==='edit'?'Edit':'Add').' '.e($singular).'</h2>';
        if ($retry && isset($GLOBALS['error'])) echo '<p role="alert" class="alert alert-warning">'.e($GLOBALS['error']).'</p>';
        formOpen('master','stack'); hidden('kind',$kind); hidden('id',$values[$pk]??0);
        foreach ($spec as $column=>[$label,$type]) {
            $section=match($column){'sport_id','sport_name'=>'Basic information','peak_rate'=>'Rental pricing','peak_start'=>'Operating hours','target_players'=>'Player requirements',default=>null};
            if ($section) echo '<strong>'.e($section).'</strong>';
            if ($type==='sport') selectField($label,$column,$sports,$values[$column]??($_GET['sport_id']??''));
            elseif ($type==='mode') selectField($label,$column,['both'=>'Both','private'=>'Private only','community'=>'Community only'],$values[$column]??'both');
            elseif ($type==='time') {
                if (in_array($column,['peak_start','opening_time'],true)) echo '<fieldset class="admin-time-range"><legend>'.($column==='peak_start'?'Peak hours':'Opening hours').' (24-hour)</legend><div class="admin-time-range-fields">';
                echo '<label class="field admin-time-field"><span>'.(in_array($column,['peak_start','opening_time'],true)?'Start':'End').' <span aria-hidden="true">*</span></span><input class="form-control" data-time-wheel type="text" name="'.e($column).'" value="'.e(substr($values[$column]??'',0,5)).'" placeholder="HH:MM" pattern="([01][0-9]|2[0-3]):[0-5][0-9]" maxlength="5" required title="Enter time in 24-hour HH:MM format."></label>';
                if (in_array($column,['peak_end','closing_time'],true)) echo '</div></fieldset>';
            }
            else field($label,$column,$type==='decimal'?'text':$type,$values[$column]??'');
        }
        if ($kind==='formats') echo '<small>The maximum includes players taking turns. Only courts that fit exactly the minimum can have a fixed game size.</small>';
        selectField('Status','status',['active'=>'Active','inactive'=>'Inactive'],$values['status']??'active'); cta('Save '.$singular); echo '</form></dialog>';
    }
    $data=[];
    foreach (pagination($records) as $r) {
        $id=$r[$pk]; $args=['kind'=>$kind,'id'=>$id];
        $menu=queryLink('Edit',['id'=>$id]);
        if ($kind==='sports') $menu.=queryLink('Facilities',['sport_id'=>$id],'admin-facilities').queryLink('Game formats',['sport_id'=>$id],'admin-formats');
        $state=$r['status']==='active'?'inactive':'active';
        $menu.=actionForm('master-state',$args+['status'=>$state],$state==='active'?'Activate':'Deactivate');

        $cells=[e($r[$name]).($kind==='sports'?'':'<small>'.e($r['sport_name']).'</small>')];
        if ($kind==='facilities') {
            $cells[]=e($r['max_capacity']).'<small>'.e(label($r['booking_mode'])).'</small>'; $cells[]=money($r['peak_rate']).' peak<small>'.money($r['off_peak_rate']).' off-peak</small>';
            $cells[]=e(when($r['opening_time'],'H:i').'–'.when($r['closing_time'],'H:i')).'<small>Peak '.e(when($r['peak_start'],'H:i').'–'.when($r['peak_end'],'H:i')).'</small>';
        }
        if ($kind==='formats') $cells[]=e($r['target_players']) . ' maximum · '.e($r['min_players']).' minimum';
        $fields=[];
        foreach ($spec as $key=>[$title,$type]) $fields[$title]=$type==='sport'?($sports[$r[$key]]??'—'):($type==='decimal'?money($r[$key]):($type==='time'?when($r[$key],'H:i'):$r[$key]));
        $fields['Status']=label($r['status']);
        $data[]=[...$cells,badge($r['status']),adminViewRecord($r[$name],$fields,$menu)];
    }
    $titles=match($kind){'facilities'=>['Facility / sport','Capacity','Rates per hour','Hours'],'formats'=>['Format / sport','Players'],default=>['Sport']};
    $keys=match($kind){'facilities'=>[$name,'max_capacity','peak_rate','opening_time','status'],'formats'=>[$name,'target_players','status'],default=>[$name,'status']};
    table([...$titles,'Status','Actions'],$data,$keys);
}
function saveMaster(): never
{
    $kind=(string)($_POST['kind']??'');
    [$table,$pk,$spec]=masterSpec($kind);
    $id=($_POST['id']??null)==='0'?0:positive($_POST['id']??null);
    $values=[];
    foreach ($spec as $column=>[$label,$type]) {
        $value=trim((string)($_POST[$column]??''));
        if ($value==='') throw new DomainException('Complete all required fields.');
        if (in_array($type,['sport','number'],true)) $value=positive($value);
        if ($type==='mode' && !in_array($value,['both','private','community'],true)) throw new DomainException('Choose a booking mode.');
        if ($type==='text' && strlen($value)>($column==='facility_name'?100:80)) throw new DomainException('This name is too long.');
        if ($type==='decimal' && (!preg_match('/^\d{1,8}(\.\d{1,2})?$/D',$value) || $value<=0)) throw new DomainException('Enter positive hourly rates in RM.');
        if ($type==='time') $value=bookingTime('2000-01-01',$value)->format('H:i:s');
        $values[$column]=$value;
    }
    $values['status']=accountState();
    if ($kind==='formats' && $values['min_players']>=$values['target_players']) throw new DomainException('Set the format maximum above the minimum.');
    if ($kind==='facilities' && ($values['opening_time']>$values['peak_start'] || $values['peak_start']>=$values['peak_end'] || $values['peak_end']>$values['closing_time'])) throw new DomainException('The peak interval must be within opening hours.');
    db()->beginTransaction();
    try {
        if (isset($values['sport_id'])) {
            $sport=row('SELECT status FROM sports WHERE sport_id=? FOR SHARE',[$values['sport_id']]);
            if (!$sport || ($values['status']==='active' && $sport['status']!=='active')) throw new DomainException('Choose an active sport before enabling this record.');
        }
        if ($id) {
            $before=row("SELECT * FROM $table WHERE $pk=? FOR UPDATE",[$id]);
            if (!$before) throw new DomainException('Record unavailable.');
            if ($values['status']==='inactive' && $before['status']==='active') checkDeactivation($kind,$id);
            if ($kind==='facilities' || $kind==='formats') {
                if ($kind==='formats' && $before['format_name']!==$values['format_name']) checkDeactivation($kind,$id);
                $reference=$kind==='formats'?'format_id':'facility_id';
                if ($before['sport_id']!=$values['sport_id'] && row("SELECT booking_id FROM bookings WHERE $reference=? LIMIT 1",[$id])) throw new DomainException('The sport cannot be reassigned after bookings reference this record.');
                if ($kind==='facilities' && row("SELECT booking_id FROM bookings WHERE facility_id=? AND status IN ('confirmed','forming','at_risk','pending_payment')
                    AND end_datetime>NOW() AND ((?<>'both' AND booking_type<>?) OR player_count>? OR TIME(start_datetime)<? OR TIME(end_datetime)>?) LIMIT 1",
                    [$id,$values['booking_mode'],$values['booking_mode'],$values['max_capacity'],$values['opening_time'],$values['closing_time']])) throw new DomainException('The new mode, hours or capacity conflict with an existing reservation.');
            }
            if ($kind==='sports' && $before['sport_name']!==$values['sport_name']) checkDeactivation($kind,$id);
            $assignments=implode(',',array_map(static fn($key)=>"$key=?",array_keys($values)));
            rows("UPDATE $table SET $assignments WHERE $pk=?",[...array_values($values),$id]);
        } else {
            $fields=implode(',',array_keys($values)); $markers=implode(',',array_fill(0,count($values),'?'));
            rows("INSERT INTO $table ($fields) VALUES ($markers)",array_values($values));
        }
        db()->commit();
    } catch (Throwable $ex) { if (db()->inTransaction()) db()->rollBack(); throw $ex; }
    flash('Record saved.'); go('admin-'.$kind);
}
function adminBookingDetail(array $b,array $payments,array $participants): void
{
    $community=$b['booking_type']==='community';
    $gross=$refund=0;
    foreach ($payments as $p) {
        if ($p['payment_status']!=='successful') continue;
        $amount=(int)str_replace('.','',(string)$p['amount']);
        if ($p['transaction_type']==='refund') $refund+=$amount; else $gross+=$amount;
    }
    $total=(int)str_replace('.','',(string)$b['total_amount']);
    $net=$gross-$refund;
    $closed=in_array($b['status'],['cancelled','expired'],true);
    $balance=$closed?0:max(0,$total-$net);
    $paymentStatus=$closed?($net===0?'Settled':'Review refund'):($net>$total||$net<0?'Review balance':($net===$total?'Paid':($net>0?'Partially paid':'Unpaid')));
    if ($b['settlement_status']==='pending') {
        $expected=0;
        foreach ($participants as $participant) if ($participant['status']==='active') $expected+=(int)str_replace('.','',$participant['participant_fee']);
        $paymentStatus=$net===$expected && strtotime($b['start_datetime'])>time()+5400?'Awaiting final price':'Review payments';
    }
    $minutes=(int)((strtotime($b['end_datetime'])-strtotime($b['start_datetime']))/60);
    echo '<section class="booking-detail"><header class="booking-detail-header"><div><h2>Booking #'.e($b['booking_id']).'</h2>'.badge($b['status']).'</div><a class="btn" href="'.e(url('admin-bookings')).'">'.icon('arrow-left').' Back to Bookings</a></header>';
    echo '<section class="panel booking-detail-panel"><h2>Booking overview</h2><dl class="booking-detail-grid">';
    foreach (['Customer'=>$b['customer_name'],'Booking type'=>label($b['booking_type']),'Sport'=>$b['sport_name'],'Facility'=>$b['facility_name'],'Session date'=>when($b['start_datetime'],'j M Y'),'Start time'=>when($b['start_datetime'],'H:i'),'End time'=>when($b['end_datetime'],'j M Y, H:i'),'Duration'=>intdiv($minutes,60).'h '.($minutes%60).'m'] as $name=>$value) echo '<div><dt>'.e($name).'</dt><dd>'.e($value).'</dd></div>';
    echo '</dl></section><section class="panel booking-detail-panel"><div class="booking-detail-heading"><h2>Payment summary</h2><span class="status '.($paymentStatus==='Paid'||$paymentStatus==='Settled'?'status-successful':'status-pending').'">'.e($paymentStatus).'</span></div><dl class="booking-detail-grid booking-payment-grid">';
    foreach (['Booking amount'=>$total,'Amount paid'=>$gross,'Refunds'=>$refund,'Outstanding balance'=>$balance] as $name=>$value) echo '<div><dt>'.e($name).'</dt><dd>'.e(money($value/100)).'</dd></div>';
    echo '</dl><p class="muted booking-detail-note">Simulated payments. Outstanding balance is the remaining rental amount, not an individual player charge.'.($closed?' Cancelled or expired bookings have no rental balance due.':'').'</p></section>';
    if ($community) {
        echo '<section class="panel booking-detail-panel"><h2>Community participants</h2>';
        if ($b['recovery_status']!=='not_applicable' && $b['recovery_status']!=='not_started') echo '<details class="booking-recovery"><summary>Recovery information '.badge($b['recovery_status']).'</summary><p>'.e($b['recovery_arrangement']??'').'</p></details>';
        if ($b['settlement_status']!=='not_applicable') {
            $game=row('SELECT * FROM vw_community_sessions WHERE booking_id=?',[$b['booking_id']]);
            echo '<p>'.badge($b['settlement_status']).' · '.e($game['joined_players']).' paid / '.e($b['player_limit']).' limit · '.e($b['min_players']).' minimum · '.money($b['upfront_price_per_player']).' upfront per spot</p>';
            echo '<p>Deadline '.e(joinDeadline($game)).($b['settled_at']?' · Processed '.e(when($b['settled_at'])):'').'</p>';
        }
        table(['Customer','Spots','Status','Active share'],array_map(static fn($p)=>[e($p['full_name']),e($p['player_count']),badge($p['status']),$p['status']==='active'?money($p['participant_fee']):'—'],$participants));
        echo '</section>';
    }
    echo '<section class="booking-detail-history"><h2>Transaction history</h2>';
    table(['Reference','Date','Type','Amount','Status'],array_map(static function($p) {
        $ref=$p['transaction_reference'];
        $short=strlen($ref)>22?substr($ref,0,10).'…'.substr($ref,-8):$ref;
        return ['<details class="booking-reference"><summary>'.e($short).'</summary><span>'.e($ref).'</span></details>',e(when($p['payment_date'],'j M Y, H:i')),e(label($p['transaction_type'])),money($p['amount']),badge($p['payment_status'])];
    },$payments));
    echo '</section></section>';
}
function adminBookings(): void
{
    $id=isset($_GET['id'])?positive($_GET['id']):0;
    if ($id) {
        $b=row('SELECT d.*,b.recovery_arrangement,b.settlement_status,b.min_players,b.player_limit,b.upfront_price_per_player,b.settled_at FROM vw_booking_details d JOIN bookings b USING(booking_id) WHERE d.booking_id=?',[$id]);
        if (!$b) throw new DomainException('Booking unavailable.');
        $payments=rows('SELECT * FROM payments WHERE booking_id=? ORDER BY payment_id',[$id]);
        $participants=$b['booking_type']==='community'?rows('SELECT p.*,u.full_name FROM participants p JOIN users u USING(user_id) WHERE booking_id=?',[$id]):[];
        adminBookingDetail($b,$payments,$participants);
        return;
    }
    $data=rows("SELECT d.*,b.settlement_status,b.facility_id,b.user_id,f.sport_id FROM vw_booking_details d JOIN bookings b USING(booking_id) JOIN facilities f ON f.facility_id=b.facility_id");
    $counts=array_count_values(array_column($data,'status'));
    $summary=['Total'=>count($data),'Confirmed'=>$counts['confirmed']??0,'Forming'=>$counts['forming']??0,'Completed'=>$counts['completed']??0,'Cancelled'=>$counts['cancelled']??0];
    $preserve=[];
    foreach (['customer'=>'user_id','facility'=>'facility_id'] as $key=>$column) if (isset($_GET[$key])) {
        $preserve[$key]=positive($_GET[$key]);
        $data=array_filter($data,fn($r)=>$r[$column]==$preserve[$key]);
    }
    $sports=array_column(rows('SELECT sport_id,sport_name FROM sports ORDER BY sport_name'),'sport_name','sport_id');
    $courts=array_column(rows('SELECT facility_id,facility_name,sport_id FROM facilities ORDER BY facility_name'),null,'facility_id');
    echo '<div id="booking-results">';
    metrics($summary);
    $data=recordFilters($data,['customer_name','facility_name','booking_id'],['start_datetime'=>'Session date/time','booking_id'=>'Booking number','facility_name'=>'Facility','status'=>'Status','total_amount'=>'Rental'],['status'=>['Status',array_combine(array_keys($counts),array_map('label',array_keys($counts)))],'sport_id'=>['Sport category',$sports],'facility_id'=>['Court',$courts]],'desc',$preserve);
    table(['Booking / customer','Facility / sport','Session','Status','Rental','Actions'],array_map(static fn($b)=>[
        queryLink('#'.$b['booking_id'],['id'=>$b['booking_id']]).'<small>'.e($b['customer_name']).'</small>',e($b['facility_name']).'<small>'.e($b['sport_name']).'</small>',e(when($b['start_datetime'],'j M Y, H:i')).'<small>'.e(label($b['booking_type'])).'</small>',badge($b['status']),money($b['total_amount']),adminViewRecord('Booking #'.$b['booking_id'],['Customer'=>$b['customer_name'],'Booking type'=>label($b['booking_type']),'Sport'=>$b['sport_name'],'Facility'=>$b['facility_name'],'Start'=>when($b['start_datetime'],'j M Y, H:i'),'End'=>when($b['end_datetime'],'j M Y, H:i'),'Status'=>label($b['status']),'Rental'=>money($b['total_amount'])]+($b['booking_type']==='community'?['Settlement status'=>label($b['settlement_status'])]:[]))],pagination($data)),['booking_id','facility_name','start_datetime','status','total_amount']);
    echo '</div>';
}
function adminCustomers(): void
{
    echo '<p class="muted">Deactivation blocks sign-in. Customers with ongoing or upcoming reservations must remain active.</p>';
    $records=rows("SELECT user_id,full_name,email,phone,status,(SELECT COUNT(*) FROM bookings b WHERE b.user_id=u.user_id) bookings FROM users u WHERE role='customer'");
    $allRecords=$records;
    stateMetrics($allRecords);
    $records=recordFilters($records,['full_name','email'],['full_name'=>'Name','bookings'=>'Bookings','status'=>'Status'],['status'=>['Status',['active'=>'Active','inactive'=>'Inactive']]]);
    $data=[];
    foreach (pagination($records) as $u) {
        $active=$u['status']==='active';
        $data[]=[e($u['full_name']).'<small>'.e($u['email']).'</small>',queryLink($u['bookings'].' bookings',['customer'=>$u['user_id']],'admin-bookings'),badge($u['status']),adminViewRecord($u['full_name'],['Customer ID'=>$u['user_id'],'Name'=>$u['full_name'],'Email'=>$u['email'],'Phone'=>$u['phone'],'Status'=>label($u['status']),'Initiated bookings'=>$u['bookings']],actionForm('customer-status',['id'=>$u['user_id'],'status'=>$active?'inactive':'active'],$active?'Deactivate account':'Activate account'))];
    }
    table(['Customer','Initiated bookings','Status','Actions'],$data,['full_name','bookings','status']);
}
function shortPaymentReference(string $reference): string
{
    return strlen($reference)>22?substr($reference,0,12).'…'.substr($reference,-8):$reference;
}
function paymentReferenceDisplay(string $reference): string
{
    return '<span class="payment-reference" title="'.e($reference).'">'.e(shortPaymentReference($reference)).'</span>';
}
function adminPayments(): void
{
    $range=dateRange();
    $transactions=rows("SELECT p.*,original.transaction_reference original_reference FROM payments p
        LEFT JOIN payments original ON p.original_payment_id=original.payment_id
        WHERE p.payment_date>=? AND p.payment_date<DATE_ADD(?,INTERVAL 1 DAY) ORDER BY p.payment_id DESC",$range);
    $ledger=rows("SELECT v.*,b.booking_type,u.full_name customer_name,b.settlement_status,b.start_datetime<=NOW()+INTERVAL 90 MINUTE due,
        (SELECT COALESCE(SUM(participant_fee),0) FROM participants WHERE booking_id=b.booking_id AND status='active') expected,
        EXISTS(SELECT 1 FROM payments WHERE booking_id=b.booking_id AND payment_status='pending') uncertain
        FROM vw_payment_summary v JOIN bookings b USING(booking_id) JOIN users u ON u.user_id=b.user_id
        WHERE b.start_datetime>=? AND b.start_datetime<DATE_ADD(?,INTERVAL 1 DAY)",$range);
    $gross=$refund=$review=0;
    foreach ($transactions as $r) if ($r['payment_status']==='successful') {
        $amount=(int)str_replace('.','',$r['amount']);
        if ($r['transaction_type']==='refund') $refund+=$amount; else $gross+=$amount;
    }
    foreach ($ledger as &$r) {
        $net=(int)str_replace('.','',$r['net_payment']); $total=(int)str_replace('.','',$r['total_amount']);
        $flag=match($r['booking_status']) {
            'cancelled','expired'=>$net!=0,
            'confirmed','completed'=>$net!=$total,
            'forming'=>$r['due'] || $net!==(int)str_replace('.','',$r['expected']),
            default=>$net<0 || $net>$total,
        };
        $flag=$flag || $r['uncertain'];
        $r['review']=$flag?'Review':'Within expected range'; $review+=(int)$flag;
    }
    unset($r);
    dateFilter($range);
    metrics(['Total collections'=>money($gross/100),'Total refunds'=>money($refund/100),'Net collections'=>money(($gross-$refund)/100),'Bookings to review'=>$review]);
    echo '<p class="muted">Financial figures reflect simulated transactions. Collections use payment dates; booking balances use session dates.</p>';
    $tabs=['reconciliation'=>'Booking payments','transactions'=>'Transactions','refunds'=>'Refunds'];
    $tab=$_GET['tab']??'reconciliation';
    if (!isset($tabs[$tab])) throw new DomainException('Invalid payment section.');
    $period=array_intersect_key($_GET,array_flip(['period','from','to']));
    echo '<nav class="admin-tabs" aria-label="Payment sections">'; foreach ($tabs as $k=>$v) echo '<a'.($k===$tab?' aria-current="page"':'').' href="'.e(url('admin-payments',['tab'=>$k]+$period)).'">'.e($v).'</a>'; echo '</nav><h2>'.e($tabs[$tab]).'</h2>';
    if ($tab==='reconciliation') {
        echo '<p class="muted">Booking start dates determine this list. Balances include all successful movements for each booking.</p>';
        $list=recordFilters($ledger,['booking_id','customer_name','booking_type','booking_status','review'],['booking_id'=>'Booking','customer_name'=>'Customer','booking_type'=>'Type','booking_status'=>'Status','total_amount'=>'Booking amount','net_payment'=>'Net paid','review'=>'Review'],['review'=>['Reconciliation',['Review'=>'Review','Within expected range'=>'Within expected range']]],'desc',['tab'=>$tab]+$period);
        table(['Booking','Customer','Type','Status','Booking amount','Net paid','Review','Actions'],array_map(static fn($r)=>[queryLink('#'.$r['booking_id'],['id'=>$r['booking_id']],'admin-bookings'),e($r['customer_name']),e(label($r['booking_type'])),badge($r['booking_status']),money($r['total_amount']),money($r['net_payment']),$r['review']==='Review'?'<strong class="text-danger">Review</strong>':e($r['review']),adminViewRecord('Booking #'.$r['booking_id'].' reconciliation',['Booking status'=>label($r['booking_status']),'Charges'=>money($r['total_paid']),'Refunds'=>money($r['total_refunded']),'Net'=>money($r['net_payment']),'Review'=>$r['review']])],pagination($list)),['booking_id','customer_name','booking_type','booking_status','total_amount','net_payment','review']);
    } else {
        if ($tab==='refunds') $transactions=array_filter($transactions,static fn($p)=>$p['transaction_type']==='refund');
        $list=recordFilters($transactions,['transaction_reference','original_reference','booking_id','transaction_type'],['payment_date'=>'Date','amount'=>'Amount','booking_id'=>'Booking','transaction_reference'=>'Reference','transaction_type'=>'Type','payment_status'=>'Status'],['payment_status'=>['Status',['successful'=>'Successful','failed'=>'Failed','pending'=>'Pending']]],'desc',['tab'=>$tab]+$period);
        table(['Reference / original payment','Booking','Date','Type','Amount','Status','Actions'],array_map(static fn($r)=>[paymentReferenceDisplay($r['transaction_reference']).($r['original_reference']?'<small>Original '.queryLink(shortPaymentReference($r['original_reference']),['tab'=>'transactions','period'=>'all','q'=>$r['original_reference']]).'</small>':''),queryLink('#'.$r['booking_id'],['id'=>$r['booking_id']],'admin-bookings'),e(when($r['payment_date'],'j M Y, H:i')),e($r['transaction_type']==='initial'?'Booking payment':label($r['transaction_type'])),($r['transaction_type']==='refund'?'−':'').money($r['amount']),badge($r['payment_status']),adminViewRecord('Transaction details',['Reference'=>$r['transaction_reference'],'Original reference'=>$r['original_reference']??'—','Booking'=>'#'.$r['booking_id'],'Date'=>when($r['payment_date'],'j M Y, H:i'),'Type'=>$r['transaction_type']==='initial'?'Booking payment':label($r['transaction_type']),'Amount'=>money($r['amount']),'Status'=>label($r['payment_status'])])],pagination($list)),['transaction_reference','booking_id','payment_date','transaction_type','amount','payment_status']);
    }
}
function systemStatus(): void
{
    echo '<section class="panel"><h2>System Status</h2><p>Database connected · MySQL event scheduler ';
    try {
        $variable=row("SHOW VARIABLES LIKE 'event_scheduler'");
        echo e($variable['Value']??'Unavailable').'</p>';
        $events=array_column(rows("SELECT EVENT_NAME,STATUS,TIME_ZONE,LAST_EXECUTED FROM information_schema.EVENTS WHERE EVENT_SCHEMA=DATABASE()"),null,'EVENT_NAME');
    } catch (PDOException $error) { $events=[]; echo 'Metadata unavailable</p>'; }
    $records=[];
    foreach (['evt_expire_bookings'=>'Booking expiry','evt_complete_bookings'=>'Booking completion','evt_settle_games'=>'Game settlement'] as $key=>$title) {
        $event=$events[$key]??[]; $status=$event['STATUS']??'Unavailable';
        $records[]=[$title,$status==='ENABLED'?e($status):'<strong class="text-warning-emphasis">'.e($status).'</strong>',e($event['TIME_ZONE']??'Unknown'),e($event['LAST_EXECUTED']??'No visible start')];
    }
    table(['Scheduled operation','Configuration','Event zone','Last recorded start (MYT)'],$records);
    echo '<small>A recorded start alone cannot verify successful completion. Expect +08:00 for Malaysian schedules.</small>';
    $due=rows("SELECT booking_id,start_datetime,settlement_status FROM bookings
        WHERE booking_type='community' AND status IN ('forming','at_risk')
        AND start_datetime<=NOW()+INTERVAL 90 MINUTE ORDER BY start_datetime DESC LIMIT 10");
    echo '<h3 class="mt-4">Settlement watch · current, across all dates</h3>';
    if (!$due) echo '<p>No unresolved sessions within the settlement window.</p>';
    else table(['Booking (latest 10)','Start (MYT)','Recorded stage'],array_map(static fn($b)=>[
        queryLink('#'.$b['booking_id'],['id'=>$b['booking_id']],'admin-bookings'),
        e(when($b['start_datetime'],'j M Y, H:i')),badge($b['settlement_status'])],$due));
    echo '</section>';
}

function checkDeactivation(string $kind,int $id): void
{
    $predicate=match($kind) {
        "customers"=>"(b.user_id=:id OR EXISTS (SELECT 1 FROM participants p WHERE p.booking_id=b.booking_id AND p.user_id=:participant AND p.status IN ('active','pending_payment')))",
        'sports'=>'f.sport_id=:id',
        'facilities'=>'b.facility_id=:id',
        'formats'=>'b.format_id=:id',
    };
    $args=['id'=>$id];
    if ($kind==='customers') $args['participant']=$id;
    $conflict=row("SELECT booking_id FROM bookings b JOIN facilities f USING(facility_id)
        WHERE $predicate AND b.end_datetime>NOW() AND b.status IN ('pending_payment','forming','at_risk','confirmed')
        LIMIT 1",$args);
    if ($conflict) throw new DomainException('Active booking #'.$conflict['booking_id'].' depends on this record. Wait until it ends before renaming or deactivating.');
}

function changeStatus(string $kind,int $id,string $status): void
{
    $customer=$kind==='customers';
    [$table,$pk]=$customer?['users','user_id']:masterSpec($kind);
    $scope=$customer?" AND role='customer'":'';
    db()->beginTransaction();
    try {
        $record=row("SELECT * FROM $table WHERE $pk=? $scope FOR UPDATE",[$id]);
        if (!$record) throw new DomainException('Record unavailable.');
        if ($status==='inactive') checkDeactivation($kind,$id);
        if ($status==='active' && in_array($kind,['formats','facilities'],true)
            && !row("SELECT 1 FROM sports WHERE sport_id=? AND status='active' FOR SHARE",[$record['sport_id']])) {
            throw new DomainException('Activate the parent sport first.');
        }
        rows("UPDATE $table SET status=? WHERE $pk=? $scope",[$status,$id]);
        db()->commit();
    } catch (Throwable $ex) {
        if (db()->inTransaction()) db()->rollBack();
        throw $ex;
    }
}
