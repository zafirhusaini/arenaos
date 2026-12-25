<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Kuala_Lumpur');
$configPath = (PHP_SAPI==='cli' ? getenv('ARENAOS_CLI_CONFIG') : false) ?: __DIR__.'/../config/app.php';
$config = is_file($configPath) ? require $configPath : [];
$https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
if (PHP_SAPI !== 'cli') {
    ini_set('session.use_strict_mode', '1');
    session_name('ARENAOS_SESSION');
    $cookiePath=rtrim((string)parse_url(appBase(),PHP_URL_PATH),'/').'/';
    session_set_cookie_params(['path'=>$cookiePath, 'httponly'=>true, 'secure'=>$https, 'samesite'=>'Lax']);
    session_start();
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data: https://images.unsplash.com; style-src 'self'; script-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
}
function db(): PDO
{
    global $config;
    static $pdo;
    if (!$pdo) {
        if (!$config) {
            throw new RuntimeException('Missing config/app.php');
        }
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $config['host'], $config['port'], $config['database']);
        $pdo = new PDO($dsn, $config['username'], $config['password'], [
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES=>false,
            PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        ]);
        $pdo->exec("SET SESSION time_zone = '+08:00'");
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    }
    return $pdo;
}
function rows(string $sql, array $args = []): array
{
    $stmt = db()->prepare($sql);
    $stmt->execute($args);
    $result = $stmt->columnCount() ? $stmt->fetchAll() : [];
    $stmt->closeCursor();
    return $result;
}
function row(string $sql, array $args = []): ?array
{
    return rows($sql, $args)[0] ?? null;
}
function callRoutine(string $name, array $args): ?array
{
    $markers = implode(',', array_fill(0, count($args), '?'));
    return row("CALL $name($markers)", $args);
}
function e(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
const PAGE_FILES=[
    'login'=>'login.php',
    'register'=>'register.php',
    'facilities'=>'facilities.php',
    'facility'=>'facility.php',
    'about'=>'about.php',
    'policies'=>'policies.php',
    'community'=>'community.php',
    'play'=>'play.php',
    'help'=>'help.php',
    'logout'=>'logout.php',
    'book'=>'customer/book.php',
    'checkout'=>'customer/checkout.php',
    'join'=>'customer/join.php',
    'my-bookings'=>'customer/my-bookings.php',
    'booking'=>'customer/booking.php',
    'payments'=>'customer/payments.php',
    'receipt'=>'customer/receipt.php',
    'notifications'=>'customer/notifications.php',
    'profile'=>'customer/profile.php',
    'admin'=>'admin/index.php',
    'admin-facilities'=>'admin/facilities.php',
    'admin-sports'=>'admin/sports.php',
    'admin-formats'=>'admin/formats.php',
    'admin-bookings'=>'admin/bookings.php',
    'admin-customers'=>'admin/customers.php',
    'admin-payments'=>'admin/payments.php',
    'admin-reports'=>'admin/reports.php',
    'admin-danger'=>'admin/danger.php',
];
function appBase(): string
{
    global $config;
    $base=rtrim($config['base_url']??'', '/');
    if ($base==='') {
        $scriptDir=dirname($_SERVER['SCRIPT_NAME']??'/index.php');
        $atRoot=realpath(dirname($_SERVER['SCRIPT_FILENAME']??__FILE__))===realpath(__DIR__.'/..');
        $base=rtrim($atRoot?$scriptDir:dirname($scriptDir),'/');
    }
    return rtrim(str_replace('\\','/',$base),'/');
}
function url(string $page = '', array $args = []): string
{
    $file=$page===''?'':PAGE_FILES[$page];
    return appBase().'/'.$file.($args?'?'.http_build_query($args):'');
}
function asset(string $path): string
{
    return url().'assets/'.$path;
}
// Use a new URL whenever the deployed stylesheet or script changes.
function versionedAsset(string $path): string
{
    $file = __DIR__.'/../assets/'.$path;
    $url = asset($path);
    return is_file($file) ? $url.'?v='.substr(hash_file('sha256', $file), 0, 16) : $url;
}
function go(string $page = '', array $args = []): never
{
    header('Location: '.url($page, $args), true, 303);
    exit;
}
function token(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}
function verifyPost(): void
{
    if (!hash_equals(token(), (string)($_POST['csrf'] ?? ''))) {
        throw new DomainException('Your form expired. Reload the page and try again.');
    }
}
function money(mixed $amount): string
{
    return 'RM '.number_format((float)$amount, 2);
}
function when(string $time, string $format = 'D, j M Y · H:i'): string
{
    return (new DateTimeImmutable($time))->format($format);
}
function label(string $s): string
{
    return ucfirst(str_replace('_', ' ', $s));
}
function currentUser(): ?array
{
    if (empty($_SESSION['uid'])) {
        return null;
    }
    $user=row("SELECT user_id,full_name,email,phone,role FROM users WHERE user_id=? AND status='active'", [$_SESSION['uid']]);
    if (!$user) {
        $_SESSION=[];
        session_regenerate_id(true);
    }
    return $user;
}
function positive(mixed $input): int
{
    $value = filter_var($input, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>2147483647]]);
    if ($value === false) {
        throw new DomainException('Enter a valid positive number.');
    }
    return $value;
}
function flash(string $message): void
{
    $_SESSION['flash'] = $message;
}

function validateFields(array $fields): void
{
    foreach ($fields as $value) {
        if (!is_string($value) || str_contains($value, "\0") || strlen($value)>1024 || !preg_match('//u',$value)) {
            throw new DomainException('Use one valid value per field.');
        }
    }
}

function accountState(): string
{
    $state=$_POST['status']??'';
    if (!in_array($state,['active','inactive'],true)) throw new DomainException('Invalid status.');
    return $state;
}
