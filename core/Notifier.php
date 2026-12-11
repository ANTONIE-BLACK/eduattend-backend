<?php
// Creates in-app notifications. Every method swallows its own errors: a
// failed notification must never make the original action (recording a
// payment, marking attendance...) fail. Call these AFTER the main
// transaction has committed.

class Notifier
{
    public static function send(
        PDO $pdo,
        int $userId,
        string $title,
        string $message,
        string $type = 'general',
        ?int $senderUserId = null,
        ?int $reportId = null
    ): void {
        try {
            $pdo->prepare(
                'INSERT INTO notifications (user_id, sender_id, title, message, type, report_id)
                 VALUES (:uid, :sid, :title, :msg, :type, :rid)'
            )->execute([
                'uid'   => $userId,
                'sid'   => $senderUserId,
                'title' => mb_substr($title, 0, 150),
                'msg'   => mb_substr($message, 0, 500),
                'type'  => $type,
                'rid'   => $reportId,
            ]);
        } catch (Throwable $e) {
            error_log('[edu-attend] notification failed: ' . $e->getMessage());
        }
    }

    // ── Staff-facing events ─────────────────────────────────────

    /** A staff member submitted a report -> tell every principal. */
    public static function reportSubmitted(PDO $pdo, int $reportId, string $title, string $uploaderName, ?int $senderUserId): void
    {
        foreach (self::userIdsForRole($pdo, 'principal') as $uid) {
            if ($uid === $senderUserId) {
                continue;
            }
            self::send(
                $pdo, $uid, 'New report submitted',
                $uploaderName . ' submitted "' . $title . '" for review.',
                'report_uploaded', $senderUserId, $reportId
            );
        }
    }

    /** The principal approved/rejected a report -> tell the uploader. */
    public static function reportReviewed(PDO $pdo, array $report, string $status, ?string $reason, int $reviewerUserId): void
    {
        try {
            $stmt = $pdo->prepare('SELECT user_id FROM users WHERE staff_id = :sid LIMIT 1');
            $stmt->execute(['sid' => (int)$report['uploaded_by']]);
            $uid = (int)$stmt->fetchColumn();
        } catch (Throwable $e) {
            error_log('[edu-attend] notification lookup failed: ' . $e->getMessage());
            return;
        }
        if ($uid <= 0 || $uid === $reviewerUserId) {
            return;
        }

        if ($status === 'approved') {
            self::send(
                $pdo, $uid, 'Report approved',
                'Your report "' . $report['report_title'] . '" was approved.',
                'report_approved', $reviewerUserId, (int)$report['id']
            );
        } else {
            $msg = 'Your report "' . $report['report_title'] . '" was rejected.';
            if ($reason !== null && $reason !== '') {
                $msg .= ' Reason: ' . $reason;
            }
            self::send($pdo, $uid, 'Report rejected', $msg, 'report_rejected', $reviewerUserId, (int)$report['id']);
        }
    }

    // ── Parent-facing events (fees, absence, registration) ──────

    /** Fee payment recorded -> tell the student's parents. */
    public static function paymentRecorded(
        PDO $pdo, int $studentId, string $studentName, float $amount,
        ?string $feeType, ?string $term, string $receipt, ?int $senderUserId
    ): void {
        $msg = 'Payment of ' . number_format($amount, 2, '.', ',') . ' received for ' . $studentName;
        if ($feeType) {
            $msg .= ' (' . $feeType . ')';
        }
        if ($term) {
            $msg .= ', ' . $term;
        }
        $msg .= '. Receipt: ' . $receipt . '.';

        foreach (self::parentUserIds($pdo, $studentId) as $uid) {
            self::send($pdo, $uid, 'Fees payment received', $msg, 'payment_recorded', $senderUserId);
        }
    }

    /**
     * Children marked absent/late -> tell their parents.
     * @param array<int,array{student_id:int,status:string,date:string}> $alerts
     */
    public static function attendanceAlerts(PDO $pdo, array $alerts, ?int $senderUserId): void
    {
        foreach ($alerts as $a) {
            try {
                $stmt = $pdo->prepare('SELECT first_name, last_name FROM students WHERE id = :id');
                $stmt->execute(['id' => $a['student_id']]);
                $s = $stmt->fetch();
                if (!$s) {
                    continue;
                }
            } catch (Throwable $e) {
                error_log('[edu-attend] notification lookup failed: ' . $e->getMessage());
                continue;
            }

            $name = trim($s['first_name'] . ' ' . $s['last_name']);
            $when = $a['date'] === date('Y-m-d') ? 'today' : 'on ' . date('j M Y', strtotime($a['date']));
            $isAbsent = $a['status'] === 'absent';

            foreach (self::parentUserIds($pdo, (int)$a['student_id']) as $uid) {
                self::send(
                    $pdo, $uid,
                    $isAbsent ? 'Absence recorded' : 'Late arrival recorded',
                    $name . ($isAbsent ? ' was marked absent ' : ' arrived late ') . $when . '.',
                    'attendance_alert', $senderUserId
                );
            }
        }
    }

    /** Child registered / linked -> welcome message to the parents. */
    public static function studentRegistered(
        PDO $pdo, int $studentId, string $studentName, string $className, string $admissionNumber, ?int $senderUserId
    ): void {
        $msg = $studentName . ' has been registered in ' . $className . '. Admission number: ' . $admissionNumber . '.';
        foreach (self::parentUserIds($pdo, $studentId) as $uid) {
            self::send($pdo, $uid, 'Student registered', $msg, 'student_registered', $senderUserId);
        }
    }

    // ── Recipient lookups ───────────────────────────────────────

    /** @return int[] */
    private static function userIdsForRole(PDO $pdo, string $role): array
    {
        try {
            $stmt = $pdo->prepare(
                'SELECT u.user_id FROM users u
                 LEFT JOIN staff s ON s.id = u.staff_id
                 WHERE u.role = :role AND (s.id IS NULL OR s.status = "active")'
            );
            $stmt->execute(['role' => $role]);
            return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        } catch (Throwable $e) {
            error_log('[edu-attend] notification lookup failed: ' . $e->getMessage());
            return [];
        }
    }

    /** @return int[] login accounts of every active parent linked to the student */
    private static function parentUserIds(PDO $pdo, int $studentId): array
    {
        try {
            $stmt = $pdo->prepare(
                'SELECT u.user_id
                 FROM student_parents sp
                 JOIN parents p ON p.id = sp.parent_id AND p.status = "active"
                 JOIN users u   ON u.parent_id = p.id
                 WHERE sp.student_id = :sid'
            );
            $stmt->execute(['sid' => $studentId]);
            return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        } catch (Throwable $e) {
            error_log('[edu-attend] notification lookup failed: ' . $e->getMessage());
            return [];
        }
    }
}
