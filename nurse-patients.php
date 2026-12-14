<?php
session_start();
require_once __DIR__ . '/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'nurse') {
    header('Location: index.html');
    exit;
}

$patientColumns = [];
$patientColumnTypes = [];
foreach ($pdo->query('SHOW COLUMNS FROM patients')->fetchAll() as $column) {
    $patientColumns[$column['Field']] = true;
    $patientColumnTypes[$column['Field']] = $column['Type'];
}

function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function nursePatientsUrl($page, $status, $search): string
{
    return '?' . http_build_query(['page' => $page, 'status' => $status, 'q' => $search]);
}

$nurseId = (int)$_SESSION['user_id'];
$staffStmt = $pdo->prepare("SELECT id FROM staff WHERE user_id = ? AND staff_type = 'nurse' LIMIT 1");
$staffStmt->execute([$nurseId]);
$nurseStaffId = (int)$staffStmt->fetchColumn();
$nurseName = $_SESSION['user_name'] ?? 'Nurse';
$nameParts = preg_split('/\s+/', trim((string)$nurseName));
$initials = '';
foreach (array_slice($nameParts, 0, 2) as $part) {
    if ($part !== '') {
        $initials .= strtoupper(substr($part, 0, 1));
    }
}
if ($initials === '') {
    $initials = 'NU';
}

$careStatuses = ['Admitted', 'Critical', 'Discharged', 'Outpatient', 'Stable', 'Recovering'];
$filters = ['All', 'Admitted', 'Critical', 'Discharged', 'Outpatient'];
if (empty($_SESSION['nurse_patients_csrf'])) {
    $_SESSION['nurse_patients_csrf'] = bin2hex(random_bytes(32));
}

$message = $_SESSION['nurse_patients_flash'] ?? '';
$messageType = $_SESSION['nurse_patients_flash_type'] ?? 'success';
unset($_SESSION['nurse_patients_flash'], $_SESSION['nurse_patients_flash_type']);
$formError = '';
$openModal = '';
$newPatient = [
    'full_name' => '',
    'date_of_birth' => '',
    'gender' => '',
    'phone' => '',
    'email' => '',
    'medical_condition' => '',
    'care_status' => 'Outpatient',
    'ward' => ''
];
$careFormValues = ['patient_id' => '', 'care_status' => 'Outpatient', 'ward' => ''];
$vitalsFormValues = [
    'patient_id' => '',
    'temperature_c' => '',
    'systolic_bp' => '',
    'diastolic_bp' => '',
    'heart_rate' => '',
    'respiratory_rate' => '',
    'oxygen_saturation' => '',
    'weight_kg' => '',
    'notes' => ''
];
$genders = ['Female', 'Male', 'Other'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $openModal = [
        'add_patient' => 'add-patient-modal',
        'update_care' => 'care-modal',
        'record_vitals' => 'vitals-modal'
    ][$action] ?? '';
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['nurse_patients_csrf'], $token)) {
        http_response_code(400);
        $formError = 'Your form session expired. Reload the page and try again.';
    } elseif ($action === 'add_patient') {
        $openModal = 'add-patient-modal';
        foreach ($newPatient as $field => $default) {
            $newPatient[$field] = is_string($_POST[$field] ?? null) ? trim($_POST[$field]) : $default;
        }
        $birthDate = DateTimeImmutable::createFromFormat('!Y-m-d', $newPatient['date_of_birth']);
        $birthDateErrors = DateTimeImmutable::getLastErrors();
        $birthDateValid = $birthDate
            && (!$birthDateErrors || (!$birthDateErrors['warning_count'] && !$birthDateErrors['error_count']))
            && $birthDate->format('Y-m-d') === $newPatient['date_of_birth']
            && $birthDate < new DateTimeImmutable('today');

        if ($newPatient['full_name'] === '' || strlen($newPatient['full_name']) > 150
            || !$birthDateValid || !in_array($newPatient['gender'], $genders, true)
            || $newPatient['phone'] === '' || strlen($newPatient['phone']) > 30
            || strlen($newPatient['email']) > 254
            || ($newPatient['email'] !== '' && !filter_var($newPatient['email'], FILTER_VALIDATE_EMAIL))
            || strlen($newPatient['medical_condition']) > 150
            || !in_array($newPatient['care_status'], $careStatuses, true)
            || strlen($newPatient['ward']) > 80) {
            $formError = 'Check the patient details and correct any invalid or missing values.';
        } else {
            $admittedAt = in_array($newPatient['care_status'], ['Admitted', 'Critical'], true)
                ? date('Y-m-d H:i:s')
                : null;
            $gender = $newPatient['gender'];
            if (preg_match("/enum\\('female'/i", $patientColumnTypes['gender'] ?? '')) {
                $gender = strtolower($gender);
            }
            $patientData = [
                'full_name' => $newPatient['full_name'],
                'date_of_birth' => $birthDate->format('Y-m-d'),
                'gender' => $gender,
                'phone' => $newPatient['phone'],
                'email' => $newPatient['email'] !== '' ? $newPatient['email'] : null,
                'medical_condition' => $newPatient['medical_condition'] !== '' ? $newPatient['medical_condition'] : null,
                'status' => 'New Patient',
                'care_status' => $newPatient['care_status'],
                'ward' => $newPatient['ward'] !== '' ? $newPatient['ward'] : null,
                'admitted_at' => $admittedAt,
                'created_by' => $nurseId
            ];
            if (isset($patientColumns['patient_number'])) {
                $patientData['patient_number'] = 'PAT-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(4)));
            }
            $patientData = array_filter(
                $patientData,
                static function ($value, $column) use ($patientColumns) {
                    return isset($patientColumns[$column]);
                },
                ARRAY_FILTER_USE_BOTH
            );
            $insertColumns = array_keys($patientData);
            $quotedColumns = array_map(static function ($column) {
                return '`' . str_replace('`', '``', $column) . '`';
            }, $insertColumns);
            $insert = $pdo->prepare(
                'INSERT INTO patients (' . implode(', ', $quotedColumns) . ') VALUES (' .
                implode(', ', array_fill(0, count($insertColumns), '?')) . ')'
            );
            if (in_array($newPatient['care_status'], ['Admitted', 'Critical'], true) && !$nurseStaffId) {
                $formError = 'Your nurse staff profile is not set up for patient assignments.';
            } else {
                $pdo->beginTransaction();
                try {
                    $insert->execute(array_values($patientData));
                    $newPatientId = (int)$pdo->lastInsertId();
                    if (in_array($newPatient['care_status'], ['Admitted', 'Critical'], true)) {
                        $admission = $pdo->prepare(
                            'INSERT INTO admissions (patient_id, attending_staff_id, admitted_at, admission_reason, status)
                             VALUES (?, ?, ?, ?, \'admitted\')'
                        );
                        $admission->execute([
                            $newPatientId,
                            $nurseStaffId,
                            $admittedAt,
                            $newPatient['medical_condition'] !== '' ? $newPatient['medical_condition'] : null
                        ]);
                    }
                    $pdo->commit();
                } catch (PDOException $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }
            }
            if ($formError !== '') {
                $message = $formError;
                $messageType = 'error';
            } else {
            $_SESSION['nurse_patients_flash'] = 'Patient added successfully.';
            header('Location: nurse-patients.php');
            exit;
            }
        }
    } elseif ($action === 'update_care') {
        $patientId = filter_var($_POST['patient_id'] ?? null, FILTER_VALIDATE_INT);
        $careStatus = is_string($_POST['care_status'] ?? null) ? $_POST['care_status'] : '';
        $ward = is_string($_POST['ward'] ?? null) ? trim($_POST['ward']) : '';
        $careFormValues = [
            'patient_id' => $patientId ? (string)$patientId : '',
            'care_status' => $careStatus,
            'ward' => $ward
        ];
        if (!$patientId || !in_array($careStatus, $careStatuses, true) || strlen($ward) > 80) {
            $formError = 'Choose a valid care status and ward.';
        } else {
            $currentPatient = $pdo->prepare('SELECT care_status, admitted_at, discharged_at FROM patients WHERE id = ?');
            $currentPatient->execute([$patientId]);
            $current = $currentPatient->fetch();
            if (!$current) {
                $formError = 'The selected patient could not be found.';
            } else {
                $activeAdmissionStmt = $pdo->prepare(
                    "SELECT id, attending_staff_id
                     FROM admissions
                     WHERE patient_id = ? AND status = 'admitted'
                     ORDER BY id DESC LIMIT 1"
                );
                $activeAdmissionStmt->execute([$patientId]);
                $activeAdmission = $activeAdmissionStmt->fetch();
                if ($activeAdmission && (!$nurseStaffId
                    || ($activeAdmission['attending_staff_id'] !== null
                        && (int)$activeAdmission['attending_staff_id'] !== $nurseStaffId))) {
                    $formError = 'This patient is assigned to another nurse. Contact hospital administration to change the assignment.';
                } elseif (in_array($careStatus, ['Admitted', 'Critical'], true) && !$nurseStaffId) {
                    $formError = 'Your nurse staff profile is not set up for patient assignments.';
                } else {
                $wasAdmitted = in_array($current['care_status'], ['Admitted', 'Critical'], true);
                $isAdmitted = in_array($careStatus, ['Admitted', 'Critical'], true);
                $admittedAt = $isAdmitted && !$wasAdmitted
                    ? date('Y-m-d H:i:s')
                    : $current['admitted_at'];
                $dischargedAt = $careStatus === 'Discharged'
                    ? date('Y-m-d H:i:s')
                    : ($current['care_status'] === 'Discharged' ? null : $current['discharged_at']);
                $pdo->beginTransaction();
                try {
                    $update = $pdo->prepare(
                        'UPDATE patients SET care_status = ?, ward = ?, admitted_at = ?, discharged_at = ? WHERE id = ?'
                    );
                    $update->execute([
                        $careStatus,
                        $ward !== '' ? $ward : null,
                        $admittedAt,
                        $dischargedAt,
                        $patientId
                    ]);
                    if ($isAdmitted && !$activeAdmission) {
                        $admission = $pdo->prepare(
                            'INSERT INTO admissions (patient_id, attending_staff_id, admitted_at, admission_reason, status)
                             VALUES (?, ?, ?, ?, \'admitted\')'
                        );
                        $admission->execute([$patientId, $nurseStaffId, $admittedAt, null]);
                    } elseif ($activeAdmission && (int)($activeAdmission['attending_staff_id'] ?? 0) === 0) {
                        $assign = $pdo->prepare('UPDATE admissions SET attending_staff_id = ? WHERE id = ?');
                        $assign->execute([$nurseStaffId, (int)$activeAdmission['id']]);
                    }
                    if ($careStatus === 'Discharged' && $activeAdmission) {
                        $discharge = $pdo->prepare(
                            'UPDATE admissions SET status = \'discharged\', discharged_at = ?
                             WHERE id = ? AND attending_staff_id = ? AND status = \'admitted\''
                        );
                        $discharge->execute([$dischargedAt, (int)$activeAdmission['id'], $nurseStaffId]);
                    }
                    $pdo->commit();
                } catch (PDOException $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }
                $_SESSION['nurse_patients_flash'] = 'Patient care status updated.';
                header('Location: nurse-patients.php');
                exit;
                }
            }
        }
    } elseif ($action === 'record_vitals') {
        $patientId = filter_var($_POST['patient_id'] ?? null, FILTER_VALIDATE_INT);
        $vitalsFormValues['patient_id'] = $patientId ? (string)$patientId : '';
        $vitalRanges = [
            'temperature_c' => [30, 45],
            'systolic_bp' => [50, 300],
            'diastolic_bp' => [30, 200],
            'heart_rate' => [20, 250],
            'respiratory_rate' => [5, 80],
            'oxygen_saturation' => [50, 100],
            'weight_kg' => [0.1, 500]
        ];
        $vitalValues = [];
        $vitalsValid = (bool)$patientId;
        foreach ($vitalRanges as $field => $range) {
            $rawValue = is_string($_POST[$field] ?? null) ? trim($_POST[$field]) : '';
            $vitalsFormValues[$field] = $rawValue;
            if ($rawValue === '') {
                $vitalValues[$field] = null;
                continue;
            }
            if (!is_numeric($rawValue) || (float)$rawValue < $range[0] || (float)$rawValue > $range[1]) {
                $vitalsValid = false;
                $vitalValues[$field] = null;
            } else {
                $vitalValues[$field] = $rawValue;
            }
        }
        $notes = is_string($_POST['notes'] ?? null) ? trim($_POST['notes']) : '';
        $vitalsFormValues['notes'] = $notes;
        if ($vitalValues['systolic_bp'] !== null && $vitalValues['diastolic_bp'] !== null
            && (float)$vitalValues['systolic_bp'] <= (float)$vitalValues['diastolic_bp']) {
            $vitalsValid = false;
        }
        if (!$vitalsValid || !array_filter($vitalValues, static function ($value) {
            return $value !== null;
        }) || strlen($notes) > 1000) {
            $formError = 'Enter at least one valid vital sign. Check the allowed ranges, blood pressure order, and notes length.';
        } else {
            $patientExists = $pdo->prepare('SELECT COUNT(*) FROM patients WHERE id = ?');
            $patientExists->execute([$patientId]);
            if (!(int)$patientExists->fetchColumn()) {
                $formError = 'The selected patient could not be found.';
            } else {
                $insert = $pdo->prepare(
                    'INSERT INTO patient_vitals
                        (patient_id, recorded_by, temperature_c, systolic_bp, diastolic_bp, heart_rate, respiratory_rate, oxygen_saturation, weight_kg, notes)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $insert->execute([
                    $patientId,
                    $nurseId,
                    $vitalValues['temperature_c'],
                    $vitalValues['systolic_bp'],
                    $vitalValues['diastolic_bp'],
                    $vitalValues['heart_rate'],
                    $vitalValues['respiratory_rate'],
                    $vitalValues['oxygen_saturation'],
                    $vitalValues['weight_kg'],
                    $notes !== '' ? $notes : null
                ]);
                $_SESSION['nurse_patients_flash'] = 'Vital signs recorded.';
                header('Location: nurse-patients.php');
                exit;
            }
        }
    }
}

if ($formError !== '') {
    $message = $formError;
    $messageType = 'error';
}

$search = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
$status = trim(is_string($_GET['status'] ?? null) ? $_GET['status'] : 'All');
if (!in_array($status, $filters, true)) {
    $status = 'All';
}
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT);
$page = $page && $page > 0 ? $page : 1;
$perPage = 30;
$conditions = [];
$params = [];
if ($search !== '') {
    $conditions[] = '(p.full_name LIKE ? OR p.medical_condition LIKE ? OR p.phone LIKE ?)';
    $params[] = '%' . $search . '%';
    $params[] = '%' . $search . '%';
    $params[] = '%' . $search . '%';
}
if ($status !== 'All') {
    $conditions[] = 'p.care_status = ?';
    $params[] = $status;
}
$where = $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';
$countStmt = $pdo->prepare('SELECT COUNT(*) FROM patients p' . $where);
$countStmt->execute($params);
$matchingPatients = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($matchingPatients / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;
$patientStmt = $pdo->prepare(
    'SELECT p.id, p.full_name, p.date_of_birth, p.gender, p.phone, p.email, p.medical_condition,
            p.care_status, p.ward, p.admitted_at, p.discharged_at, p.last_visit,
            v.temperature_c, v.systolic_bp, v.diastolic_bp, v.heart_rate, v.respiratory_rate,
            v.oxygen_saturation, v.weight_kg, v.notes AS vitals_notes, v.recorded_at AS vitals_recorded_at
     FROM patients p
     LEFT JOIN patient_vitals v ON v.id = (
        SELECT pv.id FROM patient_vitals pv
        WHERE pv.patient_id = p.id
        ORDER BY pv.recorded_at DESC, pv.id DESC
        LIMIT 1
     )' . $where . '
     ORDER BY CASE WHEN p.care_status = \'Critical\' THEN 0 ELSE 1 END,
              p.full_name ASC, p.id DESC
     LIMIT ' . (int)$perPage . ' OFFSET ' . (int)$offset
);
$patientStmt->execute($params);
$patients = $patientStmt->fetchAll();

$stats = $pdo->query(
    "SELECT COUNT(*) AS total,
            COALESCE(SUM(care_status = 'Admitted'), 0) AS admitted,
            COALESCE(SUM(care_status = 'Discharged'), 0) AS discharged,
            COALESCE(SUM(care_status = 'Discharged' AND DATE(discharged_at) = CURDATE()), 0) AS discharged_today,
            COALESCE(SUM(care_status = 'Critical'), 0) AS critical,
            COALESCE(SUM(care_status = 'Outpatient'), 0) AS outpatient
     FROM patients"
)->fetch();
$unreadCount = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE recipient_id = ? AND read_at IS NULL');
$unreadCount->execute([$nurseId]);
$unreadMessages = (int)$unreadCount->fetchColumn();
$firstResult = $matchingPatients === 0 ? 0 : $offset + 1;
$lastResult = min($offset + $perPage, $matchingPatients);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#064a9b">
  <title>My Patients | HMS Hospital</title>
  <style>
    :root {
      color-scheme: light;
      font-family: Inter, "Segoe UI", Arial, sans-serif;
      color: #17243a;
      background: #f3f6fb;
      font-synthesis: none;
      text-rendering: optimizeLegibility;
      -webkit-font-smoothing: antialiased;
      --blue: #2874d6;
      --muted: #78859a;
      --line: #e8edf4;
      --shadow: 0 3px 12px rgba(30, 55, 88, .07);
    }
    * { box-sizing: border-box; }
    body { min-width: 320px; min-height: 100vh; margin: 0; }
    button, input, select, textarea { font: inherit; }
    a { color: inherit; }
    .app-shell { min-height: 100vh; display: grid; grid-template-columns: 184px minmax(0, 1fr); }
    .sidebar { position: sticky; top: 0; height: 100vh; display: flex; flex-direction: column; overflow-y: auto; padding: 17px 10px; color: #fff; background: linear-gradient(180deg,#064a9b,#083f83 72%,#073675); }
    .brand { display: flex; align-items: center; gap: 7px; padding: 0 4px; color: #fff; text-decoration: none; }
    .brand-mark { width: 37px; height: 40px; display: grid; place-items: center; }
    .brand-mark svg { width: 36px; height: 36px; }
    .brand-name { display: block; font-size: 23px; font-weight: 730; line-height: 1; }
    .brand-caption { display: block; margin-top: 3px; font-size: 8px; white-space: nowrap; }
    .profile { display: flex; align-items: center; gap: 9px; margin: 20px 2px; padding: 0 4px; }
    .avatar { width: 40px; height: 40px; flex: 0 0 auto; display: grid; place-items: center; border: 2px solid rgba(255,255,255,.75); border-radius: 50%; color: #11427e; background: linear-gradient(145deg,#e6f4ff,#9bc9ef); font-size: 12px; font-weight: 700; }
    .profile-copy { min-width: 0; }
    .profile h2 { overflow: hidden; margin: 0 0 3px; font-size: 11px; text-overflow: ellipsis; white-space: nowrap; }
    .profile p { margin: 0; color: #d3e2f5; font-size: 9px; }
    .online { display: inline-flex; align-items: center; gap: 5px; margin-top: 5px; color: #eff8ff; font-size: 9px; }
    .online::before { width: 6px; height: 6px; border-radius: 50%; background: #56d47a; content: ""; }
    .nav-list { display: grid; gap: 3px; margin: 0; padding: 0; list-style: none; }
    .nav-link { min-height: 35px; display: flex; align-items: center; gap: 9px; padding: 0 9px; border-radius: 7px; color: #e0eaf8; font-size: 10px; text-decoration: none; }
    .nav-link svg { width: 17px; height: 17px; flex: 0 0 auto; }
    .nav-link:hover { color: #fff; background: rgba(255,255,255,.1); }
    .nav-link.active { color: #fff; background: #438ce3; box-shadow: 0 5px 14px rgba(20,66,133,.25); }
    .nav-label { flex: 1; }
    .nav-count { min-width: 17px; height: 17px; display: grid; place-items: center; border-radius: 50%; color: #fff; background: #e83f50; font-size: 9px; font-weight: 700; }
    .sidebar-bottom { margin-top: auto; padding-top: 10px; }
    .sidebar-divider { height: 1px; margin: 0 6px 8px; background: rgba(255,255,255,.2); }
    .main { min-width: 0; padding: 18px 22px 10px; }
    .topbar { min-height: 58px; display: flex; align-items: center; justify-content: space-between; gap: 16px; margin: 0 1px 14px; }
    .page-title h1 { margin: 0; color: #121d43; font-size: 23px; font-weight: 760; letter-spacing: -.4px; }
    .page-title p { margin: 4px 0 0; color: #59657b; font-size: 12px; }
    .wave { color: #e9aa31; }
    .top-actions { display: flex; align-items: center; gap: 13px; }
    .search { position: relative; }
    .search svg { position: absolute; top: 50%; left: 11px; width: 17px; height: 17px; color: #64748b; transform: translateY(-50%); pointer-events: none; }
    .search input { width: min(320px, 30vw); height: 38px; padding: 0 12px 0 36px; border: 1px solid #dfe5ed; border-radius: 10px; outline: none; color: #243248; background: #fff; box-shadow: var(--shadow); font-size: 11px; }
    .search input:focus, .patient-form input:focus, .patient-form select:focus, .vitals-form input:focus, .vitals-form textarea:focus { border-color: #4285d1; box-shadow: 0 0 0 3px rgba(40,103,199,.12); }
    .top-button { position: relative; width: 30px; height: 32px; display: grid; place-items: center; border: 0; border-radius: 7px; color: #34445c; background: transparent; cursor: pointer; }
    .top-button:hover { color: var(--blue); background: #eaf1fa; }
    .top-button svg { width: 19px; height: 19px; }
    .notification-count { position: absolute; top: -1px; right: -2px; min-width: 15px; height: 15px; display: grid; place-items: center; padding: 0 3px; border: 1px solid #fff; border-radius: 10px; color: #fff; background: #e83f50; font-size: 8px; font-weight: 700; }
    .top-date { color: #49566b; font-size: 10px; white-space: nowrap; }
    .menu-toggle { display: none; }
    .summary-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; margin-bottom: 13px; }
    .summary-card { min-width: 0; min-height: 104px; display: flex; align-items: center; gap: 11px; padding: 13px 12px; border: 1px solid #edf1f6; border-radius: 11px; background: #fff; box-shadow: var(--shadow); }
    .summary-icon { width: 43px; height: 43px; flex: 0 0 auto; display: grid; place-items: center; border-radius: 50%; color: #2874c9; background: #e8f1ff; }
    .summary-icon svg { width: 23px; height: 23px; }
    .summary-icon.green { color: #21865f; background: #e4f4ed; }
    .summary-icon.orange { color: #c77a25; background: #fff1e0; }
    .summary-icon.red { color: #d94d58; background: #ffeaeb; }
    .summary-copy { min-width: 0; }
    .summary-copy h2 { margin: 0 0 4px; color: #4a5669; font-size: 11px; font-weight: 550; }
    .summary-number { color: #18243a; font-size: 28px; font-weight: 750; line-height: 1; }
    .summary-note { display: block; margin-top: 7px; color: #3376ba; font-size: 9px; font-weight: 600; }
    .toolbar { min-height: 58px; display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 13px; padding: 9px 12px; border: 1px solid #edf1f6; border-radius: 11px; background: #fff; box-shadow: var(--shadow); }
    .filter-group { min-width: 0; display: flex; align-items: center; gap: 8px; }
    .filter-label { color: #59667b; font-size: 11px; font-weight: 650; white-space: nowrap; }
    .filters { display: flex; flex-wrap: wrap; gap: 7px; }
    .filter { min-height: 34px; display: inline-flex; align-items: center; gap: 6px; padding: 0 12px; border: 1px solid #d8dee8; border-radius: 8px; color: #344258; background: #fff; font-size: 10px; font-weight: 600; text-decoration: none; white-space: nowrap; }
    .filter:hover { border-color: #2e67c8; color: #2e67c8; }
    .filter.active { border-color: #2e67c8; color: #fff; background: #2e67c8; }
    .filter-count { opacity: .8; font-size: 9px; }
    .button { min-height: 35px; display: inline-flex; align-items: center; justify-content: center; gap: 6px; padding: 0 12px; border: 1px solid #d6deea; border-radius: 7px; color: #28578f; background: #fff; font-size: 10px; font-weight: 650; text-decoration: none; cursor: pointer; white-space: nowrap; }
    .button:hover { border-color: #2e67c8; color: #2e67c8; }
    .button-primary { border-color: #2e67c8; color: #fff; background: #2e67c8; }
    .button-primary:hover { border-color: #2158b5; color: #fff; background: #2158b5; }
    .button svg { width: 15px; height: 15px; }
    .panel { min-width: 0; overflow: hidden; border: 1px solid #edf0f5; border-radius: 11px; background: #fff; box-shadow: var(--shadow); }
    .table-wrap { width: 100%; overflow-x: auto; }
    table { width: 100%; border-collapse: collapse; text-align: left; }
    thead { background: #f8f9fb; }
    th { padding: 12px 11px; color: #596579; font-size: 10px; font-weight: 650; white-space: nowrap; }
    td { padding: 10px 11px; border-top: 1px solid #edf0f4; color: #344258; font-size: 10px; white-space: nowrap; }
    tbody tr:hover { background: #fbfcfe; }
    .patient-cell { display: inline-flex; align-items: center; gap: 8px; color: #263147; font-weight: 650; }
    .patient-avatar { width: 34px; height: 34px; display: grid; place-items: center; border-radius: 50%; color: #365c95; background: #e7edf7; font-size: 10px; font-weight: 700; }
    .muted { color: #8994a4; }
    .condition { max-width: 175px; overflow: hidden; text-overflow: ellipsis; }
    .status { display: inline-flex; align-items: center; justify-content: center; min-width: 86px; padding: 6px 10px; border-radius: 20px; color: #187a57; background: #dff2e8; font-size: 9px; font-weight: 700; }
    .status.critical { color: #fff; background: #e34b53; }
    .status.discharged { color: #536176; background: #eef1f5; }
    .status.outpatient { color: #8b5c13; background: #fff0d9; }
    .status.recovering { color: #fff; background: #438ce3; }
    .status.stable { color: #187a57; background: #dff2e8; }
    .actions { display: flex; align-items: center; gap: 6px; }
    .table-button { min-height: 30px; padding: 0 10px; }
    .empty-state { padding: 42px 12px; color: #78859a; font-size: 11px; text-align: center; }
    .table-footer { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 11px 13px; color: #657187; font-size: 10px; }
    .pagination { display: flex; gap: 5px; }
    .page-link { min-width: 29px; height: 29px; display: grid; place-items: center; padding: 0 7px; border: 1px solid #dce2eb; border-radius: 7px; color: #344258; background: #fff; font-size: 10px; text-decoration: none; }
    .page-link.current, .page-link:hover { border-color: #2e67c8; color: #fff; background: #2e67c8; }
    .page-link.disabled { color: #aab3c0; background: #f6f7f9; pointer-events: none; }
    .flash { margin: 0 0 12px; padding: 10px 12px; border-radius: 7px; color: #21734f; background: #e5f5ec; font-size: 11px; }
    .flash.error { color: #a1323e; background: #fff0f1; }
    .footer { padding: 13px 0 0; color: #8994a4; font-size: 9px; text-align: center; }
    .modal-backdrop { position: fixed; z-index: 60; inset: 0; display: grid; place-items: center; padding: 16px; background: rgba(12,22,44,.48); }
    .modal-backdrop[hidden] { display: none; }
    .modal { width: min(640px, 100%); max-height: calc(100vh - 32px); overflow-y: auto; border-radius: 11px; background: #fff; box-shadow: 0 18px 50px rgba(20,40,70,.24); }
    .modal-header { position: sticky; top: 0; z-index: 1; display: flex; align-items: center; justify-content: space-between; padding: 14px 16px; border-bottom: 1px solid var(--line); background: #fff; }
    .modal-header h2 { margin: 0; color: #17243a; font-size: 15px; }
    .close-button { width: 30px; height: 30px; border: 0; border-radius: 6px; color: #657187; background: #f1f4f8; font-size: 18px; cursor: pointer; }
    .patient-form, .vitals-form, .care-form { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 11px; padding: 16px; }
    .field { display: grid; gap: 5px; min-width: 0; }
    .field.full { grid-column: 1 / -1; }
    .field label { color: #4b5870; font-size: 10px; font-weight: 700; }
    .patient-form input, .patient-form select, .vitals-form input, .vitals-form textarea, .care-form input, .care-form select { width: 100%; min-height: 37px; padding: 8px 9px; border: 1px solid #dfe6ef; border-radius: 6px; outline: none; color: #263248; background: #fff; font-size: 11px; }
    .vitals-form textarea { min-height: 70px; resize: vertical; }
    .field-help { color: #7b8798; font-size: 9px; line-height: 1.4; }
    .form-actions { grid-column: 1 / -1; display: flex; justify-content: flex-end; gap: 8px; padding-top: 3px; }
    .detail-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; padding: 16px; }
    .detail-item { display: grid; gap: 4px; min-width: 0; }
    .detail-item.full { grid-column: 1 / -1; }
    .detail-item strong { color: #718096; font-size: 9px; letter-spacing: .4px; text-transform: uppercase; }
    .detail-item span { overflow-wrap: anywhere; color: #263248; font-size: 11px; }
    @media (max-width: 1120px) {
      .main { padding-right: 14px; padding-left: 14px; }
      .summary-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
      .top-actions { gap: 7px; }
      .filter-group { align-items: flex-start; flex-direction: column; }
    }
    @media (max-width: 760px) {
      .app-shell { display: block; }
      .sidebar { position: fixed; z-index: 40; left: 0; top: 0; width: 255px; transform: translateX(-105%); transition: transform .2s ease; }
      .sidebar.open { transform: translateX(0); }
      .sidebar-backdrop { position: fixed; z-index: 30; inset: 0; display: block; border: 0; background: rgba(12,27,46,.42); }
      .sidebar-backdrop[hidden] { display: none; }
      .main { padding: 12px 11px; }
      .topbar { justify-content: flex-start; gap: 7px; }
      .menu-toggle { display: grid; flex: 0 0 auto; }
      .page-title { flex: 1; min-width: 0; }
      .page-title h1 { font-size: 18px; }
      .page-title p { font-size: 10px; }
      .search input { width: min(185px, 34vw); }
      .top-actions { gap: 2px; }
      .top-date { display: none; }
      .summary-grid { gap: 7px; }
      .summary-card { min-height: 84px; gap: 8px; padding: 10px 8px; }
      .summary-icon { width: 35px; height: 35px; }
      .summary-icon svg { width: 19px; height: 19px; }
      .summary-copy h2 { font-size: 10px; }
      .summary-number { font-size: 23px; }
      .toolbar { align-items: stretch; flex-direction: column; }
      .filter-group { align-items: flex-start; }
      .filters { width: 100%; overflow-x: auto; flex-wrap: nowrap; padding-bottom: 2px; }
      .filter { flex: 0 0 auto; }
      .button-primary { width: 100%; }
      .table-footer { align-items: flex-start; flex-direction: column; }
      .pagination { align-self: flex-end; }
    }
    @media (max-width: 430px) {
      .summary-grid { grid-template-columns: 1fr; }
      .summary-card { min-height: 74px; }
      .search input { width: 130px; }
      .patient-form, .vitals-form, .care-form, .detail-grid { grid-template-columns: 1fr; }
      .field.full, .form-actions, .detail-item.full { grid-column: auto; }
    }
    @media (prefers-reduced-motion: reduce) { *, *::before, *::after { scroll-behavior: auto !important; transition-duration: .01ms !important; } }
  </style>
  <link rel="stylesheet" href="dashboard-sidebar.css">
  <script src="messages-nav.js" defer></script>
</head>
<body data-user-role="nurse">
  <div class="app-shell">
    <aside class="sidebar" id="sidebar" aria-label="Nurse navigation">
      <a class="brand" href="nurse dashboard.php" aria-label="HMS Hospital nurse dashboard">
        <span class="brand-mark" aria-hidden="true"><svg viewBox="0 0 36 36" fill="none"><path d="M18 2 31 6v11c0 8.5-5.3 13.7-13 17C10.3 30.7 5 25.5 5 17V6L18 2Z" fill="currentColor"/><path d="M16 8h4v7h7v4h-7v7h-4v-7H9v-4h7V8Z" fill="#0752ab"/></svg></span>
        <span><span class="brand-name">HMS</span><span class="brand-caption">Hospital Management System</span></span>
      </a>
      <div class="profile">
        <div class="avatar" aria-hidden="true"><?= h($initials) ?></div>
        <div class="profile-copy"><h2><?= h($nurseName) ?></h2><p>Staff Nurse</p><span class="online">Online</span></div>
      </div>
      <nav aria-label="Nurse navigation">
        <ul class="nav-list">
          <li><a class="nav-link" href="nurse dashboard.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7h-6v7H4a1 1 0 0 1-1-1V10Z" fill="currentColor"/></svg><span class="nav-label">Dashboard</span></a></li>
          <li><a class="nav-link active" href="nurse-patients.php" aria-current="page"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><circle cx="17" cy="9" r="2.5" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-5a5 5 0 0 1 5 5h-3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">My Patients</span></a></li>
          <li><a class="nav-link" href="nurse-appointments.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Appointments</span></a></li>
          <li><a class="nav-link" href="nurse-medications.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M8 5a4 4 0 0 0-5.7 5.7l10 10A4 4 0 0 0 18 15L8 5Zm-4 5 5.7-5.7" stroke="currentColor" stroke-width="2"/><path d="m15 6 3-3 3 3-9 9-3-3 3-3" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg><span class="nav-label">Medications</span></a></li>
          <li><a class="nav-link" href="nurse-tasks.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="4" y="3" width="16" height="18" rx="2" stroke="currentColor" stroke-width="2"/><path d="m8 9 2 2 4-4m-6 9h8" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="nav-label">Tasks</span></a></li>
          <li><a class="nav-link" href="nurse-reports.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 20V11m8 9V4m8 16v-6" stroke="currentColor" stroke-width="3" stroke-linecap="round"/><path d="M2 21h20" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Reports</span></a></li>
          <li><a class="nav-link" href="nurse-messages.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 5h16v12H9l-5 4V5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 10h8m-8 4h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Messages</span><?php if ($unreadMessages): ?><span class="nav-count"><?= number_format($unreadMessages) ?></span><?php endif; ?></a></li>
        </ul>
      </nav>
      <div class="sidebar-bottom">
        <div class="sidebar-divider"></div>
        <a class="nav-link" href="nurse-settings.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 3 2 1 2-.3 1 2 2 1-.3 2 1 2-1 2 .3 2-2 1-1 2-2-.3-2 1-2-1-2 .3-1-2-2-1 .3-2-1-2 1-2-.3-2 2-1 1-2 2 .3 2-1Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Settings</span></a>
        <a class="nav-link" href="logout.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5m5-4 4-4-4-4m4 4H9" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="nav-label">Logout</span></a>
      </div>
    </aside>
    <button class="sidebar-backdrop" id="sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>

    <main class="main">
      <header class="topbar">
        <button class="top-button menu-toggle" id="menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false" aria-controls="sidebar"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        <div class="page-title"><h1>MY PATIENTS</h1><p>Welcome back, <?= h($nurseName) ?> <span class="wave" aria-hidden="true">👋</span></p></div>
        <div class="top-actions">
          <form class="search" method="get" role="search">
            <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="11" cy="11" r="7" stroke="currentColor" stroke-width="2"/><path d="m20 20-4-4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
            <input name="q" value="<?= h($search) ?>" placeholder="Search patients, condition, phone..." aria-label="Search patients">
            <?php if ($status !== 'All'): ?><input type="hidden" name="status" value="<?= h($status) ?>"><?php endif; ?>
          </form>
          <button class="top-button" type="button" aria-label="<?= number_format($unreadMessages) ?> unread messages" onclick="window.location.href='messages.php'"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9Zm-8 12h4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg><?php if ($unreadMessages): ?><span class="notification-count" aria-hidden="true"><?= number_format($unreadMessages) ?></span><?php endif; ?></button>
          <button class="top-button" type="button" aria-label="Today's date"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M7 3v4m10-4v4M3 10h18m-12 4h2m4 0h2" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg></button>
          <time class="top-date" datetime="<?= h(date('c')) ?>"><?= h(date('j M Y | h:i A')) ?></time>
        </div>
      </header>

      <?php if ($message !== ''): ?><div class="flash <?= $messageType === 'error' ? 'error' : '' ?>" role="status"><?= h($message) ?></div><?php endif; ?>

      <section class="summary-grid" aria-label="Patient summary">
        <article class="summary-card"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><circle cx="17" cy="9" r="2.5" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-5a5 5 0 0 1 5 5h-3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-copy"><h2>Total Patients</h2><div class="summary-number"><?= number_format((int)$stats['total']) ?></div><span class="summary-note">View all patients</span></div></article>
        <article class="summary-card"><span class="summary-icon green"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M3 18h18M5 18V8h14v10M8 8V5h8v3m-9 5h3m4 0h3" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="summary-copy"><h2>Admitted</h2><div class="summary-number"><?= number_format((int)$stats['admitted']) ?></div><span class="summary-note">Currently admitted</span></div></article>
        <article class="summary-card"><span class="summary-icon orange"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18m-7 4 2 2 4-4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="summary-copy"><h2>Discharged Today</h2><div class="summary-number"><?= number_format((int)$stats['discharged_today']) ?></div><span class="summary-note">Discharges today</span></div></article>
        <article class="summary-card"><span class="summary-icon red"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3 22 20H2L12 3Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M12 9v5m0 3h.01" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-copy"><h2>Critical</h2><div class="summary-number"><?= number_format((int)$stats['critical']) ?></div><span class="summary-note">Needs close monitoring</span></div></article>
      </section>

      <section class="toolbar" aria-label="Filter patient list">
        <div class="filter-group"><span class="filter-label">Filters:</span><nav class="filters" aria-label="Filter by care status">
          <?php foreach ($filters as $filter): $countKey = $filter === 'All' ? 'total' : strtolower($filter); $count = (int)($stats[$countKey] ?? 0); ?>
            <a class="filter <?= $status === $filter ? 'active' : '' ?>" href="<?= h(nursePatientsUrl(1, $filter, $search)) ?>" <?= $status === $filter ? 'aria-current="page"' : '' ?>><?= h($filter) ?><span class="filter-count"><?= number_format($count) ?></span></a>
          <?php endforeach; ?>
        </nav></div>
        <button class="button button-primary" type="button" data-open-modal="add-patient-modal"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 5v14m-7-7h14" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>Add Patient</button>
      </section>

      <section class="panel" aria-label="Patient list">
        <div class="table-wrap">
          <table>
            <thead><tr><th scope="col">Patient</th><th scope="col">Age</th><th scope="col">Condition</th><th scope="col">Ward</th><th scope="col">Status</th><th scope="col">Last Visit</th><th scope="col">Actions</th></tr></thead>
            <tbody>
              <?php if (!$patients): ?>
                <tr><td class="empty-state" colspan="7">No patients match these filters.</td></tr>
              <?php else: foreach ($patients as $patient):
                  $age = $patient['date_of_birth'] ? (int)(new DateTimeImmutable($patient['date_of_birth']))->diff(new DateTimeImmutable('today'))->y : null;
                  $patientInitial = strtoupper(substr((string)$patient['full_name'], 0, 1));
                  $statusClass = strtolower($patient['care_status']);
                  $latestVitals = [];
                  foreach (['temperature_c', 'systolic_bp', 'diastolic_bp', 'heart_rate', 'respiratory_rate', 'oxygen_saturation', 'weight_kg', 'vitals_recorded_at'] as $vitalField) {
                      if ($patient[$vitalField] !== null) {
                          $latestVitals[$vitalField] = $patient[$vitalField];
                      }
                  }
              ?>
                <tr>
                  <td><span class="patient-cell"><span class="patient-avatar" aria-hidden="true"><?= h($patientInitial) ?></span><?= h($patient['full_name']) ?></span></td>
                  <td><?= $age !== null ? number_format($age) : '—' ?></td>
                  <td class="condition" title="<?= h($patient['medical_condition'] ?: '') ?>"><?= h($patient['medical_condition'] ?: 'Not recorded') ?></td>
                  <td><?= h($patient['ward'] ?: '—') ?></td>
                  <td><span class="status <?= h($statusClass) ?>"><?= h($patient['care_status']) ?></span></td>
                  <td><?= $patient['last_visit'] ? h(date('j M Y', strtotime($patient['last_visit']))) : '—' ?></td>
                  <td><div class="actions">
                    <button class="button table-button" type="button" data-view-patient="<?= h(json_encode([
                        'name' => $patient['full_name'],
                        'age' => $age === null ? '—' : (string)$age,
                        'gender' => $patient['gender'],
                        'condition' => $patient['medical_condition'] ?: 'Not recorded',
                        'phone' => $patient['phone'],
                        'email' => $patient['email'] ?: '—',
                        'ward' => $patient['ward'] ?: '—',
                        'status' => $patient['care_status'],
                        'admitted' => $patient['admitted_at'] ? date('j M Y, h:i A', strtotime($patient['admitted_at'])) : '—',
                        'discharged' => $patient['discharged_at'] ? date('j M Y, h:i A', strtotime($patient['discharged_at'])) : '—'
                    ], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)) ?>">View</button>
                    <button class="button table-button" type="button" data-manage-patient="<?= (int)$patient['id'] ?>" data-patient-name="<?= h($patient['full_name']) ?>" data-care-status="<?= h($patient['care_status']) ?>" data-ward="<?= h($patient['ward'] ?? '') ?>">Manage</button>
                    <button class="button table-button" type="button" data-vitals-patient="<?= (int)$patient['id'] ?>" data-patient-name="<?= h($patient['full_name']) ?>" data-latest-vitals="<?= h(json_encode($latestVitals, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)) ?>">Vitals</button>
                  </div></td>
                </tr>
              <?php endforeach; endif; ?>
            </tbody>
          </table>
        </div>
        <div class="table-footer">
          <span>Showing <?= number_format($firstResult) ?>–<?= number_format($lastResult) ?> of <?= number_format($matchingPatients) ?> patients</span>
          <?php if ($totalPages > 1): ?><nav class="pagination" aria-label="Patient list pages">
            <a class="page-link <?= $page <= 1 ? 'disabled' : '' ?>" href="<?= h(nursePatientsUrl(max(1, $page - 1), $status, $search)) ?>" aria-label="Previous page">‹</a>
            <?php for ($pageNumber = max(1, $page - 2); $pageNumber <= min($totalPages, $page + 2); $pageNumber++): ?>
              <a class="page-link <?= $page === $pageNumber ? 'current' : '' ?>" href="<?= h(nursePatientsUrl($pageNumber, $status, $search)) ?>" <?= $page === $pageNumber ? 'aria-current="page"' : '' ?>><?= $pageNumber ?></a>
            <?php endfor; ?>
            <a class="page-link <?= $page >= $totalPages ? 'disabled' : '' ?>" href="<?= h(nursePatientsUrl(min($totalPages, $page + 1), $status, $search)) ?>" aria-label="Next page">›</a>
          </nav><?php endif; ?>
        </div>
      </section>
      <footer class="footer">© <?= date('Y') ?> Hospital Management System. All rights reserved.</footer>
    </main>
  </div>

  <section class="modal-backdrop" id="add-patient-modal" role="dialog" aria-modal="true" aria-labelledby="add-patient-title" <?= $openModal === 'add-patient-modal' ? '' : 'hidden' ?>>
    <form class="modal patient-form" method="post">
      <div class="modal-header field full"><h2 id="add-patient-title">Add Patient</h2><button class="close-button" type="button" data-close-modal aria-label="Close">×</button></div>
      <input type="hidden" name="csrf_token" value="<?= h($_SESSION['nurse_patients_csrf']) ?>"><input type="hidden" name="action" value="add_patient">
      <div class="field"><label for="patient-name">Full name</label><input id="patient-name" name="full_name" maxlength="150" value="<?= h($newPatient['full_name']) ?>" autocomplete="name" required></div>
      <div class="field"><label for="patient-dob">Date of birth</label><input id="patient-dob" name="date_of_birth" type="date" max="<?= h(date('Y-m-d', strtotime('-1 day'))) ?>" value="<?= h($newPatient['date_of_birth']) ?>" required></div>
      <div class="field"><label for="patient-gender">Gender</label><select id="patient-gender" name="gender" required><option value="">Select gender</option><?php foreach ($genders as $gender): ?><option value="<?= h($gender) ?>" <?= $newPatient['gender'] === $gender ? 'selected' : '' ?>><?= h($gender) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="patient-phone">Phone</label><input id="patient-phone" name="phone" type="tel" maxlength="30" value="<?= h($newPatient['phone']) ?>" autocomplete="tel" required></div>
      <div class="field"><label for="patient-email">Email</label><input id="patient-email" name="email" type="email" maxlength="254" value="<?= h($newPatient['email']) ?>" autocomplete="email"></div>
      <div class="field"><label for="patient-condition">Medical condition</label><input id="patient-condition" name="medical_condition" maxlength="150" value="<?= h($newPatient['medical_condition']) ?>"></div>
      <div class="field"><label for="patient-status">Care status</label><select id="patient-status" name="care_status"><?php foreach ($careStatuses as $careStatus): ?><option value="<?= h($careStatus) ?>" <?= $newPatient['care_status'] === $careStatus ? 'selected' : '' ?>><?= h($careStatus) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="patient-ward">Ward</label><input id="patient-ward" name="ward" maxlength="80" value="<?= h($newPatient['ward']) ?>" placeholder="e.g. Ward A"></div>
      <div class="form-actions"><button class="button" type="button" data-close-modal>Cancel</button><button class="button button-primary" type="submit">Save Patient</button></div>
    </form>
  </section>

  <section class="modal-backdrop" id="care-modal" role="dialog" aria-modal="true" aria-labelledby="care-title" hidden>
    <form class="modal care-form" method="post">
      <div class="modal-header field full"><h2 id="care-title">Manage Patient Care</h2><button class="close-button" type="button" data-close-modal aria-label="Close">×</button></div>
      <input type="hidden" name="csrf_token" value="<?= h($_SESSION['nurse_patients_csrf']) ?>"><input type="hidden" name="action" value="update_care"><input type="hidden" id="care-patient-id" name="patient_id" value="<?= h($careFormValues['patient_id']) ?>">
      <div class="field full"><span class="field-help" id="care-patient-name"></span></div>
      <div class="field"><label for="care-status">Care status</label><select id="care-status" name="care_status"><?php foreach ($careStatuses as $careStatus): ?><option value="<?= h($careStatus) ?>" <?= $careFormValues['care_status'] === $careStatus ? 'selected' : '' ?>><?= h($careStatus) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="care-ward">Ward</label><input id="care-ward" name="ward" maxlength="80" value="<?= h($careFormValues['ward']) ?>"></div>
      <div class="field-help full">Mark a patient as Discharged to record today’s discharge. Changing a discharged patient to an active status records a new admission.</div>
      <div class="form-actions"><button class="button" type="button" data-close-modal>Cancel</button><button class="button button-primary" type="submit">Save Care Status</button></div>
    </form>
  </section>

  <section class="modal-backdrop" id="vitals-modal" role="dialog" aria-modal="true" aria-labelledby="vitals-title" hidden>
    <form class="modal vitals-form" method="post">
      <div class="modal-header field full"><h2 id="vitals-title">Record Vitals</h2><button class="close-button" type="button" data-close-modal aria-label="Close">×</button></div>
      <input type="hidden" name="csrf_token" value="<?= h($_SESSION['nurse_patients_csrf']) ?>"><input type="hidden" name="action" value="record_vitals"><input type="hidden" id="vitals-patient-id" name="patient_id" value="<?= h($vitalsFormValues['patient_id']) ?>">
      <div class="field full"><span class="field-help" id="vitals-patient-name"></span><span class="field-help" id="latest-vitals"></span></div>
      <div class="field"><label for="temperature">Temperature (°C)</label><input id="temperature" name="temperature_c" type="number" step="0.1" min="30" max="45" value="<?= h($vitalsFormValues['temperature_c']) ?>"></div>
      <div class="field"><label for="systolic">Systolic BP (mmHg)</label><input id="systolic" name="systolic_bp" type="number" min="50" max="300" value="<?= h($vitalsFormValues['systolic_bp']) ?>"></div>
      <div class="field"><label for="diastolic">Diastolic BP (mmHg)</label><input id="diastolic" name="diastolic_bp" type="number" min="30" max="200" value="<?= h($vitalsFormValues['diastolic_bp']) ?>"></div>
      <div class="field"><label for="heart-rate">Heart rate (bpm)</label><input id="heart-rate" name="heart_rate" type="number" min="20" max="250" value="<?= h($vitalsFormValues['heart_rate']) ?>"></div>
      <div class="field"><label for="respiratory-rate">Respiratory rate (/min)</label><input id="respiratory-rate" name="respiratory_rate" type="number" min="5" max="80" value="<?= h($vitalsFormValues['respiratory_rate']) ?>"></div>
      <div class="field"><label for="oxygen-saturation">Oxygen saturation (%)</label><input id="oxygen-saturation" name="oxygen_saturation" type="number" step="0.1" min="50" max="100" value="<?= h($vitalsFormValues['oxygen_saturation']) ?>"></div>
      <div class="field"><label for="weight">Weight (kg)</label><input id="weight" name="weight_kg" type="number" step="0.01" min="0.1" max="500" value="<?= h($vitalsFormValues['weight_kg']) ?>"></div>
      <div class="field full"><label for="vitals-notes">Notes</label><textarea id="vitals-notes" name="notes" maxlength="1000"><?= h($vitalsFormValues['notes']) ?></textarea></div>
      <div class="field-help full">Enter at least one measurement. Values are validated before saving.</div>
      <div class="form-actions"><button class="button" type="button" data-close-modal>Cancel</button><button class="button button-primary" type="submit">Save Vitals</button></div>
    </form>
  </section>

  <section class="modal-backdrop" id="patient-details-modal" role="dialog" aria-modal="true" aria-labelledby="patient-details-title" hidden>
    <div class="modal">
      <div class="modal-header"><h2 id="patient-details-title">Patient Details</h2><button class="close-button" type="button" data-close-modal aria-label="Close">×</button></div>
      <div class="detail-grid">
        <div class="detail-item"><strong>Name</strong><span id="detail-name"></span></div><div class="detail-item"><strong>Age</strong><span id="detail-age"></span></div>
        <div class="detail-item"><strong>Gender</strong><span id="detail-gender"></span></div><div class="detail-item"><strong>Care status</strong><span id="detail-status"></span></div>
        <div class="detail-item"><strong>Condition</strong><span id="detail-condition"></span></div><div class="detail-item"><strong>Ward</strong><span id="detail-ward"></span></div>
        <div class="detail-item"><strong>Phone</strong><span id="detail-phone"></span></div><div class="detail-item"><strong>Email</strong><span id="detail-email"></span></div>
        <div class="detail-item"><strong>Admitted</strong><span id="detail-admitted"></span></div><div class="detail-item"><strong>Discharged</strong><span id="detail-discharged"></span></div>
      </div>
    </div>
  </section>
  <script>
    const sidebar = document.getElementById('sidebar');
    const backdrop = document.getElementById('sidebar-backdrop');
    const menuToggle = document.getElementById('menu-toggle');
    menuToggle.addEventListener('click', () => {
      sidebar.classList.add('open');
      backdrop.hidden = false;
      menuToggle.setAttribute('aria-expanded', 'true');
    });
    backdrop.addEventListener('click', () => {
      sidebar.classList.remove('open');
      backdrop.hidden = true;
      menuToggle.setAttribute('aria-expanded', 'false');
    });

    const modals = Array.from(document.querySelectorAll('.modal-backdrop'));
    function openModal(id) {
      modals.forEach(modal => { modal.hidden = modal.id !== id; });
      const firstField = document.querySelector('#' + id + ' input:not([type="hidden"]), #' + id + ' select');
      if (firstField) firstField.focus();
    }
    function closeModals() {
      modals.forEach(modal => { modal.hidden = true; });
    }
    document.querySelectorAll('[data-open-modal]').forEach(button => {
      button.addEventListener('click', () => openModal(button.dataset.openModal));
    });
    document.querySelectorAll('[data-close-modal]').forEach(button => {
      button.addEventListener('click', closeModals);
    });
    modals.forEach(modal => {
      modal.addEventListener('click', event => {
        if (event.target === modal) closeModals();
      });
    });
    document.addEventListener('keydown', event => {
      if (event.key === 'Escape') closeModals();
    });

    document.querySelectorAll('[data-view-patient]').forEach(button => {
      button.addEventListener('click', () => {
        const patient = JSON.parse(button.dataset.viewPatient);
        const fields = {
          name: patient.name,
          age: patient.age,
          gender: patient.gender,
          condition: patient.condition,
          ward: patient.ward,
          status: patient.status,
          phone: patient.phone,
          email: patient.email,
          admitted: patient.admitted,
          discharged: patient.discharged
        };
        Object.keys(fields).forEach(key => {
          document.getElementById('detail-' + key).textContent = fields[key] || '—';
        });
        openModal('patient-details-modal');
      });
    });
    document.querySelectorAll('[data-manage-patient]').forEach(button => {
      button.addEventListener('click', () => {
        document.getElementById('care-patient-id').value = button.dataset.managePatient;
        document.getElementById('care-patient-name').textContent = button.dataset.patientName;
        document.getElementById('care-status').value = button.dataset.careStatus;
        document.getElementById('care-ward').value = button.dataset.ward;
        openModal('care-modal');
      });
    });
    document.querySelectorAll('[data-vitals-patient]').forEach(button => {
      button.addEventListener('click', () => {
        const latest = JSON.parse(button.dataset.latestVitals || '{}');
        const display = [];
        if (latest.temperature_c !== undefined) display.push('Temp ' + latest.temperature_c + '°C');
        if (latest.systolic_bp !== undefined && latest.diastolic_bp !== undefined) display.push('BP ' + latest.systolic_bp + '/' + latest.diastolic_bp);
        if (latest.heart_rate !== undefined) display.push('Pulse ' + latest.heart_rate);
        if (latest.respiratory_rate !== undefined) display.push('Resp ' + latest.respiratory_rate);
        if (latest.oxygen_saturation !== undefined) display.push('SpO₂ ' + latest.oxygen_saturation + '%');
        if (latest.weight_kg !== undefined) display.push('Weight ' + latest.weight_kg + 'kg');
        document.getElementById('vitals-patient-id').value = button.dataset.vitalsPatient;
        document.getElementById('vitals-patient-name').textContent = button.dataset.patientName;
        document.getElementById('latest-vitals').textContent = display.length
          ? 'Latest record (' + latest.vitals_recorded_at + '): ' + display.join(' · ')
          : 'No vitals recorded yet.';
        openModal('vitals-modal');
      });
    });
    <?php if ($openModal !== ''): ?>openModal(<?= json_encode($openModal) ?>);<?php endif; ?>
  </script>
</body>
</html>
