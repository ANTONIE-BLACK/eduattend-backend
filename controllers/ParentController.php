<?php
require_once __DIR__ . '/../core/Request.php';

class ParentController
{
    // ════════════════════════════════════════════════════════════
    // PARENT-FACING (role = parent) — the Parent Screen
    // ════════════════════════════════════════════════════════════

    /** GET parents.php?action=children — the parent's children with a fee + attendance snapshot */
    public static function children(): void
    {
        $me  = Auth::requireRole(['parent']);
        $pdo = getDbConnection();

        $stmt = $pdo->prepare(
            'SELECT s.id, s.admission_number, s.first_name, s.last_name, s.gender, s.class_id,
                    c.class_name, c.class_stream, sp.relationship,
                    (SELECT COALESCE(SUM(p.amount), 0) FROM payments p WHERE p.student_id = s.id) AS total_paid,
                    (SELECT MAX(p.payment_date)        FROM payments p WHERE p.student_id = s.id) AS last_payment_date
             FROM student_parents sp
             JOIN students s      ON s.id = sp.student_id
             LEFT JOIN classes c  ON c.id = s.class_id
             WHERE sp.parent_id = :pid AND s.status = "active"
             ORDER BY s.first_name, s.last_name'
        );
        $stmt->execute(['pid' => (int)$me['parent_id']]);
        $children = $stmt->fetchAll();

        if ($children) {
            $ids = array_map(fn($c) => (int)$c['id'], $children);
            $in  = implode(',', array_fill(0, count($ids), '?'));
            $att = $pdo->prepare(
                "SELECT student_id,
                        SUM(status = 'present') AS present, SUM(status = 'absent')  AS absent,
                        SUM(status = 'late')    AS late,    SUM(status = 'excused') AS excused
                 FROM attendance
                 WHERE student_id IN ($in) AND attendance_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
                 GROUP BY student_id"
            );
            $att->execute($ids);
            $byStudent = [];
            foreach ($att->fetchAll() as $r) {
                $byStudent[(int)$r['student_id']] = [
                    'present' => (int)$r['present'], 'absent'  => (int)$r['absent'],
                    'late'    => (int)$r['late'],    'excused' => (int)$r['excused'],
                ];
            }
            foreach ($children as &$c) {
                $c['total_paid']         = (float)$c['total_paid'];
                $c['attendance_30_days'] = $byStudent[(int)$c['id']]
                    ?? ['present' => 0, 'absent' => 0, 'late' => 0, 'excused' => 0];
            }
            unset($c);
        }

        Response::success(['children' => $children]);
    }

    /** GET parents.php?action=payments&student_id=5 */
    public static function payments(): void
    {
        $me  = Auth::requireRole(['parent']);
        $pdo = getDbConnection();
        $studentId = (int)($_GET['student_id'] ?? 0);
        self::assertLinked($pdo, (int)$me['parent_id'], $studentId);

        $stmt = $pdo->prepare(
            'SELECT id, amount, payment_method, fee_type, term, academic_year, payment_date, reference, receipt_number
             FROM payments WHERE student_id = :sid
             ORDER BY payment_date DESC, id DESC LIMIT 200'
        );
        $stmt->execute(['sid' => $studentId]);
        $rows = $stmt->fetchAll();

        $total = 0.0;
        foreach ($rows as $r) {
            $total += (float)$r['amount'];
        }
        Response::success(['payments' => $rows, 'total_paid' => round($total, 2)]);
    }

    /** GET parents.php?action=attendance&student_id=5&from=YYYY-MM-DD&to=YYYY-MM-DD (default: last 30 days) */
    public static function attendance(): void
    {
        $me  = Auth::requireRole(['parent']);
        $pdo = getDbConnection();
        $studentId = (int)($_GET['student_id'] ?? 0);
        self::assertLinked($pdo, (int)$me['parent_id'], $studentId);

        $to   = (string)($_GET['to']   ?? date('Y-m-d'));
        $from = (string)($_GET['from'] ?? date('Y-m-d', strtotime('-30 days')));
        foreach ([$from, $to] as $d) {
            $dt = DateTime::createFromFormat('Y-m-d', $d);
            if (!$dt || $dt->format('Y-m-d') !== $d) {
                Response::error('from and to must be in YYYY-MM-DD format.');
            }
        }
        if ($to < $from) {
            Response::error('"to" must not be before "from".');
        }
        if ((strtotime($to) - strtotime($from)) > 366 * 86400) {
            Response::error('The date range cannot exceed one year.');
        }

        $stmt = $pdo->prepare(
            'SELECT attendance_date AS date, status
             FROM attendance
             WHERE student_id = :sid AND attendance_date BETWEEN :from AND :to
             ORDER BY attendance_date DESC'
        );
        $stmt->execute(['sid' => $studentId, 'from' => $from, 'to' => $to]);
        $rows = $stmt->fetchAll();

        $summary = ['present' => 0, 'absent' => 0, 'late' => 0, 'excused' => 0];
        foreach ($rows as $r) {
            $summary[$r['status']]++;
        }
        Response::success(['attendance' => $rows, 'summary' => $summary, 'from' => $from, 'to' => $to]);
    }

    private static function assertLinked(PDO $pdo, int $parentId, int $studentId): void
    {
        if ($studentId <= 0) {
            Response::error('A valid student_id is required.', 400);
        }
        $stmt = $pdo->prepare('SELECT 1 FROM student_parents WHERE parent_id = :p AND student_id = :s');
        $stmt->execute(['p' => $parentId, 's' => $studentId]);
        if (!$stmt->fetchColumn()) {
            Response::error('You are not linked to this student.', 403);
        }
    }

    // ════════════════════════════════════════════════════════════
    // STAFF-FACING — manage a student's parents
    // ════════════════════════════════════════════════════════════

    /** GET parents.php?action=list&student_id=5 (principal, bursar, teacher) */
    public static function listForStudent(): void
    {
        Auth::requireRole(['principal', 'bursar', 'teacher']);
        $studentId = (int)($_GET['student_id'] ?? 0);
        if ($studentId <= 0) {
            Response::error('A valid student_id is required.', 400);
        }

        $pdo  = getDbConnection();
        $stmt = $pdo->prepare(
            'SELECT p.id, p.first_name, p.last_name, p.email, p.phone, sp.relationship, sp.is_primary,
                    (u.user_id IS NOT NULL) AS has_account, u.username, u.is_first_login
             FROM student_parents sp
             JOIN parents p      ON p.id = sp.parent_id
             LEFT JOIN users u   ON u.parent_id = p.id
             WHERE sp.student_id = :sid
             ORDER BY sp.is_primary DESC, p.first_name'
        );
        $stmt->execute(['sid' => $studentId]);
        Response::success(['parents' => $stmt->fetchAll()]);
    }

    /**
     * POST parents.php?action=link (principal, bursar, teacher)
     * Body: { student_id, parent_name, parent_phone?, parent_email?, relationship? }
     * Adds a (second) parent/guardian to an existing student.
     */
    public static function link(): void
    {
        Auth::requireRole(['principal', 'bursar', 'teacher']);
        $body = Request::body();

        $studentId = (int)($body['student_id'] ?? 0);
        $name  = trim(strip_tags((string)($body['parent_name'] ?? $body['name'] ?? '')));
        $phone = trim((string)($body['parent_phone'] ?? $body['phone'] ?? ''));
        $email = trim((string)($body['parent_email'] ?? $body['email'] ?? ''));
        $rel   = ucfirst(strtolower(trim((string)($body['relationship'] ?? 'Guardian'))));

        if ($studentId <= 0) Response::error('A valid student_id is required.', 400);
        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            Response::error('Parent name must be between 2 and 100 characters.', 400);
        }
        if ($phone === '' && $email === '') {
            Response::error('Give a phone number or an email so the parent can log in.', 400);
        }
        if ($phone !== '' && !preg_match('/^[0-9\+\-\s]{10,15}$/', $phone)) {
            Response::error('Parent phone must be 10-15 digits.', 400);
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Response::error('Invalid parent email address.', 400);
        }
        if (!in_array($rel, ParentService::RELATIONSHIPS, true)) {
            $rel = 'Guardian';
        }

        $pdo = getDbConnection();
        $chk = $pdo->prepare('SELECT 1 FROM students WHERE id = :id');
        $chk->execute(['id' => $studentId]);
        if (!$chk->fetchColumn()) Response::error('Student not found.', 404);

        $pdo->beginTransaction();
        try {
            [$parentId, $created] = ParentService::findOrCreate($pdo, ['name' => $name, 'phone' => $phone, 'email' => $email]);
            $cnt = $pdo->prepare('SELECT COUNT(*) FROM student_parents WHERE student_id = :id');
            $cnt->execute(['id' => $studentId]);
            ParentService::linkToStudent($pdo, $studentId, $parentId, $rel, (int)$cnt->fetchColumn() === 0);
            $account = ParentService::ensureAccount($pdo, $parentId);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            Response::error('Could not link the parent: ' . $e->getMessage(), 500);
        }

        Response::success(['parent_id' => $parentId, 'is_new' => $created, 'account' => $account], 'Parent linked.');
    }

    /**
     * POST parents.php?action=reset_password (principal only)
     * Body: { parent_id }. Returns a new temporary password once.
     */
    public static function resetPassword(): void
    {
        Auth::requireRole(['principal']);
        $body = Request::body();
        $parentId = (int)($body['parent_id'] ?? 0);
        if ($parentId <= 0) Response::error('A valid parent_id is required.', 400);

        $pdo = getDbConnection();
        $chk = $pdo->prepare('SELECT 1 FROM parents WHERE id = :id');
        $chk->execute(['id' => $parentId]);
        if (!$chk->fetchColumn()) Response::error('Parent not found.', 404);

        $result = ParentService::resetPassword($pdo, $parentId);
        if (!isset($result['temporary_password'])) {
            Response::error('This parent has no email or phone to use as a username, or it is already taken.', 409);
        }
        Response::success(['account' => $result], 'Temporary password generated.');
    }
}
