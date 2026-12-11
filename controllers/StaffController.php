<?php
// backend/controllers/StaffController.php
require_once __DIR__ . '/../core/Request.php';

class StaffController
{
    /** GET /staff?role=teacher|bursar|principal (any logged-in user) */
    public static function index(): void
    {
        Auth::requireAuth();
        $role = $_GET['role'] ?? null;
        $pdo = getDbConnection();

        $sql = 'SELECT s.*,
                       (SELECT COUNT(*) FROM classes c WHERE c.teacher_id = s.id) AS class_count,
                       (SELECT u.is_first_login FROM users u WHERE u.staff_id = s.id) AS is_first_login
                FROM staff s';
        $params = [];
        if ($role) {
            $sql .= ' WHERE s.role = :role';
            $params['role'] = $role;
        }
        $sql .= ' ORDER BY s.first_name, s.last_name';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $staffList = $stmt->fetchAll();

        foreach ($staffList as &$row) {
            if ($row['role'] === 'teacher') {
                $cstmt = $pdo->prepare(
                    'SELECT id, class_name, class_stream, class_code FROM classes WHERE teacher_id = :id'
                );
                $cstmt->execute(['id' => $row['id']]);
                $row['assigned_classes'] = $cstmt->fetchAll();
            } else {
                $row['assigned_classes'] = [];
            }
        }
        unset($row);

        Response::success(['staff' => $staffList]);
    }

    /** GET /staff/show?id=5 */
    public static function show(): void
    {
        Auth::requireAuth();
        $id = (int)($_GET['id'] ?? 0);
        $pdo = getDbConnection();
        $stmt = $pdo->prepare('SELECT * FROM staff WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $staff = $stmt->fetch();
        if (!$staff) {
            Response::error('Staff member not found.', 404);
        }
        Response::success(['staff' => $staff]);
    }

    /**
     * POST /staff — register a teacher or bursar (principal only)
     * Accepts pre-validated data from api/staff.php (preferred),
     * or falls back to reading the raw body and re-validating.
     */
    public static function store(?array $cleanData = null): void
    {
        Auth::requireRole(['principal']);

        // ── 1. Get validated data or fallback ──
        if ($cleanData === null) {
            $body = Request::body();
            if (!is_array($body) || empty($body)) {
                $body = $_POST;
            }
            // Basic re-validation (defense in depth)
            foreach (['first_name', 'last_name', 'email', 'phone', 'role'] as $field) {
                if (empty($body[$field])) {
                    Response::error("Field '$field' is required.", 400);
                }
            }
            if (!filter_var($body['email'], FILTER_VALIDATE_EMAIL)) {
                Response::error('Invalid email address.', 400);
            }
            if (!in_array($body['role'], ['teacher', 'bursar'], true)) {
                Response::error('Role must be teacher or bursar.', 400);
            }
            $cleanData = [
                'first_name'      => strip_tags(trim($body['first_name'])),
                'last_name'       => strip_tags(trim($body['last_name'])),
                'email'           => strtolower(trim($body['email'])),
                'phone'           => trim($body['phone']),
                'role'            => $body['role'],
                'gender'          => $body['gender'] ?? null,
                'address'         => isset($body['address']) ? strip_tags(trim($body['address'])) : null,
                'date_of_birth'   => $body['date_of_birth'] ?? null,
                'qualification'   => isset($body['qualification']) ? strip_tags(trim($body['qualification'])) : null,
                'specialization'  => isset($body['specialization']) ? strip_tags(trim($body['specialization'])) : null,
                'hire_date'       => $body['hire_date'] ?? null,
            ];
        }

        // ── 2. Defense in depth ──
        if (empty($cleanData['first_name']) || empty($cleanData['last_name'])) {
            Response::error('First and last name are required.', 400);
        }
        if (empty($cleanData['email']) || !filter_var($cleanData['email'], FILTER_VALIDATE_EMAIL)) {
            Response::error('Invalid email address.', 400);
        }
        if (!in_array($cleanData['role'], ['teacher', 'bursar'], true)) {
            Response::error('Role must be teacher or bursar.', 400);
        }

        $pdo = getDbConnection();

        // ── 3. Check for duplicate email ──
        $check = $pdo->prepare('SELECT id FROM staff WHERE email = :email');
        $check->execute(['email' => $cleanData['email']]);
        if ($check->fetch()) {
            Response::error('A staff member with that email already exists.', 400);
        }

        // ── 4. Enforce max bursars ──
        if ($cleanData['role'] === 'bursar') {
            $count = (int)$pdo->query("SELECT COUNT(*) AS c FROM staff WHERE role = 'bursar'")->fetch()['c'];
            if ($count >= 2) {
                Response::error('Cannot add more than 2 bursars. Current count: ' . $count . '.', 400);
            }
        }

        // ── 5. Generate unique staff number ──
        $staffNumber = self::generateStaffNumber($pdo);

        // ── 6. Insert inside a transaction ──
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO staff (first_name, last_name, email, phone, role, gender, address,
                    date_of_birth, qualification, specialization, hire_date, staff_number, max_classes)
                 VALUES (:first_name, :last_name, :email, :phone, :role, :gender, :address,
                    :date_of_birth, :qualification, :specialization, :hire_date, :staff_number, :max_classes)'
            );
            $stmt->execute([
                'first_name'      => $cleanData['first_name'],
                'last_name'       => $cleanData['last_name'],
                'email'           => $cleanData['email'],
                'phone'           => $cleanData['phone'],
                'role'            => $cleanData['role'],
                'gender'          => $cleanData['gender'] ?? null,
                'address'         => $cleanData['address'] ?? null,
                'date_of_birth'   => $cleanData['date_of_birth'] ?? null,
                'qualification'   => $cleanData['qualification'] ?? null,
                'specialization'  => $cleanData['specialization'] ?? null,
                'hire_date'       => $cleanData['hire_date'] ?? null,
                'staff_number'    => $staffNumber,
                'max_classes'     => 4,
            ]);
            $staffId = (int)$pdo->lastInsertId();

            // Generate username: firstname.staffid (safe characters only)
            $safeFirstName = strtolower(preg_replace('/[^a-zA-Z]/', '', $cleanData['first_name']));
            $username = $safeFirstName . '.' . $staffId;
            $defaultPassword = '012345';

            $pdo->prepare(
                'INSERT INTO users (staff_id, username, password_hash, role, is_first_login)
                 VALUES (:staff_id, :username, :hash, :role, 1)'
            )->execute([
                'staff_id' => $staffId,
                'username' => $username,
                'hash'     => Auth::hashPassword($defaultPassword),
                'role'     => $cleanData['role'],
            ]);

            $pdo->commit();

            Response::success([
                'staff_details' => [
                    'first_name' => $cleanData['first_name'],
                    'last_name'  => $cleanData['last_name'],
                    'email'      => $cleanData['email'],
                ],
                'staff_id'         => $staffId,
                'username'         => $username,
                'default_password' => $defaultPassword,
            ], 'Staff registered successfully.');

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Response::error('Registration failed: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Generate a unique staff number, retrying up to 5 times on collision.
     * Format: STF-XXXXXX (e.g. STF-000482).
     */
    private static function generateStaffNumber(PDO $pdo): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $candidate = 'STF-' . str_pad((string)random_int(1, 999999), 6, '0', STR_PAD_LEFT);
            $check = $pdo->prepare('SELECT 1 FROM staff WHERE staff_number = :n');
            $check->execute(['n' => $candidate]);
            if (!$check->fetchColumn()) {
                return $candidate;
            }
        }
        // Extreme fallback: use timestamp
        return 'STF-' . substr((string)time(), -6);
    }
}