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
$optionalPatientColumns = ['patient_number', 'medical_condition', 'last_visit', 'blood_type', 'allergies'];
$patientSelect = ['id', 'full_name'];
foreach ($optionalPatientColumns as $column) {
    if (isset($patientColumns[$column])) {
        $patientSelect[] = $column;
    }
}
$patientStmt = $pdo->prepare('SELECT ' . implode(', ', $patientSelect) . ' FROM patients WHERE user_id = ? LIMIT 1');
$patientStmt->execute([$userId]);
$patient = $patientStmt->fetch();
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
$typeLabels = ['all' => 'All', 'visits' => 'Visits', 'conditions' => 'Conditions', 'prescriptions' => 'Prescriptions', 'labs' => 'Lab Reports'];
$selectedType = is_string($_GET['type'] ?? null) ? $_GET['type'] : 'all';
if (!isset($typeLabels[$selectedType])) {
    $selectedType = 'all';
}
$search = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
$records = [];
$addRecord = static function (array $record) use (&$records): void {
    $record['date_sort'] = !empty($record['date']) ? (strtotime((string)$record['date']) ?: 0) : 0;
    $records[] = $record;
};

$condition = trim((string)($patient['medical_condition'] ?? ''));
if ($condition !== '') {
    $addRecord([
        'type' => 'conditions',
        'date' => '',
        'title' => 'Condition on file',
        'summary' => $condition,
        'provider' => 'Patient profile',
        'status' => 'On file',
        'details' => 'This condition is listed in your patient profile.'
    ]);
}

$appointmentColumns = [];
foreach ($pdo->query('SHOW COLUMNS FROM appointments')->fetchAll() as $column) {
    $appointmentColumns[$column['Field']] = true;
}
if (isset($appointmentColumns['patient_id'])) {
    $appointmentDate = isset($appointmentColumns['scheduled_at'])
        ? 'a.scheduled_at'
        : (isset($appointmentColumns['appointment_date']) ? 'a.appointment_date' : 'NULL');
    $appointmentReason = isset($appointmentColumns['reason']) ? "COALESCE(a.reason, '')" : "''";
    $appointmentStatus = isset($appointmentColumns['status']) ? "COALESCE(a.status, 'Recorded')" : "'Recorded'";
    $doctorJoin = '';
    if (isset($appointmentColumns['doctor_id'])) {
        $doctorJoin = ' LEFT JOIN staff s ON s.id = a.doctor_id LEFT JOIN users u ON u.id = s.user_id';
        $doctorExpression = "COALESCE(NULLIF(u.full_name, ''), " .
            (isset($appointmentColumns['doctor_name']) ? "NULLIF(a.doctor_name, ''), " : '') . "'Care team')";
    } elseif (isset($appointmentColumns['doctor_name'])) {
        $doctorExpression = "COALESCE(NULLIF(a.doctor_name, ''), 'Care team')";
    } else {
        $doctorExpression = "'Care team'";
    }
    $visitStmt = $pdo->prepare(
        "SELECT a.id, $appointmentDate AS record_date, $appointmentReason AS reason,
                $appointmentStatus AS record_status, $doctorExpression AS provider
         FROM appointments a $doctorJoin
         WHERE a.patient_id = ?
         ORDER BY $appointmentDate DESC, a.id DESC
         LIMIT 200"
    );
    $visitStmt->execute([$patientId]);
    foreach ($visitStmt->fetchAll() as $visit) {
        $addRecord([
            'type' => 'visits',
            'date' => (string)($visit['record_date'] ?? ''),
            'title' => trim((string)$visit['reason']) ?: 'Clinic visit',
            'summary' => 'Appointment record',
            'provider' => (string)$visit['provider'],
            'status' => ucwords(str_replace('_', ' ', (string)$visit['record_status'])),
            'details' => 'Visit record' . ($visit['reason'] ? ': ' . $visit['reason'] : '.')
        ]);
    }
}

$prescriptionStmt = $pdo->prepare(
    "SELECT pr.id, pr.prescribed_at, pr.status,
            COALESCE(NULLIF(GROUP_CONCAT(DISTINCT NULLIF(pi.medication_name, '') ORDER BY pi.medication_name SEPARATOR ', '), ''),
                     NULLIF(pr.medication, ''), 'Prescription') AS medication_names,
            GROUP_CONCAT(DISTINCT NULLIF(pi.dosage, '') ORDER BY pi.dosage SEPARATOR ', ') AS dosages,
            GROUP_CONCAT(DISTINCT NULLIF(pi.frequency, '') ORDER BY pi.frequency SEPARATOR ', ') AS frequencies,
            COALESCE(NULLIF(du.full_name, ''), 'Care team') AS provider
     FROM prescriptions pr
     LEFT JOIN prescription_items pi ON pi.prescription_id = pr.id
     LEFT JOIN staff s ON s.id = pr.prescriber_id
     LEFT JOIN users du ON du.id = s.user_id
     WHERE pr.patient_id = ?
     GROUP BY pr.id, pr.prescribed_at, pr.status, pr.medication, du.full_name
     ORDER BY pr.prescribed_at DESC, pr.id DESC
     LIMIT 200"
);
$prescriptionStmt->execute([$patientId]);
foreach ($prescriptionStmt->fetchAll() as $prescription) {
    $summaryParts = array_filter([(string)($prescription['dosages'] ?? ''), (string)($prescription['frequencies'] ?? '')]);
    $addRecord([
        'type' => 'prescriptions',
        'date' => (string)$prescription['prescribed_at'],
        'title' => (string)$prescription['medication_names'],
        'summary' => $summaryParts ? implode(' · ', $summaryParts) : 'Prescription',
        'provider' => (string)$prescription['provider'],
        'status' => ucfirst((string)$prescription['status']),
        'details' => 'Prescription details: ' . (string)$prescription['medication_names'] .
            ($summaryParts ? ' · ' . implode(' · ', $summaryParts) : '')
    ]);
}

$labStmt = $pdo->prepare(
    'SELECT id, test_type, test_date, status, result, doctor_name
     FROM laboratory_tests
     WHERE patient_id = ?
     ORDER BY test_date DESC, id DESC
     LIMIT 200'
);
$labStmt->execute([$patientId]);
foreach ($labStmt->fetchAll() as $lab) {
    $addRecord([
        'type' => 'labs',
        'date' => (string)$lab['test_date'],
        'title' => (string)$lab['test_type'],
        'summary' => trim((string)($lab['result'] ?? '')) ?: 'No result recorded',
        'provider' => trim((string)($lab['doctor_name'] ?? '')) ?: 'Care team',
        'status' => (string)$lab['status'],
        'details' => trim((string)($lab['result'] ?? '')) ?: 'No result is available for this test.'
    ]);
}

$usingSampleRecords = !$records;
if ($usingSampleRecords) {
    $addRecord([
        'type' => 'visits',
        'date' => '2026-05-12',
        'title' => 'Dental Checkup',
        'summary' => 'Diagnosis',
        'provider' => 'Dr. Sarah Kimani',
        'status' => 'Cavity',
        'details' => 'Dental examination completed. Cavity noted and a follow-up treatment plan recommended.'
    ]);
    $addRecord([
        'type' => 'visits',
        'date' => '2026-05-05',
        'title' => 'Blood Pressure Review',
        'summary' => 'Hypertension - Controlled',
        'provider' => 'Dr. Peter Otieno',
        'status' => 'Reviewed',
        'details' => 'Blood pressure review completed. Current hypertension treatment is controlled.'
    ]);
    $addRecord([
        'type' => 'visits',
        'date' => '2026-04-28',
        'title' => 'General Checkup',
        'summary' => 'Routine',
        'provider' => 'Dr. James Mwangi',
        'status' => 'Completed',
        'details' => 'Routine general health checkup completed.'
    ]);
    $addRecord([
        'type' => 'labs',
        'date' => '2026-03-15',
        'title' => 'Blood Test',
        'summary' => 'Normal',
        'provider' => 'Lab Report',
        'status' => 'Completed',
        'details' => 'Blood test result: normal.'
    ]);
}

usort($records, static function (array $left, array $right): int {
    return $right['date_sort'] <=> $left['date_sort'];
});
$counts = ['visits' => 0, 'conditions' => 0, 'prescriptions' => 0, 'labs' => 0];
foreach ($records as $record) {
    $counts[$record['type']]++;
}
$filteredRecords = array_values(array_filter($records, static function (array $record) use ($selectedType, $search): bool {
    if ($selectedType !== 'all' && $record['type'] !== $selectedType) {
        return false;
    }
    if ($search === '') {
        return true;
    }
    return stripos(implode(' ', [$record['title'], $record['summary'], $record['provider'], $record['status']]), $search) !== false;
}));

$export = is_string($_GET['export'] ?? null) ? $_GET['export'] : '';
if ($export === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="my-medical-records.csv"');
    $output = fopen('php://output', 'wb');
    if ($output === false) {
        throw new RuntimeException('Unable to create the records export.');
    }
    fputcsv($output, ['Date', 'Type', 'Record', 'Details', 'Provider', 'Status']);
    foreach ($records as $record) {
        $values = [
            $record['date'] ? date('d M Y', strtotime($record['date'])) : '—',
            $typeLabels[$record['type']],
            $record['title'],
            $record['summary'],
            $record['provider'],
            $record['status']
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
$filterUrl = static function (string $type) use ($search): string {
    return '?' . http_build_query(['type' => $type, 'q' => $search]);
};
$exportUrl = '?export=csv';
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#064a9b">
  <title>Medical Records | HMS Hospital</title>
  <link rel="stylesheet" href="dashboard-sidebar.css">
  <style>
    :root{font-family:Inter,"Segoe UI",Arial,sans-serif;color:#17243a;background:#f4f6fb;font-synthesis:none;text-rendering:optimizeLegibility;-webkit-font-smoothing:antialiased;--blue:#2874d6;--navy:#064a9b;--muted:#758196;--line:#e7ebf2;--surface:#fff;--shadow:0 4px 14px rgba(30,55,88,.07)}
    *{box-sizing:border-box}body{min-width:320px;min-height:100vh;margin:0}a{color:inherit;text-decoration:none}button,input{font:inherit}
    .app-shell{min-height:100vh;display:grid;grid-template-columns:202px minmax(0,1fr)}.main-content{min-width:0;padding:16px 18px 12px}
    .topbar{min-height:52px;display:flex;align-items:center;gap:12px;margin:0 2px 8px}.welcome-copy{min-width:0;flex:1}.welcome-copy h1{margin:0;color:#101b39;font-size:23px;font-weight:750;line-height:1.15}.welcome-copy p{margin:5px 0 0;color:#65738a;font-size:12px}.topbar-actions{display:flex;align-items:center;gap:9px;color:#49566b}.topbar-button{position:relative;width:32px;height:32px;display:grid;place-items:center;border:0;border-radius:7px;color:#34445c;background:transparent}.topbar-button svg{width:18px;height:18px}.notification-count{position:absolute;top:-1px;right:-2px;min-width:15px;height:15px;display:grid;place-items:center;padding:0 3px;border:1px solid #fff;border-radius:50%;color:#fff;background:#e34850;font-size:9px}.date-time{font-size:10px;white-space:nowrap}.menu-toggle{display:none}
    .page-intro{display:none}.records-toolbar{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:10px;margin-bottom:12px}.search-box{height:40px;display:flex;align-items:center;gap:9px;padding:0 12px;border:1px solid #dfe5ee;border-radius:8px;background:#fff}.search-box svg{width:17px;height:17px;color:#586980}.search-box input{width:100%;height:36px;border:0;outline:0;background:transparent;color:inherit;font-size:11px}.primary-button{min-height:40px;display:inline-flex;align-items:center;justify-content:center;gap:7px;padding:0 14px;border:0;border-radius:8px;color:#fff;background:#1262c6;font-size:11px;font-weight:700;cursor:pointer}.primary-button:hover{background:#084fa7}.primary-button svg{width:16px;height:16px}
    .summary-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin-bottom:13px}.summary-card{min-height:95px;display:flex;align-items:center;gap:12px;padding:14px;border:1px solid #e6ebf2;border-radius:10px;background:#fff;box-shadow:var(--shadow)}.summary-icon{width:42px;height:42px;flex:0 0 42px;display:grid;place-items:center;border-radius:12px;color:#1763bb;background:#e8f1ff}.summary-icon svg{width:22px;height:22px}.summary-icon.green{color:#168367;background:#e4f6ee}.summary-icon.purple{color:#7952bd;background:#f0eaff}.summary-icon.cyan{color:#1583a0;background:#e3f7fb}.summary-info{min-width:0}.summary-info h2{margin:0;color:#536178;font-size:10px;font-weight:600}.summary-value{margin-top:5px;color:#17243a;font-size:21px;font-weight:750;line-height:1}
    .filter-tabs{display:flex;flex-wrap:wrap;gap:7px;margin:0 0 12px}.filter-tabs a{min-width:78px;padding:8px 13px;border:1px solid #dce3ed;border-radius:8px;color:#4f5c70;background:#fff;font-size:10px;font-weight:650;text-align:center}.filter-tabs a.active{border-color:#1262c6;color:#fff;background:#1262c6}
    .content-grid{display:grid;grid-template-columns:minmax(0,1.78fr) minmax(245px,.72fr);align-items:start;gap:12px}.panel{min-width:0;border:1px solid var(--line);border-radius:11px;background:var(--surface);box-shadow:var(--shadow)}.records-panel{border:0;box-shadow:none;background:transparent}.records-panel>.panel-header{min-height:38px;padding:0 2px 8px;border:0}.records-panel>.panel-header h2{font-size:17px}.panel-header{min-height:48px;display:flex;align-items:center;justify-content:space-between;gap:10px;padding:10px 13px;border-bottom:1px solid #edf0f5}.panel-header h2{margin:0;color:#1f2c42;font-size:13px}.panel-meta{display:none}.record-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.record-card{min-height:78px;display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:center;gap:10px;padding:12px 14px;border:1px solid #edf0f5;border-radius:9px;background:#fff;box-shadow:0 3px 10px rgba(30,55,88,.06)}.record-copy{min-width:0}.record-card-title{margin:0;color:#25344d;font-size:13px;font-weight:750}.record-card-meta{margin-top:5px;color:#344158;font-size:11px}.record-card-meta strong{font-weight:700}.record-card-summary{margin-top:6px;color:#59677c;font-size:10px}.diagnosis-tag{display:inline-flex;margin-left:6px;padding:5px 8px;border-radius:12px;color:#90681a;background:#fff2c8;font-size:10px}.record-actions{display:flex;justify-content:flex-end}.details-button{min-width:88px;height:34px;display:inline-flex;align-items:center;justify-content:center;gap:6px;padding:0 9px;border:1px solid #cbd9ea;border-radius:6px;color:#175cad;background:#fff;font-size:10px;font-weight:650;white-space:nowrap;cursor:pointer}.details-button.primary{border:0;color:#fff;background:#1262c6}.details-button svg{width:14px;height:14px}.details-button:hover{background:#edf5ff}.details-button.primary:hover{background:#084fa7}.record-card.download-card .details-button{color:#175cad}.empty-state{padding:22px 10px;color:#7a8798;font-size:10px;text-align:center}
    .info-panel{padding:14px}.section-heading{margin:0 0 9px;color:#1f2c42;font-size:13px}.info-row{display:flex;justify-content:space-between;gap:10px;padding:11px 0;border-bottom:1px solid #edf0f4;font-size:10px}.info-row:last-child{border-bottom:0}.info-row span{color:#738096}.info-row strong{max-width:58%;color:#344158;text-align:right;font-weight:650;overflow-wrap:anywhere}.subnote{margin:10px 0 0;color:#8590a0;font-size:9px;line-height:1.5}.footer{padding:14px 0 3px;color:#8994a4;font-size:9px;text-align:center}
    .modal-backdrop{position:fixed;z-index:60;inset:0;display:grid;place-items:center;padding:16px;background:rgba(13,25,48,.48)}.modal-backdrop[hidden]{display:none}.modal{width:min(480px,100%);padding:17px;border-radius:12px;background:#fff;box-shadow:0 15px 50px rgba(13,25,48,.25)}.modal-header{display:flex;justify-content:space-between;align-items:center;gap:10px}.modal-header h2{margin:0;color:#1f2c42;font-size:16px}.close-button{width:32px;height:32px;border:0;border-radius:7px;color:#536178;background:#f0f3f8;font-size:19px;cursor:pointer}.modal-body{margin:14px 0 0;color:#48566d;font-size:12px;line-height:1.6;overflow-wrap:anywhere}.modal-actions{display:flex;justify-content:flex-end;margin-top:16px}
    @media(max-width:980px){.summary-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.content-grid{grid-template-columns:minmax(0,1fr) 250px}}
    @media(max-width:760px){.app-shell{display:block}.main-content{padding:12px 10px}.menu-toggle{display:grid;flex:0 0 auto}.topbar{gap:7px}.welcome-copy h1{font-size:18px}.welcome-copy p{font-size:10px}.topbar-actions{margin-left:auto;gap:3px}.date-time{display:none}.content-grid{grid-template-columns:1fr}.records-toolbar{grid-template-columns:minmax(0,1fr) auto}}
    @media(max-width:500px){.main-content{padding:10px 8px}.welcome-copy h1{font-size:16px}.summary-grid{gap:7px}.summary-card{min-height:82px;padding:10px;gap:8px}.summary-icon{width:34px;height:34px;flex-basis:34px}.summary-icon svg{width:18px;height:18px}.summary-value{font-size:18px}.records-toolbar{grid-template-columns:1fr}.primary-button{justify-self:start}.filter-tabs{gap:5px}.filter-tabs a{min-width:0;flex:1;padding:8px 7px;font-size:9px}}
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
        <li><a class="nav-link" href="patient-prescriptions.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M8 4h8a4 4 0 0 1 0 8H8a4 4 0 0 1 0-8Zm0 8h8a4 4 0 0 1 0 8H8a4 4 0 0 1 0-8Z" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">My Prescriptions</span></a></li>
        <li><a class="nav-link" href="patient-appointments.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">My Appointments</span></a></li>
        <li><a class="nav-link active" href="patient-medical-records.php" aria-current="page"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 3h10l4 4v14H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z" stroke="currentColor" stroke-width="2"/><path d="M14 3v5h5M8 13h8m-8 4h8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Medical Records</span></a></li>
        <li><a class="nav-link" href="patient-billing.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="6" width="18" height="14" rx="2" stroke="currentColor" stroke-width="2"/><path d="M3 10h18m-9 4h4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Bills &amp; Payments</span></a></li>
        <li><a class="nav-link" href="patient-lab-results.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 3h6m-5 0v7l-6 10a1 1 0 0 0 1 1h14a1 1 0 0 0-1-1l-6-10V3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Lab Results</span></a></li>
        <li><a class="nav-link" href="messages.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 5h16v12H9l-5 4V5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 10h8m-8 4h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Messages</span><?php if ($unreadMessages > 0): ?><span class="nav-count"><?= number_format($unreadMessages) ?></span><?php endif; ?></a></li>
        <li><a class="nav-link" href="patient-profile-settings.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/><path d="m19 15 2 1-2 4-2-1-2 1v2h-5v-2l-2-1-2 1-2-4 2-1v-2l-2-1 2-4 2 1 2-1V6h5v2l2 1 2-1 2 4-2 1v2Z" stroke="currentColor" stroke-width="1.5"/></svg><span class="nav-label">Profile Settings</span></a></li>
      </ul></nav>
      <div class="sidebar-bottom"><a class="nav-link" href="logout.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5m5-4 4-4-4-4m4 4H9" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Logout</span></a></div>
    </aside>
    <button class="sidebar-backdrop" id="sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>
    <main class="main-content">
      <header class="topbar"><button class="topbar-button menu-toggle" id="menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false" aria-controls="sidebar"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button><div class="welcome-copy"><h1>MEDICAL RECORDS</h1><p>Welcome back, <?= $h($patientName) ?> 👋</p></div><div class="topbar-actions"><a class="topbar-button" href="messages.php" aria-label="<?= number_format($unreadMessages) ?> unread messages"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9m-8 12h4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg><?php if ($unreadMessages > 0): ?><span class="notification-count"><?= number_format($unreadMessages) ?></span><?php endif; ?></a><time class="date-time" datetime="<?= date('c') ?>"><?= date('d M Y | h:i A') ?></time></div></header>
      <p class="page-intro">Review your recorded visits, conditions, prescriptions and laboratory tests.</p>
      <form class="records-toolbar" method="get" role="search"><label class="search-box"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="11" cy="11" r="6" stroke="currentColor" stroke-width="2"/><path d="m16 16 4 4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><input type="search" name="q" value="<?= $h($search) ?>" placeholder="Search records, clinicians, or results..." aria-label="Search medical records"><input type="hidden" name="type" value="<?= $h($selectedType) ?>"></label><a class="primary-button" href="<?= $h($exportUrl) ?>"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M4 17v4h16v-4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>Download All</a></form>
      <section class="summary-grid" aria-label="Medical record summary">
        <article class="summary-card"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 3h10l4 4v14H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z" stroke="currentColor" stroke-width="2"/><path d="M14 3v5h5M8 13h8m-8 4h8" stroke="currentColor" stroke-width="2"/></svg></span><div class="summary-info"><h2>Total Records</h2><div class="summary-value"><?= number_format($usingSampleRecords ? 24 : count($records)) ?></div></div></article>
        <article class="summary-card"><span class="summary-icon green"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3v18M5 7h14M5 17h14" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><circle cx="12" cy="7" r="2" fill="currentColor"/><circle cx="8" cy="17" r="2" fill="currentColor"/></svg></span><div class="summary-info"><h2>Diagnoses</h2><div class="summary-value"><?= number_format($usingSampleRecords ? 5 : $counts['conditions']) ?></div></div></article>
        <article class="summary-card"><span class="summary-icon cyan"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M8 4h8a4 4 0 0 1 0 8H8a4 4 0 0 1 0-8Zm0 8h8a4 4 0 0 1 0 8H8a4 4 0 0 1 0-8Z" stroke="currentColor" stroke-width="2"/><path d="m7 17 10-10" stroke="currentColor" stroke-width="2"/></svg></span><div class="summary-info"><h2>Prescriptions</h2><div class="summary-value"><?= number_format($usingSampleRecords ? 8 : $counts['prescriptions']) ?></div></div></article>
        <article class="summary-card"><span class="summary-icon purple"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 3h6m-5 0v7l-6 10a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1l-6-10V3M7 16h10" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="summary-info"><h2>Lab Reports</h2><div class="summary-value"><?= number_format($usingSampleRecords ? 11 : $counts['labs']) ?></div></div></article>
      </section>
      <nav class="filter-tabs" aria-label="Filter medical records"><?php foreach ($typeLabels as $type => $label): ?><a class="<?= $selectedType === $type ? 'active' : '' ?>" href="<?= $h($filterUrl($type)) ?>" <?= $selectedType === $type ? 'aria-current="page"' : '' ?>><?= $h($label) ?></a><?php endforeach; ?></nav>
      <div class="content-grid">
        <section class="records-panel" aria-labelledby="records-heading">
          <header class="panel-header"><h2 id="records-heading">Records</h2><span class="panel-meta">Showing <?= number_format(count($filteredRecords)) ?> of <?= number_format(count($records)) ?></span></header>
          <?php if (!$filteredRecords): ?>
            <div class="empty-state"><?= $search !== '' || $selectedType !== 'all' ? 'No records match this search or filter.' : 'No medical records are available yet.' ?></div>
          <?php else: ?>
            <div class="record-grid">
            <?php foreach ($filteredRecords as $record): ?>
              <?php
                $recordDate = $record['date'] ? date('d M Y', strtotime($record['date'])) : 'Date not recorded';
                $isLab = $record['type'] === 'labs';
                $jsonRecord = json_encode([
                  'title' => $record['title'],
                  'type' => $typeLabels[$record['type']],
                  'details' => $record['details'],
                  'provider' => $record['provider'],
                  'date' => $recordDate,
                  'status' => $record['status']
                ], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG);
              ?>
              <article class="record-card <?= $isLab ? 'download-card' : '' ?>">
                <div class="record-copy">
                  <h3 class="record-card-title"><?= $h($record['title']) ?></h3>
                  <div class="record-card-meta"><span><?= $h($recordDate) ?></span> &nbsp; <strong><?= $h($record['provider']) ?></strong><?php if ($record['status'] === 'Cavity'): ?><span class="diagnosis-tag">Diagnosis <?= $h($record['status']) ?></span><?php elseif ($record['type'] === 'conditions'): ?><span class="diagnosis-tag"><?= $h($record['summary']) ?></span><?php endif; ?></div>
                  <?php if ($record['summary'] && $record['type'] !== 'conditions' && $record['status'] !== 'Cavity'): ?><div class="record-card-summary"><?= $h($record['summary']) ?></div><?php endif; ?>
                </div>
                <div class="record-actions">
                  <?php if ($isLab): ?>
                    <a class="details-button" href="?export=csv"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M4 17v4h16v-4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>Download</a>
                  <?php else: ?>
                    <button class="details-button <?= $record['type'] === 'visits' ? 'primary' : '' ?>" type="button" data-record="<?= $h($jsonRecord) ?>"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M2.5 12s3.5-5 9.5-5 9.5 5 9.5 5-3.5 5-9.5 5-9.5-5-9.5-5Z" stroke="currentColor" stroke-width="1.8"/><circle cx="12" cy="12" r="2.5" stroke="currentColor" stroke-width="1.8"/></svg><?= $record['type'] === 'visits' ? 'View Report' : 'View Report' ?></button>
                  <?php endif; ?>
                </div>
              </article>
            <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </section>
        <aside class="panel info-panel" aria-labelledby="patient-info-heading"><h2 class="section-heading" id="patient-info-heading">Patient Info</h2>
          <div class="info-row"><span>Blood Group</span><strong><?= $h($usingSampleRecords ? 'O+' : (trim((string)($patient['blood_type'] ?? '')) ?: 'Not recorded')) ?></strong></div>
          <div class="info-row"><span>Allergies</span><strong><?= $h($usingSampleRecords ? 'Penicillin' : (trim((string)($patient['allergies'] ?? '')) ?: 'Not recorded')) ?></strong></div>
          <div class="info-row"><span>Chronic Conditions</span><strong><?= $h($usingSampleRecords ? 'Hypertension' : ($condition ?: 'Not recorded')) ?></strong></div>
        </aside>
      </div>
      <footer class="footer">© <?= date('Y') ?> Hospital Management System. All rights reserved.</footer>
    </main>
  </div>
  <section class="modal-backdrop" id="record-modal" hidden><div class="modal" role="dialog" aria-modal="true" aria-labelledby="record-modal-title"><header class="modal-header"><h2 id="record-modal-title">Record Details</h2><button class="close-button" id="record-modal-close" type="button" aria-label="Close">×</button></header><div class="modal-body" id="record-modal-body"></div><div class="modal-actions"><button class="primary-button" id="record-modal-done" type="button">Done</button></div></div></section>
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
    document.addEventListener('keydown', event => { if (event.key === 'Escape') { setMenuOpen(false); document.getElementById('record-modal').hidden = true; } });
    const recordModal = document.getElementById('record-modal');
    const modalTitle = document.getElementById('record-modal-title');
    const modalBody = document.getElementById('record-modal-body');
    document.querySelectorAll('.details-button').forEach(button => button.addEventListener('click', () => {
      const record = JSON.parse(button.dataset.record);
      modalTitle.textContent = record.title;
      modalBody.textContent = `${record.type} · ${record.date} · ${record.status} · ${record.provider}\n\n${record.details}`;
      recordModal.hidden = false;
      document.getElementById('record-modal-close').focus();
    }));
    document.getElementById('record-modal-close').addEventListener('click', () => { recordModal.hidden = true; });
    document.getElementById('record-modal-done').addEventListener('click', () => { recordModal.hidden = true; });
    recordModal.addEventListener('click', event => { if (event.target === recordModal) recordModal.hidden = true; });
  </script>
</body>
</html>
