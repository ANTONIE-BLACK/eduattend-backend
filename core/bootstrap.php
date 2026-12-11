<?php
// core/bootstrap.php
// Included by every file in api/. Keeps CORS, error handling and the
// three core helpers in one place instead of repeating them seven times.

// --- CORS HEADERS ---
// Allow any origin (for development). For production, replace * with your domain.
header('Access-Control-Allow-Origin: *');
// Allow common headers sent by Flutter Web and browsers
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
// Allow all common HTTP methods
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
// Cache the preflight response to reduce network traffic
header('Access-Control-Max-Age: 86400');

// Handle the browser's pre-flight OPTIONS request immediately
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// --- CORE INCLUDES ---
require_once __DIR__ . '/Response.php';
require_once __DIR__ . '/Request.php';
require_once __DIR__ . '/Auth.php';
require_once __DIR__ . '/Notifier.php';
require_once __DIR__ . '/ParentService.php';

// --- GLOBAL ERROR HANDLER ---
// Ensures any uncaught exceptions return a clean JSON response instead of HTML
set_exception_handler(function (Throwable $e) {
    // Log the error for debugging
    error_log("Uncaught Exception: " . $e->getMessage() . " in " . $e->getFile() . " on line " . $e->getLine());
    
    // Return a JSON error to the client
    Response::error('Server error: ' . $e->getMessage(), 500);
});