<?php
// backend/api/fees.php
// Fee structure placeholder + forwards payment actions to payments.php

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

$action = $_GET['action'] ?? $_POST['action'] ?? '';

// Payment actions are handled by payments.php (the app calls them through fees.php)
if (in_array($action, ['record_payment', 'record', 'create', 'add', 'get_payments'], true)) {
    require __DIR__ . '/payments.php';
    exit();
}

switch ($action) {
    case 'get_fee_structure':
        echo json_encode([
            'success'       => true,
            'data'          => [],
            'fee_structure' => [],
            'fees'          => [],
            'structure'     => [],
            'items'         => [],
            'message'       => 'Fee structure not configured yet.',
        ]);
        break;
    default:
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'message' => 'Unknown action "' . $action . '".',
        ]);
}