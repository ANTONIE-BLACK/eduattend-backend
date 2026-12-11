<?php
// backend/api/attendance.php

require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/../controllers/AttendanceController.php';

// CORS + preflight (harmless if bootstrap already sends them)
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(200);
    exit();
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';

switch ($action) {
    case 'mark':
        AttendanceController::mark(); // POST: { attendance: [ {student_id, class_id, date, status} ] }
        break;
    case 'get':
    case 'get_attendance':
    case 'list':
        AttendanceController::get(); // ?class_id=6&date=2026-10-08
        break;
    default:
        Response::error(
            'Unknown action "' . $action . '". Expected one of: mark, get.',
            404
        );
}