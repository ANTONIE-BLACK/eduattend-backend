<?php
// backend/api/census.php

require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/../controllers/CensusController.php';

// CORS + preflight
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
header('Content-Type: application/json; charset=UTF-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(200);
    exit();
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';

switch ($action) {
    case 'submit':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            Response::error('Submission requires a POST request.', 405);
        }

        // Read JSON body from Flutter
        $raw = file_get_contents('php://input');
        $body = json_decode($raw, true);

        if (json_last_error() !== JSON_ERROR_NONE || !is_array($body)) {
            // Fallback to form data if not JSON
            $body = $_POST;
            if (empty($body)) {
                Response::error('Invalid or empty request payload.', 400);
            }
        }

        CensusController::submit($body);
        break;

    case 'show':
        CensusController::show();
        break;

    default:
        Response::error('Unknown action "' . $action . '". Expected one of: submit, show.', 404);
}