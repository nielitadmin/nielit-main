<?php
// Enable error reporting
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Include maintenance check FIRST
require_once __DIR__ . '/../includes/maintenance_check.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/institute_branding.php';
require_once __DIR__ . '/../includes/course_public_display.php';
require_once __DIR__ . '/../includes/multi_course_helper.php';
require_once __DIR__ . '/../includes/workshop_registration_helper.php';
require_once __DIR__ . '/../includes/registration_form_builder.php';
require_once __DIR__ . '/../includes/course_required_documents_helper.php';

// Require registration_token parameter for secure registration links
$registration_token = normalizeRegistrationToken((string) ($_GET['token'] ?? ''));
$legacy_course_code = trim((string) ($_GET['course'] ?? ''));
if ($registration_token === '' && $legacy_course_code === '') {
    setCoursesPageNotice('To register, open a course and tap Apply Now.');
    header('Location: ' . APP_URL . '/public/courses.php');
    exit();
}

ensureCourseRequiredDocumentsColumn($conn);
$course_details = loadCourseByRegistrationParam($conn, $registration_token, $legacy_course_code);
if (!$course_details) {
    setCoursesPageNotice('This registration link is invalid or expired. Please use Apply Now from the Courses Offered page.');
    header('Location: ' . APP_URL . '/public/courses.php');
    exit();
}

$registration_token = normalizeRegistrationToken((string) ($course_details['registration_token'] ?? $registration_token));
ensureWorkshopRegistrationSchema($conn);

if (registrationFormTargetsShortPage($conn, $course_details)) {
    header('Location: ' . APP_URL . '/student/register_awareness.php?token=' . rawurlencode($registration_token));
    exit();
}

if (workshopCourseUsesShortForm($course_details)) {
    $shortScript = workshopShortFormIsCandidate($course_details)
        ? 'register_awareness.php'
        : 'register_workshop.php';
    header('Location: ' . APP_URL . '/student/' . $shortScript . '?token=' . rawurlencode($registration_token));
    exit();
}

// Check if the registration link is active

if (!isset($course_details['link_published']) || $course_details['link_published'] != 1) {
    setCoursesPageNotice('Registration for this course is currently closed. Please contact the administration.');
    header('Location: ' . APP_URL . '/public/courses.php');
    exit();
}


// Block registration if enrollment is closed by status or closing date (robust check)
$today = date('Y-m-d');
$closing_date = $course_details['enrollment_closing_date'] ?? '';
$status = $course_details['enrollment_status'] ?? 'ongoing';
if (
    ($status === 'closed') ||
    (!empty($closing_date) && $today > $closing_date)
) {
    setCoursesPageNotice('Enrollment is closed for this course.');
    header('Location: ' . APP_URL . '/public/courses.php');
    exit();
}

$selected_course = $course_details['course_name'];
$course_schemes = getSchemesForCourse($conn, (int)$course_details['id']);
$required_documents = getCourseRequiredDocumentKeys($conn, $course_details);
$dge_scheme_ids = [];
foreach ($course_schemes as $sch) {
    if (schemeRowIsDgeProject($sch)) {
        $dge_scheme_ids[] = (int) $sch['id'];
    }
}
$has_dge_scheme_option = !empty($dge_scheme_ids);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Registration - NIELIT Bhubaneswar</title>
    <?php
    $faviconFile = __DIR__ . '/../assets/images/favicon.ico';
    $faviconVer = is_file($faviconFile) ? filemtime($faviconFile) : time();
    ?>
    <link rel="icon" href="<?php echo APP_URL; ?>/assets/images/favicon.ico?v=<?php echo $faviconVer; ?>" type="image/x-icon">
    <link rel="shortcut icon" href="<?php echo APP_URL; ?>/assets/images/favicon.ico?v=<?php echo $faviconVer; ?>" type="image/x-icon">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600&family=Poppins:wght@500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link href="<?php echo APP_URL; ?>/assets/css/toast-notifications.css" rel="stylesheet">
    <?php
    $regMobileCssVer = is_file(__DIR__ . '/../assets/css/registration-mobile.css')
        ? filemtime(__DIR__ . '/../assets/css/registration-mobile.css')
        : time();
    $regSkeletonCssVer = is_file(__DIR__ . '/../assets/css/registration-skeleton.css')
        ? filemtime(__DIR__ . '/../assets/css/registration-skeleton.css')
        : time();
    ?>
    <link href="<?php echo APP_URL; ?>/assets/css/registration-mobile.css?v=<?php echo $regMobileCssVer; ?>" rel="stylesheet">
    <link href="<?php echo APP_URL; ?>/assets/css/registration-skeleton.css?v=<?php echo $regSkeletonCssVer; ?>" rel="stylesheet">
    <style>
        :root {
            --primary-blue: #0a1628;
            --secondary-blue: #1a56db;
            --accent-gold: #f59e0b;
            --light-bg: #fafaf8;
            --text-dark: #0f172a;
            --text-muted: #64748b;
        }

        body {
            font-family: 'Inter', sans-serif;
            background-color: var(--light-bg);
            color: var(--text-dark);
        }

        h1, h2, h3, h4, h5, h6 {
            font-family: 'Poppins', sans-serif;
        }

        /* ===== TOP BAR (Gov Info) - MATCHING INDEX.PHP ===== */
        .top-bar {
            background-color: #fff;
            border-bottom: 1px solid #e9ecef;
            padding: 8px 0;
            font-size: 0.85rem;
        }
        
        .gov-logos img {
            height: 45px;
            width: auto;
        }

        .ministry-text {
            font-weight: 600;
            color: var(--text-dark);
            line-height: 1.2;
        }

        /* ===== MAIN NAVBAR - MATCHING INDEX.PHP ===== */
        .navbar {
            background-color: var(--primary-blue);
            box-shadow: 0 4px 6px -1px rgba(0,0,0,0.1);
            padding: 0.5rem 1rem;
        }

        .navbar-brand {
            font-weight: 700;
            font-size: 1.2rem;
            color: #fff !important;
        }

        .nav-link {
            color: rgba(255,255,255,0.9) !important;
            font-weight: 500;
            margin: 0 5px;
            transition: all 0.3s ease;
        }

        .nav-link:hover, .nav-link.active {
            color: var(--accent-gold) !important;
        }
        /* ============================================
           REGISTRATION FORM - ULTRA MODERN STYLING
           ============================================ */
        
        .registration-container {
            max-width: 1200px;
            margin: 40px auto;
            padding: 0 20px;
        }
        
        /* Page Title */
        .page-title {
            text-align: center;
            margin-bottom: 40px;
            animation: fadeInDown 0.8s ease-out;
        }
        
        .page-title h1 {
            font-size: 2.5rem;
            font-weight: 700;
            color: #0a1628;
            margin-bottom: 10px;
            background: linear-gradient(135deg, #0a1628 0%, #112240 100%);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
        }
        
        .page-title p {
            color: #64748b;
            font-size: 1.1rem;
        }
        
        /* ===== PROGRESS INDICATOR ===== */
        .progress-indicator {
            display: flex;
            justify-content: space-between;
            align-items: center;
            max-width: 800px;
            margin: 0 auto 50px;
            padding: 0 20px;
            position: relative;
        }
        
        .progress-indicator::before {
            content: '';
            position: absolute;
            top: 25px;
            left: 20%;
            right: 20%;
            height: 4px;
            background: #e2e8f0;
            z-index: 0;
        }
        
        .progress-line {
            position: absolute;
            top: 25px;
            left: 20%;
            height: 4px;
            background: linear-gradient(90deg, #0a1628 0%, #112240 100%);
            transition: width 0.5s ease;
            z-index: 1;
        }
        
        .progress-step {
            display: flex;
            flex-direction: column;
            align-items: center;
            position: relative;
            z-index: 2;
            flex: 1;
        }
        
        .progress-circle {
            width: 50px;
            height: 50px;
            border-radius: 50%;
            background: white;
            border: 4px solid #e2e8f0;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
            font-size: 18px;
            color: #94a3b8;
            transition: all 0.3s ease;
            box-shadow: 0 2px 8px rgba(0,0,0,0.1);
        }
        
        .progress-step.active .progress-circle {
            background: linear-gradient(135deg, #0a1628 0%, #112240 100%);
            border-color: #0a1628;
            color: white;
            transform: scale(1.1);
            box-shadow: 0 4px 16px rgba(10, 22, 40, 0.4);
        }
        
        .progress-step.completed .progress-circle {
            background: linear-gradient(135deg, #10b981 0%, #059669 100%);
            border-color: #10b981;
            color: white;
        }
        
        .progress-step.completed .progress-circle i {
            display: block;
        }
        
        .progress-step .progress-circle span {
            display: block;
        }
        
        .progress-step.completed .progress-circle span {
            display: none;
        }
        
        .progress-label {
            margin-top: 12px;
            font-size: 13px;
            font-weight: 600;
            color: #64748b;
            text-align: center;
            transition: color 0.3s ease;
        }
        
        .progress-step.active .progress-label {
            color: #0a1628;
        }
        
        .progress-step.completed .progress-label {
            color: #10b981;
        }
        
        /* ===== HIERARCHICAL LEVEL STRUCTURE ===== */
        .registration-level-section {
            margin-bottom: 48px;
            position: relative;
        }
        
        .registration-level-section:nth-child(1) {
            animation-delay: 0.1s;
        }
        
        .registration-level-section:nth-child(2) {
            animation-delay: 0.2s;
        }
        
        .registration-level-section:nth-child(3) {
            animation-delay: 0.3s;
        }
        
        @keyframes fadeInUp {
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
        
        @keyframes fadeInDown {
            from {
                opacity: 0;
                transform: translateY(-20px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
        
        .level-header {
            text-align: center;
            margin-bottom: 32px;
            padding: 24px;
            background: linear-gradient(135deg, #f8fafc 0%, #e3f2fd 100%);
            border-radius: 16px;
            border: 2px solid #e2e8f0;
            box-shadow: 0 4px 12px rgba(0,0,0,0.08);
            position: relative;
            overflow: hidden;
        }
        
        .level-header::before {
            content: '';
            position: absolute;
            top: 0;
            left: -100%;
            width: 100%;
            height: 100%;
            background: linear-gradient(90deg, transparent, rgba(255,255,255,0.3), transparent);
            transition: left 0.5s ease;
        }
        
        .level-header:hover::before {
            left: 100%;
        }
        
        .level-badge {
            display: inline-block;
            padding: 8px 24px;
            border-radius: 50px;
            font-weight: 700;
            font-size: 0.85rem;
            letter-spacing: 1.5px;
            margin-bottom: 12px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.15);
            animation: fadeInDown 0.6s ease-out;
            position: relative;
        }
        
        .level-badge.level-1 {
            background: linear-gradient(135deg, #0a1628 0%, #112240 100%);
            color: white;
        }
        
        .level-badge.level-2 {
            background: linear-gradient(135deg, #6c757d 0%, #495057 100%);
            color: white;
        }
        
        .level-badge.level-3 {
            background: linear-gradient(135deg, #06b6d4 0%, #0891b2 100%);
            color: white;
        }
        
        .level-title {
            font-size: 1.8rem;
            font-weight: 700;
            color: #0a1628;
            margin: 12px 0 8px;
        }
        
        .level-subtitle {
            color: #64748b;
            font-size: 1rem;
            margin: 0;
        }
        
        /* Level Indicator at Top */
        .level-indicator {
            animation: fadeInDown 0.6s ease-out;
        }
        
        /* Form Sections */
        .form-section {
            background: white;
            border-radius: 16px;
            padding: 32px;
            margin-bottom: 28px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.08);
            border: 1px solid #e2e8f0;
            border-left: 5px solid #0a1628;
            transition: all 0.3s ease;
            position: relative;
            overflow: hidden;
        }
        
        .form-section::before {
            content: '';
            position: absolute;
            top: -2px;
            left: -2px;
            right: -2px;
            bottom: -2px;
            background: linear-gradient(135deg, #0a1628, #112240, #1a56db);
            border-radius: 16px;
            opacity: 0;
            transition: opacity 0.3s ease;
            z-index: -1;
        }
        
        .form-section:hover {
            box-shadow: 0 8px 24px rgba(0,0,0,0.12);
            transform: translateY(-2px);
        }
        
        .form-section:hover::before {
            opacity: 0.1;
        }
        
        /* Section Header */
        .section-header {
            display: flex;
            align-items: center;
            margin-bottom: 28px;
            padding-bottom: 18px;
            border-bottom: 2px solid #e3f2fd;
        }
        
        .section-icon {
            width: 50px;
            height: 50px;
            background: linear-gradient(135deg, #0a1628 0%, #112240 100%);
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            margin-right: 16px;
            box-shadow: 0 4px 12px rgba(10, 22, 40, 0.3);
            transition: transform 0.3s ease;
        }
        
        .form-section:hover .section-icon {
            transform: rotate(5deg) scale(1.05);
        }
        
        .section-icon i {
            color: white;
            font-size: 22px;
        }
        
        .section-title {
            font-size: 22px;
            font-weight: 700;
            color: #0a1628;
            margin: 0;
            line-height: 1.2;
        }
        
        .section-subtitle {
            font-size: 14px;
            color: #64748b;
            margin: 4px 0 0 0;
            font-weight: 400;
        }
        
        /* Form Labels */
        .form-label {
            font-weight: 600;
            color: #334155;
            margin-bottom: 8px;
            font-size: 14px;
            display: block;
            transition: color 0.3s ease;
        }
        
        .form-control:focus + .form-label,
        .form-select:focus + .form-label {
            color: #0a1628;
        }
        
        .required-mark {
            color: #dc2626;
            margin-left: 3px;
            font-weight: 700;
        }

        .form-control.is-invalid,
        .form-select.is-invalid {
            border-color: #dc3545 !important;
            box-shadow: 0 0 0 0.15rem rgba(220, 53, 69, 0.15);
        }

        .invalid-field-label {
            color: #dc3545 !important;
            font-weight: 600;
        }
        
        /* Form Controls with Enhanced Styling */
        .form-control, .form-select {
            border: 2px solid #e2e8f0;
            border-radius: 10px;
            padding: 12px 16px;
            transition: all 0.3s ease;
            font-size: 14px;
            background: #ffffff;
            color: #1e293b;
            position: relative;
        }
        
        .form-control:focus, .form-select:focus {
            border-color: #0a1628;
            box-shadow: 0 0 0 4px rgba(10, 22, 40, 0.1);
            outline: none;
            background: #f8fafc;
            transform: translateY(-1px);
        }
        
        .form-control:hover, .form-select:hover {
            border-color: #112240;
        }
        
        /* Input validation states */
        .form-control.is-valid, .form-select.is-valid {
            border-color: #10b981;
            background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 8 8'%3e%3cpath fill='%2310b981' d='M2.3 6.73L.6 4.53c-.4-1.04.46-1.4 1.1-.8l1.1 1.4 3.4-3.8c.6-.63 1.6-.27 1.2.7l-4 4.6c-.43.5-.8.4-1.1.1z'/%3e%3c/svg%3e");
            background-repeat: no-repeat;
            background-position: right 12px center;
            background-size: 16px 16px;
            padding-right: 40px;
        }
        
        .form-control.is-invalid, .form-select.is-invalid {
            border-color: #ef4444;
            background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 12 12' width='12' height='12' fill='none' stroke='%23ef4444'%3e%3ccircle cx='6' cy='6' r='4.5'/%3e%3cpath stroke-linejoin='round' d='M5.8 3.6h.4L6 6.5z'/%3e%3ccircle cx='6' cy='8.2' r='.6' fill='%23ef4444' stroke='none'/%3e%3c/svg%3e");
            background-repeat: no-repeat;
            background-position: right 12px center;
            background-size: 16px 16px;
            padding-right: 40px;
        }
        
        .invalid-feedback, .valid-feedback {
            display: none;
            font-size: 13px;
            margin-top: 6px;
        }
        
        .form-control.is-invalid ~ .invalid-feedback,
        .form-select.is-invalid ~ .invalid-feedback {
            display: block;
            color: #ef4444;
        }
        
        .form-control.is-valid ~ .valid-feedback,
        .form-select.is-valid ~ .valid-feedback {
            display: block;
            color: #10b981;
        }
        
        /* Course Info Card */
        .course-info-card {
            background: linear-gradient(135deg, #e3f2fd 0%, #bbdefb 100%);
            border-radius: 16px;
            padding: 24px;
            margin-bottom: 28px;
            box-shadow: 0 4px 12px rgba(13, 71, 161, 0.15);
            border: 2px solid #90caf9;
            animation: slideInDown 0.6s ease-out;
        }
        
        @keyframes slideInDown {
            from {
                opacity: 0;
                transform: translateY(-30px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
        
        .course-info-card h5 {
            color: #0a1628;
            font-weight: 700;
            margin-bottom: 16px;
            font-size: 18px;
            display: flex;
            align-items: center;
            gap: 10px;
        }
        
        .course-info-card .row {
            align-items: center;
        }
        
        .course-info-card strong {
            color: #1e293b;
            font-weight: 600;
        }
        
        .course-info-card .badge {
            padding: 6px 14px;
            font-size: 13px;
            font-weight: 600;
        }
        
        /* File Upload Enhanced Styling */
        .file-upload-wrapper {
            position: relative;
        }
        
        .form-control[type="file"] {
            padding: 10px 14px;
            cursor: pointer;
            position: relative;
        }
        
        .form-control[type="file"]::-webkit-file-upload-button {
            background: linear-gradient(135deg, #0a1628 0%, #1a56db 100%);
            color: white;
            border: none;
            padding: 8px 16px;
            border-radius: 6px;
            font-weight: 600;
            cursor: pointer;
            margin-right: 12px;
            transition: all 0.3s ease;
        }
        
        .form-control[type="file"]::-webkit-file-upload-button:hover {
            transform: scale(1.05);
            box-shadow: 0 2px 8px rgba(10, 22, 40, 0.3);
        }
        
        .file-preview {
            margin-top: 10px;
            padding: 10px;
            background: #f8fafc;
            border-radius: 8px;
            border: 1px dashed #cbd5e0;
            display: none;
            align-items: center;
            gap: 10px;
        }
        
        .file-preview.show {
            display: flex;
        }
        
        .file-preview-icon {
            width: 40px;
            height: 40px;
            background: linear-gradient(135deg, #0a1628 0%, #112240 100%);
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            flex-shrink: 0;
        }
        
        .file-preview-info {
            flex: 1;
        }
        
        .file-preview-name {
            font-weight: 600;
            color: #1e293b;
            font-size: 13px;
            word-break: break-word;
        }
        
        .file-preview-size {
            font-size: 12px;
            color: #64748b;
        }
        
        .file-preview-remove {
            background: #ef4444;
            color: white;
            border: none;
            padding: 6px 12px;
            border-radius: 6px;
            cursor: pointer;
            font-size: 12px;
            transition: all 0.3s ease;
            flex-shrink: 0;
        }
        
        .file-preview-remove:hover {
            background: #dc2626;
            transform: scale(1.05);
        }
        
        /* Image preview specific styles */
        .file-preview-image-container {
            width: 100%;
            text-align: center;
            margin-bottom: 10px;
            padding: 10px;
            background: white;
            border-radius: 8px;
        }
        
        .file-preview-image-container img {
            max-width: 200px;
            max-height: 200px;
            border-radius: 8px;
            border: 2px solid #0a1628;
            box-shadow: 0 2px 8px rgba(0,0,0,0.1);
            object-fit: contain;
        }

        .face-check-status,
        .doc-check-status {
            margin-top: 8px;
            font-size: 0.82rem;
            font-weight: 600;
            min-height: 1.25rem;
        }

        .face-check-status.checking,
        .doc-check-status.checking {
            color: #1d4ed8;
        }

        .face-check-status.ok,
        .doc-check-status.ok {
            color: #059669;
        }

        .face-check-status.fail,
        .doc-check-status.fail {
            color: #dc2626;
        }
        
        /* ===== DOCUMENT CATEGORY STYLING ===== */
        .document-category {
            background: #f8fafc;
            border-radius: 12px;
            padding: 24px;
            margin-bottom: 24px;
            border: 2px solid #e2e8f0;
            transition: all 0.3s ease;
        }
        
        .document-category:hover {
            box-shadow: 0 4px 12px rgba(0,0,0,0.08);
            transform: translateY(-2px);
        }
        
        .document-category.mandatory {
            border-left: 5px solid #dc2626;
            background: linear-gradient(135deg, #fff5f5 0%, #fef2f2 100%);
        }
        
        .document-category.optional {
            border-left: 5px solid #3b82f6;
            background: linear-gradient(135deg, #eff6ff 0%, #dbeafe 100%);
        }
        
        .category-title {
            font-size: 18px;
            font-weight: 700;
            color: #1e293b;
            margin-bottom: 20px;
            display: flex;
            align-items: center;
            gap: 10px;
        }
        
        .category-title i {
            color: #0a1628;
            font-size: 20px;
        }
        
        .required-badge {
            background: linear-gradient(135deg, #dc2626 0%, #b91c1c 100%);
            color: white;
            padding: 4px 12px;
            border-radius: 12px;
            font-size: 12px;
            font-weight: 600;
            margin-left: auto;
            box-shadow: 0 2px 6px rgba(220, 38, 38, 0.3);
        }
        
        .optional-badge {
            background: linear-gradient(135deg, #3b82f6 0%, #2563eb 100%);
            color: white;
            padding: 4px 12px;
            border-radius: 12px;
            font-size: 12px;
            font-weight: 600;
            margin-left: auto;
            box-shadow: 0 2px 6px rgba(59, 130, 246, 0.3);
        }
        
        .document-category .form-group {
            margin-bottom: 20px;
        }
        
        .document-category .form-group:last-child {
            margin-bottom: 0;
        }
        
        .document-category .text-muted {
            display: flex;
            align-items: center;
            gap: 6px;
            margin-top: 8px;
            font-size: 13px;
            color: #64748b;
        }
        
        .document-category .text-muted i {
            color: #3b82f6;
        }
        
        /* Responsive adjustments for document categories */
        @media (max-width: 768px) {
            .document-category {
                padding: 16px;
                margin-bottom: 16px;
            }
            
            .category-title {
                font-size: 16px;
                flex-wrap: wrap;
            }
            
            .required-badge,
            .optional-badge {
                margin-left: 0;
                margin-top: 8px;
            }
        }
        
        /* Education Table */
        .education-table {
            margin-top: 20px;
            border-radius: 12px;
            overflow-x: auto;
            overflow-y: visible;
            -webkit-overflow-scrolling: touch;
            box-shadow: 0 2px 8px rgba(0,0,0,0.06);
        }
        
        .education-table table {
            margin-bottom: 0;
        }
        
        .education-table th {
            background: linear-gradient(135deg, #f8fafc 0%, #eef2ff 100%);
            font-weight: 700;
            color: #0a1628;
            font-size: 13px;
            padding: 14px 10px;
            border: none;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        
        .education-table td {
            padding: 10px;
            vertical-align: middle;
            border-color: #e2e8f0;
        }
        
        .education-table input {
            font-size: 14px;
            border: 1px solid #e2e8f0;
            border-radius: 6px;
            padding: 8px 10px;
        }
        
        .education-table input:focus {
            border-color: #0a1628;
            box-shadow: 0 0 0 2px rgba(10, 22, 40, 0.1);
            outline: none;
        }
        
        .education-table select {
            font-size: 14px;
            border: 1px solid #e2e8f0;
            border-radius: 6px;
            padding: 8px 10px;
            background: white;
            cursor: pointer;
        }
        
        .education-table select:focus {
            border-color: #0a1628;
            box-shadow: 0 0 0 2px rgba(10, 22, 40, 0.1);
            outline: none;
        }
        
        .education-table select:hover {
            border-color: #1a56db;
        }
        
        /* Enhanced dropdown styling */
        .form-select-sm {
            background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3e%3cpath fill='none' stroke='%23343a40' stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='M2 5l6 6 6-6'/%3e%3c/svg%3e");
            background-repeat: no-repeat;
            background-position: right 8px center;
            background-size: 12px 12px;
            padding-right: 32px;
        }
        
        .form-select-sm:focus {
            background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3e%3cpath fill='none' stroke='%230d47a1' stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='M2 5l6 6 6-6'/%3e%3c/svg%3e");
        }
        
        /* Custom input styling for "Other" selections */
        .education-table input.custom-other-input {
            background: linear-gradient(135deg, #fff7ed 0%, #fef3c7 100%);
            border: 2px solid #f59e0b;
            font-style: italic;
        }
        
        .education-table input.custom-other-input:focus {
            border-color: #d97706;
            box-shadow: 0 0 0 3px rgba(245, 158, 11, 0.1);
            background: #ffffff;
            font-style: normal;
        }
        
        .education-table input.custom-other-input::placeholder {
            color: #92400e;
            font-style: italic;
        }
        
        /* Buttons */
        .btn-add-row {
            background: linear-gradient(135deg, #10b981 0%, #059669 100%);
            color: white;
            border: none;
            padding: 10px 24px;
            border-radius: 8px;
            font-size: 14px;
            font-weight: 600;
            margin-top: 12px;
            cursor: pointer;
            transition: all 0.3s ease;
            box-shadow: 0 2px 8px rgba(16, 185, 129, 0.3);
        }
        
        .btn-add-row:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(16, 185, 129, 0.4);
        }
        
        .btn-add-row:active {
            transform: translateY(0);
        }
        
        .btn-remove-row {
            background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%);
            color: white;
            border: none;
            padding: 8px 14px;
            border-radius: 6px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
        }
        
        .btn-remove-row:hover {
            transform: scale(1.05);
            box-shadow: 0 2px 8px rgba(239, 68, 68, 0.4);
        }
        
        .btn-register {
            background: linear-gradient(135deg, #0a1628 0%, #1a56db 100%);
            color: white;
            padding: 16px 48px;
            border-radius: 12px;
            font-weight: 700;
            font-size: 16px;
            border: none;
            cursor: pointer;
            transition: all 0.3s ease;
            box-shadow: 0 4px 16px rgba(10, 22, 40, 0.3);
            display: inline-flex;
            align-items: center;
            gap: 10px;
            position: relative;
            overflow: hidden;
        }
        
        .btn-register::before {
            content: '';
            position: absolute;
            top: 50%;
            left: 50%;
            width: 0;
            height: 0;
            border-radius: 50%;
            background: rgba(255, 255, 255, 0.3);
            transform: translate(-50%, -50%);
            transition: width 0.6s ease, height 0.6s ease;
        }
        
        .btn-register:hover::before {
            width: 300px;
            height: 300px;
        }
        
        .btn-register:hover {
            transform: translateY(-3px);
            box-shadow: 0 8px 24px rgba(10, 22, 40, 0.4);
            color: white;
        }
        
        .btn-register:active {
            transform: translateY(-1px);
        }
        
        .btn-register:disabled {
            opacity: 0.6;
            cursor: not-allowed;
            transform: none;
        }
        
        .btn-register:disabled:hover {
            transform: none;
            box-shadow: 0 4px 16px rgba(10, 22, 40, 0.3);
        }
        
        /* File Upload Styling */
        .form-control[type="file"] {
            padding: 10px 14px;
            cursor: pointer;
        }
        
        .form-control[type="file"]::-webkit-file-upload-button {
            background: linear-gradient(135deg, #0a1628 0%, #1a56db 100%);
            color: white;
            border: none;
            padding: 8px 16px;
            border-radius: 6px;
            font-weight: 600;
            cursor: pointer;
            margin-right: 12px;
            transition: all 0.3s ease;
        }
        
        .form-control[type="file"]::-webkit-file-upload-button:hover {
            transform: scale(1.05);
        }
        
        /* Small Text */
        .text-muted {
            color: #64748b;
            font-size: 13px;
            margin-top: 6px;
            display: block;
        }
        
        /* Grid Layouts */
        .row {
            margin-left: -12px;
            margin-right: -12px;
        }
        
        .row > [class*="col-"] {
            padding-left: 12px;
            padding-right: 12px;
        }
        
        /* Responsive Design */
        @media (max-width: 768px) {
            .registration-container {
                padding: 0 15px;
                margin: 20px auto;
            }
            
            .form-section {
                padding: 20px;
                margin-bottom: 20px;
            }
            
            .section-header {
                flex-direction: column;
                text-align: center;
                align-items: center;
            }
            
            .section-icon {
                margin-right: 0;
                margin-bottom: 12px;
            }
            
            .page-title h1 {
                font-size: 1.8rem;
            }
            
            .btn-register {
                width: 100%;
                justify-content: center;
            }
            
            /* Level Structure Mobile */
            .level-header {
                padding: 16px;
                margin-bottom: 24px;
            }
            
            .level-badge {
                padding: 6px 16px;
                font-size: 0.75rem;
            }
            
            .level-title {
                font-size: 1.4rem;
            }
            
            .level-subtitle {
                font-size: 0.9rem;
            }
            
            .registration-level-section {
                margin-bottom: 32px;
            }
            
            /* Progress Indicator Mobile */
            .progress-indicator {
                padding: 0 10px;
            }
            
            .progress-circle {
                width: 40px;
                height: 40px;
                font-size: 14px;
            }
            
            .progress-label {
                font-size: 11px;
            }
            
            .progress-indicator::before {
                left: 15%;
                right: 15%;
            }
            
            .progress-line {
                left: 15%;
            }
        }
        
        /* Loading State */
        .btn-register:disabled {
            opacity: 0.6;
            cursor: not-allowed;
            transform: none;
        }
        
        /* Focus Visible for Accessibility */
        *:focus-visible {
            outline: 2px solid #0a1628;
            outline-offset: 2px;
        }
        
        /* Locked Fields Styling */
        .form-control[readonly] {
            background-color: #f8fafc !important;
            cursor: not-allowed;
            border-color: #cbd5e1;
            color: #0a1628;
            font-weight: 600;
        }
        
        .form-control[readonly]:focus {
            box-shadow: none;
            border-color: #cbd5e1;
        }
        
        /* Smooth Scrolling */
        html {
            scroll-behavior: smooth;
        }
        
        /* Navigation Buttons */
        .form-navigation {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 20px;
            margin-top: 40px;
            padding: 30px 0;
        }
        
        .btn-nav {
            background: linear-gradient(135deg, #6c757d 0%, #495057 100%);
            color: white !important;
            padding: 16px 48px;
            border-radius: 12px;
            font-weight: 700;
            font-size: 16px;
            border: none;
            cursor: pointer;
            transition: all 0.3s ease;
            box-shadow: 0 4px 16px rgba(108, 117, 125, 0.4);
            display: inline-flex;
            align-items: center;
            gap: 10px;
            text-decoration: none;
        }
        
        .btn-nav:hover {
            transform: translateY(-3px);
            box-shadow: 0 8px 24px rgba(108, 117, 125, 0.5);
            color: white !important;
        }
        
        .btn-nav:active {
            transform: translateY(-1px);
        }
        
        .btn-next {
            background: linear-gradient(135deg, #0a1628 0%, #1a56db 100%) !important;
            box-shadow: 0 4px 16px rgba(10, 22, 40, 0.4) !important;
        }
        
        .btn-next:hover {
            box-shadow: 0 8px 24px rgba(10, 22, 40, 0.5) !important;
            background: linear-gradient(135deg, #1a56db 0%, #3b82f6 100%) !important;
        }
        
        .btn-previous {
            background: linear-gradient(135deg, #6c757d 0%, #495057 100%);
        }
        
        /* Hide/Show Levels */
        .registration-level-section {
            animation: fadeInUp 0.5s ease-out;
        }
        
        @keyframes fadeInUp {
            from {
                opacity: 0;
                transform: translateY(30px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
        
        /* Tooltip for help text */
        .help-tooltip {
            position: relative;
            display: inline-block;
            margin-left: 5px;
            cursor: help;
        }
        
        .help-tooltip i {
            color: #64748b;
            font-size: 14px;
        }
        
        .help-tooltip:hover i {
            color: #0a1628;
        }
        
        /* Loading Spinner */
        .spinner {
            display: inline-block;
            width: 16px;
            height: 16px;
            border: 2px solid rgba(255, 255, 255, 0.3);
            border-radius: 50%;
            border-top-color: white;
            animation: spin 0.6s linear infinite;
        }
        
        @keyframes spin {
            to { transform: rotate(360deg); }
        }
        
        /* Success checkmark animation */
        @keyframes checkmark {
            0% {
                transform: scale(0);
                opacity: 0;
            }
            50% {
                transform: scale(1.2);
            }
            100% {
                transform: scale(1);
                opacity: 1;
            }
        }
        
        .checkmark-icon {
            animation: checkmark 0.5s ease-out;
        }
    </style>
    <?php
    require_once __DIR__ . '/../includes/festival_theme_helper.php';
    emitFestivalThemeHead($conn);
    ?>
</head>
<body>
<?php echo festivalThemeRibbonHtml($conn); ?>

<!-- TOP BAR WITH LOGOS - MATCHING INDEX.PHP -->
<div class="top-bar">
    <div class="container">
        <div class="row align-items-center">
            <div class="col-md-8 d-flex align-items-center justify-content-md-start justify-content-center text-header-group">
                <img src="<?php echo APP_URL; ?>/assets/images/bhubaneswar_logo.png" alt="NIELIT Logo" class="me-3" style="height: 50px;">
                <div>
                    <div class="fw-bold text-primary d-none d-sm-block"><?php echo htmlspecialchars(INSTITUTE_NAME_HI, ENT_QUOTES, 'UTF-8'); ?></div>
                    <div class="fw-bold text-dark"><?php echo htmlspecialchars(INSTITUTE_NAME_EN); ?></div>
                </div>
            </div>
            <div class="col-md-4 d-flex justify-content-md-end justify-content-center gov-logos">
                <div class="text-end me-3 d-none d-lg-block">
                    <small class="d-block text-secondary d-none d-md-block"><?php echo htmlspecialchars(MINISTRY_NAME_HI, ENT_QUOTES, 'UTF-8'); ?></small>
                    <small class="d-block fw-bold text-secondary"><?php echo htmlspecialchars(MINISTRY_NAME_EN, ENT_QUOTES, 'UTF-8'); ?></small>
                </div>
                <img src="<?php echo APP_URL; ?>/assets/images/National-Emblem.png" alt="Gov India" style="height: 50px;">
            </div>
        </div>
    </div>
</div>

<!-- MAIN NAVBAR - MATCHING INDEX.PHP -->
<nav class="navbar navbar-expand-lg navbar-dark">
    <div class="container">
        <a class="navbar-brand" href="<?php echo APP_URL; ?>/index.php">
            <i class="fas fa-university me-2"></i> NIELIT
        </a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNav">
            <span class="navbar-toggler-icon"></span>
        </button>

        <div class="collapse navbar-collapse" id="mainNav">
            <ul class="navbar-nav ms-auto mb-2 mb-lg-0">
                <li class="nav-item"><a class="nav-link" href="<?php echo APP_URL; ?>/index.php">Home</a></li>
                <li class="nav-item"><a class="nav-link" href="<?php echo APP_URL; ?>/public/courses.php">Courses</a></li>
                <li class="nav-item"><a class="nav-link active" href="#">Registration</a></li>
                <li class="nav-item"><a class="nav-link" href="<?php echo APP_URL; ?>/student/login.php">Student Portal</a></li>
                <li class="nav-item"><a class="nav-link" href="<?php echo APP_URL; ?>/public/contact.php">Contact</a></li>
            </ul>
        </div>
    </div>
</nav>

<?php
// Display session messages as toasts
$registrationErrors = $_SESSION['registration_errors'] ?? [];
$registrationMissingFields = $_SESSION['registration_missing_fields'] ?? [];
$registrationFormData = $_SESSION['registration_form_data'] ?? [];
unset($_SESSION['registration_errors'], $_SESSION['registration_missing_fields'], $_SESSION['registration_form_data']);

$sessionErrorMessage = isset($_SESSION['error']) ? (string) $_SESSION['error'] : '';
$sessionSuccessMessage = isset($_SESSION['success']) ? (string) $_SESSION['success'] : '';
$sessionWarningMessage = isset($_SESSION['warning']) ? (string) $_SESSION['warning'] : '';
$sessionInfoMessage = isset($_SESSION['info']) ? (string) $_SESSION['info'] : '';
unset($_SESSION['error'], $_SESSION['success'], $_SESSION['warning'], $_SESSION['info']);

if ($sessionSuccessMessage !== '') {
    echo "<script>document.addEventListener('DOMContentLoaded', function() { toast.success('" . addslashes($sessionSuccessMessage) . "'); });</script>";
}
if ($sessionErrorMessage !== '') {
    echo "<script>document.addEventListener('DOMContentLoaded', function() { toast.error('" . addslashes($sessionErrorMessage) . "'); });</script>";
}
if ($sessionWarningMessage !== '') {
    echo "<script>document.addEventListener('DOMContentLoaded', function() { toast.warning('" . addslashes($sessionWarningMessage) . "'); });</script>";
}
if ($sessionInfoMessage !== '') {
    echo "<script>document.addEventListener('DOMContentLoaded', function() { toast.info('" . addslashes($sessionInfoMessage) . "'); });</script>";
}
?>

<?php if (!empty($registrationErrors)): ?>
<div class="container px-0 mb-3">
    <div class="alert alert-danger border-0 shadow-sm" role="alert" id="registrationErrorSummary">
        <h6 class="alert-heading mb-2"><i class="fas fa-exclamation-triangle me-2"></i>Please fix the following before submitting again:</h6>
        <ul class="mb-0 ps-3">
            <?php foreach ($registrationErrors as $err): ?>
                <li><?php echo htmlspecialchars($err); ?></li>
            <?php endforeach; ?>
        </ul>
        <p class="mb-0 mt-2 small"><strong>Note:</strong> Document files are not kept after a failed submit — please choose each required file again.</p>
    </div>
</div>
<?php elseif ($sessionErrorMessage !== ''): ?>
<div class="container px-0 mb-3">
    <div class="alert alert-danger border-0 shadow-sm" role="alert" id="registrationErrorSummary">
        <i class="fas fa-exclamation-triangle me-2"></i><?php echo htmlspecialchars($sessionErrorMessage); ?>
        <p class="mb-0 mt-2 small"><strong>Note:</strong> Document files are not kept after a failed submit — please choose each required file again.</p>
    </div>
</div>
<?php endif; ?>

<?php if (!empty($registrationErrors) || $sessionErrorMessage !== ''): ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var el = document.getElementById('registrationErrorSummary');
    if (el) {
        el.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
});
</script>
<?php endif; ?>

<div class="registration-container">
    <div class="page-title">
        <div class="level-indicator mb-3">
            <span class="badge bg-primary px-4 py-2" style="font-size: 0.9rem; letter-spacing: 1px;">REGISTRATION PORTAL</span>
        </div>
        <h1><i class="fas fa-user-graduate"></i> Student Registration</h1>
        <p>Complete the 3-level registration process to enroll in NIELIT courses</p>
        <div style="height: 4px; width: 80px; background: linear-gradient(90deg, #ffc107 0%, #ff9800 100%); margin: 20px auto 0; border-radius: 2px;"></div>
    </div>

    <!-- Progress Indicator -->
    <div class="progress-indicator">
        <div class="progress-line" id="progressLine" style="width: 0%;"></div>
        
        <div class="progress-step active" data-step="1">
            <div class="progress-circle">
                <span>1</span>
                <i class="fas fa-check checkmark-icon" style="display: none;"></i>
            </div>
            <div class="progress-label">Course & Personal</div>
        </div>
        
        <div class="progress-step" data-step="2">
            <div class="progress-circle">
                <span>2</span>
                <i class="fas fa-check checkmark-icon" style="display: none;"></i>
            </div>
            <div class="progress-label">Contact & Address</div>
        </div>
        
        <div class="progress-step" data-step="3">
            <div class="progress-circle">
                <span>3</span>
                <i class="fas fa-check checkmark-icon" style="display: none;"></i>
            </div>
            <div class="progress-label">Academic & Documents</div>
        </div>
    </div>

    <!-- Course Info Card - Always Shown -->
    <div class="course-info-card">
        <h5><i class="fas fa-graduation-cap me-2"></i>Selected Course (Locked)</h5>
        <div class="row">
            <div class="col-md-6">
                <strong>Course Name:</strong> <?php echo htmlspecialchars($course_details['course_name']); ?>
            </div>
            <div class="col-md-3">
                <strong>Code:</strong> <span class="badge bg-primary"><?php echo htmlspecialchars($course_details['course_code']); ?></span>
            </div>
            <div class="col-md-3">
                <strong>Fees:</strong> <?php echo isset($course_details['training_fees']) && !empty($course_details['training_fees']) ? htmlspecialchars($course_details['training_fees']) : '₹0'; ?>
            </div>
        </div>
        <div class="row mt-2">
            <div class="col-12">
                <strong>Training Centre:</strong> <?php echo htmlspecialchars($course_details['training_center'] ?? 'NIELIT BHUBANESWAR'); ?>
            </div>
        </div>
        <div class="alert alert-info mt-3 mb-0" style="font-size: 0.9rem;">
            <i class="fas fa-info-circle me-2"></i>
            <strong>Note:</strong> Course and training centre are locked as you accessed this page via a registration link. You cannot change the course selection.
        </div>
        
        <div class="alert alert-warning mt-2 mb-0" style="font-size: 0.9rem;">
            <i class="fas fa-exclamation-triangle me-2"></i>
            <strong>Multi-Step Process:</strong> This is a 3-step registration form. Complete all steps to see the Submit button.
            <br><small>Step 1: Personal Info → Step 2: Contact Info → Step 3: Documents & Submit</small>
        </div>
    </div>

    <?php if (!empty($course_details['course_flyer']) && file_exists(__DIR__ . '/../' . $course_details['course_flyer'])): ?>
    <!-- Course Flyer Section -->
    <div class="course-flyer-section" style="margin-bottom: 40px;">
        <div class="content-card" style="background: white; border-radius: 16px; padding: 32px; box-shadow: 0 4px 12px rgba(0,0,0,0.08); border: 1px solid #e2e8f0;">
            <div class="section-header" style="display: flex; align-items: center; margin-bottom: 24px; padding-bottom: 18px; border-bottom: 2px solid #e3f2fd;">
                <div class="section-icon" style="width: 50px; height: 50px; background: linear-gradient(135deg, #0a1628 0%, #112240 100%); border-radius: 12px; display: flex; align-items: center; justify-content: center; margin-right: 16px; box-shadow: 0 4px 12px rgba(10, 22, 40, 0.3);">
                    <i class="fas fa-image" style="color: white; font-size: 22px;"></i>
                </div>
                <div>
                    <h3 style="font-size: 22px; font-weight: 700; color: #0a1628; margin: 0; line-height: 1.2;">Course Flyer</h3>
                    <p style="font-size: 14px; color: #64748b; margin: 4px 0 0 0; font-weight: 400;">View detailed course information</p>
                </div>
            </div>
            
            <div class="flyer-container" style="text-align: center;">
                <img src="<?php echo APP_URL . '/' . htmlspecialchars($course_details['course_flyer']); ?>" 
                     alt="<?php echo htmlspecialchars($course_details['course_name']); ?> Flyer" 
                     class="course-flyer-image"
                     style="max-width: 100%; height: auto; border-radius: 12px; box-shadow: 0 8px 24px rgba(0,0,0,0.15); cursor: pointer; transition: transform 0.3s ease;"
                     onclick="openFlyerModal(this.src)">
                <div style="margin-top: 16px;">
                    <a href="<?php echo APP_URL . '/' . htmlspecialchars($course_details['course_flyer']); ?>" 
                       download 
                       class="btn btn-primary" 
                       style="background: linear-gradient(135deg, #0a1628 0%, #1a56db 100%); color: white; padding: 12px 32px; border-radius: 8px; font-weight: 600; border: none; text-decoration: none; display: inline-flex; align-items: center; gap: 8px; box-shadow: 0 4px 12px rgba(10, 22, 40, 0.3);">
                        <i class="fas fa-download"></i> Download Flyer
                    </a>
                    <button type="button" 
                            class="btn btn-secondary" 
                            onclick="openFlyerModal('<?php echo APP_URL . '/' . htmlspecialchars($course_details['course_flyer']); ?>')"
                            style="background: linear-gradient(135deg, #6c757d 0%, #495057 100%); color: white; padding: 12px 32px; border-radius: 8px; font-weight: 600; border: none; margin-left: 12px; display: inline-flex; align-items: center; gap: 8px; box-shadow: 0 4px 12px rgba(108, 117, 125, 0.3);">
                        <i class="fas fa-expand"></i> View Full Size
                    </button>
                </div>
            </div>
        </div>
    </div>
    
    <!-- Flyer Modal -->
    <div id="flyerModal" style="display: none; position: fixed; z-index: 10000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.9);" onclick="closeFlyerModal()">
        <span style="position: absolute; top: 20px; right: 40px; color: #f1f1f1; font-size: 40px; font-weight: bold; cursor: pointer; z-index: 10001;" onclick="closeFlyerModal()">&times;</span>
        <img id="flyerModalImage" style="margin: auto; display: block; max-width: 90%; max-height: 90%; margin-top: 50px; border-radius: 8px; box-shadow: 0 8px 32px rgba(0,0,0,0.5);">
    </div>
    <?php endif; ?>

    <form method="POST" action="<?php echo APP_URL; ?>/student/submit_registration.php?token=<?php echo rawurlencode($registration_token); ?>" enctype="multipart/form-data" id="registrationForm" novalidate>
        <input type="hidden" name="course_id" id="course_id" value="<?php echo (int)$course_details['id']; ?>">
        <input type="hidden" name="registration_token" value="<?php echo htmlspecialchars($registration_token); ?>">
        <!-- LEVEL 1: COURSE & PERSONAL INFORMATION -->
        <div class="registration-level-section" id="level1" style="display: block;">
            <div class="level-header">
                <span class="level-badge level-1">LEVEL 1</span>
                <h2 class="level-title">Course Selection & Personal Information</h2>
                <p class="level-subtitle">Choose your course and provide basic personal details</p>
            </div>
            
            <!-- Course Selection Section -->
            <div class="form-section">
                <div class="section-header">
                    <div class="section-icon">
                        <i class="fas fa-book"></i>
                    </div>
                    <div>
                        <h3 class="section-title">Course Selection</h3>
                        <p class="section-subtitle">Your selected course (locked via registration link)</p>
                    </div>
                </div>
                
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">Training Centre <span class="required-mark">*</span></label>
                        <!-- Locked Training Centre -->
                        <input type="text" class="form-control" value="<?php echo htmlspecialchars($course_details['training_center'] ?? 'NIELIT BHUBANESWAR'); ?>" readonly style="background-color: #f0f9ff; cursor: not-allowed;">
                        <input type="hidden" name="training_center" value="<?php echo htmlspecialchars($course_details['training_center'] ?? 'NIELIT BHUBANESWAR'); ?>">
                        <small class="text-muted"><i class="fas fa-lock"></i> Locked by registration link</small>
                    </div>
                    
                    <div class="col-md-6 mb-3">
                        <label class="form-label">Select Course <span class="required-mark">*</span></label>
                        <!-- Locked Course -->
                        <input type="text" class="form-control" value="<?php echo htmlspecialchars($course_details['course_name']); ?> (<?php echo htmlspecialchars($course_details['course_code']); ?>)" readonly style="background-color: #f0f9ff; cursor: not-allowed;">
                        <small class="text-muted"><i class="fas fa-lock"></i> Locked by registration link</small>
                    </div>
                </div>

                <?php if (!empty($course_schemes)): ?>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">Scheme / Project <?php echo count($course_schemes) > 1 ? '<span class="required-mark">*</span>' : ''; ?></label>
                        <?php if (count($course_schemes) === 1): ?>
                            <input type="text" class="form-control" value="<?php echo htmlspecialchars($course_schemes[0]['scheme_name'] . ' (' . $course_schemes[0]['scheme_code'] . ')'); ?>" readonly style="background-color:#f0f9ff;">
                            <input type="hidden" name="scheme_id" value="<?php echo (int)$course_schemes[0]['id']; ?>" data-is-dge="<?php echo schemeRowIsDgeProject($course_schemes[0]) ? '1' : '0'; ?>">
                        <?php else: ?>
                            <select class="form-control" name="scheme_id" required>
                                <option value="">-- Select Scheme / Project --</option>
                                <?php foreach ($course_schemes as $sch): ?>
                                <option value="<?php echo (int)$sch['id']; ?>" data-is-dge="<?php echo schemeRowIsDgeProject($sch) ? '1' : '0'; ?>">
                                    <?php echo htmlspecialchars($sch['scheme_name'] . ' (' . $sch['scheme_code'] . ')'); ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                            <small class="text-muted">Required if registering again for this course under a different project.</small>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <!-- Personal Information Section -->
            <div class="form-section">
                <div class="section-header">
                    <div class="section-icon">
                        <i class="fas fa-user"></i>
                    </div>
                    <div>
                        <h3 class="section-title">Personal Information</h3>
                        <p class="section-subtitle">Enter your basic personal details</p>
                    </div>
                </div>
                
                <div class="row">
                    <div class="col-md-12 mb-3">
                        <label class="form-label">Full Name <span class="required-mark">*</span></label>
                        <input type="text" class="form-control" name="name" placeholder="Enter your full name" required>
                    </div>
                    
                    <div class="col-md-6 mb-3">
                        <label class="form-label">Father's Name <span class="required-mark">*</span></label>
                        <input type="text" class="form-control" name="father_name" placeholder="Enter father's name" required>
                    </div>
                    
                    <div class="col-md-6 mb-3">
                        <label class="form-label">Mother's Name <span class="required-mark">*</span></label>
                        <input type="text" class="form-control" name="mother_name" placeholder="Enter mother's name" required>
                    </div>
                    
                    <div class="col-md-4 mb-3">
                        <label class="form-label">Date of Birth <span class="required-mark">*</span></label>
                        <input type="date" class="form-control" name="dob" id="dob" required onchange="calculateAge()"
                               max="<?php echo htmlspecialchars(date('Y-m-d'), ENT_QUOTES, 'UTF-8'); ?>"
                               min="<?php echo htmlspecialchars(date('Y-m-d', strtotime('-100 years')), ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                    
                    <div class="col-md-2 mb-3">
                        <label class="form-label">Age</label>
                        <input type="number" class="form-control" name="age" id="age" readonly>
                    </div>
                    
                    <div class="col-md-3 mb-3">
                        <label class="form-label">Gender <span class="required-mark">*</span></label>
                        <select class="form-select" name="gender" required>
                            <option value="">Select</option>
                            <option value="Male">Male</option>
                            <option value="Female">Female</option>
                            <option value="Other">Other</option>
                        </select>
                    </div>
                    
                    <div class="col-md-3 mb-3">
                        <label class="form-label">Marital Status <span class="required-mark">*</span></label>
                        <select class="form-select" name="marital_status" required>
                            <option value="">Select</option>
                            <option value="Single">Single</option>
                            <option value="Married">Married</option>
                        </select>
                    </div>
                </div>
            </div>
        </div>

        <!-- LEVEL 2: CONTACT & ADDRESS INFORMATION -->
        <div class="registration-level-section" id="level2" style="display: none;">
            <div class="level-header">
                <span class="level-badge level-2">LEVEL 2</span>
                <h2 class="level-title">Contact & Address Information</h2>
                <p class="level-subtitle">Provide your contact details and residential address</p>
            </div>
            
            <!-- Contact Information Section -->
            <div class="form-section">
                <div class="section-header">
                    <div class="section-icon">
                        <i class="fas fa-phone"></i>
                    </div>
                    <div>
                        <h3 class="section-title">Contact Information</h3>
                        <p class="section-subtitle">Provide your contact details</p>
                    </div>
                </div>
                
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">Mobile Number <span class="required-mark">*</span></label>
                        <input type="tel" class="form-control" name="mobile" pattern="[0-9]{10}" placeholder="10-digit mobile number" required>
                    </div>
                    
                    <div class="col-md-6 mb-3">
                        <label class="form-label">Email Address <span class="required-mark">*</span></label>
                        <input type="email" class="form-control" name="email" placeholder="your.email@example.com" required>
                    </div>
                    
                    <div class="col-md-6 mb-3">
                        <label class="form-label">Aadhar Number <span class="required-mark">*</span></label>
                        <input type="text" class="form-control" name="aadhar" pattern="[0-9]{12}" placeholder="12-digit Aadhar number" required>
                    </div>
                    
                    <div class="col-md-6 mb-3">
                        <label class="form-label">Nationality <span class="required-mark">*</span></label>
                        <select class="form-select" name="nationality" required>
                            <option value="Indian" selected>Indian</option>
                            <option value="Foreign">Foreign</option>
                        </select>
                    </div>
                </div>
            </div>

            <!-- Additional Details Section -->
            <div class="form-section">
                <div class="section-header">
                    <div class="section-icon">
                        <i class="fas fa-info-circle"></i>
                    </div>
                    <div>
                        <h3 class="section-title">Additional Details</h3>
                        <p class="section-subtitle">Category and other information</p>
                    </div>
                </div>
                
                <div class="row">
                    <div class="col-md-3 mb-3">
                        <label class="form-label">Religion <span class="required-mark">*</span></label>
                        <select class="form-select" name="religion" required>
                            <option value="">Select</option>
                            <option value="Hindu">Hindu</option>
                            <option value="Muslim">Muslim</option>
                            <option value="Christian">Christian</option>
                            <option value="Sikh">Sikh</option>
                            <option value="Other">Other</option>
                        </select>
                    </div>
                    
                    <div class="col-md-3 mb-3">
                        <label class="form-label">Category <span class="required-mark">*</span></label>
                        <select class="form-select" name="category" required>
                            <option value="">Select</option>
                            <option value="General">General</option>
                            <option value="OBC">OBC</option>
                            <option value="SC">SC</option>
                            <option value="ST">ST</option>
                            <option value="EWS">EWS</option>
                        </select>
                    </div>
                    
                    <div class="col-md-3 mb-3">
                        <label class="form-label">Persons with Disabilities</label>
                        <select class="form-select" name="pwd_status">
                            <option value="No" selected>No</option>
                            <option value="Yes">Yes</option>
                        </select>
                        <small class="text-muted"><i class="fas fa-info-circle"></i> Optional disclosure</small>
                    </div>
                    
                    <div class="col-md-3 mb-3">
                        <label class="form-label">Distinguishing Marks</label>
                        <input type="text" class="form-control" name="distinguishing_marks" 
                               placeholder="e.g., Birthmark on left arm" maxlength="255">
                        <small class="text-muted"><i class="fas fa-info-circle"></i> Optional - Any identifying marks</small>
                    </div>
                    
                    <div class="col-md-3 mb-3">
                        <label class="form-label">APAAR ID</label>
                        <input type="text" class="form-control" name="apaar_id" 
                               placeholder="Enter APAAR ID (optional)" maxlength="50">
                        <small class="text-muted"><i class="fas fa-info-circle"></i> Automated Permanent Academic Account Registry</small>
                    </div>
                    
                    <div class="col-md-3 mb-3">
                        <label class="form-label">Position/Occupation <span class="required-mark">*</span></label>
                        <select class="form-select" name="position" required>
                            <option value="">Select</option>
                            <option value="Student">Student</option>
                            <option value="Researcher">Researcher</option>
                            <option value="Faculty">Faculty</option>
                            <option value="Industrial">Industrial</option>
                            <option value="Services Holder">Services Holder</option>
                        </select>
                    </div>
                </div>
            </div>

            <!-- Address Section -->
            <div class="form-section">
                <div class="section-header">
                    <div class="section-icon">
                        <i class="fas fa-map-marker-alt"></i>
                    </div>
                    <div>
                        <h3 class="section-title">Address Details</h3>
                        <p class="section-subtitle">Enter your residential address</p>
                    </div>
                </div>
                
                <div class="row">
                    <div class="col-md-12 mb-3">
                        <label class="form-label">Address <span class="required-mark">*</span></label>
                        <textarea class="form-control" name="address" rows="2" placeholder="Enter your complete address" required></textarea>
                    </div>
                    
                    <div class="col-md-4 mb-3">
                        <label class="form-label">State <span class="required-mark">*</span></label>
                        <select class="form-select" name="state" id="state" required>
                            <option value="">Loading states...</option>
                        </select>
                        <small class="text-muted" id="stateStatus">
                            <i class="fas fa-spinner fa-spin"></i> Loading Indian states from local database...
                        </small>

                    </div>
                    
                    <div class="col-md-4 mb-3">
                        <label class="form-label">City/District <span class="required-mark">*</span></label>
                        <select class="form-select" name="city" id="city" required disabled>
                            <option value="">Select State First</option>
                        </select>
                        <small class="text-muted" id="cityStatus">
                            <i class="fas fa-info-circle"></i> Please select a state first
                        </small>
                    </div>
                    
                    <div class="col-md-4 mb-3">
                        <label class="form-label">Pincode <span class="required-mark">*</span></label>
                        <input type="text" class="form-control" name="pincode" pattern="[0-9]{6}" placeholder="6-digit pincode" required>
                    </div>
                </div>
            </div>
            <div id="longFormExtraQuestions"></div>
        </div>

        <!-- LEVEL 3: ACADEMIC & DOCUMENTS -->
        <div class="registration-level-section" id="level3" style="display: none;">
            <div class="level-header">
                <span class="level-badge level-3">LEVEL 3</span>
                <h2 class="level-title">Academic Details & Document Upload</h2>
                <p class="level-subtitle">Educational qualifications and required documents</p>
            </div>

            <div class="mobile-upload-tip" role="note">
                <i class="fas fa-mobile-screen-button"></i>
                <strong>On mobile?</strong> Tap each upload field — choose <strong>Camera</strong> to take a new photo, or <strong>Gallery / Files</strong> to upload a saved document. Wait for the green <em>verified</em> message before continuing.
            </div>

            <div id="regAiPreloadSkeleton" class="reg-skeleton-panel" aria-live="polite" aria-hidden="true">
                <p class="reg-skeleton-panel-title">
                    <i class="fas fa-shield-halved"></i>
                    Preparing document verification
                </p>
                <div class="reg-skeleton-panel-rows">
                    <div class="reg-skeleton-line reg-skeleton-shimmer"></div>
                    <div class="reg-skeleton-line reg-skeleton-line--md reg-skeleton-shimmer"></div>
                    <div class="reg-skeleton-line reg-skeleton-line--sm reg-skeleton-shimmer"></div>
                </div>
                <div class="reg-skeleton-progress" aria-hidden="true">
                    <div class="reg-skeleton-progress-bar"></div>
                </div>
                <p class="reg-skeleton-caption">Loading verification tools… This runs once and helps check your photos and documents automatically.</p>
            </div>
            
            <!-- Academic Details Section -->
            <div class="form-section">
                <div class="section-header">
                    <div class="section-icon">
                        <i class="fas fa-graduation-cap"></i>
                    </div>
                    <div>
                        <h3 class="section-title">Academic Details</h3>
                        <p class="section-subtitle">Educational qualifications and institution details</p>
                    </div>
                </div>
                
                <div class="row mb-3">
                    <div class="col-md-12">
                        <label class="form-label">College/Institution Name</label>
                        <input type="text" class="form-control" name="college_name" placeholder="Enter your college/institution name">
                    </div>
                </div>
                
                <div class="table-responsive education-table">
                    <table class="table table-bordered" id="educationTable">
                        <thead>
                            <tr>
                                <th style="width: 5%;">Sl.</th>
                                <th style="width: 15%;">Exam Passed</th>
                                <th style="width: 15%;">Exam Name</th>
                                <th style="width: 12%;">Year</th>
                                <th style="width: 23%;">Institute/Board</th>
                                <th style="width: 15%;">Stream</th>
                                <th style="width: 10%;">%/CGPA</th>
                                <th style="width: 5%;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td>1</td>
                                <td>
                                    <select class="form-select form-select-sm" name="exam_passed[]" required onchange="updateExamName(this)">
                                        <option value="">Select Level</option>
                                        <option value="Primary">Primary (5th/8th)</option>
                                        <option value="Matriculation">Matriculation (10th)</option>
                                        <option value="Intermediate">Intermediate (+2/12th)</option>
                                        <option value="ITI">ITI</option>
                                        <option value="Diploma">Diploma</option>
                                        <option value="Graduation">Graduation</option>
                                        <option value="Post Graduation">Post Graduation</option>
                                        <option value="PhD">PhD/Doctorate</option>
                                        <option value="Other">Other</option>
                                    </select>
                                </td>
                                <td>
                                    <select class="form-select form-select-sm" name="exam_name[]" required>
                                        <option value="">Select Exam</option>
                                        <!-- Options will be populated based on Exam Passed selection -->
                                    </select>
                                </td>
                                <td>
                                    <select class="form-select form-select-sm" name="year_of_passing[]" required>
                                        <option value="">Year</option>
                                        <!-- Years will be populated by JavaScript -->
                                    </select>
                                </td>
                                <td><input type="text" class="form-control form-control-sm" name="institute_name[]" placeholder="Board/University" required></td>
                                <td>
                                    <select class="form-select form-select-sm" name="stream[]" required onchange="handleStreamOther(this)">
                                        <option value="">Select Stream</option>
                                        <!-- General Streams -->
                                        <option value="Science">Science</option>
                                        <option value="Commerce">Commerce</option>
                                        <option value="Arts">Arts/Humanities</option>
                                        <option value="General">General</option>
                                        <option value="Vocational">Vocational</option>
                                        
                                        <!-- Engineering & Technology Streams -->
                                        <optgroup label="Engineering & Technology">
                                            <option value="Computer Science Engineering">Computer Science Engineering</option>
                                            <option value="Information Technology">Information Technology</option>
                                            <option value="Electronics & Communication Engineering">Electronics & Communication Engineering</option>
                                            <option value="Electrical and Electronics Engineering (EEE)">Electrical and Electronics Engineering (EEE)</option>
                                            <option value="Electrical Engineering">Electrical Engineering</option>
                                            <option value="Mechanical Engineering">Mechanical Engineering</option>
                                            <option value="Civil Engineering">Civil Engineering</option>
                                            <option value="Chemical Engineering">Chemical Engineering</option>
                                            <option value="Aerospace Engineering">Aerospace Engineering</option>
                                            <option value="Automobile Engineering">Automobile Engineering</option>
                                            <option value="Biomedical Engineering">Biomedical Engineering</option>
                                            <option value="Biotechnology Engineering">Biotechnology Engineering</option>
                                            <option value="Environmental Engineering">Environmental Engineering</option>
                                            <option value="Industrial Engineering">Industrial Engineering</option>
                                            <option value="Instrumentation Engineering">Instrumentation Engineering</option>
                                            <option value="Marine Engineering">Marine Engineering</option>
                                            <option value="Mining Engineering">Mining Engineering</option>
                                            <option value="Petroleum Engineering">Petroleum Engineering</option>
                                            <option value="Production Engineering">Production Engineering</option>
                                            <option value="Textile Engineering">Textile Engineering</option>
                                            <option value="Agricultural Engineering">Agricultural Engineering</option>
                                            <option value="Food Technology">Food Technology</option>
                                            <option value="Metallurgical Engineering">Metallurgical Engineering</option>
                                            <option value="Materials Science Engineering">Materials Science Engineering</option>
                                            <option value="Robotics Engineering">Robotics Engineering</option>
                                            <option value="Artificial Intelligence & Machine Learning">Artificial Intelligence & Machine Learning</option>
                                            <option value="Data Science Engineering">Data Science Engineering</option>
                                            <option value="Cyber Security Engineering">Cyber Security Engineering</option>
                                            <option value="Software Engineering">Software Engineering</option>
                                            <option value="Network Engineering">Network Engineering</option>
                                            <option value="Embedded Systems">Embedded Systems</option>
                                            <option value="VLSI Design">VLSI Design</option>
                                            <option value="Nanotechnology">Nanotechnology</option>
                                            <option value="Renewable Energy Engineering">Renewable Energy Engineering</option>
                                        </optgroup>
                                        
                                        <!-- Computer Applications -->
                                        <optgroup label="Computer Applications">
                                            <option value="Computer Applications">Computer Applications</option>
                                            <option value="Information Systems">Information Systems</option>
                                            <option value="Computer Science">Computer Science</option>
                                            <option value="Software Development">Software Development</option>
                                            <option value="Web Development">Web Development</option>
                                            <option value="Mobile App Development">Mobile App Development</option>
                                            <option value="Database Management">Database Management</option>
                                            <option value="System Administration">System Administration</option>
                                        </optgroup>
                                        
                                        <!-- Management & Business -->
                                        <optgroup label="Management & Business">
                                            <option value="Management">Management</option>
                                            <option value="Business Administration">Business Administration</option>
                                            <option value="Marketing">Marketing</option>
                                            <option value="Finance">Finance</option>
                                            <option value="Human Resources">Human Resources</option>
                                            <option value="Operations Management">Operations Management</option>
                                            <option value="International Business">International Business</option>
                                            <option value="Entrepreneurship">Entrepreneurship</option>
                                        </optgroup>
                                        
                                        <!-- Pure Sciences -->
                                        <optgroup label="Pure Sciences">
                                            <option value="Physics">Physics</option>
                                            <option value="Chemistry">Chemistry</option>
                                            <option value="Mathematics">Mathematics</option>
                                            <option value="Biology">Biology</option>
                                            <option value="Biotechnology">Biotechnology</option>
                                            <option value="Microbiology">Microbiology</option>
                                            <option value="Biochemistry">Biochemistry</option>
                                            <option value="Environmental Science">Environmental Science</option>
                                            <option value="Statistics">Statistics</option>
                                            <option value="Applied Mathematics">Applied Mathematics</option>
                                        </optgroup>
                                        
                                        <!-- Other Specializations -->
                                        <option value="Other">Other</option>
                                    </select>
                                </td>
                                <td><input type="text" class="form-control form-control-sm" name="percentage[]" placeholder="85%" required></td>
                                <td><button type="button" class="btn-remove-row" onclick="removeRow(this)"><i class="fas fa-trash"></i></button></td>
                            </tr>
                        </tbody>
                    </table>
                    <button type="button" class="btn-add-row" onclick="addEducationRow()">
                        <i class="fas fa-plus me-2"></i>Add More
                    </button>
                </div>
            </div>



            <!-- Document Upload Section -->
            <div class="form-section">
                <div class="section-header">
                    <div class="section-icon">
                        <i class="fas fa-file-upload"></i>
                    </div>
                    <div>
                        <h3 class="section-title">Document Uploads</h3>
                        <p class="section-subtitle">Upload required documents (JPG, JPEG, or PDF format)</p>
                    </div>
                </div>
                
                <!-- Mandatory Documents: Identity Proof -->
                <div class="document-category <?php echo courseDocumentIsRequired($required_documents, 'aadhar_card') ? 'mandatory' : 'optional'; ?>">
                    <h4 class="category-title">
                        <i class="fas fa-id-card"></i> Identity Proof
                        <?php if (courseDocumentIsRequired($required_documents, 'aadhar_card')): ?>
                        <span class="required-badge">Required</span>
                        <?php else: ?>
                        <span class="optional-badge">Optional</span>
                        <?php endif; ?>
                    </h4>
                    
                    <div class="form-group">
                        <label class="form-label">
                            Aadhar Card <?php echo courseDocumentRequiredMarkHtml($required_documents, 'aadhar_card'); ?>
                        </label>
                        <input type="file" 
                               name="aadhar_card" 
                               id="aadhar_card"
                               class="form-control" 
                               accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"
                               <?php echo courseDocumentRequiredAttr($required_documents, 'aadhar_card'); ?>
                               data-category="aadhar"
                               data-require-aadhar-card="1">
                        <div class="doc-check-status" aria-live="polite"></div>
                        <small class="text-muted">
                            <i class="fas fa-info-circle"></i> 
                            Aadhar card scan or photo (JPG, PNG, or PDF — max 5MB for images, 10MB for PDF). Must show Aadhaar / UIDAI text — marksheet or certificate is not accepted.
                            <?php echo courseDocumentIsRequired($required_documents, 'aadhar_card') ? ' <strong>Required.</strong>' : ' Optional for this course.'; ?>
                        </small>
                    </div>
                </div>
                
                <!-- Educational Qualifications -->
                <div class="document-category">
                    <h4 class="category-title">
                        <i class="fas fa-graduation-cap"></i> Educational Qualifications
                    </h4>

                    <div class="form-group mb-4">
                        <label class="form-label">
                            10th Certificate / Marksheet <?php echo courseDocumentRequiredMarkHtml($required_documents, 'tenth_marksheet'); ?>
                        </label>
                        <input type="file" 
                               name="tenth_marksheet" 
                               id="tenth_marksheet"
                               class="form-control" 
                               accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"
                               <?php echo courseDocumentRequiredAttr($required_documents, 'tenth_marksheet'); ?>
                               data-category="tenth"
                               data-require-marksheet="tenth">
                        <div class="doc-check-status" aria-live="polite"></div>
                        <small class="text-muted">
                            <i class="fas fa-info-circle"></i> 
                            Upload <strong>10th certificate</strong> or <strong>10th marksheet</strong> (JPG/PNG/PDF, max 5MB).
                            <?php echo courseDocumentIsRequired($required_documents, 'tenth_marksheet') ? ' <strong>Required.</strong>' : ' Optional for this course.'; ?>
                        </small>
                    </div>

                    <p class="text-muted mb-2" style="font-size: 0.9rem;">
                        <i class="fas fa-info-circle"></i> 12th documents:
                        <?php
                        $twelfth_req = courseDocumentIsRequired($required_documents, 'twelfth_certificate')
                            || courseDocumentIsRequired($required_documents, 'twelfth_marksheet');
                        echo $twelfth_req ? '<strong>as required below</strong>.' : '<strong>optional</strong> unless marked for this course.';
                        ?>
                    </p>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label class="form-label">12th Certificate / Diploma <?php echo courseDocumentRequiredMarkHtml($required_documents, 'twelfth_certificate'); ?></label>
                                <input type="file" 
                                       name="twelfth_certificate" 
                                       id="twelfth_certificate"
                                       class="form-control" 
                                       accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"
                                       <?php echo courseDocumentRequiredAttr($required_documents, 'twelfth_certificate'); ?>
                                       data-category="twelfth_certificate"
                                       data-require-marksheet="twelfth">
                                <div class="doc-check-status" aria-live="polite"></div>
                                <small class="text-muted">
                                    <i class="fas fa-info-circle"></i> 
                                    Upload <strong>12th certificate</strong> or <strong>diploma certificate</strong> (JPG/PNG/PDF).
                                    <?php echo courseDocumentIsRequired($required_documents, 'twelfth_certificate') ? ' <strong>Required.</strong>' : ' Optional.'; ?>
                                </small>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group">
                                <label class="form-label">12th Marksheet / Diploma <?php echo courseDocumentRequiredMarkHtml($required_documents, 'twelfth_marksheet'); ?></label>
                                <input type="file" 
                                       name="twelfth_marksheet" 
                                       id="twelfth_marksheet"
                                       class="form-control" 
                                       accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"
                                       <?php echo courseDocumentRequiredAttr($required_documents, 'twelfth_marksheet'); ?>
                                       data-category="twelfth"
                                       data-require-marksheet="twelfth">
                                <div class="doc-check-status" aria-live="polite"></div>
                                <small class="text-muted">
                                    <i class="fas fa-info-circle"></i> 
                                    Upload <strong>12th marksheet</strong> or <strong>diploma marksheet</strong> (JPG/PNG/PDF).
                                    <?php echo courseDocumentIsRequired($required_documents, 'twelfth_marksheet') ? ' <strong>Required.</strong>' : ' Optional.'; ?>
                                </small>
                            </div>
                        </div>
                    </div>
                </div>
                
                <!-- Optional Documents: Additional Documents -->
                <div class="document-category optional">
                    <h4 class="category-title">
                        <i class="fas fa-folder-plus"></i> Additional Documents
                        <span class="optional-badge">As required</span>
                    </h4>
                    
                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label class="form-label">Caste Certificate <?php echo courseDocumentRequiredMarkHtml($required_documents, 'caste_certificate'); ?></label>
                                <input type="file" 
                                       name="caste_certificate" 
                                       id="caste_certificate"
                                       class="form-control" 
                                       accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"
                                       <?php echo courseDocumentRequiredAttr($required_documents, 'caste_certificate'); ?>
                                       data-category="caste"
                                       data-require-certificate="caste">
                                <div class="doc-check-status" aria-live="polite"></div>
                                <small class="text-muted">
                                    <i class="fas fa-info-circle"></i> 
                                    Caste certificate (JPG/PNG/PDF). Auto-verified in photos and PDFs — wrong documents are rejected.
                                    <?php echo courseDocumentIsRequired($required_documents, 'caste_certificate') ? ' <strong>Required.</strong>' : ''; ?>
                                </small>
                            </div>
                        </div>
                        
                        <div class="col-md-6">
                            <div class="form-group">
                                <label class="form-label">Graduation Certificate <?php echo courseDocumentRequiredMarkHtml($required_documents, 'graduation_certificate'); ?></label>
                                <input type="file" 
                                       name="graduation_certificate" 
                                       id="graduation_certificate"
                                       class="form-control" 
                                       accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"
                                       <?php echo courseDocumentRequiredAttr($required_documents, 'graduation_certificate'); ?>
                                       data-category="graduation"
                                       data-require-certificate="graduation">
                                <div class="doc-check-status" aria-live="polite"></div>
                                <small class="text-muted">
                                    <i class="fas fa-info-circle"></i> 
                                    Graduation/degree certificate (JPG/PNG/PDF). Auto-verified in photos and PDFs.
                                    <?php echo courseDocumentIsRequired($required_documents, 'graduation_certificate') ? ' <strong>Required.</strong>' : ''; ?>
                                </small>
                            </div>
                        </div>
                    </div>

                    <?php
                    $course_requires_dge_docs = courseDocumentIsRequired($required_documents, 'bank_passbook')
                        || courseDocumentIsRequired($required_documents, 'income_certificate')
                        || courseDocumentIsRequired($required_documents, 'aadhaar_bank_seeding_proof');
                    if ($has_dge_scheme_option || $course_requires_dge_docs):
                    ?>
                    <div id="dgeProjectDocumentsBlock" class="mt-3" style="<?php echo $course_requires_dge_docs ? '' : 'display:none;'; ?>">
                        <div class="alert alert-info py-2 px-3 mb-3" style="font-size: 0.9rem;">
                            <i class="fas fa-info-circle"></i>
                            <strong><?php echo $course_requires_dge_docs ? 'Course required documents:' : 'DGE project registration:'; ?></strong>
                            upload bank passbook, latest income certificate, and Aadhaar bank seeding proof when marked required.
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label class="form-label">Bank Passbook <span class="dge-required-mark required-mark" style="<?php echo courseDocumentIsRequired($required_documents, 'bank_passbook') ? '' : 'display:none;'; ?>">*</span></label>
                                    <input type="file"
                                           name="bank_passbook"
                                           id="bank_passbook"
                                           class="form-control"
                                           accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"
                                           <?php echo courseDocumentRequiredAttr($required_documents, 'bank_passbook'); ?>
                                           data-category="bank_passbook">
                                    <div class="doc-check-status" aria-live="polite"></div>
                                    <small class="text-muted">
                                        <i class="fas fa-info-circle"></i>
                                        Bank passbook page linked to Aadhaar bank seeding (JPG/PNG/PDF).
                                    </small>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label class="form-label">Income Certificate <span class="dge-required-mark required-mark" style="<?php echo courseDocumentIsRequired($required_documents, 'income_certificate') ? '' : 'display:none;'; ?>">*</span></label>
                                    <input type="file"
                                           name="income_certificate"
                                           id="income_certificate"
                                           class="form-control"
                                           accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"
                                           <?php echo courseDocumentRequiredAttr($required_documents, 'income_certificate'); ?>
                                           data-category="income_certificate">
                                    <div class="doc-check-status" aria-live="polite"></div>
                                    <small class="text-muted">
                                        <i class="fas fa-info-circle"></i>
                                        Upload the <strong>latest income certificate</strong> (JPG/PNG/PDF). Required for DGE project — must match your Aadhaar bank seeding details.
                                    </small>
                                </div>
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Aadhaar Bank Seeding Proof <span class="dge-required-mark required-mark" style="<?php echo courseDocumentIsRequired($required_documents, 'aadhaar_bank_seeding_proof') ? '' : 'display:none;'; ?>">*</span></label>
                            <input type="file"
                                   name="aadhaar_bank_seeding_proof"
                                   id="aadhaar_bank_seeding_proof"
                                   class="form-control"
                                   accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"
                                   <?php echo courseDocumentRequiredAttr($required_documents, 'aadhaar_bank_seeding_proof'); ?>
                                   data-category="aadhaar_bank_seeding">
                            <div class="doc-check-status" aria-live="polite"></div>
                            <small class="text-muted">
                                <i class="fas fa-info-circle"></i>
                                Proof of Aadhaar linked with bank account (JPG/PNG/PDF).
                            </small>
                        </div>
                    </div>
                    <?php endif; ?>
                    
                    <div class="form-group">
                        <label class="form-label">Other Supporting Documents <?php echo courseDocumentRequiredMarkHtml($required_documents, 'other_documents'); ?></label>
                        <input type="file" 
                               name="other_documents" 
                               id="other_documents"
                               class="form-control" 
                               accept=".jpg,.jpeg,.png,.pdf"
                               <?php echo courseDocumentRequiredAttr($required_documents, 'other_documents'); ?>
                               data-category="other">
                        <small class="text-muted">
                            <i class="fas fa-info-circle"></i> 
                            Any additional supporting documents
                            <?php echo courseDocumentIsRequired($required_documents, 'other_documents') ? ' <strong>Required.</strong>' : ''; ?>
                        </small>
                    </div>
                </div>
                
                <!-- Other Required Documents -->
                <div class="document-category <?php echo (courseDocumentIsRequired($required_documents, 'passport_photo') || courseDocumentIsRequired($required_documents, 'signature')) ? 'mandatory' : 'optional'; ?>">
                    <h4 class="category-title">
                        <i class="fas fa-images"></i> Photo & Signature
                        <?php if (courseDocumentIsRequired($required_documents, 'passport_photo') || courseDocumentIsRequired($required_documents, 'signature')): ?>
                        <span class="required-badge">Required</span>
                        <?php else: ?>
                        <span class="optional-badge">Optional</span>
                        <?php endif; ?>
                    </h4>
                    
                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label class="form-label">Passport Photo <?php echo courseDocumentRequiredMarkHtml($required_documents, 'passport_photo'); ?></label>
                                <input type="file" class="form-control" name="passport_photo" id="passport_photo" accept="image/jpeg,image/png,image/jpg,application/pdf,.jpg,.jpeg,.png,.pdf" <?php echo courseDocumentRequiredAttr($required_documents, 'passport_photo'); ?> data-max-mb="5" data-require-face="1">
                                <div class="face-check-status" aria-live="polite"></div>
                                <small class="text-muted">
                                    <i class="fas fa-info-circle"></i> 
                                    Front-facing passport photo (JPG, PNG, or PDF — max 5MB for images, 10MB for PDF). Auto face check before submit.
                                </small>
                                <small class="text-muted d-block mt-1" style="color: #10b981;">
                                    <i class="fas fa-check-circle"></i> 
                                    Preview will appear after selecting file
                                </small>
                            </div>
                        </div>
                        
                        <div class="col-md-6">
                            <div class="form-group">
                                <label class="form-label">Signature <?php echo courseDocumentRequiredMarkHtml($required_documents, 'signature'); ?></label>
                                <input type="file" class="form-control" name="signature" id="signature" accept="image/jpeg,image/png,image/jpg,image/webp,application/pdf,.jpg,.jpeg,.png,.webp,.pdf" <?php echo courseDocumentRequiredAttr($required_documents, 'signature'); ?> data-max-mb="2" data-require-signature="1">
                                <div class="doc-check-status" aria-live="polite"></div>
                                <small class="text-muted">
                                    <i class="fas fa-info-circle"></i> 
                                    Handwritten signature on white paper (JPG, PNG, or PDF — max 2MB for images, 10MB for PDF). Wait for “Signature verified” before submitting.
                                </small>
                                <small class="text-muted d-block mt-1" style="color: #10b981;">
                                    <i class="fas fa-check-circle"></i> 
                                    Preview will appear after selecting file
                                </small>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Left Hand Thumb Impression -->
                <div class="document-category <?php echo courseDocumentIsRequired($required_documents, 'left_thumb_impression') ? 'mandatory' : 'optional'; ?>">
                    <h4 class="category-title">
                        <i class="fas fa-fingerprint"></i> Left Hand Thumb Impression
                        <?php if (courseDocumentIsRequired($required_documents, 'left_thumb_impression')): ?>
                        <span class="required-badge">Required</span>
                        <?php else: ?>
                        <span class="required-badge" style="background: #3b82f6;">Optional</span>
                        <?php endif; ?>
                    </h4>

                    <div class="form-group">
                        <label class="form-label">Thumb Impression <?php echo courseDocumentRequiredMarkHtml($required_documents, 'left_thumb_impression'); ?></label>
                        <input type="file" class="form-control" name="left_thumb_impression" id="left_thumb_impression"
                               accept="image/jpeg,image/png,image/jpg,application/pdf,.jpg,.jpeg,.png,.pdf" <?php echo courseDocumentRequiredAttr($required_documents, 'left_thumb_impression'); ?> data-max-mb="2" data-require-thumb="1">
                        <div class="doc-check-status" aria-live="polite"></div>
                        <small class="text-muted">
                            <i class="fas fa-info-circle"></i>
                            If available, upload a clear left hand thumb impression on plain white paper (JPG, PNG, or PDF — max 2MB for images, 10MB for PDF).
                            Passbook, Aadhar, marksheet, or other documents are <strong>not accepted</strong> here.
                        </small>
                        <small class="text-muted d-block mt-1" style="color: #10b981;">
                            <i class="fas fa-check-circle"></i>
                            Press thumb on white paper with ink/pad — wait for the green verified message before submitting.
                        </small>
                    </div>
                </div>
            </div>
        </div>

        <!-- Submit Button -->
        <!-- Navigation Buttons -->
        <div class="form-navigation text-center mb-5">
            <button type="button" class="btn-nav btn-previous" id="prevBtn" style="display: none;">
                <i class="fas fa-arrow-left me-2"></i>Previous
            </button>
            <button type="button" class="btn-nav btn-next" id="nextBtn">
                Next<i class="fas fa-arrow-right ms-2"></i>
            </button>
            <button type="submit" class="btn-register" id="submitBtn" style="display: none;">
                <i class="fas fa-paper-plane me-2"></i>Submit Registration
            </button>
        </div>
    </form>
</div>

<!-- FOOTER - MATCHING INDEX.PHP -->
<footer class="pt-5" style="background-color: #1a202c; color: #cbd5e0; font-size: 0.95rem;">
    <div class="container pb-4">
        <div class="row gy-4">
            <div class="col-lg-4 col-md-6">
                <h5 style="color: #fff; font-weight: 600; margin-bottom: 1.5rem; position: relative;">
                    Important Links
                </h5>
                <ul class="list-unstyled">
                    <li><a href="https://india.gov.in/" target="_blank" style="color: #cbd5e0; text-decoration: none; display: block; margin-bottom: 8px;"><i class="fas fa-chevron-right me-2 small"></i>National Portal of India</a></li>
                    <li><a href="https://www.mygov.in/" target="_blank" style="color: #cbd5e0; text-decoration: none; display: block; margin-bottom: 8px;"><i class="fas fa-chevron-right me-2 small"></i>MyGov</a></li>
                    <li><a href="https://rtionline.gov.in/" target="_blank" style="color: #cbd5e0; text-decoration: none; display: block; margin-bottom: 8px;"><i class="fas fa-chevron-right me-2 small"></i>RTI Online</a></li>
                    <li><a href="http://meity.gov.in/" target="_blank" style="color: #cbd5e0; text-decoration: none; display: block; margin-bottom: 8px;"><i class="fas fa-chevron-right me-2 small"></i>MeitY</a></li>
                    <li><a href="https://www.nielit.gov.in/" target="_blank" style="color: #cbd5e0; text-decoration: none; display: block; margin-bottom: 8px;"><i class="fas fa-chevron-right me-2 small"></i>NIELIT HQ</a></li>
                </ul>
            </div>

            <div class="col-lg-4 col-md-6">
                <h5 style="color: #fff; font-weight: 600; margin-bottom: 1.5rem;">Quick Explore</h5>
                <ul class="list-unstyled">
                    <li><a href="<?php echo APP_URL; ?>/index.php" style="color: #cbd5e0; text-decoration: none; display: block; margin-bottom: 8px;"><i class="fas fa-chevron-right me-2 small"></i>Home</a></li>
                    <li><a href="<?php echo APP_URL; ?>/public/courses.php" style="color: #cbd5e0; text-decoration: none; display: block; margin-bottom: 8px;"><i class="fas fa-chevron-right me-2 small"></i>Courses</a></li>
                    <li><a href="<?php echo APP_URL; ?>/student/login.php" style="color: #cbd5e0; text-decoration: none; display: block; margin-bottom: 8px;"><i class="fas fa-chevron-right me-2 small"></i>Student Portal</a></li>
                    <li><a href="<?php echo APP_URL; ?>/public/contact.php" style="color: #cbd5e0; text-decoration: none; display: block; margin-bottom: 8px;"><i class="fas fa-chevron-right me-2 small"></i>Contact Us</a></li>
                </ul>
            </div>

            <div class="col-lg-4 col-md-12">
                <h5 style="color: #fff; font-weight: 600; margin-bottom: 1.5rem;">Contact Info</h5>
                <p class="small text-muted mb-3"><?php echo htmlspecialchars(INSTITUTE_NAME_EN); ?></p>
                <ul class="list-unstyled">
                    <li class="mb-2"><i class="fas fa-phone-alt me-2 text-warning"></i> 0674-2960354</li>
                    <li class="mb-2"><i class="fas fa-envelope me-2 text-warning"></i> dir-bbsr@nielit.gov.in</li>
                    <li class="mb-2"><i class="fas fa-clock me-2 text-warning"></i> Mon-Fri: 09:00 AM – 5:30 PM</li>
                </ul>
            </div>
        </div>
    </div>

    <div class="copyright-bar text-center text-muted small" style="background-color: #111827; padding: 15px 0; border-top: 1px solid #2d3748;">
        <div class="container">
            <div class="row">
                <div class="col-md-6 text-md-start">
                    © <?php echo date('Y'); ?> NIELIT Bhubaneswar. All Rights Reserved.
                </div>
                <div class="col-md-6 text-md-end">
                    Designed & Developed by NIELIT Bhubaneswar IT Team
                </div>
            </div>
            <?php if (isset($conn) && $conn instanceof mysqli): ?>
            <div class="mt-2" style="font-size: 0.78rem; opacity: 0.75;">
                <?php renderVisitorCountFooter($conn); ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?php echo APP_URL; ?>/assets/js/toast-notifications.js"></script>
<script src="<?php echo APP_URL; ?>/assets/js/registration-ai-config.js?v=<?php echo is_file(__DIR__ . '/../assets/js/registration-ai-config.js') ? filemtime(__DIR__ . '/../assets/js/registration-ai-config.js') : time(); ?>"></script>
<script src="<?php echo APP_URL; ?>/assets/js/registration-ai-loader.js?v=<?php echo is_file(__DIR__ . '/../assets/js/registration-ai-loader.js') ? filemtime(__DIR__ . '/../assets/js/registration-ai-loader.js') : time(); ?>"></script>
<script src="<?php echo APP_URL; ?>/assets/js/registration-skeleton.js?v=<?php echo is_file(__DIR__ . '/../assets/js/registration-skeleton.js') ? filemtime(__DIR__ . '/../assets/js/registration-skeleton.js') : time(); ?>"></script>
<script src="<?php echo APP_URL; ?>/assets/js/registration-pdf-ocr.js?v=<?php echo is_file(__DIR__ . '/../assets/js/registration-pdf-ocr.js') ? filemtime(__DIR__ . '/../assets/js/registration-pdf-ocr.js') : time(); ?>"></script>
<script src="<?php echo APP_URL; ?>/assets/js/workshop-passport-photo-check.js?v=<?php echo is_file(__DIR__ . '/../assets/js/workshop-passport-photo-check.js') ? filemtime(__DIR__ . '/../assets/js/workshop-passport-photo-check.js') : time(); ?>"></script>
<script src="<?php echo APP_URL; ?>/assets/js/workshop-aadhar-card-check.js?v=<?php echo is_file(__DIR__ . '/../assets/js/workshop-aadhar-card-check.js') ? filemtime(__DIR__ . '/../assets/js/workshop-aadhar-card-check.js') : time(); ?>"></script>
<script src="<?php echo APP_URL; ?>/assets/js/registration-marksheet-check.js?v=<?php echo is_file(__DIR__ . '/../assets/js/registration-marksheet-check.js') ? filemtime(__DIR__ . '/../assets/js/registration-marksheet-check.js') : time(); ?>"></script>
<script src="<?php echo APP_URL; ?>/assets/js/registration-signature-check.js?v=<?php echo is_file(__DIR__ . '/../assets/js/registration-signature-check.js') ? filemtime(__DIR__ . '/../assets/js/registration-signature-check.js') : time(); ?>"></script>
<script src="<?php echo APP_URL; ?>/assets/js/registration-thumb-check.js?v=<?php echo is_file(__DIR__ . '/../assets/js/registration-thumb-check.js') ? filemtime(__DIR__ . '/../assets/js/registration-thumb-check.js') : time(); ?>"></script>
<script src="<?php echo APP_URL; ?>/assets/js/registration-certificate-check.js?v=<?php echo is_file(__DIR__ . '/../assets/js/registration-certificate-check.js') ? filemtime(__DIR__ . '/../assets/js/registration-certificate-check.js') : time(); ?>"></script>
<script src="<?php echo APP_URL; ?>/assets/js/registration-document-checks.js?v=<?php echo is_file(__DIR__ . '/../assets/js/registration-document-checks.js') ? filemtime(__DIR__ . '/../assets/js/registration-document-checks.js') : time(); ?>"></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
// ===== MULTI-STEP FORM NAVIGATION =====
let currentStep = 1;
const totalSteps = 3;
const tokenInputEarly = document.querySelector('[name="registration_token"]');
const registrationDraftKey = 'reg_draft_' + (tokenInputEarly ? tokenInputEarly.value : 'default');

function hasMeaningfulDraftValue(value) {
    if (value === null || value === undefined) {
        return false;
    }
    if (typeof value === 'string') {
        return value.trim() !== '';
    }
    if (Array.isArray(value)) {
        return value.some(function (item) {
            return hasMeaningfulDraftValue(item);
        });
    }
    return true;
}

function persistRegistrationStep(step) {
    try {
        const raw = localStorage.getItem(registrationDraftKey);
        const draft = raw ? JSON.parse(raw) : {};
        draft.__currentStep = step;
        localStorage.setItem(registrationDraftKey, JSON.stringify(draft));
    } catch (e) {}
}

function resolveRestoreTargetStep(savedData, missingFields, fieldStepMap) {
    let targetStep = 1;

    missingFields.forEach(function (fieldName) {
        const step = fieldStepMap[fieldName] || 1;
        if (step > targetStep) {
            targetStep = step;
        }
    });

    if (missingFields.length > 0) {
        return targetStep;
    }

    const savedStep = savedData && savedData.__currentStep;
    if (typeof savedStep === 'number' && savedStep >= 1 && savedStep <= totalSteps &&
        hasMeaningfulDraftValue(savedData.name)) {
        return savedStep;
    }

    Object.keys(savedData || {}).forEach(function (key) {
        if (key.indexOf('__') === 0) {
            return;
        }
        const step = fieldStepMap[key];
        if (step && hasMeaningfulDraftValue(savedData[key]) && step > targetStep) {
            targetStep = step;
        }
    });

    return targetStep;
}

window.getRegistrationCurrentStep = function () {
    return currentStep;
};

function preloadDocumentChecks(showSkeleton) {
    if (typeof RegistrationAiLoader === 'undefined') {
        return Promise.resolve();
    }
    if (showSkeleton && typeof RegistrationSkeleton !== 'undefined') {
        RegistrationSkeleton.bindAiLoaderEvents('regAiPreloadSkeleton');
        return RegistrationSkeleton.trackPreload('regAiPreloadSkeleton');
    }
    return RegistrationAiLoader.preload();
}

function showStep(step) {
    step = Math.max(1, Math.min(totalSteps, parseInt(step, 10) || 1));
    currentStep = step;

    for (let i = 1; i <= totalSteps; i++) {
        const section = document.getElementById('level' + i);
        if (section) {
            section.style.display = (i === step) ? 'block' : 'none';
        }
    }

    var currentSection = document.getElementById('level' + step);
    if (currentSection) {
        currentSection.style.visibility = 'visible';
        currentSection.style.opacity = '1';
        currentSection.querySelectorAll('.form-section').forEach(function (section) {
            if (section.getAttribute('data-reg-hidden') === '1') {
                section.style.display = 'none';
                return;
            }
            section.style.display = 'block';
            section.style.visibility = 'visible';
            section.style.opacity = '1';
        });
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    if (step >= 2) {
        preloadDocumentChecks(false);
    }
    if (step === 3 && typeof RegistrationAiLoader !== 'undefined' && !RegistrationAiLoader.isReady()) {
        preloadDocumentChecks(true);
    }

    document.querySelectorAll('.progress-step').forEach(function (stepEl, index) {
        if (index < step) {
            stepEl.classList.add('completed');
            stepEl.classList.remove('active');
        } else if (index === step - 1) {
            stepEl.classList.add('active');
            stepEl.classList.remove('completed');
        } else {
            stepEl.classList.remove('active', 'completed');
        }
    });

    var progressLine = document.getElementById('progressLine');
    if (progressLine) {
        progressLine.style.width = (((step - 1) / (totalSteps - 1)) * 100) + '%';
    }

    var prevBtn = document.getElementById('prevBtn');
    var nextBtn = document.getElementById('nextBtn');
    var submitBtn = document.getElementById('submitBtn');

    if (prevBtn && nextBtn && submitBtn) {
        if (step === 1) {
            prevBtn.style.display = 'none';
            nextBtn.style.display = 'inline-flex';
            submitBtn.style.display = 'none';
        } else if (step === totalSteps) {
            prevBtn.style.display = 'inline-flex';
            nextBtn.style.display = 'none';
            submitBtn.style.display = 'inline-flex';
        } else {
            prevBtn.style.display = 'inline-flex';
            nextBtn.style.display = 'inline-flex';
            submitBtn.style.display = 'none';
        }
    }

    persistRegistrationStep(step);
}
window.showRegistrationStep = showStep;

function validateRegistrationStep(step) {
    const section = document.getElementById('level' + step);
    if (!section) {
        return { valid: true };
    }

    const fields = section.querySelectorAll('input[required], select[required], textarea[required]');
    let firstInvalid = null;

    fields.forEach(function (field) {
        field.classList.remove('is-invalid');
    });

    fields.forEach(function (field) {
        if (field.type === 'file' || field.type === 'hidden') {
            return;
        }

        let isEmpty = false;
        if (field.type === 'radio') {
            isEmpty = !section.querySelector('input[name="' + field.name + '"]:checked');
        } else {
            isEmpty = !String(field.value || '').trim();
        }

        if (isEmpty) {
            field.classList.add('is-invalid');
            if (!firstInvalid) {
                firstInvalid = field;
            }
            return;
        }

        if (typeof validateField === 'function' && validateField(field) === false) {
            field.classList.add('is-invalid');
            if (!firstInvalid) {
                firstInvalid = field;
            }
        }
    });

    if (firstInvalid) {
        const prettyName = (firstInvalid.name || 'field').replace(/_/g, ' ');
        return {
            valid: false,
            field: firstInvalid,
            message: 'Please complete all required fields on this step before continuing (missing: ' + prettyName + ').'
        };
    }

    return { valid: true };
}

var nextBtn = document.getElementById('nextBtn');
if (nextBtn) {
    nextBtn.addEventListener('click', function (e) {
        e.preventDefault();
        if (currentStep >= totalSteps) {
            return;
        }

        const validation = validateRegistrationStep(currentStep);
        if (!validation.valid) {
            if (typeof toast !== 'undefined' && toast.error) {
                toast.error(validation.message);
            } else {
                alert(validation.message);
            }
            if (validation.field) {
                validation.field.scrollIntoView({ behavior: 'smooth', block: 'center' });
                if (typeof validation.field.focus === 'function') {
                    validation.field.focus();
                }
            }
            return;
        }

        currentStep++;
        showStep(currentStep);
    });
}

var prevBtn = document.getElementById('prevBtn');
if (prevBtn) {
    prevBtn.addEventListener('click', function (e) {
        e.preventDefault();
        if (currentStep > 1) {
            currentStep--;
            showStep(currentStep);
        }
    });
}

window.applyLongRegistrationForm = function () {
    var config = <?php echo json_encode(registrationFormLongConfig($conn, $course_details), JSON_UNESCAPED_UNICODE); ?> || null;
    var form = document.getElementById('registrationForm');
    if (!config || !form) {
        return;
    }
    var skipOptions = { state: true, city: true };

    function escapeHtml(value) {
        return String(value).replace(/[&<>"']/g, function (ch) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch];
        });
    }

    function disableField(field) {
        field.removeAttribute('required');
        field.disabled = true;
    }

    (config.fields || []).forEach(function (item) {
        if (item.key === 'education' || item.key === 'college_name') {
            var anchor = item.key === 'education'
                ? document.getElementById('educationTable')
                : form.querySelector('[name="college_name"]');
            var section = anchor ? anchor.closest('.form-section') : null;
            if (item.key === 'college_name' && anchor) {
                var collegeWrap = anchor.closest('.mb-3') || anchor.closest('.col-md-12') || anchor.parentElement;
                if (!item.active && collegeWrap) {
                    collegeWrap.style.display = 'none';
                    disableField(anchor);
                }
            }
            if (item.key === 'education' && section && !item.active) {
                section.setAttribute('data-reg-hidden', '1');
                section.style.display = 'none';
                section.querySelectorAll('input, select, textarea').forEach(disableField);
            } else if (item.key === 'education' && section && item.active && !item.required) {
                section.querySelectorAll('[required]').forEach(function (field) {
                    field.removeAttribute('required');
                });
            }
            return;
        }
        var field = form.querySelector('[name="' + item.key + '"]');
        if (!field) {
            return;
        }
        var wrap = field.closest('.mb-3') || field.parentElement;
        if (!item.active) {
            if (wrap) {
                wrap.style.display = 'none';
            }
            disableField(field);
            return;
        }
        if (item.required) {
            field.setAttribute('required', 'required');
        } else {
            field.removeAttribute('required');
        }
        if (item.placeholder) {
            field.setAttribute('placeholder', item.placeholder);
        }
        if (wrap) {
            var label = wrap.querySelector('.form-label');
            if (label && item.label) {
                label.innerHTML = escapeHtml(item.label) + (item.required ? ' <span class="required-mark">*</span>' : '');
            }
            if (item.help) {
                var hint = wrap.querySelector('.reg-custom-help');
                if (!hint) {
                    hint = document.createElement('small');
                    hint.className = 'text-muted reg-custom-help d-block';
                    wrap.appendChild(hint);
                }
                hint.textContent = item.help;
            }
        }
        if (field.tagName === 'SELECT' && item.options && item.options.length && !skipOptions[item.key]) {
            var current = field.value;
            var blank = field.querySelector('option[value=""]');
            field.innerHTML = '';
            var empty = document.createElement('option');
            empty.value = '';
            empty.textContent = blank ? blank.textContent : 'Select';
            field.appendChild(empty);
            item.options.forEach(function (option) {
                var node = document.createElement('option');
                node.value = option;
                node.textContent = option;
                if (option === current) {
                    node.selected = true;
                }
                field.appendChild(node);
            });
        }
    });

    var extra = document.getElementById('longFormExtraQuestions');
    if (extra && config.custom && config.custom.length) {
        var html = '<div class="form-section"><div class="section-header"><div class="section-icon"><i class="fas fa-plus"></i></div><div><h3 class="section-title">Additional questions</h3><p class="section-subtitle">Added for this programme</p></div></div><div class="row">';
        config.custom.forEach(function (item) {
            var required = item.required ? ' required' : '';
            var mark = item.required ? ' <span class="required-mark">*</span>' : '';
            html += '<div class="col-md-6 mb-3"><label class="form-label">' + escapeHtml(item.label) + mark + '</label>';
            if (item.type === 'textarea') {
                html += '<textarea class="form-control" name="' + escapeHtml(item.key) + '" rows="2"' + required + '></textarea>';
            } else if (item.type === 'select') {
                html += '<select class="form-select" name="' + escapeHtml(item.key) + '"' + required + '><option value="">Select</option>';
                (item.options || []).forEach(function (option) {
                    html += '<option value="' + escapeHtml(option) + '">' + escapeHtml(option) + '</option>';
                });
                html += '</select>';
            } else {
                var inputType = ['email', 'tel', 'date', 'number'].indexOf(item.type) >= 0 ? item.type : 'text';
                html += '<input class="form-control" type="' + inputType + '" name="' + escapeHtml(item.key) + '" placeholder="' + escapeHtml(item.placeholder || '') + '"' + required + '>';
            }
            if (item.help) {
                html += '<small class="text-muted d-block">' + escapeHtml(item.help) + '</small>';
            }
            html += '</div>';
        });
        html += '</div></div>';
        extra.innerHTML = html;
    }
};
window.applyLongRegistrationForm();
showStep(1);

const REGISTRATION_DGE_SCHEME_IDS = <?php echo json_encode(array_values($dge_scheme_ids), JSON_UNESCAPED_UNICODE); ?>;

window.registrationIsDgeSchemeSelected = function registrationIsDgeSchemeSelected() {
    const form = document.getElementById('registrationForm');
    if (!form) {
        return false;
    }
    const schemeEl = form.querySelector('[name="scheme_id"]');
    if (!schemeEl) {
        return false;
    }
    if (schemeEl.tagName === 'SELECT') {
        const opt = schemeEl.options[schemeEl.selectedIndex];
        return !!(opt && opt.dataset.isDge === '1');
    }
    return schemeEl.dataset.isDge === '1';
};

function syncDgeDocumentRequirements() {
    const isDge = registrationIsDgeSchemeSelected();
    const block = document.getElementById('dgeProjectDocumentsBlock');
    if (block) {
        block.style.display = isDge ? 'block' : 'none';
    }
    document.querySelectorAll('.dge-required-mark').forEach(function(mark) {
        mark.style.display = isDge ? 'inline' : 'none';
    });
    ['bank_passbook', 'income_certificate', 'aadhaar_bank_seeding_proof'].forEach(function(name) {
        const input = document.querySelector('[name="' + name + '"]');
        if (!input) {
            return;
        }
        if (isDge) {
            input.setAttribute('required', 'required');
        } else {
            input.removeAttribute('required');
        }
    });
}

syncDgeDocumentRequirements();
const registrationSchemeField = document.querySelector('[name="scheme_id"]');
if (registrationSchemeField && registrationSchemeField.tagName === 'SELECT') {
    registrationSchemeField.addEventListener('change', syncDgeDocumentRequirements);
}

if (typeof RegistrationSkeleton !== 'undefined') {
    RegistrationSkeleton.bindAiLoaderEvents('regAiPreloadSkeleton');
}

(function restoreRegistrationAfterErrors() {
    const registrationFieldStepMap = {
        name: 1, father_name: 1, mother_name: 1, dob: 1, gender: 1, marital_status: 1, scheme_id: 1,
        mobile: 2, email: 2, aadhar: 2, nationality: 2, religion: 2, category: 2, position: 2,
        address: 2, state: 2, city: 2, pincode: 2, pwd_status: 2, college_name: 2, apaar_id: 2,
        utr_number: 3, payment_date: 3, payment_receipt: 3, passport_photo: 3, signature: 3,
        left_thumb_impression: 3, aadhar_card: 3, tenth_marksheet: 3, twelfth_certificate: 3, twelfth_marksheet: 3,
        graduation_certificate: 3, caste_certificate: 3, other_documents: 3,
        bank_passbook: 3, income_certificate: 3, aadhaar_bank_seeding_proof: 3
    };

    const sessionData = <?php echo json_encode($registrationFormData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
    const missingFields = <?php echo json_encode(array_values($registrationMissingFields), JSON_UNESCAPED_UNICODE); ?>;
    const draftKey = registrationDraftKey;

    function loadDraft() {
        try {
            const raw = localStorage.getItem(draftKey);
            return raw ? JSON.parse(raw) : null;
        } catch (e) {
            return null;
        }
    }

    function saveDraft(data) {
        try {
            localStorage.setItem(draftKey, JSON.stringify(data));
        } catch (e) {}
    }

    window.clearRegistrationDraft = function() {
        try {
            localStorage.removeItem(draftKey);
        } catch (e) {}
    };

    let savedData = (sessionData && Object.keys(sessionData).length > 0) ? sessionData : (loadDraft() || {});
    if ((!savedData || Object.keys(savedData).length === 0) && missingFields.length === 0) {
        return;
    }

    const form = document.getElementById('registrationForm');
    if (!form) return;

    function setFieldValue(field, value) {
        if (field.type === 'file') {
            return;
        }
        if (field.type === 'radio') {
            field.checked = (field.value === value);
            return;
        }
        if (field.type === 'checkbox') {
            field.checked = Array.isArray(value)
                ? value.indexOf(field.value) !== -1
                : field.value === value || value === 'on' || value === '1';
            return;
        }
        field.value = value;
    }

    function restoreEducationRows(data) {
        const examPassed = data.exam_passed;
        if (!Array.isArray(examPassed) || examPassed.length <= 1) {
            return;
        }
        const table = document.getElementById('educationTable');
        if (!table) return;
        const tbody = table.getElementsByTagName('tbody')[0];
        while (tbody.rows.length < examPassed.length && typeof addEducationRow === 'function') {
            addEducationRow();
        }
    }

    restoreEducationRows(savedData);

    Object.keys(savedData).forEach(function(key) {
        const value = savedData[key];
        const fields = form.querySelectorAll('[name="' + key + '"], [name="' + key + '[]"]');
        if (!fields.length) return;

        if (Array.isArray(value)) {
            fields.forEach(function(field, index) {
                if (value[index] !== undefined && value[index] !== null) {
                    setFieldValue(field, value[index]);
                }
            });
            return;
        }

        fields.forEach(function(field) {
            setFieldValue(field, value);
        });
    });

    const examPassedFields = form.querySelectorAll('select[name="exam_passed[]"]');
    examPassedFields.forEach(function(selectEl) {
        if (selectEl.value && typeof updateExamName === 'function') {
            updateExamName(selectEl);
            const row = selectEl.closest('tr');
            if (!row) return;
            const examNameSelect = row.querySelector('select[name="exam_name[]"]');
            const savedNames = savedData.exam_name;
            const rowIndex = Array.prototype.indexOf.call(examPassedFields, selectEl);
            if (examNameSelect && Array.isArray(savedNames) && savedNames[rowIndex]) {
                examNameSelect.value = savedNames[rowIndex];
                if (typeof handleExamNameOther === 'function') {
                    handleExamNameOther(examNameSelect);
                }
            }
            const streamSelect = row.querySelector('select[name="stream[]"]');
            const savedStreams = savedData.stream;
            if (streamSelect && Array.isArray(savedStreams) && savedStreams[rowIndex]) {
                streamSelect.value = savedStreams[rowIndex];
                if (typeof handleStreamOther === 'function') {
                    handleStreamOther(streamSelect);
                }
            }
        }
    });

    if (savedData.dob && typeof calculateAge === 'function') {
        calculateAge();
    }

    if (savedData.state) {
        const stateSelect = document.getElementById('state');
        if (stateSelect) {
            stateSelect.value = savedData.state;
            stateSelect.dispatchEvent(new Event('change'));
            if (savedData.city) {
                setTimeout(function() {
                    const citySelect = document.getElementById('city');
                    if (citySelect) {
                        citySelect.value = savedData.city;
                        citySelect.disabled = false;
                    }
                }, 400);
            }
        }
    }

    missingFields.forEach(function(fieldName) {
        const field = form.querySelector('[name="' + fieldName + '"]');
        if (!field) return;
        field.classList.add('is-invalid');
        const label = form.querySelector('label[for="' + field.id + '"]') ||
            (field.closest('.form-group') && field.closest('.form-group').querySelector('.form-label')) ||
            (field.closest('.mb-3') && field.closest('.mb-3').querySelector('.form-label'));
        if (label) {
            label.classList.add('invalid-field-label');
        }
        if (field.type === 'file' && missingFields.indexOf(fieldName) !== -1) {
            const errMsg = <?php echo json_encode($registrationErrors, JSON_UNESCAPED_UNICODE); ?>.find(function(msg) {
                return msg.toLowerCase().indexOf(fieldName.replace(/_/g, ' ')) !== -1 ||
                    (fieldName === 'left_thumb_impression' && msg.toLowerCase().indexOf('thumb') !== -1);
            });
            if (errMsg && typeof displayFileError === 'function') {
                displayFileError(field, errMsg.replace(/^[^:]+:\s*/, ''));
            }
        }
    });

    let targetStep = resolveRestoreTargetStep(savedData, missingFields, registrationFieldStepMap);

    if (targetStep > 1) {
        showStep(targetStep);
    }

    savedData.__currentStep = currentStep;
    saveDraft(savedData);

    if (typeof updateProgress === 'function') {
        setTimeout(updateProgress, 600);
    }

    const summary = document.getElementById('registrationErrorSummary');
    if (summary) {
        summary.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    if (missingFields.length) {
        const firstMissing = form.querySelector('[name="' + missingFields[0] + '"]');
        if (firstMissing) {
            setTimeout(function() {
                firstMissing.scrollIntoView({ behavior: 'smooth', block: 'center' });
                if (typeof firstMissing.focus === 'function' && firstMissing.type !== 'file') {
                    firstMissing.focus();
                }
            }, 500);
        }
    }
})();

(function initRegistrationDraftAutosave() {
    const form = document.getElementById('registrationForm');
    if (!form) return;

    const draftKey = registrationDraftKey;
    let draftTimer = null;

    if (typeof window.clearRegistrationDraft !== 'function') {
        window.clearRegistrationDraft = function() {
            try {
                localStorage.removeItem(draftKey);
            } catch (e) {}
        };
    }

    form.addEventListener('input', function() {
        clearTimeout(draftTimer);
        draftTimer = setTimeout(function() {
            const draft = { __currentStep: currentStep };
            const formData = new FormData(form);
            formData.forEach(function(val, key) {
                if (val instanceof File) return;
                if (typeof val === 'string' && val.trim() === '') return;
                const plainKey = key.endsWith('[]') ? key.slice(0, -2) : key;
                if (key.endsWith('[]')) {
                    if (!draft[plainKey]) draft[plainKey] = [];
                    draft[plainKey].push(val);
                } else {
                    draft[key] = val;
                }
            });
            Object.keys(draft).forEach(function (key) {
                if (key === '__currentStep') return;
                if (Array.isArray(draft[key]) && !draft[key].some(hasMeaningfulDraftValue)) {
                    delete draft[key];
                }
            });
            try {
                localStorage.setItem(draftKey, JSON.stringify(draft));
            } catch (e) {}
        }, 400);
    });
})();

}); // End DOMContentLoaded

function fileUploadIsVerified(input) {
    if (!input || input.type !== 'file' || !input.files || !input.files.length) {
        return false;
    }
    if (input.dataset.requireFace === '1') {
        return input.dataset.faceValid === '1';
    }
    if (input.dataset.requireAadharCard === '1') {
        return input.dataset.cardValid === '1';
    }
    if (input.dataset.requireMarksheet) {
        return input.dataset.marksheetValid === '1';
    }
    if (input.dataset.requireSignature === '1') {
        return input.dataset.signatureValid === '1';
    }
    if (input.dataset.requireCertificate) {
        return input.dataset.certificateValid === '1';
    }
    if (input.dataset.requireThumb === '1') {
        return input.dataset.thumbValid === '1';
    }
    return true;
}

// ===== PROGRESS INDICATOR LOGIC =====
function updateProgress() {
    const sections = document.querySelectorAll('.registration-level-section');
    const steps = document.querySelectorAll('.progress-step');
    const activeStep = typeof window.getRegistrationCurrentStep === 'function'
        ? window.getRegistrationCurrentStep()
        : 1;

    sections.forEach((section, index) => {
        const inputs = section.querySelectorAll('input[required], select[required], textarea[required]');
        let filledInputs = 0;

        inputs.forEach(input => {
            if (input.type === 'file') {
                if (fileUploadIsVerified(input)) {
                    filledInputs++;
                }
            } else if (input.value.trim() !== '') {
                filledInputs++;
            }
        });

        const progress = inputs.length > 0 ? (filledInputs / inputs.length) : 0;
        const stepEl = steps[index];
        if (!stepEl) return;

        if (progress === 1 && index + 1 < activeStep) {
            stepEl.classList.add('completed');
        } else if (index + 1 < activeStep) {
            stepEl.classList.remove('completed');
        }
    });
}

// Update progress on input change
document.querySelectorAll('input, select, textarea').forEach(element => {
    element.addEventListener('input', updateProgress);
    element.addEventListener('change', updateProgress);
});

// Initialize year dropdowns and exam name functionality
document.addEventListener('DOMContentLoaded', function() {
    // Populate year dropdowns
    const currentYear = new Date().getFullYear();
    const yearSelects = document.querySelectorAll('select[name="year_of_passing[]"]');
    yearSelects.forEach(select => {
        // Skip if already populated
        if (select.children.length > 1) return;
        
        for (let year = currentYear + 1; year >= 1990; year--) {
            const option = document.createElement('option');
            option.value = year;
            option.textContent = year;
            select.appendChild(option);
        }
    });
    
    // Add change listeners to existing exam passed selects
    const examPassedSelects = document.querySelectorAll('select[name="exam_passed[]"]');
    examPassedSelects.forEach(select => {
        select.addEventListener('change', function() {
            updateExamName(this);
        });
    });
    
    // Add change listeners to existing exam name selects
    const examNameSelects = document.querySelectorAll('select[name="exam_name[]"]');
    examNameSelects.forEach(select => {
        select.addEventListener('change', function() {
            handleExamNameOther(this);
        });
    });
    
    // Add change listeners to existing stream selects
    const streamSelects = document.querySelectorAll('select[name="stream[]"]');
    streamSelects.forEach(select => {
        select.addEventListener('change', function() {
            handleStreamOther(this);
        });
    });
});

// Initial progress check
setTimeout(updateProgress, 500);

// ===== REAL-TIME VALIDATION =====
function validateField(field) {
    const value = field.value.trim();
    const type = field.type;
    const name = field.name;
    
    // Remove previous validation classes
    field.classList.remove('is-valid', 'is-invalid');
    
    // Skip if empty and not required
    if (value === '' && !field.hasAttribute('required')) {
        return;
    }
    
    let isValid = true;
    
    // Email validation
    if (type === 'email' || name === 'email') {
        isValid = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value);
    }
    
    // Mobile validation
    if (name === 'mobile') {
        isValid = /^[0-9]{10}$/.test(value);
    }
    
    // Aadhar validation
    if (name === 'aadhar') {
        isValid = /^[0-9]{12}$/.test(value);
    }
    
    // Pincode validation
    if (name === 'pincode') {
        isValid = /^[0-9]{6}$/.test(value);
    }
    
    // Required field validation
    if (field.hasAttribute('required') && value === '') {
        isValid = false;
    }
    
    // Apply validation class
    if (value !== '') {
        field.classList.add(isValid ? 'is-valid' : 'is-invalid');
    }
    
    return isValid;
}

// Add real-time validation to all inputs
document.querySelectorAll('input:not([type="file"]), select, textarea').forEach(field => {
    field.addEventListener('blur', function() {
        validateField(this);
        updateProgress();
    });
    
    field.addEventListener('input', function() {
        if (this.classList.contains('is-invalid') || this.classList.contains('is-valid')) {
            validateField(this);
        }
    });
});

// ===== DOCUMENT UPLOAD VALIDATION =====
function validateIdentityImage(inputElement, maxMb) {
    const file = inputElement.files[0];
    if (!file) {
        if (!inputElement.hasAttribute('required')) {
            return { valid: true };
        }
        return { valid: false, message: 'Please select a file to upload' };
    }

    const fileName = file.name.toLowerCase();
    const fileExtension = fileName.substring(fileName.lastIndexOf('.'));
    const allowedExtensions = ['.jpg', '.jpeg', '.png', '.webp', '.pdf'];

    if (!allowedExtensions.includes(fileExtension)) {
        return {
            valid: false,
            message: 'Invalid file type. Only JPG, JPEG, PNG, WEBP, and PDF files are allowed.'
        };
    }

    const maxSize = fileExtension === '.pdf' ? 10 * 1024 * 1024 : maxMb * 1024 * 1024;
    const maxSizeMB = fileExtension === '.pdf' ? 10 : maxMb;
    if (file.size > maxSize) {
        return {
            valid: false,
            message: 'File size exceeds maximum limit of ' + maxSizeMB + 'MB. Current size: ' + (file.size / (1024 * 1024)).toFixed(2) + 'MB'
        };
    }

    return { valid: true };
}

function validateFileInput(inputElement) {
    const category = inputElement.getAttribute('data-category');
    if (category) {
        return validateDocumentUpload(inputElement);
    }

    const maxMb = parseFloat(inputElement.getAttribute('data-max-mb'));
    if (!isNaN(maxMb) && maxMb > 0) {
        return validateIdentityImage(inputElement, maxMb);
    }

    return { valid: true };
}

/**
 * Validates document upload files for type and size
 * @param {HTMLInputElement} inputElement - The file input element
 * @returns {Object} - Validation result with valid flag and message
 */
function validateDocumentUpload(inputElement) {
    const file = inputElement.files[0];
    
    // If no file selected and field is not required, it's valid
    if (!file) {
        if (!inputElement.hasAttribute('required')) {
            return { valid: true };
        }
        return { 
            valid: false, 
            message: 'Please select a file to upload' 
        };
    }
    
    // Get file extension
    const fileName = file.name.toLowerCase();
    const fileExtension = fileName.substring(fileName.lastIndexOf('.'));
    const allowedExtensions = ['.jpg', '.jpeg', '.png', '.pdf'];
    
    // Validate file extension
    if (!allowedExtensions.includes(fileExtension)) {
        return {
            valid: false,
            message: 'Invalid file type. Only JPG, JPEG, PNG, and PDF files are allowed.'
        };
    }
    
    // Validate file size based on type
    const maxSize = fileExtension === '.pdf' ? 10 * 1024 * 1024 : 5 * 1024 * 1024;
    const maxSizeMB = fileExtension === '.pdf' ? 10 : 5;
    
    if (file.size > maxSize) {
        return {
            valid: false,
            message: `File size exceeds maximum limit of ${maxSizeMB}MB. Current size: ${(file.size / (1024 * 1024)).toFixed(2)}MB`
        };
    }
    
    // All validations passed
    return { valid: true };
}

/**
 * Displays inline error message for invalid file upload
 * @param {HTMLInputElement} inputElement - The file input element
 * @param {string} message - The error message to display
 */
function displayFileError(inputElement, message) {
    // Remove any existing error message
    const existingError = inputElement.parentElement.querySelector('.file-error-message');
    if (existingError) {
        existingError.remove();
    }
    
    // Create and display error message
    const errorDiv = document.createElement('div');
    errorDiv.className = 'file-error-message invalid-feedback d-block';
    errorDiv.innerHTML = `<i class="fas fa-exclamation-circle me-1"></i>${message}`;
    errorDiv.style.color = '#ef4444';
    errorDiv.style.fontSize = '13px';
    errorDiv.style.marginTop = '6px';
    errorDiv.style.display = 'block';
    
    inputElement.parentElement.appendChild(errorDiv);
    inputElement.classList.add('is-invalid');
    inputElement.classList.remove('is-valid');
}

/**
 * Clears error message for file input
 * @param {HTMLInputElement} inputElement - The file input element
 */
function clearFileError(inputElement) {
    const existingError = inputElement.parentElement.querySelector('.file-error-message');
    if (existingError) {
        existingError.remove();
    }
    inputElement.classList.remove('is-invalid');
}

// ===== FILE UPLOAD PREVIEW WITH VALIDATION =====
function renderFilePreviewForInput(input, file) {
    const fileName = (file && file.name) ? file.name : '';
    const fileSize = file && file.size ? (file.size / 1024).toFixed(2) + ' KB' : '';
    const fieldName = input.getAttribute('name');
    let preview = input.parentElement.querySelector('.file-preview');
    if (!preview) {
        preview = document.createElement('div');
        preview.className = 'file-preview';
        input.parentElement.appendChild(preview);
    }

    const fileIcon = (fileName || '').toLowerCase().endsWith('.pdf') ? 'fa-file-pdf' : 'fa-file-image';
    const isImageField = (fieldName === 'passport_photo' || fieldName === 'signature' || fieldName === 'left_thumb_impression' || fieldName === 'aadhar_card' || fieldName === 'tenth_marksheet' || fieldName === 'twelfth_certificate' || fieldName === 'twelfth_marksheet' || fieldName === 'caste_certificate' || fieldName === 'graduation_certificate' || fieldName === 'bank_passbook' || fieldName === 'income_certificate' || fieldName === 'aadhaar_bank_seeding_proof');
    const isImageFile = (file && file.type) ? file.type.startsWith('image/') : false;
    const previewLabels = {
        passport_photo: 'Passport Photo',
        signature: 'Signature',
        aadhar_card: 'Aadhar Card',
        tenth_marksheet: '10th Certificate / Marksheet',
        twelfth_certificate: '12th Certificate / Diploma',
        twelfth_marksheet: '12th Marksheet / Diploma',
        caste_certificate: 'Caste Certificate',
        graduation_certificate: 'Graduation Certificate',
        bank_passbook: 'Bank Passbook',
        income_certificate: 'Income Certificate',
        aadhaar_bank_seeding_proof: 'Aadhaar Bank Seeding Proof',
        left_thumb_impression: 'Left Hand Thumb Impression'
    };
    const previewLabel = previewLabels[fieldName] || 'Uploaded Document';

    if (isImageField && isImageFile) {
        const reader = new FileReader();
        reader.onload = function(e) {
            preview.innerHTML = `
                <div class="file-preview-image-container" style="width: 100%; text-align: center; margin-bottom: 10px;">
                    <img src="${e.target.result}" alt="${previewLabel}" 
                         style="max-width: 200px; max-height: 200px; border-radius: 8px; border: 2px solid #0a1628; box-shadow: 0 2px 8px rgba(0,0,0,0.1);">
                </div>
                <div class="file-preview-icon">
                    <i class="fas fa-check-circle" style="color: #10b981;"></i>
                </div>
                <div class="file-preview-info">
                    <div class="file-preview-name">${fileName}</div>
                    <div class="file-preview-size">${fileSize}</div>
                </div>
                <button type="button" class="file-preview-remove" onclick="clearFileInput(this)">
                    <i class="fas fa-times"></i> Remove
                </button>
            `;
            preview.classList.add('show');
            preview.style.flexDirection = 'column';
            preview.style.alignItems = 'center';
        };
        reader.readAsDataURL(file);
        return;
    }

    preview.innerHTML = `
        <div class="file-preview-icon">
            <i class="fas ${fileIcon}"></i>
        </div>
        <div class="file-preview-info">
            <div class="file-preview-name">${fileName}</div>
            <div class="file-preview-size">${fileSize}</div>
        </div>
        <button type="button" class="file-preview-remove" onclick="clearFileInput(this)">
            <i class="fas fa-times"></i> Remove
        </button>
    `;
    preview.classList.add('show');
    preview.style.flexDirection = 'row';
}

const registrationUploadDeps = {
    validateFileInput: validateFileInput,
    displayFileError: displayFileError,
    clearFileError: clearFileError,
    renderPreview: renderFilePreviewForInput,
    onValidated: function(input) {
        validateField(input);
        updateProgress();
    }
};

document.querySelectorAll('input[type="file"]').forEach(fileInput => {
    fileInput.addEventListener('change', function() {
        if (this.dataset.requireFace === '1' && typeof RegistrationDocumentChecks !== 'undefined') {
            RegistrationDocumentChecks.handlePassportPhotoChange(this, registrationUploadDeps);
            return;
        }
        if (this.dataset.requireAadharCard === '1' && typeof RegistrationDocumentChecks !== 'undefined') {
            RegistrationDocumentChecks.handleAadharCardChange(this, registrationUploadDeps);
            return;
        }
        if (this.dataset.requireMarksheet && typeof RegistrationDocumentChecks !== 'undefined') {
            RegistrationDocumentChecks.handleMarksheetChange(this, registrationUploadDeps);
            return;
        }
        if (this.dataset.requireSignature === '1' && typeof RegistrationDocumentChecks !== 'undefined') {
            RegistrationDocumentChecks.handleSignatureChange(this, registrationUploadDeps);
            return;
        }
        if (this.dataset.requireCertificate && typeof RegistrationDocumentChecks !== 'undefined') {
            RegistrationDocumentChecks.handleCertificateChange(this, registrationUploadDeps);
            return;
        }
        if (this.dataset.requireThumb === '1' && typeof RegistrationDocumentChecks !== 'undefined') {
            RegistrationDocumentChecks.handleThumbImpressionChange(this, registrationUploadDeps);
            return;
        }

        const file = this.files[0];
        clearFileError(this);

        if (file) {
            const validation = validateFileInput(this);

            if (!validation.valid) {
                displayFileError(this, validation.message);
                this.value = '';

                if (typeof toast !== 'undefined') {
                    toast.error(validation.message);
                }
                return;
            }

            this.classList.add('is-valid');
            this.classList.remove('is-invalid');
            renderFilePreviewForInput(this, file);
            validateField(this);
            updateProgress();
        }
    });
});

function clearFileInput(button) {
    const preview = button.closest('.file-preview');
    const fileInput = preview.parentElement.querySelector('input[type="file"]');
    if (!fileInput) {
        return;
    }
    fileInput.value = '';
    fileInput.dataset.faceValid = '0';
    fileInput.dataset.cardValid = '0';
    fileInput.dataset.marksheetValid = '0';
    fileInput.dataset.signatureValid = '0';
    fileInput.dataset.certificateValid = '0';
    fileInput.dataset.thumbValid = '0';
    fileInput.classList.remove('is-valid');
    preview.classList.remove('show');
    if (typeof RegistrationDocumentChecks !== 'undefined') {
        RegistrationDocumentChecks.clearStatuses(fileInput);
    }
    clearFileError(fileInput);
    validateField(fileInput);
    updateProgress();
}

// Calculate age from DOB
function calculateAge() {
    const dobEl = document.getElementById('dob');
    const ageEl = document.getElementById('age');
    if (!dobEl) {
        return;
    }
    const t = new Date();
    const m = t.getMonth() + 1;
    const d = t.getDate();
    const todayYmd = t.getFullYear() + '-' + (m < 10 ? '0' : '') + m + '-' + (d < 10 ? '0' : '') + d;
    dobEl.setAttribute('max', todayYmd);
    dobEl.setCustomValidity('');
    if (!dobEl.value) {
        if (ageEl) ageEl.value = '';
        return;
    }
    if (dobEl.value > todayYmd) {
        dobEl.value = '';
        if (ageEl) ageEl.value = '';
        dobEl.setCustomValidity('Date of birth cannot be a future date.');
        dobEl.reportValidity();
        if (typeof updateProgress === 'function') updateProgress();
        return;
    }
    const dobDate = new Date(dobEl.value + 'T00:00:00');
    const today = new Date(todayYmd + 'T00:00:00');
    let age = today.getFullYear() - dobDate.getFullYear();
    const monthDiff = today.getMonth() - dobDate.getMonth();
    if (monthDiff < 0 || (monthDiff === 0 && today.getDate() < dobDate.getDate())) {
        age--;
    }
    if (ageEl) ageEl.value = age >= 0 ? age : '';
    if (typeof updateProgress === 'function') updateProgress();
}

// Add education row
function addEducationRow() {
    const table = document.getElementById('educationTable').getElementsByTagName('tbody')[0];
    const rowCount = table.rows.length + 1;
    const newRow = table.insertRow();
    
    // Generate year options
    const currentYear = new Date().getFullYear();
    let yearOptions = '<option value="">Year</option>';
    for (let year = currentYear + 1; year >= 1990; year--) {
        yearOptions += `<option value="${year}">${year}</option>`;
    }
    
    newRow.innerHTML = `
        <td>${rowCount}</td>
        <td>
            <select class="form-select form-select-sm" name="exam_passed[]" required onchange="updateExamName(this)">
                <option value="">Select Level</option>
                <option value="Primary">Primary (5th/8th)</option>
                <option value="Matriculation">Matriculation (10th)</option>
                <option value="Intermediate">Intermediate (+2/12th)</option>
                <option value="ITI">ITI</option>
                <option value="Diploma">Diploma</option>
                <option value="Graduation">Graduation</option>
                <option value="Post Graduation">Post Graduation</option>
                <option value="PhD">PhD/Doctorate</option>
                <option value="Other">Other</option>
            </select>
        </td>
        <td>
            <select class="form-select form-select-sm" name="exam_name[]" required>
                <option value="">Select Exam</option>
            </select>
        </td>
        <td>
            <select class="form-select form-select-sm" name="year_of_passing[]" required>
                ${yearOptions}
            </select>
        </td>
        <td><input type="text" class="form-control form-control-sm" name="institute_name[]" placeholder="Board/University" required></td>
        <td>
            <select class="form-select form-select-sm" name="stream[]" required onchange="handleStreamOther(this)">
                <option value="">Select Stream</option>
                <!-- General Streams -->
                <option value="Science">Science</option>
                <option value="Commerce">Commerce</option>
                <option value="Arts">Arts/Humanities</option>
                <option value="General">General</option>
                <option value="Vocational">Vocational</option>
                
                <!-- Engineering & Technology Streams -->
                <optgroup label="Engineering & Technology">
                    <option value="Computer Science Engineering">Computer Science Engineering</option>
                    <option value="Information Technology">Information Technology</option>
                    <option value="Electronics & Communication Engineering">Electronics & Communication Engineering</option>
                    <option value="Electrical and Electronics Engineering (EEE)">Electrical and Electronics Engineering (EEE)</option>
                    <option value="Electrical Engineering">Electrical Engineering</option>
                    <option value="Mechanical Engineering">Mechanical Engineering</option>
                    <option value="Civil Engineering">Civil Engineering</option>
                    <option value="Chemical Engineering">Chemical Engineering</option>
                    <option value="Aerospace Engineering">Aerospace Engineering</option>
                    <option value="Automobile Engineering">Automobile Engineering</option>
                    <option value="Biomedical Engineering">Biomedical Engineering</option>
                    <option value="Biotechnology Engineering">Biotechnology Engineering</option>
                    <option value="Environmental Engineering">Environmental Engineering</option>
                    <option value="Industrial Engineering">Industrial Engineering</option>
                    <option value="Instrumentation Engineering">Instrumentation Engineering</option>
                    <option value="Marine Engineering">Marine Engineering</option>
                    <option value="Mining Engineering">Mining Engineering</option>
                    <option value="Petroleum Engineering">Petroleum Engineering</option>
                    <option value="Production Engineering">Production Engineering</option>
                    <option value="Textile Engineering">Textile Engineering</option>
                    <option value="Agricultural Engineering">Agricultural Engineering</option>
                    <option value="Food Technology">Food Technology</option>
                    <option value="Metallurgical Engineering">Metallurgical Engineering</option>
                    <option value="Materials Science Engineering">Materials Science Engineering</option>
                    <option value="Robotics Engineering">Robotics Engineering</option>
                    <option value="Artificial Intelligence & Machine Learning">Artificial Intelligence & Machine Learning</option>
                    <option value="Data Science Engineering">Data Science Engineering</option>
                    <option value="Cyber Security Engineering">Cyber Security Engineering</option>
                    <option value="Software Engineering">Software Engineering</option>
                    <option value="Network Engineering">Network Engineering</option>
                    <option value="Embedded Systems">Embedded Systems</option>
                    <option value="VLSI Design">VLSI Design</option>
                    <option value="Nanotechnology">Nanotechnology</option>
                    <option value="Renewable Energy Engineering">Renewable Energy Engineering</option>
                </optgroup>
                
                <!-- Computer Applications -->
                <optgroup label="Computer Applications">
                    <option value="Computer Applications">Computer Applications</option>
                    <option value="Information Systems">Information Systems</option>
                    <option value="Computer Science">Computer Science</option>
                    <option value="Software Development">Software Development</option>
                    <option value="Web Development">Web Development</option>
                    <option value="Mobile App Development">Mobile App Development</option>
                    <option value="Database Management">Database Management</option>
                    <option value="System Administration">System Administration</option>
                </optgroup>
                
                <!-- Management & Business -->
                <optgroup label="Management & Business">
                    <option value="Management">Management</option>
                    <option value="Business Administration">Business Administration</option>
                    <option value="Marketing">Marketing</option>
                    <option value="Finance">Finance</option>
                    <option value="Human Resources">Human Resources</option>
                    <option value="Operations Management">Operations Management</option>
                    <option value="International Business">International Business</option>
                    <option value="Entrepreneurship">Entrepreneurship</option>
                </optgroup>
                
                <!-- Pure Sciences -->
                <optgroup label="Pure Sciences">
                    <option value="Physics">Physics</option>
                    <option value="Chemistry">Chemistry</option>
                    <option value="Mathematics">Mathematics</option>
                    <option value="Biology">Biology</option>
                    <option value="Biotechnology">Biotechnology</option>
                    <option value="Microbiology">Microbiology</option>
                    <option value="Biochemistry">Biochemistry</option>
                    <option value="Environmental Science">Environmental Science</option>
                    <option value="Statistics">Statistics</option>
                    <option value="Applied Mathematics">Applied Mathematics</option>
                </optgroup>
                
                <!-- Other Specializations -->
                <option value="Other">Other</option>
            </select>
        </td>
        <td><input type="text" class="form-control form-control-sm" name="percentage[]" placeholder="85%" required></td>
        <td><button type="button" class="btn-remove-row" onclick="removeRow(this)"><i class="fas fa-trash"></i></button></td>
    `;
    
    // Add event listeners to new inputs and selects
    newRow.querySelectorAll('input, select').forEach(element => {
        element.addEventListener('input', updateProgress);
        element.addEventListener('change', updateProgress);
        if (element.tagName === 'INPUT') {
            element.addEventListener('blur', function() {
                validateField(this);
            });
        }
    });
}

// Update exam name options based on exam passed selection
function updateExamName(examPassedSelect) {
    const row = examPassedSelect.closest('tr');
    const examNameSelect = row.querySelector('select[name="exam_name[]"]');
    const selectedLevel = examPassedSelect.value;
    
    // Clear existing options
    examNameSelect.innerHTML = '<option value="">Select Exam</option>';
    
    // Handle "Other" selection for Exam Passed
    if (selectedLevel === 'Other') {
        // Replace dropdown with text input for custom entry
        const customInput = document.createElement('input');
        customInput.type = 'text';
        customInput.className = 'form-control form-control-sm custom-other-input';
        customInput.name = 'exam_passed[]';
        customInput.placeholder = 'Enter custom qualification level';
        customInput.required = true;
        customInput.value = '';
        
        // Replace the select with input
        examPassedSelect.parentNode.replaceChild(customInput, examPassedSelect);
        
        // Also replace exam name dropdown with text input
        const examNameInput = document.createElement('input');
        examNameInput.type = 'text';
        examNameInput.className = 'form-control form-control-sm custom-other-input';
        examNameInput.name = 'exam_name[]';
        examNameInput.placeholder = 'Enter exam/qualification name';
        examNameInput.required = true;
        
        examNameSelect.parentNode.replaceChild(examNameInput, examNameSelect);
        
        // Add event listeners
        customInput.addEventListener('input', updateProgress);
        customInput.addEventListener('blur', function() { validateField(this); });
        examNameInput.addEventListener('input', updateProgress);
        examNameInput.addEventListener('blur', function() { validateField(this); });
        
        return;
    }
    
    // Define exam name options for each level
    const examOptions = {
        'Primary': [
            'Primary School Certificate',
            '5th Standard',
            '8th Standard',
            'Elementary Education'
        ],
        'Matriculation': [
            'Secondary School Certificate (SSC)',
            'High School Certificate (HSC)',
            'Board of Secondary Education',
            'CBSE Class 10',
            'ICSE Class 10',
            'State Board 10th'
        ],
        'Intermediate': [
            'Higher Secondary Certificate',
            'Intermediate Certificate',
            'CBSE Class 12',
            'ICSE Class 12',
            'State Board 12th',
            'Pre-University Course (PUC)',
            'Higher Secondary Education'
        ],
        'ITI': [
            'Industrial Training Institute',
            'National Council for Vocational Training (NCVT)',
            'State Council for Vocational Training (SCVT)',
            'Craftsman Training Scheme (CTS)',
            'Apprenticeship Training Scheme (ATS)'
        ],
        'Diploma': [
            'Diploma in Engineering',
            'Polytechnic Diploma',
            'Technical Diploma',
            'Professional Diploma',
            'Vocational Diploma'
        ],
        'Graduation': [
            'Bachelor of Technology (B.Tech)',
            'Bachelor of Engineering (B.E.)',
            'Bachelor of Science (B.Sc)',
            'Bachelor of Arts (B.A.)',
            'Bachelor of Commerce (B.Com)',
            'Bachelor of Computer Applications (BCA)',
            'Bachelor of Business Administration (BBA)',
            'Bachelor of Fine Arts (BFA)',
            'Other Bachelor Degree'
        ],
        'Post Graduation': [
            'Master of Technology (M.Tech)',
            'Master of Engineering (M.E.)',
            'Master of Science (M.Sc)',
            'Master of Arts (M.A.)',
            'Master of Commerce (M.Com)',
            'Master of Computer Applications (MCA)',
            'Master of Business Administration (MBA)',
            'Master of Fine Arts (MFA)',
            'Other Master Degree'
        ],
        'PhD': [
            'Doctor of Philosophy (Ph.D)',
            'Doctor of Science (D.Sc)',
            'Doctor of Literature (D.Litt)',
            'Doctor of Engineering (D.Eng)',
            'Other Doctorate Degree'
        ],
        'Other': [
            'Certificate Course',
            'Professional Certification',
            'Skill Development Course',
            'Other Qualification'
        ]
    };
    
    // Populate exam name options
    if (examOptions[selectedLevel]) {
        examOptions[selectedLevel].forEach(examName => {
            const option = document.createElement('option');
            option.value = examName;
            option.textContent = examName;
            examNameSelect.appendChild(option);
        });
    }
    
    // Add "Other" option at the end for exam name
    const otherOption = document.createElement('option');
    otherOption.value = 'Other';
    otherOption.textContent = 'Other (Specify custom)';
    examNameSelect.appendChild(otherOption);
    
    // Add event listener for exam name "Other" selection
    examNameSelect.addEventListener('change', function() {
        handleExamNameOther(this);
    });
}

// Handle "Other" selection in exam name dropdown
function handleExamNameOther(examNameSelect) {
    if (examNameSelect.value === 'Other') {
        // Replace dropdown with text input for custom entry
        const customInput = document.createElement('input');
        customInput.type = 'text';
        customInput.className = 'form-control form-control-sm custom-other-input';
        customInput.name = 'exam_name[]';
        customInput.placeholder = 'Enter custom exam/qualification name';
        customInput.required = true;
        customInput.value = '';
        
        // Replace the select with input
        examNameSelect.parentNode.replaceChild(customInput, examNameSelect);
        
        // Add event listeners
        customInput.addEventListener('input', updateProgress);
        customInput.addEventListener('blur', function() { validateField(this); });
    }
}

// Handle "Other" selection in stream dropdown
function handleStreamOther(streamSelect) {
    if (streamSelect.value === 'Other') {
        // Replace dropdown with text input for custom entry
        const customInput = document.createElement('input');
        customInput.type = 'text';
        customInput.className = 'form-control form-control-sm custom-other-input';
        customInput.name = 'stream[]';
        customInput.placeholder = 'Enter custom stream/specialization';
        customInput.required = true;
        customInput.value = '';
        
        // Replace the select with input
        streamSelect.parentNode.replaceChild(customInput, streamSelect);
        
        // Add event listeners
        customInput.addEventListener('input', updateProgress);
        customInput.addEventListener('blur', function() { validateField(this); });
    }
}

// Remove education row
function removeRow(button) {
    const row = button.closest('tr');
    row.remove();
    // Renumber rows
    const table = document.getElementById('educationTable').getElementsByTagName('tbody')[0];
    Array.from(table.rows).forEach((row, index) => {
        row.cells[0].textContent = index + 1;
    });
    updateProgress();
}

// Local cities database as fallback
const citiesByState = {
    'OR': ['Bhubaneswar', 'Kataka', 'Raurkela', 'Brahmapur', 'Sambalpur', 'Puri', 'Baleshwar', 'Bhadrak', 'Baripada', 'Jharsuguda', 'Jayapura', 'Badabil', 'Khordha', 'Rayagada', 'Koraput', 'Kendujhar', 'Jagatsinghpur', 'Paradip', 'Bhabanipatna', 'Dhenkanal'],
    'AN': ['Port Blair', 'Diglipur', 'Mayabunder', 'Rangat'],
    'AP': ['Visakhapatnam', 'Vijayawada', 'Guntur', 'Nellore', 'Kurnool', 'Rajahmundry', 'Tirupati', 'Kadapa', 'Anantapur'],
    'AR': ['Itanagar', 'Naharlagun', 'Pasighat', 'Tezpur', 'Bomdila'],
    'AS': ['Guwahati', 'Silchar', 'Dibrugarh', 'Jorhat', 'Nagaon', 'Tinsukia', 'Tezpur', 'Bongaigaon'],
    'BR': ['Patna', 'Gaya', 'Bhagalpur', 'Muzaffarpur', 'Purnia', 'Darbhanga', 'Bihar Sharif', 'Arrah'],
    'CH': ['Chandigarh'],
    'CT': ['Raipur', 'Bhilai', 'Bilaspur', 'Korba', 'Durg', 'Rajnandgaon', 'Jagdalpur', 'Raigarh'],
    'DN': ['Daman', 'Diu', 'Silvassa'],
    'DL': ['New Delhi', 'Delhi', 'Noida', 'Gurgaon'],
    'GA': ['Panaji', 'Vasco da Gama', 'Margao', 'Mapusa', 'Ponda'],
    'GJ': ['Ahmedabad', 'Surat', 'Vadodara', 'Rajkot', 'Bhavnagar', 'Jamnagar', 'Junagadh', 'Gandhinagar'],
    'HR': ['Faridabad', 'Gurgaon', 'Panipat', 'Ambala', 'Yamunanagar', 'Rohtak', 'Hisar', 'Karnal'],
    'HP': ['Shimla', 'Dharamshala', 'Solan', 'Mandi', 'Palampur', 'Baddi'],
    'JK': ['Srinagar', 'Jammu', 'Baramulla', 'Anantnag', 'Leh', 'Kargil'],
    'JH': ['Ranchi', 'Jamshedpur', 'Dhanbad', 'Bokaro', 'Deoghar', 'Phusro', 'Hazaribagh', 'Giridih'],
    'KA': ['Bangalore', 'Mysore', 'Hubli-Dharwad', 'Mangalore', 'Belgaum', 'Gulbarga', 'Davanagere'],
    'KL': ['Thiruvananthapuram', 'Kochi', 'Kozhikode', 'Kollam', 'Thrissur', 'Alappuzha', 'Palakkad'],
    'LD': ['Kavaratti', 'Agatti', 'Minicoy'],
    'MP': ['Indore', 'Bhopal', 'Jabalpur', 'Gwalior', 'Ujjain', 'Sagar', 'Dewas', 'Satna'],
    'MH': ['Mumbai', 'Pune', 'Nagpur', 'Thane', 'Nashik', 'Aurangabad', 'Solapur', 'Amravati'],
    'MN': ['Imphal', 'Thoubal', 'Lilong', 'Mayang Imphal'],
    'ML': ['Shillong', 'Tura', 'Nongstoin', 'Jowai'],
    'MZ': ['Aizawl', 'Lunglei', 'Saiha', 'Champhai'],
    'NL': ['Kohima', 'Dimapur', 'Mokokchung', 'Tuensang'],
    'PY': ['Puducherry', 'Karaikal', 'Yanam', 'Mahe'],
    'PB': ['Ludhiana', 'Amritsar', 'Jalandhar', 'Patiala', 'Bathinda', 'Mohali', 'Firozpur'],
    'RJ': ['Jaipur', 'Jodhpur', 'Kota', 'Bikaner', 'Ajmer', 'Udaipur', 'Bhilwara', 'Alwar'],
    'SK': ['Gangtok', 'Namchi', 'Geyzing', 'Mangan'],
    'TN': ['Chennai', 'Coimbatore', 'Madurai', 'Tiruchirappalli', 'Salem', 'Tirunelveli', 'Tiruppur', 'Vellore'],
    'TG': ['Hyderabad', 'Warangal', 'Nizamabad', 'Khammam', 'Karimnagar', 'Ramagundam'],
    'TR': ['Agartala', 'Dharmanagar', 'Udaipur', 'Kailasahar', 'Belonia'],
    'UP': ['Lucknow', 'Kanpur', 'Ghaziabad', 'Agra', 'Varanasi', 'Meerut', 'Allahabad', 'Bareilly'],
    'UT': ['Dehradun', 'Haridwar', 'Roorkee', 'Rishikesh', 'Nainital'],
    'WB': ['Kolkata', 'Howrah', 'Durgapur', 'Asansol', 'Siliguri', 'Malda', 'Bardhaman']
};

// Complete states and cities data from downloaded API records
const statesData = [
    { id: "4023", name: "Andaman and Nicobar Islands", iso2: "AN", latitude: "12.6112387", longitude: "92.8316541" },
    { id: "4017", name: "Andhra Pradesh", iso2: "AP", latitude: "15.9240905", longitude: "80.1863809" },
    { id: "4024", name: "Arunachal Pradesh", iso2: "AR", latitude: "28.0937702", longitude: "94.5921326" },
    { id: "4027", name: "Assam", iso2: "AS", latitude: "26.4073841", longitude: "93.2551303" },
    { id: "4037", name: "Bihar", iso2: "BR", latitude: "25.6440845", longitude: "85.906508" },
    { id: "4031", name: "Chandigarh", iso2: "CH", latitude: "30.7333148", longitude: "76.7794179" },
    { id: "4040", name: "Chhattisgarh", iso2: "CT", latitude: "21.6637359", longitude: "81.8406351" },
    { id: "4033", name: "Dadra and Nagar Haveli and Daman and Diu", iso2: "DN", latitude: "20.7181749", longitude: "70.9323834" },
    { id: "4021", name: "Delhi", iso2: "DL", latitude: "28.6328027", longitude: "77.2197713" },
    { id: "4009", name: "Goa", iso2: "GA", latitude: "15.3004543", longitude: "74.0855134" },
    { id: "4030", name: "Gujarat", iso2: "GJ", latitude: "22.2587084", longitude: "71.1924553" },
    { id: "4007", name: "Haryana", iso2: "HR", latitude: "29.0587757", longitude: "76.0856471" },
    { id: "4020", name: "Himachal Pradesh", iso2: "HP", latitude: "31.1471305", longitude: "77.1734033" },
    { id: "4029", name: "Jammu and Kashmir", iso2: "JK", latitude: "34.2996776", longitude: "74.2379532" },
    { id: "4025", name: "Jharkhand", iso2: "JH", latitude: "23.6102571", longitude: "85.2799329" },
    { id: "4026", name: "Karnataka", iso2: "KA", latitude: "15.3172775", longitude: "75.7138884" },
    { id: "4028", name: "Kerala", iso2: "KL", latitude: "10.8505159", longitude: "76.2710833" },
    { id: "4852", name: "Ladakh", iso2: "LA", latitude: "34.2996776", longitude: "78.2932723" },
    { id: "4019", name: "Lakshadweep", iso2: "LD", latitude: "10.5667", longitude: "72.6417" },
    { id: "4039", name: "Madhya Pradesh", iso2: "MP", latitude: "22.9734229", longitude: "78.6568942" },
    { id: "4008", name: "Maharashtra", iso2: "MH", latitude: "19.7514798", longitude: "75.7138884" },
    { id: "4010", name: "Manipur", iso2: "MN", latitude: "24.6637569", longitude: "93.9063328" },
    { id: "4006", name: "Meghalaya", iso2: "ML", latitude: "25.4670319", longitude: "91.3662718" },
    { id: "4036", name: "Mizoram", iso2: "MZ", latitude: "23.1645599", longitude: "92.9376026" },
    { id: "4018", name: "Nagaland", iso2: "NL", latitude: "26.1584354", longitude: "94.5624426" },
    { id: "4013", name: "Odisha", iso2: "OR", latitude: "20.9516658", longitude: "85.0985422" },
    { id: "4011", name: "Puducherry", iso2: "PY", latitude: "11.9415618", longitude: "79.8083133" },
    { id: "4015", name: "Punjab", iso2: "PB", latitude: "31.1471305", longitude: "75.3412179" },
    { id: "4014", name: "Rajasthan", iso2: "RJ", latitude: "27.0238036", longitude: "74.2179326" },
    { id: "4034", name: "Sikkim", iso2: "SK", latitude: "27.5330491", longitude: "88.5122298" },
    { id: "4035", name: "Tamil Nadu", iso2: "TN", latitude: "11.1271225", longitude: "78.6568942" },
    { id: "4012", name: "Telangana", iso2: "TG", latitude: "18.1124372", longitude: "79.0193274" },
    { id: "4038", name: "Tripura", iso2: "TR", latitude: "23.9408482", longitude: "91.9881527" },
    { id: "4016", name: "Uttarakhand", iso2: "UK", latitude: "30.0668480", longitude: "79.0193274" },
    { id: "4022", name: "Uttar Pradesh", iso2: "UP", latitude: "26.8467088", longitude: "80.9461592" },
    { id: "4853", name: "West Bengal", iso2: "WB", latitude: "22.9867569", longitude: "87.8549755" }
];

// Complete cities data from downloaded API records (showing first few for each state)
// Note: This is a comprehensive dataset with 4,199+ cities across all Indian states
const citiesDataComplete = <?php
// Read and embed the JSON data
$jsonData = file_get_contents(__DIR__ . '/../state-city-api-data-2026-05-12.json');
$data = json_decode($jsonData, true);
echo json_encode($data['cities'], JSON_PRETTY_PRINT);
?>;

// Function to update status messages
function updateStateStatus(message, isError = false, isSuccess = false) {
    const statusElement = document.getElementById('stateStatus');
    if (statusElement) {
        let icon = 'fas fa-spinner fa-spin';
        let color = '#64748b';
        
        if (isError) {
            icon = 'fas fa-exclamation-triangle';
            color = '#ef4444';
        } else if (isSuccess) {
            icon = 'fas fa-check-circle';
            color = '#10b981';
        }
        
        statusElement.innerHTML = `<i class="${icon}" style="color: ${color};"></i> ${message}`;
    }
}

function updateCityStatus(message, isError = false, isSuccess = false) {
    const statusElement = document.getElementById('cityStatus');
    if (statusElement) {
        let icon = 'fas fa-spinner fa-spin';
        let color = '#64748b';
        
        if (isError) {
            icon = 'fas fa-exclamation-triangle';
            color = '#ef4444';
        } else if (isSuccess) {
            icon = 'fas fa-check-circle';
            color = '#10b981';
        }
        
        statusElement.innerHTML = `<i class="${icon}" style="color: ${color};"></i> ${message}`;
    }
}

// Load states from API
// Load states from local data (no API calls)
function loadStatesFromLocal() {
    console.log('Loading states from local database...');
    
    const stateSelect = document.getElementById('state');
    if (!stateSelect) {
        console.error('State select element not found!');
        return;
    }
    
    updateStateStatus('Loading Indian states...');
    
    // Clear existing options
    stateSelect.innerHTML = '<option value="">Select State</option>';
    stateSelect.disabled = true;
    
    try {
        // Use local states data
        const states = statesData;
        
        if (!Array.isArray(states) || states.length === 0) {
            throw new Error('No states data available in local database');
        }
        
        // Populate states from local data
        states.forEach(state => {
            const option = document.createElement('option');
            option.value = state.iso2;  // Use ISO2 code as primary value
            option.textContent = state.name;
            option.setAttribute('data-name', state.name);
            option.setAttribute('data-id', state.id);
            option.setAttribute('data-iso2', state.iso2);
            stateSelect.appendChild(option);
        });
        
        // Log first state data for debugging
        console.log('Sample state data from local database:', states[0]);
        
        stateSelect.disabled = false;
        updateStateStatus(`${states.length} states loaded successfully`, false, true);
        console.log(`States loaded successfully from local database: ${states.length} states`);
        
        if (typeof toast !== 'undefined') {
            toast.success(`${states.length} states loaded from local database`);
        }
    } catch (error) {
        console.error('Error loading states from local database:', error);
        updateStateStatus(`Error loading states: ${error.message}`, true);
        
        if (typeof toast !== 'undefined') {
            toast.error(`Failed to load states: ${error.message}`);
        }
        
        // Keep select disabled
        stateSelect.disabled = true;
    }
}

// Load cities from API with local fallback
// Load cities from local data (no API calls)
function loadCitiesFromLocal(stateIso2, stateName) {
    console.log('Loading cities from local database for:', stateName, 'ISO2:', stateIso2);
    
    const citySelect = document.getElementById('city');
    if (!citySelect) {
        console.error('City select element not found!');
        return;
    }
    
    updateCityStatus(`Loading cities for ${stateName}...`);
    
    // Clear existing options
    citySelect.innerHTML = '<option value="">Select City</option>';
    citySelect.disabled = true;
    
    try {
        // Use complete cities data from downloaded API records
        if (stateIso2 && citiesDataComplete[stateIso2]) {
            const cities = citiesDataComplete[stateIso2];
            
            console.log('Cities data found for', stateName, ':', cities.length, 'cities');
            
            if (!Array.isArray(cities) || cities.length === 0) {
                throw new Error('No cities data available for this state');
            }
            
            // Populate cities from complete local data
            cities.forEach(city => {
                const option = document.createElement('option');
                option.value = city.name;
                option.textContent = city.name;
                option.setAttribute('data-id', city.id);
                citySelect.appendChild(option);
            });
            
            // Add manual input option
            const manualOption = document.createElement('option');
            manualOption.value = 'manual_input';
            manualOption.textContent = 'Type City Name Manually';
            manualOption.style.fontStyle = 'italic';
            manualOption.style.color = '#6c757d';
            citySelect.appendChild(manualOption);
            
            citySelect.disabled = false;
            updateCityStatus(`${cities.length} cities loaded for ${stateName}`, false, true);
            console.log(`Cities loaded successfully from local database: ${cities.length} cities for ${stateName}`);
            
            if (typeof toast !== 'undefined') {
                toast.success(`${cities.length} cities loaded for ${stateName}`);
            }
        } else {
            // Fallback to basic local database if state not found in complete data
            console.log('State not found in complete data, trying basic fallback for:', stateIso2);
            
            if (stateIso2 && citiesByState[stateIso2]) {
                const cities = citiesByState[stateIso2];
                
                // Populate cities from basic local data
                cities.forEach(cityName => {
                    const option = document.createElement('option');
                    option.value = cityName;
                    option.textContent = cityName;
                    citySelect.appendChild(option);
                });
                
                // Add manual input option
                const manualOption = document.createElement('option');
                manualOption.value = 'manual_input';
                manualOption.textContent = 'Type City Name Manually';
                manualOption.style.fontStyle = 'italic';
                manualOption.style.color = '#6c757d';
                citySelect.appendChild(manualOption);
                
                citySelect.disabled = false;
                updateCityStatus(`${cities.length} cities loaded (basic database)`, false, true);
                console.log(`Cities loaded from basic local database: ${cities.length} cities for ${stateName}`);
                
                if (typeof toast !== 'undefined') {
                    toast.info(`Cities loaded from basic database for ${stateName}`);
                }
            } else {
                throw new Error('No cities data available for this state');
            }
        }
    } catch (error) {
        console.error('Error loading cities from local database:', error);
        
        // Add manual input option as last resort
        const manualOption = document.createElement('option');
        manualOption.value = 'manual_input';
        manualOption.textContent = 'Type City Name Manually (Database unavailable)';
        manualOption.style.fontStyle = 'italic';
        manualOption.style.color = '#dc2626';
        citySelect.appendChild(manualOption);
        
        citySelect.disabled = false;
        updateCityStatus(`Please enter city manually`, true);
        
        if (typeof toast !== 'undefined') {
            toast.error(`Could not load cities. Please enter manually.`);
        }
    }
}

// Initialize state and city functionality
document.addEventListener('DOMContentLoaded', function() {
    console.log('Page loaded - Initializing State/City system with local database...');
    
    const stateSelect = document.getElementById('state');
    const citySelect = document.getElementById('city');
    
    if (!stateSelect || !citySelect) {
        console.error('State or City select elements not found!');
        return;
    }
    
    // Load states immediately from local database
    loadStatesFromLocal();
    
    // Handle state change
    stateSelect.addEventListener('change', function() {
        const stateIso2 = this.value;  // This is now the ISO2 code directly
        const stateName = this.options[this.selectedIndex]?.getAttribute('data-name') || 'Unknown';
        
        console.log('State changed:', stateIso2, stateName);
        
        // Reset city dropdown
        citySelect.innerHTML = '<option value="">Select City</option>';
        citySelect.disabled = true;
        updateCityStatus('Please select a state first');
        
        if (stateIso2) {
            loadCitiesFromLocal(stateIso2, stateName);
        }
        
        updateProgress();
    });
    
    // Handle manual city input
    citySelect.addEventListener('change', function() {
        if (this.value === 'manual_input') {
            const manualCity = prompt('Please enter your city/district name:');
            if (manualCity && manualCity.trim()) {
                // Add the manual city as an option
                const option = document.createElement('option');
                option.value = manualCity.trim();
                option.textContent = manualCity.trim() + ' (Manual Entry)';
                option.selected = true;
                
                // Insert before the manual input option
                this.insertBefore(option, this.querySelector('option[value="manual_input"]'));
                
                updateCityStatus(`Manual city entered: ${manualCity.trim()}`, false, true);
                
                if (typeof toast !== 'undefined') {
                    toast.success(`City "${manualCity.trim()}" added successfully`);
                }
            } else {
                // Reset to default if cancelled
                this.value = '';
            }
        }
        updateProgress();
    });
    
    console.log('State/City system initialized successfully with API');
});

// Filter courses by training centre (only if not locked)
<?php if (empty($course_details)): ?>
document.getElementById('training_center').addEventListener('change', function() {
    const selectedCenter = this.value;
    const courseSelect = document.getElementById('course_id');
    const options = courseSelect.querySelectorAll('option');
    
    options.forEach(option => {
        if (option.value === '') {
            option.style.display = 'block';
            return;
        }
        const courseCenter = option.getAttribute('data-center');
        option.style.display = (courseCenter === selectedCenter || !selectedCenter) ? 'block' : 'none';
    });
    updateProgress();
});
<?php endif; ?>

// Form validation before submit (novalidate on form avoids hidden-step HTML5 blocking)
const registrationFormEl = document.getElementById('registrationForm');
if (registrationFormEl) {
registrationFormEl.addEventListener('submit', function(e) {
    const form = this;
    const submitBtn = document.getElementById('submitBtn');
    const defaultBtnHtml = '<i class="fas fa-paper-plane me-2"></i>Submit Registration';

    function resetSubmitButton() {
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.innerHTML = defaultBtnHtml;
        }
    }

    function failValidation(message, fieldName) {
        e.preventDefault();
        resetSubmitButton();
        if (typeof toast !== 'undefined' && toast.error) {
            toast.error(message);
        } else {
            alert(message);
        }
        const field = fieldName ? form.querySelector('[name="' + fieldName + '"]') : null;
        if (field) {
            field.classList.add('is-invalid');
            field.focus();
        }
        const fieldStepMap = {
            name: 1, father_name: 1, mother_name: 1, dob: 1, gender: 1, marital_status: 1, scheme_id: 1,
            mobile: 2, email: 2, aadhar: 2, nationality: 2, religion: 2, category: 2, position: 2,
            address: 2, state: 2, city: 2, pincode: 2,
            utr_number: 3, payment_date: 3, payment_receipt: 3, passport_photo: 3, signature: 3,
            left_thumb_impression: 3, aadhar_card: 3, tenth_marksheet: 3, twelfth_certificate: 3, twelfth_marksheet: 3,
            caste_certificate: 3, graduation_certificate: 3,
            bank_passbook: 3, income_certificate: 3, aadhaar_bank_seeding_proof: 3
        };
        if (fieldName && typeof window.showRegistrationStep === 'function') {
            window.showRegistrationStep(fieldStepMap[fieldName] || 1);
            setTimeout(function() {
                if (field) field.focus();
            }, 300);
        }
        return false;
    }

    const citySelect = document.getElementById('city');
    if (citySelect) {
        citySelect.disabled = false;
    }
    const stateSelectSubmit = document.getElementById('state');
    if (stateSelectSubmit) {
        stateSelectSubmit.disabled = false;
    }

    let totalUploadBytes = 0;
    form.querySelectorAll('input[type="file"]').forEach(function (input) {
        if (input.files && input.files.length) {
            for (let i = 0; i < input.files.length; i++) {
                totalUploadBytes += input.files[i].size || 0;
            }
        }
    });
    const softLimitBytes = 55 * 1024 * 1024;
    if (totalUploadBytes > softLimitBytes) {
        return failValidation(
            'Total documents are too large (' + (totalUploadBytes / (1024 * 1024)).toFixed(1) +
            ' MB). Compress photos to under 2 MB each (JPG) and try again.',
            'tenth_marksheet'
        );
    }

    const requiredFields = ['name', 'father_name', 'mother_name', 'dob', 'gender', 'marital_status', 'mobile', 'email', 'aadhar', 'nationality', 'religion', 'category', 'position', 'state', 'city', 'pincode', 'address'];
    const schemeSelect = form.querySelector('[name="scheme_id"]');
    if (schemeSelect && schemeSelect.tagName === 'SELECT') {
        requiredFields.splice(6, 0, 'scheme_id');
    }

    for (let i = 0; i < requiredFields.length; i++) {
        const fieldName = requiredFields[i];
        const input = form.querySelector('[name="' + fieldName + '"]');
        if (!input || !String(input.value || '').trim()) {
            return failValidation('Please fill in the ' + fieldName.replace(/_/g, ' ') + ' field.', fieldName);
        }
    }

    if (typeof RegistrationDocumentChecks !== 'undefined') {
        const docCheck = RegistrationDocumentChecks.validateBeforeSubmit(form);
        if (!docCheck.valid) {
            const docInput = form.querySelector('[name="' + docCheck.field + '"]');
            if (docInput && typeof displayFileError === 'function') {
                displayFileError(docInput, docCheck.message);
            }
            if (docInput && docCheck.field === 'passport_photo') {
                RegistrationDocumentChecks.setFaceCheckStatus(docInput, docCheck.message, 'fail');
            } else if (docInput) {
                RegistrationDocumentChecks.setDocCheckStatus(docInput, docCheck.message, 'fail');
            }
            return failValidation(docCheck.message, docCheck.field);
        }
    }

    const requiredFiles = <?php echo json_encode(array_values($required_documents), JSON_UNESCAPED_UNICODE); ?>;
    for (let i = 0; i < requiredFiles.length; i++) {
        const fileName = requiredFiles[i];
        const input = form.querySelector('[name="' + fileName + '"]');
        if (!input || !input.files || !input.files[0]) {
            return failValidation('Please upload ' + fileName.replace(/_/g, ' ') + '.', fileName);
        }
        const fileCheck = typeof validateFileInput === 'function' ? validateFileInput(input) : { valid: true };
        if (!fileCheck.valid) {
            if (typeof displayFileError === 'function') {
                displayFileError(input, fileCheck.message);
            }
            return failValidation(fileCheck.message, fileName);
        }
    }

    const optionalFileFields = ['left_thumb_impression', 'twelfth_certificate', 'twelfth_marksheet', 'caste_certificate', 'graduation_certificate', 'other_documents', 'payment_receipt', 'bank_passbook', 'income_certificate', 'aadhaar_bank_seeding_proof'].filter(function (name) {
        return requiredFiles.indexOf(name) === -1;
    });
    for (let i = 0; i < optionalFileFields.length; i++) {
        const fileName = optionalFileFields[i];
        const input = form.querySelector('[name="' + fileName + '"]');
        if (!input || !input.files || !input.files[0]) {
            if (typeof window.registrationIsDgeSchemeSelected === 'function' && window.registrationIsDgeSchemeSelected() && ['bank_passbook', 'income_certificate', 'aadhaar_bank_seeding_proof'].indexOf(fileName) !== -1) {
                return failValidation('Please upload ' + fileName.replace(/_/g, ' ') + ' for DGE project registration.', fileName);
            }
            continue;
        }
        const fileCheck = typeof validateFileInput === 'function' ? validateFileInput(input) : { valid: true };
        if (!fileCheck.valid) {
            if (typeof displayFileError === 'function') {
                displayFileError(input, fileCheck.message);
            }
            return failValidation(fileCheck.message, fileName);
        }
        if (fileName === 'left_thumb_impression' && input.dataset.requireThumb === '1' && input.dataset.thumbValid !== '1') {
            return failValidation('Upload a verified thumb impression on white paper, or remove the file if you do not have one.', fileName);
        }
    }

    const utrInput = form.querySelector('[name="utr_number"]');
    if (utrInput && utrInput.hasAttribute('required')) {
        if (!String(utrInput.value || '').trim()) {
            return failValidation('Please enter the UTR/Transaction ID.', 'utr_number');
        }
        const paymentDate = form.querySelector('[name="payment_date"]');
        if (!paymentDate || !String(paymentDate.value || '').trim()) {
            return failValidation('Please enter the payment date.', 'payment_date');
        }
        const paymentReceipt = form.querySelector('[name="payment_receipt"]');
        if (!paymentReceipt || !paymentReceipt.files || !paymentReceipt.files[0]) {
            return failValidation('Please upload the payment receipt.', 'payment_receipt');
        }
    }

    const mobileInput = form.querySelector('input[name="mobile"]');
    if (mobileInput && !/^[0-9]{10}$/.test(mobileInput.value.trim())) {
        return failValidation('Please enter a valid 10-digit mobile number.', 'mobile');
    }

    const emailInput = form.querySelector('input[name="email"]');
    if (emailInput && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(emailInput.value.trim())) {
        return failValidation('Please enter a valid email address.', 'email');
    }

    const courseIdInput = form.querySelector('[name="course_id"]');
    if (!courseIdInput || parseInt(courseIdInput.value, 10) <= 0) {
        return failValidation('Course information is missing. Please reopen the registration link from Courses Offered.', 'course_id');
    }

    if (submitBtn) {
        submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i>Submitting...';
        submitBtn.disabled = true;
    }

    if (typeof window.clearRegistrationDraft === 'function') {
        window.clearRegistrationDraft();
    }
});
}

// ===== FLYER MODAL FUNCTIONS =====
function openFlyerModal(imageSrc) {
    const modal = document.getElementById('flyerModal');
    const modalImg = document.getElementById('flyerModalImage');
    modal.style.display = 'block';
    modalImg.src = imageSrc;
    document.body.style.overflow = 'hidden'; // Prevent background scrolling
}

function closeFlyerModal() {
    const modal = document.getElementById('flyerModal');
    modal.style.display = 'none';
    document.body.style.overflow = 'auto'; // Restore scrolling
}

// Close modal on Escape key
document.addEventListener('keydown', function(event) {
    if (event.key === 'Escape') {
        closeFlyerModal();
    }
});

// Flyer image hover effect
const flyerImage = document.querySelector('.course-flyer-image');
if (flyerImage) {
    flyerImage.addEventListener('mouseenter', function() {
        this.style.transform = 'scale(1.02)';
    });
    flyerImage.addEventListener('mouseleave', function() {
        this.style.transform = 'scale(1)';
    });
}

</script>

</body>
</html>
<?php $conn->close(); ?>
