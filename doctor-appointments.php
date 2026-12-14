<?php
session_start();
require_once __DIR__ . '/db.php';
if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'doctor') {
    header('Location: index.html');
    exit;
}
$doctorName = $_SESSION['user_name'] ?? 'Doctor';
$initials = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $doctorName), 0, 2)) ?: 'DR';
$dateInput = is_string($_GET['date'] ?? null) ? $_GET['date'] : '';
$date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateInput)
    && checkdate((int)substr($dateInput, 5, 2), (int)substr($dateInput, 8, 2), (int)substr($dateInput, 0, 4))
    ? $dateInput
    : date('Y-m-d');
$search = trim($_GET['q'] ?? '');
$statusFilter = trim($_GET['status'] ?? 'All');
$validStatuses = ['All', 'Scheduled', 'Completed', 'Cancelled'];
if (!in_array($statusFilter, $validStatuses, true)) $statusFilter = 'All';
$message = $_SESSION['doctor_appointments_flash'] ?? '';
unset($_SESSION['doctor_appointments_flash']);

$appointmentColumns = [];
foreach ($pdo->query('SHOW COLUMNS FROM appointments')->fetchAll() as $column) {
    $appointmentColumns[$column['Field']] = true;
}
$patientColumns = [];
foreach ($pdo->query('SHOW COLUMNS FROM patients')->fetchAll() as $column) {
    $patientColumns[$column['Field']] = true;
}
$patientJoin = isset($appointmentColumns['patient_id']) && isset($patientColumns['full_name'])
    ? ' LEFT JOIN patients p ON p.id = a.patient_id'
    : '';
if (isset($appointmentColumns['patient_id']) && isset($patientColumns['full_name'])) {
    $patientNameExpression = isset($appointmentColumns['patient_name'])
        ? "COALESCE(NULLIF(p.full_name, ''), NULLIF(a.patient_name, ''), 'Unknown patient')"
        : "COALESCE(NULLIF(p.full_name, ''), 'Unknown patient')";
} elseif (isset($appointmentColumns['patient_name'])) {
    $patientNameExpression = "COALESCE(NULLIF(a.patient_name, ''), 'Unknown patient')";
} else {
    $patientNameExpression = "'Unknown patient'";
}
$reasonExpressions = [];
if (isset($appointmentColumns['reason'])) $reasonExpressions[] = "NULLIF(a.reason, '')";
if (isset($appointmentColumns['notes'])) $reasonExpressions[] = "NULLIF(a.notes, '')";
$appointmentReasonExpression = $reasonExpressions
    ? 'COALESCE(' . implode(', ', $reasonExpressions) . ", 'General consultation')"
    : "'General consultation'";
$doctorStaffId = 0;
$doctorWhere = 'a.doctor_name = ?';
$doctorParams = [$doctorName];
if (isset($appointmentColumns['doctor_id'])) {
    $staffStmt = $pdo->prepare('SELECT id FROM staff WHERE user_id = ?');
    $staffStmt->execute([(int)$_SESSION['user_id']]);
    $doctorStaffId = (int)$staffStmt->fetchColumn();
    $doctorWhere = $doctorStaffId > 0 ? 'a.doctor_id = ?' : '1 = 0';
    $doctorParams = $doctorStaffId > 0 ? [$doctorStaffId] : [];
}
$patientOptions = $pdo->query('SELECT id, full_name FROM patients ORDER BY full_name')->fetchAll();
if (empty($_SESSION['doctor_appointments_csrf'])) {
    $_SESSION['doctor_appointments_csrf'] = bin2hex(random_bytes(32));
}

$appointmentFormOpen = false;
$appointmentFormValues = ['patient_id' => '', 'date' => $date, 'time' => '', 'reason' => ''];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['doctor_appointments_csrf'], $token)) {
        http_response_code(400);
        $message = 'Your session expired. Reload the page and try again.';
    } elseif (($_POST['action'] ?? '') === 'create_appointment') {
        $appointmentFormOpen = true;
        $patientId = is_string($_POST['patient_id'] ?? null) ? filter_var($_POST['patient_id'], FILTER_VALIDATE_INT) : false;
        $appointmentFormValues = [
            'patient_id' => $patientId === false ? '' : (string)$patientId,
            'date' => is_string($_POST['date'] ?? null) ? trim($_POST['date']) : '',
            'time' => is_string($_POST['time'] ?? null) ? trim($_POST['time']) : '',
            'reason' => is_string($_POST['reason'] ?? null) ? trim($_POST['reason']) : ''
        ];
        $validDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $appointmentFormValues['date'])
            && checkdate((int)substr($appointmentFormValues['date'], 5, 2), (int)substr($appointmentFormValues['date'], 8, 2), (int)substr($appointmentFormValues['date'], 0, 4));
        $patientStmt = $pdo->prepare('SELECT id, full_name FROM patients WHERE id = ?');
        $patientStmt->execute([$patientId ?: 0]);
        $selectedPatient = $patientStmt->fetch();
        if (!is_int($patientId) || $patientId < 1 || !$selectedPatient || !$validDate
            || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $appointmentFormValues['time'])
            || strlen($appointmentFormValues['reason']) > 255) {
            $message = 'Check the patient, date, time, and appointment reason.';
        } elseif (!isset($appointmentColumns['patient_id']) && !isset($appointmentColumns['patient_name'])) {
            $message = 'Appointments cannot be created because the patient link is not configured.';
        } else {
            $insertColumns = [];
            $insertValues = [];
            if (isset($appointmentColumns['patient_id'])) {
                $insertColumns[] = 'patient_id';
                $insertValues[] = (int)$selectedPatient['id'];
            }
            if (isset($appointmentColumns['patient_name'])) {
                $insertColumns[] = 'patient_name';
                $insertValues[] = $selectedPatient['full_name'];
            }
            if (isset($appointmentColumns['doctor_name'])) {
                $insertColumns[] = 'doctor_name';
                $insertValues[] = $doctorName;
            }
            if (isset($appointmentColumns['doctor_id'])) {
                if ($doctorStaffId < 1) {
                    $message = 'Your doctor staff profile is not configured.';
                } else {
                    $insertColumns[] = 'doctor_id';
                    $insertValues[] = $doctorStaffId;
                }
            }
            if ($message === '') {
                if (isset($appointmentColumns['scheduled_at'])) {
                    $insertColumns[] = 'scheduled_at';
                    $insertValues[] = $appointmentFormValues['date'] . ' ' . $appointmentFormValues['time'] . ':00';
                } else {
                    $insertColumns[] = 'appointment_date';
                    $insertValues[] = $appointmentFormValues['date'];
                    $insertColumns[] = 'appointment_time';
                    $insertValues[] = $appointmentFormValues['time'] . ':00';
                }
                if (isset($appointmentColumns['duration_minutes'])) {
                    $insertColumns[] = 'duration_minutes';
                    $insertValues[] = 30;
                }
                if (isset($appointmentColumns['reason'])) {
                    $insertColumns[] = 'reason';
                    $insertValues[] = $appointmentFormValues['reason'] !== '' ? $appointmentFormValues['reason'] : null;
                } elseif (isset($appointmentColumns['notes'])) {
                    $insertColumns[] = 'notes';
                    $insertValues[] = $appointmentFormValues['reason'] !== '' ? $appointmentFormValues['reason'] : null;
                }
                if (isset($appointmentColumns['status'])) {
                    $insertColumns[] = 'status';
                    $insertValues[] = 'scheduled';
                }
                if (isset($appointmentColumns['created_by'])) {
                    $insertColumns[] = 'created_by';
                    $insertValues[] = (int)$_SESSION['user_id'];
                }
                $placeholders = implode(', ', array_fill(0, count($insertColumns), '?'));
                $stmt = $pdo->prepare(
                    'INSERT INTO appointments (`' . implode('`, `', $insertColumns) . '`) VALUES (' . $placeholders . ')'
                );
                $stmt->execute($insertValues);
                $_SESSION['doctor_appointments_flash'] = 'Appointment added successfully.';
                header('Location: doctor-appointments.php?date=' . urlencode($appointmentFormValues['date']));
                exit;
            }
        }
    } else {
        $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        $newDate = is_string($_POST['date'] ?? null) ? trim($_POST['date']) : '';
        $newTime = is_string($_POST['time'] ?? null) ? trim($_POST['time']) : '';
        $validDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $newDate)
            && checkdate((int)substr($newDate, 5, 2), (int)substr($newDate, 8, 2), (int)substr($newDate, 0, 4));
        if (is_int($id) && $id > 0 && $validDate && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $newTime)) {
            $existsStmt = $pdo->prepare('SELECT COUNT(*) FROM appointments a WHERE a.id = ? AND ' . $doctorWhere);
            $existsStmt->execute(array_merge([$id], $doctorParams));
            if ((int)$existsStmt->fetchColumn() === 0) {
                $message = 'Appointment was not found or is no longer available.';
            } elseif (isset($appointmentColumns['scheduled_at'])) {
                $stmt = $pdo->prepare('UPDATE appointments a SET scheduled_at = ?, status = ? WHERE a.id = ? AND ' . $doctorWhere);
                $stmt->execute([$newDate . ' ' . $newTime . ':00', 'scheduled', $id, ...$doctorParams]);
                $_SESSION['doctor_appointments_flash'] = 'Appointment rescheduled successfully.';
                header('Location: doctor-appointments.php?date=' . urlencode($newDate));
                exit;
            } else {
                $stmt = $pdo->prepare('UPDATE appointments a SET appointment_date = ?, appointment_time = ?, status = ? WHERE a.id = ? AND ' . $doctorWhere);
                $stmt->execute([$newDate, $newTime . ':00', 'scheduled', $id, ...$doctorParams]);
                $_SESSION['doctor_appointments_flash'] = 'Appointment rescheduled successfully.';
                header('Location: doctor-appointments.php?date=' . urlencode($newDate));
                exit;
            }
        } else {
            $message = 'Please choose a valid appointment, date, and time.';
        }
    }
}

$today = date('Y-m-d');
$appointmentDateExpr = isset($appointmentColumns['scheduled_at']) ? 'DATE(a.scheduled_at)' : 'a.appointment_date';
$appointmentTimeExpr = isset($appointmentColumns['scheduled_at']) ? 'TIME(a.scheduled_at)' : 'a.appointment_time';
$stmt = $pdo->prepare('SELECT COUNT(*) FROM appointments a WHERE ' . $doctorWhere . ' AND ' . $appointmentDateExpr . ' = CURDATE()');
$stmt->execute($doctorParams); $todayCount = (int)$stmt->fetchColumn();
$stmt = $pdo->prepare('SELECT COUNT(*) FROM appointments a WHERE ' . $doctorWhere . ' AND ' . $appointmentDateExpr . ' > CURDATE()');
$stmt->execute($doctorParams); $upcomingCount = (int)$stmt->fetchColumn();
$stmt = $pdo->prepare("SELECT COUNT(*) FROM appointments a WHERE " . $doctorWhere . " AND LOWER(a.status)='completed'");
$stmt->execute($doctorParams); $completedCount = (int)$stmt->fetchColumn();
$stmt = $pdo->prepare("SELECT COUNT(*) FROM appointments a WHERE " . $doctorWhere . " AND LOWER(a.status) IN ('cancelled','canceled')");
$stmt->execute($doctorParams); $cancelledCount = (int)$stmt->fetchColumn();

$where = 'WHERE ' . $doctorWhere . ' AND ' . $appointmentDateExpr . ' = ?';
$params = array_merge($doctorParams, [$date]);
if ($search !== '') {
    $searchFields = [$patientNameExpression];
    if (isset($appointmentColumns['reason'])) {
        $searchFields[] = 'a.reason';
    }
    if (isset($appointmentColumns['notes'])) {
        $searchFields[] = 'a.notes';
    }
    $searchFields[] = 'CAST(a.id AS CHAR)';
    $where .= ' AND (' . implode(' LIKE ? OR ', $searchFields) . ' LIKE ?)';
    $params = array_merge($params, array_fill(0, count($searchFields), '%' . $search . '%'));
}
$statusCountStmt = $pdo->prepare(
    "SELECT COUNT(*) AS all_count,
            SUM(CASE WHEN LOWER(a.status) = 'scheduled' THEN 1 ELSE 0 END) AS scheduled_count,
            SUM(CASE WHEN LOWER(a.status) = 'completed' THEN 1 ELSE 0 END) AS completed_count,
            SUM(CASE WHEN LOWER(a.status) IN ('cancelled', 'canceled') THEN 1 ELSE 0 END) AS cancelled_count
     FROM appointments a " . $patientJoin . ' ' . $where
);
$statusCountStmt->execute($params);
$statusCountRow = $statusCountStmt->fetch();
$statusCounts = [
    'All' => (int)$statusCountRow['all_count'],
    'Scheduled' => (int)$statusCountRow['scheduled_count'],
    'Completed' => (int)$statusCountRow['completed_count'],
    'Cancelled' => (int)$statusCountRow['cancelled_count']
];
if ($statusFilter !== 'All') {
    if ($statusFilter === 'Cancelled') {
        $where .= " AND LOWER(a.status) IN ('cancelled', 'canceled')";
    } else {
        $where .= " AND LOWER(a.status) = ?";
        $params[] = strtolower($statusFilter);
    }
}
$stmt = $pdo->prepare('SELECT a.*, ' . $patientNameExpression . ' AS patient_name, ' . $appointmentReasonExpression .
    ' AS appointment_reason, ' . $appointmentDateExpr . ' AS appointment_date_display, ' .
    $appointmentTimeExpr . ' AS appointment_time_display FROM appointments a ' . $patientJoin . ' ' . $where .
    ' ORDER BY ' . $appointmentTimeExpr . ', a.id');
$stmt->execute($params);
$appointments = $stmt->fetchAll();

$weekStart = new DateTimeImmutable($date);
$weekday = (int)$weekStart->format('N');
$weekStart = $weekStart->modify('-' . ($weekday - 1) . ' days');
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Appointments | HMS Hospital</title><link rel="stylesheet" href="doctor-pages.css"></head>
<body><div class="app-shell">
<aside class="sidebar" id="sidebar"><a class="brand" href="doctor dashboard.php"><span class="brand-mark">+</span><span><span class="brand-name">HMS</span><span class="brand-caption">Hospital Management System</span></span></a><div class="profile"><div class="avatar"><?= htmlspecialchars($initials) ?></div><h2><?= htmlspecialchars($doctorName) ?></h2><p>Consultant Physician</p><span class="online">● Online</span></div><nav><ul class="nav-list">
<li><a class="nav-link" href="doctor dashboard.php">Dashboard</a></li><li><a class="nav-link" href="doctor-patients.php">My Patients</a></li><li><a class="nav-link active" href="doctor-appointments.php" aria-current="page">Appointments</a></li><li><a class="nav-link" href="doctor-schedule.php">Schedule</a></li><li><a class="nav-link" href="doctor-prescriptions.php">Prescriptions</a></li><li><a class="nav-link" href="doctor-lab-results.php">Lab Results</a></li><li><a class="nav-link" href="doctor-reports.php">Reports</a></li><li><a class="nav-link" href="messages.php">Messages</a></li>
</ul></nav><div class="sidebar-bottom"><div class="sidebar-divider"></div><a class="nav-link" href="logout.php">Logout</a></div></aside>
<button class="sidebar-backdrop" id="sidebar-backdrop" type="button" aria-label="Close navigation"></button>
<main class="main"><header class="topbar"><button class="top-button menu-toggle" id="menu-toggle">☰</button><div><h1>APPOINTMENTS</h1><p>Welcome back, Dr. <?= htmlspecialchars($doctorName) ?> 👋</p></div><div class="top-actions"><button class="top-button" aria-label="Notifications">♟<span></span></button><span class="top-date"><?= date('j M Y | h:i A') ?></span></div></header>
<?php if ($message): ?><div class="flash"><?= htmlspecialchars($message) ?></div><?php endif; ?>
<form class="toolbar" method="get"><label class="search"><svg viewBox="0 0 24 24" fill="none"><circle cx="11" cy="11" r="7" stroke="currentColor" stroke-width="2"/><path d="m20 20-4-4" stroke="currentColor" stroke-width="2"/></svg><input name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search appointments by patient, reason, or ID..."></label><input type="hidden" name="date" value="<?= htmlspecialchars($date) ?>"></form>
<section class="dashboard-card-grid" aria-label="Appointment summary">
<article class="dashboard-card"><span class="dashboard-card-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18m-12 5 2 2 4-4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="dashboard-card-copy"><h2>Today's Appointments</h2><div class="dashboard-card-value"><?= number_format($todayCount) ?></div><a class="dashboard-card-link" href="doctor-schedule.php">View schedule</a></div></article>
<article class="dashboard-card"><span class="dashboard-card-icon tone-blue"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="M12 7v5l3 2" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="dashboard-card-copy"><h2>Upcoming</h2><div class="dashboard-card-value"><?= number_format($upcomingCount) ?></div><a class="dashboard-card-link" href="doctor-appointments.php">View appointments</a></div></article>
<article class="dashboard-card"><span class="dashboard-card-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="m8 12 2.5 2.5L16 9" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="dashboard-card-copy"><h2>Completed</h2><div class="dashboard-card-value"><?= number_format($completedCount) ?></div><a class="dashboard-card-link" href="doctor-appointments.php">View appointments</a></div></article>
<article class="dashboard-card"><span class="dashboard-card-icon tone-red"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="m9 9 6 6m0-6-6 6" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="dashboard-card-copy"><h2>Cancelled</h2><div class="dashboard-card-value"><?= number_format($cancelledCount) ?></div><a class="dashboard-card-link" href="doctor-appointments.php">View appointments</a></div></article>
</section>
<section class="panel"><div class="panel-header"><h2><?= strtoupper(date('M Y', strtotime($date))) ?></h2><button class="button button-primary" type="button" id="add-appointment">＋ Add Appointment</button></div><div class="week-strip"><?php for($i=0;$i<7;$i++){ $day=$weekStart->modify("+$i days"); $dayKey=$day->format('Y-m-d'); ?><a class="day <?= $dayKey === $date ? 'today' : '' ?>" href="?date=<?= $dayKey ?>&status=<?= urlencode($statusFilter) ?>&q=<?= urlencode($search) ?>"><strong><?= $day->format('d') ?></strong><span><?= strtoupper($day->format('D')) ?></span><?= $dayKey === date('Y-m-d') ? '<small>TODAY</small>' : '' ?></a><?php } ?></div>
<div class="patient-filter-bar"><span class="filter-heading">Filter appointments</span><nav class="patient-filters" aria-label="Filter appointments by status"><?php foreach($validStatuses as $tab){ ?><a class="patient-filter <?= $statusFilter === $tab ? 'active' : '' ?>" href="?date=<?= urlencode($date) ?>&status=<?= urlencode($tab) ?>&q=<?= urlencode($search) ?>" <?= $statusFilter === $tab ? 'aria-current="page"' : '' ?>><span><?= htmlspecialchars($tab) ?></span><span class="filter-count"><?= number_format($statusCounts[$tab]) ?></span></a><?php } ?></nav></div>
<div class="panel-header" style="min-height:48px"><h2>APPOINTMENTS</h2><a class="panel-link" href="doctor-appointments.php">View all</a></div><div class="table-wrap"><table><thead><tr><th>Time</th><th>Patient</th><th>Reason</th><th>Status</th><th>Actions</th></tr></thead><tbody>
<?php if(!$appointments): ?><tr><td colspan="5" class="empty">No appointments found for this date.</td></tr><?php else: foreach($appointments as $a): $status=strtolower($a['status']); $cls=in_array($status,['scheduled','confirmed','pending','completed','cancelled'],true)?$status:'pending'; ?>
<tr><td><?= date('H:i', strtotime($a['appointment_time_display'])) ?></td><td><div class="patient-cell"><span class="avatar-small"><?= strtoupper(substr($a['patient_name'],0,1)) ?></span><?= htmlspecialchars($a['patient_name']) ?></div></td><td><?= htmlspecialchars($a['appointment_reason']) ?></td><td><span class="pill <?= htmlspecialchars($cls) ?>"><?= htmlspecialchars($a['status']) ?></span></td><td><button class="button" type="button" onclick="openReschedule(<?= (int)$a['id'] ?>,'<?= htmlspecialchars($a['appointment_date_display'],ENT_QUOTES) ?>','<?= htmlspecialchars(substr($a['appointment_time_display'],0,5),ENT_QUOTES) ?>')">Reschedule</button></td></tr><?php endforeach; endif; ?></tbody></table></div></section><footer class="footer">© <?= date('Y') ?> Hospital Management System. All rights reserved.</footer></main></div>
<div class="modal-backdrop <?= $appointmentFormOpen ? 'open' : '' ?>" id="add-modal"><form class="modal" method="post"><h2>Add Appointment</h2><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['doctor_appointments_csrf'], ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="create_appointment"><div class="form-grid"><label>Patient<select name="patient_id" required><option value="">Select patient</option><?php foreach($patientOptions as $patient): ?><option value="<?= (int)$patient['id'] ?>" <?= $appointmentFormValues['patient_id'] === (string)$patient['id'] ? 'selected' : '' ?>><?= htmlspecialchars($patient['full_name'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select><?php if(!$patientOptions): ?><small>No patients yet. <a href="doctor-patients.php">Add a patient first.</a></small><?php endif; ?></label><label>Date<input type="date" name="date" value="<?= htmlspecialchars($appointmentFormValues['date'], ENT_QUOTES, 'UTF-8') ?>" required></label><label>Time<input type="time" name="time" value="<?= htmlspecialchars($appointmentFormValues['time'], ENT_QUOTES, 'UTF-8') ?>" required></label><label>Reason<input name="reason" value="<?= htmlspecialchars($appointmentFormValues['reason'], ENT_QUOTES, 'UTF-8') ?>" maxlength="255" placeholder="General consultation"></label></div><div class="modal-actions"><button class="button" type="button" id="close-add-modal">Cancel</button><button class="button button-primary" type="submit">Save Appointment</button></div></form></div>
<div class="modal-backdrop" id="reschedule-modal"><form class="modal" method="post"><h2>Reschedule Appointment</h2><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['doctor_appointments_csrf'], ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="reschedule"><input type="hidden" name="id" id="appointment-id"><div class="form-grid"><label>New date<input type="date" name="date" id="appointment-date" required></label><label>New time<input type="time" name="time" id="appointment-time" required></label></div><div class="modal-actions"><button class="button" type="button" onclick="closeModal()">Cancel</button><button class="button button-primary" type="submit">Save changes</button></div></form></div>
<script>const sidebar=document.getElementById('sidebar'),backdrop=document.getElementById('sidebar-backdrop');document.getElementById('menu-toggle').onclick=()=>{sidebar.classList.add('open');backdrop.classList.add('open')};backdrop.onclick=()=>{sidebar.classList.remove('open');backdrop.classList.remove('open')};const addModal=document.getElementById('add-modal'),rescheduleModal=document.getElementById('reschedule-modal');document.getElementById('add-appointment').onclick=()=>addModal.classList.add('open');document.getElementById('close-add-modal').onclick=()=>addModal.classList.remove('open');function openReschedule(id,date,time){document.getElementById('appointment-id').value=id;document.getElementById('appointment-date').value=date;document.getElementById('appointment-time').value=time;rescheduleModal.classList.add('open')}function closeModal(){rescheduleModal.classList.remove('open')}</script></body></html>
