<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/Response.php';

class Auth
{
    public static function hashPassword(string $plain): string
    {
        return password_hash($plain, PASSWORD_BCRYPT);
    }

    public static function verifyPassword(string $plain, string $hash): bool
    {
        return password_verify($plain, $hash);
    }

    /** Creates a 30-day bearer token for a logged-in user. */
    public static function issueToken(int $userId): string
    {
        $pdo = getDbConnection();
        $token = bin2hex(random_bytes(32));
        $stmt = $pdo->prepare(
            'INSERT INTO auth_tokens (user_id, token, expires_at)
             VALUES (:uid, :token, DATE_ADD(NOW(), INTERVAL 30 DAY))'
        );
        $stmt->execute(['uid' => $userId, 'token' => $token]);
        return $token;
    }

    /** @return array<string,mixed>|null */
    public static function currentUser(): ?array
    {
        $headers = function_exists('getallheaders') ? getallheaders() : [];
        $authHeader = $headers['Authorization'] ?? $headers['authorization'] ?? '';
        if (!preg_match('/Bearer\s+(.+)/i', (string)$authHeader, $m)) {
            return null;
        }
        $token = trim($m[1]);
        $pdo = getDbConnection();
        $stmt = $pdo->prepare(
            'SELECT u.user_id, u.staff_id, u.parent_id, u.username, u.role, u.is_first_login
             FROM auth_tokens t
             JOIN users u ON u.user_id = t.user_id
             WHERE t.token = :token AND t.expires_at > NOW()'
        );
        $stmt->execute(['token' => $token]);
        $user = $stmt->fetch();
        return $user ?: null;
    }

    /**
     * Aborts the request with 401 if there is no valid token.
     * Parent accounts are refused unless $allowParent is true, so adding the
     * parent role cannot expose staff-only endpoints to parents.
     */
    public static function requireAuth(bool $allowParent = false): array
    {
        $user = self::currentUser();
        if (!$user) {
            Response::error('Unauthorized. Please log in again.', 401);
        }
        if (!$allowParent && $user['role'] === 'parent') {
            Response::error('You do not have permission to perform this action.', 403);
        }
        return $user;
    }

    /** Aborts with 401/403 unless the caller's role is in $allowedRoles. */
    public static function requireRole(array $allowedRoles): array
    {
        $user = self::requireAuth(in_array('parent', $allowedRoles, true));
        if (!in_array($user['role'], $allowedRoles, true)) {
            Response::error('You do not have permission to perform this action.', 403);
        }
        return $user;
    }

    public static function revokeToken(): void
    {
        $headers = function_exists('getallheaders') ? getallheaders() : [];
        $authHeader = $headers['Authorization'] ?? $headers['authorization'] ?? '';
        if (preg_match('/Bearer\s+(.+)/i', (string)$authHeader, $m)) {
            $pdo = getDbConnection();
            $pdo->prepare('DELETE FROM auth_tokens WHERE token = :token')
                ->execute(['token' => trim($m[1])]);
        }
    }
}
