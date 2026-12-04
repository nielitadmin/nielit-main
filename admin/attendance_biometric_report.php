<?php
/**
 * Monthly fingerprint attendance record (IN/OUT grid) with device ID.
 */
session_start();
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/theme_loader.php';
require_once __DIR__ . '/../includes/url_helper.php';
require_once __DIR__ . '/../includes/sidebar_theme_helper.php';
require_once __DIR__ . '/../includes/admin_assets.php';
require_once __DIR__ . '/../includes/institute_branding.php';
require_once __DIR__ . '/../includes/biometric_attendance_helper.php';

date_default_timezone_set('Asia/Kolkata');
if (isset($conn) && $conn instanceof mysqli) {
    @$conn->query("SET time_zone = '+05:30'");
}

if (!isset($_SESSION['admin'])) {
    header('Location: login.php');
    exit;
}

attendance_require_access($conn);

$istNow = new DateTime('now', new DateTimeZone('Asia/Kolkata'));
$year = (int) ($_GET['year'] ?? $istNow->format('Y'));
$month = (int) ($_GET['month'] ?? $istNow->format('n'));
if ($year < 2020 || $year > 2100) {
    $year = (int) $istNow->format('Y');
}
if ($month < 1 || $month > 12) {
    $month = (int) $istNow->format('n');
}
$courseId = (int) ($_GET['course_id'] ?? 0);
$centreId = (int) ($_GET['centre_id'] ?? 0);
$batchId = (int) ($_GET['batch_id'] ?? 0);
$sessionId = (int) ($_GET['session_id'] ?? 0);

ensureBiometricAttendanceTables($conn);
ensureAttendanceInOutTables($conn);
$centres = attendanceListCentres($conn);
$centreLabel = attendanceCentreName($conn, $centreId);
$courses = attendanceListCoursesForCentre($conn, $centreId);
$batches = attendanceListBatchesForCourse($conn, $courseId, $centreId);
$batchLabel = attendanceBatchName($conn, $batchId);
$sessionHeadcounts = fingerprintListSessionHeadcounts($conn, $year, $month, $courseId, $centreId, $batchId);
$report = getFingerprintMonthlyRecord($conn, $year, $month, $courseId, $centreId, $batchId, 'fingerprint', $sessionId);
$sessionHeld = fingerprintSumSessionClassesHeld($conn, $year, $month, $courseId, $centreId, $batchId);
$sessionStudents = ($sessionId > 0 && function_exists('attendanceListSessionStudentPunches'))
    ? attendanceListSessionStudentPunches($conn, $sessionId, 'fingerprint')
    : [];
$selectedSession = null;
foreach ($sessionHeadcounts as $sessRow) {
    if ((int) ($sessRow['id'] ?? 0) === $sessionId) {
        $selectedSession = $sessRow;
        break;
    }
}
$classes_held = $sessionHeld;
if ($classes_held > 0) {
    $report['rows'] = attendanceApplyClassesHeld($report['rows'], $classes_held);
}
$showPct = $classes_held > 0;
$extraCols = 4;
$sessionSetupUrl = app_url('admin/attendance_biometric');
$daysInMonth = (int) $report['days'];
$monthNames = [
    1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April',
    5 => 'May', 6 => 'June', 7 => 'July', 8 => 'August',
    9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December',
];
$monthLabel = $monthNames[$month] . ' ' . $year;
$courseLabel = 'All courses';
foreach ($courses as $course) {
    if ((int) ($course['id'] ?? 0) === $courseId) {
        $courseLabel = attendanceFormatCourseLabel($course);
        break;
    }
}
$seenReportIds = [];
foreach ($report['rows'] as $reportRow) {
    $seenReportIds[strtolower(trim((string) ($reportRow['student_id'] ?? '')))] = true;
}
foreach ($sessionStudents as $sessionStudent) {
    $sessionStudentId = trim((string) ($sessionStudent['student_id'] ?? ''));
    $sessionKey = strtolower($sessionStudentId);
    if ($sessionStudentId === '' || isset($seenReportIds[$sessionKey])) {
        continue;
    }
    $seenReportIds[$sessionKey] = true;
    $report['rows'][] = [
        'student_id' => $sessionStudentId,
        'name' => (string) ($sessionStudent['student_name'] ?? $sessionStudentId),
        'centre' => $centreLabel !== '' ? $centreLabel : '—',
        'batch' => $batchLabel !== '' ? $batchLabel : '—',
        'course' => $courseLabel,
        'department' => $courseLabel,
        'device_id' => '—',
        'days' => [],
        'present_days' => 0,
        'partial_days' => 0,
    ];
}
usort($report['rows'], static function (array $a, array $b): int {
    return strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
});
if ($classes_held > 0 && function_exists('attendanceApplyClassesHeld')) {
    $report['rows'] = attendanceApplyClassesHeld($report['rows'], $classes_held);
}
$batchAttendedCount = 0;
foreach ($report['rows'] as $reportRow) {
    if ((int) ($reportRow['present_days'] ?? 0) + (int) ($reportRow['partial_days'] ?? 0) > 0) {
        $batchAttendedCount++;
    }
}
$printedAt = $istNow->format('d/m/Y g:i:s A') . ' IST';
$logoUrl = app_url('assets/images/bhubaneswar_logo.png');
$latestPunch = fingerprintLatestPunchMonth($conn);
$yearFrom = max((int) date('Y') + 3, 2028, $year, (int) ($latestPunch['year'] ?? 0), (int) ($latestPunch['session_year'] ?? 0));
$requestedDay = (int) ($_GET['day'] ?? 0);
$displayDayNumbers = range(1, $daysInMonth);
if ($requestedDay >= 1 && $requestedDay <= $daysInMonth) {
    $displayDayNumbers = [$requestedDay];
    $report['start'] = sprintf('%04d-%02d-%02d', $year, $month, $requestedDay);
    $report['end'] = $report['start'];
    $monthLabel = $monthNames[$month] . ' ' . $year . ' (day ' . $requestedDay . ')';
}
$colspan = 7 + $extraCols + (count($displayDayNumbers) * 2);
$colspanPrint = 5 + (count($displayDayNumbers) * 2);
$colspanExcel = 7 + $extraCols + (count($displayDayNumbers) * 2);
$studentRowCount = count($report['rows']);

$dayInOutTimes = static function (array $times): array {
    $pairs = $times['pairs'] ?? [];
    if ($pairs === []) {
        $in = trim((string) ($times['in'] ?? ''));
        $out = trim((string) ($times['out'] ?? ''));
        if ($in === '' && $out === '') {
            return ['in' => [], 'out' => []];
        }
        $pairs = [['in' => $in, 'out' => $out]];
    }
    $ins = [];
    $outs = [];
    foreach ($pairs as $pair) {
        $in = trim((string) ($pair['in'] ?? ''));
        $out = trim((string) ($pair['out'] ?? ''));
        if ($in !== '') {
            $ins[] = $in;
        }
        if ($out !== '') {
            $outs[] = $out;
        }
    }
    return ['in' => $ins, 'out' => $outs];
};

$formatTimeList = static function (array $times, bool $html): string {
    if ($times === []) {
        return '';
    }
    if ($html) {
        return implode('<br>', array_map('htmlspecialchars', $times));
    }
    return implode("\n", $times);
};

$compactClock = static function (string $time): string {
    $time = trim($time);
    if ($time === '') {
        return '';
    }
    if (preg_match('/\s*am$/i', $time)) {
        return trim((string) preg_replace('/\s*am$/i', '', $time)) . 'a';
    }
    if (preg_match('/\s*pm$/i', $time)) {
        return trim((string) preg_replace('/\s*pm$/i', '', $time)) . 'p';
    }
    return $time;
};

$formatTimeListCompact = static function (array $times) use ($compactClock): string {
    $out = [];
    foreach ($times as $time) {
        $short = $compactClock((string) $time);
        if ($short !== '') {
            $out[] = htmlspecialchars($short);
        }
    }
    return implode('<br>', $out);
};

$sessionWindowLabel = static function (array $sess): string {
    $start = function_exists('attendanceFormatClock12')
        ? attendanceFormatClock12($sess['start_time'] ?? '', false, false)
        : trim((string) ($sess['start_time'] ?? ''));
    $end = function_exists('attendanceFormatClock12')
        ? attendanceFormatClock12($sess['end_time'] ?? '', false, false)
        : trim((string) ($sess['end_time'] ?? ''));
    $start = trim((string) $start);
    $end = trim((string) $end);
    if ($start !== '' && $end !== '') {
        return $start . ' – ' . $end;
    }
    return $start !== '' ? $start : ($end !== '' ? $end : '—');
};

if (isset($_GET['export']) && $_GET['export'] === 'excel') {
    $filename = 'Attendance_Record_' . $year . '-' . str_pad((string) $month, 2, '0', STR_PAD_LEFT) . '.xls';
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');
    echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40">';
    echo '<head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>';
    echo '<table border="1">';
    echo '<tr><td colspan="' . $colspanExcel . '" style="font-size:18px;font-weight:bold;text-align:center;">Attendance Record</td></tr>';
    echo '<tr><td colspan="' . $colspanExcel . '">Create Time: ' . htmlspecialchars((new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('d/m/Y g:i:s A')) . ' IST</td></tr>';
    echo '<tr><td colspan="' . $colspanExcel . '">Mode Date: ' . htmlspecialchars($report['start']) . ' to ' . htmlspecialchars($report['end']) . '</td></tr>';
    echo '<tr><td colspan="' . $colspanExcel . '">Centre: ' . htmlspecialchars($centreLabel) . '</td></tr>';
    echo '<tr><td colspan="' . $colspanExcel . '">Batch: ' . htmlspecialchars($batchLabel) . '</td></tr>';
    if ($showPct) {
        echo '<tr><td colspan="' . $colspanExcel . '">Total classes held: ' . (int) $classes_held . ' (from session) — Attendance % = (Present + Partial) / ' . (int) $classes_held . '</td></tr>';
    } else {
        echo '<tr><td colspan="' . $colspanExcel . '">Total classes held: not set. Enter it when you create or edit a session on Fingerprint Attendance.</td></tr>';
    }
    echo '<tr><td colspan="' . $colspanExcel . '">NIELIT Bhubaneswar — Fingerprint attendance</td></tr>';
    echo '</table>';
    echo '<br><table border="1">';
    echo '<tr><td colspan="13" style="font-size:16px;font-weight:bold;">Attendance sessions — all active/scheduled sessions plus any with punches in this month</td></tr>';
    echo '<tr style="background:#bbf7d0;font-weight:bold;text-align:center;">';
    echo '<td>Date</td><td>Session</td><td>Time</td><td>Status</td><td>Course</td><td>Section</td><td>Centre</td><td>Created by</td>';
    echo '<td>Students IN</td><td>Students OUT</td><td>Unique students</td><td>Present records</td><td>Partial records</td>';
    echo '</tr>';
    if ($sessionHeadcounts === []) {
        echo '<tr><td colspan="13">No attendance sessions for the selected filters.</td></tr>';
    } else {
        foreach ($sessionHeadcounts as $sess) {
            $courseBits = trim((string) ($sess['course_code'] ?? ''));
            $courseName = trim((string) ($sess['course_name'] ?? ''));
            $courseCell = $courseBits !== '' && $courseName !== '' ? ($courseBits . ' — ' . $courseName) : ($courseName !== '' ? $courseName : ($courseBits !== '' ? $courseBits : '—'));
            echo '<tr>';
            echo '<td>' . htmlspecialchars((string) ($sess['date'] ?? '')) . '</td>';
            echo '<td>' . htmlspecialchars((string) ($sess['session_name'] ?? '')) . '</td>';
            echo '<td>' . htmlspecialchars($sessionWindowLabel($sess)) . '</td>';
            echo '<td>' . htmlspecialchars((string) ($sess['status'] ?? '')) . '</td>';
            echo '<td>' . htmlspecialchars($courseCell) . '</td>';
            echo '<td>' . htmlspecialchars((string) (($sess['batch_name'] ?? '') !== '' ? $sess['batch_name'] : '—')) . '</td>';
            echo '<td>' . htmlspecialchars((string) (($sess['centre_name'] ?? '') !== '' ? $sess['centre_name'] : '—')) . '</td>';
            echo '<td>' . htmlspecialchars((string) (($sess['coordinator_name'] ?? '') !== '' ? $sess['coordinator_name'] : '—')) . '</td>';
            echo '<td style="text-align:center;">' . (int) ($sess['students_in'] ?? 0) . '</td>';
            echo '<td style="text-align:center;">' . (int) ($sess['students_out'] ?? 0) . '</td>';
            echo '<td style="text-align:center;">' . (int) ($sess['students_attended'] ?? 0) . '</td>';
            echo '<td style="text-align:center;">' . (int) ($sess['present_count'] ?? 0) . '</td>';
            echo '<td style="text-align:center;">' . (int) ($sess['partial_count'] ?? 0) . '</td>';
            echo '</tr>';
        }
    }
    if ($sessionId > 0 && $sessionStudents !== []) {
        echo '</table><br><table border="1">';
        echo '<tr><td colspan="6" style="font-size:16px;font-weight:bold;">Students in selected session</td></tr>';
        echo '<tr style="background:#bfdbfe;font-weight:bold;"><td>Student ID</td><td>Name</td><td>First IN</td><td>Last IN</td><td>Last OUT</td><td>Days punched</td></tr>';
        foreach ($sessionStudents as $stu) {
            echo '<tr>';
            echo '<td>' . htmlspecialchars((string) ($stu['student_id'] ?? '')) . '</td>';
            echo '<td>' . htmlspecialchars((string) ($stu['student_name'] ?? '')) . '</td>';
            echo '<td>' . htmlspecialchars((string) ($stu['first_in'] ?? '')) . '</td>';
            echo '<td>' . htmlspecialchars((string) ($stu['last_in'] ?? '')) . '</td>';
            echo '<td>' . htmlspecialchars((string) ($stu['last_out'] ?? '')) . '</td>';
            echo '<td style="text-align:center;">' . (int) ($stu['punch_days'] ?? 0) . '</td>';
            echo '</tr>';
        }
    }
    echo '</table>';
    echo '<br><table border="1">';
    echo '<tr><td colspan="' . $colspanExcel . '" style="font-size:18px;font-weight:bold;text-align:center;">Attendance Record</td></tr>';
    echo '<tr></tr>';
    echo '<tr style="background:#93c5fd;font-weight:bold;text-align:center;">';
    echo '<td rowspan="2">Sl.</td><td rowspan="2">Centre</td><td rowspan="2">Batch</td><td rowspan="2">Student ID</td><td rowspan="2">Name</td><td rowspan="2">Course / session</td><td rowspan="2">Device ID</td>';
    echo '<td rowspan="2">Present</td><td rowspan="2">Partial</td><td rowspan="2">Classes held</td><td rowspan="2">Attendance %</td>';
    foreach ($displayDayNumbers as $d) {
        echo '<td colspan="2">' . $d . '</td>';
    }
    echo '</tr><tr style="background:#93c5fd;font-weight:bold;text-align:center;">';
    foreach ($displayDayNumbers as $d) {
        echo '<td>IN</td><td>OUT</td>';
    }
    echo '</tr>';
    if ($report['rows'] === []) {
        echo '<tr><td colspan="' . $colspanExcel . '" style="text-align:center;">No fingerprint attendance in this month.</td></tr>';
    } else {
        $slNo = 0;
        foreach ($report['rows'] as $row) {
            $slNo++;
            echo '<tr>';
            echo '<td style="text-align:center;">' . $slNo . '</td>';
            echo '<td>' . htmlspecialchars((string) ($row['centre'] ?? '—')) . '</td>';
            echo '<td>' . htmlspecialchars((string) ($row['batch'] ?? '—')) . '</td>';
            echo '<td>' . htmlspecialchars((string) $row['student_id']) . '</td>';
            echo '<td>' . htmlspecialchars((string) $row['name']) . '</td>';
            echo '<td>' . htmlspecialchars((string) $row['department']) . '</td>';
            echo '<td>' . htmlspecialchars((string) $row['device_id']) . '</td>';
            echo '<td style="text-align:center;">' . (int) ($row['present_days'] ?? 0) . '</td>';
            echo '<td style="text-align:center;">' . (int) ($row['partial_days'] ?? 0) . '</td>';
            echo '<td style="text-align:center;">' . ($classes_held > 0 ? (int) $classes_held : '—') . '</td>';
            echo '<td style="text-align:center;">' . ($classes_held > 0 ? htmlspecialchars((string) ($row['attendance_percentage'] ?? 0)) : '—') . '</td>';
            foreach ($displayDayNumbers as $d) {
                $io = $dayInOutTimes($row['days'][$d] ?? []);
                echo '<td style="text-align:center;white-space:pre-wrap;">' . $formatTimeList($io['in'], true) . '</td>';
                echo '<td style="text-align:center;white-space:pre-wrap;">' . $formatTimeList($io['out'], true) . '</td>';
            }
            echo '</tr>';
        }
    }
    echo '</table></body></html>';
    exit;
}

$active_theme = loadActiveTheme($conn);
$qs = http_build_query([
    'year' => $year,
    'month' => $month,
    'course_id' => $courseId > 0 ? $courseId : '',
    'centre_id' => $centreId > 0 ? $centreId : '',
    'batch_id' => $batchId > 0 ? $batchId : '',
    'session_id' => $sessionId > 0 ? $sessionId : '',
    'export' => 'excel',
    'day' => $requestedDay > 0 ? $requestedDay : '',
]);
$filterQs = static function (array $extra = []) use ($year, $month, $courseId, $centreId, $batchId, $sessionId, $requestedDay): string {
    $base = [
        'year' => $year,
        'month' => $month,
        'course_id' => $courseId > 0 ? $courseId : 0,
        'centre_id' => $centreId > 0 ? $centreId : 0,
        'batch_id' => $batchId > 0 ? $batchId : 0,
        'session_id' => $sessionId > 0 ? $sessionId : 0,
        'day' => $requestedDay > 0 ? $requestedDay : 0,
    ];
    foreach ($extra as $k => $v) {
        $base[$k] = $v;
    }
    return http_build_query($base);
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Fingerprint Report - NIELIT Bhubaneswar</title>
    <?php adminEmitHeadAssets($active_theme, ['toast' => true]); ?>
    <style>
        .att-meta { font-size: 0.9rem; color: #334155; }
        .att-title { text-align: left; font-size: 1.35rem; font-weight: 700; margin: 0 0 0.75rem; }
        .att-card,
        .att-card .card-body {
            max-width: 100%;
            overflow: hidden;
        }
        .att-wrap {
            overflow-x: auto;
            max-width: 100%;
            width: 100%;
            background: #fff;
            -webkit-overflow-scrolling: touch;
        }
        .att-matrix { border-collapse: collapse; width: max-content; min-width: 100%; font-size: 12px; }
        .att-matrix th, .att-matrix td { border: 1px solid #94a3b8; padding: 4px 6px; vertical-align: middle; }
        .att-matrix thead th { background: #93c5fd; color: #0f172a; text-align: center; font-weight: 700; white-space: nowrap; }
        .att-matrix tbody tr:nth-child(even) { background: #f1f5f9; }
        .att-matrix .col-centre { min-width: 140px; }
        .att-matrix .col-sl { min-width: 42px; max-width: 48px; text-align: center; font-weight: 600; }
        .att-matrix .col-name { min-width: 160px; }
        .att-matrix .col-dept { min-width: 180px; }
        .att-matrix .col-dev { min-width: 120px; }
        .att-matrix .col-day { min-width: 48px; text-align: center; }
        .att-matrix .col-io {
            min-width: 44px;
            text-align: center;
            font-size: 10px;
            line-height: 1.2;
            padding: 3px 4px;
        }
        .att-matrix .col-io.is-in { color: #0f766e; font-weight: 700; }
        .att-matrix .col-io.is-out { color: #b45309; font-weight: 700; }
        .sess-table { width: 100%; border-collapse: collapse; font-size: 13px; margin-bottom: 0.25rem; }
        .sess-table th, .sess-table td { border: 1px solid #94a3b8; padding: 6px 8px; vertical-align: middle; }
        .sess-table thead th { background: #bbf7d0; color: #14532d; text-align: center; font-weight: 700; white-space: nowrap; }
        .sess-table tbody tr.is-selected { background: #dbeafe; }
        .sess-table .sess-view { white-space: nowrap; }
        .sess-table .num { text-align: center; font-weight: 700; }
        .sess-table .sess-in { color: #0f766e; }
        .sess-table .sess-out { color: #b45309; }
        .sess-hint { font-size: 0.82rem; color: #64748b; margin: 0 0 0.75rem; }
        .t-short { display: none; }
        .print-only { display: none; }
        .print-signs { display: none; }
        .print-hint { font-size: 0.82rem; color: #64748b; }
        @page {
            size: A4 landscape;
            margin: 8mm 6mm 10mm 6mm;
        }
        @media print {
            html, body.admin-body {
                background: #fff !important;
                margin: 0 !important;
                padding: 0 !important;
                width: 297mm !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            .no-print,
            .admin-sidebar,
            .sidebar-toggle-btn,
            .sidebar-overlay,
            .toast,
            .navbar { display: none !important; }
            .print-hide { display: none !important; }
            .admin-content {
                margin: 0 !important;
                padding: 0 !important;
                width: 100% !important;
                max-width: none !important;
            }
            .container-fluid { padding: 0 !important; }
            .card, .card-body { border: 0 !important; box-shadow: none !important; padding: 0 !important; }
            .att-wrap { overflow: visible !important; }
            .att-title, .att-meta { display: none !important; }
            .print-only { display: table-row !important; }
            .print-signs { display: flex !important; }
            .t-full { display: none !important; }
            .t-short { display: inline !important; }
            .att-matrix {
                table-layout: fixed !important;
                width: 277mm !important;
                min-width: 0 !important;
                max-width: 277mm !important;
                font-size: 6px;
            }
            .att-matrix th, .att-matrix td {
                padding: 1px 1px;
                border-color: #0f172a;
                word-break: break-word;
                overflow: hidden;
            }
            .att-matrix thead th {
                background: #93c5fd !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
                white-space: normal;
            }
            .att-matrix thead { display: table-header-group; }
            .att-matrix tfoot { display: table-footer-group; }
            .att-matrix tbody tr { page-break-inside: avoid; }
            .att-matrix .col-id { width: 20mm; font-size: 6.5px; }
            .att-matrix .col-name { width: 24mm; min-width: 0; font-size: 6.5px; }
            .att-matrix .col-dept { width: 22mm; min-width: 0; font-size: 6px; }
            .att-matrix .col-dev { width: 18mm; min-width: 0; font-size: 5.5px; }
            .att-matrix .col-day,
            .att-matrix .col-io {
                min-width: 0 !important;
                width: auto;
                font-size: 5px;
                padding: 1px 0;
                line-height: 1.1;
            }
            .print-banner th {
                background: #fff !important;
                border: 0 !important;
                padding: 0 0 4px !important;
                text-align: left;
            }
            .lh-header { display: flex; align-items: center; gap: 8px; }
            .lh-header img { height: 28px; width: auto; }
            .lh-text { flex: 1; text-align: center; }
            .lh-text p { margin: 0; line-height: 1.2; }
            .lh-text .hi { font-size: 10px; font-weight: 700; }
            .lh-text .en { font-size: 9px; font-weight: 700; }
            .lh-text .tag { font-size: 7px; color: #334155; }
            .lh-rule { border: 0; border-top: 1.5px solid #0f172a; margin: 3px 0; }
            .doc-title { font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; margin: 0; text-align: center; }
            .doc-meta { font-size: 7.5px; color: #334155; margin: 2px 0 0; text-align: center; }
            .print-foot td {
                border: 0 !important;
                padding: 4px 2px 0 !important;
                font-size: 7px;
                color: #334155;
                text-align: center;
            }
            .print-signs {
                display: flex !important;
                margin-top: 10px;
                justify-content: space-between;
                gap: 12px;
                font-size: 8px;
                text-align: center;
                page-break-inside: avoid;
            }
            .print-signs > div { flex: 1; }
            .print-signs .line {
                border-bottom: 1px solid #0f172a;
                height: 20px;
                margin: 0 auto 4px;
                width: 80%;
            }
        }
    </style>
</head>
<body class="admin-body <?php echo htmlspecialchars(adminBodySidebarClass($conn)); ?>">
<?php require_once __DIR__ . '/includes/sidebar.php'; ?>
<div class="admin-content">
    <div class="container-fluid py-4">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3 no-print">
            <div>
                <h2 class="mb-0"><i class="fas fa-th"></i> Fingerprint Report</h2>
                <p class="text-muted mb-0">Monthly fingerprint attendance. The report loads when you change a filter. Classes held and Attendance % come from the session on Fingerprint Attendance.</p>
            </div>
            <div class="d-flex gap-2">
                <button type="button" class="btn btn-outline-secondary" onclick="window.print()">
                    <i class="fas fa-print"></i> Print A4 landscape
                </button>
                <a class="btn btn-success" href="attendance_biometric_report.php?<?php echo htmlspecialchars($qs); ?>">
                    <i class="fas fa-file-excel"></i> Download Excel
                </a>
            </div>
        </div>
        <p class="print-hint no-print mb-2">Print uses A4 landscape so all <?php echo (int) count($displayDayNumbers); ?> days fit. In the printer dialog choose <strong>A4</strong> and <strong>Landscape</strong> (not Portrait).</p>

        <div class="card mb-3 no-print">
            <div class="card-body">
                <form method="get" class="row g-3 align-items-end" id="fingerprintReportForm">
                    <div class="col-md-3">
                        <label class="form-label">Centre</label>
                        <select class="form-select" name="centre_id" onchange="this.form.submit()">
                            <option value="0">All centres</option>
                            <?php foreach ($centres as $centre): ?>
                                <option value="<?php echo (int) $centre['id']; ?>" <?php echo (int) $centre['id'] === $centreId ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars((string) $centre['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Section</label>
                        <select class="form-select" name="batch_id" onchange="this.form.submit()">
                            <option value="0">All sections</option>
                            <?php foreach ($batches as $batch): ?>
                                <option value="<?php echo (int) $batch['id']; ?>" <?php echo (int) $batch['id'] === $batchId ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars(attendanceFormatBatchLabel($batch, $courseId <= 0)); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Month</label>
                        <select class="form-select" name="month" onchange="this.form.submit()">
                            <?php foreach ($monthNames as $num => $name): ?>
                                <option value="<?php echo (int) $num; ?>" <?php echo $num === $month ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($name); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Year</label>
                        <select class="form-select" name="year" onchange="this.form.submit()">
                            <?php for ($y = $yearFrom; $y >= 2024; $y--): ?>
                                <option value="<?php echo $y; ?>" <?php echo $y === $year ? 'selected' : ''; ?>><?php echo $y; ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Day (optional)</label>
                        <select class="form-select" name="day" onchange="this.form.submit()">
                            <option value="0" <?php echo $requestedDay <= 0 ? 'selected' : ''; ?>>All days</option>
                            <?php for ($dd = 1; $dd <= $daysInMonth; $dd++): ?>
                                <option value="<?php echo $dd; ?>" <?php echo $dd === $requestedDay ? 'selected' : ''; ?>><?php echo $dd; ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Course</label>
                        <select class="form-select" name="course_id" onchange="this.form.submit()">
                            <option value="0">All courses</option>
                            <?php foreach ($courses as $course): ?>
                                <option value="<?php echo (int) $course['id']; ?>" <?php echo (int) $course['id'] === $courseId ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars(attendanceFormatCourseLabel($course)); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Session</label>
                        <select class="form-select" name="session_id" onchange="this.form.submit()">
                            <option value="0">All sessions</option>
                            <?php foreach ($sessionHeadcounts as $sessOpt): ?>
                                <?php
                                $optId = (int) ($sessOpt['id'] ?? 0);
                                $optName = trim((string) ($sessOpt['session_name'] ?? 'Session'));
                                $optTime = $sessionWindowLabel($sessOpt);
                                $optStatus = trim((string) ($sessOpt['status'] ?? ''));
                                $optLabel = $optName . ($optTime !== '—' ? (' (' . $optTime . ')') : '');
                                if ($optStatus !== '') {
                                    $optLabel .= ' — ' . $optStatus;
                                }
                                ?>
                                <option value="<?php echo $optId; ?>" <?php echo $optId === $sessionId ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($optLabel); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12">
                        <div class="alert alert-light border py-2 mb-0 small">
                            <?php if ($showPct): ?>
                                <strong>Total classes held:</strong> <?php echo (int) $classes_held; ?>
                                (from session)
                                · Attendance % = (Present + Partial) ÷ <?php echo (int) $classes_held; ?>
                            <?php else: ?>
                                <strong>Total classes held</strong> is not set for this month / course / section.
                                Create or edit the session on
                                <a href="<?php echo htmlspecialchars($sessionSetupUrl); ?>">Fingerprint Attendance</a>
                                and enter Total classes held. Attendance % will then calculate automatically.
                            <?php endif; ?>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <div class="card att-card">
            <div class="card-body">
                <div class="att-meta mb-2">
                    Create Time: <?php echo htmlspecialchars((new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('d/m/Y g:i:s A')); ?> IST<br>
                    Centre: <?php echo htmlspecialchars($centreLabel); ?><br>
                    Batch: <?php echo htmlspecialchars($batchLabel); ?><br>
                    <?php if ($showPct): ?>
                        Total classes held: <?php echo (int) $classes_held; ?> (from session)
                        · Attendance % = (Present + Partial) ÷ <?php echo (int) $classes_held; ?><br>
                    <?php else: ?>
                        Total classes held: not set — enter it when you create or edit a session on Fingerprint Attendance.<br>
                    <?php endif; ?>
                    Mode Date: <?php echo htmlspecialchars($report['start']); ?> to <?php echo htmlspecialchars($report['end']); ?>
                </div>
                <h3 class="att-title">Attendance sessions</h3>
                <p class="sess-hint">
                    All <strong>active</strong> and scheduled sessions are listed here (not only those with punches in <?php echo htmlspecialchars($monthLabel); ?>).
                    For sessions with a section, IN / OUT / Unique count only students enrolled in that section.
                    Choose a <strong>Session</strong> above, or click <strong>View students</strong>, to see that session’s student records.
                    <?php if ($sessionId > 0 && $selectedSession): ?>
                        Showing <strong><?php echo htmlspecialchars((string) ($selectedSession['session_name'] ?? 'session')); ?></strong>.
                        The record below is the full section list.
                        <?php echo (int) $batchAttendedCount; ?> of <?php echo (int) $studentRowCount; ?> students have a fingerprint in <?php echo htmlspecialchars($monthLabel); ?>.
                        Students with a blank month punched on another date, or have not punched yet.
                        · <a href="attendance_biometric_report.php?<?php echo htmlspecialchars($filterQs(['session_id' => 0])); ?>">Clear session</a>
                    <?php endif; ?>
                </p>
                <div class="att-wrap mb-3">
                    <table class="sess-table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Session</th>
                                <th>Time</th>
                                <th>Status</th>
                                <th>Course</th>
                                <th>Section</th>
                                <th>Centre</th>
                                <th>Created by</th>
                                <th>Students IN</th>
                                <th>Students OUT</th>
                                <th>Unique students</th>
                                <th>Present</th>
                                <th>Partial</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if ($sessionHeadcounts === []): ?>
                            <tr>
                                <td colspan="14" class="text-center text-muted py-3">
                                    No attendance sessions for the selected filters.
                                    Create or open a session on
                                    <a href="<?php echo htmlspecialchars($sessionSetupUrl); ?>">Fingerprint Attendance</a>.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($sessionHeadcounts as $sess): ?>
                                <?php
                                $sid = (int) ($sess['id'] ?? 0);
                                $viewUrl = 'attendance_biometric_report.php?' . $filterQs(['session_id' => $sid]);
                                $kioskUrl = $sessionSetupUrl . ($sid > 0 ? ('?session_id=' . $sid) : '');
                                $courseBits = trim((string) ($sess['course_code'] ?? ''));
                                $courseName = trim((string) ($sess['course_name'] ?? ''));
                                $courseCell = $courseBits !== '' && $courseName !== ''
                                    ? ($courseBits . ' — ' . $courseName)
                                    : ($courseName !== '' ? $courseName : ($courseBits !== '' ? $courseBits : '—'));
                                $sessDate = (string) ($sess['date'] ?? '');
                                $sessDateLabel = $sessDate !== '' ? date('d/m/Y', strtotime($sessDate)) : '—';
                                $batchCell = trim((string) ($sess['batch_name'] ?? ''));
                                $centreCell = trim((string) ($sess['centre_name'] ?? ''));
                                $createdBy = trim((string) ($sess['coordinator_name'] ?? ''));
                                $sessStatus = trim((string) ($sess['status'] ?? ''));
                                ?>
                                <tr class="<?php echo $sid === $sessionId ? 'is-selected' : ''; ?>">
                                    <td><?php echo htmlspecialchars($sessDateLabel); ?></td>
                                    <td>
                                        <?php if ($sid > 0): ?>
                                            <a href="<?php echo htmlspecialchars($viewUrl); ?>"><?php echo htmlspecialchars((string) ($sess['session_name'] ?? 'Session')); ?></a>
                                        <?php else: ?>
                                            <?php echo htmlspecialchars((string) ($sess['session_name'] ?? 'Session')); ?>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-nowrap"><?php echo htmlspecialchars($sessionWindowLabel($sess)); ?></td>
                                    <td><?php echo htmlspecialchars($sessStatus !== '' ? $sessStatus : '—'); ?></td>
                                    <td><?php echo htmlspecialchars($courseCell); ?></td>
                                    <td><?php echo htmlspecialchars($batchCell !== '' ? $batchCell : '—'); ?></td>
                                    <td><?php echo htmlspecialchars($centreCell !== '' ? $centreCell : '—'); ?></td>
                                    <td><?php echo htmlspecialchars($createdBy !== '' ? $createdBy : '—'); ?></td>
                                    <td class="num sess-in"><?php echo (int) ($sess['students_in'] ?? 0); ?></td>
                                    <td class="num sess-out"><?php echo (int) ($sess['students_out'] ?? 0); ?></td>
                                    <td class="num"><?php echo (int) ($sess['students_attended'] ?? 0); ?></td>
                                    <td class="num"><?php echo (int) ($sess['present_count'] ?? 0); ?></td>
                                    <td class="num"><?php echo (int) ($sess['partial_count'] ?? 0); ?></td>
                                    <td class="sess-view">
                                        <?php if ($sid > 0): ?>
                                            <a href="<?php echo htmlspecialchars($viewUrl); ?>">View students</a>
                                            <span class="text-muted">·</span>
                                            <a href="<?php echo htmlspecialchars($kioskUrl); ?>">Kiosk</a>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($sessionId > 0): ?>
                    <h3 class="att-title">Students in this session</h3>
                    <p class="sess-hint">Everyone who punched this session, including dates outside <?php echo htmlspecialchars($monthLabel); ?>. The grid below is the full section list for <?php echo htmlspecialchars($monthLabel); ?>.</p>
                    <div class="att-wrap mb-3">
                        <table class="sess-table">
                            <thead>
                                <tr>
                                    <th>Student ID</th>
                                    <th>Name</th>
                                    <th>First IN</th>
                                    <th>Last IN</th>
                                    <th>Last OUT</th>
                                    <th>Days punched</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php if ($sessionStudents === []): ?>
                                <tr>
                                    <td colspan="6" class="text-center text-muted py-3">No fingerprint punches on this session yet.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($sessionStudents as $stu): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars((string) ($stu['student_id'] ?? '')); ?></td>
                                        <td><?php echo htmlspecialchars((string) ($stu['student_name'] ?? '')); ?></td>
                                        <td><?php echo htmlspecialchars(function_exists('attendanceFormatClock12') ? attendanceFormatClock12($stu['first_in'] ?? '', false, false) : (string) ($stu['first_in'] ?? '')); ?></td>
                                        <td><?php echo htmlspecialchars(function_exists('attendanceFormatClock12') ? attendanceFormatClock12($stu['last_in'] ?? '', false, false) : (string) ($stu['last_in'] ?? '')); ?></td>
                                        <td><?php echo htmlspecialchars(function_exists('attendanceFormatClock12') ? attendanceFormatClock12($stu['last_out'] ?? '', false, false) : (string) ($stu['last_out'] ?? '')); ?></td>
                                        <td class="num"><?php echo (int) ($stu['punch_days'] ?? 0); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
                <h3 class="att-title">Attendance Record <span class="text-muted fw-normal fs-6">(<?php echo (int) $studentRowCount; ?> students<?php if ($batchId > 0 || $sessionId > 0): ?>, <?php echo (int) $batchAttendedCount; ?> attended in <?php echo htmlspecialchars($monthLabel); ?><?php endif; ?>)</span></h3>
                <div class="att-wrap">
                    <table class="att-matrix">
                        <thead>
                            <tr class="print-only print-banner">
                                <th colspan="<?php echo (int) $colspanPrint; ?>">
                                    <div class="lh-header">
                                        <img src="<?php echo htmlspecialchars($logoUrl); ?>" alt="NIELIT">
                                        <div class="lh-text">
                                            <p class="hi"><?php echo htmlspecialchars(INSTITUTE_NAME_HI_FORMAL, ENT_QUOTES, 'UTF-8'); ?></p>
                                            <p class="en">National Institute of Electronics and Information Technology (NIELIT)</p>
                                            <p class="tag">(An Autonomous Scientific Society of <?php echo htmlspecialchars(MINISTRY_NAME_EN, ENT_QUOTES, 'UTF-8'); ?>, Govt. of India)</p>
                                        </div>
                                    </div>
                                    <hr class="lh-rule">
                                    <p class="doc-title">Fingerprint Attendance Record</p>
                                    <p class="doc-meta">
                                        <strong>Month:</strong> <?php echo htmlspecialchars($monthLabel); ?>
                                        &nbsp;|&nbsp; <strong>Centre:</strong> <?php echo htmlspecialchars($centreLabel); ?>
                                        &nbsp;|&nbsp; <strong>Section:</strong> <?php echo htmlspecialchars($batchLabel); ?>
                                        &nbsp;|&nbsp; <strong>Course:</strong> <?php echo htmlspecialchars($courseLabel); ?>
                                        <?php if ($showPct): ?>
                                            &nbsp;|&nbsp; <strong>Classes held:</strong> <?php echo (int) $classes_held; ?>
                                            &nbsp;|&nbsp; <strong>%:</strong> (Present + Partial) ÷ <?php echo (int) $classes_held; ?>
                                        <?php else: ?>
                                            &nbsp;|&nbsp; <strong>Classes held:</strong> not set on session
                                        <?php endif; ?>
                                        &nbsp;|&nbsp; <strong>Period:</strong> <?php echo htmlspecialchars($report['start'] . ' to ' . $report['end']); ?>
                                    </p>
                                </th>
                            </tr>
                            <tr>
                                <th class="col-sl" rowspan="2">Sl.</th>
                                <th class="col-centre print-hide" rowspan="2">Centre</th>
                                <th class="col-centre print-hide" rowspan="2">Batch</th>
                                <th class="col-id" rowspan="2">Student ID</th>
                                <th class="col-name" rowspan="2">Name</th>
                                <th class="col-dept" rowspan="2">Course / session</th>
                                <th class="col-dev" rowspan="2">Device ID</th>
                                <th class="col-pct print-hide" rowspan="2">Present</th>
                                <th class="col-pct print-hide" rowspan="2">Partial</th>
                                <th class="col-pct print-hide" rowspan="2">Held</th>
                                <th class="col-pct print-hide" rowspan="2">Att %</th>
                                <?php foreach ($displayDayNumbers as $d): ?>
                                    <th class="col-day" colspan="2"><?php echo $d; ?></th>
                                <?php endforeach; ?>
                            </tr>
                            <tr>
                                <?php foreach ($displayDayNumbers as $d): ?>
                                    <th class="col-io is-in">IN</th>
                                    <th class="col-io is-out">OUT</th>
                                <?php endforeach; ?>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if ($report['rows'] === []): ?>
                            <tr>
                                <td colspan="<?php echo (int) $colspan; ?>" class="text-center text-muted py-4">
                                    No fingerprint attendance in <?php echo htmlspecialchars($monthLabel); ?>.
                                    Mark students on Fingerprint Attendance first.
                                    <?php
                                    if (is_array($latestPunch) && !empty($latestPunch['year'])) {
                                        $ly = (int) $latestPunch['year'];
                                        $lm = (int) $latestPunch['month'];
                                        $lLabel = ($monthNames[$lm] ?? ('Month ' . $lm)) . ' ' . $ly;
                                        $lQs = http_build_query([
                                            'year' => $ly,
                                            'month' => $lm,
                                            'course_id' => $courseId > 0 ? $courseId : 0,
                                            'centre_id' => $centreId > 0 ? $centreId : 0,
                                            'batch_id' => $batchId > 0 ? $batchId : 0,
                                        ]);
                                        echo ' Latest punch is in <a href="attendance_biometric_report.php?' . htmlspecialchars($lQs) . '">' . htmlspecialchars($lLabel) . '</a>.';
                                        $sy = (int) ($latestPunch['session_year'] ?? 0);
                                        $sm = (int) ($latestPunch['session_month'] ?? 0);
                                        if ($sy > 0 && ($sy !== $ly || $sm !== $lm)) {
                                            $sLabel = ($monthNames[$sm] ?? ('Month ' . $sm)) . ' ' . $sy;
                                            $sQs = http_build_query([
                                                'year' => $sy,
                                                'month' => $sm,
                                                'course_id' => $courseId > 0 ? $courseId : 0,
                                                'centre_id' => $centreId > 0 ? $centreId : 0,
                                                'batch_id' => $batchId > 0 ? $batchId : 0,
                                            ]);
                                            echo ' Session date is <a href="attendance_biometric_report.php?' . htmlspecialchars($sQs) . '">' . htmlspecialchars($sLabel) . '</a>.';
                                        }
                                    }
                                    ?>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php $slNo = 0; foreach ($report['rows'] as $row): $slNo++; ?>
                                <tr>
                                    <td class="col-sl"><?php echo $slNo; ?></td>
                                    <td class="print-hide"><?php echo htmlspecialchars((string) ($row['centre'] ?? '—')); ?></td>
                                    <td class="print-hide"><?php echo htmlspecialchars((string) ($row['batch'] ?? '—')); ?></td>
                                    <td><?php echo htmlspecialchars((string) $row['student_id']); ?></td>
                                    <td><?php echo htmlspecialchars((string) $row['name']); ?></td>
                                    <td><?php echo htmlspecialchars((string) $row['department']); ?></td>
                                    <td class="col-dev"><?php echo htmlspecialchars((string) $row['device_id']); ?></td>
                                    <td class="col-pct print-hide"><?php echo (int) ($row['present_days'] ?? 0); ?></td>
                                    <td class="col-pct print-hide"><?php echo (int) ($row['partial_days'] ?? 0); ?></td>
                                    <td class="col-pct print-hide"><?php echo $classes_held > 0 ? (int) $classes_held : '—'; ?></td>
                                    <td class="col-pct print-hide"><?php echo $classes_held > 0 ? htmlspecialchars((string) ($row['attendance_percentage'] ?? 0)) : '—'; ?></td>
                                    <?php foreach ($displayDayNumbers as $d): ?>
                                        <?php $io = $dayInOutTimes($row['days'][$d] ?? []); ?>
                                        <td class="col-io is-in">
                                            <span class="t-full"><?php echo $formatTimeList($io['in'], true); ?></span>
                                            <span class="t-short"><?php echo $formatTimeListCompact($io['in']); ?></span>
                                        </td>
                                        <td class="col-io is-out">
                                            <span class="t-full"><?php echo $formatTimeList($io['out'], true); ?></span>
                                            <span class="t-short"><?php echo $formatTimeListCompact($io['out']); ?></span>
                                        </td>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                        <tfoot>
                            <tr class="print-only print-foot">
                                <td colspan="<?php echo (int) $colspanPrint; ?>">
                                    NIELIT Bhubaneswar | Fingerprint Attendance Record | Printed: <?php echo htmlspecialchars($printedAt); ?>
                                    | Page generated from the student portal
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <div class="print-signs">
                    <div>
                        <div class="line"></div>
                        <strong>Faculty / Coordinator</strong>
                    </div>
                    <div>
                        <div class="line"></div>
                        <strong>Centre In-charge</strong>
                    </div>
                    <div>
                        <div class="line"></div>
                        <strong>Director / Authorised Signatory</strong>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
