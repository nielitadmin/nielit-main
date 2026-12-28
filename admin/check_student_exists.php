<?php
session_start();
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/theme_loader.php';
require_once __DIR__ . '/../includes/url_helper.php';
require_once __DIR__ . '/../includes/sidebar_theme_helper.php';
require_once __DIR__ . '/../includes/admin_assets.php';
require_once __DIR__ . '/../includes/multi_course_helper.php';
require_once __DIR__ . '/../includes/activity_logger.php';
require_once __DIR__ . '/../includes/nielit_registration_helper.php';
require_once __DIR__ . '/../batch_module/includes/batch_result_helper.php';
require_once __DIR__ . '/includes/student_record_inspector.php';
require_once __DIR__ . '/includes/student_inspector_enrollment.php';
require_once __DIR__ . '/includes/student_inspector_roster.php';
require_once __DIR__ . '/includes/student_inspector_directory.php';
require_once __DIR__ . '/includes/student_inspector_list_import.php';
require_once __DIR__ . '/includes/student_inspector_excel_update.php';
require_once __DIR__ . '/../includes/batch_assignment_helper.php';

if (function_exists('repairStudentCourseIdFromBatchAssignment')) {
    repairStudentCourseIdFromBatchAssignment($conn);
}
if (!isset($_SESSION['admin'])) {
    header('Location: login.php');
    exit();
}

$adminRole = $_SESSION['admin_role'] ?? '';
if ($adminRole !== 'master_admin') {
    $_SESSION['message'] = 'Access denied. Student Record Inspector is for Master Admin only.';
    $_SESSION['message_type'] = 'danger';
    header('Location: students.php');
    exit();
}

ensureNielitRegistrationNoColumns($conn);
ensureBatchResultSchema($conn);
$result_status_options = batch_result_status_options();
$can_manage_result = canManageBatchResultStatus($adminRole);
$can_view_result = canViewBatchResultStatus($adminRole);
$batchModuleAdminUrl = rtrim(APP_URL, '/') . '/batch_module/admin';

$canDelete = true;
$canManageEnrollment = true;
$assignCoursesList = inspectorGetCoursesForAssign($conn);
$flashMessage = '';
$flashType = 'success';

if (isset($_GET['student_list_template'])) {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="student_list_template.csv"');
    echo "Sl. No.,Student Name,Father Name,Mother Name,Date of Birth,Age,Gender,Marital Status,Mobile,Email,Aadhaar,APAAR ID,Nationality,Religion,Category,PWD Status,Position,Address,City,State,Pincode,College / Education,10th Marksheet,12th Marksheet,Graduation Certificate,Caste Certificate,Registration Date\n";
    echo "1,Ramesh Kumar,,,,,,,,,,,,Indian,,,,,Student,,,,,,,\n";
    exit();
}

if (isset($_GET['student_update_template'])) {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="student_update_template.csv"');
    echo "Student ID,Student Name,Mobile,Email,Father Name,Mother Name,Date of Birth,Age,Gender,Category,Status,NIELIT Portal Reg. No.,Aadhaar,APAAR ID,Address,City,State,Pincode\n";
    echo "NIELIT202600001,NARENDRA BEHERA,9876543210,student@example.com,DAITARI BEHERA,SHANTILATA BEHERA,1999-04-25,27,Male,SC,active,BHCCCC0055403,948599249226,344191347917,Sample address,Baleshwar,Odisha,756033\n";
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_student_excel'])) {
    $updateResult = inspectorBulkUpdateStudentsFromExcel($conn, $_POST, $_FILES);
    $_SESSION['inspector_flash'] = [
        'message' => $updateResult['message'],
        'type' => $updateResult['type'],
    ];
    $_SESSION['inspector_update_rows'] = $updateResult['rows'];
    header('Location: check_student_exists.php#student-excel-update');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['import_student_list'])) {
    $importResult = inspectorImportStudentList($conn, $_POST, $_FILES);
    $_SESSION['inspector_flash'] = [
        'message' => $importResult['message'],
        'type' => $importResult['type'],
    ];
    $_SESSION['inspector_import_rows'] = $importResult['rows'];
    header('Location: check_student_exists.php');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // If OCR text is posted from client-side Tesseract.js, parse it and redirect
    if (!empty($_POST['ocr_text'])) {
        $extracted = trim((string)$_POST['ocr_text']);
        $foundId = '';
        if (!empty($extracted)) {
            if (preg_match('/(NIELIT\/[0-9]{4}\/[A-Z]{2,6}\/[0-9]{2,6}|NIELIT[0-9]{9,})/i', $extracted, $m)) {
                $foundId = strtoupper(trim($m[1]));
            }
            if ($foundId === '' && preg_match('/\b(\d{12})\b/', $extracted, $m2)) {
                $foundId = trim($m2[1]);
            }
            if ($foundId === '' && preg_match('/\b(\d{10})\b/', $extracted, $m3)) {
                $foundId = trim($m3[1]);
            }
        }
        if ($foundId !== '') {
            $qs = http_build_query(['student_id' => $foundId]);
            header('Location: check_student_exists.php?' . $qs);
            exit();
        }
        $_SESSION['inspector_flash'] = ['message' => 'Could not extract an identifiable student ID from the image OCR result. Try a clearer photo.', 'type' => 'warning'];
        header('Location: check_student_exists.php');
        exit();
    }
    // Photo-scan handling: extract text (OCR) and redirect to search by parsed identifier
    if (!empty($_FILES['scan_photo']['tmp_name']) && isset($_POST['do_photo_scan'])) {
        $tmp = $_FILES['scan_photo']['tmp_name'];
        $size = $_FILES['scan_photo']['size'] ?? 0;
        if ($size > MAX_FILE_SIZE) {
            $_SESSION['inspector_flash'] = ['message' => 'Uploaded file exceeds maximum allowed size.', 'type' => 'danger'];
            header('Location: check_student_exists.php');
            exit();
        }

        // OCR extraction helper
        function inspector_ocr_extract($filePath)
        {
            $text = '';
            // Try tesseract if available and shell_exec is enabled
            if (function_exists('shell_exec')) {
                $tessCmd = 'tesseract ' . escapeshellarg($filePath) . ' stdout 2>&1';
                $output = @shell_exec($tessCmd);
                if (!empty($output)) {
                    $text = $output;
                }
            }

            // Fallback to OCR.space if Tesseract not available and API key defined and cURL is available
            if (trim($text) === '' && defined('OCR_SPACE_API_KEY') && OCR_SPACE_API_KEY !== '' && function_exists('curl_init')) {
                $ch = curl_init();
                curl_setopt($ch, CURLOPT_URL, 'https://api.ocr.space/parse/image');
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_POST, true);
                $post = [
                    'apikey' => OCR_SPACE_API_KEY,
                    'language' => 'eng',
                ];
                $cfile = new CURLFile($filePath);
                $post['file'] = $cfile;
                curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
                $result = curl_exec($ch);
                curl_close($ch);
                if ($result) {
                    $json = @json_decode($result, true);
                    if (!empty($json['ParsedResults'][0]['ParsedText'])) {
                        $text = $json['ParsedResults'][0]['ParsedText'];
                    }
                }
            }
            return trim($text);
        }

        // --- image hash helpers (aHash) for photo matching ---
        if (!function_exists('inspector_image_ahash')) {
            function inspector_image_ahash(string $filePath): string
            {
                if (!is_file($filePath)) return '';
                $data = @file_get_contents($filePath);
                if ($data === false) return '';
                $im = @imagecreatefromstring($data);
                if ($im === false) return '';
                $thumb = imagecreatetruecolor(8, 8);
                if (!$thumb) { imagedestroy($im); return ''; }
                imagecopyresampled($thumb, $im, 0, 0, 0, 0, 8, 8, imagesx($im), imagesy($im));
                imagedestroy($im);
                $vals = [];
                for ($y = 0; $y < 8; $y++) {
                    for ($x = 0; $x < 8; $x++) {
                        $rgb = imagecolorat($thumb, $x, $y);
                        $r = ($rgb >> 16) & 0xFF;
                        $g = ($rgb >> 8) & 0xFF;
                        $b = $rgb & 0xFF;
                        $lum = (0.299 * $r) + (0.587 * $g) + (0.114 * $b);
                        $vals[] = (int)$lum;
                    }
                }
                imagedestroy($thumb);
                if (count($vals) !== 64) return '';
                $avg = array_sum($vals) / 64.0;
                $bits = '';
                foreach ($vals as $v) { $bits .= ($v >= $avg) ? '1' : '0'; }
                return $bits;
            }
        }

        if (!function_exists('inspector_hamming_distance')) {
            function inspector_hamming_distance(string $a, string $b): int
            {
                if ($a === '' || $b === '') return PHP_INT_MAX;
                $len = min(strlen($a), strlen($b));
                $d = 0;
                for ($i = 0; $i < $len; $i++) { if ($a[$i] !== $b[$i]) $d++; }
                $d += abs(strlen($a) - strlen($b));
                return $d;
            }
        }

        if (!function_exists('inspector_find_photo_match')) {
            function inspector_find_photo_match(string $probePath, $conn, int $limit = 500, int $threshold = 14)
            {
                if (!is_file($probePath) || !($conn instanceof mysqli)) return null;
                $cacheFile = __DIR__ . '/../storage/ocr_hashes.json';
                $cache = [];
                if (is_file($cacheFile)) {
                    $raw = @file_get_contents($cacheFile);
                    $j = @json_decode($raw, true);
                    if (is_array($j)) $cache = $j;
                }
                $probeHash = inspector_image_ahash($probePath);
                if ($probeHash === '') return null;
                $sql = "SELECT id, student_id, passport_photo FROM students WHERE passport_photo IS NOT NULL AND passport_photo != '' ORDER BY id DESC LIMIT " . (int)$limit;
                $res = $conn->query($sql);
                if (!$res) return null;
                $best = null; $bestDist = PHP_INT_MAX; $bestRow = null;
                while ($row = $res->fetch_assoc()) {
                    $rel = ltrim((string)$row['passport_photo'], '/\\');
                    $full = __DIR__ . '/../' . $rel;
                    if (!is_file($full)) continue;
                    $stat = @filemtime($full) ?: 0;
                    $cacheKey = $rel;
                    $cached = $cache[$cacheKey] ?? null;
                    if (!empty($cached) && isset($cached['mtime']) && $cached['mtime'] === $stat && !empty($cached['hash'])) {
                        $h = $cached['hash'];
                    } else {
                        $h = inspector_image_ahash($full);
                        if ($h !== '') { $cache[$cacheKey] = ['mtime' => $stat, 'hash' => $h]; }
                    }
                    if ($h === '') continue;
                    $d = inspector_hamming_distance($probeHash, $h);
                    if ($d < $bestDist) { $bestDist = $d; $best = $row['student_id']; $bestRow = $row; }
                    if ($bestDist <= 8) break;
                }
                @mkdir(dirname($cacheFile), 0755, true);
                @file_put_contents($cacheFile, json_encode($cache));
                if ($best !== null && $bestDist <= $threshold) {
                    return ['student_id' => $best, 'distance' => $bestDist, 'row' => $bestRow];
                }
                return null;
            }
        }

        $extracted = inspector_ocr_extract($tmp);
        $foundId = '';
        if (!empty($extracted)) {
            // Try to find student id patterns like NIELIT/2026/BBSR/0123 or variants
            if (preg_match('/(NIELIT\/[0-9]{4}\/[A-Z]{2,6}\/[0-9]{2,6}|NIELIT[0-9]{9,})/i', $extracted, $m)) {
                $foundId = strtoupper(trim($m[1]));
            }
            // Fallback: 12-digit Aadhar
            if ($foundId === '' && preg_match('/\b(\d{12})\b/', $extracted, $m2)) {
                $foundId = trim($m2[1]);
            }
            // Fallback: 10-digit mobile
            if ($foundId === '' && preg_match('/\b(\d{10})\b/', $extracted, $m3)) {
                $foundId = trim($m3[1]);
            }
        }

        if ($foundId !== '') {
            // Redirect to inspector with parsed identifier (student_id, aadhar or mobile)
            $qs = http_build_query(['student_id' => $foundId]);
            header('Location: check_student_exists.php?' . $qs);
            exit();
        }

        // Try photo-match fallback (server-side) if OCR didn't yield an identifier
        $match = null;
        if (function_exists('inspector_find_photo_match')) {
            $match = inspector_find_photo_match($tmp, $conn, 500, 14);
        }
        if (!empty($match) && !empty($match['student_id'])) {
            $_SESSION['inspector_flash'] = ['message' => 'No OCR identifier found — matched by photo to student ' . (string)$match['student_id'] . ' (distance=' . (int)$match['distance'] . ')', 'type' => 'info'];
            $qs = http_build_query(['student_id' => $match['student_id']]);
            header('Location: check_student_exists.php?' . $qs);
            exit();
        }

        $_SESSION['inspector_flash'] = ['message' => 'Could not extract an identifiable student ID from the image. Try a clearer photo or include visible student ID text.', 'type' => 'warning'];
        header('Location: check_student_exists.php');
        exit();
    }
    $searchParams = [
        'aadhar' => trim($_POST['aadhar'] ?? ''),
        'mobile' => trim($_POST['mobile'] ?? ''),
        'email' => trim($_POST['email'] ?? ''),
        'student_id' => trim($_POST['student_id'] ?? ''),
        'name' => trim($_POST['name'] ?? ''),
        'course_name' => trim($_POST['course_name'] ?? ''),
        'course_id' => (int)($_POST['course_id'] ?? 0),
    ];
    $directoryCriteria = inspectorDirectoryCriteriaFromRequest($_POST);
    $redirectQs = inspectorPageQueryString($searchParams, $directoryCriteria);
    $redirectUrl = 'check_student_exists.php' . ($redirectQs !== '' ? '?' . $redirectQs : '');

    $enrollmentResult = inspectorHandleEnrollmentPost($conn, $adminRole);
    if ($enrollmentResult === null) {
        $enrollmentResult = inspectorHandleRosterPost($conn, $adminRole);
    }
    if ($enrollmentResult !== null) {
        $flashMessage = $enrollmentResult['message'];
        $flashType = $enrollmentResult['type'];
    } elseif ($canDelete) {
        if (($_POST['delete_action'] ?? '') === 'purge_all' && !empty($_POST['confirm_purge'])) {
            $ids = [
                'record_ids' => array_values(array_filter(array_map('intval', explode(',', $_POST['purge_record_ids'] ?? '')))),
                'account_ids' => array_values(array_filter(array_map('intval', explode(',', $_POST['purge_account_ids'] ?? '')))),
                'student_id_strings' => array_values(array_filter(array_map('trim', explode(',', $_POST['purge_student_ids'] ?? '')))),
            ];
            $result = inspectorPurgeAllRelated($conn, $ids);
            $flashMessage = $result['message'];
            $flashType = $result['success'] ? 'success' : 'danger';
            if (file_exists(__DIR__ . '/../includes/activity_logger.php')) {
                require_once __DIR__ . '/../includes/activity_logger.php';
                if (function_exists('logStudentAdminActivity')) {
                    $sidList = implode(', ', array_slice($ids['student_id_strings'], 0, 5));
                    logStudentAdminActivity(
                        $conn,
                        'student_inspector_purge',
                        'Purged related student records via Student Record Inspector'
                            . ($sidList !== '' ? (' for: ' . $sidList) : '') . '.',
                        $ids['student_id_strings'][0] ?? '',
                        $ids['student_id_strings'][0] ?? 'inspector purge',
                        [
                            'source' => 'student_record_inspector',
                            'record_ids' => $ids['record_ids'],
                            'account_ids' => $ids['account_ids'],
                            'student_id_strings' => $ids['student_id_strings'],
                            'result_message' => $result['message'] ?? '',
                        ],
                        !empty($result['success']) ? 'success' : 'failure'
                    );
                }
            }
        } elseif (($_POST['delete_action'] ?? '') === 'delete_one') {
            $recordType = (string)($_POST['record_type'] ?? '');
            $recordId = (int)($_POST['record_id'] ?? 0);
            $result = inspectorDeleteRecord($conn, $recordType, $recordId);
            $flashMessage = $result['message'];
            $flashType = $result['success'] ? 'success' : 'danger';
            if (file_exists(__DIR__ . '/../includes/activity_logger.php')) {
                require_once __DIR__ . '/../includes/activity_logger.php';
                if (function_exists('logStudentAdminActivity')) {
                    logStudentAdminActivity(
                        $conn,
                        'student_inspector_delete',
                        'Deleted inspector record type "' . $recordType . '" (#' . $recordId . ').',
                        (string)$recordId,
                        $recordType . ' #' . $recordId,
                        [
                            'source' => 'student_record_inspector',
                            'record_type' => $recordType,
                            'record_id' => $recordId,
                            'result_message' => $result['message'] ?? '',
                        ],
                        !empty($result['success']) ? 'success' : 'failure'
                    );
                }
            }
        }
    }

    if ($flashMessage !== '') {
        $_SESSION['inspector_flash'] = ['message' => $flashMessage, 'type' => $flashType];
    }
    header('Location: ' . $redirectUrl);
    exit();
}

if (!empty($_SESSION['inspector_flash'])) {
    $flashMessage = $_SESSION['inspector_flash']['message'] ?? '';
    $flashType = $_SESSION['inspector_flash']['type'] ?? 'success';
    unset($_SESSION['inspector_flash']);
}
$importRows = [];
if (!empty($_SESSION['inspector_import_rows']) && is_array($_SESSION['inspector_import_rows'])) {
    $importRows = $_SESSION['inspector_import_rows'];
    unset($_SESSION['inspector_import_rows']);
}
$updateImportRows = [];
if (!empty($_SESSION['inspector_update_rows']) && is_array($_SESSION['inspector_update_rows'])) {
    $updateImportRows = $_SESSION['inspector_update_rows'];
    unset($_SESSION['inspector_update_rows']);
}

$searchCriteria = inspectorCriteriaFromRequest(array_merge($_GET, $_POST));
$aadhar = $searchCriteria['aadhar'];
$mobile = $searchCriteria['mobile'];
$email = $searchCriteria['email'];
$studentId = $searchCriteria['student_id'];
$name = $searchCriteria['name'];
$courseName = $searchCriteria['course_name'];
$courseId = (int)$searchCriteria['course_id'];

$searched = inspectorHasIdentityCriteria($searchCriteria) || inspectorHasCourseCriteria($searchCriteria);
$studentRows = [];
$accountRows = [];
$enrollmentRows = [];
$hiddenStudentRows = [];
$exists = false;
$inAdminPanel = false;
$hasOrphanEnrollments = false;
$summary = 'No search performed yet.';
$relatedRecords = [];
$relatedTotal = 0;
$collectedIds = ['record_ids' => [], 'account_ids' => [], 'student_id_strings' => []];
$enrollmentContext = ['primary_student_id' => '', 'primary_name' => '', 'course_items' => [], 'name_conflicts' => []];
$courseFilterLabel = '';
$searchParams = $searchCriteria;
$directoryCriteria = inspectorDirectoryCriteriaFromRequest($_GET);
$directoryRows = [];
$directorySearched = false;
$directoryContextTitle = 'Student directory';
$activityMentions = [];

if ($searched) {
    $searchResult = inspectorRunSearch($conn, $searchCriteria);
    $studentRows = $searchResult['studentRows'];
    $hiddenStudentRows = $searchResult['hiddenStudentRows'];
    $accountRows = $searchResult['accountRows'];
    $enrollmentRows = $searchResult['enrollmentRows'];
    $courseFilterLabel = $searchResult['courseFilterLabel'];

    $inAdminPanel = !empty($studentRows);
    $hasOrphanEnrollments = empty($studentRows) && !empty($enrollmentRows);
    $exists = $inAdminPanel || !empty($accountRows) || !empty($enrollmentRows) || !empty($hiddenStudentRows);

    if ($inAdminPanel && inspectorHasCourseCriteria($searchCriteria) && !inspectorHasIdentityCriteria($searchCriteria)) {
        $summary = 'Found ' . count($studentRows) . ' student(s) for course filter'
            . ($courseFilterLabel !== '' ? ': ' . $courseFilterLabel : '') . '.';
    } elseif ($inAdminPanel) {
        $summary = 'Student is in the database and SHOULD appear in Admin → Students.';
    } elseif ($hasOrphanEnrollments) {
        $summary = 'Orphan enrollment only — NOT visible in Admin → Students (missing students row).';
    } elseif (!empty($hiddenStudentRows)) {
        $summary = 'Student exists but is rejected/inactive — hidden from Admin → Students.';
    } elseif ($exists) {
        $summary = 'Partial record found (account/enrollment) but not in main students list.';
    } else {
        $summary = 'No matching student found for your search/filter.';
        // Activity Log can still show the name after delete/purge.
        if (($searchCriteria['name'] ?? '') !== '' || ($searchCriteria['student_id'] ?? '') !== '' || ($searchCriteria['mobile'] ?? '') !== '') {
            $activityMentions = inspectorFindActivityMentions($conn, $searchCriteria, 15);
            if (!empty($activityMentions)) {
                $summary = 'No live student record found, but this name/ID appears in Activity Log (often means the student was deleted or purged later).';
            }
        }
    }

    $reconcileSid = '';
    if (inspectorHasIdentityCriteria($searchCriteria)) {
        $reconcileSid = trim((string) ($searchCriteria['student_id'] ?? ''));
        if ($reconcileSid === '' && !empty($studentRows[0]['student_id'])) {
            $reconcileSid = trim((string) $studentRows[0]['student_id']);
        } elseif ($reconcileSid === '' && !empty($hiddenStudentRows[0]['student_id'])) {
            $reconcileSid = trim((string) $hiddenStudentRows[0]['student_id']);
        } elseif ($reconcileSid === '' && !empty($accountRows[0]['student_id'])) {
            $reconcileSid = trim((string) $accountRows[0]['student_id']);
        }
    }
    if ($reconcileSid !== '' && function_exists('reconcileStudentBatchLinksForStudent')) {
        reconcileStudentBatchLinksForStudent($conn, $reconcileSid);
        if (function_exists('repairStudentPortalIdentity')) {
            repairStudentPortalIdentity($conn, $reconcileSid);
        }
        if (function_exists('repairDuplicateEquivalentCourseEnrollments')) {
            repairDuplicateEquivalentCourseEnrollments($conn, $reconcileSid);
        }
        $searchResult = inspectorRunSearch($conn, $searchCriteria);
        $studentRows = $searchResult['studentRows'];
        $hiddenStudentRows = $searchResult['hiddenStudentRows'];
        $accountRows = $searchResult['accountRows'];
        $enrollmentRows = $searchResult['enrollmentRows'];
        $courseFilterLabel = $searchResult['courseFilterLabel'];
        $inAdminPanel = !empty($studentRows);
        $hasOrphanEnrollments = empty($studentRows) && !empty($enrollmentRows);
        $exists = $inAdminPanel || !empty($accountRows) || !empty($enrollmentRows) || !empty($hiddenStudentRows);
        if ($inAdminPanel) {
            $summary = 'Student is in the database and SHOULD appear in Admin → Students.';
        } elseif ($hasOrphanEnrollments) {
            $summary = 'Orphan enrollment only — NOT visible in Admin → Students (missing students row).';
        } elseif (!empty($hiddenStudentRows)) {
            $summary = 'Student exists but is rejected/inactive — hidden from Admin → Students.';
        }
    }

    $collectedIds = inspectorCollectIds($studentRows, $hiddenStudentRows, $accountRows, $enrollmentRows);
    $relatedRecords = inspectorExpandRelatedRecords($conn, $collectedIds);
    foreach ($relatedRecords['students_all'] ?? [] as $row) {
        $collectedIds['record_ids'][] = (int)$row['id'];
        if (!empty($row['student_id'])) {
            $collectedIds['student_id_strings'][] = (string)$row['student_id'];
        }
        if (!empty($row['account_id'])) {
            $collectedIds['account_ids'][] = (int)$row['account_id'];
        }
    }
    foreach ($relatedRecords['enrollments_all'] ?? [] as $row) {
        if (!empty($row['account_id'])) {
            $collectedIds['account_ids'][] = (int)$row['account_id'];
        }
        if (!empty($row['student_record_id'])) {
            $collectedIds['record_ids'][] = (int)$row['student_record_id'];
        }
        if (!empty($row['student_id'])) {
            $collectedIds['student_id_strings'][] = (string)$row['student_id'];
        }
    }
    $collectedIds['record_ids'] = array_values(array_unique(array_filter($collectedIds['record_ids'])));
    $collectedIds['account_ids'] = array_values(array_unique(array_filter($collectedIds['account_ids'])));
    $collectedIds['student_id_strings'] = array_values(array_unique(array_filter($collectedIds['student_id_strings'])));
    $relatedTotal = inspectorCountRelated($relatedRecords);
    $enrollmentContext = inspectorBuildEnrollmentContext(
        $conn,
        $studentRows,
        $hiddenStudentRows,
        $accountRows,
        $enrollmentRows,
        $relatedRecords
    );
}

if (inspectorDirectoryHasCriteria($directoryCriteria)) {
    $directorySearched = true;
    $directoryRows = inspectorDedupeDirectoryRowsByStudentId(
        inspectorFetchDirectoryProfiles($conn, $directoryCriteria)
    );
    $directoryContextTitle = 'Directory — filtered list';
} elseif ($searched && inspectorHasCourseCriteria($searchCriteria) && !inspectorHasIdentityCriteria($searchCriteria)) {
    $directorySearched = true;
    $courseDirectoryCriteria = array_merge($directoryCriteria, [
        'course_id' => (int)$searchCriteria['course_id'],
    ]);
    if (($courseDirectoryCriteria['status'] ?? '') === '') {
        $courseDirectoryCriteria['status'] = 'all';
    }
    $directoryRows = inspectorDedupeDirectoryRowsByStudentId(
        inspectorFetchDirectoryProfiles($conn, $courseDirectoryCriteria)
    );
    $directoryContextTitle = 'Directory — all students in selected course';
} elseif ($searched && $exists) {
    $directoryRecordIds = inspectorCollectDirectoryRecordIds(
        $studentRows,
        $hiddenStudentRows,
        $relatedRecords['students_all'] ?? []
    );
    if (!empty($directoryRecordIds)) {
        $directorySearched = true;
        $directoryRows = inspectorDedupeDirectoryRowsByStudentId(
            inspectorFetchDirectoryProfiles($conn, [], $directoryRecordIds)
        );
        $directoryContextTitle = 'Directory — search matches';
    }
}

// When using top "Filter by Course" only, mirror it in the directory course dropdown.
if ($searched
    && inspectorHasCourseCriteria($searchCriteria)
    && !inspectorHasIdentityCriteria($searchCriteria)
    && (int)($directoryCriteria['course_id'] ?? 0) === 0) {
    $directoryCriteria['course_id'] = (int)$searchCriteria['course_id'];
}

$page_title = 'Student Record Inspector';
$active_theme = loadActiveTheme($conn);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($page_title); ?> - NIELIT Admin</title>
        <?php adminEmitHeadAssets($active_theme); ?>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.5.13/cropper.min.css" rel="stylesheet">
    <style>
        body { background: #f1f5f9; }
        .page-card { background: #fff; border-radius: 12px; box-shadow: 0 4px 16px rgba(15,23,42,.08); }
        .status-found { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
        .status-missing { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
        .status-warning { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
        .status-hidden { background: #e0e7ff; color: #3730a3; border: 1px solid #a5b4fc; }
        .table th { background: #0f172a; color: #fff; font-size: 0.85rem; }
        .link-badge { font-size: 0.75rem; }
        .section-actions { display: flex; gap: 0.5rem; align-items: center; }
    </style>
</head>
<body class="admin-body <?php echo htmlspecialchars(adminBodySidebarClass($conn)); ?>">
<div class="admin-wrapper">
    <?php include __DIR__ . '/includes/sidebar.php'; ?>
    <main class="admin-content">
        <div class="admin-main container-fluid py-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h1 class="h3 mb-1"><i class="fas fa-user-check text-primary"></i> Student Record Inspector</h1>
            <p class="text-muted mb-0">Search by student details or filter by course. Shows all linked records, schemes, batches, and enrollments.</p>
        </div>
        <div class="d-flex gap-2">
            <a href="students.php" class="btn btn-outline-secondary"><i class="fas fa-users"></i> Students</a>
            <a href="dashboard.php" class="btn btn-outline-primary"><i class="fas fa-home"></i> Dashboard</a>
        </div>
    </div>

    <?php if ($flashMessage !== ''): ?>
    <div class="alert alert-<?php echo htmlspecialchars($flashType); ?> alert-dismissible fade show">
        <?php echo htmlspecialchars($flashMessage); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <?php endif; ?>

    <div class="page-card p-4 mb-4">
        <div class="row g-3 mb-3">
            <div class="col-12">
                <form id="photoScanForm" method="POST" enctype="multipart/form-data" class="d-flex gap-2 align-items-center">
                    <label class="form-label mb-0">Scan Photo (student ID / documents)</label>
                    <input type="file" id="scan_photo" name="scan_photo" accept="image/*" class="form-control" data-max="<?php echo (int)MAX_FILE_SIZE; ?>" />
                    <button type="button" id="scanBtn" class="btn btn-secondary">Scan</button>
                    <input type="hidden" name="ocr_text" id="ocr_text" value="" />
                    <small class="text-muted">Use phone photo of student ID or application form (5MB max).</small>
                </form>
                <div id="scan-status" class="small text-muted mt-2" style="display:none">Preparing OCR...</div>
                <div id="scan-preview" class="mt-2" style="display:none">
                    <div class="small text-muted">Preview (preprocessed):</div>
                    <img id="scanPreview" style="max-width:240px; border:1px solid #ddd; padding:4px; margin-top:6px" src="" alt="Preview" />
                </div>
                <canvas id="scanCanvas" style="display:none"></canvas>
            </div>
        </div>
        <form method="GET" class="row g-3">
            <div class="col-md-3">
                <label class="form-label">Aadhar Number</label>
                <input type="text" name="aadhar" class="form-control" maxlength="12"
                       value="<?php echo htmlspecialchars($aadhar); ?>" placeholder="993041115828">
            </div>
            <div class="col-md-3">
                <label class="form-label">Mobile</label>
                <input type="text" name="mobile" class="form-control" maxlength="15"
                       value="<?php echo htmlspecialchars($mobile); ?>" placeholder="8926374271">
            </div>
            <div class="col-md-3">
                <label class="form-label">Email</label>
                <input type="email" name="email" class="form-control"
                       value="<?php echo htmlspecialchars($email); ?>" placeholder="name@email.com">
            </div>
            <div class="col-md-3">
                <label class="form-label">Student ID / NIELIT Portal Reg. No.</label>
                <input type="text" name="student_id" class="form-control"
                       value="<?php echo htmlspecialchars($studentId); ?>" placeholder="NIELIT202600001 or portal reg. no.">
            </div>
            <div class="col-md-4">
                <label class="form-label">Student Name</label>
                <input type="text" name="name" class="form-control"
                       value="<?php echo htmlspecialchars($name); ?>" placeholder="Partial name match">
            </div>
            <div class="col-md-4">
                <label class="form-label">Filter by Course</label>
                <select name="course_id" class="form-select">
                    <option value="">-- All courses --</option>
                    <?php foreach ($assignCoursesList as $course): ?>
                    <option value="<?php echo (int)$course['id']; ?>"<?php echo $courseId === (int)$course['id'] ? ' selected' : ''; ?>>
                        <?php echo htmlspecialchars($course['course_name'] . ' (' . $course['course_code'] . ')'); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label">Course Name / Code</label>
                <input type="text" name="course_name" class="form-control"
                       value="<?php echo htmlspecialchars($courseName); ?>" placeholder="e.g. Data Annotation">
                <small class="text-muted">Or type course name/code (partial match)</small>
            </div>
            <div class="col-12 d-flex align-items-end gap-2">
                <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i> Search</button>
                <a href="check_student_exists.php" class="btn btn-light">Clear</a>
            </div>
        </form>
    </div>

    <?php include __DIR__ . '/includes/student_inspector_list_import_ui.php'; ?>
    <div id="student-excel-update"></div>
    <?php include __DIR__ . '/includes/student_inspector_excel_update_ui.php'; ?>

    <?php if ($canManageEnrollment): ?>
    <?php include __DIR__ . '/includes/student_inspector_roster_ui.php'; ?>
    <?php endif; ?>

    <?php include __DIR__ . '/includes/student_inspector_directory_ui.php'; ?>

    <?php if ($searched):
        $alertClass = 'status-missing';
        if ($inAdminPanel) {
            $alertClass = 'status-found';
        } elseif ($hasOrphanEnrollments) {
            $alertClass = 'status-warning';
        } elseif (!empty($hiddenStudentRows)) {
            $alertClass = 'status-hidden';
        } elseif ($exists) {
            $alertClass = 'status-warning';
        }
    ?>
    <div class="alert <?php echo $alertClass; ?> mb-4">
        <strong><?php echo htmlspecialchars($summary); ?></strong>
        <div class="small mt-1">
            <strong>students (admin list):</strong> <?php echo count($studentRows); ?> |
            accounts: <?php echo count($accountRows); ?> |
            enrollments: <?php echo count($enrollmentRows); ?>
            <?php if ($relatedTotal > 0): ?> | <strong>all linked:</strong> <?php echo (int)$relatedTotal; ?><?php endif; ?>
            <?php if (!empty($hiddenStudentRows)): ?> | hidden rejected/inactive: <?php echo count($hiddenStudentRows); ?><?php endif; ?>
            <?php if ($courseFilterLabel !== ''): ?> | <strong>course:</strong> <?php echo htmlspecialchars($courseFilterLabel); ?><?php endif; ?>
        </div>
        <?php if ($hasOrphanEnrollments): ?>
        <div class="small mt-2">
            <i class="fas fa-exclamation-triangle"></i>
            Admin → Students will <strong>not</strong> show this person until a row exists in the <code>students</code> table.
            Ask them to register again, or add manually in <a href="students.php" class="alert-link">Students</a>.
        </div>
        <?php endif; ?>
        <?php if (!empty($enrollmentContext['name_conflicts'])): ?>
        <div class="small mt-2 text-danger">
            <i class="fas fa-user-times"></i>
            <strong>Data conflict:</strong> The same Student ID is linked to different names on multiple enrollment rows.
            Duplicate CCC intakes (OCT vs JUL) are merged automatically; if two different people share one ID, correct the ID or inactivate the wrong row in the table below.
            <?php foreach ($enrollmentContext['name_conflicts'] as $conflictSid => $names): ?>
                <span class="d-block mt-1"><code><?php echo htmlspecialchars((string) $conflictSid); ?></code>:
                <?php echo htmlspecialchars(implode(' · ', $names)); ?></span>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>

    <?php if ($searched && $exists && $canManageEnrollment && $enrollmentContext['primary_student_id'] !== ''): ?>
    <div class="page-card p-4 mb-4 border border-primary">
        <h2 class="h5 mb-3"><i class="fas fa-book-medical text-primary"></i> Assign Course &amp; Schemes</h2>
        <p class="text-muted small mb-3">
            <strong><?php echo htmlspecialchars($enrollmentContext['primary_name']); ?></strong>
            — <code><?php echo htmlspecialchars($enrollmentContext['primary_student_id']); ?></code>
        </p>
        <div class="d-flex flex-wrap gap-2 mb-3">
            <button type="button" class="btn btn-primary inspector-assign-course-btn"
                    data-student-id="<?php echo htmlspecialchars($enrollmentContext['primary_student_id']); ?>"
                    data-student-name="<?php echo htmlspecialchars($enrollmentContext['primary_name']); ?>">
                <i class="fas fa-book"></i> Assign Course
            </button>
        </div>
        <?php if (!empty($enrollmentContext['course_items'])): ?>
        <div class="table-responsive">
            <table class="table table-sm table-bordered mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Course</th>
                        <th>Record ID</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($enrollmentContext['course_items'] as $item): ?>
                    <tr>
                        <td><?php echo htmlspecialchars($item['course_name']); ?></td>
                        <td><?php echo !empty($item['is_orphan']) ? '<span class="text-danger">missing</span>' : (int)$item['student_record_id']; ?></td>
                        <td><?php echo htmlspecialchars($item['status']); ?></td>
                        <td>
                            <?php if (!empty($item['has_linked_schemes']) && empty($item['is_orphan'])): ?>
                            <button type="button" class="btn btn-sm btn-outline-primary inspector-assign-scheme-btn"
                                    data-student-id="<?php echo htmlspecialchars($item['student_id']); ?>"
                                    data-student-record-id="<?php echo (int)$item['student_record_id']; ?>"
                                    data-student-name="<?php echo htmlspecialchars($enrollmentContext['primary_name']); ?>"
                                    data-course-id="<?php echo (int)$item['course_id']; ?>"
                                    data-course-name="<?php echo htmlspecialchars($item['course_name']); ?>">
                                <i class="fas fa-project-diagram"></i> Manage Schemes
                            </button>
                            <?php elseif (!empty($item['has_linked_schemes']) && !empty($item['is_orphan'])): ?>
                            <span class="text-muted small">Fix orphan record first, then manage schemes</span>
                            <?php else: ?>
                            <span class="text-muted small">No schemes for this course</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
        <p class="text-muted small mb-0">No course enrollments yet. Use <strong>Assign Course</strong> to add one.</p>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($searched && $exists && $canDelete): ?>
    <div class="page-card p-4 mb-4 border border-danger">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <h2 class="h5 mb-1 text-danger"><i class="fas fa-trash-alt"></i> Delete all related records</h2>
                <p class="small text-muted mb-0">Removes enrollments, batch links, attendance, education, certificates, students, and accounts (in safe order).</p>
            </div>
            <form method="POST" action="check_student_exists.php?<?php echo htmlspecialchars(inspectorSearchParams($searchParams)); ?>"
                  onsubmit="return confirm('Delete ALL related records for this search? This cannot be undone.');">
                <input type="hidden" name="delete_action" value="purge_all">
                <input type="hidden" name="confirm_purge" value="1">
                <input type="hidden" name="purge_record_ids" value="<?php echo htmlspecialchars(implode(',', $collectedIds['record_ids'])); ?>">
                <input type="hidden" name="purge_account_ids" value="<?php echo htmlspecialchars(implode(',', $collectedIds['account_ids'])); ?>">
                <input type="hidden" name="purge_student_ids" value="<?php echo htmlspecialchars(implode(',', $collectedIds['student_id_strings'])); ?>">
                <?php echo inspectorHiddenSearchFields($searchParams); ?>
                <button type="submit" class="btn btn-danger"><i class="fas fa-bomb"></i> Delete all (<?php echo (int)$relatedTotal; ?> linked)</button>
            </form>
        </div>
    </div>
    <?php elseif ($searched && $exists && !$canDelete): ?>
    <div class="alert alert-secondary">Delete actions are disabled for Front Office Desk role.</div>
    <?php endif; ?>

    <?php if ($searched && $relatedTotal > 0): ?>
    <div class="page-card p-3 mb-4">
        <h2 class="h6 mb-2"><i class="fas fa-link"></i> All related records found</h2>
        <div class="d-flex flex-wrap gap-2">
            <?php
            $relatedLabels = [
                'students_all' => 'students (all statuses)',
                'enrollments_all' => 'enrollments',
                'batch_students' => 'batch_students',
                'batch_attendance' => 'batch_attendance',
                'education_details' => 'education_details',
                'certificates' => 'certificates',
                'attendance' => 'attendance',
                'attendance_logs' => 'attendance_logs',
                'attendance_summary' => 'attendance_summary',
            ];
            foreach ($relatedLabels as $key => $label):
                $count = count($relatedRecords[$key] ?? []);
                if ($count === 0) {
                    continue;
                }
            ?>
            <span class="badge bg-dark"><?php echo htmlspecialchars($label); ?>: <?php echo $count; ?></span>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <?php if (!empty($studentRows)): ?>
    <div class="page-card p-0 mb-4 overflow-hidden">
        <div class="p-3 border-bottom"><h2 class="h5 mb-0"><i class="fas fa-id-card"></i> students table <span class="badge bg-success">shown in Admin</span></h2></div>
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead>
                    <tr>
                        <th>Record ID</th>
                        <th>Student ID</th>
                        <th>NIELIT Portal Reg. No.</th>
                        <th>Name</th>
                        <th>Mobile</th>
                        <th>Email</th>
                        <th>Course</th>
                        <th>Scheme</th>
                        <th>Batch</th>
                        <th>Status</th>
                        <th>Registered</th>
                        <th>View</th>
                        <?php if ($canDelete): ?><th>Action</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($studentRows as $row): ?>
                    <tr>
                        <td><?php echo (int)$row['id']; ?></td>
                        <td><strong><?php echo htmlspecialchars($row['student_id']); ?></strong></td>
                        <td><?php echo htmlspecialchars(resolveNielitRegistrationNo($row)); ?></td>
                        <td><?php echo htmlspecialchars($row['name']); ?></td>
                        <td><?php echo htmlspecialchars($row['mobile']); ?></td>
                        <td><?php echo htmlspecialchars($row['email']); ?></td>
                        <td>
                            <?php echo htmlspecialchars($row['course_name'] ?? ('ID ' . ($row['course_id'] ?? ''))); ?>
                            <?php if (!empty($row['course_code'])): ?>
                            <br><small class="text-muted"><?php echo htmlspecialchars($row['course_code']); ?></small>
                            <?php endif; ?>
                        </td>
                        <td><?php echo htmlspecialchars($row['scheme_name'] ?? '—'); ?></td>
                        <td><?php echo !empty($row['batch_name']) ? htmlspecialchars($row['batch_name']) : '—'; ?></td>
                        <td><span class="badge bg-secondary"><?php echo htmlspecialchars($row['status']); ?></span></td>
                        <td><?php echo !empty($row['registration_date']) ? date('d M Y', strtotime($row['registration_date'])) : '—'; ?></td>
                        <td><a href="<?php echo htmlspecialchars(inspectorDrillDownUrl($searchParams, $row['student_id'])); ?>" class="btn btn-sm btn-outline-primary">Details</a></td>
                        <?php if ($canDelete): ?>
                        <td><?php echo inspectorDeleteForm('student', (int)$row['id'], $searchParams); ?></td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <?php if (!empty($hiddenStudentRows)): ?>
    <div class="page-card p-0 mb-4 overflow-hidden">
        <div class="p-3 border-bottom"><h2 class="h5 mb-0"><i class="fas fa-eye-slash"></i> students table (rejected / inactive — hidden from Admin)</h2></div>
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead>
                    <tr>
                        <th>Record ID</th>
                        <th>Student ID</th>
                        <th>Name</th>
                        <th>Course</th>
                        <th>Scheme</th>
                        <th>Status</th>
                        <th>Registered</th>
                        <?php if ($canDelete): ?><th>Action</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($hiddenStudentRows as $row): ?>
                    <tr>
                        <td><?php echo (int)$row['id']; ?></td>
                        <td><strong><?php echo htmlspecialchars($row['student_id']); ?></strong></td>
                        <td><?php echo htmlspecialchars($row['name']); ?></td>
                        <td><?php echo htmlspecialchars($row['course_name'] ?? ('ID ' . ($row['course_id'] ?? ''))); ?>
                            <?php if (!empty($row['course_code'])): ?>
                            <br><small class="text-muted"><?php echo htmlspecialchars($row['course_code']); ?></small>
                            <?php endif; ?>
                        </td>
                        <td><?php echo htmlspecialchars($row['scheme_name'] ?? '—'); ?></td>
                        <td><span class="badge bg-danger"><?php echo htmlspecialchars($row['status']); ?></span></td>
                        <td><?php echo !empty($row['registration_date']) ? date('d M Y', strtotime($row['registration_date'])) : '—'; ?></td>
                        <?php if ($canDelete): ?>
                        <td><?php echo inspectorDeleteForm('student', (int)$row['id'], $searchParams); ?></td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <?php if (!empty($accountRows)): ?>
    <div class="page-card p-0 mb-4 overflow-hidden">
        <div class="p-3 border-bottom"><h2 class="h5 mb-0"><i class="fas fa-user-circle"></i> student_accounts table</h2></div>
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead>
                    <tr>
                        <th>Account ID</th>
                        <th>Student ID</th>
                        <th>Name</th>
                        <th>Aadhar</th>
                        <th>Mobile</th>
                        <th>Email</th>
                        <th>Status</th>
                        <th>Created</th>
                        <th>Linked</th>
                        <?php if ($canDelete): ?><th>Action</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($accountRows as $row): ?>
                    <tr>
                        <td><?php echo (int)$row['id']; ?></td>
                        <td><strong><?php echo htmlspecialchars($row['student_id']); ?></strong></td>
                        <td><?php echo htmlspecialchars($row['name']); ?></td>
                        <td><?php echo htmlspecialchars($row['aadhar']); ?></td>
                        <td><?php echo htmlspecialchars($row['mobile']); ?></td>
                        <td><?php echo htmlspecialchars($row['email']); ?></td>
                        <td><?php echo htmlspecialchars($row['status'] ?? '—'); ?></td>
                        <td><?php echo !empty($row['created_at']) ? date('d M Y', strtotime($row['created_at'])) : '—'; ?></td>
                        <td class="small">
                            <?php
                            $enrCount = 0;
                            foreach ($relatedRecords['enrollments_all'] ?? [] as $enr) {
                                if ((int)($enr['account_id'] ?? 0) === (int)$row['id']) {
                                    $enrCount++;
                                }
                            }
                            echo $enrCount . ' enrollment(s)';
                            ?>
                        </td>
                        <?php if ($canDelete): ?>
                        <td><?php echo inspectorDeleteForm('account', (int)$row['id'], $searchParams); ?></td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <?php if (!empty($enrollmentRows)): ?>
    <div class="page-card p-0 mb-4 overflow-hidden">
        <div class="p-3 border-bottom"><h2 class="h5 mb-0"><i class="fas fa-layer-group"></i> student_enrollments<?php if ($hasOrphanEnrollments): ?> <span class="badge bg-warning text-dark" title="Admin → Students lists the students table only">Orphan — missing students row</span><?php endif; ?></h2></div>
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead>
                    <tr>
                        <th>Enrollment ID</th>
                        <th>Student ID</th>
                        <th>Name</th>
                        <th>Course</th>
                        <th>Scheme</th>
                        <th>Record ID</th>
                        <th>Account</th>
                        <th>Status</th>
                        <th>Registered</th>
                        <?php if ($canDelete): ?><th>Action</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($enrollmentRows as $row): ?>
                    <tr>
                        <td><?php echo (int)$row['id']; ?></td>
                        <td><?php echo htmlspecialchars($row['student_id']); ?></td>
                        <td><?php echo htmlspecialchars($row['name']); ?></td>
                        <td><?php echo htmlspecialchars($row['course_name'] ?? ('ID ' . ($row['course_id'] ?? ''))); ?>
                            <?php if (!empty($row['course_code'])): ?>
                            <br><small class="text-muted"><?php echo htmlspecialchars($row['course_code']); ?></small>
                            <?php endif; ?>
                        </td>
                        <td><?php echo htmlspecialchars($row['scheme_name'] ?? '—'); ?></td>
                        <td><?php
                            $recordId = (int)($row['student_record_id'] ?? 0);
                            echo $recordId > 0 ? (string)$recordId : '<span class="text-danger">missing</span>';
                        ?></td>
                        <td><span class="badge bg-light text-dark border">#<?php echo (int)($row['account_id'] ?? 0); ?></span></td>
                        <td><?php echo htmlspecialchars($row['status']); ?></td>
                        <td><?php echo !empty($row['registered_at']) ? date('d M Y', strtotime($row['registered_at'])) : '—'; ?></td>
                        <?php if ($canDelete): ?>
                        <td><?php echo inspectorDeleteForm('enrollment', (int)$row['id'], $searchParams); ?></td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <?php
    $shownStudentIds = array_map(static fn($r) => (int)$r['id'], array_merge($studentRows, $hiddenStudentRows));
    $extraStudents = array_values(array_filter(
        $relatedRecords['students_all'] ?? [],
        static fn($r) => !in_array((int)$r['id'], $shownStudentIds, true)
    ));
    ?>
    <?php if (!empty($extraStudents)): ?>
    <div class="page-card p-0 mb-4 overflow-hidden">
        <div class="p-3 border-bottom"><h2 class="h5 mb-0"><i class="fas fa-database"></i> students (linked by Student ID)</h2></div>
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead>
                    <tr>
                        <th>Record ID</th><th>Student ID</th><th>Name</th><th>Course</th><th>Scheme</th><th>Account</th><th>Status</th>
                        <?php if ($canDelete): ?><th>Action</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($extraStudents as $row): ?>
                    <tr>
                        <td><?php echo (int)$row['id']; ?></td>
                        <td><?php echo htmlspecialchars($row['student_id']); ?></td>
                        <td><?php echo htmlspecialchars($row['name']); ?></td>
                        <td><?php echo htmlspecialchars($row['course_name'] ?? ('ID ' . ($row['course_id'] ?? ''))); ?>
                            <?php if (!empty($row['course_code'])): ?>
                            <br><small class="text-muted"><?php echo htmlspecialchars($row['course_code']); ?></small>
                            <?php endif; ?>
                        </td>
                        <td><?php echo htmlspecialchars($row['scheme_name'] ?? '—'); ?></td>
                        <td><?php echo (int)($row['account_id'] ?? 0) > 0 ? '#' . (int)$row['account_id'] : '—'; ?></td>
                        <td><?php echo htmlspecialchars($row['status']); ?></td>
                        <?php if ($canDelete): ?>
                        <td><?php echo inspectorDeleteForm('student', (int)$row['id'], $searchParams); ?></td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <?php
    $shownEnrollmentIds = array_map(static fn($r) => (int)$r['id'], $enrollmentRows);
    $extraEnrollments = array_values(array_filter(
        $relatedRecords['enrollments_all'] ?? [],
        static fn($r) => !in_array((int)$r['id'], $shownEnrollmentIds, true)
    ));
    ?>
    <?php if (!empty($extraEnrollments)): ?>
    <div class="page-card p-0 mb-4 overflow-hidden">
        <div class="p-3 border-bottom"><h2 class="h5 mb-0"><i class="fas fa-link"></i> student_enrollments (linked via account)</h2></div>
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead>
                    <tr>
                        <th>ID</th><th>Student ID</th><th>Course</th><th>Account</th><th>Record ID</th><th>Status</th>
                        <?php if ($canDelete): ?><th>Action</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($extraEnrollments as $row): ?>
                    <tr>
                        <td><?php echo (int)$row['id']; ?></td>
                        <td><?php echo htmlspecialchars($row['student_id'] ?? '—'); ?></td>
                        <td><?php echo htmlspecialchars($row['course_name'] ?? ('ID ' . ($row['course_id'] ?? ''))); ?>
                            <?php if (!empty($row['course_code'])): ?>
                            <br><small class="text-muted"><?php echo htmlspecialchars($row['course_code']); ?></small>
                            <?php endif; ?>
                        </td>
                        <td><?php echo htmlspecialchars($row['scheme_name'] ?? '—'); ?></td>
                        <td>#<?php echo (int)($row['account_id'] ?? 0); ?></td>
                        <td><?php echo (int)($row['student_record_id'] ?? 0) > 0 ? (int)$row['student_record_id'] : '<span class="text-danger">missing</span>'; ?></td>
                        <td><?php echo htmlspecialchars($row['status']); ?></td>
                        <?php if ($canDelete): ?>
                        <td><?php echo inspectorDeleteForm('enrollment', (int)$row['id'], $searchParams); ?></td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <?php if (!empty($relatedRecords['batch_students'])): ?>
    <div class="page-card p-0 mb-4 overflow-hidden">
        <div class="p-3 border-bottom">
            <h2 class="h5 mb-1"><i class="fas fa-users-class"></i> batch_students — NIELIT Portal Reg. No. &amp; Result Status</h2>
            <p class="small text-muted mb-0">
                Update NIELIT Portal Reg. No. and Result Status here (same as Batch Details).
            </p>
        </div>
        <div class="table-responsive">
            <table class="table table-hover mb-0 align-middle">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Batch</th>
                        <th>Course</th>
                        <th>Student</th>
                        <th>NIELIT Portal Reg. No.</th>
                        <?php if ($can_view_result): ?><th>Result Status</th><?php endif; ?>
                        <th>Enrolled</th>
                        <th>Fees</th>
                        <?php if ($canDelete): ?><th>Action</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($relatedRecords['batch_students'] as $row):
                        $studentRecordId = (int) ($row['resolved_student_record_id'] ?? $row['student_record_id'] ?? $row['student_id'] ?? 0);
                        $batchIdForRow = (int) ($row['batch_id'] ?? 0);
                        $regValue = resolveNielitRegistrationNo([
                            'nielit_registration_no' => $row['nielit_registration_no']
                                ?: ($row['student_nielit_registration_no'] ?? ''),
                            'student_id' => $row['student_code'] ?? '',
                        ]);
                        $rStatus = batch_result_normalize_status($row['result_status'] ?? 'exam_not_applied');
                        $rBadge = batch_result_status_badge_class($rStatus);
                        $inputId = 'inspector_nielit_reg_' . (int) $row['id'];
                    ?>
                    <tr>
                        <td><?php echo (int)$row['id']; ?></td>
                        <td>
                            <?php echo htmlspecialchars(($row['batch_name'] ?? 'Batch') . ' (' . ($row['batch_code'] ?? $row['batch_id']) . ')'); ?>
                            <?php if ($batchIdForRow > 0): ?>
                                <br>
                                <a class="small" href="<?php echo htmlspecialchars($batchModuleAdminUrl . '/batch_details.php?id=' . $batchIdForRow); ?>" target="_blank">
                                    Open batch
                                </a>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php echo htmlspecialchars($row['course_name'] ?? '—'); ?>
                            <?php if (!empty($row['course_code'])): ?>
                                <br><small class="text-muted"><?php echo htmlspecialchars($row['course_code']); ?></small>
                            <?php endif; ?>
                        </td>
                        <td>
                            <strong><?php echo htmlspecialchars($row['student_name'] ?? '—'); ?></strong>
                            <br><small class="text-muted"><?php echo htmlspecialchars($row['student_code'] ?? ('#' . $studentRecordId)); ?></small>
                        </td>
                        <td style="min-width:220px;">
                            <?php if ($studentRecordId > 0 && $batchIdForRow > 0): ?>
                                <div class="d-flex gap-1 align-items-center">
                                    <input type="text"
                                           id="<?php echo htmlspecialchars($inputId); ?>"
                                           class="form-control form-control-sm"
                                           value="<?php echo htmlspecialchars($regValue); ?>"
                                           placeholder="Portal Reg. No.">
                                    <button type="button"
                                            class="btn btn-success btn-sm"
                                            title="Save NIELIT Portal Reg. No."
                                            onclick="inspectorUpdateNielitReg(<?php echo (int) $studentRecordId; ?>, <?php echo (int) $batchIdForRow; ?>, '<?php echo htmlspecialchars($inputId, ENT_QUOTES); ?>', this)">
                                        <i class="fas fa-save"></i>
                                    </button>
                                </div>
                            <?php else: ?>
                                <?php echo htmlspecialchars($regValue !== '' ? $regValue : '—'); ?>
                            <?php endif; ?>
                        </td>
                        <?php if ($can_view_result): ?>
                        <td style="min-width:180px;">
                            <?php if ($can_manage_result && $studentRecordId > 0 && $batchIdForRow > 0): ?>
                                <select class="form-select form-select-sm"
                                        data-batch-id="<?php echo (int) $batchIdForRow; ?>"
                                        data-student-record-id="<?php echo (int) $studentRecordId; ?>"
                                        data-previous="<?php echo htmlspecialchars($rStatus); ?>"
                                        onchange="inspectorSaveResultStatus(this)">
                                    <?php foreach ($result_status_options as $value => $label): ?>
                                        <option value="<?php echo htmlspecialchars($value); ?>" <?php echo $rStatus === $value ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($label); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            <?php else: ?>
                                <span class="badge bg-<?php echo htmlspecialchars($rBadge); ?>">
                                    <?php echo htmlspecialchars($result_status_options[$rStatus] ?? 'Exam-not applied'); ?>
                                </span>
                            <?php endif; ?>
                        </td>
                        <?php endif; ?>
                        <td><?php echo !empty($row['enrollment_date']) ? date('d M Y', strtotime($row['enrollment_date'])) : '—'; ?></td>
                        <td><?php echo htmlspecialchars($row['fees_status'] ?? '—'); ?></td>
                        <?php if ($canDelete): ?>
                        <td><?php echo inspectorDeleteForm('batch_student', (int)$row['id'], $searchParams); ?></td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <?php
    $simpleRelated = [
        'batch_attendance' => ['title' => 'batch_attendance', 'type' => 'batch_attendance', 'cols' => ['id', 'batch_id', 'student_id', 'attendance_date', 'status']],
        'education_details' => ['title' => 'education_details', 'type' => 'education', 'cols' => ['id', 'student_id', 'exam_passed', 'year_of_passing', 'percentage']],
        'certificates' => ['title' => 'certificates', 'type' => 'certificate', 'cols' => ['id', 'student_id', 'certificate_type', 'certificate_number', 'issue_date']],
        'attendance' => ['title' => 'attendance', 'type' => 'attendance', 'cols' => ['id', 'student_id', 'date', 'status']],
        'attendance_logs' => ['title' => 'attendance_logs', 'type' => 'attendance_log', 'cols' => ['id', 'student_id', 'scan_type', 'scan_time']],
        'attendance_summary' => ['title' => 'attendance_summary', 'type' => 'attendance_summary', 'cols' => ['id', 'student_id', 'date', 'status', 'time_in', 'time_out']],
    ];
    foreach ($simpleRelated as $key => $meta):
        if (empty($relatedRecords[$key])) {
            continue;
        }
    ?>
    <div class="page-card p-0 mb-4 overflow-hidden">
        <div class="p-3 border-bottom"><h2 class="h5 mb-0"><i class="fas fa-table"></i> <?php echo htmlspecialchars($meta['title']); ?></h2></div>
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead>
                    <tr>
                        <?php foreach ($meta['cols'] as $col): ?>
                        <th><?php echo htmlspecialchars($col); ?></th>
                        <?php endforeach; ?>
                        <?php if ($canDelete): ?><th>Action</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($relatedRecords[$key] as $row): ?>
                    <tr>
                        <?php foreach ($meta['cols'] as $col): ?>
                        <td><?php echo htmlspecialchars((string)($row[$col] ?? '—')); ?></td>
                        <?php endforeach; ?>
                        <?php if ($canDelete): ?>
                        <td><?php echo inspectorDeleteForm($meta['type'], (int)$row['id'], $searchParams); ?></td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endforeach; ?>

    <?php if ($searched && !$exists && !empty($activityMentions)): ?>
    <div class="page-card p-4 mb-4 border border-info">
        <h2 class="h5 text-info"><i class="fas fa-history"></i> Found in Activity Log only</h2>
        <p class="mb-3 small text-muted">
            Activity Log keeps the student name from past actions even after the live
            <code>students</code> row is deleted/purged. That is why
            <a href="manage_activity.php?q=<?php echo rawurlencode($name !== '' ? $name : $studentId); ?>">manage_activity</a>
            can show the name while this inspector finds nothing live.
        </p>
        <div class="table-responsive">
            <table class="table table-sm table-bordered align-middle mb-0">
                <thead>
                    <tr>
                        <th>When</th>
                        <th>Action</th>
                        <th>Entity ID</th>
                        <th>Name</th>
                        <th>Description</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($activityMentions as $log): ?>
                    <tr>
                        <td class="text-nowrap small">
                            <?php
                            $when = (string)($log['created_at'] ?? '');
                            echo htmlspecialchars(function_exists('formatActivityDateTime') ? formatActivityDateTime($when) : $when);
                            ?>
                        </td>
                        <td><code><?php echo htmlspecialchars((string)($log['action'] ?? '')); ?></code></td>
                        <td>
                            <?php if (!empty($log['entity_id'])): ?>
                            <a href="check_student_exists.php?student_id=<?php echo rawurlencode((string)$log['entity_id']); ?>">
                                <?php echo htmlspecialchars((string)$log['entity_id']); ?>
                            </a>
                            <?php else: ?>
                            —
                            <?php endif; ?>
                        </td>
                        <td><?php echo htmlspecialchars((string)($log['entity_name'] ?? '—')); ?></td>
                        <td class="small"><?php echo htmlspecialchars((string)($log['description'] ?? '')); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($hasOrphanEnrollments): ?>
    <div class="page-card p-4 mb-4 border border-warning">
        <h2 class="h5 text-warning"><i class="fas fa-tools"></i> What to do for orphan enrollments</h2>
        <ol class="mb-0">
            <li>These enrollment rows are <strong>leftover</strong> — the main <code>students</code> row is missing.</li>
            <li>They will <strong>not</strong> appear in Admin → Students until you fix this.</li>
            <li>Ask the student to <strong>register again</strong> from Apply Now (on a computer), <strong>or</strong> add them manually in <a href="students.php">Students</a>.</li>
            <li>Optionally delete orphan enrollments using the <strong>Delete</strong> buttons above, or <strong>Delete all</strong>.</li>
        </ol>
    </div>
    <?php elseif (!$exists): ?>
    <div class="page-card p-4">
        <h2 class="h5">What to do next</h2>
        <ul class="mb-0">
            <li>Ask the student to register again from the course <strong>Apply Now</strong> link (preferably on a computer).</li>
            <li>Or add them manually from <a href="students.php">Admin → Students</a>.</li>
        </ul>
    </div>
    <?php endif; ?>
    <?php endif; ?>
        </div>
    </main>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<?php
if ($canManageEnrollment) {
    include __DIR__ . '/includes/student_inspector_enrollment_ui.php';
}
?>
</body>
</html>
<script src="https://cdn.jsdelivr.net/npm/tesseract.js@2.1.5/dist/tesseract.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.5.13/cropper.min.js"></script>
<script>
// Global error handler to surface unexpected JS errors (helps catch .endsWith issues)
window.addEventListener('error', function(ev) {
    try {
        console.error('Global error caught on inspector page:', ev.error || ev.message, ev.error && ev.error.stack ? ev.error.stack : ev.filename + ':' + ev.lineno + ':' + ev.colno);
        var s = document.getElementById('scan-status');
        if (s) {
            s.style.display = 'block';
            s.textContent = 'OCR error: ' + (ev.message || (ev.error && ev.error.message) || 'Unexpected error');
        }
    } catch (e) {
        console.error('Error while handling global error', e);
    }
});

document.addEventListener('DOMContentLoaded', function(){
    var scanBtn = document.getElementById('scanBtn');
    var fileInput = document.getElementById('scan_photo');
    var status = document.getElementById('scan-status');
    var form = document.getElementById('photoScanForm');
    var previewWrap = document.getElementById('scan-preview');
    var previewImg = document.getElementById('scanPreview');
    var canvas = document.getElementById('scanCanvas');
    var originalImg = null, cropper = null;
    var cropBtn = null, cropScanBtn = null, useTextBtn = null, ocrResultBox = null;

    function ensureCropUI() {
        if (!cropBtn) {
            cropBtn = document.createElement('button');
            cropBtn.type = 'button'; cropBtn.id = 'enableCropBtn'; cropBtn.className = 'btn btn-outline-secondary ms-2'; cropBtn.textContent = 'Enable Crop';
            scanBtn.parentNode.insertBefore(cropBtn, scanBtn.nextSibling);
        }
        if (!cropScanBtn) {
            cropScanBtn = document.createElement('button');
            cropScanBtn.type = 'button'; cropScanBtn.id = 'cropScanBtn'; cropScanBtn.className = 'btn btn-primary ms-2'; cropScanBtn.textContent = 'Crop & Scan';
            scanBtn.parentNode.insertBefore(cropScanBtn, scanBtn.nextSibling);
        }
        if (!ocrResultBox) {
            ocrResultBox = document.createElement('textarea'); ocrResultBox.id = 'ocrResultBox'; ocrResultBox.className = 'form-control mt-2'; ocrResultBox.placeholder = 'OCR result will appear here...'; ocrResultBox.style.display='none'; scanBtn.parentNode.parentNode.appendChild(ocrResultBox);
        }
        if (!useTextBtn) {
            useTextBtn = document.createElement('button'); useTextBtn.type='button'; useTextBtn.id='useTextBtn'; useTextBtn.className='btn btn-success mt-2'; useTextBtn.textContent='Use OCR Text to Search'; useTextBtn.style.display='none'; scanBtn.parentNode.parentNode.appendChild(useTextBtn);
        }
    }

    scanBtn.addEventListener('click', async function(){
        if (!fileInput.files || fileInput.files.length === 0) { alert('Please choose an image file to scan.'); return; }
        var file = fileInput.files[0];
        var max = parseInt(fileInput.dataset.max || '5242880', 10);
        if (file.size > max) { alert('File is too large. Maximum allowed is ' + Math.round(max/1024/1024) + ' MB.'); return; }
        status.style.display = 'block'; status.textContent = 'Initializing OCR...';

        // Preprocess image
        async function preprocessFile(inputFile) {
            return new Promise((resolve, reject) => {
                var url = URL.createObjectURL(inputFile);
                var img = new Image();
                img.onload = function() {
                    var targetW = Math.min(1600, img.width); var scale = targetW / img.width; var targetH = Math.round(img.height * scale);
                    canvas.width = targetW; canvas.height = targetH; var ctx = canvas.getContext('2d'); ctx.fillStyle='#fff'; ctx.fillRect(0,0,canvas.width,canvas.height); ctx.drawImage(img,0,0,canvas.width,canvas.height);
                    try { var imgData = ctx.getImageData(0,0,canvas.width,canvas.height); var data = imgData.data; var contrast=1.2; var brightness=0; for (var i=0;i<data.length;i+=4){ var r=data[i],g=data[i+1],b=data[i+2]; var lum=0.299*r+0.587*g+0.114*b; var v=(lum-128)*contrast+128+brightness; v=Math.max(0,Math.min(255,v)); data[i]=data[i+1]=data[i+2]=v; } ctx.putImageData(imgData,0,0); } catch(e) {}
                    canvas.toBlob(function(blob){ try{ previewImg.src = canvas.toDataURL('image/jpeg',0.9); previewWrap.style.display='block'; }catch(e){} resolve(blob||inputFile); }, 'image/jpeg', 0.9);
                };
                img.onerror = function(err){ reject(err); };
                img.src = url;
            });
        }

        ensureCropUI();
        // show original image for cropping
        if (!originalImg) { originalImg = document.createElement('img'); originalImg.id='scanOriginal'; originalImg.style.maxWidth='480px'; originalImg.style.marginTop='8px'; scanBtn.parentNode.parentNode.appendChild(originalImg); }
        originalImg.src = URL.createObjectURL(file);

        try {
            var preBlob = await preprocessFile(file);
            var worker = Tesseract.createWorker({ logger:function(m){ if (m && m.progress!=null) status.textContent = 'OCR: '+Math.round(m.progress*100)+'% — '+(m.status||''); } });
            await worker.load(); await worker.loadLanguage('eng'); await worker.initialize('eng'); var result = await worker.recognize(preBlob); await worker.terminate(); var text = result && result.data && result.data.text ? result.data.text.trim() : '';
            if (!text) { status.textContent = 'No text extracted. Try a clearer photo.'; return; }
            // Parse for identifiers and auto-submit if found
            function parseIdentifier(t) {
                if (!t || typeof t !== 'string') return '';
                var m = t.match(/(NIELIT\/[0-9]{4}\/[A-Z]{2,6}\/[0-9]{2,6})/i);
                if (m) return m[1].toUpperCase();
                var m2 = t.match(/\b(\d{12})\b/);
                if (m2) return m2[1];
                var m3 = t.match(/\b(\d{10})\b/);
                if (m3) return m3[1];
                return '';
            }
            var parsed = parseIdentifier(text);
            document.getElementById('ocr_text').value = text;
            ensureCropUI(); ocrResultBox.style.display='block'; ocrResultBox.value = text; useTextBtn.style.display='inline-block';
            if (parsed) {
                status.textContent = 'Identifier detected: ' + parsed + '. Submitting search...';
                // submit OCR text to server which will redirect to the student inspector
                form.submit();
                return;
            }
            // No identifier found — try server-side photo-match fallback by submitting the file
            try {
                document.getElementById('ocr_text').value = '';
                var hidden = document.querySelector('input[name="do_photo_scan"]');
                if (!hidden) {
                    hidden = document.createElement('input'); hidden.type='hidden'; hidden.name='do_photo_scan'; hidden.value='1'; form.appendChild(hidden);
                } else { hidden.value='1'; }
                status.textContent = 'No OCR identifier — trying photo-match on server...';
                form.submit();
                return;
            } catch (e) {
                status.textContent='OCR complete — review result below.';
            }
        } catch (err) { console.error('OCR handler error', err); status.textContent = 'OCR error: ' + (err && err.message ? err.message : String(err)); }
    });

    // Handlers for crop and use text
    document.addEventListener('click', async function(e){
        if (e.target && e.target.id === 'enableCropBtn') {
            if (!originalImg) { alert('Choose a photo first.'); return; }
            if (cropper) { cropper.destroy(); cropper=null; e.target.textContent='Enable Crop'; return; }
            cropper = new Cropper(originalImg, { viewMode:1, autoCropArea:0.8 }); e.target.textContent='Disable Crop';
        }
        if (e.target && e.target.id === 'cropScanBtn') {
            if (!originalImg) { alert('Choose a photo first.'); return; }
            var sourceCanvas = cropper ? cropper.getCroppedCanvas({ maxWidth:1600, imageSmoothingQuality:'high' }) : canvas;
            if (!sourceCanvas) { alert('Could not obtain cropped image.'); return; }
            status.style.display='block'; status.textContent='Preparing cropped image...';
            sourceCanvas.toBlob(async function(blob){ try{ var worker = Tesseract.createWorker({ logger:function(m){ if (m && m.progress!=null) status.textContent='OCR: '+Math.round(m.progress*100)+'% — '+(m.status||''); } }); await worker.load(); await worker.loadLanguage('eng'); await worker.initialize('eng'); var res = await worker.recognize(blob); await worker.terminate(); var txt = res && res.data && res.data.text ? res.data.text.trim() : ''; if (!txt){ status.textContent='No text extracted from crop. Try a larger crop or clearer image.'; return; }
                    function parseIdentifier(t) { if (!t || typeof t !== 'string') return ''; var m = t.match(/(NIELIT\/[0-9]{4}\/[A-Z]{2,6}\/[0-9]{2,6})/i); if (m) return m[1].toUpperCase(); var m2 = t.match(/\b(\d{12})\b/); if (m2) return m2[1]; var m3 = t.match(/\b(\d{10})\b/); if (m3) return m3[1]; return ''; }
                    var parsed = parseIdentifier(txt);
                    document.getElementById('ocr_text').value = txt; ensureCropUI(); ocrResultBox.style.display='block'; ocrResultBox.value = txt; useTextBtn.style.display='inline-block';
                    if (parsed) { status.textContent='Identifier detected: ' + parsed + '. Submitting search...'; form.submit(); return; }
                    try {
                        document.getElementById('ocr_text').value = '';
                        var hidden = document.querySelector('input[name="do_photo_scan"]');
                        if (!hidden) { hidden = document.createElement('input'); hidden.type='hidden'; hidden.name='do_photo_scan'; hidden.value='1'; form.appendChild(hidden); } else { hidden.value='1'; }
                        status.textContent='No OCR identifier — trying photo-match on server...'; form.submit(); return;
                    } catch (e) { status.textContent='OCR complete — review result below.'; }
                } catch(err){ status.textContent='OCR error: '+(err.message||err); } }, 'image/jpeg', 0.9);
        }
        if (e.target && e.target.id === 'useTextBtn') { var val = (ocrResultBox && ocrResultBox.value) ? ocrResultBox.value.trim() : ''; if (!val){ alert('No OCR text available.'); return; } document.getElementById('ocr_text').value = val; form.submit(); }
    });
});

(function () {
    const batchAdminBase = <?php echo json_encode($batchModuleAdminUrl, JSON_UNESCAPED_SLASHES); ?>;

    function inspectorToast(message, type) {
        let box = document.getElementById('inspector-toast');
        if (!box) {
            box = document.createElement('div');
            box.id = 'inspector-toast';
            box.style.cssText = 'position:fixed;right:16px;bottom:72px;z-index:1035;min-width:220px;max-width:min(360px, calc(100vw - 88px));';
            document.body.appendChild(box);
        }
        const tone = type === 'success' ? 'success' : (type === 'error' || type === 'danger' ? 'danger' : 'info');
        const alert = document.createElement('div');
        alert.className = 'alert alert-' + tone + ' shadow mb-2 py-2 px-3';
        alert.textContent = message;
        box.appendChild(alert);
        setTimeout(function () {
            alert.remove();
        }, 2800);
    }

    window.inspectorUpdateNielitReg = function (studentId, batchId, inputId, btn) {
        const input = document.getElementById(inputId);
        if (!input) {
            return;
        }
        const regNo = input.value.trim();
        const originalHTML = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';
        fetch(batchAdminBase + '/update_nielit_reg.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'student_id=' + encodeURIComponent(studentId)
                + '&batch_id=' + encodeURIComponent(batchId)
                + '&nielit_reg_no=' + encodeURIComponent(regNo)
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.success) {
                    if (typeof data.nielit_reg_no === 'string') {
                        input.value = data.nielit_reg_no;
                    }
                    btn.innerHTML = '<i class="fas fa-check"></i>';
                    inspectorToast(data.message || 'NIELIT Portal Reg. No. saved.', 'success');
                    setTimeout(function () {
                        btn.innerHTML = originalHTML;
                        btn.disabled = false;
                    }, 1500);
                } else {
                    inspectorToast(data.message || 'Could not save registration number.', 'error');
                    btn.innerHTML = originalHTML;
                    btn.disabled = false;
                }
            })
            .catch(function () {
                inspectorToast('Failed to update registration number.', 'error');
                btn.innerHTML = originalHTML;
                btn.disabled = false;
            });
    };

    window.inspectorSaveResultStatus = function (selectEl) {
        if (!selectEl) {
            return;
        }
        const previous = selectEl.getAttribute('data-previous') || selectEl.value;
        const status = selectEl.value;
        const formData = new FormData();
        formData.append('batch_id', selectEl.getAttribute('data-batch-id') || '');
        formData.append('student_record_id', selectEl.getAttribute('data-student-record-id') || '');
        formData.append('result_status', status);
        selectEl.disabled = true;
        fetch(batchAdminBase + '/save_batch_result_status.php', {
            method: 'POST',
            body: formData
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                selectEl.disabled = false;
                if (data.success) {
                    selectEl.setAttribute('data-previous', status);
                    inspectorToast(data.message || 'Result status updated.', 'success');
                } else {
                    selectEl.value = previous;
                    inspectorToast(data.message || 'Could not save result status.', 'error');
                }
            })
            .catch(function () {
                selectEl.disabled = false;
                selectEl.value = previous;
                inspectorToast('Could not save result status.', 'error');
            });
    };
})();
</script>
