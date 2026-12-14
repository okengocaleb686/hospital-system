<?php
require_once __DIR__ . '/nurse-page-common.php';

$sections = ['profile', 'account', 'notifications', 'security', 'preferences'];
$section = is_string($_GET['section'] ?? null) ? $_GET['section'] : 'profile';
if (!in_array($section, $sections, true)) {
    $section = 'profile';
}
$profileStmt = $pdo->prepare(
    'SELECT u.full_name, u.email, u.password_hash,
            s.phone, s.shift, s.job_title, d.name AS department_name
     FROM users u
     LEFT JOIN staff s ON s.user_id = u.id AND s.staff_type = \'nurse\'
     LEFT JOIN departments d ON d.id = s.department_id
     WHERE u.id = ? AND u.role = \'nurse\''
);
$profileStmt->execute([$nurseUserId]);
$profile = $profileStmt->fetch();
if (!$profile) {
    http_response_code(403);
    exit('Nurse account not found.');
}
$preferencesStmt = $pdo->prepare('SELECT * FROM nurse_preferences WHERE user_id = ?');
$preferencesStmt->execute([$nurseUserId]);
$preferences = $preferencesStmt->fetch() ?: [
    'photo_path' => null,
    'appointment_reminders' => 1,
    'messages' => 1,
    'email_notifications' => 1,
    'sms_alerts' => 0,
    'dark_mode' => 0,
    'language' => 'English',
    'timezone' => 'Africa/Nairobi'
];
$allowedTimezones = ['Africa/Nairobi', 'UTC', 'Europe/London', 'America/New_York'];
if (in_array($preferences['timezone'], $allowedTimezones, true)) {
    date_default_timezone_set($preferences['timezone']);
}
$photoPattern = '/^image\/nurse-profile-' . $nurseUserId . '-[a-f0-9]{24}\.(?:jpg|png|webp)$/';
$photoPath = is_string($preferences['photo_path'] ?? null)
    && preg_match($photoPattern, $preferences['photo_path'])
    && is_file(__DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $preferences['photo_path']))
        ? $preferences['photo_path']
        : '';
$formValues = [
    'full_name' => $profile['full_name'],
    'email' => $profile['email'],
    'phone' => $profile['phone'] ?? '',
    'shift' => $profile['shift'] ?? '',
    'language' => $preferences['language'],
    'timezone' => $preferences['timezone']
];
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (!nurse_valid_csrf()) {
        http_response_code(400);
        $error = 'Your form session expired. Reload the page and try again.';
    } elseif ($action === 'save_profile') {
        $fullName = is_string($_POST['full_name'] ?? null) ? trim($_POST['full_name']) : '';
        $email = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
        $phone = is_string($_POST['phone'] ?? null) ? trim($_POST['phone']) : '';
        $shift = is_string($_POST['shift'] ?? null) ? trim($_POST['shift']) : '';
        $formValues['full_name'] = $fullName;
        $formValues['email'] = $email;
        $formValues['phone'] = $phone;
        $formValues['shift'] = $shift;
        $allowedShifts = ['', 'Morning', 'Evening', 'Night', 'Rotating'];
        if ($fullName === '' || strlen($fullName) > 150
            || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254
            || strlen($phone) > 30 || ($phone !== '' && !preg_match('/^[0-9+().\s-]+$/', $phone))
            || !in_array($shift, $allowedShifts, true)) {
            $error = 'Check your name, email, phone number, and shift.';
        } else {
            $emailCheck = $pdo->prepare('SELECT COUNT(*) FROM users WHERE email = ? AND id <> ?');
            $emailCheck->execute([$email, $nurseUserId]);
            if ((int)$emailCheck->fetchColumn() > 0) {
                $error = 'That email address is already associated with another account.';
            }
        }

        $newPhotoPath = null;
        $newPhotoAbsolutePath = null;
        $upload = $_FILES['photo'] ?? null;
        if ($error === '' && $upload && $upload['error'] !== UPLOAD_ERR_NO_FILE) {
            if ($upload['error'] !== UPLOAD_ERR_OK || $upload['size'] > 2 * 1024 * 1024
                || !is_uploaded_file($upload['tmp_name'])) {
                $error = 'Photo upload failed. Choose an image smaller than 2 MB.';
            } else {
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mime = $finfo->file($upload['tmp_name']);
                $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                $imageInfo = getimagesize($upload['tmp_name']);
                if (!isset($extensions[$mime]) || !$imageInfo || $imageInfo['mime'] !== $mime) {
                    $error = 'Upload a valid JPG, PNG, or WebP photo.';
                } else {
                    $imageDirectory = __DIR__ . DIRECTORY_SEPARATOR . 'image';
                    if (!is_dir($imageDirectory) || !is_writable($imageDirectory)) {
                        $error = 'The image directory is not writable.';
                    } else {
                        $fileName = 'nurse-profile-' . $nurseUserId . '-' . bin2hex(random_bytes(12)) . '.' . $extensions[$mime];
                        $newPhotoPath = 'image/' . $fileName;
                        $newPhotoAbsolutePath = $imageDirectory . DIRECTORY_SEPARATOR . $fileName;
                        if (!move_uploaded_file($upload['tmp_name'], $newPhotoAbsolutePath)) {
                            $error = 'Could not save your photo. Please try again.';
                            $newPhotoPath = null;
                            $newPhotoAbsolutePath = null;
                        }
                    }
                }
            }
        }
        if ($error === '') {
            $savedPhotoPath = $newPhotoPath ?? $photoPath;
            try {
                $pdo->beginTransaction();
                $updateUser = $pdo->prepare('UPDATE users SET full_name = ?, email = ? WHERE id = ? AND role = \'nurse\'');
                $updateUser->execute([$fullName, $email, $nurseUserId]);
                $updateStaff = $pdo->prepare(
                    'UPDATE staff SET phone = NULLIF(?, \'\'), shift = NULLIF(?, \'\')
                     WHERE user_id = ? AND staff_type = \'nurse\''
                );
                $updateStaff->execute([$phone, $shift, $nurseUserId]);
                $savePreferences = $pdo->prepare(
                    'INSERT INTO nurse_preferences
                        (user_id, photo_path, appointment_reminders, messages, email_notifications, sms_alerts, dark_mode, language, timezone)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE
                        photo_path = VALUES(photo_path), appointment_reminders = VALUES(appointment_reminders),
                        messages = VALUES(messages), email_notifications = VALUES(email_notifications),
                        sms_alerts = VALUES(sms_alerts), dark_mode = VALUES(dark_mode),
                        language = VALUES(language), timezone = VALUES(timezone)'
                );
                $savePreferences->execute([
                    $nurseUserId,
                    $savedPhotoPath !== '' ? $savedPhotoPath : null,
                    (int)$preferences['appointment_reminders'],
                    (int)$preferences['messages'],
                    (int)$preferences['email_notifications'],
                    (int)$preferences['sms_alerts'],
                    (int)$preferences['dark_mode'],
                    $preferences['language'],
                    $preferences['timezone']
                ]);
                $pdo->commit();
                $_SESSION['user_name'] = $fullName;
                $_SESSION['user_email'] = $email;
                if ($newPhotoPath !== null && $photoPath !== '' && preg_match($photoPattern, $photoPath)) {
                    $oldPhotoAbsolutePath = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $photoPath);
                    if (is_file($oldPhotoAbsolutePath)) {
                        unlink($oldPhotoAbsolutePath);
                    }
                }
                nurse_set_flash('Profile settings saved.');
                header('Location: nurse-settings.php?section=profile');
                exit;
            } catch (PDOException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($newPhotoAbsolutePath !== null && is_file($newPhotoAbsolutePath)) {
                    unlink($newPhotoAbsolutePath);
                }
                if ($exception->getCode() === '23000') {
                    $error = 'That email address is already associated with another account.';
                } else {
                    throw $exception;
                }
            }
        }
    } elseif ($action === 'save_notifications') {
        $reminders = ($_POST['appointment_reminders'] ?? '') === '1' ? 1 : 0;
        $messages = ($_POST['messages'] ?? '') === '1' ? 1 : 0;
        $emailNotifications = ($_POST['email_notifications'] ?? '') === '1' ? 1 : 0;
        $smsAlerts = ($_POST['sms_alerts'] ?? '') === '1' ? 1 : 0;
        $save = $pdo->prepare(
            'INSERT INTO nurse_preferences
                (user_id, photo_path, appointment_reminders, messages, email_notifications, sms_alerts, dark_mode, language, timezone)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                appointment_reminders = VALUES(appointment_reminders), messages = VALUES(messages),
                email_notifications = VALUES(email_notifications), sms_alerts = VALUES(sms_alerts)'
        );
        $save->execute([
            $nurseUserId, $photoPath !== '' ? $photoPath : null, $reminders, $messages,
            $emailNotifications, $smsAlerts, (int)$preferences['dark_mode'],
            $preferences['language'], $preferences['timezone']
        ]);
        nurse_set_flash('Notification preferences saved.');
        header('Location: nurse-settings.php?section=notifications');
        exit;
    } elseif ($action === 'save_preferences') {
        $language = is_string($_POST['language'] ?? null) ? $_POST['language'] : '';
        $timezone = is_string($_POST['timezone'] ?? null) ? $_POST['timezone'] : '';
        $darkMode = ($_POST['dark_mode'] ?? '') === '1' ? 1 : 0;
        $formValues['language'] = $language;
        $formValues['timezone'] = $timezone;
        if (!in_array($language, ['English', 'Swahili', 'French'], true)
            || !in_array($timezone, $allowedTimezones, true)) {
            $error = 'Choose a supported language and time zone.';
        } else {
            $save = $pdo->prepare(
                'INSERT INTO nurse_preferences
                    (user_id, photo_path, appointment_reminders, messages, email_notifications, sms_alerts, dark_mode, language, timezone)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    dark_mode = VALUES(dark_mode), language = VALUES(language), timezone = VALUES(timezone)'
            );
            $save->execute([
                $nurseUserId, $photoPath !== '' ? $photoPath : null,
                (int)$preferences['appointment_reminders'], (int)$preferences['messages'],
                (int)$preferences['email_notifications'], (int)$preferences['sms_alerts'],
                $darkMode, $language, $timezone
            ]);
            nurse_set_flash('Preferences saved.');
            header('Location: nurse-settings.php?section=preferences');
            exit;
        }
    } elseif ($action === 'change_password') {
        $currentPassword = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
        $newPassword = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
        $confirmPassword = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
        if (!password_verify($currentPassword, $profile['password_hash'])) {
            $error = 'The current password is incorrect.';
        } elseif (strlen($newPassword) < 10 || strlen($newPassword) > 200) {
            $error = 'Use a new password between 10 and 200 characters.';
        } elseif (!hash_equals($newPassword, $confirmPassword)) {
            $error = 'The new password and confirmation do not match.';
        } else {
            $updatePassword = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ? AND role = \'nurse\'');
            $updatePassword->execute([password_hash($newPassword, PASSWORD_DEFAULT), $nurseUserId]);
            nurse_set_flash('Password updated successfully.');
            header('Location: nurse-settings.php?section=security');
            exit;
        }
    }
}

$department = $profile['department_name'] ?: 'Not assigned';
$sectionTitles = ['profile' => 'Profile', 'account' => 'Account', 'notifications' => 'Notifications', 'security' => 'Security', 'preferences' => 'Preferences'];
nurse_page_header('Settings', 'settings');
?>
<div class="page-heading"><div><h2>Settings</h2><p>Manage your profile, account, and preferences</p></div></div>
<?php if ($error !== ''): ?><div class="flash error" role="alert"><?= nurse_h($error) ?></div><?php endif; ?>
<div class="settings-layout">
  <nav class="settings-nav" aria-label="Settings sections">
    <?php foreach ($sectionTitles as $key => $label): ?><a class="<?= $section === $key ? 'active' : '' ?>" href="nurse-settings.php?section=<?= nurse_h($key) ?>" <?= $section === $key ? 'aria-current="page"' : '' ?>><?= nurse_h($label) ?></a><?php endforeach; ?>
  </nav>
  <div class="settings-content">
    <?php if ($section === 'profile'): ?>
      <section class="settings-panel">
        <h2>Profile Settings</h2><p>Update your contact details and assigned shift.</p>
        <form method="post" enctype="multipart/form-data" class="settings-form">
          <input type="hidden" name="csrf_token" value="<?= nurse_h($csrfToken) ?>"><input type="hidden" name="action" value="save_profile">
          <div class="profile-photo-row"><div class="avatar profile-photo" id="photo-preview"><?php if ($photoPath !== ''): ?><img src="<?= nurse_h($photoPath) ?>" alt="Current profile photo"><?php else: ?><?= nurse_h($nurseInitials) ?><?php endif; ?></div><label class="form-field">Profile photo<input type="file" name="photo" id="photo" accept="image/jpeg,image/png,image/webp"><span class="muted">JPG, PNG, or WebP, up to 2 MB.</span></label></div>
          <div class="form-grid">
            <label class="form-field">Full name<input type="text" name="full_name" maxlength="150" value="<?= nurse_h($formValues['full_name']) ?>" required></label>
            <label class="form-field">Email<input type="email" name="email" maxlength="254" value="<?= nurse_h($formValues['email']) ?>" required></label>
            <label class="form-field">Phone<input type="tel" name="phone" maxlength="30" value="<?= nurse_h($formValues['phone']) ?>"></label>
            <label class="form-field">Shift<select name="shift"><?php foreach (['' => 'Select shift', 'Morning' => 'Morning', 'Evening' => 'Evening', 'Night' => 'Night', 'Rotating' => 'Rotating'] as $value => $label): ?><option value="<?= nurse_h($value) ?>" <?= $formValues['shift'] === $value ? 'selected' : '' ?>><?= nurse_h($label) ?></option><?php endforeach; ?></select></label>
            <label class="form-field">Department<input type="text" value="<?= nurse_h($department) ?>" readonly></label>
            <label class="form-field">Role<input type="text" value="Nurse" readonly></label>
          </div>
          <div class="modal-actions"><button class="button button-primary" type="submit">Save Profile</button></div>
        </form>
      </section>
    <?php elseif ($section === 'account'): ?>
      <section class="settings-panel"><h2>Account Overview</h2><p>Your sign-in details and staff assignment.</p>
        <div class="form-grid">
          <div class="form-field">Account holder<strong><?= nurse_h($profile['full_name']) ?></strong></div>
          <div class="form-field">Sign-in email<strong><?= nurse_h($profile['email']) ?></strong></div>
          <div class="form-field">Account type<strong>Nurse</strong></div>
          <div class="form-field">Department<strong><?= nurse_h($department) ?></strong></div>
          <div class="form-field">Shift<strong><?= nurse_h($profile['shift'] ?: 'Not assigned') ?></strong></div>
          <div class="form-field">Staff ID<strong><?= $nurseStaffId ? number_format($nurseStaffId) : 'Not assigned' ?></strong></div>
        </div>
        <div class="modal-actions"><a class="button button-primary" href="nurse-settings.php?section=profile">Edit Profile</a></div>
      </section>
    <?php elseif ($section === 'notifications'): ?>
      <section class="settings-panel"><h2>Notification Preferences</h2><p>Email and SMS settings are saved as preferences; delivery depends on the hospital notification services.</p>
        <form method="post" class="settings-form"><input type="hidden" name="csrf_token" value="<?= nurse_h($csrfToken) ?>"><input type="hidden" name="action" value="save_notifications">
          <?php foreach (['appointment_reminders' => 'Appointment reminders', 'messages' => 'In-app message alerts', 'email_notifications' => 'Email notifications', 'sms_alerts' => 'SMS alerts'] as $key => $label): ?>
            <label class="toggle-row"><span><?= nurse_h($label) ?></span><span class="switch"><input type="checkbox" name="<?= nurse_h($key) ?>" value="1" <?= !empty($preferences[$key]) ? 'checked' : '' ?>><span class="switch-track"></span></span></label>
          <?php endforeach; ?>
          <div class="modal-actions"><button class="button button-primary" type="submit">Save Preferences</button></div>
        </form>
      </section>
    <?php elseif ($section === 'security'): ?>
      <section class="settings-panel"><h2>Security</h2><p>Choose a strong password that you do not use elsewhere.</p>
        <form method="post" class="settings-form"><input type="hidden" name="csrf_token" value="<?= nurse_h($csrfToken) ?>"><input type="hidden" name="action" value="change_password">
          <label class="form-field">Current password<input type="password" name="current_password" autocomplete="current-password" required></label>
          <label class="form-field">New password<input type="password" name="new_password" minlength="10" maxlength="200" autocomplete="new-password" required><span class="muted">Use at least 10 characters.</span></label>
          <label class="form-field">Confirm new password<input type="password" name="confirm_password" minlength="10" maxlength="200" autocomplete="new-password" required></label>
          <div class="modal-actions"><button class="button button-primary" type="submit">Update Password</button></div>
        </form>
        <div class="toggle-row"><span>Two-factor authentication<br><small class="muted">Unavailable until the sign-in flow supports verification codes.</small></span><span class="switch"><input type="checkbox" disabled aria-label="Two-factor authentication is unavailable"><span class="switch-track"></span></span></div>
      </section>
    <?php else: ?>
      <section class="settings-panel"><h2>Preferences</h2><p>Choose how this workspace should appear and how dates are displayed.</p>
        <form method="post" class="settings-form"><input type="hidden" name="csrf_token" value="<?= nurse_h($csrfToken) ?>"><input type="hidden" name="action" value="save_preferences">
          <div class="form-grid">
            <label class="form-field">Language<select name="language"><?php foreach (['English', 'Swahili', 'French'] as $language): ?><option value="<?= nurse_h($language) ?>" <?= $formValues['language'] === $language ? 'selected' : '' ?>><?= nurse_h($language) ?></option><?php endforeach; ?></select></label>
            <label class="form-field">Time zone<select name="timezone"><?php foreach ($allowedTimezones as $timezone): ?><option value="<?= nurse_h($timezone) ?>" <?= $formValues['timezone'] === $timezone ? 'selected' : '' ?>><?= nurse_h($timezone) ?></option><?php endforeach; ?></select></label>
          </div>
          <label class="toggle-row"><span>Dark mode</span><span class="switch"><input type="checkbox" name="dark_mode" value="1" <?= !empty($preferences['dark_mode']) ? 'checked' : '' ?>><span class="switch-track"></span></span></label>
          <div class="modal-actions"><button class="button button-primary" type="submit">Save Preferences</button></div>
        </form>
      </section>
    <?php endif; ?>
  </div>
</div>
<script>
const nursePhotoInput=document.getElementById('photo');
if(nursePhotoInput)nursePhotoInput.addEventListener('change',()=>{
  const file=nursePhotoInput.files&&nursePhotoInput.files[0];
  if(!file)return;
  const preview=document.getElementById('photo-preview');
  const image=document.createElement('img');image.alt='Selected profile photo';image.src=URL.createObjectURL(file);preview.replaceChildren(image);
});
</script>
<?php nurse_page_footer(); ?>
