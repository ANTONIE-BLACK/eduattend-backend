<?php
// EDU-ATTEND — one-time helper: sets a real bcrypt password for the seeded
// principal account (principal@school.com).
//
// Run from a terminal (XAMPP Control Panel -> Shell), NOT from the browser:
//     php setup/set_principal_password.php "YourStrongPassword"
//
// It refuses to run over the web and refuses to overwrite a password that
// has already been set.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script can only be run from the command line.\n");
}

require_once __DIR__ . '/../config.php';

$password = $argv[1] ?? '';
if (strlen($password) < 8) {
    exit("Usage: php setup/set_principal_password.php \"password-of-8+-characters\"\n");
}

$pdo = getDbConnection();
$stmt = $pdo->prepare(
    "UPDATE users SET password_hash = :h
     WHERE username = 'principal@school.com' AND password_hash = '!UNSET!'"
);
$stmt->execute(['h' => password_hash($password, PASSWORD_BCRYPT)]);

echo $stmt->rowCount() === 1
    ? "Principal password set. You can now log in as principal@school.com.\n"
    : "Nothing changed: the principal account is missing or already has a password.\n";
