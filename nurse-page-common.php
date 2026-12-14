<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once __DIR__ . '/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'nurse') {
    header('Location: index.html');
    exit;
}

$nurseUserId = (int)$_SESSION['user_id'];
$nurseName = trim((string)($_SESSION['user_name'] ?? 'Nurse'));
$staffStmt = $pdo->prepare("SELECT id, department_id, phone, shift, job_title FROM staff WHERE user_id = ? AND staff_type = 'nurse' LIMIT 1");
$staffStmt->execute([$nurseUserId]);
$nurseStaff = $staffStmt->fetch() ?: [];
$nurseStaffId = (int)($nurseStaff['id'] ?? 0);
$initialParts = preg_split('/\s+/', $nurseName, -1, PREG_SPLIT_NO_EMPTY);
$nurseInitials = '';
foreach (array_slice($initialParts ?: [], 0, 2) as $part) {
    $nurseInitials .= strtoupper(substr($part, 0, 1));
}
if ($nurseInitials === '') {
    $nurseInitials = 'NU';
}
$csrfToken = $_SESSION['nurse_module_csrf'] ?? '';
if (!is_string($csrfToken) || strlen($csrfToken) < 32) {
    $csrfToken = bin2hex(random_bytes(32));
    $_SESSION['nurse_module_csrf'] = $csrfToken;
}
$preferenceStmt = $pdo->prepare('SELECT dark_mode, photo_path FROM nurse_preferences WHERE user_id = ?');
$preferenceStmt->execute([$nurseUserId]);
$nursePreferences = $preferenceStmt->fetch() ?: ['dark_mode' => 0, 'photo_path' => null];
$photoPattern = '/^image\/nurse-profile-' . $nurseUserId . '-[a-f0-9]{24}\.(?:jpg|png|webp)$/';
$photoPath = is_string($nursePreferences['photo_path'] ?? null)
    && preg_match($photoPattern, $nursePreferences['photo_path'])
    && is_file(__DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $nursePreferences['photo_path']))
        ? $nursePreferences['photo_path']
        : null;
$nursePreferences['photo_path'] = $photoPath;
$nurseDarkMode = (bool)$nursePreferences['dark_mode'];
$unreadStmt = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE recipient_id = ? AND read_at IS NULL');
$unreadStmt->execute([$nurseUserId]);
$nurseUnreadMessages = (int)$unreadStmt->fetchColumn();

function nurse_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function nurse_valid_csrf(): bool
{
    $submitted = $_POST['csrf_token'] ?? '';
    return is_string($submitted)
        && isset($_SESSION['nurse_module_csrf'])
        && hash_equals($_SESSION['nurse_module_csrf'], $submitted);
}

function nurse_set_flash(string $message, string $type = 'success'): void
{
    $_SESSION['nurse_module_flash'] = $message;
    $_SESSION['nurse_module_flash_type'] = $type;
}

function nurse_page_header(string $title, string $active): void
{
    global $nurseName, $nurseInitials, $nurseUnreadMessages, $nurseDarkMode, $nursePreferences;
    $flash = (string)($_SESSION['nurse_module_flash'] ?? '');
    $flashType = (string)($_SESSION['nurse_module_flash_type'] ?? 'success');
    unset($_SESSION['nurse_module_flash'], $_SESSION['nurse_module_flash_type']);
    $links = [
        'dashboard' => ['nurse dashboard.php', 'Dashboard'],
        'patients' => ['nurse-patients.php', 'My Patients'],
        'appointments' => ['nurse-appointments.php', 'Appointments'],
        'medications' => ['nurse-medications.php', 'Medications'],
        'tasks' => ['nurse-tasks.php', 'Tasks'],
        'reports' => ['nurse-reports.php', 'Reports'],
        'messages' => ['nurse-messages.php', 'Messages'],
        'settings' => ['nurse-settings.php', 'Settings']
    ];
    $icons = [
        'dashboard' => '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7h-6v7H4a1 1 0 0 1-1-1V10Z" fill="currentColor"/></svg>',
        'patients' => '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><circle cx="17" cy="9" r="2.5" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-5a5 5 0 0 1 5 5h-3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>',
        'appointments' => '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18m-12 5h2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>',
        'medications' => '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M8 5a4 4 0 0 0-5.7 5.7l10 10A4 4 0 0 0 18 15L8 5Zm-4 5 5.7-5.7M14 5h7m-3.5-3.5v7" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>',
        'tasks' => '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="4" y="3" width="16" height="18" rx="2" stroke="currentColor" stroke-width="2"/><path d="m8 9 2 2 4-4m-6 9h8" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
        'reports' => '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 20V11m8 9V4m8 16v-6" stroke="currentColor" stroke-width="3" stroke-linecap="round"/><path d="M2 21h20" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>',
        'messages' => '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 5h16v12H9l-5 4V5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 10h8m-8 4h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>',
        'settings' => '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 3 2 1 2-.3 1 2 2 1-.3 2 1 2-1 2 .3 2-2 1-1 2-2-.3-2 1-2-1-2 .3-1-2-2-1 .3-2-1-2 1-2-.3-2 2-1 1-2 2 .3 2-1Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/></svg>',
        'logout' => '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5m5-4 4-4-4-4m4 4H9" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>'
    ];
    ?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#064a9b">
  <title><?= nurse_h($title) ?> | HMS Hospital</title>
  <link rel="stylesheet" href="nurse-pages.css">
  <style>
    .brand-mark { font-size: 0; }
    .brand-mark svg { width: 36px; height: 36px; }
    .nav-icon { width: 18px; height: 18px; flex: 0 0 18px; display: grid; place-items: center; font-size: 0; }
    .nav-icon svg { display: block; width: 17px; height: 17px; }
  </style>
  <link rel="stylesheet" href="dashboard-sidebar.css">
</head>
<body class="nurse-page<?= $nurseDarkMode ? ' dark-mode' : '' ?>">
  <div class="app-shell">
    <aside class="sidebar" id="sidebar" aria-label="Nurse navigation">
      <a class="brand" href="nurse dashboard.php">
        <span class="brand-mark" aria-hidden="true"><svg viewBox="0 0 36 36" fill="none"><path d="M18 2 31 6v11c0 8.5-5.3 13.7-13 17C10.3 30.7 5 25.5 5 17V6L18 2Z" fill="currentColor"/><path d="M16 8h4v7h7v4h-7v7h-4v-7H9v-4h7V8Z" fill="#0752ab"/></svg></span>
        <span><span class="brand-name">HMS</span><span class="brand-caption">Hospital Management System</span></span>
      </a>
      <div class="profile">
        <div class="avatar">
          <?php if (!empty($nursePreferences['photo_path'])): ?>
            <img src="<?= nurse_h($nursePreferences['photo_path']) ?>" alt="">
          <?php else: ?>
            <?= nurse_h($nurseInitials) ?>
          <?php endif; ?>
        </div>
        <div class="profile-copy"><h2><?= nurse_h($nurseName) ?></h2><p>Staff Nurse</p><span class="online">Online</span></div>
      </div>
      <nav aria-label="Nurse modules">
        <ul class="nav-list">
          <?php foreach ($links as $key => [$href, $label]): ?>
            <li><a class="nav-link<?= $key === $active ? ' active' : '' ?>" href="<?= nurse_h($href) ?>" <?= $key === $active ? 'aria-current="page"' : '' ?>>
              <span class="nav-icon" aria-hidden="true"><?= $icons[$key] ?></span><span class="nav-label"><?= nurse_h($label) ?></span>
              <?php if ($key === 'messages' && $nurseUnreadMessages > 0): ?><span class="nav-count"><?= number_format($nurseUnreadMessages) ?></span><?php endif; ?>
            </a></li>
          <?php endforeach; ?>
        </ul>
      </nav>
      <div class="sidebar-bottom"><a class="nav-link" href="logout.php"><span class="nav-icon" aria-hidden="true"><?= $icons['logout'] ?></span><span class="nav-label">Logout</span></a></div>
    </aside>
    <button class="sidebar-backdrop" id="sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>
    <main class="main-content">
      <header class="topbar">
        <button class="topbar-button menu-toggle" id="menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false">☰</button>
        <div class="welcome-copy"><h1><?= nurse_h(strtoupper($title)) ?></h1><p>Welcome back, <?= nurse_h($nurseName) ?></p></div>
        <div class="topbar-actions"><a class="topbar-button message-shortcut" href="nurse-messages.php" aria-label="<?= number_format($nurseUnreadMessages) ?> unread messages">✉<?php if ($nurseUnreadMessages): ?><span class="notification-count"><?= number_format($nurseUnreadMessages) ?></span><?php endif; ?></a><time><?= date('d M Y | h:i A') ?></time></div>
      </header>
      <?php if ($flash !== ''): ?><div class="flash <?= $flashType === 'error' ? 'error' : '' ?>" role="status"><?= nurse_h($flash) ?></div><?php endif; ?>
      <div class="page-content">
<?php
}

function nurse_page_footer(): void
{
    ?>
      </div>
      <footer class="footer">© <?= date('Y') ?> Hospital Management System. All rights reserved.</footer>
    </main>
  </div>
  <script>
    const nurseSidebar = document.getElementById('sidebar');
    const nurseBackdrop = document.getElementById('sidebar-backdrop');
    const nurseMenu = document.getElementById('menu-toggle');
    nurseMenu.addEventListener('click', () => {
      const open = nurseSidebar.classList.toggle('open');
      nurseBackdrop.hidden = !open;
      nurseMenu.setAttribute('aria-expanded', String(open));
    });
    nurseBackdrop.addEventListener('click', () => {
      nurseSidebar.classList.remove('open');
      nurseBackdrop.hidden = true;
      nurseMenu.setAttribute('aria-expanded', 'false');
    });
  </script>
</body>
</html>
<?php
}
