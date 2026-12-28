<?php
session_start();
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/url_helper.php';
require_once __DIR__ . '/../includes/sidebar_theme_helper.php';
require_once __DIR__ . '/../includes/admin_assets.php';
require_once __DIR__ . '/../includes/theme_loader.php';
require_once __DIR__ . '/../includes/session_manager.php';
require_once __DIR__ . '/../includes/staff_profile_helper.php';

if (!isset($_SESSION['admin'])) {
    header('Location: login.php');
    exit();
}

if (!isset($_SESSION['admin_role']) || !isset($_SESSION['admin_id'])) {
    if (!init_admin_session($_SESSION['admin'])) {
        session_unset();
        session_destroy();
        header('Location: login.php');
        exit();
    }
}

refresh_session_permissions();

$admin_role = $_SESSION['admin_role'] ?? '';
if (!in_array($admin_role, ['master_admin'], true)) {
    header('Location: dashboard.php');
    exit();
}

ensureStaffProfileSchema($conn);
$active_theme = loadActiveTheme($conn);

$facultyId = (int) ($_GET['id'] ?? 0);
if ($facultyId <= 0) {
    header('Location: manage_faculty.php');
    exit();
}

$staff = loadStaffProfileById($conn, $facultyId);
if (!$staff) {
    $_SESSION['error'] = 'Staff member not found.';
    header('Location: manage_faculty.php');
    exit();
}

$fieldGroups = staffProfileFieldGroups($conn);
$completion = staffProfileCompletionPercent($staff);
$shareLink = buildStaffProfileShareLink($conn, $facultyId);
$profileToken = $shareLink['token'];
$profilePublicUrl = $shareLink['url'];
$profileLinkError = $shareLink['success'] ? '' : ($shareLink['message'] ?? 'Could not create profile link.');
$profileExpiresTs = (int) ($shareLink['expires_ts'] ?? 0);
$profileSecondsRemaining = (int) ($shareLink['seconds_remaining'] ?? 0);
$profileIsExpired = !empty($shareLink['is_expired']);
$profileTimerExpiresTs = ($profilePublicUrl !== '' && $profileSecondsRemaining > 0)
    ? time() + $profileSecondsRemaining
    : 0;
$success_message = null;
$error_message = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_profile') {
    $result = saveStaffProfile($conn, $facultyId, $_POST);
    if ($result['success']) {
        $visibility = saveStaffWebsiteVisibility($conn, $facultyId, [
            'show_on_website' => isset($_POST['show_on_website']) ? 1 : 0,
            'show_on_contact' => isset($_POST['show_on_contact']) ? 1 : 0,
            'hide_phone' => isset($_POST['hide_phone']) ? 1 : 0,
            'display_order' => (int) ($_POST['display_order'] ?? 0),
            'public_bio' => trim((string) ($_POST['public_bio'] ?? '')),
        ]);
        if (!$visibility['success']) {
            $error_message = $visibility['message'];
        }
    }
    if ($result['success'] && empty($error_message) && !empty($_FILES['profile_photo']['name'])) {
        $photoResult = uploadStaffProfilePhoto($conn, $facultyId, $_FILES['profile_photo']);
        if (!$photoResult['success']) {
            $error_message = $photoResult['message'];
        } elseif ($photoResult['message'] !== '') {
            $success_message = $result['message'] . ' ' . $photoResult['message'];
        }
    }
    if ($result['success'] && empty($error_message) && !empty($_FILES['signature']['name'])) {
        $signResult = uploadStaffSignature($conn, $facultyId, $_FILES['signature']);
        if (!$signResult['success']) {
            $error_message = $signResult['message'];
        } elseif ($signResult['message'] !== '') {
            $success_message = trim(($success_message ?? $result['message']) . ' ' . $signResult['message']);
        }
    }
    if ($result['success'] && empty($error_message)) {
        if (empty($success_message)) {
            $success_message = $result['message'];
        }
        $staff = loadStaffProfileById($conn, $facultyId);
        $completion = staffProfileCompletionPercent($staff);
    } elseif (!$result['success']) {
        $error_message = $result['message'];
    }
}

function staffFieldValue(array $staff, string $key, string $col): string
{
    if (isset($_POST[$key])) {
        return htmlspecialchars(trim((string) $_POST[$key]), ENT_QUOTES, 'UTF-8');
    }
    $val = $staff[$col] ?? '';
    if (in_array($col, ['date_of_joining', 'date_of_birth', 'issued_on', 'valid_upto'], true) && !empty($val)) {
        return htmlspecialchars(date('Y-m-d', strtotime((string) $val)), ENT_QUOTES, 'UTF-8');
    }
    return htmlspecialchars(trim((string) $val), ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff & Faculty Profile - <?php echo htmlspecialchars($staff['name']); ?></title>
    <?php adminEmitHeadAssets($active_theme, ['toast' => true]); ?>
    <style>
        .profile-hero {
            background: linear-gradient(135deg, #1e3a5f 0%, #2d5a87 100%);
            color: #fff;
            border-radius: 12px;
            padding: 1.5rem 1.75rem;
            margin-bottom: 1.5rem;
        }
        .profile-section {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 1.25rem 1.5rem;
            margin-bottom: 1.25rem;
        }
        .profile-section-title {
            font-size: 1.05rem;
            font-weight: 700;
            color: #1e3a5f;
            margin-bottom: 1rem;
            padding-bottom: 0.5rem;
            border-bottom: 2px solid #e2e8f0;
        }
        .completion-bar {
            height: 8px;
            border-radius: 999px;
            background: rgba(255,255,255,0.25);
            overflow: hidden;
        }
        .completion-bar-fill {
            height: 100%;
            background: #fbbf24;
            border-radius: 999px;
        }
        .form-label { font-weight: 600; color: #334155; }
        .sticky-actions {
            position: sticky;
            bottom: 0;
            background: rgba(255,255,255,0.98);
            border-top: 1px solid #e2e8f0;
            padding: 1rem 4.5rem 1rem 1rem;
            margin-top: 1rem;
            z-index: 20;
            box-shadow: 0 -6px 18px rgba(15, 23, 42, 0.06);
        }
        .sticky-actions .btn {
            min-width: 120px;
        }
        @media (max-width: 991.98px) {
            .sticky-actions {
                padding: 1rem 1rem 5.5rem;
            }
            .sticky-actions .btn {
                min-width: 0;
            }
        }
        html[data-mode="night"] .sticky-actions {
            background: rgba(15, 23, 42, 0.96);
            border-top-color: rgba(148, 163, 184, 0.25);
        }
        html[data-mode="night"] .sticky-actions .text-muted {
            color: #cbd5e1 !important;
        }
        .website-visibility-card {
            border: 1px dashed #93c5fd;
            background: #f8fbff;
        }
        html[data-mode="night"] .website-visibility-card {
            background: rgba(30, 58, 95, 0.35);
            border-color: rgba(147, 197, 253, 0.35);
        }
        .profile-link-timer {
            background: #eff6ff;
            border: 1px solid #93c5fd;
            color: #1e40af;
            border-radius: 8px;
            padding: 0.65rem 0.85rem;
            font-size: 0.9rem;
        }
        .profile-link-timer.is-expired {
            background: #fef2f2;
            border-color: #fca5a5;
            color: #991b1b;
        }
    </style>
</head>
<body class="admin-body <?php echo htmlspecialchars(adminBodySidebarClass($conn)); ?>">
<div class="admin-wrapper">
    <?php include 'includes/sidebar.php'; ?>

    <main class="admin-content">
        <div class="admin-topbar">
            <div class="topbar-left">
                <h4><i class="fas fa-id-card"></i> Staff & Faculty Profile</h4>
                <small>Photo, position, contact details, achievements — and publish to Our Team / Contact</small>
            </div>
            <div class="topbar-right">
                <a href="manage_faculty.php" class="btn btn-outline-secondary btn-sm">
                    <i class="fas fa-arrow-left"></i> Back to Staff List
                </a>
            </div>
        </div>

        <div class="admin-main">
            <div class="content-card mb-3">
                <div class="card-body">
                    <h6 class="mb-2"><i class="fas fa-link text-primary"></i> Share profile link with staff</h6>
                    <p class="text-muted small mb-2">Each link is valid for <strong>1 hour</strong> only. Send it by WhatsApp or email so the staff member can fill their profile without admin login.</p>
                    <div id="profileLinkActiveBlock" class="<?php echo $profilePublicUrl !== '' ? '' : 'd-none'; ?>">
                        <div class="profile-link-timer mb-2" id="adminProfileLinkTimer" data-expires-ts="<?php echo (int) $profileTimerExpiresTs; ?>">
                            <i class="fas fa-clock me-1"></i>
                            Link expires in <strong data-timer-text>--:--</strong>
                        </div>
                        <div class="input-group mb-2" id="profileLinkInputGroup">
                            <input type="text" class="form-control" id="staffProfilePublicUrl" readonly value="<?php echo htmlspecialchars($profilePublicUrl); ?>">
                            <button type="button" class="btn btn-outline-primary" id="copyProfileLinkBtn" onclick="copyStaffProfileLink()"><i class="fas fa-copy"></i> Copy</button>
                        </div>
                    </div>
                    <div class="text-muted small mb-2 <?php echo ($profileIsExpired && $profilePublicUrl === '') ? '' : 'd-none'; ?>" id="profileLinkExpiredHint">
                        <i class="fas fa-hourglass-end text-danger me-1"></i> Link expired — click <strong>Generate link</strong> below for a new 1-hour link.
                    </div>
                    <div class="text-muted small mb-2 <?php echo (!$profileIsExpired && $profilePublicUrl === '' && $profileLinkError !== '') ? '' : 'd-none'; ?>" id="profileLinkStatusHint">
                        <i class="fas fa-info-circle me-1"></i> <span id="profileLinkStatusText"><?php echo htmlspecialchars($profileLinkError); ?></span>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="regenerateProfileLinkBtn" onclick="generateProfileLink()">
                        <i class="fas fa-sync"></i> <span id="regenerateProfileLinkBtnText"><?php echo $profilePublicUrl !== '' ? 'Regenerate link' : 'Generate link'; ?></span>
                    </button>
                </div>
            </div>

            <form method="POST" id="staffProfileForm" enctype="multipart/form-data">
                <input type="hidden" name="action" value="save_profile">

            <div class="profile-hero">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
                    <div class="flex-grow-1">
                        <h3 class="mb-1"><?php echo htmlspecialchars($staff['name']); ?></h3>
                        <div class="opacity-75">
                            <?php echo htmlspecialchars($staff['designation'] ?: 'Staff Member'); ?>
                            <?php if (!empty($staff['department'])): ?>
                                · <?php echo htmlspecialchars($staff['department']); ?>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($staff['staff_category'])): ?>
                            <span class="badge bg-light text-dark mt-2"><?php echo htmlspecialchars($staff['staff_category']); ?></span>
                        <?php endif; ?>
                        <div class="mt-3 d-flex flex-wrap gap-2">
                            <a href="generate_staff_profile_pdf.php?id=<?php echo $facultyId; ?>" target="_blank" class="btn btn-warning btn-sm">
                                <i class="fas fa-file-pdf"></i> Download PDF
                            </a>
                            <a href="staff_id_card.php?id=<?php echo $facultyId; ?>" target="_blank" class="btn btn-light btn-sm">
                                <i class="fas fa-id-card"></i> ID Card
                            </a>
                        </div>
                    </div>
                    <div style="min-width: 260px;">
                        <div class="border border-2 border-light rounded p-2 text-center bg-white bg-opacity-10" style="min-height: 150px;">
                            <?php if (!empty($staff['profile_photo']) && is_file(__DIR__ . '/../' . ltrim($staff['profile_photo'], '/'))): ?>
                                <img src="<?php echo APP_URL . '/' . htmlspecialchars(ltrim($staff['profile_photo'], '/')); ?>" alt="Staff photo" class="img-fluid rounded mb-2" style="max-height: 120px;">
                                <div class="small opacity-75">Photo saved — shows on Our Team, Contact & PDF</div>
                            <?php else: ?>
                                <div class="text-white-50 py-3">
                                    <i class="fas fa-camera fa-2x mb-2"></i><br>
                                    <strong>Upload Photo</strong><br>
                                    <small>Used on Our Team, Contact & PDF</small>
                                </div>
                            <?php endif; ?>
                        </div>
                        <label class="form-label text-white mt-2 mb-1" for="profile_photo"><i class="fas fa-upload"></i> Upload passport photo</label>
                        <input type="file" class="form-control form-control-sm" id="profile_photo" name="profile_photo" accept="image/jpeg,image/png,image/jpg">
                        <div class="small opacity-75 mt-1">JPG/PNG, max 5 MB. Save profile after selecting.</div>
                        <label class="form-label text-white mt-2 mb-1" for="signature"><i class="fas fa-signature"></i> Employee signature</label>
                        <input type="file" class="form-control form-control-sm" id="signature" name="signature" accept="image/jpeg,image/png,image/jpg">
                        <?php if (staffSignatureUrl($staff) !== ''): ?>
                            <div class="small opacity-75 mt-1">Signature saved for the ID card.</div>
                        <?php endif; ?>
                        <div class="d-flex justify-content-between small mt-2 mb-1">
                            <span>Profile completion</span>
                            <strong><?php echo $completion; ?>%</strong>
                        </div>
                        <div class="completion-bar">
                            <div class="completion-bar-fill" style="width: <?php echo $completion; ?>%;"></div>
                        </div>
                    </div>
                </div>
            </div>

                <?php foreach ($fieldGroups as $groupKey => $group): ?>
                <div class="profile-section">
                    <div class="profile-section-title">
                        <i class="fas <?php echo htmlspecialchars($group['icon']); ?> me-2"></i>
                        <?php echo htmlspecialchars($group['title']); ?>
                    </div>
                    <div class="row g-3">
                        <?php foreach ($group['fields'] as $key => $field):
                            $col = $field['col'];
                            $value = staffFieldValue($staff, $key, $col);
                            $required = !empty($field['required']);
                            $colClass = ($field['type'] === 'textarea') ? 'col-12' : 'col-md-6';
                            $isInternDate = in_array($key, ['issued_on', 'valid_upto'], true);
                            $isCurrentIntern = strcasecmp(trim((string) ($staff['designation'] ?? '')), 'Intern') === 0;
                        ?>
                        <div class="<?php echo $colClass; ?>"<?php if ($isInternDate): ?> data-intern-only-date="1"<?php if (!$isCurrentIntern): ?> style="display:none;"<?php endif; ?><?php endif; ?>>
                            <label class="form-label" for="field_<?php echo htmlspecialchars($key); ?>">
                                <?php echo htmlspecialchars($field['label']); ?>
                                <?php if ($required): ?><span class="text-danger">*</span><?php endif; ?>
                            </label>

                            <?php if ($field['type'] === 'select'): ?>
                                <select class="form-select" id="field_<?php echo htmlspecialchars($key); ?>" name="<?php echo htmlspecialchars($key); ?>" <?php echo $required ? 'required' : ''; ?>>
                                    <option value=""><?php echo htmlspecialchars($field['placeholder'] ?? 'Select'); ?></option>
                                    <?php foreach ($field['options'] as $opt): ?>
                                        <option value="<?php echo htmlspecialchars($opt); ?>" <?php echo $value === $opt ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($opt); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            <?php elseif ($field['type'] === 'textarea'): ?>
                                <textarea class="form-control" id="field_<?php echo htmlspecialchars($key); ?>" name="<?php echo htmlspecialchars($key); ?>" rows="<?php echo (int) ($field['rows'] ?? 3); ?>" <?php echo $required ? 'required' : ''; ?> placeholder="<?php echo htmlspecialchars($field['placeholder'] ?? ''); ?>"><?php echo $value; ?></textarea>
                            <?php else: ?>
                                <input
                                    type="<?php echo htmlspecialchars($field['type']); ?>"
                                    class="form-control"
                                    id="field_<?php echo htmlspecialchars($key); ?>"
                                    name="<?php echo htmlspecialchars($key); ?>"
                                    value="<?php echo $value; ?>"
                                    <?php echo $required ? 'required' : ''; ?>
                                    <?php if (!empty($field['placeholder'])): ?>placeholder="<?php echo htmlspecialchars($field['placeholder']); ?>"<?php endif; ?>
                                    <?php if (!empty($field['step'])): ?>step="<?php echo htmlspecialchars($field['step']); ?>"<?php endif; ?>
                                    <?php if (isset($field['min'])): ?>min="<?php echo htmlspecialchars($field['min']); ?>"<?php endif; ?>
                                >
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endforeach; ?>

                <div class="profile-section website-visibility-card">
                    <div class="profile-section-title">
                        <i class="fas fa-globe me-2"></i>
                        Website Visibility
                    </div>
                    <p class="text-muted small mb-3">
                        Control where this person appears on the public website. Photo, designation and email are shown on published cards. Phone numbers can be hidden.
                    </p>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" name="show_on_website" value="1" id="show_on_website"
                                    <?php echo !empty($staff['show_on_website']) ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="show_on_website">Show on Our Team page</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="show_on_contact" value="1" id="show_on_contact"
                                    <?php echo !empty($staff['show_on_contact']) ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="show_on_contact">Show as key contact on Contact page</label>
                            </div>
                            <div class="form-check mt-2">
                                <input class="form-check-input" type="checkbox" name="hide_phone" value="1" id="hide_phone"
                                    <?php echo !empty($staff['hide_phone']) ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="hide_phone">Hide phone number on website</label>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="display_order">Display order</label>
                            <input type="number" class="form-control" id="display_order" name="display_order" min="0"
                                   value="<?php echo (int) ($staff['display_order'] ?? 0); ?>">
                            <div class="form-text">1 = first, 2 = second... (0 = auto / after ordered staff).</div>
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="public_bio">Short public bio</label>
                            <textarea class="form-control" id="public_bio" name="public_bio" rows="2" maxlength="500"
                                      placeholder="Optional one-line summary for the website"><?php echo htmlspecialchars((string) ($staff['public_bio'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></textarea>
                        </div>
                    </div>
                </div>

                <div class="sticky-actions d-flex flex-wrap gap-2 justify-content-between align-items-center">
                    <span class="text-muted small pe-3">
                        <i class="fas fa-info-circle"></i> Click <strong>Save Profile</strong> to keep changes. Download PDF after saving for the latest data.
                    </span>
                    <div class="d-flex flex-wrap gap-2">
                        <a href="manage_faculty.php" class="btn btn-outline-secondary">
                            <i class="fas fa-times"></i> Cancel
                        </a>
                        <button type="submit" class="btn btn-primary" id="saveStaffProfileBtn">
                            <i class="fas fa-save"></i> Save Profile
                        </button>
                        <a href="generate_staff_profile_pdf.php?id=<?php echo $facultyId; ?>" target="_blank" class="btn btn-outline-danger">
                            <i class="fas fa-file-pdf"></i> PDF
                        </a>
                    </div>
                </div>
            </form>
        </div>
    </main>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?php echo APP_URL; ?>/assets/js/toast-notifications.js"></script>
<script>
const STAFF_FACULTY_ID = <?php echo (int) $facultyId; ?>;
let hasActiveProfileLink = <?php echo $profilePublicUrl !== '' ? 'true' : 'false'; ?>;
let profileLinkTimerInterval = null;

document.addEventListener('DOMContentLoaded', function () {
    <?php if ($success_message): ?>
    toast.success(<?php echo json_encode($success_message); ?>);
    <?php endif; ?>
    <?php if ($error_message): ?>
    toast.error(<?php echo json_encode($error_message); ?>);
    <?php endif; ?>
    <?php if ($profileIsExpired && $profilePublicUrl === ''): ?>
    toast.warning('Profile link expired. Click Generate link to create a new one (valid for 1 hour).', 6000);
    <?php elseif (!$shareLink['success'] && !$profileIsExpired && $profilePublicUrl === '' && $profileLinkError !== ''): ?>
    toast.info(<?php echo json_encode($profileLinkError); ?>, 5000);
    <?php endif; ?>

    startAdminProfileLinkTimer();
});

function generateProfileLink() {
    showConfirm({
        title: hasActiveProfileLink ? 'Regenerate Profile Link?' : 'Generate Profile Link?',
        message: hasActiveProfileLink
            ? 'The current link will stop working immediately. The new link will be valid for <strong>1 hour</strong>.'
            : 'Generate a profile link for this staff member? It will be valid for <strong>1 hour</strong>.',
        type: 'warning',
        confirmText: hasActiveProfileLink ? 'Regenerate Link' : 'Generate Link',
        cancelText: 'Cancel'
    }).then(function (confirmed) {
        if (!confirmed) {
            toast.info('Link generation cancelled.');
            return;
        }

        const loadingToast = toast.loading('Generating profile link...');
        const btn = document.getElementById('regenerateProfileLinkBtn');
        if (btn) btn.disabled = true;

        fetch('<?php echo APP_URL; ?>/admin/faculty_action_ajax.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify({
                action: 'regenerate_profile_link',
                faculty_id: STAFF_FACULTY_ID
            })
        })
        .then(function (response) {
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }
            return response.text().then(function (text) {
                var trimmed = (text || '').replace(/^\uFEFF/, '').trim();
                try {
                    return JSON.parse(trimmed);
                } catch (e1) {
                    var start = trimmed.indexOf('{');
                    var end = trimmed.lastIndexOf('}');
                    if (start >= 0 && end > start) {
                        return JSON.parse(trimmed.slice(start, end + 1));
                    }
                    throw new Error('Invalid server response');
                }
            });
        })
        .then(function (data) {
            toast.remove(loadingToast);
            if (btn) btn.disabled = false;

            if (data.success && data.url) {
                applyGeneratedProfileLink(data);
                toast.success(data.message || 'Profile link generated successfully.');
            } else {
                toast.error(data.message || 'Could not generate profile link.');
            }
        })
        .catch(function (err) {
            toast.remove(loadingToast);
            if (btn) btn.disabled = false;
            toast.error('Request failed: ' + err.message);
        });
    });
}

function applyGeneratedProfileLink(data) {
    const activeBlock = document.getElementById('profileLinkActiveBlock');
    const expiredHint = document.getElementById('profileLinkExpiredHint');
    const statusHint = document.getElementById('profileLinkStatusHint');
    const input = document.getElementById('staffProfilePublicUrl');
    const timer = document.getElementById('adminProfileLinkTimer');
    const btnText = document.getElementById('regenerateProfileLinkBtnText');
    const copyBtn = document.getElementById('copyProfileLinkBtn');

    if (input) {
        input.value = data.url;
    }
    if (copyBtn) {
        copyBtn.disabled = false;
    }
    if (activeBlock) {
        activeBlock.classList.remove('d-none');
    }
    if (expiredHint) {
        expiredHint.classList.add('d-none');
    }
    if (statusHint) {
        statusHint.classList.add('d-none');
    }
    if (btnText) {
        btnText.textContent = 'Regenerate link';
    }

    const secondsRemaining = parseInt(data.seconds_remaining || '3600', 10);
    const expiresTs = parseInt(data.expires_ts || '0', 10) || (Math.floor(Date.now() / 1000) + secondsRemaining);
    if (timer) {
        timer.classList.remove('is-expired');
        timer.setAttribute('data-expires-ts', String(expiresTs));
    }

    hasActiveProfileLink = true;
    startAdminProfileLinkTimer();
}

function showProfileLinkExpiredState() {
    const activeBlock = document.getElementById('profileLinkActiveBlock');
    const expiredHint = document.getElementById('profileLinkExpiredHint');
    const btnText = document.getElementById('regenerateProfileLinkBtnText');
    const copyBtn = document.getElementById('copyProfileLinkBtn');

    if (activeBlock) {
        activeBlock.classList.add('d-none');
    }
    if (expiredHint) {
        expiredHint.classList.remove('d-none');
    }
    if (btnText) {
        btnText.textContent = 'Generate link';
    }
    if (copyBtn) {
        copyBtn.disabled = true;
    }
    hasActiveProfileLink = false;
    toast.warning('Profile link has expired. Click Generate link to create a new one.', 6000);
}

function startAdminProfileLinkTimer() {
    if (profileLinkTimerInterval) {
        clearInterval(profileLinkTimerInterval);
        profileLinkTimerInterval = null;
    }
    initStaffProfileLinkTimer(document.getElementById('adminProfileLinkTimer'), showProfileLinkExpiredState);
}

function formatProfileLinkCountdown(totalSeconds) {
    const h = Math.floor(totalSeconds / 3600);
    const m = Math.floor((totalSeconds % 3600) / 60);
    const s = totalSeconds % 60;
    if (h > 0) {
        return h + 'h ' + String(m).padStart(2, '0') + 'm ' + String(s).padStart(2, '0') + 's';
    }
    return String(m).padStart(2, '0') + 'm ' + String(s).padStart(2, '0') + 's';
}

function initStaffProfileLinkTimer(container, onExpire) {
    if (!container) return;
    const expiresTs = parseInt(container.getAttribute('data-expires-ts') || '0', 10);
    const textEl = container.querySelector('[data-timer-text]');
    if (!expiresTs || !textEl) return;

    let expiredHandled = false;

    function tick() {
        const left = Math.max(0, expiresTs - Math.floor(Date.now() / 1000));
        if (left <= 0) {
            container.classList.add('is-expired');
            textEl.textContent = 'Expired';
            if (!expiredHandled) {
                expiredHandled = true;
                if (onExpire) onExpire();
            }
            return true;
        }
        textEl.textContent = formatProfileLinkCountdown(left);
        return false;
    }

    if (tick()) return;
    profileLinkTimerInterval = setInterval(function () {
        if (tick()) {
            clearInterval(profileLinkTimerInterval);
            profileLinkTimerInterval = null;
        }
    }, 1000);
}

function copyStaffProfileLink() {
    const input = document.getElementById('staffProfilePublicUrl');
    const url = input ? input.value.trim() : '';
    if (!url) {
        toast.error('No profile link to copy. Click Generate link first.');
        return;
    }

    const copyFallback = function () {
        if (input) {
            input.focus();
            input.select();
            input.setSelectionRange(0, input.value.length);
        }
        const tmp = document.createElement('textarea');
        tmp.value = url;
        tmp.setAttribute('readonly', '');
        tmp.style.position = 'fixed';
        tmp.style.left = '-9999px';
        document.body.appendChild(tmp);
        tmp.select();
        tmp.setSelectionRange(0, tmp.value.length);
        let copied = false;
        try {
            copied = document.execCommand('copy');
        } catch (e) {
            copied = false;
        }
        document.body.removeChild(tmp);
        if (copied) {
            toast.success('Profile link copied to clipboard.');
        } else {
            window.prompt('Copy this profile link:', url);
        }
    };

    if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(url).then(function () {
            toast.success('Profile link copied to clipboard.');
        }).catch(copyFallback);
    } else {
        copyFallback();
    }
}

(function () {
    const desigInput = document.getElementById('field_designation');
    const internDateFields = document.querySelectorAll('[data-intern-only-date="1"]');
    if (!desigInput || !internDateFields.length) return;
    function syncInternDateFields() {
        const isIntern = desigInput.value.trim().toLowerCase() === 'intern';
        internDateFields.forEach(function (el) {
            el.style.display = isIntern ? '' : 'none';
        });
    }
    desigInput.addEventListener('input', syncInternDateFields);
    desigInput.addEventListener('change', syncInternDateFields);
    syncInternDateFields();
})();
</script>
</body>
</html>
