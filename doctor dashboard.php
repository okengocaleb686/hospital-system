<?php
session_start();
require_once __DIR__ . '/db.php';

// Check if user is logged in and is a doctor
if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'doctor') {
    header('Location: index.html');
    exit;
}

$doctorName = $_SESSION['user_name'] ?? 'Doctor';
$doctorInitials = '';
$nameParts = explode(' ', $doctorName);
if (count($nameParts) >= 2) {
    $doctorInitials = strtoupper($nameParts[0][0] . $nameParts[1][0]);
} else {
    $doctorInitials = strtoupper(substr($doctorName, 0, 2));
}

$doctorUserId = (int)$_SESSION['user_id'];
$doctorAppointmentColumns = [];
foreach ($pdo->query('SHOW COLUMNS FROM appointments')->fetchAll() as $column) {
  $doctorAppointmentColumns[$column['Field']] = true;
}
$doctorPatientColumns = [];
foreach ($pdo->query('SHOW COLUMNS FROM patients')->fetchAll() as $column) {
  $doctorPatientColumns[$column['Field']] = true;
}
$doctorAppointmentDate = isset($doctorAppointmentColumns['scheduled_at']) ? 'DATE(a.scheduled_at)' : 'a.appointment_date';
$doctorAppointmentTime = isset($doctorAppointmentColumns['scheduled_at']) ? 'TIME(a.scheduled_at)' : 'a.appointment_time';
$doctorStaffStmt = $pdo->prepare('SELECT id FROM staff WHERE user_id = ?');
$doctorStaffStmt->execute([$doctorUserId]);
$doctorStaffId = (int)$doctorStaffStmt->fetchColumn();
if (isset($doctorAppointmentColumns['doctor_id'])) {
  $doctorAppointmentWhere = $doctorStaffId > 0 ? 'a.doctor_id = ?' : '1 = 0';
  $doctorAppointmentParams = $doctorStaffId > 0 ? [$doctorStaffId] : [];
} else {
  $doctorAppointmentWhere = 'a.doctor_name = ?';
  $doctorAppointmentParams = [$doctorName];
}
$doctorPatientJoin = isset($doctorAppointmentColumns['patient_id']) ? ' LEFT JOIN patients p ON p.id = a.patient_id' : '';
$doctorPatientName = isset($doctorAppointmentColumns['patient_id']) && isset($doctorPatientColumns['full_name'])
  ? "COALESCE(NULLIF(p.full_name, ''), a.patient_name)"
  : 'a.patient_name';
$doctorPatientCountExpression = isset($doctorAppointmentColumns['patient_id'])
  ? 'COUNT(DISTINCT a.patient_id)'
  : 'COUNT(DISTINCT a.patient_name)';

$doctorTodayCountStmt = $pdo->prepare(
  'SELECT COUNT(*) FROM appointments a WHERE ' . $doctorAppointmentWhere . ' AND ' . $doctorAppointmentDate . ' = CURDATE()'
);
$doctorTodayCountStmt->execute($doctorAppointmentParams);
$doctorTodayAppointments = (int)$doctorTodayCountStmt->fetchColumn();
$doctorPatientsSeenStmt = $pdo->prepare(
  "SELECT " . $doctorPatientCountExpression . " FROM appointments a WHERE " . $doctorAppointmentWhere .
  " AND " . $doctorAppointmentDate . " = CURDATE() AND LOWER(a.status) = 'completed'"
);
$doctorPatientsSeenStmt->execute($doctorAppointmentParams);
$doctorPatientsSeen = (int)$doctorPatientsSeenStmt->fetchColumn();
$doctorUniquePatientStmt = $pdo->prepare(
  'SELECT ' . $doctorPatientCountExpression . ' FROM appointments a WHERE ' . $doctorAppointmentWhere
);
$doctorUniquePatientStmt->execute($doctorAppointmentParams);
$doctorUniquePatients = (int)$doctorUniquePatientStmt->fetchColumn();
$doctorPendingLabStmt = $pdo->prepare(
  "SELECT COUNT(*) FROM laboratory_tests WHERE doctor_name = ? AND status IN ('Pending', 'In Progress')"
);
$doctorPendingLabStmt->execute([$doctorName]);
$doctorPendingLabs = (int)$doctorPendingLabStmt->fetchColumn();
$doctorUnreadStmt = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE recipient_id = ? AND read_at IS NULL');
$doctorUnreadStmt->execute([$doctorUserId]);
$doctorUnreadMessages = (int)$doctorUnreadStmt->fetchColumn();

$doctorDepartmentJoin = '';
$doctorDepartmentExpression = "'Unassigned'";
if (isset($doctorAppointmentColumns['department_id'])) {
  $doctorDepartmentJoin = ' LEFT JOIN departments d ON d.id = a.department_id';
  $doctorDepartmentExpression = "COALESCE(d.name, 'Unassigned')";
} elseif (isset($doctorAppointmentColumns['department'])) {
  $doctorDepartmentExpression = "COALESCE(NULLIF(a.department, ''), 'Unassigned')";
}
$doctorAppointmentPatientJoin = '';
if (isset($doctorAppointmentColumns['patient_id'])) {
  $doctorAppointmentPatientJoin = ' LEFT JOIN patients p ON p.id = a.patient_id';
} elseif (isset($doctorAppointmentColumns['patient_name'])) {
  $doctorAppointmentPatientJoin = ' LEFT JOIN patients p ON p.full_name = a.patient_name';
}
if (isset($doctorAppointmentColumns['patient_name']) && isset($doctorPatientColumns['full_name'])) {
  $doctorPatientNameExpression = "COALESCE(NULLIF(p.full_name, ''), a.patient_name)";
} elseif (isset($doctorPatientColumns['full_name'])) {
  $doctorPatientNameExpression = "COALESCE(p.full_name, CONCAT('Patient #', a.patient_id))";
} else {
  $doctorPatientNameExpression = $doctorAppointmentColumns['patient_name'] ?? false ? 'a.patient_name' : "CONCAT('Patient #', a.patient_id)";
}
$doctorPatientGroupExpression = isset($doctorAppointmentColumns['patient_id'])
  ? 'a.patient_id'
  : (isset($doctorAppointmentColumns['patient_name']) ? 'a.patient_name' : 'p.id');
$doctorPatientConditionExpression = isset($doctorPatientColumns['medical_condition'])
  ? "COALESCE(p.medical_condition, '—')"
  : "'—'";
$doctorPatientStatusExpression = isset($doctorPatientColumns['status'])
  ? "COALESCE(p.status, 'Unspecified')"
  : "'Unspecified'";
$doctorPatientAgeExpression = isset($doctorPatientColumns['date_of_birth'])
  ? 'TIMESTAMPDIFF(YEAR, p.date_of_birth, CURDATE())'
  : 'NULL';
$doctorAppointmentsFrom = ' FROM appointments a' . $doctorAppointmentPatientJoin . $doctorDepartmentJoin;
$doctorScheduleStmt = $pdo->prepare(
  'SELECT a.id, ' . $doctorAppointmentTime . ' AS appointment_time, ' .
  $doctorPatientNameExpression . ' AS patient_name, ' . $doctorDepartmentExpression . ' AS department_name, ' .
  "COALESCE(a.status, 'Scheduled') AS appointment_status" . $doctorAppointmentsFrom .
  ' WHERE ' . $doctorAppointmentWhere . ' AND ' . $doctorAppointmentDate . ' = CURDATE()' .
  ' ORDER BY ' . $doctorAppointmentTime . ', a.id LIMIT 6'
);
$doctorScheduleStmt->execute($doctorAppointmentParams);
$doctorScheduleRows = $doctorScheduleStmt->fetchAll();

$doctorRecentPatientsStmt = $pdo->prepare(
  'SELECT ' . $doctorPatientNameExpression . ' AS patient_name, ' .
  'MAX(' . $doctorPatientAgeExpression . ') AS age, ' .
  'MAX(' . $doctorPatientConditionExpression . ') AS medical_condition, ' .
  'MAX(' . $doctorPatientStatusExpression . ') AS patient_status, ' .
  'MAX(' . $doctorAppointmentDate . ') AS last_visit' . $doctorAppointmentsFrom .
  ' WHERE ' . $doctorAppointmentWhere . ' GROUP BY ' . $doctorPatientGroupExpression .
  ' ORDER BY last_visit DESC, patient_name LIMIT 5'
);
$doctorRecentPatientsStmt->execute($doctorAppointmentParams);
$doctorRecentPatients = $doctorRecentPatientsStmt->fetchAll();

$doctorAppointmentStatusStmt = $pdo->prepare(
  'SELECT LOWER(a.status) AS status, COUNT(*) AS total' . $doctorAppointmentsFrom .
  ' WHERE ' . $doctorAppointmentWhere . ' AND ' . $doctorAppointmentDate . ' = CURDATE() GROUP BY LOWER(a.status)'
);
$doctorAppointmentStatusStmt->execute($doctorAppointmentParams);
$doctorAppointmentStatusCounts = ['completed' => 0, 'upcoming' => 0, 'cancelled' => 0];
foreach ($doctorAppointmentStatusStmt->fetchAll() as $statusRow) {
  if ($statusRow['status'] === 'completed') {
    $doctorAppointmentStatusCounts['completed'] += (int)$statusRow['total'];
  } elseif (in_array($statusRow['status'], ['cancelled', 'canceled', 'no_show'], true)) {
    $doctorAppointmentStatusCounts['cancelled'] += (int)$statusRow['total'];
  } else {
    $doctorAppointmentStatusCounts['upcoming'] += (int)$statusRow['total'];
  }
}
$doctorAppointmentStatusTotal = array_sum($doctorAppointmentStatusCounts);
$doctorAppointmentStatusStops = [];
$doctorStatusColors = ['completed' => '#15986b', 'upcoming' => '#2676d2', 'cancelled' => '#d64fb0'];
$doctorStatusStart = 0.0;
if ($doctorAppointmentStatusTotal > 0) {
  foreach ($doctorAppointmentStatusCounts as $statusKey => $statusCount) {
    if ($statusCount === 0) continue;
    $statusEnd = $doctorStatusStart + $statusCount / $doctorAppointmentStatusTotal * 100;
    $doctorAppointmentStatusStops[] = $doctorStatusColors[$statusKey] . ' ' . number_format($doctorStatusStart, 2, '.', '') . '% ' . number_format($statusEnd, 2, '.', '') . '%';
    $doctorStatusStart = $statusEnd;
  }
}
$doctorAppointmentStatusBackground = $doctorAppointmentStatusStops
  ? 'conic-gradient(' . implode(', ', $doctorAppointmentStatusStops) . ')'
  : 'conic-gradient(#e5e9f0 0 100%)';

$doctorPendingLabStmt = $pdo->prepare(
  "SELECT patient_name, test_type, status, test_date FROM laboratory_tests " .
  "WHERE doctor_name = ? AND status IN ('Pending', 'In Progress') ORDER BY test_date DESC, id DESC LIMIT 5"
);
$doctorPendingLabStmt->execute([$doctorName]);
$doctorPendingLabRows = $doctorPendingLabStmt->fetchAll();
$doctorRecentLabStmt = $pdo->prepare(
  'SELECT patient_name, test_type, status, test_date FROM laboratory_tests WHERE doctor_name = ? ORDER BY test_date DESC, id DESC LIMIT 4'
);
$doctorRecentLabStmt->execute([$doctorName]);
$doctorRecentLabRows = $doctorRecentLabStmt->fetchAll();
$doctorPrescriptionStmt = $pdo->prepare(
  'SELECT pr.prescribed_at,
   COALESCE(NULLIF(p.full_name, \'\'), CONCAT(\'Patient #\', pr.patient_id)) AS patient_name,
   COALESCE(NULLIF(pr.medication, \'\'), NULLIF(pr.notes, \'\'), \'Medication not specified\') AS medication,
   pr.dosage
   FROM prescriptions pr
   LEFT JOIN patients p ON p.id = pr.patient_id
   WHERE pr.prescriber_id = ? ORDER BY pr.prescribed_at DESC, pr.id DESC LIMIT 4'
);
$doctorPrescriptionStmt->execute([$doctorStaffId]);
$doctorPrescriptionRows = $doctorPrescriptionStmt->fetchAll();

$doctorWeeklyVisits = array_fill(0, 7, 0);
$doctorWeeklyStmt = $pdo->prepare(
  'SELECT WEEKDAY(' . $doctorAppointmentDate . ') AS weekday, ' . $doctorPatientCountExpression . ' AS total' .
  $doctorAppointmentsFrom . ' WHERE ' . $doctorAppointmentWhere .
  (isset($doctorAppointmentColumns['status']) ? " AND LOWER(a.status) = 'completed'" : '') .
  ' AND ' . $doctorAppointmentDate . ' BETWEEN DATE_SUB(CURDATE(), INTERVAL WEEKDAY(CURDATE()) DAY) AND CURDATE()' .
  ' GROUP BY WEEKDAY(' . $doctorAppointmentDate . ')'
);
$doctorWeeklyStmt->execute($doctorAppointmentParams);
foreach ($doctorWeeklyStmt->fetchAll() as $weeklyRow) {
  $doctorWeeklyVisits[(int)$weeklyRow['weekday']] = (int)$weeklyRow['total'];
}
$doctorVisitMaximum = max(1, max($doctorWeeklyVisits));
$doctorVisitPoints = [];
$doctorVisitLine = '';
$doctorWeekdays = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
foreach ($doctorWeeklyVisits as $weekdayIndex => $visitCount) {
  $pointX = 40 + $weekdayIndex * 56;
  $pointY = 96 - ($visitCount / $doctorVisitMaximum * 62);
  $doctorVisitLine .= ($weekdayIndex === 0 ? 'M' : ' L') . $pointX . ' ' . number_format($pointY, 1, '.', '');
  $doctorVisitPoints[] = ['x' => $pointX, 'y' => $pointY, 'count' => $visitCount, 'day' => $doctorWeekdays[$weekdayIndex]];
}
$doctorVisitArea = $doctorVisitLine . ' L376 96 L40 96 Z';
$doctorVisitsThisWeek = array_sum($doctorWeeklyVisits);
$doctorNewPatientsStmt = $pdo->prepare(
  'SELECT COUNT(*) FROM (
     SELECT ' . $doctorPatientGroupExpression . ' AS patient_key, MIN(' . $doctorAppointmentDate . ') AS first_visit' .
  $doctorAppointmentsFrom . ' WHERE ' . $doctorAppointmentWhere .
  (isset($doctorAppointmentColumns['status']) ? " AND LOWER(a.status) = 'completed'" : '') .
  ' GROUP BY ' . $doctorPatientGroupExpression .
  ' HAVING first_visit BETWEEN DATE_SUB(CURDATE(), INTERVAL WEEKDAY(CURDATE()) DAY) AND CURDATE()
   ) AS first_visits'
);
$doctorNewPatientsStmt->execute($doctorAppointmentParams);
$doctorNewPatientsThisWeek = (int)$doctorNewPatientsStmt->fetchColumn();
$doctorMessagesStmt = $pdo->prepare(
  'SELECT m.sender_id, m.recipient_id, m.body, m.created_at, ' .
  'CASE WHEN m.sender_id = ? THEN r.full_name ELSE s.full_name END AS contact_name ' .
  'FROM messages m JOIN users s ON s.id = m.sender_id JOIN users r ON r.id = m.recipient_id ' .
  'WHERE m.sender_id = ? OR m.recipient_id = ? ORDER BY m.id DESC LIMIT 3'
);
$doctorMessagesStmt->execute([$doctorUserId, $doctorUserId, $doctorUserId]);
$doctorRecentMessages = $doctorMessagesStmt->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#07583f">
  <title>Doctor Dashboard | HMS Hospital</title>
  <style>
    :root {
      color-scheme: light; font-family: Inter, "Segoe UI", Arial, sans-serif;
      color: #17243a; background: #f5f7fb; font-synthesis: none;
      text-rendering: optimizeLegibility; -webkit-font-smoothing: antialiased;
      --green: #059669; --muted: #6b7280; --line: #e5e7eb;
      --shadow: 0 3px 12px rgba(5, 150, 105, .08);
    }
    * { box-sizing: border-box; }
    body { min-width: 320px; min-height: 100vh; margin: 0; }
    a { color: inherit; }
    button { font: inherit; }
    .app-shell { min-height: 100vh; display: grid; grid-template-columns: 170px minmax(0, 1fr); }
    .sidebar { position: sticky; top: 0; height: 100vh; display: flex; flex-direction: column; padding: 17px 10px; color: #fff; background: linear-gradient(180deg,#08785c,#07543f) }
    .brand { display: flex; align-items: center; gap: 7px; padding: 0 4px; color: #fff; text-decoration: none; }
    .brand-mark { width: 37px; height: 40px; display: grid; place-items: center; }
    .brand-mark svg { width: 36px; height: 36px; }
    .brand-name { display: block; font-size: 23px; font-weight: 730; line-height: 1; }
    .brand-caption { display: block; margin-top: 3px; font-size: 8px; white-space: nowrap; }

    .profile { display: flex; align-items: center; gap: 9px; margin: 20px 2px; padding: 0 4px; }
    .avatar { width: 40px; height: 40px; display: grid; place-items: center; border-radius: 50%; color: #fff; background: #e58a42; font-size: 12px; font-weight: 700; }
    .profile h2 { margin: 0 0 3px; font-size: 12px; }
    .profile p { margin: 0; color: #aab8d5; font-size: 10px; }
    .online { display: inline-flex; align-items: center; gap: 5px; margin-top: 5px; color: #d3e2f5; font-size: 9px; }
    .online::before { width: 6px; height: 6px; border-radius: 50%; background: #56d47a; content: ""; }

    .nav-list { display: grid; gap: 3px; margin: 0; padding: 0; list-style: none; }
    .nav-link { min-height: 35px; display: flex; align-items: center; gap: 9px; padding: 0 9px; border-radius: 7px; color: #e0e6f4; font-size: 10px; text-decoration: none; }
    .nav-link svg { width: 17px; height: 17px; flex: 0 0 auto; }
    .nav-link:hover { color: #fff; background: rgba(255,255,255,.09); }
    .nav-link.active { color: #fff; background: #28a47c; box-shadow: 0 5px 14px rgba(0,0,0,.12); }
    .sidebar-bottom { margin-top: auto; padding-top: 10px; }
    .sidebar-divider { height: 1px; margin: 0 6px 8px; background: rgba(255,255,255,.17); }

    .main-content { min-width: 0; padding: 14px 14px 9px; }
    .topbar { min-height: 55px; display: flex; align-items: center; justify-content: space-between; gap: 12px; margin: 0 2px 11px; }
    .welcome-copy h1 { margin: 0; color: #059669; font-size: 18px; font-weight: 750; line-height: 1.25; }
    .welcome-copy p { margin: 4px 0 0; color: #67758b; font-size: 11px; }
    .wave { color: #e9aa31; }
    .topbar-actions { display: flex; align-items: center; gap: 9px; }
    .topbar-button { position: relative; width: 29px; height: 31px; display: grid; place-items: center; padding: 0; border: 0; border-radius: 6px; color: #34445c; background: transparent; cursor: pointer; }
    .topbar-button:hover { color: #059669; background: #ecfdf5; }
    .topbar-button svg { width: 18px; height: 18px; }
    .notification-count { position: absolute; top: -1px; right: -2px; width: 14px; height: 14px; display: grid; place-items: center; border: 1px solid #fff; border-radius: 50%; color: #fff; background: #e83f50; font-size: 8px; font-weight: 700; }
    .date-time { color: #49566b; font-size: 9px; white-space: nowrap; }
    .menu-toggle { display: none; }
    .notification-panel { position: absolute; z-index: 30; top: 58px; right: 18px; width: min(300px, calc(100vw - 32px)); padding: 13px; border: 1px solid var(--line); border-radius: 10px; background: #fff; box-shadow: 0 12px 30px rgba(25,45,70,.16); }
    .notification-panel[hidden] { display: none; }
    .notification-panel h2 { margin: 0 0 8px; font-size: 13px; }
    .notification-panel p { margin: 0; padding: 8px 0; border-top: 1px solid var(--line); color: #59667b; font-size: 10px; line-height: 1.4; }

    .summary-grid { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 9px; margin-bottom: 10px; }
    .summary-card { min-width: 0; min-height: 96px; display: flex; align-items: flex-start; gap: 8px; padding: 12px 10px; border: 1px solid #edf1f6; border-radius: 9px; background: #fff; box-shadow: var(--shadow); }
    .summary-icon { width: 35px; height: 35px; flex: 0 0 auto; display: grid; place-items: center; border-radius: 50%; }
    .summary-icon svg { width: 18px; height: 18px; }
    .tone-green { color: #059669; background: #ecfdf5; }
    .summary-info { min-width: 0; flex: 1; }
    .summary-info h2 { margin: 1px 0 2px; color: #4a5669; font-size: 9px; font-weight: 550; line-height: 1.25; }
    .summary-value { color: #18243a; font-size: 21px; font-weight: 750; line-height: 1.1; }
    .summary-link, .panel-link { display: inline-block; color: #059669; font-size: 9px; font-weight: 600; text-decoration: none; }
    .summary-link { margin-top: 5px; }
    .summary-link:hover, .panel-link:hover { color: #047857; text-decoration: underline; }

    .dashboard-grid { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.08fr) minmax(0, 1fr); grid-template-areas: "schedule overview tasks" "patients labs prescriptions" "statistics statistics messages"; align-items: start; gap: 9px; }
    .panel { min-width: 0; padding: 11px; border: 1px solid #edf1f6; border-radius: 9px; background: #fff; box-shadow: var(--shadow); }
    #schedule { grid-area: schedule; }
    #appointment-overview { grid-area: overview; }
    #tasks { grid-area: tasks; }
    #patients { grid-area: patients; }
    #lab-results { grid-area: labs; }
    #prescriptions { grid-area: prescriptions; }
    #statistics { grid-area: statistics; }
    #messages { grid-area: messages; }
    .panel-header { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 8px; }
    .panel-title { display: flex; align-items: center; gap: 6px; min-width: 0; margin: 0; color: #17243a; font-size: 10px; font-weight: 720; }
    .panel-title svg { width: 14px; height: 14px; flex: 0 0 auto; color: #19845e; }
    .panel-title svg { width: 14px; height: 14px; flex: 0 0 auto; color: #19845e; }
    .schedule-list { display: grid; }
    .schedule-item { min-height: 31px; display: grid; grid-template-columns: 54px 10px minmax(0, 1fr) auto; align-items: start; gap: 7px; padding: 4px 0; }
    .schedule-time { padding-top: 1px; color: #27835f; font-size: 9px; font-weight: 700; white-space: nowrap; }
    .timeline { position: relative; height: 100%; display: flex; justify-content: center; }
    .timeline::before { position: absolute; top: 7px; bottom: -7px; width: 1px; background: #dce9e2; content: ""; }
    .schedule-item:last-child .timeline::before { display: none; }
    .timeline-dot { z-index: 1; width: 7px; height: 7px; margin-top: 4px; border: 2px solid #40a57d; border-radius: 50%; background: #fff; }
    .schedule-name { color: #263248; font-size: 9px; font-weight: 650; line-height: 1.25; }
    .schedule-meta { margin-top: 2px; color: #8390a3; font-size: 8px; }
    .status-pill { display: inline-block; padding: 3px 5px; border-radius: 5px; font-size: 8px; font-weight: 600; line-height: 1.1; white-space: nowrap; }
    .status-followup { color: #059669; background: #ecfdf5; }
    .status-new { color: #059669; background: #ecfdf5; }
    .overview-content { min-height: 145px; display: flex; align-items: center; justify-content: center; gap: 18px; padding: 5px 0 10px; }
    .donut { width: 112px; height: 112px; flex: 0 0 auto; display: grid; place-items: center; border-radius: 50%; background: conic-gradient(#10b981 0 41.67%, #059669 41.67% 75%, #047857 75% 91.67%, #065f46 91.67% 100%); }
    .donut-inner { width: 70px; height: 70px; display: grid; align-content: center; justify-items: center; border-radius: 50%; background: #fff; }
    .donut-inner strong { color: #1b2940; font-size: 21px; line-height: 1; }
    .donut-inner span { margin-top: 3px; color: #778499; font-size: 9px; }
    .legend { display: grid; gap: 9px; margin: 0; padding: 0; list-style: none; }
    .legend li { display: grid; grid-template-columns: 8px minmax(0, 1fr) auto; align-items: center; gap: 7px; color: #606d80; font-size: 9px; white-space: nowrap; }
    .legend strong { color: #36445a; font-size: 9px; font-weight: 650; }
    .legend-dot { width: 8px; height: 8px; border-radius: 50%; }
    .legend-completed { background: #15986b; }
    .legend-upcoming { background: #2676d2; }
    .legend-new { background: #047857; }
    .legend-cancelled { background: #d64fb0; }
    .task-list { display: grid; gap: 0; margin: 0; padding: 0; list-style: none; }
    .task-item { min-height: 32px; display: grid; grid-template-columns: 14px minmax(0, 1fr) auto; align-items: center; gap: 7px; border-bottom: 1px solid #f0f2f6; color: #334056; font-size: 9px; line-height: 1.3; }
    .task-item input { width: 13px; height: 13px; margin: 0; accent-color: #16875f; cursor: pointer; }
    .task-item label { cursor: pointer; }
    .task-item input:checked + label { color: #8a95a5; text-decoration: line-through; }
    .task-count { color: #bd555d; font-size: 8px; white-space: nowrap; }
    .task-item input:checked ~ .task-count { color: #25825e; }
    .table-wrap { width: 100%; overflow-x: auto; }
    table { width: 100%; border-collapse: collapse; text-align: left; }
    th { padding: 2px 3px 4px; color: #758197; font-size: 8px; font-weight: 550; white-space: nowrap; }
    td { padding: 2px 3px; border-top: 1px solid #f0f2f6; color: #364257; font-size: 8px; white-space: nowrap; }
    .patient-cell { display: inline-flex; align-items: center; gap: 5px; font-weight: 600; }
    .patient-initials { width: 14px; height: 14px; display: grid; place-items: center; border-radius: 50%; color: #27815e; background: #e8f5ed; font-size: 7px; font-weight: 700; }
    .patient-status { color: #27815e; font-size: 8px; font-weight: 600; }
    .patient-status.new { color: #3677b9; }
    .compact-list { display: grid; }
    .compact-item { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 5px 8px; align-items: start; padding: 5px 1px; border-bottom: 1px solid #f0f2f6; }
    .compact-item:last-child { border-bottom: 0; }
    .compact-item strong { display: block; color: #364256; font-size: 9px; font-weight: 650; }
    .compact-item span { display: block; margin-top: 3px; color: #7b8798; font-size: 8px; line-height: 1.3; }
    .compact-item time { color: #8290a1; font-size: 8px; white-space: nowrap; }
    .compact-icon { display: inline-flex; align-items: center; gap: 5px; }
    .compact-icon svg { width: 13px; height: 13px; flex: 0 0 auto; color: #19845e; }
    .result-time.urgent { color: #c35c62; }
    .statistics-content { display: grid; grid-template-columns: minmax(0, 1.5fr) minmax(165px, .9fr); gap: 12px; align-items: center; }
    #statistics { padding: 9px; }
    #statistics .panel-header { margin-bottom: 5px; }
    .chart-title { margin: 0 0 3px; color: #4b586b; font-size: 9px; font-weight: 700; }
    .patient-chart { display: block; width: 100%; height: 60px; overflow: visible; }
    .chart-grid { stroke: #e8edf2; stroke-width: 1; }
    .chart-area { fill: url(#chart-fill); }
    .chart-line { fill: none; stroke: #059669; stroke-width: 2.5; stroke-linecap: round; stroke-linejoin: round; }
    .chart-point { fill: #059669; stroke: #fff; stroke-width: 1.5; }
    .chart-label { fill: #78859a; font-size: 8px; }
    .stat-cards { display: grid; gap: 5px; }
    .stat-card { min-height: 37px; display: flex; align-items: center; gap: 9px; padding: 6px 9px; border: 1px solid #edf1f6; border-radius: 7px; background: #fff; }
    .stat-icon { width: 25px; height: 25px; display: grid; place-items: center; border-radius: 50%; color: #059669; background: #ecfdf5; }
    .stat-icon svg { width: 15px; height: 15px; }
    .stat-card span { display: block; color: #7a8798; font-size: 8px; }
    .stat-card strong { display: block; margin-top: 2px; color: #1b2940; font-size: 15px; line-height: 1; }
    .message-item { display: grid; grid-template-columns: 30px minmax(0, 1fr) auto; align-items: center; gap: 7px; padding: 8px 0; border-bottom: 1px solid #f0f2f6; }
    .message-avatar { width: 29px; height: 29px; display: grid; place-items: center; border-radius: 50%; color: #059669; background: #ecfdf5; font-size: 9px; font-weight: 700; }
    .message-copy { min-width: 0; }
    .message-copy strong { display: block; overflow: hidden; color: #304056; font-size: 9px; text-overflow: ellipsis; white-space: nowrap; }
    .message-copy span { display: block; overflow: hidden; margin-top: 3px; color: #047857; font-size: 8px; line-height: 1.4; }
    .message-time { color: #8290a1; font-size: 8px; white-space: nowrap; }
    .action-message { min-height: 0; margin: 0; color: #059669; font-size: 9px; line-height: 1.4; }
    .action-message:not(:empty) { margin-top: 8px; }
    .footer { padding: 9px 0 0; color: #8994a4; font-size: 8px; text-align: center; }
    .sidebar-backdrop { display: none; }
    @media (max-width: 1050px) {
      .summary-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
      .dashboard-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); grid-template-areas: "schedule overview" "tasks patients" "labs prescriptions" "statistics statistics" "messages messages"; }
      .overview-content { gap: 12px; }
    }
    @media (max-width: 760px) {
      .app-shell { display: block; }
      .sidebar { position: fixed; left: 0; top: 0; width: 255px; transform: translateX(-105%); transition: transform .2s ease; }
      .sidebar.open { transform: translateX(0); }
      .sidebar-backdrop { position: fixed; z-index: 15; inset: 0; display: block; border: 0; background: rgba(12,27,46,.42); }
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
      .summary-card { min-height: 73px; gap: 7px; padding: 9px 7px; }
      .summary-icon { width: 31px; height: 31px; }
      .summary-icon svg { width: 17px; height: 17px; }
      .summary-value { font-size: 19px; }
      .dashboard-grid { grid-template-columns: minmax(0, 1fr); grid-template-areas: "schedule" "overview" "tasks" "patients" "labs" "prescriptions" "statistics" "messages"; gap: 8px; }
      .panel { padding: 10px; }
      .overview-content { min-height: 130px; }
      .statistics-content { grid-template-columns: minmax(0, 1fr); }
      .stat-cards { grid-template-columns: repeat(2, minmax(0, 1fr)); }
      .notification-panel { top: 52px; right: 10px; }
    }
    @media (max-width: 380px) {
      .summary-grid { grid-template-columns: minmax(0, 1fr); }
      .schedule-item { grid-template-columns: 52px 9px minmax(0, 1fr); }
      .schedule-item .status-pill { grid-column: 3; justify-self: start; }
      .overview-content { gap: 9px; }
      .donut { width: 100px; height: 100px; }
      .donut-inner { width: 63px; height: 63px; }
      .legend li { gap: 5px; font-size: 8px; }
    }
    @media (prefers-reduced-motion: reduce) { *, *::before, *::after { scroll-behavior: auto !important; transition-duration: .01ms !important; } }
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
<body data-user-role="doctor">
  <div class="app-shell">
    <aside class="sidebar" id="sidebar" aria-label="Doctor navigation">
      <a class="brand" href="#dashboard" aria-label="HMS Hospital doctor dashboard">
        <span class="brand-mark" aria-hidden="true"><svg viewBox="0 0 36 36" fill="none"><path d="M18 2 31 6v11c0 8.5-5.3 13.7-13 17C10.3 30.7 5 25.5 5 17V6L18 2Z" fill="currentColor"/><path d="M16 8h4v7h7v4h-7v7h-4v-7H9v-4h7V8Z" fill="#0752ab"/></svg></span>
        <span><span class="brand-name">HMS</span><span class="brand-caption">Hospital Management System</span></span>
      </a>
      <div class="profile" id="profile">
        <div class="avatar" aria-hidden="true"><?= htmlspecialchars($doctorInitials) ?></div>
        <div class="profile-copy"><h2><?= htmlspecialchars($doctorName) ?></h2><p>Consultant Physician</p><span class="online">Online</span></div>
      </div>
      <nav aria-label="Dashboard sections">
        <ul class="nav-list">
          <li><a class="nav-link active" href="#dashboard" aria-current="page"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7h-6v7H4a1 1 0 0 1-1-1V10Z" fill="currentColor"/></svg><span class="nav-label">Dashboard</span></a></li>
          <li><a class="nav-link" href="doctor-patients.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><circle cx="17" cy="9" r="2.5" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-5a5 5 0 0 1 5 5h-3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">My Patients</span></a></li>
          <li><a class="nav-link" href="doctor-appointments.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Appointments</span></a></li>
          <li><a class="nav-link" href="doctor-schedule.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="M12 7v5l3 2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Schedule</span></a></li>
          <li><a class="nav-link" href="doctor-prescriptions.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M8 5a4 4 0 0 0-5.7 5.7l10 10A4 4 0 0 0 18 15L8 5Zm-4 5 5.7-5.7M14 5h7m-3.5-3.5v7" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Prescriptions</span></a></li>
          <li><a class="nav-link" href="doctor-lab-results.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 3h6m-5 0v7l-5 9a1.5 1.5 0 0 0 1.3 2h11.4a1.5 1.5 0 0 0 1.3-2l-5-9V3m-7 12h12" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="nav-label">Lab Results</span></a></li>
          <li><a class="nav-link" href="doctor-reports.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 20V11m8 9V4m8 16v-6" stroke="currentColor" stroke-width="3" stroke-linecap="round"/><path d="M2 21h20" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Reports</span></a></li>
          <li><a class="nav-link" href="#messages"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 5h16v12H9l-5 4V5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 10h8m-8 4h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Messages</span><?php if ($doctorUnreadMessages > 0): ?><span class="nav-count"><?= number_format($doctorUnreadMessages) ?></span><?php endif; ?></a></li>
          <li><a class="nav-link" href="doctor-settings.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 3 2 1 2-.3 1 2 2 1-.3 2 1 2-1 2 .3 2-2 1-1 2-2-.3-2 1-2-1-2 .3-1-2-2-1 .3-2-1-2 1-2-.3-2 2-1 1-2 2 .3 2-1Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Settings</span></a></li>
        </ul>
      </nav>
      <div class="sidebar-bottom">
        <div class="sidebar-divider"></div>
        <a class="nav-link" href="logout.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5m5-4 4-4-4-4m4 4H9" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="nav-label">Logout</span></a>
      </div>
    </aside>
    <button class="sidebar-backdrop" id="sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>

    <main class="main-content" id="dashboard">
      <header class="topbar">
        <button class="topbar-button menu-toggle" id="menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false" aria-controls="sidebar"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        <div class="welcome-copy"><h1>DOCTOR DASHBOARD</h1><p>Welcome back, <?= htmlspecialchars($doctorName) ?> <span class="wave" aria-hidden="true">👋</span></p></div>
        <div class="topbar-actions">
          <button class="topbar-button" id="notifications-toggle" type="button" aria-label="Notifications, <?= number_format($doctorUnreadMessages + $doctorPendingLabs) ?> unread" aria-expanded="false" aria-controls="notification-panel"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9Zm-8 12h4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg><?php if ($doctorUnreadMessages + $doctorPendingLabs > 0): ?><span class="notification-count" aria-hidden="true"><?= number_format($doctorUnreadMessages + $doctorPendingLabs) ?></span><?php endif; ?></button>
          <button class="topbar-button" type="button" aria-label="Today's date"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M7 3v4m10-4v4M3 10h18m-12 4h2m4 0h2m-8 3h2" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg></button>
          <time class="date-time" datetime="<?= date('c') ?>"><?= date('d M Y | h:i A') ?></time>
        </div>
      </header>

      <section class="summary-grid" aria-label="Today's summary">
        <article class="summary-card"><span class="summary-icon tone-green"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><circle cx="17" cy="9" r="2.5" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-5a5 5 0 0 1 5 5h-3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-info"><h2>Today's Appointments</h2><div class="summary-value"><?= number_format($doctorTodayAppointments) ?></div><a class="summary-link" href="doctor-schedule.php">View schedule</a></div></article>
        <article class="summary-card"><span class="summary-icon tone-green"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-9 2 2 4-4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="summary-info"><h2>Patients Seen Today</h2><div class="summary-value"><?= number_format($doctorPatientsSeen) ?></div><a class="summary-link" href="doctor-patients.php">View patients</a></div></article>
        <article class="summary-card"><span class="summary-icon tone-green"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18m-12 5 2 2 4-4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="summary-info"><h2>Pending Results</h2><div class="summary-value"><?= number_format($doctorPendingLabs) ?></div><a class="summary-link" href="doctor-lab-results.php">Review results</a></div></article>
        <article class="summary-card"><span class="summary-icon tone-green"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><circle cx="17" cy="9" r="2.5" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-5a5 5 0 0 1 5 5h-3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-info"><h2>My Patients</h2><div class="summary-value"><?= number_format($doctorUniquePatients) ?></div><a class="summary-link" href="doctor-patients.php">View patients</a></div></article>
        <article class="summary-card"><span class="summary-icon tone-green"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 5h16v12H9l-5 4V5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 10h8m-8 4h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-info"><h2>Unread Messages</h2><div class="summary-value"><?= number_format($doctorUnreadMessages) ?></div><a class="summary-link" href="messages.php">Open inbox</a></div></article>
      </section>

      <div class="dashboard-grid">
        <section class="panel" id="schedule" aria-labelledby="schedule-title">
          <div class="panel-header"><h2 class="panel-title" id="schedule-title"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18m-12 5h2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>TODAY'S SCHEDULE</h2></div>
          <div class="schedule-list">
            <?php if (!$doctorScheduleRows): ?><div class="schedule-meta">No appointments scheduled for today.</div>
            <?php else: foreach ($doctorScheduleRows as $appointment): $appointmentTimestamp = strtotime($appointment['appointment_time']); ?>
              <div class="schedule-item"><time class="schedule-time"><?= date('h:i A', $appointmentTimestamp) ?></time><span class="timeline"><span class="timeline-dot"></span></span><div><div class="schedule-name"><?= htmlspecialchars($appointment['patient_name'], ENT_QUOTES, 'UTF-8') ?></div><div class="schedule-meta"><?= htmlspecialchars($appointment['department_name'], ENT_QUOTES, 'UTF-8') ?></div></div><span class="status-pill <?= strtolower($appointment['appointment_status']) === 'completed' ? 'status-followup' : 'status-new' ?>"><?= htmlspecialchars(ucfirst($appointment['appointment_status']), ENT_QUOTES, 'UTF-8') ?></span></div>
            <?php endforeach; endif; ?>
          </div><a class="panel-link" href="doctor-schedule.php">View full schedule</a>
        </section>

        <section class="panel" id="appointment-overview" aria-labelledby="overview-title">
          <div class="panel-header"><h2 class="panel-title" id="overview-title">APPOINTMENT OVERVIEW</h2></div>
          <div class="overview-content"><div class="donut" role="img" aria-label="Today's appointments by status" style="background: <?= htmlspecialchars($doctorAppointmentStatusBackground, ENT_QUOTES, 'UTF-8') ?>"><div class="donut-inner"><strong><?= number_format($doctorAppointmentStatusTotal) ?></strong><span>Total</span></div></div>
            <ul class="legend"><li><span class="legend-dot legend-completed"></span><span>Completed</span><strong><?= number_format($doctorAppointmentStatusCounts['completed']) ?></strong></li><li><span class="legend-dot legend-upcoming"></span><span>Upcoming</span><strong><?= number_format($doctorAppointmentStatusCounts['upcoming']) ?></strong></li><li><span class="legend-dot legend-cancelled"></span><span>Cancelled</span><strong><?= number_format($doctorAppointmentStatusCounts['cancelled']) ?></strong></li></ul>
          </div><a class="panel-link" href="doctor-appointments.php">View all appointments</a>
        </section>

        <section class="panel" id="tasks" aria-labelledby="tasks-title">
          <div class="panel-header"><h2 class="panel-title" id="tasks-title"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m4 7 2 2 4-4m3 2h7M4 15l2 2 4-4m3 2h7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>TO-DO LIST</h2></div>
          <ul class="task-list">
            <li class="task-item"><span class="task-dot"></span><a href="doctor-lab-results.php">Review lab results</a><span class="task-count"><?= number_format($doctorPendingLabs) ?> pending</span></li>
            <li class="task-item"><span class="task-dot"></span><a href="doctor-appointments.php">Today's appointments</a><span class="task-count"><?= number_format($doctorTodayAppointments) ?> scheduled</span></li>
            <li class="task-item"><span class="task-dot"></span><a href="messages.php">Unread messages</a><span class="task-count"><?= number_format($doctorUnreadMessages) ?> unread</span></li>
          </ul><div class="panel-header" style="margin:9px 0 0"><a class="panel-link" href="doctor-appointments.php">Open appointments</a></div>
          <p class="action-message" id="task-message" aria-live="polite"></p>
        </section>

        <section class="panel" id="patients" aria-labelledby="patients-title">
          <div class="panel-header">
            <h2 class="panel-title" id="patients-title"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><circle cx="17" cy="9" r="2.5" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-5a5 5 0 0 1 5 5h-3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>RECENT PATIENTS</h2>
          </div>
          <div class="table-wrap"><table>
            <thead><tr><th scope="col">Patient Name</th><th scope="col">Age</th><th scope="col">Condition</th><th scope="col">Last Visit</th><th scope="col">Status</th></tr></thead>
            <tbody>
              <?php if (!$doctorRecentPatients): ?><tr><td colspan="5">No patient appointments are assigned to your account.</td></tr>
              <?php else: foreach ($doctorRecentPatients as $patient): ?>
                <tr><td><?= htmlspecialchars($patient['patient_name'], ENT_QUOTES, 'UTF-8') ?></td><td><?= $patient['age'] !== null ? number_format((int)$patient['age']) : '—' ?></td><td><?= htmlspecialchars($patient['medical_condition'], ENT_QUOTES, 'UTF-8') ?></td><td><?= $patient['last_visit'] ? date('d M Y', strtotime($patient['last_visit'])) : '—' ?></td><td><span class="patient-status <?= $patient['patient_status'] === 'New Patient' ? 'new' : '' ?>"><?= htmlspecialchars($patient['patient_status'], ENT_QUOTES, 'UTF-8') ?></span></td></tr>
              <?php endforeach; endif; ?>
            </tbody>
          </table></div><div class="panel-header" style="margin:8px 0 0"><a class="panel-link" href="doctor-patients.php">View all patients</a></div>
        </section>

        <section class="panel" id="lab-results" aria-labelledby="labs-title">
          <div class="panel-header"><h2 class="panel-title" id="labs-title"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 3h6m-5 0v7l-5 9a1.5 1.5 0 0 0 1.3 2h11.4a1.5 1.5 0 0 0 1.3-2l-5-9V3m-7 12h12" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>PENDING LAB RESULTS</h2></div>
          <div class="compact-list">
            <?php if (!$doctorPendingLabRows): ?>
              <div class="compact-item"><div><strong>No pending tests</strong><span>All current lab results are reviewed</span></div></div>
            <?php else: foreach ($doctorPendingLabRows as $lab): ?>
              <div class="compact-item"><div><strong><?= htmlspecialchars($lab['patient_name']) ?></strong><span><?= htmlspecialchars($lab['test_type']) ?></span></div><time class="result-time urgent"><?= date('d M', strtotime($lab['test_date'])) ?></time></div>
            <?php endforeach; endif; ?>
          </div><div class="panel-header" style="margin:8px 0 0"><a class="panel-link" href="doctor-lab-results.php">View all lab results</a></div>
        </section>

        <section class="panel" id="prescriptions" aria-labelledby="prescriptions-title">
          <div class="panel-header"><h2 class="panel-title" id="prescriptions-title"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M8 5a4 4 0 0 0-5.7 5.7l10 10A4 4 0 0 0 18 15L8 5Zm-4 5 5.7-5.7M14 5h7m-3.5-3.5v7" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>RECENT PRESCRIPTIONS</h2></div>
          <div class="compact-list">
            <?php if (!$doctorPrescriptionRows): ?>
              <div class="compact-item"><div><strong>No recent prescriptions</strong><span>Prescriptions you issue will appear here</span></div></div>
            <?php else: foreach ($doctorPrescriptionRows as $prescription): ?>
              <div class="compact-item"><div><strong>℞ <?= htmlspecialchars($prescription['medication'], ENT_QUOTES, 'UTF-8') ?></strong><span><?= htmlspecialchars($prescription['patient_name'], ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars($prescription['dosage'] ?: 'Dosage not specified', ENT_QUOTES, 'UTF-8') ?></span></div><time><?= date('d M', strtotime($prescription['prescribed_at'])) ?></time></div>
            <?php endforeach; endif; ?>
          </div><div class="panel-header" style="margin:8px 0 0"><a class="panel-link" href="doctor-prescriptions.php">View all prescriptions</a></div>
        </section>

        <section class="panel" id="statistics" aria-labelledby="statistics-title">
          <div class="panel-header"><h2 class="panel-title" id="statistics-title">PATIENT STATISTICS</h2></div>
          <div class="statistics-content">
            <div><p class="chart-title">Patients seen this week</p>
              <svg class="patient-chart" viewBox="0 0 420 125" preserveAspectRatio="none" role="img" aria-label="Patients seen from Monday to Sunday this week">
                <defs><linearGradient id="chart-fill" x1="0" x2="0" y1="0" y2="1"><stop offset="0" stop-color="#179467" stop-opacity=".2"/><stop offset="1" stop-color="#179467" stop-opacity="0"/></linearGradient></defs>
                <path class="chart-grid" d="M32 15H410M32 39H410M32 63H410M32 87H410"/>
                <path class="chart-area" fill="url(#chart-fill)" d="<?= htmlspecialchars($doctorVisitArea, ENT_QUOTES, 'UTF-8') ?>"/>
                <path class="chart-line" d="<?= htmlspecialchars($doctorVisitLine, ENT_QUOTES, 'UTF-8') ?>" fill="none" stroke="#059669" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
                <?php foreach ($doctorVisitPoints as $point): ?>
                  <circle class="chart-point" cx="<?= (int)$point['x'] ?>" cy="<?= htmlspecialchars(number_format($point['y'], 1, '.', ''), ENT_QUOTES, 'UTF-8') ?>" r="3" fill="#059669"><title><?= htmlspecialchars($point['day'] . ': ' . $point['count'] . ' patients', ENT_QUOTES, 'UTF-8') ?></title></circle>
                  <text class="chart-label" x="<?= (int)$point['x'] ?>" y="111" text-anchor="middle"><?= htmlspecialchars($point['day'], ENT_QUOTES, 'UTF-8') ?></text>
                <?php endforeach; ?>
              </svg>
            </div>
            <div class="stat-cards">
              <div class="stat-card"><span class="stat-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-10h5m-2.5-2.5v5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><span>Total Patients<strong><?= number_format($doctorUniquePatients) ?></strong></span></div>
              <div class="stat-card"><span class="stat-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-10h5m-2.5-2.5v5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><span>New Patients This Week<strong><?= number_format($doctorNewPatientsThisWeek) ?></strong></span></div>
            </div>
          </div>
        </section>

        <section class="panel" id="messages" aria-labelledby="messages-title">
          <div class="panel-header"><h2 class="panel-title" id="messages-title"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 5h16v12H9l-5 4V5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 10h8m-8 4h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>MESSAGES</h2></div>
          <div class="message-item"><span class="message-avatar" aria-hidden="true">NM</span><div class="message-copy"><strong>Nurse Mary</strong><span>Please follow up with Room 103 patient.</span></div><time class="message-time">09:20 AM</time></div>
          <div class="panel-header" style="margin:8px 0 0"><a class="panel-link" href="#messages">View all messages</a></div>
        </section>
      </div>
      <footer class="footer">© 2026 Hospital Management System. All rights reserved.</footer>
    </main>
  </div>

  <section class="notification-panel" id="notification-panel" aria-label="Notifications" hidden>
    <h2>Notifications</h2><p>Four new lab results are ready for review.</p><p>Today's next appointment is with Mary Smith at 10:30 AM.</p><p>Nurse Mary sent you a message about Room 103.</p>
  </section>

  <script>
    const sidebar = document.querySelector("#sidebar");
    const menuToggle = document.querySelector("#menu-toggle");
    const backdrop = document.querySelector("#sidebar-backdrop");
    const notificationsToggle = document.querySelector("#notifications-toggle");
    const notificationPanel = document.querySelector("#notification-panel");
    const taskMessage = document.querySelector("#task-message");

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
        sidebar.querySelectorAll(".nav-link").forEach((item) => { item.classList.remove("active"); item.removeAttribute("aria-current"); });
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
    document.querySelectorAll(".task-item input").forEach((checkbox) => {
      checkbox.addEventListener("change", () => {
        const remaining = document.querySelectorAll(".task-item input:not(:checked)").length;
        taskMessage.textContent = `${remaining} ${remaining === 1 ? "task" : "tasks"} remaining.`;
      });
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