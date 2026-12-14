<?php
session_start();
require_once __DIR__ . '/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'staff') {
    header('Location: index.html');
    exit;
}

$staffName = $_SESSION['user_name'] ?? 'Staff Member';
$staffUserId = (int)$_SESSION['user_id'];

$staffStmt = $pdo->prepare('SELECT id FROM staff WHERE user_id = ? AND staff_type = "staff"');
$staffStmt->execute([$staffUserId]);
$staffId = (int)$staffStmt->fetchColumn();

$staffInitials = '';
$nameParts = explode(' ', $staffName);
if (count($nameParts) >= 2) {
    $staffInitials = strtoupper($nameParts[0][0] . $nameParts[1][0]);
} else {
    $staffInitials = strtoupper(substr($staffName, 0, 2));
}

// ==================== DATABASE QUERIES ====================

$scheduleStmt = $pdo->prepare(
    'SELECT a.*, p.full_name AS patient_name, adm.room_id, r.room_number
     FROM appointments a
     JOIN patients p ON p.id = a.patient_id
     LEFT JOIN admissions adm ON adm.patient_id = p.id AND adm.status = "admitted"
     LEFT JOIN rooms r ON r.id = adm.room_id
     WHERE DATE(a.scheduled_at) = CURDATE()
       AND (adm.attending_staff_id = ? OR a.department_id IN (SELECT department_id FROM staff WHERE id = ?))
     ORDER BY a.scheduled_at ASC
     LIMIT 10'
);
$scheduleStmt->execute([$staffId, $staffId]);
$scheduleRows = $scheduleStmt->fetchAll();

$patientsStmt = $pdo->prepare(
    'SELECT p.*, adm.room_id, r.room_number, adm.admitted_at
     FROM patients p
     JOIN admissions adm ON adm.patient_id = p.id AND adm.status = "admitted"
     LEFT JOIN rooms r ON r.id = adm.room_id
     WHERE adm.attending_staff_id = ?
     ORDER BY adm.admitted_at DESC
     LIMIT 10'
);
$patientsStmt->execute([$staffId]);
$myPatients = $patientsStmt->fetchAll();

$overviewStmt = $pdo->prepare(
    'SELECT p.care_status, COUNT(*) AS cnt
     FROM patients p
     JOIN admissions adm ON adm.patient_id = p.id AND adm.status = "admitted"
     WHERE adm.attending_staff_id = ?
     GROUP BY p.care_status'
);
$overviewStmt->execute([$staffId]);
$overviewCounts = ['Stable' => 0, 'Critical' => 0, 'Under Observation' => 0];
foreach ($overviewStmt->fetchAll() as $row) {
    $status = $row['care_status'];
    if ($status === 'Stable' || $status === 'Recovering') $overviewCounts['Stable'] += (int)$row['cnt'];
    elseif ($status === 'Critical' || $status === 'Admitted') $overviewCounts['Critical'] += (int)$row['cnt'];
    else $overviewCounts['Under Observation'] += (int)$row['cnt'];
}
$overviewTotal = array_sum($overviewCounts);

$alertsStmt = $pdo->prepare(
    'SELECT n.*, p.full_name AS patient_name, adm.room_id
     FROM notifications n
     LEFT JOIN patients p ON p.user_id = n.user_id
     LEFT JOIN admissions adm ON adm.patient_id = p.id AND adm.status = "admitted"
     WHERE n.user_id = ?
     ORDER BY n.created_at DESC
     LIMIT 5'
);
$alertsStmt->execute([$staffUserId]);
$alertsRows = $alertsStmt->fetchAll();

$medsStmt = $pdo->prepare(
    'SELECT a.*, p.full_name AS patient_name, adm.room_id, r.room_number
     FROM appointments a
     JOIN patients p ON p.id = a.patient_id
     LEFT JOIN admissions adm ON adm.patient_id = p.id AND adm.status = "admitted"
     LEFT JOIN rooms r ON r.id = adm.room_id
     WHERE a.scheduled_at > NOW()
       AND (adm.attending_staff_id = ? OR a.department_id IN (SELECT department_id FROM staff WHERE id = ?))
     ORDER BY a.scheduled_at ASC
     LIMIT 10'
);
$medsStmt->execute([$staffId, $staffId]);
$medsRows = $medsStmt->fetchAll();

$tasksStmt = $pdo->prepare(
 'SELECT status, COUNT(*) AS cnt
  FROM nurse_tasks
  WHERE assigned_to = ?
  GROUP BY status'
);
$tasksStmt->execute([$staffUserId]);
$tasksCounts = ['todo' => 0, 'in_progress' => 0, 'done' => 0];
foreach ($tasksStmt->fetchAll() as $row) {
    $tasksCounts[$row['status']] = (int)$row['cnt'];
}
$tasksTotal = array_sum($tasksCounts);
$todayTasksStmt = $pdo->prepare(
 "SELECT COUNT(*) FROM nurse_tasks
  WHERE assigned_to = ? AND DATE(due_at) = CURDATE() AND status <> 'done'"
);
$todayTasksStmt->execute([$staffUserId]);
$todaysTasks = (int)$todayTasksStmt->fetchColumn();

$unreadStmt = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE recipient_id = ? AND read_at IS NULL');
$unreadStmt->execute([$staffUserId]);
$unreadMessages = (int)$unreadStmt->fetchColumn();

$messagesStmt = $pdo->prepare(
    'SELECT m.*, s.full_name AS sender_name
     FROM messages m
     JOIN users s ON s.id = m.sender_id
     WHERE m.recipient_id = ?
     ORDER BY m.created_at DESC
     LIMIT 5'
);
$messagesStmt->execute([$staffUserId]);
$messagesRows = $messagesStmt->fetchAll();

// Summary stats
$assignedPatients = count($myPatients);
$medicationsDue = count($medsRows);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#064a9b">
  <title>Staff Dashboard | HMS Hospital</title>
  <style>
    :root {
      color-scheme: light;
      font-family: Inter, "Segoe UI", Arial, sans-serif;
      color: #17243a;
      background: #f5f7fb;
      font-synthesis: none;
      text-rendering: optimizeLegibility;
      -webkit-font-smoothing: antialiased;
      --blue: #2874d6;
      --blue-dark: #064a9b;
      --muted: #78859a;
      --line: #e8edf4;
      --shadow: 0 3px 12px rgba(30, 55, 88, .055);
    }

    * { box-sizing: border-box; }
    body { min-width: 320px; min-height: 100vh; margin: 0; }
    a { color: inherit; }
    button { font: inherit; }

    .app-shell { min-height: 100vh; display: grid; grid-template-columns: 202px minmax(0, 1fr); }
    .sidebar { position: sticky; top: 0; height: 100vh; display: flex; flex-direction: column; overflow-y: auto; padding: 17px 10px; color: #fff; background: linear-gradient(180deg,#121c40,#0c1737 72%,#101a3c) }
    .brand { display: flex; align-items: center; gap: 8px; padding: 0 5px; color: #fff; text-decoration: none; }
    .brand-mark { width: 37px; height: 40px; display: grid; place-items: center; }
    .brand-mark svg { width: 36px; height: 36px; }
    .brand-name { display: block; font-size: 23px; font-weight: 730; line-height: 1; }
    .brand-caption { display: block; margin-top: 3px; font-size: 8px; white-space: nowrap; }

    .profile { display: flex; align-items: center; gap: 9px; margin: 20px 2px; padding: 0 4px; }
    .avatar { width: 40px; height: 40px; flex: 0 0 40px; display: grid; place-items: center; overflow: hidden; border: 2px solid rgba(255,255,255,.75); border-radius: 50%; color: #11427e; background: #d9ecfc; font-size: 12px; font-weight: 700; }
    .profile-copy { min-width: 0; }
    .profile h2 { overflow: hidden; margin: 0 0 3px; font-size: 11px; text-overflow: ellipsis; white-space: nowrap; }
    .profile p { margin: 0; color: #d3e2f5; font-size: 9px; }
    .online { display: inline-flex; align-items: center; gap: 5px; margin-top: 5px; color: #eff8ff; font-size: 9px; }
    .online::before { width: 6px; height: 6px; border-radius: 50%; background: #56d47a; content: ""; }

    .nav-list { display: grid; gap: 4px; margin: 0; padding: 0; list-style: none; }
    .nav-link { min-height: 38px; display: flex; align-items: center; gap: 9px; padding: 0 9px; border-radius: 7px; color: #e0eaf8; font-size: 11px; text-decoration: none; }
    .nav-link svg { width: 17px; height: 17px; flex: 0 0 auto; }
    .nav-link:hover { color: #fff; background: rgba(255,255,255,.1); }
    .nav-link.active { color: #fff; background: var(--blue); box-shadow: 0 5px 14px rgba(20,66,133,.25); }
    .sidebar-bottom { margin-top: auto; padding-top: 12px; }

    .main-content { min-width: 0; padding: 14px 16px 9px; }
    .topbar { min-height: 52px; display: flex; align-items: center; justify-content: space-between; gap: 12px; margin: 0 2px 10px; }
    .welcome-copy h1 { margin: 0; color: #0752ab; font-size: 18px; font-weight: 750; line-height: 1.25; }
    .welcome-copy p { margin: 4px 0 0; color: #67758b; font-size: 11px; }
    .wave { color: #e9aa31; }
    .topbar-actions { display: flex; align-items: center; gap: 9px; }
    .topbar-button { position: relative; width: 29px; height: 31px; display: grid; place-items: center; padding: 0; border: 0; border-radius: 6px; color: #34445c; background: transparent; cursor: pointer; }
    .topbar-button:hover { color: var(--blue); background: #eaf1fa; }
    .topbar-button svg { width: 18px; height: 18px; }
    .notification-count { position: absolute; top: -1px; right: -2px; width: 14px; height: 14px; display: grid; place-items: center; border: 1px solid #fff; border-radius: 50%; color: #fff; background: #e83f50; font-size: 8px; font-weight: 700; }
    .date-time { color: #49566b; font-size: 9px; white-space: nowrap; }
    .menu-toggle { display: none; }
    .notification-panel { position: absolute; z-index: 30; top: 58px; right: 18px; width: min(300px, calc(100vw - 32px)); padding: 13px; border: 1px solid var(--line); border-radius: 10px; background: #fff; box-shadow: 0 12px 30px rgba(25,45,70,.16); }
    .notification-panel[hidden] { display: none; }
    .notification-panel h2 { margin: 0 0 8px; font-size: 13px; }
    .notification-panel p { margin: 0; padding: 8px 0; border-top: 1px solid var(--line); color: #59667b; font-size: 10px; line-height: 1.4; }

    .summary-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 9px; margin-bottom: 10px; }
    .summary-card { min-width: 0; min-height: 96px; display: flex; align-items: center; gap: 8px; padding: 12px 10px; border: 1px solid #edf1f6; border-radius: 9px; background: #fff; box-shadow: var(--shadow); }
    .summary-icon { width: 35px; height: 35px; flex: 0 0 auto; display: grid; place-items: center; border-radius: 50%; color: #2775cb; background: #e8f1ff; }
    .summary-icon svg { width: 18px; height: 18px; }
    .summary-info { min-width: 0; flex: 1; }
    .summary-info h2 { margin: 1px 0 2px; color: #4a5669; font-size: 10px; font-weight: 550; line-height: 1.25; }
    .summary-value { color: #18243a; font-size: 21px; font-weight: 750; line-height: 1.1; white-space: nowrap; }
    .summary-link, .panel-link { display: inline-block; color: #3376ba; font-size: 9px; font-weight: 600; text-decoration: none; }
    .summary-link { margin-top: 5px; }
    .summary-link:hover, .panel-link:hover { text-decoration: underline; }

    .dashboard-grid { display: grid; grid-template-columns: minmax(0, 1.08fr) minmax(0, 1fr) minmax(0, 1.12fr); align-items: start; gap: 10px; }
    .column { min-width: 0; display: grid; align-content: start; gap: 10px; }
    .panel { min-width: 0; padding: 11px; border: 1px solid #edf1f6; border-radius: 9px; background: #fff; box-shadow: var(--shadow); }
    .panel-header { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 8px; }
    .panel-title { display: flex; align-items: center; gap: 6px; min-width: 0; margin: 0; color: #17243a; font-size: 10px; font-weight: 720; }
    .panel-title svg { width: 14px; height: 14px; flex: 0 0 auto; color: #337bc6; }

    .schedule-list { display: grid; }
    .schedule-item { min-height: 43px; display: grid; grid-template-columns: 53px 10px minmax(0, 1fr); align-items: start; gap: 7px; padding: 6px 0; border-bottom: 1px solid #f0f2f6; }
    .schedule-item:last-child { border-bottom: 0; }
    .schedule-time { padding-top: 1px; color: #3376ba; font-size: 9px; font-weight: 700; white-space: nowrap; }
    .timeline { position: relative; height: 100%; display: flex; justify-content: center; }
    .timeline::before { position: absolute; top: 7px; bottom: -7px; width: 1px; background: #dce5ef; content: ""; }
    .schedule-item:last-child .timeline::before { display: none; }
    .timeline-dot { z-index: 1; width: 7px; height: 7px; margin-top: 4px; border: 2px solid #4f91dc; border-radius: 50%; background: #fff; }
    .schedule-name { color: #263248; font-size: 9px; font-weight: 650; line-height: 1.3; }
    .schedule-meta { margin-top: 3px; color: #738096; font-size: 9px; line-height: 1.3; }
    .overview-content { min-height: 220px; display: flex; align-items: center; justify-content: center; gap: 16px; padding: 7px 0; }
    .donut { width: 116px; height: 116px; flex: 0 0 auto; display: grid; place-items: center; border-radius: 50%; }
    .donut-inner { width: 72px; height: 72px; display: grid; align-content: center; justify-items: center; border-radius: 50%; background: #fff; }
    .donut-inner strong { color: #1b2940; font-size: 23px; line-height: 1; }
    .donut-inner span { margin-top: 3px; color: #778499; font-size: 9px; }
    .legend { display: grid; gap: 13px; margin: 0; padding: 0; list-style: none; }
    .legend li { display: grid; grid-template-columns: 8px minmax(0, 1fr) auto; align-items: center; gap: 7px; color: #606d80; font-size: 9px; white-space: nowrap; }
    .legend strong { color: #36445a; font-size: 10px; font-weight: 650; }
    .legend-dot { width: 8px; height: 8px; border-radius: 50%; }
    .stable { background: #19986a; }
    .critical { background: #e34850; }
    .observation { background: #eda51c; }

    .alert-list, .medication-list { display: grid; }
    .alert-item { display: grid; grid-template-columns: 27px minmax(0, 1fr) auto; align-items: start; gap: 8px; padding: 9px 0; border-bottom: 1px solid #f0f2f6; }
    .alert-item:last-child, .medication-item:last-child { border-bottom: 0; }
    .alert-icon { width: 26px; height: 26px; display: grid; place-items: center; border-radius: 50%; color: #317ac3; background: #eaf3ff; }
    .alert-icon.urgent { color: #d94048; background: #ffeded; }
    .alert-icon.medication { color: #d99320; background: #fff5e3; }
    .alert-icon svg { width: 15px; height: 15px; }
    .alert-copy strong, .medication-copy strong { display: block; color: #364256; font-size: 9px; font-weight: 650; line-height: 1.35; }
    .alert-copy span, .medication-copy span { display: block; margin-top: 3px; color: #7b8798; font-size: 8px; line-height: 1.35; }
    .alert-time, .medication-time { color: #8290a1; font-size: 8px; white-space: nowrap; }
    .alert-time.urgent { color: #c35c62; }
    .medication-item { display: grid; grid-template-columns: 15px minmax(0, 1fr) auto; align-items: start; gap: 7px; padding: 8px 0; border-bottom: 1px solid #f0f2f6; }
    .medication-icon { width: 15px; height: 15px; color: #3376ba; }

    .table-wrap { width: 100%; overflow-x: auto; }
    table { width: 100%; border-collapse: collapse; text-align: left; }
    th { padding: 5px 4px 8px; color: #758197; font-size: 8px; font-weight: 550; white-space: nowrap; }
    td { padding: 7px 4px; border-top: 1px solid #f0f2f6; color: #364257; font-size: 8px; white-space: nowrap; }
    .patient-cell { display: inline-flex; align-items: center; gap: 6px; font-weight: 600; }
    .patient-initials { width: 20px; height: 20px; display: grid; place-items: center; border-radius: 50%; color: #286cb2; background: #e8f1fb; font-size: 7px; font-weight: 700; }
    .condition { display: inline-flex; align-items: center; gap: 5px; }
    .condition-dot { width: 7px; height: 7px; border-radius: 50%; }
    .condition-stable { background: #26976d; }
    .condition-critical { background: #e34850; }
    .condition-observation { background: #eda51c; }
    .care-pill { padding: 3px 5px; border-radius: 4px; color: #25815e; background: #e8f7ef; font-size: 7px; }
    .row-more { color: #778499; font-size: 13px; }

    .tasks-total { display: flex; align-items: center; gap: 12px; padding: 11px 5px 13px; }
    .tasks-check { width: 43px; height: 43px; display: grid; place-items: center; border-radius: 50%; color: #fff; background: #327dde; box-shadow: 0 3px 8px rgba(50,125,222,.2); }
    .tasks-check svg { width: 23px; height: 23px; }
    .tasks-total strong { display: block; color: #1b2940; font-size: 24px; line-height: 1; }
    .tasks-total span { display: block; margin-top: 4px; color: #778499; font-size: 9px; }
    .task-breakdown { display: grid; gap: 0; }
    .task-status { display: grid; grid-template-columns: 10px minmax(0, 1fr) auto; align-items: center; gap: 7px; min-height: 34px; border-top: 1px solid #f0f2f6; color: #606d80; font-size: 9px; }
    .task-status strong { color: #25815e; font-size: 10px; }
    .task-status.in-progress strong { color: #7754bd; }
    .task-status.pending strong { color: #d99320; }
    .task-dot { width: 7px; height: 7px; border: 1.5px solid #2e9a70; border-radius: 50%; }
    .task-status.in-progress .task-dot { border-color: #8056c7; }
    .task-status.pending .task-dot { border-color: #eda51c; }
    .message-item { display: grid; grid-template-columns: 30px minmax(0, 1fr) auto; align-items: center; gap: 7px; padding: 8px 0; }
    .message-avatar { width: 29px; height: 29px; display: grid; place-items: center; border-radius: 50%; color: #286cb2; background: #e5eff9; font-size: 8px; font-weight: 700; }
    .message-copy { min-width: 0; }
    .message-copy strong { display: block; color: #304056; font-size: 9px; }
    .message-copy span { display: block; margin-top: 3px; color: #7d899a; font-size: 8px; line-height: 1.4; }
    .message-time { color: #8290a1; font-size: 8px; white-space: nowrap; }
    .footer { padding: 9px 0 0; color: #8994a4; font-size: 8px; text-align: center; }
    .sidebar-backdrop { display: none; }

    .empty-state { padding: 16px 8px; text-align: center; color: #78859a; font-size: 9px; }

    @media (max-width: 1050px) {
      .summary-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
      .dashboard-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
      .dashboard-grid > .column:last-child { grid-column: 1 / -1; grid-template-columns: repeat(2, minmax(0, 1fr)); align-items: start; }
      .overview-content { min-height: 180px; }
    }
    @media (max-width: 760px) {
      .app-shell { display: block; }
      .sidebar { position: fixed; z-index: 30; left: 0; top: 0; bottom: 0; width: 245px; height: 100vh; transform: translateX(-105%); transition: transform .18s ease; }
      .sidebar.open { transform: translateX(0); }
      .sidebar-backdrop { position: fixed; z-index: 25; inset: 0; display: block; border: 0; background: rgba(9,18,38,.44); }
      .sidebar-backdrop[hidden] { display: none; }
      .main-content { padding: 11px 11px 8px; }
      .topbar { justify-content: flex-start; gap: 8px; }
      .menu-toggle { display: grid; flex: 0 0 auto; }
      .welcome-copy { flex: 1; min-width: 0; }
      .welcome-copy h1 { font-size: 15px; }
      .welcome-copy p { font-size: 10px; }
      .topbar-actions { gap: 4px; }
      .date-time { display: none; }
      .summary-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 7px; }
      .summary-card { min-height: 88px; gap: 7px; padding: 10px 8px; }
      .summary-icon { width: 35px; height: 35px; }
      .summary-value { font-size: 18px; }
      .summary-link { font-size: 9px; }
      .dashboard-grid { grid-template-columns: minmax(0, 1fr); gap: 9px; }
      .column { gap: 9px; }
      .dashboard-grid > .column:last-child { grid-column: auto; grid-template-columns: minmax(0, 1fr); }
      .overview-content { min-height: 160px; }
      .notification-panel { top: 52px; right: 10px; }
    }
    @media (max-width: 380px) {
      .summary-grid { grid-template-columns: minmax(0, 1fr); }
      .schedule-item { grid-template-columns: 52px 9px minmax(0, 1fr); }
      .overview-content { gap: 10px; }
      .donut { width: 104px; height: 104px; }
      .donut-inner { width: 65px; height: 65px; }
      .legend li { gap: 5px; font-size: 8px; }
    }
    @media (prefers-reduced-motion: reduce) { *, *::before, *::after { scroll-behavior: auto !important; transition-duration: .01ms !important; } }
  </style>
  <style>
    html, body { width: 100%; }
    body { min-width: 0; min-height: 100vh; min-height: 100dvh; }
    .app-shell { width: 100%; min-height: 100vh; min-height: 100dvh; }
    .sidebar { height: 100vh; height: 100dvh; }
    .donut { background: conic-gradient(#19986a 0 var(--stable-percent), #e34850 var(--stable-percent) var(--critical-percent), #eda51c var(--critical-percent) 100%); }
  </style>
  <link rel="stylesheet" href="dashboard-sidebar.css">
  <script src="messages-nav.js" defer></script>
</head>
<body data-user-role="staff" style="--stable-percent: <?php echo $overviewTotal ? ($overviewCounts['Stable'] / $overviewTotal * 100) : 0 ?>%; --critical-percent: <?php echo $overviewTotal ? (($overviewCounts['Stable'] + $overviewCounts['Critical']) / $overviewTotal * 100) : 0 ?>%;">
  <div class="app-shell">
    <aside class="sidebar" id="sidebar" aria-label="Staff navigation">
      <a class="brand" href="staff dashboard.php" aria-label="HMS Hospital staff dashboard">
        <span class="brand-mark" aria-hidden="true"><svg viewBox="0 0 36 36" fill="none"><path d="M18 2 31 6v11c0 8.5-5.3 13.7-13 17C10.3 30.7 5 25.5 5 17V6L18 2Z" fill="currentColor"/><path d="M16 8h4v7h7v4h-7v7h-4v-7H9v-4h7V8Z" fill="#0752ab"/></svg></span>
        <span><span class="brand-name">HMS</span><span class="brand-caption">Hospital Management System</span></span>
      </a>
      <div class="profile" id="profile">
        <div class="avatar" aria-hidden="true"><?= htmlspecialchars($staffInitials) ?></div>
        <div class="profile-copy"><h2><?= htmlspecialchars($staffName) ?></h2><p>Staff Member</p><span class="online">Online</span></div>
      </div>
      <nav aria-label="Staff modules">
        <ul class="nav-list">
          <li><a class="nav-link active" href="staff dashboard.php" aria-current="page"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7h-6v7H4a1 1 0 0 1-1-1V10Z" fill="currentColor"/></svg><span class="nav-label">Dashboard</span></a></li>
          <li><a class="nav-link" href="staff-tasks.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="4" y="3" width="16" height="18" rx="2" stroke="currentColor" stroke-width="2"/><path d="m8 9 2 2 4-4m-6 9h8" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="nav-label">My Tasks</span></a></li>
          <li><a class="nav-link" href="staff-appointments.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18m-12 5h2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Appointments</span></a></li>
          <li><a class="nav-link" href="staff-patients.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><circle cx="17" cy="9" r="2.5" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-5a5 5 0 0 1 5 5h-3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Patients</span></a></li>
          <li><a class="nav-link" href="staff-medical-records.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 3h10l4 4v14H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z" stroke="currentColor" stroke-width="2"/><path d="M14 3v5h5M8 13h8m-8 4h8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Medical Records</span></a></li>
          <li><a class="nav-link" href="staff-messages.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 5h16v12H9l-5 4V5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 10h8m-8 4h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Messages</span><?php if ($unreadMessages > 0): ?><span class="nav-count"><?= number_format($unreadMessages) ?></span><?php endif; ?></a></li>
          <li><a class="nav-link" href="staff-reports.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 20V11m8 9V4m8 16v-6" stroke="currentColor" stroke-width="3" stroke-linecap="round"/><path d="M2 21h20" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Reports</span></a></li>
          <li><a class="nav-link" href="staff-schedule.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Schedule</span></a></li>
        </ul>
      </nav>
      <div class="sidebar-bottom">
        <a class="nav-link" href="logout.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5m5-4 4-4-4-4m4 4H9" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="nav-label">Logout</span></a>
      </div>
    </aside>
    <button class="sidebar-backdrop" id="sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>

    <main class="main-content" id="dashboard">
      <header class="topbar">
        <button class="topbar-button menu-toggle" id="menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false" aria-controls="sidebar"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        <div class="welcome-copy"><h1>STAFF DASHBOARD</h1><p>Welcome back, <?= htmlspecialchars($staffName) ?> <span class="wave" aria-hidden="true">👋</span></p></div>
        <div class="topbar-actions">
          <button class="topbar-button" id="notifications-toggle" type="button" aria-label="Notifications, <?= number_format($unreadMessages + $medicationsDue) ?> unread" aria-expanded="false" aria-controls="notification-panel"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9Zm-8 12h4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg><?php if ($unreadMessages + $medicationsDue > 0): ?><span class="notification-count" aria-hidden="true"><?= number_format($unreadMessages + $medicationsDue) ?></span><?php endif; ?></button>
          <button class="topbar-button" type="button" aria-label="Today's date"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M7 3v4m10-4v4M3 10h18m-12 4h2m4 0h2m-8 3h2" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg></button>
          <time class="date-time" datetime="<?= date('c') ?>"><?= date('d M Y | h:i A') ?></time>
        </div>
      </header>

      <section class="summary-grid" aria-label="Today's summary">
        <article class="summary-card"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><circle cx="17" cy="9" r="2.5" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-5a5 5 0 0 1 5 5h-3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-info"><h2>Assigned Patients</h2><div class="summary-value"><?= number_format($assignedPatients) ?></div><a class="summary-link" href="staff-patients.php">View all</a></div></article>
        <article class="summary-card"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 5h11M9 12h11M9 19h11" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><circle cx="4" cy="5" r="1.5" fill="currentColor"/><circle cx="4" cy="12" r="1.5" fill="currentColor"/><circle cx="4" cy="19" r="1.5" fill="currentColor"/></svg></span><div class="summary-info"><h2>Today's Tasks</h2><div class="summary-value"><?= number_format($todaysTasks) ?></div><a class="summary-link" href="staff-tasks.php">View all</a></div></article>
        <article class="summary-card"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18m-12 5h2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-info"><h2>Upcoming Appointments</h2><div class="summary-value"><?= number_format($medicationsDue) ?></div><a class="summary-link" href="staff-appointments.php">View all</a></div></article>
        <article class="summary-card"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 5h16v12H9l-5 4V5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 10h8m-8 4h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-info"><h2>Messages</h2><div class="summary-value"><?= number_format($unreadMessages) ?></div><a class="summary-link" href="staff-messages.php">View all</a></div></article>
      </section>

      <div class="dashboard-grid">
        <div class="column">
          <section class="panel" id="schedule" aria-labelledby="schedule-title">
            <div class="panel-header"><h2 class="panel-title" id="schedule-title"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18m-12 5h2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>TODAY'S SCHEDULE</h2></div>
            <div class="schedule-list">
              <?php if (!$scheduleRows): ?>
                <div class="empty-state">No appointments scheduled for today.</div>
              <?php else: foreach ($scheduleRows as $appt): $time = date('h:i A', strtotime($appt['scheduled_at'])); $room = $appt['room_number'] ? 'Room ' . $appt['room_number'] : '—'; ?>
                <div class="schedule-item"><time class="schedule-time"><?= htmlspecialchars($time) ?></time><span class="timeline"><span class="timeline-dot"></span></span><div><div class="schedule-name"><?= htmlspecialchars($appt['patient_name']) ?></div><div class="schedule-meta"><?= htmlspecialchars($room) ?> - <?= htmlspecialchars($appt['reason'] ?? 'General') ?></div></div></div>
              <?php endforeach; endif; ?>
            </div>
            <div class="panel-header" style="margin:8px 0 0"><a class="panel-link" href="staff-appointments.php">View full schedule</a></div>
          </section>
          <section class="panel" id="patients" aria-labelledby="patients-title">
            <div class="panel-header"><h2 class="panel-title" id="patients-title"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><circle cx="17" cy="9" r="2.5" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-5a5 5 0 0 1 5 5h-3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>MY PATIENTS</h2></div>
            <div class="table-wrap"><table>
              <thead><tr><th scope="col">Patient Name</th><th scope="col">Room</th><th scope="col">Condition</th><th scope="col">Status</th><th scope="col">Admitted</th><th scope="col"></th></tr></thead>
              <tbody>
                <?php if (!$myPatients): ?>
                  <tr><td colspan="6" class="empty-state">No patients currently assigned.</td></tr>
                <?php else: foreach ($myPatients as $patient):
                  $initials = '';
                  $parts = explode(' ', $patient['full_name']);
                  if (count($parts) >= 2) $initials = strtoupper($parts[0][0] . $parts[1][0]);
                  else $initials = strtoupper(substr($patient['full_name'], 0, 2));
                  $condClass = $patient['care_status'] === 'Stable' ? 'condition-stable' : ($patient['care_status'] === 'Critical' ? 'condition-critical' : 'condition-observation');
                ?>
                  <tr><td><span class="patient-cell"><span class="patient-initials"><?= htmlspecialchars($initials) ?></span><?= htmlspecialchars($patient['full_name']) ?></span></td><td><?= htmlspecialchars($patient['room_number'] ?? '—') ?></td><td><span class="condition"><span class="condition-dot <?= htmlspecialchars($condClass) ?>"></span><?= htmlspecialchars($patient['care_status']) ?></span></td><td><span class="care-pill">In Care</span></td><td><?= $patient['admitted_at'] ? date('d M H:i', strtotime($patient['admitted_at'])) : '—' ?></td><td><span class="row-more" aria-hidden="true">⋮</span></td></tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table></div>
            <div class="panel-header" style="margin:8px 0 0"><a class="panel-link" href="staff-patients.php">View all patients</a></div>
          </section>
        </div>

        <div class="column">
          <section class="panel" id="patient-overview" aria-labelledby="overview-title">
            <div class="panel-header"><h2 class="panel-title" id="overview-title">PATIENT OVERVIEW</h2></div>
            <div class="overview-content">
              <div class="donut" role="img" aria-label="<?= $overviewTotal ?> patients: <?= $overviewCounts['Stable'] ?> stable, <?= $overviewCounts['Critical'] ?> critical, <?= $overviewCounts['Under Observation'] ?> under observation"><div class="donut-inner"><strong><?= number_format($overviewTotal) ?></strong><span>Total</span></div></div>
              <ul class="legend"><li><span class="legend-dot stable"></span><span>Stable</span><strong><?= number_format($overviewCounts['Stable']) ?></strong></li><li><span class="legend-dot critical"></span><span>Critical</span><strong><?= number_format($overviewCounts['Critical']) ?></strong></li><li><span class="legend-dot observation"></span><span>Under Observation</span><strong><?= number_format($overviewCounts['Under Observation']) ?></strong></li></ul>
            </div>
          </section>
          <section class="panel" id="tasks" aria-labelledby="tasks-title">
            <div class="panel-header"><h2 class="panel-title" id="tasks-title"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="9" stroke="currentColor" stroke-width="2"/><path d="m7 12 3 3 7-7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>TASKS OVERVIEW</h2></div>
            <div class="tasks-total"><span class="tasks-check" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="m5 12 5 5L20 7" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div><strong><?= number_format($tasksTotal) ?></strong><span>Total Tasks</span></div></div>
            <div class="task-breakdown">
              <div class="task-status"><span class="task-dot"></span><span>Completed</span><strong><?= number_format($tasksCounts['done']) ?></strong></div>
              <div class="task-status in-progress"><span class="task-dot"></span><span>In Progress</span><strong><?= number_format($tasksCounts['in_progress']) ?></strong></div>
              <div class="task-status pending"><span class="task-dot"></span><span>Pending</span><strong><?= number_format($tasksCounts['todo']) ?></strong></div>
            </div>
            <div class="panel-header" style="margin:8px 0 0"><a class="panel-link" href="staff-tasks.php">View all tasks</a></div>
          </section>
        </div>

        <div class="column">
          <section class="panel" id="alerts" aria-labelledby="alerts-title">
            <div class="panel-header"><h2 class="panel-title" id="alerts-title"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3 22 20H2L12 3Z" stroke="#d84b55" stroke-width="2" stroke-linejoin="round"/><path d="M12 9v5m0 3h.01" stroke="#d84b55" stroke-width="2" stroke-linecap="round"/></svg>RECENT ALERTS</h2></div>
            <div class="alert-list">
              <?php if (!$alertsRows): ?>
                <div class="empty-state">No recent alerts.</div>
              <?php else: foreach ($alertsRows as $alert):
                $urgent = stripos($alert['title'], 'critical') !== false || stripos($alert['message'], 'high') !== false || stripos($alert['message'], 'elevated') !== false;
                $medAlert = stripos($alert['title'], 'medication') !== false || stripos($alert['notification_type'], 'med') !== false;
                $iconClass = $urgent ? 'urgent' : ($medAlert ? 'medication' : '');
                $room = $alert['room_id'] ? 'Room ' . $alert['room_id'] . ' - ' : '';
              ?>
                <article class="alert-item"><span class="alert-icon <?= htmlspecialchars($iconClass) ?>"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3 22 20H2L12 3Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M12 9v5m0 3h.01" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="alert-copy"><strong><?= htmlspecialchars($room . $alert['patient_name'] ?? 'System') ?></strong><span><?= htmlspecialchars($alert['message']) ?></span></div><time class="alert-time <?= $urgent ? 'urgent' : '' ?>"><?= date('g:i A', strtotime($alert['created_at'])) ?></time></article>
              <?php endforeach; endif; ?>
            </div>
          </section>
          <section class="panel" id="appointments" aria-labelledby="appointments-title">
            <div class="panel-header"><h2 class="panel-title" id="appointments-title"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18m-12 5h2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>UPCOMING APPOINTMENTS</h2></div>
            <div class="medication-list">
              <?php if (!$medsRows): ?>
                <div class="empty-state">No upcoming appointments.</div>
              <?php else: foreach ($medsRows as $med): $room = $med['room_id'] ? 'Room ' . $med['room_id'] . ' - ' : ''; ?>
                <div class="medication-item"><svg class="medication-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg><div class="medication-copy"><strong><?= htmlspecialchars($med['reason'] ?: 'General consultation') ?></strong><span><?= htmlspecialchars($room . $med['patient_name']) ?></span></div><time class="medication-time"><?= date('g:i A', strtotime($med['scheduled_at'])) ?></time></div>
              <?php endforeach; endif; ?>
            </div>
            <div class="panel-header" style="margin:8px 0 0"><a class="panel-link" href="staff-appointments.php">View all appointments</a></div>
          </section>
          <section class="panel" id="messages" aria-labelledby="messages-title">
            <div class="panel-header"><h2 class="panel-title" id="messages-title"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 5h16v12H9l-5 4V5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 10h8m-8 4h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>MESSAGES</h2></div>
            <?php if (!$messagesRows): ?>
              <div class="empty-state">No messages.</div>
            <?php else: foreach ($messagesRows as $msg):
              $parts = explode(' ', $msg['sender_name']);
              $avatar = count($parts) >= 2 ? strtoupper($parts[0][0] . $parts[1][0]) : strtoupper(substr($msg['sender_name'], 0, 2));
            ?>
              <div class="message-item"><span class="message-avatar" aria-hidden="true"><?= htmlspecialchars($avatar) ?></span><div class="message-copy"><strong><?= htmlspecialchars($msg['sender_name']) ?></strong><span><?= htmlspecialchars($msg['body']) ?></span></div><time class="message-time"><?= date('g:i A', strtotime($msg['created_at'])) ?></time></div>
            <?php endforeach; endif; ?>
            <div class="panel-header" style="margin:4px 0 0"><a class="panel-link" href="staff-messages.php">View all messages</a></div>
          </section>
        </div>
      </div>
      <footer class="footer">© 2026 Hospital Management System. All rights reserved.</footer>
    </main>
  </div>

  <section class="notification-panel" id="notification-panel" aria-label="Notifications" hidden>
    <h2>Notifications</h2>
    <?php if ($alertsRows): foreach ($alertsRows as $alert): ?>
      <p><?= htmlspecialchars($alert['message']) ?></p>
    <?php endforeach; else: ?>
      <p>No new notifications.</p>
    <?php endif; ?>
  </section>
  <script>
    const sidebar = document.querySelector("#sidebar");
    const menuToggle = document.querySelector("#menu-toggle");
    const backdrop = document.querySelector("#sidebar-backdrop");
    const notificationsToggle = document.querySelector("#notifications-toggle");
    const notificationPanel = document.querySelector("#notification-panel");

    function setSidebarOpen(open) {
      sidebar.classList.toggle("open", open);
      backdrop.hidden = !open;
      menuToggle.setAttribute("aria-expanded", String(open));
      menuToggle.setAttribute("aria-label", open ? "Close navigation" : "Open navigation");
    }

    menuToggle.addEventListener("click", () => setSidebarOpen(!sidebar.classList.contains("open")));
    backdrop.addEventListener("click", () => setSidebarOpen(false));
    sidebar.querySelectorAll("a[href^='#']").forEach((link) => {
      link.addEventListener("click", () => {
        sidebar.querySelectorAll(".nav-link").forEach((item) => {
          item.classList.remove("active");
          item.removeAttribute("aria-current");
        });
        link.classList.add("active");
        link.setAttribute("aria-current", "page");
        setSidebarOpen(false);
      });
    });
    notificationsToggle.addEventListener("click", () => {
      const open = notificationPanel.hidden;
      notificationPanel.hidden = !open;
      notificationsToggle.setAttribute("aria-expanded", String(open));
    });
    document.addEventListener("keydown", (event) => {
      if (event.key === "Escape") {
        notificationPanel.hidden = true;
        notificationsToggle.setAttribute("aria-expanded", "false");
        setSidebarOpen(false);
      }
    });
  </script>
</body>
</html>
