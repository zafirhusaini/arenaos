<?php
declare(strict_types=1);

// Read-only interface smoke test; no database or private configuration required.
require __DIR__.'/../../includes/bootstrap.php';
require __DIR__.'/../../includes/layout.php';
require __DIR__.'/../../includes/catalogue.php';
require __DIR__.'/../../includes/reservation.php';

function check(bool $ok,string $message): void
{
    if (!$ok) { fwrite(STDERR,"FAIL: $message\n"); exit(1); }
}

$root=dirname(__DIR__,2);
foreach (['play','facilities','facility','community','about','policies','help',
          'book','join','checkout','my-bookings','booking','payments','receipt',
          'notifications','profile','login','register'] as $route) {
    check(isset(PAGE_FILES[$route]),"Route missing: $route");
    check(is_file($root.'/'.PAGE_FILES[$route]),"Entry file missing: $route");
}
foreach (['home','playHub','catalogue','facilityDetails','aboutArena',
          'bookingPolicies','bookingProgress','gameList'] as $callable) {
    check(function_exists($callable),"Renderer missing: $callable");
}

$_GET['page']='play';
$GLOBALS['user']=null;
ob_start();
layoutStart('Interface test',null,false);
layoutEnd(false);
$html=ob_get_clean();
foreach (['Home','Play','Community','About Us','Help','Help Centre','About ArenaOS',
          'Booking Policies','Create an account'] as $label) {
    check(str_contains($html,$label),"Navigation/footer label missing: $label");
}
check(str_contains($html,'aria-current="page" href="'.e(url('play')).'"'), 'Play navigation state missing');
check(!str_contains($html,'href="'.e(url('facilities')).'"'), 'Retired Facilities navigation link present');
check(str_contains($html,'href="'.e(url('play')).'"'), 'Play discovery link missing');
check(!str_contains($html,'id="admin-navigation"'), 'Admin sidebar leaked into public layout');

$_GET['page']='admin';
$admin=['role'=>'admin','full_name'=>'Test Operator'];
$GLOBALS['user']=$admin;
$_SESSION=[];
ob_start();
layoutStart('Admin interface test',$admin,true);
layoutEnd(true);
$adminHtml=ob_get_clean();
check(str_contains($adminHtml,'id="admin-navigation"'), 'Admin sidebar missing');
check(!str_contains($adminHtml,'footer-grid'), 'Customer footer leaked into admin workspace');

ob_start();
bookingProgress(3,false);
$progress=ob_get_clean();
check(str_contains($progress,'aria-current="step"'), 'Booking progress not announced');
check(str_contains($progress,'Time'), 'Booking progress label missing');

echo "PASS: customer routes, renderer entry points, public/admin separation and progress semantics\n";
