<?php
// backend/controllers/StudentController.php

class StudentController
{
    /**
     * GET ?action=list  |  ?action=get_all
     */
    public static function index(): void
    {
        try {
            $db = self::db();

            $sql = "SELECT
                        s.*,
                        c.class_name AS class_name
                    FROM students s
                    LEFT JOIN classes c ON c.id = s.class_id
                    ORDER BY s.id DESC";

            $stmt = $db->prepare($sql);
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // ✅ Fix: Wrap in 'students' key so JSON is {"success": true, "students": [...]}
            self::ok(['students' => $rows], 'Students fetched successfully');
        } catch (Throwable $e) {
            self::err('Failed to fetch students: ' . $e->getMessage(), 500);
        }
    }

    /**
     * GET ?action=show&id=123
     */
    public static function show(): void
    {
        try {
            $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
            if ($id <= 0) {
                self::err('A valid student id is required', 400);
                return;
            }

            $db   = self::db();
            $stmt = $db->prepare(
                "SELECT s.*, c.class_name AS class_name
                 FROM students s
                 LEFT JOIN classes c ON c.id = s.class_id
                 WHERE s.id = :id
                 LIMIT 1"
            );
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                self::err('Student not found', 404);
                return;
            }

            // ✅ Fix: Wrap in 'student' key
            self::ok(['student' => $row], 'Student fetched successfully');
        } catch (Throwable $e) {
            self::err('Failed to fetch student: ' . $e->getMessage(), 500);
        }
    }

    /**
     * POST ?action=register
     */
    public static function store($data = null): void
    {
        try {
            if (!is_array($data)) {
                $data = $_POST;
            }

            // Sanity re-check
            foreach (['first_name', 'last_name', 'class_id'] as $required) {
                if (empty($data[$required])) {
                    self::err("Missing required field: {$required}", 400);
                    return;
                }
            }

            $db = self::db();

            // Verify class exists
            $check = $db->prepare("SELECT id FROM classes WHERE id = :id LIMIT 1");
            $check->execute([':id' => (int)$data['class_id']]);
            if (!$check->fetchColumn()) {
                self::err('Selected class does not exist', 400);
                return;
            }

            // ── Generate admission_number ──
            // If your table auto-generates this, you can remove this block.
            // Otherwise, we generate one like "STU-008001".
            $admissionNumber = self::generateAdmissionNumber($db);

            // ── Check if registered_by column exists ──
            $columns = self::getTableColumns($db, 'students');
            $hasRegisteredBy = in_array('registered_by', $columns, true);
            
            $registrarId = null;
            if ($hasRegisteredBy) {
                $registrarId = self::resolveRegistrarId($db);
                if ($registrarId === null) {
                    self::err('No staff member available to record as registrar.', 500);
                    return;
                }
            }

            // ── Build the Insert Query Dynamically ──
            $sql = "INSERT INTO students
                        (admission_number, first_name, last_name, class_id, email, phone, gender,
                         date_of_birth, enrollment_date, address,
                         parent_name, parent_phone, parent_email, created_at";
            
            $params = [
                ':admission_number' => $admissionNumber,
                ':first_name'       => $data['first_name'],
                ':last_name'        => $data['last_name'],
                ':class_id'         => (int)$data['class_id'],
                ':email'            => $data['email']           ?? null,
                ':phone'            => $data['phone']           ?? null,
                ':gender'           => $data['gender']          ?? null,
                ':date_of_birth'    => $data['date_of_birth']   ?? null,
                ':enrollment_date'  => $data['enrollment_date'] ?? null,
                ':address'          => $data['address']         ?? null,
                ':parent_name'      => $data['parent_name']     ?? null,
                ':parent_phone'     => $data['parent_phone']    ?? null,
                ':parent_email'     => $data['parent_email']    ?? null,
            ];

            if ($hasRegisteredBy) {
                $sql .= ", registered_by";
                $params[':registered_by'] = $registrarId;
            }
            $sql .= ") VALUES (
                        :admission_number, :first_name, :last_name, :class_id, :email, :phone, :gender,
                        :date_of_birth, :enrollment_date, :address,
                        :parent_name, :parent_phone, :parent_email, NOW()";
            
            if ($hasRegisteredBy) {
                $sql .= ", :registered_by";
            }
            $sql .= ")";

            $stmt = $db->prepare($sql);
            $stmt->execute($params);

            $newId = (int)$db->lastInsertId();

            // Link the parent (creates the parent record + login if needed) and
            // send the welcome notification. A failure here never undoes the
            // student registration; it is reported in the 'parent' key instead.
            $parentResult = self::linkParent($db, $newId, $data, $admissionNumber);

            self::ok(
                [
                    'student' => array_merge($data, [
                        'id'               => $newId,
                        'admission_number' => $admissionNumber,
                        'registered_by'    => $registrarId,
                    ]),
                    'parent' => $parentResult,
                ],
                'Student registered successfully'
            );
        } catch (Throwable $e) {
            self::err('Failed to register student: ' . $e->getMessage(), 500);
        }
    }

    // ═══════════════════════════════════════════════════════════
    // PRIVATE HELPERS
    // ═══════════════════════════════════════════════════════════

    /**
     * Creates/finds the parent, links them to the student, makes sure they
     * have a login, then notifies them. Returns null when no parent details
     * were given. The temporary password is returned once so staff can hand
     * it to the parent.
     */
    private static function linkParent(PDO $db, int $studentId, array $data, string $admissionNumber): ?array
    {
        $name  = trim((string)($data['parent_name'] ?? ''));
        $phone = $data['parent_phone'] ?? null;
        $email = $data['parent_email'] ?? null;
        if ($name === '' && !$phone && !$email) {
            return null;
        }

        try {
            $db->beginTransaction();
            [$parentId, $created] = ParentService::findOrCreate($db, [
                'name' => $name, 'phone' => $phone, 'email' => $email,
                'address' => $data['address'] ?? null,
            ]);
            ParentService::linkToStudent(
                $db, $studentId, $parentId,
                (string)($data['parent_relationship'] ?? 'Guardian'), true
            );
            $account = ParentService::ensureAccount($db, $parentId);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['linked' => false, 'error' => 'Student saved, but the parent could not be linked: ' . $e->getMessage()];
        }

        if (in_array($account['status'], ['created', 'exists'], true)) {
            $c = $db->prepare('SELECT class_name, class_stream FROM classes WHERE id = :id');
            $c->execute(['id' => (int)$data['class_id']]);
            $class = $c->fetch() ?: ['class_name' => 'class', 'class_stream' => null];
            $className = $class['class_name'] . (!empty($class['class_stream']) ? ' - ' . $class['class_stream'] : '');

            $me = Auth::currentUser();
            Notifier::studentRegistered(
                $db, $studentId, trim($data['first_name'] . ' ' . $data['last_name']),
                $className, $admissionNumber, $me ? (int)$me['user_id'] : null
            );
        }

        return [
            'linked'      => true,
            'parent_id'   => $parentId,
            'is_new'      => $created,
            'account'     => $account,   // status + username (+ temporary_password if just created)
        ];
    }

    private static function generateAdmissionNumber(PDO $db): string
    {
        try {
            // Find the highest existing STU-XXXXXX number
            $stmt = $db->query("SELECT admission_number FROM students WHERE admission_number LIKE 'STU-%' ORDER BY id DESC LIMIT 1");
            $last = $stmt->fetchColumn();
            
            if ($last && preg_match('/STU-(\d+)/', $last, $matches)) {
                $nextNum = (int)$matches[1] + 1;
            } else {
                $nextNum = 1; // Or set a baseline like 8001 if preferred
            }
            
            return 'STU-' . str_pad((string)$nextNum, 6, '0', STR_PAD_LEFT);
        } catch (Throwable $e) {
            // Fallback if query fails
            return 'STU-' . date('ymdHis');
        }
    }

    private static function getTableColumns(PDO $db, string $table): array
    {
        try {
            $stmt = $db->query("SHOW COLUMNS FROM `{$table}`");
            return $stmt->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            return [];
        }
    }

    private static function resolveRegistrarId(PDO $db): ?int
    {
        $me = Auth::currentUser();
        if ($me && !empty($me['staff_id']) && self::staffExists($db, (int)$me['staff_id'])) {
            return (int)$me['staff_id'];
        }

        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            @session_start();
        }
        if (!empty($_SESSION) && is_array($_SESSION)) {
            foreach (['staff_id', 'user_id', 'id', 'staffId', 'userId'] as $key) {
                if (!empty($_SESSION[$key]) && is_numeric($_SESSION[$key])) {
                    if (self::staffExists($db, (int)$_SESSION[$key])) {
                        return (int)$_SESSION[$key];
                    }
                }
            }
        }

        $override = $_POST['registered_by'] ?? null;
        if ($override !== null && is_numeric($override) && self::staffExists($db, (int)$override)) {
            return (int)$override;
        }

        try {
            $stmt = $db->query("SELECT id FROM staff ORDER BY id ASC LIMIT 1");
            $id   = $stmt->fetchColumn();
            if ($id !== false && $id !== null) {
                return (int)$id;
            }
        } catch (Throwable $e) {}

        return null;
    }

    private static function staffExists(PDO $db, int $id): bool
    {
        try {
            $stmt = $db->prepare("SELECT 1 FROM staff WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $id]);
            return (bool)$stmt->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }

    /** @return PDO */
    private static function db(): PDO
    {
        if (function_exists('getDB')) return getDB();
        if (function_exists('db'))    return db();

        if (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
            return $GLOBALS['pdo'];
        }
        if (isset($GLOBALS['db']) && $GLOBALS['db'] instanceof PDO) {
            return $GLOBALS['db'];
        }

        if (defined('DB_HOST') && defined('DB_NAME') && defined('DB_USER')) {
            $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
            return new PDO($dsn, DB_USER, defined('DB_PASS') ? DB_PASS : '', [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        }

        throw new RuntimeException('No database connection available to StudentController');
    }

    private static function ok($data, string $message = 'OK', int $code = 200): void
    {
        if (class_exists('Response') && method_exists('Response', 'success')) {
            Response::success($data, $message);
            return;
        }
        http_response_code($code);
        echo json_encode(['success' => true, 'message' => $message, 'data' => $data]);
    }

    private static function err(string $message, int $code = 400): void
    {
        if (class_exists('Response') && method_exists('Response', 'error')) {
            Response::error($message, $code);
            return;
        }
        http_response_code($code);
        echo json_encode(['success' => false, 'error' => $message, 'message' => $message]);
    }
}