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
function dangerEligibility(string $kind,array $counts): string
{
    $total=array_sum($counts);
    if ($total===0) return 'eligible';
    if ($kind==='customers' && $total===($counts['Notifications']??0)) return 'resolvable';
    return 'protected';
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
        $resolve=($_POST['resolve']??'')==='1';
        if (($_POST['confirmation']??'')!==($resolve?'RESOLVE ':'DELETE ').$id) throw new DomainException('Enter the exact deletion confirmation.');
        $scope=$kind==='customers'?" AND role='customer'":'';
        db()->beginTransaction();
        $record=row("SELECT status FROM $table WHERE $pk=? $scope FOR UPDATE",[$id]);
        if (!$record || $record['status']!=='inactive') throw new DomainException('Record is unavailable or active.');
        $counts=dangerCounts($kind,$id);
        $state=dangerEligibility($kind,$counts);
        if ($state!==($resolve?'resolvable':'eligible')) throw new DomainException('Eligibility changed or protected dependencies exist. Refresh and review the record.');
        if ($resolve) {
            $expected=positive($_POST['notification_count']??null);
            if ($expected!==$counts['Notifications']) throw new DomainException('Notification count changed. Review the record again.');
            rows('DELETE FROM notifications WHERE user_id=?',[$id]);
        }
        if (array_sum(dangerCounts($kind,$id))!==0) throw new DomainException('Protected dependencies prevent deletion.');
        if (!dangerVerified(dangerAccount())) throw new DomainException('Verification expired.');
        rows("DELETE FROM $table WHERE $pk=? $scope",[$id]);
        db()->commit();
        dangerAudit($resolve?'cleanup_delete_success':'delete_success',$uid,$kind,$id);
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
    $remaining=max(0,$_SESSION['danger_verified']['until']-time());
    echo '<div class="danger-workspace"><section class="panel danger-security" aria-label="Security status"><div class="danger-security-status">'.icon('shield-check').'<strong>Verified access</strong></div><div class="danger-expiry">'.icon('clock').'<span>Expires in <strong data-danger-countdown="'.e($remaining).'">'.e(sprintf('%02d:%02d',intdiv($remaining,60),$remaining%60)).'</strong></span></div>';
    formOpen('danger-lock'); echo '<button class="btn btn-outline-danger" type="submit">'.icon('lock').' Lock now</button></form></section>';
    echo '<div class="danger-notice">'.icon('triangle-alert').'<span><strong>Permanent deletion is irreversible.</strong> Only inactive records without protected dependencies are eligible.</span></div>';
    echo '<nav class="admin-tabs danger-tabs" aria-label="Inactive record types">';
    foreach ($tabs as $key=>$title) echo '<a'.($key===$kind?' aria-current="page"':'').' href="'.e(url('admin-danger',['kind'=>$key])).'">'.e($title).'</a>';
    echo '</nav>';
    [$table,$pk,$name]=dangerSpec($kind);
    $scope=$kind==='customers'?" AND role='customer'":'';
    $q=trim($_GET['q']??''); $eligibility=$_GET['eligibility']??'';
    $order=$_GET['order']??'name'; $direction=$_GET['direction']??'asc';
    if (!in_array($eligibility,['','eligible','resolvable','protected'],true) || !in_array($order,['id','name','dependencies','eligibility'],true) || !in_array($direction,['asc','desc'],true)) throw new DomainException('Invalid filter or sort.');
    echo '<form method="get" action="'.e(url('admin-danger')).'" class="panel danger-filters">';
    hidden('kind',$kind); hidden('order',$order); hidden('direction',$direction);
    field('Search records','q','search',$q,false,['placeholder'=>'Name or record ID']);
    selectField('Eligibility','eligibility',[''=>'All records','eligible'=>'Eligible','resolvable'=>'Resolvable','protected'=>'Protected'],$eligibility);
    echo '<div class="danger-filter-actions"><a class="btn" href="'.e(url('admin-danger',['kind'=>$kind])).'">Reset</a><button class="btn btn-ink" type="submit">'.icon('search').' Apply</button></div></form>';
    $records=rows("SELECT $pk,$name FROM $table WHERE status='inactive' $scope ORDER BY $name,$pk");
    $filtered=[]; $summary=['eligible'=>0,'resolvable'=>0,'protected'=>0];
    foreach ($records as $record) {
        $id=(int)$record[$pk];
        $counts=dangerCounts($kind,$id); $total=array_sum($counts); $state=dangerEligibility($kind,$counts);
        $summary[$state]++;
        if ($q!=='' && stripos($record[$name],$q)===false && stripos((string)$id,ltrim($q,'#'))===false) continue;
        if ($eligibility!=='' && $eligibility!==$state) continue;
        $filtered[]=['id'=>$id,'name'=>$record[$name],'dependencies'=>$total,'eligibility'=>$state,'counts'=>$counts];
    }
    echo '<section class="danger-eligibility-summary" aria-label="Deletion eligibility for this record type">';
    foreach (['Inactive'=>array_sum($summary),'Eligible'=>$summary['eligible'],'Resolvable'=>$summary['resolvable'],'Protected'=>$summary['protected']] as $label=>$count) echo '<div><span>'.e($label).'</span><strong>'.e($count).'</strong></div>';
    echo '</section><div class="danger-policy"><button type="button" class="danger-policy-button" data-dialog="danger-policy-dialog" aria-haspopup="dialog">'.icon('info').' How deletion eligibility works</button></div>';
    echo '<dialog class="chart-values-dialog danger-eligibility-dialog" id="danger-policy-dialog" aria-labelledby="danger-policy-title"><div class="chart-values-heading"><h2 id="danger-policy-title">'.icon('shield-check').' Deletion eligibility requirements</h2><form method="dialog"><button class="btn" aria-label="Close">'.icon('x').'</button></form></div><div class="chart-values-body"><p>Every permanent deletion must satisfy the following requirements.</p><ul class="danger-requirements">';
    foreach (['The record must be inactive.','Administrator password verification must be valid.','No protected dependencies may exist.','Removable customer notifications require explicit cleanup approval.','The administrator must enter the exact deletion confirmation.','All dependencies must pass the final server-side check.'] as $requirement) echo '<li>'.icon('check-circle').'<div>'.e($requirement).'</div></li>';
    echo '</ul><h3>Eligibility statuses</h3><dl class="danger-policy-states"><dt><span class="danger-status is-eligible">Eligible</span></dt><dd>No dependencies; permanent deletion is available.</dd><dt><span class="danger-status is-resolvable">Resolvable</span></dt><dd>Customer notifications only; review and approve cleanup before deletion.</dd><dt><span class="danger-status is-protected">Protected</span></dt><dd>Essential or historical references prevent deletion. Keep the record inactive.</dd></dl><p class="muted">Retention periods are not currently enforced. Permanent deletion cannot be undone.</p><form method="dialog"><button class="btn btn-ink" type="submit">Close</button></form></div></dialog>';
    usort($filtered,static function($a,$b) use($order,$direction) {
        $cmp=in_array($order,['id','dependencies'],true)?($a[$order]<=>$b[$order]):strnatcasecmp($a[$order],$b[$order]);
        return ($direction==='desc'?-$cmp:$cmp) ?: ($a['id']<=>$b['id']);
    });
    $_GET['order']=$order; $_GET['direction']=$direction;
    $data=[];
    foreach (pagination($filtered) as $record) {
        $id=$record['id']; $eligible=$record['eligibility']==='eligible'; $resolve=$record['eligibility']==='resolvable'; $verb=$resolve?'RESOLVE':'DELETE';
        $details='';
        foreach ($record['counts'] as $label=>$count) $details.='<div><dt>'.e($label).'</dt><dd>'.e($count).'</dd></div>';
        $dependencies='<details class="danger-dependencies"><summary>'.e($record['dependencies']).' '.($record['dependencies']===1?'reference':'references').'</summary><dl>'.$details.'</dl></details>';
        $eligibilityDialog='danger-eligibility-'.$id;
        $status='<button type="button" class="danger-status danger-status-button is-'.e($record['eligibility']).'" data-dialog="'.e($eligibilityDialog).'" aria-haspopup="dialog" aria-label="'.e(ucfirst($record['eligibility']).': view deletion requirements for '.$record['name']).'">'.icon($eligible?'check-circle':($resolve?'alert-circle':'shield')).' '.e(ucfirst($record['eligibility'])).' '.icon('info').'</button>';
        $requirements=[['Record is inactive',true,'Inactive records only'],['Administrator verification is valid',true,'Rechecked when deleting']];
        foreach ($record['counts'] as $label=>$count) {
            $removable=$kind==='customers' && $label==='Notifications';
            $requirements[]=['No '.$label.' references',$count===0,$count.' references'.($count>0 && $removable?' — removable through Resolve':'')];
        }
        $status.='<dialog class="chart-values-dialog danger-eligibility-dialog" id="'.e($eligibilityDialog).'" aria-labelledby="'.e($eligibilityDialog.'-title').'"><div class="chart-values-heading"><h2 id="'.e($eligibilityDialog.'-title').'">'.icon('shield-check').' Deletion requirements</h2><form method="dialog"><button class="btn" aria-label="Close">'.icon('x').'</button></form></div><div class="chart-values-body"><p><strong>'.e($record['name']).'</strong> · #'.e($id).'</p><p>'.e($eligible?'All current deletion requirements are satisfied.':($resolve?'Notification cleanup is required before deletion.':'Essential dependencies prevent permanent deletion.')).'</p><ul class="danger-requirements">';
        foreach ($requirements as [$label,$passed,$reason]) {
            $status.='<li class="'.($passed?'requirement-met':'requirement-unmet').'">'.icon($passed?'check-circle':'alert-circle').'<div><strong>'.e($label).'</strong><small>'.($passed?'Met: ':'Not met: ').e($reason).'</small></div></li>';
        }
        $status.='</ul><p class="muted">Deletion also requires explicit confirmation and a final server-side dependency check. Retention periods are not currently enforced by this system.</p><form method="dialog"><button class="btn btn-ink" type="submit">Close</button></form></div></dialog>';
        $action='<span class="danger-restricted" title="Protected dependencies prevent deletion" aria-label="Deletion restricted: protected dependencies">'.icon('lock').'<span class="visually-hidden">Deletion restricted</span></span>';
        if ($eligible || $resolve) {
            $dialog='danger-delete-'.$id;
            $action='<button type="button" class="btn btn-outline-danger danger-delete-btn" data-dialog="'.e($dialog).'" aria-label="Permanently delete '.e($record['name']).'">'.icon($resolve?'wrench':'trash-2').' '.($resolve?'Resolve':'Delete').'</button><dialog class="chart-values-dialog danger-confirm" id="'.e($dialog).'" aria-labelledby="'.e($dialog.'-title').'"><div class="chart-values-heading"><h2 id="'.e($dialog.'-title').'">'.icon('triangle-alert').' Confirm deletion</h2><form method="dialog"><button class="btn" aria-label="Close">'.icon('x').'</button></form></div><div class="chart-values-body"><p><strong>'.e($record['name']).'</strong><br>Record #'.e($id).' · Inactive · '.($resolve?e($record['counts']['Notifications']).' notifications will be removed':'No protected dependencies').'</p><p>This record will be permanently removed. This cannot be undone. Dependencies will be checked again before deletion.</p><form method="post" class="stack"><input type="hidden" name="csrf" value="'.e(token()).'"><input type="hidden" name="action" value="danger-delete">'.($resolve?'<input type="hidden" name="resolve" value="1"><input type="hidden" name="notification_count" value="'.e($record['counts']['Notifications']).'">':'').'<input type="hidden" name="kind" value="'.e($kind).'"><input type="hidden" name="id" value="'.e($id).'"><label class="field"><span>Type <strong>'.e($verb).' '.e($id).'</strong> to confirm</span><input class="form-control" name="confirmation" required autocomplete="off" pattern="'.e($verb).' '.e($id).'" spellcheck="false"></label><button class="btn btn-danger" type="submit">'.icon('trash-2').' '.($resolve?'Clean up and delete':'Permanently delete').'</button></form><form method="dialog"><button class="btn" type="submit">Cancel</button></form></div></dialog>';
        }
        $data[]=[e($id),'<strong>'.e($record['name']).'</strong>',$dependencies,$status,$action];
    }
    echo '<div class="danger-records">';
    table(['ID','Record','Dependencies','Eligibility','Actions'],$data,['id','name','dependencies','eligibility']);
    echo '</div></div>';
}
