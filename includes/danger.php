<?php
function dangerAccount(): array
{
    $u=currentUser();
    if (!$u || $u['role']!=='admin') throw new DomainException('Administrator access required.');
    $account=row("SELECT user_id,password_hash FROM users WHERE user_id=? AND role='admin' AND status='active'",[$u['user_id']]);
    if (!$account) throw new DomainException('Administrator access required.');
    return $account;
}
function dangerVerified(array $account): bool
{
    $v=$_SESSION['danger_verified']??[];
    return ($v['uid']??null)===(int)$account['user_id'] && ($v['until']??0)>time()
        && hash_equals(hash('sha256',$account['password_hash']),$v['fingerprint']??'');
}
function dangerAudit(string $event,int $uid,string $kind='',int $id=0): void
{
    error_log(json_encode(['event'=>'arenaos_danger_'.$event,'admin_id'=>$uid,'kind'=>$kind,'record_id'=>$id,'utc'=>gmdate('c')],JSON_THROW_ON_ERROR));
}
function dangerUnlock(): never
{
    $account=dangerAccount(); $uid=(int)$account['user_id'];
    unset($_SESSION['danger_verified']);
    // Account-scoped, cross-session throttle using a private local file and exclusive lock.
    $dir=sys_get_temp_dir().'/arenaos-danger-'.hash('sha256',__DIR__);
    if (!is_dir($dir) && !@mkdir($dir,0700) && !is_dir($dir)) throw new DomainException('Verification temporarily unavailable.');
    // Windows reports synthetic POSIX mode bits; its temporary directory uses ACLs.
    // Keep the strict owner/mode checks on Unix and require a writable real directory everywhere.
    if (is_link($dir) || !is_dir($dir) || !is_writable($dir)
        || (PHP_OS_FAMILY!=='Windows' && ((fileperms($dir)&0077)!==0
            || (function_exists('posix_geteuid') && fileowner($dir)!==posix_geteuid())))) {
        dangerAudit('rate_directory_unavailable',$uid);
        throw new DomainException('Verification temporarily unavailable.');
    }
    $file=$dir.'/'.$uid.'.rate';
    if (is_link($file)) throw new DomainException('Verification temporarily unavailable.');
    $old=umask(0077); $fp=fopen($file,'c+'); umask($old);
    if (!$fp || !flock($fp,LOCK_EX)) {
        if ($fp) fclose($fp);
        dangerAudit('rate_lock_unavailable',$uid);
        throw new DomainException('Verification temporarily unavailable.');
    }
    try {
        $attempts=json_decode(stream_get_contents($fp),true)?:[];
        $attempts=array_values(array_filter($attempts,static fn($t)=>is_int($t)&&$t>time()-300));
        if (count($attempts)>=5) { dangerAudit('rate_limited',$uid); throw new DomainException('Too many attempts. Try again in five minutes.'); }
        $attempts[]=time();
        rewind($fp); ftruncate($fp,0);
        $encoded=json_encode($attempts,JSON_THROW_ON_ERROR);
        if (fwrite($fp,$encoded)!==strlen($encoded) || !fflush($fp)) {
            dangerAudit('rate_write_failed',$uid);
            throw new DomainException('Verification temporarily unavailable.');
        }
        $password=(string)($_POST['password']??'');
        if (strlen($password)>72 || !password_verify($password,$account['password_hash'])) {
            dangerAudit('verification_failed',$uid); fieldError('password','Current password is incorrect.');
        }
        session_regenerate_id(true);
        $_SESSION['danger_verified']=['uid'=>$uid,'until'=>time()+300,'fingerprint'=>hash('sha256',$account['password_hash'])];
        dangerAudit('verified',$uid);
    } finally { flock($fp,LOCK_UN); fclose($fp); }
    go('admin-danger');
}
function dangerSpec(string $kind): array
{
    if ($kind==='customers') return ['users','user_id','full_name',['Bookings'=>['bookings','user_id'],'Participants'=>['participants','user_id'],'Payments / refunds'=>['payments','user_id'],'Notifications'=>['notifications','user_id']]];
    [$table,$pk]=masterSpec($kind);
    return [$table,$pk,match($kind){'sports'=>'sport_name','formats'=>'format_name','facilities'=>'facility_name'},match($kind){
        'sports'=>['Facilities'=>['facilities','sport_id'],'Game formats'=>['game_formats','sport_id']],
        'formats'=>['Bookings'=>['bookings','format_id']],
        'facilities'=>['Bookings'=>['bookings','facility_id']],
    }];
}
function dangerCounts(string $kind,int $id): array
{
    [,,,$refs]=dangerSpec($kind); $counts=[];
    foreach ($refs as $label=>[$table,$column]) $counts[$label]=(int)row("SELECT COUNT(*) AS n FROM $table WHERE $column=?",[$id])['n'];
    return $counts;
}
function dangerDelete(): never
{
    $account=dangerAccount(); $uid=(int)$account['user_id']; $kind=''; $id=0;
    dangerAudit('delete_attempt',$uid);
    try {
        if (!dangerVerified($account)) throw new DomainException('Verification expired. Enter your password again.');
        $kind=(string)($_POST['kind']??''); $id=positive($_POST['id']??null);
        [$table,$pk]=dangerSpec($kind);
        dangerAudit('delete_target',$uid,$kind,$id);
        if (($_POST['confirmation']??'')!=='DELETE '.$id) throw new DomainException('Enter the exact deletion confirmation.');
        $scope=$kind==='customers'?" AND role='customer'":'';
        db()->beginTransaction();
        $record=row("SELECT status FROM $table WHERE $pk=? $scope FOR UPDATE",[$id]);
        if (!$record || $record['status']!=='inactive' || array_sum(dangerCounts($kind,$id))!==0) throw new DomainException('Record is unavailable, active or has protected dependencies.');
        if (!dangerVerified(dangerAccount())) throw new DomainException('Verification expired.');
        rows("DELETE FROM $table WHERE $pk=? $scope",[$id]);
        db()->commit();
        dangerAudit('delete_success',$uid,$kind,$id);
    } catch (Throwable $ex) {
        if (db()->inTransaction()) db()->rollBack();
        dangerAudit('delete_denied',$uid,in_array($kind,['customers','facilities','sports','formats'],true)?$kind:'invalid',$id);
        if ($ex instanceof PDOException && (int)($ex->errorInfo[1]??0)===1451) throw new DomainException('Protected dependencies prevent deletion.');
        throw $ex;
    }
    flash('Record permanently deleted.'); go('admin-danger',['kind'=>$kind]);
}
function dangerPage(): void
{
    $account=dangerAccount();
    if (!dangerVerified($account)) {
        unset($_SESSION['danger_verified']);
        echo '<section class="panel danger-unlock"><h2>'.icon('lock').' Restricted access</h2><p>Confirm your current password to unlock permanent deletion for five minutes.</p>';
        formOpen('danger-unlock','stack');
        field('Current password','password','password','',true,['autocomplete'=>'current-password']);
        cta('Verify password','btn btn-ink'); echo '</form></section>'; return;
    }
    $tabs=['customers'=>'Customers','facilities'=>'Facilities','sports'=>'Sports','formats'=>'Game Formats'];
    $kind=$_GET['kind']??'customers';
    if (!isset($tabs[$kind])) throw new DomainException('Unknown record type.');
    echo '<section class="panel danger-warning"><h2>Permanent deletion</h2><p>Only inactive records with no protected dependencies can be deleted. This cannot be undone. Verification expires at '.e(date('H:i:s',$_SESSION['danger_verified']['until'])).'.</p>';
    formOpen('danger-lock'); cta('Lock now','btn'); echo '</form></section><nav class="admin-tabs" aria-label="Inactive record types">';
    foreach ($tabs as $key=>$title) echo '<a'.($key===$kind?' aria-current="page"':'').' href="'.e(url('admin-danger',['kind'=>$key])).'">'.e($title).'</a>';
    echo '</nav>';
    [$table,$pk,$name]=dangerSpec($kind);
    $scope=$kind==='customers'?" AND role='customer'":'';
    $records=rows("SELECT $pk,$name FROM $table WHERE status='inactive' $scope ORDER BY $name,$pk");
    $data=[];
    foreach (pagination($records) as $record) {
        $id=(int)$record[$pk]; $counts=dangerCounts($kind,$id); $eligible=array_sum($counts)===0;
        $details=[]; foreach ($counts as $label=>$count) $details[]=e($label).': '.e($count);
        $action='<span class="muted">Protected</span>';
        if ($eligible) {
            $dialog='danger-delete-'.$id;
            $action='<button type="button" class="btn btn-outline-danger" data-dialog="'.e($dialog).'">Delete permanently</button><dialog class="chart-values-dialog" id="'.e($dialog).'" aria-labelledby="'.e($dialog.'-title').'"><div class="chart-values-heading"><h2 id="'.e($dialog.'-title').'">Confirm permanent deletion</h2><form method="dialog"><button class="btn" aria-label="Close">'.icon('x').'</button></form></div><div class="chart-values-body"><p>Delete '.e($record[$name]).' (#'.e($id).')? This cannot be undone.</p><form method="post" class="stack"><input type="hidden" name="csrf" value="'.e(token()).'"><input type="hidden" name="action" value="danger-delete"><input type="hidden" name="kind" value="'.e($kind).'"><input type="hidden" name="id" value="'.e($id).'"><label>Type DELETE '.e($id).'<input name="confirmation" required autocomplete="off"></label><button class="btn btn-danger" type="submit">Permanently delete</button></form></div></dialog>';
        }
        $data[]=[e($id),e($record[$name]),implode('<br>',$details),$eligible?'Eligible':'Protected',$action];
    }
    table(['ID','Record','Dependencies','Eligibility','Actions'],$data);
}
