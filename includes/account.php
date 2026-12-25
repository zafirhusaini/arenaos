<?php
function accountSettings(array $user): void
{
    heading('MY ACCOUNT','Account settings','Update your personal details and sign-in password.');
    if (($_POST['action']??'')==='profile') {
        $user['full_name']=$_POST['name']??$user['full_name'];
        $user['email']=$_POST['email']??$user['email'];
        $user['phone']=$_POST['phone']??$user['phone'];
    }
    echo '<div class="account-settings"><div class="panel account-edit">'; formOpen('profile','account-form');
    echo '<div class="account-fields"><section class="account-section"><h2>'.icon('user-round').' Personal details</h2><p class="muted">Manage your contact information.</p>';
    field('Full name','name','text',$user['full_name'],true,['autocomplete'=>'name']); field('Email','email','email',$user['email'],true,['autocomplete'=>'email']);
    field('Phone (optional)','phone','tel',$user['phone'],false,['autocomplete'=>'tel']); echo '</section><section class="account-section"><h2>'.icon('lock-keyhole').' Password and security</h2><p class="muted">Enter your current password to save any changes.</p>'; field('Current password','password','password','',true,['autocomplete'=>'current-password']);
    field('New password (optional, at least 12 characters)','new_password','password','',false,['minlength'=>12,'autocomplete'=>'new-password']);
    echo '<p class="muted">Leave the new password blank to keep your existing password.</p></section></div><div class="account-save">';
    cta('Save changes','btn btn-lime'); echo '</div></form></div>';
    if ($user['role']==='customer') {
        echo '<div class="panel account-session"><div><h2>'.icon('log-out').' Sign out</h2><p class="muted">End your current session on this device.</p></div><form method="post" action="'.e(url('logout')).'">'; hidden('csrf',token());
        cta('Sign out','btn btn-outline-secondary'); echo '</form></div>';
    }
    echo '</div>';
}

function updateAccount(int $uid): void
{
    $name=trim((string)($_POST['name']??'')); $email=strtolower(trim((string)($_POST['email']??'')));
    $phone=trim((string)($_POST['phone']??'')); $new=(string)($_POST['new_password']??'');
    if ($phone!=='' && (!preg_match('/^\+?[0-9 ()-]+$/D',$phone) || !preg_match('/^\d{7,15}$/D',preg_replace('/\D/','',$phone)))) fieldError('phone','Enter a phone number with 7 to 15 digits.');
    if ($name==='' || preg_match_all('/./us',$name)>100) fieldError('name','Enter your full name (up to 100 characters).');
    if (!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>150) fieldError('email','Enter a valid email address.');
    if (strlen($phone)>20) fieldError('phone','Use fewer spaces or separators.');
    if ($new!=='' && (preg_match_all('/./us',$new)<12 || strlen($new)>72)) fieldError('new_password','Use at least 12 characters. If your password is very long, shorten it.');
    $current=row('SELECT password_hash FROM users WHERE user_id=?',[$uid])['password_hash'];
    if (strlen($_POST['password']??'')>72 || !password_verify((string)($_POST['password']??''),$current)) fieldError('password','Current password is incorrect.');
    $stmt=db()->prepare("UPDATE users SET full_name=?,email=?,phone=?,password_hash=? WHERE user_id=? AND BINARY password_hash=? AND status='active'");
    try {
        $stmt->execute([$name,$email,$phone?:null,$new!==''?password_hash($new,PASSWORD_DEFAULT):$current,$uid,$current]);
    } catch (PDOException $ex) {
        if (($ex->errorInfo[1]??0)===1062) fieldError('email','This email is already registered.');
        throw $ex;
    }
    if (!$stmt->rowCount() && !row("SELECT 1 FROM users WHERE user_id=? AND BINARY password_hash=? AND status='active'",[$uid,$current])) {
        throw new DomainException('Your account changed. Sign in again.');
    }
    if ($new!=='') { session_regenerate_id(true); $_SESSION=['uid'=>$uid]; }
}
