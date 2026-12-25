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

$labels=['Sport','Schedule','Court','Review & Pay'];
foreach ([false,true] as $community) {
    foreach ($labels as $index=>$label) {
        ob_start();
        bookingProgress($index+1,$community);
        $progress=ob_get_clean();
        $dom=new DOMDocument();
        check($dom->loadHTML('<!doctype html><html><body>'.$progress.'</body></html>', LIBXML_NOERROR | LIBXML_NOWARNING), 'Booking progress markup invalid');
        $xpath=new DOMXPath($dom);
        $nav=$xpath->query('//nav[@class="booking-progress"]');
        check($nav->length===1, 'Booking progress navigation missing');
        check($nav->item(0)->getAttribute('aria-label')===($community?'Create a game':'Book a court').' progress', 'Booking progress accessible name incorrect');
        $steps=$xpath->query('//nav[@class="booking-progress"]/ol/li');
        check($steps->length===4, 'Booking progress step count incorrect');
        foreach ($labels as $position=>$expected) {
            $step=$steps->item($position);
            check($xpath->evaluate('string(./span[last()])',$step)===$expected, "Booking progress label incorrect: $expected");
            $state=$position===$index?'current':($position<$index?'complete':'upcoming');
            check($step->getAttribute('class')==='step-'.$state, "Booking progress state incorrect: $expected");
            check($step->getAttribute('aria-current')===($position===$index?'step':''), "Booking progress announcement incorrect: $expected");
        }
    }
}

echo "PASS: customer routes, renderer entry points, public/admin separation and progress semantics\n";
