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
$money = static function ($amount): string {
    return 'KSh ' . number_format((float)$amount, 2);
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
$search = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
$validStatuses = ['all', 'paid', 'pending', 'overdue'];
$selectedStatus = is_string($_GET['status'] ?? null) ? strtolower($_GET['status']) : 'all';
if (!in_array($selectedStatus, $validStatuses, true)) {
    $selectedStatus = 'all';
}

$invoiceStmt = $pdo->prepare(
    "SELECT i.id, i.invoice_number, i.issued_at, i.due_at, i.status,
            COALESCE(items.total_amount, 0) AS total_amount,
            COALESCE(items.services, '') AS services,
            COALESCE(payments.paid_amount, 0) AS paid_amount,
            COALESCE(payments.insurance_amount, 0) AS insurance_amount,
            COALESCE(payments.payment_methods, '') AS payment_methods
     FROM invoices i
     LEFT JOIN (
         SELECT invoice_id, SUM(quantity * unit_price) AS total_amount,
                GROUP_CONCAT(description ORDER BY id SEPARATOR ', ') AS services
         FROM invoice_items
         GROUP BY invoice_id
     ) items ON items.invoice_id = i.id
     LEFT JOIN (
         SELECT invoice_id,
                SUM(CASE WHEN status = 'completed' THEN amount ELSE 0 END) AS paid_amount,
                SUM(CASE WHEN status = 'completed' AND payment_method = 'insurance' THEN amount ELSE 0 END) AS insurance_amount,
                GROUP_CONCAT(DISTINCT CASE WHEN status = 'completed' THEN payment_method END) AS payment_methods
         FROM payments
         GROUP BY invoice_id
     ) payments ON payments.invoice_id = i.id
     WHERE i.patient_id = ?
     ORDER BY i.issued_at DESC, i.id DESC
     LIMIT 500"
);
$invoiceStmt->execute([$patientId]);
$invoices = [];
$summary = ['billed' => 0.0, 'paid' => 0.0, 'balance' => 0.0, 'insurance' => 0.0];
$statusCounts = ['paid' => 0, 'pending' => 0, 'overdue' => 0];
foreach ($invoiceStmt->fetchAll() as $invoice) {
    $total = (float)$invoice['total_amount'];
    $paid = (float)$invoice['paid_amount'];
    $balance = max(0, $total - $paid);
    $baseStatus = strtolower((string)$invoice['status']);
    if ($baseStatus === 'void') {
        $displayStatus = 'Voided';
    } elseif ($baseStatus === 'draft') {
        $displayStatus = 'Draft';
    } elseif ($baseStatus === 'paid' || ($total > 0 && $paid >= $total)) {
        $displayStatus = 'Paid';
    } elseif ($invoice['due_at'] && strtotime((string)$invoice['due_at']) < time() && $balance > 0) {
        $displayStatus = 'Overdue';
    } else {
        $displayStatus = 'Pending';
    }
    $invoice['total_amount'] = $total;
    $invoice['paid_amount'] = $paid;
    $invoice['balance'] = $balance;
    $invoice['insurance_amount'] = (float)$invoice['insurance_amount'];
    $invoice['display_status'] = $displayStatus;
    $invoices[] = $invoice;
    if (!in_array($displayStatus, ['Draft', 'Voided'], true)) {
        $summary['billed'] += $total;
        $summary['paid'] += $paid;
        $summary['balance'] += $balance;
        $summary['insurance'] += $invoice['insurance_amount'];
        $statusCounts[strtolower($displayStatus)]++;
    }
}

$filteredInvoices = array_values(array_filter($invoices, static function (array $invoice) use ($search, $selectedStatus): bool {
    if ($selectedStatus !== 'all' && strtolower($invoice['display_status']) !== $selectedStatus) {
        return false;
    }
    if ($search === '') {
        return true;
    }
    return stripos(implode(' ', [
        $invoice['invoice_number'],
        $invoice['services'],
        $invoice['issued_at'],
        $invoice['display_status']
    ]), $search) !== false;
}));

$methodNames = [
    'cash' => 'Cash',
    'card' => 'Card',
    'bank_transfer' => 'Bank transfer',
    'insurance' => 'Insurance',
    'other' => 'Other'
];
$methodsStmt = $pdo->prepare(
    "SELECT p.payment_method, COUNT(*) AS payment_count, SUM(p.amount) AS amount, MAX(p.paid_at) AS last_paid
     FROM payments p
     JOIN invoices i ON i.id = p.invoice_id
     WHERE i.patient_id = ? AND p.status = 'completed'
     GROUP BY p.payment_method
     ORDER BY last_paid DESC"
);
$methodsStmt->execute([$patientId]);
$paymentMethods = $methodsStmt->fetchAll();

$monthLabels = [];
$monthTotals = [];
$chartStart = new DateTimeImmutable('first day of this month');
for ($offset = 5; $offset >= 0; $offset--) {
    $month = $chartStart->modify('-' . $offset . ' months');
    $key = $month->format('Y-m');
    $monthLabels[$key] = $month->format('M');
    $monthTotals[$key] = 0.0;
}
$chartStartDate = $chartStart->modify('-5 months')->format('Y-m-01 00:00:00');
$historyStmt = $pdo->prepare(
    "SELECT DATE_FORMAT(p.paid_at, '%Y-%m') AS payment_month, SUM(p.amount) AS amount
     FROM payments p
     JOIN invoices i ON i.id = p.invoice_id
     WHERE i.patient_id = ? AND p.status = 'completed' AND p.paid_at >= ?
     GROUP BY DATE_FORMAT(p.paid_at, '%Y-%m')"
);
$historyStmt->execute([$patientId, $chartStartDate]);
foreach ($historyStmt->fetchAll() as $month) {
    if (isset($monthTotals[$month['payment_month']])) {
        $monthTotals[$month['payment_month']] = (float)$month['amount'];
    }
}
$chartMax = max($monthTotals) ?: 0;

$export = is_string($_GET['export'] ?? null) ? $_GET['export'] : '';
if ($export === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="my-bills-and-payments.csv"');
    $output = fopen('php://output', 'wb');
    if ($output === false) {
        throw new RuntimeException('Unable to create the billing export.');
    }
    fputcsv($output, ['Invoice', 'Service', 'Date', 'Amount', 'Paid', 'Balance', 'Status']);
    foreach ($filteredInvoices as $invoice) {
        $values = [
            $invoice['invoice_number'],
            $invoice['services'],
            date('d M Y', strtotime($invoice['issued_at'])),
            number_format($invoice['total_amount'], 2, '.', ''),
            number_format($invoice['paid_amount'], 2, '.', ''),
            number_format($invoice['balance'], 2, '.', ''),
            $invoice['display_status']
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
$statuses = ['all' => 'All Bills', 'paid' => 'Paid', 'pending' => 'Pending', 'overdue' => 'Overdue'];
$filterUrl = static function (string $status) use ($search): string {
    return '?' . http_build_query(['status' => $status, 'q' => $search]);
};
$exportUrl = '?' . http_build_query(['status' => $selectedStatus, 'q' => $search, 'export' => 'csv']);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#064a9b">
  <title>Bills &amp; Payments | HMS Hospital</title>
  <link rel="stylesheet" href="dashboard-sidebar.css">
  <style>
    :root{font-family:Inter,"Segoe UI",Arial,sans-serif;color:#17243a;background:#f4f6fb;font-synthesis:none;text-rendering:optimizeLegibility;-webkit-font-smoothing:antialiased;--blue:#2874d6;--navy:#064a9b;--muted:#758196;--line:#e7ebf2;--surface:#fff;--shadow:0 4px 14px rgba(30,55,88,.07)}
    *{box-sizing:border-box}body{min-width:320px;min-height:100vh;margin:0}a{color:inherit;text-decoration:none}button,input{font:inherit}
    .app-shell{min-height:100vh;display:grid;grid-template-columns:202px minmax(0,1fr)}.main-content{min-width:0;padding:16px 18px 12px}.topbar{min-height:52px;display:flex;align-items:center;gap:12px;margin:0 2px 8px}.welcome-copy{min-width:0;flex:1}.welcome-copy h1{margin:0;color:#101b39;font-size:23px;font-weight:750;line-height:1.15}.welcome-copy p{margin:5px 0 0;color:#65738a;font-size:12px}.topbar-actions{display:flex;align-items:center;gap:9px;color:#49566b}.topbar-button{position:relative;width:32px;height:32px;display:grid;place-items:center;border:0;border-radius:7px;color:#34445c;background:transparent}.topbar-button svg{width:18px;height:18px}.notification-count{position:absolute;top:-1px;right:-2px;min-width:15px;height:15px;display:grid;place-items:center;padding:0 3px;border:1px solid #fff;border-radius:50%;color:#fff;background:#e34850;font-size:9px}.date-time{font-size:10px;white-space:nowrap}.menu-toggle{display:none}
    .page-intro{margin:0 2px 13px;color:#68758a;font-size:12px}.billing-toolbar{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:10px;margin-bottom:13px}.search-box{height:40px;display:flex;align-items:center;gap:9px;padding:0 12px;border:1px solid #dfe5ee;border-radius:22px;background:#fff}.search-box svg{width:17px;height:17px;color:#586980}.search-box input{width:100%;height:36px;border:0;outline:0;background:transparent;color:inherit;font-size:11px}.primary-button{min-height:40px;display:inline-flex;align-items:center;justify-content:center;gap:7px;padding:0 14px;border:0;border-radius:8px;color:#fff;background:#1262c6;font-size:11px;font-weight:700;cursor:pointer}.primary-button:hover{background:#084fa7}.primary-button svg{width:16px;height:16px}
    .summary-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin-bottom:14px}.summary-card{min-height:97px;display:flex;align-items:center;gap:11px;padding:13px;border:1px solid #e6ebf2;border-radius:10px;box-shadow:var(--shadow)}.summary-card.billed{background:#e8f1ff}.summary-card.paid{background:#e4f7ed}.summary-card.balance{background:#fff0df}.summary-card.insurance{background:#e1f6f8}.summary-icon{width:39px;height:39px;flex:0 0 39px;display:grid;place-items:center;border-radius:50%;color:#1763bb;background:rgba(255,255,255,.62)}.summary-icon svg{width:21px;height:21px}.summary-card.paid .summary-icon{color:#168367}.summary-card.balance .summary-icon{color:#d27826}.summary-card.insurance .summary-icon{color:#1687a0}.summary-info{min-width:0}.summary-info h2{margin:0;color:#33435b;font-size:10px;font-weight:600}.summary-value{margin-top:5px;color:#182842;font-size:17px;font-weight:750;white-space:nowrap}.summary-card.balance .summary-value{color:#a75317}.summary-note{display:block;margin-top:3px;color:#68758a;font-size:9px}
    .filter-tabs{display:flex;justify-content:center;gap:9px;margin:0 0 13px}.filter-tabs a{min-width:100px;padding:9px 16px;border:1px solid #dce3ed;border-radius:8px;color:#4f5c70;background:#fff;font-size:10px;font-weight:650;text-align:center}.filter-tabs a.active{border-color:#1262c6;color:#fff;background:#1262c6}
    .content-grid{display:grid;grid-template-columns:minmax(0,1.35fr) minmax(270px,.9fr);align-items:start;gap:12px}.right-column{display:grid;gap:12px}.panel{min-width:0;border:1px solid var(--line);border-radius:11px;background:var(--surface);box-shadow:var(--shadow)}.panel-header{min-height:48px;display:flex;align-items:center;justify-content:space-between;gap:10px;padding:10px 13px;border-bottom:1px solid #edf0f5}.panel-header h2{margin:0;color:#1f2c42;font-size:13px}.panel-meta{color:#7a8798;font-size:9px}.table-wrap{overflow:auto}table{width:100%;border-collapse:collapse;text-align:left}th{padding:10px 8px;color:#58667a;background:#f7f9fc;font-size:9px;font-weight:700;text-transform:uppercase;white-space:nowrap}td{padding:11px 8px;border-top:1px solid #edf0f4;color:#344158;font-size:10px;vertical-align:middle}tbody tr:hover{background:#fafcff}.invoice-number{min-width:95px;color:#1858a4;font-weight:700;white-space:nowrap}.service-cell{min-width:120px;max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.date-cell{min-width:75px;white-space:nowrap}.amount-cell{white-space:nowrap;font-weight:650}.status-pill{display:inline-flex;padding:4px 8px;border-radius:14px;color:#2669b5;background:#e9f2ff;font-size:9px;font-weight:650;white-space:nowrap}.status-pill.paid{color:#19815c;background:#e5f6ed}.status-pill.overdue,.status-pill.voided{color:#b24752;background:#fff0f0}.contact-link{display:inline-flex;padding:6px 8px;border-radius:6px;color:#fff;background:#1262c6;font-size:9px;font-weight:650;white-space:nowrap}.empty-state{padding:22px 10px;color:#7a8798;font-size:10px;text-align:center}
    .side-panel{padding:13px}.section-heading{margin:0;color:#1f2c42;font-size:13px}.section-subtitle{margin:4px 0 8px;color:#7a8798;font-size:9px}.method-row{display:grid;grid-template-columns:29px minmax(0,1fr) auto;align-items:center;gap:8px;padding:9px 0;border-bottom:1px solid #edf0f4}.method-row:last-child{border-bottom:0}.method-icon{width:28px;height:28px;display:grid;place-items:center;border-radius:8px;color:#238267;background:#e7f6ef}.method-icon svg{width:15px;height:15px}.method-copy strong{display:block;color:#344158;font-size:10px}.method-copy span{display:block;margin-top:3px;color:#758196;font-size:9px}.method-amount{color:#344158;font-size:9px;font-weight:650;white-space:nowrap}.chart-area{height:150px;display:flex;align-items:flex-end;justify-content:space-around;gap:9px;padding:17px 7px 0;border-bottom:1px solid #dfe5ed}.chart-column{height:100%;min-width:0;flex:1;display:flex;flex-direction:column;align-items:center;justify-content:flex-end;gap:5px}.chart-value{color:#718096;font-size:8px;white-space:nowrap}.chart-bar{width:min(28px,70%);min-height:3px;border-radius:4px 4px 0 0;background:#83b6e4}.chart-month{padding-bottom:6px;color:#65738a;font-size:9px}.chart-empty{margin:25px 0;color:#7a8798;font-size:10px;text-align:center}.subnote{margin:10px 0 0;color:#8590a0;font-size:9px;line-height:1.5}.footer{padding:14px 0 3px;color:#8994a4;font-size:9px;text-align:center}
    @media(max-width:980px){.summary-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.content-grid{grid-template-columns:minmax(0,1fr) 270px}}
    @media(max-width:760px){.app-shell{display:block}.main-content{padding:12px 10px}.menu-toggle{display:grid;flex:0 0 auto}.topbar{gap:7px}.welcome-copy h1{font-size:18px}.welcome-copy p{font-size:10px}.topbar-actions{margin-left:auto;gap:3px}.date-time{display:none}.content-grid{grid-template-columns:1fr}}
    @media(max-width:500px){.main-content{padding:10px 8px}.welcome-copy h1{font-size:16px}.summary-grid{gap:7px}.summary-card{min-height:82px;padding:9px;gap:7px}.summary-icon{width:31px;height:31px;flex-basis:31px}.summary-icon svg{width:17px;height:17px}.summary-value{font-size:14px}.filter-tabs{gap:5px}.filter-tabs a{min-width:0;flex:1;padding:8px 7px;font-size:9px}.billing-toolbar{grid-template-columns:minmax(0,1fr) auto}.primary-button{padding:0 10px;font-size:10px}}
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
        <li><a class="nav-link" href="patient-medical-records.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 3h10l4 4v14H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z" stroke="currentColor" stroke-width="2"/><path d="M14 3v5h5M8 13h8m-8 4h8" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Medical Records</span></a></li>
        <li><a class="nav-link active" href="patient-billing.php" aria-current="page"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="6" width="18" height="14" rx="2" stroke="currentColor" stroke-width="2"/><path d="M3 10h18m-9 4h4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Bills &amp; Payments</span></a></li>
        <li><a class="nav-link" href="patient-lab-results.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 3h6m-5 0v7l-6 10a1 1 0 0 0 1 1h14a1 1 0 0 0-1-1l-6-10V3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Lab Results</span></a></li>
        <li><a class="nav-link" href="messages.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 5h16v12H9l-5 4V5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 10h8m-8 4h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Messages</span><?php if ($unreadMessages > 0): ?><span class="nav-count"><?= number_format($unreadMessages) ?></span><?php endif; ?></a></li>
        <li><a class="nav-link" href="patient-profile-settings.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/><path d="m19 15 2 1-2 4-2-1-2 1v2h-5v-2l-2-1-2 1-2-4 2-1v-2l-2-1 2-4 2 1 2-1V6h5v2l2 1 2-1 2 4-2 1v2Z" stroke="currentColor" stroke-width="1.5"/></svg><span class="nav-label">Profile Settings</span></a></li>
      </ul></nav>
      <div class="sidebar-bottom"><a class="nav-link" href="logout.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5m5-4 4-4-4-4m4 4H9" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Logout</span></a></div>
    </aside>
    <button class="sidebar-backdrop" id="sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>
    <main class="main-content">
      <header class="topbar"><button class="topbar-button menu-toggle" id="menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false" aria-controls="sidebar"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button><div class="welcome-copy"><h1>BILLS &amp; PAYMENTS</h1><p>Welcome back, <?= $h($patientName) ?> 👋</p></div><div class="topbar-actions"><a class="topbar-button" href="messages.php" aria-label="<?= number_format($unreadMessages) ?> unread messages"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9m-8 12h4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg><?php if ($unreadMessages > 0): ?><span class="notification-count"><?= number_format($unreadMessages) ?></span><?php endif; ?></a><time class="date-time" datetime="<?= date('c') ?>"><?= date('d M Y | h:i A') ?></time></div></header>
      <p class="page-intro">Review your invoices, payments and outstanding balances.</p>
      <form class="billing-toolbar" method="get" role="search"><label class="search-box"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="11" cy="11" r="6" stroke="currentColor" stroke-width="2"/><path d="m16 16 4 4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><input type="search" name="q" value="<?= $h($search) ?>" placeholder="Search bills by invoice, service, or date..." aria-label="Search bills"><input type="hidden" name="status" value="<?= $h($selectedStatus) ?>"></label><a class="primary-button" href="<?= $h($exportUrl) ?>"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M4 17v4h16v-4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>Download</a></form>
      <section class="summary-grid" aria-label="Billing summary">
        <article class="summary-card billed"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="6" width="18" height="13" rx="2" stroke="currentColor" stroke-width="2"/><path d="M3 10h18M8 15h2m4 0h3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-info"><h2>Total Billed</h2><div class="summary-value"><?= $h($money($summary['billed'])) ?></div></div></article>
        <article class="summary-card paid"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="4" y="4" width="16" height="16" rx="3" stroke="currentColor" stroke-width="2"/><path d="m8 12 3 3 5-6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="summary-info"><h2>Total Paid</h2><div class="summary-value"><?= $h($money($summary['paid'])) ?></div></div></article>
        <article class="summary-card balance"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3 2.8 19h18.4L12 3Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M12 9v4m0 3h.01" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-info"><h2>Outstanding Balance</h2><div class="summary-value"><?= $h($money($summary['balance'])) ?></div><?php if ($summary['balance'] > 0): ?><span class="summary-note"><?= number_format($statusCounts['overdue']) ?> overdue invoice<?= $statusCounts['overdue'] === 1 ? '' : 's' ?></span><?php endif; ?></div></article>
        <article class="summary-card insurance"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3 20 6v5c0 5-3.1 8-8 10-4.9-2-8-5-8-10V6l8-3Z" stroke="currentColor" stroke-width="2"/><path d="m8.5 12 2.2 2.2 4.8-5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="summary-info"><h2>Insurance Paid</h2><div class="summary-value"><?= $h($money($summary['insurance'])) ?></div></div></article>
      </section>
      <nav class="filter-tabs" aria-label="Filter invoices"><?php foreach ($statuses as $status => $label): ?><a class="<?= $selectedStatus === $status ? 'active' : '' ?>" href="<?= $h($filterUrl($status)) ?>" <?= $selectedStatus === $status ? 'aria-current="page"' : '' ?>><?= $h($label) ?></a><?php endforeach; ?></nav>
      <div class="content-grid">
        <section class="panel" aria-labelledby="bills-heading"><header class="panel-header"><h2 id="bills-heading">Bills</h2><span class="panel-meta"><?= number_format(count($filteredInvoices)) ?> invoice<?= count($filteredInvoices) === 1 ? '' : 's' ?></span></header>
          <div class="table-wrap"><table><thead><tr><th>Invoice</th><th>Service</th><th>Date</th><th>Amount</th><th>Action</th></tr></thead><tbody>
            <?php if (!$filteredInvoices): ?><tr><td class="empty-state" colspan="5"><?= $search !== '' || $selectedStatus !== 'all' ? 'No bills match this search or filter.' : 'No bills are available yet.' ?></td></tr>
            <?php else: foreach ($filteredInvoices as $invoice): $statusClass = strtolower(str_replace(' ', '-', $invoice['display_status'])); ?>
              <tr><td class="invoice-number"><?= $h($invoice['invoice_number']) ?><br><span class="status-pill <?= $h($statusClass) ?>"><?= $h($invoice['display_status']) ?></span></td><td class="service-cell" title="<?= $h($invoice['services'] ?: 'Service not specified') ?>"><?= $h($invoice['services'] ?: 'Service not specified') ?></td><td class="date-cell"><?= $h(date('d M Y', strtotime($invoice['issued_at']))) ?></td><td class="amount-cell"><?= $h($money($invoice['total_amount'])) ?><?php if ($invoice['balance'] > 0): ?><span class="summary-note">Due <?= $h($money($invoice['balance'])) ?></span><?php endif; ?></td><td><?php if ($invoice['balance'] > 0 && !in_array($invoice['display_status'], ['Draft', 'Voided'], true)): ?><a class="contact-link" href="messages.php">Contact Billing</a><?php else: ?><span class="panel-meta">—</span><?php endif; ?></td></tr>
            <?php endforeach; endif; ?>
          </tbody></table></div>
          <p class="subnote" style="padding:0 13px 10px">Online payment is not available here. Contact the care team to arrange payment; your balance changes after a payment is recorded.</p>
        </section>
        <div class="right-column">
          <section class="panel side-panel" aria-labelledby="methods-heading"><h2 class="section-heading" id="methods-heading">Recorded Payment Methods</h2><p class="section-subtitle">Methods used for completed payments</p>
            <?php if (!$paymentMethods): ?><div class="empty-state">No completed payments recorded yet.</div>
            <?php else: foreach ($paymentMethods as $method): ?>
              <article class="method-row"><span class="method-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><rect x="3" y="5" width="18" height="14" rx="2" stroke="currentColor" stroke-width="2"/><path d="M3 10h18m-13 5h3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="method-copy"><strong><?= $h($methodNames[$method['payment_method']] ?? ucfirst((string)$method['payment_method'])) ?></strong><span><?= number_format((int)$method['payment_count']) ?> payment<?= (int)$method['payment_count'] === 1 ? '' : 's' ?> · Last <?= $h(date('d M Y', strtotime($method['last_paid']))) ?></span></div><span class="method-amount"><?= $h($money($method['amount'])) ?></span></article>
            <?php endforeach; endif; ?>
          </section>
          <section class="panel side-panel" aria-labelledby="history-heading"><h2 class="section-heading" id="history-heading">Payment History</h2><p class="section-subtitle">Completed payments · Last 6 months</p>
            <?php if ($chartMax <= 0): ?><p class="chart-empty">No completed payments in this period.</p>
            <?php else: ?><div class="chart-area" role="img" aria-label="Completed payment totals for the last six months"><?php foreach ($monthTotals as $key => $amount): $barHeight = $chartMax > 0 ? max($amount > 0 ? 8 : 3, (int)round($amount / $chartMax * 100)) : 3; ?><div class="chart-column"><span class="chart-value"><?= $amount > 0 ? $h(number_format($amount / 1000, 1)) . 'k' : '' ?></span><span class="chart-bar" style="height:<?= $barHeight ?>%"></span><span class="chart-month"><?= $h($monthLabels[$key]) ?></span></div><?php endforeach; ?></div><?php endif; ?>
          </section>
        </div>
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
