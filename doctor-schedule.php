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
$selectedDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateInput)
    && checkdate((int)substr($dateInput, 5, 2), (int)substr($dateInput, 8, 2), (int)substr($dateInput, 0, 4))
    ? $dateInput
    : date('Y-m-d');
$search = trim($_GET['q'] ?? '');
$message = $_SESSION['doctor_schedule_flash'] ?? '';
unset($_SESSION['doctor_schedule_flash']);
$appointmentColumns = [];
foreach ($pdo->query('SHOW COLUMNS FROM appointments')->fetchAll() as $column) {
    $appointmentColumns[$column['Field']] = true;
}
$patientColumns = [];
foreach ($pdo->query('SHOW COLUMNS FROM patients')->fetchAll() as $column) {
    $patientColumns[$column['Field']] = true;
}
$patientJoin = '';
if (isset($appointmentColumns['patient_id'])) {
    $patientJoin = ' LEFT JOIN patients p ON p.id = a.patient_id';
    if (isset($patientColumns['full_name']) && isset($appointmentColumns['patient_name'])) {
        $patientNameExpression = "COALESCE(NULLIF(p.full_name, ''), NULLIF(a.patient_name, ''), 'Unknown patient')";
    } elseif (isset($patientColumns['full_name'])) {
        $patientNameExpression = "COALESCE(NULLIF(p.full_name, ''), 'Unknown patient')";
    } elseif (isset($appointmentColumns['patient_name'])) {
        $patientNameExpression = "COALESCE(NULLIF(a.patient_name, ''), 'Unknown patient')";
    } else {
        $patientNameExpression = "COALESCE(CAST(a.patient_id AS CHAR), 'Unknown patient')";
    }
} else {
    $patientNameExpression = isset($appointmentColumns['patient_name'])
        ? "COALESCE(NULLIF(a.patient_name, ''), 'Unknown patient')"
        : "'Unknown patient'";
}
$reasonExpressions = [];
if (isset($appointmentColumns['reason'])) {
    $reasonExpressions[] = "NULLIF(a.reason, '')";
}
if (isset($appointmentColumns['notes'])) {
    $reasonExpressions[] = "NULLIF(a.notes, '')";
}
$reasonExpression = $reasonExpressions
    ? 'COALESCE(' . implode(', ', $reasonExpressions) . ", 'General consultation')"
    : "'General consultation'";
$doctorScope = 'a.doctor_name = ?';
$doctorScopeParams = [$doctorName];
$doctorStaffId = 0;
if (isset($appointmentColumns['doctor_id'])) {
    $staffStmt = $pdo->prepare('SELECT id FROM staff WHERE user_id = ?');
    $staffStmt->execute([(int)$_SESSION['user_id']]);
    $doctorStaffId = (int)$staffStmt->fetchColumn();
    $doctorScope = $doctorStaffId > 0 ? 'a.doctor_id = ?' : '1 = 0';
    $doctorScopeParams = $doctorStaffId > 0 ? [$doctorStaffId] : [];
}
$appointmentDateExpr = isset($appointmentColumns['scheduled_at']) ? 'DATE(a.scheduled_at)' : 'a.appointment_date';
$appointmentTimeExpr = isset($appointmentColumns['scheduled_at']) ? 'TIME(a.scheduled_at)' : 'a.appointment_time';
if (empty($_SESSION['doctor_schedule_csrf'])) {
    $_SESSION['doctor_schedule_csrf'] = bin2hex(random_bytes(32));
}

$formPatientId = 0;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_slot') {
    $token = $_POST['csrf_token'] ?? '';
    $patientId = filter_var($_POST['patient_id'] ?? '', FILTER_VALIDATE_INT);
    $formPatientId = is_int($patientId) && $patientId > 0 ? $patientId : 0;
    $appointmentDate = trim($_POST['appointment_date'] ?? '');
    $appointmentTime = trim($_POST['appointment_time'] ?? '');
    $reason = trim($_POST['reason'] ?? '');
    $patientStmt = $pdo->prepare('SELECT id, full_name FROM patients WHERE id = ?');
    $patientStmt->execute([$formPatientId]);
    $selectedPatient = $patientStmt->fetch();
    $validAppointmentDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $appointmentDate)
        && checkdate((int)substr($appointmentDate, 5, 2), (int)substr($appointmentDate, 8, 2), (int)substr($appointmentDate, 0, 4));
    if (!is_string($token) || !hash_equals($_SESSION['doctor_schedule_csrf'], $token)) {
        http_response_code(400);
        $message = 'Your session expired. Reload the page and try again.';
    } elseif (!$selectedPatient || !$validAppointmentDate || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $appointmentTime)
        || $appointmentTime < '08:00' || $appointmentTime > '17:00' || strlen($reason) > 255) {
        $message = 'Please provide a patient, date, and time.';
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
                throw new RuntimeException('Your doctor staff profile is not configured.');
            }
            $insertColumns[] = 'doctor_id';
            $insertValues[] = $doctorStaffId;
        }
        if (isset($appointmentColumns['scheduled_at'])) {
            $insertColumns[] = 'scheduled_at';
            $insertValues[] = $appointmentDate . ' ' . $appointmentTime . ':00';
        } else {
            $insertColumns[] = 'appointment_date';
            $insertValues[] = $appointmentDate;
            $insertColumns[] = 'appointment_time';
            $insertValues[] = $appointmentTime . ':00';
        }
        if (isset($appointmentColumns['duration_minutes'])) {
            $insertColumns[] = 'duration_minutes';
            $insertValues[] = 30;
        }
        if (isset($appointmentColumns['reason'])) {
            $insertColumns[] = 'reason';
            $insertValues[] = $reason !== '' ? $reason : null;
        } elseif (isset($appointmentColumns['notes'])) {
            $insertColumns[] = 'notes';
            $insertValues[] = $reason !== '' ? $reason : null;
        }
        if (isset($appointmentColumns['status'])) {
            $insertColumns[] = 'status';
            $insertValues[] = 'scheduled';
        }
        if (isset($appointmentColumns['created_by'])) {
            $insertColumns[] = 'created_by';
            $insertValues[] = (int)$_SESSION['user_id'];
        }
        $placeholders = implode(',', array_fill(0, count($insertColumns), '?'));
        $stmt = $pdo->prepare('INSERT INTO appointments (' . implode(',', $insertColumns) . ') VALUES (' . $placeholders . ')');
        $stmt->execute($insertValues);
        $_SESSION['doctor_schedule_flash'] = 'New appointment slot added successfully.';
        header('Location: doctor-schedule.php?date=' . urlencode($appointmentDate));
        exit;
    }
}

$stmt = $pdo->prepare("SELECT id,full_name FROM patients ORDER BY full_name");
$stmt->execute();
$patientOptions = $stmt->fetchAll();
$where = 'WHERE ' . $doctorScope . ' AND ' . $appointmentDateExpr . '=?';
$params = array_merge($doctorScopeParams, [$selectedDate]);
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
$stmt = $pdo->prepare('SELECT a.*, ' . $patientNameExpression . ' AS patient_name, ' .
    $reasonExpression . ' AS appointment_reason, ' . $appointmentDateExpr . ' AS appointment_date_display, ' .
    $appointmentTimeExpr . ' AS appointment_time_display FROM appointments a ' . $patientJoin . ' ' . $where .
    ' ORDER BY ' . $appointmentTimeExpr . ', a.id');
$stmt->execute($params);
$appointments = $stmt->fetchAll();
$selected = new DateTimeImmutable($selectedDate);
$weekStart = $selected->modify('-' . ((int)$selected->format('N') - 1) . ' days');
$colors = ['#65b78d','#629bd2','#d8a45c','#9276c9','#db747c','#67a8a2','#8b9bc5'];
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Schedule | HMS Hospital</title><link rel="stylesheet" href="doctor-pages.css"></head>
<body><div class="app-shell"><aside class="sidebar" id="sidebar"><a class="brand" href="doctor dashboard.php"><span class="brand-mark">+</span><span><span class="brand-name">HMS</span><span class="brand-caption">Hospital Management System</span></span></a><div class="profile"><div class="avatar"><?= htmlspecialchars($initials) ?></div><h2><?= htmlspecialchars($doctorName) ?></h2><p>Consultant Physician</p><span class="online">● Online</span></div><nav><ul class="nav-list"><li><a class="nav-link" href="doctor dashboard.php">Dashboard</a></li><li><a class="nav-link" href="doctor-patients.php">My Patients</a></li><li><a class="nav-link" href="doctor-appointments.php">Appointments</a></li><li><a class="nav-link active" href="doctor-schedule.php" aria-current="page">Schedule</a></li><li><a class="nav-link" href="doctor-prescriptions.php">Prescriptions</a></li><li><a class="nav-link" href="doctor-lab-results.php">Lab Results</a></li><li><a class="nav-link" href="doctor-reports.php">Reports</a></li><li><a class="nav-link" href="messages.php">Messages</a></li></ul></nav><div class="sidebar-bottom"><div class="sidebar-divider"></div><a class="nav-link" href="logout.php">Logout</a></div></aside><button class="sidebar-backdrop" id="sidebar-backdrop"></button>
<main class="main"><header class="topbar"><button class="top-button menu-toggle" id="menu-toggle">☰</button><div><h1>SCHEDULE</h1><p>Welcome back, Dr. <?= htmlspecialchars($doctorName) ?> 👋</p></div><div class="top-actions"><span class="top-date"><?= date('j M Y | h:i A') ?></span></div></header>
<?php if($message): ?><div class="flash"><?= htmlspecialchars($message) ?></div><?php endif; ?>
<form class="toolbar" method="get"><label class="search"><svg viewBox="0 0 24 24" fill="none"><circle cx="11" cy="11" r="7" stroke="currentColor" stroke-width="2"/><path d="m20 20-4-4" stroke="currentColor" stroke-width="2"/></svg><input name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search appointments by patient, reason, or ID..."></label><input type="hidden" name="date" value="<?= htmlspecialchars($selectedDate) ?>"></form>
<div class="schedule-grid"><section><article class="panel calendar-panel"><div class="panel-header"><h2>Weekly Calendar<br><small><?= strtoupper($selected->format('F Y')) ?></small></h2></div><div class="week-calendar"><?php for($i=0;$i<7;$i++){ $day=$weekStart->modify("+$i days"); $key=$day->format('Y-m-d'); ?><a class="day <?= $key === $selectedDate ? 'today' : '' ?>" href="?date=<?= $key ?>&q=<?= urlencode($search) ?>"><strong><?= $day->format('d') ?></strong><span><?= strtoupper($day->format('D')) ?></span><?= $key === date('Y-m-d') ? '<small>TODAY</small>' : '' ?></a><?php } ?></div></article>
<article class="panel" style="margin-top:14px"><div class="panel-header"><h2>Schedule — <?= $selected->format('j M Y') ?> (<?= strtoupper($selected->format('D')) ?>)</h2></div><div class="availability-grid"><div class="time-column"><?php for($hour=8;$hour<=17;$hour++){ ?><div class="time-cell"><?= sprintf('%02d:00',$hour) ?></div><?php } ?></div><div class="timeline-column"><?php for($hour=8;$hour<=17;$hour++){ ?><div class="slot-row"></div><?php } ?><?php foreach($appointments as $index=>$a){ $hour=(int)substr($a['appointment_time_display'],0,2); $minute=(int)substr($a['appointment_time_display'],3,2); $top=(($hour-8)*54)+($minute/60*54)+5; $color=$colors[$index%count($colors)]; ?><div class="schedule-block" style="top:<?= round($top,1) ?>px;background:<?= $color ?>"><strong><?= substr($a['appointment_time_display'],0,5) ?> • <?= htmlspecialchars($a['patient_name']) ?></strong><span><?= htmlspecialchars($a['appointment_reason']) ?></span></div><?php } ?></div></div></article></section>
<aside><article class="panel side-card"><h3>Today's Schedule</h3><div class="availability-row"><span>Availability</span><span class="availability-pill">Available</span></div><button class="add-slot" type="button" id="add-slot" style="margin-top:14px">＋ Add New Slot</button></article><article class="panel side-card"><h3>Working Hours</h3><div class="working-hours"><strong>🕘 08:00 – 17:00</strong><small>Today: <?= count($appointments) ?> appointment<?= count($appointments)===1?'':'s' ?></small></div></article></aside></div><footer class="footer">© <?= date('Y') ?> Hospital Management System. All rights reserved.</footer></main></div>
<div class="modal-backdrop" id="modal"><form class="modal" method="post"><h2>Add Appointment Slot</h2><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['doctor_schedule_csrf']) ?>"><input type="hidden" name="action" value="add_slot"><div class="form-grid"><label>Patient<select name="patient_id" required><option value="">Select patient</option><?php foreach($patientOptions as $patient): ?><option value="<?= (int)$patient['id'] ?>" <?= $formPatientId === (int)$patient['id'] ? 'selected' : '' ?>><?= htmlspecialchars($patient['full_name']) ?></option><?php endforeach; ?></select></label><label>Date<input type="date" name="appointment_date" value="<?= htmlspecialchars($selectedDate) ?>" required></label><label>Time<input type="time" name="appointment_time" min="08:00" max="17:00" required></label><label>Reason / notes<input name="reason" maxlength="255"></label></div><div class="modal-actions"><button class="button" type="button" id="close-modal">Cancel</button><button class="button button-primary" type="submit">Add slot</button></div></form></div>
<script>const sidebar=document.getElementById('sidebar'),backdrop=document.getElementById('sidebar-backdrop');document.getElementById('menu-toggle').onclick=()=>{sidebar.classList.add('open');backdrop.classList.add('open')};backdrop.onclick=()=>{sidebar.classList.remove('open');backdrop.classList.remove('open')};const modal=document.getElementById('modal');document.getElementById('add-slot').onclick=()=>modal.classList.add('open');document.getElementById('close-modal').onclick=()=>modal.classList.remove('open')</script></body></html>
