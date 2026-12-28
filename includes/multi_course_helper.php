<?php
/**
 * Multi-Course Student System Helper
 * One Aadhar = One Student ID = Many course enrollments = Many batches
 */

if (!function_exists('isMultiCourseSystemInstalled')) {

    function isMultiCourseSystemInstalled(mysqli $conn): bool {
        static $installed = null;
        if ($installed !== null) {
            return $installed;
        }
        $r = $conn->query("SHOW TABLES LIKE 'student_accounts'");
        $installed = ($r && $r->num_rows > 0);
        return $installed;
    }

    /** True when course_id exists in courses (required for student_enrollments FK). */
    function enrollmentCourseExists(mysqli $conn, int $courseId): bool {
        if ($courseId <= 0) {
            return false;
        }
        $stmt = $conn->prepare('SELECT 1 FROM courses WHERE id = ? LIMIT 1');
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('i', $courseId);
        $stmt->execute();
        $ok = (bool)$stmt->get_result()->fetch_row();
        $stmt->close();
        return $ok;
    }

    function normalizeAadhar(string $aadhar): string {
        return preg_replace('/\D/', '', trim($aadhar));
    }

    function getDefaultCentreCode(): string {
        return defined('STUDENT_ID_CENTRE_CODE') ? STUDENT_ID_CENTRE_CODE : 'BBSR';
    }

    /**
     * Highest sequence already used by compact IDs such as NIELIT202600001.
     * Older slash IDs are ignored so the new series starts at 00001.
     */
    function maxCompactStudentIdSequence(array $studentIds, string $prefix): int {
        $maxSeq = 0;
        $pattern = '/^' . preg_quote($prefix, '/') . '(\d+)$/';
        foreach ($studentIds as $studentId) {
            if (preg_match($pattern, (string) $studentId, $match)) {
                $maxSeq = max($maxSeq, (int) $match[1]);
            }
        }
        return $maxSeq;
    }

    function formatCompactStudentId(string $year, int $sequence): string {
        $width = max(5, strlen((string) $sequence));
        return 'NIELIT' . $year . str_pad((string) $sequence, $width, '0', STR_PAD_LEFT);
    }

    /**
     * Generate institute-wide ID: NIELIT202600001
     */
    function generateGlobalStudentID(mysqli $conn, string $centreCode = null): ?string {
        $year = date('Y');
        $prefix = 'NIELIT' . $year;
        $like = $prefix . '%';
        $ids = [];

        $collect = static function (?mysqli_stmt $stmt) use (&$ids): void {
            if (!$stmt) {
                return;
            }
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $ids[] = (string) ($row['student_id'] ?? '');
            }
            $stmt->close();
        };

        if (isMultiCourseSystemInstalled($conn)) {
            $stmt = $conn->prepare('SELECT student_id FROM student_accounts WHERE student_id LIKE ?');
            if ($stmt) {
                $stmt->bind_param('s', $like);
                $collect($stmt);
            }
        }

        $stmt2 = $conn->prepare('SELECT student_id FROM students WHERE student_id LIKE ?');
        if ($stmt2) {
            $stmt2->bind_param('s', $like);
            $collect($stmt2);
        }

        return formatCompactStudentId($year, maxCompactStudentIdSequence($ids, $prefix) + 1);
    }

    function globalStudentIDExists(mysqli $conn, string $studentId): bool {
        if (isMultiCourseSystemInstalled($conn)) {
            $stmt = $conn->prepare('SELECT id FROM student_accounts WHERE student_id = ? LIMIT 1');
            if ($stmt) {
                $stmt->bind_param('s', $studentId);
                $stmt->execute();
                if ($stmt->get_result()->num_rows > 0) {
                    $stmt->close();
                    return true;
                }
                $stmt->close();
            }
        }
        $stmt = $conn->prepare('SELECT id FROM students WHERE student_id = ? LIMIT 1');
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('s', $studentId);
        $stmt->execute();
        $exists = $stmt->get_result()->num_rows > 0;
        $stmt->close();
        return $exists;
    }

    function getNextGlobalStudentID(mysqli $conn, int $maxRetries = 5): ?string {
        for ($i = 0; $i < $maxRetries; $i++) {
            $id = generateGlobalStudentID($conn);
            if ($id && !globalStudentIDExists($conn, $id)) {
                return $id;
            }
            usleep(100000);
        }
        return null;
    }

    function findAccountByAadhar(mysqli $conn, string $aadhar): ?array {
        $aadhar = normalizeAadhar($aadhar);
        if ($aadhar === '') {
            return null;
        }

        if (isMultiCourseSystemInstalled($conn)) {
            $stmt = $conn->prepare('SELECT * FROM student_accounts WHERE aadhar = ? LIMIT 1');
            if ($stmt) {
                $stmt->bind_param('s', $aadhar);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($row) {
                    return $row;
                }
            }
        }

        $stmt = $conn->prepare("SELECT * FROM students WHERE REPLACE(REPLACE(aadhar,' ',''),'-','') = ? ORDER BY id ASC LIMIT 1");
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('s', $aadhar);
        $stmt->execute();
        $legacy = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$legacy) {
            return null;
        }

        return [
            'id' => null,
            'student_id' => $legacy['student_id'],
            'aadhar' => $aadhar,
            'name' => $legacy['name'],
            'email' => $legacy['email'],
            'mobile' => $legacy['mobile'],
            'password' => $legacy['password'],
            'legacy_only' => true,
        ];
    }

    /**
     * Find an existing student account by Aadhar, mobile, or email.
     * If a student registered previously without Aadhar, matching by mobile or email
     * ensures their existing student_id is reused (avoiding duplicate student IDs)
     * and their record in student_accounts & students is updated with the newly provided Aadhar.
     */
    function findExistingStudentAccount(mysqli $conn, string $aadhar, string $mobile, string $email = ''): ?array {
        $aadhar = normalizeAadhar($aadhar);
        $cleanMobile = substr(preg_replace('/\D/', '', $mobile), -10);
        $cleanEmail = strtolower(trim($email));

        // 1. Authoritative lookup: by Aadhar
        if ($aadhar !== '') {
            $byAadhar = findAccountByAadhar($conn, $aadhar);
            if ($byAadhar) {
                return $byAadhar;
            }
        }

        // 2. If student registered previously without Aadhar (or with placeholder), look up by 10-digit mobile
        if (strlen($cleanMobile) === 10) {
            if (isMultiCourseSystemInstalled($conn)) {
                $stmt = $conn->prepare(
                    "SELECT * FROM student_accounts
                     WHERE REPLACE(REPLACE(REPLACE(mobile,' ',''),'-',''),'+91','') LIKE ?
                     ORDER BY id ASC LIMIT 1"
                );
                if ($stmt) {
                    $mobileLike = '%' . $cleanMobile;
                    $stmt->bind_param('s', $mobileLike);
                    $stmt->execute();
                    $row = $stmt->get_result()->fetch_assoc();
                    $stmt->close();
                    if ($row) {
                        // If this existing account had no real Aadhar or a placeholder, update it with the new Aadhar
                        if ($aadhar !== '' && (!empty($row['aadhar']) && strpos($row['aadhar'], 'NOAADHAR') === 0 || empty($row['aadhar']))) {
                            $upStmt = $conn->prepare("UPDATE student_accounts SET aadhar = ? WHERE id = ?");
                            if ($upStmt) {
                                $upStmt->bind_param('si', $aadhar, $row['id']);
                                $upStmt->execute();
                                $upStmt->close();
                                $row['aadhar'] = $aadhar;
                            }
                        }
                        return $row;
                    }
                }
            }

            // Check students table for legacy or non-migrated registrations
            $stmt = $conn->prepare(
                "SELECT id, student_id, name, email, mobile, password, dob, gender, aadhar
                 FROM students
                 WHERE REPLACE(REPLACE(REPLACE(mobile,' ',''),'-',''),'+91','') LIKE ?
                 AND student_id IS NOT NULL AND student_id != ''
                 ORDER BY id DESC LIMIT 1"
            );
            if ($stmt) {
                $mobileLike = '%' . $cleanMobile;
                $stmt->bind_param('s', $mobileLike);
                $stmt->execute();
                $legacy = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($legacy) {
                    if ($aadhar !== '' && (empty($legacy['aadhar']) || $legacy['aadhar'] === '0')) {
                        $up = $conn->prepare("UPDATE students SET aadhar = ? WHERE student_id = ? AND (aadhar IS NULL OR aadhar = '' OR aadhar = '0')");
                        if ($up) {
                            $up->bind_param('ss', $aadhar, $legacy['student_id']);
                            $up->execute();
                            $up->close();
                        }
                    }
                    return [
                        'id' => null,
                        'student_id' => $legacy['student_id'],
                        'aadhar' => $aadhar !== '' ? $aadhar : ($legacy['aadhar'] ?? ''),
                        'name' => $legacy['name'],
                        'email' => $legacy['email'],
                        'mobile' => $legacy['mobile'],
                        'password' => $legacy['password'],
                        'legacy_only' => true,
                    ];
                }
            }
        }

        // 3. Fallback: look up by valid email
        if ($cleanEmail !== '' && filter_var($cleanEmail, FILTER_VALIDATE_EMAIL)) {
            if (isMultiCourseSystemInstalled($conn)) {
                $stmt = $conn->prepare("SELECT * FROM student_accounts WHERE LOWER(TRIM(email)) = ? ORDER BY id ASC LIMIT 1");
                if ($stmt) {
                    $stmt->bind_param('s', $cleanEmail);
                    $stmt->execute();
                    $row = $stmt->get_result()->fetch_assoc();
                    $stmt->close();
                    if ($row) {
                        if ($aadhar !== '' && (!empty($row['aadhar']) && strpos($row['aadhar'], 'NOAADHAR') === 0 || empty($row['aadhar']))) {
                            $upStmt = $conn->prepare("UPDATE student_accounts SET aadhar = ? WHERE id = ?");
                            if ($upStmt) {
                                $upStmt->bind_param('si', $aadhar, $row['id']);
                                $upStmt->execute();
                                $upStmt->close();
                                $row['aadhar'] = $aadhar;
                            }
                        }
                        return $row;
                    }
                }
            }

            $stmt = $conn->prepare(
                "SELECT id, student_id, name, email, mobile, password, dob, gender, aadhar
                 FROM students
                 WHERE LOWER(TRIM(email)) = ?
                 AND student_id IS NOT NULL AND student_id != ''
                 ORDER BY id DESC LIMIT 1"
            );
            if ($stmt) {
                $stmt->bind_param('s', $cleanEmail);
                $stmt->execute();
                $legacy = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($legacy) {
                    if ($aadhar !== '' && (empty($legacy['aadhar']) || $legacy['aadhar'] === '0')) {
                        $up = $conn->prepare("UPDATE students SET aadhar = ? WHERE student_id = ? AND (aadhar IS NULL OR aadhar = '' OR aadhar = '0')");
                        if ($up) {
                            $up->bind_param('ss', $aadhar, $legacy['student_id']);
                            $up->execute();
                            $up->close();
                        }
                    }
                    return [
                        'id' => null,
                        'student_id' => $legacy['student_id'],
                        'aadhar' => $aadhar !== '' ? $aadhar : ($legacy['aadhar'] ?? ''),
                        'name' => $legacy['name'],
                        'email' => $legacy['email'],
                        'mobile' => $legacy['mobile'],
                        'password' => $legacy['password'],
                        'legacy_only' => true,
                    ];
                }
            }
        }

        return null;
    }

    function hasSchemeEnrollmentColumns(mysqli $conn): bool {
        static $has = null;
        if ($has !== null) {
            return $has;
        }
        $r = $conn->query("SHOW COLUMNS FROM students LIKE 'scheme_id'");
        $has = ($r && $r->num_rows > 0);
        return $has;
    }

    function normalizeEnrollmentSchemeId($schemeId): ?int {
        $id = (int)$schemeId;
        return $id > 0 ? $id : null;
    }

    function schemeRowIsDgeProject(array $schemeRow): bool {
        $code = strtoupper(trim((string)($schemeRow['scheme_code'] ?? '')));
        $name = strtoupper(trim((string)($schemeRow['scheme_name'] ?? '')));
        return strpos($code, 'DGE') !== false || strpos($name, 'DGE') !== false;
    }

    function isDgeProjectScheme(mysqli $conn, ?int $schemeId): bool {
        if ($schemeId === null || $schemeId <= 0) {
            return false;
        }
        $stmt = $conn->prepare('SELECT scheme_code, scheme_name FROM schemes WHERE id = ? LIMIT 1');
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('i', $schemeId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ? schemeRowIsDgeProject($row) : false;
    }

    function studentsTableHasColumn(mysqli $conn, string $column): bool {
        $stmt = $conn->prepare(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'students' AND COLUMN_NAME = ?
             LIMIT 1"
        );
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('s', $column);
        $stmt->execute();
        $exists = $stmt->get_result()->num_rows > 0;
        $stmt->close();
        return $exists;
    }

    function hasDgeRegistrationDocumentColumns(mysqli $conn): bool {
        static $has = null;
        if ($has !== null) {
            return $has;
        }
        $has = studentsTableHasColumn($conn, 'bank_passbook_doc');
        return $has;
    }

    function ensureDgeRegistrationDocumentColumns(mysqli $conn): void {
        if (hasDgeRegistrationDocumentColumns($conn)) {
            return;
        }

        $columns = [
            'bank_passbook_doc' => "VARCHAR(255) NULL DEFAULT NULL COMMENT 'Path to bank passbook (Aadhaar bank seeding)' AFTER other_documents_doc",
            'income_certificate_doc' => "VARCHAR(255) NULL DEFAULT NULL COMMENT 'Path to income certificate' AFTER bank_passbook_doc",
            'aadhaar_bank_seeding_doc' => "VARCHAR(255) NULL DEFAULT NULL COMMENT 'Path to Aadhaar bank seeding proof' AFTER income_certificate_doc",
        ];

        foreach ($columns as $name => $definition) {
            if (studentsTableHasColumn($conn, $name)) {
                continue;
            }
            if (!$conn->query("ALTER TABLE students ADD COLUMN $name $definition")) {
                throw new RuntimeException('Failed to add column ' . $name . ': ' . $conn->error);
            }
        }
    }

    function hasTwelfthCertificateDocColumn(mysqli $conn): bool {
        static $has = null;
        if ($has !== null) {
            return $has;
        }
        $has = studentsTableHasColumn($conn, 'twelfth_certificate_doc');
        return $has;
    }

    function ensureTwelfthCertificateDocColumn(mysqli $conn): void {
        if (hasTwelfthCertificateDocColumn($conn)) {
            return;
        }
        if (!studentsTableHasColumn($conn, 'twelfth_marksheet_doc')) {
            throw new RuntimeException('twelfth_marksheet_doc column is missing. Run document categories migration first.');
        }
        $sql = "ALTER TABLE students ADD COLUMN twelfth_certificate_doc VARCHAR(255) NULL DEFAULT NULL COMMENT 'Path to 12th certificate' AFTER tenth_marksheet_doc";
        if (!$conn->query($sql)) {
            throw new RuntimeException('Failed to add twelfth_certificate_doc column: ' . $conn->error);
        }
    }

    function getSchemesForCourse(mysqli $conn, int $courseId): array {
        if ($courseId <= 0) {
            return [];
        }
        $table = $conn->query("SHOW TABLES LIKE 'course_schemes'");
        if (!$table || $table->num_rows === 0) {
            return [];
        }
        if (!function_exists('getCourseIdsWithSameName')) {
            require_once __DIR__ . '/batch_assignment_helper.php';
        }
        $courseIds = function_exists('getCourseIdsWithSameName')
            ? getCourseIdsWithSameName($conn, $courseId)
            : [$courseId];
        $courseIds = array_values(array_unique(array_filter(array_map('intval', $courseIds), static fn (int $id): bool => $id > 0)));
        if ($courseIds === []) {
            $courseIds = [$courseId];
        }
        $placeholders = implode(',', array_fill(0, count($courseIds), '?'));
        $sql = "SELECT DISTINCT s.id, s.scheme_name, s.scheme_code, s.status
                FROM schemes s
                INNER JOIN course_schemes cs ON cs.scheme_id = s.id
                WHERE cs.course_id IN ({$placeholders})
                AND LOWER(s.status) = 'active'
                ORDER BY s.scheme_name ASC";
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return [];
        }
        $types = str_repeat('i', count($courseIds));
        $stmt->bind_param($types, ...$courseIds);
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = [];
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
        $stmt->close();
        return $rows;
    }

    function validateSchemeForCourse(mysqli $conn, int $courseId, ?int $schemeId): bool {
        if ($schemeId === null || $schemeId <= 0) {
            return true;
        }
        $schemes = getSchemesForCourse($conn, $courseId);
        foreach ($schemes as $s) {
            if ((int)$s['id'] === $schemeId) {
                return true;
            }
        }
        return false;
    }

    function schemeIdsMatch(?int $a, ?int $b): bool {
        return ($a === null && $b === null) || ($a !== null && $b !== null && $a === $b);
    }

    /**
     * Whether a student enrollment can be assigned to a batch (scheme rules).
     * Students without a scheme may join any batch for their course; scheme is inherited from the batch.
     */
    function canAssignStudentSchemeToBatch(?int $studentScheme, ?int $batchScheme): bool {
        if ($studentScheme === null) {
            return true;
        }
        return schemeIdsMatch($studentScheme, $batchScheme);
    }

    function isAadharEnrolledInCourseScheme(mysqli $conn, string $aadhar, int $courseId, ?int $schemeId = null): bool {
        $aadhar = normalizeAadhar($aadhar);
        if ($aadhar === '' || $courseId <= 0) {
            return false;
        }
        $schemeId = normalizeEnrollmentSchemeId($schemeId);

        if (isMultiCourseSystemInstalled($conn) && hasSchemeEnrollmentColumns($conn)) {
            if ($schemeId === null) {
                $sql = "SELECT se.id FROM student_enrollments se
                        INNER JOIN student_accounts sa ON sa.id = se.account_id
                        WHERE sa.aadhar = ? AND se.course_id = ?
                        AND se.scheme_id IS NULL
                        AND se.status NOT IN ('rejected', 'cancelled', 'inactive')
                        LIMIT 1";
                $stmt = $conn->prepare($sql);
                if ($stmt) {
                    $stmt->bind_param('si', $aadhar, $courseId);
                    $stmt->execute();
                    $found = $stmt->get_result()->num_rows > 0;
                    $stmt->close();
                    if ($found) {
                        return true;
                    }
                }
            } else {
                $sql = "SELECT se.id FROM student_enrollments se
                        INNER JOIN student_accounts sa ON sa.id = se.account_id
                        WHERE sa.aadhar = ? AND se.course_id = ? AND se.scheme_id = ?
                        AND se.status NOT IN ('rejected', 'cancelled', 'inactive')
                        LIMIT 1";
                $stmt = $conn->prepare($sql);
                if ($stmt) {
                    $stmt->bind_param('sii', $aadhar, $courseId, $schemeId);
                    $stmt->execute();
                    $found = $stmt->get_result()->num_rows > 0;
                    $stmt->close();
                    if ($found) {
                        return true;
                    }
                }
            }
        }

        if (hasSchemeEnrollmentColumns($conn)) {
            if ($schemeId === null) {
                $stmt = $conn->prepare("SELECT id FROM students
                    WHERE REPLACE(REPLACE(aadhar,' ',''),'-','') = ?
                    AND course_id = ? AND scheme_id IS NULL
                    AND LOWER(status) NOT IN ('rejected', 'inactive')
                    LIMIT 1");
                if ($stmt) {
                    $stmt->bind_param('si', $aadhar, $courseId);
                    $stmt->execute();
                    $found = $stmt->get_result()->num_rows > 0;
                    $stmt->close();
                    return $found;
                }
            } else {
                $stmt = $conn->prepare("SELECT id FROM students
                    WHERE REPLACE(REPLACE(aadhar,' ',''),'-','') = ?
                    AND course_id = ? AND scheme_id = ?
                    AND LOWER(status) NOT IN ('rejected', 'inactive')
                    LIMIT 1");
                if ($stmt) {
                    $stmt->bind_param('sii', $aadhar, $courseId, $schemeId);
                    $stmt->execute();
                    $found = $stmt->get_result()->num_rows > 0;
                    $stmt->close();
                    return $found;
                }
            }
            return false;
        }

        return isAadharEnrolledInCourseLegacy($conn, $aadhar, $courseId);
    }

    function isAadharEnrolledInCourseLegacy(mysqli $conn, string $aadhar, int $courseId): bool {
        $aadhar = normalizeAadhar($aadhar);
        if ($aadhar === '' || $courseId <= 0) {
            return false;
        }

        if (isMultiCourseSystemInstalled($conn)) {
            $sql = "SELECT se.id FROM student_enrollments se
                    INNER JOIN student_accounts sa ON sa.id = se.account_id
                    WHERE sa.aadhar = ? AND se.course_id = ?
                    AND se.status NOT IN ('rejected', 'cancelled', 'inactive')
                    LIMIT 1";
            $stmt = $conn->prepare($sql);
            if ($stmt) {
                $stmt->bind_param('si', $aadhar, $courseId);
                $stmt->execute();
                if ($stmt->get_result()->num_rows > 0) {
                    $stmt->close();
                    return true;
                }
                $stmt->close();
            }
        }

        $stmt = $conn->prepare("SELECT id FROM students
            WHERE REPLACE(REPLACE(aadhar,' ',''),'-','') = ?
            AND course_id = ?
            AND LOWER(status) NOT IN ('rejected')
            LIMIT 1");
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('si', $aadhar, $courseId);
        $stmt->execute();
        $found = $stmt->get_result()->num_rows > 0;
        $stmt->close();
        return $found;
    }

    function isAadharEnrolledInCourse(mysqli $conn, string $aadhar, int $courseId): bool {
        if (hasSchemeEnrollmentColumns($conn)) {
            return false;
        }
        return isAadharEnrolledInCourseLegacy($conn, $aadhar, $courseId);
    }

    function getEnrolledSchemeIdsForCourse(mysqli $conn, string $aadhar, int $courseId): array {
        $aadhar = normalizeAadhar($aadhar);
        $ids = [];
        if ($aadhar === '' || $courseId <= 0) {
            return $ids;
        }

        $stmt = $conn->prepare("SELECT DISTINCT scheme_id FROM students
            WHERE REPLACE(REPLACE(aadhar,' ',''),'-','') = ?
            AND course_id = ?
            AND LOWER(status) NOT IN ('rejected')
            AND scheme_id IS NOT NULL");
        if ($stmt) {
            $stmt->bind_param('si', $aadhar, $courseId);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $ids[] = (int)$row['scheme_id'];
            }
            $stmt->close();
        }

        if (isMultiCourseSystemInstalled($conn)) {
            $sql = "SELECT DISTINCT se.scheme_id FROM student_enrollments se
                    INNER JOIN student_accounts sa ON sa.id = se.account_id
                    WHERE sa.aadhar = ? AND se.course_id = ?
                    AND se.status NOT IN ('rejected', 'cancelled', 'inactive')
                    AND se.scheme_id IS NOT NULL";
            $enrStmt = $conn->prepare($sql);
            if ($enrStmt) {
                $enrStmt->bind_param('si', $aadhar, $courseId);
                $enrStmt->execute();
                $res = $enrStmt->get_result();
                while ($row = $res->fetch_assoc()) {
                    $ids[] = (int)$row['scheme_id'];
                }
                $enrStmt->close();
            }
        }

        $ids = array_values(array_unique(array_filter($ids, function ($id) {
            return $id > 0;
        })));

        $nullEnrollment = false;
        $nullStmt = $conn->prepare("SELECT id FROM students
            WHERE REPLACE(REPLACE(aadhar,' ',''),'-','') = ?
            AND course_id = ? AND scheme_id IS NULL
            AND LOWER(status) NOT IN ('rejected') LIMIT 1");
        if ($nullStmt) {
            $nullStmt->bind_param('si', $aadhar, $courseId);
            $nullStmt->execute();
            $nullEnrollment = $nullStmt->get_result()->num_rows > 0;
            $nullStmt->close();
        }
        if ($nullEnrollment) {
            $ids[] = 0;
        }

        return array_values(array_unique($ids));
    }

    /**
     * Create or update student_enrollments row for a students record (keeps scheme list in sync).
     */
    function syncStudentEnrollmentRecord(mysqli $conn, int $studentRecordId): void {
        if (!isMultiCourseSystemInstalled($conn)) {
            return;
        }
        $stmt = $conn->prepare('SELECT id, account_id, course_id, scheme_id, status FROM students WHERE id = ? LIMIT 1');
        if (!$stmt) {
            return;
        }
        $stmt->bind_param('i', $studentRecordId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row || empty($row['course_id'])) {
            return;
        }

        $accountId = (int)($row['account_id'] ?? 0);
        if ($accountId <= 0) {
            $legacy = $conn->prepare('SELECT student_id, aadhar FROM students WHERE id = ? LIMIT 1');
            if ($legacy) {
                $legacy->bind_param('i', $studentRecordId);
                $legacy->execute();
                $leg = $legacy->get_result()->fetch_assoc();
                $legacy->close();
                if ($leg) {
                    $account = resolveStudentAccount($conn, (string)$leg['student_id']);
                    if ($account) {
                        $accountId = (int)$account['id'];
                        linkStudentRecordToAccount($conn, $studentRecordId, $accountId);
                    }
                }
            }
        }
        if ($accountId <= 0) {
            return;
        }

        ensureSchemeEnrollmentUniqueIndex($conn);
        $courseId = (int)$row['course_id'];
        if (!enrollmentCourseExists($conn, $courseId)) {
            error_log("syncStudentEnrollmentRecord: skip student_record_id={$studentRecordId} invalid course_id={$courseId}");
            return;
        }
        $schemeId = normalizeEnrollmentSchemeId($row['scheme_id'] ?? null);
        $status = (string)($row['status'] ?? 'pending');

        $check = $conn->prepare('SELECT id FROM student_enrollments WHERE student_record_id = ? AND course_id = ? LIMIT 1');
        if ($check) {
            $check->bind_param('ii', $studentRecordId, $courseId);
            $check->execute();
            $exists = $check->get_result()->fetch_assoc();
            $check->close();
            if ($exists) {
                $enrId = (int) $exists['id'];
                if (hasSchemeEnrollmentColumns($conn)) {
                    $schemeBind = $schemeId;
                    $upd = $conn->prepare('UPDATE student_enrollments SET scheme_id = ?, status = ?, account_id = ?, course_id = ? WHERE id = ?');
                    if ($upd) {
                        $upd->bind_param('isiii', $schemeBind, $status, $accountId, $courseId, $enrId);
                        $upd->execute();
                        $upd->close();
                    }
                }
                return;
            }
        }

        createStudentEnrollment($conn, $accountId, $courseId, $studentRecordId, $status, $schemeId);
    }

    /**
     * All scheme enrollments for a student ID + course (from students rows — source of truth for admin list).
     */
    function getEnrolledSchemesForStudentCourse(mysqli $conn, string $studentIdStr, int $courseId): array {
        $studentIdStr = trim($studentIdStr);
        if ($studentIdStr === '' || $courseId <= 0 || !hasSchemeEnrollmentColumns($conn)) {
            return [];
        }
        if (!function_exists('getCourseIdsWithSameName')) {
            require_once __DIR__ . '/batch_assignment_helper.php';
        }
        $courseIds = function_exists('getCourseIdsWithSameName')
            ? getCourseIdsWithSameName($conn, $courseId)
            : [$courseId];
        $courseIdIn = implode(',', array_map('intval', array_filter($courseIds, static fn (int $id): bool => $id > 0)));
        if ($courseIdIn === '') {
            $courseIdIn = (string) (int) $courseId;
        }
        $sql = "SELECT sch.id, sch.scheme_name, sch.scheme_code,
                       MIN(s.id) AS student_record_id
                FROM students s
                INNER JOIN schemes sch ON sch.id = s.scheme_id
                WHERE s.student_id = ? AND s.course_id IN ({$courseIdIn})
                AND LOWER(s.status) NOT IN ('rejected', 'inactive')
                GROUP BY sch.id, sch.scheme_name, sch.scheme_code
                ORDER BY sch.scheme_name ASC";
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param('s', $studentIdStr);
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = [];
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
        $stmt->close();
        return $rows;
    }

    /**
     * Scheme enrollments that were soft-removed (status inactive) — can be restored.
     */
    function getInactiveSchemeEnrollmentsForStudentCourse(mysqli $conn, string $studentIdStr, int $courseId): array {
        $studentIdStr = trim($studentIdStr);
        if ($studentIdStr === '' || $courseId <= 0 || !hasSchemeEnrollmentColumns($conn)) {
            return [];
        }
        $sql = "SELECT s.id AS student_record_id, sch.id, sch.scheme_name, sch.scheme_code
                FROM students s
                INNER JOIN schemes sch ON sch.id = s.scheme_id
                WHERE s.student_id = ? AND s.course_id = ?
                AND LOWER(s.status) = 'inactive'
                ORDER BY sch.scheme_name ASC";
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param('si', $studentIdStr, $courseId);
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = [];
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
        $stmt->close();
        return $rows;
    }

    /**
     * Whether an enrollment row has any batch assignment (primary or batch_students).
     */
    function enrollmentRecordHasBatches(mysqli $conn, int $recordId): bool {
        if ($recordId <= 0) {
            return false;
        }

        $stmt = $conn->prepare('SELECT batch_id FROM students WHERE id = ? LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('i', $recordId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!empty($row['batch_id'])) {
                return true;
            }
        }

        $hasRecordCol = $conn->query("SHOW COLUMNS FROM batch_students LIKE 'student_record_id'");
        $useRecordCol = ($hasRecordCol && $hasRecordCol->num_rows > 0);

        if ($useRecordCol) {
            $bs = $conn->prepare('SELECT id FROM batch_students WHERE student_record_id = ? OR student_id = ? LIMIT 1');
            if ($bs) {
                $bs->bind_param('ii', $recordId, $recordId);
                $bs->execute();
                $has = $bs->get_result()->num_rows > 0;
                $bs->close();
                if ($has) {
                    return true;
                }
            }
        } else {
            $bs = $conn->prepare('SELECT id FROM batch_students WHERE student_id = ? LIMIT 1');
            if ($bs) {
                $bs->bind_param('i', $recordId);
                $bs->execute();
                $has = $bs->get_result()->num_rows > 0;
                $bs->close();
                if ($has) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Delete one scheme-specific enrollment row when the student still has other scheme rows.
     */
    function adminDeleteSchemeEnrollmentRow(mysqli $conn, int $studentRecordId): array {
        if ($studentRecordId <= 0) {
            return ['success' => false, 'message' => 'Invalid enrollment record.'];
        }

        if (enrollmentRecordHasBatches($conn, $studentRecordId)) {
            return [
                'success' => false,
                'message' => 'Cannot clear scheme: student is assigned to a batch. Remove from batch first.',
            ];
        }

        if (isMultiCourseSystemInstalled($conn)) {
            $enr = $conn->prepare('DELETE FROM student_enrollments WHERE student_record_id = ?');
            if ($enr) {
                $enr->bind_param('i', $studentRecordId);
                $enr->execute();
                $enr->close();
            }
        }

        $del = $conn->prepare('DELETE FROM students WHERE id = ?');
        if (!$del) {
            return ['success' => false, 'message' => $conn->error];
        }
        $del->bind_param('i', $studentRecordId);
        if (!$del->execute() || $del->affected_rows <= 0) {
            $err = $del->error;
            $del->close();
            return ['success' => false, 'message' => $err ?: 'Could not update enrollment.'];
        }
        $del->close();

        return ['success' => true, 'message' => 'Scheme enrollment cleared.'];
    }

    /**
     * Remove stale batch_students rows for one enrollment in a course (keep one section).
     */
    function pruneStudentBatchLinksForCourse(mysqli $conn, int $studentRecordId, int $courseId, int $keepBatchId = 0): int {
        if ($studentRecordId <= 0 || $courseId <= 0) {
            return 0;
        }
        if (!($t = $conn->query("SHOW TABLES LIKE 'batch_students'")) || $t->num_rows === 0) {
            return 0;
        }

        $studentIdStr = '';
        $sidStmt = $conn->prepare('SELECT student_id FROM students WHERE id = ? LIMIT 1');
        if ($sidStmt) {
            $sidStmt->bind_param('i', $studentRecordId);
            $sidStmt->execute();
            $sidRow = $sidStmt->get_result()->fetch_assoc();
            $sidStmt->close();
            $studentIdStr = trim((string) ($sidRow['student_id'] ?? ''));
        }

        $hasRecordCol = ($col = $conn->query("SHOW COLUMNS FROM batch_students LIKE 'student_record_id'")) && $col->num_rows > 0;
        $sql = 'DELETE bs FROM batch_students bs
                INNER JOIN batches bb ON bb.id = bs.batch_id
                WHERE bb.course_id = ?';
        $types = 'i';
        $params = [$courseId];
        if ($keepBatchId > 0) {
            $sql .= ' AND bs.batch_id <> ?';
            $types .= 'i';
            $params[] = $keepBatchId;
        }
        if ($hasRecordCol) {
            $sql .= ' AND (bs.student_record_id = ?';
            $types .= 'i';
            $params[] = $studentRecordId;
            if ($studentIdStr !== '') {
                $sql .= ' OR LOWER(TRIM(CAST(bs.student_id AS CHAR))) = LOWER(?)';
                $types .= 's';
                $params[] = $studentIdStr;
            }
            $sql .= ')';
        } elseif ($studentIdStr !== '') {
            $sql .= ' AND LOWER(TRIM(CAST(bs.student_id AS CHAR))) = LOWER(?)';
            $types .= 's';
            $params[] = $studentIdStr;
        } else {
            return 0;
        }

        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $removed = $stmt->affected_rows;
        $stmt->close();
        return max(0, (int) $removed);
    }

    /**
     * Align batch_students with each active enrollment's current students.batch_id.
     */
    function reconcileStudentBatchLinksForStudent(mysqli $conn, string $studentIdStr): int {
        $studentIdStr = trim($studentIdStr);
        if ($studentIdStr === '') {
            return 0;
        }
        $stmt = $conn->prepare("SELECT id, course_id, batch_id
            FROM students
            WHERE LOWER(TRIM(student_id)) = LOWER(?)
              AND LOWER(IFNULL(status,'')) NOT IN ('inactive', 'rejected')");
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('s', $studentIdStr);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $fixed = 0;
        foreach ($rows as $row) {
            $recordId = (int) ($row['id'] ?? 0);
            $courseId = (int) ($row['course_id'] ?? 0);
            $batchId = (int) ($row['batch_id'] ?? 0);
            if ($recordId <= 0 || $courseId <= 0) {
                continue;
            }
            $fixed += pruneStudentBatchLinksForCourse($conn, $recordId, $courseId, $batchId);
        }
        return $fixed;
    }

    /**
     * Remove batch links for one enrollment record before course/scheme deletion.
     */
    function clearEnrollmentRecordBatchLinks(mysqli $conn, int $recordId): void {
        if ($recordId <= 0) {
            return;
        }

        if (function_exists('getBatchesForStudentRecord') && function_exists('removeStudentFromBatch')) {
            $batches = getBatchesForStudentRecord($conn, $recordId);
            foreach ($batches as $batch) {
                removeStudentFromBatch($recordId, (int)($batch['id'] ?? 0), $conn);
            }
        }

        $studentIdStr = '';
        $sidStmt = $conn->prepare('SELECT student_id FROM students WHERE id = ? LIMIT 1');
        if ($sidStmt) {
            $sidStmt->bind_param('i', $recordId);
            $sidStmt->execute();
            $sidRow = $sidStmt->get_result()->fetch_assoc();
            $sidStmt->close();
            $studentIdStr = trim((string) ($sidRow['student_id'] ?? ''));
        }

        $hasRecordCol = $conn->query("SHOW COLUMNS FROM batch_students LIKE 'student_record_id'");
        if ($hasRecordCol && $hasRecordCol->num_rows > 0) {
            if ($studentIdStr !== '') {
                $bs = $conn->prepare('DELETE FROM batch_students WHERE student_record_id = ? OR LOWER(TRIM(CAST(student_id AS CHAR))) = LOWER(?)');
                if ($bs) {
                    $bs->bind_param('is', $recordId, $studentIdStr);
                    $bs->execute();
                    $bs->close();
                }
            } else {
                $bs = $conn->prepare('DELETE FROM batch_students WHERE student_record_id = ?');
                if ($bs) {
                    $bs->bind_param('i', $recordId);
                    $bs->execute();
                    $bs->close();
                }
            }
        } elseif ($studentIdStr !== '') {
            $bs = $conn->prepare('DELETE FROM batch_students WHERE LOWER(TRIM(CAST(student_id AS CHAR))) = LOWER(?)');
            if ($bs) {
                $bs->bind_param('s', $studentIdStr);
                $bs->execute();
                $bs->close();
            }
        }

        $upd = $conn->prepare('UPDATE students SET batch_id = NULL WHERE id = ?');
        if ($upd) {
            $upd->bind_param('i', $recordId);
            $upd->execute();
            $upd->close();
        }
    }

    /**
     * Remove a student from one course only; other course enrollments stay intact.
     */
    function adminRemoveStudentFromCourse(mysqli $conn, string $studentIdStr, int $courseId): array {
        $studentIdStr = trim($studentIdStr);
        $courseId = (int)$courseId;

        if ($studentIdStr === '' || $courseId <= 0) {
            return ['success' => false, 'message' => 'Invalid student or course.'];
        }

        $courseName = 'this course';
        $courseStmt = $conn->prepare('SELECT course_name FROM courses WHERE id = ? LIMIT 1');
        if ($courseStmt) {
            $courseStmt->bind_param('i', $courseId);
            $courseStmt->execute();
            $courseRow = $courseStmt->get_result()->fetch_assoc();
            $courseStmt->close();
            if (!empty($courseRow['course_name'])) {
                $courseName = (string)$courseRow['course_name'];
            }
        }

        $matchSql = function_exists('studentCourseMatchSql')
            ? studentCourseMatchSql('s', $courseId)
            : 's.course_id = ' . $courseId;
        $recordStmt = $conn->prepare("SELECT s.id, s.course_id FROM students s WHERE s.student_id = ? AND {$matchSql}");
        if (!$recordStmt) {
            return ['success' => false, 'message' => $conn->error];
        }
        $recordStmt->bind_param('s', $studentIdStr);
        $recordStmt->execute();
        $res = $recordStmt->get_result();
        $deleteIds = [];
        $detachIds = [];
        while ($row = $res->fetch_assoc()) {
            $recordId = (int) ($row['id'] ?? 0);
            $rowCourseId = (int) ($row['course_id'] ?? 0);
            if ($recordId <= 0) {
                continue;
            }
            if ($rowCourseId === $courseId || $rowCourseId <= 0) {
                $deleteIds[] = $recordId;
            } else {
                $detachIds[] = $recordId;
            }
        }
        $recordStmt->close();

        if ($deleteIds === [] && $detachIds === []) {
            return ['success' => false, 'message' => 'No enrollment found for ' . $courseName . '.'];
        }

        if (!ensureStudentCourseRemovalArchive($conn)) {
            return ['success' => false, 'message' => 'Could not prepare the recovery archive. The course enrollment was not removed.'];
        }
        if ($deleteIds !== [] && !archiveStudentCourseRecords($conn, $studentIdStr, $courseId, $courseName, $deleteIds, 'delete')) {
            return ['success' => false, 'message' => 'Could not save a recovery copy. The course enrollment was not removed.'];
        }
        if ($detachIds !== [] && !archiveStudentCourseRecords($conn, $studentIdStr, $courseId, $courseName, $detachIds, 'detach')) {
            return ['success' => false, 'message' => 'Could not save a recovery copy. The course enrollment was not removed.'];
        }

        $recordIds = $deleteIds;
        foreach ($recordIds as $recordId) {
            clearEnrollmentRecordBatchLinks($conn, $recordId);

            if (isMultiCourseSystemInstalled($conn)) {
                $enr = $conn->prepare('DELETE FROM student_enrollments WHERE student_record_id = ?');
                if ($enr) {
                    $enr->bind_param('i', $recordId);
                    $enr->execute();
                    $enr->close();
                }
            }

            $del = $conn->prepare('DELETE FROM students WHERE id = ?');
            if (!$del) {
                return ['success' => false, 'message' => $conn->error];
            }
            $del->bind_param('i', $recordId);
            if (!$del->execute()) {
                $err = $del->error;
                $del->close();
                return ['success' => false, 'message' => $err ?: 'Could not remove course enrollment.'];
            }
            $del->close();
        }

        foreach ($detachIds as $recordId) {
            if (isMultiCourseSystemInstalled($conn)) {
                $enr = $conn->prepare('DELETE FROM student_enrollments WHERE student_record_id = ? AND course_id = ?');
                if ($enr) {
                    $enr->bind_param('ii', $recordId, $courseId);
                    $enr->execute();
                    $enr->close();
                }
            }
            $recordIdStr = (string) $recordId;
            $bs = $conn->prepare(
                'DELETE bs FROM batch_students bs
                 INNER JOIN batches b ON b.id = bs.batch_id
                 WHERE b.course_id = ?
                   AND (bs.student_record_id = ?
                        OR LOWER(TRIM(CAST(bs.student_id AS CHAR))) = LOWER(?)
                        OR LOWER(TRIM(CAST(bs.student_id AS CHAR))) = LOWER(?))'
            );
            if ($bs) {
                $bs->bind_param('iiss', $courseId, $recordId, $recordIdStr, $studentIdStr);
                $bs->execute();
                $bs->close();
            }
            $clearBatch = $conn->prepare(
                'UPDATE students s
                 INNER JOIN batches b ON b.id = s.batch_id
                 SET s.batch_id = NULL
                 WHERE s.id = ? AND b.course_id = ?'
            );
            if ($clearBatch) {
                $clearBatch->bind_param('ii', $recordId, $courseId);
                $clearBatch->execute();
                $clearBatch->close();
            }
        }

        if (isMultiCourseSystemInstalled($conn)) {
            $account = getAccountByStudentId($conn, $studentIdStr);
            if ($account) {
                $accountId = (int)$account['id'];
                $sweep = $conn->prepare('DELETE FROM student_enrollments WHERE account_id = ? AND course_id = ?');
                if ($sweep) {
                    $sweep->bind_param('ii', $accountId, $courseId);
                    $sweep->execute();
                    $sweep->close();
                }
            }
        }

        $remainingCourses = 0;
        $remainStmt = $conn->prepare("SELECT COUNT(DISTINCT course_id) AS total
            FROM students
            WHERE student_id = ?
            AND LOWER(status) NOT IN ('inactive')");
        if ($remainStmt) {
            $remainStmt->bind_param('s', $studentIdStr);
            $remainStmt->execute();
            $remainRow = $remainStmt->get_result()->fetch_assoc();
            $remainStmt->close();
            $remainingCourses = (int)($remainRow['total'] ?? 0);
        }

        $message = 'Student removed from ' . $courseName . '.';
        if ($remainingCourses > 0) {
            $message .= ' The student still has ' . $remainingCourses . ' other course enrollment(s).';
        } else {
            $message .= ' No other active course enrollments remain for this student ID.';
        }

        if (file_exists(__DIR__ . '/activity_logger.php')) {
            require_once __DIR__ . '/activity_logger.php';
            if (function_exists('logStudentAdminActivity')) {
                logStudentAdminActivity(
                    $conn,
                    'student_remove_course',
                    'Removed student ' . $studentIdStr . ' from course "' . $courseName . '".',
                    $studentIdStr,
                    $studentIdStr,
                    [
                        'source' => 'manage_students',
                        'course_id' => $courseId,
                        'course_name' => $courseName,
                        'remaining_courses' => $remainingCourses,
                        'removed_record_ids' => $recordIds,
                    ]
                );
            }
        }

        return [
            'success' => true,
            'message' => $message,
            'remaining_courses' => $remainingCourses,
        ];
    }

    function ensureStudentCourseRemovalArchive(mysqli $conn): bool
    {
        static $ready = null;
        if ($ready === true) {
            return true;
        }
        $sql = "CREATE TABLE IF NOT EXISTS student_course_removals (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            student_id VARCHAR(120) NOT NULL,
            student_name VARCHAR(255) DEFAULT NULL,
            course_id INT NOT NULL DEFAULT 0,
            course_name VARCHAR(255) DEFAULT NULL,
            student_record_ids VARCHAR(255) DEFAULT NULL,
            snapshot_json LONGTEXT NOT NULL,
            removed_by VARCHAR(150) DEFAULT NULL,
            removed_by_role VARCHAR(100) DEFAULT NULL,
            removed_at DATETIME NOT NULL,
            restored_at DATETIME DEFAULT NULL,
            restored_by VARCHAR(150) DEFAULT NULL,
            PRIMARY KEY (id),
            KEY idx_scr_student (student_id),
            KEY idx_scr_course (course_id),
            KEY idx_scr_restored (restored_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        $ok = (bool) $conn->query($sql);
        $ready = $ok;
        return $ok;
    }

    function studentCourseRemovalTableExists(mysqli $conn, string $table): bool
    {
        $allowed = ['students', 'student_enrollments', 'batch_students'];
        if (!in_array($table, $allowed, true)) {
            return false;
        }
        $res = $conn->query("SHOW TABLES LIKE '" . $conn->real_escape_string($table) . "'");
        return $res && $res->num_rows > 0;
    }

    function studentCourseRemovalFetchRows(mysqli $conn, string $table, string $column, array $ids): array
    {
        if (!studentCourseRemovalTableExists($conn, $table)) {
            return [];
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function ($id) {
            return $id > 0;
        })));
        if ($ids === []) {
            return [];
        }
        $colRes = $conn->query("SHOW COLUMNS FROM `{$table}` LIKE '" . $conn->real_escape_string($column) . "'");
        if (!$colRes || $colRes->num_rows === 0) {
            return [];
        }
        $in = implode(',', $ids);
        $res = $conn->query("SELECT * FROM `{$table}` WHERE `{$column}` IN ({$in})");
        if (!$res) {
            return [];
        }
        $rows = [];
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
        return $rows;
    }

    function archiveStudentCourseRecords(
        mysqli $conn,
        string $studentIdStr,
        int $courseId,
        string $courseName,
        array $recordIds,
        string $mode = 'delete'
    ): bool {
        $mode = $mode === 'detach' ? 'detach' : 'delete';
        $recordIds = array_values(array_unique(array_filter(array_map('intval', $recordIds))));
        if ($recordIds === []) {
            return false;
        }

        $studentRows = studentCourseRemovalFetchRows($conn, 'students', 'id', $recordIds);
        if ($studentRows === []) {
            return false;
        }

        $studentName = trim((string) ($studentRows[0]['name'] ?? ''));
        $enrollmentRows = studentCourseRemovalFetchRows($conn, 'student_enrollments', 'student_record_id', $recordIds);
        $batchRows = studentCourseRemovalFetchRows($conn, 'batch_students', 'student_record_id', $recordIds);
        if ($mode === 'detach') {
            $enrollmentRows = array_values(array_filter($enrollmentRows, static function ($row) use ($courseId) {
                return (int) ($row['course_id'] ?? 0) === $courseId;
            }));
            $courseBatchIds = [];
            $batchStmt = $conn->prepare('SELECT id FROM batches WHERE course_id = ?');
            if ($batchStmt) {
                $batchStmt->bind_param('i', $courseId);
                $batchStmt->execute();
                $batchRes = $batchStmt->get_result();
                while ($batchRow = $batchRes->fetch_assoc()) {
                    $bid = (int) ($batchRow['id'] ?? 0);
                    if ($bid > 0) {
                        $courseBatchIds[$bid] = true;
                    }
                }
                $batchStmt->close();
            }
            $batchRows = array_values(array_filter($batchRows, static function ($row) use ($courseBatchIds) {
                return isset($courseBatchIds[(int) ($row['batch_id'] ?? 0)]);
            }));
        }

        $snapshot = json_encode([
            'removal_mode' => $mode,
            'students' => $studentRows,
            'student_enrollments' => $enrollmentRows,
            'batch_students' => $batchRows,
        ], JSON_UNESCAPED_UNICODE);
        if (!is_string($snapshot) || $snapshot === '') {
            return false;
        }

        $recordIdCsv = implode(',', $recordIds);
        $removedBy = (string) ($_SESSION['admin'] ?? 'Admin');
        $removedRole = (string) ($_SESSION['admin_role'] ?? '');
        $stmt = $conn->prepare(
            'INSERT INTO student_course_removals
             (student_id, student_name, course_id, course_name, student_record_ids, snapshot_json, removed_by, removed_by_role, removed_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())'
        );
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param(
            'ssisssss',
            $studentIdStr,
            $studentName,
            $courseId,
            $courseName,
            $recordIdCsv,
            $snapshot,
            $removedBy,
            $removedRole
        );
        $ok = $stmt->execute();
        $stmt->close();
        return $ok;
    }

    function studentCourseRemovalInsertRow(mysqli $conn, string $table, array $row, bool $keepId = false): ?int
    {
        if (!studentCourseRemovalTableExists($conn, $table) || $row === []) {
            return null;
        }
        $colRes = $conn->query("SHOW COLUMNS FROM `{$table}`");
        if (!$colRes) {
            return null;
        }
        $allowed = [];
        while ($col = $colRes->fetch_assoc()) {
            $allowed[$col['Field']] = true;
        }

        $originalId = (int) ($row['id'] ?? 0);
        if ($keepId && $originalId > 0 && isset($allowed['id'])) {
            $chk = $conn->prepare("SELECT id FROM `{$table}` WHERE id = ? LIMIT 1");
            if ($chk) {
                $chk->bind_param('i', $originalId);
                $chk->execute();
                $exists = (bool) $chk->get_result()->fetch_row();
                $chk->close();
                if ($exists) {
                    $keepId = false;
                }
            }
        }

        $sets = [];
        foreach ($row as $field => $value) {
            if (!isset($allowed[$field])) {
                continue;
            }
            if ($field === 'id' && !$keepId) {
                continue;
            }
            if ($value === null) {
                $sets[] = '`' . $field . '` = NULL';
            } else {
                $sets[] = '`' . $field . "` = '" . $conn->real_escape_string((string) $value) . "'";
            }
        }
        if ($sets === []) {
            return null;
        }
        $sql = "INSERT INTO `{$table}` SET " . implode(', ', $sets);
        if (!$conn->query($sql)) {
            return null;
        }
        if ($keepId && $originalId > 0) {
            return $originalId;
        }
        return (int) $conn->insert_id;
    }

    function adminRestoreStudentCourseRemoval(mysqli $conn, int $removalId): array
    {
        if ($removalId <= 0) {
            return ['success' => false, 'message' => 'Invalid recovery record.'];
        }
        if (!ensureStudentCourseRemovalArchive($conn)) {
            return ['success' => false, 'message' => 'Recovery archive is not available.'];
        }

        $stmt = $conn->prepare('SELECT * FROM student_course_removals WHERE id = ? LIMIT 1');
        if (!$stmt) {
            return ['success' => false, 'message' => $conn->error];
        }
        $stmt->bind_param('i', $removalId);
        $stmt->execute();
        $removal = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$removal) {
            return ['success' => false, 'message' => 'Recovery record not found.'];
        }
        if (!empty($removal['restored_at'])) {
            return ['success' => false, 'message' => 'This enrollment was already restored.'];
        }

        $studentIdStr = trim((string) ($removal['student_id'] ?? ''));
        $courseId = (int) ($removal['course_id'] ?? 0);
        $courseName = trim((string) ($removal['course_name'] ?? 'this course'));
        $snapshot = json_decode((string) ($removal['snapshot_json'] ?? ''), true);
        if ($studentIdStr === '' || $courseId <= 0 || !is_array($snapshot)) {
            return ['success' => false, 'message' => 'Recovery copy is incomplete.'];
        }

        $dup = $conn->prepare(
            "SELECT id FROM students
             WHERE student_id = ? AND course_id = ?
               AND LOWER(IFNULL(status,'')) NOT IN ('rejected')
             LIMIT 1"
        );
        if ($dup) {
            $dup->bind_param('si', $studentIdStr, $courseId);
            $dup->execute();
            $existing = $dup->get_result()->fetch_assoc();
            $dup->close();
            if ($existing) {
                return [
                    'success' => false,
                    'message' => 'This student is already enrolled in ' . $courseName . '. Restore is not needed.',
                ];
            }
        }

        $studentRows = is_array($snapshot['students'] ?? null) ? $snapshot['students'] : [];
        if (($snapshot['removal_mode'] ?? '') === 'detach') {
            $enrollmentRows = is_array($snapshot['student_enrollments'] ?? null) ? $snapshot['student_enrollments'] : [];
            foreach ($enrollmentRows as $row) {
                if (is_array($row)) {
                    studentCourseRemovalInsertRow($conn, 'student_enrollments', $row, false);
                }
            }
            $batchRows = is_array($snapshot['batch_students'] ?? null) ? $snapshot['batch_students'] : [];
            foreach ($batchRows as $row) {
                if (is_array($row)) {
                    studentCourseRemovalInsertRow($conn, 'batch_students', $row, false);
                }
            }
            $restoredBy = (string) ($_SESSION['admin'] ?? 'Admin');
            $mark = $conn->prepare('UPDATE student_course_removals SET restored_at = NOW(), restored_by = ? WHERE id = ?');
            if ($mark) {
                $mark->bind_param('si', $restoredBy, $removalId);
                $mark->execute();
                $mark->close();
            }
            return [
                'success' => true,
                'message' => 'Restored ' . $studentIdStr . ' to ' . $courseName . '. Assign a batch again if needed.',
            ];
        }
        if ($studentRows === []) {
            return ['success' => false, 'message' => 'No student record was stored in the recovery copy.'];
        }

        $idMap = [];
        foreach ($studentRows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $oldId = (int) ($row['id'] ?? 0);
            $newId = studentCourseRemovalInsertRow($conn, 'students', $row, true);
            if (!$newId) {
                return ['success' => false, 'message' => 'Could not restore the student course record.'];
            }
            if ($oldId > 0) {
                $idMap[$oldId] = $newId;
            }
            if (function_exists('syncStudentEnrollmentRecord')) {
                syncStudentEnrollmentRecord($conn, $newId);
            }
        }

        $enrollmentRows = is_array($snapshot['student_enrollments'] ?? null) ? $snapshot['student_enrollments'] : [];
        foreach ($enrollmentRows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $oldRecordId = (int) ($row['student_record_id'] ?? 0);
            if ($oldRecordId > 0 && isset($idMap[$oldRecordId])) {
                $row['student_record_id'] = $idMap[$oldRecordId];
            }
            studentCourseRemovalInsertRow($conn, 'student_enrollments', $row, false);
        }

        $restoredBy = (string) ($_SESSION['admin'] ?? 'Admin');
        $mark = $conn->prepare('UPDATE student_course_removals SET restored_at = NOW(), restored_by = ? WHERE id = ?');
        if ($mark) {
            $mark->bind_param('si', $restoredBy, $removalId);
            $mark->execute();
            $mark->close();
        }

        if (file_exists(__DIR__ . '/activity_logger.php')) {
            require_once __DIR__ . '/activity_logger.php';
            if (function_exists('logStudentAdminActivity')) {
                logStudentAdminActivity(
                    $conn,
                    'student_restore_course',
                    'Restored student ' . $studentIdStr . ' to course "' . $courseName . '".',
                    $studentIdStr,
                    $studentIdStr,
                    [
                        'source' => 'removed_course_enrollments',
                        'course_id' => $courseId,
                        'course_name' => $courseName,
                        'removal_id' => $removalId,
                    ]
                );
            }
        }

        return [
            'success' => true,
            'message' => 'Restored ' . $studentIdStr . ' to ' . $courseName . '. Assign a batch again if needed.',
        ];
    }

    function countPendingStudentCourseRemovals(mysqli $conn, array $courseIds = []): int
    {
        if (!ensureStudentCourseRemovalArchive($conn)) {
            return 0;
        }
        $sql = 'SELECT COUNT(*) AS c FROM student_course_removals WHERE restored_at IS NULL';
        if ($courseIds !== []) {
            $ids = implode(',', array_map('intval', $courseIds));
            $sql .= " AND course_id IN ({$ids})";
        }
        $res = $conn->query($sql);
        if (!$res) {
            return 0;
        }
        return (int) ($res->fetch_assoc()['c'] ?? 0);
    }

    /**
     * Uncheck a scheme in Manage Schemes — clears to "Not set" or drops extra row; never hides the student.
     */
    function adminUnsetSchemeEnrollment(mysqli $conn, int $studentRecordId, int $schemeId, string $studentIdStr, int $courseId): array {
        if ($studentRecordId <= 0 || $schemeId <= 0) {
            return ['success' => false, 'message' => 'Invalid enrollment or scheme.'];
        }

        $stmt = $conn->prepare('SELECT s.id, s.scheme_id, sch.scheme_name
            FROM students s
            LEFT JOIN schemes sch ON sch.id = s.scheme_id
            WHERE s.id = ? AND LOWER(s.status) NOT IN ("rejected")
            LIMIT 1');
        if (!$stmt) {
            return ['success' => false, 'message' => $conn->error];
        }
        $stmt->bind_param('i', $studentRecordId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            return ['success' => false, 'message' => 'Enrollment record not found.'];
        }
        if ((int)($row['scheme_id'] ?? 0) !== $schemeId) {
            return ['success' => false, 'message' => 'Scheme enrollment record mismatch.'];
        }

        $schemeLabel = $row['scheme_name'] ?? 'scheme';

        if (enrollmentRecordHasBatches($conn, $studentRecordId)) {
            return [
                'success' => false,
                'message' => 'Cannot clear "' . $schemeLabel . '": student is assigned to a batch. Remove from batch first.',
            ];
        }

        $siblingStmt = $conn->prepare("SELECT COUNT(*) AS c FROM students
            WHERE student_id = ? AND course_id = ?
            AND id != ? AND scheme_id IS NOT NULL
            AND LOWER(status) NOT IN ('rejected', 'inactive')");
        $siblingCount = 0;
        if ($siblingStmt) {
            $siblingStmt->bind_param('sii', $studentIdStr, $courseId, $studentRecordId);
            $siblingStmt->execute();
            $siblingCount = (int)($siblingStmt->get_result()->fetch_assoc()['c'] ?? 0);
            $siblingStmt->close();
        }

        if ($siblingCount > 0) {
            $result = adminDeleteSchemeEnrollmentRow($conn, $studentRecordId);
            if ($result['success']) {
                $result['message'] = 'Cleared "' . $schemeLabel . '" from student (other schemes unchanged).';
            }
            return $result;
        }

        $upd = $conn->prepare("UPDATE students SET scheme_id = NULL, status = 'active' WHERE id = ? AND scheme_id = ?");
        if (!$upd) {
            return ['success' => false, 'message' => $conn->error];
        }
        $upd->bind_param('ii', $studentRecordId, $schemeId);
        if (!$upd->execute() || $upd->affected_rows <= 0) {
            $err = $upd->error;
            $upd->close();
            return ['success' => false, 'message' => $err ?: 'Could not clear scheme.'];
        }
        $upd->close();

        if (isMultiCourseSystemInstalled($conn)) {
            $enr = $conn->prepare("UPDATE student_enrollments SET scheme_id = NULL, status = 'active' WHERE student_record_id = ?");
            if ($enr) {
                $enr->bind_param('i', $studentRecordId);
                $enr->execute();
                $enr->close();
            }
        }

        syncStudentEnrollmentRecord($conn, $studentRecordId);

        return [
            'success' => true,
            'message' => 'Cleared "' . $schemeLabel . '". Scheme / Project will show as Not set.',
        ];
    }

    /**
     * @deprecated Use adminUnsetSchemeEnrollment — kept as alias for older callers.
     */
    function adminRemoveSchemeEnrollment(mysqli $conn, int $studentRecordId, int $schemeId): array {
        $stmt = $conn->prepare('SELECT student_id, course_id FROM students WHERE id = ? LIMIT 1');
        if (!$stmt) {
            return ['success' => false, 'message' => $conn->error];
        }
        $stmt->bind_param('i', $studentRecordId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) {
            return ['success' => false, 'message' => 'Enrollment record not found.'];
        }
        return adminUnsetSchemeEnrollment(
            $conn,
            $studentRecordId,
            $schemeId,
            (string)$row['student_id'],
            (int)$row['course_id']
        );
    }

    /**
     * Restore a soft-removed scheme enrollment row.
     */
    function adminRestoreSchemeEnrollment(mysqli $conn, int $studentRecordId): array {
        if ($studentRecordId <= 0) {
            return ['success' => false, 'message' => 'Invalid enrollment record.'];
        }

        $stmt = $conn->prepare('SELECT s.id, s.student_id, s.course_id, s.scheme_id, s.status, sch.scheme_name
            FROM students s
            LEFT JOIN schemes sch ON sch.id = s.scheme_id
            WHERE s.id = ? LIMIT 1');
        if (!$stmt) {
            return ['success' => false, 'message' => $conn->error];
        }
        $stmt->bind_param('i', $studentRecordId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            return ['success' => false, 'message' => 'Enrollment record not found.'];
        }
        if (strtolower($row['status'] ?? '') !== 'inactive') {
            return ['success' => false, 'message' => 'This enrollment is not in removed state.'];
        }

        $schemeId = (int)($row['scheme_id'] ?? 0);
        $courseId = (int)($row['course_id'] ?? 0);
        $studentIdStr = (string)$row['student_id'];

        if ($schemeId > 0 && $courseId > 0) {
            $dup = $conn->prepare("SELECT id FROM students
                WHERE student_id = ? AND course_id = ? AND scheme_id = ?
                AND id != ? AND LOWER(status) NOT IN ('rejected', 'inactive')
                LIMIT 1");
            if ($dup) {
                $dup->bind_param('siii', $studentIdStr, $courseId, $schemeId, $studentRecordId);
                $dup->execute();
                if ($dup->get_result()->num_rows > 0) {
                    $dup->close();
                    return ['success' => false, 'message' => 'An active enrollment for this scheme already exists.'];
                }
                $dup->close();
            }
        }

        $upd = $conn->prepare("UPDATE students SET status = 'active' WHERE id = ?");
        if (!$upd) {
            return ['success' => false, 'message' => $conn->error];
        }
        $upd->bind_param('i', $studentRecordId);
        if (!$upd->execute()) {
            $err = $upd->error;
            $upd->close();
            return ['success' => false, 'message' => $err];
        }
        $upd->close();

        if (isMultiCourseSystemInstalled($conn)) {
            $enr = $conn->prepare("UPDATE student_enrollments SET status = 'active' WHERE student_record_id = ?");
            if ($enr) {
                $enr->bind_param('i', $studentRecordId);
                $enr->execute();
                $enr->close();
            }
        }

        syncStudentEnrollmentRecord($conn, $studentRecordId);

        $label = $row['scheme_name'] ?? 'scheme';
        return ['success' => true, 'message' => 'Restored "' . $label . '" enrollment successfully.'];
    }

    /**
     * Restore every soft-removed scheme enrollment for one student + course.
     */
    function adminRestoreAllInactiveEnrollmentsForStudentCourse(mysqli $conn, string $studentIdStr, int $courseId): array {
        $studentIdStr = trim($studentIdStr);
        if ($studentIdStr === '' || $courseId <= 0) {
            return ['success' => false, 'message' => 'Invalid student or course.', 'restored' => 0];
        }

        $inactive = getInactiveSchemeEnrollmentsForStudentCourse($conn, $studentIdStr, $courseId);
        if (empty($inactive)) {
            return ['success' => false, 'message' => 'No removed enrollments found for this student.', 'restored' => 0];
        }

        $restored = 0;
        $errors = [];
        foreach ($inactive as $row) {
            $result = adminRestoreSchemeEnrollment($conn, (int)$row['student_record_id']);
            if ($result['success']) {
                $restored++;
            } else {
                $errors[] = $result['message'];
            }
        }

        if ($restored > 0) {
            $msg = "Restored {$restored} scheme enrollment(s).";
            if (!empty($errors)) {
                $msg .= ' ' . $errors[0];
            }
            return ['success' => true, 'message' => $msg, 'restored' => $restored];
        }

        return ['success' => false, 'message' => $errors[0] ?? 'Could not restore enrollments.', 'restored' => 0];
    }

    /**
     * Count student+course groups that only have inactive (removed) enrollments.
     */
    function countFullyRemovedStudentCourses(mysqli $conn, array $courseIds = []): int {
        $courseFilter = '';
        if (!empty($courseIds)) {
            $ids = implode(',', array_map('intval', $courseIds));
            $courseFilter = " AND s.course_id IN ($ids)";
        }

        $sql = "SELECT COUNT(*) AS c FROM (
            SELECT s.student_id, s.course_id
            FROM students s
            WHERE LOWER(s.status) = 'inactive'
            $courseFilter
            AND NOT EXISTS (
                SELECT 1 FROM students s2
                WHERE s2.student_id = s.student_id AND s2.course_id = s.course_id
                AND LOWER(s2.status) NOT IN ('rejected', 'inactive')
            )
            GROUP BY s.student_id, s.course_id
        ) removed_groups";

        $res = $conn->query($sql);
        if (!$res) {
            return 0;
        }
        $row = $res->fetch_assoc();
        return (int)($row['c'] ?? 0);
    }

    /**
     * One-time repair: students hidden by the old soft-delete scheme logic.
     */
    function repairSoftRemovedEnrollments(mysqli $conn): int {
        $repaired = 0;

        if (isMultiCourseSystemInstalled($conn)) {
            $enr = $conn->query("UPDATE student_enrollments SET status = 'active' WHERE LOWER(status) = 'inactive'");
            if ($enr) {
                $repaired += (int)$conn->affected_rows;
            }
        }

        $stu = $conn->query("UPDATE students SET status = 'active' WHERE LOWER(status) = 'inactive'");
        if ($stu) {
            $repaired += (int)$conn->affected_rows;
        }

        return $repaired;
    }

    /**
     * Approve a student for portal login — updates students + student_enrollments (login uses both).
     */
    function adminApproveStudent(mysqli $conn, string $studentIdStr, string $adminName = 'Admin'): array {
        $studentIdStr = trim($studentIdStr);
        if ($studentIdStr === '') {
            return ['success' => false, 'message' => 'Invalid student ID.'];
        }

        $stmt = $conn->prepare("UPDATE students SET status = 'active' WHERE student_id = ? AND LOWER(status) NOT IN ('rejected')");
        if (!$stmt) {
            return ['success' => false, 'message' => $conn->error];
        }
        $stmt->bind_param('s', $studentIdStr);
        if (!$stmt->execute()) {
            $err = $stmt->error;
            $stmt->close();
            return ['success' => false, 'message' => $err];
        }
        $affected = $stmt->affected_rows;
        $stmt->close();

        $recordStmt = $conn->prepare('SELECT id FROM students WHERE student_id = ?');
        $recordIds = [];
        if ($recordStmt) {
            $recordStmt->bind_param('s', $studentIdStr);
            $recordStmt->execute();
            $res = $recordStmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $recordIds[] = (int)$row['id'];
            }
            $recordStmt->close();
        }

        foreach ($recordIds as $recordId) {
            syncStudentEnrollmentRecord($conn, $recordId);
        }

        if (isMultiCourseSystemInstalled($conn)) {
            $account = getAccountByStudentId($conn, $studentIdStr);
            if ($account) {
                $accountId = (int)$account['id'];
                $enr = $conn->prepare("UPDATE student_enrollments SET status = 'active'
                    WHERE account_id = ? AND LOWER(status) NOT IN ('rejected', 'cancelled')");
                if ($enr) {
                    $enr->bind_param('i', $accountId);
                    $enr->execute();
                    $enr->close();
                }
            }
        }

        if ($affected <= 0 && empty($recordIds)) {
            return ['success' => false, 'message' => 'Student not found or already rejected.'];
        }

        if (file_exists(__DIR__ . '/activity_logger.php')) {
            require_once __DIR__ . '/activity_logger.php';
            logActivity($conn, [
                'actor_type' => 'admin',
                'actor_name' => $adminName,
                'action' => 'student_approve',
                'entity_type' => 'student',
                'entity_id' => $studentIdStr,
                'entity_name' => $studentIdStr,
                'description' => 'Admin "' . $adminName . '" approved student ' . $studentIdStr . '.',
            ]);
        }

        return [
            'success' => true,
            'message' => 'Student approved successfully! Documents verified — enrollment is now Active and the student is confirmed for this program.',
        ];
    }

    /**
     * Return an approved student to pending — blocks portal login until re-approved.
     */
    function adminDeapproveStudent(mysqli $conn, string $studentIdStr, string $adminName = 'Admin'): array {
        $studentIdStr = trim($studentIdStr);
        if ($studentIdStr === '') {
            return ['success' => false, 'message' => 'Invalid student ID.'];
        }

        $stmt = $conn->prepare("UPDATE students SET status = 'pending'
            WHERE student_id = ? AND LOWER(status) IN ('active', 'approved')");
        if (!$stmt) {
            return ['success' => false, 'message' => $conn->error];
        }
        $stmt->bind_param('s', $studentIdStr);
        if (!$stmt->execute()) {
            $err = $stmt->error;
            $stmt->close();
            return ['success' => false, 'message' => $err];
        }
        $affected = $stmt->affected_rows;
        $stmt->close();

        $recordStmt = $conn->prepare('SELECT id FROM students WHERE student_id = ?');
        $recordIds = [];
        if ($recordStmt) {
            $recordStmt->bind_param('s', $studentIdStr);
            $recordStmt->execute();
            $res = $recordStmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $recordIds[] = (int)$row['id'];
            }
            $recordStmt->close();
        }

        foreach ($recordIds as $recordId) {
            syncStudentEnrollmentRecord($conn, $recordId);
        }

        if (isMultiCourseSystemInstalled($conn)) {
            $account = getAccountByStudentId($conn, $studentIdStr);
            if ($account) {
                $accountId = (int)$account['id'];
                $enr = $conn->prepare("UPDATE student_enrollments SET status = 'pending'
                    WHERE account_id = ? AND LOWER(status) IN ('active', 'approved')");
                if ($enr) {
                    $enr->bind_param('i', $accountId);
                    $enr->execute();
                    $enr->close();
                }
            }
        }

        if ($affected <= 0 && empty($recordIds)) {
            return ['success' => false, 'message' => 'Student not found or is not currently approved.'];
        }

        if (file_exists(__DIR__ . '/activity_logger.php')) {
            require_once __DIR__ . '/activity_logger.php';
            logActivity($conn, [
                'actor_type' => 'admin',
                'actor_name' => $adminName,
                'action' => 'student_deapprove',
                'entity_type' => 'student',
                'entity_id' => $studentIdStr,
                'entity_name' => $studentIdStr,
                'description' => 'Admin "' . $adminName . '" de-approved student ' . $studentIdStr . ' (returned to pending).',
            ]);
        }

        return [
            'success' => true,
            'message' => 'Student de-approved. Status is now pending and portal login is disabled until re-approved.',
        ];
    }

    /**
     * Reverse a rejection and return the student to pending with an audit trail.
     */
    function adminUnrejectStudent(
        mysqli $conn,
        string $studentIdStr,
        string $unrejectReason,
        string $unrejectNote = '',
        string $adminName = 'Admin'
    ): array {
        $studentIdStr = trim($studentIdStr);
        $unrejectReason = trim($unrejectReason);
        $unrejectNote = trim($unrejectNote);

        if ($studentIdStr === '') {
            return ['success' => false, 'message' => 'Invalid student ID.'];
        }
        if ($unrejectReason === '') {
            return ['success' => false, 'message' => 'Unreject reason is required.'];
        }

        $conn->query("ALTER TABLE students ADD COLUMN IF NOT EXISTS unreject_reason VARCHAR(255) DEFAULT NULL");
        $conn->query("ALTER TABLE students ADD COLUMN IF NOT EXISTS unreject_note TEXT DEFAULT NULL");

        $stmt = $conn->prepare("UPDATE students SET status = 'pending', unreject_reason = ?, unreject_note = ? WHERE student_id = ? AND LOWER(status) = 'rejected'");
        if (!$stmt) {
            return ['success' => false, 'message' => $conn->error];
        }
        $stmt->bind_param('sss', $unrejectReason, $unrejectNote, $studentIdStr);
        if (!$stmt->execute()) {
            $err = $stmt->error;
            $stmt->close();
            return ['success' => false, 'message' => $err];
        }
        $affected = $stmt->affected_rows;
        $stmt->close();

        $recordIds = [];
        $recordStmt = $conn->prepare('SELECT id FROM students WHERE student_id = ?');
        if ($recordStmt) {
            $recordStmt->bind_param('s', $studentIdStr);
            $recordStmt->execute();
            $res = $recordStmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $recordIds[] = (int)$row['id'];
            }
            $recordStmt->close();
        }

        foreach ($recordIds as $recordId) {
            syncStudentEnrollmentRecord($conn, $recordId);
        }

        if (isMultiCourseSystemInstalled($conn)) {
            $account = getAccountByStudentId($conn, $studentIdStr);
            if ($account) {
                $accountId = (int)$account['id'];
                $enr = $conn->prepare("UPDATE student_enrollments SET status = 'pending'
                    WHERE account_id = ? AND LOWER(status) = 'rejected'");
                if ($enr) {
                    $enr->bind_param('i', $accountId);
                    $enr->execute();
                    $enr->close();
                }
            }
        }

        if ($affected <= 0 && empty($recordIds)) {
            return ['success' => false, 'message' => 'Student not found or is not currently rejected.'];
        }

        if (file_exists(__DIR__ . '/activity_logger.php')) {
            require_once __DIR__ . '/activity_logger.php';
            logActivity($conn, [
                'actor_type' => 'admin',
                'actor_name' => $adminName,
                'action' => 'student_unreject',
                'entity_type' => 'student',
                'entity_id' => $studentIdStr,
                'entity_name' => $studentIdStr,
                'description' => 'Admin "' . $adminName . '" unrejected student ' . $studentIdStr . ' (returned to pending).',
                'details' => [
                    'reason' => $unrejectReason,
                    'note' => $unrejectNote,
                ],
            ]);
        }

        return [
            'success' => true,
            'message' => 'Student unrejected successfully. Status is now pending and they can be reviewed again.',
        ];
    }

    /**
     * Reject a student registration, sync enrollments, and notify the applicant by email.
     */
    function adminRejectStudent(
        mysqli $conn,
        string $studentIdStr,
        string $rejectionReason,
        string $rejectionNote = '',
        bool $sendEmail = true
    ): array {
        $studentIdStr = trim($studentIdStr);
        $rejectionReason = trim($rejectionReason);
        $rejectionNote = trim($rejectionNote);

        if ($studentIdStr === '') {
            return ['success' => false, 'message' => 'Invalid student ID.'];
        }
        if ($rejectionReason === '') {
            return ['success' => false, 'message' => 'Rejection reason is required.'];
        }

        $conn->query("ALTER TABLE students ADD COLUMN IF NOT EXISTS rejection_reason VARCHAR(255) DEFAULT NULL");
        $conn->query("ALTER TABLE students ADD COLUMN IF NOT EXISTS rejection_note TEXT DEFAULT NULL");

        $stmt = $conn->prepare("UPDATE students SET status = 'rejected', rejection_reason = ?, rejection_note = ? WHERE student_id = ?");
        if (!$stmt) {
            return ['success' => false, 'message' => $conn->error];
        }
        $stmt->bind_param('sss', $rejectionReason, $rejectionNote, $studentIdStr);
        if (!$stmt->execute()) {
            $err = $stmt->error;
            $stmt->close();
            return ['success' => false, 'message' => $err];
        }
        $affected = $stmt->affected_rows;
        $stmt->close();

        $profileStmt = $conn->prepare("SELECT s.id, s.name, s.email,
            GROUP_CONCAT(DISTINCT COALESCE(c.course_name, s.course) ORDER BY c.course_name SEPARATOR ', ') AS course_list
            FROM students s
            LEFT JOIN courses c ON c.id = s.course_id
            WHERE s.student_id = ?
            GROUP BY s.student_id, s.name, s.email
            LIMIT 1");
        $studentName = '';
        $studentEmail = '';
        $courseList = '';
        $recordIds = [];
        if ($profileStmt) {
            $profileStmt->bind_param('s', $studentIdStr);
            $profileStmt->execute();
            $profile = $profileStmt->get_result()->fetch_assoc();
            $profileStmt->close();
            if ($profile) {
                $studentName = (string)($profile['name'] ?? '');
                $studentEmail = (string)($profile['email'] ?? '');
                $courseList = trim((string)($profile['course_list'] ?? ''));
            }
        }

        $recordStmt = $conn->prepare('SELECT id FROM students WHERE student_id = ?');
        if ($recordStmt) {
            $recordStmt->bind_param('s', $studentIdStr);
            $recordStmt->execute();
            $res = $recordStmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $recordIds[] = (int)$row['id'];
            }
            $recordStmt->close();
        }

        foreach ($recordIds as $recordId) {
            syncStudentEnrollmentRecord($conn, $recordId);
        }

        if (isMultiCourseSystemInstalled($conn)) {
            $account = getAccountByStudentId($conn, $studentIdStr);
            if ($account) {
                $accountId = (int)$account['id'];
                $enr = $conn->prepare("UPDATE student_enrollments SET status = 'rejected'
                    WHERE account_id = ? AND LOWER(status) NOT IN ('rejected', 'cancelled')");
                if ($enr) {
                    $enr->bind_param('i', $accountId);
                    $enr->execute();
                    $enr->close();
                }
            }
        }

        if ($affected <= 0 && empty($recordIds)) {
            return ['success' => false, 'message' => 'Student not found.'];
        }

        $message = 'Student registration rejected. Reason: ' . $rejectionReason;
        $emailSent = false;

        if ($sendEmail && $studentEmail !== '' && filter_var($studentEmail, FILTER_VALIDATE_EMAIL)) {
            require_once __DIR__ . '/email_helper.php';
            $emailSent = sendRegistrationRejectionEmail(
                $studentEmail,
                $studentName !== '' ? $studentName : $studentIdStr,
                $studentIdStr,
                $courseList !== '' ? $courseList : 'Registered course',
                $rejectionReason,
                $rejectionNote
            );
            $message .= $emailSent
                ? ' A rejection email with reapply instructions was sent to the student.'
                : ' Rejection saved, but the email could not be sent. Please contact the student manually.';
        } elseif ($sendEmail) {
            $message .= ' No valid email address was found, so the student was not notified automatically.';
        }

        if (file_exists(__DIR__ . '/activity_logger.php')) {
            require_once __DIR__ . '/activity_logger.php';
            logActivity($conn, [
                'actor_type' => 'admin',
                'actor_name' => $_SESSION['admin'] ?? 'Admin',
                'action' => 'student_reject',
                'entity_type' => 'student',
                'entity_id' => $studentIdStr,
                'entity_name' => $studentName !== '' ? $studentName : $studentIdStr,
                'description' => 'Student ' . $studentIdStr . ' rejected. Reason: ' . $rejectionReason,
                'details' => [
                    'reason' => $rejectionReason,
                    'note' => $rejectionNote,
                    'email_sent' => $emailSent,
                ],
            ]);
        }

        return [
            'success' => true,
            'message' => $message,
            'email_sent' => $emailSent,
        ];
    }

    /**
     * Fix portal login block: students row is active but student_enrollments still pending.
     */
    function repairEnrollmentStatusMismatch(mysqli $conn): int {
        if (!isMultiCourseSystemInstalled($conn)) {
            return 0;
        }

        $fixed = 0;
        $sql = "UPDATE student_enrollments se
                INNER JOIN students s ON s.id = se.student_record_id
                SET se.status = s.status
                WHERE LOWER(s.status) IN ('active', 'approved')
                AND LOWER(se.status) NOT IN ('active', 'approved', 'rejected', 'cancelled')";
        if ($conn->query($sql)) {
            $fixed += (int)$conn->affected_rows;
        }

        $stmt = $conn->prepare("SELECT s.id FROM students s
            LEFT JOIN student_enrollments se ON se.student_record_id = s.id
            WHERE LOWER(s.status) IN ('active', 'approved')
            AND se.id IS NULL
            LIMIT 500");
        if ($stmt) {
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                syncStudentEnrollmentRecord($conn, (int)$row['id']);
                $fixed++;
            }
            $stmt->close();
        }

        return $fixed;
    }

    /**
     * Add missing scheme enrollments; clear unchecked ones to Not set; reuse orphan rows before creating new rows.
     */
    function adminSyncStudentSchemes(mysqli $conn, string $studentIdStr, int $courseId, array $schemeIds, string $adminName = 'Admin'): array {
        $studentIdStr = trim($studentIdStr);
        if ($studentIdStr === '' || $courseId <= 0) {
            return ['success' => false, 'message' => 'Invalid student or course.'];
        }

        ensureSchemeEnrollmentUniqueIndex($conn);

        $targetIds = [];
        foreach ($schemeIds as $sid) {
            $normalized = normalizeEnrollmentSchemeId($sid);
            if ($normalized !== null) {
                $targetIds[$normalized] = $normalized;
            }
        }
        $targetIds = array_values($targetIds);

        foreach ($targetIds as $schemeId) {
            if (!validateSchemeForCourse($conn, $courseId, $schemeId)) {
                return ['success' => false, 'message' => 'One or more schemes are not linked to this course.'];
            }
        }

        $enrolled = getEnrolledSchemesForStudentCourse($conn, $studentIdStr, $courseId);
        $inactiveEnrolled = getInactiveSchemeEnrollmentsForStudentCourse($conn, $studentIdStr, $courseId);
        foreach ($inactiveEnrolled as $inactiveRow) {
            adminRestoreSchemeEnrollment($conn, (int)$inactiveRow['student_record_id']);
        }
        $enrolled = getEnrolledSchemesForStudentCourse($conn, $studentIdStr, $courseId);
        $enrolledIds = array_map(function ($row) {
            return (int)$row['id'];
        }, $enrolled);
        $enrolledBySchemeId = [];
        foreach ($enrolled as $row) {
            $enrolledBySchemeId[(int)$row['id']] = (int)$row['student_record_id'];
        }

        $toAdd = array_values(array_diff($targetIds, $enrolledIds));
        $toRemove = array_values(array_diff($enrolledIds, $targetIds));

        if (file_exists(__DIR__ . '/activity_logger.php')) {
            require_once __DIR__ . '/activity_logger.php';
        }

        $syncWork = function () use (
            $conn, $studentIdStr, $courseId, $adminName, $toAdd, $toRemove, $enrolledBySchemeId
        ) {
            $cleared = 0;
            $clearErrors = [];
            foreach ($toRemove as $schemeId) {
                $recordId = $enrolledBySchemeId[$schemeId] ?? 0;
                if ($recordId <= 0) {
                    continue;
                }
                $result = adminUnsetSchemeEnrollment($conn, $recordId, $schemeId, $studentIdStr, $courseId);
                if ($result['success']) {
                    $cleared++;
                } else {
                    $clearErrors[] = $result['message'];
                }
            }

            $orphanStmt = $conn->prepare("SELECT id FROM students
                WHERE student_id = ? AND course_id = ?
                AND scheme_id IS NULL
                AND LOWER(status) NOT IN ('rejected')
                ORDER BY id ASC");
            $orphans = [];
            if ($orphanStmt) {
                $orphanStmt->bind_param('si', $studentIdStr, $courseId);
                $orphanStmt->execute();
                $res = $orphanStmt->get_result();
                while ($row = $res->fetch_assoc()) {
                    $orphans[] = (int)$row['id'];
                }
                $orphanStmt->close();
            }

            $added = 0;
            $errors = [];
            foreach ($toAdd as $schemeId) {
                $restoreStmt = $conn->prepare("SELECT id FROM students
                    WHERE student_id = ? AND course_id = ? AND scheme_id = ?
                    AND LOWER(status) = 'inactive' LIMIT 1");
                if ($restoreStmt) {
                    $restoreStmt->bind_param('sii', $studentIdStr, $courseId, $schemeId);
                    $restoreStmt->execute();
                    $inactiveRow = $restoreStmt->get_result()->fetch_assoc();
                    $restoreStmt->close();
                    if ($inactiveRow) {
                        $result = adminRestoreSchemeEnrollment($conn, (int)$inactiveRow['id']);
                        if ($result['success']) {
                            $added++;
                            continue;
                        }
                        $errors[] = $result['message'];
                        continue;
                    }
                }

                if (!empty($orphans)) {
                    $orphanId = (int)array_shift($orphans);
                    $result = adminUpdateStudentScheme($conn, $orphanId, $schemeId);
                } else {
                    $result = adminAssignCourseToStudent($conn, $studentIdStr, $courseId, null, $adminName, $schemeId);
                }

                if ($result['success']) {
                    $added++;
                } elseif (stripos($result['message'], 'already') !== false) {
                    continue;
                } else {
                    $errors[] = $result['message'];
                }
            }

            return compact('added', 'cleared', 'clearErrors', 'errors');
        };

        $workResult = function_exists('withSuppressedStudentActivityLog')
            ? withSuppressedStudentActivityLog($syncWork)
            : $syncWork();
        $added = (int)($workResult['added'] ?? 0);
        $cleared = (int)($workResult['cleared'] ?? 0);
        $clearErrors = $workResult['clearErrors'] ?? [];
        $errors = $workResult['errors'] ?? [];

        $removedOrphans = cleanupOrphanSchemeEnrollments($conn, $studentIdStr, $courseId);

        $parts = [];
        if ($added > 0) {
            $parts[] = $added . ' scheme(s) assigned';
        }
        if ($cleared > 0) {
            $parts[] = $cleared . ' cleared to Not set';
        }
        if ($removedOrphans > 0) {
            $parts[] = $removedOrphans . ' empty duplicate row(s) cleaned up';
        }

        if (!empty($parts)) {
            $msg = ucfirst(implode(', ', $parts)) . '. Student stays in the list.';
            if (!empty($clearErrors)) {
                $msg .= ' ' . $clearErrors[0];
            }
            $ok = ($added > 0 || $cleared > 0 || $removedOrphans > 0) && empty($clearErrors);
            if (file_exists(__DIR__ . '/activity_logger.php')) {
                require_once __DIR__ . '/activity_logger.php';
                if (function_exists('logStudentAdminActivity')) {
                    logStudentAdminActivity(
                        $conn,
                        'student_scheme_sync',
                        'Scheme sync for student ' . $studentIdStr . ' (course #' . $courseId . '): ' . implode(', ', $parts) . '.',
                        $studentIdStr,
                        $studentIdStr,
                        [
                            'source' => 'student_record_inspector',
                            'admin_name' => $adminName,
                            'course_id' => $courseId,
                            'scheme_ids' => $targetIds,
                            'added' => $added,
                            'cleared' => $cleared,
                            'removed_orphans' => $removedOrphans,
                        ],
                        $ok ? 'success' : 'failure'
                    );
                }
            }
            return [
                'success' => $ok,
                'warning' => !empty($clearErrors) && ($added > 0 || $cleared > 0 || $removedOrphans > 0),
                'message' => $msg,
            ];
        }
        if (!empty($errors)) {
            return ['success' => false, 'message' => $errors[0]];
        }
        if (!empty($clearErrors)) {
            return ['success' => false, 'message' => $clearErrors[0]];
        }

        $msg = 'Scheme enrollments are up to date.';
        if ($removedOrphans > 0) {
            $msg .= " Removed {$removedOrphans} empty duplicate row(s).";
        }
        return ['success' => true, 'message' => $msg];
    }

    /**
     * Remove duplicate enrollment rows with no scheme and no batch assigned.
     */
    function cleanupOrphanSchemeEnrollments(mysqli $conn, string $studentIdStr, int $courseId): int {
        if (!hasSchemeEnrollmentColumns($conn)) {
            return 0;
        }

        $enrolled = getEnrolledSchemesForStudentCourse($conn, $studentIdStr, $courseId);
        if (empty($enrolled)) {
            return 0;
        }

        $stmt = $conn->prepare("SELECT id FROM students
            WHERE student_id = ? AND course_id = ?
            AND scheme_id IS NULL
            AND (batch_id IS NULL OR batch_id = 0)
            AND LOWER(status) NOT IN ('rejected')");
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('si', $studentIdStr, $courseId);
        $stmt->execute();
        $res = $stmt->get_result();
        $ids = [];
        while ($row = $res->fetch_assoc()) {
            $ids[] = (int)$row['id'];
        }
        $stmt->close();

        $removed = 0;
        foreach ($ids as $rid) {
            if (enrollmentRecordHasBatches($conn, $rid)) {
                continue;
            }
            if (isMultiCourseSystemInstalled($conn)) {
                $delEnr = $conn->prepare('DELETE FROM student_enrollments WHERE student_record_id = ?');
                if ($delEnr) {
                    $delEnr->bind_param('i', $rid);
                    $delEnr->execute();
                    $delEnr->close();
                }
            }
            $del = $conn->prepare('DELETE FROM students WHERE id = ? AND scheme_id IS NULL AND (batch_id IS NULL OR batch_id = 0)');
            if ($del) {
                $del->bind_param('i', $rid);
                if ($del->execute() && $del->affected_rows > 0) {
                    $removed++;
                }
                $del->close();
            }
        }

        return $removed;
    }

    /**
     * Ensure student_enrollments allows multiple schemes per course (migration may not have run on production).
     */
    function ensureSchemeEnrollmentUniqueIndex(mysqli $conn): void {
        if (!isMultiCourseSystemInstalled($conn) || !hasSchemeEnrollmentColumns($conn)) {
            return;
        }
        $idx = $conn->query("SHOW INDEX FROM student_enrollments WHERE Key_name = 'uk_account_course'");
        if ($idx && $idx->num_rows > 0) {
            $conn->query("ALTER TABLE student_enrollments DROP INDEX uk_account_course");
        }
        $idx2 = $conn->query("SHOW INDEX FROM student_enrollments WHERE Key_name = 'uk_account_course_scheme'");
        if (!$idx2 || $idx2->num_rows === 0) {
            $conn->query("ALTER TABLE student_enrollments ADD UNIQUE KEY uk_account_course_scheme (account_id, course_id, scheme_id)");
        }
    }

    function createStudentAccount(mysqli $conn, array $data): ?int {
        $sql = "INSERT INTO student_accounts (student_id, aadhar, name, email, mobile, password, dob, gender, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())";
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param(
            'ssssssss',
            $data['student_id'],
            $data['aadhar'],
            $data['name'],
            $data['email'],
            $data['mobile'],
            $data['password'],
            $data['dob'],
            $data['gender']
        );
        if (!$stmt->execute()) {
            error_log('createStudentAccount: ' . $stmt->error);
            $stmt->close();
            return null;
        }
        $id = (int)$stmt->insert_id;
        $stmt->close();
        return $id;
    }

    function findStudentEnrollmentByAccountCourseScheme(
        mysqli $conn,
        int $accountId,
        int $courseId,
        ?int $schemeId = null
    ): ?array {
        if (!isMultiCourseSystemInstalled($conn)) {
            return null;
        }

        if (hasSchemeEnrollmentColumns($conn)) {
            if ($schemeId === null) {
                $stmt = $conn->prepare(
                    'SELECT id, status, student_record_id FROM student_enrollments
                     WHERE account_id = ? AND course_id = ? AND scheme_id IS NULL LIMIT 1'
                );
                if (!$stmt) {
                    return null;
                }
                $stmt->bind_param('ii', $accountId, $courseId);
            } else {
                $stmt = $conn->prepare(
                    'SELECT id, status, student_record_id FROM student_enrollments
                     WHERE account_id = ? AND course_id = ? AND scheme_id = ? LIMIT 1'
                );
                if (!$stmt) {
                    return null;
                }
                $stmt->bind_param('iii', $accountId, $courseId, $schemeId);
            }
        } else {
            $stmt = $conn->prepare(
                'SELECT id, status, student_record_id FROM student_enrollments
                 WHERE account_id = ? AND course_id = ? LIMIT 1'
            );
            if (!$stmt) {
                return null;
            }
            $stmt->bind_param('ii', $accountId, $courseId);
        }

        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }

    function createStudentEnrollment(mysqli $conn, int $accountId, int $courseId, int $studentRecordId, string $status = 'pending', ?int $schemeId = null): ?int {
        if (!isMultiCourseSystemInstalled($conn)) {
            return null;
        }
        if (!enrollmentCourseExists($conn, $courseId)) {
            error_log("createStudentEnrollment: invalid course_id={$courseId} for student_record_id={$studentRecordId}");
            return null;
        }
        ensureSchemeEnrollmentUniqueIndex($conn);

        $schemeId = normalizeEnrollmentSchemeId($schemeId);
        $existing = findStudentEnrollmentByAccountCourseScheme($conn, $accountId, $courseId, $schemeId);
        if ($existing) {
            $enrollmentId = (int)$existing['id'];
            $existingStatus = strtolower((string)($existing['status'] ?? ''));
            $existingRecordId = (int)($existing['student_record_id'] ?? 0);

            if (in_array($existingStatus, ['rejected', 'cancelled', 'inactive'], true)) {
                $upd = $conn->prepare(
                    'UPDATE student_enrollments
                     SET student_record_id = ?, status = ?, registered_at = NOW()
                     WHERE id = ?'
                );
                if (!$upd) {
                    return null;
                }
                $upd->bind_param('isi', $studentRecordId, $status, $enrollmentId);
                if (!$upd->execute()) {
                    error_log('createStudentEnrollment reapply update: ' . $upd->error);
                    $upd->close();
                    return null;
                }
                $upd->close();
                return $enrollmentId;
            }

            if ($existingRecordId === $studentRecordId) {
                $upd = $conn->prepare('UPDATE student_enrollments SET status = ? WHERE id = ?');
                if (!$upd) {
                    return null;
                }
                $upd->bind_param('si', $status, $enrollmentId);
                if (!$upd->execute()) {
                    error_log('createStudentEnrollment status sync: ' . $upd->error);
                    $upd->close();
                    return null;
                }
                $upd->close();
                return $enrollmentId;
            }

            error_log('createStudentEnrollment: enrollment already exists for account/course/scheme');
            return null;
        }

        if (hasSchemeEnrollmentColumns($conn)) {
            $sql = "INSERT INTO student_enrollments (account_id, course_id, scheme_id, student_record_id, status, registered_at)
                    VALUES (?, ?, ?, ?, ?, NOW())";
            $stmt = $conn->prepare($sql);
            if (!$stmt) {
                return null;
            }
            $schemeBind = $schemeId;
            $stmt->bind_param('iiiis', $accountId, $courseId, $schemeBind, $studentRecordId, $status);
        } else {
            $sql = "INSERT INTO student_enrollments (account_id, course_id, student_record_id, status, registered_at)
                    VALUES (?, ?, ?, ?, NOW())";
            $stmt = $conn->prepare($sql);
            if (!$stmt) {
                return null;
            }
            $stmt->bind_param('iiis', $accountId, $courseId, $studentRecordId, $status);
        }
        if (!$stmt->execute()) {
            error_log('createStudentEnrollment: ' . $stmt->error);
            $stmt->close();
            return null;
        }
        $id = (int)$stmt->insert_id;
        $stmt->close();
        return $id;
    }

    function linkStudentRecordToAccount(mysqli $conn, int $studentRecordId, int $accountId): bool {
        $check = $conn->query("SHOW COLUMNS FROM students LIKE 'account_id'");
        if (!$check || $check->num_rows === 0) {
            return false;
        }
        $stmt = $conn->prepare('UPDATE students SET account_id = ? WHERE id = ?');
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('ii', $accountId, $studentRecordId);
        $ok = $stmt->execute();
        $stmt->close();
        return $ok;
    }

    function getAccountById(mysqli $conn, int $accountId): ?array {
        if ($accountId <= 0 || !isMultiCourseSystemInstalled($conn)) {
            return null;
        }
        $stmt = $conn->prepare('SELECT * FROM student_accounts WHERE id = ? LIMIT 1');
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('i', $accountId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }

    /**
     * Resolve student_accounts row by Student ID string (handles Aadhar link, account_id on students, legacy rows).
     */
    function resolveStudentAccount(mysqli $conn, string $studentIdStr): ?array {
        $studentIdStr = trim($studentIdStr);
        if ($studentIdStr === '') {
            return null;
        }

        $account = getAccountByStudentId($conn, $studentIdStr);
        if ($account) {
            return $account;
        }

        $stmt = $conn->prepare(
            'SELECT sa.* FROM student_accounts sa
             INNER JOIN students s ON s.account_id = sa.id
             WHERE s.student_id = ? LIMIT 1'
        );
        if ($stmt) {
            $stmt->bind_param('s', $studentIdStr);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row) {
                return $row;
            }
        }

        $legacyStmt = $conn->prepare('SELECT * FROM students WHERE student_id = ? ORDER BY id ASC LIMIT 1');
        if (!$legacyStmt) {
            return null;
        }
        $legacyStmt->bind_param('s', $studentIdStr);
        $legacyStmt->execute();
        $legacy = $legacyStmt->get_result()->fetch_assoc();
        $legacyStmt->close();

        if (!$legacy) {
            return null;
        }

        if (!empty($legacy['account_id'])) {
            $account = getAccountById($conn, (int)$legacy['account_id']);
            if ($account) {
                return $account;
            }
        }

        $aadhar = normalizeAadhar($legacy['aadhar'] ?? '');
        if ($aadhar !== '') {
            $byAadhar = findAccountByAadhar($conn, $aadhar);
            if ($byAadhar && !empty($byAadhar['id'])) {
                linkStudentRecordToAccount($conn, (int)$legacy['id'], (int)$byAadhar['id']);
                return $byAadhar;
            }
        }

        $accountId = ensureLegacyAccountFromStudent($conn, $legacy);
        if ($accountId) {
            return getAccountById($conn, $accountId);
        }

        if ($aadhar !== '') {
            $byAadhar = findAccountByAadhar($conn, $aadhar);
            if ($byAadhar && !empty($byAadhar['id'])) {
                linkStudentRecordToAccount($conn, (int)$legacy['id'], (int)$byAadhar['id']);
                return $byAadhar;
            }
        }

        $fallback = $conn->prepare('SELECT * FROM student_accounts WHERE student_id = ? LIMIT 1');
        if ($fallback) {
            $fallback->bind_param('s', $legacy['student_id']);
            $fallback->execute();
            $row = $fallback->get_result()->fetch_assoc();
            $fallback->close();
            if ($row) {
                return $row;
            }
        }

        return null;
    }

    function getAccountByStudentId(mysqli $conn, string $studentId): ?array {
        if (!isMultiCourseSystemInstalled($conn)) {
            return null;
        }
        $stmt = $conn->prepare('SELECT * FROM student_accounts WHERE student_id = ? LIMIT 1');
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('s', $studentId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }

    /**
     * Find student_accounts row by email (case-insensitive).
     */
    function getAccountByEmail(mysqli $conn, string $email): ?array {
        $email = strtolower(trim($email));
        if ($email === '' || !isMultiCourseSystemInstalled($conn)) {
            return null;
        }
        $stmt = $conn->prepare('SELECT * FROM student_accounts WHERE LOWER(TRIM(email)) = ? ORDER BY id DESC LIMIT 1');
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }

    /**
     * All login candidates for an email (student_accounts first, then legacy students).
     *
     * @return list<array{student_id:string,name:string,password:?string,email:string,source:string,sort_id:int}>
     */
    function findStudentLoginCandidatesByEmail(mysqli $conn, string $email): array {
        $email = strtolower(trim($email));
        $candidates = [];
        if ($email === '' || strpos($email, '@') === false) {
            return $candidates;
        }

        if (isMultiCourseSystemInstalled($conn)) {
            $stmt = $conn->prepare(
                'SELECT student_id, name, password, email, id
                 FROM student_accounts
                 WHERE LOWER(TRIM(email)) = ?
                 ORDER BY id DESC'
            );
            if ($stmt) {
                $stmt->bind_param('s', $email);
                $stmt->execute();
                $res = $stmt->get_result();
                while ($row = $res->fetch_assoc()) {
                    $candidates[] = [
                        'student_id' => (string) ($row['student_id'] ?? ''),
                        'name' => (string) ($row['name'] ?? ''),
                        'password' => $row['password'] ?? null,
                        'email' => (string) ($row['email'] ?? $email),
                        'source' => 'account',
                        'sort_id' => (int) ($row['id'] ?? 0),
                    ];
                }
                $stmt->close();
            }
        }

        $legacy = $conn->prepare(
            'SELECT student_id, name, password, email, id
             FROM students
             WHERE LOWER(TRIM(email)) = ?
             ORDER BY id DESC'
        );
        if ($legacy) {
            $legacy->bind_param('s', $email);
            $legacy->execute();
            $res = $legacy->get_result();
            $seen = [];
            foreach ($candidates as $c) {
                $seen[$c['student_id']] = true;
            }
            while ($row = $res->fetch_assoc()) {
                $sid = (string) ($row['student_id'] ?? '');
                if ($sid === '' || isset($seen[$sid])) {
                    continue;
                }
                $seen[$sid] = true;
                $candidates[] = [
                    'student_id' => $sid,
                    'name' => (string) ($row['name'] ?? ''),
                    'password' => $row['password'] ?? null,
                    'email' => (string) ($row['email'] ?? $email),
                    'source' => 'legacy',
                    'sort_id' => (int) ($row['id'] ?? 0),
                ];
            }
            $legacy->close();
        }

        return $candidates;
    }

    /**
     * Resolve login candidate by email for password or Google login.
     * Prefers student_accounts, then legacy students rows.
     * When multiple IDs share an email, pick the most recent with a non-rejected enrollment.
     *
     * @return array{student_id:string,name:string,password:?string,email:string}|null
     */
    function findStudentLoginByEmail(mysqli $conn, string $email): ?array {
        $candidates = findStudentLoginCandidatesByEmail($conn, $email);
        if (empty($candidates)) {
            return null;
        }

        if (count($candidates) === 1) {
            $one = $candidates[0];
            return [
                'student_id' => $one['student_id'],
                'name' => $one['name'],
                'password' => $one['password'],
                'email' => $one['email'],
            ];
        }

        error_log('findStudentLoginByEmail: multiple student IDs for email ' . strtolower(trim($email)) . ' count=' . count($candidates));

        $best = null;
        $bestScore = -1;
        foreach ($candidates as $c) {
            $sid = $c['student_id'];
            if ($sid === '') {
                continue;
            }
            $score = 0;
            $enrollments = getEnrollmentsForStudentId($conn, $sid);
            $hasNonRejected = false;
            $hasActive = false;
            foreach ($enrollments as $enrollment) {
                $status = strtolower((string) ($enrollment['status'] ?? ''));
                if (!in_array($status, ['rejected', 'cancelled', 'inactive'], true)) {
                    $hasNonRejected = true;
                }
                if (in_array($status, ['active', 'approved'], true)) {
                    $hasActive = true;
                }
            }
            if ($hasActive) {
                $score += 100;
            }
            if ($hasNonRejected) {
                $score += 50;
            }
            if ($c['source'] === 'account') {
                $score += 10;
            }
            $score += (int) min(40, $c['sort_id'] / 1000);

            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $c;
            }
        }

        if (!$best) {
            $best = $candidates[0];
        }

        return [
            'student_id' => $best['student_id'],
            'name' => $best['name'],
            'password' => $best['password'],
            'email' => $best['email'],
        ];
    }

    /**
     * Resolve password-login identity from Student ID or email.
     *
     * @return array{student_id:string,name:string,password:?string}|null
     */
    function findStudentLoginByIdOrEmail(mysqli $conn, string $loginId): ?array {
        $loginId = trim($loginId);
        if ($loginId === '') {
            return null;
        }

        if (strpos($loginId, '@') !== false) {
            $byEmail = findStudentLoginByEmail($conn, $loginId);
            if ($byEmail) {
                return $byEmail;
            }
            return null;
        }

        $account = getAccountByStudentId($conn, $loginId);
        if ($account) {
            return [
                'student_id' => (string) ($account['student_id'] ?? $loginId),
                'name' => (string) ($account['name'] ?? ''),
                'password' => $account['password'] ?? null,
                'email' => (string) ($account['email'] ?? ''),
            ];
        }

        $stmt = $conn->prepare(
            'SELECT student_id, name, password, email FROM students WHERE student_id = ? ORDER BY id DESC LIMIT 1'
        );
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('s', $loginId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) {
            return null;
        }
        return [
            'student_id' => (string) ($row['student_id'] ?? $loginId),
            'name' => (string) ($row['name'] ?? ''),
            'password' => $row['password'] ?? null,
            'email' => (string) ($row['email'] ?? ''),
        ];
    }

    function getEnrollmentsForStudentId(mysqli $conn, string $studentId): array {
        $enrollments = [];

        if (isMultiCourseSystemInstalled($conn)) {
            $sql = "SELECT se.*, c.course_name, c.course_code, c.duration AS course_duration,
                           b.batch_name, b.batch_code, b.start_date AS batch_start_date, b.end_date AS batch_end_date,
                           bs.batch_id,
                           sch.scheme_name, sch.scheme_code
                    FROM student_enrollments se
                    INNER JOIN student_accounts sa ON sa.id = se.account_id
                    INNER JOIN courses c ON c.id = se.course_id
                    LEFT JOIN students s ON s.id = se.student_record_id
                    LEFT JOIN batch_students bs ON bs.student_record_id = se.student_record_id
                    LEFT JOIN batches b ON b.id = bs.batch_id
                    LEFT JOIN schemes sch ON sch.id = se.scheme_id
                    WHERE sa.student_id = ?
                    ORDER BY se.registered_at DESC";
            $stmt = $conn->prepare($sql);
            if ($stmt) {
                $stmt->bind_param('s', $studentId);
                $stmt->execute();
                $res = $stmt->get_result();
                while ($row = $res->fetch_assoc()) {
                    $enrollments[] = $row;
                }
                $stmt->close();
                if (!empty($enrollments)) {
                    return $enrollments;
                }
            }
        }

        $sql = "SELECT s.*, c.course_name, c.course_code, c.duration AS course_duration,
                       b.batch_name, b.batch_code, b.start_date AS batch_start_date, b.end_date AS batch_end_date
                FROM students s
                LEFT JOIN courses c ON c.id = s.course_id
                LEFT JOIN batches b ON b.id = s.batch_id
                WHERE s.student_id = ?
                ORDER BY s.registration_date DESC";
        $stmt = $conn->prepare($sql);
        if ($stmt) {
            $stmt->bind_param('s', $studentId);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $enrollments[] = $row;
            }
            $stmt->close();
        }
        return $enrollments;
    }

    function assignEnrollmentToBatch(mysqli $conn, int $studentRecordId, int $batchId, string $adminName = ''): array {
        if (!function_exists('coursesAreEquivalentForEnrollment')) {
            require_once __DIR__ . '/batch_assignment_helper.php';
        }
        $batch = getBatchByIdForEnrollment($conn, $batchId);
        if (!$batch) {
            return ['success' => false, 'message' => 'Batch not found.'];
        }
        if (function_exists('isBatchLocked') && isBatchLocked($batchId, $conn)) {
            return ['success' => false, 'message' => 'This batch is locked. Unlock it before assigning students.'];
        }

        $studentScheme = null;
        $batchScheme = normalizeEnrollmentSchemeId($batch['scheme_id'] ?? null);

        $stuStmt = $conn->prepare('SELECT id, course_id, scheme_id, batch_id, student_id FROM students WHERE id = ? LIMIT 1');
        if ($stuStmt) {
            $stuStmt->bind_param('i', $studentRecordId);
            $stuStmt->execute();
            $studentRow = $stuStmt->get_result()->fetch_assoc();
            $stuStmt->close();
            if (!$studentRow) {
                return ['success' => false, 'message' => 'Student enrollment record not found.'];
            }
            $studentCourseId = (int) ($studentRow['course_id'] ?? 0);
            $batchCourseId = (int) ($batch['course_id'] ?? 0);
            $loginIdForCourseCheck = trim((string) ($studentRow['student_id'] ?? ''));
            if (!function_exists('getCourseIdsWithSameName')) {
                require_once __DIR__ . '/batch_assignment_helper.php';
            }
            $batchCourseIds = function_exists('getCourseIdsWithSameName')
                ? getCourseIdsWithSameName($conn, $batchCourseId)
                : [$batchCourseId];
            if ($batchCourseIds === []) {
                $batchCourseIds = [$batchCourseId > 0 ? $batchCourseId : 0];
            }
            $batchCourseIds = array_values(array_filter(array_map('intval', $batchCourseIds), static fn (int $id): bool => $id > 0));
            if ($batchCourseIds === [] && $batchCourseId > 0) {
                $batchCourseIds = [$batchCourseId];
            }
            $batchCourseIn = implode(',', $batchCourseIds);

            $courseOk = in_array($studentCourseId, $batchCourseIds, true);
            // Primary students row is another course (e.g. O Level). Use the row for this batch's course.
            if (!$courseOk && $loginIdForCourseCheck !== '' && $batchCourseIn !== '') {
                $alt = $conn->prepare(
                    "SELECT id, course_id, scheme_id, batch_id, student_id, name
                     FROM students
                     WHERE student_id = ?
                       AND course_id IN ({$batchCourseIn})
                       AND LOWER(IFNULL(status,'')) NOT IN ('rejected','inactive')
                     ORDER BY id DESC
                     LIMIT 1"
                );
                if ($alt) {
                    $alt->bind_param('s', $loginIdForCourseCheck);
                    $alt->execute();
                    $altRow = $alt->get_result()->fetch_assoc();
                    $alt->close();
                    if ($altRow) {
                        $studentRecordId = (int) $altRow['id'];
                        $studentRow = $altRow;
                        $studentCourseId = (int) ($altRow['course_id'] ?? 0);
                        $courseOk = true;
                    }
                }
            }
            $sameCourseAsStudentRow = $courseOk;
            $enrTable = $conn->query("SHOW TABLES LIKE 'student_enrollments'");
            if (!$courseOk && $loginIdForCourseCheck !== '' && $batchCourseIn !== '' && $enrTable && $enrTable->num_rows > 0) {
                $enrCheck = $conn->prepare(
                    "SELECT se.id, COALESCE(NULLIF(se.student_record_id, 0), 0) AS linked_record_id
                     FROM student_enrollments se
                     LEFT JOIN students sx ON sx.id = se.student_record_id
                     WHERE se.course_id IN ({$batchCourseIn})
                       AND (
                            se.student_record_id = ?
                            OR sx.student_id = ?
                            OR LOWER(TRIM(IFNULL(se.student_id,''))) = LOWER(?)
                            OR se.student_record_id IN (SELECT id FROM students WHERE student_id = ?)
                       )
                       AND LOWER(IFNULL(se.status,'')) NOT IN ('inactive','rejected','cancelled')
                     ORDER BY se.id DESC
                     LIMIT 1"
                );
                if ($enrCheck) {
                    $enrCheck->bind_param('isss', $studentRecordId, $loginIdForCourseCheck, $loginIdForCourseCheck, $loginIdForCourseCheck);
                    $enrCheck->execute();
                    $enrRow = $enrCheck->get_result()->fetch_assoc();
                    $enrCheck->close();
                    if ($enrRow) {
                        $courseOk = true;
                        $linkedRecordId = (int) ($enrRow['linked_record_id'] ?? 0);
                        if ($linkedRecordId > 0 && $linkedRecordId !== $studentRecordId) {
                            $linkedStmt = $conn->prepare('SELECT id, course_id, scheme_id, batch_id, student_id FROM students WHERE id = ? LIMIT 1');
                            if ($linkedStmt) {
                                $linkedStmt->bind_param('i', $linkedRecordId);
                                $linkedStmt->execute();
                                $linkedRow = $linkedStmt->get_result()->fetch_assoc();
                                $linkedStmt->close();
                                if ($linkedRow && in_array((int) ($linkedRow['course_id'] ?? 0), $batchCourseIds, true)) {
                                    $studentRecordId = $linkedRecordId;
                                    $studentRow = $linkedRow;
                                    $studentCourseId = (int) $linkedRow['course_id'];
                                    $sameCourseAsStudentRow = true;
                                }
                            }
                        }
                    }
                }
            }
            if (!$courseOk && $batchCourseIn !== '') {
                $bsCheck = $conn->prepare(
                    "SELECT bs.id
                     FROM batch_students bs
                     INNER JOIN batches bb ON bb.id = bs.batch_id
                     WHERE bb.course_id IN ({$batchCourseIn})
                       AND (
                            bs.student_record_id = ?
                            OR bs.student_record_id IN (SELECT id FROM students WHERE student_id = ?)
                            OR LOWER(TRIM(CAST(bs.student_id AS CHAR))) = LOWER(?)
                            OR LOWER(TRIM(CAST(bs.student_id AS CHAR))) = LOWER(?)
                       )
                     LIMIT 1"
                );
                if ($bsCheck) {
                    $recordKey = (string) $studentRecordId;
                    $bsCheck->bind_param('isss', $studentRecordId, $loginIdForCourseCheck, $recordKey, $loginIdForCourseCheck);
                    $bsCheck->execute();
                    $courseOk = $bsCheck->get_result()->num_rows > 0;
                    $bsCheck->close();
                }
            }
            // Second course often has no students row of its own. Still save the
            // batch_students link, and leave the primary course's students.batch_id alone.
            if (!$courseOk) {
                $sameCourseAsStudentRow = false;
            }
            $studentScheme = normalizeEnrollmentSchemeId($studentRow['scheme_id'] ?? null);
            // Multi-scheme courses: picking a batch adopts that batch's scheme.
            if ($sameCourseAsStudentRow && hasSchemeEnrollmentColumns($conn) && $batchScheme !== null && $studentScheme !== $batchScheme) {
                $schemeSync = adminUpdateStudentScheme($conn, $studentRecordId, $batchScheme);
                if (empty($schemeSync['success'])) {
                    // Student may already be linked to another batch; still allow scheme align for same-course reassignment
                    $updScheme = $conn->prepare('UPDATE students SET scheme_id = ? WHERE id = ?');
                    if (!$updScheme) {
                        return ['success' => false, 'message' => $schemeSync['message'] ?? 'Could not update student scheme to match batch.'];
                    }
                    $updScheme->bind_param('ii', $batchScheme, $studentRecordId);
                    if (!$updScheme->execute()) {
                        $err = $updScheme->error;
                        $updScheme->close();
                        return ['success' => false, 'message' => $err ?: 'Could not update student scheme to match batch.'];
                    }
                    $updScheme->close();
                    if (isMultiCourseSystemInstalled($conn)) {
                        $enr = $conn->prepare('UPDATE student_enrollments SET scheme_id = ? WHERE student_record_id = ?');
                        if ($enr) {
                            $enr->bind_param('ii', $batchScheme, $studentRecordId);
                            $enr->execute();
                            $enr->close();
                        }
                    }
                    if (function_exists('syncStudentEnrollmentRecord')) {
                        syncStudentEnrollmentRecord($conn, $studentRecordId);
                    }
                }
            }
        }

        $studentIdStr = trim((string) ($studentRow['student_id'] ?? ''));
        if ($studentIdStr === '') {
            return ['success' => false, 'message' => 'Student ID is missing on the enrollment record.'];
        }

        pruneStudentBatchLinksForCourse($conn, $studentRecordId, (int) $batch['course_id'], $batchId);

        $hasRecordCol = $conn->query("SHOW COLUMNS FROM batch_students LIKE 'student_record_id'");
        $useRecordCol = ($hasRecordCol && $hasRecordCol->num_rows > 0);

        // Legacy schema stores students.id (INT) in batch_students.student_id — not the login string.
        // Inserting NIELIT/... into an INT column becomes 0 and breaks unique keys / joins.
        $studentIdColType = '';
        $typeRes = $conn->query("SHOW COLUMNS FROM batch_students LIKE 'student_id'");
        if ($typeRes && ($typeRow = $typeRes->fetch_assoc())) {
            $studentIdColType = strtolower((string) ($typeRow['Type'] ?? ''));
        }
        $studentIdIsNumeric = (strpos($studentIdColType, 'int') !== false)
            || (strpos($studentIdColType, 'decimal') !== false)
            || (strpos($studentIdColType, 'float') !== false)
            || (strpos($studentIdColType, 'double') !== false);
        $batchStudentKey = $studentIdIsNumeric ? (string) $studentRecordId : $studentIdStr;

        if ($useRecordCol) {
            $check = $conn->prepare(
                'SELECT id FROM batch_students
                 WHERE batch_id = ?
                   AND (
                        student_record_id = ?
                        OR student_id = ?
                        OR LOWER(TRIM(CAST(student_id AS CHAR))) = LOWER(?)
                   )
                 LIMIT 1'
            );
            if ($check) {
                $check->bind_param('iiis', $batchId, $studentRecordId, $studentRecordId, $studentIdStr);
                $check->execute();
                if ($check->get_result()->num_rows > 0) {
                    $check->close();
                    if (!isset($sameCourseAsStudentRow) || $sameCourseAsStudentRow) {
                        $fixUpd = $conn->prepare("UPDATE students SET batch_id = ?, status = 'active' WHERE id = ?");
                        if ($fixUpd) {
                            $fixUpd->bind_param('ii', $batchId, $studentRecordId);
                            $fixUpd->execute();
                            $fixUpd->close();
                        }
                        if (function_exists('alignStudentRecordToBatchCourse')) {
                            alignStudentRecordToBatchCourse($conn, $studentRecordId, $batchCourseId);
                        }
                    }
                    return ['success' => true, 'message' => 'Student is already in this batch.'];
                }
                $check->close();
            }
            $stmt = $conn->prepare('INSERT INTO batch_students (batch_id, student_id, student_record_id, enrollment_date) VALUES (?, ?, ?, NOW())');
            if (!$stmt) {
                return ['success' => false, 'message' => $conn->error];
            }
            if ($studentIdIsNumeric) {
                $stmt->bind_param('iii', $batchId, $studentRecordId, $studentRecordId);
            } else {
                $stmt->bind_param('isi', $batchId, $batchStudentKey, $studentRecordId);
            }
        } else {
            $check = $conn->prepare(
                'SELECT id FROM batch_students
                 WHERE batch_id = ?
                   AND (student_id = ? OR LOWER(TRIM(CAST(student_id AS CHAR))) = LOWER(?))
                 LIMIT 1'
            );
            if ($check) {
                $check->bind_param('iis', $batchId, $studentRecordId, $studentIdStr);
                $check->execute();
                if ($check->get_result()->num_rows > 0) {
                    $check->close();
                    if (!isset($sameCourseAsStudentRow) || $sameCourseAsStudentRow) {
                        $fixUpd = $conn->prepare("UPDATE students SET batch_id = ?, status = 'active' WHERE id = ?");
                        if ($fixUpd) {
                            $fixUpd->bind_param('ii', $batchId, $studentRecordId);
                            $fixUpd->execute();
                            $fixUpd->close();
                        }
                        if (function_exists('alignStudentRecordToBatchCourse')) {
                            alignStudentRecordToBatchCourse($conn, $studentRecordId, $batchCourseId);
                        }
                    }
                    return ['success' => true, 'message' => 'Student is already in this batch.'];
                }
                $check->close();
            }
            $stmt = $conn->prepare('INSERT INTO batch_students (batch_id, student_id, enrollment_date) VALUES (?, ?, NOW())');
            if (!$stmt) {
                return ['success' => false, 'message' => $conn->error];
            }
            if ($studentIdIsNumeric) {
                $stmt->bind_param('ii', $batchId, $studentRecordId);
            } else {
                $stmt->bind_param('is', $batchId, $batchStudentKey);
            }
        }

        if (!$stmt->execute()) {
            $err = $stmt->error;
            $stmt->close();
            // Recover if a concurrent/legacy row already exists.
            if (stripos($err, 'duplicate') !== false) {
                if (!isset($sameCourseAsStudentRow) || $sameCourseAsStudentRow) {
                    $fixUpd = $conn->prepare("UPDATE students SET batch_id = ?, status = 'active', approved_by = ?, approved_at = NOW() WHERE id = ?");
                    if ($fixUpd) {
                        $fixUpd->bind_param('isi', $batchId, $adminName, $studentRecordId);
                        $fixUpd->execute();
                        $fixUpd->close();
                    }
                }
                if ($useRecordCol) {
                    $fixLink = $conn->prepare(
                        'UPDATE batch_students
                         SET student_record_id = ?
                         WHERE batch_id = ?
                           AND (student_id = ? OR student_record_id = ? OR LOWER(TRIM(CAST(student_id AS CHAR))) = LOWER(?))'
                    );
                    if ($fixLink) {
                        $fixLink->bind_param('iiiis', $studentRecordId, $batchId, $studentRecordId, $studentRecordId, $studentIdStr);
                        $fixLink->execute();
                        $fixLink->close();
                    }
                }
                if (function_exists('alignStudentRecordToBatchCourse')) {
                    alignStudentRecordToBatchCourse($conn, $studentRecordId, $batchCourseId);
                }
                return ['success' => true, 'message' => 'Student linked to this batch.'];
            }
            return ['success' => false, 'message' => $err];
        }
        $stmt->close();

        if (!isset($sameCourseAsStudentRow) || $sameCourseAsStudentRow) {
            $upd = $conn->prepare("UPDATE students SET batch_id = ?, status = 'active', approved_by = ?, approved_at = NOW() WHERE id = ?");
            if ($upd) {
                $upd->bind_param('isi', $batchId, $adminName, $studentRecordId);
                $upd->execute();
                $upd->close();
            }

            if (hasSchemeEnrollmentColumns($conn) && $studentScheme === null && $batchScheme !== null) {
                $schemeUpd = $conn->prepare('UPDATE students SET scheme_id = ? WHERE id = ?');
                if ($schemeUpd) {
                    $schemeUpd->bind_param('ii', $batchScheme, $studentRecordId);
                    $schemeUpd->execute();
                    $schemeUpd->close();
                }
            }
        }

        $enrTableForBatch = $conn->query("SHOW TABLES LIKE 'student_enrollments'");
        if ($enrTableForBatch && $enrTableForBatch->num_rows > 0) {
            $batchCourseIdForEnr = (int) ($batch['course_id'] ?? 0);
            if ($batchCourseIdForEnr > 0 && $studentIdStr !== '') {
                $enrCourseIn = (string) (int) $batchCourseIdForEnr;
                if (function_exists('getCourseIdsWithSameName')) {
                    $enrCourseIds = getCourseIdsWithSameName($conn, $batchCourseIdForEnr);
                    $enrCourseIds = array_values(array_filter(array_map('intval', $enrCourseIds), static fn (int $id): bool => $id > 0));
                    if ($enrCourseIds !== []) {
                        $enrCourseIn = implode(',', $enrCourseIds);
                    }
                }
                $enr = $conn->prepare("UPDATE student_enrollments SET batch_id = ?, status = 'active', approved_by = ?, approved_at = NOW() WHERE course_id IN ({$enrCourseIn}) AND (student_record_id = ? OR student_record_id IN (SELECT id FROM students WHERE student_id = ?))");
                if ($enr) {
                    $enr->bind_param('isis', $batchId, $adminName, $studentRecordId, $studentIdStr);
                    $enr->execute();
                    $enr->close();
                }
                if (hasSchemeEnrollmentColumns($conn) && $batchScheme !== null) {
                    $enrScheme = $conn->prepare("UPDATE student_enrollments SET scheme_id = COALESCE(NULLIF(scheme_id, 0), ?) WHERE (student_record_id = ? OR LOWER(TRIM(IFNULL(student_id,''))) = LOWER(?)) AND course_id = ?");
                    if ($enrScheme) {
                        $enrScheme->bind_param('iisi', $batchScheme, $studentRecordId, $studentIdStr, $batchCourseIdForEnr);
                        $enrScheme->execute();
                        $enrScheme->close();
                    }
                }
            } else {
                $enr = $conn->prepare("UPDATE student_enrollments SET batch_id = COALESCE(batch_id, ?), status = 'active', approved_by = ?, approved_at = NOW() WHERE student_record_id = ?");
                if ($enr) {
                    $enr->bind_param('isi', $batchId, $adminName, $studentRecordId);
                    $enr->execute();
                    $enr->close();
                }
                if (hasSchemeEnrollmentColumns($conn) && $studentScheme === null && $batchScheme !== null) {
                    $enrScheme = $conn->prepare('UPDATE student_enrollments SET scheme_id = ? WHERE student_record_id = ?');
                    if ($enrScheme) {
                        $enrScheme->bind_param('ii', $batchScheme, $studentRecordId);
                        $enrScheme->execute();
                        $enrScheme->close();
                    }
                }
            }
        }

        $batchUpd = $conn->prepare('UPDATE batches SET seats_filled = seats_filled + 1 WHERE id = ?');
        if ($batchUpd) {
            $batchUpd->bind_param('i', $batchId);
            $batchUpd->execute();
            $batchUpd->close();
        }

        if (file_exists(__DIR__ . '/activity_logger.php')) {
            require_once __DIR__ . '/activity_logger.php';
            $sid = (string) ($studentRow['student_id'] ?? $studentRecordId);
            $sname = (string) ($studentRow['name'] ?? $sid);
            $bname = '';
            $bn = $conn->prepare('SELECT batch_name, batch_code FROM batches WHERE id = ? LIMIT 1');
            if ($bn) {
                $bn->bind_param('i', $batchId);
                $bn->execute();
                $br = $bn->get_result()->fetch_assoc();
                $bn->close();
                if ($br) {
                    $bname = trim(($br['batch_name'] ?? '') . ' ' . ($br['batch_code'] ?? ''));
                }
            }
            logActivity($conn, [
                'actor_type' => 'admin',
                'actor_name' => $adminName !== '' ? $adminName : ($_SESSION['admin'] ?? 'Admin'),
                'action' => 'batch_assign',
                'entity_type' => 'batch',
                'entity_id' => (string) $batchId,
                'entity_name' => $bname !== '' ? $bname : ('Batch #' . $batchId),
                'description' => 'Student "' . $sname . '" (' . $sid . ') assigned to batch "' . ($bname !== '' ? $bname : ('#' . $batchId)) . '".',
                'details' => ['student_record_id' => $studentRecordId],
            ]);
        }

        if (file_exists(__DIR__ . '/nielit_registration_helper.php')) {
            require_once __DIR__ . '/nielit_registration_helper.php';
            syncNielitRegistrationNoDefault($conn, $studentRecordId, $batchId);
        }

        if (function_exists('alignStudentRecordToBatchCourse')) {
            alignStudentRecordToBatchCourse($conn, $studentRecordId, (int) ($batch['course_id'] ?? 0));
        }

        return ['success' => true, 'message' => 'Student assigned to batch successfully.'];
    }

    function getBatchByIdForEnrollment(mysqli $conn, int $batchId): ?array {
        if ($batchId <= 0) {
            return null;
        }
        $sql = "SELECT b.id, b.course_id, b.scheme_id, b.batch_name, b.status
                FROM batches b WHERE b.id = ? LIMIT 1";
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('i', $batchId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }

    /**
     * Set or change scheme/project on an existing student enrollment (must match course_schemes).
     */
    function adminUpdateStudentScheme(mysqli $conn, int $studentRecordId, ?int $schemeId): array {
        if (!hasSchemeEnrollmentColumns($conn)) {
            return ['success' => false, 'message' => 'Scheme support is not installed on this system.'];
        }

        $stmt = $conn->prepare('SELECT id, student_id, course_id, scheme_id, batch_id, aadhar FROM students WHERE id = ? LIMIT 1');
        if (!$stmt) {
            return ['success' => false, 'message' => $conn->error];
        }
        $stmt->bind_param('i', $studentRecordId);
        $stmt->execute();
        $studentRow = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$studentRow) {
            return ['success' => false, 'message' => 'Student record not found.'];
        }

        $courseId = (int)($studentRow['course_id'] ?? 0);
        if ($courseId <= 0) {
            return ['success' => false, 'message' => 'Student has no course assigned.'];
        }

        $schemeId = normalizeEnrollmentSchemeId($schemeId);
        $courseSchemes = getSchemesForCourse($conn, $courseId);

        if (!empty($courseSchemes)) {
            if ($schemeId === null) {
                return ['success' => false, 'message' => 'Please select a scheme/project linked to this course.'];
            }
            if (!validateSchemeForCourse($conn, $courseId, $schemeId)) {
                return ['success' => false, 'message' => 'Selected scheme is not linked to this course. Edit the course to add schemes.'];
            }
        } else {
            $schemeId = null;
        }

        $currentScheme = normalizeEnrollmentSchemeId($studentRow['scheme_id'] ?? null);
        if ($currentScheme === $schemeId) {
            return ['success' => true, 'message' => 'Scheme/project is already set for this student.'];
        }

        $aadhar = normalizeAadhar($studentRow['aadhar'] ?? '');
        if ($aadhar !== '' && $schemeId !== null) {
            $otherId = (int)$studentRow['id'];
            $dup = $conn->prepare('SELECT id FROM students WHERE REPLACE(REPLACE(aadhar," ",""),"-","") = ? AND course_id = ? AND scheme_id = ? AND id != ? AND LOWER(status) NOT IN ("rejected") LIMIT 1');
            if ($dup) {
                $dup->bind_param('siii', $aadhar, $courseId, $schemeId, $otherId);
                $dup->execute();
                if ($dup->get_result()->num_rows > 0) {
                    $dup->close();
                    return ['success' => false, 'message' => 'This student already has another enrollment under the selected scheme for this course.'];
                }
                $dup->close();
            }
        }

        if (!empty($studentRow['batch_id'])) {
            $batch = getBatchByIdForEnrollment($conn, (int)$studentRow['batch_id']);
            if ($batch) {
                $batchScheme = normalizeEnrollmentSchemeId($batch['scheme_id'] ?? null);
                if (!canAssignStudentSchemeToBatch($schemeId, $batchScheme)) {
                    return ['success' => false, 'message' => 'Selected scheme does not match the student\'s batch. Remove from batch first or pick a matching scheme.'];
                }
            }
        }

        if ($schemeId === null) {
            $upd = $conn->prepare('UPDATE students SET scheme_id = NULL WHERE id = ?');
            if (!$upd) {
                return ['success' => false, 'message' => $conn->error];
            }
            $upd->bind_param('i', $studentRecordId);
        } else {
            $upd = $conn->prepare('UPDATE students SET scheme_id = ? WHERE id = ?');
            if (!$upd) {
                return ['success' => false, 'message' => $conn->error];
            }
            $upd->bind_param('ii', $schemeId, $studentRecordId);
        }
        if (!$upd->execute()) {
            $err = $upd->error;
            $upd->close();
            return ['success' => false, 'message' => $err];
        }
        $upd->close();

        if (isMultiCourseSystemInstalled($conn)) {
            if ($schemeId === null) {
                $enr = $conn->prepare('UPDATE student_enrollments SET scheme_id = NULL WHERE student_record_id = ?');
                if ($enr) {
                    $enr->bind_param('i', $studentRecordId);
                    $enr->execute();
                    $enr->close();
                }
            } else {
                $enr = $conn->prepare('UPDATE student_enrollments SET scheme_id = ? WHERE student_record_id = ?');
                if ($enr) {
                    $enr->bind_param('ii', $schemeId, $studentRecordId);
                    $enr->execute();
                    $enr->close();
                }
            }
        }

        syncStudentEnrollmentRecord($conn, $studentRecordId);

        if (file_exists(__DIR__ . '/activity_logger.php')) {
            require_once __DIR__ . '/activity_logger.php';
            if (function_exists('logStudentAdminActivity')) {
                $schemeLabel = 'Not set';
                if ($schemeId !== null) {
                    $sn = $conn->prepare('SELECT scheme_name, scheme_code FROM schemes WHERE id = ? LIMIT 1');
                    if ($sn) {
                        $sn->bind_param('i', $schemeId);
                        $sn->execute();
                        $sr = $sn->get_result()->fetch_assoc();
                        $sn->close();
                        if ($sr) {
                            $schemeLabel = trim(($sr['scheme_code'] ?? '') . ' ' . ($sr['scheme_name'] ?? ''));
                        }
                    }
                }
                $sid = (string)($studentRow['student_id'] ?? '');
                $sname = (string)($studentRow['name'] ?? $sid);
                logStudentAdminActivity(
                    $conn,
                    'student_scheme_update',
                    'Changed scheme/project for student "' . $sname . '" (' . $sid . ') to "' . trim($schemeLabel) . '".',
                    $sid,
                    $sname,
                    [
                        'source' => 'student_record_inspector',
                        'student_record_id' => $studentRecordId,
                        'course_id' => $courseId,
                        'old_scheme_id' => $currentScheme,
                        'new_scheme_id' => $schemeId,
                    ]
                );
            }
        }

        return ['success' => true, 'message' => 'Scheme/project updated successfully.'];
    }

    /**
     * Bulk-set scheme/project for enrollments of a course.
     *
     * @param list<int> $allowedSchemeIds schemes linked to the course after save
     * @param string $mode 'force_all' = set every student to $schemeId;
     *                     'preserve' = keep students already on an allowed scheme;
     *                                  only update null / removed-scheme enrollments to $schemeId (fallback)
     * @return array{success:bool,message:string,updated:int,skipped:int,already:int,kept:int}
     */
    function adminSyncCourseStudentsToScheme(mysqli $conn, int $courseId, int $schemeId, array $allowedSchemeIds = [], string $mode = 'force_all'): array
    {
        $empty = ['success' => false, 'message' => '', 'updated' => 0, 'skipped' => 0, 'already' => 0, 'kept' => 0];
        if ($courseId <= 0 || $schemeId <= 0) {
            $empty['message'] = 'Invalid course or scheme.';
            return $empty;
        }
        if (!hasSchemeEnrollmentColumns($conn)) {
            $empty['message'] = 'Scheme support is not installed.';
            return $empty;
        }
        if (!validateSchemeForCourse($conn, $courseId, $schemeId)) {
            $empty['message'] = 'Selected scheme is not linked to this course.';
            return $empty;
        }

        $allowed = [];
        foreach ($allowedSchemeIds as $aid) {
            $aid = (int) $aid;
            if ($aid > 0) {
                $allowed[$aid] = $aid;
            }
        }
        if (empty($allowed)) {
            $allowed[$schemeId] = $schemeId;
        }
        $mode = ($mode === 'preserve') ? 'preserve' : 'force_all';

        $schemeLabel = 'Scheme #' . $schemeId;
        $sn = $conn->prepare('SELECT scheme_name, scheme_code FROM schemes WHERE id = ? LIMIT 1');
        if ($sn) {
            $sn->bind_param('i', $schemeId);
            $sn->execute();
            $sr = $sn->get_result()->fetch_assoc();
            $sn->close();
            if ($sr) {
                $schemeLabel = trim(($sr['scheme_code'] ?? '') . ' — ' . ($sr['scheme_name'] ?? ''));
            }
        }

        $sql = "SELECT s.id, s.scheme_id, s.batch_id, s.student_id, s.name, b.scheme_id AS batch_scheme_id
                FROM students s
                LEFT JOIN batches b ON b.id = s.batch_id
                WHERE s.course_id = ?
                  AND LOWER(COALESCE(s.status, '')) NOT IN ('rejected', 'inactive', 'cancelled')";
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            $empty['message'] = $conn->error ?: 'Could not load students.';
            return $empty;
        }
        $stmt->bind_param('i', $courseId);
        $stmt->execute();
        $res = $stmt->get_result();

        $updated = 0;
        $skipped = 0;
        $already = 0;
        $kept = 0;

        while ($row = $res->fetch_assoc()) {
            $recordId = (int) ($row['id'] ?? 0);
            if ($recordId <= 0) {
                continue;
            }
            $current = normalizeEnrollmentSchemeId($row['scheme_id'] ?? null);

            if ($mode === 'preserve') {
                // Multi-scheme course: leave Regular / SCSP / etc. alone if still linked
                if ($current !== null && isset($allowed[$current])) {
                    $kept++;
                    continue;
                }
            } elseif ($current === $schemeId) {
                $already++;
                continue;
            }

            if ($current === $schemeId) {
                $already++;
                continue;
            }

            $batchId = (int) ($row['batch_id'] ?? 0);
            if ($batchId > 0) {
                $batchScheme = normalizeEnrollmentSchemeId($row['batch_scheme_id'] ?? null);
                if (!canAssignStudentSchemeToBatch($schemeId, $batchScheme)) {
                    $skipped++;
                    continue;
                }
            }

            $result = adminUpdateStudentScheme($conn, $recordId, $schemeId);
            if (!empty($result['success'])) {
                $updated++;
            } else {
                $skipped++;
            }
        }
        $stmt->close();

        $parts = [];
        if ($mode === 'preserve') {
            $parts[] = 'Multiple schemes kept on course';
            if ($kept > 0) {
                $parts[] = $kept . ' student(s) kept on their existing scheme';
            }
            if ($updated > 0) {
                $parts[] = $updated . ' without a matching scheme set to ' . $schemeLabel;
            }
        } else {
            if ($updated > 0) {
                $parts[] = $updated . ' student(s) updated to ' . $schemeLabel;
            }
            if ($already > 0) {
                $parts[] = $already . ' already on that scheme';
            }
        }
        if ($skipped > 0) {
            $parts[] = $skipped . ' skipped (batch scheme mismatch or error)';
        }
        if (empty($parts)) {
            $parts[] = 'No enrolled students to update';
        }

        return [
            'success' => true,
            'message' => implode('. ', $parts) . '.',
            'updated' => $updated,
            'skipped' => $skipped,
            'already' => $already,
            'kept' => $kept,
        ];
    }

    function adminAssignCourseToStudent(mysqli $conn, string $studentIdStr, int $courseId, ?int $batchId, string $adminName, ?int $schemeId = null): array {
        if (!isMultiCourseSystemInstalled($conn)) {
            return ['success' => false, 'message' => 'Multi-course system is not installed. Run migrations/install_multi_course_system.php first.'];
        }

        $studentIdStr = trim($studentIdStr);
        $account = resolveStudentAccount($conn, $studentIdStr);

        if (!$account) {
            $check = $conn->prepare('SELECT aadhar FROM students WHERE student_id = ? LIMIT 1');
            if ($check) {
                $check->bind_param('s', $studentIdStr);
                $check->execute();
                $row = $check->get_result()->fetch_assoc();
                $check->close();
                if ($row && normalizeAadhar($row['aadhar'] ?? '') === '') {
                    return ['success' => false, 'message' => 'Student has no Aadhar on file. Edit the student profile, add Aadhar, then try again.'];
                }
            }
            $exists = $conn->prepare('SELECT id FROM students WHERE student_id = ? LIMIT 1');
            if ($exists) {
                $exists->bind_param('s', $studentIdStr);
                $exists->execute();
                $found = $exists->get_result()->num_rows > 0;
                $exists->close();
                if (!$found) {
                    return ['success' => false, 'message' => 'Student ID not found.'];
                }
            }
            return ['success' => false, 'message' => 'Could not resolve student account. Please ensure the student has a valid Aadhar number.'];
        }

        $accountId = (int)$account['id'];

        $schemeId = normalizeEnrollmentSchemeId($schemeId);
        $courseSchemes = getSchemesForCourse($conn, $courseId);
        if (!empty($courseSchemes) && $schemeId === null) {
            return ['success' => false, 'message' => 'Please select a scheme/project for this course.'];
        }
        if ($schemeId !== null && !validateSchemeForCourse($conn, $courseId, $schemeId)) {
            return ['success' => false, 'message' => 'Invalid scheme/project for the selected course.'];
        }

        if ($schemeId !== null) {
            $inactiveStmt = $conn->prepare("SELECT id FROM students
                WHERE student_id = ? AND course_id = ? AND scheme_id = ?
                AND LOWER(status) = 'inactive' LIMIT 1");
            if ($inactiveStmt) {
                $inactiveStmt->bind_param('sii', $studentIdStr, $courseId, $schemeId);
                $inactiveStmt->execute();
                $inactiveRow = $inactiveStmt->get_result()->fetch_assoc();
                $inactiveStmt->close();
                if ($inactiveRow) {
                    return adminRestoreSchemeEnrollment($conn, (int)$inactiveRow['id']);
                }
            }
        }

        if (isAadharEnrolledInCourseScheme($conn, $account['aadhar'], $courseId, $schemeId)) {
            $schemeLabel = $schemeId ? 'this scheme for this course' : 'this course';
            return ['success' => false, 'message' => "Student is already enrolled in {$schemeLabel}."];
        }

        $tpl = $conn->prepare('SELECT * FROM students WHERE student_id = ? ORDER BY id DESC LIMIT 1');
        if (!$tpl) {
            return ['success' => false, 'message' => 'Database error loading student profile.'];
        }
        $tpl->bind_param('s', $studentIdStr);
        $tpl->execute();
        $profile = $tpl->get_result()->fetch_assoc();
        $tpl->close();
        if (!$profile) {
            return ['success' => false, 'message' => 'Student profile not found.'];
        }

        $courseStmt = $conn->prepare('SELECT course_name FROM courses WHERE id = ?');
        $courseStmt->bind_param('i', $courseId);
        $courseStmt->execute();
        $courseRow = $courseStmt->get_result()->fetch_assoc();
        $courseStmt->close();
        if (!$courseRow) {
            return ['success' => false, 'message' => 'Course not found.'];
        }

        // New admin-assigned enrollments start as pending (same as self-registration).
        // assignEnrollmentToBatch() promotes to active when the student is placed in a batch.
        $status = 'pending';
        $hasAccountCol = $conn->query("SHOW COLUMNS FROM students LIKE 'account_id'");
        $accountColSql = ($hasAccountCol && $hasAccountCol->num_rows > 0) ? ', account_id' : '';
        $accountValSql = ($hasAccountCol && $hasAccountCol->num_rows > 0) ? ', ?' : '';
        $hasSchemeCol = hasSchemeEnrollmentColumns($conn);
        $schemeColSql = $hasSchemeCol ? ', scheme_id' : '';
        $schemeValSql = $hasSchemeCol ? ', ?' : '';

        $sql = "INSERT INTO students (
            course, course_id, training_center, name, father_name, mother_name,
            dob, age, mobile, aadhar, apaar_id, gender, religion, marital_status,
            category, pwd_status, distinguishing_marks, position, nationality, email,
            state, city, pincode, address, college_name, education_details,
            passport_photo, signature, left_thumb_impression, payment_receipt, utr_number, payment_date,
            student_id, password,
            aadhar_card_doc, caste_certificate_doc, tenth_marksheet_doc,
            twelfth_marksheet_doc, graduation_certificate_doc, other_documents_doc,
            status{$schemeColSql}{$accountColSql}, registration_date
        ) VALUES (
            ?,?,?,?,?,?,?,?,?,?,
            ?,?,?,?,?,?,?,?,?,?,
            ?,?,?,?,?,?,?,?,?,?,
            ?,?,?,?,?,?,?,?,?,?,
            ?{$schemeValSql}{$accountValSql}, NOW()
        )";

        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return ['success' => false, 'message' => $conn->error];
        }

        $accountId = (int)$account['id'];
        $bindTypes = 'si' . str_repeat('s', 5) . 'i' . str_repeat('s', 32) . 's';
        if ($hasSchemeCol) {
            $bindTypes .= 'i';
        }
        if ($hasAccountCol && $hasAccountCol->num_rows > 0) {
            $bindTypes .= 'i';
        }

        $args = [
            $courseRow['course_name'], $courseId, $profile['training_center'], $profile['name'], $profile['father_name'],
            $profile['mother_name'], $profile['dob'], $profile['age'], $profile['mobile'], $account['aadhar'],
            $profile['apaar_id'], $profile['gender'], $profile['religion'], $profile['marital_status'],
            $profile['category'], $profile['pwd_status'], $profile['distinguishing_marks'], $profile['position'],
            $profile['nationality'], $profile['email'], $profile['state'], $profile['city'], $profile['pincode'],
            $profile['address'], $profile['college_name'], $profile['education_details'],
            $profile['passport_photo'], $profile['signature'], $profile['left_thumb_impression'],
            $profile['payment_receipt'], $profile['utr_number'], $profile['payment_date'],
            $account['student_id'], $account['password'],
            $profile['aadhar_card_doc'] ?? '', $profile['caste_certificate_doc'] ?? '',
            $profile['tenth_marksheet_doc'] ?? '', $profile['twelfth_marksheet_doc'] ?? '',
            $profile['graduation_certificate_doc'] ?? '', $profile['other_documents_doc'] ?? '',
            $status,
        ];
        if ($hasSchemeCol) {
            $args[] = $schemeId;
        }
        if ($hasAccountCol && $hasAccountCol->num_rows > 0) {
            $args[] = $accountId;
        }
        $stmt->bind_param($bindTypes, ...$args);

        if (!$stmt->execute()) {
            $err = $stmt->error;
            $stmt->close();
            return ['success' => false, 'message' => 'Failed to create enrollment record: ' . $err];
        }
        $studentRecordId = (int)$stmt->insert_id;
        $stmt->close();

        $enrollmentId = createStudentEnrollment($conn, $accountId, $courseId, $studentRecordId, $status, $schemeId);
        if ($enrollmentId === null && isMultiCourseSystemInstalled($conn)) {
            $conn->query('DELETE FROM students WHERE id = ' . (int)$studentRecordId);
            return ['success' => false, 'message' => 'Failed to link scheme enrollment. Please contact admin to run scheme enrollment migration, then try again.'];
        }

        if (function_exists('ensureStudentCourseRemovalArchive') && ensureStudentCourseRemovalArchive($conn)) {
            $clrRem = $conn->prepare('UPDATE student_course_removals SET restored_at = NOW(), restored_by = ? WHERE student_id = ? AND course_id = ? AND restored_at IS NULL');
            if ($clrRem) {
                $clrRem->bind_param('ssi', $adminName, $account['student_id'], $courseId);
                $clrRem->execute();
                $clrRem->close();
            }
        }

        if ($batchId) {
            return assignEnrollmentToBatch($conn, $studentRecordId, $batchId, $adminName);
        }

        $schemeName = '';
        if ($schemeId) {
            $sn = $conn->prepare('SELECT scheme_name FROM schemes WHERE id = ? LIMIT 1');
            if ($sn) {
                $sn->bind_param('i', $schemeId);
                $sn->execute();
                $sr = $sn->get_result()->fetch_assoc();
                $sn->close();
                $schemeName = $sr['scheme_name'] ?? '';
            }
        }

        $msg = 'Student assigned to course successfully (status: Pending — approve from Manage Students when ready).';
        if ($schemeName !== '') {
            $msg = "Student assigned to {$courseRow['course_name']} ({$schemeName}) successfully (status: Pending).";
        }

        if (file_exists(__DIR__ . '/activity_logger.php')) {
            require_once __DIR__ . '/activity_logger.php';
            if (function_exists('logStudentAdminActivity')) {
                $sname = (string)($profile['name'] ?? $studentIdStr);
                logStudentAdminActivity(
                    $conn,
                    'student_assign_course',
                    'Assigned student "' . $sname . '" (' . $studentIdStr . ') to course "' . $courseRow['course_name'] . '"'
                        . ($schemeName !== '' ? ' / scheme "' . $schemeName . '"' : '') . '.',
                    $studentIdStr,
                    $sname,
                    [
                        'source' => 'student_record_inspector',
                        'admin_name' => $adminName,
                        'course_id' => $courseId,
                        'course_name' => $courseRow['course_name'],
                        'scheme_id' => $schemeId,
                        'scheme_name' => $schemeName,
                        'student_record_id' => $studentRecordId ?? null,
                    ]
                );
            }
        }

        return ['success' => true, 'message' => $msg];
    }

    function ensureLegacyAccountFromStudent(mysqli $conn, array $legacyStudent): ?int {
        if (!isMultiCourseSystemInstalled($conn)) {
            return null;
        }
        $aadhar = normalizeAadhar($legacyStudent['aadhar'] ?? '');
        if ($aadhar === '') {
            return null;
        }
        $existing = findAccountByAadhar($conn, $aadhar);
        if ($existing && !empty($existing['id'])) {
            return (int)$existing['id'];
        }

        $accountId = createStudentAccount($conn, [
            'student_id' => $legacyStudent['student_id'],
            'aadhar' => $aadhar,
            'name' => $legacyStudent['name'],
            'email' => $legacyStudent['email'],
            'mobile' => $legacyStudent['mobile'],
            'password' => $legacyStudent['password'],
            'dob' => $legacyStudent['dob'] ?? null,
            'gender' => $legacyStudent['gender'] ?? 'Male',
        ]);

        if (!$accountId) {
            $lookup = $conn->prepare('SELECT id FROM student_accounts WHERE aadhar = ? OR student_id = ? LIMIT 1');
            if ($lookup) {
                $lookup->bind_param('ss', $aadhar, $legacyStudent['student_id']);
                $lookup->execute();
                $found = $lookup->get_result()->fetch_assoc();
                $lookup->close();
                if ($found) {
                    $accountId = (int)$found['id'];
                }
            }
        }

        if ($accountId && !empty($legacyStudent['id'])) {
            linkStudentRecordToAccount($conn, (int)$legacyStudent['id'], $accountId);
            $courseId = (int)($legacyStudent['course_id'] ?? 0);
            if ($courseId > 0) {
                $legacyScheme = normalizeEnrollmentSchemeId($legacyStudent['scheme_id'] ?? null);
                createStudentEnrollment($conn, $accountId, $courseId, (int)$legacyStudent['id'], $legacyStudent['status'] ?? 'pending', $legacyScheme);
            }
        }
        return $accountId;
    }
}
