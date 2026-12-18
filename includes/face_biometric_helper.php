<?php
/**
 * Face ID templates for the student kiosk.
 * Stores a 128-number face descriptor, not a photo gallery.
 */

if (!function_exists('ensureFaceTemplateTables')) {
    function ensureFaceTemplateTables($conn): void
    {
        if (!($conn instanceof mysqli)) {
            return;
        }
        $conn->query(
            "CREATE TABLE IF NOT EXISTS student_face_templates (
                id INT AUTO_INCREMENT PRIMARY KEY,
                student_id VARCHAR(64) NOT NULL,
                descriptor_json MEDIUMTEXT NOT NULL,
                enrolled_by VARCHAR(80) NOT NULL DEFAULT '',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_face_student (student_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }
}

if (!function_exists('faceParseDescriptor')) {
    function faceParseDescriptor($raw): ?array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        if (!is_array($raw) || count($raw) !== 128) {
            return null;
        }
        $out = [];
        foreach ($raw as $value) {
            if (!is_numeric($value)) {
                return null;
            }
            $number = (float) $value;
            if (!is_finite($number) || $number < -3 || $number > 3) {
                return null;
            }
            $out[] = round($number, 6);
        }
        return $out;
    }
}

if (!function_exists('faceDescriptorDistance')) {
    function faceDescriptorDistance(array $left, array $right): float
    {
        $sum = 0.0;
        $count = min(count($left), count($right));
        for ($i = 0; $i < $count; $i++) {
            $delta = (float) $left[$i] - (float) $right[$i];
            $sum += $delta * $delta;
        }
        return sqrt($sum);
    }
}

if (!function_exists('studentHasFaceTemplate')) {
    function studentHasFaceTemplate($conn, string $studentId): bool
    {
        $studentId = trim($studentId);
        if (!($conn instanceof mysqli) || $studentId === '') {
            return false;
        }
        ensureFaceTemplateTables($conn);
        $stmt = $conn->prepare('SELECT id FROM student_face_templates WHERE student_id = ? LIMIT 1');
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('s', $studentId);
        $stmt->execute();
        $ok = (bool) $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $ok;
    }
}

if (!function_exists('loadStudentFaceDescriptor')) {
    function loadStudentFaceDescriptor($conn, string $studentId): ?array
    {
        $studentId = trim($studentId);
        if (!($conn instanceof mysqli) || $studentId === '') {
            return null;
        }
        ensureFaceTemplateTables($conn);
        $stmt = $conn->prepare('SELECT descriptor_json FROM student_face_templates WHERE student_id = ? LIMIT 1');
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('s', $studentId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) {
            return null;
        }
        return faceParseDescriptor((string) ($row['descriptor_json'] ?? ''));
    }
}

if (!function_exists('saveStudentFaceDescriptor')) {
    function saveStudentFaceDescriptor($conn, string $studentId, array $descriptor, string $enrolledBy): bool
    {
        $studentId = trim($studentId);
        $parsed = faceParseDescriptor($descriptor);
        if (!($conn instanceof mysqli) || $studentId === '' || $parsed === null) {
            return false;
        }
        ensureFaceTemplateTables($conn);
        $json = json_encode($parsed);
        $by = substr($enrolledBy, 0, 80);
        $stmt = $conn->prepare(
            'INSERT INTO student_face_templates (student_id, descriptor_json, enrolled_by)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE descriptor_json = VALUES(descriptor_json), enrolled_by = VALUES(enrolled_by)'
        );
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('sss', $studentId, $json, $by);
        $ok = $stmt->execute();
        $stmt->close();
        return $ok;
    }
}

if (!function_exists('faceMatchEnrolledStudents')) {
    /**
     * @return array{ok:bool,student_id:string,distance:float,message:string}
     */
    function faceMatchEnrolledStudents($conn, array $live): array
    {
        $live = faceParseDescriptor($live) ?? [];
        if (!($conn instanceof mysqli) || count($live) !== 128) {
            return ['ok' => false, 'student_id' => '', 'distance' => 99, 'message' => 'Face scan was not clear. Look at the camera and try again.'];
        }
        ensureFaceTemplateTables($conn);
        $result = $conn->query('SELECT student_id, descriptor_json FROM student_face_templates');
        if (!$result) {
            return ['ok' => false, 'student_id' => '', 'distance' => 99, 'message' => 'Could not read registered faces.'];
        }
        $bestId = '';
        $best = 99.0;
        $second = 99.0;
        while ($row = $result->fetch_assoc()) {
            $stored = faceParseDescriptor((string) ($row['descriptor_json'] ?? ''));
            if ($stored === null) {
                continue;
            }
            $distance = faceDescriptorDistance($live, $stored);
            if ($distance < $best) {
                $second = $best;
                $best = $distance;
                $bestId = (string) ($row['student_id'] ?? '');
            } elseif ($distance < $second) {
                $second = $distance;
            }
        }
        if ($bestId === '' || $best > 0.48) {
            return ['ok' => false, 'student_id' => '', 'distance' => $best, 'message' => 'Face not recognised. Register first, or stand closer with your face in the frame.'];
        }
        if ($second < 99 && ($second - $best) < 0.08) {
            return ['ok' => false, 'student_id' => '', 'distance' => $best, 'message' => 'Two faces look similar. Step forward alone and try again.'];
        }
        return ['ok' => true, 'student_id' => $bestId, 'distance' => $best, 'message' => ''];
    }
}

if (!function_exists('studentKioskPunchFace')) {
    function studentKioskPunchFace($conn, string $studentId, array $lookRow = []): array
    {
        if (!function_exists('studentKioskActiveSessionsForStudent') || !function_exists('processInOutAttendanceForStudent')) {
            return ['success' => false, 'message' => 'Attendance is not available right now.'];
        }
        $found = studentKioskActiveSessionsForStudent($conn, $studentId);
        if (empty($found['ok']) || empty($found['sessions'])) {
            return ['success' => false, 'message' => (string) ($found['message'] ?? 'No active class session. Ask the coordinator to start attendance.')];
        }
        $punches = [];
        $parts = [];
        $okResult = null;
        $failResult = null;
        $kinds = [];
        foreach ($found['sessions'] as $sess) {
            $courseLabel = function_exists('studentKioskSessionCourseLabel') ? studentKioskSessionCourseLabel($sess) : '';
            $result = processInOutAttendanceForStudent($studentId, (int) ($sess['id'] ?? 0), 'face:' . $studentId, $conn, 'face');
            if (is_array($result) && !empty($result['success'])) {
                $kind = (($result['scan_type'] ?? '') === 'out') ? 'out' : 'in';
                $time = trim((string) ($result['scan_time'] ?? ''));
                $punches[] = ['ok' => true, 'scan_type' => $kind, 'scan_time' => $time, 'course' => $courseLabel];
                $kinds[] = $kind;
                $parts[] = strtoupper($kind) . ($courseLabel !== '' ? (' · ' . $courseLabel) : '') . ($time !== '' ? (' at ' . $time) : '');
                $okResult = $result;
            } else {
                $msg = is_array($result) ? (string) ($result['message'] ?? 'Could not save attendance.') : 'Could not save attendance.';
                $punches[] = ['ok' => false, 'scan_type' => '', 'scan_time' => '', 'course' => $courseLabel, 'message' => $msg];
                if ($failResult === null) {
                    $failResult = is_array($result) ? $result : ['success' => false, 'message' => $msg];
                }
            }
        }
        if ($okResult === null) {
            $fail = is_array($failResult) ? $failResult : ['success' => false, 'message' => 'Could not save attendance.'];
            $fail['punches'] = $punches;
            return $fail;
        }
        $okResult['name'] = (string) ($lookRow['name'] ?? ($okResult['name'] ?? ''));
        $okResult['student_id'] = $studentId;
        if (function_exists('studentKioskResolvePhotoUrl')) {
            $okResult['photo'] = studentKioskResolvePhotoUrl($conn, $studentId, $lookRow);
        }
        $okResult['punches'] = $punches;
        $okResult['courses'] = function_exists('studentKioskCourseLabels') ? studentKioskCourseLabels($conn, $studentId) : [];
        if (in_array('in', $kinds, true) && in_array('out', $kinds, true)) {
            $okResult['scan_type'] = 'mixed';
        } elseif (in_array('out', $kinds, true)) {
            $okResult['scan_type'] = 'out';
        } else {
            $okResult['scan_type'] = 'in';
        }
        if ($parts !== []) {
            $okResult['message'] = implode('; ', $parts);
        }
        $okResult['method'] = 'face';
        return $okResult;
    }
}
