<?php
session_start();

$loggedOut = isset($_GET['logged_out']) && $_GET['logged_out'] === '1';
if (!isset($_SESSION['user_id']) && !$loggedOut) {
    header('Location: index.html');
    exit;
}

$role = $_SESSION['user_role'] ?? '';
$returnPages = [
    'admin' => 'admin dashboard.php',
    'doctor' => 'doctor dashboard.php',
    'nurse' => 'nurse dashboard.php',
    'staff' => 'staff dashboard.php',
    'patient' => 'patient dashboard.php'
];
$returnUrl = $returnPages[$role] ?? 'index.html';
$userName = $_SESSION['user_name'] ?? 'User';
if (!$loggedOut && empty($_SESSION['logout_csrf'])) {
    $_SESSION['logout_csrf'] = bin2hex(random_bytes(32));
}
$message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (is_string($token) && hash_equals($_SESSION['logout_csrf'], $token)) {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
        header('Location: logout.php?logged_out=1');
        exit;
    }
    http_response_code(400);
    $message = 'Your sign-out form expired. Please reload this page and try again.';
}

$initials = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $userName), 0, 2));
if ($initials === '') {
    $initials = 'U';
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $loggedOut ? 'Signed Out' : 'Confirm Logout' ?> | HMS Hospital</title>
  <style>
    :root{font-family:Inter,"Segoe UI",Arial,sans-serif;color:#17243a;background:#ffffff;font-synthesis:none;text-rendering:optimizeLegibility;-webkit-font-smoothing:antialiased}
    *{box-sizing:border-box}body{min-width:320px;min-height:100vh;margin:0;display:grid;place-items:center}button,input,select{font:inherit}a{color:inherit;text-decoration:none}
    .brand{position:fixed;z-index:3;top:24px;left:25px;display:flex;align-items:center;gap:10px;padding:0 5px;color:#fff;text-decoration:none}.brand-mark{width:40px;height:40px;display:grid;place-items:center;border:2px solid #eaa24d;border-radius:10px;color:#eaa24d;font-size:22px;font-weight:800}.brand-name{display:block;font-size:21px;font-weight:730;line-height:1}.brand-caption{display:block;margin-top:3px;color:#c5d0e6;font-size:8px;white-space:nowrap}
    .card{position:relative;z-index:2;width:min(520px,92vw);padding:40px 32px;border-radius:16px;background:#fff;box-shadow:0 20px 60px rgba(20,40,70,.16);text-align:center}
    .card h1{margin:0 0 12px;font-size:24px;font-weight:760;line-height:1.25;letter-spacing:-.4px;color:#17243a}
    .card p{margin:0 0 24px;color:#64748b;font-size:15px;line-height:1.5}
    .avatar{width:60px;height:60px;margin:0 auto 16px;display:grid;place-items:center;border-radius:50%;color:#fff;background:linear-gradient(135deg,#2768cc,#101a3c);font-size:26px;font-weight:700}
    .user-name{margin:0 0 6px;font-size:20px;font-weight:700;color:#17243a}
    .user-role{margin:0 0 16px;font-size:13px;color:#64748b}
    .form-actions{display:flex;justify-content:center;gap:12px;margin-top:8px}
    .button{min-height:42px;display:inline-flex;align-items:center;justify-content:center;gap:8px;padding:0 20px;border:0;border-radius:8px;font-size:14px;font-weight:650;cursor:pointer;transition:filter .15s ease,transform .15s ease}
    .button:hover{filter:brightness(.94);transform:translateY(-1px)}
    .button.secondary{color:#64748b;background:#fff;border:1px solid #dfe6ef}
    .button.primary{color:#fff;background:#101a3c}
    .button.logout{color:#fff;background:#c44536}
    .button.cancel{color:#fff;background:#64748b}
    .footer-note{margin-top:24px;font-size:12px;color:#94a3b8}
    .footer-note a{color:#2768cc}
    .error{color:#c44536;font-size:13px;margin-bottom:16px}
    @media(max-width:480px){.brand{top:15px;left:15px}.card{padding:32px 20px}.form-actions{flex-direction:column}.button{width:100%}}
  </style>
</head>
<body>
  <?php if (!$loggedOut): ?>
    <a class="brand" href="<?= htmlspecialchars($returnUrl, ENT_QUOTES, 'UTF-8') ?>"><span class="brand-mark">✚</span><span><span class="brand-name">HMS</span><span class="brand-caption">Hospital Management System</span></span></a>
    <main class="card" role="dialog" aria-modal="true" aria-labelledby="logout-title">
      <div class="avatar" aria-hidden="true"><?= htmlspecialchars($initials) ?></div>
      <h1 id="logout-title">Confirm Sign Out</h1>
      <p class="user-name"><?= htmlspecialchars($userName, ENT_QUOTES, 'UTF-8') ?></p>
      <p class="user-role"><?= htmlspecialchars(ucfirst($role ?: 'User'), ENT_QUOTES, 'UTF-8') ?></p>
      <p>You will be signed out of your HMS account.</p>
      <?php if ($message !== ''): ?><p class="error"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
      <div class="form-actions">
        <a class="button cancel" href="<?= htmlspecialchars($returnUrl, ENT_QUOTES, 'UTF-8') ?>">Cancel</a>
        <form method="post" action="logout.php" style="margin:0"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['logout_csrf'], ENT_QUOTES, 'UTF-8') ?>"><button class="button logout" type="submit">Yes, Sign Out</button></form>
      </div>
      <p class="footer-note">Not <?= htmlspecialchars($userName, ENT_QUOTES, 'UTF-8') ?>? <a href="index.html">Switch account</a></p>
    </main>
  <?php else: ?>
    <a class="brand" href="index.html"><span class="brand-mark">✚</span><span><span class="brand-name">HMS</span><span class="brand-caption">Hospital Management System</span></span></a>
    <main class="card">
      <div class="avatar" aria-hidden="true">✓</div>
      <h1>Signed Out Successfully</h1>
      <p class="user-name"><?= htmlspecialchars($userName, ENT_QUOTES, 'UTF-8') ?></p>
      <p>You have been signed out of your HMS account.</p>
      <div class="form-actions">
        <a class="button primary" href="index.html">Sign In Again</a>
      </div>
    </main>
  <?php endif; ?>
</body>
</html>
