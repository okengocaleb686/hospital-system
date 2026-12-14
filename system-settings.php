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

function loadSystemSettings(PDO $pdo) {
    $values = [];
    foreach ($pdo->query('SELECT setting_key, setting_value FROM system_settings')->fetchAll() as $row) {
        $values[$row['setting_key']] = $row['setting_value'];
    }
    return $values;
}

function saveSystemSettings(PDO $pdo, $settings, $userId) {
    $stmt = $pdo->prepare(
        'INSERT INTO system_settings (setting_key, setting_value, updated_by)
         VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)'
    );
    $pdo->beginTransaction();
    try {
        foreach ($settings as $key => $value) {
            $stmt->execute([$key, $value, $userId]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

$allowedSections = ['general', 'profile', 'roles', 'notifications', 'security', 'backup', 'appearance'];
$section = is_string($_GET['section'] ?? null) ? $_GET['section'] : 'profile';
if (!in_array($section, $allowedSections, true)) {
    $section = 'profile';
}
if (empty($_SESSION['system_settings_csrf'])) {
    $_SESSION['system_settings_csrf'] = bin2hex(random_bytes(32));
}
$message = $_SESSION['settings_flash'] ?? '';
$messageType = $_SESSION['settings_flash_type'] ?? 'success';
unset($_SESSION['settings_flash'], $_SESSION['settings_flash_type']);

if (isset($_GET['export']) && $_GET['export'] === 'configuration') {
    $settings = loadSystemSettings($pdo);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="hms-configuration.csv"');
    $output = fopen('php://output', 'w');
    if ($output === false) {
        throw new RuntimeException('Could not open the configuration output stream.');
    }
    fputcsv($output, ['Setting', 'Value']);
    foreach ($settings as $key => $value) {
        if (in_array($key, ['hospital_name', 'hospital_address', 'hospital_phone', 'hospital_email', 'working_hours', 'language', 'timezone', 'email_notifications', 'sms_alerts', 'dark_mode'], true)) {
            fputcsv($output, [$key, $value]);
        }
    }
    fclose($output);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (!is_string($token) || !hash_equals($_SESSION['system_settings_csrf'], $token)) {
        $message = 'Your form session expired. Please try again.';
        $messageType = 'error';
    } elseif ($action === 'save_profile') {
        $profile = [
            'hospital_name' => is_string($_POST['hospital_name'] ?? null) ? trim($_POST['hospital_name']) : '',
            'hospital_address' => is_string($_POST['hospital_address'] ?? null) ? trim($_POST['hospital_address']) : '',
            'hospital_phone' => is_string($_POST['hospital_phone'] ?? null) ? trim($_POST['hospital_phone']) : '',
            'hospital_email' => is_string($_POST['hospital_email'] ?? null) ? trim($_POST['hospital_email']) : '',
            'working_hours' => is_string($_POST['working_hours'] ?? null) ? trim($_POST['working_hours']) : ''
        ];
        if ($profile['hospital_name'] === '' || strlen($profile['hospital_name']) > 150
            || strlen($profile['hospital_address']) > 255 || strlen($profile['hospital_phone']) > 30
            || strlen($profile['hospital_email']) > 254
            || ($profile['hospital_email'] !== '' && !filter_var($profile['hospital_email'], FILTER_VALIDATE_EMAIL))
            || strlen($profile['working_hours']) > 255) {
            $message = 'Check the hospital name, contact details, and field lengths.';
            $messageType = 'error';
        } else {
            $upload = $_FILES['hospital_logo'] ?? null;
            $logoPath = null;
            $uploadError = '';
            if ($upload && $upload['error'] !== UPLOAD_ERR_NO_FILE) {
                if ($upload['error'] !== UPLOAD_ERR_OK || $upload['size'] > 2 * 1024 * 1024 || !is_uploaded_file($upload['tmp_name'])) {
                    $uploadError = 'Logo upload failed. Choose an image smaller than 2 MB.';
                } else {
                    $finfo = new finfo(FILEINFO_MIME_TYPE);
                    $mime = $finfo->file($upload['tmp_name']);
                    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                    $imageInfo = getimagesize($upload['tmp_name']);
                    if (!isset($extensions[$mime]) || !$imageInfo || $imageInfo['mime'] !== $mime) {
                        $uploadError = 'Upload a valid PNG, JPEG, or WebP logo.';
                    } else {
                        $fileName = 'hospital-logo-' . bin2hex(random_bytes(12)) . '.' . $extensions[$mime];
                        $imageDirectory = __DIR__ . DIRECTORY_SEPARATOR . 'image';
                        if (!is_dir($imageDirectory) || !is_writable($imageDirectory)) {
                            $uploadError = 'The hospital image directory is not writable.';
                        } elseif (!move_uploaded_file($upload['tmp_name'], $imageDirectory . DIRECTORY_SEPARATOR . $fileName)) {
                            $uploadError = 'Could not save the hospital logo. Please try again.';
                        } else {
                            $logoPath = 'image/' . $fileName;
                        }
                    }
                }
            }
            if ($uploadError !== '') {
                $message = $uploadError;
                $messageType = 'error';
            } else {
                if ($logoPath !== null) {
                    $profile['logo_path'] = $logoPath;
                }
                saveSystemSettings($pdo, $profile, $_SESSION['user_id']);
                $_SESSION['settings_flash'] = 'Hospital profile saved.';
                $_SESSION['settings_flash_type'] = 'success';
                header('Location: system-settings.php?section=profile');
                exit;
            }
        }
    } elseif ($action === 'save_preferences') {
        $language = is_string($_POST['language'] ?? null) ? $_POST['language'] : '';
        $timezone = is_string($_POST['timezone'] ?? null) ? $_POST['timezone'] : '';
        $allowedLanguages = ['English', 'Swahili', 'French'];
        $allowedTimezones = ['Africa/Nairobi', 'UTC', 'Europe/London', 'America/New_York'];
        if (!in_array($language, $allowedLanguages, true) || !in_array($timezone, $allowedTimezones, true)) {
            $message = 'Select a supported language and time zone.';
            $messageType = 'error';
        } else {
            saveSystemSettings($pdo, [
                'email_notifications' => ($_POST['email_notifications'] ?? '') === '1' ? '1' : '0',
                'sms_alerts' => ($_POST['sms_alerts'] ?? '') === '1' ? '1' : '0',
                'language' => $language,
                'timezone' => $timezone,
                'dark_mode' => ($_POST['dark_mode'] ?? '') === '1' ? '1' : '0'
            ], $_SESSION['user_id']);
            $_SESSION['settings_flash'] = 'Preferences saved.';
            $_SESSION['settings_flash_type'] = 'success';
            header('Location: system-settings.php?section=notifications');
            exit;
        }
    } elseif ($action === 'change_password') {
        $currentPassword = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
        $newPassword = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
        $confirmPassword = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
        $userStmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
        $userStmt->execute([$_SESSION['user_id']]);
        $passwordHash = $userStmt->fetchColumn();
        if (!$passwordHash || !password_verify($currentPassword, $passwordHash)) {
            $message = 'The current password is incorrect.';
            $messageType = 'error';
        } elseif (strlen($newPassword) < 10 || strlen($newPassword) > 200) {
            $message = 'Choose a new password between 10 and 200 characters.';
            $messageType = 'error';
        } elseif ($newPassword !== $confirmPassword) {
            $message = 'The new password and confirmation do not match.';
            $messageType = 'error';
        } else {
            $updateStmt = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
            $updateStmt->execute([password_hash($newPassword, PASSWORD_DEFAULT), $_SESSION['user_id']]);
            $_SESSION['settings_flash'] = 'Password changed successfully.';
            $_SESSION['settings_flash_type'] = 'success';
            header('Location: system-settings.php?section=security');
            exit;
        }
    }
}

$settings = loadSystemSettings($pdo);
$settings += [
    'hospital_name' => '',
    'hospital_address' => '',
    'hospital_phone' => '',
    'hospital_email' => '',
    'working_hours' => '',
    'logo_path' => '',
    'email_notifications' => '0',
    'sms_alerts' => '0',
    'language' => 'English',
    'timezone' => 'Africa/Nairobi',
    'dark_mode' => '0'
];
$userCounts = $pdo->query('SELECT role, COUNT(*) AS total FROM users GROUP BY role ORDER BY role')->fetchAll();
$adminName = $_SESSION['user_name'] ?? 'Admin User';
$adminInitials = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $adminName), 0, 2)) ?: 'AU';
$hasManagedLogo = preg_match('/^image\/hospital-logo-[a-f0-9]{24}\.(?:png|jpg|webp)$/', $settings['logo_path']) === 1;
?>
<!doctype html>
<html lang="en" class="<?= $settings['dark_mode'] === '1' ? 'dark-mode' : '' ?>">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="theme-color" content="#101a3c">
  <title>System Settings | HMS Hospital</title>
  <style>
    :root{font-family:Inter,"Segoe UI",Arial,sans-serif;color:#17243a;background:#edf0f7;font-synthesis:none;text-rendering:optimizeLegibility;-webkit-font-smoothing:antialiased;--navy:#101a3c;--blue:#2768cc;--line:#e6eaf1;--shadow:0 4px 13px rgba(24,38,66,.08)}
    *{box-sizing:border-box}body{min-width:320px;min-height:100vh;margin:0;background:#edf0f7}button,input,select{font:inherit}a{color:inherit}.app-shell{min-height:100vh;display:grid;grid-template-columns:215px minmax(0,1fr)}
    .sidebar{position:sticky;top:0;height:100vh;display:flex;flex-direction:column;padding:17px 10px;color:#fff;background:linear-gradient(180deg,#121c40,#0c1737 72%,#101a3c)}.brand{display:flex;align-items:center;gap:7px;padding:0 4px;color:#fff;text-decoration:none}.brand-mark{width:37px;height:40px;display:grid;place-items:center}.brand-mark svg{width:36px;height:36px}.brand-name{display:block;font-size:23px;font-weight:730;line-height:1}.brand-caption{display:block;margin-top:3px;font-size:8px;white-space:nowrap}.profile{display:flex;align-items:center;gap:9px;margin:20px 2px;padding:0 4px}.avatar{width:40px;height:40px;display:grid;place-items:center;border-radius:50%;color:#fff;background:#e58a42;font-size:12px;font-weight:700}.profile h2{margin:0 0 3px;font-size:12px}.profile p{margin:0;color:#aab8d5;font-size:10px}.nav-list{display:grid;gap:3px;margin:0;padding:0;list-style:none}.nav-link{min-height:35px;display:flex;align-items:center;gap:9px;padding:0 9px;border-radius:7px;color:#e0e6f4;font-size:10px;text-decoration:none}.nav-link:hover{color:#fff;background:rgba(255,255,255,.09)}.nav-link.active{color:#fff;background:#f07830;box-shadow:0 5px 14px rgba(240,120,48,.22)}.nav-link svg{width:17px;height:17px;flex:0 0 auto}.sidebar-bottom{margin-top:auto;padding-top:10px}.sidebar-divider{height:1px;margin:0 6px 8px;background:rgba(255,255,255,.17)}
    .main{min-width:0;padding:20px 30px 14px}.topbar{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:16px}.page-title h1{margin:0;color:#121d43;font-size:29px;font-weight:760;letter-spacing:-.7px}.page-title p{margin:4px 0 0;color:#59657b;font-size:12px}.top-actions{display:flex;align-items:center;gap:10px}.top-search{width:230px;height:35px;padding:0 10px;border:1px solid #dfe4eb;border-radius:8px;background:#fff}.top-date{padding:9px 10px;border:1px solid #dfe4eb;border-radius:8px;color:#48546a;background:#fff;font-size:10px;white-space:nowrap}
    .settings-layout{display:grid;grid-template-columns:245px minmax(0,1fr);align-items:start;gap:14px}.settings-nav,.settings-panel{border:1px solid #edf0f5;border-radius:10px;background:#fff;box-shadow:var(--shadow)}.settings-nav{padding:13px 0}.settings-nav h2{margin:0 14px 10px;color:#17243a;font-size:15px}.settings-nav a{min-height:36px;display:flex;align-items:center;gap:8px;padding:0 14px;color:#3e4a5e;font-size:10px;text-decoration:none}.settings-nav a.active{color:#b9621d;background:#f9ddc9;border-left:3px solid #ef7c2d;font-weight:700}.settings-nav a:hover{background:#f5f6f9}.nav-icon{width:18px;text-align:center;font-size:13px}.settings-content{display:grid;gap:13px}.settings-panel{padding:15px}.settings-panel h2{margin:0;color:#17243a;font-size:18px}.settings-panel>p{margin:3px 0 12px;color:#637087;font-size:10px}.form-grid{display:grid;grid-template-columns:1fr 1fr;gap:10px 14px}.field{display:grid;gap:5px}.field.full{grid-column:1/-1}.field label{color:#3f4c60;font-size:10px;font-weight:700}.field input,.field select{width:100%;height:34px;padding:0 8px;border:1px solid #d5dce7;border-radius:6px;color:#253148;background:#fff;font-size:10px}.field input:focus,.field select:focus{outline:2px solid rgba(47,104,197,.2);border-color:#4c7fc8}.field-hint{color:#78859a;font-size:9px}.file-field input{height:auto;padding:7px}.preferences{display:grid;gap:1px}.preference-row{min-height:43px;display:flex;align-items:center;justify-content:space-between;gap:12px;border-bottom:1px solid #edf0f4;color:#344258;font-size:10px}.preference-row:last-child{border-bottom:0}.preference-row label{display:flex;align-items:center;gap:9px;cursor:pointer}.preference-row input[type=checkbox]{width:17px;height:17px;accent-color:#29966a}.toggle-state{min-width:38px;padding:4px 8px;border-radius:20px;color:#fff;background:#29966a;font-size:8px;text-align:center}.toggle-state.off{color:#59677b;background:#e9edf3}.button-row{display:flex;justify-content:flex-end;gap:8px;margin-top:13px}.primary-button,.secondary-button,.download-button{min-height:34px;display:inline-flex;align-items:center;justify-content:center;padding:0 12px;border:0;border-radius:6px;color:#fff;background:#326bc4;font-size:10px;font-weight:650;text-decoration:none;cursor:pointer}.primary-button:hover,.download-button:hover{background:#2457a5}.secondary-button{border:1px solid #d5dce7;color:#526078;background:#fff}.flash{margin:0 0 10px;padding:9px 11px;border-radius:7px;color:#21734f;background:#e5f5ec;font-size:10px}.flash.error{color:#a1323e;background:#fff0f1}.role-table{width:100%;border-collapse:collapse}.role-table th,.role-table td{padding:9px;border-bottom:1px solid #edf0f4;text-align:left;font-size:10px}.role-table th{color:#657187;background:#f8f9fb}.role-table td:last-child{text-align:right;font-weight:700}.notice{padding:10px 11px;border:1px solid #e8edf5;border-radius:7px;color:#59677b;background:#f8f9fb;font-size:10px;line-height:1.55}.logo-preview{max-width:90px;max-height:52px;object-fit:contain}.footer{padding:12px 0 0;color:#8994a4;font-size:9px;text-align:center}.mobile-toggle,.sidebar-backdrop{display:none}
    .dark-mode body{color:#e6ebf4;background:#111a2d}.dark-mode .main{background:#111a2d}.dark-mode .settings-nav,.dark-mode .settings-panel{border-color:#293550;background:#1a2640}.dark-mode .settings-nav h2,.dark-mode .settings-panel h2,.dark-mode .preference-row{color:#e6ebf4}.dark-mode .settings-nav a,.dark-mode .field label{color:#c6d0e0}.dark-mode .field input,.dark-mode .field select{border-color:#3a4967;color:#edf2fa;background:#17223a}.dark-mode .settings-panel>p,.dark-mode .field-hint{color:#a5b2c7}.dark-mode .preference-row,.dark-mode .role-table td{border-color:#34425d}.dark-mode .notice,.dark-mode .role-table th{color:#d5deec;background:#202d48}
    @media(max-width:950px){.main{padding:18px 16px}.settings-layout{grid-template-columns:200px minmax(0,1fr)}}
    @media(max-width:760px){.app-shell{display:block}.sidebar{position:fixed;z-index:40;left:0;top:0;width:255px;transform:translateX(-105%);transition:transform .2s ease}.sidebar.open{transform:translateX(0)}.sidebar-backdrop{position:fixed;z-index:30;inset:0;display:block;border:0;background:rgba(12,27,46,.42)}.sidebar-backdrop[hidden]{display:none}.mobile-toggle{display:block;border:0;background:none;color:#35445d;font-size:20px}.topbar{justify-content:flex-start}.page-title{flex:1}.settings-layout{grid-template-columns:1fr}.settings-nav{display:grid;grid-template-columns:repeat(2,minmax(0,1fr))}.settings-nav h2{grid-column:1/-1}.settings-nav a{padding-left:12px}}
    @media(max-width:520px){.main{padding:12px 10px}.page-title h1{font-size:22px}.page-title p{font-size:9px}.top-search{display:none}.top-date{font-size:9px;padding:8px}.form-grid{grid-template-columns:1fr}.field.full{grid-column:auto}.settings-panel{padding:12px}.settings-nav{grid-template-columns:1fr 1fr}.button-row{flex-wrap:wrap}}
  </style>
  <style>
    html, body { width: 100%; }
    body { min-width: 0; min-height: 100vh; min-height: 100dvh; }
    .app-shell { width: 100%; min-height: 100vh; min-height: 100dvh; }
    .sidebar { height: 100vh; height: 100dvh; }
  </style>
  <style>
    .search-empty { margin: 0 0 12px; color: #68758a; font-size: 11px; }
    @media (max-width: 520px) {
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
    <nav><ul class="nav-list"><li><a class="nav-link" href="admin dashboard.php">Dashboard</a></li><li><a class="nav-link" href="user management.php">Users Management</a></li><li><a class="nav-link" href="department-management.php">Departments</a></li><li><a class="nav-link" href="staff-management.php">Staff Management</a></li><li><a class="nav-link" href="patient-records.php">Patient Records</a></li><li><a class="nav-link" href="appointments.php">Appointments</a></li><li><a class="nav-link" href="billing-payments.php">Billing</a></li><li><a class="nav-link" href="inventory.php">Inventory</a></li><li><a class="nav-link" href="laboratory.php">Laboratory</a></li><li><a class="nav-link" href="reports-analytics.php">Reports</a></li><li><a class="nav-link active" href="system-settings.php" aria-current="page">System Settings</a></li></ul></nav>
    <div class="sidebar-bottom"><div class="sidebar-divider"></div><a class="nav-link" href="logout.php">Logout</a></div>
  </aside>
  <button class="sidebar-backdrop" id="sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>
  <main class="main">
    <header class="topbar"><button class="mobile-toggle" id="menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false" aria-controls="sidebar">☰</button><div class="page-title"><h1>System Settings</h1><p>Welcome back, <?= h($adminName) ?></p></div><div class="top-actions"><input class="top-search" id="settings-search" type="search" placeholder="Search settings..." aria-label="Search settings"><span class="top-date"><?= h(date('M Y')) ?></span></div></header>
    <p class="search-empty" id="settings-search-empty" role="status" hidden>No settings match your search.</p>
    <?php if ($message !== ''): ?><div class="flash <?= $messageType === 'error' ? 'error' : '' ?>" role="status"><?= h($message) ?></div><?php endif; ?>
    <div class="settings-layout">
      <nav class="settings-nav" aria-label="Settings sections"><h2>Settings</h2>
        <a href="?section=general" class="<?= $section === 'general' ? 'active' : '' ?>"><span class="nav-icon">⚙</span>General Settings</a>
        <a href="?section=profile" class="<?= $section === 'profile' ? 'active' : '' ?>"><span class="nav-icon">♧</span>Hospital Profile</a>
        <a href="?section=roles" class="<?= $section === 'roles' ? 'active' : '' ?>"><span class="nav-icon">♙</span>User Roles &amp; Permissions</a>
        <a href="?section=notifications" class="<?= $section === 'notifications' ? 'active' : '' ?>"><span class="nav-icon">♧</span>Notifications</a>
        <a href="?section=security" class="<?= $section === 'security' ? 'active' : '' ?>"><span class="nav-icon">♧</span>Security</a>
        <a href="?section=backup" class="<?= $section === 'backup' ? 'active' : '' ?>"><span class="nav-icon">▤</span>Backup &amp; Restore</a>
        <a href="?section=appearance" class="<?= $section === 'appearance' ? 'active' : '' ?>"><span class="nav-icon">◉</span>Appearance</a>
      </nav>
      <div class="settings-content">
        <section class="settings-panel" id="hospital-profile"><h2>Hospital Profile</h2><p>Manage your hospital information and contact details.</p>
          <form method="post" enctype="multipart/form-data" action="?section=profile">
            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['system_settings_csrf']) ?>"><input type="hidden" name="action" value="save_profile">
            <div class="form-grid">
              <div class="field"><label for="hospital-name">Hospital Name</label><input id="hospital-name" name="hospital_name" maxlength="150" value="<?= h($settings['hospital_name']) ?>" required></div>
              <div class="field"><label for="hospital-address">Address</label><input id="hospital-address" name="hospital_address" maxlength="255" value="<?= h($settings['hospital_address']) ?>"></div>
              <div class="field"><label for="hospital-phone">Phone</label><input id="hospital-phone" name="hospital_phone" maxlength="30" value="<?= h($settings['hospital_phone']) ?>"></div>
              <div class="field"><label for="hospital-email">Email</label><input id="hospital-email" name="hospital_email" type="email" maxlength="254" value="<?= h($settings['hospital_email']) ?>"></div>
              <div class="field full"><label for="working-hours">Working Hours</label><input id="working-hours" name="working_hours" maxlength="255" value="<?= h($settings['working_hours']) ?>" placeholder="e.g. Mon–Fri 08:00–17:00"></div>
              <div class="field full file-field"><label for="hospital-logo">Logo Upload</label><input id="hospital-logo" name="hospital_logo" type="file" accept="image/png,image/jpeg,image/webp"><span class="field-hint">PNG, JPEG, or WebP · maximum 2 MB<?php if ($hasManagedLogo): ?> · Current logo <img class="logo-preview" src="<?= h($settings['logo_path']) ?>" alt="Current hospital logo"><?php endif; ?></span></div>
            </div><div class="button-row"><button class="primary-button" type="submit">Save Profile</button></div>
          </form>
        </section>
        <section class="settings-panel" id="preferences"><h2>Preferences</h2><p>Choose default language, time zone, and notification preferences. Message delivery still requires a configured email or SMS service.</p>
          <form method="post" action="?section=notifications"><input type="hidden" name="csrf_token" value="<?= h($_SESSION['system_settings_csrf']) ?>"><input type="hidden" name="action" value="save_preferences">
            <div class="form-grid">
              <div class="field"><label for="language">Language</label><select id="language" name="language"><?php foreach (['English', 'Swahili', 'French'] as $language): ?><option value="<?= h($language) ?>" <?= $settings['language'] === $language ? 'selected' : '' ?>><?= h($language) ?></option><?php endforeach; ?></select></div>
              <div class="field"><label for="timezone">Time zone</label><select id="timezone" name="timezone"><?php foreach (['Africa/Nairobi', 'UTC', 'Europe/London', 'America/New_York'] as $timezone): ?><option value="<?= h($timezone) ?>" <?= $settings['timezone'] === $timezone ? 'selected' : '' ?>><?= h($timezone) ?></option><?php endforeach; ?></select></div>
            </div>
            <div class="preferences">
              <div class="preference-row"><label for="email-notifications"><input id="email-notifications" name="email_notifications" type="checkbox" value="1" <?= $settings['email_notifications'] === '1' ? 'checked' : '' ?>>Enable Email Notifications</label><span class="toggle-state <?= $settings['email_notifications'] === '1' ? '' : 'off' ?>"><?= $settings['email_notifications'] === '1' ? 'ON' : 'OFF' ?></span></div>
              <div class="preference-row"><label for="sms-alerts"><input id="sms-alerts" name="sms_alerts" type="checkbox" value="1" <?= $settings['sms_alerts'] === '1' ? 'checked' : '' ?>>Enable SMS Alerts</label><span class="toggle-state <?= $settings['sms_alerts'] === '1' ? '' : 'off' ?>"><?= $settings['sms_alerts'] === '1' ? 'ON' : 'OFF' ?></span></div>
            </div><div class="button-row"><button class="primary-button" type="submit">Save Preferences</button></div>
          </form>
        </section>
        <section class="settings-panel" id="security"><h2>Security</h2><p>Change your administrator account password.</p>
          <form method="post" action="?section=security"><input type="hidden" name="csrf_token" value="<?= h($_SESSION['system_settings_csrf']) ?>"><input type="hidden" name="action" value="change_password">
            <div class="form-grid"><div class="field full"><label for="current-password">Current Password</label><input id="current-password" name="current_password" type="password" autocomplete="current-password" required></div><div class="field"><label for="new-password">New Password</label><input id="new-password" name="new_password" type="password" minlength="10" maxlength="200" autocomplete="new-password" required></div><div class="field"><label for="confirm-password">Confirm New Password</label><input id="confirm-password" name="confirm_password" type="password" minlength="10" maxlength="200" autocomplete="new-password" required></div></div>
            <div class="button-row"><button class="primary-button" type="submit">Change Password</button></div>
          </form>
          <div class="notice" style="margin-top:12px"><strong>Two-factor authentication:</strong> No second-factor verification method is configured for this installation, so it cannot be enabled here.</div>
        </section>
        <section class="settings-panel" id="roles"><h2>User Roles &amp; Permissions</h2><p>Role assignments are managed from the user administration page.</p>
          <table class="role-table"><thead><tr><th>Role</th><th>Users</th></tr></thead><tbody><?php if (!$userCounts): ?><tr><td colspan="2">No user records.</td></tr><?php endif; ?><?php foreach ($userCounts as $userCount): ?><tr><td><?= h(ucfirst($userCount['role'])) ?></td><td><?= number_format((int)$userCount['total']) ?></td></tr><?php endforeach; ?></tbody></table>
          <div class="button-row"><a class="secondary-button" href="user management.php">Manage Users</a></div>
        </section>
        <section class="settings-panel" id="backup"><h2>Backup &amp; Restore</h2><p>Export the saved hospital configuration. Database backups should be created and restored through your approved database backup process.</p>
          <div class="notice">This export contains profile and preference settings only; it does not include patient, billing, or other database records.</div><div class="button-row"><a class="download-button" href="?export=configuration">Download Configuration</a></div>
        </section>
        <section class="settings-panel" id="appearance"><h2>Appearance</h2><p>Choose a visual preference for this admin interface.</p>
          <form method="post" action="?section=appearance"><input type="hidden" name="csrf_token" value="<?= h($_SESSION['system_settings_csrf']) ?>"><input type="hidden" name="action" value="save_preferences"><input type="hidden" name="language" value="<?= h($settings['language']) ?>"><input type="hidden" name="timezone" value="<?= h($settings['timezone']) ?>"><input type="hidden" name="email_notifications" value="<?= h($settings['email_notifications']) ?>"><input type="hidden" name="sms_alerts" value="<?= h($settings['sms_alerts']) ?>">
            <div class="preference-row"><label for="dark-mode"><input id="dark-mode" name="dark_mode" type="checkbox" value="1" <?= $settings['dark_mode'] === '1' ? 'checked' : '' ?>>Dark Mode</label><span class="toggle-state <?= $settings['dark_mode'] === '1' ? '' : 'off' ?>"><?= $settings['dark_mode'] === '1' ? 'ON' : 'OFF' ?></span></div><div class="button-row"><button class="primary-button" type="submit">Save Appearance</button></div>
          </form>
        </section>
      </div>
    </div>
    <footer class="footer">Hospital Management System · System Settings</footer>
  </main>
</div>
<button class="sidebar-backdrop" id="sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>
<script>
(() => {
  const sidebar = document.getElementById("sidebar"), toggle = document.getElementById("menu-toggle"), backdrop = document.getElementById("sidebar-backdrop");
  toggle.addEventListener("click", () => { const open = sidebar.classList.toggle("open"); backdrop.hidden = !open; toggle.setAttribute("aria-expanded", String(open)); });
  backdrop.addEventListener("click", () => { sidebar.classList.remove("open"); backdrop.hidden = true; toggle.setAttribute("aria-expanded", "false"); });
})();
</script>
<script>
(() => {
  const search = document.getElementById("settings-search");
  const emptyState = document.getElementById("settings-search-empty");
  const settingsPanels = [...document.querySelectorAll(".settings-panel")];
  search.addEventListener("input", () => {
    const query = search.value.trim().toLowerCase();
    let visibleCount = 0;
    settingsPanels.forEach((panel) => {
      const matches = panel.textContent.toLowerCase().includes(query);
      panel.hidden = !matches;
      if (matches) visibleCount++;
    });
    emptyState.hidden = query === "" || visibleCount > 0;
  });
})();
</script>
</body>
</html>
