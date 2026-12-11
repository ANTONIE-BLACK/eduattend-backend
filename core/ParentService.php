<?php
// Parent records, student links and parent login accounts.

class ParentService
{
    public const RELATIONSHIPS = ['Mother', 'Father', 'Guardian', 'Other'];

    /** "Mary Jane Moyo" -> ["Mary Jane", "Moyo"] */
    public static function splitName(string $full): array
    {
        $full = trim((string)preg_replace('/\s+/', ' ', $full));
        if ($full === '') {
            return ['Parent', ''];
        }
        $parts = explode(' ', $full);
        if (count($parts) === 1) {
            return [$parts[0], ''];
        }
        $last = array_pop($parts);
        return [implode(' ', $parts), $last];
    }

    public static function normalizePhone(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }
        $p = (string)preg_replace('/[^0-9+]/', '', $phone);
        return $p === '' ? null : $p;
    }

    public static function normalizeEmail(?string $email): ?string
    {
        $e = strtolower(trim((string)$email));
        return $e === '' ? null : $e;
    }

    /**
     * Finds an existing parent by phone or email (so siblings share one
     * parent), otherwise creates one.
     * @param array{name?:string,phone?:?string,email?:?string,address?:?string} $d
     * @return array{0:int,1:bool} [parent_id, created]
     */
    public static function findOrCreate(PDO $pdo, array $d): array
    {
        $phone = self::normalizePhone($d['phone'] ?? null);
        $email = self::normalizeEmail($d['email'] ?? null);

        $conds = [];
        $params = [];
        if ($phone !== null) {
            $conds[] = 'phone = :phone';
            $params['phone'] = $phone;
        }
        if ($email !== null) {
            $conds[] = 'email = :email';
            $params['email'] = $email;
        }
        if ($conds) {
            $stmt = $pdo->prepare(
                'SELECT id FROM parents WHERE (' . implode(' OR ', $conds) . ') AND status = "active" ORDER BY id LIMIT 1'
            );
            $stmt->execute($params);
            $id = $stmt->fetchColumn();
            if ($id !== false) {
                return [(int)$id, false];
            }
        }

        [$first, $last] = self::splitName((string)($d['name'] ?? ''));
        $pdo->prepare(
            'INSERT INTO parents (first_name, last_name, email, phone, address)
             VALUES (:fn, :ln, :email, :phone, :address)'
        )->execute([
            'fn'      => $first,
            'ln'      => $last,
            'email'   => $email,
            'phone'   => $phone,
            'address' => $d['address'] ?? null,
        ]);
        return [(int)$pdo->lastInsertId(), true];
    }

    public static function linkToStudent(PDO $pdo, int $studentId, int $parentId, string $relationship = 'Guardian', bool $primary = false): void
    {
        if (!in_array($relationship, self::RELATIONSHIPS, true)) {
            $relationship = 'Guardian';
        }
        $pdo->prepare(
            'INSERT INTO student_parents (student_id, parent_id, relationship, is_primary)
             VALUES (:sid, :pid, :rel, :prim)
             ON DUPLICATE KEY UPDATE relationship = VALUES(relationship)'
        )->execute(['sid' => $studentId, 'pid' => $parentId, 'rel' => $relationship, 'prim' => $primary ? 1 : 0]);
    }

    /**
     * Makes sure the parent has a login. The username is the parent's email,
     * or phone number if there is no usable email. A random temporary
     * password is generated and returned ONCE — it is never stored in plain
     * text. The parent must change it at first login.
     *
     * @return array{status:string,username?:string,temporary_password?:string}
     *   status: created | exists | no_identifier | username_taken
     */
    public static function ensureAccount(PDO $pdo, int $parentId): array
    {
        $stmt = $pdo->prepare('SELECT username FROM users WHERE parent_id = :id');
        $stmt->execute(['id' => $parentId]);
        $existing = $stmt->fetchColumn();
        if ($existing !== false) {
            return ['status' => 'exists', 'username' => (string)$existing];
        }

        $stmt = $pdo->prepare('SELECT email, phone FROM parents WHERE id = :id');
        $stmt->execute(['id' => $parentId]);
        $p = $stmt->fetch();
        if (!$p) {
            return ['status' => 'no_identifier'];
        }

        $candidates = array_values(array_filter([
            self::normalizeEmail($p['email']),
            self::normalizePhone($p['phone']),
        ]));
        if (!$candidates) {
            return ['status' => 'no_identifier'];
        }

        $check = $pdo->prepare('SELECT 1 FROM users WHERE username = :u');
        foreach ($candidates as $username) {
            $check->execute(['u' => $username]);
            if ($check->fetchColumn()) {
                continue;
            }
            $temp = self::tempPassword();
            $pdo->prepare(
                'INSERT INTO users (staff_id, parent_id, username, password_hash, role, is_first_login)
                 VALUES (NULL, :pid, :u, :h, "parent", 1)'
            )->execute(['pid' => $parentId, 'u' => $username, 'h' => Auth::hashPassword($temp)]);
            return ['status' => 'created', 'username' => $username, 'temporary_password' => $temp];
        }
        return ['status' => 'username_taken'];
    }

    /**
     * Sets a new temporary password (forcing a change at next login) and
     * signs the parent out everywhere. Creates the account if missing.
     * @return array{status:string,username?:string,temporary_password?:string}
     */
    public static function resetPassword(PDO $pdo, int $parentId): array
    {
        $stmt = $pdo->prepare('SELECT user_id, username FROM users WHERE parent_id = :id');
        $stmt->execute(['id' => $parentId]);
        $u = $stmt->fetch();
        if (!$u) {
            return self::ensureAccount($pdo, $parentId);
        }
        $temp = self::tempPassword();
        $pdo->prepare('UPDATE users SET password_hash = :h, is_first_login = 1 WHERE user_id = :id')
            ->execute(['h' => Auth::hashPassword($temp), 'id' => $u['user_id']]);
        $pdo->prepare('DELETE FROM auth_tokens WHERE user_id = :id')->execute(['id' => $u['user_id']]);
        return ['status' => 'reset', 'username' => $u['username'], 'temporary_password' => $temp];
    }

    private static function tempPassword(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789'; // no 0/O/1/l/I
        $out = '';
        for ($i = 0; $i < 8; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return $out;
    }
}
