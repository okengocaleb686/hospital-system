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
$patientSelect = ['p.id', 'p.full_name', 'u.email AS account_email', 'u.password_hash'];
foreach (['patient_number', 'date_of_birth', 'gender', 'email', 'phone', 'address', 'medical_condition', 'blood_type', 'allergies', 'emergency_contact_name', 'emergency_contact_phone'] as $column) {
    if (isset($patientColumns[$column])) {
        $patientSelect[] = 'p.' . $column;
    }
}
$profileStmt = $pdo->prepare(
    'SELECT ' . implode(', ', $patientSelect) . '
     FROM patients p
     JOIN users u ON u.id = p.user_id
     WHERE p.user_id = ? AND u.role = \'patient\'
     LIMIT 1'
);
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
$sections = ['personal' => 'Personal Info', 'medical' => 'Medical Info', 'security' => 'Security', 'notifications' => 'Notifications'];
$section = is_string($_GET['section'] ?? null) ? $_GET['section'] : 'personal';
if (!isset($sections[$section])) {
    $section = 'personal';
}
if (empty($_SESSION['patient_settings_csrf'])) {
    $_SESSION['patient_settings_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['patient_settings_csrf'];
$error = '';
$flash = $_SESSION['patient_settings_flash'] ?? '';
unset($_SESSION['patient_settings_flash']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (!is_string($submittedToken) || !hash_equals($csrfToken, $submittedToken)) {
        http_response_code(400);
        $error = 'Your form session expired. Reload the page and try again.';
    } elseif ($action === 'save_profile') {
        $fullName = is_string($_POST['full_name'] ?? null) ? trim($_POST['full_name']) : '';
        $email = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
        $phone = is_string($_POST['phone'] ?? null) ? trim($_POST['phone']) : '';
        $address = is_string($_POST['address'] ?? null) ? trim($_POST['address']) : '';
        if ($fullName === '' || strlen($fullName) > 150
            || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254
            || $phone === '' || strlen($phone) > 30 || !preg_match('/^[0-9+().\s-]+$/', $phone)
            || strlen($address) > 255) {
            $error = 'Check your name, email, phone number, and address.';
        } else {
            $emailCheck = $pdo->prepare('SELECT COUNT(*) FROM users WHERE email = ? AND id <> ?');
            $emailCheck->execute([$email, $userId]);
            if ((int)$emailCheck->fetchColumn() > 0) {
                $error = 'That email address is already associated with another account.';
            } else {
                $updates = [];
                $params = [];
                foreach (['full_name' => $fullName, 'email' => $email, 'phone' => $phone, 'address' => $address] as $column => $value) {
                    if (isset($patientColumns[$column])) {
                        $updates[] = '`' . $column . '` = NULLIF(?, \'\')';
                        $params[] = $value;
                    }
                }
                try {
                    $pdo->beginTransaction();
                    $updateUser = $pdo->prepare('UPDATE users SET full_name = ?, email = ? WHERE id = ? AND role = \'patient\'');
                    $updateUser->execute([$fullName, $email, $userId]);
                    if ($updates) {
                        $params[] = $patientId;
                        $params[] = $userId;
                        $updatePatient = $pdo->prepare(
                            'UPDATE patients SET ' . implode(', ', $updates) . ' WHERE id = ? AND user_id = ?'
                        );
                        $updatePatient->execute($params);
                    }
                    $pdo->commit();
                    $_SESSION['user_name'] = $fullName;
                    $_SESSION['user_email'] = $email;
                    $_SESSION['patient_settings_flash'] = 'Your profile information has been saved.';
                    header('Location: patient-profile-settings.php?section=personal');
                    exit;
                } catch (PDOException $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    if ($exception->getCode() === '23000') {
                        $error = 'That email address is already associated with another account.';
                    } else {
                        throw $exception;
                    }
                }
            }
        }
    } elseif ($action === 'change_password') {
        $currentPassword = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
        $newPassword = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
        $confirmPassword = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
        if (!password_verify($currentPassword, (string)$patient['password_hash'])) {
            $error = 'The current password is incorrect.';
        } elseif (strlen($newPassword) < 10 || strlen($newPassword) > 200) {
            $error = 'Use a new password between 10 and 200 characters.';
        } elseif (!hash_equals($newPassword, $confirmPassword)) {
            $error = 'The new password and confirmation do not match.';
        } else {
            $updatePassword = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ? AND role = \'patient\'');
            $updatePassword->execute([password_hash($newPassword, PASSWORD_DEFAULT), $userId]);
            $_SESSION['patient_settings_flash'] = 'Your password has been updated.';
            header('Location: patient-profile-settings.php?section=security');
            exit;
        }
    } else {
        http_response_code(400);
        $error = 'Unsupported settings action.';
    }
}

$unreadStmt = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE recipient_id = ? AND read_at IS NULL');
$unreadStmt->execute([$userId]);
$unreadMessages = (int)$unreadStmt->fetchColumn();
$notificationStmt = $pdo->prepare(
    'SELECT title, message, notification_type, created_at, read_at
     FROM notifications WHERE user_id = ?
     ORDER BY created_at DESC, id DESC LIMIT 10'
);
$notificationStmt->execute([$userId]);
$notifications = $notificationStmt->fetchAll();
$tabUrl = static function (string $key): string {
    return 'patient-profile-settings.php?section=' . urlencode($key);
};
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#064a9b">
  <title>Profile Settings | HMS Hospital</title>
  <link rel="stylesheet" href="dashboard-sidebar.css">
  <style>
    :root{font-family:Inter,"Segoe UI",Arial,sans-serif;color:#17243a;background:#f4f6fb;font-synthesis:none;text-rendering:optimizeLegibility;-webkit-font-smoothing:antialiased;--blue:#2874d6;--line:#e7ebf2;--surface:#fff;--shadow:0 4px 14px rgba(30,55,88,.07)}
    *{box-sizing:border-box}body{min-width:320px;min-height:100vh;margin:0}a{color:inherit;text-decoration:none}button,input{font:inherit}
    .app-shell{min-height:100vh;display:grid;grid-template-columns:202px minmax(0,1fr)}.main-content{min-width:0;padding:16px 18px 12px}.topbar{min-height:52px;display:flex;align-items:center;gap:12px;margin:0 2px 13px}.welcome-copy{min-width:0;flex:1}.welcome-copy h1{margin:0;color:#101b39;font-size:23px;font-weight:750;line-height:1.15}.welcome-copy p{margin:5px 0 0;color:#65738a;font-size:12px}.topbar-actions{display:flex;align-items:center;gap:9px;color:#49566b}.topbar-button{position:relative;width:32px;height:32px;display:grid;place-items:center;border:0;border-radius:7px;color:#34445c;background:transparent}.topbar-button svg{width:18px;height:18px}.notification-count{position:absolute;top:-1px;right:-2px;min-width:15px;height:15px;display:grid;place-items:center;padding:0 3px;border:1px solid #fff;border-radius:50%;color:#fff;background:#e34850;font-size:9px}.date-time{font-size:10px;white-space:nowrap}.menu-toggle{display:none}
    .flash{margin-bottom:12px;padding:10px 12px;border:1px solid #c5e8d4;border-radius:8px;color:#176540;background:#e9f8ef;font-size:11px}.flash.error{border-color:#f0c5c5;color:#a33b43;background:#fff0f0}
    .profile-card{max-width:760px;display:flex;align-items:center;gap:15px;margin-bottom:12px;padding:15px 18px;border:1px solid var(--line);border-radius:11px;background:#fff;box-shadow:var(--shadow)}.profile-avatar{width:64px;height:64px;flex:0 0 64px;display:grid;place-items:center;border:3px solid #e8f1ff;border-radius:50%;color:#fff;background:#2874d6;font-size:20px;font-weight:750}.profile-copy{min-width:0;flex:1}.profile-copy h2{margin:0;color:#1b2941;font-size:17px}.profile-copy p{margin:4px 0 0;color:#6b788d;font-size:10px}.blood-group{display:inline-flex;align-items:center;gap:5px;margin-top:8px;color:#36465e;font-size:10px}.blood-group strong{color:#bd4d50}.profile-card a{padding:8px 11px;border-radius:7px;color:#fff;background:#1262c6;font-size:10px;font-weight:650}
    .settings-panel{overflow:hidden;border:1px solid var(--line);border-radius:11px;background:#fff;box-shadow:var(--shadow)}.settings-tabs{display:flex;gap:0;overflow:auto;border-bottom:1px solid #e3e7ed}.settings-tabs a{min-width:125px;padding:13px 15px;border-bottom:3px solid transparent;color:#4f5c70;font-size:10px;font-weight:650;text-align:center;white-space:nowrap}.settings-tabs a.active{border-bottom-color:#2874d6;color:#185cad;background:#f7faff}.settings-content{padding:17px}.settings-content h2{margin:0;color:#1f2c42;font-size:14px}.settings-content>p{margin:5px 0 15px;color:#7a8798;font-size:10px}.form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:13px 16px}.field{display:grid;gap:5px;color:#344158;font-size:10px;font-weight:650}.field input,.field select{width:100%;height:36px;padding:0 10px;border:1px solid #d6dde7;border-radius:6px;outline:0;color:#26364e;background:#fff;font-size:11px;font-weight:400}.field input:focus,.field select:focus{border-color:#438de0;box-shadow:0 0 0 3px rgba(40,116,214,.12)}.field input[readonly]{color:#748196;background:#f7f8fa}.form-actions{display:flex;justify-content:flex-end;gap:8px;margin-top:16px}.button{min-height:35px;display:inline-flex;align-items:center;justify-content:center;padding:0 13px;border:1px solid #d6dde7;border-radius:7px;color:#344158;background:#fff;font-size:10px;font-weight:650;cursor:pointer}.button.primary{border-color:#1262c6;color:#fff;background:#1262c6}.button.primary:hover{background:#084fa7}
    .info-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:9px}.info-item{min-width:0;padding:11px;border:1px solid #e9edf3;border-radius:8px;background:#fafbfd}.info-item strong{display:block;color:#6b788d;font-size:9px;font-weight:600}.info-item span{display:block;margin-top:5px;color:#27364d;font-size:11px;overflow-wrap:anywhere}.subsection{margin-top:17px;padding-top:15px;border-top:1px solid #edf0f4}.subsection h3{margin:0 0 10px;color:#23324a;font-size:12px}.security-note{margin-top:14px;padding:12px;border:1px solid #e5eaf1;border-radius:8px;color:#627187;background:#f7f9fc;font-size:10px;line-height:1.5}.toggle-row{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:12px 0;border-bottom:1px solid #edf0f4}.toggle-row strong{display:block;color:#2d3b52;font-size:10px}.toggle-row span{display:block;margin-top:3px;color:#7a8798;font-size:9px;line-height:1.45}.disabled-switch{width:37px;height:20px;flex:0 0 37px;border-radius:12px;background:#dfe4eb;opacity:.75}.disabled-switch::after{width:14px;height:14px;display:block;margin:3px;border-radius:50%;background:#fff;content:""}
    .notification-list{display:grid;gap:8px}.notification-item{padding:11px;border:1px solid #e9edf3;border-radius:8px;background:#fff}.notification-item.unread{border-left:3px solid #2874d6;background:#f8fbff}.notification-item strong{display:block;color:#27364d;font-size:10px}.notification-item p{margin:4px 0;color:#65738a;font-size:10px;line-height:1.45}.notification-item time{color:#8994a4;font-size:9px}.empty-state{padding:20px;color:#7a8798;font-size:10px;text-align:center}.footer{padding:14px 0 3px;color:#8994a4;font-size:9px;text-align:center}
    @media(max-width:760px){.app-shell{display:block}.main-content{padding:12px 10px}.menu-toggle{display:grid;flex:0 0 auto}.topbar{gap:7px}.welcome-copy h1{font-size:18px}.welcome-copy p{font-size:10px}.topbar-actions{margin-left:auto;gap:3px}.date-time{display:none}}
    @media(max-width:520px){.main-content{padding:10px 8px}.welcome-copy h1{font-size:16px}.profile-card{gap:10px;padding:12px}.profile-avatar{width:49px;height:49px;flex-basis:49px;font-size:16px}.profile-copy h2{font-size:14px}.profile-card a{padding:7px 8px;font-size:9px}.settings-tabs a{min-width:105px;padding:11px 9px;font-size:9px}.settings-content{padding:13px}.form-grid,.info-grid{grid-template-columns:1fr}}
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
        <li><a class="nav-link" href="patient-lab-results.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 3h6m-5 0v7l-6 10a1 1 0 0 0 1 1h14a1 1 0 0 0-1-1l-6-10V3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Lab Results</span></a></li>
        <li><a class="nav-link" href="messages.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 5h16v12H9l-5 4V5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 10h8m-8 4h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Messages</span><?php if ($unreadMessages > 0): ?><span class="nav-count"><?= number_format($unreadMessages) ?></span><?php endif; ?></a></li>
        <li><a class="nav-link active" href="patient-profile-settings.php" aria-current="page"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/><path d="m19 15 2 1-2 4-2-1-2 1v2h-5v-2l-2-1-2 1-2-4 2-1v-2l-2-1 2-4 2 1 2-1V6h5v2l2 1 2-1 2 4-2 1v2Z" stroke="currentColor" stroke-width="1.5"/></svg><span class="nav-label">Profile Settings</span></a></li>
      </ul></nav>
      <div class="sidebar-bottom"><a class="nav-link" href="logout.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5m5-4 4-4-4-4m4 4H9" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Logout</span></a></div>
    </aside>
    <button class="sidebar-backdrop" id="sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>
    <main class="main-content">
      <header class="topbar"><button class="topbar-button menu-toggle" id="menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false" aria-controls="sidebar"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button><div class="welcome-copy"><h1>PROFILE SETTINGS</h1><p>Manage your personal information and account security.</p></div><div class="topbar-actions"><a class="topbar-button" href="messages.php" aria-label="<?= number_format($unreadMessages) ?> unread messages"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9m-8 12h4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg><?php if ($unreadMessages > 0): ?><span class="notification-count"><?= number_format($unreadMessages) ?></span><?php endif; ?></a><time class="date-time" datetime="<?= date('c') ?>"><?= date('d M Y | h:i A') ?></time></div></header>
      <?php if ($flash !== ''): ?><div class="flash" role="status"><?= $h($flash) ?></div><?php endif; ?>
      <?php if ($error !== ''): ?><div class="flash error" role="alert"><?= $h($error) ?></div><?php endif; ?>
      <section class="profile-card" aria-label="Patient account"><div class="profile-avatar" aria-hidden="true"><?= $h($patientInitials) ?></div><div class="profile-copy"><h2><?= $h($patientName) ?></h2><p>Patient ID: <?= $h($patientNumber) ?></p><?php if (!empty($patient['blood_type'])): ?><div class="blood-group">Blood Group: <strong><?= $h($patient['blood_type']) ?></strong></div><?php endif; ?></div><a href="patient-profile-settings.php?section=personal">Edit Profile</a></section>
      <section class="settings-panel">
        <nav class="settings-tabs" aria-label="Profile settings sections"><?php foreach ($sections as $key => $label): ?><a href="<?= $h($tabUrl($key)) ?>" class="<?= $section === $key ? 'active' : '' ?>" <?= $section === $key ? 'aria-current="page"' : '' ?>><?= $h($label) ?></a><?php endforeach; ?></nav>
        <div class="settings-content">
          <?php if ($section === 'personal'): ?>
            <h2>Personal Information</h2><p>Update your contact details. Your date of birth and gender are maintained in your patient record.</p>
            <form method="post"><input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>"><input type="hidden" name="action" value="save_profile">
              <div class="form-grid">
                <label class="field">Full Name<input type="text" name="full_name" maxlength="150" value="<?= $h($patientName) ?>" required></label>
                <label class="field">Date of Birth<input type="text" value="<?= !empty($patient['date_of_birth']) ? $h(date('d M Y', strtotime($patient['date_of_birth']))) : 'Not recorded' ?>" readonly></label>
                <label class="field">Email<input type="email" name="email" maxlength="254" value="<?= $h($patient['account_email']) ?>" required></label>
                <label class="field">Gender<input type="text" value="<?= $h($patient['gender'] ?? 'Not recorded') ?>" readonly></label>
                <label class="field">Phone<input type="tel" name="phone" maxlength="30" value="<?= $h($patient['phone'] ?? '') ?>" required></label>
                <label class="field">Address<input type="text" name="address" maxlength="255" value="<?= $h($patient['address'] ?? '') ?>"></label>
              </div>
              <div class="form-actions"><button class="button" type="reset">Reset</button><button class="button primary" type="submit">Save Changes</button></div>
            </form>
          <?php elseif ($section === 'medical'): ?>
            <h2>Medical Information</h2><p>These details are part of your patient record. Contact your care team to correct clinical information.</p>
            <div class="info-grid">
              <div class="info-item"><strong>Blood Group</strong><span><?= $h($patient['blood_type'] ?? 'Not recorded') ?></span></div>
              <div class="info-item"><strong>Allergies</strong><span><?= $h($patient['allergies'] ?? 'Not recorded') ?></span></div>
              <div class="info-item"><strong>Chronic Conditions</strong><span><?= $h($patient['medical_condition'] ?? 'Not recorded') ?></span></div>
              <div class="info-item"><strong>Emergency Contact</strong><span><?= $h($patient['emergency_contact_name'] ?? 'Not recorded') ?></span></div>
              <div class="info-item"><strong>Emergency Contact Phone</strong><span><?= $h($patient['emergency_contact_phone'] ?? 'Not recorded') ?></span></div>
              <div class="info-item"><strong>Patient ID</strong><span><?= $h($patientNumber) ?></span></div>
            </div>
            <div class="form-actions"><a class="button primary" href="messages.php">Contact Care Team</a></div>
          <?php elseif ($section === 'security'): ?>
            <h2>Security</h2><p>Change your account password. Use a unique password that is difficult to guess.</p>
            <form method="post"><input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>"><input type="hidden" name="action" value="change_password">
              <div class="form-grid">
                <label class="field">Current Password<input type="password" name="current_password" autocomplete="current-password" required></label>
                <span></span>
                <label class="field">New Password<input type="password" name="new_password" minlength="10" maxlength="200" autocomplete="new-password" required><span>Use at least 10 characters.</span></label>
                <label class="field">Confirm New Password<input type="password" name="confirm_password" minlength="10" maxlength="200" autocomplete="new-password" required></label>
              </div>
              <div class="form-actions"><button class="button primary" type="submit">Change Password</button></div>
            </form>
            <div class="security-note"><strong>Two-factor authentication</strong><br>Unavailable: sign-in verification codes are not supported by the current login flow.</div>
          <?php else: ?>
            <h2>Notifications</h2><p>Recent account notifications. Per-category notification preferences are not yet available for patient accounts.</p>
            <div class="notification-list">
              <?php if (!$notifications): ?><div class="empty-state">You have no notifications.</div>
              <?php else: foreach ($notifications as $notification): ?>
                <article class="notification-item<?= empty($notification['read_at']) ? ' unread' : '' ?>"><strong><?= $h($notification['title']) ?></strong><p><?= $h($notification['message']) ?></p><time><?= $notification['created_at'] ? $h(date('d M Y · h:i A', strtotime($notification['created_at']))) : 'Date not recorded' ?></time></article>
              <?php endforeach; endif; ?>
            </div>
          <?php endif; ?>
        </div>
      </section>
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
