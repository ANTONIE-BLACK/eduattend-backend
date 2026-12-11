<?php
require_once __DIR__ . '/../core/Request.php';

class ClassController
{
    /** GET /classes  or  GET /classes?unassigned=true */
    public static function index(): void
    {
        Auth::requireAuth();
        $pdo = getDbConnection();
        $sql = 'SELECT * FROM classes';
        if (($_GET['unassigned'] ?? '') === 'true') {
            $sql .= ' WHERE teacher_id IS NULL';
        }
        $sql .= ' ORDER BY class_name, class_stream';
        Response::success(['classes' => $pdo->query($sql)->fetchAll()]);
    }

    /** POST /classes/assign — {teacher_id, class_id} (principal only) */
    public static function assign(): void
    {
        Auth::requireRole(['principal']);
        $body = Request::body();
        $teacherId = (int)($body['teacher_id'] ?? 0);
        $classId = (int)($body['class_id'] ?? 0);
        if (!$teacherId || !$classId) {
            Response::error('teacher_id and class_id are required.');
        }

        $pdo = getDbConnection();
        $staffStmt = $pdo->prepare(
            'SELECT max_classes, (SELECT COUNT(*) FROM classes WHERE teacher_id = :id1) AS used
             FROM staff WHERE id = :id2 AND role = "teacher"'
        );
        $staffStmt->execute(['id1' => $teacherId, 'id2' => $teacherId]);
        $teacher = $staffStmt->fetch();
        if (!$teacher) {
            Response::error('Teacher not found.', 404);
        }
        if ((int)$teacher['used'] >= (int)$teacher['max_classes']) {
            Response::error('This teacher already has the maximum number of classes.');
        }

        $clsStmt = $pdo->prepare('SELECT teacher_id, class_name, class_stream FROM classes WHERE id = :id');
        $clsStmt->execute(['id' => $classId]);
        $class = $clsStmt->fetch();
        if (!$class) {
            Response::error('Class not found.', 404);
        }
        if ($class['teacher_id'] !== null) {
            Response::error('Class is already assigned to a teacher.');
        }

        $pdo->prepare('UPDATE classes SET teacher_id = :tid WHERE id = :cid')
            ->execute(['tid' => $teacherId, 'cid' => $classId]);

        $label = $class['class_stream'] ? $class['class_name'] . ' - ' . $class['class_stream'] : $class['class_name'];
        Response::success(['class' => $label]);
    }

    /** POST /classes/unassign — {class_id} (principal only) */
    public static function unassign(): void
    {
        Auth::requireRole(['principal']);
        $body = Request::body();
        $classId = (int)($body['class_id'] ?? 0);
        if (!$classId) {
            Response::error('class_id is required.');
        }

        $pdo = getDbConnection();
        $clsStmt = $pdo->prepare('SELECT class_name, class_stream FROM classes WHERE id = :id');
        $clsStmt->execute(['id' => $classId]);
        $class = $clsStmt->fetch();
        if (!$class) {
            Response::error('Class not found.', 404);
        }

        $pdo->prepare('UPDATE classes SET teacher_id = NULL WHERE id = :id')->execute(['id' => $classId]);

        $label = $class['class_stream'] ? $class['class_name'] . ' - ' . $class['class_stream'] : $class['class_name'];
        Response::success(['class' => $label]);
    }
}
