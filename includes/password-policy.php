<?php
function passwordMinimum(string $role): int { return $role==='admin'?12:8; }
function passwordPolicyError(string $password,string $role): ?string
{
    $min=passwordMinimum($role);
    if (preg_match_all('/./us',$password)<$min || strlen($password)>72 || str_contains($password,"\0")) return "Use at least $min characters, within the supported password length (72 bytes).";
    return null;
}
