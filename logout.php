<?php
require __DIR__.'/includes/bootstrap.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
try {
    verifyPost();
} catch (DomainException $error) {
    http_response_code(403);
    exit;
}
$_SESSION=[];
session_regenerate_id(true);
go();
