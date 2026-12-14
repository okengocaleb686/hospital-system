<?php
session_start();
require_once __DIR__ . '/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'doctor') {
    header('Location: index.html');
    exit;
}

function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function doctorSettingsRedirect(string $section): void
{
    header('Location: doctor-settings.php?section=' . urlencode($section));
    exit;
}

$userId = (int)$_SESSION['user_id'];
$allowedSections = ['profile', 'account', 'notifications', 'security', 'preferences'];
$section = is_string($_GET['section'] ?? null) ? $_GET['section'] : 'profile';
if (!in_array($section, $allowedSections, true)) {
    $section = 'profile';
}

if (empty($_SESSION['doctor_settings_csrf'])) {
    $_SESSION['doctor_settings_csrf'] = bin2hex(random_bytes(32));
}

$profileStmt = $pdo->prepare(
    'SELECT u.full_name, u.email, s.phone AS staff_phone, s.specialty, s.job_title,
            d.name AS department_name
     FROM users u
     LEFT JOIN staff s ON s.user_id = u.id
     LEFT JOIN departments d ON d.id = s.department_id
     WHERE u.id = ? AND u.role = \'doctor\''
);
$profileStmt->execute([$userId]);
$profile = $profileStmt->fetch();
if (!$profile) {
    http_response_code(403);
    exit('Doctor account not found.');
}
$unreadMessagesStmt = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE recipient_id = ? AND read_at IS NULL');
$unreadMessagesStmt->execute([$userId]);
$unreadMessages = (int)$unreadMessagesStmt->fetchColumn();

$preferenceStmt = $pdo->prepare('SELECT * FROM doctor_preferences WHERE user_id = ?');
$preferenceStmt->execute([$userId]);
$preferences = $preferenceStmt->fetch() ?: [
    'phone' => '',
    'specialty' => '',
    'photo_path' => '',
    'appointment_reminders' => 1,
    'lab_results' => 1,
    'messages' => 1,
    'language' => 'English',
    'timezone' => 'Africa/Nairobi'
];
$allowedTimezones = ['Africa/Nairobi', 'UTC', 'Europe/London', 'America/New_York'];
if (in_array($preferences['timezone'], $allowedTimezones, true)) {
    date_default_timezone_set($preferences['timezone']);
}

$staffPhone = $profile['staff_phone'] ?? '';
$specialty = $profile['specialty'] ?: ($profile['job_title'] ?? '');
$phone = $staffPhone !== '' ? $staffPhone : ($preferences['phone'] ?? '');
$specialty = $specialty !== '' ? $specialty : ($preferences['specialty'] ?? '');
$department = $profile['department_name'] ?: 'Not assigned';
$doctorName = $profile['full_name'];
$doctorEmail = $profile['email'];
$initials = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $doctorName), 0, 2)) ?: 'DR';
$formValues = [
    'full_name' => $doctorName,
    'email' => $doctorEmail,
    'phone' => $phone,
    'specialty' => $specialty
];

$photoPattern = '/^image\/doctor-profile-' . $userId . '-[a-f0-9]{24}\.(?:jpg|png|webp)$/';
$photoPath = is_string($preferences['photo_path'] ?? null)
    && preg_match($photoPattern, $preferences['photo_path'])
    && is_file(__DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $preferences['photo_path']))
        ? $preferences['photo_path']
        : '';

$message = $_SESSION['doctor_settings_flash'] ?? '';
$messageType = $_SESSION['doctor_settings_flash_type'] ?? 'success';
unset($_SESSION['doctor_settings_flash'], $_SESSION['doctor_settings_flash_type']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (!is_string($token) || !hash_equals($_SESSION['doctor_settings_csrf'], $token)) {
        http_response_code(400);
        $message = 'Your form session expired. Reload the page and try again.';
        $messageType = 'error';
    } elseif ($action === 'save_profile') {
        $fullName = is_string($_POST['full_name'] ?? null) ? trim($_POST['full_name']) : '';
        $email = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
        $phone = is_string($_POST['phone'] ?? null) ? trim($_POST['phone']) : '';
        $specialty = is_string($_POST['specialty'] ?? null) ? trim($_POST['specialty']) : '';
        $formValues = [
            'full_name' => $fullName,
            'email' => $email,
            'phone' => $phone,
            'specialty' => $specialty
        ];
        $reminders = ($_POST['appointment_reminders'] ?? '') === '1' ? 1 : 0;
        $labResults = ($_POST['lab_results'] ?? '') === '1' ? 1 : 0;
        $messages = ($_POST['messages'] ?? '') === '1' ? 1 : 0;
        $upload = $_FILES['photo'] ?? null;
        $uploadError = '';
        $newPhotoPath = null;
        $newPhotoAbsolutePath = null;

        if ($fullName === '' || strlen($fullName) > 150
            || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254
            || strlen($phone) > 30 || ($phone !== '' && !preg_match('/^[0-9+().\s-]+$/', $phone))
            || strlen($specialty) > 120) {
            $message = 'Check your name, email, phone number, and specialization.';
            $messageType = 'error';
        } else {
            $emailStmt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE email = ? AND id <> ?');
            $emailStmt->execute([$email, $userId]);
            if ((int)$emailStmt->fetchColumn() > 0) {
                $message = 'That email address is already associated with another account.';
                $messageType = 'error';
            }
        }

        if ($messageType !== 'error' && $upload && $upload['error'] !== UPLOAD_ERR_NO_FILE) {
            if ($upload['error'] !== UPLOAD_ERR_OK || $upload['size'] > 2 * 1024 * 1024
                || !is_uploaded_file($upload['tmp_name'])) {
                $uploadError = 'Photo upload failed. Choose an image smaller than 2 MB.';
            } else {
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mime = $finfo->file($upload['tmp_name']);
                $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                $imageInfo = getimagesize($upload['tmp_name']);
                if (!isset($extensions[$mime]) || !$imageInfo || $imageInfo['mime'] !== $mime) {
                    $uploadError = 'Upload a valid JPG, PNG, or WebP photo.';
                } else {
                    $imageDirectory = __DIR__ . DIRECTORY_SEPARATOR . 'image';
                    if (!is_dir($imageDirectory) || !is_writable($imageDirectory)) {
                        $uploadError = 'The image directory is not writable.';
                    } else {
                        $fileName = 'doctor-profile-' . $userId . '-' . bin2hex(random_bytes(12)) . '.' . $extensions[$mime];
                        $newPhotoPath = 'image/' . $fileName;
                        $newPhotoAbsolutePath = $imageDirectory . DIRECTORY_SEPARATOR . $fileName;
                        if (!move_uploaded_file($upload['tmp_name'], $newPhotoAbsolutePath)) {
                            $uploadError = 'Could not save your photo. Please try again.';
                            $newPhotoPath = null;
                            $newPhotoAbsolutePath = null;
                        }
                    }
                }
            }
        }

        if ($uploadError !== '') {
            $message = $uploadError;
            $messageType = 'error';
        }

        if ($messageType !== 'error') {
            $savedPhotoPath = $newPhotoPath ?? $photoPath;
            $oldPhotoPath = $photoPath;
            try {
                $pdo->beginTransaction();
                $updateUser = $pdo->prepare('UPDATE users SET full_name = ?, email = ? WHERE id = ? AND role = \'doctor\'');
                $updateUser->execute([$fullName, $email, $userId]);

                $updateStaff = $pdo->prepare('UPDATE staff SET phone = NULLIF(?, \'\'), specialty = NULLIF(?, \'\') WHERE user_id = ?');
                $updateStaff->execute([$phone, $specialty, $userId]);

                $savePreferences = $pdo->prepare(
                    'INSERT INTO doctor_preferences
                        (user_id, phone, specialty, photo_path, appointment_reminders, lab_results, messages, language, timezone)
                     VALUES (?, NULLIF(?, \'\'), NULLIF(?, \'\'), ?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE
                        phone = VALUES(phone), specialty = VALUES(specialty), photo_path = VALUES(photo_path),
                        appointment_reminders = VALUES(appointment_reminders), lab_results = VALUES(lab_results),
                        messages = VALUES(messages)'
                );
                $savePreferences->execute([
                    $userId, $phone, $specialty, $savedPhotoPath !== '' ? $savedPhotoPath : null,
                    $reminders, $labResults, $messages, $preferences['language'], $preferences['timezone']
                ]);
                $pdo->commit();

                $_SESSION['user_name'] = $fullName;
                $_SESSION['user_email'] = $email;
                $_SESSION['doctor_settings_flash'] = 'Profile settings saved.';
                $_SESSION['doctor_settings_flash_type'] = 'success';

                if ($newPhotoPath !== null && $oldPhotoPath !== ''
                    && preg_match($photoPattern, $oldPhotoPath)) {
                    $oldPhotoAbsolutePath = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $oldPhotoPath);
                    if (is_file($oldPhotoAbsolutePath)) {
                        unlink($oldPhotoAbsolutePath);
                    }
                }
                doctorSettingsRedirect('profile');
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($newPhotoAbsolutePath !== null && is_file($newPhotoAbsolutePath)) {
                    unlink($newPhotoAbsolutePath);
                }
                if ($e->getCode() === '23000') {
                    $message = 'That email address is already associated with another account.';
                    $messageType = 'error';
                } else {
                    throw $e;
                }
            }
        }
    } elseif ($action === 'save_notifications') {
        $reminders = ($_POST['appointment_reminders'] ?? '') === '1' ? 1 : 0;
        $labResults = ($_POST['lab_results'] ?? '') === '1' ? 1 : 0;
        $messages = ($_POST['messages'] ?? '') === '1' ? 1 : 0;
        $stmt = $pdo->prepare(
            'INSERT INTO doctor_preferences (user_id, appointment_reminders, lab_results, messages)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                appointment_reminders = VALUES(appointment_reminders),
                lab_results = VALUES(lab_results),
                messages = VALUES(messages)'
        );
        $stmt->execute([$userId, $reminders, $labResults, $messages]);
        $_SESSION['doctor_settings_flash'] = 'Notification preferences saved.';
        $_SESSION['doctor_settings_flash_type'] = 'success';
        doctorSettingsRedirect('notifications');
    } elseif ($action === 'save_preferences') {
        $language = is_string($_POST['language'] ?? null) ? $_POST['language'] : '';
        $timezone = is_string($_POST['timezone'] ?? null) ? $_POST['timezone'] : '';
        $allowedLanguages = ['English', 'Swahili', 'French'];
        $allowedTimezones = ['Africa/Nairobi', 'UTC', 'Europe/London', 'America/New_York'];
        if (!in_array($language, $allowedLanguages, true) || !in_array($timezone, $allowedTimezones, true)) {
            $message = 'Select a supported language and time zone.';
            $messageType = 'error';
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO doctor_preferences (user_id, language, timezone) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE language = VALUES(language), timezone = VALUES(timezone)'
            );
            $stmt->execute([$userId, $language, $timezone]);
            $_SESSION['doctor_settings_flash'] = 'Preferences saved.';
            $_SESSION['doctor_settings_flash_type'] = 'success';
            doctorSettingsRedirect('preferences');
        }
    } elseif ($action === 'change_password') {
        $currentPassword = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
        $newPassword = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
        $confirmPassword = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
        $passwordStmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ? AND role = \'doctor\'');
        $passwordStmt->execute([$userId]);
        $passwordHash = $passwordStmt->fetchColumn();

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
            $updatePassword = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
            $updatePassword->execute([password_hash($newPassword, PASSWORD_DEFAULT), $userId]);
            $_SESSION['doctor_settings_flash'] = 'Password changed successfully.';
            $_SESSION['doctor_settings_flash_type'] = 'success';
            doctorSettingsRedirect('security');
        }
    }
}

$preferenceStmt->execute([$userId]);
$preferences = $preferenceStmt->fetch() ?: $preferences;
$staffPhone = $profile['staff_phone'] ?? '';
$phone = $staffPhone !== '' ? $staffPhone : ($preferences['phone'] ?? '');
$specialty = $profile['specialty'] ?: ($profile['job_title'] ?? '');
$specialty = $specialty !== '' ? $specialty : ($preferences['specialty'] ?? '');
$photoPath = is_string($preferences['photo_path'] ?? null)
    && preg_match($photoPattern, $preferences['photo_path'])
    && is_file(__DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $preferences['photo_path']))
        ? $preferences['photo_path']
        : '';
$doctorTitle = $specialty !== '' ? $specialty : 'Consultant Physician';
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#064e3b">
  <title>Doctor Settings | HMS Hospital</title>
  <link rel="stylesheet" href="doctor-pages.css">
  <link rel="stylesheet" href="doctor-settings.css">
</head>
<body>
<div class="app-shell">
  <aside class="sidebar" id="sidebar" aria-label="Doctor navigation">
    <a class="brand" href="doctor dashboard.php" aria-label="HMS doctor dashboard">
      <span class="brand-mark" aria-hidden="true"><svg viewBox="0 0 36 36" fill="none"><path d="M18 2 31 6v11c0 8.5-5.3 13.7-13 17C10.3 30.7 5 25.5 5 17V6L18 2Z" fill="currentColor"/><path d="M16 8h4v7h7v4h-7v7h-4v-7H9v-4h7V8Z" fill="#07583f"/></svg></span>
      <span><span class="brand-name">HMS</span><span class="brand-caption">Hospital Management System</span></span>
    </a>
    <div class="profile">
      <div class="avatar profile-photo">
        <?php if ($photoPath !== ''): ?><img src="<?= h($photoPath) ?>" alt="Profile photo"><?php else: ?><?= h($initials) ?><?php endif; ?>
      </div>
      <h2><?= h($doctorName) ?></h2>
      <p><?= h($doctorTitle) ?></p>
      <span class="online">● Online</span>
    </div>
    <nav aria-label="Main navigation">
      <ul class="nav-list">
        <li><a class="nav-link" href="doctor dashboard.php"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7h-6v7H4a1 1 0 0 1-1-1V10Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg></span>Dashboard</a></li>
        <li><a class="nav-link" href="doctor-patients.php"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><circle cx="17" cy="9" r="2.5" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-5a5 5 0 0 1 5 5h-3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span>My Patients</a></li>
        <li><a class="nav-link" href="doctor-appointments.php"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span>Appointments</a></li>
        <li><a class="nav-link" href="doctor-schedule.php"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="M12 7v5l3 2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span>Schedule</a></li>
        <li><a class="nav-link" href="doctor-prescriptions.php"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M8 5a4 4 0 0 0-5.7 5.7l10 10A4 4 0 0 0 18 15L8 5Zm-4 5 5.7-5.7M14 5h7m-3.5-3.5v7" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span>Rx Prescriptions</a></li>
        <li><a class="nav-link" href="doctor-lab-results.php"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M9 3h6m-5 0v7l-5 9a1.5 1.5 0 0 0 1.3 2h11.4a1.5 1.5 0 0 0 1.3-2l-5-9V3m-7 12h12" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span>Lab Results</a></li>
        <li><a class="nav-link" href="doctor-reports.php"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M4 20V11m8 9V4m8 16v-6M2 21h20" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"/></svg></span>Reports</a></li>
        <li><a class="nav-link" href="messages.php"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M4 5h16v12H9l-5 4V5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 10h8m-8 4h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span>Messages<?php if ($unreadMessages > 0): ?><b class="nav-count"><?= $unreadMessages > 99 ? '99+' : $unreadMessages ?></b><?php endif; ?></a></li>
      </ul>
    </nav>
    <div class="sidebar-bottom">
      <div class="sidebar-divider"></div>
      <a class="nav-link active" href="doctor-settings.php" aria-current="page"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="m12 3 2 1 2-.3 1 2 2 1-.3 2 1 2-1 2 .3 2-2 1-1 2-2-.3-2 1-2-1-2 .3-1-2-2-1 .3-2-1-2 1-2-.3-2 2-1 1-2 2 .3 2-1Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/></svg></span>Settings</a>
      <a class="nav-link" href="logout.php"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5m5-4 4-4-4-4m4 4H9" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span>Logout</a>
    </div>
  </aside>
  <button class="sidebar-backdrop" id="sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>

  <main class="main settings-main">
    <header class="settings-header">
      <button class="top-button menu-toggle" id="menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false">☰</button>
      <div class="settings-heading">
        <h1>SETTINGS</h1>
        <p>Welcome back, <?= h($doctorName) ?> <span aria-hidden="true">👋</span></p>
      </div>
      <div class="settings-header-actions">
        <a class="header-icon" href="messages.php" aria-label="<?= $unreadMessages > 0 ? h($unreadMessages . ' unread messages') : 'Messages' ?>">
          <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9Zm-8 13h4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
          <?php if ($unreadMessages > 0): ?><span class="header-count"><?= $unreadMessages > 99 ? '99+' : $unreadMessages ?></span><?php endif; ?>
        </a>
        <span class="header-date"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg><?= h(date('j M Y | h:i A')) ?></span>
      </div>
    </header>

    <div class="settings-search-wrap">
      <label class="settings-search">
        <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="11" cy="11" r="7" stroke="currentColor" stroke-width="1.8"/><path d="m20 20-4-4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
        <input id="settings-search" type="search" placeholder="Search settings, preferences, or help..." autocomplete="off">
      </label>
    </div>

    <?php if ($message !== ''): ?><div class="flash <?= $messageType === 'error' ? 'error' : '' ?>" role="status"><?= h($message) ?></div><?php endif; ?>

    <div class="settings-layout">
      <nav class="settings-nav" aria-label="Settings sections">
        <a class="settings-nav-link <?= $section === 'profile' ? 'active' : '' ?>" href="doctor-settings.php?section=profile"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><circle cx="12" cy="8" r="4" stroke="currentColor" stroke-width="2"/><path d="M4 21a8 8 0 0 1 16 0" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span>Profile</a>
        <a class="settings-nav-link <?= $section === 'account' ? 'active' : '' ?>" href="doctor-settings.php?section=account"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><circle cx="8" cy="15" r="4" stroke="currentColor" stroke-width="2"/><path d="m11 12 8-8 3 3-8 8M16 7l3 3" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span>Account</a>
        <a class="settings-nav-link <?= $section === 'notifications' ? 'active' : '' ?>" href="doctor-settings.php?section=notifications"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9Zm-8 13h4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span>Notifications</a>
        <a class="settings-nav-link <?= $section === 'security' ? 'active' : '' ?>" href="doctor-settings.php?section=security"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="m12 3 8 3v5c0 5-3.4 8.5-8 10-4.6-1.5-8-5-8-10V6l8-3Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg></span>Security</a>
        <a class="settings-nav-link <?= $section === 'preferences' ? 'active' : '' ?>" href="doctor-settings.php?section=preferences"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="m12 3 2 1 2-.3 1 2 2 1-.3 2 1 2-1 2 .3 2-2 1-1 2-2-.3-2 1-2-1-2 .3-1-2-2-1 .3-2-1-2 1-2-.3-2 2-1 1-2 2 .3 2-1Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/></svg></span>Preferences</a>
      </nav>

      <div class="settings-content">
        <?php if ($section === 'profile'): ?>
          <section class="settings-panel">
            <h2>Profile Settings</h2>
            <p class="panel-intro">Keep your contact and professional details up to date.</p>
            <form method="post" enctype="multipart/form-data" class="settings-form">
              <input type="hidden" name="csrf_token" value="<?= h($_SESSION['doctor_settings_csrf']) ?>">
              <input type="hidden" name="action" value="save_profile">
              <div class="photo-row">
                <div class="avatar profile-photo profile-photo-large" id="photo-preview">
                  <?php if ($photoPath !== ''): ?><img src="<?= h($photoPath) ?>" alt="Current profile photo"><?php else: ?><?= h($initials) ?><?php endif; ?>
                </div>
                <div class="photo-controls">
                  <label class="outline-button" for="photo">Change Photo</label>
                  <input class="visually-hidden" id="photo" type="file" name="photo" accept="image/jpeg,image/png,image/webp">
                  <span class="field-hint">JPG, PNG, or WebP. Maximum file size 2 MB.</span>
                </div>
              </div>
              <div class="profile-fields">
                <label class="profile-field"><span>Full Name</span><input type="text" name="full_name" value="<?= h($formValues['full_name']) ?>" maxlength="150" autocomplete="name" required></label>
                <label class="profile-field"><span>Email</span><input type="email" name="email" value="<?= h($formValues['email']) ?>" maxlength="254" autocomplete="email" required></label>
                <label class="profile-field"><span>Phone</span><input type="tel" name="phone" value="<?= h($formValues['phone']) ?>" maxlength="30" autocomplete="tel"></label>
                <label class="profile-field"><span>Specialization</span><input type="text" name="specialty" value="<?= h($formValues['specialty']) ?>" maxlength="120"></label>
                <label class="profile-field"><span>Department</span><input type="text" value="<?= h($department) ?>" readonly aria-describedby="department-help"></label>
              </div>
              <span class="field-hint department-help" id="department-help">Department assignments are managed by hospital administration.</span>
              <fieldset class="notification-fieldset">
                <legend>Notifications</legend>
                <?php foreach ([
                    'appointment_reminders' => 'Appointment Reminders',
                    'lab_results' => 'Lab Results',
                    'messages' => 'Messages'
                ] as $key => $label): ?>
                  <label class="toggle-row"><span><?= h($label) ?></span><span class="switch">
                    <input type="checkbox" name="<?= h($key) ?>" value="1" <?= !empty($preferences[$key]) ? 'checked' : '' ?>>
                    <span class="switch-track" aria-hidden="true"></span>
                  </span></label>
                <?php endforeach; ?>
              </fieldset>
              <div class="button-row">
                <a class="button button-secondary" href="doctor-settings.php?section=profile">Cancel</a>
                <button class="button button-primary" type="submit">Save Changes</button>
              </div>
            </form>
          </section>
        <?php elseif ($section === 'account'): ?>
          <section class="settings-panel">
            <h2>Account</h2>
            <p class="panel-intro">Review the login identity associated with your doctor account.</p>
            <div class="account-summary">
              <div><span>Account holder</span><strong><?= h($doctorName) ?></strong></div>
              <div><span>Sign-in email</span><strong><?= h($doctorEmail) ?></strong></div>
              <div><span>Account type</span><strong>Doctor</strong></div>
              <div><span>Department</span><strong><?= h($department) ?></strong></div>
            </div>
            <div class="button-row"><a class="button button-primary" href="doctor-settings.php?section=profile">Edit Profile</a></div>
          </section>
        <?php elseif ($section === 'notifications'): ?>
          <section class="settings-panel">
            <h2>Notification Settings</h2>
            <p class="panel-intro">Choose which updates you want to receive in the application.</p>
            <form method="post" class="settings-form">
              <input type="hidden" name="csrf_token" value="<?= h($_SESSION['doctor_settings_csrf']) ?>">
              <input type="hidden" name="action" value="save_notifications">
              <fieldset class="notification-fieldset standalone-notifications">
                <legend>Notification types</legend>
                <?php foreach ([
                    'appointment_reminders' => 'Appointment Reminders',
                    'lab_results' => 'Lab Results',
                    'messages' => 'Messages'
                ] as $key => $label): ?>
                  <label class="toggle-row"><span><?= h($label) ?></span><span class="switch">
                    <input type="checkbox" name="<?= h($key) ?>" value="1" <?= !empty($preferences[$key]) ? 'checked' : '' ?>>
                    <span class="switch-track" aria-hidden="true"></span>
                  </span></label>
                <?php endforeach; ?>
              </fieldset>
              <div class="button-row"><button class="button button-primary" type="submit">Save Changes</button></div>
            </form>
          </section>
        <?php elseif ($section === 'security'): ?>
          <section class="settings-panel">
            <h2>Security</h2>
            <p class="panel-intro">Change your password to keep your account secure.</p>
            <form method="post" class="password-form">
              <input type="hidden" name="csrf_token" value="<?= h($_SESSION['doctor_settings_csrf']) ?>">
              <input type="hidden" name="action" value="change_password">
              <label class="stacked-field"><span>Current Password</span><input type="password" name="current_password" autocomplete="current-password" required></label>
              <label class="stacked-field"><span>New Password</span><input type="password" name="new_password" minlength="10" maxlength="200" autocomplete="new-password" required><small>Use at least 10 characters.</small></label>
              <label class="stacked-field"><span>Confirm New Password</span><input type="password" name="confirm_password" minlength="10" maxlength="200" autocomplete="new-password" required></label>
              <div class="button-row"><button class="button button-primary" type="submit">Update Password</button></div>
            </form>
          </section>
        <?php else: ?>
          <section class="settings-panel">
            <h2>Preferences</h2>
            <p class="panel-intro">Save your preferred language and time zone for your account.</p>
            <form method="post" class="settings-form">
              <input type="hidden" name="csrf_token" value="<?= h($_SESSION['doctor_settings_csrf']) ?>">
              <input type="hidden" name="action" value="save_preferences">
              <div class="preference-fields">
                <label class="stacked-field"><span>Language</span><select name="language">
                  <?php foreach (['English', 'Swahili', 'French'] as $language): ?><option value="<?= h($language) ?>" <?= $preferences['language'] === $language ? 'selected' : '' ?>><?= h($language) ?></option><?php endforeach; ?>
                </select></label>
                <label class="stacked-field"><span>Time Zone</span><select name="timezone">
                  <?php foreach (['Africa/Nairobi', 'UTC', 'Europe/London', 'America/New_York'] as $timezone): ?><option value="<?= h($timezone) ?>" <?= $preferences['timezone'] === $timezone ? 'selected' : '' ?>><?= h($timezone) ?></option><?php endforeach; ?>
                </select></label>
              </div>
              <div class="button-row"><button class="button button-primary" type="submit">Save Preferences</button></div>
            </form>
          </section>
        <?php endif; ?>
      </div>
    </div>
    <footer class="footer">© <?= date('Y') ?> Hospital Management System. All rights reserved.</footer>
  </main>
</div>
<script>
const sidebar = document.getElementById('sidebar');
const backdrop = document.getElementById('sidebar-backdrop');
const menuToggle = document.getElementById('menu-toggle');
menuToggle.addEventListener('click', () => {
  const isOpen = sidebar.classList.toggle('open');
  backdrop.hidden = !isOpen;
  menuToggle.setAttribute('aria-expanded', String(isOpen));
});
backdrop.addEventListener('click', () => {
  sidebar.classList.remove('open');
  backdrop.hidden = true;
  menuToggle.setAttribute('aria-expanded', 'false');
});
const photoInput = document.getElementById('photo');
if (photoInput) {
  photoInput.addEventListener('change', () => {
    const file = photoInput.files && photoInput.files[0];
    if (!file) return;
    const preview = document.getElementById('photo-preview');
    const image = document.createElement('img');
    image.alt = 'Selected profile photo';
    image.src = URL.createObjectURL(file);
    preview.replaceChildren(image);
  });
}
</script>
</body>
</html>
