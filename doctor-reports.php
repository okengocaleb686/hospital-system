<?php
session_start();require_once __DIR__.'/db.php';
if(!isset($_SESSION['user_id'])||($_SESSION['user_role']??'')!=='doctor'){header('Location:index.html');exit;}
$doctorName = $_SESSION['user_name'] ?? 'Doctor';
$initials = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $doctorName), 0, 2)) ?: 'DR';
$search = trim($_GET['q'] ?? '');
$doctorId = (int)$_SESSION['user_id'];
if (empty($_SESSION['doctor_reports_csrf'])) {
    $_SESSION['doctor_reports_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['doctor_reports_csrf'];

$appointmentColumns = [];
foreach ($pdo->query('SHOW COLUMNS FROM appointments')->fetchAll() as $column) {
    $appointmentColumns[$column['Field']] = true;
}
$patientColumns = [];
foreach ($pdo->query('SHOW COLUMNS FROM patients')->fetchAll() as $column) {
    $patientColumns[$column['Field']] = true;
}
$doctorScope = 'a.doctor_name = ?';
$doctorScopeParams = [$doctorName];
if (isset($appointmentColumns['doctor_id'])) {
    $staffStmt = $pdo->prepare('SELECT id FROM staff WHERE user_id = ?');
    $staffStmt->execute([$doctorId]);
    $staffId = (int)$staffStmt->fetchColumn();
    $doctorScope = $staffId > 0 ? 'a.doctor_id = ?' : '1 = 0';
    $doctorScopeParams = $staffId > 0 ? [$staffId] : [];
}
$visitDate = isset($appointmentColumns['scheduled_at']) ? 'DATE(a.scheduled_at)' : 'a.appointment_date';
$visitStatusFilter = isset($appointmentColumns['status'])
    ? " AND LOWER(a.status) = 'completed'"
    : '';

if (isset($_GET['download'])) {
    $id = filter_var($_GET['download'], FILTER_VALIDATE_INT);
    $stmt = $pdo->prepare('SELECT * FROM reports WHERE id = ? AND created_by = ?');
    $stmt->execute([$id ?: 0, $doctorId]);
    $row = $stmt->fetch();
    if (!$row) {
        http_response_code(404);
        exit('Report not found.');
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="doctor-report-' . (int)$row['id'] . '.csv"');
    $out = fopen('php://output', 'w');
    if ($out === false) {
        throw new RuntimeException('Could not open the report output stream.');
    }
    fputcsv($out, ['Report', 'Value']);
    foreach (['title' => 'Title', 'report_type' => 'Type', 'date_from' => 'Date From', 'date_to' => 'Date To', 'notes' => 'Notes', 'created_at' => 'Created'] as $key => $label) {
        fputcsv($out, [$label, $row[$key]]);
    }
    fclose($out);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    $title = trim($_POST['title'] ?? '');
    $type = trim($_POST['report_type'] ?? 'Analytics');
    if (!is_string($token) || !hash_equals($csrfToken, $token)) {
        http_response_code(400);
        $message = 'Your session expired. Reload the page and try again.';
    } elseif ($title === '' || !in_array($type, ['Analytics', 'Patient Summary', 'Lab Summary', 'Treatment Report'], true)) {
        http_response_code(400);
        $message = 'Enter a report title and choose a valid report type.';
    } else {
        $stmt = $pdo->prepare('INSERT INTO reports (title, report_type, date_from, date_to, notes, created_by) VALUES (?, ?, ?, ?, NULL, ?)');
        $stmt->execute([$title, $type, date('Y-m-01'), date('Y-m-d'), $doctorId]);
        header('Location: doctor-reports.php');
        exit;
    }
}

$totalStmt = $pdo->prepare('SELECT COUNT(*) FROM reports WHERE created_by = ?');
$totalStmt->execute([$doctorId]);
$total = (int)$totalStmt->fetchColumn();
$monthStmt = $pdo->prepare("SELECT COUNT(*) FROM reports WHERE created_by = ? AND created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')");
$monthStmt->execute([$doctorId]);
$monthCount = (int)$monthStmt->fetchColumn();
$pendingStmt = $pdo->prepare("SELECT COUNT(*) FROM laboratory_tests WHERE doctor_name = ? AND status IN ('Pending', 'In Progress')");
$pendingStmt->execute([$doctorName]);
$pending = (int)$pendingStmt->fetchColumn();
$reportWhere = 'WHERE created_by = ?';
$reportParams = [$doctorId];
if ($search !== '') {
    $reportWhere .= ' AND (title LIKE ? OR report_type LIKE ?)';
    $reportParams[] = '%' . $search . '%';
    $reportParams[] = '%' . $search . '%';
}
$stmt = $pdo->prepare('SELECT * FROM reports ' . $reportWhere . ' ORDER BY created_at DESC, id DESC LIMIT 20');
$stmt->execute($reportParams);
$reports = $stmt->fetchAll();

$monthLabels = [];
$monthStart = new DateTimeImmutable('first day of this month');
for ($offset = 5; $offset >= 0; $offset--) {
    $monthDate = $monthStart->modify('-' . $offset . ' months');
    $monthLabels[$monthDate->format('Y-m')] = ['label' => $monthDate->format('M'), 'total' => 0];
}
$visitStart = $monthStart->modify('-5 months')->format('Y-m-01');
$visitStmt = $pdo->prepare(
    "SELECT DATE_FORMAT(" . $visitDate . ", '%Y-%m') AS month_key, COUNT(*) AS total
     FROM appointments a WHERE " . $doctorScope . ' AND ' . $visitDate . ' BETWEEN ? AND ?' . $visitStatusFilter . '
     GROUP BY month_key ORDER BY month_key'
);
$visitStmt->execute(array_merge($doctorScopeParams, [$visitStart, date('Y-m-d')]));
foreach ($visitStmt->fetchAll() as $visitRow) {
    if (isset($monthLabels[$visitRow['month_key']])) {
        $monthLabels[$visitRow['month_key']]['total'] = (int)$visitRow['total'];
    }
}
$visitValues = array_values($monthLabels);
$maxVisit = max(1, max(array_column($visitValues, 'total')));
$visitsThisMonth = $monthLabels[$monthStart->format('Y-m')]['total'] ?? 0;

$conditionRows = [];
if (isset($patientColumns['medical_condition'])) {
    if (isset($appointmentColumns['patient_id'])) {
        $patientJoin = isset($appointmentColumns['patient_name'])
            ? 'JOIN patients p ON p.id = a.patient_id OR (a.patient_id IS NULL AND p.full_name = a.patient_name)'
            : 'JOIN patients p ON p.id = a.patient_id';
    } elseif (isset($appointmentColumns['patient_name'])) {
        $patientJoin = 'JOIN patients p ON p.full_name = a.patient_name';
    } else {
        $patientJoin = '';
    }
}
if (isset($patientColumns['medical_condition']) && $patientJoin !== '') {
    $conditionRowsStmt = $pdo->prepare(
        "SELECT COALESCE(NULLIF(p.medical_condition, ''), 'Other') AS label, COUNT(DISTINCT p.id) AS total
         FROM appointments a " . $patientJoin . '
         WHERE ' . $doctorScope . ' AND ' . $visitDate . ' BETWEEN ? AND ?' . $visitStatusFilter . '
         GROUP BY label ORDER BY total DESC, label'
    );
    $conditionRowsStmt->execute(array_merge($doctorScopeParams, [$visitStart, date('Y-m-d')]));
    $conditionRows = $conditionRowsStmt->fetchAll();
    if (count($conditionRows) > 4) {
        $otherTotal = 0;
        foreach (array_slice($conditionRows, 3) as $otherCondition) {
            $otherTotal += (int)$otherCondition['total'];
        }
        $conditionRows = array_slice($conditionRows, 0, 3);
        $conditionRows[] = ['label' => 'Other', 'total' => $otherTotal];
    }
}
$conditionTotal = array_sum(array_map(static function ($row) { return (int)$row['total']; }, $conditionRows));
$conditionColors = ['#3d8b76', '#5e95be', '#765ec1', '#e6a72e'];
$conditionStops = [];
$conditionOffset = 0.0;
foreach ($conditionRows as $index => $conditionRow) {
    $nextOffset = $conditionTotal > 0 ? $conditionOffset + (int)$conditionRow['total'] / $conditionTotal * 100 : 0;
    $conditionStops[] = $conditionColors[$index % count($conditionColors)] . ' ' .
        number_format($conditionOffset, 2, '.', '') . '% ' . number_format($nextOffset, 2, '.', '') . '%';
    $conditionOffset = $nextOffset;
}
$conditionBackground = $conditionStops
    ? 'conic-gradient(' . implode(', ', $conditionStops) . ')'
    : 'conic-gradient(#e6ebf1 0 100%)';
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Reports | HMS Hospital</title><link rel="stylesheet" href="doctor-pages.css"></head>
<body><div class="app-shell"><aside class="sidebar" id="sidebar"><a class="brand" href="doctor dashboard.php"><span class="brand-mark">+</span><span><span class="brand-name">HMS</span><span class="brand-caption">Hospital Management System</span></span></a><div class="profile"><div class="avatar"><?=htmlspecialchars($initials)?></div><h2><?=htmlspecialchars($doctorName)?></h2><p>Consultant Physician</p><span class="online">● Online</span></div><nav><ul class="nav-list"><li><a class="nav-link" href="doctor dashboard.php">Dashboard</a></li><li><a class="nav-link" href="doctor-patients.php">My Patients</a></li><li><a class="nav-link" href="doctor-appointments.php">Appointments</a></li><li><a class="nav-link" href="doctor-schedule.php">Schedule</a></li><li><a class="nav-link" href="doctor-prescriptions.php">Prescriptions</a></li><li><a class="nav-link" href="doctor-lab-results.php">Lab Results</a></li><li><a class="nav-link active" href="doctor-reports.php" aria-current="page">Reports</a></li><li><a class="nav-link" href="messages.php">Messages</a></li></ul></nav><div class="sidebar-bottom"><div class="sidebar-divider"></div><a class="nav-link" href="logout.php">Logout</a></div></aside><button class="sidebar-backdrop" id="sidebar-backdrop"></button>
<main class="main"><header class="topbar"><button class="top-button menu-toggle" id="menu-toggle">☰</button><div><h1>REPORTS</h1><p>Welcome back, Dr. <?=htmlspecialchars($doctorName)?> 👋</p></div><div class="top-actions"><span class="top-date"><?=date('j M Y | h:i A')?></span></div></header>
<?php if (!empty($message)): ?><div class="flash" role="status"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
<form class="toolbar" method="get"><label class="search"><svg viewBox="0 0 24 24" fill="none"><circle cx="11" cy="11" r="7" stroke="currentColor" stroke-width="2"/><path d="m20 20-4-4" stroke="currentColor" stroke-width="2"/></svg><input name="q" value="<?=htmlspecialchars($search)?>" placeholder="Search reports, patients, or report type..."></label></form>
<section class="dashboard-card-grid" aria-label="Reports summary">
<article class="dashboard-card"><span class="dashboard-card-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 20V11m8 9V4m8 16v-6" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"/><path d="M2 21h20" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="dashboard-card-copy"><h2>My Reports</h2><div class="dashboard-card-value"><?=number_format($total)?></div><a class="dashboard-card-link" href="doctor-reports.php">View reports</a></div></article>
<article class="dashboard-card"><span class="dashboard-card-icon tone-blue"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="dashboard-card-copy"><h2>This Month</h2><div class="dashboard-card-value"><?=number_format($monthCount)?></div><a class="dashboard-card-link" href="doctor-reports.php">View reports</a></div></article>
<article class="dashboard-card"><span class="dashboard-card-icon tone-amber"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 3h6m-5 0v7l-5 9a1.5 1.5 0 0 0 1.3 2h11.4a1.5 1.5 0 0 0 1.3-2l-5-9V3m-7 12h12" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="dashboard-card-copy"><h2>Pending Lab Results</h2><div class="dashboard-card-value"><?=number_format($pending)?></div><a class="dashboard-card-link" href="doctor-lab-results.php">Review results</a></div></article>
<article class="dashboard-card"><span class="dashboard-card-icon tone-purple"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><circle cx="17" cy="9" r="2.5" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-5a5 5 0 0 1 5 5h-3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="dashboard-card-copy"><h2>Visits This Month</h2><div class="dashboard-card-value"><?=number_format((int)$visitsThisMonth)?></div><a class="dashboard-card-link" href="doctor-appointments.php">View appointments</a></div></article>
</section>
<div class="report-grid"><section class="panel chart-panel"><div class="panel-header"><h2>Patient Visits</h2></div><?php if (array_sum(array_column($visitValues, 'total')) > 0): ?><div class="bar-chart"><?php foreach($visitValues as $value):?><div class="bar-column" title="<?=htmlspecialchars($value['label'] . ': ' . $value['total'] . ' visits', ENT_QUOTES, 'UTF-8')?>"><div class="bar-column-inner" style="height:<?=max(3,round($value['total']/$maxVisit*100))?>%"></div></div><?php endforeach;?></div><div class="bar-chart-labels"><?php foreach($visitValues as $value):?><span><?=htmlspecialchars($value['label'],ENT_QUOTES,'UTF-8')?></span><?php endforeach;?></div><?php else: ?><div class="empty">No appointment visits in the last six months.</div><?php endif; ?></section><section class="panel chart-panel"><div class="panel-header"><h2>Conditions Breakdown</h2></div><?php if ($conditionRows): ?><div class="report-layout"><div class="donut-chart" role="img" aria-label="Patient conditions breakdown" style="background:<?=htmlspecialchars($conditionBackground,ENT_QUOTES,'UTF-8')?>"></div><div class="legend-report"><?php foreach($conditionRows as $index=>$condition): $percent=$conditionTotal?(int)round((int)$condition['total']/$conditionTotal*100):0; ?><span><i class="legend-dot" style="background:<?=htmlspecialchars($conditionColors[$index%count($conditionColors)],ENT_QUOTES,'UTF-8')?>"></i><?=htmlspecialchars($condition['label'],ENT_QUOTES,'UTF-8')?> <?=$percent?>%</span><?php endforeach;?></div></div><?php else: ?><div class="empty">No linked patient condition data is available.</div><?php endif; ?></section></div>
<section class="panel"><div class="panel-header"><h2>Recent Reports</h2><div class="report-actions"><button class="download-button" id="new-report">＋ New Report</button></div></div><div class="table-wrap"><table><thead><tr><th>#</th><th>Report Title</th><th>Type</th><th>Date</th><th>Status</th><th>Actions</th></tr></thead><tbody><?php if(!$reports):?><tr><td colspan="6" class="empty">No reports found.</td></tr><?php else:foreach($reports as $i=>$report):?><tr><td><?=$i+1?>.</td><td><?=htmlspecialchars($report['title'])?></td><td><?=htmlspecialchars($report['report_type'])?></td><td><?=date('d M Y',strtotime($report['created_at']))?></td><td><span class="pill completed">Completed</span></td><td><a class="button" href="?download=<?=(int)$report['id']?>">Download CSV</a></td></tr><?php endforeach;endif;?></tbody></table></div></section><footer class="footer">© <?=date('Y')?> Hospital Management System. All rights reserved.</footer></main></div>
<div class="modal-backdrop" id="modal"><form class="modal" method="post"><h2>New Report</h2><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrfToken,ENT_QUOTES,'UTF-8')?>"><div class="form-grid"><label>Report title<input name="title" required></label><label>Report type<select name="report_type"><option>Analytics</option><option>Patient Summary</option><option>Lab Summary</option><option>Treatment Report</option></select></label></div><div class="modal-actions"><button class="button" type="button" id="close-modal">Cancel</button><button class="button button-primary">Create report</button></div></form></div>
<script>const sidebar=document.getElementById('sidebar'),backdrop=document.getElementById('sidebar-backdrop');document.getElementById('menu-toggle').onclick=()=>{sidebar.classList.add('open');backdrop.classList.add('open')};backdrop.onclick=()=>{sidebar.classList.remove('open');backdrop.classList.remove('open')};const modal=document.getElementById('modal');document.getElementById('new-report').onclick=()=>modal.classList.add('open');document.getElementById('close-modal').onclick=()=>modal.classList.remove('open')</script></body></html>
