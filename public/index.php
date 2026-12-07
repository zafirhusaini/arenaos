<?php
declare(strict_types=1);

require __DIR__.'/../src/bootstrap.php';
require __DIR__.'/../src/layout.php';
require __DIR__.'/../src/auth.php';
require __DIR__.'/../src/catalogue.php';
require __DIR__.'/../src/booking.php';
require __DIR__.'/../src/customer.php';
require __DIR__.'/../src/admin.php';

$path=parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH);
$basePath=rtrim((string)parse_url(url(),PHP_URL_PATH),'/');
if (!in_array($path,[$basePath,$basePath.'/',$basePath.'/index.php'],true)) {
    http_response_code(404);
    layoutStart('Page unavailable',null);
    echo '<div class="container content">';
    heading('PAGE NOT FOUND','Page unavailable');
    echo '</div>';
    layoutEnd(false);
    exit;
}
$page=is_string($_GET['page']??null)?$_GET['page']:'';
$public=['','facilities','community','login','register'];
$customer=['dashboard','book','join','my-bookings','booking','payments','receipt','notifications','profile'];
$admin=['admin','admin-facilities','admin-sports','admin-formats','admin-bookings','admin-customers','admin-payments','admin-automation','admin-reports'];
$isAdmin=in_array($page,$admin,true);
$isCustomer=in_array($page,$customer,true);
$user=null;
$error=null;
try {
    $user=currentUser();
    if (!in_array($page,[...$public,...$customer,...$admin],true)) {
        http_response_code(404);
        $page='missing';
    }
    if (($isAdmin||$isCustomer) && !$user) {
        if (in_array($page,['book','join'],true) && $_SERVER['REQUEST_METHOD']==='GET') {
            $_SESSION['after_login']=[$page,array_intersect_key($_GET,array_flip(['id','type','sport','facility']))];
        }
        go('login');
    }
    if ($isAdmin && $user['role']!=='admin' || $isCustomer && $user['role']!=='customer') {
        http_response_code(403);
        $page='forbidden';
        $isAdmin=$isCustomer=false;
    }
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        verifyPost();
        $action=(string)($_POST['action']??'');
        if ($action==='logout') {
            $_SESSION=[];
            session_regenerate_id(true);
            go();
        }
        if (in_array($action,['login','register'],true) && !$user) credentials($action);
        if ($user && $user['role']==='customer' && $isCustomer) customerAction($action,(int)$user['user_id']);
        if ($user && $user['role']==='admin' && $isAdmin) {
            if ($action==='master') saveMaster();
            if ($action==='customer-status') {
                rows("UPDATE users SET status=? WHERE user_id=? AND role='customer'",
                    [($_POST['status']??'')==='inactive'?'inactive':'active',positive($_POST['id']??null)]);
                flash('Customer status updated.');
                go('admin-customers');
            }
        }
        throw new DomainException('This action is unavailable.');
    }
    if ($isAdmin && $page==='admin-reports' && isset($_GET['export'])) exportReport();
} catch (DomainException $ex) {
    http_response_code(400); $error=$ex->getMessage();
} catch (PDOException $ex) {
    if ($ex->getCode()==='45000') {
        http_response_code(409); $error=$ex->errorInfo[2]??'The operation was rejected.';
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
        if ($isCustomer) customerPage($page,$user);
        elseif ($isAdmin) adminPage($page);
        else match($page) {
            ''=>home(),
            'facilities'=>catalogue(false),
            'community'=>catalogue(true),
            'login'=>authPage(false),
            'register'=>authPage(true),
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
if ($error || isset($_SESSION['flash'])) {
    echo '<div class="'.(($isAdmin||$isCustomer)?'':'container').' message"><p role="alert" class="alert '.($error?'alert-warning':'alert-success').'">'.e($error??$_SESSION['flash']).'</p></div>';
    unset($_SESSION['flash']);
}
echo $content;
layoutEnd(($isAdmin||$isCustomer) && $user!==null);
