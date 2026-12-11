<?php
// Usage: php setup/reset_user_password.php "username" "NewPassword1"
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Command line only.\n"); }
require_once __DIR__ . '/../config.php';

$username = $argv[1] ?? '';
$password = $argv[2] ?? '';
if ($username === '' || strlen($password) < 6) {
    exit("Usage: php setup/reset_user_password.php \"username\" \"password (6+ characters)\"\n");
}

$pdo = getDbConnection();
$stmt = $pdo->prepare('UPDATE users SET password_hash = :h, is_first_login = 1 WHERE username = :u');
$stmt->execute(['h' => password_hash($password, PASSWORD_BCRYPT), 'u' => strtolower($username)]);
echo $stmt->rowCount() === 1
    ? "Password reset. The user must change it at the next login.\n"
    : "No user with that username.\n";
