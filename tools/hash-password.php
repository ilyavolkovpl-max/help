<?php
declare(strict_types=1);

$password = '';
if (function_exists('readline')) {
    $password = (string) readline('Password (input is visible): ');
} else {
    fwrite(STDERR, "Password (input is visible): ");
    $password = trim((string) fgets(STDIN));
}

if (strlen($password) < 12) {
    fwrite(STDERR, "Use at least 12 characters.\n");
    exit(1);
}

echo password_hash($password, PASSWORD_DEFAULT), PHP_EOL;
