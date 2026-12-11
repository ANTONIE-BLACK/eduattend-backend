<?php
// backend/api/parents.php
//
// Parent screen (role = parent):   children, payments, attendance
// Staff tools:                     list, link (principal/bursar/teacher), reset_password (principal)
// Parent notifications use the normal notifications.php endpoints.

require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/../controllers/ParentController.php';

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

switch ($action) {
    case 'children':
        ParentController::children();
        break;
    case 'payments':
        ParentController::payments();
        break;
    case 'attendance':
        ParentController::attendance();
        break;
    case 'list':
        ParentController::listForStudent();
        break;
    case 'link':
        if ($method !== 'POST') Response::error('Linking a parent requires a POST request.', 405);
        ParentController::link();
        break;
    case 'reset_password':
        if ($method !== 'POST') Response::error('Resetting a password requires a POST request.', 405);
        ParentController::resetPassword();
        break;
    default:
        Response::error(
            'Unknown action "' . $action . '". Expected one of: children, payments, attendance, list, link, reset_password.',
            404
        );
}
