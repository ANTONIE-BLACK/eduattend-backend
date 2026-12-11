<?php
// backend/api/reports.php

require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/../controllers/ReportController.php';

// CORS + preflight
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
if (!function_exists('readInput')) {
    function readInput(): array
    {
        $raw  = file_get_contents('php://input');
        $json = json_decode($raw, true);
        return is_array($json) ? $json : $_POST;
    }
}

if (!function_exists('fail')) {
    function fail(string $message, int $code = 400): void
    {
        http_response_code($code);
        echo json_encode(['success' => false, 'error' => $message, 'message' => $message]);
        exit();
    }
}

// ═══════════════════════════════════════════════════════════════
// VALIDATE REPORT SUBMISSION
// ═══════════════════════════════════════════════════════════════
if (!function_exists('validateReportPayload')) {
    function validateReportPayload(array $in): array
    {
        // 1. Report title
        $title = trim($in['report_title'] ?? $in['reportTitle'] ?? '');
        if ($title === '') fail('Report title is required');
        if (mb_strlen($title) < 5 || mb_strlen($title) > 100) fail('Report title must be between 5 and 100 characters');
        if (preg_match('/[<>]/', $title)) fail('Report title contains invalid characters');

        // 2. Report type
        $rawType = $in['type'] ?? $in['report_type'] ?? $in['reportType'] ?? 'other';
        $type = strtolower(trim((string)$rawType));
        $allowedTypes = ['fee', 'financial', 'student', 'staff', 'other'];
        
        // Map Flutter types to allowed backend types
        if (in_array($type, ['monthly', 'termly', 'census', 'academic'])) {
            $type = 'student';
        } elseif ($type === 'bursar') {
            $type = 'financial';
        }
        
        if (!in_array($type, $allowedTypes, true)) {
            fail('Invalid report type. Allowed: ' . implode(', ', $allowedTypes));
        }

        // 3. Description (optional)
        $description = isset($in['description']) ? trim((string)$in['description']) : '';
        if (mb_strlen($description) > 500) fail('Description must not exceed 500 characters');

        // 4. Academic year (optional)
        $year = trim((string)($in['academic_year'] ?? $in['academicYear'] ?? ''));
        if ($year !== '' && !is_numeric($year)) fail('Academic year must be numeric');

        // 5. Term (optional)
        $term = trim((string)($in['term'] ?? ''));
        
        // 6. File name (optional)
        $fileName = trim((string)($in['file_name'] ?? $in['fileName'] ?? ''));

        // 7. Return cleaned payload (including new columns)
        return [
            'report_title'    => $title,
            'report_type'     => $type,
            'description'     => $description !== '' ? $description : null,
            'academic_year'   => $year !== '' ? $year : null,
            'term'            => $term !== '' ? $term : null,
            'file_name'       => $fileName,
            'file_path'       => trim((string)($in['file_path'] ?? $in['filePath'] ?? '')),
            'file_size'       => isset($in['file_size']) || isset($in['fileSize']) ? (int)($in['file_size'] ?? $in['fileSize']) : 0,
            'class_id'        => isset($in['class_id']) ? (int)$in['class_id'] : null,
            'month'           => isset($in['month']) ? trim((string)$in['month']) : null,
            'content'         => isset($in['content']) ? trim((string)$in['content']) : null,
            'remarks'         => isset($in['remarks']) ? trim((string)$in['remarks']) : null,
            'challenges'      => isset($in['challenges']) ? trim((string)$in['challenges']) : null,
            'recommendations' => isset($in['recommendations']) ? trim((string)$in['recommendations']) : null,
        ];
    }
}

// ═══════════════════════════════════════════════════════════════
// ROUTING
// ═══════════════════════════════════════════════════════════════
$action = $_GET['action'] ?? $_POST['action'] ?? '';

switch ($action) {
    case 'list':
        ReportController::index();
        break;

    case 'show':
        ReportController::show();
        break;

    case 'submit':
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('Report submission requires a POST request', 405);
        $raw = readInput();
        if (empty($raw)) fail('Request body is empty or malformed');
        
        $cleanData = validateReportPayload($raw);
        $_POST = array_merge($_POST, $cleanData);
        ReportController::store($cleanData);
        break;

    case 'update_status':
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('Updating a report requires a POST request', 405);
        ReportController::updateStatus(readInput());
        break;

    default:
        Response::error('Unknown action "' . $action . '". Expected one of: list, show, submit, update_status.', 404);
}