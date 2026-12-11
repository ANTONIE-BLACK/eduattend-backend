<?php
// backend/api/payments.php

ini_set('display_errors', '1');
error_reporting(E_ALL);

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
header('Content-Type: application/json; charset=UTF-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(200);
    exit();
}

function jsonOut(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data);
    exit();
}

set_exception_handler(function (Throwable $e) {
    jsonOut(['success' => false, 'error' => 'Server error: ' . $e->getMessage()], 500);
});

// Load your existing bootstrap, then make sure the DB helper exists
$bootstrap = __DIR__ . '/../core/bootstrap.php';
if (file_exists($bootstrap)) {
    require_once $bootstrap;
}
if (!function_exists('getDbConnection')) {
    $config = __DIR__ . '/../config.php';
    if (!file_exists($config)) {
        jsonOut(['success' => false, 'error' => 'config.php not found at ' . $config], 500);
    }
    require_once $config;
}

// Read JSON body from Flutter (falls back to form data)
function readInput(): array
{
    $raw  = file_get_contents('php://input');
    $json = json_decode($raw, true);
    return is_array($json) ? $json : $_POST;
}

// Accept both snake_case and camelCase field names
function pick(array $in, array $keys, $default = null)
{
    foreach ($keys as $k) {
        if (isset($in[$k]) && $in[$k] !== '') {
            return $in[$k];
        }
    }
    return $default;
}

function recordPayment(): void
{
    $me = Auth::requireRole(['principal', 'bursar']);

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        jsonOut(['success' => false, 'error' => 'Method Not Allowed. Use POST.'], 405);
    }

    $in = readInput();

    $studentId = (int) pick($in, ['student_id', 'studentId'], 0);
    $amount    = pick($in, ['amount']);
    $method    = pick($in, ['payment_method', 'paymentMethod']);
    $date      = pick($in, ['payment_date', 'paymentDate'], date('Y-m-d'));
    $feeType   = pick($in, ['fee_type', 'feeType']);
    $term      = pick($in, ['term']);
    $year      = pick($in, ['academic_year', 'academicYear']);
    $reference = pick($in, ['reference', 'transaction_reference', 'transactionReference']);
    $notes     = pick($in, ['notes']);

    // ── 1. Strict ID Validation ──
    if ($studentId <= 0) {
        jsonOut(['success' => false, 'error' => 'A valid student_id is required'], 400);
    }

    // ── 2. Strict Amount Validation ──
    if (!is_numeric($amount) || (float)$amount <= 0) {
        jsonOut(['success' => false, 'error' => 'A valid amount greater than 0 is required'], 400);
    }
    // Prevent insanely large amounts (e.g. user typing 999999999999)
    if ((float)$amount > 1000000) {
        jsonOut(['success' => false, 'error' => 'Amount exceeds the maximum limit allowed'], 400);
    }

    // ── 3. Strict Payment Method Whitelist ──
    // NEVER trust the client's string. Only accept your known methods.
    $allowedMethods = ['cash', 'bank_transfer', 'ecocash', 'swipe', 'mobile_money'];
    if (!in_array(strtolower((string)$method), $allowedMethods, true)) {
        jsonOut(['success' => false, 'error' => 'Invalid payment_method'], 400);
    }
    
    // ── 4. Strict Date Validation ──
    $dateTimestamp = strtotime((string)$date);
    if (!$dateTimestamp) {
        jsonOut(['success' => false, 'error' => 'Invalid payment_date format'], 400);
    }
    if ($dateTimestamp > time()) {
        jsonOut(['success' => false, 'error' => 'Payment date cannot be in the future'], 400);
    }

    // ── 5. Sanitize Text Inputs (Prevent XSS) ──
    if ($reference !== null) {
        // Strip HTML tags and limit to 50 characters
        $reference = substr(strip_tags(trim((string)$reference)), 0, 50);
        // Check for valid characters (letters, numbers, dashes, underscores)
        if ($reference !== '' && !preg_match('/^[a-zA-Z0-9\-\_]+$/', $reference)) {
            jsonOut(['success' => false, 'error' => 'Transaction reference contains invalid characters'], 400);
        }
    }

    if ($notes !== null) {
        // Strip HTML tags and limit to 255 characters
        $notes = substr(strip_tags(trim((string)$notes)), 0, 255);
    }

    $pdo = getDbConnection();

    // ── 6. Verify Student Exists in DB ──
    $check = $pdo->prepare('SELECT id, first_name, last_name FROM students WHERE id = ?');
    $check->execute([$studentId]);
    $student = $check->fetch();
    if (!$student) {
        jsonOut(['success' => false, 'error' => 'Student not found'], 404);
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO payments
                (student_id, amount, payment_method, fee_type, term, academic_year, payment_date, reference, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $studentId,
            (float) $amount,
            strtolower((string)$method),
            $feeType,
            $term,
            $year,
            date('Y-m-d', $dateTimestamp),
            $reference,
            $notes,
        ]);

        $paymentId = (int) $pdo->lastInsertId();
        $receipt   = 'RCP-' . date('Ymd') . '-' . str_pad((string) $paymentId, 5, '0', STR_PAD_LEFT);

        $pdo->prepare('UPDATE payments SET receipt_number = ? WHERE id = ?')
            ->execute([$receipt, $paymentId]);
            
        $pdo->commit();

        // Tell the student's parents (never fails the payment).
        Notifier::paymentRecorded(
            $pdo, $studentId, trim($student['first_name'] . ' ' . $student['last_name']),
            (float) $amount,
            $feeType !== null ? (string) $feeType : null,
            $term !== null ? (string) $term : null,
            $receipt, (int) $me['user_id']
        );

        jsonOut([
            'success'        => true,
            'message'        => 'Payment recorded successfully.',
            'payment_id'     => $paymentId,
            'receipt_number' => $receipt,
            'student'        => trim($student['first_name'] . ' ' . $student['last_name']),
            'amount'         => (float) $amount,
        ]);

    } catch (Exception $e) {
        $pdo->rollBack();
        jsonOut(['success' => false, 'error' => 'Database error: ' . $e->getMessage()], 500);
    }
}

function listPayments(): void
{
    Auth::requireRole(['principal', 'bursar']);
    $pdo       = getDbConnection();
    $studentId = (int) ($_GET['student_id'] ?? 0);

    $sql = 'SELECT p.*, s.first_name, s.last_name, s.admission_number
            FROM payments p
            JOIN students s ON s.id = p.student_id';
    $params = [];
    if ($studentId > 0) {
        $sql .= ' WHERE p.student_id = ?';
        $params[] = $studentId;
    }
    $sql .= ' ORDER BY p.payment_date DESC, p.id DESC LIMIT 500';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    jsonOut(['success' => true, 'data' => $rows, 'payments' => $rows]);
}

// ---------- Routing ----------
$action = $_GET['action'] ?? $_POST['action'] ?? '';

switch ($action) {
    case 'record_payment':
    case 'record':
    case 'create':
    case 'add':
        recordPayment();
        break;
    case 'list':
    case 'get_all':
    case 'get_payments':
        listPayments();
        break;
    default:
        jsonOut([
            'success' => false,
            'error'   => 'Unknown action "' . $action . '". Expected: record_payment, list.',
        ], 404);
}