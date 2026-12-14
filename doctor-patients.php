<?php
session_start();
require_once __DIR__ . '/db.php';
if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'doctor') {
    header('Location: index.html');
    exit;
}
$doctorName = $_SESSION['user_name'] ?? 'Doctor';
$initials = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $doctorName), 0, 2)) ?: 'DR';
$search = trim($_GET['q'] ?? '');
$filter = trim($_GET['status'] ?? 'All');
$validFilters = ['All', 'Follow Up', 'New Patient', 'In Treatment', 'Critical'];
if (!in_array($filter, $validFilters, true)) $filter = 'All';
$doctorId = (int)$_SESSION['user_id'];
$message = '';
$patientFormValues = [
    'full_name' => '',
    'date_of_birth' => '',
    'gender' => '',
    'phone' => '',
    'email' => '',
    'address' => '',
    'medical_condition' => ''
];
$patientFormOpen = false;
if (empty($_SESSION['doctor_patients_csrf'])) {
    $_SESSION['doctor_patients_csrf'] = bin2hex(random_bytes(32));
}

$columns = [];
foreach ($pdo->query('SHOW COLUMNS FROM patients')->fetchAll() as $column) $columns[$column['Field']] = true;
$columnTypes = [];
foreach ($pdo->query('SHOW COLUMNS FROM patients')->fetchAll() as $column) $columnTypes[$column['Field']] = $column['Type'];
$hasStatus = isset($columns['status']);
$hasCondition = isset($columns['medical_condition']);
$hasDob = isset($columns['date_of_birth']);
$hasGender = isset($columns['gender']);
$hasVisit = isset($columns['last_visit']);
$genderOptions = preg_match("/enum\\('female'/i", $columnTypes['gender'] ?? '')
    ? ['female' => 'Female', 'male' => 'Male', 'other' => 'Other', 'prefer_not_to_say' => 'Prefer not to say']
    : ['Female' => 'Female', 'Male' => 'Male', 'Other' => 'Other'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_patient') {
    $patientFormOpen = true;
    foreach ($patientFormValues as $field => $default) {
        $patientFormValues[$field] = is_string($_POST[$field] ?? null) ? trim($_POST[$field]) : $default;
    }
    $token = $_POST['csrf_token'] ?? '';
    $birthDate = DateTimeImmutable::createFromFormat('!Y-m-d', $patientFormValues['date_of_birth']);
    $birthDateErrors = DateTimeImmutable::getLastErrors();
    $birthDateValid = $birthDate
        && (!$birthDateErrors || (!$birthDateErrors['warning_count'] && !$birthDateErrors['error_count']))
        && $birthDate->format('Y-m-d') === $patientFormValues['date_of_birth']
        && $birthDate < new DateTimeImmutable('today');
    if (!is_string($token) || !hash_equals($_SESSION['doctor_patients_csrf'], $token)) {
        http_response_code(400);
        $message = 'Your form session expired. Reload the page and try again.';
    } elseif ($patientFormValues['full_name'] === '' || strlen($patientFormValues['full_name']) > 150
        || !$birthDateValid || !array_key_exists($patientFormValues['gender'], $genderOptions)
        || $patientFormValues['phone'] === '' || strlen($patientFormValues['phone']) > 30
        || strlen($patientFormValues['email']) > 254
        || ($patientFormValues['email'] !== '' && !filter_var($patientFormValues['email'], FILTER_VALIDATE_EMAIL))
        || strlen($patientFormValues['address']) > 255 || strlen($patientFormValues['medical_condition']) > 150) {
        $message = 'Check the patient details and correct any invalid or missing values.';
    } else {
        $patientData = [
            'full_name' => $patientFormValues['full_name'],
            'date_of_birth' => $birthDate->format('Y-m-d'),
            'gender' => $patientFormValues['gender'],
            'phone' => $patientFormValues['phone'],
            'email' => $patientFormValues['email'],
            'address' => $patientFormValues['address'],
            'medical_condition' => $patientFormValues['medical_condition'],
            'status' => 'New Patient'
        ];
        if (isset($columns['gender']) && preg_match("/enum\\('female'/i", $columnTypes['gender'] ?? '')) {
            $patientData['gender'] = strtolower($patientData['gender']);
        }
        if (isset($columns['patient_number'])) {
            $patientData['patient_number'] = 'PAT-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(4)));
        }
        if (isset($columns['created_by'])) {
            $patientData['created_by'] = $doctorId;
        }
        $insertData = array_filter(
            $patientData,
            static function ($value, $column) use ($columns) {
                return isset($columns[$column]);
            },
            ARRAY_FILTER_USE_BOTH
        );
        $insertColumns = array_keys($insertData);
        $placeholders = array_fill(0, count($insertColumns), '?');
        $quotedColumns = array_map(static function ($column) {
            return '`' . str_replace('`', '``', $column) . '`';
        }, $insertColumns);
        $insertPatient = $pdo->prepare(
            'INSERT INTO patients (' . implode(', ', $quotedColumns) . ') VALUES (' .
            implode(', ', $placeholders) . ')'
        );
        $insertPatient->execute(array_values($insertData));
        $_SESSION['doctor_patients_flash'] = 'Patient added successfully.';
        header('Location: doctor-patients.php?status=All');
        exit;
    }
}
$message = $message !== '' ? $message : ($_SESSION['doctor_patients_flash'] ?? '');
unset($_SESSION['doctor_patients_flash']);

$where = [];
$params = [];
if ($search !== '') {
    $patientSearch = "(p.full_name LIKE ?";
    $params[] = "%$search%";
    if ($hasCondition) {
        $patientSearch .= " OR p.medical_condition LIKE ?";
        $params[] = "%$search%";
    }
    $patientSearch .= ")";
    $where[] = $patientSearch;
}
if ($filter !== 'All') {
    if ($filter === 'Critical') {
        $where[] = $hasCondition ? "LOWER(p.medical_condition) LIKE '%critical%'" : "1=0";
    } elseif ($hasStatus) {
        $where[] = "p.status = ?";
        $params[] = $filter;
    }
}
$sql = "SELECT p.* FROM patients p";
if ($where) $sql .= " WHERE " . implode(" AND ", $where);
$sql .= " ORDER BY " . ($hasVisit ? "p.last_visit DESC" : "p.created_at DESC") . ", p.id DESC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$patients = $stmt->fetchAll();

$totalPatients = (int)$pdo->query("SELECT COUNT(*) FROM patients")->fetchColumn();
$newPatients = $hasStatus ? (int)$pdo->query("SELECT COUNT(*) FROM patients WHERE status='New Patient'")->fetchColumn() : 0;
$followUp = $hasStatus ? (int)$pdo->query("SELECT COUNT(*) FROM patients WHERE status='Follow Up'")->fetchColumn() : 0;
$critical = $hasCondition ? (int)$pdo->query("SELECT COUNT(*) FROM patients WHERE LOWER(medical_condition) LIKE '%critical%'")->fetchColumn() : 0;
$filterCounts = ['All' => $totalPatients, 'Follow Up' => $followUp, 'New Patient' => $newPatients, 'Critical' => $critical];
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>My Patients | HMS Hospital</title><link rel="stylesheet" href="doctor-pages.css"></head>
<body><div class="app-shell"><aside class="sidebar" id="sidebar"><a class="brand" href="doctor dashboard.php"><span class="brand-mark">+</span><span><span class="brand-name">HMS</span><span class="brand-caption">Hospital Management System</span></span></a><div class="profile"><div class="avatar"><?= htmlspecialchars($initials) ?></div><h2><?= htmlspecialchars($doctorName) ?></h2><p>Consultant Physician</p><span class="online">● Online</span></div><nav><ul class="nav-list"><li><a class="nav-link" href="doctor dashboard.php">Dashboard</a></li><li><a class="nav-link active" href="doctor-patients.php" aria-current="page">My Patients</a></li><li><a class="nav-link" href="doctor-appointments.php">Appointments</a></li><li><a class="nav-link" href="doctor-schedule.php">Schedule</a></li><li><a class="nav-link" href="doctor-prescriptions.php">Prescriptions</a></li><li><a class="nav-link" href="doctor-lab-results.php">Lab Results</a></li><li><a class="nav-link" href="doctor-reports.php">Reports</a></li><li><a class="nav-link" href="messages.php">Messages</a></li></ul></nav><div class="sidebar-bottom"><div class="sidebar-divider"></div><a class="nav-link" href="logout.php">Logout</a></div></aside><button class="sidebar-backdrop" id="sidebar-backdrop"></button>
<main class="main"><header class="topbar"><button class="top-button menu-toggle" id="menu-toggle">☰</button><div><h1>MY PATIENTS</h1><p>Welcome back, Dr. <?= htmlspecialchars($doctorName) ?> 👋</p></div><div class="top-actions"><span class="top-date"><?= date('j M Y | h:i A') ?></span></div></header>
<?php if($message): ?><div class="flash" role="status"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
<form class="toolbar" method="get"><label class="search"><svg viewBox="0 0 24 24" fill="none"><circle cx="11" cy="11" r="7" stroke="currentColor" stroke-width="2"/><path d="m20 20-4-4" stroke="currentColor" stroke-width="2"/></svg><input name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search patients by name, condition, or ID..."></label></form>
<section class="dashboard-card-grid" aria-label="Patient summary">
<article class="dashboard-card"><span class="dashboard-card-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><circle cx="17" cy="9" r="2.5" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-5a5 5 0 0 1 5 5h-3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="dashboard-card-copy"><h2>Total Patients</h2><div class="dashboard-card-value"><?= number_format($totalPatients) ?></div><a class="dashboard-card-link" href="doctor-patients.php">View patients</a></div></article>
<article class="dashboard-card"><span class="dashboard-card-icon tone-blue"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-9 2 2 4-4m-2-4v5m-2.5-2.5h5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="dashboard-card-copy"><h2>New Patients</h2><div class="dashboard-card-value"><?= number_format($newPatients) ?></div><a class="dashboard-card-link" href="doctor-patients.php">View patients</a></div></article>
<article class="dashboard-card"><span class="dashboard-card-icon tone-amber"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="M12 7v5l3 2" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="dashboard-card-copy"><h2>Follow Up</h2><div class="dashboard-card-value"><?= number_format($followUp) ?></div><a class="dashboard-card-link" href="doctor-patients.php">View patients</a></div></article>
<article class="dashboard-card"><span class="dashboard-card-icon tone-red"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3 22 20H2L12 3Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M12 9v5m0 3h.01" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="dashboard-card-copy"><h2>Critical</h2><div class="dashboard-card-value"><?= number_format($critical) ?></div><a class="dashboard-card-link" href="doctor-patients.php">View patients</a></div></article>
</section>
<section class="panel"><div class="patient-filter-bar"><span class="filter-heading">Filter patients</span><nav class="patient-filters" aria-label="Filter patients by status"><?php foreach($validFilters as $tab){ if($tab === 'In Treatment') continue; ?><a class="patient-filter <?= $filter === $tab ? 'active' : '' ?>" href="?status=<?= urlencode($tab) ?>&q=<?= urlencode($search) ?>" <?= $filter === $tab ? 'aria-current="page"' : '' ?>><span><?= htmlspecialchars($tab) ?></span><span class="filter-count"><?= number_format($filterCounts[$tab]) ?></span></a><?php } ?></nav><button class="button button-primary" type="button" id="add-patient">＋ Add Patient</button></div><div class="panel-header" style="min-height:48px"><h2>PATIENTS</h2></div><div class="table-wrap"><table><thead><tr><th>Patient</th><th>Age</th><th>Gender</th><th>Condition</th><th>Last Visit</th><th>Status</th><th>Action</th></tr></thead><tbody>
<?php if(!$patients): ?><tr><td colspan="7" class="empty">No patients match your search.</td></tr><?php else: foreach($patients as $p): $status=$hasStatus?$p['status']:'New Patient'; $statusKey=strtolower(str_replace(' ','-',$status)); $age=$hasDob&&$p['date_of_birth']? (int)date_diff(date_create($p['date_of_birth']),date_create('today'))->y:'—'; $gender=$hasGender?$p['gender']:'—'; if($gender!=='—')$gender=ucwords(str_replace('_',' ',$gender)); $condition=$hasCondition&&$p['medical_condition']?$p['medical_condition']:'Not recorded'; $visit=$hasVisit&&$p['last_visit']?date('d M Y',strtotime($p['last_visit'])):'—'; ?>
<tr><td><div class="patient-cell"><span class="avatar-small"><?= strtoupper(substr($p['full_name'],0,1)) ?></span><?= htmlspecialchars($p['full_name']) ?></div></td><td><?= $age ?></td><td><?= htmlspecialchars($gender) ?></td><td><?= htmlspecialchars($condition) ?></td><td><?= htmlspecialchars($visit) ?></td><td><span class="pill <?= strpos(strtolower($status),'critical')!==false?'critical':($status==='New Patient'?'new':'follow') ?>"><?= htmlspecialchars($status) ?></span></td><td><a class="button" href="patient-records.php?search=<?= urlencode($p['full_name']) ?>">View</a></td></tr><?php endforeach; endif; ?></tbody></table></div></section><footer class="footer">© <?= date('Y') ?> Hospital Management System. All rights reserved.</footer></main></div>
<div class="modal-backdrop <?= $patientFormOpen ? 'open' : '' ?>" id="patient-modal"><form class="modal" method="post"><h2>Add Patient</h2><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['doctor_patients_csrf'], ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="create_patient"><div class="form-grid"><label>Full name<input name="full_name" value="<?= htmlspecialchars($patientFormValues['full_name'], ENT_QUOTES, 'UTF-8') ?>" maxlength="150" autocomplete="name" required></label><label>Date of birth<input name="date_of_birth" type="date" max="<?= date('Y-m-d', strtotime('-1 day')) ?>" value="<?= htmlspecialchars($patientFormValues['date_of_birth'], ENT_QUOTES, 'UTF-8') ?>" required></label><label>Gender<select name="gender" required><option value="">Select gender</option><?php foreach($genderOptions as $genderValue=>$genderLabel): ?><option value="<?= htmlspecialchars($genderValue, ENT_QUOTES, 'UTF-8') ?>" <?= $patientFormValues['gender'] === $genderValue ? 'selected' : '' ?>><?= htmlspecialchars($genderLabel, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></label><label>Phone<input name="phone" type="tel" value="<?= htmlspecialchars($patientFormValues['phone'], ENT_QUOTES, 'UTF-8') ?>" maxlength="30" autocomplete="tel" required></label><label>Email<input name="email" type="email" value="<?= htmlspecialchars($patientFormValues['email'], ENT_QUOTES, 'UTF-8') ?>" maxlength="254" autocomplete="email"></label><label>Medical condition<input name="medical_condition" value="<?= htmlspecialchars($patientFormValues['medical_condition'], ENT_QUOTES, 'UTF-8') ?>" maxlength="150"></label><label class="full">Address<input name="address" value="<?= htmlspecialchars($patientFormValues['address'], ENT_QUOTES, 'UTF-8') ?>" maxlength="255" autocomplete="street-address"></label></div><div class="modal-actions"><button class="button" type="button" id="close-patient-modal">Cancel</button><button class="button button-primary" type="submit">Save Patient</button></div></form></div>
<script>const sidebar=document.getElementById('sidebar'),backdrop=document.getElementById('sidebar-backdrop');document.getElementById('menu-toggle').onclick=()=>{sidebar.classList.add('open');backdrop.classList.add('open')};backdrop.onclick=()=>{sidebar.classList.remove('open');backdrop.classList.remove('open')};const patientModal=document.getElementById('patient-modal');document.getElementById('add-patient').onclick=()=>patientModal.classList.add('open');document.getElementById('close-patient-modal').onclick=()=>patientModal.classList.remove('open')</script></body></html>
