<?php
declare(strict_types=1);

require __DIR__.'/bootstrap.php';
require __DIR__.'/layout.php';
require __DIR__.'/auth.php';
require __DIR__.'/catalogue.php';
require __DIR__.'/booking.php';
require __DIR__.'/reservation.php';
require __DIR__.'/join.php';
require __DIR__.'/checkout.php';
require __DIR__.'/cancellation.php';
require __DIR__.'/notifications.php';
require __DIR__.'/customer.php';
require __DIR__.'/admin.php';
require __DIR__.'/reports.php';
require __DIR__.'/danger.php';

// Root index accepts legacy bookmarked query URLs. Named pages select their own route.
if (isset($entryPage)) $_GET['page']=$entryPage;
$page=is_string($_GET['page']??null)?$_GET['page']:'';
$file=PAGE_FILES[$page]??'';
$isAdmin=str_starts_with($file,'admin/');
$isCustomer=str_starts_with($file,'customer/');
$user=null;
$error=null;
try {
    $browse=false;
    header('Cache-Control: no-store');
    $user=currentUser();
    $method=$_SERVER['REQUEST_METHOD'];
    if (!in_array($method,['GET','HEAD','POST'],true)) {
        header('Allow: GET, HEAD, POST'); http_response_code(405); exit;
    }
    if ((int)($_SERVER['CONTENT_LENGTH']??0)>16384) { http_response_code(413); exit; }
    try {
        validateFields($_GET);
        validateFields($_POST);
    } catch (DomainException $ex) {
        http_response_code(400); exit('Use one valid value per field.');
    }
    if ($page!=='' && $file==='') {
        http_response_code(404);
        $page='missing';
    }
    if ($page==='facilities' && in_array($method,['GET','HEAD'],true)) {
        $sport=positive($_GET['sport']??0);
        go('play',$sport?['sport'=>$sport]:[]);
    }
    $browse=in_array($page,['book','join'],true) && $method==='GET';
    if (($isAdmin||$isCustomer) && !$user && !$browse) {
        if ($isCustomer && $method==='GET') {
            $_SESSION['after_login']=[$page,array_intersect_key($_GET,array_flip(['id','status','quote']))];
        }
        go('login');
    }
    if ($isAdmin && $user['role']!=='admin' || $isCustomer && $user && $user['role']!=='customer') {
        http_response_code(403);
        $page='forbidden';
        $isAdmin=$isCustomer=false;
    }
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!in_array(strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0])),['application/x-www-form-urlencoded','multipart/form-data'],true)) {
            http_response_code(415); exit('Submit the form using a supported encoding.');
        }
        try { verifyPost(); }
        catch (DomainException $ex) { if ($page==='admin-danger') dangerAudit('csrf_denied',(int)($user['user_id']??0)); http_response_code(403); throw $ex; }
        $action=(string)($_POST['action']??'');
        if ($action==='logout') {
            $_SESSION=[];
            session_regenerate_id(true);
            go();
        }
        if (in_array($action,['login','register'],true) && !$user) credentials($action);
        if ($user && $user['role']==='customer' && $isCustomer) customerAction($action,(int)$user['user_id']);
        if ($user && $user['role']==='admin' && $isAdmin) {
            if ($action==='profile' && $page==='admin' && isset($_GET['account'])) {
                updateAccount((int)$user['user_id']);
                flash('Profile updated.');
                go('admin',['account'=>1]);
            }
            if ($page==='admin-danger') {
                if ($action==='danger-unlock') dangerUnlock();
                if ($action==='danger-delete') dangerDelete();
                if ($action==='danger-lock') { unset($_SESSION['danger_verified']); go('admin-danger'); }
                throw new DomainException('This action is unavailable.');
            }
            if ($action==='master-state') {
                $kind=(string)($_POST['kind']??'');
                [$table,$pk]=masterSpec($kind);
                changeStatus($kind,positive($_POST['id']??0),accountState());
                flash('Status updated.'); go('admin-'.$kind);
            }
            if ($action==='master') saveMaster();
            if ($action==='customer-status') {
                changeStatus('customers',positive($_POST['id']??null),accountState());
                flash('Customer status updated.');
                go('admin-customers');
            }
        }
        throw new DomainException('This action is unavailable.');
    }
    if ($isAdmin && $page==='admin-reports' && isset($_GET['export'])) exportReport();
} catch (DomainException $ex) {
    if (http_response_code()<400) http_response_code(400);
    $error=$ex->getMessage();
} catch (PDOException $ex) {
    if ($ex->getCode()==='45000') {
        http_response_code(409); $error=$ex->errorInfo[2]??'The operation was rejected.';
    } elseif (in_array($ex->errorInfo[1]??0,[1205,1213],true)) {
        http_response_code(409); $error='A simultaneous update interrupted the request. Check your records and review again.';
    } elseif (($ex->errorInfo[1]??0)===1062) {
        http_response_code(409); $error='This value or request already exists. Review your records.';
    } else {
        error_log('ArenaOS database error '.($ex->errorInfo[1]??$ex->getCode()));
        http_response_code(503); $error='The database is temporarily unavailable. Contact the site operator.';
    }
} catch (Throwable $ex) {
    error_log('ArenaOS setup error: '.$ex::class);
    http_response_code(503); $error='ArenaOS is temporarily unavailable. Check the application and database configuration.';
}
ob_start();
try {
    if (!$error || http_response_code()<500) {
        if ($isCustomer && $browse && $page==='book') bookPage();
        elseif ($isCustomer && $browse) joinPage(positive($_GET['id']??null));
        elseif ($isCustomer) customerPage($page,$user);
        elseif ($isAdmin && $page==='admin' && isset($_GET['account'])) accountSettings($user);
        elseif ($isAdmin) adminPage($page);
        else match($page) {
            ''=>home($user),
            'facilities'=>catalogue(false),
            'facility'=>facilityDetails(positive($_GET['id']??null)),
            'about'=>aboutArena(),
            'policies'=>bookingPolicies(),
            'community'=>catalogue(true),
            'play'=>playHub(),
            'help'=>helpCentre(),
            'login'=>authPage(false,$error),
            'register'=>authPage(true,$error),
            'forbidden'=>heading('ACCESS RESTRICTED','This page is unavailable to your account'),
            default=>heading('PAGE NOT FOUND','Page unavailable'),
        };
    }
    $content=ob_get_clean();
} catch (DomainException $ex) {
    ob_end_clean(); http_response_code(400); $error=$ex->getMessage(); $content='';
} catch (Throwable $ex) {
    ob_end_clean(); error_log('ArenaOS page error: '.$ex::class.' code '.$ex->getCode());
    http_response_code(503); $error='ArenaOS could not load this page. Check the database connection and migration status.'; $content='';
}
layoutStart($page?label($page):'Book smarter. Play together.', $user,$isAdmin && $user!==null);
$inlineAuthError=$error && $content!=='' && in_array($page,['login','register'],true);
if (!$inlineAuthError && ($error || isset($_SESSION['flash']))) {
    echo '<div class="'.(($isAdmin||$isCustomer)?'':'container').' message"><p role="'.($error?'alert':'status').'" class="alert '.($error?'alert-warning':'alert-success').'">'.e($error??$_SESSION['flash']).'</p></div>';
    unset($_SESSION['flash']);
}
if ($error && $content==='' && http_response_code()>=400) {
    echo '<div class="container pb-4">';
    if ($page==='checkout' && isset($_GET['quote'])) {
        linkTo('checkout','Check payment or retry','btn btn-ink',['quote'=>$_GET['quote']]);
        linkTo('my-bookings','Check My Bookings','back-link');
    } elseif ($browse ?? false) linkTo('play','Choose another time or game','btn btn-ink');
    elseif ($isCustomer) linkTo('my-bookings','Return to my bookings','btn btn-ink');
    elseif (isset(PAGE_FILES[$page])) linkTo($page,'Reset and try again','btn btn-ink');
    echo '</div>';
}
echo $content;
layoutEnd($isAdmin && $user!==null);
