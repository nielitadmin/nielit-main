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
$formatEnteredDate = static function ($value): string {
    $text = trim((string) $value);
    if ($text === '' || $text === '—' || $text === '-' || strcasecmp($text, 'DD-MM-YYYY') === 0 || $text === '0000-00-00') {
        return '';
    }
    $ts = strtotime($text);
    return $ts ? date('d-m-Y', $ts) : '';
};
$issuedOnFormatted = $formatEnteredDate($staff['issued_on'] ?? '');
$validUptoFormatted = $formatEnteredDate($staff['valid_upto'] ?? '');

$photoUrl = staffPhotoUrl($staff);
$signUrl = staffSignatureUrl($staff);
$logoUrl = '../assets/images/bhubaneswar_logo.png';
$issuerSign = '../assets/images/id-card-issuing-signature.png';

$formatName = static function ($value): string {
    $text = trim((string) $value);
    if ($text === '') {
        return '—';
    }
    return (string) preg_replace('/\b(Ms|Mrs|Mr|Dr)\.\s*/i', '$1. ', $text);
};
$maskAadhaar = static function ($value): string {
    $digits = preg_replace('/\D/', '', (string) $value);
    if (strlen($digits) < 4) {
        return '—';
    }
    return 'XXXX XXXX ' . substr($digits, -4);
};
$designationRaw = trim((string) ($staff['designation'] ?? ''));
$isInternDesignation = strcasecmp($designationRaw, 'Intern') === 0;
$hasInternDateRows = $isInternDesignation && ($issuedOnFormatted !== '' || $validUptoFormatted !== '');
$dobFormatted = $formatEnteredDate($staff['date_of_birth'] ?? '');
$dobDisplay = $dobFormatted !== '' ? $dobFormatted : '—';
$aadhaarDisplay = $maskAadhaar($staff['aadhaar_no'] ?? '');
$nameHiDisplay = trim((string) ($staff['name_hi'] ?? ''));
if ($nameHiDisplay === '' && stripos((string) ($staff['name'] ?? ''), 'sunita') !== false) {
    $nameHiDisplay = 'सुनीता तराई';
}

$centreKey = strtolower(trim((string) ($staff['nielit_centre'] ?? '')));
$isRaipur = $centreKey !== '' && str_contains($centreKey, 'raipur');
$issuerSignRel = $isRaipur
    ? 'assets/images/id-card-issuing-signature-raipur.png'
    : 'assets/images/id-card-issuing-signature.png';
$issuerSignAbs = __DIR__ . '/../' . $issuerSignRel;
$issuerSignVer = is_file($issuerSignAbs) ? (string) @filemtime($issuerSignAbs) : '1';
$issuerSign = '../' . $issuerSignRel . '?v=' . rawurlencode($issuerSignVer);
$orgTitle = $isRaipur
    ? 'NATIONAL INSTITUTE OF ELECTRONICS AND INFORMATION TECHNOLOGY, RAIPUR'
    : 'NATIONAL INSTITUTE OF ELECTRONICS AND INFORMATION TECHNOLOGY, BHUBANESWAR';

$centre = null;
if ($centreKey !== '') {
    if (str_contains($centreKey, 'bales') || str_contains($centreKey, 'balasore') || str_contains($centreKey, 'baleshwar')) {
        $centre = [
            'title' => 'NIELIT Baleswar Extension Centre',
            'address' => 'F.M Golei, BSNL Bhawan, Ground Floor, Balasore-756001, Odisha',
            'phone' => '06782-240354',
            'regional' => 'Regional Centre: NIELIT Bhubaneswar',
            'website' => 'www.nielit.gov.in/NielitMain/BLS',
        ];
    } elseif ($isRaipur) {
        $centre = [
            'title' => 'NIELIT Raipur',
            'address' => '2nd Floor, CBD Building, Nava Raipur Atal Nagar, Chhattisgarh-492013',
            'phone' => '0771-2990566',
            'website' => 'www.nielit.gov.in/NielitMain/RAR',
        ];
    } elseif (str_contains($centreKey, 'bhubaneswar') || str_contains($centreKey, 'bhubaneshwar')) {
        $centre = [
            'title' => 'NIELIT Bhubaneswar',
            'address' => '3rd Floor, North Side, OCAC Tower, Acharya Vihar, Bhubaneswar-751013, Odisha',
            'phone' => '0674-2960354',
            'website' => 'www.nielit.gov.in/NielitMain/BBS',
        ];
    }
}
$centreWebsite = $centre['website'] ?? 'www.nielit.gov.in/NielitMain/BBS';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ID Card - <?php echo $h($staff['name']); ?></title>
    <style>
        @font-face { font-family: "Noto Sans"; src: url("../assets/fonts/NotoSans-Regular.ttf") format("truetype"); font-weight: 400; }
        @font-face { font-family: "Noto Sans"; src: url("../assets/fonts/NotoSans-Bold.ttf") format("truetype"); font-weight: 700; }
        @font-face { font-family: "Noto Sans Devanagari"; src: url("../assets/fonts/NotoSansDevanagari-Regular.ttf") format("truetype"); font-weight: 400; }
        @font-face { font-family: "Noto Sans Devanagari"; src: url("../assets/fonts/NotoSansDevanagari-Bold.ttf") format("truetype"); font-weight: 700; }
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; }
        body { background: #d5e2ee; color: #16324f; font-family: "Noto Sans", "Noto Sans Devanagari", sans-serif; }
        .toolbar { display: flex; gap: 8px; justify-content: center; align-items: center; padding: 14px; }
        .toolbar button, .toolbar a { border: 0; background: #0d3b66; color: #fff; padding: 8px 14px; border-radius: 6px; text-decoration: none; cursor: pointer; font: 600 13px "Noto Sans", sans-serif; }
        .sheet { display: flex; flex-wrap: wrap; gap: 18px; justify-content: center; padding: 8px 16px 28px; }
        .card {
            width: 54mm;
            height: 85.6mm;
            position: relative;
            overflow: hidden;
            background: linear-gradient(180deg, #FFFFFF 0%, #E8F2FC 100%);
            color: #0C447C;
        }
        .card-watermark {
            position: absolute;
            top: 50%;
            left: 50%;
            width: 32mm;
            height: auto;
            transform: translate(-50%, -50%);
            opacity: 0.10;
            z-index: 0;
            pointer-events: none;
        }
        .card-bg-lines {
            position: absolute;
            inset: 0;
            width: 100%;
            height: 100%;
            z-index: 0;
            pointer-events: none;
            display: block;
        }
        .card-dots {
            position: absolute;
            right: 2.5mm;
            width: 10mm;
            height: 10mm;
            background-image: radial-gradient(rgba(55, 138, 221, 0.22) 0.45mm, transparent 0.45mm);
            background-size: 2.1mm 2.1mm;
            z-index: 0;
            pointer-events: none;
        }
        .card-dots--front { top: 26mm; }
        .card-dots--back { top: 8mm; }
        .wave-bleed {
            position: absolute;
            left: -3mm;
            width: 60mm;
            pointer-events: none;
            z-index: 0;
            display: block;
        }
        .front-top-wave { top: -3mm; height: 29mm; }
        .front-bottom-wave { bottom: -3mm; height: 6.2mm; }
        .back-top-wave { top: -3mm; height: 9.5mm; }
        .back-bottom-wave { bottom: -3mm; height: 9.8mm; }
        .front-head {
            position: relative;
            z-index: 1;
            height: 23.5mm;
            padding: 1.6mm 3.2mm 0;
            text-align: center;
        }
        .logo-panel {
            display: inline-block;
            background: #FFFFFF;
            border-radius: 1.6mm;
            padding: 0.6mm 1.5mm;
        }
        .logo { width: 14.5mm; height: auto; display: block; margin: 0 auto; }
        .org { margin-top: 0.4mm; font-size: 4.8pt; font-weight: 700; line-height: 1.12; color: #FFFFFF; }
        .org-sub { margin-top: 0.2mm; font-size: 4pt; line-height: 1.12; color: #FFFFFF; }
        .photo {
            position: absolute;
            top: 18.6mm;
            left: 50%;
            width: 21.5mm;
            height: 26.5mm;
            margin-left: -10.75mm;
            background: #FFFFFF;
            border: 0.8mm solid #FFFFFF;
            border-radius: 2mm;
            box-shadow: 0 0 0 0.45mm #378ADD, 0 1.2mm 2.8mm rgba(12, 68, 124, 0.2);
            overflow: hidden;
            z-index: 2;
        }
        .photo img { width: 100%; height: 100%; object-fit: cover; object-position: center 15%; display: block; border-radius: 1.2mm; }
        .photo-empty { height: 100%; display: flex; align-items: center; justify-content: center; font-size: 6pt; color: #378ADD; background: #FFFFFF; border-radius: 1.2mm; }
        .front-body { position: relative; z-index: 1; padding: 21.8mm 3.2mm 4.8mm; height: 62.1mm; display: flex; flex-direction: column; }
        .front-fields { flex: 1; display: flex; flex-direction: column; justify-content: flex-start; padding-bottom: 1.5mm; }
        .identity-block { text-align: center; margin-bottom: 1.2mm; }
        .name-en { font-size: 8.2pt; font-weight: 700; line-height: 1.12; color: #0C447C; white-space: nowrap; }
        .name-hi { margin-top: 0.6mm; font-family: "Noto Sans Devanagari", sans-serif; font-size: 7.4pt; font-weight: 600; color: #000000; line-height: 1.45; }
        .desig-value {
            display: inline-block;
            margin-top: 0.8mm;
            background: #378ADD;
            color: #FFFFFF;
            border-radius: 2.2mm;
            padding: 0.45mm 2.2mm;
            max-width: 44mm;
            font-size: 7pt;
            font-weight: 600;
            line-height: 1.15;
            text-align: center;
            white-space: normal;
        }
        .row { display: grid; grid-template-columns: 20.5mm 2.2mm 1fr; align-items: start; margin-bottom: 0.6mm; }
        .row:last-child { margin-bottom: 0; }
        .lab { font-size: 6.4pt; font-weight: 700; line-height: 1.1; color: #0C447C; }
        .lab span, .hi { display: block; margin-top: 0.35mm; font-family: "Noto Sans Devanagari", sans-serif; font-size: 5.1pt; font-weight: 600; color: #000000; line-height: 1.45; }
        .colon { font-size: 6.4pt; font-weight: 700; line-height: 1.1; color: #0C447C; }
        .val { font-size: 6.7pt; font-weight: 600; line-height: 1.15; color: #0C447C; overflow-wrap: anywhere; }
        .card--compact .photo { top: 18.2mm; width: 17mm; height: 21mm; margin-left: -8.5mm; }
        .card--compact .front-body { padding: 16.6mm 3.2mm 4.8mm; }
        .card--compact .identity-block { margin-bottom: 0.9mm; }
        .card--compact .name-en { font-size: 7.8pt; }
        .card--compact .name-hi { font-size: 6.8pt; }
        .card--compact .desig-value { margin-top: 0.6mm; font-size: 6.4pt; padding: 0.4mm 2mm; }
        .card--compact .row { margin-bottom: 0.8mm; }
        .card--compact .lab, .card--compact .colon { font-size: 5.8pt; line-height: 1.08; }
        .card--compact .lab span { font-size: 5pt; line-height: 1.45; margin-top: 0.4mm; }
        .card--compact .val { font-size: 6pt; line-height: 1.12; }
        .signs { display: flex; justify-content: space-between; gap: 3mm; margin-top: auto; }
        .sign { width: 22mm; text-align: center; }
        .sign .line { height: 5.2mm; display: flex; align-items: flex-end; justify-content: center; }
        .sign img { max-width: 20mm; max-height: 4.8mm; object-fit: contain; mix-blend-mode: multiply; background: transparent; }
        .sign--authority img { width: 18mm; max-width: 18mm; max-height: 5.2mm; filter: contrast(1.45) brightness(0.8); }
        .sign .cap { margin-top: 0.35mm; font-family: "Noto Sans Devanagari", sans-serif; font-size: 5pt; color: #000000; line-height: 1.45; }
        .back-body { position: relative; z-index: 1; height: 100%; padding: 6.4mm 3.2mm 7.4mm; display: flex; flex-direction: column; }
        .back-body .lab { font-size: 5.3pt; line-height: 1.06; }
        .back-body .lab span { margin-top: 0.3mm; font-family: "Noto Sans Devanagari", sans-serif; font-size: 5pt; line-height: 1.45; }
        .back-body .colon { font-size: 5.3pt; line-height: 1.06; }
        .back-kicker { text-align: center; font-size: 6.2pt; font-weight: 700; color: #0C447C; margin-top: 0; padding-bottom: 0.35mm; border-bottom: 0.25mm solid #378ADD; margin-bottom: 0; }
        .back-kicker span { display: block; margin-top: 0.3mm; font-family: "Noto Sans Devanagari", sans-serif; font-size: 5.2pt; font-weight: 600; color: #000000; line-height: 1.45; }
        .back-row { display: grid; grid-template-columns: 15.2mm 1.4mm minmax(0, 1fr); align-items: start; margin-top: 0.45mm; width: 100%; }
        .back-val { font-size: 6.2pt; font-weight: 600; line-height: 1.12; color: #0C447C; overflow-wrap: anywhere; min-width: 0; }
        .back-val.email-val { font-size: 6.5pt; font-weight: 600; white-space: nowrap; }
        .rule { border: 0; border-top: 0.25mm solid #378ADD; margin: 0.45mm 0 0.25mm; }
        .section { text-align: center; font-size: 5.9pt; font-weight: 700; color: #0C447C; letter-spacing: 0.2pt; }
        .instructions { margin: 0.25mm 0 0; padding-left: 3.4mm; font-size: 5pt; line-height: 1.1; color: #0C447C; }
        .instructions li { margin-bottom: 0.1mm; }
        .centre { margin-top: 0.25mm; text-align: center; font-size: 5pt; line-height: 1.12; color: #0C447C; }
        .centre strong { display: block; font-size: 5.6pt; margin-bottom: 0.3mm; color: #0C447C; }
        .centre-regional { display: block; font-weight: 400; font-size: 5pt; margin-top: 0.1mm; }
        .social-strip { display: block; width: 46mm; height: auto; margin: 0.5mm auto 0; mix-blend-mode: multiply; background: transparent; }
        .website { position: absolute; left: 3.2mm; right: 3.2mm; bottom: 3mm; z-index: 2; text-align: center; font-size: 5pt; font-weight: 600; line-height: 1.2; color: #FFFFFF; white-space: nowrap; }
        @media screen {
            .sheet { zoom: 1.7; }
            .card { box-shadow: 0 8px 18px rgba(18, 48, 78, 0.18); }
        }
        @page { size: 54mm 85.6mm; margin: 0; }
        @media print {
            body { background: #fff; }
            .toolbar { display: none; }
            .sheet { display: block; padding: 0; zoom: 1; }
            .card { box-shadow: none; break-after: page; page-break-after: always; }
            .card:last-child { break-after: auto; page-break-after: auto; }
            * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <button type="button" onclick="window.print()">Print / Save PDF</button>
        <a href="staff_profile.php?id=<?php echo $facultyId; ?>">Edit details</a>
        <a href="manage_faculty.php">Back to staff</a>
    </div>
    <div class="sheet">
        <article class="card<?php echo $hasInternDateRows ? ' card--compact' : ''; ?>">
            <svg class="card-bg-lines" viewBox="0 0 540 856" preserveAspectRatio="none" aria-hidden="true">
                <path d="M-20 430 C 120 390, 380 470, 560 420" fill="none" stroke="#378ADD" stroke-opacity="0.15" stroke-width="3.5"></path>
                <path d="M-20 530 C 140 570, 380 490, 560 540" fill="none" stroke="#378ADD" stroke-opacity="0.15" stroke-width="3.5"></path>
                <path d="M-20 640 C 130 600, 390 680, 560 630" fill="none" stroke="#378ADD" stroke-opacity="0.15" stroke-width="3"></path>
            </svg>
            <div class="card-dots card-dots--front" aria-hidden="true"></div>
            <svg class="wave-bleed front-top-wave" viewBox="0 0 600 290" preserveAspectRatio="none" aria-hidden="true">
                <path d="M0 0 H600 V248 C 460 280, 140 280, 0 248 Z" fill="#B5D4F4"></path>
                <path d="M0 0 H600 V228 C 460 262, 140 262, 0 228 Z" fill="#378ADD"></path>
                <path d="M0 0 H600 V206 C 460 238, 140 238, 0 206 Z" fill="#0C447C"></path>
                <path d="M0 249 C 140 281, 460 281, 600 249" fill="none" stroke="#FF9933" stroke-width="3"></path>
                <path d="M0 252 C 140 284, 460 284, 600 252" fill="none" stroke="#FFFFFF" stroke-width="3"></path>
                <path d="M0 255 C 140 287, 460 287, 600 255" fill="none" stroke="#138808" stroke-width="3"></path>
            </svg>
            <div class="front-head">
                <div class="logo-panel"><img class="logo" src="<?php echo $h($logoUrl); ?>" alt="NIELIT"></div>
                <div class="org"><?php echo $h($orgTitle); ?></div>
                <div class="org-sub">(An Autonomous Scientific Society of Ministry of Electronics &amp; Information Technology (MeitY), <span style="white-space:nowrap;">Govt. of India)</span></div>
            </div>
            <div class="photo">
                <?php if ($photoUrl !== ''): ?>
                    <img src="<?php echo $h($photoUrl); ?>" alt="">
                <?php else: ?>
                    <div class="photo-empty">Photo</div>
                <?php endif; ?>
            </div>
            <div class="front-body">
                <div class="front-fields">
                    <div class="identity-block">
                        <div class="name-en"><?php echo $h($formatName($staff['name'] ?? '')); ?></div>
                        <?php if ($nameHiDisplay !== ''): ?>
                            <div class="name-hi"><?php echo $h($nameHiDisplay); ?></div>
                        <?php endif; ?>
                        <div class="desig-value"><?php echo $show($designationRaw); ?></div>
                    </div>
                    <div class="row"><div class="lab">Date of Birth<span>जन्म तारीख</span></div><div class="colon">:</div><div class="val"><?php echo $h($dobDisplay); ?></div></div>
                    <div class="row"><div class="lab">Blood Group<span>ब्लड ग्रुप</span></div><div class="colon">:</div><div class="val"><?php echo $show($staff['blood_group'] ?? ''); ?></div></div>
                    <?php if ($isInternDesignation && $issuedOnFormatted !== ''): ?>
                    <div class="row"><div class="lab">ID Card Issued On<span>जारी तिथि</span></div><div class="colon">:</div><div class="val"><?php echo $h($issuedOnFormatted); ?></div></div>
                    <?php endif; ?>
                    <?php if ($isInternDesignation && $validUptoFormatted !== ''): ?>
                    <div class="row"><div class="lab">ID Card Valid Upto<span>वैध तिथि</span></div><div class="colon">:</div><div class="val"><?php echo $h($validUptoFormatted); ?></div></div>
                    <?php endif; ?>
                </div>
                <div class="signs">
                    <div class="sign">
                        <div class="line"><?php if ($signUrl !== ''): ?><img src="<?php echo $h($signUrl); ?>" alt=""><?php endif; ?></div>
                        <div class="cap">कर्मचारी का हस्ताक्षर</div>
                    </div>
                    <div class="sign sign--authority">
                        <div class="line"><img src="<?php echo $h($issuerSign); ?>" alt=""></div>
                        <div class="cap">जारीकर्ता प्राधिकारी के हस्ताक्षर</div>
                    </div>
                </div>
            </div>
            <svg class="wave-bleed front-bottom-wave" viewBox="0 0 600 64" preserveAspectRatio="none" aria-hidden="true">
                <path d="M0 14 C 150 0, 450 0, 600 14 V64 H0 Z" fill="#B5D4F4"></path>
                <path d="M0 22 C 150 8, 450 8, 600 22 V64 H0 Z" fill="#378ADD"></path>
                <path d="M0 32 C 150 18, 450 18, 600 32 V64 H0 Z" fill="#0C447C"></path>
            </svg>
        </article>

        <article class="card<?php echo $hasInternDateRows ? ' card--compact' : ''; ?>">
            <svg class="card-bg-lines" viewBox="0 0 540 856" preserveAspectRatio="none" aria-hidden="true">
                <path d="M-20 260 C 120 220, 380 300, 560 250" fill="none" stroke="#378ADD" stroke-opacity="0.15" stroke-width="3.5"></path>
                <path d="M-20 420 C 140 460, 380 380, 560 430" fill="none" stroke="#378ADD" stroke-opacity="0.15" stroke-width="3.5"></path>
                <path d="M-20 580 C 130 540, 390 620, 560 570" fill="none" stroke="#378ADD" stroke-opacity="0.15" stroke-width="3"></path>
            </svg>
            <div class="card-dots card-dots--back" aria-hidden="true"></div>
            <svg class="wave-bleed back-top-wave" viewBox="0 0 600 95" preserveAspectRatio="none" aria-hidden="true">
                <path d="M0 0 H600 V68 C 440 84, 160 84, 0 68 Z" fill="#B5D4F4"></path>
                <path d="M0 0 H600 V58 C 440 74, 160 74, 0 58 Z" fill="#378ADD"></path>
                <path d="M0 0 H600 V48 C 440 64, 160 64, 0 48 Z" fill="#0C447C"></path>
                <path d="M0 70 C 160 86, 440 86, 600 70" fill="none" stroke="#FF9933" stroke-width="2.5"></path>
                <path d="M0 72.5 C 160 88.5, 440 88.5, 600 72.5" fill="none" stroke="#FFFFFF" stroke-width="2.5"></path>
                <path d="M0 75 C 160 91, 440 91, 600 75" fill="none" stroke="#138808" stroke-width="2.5"></path>
            </svg>
            <div class="back-body">
                <div class="back-kicker">Emp. Contact Details<span>कर्मचारी का पता</span></div>
                <div class="back-row"><div class="lab">Aadhaar No.<span>आधार नंबर</span></div><div class="colon">:</div><div class="back-val"><?php echo $h($aadhaarDisplay); ?></div></div>
                <div class="back-row"><div class="lab">Address<span>पता</span></div><div class="colon">:</div><div class="back-val"><?php echo nl2br($show($staff['address'] ?? '')); ?></div></div>
                <div class="back-row"><div class="lab">Mobile No.<span>दूरभाष नं</span></div><div class="colon">:</div><div class="back-val"><?php echo $show($staff['phone'] ?? ''); ?></div></div>
                <div class="back-row"><div class="lab">Emergency Contact No.<span>आपातकाल संपर्क नंबर</span></div><div class="colon">:</div><div class="back-val"><?php echo $show($staff['emergency_phone'] ?? ''); ?></div></div>
                <div class="back-row"><div class="lab">Email ID<span>ईमेल आईडी</span></div><div class="colon">:</div><div class="back-val email-val"><?php echo $show($staff['email'] ?? ''); ?></div></div>
                <hr class="rule">
                <div class="section">INSTRUCTION</div>
                <ul class="instructions">
                    <li>Please surrender the ID card on cessation of validity.</li>
                    <li>In case of loss, duplicate Card will be issued on payment of Rs. 200/-.</li>
                    <li>Loss of card needs to be reported to the police station.</li>
                </ul>
                <div class="section" style="margin-top:0.5mm;">ADDRESS</div>
                <?php if ($centre): ?>
                    <p class="centre"><strong><?php echo $h($centre['title']); ?></strong><?php echo $h($centre['address']); ?><br>Phone: <?php echo $h($centre['phone']); ?><?php if (!empty($centre['regional'])): ?><span class="centre-regional"><?php echo $h($centre['regional']); ?></span><?php endif; ?></p>
                <?php elseif ($centreKey !== ''): ?>
                    <p class="centre"><strong><?php echo $h($staff['nielit_centre']); ?></strong>Phone: —</p>
                <?php else: ?>
                    <p class="centre"><strong>NIELIT Bhubaneswar</strong>3rd Floor, North Side, OCAC Tower, Acharya Vihar, Bhubaneswar-751013, Odisha<br>Phone: 0674-2960354</p>
                <?php endif; ?>
                <img class="social-strip" src="../assets/images/social_strip_transparent.png" alt="">
            </div>
            <svg class="wave-bleed back-bottom-wave" viewBox="0 0 600 92" preserveAspectRatio="none" aria-hidden="true">
                <path d="M0 10 C 160 0, 440 0, 600 10 V92 H0 Z" fill="#B5D4F4"></path>
                <path d="M0 17 C 160 7, 440 7, 600 17 V92 H0 Z" fill="#378ADD"></path>
                <path d="M0 24 C 160 14, 440 14, 600 24 V92 H0 Z" fill="#0C447C"></path>
            </svg>
            <div class="website">Website: <?php echo $h($centreWebsite); ?></div>
        </article>
    </div>
</body>
</html>
