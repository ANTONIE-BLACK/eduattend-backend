<?php
// backend/core/teacher_assignment.php
//
// Helper functions for the principal's "Assign Classes" screen.
// Matches the schema: staff(id, max_classes, role, status) and
// classes(id, class_name, class_stream, class_code, teacher_id).
//
// All functions take a PDO connection (getDbConnection()) and return arrays.
// The caller (your controller) turns the array into JSON.

/**
 * Teachers with class_count and assigned_classes, as the Flutter screen expects.
 */
function fetchTeachersWithClasses(PDO $pdo): array
{
    $teachers = $pdo->query(
        "SELECT s.id, s.first_name, s.last_name, s.email, s.phone, s.role,
                s.gender, s.address, s.date_of_birth, s.qualification,
                s.specialization, s.hire_date, s.staff_number, s.max_classes,
                s.status, s.profile_picture_url,
                (SELECT COUNT(*) FROM classes c WHERE c.teacher_id = s.id) AS class_count
         FROM staff s
         WHERE s.role = 'teacher' AND s.status = 'active'
         ORDER BY s.first_name, s.last_name"
    )->fetchAll();

    // Load all assigned classes in one query, then group by teacher
    $rows = $pdo->query(
        "SELECT id, class_name, class_stream, class_code, teacher_id
         FROM classes
         WHERE teacher_id IS NOT NULL
         ORDER BY class_name, class_stream"
    )->fetchAll();

    $byTeacher = [];
    foreach ($rows as $r) {
        $byTeacher[$r['teacher_id']][] = [
            'id'           => (int) $r['id'],
            'class_name'   => $r['class_name'],
            'class_stream' => $r['class_stream'] ?? '',
            'class_code'   => $r['class_code'] ?? '',
        ];
    }

    foreach ($teachers as &$t) {
        $t['id']               = (int) $t['id'];
        $t['class_count']      = (int) $t['class_count'];
        $t['max_classes']      = (int) $t['max_classes'];
        $t['assigned_classes'] = $byTeacher[$t['id']] ?? [];   // always a list, never null
    }
    unset($t);

    return $teachers;
}

/**
 * Assign one class to a teacher. Returns the JSON body as an array.
 */
function assignTeacherToClass(PDO $pdo, int $teacherId, int $classId): array
{
    $pdo->beginTransaction();
    try {
        // Lock the teacher row so two assignments can't both slip past the limit
        $stmt = $pdo->prepare(
            "SELECT id, first_name, last_name, role, status, max_classes
             FROM staff WHERE id = ? FOR UPDATE"
        );
        $stmt->execute([$teacherId]);
        $teacher = $stmt->fetch();

        if (!$teacher || $teacher['role'] !== 'teacher') {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'Teacher not found'];
        }
        if ($teacher['status'] !== 'active') {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'Teacher is inactive'];
        }

        $stmt = $pdo->prepare("SELECT id, class_name, class_stream, teacher_id FROM classes WHERE id = ? FOR UPDATE");
        $stmt->execute([$classId]);
        $class = $stmt->fetch();

        if (!$class) {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'Class not found'];
        }
        if ($class['teacher_id'] !== null) {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'Class already has a teacher assigned'];
        }

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM classes WHERE teacher_id = ?");
        $stmt->execute([$teacherId]);
        $count = (int) $stmt->fetchColumn();
        $max   = (int) $teacher['max_classes'];

        if ($count >= $max) {
            $pdo->rollBack();
            return [
                'success' => false,
                'error'   => $teacher['first_name'] . ' ' . $teacher['last_name']
                           . " already has the maximum of $max classes",
            ];
        }

        $pdo->prepare("UPDATE classes SET teacher_id = ? WHERE id = ?")
            ->execute([$teacherId, $classId]);
        $pdo->commit();

        $label = $class['class_name'] . (!empty($class['class_stream']) ? ' - ' . $class['class_stream'] : '');
        return [
            'success'     => true,
            'message'     => "$label assigned successfully.",
            'class'       => $label,
            'class_count' => $count + 1,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Remove the teacher from a class (sets teacher_id back to NULL).
 */
function removeTeacherFromClass(PDO $pdo, int $classId): array
{
    $stmt = $pdo->prepare("SELECT id, class_name, class_stream, teacher_id FROM classes WHERE id = ?");
    $stmt->execute([$classId]);
    $class = $stmt->fetch();

    if (!$class) {
        return ['success' => false, 'error' => 'Class not found'];
    }
    if ($class['teacher_id'] === null) {
        return ['success' => false, 'error' => 'Class has no teacher assigned'];
    }

    $pdo->prepare("UPDATE classes SET teacher_id = NULL WHERE id = ?")->execute([$classId]);

    $label = $class['class_name'] . (!empty($class['class_stream']) ? ' - ' . $class['class_stream'] : '');
    return [
        'success' => true,
        'message' => "$label unassigned successfully.",
        'class'   => $label,
    ];
}