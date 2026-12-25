<?php
require_once __DIR__.'/account.php';
function fieldError(string $field,string $message): never
{
    $GLOBALS['fieldErrors'][$field]=$message;
    throw new DomainException($message);
}

function credentials(string $action): never
{
    $email = strtolower(trim((string)($_POST['email']??'')));
    $password = (string)($_POST['password']??'');
    if (strlen($password)>72 && $action==='login') throw new DomainException('We could not sign you in. Check your email and password, then try again.');
    if (!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>150) fieldError('email','Enter a valid email address.');
    if (($_SESSION['login_retry']??0)>time()) throw new DomainException('Please wait a few seconds, then try again.');
    if ($action==='register') {
        if ($password!==($_POST['confirm_password']??'')) fieldError('confirm_password','Passwords must match.');
        $name=trim((string)($_POST['name']??''));
        if ($name==='' || preg_match_all('/./us',$name)>100) fieldError('name','Enter your full name (up to 100 characters).');
        if ($error=passwordPolicyError($password,'customer')) fieldError('password',$error);
        try {
            rows("INSERT INTO users(full_name,email,password_hash,role,status) VALUES(?,?,?,'customer','active')",[$name,$email,password_hash($password,PASSWORD_DEFAULT)]);
        } catch (PDOException $ex) {
            if (($ex->errorInfo[1]??0)===1062) fieldError('email','This email is already registered. Sign in instead.');
            throw $ex;
        }
    }
    $user=row("SELECT user_id,password_hash,role,status FROM users WHERE email=?",[$email]);
    if (!$user || !password_verify($password,$user['password_hash']) || $user['status']!=='active') {
        $_SESSION['login_retry']=time()+3;
        fieldError('password','We could not sign you in. Check your email and password, then try again.');
    }
    $next=$_SESSION['after_login']??null;
    // Carry only the selected guest quote across the session boundary.
    $key=$next[1]['quote']??'';
    $intent=$_SESSION['quotes'][$key]??null;
    session_regenerate_id(true);
    $_SESSION=['uid'=>$user['user_id']];
    if (($next[0]??'')==='checkout' && $user['role']==='customer' &&
        ($intent['version']??0)===5 && $intent['owner']===null && in_array($intent['type'],['create','join'],true)) {
        $_SESSION['quotes'][$key]=['owner'=>(int)$user['user_id']]+$intent;
    }
    if ($next && $user['role']==='customer') go($next[0],$next[1]);
    go($user['role']==='admin'?'admin':'');
}
function authPage(bool $register, ?string $error=null): void
{
    echo '<div class="auth auth-refined"><div class="panel"><div class="auth-symbol">'.icon($register?'user-plus':'user-round').'</div>';
    heading('WELCOME TO ARENAOS',$register?'Create your account':'Welcome back',$register?'Create an account to book courts and join community games.':'Sign in to continue your booking or manage your games.');
    if (isset($_SESSION['after_login'][1]['quote'])) echo '<p class="notice" role="status">Your court or game is ready for review after you sign in. No payment has been made.</p>';
    if ($error && empty($GLOBALS['fieldErrors'])) echo '<p class="auth-feedback" role="alert">'.e($error).'</p>';
    formOpen($register?'register':'login','stack');
    if ($register) field('Full name','name','text',$_POST['name']??'',true,['autocomplete'=>'name']);
    field('Email address','email','email',$_POST['email']??'',true,['autocomplete'=>'username']);
    if ($register) {
        field('Password (minimum 8 characters)','password','password','',true,['autocomplete'=>'new-password','minlength'=>passwordMinimum('customer')]);
        field('Confirm password','confirm_password','password');
        echo '<small>Use at least 8 characters and choose a unique password.</small>';
    } else field('Password','password','password');
    cta($register?'Create account':'Sign in','btn btn-ink'); echo '</form><p class="auth-toggle">';
    $register?linkTo('login','Already have an account? Sign in'):linkTo('register','New to ArenaOS? Create an account');
    echo '</p><p class="auth-help">Need a hand? '; linkTo('help','Visit Help'); echo '</p></div></div>';
}

