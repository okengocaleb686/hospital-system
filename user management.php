<?php
session_start();
require_once __DIR__ . '/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin') {
    header('Location: index.html');
    exit;
}

$adminName = $_SESSION['user_name'] ?? 'Admin User';
$roles = [
    'doctor' => 'Doctor',
    'nurse' => 'Nurse',
    'admin' => 'Admin',
    'staff' => 'Staff',
    'patient' => 'Patient'
];
$roleColors = [
    'doctor' => 'blue',
    'nurse' => 'purple',
    'admin' => 'orange',
    'staff' => 'green',
    'patient' => 'gray'
];

if (empty($_SESSION['user_management_csrf'])) {
    $_SESSION['user_management_csrf'] = bin2hex(random_bytes(32));
}

$message = '';
$messageType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $submittedToken = $_POST['csrf_token'] ?? '';

    if (!is_string($submittedToken) || !hash_equals($_SESSION['user_management_csrf'], $submittedToken)) {
        $message = 'Your form session expired. Please try again.';
        $messageType = 'error';
    } elseif ($action === 'save_user') {
        $rawUserId = $_POST['user_id'] ?? '';
        $userId = is_string($rawUserId) ? filter_var($rawUserId, FILTER_VALIDATE_INT) : false;
        $rawName = $_POST['full_name'] ?? '';
        $fullName = is_string($rawName) ? trim($rawName) : '';
        $rawEmail = $_POST['email'] ?? '';
        $email = is_string($rawEmail) ? trim($rawEmail) : '';
        $role = is_string($_POST['role'] ?? null) ? $_POST['role'] : '';
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        $isEdit = $userId !== false && $userId !== null;

        if ($fullName === '' || strlen($fullName) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || strlen($email) > 254 || !isset($roles[$role])) {
            $message = 'Enter a valid name, email address, and role.';
            $messageType = 'error';
        } elseif ($isEdit && ($userId === false || $userId < 1)) {
            $message = 'Select a valid user to update.';
            $messageType = 'error';
        } elseif ((!$isEdit && strlen($password) < 8) || ($password !== '' && strlen($password) < 8)) {
            $message = 'Passwords must be at least 8 characters long.';
            $messageType = 'error';
        } elseif ($isEdit && $userId === (int)$_SESSION['user_id'] && $role !== 'admin') {
            $message = 'You cannot remove your own administrator access.';
            $messageType = 'error';
        } else {
            try {
                $pdo->beginTransaction();
                $currentRole = null;

                if ($isEdit) {
                    $currentUserStmt = $pdo->prepare('SELECT role FROM users WHERE id = ? FOR UPDATE');
                    $currentUserStmt->execute([$userId]);
                    $currentRole = $currentUserStmt->fetchColumn();
                    if ($currentRole === false) {
                        throw new InvalidArgumentException('This user no longer exists.');
                    }
                }

                if ($isEdit && $currentRole === 'admin' && $role !== 'admin') {
                    $adminStmt = $pdo->query("SELECT id FROM users WHERE role = 'admin' FOR UPDATE");
                    if (count($adminStmt->fetchAll()) <= 1) {
                        throw new InvalidArgumentException('The hospital must keep at least one administrator.');
                    }
                }

                if ($isEdit) {
                    if ($password === '') {
                        $stmt = $pdo->prepare('UPDATE users SET full_name = ?, email = ?, role = ? WHERE id = ?');
                        $stmt->execute([$fullName, $email, $role, $userId]);
                    } else {
                        $stmt = $pdo->prepare('UPDATE users SET full_name = ?, email = ?, role = ?, password_hash = ? WHERE id = ?');
                        $stmt->execute([$fullName, $email, $role, password_hash($password, PASSWORD_DEFAULT), $userId]);
                    }
                    $message = 'User updated successfully.';
                } else {
                    $stmt = $pdo->prepare('INSERT INTO users (full_name, role, email, password_hash) VALUES (?, ?, ?, ?)');
                    $stmt->execute([$fullName, $role, $email, password_hash($password, PASSWORD_DEFAULT)]);
                    $message = 'User added successfully.';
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
                error_log('User management save failed: ' . $e->getMessage());
                $message = $e->getCode() === '23000'
                    ? 'That email address is already in use.'
                    : 'Could not save this user. Please try again.';
                $messageType = 'error';
            }
        }
    } elseif ($action === 'delete_user') {
        $rawUserId = $_POST['user_id'] ?? '';
        $userId = is_string($rawUserId) ? filter_var($rawUserId, FILTER_VALIDATE_INT) : false;

        if ($userId === false || $userId === null || $userId < 1) {
            $message = 'Select a valid user to remove.';
            $messageType = 'error';
        } elseif ($userId === (int)$_SESSION['user_id']) {
            $message = 'You cannot remove your own account.';
            $messageType = 'error';
        } else {
            try {
                $pdo->beginTransaction();
                $currentUserStmt = $pdo->prepare('SELECT role FROM users WHERE id = ? FOR UPDATE');
                $currentUserStmt->execute([$userId]);
                $currentRole = $currentUserStmt->fetchColumn();

                if ($currentRole === false) {
                    throw new InvalidArgumentException('This user no longer exists.');
                }
                if ($currentRole === 'admin') {
                    $adminStmt = $pdo->query("SELECT id FROM users WHERE role = 'admin' FOR UPDATE");
                    if (count($adminStmt->fetchAll()) <= 1) {
                        throw new InvalidArgumentException('The hospital must keep at least one administrator.');
                    }
                }

                $stmt = $pdo->prepare('DELETE FROM users WHERE id = ?');
                $stmt->execute([$userId]);
                $pdo->commit();
                $message = 'User removed successfully.';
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
                error_log('User management delete failed: ' . $e->getMessage());
                $message = 'Could not remove this user. Please try again.';
                $messageType = 'error';
            }
        }
    } else {
        $message = 'The requested action is not valid.';
        $messageType = 'error';
    }
}

$roleCounts = array_fill_keys(array_keys($roles), 0);
$roleCountStmt = $pdo->query('SELECT role, COUNT(*) AS total FROM users GROUP BY role');
foreach ($roleCountStmt->fetchAll() as $row) {
    if (isset($roleCounts[$row['role']])) {
        $roleCounts[$row['role']] = (int)$row['total'];
    }
}
$totalUsers = array_sum($roleCounts);
$staffCount = $roleCounts['admin'] + $roleCounts['staff'];

$search = is_string($_GET['search'] ?? null) ? trim($_GET['search']) : '';
$selectedRole = is_string($_GET['role'] ?? null) ? $_GET['role'] : '';
if (!isset($roles[$selectedRole])) {
    $selectedRole = '';
}
$rawPage = $_GET['page'] ?? 1;
$page = is_string($rawPage) || is_int($rawPage) ? filter_var($rawPage, FILTER_VALIDATE_INT) : false;
$page = $page !== false && $page > 0 ? $page : 1;
$perPage = 5;

$conditions = [];
$params = [];
if ($search !== '') {
    $conditions[] = '(full_name LIKE ? OR email LIKE ?)';
    $params[] = '%' . $search . '%';
    $params[] = '%' . $search . '%';
}
if ($selectedRole !== '') {
    $conditions[] = 'role = ?';
    $params[] = $selectedRole;
}
$where = $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';

$countStmt = $pdo->prepare('SELECT COUNT(*) FROM users' . $where);
$countStmt->execute($params);
$filteredUsers = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($filteredUsers / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$usersStmt = $pdo->prepare(
    'SELECT id, full_name, email, role, created_at FROM users' . $where .
    ' ORDER BY created_at DESC, id DESC LIMIT ' . $perPage . ' OFFSET ' . $offset
);
$usersStmt->execute($params);
$users = $usersStmt->fetchAll();

$segments = [];
$legendColors = ['doctor' => '#1478e8', 'nurse' => '#1c9a70', 'admin' => '#8552d4', 'staff' => '#efa52b', 'patient' => '#9aa8bb'];
$angle = 0;
foreach ($roles as $key => $label) {
    $percentage = $totalUsers > 0 ? ($roleCounts[$key] / $totalUsers) * 100 : 0;
    $nextAngle = $angle + $percentage;
    $segments[] = $legendColors[$key] . ' ' . number_format($angle, 2, '.', '') . '% ' . number_format($nextAngle, 2, '.', '') . '%';
    $angle = $nextAngle;
}
$chartGradient = $totalUsers > 0
    ? 'conic-gradient(' . implode(', ', $segments) . ')'
    : 'conic-gradient(#e8edf4 0 100%)';

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function pageUrl($pageNumber, $search, $role) {
    return '?' . http_build_query(['page' => $pageNumber, 'search' => $search, 'role' => $role]);
}

$initials = '';
$nameParts = preg_split('/\s+/', trim($adminName));
foreach (array_slice($nameParts, 0, 2) as $part) {
    if ($part !== '') {
        $initials .= strtoupper(substr($part, 0, 1));
    }
}
if ($initials === '') {
    $initials = 'AU';
}
$firstResult = $filteredUsers === 0 ? 0 : $offset + 1;
$lastResult = min($offset + $perPage, $filteredUsers);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#082c60">
  <title>User Management | HMS Hospital</title>
  <style>
    :root{font-family:Inter,"Segoe UI",Arial,sans-serif;color:#17243a;background:#f3f6fb;font-synthesis:none;text-rendering:optimizeLegibility;-webkit-font-smoothing:antialiased;--navy:#082c60;--blue:#1478e8;--muted:#78859a;--line:#e8edf4;--shadow:0 3px 12px rgba(30,55,88,.055)}
    *{box-sizing:border-box}body{min-width:320px;min-height:100vh;margin:0}button,input,select{font:inherit}a{color:inherit}.app-shell{min-height:100vh;display:grid;grid-template-columns:180px minmax(0,1fr)}
.sidebar{position:sticky;top:0;height:100vh;display:flex;flex-direction:column;padding:17px 10px;color:#fff;background:linear-gradient(180deg,#121c40,#0c1737 72%,#101a3c)}.brand{display:flex;align-items:center;gap:7px;padding:0 4px;color:#fff;text-decoration:none}.brand-mark{width:37px;height:40px;display:grid;place-items:center}.brand-mark svg{width:36px;height:36px}.brand-name{display:block;font-size:23px;font-weight:730;line-height:1}.brand-caption{display:block;margin-top:3px;font-size:8px;white-space:nowrap}.profile{display:flex;align-items:center;gap:9px;margin:20px 2px;padding:0 4px}.avatar{width:40px;height:40px;display:grid;place-items:center;border-radius:50%;color:#fff;background:#e58a42;font-size:12px;font-weight:700}.profile h2{margin:0 0 3px;font-size:12px}.profile p{margin:0;color:#aab8d5;font-size:10px}.nav-list{display:grid;gap:3px;margin:0;padding:0;list-style:none}.nav-link{min-height:35px;display:flex;align-items:center;gap:9px;padding:0 9px;border-radius:7px;color:#e0e6f4;font-size:10px;text-decoration:none}.nav-link:hover{color:#fff;background:rgba(255,255,255,.09)}.nav-link.active{color:#fff;background:#f07830;box-shadow:0 5px 14px rgba(240,120,48,.22)}.nav-link svg{width:17px;height:17px;flex:0 0 auto}.sidebar-bottom{margin-top:auto;padding-top:10px}.sidebar-divider{height:1px;margin:0 6px 8px;background:rgba(255,255,255,.17)}
    .main{min-width:0;padding:14px 22px 10px}.topbar{min-height:42px;display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:12px}.title h1{margin:0;font-size:20px;font-weight:740}.title p{margin:3px 0 0;color:var(--muted);font-size:12px}.top-actions{display:flex;align-items:center;gap:14px}.global-search{position:relative}.global-search svg{position:absolute;top:50%;left:10px;width:15px;height:15px;color:#8d99aa;transform:translateY(-50%);pointer-events:none}.global-search input{width:190px;height:32px;padding:0 10px 0 31px;border:1px solid #dfe5ed;border-radius:9px;outline:none;background:#fff;font-size:10px}.global-search input:focus,.filters input:focus,.filters select:focus{border-color:#4285d1;box-shadow:0 0 0 3px rgba(40,103,199,.12)}.top-icon{width:30px;height:30px;display:grid;place-items:center;border:0;border-radius:6px;color:#34445c;background:transparent}.top-icon svg{width:19px;height:19px}.datetime{color:#49566b;font-size:10px;white-space:nowrap}
    .summary-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin-bottom:10px}.summary-bottom{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;margin-bottom:13px}.summary-card{min-width:0;min-height:84px;display:flex;align-items:center;gap:12px;padding:12px;border:1px solid #edf1f6;border-radius:10px;box-shadow:var(--shadow)}.summary-card:nth-child(4n+1){background:#e5f1ff}.summary-card:nth-child(4n+2){background:#e3f7ed}.summary-card:nth-child(4n+3){background:#f0e9ff}.summary-card:nth-child(4n){background:#fff2dc}.summary-bottom .summary-card{min-height:88px;background:#dff5f0}.summary-icon{width:44px;height:44px;flex:0 0 auto;display:grid;place-items:center;border-radius:50%;color:#1478e8;background:rgba(255,255,255,.48)}.summary-card:nth-child(4n+2) .summary-icon{color:#168d60}.summary-card:nth-child(4n+3) .summary-icon{color:#8050c8}.summary-card:nth-child(4n) .summary-icon{color:#dc841c}.summary-icon svg{width:23px;height:23px}.summary-info{min-width:0}.summary-info h2{margin:0 0 3px;font-size:11px;font-weight:600}.summary-value{font-size:22px;font-weight:750;line-height:1.1}.summary-note{display:block;margin-top:4px;color:#31875f;font-size:9px}
    .toolbar{display:flex;align-items:center;gap:9px;margin-bottom:12px;padding:7px;border:1px solid #edf1f6;border-radius:10px;background:#fff;box-shadow:var(--shadow)}.filters{min-width:0;flex:1;display:flex;gap:9px}.filters input,.filters select{height:38px;padding:0 11px;border:1px solid #dfe5ed;border-radius:7px;outline:none;color:#344258;background:#fff;font-size:11px}.filters input{width:min(330px,50%)}.filters select{min-width:150px}.primary-button{min-height:38px;display:inline-flex;align-items:center;justify-content:center;gap:7px;padding:0 16px;border:0;border-radius:7px;color:#fff;background:#1478e8;font-size:11px;font-weight:700;cursor:pointer}.primary-button:hover{background:#0968d3}.primary-button svg{width:17px;height:17px}
    .content-grid{display:grid;grid-template-columns:minmax(0,1fr) 260px;align-items:stretch;gap:12px}.panel{min-width:0;padding:14px;border:1px solid #edf1f6;border-radius:10px;background:#fff;box-shadow:var(--shadow)}.table-panel{display:flex;flex-direction:column}.panel-title{margin:1px 0 13px;font-size:15px;font-weight:720}.table-wrap{width:100%;overflow-x:auto}table{width:100%;border-collapse:collapse;text-align:left}th{padding:10px 8px;color:#6b778b;background:#f5f7fb;font-size:10px;font-weight:650;white-space:nowrap}th:first-child{border-radius:6px 0 0 6px}th:last-child{border-radius:0 6px 6px 0}td{padding:9px 8px;border-bottom:1px solid #edf0f4;color:#344258;font-size:10px;white-space:nowrap}tbody tr:last-child td{border-bottom:0}.user-name{font-weight:650;color:#243148}.user-email{color:#69768a}.role-badge,.status-badge{display:inline-flex;align-items:center;padding:5px 8px;border-radius:6px;font-size:9px;font-weight:650}.role-blue{color:#176bc4;background:#e4efff}.role-purple{color:#7a42b9;background:#f0e6ff}.role-orange{color:#a96019;background:#fff0d9}.role-green{color:#18734d;background:#e0f5e9}.role-gray{color:#556174;background:#eef1f5}.status-badge{color:#237a53;background:#e3f5eb}.actions{display:flex;align-items:center;gap:4px}.icon-button{width:27px;height:27px;display:grid;place-items:center;border:0;border-radius:6px;color:#637187;background:transparent;cursor:pointer}.icon-button:hover{color:#1478e8;background:#edf4ff}.icon-button.delete:hover{color:#c33d4b;background:#fff0f1}.icon-button svg{width:15px;height:15px}.empty-state{padding:28px 12px;color:#78859a;font-size:11px;text-align:center}.table-footer{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-top:auto;padding-top:13px;color:#667388;font-size:10px}.pagination{display:flex;align-items:center;gap:5px}.page-link{min-width:31px;height:31px;display:grid;place-items:center;padding:0 7px;border:1px solid #dce3ed;border-radius:7px;color:#344258;background:#fff;font-size:10px;text-decoration:none}.page-link:hover,.page-link.current{border-color:#1478e8;color:#fff;background:#1478e8}.page-link.disabled{color:#aab3c0;background:#f6f7f9;pointer-events:none}.chart-panel h2{margin:1px 0 15px;font-size:16px}.chart-area{display:grid;justify-items:center;gap:17px;padding:6px 0 8px}.donut{width:170px;height:170px;display:grid;place-items:center;border-radius:50%;background:<?= h($chartGradient) ?>}.donut-inner{width:105px;height:105px;display:grid;align-content:center;justify-items:center;border-radius:50%;background:#fff}.donut-inner strong{font-size:27px;line-height:1}.donut-inner span{margin-top:5px;color:#78859a;font-size:11px}.legend{width:min(100%,205px);display:grid;gap:9px;margin:0;padding:0;list-style:none}.legend li{display:grid;grid-template-columns:9px 1fr auto;align-items:center;gap:7px;color:#4f5c70;font-size:10px}.legend-dot{width:9px;height:9px;border-radius:50%}.legend strong{color:#344258;font-size:10px}.flash{margin:0 0 11px;padding:10px 12px;border-radius:7px;color:#21734f;background:#e5f5ec;font-size:11px}.flash.error{color:#a1323e;background:#fff0f1}
    .modal-backdrop{position:fixed;z-index:50;inset:0;display:grid;place-items:center;padding:16px;background:rgba(12,27,46,.48)}.modal-backdrop[hidden]{display:none}.modal{width:min(480px,100%);max-height:calc(100vh - 32px);overflow-y:auto;border-radius:11px;background:#fff;box-shadow:0 18px 50px rgba(20,40,70,.24)}.modal-header{display:flex;align-items:center;justify-content:space-between;padding:15px 17px;border-bottom:1px solid var(--line)}.modal-header h2{margin:0;font-size:16px}.close-button{width:30px;height:30px;border:0;border-radius:6px;color:#657187;background:#f1f4f8;font-size:18px;cursor:pointer}.user-form{display:grid;grid-template-columns:1fr 1fr;gap:12px;padding:17px}.field{display:grid;gap:5px}.field.full{grid-column:1/-1}.field label{color:#4b5870;font-size:10px;font-weight:700}.field input,.field select{width:100%;min-height:38px;padding:8px 9px;border:1px solid #dfe6ef;border-radius:6px;color:#263248;background:#fff;font-size:11px}.field-help{color:#7b8798;font-size:9px}.form-actions{grid-column:1/-1;display:flex;justify-content:flex-end;gap:8px;padding-top:4px}.secondary-button{min-height:36px;padding:0 12px;border:1px solid #dfe6ef;border-radius:6px;color:#59677b;background:#fff;font-size:10px;font-weight:650;cursor:pointer}
    .footer{padding:12px 0 0;color:#8994a4;font-size:9px;text-align:center}.mobile-toggle,.sidebar-backdrop{display:none}
    @media(max-width:1100px){.main{padding-right:14px;padding-left:14px}.content-grid{grid-template-columns:minmax(0,1fr) 230px}.summary-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
    @media(max-width:760px){.app-shell{display:block}.sidebar{position:fixed;z-index:30;left:0;top:0;width:255px;transform:translateX(-105%);transition:transform .2s ease}.sidebar.open{transform:translateX(0)}.sidebar-backdrop{position:fixed;z-index:20;inset:0;display:block;border:0;background:rgba(12,27,46,.42)}.sidebar-backdrop[hidden]{display:none}.main{padding:12px 11px}.topbar{justify-content:flex-start;gap:9px}.mobile-toggle{display:grid;flex:0 0 auto;width:30px;height:30px;place-items:center;border:0;border-radius:6px;color:#34445c;background:transparent}.mobile-toggle svg{width:20px;height:20px}.title{flex:1;min-width:0}.title h1{font-size:16px}.title p{font-size:10px}.top-actions{gap:4px}.global-search input{width:min(145px,30vw)}.datetime{display:none}.summary-grid{gap:7px}.summary-card{min-height:74px;padding:9px;gap:8px}.summary-icon{width:35px;height:35px}.summary-value{font-size:19px}.summary-bottom .summary-card{min-height:74px}.toolbar{align-items:stretch;flex-direction:column}.filters{width:100%}.filters input{width:50%;flex:1}.filters select{min-width:0;flex:1}.primary-button{width:100%}.content-grid{grid-template-columns:minmax(0,1fr)}.chart-area{grid-template-columns:auto 1fr;justify-items:center;gap:16px}.donut{width:135px;height:135px}.donut-inner{width:85px;height:85px}.donut-inner strong{font-size:23px}.legend{min-width:0}.table-footer{align-items:flex-start;flex-direction:column}.pagination{align-self:flex-end}}
    @media(max-width:400px){.summary-grid{grid-template-columns:1fr}.summary-bottom{grid-template-columns:1fr}.filters{flex-direction:column}.filters input,.filters select{width:100%;min-height:37px}.chart-area{grid-template-columns:1fr}.user-form{grid-template-columns:1fr}.field.full{grid-column:auto}.form-actions{grid-column:auto}}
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
      <a class="brand" href="admin dashboard.php">
        <span class="brand-mark" aria-hidden="true"><svg viewBox="0 0 36 36" fill="none"><path d="M18 2 31 6v11c0 8.5-5.3 13.7-13 17C10.3 30.7 5 25.5 5 17V6L18 2Z" fill="currentColor"/><path d="M16 8h4v7h7v4h-7v7h-4v-7H9v-4h7V8Z" fill="#082c60"/></svg></span>
        <span><span class="brand-name">HMS</span><span class="brand-caption">Hospital Management System</span></span>
      </a>
      <div class="profile"><div class="avatar" aria-hidden="true"><?= h($initials) ?></div><h2><?= h($adminName) ?></h2><p>Administrator</p><span class="online">Online</span></div>
      <nav aria-label="Admin dashboard sections">
        <ul class="nav-list">
          <li><a class="nav-link" href="admin dashboard.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7h-6v7H4a1 1 0 0 1-1-1V10Z" fill="currentColor"/></svg><span class="nav-label">Dashboard</span></a></li>
          <li><a class="nav-link active" href="user management.php" aria-current="page"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><circle cx="17" cy="9" r="2.5" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-5a5 5 0 0 1 5 5h-3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Users Management</span></a></li>
          <li><a class="nav-link" href="department-management.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="14" y="3" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="3" y="14" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="14" y="14" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Departments</span></a></li>
          <li><a class="nav-link" href="staff-management.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="7" r="3" stroke="currentColor" stroke-width="2"/><path d="M5 21v-2a7 7 0 0 1 14 0v2H5Zm7-10v6m-3-3h6" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Staff Management</span></a></li>
          <li><a class="nav-link" href="admin dashboard.php#registrations"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 3h10l4 4v14H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z" stroke="currentColor" stroke-width="2"/><path d="M14 3v5h5M8 13h8m-8 4h8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Patient Records</span></a></li>
          <li><a class="nav-link" href="admin dashboard.php#appointments"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Appointments</span></a></li>
          <li><a class="nav-link" href="billing-payments.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="6" width="18" height="14" rx="2" stroke="currentColor" stroke-width="2"/><path d="M3 10h18m-9 4h4m-12-8V4h15v2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Billing &amp; Payments</span></a></li>
          <li><a class="nav-link" href="inventory.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 3 9 5v8l-9 5-9-5V8l9-5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="m3 8 9 5 9-5m-9 5v8" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg><span class="nav-label">Inventory (Pharmacy)</span></a></li>
          <li><a class="nav-link" href="laboratory.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 3h6m-5 0v7l-5 9a1.5 1.5 0 0 0 1.3 2h11.4a1.5 1.5 0 0 0 1.3-2l-5-9V3m-7 12h12" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="nav-label">Laboratory</span></a></li>
          <li><a class="nav-link" href="reports-analytics.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 20V11m8 9V4m8 16v-6" stroke="currentColor" stroke-width="3" stroke-linecap="round"/><path d="M2 21h20" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Reports &amp; Analytics</span></a></li>
          <li><a class="nav-link" href="system-settings.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 3 2 1 2-.3 1 2 2 1-.3 2 1 2-1 2 .3 2-2 1-1 2-2-.3-2 1-2-1-2 .3-1-2-2-1 .3-2-1-2 1-2-.3-2 2-1 1-2 2 .3 2-1Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">System Settings</span></a></li>
        </ul>
      </nav>
      <div class="sidebar-bottom"><div class="sidebar-divider"></div><a class="nav-link" href="logout.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5m5-4 4-4-4-4m4 4H9" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="nav-label">Logout</span></a></div>
    </aside>
    <button class="sidebar-backdrop" id="sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>

    <main class="main">
      <header class="topbar">
        <button class="mobile-toggle" id="menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        <div class="title"><h1>User Management</h1><p>Welcome back, <?= h($adminName) ?> <span aria-hidden="true">👋</span></p></div>
        <div class="top-actions">
          <label class="global-search"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8" stroke="currentColor" stroke-width="2"/><path d="m16 16 5 5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><input id="top-search" type="search" placeholder="Search..." aria-label="Search users" value="<?= h($search) ?>"></label>
          <span class="top-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M7 3v4m10-4v4M3 10h18m-12 4h2m4 0h2" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg></span>
          <time class="datetime" datetime="<?= h(date('c')) ?>"><?= h(date('d M Y | h:i A')) ?></time>
        </div>
      </header>

      <?php if ($message !== ''): ?>
        <p class="flash <?= $messageType === 'error' ? 'error' : '' ?>" role="status"><?= h($message) ?></p>
      <?php endif; ?>

      <section class="summary-grid" aria-label="User summary">
        <article class="summary-card"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><circle cx="17" cy="9" r="2.5" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-5a5 5 0 0 1 5 5h-3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-info"><h2>Total Users</h2><div class="summary-value"><?= number_format($totalUsers) ?></div><span class="summary-note">Across all account roles</span></div></article>
        <article class="summary-card"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="7" r="3" stroke="currentColor" stroke-width="2"/><path d="M5 21v-2a7 7 0 0 1 14 0v2H5Zm7-11v5m-2.5-2.5h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-info"><h2>Doctors</h2><div class="summary-value"><?= number_format($roleCounts['doctor']) ?></div><span class="summary-note">Registered accounts</span></div></article>
        <article class="summary-card"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="4" y="3" width="16" height="18" rx="2" stroke="currentColor" stroke-width="2"/><path d="M9 3v3m6-3v3M4 9h16m-11 4h2m3 0h2m-7 4h2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-info"><h2>Nurses</h2><div class="summary-value"><?= number_format($roleCounts['nurse']) ?></div><span class="summary-note">Registered accounts</span></div></article>
        <article class="summary-card"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="6" width="18" height="14" rx="2" stroke="currentColor" stroke-width="2"/><path d="M3 10h18m-9 4h4m-12-8V4h15v2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-info"><h2>Admin &amp; Staff</h2><div class="summary-value"><?= number_format($staffCount) ?></div><span class="summary-note">Registered accounts</span></div></article>
      </section>
      <section class="summary-bottom" aria-label="Account availability">
        <article class="summary-card"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="8" r="3" stroke="currentColor" stroke-width="2"/><path d="M5 21v-2a7 7 0 0 1 14 0v2H5Zm4-10 2 2 4-4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="summary-info"><h2>Active Accounts</h2><div class="summary-value"><?= number_format($totalUsers) ?></div><span class="summary-note">All current accounts can sign in</span></div></article>
        <article class="summary-card"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 3h10l4 4v14H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z" stroke="currentColor" stroke-width="2"/><path d="M14 3v5h5M8 13h8m-8 4h8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-info"><h2>Patient Accounts</h2><div class="summary-value"><?= number_format($roleCounts['patient']) ?></div><span class="summary-note">Registered patient logins</span></div></article>
      </section>

      <form class="toolbar" id="filter-form" method="get" action="user management.php">
        <div class="filters">
          <input id="filter-search" type="search" name="search" placeholder="Search by name or email..." aria-label="Search by name or email" value="<?= h($search) ?>">
          <select name="role" aria-label="Filter by role">
            <option value="">All roles</option>
            <?php foreach ($roles as $value => $label): ?>
              <option value="<?= h($value) ?>" <?= $selectedRole === $value ? 'selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <button class="primary-button" id="add-user-button" type="button"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 5v14m-7-7h14" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>Add New User</button>
      </form>

      <section class="content-grid" aria-label="User accounts">
        <article class="panel table-panel">
          <h2 class="panel-title">All Users</h2>
          <div class="table-wrap">
            <table>
              <thead><tr><th scope="col">Name</th><th scope="col">Email</th><th scope="col">Role</th><th scope="col">Created</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead>
              <tbody>
                <?php if (!$users): ?>
                  <tr><td class="empty-state" colspan="6">No users match these filters.</td></tr>
                <?php else: ?>
                  <?php foreach ($users as $user): ?>
                    <?php $userData = ['id' => (int)$user['id'], 'name' => $user['full_name'], 'email' => $user['email'], 'role' => $user['role']]; ?>
                    <tr>
                      <td><span class="user-name"><?= h($user['full_name']) ?></span></td>
                      <td class="user-email"><?= h($user['email']) ?></td>
                      <td><span class="role-badge role-<?= h($roleColors[$user['role']] ?? 'gray') ?>"><?= h($roles[$user['role']] ?? ucfirst($user['role'])) ?></span></td>
                      <td><time datetime="<?= h(date('Y-m-d', strtotime($user['created_at']))) ?>"><?= h(date('d M Y', strtotime($user['created_at']))) ?></time></td>
                      <td><span class="status-badge">Active</span></td>
                      <td><div class="actions">
                        <button class="icon-button edit-user" type="button" aria-label="Edit <?= h($user['full_name']) ?>" data-user="<?= h(json_encode($userData, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)) ?>"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m14 5 5 5M4 20l4.5-1 10-10a2.1 2.1 0 0 0-3-3l-10 10L4 20Z" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></button>
                        <form method="post" action="user management.php<?= $search !== '' || $selectedRole !== '' ? '?' . h(http_build_query(['search' => $search, 'role' => $selectedRole, 'page' => $page])) : '' ?>" onsubmit="return confirm('Remove this user account? This cannot be undone.');">
                          <input type="hidden" name="csrf_token" value="<?= h($_SESSION['user_management_csrf']) ?>"><input type="hidden" name="action" value="delete_user"><input type="hidden" name="user_id" value="<?= (int)$user['id'] ?>">
                          <button class="icon-button delete" type="submit" aria-label="Remove <?= h($user['full_name']) ?>"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 7h16m-10 4v6m4-6v6M6 7l1 14h10l1-14M9 7V4h6v3" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></button>
                        </form>
                      </div></td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
          <div class="table-footer">
            <span>Showing <?= number_format($firstResult) ?>–<?= number_format($lastResult) ?> of <?= number_format($filteredUsers) ?> users</span>
            <?php if ($totalPages > 1): ?>
              <nav class="pagination" aria-label="User list pages">
                <a class="page-link <?= $page <= 1 ? 'disabled' : '' ?>" href="<?= h(pageUrl($page - 1, $search, $selectedRole)) ?>" aria-label="Previous page">‹</a>
                <?php for ($pageNumber = max(1, $page - 2); $pageNumber <= min($totalPages, $page + 2); $pageNumber++): ?>
                  <a class="page-link <?= $pageNumber === $page ? 'current' : '' ?>" href="<?= h(pageUrl($pageNumber, $search, $selectedRole)) ?>" <?= $pageNumber === $page ? 'aria-current="page"' : '' ?>><?= $pageNumber ?></a>
                <?php endfor; ?>
                <a class="page-link <?= $page >= $totalPages ? 'disabled' : '' ?>" href="<?= h(pageUrl($page + 1, $search, $selectedRole)) ?>" aria-label="Next page">›</a>
              </nav>
            <?php endif; ?>
          </div>
        </article>
        <aside class="panel chart-panel" aria-label="Role distribution">
          <h2>Role Distribution</h2>
          <div class="chart-area">
            <div class="donut" role="img" aria-label="<?= h($totalUsers . ' total user accounts by role') ?>"><div class="donut-inner"><strong><?= number_format($totalUsers) ?></strong><span>Total users</span></div></div>
            <ul class="legend">
              <?php foreach ($roles as $key => $label): ?>
                <li><span class="legend-dot" style="background:<?= h($legendColors[$key]) ?>"></span><span><?= h($label) ?></span><strong><?= number_format($roleCounts[$key]) ?></strong></li>
              <?php endforeach; ?>
            </ul>
          </div>
        </aside>
      </section>
      <footer class="footer">© <?= h(date('Y')) ?> Hospital Management System. All rights reserved.</footer>
    </main>
  </div>

  <section class="modal-backdrop" id="user-modal" role="dialog" aria-modal="true" aria-labelledby="modal-title" hidden>
    <div class="modal">
      <div class="modal-header"><h2 id="modal-title">Add New User</h2><button class="close-button" id="modal-close" type="button" aria-label="Close form">×</button></div>
      <form class="user-form" method="post" action="user management.php">
        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['user_management_csrf']) ?>">
        <input type="hidden" name="action" id="form-action" value="save_user">
        <input type="hidden" name="user_id" id="form-user-id" value="">
        <div class="field full"><label for="full-name">Full name</label><input id="full-name" name="full_name" type="text" maxlength="150" autocomplete="name" required></div>
        <div class="field full"><label for="email">Email address</label><input id="email" name="email" type="email" maxlength="254" autocomplete="email" required></div>
        <div class="field"><label for="role">Role</label><select id="role" name="role" required><?php foreach ($roles as $value => $label): ?><option value="<?= h($value) ?>"><?= h($label) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="password">Password</label><input id="password" name="password" type="password" minlength="8" autocomplete="new-password"><span class="field-help" id="password-help">At least 8 characters; required for new users.</span></div>
        <div class="form-actions"><button class="secondary-button" id="modal-cancel" type="button">Cancel</button><button class="primary-button" type="submit" id="save-button">Add User</button></div>
      </form>
    </div>
  </section>

  <script>
    const userModal = document.querySelector("#user-modal");
    const userForm = userModal.querySelector("form");
    const modalTitle = document.querySelector("#modal-title");
    const userIdInput = document.querySelector("#form-user-id");
    const fullNameInput = document.querySelector("#full-name");
    const emailInput = document.querySelector("#email");
    const roleInput = document.querySelector("#role");
    const passwordInput = document.querySelector("#password");
    const passwordHelp = document.querySelector("#password-help");
    const saveButton = document.querySelector("#save-button");

    function openUserModal(user) {
      userForm.reset();
      if (user) {
        modalTitle.textContent = "Edit User";
        saveButton.textContent = "Save Changes";
        userIdInput.value = String(user.id);
        fullNameInput.value = user.name;
        emailInput.value = user.email;
        roleInput.value = user.role;
        passwordInput.required = false;
        passwordHelp.textContent = "Leave blank to keep the current password.";
      } else {
        modalTitle.textContent = "Add New User";
        saveButton.textContent = "Add User";
        userIdInput.value = "";
        passwordInput.required = true;
        passwordHelp.textContent = "At least 8 characters; required for new users.";
      }
      userModal.hidden = false;
      fullNameInput.focus();
    }

    function closeUserModal() {
      userModal.hidden = true;
    }

    document.querySelector("#add-user-button").addEventListener("click", () => openUserModal(null));
    document.querySelector("#modal-close").addEventListener("click", closeUserModal);
    document.querySelector("#modal-cancel").addEventListener("click", closeUserModal);
    userModal.addEventListener("click", (event) => {
      if (event.target === userModal) closeUserModal();
    });
    document.querySelectorAll(".edit-user").forEach((button) => {
      button.addEventListener("click", () => openUserModal(JSON.parse(button.dataset.user)));
    });
    document.addEventListener("keydown", (event) => {
      if (event.key === "Escape" && !userModal.hidden) closeUserModal();
    });
    const filterForm = document.querySelector("#filter-form");
    const filterSearch = document.querySelector("#filter-search");
    const topSearch = document.querySelector("#top-search");
    filterSearch.addEventListener("input", () => { topSearch.value = filterSearch.value; });
    topSearch.addEventListener("input", () => { filterSearch.value = topSearch.value; });
    filterForm.addEventListener("change", (event) => {
      if (event.target.name === "role") event.target.form.requestSubmit();
    });
    [topSearch, filterSearch].forEach((input) => {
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
