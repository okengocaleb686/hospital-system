<?php
session_start();
require_once __DIR__ . '/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin') {
    header('Location: index.html');
    exit;
}

$statusOptions = ['New Patient', 'Follow Up', 'In Treatment'];
$genderOptions = ['Female', 'Male', 'Other'];
$patientColumns = [];
$patientColumnTypes = [];
foreach ($pdo->query('SHOW COLUMNS FROM patients')->fetchAll() as $column) {
    $patientColumns[$column['Field']] = true;
    $patientColumnTypes[$column['Field']] = $column['Type'];
}
$appointmentColumns = [];
foreach ($pdo->query('SHOW COLUMNS FROM appointments')->fetchAll() as $column) {
    $appointmentColumns[$column['Field']] = true;
}

$hasUserLink = isset($patientColumns['user_id']);
$nameExpression = isset($patientColumns['full_name'])
    ? 'COALESCE(NULLIF(p.full_name, \'\'), u.full_name, \'Patient\')'
    : 'COALESCE(u.full_name, \'Patient\')';
$emailExpression = isset($patientColumns['email'])
    ? 'COALESCE(NULLIF(p.email, \'\'), u.email, \'\')'
    : 'COALESCE(u.email, \'\')';
$userJoin = $hasUserLink ? ' LEFT JOIN users u ON u.id = p.user_id' : ' LEFT JOIN users u ON 1 = 0';
$patientNumberExpression = isset($patientColumns['patient_number'])
    ? "COALESCE(NULLIF(p.patient_number, ''), CONCAT('PAT-', LPAD(p.id, 5, '0')))"
    : "CONCAT('PAT-', LPAD(p.id, 5, '0'))";

$departmentExpression = "''";
$doctorExpression = "''";
$departmentFilterSql = '';
$canFilterDepartment = false;
if (isset($appointmentColumns['patient_id'])) {
    if (isset($appointmentColumns['department_id'])) {
        $departmentExpression = '(SELECT d.name FROM appointments a LEFT JOIN departments d ON d.id = a.department_id WHERE a.patient_id = p.id ORDER BY a.scheduled_at DESC, a.id DESC LIMIT 1)';
        $departmentFilterSql = ' AND EXISTS (SELECT 1 FROM appointments fa WHERE fa.patient_id = p.id AND fa.department_id = ?)';
        $canFilterDepartment = true;
    } elseif (isset($appointmentColumns['department'])) {
        $departmentExpression = '(SELECT a.department FROM appointments a WHERE a.patient_id = p.id ORDER BY a.appointment_date DESC, a.id DESC LIMIT 1)';
    }
    if (isset($appointmentColumns['doctor_id'])) {
        $doctorExpression = '(SELECT du.full_name FROM appointments a JOIN staff ds ON ds.id = a.doctor_id JOIN users du ON du.id = ds.user_id WHERE a.patient_id = p.id ORDER BY a.scheduled_at DESC, a.id DESC LIMIT 1)';
    } elseif (isset($appointmentColumns['doctor_name'])) {
        $doctorExpression = '(SELECT a.doctor_name FROM appointments a WHERE a.patient_id = p.id ORDER BY a.appointment_date DESC, a.id DESC LIMIT 1)';
    }
} elseif (isset($appointmentColumns['patient_name'])) {
    if (isset($appointmentColumns['department'])) {
        $departmentExpression = '(SELECT a.department FROM appointments a WHERE a.patient_name = ' . $nameExpression . ' ORDER BY a.appointment_date DESC, a.id DESC LIMIT 1)';
    }
    if (isset($appointmentColumns['doctor_name'])) {
        $doctorExpression = '(SELECT a.doctor_name FROM appointments a WHERE a.patient_name = ' . $nameExpression . ' ORDER BY a.appointment_date DESC, a.id DESC LIMIT 1)';
    }
}

if (empty($_SESSION['patient_records_csrf'])) {
    $_SESSION['patient_records_csrf'] = bin2hex(random_bytes(32));
}

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function patientPageUrl($pageNumber, $search, $status, $department) {
    return '?' . http_build_query([
        'page' => $pageNumber,
        'search' => $search,
        'status' => $status,
        'department' => $department
    ]);
}

$message = $_SESSION['patient_records_flash'] ?? '';
$messageType = $_SESSION['patient_records_flash_type'] ?? 'success';
unset($_SESSION['patient_records_flash'], $_SESSION['patient_records_flash_type']);
$formOpen = false;
$formValues = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $submittedToken = $_POST['csrf_token'] ?? '';
    if (!is_string($submittedToken) || !hash_equals($_SESSION['patient_records_csrf'], $submittedToken)) {
        $message = 'Your form session expired. Please try again.';
        $messageType = 'error';
    } elseif ($action !== 'save_patient') {
        $message = 'The requested action is not valid.';
        $messageType = 'error';
    } else {
        $rawId = $_POST['patient_id'] ?? '';
        $patientId = $rawId === '' ? null : (is_string($rawId) ? filter_var($rawId, FILTER_VALIDATE_INT) : false);
        $formValues = [
            'patient_id' => $rawId,
            'full_name' => is_string($_POST['full_name'] ?? null) ? trim($_POST['full_name']) : '',
            'email' => is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '',
            'date_of_birth' => is_string($_POST['date_of_birth'] ?? null) ? trim($_POST['date_of_birth']) : '',
            'gender' => is_string($_POST['gender'] ?? null) ? $_POST['gender'] : '',
            'phone' => is_string($_POST['phone'] ?? null) ? trim($_POST['phone']) : '',
            'address' => is_string($_POST['address'] ?? null) ? trim($_POST['address']) : '',
            'medical_condition' => is_string($_POST['medical_condition'] ?? null) ? trim($_POST['medical_condition']) : '',
            'status' => is_string($_POST['status'] ?? null) ? $_POST['status'] : '',
            'last_visit' => is_string($_POST['last_visit'] ?? null) ? trim($_POST['last_visit']) : '',
            'blood_type' => is_string($_POST['blood_type'] ?? null) ? trim($_POST['blood_type']) : '',
            'allergies' => is_string($_POST['allergies'] ?? null) ? trim($_POST['allergies']) : '',
            'emergency_contact_name' => is_string($_POST['emergency_contact_name'] ?? null) ? trim($_POST['emergency_contact_name']) : '',
            'emergency_contact_phone' => is_string($_POST['emergency_contact_phone'] ?? null) ? trim($_POST['emergency_contact_phone']) : ''
        ];
        $formOpen = true;
        $birthDate = DateTimeImmutable::createFromFormat('!Y-m-d', $formValues['date_of_birth']);
        $birthDateErrors = DateTimeImmutable::getLastErrors();
        $visitDate = $formValues['last_visit'] === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $formValues['last_visit']);
        $visitDateErrors = DateTimeImmutable::getLastErrors();
        $isEdit = $rawId !== '';

        if ($formValues['full_name'] === '' || strlen($formValues['full_name']) > 150
            || strlen($formValues['email']) > 254
            || ($formValues['email'] !== '' && !filter_var($formValues['email'], FILTER_VALIDATE_EMAIL))
            || !$birthDate || ($birthDateErrors && ($birthDateErrors['warning_count'] || $birthDateErrors['error_count']))
            || $birthDate >= new DateTimeImmutable('today')
            || !in_array($formValues['gender'], $genderOptions, true)
            || $formValues['phone'] === '' || strlen($formValues['phone']) > 30
            || strlen($formValues['address']) > 255 || strlen($formValues['medical_condition']) > 150
            || !in_array($formValues['status'], $statusOptions, true)
            || ($formValues['last_visit'] !== '' && (!$visitDate || ($visitDateErrors && ($visitDateErrors['warning_count'] || $visitDateErrors['error_count'])) || $visitDate > new DateTimeImmutable('today')))
            || strlen($formValues['blood_type']) > 3 || strlen($formValues['emergency_contact_name']) > 150
            || strlen($formValues['emergency_contact_phone']) > 30
            || ($isEdit && ($patientId === false || $patientId < 1))) {
            $message = 'Check the patient details and correct any invalid or missing values.';
            $messageType = 'error';
        } else {
            try {
                $values = [
                    'full_name' => $formValues['full_name'],
                    'email' => $formValues['email'],
                    'date_of_birth' => $birthDate->format('Y-m-d'),
                    'gender' => preg_match("/enum\\('female'/i", $patientColumnTypes['gender'] ?? '')
                        ? strtolower($formValues['gender'])
                        : $formValues['gender'],
                    'phone' => $formValues['phone'],
                    'address' => $formValues['address'],
                    'medical_condition' => $formValues['medical_condition'],
                    'status' => $formValues['status'],
                    'last_visit' => $formValues['last_visit'],
                    'blood_type' => $formValues['blood_type'],
                    'allergies' => $formValues['allergies'],
                    'emergency_contact_name' => $formValues['emergency_contact_name'],
                    'emergency_contact_phone' => $formValues['emergency_contact_phone']
                ];
                $pdo->beginTransaction();
                if ($isEdit) {
                    $existingStmt = $pdo->prepare(
                        'SELECT id' . ($hasUserLink ? ', user_id' : '') . ' FROM patients WHERE id = ? FOR UPDATE'
                    );
                    $existingStmt->execute([$patientId]);
                    $existingPatient = $existingStmt->fetch();
                    if (!$existingPatient) {
                        throw new InvalidArgumentException('This patient record no longer exists.');
                    }
                    $updates = [];
                    $params = [];
                    foreach ($values as $column => $value) {
                        if (isset($patientColumns[$column])) {
                            $updates[] = '`' . $column . '` = NULLIF(?, \'\')';
                            $params[] = $value;
                        }
                    }
                    $params[] = $patientId;
                    $stmt = $pdo->prepare('UPDATE patients SET ' . implode(', ', $updates) . ' WHERE id = ?');
                    $stmt->execute($params);
                    if ($hasUserLink && !empty($existingPatient['user_id'])) {
                        $stmt = $pdo->prepare('UPDATE users SET full_name = ? WHERE id = ?');
                        $stmt->execute([$formValues['full_name'], $existingPatient['user_id']]);
                    }
                    $message = 'Patient record updated successfully.';
                } else {
                    $insertValues = [];
                    foreach ($values as $column => $value) {
                        if (isset($patientColumns[$column])) {
                            $insertValues[$column] = $value;
                        }
                    }
                    if (isset($patientColumns['patient_number'])) {
                        $insertValues['patient_number'] = 'PAT-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(4)));
                    }
                    if (isset($patientColumns['created_by'])) {
                        $insertValues['created_by'] = $_SESSION['user_id'];
                    }
                    $columns = array_keys($insertValues);
                    $placeholders = array_map(function ($column) {
                        return "NULLIF(?, '')";
                    }, $columns);
                    $stmt = $pdo->prepare(
                        'INSERT INTO patients (`' . implode('`, `', $columns) . '`) VALUES (' . implode(', ', $placeholders) . ')'
                    );
                    $stmt->execute(array_values($insertValues));
                    $message = 'Patient record added successfully.';
                }
                $pdo->commit();
                $_SESSION['patient_records_flash'] = $message;
                $_SESSION['patient_records_flash_type'] = 'success';
                $redirectQuery = [
                    'search' => is_string($_GET['search'] ?? null) ? trim($_GET['search']) : '',
                    'status' => is_string($_GET['status'] ?? null) ? $_GET['status'] : '',
                    'department' => is_string($_GET['department'] ?? null) ? $_GET['department'] : ''
                ];
                header('Location: patient-records.php?' . http_build_query($redirectQuery));
                exit;
            } catch (InvalidArgumentException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $message = $e->getMessage();
                $messageType = 'error';
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Patient record save failed: ' . $e->getMessage());
                $message = isset($e->errorInfo[1]) && (int)$e->errorInfo[1] === 1062
                    ? 'A patient with that account email or patient ID already exists.'
                    : 'Could not save this patient record. Please try again.';
                $messageType = 'error';
            }
        }
    }
}

$search = is_string($_GET['search'] ?? null) ? trim($_GET['search']) : '';
$selectedStatus = is_string($_GET['status'] ?? null) ? $_GET['status'] : '';
if (!in_array($selectedStatus, $statusOptions, true)) {
    $selectedStatus = '';
}
$selectedDepartment = is_string($_GET['department'] ?? null) ? filter_var($_GET['department'], FILTER_VALIDATE_INT) : false;
if ($selectedDepartment === false || $selectedDepartment < 1) {
    $selectedDepartment = 0;
}
$rawPage = $_GET['page'] ?? 1;
$page = is_string($rawPage) || is_int($rawPage) ? filter_var($rawPage, FILTER_VALIDATE_INT) : false;
$page = $page !== false && $page > 0 ? $page : 1;
$perPage = 6;

$conditions = [];
$params = [];
if ($search !== '') {
    $searchable = ["$nameExpression LIKE ?", "$emailExpression LIKE ?", 'p.phone LIKE ?'];
    $pattern = '%' . $search . '%';
    $params[] = $pattern;
    $params[] = $pattern;
    $params[] = $pattern;
    if (isset($patientColumns['patient_number'])) {
        $searchable[] = 'p.patient_number LIKE ?';
        $params[] = $pattern;
    }
    if (isset($patientColumns['medical_condition'])) {
        $searchable[] = 'p.medical_condition LIKE ?';
        $params[] = $pattern;
    }
    $conditions[] = '(' . implode(' OR ', $searchable) . ')';
}
if ($selectedStatus !== '') {
    $conditions[] = 'p.status = ?';
    $params[] = $selectedStatus;
}
if ($selectedDepartment > 0 && $canFilterDepartment) {
    $conditions[] = '1 = 1' . $departmentFilterSql;
    $params[] = $selectedDepartment;
}
$where = $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';
$joins = ' FROM patients p' . $userJoin;
$countStmt = $pdo->prepare('SELECT COUNT(*)' . $joins . $where);
$countStmt->execute($params);
$filteredPatients = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($filteredPatients / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$selectColumns = [
    'p.id',
    $patientNumberExpression . ' AS patient_number',
    $nameExpression . ' AS full_name',
    $emailExpression . ' AS email',
    'p.date_of_birth',
    'p.gender',
    'p.phone',
    'p.address',
    'p.status',
    'p.medical_condition',
    'p.last_visit',
    'p.created_at'
];
foreach (['blood_type', 'allergies', 'emergency_contact_name', 'emergency_contact_phone'] as $optionalColumn) {
    if (isset($patientColumns[$optionalColumn])) {
        $selectColumns[] = 'p.' . $optionalColumn;
    }
}
$patientStmt = $pdo->prepare(
    'SELECT ' . implode(', ', $selectColumns) . ', ' . $departmentExpression . ' AS department_name, ' .
    $doctorExpression . ' AS doctor_name' . $joins . $where .
    ' ORDER BY p.created_at DESC, p.id DESC LIMIT ' . $perPage . ' OFFSET ' . $offset
);
$patientStmt->execute($params);
$patients = $patientStmt->fetchAll();

$totalPatients = (int)$pdo->query('SELECT COUNT(*) FROM patients')->fetchColumn();
$newPatients = (int)$pdo->query('SELECT COUNT(*) FROM patients WHERE created_at >= DATE_FORMAT(CURDATE(), \'%Y-%m-01\')')->fetchColumn();
$inTreatment = (int)$pdo->query("SELECT COUNT(*) FROM patients WHERE status = 'In Treatment'")->fetchColumn();
$followUps = (int)$pdo->query("SELECT COUNT(*) FROM patients WHERE status = 'Follow Up'")->fetchColumn();
$departments = $canFilterDepartment ? $pdo->query('SELECT id, name FROM departments ORDER BY name')->fetchAll() : [];
$adminName = $_SESSION['user_name'] ?? 'Admin User';
$nameParts = preg_split('/\s+/', trim((string)$adminName));
$initials = '';
foreach (array_slice($nameParts, 0, 2) as $part) {
    if ($part !== '') {
        $initials .= strtoupper(substr($part, 0, 1));
    }
}
if ($initials === '') {
    $initials = 'AU';
}
$firstResult = $filteredPatients === 0 ? 0 : $offset + 1;
$lastResult = min($offset + $perPage, $filteredPatients);
$formValues += [
    'patient_id' => '',
    'full_name' => '',
    'email' => '',
    'date_of_birth' => '',
    'gender' => '',
    'phone' => '',
    'address' => '',
    'medical_condition' => '',
    'status' => 'New Patient',
    'last_visit' => '',
    'blood_type' => '',
    'allergies' => '',
    'emergency_contact_name' => '',
    'emergency_contact_phone' => ''
];
$autoOpenAdd = !$formOpen && (($_GET['add'] ?? '') === '1');
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#101a3c">
  <title>Patient Records | HMS Hospital</title>
  <style>
    :root{font-family:Inter,"Segoe UI",Arial,sans-serif;color:#17243a;background:#f3f5fa;font-synthesis:none;text-rendering:optimizeLegibility;-webkit-font-smoothing:antialiased;--navy:#101a3c;--blue:#2768cc;--line:#e6eaf1;--shadow:0 4px 13px rgba(24,38,66,.09)}
    *{box-sizing:border-box}body{min-width:320px;min-height:100vh;margin:0}button,input,select,textarea{font:inherit}a{color:inherit}.app-shell{min-height:100vh;display:grid;grid-template-columns:180px minmax(0,1fr)}
.sidebar{position:sticky;top:0;height:100vh;display:flex;flex-direction:column;padding:17px 10px;color:#fff;background:linear-gradient(180deg,#121c40,#0c1737 72%,#101a3c)}.brand{display:flex;align-items:center;gap:7px;padding:0 4px;color:#fff;text-decoration:none}.brand-mark{width:37px;height:40px;display:grid;place-items:center}.brand-mark svg{width:36px;height:36px}.brand-name{display:block;font-size:23px;font-weight:730;line-height:1}.brand-caption{display:block;margin-top:3px;font-size:8px;white-space:nowrap}.profile{display:flex;align-items:center;gap:9px;margin:20px 2px;padding:0 4px}.avatar{width:40px;height:40px;display:grid;place-items:center;border-radius:50%;color:#fff;background:#e58a42;font-size:12px;font-weight:700}.profile h2{margin:0 0 3px;font-size:12px}.profile p{margin:0;color:#aab8d5;font-size:10px}.nav-list{display:grid;gap:3px;margin:0;padding:0;list-style:none}.nav-link{min-height:35px;display:flex;align-items:center;gap:9px;padding:0 9px;border-radius:7px;color:#e0e6f4;font-size:10px;text-decoration:none}.nav-link:hover{color:#fff;background:rgba(255,255,255,.09)}.nav-link.active{color:#fff;background:#f07830;box-shadow:0 5px 14px rgba(240,120,48,.22)}.nav-link svg{width:17px;height:17px;flex:0 0 auto}.sidebar-bottom{margin-top:auto;padding-top:10px}.sidebar-divider{height:1px;margin:0 6px 8px;background:rgba(255,255,255,.17)}
    .main{min-width:0;padding:20px 28px 12px}.topbar{min-height:46px;display:flex;align-items:center;justify-content:space-between;gap:15px;margin-bottom:16px}.page-title h1{margin:0;color:#121d43;font-size:26px;font-weight:760;letter-spacing:-.6px}.page-title p{margin:3px 0 0;color:#59657b;font-size:12px}.top-actions{display:flex;align-items:center;gap:14px}.top-search{position:relative}.top-search svg{position:absolute;top:50%;left:10px;width:17px;height:17px;color:#34435d;transform:translateY(-50%);pointer-events:none}.top-search input{width:205px;height:36px;padding:0 10px 0 34px;border:1px solid #dfe4eb;border-radius:9px;outline:none;background:#fff;font-size:11px}.top-search input:focus,.filters input:focus,.filters select:focus{border-color:#507dc7;box-shadow:0 0 0 3px rgba(39,104,204,.12)}.top-date{color:#48546a;font-size:11px;white-space:nowrap}.notification{width:30px;height:30px;display:grid;place-items:center;color:#33415a}.notification svg{width:20px;height:20px}
    .summary-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:13px;margin-bottom:16px}.summary-card{min-height:105px;display:flex;align-items:flex-start;gap:11px;padding:14px 12px;border:1px solid #edf0f5;border-radius:11px;background:#fff;box-shadow:var(--shadow)}.summary-icon{width:43px;height:43px;flex:0 0 auto;display:grid;place-items:center;border-radius:50%;color:#3562bd;background:#e8efff}.summary-icon.green{color:#21865f;background:#e4f4ed}.summary-icon.teal{color:#168b91;background:#e1f4f3}.summary-icon.orange{color:#c77a25;background:#fff1e0}.summary-icon svg{width:23px;height:23px}.summary-copy{min-width:0}.summary-copy h2{margin:5px 0 5px;color:#3e485d;font-size:11px;font-weight:570}.summary-number{color:#101c43;font-size:31px;font-weight:760;line-height:1}.summary-note{display:block;margin-top:6px;color:#68758a;font-size:9px}
    .toolbar{display:flex;align-items:center;gap:10px;margin-bottom:14px;padding:10px;border:1px solid #edf0f5;border-radius:10px;background:#fff;box-shadow:var(--shadow)}.filters{min-width:0;flex:1;display:flex;gap:9px}.search-field{position:relative;min-width:150px;flex:1}.search-field svg{position:absolute;top:50%;left:11px;width:17px;height:17px;color:#4f5c70;transform:translateY(-50%);pointer-events:none}.filters input,.filters select{height:38px;padding:0 10px;border:1px solid #d8dee8;border-radius:8px;outline:none;color:#343e53;background:#fff;font-size:11px}.filters input{width:100%;padding-left:35px}.filters select{min-width:160px}.primary-button{min-height:38px;display:inline-flex;align-items:center;justify-content:center;gap:7px;padding:0 14px;border:0;border-radius:8px;color:#fff;background:#2e67c8;font-size:11px;font-weight:680;cursor:pointer}.primary-button:hover{background:#2158b5}.primary-button svg{width:16px;height:16px}
    .panel{min-width:0;overflow:hidden;border:1px solid #edf0f5;border-radius:11px;background:#fff;box-shadow:var(--shadow)}.table-wrap{width:100%;overflow-x:auto}table{width:100%;border-collapse:collapse;text-align:left}thead{background:#f8f9fb}th{padding:10px 9px;color:#4e596d;font-size:10px;font-weight:650;white-space:nowrap}td{padding:9px;border-bottom:1px solid #edf0f4;color:#344258;font-size:10px;white-space:nowrap}tbody tr:last-child td{border-bottom:0}.patient-id{color:#34445c;font-weight:650}.patient-name{display:inline-flex;align-items:center;gap:8px;color:#263147;font-weight:620}.patient-avatar{width:34px;height:34px;display:grid;place-items:center;border-radius:50%;color:#365c95;background:#e7edf7;font-size:10px;font-weight:700}.muted{color:#8994a4}.condition{max-width:145px;overflow:hidden;text-overflow:ellipsis}.status{display:inline-flex;align-items:center;padding:5px 8px;border-radius:6px;color:#187a57;background:#e1f4eb;font-size:9px;font-weight:700}.status.follow-up{color:#a76c19;background:#fff0d9}.status.treatment{color:#fff;background:#2e67c8}.actions{display:flex;align-items:center;gap:5px}.table-button{min-height:27px;display:inline-flex;align-items:center;justify-content:center;gap:4px;padding:0 8px;border:1px solid #d8dee8;border-radius:6px;color:#354156;background:#fff;font-size:9px;font-weight:630;cursor:pointer}.table-button:hover{border-color:#2e67c8;color:#2e67c8}.table-button svg{width:12px;height:12px}.empty-state{padding:36px 12px;color:#78859a;font-size:11px;text-align:center}.table-footer{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:11px 13px;color:#657187;font-size:10px}.pagination{display:flex;gap:5px}.page-link{min-width:29px;height:29px;display:grid;place-items:center;padding:0 7px;border:1px solid #dce2eb;border-radius:7px;color:#344258;background:#fff;font-size:10px;text-decoration:none}.page-link:hover,.page-link.current{border-color:#2e67c8;color:#fff;background:#2e67c8}.page-link.disabled{color:#aab3c0;background:#f6f7f9;pointer-events:none}.flash{margin:0 0 12px;padding:10px 12px;border-radius:7px;color:#21734f;background:#e5f5ec;font-size:11px}.flash.error{color:#a1323e;background:#fff0f1}.footer{padding:14px 0 0;color:#8994a4;font-size:9px;text-align:center}
    .modal-backdrop{position:fixed;z-index:60;inset:0;display:grid;place-items:center;padding:16px;background:rgba(12,22,44,.48)}.modal-backdrop[hidden]{display:none}.modal{width:min(650px,100%);max-height:calc(100vh - 32px);overflow-y:auto;border-radius:11px;background:#fff;box-shadow:0 18px 50px rgba(20,40,70,.24)}.modal-header{position:sticky;top:0;z-index:1;display:flex;align-items:center;justify-content:space-between;padding:15px 17px;border-bottom:1px solid var(--line);background:#fff}.modal-header h2{margin:0;color:#17243a;font-size:16px}.close-button{width:30px;height:30px;border:0;border-radius:6px;color:#657187;background:#f1f4f8;font-size:18px;cursor:pointer}.patient-form{display:grid;grid-template-columns:1fr 1fr;gap:11px;padding:17px}.field{display:grid;gap:5px}.field.full{grid-column:1/-1}.field label{color:#4b5870;font-size:10px;font-weight:700}.field input,.field select,.field textarea{width:100%;min-height:37px;padding:8px 9px;border:1px solid #dfe6ef;border-radius:6px;color:#263248;background:#fff;font-size:11px}.date-input{position:relative}.date-input input{padding-left:30px}.date-input .date-icon{position:absolute;left:10px;top:50%;transform:translateY(-50%);width:15px;height:15px;color:#64748b;pointer-events:none}.field textarea{min-height:66px;resize:vertical}.field-help{color:#7b8798;font-size:9px}.form-actions{grid-column:1/-1;display:flex;justify-content:flex-end;gap:8px;padding-top:4px}.secondary-button{min-height:35px;padding:0 12px;border:1px solid #dfe6ef;border-radius:6px;color:#59677b;background:#fff;font-size:10px;font-weight:650;cursor:pointer}.details-grid{display:grid;grid-template-columns:1fr 1fr;gap:13px;padding:18px}.detail-item{display:grid;gap:4px;min-width:0}.detail-item.full{grid-column:1/-1}.detail-item strong{color:#718096;font-size:9px;text-transform:uppercase;letter-spacing:.4px}.detail-item span{overflow-wrap:anywhere;color:#263248;font-size:12px}.mobile-toggle,.sidebar-backdrop{display:none}
    @media(max-width:1100px){.main{padding-right:17px;padding-left:17px}.summary-grid{gap:9px}.summary-card{padding:12px 9px}.filters select{min-width:135px}.toolbar{gap:8px}}
    @media(max-width:760px){.app-shell{display:block}.sidebar{position:fixed;z-index:40;left:0;top:0;width:255px;transform:translateX(-105%);transition:transform .2s ease}.sidebar.open{transform:translateX(0)}.sidebar-backdrop{position:fixed;z-index:30;inset:0;display:block;border:0;background:rgba(12,27,46,.42)}.sidebar-backdrop[hidden]{display:none}.main{padding:12px 11px}.topbar{justify-content:flex-start;gap:8px}.mobile-toggle{display:grid;flex:0 0 auto;width:30px;height:30px;place-items:center;border:0;border-radius:6px;color:#34445c;background:transparent}.mobile-toggle svg{width:20px;height:20px}.page-title{flex:1;min-width:0}.page-title h1{font-size:19px}.page-title p{font-size:10px}.top-actions{gap:5px}.top-date{font-size:9px}.summary-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:7px;margin-bottom:12px}.summary-card{min-height:78px;padding:9px;gap:8px}.summary-icon{width:35px;height:35px}.summary-number{font-size:25px}.summary-copy h2{margin-top:2px;font-size:10px}.summary-note{font-size:8px}.toolbar{align-items:stretch;flex-direction:column;padding:8px}.filters{width:100%}.filters select{min-width:0;flex:1}.primary-button{width:100%}.panel{border-radius:8px}.table-footer{align-items:flex-start;flex-direction:column}.pagination{align-self:flex-end}}
    @media(max-width:460px){.summary-grid{grid-template-columns:1fr}.filters{flex-direction:column}.filters select{min-height:38px}.patient-form,.details-grid{grid-template-columns:1fr}.field.full,.form-actions,.detail-item.full{grid-column:auto}.top-date{display:none}}
    @media(prefers-reduced-motion:reduce){*,*::before,*::after{scroll-behavior:auto!important;transition-duration:.01ms!important}}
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
<body>
  <div class="app-shell">
    <aside class="sidebar" id="sidebar" aria-label="Administration navigation">
      <a class="brand" href="admin dashboard.php"><span class="brand-mark" aria-hidden="true"><svg viewBox="0 0 36 36" fill="none"><path d="M18 2 31 6v11c0 8.5-5.3 13.7-13 17C10.3 30.7 5 25.5 5 17V6L18 2Z" fill="currentColor"/><path d="M16 8h4v7h7v4h-7v7h-4v-7H9v-4h7V8Z" fill="#101a3c"/></svg></span><span><span class="brand-name">HMS</span><span class="brand-caption">Hospital Management System</span></span></a>
      <div class="profile"><div class="avatar" aria-hidden="true"><?= h($initials) ?></div><h2><?= h($adminName) ?></h2><p>Administrator</p></div>
      <nav aria-label="Admin navigation"><ul class="nav-list">
        <li><a class="nav-link" href="admin dashboard.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7h-6v7H4a1 1 0 0 1-1-1V10Z" fill="currentColor"/></svg><span class="nav-label">Dashboard</span></a></li>
        <li><a class="nav-link" href="user management.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><circle cx="17" cy="9" r="2.5" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-5a5 5 0 0 1 5 5h-3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Users Management</span></a></li>
        <li><a class="nav-link" href="department-management.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="14" y="3" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="3" y="14" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="14" y="14" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Departments</span></a></li>
        <li><a class="nav-link" href="staff-management.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="7" r="3" stroke="currentColor" stroke-width="2"/><path d="M5 21v-2a7 7 0 0 1 14 0v2H5Z" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Staff Management</span></a></li>
        <li><a class="nav-link active" href="patient-records.php" aria-current="page"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 3h10l4 4v14H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z" stroke="currentColor" stroke-width="2"/><path d="M14 3v5h5M8 13h8m-8 4h8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Patient Records</span></a></li>
        <li><a class="nav-link" href="appointments.html"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Appointments</span></a></li>
        <li><a class="nav-link" href="billing-payments.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="6" width="18" height="14" rx="2" stroke="currentColor" stroke-width="2"/><path d="M3 10h18m-9 4h4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Billing &amp; Payments</span></a></li>
        <li><a class="nav-link" href="inventory.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 3 9 5v8l-9 5-9-5V8l9-5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="m3 8 9 5 9-5m-9 5v8" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Inventory</span></a></li>
        <li><a class="nav-link" href="laboratory.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 3h6m-5 0v7l-5 9a1.5 1.5 0 0 0 1.3 2h11.4a1.5 1.5 0 0 0 1.3-2l-5-9V3m-7 12h12" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Laboratory</span></a></li>
        <li><a class="nav-link" href="reports-analytics.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 20V11m8 9V4m8 16v-6" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg><span class="nav-label">Reports &amp; Analytics</span></a></li>
        <li><a class="nav-link" href="system-settings.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/><path d="m19.4 15 .1.1 1.4 1.1-1.4 2.4-1.7-.7a8 8 0 0 1-1.7 1l-.3 1.8h-2.8l-.3-1.8a8 8 0 0 1-1.7-1l-1.7.7-1.4-2.4 1.4-1.1a7 7 0 0 1 0-2l-1.4-1.1 1.4-2.4 1.7.7a8 8 0 0 1 1.7-1l.3-1.8h2.8l.3 1.8a8 8 0 0 1 1.7 1l1.7-.7 1.4 2.4-1.4 1.1a7 7 0 0 1 0 2Z" stroke="currentColor" stroke-width="1.5"/></svg><span class="nav-label">System Settings</span></a></li>
      </ul></nav>
      <div class="sidebar-bottom"><div class="sidebar-divider"></div><a class="nav-link" href="logout.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5m5-4 4-4-4-4m4 4H9" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Logout</span></a></div>
    </aside>
    <button class="sidebar-backdrop" id="sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>
    <main class="main">
      <header class="topbar">
        <button class="mobile-toggle" id="menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false" aria-controls="sidebar"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        <div class="page-title"><h1>Patient Records</h1><p>Welcome back, <?= h($adminName) ?></p></div>
        <div class="top-actions"><span class="notification" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9m-8 12h4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><span class="top-date"><?= h(date('j M Y')) ?></span></div>
      </header>
      <?php if ($message !== ''): ?><div class="flash <?= $messageType === 'error' ? 'error' : '' ?>" role="status"><?= h($message) ?></div><?php endif; ?>
      <section class="summary-grid" aria-label="Patient totals">
        <article class="summary-card"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M16 20v-1a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v1m7-8a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm9-7a4 4 0 0 1 0 8m2 3a4 4 0 0 1 2 3v1" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-copy"><h2>Total Patients</h2><div class="summary-number"><?= number_format($totalPatients) ?></div><span class="summary-note">Registered patient records</span></div></article>
        <article class="summary-card"><span class="summary-icon green"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 7h16v13H4zM7 4v6m10-6v6M8 14h8m-8 3h5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="summary-copy"><h2>New This Month</h2><div class="summary-number"><?= number_format($newPatients) ?></div><span class="summary-note">Based on registration date</span></div></article>
        <article class="summary-card"><span class="summary-icon teal"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M3 12h4l3-8 4 16 3-8h4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="summary-copy"><h2>In Treatment</h2><div class="summary-number"><?= number_format($inTreatment) ?></div><span class="summary-note">Current patient status</span></div></article>
        <article class="summary-card"><span class="summary-icon orange"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="M12 7v5l3 2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-copy"><h2>Follow Up</h2><div class="summary-number"><?= number_format($followUps) ?></div><span class="summary-note">Records marked for review</span></div></article>
      </section>
      <form class="toolbar" method="get" action="patient-records.php">
        <div class="filters">
          <label class="search-field"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8" stroke="currentColor" stroke-width="2"/><path d="m16 16 5 5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><input type="search" name="search" value="<?= h($search) ?>" placeholder="Search patient by name, ID, or phone..." aria-label="Search patients"></label>
          <?php if ($canFilterDepartment): ?><select name="department" aria-label="Filter by department"><option value="">All departments</option><?php foreach ($departments as $department): ?><option value="<?= (int)$department['id'] ?>" <?= $selectedDepartment === (int)$department['id'] ? 'selected' : '' ?>><?= h($department['name']) ?></option><?php endforeach; ?></select><?php endif; ?>
          <select name="status" aria-label="Filter by status"><option value="">All statuses</option><?php foreach ($statusOptions as $statusOption): ?><option value="<?= h($statusOption) ?>" <?= $selectedStatus === $statusOption ? 'selected' : '' ?>><?= h($statusOption) ?></option><?php endforeach; ?></select>
        </div>
        <button class="primary-button" id="add-patient-button" type="button"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 5v14m-7-7h14" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"/></svg>Add Patient</button>
      </form>
      <section class="panel" aria-label="Patient list">
        <div class="table-wrap"><table>
          <thead><tr><th>Patient ID</th><th>Patient Name</th><th>Age / Gender</th><th>Department</th><th>Doctor</th><th>Last Visit</th><th>Condition</th><th>Status</th><th>Actions</th></tr></thead>
          <tbody>
          <?php if (!$patients): ?><tr><td class="empty-state" colspan="9"><?= $search !== '' || $selectedStatus !== '' || $selectedDepartment > 0 ? 'No patients match these filters.' : 'No patient records yet. Add a patient to get started.' ?></td></tr>
          <?php else: foreach ($patients as $patient):
              $patientNameParts = preg_split('/\s+/', trim((string)$patient['full_name']));
              $patientInitials = '';
              foreach (array_slice($patientNameParts, 0, 2) as $part) {
                  if ($part !== '') {
                      $patientInitials .= strtoupper(substr($part, 0, 1));
                  }
              }
              $birthDate = $patient['date_of_birth'] ? new DateTimeImmutable($patient['date_of_birth']) : null;
              $age = $birthDate ? $birthDate->diff(new DateTimeImmutable('today'))->y : null;
              $gender = ucfirst(strtolower((string)$patient['gender']));
              $statusClass = $patient['status'] === 'In Treatment' ? 'treatment' : ($patient['status'] === 'Follow Up' ? 'follow-up' : '');
              $detailPayload = [];
              foreach (['patient_number', 'full_name', 'email', 'date_of_birth', 'gender', 'phone', 'address', 'medical_condition', 'status', 'last_visit', 'blood_type', 'allergies', 'emergency_contact_name', 'emergency_contact_phone'] as $detailKey) {
                  $detailPayload[$detailKey] = $patient[$detailKey] ?? '';
              }
              $detailPayload['id'] = $patient['id'];
          ?>
            <tr>
              <td class="patient-id"><?= h($patient['patient_number']) ?></td>
              <td><span class="patient-name"><span class="patient-avatar" aria-hidden="true"><?= h($patientInitials ?: 'PT') ?></span><?= h($patient['full_name']) ?></span></td>
              <td><?= $age === null ? '—' : (int)$age ?> / <?= h($gender ?: '—') ?></td>
              <td><?= h($patient['department_name'] ?: '—') ?></td>
              <td><?= h($patient['doctor_name'] ?: '—') ?></td>
              <td><?= $patient['last_visit'] ? h(date('d M Y', strtotime($patient['last_visit']))) : '—' ?></td>
              <td class="condition" title="<?= h($patient['medical_condition'] ?? '') ?>"><?= h($patient['medical_condition'] ?: '—') ?></td>
              <td><span class="status <?= h($statusClass) ?>"><?= h($patient['status']) ?></span></td>
              <td><div class="actions">
                <button class="table-button view-patient" type="button" data-patient="<?= h(json_encode($detailPayload, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG)) ?>" aria-label="View <?= h($patient['full_name']) ?>">View</button>
                <button class="table-button edit-patient" type="button" data-patient="<?= h(json_encode($detailPayload, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG)) ?>" aria-label="Edit <?= h($patient['full_name']) ?>">Edit</button>
              </div></td>
            </tr>
          <?php endforeach; endif; ?>
          </tbody>
        </table></div>
        <div class="table-footer"><span>Showing <?= number_format($firstResult) ?>–<?= number_format($lastResult) ?> of <?= number_format($filteredPatients) ?> patients</span>
          <?php if ($totalPages > 1): ?><nav class="pagination" aria-label="Patient pages">
            <a class="page-link <?= $page <= 1 ? 'disabled' : '' ?>" href="<?= h(patientPageUrl(max(1, $page - 1), $search, $selectedStatus, $selectedDepartment)) ?>" aria-label="Previous page">‹</a>
            <?php for ($pageNumber = 1; $pageNumber <= $totalPages; $pageNumber++): ?><a class="page-link <?= $pageNumber === $page ? 'current' : '' ?>" href="<?= h(patientPageUrl($pageNumber, $search, $selectedStatus, $selectedDepartment)) ?>" <?= $pageNumber === $page ? 'aria-current="page"' : '' ?>><?= $pageNumber ?></a><?php endfor; ?>
            <a class="page-link <?= $page >= $totalPages ? 'disabled' : '' ?>" href="<?= h(patientPageUrl(min($totalPages, $page + 1), $search, $selectedStatus, $selectedDepartment)) ?>" aria-label="Next page">›</a>
          </nav><?php endif; ?>
        </div>
      </section>
      <footer class="footer">HMS Hospital Management System · Patient records are confidential</footer>
    </main>
  </div>

  <section class="modal-backdrop" id="patient-modal" aria-label="Patient form" <?= $formOpen || $autoOpenAdd ? '' : 'hidden' ?>>
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="patient-modal-title">
      <header class="modal-header"><h2 id="patient-modal-title"><?= $formValues['patient_id'] !== '' ? 'Edit Patient' : 'Add Patient' ?></h2><button class="close-button" id="patient-modal-close" type="button" aria-label="Close form">×</button></header>
      <form class="patient-form" method="post" action="patient-records.php<?= $search !== '' || $selectedStatus !== '' || $selectedDepartment > 0 ? '?' . h(http_build_query(['search' => $search, 'status' => $selectedStatus, 'department' => $selectedDepartment])) : '' ?>">
        <input type="hidden" name="action" value="save_patient"><input type="hidden" name="csrf_token" value="<?= h($_SESSION['patient_records_csrf']) ?>"><input type="hidden" name="patient_id" id="form-patient-id" value="<?= h($formValues['patient_id']) ?>">
        <div class="field"><label for="full-name">Patient name *</label><input id="full-name" name="full_name" maxlength="150" required value="<?= h($formValues['full_name']) ?>"></div>
        <div class="field"><label for="email">Email</label><input id="email" name="email" type="email" maxlength="254" value="<?= h($formValues['email']) ?>"></div>
        <div class="field"><label for="date-of-birth">Date of birth *</label><div class="date-input"><svg class="date-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg><input id="date-of-birth" name="date_of_birth" type="date" max="<?= h(date('Y-m-d', strtotime('-1 day'))) ?>" required value="<?= h($formValues['date_of_birth']) ?>"></div></div>
        <div class="field"><label for="gender">Gender *</label><select id="gender" name="gender" required><option value="">Select gender</option><?php foreach ($genderOptions as $genderOption): ?><option value="<?= h($genderOption) ?>" <?= $formValues['gender'] === $genderOption ? 'selected' : '' ?>><?= h($genderOption) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="phone">Phone *</label><input id="phone" name="phone" maxlength="30" required value="<?= h($formValues['phone']) ?>"></div>
        <div class="field"><label for="status">Patient status</label><select id="status" name="status"><?php foreach ($statusOptions as $statusOption): ?><option value="<?= h($statusOption) ?>" <?= $formValues['status'] === $statusOption ? 'selected' : '' ?>><?= h($statusOption) ?></option><?php endforeach; ?></select></div>
        <div class="field full"><label for="address">Address</label><input id="address" name="address" maxlength="255" value="<?= h($formValues['address']) ?>"></div>
        <div class="field"><label for="medical-condition">Medical condition</label><input id="medical-condition" name="medical_condition" maxlength="150" value="<?= h($formValues['medical_condition']) ?>"></div>
        <div class="field"><label for="last-visit">Last visit</label><div class="date-input"><svg class="date-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg><input id="last-visit" name="last_visit" type="date" max="<?= h(date('Y-m-d')) ?>" value="<?= h($formValues['last_visit']) ?>"></div></div>
        <div class="field"><label for="blood-type">Blood type</label><select id="blood-type" name="blood_type"><option value="">Not specified</option><?php foreach (['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'] as $bloodType): ?><option value="<?= h($bloodType) ?>" <?= $formValues['blood_type'] === $bloodType ? 'selected' : '' ?>><?= h($bloodType) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="emergency-contact-name">Emergency contact</label><input id="emergency-contact-name" name="emergency_contact_name" maxlength="150" value="<?= h($formValues['emergency_contact_name']) ?>"></div>
        <div class="field"><label for="emergency-contact-phone">Emergency contact phone</label><input id="emergency-contact-phone" name="emergency_contact_phone" maxlength="30" value="<?= h($formValues['emergency_contact_phone']) ?>"></div>
        <div class="field full"><label for="allergies">Allergies</label><textarea id="allergies" name="allergies"><?= h($formValues['allergies']) ?></textarea></div>
        <div class="form-actions"><button class="secondary-button" id="patient-modal-cancel" type="button">Cancel</button><button class="primary-button" type="submit">Save Patient</button></div>
      </form>
    </div>
  </section>
  <section class="modal-backdrop" id="details-modal" aria-label="Patient details" hidden>
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="details-title">
      <header class="modal-header"><h2 id="details-title">Patient Details</h2><button class="close-button" id="details-close" type="button" aria-label="Close details">×</button></header>
      <div class="details-grid" id="details-content"></div>
    </div>
  </section>
  <script>
    (() => {
      const sidebar = document.querySelector("#sidebar");
      const menuToggle = document.querySelector("#menu-toggle");
      const sidebarBackdrop = document.querySelector("#sidebar-backdrop");
      const patientModal = document.querySelector("#patient-modal");
      const detailsModal = document.querySelector("#details-modal");
      const form = patientModal.querySelector("form");
      const openPatientModal = () => {
        patientModal.hidden = false;
        document.querySelector("#full-name").focus();
      };
      const closePatientModal = () => { patientModal.hidden = true; };
      const openDetails = (patient) => {
        const fields = [
          ["Patient ID", "patient_number"], ["Name", "full_name"], ["Date of birth", "date_of_birth"],
          ["Gender", "gender"], ["Email", "email"], ["Phone", "phone"], ["Status", "status"],
          ["Medical condition", "medical_condition"], ["Last visit", "last_visit"], ["Blood type", "blood_type"],
          ["Address", "address"], ["Allergies", "allergies"], ["Emergency contact", "emergency_contact_name"],
          ["Emergency contact phone", "emergency_contact_phone"]
        ];
        const content = document.querySelector("#details-content");
        content.replaceChildren();
        fields.forEach(([label, key]) => {
          const item = document.createElement("div");
          item.className = "detail-item" + (["address", "allergies"].includes(key) ? " full" : "");
          const title = document.createElement("strong");
          title.textContent = label;
          const value = document.createElement("span");
          value.textContent = patient[key] || "Not recorded";
          item.append(title, value);
          content.append(item);
        });
        detailsModal.hidden = false;
        document.querySelector("#details-close").focus();
      };
      document.querySelector("#add-patient-button").addEventListener("click", () => {
        form.reset();
        document.querySelector("#form-patient-id").value = "";
        document.querySelector("#patient-modal-title").textContent = "Add Patient";
        openPatientModal();
      });
      document.querySelector("#patient-modal-close").addEventListener("click", closePatientModal);
      document.querySelector("#patient-modal-cancel").addEventListener("click", closePatientModal);
      document.querySelectorAll(".view-patient").forEach((button) => {
        button.addEventListener("click", () => openDetails(JSON.parse(button.dataset.patient)));
      });
      document.querySelectorAll(".edit-patient").forEach((button) => {
        button.addEventListener("click", () => {
          const patient = JSON.parse(button.dataset.patient);
          Object.keys(patient).forEach((key) => {
            const input = form.elements.namedItem(key);
            if (input) input.value = patient[key] || "";
          });
          document.querySelector("#form-patient-id").value = patient.id;
          document.querySelector("#patient-modal-title").textContent = "Edit Patient";
          openPatientModal();
        });
      });
      document.querySelector("#details-close").addEventListener("click", () => { detailsModal.hidden = true; });
      [patientModal, detailsModal].forEach((modal) => {
        modal.addEventListener("click", (event) => {
          if (event.target === modal) modal.hidden = true;
        });
      });
      menuToggle.addEventListener("click", () => {
        const open = !sidebar.classList.contains("open");
        sidebar.classList.toggle("open", open);
        sidebarBackdrop.hidden = !open;
        menuToggle.setAttribute("aria-expanded", String(open));
      });
      sidebarBackdrop.addEventListener("click", () => {
        sidebar.classList.remove("open");
        sidebarBackdrop.hidden = true;
        menuToggle.setAttribute("aria-expanded", "false");
      });
      document.addEventListener("keydown", (event) => {
        if (event.key === "Escape") {
          patientModal.hidden = true;
          detailsModal.hidden = true;
          sidebar.classList.remove("open");
          sidebarBackdrop.hidden = true;
          menuToggle.setAttribute("aria-expanded", "false");
        }
      });
    })();
  </script>
</body>
</html>
