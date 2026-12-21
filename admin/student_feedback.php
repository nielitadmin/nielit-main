<?php
session_start();
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/sidebar_theme_helper.php';
require_once __DIR__ . '/../includes/admin_assets.php';
require_once __DIR__ . '/../includes/url_helper.php';
require_once __DIR__ . '/../includes/theme_loader.php';
require_once __DIR__ . '/../includes/student_feedback_helper.php';
require_once __DIR__ . '/../includes/institute_branding.php';

if (!isset($_SESSION['admin'])) {
    header('Location: login.php');
    exit();
}

require_once __DIR__ . '/../includes/teaching_access.php';
admin_redirect_faculty_from_restricted_page();

$active_theme = loadActiveTheme($conn);
$admin_role = (string) ($_SESSION['admin_role'] ?? '');
$is_front_office = ($admin_role === 'front_office_desk');
$is_course_coordinator = ($admin_role === 'course_coordinator');

if ($is_front_office) {
    $_SESSION['message'] = 'Access denied.';
    $_SESSION['message_type'] = 'danger';
    header('Location: ' . relative_url('students.php'));
    exit();
}

ensureStudentFeedbackTable($conn);

$admin_course_ids = [];
if ($is_course_coordinator) {
    $admin_id = (int) ($_SESSION['admin_id'] ?? 0);
    if ($admin_id > 0) {
        $tmp = $conn->prepare('SELECT course_id FROM admin_course_assignments WHERE admin_id = ? AND is_active = 1');
        if ($tmp) {
            $tmp->bind_param('i', $admin_id);
            $tmp->execute();
            $res = $tmp->get_result();
            while ($row = $res->fetch_assoc()) {
                $admin_course_ids[] = (int) $row['course_id'];
            }
            $tmp->close();
        }
    }
}

$viewId = (int) ($_GET['id'] ?? 0);
$view = $viewId > 0 ? studentFeedbackById($conn, $viewId) : null;
if ($view && $is_course_coordinator && !in_array((int) $view['course_id'], $admin_course_ids, true)) {
    $view = null;
}

$filterCourse = (int) ($_GET['course_id'] ?? 0);
$where = '1=1';
if ($is_course_coordinator) {
    $where = $admin_course_ids === [] ? '1=0' : ('course_id IN (' . implode(',', array_map('intval', $admin_course_ids)) . ')');
}
if ($filterCourse > 0) {
    if (!$is_course_coordinator || in_array($filterCourse, $admin_course_ids, true)) {
        $where .= ' AND course_id = ' . $filterCourse;
    }
}

$rows = [];
$list = $conn->query('SELECT id, student_id, student_name, course_name, batch_label, q8, feedback_date, mobile, created_at
    FROM student_feedback WHERE ' . $where . ' ORDER BY created_at DESC LIMIT 500');
if ($list) {
    while ($row = $list->fetch_assoc()) {
        $rows[] = $row;
    }
}

$courses = [];
$courseRes = $conn->query('SELECT DISTINCT course_id, course_name FROM student_feedback WHERE ' . ($is_course_coordinator && $admin_course_ids !== [] ? 'course_id IN (' . implode(',', array_map('intval', $admin_course_ids)) . ')' : ($is_course_coordinator ? '1=0' : '1=1')) . ' ORDER BY course_name');
if ($courseRes) {
    while ($c = $courseRes->fetch_assoc()) {
        $courses[] = $c;
    }
}

$questions = studentFeedbackQuestions();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Participant Feedback</title>
    <?php adminEmitHeadAssets($active_theme); ?>
    <style>
        .feedback-sheet { background: #fff; border: 1px solid #d7deea; border-radius: 12px; padding: 24px; }
        .feedback-sheet h2 { text-align: center; }
        .feedback-meta { display: flex; justify-content: space-between; gap: 12px; flex-wrap: wrap; font-weight: 600; margin: 12px 0; }
        .feedback-q { display: flex; justify-content: space-between; gap: 12px; padding: 8px 0; border-bottom: 1px solid #eef2f7; }
        .score-view { display: flex; gap: 6px; }
        .score-view span { width: 30px; height: 30px; border-radius: 50%; border: 1px solid #cbd5e1; display: inline-flex; align-items: center; justify-content: center; font-weight: 600; }
        .score-view span.on { background: #0d6efd; color: #fff; border-color: #0d6efd; }
        .feedback-sign { display: flex; justify-content: space-between; gap: 16px; margin-top: 16px; }
        .feedback-sign img { max-height: 64px; max-width: 180px; }
        .print-letterhead { display: flex; align-items: center; justify-content: space-between; gap: 12px; border-bottom: 2px solid #0d3b66; padding-bottom: 10px; margin-bottom: 14px; }
        .print-letterhead img { height: 58px; width: auto; }
        .print-letterhead .org { text-align: center; flex: 1; }
        .print-letterhead .org .hi { font-weight: 700; font-size: 0.95rem; }
        .print-letterhead .org .en { font-weight: 700; font-size: 0.9rem; }
        .print-letterhead .org .sub { font-size: 0.75rem; color: #475569; }
        .print-foot { margin-top: 16px; padding-top: 8px; border-top: 1px solid #cbd5e1; text-align: center; font-size: 0.78rem; color: #334155; }
        @media print {
            .admin-sidebar, .admin-topbar, .no-print { display: none !important; }
            .admin-content { margin: 0 !important; }
            .feedback-sheet { border: 0; }
            * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        }
    </style>
</head>
<body class="admin-body <?php echo htmlspecialchars(adminBodySidebarClass($conn)); ?>">
<div class="admin-wrapper">
    <?php include __DIR__ . '/includes/sidebar.php'; ?>
    <main class="admin-content">
        <div class="admin-topbar">
            <div class="topbar-left">
                <h4><i class="fas fa-comment-dots"></i> Participant Feedback</h4>
                <small>Forms submitted by students from the student portal.</small>
            </div>
            <?php if ($view): ?>
            <div class="topbar-right no-print">
                <a class="btn btn-outline-secondary btn-sm" href="<?php echo htmlspecialchars(relative_url('student_feedback.php')); ?>">Back to list</a>
                <button class="btn btn-primary btn-sm" type="button" onclick="window.print()">Print</button>
            </div>
            <?php endif; ?>
        </div>
        <div class="admin-main">
            <?php if ($view):
                $signatureUrl = studentFeedbackSignatureUrl((string) ($view['signature_path'] ?? ''), '../');
            ?>
            <div class="feedback-sheet">
                <div class="print-letterhead">
                    <img src="../assets/images/bhubaneswar_logo.png" alt="NIELIT">
                    <div class="org">
                        <div class="hi"><?php echo htmlspecialchars(defined('INSTITUTE_NAME_HI') ? INSTITUTE_NAME_HI : 'राष्ट्रीय इलेक्ट्रॉनिकी एवं सूचना प्रौद्योगिकी संस्थान, भुवनेश्वर'); ?></div>
                        <div class="en"><?php echo htmlspecialchars(defined('INSTITUTE_NAME_EN') ? INSTITUTE_NAME_EN : 'NIELIT Bhubaneswar'); ?></div>
                        <div class="sub">Ministry of Electronics &amp; Information Technology, Government of India</div>
                    </div>
                    <img src="../assets/images/National-Emblem.png" alt="Government of India">
                </div>
                <h2>Participants Feedback</h2>
                <div class="feedback-meta">
                    <div>Batch: <?php echo htmlspecialchars((string) $view['batch_label']); ?></div>
                    <div>Course: <?php echo htmlspecialchars((string) $view['course_name']); ?></div>
                </div>
                <p><strong>Name of the Participant:</strong> <?php echo htmlspecialchars((string) $view['student_name']); ?>
                    <span class="text-muted">(<?php echo htmlspecialchars((string) $view['student_id']); ?>)</span></p>
                <p class="text-muted">Please circle the most appropriate option on the scale of five. (1 being the lowest and 5 being the highest level)</p>
                <?php foreach ($questions as $num => $label): ?>
                <div class="feedback-q">
                    <div><?php echo (int) $num; ?>. <?php echo htmlspecialchars($label); ?></div>
                    <div class="score-view">
                        <?php for ($n = 1; $n <= 5; $n++): ?>
                            <span class="<?php echo ((int) $view['q' . $num] === $n) ? 'on' : ''; ?>"><?php echo $n; ?></span>
                        <?php endfor; ?>
                    </div>
                </div>
                <?php endforeach; ?>
                <h5 class="mt-4">Comments &amp; Suggestions</h5>
                <p><strong>a. How is this course useful to you professionally?</strong><br><?php echo nl2br(htmlspecialchars((string) ($view['comment_useful'] ?: '—'))); ?></p>
                <p><strong>b. What are your suggestions to make this course more useful?</strong><br><?php echo nl2br(htmlspecialchars((string) ($view['comment_suggestions'] ?: '—'))); ?></p>
                <p><strong>c. Anything else you wish to mention:</strong><br><?php echo nl2br(htmlspecialchars((string) ($view['comment_other'] ?: '—'))); ?></p>
                <div class="feedback-sign">
                    <div><strong>Date:</strong> <?php echo htmlspecialchars(date('d M Y', strtotime((string) $view['feedback_date']))); ?></div>
                    <div class="text-end">
                        <div><strong>Signature of the Participant</strong></div>
                        <?php if ($signatureUrl !== ''): ?>
                            <img src="<?php echo htmlspecialchars($signatureUrl); ?>" alt="Signature">
                        <?php else: ?>
                            <div class="text-muted small">Signature not on file</div>
                        <?php endif; ?>
                        <div><strong>Mobile No:</strong> <?php echo htmlspecialchars((string) $view['mobile']); ?></div>
                    </div>
                </div>
                <div class="print-foot">NIELIT Bhubaneswar · Participants Feedback</div>
            </div>
            <?php else: ?>
            <form method="get" class="row g-2 align-items-end mb-3 no-print">
                <div class="col-md-5">
                    <label class="form-label">Course</label>
                    <select name="course_id" class="form-select">
                        <option value="0">All courses</option>
                        <?php foreach ($courses as $course): ?>
                        <option value="<?php echo (int) $course['course_id']; ?>" <?php echo $filterCourse === (int) $course['course_id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars((string) $course['course_name']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <button class="btn btn-primary" type="submit">Show</button>
                </div>
            </form>
            <div class="table-responsive">
                <table class="table table-striped align-middle">
                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Course</th>
                            <th>Batch</th>
                            <th>Overall</th>
                            <th>Date</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if ($rows === []): ?>
                        <tr><td colspan="6" class="text-muted">No feedback submitted yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($rows as $row): ?>
                        <tr>
                            <td>
                                <?php echo htmlspecialchars((string) $row['student_name']); ?><br>
                                <small class="text-muted"><?php echo htmlspecialchars((string) $row['student_id']); ?></small>
                            </td>
                            <td><?php echo htmlspecialchars((string) $row['course_name']); ?></td>
                            <td><?php echo htmlspecialchars((string) $row['batch_label']); ?></td>
                            <td><?php echo (int) $row['q8']; ?> / 5</td>
                            <td><?php echo htmlspecialchars(date('d M Y', strtotime((string) $row['feedback_date']))); ?></td>
                            <td><a class="btn btn-sm btn-outline-primary" href="?id=<?php echo (int) $row['id']; ?>">View form</a></td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </main>
</div>
</body>
</html>
