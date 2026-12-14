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
$selectedStatus = is_string($_GET['status'] ?? null) ? strtolower($_GET['status']) : 'all';
$statuses = ['all' => 'All', 'normal' => 'Normal', 'abnormal' => 'Abnormal', 'pending' => 'Pending'];
if (!isset($statuses[$selectedStatus])) {
    $selectedStatus = 'all';
}
$search = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
$testStmt = $pdo->prepare(
    'SELECT id, test_type, test_date, status, result, doctor_name
     FROM laboratory_tests
     WHERE patient_id = ?
     ORDER BY test_date DESC, id DESC
     LIMIT 500'
);
$testStmt->execute([$patientId]);
$tests = [];
foreach ($testStmt->fetchAll() as $test) {
    $resultText = trim((string)($test['result'] ?? ''));
    $rawStatus = strtolower(trim((string)$test['status']));
    if ($rawStatus === 'cancelled') {
        $classification = 'cancelled';
        $statusLabel = 'Cancelled';
    } elseif (in_array($rawStatus, ['pending', 'in progress'], true) || $resultText === '') {
        $classification = 'pending';
        $statusLabel = $rawStatus === 'in progress' ? 'In Progress' : 'Pending';
    } elseif (preg_match('/\babnormal\b/i', $resultText)) {
        $classification = 'abnormal';
        $statusLabel = 'Abnormal';
    } elseif (preg_match('/\bnormal\b/i', $resultText)) {
        $classification = 'normal';
        $statusLabel = 'Normal';
    } else {
        $classification = 'completed';
        $statusLabel = ucfirst($rawStatus ?: 'Completed');
    }
    $test['result_text'] = $resultText;
    $test['classification'] = $classification;
    $test['status_label'] = $statusLabel;
    $tests[] = $test;
}

$counts = ['normal' => 0, 'abnormal' => 0, 'pending' => 0];
foreach ($tests as $test) {
    if (isset($counts[$test['classification']])) {
        $counts[$test['classification']]++;
    }
}
$filteredTests = array_values(array_filter($tests, static function (array $test) use ($selectedStatus, $search): bool {
    if ($selectedStatus !== 'all' && $test['classification'] !== $selectedStatus) {
        return false;
    }
    return $search === '' || stripos(implode(' ', [
        $test['test_type'], $test['result_text'], $test['doctor_name'], $test['status_label'], $test['test_date']
    ]), $search) !== false;
}));
$selectedId = filter_var($_GET['test'] ?? null, FILTER_VALIDATE_INT);
$selectedTest = null;
foreach ($filteredTests as $test) {
    if ($selectedId && (int)$test['id'] === $selectedId) {
        $selectedTest = $test;
        break;
    }
}
if ($selectedTest === null && $filteredTests) {
    $selectedTest = $filteredTests[0];
}

$export = is_string($_GET['export'] ?? null) ? $_GET['export'] : '';
if ($export === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="my-lab-results.csv"');
    $output = fopen('php://output', 'wb');
    if ($output === false) {
        throw new RuntimeException('Unable to create the lab results export.');
    }
    fputcsv($output, ['Test date', 'Test', 'Status', 'Result', 'Clinician']);
    foreach ($tests as $test) {
        $values = [
            $test['test_date'] ? date('d M Y', strtotime($test['test_date'])) : '',
            $test['test_type'],
            $test['status_label'],
            $test['result_text'],
            $test['doctor_name'] ?? ''
        ];
        foreach ($values as &$value) {
            $value = (string)$value;
            if (preg_match('/^[\s]*[=+\-@]/', $value)) {
                $value = "'" . $value;
            }
        }
        unset($value);
        fputcsv($output, $values);
    }
    fclose($output);
    exit;
}

$unreadStmt = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE recipient_id = ? AND read_at IS NULL');
$unreadStmt->execute([$userId]);
$unreadMessages = (int)$unreadStmt->fetchColumn();
$filterUrl = static function (string $status) use ($search): string {
    return '?' . http_build_query(['status' => $status, 'q' => $search]);
};
$exportUrl = '?export=csv';
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#064a9b">
  <title>Lab Results | HMS Hospital</title>
  <link rel="stylesheet" href="dashboard-sidebar.css">
  <style>
    :root{font-family:Inter,"Segoe UI",Arial,sans-serif;color:#17243a;background:#f4f6fb;font-synthesis:none;text-rendering:optimizeLegibility;-webkit-font-smoothing:antialiased;--blue:#2874d6;--line:#e7ebf2;--surface:#fff;--shadow:0 4px 14px rgba(30,55,88,.07)}
    *{box-sizing:border-box}body{min-width:320px;min-height:100vh;margin:0}a{color:inherit;text-decoration:none}button,input{font:inherit}
    .app-shell{min-height:100vh;display:grid;grid-template-columns:202px minmax(0,1fr)}.main-content{min-width:0;padding:16px 18px 12px}.topbar{min-height:52px;display:flex;align-items:center;gap:12px;margin:0 2px 8px}.welcome-copy{min-width:0;flex:1}.welcome-copy h1{margin:0;color:#101b39;font-size:23px;font-weight:750;line-height:1.15}.welcome-copy p{margin:5px 0 0;color:#65738a;font-size:12px}.topbar-actions{display:flex;align-items:center;gap:9px;color:#49566b}.topbar-button{position:relative;width:32px;height:32px;display:grid;place-items:center;border:0;border-radius:7px;color:#34445c;background:transparent}.topbar-button svg{width:18px;height:18px}.notification-count{position:absolute;top:-1px;right:-2px;min-width:15px;height:15px;display:grid;place-items:center;padding:0 3px;border:1px solid #fff;border-radius:50%;color:#fff;background:#e34850;font-size:9px}.date-time{font-size:10px;white-space:nowrap}.menu-toggle{display:none}
    .page-intro{margin:0 2px 12px;color:#68758a;font-size:12px}.toolbar{display:flex;align-items:center;gap:10px;margin-bottom:12px}.search-box{height:40px;flex:1;display:flex;align-items:center;gap:9px;padding:0 12px;border:1px solid #dfe5ee;border-radius:22px;background:#fff}.search-box svg{width:17px;height:17px;color:#586980}.search-box input{width:100%;height:36px;border:0;outline:0;background:transparent;color:inherit;font-size:11px}.primary-button{min-height:40px;display:inline-flex;align-items:center;justify-content:center;gap:7px;padding:0 14px;border:0;border-radius:8px;color:#fff;background:#1262c6;font-size:11px;font-weight:700}.primary-button svg{width:16px;height:16px}
    .summary-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin-bottom:13px}.summary-card{min-height:96px;display:flex;align-items:center;gap:12px;padding:13px;border:1px solid #e6ebf2;border-radius:10px;background:#fff;box-shadow:var(--shadow)}.summary-icon{width:40px;height:40px;flex:0 0 40px;display:grid;place-items:center;border-radius:50%;color:#2784b4;background:#e7f4fb}.summary-icon svg{width:21px;height:21px}.summary-icon.green{color:#168367;background:#e5f6ef}.summary-icon.amber{color:#b7791f;background:#fff4db}.summary-info h2{margin:0;color:#536178;font-size:10px;font-weight:600}.summary-value{margin-top:5px;color:#17243a;font-size:23px;font-weight:750}.summary-value.green{color:#19815c}.summary-value.amber{color:#a75b17}
    .filter-tabs{display:flex;justify-content:center;gap:7px;margin:0 0 12px}.filter-tabs a{min-width:70px;padding:8px 13px;border:1px solid #e4e9f0;border-radius:8px;color:#4f5c70;background:#edf0f5;font-size:10px;font-weight:650;text-align:center}.filter-tabs a.active{border-color:#1262c6;color:#fff;background:#1262c6}
    .content-grid{display:grid;grid-template-columns:minmax(0,1.3fr) minmax(260px,.85fr);align-items:start;gap:12px}.panel{min-width:0;border:1px solid var(--line);border-radius:11px;background:var(--surface);box-shadow:var(--shadow)}.panel-header{min-height:49px;display:flex;align-items:center;justify-content:space-between;gap:10px;padding:10px 13px;border-bottom:1px solid #edf0f5}.panel-header h2{margin:0;color:#1f2c42;font-size:13px}.panel-meta{color:#7a8798;font-size:9px}.table-wrap{overflow:auto}table{width:100%;border-collapse:collapse;text-align:left}th{padding:10px 8px;color:#58667a;background:#f7f9fc;font-size:9px;font-weight:700;text-transform:uppercase;white-space:nowrap}td{padding:11px 8px;border-top:1px solid #edf0f4;color:#344158;font-size:10px;vertical-align:middle}tbody tr:hover{background:#fafcff}.test-date{min-width:73px;white-space:nowrap}.test-name{min-width:120px;color:#26364e;font-size:10px;font-weight:700}.test-name small{display:block;margin-top:3px;color:#78869b;font-size:9px;font-weight:400}.status-pill{display:inline-flex;padding:4px 8px;border-radius:14px;color:#2669b5;background:#e9f2ff;font-size:9px;font-weight:650;white-space:nowrap}.status-pill.normal{color:#19815c;background:#e5f6ed}.status-pill.abnormal{color:#b24752;background:#fde9e8}.status-pill.pending{color:#a36a13;background:#fff1cf}.view-link{display:inline-flex;padding:6px 8px;border:1px solid #d7e2ef;border-radius:6px;color:#185cad;background:#f7fbff;font-size:9px;font-weight:650;white-space:nowrap}.empty-state{padding:21px 10px;color:#7a8798;font-size:10px;text-align:center}
    .detail-panel{padding:14px}.detail-heading{margin:0 0 8px;color:#1f2c42;font-size:13px}.detail-title{margin:12px 0 4px;color:#26364e;font-size:12px;font-weight:700}.detail-meta{margin:0 0 12px;color:#778398;font-size:9px}.result-box{min-height:65px;padding:11px;border-radius:9px;color:#344158;background:#f4f7fb;font-size:11px;line-height:1.55;white-space:pre-wrap;overflow-wrap:anywhere}.detail-note{margin:12px 0 0;color:#8590a0;font-size:9px;line-height:1.5}.footer{padding:14px 0 3px;color:#8994a4;font-size:9px;text-align:center}
    @media(max-width:900px){.summary-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.content-grid{grid-template-columns:minmax(0,1fr) 270px}}
    @media(max-width:760px){.app-shell{display:block}.main-content{padding:12px 10px}.menu-toggle{display:grid;flex:0 0 auto}.topbar{gap:7px}.welcome-copy h1{font-size:18px}.welcome-copy p{font-size:10px}.topbar-actions{margin-left:auto;gap:3px}.date-time{display:none}.content-grid{grid-template-columns:1fr}}
    @media(max-width:500px){.main-content{padding:10px 8px}.welcome-copy h1{font-size:16px}.summary-grid{gap:7px}.summary-card{min-height:80px;padding:9px;gap:7px}.summary-icon{width:32px;height:32px;flex-basis:32px}.summary-icon svg{width:17px;height:17px}.summary-value{font-size:19px}.toolbar{align-items:stretch}.primary-button{padding:0 9px;font-size:9px}.filter-tabs{gap:5px}.filter-tabs a{min-width:0;flex:1;padding:8px 6px;font-size:9px}}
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
        <li><a class="nav-link" href="patient-prescriptions.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M8 4h8a4 4 0 0 1 0 8H8a4 4 0 0 1 0-8Zm0 8h8a4 4 0 0 1 0 8H8a4 4 0 0 1 0-8Z" stroke="currentColor" stroke-width="2"/><path d="m7 17 10-10" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">My Prescriptions</span></a></li>
        <li><a class="nav-link" href="patient-appointments.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">My Appointments</span></a></li>
        <li><a class="nav-link" href="patient-medical-records.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 3h10l4 4v14H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z" stroke="currentColor" stroke-width="2"/><path d="M14 3v5h5M8 13h8m-8 4h8" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Medical Records</span></a></li>
        <li><a class="nav-link" href="patient-billing.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="6" width="18" height="14" rx="2" stroke="currentColor" stroke-width="2"/><path d="M3 10h18m-9 4h4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Bills &amp; Payments</span></a></li>
        <li><a class="nav-link active" href="patient-lab-results.php" aria-current="page"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 3h6m-5 0v7l-6 10a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1l-6-10V3" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="nav-label">Lab Results</span></a></li>
        <li><a class="nav-link" href="messages.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 5h16v12H9l-5 4V5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 10h8m-8 4h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Messages</span><?php if ($unreadMessages > 0): ?><span class="nav-count"><?= number_format($unreadMessages) ?></span><?php endif; ?></a></li>
        <li><a class="nav-link" href="patient-profile-settings.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/><path d="m19 15 2 1-2 4-2-1-2 1v2h-5v-2l-2-1-2 1-2-4 2-1v-2l-2-1 2-4 2 1 2-1V6h5v2l2 1 2-1 2 4-2 1v2Z" stroke="currentColor" stroke-width="1.5"/></svg><span class="nav-label">Profile Settings</span></a></li>
      </ul></nav>
      <div class="sidebar-bottom"><a class="nav-link" href="logout.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5m5-4 4-4-4-4m4 4H9" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Logout</span></a></div>
    </aside>
    <button class="sidebar-backdrop" id="sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>
    <main class="main-content">
      <header class="topbar"><button class="topbar-button menu-toggle" id="menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false" aria-controls="sidebar"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button><div class="welcome-copy"><h1>LAB RESULTS</h1><p>Welcome back, <?= $h($patientName) ?> 👋</p></div><div class="topbar-actions"><a class="topbar-button" href="messages.php" aria-label="<?= number_format($unreadMessages) ?> unread messages"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9m-8 12h4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg><?php if ($unreadMessages > 0): ?><span class="notification-count"><?= number_format($unreadMessages) ?></span><?php endif; ?></a><time class="date-time" datetime="<?= date('c') ?>"><?= date('d M Y | h:i A') ?></time></div></header>
      <p class="page-intro">Review available laboratory results recorded for your patient account.</p>
      <form class="toolbar" method="get" role="search"><label class="search-box"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="11" cy="11" r="6" stroke="currentColor" stroke-width="2"/><path d="m16 16 4 4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><input type="search" name="q" value="<?= $h($search) ?>" placeholder="Search tests, results, or dates..." aria-label="Search lab results"><input type="hidden" name="status" value="<?= $h($selectedStatus) ?>"></label><a class="primary-button" href="<?= $h($exportUrl) ?>"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M4 17v4h16v-4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>Download CSV</a></form>
      <section class="summary-grid" aria-label="Lab test summary">
        <article class="summary-card"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="4" width="18" height="17" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 2v4m10-4v4M3 9h18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-info"><h2>Total Tests</h2><div class="summary-value"><?= number_format(count($tests)) ?></div></div></article>
        <article class="summary-card"><span class="summary-icon green"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M8 4h8a4 4 0 0 1 0 8H8a4 4 0 0 1 0-8Zm0 8h8a4 4 0 0 1 0 8H8a4 4 0 0 1 0-8Z" stroke="currentColor" stroke-width="2"/><path d="m7 17 10-10" stroke="currentColor" stroke-width="2"/></svg></span><div class="summary-info"><h2>Explicitly Normal</h2><div class="summary-value green"><?= number_format($counts['normal']) ?></div></div></article>
        <article class="summary-card"><span class="summary-icon amber"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3 2.8 19h18.4L12 3Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M12 9v4m0 3h.01" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-info"><h2>Explicitly Abnormal</h2><div class="summary-value amber"><?= number_format($counts['abnormal']) ?></div></div></article>
        <article class="summary-card"><span class="summary-icon amber"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="M12 7v5l3 2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-info"><h2>Pending</h2><div class="summary-value amber"><?= number_format($counts['pending']) ?></div></div></article>
      </section>
      <nav class="filter-tabs" aria-label="Filter lab results"><?php foreach ($statuses as $status => $label): ?><a class="<?= $selectedStatus === $status ? 'active' : '' ?>" href="<?= $h($filterUrl($status)) ?>" <?= $selectedStatus === $status ? 'aria-current="page"' : '' ?>><?= $h($label) ?></a><?php endforeach; ?></nav>
      <div class="content-grid">
        <section class="panel" aria-labelledby="results-heading"><header class="panel-header"><h2 id="results-heading">Lab Results</h2><span class="panel-meta"><?= number_format(count($filteredTests)) ?> test<?= count($filteredTests) === 1 ? '' : 's' ?></span></header>
          <div class="table-wrap"><table><thead><tr><th>Date</th><th>Test</th><th>Status</th><th>Action</th></tr></thead><tbody>
            <?php if (!$filteredTests): ?><tr><td class="empty-state" colspan="4"><?= $search !== '' || $selectedStatus !== 'all' ? 'No lab results match this search or filter.' : 'No lab results are available yet.' ?></td></tr>
            <?php else: foreach ($filteredTests as $test): $statusClass = $test['classification']; $detailUrl = '?' . http_build_query(['q' => $search, 'status' => $selectedStatus, 'test' => (int)$test['id']]); ?>
              <tr><td class="test-date"><?= $test['test_date'] ? $h(date('d M Y', strtotime($test['test_date']))) : '—' ?></td><td class="test-name"><?= $h($test['test_type']) ?><small><?= $h($test['doctor_name'] ?: 'Clinician not recorded') ?></small></td><td><span class="status-pill <?= $h($statusClass) ?>"><?= $h($test['status_label']) ?></span></td><td><a class="view-link" href="<?= $h($detailUrl) ?>">View Details</a></td></tr>
            <?php endforeach; endif; ?>
          </tbody></table></div>
        </section>
        <aside class="panel detail-panel" aria-labelledby="detail-heading"><h2 class="detail-heading" id="detail-heading">Result Detail</h2>
          <?php if ($selectedTest): ?>
            <h3 class="detail-title"><?= $h($selectedTest['test_type']) ?></h3>
            <p class="detail-meta"><?= $selectedTest['test_date'] ? $h(date('d M Y', strtotime($selectedTest['test_date']))) : 'Date not recorded' ?> · <?= $h($selectedTest['status_label']) ?><?php if (!empty($selectedTest['doctor_name'])): ?> · <?= $h($selectedTest['doctor_name']) ?><?php endif; ?></p>
            <div class="result-box"><?= $h($selectedTest['result_text'] ?: 'No result has been recorded for this test yet.') ?></div>
            <p class="detail-note">This page displays the result text recorded by your care team. Structured measurements and reference ranges are shown only when they are available in your record.</p>
          <?php else: ?><div class="empty-state">Select a test to view its recorded result.</div><?php endif; ?>
        </aside>
      </div>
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
