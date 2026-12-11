<?php
// EDU-ATTEND — one-time helper: turns the parent_name / parent_phone /
// parent_email already stored on existing students into proper parent
// records, links them, and (optionally) creates parent logins.
//
// Run from a terminal (XAMPP Control Panel -> Shell), NOT from the browser:
//     php setup/backfill_parents.php                    (link only)
//     php setup/backfill_parents.php --create-accounts  (link + create logins)
//
// Safe to re-run: existing links and accounts are left alone. Temporary
// passwords are printed ONCE (CSV) — copy them and give them to the parents;
// they must change the password at first login.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script can only be run from the command line.\n");
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../core/Response.php';
require_once __DIR__ . '/../core/Auth.php';
require_once __DIR__ . '/../core/ParentService.php';

$createAccounts = in_array('--create-accounts', $argv, true);
$pdo = getDbConnection();

$students = $pdo->query(
    "SELECT id, admission_number, first_name, last_name, parent_name, parent_phone, parent_email
     FROM students
     WHERE (parent_name IS NOT NULL AND parent_name <> '')
        OR (parent_phone IS NOT NULL AND parent_phone <> '')
        OR (parent_email IS NOT NULL AND parent_email <> '')
     ORDER BY id"
)->fetchAll();

$linked = 0;
$newParents = 0;
$accounts = [];
$problems = [];

foreach ($students as $s) {
    try {
        $pdo->beginTransaction();
        [$parentId, $created] = ParentService::findOrCreate($pdo, [
            'name' => (string)$s['parent_name'], 'phone' => $s['parent_phone'], 'email' => $s['parent_email'],
        ]);
        ParentService::linkToStudent($pdo, (int)$s['id'], $parentId, 'Guardian', true);
        $account = $createAccounts ? ParentService::ensureAccount($pdo, $parentId) : null;
        $pdo->commit();

        $linked++;
        if ($created) $newParents++;
        if ($account && $account['status'] === 'created') {
            $accounts[] = [$account['username'], $account['temporary_password'], $s['parent_name'], $s['admission_number']];
        } elseif ($account && in_array($account['status'], ['no_identifier', 'username_taken'], true)) {
            $problems[] = $s['admission_number'] . ' (' . $s['first_name'] . ' ' . $s['last_name'] . '): ' . $account['status'];
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $problems[] = $s['admission_number'] . ': ' . $e->getMessage();
    }
}

echo "Students processed: " . count($students) . ", linked: $linked, new parent records: $newParents\n";
if ($accounts) {
    echo "\nNEW PARENT LOGINS (shown once) — username,temporary_password,parent_name,child_admission_number\n";
    foreach ($accounts as $a) {
        echo implode(',', array_map(fn($v) => '"' . str_replace('"', '""', (string)$v) . '"', $a)) . "\n";
    }
}
if ($problems) {
    echo "\nNeeds attention (" . count($problems) . "):\n - " . implode("\n - ", $problems) . "\n";
    echo "(no_identifier = no email/phone; username_taken = that email/phone is already a login)\n";
}
