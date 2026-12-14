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

function labUrl($page, $search, $type, $status) {
    return '?' . http_build_query(['page' => $page, 'search' => $search, 'type' => $type, 'status' => $status]);
}

$testTypes = ['Blood Test', 'Urine Test', 'X-Ray', 'MRI', 'Malaria Test', 'Other'];
$statuses = ['Pending', 'In Progress', 'Completed', 'Cancelled'];
$priorities = ['Normal', 'Urgent'];
$patientOptions = $pdo->query('SELECT id, full_name FROM patients ORDER BY full_name')->fetchAll();
$technicians = $pdo->query(
    "SELECT DISTINCT u.full_name, COALESCE(NULLIF(s.specialty, ''), NULLIF(s.job_title, ''), d.name) AS work_area
     FROM staff s JOIN users u ON u.id = s.user_id
     LEFT JOIN departments d ON d.id = s.department_id
     WHERE s.status = 'Active' AND (
         LOWER(COALESCE(s.specialty, '')) LIKE '%lab%'
         OR LOWER(COALESCE(s.job_title, '')) LIKE '%lab%'
         OR LOWER(COALESCE(d.name, '')) LIKE '%lab%'
     )
     ORDER BY u.full_name"
)->fetchAll();

if (empty($_SESSION['laboratory_csrf'])) {
    $_SESSION['laboratory_csrf'] = bin2hex(random_bytes(32));
}
$message = $_SESSION['laboratory_flash'] ?? '';
$messageType = $_SESSION['laboratory_flash_type'] ?? 'success';
unset($_SESSION['laboratory_flash'], $_SESSION['laboratory_flash_type']);
$search = is_string($_GET['search'] ?? null) ? trim($_GET['search']) : '';
$selectedType = is_string($_GET['type'] ?? null) ? trim($_GET['type']) : '';
$selectedStatus = is_string($_GET['status'] ?? null) ? trim($_GET['status']) : '';
if (!in_array($selectedType, $testTypes, true)) {
    $selectedType = '';
}
if (!in_array($selectedStatus, $statuses, true)) {
    $selectedStatus = '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (!is_string($token) || !hash_equals($_SESSION['laboratory_csrf'], $token)) {
        $message = 'Your form session expired. Please try again.';
        $messageType = 'error';
    } elseif ($action === 'create_test') {
        $patientIdRaw = $_POST['patient_id'] ?? '';
        $patientId = $patientIdRaw === '' ? null : (is_string($patientIdRaw) ? filter_var($patientIdRaw, FILTER_VALIDATE_INT) : false);
        $patientName = is_string($_POST['patient_name'] ?? null) ? trim($_POST['patient_name']) : '';
        $doctorName = is_string($_POST['doctor_name'] ?? null) ? trim($_POST['doctor_name']) : '';
        $testType = is_string($_POST['test_type'] ?? null) ? trim($_POST['test_type']) : '';
        $testDate = is_string($_POST['test_date'] ?? null) ? trim($_POST['test_date']) : '';
        $priority = is_string($_POST['priority'] ?? null) ? trim($_POST['priority']) : '';
        $technician = is_string($_POST['assigned_technician'] ?? null) ? trim($_POST['assigned_technician']) : '';
        $validTestDate = DateTimeImmutable::createFromFormat('!Y-m-d', $testDate);
        $dateErrors = DateTimeImmutable::getLastErrors();
        $testDateValid = $validTestDate && (!$dateErrors || (!$dateErrors['warning_count'] && !$dateErrors['error_count']))
            && $validTestDate->format('Y-m-d') === $testDate;
        if ($patientId === false || ($patientId !== null && $patientId < 1)
            || $patientName === '' || strlen($patientName) > 150 || strlen($doctorName) > 150
            || !in_array($testType, $testTypes, true) || !$testDateValid
            || !in_array($priority, $priorities, true) || strlen($technician) > 150) {
            $message = 'Check the patient, test details, date, and priority.';
            $messageType = 'error';
        } else {
            try {
                if ($patientId !== null) {
                    $patientStmt = $pdo->prepare('SELECT full_name FROM patients WHERE id = ?');
                    $patientStmt->execute([$patientId]);
                    $storedPatientName = $patientStmt->fetchColumn();
                    if ($storedPatientName === false) {
                        throw new InvalidArgumentException('The selected patient is no longer available.');
                    }
                    $patientName = $storedPatientName;
                }
                $stmt = $pdo->prepare(
                    'INSERT INTO laboratory_tests (patient_id, patient_name, doctor_name, test_type, test_date, priority, assigned_technician, created_by)
                     VALUES (?, ?, NULLIF(?, \'\'), ?, ?, ?, NULLIF(?, \'\'), ?)'
                );
                $stmt->execute([
                    $patientId,
                    $patientName,
                    $doctorName,
                    $testType,
                    $testDate,
                    $priority,
                    $technician,
                    $_SESSION['user_id']
                ]);
                $_SESSION['laboratory_flash'] = 'Laboratory test request created.';
                $_SESSION['laboratory_flash_type'] = 'success';
                header('Location: ' . labUrl(1, $search, $selectedType, $selectedStatus));
                exit;
            } catch (InvalidArgumentException $e) {
                $message = $e->getMessage();
                $messageType = 'error';
            } catch (PDOException $e) {
                error_log('Laboratory test creation failed: ' . $e->getMessage());
                $message = 'Could not create the laboratory request. Please try again.';
                $messageType = 'error';
            }
        }
    } elseif ($action === 'save_result') {
        $testId = is_string($_POST['test_id'] ?? null) ? filter_var($_POST['test_id'], FILTER_VALIDATE_INT) : false;
        $status = is_string($_POST['status'] ?? null) ? trim($_POST['status']) : '';
        $result = is_string($_POST['result'] ?? null) ? trim($_POST['result']) : '';
        if ($testId === false || $testId < 1 || !in_array($status, $statuses, true) || strlen($result) > 10000) {
            $message = 'Check the result and test status.';
            $messageType = 'error';
        } else {
            try {
                $stmt = $pdo->prepare('UPDATE laboratory_tests SET status = ?, result = NULLIF(?, \'\') WHERE id = ?');
                $stmt->execute([$status, $result, $testId]);
                if ($stmt->rowCount() === 0) {
                    $existsStmt = $pdo->prepare('SELECT id FROM laboratory_tests WHERE id = ?');
                    $existsStmt->execute([$testId]);
                    if (!$existsStmt->fetchColumn()) {
                        throw new InvalidArgumentException('This test request no longer exists.');
                    }
                }
                $_SESSION['laboratory_flash'] = 'Laboratory test updated.';
                $_SESSION['laboratory_flash_type'] = 'success';
                header('Location: ' . labUrl(max(1, (int)($_GET['page'] ?? 1)), $search, $selectedType, $selectedStatus));
                exit;
            } catch (InvalidArgumentException $e) {
                $message = $e->getMessage();
                $messageType = 'error';
            } catch (PDOException $e) {
                error_log('Laboratory result update failed: ' . $e->getMessage());
                $message = 'Could not update this test. Please try again.';
                $messageType = 'error';
            }
        }
    }
}

$totals = $pdo->query(
    "SELECT COUNT(*) AS total,
        SUM(test_date = CURDATE()) AS today,
        SUM(status = 'Completed') AS completed,
        SUM(status = 'Pending') AS pending,
        SUM(status = 'In Progress') AS in_progress
     FROM laboratory_tests"
)->fetch();
$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(patient_name LIKE ? OR doctor_name LIKE ? OR test_type LIKE ? OR CAST(id AS CHAR) LIKE ? OR CONCAT(\'LAB-\', LPAD(id, 3, \'0\')) LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like);
}
if ($selectedType !== '') {
    $where[] = 'test_type = ?';
    $params[] = $selectedType;
}
if ($selectedStatus !== '') {
    $where[] = 'status = ?';
    $params[] = $selectedStatus;
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$countStmt = $pdo->prepare('SELECT COUNT(*) FROM laboratory_tests' . $whereSql);
$countStmt->execute($params);
$rowCount = (int)$countStmt->fetchColumn();
$perPage = 8;
$pageCount = max(1, (int)ceil($rowCount / $perPage));
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT);
$page = $page !== false && $page > 0 ? min($page, $pageCount) : 1;
$listStmt = $pdo->prepare(
    'SELECT * FROM laboratory_tests' . $whereSql . ' ORDER BY test_date DESC, id DESC LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage)
);
$listStmt->execute($params);
$tests = $listStmt->fetchAll();
$typesInUse = $pdo->query('SELECT DISTINCT test_type FROM laboratory_tests ORDER BY test_type')->fetchAll(PDO::FETCH_COLUMN);
$adminName = $_SESSION['user_name'] ?? 'Admin User';
$adminInitials = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $adminName), 0, 2));
if ($adminInitials === '') {
    $adminInitials = 'AU';
}
$viewTest = null;
if (isset($_GET['view']) && filter_var($_GET['view'], FILTER_VALIDATE_INT)) {
    $viewStmt = $pdo->prepare('SELECT * FROM laboratory_tests WHERE id = ?');
    $viewStmt->execute([(int)$_GET['view']]);
    $viewTest = $viewStmt->fetch() ?: null;
}
$autoOpenRequest = isset($_GET['add']) && $_GET['add'] === '1';
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="theme-color" content="#101a3c">
  <title>Laboratory | HMS Hospital</title>
  <style>
    :root{font-family:Inter,"Segoe UI",Arial,sans-serif;color:#17243a;background:#f3f5fa;font-synthesis:none;text-rendering:optimizeLegibility;-webkit-font-smoothing:antialiased;--navy:#101a3c;--blue:#2768cc;--line:#e6eaf1;--shadow:0 4px 13px rgba(24,38,66,.08)}
    *{box-sizing:border-box}body{min-width:320px;min-height:100vh;margin:0}button,input,select,textarea{font:inherit}a{color:inherit}.app-shell{min-height:100vh;display:grid;grid-template-columns:180px minmax(0,1fr)}
    .sidebar{position:sticky;top:0;height:100vh;display:flex;flex-direction:column;padding:17px 10px;color:#fff;background:linear-gradient(180deg,#121c40,#0c1737 72%,#101a3c)}.brand{display:flex;align-items:center;gap:7px;padding:0 4px;color:#fff;text-decoration:none}.brand-mark{width:37px;height:40px;display:grid;place-items:center}.brand-mark svg{width:36px;height:36px}.brand-name{display:block;font-size:23px;font-weight:730;line-height:1}.brand-caption{display:block;margin-top:3px;font-size:8px;white-space:nowrap}.profile{display:flex;align-items:center;gap:9px;margin:20px 2px;padding:0 4px}.avatar{width:40px;height:40px;display:grid;place-items:center;border-radius:50%;color:#fff;background:#e58a42;font-size:12px;font-weight:700}.profile h2{margin:0 0 3px;font-size:12px}.profile p{margin:0;color:#aab8d5;font-size:10px}.nav-list{display:grid;gap:3px;margin:0;padding:0;list-style:none}.nav-link{min-height:35px;display:flex;align-items:center;gap:9px;padding:0 9px;border-radius:7px;color:#e0e6f4;font-size:10px;text-decoration:none}.nav-link:hover{color:#fff;background:rgba(255,255,255,.09)}.nav-link.active{color:#fff;background:#f07830;box-shadow:0 5px 14px rgba(240,120,48,.22)}.nav-link svg{width:17px;height:17px;flex:0 0 auto}.sidebar-bottom{margin-top:auto;padding-top:10px}.sidebar-divider{height:1px;margin:0 6px 8px;background:rgba(255,255,255,.17)}
    .main{min-width:0;padding:19px 24px 12px}.topbar{min-height:47px;display:flex;align-items:center;justify-content:space-between;gap:14px;margin-bottom:15px}.page-title h1{margin:0;color:#121d43;font-size:27px;font-weight:760;letter-spacing:-.6px}.page-title p{margin:3px 0 0;color:#59657b;font-size:12px}.top-actions{display:flex;align-items:center;gap:12px}.top-search{position:relative}.top-search svg{position:absolute;top:50%;left:10px;width:17px;height:17px;color:#34435d;transform:translateY(-50%);pointer-events:none}.top-search input{width:195px;height:35px;padding:0 10px 0 34px;border:1px solid #dfe4eb;border-radius:8px;outline:none;background:#fff;font-size:10px}.top-date{color:#48546a;font-size:10px;white-space:nowrap}
    .summary-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:15px}.summary-card{min-height:105px;padding:13px;border:1px solid #edf0f5;border-radius:10px;background:#fff;box-shadow:var(--shadow)}.summary-label{display:flex;align-items:center;gap:8px;color:#38445a;font-size:10px}.summary-icon{width:28px;height:28px;display:grid;place-items:center;border-radius:50%;color:#2670cc;background:#e6effc;font-size:15px}.summary-card.done .summary-icon{color:#13885d;background:#e1f4e9}.summary-card.pending .summary-icon{color:#cf9225;background:#fff2d6}.summary-card.progress .summary-icon{color:#2870c8;background:#e5efff}.summary-number{margin-top:5px;color:#111c40;font-size:29px;font-weight:760;line-height:1}.summary-note{display:block;margin-top:5px;color:#738097;font-size:8px}
    .toolbar{display:flex;align-items:center;gap:9px;margin-bottom:13px;padding:9px;border:1px solid #edf0f5;border-radius:9px;background:#fff;box-shadow:var(--shadow)}.filters{min-width:0;flex:1;display:flex;gap:8px}.search-field{position:relative;min-width:140px;flex:1}.search-field svg{position:absolute;top:50%;left:10px;width:17px;height:17px;color:#4f5c70;transform:translateY(-50%);pointer-events:none}.filters input,.filters select{height:36px;padding:0 9px;border:1px solid #d8dee8;border-radius:7px;outline:none;color:#343e53;background:#fff;font-size:10px}.filters input{width:100%;padding-left:33px}.filters select{min-width:140px}.primary-button{min-height:36px;display:inline-flex;align-items:center;justify-content:center;gap:7px;padding:0 13px;border:0;border-radius:7px;color:#fff;background:#2e67c8;font-size:10px;font-weight:680;cursor:pointer}.primary-button:hover{background:#2158b5}.primary-button svg{width:16px;height:16px}
    .content-grid{display:grid;grid-template-columns:minmax(0,1fr) 220px;align-items:start;gap:12px}.panel{min-width:0;overflow:hidden;border:1px solid #edf0f5;border-radius:10px;background:#fff;box-shadow:var(--shadow)}.table-wrap{width:100%;overflow-x:auto}table{width:100%;border-collapse:collapse;text-align:left}thead{background:#f8f9fb}th{padding:10px 8px;color:#4e596d;font-size:9px;font-weight:650;white-space:nowrap}td{padding:10px 8px;border-bottom:1px solid #edf0f4;color:#344258;font-size:9px;white-space:nowrap}tbody tr:last-child td{border-bottom:0}.test-id{color:#34445c;font-weight:700}.patient-name{color:#27334b;font-weight:650}.test-type{display:inline-flex;align-items:center;gap:5px}.test-icon{color:#d15357;font-size:14px}.badge{display:inline-flex;align-items:center;padding:4px 7px;border-radius:6px;font-size:8px;font-weight:700}.badge.completed{color:#18784d;background:#e1f3e7}.badge.pending{color:#9e6817;background:#fff0d4}.badge.progress{color:#205cae;background:#e5efff}.badge.cancelled{color:#687386;background:#edf0f4}.badge.urgent{color:#fff;background:#de6239}.badge.normal{color:#4b617c;background:#edf1f7}.table-button{min-height:25px;padding:0 7px;border:1px solid #9aacc8;border-radius:5px;color:#254a7b;background:#fff;font-size:8px;font-weight:650;cursor:pointer;text-decoration:none}.table-button:hover{border-color:#2e67c8;color:#2e67c8}.empty-state{padding:34px 12px;color:#78859a;font-size:10px;text-align:center}.table-footer{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:10px 12px;color:#657187;font-size:9px}.pagination{display:flex;gap:4px}.page-link{min-width:26px;height:26px;display:grid;place-items:center;padding:0 6px;border:1px solid #dce2eb;border-radius:6px;color:#344258;background:#fff;font-size:9px;text-decoration:none}.page-link.current{border-color:#2e67c8;color:#fff;background:#2e67c8}
    .technicians{padding:12px}.technicians h2{margin:0;color:#17243a;font-size:13px}.technicians .subhead{margin:4px 0 12px;color:#26875b;font-size:9px}.tech-list{display:grid;gap:12px;margin:0;padding:0;list-style:none}.tech{display:grid;grid-template-columns:29px 1fr;align-items:center;gap:8px}.tech-avatar{width:28px;height:28px;display:grid;place-items:center;border-radius:50%;color:#fff;background:#317bb3;font-size:9px;font-weight:700}.tech:nth-child(3n+2) .tech-avatar{background:#804cb1}.tech:nth-child(3n) .tech-avatar{background:#dc773e}.tech strong{display:block;color:#29364d;font-size:9px}.tech span{display:block;margin-top:3px;color:#778398;font-size:8px}.tech-empty{color:#778398;font-size:9px;line-height:1.5}.flash{margin:0 0 10px;padding:9px 11px;border-radius:7px;color:#21734f;background:#e5f5ec;font-size:10px}.flash.error{color:#a1323e;background:#fff0f1}.footer{padding:12px 0 0;color:#8994a4;font-size:9px;text-align:center}
    .modal-backdrop{position:fixed;z-index:60;inset:0;display:grid;place-items:center;padding:16px;background:rgba(12,22,44,.48)}.modal-backdrop[hidden]{display:none}.modal{width:min(560px,100%);max-height:calc(100vh - 32px);overflow-y:auto;border-radius:11px;background:#fff;box-shadow:0 18px 50px rgba(20,40,70,.24)}.modal-header{display:flex;align-items:center;justify-content:space-between;padding:14px 16px;border-bottom:1px solid var(--line)}.modal-header h2{margin:0;color:#17243a;font-size:15px}.close-button{width:29px;height:29px;border:0;border-radius:6px;color:#657187;background:#f1f4f8;font-size:18px;cursor:pointer}.form-grid{display:grid;grid-template-columns:1fr 1fr;gap:10px;padding:16px}.field{display:grid;gap:5px}.field.full{grid-column:1/-1}.field label{color:#4b5870;font-size:9px;font-weight:700}.field input,.field select,.field textarea{width:100%;min-height:35px;padding:7px 8px;border:1px solid #dfe6ef;border-radius:6px;color:#263248;background:#fff;font-size:10px}.date-input{position:relative}.date-input input{padding-left:28px}.date-input .date-icon{position:absolute;left:9px;top:50%;transform:translateY(-50%);width:14px;height:14px;color:#64748b;pointer-events:none}.field textarea{min-height:120px;resize:vertical}.form-actions{grid-column:1/-1;display:flex;justify-content:flex-end;gap:8px;padding-top:3px}.secondary-button{min-height:33px;padding:0 11px;border:1px solid #dfe6ef;border-radius:6px;color:#59677b;background:#fff;font-size:9px;font-weight:650;cursor:pointer}.mobile-toggle,.sidebar-backdrop{display:none}
    @media(max-width:1100px){.main{padding-right:14px;padding-left:14px}.content-grid{grid-template-columns:minmax(0,1fr) 200px}.summary-grid{gap:8px}.summary-card{padding:11px}.filters select{min-width:120px}}
    @media(max-width:900px){.content-grid{grid-template-columns:minmax(0,1fr)}.technicians{display:grid;grid-template-columns:1fr 2fr;gap:10px}.tech-list{grid-template-columns:repeat(2,minmax(0,1fr))}}
    @media(max-width:760px){.app-shell{display:block}.sidebar{position:fixed;z-index:40;left:0;top:0;width:255px;transform:translateX(-105%);transition:transform .2s ease}.sidebar.open{transform:translateX(0)}.sidebar-backdrop{position:fixed;z-index:30;inset:0;display:block;border:0;background:rgba(12,27,46,.42)}.sidebar-backdrop[hidden]{display:none}.main{padding:12px 10px}.topbar{justify-content:flex-start;gap:7px}.mobile-toggle{display:grid;flex:0 0 auto;width:30px;height:30px;place-items:center;border:0;border-radius:6px;color:#34445c;background:transparent}.mobile-toggle svg{width:19px;height:19px}.page-title{flex:1;min-width:0}.page-title h1{font-size:20px}.page-title p{font-size:9px}.top-actions{gap:5px}.top-search input{width:min(120px,30vw)}.summary-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:7px;margin-bottom:11px}.summary-card{min-height:80px;padding:9px}.summary-number{font-size:24px}.toolbar{align-items:stretch;flex-direction:column}.filters{flex-wrap:wrap}.search-field{flex-basis:100%}.filters select{flex:1;min-width:0}.primary-button{width:100%}.table-footer{align-items:flex-start;flex-direction:column}.pagination{align-self:flex-end}.technicians{display:block}.tech-list{grid-template-columns:1fr}}
    @media(max-width:430px){.summary-grid{grid-template-columns:1fr}.top-date{display:none}.filters select{flex-basis:100%}.form-grid{grid-template-columns:1fr}.field.full,.form-actions{grid-column:auto}}
    @media(prefers-reduced-motion:reduce){*,*::before,*::after{scroll-behavior:auto!important;transition-duration:.01ms!important}}
  </style>
    <style>
        html, body { width: 100%; }
        body { min-width: 0; min-height: 100vh; min-height: 100dvh; }
        .app-shell { width: 100%; min-height: 100vh; min-height: 100dvh; }
        .sidebar { height: 100vh; height: 100dvh; }
    </style>
    <script src="messages-nav.js" defer></script>
    <link rel="stylesheet" href="dashboard-sidebar.css">
</head>
<body>
<div class="app-shell">
  <aside class="sidebar" id="sidebar" aria-label="Administration navigation">
    <a class="brand" href="admin dashboard.php"><span class="brand-mark" aria-hidden="true"><svg viewBox="0 0 36 36" fill="none"><path d="M18 2 31 6v11c0 8.5-5.3 13.7-13 17C10.3 30.7 5 25.5 5 17V6L18 2Z" fill="currentColor"/><path d="M16 8h4v7h7v4h-7v7h-4v-7H9v-4h7V8Z" fill="#101a3c"/></svg></span><span><span class="brand-name">HMS</span><span class="brand-caption">Hospital Management System</span></span></a>
    <div class="profile"><div class="avatar" aria-hidden="true"><?= h($adminInitials) ?></div><h2><?= h($adminName) ?></h2><p>Administrator</p></div>
    <nav aria-label="Admin navigation"><ul class="nav-list">
      <li><a class="nav-link" href="admin dashboard.php">Dashboard</a></li><li><a class="nav-link" href="user management.php">Users Management</a></li><li><a class="nav-link" href="department-management.php">Departments</a></li><li><a class="nav-link" href="staff-management.php">Staff Management</a></li><li><a class="nav-link" href="patient-records.php">Patient Records</a></li><li><a class="nav-link" href="appointments.php">Appointments</a></li><li><a class="nav-link" href="billing-payments.php">Billing &amp; Payments</a></li><li><a class="nav-link" href="inventory.php">Inventory</a></li><li><a class="nav-link active" href="laboratory.php" aria-current="page">Laboratory</a></li><li><a class="nav-link" href="reports-analytics.php">Reports</a></li><li><a class="nav-link" href="system-settings.php">System Settings</a></li>
    </ul></nav>
    <div class="sidebar-bottom"><div class="sidebar-divider"></div><a class="nav-link" href="logout.php">Logout</a></div>
  </aside>
  <button class="sidebar-backdrop" id="sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>
  <main class="main">
    <header class="topbar"><button class="mobile-toggle" id="menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false" aria-controls="sidebar">☰</button><div class="page-title"><h1>Laboratory</h1><p>Welcome back, <?= h($adminName) ?></p></div><div class="top-actions"><label class="top-search"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8" stroke="currentColor" stroke-width="2"/><path d="m16 16 5 5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><input id="top-search" type="search" value="<?= h($search) ?>" placeholder="Search..." aria-label="Search laboratory tests"></label><span class="top-date"><?= h(date('j M Y')) ?></span></div></header>
    <?php if ($message !== ''): ?><div class="flash <?= $messageType === 'error' ? 'error' : '' ?>" role="status"><?= h($message) ?></div><?php endif; ?>
    <section class="summary-grid" aria-label="Laboratory test totals">
      <article class="summary-card"><div class="summary-label"><span class="summary-icon">⚗</span>Total Tests Today</div><div class="summary-number"><?= number_format((int)$totals['today']) ?></div><span class="summary-note">Requests dated today</span></article>
      <article class="summary-card done"><div class="summary-label"><span class="summary-icon">✓</span>Completed</div><div class="summary-number"><?= number_format((int)$totals['completed']) ?></div><span class="summary-note">All recorded completed tests</span></article>
      <article class="summary-card pending"><div class="summary-label"><span class="summary-icon">◷</span>Pending</div><div class="summary-number"><?= number_format((int)$totals['pending']) ?></div><span class="summary-note">Awaiting laboratory work</span></article>
      <article class="summary-card progress"><div class="summary-label"><span class="summary-icon">→</span>In Progress</div><div class="summary-number"><?= number_format((int)$totals['in_progress']) ?></div><span class="summary-note">Currently being processed</span></article>
    </section>
    <form class="toolbar" method="get" action="laboratory.php" id="filters">
      <div class="filters"><label class="search-field"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8" stroke="currentColor" stroke-width="2"/><path d="m16 16 5 5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><input type="search" name="search" value="<?= h($search) ?>" placeholder="Search test or patient..." aria-label="Search test or patient"></label>
        <select name="type" aria-label="Filter by test type"><option value="">All test types</option><?php foreach (array_unique(array_merge($testTypes, $typesInUse)) as $type): ?><option value="<?= h($type) ?>" <?= $selectedType === $type ? 'selected' : '' ?>><?= h($type) ?></option><?php endforeach; ?></select>
        <select name="status" aria-label="Filter by status"><option value="">All statuses</option><?php foreach ($statuses as $status): ?><option value="<?= h($status) ?>" <?= $selectedStatus === $status ? 'selected' : '' ?>><?= h($status) ?></option><?php endforeach; ?></select>
      </div><button class="primary-button" id="request-button" type="button">＋ New Test Request</button>
    </form>
    <section class="content-grid">
      <div class="panel"><div class="table-wrap"><table><thead><tr><th>Test ID</th><th>Patient Name</th><th>Test Type</th><th>Requested By</th><th>Date</th><th>Priority</th><th>Status</th><th>Actions</th></tr></thead><tbody>
      <?php if (!$tests): ?><tr><td class="empty-state" colspan="8"><?= $search !== '' || $selectedType !== '' || $selectedStatus !== '' ? 'No tests match these filters.' : 'No laboratory tests have been requested yet.' ?></td></tr><?php endif; ?>
      <?php foreach ($tests as $test): $statusClass = strtolower(str_replace(' ', '-', $test['status'])); ?>
        <tr><td class="test-id">LAB-<?= str_pad((string)$test['id'], 3, '0', STR_PAD_LEFT) ?></td><td class="patient-name"><?= h($test['patient_name']) ?></td><td><span class="test-type"><span class="test-icon" aria-hidden="true">●</span><?= h($test['test_type']) ?></span></td><td><?= h($test['doctor_name'] ?: 'Not specified') ?></td><td><?= h(date('d M Y', strtotime($test['test_date']))) ?></td><td><span class="badge <?= strtolower($test['priority']) ?>"><?= h($test['priority']) ?></span></td><td><span class="badge <?= h($statusClass) ?>"><?= h($test['status']) ?></span></td><td><a class="table-button" href="<?= h(labUrl($page, $search, $selectedType, $selectedStatus) . '&view=' . (int)$test['id']) ?>"><?= $test['result'] ? 'View Results' : 'Update' ?></a></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
      <div class="table-footer"><span>Showing <?= $rowCount ? (($page - 1) * $perPage + 1) : 0 ?>–<?= min($page * $perPage, $rowCount) ?> of <?= number_format($rowCount) ?> test<?= $rowCount === 1 ? '' : 's' ?></span><div class="pagination"><?php if ($page > 1): ?><a class="page-link" href="<?= h(labUrl($page - 1, $search, $selectedType, $selectedStatus)) ?>">‹</a><?php endif; ?><?php if ($page < $pageCount): ?><a class="page-link" href="<?= h(labUrl($page + 1, $search, $selectedType, $selectedStatus)) ?>">›</a><?php endif; ?></div></div></div>
      <aside class="panel technicians"><div><h2>Lab Technicians</h2><p class="subhead"><?= count($technicians) ?> Active</p></div>
        <?php if ($technicians): ?><ul class="tech-list"><?php foreach ($technicians as $technician): $initials = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $technician['full_name']), 0, 2)); ?><li class="tech"><span class="tech-avatar"><?= h($initials ?: 'LT') ?></span><div><strong><?= h($technician['full_name']) ?></strong><span><?= h($technician['work_area'] ?: 'Laboratory') ?> · On Duty</span></div></li><?php endforeach; ?></ul><?php else: ?><p class="tech-empty">No active lab technicians are assigned in staff records.</p><?php endif; ?>
      </aside>
    </section>
    <footer class="footer">Hospital Management System · Laboratory</footer>
  </main>
</div>
<div class="modal-backdrop" id="request-modal" <?= $autoOpenRequest ? '' : 'hidden' ?>><section class="modal" role="dialog" aria-modal="true" aria-labelledby="request-title"><header class="modal-header"><h2 id="request-title">New Test Request</h2><button class="close-button" data-close type="button" aria-label="Close">×</button></header>
  <form class="form-grid" method="post" action="laboratory.php<?= h(labUrl(1, $search, $selectedType, $selectedStatus)) ?>"><input type="hidden" name="action" value="create_test"><input type="hidden" name="csrf_token" value="<?= h($_SESSION['laboratory_csrf']) ?>">
    <div class="field"><label for="patient-select">Patient record</label><select id="patient-select" name="patient_id"><option value="">Enter patient name</option><?php foreach ($patientOptions as $patient): ?><option value="<?= (int)$patient['id'] ?>"><?= h($patient['full_name']) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label for="patient-name">Patient name *</label><input id="patient-name" name="patient_name" maxlength="150" required></div>
    <div class="field"><label for="doctor-name">Requested by</label><input id="doctor-name" name="doctor_name" maxlength="150" placeholder="Doctor name"></div>
    <div class="field"><label for="test-type">Test type *</label><select id="test-type" name="test_type" required><?php foreach ($testTypes as $type): ?><option value="<?= h($type) ?>"><?= h($type) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label for="test-date">Date *</label><div class="date-input"><svg class="date-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg><input id="test-date" name="test_date" type="date" value="<?= h(date('Y-m-d')) ?>" required></div></div>
    <div class="field"><label for="priority">Priority *</label><select id="priority" name="priority"><?php foreach ($priorities as $priority): ?><option value="<?= h($priority) ?>"><?= h($priority) ?></option><?php endforeach; ?></select></div>
    <div class="field full"><label for="technician">Assign technician</label><select id="technician" name="assigned_technician"><option value="">Unassigned</option><?php foreach ($technicians as $technician): ?><option value="<?= h($technician['full_name']) ?>"><?= h($technician['full_name']) ?></option><?php endforeach; ?></select></div>
    <div class="form-actions"><button class="secondary-button" data-close type="button">Cancel</button><button class="primary-button" type="submit">Create Request</button></div>
  </form>
</section></div>
<div class="modal-backdrop" id="result-modal" <?= $viewTest ? '' : 'hidden' ?>><section class="modal" role="dialog" aria-modal="true" aria-labelledby="result-title"><header class="modal-header"><h2 id="result-title">Test Results<?= $viewTest ? ' · LAB-' . str_pad((string)$viewTest['id'], 3, '0', STR_PAD_LEFT) : '' ?></h2><button class="close-button" data-close type="button" aria-label="Close">×</button></header>
  <?php if ($viewTest): ?><form class="form-grid" method="post" action="laboratory.php<?= h(labUrl($page, $search, $selectedType, $selectedStatus)) ?>"><input type="hidden" name="action" value="save_result"><input type="hidden" name="csrf_token" value="<?= h($_SESSION['laboratory_csrf']) ?>"><input type="hidden" name="test_id" value="<?= (int)$viewTest['id'] ?>">
    <div class="field full"><label>Patient and test</label><input value="<?= h($viewTest['patient_name'] . ' · ' . $viewTest['test_type']) ?>" readonly></div>
    <div class="field"><label for="result-status">Status</label><select id="result-status" name="status"><?php foreach ($statuses as $status): ?><option value="<?= h($status) ?>" <?= $viewTest['status'] === $status ? 'selected' : '' ?>><?= h($status) ?></option><?php endforeach; ?></select></div>
    <div class="field full"><label for="test-result">Result / notes</label><textarea id="test-result" name="result" maxlength="10000" placeholder="Enter findings or laboratory notes"><?= h($viewTest['result']) ?></textarea></div>
    <div class="form-actions"><a class="secondary-button" href="<?= h(labUrl($page, $search, $selectedType, $selectedStatus)) ?>">Close</a><button class="primary-button" type="submit">Save Update</button></div>
  </form><?php endif; ?>
</section></div>
<script>
(() => {
  const sidebar = document.getElementById("sidebar");
  const toggle = document.getElementById("menu-toggle");
  const backdrop = document.getElementById("sidebar-backdrop");
  const closeMenu = () => { sidebar.classList.remove("open"); backdrop.hidden = true; toggle.setAttribute("aria-expanded", "false"); };
  toggle.addEventListener("click", () => { const open = sidebar.classList.toggle("open"); backdrop.hidden = !open; toggle.setAttribute("aria-expanded", String(open)); });
  backdrop.addEventListener("click", closeMenu);
  const requestModal = document.getElementById("request-modal");
  document.getElementById("request-button").addEventListener("click", () => { requestModal.hidden = false; });
  document.querySelectorAll("[data-close]").forEach(button => button.addEventListener("click", () => { button.closest(".modal-backdrop").hidden = true; }));
  [requestModal, document.getElementById("result-modal")].forEach(modal => modal.addEventListener("click", event => { if (event.target === modal) modal.hidden = true; }));
  const patientSelect = document.getElementById("patient-select");
  patientSelect.addEventListener("change", () => { document.getElementById("patient-name").value = patientSelect.selectedOptions[0].textContent === "Enter patient name" ? "" : patientSelect.selectedOptions[0].textContent; });
  document.getElementById("top-search").addEventListener("keydown", event => { if (event.key === "Enter") { event.preventDefault(); const search = document.querySelector('[name="search"]'); search.value = event.target.value; document.getElementById("filters").requestSubmit(); } });
  if (<?= $autoOpenRequest ? 'true' : 'false' ?>) requestModal.querySelector("input,select").focus();
})();
</script>
</body>
</html>
