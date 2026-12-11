<?php
require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/../controllers/NotificationController.php';

$action = $_GET['action'] ?? $_POST['action'] ?? '';

switch ($action) {
    case 'list':
        NotificationController::index();
        break;
    case 'unread_count':
        NotificationController::unreadCount();
        break;
    case 'mark_read':
        NotificationController::markRead(); // POST body: notification_id
        break;
    case 'mark_all_read':
        NotificationController::markAllRead();
        break;
    default:
        Response::error(
            'Unknown action "' . $action . '". Expected one of: list, unread_count, mark_read, mark_all_read.',
            404
        );
}
