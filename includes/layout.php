<?php
function linkTo(string $page, string $label, string $class = '', array $args = []): void
{
    echo '<a class="'.e($class).'" href="'.e(url($page, $args)).'">'.e($label).'</a>';
}
function icon(string $name): string
{
    return '<i data-lucide="'.e($name).'" aria-hidden="true"></i>';
}
function formOpen(string $action, string $class = ''): void
{
    echo '<form method="post" class="'.e($class).'"><input type="hidden" name="csrf" value="'.e(token()).'"><input type="hidden" name="action" value="'.e($action).'">';
}
function hidden(string $name, mixed $value): void
{
    echo '<input type="hidden" name="'.e($name).'" value="'.e($value).'">';
}
function field(string $label, string $name, string $type = 'text', mixed $value = '', bool $required = true): void
{
    echo '<label class="field"><span>'.e($label).'</span><input class="form-control" name="'.e($name).'" type="'.e($type).'" value="'.e($value).'"'.($required ? ' required' : '').'></label>';
}
function selectField(string $label, string $name, array $options, mixed $selected = ''): void
{
    echo '<label class="field"><span>'.e($label).'</span><select class="form-select" name="'.e($name).'">';
    foreach ($options as $value=>$description) {
        echo '<option value="'.e($value).'"'.((string)$value === (string)$selected ? ' selected' : '').'>'.e($description).'</option>';
    }
    echo '</select></label>';
}
function cta(string $label, string $class = 'btn btn-lime'): void
{
    echo '<button class="'.e($class).'" type="submit">'.e($label).'</button>';
}
function heading(string $tag, string $title, string $description = ''): void
{
    echo '<header class="page-heading"><p class="eyebrow">'.e($tag).'</p><h1>'.e($title).'</h1>';
    if ($description) echo '<p class="muted">'.e($description).'</p>';
    echo '</header>';
}
function emptyState(string $message): void
{
    echo '<div class="empty">'.icon('calendar-days').'<p>'.e($message).'</p></div>';
}
function badge(string $status): string
{
    return '<span class="status status-'.e($status).'">'.e(label($status)).'</span>';
}
function table(array $titles, array $data): void
{
    if (!$data) { emptyState('No records match this view.'); return; }
    echo '<div class="table-responsive panel"><table class="table align-middle"><thead><tr>';
    foreach ($titles as $title) echo '<th scope="col">'.e($title).'</th>';
    echo '</tr></thead><tbody>';
    foreach ($data as $values) {
        echo '<tr>';
        foreach (array_values($values) as $i=>$value) echo '<td data-label="'.e($titles[$i]).'">'.$value.'</td>';
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}
function brand(string $page = ''): void
{
    echo '<a class="brand" href="'.e(url($page)).'"><span class="brand-mark" aria-hidden="true"></span>Arena<span>OS</span></a>';
}
function layoutStart(string $title, ?array $user, bool $admin = false): void
{
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=e($title)?> · ArenaOS</title>
    <link rel="stylesheet" href="<?=e(asset('vendor/bootstrap.min.css'))?>"><link rel="stylesheet" href="<?=e(asset('css/arena.css'))?>">
    <script defer src="<?=e(asset('vendor/bootstrap.bundle.min.js'))?>"></script><script defer src="<?=e(asset('vendor/lucide.min.js'))?>"></script><script defer src="<?=e(asset('vendor/chart.umd.min.js'))?>"></script><script defer src="<?=e(asset('js/arena.js'))?>"></script></head><body>
    <a href="#content" class="skip-link">Skip to content</a>
    <header class="top"><nav class="container navbar navbar-expand-md" aria-label="Main navigation"><?php brand($admin ? 'admin' : ''); ?>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#site-menu" aria-label="Toggle navigation"><?=icon('menu')?></button>
    <div id="site-menu" class="collapse navbar-collapse"><div class="nav-links"><?php
    if ($admin) echo '<span>Administrator workspace</span>';
    else { linkTo('','Home'); linkTo('book','Book a Court'); linkTo('community','Find a Game'); linkTo('my-bookings','My Bookings'); }
    echo '</div><div class="nav-actions">';
    if ($user) {
        if ($user['role']==='customer') echo '<a class="notification-link" aria-label="Notifications" data-notifications="'.e(url().'api/notifications.php').'" href="'.e(url('notifications')).'">'.icon('bell').'<span data-unread></span></a>';
        echo '<div class="dropdown"><button class="btn btn-line-light dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Account menu">'.icon('circle-user-round').'</button><div class="dropdown-menu dropdown-menu-end"><strong class="dropdown-header">'.e($user['full_name']).'</strong>';
        if ($user['role']==='admin') echo '<a class="dropdown-item" href="'.e(url('admin',['account'=>1])).'">'.icon('settings').' Account Settings</a>';
        $options=$user['role']==='admin'?['admin'=>['layout-dashboard','Dashboard']]:['profile'=>['settings','Settings'],'my-bookings'=>['calendar','My Bookings'],'payments'=>['receipt','Payments & Receipts']];
        foreach ($options as $key=>[$symbol,$label]) echo '<a class="dropdown-item" href="'.e(url($key)).'">'.icon($symbol).' '.e($label).'</a>';
        echo '<form method="post" action="'.e(url('logout')).'">'; hidden('csrf',token()); echo '<button class="dropdown-item">'.icon('log-out').' Sign out</button></form></div></div>';
    } else { linkTo('login','Sign in','btn btn-line-light'); linkTo('register','Register','btn btn-lime'); }
    echo '</div></div></nav></header>';
    if (!$admin) {
        echo '<main id="content"'.($user && str_starts_with(PAGE_FILES[is_string($_GET['page']??null)?$_GET['page']:'']??'', 'customer/')?' class="container content"':'').'>';
        return;
    }
    echo '<div class="container portal"><aside class="side" aria-label="Administrator navigation">';
    $groups=['Workspace'=>['admin'=>['layout-dashboard','Dashboard']], 'Management'=>['admin-facilities'=>['map-pin','Facilities'],'admin-sports'=>['activity','Sports'],'admin-formats'=>['users','Game Formats'],'admin-customers'=>['contact','Customers']], 'Operations'=>['admin-bookings'=>['calendar','Bookings'],'admin-payments'=>['wallet','Payments']], 'Analytics'=>['admin-reports'=>['chart-column','Reports']]];
    foreach ($groups as $group=>$items) {
        echo '<small>'.e($group).'</small>';
        foreach ($items as $key=>[$symbol,$label]) echo '<a class="'.(($_GET['page']??'')===$key?'selected':'').'" href="'.e(url($key)).'">'.icon($symbol).' '.e($label).'</a>';
    }
    echo '</aside><main id="content">';
}
function layoutEnd(bool $portal): void
{
    ?></main><?= $portal ? '</div>' : '' ?><footer class="footer"><div class="container footer-inner"><?php brand(); ?><span>Book smarter. Play together.</span><div><?php linkTo('facilities','Facilities'); linkTo('community','Community'); ?></div></div></footer></body></html><?php
}
