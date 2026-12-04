<?php
/**
 * Connect the Webex host account used to schedule online classes.
 */
require_once __DIR__ . '/../includes/url_helper.php';
session_start();

if (!isset($_SESSION['admin'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/webex_helper.php';

$role = (string) ($_SESSION['admin_role'] ?? '');
if (in_array($role, ['nsqf_course_manager', 'front_office_desk', 'placement_coordinator', 'faculty'], true)) {
    $_SESSION['message'] = 'Access denied.';
    $_SESSION['message_type'] = 'danger';
    header('Location: ' . relative_url('manage_online_classes.php'));
    exit;
}

$action = (string) ($_GET['action'] ?? '');
if ($action === 'start') {
    $settings = webexGetSettings($conn);
    if (trim((string) $settings['client_id']) === '' || trim((string) $settings['client_secret']) === '') {
        $_SESSION['message'] = 'Save the Webex Client ID and Client Secret before connecting.';
        $_SESSION['message_type'] = 'danger';
        header('Location: manage_online_classes.php');
        exit;
    }
    $state = bin2hex(random_bytes(16));
    $_SESSION['webex_oauth_state'] = $state;
    header('Location: ' . webexAuthorizeUrl($conn, $state));
    exit;
}

if ($action === 'disconnect') {
    $token = (string) ($_GET['csrf'] ?? '');
    if (!hash_equals((string) ($_SESSION['csrf_token'] ?? ''), $token)) {
        $_SESSION['message'] = 'Invalid security token. Please try again.';
        $_SESSION['message_type'] = 'danger';
        header('Location: manage_online_classes.php');
        exit;
    }
    webexDisconnect($conn);
    $_SESSION['message'] = 'Webex host account disconnected. Existing class links stay until you connect again and re-save a class.';
    $_SESSION['message_type'] = 'success';
    header('Location: manage_online_classes.php');
    exit;
}

$savedState = (string) ($_SESSION['webex_oauth_state'] ?? '');
unset($_SESSION['webex_oauth_state']);
$state = (string) ($_GET['state'] ?? '');
$code = trim((string) ($_GET['code'] ?? ''));
$error = trim((string) ($_GET['error_description'] ?? $_GET['error'] ?? ''));

if ($error !== '') {
    $_SESSION['message'] = 'Webex connection was cancelled: ' . $error;
    $_SESSION['message_type'] = 'danger';
    header('Location: manage_online_classes.php');
    exit;
}

if ($code === '' || $savedState === '' || !hash_equals($savedState, $state)) {
    $_SESSION['message'] = 'Webex login could not be verified. Click Connect Webex again.';
    $_SESSION['message_type'] = 'danger';
    header('Location: manage_online_classes.php');
    exit;
}

$result = webexExchangeToken($conn, [
    'grant_type' => 'authorization_code',
    'code' => $code,
]);
$_SESSION['message'] = $result['message'];
$_SESSION['message_type'] = !empty($result['success']) ? 'success' : 'danger';
header('Location: manage_online_classes.php');
exit;
