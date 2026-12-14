<?php
session_start();
require_once __DIR__ . '/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin') {
    header('Location: index.html');
    exit;
}

if (empty($_SESSION['department_management_csrf'])) {
    $_SESSION['department_management_csrf'] = bin2hex(random_bytes(32));
}

$message = '';
$messageType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $submittedToken = $_POST['csrf_token'] ?? '';

    if (!is_string($submittedToken) || !hash_equals($_SESSION['department_management_csrf'], $submittedToken)) {
        $message = 'Your form session expired. Please try again.';
        $messageType = 'error';
    } elseif ($action !== 'save_department') {
        $message = 'The requested action is not valid.';
        $messageType = 'error';
    } else {
        $rawId = $_POST['department_id'] ?? '';
        $departmentId = is_string($rawId) ? filter_var($rawId, FILTER_VALIDATE_INT) : false;
        $isEdit = $rawId !== '';
        $rawName = $_POST['name'] ?? '';
        $name = is_string($rawName) ? trim($rawName) : '';
        $rawHeadId = $_POST['head_id'] ?? '';
        $headId = $rawHeadId === '' ? null : (is_string($rawHeadId) ? filter_var($rawHeadId, FILTER_VALIDATE_INT) : false);
        $rawDescription = $_POST['description'] ?? '';
        $description = is_string($rawDescription) ? trim($rawDescription) : '';
        $status = is_string($_POST['status'] ?? null) ? $_POST['status'] : '';
        $validStatuses = ['Active', 'Inactive'];

        if ($name === '' || strlen($name) > 120 || strlen($description) > 500 || !in_array($status, $validStatuses, true)) {
            $message = 'Enter a department name, description under 500 characters, and valid status.';
            $messageType = 'error';
        } elseif ($isEdit && ($departmentId === false || $departmentId < 1)) {
            $message = 'Select a valid department to update.';
            $messageType = 'error';
        } elseif ($headId !== null && ($headId === false || $headId < 1)) {
            $message = 'Select a valid doctor to lead this department.';
            $messageType = 'error';
        } else {
            try {
                if ($headId !== null) {
                    $doctorStmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE id = ? AND role = 'doctor'");
                    $doctorStmt->execute([$headId]);
                    if ((int)$doctorStmt->fetchColumn() !== 1) {
                        throw new InvalidArgumentException('The selected department head must be a registered doctor.');
                    }
                }

                if ($isEdit) {
                    $existsStmt = $pdo->prepare('SELECT id FROM departments WHERE id = ?');
                    $existsStmt->execute([$departmentId]);
                    if (!$existsStmt->fetchColumn()) {
                        throw new InvalidArgumentException('This department no longer exists.');
                    }
                    $stmt = $pdo->prepare(
                        'UPDATE departments SET name = ?, head_id = ?, description = NULLIF(?, \'\'), status = ? WHERE id = ?'
                    );
                    $stmt->execute([$name, $headId, $description, $status, $departmentId]);
                    $message = 'Department updated successfully.';
                } else {
                    $stmt = $pdo->prepare(
                        'INSERT INTO departments (name, head_id, description, status) VALUES (?, ?, NULLIF(?, \'\'), ?)'
                    );
                    $stmt->execute([$name, $headId, $description, $status]);
                    $message = 'Department added successfully.';
                }
            } catch (InvalidArgumentException $e) {
                $message = $e->getMessage();
                $messageType = 'error';
            } catch (PDOException $e) {
                error_log('Department management save failed: ' . $e->getMessage());
                $message = isset($e->errorInfo[1]) && (int)$e->errorInfo[1] === 1062
                    ? 'A department with that name already exists.'
                    : 'Could not save this department. Please try again.';
                $messageType = 'error';
            }
        }
    }
}

$totalDepartments = (int)$pdo->query('SELECT COUNT(*) FROM departments')->fetchColumn();
$activeDepartments = (int)$pdo->query("SELECT COUNT(*) FROM departments WHERE status = 'Active'")->fetchColumn();
$activeDoctors = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'doctor'")->fetchColumn();
$totalStaff = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role IN ('admin', 'staff', 'nurse')")->fetchColumn();
$totalPatients = (int)$pdo->query('SELECT COUNT(*) FROM patients')->fetchColumn();
$doctorsStmt = $pdo->query("SELECT id, full_name FROM users WHERE role = 'doctor' ORDER BY full_name");
$doctors = $doctorsStmt->fetchAll();
$appointmentColumns = [];
foreach ($pdo->query('SHOW COLUMNS FROM appointments')->fetchAll() as $column) {
    $appointmentColumns[$column['Field']] = true;
}
if (isset($appointmentColumns['department_id'])) {
    $appointmentCountSql = '(SELECT COUNT(*) FROM appointments a WHERE a.department_id = d.id)';
} elseif (isset($appointmentColumns['department'])) {
    $appointmentCountSql = '(SELECT COUNT(*) FROM appointments a WHERE a.department = d.name)';
} else {
    throw new RuntimeException('The appointments table has no department relationship.');
}

$search = is_string($_GET['search'] ?? null) ? trim($_GET['search']) : '';
$selectedStatus = is_string($_GET['status'] ?? null) ? $_GET['status'] : '';
if (!in_array($selectedStatus, ['Active', 'Inactive'], true)) {
    $selectedStatus = '';
}
$rawPage = $_GET['page'] ?? 1;
$page = is_string($rawPage) || is_int($rawPage) ? filter_var($rawPage, FILTER_VALIDATE_INT) : false;
$page = $page !== false && $page > 0 ? $page : 1;
$perPage = 6;

$conditions = [];
$params = [];
if ($search !== '') {
    $conditions[] = '(d.name LIKE ? OR d.description LIKE ? OR u.full_name LIKE ?)';
    $searchPattern = '%' . $search . '%';
    $params[] = $searchPattern;
    $params[] = $searchPattern;
    $params[] = $searchPattern;
}
if ($selectedStatus !== '') {
    $conditions[] = 'd.status = ?';
    $params[] = $selectedStatus;
}
$where = $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';

$countStmt = $pdo->prepare('SELECT COUNT(*) FROM departments d LEFT JOIN users u ON u.id = d.head_id' . $where);
$countStmt->execute($params);
$filteredDepartments = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($filteredDepartments / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$departmentsStmt = $pdo->prepare(
    'SELECT d.id, d.name, d.head_id, d.description, d.status, d.created_at, u.full_name AS head_name, ' .
    $appointmentCountSql . ' AS appointment_count ' .
    'FROM departments d LEFT JOIN users u ON u.id = d.head_id' . $where .
    ' ORDER BY d.name LIMIT ' . $perPage . ' OFFSET ' . $offset
);
$departmentsStmt->execute($params);
$departments = $departmentsStmt->fetchAll();

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function departmentPageUrl($pageNumber, $search, $status) {
    return '?' . http_build_query(['page' => $pageNumber, 'search' => $search, 'status' => $status]);
}

$adminName = $_SESSION['user_name'] ?? 'Admin User';
$nameParts = preg_split('/\s+/', trim((string)$adminName));
$initials = '';
foreach (array_slice($nameParts, 0, 2) as $part) {
    if ($part !== '') {
        $initials .= strtoupper(substr($part, 0, 1));
    }
}
if ($initials === '') {
    $initials = 'AU';
}
$firstResult = $filteredDepartments === 0 ? 0 : $offset + 1;
$lastResult = min($offset + $perPage, $filteredDepartments);
$cardTones = ['rose', 'purple', 'orange', 'blue', 'pink', 'teal'];
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#101a3c">
  <title>Departments | HMS Hospital</title>
  <style>
    :root{font-family:Inter,"Segoe UI",Arial,sans-serif;color:#17243a;background:#f3f5fa;font-synthesis:none;text-rendering:optimizeLegibility;-webkit-font-smoothing:antialiased;--navy:#101a3c;--blue:#2768cc;--muted:#758198;--line:#e6eaf1;--shadow:0 4px 13px rgba(24,38,66,.09)}
    *{box-sizing:border-box}body{min-width:320px;min-height:100vh;margin:0}button,input,select,textarea{font:inherit}a{color:inherit}.app-shell{min-height:100vh;display:grid;grid-template-columns:180px minmax(0,1fr)}
.sidebar{position:sticky;top:0;height:100vh;display:flex;flex-direction:column;padding:17px 10px;color:#fff;background:linear-gradient(180deg,#121c40,#0c1737 72%,#101a3c)}.brand{display:flex;align-items:center;gap:7px;padding:0 4px;color:#fff;text-decoration:none}.brand-mark{width:37px;height:40px;display:grid;place-items:center}.brand-mark svg{width:36px;height:36px}.brand-name{display:block;font-size:23px;font-weight:730;line-height:1}.brand-caption{display:block;margin-top:3px;font-size:8px;white-space:nowrap}.profile{display:flex;align-items:center;gap:9px;margin:20px 2px;padding:0 4px}.avatar{width:40px;height:40px;display:grid;place-items:center;border-radius:50%;color:#fff;background:#e58a42;font-size:12px;font-weight:700}.profile h2{margin:0 0 3px;font-size:12px}.profile p{margin:0;color:#aab8d5;font-size:10px}.nav-list{display:grid;gap:3px;margin:0;padding:0;list-style:none}.nav-link{min-height:35px;display:flex;align-items:center;gap:9px;padding:0 9px;border-radius:7px;color:#e0e6f4;font-size:10px;text-decoration:none}.nav-link:hover{color:#fff;background:rgba(255,255,255,.09)}.nav-link.active{color:#fff;background:#f07830;box-shadow:0 5px 14px rgba(240,120,48,.22)}.nav-link svg{width:17px;height:17px;flex:0 0 auto}.sidebar-bottom{margin-top:auto;padding-top:10px}.sidebar-divider{height:1px;margin:0 6px 8px;background:rgba(255,255,255,.17)}
    .main{min-width:0;padding:20px 28px 12px}.topbar{min-height:46px;display:flex;align-items:center;justify-content:space-between;gap:15px;margin-bottom:16px}.page-title h1{margin:0;color:#121d43;font-size:26px;font-weight:760;letter-spacing:-.6px}.page-title p{margin:3px 0 0;color:#59657b;font-size:12px}.top-actions{display:flex;align-items:center;gap:14px}.top-search{position:relative}.top-search svg{position:absolute;top:50%;left:10px;width:17px;height:17px;color:#34435d;transform:translateY(-50%);pointer-events:none}.top-search input{width:205px;height:36px;padding:0 10px 0 34px;border:1px solid #dfe4eb;border-radius:9px;outline:none;background:#fff;font-size:11px}.top-search input:focus,.filters input:focus,.filters select:focus{border-color:#507dc7;box-shadow:0 0 0 3px rgba(39,104,204,.12)}.top-date{color:#48546a;font-size:11px;white-space:nowrap}.notification{width:30px;height:30px;display:grid;place-items:center;color:#33415a}.notification svg{width:20px;height:20px}
    .summary-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:13px;margin-bottom:16px}.summary-card{min-height:105px;display:flex;align-items:flex-start;gap:11px;padding:14px 12px;border:1px solid #edf0f5;border-radius:11px;background:#fff;box-shadow:var(--shadow)}.summary-icon{width:43px;height:43px;flex:0 0 auto;display:grid;place-items:center;border-radius:10px;color:#fff}.summary-icon svg{width:23px;height:23px}.summary-icon.blue{background:#3562bd}.summary-icon.green{background:#25936d}.summary-icon.purple{background:#7951a8}.summary-icon.orange{background:#ed8737}.summary-copy{min-width:0}.summary-copy h2{margin:5px 0 5px;color:#3e485d;font-size:11px;font-weight:570}.summary-number{color:#101c43;font-size:32px;font-weight:760;line-height:1}.summary-note{display:block;margin-top:6px;color:#277a60;font-size:10px}
    .toolbar{display:flex;align-items:center;gap:12px;margin-bottom:16px}.filters{min-width:0;flex:1;display:flex;gap:11px}.filters input,.filters select{height:40px;padding:0 12px;border:1px solid #d8dee8;border-radius:8px;outline:none;color:#343e53;background:#fff;font-size:12px}.filters input{width:min(360px,55%);padding-left:37px}.search-field{position:relative;min-width:0;flex:1}.search-field svg{position:absolute;left:12px;top:50%;width:18px;height:18px;color:#46536a;transform:translateY(-50%);pointer-events:none}.filters select{min-width:180px}.primary-button{min-height:40px;display:inline-flex;align-items:center;justify-content:center;gap:8px;padding:0 15px;border:0;border-radius:8px;color:#fff;background:#2e67c8;font-size:12px;font-weight:680;cursor:pointer}.primary-button:hover{background:#2158b5}.primary-button svg{width:17px;height:17px}
    .department-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));align-items:stretch;gap:14px}.department-card{min-width:0;padding:14px 13px 12px;border:1px solid #edf0f5;border-radius:11px;background:#fff;box-shadow:var(--shadow)}.card-heading{display:flex;align-items:center;gap:11px;margin-bottom:9px}.department-icon{width:48px;height:48px;flex:0 0 auto;display:grid;place-items:center;border-radius:10px}.department-icon svg{width:25px;height:25px}.tone-rose{color:#df7085;background:#f8e3e7}.tone-purple{color:#7957c2;background:#eee8fa}.tone-orange{color:#e69a54;background:#fdf0e3}.tone-blue{color:#4d85cd;background:#e6effc}.tone-pink{color:#dc7995;background:#fbe8ed}.tone-teal{color:#39a4a8;background:#e2f4f3}.department-heading-copy{min-width:0;flex:1}.department-heading-copy h2{overflow:hidden;margin:0;color:#111a3b;font-size:19px;font-weight:730;letter-spacing:-.35px;text-overflow:ellipsis;white-space:nowrap}.status-badge{display:inline-flex;align-items:center;padding:5px 9px;border-radius:6px;color:#187a57;background:#e1f4eb;font-size:10px;font-weight:700}.status-badge.inactive{color:#667287;background:#eef0f4}.department-description{min-height:34px;margin:0 0 7px;color:#4f596c;font-size:11px;line-height:1.5}.department-meta{display:grid;gap:5px;margin:0 0 12px;color:#4d576a;font-size:11px}.department-meta strong{color:#303b50;font-weight:650}.appointment-count{color:#647189;font-size:10px}.card-actions{display:flex;gap:8px}.card-button{min-height:34px;flex:1;display:inline-flex;align-items:center;justify-content:center;padding:0 8px;border:1px solid #cbd2de;border-radius:7px;color:#17223c;background:#fff;font-size:11px;font-weight:650;cursor:pointer}.card-button:hover{border-color:#2e67c8;color:#2e67c8}.card-button.manage{border-color:#2e67c8;color:#fff;background:#2e67c8}.card-button.manage:hover{background:#2158b5}.empty-state{grid-column:1/-1;padding:40px 18px;border:1px dashed #d6deea;border-radius:10px;color:#778298;background:#fff;font-size:12px;text-align:center}
    .listing-footer{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-top:16px;color:#657187;font-size:10px}.pagination{display:flex;gap:5px}.page-link{min-width:30px;height:30px;display:grid;place-items:center;padding:0 7px;border:1px solid #dce2eb;border-radius:7px;color:#344258;background:#fff;font-size:10px;text-decoration:none}.page-link:hover,.page-link.current{border-color:#2e67c8;color:#fff;background:#2e67c8}.page-link.disabled{color:#aab3c0;background:#f6f7f9;pointer-events:none}.flash{margin:0 0 12px;padding:10px 12px;border-radius:7px;color:#21734f;background:#e5f5ec;font-size:11px}.flash.error{color:#a1323e;background:#fff0f1}.footer{padding:13px 0 0;color:#8994a4;font-size:9px;text-align:center}
    .modal-backdrop{position:fixed;z-index:60;inset:0;display:grid;place-items:center;padding:16px;background:rgba(12,22,44,.48)}.modal-backdrop[hidden]{display:none}.modal{width:min(500px,100%);max-height:calc(100vh - 32px);overflow-y:auto;border-radius:11px;background:#fff;box-shadow:0 18px 50px rgba(20,40,70,.24)}.modal-header{display:flex;align-items:center;justify-content:space-between;padding:15px 17px;border-bottom:1px solid var(--line)}.modal-header h2{margin:0;color:#17243a;font-size:16px}.close-button{width:30px;height:30px;border:0;border-radius:6px;color:#657187;background:#f1f4f8;font-size:18px;cursor:pointer}.department-form{display:grid;grid-template-columns:1fr 1fr;gap:12px;padding:17px}.field{display:grid;gap:5px}.field.full{grid-column:1/-1}.field label{color:#4b5870;font-size:10px;font-weight:700}.field input,.field select,.field textarea{width:100%;min-height:38px;padding:8px 9px;border:1px solid #dfe6ef;border-radius:6px;color:#263248;background:#fff;font-size:11px}.field textarea{min-height:86px;resize:vertical}.field-help{color:#7b8798;font-size:9px}.form-actions{grid-column:1/-1;display:flex;justify-content:flex-end;gap:8px;padding-top:4px}.secondary-button{min-height:36px;padding:0 12px;border:1px solid #dfe6ef;border-radius:6px;color:#59677b;background:#fff;font-size:10px;font-weight:650;cursor:pointer}.detail-content{display:grid;gap:11px;padding:18px}.detail-content p{margin:0;color:#4f5c70;font-size:12px;line-height:1.5}.detail-content strong{color:#253149}.mobile-toggle,.sidebar-backdrop{display:none}
    @media(max-width:1100px){.main{padding-right:17px;padding-left:17px}.department-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.summary-grid{gap:9px}.summary-card{padding:12px 9px}}
    @media(max-width:760px){.app-shell{display:block}.sidebar{position:fixed;z-index:40;left:0;top:0;width:255px;transform:translateX(-105%);transition:transform .2s ease}.sidebar.open{transform:translateX(0)}.sidebar-backdrop{position:fixed;z-index:30;inset:0;display:block;border:0;background:rgba(12,27,46,.42)}.sidebar-backdrop[hidden]{display:none}.main{padding:12px 11px}.topbar{justify-content:flex-start;gap:8px}.mobile-toggle{display:grid;flex:0 0 auto;width:30px;height:30px;place-items:center;border:0;border-radius:6px;color:#34445c;background:transparent}.mobile-toggle svg{width:20px;height:20px}.page-title{flex:1;min-width:0}.page-title h1{font-size:19px}.page-title p{font-size:10px}.top-actions{gap:4px}.top-search input{width:min(130px,32vw)}.top-date,.notification{display:none}.summary-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:7px;margin-bottom:12px}.summary-card{min-height:79px;padding:9px;gap:8px}.summary-icon{width:35px;height:35px}.summary-number{font-size:25px}.summary-copy h2{margin-top:2px;font-size:10px}.summary-note{font-size:9px}.toolbar{align-items:stretch;flex-direction:column;gap:8px}.filters{width:100%}.filters select{min-width:0;flex:1}.filters input{width:100%}.primary-button{width:100%}.department-grid{grid-template-columns:minmax(0,1fr);gap:9px}.department-card{padding:12px}.department-heading-copy h2{font-size:17px}.listing-footer{align-items:flex-start;flex-direction:column}.pagination{align-self:flex-end}}
    @media(max-width:400px){.summary-grid{grid-template-columns:1fr}.filters{flex-direction:column}.filters select{min-height:38px}.department-form{grid-template-columns:1fr}.field.full,.form-actions{grid-column:auto}.card-heading{gap:8px}.department-icon{width:42px;height:42px}.department-heading-copy h2{font-size:16px}}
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
      <div class="profile"><div class="avatar" aria-hidden="true"><?= h($initials) ?></div><h2><?= h($adminName) ?></h2><p>Administrator</p></div>
      <nav aria-label="Admin dashboard sections">
        <ul class="nav-list">
          <li><a class="nav-link" href="admin dashboard.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7h-6v7H4a1 1 0 0 1-1-1V10Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg><span class="nav-label">Dashboard</span></a></li>
          <li><a class="nav-link" href="user management.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><circle cx="17" cy="9" r="2.5" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-5a5 5 0 0 1 5 5h-3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Users Management</span></a></li>
          <li><a class="nav-link active" href="department-management.php" aria-current="page"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="14" y="3" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="3" y="14" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="14" y="14" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Departments</span></a></li>
          <li><a class="nav-link" href="staff-management.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="7" r="3" stroke="currentColor" stroke-width="2"/><path d="M5 21v-2a7 7 0 0 1 14 0v2H5Z" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Staff Management</span></a></li>
          <li><a class="nav-link" href="admin dashboard.php#registrations"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 3h10l4 4v14H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z" stroke="currentColor" stroke-width="2"/><path d="M14 3v5h5M8 13h8m-8 4h8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Patient Records</span></a></li>
          <li><a class="nav-link" href="admin dashboard.php#appointments"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Appointments</span></a></li>
          <li><a class="nav-link" href="billing-payments.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="6" width="18" height="14" rx="2" stroke="currentColor" stroke-width="2"/><path d="M3 10h18m-9 4h4" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Billing</span></a></li>
          <li><a class="nav-link" href="inventory.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 3 9 5v8l-9 5-9-5V8l9-5Z" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Inventory</span></a></li>
          <li><a class="nav-link" href="laboratory.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 3h6m-5 0v7l-5 9a1.5 1.5 0 0 0 1.3 2h11.4a1.5 1.5 0 0 0 1.3-2l-5-9V3m-7 12h12" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Laboratory</span></a></li>
          <li><a class="nav-link" href="reports-analytics.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 20V11m8 9V4m8 16v-6M2 21h20" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Reports</span></a></li>
          <li><a class="nav-link" href="system-settings.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="8" stroke="currentColor" stroke-width="2"/><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">System Settings</span></a></li>
        </ul>
      </nav>
      <div class="sidebar-bottom"><div class="sidebar-divider"></div><a class="nav-link" href="logout.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5m5-4 4-4-4-4m4 4H9" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="nav-label">Logout</span></a></div>
    </aside>
    <button class="sidebar-backdrop" id="sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>

    <main class="main">
      <header class="topbar">
        <button class="mobile-toggle" id="menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        <div class="page-title"><h1>Departments</h1><p>Welcome back, <?= h($adminName) ?></p></div>
        <div class="top-actions">
          <label class="top-search"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8" stroke="currentColor" stroke-width="2"/><path d="m16 16 5 5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><input id="top-search" type="search" placeholder="Search..." aria-label="Search departments" value="<?= h($search) ?>"></label>
          <span class="notification" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9Zm-8 12h4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
          <time class="top-date" datetime="<?= h(date('Y-m-d')) ?>"><?= h(date('d M Y')) ?></time>
        </div>
      </header>

      <?php if ($message !== ''): ?>
        <p class="flash <?= $messageType === 'error' ? 'error' : '' ?>" role="status"><?= h($message) ?></p>
      <?php endif; ?>

      <section class="summary-grid" aria-label="Hospital summary">
        <article class="summary-card"><span class="summary-icon blue"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="14" y="3" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="3" y="14" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="14" y="14" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/></svg></span><div class="summary-copy"><h2>Total Departments</h2><div class="summary-number"><?= number_format($totalDepartments) ?></div><span class="summary-note"><?= number_format($activeDepartments) ?> active</span></div></article>
        <article class="summary-card"><span class="summary-icon green"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="7" r="3" stroke="currentColor" stroke-width="2"/><path d="M5 21v-2a7 7 0 0 1 14 0v2H5Zm7-11v5m-2.5-2.5h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-copy"><h2>Active Doctors</h2><div class="summary-number"><?= number_format($activeDoctors) ?></div><span class="summary-note">Registered doctor accounts</span></div></article>
        <article class="summary-card"><span class="summary-icon purple"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><circle cx="17" cy="9" r="2.5" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-5a5 5 0 0 1 5 5h-3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-copy"><h2>Total Staff</h2><div class="summary-number"><?= number_format($totalStaff) ?></div><span class="summary-note">Admins, nurses and staff</span></div></article>
        <article class="summary-card"><span class="summary-icon orange"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 3h10l4 4v14H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z" stroke="currentColor" stroke-width="2"/><path d="M14 3v5h5M8 13h8m-8 4h8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-copy"><h2>Total Patients</h2><div class="summary-number"><?= number_format($totalPatients) ?></div><span class="summary-note">Patient records</span></div></article>
      </section>

      <form class="toolbar" id="filter-form" method="get" action="department-management.php">
        <div class="filters">
          <label class="search-field"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8" stroke="currentColor" stroke-width="2"/><path d="m16 16 5 5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><input id="filter-search" type="search" name="search" placeholder="Search Department..." aria-label="Search departments by name, description, or head" value="<?= h($search) ?>"></label>
          <select name="status" aria-label="Filter by status"><option value="">All statuses</option><option value="Active" <?= $selectedStatus === 'Active' ? 'selected' : '' ?>>Active</option><option value="Inactive" <?= $selectedStatus === 'Inactive' ? 'selected' : '' ?>>Inactive</option></select>
        </div>
        <button class="primary-button" id="add-department-button" type="button"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 5v14m-7-7h14" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>Add Department</button>
      </form>

      <section class="department-grid" aria-label="Departments">
        <?php if (!$departments): ?>
          <p class="empty-state">No departments match these filters. Add a department to get started.</p>
        <?php else: ?>
          <?php foreach ($departments as $index => $department): ?>
            <?php
              $departmentData = [
                  'id' => (int)$department['id'],
                  'name' => $department['name'],
                  'headId' => $department['head_id'] === null ? '' : (int)$department['head_id'],
                  'headName' => $department['head_name'] ?? '',
                  'description' => $department['description'] ?? '',
                  'status' => $department['status'],
                  'appointments' => (int)$department['appointment_count']
              ];
              $tone = $cardTones[$index % count($cardTones)];
            ?>
            <article class="department-card">
              <div class="card-heading">
                <span class="department-icon tone-<?= h($tone) ?>" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M4 20V6a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v14M2 20h20M8 8h2m4 0h2M8 12h2m4 0h2m-8 8v-4h4v4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
                <div class="department-heading-copy"><h2><?= h($department['name']) ?></h2></div>
                <span class="status-badge<?= $department['status'] === 'Inactive' ? ' inactive' : '' ?>"><?= h($department['status']) ?></span>
              </div>
              <p class="department-description"><?= h($department['description'] ?: 'No department description added.') ?></p>
              <div class="department-meta">
                <span><strong>Head:</strong> <?= h($department['head_name'] ?: 'Not assigned') ?></span>
                <span class="appointment-count"><?= number_format((int)$department['appointment_count']) ?> recorded appointments</span>
              </div>
              <div class="card-actions">
                <button class="card-button view-details" type="button" data-department="<?= h(json_encode($departmentData, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)) ?>">View Details</button>
                <button class="card-button manage" type="button" data-department="<?= h(json_encode($departmentData, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)) ?>">Manage</button>
              </div>
            </article>
          <?php endforeach; ?>
        <?php endif; ?>
      </section>

      <div class="listing-footer">
        <span>Showing <?= number_format($firstResult) ?>–<?= number_format($lastResult) ?> of <?= number_format($filteredDepartments) ?> departments</span>
        <?php if ($totalPages > 1): ?>
          <nav class="pagination" aria-label="Department pages">
            <a class="page-link <?= $page <= 1 ? 'disabled' : '' ?>" href="<?= h(departmentPageUrl($page - 1, $search, $selectedStatus)) ?>" aria-label="Previous page">‹</a>
            <?php for ($pageNumber = max(1, $page - 2); $pageNumber <= min($totalPages, $page + 2); $pageNumber++): ?>
              <a class="page-link <?= $pageNumber === $page ? 'current' : '' ?>" href="<?= h(departmentPageUrl($pageNumber, $search, $selectedStatus)) ?>" <?= $pageNumber === $page ? 'aria-current="page"' : '' ?>><?= $pageNumber ?></a>
            <?php endfor; ?>
            <a class="page-link <?= $page >= $totalPages ? 'disabled' : '' ?>" href="<?= h(departmentPageUrl($page + 1, $search, $selectedStatus)) ?>" aria-label="Next page">›</a>
          </nav>
        <?php endif; ?>
      </div>
      <footer class="footer">© <?= h(date('Y')) ?> Hospital Management System. All rights reserved.</footer>
    </main>
  </div>

  <section class="modal-backdrop" id="department-modal" role="dialog" aria-modal="true" aria-labelledby="modal-title" hidden>
    <div class="modal">
      <div class="modal-header"><h2 id="modal-title">Add Department</h2><button class="close-button" id="modal-close" type="button" aria-label="Close form">×</button></div>
      <form class="department-form" method="post" action="department-management.php">
        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['department_management_csrf']) ?>">
        <input type="hidden" name="action" value="save_department">
        <input type="hidden" name="department_id" id="department-id" value="">
        <div class="field full"><label for="department-name">Department name</label><input id="department-name" name="name" type="text" maxlength="120" required></div>
        <div class="field"><label for="department-head">Department head</label><select id="department-head" name="head_id"><option value="">Not assigned</option><?php foreach ($doctors as $doctor): ?><option value="<?= (int)$doctor['id'] ?>"><?= h($doctor['full_name']) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="department-status">Status</label><select id="department-status" name="status" required><option value="Active">Active</option><option value="Inactive">Inactive</option></select></div>
        <div class="field full"><label for="department-description">Description</label><textarea id="department-description" name="description" maxlength="500" rows="3" placeholder="Briefly describe this department"></textarea><span class="field-help">Optional, up to 500 characters.</span></div>
        <div class="form-actions"><button class="secondary-button" id="modal-cancel" type="button">Cancel</button><button class="primary-button" type="submit" id="save-button">Add Department</button></div>
      </form>
    </div>
  </section>

  <section class="modal-backdrop" id="details-modal" role="dialog" aria-modal="true" aria-labelledby="details-title" hidden>
    <div class="modal">
      <div class="modal-header"><h2 id="details-title">Department Details</h2><button class="close-button" id="details-close" type="button" aria-label="Close details">×</button></div>
      <div class="detail-content">
        <p><strong>Status:</strong> <span id="details-status"></span></p>
        <p><strong>Department head:</strong> <span id="details-head"></span></p>
        <p><strong>Description:</strong> <span id="details-description"></span></p>
        <p><strong>Recorded appointments:</strong> <span id="details-appointments"></span></p>
        <div class="form-actions"><button class="secondary-button" id="details-done" type="button">Close</button></div>
      </div>
    </div>
  </section>

  <script>
    const departmentModal = document.querySelector("#department-modal");
    const departmentForm = departmentModal.querySelector("form");
    const modalTitle = document.querySelector("#modal-title");
    const departmentIdInput = document.querySelector("#department-id");
    const departmentNameInput = document.querySelector("#department-name");
    const departmentHeadInput = document.querySelector("#department-head");
    const departmentStatusInput = document.querySelector("#department-status");
    const departmentDescriptionInput = document.querySelector("#department-description");
    const saveButton = document.querySelector("#save-button");
    const detailsModal = document.querySelector("#details-modal");

    function openDepartmentForm(department) {
      departmentForm.reset();
      if (department) {
        modalTitle.textContent = "Manage Department";
        saveButton.textContent = "Save Changes";
        departmentIdInput.value = String(department.id);
        departmentNameInput.value = department.name;
        departmentHeadInput.value = String(department.headId || "");
        departmentStatusInput.value = department.status;
        departmentDescriptionInput.value = department.description;
      } else {
        modalTitle.textContent = "Add Department";
        saveButton.textContent = "Add Department";
        departmentIdInput.value = "";
      }
      departmentModal.hidden = false;
      departmentNameInput.focus();
    }

    function closeDepartmentForm() {
      departmentModal.hidden = true;
    }

    function closeDetails() {
      detailsModal.hidden = true;
    }

    document.querySelector("#add-department-button").addEventListener("click", () => openDepartmentForm(null));
    document.querySelector("#modal-close").addEventListener("click", closeDepartmentForm);
    document.querySelector("#modal-cancel").addEventListener("click", closeDepartmentForm);
    document.querySelectorAll(".manage").forEach((button) => {
      button.addEventListener("click", () => openDepartmentForm(JSON.parse(button.dataset.department)));
    });
    document.querySelectorAll(".view-details").forEach((button) => {
      button.addEventListener("click", () => {
        const department = JSON.parse(button.dataset.department);
        document.querySelector("#details-title").textContent = department.name;
        document.querySelector("#details-status").textContent = department.status;
        document.querySelector("#details-head").textContent = department.headName || "Not assigned";
        document.querySelector("#details-description").textContent = department.description || "No department description added.";
        document.querySelector("#details-appointments").textContent = String(department.appointments);
        detailsModal.hidden = false;
      });
    });
    document.querySelector("#details-close").addEventListener("click", closeDetails);
    document.querySelector("#details-done").addEventListener("click", closeDetails);
    [departmentModal, detailsModal].forEach((modal) => {
      modal.addEventListener("click", (event) => {
        if (event.target !== modal) return;
        if (modal === departmentModal) closeDepartmentForm();
        else closeDetails();
      });
    });
    document.addEventListener("keydown", (event) => {
      if (event.key === "Escape") {
        closeDepartmentForm();
        closeDetails();
      }
    });

    const filterForm = document.querySelector("#filter-form");
    const filterSearch = document.querySelector("#filter-search");
    const topSearch = document.querySelector("#top-search");
    filterSearch.addEventListener("input", () => { topSearch.value = filterSearch.value; });
    topSearch.addEventListener("input", () => { filterSearch.value = topSearch.value; });
    filterForm.addEventListener("change", (event) => {
      if (event.target.name === "status") event.target.form.requestSubmit();
    });
    [filterSearch, topSearch].forEach((input) => {
      input.addEventListener("keydown", (event) => {
        if (event.key === "Enter") {
          event.preventDefault();
          filterForm.requestSubmit();
        }
      });
    });

    const sidebar = document.querySelector("#sidebar");
    const menuToggle = document.querySelector("#menu-toggle");
    const sidebarBackdrop = document.querySelector("#sidebar-backdrop");
    function setSidebarOpen(open) {
      sidebar.classList.toggle("open", open);
      sidebarBackdrop.hidden = !open;
      menuToggle.setAttribute("aria-expanded", String(open));
    }
    menuToggle.addEventListener("click", () => setSidebarOpen(!sidebar.classList.contains("open")));
    sidebarBackdrop.addEventListener("click", () => setSidebarOpen(false));
  </script>
</body>
</html>
