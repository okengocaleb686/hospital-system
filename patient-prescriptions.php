<?php
session_start();
require_once __DIR__ . '/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'patient') {
    header('Location: index.html');
    exit;
}

$userId = (int)$_SESSION['user_id'];
$patientColumns = [];
foreach ($pdo->query('SHOW COLUMNS FROM patients')->fetchAll() as $column) {
    $patientColumns[$column['Field']] = true;
}
$patientSelect = ['id', 'full_name'];
if (isset($patientColumns['patient_number'])) {
    $patientSelect[] = 'patient_number';
}
$profileStmt = $pdo->prepare('SELECT ' . implode(', ', $patientSelect) . ' FROM patients WHERE user_id = ? LIMIT 1');
$profileStmt->execute([$userId]);
$patient = $profileStmt->fetch();
if (!$patient) {
    http_response_code(403);
    exit('Patient profile not found.');
}

$h = static function ($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
};
$patientId = (int)$patient['id'];
$patientName = trim((string)($patient['full_name'] ?? '')) ?: (string)($_SESSION['user_name'] ?? 'Patient');
$patientNumber = trim((string)($patient['patient_number'] ?? '')) ?: 'PAT-' . str_pad((string)$patientId, 5, '0', STR_PAD_LEFT);
$nameParts = preg_split('/\s+/', $patientName, -1, PREG_SPLIT_NO_EMPTY) ?: [];
$patientInitials = '';
foreach (array_slice($nameParts, 0, 2) as $part) {
    $patientInitials .= strtoupper(substr($part, 0, 1));
}
$patientInitials = $patientInitials ?: 'PT';
if (empty($_SESSION['patient_prescriptions_csrf'])) {
    $_SESSION['patient_prescriptions_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['patient_prescriptions_csrf'];
$error = '';
$success = '';
$flash = $_SESSION['patient_prescriptions_flash'] ?? '';
unset($_SESSION['patient_prescriptions_flash']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';
    $rawPrescriptionId = is_string($_POST['prescription_id'] ?? null) ? $_POST['prescription_id'] : '';
    $requestedPrescriptionId = filter_var($rawPrescriptionId, FILTER_VALIDATE_INT);
    if (!is_string($submittedToken) || !hash_equals($csrfToken, $submittedToken)) {
        http_response_code(400);
        $error = 'Your form session expired. Reload the page and try again.';
    } elseif (!$requestedPrescriptionId || $requestedPrescriptionId < 1) {
        http_response_code(400);
        $error = 'Select a valid prescription before requesting a refill.';
    } else {
        $requestStmt = $pdo->prepare(
            "SELECT pr.id, pr.status, pr.prescriber_id,
                    COALESCE(NULLIF(u.full_name, ''), 'Care team') AS prescriber_name,
                    COALESCE(NULLIF(u.role, ''), '') AS prescriber_role
             FROM prescriptions pr
             LEFT JOIN staff s ON s.id = pr.prescriber_id
             LEFT JOIN users u ON u.id = s.user_id
             WHERE pr.id = ? AND pr.patient_id = ?
             LIMIT 1"
        );
        $requestStmt->execute([$requestedPrescriptionId, $patientId]);
        $requestedPrescription = $requestStmt->fetch();
        if (!$requestedPrescription || $requestedPrescription['status'] !== 'active') {
            http_response_code(404);
            $error = 'This active prescription could not be found.';
        } elseif (empty($requestedPrescription['prescriber_id']) || !in_array($requestedPrescription['prescriber_role'], ['doctor', 'nurse'], true)) {
            $error = 'A prescriber is not linked to this prescription. Please contact your care team through Messages.';
        } else {
            $medicationStmt = $pdo->prepare(
                "SELECT COALESCE(
                    NULLIF(GROUP_CONCAT(DISTINCT NULLIF(medication_name, '') ORDER BY medication_name SEPARATOR ', '), ''),
                    ''
                 ) FROM prescription_items WHERE prescription_id = ?"
            );
            $medicationStmt->execute([$requestedPrescriptionId]);
            $medicationName = (string)$medicationStmt->fetchColumn();
            if ($medicationName === '') {
                $medicationName = 'prescription #' . $requestedPrescriptionId;
            }
            $requestMessage = 'Refill request for ' . $medicationName . ' (prescription #' . $requestedPrescriptionId .
                '). Please review and advise. This is a request only; no medication has been issued.';
            $duplicateStmt = $pdo->prepare(
                'SELECT COUNT(*) FROM messages
                 WHERE sender_id = ? AND recipient_id = ? AND body = ?
                   AND created_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)'
            );
            $duplicateStmt->execute([$userId, (int)$requestedPrescription['prescriber_id'], $requestMessage]);
            if ((int)$duplicateStmt->fetchColumn() > 0) {
                $error = 'A matching refill request was already sent recently.';
            } else {
                $sendStmt = $pdo->prepare('INSERT INTO messages (sender_id, recipient_id, body) VALUES (?, ?, ?)');
                $sendStmt->execute([$userId, (int)$requestedPrescription['prescriber_id'], $requestMessage]);
                $_SESSION['patient_message_flash'] = 'Your refill request was sent to ' . $requestedPrescription['prescriber_name'] . ' for review.';
                header('Location: messages.php?chat=' . urlencode((string)$requestedPrescription['prescriber_name']));
                exit;
            }
        }
    }
}

$selectedStatus = is_string($_GET['status'] ?? null) ? strtolower($_GET['status']) : 'all';
$statuses = ['all' => 'All', 'active' => 'Active', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];
if (!isset($statuses[$selectedStatus])) {
    $selectedStatus = 'all';
}
$search = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
$prescriptionsStmt = $pdo->prepare(
    "SELECT pr.id, pr.medication, pr.dosage, pr.instructions, pr.notes, pr.prescribed_at, pr.status,
            COALESCE(NULLIF(GROUP_CONCAT(DISTINCT NULLIF(pi.medication_name, '') ORDER BY pi.medication_name SEPARATOR ', '), ''),
                     NULLIF(pr.medication, ''), 'Prescription') AS medication_names,
            GROUP_CONCAT(DISTINCT NULLIF(pi.dosage, '') ORDER BY pi.dosage SEPARATOR ', ') AS item_dosages,
            GROUP_CONCAT(DISTINCT NULLIF(pi.route, '') ORDER BY pi.route SEPARATOR ', ') AS routes,
            GROUP_CONCAT(DISTINCT NULLIF(pi.frequency, '') ORDER BY pi.frequency SEPARATOR ', ') AS frequencies,
            GROUP_CONCAT(DISTINCT CAST(pi.duration_days AS CHAR) ORDER BY pi.duration_days SEPARATOR ', ') AS durations,
            GROUP_CONCAT(DISTINCT NULLIF(pi.instructions, '') ORDER BY pi.instructions SEPARATOR ' · ') AS item_instructions,
            COALESCE(NULLIF(u.full_name, ''), 'Care team') AS prescriber_name,
            COALESCE(NULLIF(u.role, ''), '') AS prescriber_role
     FROM prescriptions pr
     LEFT JOIN prescription_items pi ON pi.prescription_id = pr.id
     LEFT JOIN staff s ON s.id = pr.prescriber_id
     LEFT JOIN users u ON u.id = s.user_id
     WHERE pr.patient_id = ?
     GROUP BY pr.id, pr.medication, pr.dosage, pr.instructions, pr.notes, pr.prescribed_at, pr.status, u.full_name, u.role
     ORDER BY pr.prescribed_at DESC, pr.id DESC
     LIMIT 300"
);
$prescriptionsStmt->execute([$patientId]);
$allPrescriptions = $prescriptionsStmt->fetchAll();
$counts = ['active' => 0, 'completed' => 0, 'cancelled' => 0];
foreach ($allPrescriptions as $prescription) {
    $status = strtolower((string)$prescription['status']);
    if (isset($counts[$status])) {
        $counts[$status]++;
    }
}
$prescriptions = array_values(array_filter($allPrescriptions, static function (array $prescription) use ($selectedStatus, $search): bool {
    if ($selectedStatus !== 'all' && strtolower((string)$prescription['status']) !== $selectedStatus) {
        return false;
    }
    return $search === '' || stripos(implode(' ', [
        $prescription['medication_names'], $prescription['item_dosages'] ?? '', $prescription['routes'] ?? '',
        $prescription['frequencies'] ?? '', $prescription['item_instructions'] ?? '',
        $prescription['prescriber_name'], $prescription['status']
    ]), $search) !== false;
}));
$filterUrl = static function (string $status) use ($search): string {
    return '?' . http_build_query(['status' => $status, 'q' => $search]);
};
$unreadStmt = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE recipient_id = ? AND read_at IS NULL');
$unreadStmt->execute([$userId]);
$unreadMessages = (int)$unreadStmt->fetchColumn();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#064a9b">
  <title>My Prescriptions | HMS Hospital</title>
  <link rel="stylesheet" href="dashboard-sidebar.css">
  <style>
    :root{font-family:Inter,"Segoe UI",Arial,sans-serif;color:#17243a;background:#f4f6fb;font-synthesis:none;text-rendering:optimizeLegibility;-webkit-font-smoothing:antialiased;--blue:#2874d6;--line:#e7ebf2;--surface:#fff;--shadow:0 4px 14px rgba(30,55,88,.07)}
    *{box-sizing:border-box}body{min-width:320px;min-height:100vh;margin:0}a{color:inherit;text-decoration:none}button,input{font:inherit}
    .app-shell{min-height:100vh;display:grid;grid-template-columns:202px minmax(0,1fr)}.main-content{min-width:0;padding:16px 18px 12px}.topbar{min-height:52px;display:flex;align-items:center;gap:12px;margin:0 2px 8px}.welcome-copy{min-width:0;flex:1}.welcome-copy h1{margin:0;color:#101b39;font-size:23px;font-weight:750;line-height:1.15}.welcome-copy p{margin:5px 0 0;color:#65738a;font-size:12px}.topbar-actions{display:flex;align-items:center;gap:9px;color:#49566b}.topbar-button{position:relative;width:32px;height:32px;display:grid;place-items:center;border:0;border-radius:7px;color:#34445c;background:transparent}.topbar-button svg{width:18px;height:18px}.notification-count{position:absolute;top:-1px;right:-2px;min-width:15px;height:15px;display:grid;place-items:center;padding:0 3px;border:1px solid #fff;border-radius:50%;color:#fff;background:#e34850;font-size:9px}.date-time{font-size:10px;white-space:nowrap}.menu-toggle{display:none}
    .page-intro{margin:0 2px 12px;color:#68758a;font-size:12px}.flash{margin-bottom:12px;padding:10px 12px;border:1px solid #c5e8d4;border-radius:8px;color:#176540;background:#e9f8ef;font-size:11px}.flash.error{border-color:#f0c5c5;color:#a33b43;background:#fff0f0}
    .toolbar{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:10px;margin-bottom:13px}.search-box{height:40px;display:flex;align-items:center;gap:9px;padding:0 12px;border:1px solid #dfe5ee;border-radius:22px;background:#fff}.search-box svg{width:17px;height:17px;color:#586980}.search-box input{width:100%;height:36px;border:0;outline:0;background:transparent;color:inherit;font-size:11px}.summary-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;margin-bottom:13px}.summary-card{min-height:96px;display:flex;align-items:center;gap:12px;padding:13px;border:1px solid #e6ebf2;border-radius:10px;background:#fff;box-shadow:var(--shadow)}.summary-icon{width:40px;height:40px;flex:0 0 40px;display:grid;place-items:center;border-radius:50%;color:#168367;background:#e5f6ef}.summary-icon svg{width:21px;height:21px}.summary-icon.blue{color:#2874d6;background:#e9f2ff}.summary-icon.amber{color:#b7791f;background:#fff4db}.summary-info h2{margin:0;color:#536178;font-size:10px;font-weight:600}.summary-value{margin-top:5px;color:#17243a;font-size:23px;font-weight:750}.filter-tabs{display:flex;gap:8px;margin:0 0 13px}.filter-tabs a{min-width:108px;padding:9px 14px;border:1px solid #dce3ed;border-radius:8px;color:#4f5c70;background:#fff;font-size:10px;font-weight:650;text-align:center}.filter-tabs a.active{border-color:#1262c6;color:#fff;background:#1262c6}
    .prescription-list{display:grid;gap:11px}.prescription-card{padding:14px;border:1px solid var(--line);border-radius:11px;background:#fff;box-shadow:var(--shadow)}.prescription-heading{display:flex;align-items:flex-start;gap:11px}.medicine-icon{width:39px;height:39px;flex:0 0 39px;display:grid;place-items:center;border-radius:50%;color:#168367;background:#e5f6ef}.medicine-icon svg{width:21px;height:21px}.medicine-title{min-width:0;flex:1}.medicine-title h2{margin:1px 0 4px;color:#1f2c42;font-size:14px}.medicine-title p{margin:0;color:#748196;font-size:9px}.status-pill{display:inline-flex;padding:5px 9px;border-radius:14px;color:#19815c;background:#e5f6ed;font-size:9px;font-weight:650;white-space:nowrap}.status-pill.completed{color:#286ab7;background:#e9f2ff}.status-pill.cancelled{color:#b24752;background:#fff0f0}
    .prescription-details{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:13px 0 0;padding-left:50px}.detail-item span{display:block;color:#69768b;font-size:9px}.detail-item strong{display:block;margin-top:4px;color:#293850;font-size:10px;font-weight:650;overflow-wrap:anywhere}.instructions{margin:13px 0 0;padding:10px;border-radius:8px;color:#506077;background:#f5f7fa;font-size:10px;line-height:1.45}.card-actions{display:flex;justify-content:flex-end;gap:8px;margin-top:12px}.button{min-height:34px;display:inline-flex;align-items:center;justify-content:center;padding:0 12px;border:1px solid #d3deec;border-radius:7px;color:#185cad;background:#fff;font-size:10px;font-weight:650;cursor:pointer}.button:hover{background:#f1f7ff}.button.primary{border-color:#1262c6;color:#fff;background:#1262c6}.button.primary:hover{background:#084fa7}.button:disabled{opacity:.5;cursor:not-allowed}
    .pharmacy-panel{display:flex;align-items:center;gap:12px;margin-top:12px;padding:14px;border:1px solid var(--line);border-radius:11px;background:#fff;box-shadow:var(--shadow)}.pharmacy-icon{width:37px;height:37px;flex:0 0 37px;display:grid;place-items:center;border-radius:9px;color:#66758a;background:#eef1f6}.pharmacy-icon svg{width:20px;height:20px}.pharmacy-copy{min-width:0;flex:1}.pharmacy-copy h2{margin:0 0 4px;color:#293850;font-size:12px}.pharmacy-copy p{margin:0;color:#748196;font-size:9px;line-height:1.5}.empty-state{padding:24px 12px;border:1px solid var(--line);border-radius:11px;color:#7a8798;background:#fff;font-size:11px;text-align:center}.footer{padding:14px 0 3px;color:#8994a4;font-size:9px;text-align:center}
    @media(max-width:850px){.summary-grid{grid-template-columns:repeat(3,minmax(0,1fr))}.prescription-details{padding-left:0}}
    @media(max-width:760px){.app-shell{display:block}.main-content{padding:12px 10px}.menu-toggle{display:grid;flex:0 0 auto}.topbar{gap:7px}.welcome-copy h1{font-size:18px}.welcome-copy p{font-size:10px}.topbar-actions{margin-left:auto;gap:3px}.date-time{display:none}}
    @media(max-width:520px){.main-content{padding:10px 8px}.welcome-copy h1{font-size:16px}.summary-grid{gap:6px}.summary-card{min-height:79px;padding:8px;gap:6px}.summary-icon{width:29px;height:29px;flex-basis:29px}.summary-icon svg{width:16px;height:16px}.summary-value{font-size:18px}.summary-info h2{font-size:9px}.toolbar{grid-template-columns:1fr}.filter-tabs{gap:5px}.filter-tabs a{min-width:0;flex:1;padding:8px 6px;font-size:9px}.prescription-card{padding:11px}.medicine-title h2{font-size:12px}.prescription-details{grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.card-actions{flex-wrap:wrap}.button{padding:0 9px;font-size:9px}}
    @media(prefers-reduced-motion:reduce){*,*::before,*::after{scroll-behavior:auto!important;transition-duration:.01ms!important}}
  </style>
</head>
<body>
  <div class="app-shell">
    <aside class="sidebar" id="sidebar" aria-label="Patient navigation">
      <a class="brand" href="patient dashboard.php" aria-label="HMS Hospital patient dashboard"><span class="brand-mark" aria-hidden="true"><svg viewBox="0 0 36 36" fill="none"><path d="M18 2 31 6v11c0 8.5-5.3 13.7-13 17C10.3 30.7 5 25.5 5 17V6L18 2Z" fill="currentColor"/><path d="M16 8h4v7h7v4h-7v7h-4v-7H9v-4h7V8Z" fill="#0752ab"/></svg></span><span><span class="brand-name">HMS</span><span class="brand-caption">Hospital Management System</span></span></a>
      <div class="profile"><div class="avatar" aria-hidden="true"><?= $h($patientInitials) ?></div><div class="profile-copy"><h2><?= $h($patientName) ?></h2><p><?= $h($patientNumber) ?></p><span class="online">Online</span></div></div>
      <nav aria-label="Patient modules"><ul class="nav-list">
        <li><a class="nav-link" href="patient dashboard.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7h-6v7H4a1 1 0 0 1-1-1V10Z" fill="currentColor"/></svg><span class="nav-label">Dashboard</span></a></li>
        <li><a class="nav-link active" href="patient-prescriptions.php" aria-current="page"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M8 4h8a4 4 0 0 1 0 8H8a4 4 0 0 1 0-8Zm0 8h8a4 4 0 0 1 0 8H8a4 4 0 0 1 0-8Z" stroke="currentColor" stroke-width="2"/><path d="m7 17 10-10" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">My Prescriptions</span></a></li>
        <li><a class="nav-link" href="patient-appointments.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">My Appointments</span></a></li>
        <li><a class="nav-link" href="patient-medical-records.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 3h10l4 4v14H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z" stroke="currentColor" stroke-width="2"/><path d="M14 3v5h5M8 13h8m-8 4h8" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Medical Records</span></a></li>
        <li><a class="nav-link" href="patient-billing.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="6" width="18" height="14" rx="2" stroke="currentColor" stroke-width="2"/><path d="M3 10h18m-9 4h4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Bills &amp; Payments</span></a></li>
        <li><a class="nav-link" href="patient-lab-results.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 3h6m-5 0v7l-6 10a1 1 0 0 0 1 1h14a1 1 0 0 0-1-1l-6-10V3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Lab Results</span></a></li>
        <li><a class="nav-link" href="messages.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 5h16v12H9l-5 4V5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 10h8m-8 4h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Messages</span><?php if ($unreadMessages > 0): ?><span class="nav-count"><?= number_format($unreadMessages) ?></span><?php endif; ?></a></li>
        <li><a class="nav-link" href="patient-profile-settings.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/><path d="m19 15 2 1-2 4-2-1-2 1v2h-5v-2l-2-1-2 1-2-4 2-1v-2l-2-1 2-4 2 1 2-1V6h5v2l2 1 2-1 2 4-2 1v2Z" stroke="currentColor" stroke-width="1.5"/></svg><span class="nav-label">Profile Settings</span></a></li>
      </ul></nav>
      <div class="sidebar-bottom"><a class="nav-link" href="logout.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5m5-4 4-4-4-4m4 4H9" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Logout</span></a></div>
    </aside>
    <button class="sidebar-backdrop" id="sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>
    <main class="main-content">
      <header class="topbar"><button class="topbar-button menu-toggle" id="menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false" aria-controls="sidebar"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button><div class="welcome-copy"><h1>MY PRESCRIPTIONS</h1><p>Welcome back, <?= $h($patientName) ?> 👋</p></div><div class="topbar-actions"><a class="topbar-button" href="messages.php" aria-label="<?= number_format($unreadMessages) ?> unread messages"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9m-8 12h4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg><?php if ($unreadMessages > 0): ?><span class="notification-count"><?= number_format($unreadMessages) ?></span><?php endif; ?></a><time class="date-time" datetime="<?= date('c') ?>"><?= date('d M Y | h:i A') ?></time></div></header>
      <p class="page-intro">Review medicines prescribed by your care team. A refill request is sent for clinician review; it does not authorize dispensing.</p>
      <?php if ($flash !== ''): ?><div class="flash" role="status"><?= $h($flash) ?></div><?php endif; ?>
      <?php if ($error !== ''): ?><div class="flash error" role="alert"><?= $h($error) ?></div><?php endif; ?>
      <form class="toolbar" method="get" role="search"><label class="search-box"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="11" cy="11" r="6" stroke="currentColor" stroke-width="2"/><path d="m16 16 4 4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><input type="search" name="q" value="<?= $h($search) ?>" placeholder="Search prescriptions or instructions..." aria-label="Search prescriptions"><input type="hidden" name="status" value="<?= $h($selectedStatus) ?>"></label></form>
      <section class="summary-grid" aria-label="Prescription summary">
        <article class="summary-card"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M8 4h8a4 4 0 0 1 0 8H8a4 4 0 0 1 0-8Zm0 8h8a4 4 0 0 1 0 8H8a4 4 0 0 1 0-8Z" stroke="currentColor" stroke-width="2"/><path d="m7 17 10-10" stroke="currentColor" stroke-width="2"/></svg></span><div class="summary-info"><h2>Active Prescriptions</h2><div class="summary-value"><?= number_format($counts['active']) ?></div></div></article>
        <article class="summary-card"><span class="summary-icon blue"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="m8 12 2.5 2.5L16 9" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="summary-info"><h2>Completed</h2><div class="summary-value"><?= number_format($counts['completed']) ?></div></div></article>
        <article class="summary-card"><span class="summary-icon amber"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 5l14 14M19 5 5 19" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-info"><h2>Cancelled</h2><div class="summary-value"><?= number_format($counts['cancelled']) ?></div></div></article>
      </section>
      <nav class="filter-tabs" aria-label="Filter prescriptions"><?php foreach ($statuses as $status => $label): ?><a class="<?= $selectedStatus === $status ? 'active' : '' ?>" href="<?= $h($filterUrl($status)) ?>" <?= $selectedStatus === $status ? 'aria-current="page"' : '' ?>><?= $h($label) ?></a><?php endforeach; ?></nav>
      <section class="prescription-list" aria-label="Prescriptions">
        <?php if (!$prescriptions): ?><div class="empty-state"><?= $search !== '' || $selectedStatus !== 'all' ? 'No prescriptions match this search or filter.' : 'No prescriptions are available yet.' ?></div>
        <?php else: foreach ($prescriptions as $prescription):
            $status = strtolower((string)$prescription['status']);
            $statusClass = in_array($status, ['active', 'completed', 'cancelled'], true) ? $status : '';
            $dosage = trim((string)($prescription['item_dosages'] ?: $prescription['dosage']));
            $duration = trim((string)($prescription['durations'] ?? ''));
            $instructions = trim(implode(' · ', array_filter([
                (string)($prescription['item_instructions'] ?? ''),
                (string)($prescription['instructions'] ?? ''),
                (string)($prescription['notes'] ?? '')
            ])));
        ?>
          <article class="prescription-card">
            <header class="prescription-heading"><span class="medicine-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M8 4h8a4 4 0 0 1 0 8H8a4 4 0 0 1 0-8Zm0 8h8a4 4 0 0 1 0 8H8a4 4 0 0 1 0-8Z" stroke="currentColor" stroke-width="2"/><path d="m7 17 10-10" stroke="currentColor" stroke-width="2"/></svg></span><div class="medicine-title"><h2><?= $h($prescription['medication_names']) ?></h2><p>Prescribed <?= $h(date('d M Y', strtotime($prescription['prescribed_at']))) ?></p></div><span class="status-pill <?= $h($statusClass) ?>"><?= $h(ucfirst($status)) ?></span></header>
            <div class="prescription-details">
              <div class="detail-item"><span>Dosage</span><strong><?= $h($dosage ?: 'Not recorded') ?></strong></div>
              <div class="detail-item"><span>Frequency</span><strong><?= $h($prescription['frequencies'] ?: 'Not recorded') ?></strong></div>
              <div class="detail-item"><span>Duration</span><strong><?= $duration !== '' ? $h($duration) . ' day(s)' : 'Not recorded' ?></strong></div>
              <div class="detail-item"><span>Prescriber</span><strong><?= $h($prescription['prescriber_name']) ?></strong></div>
            </div>
            <?php if ($prescription['routes']): ?><p class="instructions"><strong>Route:</strong> <?= $h($prescription['routes']) ?></p><?php endif; ?>
            <?php if ($instructions !== ''): ?><p class="instructions"><strong>Instructions:</strong> <?= $h($instructions) ?></p><?php endif; ?>
            <?php if ($status === 'active' && in_array($prescription['prescriber_role'], ['doctor', 'nurse'], true)): ?>
              <div class="card-actions"><form method="post" onsubmit="return confirm('Send a refill request to your prescriber for review? This will not issue medication.');"><input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>"><input type="hidden" name="prescription_id" value="<?= (int)$prescription['id'] ?>"><button class="button primary" type="submit">Request Refill Review</button></form></div>
            <?php endif; ?>
          </article>
        <?php endforeach; endif; ?>
      </section>
      <section class="pharmacy-panel" aria-label="Refill information"><span class="pharmacy-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><rect x="4" y="3" width="16" height="18" rx="2" stroke="currentColor" stroke-width="2"/><path d="M8 7h8m-8 4h8m-8 4h4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="pharmacy-copy"><h2>Refill information</h2><p>Refill due dates and pharmacy contact details are not stored in your account. Use “Request Refill Review” on an active prescription to message its prescriber; only your care team can approve a refill.</p></div><a class="button" href="messages.php">Messages</a></section>
      <footer class="footer">© <?= date('Y') ?> Hospital Management System. All rights reserved.</footer>
    </main>
  </div>
  <script>
    const sidebar = document.getElementById('sidebar');
    const backdrop = document.getElementById('sidebar-backdrop');
    const menu = document.getElementById('menu-toggle');
    function setMenuOpen(open) {
      sidebar.classList.toggle('open', open);
      backdrop.hidden = !open;
      menu.setAttribute('aria-expanded', String(open));
      menu.setAttribute('aria-label', open ? 'Close navigation' : 'Open navigation');
    }
    menu.addEventListener('click', () => setMenuOpen(!sidebar.classList.contains('open')));
    backdrop.addEventListener('click', () => setMenuOpen(false));
    document.addEventListener('keydown', event => { if (event.key === 'Escape') setMenuOpen(false); });
  </script>
</body>
</html>
