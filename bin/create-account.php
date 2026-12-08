<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__.'/../includes/bootstrap.php';

[$script,$role,$email,$name]=array_pad($argv,4,'');
if (!in_array($role,['admin','customer'],true) || !filter_var($email,FILTER_VALIDATE_EMAIL)
    || strlen($email)>150 || trim($name)==='' || strlen($name)>100) {
    fwrite(STDERR,"Usage: php bin/create-account.php admin|customer email \"Full name\"\n");
    exit(1);
}
fwrite(STDOUT,"Enter a new password (input may be visible in this terminal): ");
$password=rtrim((string)fgets(STDIN),"\r\n");
if (strlen($password)<12 || strlen($password)>72 || str_contains($password,"\0")) {
    fwrite(STDERR,"Use a password between 12 and 72 bytes.\n");
    exit(1);
}
try {
    rows('INSERT INTO users(full_name,email,password_hash,role,status) VALUES(?,?,?,?,?)',
        [$name,strtolower($email),password_hash($password,PASSWORD_DEFAULT),$role,'active']);
    fwrite(STDOUT,"Account created.\n");
} catch (Throwable $ex) {
    fwrite(STDERR,"Account creation failed. Verify the database configuration and that the email is available.\n");
    exit(1);
}
