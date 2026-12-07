<?php
function adminPage(string $page): void
{
    $title=label(str_replace('admin-','',$page));
    heading('OPERATIONS',$page==='admin'?'Operations overview':$title);
    switch ($page) {
        case 'admin': case 'admin-reports': adminReport(); break;
        case 'admin-facilities': case 'admin-sports': case 'admin-formats': masterData(substr($page,6)); break;
        case 'admin-bookings': adminBookings(); break;
        case 'admin-customers': adminCustomers(); break;
        case 'admin-payments': adminPayments(); break;
        case 'admin-automation': adminAutomation(); break;
    }
}
function dateRange(): array
{
    $from=(string)($_GET['from']??date('Y-01-01'));
    $to=(string)($_GET['to']??date('Y-m-d'));
    bookingTime($from,'00:00'); bookingTime($to,'00:00');
    if ($from>$to) throw new DomainException('The end date must be on or after the start date.');
    return [$from,$to];
}
function dateFilter(array $range): void
{
    echo '<form method="get" class="panel filter-grid">';
    hidden('page',$_GET['page']??'admin'); field('From','from','date',$range[0]); field('Through','to','date',$range[1]);
    cta('Apply dates','btn btn-ink'); echo '</form>';
}
function adminReport(): void
{
    $range=dateRange(); dateFilter($range);
    $bookings=rows("SELECT d.*,f.facility_id,f.opening_time,f.closing_time,f.peak_start,f.peak_end
        FROM vw_booking_details d JOIN bookings b USING(booking_id) JOIN facilities f USING(facility_id)
        WHERE d.start_datetime>=? AND d.start_datetime<DATE_ADD(?,INTERVAL 1 DAY) ORDER BY d.start_datetime",$range);
    $collections=rows("SELECT DATE_FORMAT(payment_date,'%Y-%m') AS month,
        SUM(IF(transaction_type IN ('initial','recovery'),amount,0)) AS gross,SUM(IF(transaction_type='refund',amount,0)) AS refunds
        FROM payments WHERE payment_status='successful' AND payment_date>=? AND payment_date<DATE_ADD(?,INTERVAL 1 DAY)
        GROUP BY month ORDER BY month",$range);
    $byStatus=$bySport=$byMonth=$recovery=$minutes=[];
    $peak=$off=$community=0;
    foreach ($bookings as $b) {
        $byStatus[$b['status']]=($byStatus[$b['status']]??0)+1;
        $bySport[$b['sport_name']]=($bySport[$b['sport_name']]??0)+1;
        $recovery[$b['recovery_status']]=($recovery[$b['recovery_status']]??0)+1;
        $month=substr($b['start_datetime'],0,7); $byMonth[$month]=($byMonth[$month]??0)+1;
        $community+=(int)($b['booking_type']==='community');
        if (!in_array($b['status'],['confirmed','completed'],true)) continue;
        $start=strtotime($b['start_datetime']); $end=strtotime($b['end_datetime']);
        $day=substr($b['start_datetime'],0,10);
        $peakTime=max(0,min($end,strtotime($day.' '.$b['peak_end']))-max($start,strtotime($day.' '.$b['peak_start'])))/60;
        $total=($end-$start)/60;
        $peak+=$peakTime; $off+=$total-$peakTime;
        $minutes[$b['facility_id']]=($minutes[$b['facility_id']]??0)+$total;
    }
    $gross=array_sum(array_column($collections,'gross')); $refunds=array_sum(array_column($collections,'refunds'));
    $active=row("SELECT COUNT(*) AS n FROM users WHERE role='customer' AND status='active'")['n'];
    $metrics=['Total bookings'=>count($bookings),'Confirmed'=>$byStatus['confirmed']??0,'Community sessions'=>$community,'Active customers (current)'=>$active,
        'Gross simulated collections'=>money($gross),'Simulated refunds'=>money($refunds),'Net simulated collections'=>money($gross-$refunds)];
    echo '<div class="metric-grid">';
    foreach ($metrics as $label=>$value) echo '<div class="panel metric"><span>'.e($label).'</span><strong>'.e($value).'</strong></div>';
    echo '</div><div class="chart-grid">';
    chart('Net collections by month',array_column(array_map(static fn($p)=>$p+['net'=>$p['gross']-$p['refunds']],$collections),'net','month'),'line');
    chart('Bookings by month',$byMonth,'line'); chart('Bookings by sport',$bySport); chart('Booking status',$byStatus);
    chart('Recovery status by booking',array_diff_key($recovery,['not_applicable'=>true]));
    chart('Booked hours by rate period (estimate)',['Peak'=>round($peak/60,2),'Off-peak'=>round($off/60,2)]);
    $days=(new DateTimeImmutable($range[0]))->diff(new DateTimeImmutable($range[1]))->days+1;
    $util=[];
    foreach (rows('SELECT * FROM vw_facility_utilization ORDER BY facility_name') as $f) {
        $available=(float)$f['daily_operating_hours']*60*$days;
        $util[$f['facility_name']]=$available>0?round(($minutes[$f['facility_id']]??0)/$available*100,1):0;
    }
    chart('Booked utilization % (estimate)',$util);
    echo '</div><p class="muted">Utilization and peak demand use current operating hours and rate periods. Recovery charts show recorded statuses. Collections use transaction dates.</p>';
    if (($_GET['page']??'')==='admin-reports') {
        echo '<div class="actions"><button type="button" class="btn btn-ink" data-print>Print report</button>';
        linkTo('admin-reports','Export bookings CSV','btn btn-ink',['export'=>'1','from'=>$range[0],'to'=>$range[1]]); echo '</div>';
        echo '<h2>Monthly simulated collections</h2>';
        table(['Month','Gross','Refunds','Net'],array_map(static fn($r)=>[e($r['month']),money($r['gross']),money($r['refunds']),money($r['gross']-$r['refunds'])],$collections));
    }
}
function chart(string $title,array $series,string $type='bar'): void
{
    echo '<section class="panel"><h2>'.e($title).'</h2>';
    if (!$series) { emptyState('No data for this period.'); echo '</section>'; return; }
    $data=['labels'=>array_keys($series),'values'=>array_values($series),'name'=>$title];
    echo '<div class="chart"><canvas role="img" aria-label="'.e($title).'" data-type="'.e($type).'" data-series="'.e(json_encode($data,JSON_THROW_ON_ERROR)).'"></canvas></div>';
    echo '<details><summary>View values</summary><dl>';
    foreach ($series as $key=>$value) echo '<dt>'.e($key).'</dt><dd>'.e($value).'</dd>';
    echo '</dl></details></section>';
}
function masterSpec(string $kind): array
{
    return match($kind) {
        'sports'=>['sports','sport_id',['sport_name'=>['Sport name','text']]],
        'formats'=>['game_formats','format_id',['sport_id'=>['Sport','sport'],'format_name'=>['Format name','text'],'target_players'=>['Target players','number'],'min_players'=>['Minimum players','number']]],
        'facilities'=>['facilities','facility_id',['sport_id'=>['Sport','sport'],'facility_name'=>['Facility name','text'],'max_capacity'=>['Capacity','number'],'peak_rate'=>['Peak rate (RM/hour)','decimal'],'off_peak_rate'=>['Off-peak rate (RM/hour)','decimal'],'peak_start'=>['Peak starts','time'],'peak_end'=>['Peak ends','time'],'opening_time'=>['Opens','time'],'closing_time'=>['Closes','time']]],
        default=>throw new DomainException('Unknown record type.'),
    };
}
function masterData(string $kind): void
{
    [$table,$pk,$spec]=masterSpec($kind);
    $id=(int)($_GET['id']??0);
    $item=$id?row("SELECT * FROM $table WHERE $pk=?",[$id]):[];
    if ($id && !$item) throw new DomainException('Record unavailable.');
    $sports=array_column(rows('SELECT sport_id,sport_name FROM sports ORDER BY sport_name'),'sport_name','sport_id');
    echo '<details class="panel"'.($id?' open':'').'><summary>'.($id?'Edit record':'Add record').'</summary>';
    formOpen('master','filter-grid'); hidden('kind',$kind); hidden('id',$id);
    foreach ($spec as $column=>[$label,$type]) {
        if ($type==='sport') selectField($label,$column,$sports,$item[$column]??'');
        else field($label,$column,$type==='decimal'?'text':$type,$type==='time'&&isset($item[$column])?substr($item[$column],0,5):($item[$column]??''));
    }
    selectField('Status','status',['active'=>'Active','inactive'=>'Inactive'],$item['status']??'active');
    cta('Save record'); echo '</form></details>';
    $data=rows("SELECT * FROM $table ORDER BY $pk");
    table(array_merge(array_column($spec,0),['Status','Action']),array_map(static function($r) use($spec,$pk,$sports,$kind){
        $values=[];
        foreach ($spec as $column=>[$label,$type]) $values[]=e($type==='sport'?($sports[$r[$column]]??''):$r[$column]);
        return [...$values,badge($r['status']),'<a href="'.e(url('admin-'.$kind,['id'=>$r[$pk]])).'">Edit</a>'];
    },$data));
}
function saveMaster(): never
{
    $kind=(string)($_POST['kind']??'');
    [$table,$pk,$spec]=masterSpec($kind);
    $id=(int)($_POST['id']??0);
    $values=[];
    foreach ($spec as $column=>[$label,$type]) {
        $value=trim((string)($_POST[$column]??''));
        if ($value==='') throw new DomainException('Complete all required fields.');
        if (in_array($type,['sport','number'],true)) $value=positive($value);
        if ($type==='text' && strlen($value)>($column==='facility_name'?100:80)) throw new DomainException('This name is too long.');
        if ($type==='decimal' && (!preg_match('/^\d{1,8}(\.\d{1,2})?$/D',$value) || $value<=0)) throw new DomainException('Enter positive hourly rates in RM.');
        if ($type==='time') $value=bookingTime('2000-01-01',$value)->format('H:i:s');
        $values[$column]=$value;
    }
    $values['status']=($_POST['status']??'')==='inactive'?'inactive':'active';
    if ($kind==='formats' && $values['min_players']>$values['target_players']) throw new DomainException('Minimum players cannot exceed the target.');
    if ($kind==='facilities' && ($values['opening_time']>$values['peak_start'] || $values['peak_start']>=$values['peak_end'] || $values['peak_end']>$values['closing_time'])) throw new DomainException('The peak interval must be within opening hours.');
    db()->beginTransaction();
    try {
        if ($id) {
            $before=row("SELECT * FROM $table WHERE $pk=? FOR UPDATE",[$id]);
            if (!$before) throw new DomainException('Record unavailable.');
            if ($kind==='facilities' || $kind==='formats') {
                $reference=$kind==='formats'?'format_id':'facility_id';
                if ($before['sport_id']!=$values['sport_id'] && row("SELECT booking_id FROM bookings WHERE $reference=? LIMIT 1",[$id])) throw new DomainException('The sport cannot be reassigned after bookings reference this record.');
                if ($kind==='facilities' && row("SELECT booking_id FROM bookings WHERE facility_id=? AND status IN ('confirmed','forming','at_risk','pending_payment')
                    AND end_datetime>NOW() AND (player_count>? OR TIME(start_datetime)<? OR TIME(end_datetime)>?) LIMIT 1",
                    [$id,$values['max_capacity'],$values['opening_time'],$values['closing_time']])) throw new DomainException('The new hours or capacity conflict with an existing reservation.');
            }
            $assignments=implode(',',array_map(static fn($key)=>"$key=?",array_keys($values)));
            rows("UPDATE $table SET $assignments WHERE $pk=?",[...array_values($values),$id]);
        } else {
            $fields=implode(',',array_keys($values)); $markers=implode(',',array_fill(0,count($values),'?'));
            rows("INSERT INTO $table ($fields) VALUES ($markers)",array_values($values));
        }
        db()->commit();
    } catch (Throwable $ex) { db()->rollBack(); throw $ex; }
    flash('Record saved.'); go('admin-'.$kind);
}
function adminBookings(): void
{
    $id=(int)($_GET['id']??0);
    if ($id) {
        $b=row('SELECT d.*,b.recovery_arrangement FROM vw_booking_details d JOIN bookings b USING(booking_id) WHERE d.booking_id=?',[$id]);
        if (!$b) throw new DomainException('Booking unavailable.');
        echo '<div class="panel"><h2>Booking #'.e($id).'</h2><p>'.e($b['customer_name']).' · '.e($b['facility_name']).' · '.e(when($b['start_datetime'])).'</p><p>'.badge($b['status']).' '.badge($b['recovery_status']).' '.e($b['recovery_arrangement']).'</p></div>';
        echo '<h2>Participants</h2>';
        table(['Customer','Spots','Status','Recovery'],array_map(static fn($p)=>[e($p['full_name']),e($p['player_count']),badge($p['status']),badge($p['recovery_decision'])],
            rows('SELECT p.*,u.full_name FROM participants p JOIN users u USING(user_id) WHERE booking_id=?',[$id])));
        echo '<h2>Transactions</h2>'; paymentsTable(rows('SELECT * FROM payments WHERE booking_id=? ORDER BY payment_id',[$id]),false); return;
    }
    $q=(string)($_GET['q']??''); $status=(string)($_GET['status']??'');
    echo '<form method="get" class="panel filter-grid">'; hidden('page','admin-bookings'); field('Customer, facility or booking number','q','search',$q,false);
    selectField('Status','status',[''=>'All','forming'=>'Forming','confirmed'=>'Confirmed','at_risk'=>'At risk','cancelled'=>'Cancelled','completed'=>'Completed','expired'=>'Expired'],$status); cta('Search','btn btn-ink'); echo '</form>';
    bookingTable(rows("SELECT * FROM vw_booking_details WHERE (?='' OR status=?) AND
        (customer_name LIKE ? OR facility_name LIKE ? OR CAST(booking_id AS CHAR)=?) ORDER BY start_datetime DESC LIMIT 100",[$status,$status,'%'.$q.'%','%'.$q.'%',$q]));
}
function adminCustomers(): void
{
    $q=(string)($_GET['q']??''); $status=(string)($_GET['status']??'');
    echo '<form method="get" class="panel filter-grid">'; hidden('page','admin-customers'); field('Name or email','q','search',$q,false);
    selectField('Status','status',[''=>'All','active'=>'Active','inactive'=>'Inactive'],$status); cta('Search','btn btn-ink'); echo '</form>';
    $customers=rows("SELECT user_id,full_name,email,status,(SELECT COUNT(*) FROM bookings b WHERE b.user_id=u.user_id) AS bookings
        FROM users u WHERE role='customer' AND (?='' OR status=?) AND (full_name LIKE ? OR email LIKE ?) ORDER BY full_name LIMIT 100",[$status,$status,'%'.$q.'%','%'.$q.'%']);
    foreach ($customers as $u) {
        echo '<article class="panel notification"><div><strong>'.e($u['full_name']).'</strong> · '.e($u['email']).' '.badge($u['status']).'<br>';
        linkTo('admin-bookings',$u['bookings'].' initiated bookings','',['q'=>$u['full_name']]); echo '</div>';
        formOpen('customer-status'); hidden('id',$u['user_id']); hidden('status',$u['status']==='active'?'inactive':'active');
        cta($u['status']==='active'?'Deactivate':'Activate','btn btn-ink'); echo '</form></article>';
    }
    if (!$customers) emptyState('No customer accounts match this search.');
}
function adminPayments(): void
{
    $range=dateRange(); dateFilter($range);
    echo '<h2>Booking reconciliation</h2>';
    table(['Booking','Status','Successful charges','Refunded','Net','Balance to review'],array_map(static fn($p)=>[
        e($p['booking_id']),badge($p['booking_status']),money($p['total_paid']),money($p['total_refunded']),money($p['net_payment']),
        money(in_array($p['booking_status'],['cancelled','expired'],true)?max(0,$p['net_payment']):$p['outstanding_amount'])
    ],rows("SELECT v.* FROM vw_payment_summary v JOIN bookings b USING(booking_id)
        WHERE b.start_datetime>=? AND b.start_datetime<DATE_ADD(?,INTERVAL 1 DAY) ORDER BY v.booking_id DESC LIMIT 100",$range)));
    echo '<h2>Simulated payment and refund records</h2>';
    paymentsTable(rows("SELECT * FROM payments WHERE payment_date>=? AND payment_date<DATE_ADD(?,INTERVAL 1 DAY) ORDER BY payment_id DESC LIMIT 200",$range),false);
    echo '<h2>Monthly collection ledger</h2>';
    table(['Month','Gross','Refunds','Net'],array_map(static fn($p)=>[e($p['revenue_period']),money($p['gross_revenue']),money($p['total_refunds']),money($p['net_revenue'])],
        rows('SELECT * FROM vw_monthly_revenue WHERE revenue_period BETWEEN ? AND ? ORDER BY revenue_period DESC',
            [substr($range[0],0,7),substr($range[1],0,7)])));
}
function adminAutomation(): void
{
    $routines=array_column(rows("SELECT ROUTINE_NAME FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE()"),'ROUTINE_NAME');
    $features=['AutoBook'=>'sp_create_booking','AutoPrice'=>'sp_calculate_price','AutoFlex'=>'sp_allocate_facility','AutoMatch'=>'sp_join_session','AutoRecover'=>'sp_auto_recover','Scheduled expiry'=>'sp_expire_bookings','Scheduled completion'=>'sp_complete_bookings'];
    echo '<p class="muted">Routine visibility depends on database privileges. Event metadata records scheduler state and the last start time.</p>';
    table(['Mechanism','Procedure','Metadata'],array_map(static fn($name,$routine)=>[e($name),e($routine),in_array($routine,$routines,true)?'Visible':'Unavailable to this account'],array_keys($features),array_values($features)));
    $variable=row("SHOW VARIABLES LIKE 'event_scheduler'");
    echo '<h2>MySQL event scheduler</h2><p>'.e($variable['Value']??'Unavailable').'</p>';
    table(['Event','Configured status','Last execution start','Time zone'],array_map(static fn($event)=>[
        e($event['EVENT_NAME']),e($event['STATUS']),e($event['LAST_EXECUTED']??'No recorded start'),e($event['TIME_ZONE'])
    ], rows("SELECT EVENT_NAME, STATUS, LAST_EXECUTED, TIME_ZONE FROM information_schema.EVENTS WHERE EVENT_SCHEMA=DATABASE() ORDER BY EVENT_NAME")));
}
function exportReport(): never
{
    $data=rows('SELECT booking_id,facility_name,sport_name,start_datetime,end_datetime,booking_type,status,total_amount
        FROM vw_booking_details WHERE start_datetime>=? AND start_datetime<DATE_ADD(?, INTERVAL 1 DAY) ORDER BY start_datetime',dateRange());
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="arenaos-bookings.csv"');
    $out=fopen('php://output','w');
    fputcsv($out,['Booking','Facility','Sport','Starts','Ends','Type','Status','Rental RM'],',','"','');
    foreach ($data as $r) {
        $clean=array_map(static fn($v)=>preg_match('/^[\s]*[=+@-]|^[\t\r\n]/',(string)$v)?"'".$v:$v,$r);
        fputcsv($out,$clean,',','"','');
    }
    fclose($out);
    exit;
}
