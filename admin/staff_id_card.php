<?php
session_start();
require_once __DIR__ . '/../config/config.php';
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

$admin_role = $_SESSION['admin_role'] ?? '';
if (!in_array($admin_role, ['master_admin'], true)) {
    header('Location: dashboard.php');
    exit();
}

$facultyId = (int) ($_GET['id'] ?? 0);
$staff = $facultyId > 0 ? loadStaffProfileById($conn, $facultyId) : null;
if (!$staff) {
    http_response_code(404);
    exit('Staff member not found.');
}

$h = static function ($value): string {
    return htmlspecialchars(trim((string) $value), ENT_QUOTES, 'UTF-8');
};
$show = static function ($value) use ($h): string {
    $text = trim((string) $value);
    return $text !== '' ? $h($text) : '—';
};

$photoUrl = staffPhotoUrl($staff);
$signUrl = staffSignatureUrl($staff);
$dob = '';
if (!empty($staff['date_of_birth'])) {
    $dobTs = strtotime((string) $staff['date_of_birth']);
    $dob = $dobTs ? date('d-m-Y', $dobTs) : '';
}
$aadhaar = preg_replace('/\D/', '', (string) ($staff['aadhaar_no'] ?? ''));
$logoUrl = (defined('APP_URL') ? rtrim((string) APP_URL, '/') : '') . '/assets/images/bhubaneswar_logo.png';
$socialUrl = (defined('APP_URL') ? rtrim((string) APP_URL, '/') : '') . '/assets/images/id-card-social.png';
$issuerSign = (defined('APP_URL') ? rtrim((string) APP_URL, '/') : '') . '/assets/images/id-card-issuing-signature.png';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ID Card - <?php echo $h($staff['name']); ?></title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; background: #e8eef5; font-family: Arial, "Nirmala UI", sans-serif; color: #111; }
        .toolbar { display: flex; gap: 8px; justify-content: center; padding: 16px; }
        .toolbar button, .toolbar a { border: 0; background: #0d3b66; color: #fff; padding: 8px 14px; border-radius: 6px; text-decoration: none; cursor: pointer; }
        .sheet { display: flex; flex-wrap: wrap; gap: 24px; justify-content: center; padding: 0 16px 32px; }
        .card { width: 360px; min-height: 560px; background: #fff; border-radius: 18px; overflow: hidden; box-shadow: 0 8px 24px rgba(15, 23, 42, 0.12); position: relative; }
        .front-top { background: linear-gradient(180deg, #d7eefc 0%, #f7fbfe 100%); text-align: center; padding: 12px 14px 62px; }
        .front-top img.logo { width: 156px; height: auto; }
        .org { margin-top: 4px; color: #1d4f91; font-weight: 700; font-size: 11px; line-height: 1.25; }
        .org-sub { margin-top: 4px; font-size: 10px; line-height: 1.3; color: #1e293b; }
        .photo-wrap { width: 118px; height: 138px; margin: -46px auto 0; background: #fff; border-radius: 14px; overflow: hidden; border: 3px solid #fff; box-shadow: 0 2px 8px rgba(15, 23, 42, 0.12); }
        .photo-wrap img { width: 100%; height: 100%; object-fit: cover; }
        .photo-empty { height: 100%; display: flex; align-items: center; justify-content: center; color: #94a3b8; font-size: 12px; }
        .bar { height: 8px; background: #8ec8ea; margin-top: 10px; }
        .front-body { padding: 14px 18px 12px; }
        .row { display: grid; grid-template-columns: 108px 10px 1fr; gap: 2px; margin-bottom: 8px; align-items: start; }
        .label { font-weight: 700; font-size: 13px; }
        .hi { display: block; color: #2563eb; font-size: 10px; font-weight: 600; }
        .value { font-weight: 700; font-size: 13px; }
        .signs { display: flex; justify-content: space-between; gap: 12px; margin-top: 18px; }
        .sign { width: 46%; text-align: center; }
        .sign img { max-width: 100%; max-height: 42px; object-fit: contain; }
        .sign .line { min-height: 42px; }
        .sign .cap { color: #2563eb; font-size: 10px; margin-top: 2px; }
        .back { padding: 16px 16px 14px; }
        .back .row { grid-template-columns: 132px 10px 1fr; margin-bottom: 6px; }
        .back .label, .back .value { font-size: 12px; }
        .section-title { text-align: center; color: #1d4ed8; font-weight: 700; text-decoration: underline; margin: 8px 0 6px; font-size: 13px; }
        .rule { border: 0; border-top: 1px solid #93c5fd; margin: 8px 0; }
        .instructions { margin: 0; padding-left: 18px; font-size: 11px; line-height: 1.35; }
        .centre { text-align: center; font-size: 11px; line-height: 1.35; margin: 0 0 6px; }
        .centre strong { font-size: 11.5px; }
        .social { margin-top: 8px; text-align: center; }
        .social img { width: 100%; height: auto; display: block; }
        @media print {
            body { background: #fff; }
            .toolbar { display: none; }
            .sheet { padding: 0; gap: 12px; }
            .card { box-shadow: none; break-inside: avoid; }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <button type="button" onclick="window.print()">Print ID card</button>
        <a href="manage_faculty.php">Back to staff</a>
    </div>
    <div class="sheet">
        <article class="card">
            <div class="front-top">
                <img class="logo" src="<?php echo $h($logoUrl); ?>" alt="NIELIT">
                <div class="org">NATIONAL INSTITUTE OF ELECTRONICS AND INFORMATION TECHNOLOGY, BHUBANESWAR</div>
                <div class="org-sub">(An Autonomous Scientific Society of Ministry of Electronics &amp; Information Technology (MeitY), Govt. of India)</div>
            </div>
            <div class="photo-wrap">
                <?php if ($photoUrl !== ''): ?>
                    <img src="<?php echo $h($photoUrl); ?>" alt="">
                <?php else: ?>
                    <div class="photo-empty">Photo</div>
                <?php endif; ?>
            </div>
            <div class="bar"></div>
            <div class="front-body">
                <div class="row"><div class="label">Name<span class="hi">नाम</span></div><div>:</div><div class="value"><?php echo $show($staff['name'] ?? ''); ?></div></div>
                <div class="row"><div class="label">Designation<span class="hi">पदनाम</span></div><div>:</div><div class="value"><?php echo $show($staff['designation'] ?? ''); ?></div></div>
                <div class="row"><div class="label">Date of Birth<span class="hi">जन्म तारीख</span></div><div>:</div><div class="value"><?php echo $show($dob); ?></div></div>
                <div class="row"><div class="label">Blood Group<span class="hi">ब्लड ग्रुप</span></div><div>:</div><div class="value"><?php echo $show($staff['blood_group'] ?? ''); ?></div></div>
                <div class="signs">
                    <div class="sign">
                        <div class="line"><?php if ($signUrl !== ''): ?><img src="<?php echo $h($signUrl); ?>" alt=""><?php endif; ?></div>
                        <div class="cap">कर्मचारी का हस्ताक्षर</div>
                    </div>
                    <div class="sign">
                        <div class="line"><img src="<?php echo $h($issuerSign); ?>" alt=""></div>
                        <div class="cap">जारीकर्ता प्राधिकारी के हस्ताक्षर</div>
                    </div>
                </div>
            </div>
        </article>

        <article class="card">
            <div class="back">
                <div class="row"><div class="label">Aadhaar No.<span class="hi">आधार नंबर</span></div><div>:</div><div class="value"><?php echo $show($aadhaar); ?></div></div>
                <div class="label" style="margin-top:8px;">Emp. Contact Details<span class="hi">कर्मचारी का पता</span></div>
                <div class="row"><div class="label">Address</div><div>:</div><div class="value"><?php echo nl2br($show($staff['address'] ?? '')); ?></div></div>
                <div class="row"><div class="label">Mobile No.<span class="hi">दूरभाष नं</span></div><div>:</div><div class="value"><?php echo $show($staff['phone'] ?? ''); ?></div></div>
                <div class="row"><div class="label">Emergency Contact No.<span class="hi">आपातकाल संपर्क नंबर</span></div><div>:</div><div class="value"><?php echo $show($staff['emergency_phone'] ?? ''); ?></div></div>
                <div class="row"><div class="label">Email ID<span class="hi">ईमेल आईडी</span></div><div>:</div><div class="value"><?php echo $show($staff['email'] ?? ''); ?></div></div>
                <hr class="rule">
                <div class="section-title">INSTRUCTION</div>
                <ul class="instructions">
                    <li>Please surrender the ID card on cessation of validity.</li>
                    <li>In case of loss, duplicate Card will be issued on payment of Rs. 200/-.</li>
                    <li>Loss of card needs to be reported to the police station.</li>
                </ul>
                <div class="section-title">ADDRESS</div>
                <p class="centre"><strong>NIELIT Baleswar Extension Centre</strong> – F.M Golei, BSNL Bhawan, Ground Floor, Balasore-756001, Odisha<br>Phone: 06782-240354</p>
                <p class="centre"><strong>Regional Centre</strong> – 3rd Floor, North Side, OCAC Tower, Acharya Vihar, Bhubaneswar– 751013, Odisha<br>Phone: 0674-2960354</p>
                <p class="centre"><strong>NIELIT Raipur Centre</strong> – 2nd Floor, CBD Building, Nava Raipur Atal Nagar, Chhattisgarh- 492013<br>Phone: 0771-2990566</p>
                <p class="centre">Website: www.nielit.gov.in/bhubaneswar/index.php</p>
                <div class="social">
                    <img src="<?php echo $h($socialUrl); ?>" alt="BHU.NIELIT, Bhu.nielit, @NielitB, @NIELITBhubaneswar">
                </div>
            </div>
        </article>
    </div>
</body>
</html>
