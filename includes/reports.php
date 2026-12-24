<?php
const REPORT_TYPES=[
    'booking'=>'Bookings','collection'=>'Financial collections','payment'=>'Payments and refunds',
    'facility'=>'Facility utilization','sport'=>'Sports popularity','community'=>'Community sessions',
    'recovery'=>'Game settlement',
];
const PERIODS=['all'=>'All time','custom'=>'Custom range','today'=>'Today','week'=>'Last 7 days','month30'=>'Last 30 days','month'=>'This month','year'=>'This year'];

function dateRange(): array
{
    $today=date('Y-m-d');
    $preset=$_GET['period']??(isset($_GET['from'])||isset($_GET['to'])?'custom':'all');
    if ($preset==='all') {
        $bounds=row("SELECT DATE(MIN(first_day)) AS first_day, DATE(MAX(last_day)) AS last_day FROM (
            SELECT MIN(start_datetime) first_day,MAX(end_datetime) last_day FROM bookings
            UNION ALL SELECT MIN(payment_date),MAX(payment_date) FROM payments
            UNION ALL SELECT CURRENT_DATE,CURRENT_DATE) dates");
        return [$bounds['first_day'],$bounds['last_day']];
    }
    if ($preset==='custom' && isset($_GET['period']) && (empty($_GET['from']) || empty($_GET['to']))) throw new DomainException('Choose both dates for a custom range.');
    $from=match($preset) {
        'today'=>$today,'week'=>date('Y-m-d',strtotime('-6 days')),'month30'=>date('Y-m-d',strtotime('-29 days')),
        'month'=>date('Y-m-01'),'year'=>date('Y-01-01'),'custom'=>$_GET['from']??date('Y-01-01'),
        default=>throw new DomainException('Unknown date preset.'),
    };
    $to=match($preset) {
        'month'=>date('Y-m-t'),'year'=>date('Y-12-31'),'custom'=>$_GET['to']??$today,default=>$today,
    };
    bookingTime($from,'00:00'); bookingTime($to,'00:00');
    if ($from<'1000-01-01' || $to>='9999-12-31' || $from>$to) throw new DomainException('Choose an end date on or after the start date.');
    return [$from,$to];
}
function overviewDateRange(): array
{
    $period=$_GET['overview_period']??'all';
    if ($period==='all') {
        $bounds=row("SELECT DATE(MIN(first_day)) AS first_day, DATE(MAX(last_day)) AS last_day FROM (
            SELECT MIN(start_datetime) first_day,MAX(end_datetime) last_day FROM bookings
            UNION ALL SELECT MIN(payment_date),MAX(payment_date) FROM payments
            UNION ALL SELECT CURRENT_DATE,CURRENT_DATE) dates");
        return [$bounds['first_day'],$bounds['last_day']];
    }
    if ($period!=='yearly') throw new DomainException('Unknown overview period.');
    $year=$_GET['overview_year']??date('Y');
    if (!is_string($year) || !preg_match('/^[1-9][0-9]{3}$/D',$year) || $year==='9999') throw new DomainException('Choose a valid year.');
    return [$year.'-01-01',$year.'-12-31'];
}
function dateFilter(array $range, array $reportColumns=[]): void
{
    echo '<form method="get" class="panel filter-grid admin-filter-toolbar">';
    $page=$_GET['page']??'admin';
    adminFilterHeading($page==='admin-reports'?'Report filters':'Reporting period',date('d M Y',strtotime($range[0])).' – '.date('d M Y',strtotime($range[1])).' · MYT');
    hidden('page',$page);
    if ($page==='admin-reports') {
        selectField('Report','report',REPORT_TYPES,reportChoice());
    }
    if ($page==='admin-payments') hidden('tab',$_GET['tab']??'reconciliation');
    selectField('Period','period',PERIODS,$_GET['period']??(isset($_GET['from'])?'custom':'all'));
    field('Custom start','from','date',$range[0]); field('Custom end','to','date',$range[1]);
    if ($page==='admin-reports') echo '<details class="advanced"><summary>Advanced filters</summary><div class="filter-grid">';
    if ($page!=='admin-payments') {
        selectField('Sport','sport',[''=>'All sports']+array_column(rows('SELECT sport_id,sport_name FROM sports ORDER BY sport_name'),'sport_name','sport_id'),$_GET['sport']??'');
        selectField('Facility','facility',[''=>'All facilities']+array_column(rows('SELECT facility_id,facility_name FROM facilities ORDER BY facility_name'),'facility_name','facility_id'),$_GET['facility']??'');
        $statuses=['pending_payment','forming','at_risk','confirmed','completed','expired','cancelled'];
        selectField('Booking status','status',[''=>'All statuses']+array_combine($statuses,array_map('label',$statuses)),$_GET['status']??'');
    }
    if ($page==='admin-reports') {

        field('Search report rows','q','search',$_GET['q']??'',false);
        // Header sorting is applied to the generated report, not carried across report types.
    }
    if ($page==='admin-reports') echo '</div></details>';
    adminFilterActions($page,$page==='admin-payments'?['tab'=>$_GET['tab']??'reconciliation']:($page==='admin-reports'?['report'=>reportChoice()]:[]),$page==='admin-reports'?'Generate report':'Apply'); echo '</form>';
}
function reportData(array $range): array
{
    // Date filters use booking start for demand and transaction date for money movement.
    $where=''; $params=[];
    foreach (['sport'=>'f.sport_id','facility'=>'f.facility_id','status'=>'b.status'] as $key=>$column) {
        if (($_GET[$key]??'')==='') continue;
        if ($key==='status' && !in_array($_GET[$key],['pending_payment','forming','confirmed','at_risk','expired','cancelled','completed'],true)) {
            throw new DomainException('Unknown booking status.');
        }
        $where.=" AND $column=?";
        $params[]=$key==='status'?(string)$_GET[$key]:positive($_GET[$key]);
    }
    $bookings=rows("SELECT d.*,b.settlement_status,f.facility_id,f.peak_start,f.peak_end FROM vw_booking_details d
        JOIN bookings b USING(booking_id) JOIN facilities f USING(facility_id)
        WHERE b.start_datetime>=? AND b.start_datetime<DATE_ADD(?,INTERVAL 1 DAY) $where
        ORDER BY b.start_datetime,b.booking_id",[...$range,...$params]);
    $payments=rows("SELECT p.transaction_reference,p.booking_id,p.payment_date,p.transaction_type,p.payment_status,p.amount
        FROM payments p JOIN bookings b USING(booking_id) JOIN facilities f USING(facility_id)
        WHERE p.payment_date>=? AND p.payment_date<DATE_ADD(?,INTERVAL 1 DAY) $where
        ORDER BY p.payment_date,p.payment_id",[...$range,...$params]);
    $sessions=rows("SELECT v.booking_id,v.facility_name,v.format_name,v.start_datetime,v.target_players,v.joined_players,v.status,v.min_players,v.settlement_status
        FROM vw_community_sessions v JOIN bookings b USING(booking_id) JOIN facilities f USING(facility_id)
        WHERE b.start_datetime>=? AND b.start_datetime<DATE_ADD(?,INTERVAL 1 DAY) $where
        ORDER BY b.start_datetime,b.booking_id",[...$range,...$params]);
    $status=$sport=$months=$recovery=$minutes=$collection=[];
    $communityOutcomes=['successful'=>0,'failed'=>0,'in_progress'=>0];
    $peak=$off=$gross=$refunds=0;
    $bookingRows=[];
    foreach ($bookings as $b) {
        $status[$b['status']]=1+($status[$b['status']]??0);
        $sport[$b['sport_name']]=1+($sport[$b['sport_name']]??0);
        $month=substr($b['start_datetime'],0,7); $months[$month]=1+($months[$month]??0);
        if ($b['booking_type']==='community') {
            $state=$b['settlement_status']==='not_applicable'?'legacy_'.$b['recovery_status']:$b['settlement_status'];
            $recovery[$state]=1+($recovery[$state]??0);
            $outcome=match($b['status']) {
                'confirmed','completed'=>'successful',
                'cancelled','expired'=>'failed',
                'forming','at_risk','pending_payment'=>'in_progress',
                default=>'other',
            };
            $communityOutcomes[$outcome]=1+($communityOutcomes[$outcome]??0);
        }
        $bookingRows[]=[$b['booking_id'],$b['facility_name'],$b['sport_name'],$b['start_datetime'],$b['booking_type'],$b['status'],$b['total_amount']];
        if (!in_array($b['status'],['confirmed','completed'],true)) continue;
        $start=strtotime($b['start_datetime']); $end=strtotime($b['end_datetime']);
        $day=substr($b['start_datetime'],0,10).' ';
        $peakMinutes=max(0,min($end,strtotime($day.$b['peak_end']))-max($start,strtotime($day.$b['peak_start'])))/60;
        $duration=($end-$start)/60;
        $peak+=$peakMinutes; $off+=$duration-$peakMinutes;
        $minutes[$b['facility_id']]=($minutes[$b['facility_id']]??0)+$duration;
    }
    foreach ($payments as $p) {
        if ($p['payment_status']!=='successful') continue;
        $month=substr($p['payment_date'],0,7);
        $collection[$month]??=['gross'=>0,'refunds'=>0];
        $sen=(int)str_replace('.','',$p['amount']);
        if ($p['transaction_type']==='refund') {
            $refunds+=$sen; $collection[$month]['refunds']+=$sen;
        } else {
            $gross+=$sen; $collection[$month]['gross']+=$sen;
        }
    }
    $days=(new DateTimeImmutable($range[0]))->diff(new DateTimeImmutable($range[1]))->days+1;
    $util=$facilityRows=$cashRows=$net=[];
    foreach (rows('SELECT v.* FROM vw_facility_utilization v JOIN facilities f USING(facility_id)
        WHERE (?=0 OR f.facility_id=?) AND (?=0 OR f.sport_id=?) ORDER BY v.facility_name',
        [(int)($_GET['facility']??0),(int)($_GET['facility']??0),(int)($_GET['sport']??0),(int)($_GET['sport']??0)]) as $f) {
        $hours=($minutes[$f['facility_id']]??0)/60;
        $available=$days*$f['daily_operating_hours'];
        $percent=$available?round(100*$hours/$available,2):0;
        $util[$f['facility_name']]=$percent;
        $facilityRows[]=[$f['facility_name'],round($hours,2),$available,$percent];
    }
    foreach ($collection as $month=>$totals) {
        $net[$month]=($totals['gross']-$totals['refunds'])/100;
        $cashRows[]=[$month,$totals['gross']/100,$totals['refunds']/100,$net[$month]];
    }
    $pairs=static fn($series)=>array_map(null,array_keys($series),array_values($series));
    arsort($sport);
    $metrics=['Total bookings'=>count($bookings),'Confirmed'=>$status['confirmed']??0,'Completed'=>$status['completed']??0,
        'Cancelled'=>$status['cancelled']??0,'Community sessions'=>count($sessions),'Active customers (current)'=>row("SELECT COUNT(*) AS n FROM users WHERE role='customer' AND status='active'")['n'],
        'Gross simulated RM'=>$gross/100,'Refunds RM'=>$refunds/100,'Net simulated RM'=>($gross-$refunds)/100];
    return ['range'=>$range,'metrics'=>$metrics,'charts'=>[
        'Bookings by month'=>$months,'Net simulated RM by month'=>$net,'Bookings by sport'=>$sport,'Booking status'=>$status,
        'Private and community'=>['Private'=>count($bookings)-count($sessions),'Community'=>count($sessions)],
        'Community spots'=>['Player limit'=>array_sum(array_column($sessions,'target_players')),'Paid spots'=>array_sum(array_column($sessions,'joined_players'))],
        'Booked utilization % (estimate)'=>$util,'Booked hours by rate period'=>['Peak'=>round($peak/60,2),'Off-peak'=>round($off/60,2)],
        'Community session outcomes'=>$communityOutcomes,'Community settlement status'=>$recovery],
        'reports'=>[
        'booking'=>[['Booking','Facility','Sport','Starts','Type','Status','Rental RM'],$bookingRows],
        'collection'=>[['Month','Gross RM','Refund RM','Net RM'],$cashRows],
        'payment'=>[['Reference','Booking','Transaction date','Type','Status','Amount RM'],array_map('array_values',$payments)],
        'facility'=>[['Facility','Booked hours','Operating hours (estimate)','Booked %'],$facilityRows],
        'sport'=>[['Sport','Bookings'],$pairs($sport)],
        'community'=>[['Booking','Facility','Format','Starts','Limit','Paid spots','Status','Minimum','Settlement status'],array_map('array_values',$sessions)],
        'recovery'=>[['Settlement status','Community bookings'],$pairs($recovery)] ]];
}
function reportChoice(): string
{
    $type=$_GET['report']??'booking';
    if (!is_string($type) || !isset(REPORT_TYPES[$type])) throw new DomainException('Unknown report.');
    return $type;
}
function filteredReport(array $data,string $type): array
{
    [$titles,$records]=$data['reports'][$type];
    $query=trim((string)($_GET['q']??''));
    if ($query!=='') {
        $records=array_filter($records,static fn($row)=>stripos(implode(' ', $row),$query)!==false);
    }
    $sort=$_GET['sort']??'default';
    if (!in_array($sort,['default','asc','desc'],true)) throw new DomainException('Unknown sort direction.');
    if ($sort!=='default') {
        $column=filter_var($_GET['column']??0,FILTER_VALIDATE_INT);
        if ($column===false || !array_key_exists($column,$titles)) throw new DomainException('Choose a column in this report.');
        usort($records,static function($a,$b) use ($column,$sort) {
            $left=$a[$column]; $right=$b[$column];
            $order=is_numeric($left) && is_numeric($right)
                ? $left<=>$right : strnatcasecmp((string)$left,(string)$right);
            return $sort==='asc'?$order:-$order;
        });
    }
    return [$titles,$records];
}
function adminReport(): void
{
    $reportPage=($_GET['page']??'')==='admin-reports';
    $data=reportData($reportPage?dateRange():overviewDateRange());
    if (!$reportPage) { overviewDashboard($data); return; }
    echo '<section class="report-workspace">';
    dateFilter($data['range'],$data['reports'][reportChoice()][0]);
    if ($reportPage) {
        $type=reportChoice();
        echo '<header class="report-result-header"><div><span class="report-print">ArenaOS · Administrative report</span><h2>'.e(REPORT_TYPES[$type]).'</h2><p class="muted">'.e(date('d M Y',strtotime($data['range'][0]))).' – '.e(date('d M Y',strtotime($data['range'][1]))).' · MYT</p></div><div class="actions report-export"><button type="button" class="btn" data-dialog="report-methodology">'.icon('info').' Methodology</button><button type="button" class="btn" data-print>'.icon('printer').' Print / Save as PDF</button>';
        linkTo('admin-reports','Export CSV','btn btn-ink',['export'=>1]+array_intersect_key($_GET,array_flip(['from','to','period','report','sport','facility','status','q','sort','column'])));
        echo '</div></header><dialog class="chart-values-dialog" id="report-methodology" aria-labelledby="report-methodology-title"><div class="chart-values-heading"><h2 id="report-methodology-title">Report methodology</h2><form method="dialog"><button class="btn" aria-label="Close">'.icon('x').'</button></form></div><div class="chart-values-body"><p>Booking reports use session start dates. Simulated collections use transaction dates. Booked utilization uses current operating hours. Active customer counts reflect current accounts. Search limits report rows, charts and exports.</p><form method="dialog"><button class="btn btn-ink">Close</button></form></div></dialog>'; [$titles,$records]=filteredReport($data,$type);
        $filters=array_intersect_key($_GET,array_flip(['status','sport','facility','q','sort','column']));
        echo '<p class="report-context">'.e(PERIODS[$_GET['period']??(isset($_GET['from'])?'custom':'all')]).' · '.count($records).' matching rows</p>';
        $applied=[];
        foreach (array_filter($filters,'strlen') as $key=>$value) {
            $applied[]=match ($key) {
                'sport'=>'Sport: '.(row('SELECT sport_name FROM sports WHERE sport_id=?',[$value])['sport_name']??$value),
                'facility'=>'Facility: '.(row('SELECT facility_name FROM facilities WHERE facility_id=?',[$value])['facility_name']??$value),
                'column'=>'Sort column: '.($titles[(int)$value]??$titles[0]),
                'q'=>'Search: '.$value, default=>label($key).': '.label($value),
            };
        }
        echo '<p class="report-context">'.e($applied?implode(' · ',$applied):'No additional filters applied').'</p>';
        $summary=match($type) {
            'booking'=>'Total rental value: '.money(array_sum(array_column($records,6))),
            'collection'=>'Net simulated collections: '.money(array_sum(array_column($records,3))),
            'facility'=>'Booked hours: '.number_format(array_sum(array_column($records,1)),2),
            'community'=>'Paid spots: '.array_sum(array_column($records,5)),
            'sport','recovery'=>'Bookings represented: '.array_sum(array_column($records,1)),
            default=>'Successful transactions: '.count(array_filter($records,static fn($r)=>$r[4]==='successful')),
        };
        $kpis=['Matching rows'=>number_format(count($records))];
        [$summaryLabel,$summaryValue]=explode(': ',$summary,2); $kpis[$summaryLabel]=$summaryValue;
        if ($type==='collection') { $kpis['Gross simulated']=money(array_sum(array_column($records,1))); $kpis['Refunds']=money(array_sum(array_column($records,2))); }
        if ($type==='community') $kpis['Player limits']=number_format(array_sum(array_column($records,4)));
        if ($type==='booking') $kpis['Confirmed bookings']=count(array_filter($records,static fn($r)=>$r[5]==='confirmed'));
        echo '<div class="report-kpis">'; foreach ($kpis as $label=>$value) echo '<div><span>'.e($label).'</span><strong>'.e($value).'</strong></div>'; echo '</div>';
        if ($records) reportChart($type,$records);
        echo '<p class="report-print">Generated '.e(date('j M Y, g:i A')).'</p><div class="report-screen">';
        table([...$titles,'Actions'],array_map(static function($record) use ($titles,$type) {
            $view=adminViewRecord(REPORT_TYPES[$type],array_combine($titles,$record));
            return [...reportDisplayRow($titles,$record),$view];
        },pagination($records)),array_keys($titles)); echo '</div><div class="report-print">';
        table($titles,array_map(static fn($r)=>reportDisplayRow($titles,$r),$records)); echo '</div></section>'; return;
    }
}

function reportDisplayRow(array $titles,array $record): array
{
    $result=[];
    foreach ($record as $i=>$value) {
        $title=$titles[$i];
        if (str_ends_with($title,' RM')) $value=money($value);
        elseif (str_ends_with($title,' %')) $value=number_format((float)$value,2).'%';
        elseif (in_array($title,['Starts','Transaction date'],true)) $value=when($value,'d M Y, H:i');
        elseif (in_array($title,['Status','Type','Settlement status'],true)) $value=label($value);
        $result[]=e($value);
    }
    return $result;
}
function overviewDashboard(array $data): void
{
    $m=$data['metrics'];
    $states=$data['charts']['Community session outcomes'];
    $total=array_sum($states);
    $successRate=$total?number_format(100*$states['successful']/$total,1).'%':'—';
    $failureRate=$total?number_format(100*$states['failed']/$total,1).'%':'—';
    echo '<section class="overview-dashboard" aria-label="Overview dashboard">';
    echo '<header class="overview-header"><div class="overview-filter-heading"><div class="overview-filter-title">'.icon('calendar').'<strong>Dashboard filters</strong></div><p class="overview-filter-range"><span>Reporting period</span> '.e(date('d M Y',strtotime($data['range'][0]))).' – '.e(date('d M Y',strtotime($data['range'][1]))).' · MYT</p></div>';
    echo '<form method="get" class="overview-period">'; hidden('page','admin');
    echo '<div class="overview-filter-group overview-filter-dimensions">';
    selectField('Sport','sport',[''=>'All sports']+array_column(rows('SELECT sport_id,sport_name FROM sports ORDER BY sport_name'),'sport_name','sport_id'),$_GET['sport']??'');
    selectField('Facility','facility',[''=>'All facilities']+array_column(rows('SELECT facility_id,facility_name FROM facilities ORDER BY facility_name'),'facility_name','facility_id'),$_GET['facility']??'');
    $statuses=['pending_payment','forming','at_risk','confirmed','completed','expired','cancelled'];
    selectField('Booking status','status',[''=>'All statuses']+array_combine($statuses,array_map('label',$statuses)),$_GET['status']??'');
    echo '</div><div class="overview-filter-group overview-filter-dates">';
    $period=$_GET['overview_period']??'all';
    selectField('Period','overview_period',['all'=>'All time','yearly'=>'Yearly'],$period);
    echo '<div class="overview-period-fields" data-overview-period="yearly"><label>Year<input type="number" name="overview_year" min="1000" max="9998" step="1" value="'.e($_GET['overview_year']??date('Y')).'"></label></div>';
    echo '</div>'; adminFilterActions('admin'); echo '</form></header>';
    echo '<div class="overview-kpis">';
    $cards=[
        ['calendar','Total bookings',$m['Total bookings'],'admin-bookings'],
        ['users','Active customers (current)',$m['Active customers (current)'],'admin-customers'],
        ['wallet','Net simulated collections',money($m['Net simulated RM']),'admin-payments'],
        ['activity','Community sessions',$m['Community sessions'],'admin-reports'],
        ['check-circle','Confirmed',$m['Confirmed'],'admin-bookings'],
        ['calendar-check','Completed',$m['Completed'],'admin-bookings'],
        ['x-circle','Cancelled',$m['Cancelled'],'admin-bookings'],
        ['rotate-ccw','Refunds',money($m['Refunds RM']),'admin-payments'],
    ];
    foreach ($cards as $i=>[$symbol,$name,$value,$route]) echo '<a class="overview-kpi tone-'.['blue','purple','teal','purple','green','green','red','amber'][$i].'" href="'.e(url($route)).'">'.icon($symbol).'<span>'.e($name).'</span><strong>'.e($value).'</strong></a>';
    echo '</div>';
    echo '<div class="overview-charts">';
    $charts=['Bookings by month'=>'Booking trend','Net simulated RM by month'=>'Net collections (RM)','Bookings by sport'=>'Sports popularity','Booking status'=>'Booking status','Booked utilization % (estimate)'=>'Estimated facility utilization (%)','Community session outcomes'=>'Community session outcomes'];
    foreach ($charts as $key=>$title) {
        $series=$data['charts'][$key];
        if ($key==='Community session outcomes') $series=array_filter($series,static fn($value)=>$value>0);
        $type=str_contains($key,'by month')?'line':($key==='Booking status'?'doughnut':($key==='Community session outcomes'?'pie':'bar'));
        $options=match($key) {
            'Bookings by month'=>['color'=>'#3569A8','unit'=>'count','month'=>true],
            'Net simulated RM by month'=>['color'=>'#148579','unit'=>'RM','month'=>true],
            'Booking status'=>['semantic'=>true,'unit'=>'count'],
            'Booked utilization % (estimate)'=>['color'=>'#148579','unit'=>'%','horizontal'=>true],
            'Community session outcomes'=>['semantic'=>true,'unit'=>'count'],
            default=>['color'=>'#7862A3','unit'=>'count','horizontal'=>true],
        };
        if (!empty($options['month'])) {
            // Preserve real calendar spacing; missing months have no matching transactions/bookings.
            $cursor=new DateTimeImmutable(substr($data['range'][0],0,7).'-01');
            $last=new DateTimeImmutable(substr($data['range'][1],0,7).'-01');
            if ($cursor->diff($last)->y<10) {
                $months=[];
                while ($cursor<=$last) { $month=$cursor->format('Y-m'); $months[$month]=$series[$month]??0; $cursor=$cursor->modify('+1 month'); }
                $series=$months;
            } else { ksort($series); $type='bar'; }
        }
        if (!empty($options['horizontal'])) arsort($series,SORT_NUMERIC);
        if (!empty($options['semantic'])) {
            $options['statusKeys']=array_keys($series);
            $series=array_combine(array_map('label',array_keys($series)),array_values($series));
        }
        chart($title,$series,$type,$options);
    }
    echo '</div><p class="overview-note muted">Bookings use session dates; collections use transaction dates. Active customers are current accounts, independent of filters. Utilization uses current operating hours. All collections are simulated.</p><div class="overview-bottom"><div class="overview-summary"><span>Gross simulated <strong>'.e(money($m['Gross simulated RM'])).'</strong></span><span>Community success rate <strong>'.e($successRate).'</strong></span><span>Community failure rate <strong>'.e($failureRate).'</strong></span></div>';
    linkTo('admin-reports','Full reports','btn btn-ink'); echo '</div></section>';
}
function exportReport(): never
{
    $type=reportChoice();
    [$titles,$records]=filteredReport(reportData(dateRange()),$type);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="arenaos-'.$type.'.csv"');
    $out=fopen('php://output','w'); fputcsv($out,$titles,',','"','');
    foreach ($records as $record) {
        $safe=array_map(static fn($v)=>is_string($v) && preg_match('/^\s*[=+@-]|^[\t\r\n]/',$v)?"'".$v:$v,$record);
        fputcsv($out,$safe,',','"','');
    }
    fclose($out); exit;
}

// The filtered export and chart share all matching records, before pagination.
function reportChart(string $type,array $records): void
{
    [$title,$key,$measure]=match($type) {
        'booking'=>['Bookings by status',5,null],
        'payment'=>['Transactions by type (all results)',3,null],
        'collection'=>['Net simulated RM by month',0,3],
        'sport'=>['Bookings by sport',0,1],
        'facility'=>['Booked hours by facility',0,1],
        'community'=>['Community sessions by status',6,null],
        'recovery'=>['Sessions by settlement status',0,1],
    };
    $values=[];
    foreach ($records as $record) {
        $label=$measure===null || $type==='recovery'?label((string)$record[$key]):(string)$record[$key];
        $values[$label]=($values[$label]??0)+($measure===null?1:$record[$measure]);
    }
    if ($type==='collection') ksort($values);
    echo '<div class="report-chart">';
    $options=match($type) {
        'collection'=>['unit'=>'RM','color'=>'#148579','month'=>true],
        'booking','community'=>['unit'=>'count','semantic'=>true,'statusKeys'=>array_map(static fn($v)=>strtolower(str_replace(' ','_',$v)),array_keys($values))],
        'facility'=>['unit'=>'hours','horizontal'=>true,'color'=>'#148579'],
        default=>['unit'=>'count','horizontal'=>true,'color'=>'#7862A3'],
    };
    if (!empty($options['horizontal'])) arsort($values,SORT_NUMERIC);
    chart($title,$values,in_array($type,['booking','community'],true)?'doughnut':'bar',$options);
    echo '</div>';
}
