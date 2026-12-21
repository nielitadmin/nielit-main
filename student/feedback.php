<?php
session_start();
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_feedback_helper.php';

if (!isset($_SESSION['student_id'])) {
    header('Location: login.php');
    exit;
}

$student_id = (string) $_SESSION['student_id'];
require_once __DIR__ . '/includes/load_enrollments.php';
$student = $student_profile;
if (!$student) {
    header('Location: login.php');
    exit;
}

ensureStudentFeedbackTable($conn);
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = (string) $_SESSION['csrf_token'];

$targets = studentFeedbackTargets($conn, $student_id);
$wanted = trim((string) ($_POST['for'] ?? $_GET['for'] ?? ''));
$selected = $targets[0] ?? null;
foreach ($targets as $target) {
    $key = (int) $target['course_id'] . ':' . (int) $target['batch_id'];
    if ($wanted !== '' && $wanted === $key) {
        $selected = $target;
        break;
    }
}
$selectedKey = $selected ? ((int) $selected['course_id'] . ':' . (int) $selected['batch_id']) : '';

$error = '';
$questions = studentFeedbackQuestions();
$existing = $selected ? studentFeedbackFind($conn, $student_id, (int) $selected['course_id'], (int) $selected['batch_id']) : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_feedback'])) {
    if (!hash_equals($csrf, (string) ($_POST['csrf_token'] ?? ''))) {
        $error = 'The form expired. Refresh the page and try again.';
    } elseif (!$selected) {
        $error = 'No course is available for feedback.';
    } elseif ($existing) {
        $error = 'Feedback for this batch is already submitted.';
    } else {
        $scores = [];
        foreach ($questions as $num => $label) {
            $score = (int) ($_POST['q' . $num] ?? 0);
            if ($score < 1 || $score > 5) {
                $error = 'Please choose a score from 1 to 5 for every question.';
                break;
            }
            $scores[$num] = $score;
        }
        $mobile = preg_replace('/\D+/', '', (string) ($_POST['mobile'] ?? ''));
        if ($error === '' && strlen($mobile) !== 10) {
            $error = 'Enter the 10-digit mobile number.';
        }
        if ($error === '' && empty($_POST['signed'])) {
            $error = 'Tick the signature confirmation before submitting.';
        }
        if ($error === '') {
            $name = trim((string) ($student['name'] ?? ''));
            $signature = trim((string) ($student['signature'] ?? ''));
            $useful = trim((string) ($_POST['comment_useful'] ?? ''));
            $suggestions = trim((string) ($_POST['comment_suggestions'] ?? ''));
            $other = trim((string) ($_POST['comment_other'] ?? ''));
            $date = date('Y-m-d');
            $recordId = (int) $selected['student_record_id'];
            $courseId = (int) $selected['course_id'];
            $courseName = (string) $selected['course_name'];
            $batchId = (int) $selected['batch_id'];
            $batchLabel = (string) $selected['batch_label'];
            $stmt = $conn->prepare('INSERT INTO student_feedback
                (student_id, student_record_id, student_name, course_id, course_name, batch_id, batch_label,
                 q1, q2, q3, q4, q5, q6, q7, q8, comment_useful, comment_suggestions, comment_other,
                 feedback_date, mobile, signature_path, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())');
            if (!$stmt) {
                $error = 'Could not save the feedback. Try again.';
            } else {
                $stmt->bind_param(
                    'sisisisiiiiiiiissssss',
                    $student_id,
                    $recordId,
                    $name,
                    $courseId,
                    $courseName,
                    $batchId,
                    $batchLabel,
                    $scores[1],
                    $scores[2],
                    $scores[3],
                    $scores[4],
                    $scores[5],
                    $scores[6],
                    $scores[7],
                    $scores[8],
                    $useful,
                    $suggestions,
                    $other,
                    $date,
                    $mobile,
                    $signature
                );
                if ($stmt->execute()) {
                    $stmt->close();
                    header('Location: feedback.php?for=' . urlencode($selectedKey) . '&saved=1');
                    exit;
                }
                $error = 'Feedback for this batch is already submitted.';
                $stmt->close();
            }
        }
    }
    $existing = $selected ? studentFeedbackFind($conn, $student_id, (int) $selected['course_id'], (int) $selected['batch_id']) : null;
}

$page_title = 'Participants Feedback';
include 'includes/header.php';
$signatureUrl = studentFeedbackSignatureUrl((string) ($existing['signature_path'] ?? $student['signature'] ?? ''));
$showDate = $existing ? date('d M Y', strtotime((string) $existing['feedback_date'])) : date('d M Y');
$showMobile = $existing ? (string) $existing['mobile'] : (string) ($student['mobile'] ?? '');
?>
<style>
.feedback-sheet { background: #fff; border: 1px solid #d7deea; border-radius: 12px; padding: 28px 28px 20px; }
.feedback-sheet h2 { text-align: center; font-size: 1.45rem; margin-bottom: 6px; }
.feedback-meta { display: flex; flex-wrap: wrap; gap: 12px 28px; justify-content: space-between; margin: 16px 0 8px; font-weight: 600; }
.feedback-name { margin: 12px 0 16px; }
.feedback-scale { font-size: 0.92rem; color: #475569; margin-bottom: 14px; }
.feedback-q { display: grid; grid-template-columns: 1fr auto; gap: 10px 16px; align-items: center; padding: 10px 0; border-bottom: 1px solid #eef2f7; }
.feedback-q p { margin: 0; }
.score-row { display: flex; gap: 8px; }
.score-row label { width: 36px; height: 36px; border: 1px solid #cbd5e1; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; cursor: pointer; font-weight: 600; margin: 0; }
.score-row input { position: absolute; opacity: 0; pointer-events: none; }
.score-row input:checked + span, .score-row label:has(input:checked) { background: #0d6efd; color: #fff; border-color: #0d6efd; }
.score-view { display: flex; gap: 8px; }
.score-view span { width: 32px; height: 32px; border-radius: 50%; border: 1px solid #cbd5e1; display: inline-flex; align-items: center; justify-content: center; font-weight: 600; }
.score-view span.on { background: #0d6efd; color: #fff; border-color: #0d6efd; }
.feedback-sign { display: flex; justify-content: space-between; gap: 16px; flex-wrap: wrap; margin-top: 18px; }
.feedback-sign img { max-height: 64px; max-width: 180px; }
@media (max-width: 700px) {
    .feedback-q { grid-template-columns: 1fr; }
}
@media print {
    .student-navbar, .top-bar, .student-footer, .no-print { display: none !important; }
    .feedback-sheet { border: 0; }
}
</style>

<div class="container py-4">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3 no-print">
        <div>
            <h2 class="mb-1"><i class="fas fa-comment-dots"></i> Participants Feedback</h2>
            <p class="text-muted mb-0">Rate the course and send your comments. After you submit, you can open the same form again.</p>
        </div>
        <?php if ($existing): ?>
        <button type="button" class="btn btn-outline-primary" onclick="window.print()"><i class="fas fa-print"></i> Print</button>
        <?php endif; ?>
    </div>

    <?php if (!empty($_GET['saved'])): ?>
        <div class="alert alert-success no-print">Feedback submitted. This is the form that was saved.</div>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <div class="alert alert-danger no-print"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <?php if ($targets === []): ?>
        <div class="alert alert-warning">No active course is linked to your account, so the feedback form is not available yet.</div>
    <?php else: ?>
        <?php if (count($targets) > 1): ?>
        <form method="get" class="mb-3 no-print">
            <label class="form-label fw-semibold">Course and batch</label>
            <select name="for" class="form-select" onchange="this.form.submit()">
                <?php foreach ($targets as $target):
                    $key = (int) $target['course_id'] . ':' . (int) $target['batch_id'];
                    $done = studentFeedbackFind($conn, $student_id, (int) $target['course_id'], (int) $target['batch_id']);
                ?>
                <option value="<?php echo htmlspecialchars($key); ?>" <?php echo $key === $selectedKey ? 'selected' : ''; ?>>
                    <?php echo htmlspecialchars($target['course_name'] . ' — ' . $target['batch_label'] . ($done ? ' (submitted)' : '')); ?>
                </option>
                <?php endforeach; ?>
            </select>
        </form>
        <?php endif; ?>

        <div class="feedback-sheet">
            <h2>Participants Feedback</h2>
            <div class="feedback-meta">
                <div>Batch: <?php echo htmlspecialchars((string) ($existing['batch_label'] ?? $selected['batch_label'])); ?></div>
                <div>Course: <?php echo htmlspecialchars((string) ($existing['course_name'] ?? $selected['course_name'])); ?></div>
            </div>
            <div class="feedback-name">
                <strong>Name of the Participant:</strong>
                <?php echo htmlspecialchars((string) ($existing['student_name'] ?? $student['name'] ?? '')); ?>
            </div>
            <p class="feedback-scale">Please circle the most appropriate option on the scale of five. (1 being the lowest and 5 being the highest level)</p>

            <?php if ($existing): ?>
                <?php foreach ($questions as $num => $label): ?>
                <div class="feedback-q">
                    <p><?php echo (int) $num; ?>. <?php echo htmlspecialchars($label); ?></p>
                    <div class="score-view">
                        <?php for ($n = 1; $n <= 5; $n++): ?>
                            <span class="<?php echo ((int) $existing['q' . $num] === $n) ? 'on' : ''; ?>"><?php echo $n; ?></span>
                        <?php endfor; ?>
                    </div>
                </div>
                <?php endforeach; ?>
                <h5 class="mt-4">Comments &amp; Suggestions</h5>
                <p><strong>a. How is this boot camp useful to you professionally?</strong><br><?php echo nl2br(htmlspecialchars((string) ($existing['comment_useful'] ?: '—'))); ?></p>
                <p><strong>b. What are your suggestions to make such boot camps more useful?</strong><br><?php echo nl2br(htmlspecialchars((string) ($existing['comment_suggestions'] ?: '—'))); ?></p>
                <p><strong>c. Anything else you wish to mention:</strong><br><?php echo nl2br(htmlspecialchars((string) ($existing['comment_other'] ?: '—'))); ?></p>
            <?php else: ?>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf); ?>">
                    <input type="hidden" name="for" value="<?php echo htmlspecialchars($selectedKey); ?>">
                    <?php foreach ($questions as $num => $label): ?>
                    <div class="feedback-q">
                        <p><?php echo (int) $num; ?>. <?php echo htmlspecialchars($label); ?></p>
                        <div class="score-row">
                            <?php for ($n = 1; $n <= 5; $n++): ?>
                            <label>
                                <input type="radio" name="q<?php echo (int) $num; ?>" value="<?php echo $n; ?>" required>
                                <span><?php echo $n; ?></span>
                            </label>
                            <?php endfor; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    <h5 class="mt-4">Comments &amp; Suggestions</h5>
                    <label class="form-label">a. How is this boot camp useful to you professionally?</label>
                    <textarea class="form-control mb-3" name="comment_useful" rows="3" maxlength="2000"></textarea>
                    <label class="form-label">b. What are your suggestions to make such boot camps more useful?</label>
                    <textarea class="form-control mb-3" name="comment_suggestions" rows="3" maxlength="2000"></textarea>
                    <label class="form-label">c. Anything else you wish to mention:</label>
                    <textarea class="form-control mb-3" name="comment_other" rows="3" maxlength="2000"></textarea>
                    <div class="mb-3">
                        <label class="form-label">Mobile No.</label>
                        <input class="form-control" name="mobile" inputmode="numeric" maxlength="10" value="<?php echo htmlspecialchars($showMobile); ?>" required>
                    </div>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="signed" value="1" id="signed" required>
                        <label class="form-check-label" for="signed">I confirm this feedback. My signature on file will be attached.</label>
                    </div>
                    <button class="btn btn-primary" type="submit" name="submit_feedback" value="1">Submit feedback</button>
                </form>
            <?php endif; ?>

            <div class="feedback-sign">
                <div><strong>Date:</strong> <?php echo htmlspecialchars($showDate); ?></div>
                <div class="text-end">
                    <div><strong>Signature of the Participant</strong></div>
                    <?php if ($signatureUrl !== ''): ?>
                        <img src="<?php echo htmlspecialchars($signatureUrl); ?>" alt="Signature">
                    <?php else: ?>
                        <div class="text-muted small">Signature not on file</div>
                    <?php endif; ?>
                    <div><strong>Mobile No:</strong> <?php echo htmlspecialchars($showMobile !== '' ? $showMobile : '—'); ?></div>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>
<?php include 'includes/footer.php'; ?>
