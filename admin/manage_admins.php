<?php
session_start();
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Check if admin is logged in
if (!isset($_SESSION['admin']) || !isset($_SESSION['admin_role'])) {
    header("Location: login.php");
    exit();
}

// Only master_admin can access this page
if ($_SESSION['admin_role'] !== 'master_admin') {
    $_SESSION['message'] = "Access denied. Only Master Admins can manage admin accounts.";
    $_SESSION['message_type'] = "danger";
    header("Location: dashboard.php");
    exit();
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/theme_loader.php';
require_once __DIR__ . '/../includes/url_helper.php';
require_once __DIR__ . '/../includes/sidebar_theme_helper.php';
require_once __DIR__ . '/../includes/admin_assets.php';
require_once __DIR__ . '/../includes/session_manager.php';
require_once __DIR__ . '/../includes/teaching_access.php';

ensureAdminRoleEnum($conn);

// PHPMailer for OTP
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require __DIR__ . '/../libraries/PHPMailer/src/Exception.php';
require __DIR__ . '/../libraries/PHPMailer/src/PHPMailer.php';
require __DIR__ . '/../libraries/PHPMailer/src/SMTP.php';
require_once __DIR__ . '/../includes/phpmailer_smtp.php';
require_once __DIR__ . '/../includes/otp_mail_helper.php';
require_once __DIR__ . '/../includes/otp_logger.php';

$success_message = "";
$error_message = "";
$show_otp_form = false;
$show_password_form = false;
$reset_otp_delivery_hint = '';

function manageAdminsPageUrl(array $query = []): string
{
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/admin/manage_admins.php'));
    if ($host !== '') {
        $base = $scheme . '://' . $host . $script;
    } elseif (function_exists('app_url')) {
        $base = app_url('admin/manage_admins');
    } else {
        $base = 'manage_admins.php';
    }
    if ($query === []) {
        return $base;
    }
    return $base . '?' . http_build_query($query);
}

/** Same-page form POST target (keeps ?password_reset= query on the current host). */
function manageAdminsFormAction(array $query = []): string
{
    if ($query === []) {
        return '';
    }
    return '?' . http_build_query($query);
}

function clearAdminPasswordResetSession(): void
{
    unset(
        $_SESSION['reset_otp'],
        $_SESSION['reset_otp_time'],
        $_SESSION['reset_admin_id'],
        $_SESSION['reset_admin_username'],
        $_SESSION['reset_admin_email'],
        $_SESSION['reset_flash_success'],
        $_SESSION['reset_flash_error']
    );
}

function adminPasswordResetSessionExpired(): bool
{
    if (empty($_SESSION['reset_otp_time'])) {
        return true;
    }
    return (time() - (int) $_SESSION['reset_otp_time']) > 600;
}

function manageAdminsMaskEmail(string $email): string
{
    $email = trim($email);
    if ($email === '' || strpos($email, '@') === false) {
        return 'the registered email';
    }
    [$local, $domain] = explode('@', $email, 2);
    $head = substr($local, 0, min(2, strlen($local)));
    $tail = strlen($local) > 4 ? substr($local, -2) : '';
    return $head . str_repeat('*', max(3, strlen($local) - strlen($head) - strlen($tail))) . $tail . '@' . $domain;
}

// Drop expired reset flows so Manage Admins does not reopen the OTP modal on every visit.
if (!empty($_SESSION['reset_otp']) && adminPasswordResetSessionExpired()) {
    clearAdminPasswordResetSession();
}

// Cancel password reset (GET link from modal X or POST button).
if (isset($_GET['cancel_reset']) || isset($_POST['cancel_reset'])) {
    clearAdminPasswordResetSession();
    $_SESSION['message'] = 'Password reset cancelled.';
    $_SESSION['message_type'] = 'info';
    header('Location: ' . manageAdminsPageUrl());
    exit();
}

/**
 * @return array{ok:bool,error:string}
 */
function sendResetOTP(string $toEmail, string $otp, string $username): array
{
    $toEmail = trim($toEmail);
    if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'This admin account has no valid email address. Update the email first.'];
    }

    $subject = 'Password Reset OTP - NIELIT Bhubaneswar Admin';
    $plainBody = "NIELIT Bhubaneswar — Admin Password Reset\n\n"
        . "Dear {$username},\n\n"
        . "Your One-Time Password (OTP) is: {$otp}\n\n"
        . "This OTP is valid for 10 minutes. Do not share this code with anyone.\n\n"
        . "NIELIT Bhubaneswar Center";
    $htmlBody = '
        <div style="font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; padding: 20px; background: #f8fafc; border-radius: 10px;">
            <div style="background: linear-gradient(135deg, #2563eb 0%, #3b82f6 100%); padding: 30px; text-align: center; border-radius: 10px 10px 0 0;">
                <h2 style="color: white; margin: 0;">NIELIT Bhubaneswar</h2>
                <p style="color: rgba(255,255,255,0.9); margin: 10px 0 0 0;">Admin Password Reset</p>
            </div>
            <div style="background: white; padding: 30px; border-radius: 0 0 10px 10px;">
                <p style="font-size: 16px; color: #1e293b;">Dear ' . htmlspecialchars($username) . ',</p>
                <p style="font-size: 14px; color: #64748b;">A password reset has been requested for your admin account. Your OTP is:</p>
                <div style="background: #f1f5f9; padding: 20px; text-align: center; border-radius: 8px; margin: 20px 0;">
                    <h1 style="color: #2563eb; margin: 0; font-size: 36px; letter-spacing: 8px;">' . htmlspecialchars($otp) . '</h1>
                </div>
                <p style="font-size: 13px; color: #64748b;">This OTP is valid for 10 minutes. Do not share this code with anyone.</p>
            </div>
        </div>';

    $result = sendOtpPhpMail($toEmail, $subject, $htmlBody, $plainBody);
    if (!empty($result['ok'])) {
        if (function_exists('logOTP')) {
            logOTP($toEmail, $otp, 'Admin Password Reset', $username, 'sent');
        }
        return ['ok' => true, 'error' => ''];
    }

    error_log('Password reset OTP email failed: ' . ($result['error'] ?? 'unknown'));
    if (function_exists('logOTP')) {
        logOTP($toEmail, $otp, 'Admin Password Reset', $username, 'failed');
    }
    return ['ok' => false, 'error' => $result['error'] ?? 'SMTP send failed.'];
}

// Step 1: Send OTP
if (isset($_POST['send_reset_otp'])) {
    $admin_id = intval($_POST['admin_id']);
    
    if ($admin_id == $_SESSION['admin_id']) {
        $error_message = "You cannot reset your own password here. Use 'Change Password' instead.";
    } else {
        // Get admin details
        $stmt = $conn->prepare("SELECT username, email FROM admin WHERE id = ?");
        $stmt->bind_param("i", $admin_id);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result && $result->num_rows > 0) {
            $admin = $result->fetch_assoc();
            
            // Generate OTP
            $otp = rand(100000, 999999);
            
            // Store in session
            $_SESSION['reset_admin_id'] = $admin_id;
            $_SESSION['reset_admin_username'] = $admin['username'];
            $_SESSION['reset_admin_email'] = trim((string) ($admin['email'] ?? ''));
            $_SESSION['reset_otp'] = $otp;
            $_SESSION['reset_otp_time'] = time();

            $sent = sendResetOTP($_SESSION['reset_admin_email'], (string) $otp, $admin['username']);
            if (!empty($sent['ok'])) {
                $hint = function_exists('otpMailDeliveryHintForRecipient')
                    ? otpMailDeliveryHintForRecipient($_SESSION['reset_admin_email'])
                    : '';
                $_SESSION['reset_flash_success'] = 'OTP sent to ' . manageAdminsMaskEmail($_SESSION['reset_admin_email']) . '.' . $hint;
                header('Location: ' . manageAdminsPageUrl(['password_reset' => 'otp']));
                exit();
            }
            clearAdminPasswordResetSession();
            $error_message = 'Failed to send OTP. ' . trim((string) ($sent['error'] ?? 'Please try again.'));
        } else {
            $error_message = "Admin not found.";
        }
        
        $stmt->close();
    }
}

// Step 2: Verify OTP
if (isset($_POST['verify_reset_otp'])) {
    $input_otp = trim($_POST['otp'] ?? '');
    
    if (!isset($_SESSION['reset_otp']) || !isset($_SESSION['reset_otp_time'])) {
        clearAdminPasswordResetSession();
        $_SESSION['message'] = 'Password reset session expired. Click Reset Password to start again.';
        $_SESSION['message_type'] = 'warning';
        header('Location: ' . manageAdminsPageUrl());
        exit();
    } elseif (adminPasswordResetSessionExpired()) {
        clearAdminPasswordResetSession();
        $_SESSION['message'] = 'OTP expired. Click Reset Password again to send a new code.';
        $_SESSION['message_type'] = 'warning';
        header('Location: ' . manageAdminsPageUrl());
        exit();
    }
    $input_otp = preg_replace('/\D/', '', $input_otp);
    if (strlen($input_otp) < 4) {
        $_SESSION['reset_flash_error'] = 'Enter the 6-digit OTP from the email.';
        header('Location: ' . manageAdminsPageUrl(['password_reset' => 'otp']));
        exit();
    } elseif (hash_equals((string) $_SESSION['reset_otp'], $input_otp)) {
        unset($_SESSION['reset_otp'], $_SESSION['reset_otp_time']);
        $_SESSION['reset_flash_success'] = 'OTP verified. Enter the new password below.';
        header('Location: ' . manageAdminsPageUrl(['password_reset' => 'password']));
        exit();
    } else {
        $_SESSION['reset_flash_error'] = 'Invalid OTP. Please try again.';
        header('Location: ' . manageAdminsPageUrl(['password_reset' => 'otp']));
        exit();
    }
}

// Step 3: Set new password
if (isset($_POST['set_new_password'])) {
    $new_password = $_POST['new_password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';
    
    if (!isset($_SESSION['reset_admin_id'])) {
        $error_message = "Session expired. Please start again.";
    } elseif (empty($new_password) || empty($confirm_password)) {
        $error_message = "Please fill in both password fields.";
        $show_password_form = true;
    } elseif ($new_password !== $confirm_password) {
        $error_message = "Passwords do not match.";
        $show_password_form = true;
    } elseif (strlen($new_password) < 8) {
        $error_message = "Password must be at least 8 characters long.";
        $show_password_form = true;
    } else {
        $admin_id = $_SESSION['reset_admin_id'];
        $username = $_SESSION['reset_admin_username'];
        $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
        
        $stmt = $conn->prepare("UPDATE admin SET password = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
        $stmt->bind_param("si", $hashed_password, $admin_id);
        
        if ($stmt->execute()) {
            clearAdminPasswordResetSession();
            $_SESSION['message'] = 'Password reset successfully for admin: ' . $username;
            $_SESSION['message_type'] = 'success';
            header('Location: ' . manageAdminsPageUrl());
            exit();
        } else {
            $error_message = "Failed to update password: " . $conn->error;
            $show_password_form = true;
        }
        
        $stmt->close();
    }
}

// Resend OTP
if (isset($_POST['resend_reset_otp'])) {
    if (!isset($_SESSION['reset_admin_id'])) {
        $error_message = "Session expired. Please start again.";
    } else {
        $admin_id = $_SESSION['reset_admin_id'];
        
        $stmt = $conn->prepare("SELECT username, email FROM admin WHERE id = ?");
        $stmt->bind_param("i", $admin_id);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result && $result->num_rows > 0) {
            $admin = $result->fetch_assoc();
            $otp = rand(100000, 999999);
            
            $_SESSION['reset_otp'] = $otp;
            $_SESSION['reset_otp_time'] = time();
            
            $_SESSION['reset_admin_email'] = trim((string) ($admin['email'] ?? ''));
            $sent = sendResetOTP($_SESSION['reset_admin_email'], (string) $otp, $admin['username']);
            if (!empty($sent['ok'])) {
                $hint = function_exists('otpMailDeliveryHintForRecipient')
                    ? otpMailDeliveryHintForRecipient($_SESSION['reset_admin_email'])
                    : '';
                $_SESSION['reset_flash_success'] = 'OTP resent to ' . manageAdminsMaskEmail($_SESSION['reset_admin_email']) . '.' . $hint;
                header('Location: ' . manageAdminsPageUrl(['password_reset' => 'otp']));
                exit();
            }
            $_SESSION['reset_flash_error'] = 'Failed to resend OTP. ' . trim((string) ($sent['error'] ?? ''));
            header('Location: ' . manageAdminsPageUrl(['password_reset' => 'otp']));
            exit();
        }
        
        $stmt->close();
    }
}

// Resume OTP / password step after PRG redirect (GET only).
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['password_reset'])) {
    $step = (string) $_GET['password_reset'];
    if ($step === 'otp' && !empty($_SESSION['reset_otp']) && !adminPasswordResetSessionExpired()) {
        $show_otp_form = true;
        if ($success_message === '' && !empty($_SESSION['reset_flash_success'])) {
            $success_message = (string) $_SESSION['reset_flash_success'];
        }
        if ($error_message === '' && !empty($_SESSION['reset_flash_error'])) {
            $error_message = (string) $_SESSION['reset_flash_error'];
        }
        unset($_SESSION['reset_flash_success'], $_SESSION['reset_flash_error']);
        $reset_otp_delivery_hint = function_exists('otpMailDeliveryHintForRecipient')
            ? otpMailDeliveryHintForRecipient((string) ($_SESSION['reset_admin_email'] ?? ''))
            : '';
    } elseif ($step === 'password' && !empty($_SESSION['reset_admin_id']) && empty($_SESSION['reset_otp'])) {
        $show_password_form = true;
        if ($success_message === '' && !empty($_SESSION['reset_flash_success'])) {
            $success_message = (string) $_SESSION['reset_flash_success'];
        }
        unset($_SESSION['reset_flash_success']);
    } elseif ($step === 'otp' && !empty($_SESSION['reset_flash_error'])) {
        $show_otp_form = !empty($_SESSION['reset_otp']) && !adminPasswordResetSessionExpired();
        $error_message = (string) $_SESSION['reset_flash_error'];
        unset($_SESSION['reset_flash_error']);
    } else {
        header('Location: ' . manageAdminsPageUrl());
        exit();
    }
}

if (!empty($_SESSION['message'])) {
    $flashType = (string) ($_SESSION['message_type'] ?? 'info');
    if ($flashType === 'danger' || $flashType === 'error') {
        $error_message = (string) $_SESSION['message'];
    } else {
        $success_message = (string) $_SESSION['message'];
    }
    unset($_SESSION['message'], $_SESSION['message_type']);
}

// Handle role update
if (isset($_POST['update_role'])) {
    $admin_id = intval($_POST['admin_id']);
    $new_role = $_POST['role'];
    
    // Whitelist valid roles
    $allowed_roles = ['master_admin', 'course_coordinator', 'assistant_course_coordinator', 'faculty', 'nsqf_course_manager', 'front_office_desk', 'placement_coordinator', 'data_entry_operator', 'report_viewer'];
    
    // Prevent changing own role
    if ($admin_id == $_SESSION['admin_id']) {
        $error_message = "You cannot change your own role.";
    } elseif (!in_array($new_role, $allowed_roles)) {
        $error_message = "Invalid role selected.";
    } else {
        $stmt = $conn->prepare("UPDATE admin SET role = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
        $stmt->bind_param("si", $new_role, $admin_id);
        
        if ($stmt->execute()) {
            $success_message = "Admin role updated successfully!";
            invalidate_admin_session($admin_id);
        } else {
            // If update fails, likely the enum doesn't have this value yet
            if (strpos($conn->error, 'Data truncated') !== false || $stmt->affected_rows === 0) {
                // Auto-run migration to add the role
                ensureAdminRoleEnum($conn);
                
                // Retry
                $stmt2 = $conn->prepare("UPDATE admin SET role = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
                $stmt2->bind_param("si", $new_role, $admin_id);
                if ($stmt2->execute()) {
                    $success_message = "Admin role updated successfully!";
                    invalidate_admin_session($admin_id);
                } else {
                    $error_message = "Failed to update role: " . $conn->error;
                }
                $stmt2->close();
            } else {
                $error_message = "Failed to update role: " . $conn->error;
            }
        }
        $stmt->close();
    }
}

// Handle admin deletion
if (isset($_POST['delete_admin'])) {
    $admin_id = intval($_POST['admin_id']);
    
    // Prevent deleting own account
    if ($admin_id == $_SESSION['admin_id']) {
        $error_message = "You cannot delete your own account.";
    } else {
        $stmt = $conn->prepare("DELETE FROM admin WHERE id = ?");
        $stmt->bind_param("i", $admin_id);
        
        if ($stmt->execute()) {
            $success_message = "Admin account deleted successfully!";
        } else {
            $error_message = "Failed to delete admin: " . $conn->error;
        }
        $stmt->close();
    }
}

// Fetch all admins
$admins_query = "SELECT id, username, email, phone, role, created_at, updated_at FROM admin ORDER BY created_at DESC";
$admins_result = $conn->query($admins_query);
$active_theme = loadActiveTheme($conn);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Admins - NIELIT Bhubaneswar</title>
    <?php adminEmitHeadAssets($active_theme, ['toast' => true]); ?>
    <style>
        .role-badge {
            padding: 6px 12px;
            border-radius: 6px;
            font-size: 13px;
            font-weight: 600;
            display: inline-block;
        }
        
        .role-master {
            background: linear-gradient(135deg, #10b981 0%, #059669 100%);
            color: white;
        }
        
        .role-coordinator {
            background: linear-gradient(135deg, #3b82f6 0%, #2563eb 100%);
            color: white;
        }
        
        .role-nsqf {
            background: linear-gradient(135deg, #f59e0b 0%, #d97706 100%);
            color: white;
        }

        .role-faculty {
            background: linear-gradient(135deg, #0ea5e9 0%, #0284c7 100%);
            color: white;
        }
        
        .admin-card {
            background: white;
            border-radius: 12px;
            padding: 20px;
            margin-bottom: 16px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.1);
            transition: all 0.3s ease;
        }
        
        .admin-card:hover {
            box-shadow: 0 4px 16px rgba(0,0,0,0.15);
            transform: translateY(-2px);
        }
        
        .admin-card.current-user {
            border: 2px solid #10b981;
            background: linear-gradient(135deg, rgba(16, 185, 129, 0.05) 0%, rgba(5, 150, 105, 0.05) 100%);
        }
        
        .admin-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 12px;
        }
        
        .admin-info {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 12px;
            margin-top: 12px;
        }
        
        .info-item {
            display: flex;
            align-items: center;
            gap: 8px;
            color: #64748b;
            font-size: 14px;
        }
        
        .info-item i {
            color: #0d47a1;
            width: 20px;
        }
        
        .admin-actions {
            display: flex;
            gap: 8px;
            margin-top: 16px;
            padding-top: 16px;
            border-top: 1px solid #e2e8f0;
        }
        
        .modal {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0, 0, 0, 0.5);
            z-index: 10050;
            align-items: center;
            justify-content: center;
            padding: 20px;
            box-sizing: border-box;
        }

        .modal.show {
            display: flex !important;
        }
        
        .modal-dialog {
            background: white;
            border-radius: 12px;
            box-shadow: 0 20px 60px rgba(0, 0, 0, 0.3);
            overflow: hidden;
            animation: slideUp 0.3s ease-out;
            position: relative;
            z-index: 1;
            pointer-events: auto;
            width: 100%;
            max-width: 500px;
        }
        
        @keyframes slideUp {
            from {
                opacity: 0;
                transform: translateY(30px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
        
        .modal-header {
            padding: 20px 30px;
        }
        
        .modal-title {
            margin: 0;
            font-size: 20px;
            font-weight: 700;
        }
        
        .modal-body {
            padding: 30px;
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
                <h4><i class="fas fa-users-cog"></i> Manage Admin Accounts</h4>
                <small>View and manage all administrator accounts</small>
            </div>
            <div class="topbar-right">
                <div class="user-info">
                    <div class="user-details">
                        <span class="user-name"><?php echo htmlspecialchars($_SESSION['admin']); ?></span>
                        <span class="user-role">Master Administrator</span>
                    </div>
                    <div class="user-avatar">
                        <?php echo strtoupper(substr($_SESSION['admin'], 0, 1)); ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Main Content Area -->
        <div class="admin-main">
            <!-- Success/Error Messages -->
            <?php if (!empty($error_message)): ?>
                <div class="alert alert-danger">
                    <i class="fas fa-exclamation-circle"></i>
                    <?php echo $error_message; ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($success_message)): ?>
                <div class="alert alert-success">
                    <i class="fas fa-check-circle"></i>
                    <?php echo $success_message; ?>
                </div>
            <?php endif; ?>

            <!-- Statistics -->
            <div class="stats-grid" style="margin-bottom: 24px;">
                <div class="stat-card primary">
                    <div class="stat-icon">
                        <i class="fas fa-users-cog"></i>
                    </div>
                    <h3 class="stat-value"><?php echo $admins_result->num_rows; ?></h3>
                    <p class="stat-label">Total Admins</p>
                </div>
                
                <div class="stat-card success">
                    <div class="stat-icon">
                        <i class="fas fa-user-shield"></i>
                    </div>
                    <?php
                    $master_count = 0;
                    $coord_count = 0;
                    $nsqf_count = 0;
                    $front_office_count = 0;
                    $temp_result = $conn->query("SELECT role FROM admin");
                    while ($row = $temp_result->fetch_assoc()) {
                        if ($row['role'] === 'master_admin') $master_count++;
                        elseif ($row['role'] === 'nsqf_course_manager') $nsqf_count++;
                        elseif ($row['role'] === 'front_office_desk') $front_office_count++;
                        else $coord_count++;
                    }
                    ?>
                    <h3 class="stat-value"><?php echo $master_count; ?></h3>
                    <p class="stat-label">Master Admins</p>
                </div>
                
                <div class="stat-card info">
                    <div class="stat-icon">
                        <i class="fas fa-user-tie"></i>
                    </div>
                    <h3 class="stat-value"><?php echo $coord_count; ?></h3>
                    <p class="stat-label">Course Coordinators</p>
                </div>
                
                <div class="stat-card warning">
                    <div class="stat-icon">
                        <i class="fas fa-graduation-cap"></i>
                    </div>
                    <h3 class="stat-value"><?php echo $nsqf_count; ?></h3>
                    <p class="stat-label">NSQF Managers</p>
                </div>
                
                <div class="stat-card" style="background: linear-gradient(135deg, #e0f2fe 0%, #f0fdf4 100%); border-left: 4px solid #0ea5e9;">
                    <div class="stat-icon">
                        <i class="fas fa-concierge-bell"></i>
                    </div>
                    <h3 class="stat-value"><?php echo $front_office_count; ?></h3>
                    <p class="stat-label">Front Office Desk</p>
                </div>
            </div>

            <!-- Action Buttons -->
            <div style="margin-bottom: 24px;">
                <a href="add_admin.php" class="btn btn-primary">
                    <i class="fas fa-user-plus"></i> Add New Admin
                </a>
                <a href="dashboard.php" class="btn btn-secondary">
                    <i class="fas fa-arrow-left"></i> Back to Dashboard
                </a>
            </div>

            <!-- Admin List -->
            <div class="content-card">
                <div class="card-header">
                    <h5 class="card-title">
                        <i class="fas fa-list"></i> All Administrator Accounts
                    </h5>
                </div>
                
                <div style="padding: 20px;">
                    <?php if ($admins_result && $admins_result->num_rows > 0): ?>
                        <?php while ($admin = $admins_result->fetch_assoc()): ?>
                            <div class="admin-card <?php echo ($admin['id'] == $_SESSION['admin_id']) ? 'current-user' : ''; ?>">
                                <div class="admin-header">
                                    <div>
                                        <h5 style="margin: 0; color: #1e293b; display: flex; align-items: center; gap: 8px;">
                                            <i class="fas fa-user-circle" style="color: #0d47a1;"></i>
                                            <?php echo htmlspecialchars($admin['username']); ?>
                                            <?php if ($admin['id'] == $_SESSION['admin_id']): ?>
                                                <span style="background: #10b981; color: white; padding: 4px 8px; border-radius: 4px; font-size: 11px; font-weight: 600;">YOU</span>
                                            <?php endif; ?>
                                        </h5>
                                    </div>
                                    <div>
                                        <?php 
                                        $role_class = 'role-coordinator';
                                        $role_icon = 'fa-user-tie';
                                        $role_text = 'Course Coordinator';
                                        
                                        if ($admin['role'] === 'master_admin') {
                                            $role_class = 'role-master';
                                            $role_icon = 'fa-crown';
                                            $role_text = 'Master Admin';
                                        } elseif ($admin['role'] === 'nsqf_course_manager') {
                                            $role_class = 'role-nsqf';
                                            $role_icon = 'fa-graduation-cap';
                                            $role_text = 'NSQF Course Manager';
                                        } elseif ($admin['role'] === 'front_office_desk') {
                                            $role_class = 'role-front-office';
                                            $role_icon = 'fa-concierge-bell';
                                            $role_text = 'Front Office Desk';
                                        } elseif ($admin['role'] === 'placement_coordinator') {
                                            $role_class = 'role-placement';
                                            $role_icon = 'fa-briefcase';
                                            $role_text = 'Placement Coordinator';
                                        } elseif ($admin['role'] === 'faculty') {
                                            $role_class = 'role-faculty';
                                            $role_icon = 'fa-chalkboard-teacher';
                                            $role_text = 'Faculty';
                                        }
                                        ?>
                                        <span class="role-badge <?php echo $role_class; ?>">
                                            <i class="fas <?php echo $role_icon; ?>"></i>
                                            <?php echo $role_text; ?>
                                        </span>
                                    </div>
                                </div>
                                
                                <div class="admin-info">
                                    <div class="info-item">
                                        <i class="fas fa-envelope"></i>
                                        <span><?php echo htmlspecialchars($admin['email']); ?></span>
                                    </div>
                                    <div class="info-item">
                                        <i class="fas fa-phone"></i>
                                        <span><?php echo htmlspecialchars($admin['phone']); ?></span>
                                    </div>
                                    <div class="info-item">
                                        <i class="fas fa-calendar-plus"></i>
                                        <span>Created: <?php echo date('d M Y, h:i A', strtotime($admin['created_at'])); ?></span>
                                    </div>
                                    <?php if ($admin['updated_at']): ?>
                                    <div class="info-item">
                                        <i class="fas fa-calendar-check"></i>
                                        <span>Updated: <?php echo date('d M Y, h:i A', strtotime($admin['updated_at'])); ?></span>
                                    </div>
                                    <?php endif; ?>
                                </div>
                                
                                <?php if ($admin['id'] != $_SESSION['admin_id']): ?>
                                <div class="admin-actions">
                                    <form method="POST" style="display: inline-block; margin: 0;">
                                        <input type="hidden" name="admin_id" value="<?php echo $admin['id']; ?>">
                                        <select name="role" class="form-select" style="display: inline-block; width: auto; padding: 8px 12px; margin-right: 8px;">
                                            <option value="master_admin" <?php echo $admin['role'] === 'master_admin' ? 'selected' : ''; ?>>Master Admin</option>
                                            <option value="course_coordinator" <?php echo $admin['role'] === 'course_coordinator' ? 'selected' : ''; ?>>Course Coordinator</option>
                                            <option value="assistant_course_coordinator" <?php echo $admin['role'] === 'assistant_course_coordinator' ? 'selected' : ''; ?>>Assistant Course Coordinator</option>
                                            <option value="faculty" <?php echo $admin['role'] === 'faculty' ? 'selected' : ''; ?>>Faculty</option>
                                            <option value="nsqf_course_manager" <?php echo $admin['role'] === 'nsqf_course_manager' ? 'selected' : ''; ?>>NSQF Course Manager</option>
                                            <option value="front_office_desk" <?php echo $admin['role'] === 'front_office_desk' ? 'selected' : ''; ?>>Front Office Desk</option>
                                            <option value="placement_coordinator" <?php echo $admin['role'] === 'placement_coordinator' ? 'selected' : ''; ?>>Placement Coordinator</option>
                                        </select>
                                        <button type="submit" name="update_role" class="btn btn-warning btn-sm">
                                            <i class="fas fa-sync-alt"></i> Update Role
                                        </button>
                                    </form>
                                    
                                    <form method="POST" action="" class="js-admin-reset-password-form" style="display: inline-block; margin: 0;">
                                        <input type="hidden" name="admin_id" value="<?php echo $admin['id']; ?>">
                                        <input type="hidden" name="send_reset_otp" value="1">
                                        <button type="button" class="btn btn-info btn-sm js-admin-reset-password-btn" data-admin-name="<?php echo htmlspecialchars($admin['username'], ENT_QUOTES, 'UTF-8'); ?>">
                                            <i class="fas fa-key"></i> Reset Password
                                        </button>
                                    </form>
                                    
                                    <button type="button" class="btn btn-danger btn-sm" onclick="confirmDelete(<?php echo $admin['id']; ?>, '<?php echo htmlspecialchars($admin['username'], ENT_QUOTES); ?>')">
                                        <i class="fas fa-trash"></i> Delete
                                    </button>
                                </div>
                                <?php else: ?>
                                <div class="admin-actions">
                                    <div style="color: #64748b; font-size: 14px;">
                                        <i class="fas fa-info-circle"></i> You cannot modify your own account
                                    </div>
                                </div>
                                <?php endif; ?>
                            </div>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <div style="text-align: center; padding: 40px; color: #64748b;">
                            <i class="fas fa-users" style="font-size: 48px; margin-bottom: 16px; display: block; opacity: 0.3;"></i>
                            <p style="margin: 0; font-size: 16px;">No admin accounts found.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            
            <!-- Role Information -->
            <div class="content-card" style="margin-top: 24px; background: rgba(37, 99, 235, 0.05); border-left: 4px solid #2563eb;">
                <h6 style="color: #2563eb; margin: 0 0 16px 0; display: flex; align-items: center; gap: 8px;">
                    <i class="fas fa-info-circle"></i> Role Permissions
                </h6>
                <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 20px;">
                    <div>
                        <h6 style="color: #10b981; margin: 0 0 8px 0;">
                            <i class="fas fa-crown"></i> Master Admin
                        </h6>
                        <ul style="margin: 0; padding-left: 20px; color: #64748b; font-size: 14px;">
                            <li>Full access to all features</li>
                            <li>Can add, edit, and delete admin accounts</li>
                            <li>Can change admin roles</li>
                            <li>Access to all system settings</li>
                            <li>Manage training centres and themes</li>
                        </ul>
                    </div>
                    <div>
                        <h6 style="color: #3b82f6; margin: 0 0 8px 0;">
                            <i class="fas fa-user-tie"></i> Course Coordinator
                        </h6>
                        <ul style="margin: 0; padding-left: 20px; color: #64748b; font-size: 14px;">
                            <li>Dashboard access</li>
                            <li>Manage students</li>
                            <li>Manage courses</li>
                            <li>Manage batches</li>
                            <li>Class Timetable</li>
                            <li>Own Course Action Plans only</li>
                            <li>Approve students</li>
                            <li>Reset own password</li>
                        </ul>
                    </div>
                    <div>
                        <h6 style="color: #0ea5e9; margin: 0 0 8px 0;">
                            <i class="fas fa-chalkboard-teacher"></i> Faculty
                        </h6>
                        <ul style="margin: 0; padding-left: 20px; color: #64748b; font-size: 14px;">
                            <li>Login at Faculty Portal</li>
                            <li>Edit Class Timetable</li>
                            <li>Create/edit own Course Action Plans only</li>
                            <li>Daily topic update</li>
                        </ul>
                    </div>
                    <div>
                        <h6 style="color: #f59e0b; margin: 0 0 8px 0;">
                            <i class="fas fa-graduation-cap"></i> NSQF Course Manager
                        </h6>
                        <ul style="margin: 0; padding-left: 20px; color: #64748b; font-size: 14px;">
                            <li>Dashboard access</li>
                            <li>Manage students</li>
                            <li>Manage NSQF courses only</li>
                            <li>Long Term & Short Term NSQF</li>
                            <li>Reset own password</li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </main>
</div>

<!-- OTP Verification Modal -->
<?php if ($show_otp_form): ?>
<div class="modal show" id="otpModal" role="dialog" aria-modal="true" aria-labelledby="otpModalTitle">
    <div class="modal-dialog" style="max-width: 500px;">
        <div class="modal-header" style="background: linear-gradient(135deg, #2563eb 0%, #3b82f6 100%);">
            <h5 class="modal-title" id="otpModalTitle" style="color: white;"><i class="fas fa-shield-alt"></i> Verify OTP</h5>
            <a href="<?php echo htmlspecialchars(manageAdminsPageUrl(['cancel_reset' => 1]), ENT_QUOTES, 'UTF-8'); ?>" class="modal-close" title="Close and cancel reset" style="color:#fff;text-decoration:none;font-size:28px;line-height:1;">&times;</a>
        </div>
        <form method="POST" action="<?php echo htmlspecialchars(manageAdminsFormAction(['password_reset' => 'otp']), ENT_QUOTES, 'UTF-8'); ?>">
            <div class="modal-body">
                <?php if (!empty($success_message)): ?>
                <div class="alert alert-success">
                    <i class="fas fa-check-circle"></i>
                    <?php echo htmlspecialchars($success_message); ?>
                </div>
                <?php endif; ?>
                <?php if (!empty($error_message)): ?>
                <div class="alert alert-danger">
                    <i class="fas fa-exclamation-circle"></i>
                    <?php echo htmlspecialchars($error_message); ?>
                </div>
                <?php endif; ?>
                
                <div class="info-box" style="background: #e3f2fd; border-left: 4px solid #2563eb; padding: 16px; border-radius: 8px; margin-bottom: 20px;">
                    <i class="fas fa-envelope" style="color: #2563eb;"></i>
                    <strong>OTP for admin <?php echo htmlspecialchars($_SESSION['reset_admin_username'] ?? ''); ?></strong><br>
                    <span class="text-muted" style="font-size:13px;">Sent to <?php echo htmlspecialchars(manageAdminsMaskEmail((string) ($_SESSION['reset_admin_email'] ?? ''))); ?><?php echo htmlspecialchars($reset_otp_delivery_hint); ?></span>
                </div>
                
                <div class="form-group">
                    <label class="form-label">
                        <i class="fas fa-key"></i> Enter 6-Digit OTP *
                    </label>
                    <input type="text" class="form-control" name="otp" required autofocus 
                           inputmode="numeric" autocomplete="one-time-code"
                           pattern="[0-9]{4,6}" maxlength="6" minlength="4" placeholder="000000"
                           style="font-size: 24px; letter-spacing: 10px; text-align: center; font-weight: 700;">
                    <small style="color: #64748b; font-size: 12px; display: block; margin-top: 8px;">
                        <i class="fas fa-clock"></i> OTP valid for 10 minutes
                    </small>
                </div>
            </div>
            <div style="padding: 20px; background: #f8fafc; border-top: 1px solid #e2e8f0; display: flex; gap: 12px;">
                <button type="submit" name="verify_reset_otp" class="btn btn-success">
                    <i class="fas fa-check-circle"></i> Verify OTP
                </button>
                <button type="submit" name="resend_reset_otp" class="btn btn-warning" formnovalidate>
                    <i class="fas fa-redo"></i> Resend OTP
                </button>
                <a href="<?php echo htmlspecialchars(manageAdminsPageUrl(['cancel_reset' => 1]), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-secondary">
                    <i class="fas fa-times"></i> Cancel
                </a>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- Set New Password Modal -->
<?php if ($show_password_form): ?>
<div class="modal show" id="passwordModal" role="dialog" aria-modal="true">
    <div class="modal-dialog" style="max-width: 500px;">
        <div class="modal-header" style="background: linear-gradient(135deg, #10b981 0%, #059669 100%);">
            <h5 class="modal-title" style="color: white;"><i class="fas fa-lock"></i> Set New Password</h5>
            <a href="<?php echo htmlspecialchars(manageAdminsPageUrl(['cancel_reset' => 1]), ENT_QUOTES, 'UTF-8'); ?>" class="modal-close" title="Close and cancel reset" style="color:#fff;text-decoration:none;font-size:28px;line-height:1;">&times;</a>
        </div>
        <form method="POST" action="<?php echo htmlspecialchars(manageAdminsFormAction(['password_reset' => 'password']), ENT_QUOTES, 'UTF-8'); ?>">
            <div class="modal-body">
                <?php if (!empty($success_message)): ?>
                <div class="alert alert-success">
                    <i class="fas fa-check-circle"></i>
                    <?php echo $success_message; ?>
                </div>
                <?php endif; ?>
                
                <div class="info-box" style="background: #d1fae5; border-left: 4px solid #10b981; padding: 16px; border-radius: 8px; margin-bottom: 20px;">
                    <i class="fas fa-check-circle" style="color: #10b981;"></i>
                    <strong>OTP Verified!</strong> Now set a new password for: <strong><?php echo htmlspecialchars($_SESSION['reset_admin_username'] ?? ''); ?></strong>
                </div>
                
                <div class="form-group">
                    <label class="form-label">
                        <i class="fas fa-lock"></i> New Password *
                    </label>
                    <div style="position: relative;">
                        <input type="password" class="form-control" name="new_password" id="new_password" required 
                               minlength="8" placeholder="Enter new password" style="padding-right: 45px;">
                        <span onclick="togglePasswordVisibility('new_password', 'toggleNewPassword')" 
                              style="position: absolute; right: 15px; top: 50%; transform: translateY(-50%); cursor: pointer; color: #64748b;">
                            <i class="fas fa-eye" id="toggleNewPassword"></i>
                        </span>
                    </div>
                    <small style="color: #64748b; font-size: 12px; display: block; margin-top: 8px;">
                        <i class="fas fa-info-circle"></i> Minimum 8 characters
                    </small>
                </div>
                
                <div class="form-group">
                    <label class="form-label">
                        <i class="fas fa-lock"></i> Confirm Password *
                    </label>
                    <div style="position: relative;">
                        <input type="password" class="form-control" name="confirm_password" id="confirm_password" required 
                               minlength="8" placeholder="Confirm new password" style="padding-right: 45px;">
                        <span onclick="togglePasswordVisibility('confirm_password', 'toggleConfirmPassword')" 
                              style="position: absolute; right: 15px; top: 50%; transform: translateY(-50%); cursor: pointer; color: #64748b;">
                            <i class="fas fa-eye" id="toggleConfirmPassword"></i>
                        </span>
                    </div>
                </div>
            </div>
            <div style="padding: 20px; background: #f8fafc; border-top: 1px solid #e2e8f0; display: flex; gap: 12px;">
                <button type="submit" name="set_new_password" class="btn btn-success">
                    <i class="fas fa-check-circle"></i> Set Password
                </button>
                <a href="<?php echo htmlspecialchars(manageAdminsPageUrl(['cancel_reset' => 1]), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-secondary">
                    <i class="fas fa-times"></i> Cancel
                </a>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script src="<?php echo APP_URL; ?>/assets/js/toast-notifications.js"></script>
<script>
// Toggle password visibility
function togglePasswordVisibility(inputId, iconId) {
    const passwordInput = document.getElementById(inputId);
    const toggleIcon = document.getElementById(iconId);
    
    if (passwordInput.type === "password") {
        passwordInput.type = "text";
        toggleIcon.classList.remove("fa-eye");
        toggleIcon.classList.add("fa-eye-slash");
    } else {
        passwordInput.type = "password";
        toggleIcon.classList.remove("fa-eye-slash");
        toggleIcon.classList.add("fa-eye");
    }
}

// Show toast notifications
<?php if (!empty($success_message) && !$show_otp_form && !$show_password_form): ?>
toast.success('<?php echo addslashes(strip_tags($success_message)); ?>');
<?php endif; ?>

<?php if (!empty($error_message) && !$show_otp_form && !$show_password_form): ?>
toast.error('<?php echo addslashes($error_message); ?>');
<?php endif; ?>

document.querySelectorAll('.confirm-modal').forEach(function (el) {
    el.remove();
});

document.querySelectorAll('.js-admin-reset-password-form').forEach(function (form) {
    const btn = form.querySelector('.js-admin-reset-password-btn');
    if (!btn) {
        return;
    }
    btn.addEventListener('click', async function () {
        const name = btn.getAttribute('data-admin-name') || 'this admin';
        if (typeof showConfirm !== 'function') {
            form.submit();
            return;
        }
        const confirmed = await showConfirm({
            title: 'Reset admin password?',
            message: 'Send a password-reset OTP to the email on file for <strong>' + name + '</strong>? You can close the OTP screen with Cancel or × if you clicked by mistake.',
            confirmText: 'Send OTP',
            type: 'warning'
        });
        if (confirmed) {
            // Hidden send_reset_otp must be in POST; programmatic submit() omits clicked buttons.
            form.submit();
        }
    });
});
</script>

<!-- Delete Confirmation Modal -->
<div class="modal" id="deleteConfirmModal" style="display: none;">
    <div class="modal-dialog" style="max-width: 500px;">
        <div class="modal-header" style="background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%);">
            <h5 class="modal-title" style="color: white;"><i class="fas fa-exclamation-triangle"></i> Confirm Delete</h5>
            <button type="button" class="close-modal" onclick="closeDeleteModal()" style="background: none; border: none; color: white; font-size: 24px; cursor: pointer; padding: 0; width: 30px; height: 30px;">&times;</button>
        </div>
        <div class="modal-body" style="padding: 30px; text-align: center;">
            <div style="font-size: 64px; color: #ef4444; margin-bottom: 20px;">
                <i class="fas fa-exclamation-circle"></i>
            </div>
            <h5 style="color: #1e293b; margin-bottom: 16px; font-size: 20px;">Are you sure?</h5>
            <p style="color: #64748b; margin-bottom: 24px; font-size: 15px;">
                You are about to delete the admin account: <strong id="deleteAdminName" style="color: #1e293b;"></strong>
            </p>
            <div style="background: #fef2f2; border-left: 4px solid #ef4444; padding: 16px; border-radius: 8px; margin-bottom: 24px; text-align: left;">
                <p style="margin: 0; color: #991b1b; font-size: 14px;">
                    <i class="fas fa-exclamation-triangle"></i> <strong>Warning:</strong> This action cannot be undone. All data associated with this admin account will be permanently deleted.
                </p>
            </div>
            <form method="POST" id="deleteAdminForm">
                <input type="hidden" name="admin_id" id="deleteAdminId">
                <div style="display: flex; gap: 12px; justify-content: center;">
                    <button type="button" class="btn btn-secondary" onclick="closeDeleteModal()">
                        <i class="fas fa-times"></i> Cancel
                    </button>
                    <button type="submit" name="delete_admin" class="btn btn-danger">
                        <i class="fas fa-trash"></i> Yes, Delete Admin
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
function confirmDelete(adminId, adminName) {
    document.getElementById('deleteAdminId').value = adminId;
    document.getElementById('deleteAdminName').textContent = adminName;
    document.getElementById('deleteConfirmModal').style.display = 'flex';
}

function closeDeleteModal() {
    document.getElementById('deleteConfirmModal').style.display = 'none';
}

// Close modal when clicking outside
document.getElementById('deleteConfirmModal')?.addEventListener('click', function(e) {
    if (e.target === this) {
        closeDeleteModal();
    }
});

// Close modal with Escape key
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        closeDeleteModal();
    }
});
</script>

</body>
</html>
<?php $conn->close(); ?>
