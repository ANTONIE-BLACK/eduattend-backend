<?php
// backend/controllers/ReportController.php

require_once __DIR__ . '/../core/Request.php';

class ReportController
{
    private static function currentUser(): array
    {
        $me = Auth::requireAuth();
        return is_array($me) ? $me : [];
    }

    public static function index(): void
    {
        $me = self::currentUser();
        $pdo = getDbConnection();

        $sql = 'SELECT r.*,
                       CONCAT(s.first_name, " ", s.last_name) AS uploader_name,
                       s.role AS uploader_role,
                       SUBSTRING_INDEX(r.file_path, "/", -1) AS file_name
                FROM reports r
                JOIN staff s ON s.id = r.uploaded_by';
        
        $where = [];
        $params = [];

        if (!empty($_GET['status'])) {
            $where[] = 'r.status = :status';
            $params['status'] = $_GET['status'];
        }
        if (!empty($_GET['type'])) {
            $where[] = 'r.report_type = :type';
            $params['type'] = $_GET['type'];
        }
        
        if (($me['role'] ?? 'principal') !== 'principal') {
            $where[] = 'r.uploaded_by = :me';
            $params['me'] = (int)($me['staff_id'] ?? 0);
        }

        if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
        $sql .= ' ORDER BY r.uploaded_date DESC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        Response::success(['reports' => $stmt->fetchAll()]);
    }

    public static function show(): void
    {
        self::currentUser();
        $id = (int)($_GET['id'] ?? 0);
        $pdo = getDbConnection();
        $stmt = $pdo->prepare(
            'SELECT r.*,
                    CONCAT(s.first_name, " ", s.last_name) AS uploader_name,
                    s.role AS uploader_role,
                    SUBSTRING_INDEX(r.file_path, "/", -1) AS file_name
             FROM reports r
             JOIN staff s ON s.id = r.uploaded_by
             WHERE r.id = :id'
        );
        $stmt->execute(['id' => $id]);
        $report = $stmt->fetch();
        if (!$report) Response::error('Report not found.', 404);
        Response::success(['report' => $report]);
    }

    public static function store(?array $cleanData = null): void
    {
        $me = self::currentUser();

        if ($cleanData === null) {
            $body = Request::body();
            if (!is_array($body) || empty($body)) $body = $_POST;
            
            $title = trim((string)($body['report_title'] ?? $body['reportTitle'] ?? ''));
            $rawType = $body['type'] ?? $body['report_type'] ?? $body['reportType'] ?? 'other';
            $type = strtolower(trim((string)$rawType));

            if ($title === '') Response::error("Field 'report_title' is required.", 400);

            if (!in_array($type, ['fee', 'financial', 'student', 'staff', 'other'], true)) {
                if (in_array($type, ['monthly', 'termly', 'census', 'academic'], true)) $type = 'student';
                elseif (in_array($type, ['bursar'], true)) $type = 'financial';
                else $type = 'other';
            }

            $cleanData = [
                'report_title'  => $title,
                'report_type'   => $type,
                'description'   => $body['description'] ?? null,
                'academic_year' => $body['academic_year'] ?? $body['academicYear'] ?? null,
                'term'          => $body['term'] ?? null,
                'file_path'     => null,
                'class_id'      => $body['class_id'] ?? null,
                'month'         => $body['month'] ?? null,
                'content'       => $body['content'] ?? null,
                'remarks'       => $body['remarks'] ?? null,
                'challenges'    => $body['challenges'] ?? null,
                'recommendations'=> $body['recommendations'] ?? null,
            ];
        }

        $pdo = getDbConnection();

        $userId  = (int)($me['user_id'] ?? 0);
        $staffId = (int)($me['staff_id'] ?? 0);
        
        if ($userId === 0 || $staffId === 0) {
            $userId = (int)($_POST['uploaded_by'] ?? $_POST['uploadedBy'] ?? 0);
            $stmt = $pdo->prepare('SELECT user_id, staff_id FROM users WHERE user_id = :id');
            $stmt->execute(['id' => $userId]);
            $row = $stmt->fetch();
            if (!$row) Response::error('Uploader account not found. Please log in again.', 400);
            $userId  = (int)$row['user_id'];
            $staffId = (int)$row['staff_id'];
        }

        $filePath = $cleanData['file_path'] ?? null;
        if (!empty($_FILES['report_file']) && $_FILES['report_file']['error'] === UPLOAD_ERR_OK) {
            $allowed = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt', 'png', 'jpg', 'jpeg'];
            $ext = strtolower(pathinfo($_FILES['report_file']['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, $allowed, true)) Response::error('File type not allowed.', 400);
            if ($_FILES['report_file']['size'] > 10 * 1024 * 1024) Response::error('File is too large (max 10 MB).', 400);
            
            $dir = __DIR__ . '/../uploads/reports';
            if (!is_dir($dir)) mkdir($dir, 0775, true);
            
            $name = 'report_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            if (move_uploaded_file($_FILES['report_file']['tmp_name'], $dir . '/' . $name)) {
                $filePath = 'uploads/reports/' . $name;
            }
        }

        try {
            $pdo->prepare(
                'INSERT INTO reports (report_title, report_type, description, academic_year, term, file_path, uploaded_by, class_id, month, content, remarks, challenges, recommendations)
                 VALUES (:title, :type, :description, :year, :term, :file_path, :uploaded_by, :class_id, :month, :content, :remarks, :challenges, :recommendations)'
            )->execute([
                'title'          => $cleanData['report_title'],
                'type'           => $cleanData['report_type'],
                'description'    => $cleanData['description'] ?? null,
                'year'           => $cleanData['academic_year'] ?? null,
                'term'           => $cleanData['term'] ?? null,
                'file_path'      => $filePath,
                'uploaded_by'    => $staffId,
                'class_id'       => $cleanData['class_id'] ?? null,
                'month'          => $cleanData['month'] ?? null,
                'content'        => $cleanData['content'] ?? null,
                'remarks'        => $cleanData['remarks'] ?? null,
                'challenges'     => $cleanData['challenges'] ?? null,
                'recommendations'=> $cleanData['recommendations'] ?? null,
            ]);
            $reportId = (int)$pdo->lastInsertId();
        } catch (Throwable $e) {
            Response::error('Could not save the report: ' . $e->getMessage(), 500);
        }

        // Tell the principal(s) a report is waiting (never fails the submission).
        $nameStmt = $pdo->prepare('SELECT CONCAT(first_name, " ", last_name) FROM staff WHERE id = :id');
        $nameStmt->execute(['id' => $staffId]);
        Notifier::reportSubmitted(
            $pdo, $reportId, (string)$cleanData['report_title'],
            (string)($nameStmt->fetchColumn() ?: 'A staff member'), $userId
        );

        Response::success(['report_id' => $reportId], 'Report submitted successfully.');
    }

    /**
     * POST reports.php?action=update_status  (principal only)
     * Body: { report_id, status: "approved"|"rejected", rejection_reason? }
     * Only a pending report can be decided; the uploader is notified.
     */
    public static function updateStatus(?array $body = null): void
    {
        $me = Auth::requireRole(['principal']);

        if ($body === null) {
            $body = Request::body();
            if (!is_array($body) || empty($body)) $body = $_POST;
        }

        $reportId = (int)($body['report_id'] ?? $body['id'] ?? 0);
        if ($reportId <= 0) Response::error('A valid report_id is required.', 400);

        $status = strtolower(trim((string)($body['status'] ?? '')));
        if ($status === 'approve') $status = 'approved';
        if ($status === 'reject')  $status = 'rejected';
        if (!in_array($status, ['approved', 'rejected'], true)) {
            Response::error('Status must be "approved" or "rejected".', 400);
        }

        $reason = null;
        if ($status === 'rejected') {
            $reason = trim(strip_tags((string)($body['rejection_reason'] ?? $body['reason'] ?? '')));
            if (mb_strlen($reason) < 3) {
                Response::error('Please give a reason (at least 3 characters) when rejecting a report.', 400);
            }
            if (mb_strlen($reason) > 500) {
                Response::error('The rejection reason must not exceed 500 characters.', 400);
            }
        }

        $pdo = getDbConnection();

        // The status = 'pending' condition makes this safe if two decisions race.
        $stmt = $pdo->prepare(
            'UPDATE reports
             SET status = :status, rejection_reason = :reason, reviewed_by = :reviewer, reviewed_at = NOW()
             WHERE id = :id AND status = "pending"'
        );
        $stmt->execute([
            'status'   => $status,
            'reason'   => $reason,
            'reviewer' => (int)$me['staff_id'],
            'id'       => $reportId,
        ]);

        $get = $pdo->prepare(
            'SELECT r.*, CONCAT(s.first_name, " ", s.last_name) AS uploader_name
             FROM reports r JOIN staff s ON s.id = r.uploaded_by WHERE r.id = :id'
        );
        $get->execute(['id' => $reportId]);
        $report = $get->fetch();

        if (!$report) Response::error('Report not found.', 404);
        if ($stmt->rowCount() === 0) {
            Response::error('This report has already been ' . $report['status'] . '.', 409);
        }

        Notifier::reportReviewed($pdo, $report, $status, $reason, (int)$me['user_id']);

        Response::success(['report' => $report], 'Report ' . $status . '.');
    }
}