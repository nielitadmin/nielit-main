<?php
/**
 * Student self-service fingerprint kiosk.
 *
 * Flow:
 *   1) Page only works from a static IP the master admin has allowed
 *      (Admin -> Student Fingerprint Kiosk). Any other IP is blocked.
 *   2) New student (no fingerprint yet): Student ID / Aadhaar / mobile
 *      -> OTP emailed -> confirm record details -> capture thumb twice to enrol.
 *   3) Existing student (already enrolled): last 6 digits of Aadhaar
 *      -> one fingerprint capture -> 1:1 match -> IN/OUT for the active session.
 *
 * Open this page on the kiosk PC where the fingerprint reader + its WebAPI /
 * client service are running.
 */
session_start();
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/url_helper.php';
require_once __DIR__ . '/../includes/otp_logger.php';
require_once __DIR__ . '/../includes/phpmailer_smtp.php';
require_once __DIR__ . '/../includes/attendance_in_out_helper.php';
require_once __DIR__ . '/../includes/multi_course_helper.php';
require_once __DIR__ . '/../includes/biometric_attendance_helper.php';
require_once __DIR__ . '/../includes/mantra_mfs100_helper.php';
require_once __DIR__ . '/../includes/student_kiosk_helper.php';

ensureStudentKioskTables($conn);
ensureFingerprintTemplateTables($conn);
ensureBiometricAttendanceTables($conn);
ensureAttendanceInOutTables($conn);

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = (string) $_SESSION['csrf_token'];

$clientIp = studentKioskClientIp();
$ipAllowed = studentKioskIpAllowed($conn, $clientIp);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    ini_set('display_errors', '0');
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/json; charset=utf-8');

    if (!hash_equals($csrf, (string) ($_POST['csrf_token'] ?? ''))) {
        biometricKioskJsonExit(['success' => false, 'message' => 'Invalid security token. Refresh the page.']);
    }
    if (!$ipAllowed) {
        biometricKioskJsonExit(['success' => false, 'message' => 'This device is not authorised for fingerprint attendance.']);
    }

    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'request_otp') {
            $found = studentKioskLookup($conn, (string) ($_POST['identifier'] ?? ''));
            if (empty($found['ok']) || empty($found['row'])) {
                biometricKioskJsonExit(['success' => false, 'message' => (string) ($found['message'] ?? 'Student not found.')]);
            }
            $status = strtolower(trim((string) ($found['row']['status'] ?? 'active')));
            if ($status !== '' && !in_array($status, ['active', 'approved'], true)) {
                biometricKioskJsonExit(['success' => false, 'message' => 'This student account is not active.']);
            }
            $sid = (string) ($found['row']['student_id'] ?? '');
            if (studentHasFingerprintTemplate($conn, $sid)) {
                biometricKioskJsonExit([
                    'success' => false,
                    'already_enrolled' => true,
                    'message' => 'Your fingerprint is already registered. Use Mark attendance and enter the last 6 digits of your Aadhaar.',
                ]);
            }
            $sent = studentKioskSendOtp($conn, $found['row']);
            if (empty($sent['success'])) {
                biometricKioskJsonExit(['success' => false, 'message' => (string) ($sent['message'] ?? 'Could not send OTP email.')]);
            }
            biometricKioskJsonExit([
                'success' => true,
                'message' => 'OTP sent to ' . ($sent['masked'] ?? 'your registered email') . '. ' . ltrim((string) ($sent['message'] ?? 'Check your inbox and junk/quarantine folders. Contact the office if the email on file is wrong.')),
            ]);
        }

        if ($action === 'verify_otp') {
            $res = studentKioskVerifyOtp((string) ($_POST['otp'] ?? ''));
            if (empty($res['success'])) {
                biometricKioskJsonExit(['success' => false, 'message' => $res['message']]);
            }
            $sid = (string) ($res['student_id'] ?? '');
            $look = studentKioskLookup($conn, $sid);
            $details = ($look['ok'] && !empty($look['row'])) ? studentKioskPublicDetails($conn, $look['row']) : [];
            biometricKioskJsonExit([
                'success' => true,
                'message' => 'Identity verified. Confirm your details, then capture your thumb.',
                'student_id' => $sid,
                'name' => (string) ($details['name'] ?? ''),
                'details' => $details,
                'has_fingerprint' => studentHasFingerprintTemplate($conn, $sid),
            ]);
        }

        // Existing enrolled student: last 6 Aadhaar digits — no OTP.
        if ($action === 'lookup_existing') {
            $found = studentKioskFindEnrolledByAadhaarLast6($conn, (string) ($_POST['aadhaar_last6'] ?? ''));
            if (empty($found['ok'])) {
                biometricKioskJsonExit(['success' => false, 'message' => (string) ($found['message'] ?? 'Not found.')]);
            }
            biometricKioskJsonExit([
                'success' => true,
                'candidates' => $found['candidates'],
            ]);
        }

        if ($action === 'mark_attendance_existing') {
            $last6 = preg_replace('/\D/', '', (string) ($_POST['aadhaar_last6'] ?? ''));
            $sid = trim((string) ($_POST['student_id'] ?? ''));
            $iso = trim((string) ($_POST['iso_template'] ?? ''));
            if (strlen((string) $last6) !== 6 || $sid === '' || strlen($iso) < 40) {
                biometricKioskJsonExit(['success' => false, 'message' => 'Enter the last 6 digits of Aadhaar and capture your thumb again.']);
            }
            if (!studentHasFingerprintTemplate($conn, $sid)) {
                biometricKioskJsonExit(['success' => false, 'message' => 'No registered fingerprint for this student. Use New registration first.']);
            }
            $look = studentKioskLookup($conn, $sid);
            if (empty($look['ok']) || empty($look['row']) || !studentKioskAadhaarLast6Matches((string) ($look['row']['aadhar'] ?? ''), $last6)) {
                biometricKioskJsonExit(['success' => false, 'message' => 'Aadhaar digits do not match this student.']);
            }
            $digits = preg_replace('/\D/', '', (string) ($look['row']['aadhar'] ?? ''));
            $aadhaarLast4 = strlen((string) $digits) >= 4 ? substr((string) $digits, -4) : substr($last6, -4);
            $deviceId = function_exists('biometricSanitizeReaderId')
                ? biometricSanitizeReaderId((string) ($_POST['device_id'] ?? ''))
                : trim((string) ($_POST['device_id'] ?? ''));
            $deviceModel = preg_replace('/[^A-Za-z0-9 _\-\.]/', '', trim((string) ($_POST['device_model'] ?? '')));
            if (strlen($deviceModel) > 80) {
                $deviceModel = substr($deviceModel, 0, 80);
            }
            $result = studentKioskPunchAllActiveSessions(
                $conn,
                $sid,
                $iso,
                $aadhaarLast4,
                (string) ($_POST['client_matched'] ?? '') === '1',
                is_array($look['row'] ?? null) ? $look['row'] : [],
                $deviceId,
                $deviceModel
            );
            biometricKioskJsonExit(is_array($result) ? $result : ['success' => false, 'message' => 'Could not save attendance.']);
        }

        if ($action === 'reset') {
            studentKioskClearVerification();
            biometricKioskJsonExit(['success' => true]);
        }

        // Enrolment actions require OTP-verified identity.
        $verifiedSid = studentKioskVerifiedStudent();
        if ($verifiedSid === '') {
            biometricKioskJsonExit(['success' => false, 'message' => 'Verify your identity with OTP first.']);
        }

        if ($action === 'status') {
            $look = studentKioskLookup($conn, $verifiedSid);
            biometricKioskJsonExit([
                'success' => true,
                'student_id' => $verifiedSid,
                'name' => $look['ok'] ? (string) ($look['row']['name'] ?? '') : '',
                'has_fingerprint' => studentHasFingerprintTemplate($conn, $verifiedSid),
            ]);
        }

        if ($action === 'get_gallery') {
            if (!studentHasFingerprintTemplate($conn, $verifiedSid)) {
                biometricKioskJsonExit(['success' => false, 'message' => 'No fingerprint is registered yet. Register first.']);
            }
            biometricKioskJsonExit(['success' => true, 'iso_template' => loadStudentFingerprintTemplate($conn, $verifiedSid)]);
        }

        if ($action === 'enroll_save') {
            if (studentHasFingerprintTemplate($conn, $verifiedSid)) {
                biometricKioskJsonExit(['success' => false, 'message' => 'Your fingerprint is already registered. You can mark attendance now.']);
            }
            $iso = trim((string) ($_POST['iso_template'] ?? ''));
            $quality = (int) ($_POST['quality'] ?? 0);
            if (strlen($iso) < 40) {
                biometricKioskJsonExit(['success' => false, 'message' => 'Capture the fingerprint again.']);
            }
            $ok = saveStudentFingerprintTemplate($conn, $verifiedSid, $iso, 'self:' . $verifiedSid, 'R1', $quality);
            $look = studentKioskLookup($conn, $verifiedSid);
            $details = ($look['ok'] && !empty($look['row'])) ? studentKioskPublicDetails($conn, $look['row']) : [];
            biometricKioskJsonExit([
                'success' => $ok,
                'saved' => $ok,
                'name' => (string) ($details['name'] ?? ''),
                'photo' => (string) ($details['photo'] ?? ''),
                'courses' => is_array($details['courses'] ?? null) ? $details['courses'] : [],
                'student_id' => $verifiedSid,
                'message' => $ok ? 'Fingerprint registered. You can now mark attendance.' : 'Could not save fingerprint. Try again.',
            ]);
        }

        if ($action === 'mark_attendance') {
            $iso = trim((string) ($_POST['iso_template'] ?? ''));
            if (strlen($iso) < 40) {
                biometricKioskJsonExit(['success' => false, 'message' => 'Capture the fingerprint again.']);
            }
            $aadhaarLast4 = '';
            $look = studentKioskLookup($conn, $verifiedSid);
            if ($look['ok']) {
                $digits = preg_replace('/\D/', '', (string) ($look['row']['aadhar'] ?? ''));
                if (strlen((string) $digits) >= 4) {
                    $aadhaarLast4 = substr((string) $digits, -4);
                }
            }
            $deviceId = function_exists('biometricSanitizeReaderId')
                ? biometricSanitizeReaderId((string) ($_POST['device_id'] ?? ''))
                : trim((string) ($_POST['device_id'] ?? ''));
            $deviceModel = preg_replace('/[^A-Za-z0-9 _\-\.]/', '', trim((string) ($_POST['device_model'] ?? '')));
            if (strlen($deviceModel) > 80) {
                $deviceModel = substr($deviceModel, 0, 80);
            }
            $result = studentKioskPunchAllActiveSessions(
                $conn,
                $verifiedSid,
                $iso,
                $aadhaarLast4,
                (string) ($_POST['client_matched'] ?? '') === '1',
                $look['ok'] ? (array) $look['row'] : [],
                $deviceId,
                $deviceModel
            );
            biometricKioskJsonExit(is_array($result) ? $result : ['success' => false, 'message' => 'Could not save attendance.']);
        }

        biometricKioskJsonExit(['success' => false, 'message' => 'Unknown action.']);
    } catch (Throwable $e) {
        error_log('student self_fingerprint: ' . $e->getMessage());
        biometricKioskJsonExit(['success' => false, 'message' => 'Could not complete that step: ' . $e->getMessage()]);
    }
}

$sgLic = defined('SECUGEN_WEBAPI_LICSTR') ? (string) SECUGEN_WEBAPI_LICSTR : '';
$sgThreshold = defined('SECUGEN_MATCH_THRESHOLD') ? (int) SECUGEN_MATCH_THRESHOLD : 100;
$jsBase = (defined('APP_URL') ? rtrim(APP_URL, '/') : '');
$vsecu = '/assets/js/secugen_webapi.js?v=' . (@filemtime(__DIR__ . '/../assets/js/secugen_webapi.js') ?: time());
$vmantra = '/assets/js/mantra_mfs100.js?v=' . (@filemtime(__DIR__ . '/../assets/js/mantra_mfs100.js') ?: time());
$vrd = '/assets/js/mantra_rd.js?v=' . (@filemtime(__DIR__ . '/../assets/js/mantra_rd.js') ?: time());
$vdev = '/assets/js/biometric_device.js?v=' . (@filemtime(__DIR__ . '/../assets/js/biometric_device.js') ?: time());
$cssKiosk = '/assets/css/student-kiosk.css?v=' . (@filemtime(__DIR__ . '/../assets/css/student-kiosk.css') ?: time());
$logoUrl = app_url('assets/images/bhubaneswar_logo.png');
$bgSlides = studentKioskBackgroundSlides();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Fingerprint Self-Service - NIELIT Bhubaneswar</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Sora:wght@600;700;800&family=DM+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="<?php echo htmlspecialchars($jsBase . $cssKiosk); ?>">
    <link rel="icon" href="<?php echo htmlspecialchars(app_url('assets/images/favicon.ico')); ?>" type="image/x-icon">
    <?php
    require_once __DIR__ . '/../includes/festival_theme_helper.php';
    emitFestivalThemeHead($conn);
    ?>
</head>
<body class="kiosk-page">
<?php echo festivalThemeRibbonHtml($conn); ?>
<div class="kiosk-bg" aria-hidden="true">
    <?php if (!empty($bgSlides)): ?>
        <?php foreach ($bgSlides as $i => $slide): ?>
            <div class="kiosk-slide<?php echo $i === 0 ? ' active' : ''; ?>">
                <img src="<?php echo htmlspecialchars((string) $slide['url']); ?>" alt="<?php echo htmlspecialchars((string) $slide['alt']); ?>" <?php echo $i === 0 ? 'fetchpriority="high"' : 'loading="lazy" decoding="async"'; ?>>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
    <div class="kiosk-vignette"></div>
</div>
<div class="kiosk-shell">
    <header class="kiosk-brand">
        <img src="<?php echo htmlspecialchars($logoUrl); ?>" alt="NIELIT Bhubaneswar">
        <div>
            <h1>NIELIT Bhubaneswar</h1>
            <p>Fingerprint registration &amp; attendance</p>
        </div>
    </header>

    <?php if (!$ipAllowed): ?>
        <div class="card kiosk-card">
            <div class="card-body text-center p-4">
                <div class="blocked-icon mb-2"><i class="fas fa-ban"></i></div>
                <h4 class="mb-2">This device is not authorised</h4>
                <p class="text-muted mb-2">Fingerprint self-service is only available from the institute's approved computer/network.</p>
                <p class="small text-muted mb-0">Your IP: <span class="muted-ip"><?php echo htmlspecialchars($clientIp !== '' ? $clientIp : 'unknown'); ?></span></p>
                <p class="small text-muted">Ask the master admin to allow this IP under <em>Admin → Student Fingerprint Kiosk</em>.</p>
            </div>
        </div>
        <p class="kiosk-foot">This PC · IP <span class="muted-ip"><?php echo htmlspecialchars($clientIp !== '' ? $clientIp : 'unknown'); ?></span></p>
    <?php else: ?>
        <div class="card kiosk-card">
            <div id="fpOverlay" class="fp-overlay" hidden>
                <div class="fp-scanner is-scanning" id="fpScanner">
                    <span class="fp-ring"></span>
                    <span class="fp-ring-2"></span>
                    <div class="fp-core">
                        <i id="fpIcon" class="fas fa-fingerprint"></i>
                        <span class="fp-beam"></span>
                    </div>
                </div>
                <p class="fp-hint" id="fpHint">Place your thumb on the reader</p>
                <div id="fpWho" class="fp-who" hidden>
                    <div id="fpWhoPhoto" class="kiosk-photo-wrap"></div>
                    <div id="fpWhoName" class="fp-who-name"></div>
                    <div id="fpWhoCourses" class="fp-who-courses"></div>
                </div>
                <div id="fpPunches" class="fp-punches" hidden></div>
                <p class="fp-subhint" id="fpSubhint">Keep it still until the scan finishes</p>
                <button type="button" class="btn btn-attend big-btn fp-retry" id="fpRetry" hidden>Try again</button>
            </div>
            <div class="card-body p-4">
                <div id="devBanner" class="bio-banner wait">Checking for a fingerprint reader on this PC…</div>

                <div class="mode-tabs">
                    <button type="button" class="active" id="tabAttend">Mark attendance</button>
                    <button type="button" id="tabNew">New registration</button>
                </div>

                <!-- Existing student: last 6 Aadhaar + fingerprint -->
                <div class="step active" id="stepAttend">
                    <div id="attendResult" class="attend-result" hidden>
                        <div id="attendPhoto" class="kiosk-photo-wrap"></div>
                        <div id="attendWho" class="attend-who"></div>
                    </div>
                    <label class="form-label fw-semibold">Last 6 digits of your Aadhaar</label>
                    <input class="form-control form-control-lg mb-2" id="aadhaarLast6" inputmode="numeric" maxlength="6" autocomplete="off" placeholder="______">
                    <p class="attend-auto-hint">Capture starts automatically after 6 digits. Then place your thumb on the reader.</p>
                    <button class="btn btn-attend big-btn w-100 mb-2" id="btnAttend"><i class="fas fa-fingerprint"></i> Capture fingerprint for IN / OUT</button>
                    <div id="msgAttend" class="small mt-2"></div>
                </div>

                <!-- New student: identify -->
                <div class="step" id="step1">
                    <label class="form-label fw-semibold">Enter your Student ID, Aadhaar, or mobile number</label>
                    <input class="form-control form-control-lg mb-3" id="identifier" autocomplete="off" placeholder="Student ID / Aadhaar / Mobile">
                    <button class="btn btn-otp big-btn w-100" id="btnOtp"><i class="fas fa-paper-plane"></i> Send OTP to my email</button>
                    <div id="msg1" class="small mt-2"></div>
                </div>

                <!-- New student: OTP -->
                <div class="step" id="step2">
                    <label class="form-label fw-semibold">Enter the 6-digit OTP sent to your email</label>
                    <input class="form-control form-control-lg mb-3" id="otp" inputmode="numeric" maxlength="6" placeholder="______">
                    <button class="btn btn-otp big-btn w-100 mb-2" id="btnVerify"><i class="fas fa-check"></i> Verify OTP</button>
                    <button class="btn btn-link w-100" id="btnResend">Resend / change ID</button>
                    <div id="msg2" class="small mt-2"></div>
                </div>

                <!-- New student: confirm details + enrol fingerprint -->
                <div class="step" id="step3">
                    <div class="text-center mb-3">
                        <div id="regPhoto" class="kiosk-photo-wrap">
                            <div class="kiosk-photo-empty"><i class="fas fa-user"></i></div>
                        </div>
                        <div class="fw-semibold mb-2">Confirm your details</div>
                        <dl class="details-card mb-3" id="whoDetails"></dl>
                        <div class="small text-muted" id="whoState">Capture the same thumb twice to register.</div>
                    </div>
                    <button class="btn btn-attend big-btn w-100 mb-2" id="btnCapture"><i class="fas fa-fingerprint"></i> Capture thumb (1 of 2)</button>
                    <button class="btn btn-link w-100" id="btnDone">Start again</button>
                    <div id="msg3" class="small mt-2"></div>
                </div>
            </div>
        </div>
        <p class="kiosk-foot">Approved device · IP <span class="muted-ip"><?php echo htmlspecialchars($clientIp); ?></span></p>
    <?php endif; ?>
</div>

<?php if ($ipAllowed): ?>
<script>
    window.SECUGEN_WEBAPI_LICSTR = <?php echo json_encode($sgLic); ?>;
    window.SECUGEN_MATCH_THRESHOLD = <?php echo (int) $sgThreshold; ?>;
</script>
<script src="<?php echo htmlspecialchars($jsBase . $vsecu); ?>"></script>
<script src="<?php echo htmlspecialchars($jsBase . $vmantra); ?>"></script>
<script src="<?php echo htmlspecialchars($jsBase . $vrd); ?>"></script>
<script src="<?php echo htmlspecialchars($jsBase . $vdev); ?>"></script>
<script>
(function () {
    const csrf = <?php echo json_encode($csrf); ?>;
    let deviceBase = '';
    let firstIso = '';
    let resetTimer = null;
    let attendBusy = false;
    let lastAuto6 = '';
    let autoTimer = null;
    let currentWho = { name: '', photo: '', courses: [] };

    function el(id) { return document.getElementById(id); }
    function banner(cls, html) { const b = el('devBanner'); b.className = 'bio-banner ' + cls; b.innerHTML = html; }
    function show(id) {
        ['stepAttend', 'step1', 'step2', 'step3'].forEach(function (s) {
            el(s).classList.toggle('active', s === id);
        });
    }
    function setTab(mode) {
        if (attendBusy) { return; }
        el('tabAttend').classList.toggle('active', mode === 'attend');
        el('tabNew').classList.toggle('active', mode === 'new');
        if (mode === 'attend') { show('stepAttend'); el('aadhaarLast6').focus(); }
        else { show('step1'); el('identifier').focus(); }
    }
    function msg(id, text, ok) {
        const m = el(id);
        m.className = 'small mt-2 ' + (ok ? 'text-success' : 'text-danger');
        m.textContent = text || '';
    }
    function setBusy(on) {
        attendBusy = on;
        el('tabAttend').disabled = on;
        el('tabNew').disabled = on;
        el('btnAttend').disabled = on;
        el('btnCapture').disabled = on;
        el('aadhaarLast6').readOnly = on;
    }
    function renderCourseLines(lines) {
        const box = el('fpWhoCourses');
        box.textContent = '';
        (Array.isArray(lines) ? lines : []).forEach(function (line) {
            if (!String(line || '').trim()) { return; }
            const p = document.createElement('div');
            p.textContent = line;
            box.appendChild(p);
        });
    }
    function renderPunches(list) {
        const box = el('fpPunches');
        box.textContent = '';
        if (!Array.isArray(list) || !list.length) {
            box.hidden = true;
            return;
        }
        box.hidden = false;
        list.forEach(function (p) {
            const row = document.createElement('div');
            const kind = String(p.scan_type || '').toLowerCase();
            row.className = 'fp-punch' + (p.ok ? (kind === 'out' ? ' is-out' : '') : ' is-fail');
            const k = document.createElement('span');
            k.className = 'fp-punch-kind';
            k.textContent = p.ok ? (kind === 'out' ? 'OUT' : 'IN') : '—';
            const c = document.createElement('span');
            c.className = 'fp-punch-course';
            c.textContent = p.course || p.message || '';
            const t = document.createElement('span');
            t.className = 'fp-punch-time';
            t.textContent = p.ok ? (p.scan_time || '') : (p.message || '');
            row.appendChild(k);
            row.appendChild(c);
            row.appendChild(t);
            box.appendChild(row);
        });
    }
    function fpShow(state, hint, sub, retry, who, punches) {
        const ov = el('fpOverlay');
        ov.hidden = false;
        el('fpScanner').className = 'fp-scanner is-' + state;
        el('fpIcon').className = 'fas ' + (
            state === 'success' ? 'fa-check' :
            state === 'error' ? 'fa-times' :
            'fa-fingerprint'
        );
        el('fpHint').textContent = hint || '';
        el('fpSubhint').textContent = sub || '';
        el('fpRetry').hidden = !retry;
        const ident = who && (String(who.name || '').trim() !== '' || String(who.photo || '').trim() !== '');
        ov.classList.toggle('is-identified', !!(state === 'success' && ident));
        const whoBox = el('fpWho');
        if (state === 'success' && ident) {
            whoBox.hidden = false;
            renderPhoto('fpWhoPhoto', who.photo || '');
            el('fpWhoName').textContent = who.name || '';
            renderCourseLines(who.courses || []);
        } else {
            whoBox.hidden = true;
            el('fpWhoPhoto').textContent = '';
            el('fpWhoName').textContent = '';
            renderCourseLines([]);
        }
        if (state === 'success') {
            renderPunches(punches || []);
        } else {
            renderPunches([]);
        }
    }
    function fpHide() {
        el('fpOverlay').hidden = true;
        el('fpOverlay').classList.remove('is-identified');
        el('fpRetry').hidden = true;
        el('fpWho').hidden = true;
        el('fpWhoPhoto').textContent = '';
        el('fpWhoName').textContent = '';
        renderCourseLines([]);
        renderPunches([]);
    }
    function post(data) {
        const fd = new FormData();
        fd.append('csrf_token', csrf);
        Object.keys(data).forEach(function (k) { if (data[k] != null) fd.append(k, data[k]); });
        return fetch(window.location.pathname, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) {
                return r.text().then(function (text) {
                    try {
                        return JSON.parse(text);
                    } catch (e) {
                        throw new Error(text ? text.replace(/<[^>]+>/g, ' ').trim().slice(0, 180) : ('Server error (' + r.status + ')'));
                    }
                });
            });
    }
    function fillDetails(d) {
        renderPhoto('regPhoto', d && d.photo);
        const box = el('whoDetails');
        box.textContent = '';
        const rows = [
            ['Name', d.name || ''],
            ['Student ID', d.student_id || ''],
            ['Course', Array.isArray(d.courses) && d.courses.length ? d.courses.join('\n') : ''],
            ['Mobile', d.mobile_masked || ''],
            ['Aadhaar', d.aadhaar_masked || ''],
            ['Email', d.email_masked || '']
        ];
        rows.forEach(function (r) {
            if (!String(r[1] || '').trim()) { return; }
            const dt = document.createElement('dt');
            dt.textContent = r[0];
            const dd = document.createElement('dd');
            dd.textContent = r[1];
            if (r[0] === 'Course') { dd.style.whiteSpace = 'pre-line'; }
            box.appendChild(dt);
            box.appendChild(dd);
        });
    }
    function renderPhoto(containerId, url) {
        const box = el(containerId);
        if (!box) { return; }
        box.textContent = '';
        const clean = String(url || '').trim();
        if (!clean) {
            const empty = document.createElement('div');
            empty.className = 'kiosk-photo-empty';
            empty.innerHTML = '<i class="fas fa-user"></i>';
            box.appendChild(empty);
            return;
        }
        const img = document.createElement('img');
        img.className = 'kiosk-photo';
        img.alt = 'Student photo';
        img.src = clean;
        box.appendChild(img);
    }
    function showAttendResult(name, photoUrl) {
        const wrap = el('attendResult');
        wrap.hidden = false;
        renderPhoto('attendPhoto', photoUrl);
        el('attendWho').textContent = name || '';
    }
    function hideAttendResult() {
        const wrap = el('attendResult');
        wrap.hidden = true;
        el('attendPhoto').textContent = '';
        el('attendWho').textContent = '';
    }
    function goAttend() {
        firstIso = '';
        lastAuto6 = '';
        currentWho = { name: '', photo: '', courses: [] };
        setBusy(false);
        fpHide();
        el('identifier').value = '';
        el('otp').value = '';
        el('aadhaarLast6').value = '';
        hideAttendResult();
        msg('msg1', '', true); msg('msg2', '', true); msg('msg3', '', true); msg('msgAttend', '', true);
        setTab('attend');
    }

    if (!window.BiometricDevice) {
        banner('bad', 'Fingerprint script failed to load.');
    } else {
        window.BiometricDevice.discover().then(function (found) {
            if (found && found.base) {
                deviceBase = found.base;
                banner('ok', '<strong>' + found.label + ' is ready.</strong>');
            } else if (found && found.rdOnly) {
                banner('bad', 'Only the Mantra RD Service is running. It cannot do 1:1 matching. Install the MFS110 Client Service, or use the SecuGen reader.');
            } else {
                banner('bad', 'No fingerprint reader detected. Start the reader service on this PC and refresh.');
            }
        }).catch(function () { banner('bad', 'Could not check the reader. Refresh and try again.'); });
    }

    el('tabAttend').addEventListener('click', function () { setTab('attend'); });
    el('tabNew').addEventListener('click', function () { setTab('new'); });

    el('btnOtp').addEventListener('click', function () {
        const id = el('identifier').value.trim();
        if (!id) { msg('msg1', 'Enter your Student ID, Aadhaar, or mobile.', false); return; }
        const b = el('btnOtp'); b.disabled = true;
        msg('msg1', 'Sending OTP…', true);
        post({ action: 'request_otp', identifier: id }).then(function (d) {
            b.disabled = false;
            if (d.already_enrolled) {
                msg('msg1', d.message, false);
                setTab('attend');
                msg('msgAttend', d.message, false);
                return;
            }
            if (d.success) { msg('msg1', '', true); show('step2'); el('otp').focus(); msg('msg2', d.message, true); }
            else { msg('msg1', d.message || 'Could not send OTP.', false); }
        }).catch(function (err) { b.disabled = false; msg('msg1', (err && err.message) ? err.message : 'Network error.', false); });
    });

    el('btnVerify').addEventListener('click', function () {
        const otp = el('otp').value.trim();
        if (otp.length < 4) { msg('msg2', 'Enter the OTP from your email.', false); return; }
        const b = el('btnVerify'); b.disabled = true;
        post({ action: 'verify_otp', otp: otp }).then(function (d) {
            b.disabled = false;
            if (!d.success) { msg('msg2', d.message || 'Verification failed.', false); return; }
            if (d.has_fingerprint) {
                setTab('attend');
                msg('msgAttend', 'Your fingerprint is already registered. Enter the last 6 digits of Aadhaar to mark attendance.', false);
                return;
            }
            fillDetails(d.details || { name: d.name, student_id: d.student_id });
            currentWho = {
                name: (d.details && d.details.name) ? d.details.name : (d.name || ''),
                photo: (d.details && d.details.photo) ? d.details.photo : '',
                courses: (d.details && Array.isArray(d.details.courses)) ? d.details.courses : []
            };
            el('whoState').textContent = 'Capture the same thumb twice to register.';
            el('btnCapture').innerHTML = '<i class="fas fa-fingerprint"></i> Capture thumb (1 of 2)';
            firstIso = '';
            show('step3');
        }).catch(function () { b.disabled = false; msg('msg2', 'Network error.', false); });
    });

    el('btnResend').addEventListener('click', function () {
        show('step1'); msg('msg1', '', true); el('identifier').focus();
    });

    el('btnCapture').addEventListener('click', function () {
        if (!deviceBase) { msg('msg3', 'No reader detected on this PC.', false); return; }
        if (attendBusy) { return; }
        setBusy(true);
        fpShow('scanning', 'Place your thumb on the reader', 'Same thumb, twice — keep it still', false);
        msg('msg3', '', true);
        window.BiometricDevice.capture(deviceBase).then(function (cap) {
            if (!firstIso) {
                firstIso = cap.iso;
                setBusy(false);
                fpShow('success', 'First capture saved', 'Lift the thumb, then capture again', false);
                el('btnCapture').innerHTML = '<i class="fas fa-fingerprint"></i> Capture thumb (2 of 2)';
                msg('msg3', 'First capture saved. Lift the thumb, then capture again.', true);
                setTimeout(fpHide, 900);
                return;
            }
            fpShow('matching', 'Matching the two captures…', '', false);
            return window.BiometricDevice.match(deviceBase, cap.iso, firstIso).then(function (m) {
                if (!m.matched) {
                    firstIso = '';
                    el('btnCapture').innerHTML = '<i class="fas fa-fingerprint"></i> Capture thumb (1 of 2)';
                    throw new Error('The two captures did not match (score ' + m.score + '). Start again with the same thumb.');
                }
                return post({ action: 'enroll_save', iso_template: firstIso, quality: String(cap.quality || 0) }).then(function (d) {
                    firstIso = '';
                    if (d.success) {
                        currentWho = {
                            name: d.name || currentWho.name || '',
                            photo: d.photo || currentWho.photo || '',
                            courses: Array.isArray(d.courses) ? d.courses : (currentWho.courses || [])
                        };
                        fpShow('success', 'Fingerprint registered', 'You can mark attendance with the last 6 digits of Aadhaar', false, currentWho);
                        el('whoState').textContent = 'Registered. Use Mark attendance next time (last 6 digits of Aadhaar).';
                        msg('msg3', d.message, true);
                        setBusy(false);
                        if (resetTimer) clearTimeout(resetTimer);
                        resetTimer = setTimeout(goAttend, 4000);
                    } else {
                        el('btnCapture').innerHTML = '<i class="fas fa-fingerprint"></i> Capture thumb (1 of 2)';
                        throw new Error(d.message || 'Could not register.');
                    }
                });
            });
        }).catch(function (err) {
            setBusy(false);
            fpShow('error', (err && err.message) ? err.message : 'Capture failed.', 'Tap Try again when ready', true);
            msg('msg3', (err && err.message) ? err.message : 'Capture failed.', false);
        });
    });

    function startAttendCapture() {
        if (attendBusy) { return; }
        if (!deviceBase) {
            msg('msgAttend', 'No reader detected on this PC.', false);
            fpShow('error', 'No fingerprint reader detected on this PC.', 'Start the reader service, then try again', true);
            return;
        }
        const last6 = el('aadhaarLast6').value.replace(/\D/g, '');
        if (last6.length !== 6) {
            msg('msgAttend', 'Enter the last 6 digits of your Aadhaar.', false);
            return;
        }
        setBusy(true);
        hideAttendResult();
        msg('msgAttend', '', true);
        fpShow('looking', 'Finding your record…', 'Then place your thumb on the reader', false);
        el('aadhaarLast6').blur();
        post({ action: 'lookup_existing', aadhaar_last6: last6 }).then(function (d) {
            if (!d.success || !d.candidates || !d.candidates.length) {
                throw new Error(d.message || 'No registered fingerprint for this Aadhaar. Use New registration.');
            }
            fpShow('scanning', 'Place your thumb on the reader', 'Keep it still until the scan finishes', false);
            return window.BiometricDevice.capture(deviceBase).then(function (cap) {
                fpShow('matching', 'Matching fingerprint…', '', false);
                var seq = Promise.resolve(null);
                d.candidates.forEach(function (c) {
                    seq = seq.then(function (hit) {
                        if (hit) return hit;
                        return window.BiometricDevice.match(deviceBase, cap.iso, c.iso_template).then(function (m) {
                            return m.matched ? { student: c, cap: cap } : null;
                        });
                    });
                });
                return seq.then(function (hit) {
                    if (!hit) {
                        throw new Error('Fingerprint did not match. Attendance not marked.');
                    }
                    return post({
                        action: 'mark_attendance_existing',
                        aadhaar_last6: last6,
                        student_id: hit.student.student_id,
                        iso_template: hit.cap.iso,
                        client_matched: '1',
                        device_id: hit.cap.device_id || '',
                        device_model: hit.cap.model || ''
                    }).then(function (res) {
                        if (!res.success) {
                            throw new Error(res.message || 'Attendance not marked.');
                        }
                        const who = res.name ? (res.name + ' — ') : '';
                        const detail = res.message || (((res.scan_type === 'out') ? 'OUT' : 'IN') + ' attendance recorded' + (res.scan_time ? (' at ' + res.scan_time) : ''));
                        const ident = {
                            name: res.name || (hit.student && hit.student.name) || '',
                            photo: res.photo || '',
                            courses: Array.isArray(res.courses) ? res.courses : []
                        };
                        const title = res.scan_type === 'mixed' ? 'Attendance recorded'
                            : (res.scan_type === 'out' ? 'OUT recorded' : 'IN recorded');
                        fpShow('success', title, '', false, ident, res.punches || []);
                        showAttendResult(ident.name, ident.photo);
                        msg('msgAttend', who + detail, true);
                        setBusy(false);
                        if (resetTimer) clearTimeout(resetTimer);
                        resetTimer = setTimeout(function () {
                            post({ action: 'reset' }).finally(goAttend);
                        }, Array.isArray(res.punches) && res.punches.length > 1 ? 5500 : 4000);
                    });
                });
            });
        }).catch(function (err) {
            setBusy(false);
            const text = (err && err.message) ? err.message : 'Could not mark attendance.';
            fpShow('error', text, 'Tap Try again, or change the Aadhaar digits', true);
            msg('msgAttend', text, false);
            if (resetTimer) clearTimeout(resetTimer);
            resetTimer = setTimeout(function () {
                if (!el('fpOverlay').hidden && el('fpScanner').classList.contains('is-error')) {
                    fpHide();
                    lastAuto6 = '';
                    el('aadhaarLast6').focus();
                }
            }, 3200);
        });
    }

    el('btnAttend').addEventListener('click', startAttendCapture);
    el('fpRetry').addEventListener('click', function () {
        fpHide();
        if (resetTimer) { clearTimeout(resetTimer); resetTimer = null; }
        if (el('step3').classList.contains('active')) {
            el('btnCapture').click();
            return;
        }
        lastAuto6 = el('aadhaarLast6').value.replace(/\D/g, '');
        startAttendCapture();
    });
    el('aadhaarLast6').addEventListener('input', function () {
        this.value = this.value.replace(/\D/g, '').slice(0, 6);
        const last6 = this.value;
        if (autoTimer) { clearTimeout(autoTimer); autoTimer = null; }
        if (last6.length !== 6) {
            lastAuto6 = '';
            return;
        }
        if (attendBusy || last6 === lastAuto6) { return; }
        lastAuto6 = last6;
        autoTimer = setTimeout(startAttendCapture, 280);
    });

    el('btnDone').addEventListener('click', function () {
        post({ action: 'reset' }).finally(function () {
            firstIso = '';
            goAttend();
            setTab('new');
        });
    });
})();
</script>
<?php endif; ?>
<script>
(function () {
    var slides = document.querySelectorAll('.kiosk-slide');
    if (slides.length < 2) { return; }
    var i = 0;
    setInterval(function () {
        slides[i].classList.remove('active');
        i = (i + 1) % slides.length;
        slides[i].classList.add('active');
    }, 8000);
})();
</script>
</body>
</html>
<?php $conn->close(); ?>
