<?php
// backend/api/staff.php

require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/../controllers/StaffController.php';

// CORS headers
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
header('Content-Type: application/json; charset=UTF-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// ═══════════════════════════════════════════════════════════════
// HELPERS
// ═══════════════════════════════════════════════════════════════
function readInput(): array
{
    $raw  = file_get_contents('php://input');
    $json = json_decode($raw, true);
    return is_array($json) ? $json : $_POST;
}

function fail(string $message, int $code = 400): void
{
    http_response_code($code);
    echo json_encode(['success' => false, 'error' => $message, 'message' => $message]);
    exit();
}

// ═══════════════════════════════════════════════════════════════
// VALIDATE STAFF REGISTRATION PAYLOAD
// ═══════════════════════════════════════════════════════════════
function validateStaffPayload(array $in): array
{
    // ── 1. First Name ──
    $firstName = trim($in['first_name'] ?? $in['firstName'] ?? '');
    if ($firstName === '') fail('First name is required');
    if (mb_strlen($firstName) < 2 || mb_strlen($firstName) > 50) {
        fail('First name must be between 2 and 50 characters');
    }
    if (!preg_match('/^[A-Za-z\s]+$/u', $firstName)) {
        fail('First name can only contain letters and spaces');
    }

    // ── 2. Last Name ──
    $lastName = trim($in['last_name'] ?? $in['lastName'] ?? '');
    if ($lastName === '') fail('Last name is required');
    if (mb_strlen($lastName) < 2 || mb_strlen($lastName) > 50) {
        fail('Last name must be between 2 and 50 characters');
    }
    if (!preg_match('/^[A-Za-z\s]+$/u', $lastName)) {
        fail('Last name can only contain letters and spaces');
    }

    // ── 3. Email (Auto-generated if missing from Flutter) ──
    $email = strtolower(trim($in['email'] ?? ''));
    if ($email === '') {
        // Generate email like: john.doe@school.com
        // We strip out any spaces from names just in case
        $cleanFirst = str_replace(' ', '', $firstName);
        $cleanLast  = str_replace(' ', '', $lastName);
        $email = strtolower($cleanFirst . '.' . $cleanLast . '@school.com');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Invalid email address');
    if (mb_strlen($email) > 100) fail('Email is too long (max 100 characters)');

    // ── 4. Phone (Optional: Removed strict requirement) ──
    $phone = trim($in['phone'] ?? '');

    // ── 5. Role (whitelist) ──
    $role = strtolower(trim($in['role'] ?? ''));
    if (!in_array($role, ['teacher', 'bursar'], true)) {
        fail('Role must be teacher or bursar');
    }

    // ── 6. Gender (optional) ──
    $gender = trim($in['gender'] ?? '');
    if ($gender !== '' && !in_array($gender, ['M', 'F', 'Other'], true)) {
        fail('Invalid gender. Allowed: M, F, Other');
    }

    // ── 7. Date of Birth (optional) ──
    $dob = trim($in['date_of_birth'] ?? $in['dateOfBirth'] ?? '');
    if ($dob !== '') {
        $dobTs = strtotime($dob);
        if (!$dobTs) fail('Invalid date_of_birth format');
        if ($dobTs > time()) fail('Date of birth cannot be in the future');
    }

    // ── 8. Hire Date (optional but recommended) ──
    $hireDate = trim($in['hire_date'] ?? $in['hireDate'] ?? '');
    if ($hireDate !== '') {
        $hireTs = strtotime($hireDate);
        if (!$hireTs) fail('Invalid hire_date format');
    }

    // ── 9. Address, Qualification, Specialization (sanitize + limit) ──
    $address = isset($in['address']) ? substr(strip_tags(trim((string)$in['address'])), 0, 200) : '';
    $qualification = isset($in['qualification']) ? substr(strip_tags(trim((string)$in['qualification'])), 0, 100) : '';
    $specialization = isset($in['specialization']) ? substr(strip_tags(trim((string)$in['specialization'])), 0, 100) : '';

    // ── 10. Return cleaned payload ──
    return [
        'first_name'      => $firstName,
        'last_name'       => $lastName,
        'email'           => $email, // Auto-generated if missing
        'phone'           => $phone !== '' ? $phone : null,
        'role'            => $role,  // Will be 'bursar' or 'teacher' (lowercase)
        'gender'          => $gender !== '' ? $gender : null,
        'date_of_birth'   => $dob !== '' ? date('Y-m-d', strtotime($dob)) : null,
        'address'         => $address !== '' ? $address : null,
        'qualification'   => $qualification !== '' ? $qualification : null,
        'specialization'  => $specialization !== '' ? $specialization : null,
        'hire_date'       => $hireDate !== '' ? date('Y-m-d', strtotime($hireDate)) : null,
    ];
}

// ═══════════════════════════════════════════════════════════════
// ROUTING
// ═══════════════════════════════════════════════════════════════
$action = $_GET['action'] ?? $_POST['action'] ?? '';

switch ($action) {
    case 'list':
        StaffController::index();
        break;

    case 'show':
        StaffController::show();
        break;

    case 'register':
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            fail('Registration requires a POST request', 405);
        }
        $raw = readInput();
        if (empty($raw)) {
            fail('Request body is empty or malformed');
        }
        $cleanData = validateStaffPayload($raw);
        $_POST = array_merge($_POST, $cleanData);
        StaffController::store($cleanData);
        break;

    default:
        Response::error(
            'Unknown action "' . $action . '". Expected one of: list, show, register.',
            404
        );
}