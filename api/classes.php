<?php
require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/../controllers/ClassController.php';

$action = $_GET['action'] ?? $_POST['action'] ?? '';

switch ($action) {
    case 'list':
        ClassController::index(); // ?unassigned=true (optional)
        break;
    case 'assign':
        ClassController::assign(); // POST body: teacher_id, class_id
        break;
    case 'unassign':
        ClassController::unassign(); // POST body: class_id
        break;
    default:
        Response::error(
            'Unknown action "' . $action . '". Expected one of: list, assign, unassign.',
            404
        );
}
