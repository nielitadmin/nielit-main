<?php
/**
 * Batch assignments for course coordinators.
 * Same idea as admin_course_assignments: a master admin grants specific batches.
 */

if (!function_exists('batch_assignment_ensure_schema')) {
    function batch_assignment_ensure_schema($conn) {
        if (!$conn instanceof mysqli) {
            return false;
        }
        $sql = "CREATE TABLE IF NOT EXISTS admin_batch_assignments (
            id INT NOT NULL AUTO_INCREMENT,
            admin_id INT NOT NULL,
            batch_id INT NOT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            assigned_by INT NULL,
            assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            assignment_type VARCHAR(32) NOT NULL DEFAULT 'Manual',
            PRIMARY KEY (id),
            UNIQUE KEY uniq_admin_batch (admin_id, batch_id),
            KEY idx_batch_active (batch_id, is_active),
            KEY idx_admin_active (admin_id, is_active)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        return (bool) $conn->query($sql);
    }

    function batch_assignment_actor_id($conn = null) {
        if (!empty($_SESSION['admin_id'])) {
            return (int) $_SESSION['admin_id'];
        }
        if (isset($_SESSION['admin']) && is_array($_SESSION['admin']) && !empty($_SESSION['admin']['id'])) {
            return (int) $_SESSION['admin']['id'];
        }
        $username = '';
        if (isset($_SESSION['admin']) && is_string($_SESSION['admin'])) {
            $username = trim($_SESSION['admin']);
        } elseif (!empty($_SESSION['admin_username'])) {
            $username = trim((string) $_SESSION['admin_username']);
        }
        if ($username === '' || !$conn instanceof mysqli) {
            return 0;
        }
        $stmt = $conn->prepare('SELECT id FROM admin WHERE LOWER(username) = LOWER(?) LIMIT 1');
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('s', $username);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $id = (int) ($row['id'] ?? 0);
        if ($id > 0) {
            $_SESSION['admin_id'] = $id;
        }
        return $id;
    }

    function batch_assignment_rows($conn) {
        $result = $conn->query("SELECT aba.id, aba.admin_id, aba.batch_id, aba.assigned_at,
                COALESCE(aba.assignment_type, 'Manual') AS assignment_type,
                a.username AS admin_name, a.email AS admin_email,
                b.batch_name, b.batch_code,
                COALESCE(c.course_name, '') AS course_name,
                COALESCE(ma.username, 'System') AS assigned_by_name
            FROM admin_batch_assignments aba
            JOIN admin a ON aba.admin_id = a.id
            JOIN batches b ON aba.batch_id = b.id
            LEFT JOIN courses c ON b.course_id = c.id
            LEFT JOIN admin ma ON aba.assigned_by = ma.id
            WHERE aba.is_active = 1
            ORDER BY aba.assigned_at DESC, a.username, b.batch_name");
        $rows = [];
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    function batch_assignment_stats($conn) {
        $result = $conn->query("SELECT
            COUNT(DISTINCT admin_id) AS total_coordinators_with_assignments,
            COUNT(id) AS total_assignments,
            COUNT(DISTINCT batch_id) AS total_batches_assigned
            FROM admin_batch_assignments WHERE is_active = 1");
        $stats = $result ? $result->fetch_assoc() : null;
        return $stats ?: [
            'total_coordinators_with_assignments' => 0,
            'total_assignments' => 0,
            'total_batches_assigned' => 0,
        ];
    }

    function batch_assignment_save($conn, $adminId, array $batchIds) {
        $adminId = (int) $adminId;
        $assignedBy = batch_assignment_actor_id($conn);
        if ($adminId <= 0) {
            return ['success' => false, 'type' => 'error', 'message' => 'Please select a valid course coordinator.'];
        }
        if ($batchIds === []) {
            return ['success' => false, 'type' => 'error', 'message' => 'Please select at least one batch to assign.'];
        }

        $actorRole = (string) ($_SESSION['admin_role'] ?? '');
        $isCoordinatorActor = ($actorRole === 'course_coordinator');
        $allowedTargetSql = $isCoordinatorActor
            ? "role = 'assistant_course_coordinator'"
            : "role IN ('course_coordinator', 'assistant_course_coordinator')";

        $role = $conn->prepare("SELECT id, role FROM admin WHERE id = ? AND {$allowedTargetSql} AND is_active = 1");
        if (!$role) {
            return ['success' => false, 'type' => 'error', 'message' => 'Could not check the coordinator.'];
        }
        $role->bind_param('i', $adminId);
        $role->execute();
        if (!$role->get_result()->fetch_assoc()) {
            $role->close();
            return ['success' => false, 'type' => 'error', 'message' => $isCoordinatorActor ? 'That user is not an active assistant course coordinator.' : 'That user is not an active coordinator.'];
        }
        $role->close();

        // If a course_coordinator is delegating, verify each batch belongs to their courses or batches
        $coordAllowedCourseIds = [];
        if ($isCoordinatorActor && $assignedBy > 0) {
            $cs = $conn->prepare('SELECT course_id FROM admin_course_assignments WHERE admin_id = ? AND is_active = 1');
            if ($cs) {
                $cs->bind_param('i', $assignedBy);
                $cs->execute();
                $cres = $cs->get_result();
                while ($crow = $cres->fetch_assoc()) {
                    $coordAllowedCourseIds[(int) $crow['course_id']] = true;
                }
                $cs->close();
            }
        }

        $success = $duplicates = $errors = 0;
        $duplicateNames = [];
        foreach ($batchIds as $batchId) {
            $batchId = (int) $batchId;
            if ($batchId <= 0) {
                continue;
            }
            $nameStmt = $conn->prepare('SELECT batch_name, course_id, created_by FROM batches WHERE id = ?');
            if (!$nameStmt) {
                $errors++;
                continue;
            }
            $nameStmt->bind_param('i', $batchId);
            $nameStmt->execute();
            $batch = $nameStmt->get_result()->fetch_assoc();
            $nameStmt->close();
            if (!$batch) {
                $errors++;
                continue;
            }
            if ($isCoordinatorActor && $assignedBy > 0) {
                $bCourseId = (int) ($batch['course_id'] ?? 0);
                $bCreatedBy = (int) ($batch['created_by'] ?? 0);
                $ownsBatch = ($bCreatedBy === $assignedBy) || isset($coordAllowedCourseIds[$bCourseId]);
                if (!$ownsBatch) {
                    $chkB = $conn->prepare('SELECT 1 FROM admin_batch_assignments WHERE admin_id = ? AND batch_id = ? AND is_active = 1 LIMIT 1');
                    if ($chkB) {
                        $chkB->bind_param('ii', $assignedBy, $batchId);
                        $chkB->execute();
                        $ownsBatch = (bool) $chkB->get_result()->fetch_assoc();
                        $chkB->close();
                    }
                }
                if (!$ownsBatch) {
                    $errors++;
                    continue;
                }
            }
            $batchName = $batch['batch_name'] ?: ('Batch #' . $batchId);

            $exist = $conn->prepare('SELECT id, is_active FROM admin_batch_assignments WHERE admin_id = ? AND batch_id = ?');
            if (!$exist) {
                $errors++;
                continue;
            }
            $exist->bind_param('ii', $adminId, $batchId);
            $exist->execute();
            $existing = $exist->get_result()->fetch_assoc();
            $exist->close();
            if ($existing && (int) $existing['is_active'] === 1) {
                $duplicates++;
                $duplicateNames[] = $batchName;
                continue;
            }

            if ($existing) {
                if ($assignedBy > 0) {
                    $st = $conn->prepare("UPDATE admin_batch_assignments
                        SET is_active = 1, assigned_at = NOW(), assigned_by = ?, assignment_type = 'Manual'
                        WHERE admin_id = ? AND batch_id = ?");
                    $st->bind_param('iii', $assignedBy, $adminId, $batchId);
                } else {
                    $st = $conn->prepare("UPDATE admin_batch_assignments
                        SET is_active = 1, assigned_at = NOW(), assignment_type = 'Manual'
                        WHERE admin_id = ? AND batch_id = ?");
                    $st->bind_param('ii', $adminId, $batchId);
                }
            } elseif ($assignedBy > 0) {
                $st = $conn->prepare("INSERT INTO admin_batch_assignments
                    (admin_id, batch_id, is_active, assigned_by, assigned_at, assignment_type)
                    VALUES (?, ?, 1, ?, NOW(), 'Manual')");
                $st->bind_param('iii', $adminId, $batchId, $assignedBy);
            } else {
                $st = $conn->prepare("INSERT INTO admin_batch_assignments
                    (admin_id, batch_id, is_active, assigned_at, assignment_type)
                    VALUES (?, ?, 1, NOW(), 'Manual')");
                $st->bind_param('ii', $adminId, $batchId);
            }

            if ($st && $st->execute()) {
                $success++;
            } else {
                $errors++;
            }
            if ($st) {
                $st->close();
            }
        }

        $parts = [];
        $type = 'info';
        if ($success) {
            $parts[] = "Successfully assigned $success batch(es) to the coordinator.";
            $type = 'assignment';
        }
        if ($duplicates) {
            $parts[] = count($duplicateNames) === 1
                ? "'{$duplicateNames[0]}' is already assigned to this coordinator."
                : "$duplicates batches are already assigned: " . implode(', ', $duplicateNames) . '.';
            if (!$success) {
                $type = 'warning';
            }
        }
        if ($errors) {
            $parts[] = "Failed to assign $errors batch(es).";
            if (!$success && !$duplicates) {
                $type = 'error';
            }
        }
        return [
            'success' => $success > 0,
            'type' => $type,
            'message' => implode(' ', $parts),
        ];
    }

    /**
     * SQL fragment so a coordinator sees batches they created and batches assigned to them.
     * Bind the admin id twice (created_by, then assignment admin_id).
     */
    function batch_assignment_coordinator_sql($conn, $batchAlias = 'b') {
        batch_assignment_ensure_schema($conn);
        $alias = preg_replace('/[^A-Za-z0-9_]/', '', (string) $batchAlias);
        if ($alias === '') {
            $alias = 'b';
        }
        return "({$alias}.created_by = ? OR {$alias}.id IN (
            SELECT aba.batch_id FROM admin_batch_assignments aba
            WHERE aba.admin_id = ? AND aba.is_active = 1
        ))";
    }

    /**
     * True when two courses.id rows are the same program (duplicate intakes share course_name).
     */
    function coursesAreEquivalentForEnrollment(mysqli $conn, int $courseIdA, int $courseIdB): bool
    {
        $courseIdA = (int) $courseIdA;
        $courseIdB = (int) $courseIdB;
        if ($courseIdA <= 0 || $courseIdB <= 0) {
            return $courseIdA === $courseIdB;
        }
        if ($courseIdA === $courseIdB) {
            return true;
        }
        $collate = function_exists('sqlUtf8mb4Collate') ? sqlUtf8mb4Collate() : 'utf8mb4_unicode_ci';
        $stmt = $conn->prepare(
            "SELECT 1 FROM courses a
             INNER JOIN courses b ON b.id = ?
             WHERE a.id = ?
               AND TRIM(a.course_name) COLLATE {$collate} = TRIM(b.course_name) COLLATE {$collate}
             LIMIT 1"
        );
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('ii', $courseIdB, $courseIdA);
        $stmt->execute();
        $ok = (bool) $stmt->get_result()->fetch_row();
        $stmt->close();
        return $ok;
    }

    /**
     * All courses.id values sharing the same course_name (duplicate intakes, e.g. CCC-JUL vs CCC-OCT).
     *
     * @return int[]
     */
    function getCourseIdsWithSameName(mysqli $conn, int $courseId): array
    {
        $courseId = (int) $courseId;
        if ($courseId <= 0) {
            return [];
        }
        $collate = function_exists('sqlUtf8mb4Collate') ? sqlUtf8mb4Collate() : 'utf8mb4_unicode_ci';
        $stmt = $conn->prepare("SELECT TRIM(course_name) AS n FROM courses WHERE id = ? LIMIT 1");
        if (!$stmt) {
            return [$courseId];
        }
        $stmt->bind_param('i', $courseId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $name = trim((string) ($row['n'] ?? ''));
        if ($name === '') {
            return [$courseId];
        }
        $ids = [$courseId];
        $q = $conn->prepare("SELECT id FROM courses WHERE TRIM(course_name) COLLATE {$collate} = ? COLLATE {$collate}");
        if ($q) {
            $q->bind_param('s', $name);
            $q->execute();
            $res = $q->get_result();
            while ($r = $res->fetch_assoc()) {
                $ids[] = (int) $r['id'];
            }
            $q->close();
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        sort($ids, SORT_NUMERIC);
        return $ids !== [] ? $ids : [$courseId];
    }

    /**
     * Point a student enrollment row at the batch's course when both share the same course_name (JUL vs OCT intake).
     */
    function alignStudentRecordToBatchCourse(mysqli $conn, int $studentRecordId, int $batchCourseId): bool
    {
        $studentRecordId = (int) $studentRecordId;
        $batchCourseId = (int) $batchCourseId;
        if ($studentRecordId <= 0 || $batchCourseId <= 0) {
            return false;
        }
        $stmt = $conn->prepare('SELECT course_id FROM students WHERE id = ? LIMIT 1');
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('i', $studentRecordId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) {
            return false;
        }
        $currentCourseId = (int) ($row['course_id'] ?? 0);
        if ($currentCourseId === $batchCourseId) {
            return true;
        }
        if (!coursesAreEquivalentForEnrollment($conn, $currentCourseId, $batchCourseId)) {
            return false;
        }
        $cStmt = $conn->prepare('SELECT course_name FROM courses WHERE id = ? LIMIT 1');
        if (!$cStmt) {
            return false;
        }
        $cStmt->bind_param('i', $batchCourseId);
        $cStmt->execute();
        $cRow = $cStmt->get_result()->fetch_assoc();
        $cStmt->close();
        $courseName = trim((string) ($cRow['course_name'] ?? ''));
        if ($courseName === '') {
            return false;
        }
        $upd = $conn->prepare('UPDATE students SET course_id = ?, course = ? WHERE id = ?');
        if (!$upd) {
            return false;
        }
        $upd->bind_param('isi', $batchCourseId, $courseName, $studentRecordId);
        $ok = $upd->execute();
        $upd->close();
        if (!$ok) {
            return false;
        }
        $enrTable = @$conn->query("SHOW TABLES LIKE 'student_enrollments'");
        if ($enrTable && $enrTable->num_rows > 0) {
            $enr = $conn->prepare(
                'UPDATE student_enrollments SET course_id = ? WHERE student_record_id = ?'
            );
            if ($enr) {
                $enr->bind_param('ii', $batchCourseId, $studentRecordId);
                $enr->execute();
                $enr->close();
            }
        }
        if (function_exists('syncStudentEnrollmentRecord')) {
            syncStudentEnrollmentRecord($conn, $studentRecordId);
        }
        return true;
    }

    /**
     * Fix students still on CCC-OCT (etc.) while linked to a batch on CCC-JUL — same course_name only.
     */
    function repairStudentCourseIdFromBatchAssignment(mysqli $conn): int
    {
        $enrTable = @$conn->query("SHOW TABLES LIKE 'batch_students'");
        if (!$enrTable || $enrTable->num_rows === 0) {
            return 0;
        }
        $collate = function_exists('sqlUtf8mb4Collate') ? sqlUtf8mb4Collate() : 'utf8mb4_unicode_ci';
        $hasRecordCol = @$conn->query("SHOW COLUMNS FROM batch_students LIKE 'student_record_id'");
        $useRecord = $hasRecordCol && $hasRecordCol->num_rows > 0;
        if ($useRecord) {
            $sql = "UPDATE students s
                    INNER JOIN batch_students bs ON bs.student_record_id = s.id
                    INNER JOIN batches b ON b.id = bs.batch_id
                    INNER JOIN courses cb ON cb.id = b.course_id
                    INNER JOIN courses cs ON cs.id = s.course_id
                    SET s.course_id = b.course_id, s.course = cb.course_name
                    WHERE s.course_id != b.course_id
                      AND TRIM(cs.course_name) COLLATE {$collate} = TRIM(cb.course_name) COLLATE {$collate}
                      AND LOWER(IFNULL(s.status, '')) NOT IN ('inactive', 'rejected')";
        } else {
            $sql = "UPDATE students s
                    INNER JOIN batch_students bs ON bs.student_id = s.id
                    INNER JOIN batches b ON b.id = bs.batch_id
                    INNER JOIN courses cb ON cb.id = b.course_id
                    INNER JOIN courses cs ON cs.id = s.course_id
                    SET s.course_id = b.course_id, s.course = cb.course_name
                    WHERE s.course_id != b.course_id
                      AND TRIM(cs.course_name) COLLATE {$collate} = TRIM(cb.course_name) COLLATE {$collate}
                      AND LOWER(IFNULL(s.status, '')) NOT IN ('inactive', 'rejected')";
        }
        if (!$conn->query($sql)) {
            return 0;
        }
        $n = (int) $conn->affected_rows;
        $seTable = @$conn->query("SHOW TABLES LIKE 'student_enrollments'");
        if ($seTable && $seTable->num_rows > 0 && $useRecord) {
            $sql2 = "UPDATE student_enrollments se
                     INNER JOIN batch_students bs ON bs.student_record_id = se.student_record_id
                     INNER JOIN batches b ON b.id = bs.batch_id
                     INNER JOIN courses cb ON cb.id = b.course_id
                     INNER JOIN courses cs ON cs.id = se.course_id
                     SET se.course_id = b.course_id
                     WHERE se.course_id != b.course_id
                       AND TRIM(cs.course_name) COLLATE {$collate} = TRIM(cb.course_name) COLLATE {$collate}";
            if ($conn->query($sql2)) {
                $n += (int) $conn->affected_rows;
            }
        }
        return $n;
    }

    function studentRecordHasBatchLink(mysqli $conn, int $recordId): bool
    {
        $recordId = (int) $recordId;
        if ($recordId <= 0) {
            return false;
        }
        $stmt = $conn->prepare(
            'SELECT 1 FROM batch_students WHERE student_record_id = ? OR student_id = ? LIMIT 1'
        );
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('ii', $recordId, $recordId);
        $stmt->execute();
        $ok = (bool) $stmt->get_result()->fetch_row();
        $stmt->close();
        return $ok;
    }

    /**
     * Move batch_students (and students.batch_id) from one enrollment record to another (same portal Student ID).
     */
    function transferStudentBatchLinks(mysqli $conn, int $fromRecordId, int $toRecordId): int
    {
        $fromRecordId = (int) $fromRecordId;
        $toRecordId = (int) $toRecordId;
        if ($fromRecordId <= 0 || $toRecordId <= 0 || $fromRecordId === $toRecordId) {
            return 0;
        }
        $moved = 0;
        $hasRecordCol = @$conn->query("SHOW COLUMNS FROM batch_students LIKE 'student_record_id'");
        if ($hasRecordCol && $hasRecordCol->num_rows > 0) {
            $upd = $conn->prepare('UPDATE batch_students SET student_record_id = ? WHERE student_record_id = ?');
            if ($upd) {
                $upd->bind_param('ii', $toRecordId, $fromRecordId);
                $upd->execute();
                $moved += max(0, (int) $upd->affected_rows);
                $upd->close();
            }
        }
        $batchId = 0;
        $bStmt = $conn->prepare('SELECT batch_id FROM students WHERE id = ? LIMIT 1');
        if ($bStmt) {
            $bStmt->bind_param('i', $fromRecordId);
            $bStmt->execute();
            $bRow = $bStmt->get_result()->fetch_assoc();
            $bStmt->close();
            $batchId = (int) ($bRow['batch_id'] ?? 0);
        }
        if ($batchId > 0) {
            $toUpd = $conn->prepare('UPDATE students SET batch_id = ? WHERE id = ?');
            if ($toUpd) {
                $toUpd->bind_param('ii', $batchId, $toRecordId);
                $toUpd->execute();
                $toUpd->close();
            }
            $fromClr = $conn->prepare('UPDATE students SET batch_id = NULL WHERE id = ?');
            if ($fromClr) {
                $fromClr->bind_param('i', $fromRecordId);
                $fromClr->execute();
                $fromClr->close();
            }
        }
        $batchCourseId = 0;
        $bc = $conn->prepare(
            'SELECT b.course_id FROM batch_students bs
             INNER JOIN batches b ON b.id = bs.batch_id
             WHERE bs.student_record_id = ? LIMIT 1'
        );
        if ($bc) {
            $bc->bind_param('i', $toRecordId);
            $bc->execute();
            $bcRow = $bc->get_result()->fetch_assoc();
            $bc->close();
            $batchCourseId = (int) ($bcRow['course_id'] ?? 0);
        }
        if ($batchCourseId > 0) {
            alignStudentRecordToBatchCourse($conn, $toRecordId, $batchCourseId);
        }
        return $moved;
    }

    /**
     * When batch is on a mis-labelled roster row but student_accounts uses another name, attach batch to the account row.
     */
    function repairStudentPortalIdentity(mysqli $conn, string $studentIdStr): int
    {
        $studentIdStr = trim($studentIdStr);
        if ($studentIdStr === '') {
            return 0;
        }
        $accountName = '';
        $acc = $conn->prepare('SELECT name FROM student_accounts WHERE student_id = ? LIMIT 1');
        if ($acc) {
            $acc->bind_param('s', $studentIdStr);
            $acc->execute();
            $accRow = $acc->get_result()->fetch_assoc();
            $acc->close();
            $accountName = strtolower(trim((string) ($accRow['name'] ?? '')));
        }
        if ($accountName === '') {
            return 0;
        }
        $sql = "SELECT s.id, s.name, s.status,
                       (SELECT COUNT(*) FROM batch_students bs WHERE bs.student_record_id = s.id) AS batch_links
                FROM students s
                WHERE s.student_id = ?";
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('s', $studentIdStr);
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = [];
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
        $stmt->close();
        if ($rows === []) {
            return 0;
        }
        $accountRecordId = 0;
        $batchRecordId = 0;
        foreach ($rows as $row) {
            $rid = (int) ($row['id'] ?? 0);
            $nm = strtolower(trim((string) ($row['name'] ?? '')));
            if ($nm === $accountName) {
                $accountRecordId = $rid;
            }
            if ((int) ($row['batch_links'] ?? 0) > 0) {
                $batchRecordId = $rid;
            }
        }
        $actions = 0;
        if ($accountRecordId > 0 && $batchRecordId > 0 && $accountRecordId !== $batchRecordId) {
            $actions += transferStudentBatchLinks($conn, $batchRecordId, $accountRecordId);
            $react = $conn->prepare(
                "UPDATE students SET status = 'active' WHERE id = ? AND LOWER(IFNULL(status,'')) = 'inactive'"
            );
            if ($react) {
                $react->bind_param('i', $accountRecordId);
                $react->execute();
                $actions += (int) $react->affected_rows;
                $react->close();
            }
            $enrTable = @$conn->query("SHOW TABLES LIKE 'student_enrollments'");
            if ($enrTable && $enrTable->num_rows > 0) {
                $enr = $conn->prepare(
                    "UPDATE student_enrollments SET status = 'active' WHERE student_record_id = ?"
                );
                if ($enr) {
                    $enr->bind_param('i', $accountRecordId);
                    $enr->execute();
                    $enr->close();
                }
            }
        } elseif ($batchRecordId > 0 && $accountRecordId === 0) {
            $accNameRaw = '';
            $acc2 = $conn->prepare('SELECT name FROM student_accounts WHERE student_id = ? LIMIT 1');
            if ($acc2) {
                $acc2->bind_param('s', $studentIdStr);
                $acc2->execute();
                $ar = $acc2->get_result()->fetch_assoc();
                $acc2->close();
                $accNameRaw = trim((string) ($ar['name'] ?? ''));
            }
            if ($accNameRaw !== '') {
                $ren = $conn->prepare('UPDATE students SET name = ? WHERE id = ?');
                if ($ren) {
                    $ren->bind_param('si', $accNameRaw, $batchRecordId);
                    $ren->execute();
                    $actions += (int) $ren->affected_rows;
                    $ren->close();
                }
            }
        }
        return $actions;
    }

    /**
     * One active enrollment per student + course_name + scheme (collapse CCC-OCT vs CCC-JUL).
     */
    function repairDuplicateEquivalentCourseEnrollments(mysqli $conn, ?string $studentIdFilter = null): int
    {
        $collate = function_exists('sqlUtf8mb4Collate') ? sqlUtf8mb4Collate() : 'utf8mb4_unicode_ci';
        $sql = "SELECT s.id, s.student_id, s.name, s.course_id, s.scheme_id,
                       TRIM(c.course_name) AS course_name, c.course_code,
                       (SELECT COUNT(*) FROM batch_students bs
                        WHERE bs.student_record_id = s.id OR bs.student_id = s.id) AS batch_links
                FROM students s
                INNER JOIN courses c ON c.id = s.course_id
                WHERE LOWER(IFNULL(s.status, '')) NOT IN ('inactive', 'rejected')";
        if ($studentIdFilter !== null && $studentIdFilter !== '') {
            $sql .= ' AND s.student_id = ?';
        }
        $sql .= " ORDER BY s.student_id, course_name, s.id";
        $stmt = $studentIdFilter !== null && $studentIdFilter !== ''
            ? $conn->prepare($sql)
            : null;
        if ($stmt) {
            $stmt->bind_param('s', $studentIdFilter);
            $stmt->execute();
            $res = $stmt->get_result();
        } else {
            $res = $conn->query($sql);
        }
        if (!$res) {
            if ($stmt) {
                $stmt->close();
            }
            return 0;
        }
        $groups = [];
        while ($row = $res->fetch_assoc()) {
            $sid = trim((string) ($row['student_id'] ?? ''));
            $cname = strtolower(trim((string) ($row['course_name'] ?? '')));
            $scheme = (int) ($row['scheme_id'] ?? 0);
            $key = $sid . '|' . $cname . '|' . $scheme;
            $groups[$key][] = $row;
        }
        if ($stmt) {
            $stmt->close();
        }
        $inactivated = 0;
        foreach ($groups as $members) {
            if (count($members) < 2) {
                continue;
            }
            $accountName = '';
            $sid = trim((string) ($members[0]['student_id'] ?? ''));
            if ($sid !== '') {
                $a = $conn->prepare('SELECT name FROM student_accounts WHERE student_id = ? LIMIT 1');
                if ($a) {
                    $a->bind_param('s', $sid);
                    $a->execute();
                    $ar = $a->get_result()->fetch_assoc();
                    $a->close();
                    $accountName = strtolower(trim((string) ($ar['name'] ?? '')));
                }
            }
            usort($members, static function (array $a, array $b) use ($accountName): int {
                $score = static function (array $r) use ($accountName): int {
                    $s = 0;
                    $nm = strtolower(trim((string) ($r['name'] ?? '')));
                    if ($accountName !== '' && $nm === $accountName) {
                        $s += 10000;
                    }
                    if ((int) ($r['batch_links'] ?? 0) > 0) {
                        $s += 1000;
                    }
                    $s += (int) ($r['id'] ?? 0);
                    return $s;
                };
                return $score($b) <=> $score($a);
            });
            $keepId = (int) ($members[0]['id'] ?? 0);
            foreach (array_slice($members, 1) as $drop) {
                $dropId = (int) ($drop['id'] ?? 0);
                if ($dropId <= 0 || $dropId === $keepId) {
                    continue;
                }
                if ((int) ($drop['batch_links'] ?? 0) > 0 && (int) ($members[0]['batch_links'] ?? 0) === 0) {
                    transferStudentBatchLinks($conn, $dropId, $keepId);
                }
                $upd = $conn->prepare("UPDATE students SET status = 'inactive' WHERE id = ?");
                if ($upd) {
                    $upd->bind_param('i', $dropId);
                    $upd->execute();
                    $inactivated += (int) $upd->affected_rows;
                    $upd->close();
                }
                $enrTable = @$conn->query("SHOW TABLES LIKE 'student_enrollments'");
                if ($enrTable && $enrTable->num_rows > 0) {
                    $enr = $conn->prepare(
                        "UPDATE student_enrollments SET status = 'inactive' WHERE student_record_id = ?"
                    );
                    if ($enr) {
                        $enr->bind_param('i', $dropId);
                        $enr->execute();
                        $enr->close();
                    }
                }
            }
        }
        return $inactivated;
    }
}
