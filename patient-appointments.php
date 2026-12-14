<?php
session_start();
require_once __DIR__ . '/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'patient') {
    header('Location: index.html');
    exit;
}

$h = static function ($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
};

$userId = (int)$_SESSION['user_id'];
$patientColumns = [];
foreach ($pdo->query('SHOW COLUMNS FROM patients')->fetchAll() as $column) {
    $patientColumns[$column['Field']] = true;
}
$patientNumberColumn = isset($patientColumns['patient_number'])
    ? 'COALESCE(p.patient_number, ?)'
    : '?';
$patientStmt = $pdo->prepare(
    'SELECT p.id, p.full_name, ' . $patientNumberColumn . ' AS patient_number
     FROM patients p WHERE p.user_id = ? LIMIT 1'
);
$patientStmt->execute(['PAT-' . str_pad((string)$userId, 5, '0', STR_PAD_LEFT), $userId]);
$patient = $patientStmt->fetch();
if (!$patient) {
    http_response_code(403);
    exit('Patient profile not found.');
}

$patientId = (int)$patient['id'];
$patientName = trim((string)$patient['full_name']) ?: (string)($_SESSION['user_name'] ?? 'Patient');
$patientNumber = (string)$patient['patient_number'];
$nameParts = preg_split('/\s+/', $patientName, -1, PREG_SPLIT_NO_EMPTY) ?: [];
$patientInitials = '';
foreach (array_slice($nameParts, 0, 2) as $part) {
    $patientInitials .= strtoupper(substr($part, 0, 1));
}
$patientInitials = $patientInitials ?: 'PT';

if (empty($_SESSION['patient_appointments_csrf'])) {
    $_SESSION['patient_appointments_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['patient_appointments_csrf'];
$flash = '';
$flashType = 'success';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (!is_string($submittedToken) || !hash_equals($csrfToken, $submittedToken)) {
        $flash = 'Your form session expired. Please reload and try again.';
        $flashType = 'error';
    } else {
        $appointmentId = filter_var($_POST['appointment_id'] ?? '', FILTER_VALIDATE_INT);
        $rawScheduledAt = trim(is_string($_POST['scheduled_at'] ?? null) ? $_POST['scheduled_at'] : '');
        $scheduledAt = DateTime::createFromFormat('Y-m-d\TH:i', $rawScheduledAt);

        try {
            if ($action === 'cancel' && $appointmentId) {
                $stmt = $pdo->prepare(
                    "UPDATE appointments SET status = 'cancelled'
                     WHERE id = ? AND patient_id = ? AND status IN ('scheduled', 'confirmed')"
                );
                $stmt->execute([$appointmentId, $patientId]);
                $flash = $stmt->rowCount() ? 'Appointment cancelled.' : 'This appointment can no longer be cancelled.';
                $flashType = $stmt->rowCount() ? 'success' : 'error';
            } elseif (($action === 'create' || $action === 'reschedule') && $scheduledAt) {
                if ($scheduledAt < new DateTime()) {
                    throw new InvalidArgumentException('Please choose a future date and time.');
                }
                $doctorId = filter_var($_POST['doctor_id'] ?? '', FILTER_VALIDATE_INT);
                $departmentId = filter_var($_POST['department_id'] ?? '', FILTER_VALIDATE_INT);
                $reason = trim(is_string($_POST['reason'] ?? null) ? $_POST['reason'] : '');
                $reason = $reason !== '' ? substr($reason, 0, 255) : 'General Consultation';

                if ($action === 'reschedule') {
                    if (!$appointmentId) {
                        throw new InvalidArgumentException('Select a valid appointment.');
                    }
                    $stmt = $pdo->prepare(
                        "UPDATE appointments
                         SET scheduled_at = ?, status = 'scheduled'
                         WHERE id = ? AND patient_id = ? AND status IN ('scheduled', 'confirmed')"
                    );
                    $stmt->execute([$scheduledAt->format('Y-m-d H:i:s'), $appointmentId, $patientId]);
                    $flash = $stmt->rowCount() ? 'Appointment rescheduled.' : 'This appointment can no longer be rescheduled.';
                    $flashType = $stmt->rowCount() ? 'success' : 'error';
                } else {
                    $stmt = $pdo->prepare(
                        'INSERT INTO appointments
                         (patient_id, doctor_id, department_id, scheduled_at, reason, status, created_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?)'
                    );
                    $stmt->execute([
                        $patientId,
                        $doctorId ?: null,
                        $departmentId ?: null,
                        $scheduledAt->format('Y-m-d H:i:s'),
                        $reason,
                        'scheduled',
                        $userId
                    ]);
                    $flash = 'Appointment booked successfully.';
                }
            } else {
                $flash = 'Please complete the appointment form.';
                $flashType = 'error';
            }
        } catch (InvalidArgumentException $e) {
            $flash = $e->getMessage();
            $flashType = 'error';
        } catch (PDOException $e) {
            error_log('Patient appointment update failed: ' . $e->getMessage());
            $flash = 'Could not save the appointment. Please try again.';
            $flashType = 'error';
        }
    }
}

$selectedStatus = strtolower(trim(is_string($_GET['status'] ?? null) ? $_GET['status'] : 'all'));
if (!in_array($selectedStatus, ['all', 'upcoming', 'completed', 'cancelled'], true)) {
    $selectedStatus = 'all';
}
$search = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');

$appointmentColumns = [];
foreach ($pdo->query('SHOW COLUMNS FROM appointments')->fetchAll() as $column) {
    $appointmentColumns[$column['Field']] = true;
}
$doctorNameExpression = isset($appointmentColumns['doctor_name'])
    ? "COALESCE(NULLIF(du.full_name, ''), NULLIF(a.doctor_name, ''), 'Doctor not assigned')"
    : "COALESCE(NULLIF(du.full_name, ''), 'Doctor not assigned')";
$departmentNameExpression = isset($appointmentColumns['department'])
    ? "COALESCE(NULLIF(dep.name, ''), NULLIF(a.department, ''), '')"
    : "COALESCE(NULLIF(dep.name, ''), '')";
$appointmentsStmt = $pdo->prepare(
    "SELECT a.id, a.scheduled_at, a.reason, a.status,
            $doctorNameExpression AS doctor_name,
            $departmentNameExpression AS department_name
     FROM appointments a
     LEFT JOIN staff s ON s.id = a.doctor_id
     LEFT JOIN users du ON du.id = s.user_id
     LEFT JOIN departments dep ON dep.id = a.department_id
     WHERE a.patient_id = ?
     ORDER BY a.scheduled_at DESC"
);
$appointmentsStmt->execute([$patientId]);
$allAppointments = $appointmentsStmt->fetchAll();

$counts = ['upcoming' => 0, 'completed' => 0, 'cancelled' => 0, 'total' => count($allAppointments)];
foreach ($allAppointments as $appointment) {
    $status = strtolower((string)$appointment['status']);
    if (in_array($status, ['scheduled', 'confirmed', 'checked_in'], true)) {
        $counts['upcoming']++;
    } elseif ($status === 'completed') {
        $counts['completed']++;
    } elseif ($status === 'cancelled') {
        $counts['cancelled']++;
    }
}

$appointments = array_values(array_filter($allAppointments, static function (array $appointment) use ($selectedStatus, $search): bool {
    $status = strtolower((string)$appointment['status']);
    if ($selectedStatus === 'upcoming' && !in_array($status, ['scheduled', 'confirmed', 'checked_in'], true)) {
        return false;
    }
    if ($selectedStatus === 'completed' && $status !== 'completed') {
        return false;
    }
    if ($selectedStatus === 'cancelled' && $status !== 'cancelled') {
        return false;
    }
    if ($search !== '' && stripos(implode(' ', [
        $appointment['doctor_name'], $appointment['department_name'], $appointment['reason'], $appointment['status']
    ]), $search) === false) {
        return false;
    }
    return true;
}));

$doctors = $pdo->query(
    "SELECT s.id, u.full_name
     FROM staff s JOIN users u ON u.id = s.user_id
     WHERE s.staff_type = 'doctor' AND u.role = 'doctor'
     ORDER BY u.full_name"
)->fetchAll();
$deptStmt = $pdo->prepare('SELECT id, name FROM departments WHERE status = ? OR status IS NULL ORDER BY name');
$deptStmt->execute(['Active']);
$departments = $deptStmt->fetchAll();
$unreadStmt = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE recipient_id = ? AND read_at IS NULL');
$unreadStmt->execute([$userId]);
$unreadMessages = (int)$unreadStmt->fetchColumn();

$calendarMonth = new DateTimeImmutable('first day of this month');
if (is_string($_GET['month'] ?? null) && preg_match('/^\d{4}-\d{2}$/', $_GET['month'])) {
    $candidate = DateTimeImmutable::createFromFormat('!Y-m', $_GET['month']);
    if ($candidate) {
        $calendarMonth = $candidate;
    }
}
$monthKey = $calendarMonth->format('Y-m');
$appointmentDates = [];
foreach ($allAppointments as $appointment) {
    if (in_array(strtolower((string)$appointment['status']), ['scheduled', 'confirmed', 'checked_in'], true)) {
        $appointmentDates[] = date('Y-m-d', strtotime($appointment['scheduled_at']));
    }
}
$appointmentDates = array_unique($appointmentDates);

$filterUrl = static function (string $status) use ($search): string {
    return '?' . http_build_query(['status' => $status, 'q' => $search]);
};
$monthUrl = static function (string $month) use ($selectedStatus, $search): string {
    return '?' . http_build_query(['month' => $month, 'status' => $selectedStatus, 'q' => $search]);
};
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#064a9b">
  <title>My Appointments | HMS Hospital</title>
  <link rel="stylesheet" href="dashboard-sidebar.css">
  <style>
    :root{font-family:Inter,"Segoe UI",Arial,sans-serif;color:#17243a;background:#f4f6fb;font-synthesis:none;text-rendering:optimizeLegibility;-webkit-font-smoothing:antialiased;--blue:#2874d6;--line:#e5eaf2;--shadow:0 4px 14px rgba(30,55,88,.07)}
    *{box-sizing:border-box}body{min-width:320px;min-height:100vh;margin:0}a{color:inherit;text-decoration:none}button,input,select,textarea{font:inherit}button{cursor:pointer}
    .app-shell{min-height:100vh;display:grid;grid-template-columns:202px minmax(0,1fr)}.main-content{min-width:0;padding:16px 18px 12px}.topbar{min-height:52px;display:flex;align-items:center;gap:12px;margin:0 2px 8px}.welcome-copy{min-width:0;flex:1}.welcome-copy h1{margin:0;color:#101b39;font-size:23px;font-weight:750;line-height:1.15}.welcome-copy p{margin:5px 0 0;color:#65738a;font-size:12px}.topbar-actions{display:flex;align-items:center;gap:9px;color:#49566b}.topbar-button{position:relative;width:32px;height:32px;display:grid;place-items:center;border:0;border-radius:7px;color:#34445c;background:transparent}.topbar-button svg{width:18px;height:18px}.notification-count{position:absolute;top:-1px;right:-2px;min-width:15px;height:15px;display:grid;place-items:center;padding:0 3px;border:1px solid #fff;border-radius:50%;color:#fff;background:#e34850;font-size:9px}.date-time{font-size:10px;white-space:nowrap}.menu-toggle{display:none}
    .search-row{display:flex;justify-content:flex-end;margin:-46px 0 16px}.search-box{width:190px;height:36px;display:flex;align-items:center;gap:8px;padding:0 10px;border:1px solid #dfe5ee;border-radius:8px;background:#fff}.search-box svg{width:16px;height:16px;color:#52647d}.search-box input{width:100%;border:0;outline:0;background:transparent;color:inherit;font-size:10px}.flash{margin-bottom:10px;padding:9px 11px;border:1px solid #bee4cf;border-radius:8px;color:#17704e;background:#ecf8f1;font-size:10px}.flash.error{border-color:#efc2c2;color:#a43d45;background:#fff1f1}
    .summary-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin-bottom:14px}.summary-card{min-height:96px;display:flex;align-items:center;gap:11px;padding:13px;border:1px solid #e6ebf2;border-radius:10px;background:#fff;box-shadow:var(--shadow)}.summary-icon{width:40px;height:40px;flex:0 0 40px;display:grid;place-items:center;border-radius:50%;background:#edf4ff}.summary-icon svg{width:21px;height:21px}.summary-icon.blue{color:#2874d6}.summary-icon.green{color:#168367;background:#ecf7f2}.summary-icon.red{color:#c84f5b;background:#fff0f1}.summary-icon.gray{color:#58718f;background:#edf2f7}.summary-info h2{margin:0;color:#536178;font-size:11px;font-weight:650}.summary-value{margin-top:5px;color:#182842;font-size:23px;font-weight:750}
    .filter-row{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:13px}.filter-tabs{display:flex;gap:8px}.filter-tabs a{min-width:92px;padding:8px 12px;border:1px solid #dce3ed;border-radius:8px;color:#4f5c70;background:#fff;font-size:10px;font-weight:650;text-align:center}.filter-tabs a.active{border-color:#2874d6;color:#fff;background:#2874d6}.primary-button{min-height:38px;display:inline-flex;align-items:center;justify-content:center;gap:7px;padding:0 14px;border:0;border-radius:7px;color:#fff;background:#2874d6;font-size:10px;font-weight:700}.primary-button svg{width:15px;height:15px}.primary-button:hover{background:#1d60bb}
    .content-grid{display:grid;grid-template-columns:minmax(0,1fr) 238px;align-items:start;gap:12px}.appointment-list{display:grid;gap:12px}.appointment-card{min-height:96px;display:grid;grid-template-columns:58px minmax(0,1fr) auto;align-items:center;gap:12px;padding:13px;border:1px solid var(--line);border-radius:10px;background:#fff;box-shadow:var(--shadow)}.appointment-icon{width:49px;height:49px;display:grid;place-items:center;border-radius:50%;color:#2874d6;background:#edf4ff}.appointment-icon.completed{color:#168367;background:#ecf7f2}.appointment-icon.cancelled{color:#c84f5b;background:#fff0f1}.appointment-icon svg{width:24px;height:24px}.appointment-main{min-width:0}.appointment-date-line{display:flex;align-items:baseline;gap:10px}.appointment-date{color:#27364f;font-size:12px;font-weight:750}.appointment-time{color:#27364f;font-size:11px;font-weight:650}.appointment-title{display:flex;align-items:center;gap:10px;margin:4px 0 2px}.appointment-title strong{color:#26364e;font-size:12px}.appointment-title span{color:#68768a;font-size:11px}.appointment-reason{margin:0;color:#66758a;font-size:10px}.status-pill{display:inline-flex;padding:5px 9px;border-radius:14px;color:#168367;background:#e9f7ef;font-size:9px;font-weight:650}.status-pill.completed{color:#4f5d70;background:#edf0f5}.status-pill.cancelled{color:#b44752;background:#fff0f1}.status-pill.scheduled{color:#2467b4;background:#eaf2ff}.card-actions{display:flex;align-items:center;justify-content:flex-end;gap:7px}.outline-button{min-height:34px;display:inline-flex;align-items:center;justify-content:center;gap:6px;padding:0 10px;border:1px solid #cbd5e3;border-radius:7px;color:#46566c;background:#fff;font-size:9px;font-weight:650}.outline-button svg{width:15px;height:15px}.outline-button.danger{border-color:#e6b1b7;color:#b34752}.outline-button.details{color:#4d5a6d}.empty-state{padding:32px 12px;border:1px solid var(--line);border-radius:10px;color:#78869a;background:#fff;font-size:10px;text-align:center}
    .calendar-panel{border:1px solid var(--line);border-radius:10px;background:#fff;box-shadow:var(--shadow);overflow:hidden}.calendar-header{height:60px;display:flex;align-items:center;justify-content:center;gap:16px}.calendar-header h2{margin:0;color:#202f47;font-size:12px}.calendar-header a{width:25px;height:25px;display:grid;place-items:center;border-radius:6px;color:#47586e}.calendar-header svg{width:17px;height:17px}.calendar-grid{display:grid;grid-template-columns:repeat(7,1fr);padding:0 9px 8px;text-align:center}.weekday{padding:4px 0;color:#66758a;font-size:8px;font-weight:750}.calendar-day{height:24px;display:grid;place-items:center;color:#39485b;font-size:9px}.calendar-day.empty{color:transparent}.calendar-day.appointment span{width:20px;height:20px;display:grid;place-items:center;border-radius:50%;color:#fff;background:#2874d6}.calendar-legend{display:flex;align-items:center;gap:6px;padding:9px 11px;border-top:1px solid #edf0f5;color:#617087;font-size:8px}.calendar-legend i{width:6px;height:6px;border-radius:50%;background:#2874d6}.footer{padding:14px 0 3px;color:#8994a4;font-size:9px;text-align:center}
    dialog{width:min(460px,calc(100vw - 30px));padding:0;border:0;border-radius:12px;color:#17243a;box-shadow:0 18px 50px rgba(20,38,70,.25)}dialog::backdrop{background:rgba(10,24,47,.42)}.modal-header{display:flex;align-items:center;justify-content:space-between;padding:14px 16px;border-bottom:1px solid #edf0f5}.modal-header h2{margin:0;font-size:15px}.modal-close{width:30px;height:30px;border:0;border-radius:6px;color:#64748b;background:#f2f5f9}.appointment-form{display:grid;gap:11px;padding:16px}.form-row{display:grid;grid-template-columns:1fr 1fr;gap:10px}.field{display:grid;gap:5px}.field label{color:#58677a;font-size:9px;font-weight:700}.field input,.field select,.field textarea{width:100%;min-height:38px;border:1px solid #dbe3ed;border-radius:7px;padding:8px 9px;outline:none;background:#fff;color:#27364f;font-size:10px}.field textarea{min-height:72px;resize:vertical}.field input:focus,.field select:focus,.field textarea:focus{border-color:#2874d6;box-shadow:0 0 0 3px rgba(40,116,214,.09)}.modal-actions{display:flex;justify-content:flex-end;gap:8px;margin-top:3px}.secondary-button{min-height:38px;padding:0 12px;border:1px solid #d7dfeb;border-radius:7px;color:#536176;background:#fff;font-size:10px;font-weight:650}
    @media(max-width:980px){.content-grid{grid-template-columns:minmax(0,1fr) 220px}.summary-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
    @media(max-width:760px){.app-shell{display:block}.main-content{padding:12px 10px}.menu-toggle{display:grid;flex:0 0 auto}.topbar{gap:7px}.welcome-copy h1{font-size:18px}.welcome-copy p{font-size:10px}.topbar-actions{margin-left:auto;gap:3px}.date-time{display:none}.search-row{justify-content:flex-start;margin:0 0 12px}.search-box{width:100%}.content-grid{grid-template-columns:1fr}.calendar-panel{order:-1}.appointment-card{grid-template-columns:49px minmax(0,1fr)}.card-actions{grid-column:1/-1}.summary-grid{gap:7px}}
    @media(max-width:500px){.main-content{padding:10px 8px}.welcome-copy h1{font-size:16px}.summary-card{min-height:82px;padding:9px;gap:7px}.summary-icon{width:31px;height:31px;flex-basis:31px}.summary-icon svg{width:17px;height:17px}.summary-value{font-size:18px}.filter-row{align-items:flex-start}.filter-tabs{max-width:calc(100% - 105px);overflow-x:auto}.filter-tabs a{min-width:82px}.appointment-card{padding:10px}.appointment-date-line{display:grid;gap:2px}.appointment-title{display:grid;gap:2px}.form-row{grid-template-columns:1fr}}
  </style>
</head>
<body data-user-role="patient">
  <div class="app-shell">
    <aside class="sidebar" id="sidebar" aria-label="Patient navigation">
      <a class="brand" href="patient dashboard.php" aria-label="HMS Hospital patient dashboard"><span class="brand-mark" aria-hidden="true"><svg viewBox="0 0 36 36" fill="none"><path d="M18 2 31 6v11c0 8.5-5.3 13.7-13 17C10.3 30.7 5 25.5 5 17V6L18 2Z" fill="currentColor"/><path d="M16 8h4v7h7v4h-7v7h-4v-7H9v-4h7V8Z" fill="#0752ab"/></svg></span><span><span class="brand-name">HMS</span><span class="brand-caption">Hospital Management System</span></span></a>
      <div class="profile"><div class="avatar" aria-hidden="true"><?= $h($patientInitials) ?></div><div class="profile-copy"><h2><?= $h($patientName) ?></h2><p>Patient ID: <?= $h($patientNumber) ?></p><span class="online">Online</span></div></div>
      <nav aria-label="Patient modules"><ul class="nav-list">
        <li><a class="nav-link" href="patient dashboard.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7h-6v7H4a1 1 0 0 1-1-1V10Z" fill="currentColor"/></svg><span class="nav-label">Dashboard</span></a></li>
        <li><a class="nav-link" href="patient-prescriptions.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M8 4h8a4 4 0 0 1 0 8H8a4 4 0 0 1 0-8Zm0 8h8a4 4 0 0 1 0 8H8a4 4 0 0 1 0-8Z" stroke="currentColor" stroke-width="2"/><path d="m7 17 10-10" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">My Prescriptions</span></a></li>
        <li><a class="nav-link active" href="patient-appointments.php" aria-current="page"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">My Appointments</span></a></li>
        <li><a class="nav-link" href="patient-medical-records.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 3h10l4 4v14H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z" stroke="currentColor" stroke-width="2"/><path d="M14 3v5h5M8 13h8m-8 4h8" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Medical Records</span></a></li>
        <li><a class="nav-link" href="patient-billing.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="none"><rect x="3" y="6" width="18" height="14" rx="2" stroke="currentColor" stroke-width="2"/><path d="M3 10h18m-9 4h4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Bills &amp; Payments</span></a></li>
        <li><a class="nav-link" href="patient-lab-results.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 3h6m-5 0v7l-6 10a1 1 0 0 0 1 1h14a1 1 0 0 0-1-1l-6-10V3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Lab Results</span></a></li>
        <li><a class="nav-link" href="messages.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 5h16v12H9l-5 4V5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 10h8m-8 4h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Messages</span><?php if ($unreadMessages > 0): ?><span class="nav-count"><?= number_format($unreadMessages) ?></span><?php endif; ?></a></li>
        <li><a class="nav-link" href="patient-profile-settings.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/><path d="m19 15 2 1-2 4-2-1-2 1v2h-5v-2l-2-1-2 1-2-4 2-1v-2l-2-1 2-4 2 1 2-1V6h5v2l2 1 2-1 2 4-2 1v2Z" stroke="currentColor" stroke-width="1.5"/></svg><span class="nav-label">Profile Settings</span></a></li>
      </ul></nav>
      <div class="sidebar-bottom"><a class="nav-link" href="logout.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5m5-4 4-4-4-4m4 4H9" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Logout</span></a></div>
    </aside>
    <button class="sidebar-backdrop" id="sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>
    <main class="main-content">
      <header class="topbar"><button class="topbar-button menu-toggle" id="menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false" aria-controls="sidebar"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button><div class="welcome-copy"><h1>MY APPOINTMENTS</h1><p>Welcome back, <?= $h($patientName) ?> 👋</p></div><div class="topbar-actions"><a class="topbar-button" href="messages.php" aria-label="<?= number_format($unreadMessages) ?> unread messages"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9m-8 12h4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg><?php if ($unreadMessages > 0): ?><span class="notification-count"><?= number_format($unreadMessages) ?></span><?php endif; ?></a><svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true" style="color:#607087"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg><time class="date-time" datetime="<?= date('c') ?>"><?= date('d M Y | h:i A') ?></time></div></header>
      <?php if ($flash): ?><div class="flash <?= $flashType === 'error' ? 'error' : '' ?>"><?= $h($flash) ?></div><?php endif; ?>
      <form class="search-row" method="get" role="search"><label class="search-box"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="11" cy="11" r="6" stroke="currentColor" stroke-width="2"/><path d="m16 16 4 4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><input type="search" name="q" value="<?= $h($search) ?>" placeholder="Search..." aria-label="Search appointments"><input type="hidden" name="status" value="<?= $h($selectedStatus) ?>"></label></form>
      <section class="summary-grid" aria-label="Appointment summary">
        <article class="summary-card"><span class="summary-icon blue"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18m-12 4h2m4 0h2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-info"><h2>Upcoming</h2><div class="summary-value"><?= number_format($counts['upcoming']) ?></div></div></article>
        <article class="summary-card"><span class="summary-icon green"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="m8 12 3 3 5-6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="summary-info"><h2>Completed</h2><div class="summary-value"><?= number_format($counts['completed']) ?></div></div></article>
        <article class="summary-card"><span class="summary-icon red"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18m-5 4-4 4m0-4 4 4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-info"><h2>Cancelled</h2><div class="summary-value"><?= number_format($counts['cancelled']) ?></div></div></article>
        <article class="summary-card"><span class="summary-icon gray"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 5h16v12H9l-5 4V5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 10h8m-8 4h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-info"><h2>Total</h2><div class="summary-value"><?= number_format($counts['total']) ?></div></div></article>
      </section>
      <div class="filter-row">
        <nav class="filter-tabs" aria-label="Filter appointments"><?php foreach (['all'=>'All','upcoming'=>'Upcoming','completed'=>'Completed','cancelled'=>'Cancelled'] as $status=>$label): ?><a class="<?= $selectedStatus === $status ? 'active' : '' ?>" href="<?= $h($filterUrl($status)) ?>" <?= $selectedStatus === $status ? 'aria-current="page"' : '' ?>><?= $h($label) ?></a><?php endforeach; ?></nav>
        <button class="primary-button" type="button" data-open-create><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>Book New Appointment</button>
      </div>
      <div class="content-grid">
        <section class="appointment-list" aria-label="Appointments">
          <?php if (!$appointments): ?>
            <div class="empty-state"><?= $search !== '' ? 'No appointments match your search.' : 'No appointments found.' ?></div>
          <?php else: foreach ($appointments as $appointment): $status = strtolower((string)$appointment['status']); $isUpcoming = in_array($status,['scheduled','confirmed','checked_in'],true); $iconClass = $status === 'completed' ? 'completed' : ($status === 'cancelled' ? 'cancelled' : ''); $statusLabel = $status === 'checked_in' ? 'Confirmed' : ucfirst(str_replace('_',' ', $status)); ?>
            <article class="appointment-card">
              <span class="appointment-icon <?= $iconClass ?>" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18m-12 4h2m4 0h2m-8 4h2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span>
              <div class="appointment-main">
                <div class="appointment-date-line"><time class="appointment-date" datetime="<?= $h(date('c',strtotime($appointment['scheduled_at']))) ?>"><?= $h(date('d M Y',strtotime($appointment['scheduled_at']))) ?></time><time class="appointment-time" datetime="<?= $h(date('H:i',strtotime($appointment['scheduled_at']))) ?>"><?= $h(date('h:i A',strtotime($appointment['scheduled_at']))) ?></time></div>
                <div class="appointment-title"><strong><?= $h(preg_replace('/^Dr\.\s*/i','Dr. ',(string)$appointment['doctor_name'])) ?></strong><span><?= $h($appointment['reason'] ?: 'General Consultation') ?></span></div>
                <?php if ($appointment['department_name']): ?><p class="appointment-reason"><?= $h($appointment['department_name']) ?></p><?php endif; ?>
              </div>
              <div class="card-actions">
                <span class="status-pill <?= $h($iconClass ?: ($isUpcoming?'scheduled':'completed')) ?>"><?= $h($statusLabel) ?></span>
                <?php if ($isUpcoming): ?>
                  <button class="outline-button" type="button" data-reschedule="<?= (int)$appointment['id'] ?>" data-scheduled="<?= $h(date('Y-m-d\TH:i',strtotime($appointment['scheduled_at']))) ?>"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18m-9 4h6m-3-3v6" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>Reschedule</button>
                  <form method="post" style="display:inline"><input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>"><input type="hidden" name="action" value="cancel"><input type="hidden" name="appointment_id" value="<?= (int)$appointment['id'] ?>"><button class="outline-button danger" type="submit" onclick="return confirm('Cancel this appointment?')"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="2" stroke-linecap="round" transform="rotate(45 12 12)"/></svg>Cancel</button></form>
                <?php elseif ($status === 'completed'): ?>
                  <button class="outline-button details" type="button" data-details="<?= $h(json_encode(['doctor'=>$appointment['doctor_name'],'reason'=>$appointment['reason'],'date'=>date('d M Y h:i A',strtotime($appointment['scheduled_at']))])) ?>">View Details</button>
                <?php endif; ?>
              </div>
            </article>
          <?php endforeach; endif; ?>
        </section>
        <aside class="calendar-panel" aria-label="Appointment calendar">
          <header class="calendar-header"><a href="<?= $h($monthUrl($calendarMonth->modify('-1 month')->format('Y-m'))) ?>" aria-label="Previous month"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m15 18-6-6 6-6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></a><h2><?= $h($calendarMonth->format('F Y')) ?></h2><a href="<?= $h($monthUrl($calendarMonth->modify('+1 month')->format('Y-m'))) ?>" aria-label="Next month"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m9 18 6-6-6-6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></a></header>
          <div class="calendar-grid">
            <?php foreach (['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $weekday): ?><div class="weekday"><?= $weekday ?></div><?php endforeach; ?>
            <?php $firstDay = (int)$calendarMonth->format('N'); for ($i=1;$i<$firstDay;$i++): ?><span class="calendar-day empty"></span><?php endfor; ?>
            <?php $daysInMonth=(int)$calendarMonth->format('t'); for ($day=1;$day<=$daysInMonth;$day++): $date=$calendarMonth->format('Y-m').'-'.str_pad((string)$day,2,'0',STR_PAD_LEFT); $hasAppointment=in_array($date,$appointmentDates,true); ?><div class="calendar-day <?= $hasAppointment?'appointment':'' ?>"><span><?= $day ?></span></div><?php endfor; ?>
          </div>
          <div class="calendar-legend"><i></i> Appointment</div>
        </aside>
      </div>
      <footer class="footer">© <?= date('Y') ?> Hospital Management System. All rights reserved.</footer>
    </main>
  </div>

  <dialog id="appointment-modal"><header class="modal-header"><h2 id="appointment-modal-title">Book New Appointment</h2><button class="modal-close" type="button" data-close-modal aria-label="Close">×</button></header>
    <form class="appointment-form" method="post"><input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>"><input type="hidden" name="action" id="appointment-action" value="create"><input type="hidden" name="appointment_id" id="appointment-id" value="">
      <div class="form-row"><div class="field"><label for="doctor_id">Doctor</label><select name="doctor_id" id="doctor_id"><option value="">Not assigned</option><?php foreach ($doctors as $doctor): ?><option value="<?= (int)$doctor['id'] ?>"><?= $h('Dr. '.preg_replace('/^Dr\.\s*/i','',(string)$doctor['full_name'])) ?></option><?php endforeach; ?></select></div><div class="field"><label for="department_id">Department</label><select name="department_id" id="department_id"><option value="">Select department</option><?php foreach ($departments as $department): ?><option value="<?= (int)$department['id'] ?>"><?= $h($department['name']) ?></option><?php endforeach; ?></select></div></div>
      <div class="field"><label for="scheduled_at">Date and time</label><input type="datetime-local" name="scheduled_at" id="scheduled_at" required></div><div class="field"><label for="reason">Reason</label><textarea name="reason" id="reason" placeholder="Reason for the appointment"></textarea></div>
      <div class="modal-actions"><button class="secondary-button" type="button" data-close-modal>Cancel</button><button class="primary-button" type="submit" id="appointment-submit">Book Appointment</button></div>
    </form>
  </dialog>
  <dialog id="details-modal"><header class="modal-header"><h2>Appointment Details</h2><button class="modal-close" type="button" data-close-details aria-label="Close">×</button></header><div class="appointment-form" id="details-content"></div></dialog>
  <script src="messages-nav.js"></script>
  <script>
    const sidebar=document.getElementById('sidebar'),menuToggle=document.getElementById('menu-toggle'),backdrop=document.getElementById('sidebar-backdrop');
    menuToggle?.addEventListener('click',()=>{const open=sidebar.classList.toggle('open');menuToggle.setAttribute('aria-expanded',String(open));backdrop.hidden=!open});
    backdrop?.addEventListener('click',()=>{sidebar.classList.remove('open');menuToggle?.setAttribute('aria-expanded','false');backdrop.hidden=true});
    const modal=document.getElementById('appointment-modal'),detailsModal=document.getElementById('details-modal');
    document.querySelector('[data-open-create]')?.addEventListener('click',()=>{document.getElementById('appointment-modal-title').textContent='Book New Appointment';document.getElementById('appointment-action').value='create';document.getElementById('appointment-id').value='';document.getElementById('appointment-submit').textContent='Book Appointment';modal.showModal()});
    document.querySelectorAll('[data-reschedule]').forEach(button=>button.addEventListener('click',()=>{document.getElementById('appointment-modal-title').textContent='Reschedule Appointment';document.getElementById('appointment-action').value='reschedule';document.getElementById('appointment-id').value=button.dataset.reschedule;document.getElementById('scheduled_at').value=button.dataset.scheduled;document.getElementById('appointment-submit').textContent='Reschedule Appointment';modal.showModal()}));
    document.querySelectorAll('[data-close-modal]').forEach(button=>button.addEventListener('click',()=>modal.close()));
    document.querySelectorAll('[data-close-details]').forEach(button=>button.addEventListener('click',()=>detailsModal.close()));
    document.querySelectorAll('[data-details]').forEach(button=>button.addEventListener('click',()=>{const data=JSON.parse(button.dataset.details);document.getElementById('details-content').innerHTML='<div class="field"><strong>'+data.doctor+'</strong></div><div class="field"><span>'+data.reason+'</span></div><div class="field"><span>'+data.date+'</span></div>';detailsModal.showModal()}));
  </script>
</body>
</html>
