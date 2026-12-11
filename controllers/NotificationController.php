<?php
require_once __DIR__ . '/../core/Request.php';

class NotificationController
{
    /** GET /notifications — notifications for the logged-in user */
    public static function index(): void
    {
        $me = Auth::requireAuth(true);
        $pdo = getDbConnection();
        $stmt = $pdo->prepare(
            'SELECT n.*, su.username AS sender_username
             FROM notifications n
             LEFT JOIN users su ON su.user_id = n.sender_id
             WHERE n.user_id = :uid
             ORDER BY n.created_at DESC'
        );
        $stmt->execute(['uid' => $me['user_id']]);
        Response::success(['notifications' => $stmt->fetchAll()]);
    }

    /** GET /notifications/unread-count */
    public static function unreadCount(): void
    {
        $me = Auth::requireAuth(true);
        $pdo = getDbConnection();
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) AS c FROM notifications WHERE user_id = :uid AND is_read = 0'
        );
        $stmt->execute(['uid' => $me['user_id']]);
        Response::success(['count' => (int)$stmt->fetch()['c']]);
    }

    /** POST /notifications/read — {notification_id} */
    public static function markRead(): void
    {
        $me = Auth::requireAuth(true);
        $body = Request::body();
        $id = (int)($body['notification_id'] ?? 0);
        $pdo = getDbConnection();
        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE id = :id AND user_id = :uid')
            ->execute(['id' => $id, 'uid' => $me['user_id']]);
        Response::success([]);
    }

    /** POST /notifications/read-all */
    public static function markAllRead(): void
    {
        $me = Auth::requireAuth(true);
        $pdo = getDbConnection();
        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = :uid AND is_read = 0')
            ->execute(['uid' => $me['user_id']]);
        Response::success([]);
    }
}
