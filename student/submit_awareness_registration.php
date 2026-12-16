<?php
session_start();
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/course_public_display.php';
require_once __DIR__ . '/../includes/multi_course_helper.php';
require_once __DIR__ . '/../includes/email_helper.php';
require_once __DIR__ . '/../includes/workshop_registration_helper.php';
require_once __DIR__ . '/../includes/registration_form_builder.php';
require_once __DIR__ . '/../includes/state_city_registration.php';
require_once __DIR__ . '/../includes/payment_gateway_helper.php';
require_once __DIR__ . '/../includes/course_required_documents_helper.php';
require_once __DIR__ . '/../includes/student_document_upload_helper.php';

ensureWorkshopRegistrationSchema($conn);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . APP_URL . '/public/courses.php');
    exit;
}

$registration_token = trim($_POST['registration_token'] ?? '');
$redirectBack = $registration_token !== ''
    ? APP_URL . '/student/register_awareness.php?token=' . rawurlencode($registration_token)
    : APP_URL . '/public/courses.php';

$course_id = (int)($_POST['course_id'] ?? 0);
$name = trim($_POST['name'] ?? '');
$class_standard = trim($_POST['class_standard'] ?? '');
$designation_other = trim($_POST['designation_other'] ?? '');
$father_name = trim($_POST['father_name'] ?? '');
$mother_name = trim($_POST['mother_name'] ?? '');
$dob = trim($_POST['dob'] ?? '');
$gender = trim($_POST['gender'] ?? '');
$mobile = workshopNormalizeMobile(trim($_POST['mobile'] ?? ''));
$email = trim($_POST['email'] ?? '');
$school_name = trim($_POST['school_name'] ?? '');
$address = trim($_POST['address'] ?? '');
$state = normalizeStateName(trim($_POST['state'] ?? ''));
$city = trim($_POST['city'] ?? '');
$pincode = trim($_POST['pincode'] ?? '');
$category = trim($_POST['category'] ?? '');
$aadhar = normalizeAadhar(trim($_POST['aadhar'] ?? ''));
$training_center = trim($_POST['training_center'] ?? 'NIELIT BHUBANESWAR');

$errors = [];
$missing = [];

$courseRow = null;
if ($course_id > 0) {
    $courseStmt = $conn->prepare('SELECT * FROM courses WHERE id = ? LIMIT 1');
    if ($courseStmt) {
        $courseStmt->bind_param('i', $course_id);
        $courseStmt->execute();
        $courseRow = $courseStmt->get_result()->fetch_assoc() ?: null;
        $courseStmt->close();
    }
}
$isCandidateForm = true;
$useDynamicForm = is_array($courseRow) && registrationFormIsPublishedForCourse($conn, $courseRow);
$dynamicCustom = [];
$dobCollected = true;
$allowedDesignations = array_keys(workshopCandidateDesignationOptions());
if (is_array($courseRow) && !$useDynamicForm && workshopCourseUsesShortForm($courseRow) && !workshopShortFormIsCandidate($courseRow)) {
    header('Location: ' . APP_URL . '/student/register_workshop.php?token=' . rawurlencode($registration_token));
    exit;
}

if ($course_id <= 0 || !$courseRow) {
    $errors[] = 'Course information is missing.';
    $missing[] = 'course_id';
}
if ($useDynamicForm && $courseRow) {
    $dynamicSub = registrationFormCourseSubCategory($courseRow);
    $collected = registrationFormCollectPost(registrationFormFields($conn, $dynamicSub, true));
    $errors = array_merge($errors, $collected['errors']);
    $missing = array_merge($missing, $collected['missing']);
    $posted = $collected['values'];
    $dynamicCustom = $collected['custom'];
    $dobCollected = !empty($collected['dob_collected']);
    $name = $posted['name'];
    $class_standard = $posted['class_standard'];
    $father_name = $posted['father_name'];
    $mother_name = $posted['mother_name'];
    $dob = $posted['dob'];
    $gender = $posted['gender'];
    $mobile = workshopNormalizeMobile($posted['mobile']);
    $email = $posted['email'];
    $school_name = $posted['school_name'];
    $address = $posted['address'];
    $state = $posted['state'];
    $city = $posted['city'];
    $pincode = $posted['pincode'];
    $category = $posted['category'];
    $aadhar = $posted['aadhar'];
} elseif ($name === '') {
    $errors[] = $isCandidateForm ? 'Candidate name is required.' : 'Student name is required.';
    $missing[] = 'name';
}
if (!$useDynamicForm && $isCandidateForm) {
    if ($class_standard === 'Other') {
        if ($designation_other === '') {
            $errors[] = 'Please type your designation.';
            $missing[] = 'designation_other';
        } elseif (strlen($designation_other) > 120) {
            $errors[] = 'Designation must be 120 characters or fewer.';
            $missing[] = 'designation_other';
        } else {
            $class_standard = $designation_other;
        }
    } elseif (!in_array($class_standard, $allowedDesignations, true)) {
        $errors[] = 'Please select a designation (faculty, industry, or similar).';
        $missing[] = 'class_standard';
    }
} elseif (!$useDynamicForm && !in_array($class_standard, workshopGetAllowedClassStandards(), true)) {
    $errors[] = 'Please select a valid class or education level.';
    $missing[] = 'class_standard';
}
if (!$useDynamicForm && !$isCandidateForm && $father_name === '' && $mother_name === '') {
    $errors[] = 'Enter at least father or mother / guardian name.';
    $missing[] = 'father_name';
}
if (!$useDynamicForm && $dob === '') {
    $errors[] = 'Date of birth is required.';
    $missing[] = 'dob';
} elseif (!$useDynamicForm && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob) || $dob > date('Y-m-d'))) {
    $errors[] = 'Date of birth cannot be a future date.';
    $missing[] = 'dob';
}
if (!$useDynamicForm && !in_array($gender, ['Male', 'Female', 'Other'], true)) {
    $errors[] = 'Gender is required.';
    $missing[] = 'gender';
}
if (!$useDynamicForm && strlen($mobile) !== 10) {
    $errors[] = 'Valid 10-digit mobile number is required.';
    $missing[] = 'mobile';
}
if (!$useDynamicForm && ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
    $errors[] = 'Valid email is required for registration confirmation.';
    $missing[] = 'email';
}
if (!$useDynamicForm && $school_name === '') {
    $errors[] = $isCandidateForm ? 'Organisation or institute name is required.' : 'School name is required.';
    $missing[] = 'school_name';
}
if (!$useDynamicForm && $address === '') {
    $errors[] = 'Address is required.';
    $missing[] = 'address';
}
if (!$useDynamicForm && $state === '') {
    $errors[] = 'State is required.';
    $missing[] = 'state';
}
if (!$useDynamicForm && ($city === '' || $city === 'manual_input')) {
    $errors[] = 'City / District is required.';
    $missing[] = 'city';
}
if (!$useDynamicForm && ($pincode === '' || !preg_match('/^\d{6}$/', $pincode))) {
    $errors[] = 'Valid 6-digit pincode is required.';
    $missing[] = 'pincode';
}
if ($category !== '' && !in_array($category, ['General', 'OBC', 'SC', 'ST', 'EWS'], true)) {
    $category = 'General';
}
if ($category === '') {
    $category = 'General';
}
if (!$useDynamicForm && $aadhar === '') {
    $errors[] = $isCandidateForm ? 'Candidate Aadhaar number is required.' : '12-digit Aadhar number is required.';
    $missing[] = 'aadhar';
} elseif (!$useDynamicForm && (strlen($aadhar) !== 12 || !ctype_digit($aadhar))) {
    $errors[] = 'Aadhar number must be exactly 12 digits.';
    $missing[] = 'aadhar';
}

$age = ($dobCollected && $dob !== '' && $dob !== '1900-01-01') ? (int)(new DateTime($dob))->diff(new DateTime())->y : 0;

if (!empty($errors)) {
    workshopRedirectWithErrors($redirectBack, $errors, $missing);
}

if (!$courseRow || (!$useDynamicForm && !workshopCourseUsesShortForm($courseRow))) {
    workshopRedirectWithErrors($redirectBack, ['This course does not use the awareness registration form.'], []);
}
if (!workshopRegistrationIsOpen($courseRow)) {
    setCoursesPageNotice('Registration for this workshop is closed.');
    header('Location: ' . APP_URL . '/public/courses.php');
    exit;
}

$course_name = (string)$courseRow['course_name'];
$scheme_id = null;

if (workshopIsMobileEnrolledInCourse($conn, $mobile, $course_id)) {
    workshopRedirectWithErrors(
        $redirectBack,
        ['This mobile number is already registered for this workshop. Contact admin if you need help.'],
        ['mobile']
    );
}

$is_returning_student = false;
$existing_account = function_exists('findExistingStudentAccount')
    ? findExistingStudentAccount($conn, $aadhar, $mobile, $email)
    : ($aadhar !== '' ? findAccountByAadhar($conn, $aadhar) : workshopFindAccountByMobile($conn, $mobile));

if ($existing_account) {
    if ($aadhar !== '' && isAadharEnrolledInCourseScheme($conn, $aadhar, $course_id, $scheme_id)) {
        workshopRedirectWithErrors($redirectBack, ['This Aadhar is already registered for this program.'], ['aadhar']);
    }
    $is_returning_student = true;
    $student_id = (string)$existing_account['student_id'];
    if ($email === '' && !empty($existing_account['email'])) {
        $email = (string)$existing_account['email'];
    }
} elseif (isMultiCourseSystemInstalled($conn)) {
    $student_id = getNextGlobalStudentID($conn);
} else {
    $student_id = getNextStudentID($course_id, $conn);
}

if ($student_id === null || $student_id === '') {
    workshopRedirectWithErrors($redirectBack, ['Could not generate student ID. Contact admin.'], []);
}

$safe_student_id = str_replace(['/', '\\', ' '], '-', $student_id);
$requiredDocKeys = getCourseRequiredDocumentKeys($conn, $courseRow);
$docCatalog = studentDocumentSlotCatalog();

// Validate all required documents configured on this course (and any optional uploaded files)
$docErrors = [];
$docMissing = [];
foreach ($docCatalog as $slotKey => $slotMeta) {
    $file = $_FILES[$slotKey] ?? null;
    $hasFile = is_array($file) && (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    $isReq = courseDocumentIsRequired($requiredDocKeys, $slotKey);
    if ($isReq && !$hasFile) {
        $docErrors[] = $slotMeta['label'] . ' is required.';
        $docMissing[] = $slotKey;
    } elseif ($hasFile) {
        $check = studentDocumentValidateFile($file, $slotKey);
        if (empty($check['valid'])) {
            $docErrors[] = ($slotMeta['label'] . ': ' . ($check['message'] ?? 'Invalid file.'));
            $docMissing[] = $slotKey;
        }
    }
}
if (!empty($docErrors)) {
    workshopRedirectWithErrors($redirectBack, $docErrors, $docMissing);
}

$passport_photo_path = '';
$signature_path = '';
$aadhar_card_path = '';
$graduation_certificate_path = '';

$password = null;
if ($is_returning_student && !empty($existing_account['password'])) {
    $hashed_password = $existing_account['password'];
} else {
    $password = bin2hex(random_bytes(8));
    $hashed_password = password_hash($password, PASSWORD_DEFAULT);
}

$aadhar = $aadhar;
$education_data = json_encode([
    'workshop' => true,
    'audience' => $isCandidateForm ? 'candidate' : 'student',
    'class_standard' => $class_standard,
    'designation' => $isCandidateForm ? $class_standard : '',
    'organisation' => $isCandidateForm ? $school_name : '',
    'school_name' => $school_name,
    'custom_fields' => $dynamicCustom,
    'dob_collected' => $dobCollected,
]);

$hasSchemeCol = hasSchemeEnrollmentColumns($conn);
$hasClassCol = true;
$classColCheck = $conn->query("SHOW COLUMNS FROM students LIKE 'class_standard'");
if (!$classColCheck || $classColCheck->num_rows === 0) {
    $hasClassCol = false;
}

$hasGradCol = function_exists('studentsTableHasColumn') ? studentsTableHasColumn($conn, 'graduation_certificate_doc') : true;
if (!$hasGradCol) {
    $conn->query("ALTER TABLE students ADD COLUMN graduation_certificate_doc VARCHAR(255) NULL DEFAULT NULL AFTER aadhar_card_doc");
    $hasGradCol = true;
}

$schemeColSql = $hasSchemeCol ? ', scheme_id' : '';
$schemeValSql = $hasSchemeCol ? ', ?' : '';
$classColSql = $hasClassCol ? ', class_standard' : '';
$classValSql = $hasClassCol ? ', ?' : '';
$gradColSql = $hasGradCol ? ', graduation_certificate_doc' : '';
$gradValSql = $hasGradCol ? ', ?' : '';

$sql = "INSERT INTO students (
    course, course_id, training_center, name, father_name, mother_name,
    dob, age, mobile, aadhar, gender, religion, marital_status,
    category, nationality, email, position,
    state, city, pincode, address, college_name, education_details,
    passport_photo, signature, aadhar_card_doc, student_id, password,
    status{$gradColSql}{$schemeColSql}{$classColSql}, registration_date
) VALUES (
    ?,?,?,?,?,?,?,?,?,?,
    ?,?,?,?,?,?,?,?,?,?,
    ?,?,?,?,?,?,?,?,
    'pending'{$gradValSql}{$schemeValSql}{$classValSql}, NOW()
)";

$stmt = $conn->prepare($sql);
if (!$stmt) {
    workshopRedirectWithErrors($redirectBack, ['Database error: ' . $conn->error], []);
}

$religion = 'Other';
$marital_status = 'Single';
$nationality = 'Indian';
$position = 'Student';
$empty = '';

$bindTypes = 'ssisss' . 'issssss' . 'ssss' . 'ssssss' . 'sssss';
$bindArgs = [
    $course_name, $course_id, $training_center, $name, $father_name,
    $mother_name, $dob, $age, $mobile, $aadhar, $gender, $religion, $marital_status,
    $category, $nationality, $email, $position,
    $state, $city, $pincode, $address, $school_name, $education_data,
    $passport_photo_path, $signature_path, $aadhar_card_path, $student_id, $hashed_password,
];
if ($hasGradCol) {
    $bindTypes .= 's';
    $bindArgs[] = $graduation_certificate_path;
}
if ($hasSchemeCol) {
    $bindTypes .= 'i';
    $bindArgs[] = $scheme_id;
}
if ($hasClassCol) {
    $bindTypes .= 's';
    $bindArgs[] = $class_standard;
}

$stmt->bind_param($bindTypes, ...$bindArgs);
if (!$stmt->execute()) {
    $absPhoto = __DIR__ . '/../' . $passport_photo_path;
    if (is_file($absPhoto)) {
        unlink($absPhoto);
    }
    if ($signature_path !== '') {
        $absSign = __DIR__ . '/../' . $signature_path;
        if (is_file($absSign)) {
            unlink($absSign);
        }
    }
    if ($aadhar_card_path !== '') {
        $absAadhar = __DIR__ . '/../' . $aadhar_card_path;
        if (is_file($absAadhar)) {
            unlink($absAadhar);
        }
    }
    if ($graduation_certificate_path !== '') {
        $absGrad = __DIR__ . '/../' . $graduation_certificate_path;
        if (is_file($absGrad)) {
            unlink($absGrad);
        }
    }
    workshopRedirectWithErrors($redirectBack, ['Registration failed: ' . $stmt->error], []);
}
$stmt->close();

$student_record_id = (int)$conn->insert_id;

// Save all uploaded documents (all 13 dynamic slots) onto the newly created student record
if ($student_record_id > 0 && !empty($_FILES)) {
    studentDocumentSaveUploads($conn, [
        'id' => $student_record_id,
        'student_id' => $student_id,
        'course_id' => $course_id,
        'scheme_id' => $scheme_id,
    ], $_FILES, []);
}

if ($student_record_id > 0 && file_exists(__DIR__ . '/../includes/nielit_registration_helper.php')) {
    require_once __DIR__ . '/../includes/nielit_registration_helper.php';
    syncNielitRegistrationNoDefault($conn, $student_record_id, null);
}

if (isMultiCourseSystemInstalled($conn) && $student_record_id > 0) {
    $account_id = null;
    if ($is_returning_student && !empty($existing_account['id'])) {
        $account_id = (int)$existing_account['id'];
        if ($aadhar !== '') {
            $upStmt = $conn->prepare("UPDATE student_accounts SET aadhar = ? WHERE id = ? AND (aadhar IS NULL OR aadhar = '' OR aadhar LIKE 'NOAADHAR%')");
            if ($upStmt) {
                $upStmt->bind_param('si', $aadhar, $account_id);
                $upStmt->execute();
                $upStmt->close();
            }
        }
    } else {
        // student_accounts.aadhar is UNIQUE — use a non-colliding placeholder when Aadhar is skipped.
        $accountAadhar = $aadhar !== ''
            ? $aadhar
            : ('NOAADHAR/' . preg_replace('/[^A-Za-z0-9\/]/', '', $student_id));
        $account_id = createStudentAccount($conn, [
            'student_id' => $student_id,
            'aadhar' => $accountAadhar,
            'name' => $name,
            'email' => $email,
            'mobile' => $mobile,
            'password' => $hashed_password,
            'dob' => $dob,
            'gender' => $gender,
        ]);
        if (!$account_id && $aadhar !== '') {
            $refetch = findAccountByAadhar($conn, $aadhar);
            $account_id = !empty($refetch['id']) ? (int)$refetch['id'] : null;
        }
        if (!$account_id) {
            $refetch = workshopFindAccountByMobile($conn, $mobile);
            $account_id = !empty($refetch['id']) ? (int)$refetch['id'] : null;
        }
    }
    if ($account_id) {
        linkStudentRecordToAccount($conn, $student_record_id, $account_id);
        createStudentEnrollment($conn, $account_id, $course_id, $student_record_id, 'pending', $scheme_id);
    }
}

// Ensure any existing student rows without Aadhar get updated with the newly provided Aadhar
if ($aadhar !== '' && !empty($student_id)) {
    $escAadhar = $conn->real_escape_string($aadhar);
    $escSid = $conn->real_escape_string($student_id);
    $conn->query("UPDATE students SET aadhar = '$escAadhar' WHERE student_id = '$escSid' AND (aadhar IS NULL OR aadhar = '' OR aadhar = '0')");
}

if ($is_returning_student) {
    $_SESSION['success'] = "Workshop registration submitted for <strong>$name</strong>. Student ID: <strong>$student_id</strong>. Log in to your dashboard with your existing password. Enrollment will show <strong>Active</strong> after admin verifies your documents.";
    $_SESSION['registration_email_sent'] = false;
    $_SESSION['registration_email_queued'] = false;
} else {
    $email_queued = dispatchRegistrationEmailAsync($email, $name, $student_id, $password, $course_name, $training_center);
    $_SESSION['success'] = "Workshop registration successful! Student ID: <strong>$student_id</strong>, Password: <strong>$password</strong>. You can log in to your student dashboard now. Status will change to <strong>Active</strong> after admin verifies your documents.";
    if ($email_queued) {
        $_SESSION['success'] .= " Confirmation email is being sent to <strong>$email</strong>.";
    } else {
        $_SESSION['success'] .= " Please save your credentials shown on the next screen.";
    }
    $_SESSION['registration_email_sent'] = false;
    $_SESSION['registration_email_queued'] = $email_queued;

    if (file_exists(__DIR__ . '/../includes/activity_logger.php')) {
        require_once __DIR__ . '/../includes/activity_logger.php';
        logActivity($conn, [
            'actor_type' => 'student',
            'actor_id' => (string) $student_id,
            'actor_name' => $name,
            'action' => 'student_register',
            'entity_type' => 'course',
            'entity_id' => isset($course_id) ? (string) $course_id : null,
            'entity_name' => $course_name,
            'description' => 'Student "' . $name . '" (' . $student_id . ') registered for workshop/course "' . $course_name . '".',
            'details' => ['email' => $email, 'form' => 'workshop'],
        ]);
    }
}

$_SESSION['student_id'] = $student_id;
$_SESSION['student_password'] = $password ?? '';
$_SESSION['student_email'] = $email;
$_SESSION['course_name'] = $course_name;
$_SESSION['training_center'] = $training_center;
$_SESSION['is_returning_student'] = $is_returning_student;
$onlineOffer = payment_course_offer($conn, (int) ($course_id ?? 0));
$_SESSION['online_payment_required'] = !empty($onlineOffer['enabled']);
$_SESSION['online_payment_amount'] = (float) ($onlineOffer['amount'] ?? 0);
$_SESSION['online_payment_receive'] = (int) ($onlineOffer['receive_amount'] ?? 0);
$_SESSION['online_payment_platform_fee'] = (float) ($onlineOffer['platform_fee'] ?? 0);
$_SESSION['online_payment_course'] = (string) ($onlineOffer['course_name'] ?? $course_name);

finalizeRegistrationRedirect(APP_URL . '/student/registration_success.php');
