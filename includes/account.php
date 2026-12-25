<?php
require_once __DIR__.'/password-policy.php';
function accountSettings(array $user): void
{
    $minimum=passwordMinimum($user['role']);
    heading('MY ACCOUNT','Account settings','Manage your personal information and account security.');
    echo '<div class="account-settings account-compact"><section class="panel account-summary"><div class="account-avatar">'.icon('user-round').'</div><div><h2>'.e($user['full_name']).'</h2><p>'.e($user['email']).'</p><span class="account-role">'.e($user['role']==='admin'?'Administrator':'Customer').'</span></div></section>';
    $profilePost=($_POST['action']??'')==='profile' && ($_POST['section']??'')==='personal';
    echo '<section class="panel account-edit"><h2>'.icon('user-round').' Personal information</h2><p class="muted">Update your name and phone number.</p>';
    formOpen('profile','account-form stack'); hidden('section','personal');
    field('Full name','name','text',$profilePost?($_POST['name']??''):$user['full_name'],true,['autocomplete'=>'name']);
    field('Phone (optional)','phone','tel',$profilePost?($_POST['phone']??''):$user['phone'],false,['autocomplete'=>'tel']);
    echo '<div class="account-save">'; cta('Save personal information','btn btn-lime'); echo '</div></form></section>';
    echo '<section class="panel account-edit"><h2>'.icon('shield-check').' Password &amp; security</h2><p class="muted">Verify your current password before changing your email or password.</p>';
    formOpen('profile','account-form stack'); hidden('section','email');
    field('Email address','email','email',($_POST['section']??'')==='email'?($_POST['email']??''):$user['email'],true,['autocomplete'=>'email']);
    field('Current password','email_password','password','',true,['autocomplete'=>'current-password']);
    echo '<div class="account-save">'; cta('Update email','btn btn-lime'); echo '</div></form>';
    echo '<div class="account-password-heading"><h3>Change password</h3><p class="muted">Use at least '.e($minimum).' characters and choose a unique password.</p></div>';
    formOpen('profile','account-form stack'); hidden('section','password');
    field('Current password','password','password','',true,['autocomplete'=>'current-password']);
    field('New password','new_password','password','',true,['minlength'=>$minimum,'autocomplete'=>'new-password']);
    field('Confirm new password','confirm_password','password','',true,['autocomplete'=>'new-password']);
    echo '<div class="account-save">'; cta('Change password','btn btn-lime'); echo '</div></form></section>';
    echo '</div>';
}

function updateAccount(int $uid): void
{
    $section=$_POST['section']??'';
    $account=row("SELECT email,password_hash,role FROM users WHERE user_id=? AND status='active'",[$uid]);
    if (!$account) throw new DomainException('Your account changed. Sign in again.');
    $current=$account['password_hash'];
    if ($section==='personal') {
        $name=trim((string)($_POST['name']??'')); $phone=trim((string)($_POST['phone']??''));
        if ($name==='' || preg_match_all('/./us',$name)>100) fieldError('name','Enter your full name (up to 100 characters).');
        if ($phone!=='' && (!preg_match('/^\\+?[0-9 ()-]+$/D',$phone) || !preg_match('/^\\d{7,15}$/D',preg_replace('/\\D/','',$phone)))) fieldError('phone','Enter a phone number with 7 to 15 digits.');
        if (strlen($phone)>20) fieldError('phone','Use fewer spaces or separators.');
        $stmt=db()->prepare("UPDATE users SET full_name=?,phone=? WHERE user_id=? AND status='active'");
        $stmt->execute([$name,$phone?:null,$uid]); return;
    }
    if (!in_array($section,['email','password'],true)) throw new DomainException('Choose a valid account action.');
    $field=$section==='email'?'email_password':'password';
    $password=(string)($_POST[$field]??'');
    if (($_SESSION['account_retry']??0)>time()) throw new DomainException('Please wait a few seconds, then try again.');
    if (strlen($password)>72 || !password_verify($password,$current)) {
        $_SESSION['account_retry']=time()+3;
        fieldError($field,'Current password is incorrect.');
    }
    if ($section==='email') {
        $email=strtolower(trim((string)($_POST['email']??'')));
        if (!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>150) fieldError('email','Enter a valid email address.');
        $stmt=db()->prepare("UPDATE users SET email=? WHERE user_id=? AND BINARY password_hash=? AND status='active'");
        try { $stmt->execute([$email,$uid,$current]); }
        catch (PDOException $ex) { if (($ex->errorInfo[1]??0)===1062) fieldError('email','This email is already registered.'); throw $ex; }
    } else {
        $new=(string)($_POST['new_password']??'');
        if ($error=passwordPolicyError($new,$account['role'])) fieldError('new_password',$error);
        if ($new!==($_POST['confirm_password']??'')) fieldError('confirm_password','Passwords must match.');
        $stmt=db()->prepare("UPDATE users SET password_hash=? WHERE user_id=? AND BINARY password_hash=? AND status='active'");
        $stmt->execute([password_hash($new,PASSWORD_DEFAULT),$uid,$current]);
    }
    if (!$stmt->rowCount() && ($section==='password' || !row("SELECT 1 FROM users WHERE user_id=? AND BINARY password_hash=? AND status='active'",[$uid,$current]))) throw new DomainException('Your account changed. Sign in again.');
    session_regenerate_id(true); $_SESSION=['uid'=>$uid];
}
