<?php
function linkTo(string $page, string $label, string $class = '', array $args = []): void
{
    global $user;
    if (($user['role']??'')==='admin' && in_array($page,['book','join'],true)) {
        if ($page==='join') {
            $page='admin-bookings'; $args=['id'=>$args['id']]; $label='Inspect game';
        } elseif (isset($args['facility'])) {
            $page='admin-facilities'; $args=['id'=>$args['facility'],'view'=>1]; $label='Court details';
        } else {
            $page='admin'; $args=[]; $label='Overview';
        }
    }
    $current=$page===($_GET['page']??'') && !$args?' aria-current="page"':'';
    echo '<a'.$current.' class="'.e($class).'" href="'.e(url($page, $args)).'">'.e($label).'</a>';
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
function field(string $label, string $name, string $type = 'text', mixed $value = '', bool $required = true,array $attributes=[]): void
{
    if ($type==='number') $attributes+=['min'=>$name==='budget'?'0.01':1,'step'=>$name==='budget'?'0.01':1];
    if (in_array($name,['peak_rate','off_peak_rate'],true)) $attributes+=['inputmode'=>'decimal','pattern'=>'[0-9]{1,8}([.][0-9]{1,2})?'];
    $limits=['name'=>100,'email'=>150,'phone'=>20,'sport_name'=>80,'format_name'=>80,'facility_name'=>100];
    if (isset($limits[$name])) $attributes+=['maxlength'=>$limits[$name]];
    if ($type==='password') $attributes+=['autocomplete'=>$name==='password'?'current-password':'new-password'];
    $extra='';
    foreach ($attributes as $key=>$attr) $extra.=' '.e($key).'="'.e($attr).'"';
    $issue=$GLOBALS['fieldErrors'][$name]??null;
    if ($issue) $extra.=' aria-invalid="true" aria-describedby="error-'.e($name).'"';
    echo '<label class="field"><span>'.e($label).($required?'<span class="required" aria-hidden="true"> *</span>':'').'</span><input'.$extra.' class="form-control" name="'.e($name).'" type="'.e($type).'" value="'.e($value).'"'.($required ? ' required' : '').'>';
    if ($issue) echo '<small id="error-'.e($name).'" class="field-error">'.e($issue).'</small>';
    echo '</label>';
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
function adminFilterHeading(string $title, string $context=''): void
{
    echo '<div class="overview-filter-heading admin-filter-heading"><div class="overview-filter-title">'.icon('calendar').'<strong>'.e($title).'</strong></div>';
    if ($context!=='') echo '<p class="overview-filter-range">'.e($context).'</p>';
    echo '</div>';
}
function adminFilterActions(string $page, array $resetArgs = [], string $submitLabel = 'Apply'): void
{
    echo '<div class="admin-filter-actions"><a class="btn admin-filter-reset" href="'.e(url($page,$resetArgs)).'">'.icon('rotate-ccw').' Reset</a><button type="submit" class="btn btn-ink admin-filter-apply">'.icon('check').' '.e($submitLabel).'</button></div>';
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
function table(array $titles, array $data, array $sortKeys=[]): void
{
    if (!$data) { emptyState('No records match this view.'); return; }
    echo '<div class="table-responsive panel" tabindex="0" role="region" aria-label="'.e(implode(', ',$titles)).'"><table class="table align-middle"><thead><tr>';
    foreach ($titles as $index=>$title) {
        $key=$sortKeys[$index]??null;
        if ($key===null) {
            echo '<th scope="col">'.e($title).'</th>';
            continue;
        }
        $report=($_GET['page']??'')==='admin-reports';
        $order=$report?'column':'order';
        $direction=$report?'sort':'direction';
        $active=(string)($_GET[$order]??'')===(string)$key && in_array($_GET[$direction]??'',['asc','desc'],true);
        $desc=$active && $_GET[$direction]==='desc';
        $args=$_GET;
        unset($args['page'],$args['p'],$args['export']);
        $args[$order]=$key;
        $args[$direction]=$active && !$desc?'desc':'asc';
        echo '<th scope="col"'.($active?' aria-sort="'.($desc?'descending':'ascending').'"':'').'><a class="column-sort" href="'.e(url($_GET['page'],$args)).'">'.e($title).icon($active?($desc?'arrow-down':'arrow-up'):'arrow-up-down').'</a></th>';
    }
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
    <link rel="icon" href="<?=e(asset('images/mark.svg'))?>" type="image/svg+xml">
    <link rel="stylesheet" href="<?=e(asset('vendor/bootstrap.min.css'))?>"><link rel="stylesheet" href="<?=e(versionedAsset($admin?'css/arena.css':'css/customer.css'))?>">
    <script defer src="<?=e(asset('vendor/bootstrap.bundle.min.js'))?>"></script><script defer src="<?=e(asset('vendor/lucide.min.js'))?>"></script><?php if ($admin): ?><script defer src="<?=e(asset('vendor/chart.umd.min.js'))?>"></script><?php endif; ?><script defer src="<?=e(versionedAsset('js/arena.js'))?>"></script></head><body<?= $admin ? ' class="admin-page"' : '' ?>>
    <a href="#content" class="skip-link">Skip to content</a>
    <header class="top"><nav class="container navbar navbar-expand-lg" aria-label="Main navigation"><?php brand($admin ? 'admin' : ''); ?>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#site-menu" aria-expanded="false" aria-controls="site-menu" aria-label="Toggle navigation"><?=icon('menu')?><?= $admin?'':' Menu' ?></button>
    <div id="site-menu" class="collapse navbar-collapse"><div class="nav-links"><?php
    if ($admin) echo '<span>Administration</span>';
    elseif (($user['role']??'')==='admin') { linkTo('admin','Overview'); linkTo('community','Community'); linkTo('help','Help'); }
    else {
        $currentPage=(string)($_GET['page']??'');
        foreach ([
            ''=>['Home',['']],
            'play'=>['Play',['play','book','facility']],
            'community'=>['Community',['community','join']],
            'about'=>['About Us',['about']],
            'help'=>['Help',['help','policies']],
        ] as $destination=>[$name,$routes]) {
            $selected=in_array($currentPage,$routes,true);
            echo '<a'.($selected?' aria-current="'.($currentPage===$destination?'page':'location').'"':'').' href="'.e(url($destination)).'">'.e($name).'</a>';
        }
        if ($user) linkTo('my-bookings','My Bookings');
    }
    echo '</div><div class="nav-actions">';
    if ($user) {
        if ($user['role']==='customer') echo '<a class="notification-link" aria-label="Notifications" data-notifications="'.e(url().'api/notifications.php').'" href="'.e(url('notifications')).'">'.icon('bell').'Notifications <span data-unread></span><span class="visually-hidden" role="status" data-unread-label></span></a>';
        echo '<div class="dropdown"><button class="btn btn-line-light dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false" aria-label="'.e('Account menu for '.$user['full_name']).'">'.icon('circle-user-round').' <span class="account-display-name">'.e($user['full_name']).'</span>'.'</button><div class="dropdown-menu dropdown-menu-end"><strong class="dropdown-header">'.e($user['full_name']).'</strong>';
        if ($user['role']==='admin') echo '<a class="dropdown-item" href="'.e(url('admin',['account'=>1])).'">'.icon('settings').' Account Settings</a>';
        $options=$user['role']==='admin'?['admin'=>['layout-dashboard','Overview']]:['profile'=>['settings','My account'],'my-bookings'=>['calendar','My Bookings'],'payments'=>['receipt','Payments & Receipts']];
        foreach ($options as $key=>[$symbol,$label]) echo '<a class="dropdown-item" href="'.e(url($key)).'" title="'.e($label).'" aria-label="'.e($label).'">'.icon($symbol).' <span>'.e($label).'</span></a>';
        echo '<form method="post" action="'.e(url('logout')).'">'; hidden('csrf',token()); echo '<button class="dropdown-item">'.icon('log-out').' Sign out</button></form></div></div>';
    } else { linkTo('login','Log in','btn btn-line-light'); linkTo('register','Register','btn btn-lime'); }
    echo '</div></div></nav></header>';
    if (!$admin) {
        echo '<main id="content" class="container" tabindex="-1"><p class="notice" id="connection" role="status" hidden></p>';
        return;
    }
    echo '<div class="container portal"><aside id="admin-navigation" class="side"><nav class="admin-nav" aria-label="Administrator navigation"><div class="admin-nav-title"><span class="admin-workspace-label" aria-hidden="true">Workspace</span><button type="button" hidden class="shell-toggle shell-toggle-close" aria-controls="admin-navigation" aria-expanded="true" aria-label="Collapse navigation" title="Collapse navigation">'.icon('panel-left-close').icon('panel-left-open').'</button></div>';
    $items=['admin'=>['layout-dashboard','Overview'],'admin-bookings'=>['calendar','Bookings'],'admin-facilities'=>['map-pin','Facilities'],'admin-customers'=>['users','Customers'],'admin-payments'=>['wallet','Payments'],'admin-reports'=>['chart-column','Reports']];
    $page=$_GET['page']??'admin';
    $section=in_array($page,['admin-sports','admin-formats'],true)?'admin-facilities':$page;
    foreach ($items as $key=>[$symbol,$label]) {
        $selected=$section===$key && !($page==='admin' && isset($_GET['account']));
        echo '<a'.($selected && $page===$key?' aria-current="page"':($selected?' aria-current="location"':'')).' class="'.($selected?'selected':'').'" href="'.e(url($key)).'" title="'.e($label).'" aria-label="'.e($label).'">'.icon($symbol).' <span class="admin-nav-label">'.e($label).'</span></a>';
    }
    echo '<a class="danger-nav'.($page==='admin-danger'?' selected':'').'"'.($page==='admin-danger'?' aria-current="page"':'').' href="'.e(url('admin-danger')).'" title="Danger Zone" aria-label="Danger Zone">'.icon('lock').' <span class="admin-nav-label">Danger Zone</span></a>';
    $current=isset($_GET['account']) && $page==='admin'?'Account settings':($items[$page][1]??($page==='admin-danger'?'Danger Zone':($page==='admin-formats'?'Game Formats':label(substr($page,6)))));
    echo '</nav></aside><main id="content" tabindex="-1"><nav class="workspace-path" aria-label="Breadcrumb"><a href="'.e(url('admin')).'">Workspace</a>'.icon('chevron-right').'<span aria-current="page">'.e($current).'</span></nav>';
}
function layoutEnd(bool $portal): void
{
    ?></main><?= $portal ? '</div>' : '' ?><?php if (!$portal): ?>
    <footer class="footer" aria-label="Site footer">
        <div class="container footer-inner footer-grid">
            <div class="footer-intro"><?php brand(); ?><p>Book smarter. Play together.</p><p>Book a court for your group or join a community game.</p></div>
            <nav class="footer-column" aria-label="Explore ArenaOS"><h2>Explore</h2><?php linkTo('play','Play'); linkTo('community','Community'); ?></nav>
            <nav class="footer-column" aria-label="Support and information"><h2>Information</h2><?php linkTo('help','Help Centre'); linkTo('about','About ArenaOS'); linkTo('policies','Booking Policies'); ?></nav>
            <nav class="footer-column" aria-label="Your account"><h2>Account</h2><?php
                if (isset($_SESSION['uid'])) { linkTo('my-bookings','My Bookings'); linkTo('profile','My Account'); }
                else { linkTo('login','Sign in'); linkTo('register','Create an account'); }
            ?></nav>
        </div>
        <div class="container footer-bottom"><span>© <?=e(date('Y'))?> ArenaOS</span><span>Times shown in Malaysia time (MYT) · Prices in RM</span></div>
    </footer><?php endif; ?></body></html><?php
}

