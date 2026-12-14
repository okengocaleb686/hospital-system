<?php
session_start();
require_once __DIR__ . '/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin') {
    header('Location: index.html');
    exit;
}

$roles = ['doctor' => 'Doctor', 'nurse' => 'Nurse', 'staff' => 'Staff'];
$validShifts = ['Morning', 'Evening', 'Night'];

if (empty($_SESSION['staff_management_csrf'])) {
    $_SESSION['staff_management_csrf'] = bin2hex(random_bytes(32));
}

$message = '';
$messageType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $submittedToken = $_POST['csrf_token'] ?? '';

    if (!is_string($submittedToken) || !hash_equals($_SESSION['staff_management_csrf'], $submittedToken)) {
        $message = 'Your form session expired. Please try again.';
        $messageType = 'error';
    } elseif ($action !== 'save_staff') {
        $message = 'The requested action is not valid.';
        $messageType = 'error';
    } else {
        $rawUserId = $_POST['user_id'] ?? '';
        $userId = is_string($rawUserId) ? filter_var($rawUserId, FILTER_VALIDATE_INT) : false;
        $isEdit = $rawUserId !== '';
        $rawName = $_POST['full_name'] ?? '';
        $fullName = is_string($rawName) ? trim($rawName) : '';
        $rawEmail = $_POST['email'] ?? '';
        $email = is_string($rawEmail) ? trim($rawEmail) : '';
        $role = is_string($_POST['role'] ?? null) ? $_POST['role'] : '';
        $employeeNumber = is_string($_POST['employee_number'] ?? null) ? trim($_POST['employee_number']) : '';
        $rawDepartmentId = $_POST['department_id'] ?? '';
        $departmentId = $rawDepartmentId === '' ? null : (is_string($rawDepartmentId) ? filter_var($rawDepartmentId, FILTER_VALIDATE_INT) : false);
        $shift = is_string($_POST['shift'] ?? null) ? $_POST['shift'] : '';
        $phone = is_string($_POST['phone'] ?? null) ? trim($_POST['phone']) : '';
        $status = is_string($_POST['status'] ?? null) ? $_POST['status'] : '';
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

        if ($fullName === '' || strlen($fullName) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || strlen($email) > 254 || !isset($roles[$role]) || $employeeNumber === ''
            || strlen($employeeNumber) > 40 || strlen($phone) > 30
            || !in_array($status, ['Active', 'On Leave'], true)
            || ($shift !== '' && !in_array($shift, $validShifts, true))) {
            $message = 'Enter a valid name, email, staff ID, role, shift, phone, and status.';
            $messageType = 'error';
        } elseif ($isEdit && ($userId === false || $userId < 1)) {
            $message = 'Select a valid staff account to update.';
            $messageType = 'error';
        } elseif ($departmentId !== null && ($departmentId === false || $departmentId < 1)) {
            $message = 'Select a valid department.';
            $messageType = 'error';
        } elseif ((!$isEdit && strlen($password) < 8) || ($password !== '' && strlen($password) < 8)) {
            $message = 'Passwords must be at least 8 characters long.';
            $messageType = 'error';
        } else {
            try {
                if ($departmentId !== null) {
                    $departmentStmt = $pdo->prepare('SELECT COUNT(*) FROM departments WHERE id = ?');
                    $departmentStmt->execute([$departmentId]);
                    if ((int)$departmentStmt->fetchColumn() !== 1) {
                        throw new InvalidArgumentException('The selected department does not exist.');
                    }
                }

                $pdo->beginTransaction();
                if ($isEdit) {
                    $userStmt = $pdo->prepare('SELECT role FROM users WHERE id = ? FOR UPDATE');
                    $userStmt->execute([$userId]);
                    $currentRole = $userStmt->fetchColumn();
                    if ($currentRole === false || !isset($roles[$currentRole])) {
                        throw new InvalidArgumentException('This staff account no longer exists.');
                    }

                    if ($password === '') {
                        $stmt = $pdo->prepare('UPDATE users SET full_name = ?, email = ?, role = ? WHERE id = ?');
                        $stmt->execute([$fullName, $email, $role, $userId]);
                    } else {
                        $stmt = $pdo->prepare('UPDATE users SET full_name = ?, email = ?, role = ?, password_hash = ? WHERE id = ?');
                        $stmt->execute([$fullName, $email, $role, password_hash($password, PASSWORD_DEFAULT), $userId]);
                    }

                    $profileStmt = $pdo->prepare('SELECT id FROM staff WHERE user_id = ? FOR UPDATE');
                    $profileStmt->execute([$userId]);
                    if ($profileStmt->fetchColumn()) {
                        $stmt = $pdo->prepare(
                            'UPDATE staff SET employee_number = ?, department_id = ?, staff_type = ?, phone = NULLIF(?, \'\'), shift = NULLIF(?, \'\'), status = ? WHERE user_id = ?'
                        );
                        $stmt->execute([$employeeNumber, $departmentId, $role, $phone, $shift, $status, $userId]);
                    } else {
                        $stmt = $pdo->prepare(
                            'INSERT INTO staff (user_id, department_id, employee_number, staff_type, phone, shift, status) VALUES (?, ?, ?, ?, NULLIF(?, \'\'), NULLIF(?, \'\'), ?)'
                        );
                        $stmt->execute([$userId, $departmentId, $employeeNumber, $role, $phone, $shift, $status]);
                    }
                    $message = 'Staff member updated successfully.';
                } else {
                    $stmt = $pdo->prepare('INSERT INTO users (full_name, role, email, password_hash) VALUES (?, ?, ?, ?)');
                    $stmt->execute([$fullName, $role, $email, password_hash($password, PASSWORD_DEFAULT)]);
                    $userId = (int)$pdo->lastInsertId();
                    $stmt = $pdo->prepare(
                        'INSERT INTO staff (user_id, department_id, employee_number, staff_type, phone, shift, status) VALUES (?, ?, ?, ?, NULLIF(?, \'\'), NULLIF(?, \'\'), ?)'
                    );
                    $stmt->execute([$userId, $departmentId, $employeeNumber, $role, $phone, $shift, $status]);
                    $message = 'Staff member added successfully.';
                }
                $pdo->commit();
            } catch (InvalidArgumentException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $message = $e->getMessage();
                $messageType = 'error';
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Staff management save failed: ' . $e->getMessage());
                $message = isset($e->errorInfo[1]) && (int)$e->errorInfo[1] === 1062
                    ? 'That email address or staff ID is already in use.'
                    : 'Could not save this staff member. Please try again.';
                $messageType = 'error';
            }
        }
    }
}

$totalStaff = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role IN ('doctor', 'nurse', 'staff')")->fetchColumn();
$doctorCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'doctor'")->fetchColumn();
$nurseCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'nurse'")->fetchColumn();
$leaveCount = (int)$pdo->query(
    "SELECT COUNT(*) FROM staff s JOIN users u ON u.id = s.user_id WHERE u.role IN ('doctor', 'nurse', 'staff') AND s.status = 'On Leave'"
)->fetchColumn();
$activeStaff = max(0, $totalStaff - $leaveCount);
$departmentStmt = $pdo->query('SELECT id, name FROM departments ORDER BY name');
$departments = $departmentStmt->fetchAll();

$search = is_string($_GET['search'] ?? null) ? trim($_GET['search']) : '';
$selectedRole = is_string($_GET['role'] ?? null) ? $_GET['role'] : '';
if (!isset($roles[$selectedRole])) {
    $selectedRole = '';
}
$rawDepartment = $_GET['department'] ?? '';
$selectedDepartment = is_string($rawDepartment) ? filter_var($rawDepartment, FILTER_VALIDATE_INT) : false;
if ($selectedDepartment === false || $selectedDepartment < 1) {
    $selectedDepartment = 0;
}
$rawPage = $_GET['page'] ?? 1;
$page = is_string($rawPage) || is_int($rawPage) ? filter_var($rawPage, FILTER_VALIDATE_INT) : false;
$page = $page !== false && $page > 0 ? $page : 1;
$perPage = 5;

$conditions = ["u.role IN ('doctor', 'nurse', 'staff')"];
$params = [];
if ($search !== '') {
    $conditions[] = '(u.full_name LIKE ? OR u.email LIKE ? OR s.employee_number LIKE ?)';
    $pattern = '%' . $search . '%';
    $params[] = $pattern;
    $params[] = $pattern;
    $params[] = $pattern;
}
if ($selectedRole !== '') {
    $conditions[] = 'u.role = ?';
    $params[] = $selectedRole;
}
if ($selectedDepartment > 0) {
    $conditions[] = 's.department_id = ?';
    $params[] = $selectedDepartment;
}
$where = ' WHERE ' . implode(' AND ', $conditions);
$joins = ' FROM users u LEFT JOIN staff s ON s.user_id = u.id LEFT JOIN departments d ON d.id = s.department_id';

$countStmt = $pdo->prepare('SELECT COUNT(*)' . $joins . $where);
$countStmt->execute($params);
$filteredStaff = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($filteredStaff / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$staffStmt = $pdo->prepare(
    'SELECT u.id AS user_id, u.full_name, u.email, u.role, s.employee_number, s.department_id, ' .
    's.shift, s.phone, COALESCE(s.status, \'Active\') AS status, d.name AS department_name' .
    $joins . $where . ' ORDER BY u.full_name, u.id LIMIT ' . $perPage . ' OFFSET ' . $offset
);
$staffStmt->execute($params);
$staffMembers = $staffStmt->fetchAll();

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function staffPageUrl($pageNumber, $search, $role, $department) {
    return '?' . http_build_query([
        'page' => $pageNumber,
        'search' => $search,
        'role' => $role,
        'department' => $department > 0 ? $department : ''
    ]);
}

$adminName = $_SESSION['user_name'] ?? 'Admin User';
$nameParts = preg_split('/\s+/', trim((string)$adminName));
$adminInitials = '';
foreach (array_slice($nameParts, 0, 2) as $part) {
    if ($part !== '') {
        $adminInitials .= strtoupper(substr($part, 0, 1));
    }
}
if ($adminInitials === '') {
    $adminInitials = 'AU';
}
$firstResult = $filteredStaff === 0 ? 0 : $offset + 1;
$lastResult = min($offset + $perPage, $filteredStaff);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#101b3d">
  <title>Staff Management | HMS Hospital</title>
  <style>
    :root{font-family:Inter,"Segoe UI",Arial,sans-serif;color:#17243a;background:#f3f5fa;font-synthesis:none;text-rendering:optimizeLegibility;-webkit-font-smoothing:antialiased;--navy:#101b3d;--blue:#2768cc;--muted:#758198;--line:#e6eaf1;--shadow:0 4px 13px rgba(24,38,66,.08)}
    *{box-sizing:border-box}body{min-width:320px;min-height:100vh;margin:0}button,input,select{font:inherit}a{color:inherit}.app-shell{min-height:100vh;display:grid;grid-template-columns:180px minmax(0,1fr)}
.sidebar{position:sticky;top:0;height:100vh;display:flex;flex-direction:column;padding:17px 10px;color:#fff;background:linear-gradient(180deg,#121c40,#0c1737 72%,#101a3c)}.brand{display:flex;align-items:center;gap:7px;padding:0 4px;color:#fff;text-decoration:none}.brand-mark{width:37px;height:40px;display:grid;place-items:center}.brand-mark svg{width:36px;height:36px}.brand-name{display:block;font-size:23px;font-weight:730;line-height:1}.brand-caption{display:block;margin-top:3px;font-size:8px;white-space:nowrap}.profile{display:flex;align-items:center;gap:9px;margin:20px 2px;padding:0 4px}.avatar{width:40px;height:40px;display:grid;place-items:center;border-radius:50%;color:#fff;background:#e58a42;font-size:12px;font-weight:700}.profile h2{margin:0 0 3px;font-size:12px}.profile p{margin:0;color:#aab8d5;font-size:10px}.nav-list{display:grid;gap:3px;margin:0;padding:0;list-style:none}.nav-link{min-height:35px;display:flex;align-items:center;gap:9px;padding:0 9px;border-radius:7px;color:#e0e6f4;font-size:10px;text-decoration:none}.nav-link:hover{color:#fff;background:rgba(255,255,255,.09)}.nav-link.active{color:#fff;background:#f07830;box-shadow:0 5px 14px rgba(240,120,48,.22)}.nav-link svg{width:17px;height:17px;flex:0 0 auto}.sidebar-bottom{margin-top:auto;padding-top:10px}.sidebar-divider{height:1px;margin:0 6px 8px;background:rgba(255,255,255,.17)}
    .main{min-width:0;padding:19px 26px 12px}.topbar{min-height:46px;display:flex;align-items:center;justify-content:space-between;gap:15px;margin-bottom:16px}.page-title h1{margin:0;color:#121d43;font-size:25px;font-weight:760;letter-spacing:-.55px}.page-title p{margin:3px 0 0;color:#59657b;font-size:12px}.top-actions{display:flex;align-items:center;gap:13px}.top-search{position:relative}.top-search svg{position:absolute;top:50%;left:10px;width:17px;height:17px;color:#46536a;transform:translateY(-50%);pointer-events:none}.top-search input{width:205px;height:36px;padding:0 10px 0 34px;border:1px solid #dfe4eb;border-radius:9px;outline:none;background:#fff;font-size:11px}.top-search input:focus,.filters input:focus,.filters select:focus{border-color:#507dc7;box-shadow:0 0 0 3px rgba(39,104,204,.12)}.top-date{color:#48546a;font-size:11px;white-space:nowrap}.notification{position:relative;width:28px;height:30px;display:grid;place-items:center;color:#344258}.notification svg{width:20px;height:20px}
    .summary-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:13px;margin-bottom:17px}.summary-card{min-height:123px;padding:15px 14px;border:1px solid #edf0f5;border-radius:12px;background:#fff;box-shadow:var(--shadow)}.summary-icon{width:43px;height:43px;display:grid;place-items:center;border-radius:10px;color:#356ac2;background:#e6edff}.summary-icon svg{width:24px;height:24px}.summary-copy h2{margin:9px 0 3px;color:#333d53;font-size:12px;font-weight:560}.summary-number{color:#111c40;font-size:31px;font-weight:760;line-height:1}.summary-note{display:block;margin-top:6px;color:#247c59;font-size:10px}.summary-note.amber{color:#c08022}
    .toolbar{display:flex;align-items:center;gap:10px;margin-bottom:14px}.filters{min-width:0;flex:1;display:flex;gap:9px}.search-field{position:relative;min-width:150px;flex:1}.search-field svg{position:absolute;top:50%;left:11px;width:17px;height:17px;color:#4f5c70;transform:translateY(-50%);pointer-events:none}.filters input,.filters select{width:100%;height:39px;padding:0 10px 0 35px;border:1px solid #d8dee8;border-radius:8px;outline:none;color:#343e53;background:#fff;font-size:11px}.filters select{width:auto;min-width:190px;padding:0 10px}.primary-button{min-height:39px;display:inline-flex;align-items:center;justify-content:center;gap:8px;padding:0 14px;border:0;border-radius:8px;color:#fff;background:#2e67c8;font-size:11px;font-weight:680;cursor:pointer}.primary-button:hover{background:#2158b5}.primary-button svg{width:17px;height:17px}
    .panel{min-width:0;padding:13px 15px 12px;border:1px solid #edf0f5;border-radius:11px;background:#fff;box-shadow:var(--shadow)}.table-wrap{width:100%;overflow-x:auto}table{width:100%;border-collapse:collapse;text-align:left}th{padding:10px 9px;color:#4e596d;background:#fff;font-size:11px;font-weight:620;white-space:nowrap}td{padding:10px 9px;border-bottom:1px solid #edf0f4;color:#344258;font-size:11px;white-space:nowrap}tbody tr:last-child td{border-bottom:0}.staff-id{color:#46536a;font-weight:600}.staff-name{display:inline-flex;align-items:center;gap:9px;color:#263147;font-weight:620}.staff-avatar{width:37px;height:37px;display:grid;place-items:center;border-radius:50%;color:#365c95;background:#e7edf7;font-size:10px;font-weight:700}.role-badge{display:inline-flex;align-items:center;padding:5px 8px;border-radius:7px;color:#fff;background:#2f67c4;font-size:10px;font-weight:670}.role-badge.nurse{background:#169b98}.role-badge.staff{color:#445069;background:#e9edf4}.staff-status{display:inline-flex;align-items:center;padding:5px 9px;border-radius:12px;color:#fff;background:#48a96a;font-size:10px;font-weight:650}.staff-status.leave{color:#fff;background:#e7a621}.staff-status.unassigned{color:#657187;background:#edf0f4}.actions{display:flex;align-items:center;gap:5px}.table-button{min-height:28px;display:inline-flex;align-items:center;justify-content:center;gap:4px;padding:0 9px;border:0;border-radius:6px;color:#354156;background:#f0f2f5;font-size:10px;font-weight:630;cursor:pointer}.table-button:hover{color:#fff;background:#2e67c8}.table-button svg{width:12px;height:12px}.empty-state{padding:32px 12px;color:#78859a;font-size:11px;text-align:center}.table-footer{display:flex;align-items:center;justify-content:space-between;gap:12px;padding-top:12px;color:#657187;font-size:10px}.pagination{display:flex;gap:5px}.page-link{min-width:29px;height:29px;display:grid;place-items:center;padding:0 7px;border:1px solid #dce2eb;border-radius:7px;color:#344258;background:#fff;font-size:10px;text-decoration:none}.page-link:hover,.page-link.current{border-color:#2e67c8;color:#fff;background:#2e67c8}.page-link.disabled{color:#aab3c0;background:#f6f7f9;pointer-events:none}.flash{margin:0 0 12px;padding:10px 12px;border-radius:7px;color:#21734f;background:#e5f5ec;font-size:11px}.flash.error{color:#a1323e;background:#fff0f1}.footer{padding:14px 0 0;color:#8994a4;font-size:9px;text-align:center}
    .modal-backdrop{position:fixed;z-index:60;inset:0;display:grid;place-items:center;padding:16px;background:rgba(12,22,44,.48)}.modal-backdrop[hidden]{display:none}.modal{width:min(560px,100%);max-height:calc(100vh - 32px);overflow-y:auto;border-radius:11px;background:#fff;box-shadow:0 18px 50px rgba(20,40,70,.24)}.modal-header{display:flex;align-items:center;justify-content:space-between;padding:15px 17px;border-bottom:1px solid var(--line)}.modal-header h2{margin:0;color:#17243a;font-size:16px}.close-button{width:30px;height:30px;border:0;border-radius:6px;color:#657187;background:#f1f4f8;font-size:18px;cursor:pointer}.staff-form{display:grid;grid-template-columns:1fr 1fr;gap:11px;padding:17px}.field{display:grid;gap:5px}.field.full{grid-column:1/-1}.field label{color:#4b5870;font-size:10px;font-weight:700}.field input,.field select{width:100%;min-height:37px;padding:8px 9px;border:1px solid #dfe6ef;border-radius:6px;color:#263248;background:#fff;font-size:11px}.field-help{color:#7b8798;font-size:9px}.form-actions{grid-column:1/-1;display:flex;justify-content:flex-end;gap:8px;padding-top:4px}.secondary-button{min-height:35px;padding:0 12px;border:1px solid #dfe6ef;border-radius:6px;color:#59677b;background:#fff;font-size:10px;font-weight:650;cursor:pointer}.details-list{display:grid;grid-template-columns:1fr 1fr;gap:12px;padding:18px}.detail-item{display:grid;gap:4px}.detail-item.full{grid-column:1/-1}.detail-item strong{color:#718096;font-size:9px;text-transform:uppercase;letter-spacing:.4px}.detail-item span{color:#263248;font-size:12px}.mobile-toggle,.sidebar-backdrop{display:none}
    @media(max-width:1100px){.main{padding-right:16px;padding-left:16px}.summary-grid{gap:8px}.summary-card{padding:12px}.filters select{min-width:150px}.panel{padding:10px}.table-wrap td,.table-wrap th{padding-right:6px;padding-left:6px}}
    @media(max-width:760px){.app-shell{display:block}.sidebar{position:fixed;z-index:40;left:0;top:0;width:255px;transform:translateX(-105%);transition:transform .2s ease}.sidebar.open{transform:translateX(0)}.sidebar-backdrop{position:fixed;z-index:30;inset:0;display:block;border:0;background:rgba(12,27,46,.42)}.sidebar-backdrop[hidden]{display:none}.main{padding:12px 10px}.topbar{justify-content:flex-start;gap:7px}.mobile-toggle{display:grid;flex:0 0 auto;width:30px;height:30px;place-items:center;border:0;border-radius:6px;color:#34445c;background:transparent}.mobile-toggle svg{width:20px;height:20px}.page-title{flex:1;min-width:0}.page-title h1{font-size:18px}.page-title p{font-size:10px}.top-actions{gap:4px}.top-search input{width:min(105px,26vw)}.notification,.top-date{display:none}.summary-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:7px;margin-bottom:12px}.summary-card{min-height:103px;padding:10px}.summary-icon{width:36px;height:36px}.summary-copy h2{margin-top:7px;font-size:10px}.summary-number{font-size:26px}.summary-note{font-size:9px}.toolbar{align-items:stretch;flex-direction:column}.filters{width:100%;flex-wrap:wrap}.search-field{flex-basis:100%}.filters select{width:100%;flex:1}.primary-button{width:100%}.panel{padding:10px}.table-wrap{overflow-x:auto}table{min-width:820px}.table-footer{align-items:flex-start;flex-direction:column}.pagination{align-self:flex-end}}
    @media(max-width:400px){.summary-grid{grid-template-columns:1fr}.filters select{min-height:38px}.staff-form,.details-list{grid-template-columns:1fr}.field.full,.form-actions,.detail-item.full{grid-column:auto}.staff-name{gap:6px}.staff-avatar{width:31px;height:31px}}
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
      <a class="brand" href="admin dashboard.php"><span class="brand-mark" aria-hidden="true"><svg viewBox="0 0 36 36" fill="none"><path d="M18 2 31 6v11c0 8.5-5.3 13.7-13 17C10.3 30.7 5 25.5 5 17V6L18 2Z" fill="currentColor"/><path d="M16 8h4v7h7v4h-7v7h-4v-7H9v-4h7V8Z" fill="#101b3d"/></svg></span><span><span class="brand-name">HMS</span><span class="brand-caption">Hospital Management System</span></span></a>
      <div class="profile"><div class="avatar" aria-hidden="true"><?= h($adminInitials) ?></div><h2><?= h($adminName) ?></h2><p>Administrator</p></div>
      <nav aria-label="Admin dashboard sections">
        <ul class="nav-list">
          <li><a class="nav-link" href="admin dashboard.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7h-6v7H4a1 1 0 0 1-1-1V10Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg><span class="nav-label">Dashboard</span></a></li>
          <li><a class="nav-link" href="user management.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><circle cx="17" cy="9" r="2.5" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-5a5 5 0 0 1 5 5h-3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Users Management</span></a></li>
          <li><a class="nav-link" href="department-management.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="14" y="3" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="3" y="14" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="14" y="14" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Departments</span></a></li>
          <li><a class="nav-link active" href="staff-management.php" aria-current="page"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="7" r="3" stroke="currentColor" stroke-width="2"/><path d="M5 21v-2a7 7 0 0 1 14 0v2H5Zm7-10v6m-3-3h6" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Staff Management</span></a></li>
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
        <div class="page-title"><h1>Staff Management</h1><p>Welcome back, <?= h($adminName) ?></p></div>
        <div class="top-actions">
          <label class="top-search"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8" stroke="currentColor" stroke-width="2"/><path d="m16 16 5 5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><input id="top-search" type="search" placeholder="Search..." aria-label="Search staff" value="<?= h($search) ?>"></label>
          <span class="notification" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9Zm-8 12h4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
          <time class="top-date" datetime="<?= h(date('Y-m-d')) ?>"><?= h(date('d M Y')) ?></time>
        </div>
      </header>

      <?php if ($message !== ''): ?>
        <p class="flash <?= $messageType === 'error' ? 'error' : '' ?>" role="status"><?= h($message) ?></p>
      <?php endif; ?>

      <section class="summary-grid" aria-label="Staff summary">
        <article class="summary-card"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="8" r="3" fill="currentColor"/><path d="M5 21v-2a7 7 0 0 1 14 0v2H5Z" fill="currentColor"/></svg></span><div class="summary-copy"><h2>Total Staff</h2><div class="summary-number"><?= number_format($totalStaff) ?></div><span class="summary-note">Doctor, nurse and staff accounts</span></div></article>
        <article class="summary-card"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3a5 5 0 0 0-5 5v2H5v9a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-9h-2V8a5 5 0 0 0-5-5Zm-3 7V8a3 3 0 1 1 6 0v2H9Zm4 4v4h-2v-4h2Z" fill="currentColor"/></svg></span><div class="summary-copy"><h2>Doctors</h2><div class="summary-number"><?= number_format($doctorCount) ?></div><span class="summary-note">Registered accounts</span></div></article>
        <article class="summary-card"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 21s-8-4.8-8-11a4.5 4.5 0 0 1 8-2.8A4.5 4.5 0 0 1 20 10c0 6.2-8 11-8 11Z" fill="currentColor"/></svg></span><div class="summary-copy"><h2>Nurses</h2><div class="summary-number"><?= number_format($nurseCount) ?></div><span class="summary-note">Registered accounts</span></div></article>
        <article class="summary-card"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18m-12 4h2m4 0h2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-copy"><h2>Active Staff</h2><div class="summary-number"><?= number_format($activeStaff) ?></div><span class="summary-note<?= $leaveCount > 0 ? ' amber' : '' ?>"><?= number_format($leaveCount) ?> on leave</span></div></article>
      </section>

      <form class="toolbar" id="filter-form" method="get" action="staff-management.php">
        <div class="filters">
          <label class="search-field"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8" stroke="currentColor" stroke-width="2"/><path d="m16 16 5 5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><input id="filter-search" type="search" name="search" placeholder="Search Staff..." aria-label="Search staff by name, email, or staff ID" value="<?= h($search) ?>"></label>
          <select name="role" aria-label="Filter by role"><option value="">All roles</option><?php foreach ($roles as $value => $label): ?><option value="<?= h($value) ?>" <?= $selectedRole === $value ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select>
          <select name="department" aria-label="Filter by department"><option value="">All departments</option><?php foreach ($departments as $department): ?><option value="<?= (int)$department['id'] ?>" <?= $selectedDepartment === (int)$department['id'] ? 'selected' : '' ?>><?= h($department['name']) ?></option><?php endforeach; ?></select>
        </div>
        <button class="primary-button" id="add-staff-button" type="button"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 5v14m-7-7h14" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>Add Staff</button>
      </form>

      <section class="panel" aria-label="Staff directory">
        <div class="table-wrap">
          <table>
            <thead><tr><th scope="col">Staff ID</th><th scope="col">Staff Name</th><th scope="col">Role</th><th scope="col">Department</th><th scope="col">Shift</th><th scope="col">Phone</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead>
            <tbody>
              <?php if (!$staffMembers): ?>
                <tr><td class="empty-state" colspan="8">No staff accounts match these filters. Add a staff member to get started.</td></tr>
              <?php else: ?>
                <?php foreach ($staffMembers as $member): ?>
                  <?php
                    $memberNameParts = preg_split('/\s+/', trim($member['full_name']));
                    $memberInitials = '';
                    foreach (array_slice($memberNameParts, 0, 2) as $part) {
                        if ($part !== '') {
                            $memberInitials .= strtoupper(substr($part, 0, 1));
                        }
                    }
                    $memberData = [
                        'id' => (int)$member['user_id'],
                        'name' => $member['full_name'],
                        'email' => $member['email'],
                        'role' => $member['role'],
                        'employeeNumber' => $member['employee_number'] ?? '',
                        'departmentId' => $member['department_id'] === null ? '' : (int)$member['department_id'],
                        'department' => $member['department_name'] ?? '',
                        'shift' => $member['shift'] ?? '',
                        'phone' => $member['phone'] ?? '',
                        'status' => $member['status']
                    ];
                  ?>
                  <tr>
                    <td class="staff-id"><?= h($member['employee_number'] ?: 'Not assigned') ?></td>
                    <td><span class="staff-name"><span class="staff-avatar" aria-hidden="true"><?= h($memberInitials ?: 'ST') ?></span><?= h($member['full_name']) ?></span></td>
                    <td><span class="role-badge <?= h($member['role']) ?>"><?= h($roles[$member['role']]) ?></span></td>
                    <td><?= h($member['department_name'] ?: 'Not assigned') ?></td>
                    <td><?= h($member['shift'] ?: 'Not set') ?></td>
                    <td><?= h($member['phone'] ?: 'Not provided') ?></td>
                    <td><span class="staff-status<?= $member['status'] === 'On Leave' ? ' leave' : ($member['employee_number'] ? '' : ' unassigned') ?>"><?= h($member['status']) ?></span></td>
                    <td><div class="actions">
                      <button class="table-button view-staff" type="button" data-staff="<?= h(json_encode($memberData, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)) ?>">View</button>
                      <button class="table-button edit-staff" type="button" data-staff="<?= h(json_encode($memberData, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)) ?>"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m14 5 5 5M4 20l4.5-1 10-10a2.1 2.1 0 0 0-3-3l-10 10L4 20Z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>Edit</button>
                    </div></td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
        <div class="table-footer">
          <span>Showing <?= number_format($firstResult) ?>–<?= number_format($lastResult) ?> of <?= number_format($filteredStaff) ?> staff</span>
          <?php if ($totalPages > 1): ?>
            <nav class="pagination" aria-label="Staff pages">
              <a class="page-link <?= $page <= 1 ? 'disabled' : '' ?>" href="<?= h(staffPageUrl($page - 1, $search, $selectedRole, $selectedDepartment)) ?>" aria-label="Previous page">‹</a>
              <?php for ($pageNumber = max(1, $page - 2); $pageNumber <= min($totalPages, $page + 2); $pageNumber++): ?>
                <a class="page-link <?= $pageNumber === $page ? 'current' : '' ?>" href="<?= h(staffPageUrl($pageNumber, $search, $selectedRole, $selectedDepartment)) ?>" <?= $pageNumber === $page ? 'aria-current="page"' : '' ?>><?= $pageNumber ?></a>
              <?php endfor; ?>
              <a class="page-link <?= $page >= $totalPages ? 'disabled' : '' ?>" href="<?= h(staffPageUrl($page + 1, $search, $selectedRole, $selectedDepartment)) ?>" aria-label="Next page">›</a>
            </nav>
          <?php endif; ?>
        </div>
      </section>
      <footer class="footer">© <?= h(date('Y')) ?> Hospital Management System. All rights reserved.</footer>
    </main>
  </div>

  <section class="modal-backdrop" id="staff-modal" role="dialog" aria-modal="true" aria-labelledby="modal-title" hidden>
    <div class="modal">
      <div class="modal-header"><h2 id="modal-title">Add Staff</h2><button class="close-button" id="modal-close" type="button" aria-label="Close form">×</button></div>
      <form class="staff-form" method="post" action="staff-management.php">
        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['staff_management_csrf']) ?>">
        <input type="hidden" name="action" value="save_staff">
        <input type="hidden" name="user_id" id="user-id" value="">
        <div class="field"><label for="employee-number">Staff ID</label><input id="employee-number" name="employee_number" type="text" maxlength="40" placeholder="e.g. STF-006" required></div>
        <div class="field"><label for="staff-role">Role</label><select id="staff-role" name="role" required><?php foreach ($roles as $value => $label): ?><option value="<?= h($value) ?>"><?= h($label) ?></option><?php endforeach; ?></select></div>
        <div class="field full"><label for="full-name">Staff name</label><input id="full-name" name="full_name" type="text" maxlength="150" autocomplete="name" required></div>
        <div class="field full"><label for="email">Email address</label><input id="email" name="email" type="email" maxlength="254" autocomplete="email" required></div>
        <div class="field"><label for="department">Department</label><select id="department" name="department_id"><option value="">Not assigned</option><?php foreach ($departments as $department): ?><option value="<?= (int)$department['id'] ?>"><?= h($department['name']) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="shift">Shift</label><select id="shift" name="shift"><option value="">Not set</option><?php foreach ($validShifts as $shiftOption): ?><option value="<?= h($shiftOption) ?>"><?= h($shiftOption) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="phone">Phone</label><input id="phone" name="phone" type="tel" maxlength="30" autocomplete="tel"></div>
        <div class="field"><label for="status">Status</label><select id="status" name="status" required><option value="Active">Active</option><option value="On Leave">On Leave</option></select></div>
        <div class="field full"><label for="password">Temporary password</label><input id="password" name="password" type="password" minlength="8" autocomplete="new-password"><span class="field-help" id="password-help">At least 8 characters; required for a new staff account.</span></div>
        <div class="form-actions"><button class="secondary-button" id="modal-cancel" type="button">Cancel</button><button class="primary-button" type="submit" id="save-button">Add Staff</button></div>
      </form>
    </div>
  </section>

  <section class="modal-backdrop" id="details-modal" role="dialog" aria-modal="true" aria-labelledby="details-title" hidden>
    <div class="modal">
      <div class="modal-header"><h2 id="details-title">Staff Details</h2><button class="close-button" id="details-close" type="button" aria-label="Close details">×</button></div>
      <div class="details-list">
        <div class="detail-item"><strong>Staff ID</strong><span id="details-id"></span></div>
        <div class="detail-item"><strong>Role</strong><span id="details-role"></span></div>
        <div class="detail-item"><strong>Email</strong><span id="details-email"></span></div>
        <div class="detail-item"><strong>Phone</strong><span id="details-phone"></span></div>
        <div class="detail-item"><strong>Department</strong><span id="details-department"></span></div>
        <div class="detail-item"><strong>Shift</strong><span id="details-shift"></span></div>
        <div class="detail-item"><strong>Status</strong><span id="details-status"></span></div>
        <div class="form-actions"><button class="secondary-button" id="details-done" type="button">Close</button></div>
      </div>
    </div>
  </section>

  <script>
    const staffModal = document.querySelector("#staff-modal");
    const staffForm = staffModal.querySelector("form");
    const modalTitle = document.querySelector("#modal-title");
    const userIdInput = document.querySelector("#user-id");
    const employeeNumberInput = document.querySelector("#employee-number");
    const roleInput = document.querySelector("#staff-role");
    const fullNameInput = document.querySelector("#full-name");
    const emailInput = document.querySelector("#email");
    const departmentInput = document.querySelector("#department");
    const shiftInput = document.querySelector("#shift");
    const phoneInput = document.querySelector("#phone");
    const statusInput = document.querySelector("#status");
    const passwordInput = document.querySelector("#password");
    const passwordHelp = document.querySelector("#password-help");
    const saveButton = document.querySelector("#save-button");
    const detailsModal = document.querySelector("#details-modal");

    function openStaffForm(member) {
      staffForm.reset();
      if (member) {
        modalTitle.textContent = "Edit Staff";
        saveButton.textContent = "Save Changes";
        userIdInput.value = String(member.id);
        employeeNumberInput.value = member.employeeNumber;
        roleInput.value = member.role;
        fullNameInput.value = member.name;
        emailInput.value = member.email;
        departmentInput.value = String(member.departmentId || "");
        shiftInput.value = member.shift;
        phoneInput.value = member.phone;
        statusInput.value = member.status;
        passwordInput.required = false;
        passwordHelp.textContent = "Leave blank to keep the current password.";
      } else {
        modalTitle.textContent = "Add Staff";
        saveButton.textContent = "Add Staff";
        userIdInput.value = "";
        passwordInput.required = true;
        passwordHelp.textContent = "At least 8 characters; required for a new staff account.";
      }
      staffModal.hidden = false;
      employeeNumberInput.focus();
    }

    function closeStaffForm() {
      staffModal.hidden = true;
    }

    function closeDetails() {
      detailsModal.hidden = true;
    }

    document.querySelector("#add-staff-button").addEventListener("click", () => openStaffForm(null));
    document.querySelector("#modal-close").addEventListener("click", closeStaffForm);
    document.querySelector("#modal-cancel").addEventListener("click", closeStaffForm);
    document.querySelectorAll(".edit-staff").forEach((button) => {
      button.addEventListener("click", () => openStaffForm(JSON.parse(button.dataset.staff)));
    });
    document.querySelectorAll(".view-staff").forEach((button) => {
      button.addEventListener("click", () => {
        const member = JSON.parse(button.dataset.staff);
        document.querySelector("#details-title").textContent = member.name;
        document.querySelector("#details-id").textContent = member.employeeNumber || "Not assigned";
        document.querySelector("#details-role").textContent = member.role[0].toUpperCase() + member.role.slice(1);
        document.querySelector("#details-email").textContent = member.email;
        document.querySelector("#details-phone").textContent = member.phone || "Not provided";
        document.querySelector("#details-department").textContent = member.department || "Not assigned";
        document.querySelector("#details-shift").textContent = member.shift || "Not set";
        document.querySelector("#details-status").textContent = member.status;
        detailsModal.hidden = false;
      });
    });
    document.querySelector("#details-close").addEventListener("click", closeDetails);
    document.querySelector("#details-done").addEventListener("click", closeDetails);
    [staffModal, detailsModal].forEach((modal) => {
      modal.addEventListener("click", (event) => {
        if (event.target !== modal) return;
        if (modal === staffModal) closeStaffForm();
        else closeDetails();
      });
    });
    document.addEventListener("keydown", (event) => {
      if (event.key === "Escape") {
        closeStaffForm();
        closeDetails();
      }
    });

    const filterForm = document.querySelector("#filter-form");
    const filterSearch = document.querySelector("#filter-search");
    const topSearch = document.querySelector("#top-search");
    filterSearch.addEventListener("input", () => { topSearch.value = filterSearch.value; });
    topSearch.addEventListener("input", () => { filterSearch.value = topSearch.value; });
    filterForm.addEventListener("change", (event) => {
      if (event.target.name === "role" || event.target.name === "department") event.target.form.requestSubmit();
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
