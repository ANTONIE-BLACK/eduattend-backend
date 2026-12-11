<?php
require_once __DIR__ . '/../core/Request.php';

class AuthController
{
    /** POST /auth/login — {username, password} */
    public static function login(): void
    {
        $body = Request::body();
        $username = trim((string)($body['username'] ?? ''));
        $password = (string)($body['password'] ?? '');
        if ($username === '' || $password === '') {
            Response::error('Username and password are required.');
        }

        $pdo = getDbConnection();
        $stmt = $pdo->prepare(
            'SELECT u.user_id, u.staff_id, u.parent_id, u.username, u.password_hash, u.role, u.is_first_login,
                    COALESCE(s.first_name, p.first_name) AS first_name,
                    COALESCE(s.last_name,  p.last_name)  AS last_name,
                    COALESCE(s.email, p.email) AS email,
                    COALESCE(s.phone, p.phone) AS phone,
                    s.staff_number
             FROM users u
             LEFT JOIN staff   s ON s.id = u.staff_id
             LEFT JOIN parents p ON p.id = u.parent_id
             WHERE u.username = :username
               AND (s.id IS NOT NULL OR p.id IS NOT NULL)
               AND (s.id IS NULL OR s.status = "active")
               AND (p.id IS NULL OR p.status = "active")'
        );
        $stmt->execute(['username' => $username]);
        $user = $stmt->fetch();

        if (!$user || !Auth::verifyPassword($password, $user['password_hash'])) {
            Response::error('Invalid username or password.', 401);
        }

        $token = Auth::issueToken((int)$user['user_id']);
        $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE user_id = :id')
            ->execute(['id' => $user['user_id']]);

        unset($user['password_hash']);
        Response::success([
            'token' => $token,
            'requires_password_change' => (bool)$user['is_first_login'],
            'user' => $user,
        ]);
    }

    /** POST /auth/change-password — {old_password?, new_password} (requires auth) */
    public static function changePassword(): void
    {
        $me = Auth::requireAuth(true);
        $body = Request::body();
        $newPassword = (string)($body['new_password'] ?? '');
        $oldPassword = $body['old_password'] ?? null;

        if (strlen($newPassword) < 6) {
            Response::error('Password must be at least 6 characters.');
        }

        $pdo = getDbConnection();

        if ($oldPassword !== null) {
            $row = $pdo->prepare('SELECT password_hash FROM users WHERE user_id = :id');
            $row->execute(['id' => $me['user_id']]);
            $current = $row->fetch();
            if (!$current || !Auth::verifyPassword((string)$oldPassword, $current['password_hash'])) {
                Response::error('Current password is incorrect.', 401);
            }
        }

        $pdo->prepare('UPDATE users SET password_hash = :hash, is_first_login = 0 WHERE user_id = :id')
            ->execute(['hash' => Auth::hashPassword($newPassword), 'id' => $me['user_id']]);

        Response::success([], 'Password changed successfully.');
    }

    /** POST /auth/logout — revokes the bearer token (requires auth) */
    public static function logout(): void
    {
        Auth::requireAuth(true);
        Auth::revokeToken();
        Response::success([], 'Logged out.');
    }
}
