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
    if (!in_array($period,['yearly','monthly'],true)) throw new DomainException('Unknown overview period.');
    $year=$_GET['overview_year']??date('Y');
    if (!is_string($year) || !preg_match('/^[1-9][0-9]{3}$/D',$year) || $year==='9999') throw new DomainException('Choose a valid year.');
    if ($period==='monthly') {
        $month=$_GET['overview_month']??date('m');
        if (!is_string($month)||!preg_match('/^(0?[1-9]|1[0-2])$/D',$month)) throw new DomainException('Choose a valid month.');
        $first=sprintf('%s-%02d-01',$year,(int)$month);
        return [$first,date('Y-m-t',strtotime($first))];
    }
    return [$year.'-01-01',$year.'-12-31'];
}
function dateFilter(array $range, array $reportColumns=[]): void
{
    echo '<form method="get" class="panel filter-grid admin-filter-toolbar'.(($_GET['page']??'')==='admin-reports'?' report-filter-toolbar':'').'">';
    $page=$_GET['page']??'admin';
    adminFilterHeading($page==='admin-reports'?'Report filters':'Reporting period',date('d M Y',strtotime($range[0])).' – '.date('d M Y',strtotime($range[1])).' · MYT');
    hidden('page',$page);
    if ($page==='admin-reports') {
        selectField('Report','report',REPORT_TYPES,reportChoice());
    }
    if ($page==='admin-payments') hidden('tab',$_GET['tab']??'reconciliation');
    selectField('Period','period',PERIODS,$_GET['period']??(isset($_GET['from'])?'custom':'all'));
    field('Custom start','from','date',$range[0]); field('Custom end','to','date',$range[1]);
    if ($page==='admin-reports') echo '<details class="advanced"'.(array_filter(array_intersect_key($_GET,array_flip(['sport','facility','status','q'])))?' open':'').'><summary>Advanced filters</summary><div class="filter-grid">';
    if ($page!=='admin-payments') {
        selectField('Sport','sport',[''=>'All sports']+array_column(rows('SELECT sport_id,sport_name FROM sports ORDER BY sport_name'),'sport_name','sport_id'),$_GET['sport']??'');
        selectField('Facility','facility',[''=>'All facilities']+array_column(rows('SELECT facility_id,facility_name FROM facilities ORDER BY facility_name'),'facility_name','facility_id'),$_GET['facility']??'');
        $statuses=['pending_payment','forming','at_risk','confirmed','completed','expired','cancelled'];
        selectField('Booking status','status',[''=>'All statuses']+array_combine($statuses,array_map('label',$statuses)),$_GET['status']??'');
    }
    if ($page==='admin-reports') {

        field('Search report results','q','search',$_GET['q']??'',false);
        // Header sorting is applied to the generated report, not carried across report types.
    }
    if ($page==='admin-reports') echo '</div></details>';
    adminFilterActions($page,$page==='admin-payments'?['tab'=>$_GET['tab']??'reconciliation']:($page==='admin-reports'?['report'=>reportChoice()]:[]),$page==='admin-reports'?'Apply':'Apply'); echo '</form>';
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
        'Total collections RM'=>$gross/100,'Refunds RM'=>$refunds/100,'Net collections RM'=>($gross-$refunds)/100];
    return ['range'=>$range,'metrics'=>$metrics,'charts'=>[
        'Bookings by month'=>$months,'Net collections RM by month'=>$net,'Bookings by sport'=>$sport,'Booking status'=>$status,
        'Private and community'=>['Private'=>count($bookings)-count($sessions),'Community'=>count($sessions)],
        'Community spots'=>['Player limit'=>array_sum(array_column($sessions,'target_players')),'Paid spots'=>array_sum(array_column($sessions,'joined_players'))],
        'Booked utilization % (estimate)'=>$util,'Booked hours by rate period'=>['Peak'=>round($peak/60,2),'Off-peak'=>round($off/60,2)],
        'Community session outcomes'=>$communityOutcomes,'Community settlement status'=>$recovery],
        'reports'=>[
        'booking'=>[['Booking','Facility','Sport','Starts','Type','Status','Rental RM'],$bookingRows],
        'collection'=>[['Month','Collections RM','Refunds RM','Net RM'],$cashRows],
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
// Overview uses bounded aggregate queries rather than loading detailed report rows.
function overviewAnalytics(array $range): array
{
    $yearly=(int)substr($range[1],0,4)-(int)substr($range[0],0,4)>=5;
    $daily=($_GET['overview_period']??'all')==='monthly';
    $format=$daily?'%Y-%m-%d':($yearly?'%Y':'%Y-%m');
    $bookingRows=rows("SELECT DATE_FORMAT(b.start_datetime,'$format') period,b.booking_type,b.status,COUNT(*) n
        FROM bookings b WHERE b.start_datetime>=? AND b.start_datetime<DATE_ADD(?,INTERVAL 1 DAY)
        GROUP BY period,b.booking_type,b.status ORDER BY period",$range);
    $sports=rows("SELECT s.sport_name,COUNT(*) n FROM bookings b JOIN facilities f USING(facility_id)
        JOIN sports s USING(sport_id) WHERE b.start_datetime>=? AND b.start_datetime<DATE_ADD(?,INTERVAL 1 DAY)
        GROUP BY s.sport_id,s.sport_name ORDER BY n DESC,s.sport_name",$range);
    $cash=rows("SELECT DATE_FORMAT(payment_date,'$format') period,
        SUM(CASE WHEN transaction_type='refund' THEN -amount ELSE amount END) net
        FROM payments WHERE payment_status='successful' AND payment_date>=? AND payment_date<DATE_ADD(?,INTERVAL 1 DAY)
        GROUP BY period ORDER BY period",$range);
    $private=$community=$net=$status=$sport=[];
    $cursor=new DateTimeImmutable($daily?$range[0]:($yearly?substr($range[0],0,4).'-01-01':substr($range[0],0,7).'-01'));
    $end=new DateTimeImmutable($range[1]);
    while ($cursor<=$end) {
        $key=$cursor->format($daily?'Y-m-d':($yearly?'Y':'Y-m'));
        $private[$key]=$community[$key]=$net[$key]=0;
        $cursor=$cursor->modify($daily?'+1 day':($yearly?'+1 year':'+1 month'));
    }
    foreach ($bookingRows as $r) {
        $n=(int)$r['n']; $key=$r['period'];
        if ($r['booking_type']==='private') $private[$key]+=$n; else $community[$key]+=$n;
        $status[$r['status']]=($status[$r['status']]??0)+$n;
    }
    foreach ($sports as $r) $sport[$r['sport_name']]=(int)$r['n'];
    foreach ($cash as $r) $net[$r['period']]=(float)$r['net'];
    $total=array_sum($private)+array_sum($community);
    return ['range'=>$range,'metrics'=>['Total bookings'=>$total,'Community sessions'=>array_sum($community),
        'Active customers (current)'=>row("SELECT COUNT(*) n FROM users WHERE role='customer' AND status='active'")['n'],
        'Net collections RM'=>array_sum($net)],
        'private'=>$private,'community'=>$community,'net'=>$net,'status'=>$status,'sport'=>$sport,
        'has_cash'=>(bool)$cash,'granularity'=>$daily?'Daily':($yearly?'Yearly':'Monthly')];
}
function overviewChart(string $id,string $title,string $description,string $type,array $series,bool $hasData,string $unit='count'): void
{
    echo '<section class="overview-analytic panel"><h3>'.e($title).'</h3><p class="muted">'.e($description).'</p>';
    if (!$hasData) { emptyState('No matching records for this period.'); echo '</section>'; return; }
    $labels=array_keys(reset($series));
    $payload=['labels'=>$labels,'series'=>array_map('array_values',$series),'unit'=>$unit,'type'=>$type];
    echo '<div class="overview-chart-canvas"><canvas role="img" aria-label="'.e($title.'; exact values available below').'" data-overview-chart="'.e(json_encode($payload,JSON_THROW_ON_ERROR)).'"></canvas></div>';
    echo '<details class="overview-chart-values"><summary>View chart values</summary><div class="overview-values-scroll">';
    $records=[];
    foreach ($labels as $key) {
        $record=[e($key)];
        foreach ($series as $values) $record[]=e($unit==='RM'?money($values[$key]):number_format($values[$key],in_array($unit,['hours','%'],true)?2:0).($unit==='%'?'%':''));
        $records[]=$record;
    }
    table(['Period / category',...array_keys($series)],$records);
    echo '</div></details></section>';
}
function overviewAnalyticsSection(array $data): void
{
    $total=$data['metrics']['Total bookings'];
    $statuses=[]; foreach ($data['status'] as $key=>$value) $statuses[label($key)]=$value;
    echo '<section class="overview-analytics" aria-label="Performance analytics"><div class="overview-analytics-heading"><h2>Performance analytics</h2><p class="muted">'.e($data['granularity']).' trends · '.e(date('d M Y',strtotime($data['range'][0]))).' – '.e(date('d M Y',strtotime($data['range'][1]))).' · MYT</p></div><div class="overview-analytics-grid">';
    overviewChart('booking-trend','Booking trends','Private and community bookings by session start.','line',['Private'=>$data['private'],'Community'=>$data['community']],$total>0);
    overviewChart('sport','Bookings by sport','All booking statuses, ranked by booking count.','horizontal',['Bookings'=>$data['sport']],$total>0);
    overviewChart('net','Net collection trends','Successful simulated collections less refunds, by transaction date.','bar',['Net collections'=>$data['net']],$data['has_cash'],'RM');
    overviewChart('status','Booking status distribution','Current status of bookings in the selected period.','doughnut',['Bookings'=>$statuses],$total>0);
    echo '</div></section>';
}

function adminReport(): void
{
    $reportPage=($_GET['page']??'')==='admin-reports';
    if (!$reportPage) { overviewDashboard(overviewAnalytics(overviewDateRange())); return; }
    $data=reportData(dateRange());
    echo '<section class="report-workspace">';
    dateFilter($data['range'],$data['reports'][reportChoice()][0]);
    if ($reportPage) {
        $type=reportChoice();
        echo '<header class="report-result-header"><div><span class="report-print">ArenaOS · Administrative report</span><h2>'.e(REPORT_TYPES[$type]).'</h2><p class="muted">'.e(date('d M Y',strtotime($data['range'][0]))).' – '.e(date('d M Y',strtotime($data['range'][1]))).' · MYT</p></div><div class="actions report-export"><button type="button" class="btn" data-dialog="report-methodology">'.icon('info').' Methodology</button><button type="button" class="btn" data-print>'.icon('printer').' Print / Save as PDF</button>';
        linkTo('admin-reports','Export CSV','btn btn-ink',['export'=>1]+array_intersect_key($_GET,array_flip(['from','to','period','report','sport','facility','status','q','sort','column'])));
        echo '</div></header><dialog class="chart-values-dialog" id="report-methodology" aria-labelledby="report-methodology-title"><div class="chart-values-heading"><h2 id="report-methodology-title">Report methodology</h2><form method="dialog"><button class="btn" aria-label="Close">'.icon('x').'</button></form></div><div class="chart-values-body"><p>Booking reports use session start dates. Simulated collections use transaction dates. Booked utilization uses current operating hours. Active customer counts reflect current accounts. Search limits report rows, charts and exports. Facility utilization is an estimate based on current operating hours, not historical availability. Rental values include all selected booking statuses and are not collected revenue.</p><form method="dialog"><button class="btn btn-ink">Close</button></form></div></dialog>'; [$titles,$records]=filteredReport($data,$type);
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
        if ($applied) echo '<p class="report-context">'.e(implode(' · ',$applied)).'</p>';
        $summary=match($type) {
            'booking'=>'Total rental value: '.money(array_sum(array_column($records,6))),
            'collection'=>'Net collections: '.money(array_sum(array_column($records,3))),
            'facility'=>'Booked hours: '.number_format(array_sum(array_column($records,1)),2),
            'community'=>'Paid spots: '.array_sum(array_column($records,5)),
            'sport','recovery'=>'Bookings represented: '.array_sum(array_column($records,1)),
            default=>'Successful transactions: '.count(array_filter($records,static fn($r)=>$r[4]==='successful')),
        };
        $kpis=['Matching rows'=>number_format(count($records))];
        [$summaryLabel,$summaryValue]=explode(': ',$summary,2); $kpis[$summaryLabel]=$summaryValue;
        if ($type==='collection') { $kpis['Total collections']=money(array_sum(array_column($records,1))); $kpis['Refunds']=money(array_sum(array_column($records,2))); }
        if ($type==='community') $kpis['Player limits']=number_format(array_sum(array_column($records,4)));
        if ($type==='booking') $kpis['Confirmed bookings']=count(array_filter($records,static fn($r)=>$r[5]==='confirmed'));
        $kpis=reportMetrics($type,$records,$kpis);
        echo '<div class="report-kpis">'; foreach ($kpis as $label=>$value) echo '<div><span>'.e($label).'</span><strong>'.e($value).'</strong></div>'; echo '</div>';
        if ($records) reportChart($type,$records); else emptyState('No matching report records. Adjust the filters and try again.');
        echo '<h3 class="report-table-heading">Report details</h3><p class="report-print">Generated '.e(date('j M Y, H:i').' MYT').'</p><div class="report-screen">';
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
function overviewList(string $predicate,string $key): array
{
    $total=(int)(row("SELECT COUNT(*) AS total FROM bookings b WHERE $predicate")['total']??0);
    $page=min(max(1,(int)($_GET[$key]??1)),max(1,(int)ceil($total/8)));
    $offset=($page-1)*8;
    $records=rows("SELECT b.booking_id,b.start_datetime,b.booking_type,b.status,f.facility_name FROM bookings b JOIN facilities f ON f.facility_id=b.facility_id WHERE $predicate ORDER BY b.start_datetime,b.booking_id LIMIT 8 OFFSET $offset");
    return [$records,$page,$total];
}
function overviewPager(string $key,int $page,int $total,string $label): void
{
    $pages=max(1,(int)ceil($total/8));
    $args=array_intersect_key($_GET,array_flip(['overview_period','overview_year','overview_month','upcoming_page','monitor_page']));
    $first=$total?($page-1)*8+1:0;
    echo '<nav class="pager overview-pager" aria-label="'.e($label.' pagination').'"><small>'.$first.'–'.min($page*8,$total).' of '.$total.'</small><div class="overview-page-controls">';
    foreach (['Previous'=>$page-1,'Next'=>$page+1] as $name=>$target) {
        if ($name==='Next') echo '<span class="overview-page-count">Page '.$page.' of '.$pages.'</span>';
        $symbol=$name==='Previous'?'chevron-left':'chevron-right';
        $content=$name==='Previous'?icon($symbol).e($name):e($name).icon($symbol);
        if ($target<1 || $target>$pages) echo '<span class="overview-page-disabled" aria-disabled="true">'.$content.'</span>';
        else echo '<a class="overview-page-link" href="'.e(url('admin',array_replace($args,[$key=>$target]))).'">'.$content.'</a>';
    }
    echo '</div></nav>';
}

function overviewDashboard(array $data): void
{
    $m=$data['metrics'];
    echo '<section class="overview-dashboard operational-overview" aria-label="Operational overview"><header class="overview-header"><form method="get" class="overview-period">'; hidden('page','admin');
    selectField('Period','overview_period',['all'=>'All time','yearly'=>'Yearly','monthly'=>'Monthly'],$_GET['overview_period']??'all');
    echo '<div class="overview-period-fields" data-overview-period="yearly monthly"><label>Year<input type="number" name="overview_year" min="1000" max="9998" value="'.e($_GET['overview_year']??date('Y')).'"></label></div>';
    echo '<div class="overview-period-fields" data-overview-period="monthly">';
    selectField('Month','overview_month',array_combine(range(1,12),array_map(static fn($m)=>date('F',mktime(0,0,0,$m,1,2026)),range(1,12))),(string)(int)($_GET['overview_month']??date('m'))); echo '</div>';
    adminFilterActions('admin'); echo '</form></header><div class="overview-kpis">';
    foreach ([['calendar','Total bookings',$m['Total bookings'],'admin-bookings'],['users','Active customers (current)',$m['Active customers (current)'],'admin-customers'],['wallet','Net collections',money($m['Net collections RM']),'admin-payments'],['activity','Community sessions',$m['Community sessions'],'admin-bookings']] as [$symbol,$name,$value,$route]) {
        echo '<a class="overview-kpi" href="'.e(url($route)).'">'.icon($symbol).'<span>'.e($name).'</span><strong>'.e($value).'</strong></a>';
    }
    echo '</div><p class="muted">Bookings use session dates; collections use transaction dates. Active customers reflect current accounts. All collections are simulated.</p>';
    overviewAnalyticsSection($data);
    [$upcoming,$upcomingPage,$upcomingTotal]=overviewList("b.start_datetime>=NOW() AND b.status IN ('confirmed','forming','at_risk','pending_payment')",'upcoming_page');
    [$attention,$attentionPage,$attentionTotal]=overviewList("b.booking_type='community' AND b.status IN ('forming','at_risk') AND b.start_datetime<=DATE_ADD(NOW(),INTERVAL 24 HOUR)",'monitor_page');
    echo '<div class="operational-grid"><section class="panel"><div class="section-head"><h2>Upcoming bookings</h2>'; linkTo('admin-bookings','All bookings','btn btn-outline-secondary'); echo '</div><p class="muted">Upcoming reservations, ordered by start time.</p><div class="overview-table-slot">';
    table(['Booking','Facility','Starts','Type','Status'],array_map(static fn($b)=>[queryLink('#'.$b['booking_id'],['id'=>$b['booking_id']],'admin-bookings'),e($b['facility_name']),e(when($b['start_datetime'],'d M, H:i')),e(label($b['booking_type'])),badge($b['status'])],$upcoming));
    echo '</div>';
    overviewPager('upcoming_page',$upcomingPage,$upcomingTotal,'Upcoming bookings');
    echo '</section><section class="panel"><div class="section-head"><h2>Community games to monitor</h2></div><p class="muted">Open games within 24 hours or awaiting settlement.</p><div class="overview-table-slot">';
    if (!$attention) emptyState('No community games require attention in this window.');
    else table(['Booking','Facility','Starts','Status'],array_map(static fn($b)=>[queryLink('#'.$b['booking_id'],['id'=>$b['booking_id']],'admin-bookings'),e($b['facility_name']),e(when($b['start_datetime'],'d M, H:i')),badge($b['status'])],$attention));
    echo '</div>';
    overviewPager('monitor_page',$attentionPage,$attentionTotal,'Community games');
    echo '</section></div><div class="overview-bottom"><p class="muted">Historical trends, facility utilization and financial breakdowns are available in Reports.</p>'; linkTo('admin-reports','View reports','btn btn-lime'); echo '</div></section>';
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
function reportMetrics(string $type,array $records,array $kpis): array
{
    $count=count($records);
    $sum=static fn(int $col)=>array_sum(array_column($records,$col));
    $matching=static fn(int $col,string $value)=>count(array_filter($records,static fn($r)=>$r[$col]===$value));
    return match($type) {
        'booking'=>['Bookings'=>number_format($count),'Private bookings'=>$matching(4,'private'),'Community bookings'=>$matching(4,'community'),'Rental value (all statuses)'=>money($sum(6))],
        'collection'=>['Total collections'=>money($sum(1)),'Total refunds'=>money($sum(2)),'Net collections'=>money($sum(3)),'Months with transactions'=>$count],
        'payment'=>['Transactions'=>$count,'Successful'=>$matching(4,'successful'),'Incoming collections'=>money(array_sum(array_map(static fn($r)=>$r[4]==='successful'&&$r[3]!=='refund'?(float)$r[5]:0,$records))),'Refunds'=>money(array_sum(array_map(static fn($r)=>$r[4]==='successful'&&$r[3]==='refund'?(float)$r[5]:0,$records)))],
        'facility'=>['Facilities'=>$count,'Booked hours'=>number_format($sum(1),2),'Estimated operating hours'=>number_format($sum(2),2),'Weighted utilization'=>$sum(2)>0?number_format(100*$sum(1)/$sum(2),2).'%':'—'],
        'sport'=>['Sports represented'=>$count,'Bookings'=>$sum(1),'Leading sport'=>$count?array_column($records,0)[array_search(max(array_column($records,1)),array_column($records,1))]:'—'],
        'community'=>['Community sessions'=>$count,'Paid spots'=>$sum(5),'Player limits'=>$sum(4),'Spot fill rate'=>$sum(4)>0?number_format(100*$sum(5)/$sum(4),1).'%':'—'],
        default=>$kpis,
    };
}
function reportChart(string $type,array $records): void
{
    $group=static function(int $key,?int $measure=null,?callable $transform=null) use ($records): array {
        $out=[];
        foreach ($records as $r) {
            $k=$transform?$transform($r[$key]):(string)$r[$key];
            $out[$k]=($out[$k]??0)+($measure===null?1:(float)$r[$measure]);
        }
        return $out;
    };
    $month=static fn($v)=>substr($v,0,7);
    $human=static fn($v)=>label((string)$v);
    $draw=static function($title,$desc,$kind,$series,$unit='count') {
        overviewChart('report',$title,$desc,$kind,$series,(bool)reset($series),$unit);
    };
    echo '<div class="overview-analytics report-analytics"><div class="overview-analytics-grid">';
    switch($type) {
        case 'booking':
            $trend=$group(3,null,$month); ksort($trend);
            $draw('Booking activity','Bookings by session month.','line',['Bookings'=>$trend]);
            $draw('Booking status','Current status of matching bookings.','doughnut',['Bookings'=>$group(5,null,$human)]);
            $sports=$group(2); arsort($sports);
            $draw('Sport demand','Matching bookings by sport.','horizontal',['Bookings'=>$sports]);
            $draw('Booking mix','Private versus community bookings.','doughnut',['Bookings'=>$group(4,null,$human)]);
            break;
        case 'collection':
            $incoming=$group(0,1); $refund=$group(0,2); $net=$group(0,3);
            ksort($incoming); ksort($refund); ksort($net);
            $draw('Collections and refunds','Successful money movement by transaction month.','bar',['Collections'=>$incoming,'Refunds'=>$refund],'RM');
            $draw('Net collection trend','Collections less refunds; negative values retained.','line',['Net collections'=>$net],'RM');
            break;
        case 'payment':
            $draw('Transaction results','All matching transaction statuses.','doughnut',['Transactions'=>$group(4,null,$human)]);
            $draw('Transaction types','Counts, including unsuccessful transactions.','horizontal',['Transactions'=>$group(3,null,$human)]);
            break;
        case 'facility':
            $hours=$group(0,1); arsort($hours);
            $util=$group(0,3); arsort($util);
            $draw('Booked hours','Confirmed and completed sessions.','horizontal',['Hours'=>$hours],'hours');
            $draw('Estimated utilization','Booked hours divided by current operating hours.','horizontal',['Utilization'=>$util],'%');
            break;
        case 'sport':
            $sports=$group(0,1); arsort($sports);
            $draw('Sport demand ranking','Matching bookings by sport.','horizontal',['Bookings'=>$sports]);
            $draw('Share of demand','Proportion of matching bookings.','doughnut',['Bookings'=>$sports]);
            break;
        case 'community':
            $draw('Session outcomes','Current booking statuses.','doughnut',['Sessions'=>$group(6,null,$human)]);
            $paid=$group(2,5); $limit=$group(2,4);
            $draw('Participation by format','Paid spots compared with player limits.','horizontal',['Paid spots'=>$paid,'Player limit'=>$limit]);
            break;
        case 'recovery':
            $draw('Settlement outcomes','Matching community bookings by settlement state.','horizontal',['Bookings'=>$group(0,1,$human)]);
            break;
    }
    echo '</div></div>';
}
