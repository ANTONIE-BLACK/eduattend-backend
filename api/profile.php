<?php
require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/../controllers/ProfileController.php';

$action = $_GET['action'] ?? $_POST['action'] ?? '';

switch ($action) {
    case 'update':
        ProfileController::update(); // body: first_name, last_name, email?, phone?
        break;
    default:
        Response::error('Unknown action "' . $action . '". Expected: update.', 404);
}
