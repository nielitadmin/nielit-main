<?php
/**
 * Participant feedback forms for the student portal and admin review.
 */

if (!function_exists('studentFeedbackQuestions')) {
    function studentFeedbackQuestions(): array
    {
        return [
            1 => 'Faculty covered the relevant topics.',
            2 => 'Faculty discusses the topic in detail & answered the questions.',
            3 => 'Faculty possesses in-depth knowledge of the subject taught.',
            4 => "Participant's questions were clearly answered.",
            5 => 'Support by the faculty during practical/ demo sessions.',
            6 => 'Teaching methodology of the faculty.',
            7 => 'How do you rate Lab facilities?',
            8 => 'How do you rate your overall feedback?',
        ];
    }
}

if (!function_exists('ensureStudentFeedbackTable')) {
    function ensureStudentFeedbackTable(mysqli $conn): bool
    {
        $sql = "CREATE TABLE IF NOT EXISTS student_feedback (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            student_id VARCHAR(120) NOT NULL,
            student_record_id INT NOT NULL DEFAULT 0,
            student_name VARCHAR(255) NOT NULL,
            course_id INT NOT NULL DEFAULT 0,
            course_name VARCHAR(255) NOT NULL,
            batch_id INT NOT NULL DEFAULT 0,
            batch_label VARCHAR(255) NOT NULL DEFAULT '',
            q1 TINYINT NOT NULL,
            q2 TINYINT NOT NULL,
            q3 TINYINT NOT NULL,
            q4 TINYINT NOT NULL,
            q5 TINYINT NOT NULL,
            q6 TINYINT NOT NULL,
            q7 TINYINT NOT NULL,
            q8 TINYINT NOT NULL,
            comment_useful TEXT NULL,
            comment_suggestions TEXT NULL,
            comment_other TEXT NULL,
            feedback_date DATE NOT NULL,
            mobile VARCHAR(20) NOT NULL,
            signature_path VARCHAR(255) DEFAULT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_feedback_student_course_batch (student_id, course_id, batch_id),
            KEY idx_feedback_course (course_id),
            KEY idx_feedback_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        if (!$conn->query($sql)) {
            return false;
        }
        $old = $conn->query("SHOW INDEX FROM student_feedback WHERE Key_name = 'uniq_feedback_student_course_batch'");
        if ($old && $old->num_rows > 0) {
            $conn->query('ALTER TABLE student_feedback DROP INDEX uniq_feedback_student_course_batch');
        }
        $conn->query('DELETE f FROM student_feedback f
            INNER JOIN student_feedback newer
              ON newer.student_id = f.student_id
             AND newer.course_id = f.course_id
             AND newer.id < f.id');
        $has = $conn->query("SHOW INDEX FROM student_feedback WHERE Key_name = 'uniq_feedback_student_course'");
        if (!$has || $has->num_rows === 0) {
            $conn->query('ALTER TABLE student_feedback ADD UNIQUE KEY uniq_feedback_student_course (student_id, course_id)');
        }
        return true;
    }
}

if (!function_exists('studentFeedbackBatchLabel')) {
    function studentFeedbackBatchLabel(array $batch): string
    {
        $name = trim((string) ($batch['batch_name'] ?? ''));
        $code = trim((string) ($batch['batch_code'] ?? ''));
        if ($name !== '' && $code !== '' && stripos($name, $code) === false) {
            return $name . ' / ' . $code;
        }
        return $name !== '' ? $name : ($code !== '' ? $code : 'Not assigned');
    }
}

if (!function_exists('studentFeedbackTargets')) {
    /**
     * Courses and batches this student can give feedback for.
     * @return list<array<string,mixed>>
     */
    function studentFeedbackTargets(mysqli $conn, string $studentId): array
    {
        $studentId = trim($studentId);
        if ($studentId === '') {
            return [];
        }
        if (!function_exists('getEnrollmentsForStudentId')) {
            require_once __DIR__ . '/multi_course_helper.php';
        }
        if (!function_exists('getBatchesForStudentCourse')) {
            $batchFile = dirname(__DIR__) . '/batch_module/includes/batch_functions.php';
            if (is_file($batchFile)) {
                require_once $batchFile;
            }
        }

        $targets = [];
        $seenCourse = [];
        foreach (getEnrollmentsForStudentId($conn, $studentId) as $row) {
            $status = strtolower(trim((string) ($row['status'] ?? 'active')));
            if (in_array($status, ['rejected', 'inactive', 'cancelled'], true)) {
                continue;
            }
            $courseId = (int) ($row['course_id'] ?? 0);
            if ($courseId <= 0 || isset($seenCourse[$courseId])) {
                continue;
            }
            $seenCourse[$courseId] = true;
            $courseName = trim((string) ($row['course_name'] ?? $row['course'] ?? 'Course'));
            $recordId = (int) ($row['student_record_id'] ?? $row['id'] ?? 0);
            $batches = function_exists('getBatchesForStudentCourse')
                ? getBatchesForStudentCourse($conn, $studentId, $courseId)
                : [];
            $batch = $batches[0] ?? null;
            $targets[] = [
                'course_id' => $courseId,
                'course_name' => $courseName,
                'student_record_id' => (int) (($batch['student_record_id'] ?? 0) ?: $recordId),
                'batch_id' => (int) ($batch['id'] ?? 0),
                'batch_label' => $batch ? studentFeedbackBatchLabel($batch) : 'Not assigned',
            ];
        }
        return $targets;
    }
}

if (!function_exists('studentFeedbackFind')) {
    function studentFeedbackFind(mysqli $conn, string $studentId, int $courseId, int $batchId): ?array
    {
        $stmt = $conn->prepare('SELECT * FROM student_feedback WHERE student_id = ? AND course_id = ? ORDER BY id ASC LIMIT 1');
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('si', $studentId, $courseId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }
}

if (!function_exists('studentFeedbackById')) {
    function studentFeedbackById(mysqli $conn, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $stmt = $conn->prepare('SELECT * FROM student_feedback WHERE id = ? LIMIT 1');
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }
}

if (!function_exists('studentFeedbackSignatureUrl')) {
    function studentFeedbackSignatureUrl(?string $path, string $prefix = '../'): string
    {
        $path = trim(str_replace('\\', '/', (string) $path));
        if ($path === '' || strpos($path, '..') !== false) {
            return '';
        }
        $fs = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, ltrim($path, '/'));
        if (!is_file($fs)) {
            return '';
        }
        return $prefix . ltrim($path, '/');
    }
}
