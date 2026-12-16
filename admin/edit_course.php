<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

session_start();
if (!isset($_SESSION['admin'])) {
    header('Location: login.php');
    exit();
}
if (($_SESSION['admin_role'] ?? '') === 'assistant_course_coordinator') {
    $_SESSION['message'] = 'Access denied. Assistant Course Coordinators cannot add or edit courses.';
    $_SESSION['message_type'] = 'danger';
    header('Location: students.php');
    exit();
}
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/theme_loader.php';
require_once __DIR__ . '/../includes/url_helper.php';
require_once __DIR__ . '/../includes/sidebar_theme_helper.php';
require_once __DIR__ . '/../includes/admin_assets.php';
require_once __DIR__ . '/../includes/course_public_display.php';
require_once __DIR__ . '/../includes/institute_branding.php';
require_once __DIR__ . '/../includes/course_category_options.php';
require_once __DIR__ . '/../includes/workshop_registration_helper.php';
require_once __DIR__ . '/../includes/multi_course_helper.php';
require_once __DIR__ . '/../includes/course_required_documents_helper.php';
require_once __DIR__ . '/../includes/payment_gateway_helper.php';
require_once __DIR__ . '/../schemes_module/includes/scheme_centres_helper.php';
scheme_centres_ensure($conn);
ensureCourseRequiredDocumentsColumn($conn);

// Function to generate short token
function generateShortToken($length = 8) {
    $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
    $token = '';
    for ($i = 0; $i < $length; $i++) {
        $token .= $chars[random_int(0, strlen($chars) - 1)];
    }
    return $token;
}

// Handle Regenerate Link button (must be before any HTML output)
if (isset($_POST['regenerate_token']) && isset($_GET['id'])) {
    $course_id = $_GET['id'];
    
    // Ensure uniqueness
    do {
        $token = generateShortToken(8);
        $check = $conn->prepare("SELECT id FROM courses WHERE registration_token = ?");
        $check->bind_param("s", $token);
        $check->execute();
        $check->store_result();
    } while ($check->num_rows > 0);
    
    $stmt_token = $conn->prepare("UPDATE courses SET registration_token = ? WHERE id = ?");
    $stmt_token->bind_param("si", $token, $course_id);
    
    if ($stmt_token->execute()) {
        require_once __DIR__ . '/../includes/qr_helper.php';
        $sync = syncCourseRegistrationLinkAndQr($conn, (int) $course_id, true);
        if (!empty($sync['success'])) {
            $_SESSION['message'] = 'Registration link and QR code regenerated successfully!';
            $_SESSION['message_type'] = 'success';
        } else {
            $_SESSION['message'] = 'Token updated, but QR sync failed: ' . ($sync['message'] ?? 'unknown error');
            $_SESSION['message_type'] = 'danger';
        }
    } else {
        $_SESSION['message'] = "Error regenerating registration link.";
        $_SESSION['message_type'] = "danger";
    }
    
    header("Location: edit_course.php?id=$course_id");
    exit();
}

// Check if payment_details_required column exists (needed throughout the script)
$column_check = $conn->query("SHOW COLUMNS FROM courses LIKE 'payment_details_required'");
$payment_column_exists = $column_check && $column_check->num_rows > 0;

ensureWorkshopRegistrationSchema($conn);
$registration_form_column_check = $conn->query("SHOW COLUMNS FROM courses LIKE 'registration_form'");
$registration_form_column_exists = $registration_form_column_check && $registration_form_column_check->num_rows > 0;

$course = [];
ensureCourseProjectLevelColumn($conn);
ensureCourseDeliveryColumns($conn);
payment_gateway_ensure_schema($conn);

if (isset($_GET['id'])) {
    $course_id = $_GET['id'];
    $stmt = $conn->prepare("SELECT * FROM courses WHERE id = ?");
    $stmt->bind_param("i", $course_id);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows > 0) {
        $course = $result->fetch_assoc();
        
        // Generate a short registration_token if missing
        if (empty($course['registration_token'])) {
            // Ensure uniqueness
            do {
                $token = generateShortToken(8);
                $check = $conn->prepare("SELECT id FROM courses WHERE registration_token = ?");
                $check->bind_param("s", $token);
                $check->execute();
                $check->store_result();
            } while ($check->num_rows > 0);
            
            $stmt_token = $conn->prepare("UPDATE courses SET registration_token = ? WHERE id = ?");
            $stmt_token->bind_param("si", $token, $course_id);
            $stmt_token->execute();
            $course['registration_token'] = $token;
        }
    } else {
        echo "Course not found!";
        exit();
    }
} else {
    echo "Course ID not specified!";
    exit();
}

$editCourseSchemeShowAll = in_array(
    (string) ($_SESSION['admin_role'] ?? ''),
    ['master_admin', 'nsqf_course_manager'],
    true
);

// Handle Remove PDF
if (isset($_GET['remove_pdf']) && $_GET['remove_pdf'] == $course_id) {
    if (!empty($course['description_pdf']) && file_exists(__DIR__ . '/../' . $course['description_pdf'])) {
        unlink(__DIR__ . '/../' . $course['description_pdf']);
    }
    
    $stmt_remove = $conn->prepare("UPDATE courses SET description_pdf = NULL WHERE id = ?");
    $stmt_remove->bind_param("i", $course_id);
    
    if ($stmt_remove->execute()) {
        $_SESSION['message'] = "PDF removed successfully!";
        $_SESSION['message_type'] = "success";
    } else {
        $_SESSION['message'] = "Error removing PDF.";
        $_SESSION['message_type'] = "danger";
    }
    
    header("Location: edit_course.php?id=$course_id");
    exit();
}

// Handle Remove Flyer
if (isset($_GET['remove_flyer']) && $_GET['remove_flyer'] == $course_id) {
    if (!empty($course['course_flyer']) && file_exists(__DIR__ . '/../' . $course['course_flyer'])) {
        unlink(__DIR__ . '/../' . $course['course_flyer']);
    }
    
    $stmt_remove = $conn->prepare("UPDATE courses SET course_flyer = NULL WHERE id = ?");
    $stmt_remove->bind_param("i", $course_id);
    
    if ($stmt_remove->execute()) {
        $_SESSION['message'] = "Flyer removed successfully!";
        $_SESSION['message_type'] = "success";
    } else {
        $_SESSION['message'] = "Error removing flyer.";
        $_SESSION['message_type'] = "danger";
    }
    
    header("Location: edit_course.php?id=$course_id");
    exit();
}

if (isset($_POST['update_course'])) {
        // DEBUG: Show what is received from the form
        file_put_contents(__DIR__ . '/../debug_edit_course.log',
            date('Y-m-d H:i:s') . "\n" .
            'POST enrollment_closing_date: ' . ($_POST['enrollment_closing_date'] ?? 'NOT SET') . "\n" .
            'Parsed enrollment_closing_date: ' . ($enrollment_closing_date ?? 'NULL') . "\n",
            FILE_APPEND
        );
    $course_name        = $_POST['course_name'];
    $course_code        = strtoupper(trim($_POST['course_code'] ?? ''));
    $course_abbreviation = $course['course_abbreviation'] ?? '';
    $eligibility        = $_POST['eligibility'];
    $duration           = $_POST['duration'];
    $training_fees      = $_POST['training_fees'];
    $online_receive_amount = payment_round_rupees($_POST['online_receive_amount'] ?? '');
    $online_payment_enabled = isset($_POST['online_payment_enabled']) ? 1 : 0;
    $online_payment_warning = '';
    if ($online_payment_enabled === 1 && $online_receive_amount < 1) {
        $online_payment_enabled = 0;
        $online_payment_warning = ' Online payment stayed off. Enter a whole-rupee amount to receive.';
    }
    $category           = $_POST['category'];
    $start_date         = $_POST['start_date'];
    $end_date           = $_POST['end_date'];
    $enrollment_closing_date = !empty($_POST['enrollment_closing_date']) ? $_POST['enrollment_closing_date'] : null;
    $description_url    = $_POST['description_url'];
    $course_description = trim($_POST['course_description'] ?? '');
    $project_level_label = trim($_POST['project_level_label'] ?? '');
    $apply_link         = $_POST['apply_link'];
    $course_coordinator = $_POST['course_coordinator'];
    $training_center    = $_POST['training_center'];
    $centre_id          = !empty($_POST['centre_id']) ? intval($_POST['centre_id']) : null;
    $campus_type        = courseCampusType($_POST['campus_type'] ?? '');
    $delivery_mode      = courseDeliveryMode($_POST['delivery_mode'] ?? '');
    $link_published     = isset($_POST['link_published']) ? 1 : 0;
    // Automatically set enrollment_status based on closing date
    $today = date('Y-m-d');
    if (!empty($enrollment_closing_date) && $enrollment_closing_date < $today) {
        $enrollment_status = 'closed';
    } else {
        $enrollment_status = 'ongoing';
    }
    $nsqf_type          = normalize_course_sub_category($_POST['nsqf_type'] ?? get_default_non_nsqf_sub_category());
    $is_nsqf            = is_nsqf_course_sub_category($nsqf_type) ? 1 : 0;
    
    ensure_course_sub_category_column($conn);
    $payment_details_required = $_POST['payment_details_required'] ?? 'optional';
    if (sub_category_matches($nsqf_type, 'Workshop') || sub_category_matches($nsqf_type, 'Awareness Program')) {
        $registration_form = (($_POST['registration_form'] ?? 'workshop') === 'workshop') ? 'workshop' : 'full';
    } else {
        $registration_form = 'full';
    }
    $description_pdf    = $course['description_pdf'];
    $course_flyer       = $course['course_flyer'] ?? '';

    // Student IDs are institute-wide (NIELIT/YYYY/BBSR/####), not per-course

    // Handle PDF upload
    if (isset($_FILES['description_pdf']) && $_FILES['description_pdf']['error'] == 0) {
        $pdf_file  = $_FILES['description_pdf'];
        $extension = pathinfo($pdf_file['name'], PATHINFO_EXTENSION);

        if (strtolower($extension) == 'pdf' && $pdf_file['type'] == 'application/pdf') {
            $random_name    = uniqid('course_', true) . '.' . $extension;
            $upload_dir     = __DIR__ . '/../course_pdf/';

            if (!file_exists($upload_dir)) {
                mkdir($upload_dir, 0755, true);
            }

            $pdf_full_path     = $upload_dir . $random_name;
            $pdf_relative_path = 'course_pdf/' . $random_name;

            if (move_uploaded_file($pdf_file['tmp_name'], $pdf_full_path)) {
                if (!empty($course['description_pdf']) && file_exists(__DIR__ . '/../' . $course['description_pdf'])) {
                    unlink(__DIR__ . '/../' . $course['description_pdf']);
                }
                $description_pdf = $pdf_relative_path;
            } else {
                $_SESSION['error'] = "Error uploading PDF file. Please check folder permissions.";
            }
        } else {
            $_SESSION['error'] = "Only PDF files are allowed.";
        }
    }

    // Handle course flyer upload (JPG/PNG)
    if (isset($_FILES['course_flyer']) && $_FILES['course_flyer']['error'] == 0) {
        $flyer_file = $_FILES['course_flyer'];
        $extension  = strtolower(pathinfo($flyer_file['name'], PATHINFO_EXTENSION));

        if (in_array($extension, ['jpg', 'jpeg', 'png']) && in_array($flyer_file['type'], ['image/jpeg', 'image/png'])) {
            $random_name       = uniqid('flyer_', true) . '.' . $extension;
            $upload_dir        = __DIR__ . '/../course_flyers/';

            if (!file_exists($upload_dir)) {
                mkdir($upload_dir, 0755, true);
            }

            $flyer_full_path     = $upload_dir . $random_name;
            $flyer_relative_path = 'course_flyers/' . $random_name;

            if (move_uploaded_file($flyer_file['tmp_name'], $flyer_full_path)) {
                if (!empty($course['course_flyer']) && file_exists(__DIR__ . '/../' . $course['course_flyer'])) {
                    unlink(__DIR__ . '/../' . $course['course_flyer']);
                }
                $course_flyer = $flyer_relative_path;
            } else {
                $_SESSION['error'] = "Error uploading flyer image. Please check folder permissions.";
            }
        } else {
            $_SESSION['error'] = "Only JPG and PNG files are allowed for flyer.";
        }
    }

    // Auto-add optional columns if missing
    $conn->query("ALTER TABLE courses ADD COLUMN IF NOT EXISTS course_description TEXT DEFAULT NULL");
    ensureCourseProjectLevelColumn($conn);

    if ($payment_column_exists) {
        // 21 parameters:
        // s  s  s  s  s  s  s  s  s  s   s   s   s   s   s   i   i   s   s   s   i
        // 1  2  3  4  5  6  7  8  9  10  11  12  13  14  15  16  17  18  19  20  21
        $update_sql = "UPDATE courses SET 
            course_name = ?,
            course_code = ?,
            course_abbreviation = ?,
            eligibility = ?, 
            duration = ?, 
            training_fees = ?, 
            category = ?,
            course_sub_category = ?,
            start_date = ?, 
            end_date = ?, 
            enrollment_closing_date = ?,
            description_url = ?, 
            description_pdf = ?, 
            course_flyer = ?,
            apply_link = ?,
            course_coordinator = ?,
            training_center = ?,
            centre_id = ?,
            link_published = ?,
            enrollment_status = ?,
            payment_details_required = ?,
            registration_form = ?,
            is_nsqf = ?,
            course_description = ?,
            project_level_label = ?,
            campus_type = ?,
            delivery_mode = ?
            WHERE id = ?";

        $stmt = $conn->prepare($update_sql);
        if ($stmt) {
            $stmt->bind_param("sssssssssssssssssiisssissssi",
                $course_name,              // 1  s
                $course_code,              // 2  s
                $course_abbreviation,      // 3  s
                $eligibility,              // 4  s
                $duration,                 // 5  s
                $training_fees,            // 6  s
                $category,                 // 7  s
                $nsqf_type,                // 8  s
                $start_date,               // 9  s
                $end_date,                 // 9  s
                $enrollment_closing_date,  // 10 s
                $description_url,          // 11 s
                $description_pdf,          // 12 s
                $course_flyer,             // 13 s
                $apply_link,               // 14 s
                $course_coordinator,       // 15 s
                $training_center,          // 16 s
                $centre_id,                // 17 i
                $link_published,           // 18 i
                $enrollment_status,        // 19 s
                $payment_details_required, // 20 s
                $registration_form,        // 21 s
                $is_nsqf,                  // 22 i
                $course_description,       // 23 s
                $project_level_label,      // 24 s
                $campus_type,
                $delivery_mode,
                $course_id                 // 25 i
            );
        } else {
            echo "Prepare failed: " . $conn->error;
            exit();
        }
    } else {
        // Fallback — no payment_details_required column
        // 21 parameters:
        // s  s  s  s  s  s  s  s  s  s   s   s   s   s   s   s   i   i   s   i   s   i
        // 1  2  3  4  5  6  7  8  9  10  11  12  13  14  15  16  17  18  19  20  21  22
        $update_sql = "UPDATE courses SET 
            course_name = ?, 
            course_code = ?,
            course_abbreviation = ?,
            eligibility = ?, 
            duration = ?, 
            training_fees = ?, 
            category = ?,
            course_sub_category = ?,
            start_date = ?, 
            end_date = ?, 
            enrollment_closing_date = ?,
            description_url = ?, 
            description_pdf = ?, 
            course_flyer = ?,
            apply_link = ?,
            course_coordinator = ?,
            training_center = ?,
            centre_id = ?,
            link_published = ?,
            enrollment_status = ?,
            registration_form = ?,
            is_nsqf = ?,
            course_description = ?,
            project_level_label = ?,
            campus_type = ?,
            delivery_mode = ?
            WHERE id = ?";

        $stmt = $conn->prepare($update_sql);
        if ($stmt) {
            $stmt->bind_param("sssssssssssssssssiississssi",
                $course_name,          // 1  s
                $course_code,          // 2  s
                $course_abbreviation,  // 3  s
                $eligibility,          // 4  s
                $duration,             // 5  s
                $training_fees,        // 6  s
                $category,             // 7  s
                $nsqf_type,            // 8  s
                $start_date,           // 9  s
                $end_date,             // 9  s
                $enrollment_closing_date, // 10 s
                $description_url,      // 11 s
                $description_pdf,      // 12 s
                $course_flyer,         // 13 s
                $apply_link,           // 14 s
                $course_coordinator,   // 15 s
                $training_center,      // 16 s
                $centre_id,            // 17 i
                $link_published,       // 18 i
                $enrollment_status,    // 19 s
                $registration_form,    // 20 s
                $is_nsqf,              // 21 i
                $course_description,   // 22 s
                $project_level_label,  // 23 s
                $campus_type,
                $delivery_mode,
                $course_id             // 24 i
            );
        } else {
            echo "Prepare failed: " . $conn->error;
            exit();
        }
    }

    if ($stmt->execute()) {
        payment_save_course_online_flag($conn, (int) $course_id, $online_payment_enabled, $online_receive_amount, $_POST['online_payment_categories'] ?? null);
        saveCourseRequiredDocuments($conn, (int) $course_id, parseCourseRequiredDocumentsFromPost($_POST));

        // Handle scheme associations (only if table exists)
        $delete_schemes_sql = "DELETE FROM course_schemes WHERE course_id = ?";
        $stmt_delete = $conn->prepare($delete_schemes_sql);
        
        if ($stmt_delete) {
            $stmt_delete->bind_param("i", $course_id);
            $stmt_delete->execute();
            $stmt_delete->close();

            $savedSchemeIds = [];
            if (isset($_POST['schemes']) && !empty($_POST['schemes'])) {
                $schemeModesPost = $_POST['scheme_payment_mode'] ?? [];
                $schemeAmountsPost = $_POST['scheme_online_amount'] ?? [];
                $schemeCatsPost = $_POST['scheme_payment_categories'] ?? [];

                $insert_scheme_sql = "INSERT INTO course_schemes (course_id, scheme_id, payment_mode, online_receive_amount, online_payment_categories) VALUES (?, ?, ?, ?, ?)";
                $stmt_insert = $conn->prepare($insert_scheme_sql);

                if ($stmt_insert) {
                    foreach ($_POST['schemes'] as $scheme_id) {
                        $scheme_id = (int) $scheme_id;
                        if ($scheme_id <= 0) {
                            continue;
                        }
                        $mode = strtolower(trim((string) ($schemeModesPost[$scheme_id] ?? 'default')));
                        if (!in_array($mode, ['default', 'free', 'custom'], true)) {
                            $mode = 'default';
                        }
                        $amtRaw = trim((string) ($schemeAmountsPost[$scheme_id] ?? ''));
                        $schemeAmt = ($mode === 'custom' && $amtRaw !== '' && (int) $amtRaw > 0) ? (int) $amtRaw : null;
                        $schemeCats = null;
                        if ($mode === 'custom') {
                            $catsRaw = $schemeCatsPost[$scheme_id] ?? [];
                            $schemeCats = is_array($catsRaw) && !empty($catsRaw)
                                ? payment_normalize_categories($catsRaw)
                                : 'General,OBC,SC,ST,EWS';
                        }
                        $stmt_insert->bind_param("iisis", $course_id, $scheme_id, $mode, $schemeAmt, $schemeCats);
                        $stmt_insert->execute();
                        $savedSchemeIds[] = $scheme_id;
                    }
                    $stmt_insert->close();
                }
            }
            $savedSchemeIds = array_values(array_unique($savedSchemeIds));

            // Sync enrolled students with course schemes (supports multiple schemes).
            $syncStudents = isset($_POST['sync_student_schemes']);
            if ($syncStudents && !empty($savedSchemeIds) && function_exists('adminSyncCourseStudentsToScheme')) {
                $syncMode = (string) ($_POST['sync_student_mode'] ?? '');
                if ($syncMode !== 'force_all' && $syncMode !== 'preserve') {
                    $syncMode = (count($savedSchemeIds) > 1) ? 'preserve' : 'force_all';
                }
                $syncTo = (int) ($_POST['sync_to_scheme_id'] ?? 0);
                if ($syncTo <= 0 || !in_array($syncTo, $savedSchemeIds, true)) {
                    $syncTo = (int) $savedSchemeIds[0];
                }
                $syncResult = adminSyncCourseStudentsToScheme(
                    $conn,
                    (int) $course_id,
                    $syncTo,
                    $savedSchemeIds,
                    $syncMode
                );
                if (!empty($syncResult['message'])) {
                    $_SESSION['scheme_sync_message'] = $syncResult['message'];
                }
            }
        } else {
            error_log("course_schemes table not found during update: " . $conn->error);
        }
        
        // Keep registration link + QR image aligned with current token and form type
        if (!empty($course_code)) {
            require_once __DIR__ . '/../includes/qr_helper.php';
            $sync = syncCourseRegistrationLinkAndQr($conn, (int) $course_id, true);
            $_SESSION['message'] = !empty($sync['success'])
                ? ($sync['message'] ?? 'Course updated successfully!')
                : 'Course updated, but QR sync failed: ' . ($sync['message'] ?? 'unknown error');
        } else {
            $_SESSION['message'] = 'Course updated successfully!';
        }
        if (!empty($_SESSION['scheme_sync_message'])) {
            $_SESSION['message'] .= ' ' . $_SESSION['scheme_sync_message'];
            unset($_SESSION['scheme_sync_message']);
        }
        if ($online_payment_warning !== '') {
            $_SESSION['message'] .= $online_payment_warning;
        }

        if (file_exists(__DIR__ . '/../includes/activity_logger.php')) {
            require_once __DIR__ . '/../includes/activity_logger.php';
            logActivity($conn, [
                'actor_type' => 'admin',
                'action' => 'course_update',
                'entity_type' => 'course',
                'entity_id' => (string) $course_id,
                'entity_name' => $course_name . (!empty($course_code) ? ' (' . $course_code . ')' : ''),
                'description' => 'Course "' . $course_name . '" was updated'
                    . (!empty($course_code) ? ' (' . $course_code . ')' : '') . '.',
                'details' => [
                    'training_center' => $training_center ?? null,
                    'enrollment_status' => $enrollment_status ?? null,
                    'link_published' => $link_published ?? null,
                ],
            ]);
        }

        header("Location: edit_course.php?id=$course_id");
        exit();
    } else {
        echo "Update failed: " . $stmt->error;
    }
}

$selected_main_category = resolve_course_main_category_from_row($course);
$selected_sub_category = resolve_course_sub_category_from_row($course);
$registration_form_display = (($course['registration_form'] ?? 'full') === 'workshop') ? 'workshop' : 'full';
if ($registration_form_display === 'full' && (sub_category_matches($selected_sub_category, 'Workshop') || sub_category_matches($selected_sub_category, 'Awareness Program'))) {
    $registration_form_display = 'workshop';
}
$active_theme = loadActiveTheme($conn);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Course - NIELIT Bhubaneswar</title>
    <?php adminEmitHeadAssets($active_theme, ['toast' => true]); ?>
    <style>
        .eligibility-textarea {
            resize: vertical;
            min-height: 130px;
            line-height: 1.5;
            white-space: pre-wrap;
            word-break: break-word;
        }
    </style>
</head>
<body class="admin-body <?php echo htmlspecialchars(adminBodySidebarClass($conn)); ?>">

<div class="admin-wrapper">
    <!-- Sidebar -->
    <?php include __DIR__ . '/includes/sidebar.php'; ?>

    <!-- Main Content -->
    <main class="admin-content">
        <!-- Top Bar -->
        <div class="admin-topbar">
            <div class="topbar-left">
                <h4><i class="fas fa-edit"></i> Edit Course</h4>
                <small><?php echo htmlspecialchars($course['course_name']); ?></small>
            </div>
            <div class="topbar-right">
                <div class="user-info">
                    <div class="user-details">
                        <span class="user-name"><?php echo htmlspecialchars((string) ($_SESSION['admin'] ?? 'Admin')); ?></span>
                        <span class="user-role">Administrator</span>
                    </div>
                    <div class="user-avatar">
                        <?php echo strtoupper(substr((string) ($_SESSION['admin'] ?? 'A'), 0, 1)); ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Main Content Area -->
        <div class="admin-main">
            <!-- Success/Error Messages -->
            <?php if (isset($_SESSION['message'])): ?>
                <script>
                    document.addEventListener('DOMContentLoaded', function() {
                        toast.success('<?php echo addslashes($_SESSION['message']); ?>', 5000);
                    });
                </script>
                <?php unset($_SESSION['message']); ?>
            <?php endif; ?>
            
            <?php if (isset($_SESSION['error'])): ?>
                <script>
                    document.addEventListener('DOMContentLoaded', function() {
                        toast.error('<?php echo addslashes($_SESSION['error']); ?>', 5000);
                    });
                </script>
                <?php unset($_SESSION['error']); ?>
            <?php endif; ?>

            <!-- Edit Course Form -->
            <div class="content-card">
                <div class="card-header">
                    <h5 class="card-title">
                        <i class="fas fa-edit"></i> Course Details
                    </h5>
                    <a href="dashboard.php" class="btn btn-secondary">
                        <i class="fas fa-arrow-left"></i> Back to Dashboard
                    </a>
                </div>
                
                <form action="edit_course.php?id=<?php echo $course['id']; ?>" method="POST" enctype="multipart/form-data">
                    <!-- Category and Sub-Category First -->
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-bottom: 16px;">
                        <div class="form-group" id="category_field_group">
                            <label class="form-label">Category *</label>
                            <select class="form-select" name="category" id="edit_category" required onchange="handleCategoryChange('<?php echo htmlspecialchars($course['category'] ?? '', ENT_QUOTES); ?>')">
                                <?php echo render_course_category_options($selected_main_category); ?>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label class="form-label">Sub-Category *</label>
                            <select class="form-select" name="nsqf_type" id="edit_nsqf_type" required>
                                <?php echo render_course_sub_category_options($selected_sub_category); ?>
                            </select>
                            <small class="text-muted">Select whether this course follows NSQF framework</small>
                        </div>
                    </div>

                    <!-- NSQF template selection (appears when NSQF Course is selected) -->
                    <div class="form-group" id="template_selection_group" style="display: none; margin-bottom: 16px;">
                        <label class="form-label">NSQF Course Name *</label>
                        <select class="form-select" id="course_name_template" onchange="handleTemplateSelection()">
                            <option value="">-- Select NSQF Course Name --</option>
                        </select>
                        <small class="text-muted">Select a course name from NSQF templates</small>
                    </div>

                    <!-- Course Name and Code -->
                    <div style="display: grid; grid-template-columns: 2fr 1fr; gap: 16px; margin-bottom: 16px;">
                        <div class="form-group">
                            <label class="form-label">Course Name *</label>
                            <input type="text" class="form-control" name="course_name" id="edit_course_name" value="<?php echo htmlspecialchars($course['course_name']); ?>" required onkeyup="autoGenerateCourseCode()">
                        </div>
                        <div class="form-group">
                            <label class="form-label">
                                Course Code * 
                                <small>(Auto-generated)</small>
                                <button type="button" class="btn btn-sm btn-link" onclick="regenerateCourseCode()" title="Regenerate code from course name">
                                    <i class="fas fa-sync-alt"></i>
                                </button>
                            </label>
                            <input type="text" class="form-control" name="course_code" id="edit_course_code" value="<?php echo htmlspecialchars($course['course_code'] ?? ''); ?>" maxlength="20" required style="text-transform: uppercase;" readonly>
                            <small class="text-muted">
                                <input type="checkbox" id="edit_manual_code" onchange="toggleManualCode()"> 
                                <label for="edit_manual_code">Edit manually</label>
                            </small>
                        </div>
                    </div>
                        
                        <div class="form-group">
                            <label class="form-label">Eligibility *</label>
                            <textarea class="form-control eligibility-textarea" name="eligibility" id="edit_eligibility" rows="5" required placeholder="Will auto-populate from template for NSQF courses"><?php echo htmlspecialchars($course['eligibility']); ?></textarea>
                            <small class="text-muted">Drag the bottom-right corner to resize. For NSQF courses, this will be filled automatically from the selected template.</small>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Duration *</label>
                            <input type="text" class="form-control" name="duration" value="<?php echo htmlspecialchars($course['duration']); ?>" placeholder="e.g., 6 Months" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Training Fees *</label>
                            <input type="text" class="form-control" name="training_fees" value="<?php echo htmlspecialchars($course['training_fees']); ?>" placeholder="e.g., 15000" required>
                            <?php payment_render_online_amount_fields('edit_online_payment', 'edit_online_panel', (int) ($course['online_payment_enabled'] ?? 0) === 1, (int) ($course['online_receive_amount'] ?? 0), $course['online_payment_categories'] ?? 'General,OBC,SC,ST,EWS'); ?>
                            <?php payment_online_amount_script(); ?>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Course Coordinator *</label>
                            <input type="text" class="form-control" name="course_coordinator" value="<?php echo htmlspecialchars($course['course_coordinator'] ?? ''); ?>" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Training Centre *</label>
                            <select class="form-select" name="centre_id" id="edit_training_centre" required onchange="filterEditCourseSchemes()">
                                <option value="">--Select Training Centre--</option>
                                <?php
                                $centres_query = "SELECT id, name, code FROM centres WHERE is_active = 1 ORDER BY name";
                                $centres_result = $conn->query($centres_query);
                                if ($centres_result && $centres_result->num_rows > 0) {
                                    while ($centre = $centres_result->fetch_assoc()) {
                                        $selected = ($course['centre_id'] == $centre['id']) ? 'selected' : '';
                                        echo '<option value="' . $centre['id'] . '" ' . $selected . '>' . htmlspecialchars(normalize_nielit_centre_name($centre['name'])) . '</option>';
                                    }
                                }
                                ?>
                            </select>
                            <input type="hidden" name="training_center" value="<?php echo htmlspecialchars($course['training_center'] ?? ''); ?>">
                        </div>
                        <?php $savedCampus = courseCampusType($course['campus_type'] ?? ''); ?>
                        <?php $savedMode = courseDeliveryMode($course['delivery_mode'] ?? ''); ?>
                        <div class="form-group">
                            <label class="form-label">Campus *</label>
                            <select class="form-select" name="campus_type" id="edit_campus_type" required onchange="toggleEditCourseMode()">
                                <option value="">Select campus</option>
                                <option value="on_campus" <?php echo $savedCampus === 'on_campus' ? 'selected' : ''; ?>>On campus</option>
                                <option value="off_campus" <?php echo $savedCampus === 'off_campus' ? 'selected' : ''; ?>>Off campus</option>
                            </select>
                        </div>
                        <div class="form-group" id="edit_delivery_mode_wrap" style="<?php echo $savedCampus === '' ? 'display:none;' : ''; ?>">
                            <label class="form-label">Mode *</label>
                            <select class="form-select" name="delivery_mode" id="edit_delivery_mode" <?php echo $savedCampus === '' ? '' : 'required'; ?>>
                                <option value="">Select mode</option>
                                <option value="online" <?php echo $savedMode === 'online' ? 'selected' : ''; ?>>Online (classes held online)</option>
                                <option value="offline" <?php echo $savedMode === 'offline' ? 'selected' : ''; ?>>Offline (classes held in person)</option>
                                <option value="hybrid" <?php echo $savedMode === 'hybrid' ? 'selected' : ''; ?>>Hybrid (online and in person)</option>
                            </select>
                            <small class="text-muted">Online means classes are held online. Offline means classes are held in person. Hybrid means classes are held both online and in person.</small>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Start Date *</label>
                            <input type="date" class="form-control" name="start_date" value="<?php echo htmlspecialchars($course['start_date']); ?>" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">End Date *</label>
                            <input type="date" class="form-control" name="end_date" value="<?php echo htmlspecialchars($course['end_date']); ?>" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Enrollment Closing Date</label>
                            <input type="date" class="form-control" name="enrollment_closing_date" value="<?php echo htmlspecialchars($course['enrollment_closing_date'] ?? ''); ?>">
                            <small class="text-muted">Leave blank for no automatic closing. If set, enrollment will close after this date.</small>
                        </div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Course Description URL</label>
                        <input type="url" class="form-control" name="description_url" value="<?php echo htmlspecialchars($course['description_url']); ?>" placeholder="https://...">
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Project Name / Course Level <small class="text-muted">(Public display)</small></label>
                        <input type="text" class="form-control" name="project_level_label" value="<?php echo htmlspecialchars($course['project_level_label'] ?? ''); ?>" maxlength="255" placeholder="e.g. PMKVY Project / NSQF Level-4">
                        <small class="text-muted">Shown on the public courses page to help students identify the project or level (optional)</small>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Course Description <small class="text-muted">(Optional)</small></label>
                        <textarea class="form-control" name="course_description" rows="3" placeholder="e.g. Location: NIELIT Bhubaneswar, Ground Floor. Venue: Training Hall A. Any additional details..."><?php echo htmlspecialchars($course['course_description'] ?? ''); ?></textarea>
                        <small class="text-muted">Add location, venue, or any extra information about this course</small>
                    </div>
                    
                    <!-- Schemes/Projects Selection -->
                    <div class="form-group">
                        <label class="form-label">
                            <i class="fas fa-project-diagram"></i> Schemes/Projects
                        </label>
                        <?php
                        $schemeCentreMap = scheme_centres_map($conn);
                        $schemes_query = "SELECT * FROM schemes WHERE status = 'Active' ORDER BY scheme_name";
                        $schemes_result = $conn->query($schemes_query);
                        
                        $selected_schemes_query = "SELECT scheme_id, payment_mode, online_receive_amount, online_payment_categories FROM course_schemes WHERE course_id = ?";
                        $stmt_schemes = $conn->prepare($selected_schemes_query);
                        
                        $selected_schemes = [];
                        $selected_scheme_rules = [];
                        if ($stmt_schemes) {
                            $stmt_schemes->bind_param("i", $course_id);
                            $stmt_schemes->execute();
                            $selected_result = $stmt_schemes->get_result();
                            while ($row = $selected_result->fetch_assoc()) {
                                $sid = (int) $row['scheme_id'];
                                $selected_schemes[] = $sid;
                                $selected_scheme_rules[$sid] = [
                                    'payment_mode' => (string) ($row['payment_mode'] ?? 'default'),
                                    'online_receive_amount' => $row['online_receive_amount'] !== null ? (int) $row['online_receive_amount'] : null,
                                    'online_payment_categories' => (string) ($row['online_payment_categories'] ?? 'General,OBC,SC,ST,EWS'),
                                ];
                            }
                            $stmt_schemes->close();
                        } else {
                            error_log("course_schemes table not found: " . $conn->error);
                        }
                        ?>
                        
                        <p class="scheme-centre-hint" id="editSchemeCentreHint" style="color:#64748b; margin-bottom: 8px;">Select a training centre to see the schemes and projects for that centre.</p>
                        <div id="editSchemeList" style="background: #f8f9fa; padding: 16px; border-radius: 6px; border: 1px solid #dee2e6;">
                            <?php if ($schemes_result && $schemes_result->num_rows > 0): ?>
                                <?php while ($scheme = $schemes_result->fetch_assoc()): ?>
                                    <?php
                                    $sid = (int) $scheme['id'];
                                    $linkedCentres = $schemeCentreMap[$sid] ?? [];
                                    $isChecked = in_array($sid, $selected_schemes, true);
                                    $sRule = $selected_scheme_rules[$sid] ?? ['payment_mode' => 'default', 'online_receive_amount' => null, 'online_payment_categories' => 'General,OBC,SC,ST,EWS'];
                                    $sMode = $sRule['payment_mode'];
                                    $sCats = array_map('trim', explode(',', payment_normalize_categories($sRule['online_payment_categories'])));
                                    ?>
                                    <div class="scheme-centre-option" data-centres="<?php echo htmlspecialchars(implode(',', $linkedCentres)); ?>" style="flex-direction: column; align-items: stretch; margin-bottom: 10px; padding: 8px 10px; background: #fff; border: 1px solid #e2e8f0; border-radius: 6px;">
                                        <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; margin: 0;">
                                            <input type="checkbox" 
                                                   name="schemes[]" 
                                                   class="course-scheme-checkbox"
                                                   value="<?php echo $sid; ?>"
                                                   data-label="<?php echo htmlspecialchars(($scheme['scheme_code'] ?? '') . ' — ' . ($scheme['scheme_name'] ?? ''), ENT_QUOTES); ?>"
                                                   <?php echo $isChecked ? 'checked' : ''; ?>
                                                   onchange="toggleSchemePaymentBox(<?php echo $sid; ?>, this.checked)"
                                                   style="width: 18px; height: 18px;">
                                            <span style="font-weight: 500;"><?php echo htmlspecialchars($scheme['scheme_name']); ?></span>
                                            <span style="color: #6c757d; font-size: 12px;">(<?php echo htmlspecialchars($scheme['scheme_code']); ?>)</span>
                                        </label>
                                        <div id="scheme_pay_box_<?php echo $sid; ?>" style="display: <?php echo $isChecked ? 'block' : 'none'; ?>; margin-top: 8px; padding: 8px 10px; background: #f8fafc; border-left: 3px solid #3b82f6; border-radius: 4px; font-size: 13px;">
                                            <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 10px;">
                                                <label style="margin: 0; font-weight: 600; color: #334155;">Fee Rule:</label>
                                                <select name="scheme_payment_mode[<?php echo $sid; ?>]" class="form-control" style="width: auto; min-width: 220px; padding: 4px 8px; font-size: 13px;" onchange="toggleSchemeCustomFields(<?php echo $sid; ?>, this.value)">
                                                    <option value="default" <?php echo $sMode === 'default' ? 'selected' : ''; ?>>Use Course Default</option>
                                                    <option value="free" <?php echo $sMode === 'free' ? 'selected' : ''; ?>>Free / Exempt All (No Online Payment)</option>
                                                    <option value="custom" <?php echo $sMode === 'custom' ? 'selected' : ''; ?>>Custom Categories / Amount (e.g. Paid for SC/ST)</option>
                                                </select>
                                            </div>
                                            <div id="scheme_custom_fields_<?php echo $sid; ?>" style="display: <?php echo $sMode === 'custom' ? 'block' : 'none'; ?>; margin-top: 8px; padding-top: 8px; border-top: 1px dashed #cbd5e1;">
                                                <div style="margin-bottom: 6px;">
                                                    <label style="font-size: 12px; color: #475569; margin-bottom: 2px; display: block;">Custom Amount (₹, leave blank to use course amount):</label>
                                                    <input type="number" min="0" name="scheme_online_amount[<?php echo $sid; ?>]" value="<?php echo $sRule['online_receive_amount'] !== null ? (int) $sRule['online_receive_amount'] : ''; ?>" placeholder="Course default" class="form-control" style="max-width: 180px; padding: 4px 8px; font-size: 13px;">
                                                </div>
                                                <div>
                                                    <span style="font-size: 12px; color: #475569; display: block; margin-bottom: 4px;">Categories who MUST pay under this scheme (unchecked = exempted):</span>
                                                    <div style="display: flex; flex-wrap: wrap; gap: 10px;">
                                                        <?php foreach (['General', 'OBC', 'SC', 'ST', 'EWS'] as $catOpt): ?>
                                                        <label style="display: inline-flex; align-items: center; gap: 4px; font-size: 12px; cursor: pointer; margin: 0;">
                                                            <input type="checkbox" name="scheme_payment_categories[<?php echo $sid; ?>][]" value="<?php echo $catOpt; ?>" <?php echo in_array($catOpt, $sCats, true) ? 'checked' : ''; ?>>
                                                            <?php echo $catOpt; ?>
                                                        </label>
                                                        <?php endforeach; ?>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <p style="color: #6c757d; margin: 0;">
                                    <i class="fas fa-info-circle"></i> No schemes available. 
                                    <a href="<?php echo APP_URL; ?>/schemes_module/admin/manage_schemes.php" style="color: #007bff;">Create schemes</a>
                                </p>
                            <?php endif; ?>
                        </div>
                        <script>
                        function toggleSchemePaymentBox(sid, checked) {
                            var el = document.getElementById('scheme_pay_box_' + sid);
                            if (el) el.style.display = checked ? 'block' : 'none';
                        }
                        function toggleSchemeCustomFields(sid, mode) {
                            var el = document.getElementById('scheme_custom_fields_' + sid);
                            if (el) el.style.display = (mode === 'custom') ? 'block' : 'none';
                        }
                        </script>
                        <div style="margin-top: 12px; padding: 12px; background: #e8f4fd; border: 1px solid #b6d4fe; border-radius: 6px;">
                            <p style="margin: 0 0 10px; font-size: 0.9rem; color: #0c5460;">
                                <i class="fas fa-info-circle"></i>
                                You can tick <strong>multiple</strong> schemes/projects for this course (e.g. Regular + SCSP/TSP).
                                Each student keeps their own scheme; Assign Batch then shows matching batches only.
                            </p>
                            <label style="display: flex; align-items: flex-start; gap: 8px; cursor: pointer; margin-bottom: 10px;">
                                <input type="checkbox" name="sync_student_schemes" id="sync_student_schemes" value="1" checked style="width: 18px; height: 18px; margin-top: 2px;">
                                <span><strong>Sync student schemes</strong> when saving this course</span>
                            </label>
                            <div id="sync_mode_wrap" style="margin-left: 4px;">
                                <label style="display: flex; align-items: flex-start; gap: 8px; cursor: pointer; margin-bottom: 8px;">
                                    <input type="radio" name="sync_student_mode" id="sync_mode_preserve" value="preserve" checked style="margin-top: 3px;">
                                    <span>
                                        <strong>Keep multiple schemes</strong> — students already on a ticked scheme stay as they are
                                        (Regular stays Regular, SCSP stays SCSP).
                                        <br><small class="text-muted">Only students with no scheme / a removed scheme use the fallback below.</small>
                                    </span>
                                </label>
                                <label style="display: flex; align-items: flex-start; gap: 8px; cursor: pointer; margin-bottom: 10px;">
                                    <input type="radio" name="sync_student_mode" id="sync_mode_force" value="force_all" style="margin-top: 3px;">
                                    <span>
                                        <strong>Force all students</strong> to one scheme (use only if this course has a single project)
                                    </span>
                                </label>
                                <label for="sync_to_scheme_id" class="form-label" style="margin-bottom: 4px;" id="sync_to_scheme_label">Fallback scheme (for students without a matching scheme)</label>
                                <select name="sync_to_scheme_id" id="sync_to_scheme_id" class="form-control" style="max-width: 420px;">
                                    <option value="">— Select a ticked scheme —</option>
                                </select>
                            </div>
                        </div>
                        <small class="text-muted">Select one or more schemes/projects for this course</small>
                    </div>
                    
                    <hr style="margin: 24px 0; border-color: #e3f2fd;">
                    <h6 style="color: #0d47a1; margin-bottom: 16px;"><i class="fas fa-link"></i> Registration Link & QR Code</h6>

                    <?php if ($registration_form_column_exists): ?>
                    <div class="form-group" id="registration_form_group" style="margin-bottom: 16px; <?php echo (sub_category_matches($selected_sub_category, 'Workshop') || sub_category_matches($selected_sub_category, 'Awareness Program')) ? '' : 'display: none;'; ?>">
                        <label class="form-label">
                            <i class="fas fa-clipboard-list"></i> Registration Form *
                        </label>
                        <select class="form-select" name="registration_form" id="edit_registration_form">
                            <option value="full" <?php echo $registration_form_display === 'full' ? 'selected' : ''; ?>>
                                Full form (regular 3-step registration)
                            </option>
                            <option value="workshop" <?php echo $registration_form_display === 'workshop' ? 'selected' : ''; ?>>
                                Short form (school workshop, or the separate awareness candidate form)
                            </option>
                        </select>
                        <small class="text-muted" id="registration_form_help">
                            <?php if ($registration_form_display === 'workshop'): ?>
                                Workshop stays the school student form. Awareness and similar programmes open a separate candidate form (candidate name, designation, organisation).
                            <?php else: ?>
                                Students use the full registration wizard.
                            <?php endif; ?>
                        </small>
                        <?php
                        $showPhysicalFormDownload = ($registration_form_display === 'workshop')
                            || sub_category_matches($selected_sub_category, 'Workshop')
                            || sub_category_matches($selected_sub_category, 'Awareness Program');
                        ?>
                        <?php
                        $physicalFormScript = workshopShortFormIsCandidate([
                            'course_sub_category' => $selected_sub_category,
                            'registration_form' => 'workshop',
                        ]) ? 'download_awareness_form.php' : 'download_workshop_form.php';
                        ?>
                        <div id="workshop_physical_form_download" style="margin-top: 12px; <?php echo $showPhysicalFormDownload ? '' : 'display: none;'; ?>">
                            <a href="<?php echo htmlspecialchars($physicalFormScript, ENT_QUOTES, 'UTF-8'); ?>?course_id=<?php echo (int) $course_id; ?>"
                               class="btn btn-outline-primary btn-sm"
                               target="_blank"
                               rel="noopener">
                                <i class="fas fa-file-pdf"></i> Download physical registration form (PDF)
                            </a>
                            <small class="text-muted d-block mt-1">
                                Auto-fills <strong>Course name</strong>, <strong>Course code</strong>, and <strong>Training centre</strong> from this course.
                                Other fields stay blank for offline / handwritten use.
                            </small>
                        </div>
                    </div>
                    <?php endif; ?>
                    
                    <div style="display: grid; grid-template-columns: 2fr 1fr; gap: 16px;">
                        <div class="form-group">
                            <label class="form-label">Apply Link</label>
                            <div style="display: flex; gap: 8px;">
                                <input type="url" class="form-control" name="apply_link" id="edit_apply_link" value="<?php echo htmlspecialchars(course_registration_apply_url($course)); ?>" placeholder="https://..." readonly>
                                <button type="button" class="btn btn-warning" style="white-space: nowrap;" onclick="regenerateTokenLink()">
                                    <i class="fas fa-sync-alt"></i> Regenerate Link
                                </button>
                            </div>
                            <small class="text-muted">Registration link for students (now uses a unique token)</small>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Link Status</label>
                            <div style="padding-top: 8px;">
                                <label style="display: flex; align-items: center; gap: 8px; cursor: pointer;">
                                    <input type="checkbox" name="link_published" id="edit_link_published" value="1" <?php echo ($course['link_published'] ?? 0) ? 'checked' : ''; ?> style="width: 20px; height: 20px;">
                                    <span id="edit_publish_status" style="<?php echo ($course['link_published'] ?? 0) ? 'color: #28a745; font-weight: bold;' : 'color: #dc3545; font-weight: bold;'; ?>">
                                        <?php echo ($course['link_published'] ?? 0) ? '✓ Active' : '✗ Inactive'; ?>
                                    </span>
                                </label>
                            </div>
                            <small class="text-muted"><?php echo ($course['link_published'] ?? 0) ? 'Students can register' : 'Registration disabled'; ?></small>
                        </div>
                    </div>
                    
                    <!-- Enrollment Status is now automatic based on closing date -->
                    <div class="form-group">
                        <label class="form-label">
                            <i class="fas fa-users"></i> Enrollment Status
                        </label>
                        <input type="text" class="form-control" value="<?php 
                            $enrollment_closing_date = $course['enrollment_closing_date'] ?? '';
                            $today = date('Y-m-d');
                            if (!empty($enrollment_closing_date) && $enrollment_closing_date < $today) {
                                echo 'Enrollment Closed';
                            } else {
                                echo 'Enrollment Ongoing';
                            }
                        ?>" readonly>
                        <small class="text-muted">
                            <?php 
                                if (!empty($enrollment_closing_date) && $enrollment_closing_date < $today) {
                                    echo 'Course is not accepting new enrollments';
                                } else {
                                    echo 'Course is accepting new enrollments';
                                }
                            ?>
                        </small>
                    </div>
                        <div class="form-group">
                            <label class="form-label">Status Preview</label>
                            <div style="padding-top: 8px;">
                                <?php
                                    $enrollment_status = $course['enrollment_status'] ?? 'ongoing';
                                    $enrollment_closing_date = $course['enrollment_closing_date'] ?? '';
                                    $today = date('Y-m-d');
                                    $is_closed = false;
                                    if ($enrollment_status === 'closed') {
                                        $is_closed = true;
                                    } elseif (!empty($enrollment_closing_date) && $today > $enrollment_closing_date) {
                                        $is_closed = true;
                                    }
                                ?>
                                <span id="enrollment_preview" style="
                                    padding: 8px 16px;
                                    border-radius: 20px;
                                    font-size: 14px;
                                    font-weight: 600;
                                    display: inline-block;
                                    <?php if (!$is_closed): ?>
                                        background: #d4edda; color: #155724; border: 1px solid #c3e6cb;
                                    <?php else: ?>
                                        background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb;
                                    <?php endif; ?>
                                ">
                                    <?php if (!$is_closed): ?>
                                        <i class="fas fa-check-circle"></i> Enrollment Open
                                        <?php if (!empty($enrollment_closing_date)): ?>
                                            <br><small style="color:#388e3c;">Closes on <?php echo date('d M Y', strtotime($enrollment_closing_date)); ?></small>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <i class="fas fa-times-circle"></i> Enrollment Closed
                                        <?php if (!empty($enrollment_closing_date)): ?>
                                            <br><small style="color:#b58900;">Closed on <?php echo date('d M Y', strtotime($enrollment_closing_date)); ?></small>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </span>
                            </div>
                            <small class="text-muted">How it appears to students</small>
                        </div>
                    </div>
                    
                    <?php if ($payment_column_exists): ?>
                    <div style="display: grid; grid-template-columns: 2fr 1fr; gap: 16px; margin-top: 16px;">
                        <div class="form-group">
                            <label class="form-label">
                                <i class="fas fa-credit-card"></i> Payment Details Requirement *
                            </label>
                            <select class="form-select" name="payment_details_required" id="payment_details_required" required>
                                <option value="optional" <?php echo ($course['payment_details_required'] ?? 'optional') == 'optional' ? 'selected' : ''; ?>>
                                    Optional (Students can skip)
                                </option>
                                <option value="required" <?php echo ($course['payment_details_required'] ?? 'optional') == 'required' ? 'selected' : ''; ?>>
                                    Required (Must fill payment details)
                                </option>
                            </select>
                            <small class="text-muted">
                                <span id="payment_help_text">
                                    <?php if (($course['payment_details_required'] ?? 'optional') == 'optional'): ?>
                                        Students can register without payment details
                                    <?php else: ?>
                                        Students must provide payment information to register
                                    <?php endif; ?>
                                </span>
                            </small>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Payment Preview</label>
                            <div style="padding-top: 8px;">
                                <span id="payment_preview" style="
                                    padding: 8px 16px; 
                                    border-radius: 20px; 
                                    font-size: 14px; 
                                    font-weight: 600;
                                    display: inline-block;
                                    <?php if (($course['payment_details_required'] ?? 'optional') == 'optional'): ?>
                                        background: #d1ecf1; color: #0c5460; border: 1px solid #bee5eb;
                                    <?php else: ?>
                                        background: #fff3cd; color: #856404; border: 1px solid #ffeaa7;
                                    <?php endif; ?>
                                ">
                                    <?php if (($course['payment_details_required'] ?? 'optional') == 'optional'): ?>
                                        <i class="fas fa-info-circle"></i> Payment Optional
                                    <?php else: ?>
                                        <i class="fas fa-exclamation-triangle"></i> Payment Required
                                    <?php endif; ?>
                                </span>
                            </div>
                            <small class="text-muted">How payment section appears</small>
                        </div>
                    </div>
                    <?php endif; ?>

                    <div class="form-group" style="margin-top: 16px;">
                        <?php
                        $edit_required_docs = getCourseRequiredDocumentKeys($conn, $course);
                        echo renderCourseRequiredDocumentsCheckboxes($edit_required_docs, 'required_documents[]', 'edit_req_doc');
                        ?>
                    </div>
                    
                    <div style="background: #e3f2fd; padding: 12px; border-radius: 6px; margin-top: 12px;">
                        <div style="display: flex; justify-content: space-between; align-items: center;">
                            <div>
                                <strong><i class="fas fa-info-circle"></i> Link Preview:</strong> 
                                <span id="link_preview_edit"><?php echo !empty($course['apply_link']) ? htmlspecialchars($course['apply_link']) : 'Click "Generate Link" to create registration URL'; ?></span>
                            </div>
                            <?php if (!empty($course['apply_link'])): ?>
                            <span style="padding: 4px 12px; border-radius: 4px; font-size: 12px; font-weight: bold; <?php echo ($course['link_published'] ?? 0) ? 'background: #d4edda; color: #155724;' : 'background: #f8d7da; color: #721c24;'; ?>">
                                <?php echo ($course['link_published'] ?? 0) ? '✓ ACTIVE' : '✗ INACTIVE'; ?>
                            </span>
                            <?php endif; ?>
                        </div>
                    </div>
                    
                    <?php if (!empty($course['apply_link']) && !($course['link_published'] ?? 0)): ?>
                    <div style="background: #fff3cd; padding: 12px; border-radius: 6px; margin-top: 12px; border-left: 4px solid #ffc107;">
                        <i class="fas fa-exclamation-triangle"></i> <strong>Warning:</strong> This registration link is currently INACTIVE. Students cannot register until you activate it by checking the "Link Status" checkbox above and saving the course.
                    </div>
                    <?php endif; ?>
                    
                    <?php if (!empty($course['qr_code_path'])): ?>
                    <div style="background: #e3f2fd; padding: 16px; border-radius: 6px; margin-top: 12px;">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
                            <strong><i class="fas fa-qrcode"></i> Current QR Code:</strong>
                            <div style="display: flex; gap: 8px;">
                                <button type="button" class="btn btn-warning btn-sm" onclick="regenerateQRCode()" id="regenerate_qr_btn">
                                    <i class="fas fa-sync-alt"></i> Regenerate QR
                                </button>
                                <a href="<?php echo APP_URL . '/' . htmlspecialchars($course['qr_code_path']); ?>" 
                                   download="<?php echo htmlspecialchars($course['course_code'] ?? 'course'); ?>_QR.png" 
                                   class="btn btn-primary btn-sm">
                                    <i class="fas fa-download"></i> Download QR
                                </a>
                            </div>
                        </div>
                        <div style="margin-top: 8px;">
                            <img src="<?php echo APP_URL . '/' . htmlspecialchars($course['qr_code_path']); ?>" 
                                 alt="QR Code" 
                                 id="qr_code_image"
                                 style="max-width: 150px; border: 2px solid #0d47a1; border-radius: 4px;">
                        </div>
                        <small class="text-muted">Generated: <span id="qr_generated_time"><?php echo $course['qr_generated_at'] ? date('d M Y, h:i A', strtotime($course['qr_generated_at'])) : 'N/A'; ?></span></small>
                        <?php $qr_target_url = registration_url_for_qr($course); ?>
                        <?php if ($qr_target_url !== ''): ?>
                        <div style="margin-top: 10px; font-size: 12px; word-break: break-all;">
                            <strong>QR opens:</strong>
                            <a href="<?php echo htmlspecialchars($qr_target_url); ?>" target="_blank" rel="noopener"><?php echo htmlspecialchars($qr_target_url); ?></a>
                        </div>
                        <small class="text-muted">Scan this link on your phone before printing. If it differs from Apply Now, click <strong>Regenerate QR</strong> and download again.</small>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                    
                    <div style="background: #fff3cd; padding: 12px; border-radius: 6px; margin-top: 12px; border-left: 4px solid #ffc107;">
                        <i class="fas fa-lightbulb"></i> <strong>Note:</strong> After changing the registration token or deploying updates, click <strong>Regenerate QR</strong>, download the new PNG, and reprint posters/flyers. Old printed QR codes will not update automatically.
                    </div>
                    
                    <div class="form-group" style="margin-top: 16px;">
                        <label class="form-label">
                            <i class="fas fa-file-pdf"></i> Upload Course Description PDF
                        </label>
                        <input type="file" class="form-control" name="description_pdf" accept=".pdf" id="pdf_upload">
                        <?php if (!empty($course['description_pdf'])): ?>
                        <div style="background: #e8f5e9; padding: 10px; border-radius: 4px; margin-top: 8px; display: flex; justify-content: space-between; align-items: center;">
                            <div>
                                <i class="fas fa-file-pdf" style="color: #d32f2f;"></i>
                                <strong>Current PDF:</strong> 
                                <a href="<?php echo APP_URL . '/' . htmlspecialchars($course['description_pdf']); ?>" 
                                   target="_blank" 
                                   style="color: #1976d2; text-decoration: none;">
                                    <?php echo basename($course['description_pdf']); ?>
                                </a>
                            </div>
                            <div style="display: flex; gap: 8px;">
                                <a href="<?php echo APP_URL . '/' . htmlspecialchars($course['description_pdf']); ?>" 
                                   target="_blank" 
                                   class="btn btn-primary btn-sm">
                                    <i class="fas fa-eye"></i> View
                                </a>
                                <button type="button" 
                                        class="btn btn-danger btn-sm" 
                                        onclick="confirmRemovePDF(<?php echo $course['id']; ?>)">
                                    <i class="fas fa-trash"></i> Remove
                                </button>
                            </div>
                        </div>
                        <small class="text-muted">Upload a new PDF to replace the current one, or click Remove to delete it</small>
                        <?php else: ?>
                        <small class="text-muted">No PDF uploaded yet. Select a PDF file to upload.</small>
                        <?php endif; ?>
                    </div>
                    
                    <div class="form-group" style="margin-top: 16px;">
                        <label class="form-label">
                            <i class="fas fa-image"></i> Upload Course Flyer (JPG/PNG)
                        </label>
                        <input type="file" class="form-control" name="course_flyer" accept=".jpg,.jpeg,.png" id="flyer_upload">
                        <?php if (!empty($course['course_flyer'])):
                            $flyer_rel = $course['course_flyer'];
                            $flyer_disk = __DIR__ . '/../' . $flyer_rel;
                            $flyer_url = APP_URL . '/' . $flyer_rel;
                            $flyer_exists = file_exists($flyer_disk);
                        ?>
                        <div style="background: #e3f2fd; padding: 10px; border-radius: 4px; margin-top: 8px;">
                            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                                <div>
                                    <i class="fas fa-image" style="color: #1976d2;"></i>
                                    <strong>Current Flyer:</strong> 
                                    <span style="color: #1976d2;"><?php echo basename($flyer_rel); ?></span>
                                </div>
                                <div style="display: flex; gap: 8px;">
                                    <?php if ($flyer_exists): ?>
                                    <a href="<?php echo htmlspecialchars($flyer_url); ?>" 
                                       target="_blank" 
                                       class="btn btn-primary btn-sm">
                                        <i class="fas fa-eye"></i> View
                                    </a>
                                    <a href="<?php echo htmlspecialchars($flyer_url); ?>" 
                                       download 
                                       class="btn btn-success btn-sm">
                                        <i class="fas fa-download"></i> Download
                                    </a>
                                    <?php endif; ?>
                                    <button type="button" 
                                            class="btn btn-danger btn-sm" 
                                            onclick="confirmRemoveFlyer(<?php echo $course['id']; ?>)">
                                        <i class="fas fa-trash"></i> Remove
                                    </button>
                                </div>
                            </div>
                            <?php if ($flyer_exists): ?>
                            <div style="margin-top: 8px;">
                                <img src="<?php echo htmlspecialchars($flyer_url); ?>"
                                     alt="Course Flyer Preview" 
                                     style="max-width: 300px; max-height: 400px; border: 2px solid #0d47a1; border-radius: 4px; display: block;">
                            </div>
                            <?php else: ?>
                            <div class="alert alert-warning mb-0 mt-2 py-2 px-3" style="font-size: 0.9rem;">
                                <i class="fas fa-exclamation-triangle"></i>
                                <strong>File missing on server.</strong>
                                The database has <code><?php echo htmlspecialchars($flyer_rel); ?></code> but the image is not on disk
                                (upload may have failed, or the file was lost during server migration).
                                Please upload the flyer again.
                            </div>
                            <?php endif; ?>
                        </div>
                        <small class="text-muted">Upload a new image to replace the current flyer, or click Remove to delete it</small>
                        <?php else: ?>
                        <small class="text-muted">No flyer uploaded yet. Upload a JPG or PNG image (recommended size: 800x1200px)</small>
                        <?php endif; ?>
                    </div>
                    
                    <div style="display: flex; gap: 12px; margin-top: 16px;">
                        <button type="submit" name="update_course" class="btn btn-success">
                            <i class="fas fa-save"></i> Update Course
                        </button>
                        <a href="dashboard.php" class="btn btn-secondary">
                            <i class="fas fa-times"></i> Cancel
                        </a>
                    </div>
                </form>
            </div>
        </div>
    </main>
</div>

<style>
#editSchemeList .scheme-centre-option { display: none; }
#editSchemeList .scheme-centre-option.is-shown { display: flex; }
#editSchemeList .scheme-centre-option.scheme-other-centre { opacity: 0.92; border-left: 3px solid #f59e0b; padding-left: 6px; }
</style>
<script>
function toggleEditCourseMode() {
    var campus = document.getElementById('edit_campus_type');
    var wrap = document.getElementById('edit_delivery_mode_wrap');
    var mode = document.getElementById('edit_delivery_mode');
    if (!campus || !wrap || !mode) {
        return;
    }
    var show = campus.value !== '';
    wrap.style.display = show ? '' : 'none';
    mode.required = show;
    if (!show) {
        mode.value = '';
    }
}
var editCourseShowAllSchemes = <?php echo !empty($editCourseSchemeShowAll) ? 'true' : 'false'; ?>;

function schemeOptionMatchesCentre(centreIds, centreId) {
    if (centreId === '' || centreId === null) {
        return false;
    }
    if (!centreIds || centreIds.length === 0) {
        return true;
    }
    return centreIds.indexOf(String(centreId)) !== -1;
}

function filterEditCourseSchemes() {
    var select = document.getElementById('edit_training_centre');
    var root = document.getElementById('editSchemeList');
    if (!select || !root) {
        return;
    }
    var centreId = select.value || '';
    var shown = 0;
    root.querySelectorAll('.scheme-centre-option').forEach(function (label) {
        var ids = (label.getAttribute('data-centres') || '').split(',').filter(Boolean);
        var box = label.querySelector('input[type="checkbox"]');
        var match = schemeOptionMatchesCentre(ids, centreId);
        var keepChecked = box && box.checked;
        var visible = editCourseShowAllSchemes ? (centreId !== '' || keepChecked) : (match || keepChecked);
        if (editCourseShowAllSchemes && centreId === '' && !keepChecked) {
            visible = false;
        }
        label.classList.toggle('is-shown', visible);
        label.classList.toggle('scheme-other-centre', !!(editCourseShowAllSchemes && centreId !== '' && !match && visible));
        if (visible) {
            shown += 1;
        }
    });
    var hint = document.getElementById('editSchemeCentreHint');
    if (hint) {
        if (centreId === '') {
            hint.textContent = 'Select a training centre to see the schemes and projects for this centre.';
            hint.hidden = false;
        } else if (shown === 0) {
            hint.textContent = 'No schemes are linked to this training centre. In Schemes/Projects, edit each scheme and tick this centre — or ask Master Admin to link them.';
            hint.hidden = false;
        } else if (editCourseShowAllSchemes) {
            hint.textContent = 'All active schemes are listed. Schemes not linked to this centre are still available for admins.';
            hint.hidden = false;
        } else {
            hint.hidden = true;
        }
    }
}
document.addEventListener('DOMContentLoaded', filterEditCourseSchemes);
</script>
<script src="<?php echo APP_URL; ?>/assets/js/toast-notifications.js?v=<?php echo time(); ?>"></script>
<script>
// Modern Confirm Dialog
function showModernConfirm(options) {
    return new Promise((resolve) => {
        const overlay = document.createElement('div');
        overlay.style.cssText = `
            position: fixed; top: 0; left: 0; width: 100%; height: 100%;
            background: rgba(0,0,0,0.5); display: flex; justify-content: center;
            align-items: center; z-index: 10000; animation: fadeIn 0.2s ease;
        `;
        const modal = document.createElement('div');
        modal.style.cssText = `
            background: white; border-radius: 12px; padding: 32px;
            max-width: 440px; width: 90%; box-shadow: 0 8px 32px rgba(0,0,0,0.2);
            animation: slideUp 0.3s ease; text-align: center;
        `;
        const iconColor = options.type === 'warning' ? '#ff9800' : '#f44336';
        modal.innerHTML = `
            <div style="width:64px;height:64px;background:${iconColor}22;border-radius:50%;
                display:flex;align-items:center;justify-content:center;margin:0 auto 20px;">
                <i class="fas fa-exclamation-triangle" style="font-size:32px;color:${iconColor};"></i>
            </div>
            <h3 style="margin:0 0 12px;font-size:22px;font-weight:600;color:#2c3e50;">
                ${options.title || 'Confirm Action'}
            </h3>
            <p style="margin:0 0 28px;font-size:15px;color:#6c757d;line-height:1.6;">
                ${options.message || 'Are you sure?'}
            </p>
            <div style="display:flex;gap:12px;justify-content:center;">
                <button id="cancelBtn" style="padding:12px 28px;border:none;border-radius:6px;
                    font-size:15px;font-weight:500;cursor:pointer;background:#6c757d;color:white;">
                    <i class="fas fa-times"></i> ${options.cancelText || 'Cancel'}
                </button>
                <button id="confirmBtn" style="padding:12px 28px;border:none;border-radius:6px;
                    font-size:15px;font-weight:500;cursor:pointer;background:#f44336;color:white;">
                    <i class="fas fa-check"></i> ${options.confirmText || 'OK'}
                </button>
            </div>
        `;
        overlay.appendChild(modal);
        document.body.appendChild(overlay);
        const style = document.createElement('style');
        style.textContent = `
            @keyframes fadeIn { from{opacity:0} to{opacity:1} }
            @keyframes slideUp { from{transform:translateY(20px);opacity:0} to{transform:translateY(0);opacity:1} }
            #cancelBtn:hover{background:#5a6268;}
            #confirmBtn:hover{background:#d32f2f;}
        `;
        document.head.appendChild(style);
        const cleanup = (result) => {
            document.body.removeChild(overlay);
            document.head.removeChild(style);
            resolve(result);
        };
        document.getElementById('confirmBtn').onclick = () => cleanup(true);
        document.getElementById('cancelBtn').onclick  = () => cleanup(false);
        overlay.onclick = (e) => { if (e.target === overlay) cleanup(false); };
    });
}

// Regenerate Token Link
async function regenerateTokenLink() {
    const confirmed = await showModernConfirm({
        title: 'Regenerate Registration Link?',
        message: 'Are you sure you want to regenerate the registration link? This will invalidate the old link.',
        confirmText: 'Yes, Regenerate', cancelText: 'Cancel', type: 'warning'
    });
    
    if (confirmed) {
        const courseId = <?php echo intval($course['id']); ?>;
        const loadingToast = toast.loading('Regenerating registration link and QR code...');

        const formData = new FormData();
        formData.append('course_id', courseId);

        fetch('regenerate_course_token.php', { method: 'POST', body: formData })
        .then(async function (response) {
            const text = await response.text();
            try {
                return JSON.parse(text);
            } catch (e) {
                throw new Error('Server returned an invalid response. Please refresh and try again.');
            }
        })
        .then(data => {
            toast.remove(loadingToast);
            if (data.success) {
                const linkInput = document.getElementById('edit_apply_link');
                const previewSpan = document.getElementById('link_preview_edit');
                if (linkInput && data.apply_link) linkInput.value = data.apply_link;
                if (previewSpan && data.apply_link) previewSpan.textContent = data.apply_link;
                toast.success(data.qr_target_url
                    ? 'Link and QR regenerated. Scan: ' + data.qr_target_url
                    : (data.message || 'Registration link regenerated successfully!'));
                setTimeout(() => location.reload(), 2000);
            } else {
                toast.error('Error: ' + (data.message || 'Regeneration failed'));
            }
        })
        .catch(err => {
            toast.remove(loadingToast);
            toast.error('Error: ' + err.message);
        });
    }
}

// Regenerate QR Code
window.regenerateQRCode = async function() {
    const courseCodeInput = document.querySelector('input[name="course_code"]');
    const courseCode      = courseCodeInput.value.trim();
    const courseId        = <?php echo intval($course['id']); ?>;
    const regenerateBtn   = document.getElementById('regenerate_qr_btn');

    if (!courseCode) {
        toast.warning('Please enter course code first!');
        courseCodeInput.focus();
        return;
    }

    const confirmed = await showModernConfirm({
        title: 'Regenerate QR Code?',
        message: 'Are you sure you want to regenerate the QR code? The old QR code will be replaced.',
        confirmText: 'OK', cancelText: 'Cancel', type: 'warning'
    });
    if (!confirmed) return;

    regenerateBtn.disabled = true;
    regenerateBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Regenerating...';
    const loadingToast = toast.loading('Regenerating QR code...');

    const formData = new FormData();
    formData.append('course_id', courseId);
    formData.append('course_name', '');
    formData.append('course_code', courseCode);
    formData.append('force_regenerate', '1');

    fetch('generate_link_qr.php', { method: 'POST', body: formData })
        .then(async function (r) {
            const text = await r.text();
            try {
                return JSON.parse(text);
            } catch (e) {
                throw new Error('Server returned an invalid response. Please refresh and try again.');
            }
        })
        .then(data => {
            toast.remove(loadingToast);
            if (data.success) {
                const msg = data.qr_target_url
                    ? 'QR regenerated. It should open: ' + data.qr_target_url
                    : 'QR code regenerated successfully!';
                toast.success(msg, 8000);
                const linkInput = document.getElementById('edit_apply_link');
                const previewSpan = document.getElementById('link_preview_edit');
                if (linkInput && data.apply_link) linkInput.value = data.apply_link;
                if (previewSpan && data.apply_link) previewSpan.textContent = data.apply_link;
                const qrImage = document.getElementById('qr_code_image');
                if (qrImage && data.qr_code_url) qrImage.src = data.qr_code_url + '?t=' + Date.now();
                const timeSpan = document.getElementById('qr_generated_time');
                if (timeSpan) timeSpan.textContent = new Date().toLocaleString('en-US', {
                    day:'2-digit', month:'short', year:'numeric', hour:'2-digit', minute:'2-digit', hour12:true
                });
                setTimeout(() => location.reload(), 2500);
            } else {
                toast.error('Error: ' + (data.message || 'QR regeneration failed'));
            }
        })
        .catch(err => { toast.remove(loadingToast); toast.error('Error: ' + err); })
        .finally(() => {
            regenerateBtn.disabled = false;
            regenerateBtn.innerHTML = '<i class="fas fa-sync-alt"></i> Regenerate QR';
        });
};

// Generate Apply Link (new)
function generateApplyLinkEdit() {
    const courseNameInput = document.querySelector('input[name="course_name"]');
    const courseCodeInput = document.querySelector('input[name="course_code"]');
    const linkInput       = document.getElementById('edit_apply_link');
    const previewSpan     = document.getElementById('link_preview_edit');
    const generateBtn     = event.target;
    const courseName      = courseNameInput.value.trim();
    const courseCode      = courseCodeInput.value.trim();
    const courseId        = <?php echo intval($course['id']); ?>;

    if (!courseName) { toast.warning('Please enter course name first!'); courseNameInput.focus(); return; }
    if (!courseCode) { toast.warning('Please enter course code first!'); courseCodeInput.focus(); return; }

    generateBtn.disabled = true;
    generateBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Generating...';
    const loadingToast = toast.loading('Generating registration link and QR code...');

    const formData = new FormData();
    formData.append('course_id', courseId);
    formData.append('course_name', courseName);
    formData.append('course_code', courseCode);

    fetch('generate_link_qr.php', { method: 'POST', body: formData })
        .then(async function (r) {
            const text = await r.text();
            try {
                return JSON.parse(text);
            } catch (e) {
                throw new Error('Server returned an invalid response. Please refresh and try again.');
            }
        })
        .then(data => {
            toast.remove(loadingToast);
            if (data.success) {
                linkInput.value    = data.apply_link;
                previewSpan.textContent = data.apply_link;
                if (data.qr_code_path) {
                    toast.success(data.message);
                    setTimeout(() => location.reload(), 1500);
                } else {
                    toast.info(data.message);
                }
            } else {
                toast.error('Error: ' + data.message);
            }
        })
        .catch(err => { toast.remove(loadingToast); toast.error('Error: ' + err); })
        .finally(() => {
            generateBtn.disabled = false;
            generateBtn.innerHTML = '<i class="fas fa-magic"></i> Generate Link';
        });
}

// Regenerate Apply Link (existing)
async function regenerateApplyLink() {
    const confirmed = await showModernConfirm({
        title: 'Regenerate Registration Link?',
        message: 'This will create a new registration link and QR code. The old link will stop working. Are you sure?',
        confirmText: 'Yes, Regenerate', cancelText: 'Cancel', type: 'warning'
    });
    if (confirmed) generateApplyLinkEdit();
}

// Confirm Remove PDF
async function confirmRemovePDF(courseId) {
    const confirmed = await showModernConfirm({
        title: 'Remove PDF?',
        message: 'Are you sure you want to remove the course description PDF? This cannot be undone.',
        confirmText: 'Yes, Remove', cancelText: 'Cancel', type: 'warning'
    });
    if (confirmed) window.location.href = 'edit_course.php?id=' + courseId + '&remove_pdf=' + courseId;
}

// Confirm Remove Flyer
async function confirmRemoveFlyer(courseId) {
    const confirmed = await showModernConfirm({
        title: 'Remove Flyer?',
        message: 'Are you sure you want to remove the course flyer image? This cannot be undone.',
        confirmText: 'Yes, Remove', cancelText: 'Cancel', type: 'warning'
    });
    if (confirmed) window.location.href = 'edit_course.php?id=' + courseId + '&remove_flyer=' + courseId;
}

document.addEventListener('DOMContentLoaded', function() {
    // PDF upload validation
    const pdfUpload = document.getElementById('pdf_upload');
    if (pdfUpload) {
        pdfUpload.addEventListener('change', function(e) {
            const file = e.target.files[0];
            if (!file) return;
            if (file.size > 10 * 1024 * 1024) {
                toast.error('PDF file is too large! Maximum size is 10MB.');
                this.value = ''; return;
            }
            if (file.type !== 'application/pdf') {
                toast.error('Please select a valid PDF file!');
                this.value = ''; return;
            }
            toast.success('PDF file selected: ' + file.name);
        });
    }

    // Link published toggle
    const publishCheckbox = document.getElementById('edit_link_published');
    if (publishCheckbox) {
        publishCheckbox.addEventListener('change', function() {
            const statusSpan = document.getElementById('edit_publish_status');
            const smallText  = statusSpan.parentElement.parentElement.nextElementSibling;
            if (this.checked) {
                statusSpan.textContent = '✓ Active';
                statusSpan.style.color = '#28a745';
                smallText.textContent  = 'Students can register';
                toast.success('Registration link activated!');
            } else {
                statusSpan.textContent = '✗ Inactive';
                statusSpan.style.color = '#dc3545';
                smallText.textContent  = 'Registration disabled';
                toast.warning('Registration link deactivated!');
            }
        });
    }

    // Enrollment status change
    const enrollmentSelect = document.getElementById('enrollment_status');
    if (enrollmentSelect) {
        enrollmentSelect.addEventListener('change', function() {
            const preview  = document.getElementById('enrollment_preview');
            const helpText = document.getElementById('enrollment_help_text');
            if (this.value === 'ongoing') {
                preview.innerHTML    = '<i class="fas fa-check-circle"></i> Enrollment Open';
                preview.style.background = '#d4edda';
                preview.style.color      = '#155724';
                preview.style.border     = '1px solid #c3e6cb';
                helpText.textContent = 'Course is accepting new enrollments';
                toast.success('Enrollment status set to ONGOING');
            } else {
                preview.innerHTML    = '<i class="fas fa-times-circle"></i> Enrollment Closed';
                preview.style.background = '#f8d7da';
                preview.style.color      = '#721c24';
                preview.style.border     = '1px solid #f5c6cb';
                helpText.textContent = 'Course is not accepting new enrollments';
                toast.warning('Enrollment status set to CLOSED');
            }
        });
    }

    <?php if ($payment_column_exists): ?>
    // Payment details requirement change
    const paymentSelect = document.getElementById('payment_details_required');
    if (paymentSelect) {
        paymentSelect.addEventListener('change', function() {
            const preview  = document.getElementById('payment_preview');
            const helpText = document.getElementById('payment_help_text');
            if (this.value === 'optional') {
                preview.innerHTML    = '<i class="fas fa-info-circle"></i> Payment Optional';
                preview.style.background = '#d1ecf1';
                preview.style.color      = '#0c5460';
                preview.style.border     = '1px solid #bee5eb';
                helpText.textContent = 'Students can register without payment details';
                toast.info('Payment details set to OPTIONAL');
            } else {
                preview.innerHTML    = '<i class="fas fa-exclamation-triangle"></i> Payment Required';
                preview.style.background = '#fff3cd';
                preview.style.color      = '#856404';
                preview.style.border     = '1px solid #ffeaa7';
                helpText.textContent = 'Students must provide payment information to register';
                toast.warning('Payment details set to REQUIRED');
            }
        });
    }
    <?php endif; ?>

    // NSQF category init
    const currentCategory = '<?php echo addslashes($course['category']); ?>';
    const currentNsqfType = '<?php echo addslashes($selected_sub_category); ?>';
    const nsqfTypeSelectInit = document.getElementById('edit_nsqf_type');
    if (nsqfTypeSelectInit && currentNsqfType) {
        nsqfTypeSelectInit.value = currentNsqfType;
    }
    if (currentNsqfType === 'NSQF Course') {
        handleCategoryChange(currentCategory);
    }
});

// NSQF Template functions
function handleCategoryChange(currentCategory) {
    const categorySelect  = document.getElementById('edit_category');
    const nsqfTypeSelect  = document.getElementById('edit_nsqf_type');
    const templateGroup   = document.getElementById('template_selection_group');
    const courseNameInput = document.querySelector('input[name="course_name"]');
    const eligibilityField = document.getElementById('edit_eligibility');
    const selectedNsqfType = nsqfTypeSelect.value;
    const isNSQFManager = <?php echo (isset($_SESSION['role']) && $_SESSION['role'] === 'nsqf_course_manager') ? 'true' : 'false'; ?>;

    if (selectedNsqfType === 'NSQF Course') {
        if (!isNSQFManager) {
            templateGroup.style.display    = 'block';
            courseNameInput.readOnly       = true;
            courseNameInput.placeholder    = 'Will be filled from template selection';
            eligibilityField.readOnly      = true;
            eligibilityField.placeholder   = 'Will auto-populate from template';
            // request templates for NSQF courses (filtered by selected category)
            const categorySelect = document.getElementById('edit_category');
            fetchNSQFTemplates(categorySelect ? categorySelect.value : '');
        } else {
            templateGroup.style.display    = 'none';
            courseNameInput.readOnly       = false;
            courseNameInput.placeholder    = 'Enter course name';
            eligibilityField.readOnly      = false;
            eligibilityField.placeholder   = 'Enter eligibility criteria';
        }
    } else if (<?php echo json_encode(get_special_subcategories()); ?>.includes(selectedNsqfType)) {
        // Handle special sub-categories
        templateGroup.style.display    = 'none';
        courseNameInput.readOnly       = false;
        eligibilityField.readOnly      = false;
        
        // Set appropriate placeholders based on sub-category
        if (selectedNsqfType === 'Internship Program') {
            courseNameInput.placeholder    = 'Enter internship program name';
            eligibilityField.placeholder   = 'Enter eligibility criteria for internship';
        } else if (selectedNsqfType === 'Awareness Program') {
            courseNameInput.placeholder    = 'Enter awareness program name';
            eligibilityField.placeholder   = 'e.g., Class 1–10 or open to all';
        } else if (selectedNsqfType === 'FDP Program') {
            courseNameInput.placeholder    = 'Enter FDP program name';
            eligibilityField.placeholder   = 'Enter eligibility criteria for FDP';
        } else if (selectedNsqfType === 'Workshop') {
            courseNameInput.placeholder    = 'Enter workshop name';
            eligibilityField.placeholder   = 'e.g., Class 1–10 or higher students';
        } else if (selectedNsqfType === 'Govt/Corporate Training') {
            courseNameInput.placeholder    = 'Enter training program name';
            eligibilityField.placeholder   = 'Enter eligibility criteria for training';
        } else if (selectedNsqfType === 'Boot Camps') {
            courseNameInput.placeholder    = 'Enter boot camp name';
            eligibilityField.placeholder   = 'e.g., Basic computer knowledge or as per boot camp theme';
        }
    } else {
        templateGroup.style.display    = 'none';
        courseNameInput.readOnly       = false;
        courseNameInput.placeholder    = 'Enter course name';
        eligibilityField.readOnly      = false;
        eligibilityField.placeholder   = 'Enter eligibility criteria';
    }
}

function fetchNSQFTemplates(category) {
    fetch('get_nsqf_templates.php?category=' + encodeURIComponent(category))
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                populateTemplateDropdown(data.templates);
            } else {
                toast.error('Error loading course templates. Please try again.');
            }
        })
        .catch(() => toast.error('Error loading course templates. Please check your connection.'));
}

function populateTemplateDropdown(templates) {
    const templateSelect = document.getElementById('course_name_template');
    templateSelect.innerHTML = '<option value="">-- Select NSQF Course Name --</option>';
    templates.forEach(template => {
        const option = document.createElement('option');
        option.value = template.id;
        option.textContent = template.course_name;
        option.dataset.eligibility = template.eligibility;
        templateSelect.appendChild(option);
    });
}

function handleTemplateSelection() {
    const templateSelect   = document.getElementById('course_name_template');
    const selectedOption   = templateSelect.options[templateSelect.selectedIndex];
    const eligibilityField = document.getElementById('edit_eligibility');
    const courseNameInput  = document.querySelector('input[name="course_name"]');

    if (selectedOption.value && selectedOption.dataset.eligibility) {
        eligibilityField.value = selectedOption.dataset.eligibility;
        courseNameInput.value  = selectedOption.textContent;
        toast.success('Template selected: ' + selectedOption.textContent);
    } else {
        eligibilityField.value = '';
        courseNameInput.value  = '';
    }
}

// Handle sub-category changes while keeping main category visible.
function handleSubcategoryChange() {
    const nsqfTypeSelect = document.getElementById('edit_nsqf_type');
    const categoryFieldGroup = document.getElementById('category_field_group');
    const categorySelect = document.getElementById('edit_category');

    if (categoryFieldGroup) {
        categoryFieldGroup.style.display = 'block';
    }
    if (categorySelect) {
        categorySelect.required = true;
    }

    updateRegistrationFormForSubcategory(false);
    
    // Call the original handler to update template options if needed
    handleCategoryChange(categorySelect.value);
}

function updateRegistrationFormForSubcategory(forceWorkshopDefault) {
    const nsqfTypeSelect = document.getElementById('edit_nsqf_type');
    const regFormGroup = document.getElementById('registration_form_group');
    const regFormSelect = document.getElementById('edit_registration_form');
    const regFormHelp = document.getElementById('registration_form_help');
    const eligibilityField = document.getElementById('edit_eligibility');

    if (!regFormGroup || !regFormSelect) {
        return;
    }

    const opt = nsqfTypeSelect ? nsqfTypeSelect.options[nsqfTypeSelect.selectedIndex] : null;
    const catalogForm = opt && opt.getAttribute('data-form') === 'workshop' ? 'workshop' : 'full';
    const catalogNote = opt ? (opt.getAttribute('data-note') || '') : '';
    const usesShortForm = catalogForm === 'workshop';

    regFormGroup.style.display = 'block';
    if (usesShortForm) {
        if (forceWorkshopDefault) {
            regFormSelect.value = 'workshop';
        }
        if (regFormHelp) {
            regFormHelp.textContent = (catalogNote ? catalogNote + ' ' : '') + 'Students see the short form. Same Apply link — redirected automatically.';
        }
        if (eligibilityField && !eligibilityField.value.trim()) {
            eligibilityField.placeholder = 'e.g., Class 1–10 students, or 11th/12th/Diploma/Graduation';
        }
        const physDl = document.getElementById('workshop_physical_form_download');
        if (physDl) {
            physDl.style.display = 'block';
        }
    } else {
        const physDl = document.getElementById('workshop_physical_form_download');
        if (physDl) {
            physDl.style.display = 'none';
        }
        if (forceWorkshopDefault) {
            regFormSelect.value = 'full';
        }
        if (regFormHelp) {
            regFormHelp.textContent = (catalogNote ? catalogNote + ' ' : '') + 'Students use the long registration form.';
        }
    }
}

function prepareFormSubmission() {
    return true;
}

// Add event listener for sub-category field changes
document.addEventListener('DOMContentLoaded', function() {
    const nsqfTypeSelect = document.getElementById('edit_nsqf_type');
    if (nsqfTypeSelect) {
        nsqfTypeSelect.addEventListener('change', function() {
            handleSubcategoryChange();
            updateRegistrationFormForSubcategory(true);
        });
        handleSubcategoryChange();
    }

    const regFormSelect = document.getElementById('edit_registration_form');
    if (regFormSelect) {
        regFormSelect.addEventListener('change', function() {
            const regFormHelp = document.getElementById('registration_form_help');
            if (!regFormHelp) {
                return;
            }
            if (this.value === 'workshop') {
                regFormHelp.textContent = 'Students see the short workshop form (name, class, school, photo, etc.). Same Apply link — they are redirected automatically.';
                const physDl = document.getElementById('workshop_physical_form_download');
                if (physDl) {
                    physDl.style.display = 'block';
                }
            } else {
                regFormHelp.textContent = 'Students use the full registration wizard.';
                const physDl = document.getElementById('workshop_physical_form_download');
                if (physDl) {
                    const nsqf = document.getElementById('edit_nsqf_type');
                    const keep = nsqf && ['Workshop', 'Awareness Program'].includes(nsqf.value);
                    physDl.style.display = keep ? 'block' : 'none';
                }
            }
        });
    }
    
    // Add form submission handler
    const form = document.querySelector('form');
    if (form) {
        form.addEventListener('submit', function(e) {
            prepareFormSubmission();
        });
    }
});
</script>

<script>
/**
 * AUTO-GENERATE COURSE CODE FEATURE WITH SMART DUPLICATE HANDLING
 * Generates meaningful course codes based on course name
 * Automatically adds sequential numbers if duplicate found (PP01-2026, PP02-2026, etc.)
 */

// Function to generate course code from course name
function generateCodeFromName(courseName) {
    if (!courseName || courseName.trim() === '') {
        return '';
    }
    
    // Remove special characters and extra spaces
    courseName = courseName.trim().toUpperCase();
    
    // Common words to ignore
    const ignoreWords = ['THE', 'OF', 'IN', 'ON', 'AT', 'TO', 'FOR', 'AND', 'OR', 'A', 'AN'];
    
    // Split into words
    const words = courseName.split(/\s+/).filter(word => word.length > 0);
    
    let code = '';
    let abbreviation = '';
    
    // Strategy 1: Try to extract acronym from significant words
    const significantWords = words.filter(word => !ignoreWords.includes(word));
    
    if (significantWords.length > 0) {
        // Take first letter of each significant word (up to 5 letters)
        abbreviation = significantWords
            .slice(0, 5)
            .map(word => word[0])
            .join('');
        
        // If abbreviation is too short, add more letters from first word
        if (abbreviation.length < 3 && significantWords[0].length >= 3) {
            abbreviation = significantWords[0].substring(0, 3).toUpperCase();
        }
    } else {
        // Fallback: use first 3-4 letters of first word
        abbreviation = words[0].substring(0, Math.min(4, words[0].length)).toUpperCase();
    }
    
    // Add current year
    const currentYear = new Date().getFullYear();
    code = abbreviation + '-' + currentYear;
    
    return {
        code: code,
        abbreviation: abbreviation
    };
}

// Function to check if code exists and get next available number
async function getUniqueCode(baseCode, baseAbbreviation, currentCourseId = null) {
    try {
        // Check if base code exists
        const response = await fetch('check_course_code.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
            },
            body: JSON.stringify({
                code: baseCode,
                abbreviation: baseAbbreviation,
                exclude_id: currentCourseId
            })
        });
        
        const result = await response.json();
        
        if (!result.exists) {
            // Code is unique, return as is
            return {
                code: baseCode,
                abbreviation: baseAbbreviation
            };
        }
        
        // Code exists, find next available number
        let counter = 1;
        let uniqueCode = '';
        let uniqueAbbr = '';
        let found = false;
        
        while (!found && counter <= 99) {
            const paddedNumber = counter.toString().padStart(2, '0');
            uniqueCode = baseAbbreviation + paddedNumber + '-' + new Date().getFullYear();
            uniqueAbbr = baseAbbreviation + paddedNumber;
            
            const checkResponse = await fetch('check_course_code.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({
                    code: uniqueCode,
                    abbreviation: uniqueAbbr,
                    exclude_id: currentCourseId
                })
            });
            
            const checkResult = await checkResponse.json();
            
            if (!checkResult.exists) {
                found = true;
                return {
                    code: uniqueCode,
                    abbreviation: uniqueAbbr
                };
            }
            
            counter++;
        }
        
        // If we reach here, return with high number
        return {
            code: baseAbbreviation + '99-' + new Date().getFullYear(),
            abbreviation: baseAbbreviation + '99'
        };
        
    } catch (error) {
        console.error('Error checking code uniqueness:', error);
        // Return base code if check fails
        return {
            code: baseCode,
            abbreviation: baseAbbreviation
        };
    }
}

// Auto-generate as user types (with debounce)
let typingTimer;
const typingDelay = 500; // milliseconds

function autoGenerateCourseCode() {
    clearTimeout(typingTimer);
    typingTimer = setTimeout(async function() {
        const courseNameInput = document.getElementById('edit_course_name');
        const courseCodeInput = document.getElementById('edit_course_code');
        const manualCheckbox = document.getElementById('edit_manual_code');
        
        // Only auto-generate if not in manual mode
        if (!manualCheckbox.checked && courseNameInput && courseCodeInput) {
            const courseName = courseNameInput.value;
            const generated = generateCodeFromName(courseName);
            
            if (generated.code) {
                const courseId = new URLSearchParams(window.location.search).get('id');
                const uniqueCode = await getUniqueCode(generated.code, generated.abbreviation, courseId);
                courseCodeInput.value = uniqueCode.code;
            }
        }
    }, typingDelay);
}

// Regenerate button click
async function regenerateCourseCode() {
    const courseNameInput = document.getElementById('edit_course_name');
    const courseCodeInput = document.getElementById('edit_course_code');
    if (courseNameInput && courseCodeInput) {
        const courseName = courseNameInput.value;
        const generated = generateCodeFromName(courseName);
        
        if (generated.code) {
            const courseId = new URLSearchParams(window.location.search).get('id');
            const uniqueCode = await getUniqueCode(generated.code, generated.abbreviation, courseId);
            courseCodeInput.value = uniqueCode.code;
            toast.success('Course code regenerated: ' + uniqueCode.code, 3000);
        } else {
            toast.error('Please enter a course name first', 3000);
        }
    }
}

// Toggle manual editing mode
function toggleManualCode() {
    const manualCheckbox = document.getElementById('edit_manual_code');
    const courseCodeInput = document.getElementById('edit_course_code');
    if (manualCheckbox && courseCodeInput) {
        if (manualCheckbox.checked) {
            courseCodeInput.removeAttribute('readonly');
            courseCodeInput.focus();
            toast.info('Manual editing enabled. You can now edit the course code.', 3000);
        } else {
            courseCodeInput.setAttribute('readonly', 'readonly');
            regenerateCourseCode();
        }
    }
}

// Initialize on page load
document.addEventListener('DOMContentLoaded', function() {
    // If course code is empty, generate it from course name
    const courseCodeInput = document.getElementById('edit_course_code');
    const courseNameInput = document.getElementById('edit_course_name');
    
    if (courseCodeInput && courseNameInput) {
        // If code is empty or looks auto-generated, enable auto-generation
        if (!courseCodeInput.value || courseCodeInput.value.includes('-')) {
            // Auto-generate on load if empty
            if (!courseCodeInput.value) {
                autoGenerateCourseCode();
            }
        } else {
            // If code exists and doesn't look auto-generated, assume it's manual
            document.getElementById('edit_manual_code').checked = true;
            courseCodeInput.removeAttribute('readonly');
        }
    }
});
</script>

<script>
(function () {
    function checkedSchemes() {
        return Array.prototype.slice.call(document.querySelectorAll('.course-scheme-checkbox:checked'));
    }

    function refreshSyncSchemeOptions(preferId) {
        var select = document.getElementById('sync_to_scheme_id');
        if (!select) return;
        var checked = checkedSchemes();
        var prev = preferId || select.value;
        select.innerHTML = '';
        if (checked.length === 0) {
            var empty = document.createElement('option');
            empty.value = '';
            empty.textContent = '— Tick a scheme first —';
            select.appendChild(empty);
            return;
        }
        checked.forEach(function (cb) {
            var opt = document.createElement('option');
            opt.value = cb.value;
            opt.textContent = cb.getAttribute('data-label') || ('Scheme #' + cb.value);
            select.appendChild(opt);
        });
        if (prev && checked.some(function (cb) { return String(cb.value) === String(prev); })) {
            select.value = String(prev);
        } else {
            select.value = checked[0].value;
        }
    }

    function refreshSyncModeUi() {
        var count = checkedSchemes().length;
        var preserve = document.getElementById('sync_mode_preserve');
        var force = document.getElementById('sync_mode_force');
        var label = document.getElementById('sync_to_scheme_label');
        if (!preserve || !force) return;

        if (count <= 1) {
            force.checked = true;
            if (label) label.textContent = 'Scheme to apply to all enrolled students';
        } else {
            // Multiple schemes: keep each student's project (Regular + SCSP/TSP, etc.)
            if (!force.checked && !preserve.checked) {
                preserve.checked = true;
            }
            if (!document.querySelector('input[name="sync_student_mode"]:checked')) {
                preserve.checked = true;
            }
            // Prefer preserve when user just added a second scheme
            if (count > 1 && force.checked === false) {
                preserve.checked = true;
            }
            if (label) {
                label.textContent = force.checked
                    ? 'Force all students to this scheme'
                    : 'Fallback scheme (only for students without a matching ticked scheme)';
            }
        }
    }

    document.addEventListener('DOMContentLoaded', function () {
        refreshSyncSchemeOptions();
        refreshSyncModeUi();
        // On load with 2+ schemes, default to preserve
        if (checkedSchemes().length > 1) {
            var preserve = document.getElementById('sync_mode_preserve');
            if (preserve) preserve.checked = true;
            refreshSyncModeUi();
        }
        document.querySelectorAll('.course-scheme-checkbox').forEach(function (cb) {
            cb.addEventListener('change', function () {
                refreshSyncSchemeOptions(cb.checked ? cb.value : null);
                if (checkedSchemes().length > 1) {
                    var preserve = document.getElementById('sync_mode_preserve');
                    if (preserve) preserve.checked = true;
                }
                refreshSyncModeUi();
            });
        });
        document.querySelectorAll('input[name="sync_student_mode"]').forEach(function (r) {
            r.addEventListener('change', refreshSyncModeUi);
        });
    });
})();
</script>

<?php echo courseRequiredDocumentsAdminScript(); ?>

</body>
</html>
<?php $conn->close(); ?>