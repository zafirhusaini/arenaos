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
        foreach ($values as $value) echo '<td>'.$value.'</td>';
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}
function brand(): void
{
    echo '<a class="brand" href="'.e(url()).'"><span class="brand-mark" aria-hidden="true"></span>Arena<span>OS</span></a>';
}
function layoutStart(string $title, ?array $user, bool $admin = false): void
{
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=e($title)?> · ArenaOS</title>
    <link rel="stylesheet" href="<?=e(asset('vendor/bootstrap.min.css'))?>"><link rel="stylesheet" href="<?=e(asset('css/arena.css'))?>">
    <script defer src="<?=e(asset('vendor/bootstrap.bundle.min.js'))?>"></script><script defer src="<?=e(asset('vendor/lucide.min.js'))?>"></script><script defer src="<?=e(asset('vendor/chart.umd.min.js'))?>"></script><script defer src="<?=e(asset('js/arena.js'))?>"></script></head><body>
    <a href="#content" class="skip-link">Skip to content</a>
    <header class="top"><nav class="container navbar navbar-expand-md" aria-label="Main navigation"><?php brand(); ?>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#site-menu" aria-controls="site-menu" aria-expanded="false" aria-label="Toggle navigation"><?=icon('menu')?></button>
    <div id="site-menu" class="collapse navbar-collapse"><div class="nav-links"><?php
    linkTo('facilities','Facilities'); linkTo('community','Find a Game');
    ?></div><div class="nav-actions"><?php
    if ($user) {
        if ($user['role']==='customer') {
            echo '<a class="notification-link" data-notifications="'.e(url().'api/notifications.php').'" href="'.e(url('notifications')).'">'.icon('bell').'<span class="visually-hidden">Notifications</span><span data-unread></span></a>';
        }
        linkTo($user['role']==='admin'?'admin':'dashboard','My dashboard','btn btn-line-light');
        echo '<form method="post" action="'.e(url('logout')).'">'; hidden('csrf',token()); cta('Sign out','btn btn-line-light'); echo '</form>';
    } else {
        linkTo('login','Sign in','btn btn-line-light'); linkTo('book','Book a Court','btn btn-lime');
    }
    ?></div></div></nav></header>
    <?php if ($admin || ($user && $user['role']==='customer' && in_array($_GET['page']??'', ['dashboard','book','my-bookings','booking','join','payments','receipt','notifications','profile'],true))): ?>
    <div class="container portal"><aside aria-label="Portal navigation" class="side"><?php
    $menu = $admin ? ['admin'=>'Overview','admin-facilities'=>'Facilities','admin-sports'=>'Sports','admin-formats'=>'Game formats','admin-bookings'=>'Bookings','admin-customers'=>'Customers','admin-payments'=>'Payments','admin-automation'=>'Automation','admin-reports'=>'Reports'] : ['dashboard'=>'Overview','book'=>'Book a Court','my-bookings'=>'My bookings','payments'=>'Payments','notifications'=>'Notifications','profile'=>'Profile'];
    foreach ($menu as $page=>$label) linkTo($page,$label,($_GET['page']??'')===$page?'selected':'');
    ?></aside><main id="content"><?php else: ?><main id="content"><?php endif;
}
function layoutEnd(bool $portal): void
{
    ?></main><?= $portal ? '</div>' : '' ?><footer class="footer"><div class="container footer-inner"><?php brand(); ?><span>Book smarter. Play together.</span><div><?php linkTo('facilities','Facilities'); linkTo('community','Community'); ?></div></div></footer></body></html><?php
}
