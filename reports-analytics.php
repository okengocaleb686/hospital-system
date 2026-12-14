<?php
session_start();
require_once __DIR__ . '/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin') {
    header('Location: index.html');
    exit;
}

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function reportDate($value) {
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return null;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    return $date && (!$errors || (!$errors['warning_count'] && !$errors['error_count']))
        && $date->format('Y-m-d') === $value ? $date : null;
}

$departmentOptions = $pdo->query('SELECT id, name FROM departments ORDER BY name')->fetchAll();
$departmentNames = [];
foreach ($departmentOptions as $department) {
    $departmentNames[(string)$department['id']] = $department['name'];
}
$filterInput = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
$defaultTo = new DateTimeImmutable('today');
$defaultFrom = $defaultTo->modify('-29 days');
$fromDate = reportDate($filterInput['from'] ?? null);
$toDate = reportDate($filterInput['to'] ?? null);
$validDateRange = $fromDate !== null && $toDate !== null && $fromDate <= $toDate;
$message = '';
$messageType = '';
if (!$validDateRange) {
    if (isset($filterInput['from']) || isset($filterInput['to'])) {
        $message = 'Choose a valid date range with the start date on or before the end date.';
        $messageType = 'error';
    }
    $fromDate = $defaultFrom;
    $toDate = $defaultTo;
}
$from = $fromDate->format('Y-m-d');
$to = $toDate->format('Y-m-d');
$departmentId = is_string($filterInput['department'] ?? null) ? trim($filterInput['department']) : '';
$invalidDepartment = false;
if ($departmentId !== '' && !isset($departmentNames[$departmentId])) {
    $departmentId = '';
    $invalidDepartment = true;
    $message = 'The selected department is no longer available.';
    $messageType = 'error';
}
if (empty($_SESSION['reports_csrf'])) {
    $_SESSION['reports_csrf'] = bin2hex(random_bytes(32));
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['reports_csrf'], $token)) {
        http_response_code(400);
        $message = 'Your report form session expired. Please reload this page and try again.';
        $messageType = 'error';
    } elseif (($_POST['action'] ?? '') !== 'generate_report') {
        if (($_POST['action'] ?? '') === 'filter_report' && $validDateRange && !$invalidDepartment) {
            $filterQuery = http_build_query([
                'from' => $from,
                'to' => $to,
                'department' => $departmentId
            ]);
            header('Location: reports-analytics.php?' . $filterQuery);
            exit;
        }
        http_response_code(400);
        $message = 'Unsupported report action.';
        $messageType = 'error';
    } elseif (!$validDateRange || $invalidDepartment) {
        http_response_code(400);
    } else {
        $notes = $departmentId !== '' ? 'department_id=' . $departmentId : '';
        $stmt = $pdo->prepare(
            "INSERT INTO reports (title, report_type, date_from, date_to, notes, created_by)
             VALUES (?, 'Analytics', ?, ?, NULLIF(?, ''), ?)"
        );
        $stmt->execute(['Operational Summary', $from, $to, $notes, $_SESSION['user_id']]);
        $reportId = (int)$pdo->lastInsertId();
        header('Location: reports-analytics.php?download=' . $reportId);
        exit;
    }
}

$appointmentColumns = [];
foreach ($pdo->query('SHOW COLUMNS FROM appointments')->fetchAll() as $column) {
    $appointmentColumns[$column['Field']] = true;
}
$appointmentDate = isset($appointmentColumns['scheduled_at']) ? 'DATE(a.scheduled_at)' : 'a.appointment_date';
$hasDepartmentId = isset($appointmentColumns['department_id']);
$hasDepartmentName = isset($appointmentColumns['department']);
$departmentExpression = $hasDepartmentId
    ? "COALESCE(d.name, 'Unassigned')"
    : ($hasDepartmentName ? "COALESCE(NULLIF(a.department, ''), 'Unassigned')" : "'Unassigned'");
$departmentJoin = $hasDepartmentId ? ' LEFT JOIN departments d ON d.id = a.department_id' : '';
$appointmentWhere = $appointmentDate . ' BETWEEN ? AND ?';
$appointmentParams = [$from, $to];
if ($departmentId !== '') {
    if ($hasDepartmentId) {
        $appointmentWhere .= ' AND a.department_id = ?';
        $appointmentParams[] = (int)$departmentId;
    } elseif ($hasDepartmentName) {
        $appointmentWhere .= ' AND a.department = ?';
        $appointmentParams[] = $departmentNames[$departmentId];
    }
}

$metricsStmt = $pdo->prepare(
    'SELECT COUNT(*) FROM appointments a' . $departmentJoin . ' WHERE ' . $appointmentWhere
);
$metricsStmt->execute($appointmentParams);
$appointmentsCount = (int)$metricsStmt->fetchColumn();
$patientCount = (int)$pdo->query('SELECT COUNT(*) FROM patients')->fetchColumn();
$pendingInvoiceCount = (int)$pdo->query("SELECT COUNT(*) FROM invoices WHERE status IN ('unpaid', 'partially_paid')")->fetchColumn();
$paymentDepartmentJoin = '';
$paymentDepartmentCondition = '';
$paymentDepartmentParams = [];
if ($departmentId !== '') {
    if ($hasDepartmentId) {
        $paymentDepartmentJoin = ' LEFT JOIN departments d ON d.id = a.department_id';
        $paymentDepartmentCondition = ' AND a.department_id = ?';
        $paymentDepartmentParams[] = (int)$departmentId;
    } elseif ($hasDepartmentName) {
        $paymentDepartmentCondition = ' AND a.department = ?';
        $paymentDepartmentParams[] = $departmentNames[$departmentId];
    }
}
$paymentFrom = 'FROM payments p JOIN invoices i ON i.id = p.invoice_id LEFT JOIN appointments a ON a.id = i.appointment_id' . $paymentDepartmentJoin;
$revenueStmt = $pdo->prepare(
    "SELECT COALESCE(SUM(p.amount), 0) " . $paymentFrom .
    " WHERE p.status = 'completed' AND DATE(p.paid_at) BETWEEN ? AND ?" . $paymentDepartmentCondition
);
$revenueParams = array_merge([$from, $to], $paymentDepartmentParams);
$revenueStmt->execute($revenueParams);
$revenue = (float)$revenueStmt->fetchColumn();

$trendStmt = $pdo->prepare(
    "SELECT DATE_FORMAT(p.paid_at, '%Y-%m') AS month_key, SUM(p.amount) AS total
     " . $paymentFrom . "
     WHERE p.status = 'completed' AND DATE(p.paid_at) BETWEEN ? AND ?" . $paymentDepartmentCondition . "
     GROUP BY month_key ORDER BY month_key"
);
$trendStmt->execute($revenueParams);
$trendRows = $trendStmt->fetchAll();
$trend = [];
foreach ($trendRows as $row) {
    $month = DateTimeImmutable::createFromFormat('!Y-m', $row['month_key']);
    $trend[] = ['label' => $month ? $month->format('M Y') : $row['month_key'], 'value' => (float)$row['total']];
}
$maxRevenue = max(array_merge([1], array_column($trend, 'value')));
$chartPoints = [];
$pointCount = count($trend);
foreach ($trend as $index => $month) {
    $x = $pointCount > 1 ? 12 + (336 * $index / ($pointCount - 1)) : 180;
    $y = 120 - (100 * $month['value'] / $maxRevenue);
    $chartPoints[] = round($x, 1) . ',' . round($y, 1);
}
$chartPolyline = implode(' ', $chartPoints);

$departmentStmt = $pdo->prepare(
    'SELECT ' . $departmentExpression . ' AS department_name, COUNT(*) AS total
     FROM appointments a' . $departmentJoin . ' WHERE ' . $appointmentWhere . '
     GROUP BY department_name ORDER BY total DESC, department_name LIMIT 8'
);
$departmentStmt->execute($appointmentParams);
$departmentBreakdown = $departmentStmt->fetchAll();
$maxDepartmentCount = max(array_merge([1], array_column($departmentBreakdown, 'total')));

$patientColumns = [];
foreach ($pdo->query('SHOW COLUMNS FROM patients')->fetchAll() as $column) {
    $patientColumns[$column['Field']] = true;
}
$patientStatus = [];
if (isset($patientColumns['status'])) {
    $patientStatus = $pdo->query(
        "SELECT COALESCE(NULLIF(status, ''), 'Unspecified') AS label, COUNT(*) AS total
         FROM patients GROUP BY label ORDER BY total DESC, label"
    )->fetchAll();
}
$statusTotal = array_sum(array_map(static function ($row) { return (int)$row['total']; }, $patientStatus));
$statusColors = ['#264b7d', '#ed8138', '#119d88', '#83a4cb', '#b6c4d8'];

if (isset($_GET['download'])) {
    $downloadId = filter_var($_GET['download'], FILTER_VALIDATE_INT);
    $reportStmt = $pdo->prepare('SELECT id, date_from, date_to, notes FROM reports WHERE id = ?');
    $reportStmt->execute([$downloadId ?: 0]);
    $savedReport = $reportStmt->fetch();
    if (!$savedReport) {
        http_response_code(404);
        exit('Report not found.');
    }
    $savedFrom = reportDate($savedReport['date_from']) ?: $defaultFrom;
    $savedTo = reportDate($savedReport['date_to']) ?: $defaultTo;
    $savedDepartmentId = '';
    if (is_string($savedReport['notes']) && preg_match('/^department_id=(\d+)$/', $savedReport['notes'], $match)
        && isset($departmentNames[$match[1]])) {
        $savedDepartmentId = $match[1];
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="hms-report-' . (int)$savedReport['id'] . '.csv"');
    $output = fopen('php://output', 'w');
    if ($output === false) {
        throw new RuntimeException('Could not open the report output stream.');
    }
    fputcsv($output, ['HMS Report', 'Value']);
    fputcsv($output, ['Date from', $savedFrom->format('Y-m-d')]);
    fputcsv($output, ['Date to', $savedTo->format('Y-m-d')]);
    fputcsv($output, ['Department', $savedDepartmentId !== '' ? $departmentNames[$savedDepartmentId] : 'All departments']);
    $csvAppointmentParams = [$savedFrom->format('Y-m-d'), $savedTo->format('Y-m-d')];
    $csvDepartmentCondition = '';
    if ($savedDepartmentId !== '') {
        if ($hasDepartmentId) {
            $csvDepartmentCondition = ' AND a.department_id = ?';
            $csvAppointmentParams[] = (int)$savedDepartmentId;
        } elseif ($hasDepartmentName) {
            $csvDepartmentCondition = ' AND a.department = ?';
            $csvAppointmentParams[] = $departmentNames[$savedDepartmentId];
        }
    }
    $csvAppointments = $pdo->prepare(
        'SELECT COUNT(*) FROM appointments a' . $departmentJoin . ' WHERE ' . $appointmentDate .
        ' BETWEEN ? AND ?' . $csvDepartmentCondition
    );
    $csvAppointments->execute($csvAppointmentParams);
    $csvPaymentDepartmentJoin = '';
    $csvPaymentDepartmentCondition = '';
    $csvPaymentDepartmentParams = [];
    if ($savedDepartmentId !== '') {
        if ($hasDepartmentId) {
            $csvPaymentDepartmentJoin = ' LEFT JOIN departments d ON d.id = a.department_id';
            $csvPaymentDepartmentCondition = ' AND a.department_id = ?';
            $csvPaymentDepartmentParams[] = (int)$savedDepartmentId;
        } elseif ($hasDepartmentName) {
            $csvPaymentDepartmentCondition = ' AND a.department = ?';
            $csvPaymentDepartmentParams[] = $departmentNames[$savedDepartmentId];
        }
    }
    $csvRevenue = $pdo->prepare(
        'SELECT COALESCE(SUM(p.amount), 0)
         FROM payments p
         JOIN invoices i ON i.id = p.invoice_id
         LEFT JOIN appointments a ON a.id = i.appointment_id' . $csvPaymentDepartmentJoin . '
         WHERE p.status = "completed" AND DATE(p.paid_at) BETWEEN ? AND ?' . $csvPaymentDepartmentCondition
    );
    $csvRevenue->execute(array_merge(
        [$savedFrom->format('Y-m-d'), $savedTo->format('Y-m-d')],
        $csvPaymentDepartmentParams
    ));
    fputcsv($output, ['Total patients', $patientCount]);
    fputcsv($output, ['Completed payments (KSh)', number_format((float)$csvRevenue->fetchColumn(), 2, '.', '')]);
    fputcsv($output, ['Appointments in range', (int)$csvAppointments->fetchColumn()]);
    fputcsv($output, ['Unpaid or partially paid invoices', $pendingInvoiceCount]);
    fclose($output);
    exit;
}

$recentReports = $pdo->query('SELECT id, title, report_type, created_at FROM reports ORDER BY created_at DESC, id DESC LIMIT 5')->fetchAll();
$adminName = $_SESSION['user_name'] ?? 'Admin User';
$adminInitials = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $adminName), 0, 2)) ?: 'AU';
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="theme-color" content="#101a3c">
  <title>Reports &amp; Analytics | HMS Hospital</title>
  <style>
    :root{font-family:Inter,"Segoe UI",Arial,sans-serif;color:#17243a;background:#f3f5fa;font-synthesis:none;text-rendering:optimizeLegibility;-webkit-font-smoothing:antialiased;--navy:#101a3c;--blue:#2768cc;--line:#e6eaf1;--shadow:0 4px 13px rgba(24,38,66,.08)}
    *{box-sizing:border-box}body{min-width:320px;min-height:100vh;margin:0}button,input,select{font:inherit}a{color:inherit}.app-shell{min-height:100vh;display:grid;grid-template-columns:205px minmax(0,1fr)}
    .sidebar{position:sticky;top:0;height:100vh;display:flex;flex-direction:column;padding:17px 10px;color:#fff;background:linear-gradient(180deg,#121c40,#0c1737 72%,#101a3c)}.brand{display:flex;align-items:center;gap:7px;padding:0 4px;color:#fff;text-decoration:none}.brand-mark{width:37px;height:40px;display:grid;place-items:center}.brand-mark svg{width:36px;height:36px}.brand-name{display:block;font-size:23px;font-weight:730;line-height:1}.brand-caption{display:block;margin-top:3px;font-size:8px;white-space:nowrap}.profile{display:flex;align-items:center;gap:9px;margin:20px 2px;padding:0 4px}.avatar{width:40px;height:40px;display:grid;place-items:center;border-radius:50%;color:#fff;background:#52678f;font-size:12px;font-weight:700}.profile h2{margin:0 0 3px;font-size:12px}.profile p{margin:0;color:#aab8d5;font-size:10px}.nav-list{display:grid;gap:3px;margin:0;padding:0;list-style:none}.nav-link{min-height:35px;display:flex;align-items:center;gap:9px;padding:0 9px;border-radius:7px;color:#e0e6f4;font-size:10px;text-decoration:none}.nav-link:hover{color:#fff;background:rgba(255,255,255,.09)}.nav-link.active{color:#fff;background:#f07830;box-shadow:0 5px 14px rgba(240,120,48,.22)}.nav-link svg{width:17px;height:17px;flex:0 0 auto}.sidebar-bottom{margin-top:auto;padding-top:10px}.sidebar-divider{height:1px;margin:0 6px 8px;background:rgba(255,255,255,.17)}
    .main{min-width:0;padding:20px 30px 14px}.topbar{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:16px}.page-title h1{margin:0;color:#121d43;font-size:29px;font-weight:760;letter-spacing:-.7px}.page-title p{margin:4px 0 0;color:#59657b;font-size:12px}.top-actions{display:flex;align-items:center;gap:10px}.top-search{width:230px;height:35px;padding:0 10px;border:1px solid #dfe4eb;border-radius:8px;background:#fff}.top-date{padding:9px 10px;border:1px solid #dfe4eb;border-radius:8px;color:#48546a;background:#fff;font-size:10px;white-space:nowrap}
    .summary-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:14px}.summary-card{min-height:93px;padding:12px;border:1px solid #edf0f5;border-radius:10px;background:#fff;box-shadow:var(--shadow)}.summary-label{display:flex;align-items:center;gap:7px;color:#5a6579;font-size:10px}.summary-icon{font-size:15px;color:#2967bd}.summary-number{margin-top:5px;color:#111c40;font-size:24px;font-weight:760;line-height:1}.summary-note{display:block;margin-top:5px;color:#25865d;font-size:9px}
    .toolbar{display:flex;align-items:center;gap:10px;margin-bottom:12px;padding:9px 11px;border:1px solid #edf0f5;border-radius:9px;background:#fff;box-shadow:var(--shadow)}.toolbar label{display:flex;align-items:center;gap:7px;color:#344258;font-size:10px;white-space:nowrap}.toolbar input,.toolbar select{height:34px;padding:0 9px;border:1px solid #d8dee8;border-radius:6px;color:#343e53;background:#fff;font-size:10px}.toolbar select{min-width:150px}.date-input{position:relative}.date-input input{padding-left:28px}.date-input .date-icon{position:absolute;left:9px;top:50%;transform:translateY(-50%);width:14px;height:14px;color:#64748b;pointer-events:none}.primary-button{min-height:35px;display:inline-flex;align-items:center;justify-content:center;gap:6px;margin-left:auto;padding:0 12px;border:0;border-radius:7px;color:#fff;background:#2e67c8;font-size:10px;font-weight:680;cursor:pointer;text-decoration:none}.primary-button:hover{background:#2158b5}
    .charts-grid{display:grid;grid-template-columns:1.15fr 1fr;gap:12px;margin-bottom:12px}.panel{min-width:0;overflow:hidden;border:1px solid #edf0f5;border-radius:10px;background:#fff;box-shadow:var(--shadow)}.panel-header{padding:12px 14px 0}.panel-header h2{margin:0;color:#17243a;font-size:16px}.panel-header p{margin:3px 0 0;color:#657187;font-size:10px}.chart-body{padding:7px 14px 12px}.trend-svg{width:100%;height:166px;overflow:visible}.chart-gridline{stroke:#e6eaf1;stroke-width:1}.chart-axis{fill:#667287;font-size:10px}.chart-area{fill:rgba(17,157,136,.17)}.chart-line{fill:none;stroke:#15957f;stroke-width:3;stroke-linecap:round;stroke-linejoin:round}.chart-dot{fill:#ee873c;stroke:#fff;stroke-width:2}.no-chart{height:166px;display:grid;place-items:center;color:#818da0;font-size:11px}.breakdown-list{display:grid;gap:11px;padding:15px 14px}.breakdown-row{display:grid;grid-template-columns:minmax(85px,1fr) 2fr 28px;align-items:center;gap:8px;font-size:9px}.breakdown-label{overflow:hidden;color:#3b475c;text-overflow:ellipsis;white-space:nowrap}.bar-track{height:8px;overflow:hidden;border-radius:8px;background:#edf0f5}.bar{height:100%;border-radius:8px;background:#326bc0}.breakdown-value{color:#657187;text-align:right}.lower-grid{display:grid;grid-template-columns:1fr 1.3fr;gap:12px}.status-content{display:flex;align-items:center;gap:18px;padding:15px}.donut{width:125px;height:125px;flex:0 0 auto;border-radius:50%;background:conic-gradient(#264b7d 0 100%);position:relative}.donut:after{content:"";position:absolute;inset:30px;border-radius:50%;background:#fff}.status-legend{display:grid;gap:8px;margin:0;padding:0;list-style:none}.status-legend li{display:flex;align-items:center;gap:7px;color:#4b5870;font-size:9px}.legend-dot{width:8px;height:8px;border-radius:50%;background:#264b7d}.table-wrap{width:100%;overflow-x:auto}table{width:100%;border-collapse:collapse;text-align:left}th{padding:9px 10px;color:#4e596d;background:#f8f9fb;font-size:9px;white-space:nowrap}td{padding:9px 10px;border-bottom:1px solid #edf0f4;color:#344258;font-size:9px}tbody tr:last-child td{border-bottom:0}.download-link{display:inline-flex;padding:5px 10px;border-radius:5px;color:#fff;background:#2e67c8;font-size:9px;text-decoration:none}.empty-state{padding:20px;color:#778398;text-align:center}.flash{margin:0 0 10px;padding:9px 11px;border-radius:7px;color:#21734f;background:#e5f5ec;font-size:10px}.flash.error{color:#a1323e;background:#fff0f1}.footer{padding:12px 0 0;color:#8994a4;font-size:9px;text-align:center}.mobile-toggle,.sidebar-backdrop{display:none}
    @media(max-width:1100px){.main{padding:18px 16px}.charts-grid{grid-template-columns:1fr 1fr}.summary-grid{gap:8px}}
    @media(max-width:820px){.app-shell{display:block}.sidebar{position:fixed;z-index:40;left:0;top:0;width:255px;transform:translateX(-105%);transition:transform .2s ease}.sidebar.open{transform:translateX(0)}.sidebar-backdrop{position:fixed;z-index:30;inset:0;display:block;border:0;background:rgba(12,27,46,.42)}.sidebar-backdrop[hidden]{display:none}.mobile-toggle{display:block;border:0;background:none;color:#35445d;font-size:20px}.topbar{justify-content:flex-start}.page-title{flex:1}.top-search{width:150px}.charts-grid,.lower-grid{grid-template-columns:1fr}.summary-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
    @media(max-width:580px){.main{padding:12px 10px}.page-title h1{font-size:22px}.page-title p{font-size:9px}.top-actions{gap:5px}.top-search{display:none}.top-date{font-size:9px;padding:8px}.summary-card{min-height:82px;padding:9px}.summary-number{font-size:22px}.toolbar{align-items:stretch;flex-direction:column}.toolbar label{justify-content:space-between}.toolbar input,.toolbar select{min-width:0;flex:1}.primary-button{width:100%;margin-left:0}.status-content{justify-content:center}.donut{width:100px;height:100px}.donut:after{inset:25px}}
  </style>
    <style>
        html, body { width: 100%; }
        body { min-width: 0; min-height: 100vh; min-height: 100dvh; }
        .app-shell { width: 100%; min-height: 100vh; min-height: 100dvh; }
        .sidebar { height: 100vh; height: 100dvh; }
    </style>
    <style>
        .search-empty { margin: 0 0 12px; color: #68758a; font-size: 11px; }
        @media (max-width: 580px) {
            .topbar { flex-wrap: wrap; }
            .top-actions { width: 100%; }
            .top-search { display: block; width: 100%; }
            .top-date { display: none; }
        }
    </style>
    <script src="messages-nav.js" defer></script>
    <link rel="stylesheet" href="dashboard-sidebar.css">
</head>
<body>
<div class="app-shell">
  <aside class="sidebar" id="sidebar" aria-label="Administration navigation">
    <a class="brand" href="admin dashboard.php"><span class="brand-mark" aria-hidden="true"><svg viewBox="0 0 36 36" fill="none"><path d="M18 2 31 6v11c0 8.5-5.3 13.7-13 17C10.3 30.7 5 25.5 5 17V6L18 2Z" fill="currentColor"/><path d="M16 8h4v7h7v4h-7v7h-4v-7H9v-4h7V8Z" fill="#101a3c"/></svg></span><span><span class="brand-name">HMS</span><span class="brand-caption">Hospital Management System</span></span></a>
    <div class="profile"><div class="avatar"><?= h($adminInitials) ?></div><div><h2><?= h($adminName) ?></h2><p>Administrator</p></div></div>
    <nav><ul class="nav-list"><li><a class="nav-link" href="admin dashboard.php">Dashboard</a></li><li><a class="nav-link" href="user management.php">Users Management</a></li><li><a class="nav-link" href="department-management.php">Departments</a></li><li><a class="nav-link" href="staff-management.php">Staff Management</a></li><li><a class="nav-link" href="patient-records.php">Patient Records</a></li><li><a class="nav-link" href="appointments.php">Appointments</a></li><li><a class="nav-link" href="billing-payments.php">Billing</a></li><li><a class="nav-link" href="inventory.php">Inventory</a></li><li><a class="nav-link" href="laboratory.php">Laboratory</a></li><li><a class="nav-link active" href="reports-analytics.php" aria-current="page">Reports</a></li><li><a class="nav-link" href="system-settings.php">System Settings</a></li></ul></nav>
    <div class="sidebar-bottom"><div class="sidebar-divider"></div><a class="nav-link" href="logout.php">Logout</a></div>
  </aside>
  <button class="sidebar-backdrop" id="sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>
  <main class="main">
    <header class="topbar"><button class="mobile-toggle" id="menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false" aria-controls="sidebar">☰</button><div class="page-title"><h1>Reports &amp; Analytics</h1><p>Welcome back, <?= h($adminName) ?></p></div><div class="top-actions"><input class="top-search" id="report-search" type="search" placeholder="Search reports, data..." aria-label="Search reports"><span class="top-date"><?= h(date('j M Y')) ?></span></div></header>
    <p class="search-empty" id="report-search-empty" role="status" hidden>No reports or data match your search.</p>
    <?php if ($message !== ''): ?><div class="flash <?= $messageType === 'error' ? 'error' : '' ?>" role="status"><?= h($message) ?></div><?php endif; ?>
    <section class="summary-grid" aria-label="Report summary">
      <article class="summary-card"><div class="summary-label"><span class="summary-icon">♟</span>Total Patients</div><div class="summary-number"><?= number_format($patientCount) ?></div><span class="summary-note">Current patient records</span></article>
      <article class="summary-card"><div class="summary-label"><span class="summary-icon">＄</span>Total Revenue</div><div class="summary-number" style="font-size:20px">KSh <?= number_format($revenue) ?></div><span class="summary-note">Completed payments · selected dates</span></article>
      <article class="summary-card"><div class="summary-label"><span class="summary-icon">▦</span>Appointments</div><div class="summary-number"><?= number_format($appointmentsCount) ?></div><span class="summary-note">In selected date range</span></article>
      <article class="summary-card"><div class="summary-label"><span class="summary-icon">▣</span>Pending Bills</div><div class="summary-number"><?= number_format($pendingInvoiceCount) ?></div><span class="summary-note">Unpaid or partially paid</span></article>
    </section>
    <form class="toolbar" method="post" action="reports-analytics.php">
      <input type="hidden" name="csrf_token" value="<?= h($_SESSION['reports_csrf']) ?>">
      <label>Date Range <div class="date-input"><svg class="date-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg><input type="date" name="from" value="<?= h($from) ?>" aria-label="Start date"></div> to <div class="date-input"><svg class="date-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg><input type="date" name="to" value="<?= h($to) ?>" aria-label="End date"></div></label>
      <label>Department <select name="department"><option value="">All departments</option><?php foreach ($departmentOptions as $department): ?><option value="<?= (int)$department['id'] ?>" <?= $departmentId === (string)$department['id'] ? 'selected' : '' ?>><?= h($department['name']) ?></option><?php endforeach; ?></select></label>
      <button class="primary-button" type="submit" name="action" value="filter_report">Apply Filters</button>
      <button class="primary-button" type="submit" name="action" value="generate_report" style="margin-left:0">↓ Export Report</button>
    </form>
    <section class="charts-grid">
      <article class="panel"><header class="panel-header"><h2>Revenue Trend</h2><p><?= h($fromDate->format('M Y')) ?> – <?= h($toDate->format('M Y')) ?> · KSh</p></header><div class="chart-body">
        <?php if ($trend): ?><svg class="trend-svg" viewBox="0 0 360 150" role="img" aria-label="Completed payment totals by month"><line class="chart-gridline" x1="10" y1="20" x2="350" y2="20"/><line class="chart-gridline" x1="10" y1="70" x2="350" y2="70"/><line class="chart-gridline" x1="10" y1="120" x2="350" y2="120"/><?php if (count($trend) > 1): ?><polygon class="chart-area" points="12,120 <?= h($chartPolyline) ?> 348,120"/><?php endif; ?><polyline class="chart-line" points="<?= h($chartPolyline) ?>"/><?php foreach ($trend as $index => $month): $x = count($trend) > 1 ? 12 + (336 * $index / (count($trend) - 1)) : 180; $y = 120 - (100 * $month['value'] / $maxRevenue); ?><circle class="chart-dot" cx="<?= h(round($x, 1)) ?>" cy="<?= h(round($y, 1)) ?>" r="4"><title><?= h($month['label'] . ': KSh ' . number_format($month['value'], 2)) ?></title></circle><text class="chart-axis" x="<?= h(round($x, 1)) ?>" y="143" text-anchor="middle"><?= h($month['label']) ?></text><?php endforeach; ?></svg><?php else: ?><div class="no-chart">No completed payments in this date range.</div><?php endif; ?>
      </div></article>
      <article class="panel"><header class="panel-header"><h2>Appointments by Department</h2><p>Appointments in selected dates</p></header><div class="breakdown-list"><?php if ($departmentBreakdown): foreach ($departmentBreakdown as $row): ?><div class="breakdown-row"><span class="breakdown-label"><?= h($row['department_name']) ?></span><span class="bar-track"><span class="bar" style="display:block;width:<?= h(round(100 * $row['total'] / $maxDepartmentCount, 1)) ?>%"></span></span><span class="breakdown-value"><?= number_format((int)$row['total']) ?></span></div><?php endforeach; else: ?><div class="no-chart">No appointment records in this range.</div><?php endif; ?></div></article>
    </section>
    <section class="lower-grid">
      <article class="panel"><header class="panel-header"><h2>Patient Status</h2><p>Current records by status</p></header><div class="status-content">
        <?php if ($statusTotal > 0): $offset = 0; $gradientParts = []; foreach ($patientStatus as $index => $row): $start = $offset; $offset += 100 * (int)$row['total'] / $statusTotal; $gradientParts[] = $statusColors[$index % count($statusColors)] . ' ' . round($start, 2) . '% ' . round($offset, 2) . '%'; endforeach; ?><div class="donut" role="img" aria-label="Patient records by status" style="background:conic-gradient(<?= h(implode(', ', $gradientParts)) ?>)"></div><ul class="status-legend"><?php foreach ($patientStatus as $index => $row): ?><li><span class="legend-dot" style="background:<?= h($statusColors[$index % count($statusColors)]) ?>"></span><?= h($row['label']) ?> · <?= number_format((int)$row['total']) ?></li><?php endforeach; ?></ul><?php else: ?><div class="no-chart">Patient status data is not available.</div><?php endif; ?>
      </div></article>
      <article class="panel"><header class="panel-header"><h2>Recent Reports</h2><p>Previously generated summaries</p></header><div class="table-wrap"><table><thead><tr><th>Report Name</th><th>Type</th><th>Generated On</th><th>Action</th></tr></thead><tbody><?php if (!$recentReports): ?><tr><td class="empty-state" colspan="4">No reports have been generated yet.</td></tr><?php endif; ?><?php foreach ($recentReports as $report): ?><tr><td><?= h($report['title']) ?></td><td><?= h($report['report_type']) ?></td><td><?= h(date('d M Y', strtotime($report['created_at']))) ?></td><td><a class="download-link" href="?download=<?= (int)$report['id'] ?>">Download</a></td></tr><?php endforeach; ?></tbody></table></div></article>
    </section>
    <footer class="footer">Hospital Management System · Reports &amp; Analytics</footer>
  </main>
</div>
<script>
(() => {
  const sidebar = document.getElementById("sidebar"), toggle = document.getElementById("menu-toggle"), backdrop = document.getElementById("sidebar-backdrop");
  toggle.addEventListener("click", () => { const open = sidebar.classList.toggle("open"); backdrop.hidden = !open; toggle.setAttribute("aria-expanded", String(open)); });
  backdrop.addEventListener("click", () => { sidebar.classList.remove("open"); backdrop.hidden = true; toggle.setAttribute("aria-expanded", "false"); });
})();
</script>
<script>
(() => {
    const search = document.getElementById("report-search");
    const emptyState = document.getElementById("report-search-empty");
    const reportItems = [...document.querySelectorAll(".summary-grid > *, .charts-grid > *, .lower-grid > *")];
    search.addEventListener("input", () => {
        const query = search.value.trim().toLowerCase();
        let visibleCount = 0;
        reportItems.forEach((item) => {
            const matches = item.textContent.toLowerCase().includes(query);
            item.hidden = !matches;
            if (matches) visibleCount++;
        });
        emptyState.hidden = query === "" || visibleCount > 0;
    });
})();
</script>
</body>
</html>
