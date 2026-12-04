<?php
/**
 * On-site classroom gate — auth + batch check, then enter free live room.
 *
 * Public meet.jit.si cannot be embedded for production (5-minute cut).
 * Default: open the room full-page (free, no time limit for normal use).
 * Self-hosted Jitsi: set ONLINE_CLASS_JITSI_DOMAIN + VIDEO_MODE=embed to keep video inside the site.
 */
session_start();
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/url_helper.php';
require_once __DIR__ . '/../includes/online_class_helper.php';

$token = trim((string) ($_GET['t'] ?? ''));
$isAdmin = isset($_SESSION['admin']);
$isStudent = isset($_SESSION['student_id']);

if (!$isAdmin && !$isStudent) {
    if ($token !== '') {
        $_SESSION['oc_join_redirect_token'] = $token;
    }
    header('Location: login.php');
    exit;
}

ensureOnlineClassesTable($conn);
$class = $token !== '' ? getOnlineClassByJoinToken($conn, $token) : null;

if (!$class) {
    http_response_code(404);
    $errorTitle = 'Class not found';
    $errorMsg = 'This join link does not match any scheduled class. Ask your admin to open Admin → Online Classes and use Copy / Open on the current Site Join Link (old links stop working if the class was deleted or recreated).';
    include __DIR__ . '/includes/join_class_error.php';
    exit;
}

if ($isStudent && !$isAdmin) {
    $studentId = (string) $_SESSION['student_id'];
    $activeRecordId = isset($_SESSION['active_record_id']) ? (int) $_SESSION['active_record_id'] : null;
    if (!onlineClassStudentMayAccess($conn, $class, $studentId, $activeRecordId)) {
        http_response_code(403);
        $errorTitle = 'Access denied';
        $errorMsg = 'This class is for a different batch. Contact your coordinator if you believe this is an error.';
        include __DIR__ . '/includes/join_class_error.php';
        exit;
    }
}

$gate = onlineClassCanJoinNow($class);
$displayName = $isAdmin
    ? (string) ($_SESSION['admin'] ?? 'Admin')
    : (string) ($_SESSION['student_name'] ?? 'Student');
$roleLabel = $isAdmin ? 'Host / Admin' : 'Student';
$roomName = (string) ($class['room_name'] ?? onlineClassRoomName((string) $class['join_token']));
$joinUrl = (string) ($class['join_url'] ?? onlineClassSiteJoinUrl((string) $class['join_token']));
$when = !empty($class['scheduled_at']) ? date('d M Y, h:i A', strtotime($class['scheduled_at'])) : '';
$status = $class['display_status'] ?? onlineClassComputeStatus($class);
$enter = isset($_GET['enter']) && $_GET['enter'] === '1';
$canEnter = !empty($gate['allowed']);
$videoEnabled = onlineClassVideoEnabled();
$videoMode = onlineClassVideoMode();
$jitsiDomain = onlineClassJitsiDomain();
$isFcc = onlineClassIsFccProvider();
$isWebex = onlineClassIsWebexProvider() || strcasecmp((string) ($class['platform'] ?? ''), 'Webex') === 0;
$webexJoin = trim((string) ($class['external_join_url'] ?? ''));
if ($isWebex && $webexJoin !== '') {
    $videoEnabled = true;
}
$isModerator = $isAdmin;
$jitsiUserId = $isAdmin
    ? 'admin:' . (string) ($_SESSION['admin_id'] ?? $_SESSION['admin'] ?? 'host')
    : 'student:' . (string) ($_SESSION['student_id'] ?? 'unknown');
$jwtRequired = onlineClassRequiresJitsiJwt();
$jwtReady = onlineClassJitsiJwtEnabled();
$externalRoomUrl = ($isWebex && $webexJoin !== '')
    ? $webexJoin
    : onlineClassExternalRoomUrl($roomName, $displayName, $isModerator, $jitsiUserId);
$windowedRoomUrl = $externalRoomUrl;
if ($isWebex && $webexJoin !== '') {
    if (!function_exists('webexBrowserJoinUrl')) {
        require_once __DIR__ . '/../includes/webex_helper.php';
    }
    $windowedRoomUrl = webexBrowserJoinUrl($webexJoin);
}
$jitsiEmbedOptions = onlineClassJitsiEmbedOptions($roomName, $displayName, $isModerator, $jitsiUserId);
$leaveUrl = $isAdmin ? app_url('admin/manage_online_classes') : 'online_classes.php';
$jwtBlocked = !$isFcc && !$isWebex && $videoEnabled && $jwtRequired && !$jwtReady;

// Hosts always join full-page: recording & moderator tools do not work inside iframe embed (Jitsi limitation).
// FreeConferenceCall also cannot be iframed (browser: "refused to connect").
if ($enter && $canEnter && $videoEnabled && !$jwtBlocked && $externalRoomUrl !== ''
    && ($isFcc || $isWebex || $isModerator || $videoMode === 'open')) {
    header('Location: ' . $externalRoomUrl);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($class['title'] ?? 'Classroom'); ?> — NIELIT Classroom</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --oc-navy: #0b3a6e;
            --oc-gold: #f0a500;
        }
        * { box-sizing: border-box; }
        html, body { height: 100%; margin: 0; background: #0f172a; color: #e2e8f0; font-family: system-ui, Segoe UI, sans-serif; }
        .oc-top {
            display: flex; align-items: center; justify-content: space-between; gap: 12px;
            padding: 10px 16px; background: var(--oc-navy); border-bottom: 2px solid var(--oc-gold);
            flex-wrap: wrap;
        }
        .oc-top h1 { font-size: 1rem; margin: 0; font-weight: 600; }
        .oc-top .meta { font-size: 0.8rem; opacity: 0.85; }
        .oc-lobby { max-width: 720px; margin: 3rem auto; padding: 0 1rem; }
        .oc-lobby-card {
            background: #1e293b; border: 1px solid #334155; border-radius: 14px; padding: 1.75rem;
        }
        .oc-lobby-card h2 { font-size: 1.35rem; margin-bottom: 0.5rem; color: #fff; }
        .oc-classroom { height: calc(100vh - 54px); }
        #jitsi-container { width: 100%; height: 100%; }
        .btn-enter { background: var(--oc-gold); border: none; color: #111; font-weight: 600; }
        .btn-enter:hover { background: #ffb81c; color: #111; }
        a.back-link { color: #93c5fd; text-decoration: none; }
    </style>
</head>
<body>
    <div class="oc-top">
        <div>
            <h1><i class="fas fa-video me-2"></i><?php echo htmlspecialchars($class['title'] ?? 'Online Class'); ?></h1>
            <div class="meta">
                <?php echo htmlspecialchars($class['batch_name'] ?? ''); ?>
                <?php if ($when): ?> · <?php echo htmlspecialchars($when); ?><?php endif; ?>
                · <?php echo htmlspecialchars(onlineClassStatusLabel($status)); ?>
            </div>
        </div>
        <div class="d-flex gap-2 align-items-center">
            <span class="small"><?php echo htmlspecialchars($displayName); ?> (<?php echo htmlspecialchars($roleLabel); ?>)</span>
            <a class="btn btn-sm btn-outline-light" href="<?php echo htmlspecialchars($leaveUrl); ?>">Leave</a>
        </div>
    </div>

    <?php if (!$enter || !$canEnter): ?>
        <div class="oc-lobby">
            <div class="oc-lobby-card">
                <h2>NIELIT Classroom</h2>
                <p class="mb-3 text-secondary">
                    <?php if ($isWebex): ?>
                        Your secure join link is on this website. When you enter, the live class opens
                        in Cisco Webex. You do not need a separate Webex licence to join.
                    <?php elseif ($isFcc): ?>
                        Your secure join link is on this website. When you enter, the live class opens
                        in FreeConferenceCall.com (computer or phone).
                    <?php else: ?>
                        Your secure join link is on this website. When you enter, the live class opens
                        in a free open-source video room — no 5-minute limit.
                    <?php endif; ?>
                </p>
                <?php if (!empty($class['description'])): ?>
                    <p class="mb-3"><?php echo nl2br(htmlspecialchars($class['description'])); ?></p>
                <?php endif; ?>

                <?php if (!$canEnter): ?>
                    <div class="alert alert-warning mb-3">
                        <i class="fas fa-info-circle"></i>
                        <?php echo htmlspecialchars($gate['reason'] ?? 'Classroom is closed.'); ?>
                    </div>
                    <a class="back-link" href="<?php echo htmlspecialchars($leaveUrl); ?>">← Back to Online Classes</a>
                <?php elseif (!$videoEnabled): ?>
                    <div class="alert alert-warning mb-3">
                        <i class="fas fa-video-slash"></i>
                        Live video is temporarily disabled by the administrator. Check back later or contact your coordinator.
                    </div>
                    <a class="back-link" href="<?php echo htmlspecialchars($leaveUrl); ?>">← Back to Online Classes</a>
                <?php elseif ($jwtBlocked): ?>
                    <div class="alert alert-danger mb-3">
                        <i class="fas fa-lock"></i>
                        This classroom requires secure login (JWT) on the video server, but it is not configured yet.
                        <?php if ($isAdmin): ?>
                            Open <strong>Admin → Online Classes → Video Server Controls</strong>, enable JWT, and save the same
                            <code>JWT_APP_SECRET</code> as on your Jitsi server.
                        <?php else: ?>
                            Please contact your coordinator — the class cannot open until video security is configured.
                        <?php endif; ?>
                    </div>
                    <a class="back-link" href="<?php echo htmlspecialchars($leaveUrl); ?>">← Back to Online Classes</a>
                <?php elseif ($isWebex && $webexJoin === ''): ?>
                    <div class="alert alert-warning mb-3">
                        <i class="fas fa-video-slash"></i>
                        This class does not have a Webex meeting yet.
                        <?php if ($isAdmin): ?>
                            Edit and save it again from Admin → Online Classes after Webex is connected.
                        <?php else: ?>
                            Please contact your coordinator.
                        <?php endif; ?>
                    </div>
                    <a class="back-link" href="<?php echo htmlspecialchars($leaveUrl); ?>">← Back to Online Classes</a>
                <?php else: ?>
                    <?php if ($isWebex && $isAdmin): ?>
                        <div class="alert alert-info mb-3">
                            <i class="fas fa-chalkboard-teacher"></i>
                            Host: sign in to the connected Webex account in this browser, then enter. Students join as guests from the same portal link.
                        </div>
                    <?php endif; ?>
                    <?php if ($isFcc && $isAdmin): ?>
                        <div class="alert alert-info mb-3">
                            <i class="fas fa-chalkboard-teacher"></i>
                            Host: sign in at FreeConferenceCall and start the meeting so students can join.
                            Join URL: <code style="color:#fde68a;word-break:break-all;"><?php echo htmlspecialchars($externalRoomUrl); ?></code>
                        </div>
                    <?php endif; ?>
                    <div class="d-flex flex-wrap gap-2 align-items-center">
                        <a class="btn btn-enter btn-lg" href="?t=<?php echo rawurlencode($token); ?>&enter=1">
                            <i class="fas fa-expand"></i> Full window
                        </a>
                        <button type="button" class="btn btn-outline-light btn-lg" id="enterWindowed">
                            <i class="fas fa-window-restore"></i> Windowed
                        </button>
                        <button type="button" class="btn btn-outline-light btn-sm" id="copyJoinLink">
                            <i class="fas fa-copy"></i> Copy site join link
                        </button>
                    </div>
                    <p class="small text-warning mt-2 mb-0" id="windowedBlocked" style="display:none;">
                        The browser blocked the smaller window. Allow popups for this site, then click Windowed again.
                    </p>
                    <script>
                    document.getElementById('enterWindowed').addEventListener('click', function () {
                        var url = <?php echo json_encode($windowedRoomUrl); ?>;
                        var w = 1024;
                        var h = 640;
                        var left = Math.max(0, Math.round((screen.availWidth - w) / 2));
                        var top = Math.max(0, Math.round((screen.availHeight - h) / 2));
                        var features = 'popup=yes,width=' + w + ',height=' + h + ',left=' + left + ',top=' + top + ',resizable=yes,scrollbars=yes,menubar=no,toolbar=no,location=yes,status=no';
                        var popup = window.open('about:blank', 'nielitClassWindow' + Date.now(), features);
                        var blocked = document.getElementById('windowedBlocked');
                        if (!popup) {
                            if (blocked) blocked.style.display = 'block';
                            return;
                        }
                        try {
                            popup.resizeTo(w, h);
                            popup.moveTo(left, top);
                        } catch (e) {}
                        popup.location.href = url;
                        if (blocked) blocked.style.display = 'none';
                        popup.focus();
                    });
                    document.getElementById('copyJoinLink').addEventListener('click', function () {
                        navigator.clipboard.writeText(<?php echo json_encode($joinUrl); ?>).then(function () {
                            alert('Join link copied');
                        });
                    });
                    </script>
                    <p class="small text-secondary mt-3 mb-0">
                        Site join link: <code style="color:#fde68a;word-break:break-all;"><?php echo htmlspecialchars($joinUrl); ?></code>
                    </p>
                <?php endif; ?>
            </div>
        </div>
    <?php elseif ($videoEnabled && !$jwtBlocked && $videoMode === 'embed' && !$isFcc && !$isWebex): ?>
        <div class="oc-classroom">
            <div id="jitsi-container"></div>
        </div>
        <script src="https://<?php echo htmlspecialchars($jitsiDomain); ?>/external_api.js"></script>
        <script>
        (function () {
            var domain = <?php echo json_encode($jitsiDomain); ?>;
            var options = <?php echo json_encode($jitsiEmbedOptions, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>;
            options.parentNode = document.querySelector('#jitsi-container');
            var api = new JitsiMeetExternalAPI(domain, options);
            api.addListener('readyToClose', function () {
                window.location.href = <?php echo json_encode($leaveUrl); ?>;
            });
        })();
        </script>
    <?php endif; ?>
</body>
</html>
