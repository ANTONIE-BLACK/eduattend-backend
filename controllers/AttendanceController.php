<?php
require_once __DIR__ . '/../core/Request.php';

class AttendanceController
{
    private const STATUSES = ['present', 'absent', 'late', 'excused'];

    /**
     * POST attendance.php?action=mark
     * Body: { "attendance": [ {student_id, class_id, date, status}, ... ] }
     * Marking the same student on the same date again updates the existing record.
     */
    public static function mark(): void
    {
        $me = Auth::requireRole(['teacher', 'principal']);
        $body = Request::body();

        $records = $body['attendance'] ?? null;
        if (!is_array($records) || empty($records)) {
            Response::error('No attendance records were supplied.');
        }
        if (count($records) > 500) {
            Response::error('Too many records in one request (maximum 500).');
        }

        $today = date('Y-m-d');
        $clean = [];
        foreach ($records as $i => $r) {
            $n = $i + 1;
            $studentId = (int)($r['student_id'] ?? 0);
            $classId   = (int)($r['class_id'] ?? 0);
            $date      = (string)($r['date'] ?? '');
            $status    = strtolower((string)($r['status'] ?? ''));

            if ($studentId <= 0 || $classId <= 0) {
                Response::error("Record $n: student_id and class_id are required.");
            }
            $d = DateTime::createFromFormat('Y-m-d', $date);
            if (!$d || $d->format('Y-m-d') !== $date) {
                Response::error("Record $n: date must be in YYYY-MM-DD format.");
            }
            if ($date > $today) {
                Response::error("Record $n: attendance cannot be marked for a future date.");
            }
            if (!in_array($status, self::STATUSES, true)) {
                Response::error("Record $n: status must be one of " . implode(', ', self::STATUSES) . '.');
            }

            $clean[] = [$studentId, $classId, $date, $status];
        }

        $markedBy = (int)($me['staff_id'] ?? 0) ?: null;
        $pdo = getDbConnection();

        $alerts = [];
        $pdo->beginTransaction();
        try {
            $prevStmt = $pdo->prepare('SELECT status FROM attendance WHERE student_id = :sid AND attendance_date = :d');
            $stmt = $pdo->prepare(
                'INSERT INTO attendance (student_id, class_id, attendance_date, status, marked_by)
                 VALUES (:student_id, :class_id, :attendance_date, :status, :marked_by)
                 ON DUPLICATE KEY UPDATE
                    class_id  = VALUES(class_id),
                    status    = VALUES(status),
                    marked_by = VALUES(marked_by)'
            );
            foreach ($clean as [$studentId, $classId, $date, $status]) {
                // Only alert parents when the status actually changes to absent/late,
                // so re-saving the same register doesn't send duplicates.
                $prevStmt->execute(['sid' => $studentId, 'd' => $date]);
                $prev = $prevStmt->fetchColumn();
                if (in_array($status, ['absent', 'late'], true) && $prev !== $status) {
                    $alerts[] = ['student_id' => $studentId, 'status' => $status, 'date' => $date];
                }
                $stmt->execute([
                    'student_id'      => $studentId,
                    'class_id'        => $classId,
                    'attendance_date' => $date,
                    'status'          => $status,
                    'marked_by'       => $markedBy,
                ]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Response::error('Could not save attendance: ' . $e->getMessage(), 500);
        }

        if ($alerts) {
            Notifier::attendanceAlerts($pdo, $alerts, (int)$me['user_id']);
        }

        Response::success(['saved_count' => count($clean)], 'Attendance saved successfully.');
    }

    /** GET attendance.php?action=get&class_id=6&date=2026-10-08 */
    public static function get(): void
    {
        Auth::requireAuth();

        $classId = (int)($_GET['class_id'] ?? 0);
        $date    = (string)($_GET['date'] ?? date('Y-m-d'));
        if ($classId <= 0) {
            Response::error('class_id is required.');
        }
        $d = DateTime::createFromFormat('Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) {
            Response::error('date must be in YYYY-MM-DD format.');
        }

        $pdo = getDbConnection();
        $stmt = $pdo->prepare(
            'SELECT a.id, a.student_id, a.class_id, a.attendance_date AS date, a.status,
                    s.first_name, s.last_name, s.admission_number
             FROM attendance a
             JOIN students s ON s.id = a.student_id
             WHERE a.class_id = :class_id AND a.attendance_date = :date
             ORDER BY s.first_name, s.last_name'
        );
        $stmt->execute(['class_id' => $classId, 'date' => $date]);
        $rows = $stmt->fetchAll();

        Response::success(['attendance' => $rows, 'records' => $rows]);
    }
}