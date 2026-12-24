<?php
function fieldError(string $field,string $message): never
{
    $GLOBALS['fieldErrors'][$field]=$message;
    throw new DomainException($message);
}

function credentials(string $action): never
{
    $email = strtolower(trim((string)($_POST['email']??'')));
    $password = (string)($_POST['password']??'');
    if (strlen($password)>72 && $action==='login') throw new DomainException('Unable to sign in. Check your email and password or contact the centre.');
    if (!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>150) fieldError('email','Enter a valid email address.');
    if (($_SESSION['login_retry']??0)>time()) throw new DomainException('Please wait a few seconds, then try again.');
    if ($action==='register') {
        if ($password!==($_POST['confirm_password']??'')) fieldError('confirm_password','Passwords must match.');
        $name=trim((string)($_POST['name']??''));
        if ($name==='' || preg_match_all('/./us',$name)>100) fieldError('name','Enter your full name (up to 100 characters).');
        if (preg_match_all('/./us',$password)<8 || strlen($password)>72) fieldError('password','Use at least 8 characters and a shorter password if it exceeds the supported length.');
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
        fieldError('password','Unable to sign in. Check your email and password or contact the centre.');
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
function authPage(bool $register): void
{
    echo '<div class="auth"><div class="panel">';
    heading('ARENAOS ACCOUNT',$register?'Create your ArenaOS account':'Sign in to ArenaOS');
    if (isset($_SESSION['after_login'][1]['quote'])) echo '<p>Continue to review your booking. No payment has been made.</p>';
    formOpen($register?'register':'login','stack');
    if ($register) field('Full name','name','text',$_POST['name']??'',true,['autocomplete'=>'name']);
    field('Email address','email','email',$_POST['email']??'',true,['autocomplete'=>'username']);
    if ($register) {
        field('Password (minimum 8 characters)','password','password','',true,['autocomplete'=>'new-password','minlength'=>8]);
        field('Confirm password','confirm_password','password');
        echo '<small>Use at least 8 characters and choose a unique password.</small>';
    } else field('Password','password','password');
    cta($register?'Create account':'Sign in','btn btn-ink'); echo '</form><p class="auth-toggle">';
    $register?linkTo('login','Already have an account? Sign in'):linkTo('register','New to ArenaOS? Create an account');
    echo '</p></div></div>';
}

function accountSettings(array $user): void
{
    heading('ACCOUNT','Account Settings');
    if (($_POST['action']??'')==='profile') {
        $user['full_name']=$_POST['name']??$user['full_name'];
        $user['email']=$_POST['email']??$user['email'];
        $user['phone']=$_POST['phone']??$user['phone'];
    }
    echo '<div class="panel narrow">'; formOpen('profile','stack');
    field('Full name','name','text',$user['full_name']); field('Email','email','email',$user['email']);
    field('Phone','phone','tel',$user['phone'],false); field('Current password','password','password');
    field('New password (optional, 12–72 bytes)','new_password','password','',false);
    cta('Save profile'); echo '</form></div>';
}

function updateAccount(int $uid): void
{
    $name=trim((string)($_POST['name']??'')); $email=strtolower(trim((string)($_POST['email']??'')));
    $phone=trim((string)($_POST['phone']??'')); $new=(string)($_POST['new_password']??'');
    if ($phone!=='' && (!preg_match('/^\+?[0-9 ()-]+$/D',$phone) || !preg_match('/^\d{7,15}$/D',preg_replace('/\D/','',$phone)))) fieldError('phone','Enter a phone number with 7 to 15 digits.');
    if (!$name || strlen($name)>100 || !filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>150 || strlen($phone)>20 || ($new!=='' && (strlen($new)<12 || strlen($new)>72 || str_contains($new,"\0")))) throw new DomainException('Check the profile fields and password length.');
    $current=row('SELECT password_hash FROM users WHERE user_id=?',[$uid])['password_hash'];
    if (strlen($_POST['password']??'')>72 || !password_verify((string)($_POST['password']??''),$current)) fieldError('password','Current password is incorrect.');
    $stmt=db()->prepare("UPDATE users SET full_name=?,email=?,phone=?,password_hash=? WHERE user_id=? AND BINARY password_hash=? AND status='active'");
    $stmt->execute([$name,$email,$phone?:null,$new!==''?password_hash($new,PASSWORD_DEFAULT):$current,$uid,$current]);
    if (!$stmt->rowCount() && !row("SELECT 1 FROM users WHERE user_id=? AND BINARY password_hash=? AND status='active'",[$uid,$current])) {
        throw new DomainException('Your account changed. Sign in again.');
    }
    if ($new!=='') session_regenerate_id(true);
}
