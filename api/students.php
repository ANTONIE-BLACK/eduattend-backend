<?php
// backend/api/students.php

// ---------- DEBUG: show errors while developing (remove later) ----------
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

// ---------- CORS + preflight ----------
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
header('Content-Type: application/json; charset=UTF-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// ---------- Required files ----------
$bootstrap  = __DIR__ . '/../core/bootstrap.php';
$controller = __DIR__ . '/../controllers/StudentController.php';

foreach ([$bootstrap, $controller] as $file) {
    if (!file_exists($file)) {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'message' => 'Missing file: ' . $file,
        ]);
        exit();
    }
}

require_once $bootstrap;
require_once $controller;

// ═══════════════════════════════════════════════════════════════
// LOCAL HELPERS — uniquely named + function_exists-guarded so a
// double-include of this file, or a name clash with bootstrap's
// Request.php/Response.php helpers, can never cause a fatal.
// ═══════════════════════════════════════════════════════════════

if (!function_exists('studentsReadInput')) {
    function studentsReadInput(): array
    {
        $raw  = file_get_contents('php://input');
        $json = json_decode($raw, true);
        return is_array($json) ? $json : $_POST;
    }
}

if (!function_exists('studentsJsonFail')) {
    function studentsJsonFail(string $msg, int $code = 400): void
    {
        if (class_exists('Response') && method_exists('Response', 'error')) {
            Response::error($msg, $code);
        } else {
            http_response_code($code);
            echo json_encode([
                'success' => false,
                'error'   => $msg,
                'message' => $msg,
            ]);
        }
        exit();
    }
}

// ═══════════════════════════════════════════════════════════════
// VALIDATE STUDENT REGISTRATION PAYLOAD
// Uniquely named so it can never collide with any
// validateStudentPayload() in bootstrap/Request.php/Response.php.
// ═══════════════════════════════════════════════════════════════
if (!function_exists('studentsValidateRegisterPayload')) {
    function studentsValidateRegisterPayload(array $in): array
    {
        // Local error emitter — routes through Response if available
        $err = function (string $msg, int $code = 400): void {
            studentsJsonFail($msg, $code);
        };

        // ── 1. First name ──
        $firstName = trim($in['first_name'] ?? $in['firstName'] ?? '');
        if ($firstName === '') $err('First name is required');
        if (mb_strlen($firstName) < 2 || mb_strlen($firstName) > 50) {
            $err('First name must be between 2 and 50 characters');
        }
        if (!preg_match('/^[A-Za-z\s]+$/u', $firstName)) {
            $err('First name can only contain letters and spaces');
        }

        // ── 2. Last name ──
        $lastName = trim($in['last_name'] ?? $in['lastName'] ?? '');
        if ($lastName === '') $err('Last name is required');
        if (mb_strlen($lastName) < 2 || mb_strlen($lastName) > 50) {
            $err('Last name must be between 2 and 50 characters');
        }
        if (!preg_match('/^[A-Za-z\s]+$/u', $lastName)) {
            $err('Last name can only contain letters and spaces');
        }

        // ── 3. Class ID ──
        $classId = $in['class_id'] ?? $in['classId'] ?? null;
        if ($classId === null || $classId === '' || !is_numeric($classId) || (int)$classId <= 0) {
            $err('A valid class_id is required');
        }

        // ── 4. Email ──
        $email = trim($in['email'] ?? '');
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $err('Invalid email address');
        }
        if ($email !== '' && mb_strlen($email) > 100) {
            $err('Email is too long (max 100 characters)');
        }

        // ── 5. Phone ──
        $phone = trim($in['phone'] ?? '');
        if ($phone !== '' && !preg_match('/^[0-9\+\-\s]{10,15}$/', $phone)) {
            $err('Phone must be 10-15 digits (may include +, -, or spaces)');
        }

        // ── 6. Gender ──
        $gender = trim($in['gender'] ?? '');
        if ($gender !== '' && !in_array($gender, ['M', 'F', 'Other'], true)) {
            $err('Invalid gender. Allowed: M, F, Other');
        }

        // ── 7. Date of Birth ──
        $dob = trim($in['date_of_birth'] ?? $in['dateOfBirth'] ?? '');
        if ($dob !== '') {
            $dobTs = strtotime($dob);
            if (!$dobTs) $err('Invalid date_of_birth format (use YYYY-MM-DD)');
            if ($dobTs > time()) $err('Date of birth cannot be in the future');
        }

        // ── 8. Enrollment Date ──
        $enroll = trim($in['enrollment_date'] ?? $in['enrollmentDate'] ?? '');
        if ($enroll !== '') {
            $enrollTs = strtotime($enroll);
            if (!$enrollTs) $err('Invalid enrollment_date format (use YYYY-MM-DD)');
            if ($enrollTs > time()) $err('Enrollment date cannot be in the future');
        }

        // ── 9. Address ──
        $address = isset($in['address'])
            ? substr(strip_tags(trim((string)$in['address'])), 0, 200)
            : '';

        // ── 10. Parent info ──
        $parentName = trim($in['parent_name'] ?? $in['parentName'] ?? '');
        if ($parentName !== '') {
            if (mb_strlen($parentName) < 2 || mb_strlen($parentName) > 100) {
                $err('Parent name must be between 2 and 100 characters');
            }
            if (!preg_match('/^[A-Za-z\s]+$/u', $parentName)) {
                $err('Parent name can only contain letters and spaces');
            }
        }

        $parentPhone = trim($in['parent_phone'] ?? $in['parentPhone'] ?? '');
        if ($parentPhone !== '' && !preg_match('/^[0-9\+\-\s]{10,15}$/', $parentPhone)) {
            $err('Parent phone must be 10-15 digits');
        }

        $parentEmail = trim($in['parent_email'] ?? $in['parentEmail'] ?? '');
        if ($parentEmail !== '' && !filter_var($parentEmail, FILTER_VALIDATE_EMAIL)) {
            $err('Invalid parent email address');
        }

        $parentRelationship = trim((string)($in['parent_relationship'] ?? $in['parentRelationship'] ?? ''));
        $parentRelationship = ucfirst(strtolower($parentRelationship));
        if (!in_array($parentRelationship, ParentService::RELATIONSHIPS, true)) {
            $parentRelationship = 'Guardian';
        }

        // ── 11. Cleaned payload ──
        return [
            'first_name'      => $firstName,
            'last_name'       => $lastName,
            'class_id'        => (int)$classId,
            'email'           => $email !== ''       ? $email       : null,
            'phone'           => $phone !== ''       ? $phone       : null,
            'gender'          => $gender !== ''      ? $gender      : null,
            'date_of_birth'   => $dob !== ''         ? date('Y-m-d', strtotime($dob))     : null,
            'enrollment_date' => $enroll !== ''      ? date('Y-m-d', strtotime($enroll))  : null,
            'address'         => $address !== ''     ? $address     : null,
            'parent_name'     => $parentName !== ''  ? $parentName  : null,
            'parent_phone'    => $parentPhone !== '' ? $parentPhone : null,
            'parent_email'    => $parentEmail !== '' ? $parentEmail : null,
            'parent_relationship' => $parentRelationship,
        ];
    }
}

// ═══════════════════════════════════════════════════════════════
// ROUTING
// ═══════════════════════════════════════════════════════════════
$action = $_GET['action'] ?? $_POST['action'] ?? '';

// Student records hold children's and parents' contact details: staff only.
Auth::requireRole(['principal', 'bursar', 'teacher']);

switch ($action) {
    case 'list':
    case 'get_all':
        StudentController::index();
        break;

    case 'show':
        StudentController::show();
        break;

    case 'register':
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            studentsJsonFail('Registration requires a POST request', 405);
        }

        $rawInput = studentsReadInput();
        if (empty($rawInput)) {
            studentsJsonFail('Request body is empty or malformed');
        }

        $cleanData = studentsValidateRegisterPayload($rawInput);

        // Merge into $_POST so any controller code reading $_POST keeps working
        $_POST = array_merge($_POST, $cleanData);

        StudentController::store($cleanData);
        break;

    default:
        if (class_exists('Response') && method_exists('Response', 'error')) {
            Response::error(
                'Unknown action "' . $action . '". Expected one of: list, show, register.',
                404
            );
        } else {
            http_response_code(404);
            echo json_encode([
                'success' => false,
                'message' => 'Unknown action "' . $action . '". Expected one of: list, show, register.',
            ]);
        }
}