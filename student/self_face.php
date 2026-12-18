<?php
/**
 * Student Face ID kiosk. Same approved computers as the fingerprint kiosk.
 * New students verify by email OTP, then the camera stores a face signature.
 * Returning students look at the camera and attendance is marked IN/OUT.
 */
session_start();
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/url_helper.php';
require_once __DIR__ . '/../includes/attendance_in_out_helper.php';
require_once __DIR__ . '/../includes/multi_course_helper.php';
require_once __DIR__ . '/../includes/biometric_attendance_helper.php';
require_once __DIR__ . '/../includes/student_kiosk_helper.php';
require_once __DIR__ . '/../includes/face_biometric_helper.php';

ensureStudentKioskTables($conn);
ensureFaceTemplateTables($conn);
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
        biometricKioskJsonExit(['success' => false, 'message' => 'This device is not authorised for Face ID attendance.']);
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
            if (studentHasFaceTemplate($conn, $sid)) {
                biometricKioskJsonExit([
                    'success' => false,
                    'already_enrolled' => true,
                    'message' => 'Your face is already registered. Use Mark attendance and look at the camera.',
                ]);
            }
            $sent = studentKioskSendOtp($conn, $found['row']);
            if (empty($sent['success'])) {
                biometricKioskJsonExit(['success' => false, 'message' => (string) ($sent['message'] ?? 'Could not send OTP email.')]);
            }
            biometricKioskJsonExit([
                'success' => true,
                'message' => 'OTP sent to ' . ($sent['masked'] ?? 'your registered email') . '. ' . ltrim((string) ($sent['message'] ?? 'Check your inbox.')),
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
                'message' => 'Identity verified. Confirm your details, then look at the camera.',
                'student_id' => $sid,
                'name' => (string) ($details['name'] ?? ''),
                'details' => $details,
                'has_face' => studentHasFaceTemplate($conn, $sid),
            ]);
        }

        if ($action === 'reset') {
            studentKioskClearVerification();
            biometricKioskJsonExit(['success' => true]);
        }

        if ($action === 'identify_and_mark') {
            $live = faceParseDescriptor((string) ($_POST['descriptor'] ?? ''));
            if ($live === null) {
                biometricKioskJsonExit(['success' => false, 'message' => 'Face scan was not clear. Look straight at the camera.']);
            }
            $match = faceMatchEnrolledStudents($conn, $live);
            if (empty($match['ok'])) {
                biometricKioskJsonExit(['success' => false, 'message' => (string) ($match['message'] ?? 'Face not recognised.')]);
            }
            $sid = (string) $match['student_id'];
            $look = studentKioskLookup($conn, $sid);
            if (empty($look['ok']) || empty($look['row'])) {
                biometricKioskJsonExit(['success' => false, 'message' => 'Matched face is not an active student.']);
            }
            $status = strtolower(trim((string) ($look['row']['status'] ?? 'active')));
            if ($status !== '' && !in_array($status, ['active', 'approved'], true)) {
                biometricKioskJsonExit(['success' => false, 'message' => 'This student account is not active.']);
            }
            $result = studentKioskPunchFace($conn, $sid, $look['row']);
            biometricKioskJsonExit(is_array($result) ? $result : ['success' => false, 'message' => 'Could not save attendance.']);
        }

        $verifiedSid = studentKioskVerifiedStudent();
        if ($verifiedSid === '') {
            biometricKioskJsonExit(['success' => false, 'message' => 'Verify your identity with OTP first.']);
        }

        if ($action === 'enroll_save') {
            if (studentHasFaceTemplate($conn, $verifiedSid)) {
                biometricKioskJsonExit(['success' => false, 'message' => 'Your face is already registered. You can mark attendance now.']);
            }
            $first = faceParseDescriptor((string) ($_POST['descriptor_a'] ?? ''));
            $second = faceParseDescriptor((string) ($_POST['descriptor_b'] ?? ''));
            if ($first === null || $second === null) {
                biometricKioskJsonExit(['success' => false, 'message' => 'Capture your face again.']);
            }
            if (faceDescriptorDistance($first, $second) > 0.48) {
                biometricKioskJsonExit(['success' => false, 'message' => 'The two scans did not match. Look straight at the camera and try again.']);
            }
            $saved = saveStudentFaceDescriptor($conn, $verifiedSid, $second, 'self:' . $verifiedSid);
            $look = studentKioskLookup($conn, $verifiedSid);
            $details = ($look['ok'] && !empty($look['row'])) ? studentKioskPublicDetails($conn, $look['row']) : [];
            biometricKioskJsonExit([
                'success' => $saved,
                'name' => (string) ($details['name'] ?? ''),
                'photo' => (string) ($details['photo'] ?? ''),
                'courses' => is_array($details['courses'] ?? null) ? $details['courses'] : [],
                'message' => $saved ? 'Face registered. You can now mark attendance by looking at the camera.' : 'Could not save the face scan. Try again.',
            ]);
        }

        biometricKioskJsonExit(['success' => false, 'message' => 'Unknown action.']);
    } catch (Throwable $e) {
        error_log('student self_face: ' . $e->getMessage());
        biometricKioskJsonExit(['success' => false, 'message' => 'Could not complete that step. Try again.']);
    }
}

$jsBase = defined('APP_URL') ? rtrim((string) APP_URL, '/') : '';
$cssKiosk = '/assets/css/student-kiosk.css?v=' . (@filemtime(__DIR__ . '/../assets/css/student-kiosk.css') ?: time());
$logoUrl = app_url('assets/images/bhubaneswar_logo.png');
$bgSlides = studentKioskBackgroundSlides();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Face ID - NIELIT Bhubaneswar</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="<?php echo htmlspecialchars($jsBase . $cssKiosk); ?>">
    <link rel="icon" href="<?php echo htmlspecialchars(app_url('assets/images/favicon.ico')); ?>" type="image/x-icon">
    <style>
        .face-stage { position: relative; width: min(100%, 420px); margin: 0 auto 12px; }
        .face-stage video { width: 100%; border-radius: 18px; background: #0f172a; transform: scaleX(-1); }
        .face-guide { position: absolute; inset: 12% 22%; border: 3px solid rgba(255,255,255,.85); border-radius: 50%; box-shadow: 0 0 0 999px rgba(15,23,42,.28); pointer-events: none; }
        .face-stage.is-match .face-guide { border-color: #22c55e; }
        .face-result-row { display: flex; align-items: center; gap: 12px; text-align: left; }
        .face-result-row .kiosk-photo-wrap { margin: 0; flex: 0 0 auto; }
        .face-result-row .kiosk-photo-wrap img,
        .face-result-row .kiosk-photo {
            width: 72px;
            height: 88px;
            max-width: 72px;
            object-fit: cover;
            object-position: center top;
            border-radius: 12px;
            border: 2px solid #fff;
            box-shadow: 0 6px 14px rgba(15, 23, 42, 0.16);
            background: #e2e8f0;
        }
        .face-result-row .attend-who { margin-top: 0; }
    </style>
</head>
<body class="kiosk-page">
<div class="kiosk-bg" aria-hidden="true">
    <?php foreach ($bgSlides as $i => $slide): ?>
        <div class="kiosk-slide<?php echo $i === 0 ? ' active' : ''; ?>">
            <img src="<?php echo htmlspecialchars((string) $slide['url']); ?>" alt="">
        </div>
    <?php endforeach; ?>
    <div class="kiosk-vignette"></div>
</div>
<div class="kiosk-shell">
    <header class="kiosk-brand">
        <img src="<?php echo htmlspecialchars($logoUrl); ?>" alt="NIELIT Bhubaneswar">
        <div>
            <h1>NIELIT Bhubaneswar</h1>
            <p>Face ID registration &amp; attendance</p>
        </div>
    </header>
    <?php if (!$ipAllowed): ?>
        <div class="card kiosk-card">
            <div class="card-body text-center p-4">
                <div class="blocked-icon mb-2"><i class="fas fa-ban"></i></div>
                <h4 class="mb-2">This device is not authorised</h4>
                <p class="text-muted mb-2">Face ID is only available from the institute computer that is already allowed for the fingerprint kiosk.</p>
                <p class="small text-muted mb-0">Your IP: <span class="muted-ip"><?php echo htmlspecialchars($clientIp !== '' ? $clientIp : 'unknown'); ?></span></p>
            </div>
        </div>
    <?php else: ?>
        <div class="card kiosk-card">
            <div class="card-body p-4">
                <div id="devBanner" class="bio-banner wait">Starting the camera…</div>
                <div class="face-stage" id="faceStage">
                    <video id="faceVideo" autoplay muted playsinline></video>
                    <div class="face-guide"></div>
                </div>
                <div class="mode-tabs">
                    <button type="button" class="active" id="tabAttend">Mark attendance</button>
                    <button type="button" id="tabNew">New registration</button>
                </div>
                <div class="step active" id="stepAttend">
                    <p class="attend-auto-hint">Attendance is automatic. Stand in the oval and look at the camera. IN or OUT is marked as soon as your face is recognised. The next student can step up after that.</p>
                    <button class="btn btn-outline-secondary w-100" id="btnScan" type="button">Scan now</button>
                    <div id="attendResult" class="attend-result mt-3" hidden>
                        <div class="face-result-row">
                            <div id="attendPhoto" class="kiosk-photo-wrap"></div>
                            <div>
                                <div id="attendWho" class="attend-who"></div>
                                <div id="attendKind" class="small text-muted"></div>
                            </div>
                        </div>
                    </div>
                    <div id="msgAttend" class="small mt-2"></div>
                </div>
                <div class="step" id="step1">
                    <label class="form-label fw-semibold">Student ID, Aadhaar, or mobile</label>
                    <input class="form-control form-control-lg mb-3" id="identifier" autocomplete="off" placeholder="Student ID / Aadhaar / Mobile">
                    <button class="btn btn-otp big-btn w-100" id="btnOtp" type="button"><i class="fas fa-paper-plane"></i> Send OTP to my email</button>
                    <div id="msg1" class="small mt-2"></div>
                </div>
                <div class="step" id="step2">
                    <label class="form-label fw-semibold">Enter the OTP from your email</label>
                    <input class="form-control form-control-lg mb-3" id="otp" inputmode="numeric" maxlength="6" placeholder="______">
                    <button class="btn btn-otp big-btn w-100 mb-2" id="btnVerify" type="button"><i class="fas fa-check"></i> Verify OTP</button>
                    <button class="btn btn-link w-100" id="btnResend" type="button">Start again</button>
                    <div id="msg2" class="small mt-2"></div>
                </div>
                <div class="step" id="step3">
                    <div class="text-center mb-3">
                        <div class="fw-semibold" id="whoName"></div>
                        <div class="small text-muted" id="whoState">Look at the camera. We take two scans.</div>
                    </div>
                    <button class="btn btn-attend big-btn w-100 mb-2" id="btnCapture" type="button"><i class="fas fa-user-check"></i> Capture face (1 of 2)</button>
                    <button class="btn btn-link w-100" id="btnDone" type="button">Start again</button>
                    <div id="msg3" class="small mt-2"></div>
                </div>
            </div>
        </div>
        <p class="kiosk-foot">Approved device · <a href="<?php echo htmlspecialchars(app_url('student/self_fingerprint')); ?>">Fingerprint kiosk</a></p>
    <?php endif; ?>
</div>
<?php if ($ipAllowed): ?>
<script src="https://cdn.jsdelivr.net/npm/face-api.js@0.22.2/dist/face-api.min.js"></script>
<script>
(function () {
    const csrf = <?php echo json_encode($csrf); ?>;
    const video = document.getElementById('faceVideo');
    const stage = document.getElementById('faceStage');
    let modelsReady = false;
    let firstDescriptor = null;
    let busy = false;
    let autoRunning = false;
    let holdUntil = 0;
    let lastSeen = null;
    let seenCount = 0;
    let resultTimer = 0;

    function el(id) { return document.getElementById(id); }
    function banner(cls, html) {
        const node = el('devBanner');
        node.className = 'bio-banner ' + cls;
        node.textContent = html;
    }
    function msg(id, text, ok) {
        const node = el(id);
        node.className = 'small mt-2 ' + (ok ? 'text-success' : 'text-danger');
        node.textContent = text || '';
    }
    function show(id) {
        ['stepAttend', 'step1', 'step2', 'step3'].forEach(function (step) {
            el(step).classList.toggle('active', step === id);
        });
    }
    function post(fields) {
        const body = new URLSearchParams();
        body.set('csrf_token', csrf);
        Object.keys(fields).forEach(function (key) { body.set(key, fields[key]); });
        return fetch(window.location.pathname, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString() })
            .then(function (res) { return res.json(); });
    }
    function loadModels() {
        if (typeof faceapi === 'undefined') {
            banner('bad', 'Face recognition could not load. This computer needs internet once to download the model.');
            return Promise.reject(new Error('faceapi'));
        }
        const weights = 'https://cdn.jsdelivr.net/gh/justadudewhohacks/face-api.js@0.22.2/weights';
        return Promise.all([
            faceapi.nets.tinyFaceDetector.loadFromUri(weights),
            faceapi.nets.faceLandmark68TinyNet.loadFromUri(weights),
            faceapi.nets.faceRecognitionNet.loadFromUri(weights)
        ]).then(function () {
            modelsReady = true;
            banner('ok', 'Camera ready. Attendance marks itself when a registered face is seen.');
        });
    }
    function startCamera() {
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            banner('bad', 'This browser cannot use the camera. Open the page in Chrome.');
            return Promise.reject(new Error('camera'));
        }
        return navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: 640, height: 480 }, audio: false })
            .then(function (stream) {
                video.srcObject = stream;
                return video.play();
            })
            .catch(function () {
                banner('bad', 'Allow the camera for this page, then refresh.');
                throw new Error('denied');
            });
    }
    function captureDescriptor() {
        if (!modelsReady) {
            return Promise.reject(new Error('models'));
        }
        const options = new faceapi.TinyFaceDetectorOptions({ inputSize: 320, scoreThreshold: 0.55 });
        return faceapi.detectSingleFace(video, options).withFaceLandmarks(true).withFaceDescriptor()
            .then(function (found) {
                if (!found || !found.descriptor || found.detection.score < 0.7) {
                    throw new Error('noface');
                }
                const box = found.detection.box;
                if (!box || box.width < 90) {
                    throw new Error('small');
                }
                return Array.from(found.descriptor);
            });
    }

    el('tabAttend').addEventListener('click', function () {
        el('tabAttend').classList.add('active');
        el('tabNew').classList.remove('active');
        show('stepAttend');
    });
    el('tabNew').addEventListener('click', function () {
        el('tabNew').classList.add('active');
        el('tabAttend').classList.remove('active');
        show('step1');
    });
    el('btnOtp').addEventListener('click', function () {
        msg('msg1', 'Sending OTP…', true);
        post({ action: 'request_otp', identifier: el('identifier').value }).then(function (data) {
            msg('msg1', data.message || '', !!data.success);
            if (data.success) { show('step2'); }
        }).catch(function () { msg('msg1', 'Could not send OTP.', false); });
    });
    el('btnVerify').addEventListener('click', function () {
        post({ action: 'verify_otp', otp: el('otp').value }).then(function (data) {
            msg('msg2', data.message || '', !!data.success);
            if (!data.success) { return; }
            el('whoName').textContent = (data.details && data.details.name) ? data.details.name : (data.name || '');
            firstDescriptor = null;
            el('btnCapture').innerHTML = '<i class="fas fa-user-check"></i> Capture face (1 of 2)';
            show('step3');
        }).catch(function () { msg('msg2', 'Could not verify OTP.', false); });
    });
    el('btnResend').addEventListener('click', function () {
        post({ action: 'reset' }).finally(function () { show('step1'); });
    });
    el('btnDone').addEventListener('click', function () {
        post({ action: 'reset' }).finally(function () { show('step1'); });
    });
    el('btnCapture').addEventListener('click', function () {
        if (busy) { return; }
        busy = true;
        msg('msg3', 'Hold still…', true);
        captureDescriptor().then(function (descriptor) {
            if (!firstDescriptor) {
                firstDescriptor = descriptor;
                el('btnCapture').innerHTML = '<i class="fas fa-user-check"></i> Capture face (2 of 2)';
                msg('msg3', 'First scan saved. Look at the camera again.', true);
                return;
            }
            return post({
                action: 'enroll_save',
                descriptor_a: JSON.stringify(firstDescriptor),
                descriptor_b: JSON.stringify(descriptor)
            }).then(function (data) {
                msg('msg3', data.message || '', !!data.success);
                if (data.success) {
                    firstDescriptor = null;
                    el('tabAttend').click();
                } else {
                    firstDescriptor = null;
                    el('btnCapture').innerHTML = '<i class="fas fa-user-check"></i> Capture face (1 of 2)';
                }
            });
        }).catch(function () {
            msg('msg3', 'No clear face. Keep one face inside the oval and try again.', false);
        }).finally(function () { busy = false; });
    });
    function clearAttendanceResult() {
        resultTimer = 0;
        el('attendResult').hidden = true;
        msg('msgAttend', '', true);
        stage.classList.remove('is-match');
        if (modelsReady) {
            banner('ok', 'Camera ready. Attendance marks itself when a registered face is seen.');
        }
    }
    function showAttendance(data) {
        if (resultTimer) {
            clearTimeout(resultTimer);
            resultTimer = 0;
        }
        msg('msgAttend', data.message || (data.success ? 'Attendance marked.' : 'Not recognised.'), !!data.success);
        const box = el('attendResult');
        if (data.success) {
            stage.classList.add('is-match');
            box.hidden = false;
            const studentName = data.name || 'Student';
            const kind = String(data.scan_type || '').toLowerCase() === 'out' ? 'OUT' : 'IN';
            el('attendWho').textContent = studentName + (data.student_id ? ' · ' + data.student_id : '');
            el('attendKind').textContent = kind + ' marked';
            const photo = el('attendPhoto');
            photo.replaceChildren();
            if (data.photo) {
                const img = document.createElement('img');
                img.className = 'kiosk-photo';
                img.alt = '';
                img.src = data.photo;
                photo.appendChild(img);
            }
            holdUntil = Date.now() + 20000;
            banner('ok', kind + ' marked for ' + studentName + '. Next student can step forward.');
            resultTimer = setTimeout(clearAttendanceResult, 3000);
        } else {
            stage.classList.remove('is-match');
            holdUntil = Date.now() + 5000;
        }
    }
    function descriptorDistance(left, right) {
        let sum = 0;
        const count = Math.min(left.length, right.length);
        for (let i = 0; i < count; i++) {
            const delta = left[i] - right[i];
            sum += delta * delta;
        }
        return Math.sqrt(sum);
    }
    function markFromDescriptor(descriptor) {
        return post({ action: 'identify_and_mark', descriptor: JSON.stringify(descriptor) }).then(showAttendance);
    }
    function watchAttendance() {
        if (autoRunning || busy || !modelsReady || !el('stepAttend').classList.contains('active') || Date.now() < holdUntil) {
            return;
        }
        autoRunning = true;
        captureDescriptor().then(function (descriptor) {
            if (!lastSeen || descriptorDistance(descriptor, lastSeen) > 0.42) {
                lastSeen = descriptor;
                seenCount = 1;
                msg('msgAttend', 'Face seen. Hold still…', true);
                return;
            }
            seenCount += 1;
            if (seenCount < 2) {
                return;
            }
            lastSeen = null;
            seenCount = 0;
            msg('msgAttend', 'Marking attendance…', true);
            return markFromDescriptor(descriptor);
        }).catch(function () {
            lastSeen = null;
            seenCount = 0;
        }).finally(function () {
            autoRunning = false;
        });
    }
    el('btnScan').addEventListener('click', function () {
        if (busy || autoRunning) { return; }
        busy = true;
        stage.classList.remove('is-match');
        msg('msgAttend', 'Looking…', true);
        captureDescriptor().then(markFromDescriptor).catch(function () {
            msg('msgAttend', 'No clear face. Stand closer and look at the camera.', false);
        }).finally(function () { busy = false; });
    });
    setInterval(watchAttendance, 800);

    startCamera().then(loadModels).catch(function () {});
})();
</script>
<?php endif; ?>
</body>
</html>
