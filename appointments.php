<?php
session_start();
require_once __DIR__ . '/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin') {
    header('Location: index.html');
    exit;
}

$appointmentColumns = [];
$appointmentColumnTypes = [];
foreach ($pdo->query('SHOW COLUMNS FROM appointments')->fetchAll() as $column) {
    $appointmentColumns[$column['Field']] = true;
    $appointmentColumnTypes[$column['Field']] = $column['Type'];
}
$patientColumns = [];
foreach ($pdo->query('SHOW COLUMNS FROM patients')->fetchAll() as $column) {
    $patientColumns[$column['Field']] = true;
}
$hasPatientRelation = isset($appointmentColumns['patient_id']);
$hasDoctorRelation = isset($appointmentColumns['doctor_id']);
$hasDepartmentRelation = isset($appointmentColumns['department_id']);
$hasScheduledAt = isset($appointmentColumns['scheduled_at']);
$appointmentDateExpression = $hasScheduledAt ? 'DATE(a.scheduled_at)' : 'a.appointment_date';
$appointmentTimeExpression = $hasScheduledAt ? 'TIME(a.scheduled_at)' : 'a.appointment_time';

$statusValues = [];
if (preg_match('/^enum\\((.*)\\)$/i', $appointmentColumnTypes['status'] ?? '', $statusMatch)) {
    preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $statusMatch[1], $statusMatches);
    foreach ($statusMatches[1] as $statusValue) {
        $statusValues[strtolower(str_replace("\\'", "'", $statusValue))] = str_replace("\\'", "'", $statusValue);
    }
}
$statusLabel = [
    'scheduled' => 'Pending',
    'confirmed' => 'Confirmed',
    'checked_in' => 'Checked In',
    'completed' => 'Completed',
    'cancelled' => 'Cancelled',
    'no_show' => 'No Show'
];
$statusClass = [
    'scheduled' => 'pending',
    'confirmed' => 'confirmed',
    'checked_in' => 'checked-in',
    'completed' => 'completed',
    'cancelled' => 'cancelled',
    'no_show' => 'no-show'
];

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function validDateValue($value) {
    if (!is_string($value) || !preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $value)) {
        return null;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    return $date && (!$errors || (!$errors['warning_count'] && !$errors['error_count']))
        && $date->format('Y-m-d') === $value ? $date : null;
}

function appointmentPageUrl($pageNumber, $date, $search, $doctor) {
    return '?' . http_build_query([
        'page' => $pageNumber,
        'date' => $date,
        'search' => $search,
        'doctor' => $doctor
    ]);
}

function appointmentMonthUrl($month, $date, $search, $doctor) {
    return '?' . http_build_query([
        'month' => $month,
        'date' => $date,
        'search' => $search,
        'doctor' => $doctor
    ]);
}

$patientNameExpression = "'Patient'";
$patientJoin = '';
if ($hasPatientRelation) {
    $patientNameExpression = "COALESCE(NULLIF(p.full_name, ''), pu.full_name, 'Patient')";
    $patientJoin = ' LEFT JOIN patients p ON p.id = a.patient_id';
    if (isset($patientColumns['user_id'])) {
        $patientJoin .= ' LEFT JOIN users pu ON pu.id = p.user_id';
    } else {
        $patientJoin .= ' LEFT JOIN users pu ON 1 = 0';
    }
} elseif (isset($appointmentColumns['patient_name'])) {
    $patientNameExpression = 'a.patient_name';
}

$doctorNameExpression = "'Not assigned'";
$doctorJoin = '';
if ($hasDoctorRelation) {
    $doctorNameExpression = "COALESCE(du.full_name, 'Not assigned')";
    $doctorJoin = ' LEFT JOIN staff ds ON ds.id = a.doctor_id LEFT JOIN users du ON du.id = ds.user_id';
} elseif (isset($appointmentColumns['doctor_name'])) {
    $doctorNameExpression = 'a.doctor_name';
}

$departmentNameExpression = "''";
$departmentJoin = '';
if ($hasDepartmentRelation) {
    $departmentNameExpression = "COALESCE(d.name, '')";
    $departmentJoin = ' LEFT JOIN departments d ON d.id = a.department_id';
} elseif (isset($appointmentColumns['department'])) {
    $departmentNameExpression = "COALESCE(a.department, '')";
}

$fromSql = ' FROM appointments a' . $patientJoin . $doctorJoin . $departmentJoin;
$patientLabelExpression = isset($patientColumns['full_name'])
    ? "COALESCE(NULLIF(p.full_name, ''), pu.full_name, 'Patient')"
    : "COALESCE(pu.full_name, 'Patient')";
$patientOptions = [];
if ($hasPatientRelation) {
    $patientOptionJoin = isset($patientColumns['user_id']) ? ' LEFT JOIN users pu ON pu.id = p.user_id' : ' LEFT JOIN users pu ON 1 = 0';
    $patientOptions = $pdo->query(
        'SELECT p.id, ' . $patientLabelExpression . ' AS full_name' .
        (isset($patientColumns['patient_number']) ? ', p.patient_number' : '') .
        ' FROM patients p' . $patientOptionJoin . ' ORDER BY full_name'
    )->fetchAll();
}

if ($hasDoctorRelation) {
    $doctorOptions = $pdo->query(
        "SELECT s.id AS option_value, u.full_name
         FROM staff s JOIN users u ON u.id = s.user_id
         WHERE u.role = 'doctor' AND s.staff_type = 'doctor'
         ORDER BY u.full_name"
    )->fetchAll();
} else {
    $doctorOptions = $pdo->query(
        "SELECT full_name AS option_value, full_name
         FROM users WHERE role = 'doctor' ORDER BY full_name"
    )->fetchAll();
}
$departmentOptions = $pdo->query('SELECT id, name FROM departments ORDER BY name')->fetchAll();

if (empty($_SESSION['appointments_csrf'])) {
    $_SESSION['appointments_csrf'] = bin2hex(random_bytes(32));
}

$selectedDateValue = is_string($_GET['date'] ?? null) ? $_GET['date'] : date('Y-m-d');
$selectedDate = validDateValue($selectedDateValue) ?: new DateTimeImmutable('today');
$selectedDateValue = $selectedDate->format('Y-m-d');
$search = is_string($_GET['search'] ?? null) ? trim($_GET['search']) : '';
$selectedDoctor = is_string($_GET['doctor'] ?? null) ? trim($_GET['doctor']) : '';
$rawPage = $_GET['page'] ?? 1;
$page = is_string($rawPage) || is_int($rawPage) ? filter_var($rawPage, FILTER_VALIDATE_INT) : false;
$page = $page !== false && $page > 0 ? $page : 1;
$perPage = 7;
$message = $_SESSION['appointments_flash'] ?? '';
$messageType = $_SESSION['appointments_flash_type'] ?? 'success';
unset($_SESSION['appointments_flash'], $_SESSION['appointments_flash_type']);
$formOpen = false;
$formValues = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $submittedToken = $_POST['csrf_token'] ?? '';
    if (!is_string($submittedToken) || !hash_equals($_SESSION['appointments_csrf'], $submittedToken)) {
        $message = 'Your form session expired. Please try again.';
        $messageType = 'error';
    } elseif (in_array($action, ['confirm_appointment', 'cancel_appointment'], true)) {
        $rawId = $_POST['appointment_id'] ?? '';
        $appointmentId = is_string($rawId) ? filter_var($rawId, FILTER_VALIDATE_INT) : false;
        if ($appointmentId === false || $appointmentId < 1) {
            $message = 'Select a valid appointment.';
            $messageType = 'error';
        } else {
            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare('SELECT id, status FROM appointments WHERE id = ? FOR UPDATE');
                $stmt->execute([$appointmentId]);
                $appointment = $stmt->fetch();
                if (!$appointment) {
                    throw new InvalidArgumentException('This appointment no longer exists.');
                }
                $currentStatus = strtolower((string)$appointment['status']);
                if ($action === 'confirm_appointment') {
                    if (!isset($statusValues['confirmed']) || $currentStatus !== 'scheduled') {
                        throw new InvalidArgumentException('Only pending appointments can be confirmed.');
                    }
                    $stmt = $pdo->prepare('UPDATE appointments SET status = ? WHERE id = ?');
                    $stmt->execute([$statusValues['confirmed'], $appointmentId]);
                    $message = 'Appointment confirmed.';
                } else {
                    if (!isset($statusValues['cancelled']) || in_array($currentStatus, ['cancelled', 'completed', 'no_show'], true)) {
                        throw new InvalidArgumentException('This appointment can no longer be cancelled.');
                    }
                    $stmt = $pdo->prepare('UPDATE appointments SET status = ? WHERE id = ?');
                    $stmt->execute([$statusValues['cancelled'], $appointmentId]);
                    $message = 'Appointment cancelled.';
                }
                $pdo->commit();
                $_SESSION['appointments_flash'] = $message;
                $_SESSION['appointments_flash_type'] = 'success';
                header('Location: appointments.php?' . http_build_query([
                    'date' => $selectedDateValue, 'search' => $search, 'doctor' => $selectedDoctor
                ]));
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
                error_log('Appointment status update failed: ' . $e->getMessage());
                $message = 'Could not update this appointment. Please try again.';
                $messageType = 'error';
            }
        }
    } elseif ($action === 'save_appointment') {
        $rawId = $_POST['appointment_id'] ?? '';
        $appointmentId = $rawId === '' ? null : (is_string($rawId) ? filter_var($rawId, FILTER_VALIDATE_INT) : false);
        $isEdit = $rawId !== '';
        $patientInputName = $hasPatientRelation ? 'patient_id' : 'patient_name';
        $doctorInputName = $hasDoctorRelation ? 'doctor_id' : 'doctor_name';
        $departmentInputName = $hasDepartmentRelation ? 'department_id' : 'department';
        $formValues = [
            'appointment_id' => $rawId,
            'patient_value' => is_string($_POST[$patientInputName] ?? null) ? trim($_POST[$patientInputName]) : '',
            'doctor_value' => is_string($_POST[$doctorInputName] ?? null) ? trim($_POST[$doctorInputName]) : '',
            'department_value' => is_string($_POST[$departmentInputName] ?? null) ? trim($_POST[$departmentInputName]) : '',
            'appointment_date' => is_string($_POST['appointment_date'] ?? null) ? trim($_POST['appointment_date']) : '',
            'appointment_time' => is_string($_POST['appointment_time'] ?? null) ? trim($_POST['appointment_time']) : '',
            'reason' => is_string($_POST['reason'] ?? null) ? trim($_POST['reason']) : '',
            'notes' => is_string($_POST['notes'] ?? null) ? trim($_POST['notes']) : ''
        ];
        $formOpen = true;
        $appointmentDate = validDateValue($formValues['appointment_date']);
        $appointmentTimeValid = preg_match('/^(?:[01]\\d|2[0-3]):[0-5]\\d$/', $formValues['appointment_time']) === 1;
        $validInput = $appointmentDate && $appointmentTimeValid
            && $formValues['patient_value'] !== '' && strlen($formValues['patient_value']) <= 150
            && $formValues['doctor_value'] !== '' && strlen($formValues['doctor_value']) <= 150
            && strlen($formValues['reason']) <= 255 && strlen($formValues['notes']) <= 2000
            && strlen($formValues['department_value']) <= 100
            && (!$isEdit || ($appointmentId !== false && $appointmentId > 0));

        if (!$validInput) {
            $message = 'Enter a patient, doctor, valid date and time, and check the optional field lengths.';
            $messageType = 'error';
        } else {
            try {
                $patientValue = $formValues['patient_value'];
                $doctorValue = $formValues['doctor_value'];
                $departmentValue = $formValues['department_value'];
                if ($hasPatientRelation) {
                    $patientStmt = $pdo->prepare('SELECT COUNT(*) FROM patients WHERE id = ?');
                    $patientStmt->execute([$patientValue]);
                    if ((int)$patientStmt->fetchColumn() !== 1) {
                        throw new InvalidArgumentException('Select an existing patient record.');
                    }
                }
                if ($hasDoctorRelation) {
                    $doctorStmt = $pdo->prepare(
                        "SELECT COUNT(*) FROM staff s JOIN users u ON u.id = s.user_id
                         WHERE s.id = ? AND s.staff_type = 'doctor' AND u.role = 'doctor'"
                    );
                    $doctorStmt->execute([$doctorValue]);
                    if ((int)$doctorStmt->fetchColumn() !== 1) {
                        throw new InvalidArgumentException('Select a doctor with a staff profile.');
                    }
                } else {
                    $doctorStmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = 'doctor' AND full_name = ?");
                    $doctorStmt->execute([$doctorValue]);
                    if ((int)$doctorStmt->fetchColumn() !== 1) {
                        throw new InvalidArgumentException('Select a registered doctor.');
                    }
                }
                if ($hasDepartmentRelation && $departmentValue !== '') {
                    $departmentStmt = $pdo->prepare('SELECT COUNT(*) FROM departments WHERE id = ?');
                    $departmentStmt->execute([$departmentValue]);
                    if ((int)$departmentStmt->fetchColumn() !== 1) {
                        throw new InvalidArgumentException('Select a valid department.');
                    }
                }

                $pdo->beginTransaction();
                if ($isEdit) {
                    $existingStmt = $pdo->prepare('SELECT status FROM appointments WHERE id = ? FOR UPDATE');
                    $existingStmt->execute([$appointmentId]);
                    $existingStatus = $existingStmt->fetchColumn();
                    if ($existingStatus === false) {
                        throw new InvalidArgumentException('This appointment no longer exists.');
                    }
                    if (in_array(strtolower((string)$existingStatus), ['cancelled', 'completed', 'no_show'], true)) {
                        throw new InvalidArgumentException('Completed or cancelled appointments cannot be rescheduled.');
                    }
                }

                $combinedDateTime = $appointmentDate->format('Y-m-d') . ' ' . $formValues['appointment_time'] . ':00';
                if ($hasScheduledAt) {
                    $appointmentData = [
                        'patient_id' => $patientValue,
                        'doctor_id' => $doctorValue,
                        'department_id' => $departmentValue,
                        'scheduled_at' => $combinedDateTime,
                        'reason' => $formValues['reason'],
                        'notes' => $formValues['notes']
                    ];
                    if (isset($appointmentColumns['duration_minutes'])) {
                        $appointmentData['duration_minutes'] = 30;
                    }
                } else {
                    $appointmentData = [
                        'patient_name' => $patientValue,
                        'doctor_name' => $doctorValue,
                        'appointment_date' => $appointmentDate->format('Y-m-d'),
                        'appointment_time' => $formValues['appointment_time'] . ':00',
                        'department' => $departmentValue,
                        'notes' => $formValues['notes'] !== '' ? $formValues['notes'] : $formValues['reason']
                    ];
                }

                if ($isEdit) {
                    $setParts = [];
                    $params = [];
                    foreach ($appointmentData as $column => $value) {
                        if (isset($appointmentColumns[$column])) {
                            $setParts[] = '`' . $column . '` = NULLIF(?, \'\')';
                            $params[] = $value;
                        }
                    }
                    $params[] = $appointmentId;
                    $stmt = $pdo->prepare('UPDATE appointments SET ' . implode(', ', $setParts) . ' WHERE id = ?');
                    $stmt->execute($params);
                    $message = 'Appointment rescheduled.';
                } else {
                    if (isset($appointmentColumns['created_by'])) {
                        $appointmentData['created_by'] = $_SESSION['user_id'];
                    }
                    $columns = array_keys($appointmentData);
                    $placeholders = array_map(function () {
                        return "NULLIF(?, '')";
                    }, $columns);
                    $stmt = $pdo->prepare(
                        'INSERT INTO appointments (`' . implode('`, `', $columns) . '`) VALUES (' .
                        implode(', ', $placeholders) . ')'
                    );
                    $stmt->execute(array_values($appointmentData));
                    $message = 'Appointment booked successfully.';
                }
                $pdo->commit();
                $_SESSION['appointments_flash'] = $message;
                $_SESSION['appointments_flash_type'] = 'success';
                header('Location: appointments.php?' . http_build_query([
                    'date' => $appointmentDate->format('Y-m-d'), 'search' => $search, 'doctor' => $selectedDoctor
                ]));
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
                error_log('Appointment save failed: ' . $e->getMessage());
                $message = 'Could not save this appointment. Please try again.';
                $messageType = 'error';
            }
        }
    } else {
        $message = 'The requested action is not valid.';
        $messageType = 'error';
    }
}

$selectedMonthInput = is_string($_GET['month'] ?? null) ? $_GET['month'] : $selectedDate->format('Y-m');
$selectedMonth = DateTimeImmutable::createFromFormat('!Y-m-d', $selectedMonthInput . '-01');
$monthErrors = DateTimeImmutable::getLastErrors();
if (!$selectedMonth || ($monthErrors && ($monthErrors['warning_count'] || $monthErrors['error_count']))
    || $selectedMonth->format('Y-m') !== $selectedMonthInput) {
    $selectedMonth = $selectedDate->modify('first day of this month');
}
$selectedMonthInput = $selectedMonth->format('Y-m');
$selectedDoctorValid = $selectedDoctor === '';
foreach ($doctorOptions as $doctorOption) {
    if ((string)$doctorOption['option_value'] === $selectedDoctor) {
        $selectedDoctorValid = true;
        break;
    }
}
if (!$selectedDoctorValid) {
    $selectedDoctor = '';
}

$whereParts = [$appointmentDateExpression . ' = ?'];
$queryParams = [$selectedDateValue];
if ($selectedDoctor !== '') {
    $whereParts[] = $hasDoctorRelation ? 'a.doctor_id = ?' : 'a.doctor_name = ?';
    $queryParams[] = $selectedDoctor;
}
if ($search !== '') {
    $searchPattern = '%' . $search . '%';
    $whereParts[] = '(CAST(a.id AS CHAR) LIKE ? OR ' . $patientNameExpression . ' LIKE ? OR ' .
        $doctorNameExpression . ' LIKE ? OR ' . $departmentNameExpression . ' LIKE ?)';
    array_push($queryParams, $searchPattern, $searchPattern, $searchPattern, $searchPattern);
}
$whereSql = ' WHERE ' . implode(' AND ', $whereParts);
$countStmt = $pdo->prepare('SELECT COUNT(*)' . $fromSql . $whereSql);
$countStmt->execute($queryParams);
$filteredCount = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($filteredCount / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$appointmentStmt = $pdo->prepare(
    'SELECT a.id, ' . $patientNameExpression . ' AS patient_name, ' . $doctorNameExpression .
    ' AS doctor_name, ' . $departmentNameExpression . ' AS department_name, ' .
    $appointmentDateExpression . ' AS appointment_date, ' . $appointmentTimeExpression .
    ' AS appointment_time, a.status, ' .
    (isset($appointmentColumns['reason']) ? "COALESCE(a.reason, '')" : "''") . ' AS reason, ' .
    (isset($appointmentColumns['notes']) ? "COALESCE(a.notes, '')" : "''") . ' AS notes, ' .
    ($hasPatientRelation ? 'a.patient_id' : "'' AS patient_id") . ', ' .
    ($hasDoctorRelation ? 'a.doctor_id' : "'' AS doctor_id") . ', ' .
    ($hasDepartmentRelation ? 'a.department_id' : "'' AS department_id") .
    $fromSql . $whereSql . ' ORDER BY ' . $appointmentTimeExpression . ', a.id LIMIT ' . $perPage . ' OFFSET ' . $offset
);
$appointmentStmt->execute($queryParams);
$appointments = $appointmentStmt->fetchAll();

$countForStatus = function ($statusKey) use ($pdo, $statusValues, $appointmentDateExpression) {
    if (!isset($statusValues[$statusKey])) {
        return 0;
    }
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM appointments a WHERE a.status = ? AND ' .
        $appointmentDateExpression . ' = CURDATE()');
    $stmt->execute([$statusValues[$statusKey]]);
    return (int)$stmt->fetchColumn();
};
$todayAppointments = (int)$pdo->query(
    'SELECT COUNT(*) FROM appointments a WHERE ' . $appointmentDateExpression . ' = CURDATE()'
)->fetchColumn();
$confirmedCount = $countForStatus('confirmed');
$pendingCount = $countForStatus('scheduled');
$cancelledCount = $countForStatus('cancelled');

$monthStart = $selectedMonth->format('Y-m-01');
$monthEnd = $selectedMonth->modify('last day of this month')->format('Y-m-d');
$calendarStmt = $pdo->prepare(
    'SELECT ' . $appointmentDateExpression . ' AS appointment_day, COUNT(*) AS appointment_count' .
    $fromSql . ' WHERE ' . $appointmentDateExpression . ' BETWEEN ? AND ? GROUP BY appointment_day'
);
$calendarStmt->execute([$monthStart, $monthEnd]);
$calendarCounts = [];
foreach ($calendarStmt->fetchAll() as $calendarRow) {
    $calendarCounts[$calendarRow['appointment_day']] = (int)$calendarRow['appointment_count'];
}

$upcomingConditions = [$appointmentDateExpression . ' BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)'];
$upcomingParams = [];
$terminalStatuses = array_values(array_filter([
    $statusValues['cancelled'] ?? null,
    $statusValues['completed'] ?? null,
    $statusValues['no_show'] ?? null
]));
if ($terminalStatuses) {
    $upcomingConditions[] = 'a.status NOT IN (' . implode(', ', array_fill(0, count($terminalStatuses), '?')) . ')';
    $upcomingParams = $terminalStatuses;
}
$upcomingStmt = $pdo->prepare(
    'SELECT a.id, ' . $patientNameExpression . ' AS patient_name, ' . $doctorNameExpression .
    ' AS doctor_name, ' . $appointmentDateExpression . ' AS appointment_date, ' .
    $appointmentTimeExpression . ' AS appointment_time' . $fromSql . ' WHERE ' .
    implode(' AND ', $upcomingConditions) . ' ORDER BY ' . $appointmentDateExpression . ', ' .
    $appointmentTimeExpression . ' LIMIT 5'
);
$upcomingStmt->execute($upcomingParams);
$upcomingAppointments = $upcomingStmt->fetchAll();

$monthDays = (int)$selectedMonth->format('t');
$firstWeekday = (int)$selectedMonth->format('w');
$previousMonth = $selectedMonth->modify('-1 month')->format('Y-m');
$nextMonth = $selectedMonth->modify('+1 month')->format('Y-m');
$adminName = $_SESSION['user_name'] ?? 'Admin User';
$nameParts = preg_split('/\\s+/', trim((string)$adminName));
$adminInitials = '';
foreach (array_slice($nameParts, 0, 2) as $part) {
    if ($part !== '') {
        $adminInitials .= strtoupper(substr($part, 0, 1));
    }
}
if ($adminInitials === '') {
    $adminInitials = 'AU';
}
$patientInputName = $hasPatientRelation ? 'patient_id' : 'patient_name';
$doctorInputName = $hasDoctorRelation ? 'doctor_id' : 'doctor_name';
$departmentInputName = $hasDepartmentRelation ? 'department_id' : 'department';
$formValues += [
    'appointment_id' => '',
    'patient_value' => '',
    'doctor_value' => '',
    'department_value' => '',
    'appointment_date' => $selectedDateValue,
    'appointment_time' => '',
    'reason' => '',
    'notes' => ''
];
$autoOpenAdd = !$formOpen && (($_GET['add'] ?? '') === '1');
$canAddAppointment = count($doctorOptions) > 0 && (!$hasPatientRelation || count($patientOptions) > 0);
$firstResult = $filteredCount === 0 ? 0 : $offset + 1;
$lastResult = min($offset + $perPage, $filteredCount);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#101a3c">
  <title>Appointments | HMS Hospital</title>
  <style>
    :root{font-family:Inter,"Segoe UI",Arial,sans-serif;color:#17243a;background:#f3f5fa;font-synthesis:none;text-rendering:optimizeLegibility;-webkit-font-smoothing:antialiased;--navy:#101a3c;--blue:#2768cc;--line:#e6eaf1;--shadow:0 4px 13px rgba(24,38,66,.08)}
    *{box-sizing:border-box}body{min-width:320px;min-height:100vh;margin:0}button,input,select,textarea{font:inherit}a{color:inherit}.app-shell{min-height:100vh;display:grid;grid-template-columns:180px minmax(0,1fr)}
.sidebar{position:sticky;top:0;height:100vh;display:flex;flex-direction:column;padding:17px 10px;color:#fff;background:linear-gradient(180deg,#121c40,#0c1737 72%,#101a3c)}.brand{display:flex;align-items:center;gap:7px;padding:0 4px;color:#fff;text-decoration:none}.brand-mark{width:37px;height:40px;display:grid;place-items:center}.brand-mark svg{width:36px;height:36px}.brand-name{display:block;font-size:23px;font-weight:730;line-height:1}.brand-caption{display:block;margin-top:3px;font-size:8px;white-space:nowrap}.profile{display:flex;align-items:center;gap:9px;margin:20px 2px;padding:0 4px}.avatar{width:40px;height:40px;display:grid;place-items:center;border-radius:50%;color:#fff;background:#e58a42;font-size:12px;font-weight:700}.profile h2{margin:0 0 3px;font-size:12px}.profile p{margin:0;color:#aab8d5;font-size:10px}.nav-list{display:grid;gap:3px;margin:0;padding:0;list-style:none}.nav-link{min-height:35px;display:flex;align-items:center;gap:9px;padding:0 9px;border-radius:7px;color:#e0e6f4;font-size:10px;text-decoration:none}.nav-link:hover{color:#fff;background:rgba(255,255,255,.09)}.nav-link.active{color:#fff;background:#f07830;box-shadow:0 5px 14px rgba(240,120,48,.22)}.nav-link svg{width:17px;height:17px;flex:0 0 auto}.sidebar-bottom{margin-top:auto;padding-top:10px}.sidebar-divider{height:1px;margin:0 6px 8px;background:rgba(255,255,255,.17)}
    .main{min-width:0;padding:20px 24px 12px}.topbar{min-height:46px;display:flex;align-items:center;justify-content:space-between;gap:15px;margin-bottom:16px}.page-title h1{margin:0;color:#121d43;font-size:27px;font-weight:760;letter-spacing:-.6px}.page-title p{margin:3px 0 0;color:#59657b;font-size:12px}.top-actions{display:flex;align-items:center;gap:13px}.top-search{position:relative}.top-search svg{position:absolute;top:50%;left:10px;width:17px;height:17px;color:#34435d;transform:translateY(-50%);pointer-events:none}.top-search input{width:195px;height:36px;padding:0 10px 0 34px;border:1px solid #dfe4eb;border-radius:9px;outline:none;background:#fff;font-size:11px}.top-search input:focus,.filters input:focus,.filters select:focus{border-color:#507dc7;box-shadow:0 0 0 3px rgba(39,104,204,.12)}.notification{position:relative;width:30px;height:30px;display:grid;place-items:center;color:#344258}.notification svg{width:20px;height:20px}.top-date{color:#48546a;font-size:11px;white-space:nowrap}
    .summary-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:16px}.summary-card{min-height:112px;padding:12px 13px;border:1px solid #e8ebf0;border-top:2px solid #3169bd;border-radius:10px;background:#fff;box-shadow:var(--shadow)}.summary-card.confirmed-card{border-top-color:#26936c}.summary-card.pending-card{border-top-color:#e3a23b}.summary-card.cancelled-card{border-top-color:#cf5058}.summary-head{display:flex;align-items:center;gap:9px;color:#46536a;font-size:11px}.summary-icon{width:25px;height:25px;display:grid;place-items:center;color:#3169bd}.confirmed-card .summary-icon{color:#26936c}.pending-card .summary-icon{color:#d79025}.cancelled-card .summary-icon{color:#c74750}.summary-icon svg{width:23px;height:23px}.summary-number{margin:6px 0 0 34px;color:#101c43;font-size:35px;font-weight:760;line-height:1}.summary-note{display:block;margin:4px 0 0 34px;color:#68758a;font-size:9px}
    .toolbar{display:flex;align-items:center;gap:9px;margin-bottom:13px;padding:9px;border:1px solid #edf0f5;border-radius:10px;background:#fff;box-shadow:var(--shadow)}.filters{min-width:0;flex:1;display:flex;gap:8px}.search-field{position:relative;min-width:130px;flex:1}.search-field svg{position:absolute;top:50%;left:10px;width:17px;height:17px;color:#4f5c70;transform:translateY(-50%);pointer-events:none}.filters input,.filters select{height:37px;padding:0 9px;border:1px solid #d8dee8;border-radius:7px;outline:none;color:#343e53;background:#fff;font-size:10px}.filters input{width:100%;padding-left:33px}.filters select{min-width:135px}.date-field{min-width:145px}.primary-button{min-height:37px;display:inline-flex;align-items:center;justify-content:center;gap:7px;padding:0 12px;border:0;border-radius:7px;color:#fff;background:#2e67c8;font-size:10px;font-weight:680;cursor:pointer}.primary-button:hover{background:#2158b5}.primary-button:disabled{background:#aab8ce;cursor:not-allowed}.primary-button svg{width:16px;height:16px}.layout-grid{display:grid;grid-template-columns:minmax(0,1fr) 205px;align-items:start;gap:12px}.panel{min-width:0;overflow:hidden;border:1px solid #edf0f5;border-radius:10px;background:#fff;box-shadow:var(--shadow)}.table-wrap{width:100%;overflow-x:auto}table{width:100%;border-collapse:collapse;text-align:left}thead{background:#f8f9fb}th{padding:9px 7px;color:#4e596d;font-size:9px;font-weight:650;white-space:nowrap}td{padding:9px 7px;border-bottom:1px solid #edf0f4;color:#344258;font-size:9px;white-space:nowrap}tbody tr:last-child td{border-bottom:0}.appointment-id{color:#34445c;font-weight:650}.patient-cell{display:inline-flex;align-items:center;gap:7px;color:#263147;font-weight:620}.patient-avatar{width:29px;height:29px;display:grid;place-items:center;border-radius:50%;color:#365c95;background:#e7edf7;font-size:9px;font-weight:700}.status{display:inline-flex;align-items:center;gap:4px;padding:4px 7px;border-radius:6px;font-size:9px;font-weight:700}.status:before{width:6px;height:6px;border-radius:50%;background:currentColor;content:""}.status.confirmed{color:#16784f;background:#dff3e8}.status.pending{color:#a76c19;background:#fff0d9}.status.checked-in{color:#fff;background:#3169bd}.status.completed{color:#43516b;background:#e9edf4}.status.cancelled,.status.no-show{color:#ae3d47;background:#fde9eb}.actions{display:flex;align-items:center;gap:4px}.table-button{min-height:25px;padding:0 6px;border:1px solid #ccd5e2;border-radius:5px;color:#33415a;background:#fff;font-size:8px;font-weight:650;cursor:pointer}.table-button:hover{border-color:#2e67c8;color:#2e67c8}.table-button.danger{border-color:#dc9da2;color:#b14249}.table-button.confirm{border-color:#8bc4a6;color:#18744d}.empty-state{padding:34px 12px;color:#78859a;font-size:11px;text-align:center}.empty-state a{color:#2e67c8;font-weight:650}.table-footer{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:10px 12px;color:#657187;font-size:9px}.pagination{display:flex;gap:4px}.page-link{min-width:26px;height:26px;display:grid;place-items:center;padding:0 6px;border:1px solid #dce2eb;border-radius:6px;color:#344258;background:#fff;font-size:9px;text-decoration:none}.page-link:hover,.page-link.current{border-color:#2e67c8;color:#fff;background:#2e67c8}.page-link.disabled{color:#aab3c0;background:#f6f7f9;pointer-events:none}
    .right-column{display:grid;gap:11px}.calendar-panel{padding:11px 10px}.calendar-header{display:flex;align-items:center;justify-content:space-between;margin-bottom:9px}.calendar-header h2{margin:0;color:#17243a;font-size:12px}.calendar-nav{display:flex;gap:5px}.calendar-nav a{width:22px;height:22px;display:grid;place-items:center;border:1px solid #e2e7ee;border-radius:5px;color:#42516a;text-decoration:none;font-size:14px}.calendar-grid{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:2px;text-align:center}.calendar-weekday{padding:4px 0;color:#718096;font-size:8px;font-weight:700}.calendar-day{position:relative;height:25px;display:grid;place-items:center;border-radius:50%;color:#48546a;font-size:9px;text-decoration:none}.calendar-day:hover{background:#edf3ff}.calendar-day.selected{color:#fff;background:#2e67c8}.calendar-day.today:not(.selected){color:#2e67c8;font-weight:750}.calendar-day.has-appointments:after{position:absolute;bottom:2px;width:4px;height:4px;border-radius:50%;background:#e58b33;content:""}.calendar-day.selected.has-appointments:after{background:#fff}.calendar-empty{height:25px}.upcoming-panel{padding:12px}.upcoming-panel h2{margin:0 0 10px;color:#17243a;font-size:12px}.upcoming-list{display:grid;gap:9px;margin:0;padding:0;list-style:none}.upcoming-item{display:grid;gap:3px;padding-bottom:8px;border-bottom:1px solid #edf0f4}.upcoming-item:last-child{padding-bottom:0;border-bottom:0}.upcoming-date{color:#29364d;font-size:9px;font-weight:700}.upcoming-meta{color:#748197;font-size:8px}.upcoming-empty{color:#778398;font-size:9px;line-height:1.5}.flash{margin:0 0 11px;padding:9px 11px;border-radius:7px;color:#21734f;background:#e5f5ec;font-size:10px}.flash.error{color:#a1323e;background:#fff0f1}.footer{padding:12px 0 0;color:#8994a4;font-size:9px;text-align:center}
    .modal-backdrop{position:fixed;z-index:60;inset:0;display:grid;place-items:center;padding:16px;background:rgba(12,22,44,.48)}.modal-backdrop[hidden]{display:none}.modal{width:min(590px,100%);max-height:calc(100vh - 32px);overflow-y:auto;border-radius:11px;background:#fff;box-shadow:0 18px 50px rgba(20,40,70,.24)}.modal-header{position:sticky;top:0;z-index:1;display:flex;align-items:center;justify-content:space-between;padding:14px 16px;border-bottom:1px solid var(--line);background:#fff}.modal-header h2{margin:0;color:#17243a;font-size:15px}.close-button{width:29px;height:29px;border:0;border-radius:6px;color:#657187;background:#f1f4f8;font-size:18px;cursor:pointer}.appointment-form{display:grid;grid-template-columns:1fr 1fr;gap:10px;padding:16px}.field{display:grid;gap:5px}.field.full{grid-column:1/-1}.field label{color:#4b5870;font-size:9px;font-weight:700}.field input,.field select,.field textarea{width:100%;min-height:36px;padding:7px 8px;border:1px solid #dfe6ef;border-radius:6px;color:#263248;background:#fff;font-size:10px}.date-input{position:relative}.date-input input{padding-left:28px}.date-input .date-icon{position:absolute;left:9px;top:50%;transform:translateY(-50%);width:14px;height:14px;color:#64748b;pointer-events:none}.field textarea{min-height:60px;resize:vertical}.field-help{color:#7b8798;font-size:8px}.form-actions{grid-column:1/-1;display:flex;justify-content:flex-end;gap:8px;padding-top:3px}.secondary-button{min-height:34px;padding:0 11px;border:1px solid #dfe6ef;border-radius:6px;color:#59677b;background:#fff;font-size:10px;font-weight:650;cursor:pointer}.details-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px;padding:17px}.detail-item{display:grid;gap:4px;min-width:0}.detail-item.full{grid-column:1/-1}.detail-item strong{color:#718096;font-size:8px;text-transform:uppercase;letter-spacing:.4px}.detail-item span{overflow-wrap:anywhere;color:#263248;font-size:11px}.mobile-toggle,.sidebar-backdrop{display:none}
    @media(max-width:1120px){.main{padding-right:15px;padding-left:15px}.layout-grid{grid-template-columns:minmax(0,1fr) 190px}.summary-grid{gap:8px}.summary-card{padding:11px 9px}.filters select{min-width:120px}.table-button{padding:0 5px}}
    @media(max-width:900px){.layout-grid{grid-template-columns:minmax(0,1fr)}.right-column{grid-template-columns:repeat(2,minmax(0,1fr))}.calendar-panel{max-width:none}.toolbar{align-items:stretch;flex-direction:column}.primary-button{width:100%}}
    @media(max-width:760px){.app-shell{display:block}.sidebar{position:fixed;z-index:40;left:0;top:0;width:255px;transform:translateX(-105%);transition:transform .2s ease}.sidebar.open{transform:translateX(0)}.sidebar-backdrop{position:fixed;z-index:30;inset:0;display:block;border:0;background:rgba(12,27,46,.42)}.sidebar-backdrop[hidden]{display:none}.main{padding:12px 10px}.topbar{justify-content:flex-start;gap:7px}.mobile-toggle{display:grid;flex:0 0 auto;width:30px;height:30px;place-items:center;border:0;border-radius:6px;color:#34445c;background:transparent}.mobile-toggle svg{width:19px;height:19px}.page-title{flex:1;min-width:0}.page-title h1{font-size:20px}.page-title p{font-size:9px}.top-actions{gap:6px}.top-search input{width:min(125px,30vw)}.notification{display:none}.summary-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:7px;margin-bottom:11px}.summary-card{min-height:82px;padding:9px}.summary-number{font-size:28px}.summary-note{font-size:8px}.filters{flex-wrap:wrap}.search-field{flex-basis:100%}.filters select,.filters input{height:36px}.filters select,.date-field{min-width:0;flex:1}.table-footer{align-items:flex-start;flex-direction:column}.pagination{align-self:flex-end}.right-column{grid-template-columns:minmax(0,1fr)}.calendar-panel{max-width:330px}.appointment-form,.details-grid{grid-template-columns:1fr}.field.full,.form-actions,.detail-item.full{grid-column:auto}}
    @media(max-width:420px){.summary-grid{grid-template-columns:1fr}.top-date{display:none}.filters select,.date-field{flex-basis:100%}.appointment-form{padding:12px}}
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
      <div class="profile"><div class="avatar" aria-hidden="true"><?= h($adminInitials) ?></div><h2><?= h($adminName) ?></h2><p>Administrator</p></div>
      <nav aria-label="Admin navigation"><ul class="nav-list">
        <li><a class="nav-link" href="admin dashboard.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7h-6v7H4a1 1 0 0 1-1-1V10Z" fill="currentColor"/></svg><span class="nav-label">Dashboard</span></a></li>
        <li><a class="nav-link" href="user management.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><circle cx="17" cy="9" r="2.5" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-5a5 5 0 0 1 5 5h-3" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Users Management</span></a></li>
        <li><a class="nav-link" href="department-management.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="14" y="3" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="3" y="14" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="14" y="14" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Departments</span></a></li>
        <li><a class="nav-link" href="staff-management.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="7" r="3" stroke="currentColor" stroke-width="2"/><path d="M5 21v-2a7 7 0 0 1 14 0v2H5Z" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Staff Management</span></a></li>
        <li><a class="nav-link" href="patient-records.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 3h10l4 4v14H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z" stroke="currentColor" stroke-width="2"/><path d="M14 3v5h5M8 13h8m-8 4h8" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Patient Records</span></a></li>
        <li><a class="nav-link active" href="appointments.php" aria-current="page"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Appointments</span><span aria-hidden="true">•</span></a></li>
        <li><a class="nav-link" href="billing-payments.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="6" width="18" height="14" rx="2" stroke="currentColor" stroke-width="2"/><path d="M3 10h18m-9 4h4" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Billing &amp; Payments</span></a></li>
        <li><a class="nav-link" href="inventory.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 3 9 5v8l-9 5-9-5V8l9-5Z" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Inventory</span></a></li>
        <li><a class="nav-link" href="laboratory.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 3h6m-5 0v7l-5 9a1.5 1.5 0 0 0 1.3 2h11.4a1.5 1.5 0 0 0 1.3-2l-5-9V3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Laboratory</span></a></li>
        <li><a class="nav-link" href="reports-analytics.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 20V11m8 9V4m8 16v-6" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg><span class="nav-label">Reports</span></a></li>
        <li><a class="nav-link" href="system-settings.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/><path d="m19 15 2 1-2 4-2-1-2 1v2h-5v-2l-2-1-2 1-2-4 2-1v-2l-2-1 2-4 2 1 2-1V6h5v2l2 1 2-1 2 4-2 1v2Z" stroke="currentColor" stroke-width="1.5"/></svg><span class="nav-label">System Settings</span></a></li>
      </ul></nav>
      <div class="sidebar-bottom"><div class="sidebar-divider"></div><a class="nav-link" href="logout.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5m5-4 4-4-4-4m4 4H9" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Logout</span></a></div>
    </aside>
    <button class="sidebar-backdrop" id="sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>
    <main class="main">
      <header class="topbar">
        <button class="mobile-toggle" id="menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false" aria-controls="sidebar"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        <div class="page-title"><h1>Appointments</h1><p>Welcome back, <?= h($adminName) ?></p></div>
        <div class="top-actions"><label class="top-search"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8" stroke="currentColor" stroke-width="2"/><path d="m16 16 5 5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><input id="top-search" type="search" value="<?= h($search) ?>" placeholder="Search..." aria-label="Search appointments"></label><span class="notification" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9m-8 12h4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><span class="top-date"><?= h(date('j M Y')) ?></span></div>
      </header>
      <?php if ($message !== ''): ?><div class="flash <?= $messageType === 'error' ? 'error' : '' ?>" role="status"><?= h($message) ?></div><?php endif; ?>
      <section class="summary-grid" aria-label="Appointment totals">
        <article class="summary-card"><div class="summary-head"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18m-12 4h2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span>Today's Appointments</div><div class="summary-number"><?= number_format($todayAppointments) ?></div><span class="summary-note">Scheduled for today</span></article>
        <article class="summary-card confirmed-card"><div class="summary-head"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="m8 12 2.5 2.5L16 9" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span>Confirmed</div><div class="summary-number"><?= number_format($confirmedCount) ?></div><span class="summary-note">Today's confirmed visits</span></article>
        <article class="summary-card pending-card"><div class="summary-head"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="M12 7v5l3 2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span>Pending</div><div class="summary-number"><?= number_format($pendingCount) ?></div><span class="summary-note">Awaiting confirmation</span></article>
        <article class="summary-card cancelled-card"><div class="summary-head"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="m9 9 6 6m0-6-6 6" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span>Cancelled</div><div class="summary-number"><?= number_format($cancelledCount) ?></div><span class="summary-note">Today's cancellations</span></article>
      </section>
      <form class="toolbar" id="appointment-filters" method="get" action="appointments.php">
        <div class="filters">
          <label class="search-field"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8" stroke="currentColor" stroke-width="2"/><path d="m16 16 5 5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><input type="search" name="search" value="<?= h($search) ?>" placeholder="Search appointment, patient, or doctor..." aria-label="Search appointments"></label>
          <select name="doctor" aria-label="Filter by doctor"><option value="">All doctors</option><?php foreach ($doctorOptions as $doctorOption): ?><option value="<?= h($doctorOption['option_value']) ?>" <?= (string)$doctorOption['option_value'] === $selectedDoctor ? 'selected' : '' ?>><?= h($doctorOption['full_name']) ?></option><?php endforeach; ?></select>
          <div class="date-input" style="display:inline-flex;align-items:center"><input class="date-field" type="date" name="date" value="<?= h($selectedDateValue) ?>" aria-label="Appointment date"><svg class="date-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg></div>
        </div>
        <button class="primary-button" id="book-appointment-button" type="button" <?= $canAddAppointment ? '' : 'disabled' ?>><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 5v14m-7-7h14" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"/></svg>Book Appointment</button>
      </form>
      <?php if (!$canAddAppointment): ?><div class="flash">To book appointments, add patient records and assign doctor profiles in Staff Management.</div><?php endif; ?>
      <div class="layout-grid">
        <section class="panel" aria-label="Appointment schedule">
          <div class="table-wrap"><table>
            <thead><tr><th>Appointment ID</th><th>Patient Name</th><th>Doctor</th><th>Department</th><th>Date</th><th>Time</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody>
              <?php if (!$appointments): ?><tr><td class="empty-state" colspan="8">No appointments found for <?= h($selectedDate->format('j M Y')) ?><?= $search !== '' || $selectedDoctor !== '' ? ' with these filters' : '' ?>.<?php if ($canAddAppointment): ?> <button class="table-button" type="button" id="empty-book-button">Book one</button><?php endif; ?></td></tr>
              <?php else: foreach ($appointments as $appointment):
                  $appointmentKey = strtolower((string)$appointment['status']);
                  $displayStatus = $statusLabel[$appointmentKey] ?? ucfirst(str_replace('_', ' ', $appointmentKey));
                  $patientParts = preg_split('/\\s+/', trim((string)$appointment['patient_name']));
                  $patientInitials = '';
                  foreach (array_slice($patientParts, 0, 2) as $part) {
                      if ($part !== '') {
                          $patientInitials .= strtoupper(substr($part, 0, 1));
                      }
                  }
                  $appointmentPayload = [
                      'id' => $appointment['id'],
                      'appointment_number' => 'APT-' . str_pad((string)$appointment['id'], 3, '0', STR_PAD_LEFT),
                      'patient_name' => $appointment['patient_name'],
                      'patient_id' => $appointment['patient_id'],
                      'doctor_name' => $appointment['doctor_name'],
                      'doctor_id' => $appointment['doctor_id'],
                      'department_name' => $appointment['department_name'],
                      'department_id' => $appointment['department_id'],
                      'appointment_date' => $appointment['appointment_date'],
                      'appointment_time' => substr((string)$appointment['appointment_time'], 0, 5),
                      'status' => $displayStatus,
                      'reason' => $appointment['reason'],
                      'notes' => $appointment['notes']
                  ];
                  $appointmentJson = h(json_encode($appointmentPayload, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG));
                  $terminal = in_array($appointmentKey, ['completed', 'cancelled', 'no_show'], true);
              ?>
                <tr>
                  <td class="appointment-id">APT-<?= h(str_pad((string)$appointment['id'], 3, '0', STR_PAD_LEFT)) ?></td>
                  <td><span class="patient-cell"><span class="patient-avatar" aria-hidden="true"><?= h($patientInitials ?: 'PT') ?></span><?= h($appointment['patient_name']) ?></span></td>
                  <td><?= h($appointment['doctor_name']) ?></td><td><?= h($appointment['department_name'] ?: '—') ?></td>
                  <td><?= h(date('d M Y', strtotime($appointment['appointment_date']))) ?></td><td><?= h(date('h:i A', strtotime($appointment['appointment_time']))) ?></td>
                  <td><span class="status <?= h($statusClass[$appointmentKey] ?? '') ?>"><?= h($displayStatus) ?></span></td>
                  <td><div class="actions">
                    <button class="table-button view-appointment" type="button" data-appointment="<?= $appointmentJson ?>">View</button>
                    <?php if (!$terminal): ?><button class="table-button reschedule-appointment" type="button" data-appointment="<?= $appointmentJson ?>">Reschedule</button><?php endif; ?>
                    <?php if ($appointmentKey === 'scheduled' && isset($statusValues['confirmed'])): ?><form method="post" action="<?= h(appointmentPageUrl($page, $selectedDateValue, $search, $selectedDoctor)) ?>"><input type="hidden" name="action" value="confirm_appointment"><input type="hidden" name="csrf_token" value="<?= h($_SESSION['appointments_csrf']) ?>"><input type="hidden" name="appointment_id" value="<?= (int)$appointment['id'] ?>"><button class="table-button confirm" type="submit">Confirm</button></form><?php endif; ?>
                    <?php if (!$terminal): ?><form method="post" action="<?= h(appointmentPageUrl($page, $selectedDateValue, $search, $selectedDoctor)) ?>" onsubmit="return confirm('Cancel this appointment?')"><input type="hidden" name="action" value="cancel_appointment"><input type="hidden" name="csrf_token" value="<?= h($_SESSION['appointments_csrf']) ?>"><input type="hidden" name="appointment_id" value="<?= (int)$appointment['id'] ?>"><button class="table-button danger" type="submit">Cancel</button></form><?php endif; ?>
                  </div></td>
                </tr>
              <?php endforeach; endif; ?>
            </tbody>
          </table></div>
          <div class="table-footer"><span>Showing <?= number_format($firstResult) ?>–<?= number_format($lastResult) ?> of <?= number_format($filteredCount) ?> appointments</span>
            <?php if ($totalPages > 1): ?><nav class="pagination" aria-label="Appointment pages"><a class="page-link <?= $page <= 1 ? 'disabled' : '' ?>" href="<?= h(appointmentPageUrl(max(1, $page - 1), $selectedDateValue, $search, $selectedDoctor)) ?>" aria-label="Previous page">‹</a><?php for ($pageNumber = 1; $pageNumber <= $totalPages; $pageNumber++): ?><a class="page-link <?= $pageNumber === $page ? 'current' : '' ?>" href="<?= h(appointmentPageUrl($pageNumber, $selectedDateValue, $search, $selectedDoctor)) ?>" <?= $pageNumber === $page ? 'aria-current="page"' : '' ?>><?= $pageNumber ?></a><?php endfor; ?><a class="page-link <?= $page >= $totalPages ? 'disabled' : '' ?>" href="<?= h(appointmentPageUrl(min($totalPages, $page + 1), $selectedDateValue, $search, $selectedDoctor)) ?>" aria-label="Next page">›</a></nav><?php endif; ?>
          </div>
        </section>
        <aside class="right-column" aria-label="Calendar and upcoming appointments">
          <section class="panel calendar-panel">
            <header class="calendar-header"><a class="calendar-nav" href="<?= h(appointmentMonthUrl($previousMonth, $selectedDateValue, $search, $selectedDoctor)) ?>" aria-label="Previous month">‹</a><h2><?= h($selectedMonth->format('F Y')) ?></h2><a class="calendar-nav" href="<?= h(appointmentMonthUrl($nextMonth, $selectedDateValue, $search, $selectedDoctor)) ?>" aria-label="Next month">›</a></header>
            <div class="calendar-grid" role="grid" aria-label="<?= h($selectedMonth->format('F Y')) ?>">
              <?php foreach (['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'] as $weekday): ?><span class="calendar-weekday" role="columnheader"><?= $weekday ?></span><?php endforeach; ?>
              <?php for ($empty = 0; $empty < $firstWeekday; $empty++): ?><span class="calendar-empty" aria-hidden="true"></span><?php endfor; ?>
              <?php for ($day = 1; $day <= $monthDays; $day++):
                  $calendarDate = $selectedMonth->setDate((int)$selectedMonth->format('Y'), (int)$selectedMonth->format('m'), $day);
                  $calendarDateString = $calendarDate->format('Y-m-d');
                  $dayCount = $calendarCounts[$calendarDateString] ?? 0;
                  $dayClasses = ['calendar-day'];
                  if ($calendarDateString === $selectedDateValue) $dayClasses[] = 'selected';
                  if ($calendarDateString === date('Y-m-d')) $dayClasses[] = 'today';
                  if ($dayCount > 0) $dayClasses[] = 'has-appointments';
                  $dayUrl = '?' . http_build_query(['month' => $selectedMonthInput, 'date' => $calendarDateString, 'search' => $search, 'doctor' => $selectedDoctor]);
              ?><a class="<?= h(implode(' ', $dayClasses)) ?>" role="gridcell" href="<?= h($dayUrl) ?>" aria-label="<?= h($calendarDate->format('j F Y')) ?><?= $dayCount ? ', ' . $dayCount . ' appointments' : '' ?>"><?= $day ?></a><?php endfor; ?>
            </div>
          </section>
          <section class="panel upcoming-panel"><h2>Upcoming · Next 7 Days</h2>
            <?php if (!$upcomingAppointments): ?><p class="upcoming-empty">No upcoming appointments are scheduled.</p>
            <?php else: ?><ul class="upcoming-list"><?php foreach ($upcomingAppointments as $upcoming): ?><li class="upcoming-item"><span class="upcoming-date"><?= h(date('D, j M', strtotime($upcoming['appointment_date']))) ?> · <?= h(date('h:i A', strtotime($upcoming['appointment_time']))) ?></span><span class="upcoming-meta"><?= h($upcoming['patient_name']) ?> · <?= h($upcoming['doctor_name']) ?></span></li><?php endforeach; ?></ul><?php endif; ?>
          </section>
        </aside>
      </div>
      <footer class="footer">HMS Hospital Management System · Appointment schedule</footer>
    </main>
  </div>

  <section class="modal-backdrop" id="appointment-modal" aria-label="Appointment form" <?= $formOpen || $autoOpenAdd ? '' : 'hidden' ?>>
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="appointment-modal-title">
      <header class="modal-header"><h2 id="appointment-modal-title"><?= $formValues['appointment_id'] !== '' ? 'Reschedule Appointment' : 'Book Appointment' ?></h2><button class="close-button" id="appointment-modal-close" type="button" aria-label="Close form">×</button></header>
      <form class="appointment-form" id="appointment-form" method="post" action="appointments.php<?= h('?' . http_build_query(['date' => $selectedDateValue, 'search' => $search, 'doctor' => $selectedDoctor])) ?>">
        <input type="hidden" name="action" value="save_appointment"><input type="hidden" name="csrf_token" value="<?= h($_SESSION['appointments_csrf']) ?>"><input type="hidden" name="appointment_id" id="appointment-id" value="<?= h($formValues['appointment_id']) ?>">
        <?php if ($hasPatientRelation): ?><div class="field"><label for="patient-id">Patient *</label><select id="patient-id" name="<?= h($patientInputName) ?>" required><option value="">Select patient</option><?php foreach ($patientOptions as $patientOption): ?><option value="<?= h($patientOption['id']) ?>" <?= (string)$formValues['patient_value'] === (string)$patientOption['id'] ? 'selected' : '' ?>><?= h($patientOption['full_name']) ?><?= !empty($patientOption['patient_number']) ? ' · ' . h($patientOption['patient_number']) : '' ?></option><?php endforeach; ?></select><?php if (!$patientOptions): ?><span class="field-help">Add a patient record before booking an appointment.</span><?php endif; ?></div>
        <?php else: ?><div class="field"><label for="patient-name">Patient name *</label><input id="patient-name" name="<?= h($patientInputName) ?>" maxlength="150" required value="<?= h($formValues['patient_value']) ?>"></div><?php endif; ?>
        <div class="field"><label for="doctor-select">Doctor *</label><select id="doctor-select" name="<?= h($doctorInputName) ?>" required><option value="">Select doctor</option><?php foreach ($doctorOptions as $doctorOption): ?><option value="<?= h($doctorOption['option_value']) ?>" <?= (string)$formValues['doctor_value'] === (string)$doctorOption['option_value'] ? 'selected' : '' ?>><?= h($doctorOption['full_name']) ?></option><?php endforeach; ?></select><?php if (!$doctorOptions): ?><span class="field-help">Assign a doctor staff profile before booking.</span><?php endif; ?></div>
        <?php if ($hasDepartmentRelation): ?><div class="field"><label for="department-select">Department</label><select id="department-select" name="<?= h($departmentInputName) ?>"><option value="">Not assigned</option><?php foreach ($departmentOptions as $departmentOption): ?><option value="<?= (int)$departmentOption['id'] ?>" <?= (string)$formValues['department_value'] === (string)$departmentOption['id'] ? 'selected' : '' ?>><?= h($departmentOption['name']) ?></option><?php endforeach; ?></select></div>
        <?php elseif (isset($appointmentColumns['department'])): ?><div class="field"><label for="department-name">Department</label><input id="department-name" name="<?= h($departmentInputName) ?>" maxlength="100" value="<?= h($formValues['department_value']) ?>"></div><?php endif; ?>
        <div class="field"><label for="appointment-date">Date *</label><div class="date-input"><svg class="date-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg><input id="appointment-date" name="appointment_date" type="date" required value="<?= h($formValues['appointment_date']) ?>"></div></div>
        <div class="field"><label for="appointment-time">Time *</label><input id="appointment-time" name="appointment_time" type="time" required value="<?= h($formValues['appointment_time']) ?>"></div>
        <?php if (isset($appointmentColumns['reason'])): ?><div class="field full"><label for="appointment-reason">Reason for visit</label><input id="appointment-reason" name="reason" maxlength="255" value="<?= h($formValues['reason']) ?>"></div><?php endif; ?>
        <div class="field full"><label for="appointment-notes">Notes</label><textarea id="appointment-notes" name="notes"><?= h($formValues['notes']) ?></textarea></div>
        <div class="form-actions"><button class="secondary-button" id="appointment-modal-cancel" type="button">Cancel</button><button class="primary-button" type="submit" <?= $canAddAppointment ? '' : 'disabled' ?>><?= $formValues['appointment_id'] !== '' ? 'Save Reschedule' : 'Book Appointment' ?></button></div>
      </form>
    </div>
  </section>
  <section class="modal-backdrop" id="details-modal" aria-label="Appointment details" hidden>
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="details-title"><header class="modal-header"><h2 id="details-title">Appointment Details</h2><button class="close-button" id="details-close" type="button" aria-label="Close details">×</button></header><div class="details-grid" id="details-content"></div></div>
  </section>
  <script>
    (() => {
      const sidebar = document.querySelector("#sidebar");
      const menuToggle = document.querySelector("#menu-toggle");
      const backdrop = document.querySelector("#sidebar-backdrop");
      const appointmentModal = document.querySelector("#appointment-modal");
      const detailsModal = document.querySelector("#details-modal");
      const form = document.querySelector("#appointment-form");
      const topSearch = document.querySelector("#top-search");
      const filterSearch = document.querySelector("#appointment-filters input[name='search']");
      const openForm = () => {
        appointmentModal.hidden = false;
        const first = form.querySelector("select:not([disabled]), input:not([type=hidden])");
        if (first) first.focus();
      };
      const openDetails = (appointment) => {
        const fields = [["Appointment ID", "appointment_number"], ["Patient", "patient_name"], ["Doctor", "doctor_name"], ["Department", "department_name"], ["Date", "appointment_date"], ["Time", "appointment_time"], ["Status", "status"], ["Reason", "reason"], ["Notes", "notes"]];
        const content = document.querySelector("#details-content");
        content.replaceChildren();
        fields.forEach(([label, key]) => {
          const item = document.createElement("div");
          item.className = "detail-item" + (["reason", "notes"].includes(key) ? " full" : "");
          const title = document.createElement("strong");
          title.textContent = label;
          const value = document.createElement("span");
          value.textContent = appointment[key] || "Not recorded";
          item.append(title, value);
          content.append(item);
        });
        detailsModal.hidden = false;
      };
      document.querySelector("#book-appointment-button").addEventListener("click", openForm);
      const emptyBookButton = document.querySelector("#empty-book-button");
      if (emptyBookButton) emptyBookButton.addEventListener("click", openForm);
      document.querySelector("#appointment-modal-close").addEventListener("click", () => { appointmentModal.hidden = true; });
      document.querySelector("#appointment-modal-cancel").addEventListener("click", () => { appointmentModal.hidden = true; });
      document.querySelector("#details-close").addEventListener("click", () => { detailsModal.hidden = true; });
      document.querySelectorAll(".view-appointment").forEach((button) => {
        button.addEventListener("click", () => openDetails(JSON.parse(button.dataset.appointment)));
      });
      document.querySelectorAll(".reschedule-appointment").forEach((button) => {
        button.addEventListener("click", () => {
          const appointment = JSON.parse(button.dataset.appointment);
          document.querySelector("#appointment-modal-title").textContent = "Reschedule Appointment";
          document.querySelector("#appointment-id").value = appointment.id;
          const values = {
            patient_id: appointment.patient_id,
            patient_name: appointment.patient_name,
            doctor_id: appointment.doctor_id,
            doctor_name: appointment.doctor_name,
            department_id: appointment.department_id,
            department: appointment.department_name,
            appointment_date: appointment.appointment_date,
            appointment_time: appointment.appointment_time,
            reason: appointment.reason,
            notes: appointment.notes
          };
          Object.keys(values).forEach((key) => {
            const input = form.elements.namedItem(key);
            if (input) input.value = values[key] || "";
          });
          openForm();
        });
      });
      [appointmentModal, detailsModal].forEach((modal) => {
        modal.addEventListener("click", (event) => {
          if (event.target === modal) modal.hidden = true;
        });
      });
      document.querySelectorAll("#appointment-filters select, #appointment-filters input[type=date]").forEach((input) => {
        input.addEventListener("change", () => document.querySelector("#appointment-filters").requestSubmit());
      });
      topSearch.addEventListener("input", () => { filterSearch.value = topSearch.value; });
      topSearch.addEventListener("keydown", (event) => {
        if (event.key === "Enter") {
          event.preventDefault();
          document.querySelector("#appointment-filters").requestSubmit();
        }
      });
      filterSearch.addEventListener("input", () => { topSearch.value = filterSearch.value; });
      menuToggle.addEventListener("click", () => {
        const open = !sidebar.classList.contains("open");
        sidebar.classList.toggle("open", open);
        backdrop.hidden = !open;
        menuToggle.setAttribute("aria-expanded", String(open));
      });
      backdrop.addEventListener("click", () => {
        sidebar.classList.remove("open");
        backdrop.hidden = true;
        menuToggle.setAttribute("aria-expanded", "false");
      });
      document.addEventListener("keydown", (event) => {
        if (event.key === "Escape") {
          appointmentModal.hidden = true;
          detailsModal.hidden = true;
          sidebar.classList.remove("open");
          backdrop.hidden = true;
          menuToggle.setAttribute("aria-expanded", "false");
        }
      });
      <?php if ($formOpen || $autoOpenAdd): ?>
      document.querySelector("#appointment-modal").hidden = false;
      <?php endif; ?>
    })();
  </script>
</body>
</html>
