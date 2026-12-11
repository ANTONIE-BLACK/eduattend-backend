<?php
require_once __DIR__ . '/../core/Request.php';

class ProfileController
{
    /** PUT /profile — {first_name, last_name, email?, phone?} (requires auth) */
    public static function update(): void
    {
        $me = Auth::requireAuth(true);
        $body = Request::body();

        if (empty($body['first_name']) || empty($body['last_name'])) {
            Response::error('First and last name are required.');
        }

        $pdo = getDbConnection();

        if ($me['role'] === 'parent') {
            $pdo->prepare(
                'UPDATE parents SET first_name = :fn, last_name = :ln, email = :email, phone = :phone
                 WHERE id = :id'
            )->execute([
                'fn' => $body['first_name'],
                'ln' => $body['last_name'],
                'email' => ParentService::normalizeEmail($body['email'] ?? null),
                'phone' => ParentService::normalizePhone($body['phone'] ?? null),
                'id' => $me['parent_id'],
            ]);
            Response::success([], 'Profile updated successfully.');
        }

        $pdo->prepare(
            'UPDATE staff SET first_name = :fn, last_name = :ln, email = :email, phone = :phone
             WHERE id = :id'
        )->execute([
            'fn' => $body['first_name'],
            'ln' => $body['last_name'],
            'email' => $body['email'] ?? null,
            'phone' => $body['phone'] ?? null,
            'id' => $me['staff_id'],
        ]);

        Response::success([], 'Profile updated successfully.');
    }
}
