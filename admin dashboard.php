<?php
session_start();
require_once __DIR__ . '/db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'admin') {
    header('Location: index.html');
    exit;
}

$adminName = $_SESSION['user_name'] ?? 'Admin User';
$adminInitials = '';
$nameParts = explode(' ', $adminName);
if (count($nameParts) >= 2) {
    $adminInitials = strtoupper($nameParts[0][0] . $nameParts[1][0]);
} else {
    $adminInitials = strtoupper(substr($adminName, 0, 2));
}
$adminUnreadStmt = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE recipient_id = ? AND read_at IS NULL');
$adminUnreadStmt->execute([(int)$_SESSION['user_id']]);
$adminUnreadMessages = (int)$adminUnreadStmt->fetchColumn();

if (empty($_SESSION['patient_form_csrf'])) {
    $_SESSION['patient_form_csrf'] = bin2hex(random_bytes(32));
}
$patientFormMessage = '';
$patientFormError = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_patient') {
    $patientToken = $_POST['csrf_token'] ?? '';
    if (!is_string($patientToken) || !hash_equals($_SESSION['patient_form_csrf'], $patientToken)) {
        $patientFormMessage = 'Your form session expired. Please try again.';
        $patientFormError = true;
    } else {
        $fullName = trim($_POST['full_name'] ?? '');
        $dateOfBirth = trim($_POST['date_of_birth'] ?? '');
        $gender = trim($_POST['gender'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $medicalCondition = trim($_POST['medical_condition'] ?? '');
        $status = trim($_POST['status'] ?? 'New Patient');
        $validGenders = ['Female', 'Male', 'Other'];
        $validStatuses = ['Follow Up', 'New Patient', 'In Treatment'];

        if ($fullName === '' || $dateOfBirth === '' || $gender === '' || $phone === '') {
            $patientFormMessage = 'Full name, date of birth, gender, and phone are required.';
            $patientFormError = true;
        } elseif (!in_array($gender, $validGenders, true) || !in_array($status, $validStatuses, true)) {
            $patientFormMessage = 'Please select valid gender and status values.';
            $patientFormError = true;
        } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $patientFormMessage = 'Please enter a valid email address.';
            $patientFormError = true;
        } else {
            try {
                $birthDate = new DateTimeImmutable($dateOfBirth);
                if ($birthDate >= new DateTimeImmutable('today')) {
                    throw new Exception('Invalid date of birth');
                }
                $stmt = $pdo->prepare(
                    "INSERT INTO patients
                        (full_name, date_of_birth, gender, email, phone, address, medical_condition, status, last_visit, created_by)
                     VALUES (?, ?, ?, NULLIF(?, ''), ?, NULLIF(?, ''), NULLIF(?, ''), ?, CURDATE(), ?)"
                );
                $stmt->execute([
                    $fullName,
                    $birthDate->format('Y-m-d'),
                    $gender,
                    $email,
                    $phone,
                    $address,
                    $medicalCondition,
                    $status,
                    $_SESSION['user_id']
                ]);
                $patientFormMessage = 'Patient added successfully.';
            } catch (PDOException $e) {
                error_log('Patient insert failed: ' . $e->getMessage());
                $patientFormMessage = 'Could not save the patient. Please try again.';
                $patientFormError = true;
            } catch (Exception $e) {
                $patientFormMessage = 'Please enter a valid date of birth.';
                $patientFormError = true;
            }
        }
    }
}

$quickActionMessage = '';
$quickActionError = false;
$quickActionType = is_string($_GET['quick_action'] ?? null)
    && in_array($_GET['quick_action'], ['schedule_appointment', 'generate_report', 'create_prescription'], true)
    ? $_GET['quick_action']
    : '';

$quickAppointmentColumns = [];
$quickAppointmentColumnTypes = [];
foreach ($pdo->query('SHOW COLUMNS FROM appointments')->fetchAll() as $column) {
    $quickAppointmentColumns[$column['Field']] = true;
    $quickAppointmentColumnTypes[$column['Field']] = $column['Type'];
}
$quickPatientOptions = $pdo->query('SELECT id, full_name FROM patients ORDER BY full_name')->fetchAll();
$quickDoctorOptions = $pdo->query(
    "SELECT s.id AS id, u.full_name
     FROM staff s JOIN users u ON u.id = s.user_id
     WHERE s.staff_type = 'doctor' AND u.role = 'doctor'
     ORDER BY u.full_name"
)->fetchAll();
$quickDepartmentOptions = $pdo->query('SELECT id, name FROM departments ORDER BY name')->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') !== 'add_patient') {
    $action = is_string($_POST['action'] ?? null) ? trim($_POST['action']) : '';
    $quickActionToken = $_POST['csrf_token'] ?? '';
    $quickActionType = $action;
    $validActions = ['add_staff', 'schedule_appointment', 'generate_report', 'create_prescription', 'manage_inventory', 'system_settings'];

    if (!in_array($action, $validActions, true)) {
        $quickActionMessage = 'The requested action is not valid.';
        $quickActionError = true;
    } elseif (!is_string($quickActionToken) || !hash_equals($_SESSION['patient_form_csrf'], $quickActionToken)) {
        $quickActionMessage = 'Your form session expired. Please try again.';
        $quickActionError = true;
    } else {
        try {
            if ($action === 'add_staff') {
                $fullName = trim($_POST['full_name'] ?? '');
                $email = trim($_POST['email'] ?? '');
                $role = trim($_POST['role'] ?? '');
                $password = $_POST['password'] ?? '';
                $validRoles = ['staff', 'doctor', 'nurse', 'admin'];
                if ($fullName === '' || $email === '' || $password === '' || !in_array($role, $validRoles, true)) {
                    throw new InvalidArgumentException('Full name, email, role, and password are required.');
                }
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new InvalidArgumentException('Please enter a valid email address.');
                }
                $stmt = $pdo->prepare("INSERT INTO users (full_name, role, email, password_hash) VALUES (?, ?, ?, ?)");
                $stmt->execute([$fullName, $role, $email, password_hash($password, PASSWORD_DEFAULT)]);
                $quickActionMessage = 'Staff account added successfully.';
            } elseif ($action === 'schedule_appointment') {
                $patientInput = isset($quickAppointmentColumns['patient_id']) ? 'patient_id' : 'patient_name';
                $doctorInput = isset($quickAppointmentColumns['doctor_id']) ? 'doctor_id' : 'doctor_name';
                $departmentInput = isset($quickAppointmentColumns['department_id']) ? 'department_id' : 'department';
                $patientValue = is_string($_POST[$patientInput] ?? null) ? trim($_POST[$patientInput]) : '';
                $doctorValue = is_string($_POST[$doctorInput] ?? null) ? trim($_POST[$doctorInput]) : '';
                $departmentValue = is_string($_POST[$departmentInput] ?? null) ? trim($_POST[$departmentInput]) : '';
                $appointmentDateInput = is_string($_POST['appointment_date'] ?? null) ? trim($_POST['appointment_date']) : '';
                $appointmentTime = is_string($_POST['appointment_time'] ?? null) ? trim($_POST['appointment_time']) : '';
                $reason = is_string($_POST['reason'] ?? null) ? trim($_POST['reason']) : '';
                $notes = is_string($_POST['notes'] ?? null) ? trim($_POST['notes']) : '';
                $appointmentDate = DateTimeImmutable::createFromFormat('!Y-m-d', $appointmentDateInput);
                $dateErrors = DateTimeImmutable::getLastErrors();
                $validDate = $appointmentDate
                    && (!$dateErrors || (!$dateErrors['warning_count'] && !$dateErrors['error_count']))
                    && $appointmentDate->format('Y-m-d') === $appointmentDateInput;
                $validTime = preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $appointmentTime) === 1;
                if ($patientValue === '' || $doctorValue === '' || !$validDate || !$validTime
                    || strlen($reason) > 255 || strlen($notes) > 2000) {
                    throw new InvalidArgumentException('Select a patient and doctor, enter a valid date and time, and check optional field lengths.');
                }

                if (isset($quickAppointmentColumns['patient_id'])) {
                    $stmt = $pdo->prepare('SELECT COUNT(*) FROM patients WHERE id = ?');
                    $stmt->execute([$patientValue]);
                    if ((int)$stmt->fetchColumn() !== 1) {
                        throw new InvalidArgumentException('Select an existing patient record.');
                    }
                } else {
                    $stmt = $pdo->prepare('SELECT COUNT(*) FROM patients WHERE full_name = ?');
                    $stmt->execute([$patientValue]);
                    if ((int)$stmt->fetchColumn() < 1) {
                        throw new InvalidArgumentException('Select an existing patient record.');
                    }
                }
                if (isset($quickAppointmentColumns['doctor_id'])) {
                    $stmt = $pdo->prepare(
                        "SELECT COUNT(*) FROM staff s JOIN users u ON u.id = s.user_id
                         WHERE s.id = ? AND s.staff_type = 'doctor' AND u.role = 'doctor'"
                    );
                    $stmt->execute([$doctorValue]);
                    if ((int)$stmt->fetchColumn() !== 1) {
                        throw new InvalidArgumentException('Select a doctor with a staff profile.');
                    }
                } else {
                    $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = 'doctor' AND full_name = ?");
                    $stmt->execute([$doctorValue]);
                    if ((int)$stmt->fetchColumn() !== 1) {
                        throw new InvalidArgumentException('Select a registered doctor.');
                    }
                }
                if (isset($quickAppointmentColumns['department_id']) && $departmentValue !== '') {
                    $stmt = $pdo->prepare('SELECT COUNT(*) FROM departments WHERE id = ?');
                    $stmt->execute([$departmentValue]);
                    if ((int)$stmt->fetchColumn() !== 1) {
                        throw new InvalidArgumentException('Select a valid department.');
                    }
                } elseif (isset($quickAppointmentColumns['department']) && $departmentValue !== '') {
                    $stmt = $pdo->prepare('SELECT COUNT(*) FROM departments WHERE name = ?');
                    $stmt->execute([$departmentValue]);
                    if ((int)$stmt->fetchColumn() !== 1) {
                        throw new InvalidArgumentException('Select a valid department.');
                    }
                }

                $appointmentData = [];
                if (isset($quickAppointmentColumns['patient_id'])) {
                    $appointmentData['patient_id'] = (int)$patientValue;
                } elseif (isset($quickAppointmentColumns['patient_name'])) {
                    $appointmentData['patient_name'] = $patientValue;
                } else {
                    throw new InvalidArgumentException('Appointments are not configured with a patient field.');
                }
                if (isset($quickAppointmentColumns['doctor_id'])) {
                    $appointmentData['doctor_id'] = (int)$doctorValue;
                } elseif (isset($quickAppointmentColumns['doctor_name'])) {
                    $appointmentData['doctor_name'] = $doctorValue;
                } else {
                    throw new InvalidArgumentException('Appointments are not configured with a doctor field.');
                }
                if (isset($quickAppointmentColumns['scheduled_at'])) {
                    $appointmentData['scheduled_at'] = $appointmentDate->format('Y-m-d') . ' ' . $appointmentTime . ':00';
                } else {
                    if (!isset($quickAppointmentColumns['appointment_date'], $quickAppointmentColumns['appointment_time'])) {
                        throw new InvalidArgumentException('Appointments are not configured with a date and time.');
                    }
                    $appointmentData['appointment_date'] = $appointmentDate->format('Y-m-d');
                    $appointmentData['appointment_time'] = $appointmentTime . ':00';
                }
                if (isset($quickAppointmentColumns['department_id'])) {
                    $appointmentData['department_id'] = $departmentValue !== '' ? (int)$departmentValue : null;
                } elseif (isset($quickAppointmentColumns['department'])) {
                    $appointmentData['department'] = $departmentValue !== '' ? $departmentValue : null;
                }
                if (isset($quickAppointmentColumns['duration_minutes'])) {
                    $appointmentData['duration_minutes'] = 30;
                }
                if (isset($quickAppointmentColumns['reason'])) {
                    $appointmentData['reason'] = $reason !== '' ? $reason : null;
                }
                if (isset($quickAppointmentColumns['notes'])) {
                    $appointmentData['notes'] = $notes !== '' ? $notes : null;
                }
                if (isset($quickAppointmentColumns['created_by'])) {
                    $appointmentData['created_by'] = (int)$_SESSION['user_id'];
                }
                if (isset($quickAppointmentColumns['status'])) {
                    $scheduledStatus = 'scheduled';
                    if (preg_match('/^enum\\((.*)\\)$/i', $quickAppointmentColumnTypes['status'] ?? '', $statusMatch)) {
                        preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $statusMatch[1], $statusMatches);
                        foreach ($statusMatches[1] as $statusValue) {
                            $statusValue = str_replace("\\'", "'", $statusValue);
                            if (strtolower($statusValue) === 'scheduled') {
                                $scheduledStatus = $statusValue;
                                break;
                            }
                        }
                    }
                    $appointmentData['status'] = $scheduledStatus;
                }
                $quotedColumns = array_map(static function ($column) {
                    return '`' . str_replace('`', '``', $column) . '`';
                }, array_keys($appointmentData));
                $placeholders = implode(', ', array_fill(0, count($appointmentData), '?'));
                $stmt = $pdo->prepare(
                    'INSERT INTO appointments (' . implode(', ', $quotedColumns) . ') VALUES (' . $placeholders . ')'
                );
                $stmt->execute(array_values($appointmentData));
                $quickActionMessage = 'Appointment scheduled successfully.';
            } elseif ($action === 'generate_report') {
                $title = is_string($_POST['title'] ?? null) ? trim($_POST['title']) : '';
                $reportType = is_string($_POST['report_type'] ?? null) ? trim($_POST['report_type']) : '';
                $dateFrom = is_string($_POST['date_from'] ?? null) ? trim($_POST['date_from']) : '';
                $dateTo = is_string($_POST['date_to'] ?? null) ? trim($_POST['date_to']) : '';
                $notes = is_string($_POST['notes'] ?? null) ? trim($_POST['notes']) : '';
                $validReportTypes = ['Analytics', 'Patient Summary', 'Lab Summary', 'Treatment Report'];
                $parsedFrom = $dateFrom === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $dateFrom);
                $fromErrors = $dateFrom === '' ? false : DateTimeImmutable::getLastErrors();
                $parsedTo = $dateTo === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $dateTo);
                $toErrors = $dateTo === '' ? false : DateTimeImmutable::getLastErrors();
                $validFrom = $dateFrom === '' || ($parsedFrom
                    && (!$fromErrors || (!$fromErrors['warning_count'] && !$fromErrors['error_count']))
                    && $parsedFrom->format('Y-m-d') === $dateFrom);
                $validTo = $dateTo === '' || ($parsedTo
                    && (!$toErrors || (!$toErrors['warning_count'] && !$toErrors['error_count']))
                    && $parsedTo->format('Y-m-d') === $dateTo);
                if ($title === '' || strlen($title) > 150 || !in_array($reportType, $validReportTypes, true)
                    || !$validFrom || !$validTo || ($parsedFrom && $parsedTo && $parsedFrom > $parsedTo)
                    || strlen($notes) > 2000) {
                    throw new InvalidArgumentException('Enter a report title, valid type and date range, and check the notes length.');
                }
                $stmt = $pdo->prepare(
                    "INSERT INTO reports (title, report_type, date_from, date_to, notes, created_by)
                     VALUES (?, ?, NULLIF(?, ''), NULLIF(?, ''), NULLIF(?, ''), ?)"
                );
                $stmt->execute([$title, $reportType, $dateFrom, $dateTo, $notes, $_SESSION['user_id']]);
                $quickActionMessage = 'Report record created successfully.';
            } elseif ($action === 'create_prescription') {
                $patientId = is_string($_POST['patient_id'] ?? null) ? filter_var($_POST['patient_id'], FILTER_VALIDATE_INT) : false;
                $prescriberId = is_string($_POST['prescriber_id'] ?? null) ? filter_var($_POST['prescriber_id'], FILTER_VALIDATE_INT) : false;
                $medication = is_string($_POST['medication'] ?? null) ? trim($_POST['medication']) : '';
                $dosage = is_string($_POST['dosage'] ?? null) ? trim($_POST['dosage']) : '';
                $instructions = is_string($_POST['instructions'] ?? null) ? trim($_POST['instructions']) : '';
                if ($patientId === false || $patientId < 1 || $prescriberId === false || $prescriberId < 1
                    || $medication === '' || strlen($medication) > 150 || strlen($dosage) > 120 || strlen($instructions) > 10000) {
                    throw new InvalidArgumentException('Select a patient and doctor, enter medication, and check field lengths.');
                }
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM patients WHERE id = ?');
                $stmt->execute([$patientId]);
                if ((int)$stmt->fetchColumn() !== 1) {
                    throw new InvalidArgumentException('Select an existing patient record.');
                }
                $stmt = $pdo->prepare(
                    "SELECT COUNT(*) FROM staff s JOIN users u ON u.id = s.user_id
                     WHERE s.id = ? AND s.staff_type = 'doctor' AND u.role = 'doctor'"
                );
                $stmt->execute([$prescriberId]);
                if ((int)$stmt->fetchColumn() !== 1) {
                    throw new InvalidArgumentException('Select a doctor with a staff profile.');
                }
                $stmt = $pdo->prepare(
                    "INSERT INTO prescriptions
                        (patient_id, prescriber_id, medication, dosage, instructions, status)
                     VALUES (?, ?, ?, NULLIF(?, ''), NULLIF(?, ''), 'active')"
                );
                $stmt->execute([$patientId, $prescriberId, $medication, $dosage, $instructions]);
                $quickActionMessage = 'Prescription created successfully.';
            } elseif ($action === 'manage_inventory') {
                $itemName = trim($_POST['item_name'] ?? '');
                $category = trim($_POST['category'] ?? '');
                $quantity = trim($_POST['quantity'] ?? '');
                $unit = trim($_POST['unit'] ?? '');
                $reorderLevel = trim($_POST['reorder_level'] ?? '0');
                if ($itemName === '' || $quantity === '' || !ctype_digit($quantity) || !ctype_digit($reorderLevel)) {
                    throw new InvalidArgumentException('Item name and valid quantity values are required.');
                }
                $stmt = $pdo->prepare(
                    "INSERT INTO inventory (item_name, category, quantity, unit, reorder_level, created_by)
                     VALUES (?, NULLIF(?, ''), ?, NULLIF(?, ''), ?, ?)"
                );
                $stmt->execute([$itemName, $category, (int)$quantity, $unit, (int)$reorderLevel, $_SESSION['user_id']]);
                $quickActionMessage = 'Inventory item added successfully.';
            } elseif ($action === 'system_settings') {
                $hospitalName = trim($_POST['hospital_name'] ?? '');
                $timezone = trim($_POST['timezone'] ?? '');
                $lowStockThreshold = trim($_POST['low_stock_threshold'] ?? '');
                if ($hospitalName === '' || $timezone === '' || $lowStockThreshold === '' || !ctype_digit($lowStockThreshold)) {
                    throw new InvalidArgumentException('Hospital name, timezone, and threshold are required.');
                }
                $stmt = $pdo->prepare(
                    "INSERT INTO system_settings (setting_key, setting_value, updated_by)
                     VALUES (?, ?, ?)
                     ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)"
                );
                foreach (['hospital_name' => $hospitalName, 'timezone' => $timezone, 'low_stock_threshold' => $lowStockThreshold] as $key => $value) {
                    $stmt->execute([$key, $value, $_SESSION['user_id']]);
                }
                $quickActionMessage = 'System settings saved successfully.';
            }
        } catch (InvalidArgumentException $e) {
            $quickActionMessage = $e->getMessage();
            $quickActionError = true;
        } catch (PDOException $e) {
            error_log('Admin quick action failed: ' . $e->getMessage());
            $quickActionMessage = 'Could not save this information. Please try again.';
            $quickActionError = true;
        }
    }
}

    $appointmentColumns = [];
    foreach ($pdo->query('SHOW COLUMNS FROM appointments')->fetchAll() as $column) {
      $appointmentColumns[$column['Field']] = true;
    }
    $appointmentDateExpression = isset($appointmentColumns['scheduled_at']) ? 'DATE(scheduled_at)' : 'appointment_date';

    $dashboardStats = $pdo->query(
      "SELECT
        (SELECT COUNT(*) FROM patients) AS total_patients,
        (SELECT COUNT(*) FROM users WHERE role IN ('doctor', 'nurse', 'staff')) AS total_staff,
        (SELECT COUNT(*) FROM appointments WHERE " . $appointmentDateExpression . " = CURDATE()) AS today_appointments,
        (SELECT COALESCE(SUM(amount), 0) FROM payments WHERE status = 'completed') AS total_revenue,
        (SELECT COALESCE(SUM(quantity), 0) FROM inventory) AS inventory_units,
        (SELECT COUNT(*) FROM inventory) AS inventory_items"
    )->fetch();

    $departmentNameExpression = "'Unassigned'";
    $departmentJoin = '';
    $departmentChartFilter = ' WHERE 1 = 0';
    if (isset($appointmentColumns['department_id'])) {
      $departmentNameExpression = "COALESCE(NULLIF(d.name, ''), 'Unassigned')";
      $departmentJoin = ' LEFT JOIN departments d ON d.id = a.department_id';
      $departmentChartFilter = " WHERE NULLIF(TRIM(d.name), '') IS NOT NULL AND LOWER(TRIM(d.name)) <> 'unassigned'";
    } elseif (isset($appointmentColumns['department'])) {
      $departmentNameExpression = "COALESCE(NULLIF(a.department, ''), 'Unassigned')";
      $departmentChartFilter = " WHERE NULLIF(TRIM(a.department), '') IS NOT NULL AND LOWER(TRIM(a.department)) <> 'unassigned'";
    }
    $departmentChartRows = $pdo->query(
      'SELECT ' . $departmentNameExpression . ' AS department_name, COUNT(*) AS total ' .
      'FROM appointments a' . $departmentJoin . $departmentChartFilter .
      ' GROUP BY department_name ORDER BY total DESC, department_name LIMIT 5'
    )->fetchAll();
    $departmentMaximum = 0;
    foreach ($departmentChartRows as $departmentRow) {
      $departmentMaximum = max($departmentMaximum, (int)$departmentRow['total']);
    }
    $departmentAxisMaximum = max(1, $departmentMaximum);
    $departmentPlotLeft = 48;
    $departmentPlotWidth = 302;
    $departmentSlotWidth = $departmentChartRows ? $departmentPlotWidth / count($departmentChartRows) : $departmentPlotWidth;
    $departmentColors = ['#2677dc', '#18a273', '#8852d4', '#ee9827', '#df4c51'];
    $departmentBars = [];
    $departmentChartDescription = [];
    foreach ($departmentChartRows as $index => $departmentRow) {
      $departmentTotal = (int)$departmentRow['total'];
      $barHeight = $departmentTotal / $departmentAxisMaximum * 105;
      $barX = $departmentPlotLeft + $departmentSlotWidth * $index + ($departmentSlotWidth - 35) / 2;
      $departmentBars[] = [
        'x' => $barX,
        'center' => $barX + 17.5,
        'y' => 135 - $barHeight,
        'height' => $barHeight,
        'total' => $departmentTotal,
        'label' => (string)$departmentRow['department_name'],
        'color' => $departmentColors[$index % count($departmentColors)],
        'labelWidth' => max(36, $departmentSlotWidth - 3)
      ];
      $departmentChartDescription[] = $departmentRow['department_name'] . ': ' . $departmentTotal . ' appointments';
    }

    $weeklyRevenue = array_fill(0, 7, 0.0);
    $weeklyRevenueRows = $pdo->query(
      "SELECT WEEKDAY(paid_at) AS weekday, SUM(amount) AS total
       FROM payments
       WHERE status = 'completed' AND YEARWEEK(paid_at, 1) = YEARWEEK(CURDATE(), 1)
       GROUP BY WEEKDAY(paid_at)"
    )->fetchAll();
    foreach ($weeklyRevenueRows as $revenueRow) {
      $weeklyRevenue[(int)$revenueRow['weekday']] = (float)$revenueRow['total'];
    }
    $revenueMaximum = max($weeklyRevenue);
    $revenueStep = max(1000, (int)(ceil($revenueMaximum / 5 / 1000) * 1000));
    $revenueAxisMaximum = $revenueStep * 5;
    $revenueTicks = [];
    for ($tickIndex = 0; $tickIndex <= 5; $tickIndex++) {
      $tickValue = $revenueStep * $tickIndex;
      $revenueTicks[] = [
        'y' => 133 - $tickIndex * 23,
        'label' => $tickValue >= 1000
          ? 'KSh ' . number_format($tickValue / 1000) . 'K'
          : 'KSh ' . number_format($tickValue)
      ];
    }
    $weekdays = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
    $revenueChartPoints = [];
    $revenueLinePath = '';
    foreach ($weeklyRevenue as $index => $amount) {
      $pointX = 54 + $index * 52;
      $pointY = 133 - ($amount / $revenueAxisMaximum * 112);
      $revenueLinePath .= ($index === 0 ? 'M' : ' L') . $pointX . ' ' . number_format($pointY, 2, '.', '');
      $revenueChartPoints[] = [
        'x' => $pointX,
        'y' => $pointY,
        'amount' => $amount,
        'day' => $weekdays[$index]
      ];
    }
    $revenueAreaPath = $revenueLinePath . ' L366 133 L54 133 Z';

    $roleDefinitions = [
      'doctor' => ['label' => 'Doctors', 'color' => '#287be0'],
      'nurse' => ['label' => 'Nurses', 'color' => '#1c9a70'],
      'admin' => ['label' => 'Administrators', 'color' => '#8552d4'],
      'staff' => ['label' => 'Staff', 'color' => '#efa52b'],
      'patient' => ['label' => 'Patients', 'color' => '#dd4b59']
    ];
    $roleCounts = array_fill_keys(array_keys($roleDefinitions), 0);
    $roleRows = $pdo->query('SELECT role, COUNT(*) AS total FROM users GROUP BY role')->fetchAll();
    foreach ($roleRows as $roleRow) {
      if (isset($roleCounts[$roleRow['role']])) {
        $roleCounts[$roleRow['role']] = (int)$roleRow['total'];
      }
    }
    $systemUserTotal = array_sum($roleCounts);
    $roleDonutStops = [];
    $roleLegend = [];
    $roleChartDescription = [];
    $roleStart = 0.0;
    foreach ($roleDefinitions as $roleKey => $roleDefinition) {
      $roleCount = $roleCounts[$roleKey];
      $roleLegend[] = $roleDefinition + ['count' => $roleCount];
      $roleChartDescription[] = $roleCount . ' ' . strtolower($roleDefinition['label']);
      if ($systemUserTotal > 0 && $roleCount > 0) {
        $roleEnd = $roleStart + $roleCount / $systemUserTotal * 100;
        $roleDonutStops[] = $roleDefinition['color'] . ' ' . number_format($roleStart, 2, '.', '') . '% ' . number_format($roleEnd, 2, '.', '') . '%';
        $roleStart = $roleEnd;
      }
    }
    $roleDonutBackground = $roleDonutStops
      ? 'conic-gradient(' . implode(', ', $roleDonutStops) . ')'
      : 'conic-gradient(#9aa8bb 0 100%)';

    $recentRegistrations = $pdo->query(
      "SELECT id, full_name AS person_name, 'Patient' AS person_type, '—' AS department_name, created_at
       FROM patients
       UNION ALL
       SELECT u.id, u.full_name,
           CASE u.role WHEN 'doctor' THEN 'Doctor' WHEN 'nurse' THEN 'Nurse' ELSE 'Staff' END,
           COALESCE(d.name, '—'), u.created_at
       FROM users u
       LEFT JOIN staff s ON s.user_id = u.id
       LEFT JOIN departments d ON d.id = s.department_id
       WHERE u.role IN ('doctor', 'nurse', 'staff')
       ORDER BY created_at DESC, id DESC
       LIMIT 5"
    )->fetchAll();

    $lowStockItems = $pdo->query(
      'SELECT item_name, quantity, unit, reorder_level FROM inventory ' .
      'WHERE quantity <= reorder_level ORDER BY quantity ASC, item_name LIMIT 5'
    )->fetchAll();
    $lowStockCount = (int)$pdo->query('SELECT COUNT(*) FROM inventory WHERE quantity <= reorder_level')->fetchColumn();

    $showAllActivities = ($_GET['activities'] ?? '') === 'all';
    $recentActivities = $pdo->query(
      "SELECT created_at AS event_at, 'Patient registered' AS event_title, full_name AS event_detail, 'patient' AS event_type
       FROM patients
       UNION ALL
       SELECT created_at, CONCAT(UPPER(LEFT(role, 1)), SUBSTRING(role, 2), ' account created'), full_name, 'staff'
       FROM users WHERE role IN ('doctor', 'nurse', 'staff')
       UNION ALL
       SELECT created_at, CONCAT('Lab test recorded: ', test_type), CONCAT(patient_name, ' - ', status), 'lab'
       FROM laboratory_tests
       UNION ALL
       SELECT p.paid_at, 'Payment received', CONCAT('KSh ', FORMAT(p.amount, 2), ' - Invoice ', i.invoice_number), 'payment'
       FROM payments p JOIN invoices i ON i.id = p.invoice_id
       WHERE p.status = 'completed'
       UNION ALL
       SELECT created_at, 'Inventory item added', item_name, 'inventory'
       FROM inventory
       ORDER BY event_at DESC
       LIMIT " . ($showAllActivities ? '50' : '5')
    )->fetchAll();

    $departmentDateExpression = isset($appointmentColumns['scheduled_at']) ? 'DATE(a.scheduled_at)' : 'a.appointment_date';
    $weekStartExpression = 'DATE_SUB(CURDATE(), INTERVAL WEEKDAY(CURDATE()) DAY)';
    $departmentPerformanceRows = $pdo->query(
      'SELECT ' . $departmentNameExpression . ' AS department_name, ' .
      'COUNT(DISTINCT CASE WHEN ' . $departmentDateExpression . ' BETWEEN ' . $weekStartExpression . ' AND CURDATE() THEN a.id END) AS appointments, ' .
      'COALESCE(SUM(pay.amount), 0) AS revenue ' .
      'FROM appointments a' . $departmentJoin .
      ' LEFT JOIN invoices i ON i.appointment_id = a.id' .
      " LEFT JOIN payments pay ON pay.invoice_id = i.id AND pay.status = 'completed'" .
      ' AND DATE(pay.paid_at) BETWEEN ' . $weekStartExpression . ' AND CURDATE()' .
      ' GROUP BY department_name HAVING appointments > 0 OR revenue > 0' .
      ' ORDER BY appointments DESC, revenue DESC, department_name LIMIT 5'
    )->fetchAll();

    $pendingInvoiceCount = (int)$pdo->query(
      "SELECT COUNT(*) FROM invoices WHERE status IN ('unpaid', 'partially_paid')"
    )->fetchColumn();
    $pendingLabCount = (int)$pdo->query(
      "SELECT COUNT(*) FROM laboratory_tests WHERE status IN ('Pending', 'In Progress')"
    )->fetchColumn();
    $dashboardNotifications = [];
    if ($lowStockCount > 0) {
      $dashboardNotifications[] = ['tone' => 'amber', 'title' => 'Inventory at or below reorder level', 'detail' => number_format($lowStockCount) . ' items need review.'];
    }
    if ($pendingInvoiceCount > 0) {
      $dashboardNotifications[] = ['tone' => '', 'title' => 'Invoices awaiting payment', 'detail' => number_format($pendingInvoiceCount) . ' unpaid or partially paid invoices.'];
    }
    if ($pendingLabCount > 0) {
      $dashboardNotifications[] = ['tone' => 'purple', 'title' => 'Laboratory tests in progress', 'detail' => number_format($pendingLabCount) . ' tests are pending or in progress.'];
    }
    if ((int)$dashboardStats['today_appointments'] > 0) {
      $dashboardNotifications[] = ['tone' => 'green', 'title' => 'Appointments scheduled today', 'detail' => number_format((int)$dashboardStats['today_appointments']) . ' appointments are on today’s schedule.'];
    }
    $dashboardNotificationCount = count($dashboardNotifications);

    $appointmentPatientInput = isset($quickAppointmentColumns['patient_id']) ? 'patient_id' : 'patient_name';
    $appointmentDoctorInput = isset($quickAppointmentColumns['doctor_id']) ? 'doctor_id' : 'doctor_name';
    $appointmentDepartmentInput = isset($quickAppointmentColumns['department_id']) ? 'department_id' : 'department';
    $appointmentPatientOptions = array_map(static function ($patient) use ($quickAppointmentColumns) {
      return [
        'value' => isset($quickAppointmentColumns['patient_id']) ? (string)$patient['id'] : $patient['full_name'],
        'label' => $patient['full_name']
      ];
    }, $quickPatientOptions);
    $appointmentDoctorOptions = array_map(static function ($doctor) use ($quickAppointmentColumns) {
      return [
        'value' => isset($quickAppointmentColumns['doctor_id']) ? (string)$doctor['id'] : $doctor['full_name'],
        'label' => $doctor['full_name']
      ];
    }, $quickDoctorOptions);
    $appointmentDepartmentOptions = array_map(static function ($department) use ($quickAppointmentColumns) {
      return [
        'value' => isset($quickAppointmentColumns['department_id']) ? (string)$department['id'] : $department['name'],
        'label' => $department['name']
      ];
    }, $quickDepartmentOptions);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#0b3975">
  <title>Administration Dashboard | HMS Hospital</title>
  <script src="messages-nav.js" defer></script>
  <style>
    :root {
      color-scheme: light;
      font-family: Inter, "Segoe UI", Arial, sans-serif;
      color: #17243a;
      background: #f5f7fb;
      font-synthesis: none;
      text-rendering: optimizeLegibility;
      -webkit-font-smoothing: antialiased;
      --navy: #0b3975;
      --blue: #2874d6;
      --muted: #78859a;
      --line: #e8edf4;
      --shadow: 0 3px 12px rgba(30, 55, 88, .055);
    }

    * { box-sizing: border-box; }
    html { scroll-behavior: smooth; }
    body { min-width: 320px; min-height: 100vh; margin: 0; }
    a { color: inherit; }
    button, input { font: inherit; }

    .app-shell { min-height: 100vh; display: grid; grid-template-columns: 170px minmax(0, 1fr); }

    .sidebar { position: sticky; top: 0; height: 100vh; display: flex; flex-direction: column; overflow-y: auto; padding: 17px 10px; color: #fff; background: linear-gradient(180deg,#121c40,#0c1737 72%,#101a3c) }
    .brand { display: flex; align-items: center; gap: 7px; padding: 0 4px; color: #fff; text-decoration: none; }
    .brand-mark { width: 37px; height: 40px; display: grid; place-items: center; }
    .brand-mark svg { width: 36px; height: 36px; }
    .brand-name { display: block; font-size: 23px; font-weight: 730; line-height: 1; }
    .brand-caption { display: block; margin-top: 3px; font-size: 8px; white-space: nowrap; }

    .admin-profile { display: flex; align-items: center; gap: 9px; margin: 20px 2px; padding: 0 4px; }
    .avatar { width: 40px; height: 40px; flex: 0 0 auto; display: grid; place-items: center; border-radius: 50%; color: #fff; background: #e58a42; font-size: 12px; font-weight: 700; }
    .admin-profile-info { min-width: 0; }
    .admin-profile h2 { overflow: hidden; margin: 0 0 3px; font-size: 12px; text-overflow: ellipsis; white-space: nowrap; }
    .admin-profile p { margin: 0; color: #aab8d5; font-size: 10px; }
    .admin-profile .online { display: inline-flex; align-items: center; gap: 5px; margin-top: 5px; color: #d3e2f5; font-size: 9px; }
    .admin-profile .online::before { width: 6px; height: 6px; border-radius: 50%; background: #56d47a; content: ""; }

    .nav-list { display: grid; gap: 3px; margin: 0; padding: 0; list-style: none; }
    .nav-link { min-height: 35px; display: flex; align-items: center; gap: 9px; padding: 0 9px; border-radius: 7px; color: #e0e6f4; font-size: 10px; text-decoration: none; }
    .nav-link svg { width: 17px; height: 17px; flex: 0 0 auto; }
    .nav-link:hover { color: #fff; background: rgba(255,255,255,.09); }
    .nav-link.active { color: #fff; background: #f07830; box-shadow: 0 5px 14px rgba(240,120,48,.22); }
    .sidebar-bottom { margin-top: auto; padding-top: 10px; }
    .sidebar-divider { height: 1px; margin: 0 6px 8px; background: rgba(255,255,255,.17); }

    .main-content { min-width: 0; padding: 14px 18px 10px; }
    .topbar { min-height: 55px; display: flex; align-items: center; justify-content: space-between; gap: 14px; margin: 0 2px 11px; }
    .welcome-copy h1 { margin: 0; color: #2874d6; font-size: 18px; font-weight: 740; line-height: 1.25; }
    .welcome-copy p { margin: 3px 0 0; color: var(--muted); font-size: 12px; }
    .topbar-actions { display: flex; align-items: center; gap: 13px; }
    .search-wrap { position: relative; }
    .search-wrap svg { position: absolute; top: 50%; left: 10px; width: 15px; height: 15px; color: #8d99aa; transform: translateY(-50%); pointer-events: none; }
    .search-wrap input { width: 172px; height: 29px; padding: 0 10px 0 31px; border: 1px solid #dfe5ed; border-radius: 9px; outline: none; color: #243248; background: #fff; font-size: 10px; }
    .search-wrap input:focus { border-color: #4285d1; box-shadow: 0 0 0 3px rgba(40, 103, 199, .12); }
    .topbar-button { position: relative; width: 28px; height: 30px; display: grid; place-items: center; padding: 0; border: 0; border-radius: 6px; color: #34445c; background: transparent; cursor: pointer; }
    .topbar-button:hover { color: var(--blue); background: #eaf1fa; }
    .topbar-button svg { width: 18px; height: 18px; }
    .notification-count { position: absolute; top: -1px; right: -2px; width: 14px; height: 14px; display: grid; place-items: center; border: 1px solid #fff; border-radius: 50%; color: #fff; background: #e83f50; font-size: 8px; font-weight: 700; }
    .date-time { color: #49566b; font-size: 10px; white-space: nowrap; }
    .menu-toggle { display: none; }

    .notification-panel { position: absolute; z-index: 30; top: 52px; right: 20px; width: min(300px, calc(100vw - 32px)); padding: 13px; border: 1px solid var(--line); border-radius: 10px; background: #fff; box-shadow: 0 12px 30px rgba(25, 45, 70, .16); }
    .notification-panel[hidden] { display: none; }
    .notification-panel h2 { margin: 0 0 8px; font-size: 13px; }
    .notification-panel p { margin: 0; padding: 8px 0; border-top: 1px solid var(--line); color: #59667b; font-size: 11px; line-height: 1.4; }

    .summary-grid { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 9px; margin-bottom: 10px; }
    .summary-card { min-width: 0; min-height: 96px; display: flex; align-items: center; gap: 8px; padding: 12px 10px; border: 1px solid #edf1f6; border-radius: 9px; background: #fff; box-shadow: var(--shadow); }
    .summary-icon { width: 35px; height: 35px; flex: 0 0 auto; display: grid; place-items: center; border-radius: 50%; }
    .summary-icon svg { width: 18px; height: 18px; }
    .tone-blue { color: #2775cb; background: #e8f1ff; }
    .tone-green { color: #299968; background: #e8f7ef; }
    .tone-purple { color: #7952bd; background: #f1eaff; }
    .tone-orange { color: #d78a1c; background: #fff3df; }
    .tone-red { color: #d94d58; background: #ffeaeb; }
    .summary-info { min-width: 0; flex: 1; }
    .summary-info h2 { margin: 1px 0 2px; color: #4a5669; font-size: 10px; font-weight: 550; line-height: 1.25; }
    .summary-value { color: #18243a; font-size: 21px; font-weight: 750; line-height: 1.1; white-space: nowrap; }
    .summary-link { display: inline-block; margin-top: 5px; color: #2874d6; font-size: 9px; font-weight: 600; text-decoration: none; }
    .summary-link:hover,.summary-link:focus-visible { color: #0b3975; text-decoration: underline; }

    .analytics-grid { display: grid; grid-template-columns: minmax(0, 1.1fr) minmax(0, 1.15fr) minmax(225px, .82fr); gap: 10px; margin-bottom: 10px; }
    .management-grid { display: grid; grid-template-columns: minmax(0, 1.1fr) minmax(0, 1.1fr) minmax(225px, .82fr); align-items: stretch; gap: 10px; margin-bottom: 8px; }
    .bottom-grid { display: grid; grid-template-columns: minmax(0, 1.1fr) minmax(0, 1.1fr) minmax(225px, .82fr); align-items: stretch; gap: 10px; }
    .admin-sections { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; margin-top: 10px; }
    .admin-section { scroll-margin-top: 14px; }
    .section-description { margin: -2px 0 9px; color: var(--muted); font-size: 9px; line-height: 1.5; }
    .section-actions { display: flex; flex-wrap: wrap; gap: 7px; margin-top: 9px; }
    .section-action { display: inline-flex; align-items: center; min-height: 28px; padding: 5px 9px; border: 0; border-radius: 6px; color: #fff; background: var(--blue); font-size: 9px; font-weight: 650; text-decoration: none; cursor: pointer; }
    .section-action:hover { filter: brightness(.94); }
    .section-empty { padding: 11px 8px; border: 1px dashed #dfe6ef; border-radius: 7px; color: var(--muted); font-size: 9px; text-align: center; }
    .panel { min-width: 0; padding: 9px 11px 8px; border: 1px solid #edf1f6; border-radius: 9px; background: #fff; box-shadow: var(--shadow); }
    .panel-header { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 8px; }
    .panel-links { display: flex; flex: 0 0 auto; align-items: center; gap: 8px; }
    .panel-title { display: flex; align-items: center; gap: 6px; min-width: 0; margin: 0; color: #17243a; font-size: 11px; font-weight: 700; }
    .panel-title svg { width: 14px; height: 14px; flex: 0 0 auto; color: #397fc7; }
    .panel-link { flex: 0 0 auto; color: #3376ba; font-size: 9px; font-weight: 600; text-decoration: none; }
    .panel-link:hover { text-decoration: underline; }
    .period-tag { padding: 3px 6px; border-radius: 5px; color: #2865a3; background: #e8f1ff; font-size: 8px; }

    .chart-panel { min-height: 164px; }
    .chart-svg { width: 100%; height: 126px; display: block; overflow: visible; }
    .chart-svg text { fill: #738095; font-family: inherit; font-size: 9px; }
    .chart-svg .grid-line { fill: none; stroke: #edf1f5; stroke-width: 1; }
    .chart-svg .axis-line { fill: none; stroke: #dce3ec; stroke-width: 1; }
    .chart-svg .bar-value { fill: #314159; font-size: 9px; font-weight: 650; }
    .chart-svg .axis-label { fill: #56657a; font-size: 8px; font-weight: 650; }
    #department-chart .chart-svg { height: 140px; }
    .user-chart-layout { min-height: 145px; display: flex; align-items: center; justify-content: space-around; gap: 9px; padding: 8px 0 5px; }
    .donut { width: 102px; height: 102px; flex: 0 0 auto; display: grid; place-items: center; border-radius: 50%; background: #9aa8bb; }
    .donut-inner { width: 62px; height: 62px; display: grid; align-content: center; justify-items: center; border-radius: 50%; background: #fff; }
    .donut-inner strong { color: #1b2940; font-size: 18px; line-height: 1; }
    .donut-inner span { margin-top: 3px; color: #778499; font-size: 8px; }
    .legend { display: grid; gap: 6px; margin: 0; padding: 0; list-style: none; }
    .legend li { display: grid; grid-template-columns: 8px minmax(0, 1fr) auto; align-items: center; gap: 5px; color: #606d80; font-size: 8px; white-space: nowrap; }
    .legend strong { color: #36445a; font-size: 8px; font-weight: 650; }
    .legend-dot { width: 7px; height: 7px; border-radius: 50%; }
    .doctor-dot { background: #287be0; }
    .nurse-dot { background: #1c9a70; }
    .admin-dot { background: #8552d4; }
    .lab-dot { background: #efa52b; }
    .pharmacy-dot { background: #dd4b59; }
    .other-dot { background: #9aa8bb; }

    .table-wrap { width: 100%; overflow-x: auto; }
    table { width: 100%; border-collapse: collapse; text-align: left; }
    th { padding: 5px 5px 7px; color: #748197; background: #f7f9fc; font-size: 8px; font-weight: 600; white-space: nowrap; }
    th:first-child { border-radius: 5px 0 0 5px; }
    th:last_child { border-radius: 0 5px 5px 0; }
    td { padding: 4px 5px; border-bottom: 1px solid #f0f2f6; color: #364257; font-size: 8px; white-space: nowrap; }
    tbody tr:last-child td { border-bottom: 0; }
    .person-cell { display: inline-flex; align-items: center; gap: 6px; font-weight: 600; }
    .person-initials { width: 18px; height: 18px; display: grid; place-items: center; border-radius: 50%; color: #3977ba; background: #e8f1fb; font-size: 7px; font-weight: 700; }
    .table-action { display: inline-block; margin-top: 7px; color: #3376ba; font-size: 9px; font-weight: 600; text-decoration: none; }
    .table-action:hover { text-decoration: underline; }
    .medicine-name { display: inline-flex; align-items: center; gap: 6px; }
    .pill-icon { color: #e68e42; font-size: 12px; }
    .stock-low { color: #d44b53; font-weight: 650; }
    .stock-threshold { color: #59677a; }

    .activity-list { display: grid; gap: 2px; }
    .activity-item { display: grid; grid-template-columns: 27px minmax(0, 1fr) auto; align-items: center; gap: 7px; padding: 2px 0; border-bottom: 1px solid #f0f2f6; }
    .activity-item:last-child { border-bottom: 0; }
    .activity-icon { width: 25px; height: 25px; display: grid; place-items: center; border-radius: 8px; }
    .activity-icon svg { width: 15px; height: 15px; }
    .activity-copy { min-width: 0; }
    .activity-copy strong { display: block; overflow: hidden; color: #304056; font-size: 8px; text-overflow: ellipsis; white-space: nowrap; }
    .activity-copy span { display: block; overflow: hidden; margin-top: 2px; color: #7d899a; font-size: 8px; text-overflow: ellipsis; white-space: nowrap; }
    .activity-time { color: #8290a1; font-size: 7px; white-space: nowrap; }
    .status-tag { display: inline-block; padding: 3px 6px; border-radius: 5px; color: #2b815e; background: #e8f7ef; font-size: 8px; }
    .status-tag.average { color: #ad741f; background: #fff3df; }
    .department-table td:last-child { text-align: right; }

    .notification-list { display: grid; }
    .system-note { display: grid; grid-template-columns: 24px minmax(0, 1fr); align-items: start; gap: 7px; padding: 4px 0; border-bottom: 1px solid #f0f2f6; }
    .system-note:last-child { border-bottom: 0; }
    .note-icon { width: 18px; height: 18px; display: grid; place-items: center; border-radius: 50%; color: #fff; background: #287be0; font-size: 10px; font-weight: 700; }
    .note-icon.green { background: #26a577; }
    .note-icon.amber { background: #efa52b; }
    .note-icon.purple { background: #8552d4; }
    .system-note strong { display: block; color: #334056; font-size: 8px; }
    .system-note span { display: block; margin-top: 2px; color: #7d899a; font-size: 8px; }

    .quick-actions { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
    .quick-action { min-width: 0; min-height: 40px; display: flex; align-items: center; justify-content: flex-start; gap: 8px; padding: 8px 10px; border: 1px solid rgba(15,35,60,.08); border-radius: 8px; color: #fff; font-size: 10px; font-weight: 650; line-height: 1.25; text-align: left; cursor: pointer; box-shadow: 0 2px 5px rgba(20,40,70,.08); transition: filter .15s ease, transform .15s ease, box-shadow .15s ease; }
    .quick-action:hover { filter: brightness(.96); transform: translateY(-1px); box-shadow: 0 5px 12px rgba(20,40,70,.13); }
    .quick-action:focus-visible { outline: 3px solid rgba(39,118,213,.3); outline-offset: 2px; }
    .quick-action svg { width: 16px; height: 16px; flex: 0 0 auto; }
    .quick-blue { background: #2277d4; }
    .quick-green { background: #2874d6; }
    .quick-purple { background: #3d66b0; }
    .quick-orange { background: #356eb7; }
    .quick-red { background: #24599b; }
    .quick-teal { background: #159bb1; }
    .quick-gray { background: #395a84; }
    .action-message { min-height: 0; margin: 0; color: #199b70; font-size: 9px; line-height: 1.35; text-align: center; }
    .action-message:not(:empty) { margin-top: 7px; }
    .flash { margin: 0 0 12px; padding: 10px 12px; border-radius: 7px; font-size: 10px; line-height: 1.4; }
    .flash.success { color: #21734f; background: #e5f5ec; }
    .flash.error { color: #a1323e; background: #fff0f1; }
    .modal-backdrop { position: fixed; z-index: 100; inset: 0; display: grid; place-items: center; padding: 16px; background: rgba(12,27,46,.48); }
    .modal-backdrop[hidden] { display: none; }
    .patient-modal { width: min(620px, 100%); max-height: calc(100vh - 32px); overflow-y: auto; border-radius: 10px; background: #fff; box-shadow: 0 18px 50px rgba(20,40,70,.24); }
    .patient-modal-header { display: flex; align-items: center; justify-content: space-between; padding: 14px 16px; border-bottom: 1px solid #e8edf4; }
    .patient-modal-header h2 { margin: 0; font-size: 15px; }
    .modal-close { width: 30px; height: 30px; border: 0; border-radius: 6px; color: #657187; background: #f1f4f8; cursor: pointer; }
    .patient-form { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 11px; padding: 16px; }
    .form-field { display: grid; gap: 5px; }
    .form-field.full { grid-column: 1 / -1; }
    .form-field label { color: #4b5870; font-size: 9px; font-weight: 700; }
    .form-field input, .form-field select, .form-field textarea { width: 100%; min-height: 36px; padding: 8px 9px; border: 1px solid #dfe6ef; border-radius: 6px; color: #263248; background: #fff; font: inherit; font-size: 10px; }
    .form-field textarea { min-height: 70px; resize: vertical; }
    .form-field input:focus, .form-field select:focus, .form-field textarea:focus { border-color: #4285d1; outline: 0; box-shadow: 0 0 0 3px rgba(40,103,199,.12); }
    .date-input{position:relative}.date-input input{padding-left:28px}.date-input .date-icon{position:absolute;left:9px;top:50%;transform:translateY(-50%);width:14px;height:14px;color:#64748b;pointer-events:none}
    .form-actions { grid-column: 1 / -1; display: flex; justify-content: flex-end; gap: 8px; padding-top: 3px; }
    .form-button { min-height: 34px; padding: 7px 12px; border-radius: 6px; font-size: 10px; font-weight: 700; cursor: pointer; }
    .form-button.secondary { border: 1px solid #dfe6ef; color: #59677b; background: #fff; }
    .form-button.primary { border: 0; color: #fff; background: #2277d4; }
    .form-feedback { grid-column: 1 / -1; margin: 0; color: #b64c55; font-size: 9px; }
    .form-feedback.success { color: #199b70; }
    #quick-action-fields { grid-column: 1 / -1; display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 11px; }

    .footer { padding: 9px 0 0; color: #8994a4; font-size: 8px; text-align: center; }
    .sidebar-backdrop { display: none; }

    @media (max-width: 1150px) {
      .app-shell { grid-template-columns: 190px minmax(0, 1fr); }
      .main-content { padding-right: 12px; padding-left: 12px; }
      .summary-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
      .analytics-grid, .management-grid, .bottom-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
      .admin-sections { grid-template-columns: repeat(2, minmax(0, 1fr)); }
      .users-panel, .activities-panel, .quick-panel { grid-column: 1 / -1; }
    }

    @media (max-width: 760px) {
      .app-shell { display: block; }
      .sidebar { position: fixed; left: 0; top: 0; width: 255px; transform: translateX(-105%); transition: transform .2s ease; }
      .sidebar.open { transform: translateX(0); }
      .sidebar-backdrop { position: fixed; z-index: 15; inset: 0; display: block; border: 0; background: rgba(12, 27, 46, .42); }
      .sidebar-backdrop[hidden] { display: none; }
      .main-content { padding: 11px 11px 9px; }
      .topbar { justify-content: flex-start; gap: 9px; }
      .menu-toggle { display: grid; flex: 0 0 auto; }
      .welcome-copy { flex: 1; min-width: 0; }
      .welcome-copy h1 { font-size: 15px; }
      .welcome-copy p { font-size: 10px; }
      .topbar-actions { gap: 4px; }
      .search-wrap input { width: min(145px, 30vw); }
      .date-time { display: none; }
      .summary-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 7px; }
      .summary-card { min-height: 88px; padding: 10px 8px; gap: 7px; }
      .summary-icon { width: 35px; height: 35px; border-radius: 50%; }
      .summary-icon svg { width: 18px; height: 18px; }
      .summary-info h2 { font-size: 9px; }
      .summary-value { font-size: 18px; }
      .summary-link { font-size: 8px; }
      .analytics-grid, .management-grid, .bottom-grid { grid-template-columns: minmax(0, 1fr); gap: 8px; }
      .admin-sections { grid-template-columns: minmax(0, 1fr); gap: 8px; }
      .users-panel, .activities-panel, .quick-panel { grid-column: auto; }
      .chart-panel { min-height: 0; }
      .chart-svg { height: 155px; }
      .user-chart-layout { justify-content: center; gap: 28px; }
      .panel { padding: 11px; }
      .notification-panel { top: 54px; right: 10px; }
    }

    @media (max-width: 390px) {
      .search-wrap input { width: 96px; }
      .topbar-actions { gap: 1px; }
      .summary-grid { grid-template-columns: minmax(0, 1fr); }
      .patient-form { grid-template-columns: minmax(0, 1fr); }
      #quick-action-fields { grid-template-columns: minmax(0, 1fr); }
    }

    @media (prefers-reduced-motion: reduce) {
      *, *::before, *::after { scroll-behavior: auto !important; transition-duration: .01ms !important; }
    }
  </style>
  <style>
    html, body { width: 100%; }
    body { min-width: 0; min-height: 100vh; min-height: 100dvh; }
    .app-shell { width: 100%; min-height: 100vh; min-height: 100dvh; }
    .sidebar { height: 100vh; height: 100dvh; }
  </style>
  <link rel="stylesheet" href="dashboard-sidebar.css">
</head>
<body data-user-role="admin">
  <div class="app-shell">
    <aside class="sidebar" id="sidebar" aria-label="Administration navigation">
      <a class="brand" href="admin dashboard.php" aria-label="HMS Hospital dashboard">
        <span class="brand-mark" aria-hidden="true">
          <svg viewBox="0 0 36 36" fill="none">
            <path d="M18 2 31 6v11c0 8.5-5.3 13.7-13 17C10.3 30.7 5 25.5 5 17V6L18 2Z" fill="currentColor"/>
            <path d="M16 8h4v7h7v4h-7v7h-4v-7H9v-4h7V8Z" fill="#0752ab"/>
          </svg>
        </span>
        <span><span class="brand-name">HMS</span><span class="brand-caption">Hospital Management System</span></span>
      </a>

      <div class="profile admin-profile" id="admin-profile">
        <div class="avatar" aria-hidden="true"><?= htmlspecialchars($adminInitials) ?></div>
        <div class="profile-copy admin-profile-info">
          <h2><?= htmlspecialchars($adminName) ?></h2>
          <p>Administrator</p>
          <span class="online">Online</span>
        </div>
      </div>

      <nav aria-label="Admin dashboard sections">
        <ul class="nav-list">
          <li><a class="nav-link active" href="admin dashboard.php" aria-current="page"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7h-6v7H4a1 1 0 0 1-1-1V10Z" fill="currentColor"/></svg><span class="nav-label">Dashboard</span></a></li>
          <li><a class="nav-link" href="user management.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><circle cx="17" cy="9" r="2.5" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-5a5 5 0 0 1 5 5h-3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Users Management</span></a></li>
          <li><a class="nav-link" href="department-management.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="14" y="3" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="3" y="14" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="14" y="14" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Departments</span></a></li>
          <li><a class="nav-link" href="staff-management.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="7" r="3" stroke="currentColor" stroke-width="2"/><path d="M5 21v-2a7 7 0 0 1 14 0v2H5Zm7-10v6m-3-3h6" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Staff Management</span></a></li>
          <li><a class="nav-link" href="patient-records.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 3h10l4 4v14H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z" stroke="currentColor" stroke-width="2"/><path d="M14 3v5h5M8 13h8m-8 4h8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Patient Records</span></a></li>
          <li><a class="nav-link" href="appointments.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Appointments</span></a></li>
          <li><a class="nav-link" href="billing-payments.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="6" width="18" height="14" rx="2" stroke="currentColor" stroke-width="2"/><path d="M3 10h18m-9 4h4m-12-8V4h15v2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Billing & Payments</span></a></li>
          <li><a class="nav-link" href="inventory.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 3 9 5v8l-9 5-9-5V8l9-5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="m3 8 9 5 9-5m-9 5v8" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg><span class="nav-label">Inventory (Pharmacy)</span></a></li>
          <li><a class="nav-link" href="laboratory.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 3h6m-5 0v7l-5 9a1.5 1.5 0 0 0 1.3 2h11.4a1.5 1.5 0 0 0 1.3-2l-5-9V3m-7 12h12" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="nav-label">Laboratory</span></a></li>
          <li><a class="nav-link" href="reports-analytics.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 20V11m8 9V4m8 16v-6" stroke="currentColor" stroke-width="3" stroke-linecap="round"/><path d="M2 21h20" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Reports & Analytics</span></a></li>
          <li><a class="nav-link" href="system-settings.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 3 2 1 2-.3 1 2 2 1-.3 2 1 2-1 2 .3 2-2 1-1 2-2-.3-2 1-2-1-2 .3-1-2-2-1 .3-2-1-2 1-2-.3-2 2-1 1-2 2 .3 2-1Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">System Settings</span></a></li>
          <li><a class="nav-link" href="messages.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 5h16v12H9l-5 4V5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 10h8m-8 4h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Messages</span><?php if ($adminUnreadMessages > 0): ?><span class="nav-count"><?= number_format($adminUnreadMessages) ?></span><?php endif; ?></a></li>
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
        <button class="topbar-button menu-toggle" id="menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false" aria-controls="sidebar">
          <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
        </button>
        <div class="welcome-copy">
          <h1>Administration Dashboard</h1>
          <p>Welcome back, <?= htmlspecialchars($adminName) ?></p>
        </div>
        <div class="topbar-actions">
          <label class="search-wrap">
            <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8" stroke="currentColor" stroke-width="2"/><path d="m16 16 5 5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
            <input id="dashboard-search" type="search" placeholder="Search..." aria-label="Search recent registrations">
          </label>
          <button class="topbar-button" id="notifications-toggle" type="button" aria-label="Notifications, <?= number_format($dashboardNotificationCount) ?> active alerts" aria-expanded="false" aria-controls="notification-panel">
            <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9Zm-8 12h4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
            <?php if ($dashboardNotificationCount > 0): ?><span class="notification-count" aria-hidden="true"><?= number_format($dashboardNotificationCount) ?></span><?php endif; ?>
          </button>
          <button class="topbar-button" type="button" aria-label="Today's date">
            <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M7 3v4m10-4v4M3 10h18m-12 4h2m4 0h2" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
          </button>
          <time class="date-time" datetime="<?= date('c') ?>"><?= date('d M Y | h:i A') ?></time>
        </div>
      </header>

      <?php if ($patientFormMessage !== ''): ?><div class="flash <?= $patientFormError ? 'error' : 'success' ?>" role="status"><?= htmlspecialchars($patientFormMessage, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
      <?php if ($quickActionMessage !== ''): ?><div class="flash <?= $quickActionError ? 'error' : 'success' ?>" role="status"><?= htmlspecialchars($quickActionMessage, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>

      <section class="summary-grid" aria-label="Hospital summary">
        <article class="summary-card">
          <span class="summary-icon tone-blue"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><circle cx="17" cy="9" r="2.5" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-5a5 5 0 0 1 5 5h-3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span>
          <div class="summary-info"><h2>Total Patients</h2><div class="summary-value"><?= number_format((int)$dashboardStats['total_patients']) ?></div><a class="summary-link" href="patient-records.php">View patients</a></div>
        </article>
        <article class="summary-card">
          <span class="summary-icon tone-blue"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-11h5m-2.5-2.5v5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span>
          <div class="summary-info"><h2>Total Staff</h2><div class="summary-value"><?= number_format((int)$dashboardStats['total_staff']) ?></div><a class="summary-link" href="staff-management.php">View staff</a></div>
        </article>
        <article class="summary-card">
          <span class="summary-icon tone-blue"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18m-12 4h2m4 0h2m-8 3h2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span>
          <div class="summary-info"><h2>Today's Appointments</h2><div class="summary-value"><?= number_format((int)$dashboardStats['today_appointments']) ?></div><a class="summary-link" href="appointments.php">View appointments</a></div>
        </article>
        <article class="summary-card">
          <span class="summary-icon tone-blue"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="6" width="18" height="14" rx="2" stroke="currentColor" stroke-width="2"/><path d="M3 10h18m-9 4h4m-12-8V4h15v2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span>
          <div class="summary-info"><h2>Total Revenue</h2><div class="summary-value">KSh <?= number_format((float)$dashboardStats['total_revenue']) ?></div><a class="summary-link" href="billing-payments.php">View payments</a></div>
        </article>
        <article class="summary-card">
          <span class="summary-icon tone-blue"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 3 9 5v8l-9 5-9-5V8l9-5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="m3 8 9 5 9-5m-9 5v8" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg></span>
          <div class="summary-info"><h2>Inventory Stock</h2><div class="summary-value"><?= number_format((int)$dashboardStats['inventory_units']) ?> Units</div><a class="summary-link" href="inventory.php">View inventory</a></div>
        </article>
      </section>

      <section class="analytics-grid" aria-label="Hospital analytics">
        <article class="panel chart-panel" id="department-chart">
          <div class="panel-header"><h2 class="panel-title">Appointments by Department</h2></div>
          <svg class="chart-svg" viewBox="0 0 360 178" role="img" aria-label="<?= htmlspecialchars($departmentChartDescription ? implode('; ', $departmentChartDescription) : 'No appointment data available', ENT_QUOTES, 'UTF-8') ?>">
            <g text-anchor="end">
              <?php for ($tickIndex = 0; $tickIndex <= 5; $tickIndex++): $departmentTickValue = $departmentAxisMaximum * $tickIndex / 5; $departmentTickY = 135 - $tickIndex * 23; ?>
                <path class="grid-line" d="M38 <?= $departmentTickY ?>H350"/>
                <text x="32" y="<?= $departmentTickY + 3 ?>"><?= rtrim(rtrim(number_format($departmentTickValue, 1, '.', ''), '0'), '.') ?></text>
              <?php endfor; ?>
            </g>
            <path class="axis-line" d="M38 15V135H350"/>
            <text class="axis-label" x="10" y="75" text-anchor="middle" transform="rotate(-90 10 75)">Appointments</text>
            <?php foreach ($departmentBars as $departmentBar): ?>
              <rect x="<?= number_format($departmentBar['x'], 1, '.', '') ?>" y="<?= number_format($departmentBar['y'], 1, '.', '') ?>" width="35" height="<?= number_format($departmentBar['height'], 1, '.', '') ?>" rx="3" fill="<?= $departmentBar['color'] ?>"><title><?= number_format($departmentBar['total']) ?> appointments</title></rect>
              <text class="bar-value" x="<?= number_format($departmentBar['center'], 1, '.', '') ?>" y="<?= number_format($departmentBar['y'] - 5, 1, '.', '') ?>" text-anchor="middle"><?= number_format($departmentBar['total']) ?></text>
              <text x="<?= number_format($departmentBar['center'], 1, '.', '') ?>" y="151" text-anchor="middle" textLength="<?= number_format($departmentBar['labelWidth'], 1, '.', '') ?>" lengthAdjust="spacingAndGlyphs"><?= htmlspecialchars($departmentBar['label'], ENT_QUOTES, 'UTF-8') ?></text>
            <?php endforeach; ?>
            <?php if (!$departmentBars): ?><text x="195" y="82" text-anchor="middle">No appointment data</text><?php endif; ?>
            <text class="axis-label" x="194" y="173" text-anchor="middle">Department</text>
          </svg>
        </article>

        <article class="panel chart-panel" id="revenue">
          <div class="panel-header"><h2 class="panel-title">Revenue Overview</h2><span class="period-tag">This Week</span></div>
          <svg class="chart-svg" viewBox="0 0 390 160" role="img" aria-label="Completed payment revenue for the current week">
            <defs><linearGradient id="revenue-fill" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#2874d6" stop-opacity=".24"/><stop offset="1" stop-color="#2874d6" stop-opacity=".02"/></linearGradient></defs>
            <?php foreach ($revenueTicks as $revenueTick): ?>
              <path class="grid-line" d="M49 <?= $revenueTick['y'] ?>H382"/>
              <text x="44" y="<?= $revenueTick['y'] + 3 ?>" text-anchor="end"><?= $revenueTick['label'] ?></text>
            <?php endforeach; ?>
            <path d="<?= $revenueAreaPath ?>" fill="url(#revenue-fill)"/>
            <path d="<?= $revenueLinePath ?>" fill="none" stroke="#2874d6" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
            <g fill="#2874d6">
              <?php foreach ($revenueChartPoints as $revenuePoint): ?>
                <circle cx="<?= $revenuePoint['x'] ?>" cy="<?= number_format($revenuePoint['y'], 2, '.', '') ?>" r="3.5"><title><?= $revenuePoint['day'] ?>: KSh <?= number_format($revenuePoint['amount'], 2) ?></title></circle>
              <?php endforeach; ?>
            </g>
            <g text-anchor="middle">
              <?php foreach ($revenueChartPoints as $revenuePoint): ?><text x="<?= $revenuePoint['x'] ?>" y="151"><?= $revenuePoint['day'] ?></text><?php endforeach; ?>
            </g>
          </svg>
        </article>

        <article class="panel chart-panel users-panel" id="system-users">
          <div class="panel-header"><h2 class="panel-title">System Users</h2></div>
          <div class="user-chart-layout">
            <div class="donut" style="background: <?= htmlspecialchars($roleDonutBackground, ENT_QUOTES, 'UTF-8') ?>" role="img" aria-label="<?= htmlspecialchars(number_format($systemUserTotal) . ' users: ' . implode(', ', $roleChartDescription), ENT_QUOTES, 'UTF-8') ?>">
              <div class="donut-inner"><strong><?= number_format($systemUserTotal) ?></strong><span>Total</span></div>
            </div>
            <ul class="legend">
              <?php foreach ($roleLegend as $roleItem): ?>
                <li><span class="legend-dot" style="background: <?= htmlspecialchars($roleItem['color'], ENT_QUOTES, 'UTF-8') ?>"></span><span><?= htmlspecialchars($roleItem['label'], ENT_QUOTES, 'UTF-8') ?></span><strong><?= number_format($roleItem['count']) ?></strong></li>
              <?php endforeach; ?>
            </ul>
          </div>
        </article>
      </section>

      <section class="management-grid" aria-label="Hospital management">
        <article class="panel" id="registrations">
          <div class="panel-header"><h2 class="panel-title">Recent Registrations</h2><span class="panel-links"><a class="panel-link" href="patient-records.php">Patients</a><a class="panel-link" href="staff-management.php">Staff</a></span></div>
          <div class="table-wrap">
            <table id="registration-table">
              <thead><tr><th>Name</th><th>Role</th><th>Department</th><th>Date</th></tr></thead>
              <tbody>
                <?php if (!$recentRegistrations): ?><tr data-search=""><td colspan="4" class="section-empty">No registrations yet.</td></tr>
                <?php else: foreach ($recentRegistrations as $registration):
                    $nameParts = preg_split('/\s+/', trim((string)$registration['person_name']));
                    $personInitials = strtoupper(substr($nameParts[0] ?? '', 0, 1) . substr($nameParts[1] ?? '', 0, 1));
                    $registrationSearch = strtolower($registration['person_name'] . ' ' . $registration['person_type'] . ' ' . $registration['department_name']);
                ?>
                  <tr data-search="<?= htmlspecialchars($registrationSearch, ENT_QUOTES, 'UTF-8') ?>">
                    <td><span class="person-cell"><span class="person-initials"><?= htmlspecialchars($personInitials, ENT_QUOTES, 'UTF-8') ?></span><?= htmlspecialchars($registration['person_name'], ENT_QUOTES, 'UTF-8') ?></span></td>
                    <td><?= htmlspecialchars($registration['person_type'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars($registration['department_name'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= date('d M Y', strtotime($registration['created_at'])) ?></td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </article>

        <article class="panel" id="low-stock">
          <div class="panel-header"><h2 class="panel-title">Low Stock Inventory</h2><a class="panel-link" href="inventory.php">View All</a></div>
          <div class="table-wrap">
            <table>
              <thead><tr><th>Item</th><th>Current Stock</th><th>Reorder Level</th></tr></thead>
              <tbody>
                <?php if (!$lowStockItems): ?><tr><td colspan="3" class="section-empty">No items are at or below their reorder level.</td></tr>
                <?php else: foreach ($lowStockItems as $stockItem): ?>
                  <tr>
                    <td><span class="medicine-name"><span class="pill-icon">◈</span><?= htmlspecialchars($stockItem['item_name'], ENT_QUOTES, 'UTF-8') ?></span></td>
                    <td class="stock-low"><?= number_format((int)$stockItem['quantity']) ?><?= $stockItem['unit'] ? ' ' . htmlspecialchars($stockItem['unit'], ENT_QUOTES, 'UTF-8') : '' ?></td>
                    <td class="stock-threshold"><?= number_format((int)$stockItem['reorder_level']) ?><?= $stockItem['unit'] ? ' ' . htmlspecialchars($stockItem['unit'], ENT_QUOTES, 'UTF-8') : '' ?></td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </article>

        <article class="panel activities-panel" id="activities">
          <div class="panel-header"><h2 class="panel-title">Recent Activities</h2><a class="panel-link" href="<?= $showAllActivities ? 'admin dashboard.php#activities' : '?activities=all#activities' ?>"><?= $showAllActivities ? 'Show Less' : 'View All' ?></a></div>
          <div class="activity-list">
            <?php if (!$recentActivities): ?><div class="section-empty">No recent activity to show.</div>
            <?php else: foreach ($recentActivities as $activity):
                $activityTones = ['patient' => 'tone-green', 'staff' => 'tone-blue', 'lab' => 'tone-purple', 'payment' => 'tone-orange', 'inventory' => 'tone-red'];
                $activityTone = $activityTones[$activity['event_type']] ?? 'tone-blue';
                $activityMarker = strtoupper(substr($activity['event_type'], 0, 1));
                $activityTimestamp = strtotime($activity['event_at']);
            ?>
              <div class="activity-item">
                <span class="activity-icon <?= $activityTone ?>" aria-hidden="true"><?= htmlspecialchars($activityMarker, ENT_QUOTES, 'UTF-8') ?></span>
                <div class="activity-copy"><strong><?= htmlspecialchars($activity['event_title'], ENT_QUOTES, 'UTF-8') ?></strong><span><?= htmlspecialchars($activity['event_detail'], ENT_QUOTES, 'UTF-8') ?></span></div>
                <time class="activity-time" datetime="<?= date('c', $activityTimestamp) ?>"><?= date('d M, h:i A', $activityTimestamp) ?></time>
              </div>
            <?php endforeach; endif; ?>
          </div>
        </article>
      </section>

      <section class="bottom-grid" aria-label="Department and system status">
        <article class="panel" id="department-performance">
          <div class="panel-header"><h2 class="panel-title">Department Performance</h2><a class="panel-link" href="department-management.php">View All</a></div>
          <div class="table-wrap">
            <table class="department-table">
              <thead><tr><th>Department</th><th>Appointments This Week</th><th>Revenue (KSh)</th><th>Status</th></tr></thead>
              <tbody>
                <?php if (!$departmentPerformanceRows): ?><tr><td colspan="4" class="section-empty">No department activity this week.</td></tr>
                <?php else: foreach ($departmentPerformanceRows as $departmentPerformance): ?>
                  <tr>
                    <td><?= htmlspecialchars($departmentPerformance['department_name'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= number_format((int)$departmentPerformance['appointments']) ?></td>
                    <td><?= number_format((float)$departmentPerformance['revenue']) ?></td>
                    <td><span class="status-tag <?= (int)$departmentPerformance['appointments'] === 0 ? 'average' : '' ?>"><?= (int)$departmentPerformance['appointments'] > 0 ? 'Active' : 'Revenue only' ?></span></td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </article>

        <article class="panel" id="system-notifications">
          <div class="panel-header"><h2 class="panel-title">System Notifications</h2><a class="panel-link" id="system-notifications-open" href="#notification-panel">View All</a></div>
          <div class="notification-list">
            <?php if (!$dashboardNotifications): ?><div class="section-empty">No active operational alerts.</div>
            <?php else: foreach ($dashboardNotifications as $notification): ?>
              <div class="system-note"><span class="note-icon <?= $notification['tone'] ?>" aria-hidden="true">!</span><div><strong><?= htmlspecialchars($notification['title'], ENT_QUOTES, 'UTF-8') ?></strong><span><?= htmlspecialchars($notification['detail'], ENT_QUOTES, 'UTF-8') ?></span></div></div>
            <?php endforeach; endif; ?>
          </div>
        </article>

        <article class="panel quick-panel" id="quick-actions">
          <div class="panel-header"><h2 class="panel-title">Quick Actions</h2></div>
          <div class="quick-actions">
            <button class="quick-action quick-blue" id="add-patient-button" type="button" data-action="Add New Patient"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-10h5m-2.5-2.5v5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>Add New Patient</button>
            <button class="quick-action quick-green" id="add-staff-button" type="button" data-action="Add New Staff" data-form="add_staff"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-10h5m-2.5-2.5v5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>Add New Staff</button>
            <button class="quick-action quick-purple" id="schedule-appointment-button" type="button" data-action="Add Appointment" data-form="schedule_appointment"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18m-12 4h2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>Add Appointment</button>
            <button class="quick-action quick-red" id="new-prescription-button" type="button" data-action="New Prescription" data-form="create_prescription"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m8 4 12 12a4 4 0 0 1-6 6L2 10a4 4 0 0 1 6-6Z" stroke="currentColor" stroke-width="2"/><path d="m7 9 6-6m0 11 4-4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>New Prescription</button>
            <button class="quick-action quick-orange" id="generate-report-button" type="button" data-action="New Report" data-form="generate_report"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 20V11m8 9V4m8 16v-6" stroke="currentColor" stroke-width="3" stroke-linecap="round"/><path d="M2 21h20" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>New Report</button>
            <button class="quick-action quick-teal" id="manage-inventory-button" type="button" data-action="Manage Inventory" data-form="manage_inventory"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 3 9 5v8l-9 5-9-5V8l9-5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="m3 8 9 5 9-5m-9 5v8" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg>Manage Inventory</button>
            <button class="quick-action quick-gray" id="system-settings-button" type="button" data-action="System Settings" data-form="system_settings"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 3 2 1 2-.3 1 2 2 1-.3 2 1 2-1 2 .3 2-2 1-1 2-2-.3-2 1-2-1-2 .3-1-2-2-1 .3-2-1-2 1-2-.3-2 2-1 1-2 2 .3 2-1Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/></svg>System Settings</button>
          </div>
          <p class="action-message" id="action-message" role="status" aria-live="polite"></p>
        </article>
      </section>

      <footer class="footer">© 2026 Hospital Management System. All rights reserved.</footer>
    </main>
  </div>

  <section class="notification-panel" id="notification-panel" aria-label="Notifications" hidden>
    <h2>Active notifications (<?= number_format($dashboardNotificationCount) ?>)</h2>
    <?php if (!$dashboardNotifications): ?><p>No active operational alerts.</p>
    <?php else: foreach ($dashboardNotifications as $notification): ?>
      <p><strong><?= htmlspecialchars($notification['title'], ENT_QUOTES, 'UTF-8') ?>.</strong> <?= htmlspecialchars($notification['detail'], ENT_QUOTES, 'UTF-8') ?></p>
    <?php endforeach; endif; ?>
  </section>

  <section class="modal-backdrop" id="patient-modal-backdrop" aria-label="Add patient form" <?= ($patientFormError || ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_patient' && !$patientFormError)) ? '' : 'hidden' ?>>
    <div class="patient-modal" role="dialog" aria-modal="true" aria-labelledby="patient-modal-title">
      <div class="patient-modal-header">
        <h2 id="patient-modal-title">Add New Patient</h2>
        <button class="modal-close" id="patient-modal-close" type="button" aria-label="Close form">×</button>
      </div>
      <form class="patient-form" method="post" action="admin dashboard.php">
        <input type="hidden" name="action" value="add_patient">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['patient_form_csrf']) ?>">
        <div class="form-field full">
          <label for="full-name">Full Name *</label>
          <input id="full-name" name="full_name" type="text" maxlength="150" required value="<?= htmlspecialchars($_POST['full_name'] ?? '') ?>">
        </div>
        <div class="form-field">
          <label for="date-of-birth">Date of Birth *</label><div class="date-input"><svg class="date-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg><input id="date-of-birth" name="date_of_birth" type="date" max="<?= date('Y-m-d') ?>" required value="<?= htmlspecialchars($_POST['date_of_birth'] ?? '') ?>"></div>
        </div>
        <div class="form-field">
          <label for="gender">Gender *</label>
          <select id="gender" name="gender" required>
            <option value="">Select gender</option>
            <?php foreach (['Female', 'Male', 'Other'] as $genderOption): ?>
              <option value="<?= $genderOption ?>" <?= (($_POST['gender'] ?? '') === $genderOption) ? 'selected' : '' ?>><?= $genderOption ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-field">
          <label for="email">Email</label>
          <input id="email" name="email" type="email" maxlength="254" value="<?= htmlspecialchars($_POST['email'] ?? '') ?>">
        </div>
        <div class="form-field">
          <label for="phone">Phone Number *</label>
          <input id="phone" name="phone" type="tel" maxlength="30" required value="<?= htmlspecialchars($_POST['phone'] ?? '') ?>">
        </div>
        <div class="form-field full">
          <label for="address">Address</label>
          <input id="address" name="address" type="text" maxlength="255" value="<?= htmlspecialchars($_POST['address'] ?? '') ?>">
        </div>
        <div class="form-field">
          <label for="medical-condition">Medical Condition</label>
          <input id="medical-condition" name="medical_condition" type="text" maxlength="150" value="<?= htmlspecialchars($_POST['medical_condition'] ?? '') ?>">
        </div>
        <div class="form-field">
          <label for="patient-status">Status</label>
          <select id="patient-status" name="status">
            <?php foreach (['New Patient', 'Follow Up', 'In Treatment'] as $statusOption): ?>
              <option value="<?= $statusOption ?>" <?= (($_POST['status'] ?? 'New Patient') === $statusOption) ? 'selected' : '' ?>><?= $statusOption ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <?php if ($patientFormMessage): ?>
          <p class="form-feedback<?= $patientFormError ? '' : ' success' ?>" role="status"><?= htmlspecialchars($patientFormMessage) ?></p>
        <?php endif; ?>
        <div class="form-actions">
          <button class="form-button secondary" id="patient-modal-cancel" type="button">Cancel</button>
          <button class="form-button primary" type="submit">Save Patient</button>
        </div>
      </form>
    </div>
  </section>

  <section class="modal-backdrop" id="quick-action-modal-backdrop" aria-label="Quick action form" <?= ($quickActionError || ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['add_staff', 'schedule_appointment', 'generate_report', 'create_prescription', 'manage_inventory', 'system_settings'], true) && !$quickActionError)) ? '' : 'hidden' ?>>
    <div class="patient-modal" role="dialog" aria-modal="true" aria-labelledby="quick-action-modal-title">
      <div class="patient-modal-header">
        <h2 id="quick-action-modal-title">Quick Action</h2>
        <button class="modal-close" id="quick-action-modal-close" type="button" aria-label="Close form">×</button>
      </div>
      <form class="patient-form" id="quick-action-form" method="post" action="admin dashboard.php">
        <input type="hidden" name="action" id="quick-action-form-action" value="<?= htmlspecialchars($quickActionType) ?>">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['patient_form_csrf']) ?>">
        <div id="quick-action-fields"></div>
        <?php if ($quickActionMessage): ?>
          <p class="form-feedback<?= $quickActionError ? '' : ' success' ?>" role="status"><?= htmlspecialchars($quickActionMessage) ?></p>
        <?php endif; ?>
        <div class="form-actions">
          <button class="form-button secondary" id="quick-action-modal-cancel" type="button">Cancel</button>
          <button class="form-button primary" type="submit">Save</button>
        </div>
      </form>
    </div>
  </section>

  <script>
    const sidebar = document.querySelector("#sidebar");
    const menuToggle = document.querySelector("#menu-toggle");
    const backdrop = document.querySelector("#sidebar-backdrop");
    const notificationsToggle = document.querySelector("#notifications-toggle");
    const notificationPanel = document.querySelector("#notification-panel");
    const systemNotificationsOpen = document.querySelector("#system-notifications-open");
    const actionMessage = document.querySelector("#action-message");
    const patientModalBackdrop = document.querySelector("#patient-modal-backdrop");
    const addPatientButton = document.querySelector("#add-patient-button");
    const patientModalClose = document.querySelector("#patient-modal-close");
    const patientModalCancel = document.querySelector("#patient-modal-cancel");
    const quickActionModalBackdrop = document.querySelector("#quick-action-modal-backdrop");
    const quickActionModalTitle = document.querySelector("#quick-action-modal-title");
    const quickActionModalClose = document.querySelector("#quick-action-modal-close");
    const quickActionModalCancel = document.querySelector("#quick-action-modal-cancel");
    const quickActionFields = document.querySelector("#quick-action-fields");
    const quickActionFormAction = document.querySelector("#quick-action-form-action");
    const initialQuickActionType = <?= json_encode($quickActionType, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    const initialQuickActionValues = <?= json_encode(array_diff_key($_POST, ['password' => true, 'csrf_token' => true]), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    const appointmentPatientInput = <?= json_encode($appointmentPatientInput) ?>;
    const appointmentDoctorInput = <?= json_encode($appointmentDoctorInput) ?>;
    const appointmentDepartmentInput = <?= json_encode($appointmentDepartmentInput) ?>;
    const appointmentPatientOptions = <?= json_encode($appointmentPatientOptions, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    const appointmentDoctorOptions = <?= json_encode($appointmentDoctorOptions, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    const appointmentDepartmentOptions = <?= json_encode($appointmentDepartmentOptions, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    const prescriptionPatientOptions = <?= json_encode(array_map(static function ($patient) {
      return ['value' => (string)$patient['id'], 'label' => $patient['full_name']];
    }, $quickPatientOptions), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    const prescriptionDoctorOptions = <?= json_encode(array_map(static function ($doctor) {
      return ['value' => (string)$doctor['id'], 'label' => $doctor['full_name']];
    }, $quickDoctorOptions), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    const appointmentHasDepartment = <?= json_encode(isset($quickAppointmentColumns['department_id']) || isset($quickAppointmentColumns['department'])) ?>;
    const appointmentHasReason = <?= json_encode(isset($quickAppointmentColumns['reason'])) ?>;
    const appointmentHasNotes = <?= json_encode(isset($quickAppointmentColumns['notes'])) ?>;

    function setQuickActionModalOpen(open) {
      quickActionModalBackdrop.hidden = !open;
      if (open) {
        const firstField = quickActionFields.querySelector("input, select");
        if (firstField) firstField.focus();
      }
    }

    function field(name, label, type = "text", required = false, extra = "", maxLength = null) {
      const requiredAttribute = required ? " required" : "";
      const maxLengthAttribute = maxLength === null ? "" : ` maxlength="${maxLength}"`;
      const input = `<input id="quick-${name}" name="${name}" type="${type}"${requiredAttribute}${maxLengthAttribute}>`;
      const dateWrap = type === "date" ? `<div class="date-input"><svg class="date-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>${input}</div>` : input;
      return `<div class="form-field${extra === "full" ? " full" : ""}"><label for="quick-${name}">${label}${required ? " *" : ""}</label>${dateWrap}</div>`;
    }

    function escapeOption(value) {
      return String(value).replace(/[&<>"']/g, (character) => ({
        "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;"
      })[character]);
    }

    function recordSelectField(name, label, options, required = false) {
      const requiredAttribute = required ? " required" : "";
      const placeholder = options.length ? "Select " + label.toLowerCase() : "No records available";
      const choices = options.map((option) => `<option value="${escapeOption(option.value)}">${escapeOption(option.label)}</option>`).join("");
      return `<div class="form-field"><label for="quick-${name}">${label}${required ? " *" : ""}</label><select id="quick-${name}" name="${name}"${requiredAttribute}><option value="">${placeholder}</option>${choices}</select></div>`;
    }

    function textAreaField(name, label, maxLength, extra = "") {
      return `<div class="form-field${extra === "full" ? " full" : ""}"><label for="quick-${name}">${label}</label><textarea id="quick-${name}" name="${name}" maxlength="${maxLength}" rows="3"></textarea></div>`;
    }

    function selectField(name, label, options, required = false) {
      const requiredAttribute = required ? " required" : "";
      return `<div class="form-field"><label for="quick-${name}">${label}${required ? " *" : ""}</label><select id="quick-${name}" name="${name}"${requiredAttribute}>${options.map((option) => `<option value="${option}">${option}</option>`).join("")}</select></div>`;
    }

    const quickActionTemplates = {
      add_staff: {
        title: "Add New Staff",
        fields: field("full_name", "Full Name", "text", true, "full") +
          field("email", "Email", "email", true) +
          selectField("role", "Role", ["staff", "doctor", "nurse", "admin"], true) +
          field("password", "Temporary Password", "password", true, "full")
      },
      schedule_appointment: {
        title: "Add Appointment",
        fields: recordSelectField(appointmentPatientInput, "Patient", appointmentPatientOptions, true) +
          recordSelectField(appointmentDoctorInput, "Doctor", appointmentDoctorOptions, true) +
          field("appointment_date", "Appointment Date", "date", true) +
          field("appointment_time", "Appointment Time", "time", true) +
          (appointmentHasDepartment ? recordSelectField(appointmentDepartmentInput, "Department", appointmentDepartmentOptions) : "") +
          (appointmentHasReason ? field("reason", "Reason", "text", false, "full", 255) : "") +
          (appointmentHasNotes ? textAreaField("notes", "Notes", 2000, "full") : "")
      },
      generate_report: {
        title: "New Report",
        fields: field("title", "Report Title", "text", true, "full") +
          selectField("report_type", "Report Type", ["Analytics", "Patient Summary", "Lab Summary", "Treatment Report"], true) +
          field("date_from", "Date From", "date") +
          field("date_to", "Date To", "date") +
          textAreaField("notes", "Notes", 2000, "full")
      },
      create_prescription: {
        title: "New Prescription",
        fields: recordSelectField("patient_id", "Patient", prescriptionPatientOptions, true) +
          recordSelectField("prescriber_id", "Prescribing Doctor", prescriptionDoctorOptions, true) +
          field("medication", "Medication", "text", true, "", 150) +
          field("dosage", "Dosage / Duration", "text", false, "", 120) +
          textAreaField("instructions", "Instructions", 10000, "full")
      },
      manage_inventory: {
        title: "Manage Inventory",
        fields: field("item_name", "Item Name", "text", true) +
          field("category", "Category") +
          field("quantity", "Quantity", "number", true) +
          field("unit", "Unit") +
          field("reorder_level", "Reorder Level", "number", true)
      },
      system_settings: {
        title: "System Settings",
        fields: field("hospital_name", "Hospital Name", "text", true, "full") +
          field("timezone", "Timezone", "text", true) +
          field("low_stock_threshold", "Low Stock Threshold", "number", true)
      }
    };

    function openQuickAction(type) {
      const template = quickActionTemplates[type];
      if (!template) return;
      quickActionModalTitle.textContent = template.title;
      quickActionFormAction.value = type;
      quickActionFields.innerHTML = template.fields;

      if (initialQuickActionType === type) {
        Object.keys(initialQuickActionValues).forEach((name) => {
          const input = quickActionFields.querySelector(`[name="${name}"]`);
          if (input) input.value = initialQuickActionValues[name];
        });
      }
      setQuickActionModalOpen(true);
    }

    quickActionModalClose.addEventListener("click", () => setQuickActionModalOpen(false));
    quickActionModalCancel.addEventListener("click", () => setQuickActionModalOpen(false));
    quickActionModalBackdrop.addEventListener("click", (event) => {
      if (event.target === quickActionModalBackdrop) setQuickActionModalOpen(false);
    });

    function setPatientModalOpen(open) {
      patientModalBackdrop.hidden = !open;
      if (open) document.querySelector("#full-name").focus();
    }

    addPatientButton.addEventListener("click", () => {
      window.location.href = "patient-records.php?add=1";
    });
    patientModalClose.addEventListener("click", () => setPatientModalOpen(false));
    patientModalCancel.addEventListener("click", () => setPatientModalOpen(false));
    patientModalBackdrop.addEventListener("click", (event) => {
      if (event.target === patientModalBackdrop) setPatientModalOpen(false);
    });

    function setSidebarOpen(open) {
      sidebar.classList.toggle("open", open);
      backdrop.hidden = !open;
      menuToggle.setAttribute("aria-expanded", String(open));
      menuToggle.setAttribute("aria-label", open ? "Close navigation" : "Open navigation");
    }

    function updateActiveNavigation() {
      const currentHash = window.location.hash || "#dashboard";
      sidebar.querySelectorAll("nav .nav-link").forEach((link) => {
        const isCurrent = link.hash === currentHash;
        link.classList.toggle("active", isCurrent);
        if (isCurrent) link.setAttribute("aria-current", "page");
        else link.removeAttribute("aria-current");
      });
    }

    updateActiveNavigation();
    window.addEventListener("hashchange", updateActiveNavigation);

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
        if (link.dataset.openForm) openQuickAction(link.dataset.openForm);
        setSidebarOpen(false);
      });
    });

    function setNotificationPanelOpen(open) {
      notificationPanel.hidden = !open;
      notificationsToggle.setAttribute("aria-expanded", String(open));
    }

    notificationsToggle.addEventListener("click", () => setNotificationPanelOpen(notificationPanel.hidden));
    systemNotificationsOpen.addEventListener("click", (event) => {
      event.preventDefault();
      setNotificationPanelOpen(true);
      window.scrollTo({ top: 0, behavior: "smooth" });
    });

    document.querySelector("#dashboard-search").addEventListener("input", (event) => {
      const query = event.target.value.trim().toLowerCase();
      document.querySelectorAll("#registration-table tbody tr").forEach((row) => {
        row.hidden = !row.dataset.search.includes(query);
      });
    });

    document.querySelectorAll("[data-action]").forEach((button) => {
      button.addEventListener("click", () => {
        if (button.id === "add-patient-button") return;
        if (button.dataset.form === "manage_inventory") {
          window.location.href = "inventory.php?add=1";
          return;
        }
        if (button.dataset.form === "system_settings") {
          window.location.href = "system-settings.php";
          return;
        }
        if (button.dataset.form) openQuickAction(button.dataset.form);
      });
    });

    if (initialQuickActionType) openQuickAction(initialQuickActionType);

    document.addEventListener("keydown", (event) => {
      if (event.key === "Escape") {
        setNotificationPanelOpen(false);
        setPatientModalOpen(false);
        setQuickActionModalOpen(false);
        setSidebarOpen(false);
      }
    });
  </script>
</body>
</html>