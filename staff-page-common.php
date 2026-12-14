<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once __DIR__ . '/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'staff') {
    header('Location: index.html');
    exit;
}

$staffUserId = (int)$_SESSION['user_id'];
$staffName = trim((string)($_SESSION['user_name'] ?? 'Staff Member'));
$staffStmt = $pdo->prepare(
    "SELECT s.id, s.department_id, s.employee_number, s.job_title, s.phone, s.shift, s.status,
            u.email, d.name AS department_name
     FROM staff s
     JOIN users u ON u.id = s.user_id AND u.role = 'staff'
     LEFT JOIN departments d ON d.id = s.department_id
     WHERE s.user_id = ? AND s.staff_type = 'staff'
     LIMIT 1"
);
$staffStmt->execute([$staffUserId]);
$staffProfile = $staffStmt->fetch();
if (!$staffProfile) {
    http_response_code(403);
    exit('Staff profile not found.');
}
$staffId = (int)$staffProfile['id'];
$staffDepartmentId = $staffProfile['department_id'] !== null ? (int)$staffProfile['department_id'] : null;
$staffInitials = '';
foreach (array_slice(preg_split('/\s+/', $staffName, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 2) as $part) {
    $staffInitials .= strtoupper(substr($part, 0, 1));
}
if ($staffInitials === '') {
    $staffInitials = 'ST';
}

$staffCsrfToken = $_SESSION['staff_module_csrf'] ?? '';
if (!is_string($staffCsrfToken) || strlen($staffCsrfToken) < 32) {
    $staffCsrfToken = bin2hex(random_bytes(32));
    $_SESSION['staff_module_csrf'] = $staffCsrfToken;
}
$staffPreferencesStmt = $pdo->prepare('SELECT * FROM staff_preferences WHERE user_id = ?');
$staffPreferencesStmt->execute([$staffUserId]);
$staffPreferences = $staffPreferencesStmt->fetch() ?: [
    'appointment_reminders' => 1,
    'messages' => 1,
    'email_notifications' => 1,
    'sms_alerts' => 0,
    'dark_mode' => 0,
    'language' => 'English',
    'timezone' => 'Africa/Nairobi'
];
$staffDarkMode = (bool)$staffPreferences['dark_mode'];
$staffUnreadStmt = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE recipient_id = ? AND read_at IS NULL');
$staffUnreadStmt->execute([$staffUserId]);
$staffUnreadMessages = (int)$staffUnreadStmt->fetchColumn();
$staffUnreadNotifications = 0;

function staff_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function staff_valid_csrf(): bool
{
    $submitted = $_POST['csrf_token'] ?? '';
    return is_string($submitted)
        && isset($_SESSION['staff_module_csrf'])
        && hash_equals($_SESSION['staff_module_csrf'], $submitted);
}

function staff_set_flash(string $message, string $type = 'success'): void
{
    $_SESSION['staff_module_flash'] = $message;
    $_SESSION['staff_module_flash_type'] = $type;
}

function staff_patient_scope_sql(): string
{
    return "(p.created_by = ? OR EXISTS (
        SELECT 1
        FROM admissions scope_adm
        LEFT JOIN staff scope_staff ON scope_staff.id = scope_adm.attending_staff_id
        WHERE scope_adm.patient_id = p.id AND scope_adm.status = 'admitted'
          AND (scope_adm.attending_staff_id = ? OR scope_staff.department_id = ?)
    ) OR EXISTS (
        SELECT 1 FROM appointments scope_appt
        WHERE scope_appt.patient_id = p.id
          AND (scope_appt.created_by = ? OR scope_appt.department_id = ?)
    ))";
}

function staff_patient_scope_params(): array
{
    global $staffUserId, $staffId, $staffDepartmentId;
    return [$staffUserId, $staffId, $staffDepartmentId, $staffUserId, $staffDepartmentId];
}

function staff_appointment_scope_sql(): string
{
    return "(a.created_by = ? OR (? IS NOT NULL AND a.department_id = ?) OR EXISTS (
        SELECT 1
        FROM admissions scope_adm
        LEFT JOIN staff scope_staff ON scope_staff.id = scope_adm.attending_staff_id
        WHERE scope_adm.patient_id = a.patient_id AND scope_adm.status = 'admitted'
          AND (scope_adm.attending_staff_id = ? OR scope_staff.department_id = ?)
    ))";
}

function staff_appointment_scope_params(): array
{
    global $staffUserId, $staffId, $staffDepartmentId;
    return [$staffUserId, $staffDepartmentId, $staffDepartmentId, $staffId, $staffDepartmentId];
}

function staff_page_header(string $title, string $active): void
{
    global $staffName, $staffInitials, $staffProfile, $staffUnreadMessages, $staffUnreadNotifications, $staffDarkMode, $pdo, $staffUserId;
    if ($active === 'tasks') {
        $notificationStmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL');
        $notificationStmt->execute([$staffUserId]);
        $staffUnreadNotifications = (int)$notificationStmt->fetchColumn();
    }
    $flash = (string)($_SESSION['staff_module_flash'] ?? '');
    $flashType = (string)($_SESSION['staff_module_flash_type'] ?? 'success');
    unset($_SESSION['staff_module_flash'], $_SESSION['staff_module_flash_type']);
    $links = [
        'dashboard' => ['staff dashboard.php', 'Dashboard'],
        'tasks' => ['staff-tasks.php', 'My Tasks'],
        'appointments' => ['staff-appointments.php', 'Appointments'],
        'patients' => ['staff-patients.php', 'Patients'],
        'records' => ['staff-medical-records.php', 'Medical Records'],
        'messages' => ['staff-messages.php', 'Messages'],
        'reports' => ['staff-reports.php', 'Reports'],
        'schedule' => ['staff-schedule.php', 'Schedule']
    ];
    $icons = [
        'dashboard' => '<path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7h-6v7H4a1 1 0 0 1-1-1V10Z" fill="currentColor"/>',
        'tasks' => '<rect x="4" y="3" width="16" height="18" rx="2" stroke="currentColor" stroke-width="2"/><path d="m8 9 2 2 4-4m-6 9h8" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>',
        'appointments' => '<rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>',
        'patients' => '<circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><circle cx="17" cy="9" r="2.5" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-5a5 5 0 0 1 5 5h-3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>',
        'records' => '<path d="M5 3h10l4 4v14H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z" stroke="currentColor" stroke-width="2"/><path d="M14 3v5h5M8 13h8m-8 4h8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>',
        'messages' => '<path d="M4 5h16v12H9l-5 4V5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 10h8m-8 4h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>',
        'reports' => '<path d="M4 20V11m8 9V4m8 16v-6" stroke="currentColor" stroke-width="3" stroke-linecap="round"/><path d="M2 21h20" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>',
        'schedule' => '<rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18m-12 5h2m4 0h2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>',
        'profile' => '<circle cx="12" cy="8" r="4" stroke="currentColor" stroke-width="2"/><path d="M4 21a8 8 0 0 1 16 0" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>',
        'settings' => '<path d="m12 3 2 1 2-.3 1 2 2 1-.3 2 1 2-1 2 .3 2-2 1-1 2-2-.3-2 1-2-1-2 .3-1-2-2-1 .3-2-1-2 1-2-.3-2 2-1 1-2 2 .3 2-1Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/>',
        'logout' => '<path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5m5-4 4-4-4-4m4 4H9" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>'
    ];
    ?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#0c3d7c">
  <title><?= staff_h($title) ?> | HMS Hospital</title>
  <link rel="stylesheet" href="staff-pages.css">
  <link rel="stylesheet" href="dashboard-sidebar.css">
</head>
<body class="staff-page<?= $staffDarkMode ? ' dark-mode' : '' ?>">
  <div class="app-shell">
    <aside class="sidebar" id="sidebar" aria-label="Staff navigation">
      <a class="brand" href="staff dashboard.php" aria-label="HMS Hospital staff dashboard">
        <span class="brand-mark" aria-hidden="true"><svg viewBox="0 0 36 36" fill="none"><path d="M18 2 31 6v11c0 8.5-5.3 13.7-13 17C10.3 30.7 5 25.5 5 17V6L18 2Z" fill="currentColor"/><path d="M16 8h4v7h7v4h-7v7h-4v-7H9v-4h7V8Z" fill="#0752ab"/></svg></span>
        <span><span class="brand-name">HMS</span><span class="brand-caption">Hospital Management System</span></span>
      </a>
      <div class="profile" id="profile">
        <div class="avatar" aria-hidden="true"><?= staff_h($staffInitials) ?></div>
        <div class="profile-copy"><h2><?= staff_h($staffName) ?></h2><p><?= staff_h($staffProfile['job_title'] ?: 'Staff Member') ?></p><span class="online">Online</span></div>
      </div>
      <nav aria-label="Staff modules"><ul class="nav-list">
        <?php foreach ($links as $key => [$href, $label]): ?>
          <li><a class="nav-link<?= $key === $active ? ' active' : '' ?>" href="<?= staff_h($href) ?>" <?= $key === $active ? 'aria-current="page"' : '' ?>>
            <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><?= $icons[$key] ?></svg><span class="nav-label"><?= staff_h($label) ?></span>
            <?php if ($key === 'messages' && $staffUnreadMessages > 0): ?><span class="nav-count"><?= number_format($staffUnreadMessages) ?></span><?php endif; ?>
          </a></li>
        <?php endforeach; ?>
      </ul></nav>
      <div class="sidebar-bottom"><a class="nav-link" href="logout.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><?= $icons['logout'] ?></svg><span class="nav-label">Logout</span></a></div>
    </aside>
    <button class="sidebar-backdrop" id="sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>
    <main class="main-content">
      <header class="topbar">
        <button class="topbar-button menu-toggle" id="menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false" aria-controls="sidebar"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        <div class="welcome-copy"><h1><?= staff_h(strtoupper($title)) ?></h1><p>Welcome back, <?= staff_h($staffName) ?><?= $active === 'tasks' ? ' 👋' : '' ?></p></div>
        <div class="topbar-actions">
          <?php if ($active === 'tasks'): ?>
            <a class="topbar-button" href="staff dashboard.php" aria-label="<?= number_format($staffUnreadNotifications) ?> unread notifications"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9Zm-8 12h4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg><?php if ($staffUnreadNotifications > 0): ?><span class="notification-count"><?= number_format($staffUnreadNotifications) ?></span><?php endif; ?></a>
          <?php else: ?>
            <a class="topbar-button" href="staff-messages.php" aria-label="<?= number_format($staffUnreadMessages) ?> unread messages"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 5h16v12H9l-5 4V5Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><path d="M8 10h8m-8 4h5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg><?php if ($staffUnreadMessages > 0): ?><span class="notification-count"><?= number_format($staffUnreadMessages) ?></span><?php endif; ?></a>
          <?php endif; ?>
          <time datetime="<?= date('c') ?>"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg><?= date('d M Y | h:i A') ?></time>
        </div>
      </header>
      <?php if ($flash !== ''): ?><div class="flash<?= $flashType === 'error' ? ' error' : '' ?>" role="status"><?= staff_h($flash) ?></div><?php endif; ?>
      <?php if ($staffDarkMode): ?><style>.staff-page.dark-mode{--page:#111827;--surface:#1f2937;--text:#e5e7eb;--muted:#aab4c3;--line:#374151;background:var(--page);color:var(--text)}.dark-mode .panel,.dark-mode .stat-card,.dark-mode .task-card,.dark-mode .schedule-day,.dark-mode .settings-nav{background:var(--surface);border-color:var(--line);color:var(--text)}.dark-mode input,.dark-mode select,.dark-mode textarea{background:#111827;color:var(--text);border-color:var(--line)}</style><?php endif; ?>
      <div class="page-content">
<?php
}

function staff_page_footer(): void
{
    ?>
      </div>
      <footer class="footer">© <?= date('Y') ?> Hospital Management System. All rights reserved.</footer>
    </main>
  </div>
  <script>
    const staffSidebar = document.getElementById('sidebar');
    const staffBackdrop = document.getElementById('sidebar-backdrop');
    const staffMenu = document.getElementById('menu-toggle');
    staffMenu.addEventListener('click', () => {
      const open = staffSidebar.classList.toggle('open');
      staffBackdrop.hidden = !open;
      staffMenu.setAttribute('aria-expanded', String(open));
    });
    staffBackdrop.addEventListener('click', () => {
      staffSidebar.classList.remove('open');
      staffBackdrop.hidden = true;
      staffMenu.setAttribute('aria-expanded', 'false');
    });
  </script>
</body>
</html>
<?php
}
