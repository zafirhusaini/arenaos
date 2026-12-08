<?php
function credentials(string $action): never
{
    $email = strtolower(trim((string)($_POST['email']??'')));
    $password = (string)($_POST['password']??'');
    if (!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>150) throw new DomainException('Enter a valid email address.');
    if ($action==='register') {
        $name=trim((string)($_POST['name']??''));
        if ($name==='' || strlen($name)>100 || strlen($password)<12 || strlen($password)>72 || str_contains($password,"\0")) throw new DomainException('Enter your name and a password between 12 and 72 bytes.');
        try {
            rows("INSERT INTO users(full_name,email,password_hash,role,status) VALUES(?,?,?,'customer','active')",[$name,$email,password_hash($password,PASSWORD_DEFAULT)]);
        } catch (PDOException $ex) {
            if (($ex->errorInfo[1]??0)===1062) throw new DomainException('An account already uses this email.');
            throw $ex;
        }
    }
    if (($_SESSION['login_retry']??0)>time()) throw new DomainException('Wait a few seconds before trying again.');
    $user=row("SELECT user_id,password_hash,role,status FROM users WHERE email=?",[$email]);
    if (!$user || !password_verify($password,$user['password_hash']) || $user['status']!=='active') {
        $_SESSION['login_retry']=time()+3;
        throw new DomainException('Email or password is incorrect, or your account is unavailable.');
    }
    $next=$_SESSION['after_login']??null;
    session_regenerate_id(true);
    $_SESSION=['uid'=>$user['user_id']];
    if ($next && $user['role']==='customer') go($next[0],$next[1]);
    go($user['role']==='admin'?'admin':'');
}
function authPage(bool $register): void
{
    echo '<div class="container content auth"><div class="panel">';
    heading('ARENAOS ACCOUNT',$register?'Create your account':'Welcome back');
    formOpen($register?'register':'login','stack');
    if ($register) field('Full name','name');
    field('Email address','email','email');
    field($register?'Password (at least 12 characters)':'Password','password','password');
    cta($register?'Create account':'Sign in'); echo '</form><p class="auth-toggle">';
    $register?linkTo('login','Already registered? Sign in'):linkTo('register','New to ArenaOS? Create an account');
    echo '</p></div></div>';
}

function accountSettings(array $user): void
{
    heading('ACCOUNT','Account Settings');
    echo '<div class="panel narrow">'; formOpen('profile','stack');
    field('Full name','name','text',$user['full_name']); field('Email','email','email',$user['email']);
    field('Phone','phone','tel',$user['phone'],false); field('Current password','password','password');
    field('New password (optional, 12 characters minimum)','new_password','password','',false);
    cta('Save profile'); echo '</form></div>';
}

function updateAccount(int $uid): void
{
    $name=trim((string)($_POST['name']??'')); $email=strtolower(trim((string)($_POST['email']??'')));
    $phone=trim((string)($_POST['phone']??'')); $new=(string)($_POST['new_password']??'');
    if (!$name || strlen($name)>100 || !filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>150 || strlen($phone)>20 || ($new!=='' && (strlen($new)<12 || strlen($new)>72 || str_contains($new,"\0")))) throw new DomainException('Check the profile fields and password length.');
    $current=row('SELECT password_hash FROM users WHERE user_id=?',[$uid])['password_hash'];
    if (!password_verify((string)($_POST['password']??''),$current)) throw new DomainException('Current password is incorrect.');
    rows('UPDATE users SET full_name=?,email=?,phone=?,password_hash=? WHERE user_id=?',[$name,$email,$phone?:null,$new!==''?password_hash($new,PASSWORD_DEFAULT):$current,$uid]);
    if ($new!=='') session_regenerate_id(true);
}
