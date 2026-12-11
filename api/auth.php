<?php
// api/auth.php

// --- DEBUGGING (Remove these lines in production) ---
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/../controllers/AuthController.php';

// Determine the action from GET, POST, or JSON body
$action = $_GET['action'] ?? $_POST['action'] ?? '';

switch ($action) {
    case 'login':
        // 1. Ensure it's a POST request
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            Response::error('Login requires a POST request.', 405);
            break;
        }

        // 2. Get the raw input
        $rawInput = file_get_contents("php://input");
        $input = json_decode($rawInput, true);

        // Fallback to $_POST if it's a standard form submission or JSON failed
        if (empty($input)) {
            $input = $_POST;
        }

        // 3. Validate presence of required fields
        if (!isset($input['username']) || !isset($input['password'])) {
            Response::error('Username and password are required.', 400);
            break;
        }

        $username = $input['username'];
        $password = $input['password'];

        // 4. Validate that they are strings (not arrays/objects)
        if (!is_string($username) || !is_string($password)) {
            Response::error('Username and password must be text strings.', 400);
            break;
        }

        // 5. Basic empty check (Detailed format validation happens in AuthController)
        if (trim($username) === '') {
            Response::error('Username cannot be empty.', 400);
            break;
        }

        if ($password === '') {
            Response::error('Password cannot be empty.', 400);
            break;
        }

        // 6. Pass control to the controller
        AuthController::login($username, $password);
        break;

    case 'change_password':
        AuthController::changePassword();
        break;

    case 'logout':
        AuthController::logout();
        break;

    default:
        Response::error(
            'Unknown action "' . $action . '". Expected one of: login, change_password, logout.',
            404
        );
        break;
}