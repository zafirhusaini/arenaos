<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') {
    http_response_code(404);
    exit;
}
require __DIR__.'/../includes/bootstrap.php';
require __DIR__.'/../includes/booking.php';
require __DIR__.'/../includes/reports.php';

function check(bool $condition,string $test): void
{
    if (!$condition) throw new RuntimeException("Failed: $test");
    echo "OK $test\n";
}

function rejects(callable $action,string $test,?string $expected=null): void
{
    try {
        $action();
    } catch (DomainException $e) {
        check($expected===null || $e->getMessage()===$expected,$test);
        return;
    }
    check(false,$test);
}

$_SESSION=['uid'=>1];
check(bookingTime('2028-02-29','23:59')->getOffset()===28800,'Malaysian wall time');
rejects(fn()=>bookingTime('2027-02-29','12:00'),'impossible day');
rejects(fn()=>bookingTime('2028-02-29','24:00'),'next-day rollover');
rejects(fn()=>positive('2147483648'),'out of range ID');
rejects(fn()=>validateFields(['id'=>['1']]),'array form value');
rejects(fn()=>validateFields(['name'=>"a\0b"]),'embedded null');
rejects(fn()=>bookingQuote(['sport'=>1,'spots'=>1,'type'=>'other']),'unknown booking type');
$search=['sport'=>1,'spots'=>1,'start'=>'12:00','end'=>'13:00'];
rejects(fn()=>bookingQuote($search+['date'=>date('Y-m-d',strtotime('+16 days'))]),'private advance limit','Choose a valid same-day interval within the booking window.');
rejects(fn()=>bookingQuote($search+['date'=>date('Y-m-d',strtotime('+9 days')),'type'=>'community','format'=>1]),'community advance limit','Choose a valid same-day interval within the booking window.');
$key=saveQuote('join',[]);
rejects(fn()=>settleQuote(1,$key,'create'),'cross-operation quote','This quote expired. Request a new quote.');
$_SESSION['quotes'][$key]['expires']=time()-1;
rejects(fn()=>settleQuote(1,$key),'expired quote','This quote expired. Request a new quote.');
$_GET=['period'=>'custom','from'=>'2026-04-08','to'=>'2026-04-07'];
rejects(fn()=>dateRange(),'reversed date range');
$data=['reports'=>['sport'=>[['Sport','Bookings'],[['Tennis',2],['Badminton',11],['Basketball',3]]]]];
$_GET=['q'=>'ba','sort'=>'desc','column'=>'1'];
[, $records]=filteredReport($data,'sport');
check(array_column($records,1)===[11,3],'shared report search and numeric sort');
$_GET['column']='9';
rejects(fn()=>filteredReport($data,'sport'),'invalid sort column');
