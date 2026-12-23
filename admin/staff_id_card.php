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
        body { margin: 0; background: #d9e3ee; font-family: Arial, "Nirmala UI", sans-serif; color: #111; }
        .toolbar { display: flex; gap: 8px; justify-content: center; padding: 16px; }
        .toolbar button, .toolbar a { border: 0; background: #0d3b66; color: #fff; padding: 8px 14px; border-radius: 6px; text-decoration: none; cursor: pointer; }
        .sheet { display: flex; flex-wrap: wrap; gap: 28px; justify-content: center; align-items: stretch; padding: 0 16px 32px; }
        .card {
            width: 378px;
            min-height: 620px;
            background: #fff;
            border: 1px solid #8eafc6;
            border-radius: 10px;
            overflow: hidden;
            position: relative;
            display: flex;
            flex-direction: column;
            box-shadow: 0 10px 24px rgba(24, 64, 102, 0.16);
        }
        .front-top {
            position: relative;
            overflow: hidden;
            background:
                radial-gradient(120% 78% at 50% -18%, rgba(255, 255, 255, 0.5) 0%, rgba(255, 255, 255, 0) 56%),
                linear-gradient(165deg, #3f8fbe 0%, #5aa6d0 48%, #78b9dc 100%);
            text-align: center;
            padding: 16px 18px 62px;
        }
        .front-top::before {
            content: "";
            position: absolute;
            top: -46%;
            left: -28%;
            width: 72%;
            height: 150%;
            background: linear-gradient(118deg, rgba(255, 255, 255, 0.32), rgba(255, 255, 255, 0));
            transform: rotate(14deg);
            pointer-events: none;
        }
        .front-top img.logo,
        .front-top .org,
        .front-top .org-sub { position: relative; z-index: 1; }
        .front-top img.logo { width: 156px; height: auto; }
        .org { margin: 8px auto 0; max-width: 330px; color: #12386c; font-weight: 700; font-size: 12px; line-height: 1.3; }
        .org-sub { margin: 6px auto 0; max-width: 330px; font-size: 10.5px; line-height: 1.35; color: #16324f; }
        .photo-wrap { width: 118px; height: 140px; margin: -48px auto 0; background: #fff; border-radius: 3px; overflow: hidden; border: 3px solid #fff; position: relative; z-index: 1; box-shadow: 0 6px 14px rgba(20, 55, 90, 0.22); }
        .photo-wrap img { width: 100%; height: 100%; object-fit: cover; }
        .photo-empty { height: 100%; display: flex; align-items: center; justify-content: center; color: #94a3b8; font-size: 12px; background: #f8fafc; }
        .bar { height: 8px; background: linear-gradient(90deg, #3f8fbe 0%, #8ec8e6 50%, #3f8fbe 100%); margin-top: 12px; }
        .front-body { padding: 14px 22px 16px; background: #fff; flex: 1; display: flex; flex-direction: column; }
        .row { display: grid; grid-template-columns: 112px 12px 1fr; gap: 2px; margin-bottom: 8px; align-items: start; }
        .label { font-weight: 700; font-size: 13px; color: #111; }
        .hi { display: block; color: #1d4ed8; font-size: 10px; font-weight: 600; }
        .value { font-weight: 700; font-size: 13px; overflow-wrap: anywhere; }
        .signs { display: flex; justify-content: space-between; gap: 12px; margin-top: auto; padding-top: 18px; }
        .sign { width: 46%; text-align: center; }
        .sign img { max-width: 100%; max-height: 42px; object-fit: contain; }
        .sign .line { min-height: 42px; }
        .sign .cap { color: #1d4ed8; font-size: 10px; margin-top: 2px; }
        .card-back {
            background:
                radial-gradient(90% 36% at 50% 0%, rgba(255, 255, 255, 0.9) 0%, rgba(255, 255, 255, 0) 68%),
                linear-gradient(180deg, #eef8fd 0%, #c9e6f5 100%);
        }
        .back {
            padding: 18px 18px 14px;
            flex: 1;
            background:
                radial-gradient(90% 36% at 50% 0%, rgba(255, 255, 255, 0.9) 0%, rgba(255, 255, 255, 0) 68%),
                linear-gradient(180deg, #eef8fd 0%, #c9e6f5 100%);
        }
        .back-row { display: grid; grid-template-columns: 148px 1fr; gap: 8px; margin-bottom: 7px; align-items: start; }
        .back-label { font-weight: 700; font-size: 12px; line-height: 1.25; }
        .back-label span { display: block; color: #1d4ed8; font-size: 10px; font-weight: 600; }
        .back-value { font-weight: 700; font-size: 12px; line-height: 1.3; overflow-wrap: anywhere; }
        .back-heading { font-weight: 700; font-size: 12px; margin: 8px 0 6px; }
        .back-heading span { display: block; color: #1d4ed8; font-size: 10px; }
        .section-title { text-align: center; color: #1d4ed8; font-weight: 700; text-decoration: underline; margin: 8px 0 6px; font-size: 13px; }
        .rule { border: 0; border-top: 1px solid #7eb6dc; margin: 10px 0 8px; }
        .instructions { margin: 0; padding-left: 18px; font-size: 11px; line-height: 1.4; }
        .centre { text-align: center; font-size: 11px; line-height: 1.35; margin: 0 0 7px; }
        .centre strong { font-size: 11.5px; }
        .social { margin-top: 8px; text-align: center; }
        .social img { width: 100%; height: auto; display: block; }
        @media print {
            body { background: #fff; }
            .toolbar { display: none; }
            .sheet { padding: 0; gap: 10px; }
            .card { box-shadow: none; break-inside: avoid; }
            .photo-wrap { box-shadow: none; }
            * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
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

        <article class="card card-back">
            <div class="back">
                <div class="back-row"><div class="back-label">Aadhaar No.<span>आधार नंबर</span></div><div class="back-value">: <?php echo $show($aadhaar); ?></div></div>
                <div class="back-heading">Emp. Contact Details<span>कर्मचारी का पता</span></div>
                <div class="back-row"><div class="back-label">Address</div><div class="back-value">: <?php echo nl2br($show($staff['address'] ?? '')); ?></div></div>
                <div class="back-row"><div class="back-label">Mobile No.<span>दूरभाष नं</span></div><div class="back-value">: <?php echo $show($staff['phone'] ?? ''); ?></div></div>
                <div class="back-row"><div class="back-label">Emergency Contact No.<span>आपातकाल संपर्क नंबर</span></div><div class="back-value">: <?php echo $show($staff['emergency_phone'] ?? ''); ?></div></div>
                <div class="back-row"><div class="back-label">Email ID<span>ईमेल आईडी</span></div><div class="back-value">: <?php echo $show($staff['email'] ?? ''); ?></div></div>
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
