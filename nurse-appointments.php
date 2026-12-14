<?php
require_once __DIR__ . '/nurse-page-common.php';

$appointmentColumns = [];
$appointmentColumnTypes = [];
foreach ($pdo->query('SHOW COLUMNS FROM appointments')->fetchAll() as $column) {
    $appointmentColumns[$column['Field']] = true;
    $appointmentColumnTypes[$column['Field']] = $column['Type'];
}

$statusOptions = [];
if (preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $appointmentColumnTypes['status'] ?? '', $statusMatches)) {
    $statusOptions = $statusMatches[1];
}
$statusValue = static function (string $desired) use ($statusOptions): string {
    foreach ($statusOptions as $option) {
        if (strtolower($option) === strtolower($desired)) {
            return $option;
        }
    }
    return $desired;
};
$scheduledStatus = $statusValue('scheduled');
$completedStatus = $statusValue('completed');
$cancelledStatus = $statusValue('cancelled');

$ownershipSql = "(a.nurse_id = ? OR EXISTS (
    SELECT 1 FROM admissions own_adm
    WHERE own_adm.patient_id = a.patient_id
      AND own_adm.attending_staff_id = ?
      AND own_adm.status = 'admitted'
))";
$ownershipParams = [$nurseStaffId, $nurseStaffId];
$search = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
$filter = is_string($_GET['filter'] ?? null) ? $_GET['filter'] : 'All';
$validFilters = ['All', 'Today', 'Upcoming', 'Completed', 'Cancelled'];
if (!in_array($filter, $validFilters, true)) {
    $filter = 'All';
}
$error = '';
$formAction = '';
$formValues = ['patient_id' => '', 'doctor_id' => '', 'scheduled_at' => '', 'reason' => ''];

$patientOptionsStmt = $pdo->prepare(
    "SELECT DISTINCT p.id, p.full_name
     FROM patients p
     JOIN admissions adm ON adm.patient_id = p.id
     WHERE adm.attending_staff_id = ? AND adm.status = 'admitted'
     ORDER BY p.full_name"
);
$patientOptionsStmt->execute([$nurseStaffId]);
$patientOptions = $patientOptionsStmt->fetchAll();
$doctorOptions = $pdo->query(
    "SELECT s.id, s.department_id, u.full_name,
            d.name AS department_name
     FROM staff s
     JOIN users u ON u.id = s.user_id AND u.role = 'doctor'
     LEFT JOIN departments d ON d.id = s.department_id
     WHERE s.staff_type = 'doctor' AND s.status = 'Active'
     ORDER BY u.full_name"
)->fetchAll();
$patientById = [];
foreach ($patientOptions as $patient) {
    $patientById[(int)$patient['id']] = $patient;
}
$doctorById = [];
foreach ($doctorOptions as $doctor) {
    $doctorById[(int)$doctor['id']] = $doctor;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $formAction = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (!nurse_valid_csrf()) {
        http_response_code(400);
        $error = 'Your form session expired. Reload the page and try again.';
    } elseif ($formAction === 'create') {
        $patientId = filter_var($_POST['patient_id'] ?? null, FILTER_VALIDATE_INT);
        $doctorId = filter_var($_POST['doctor_id'] ?? null, FILTER_VALIDATE_INT);
        $scheduledInput = is_string($_POST['scheduled_at'] ?? null) ? trim($_POST['scheduled_at']) : '';
        $reason = is_string($_POST['reason'] ?? null) ? trim($_POST['reason']) : '';
        $formValues = [
            'patient_id' => $patientId ? (string)$patientId : '',
            'doctor_id' => $doctorId ? (string)$doctorId : '',
            'scheduled_at' => $scheduledInput,
            'reason' => $reason
        ];
        $scheduledAt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $scheduledInput);
        $dateErrors = DateTimeImmutable::getLastErrors();
        $validDate = $scheduledAt
            && (!$dateErrors || (!$dateErrors['warning_count'] && !$dateErrors['error_count']))
            && $scheduledAt->format('Y-m-d\TH:i') === $scheduledInput
            && $scheduledAt > new DateTimeImmutable();
        if (!$patientId || !$doctorId || !$validDate || strlen($reason) > 255
            || !isset($patientById[$patientId]) || !isset($doctorById[$doctorId])) {
            $error = 'Choose an assigned patient, active doctor, future date and time, and a reason under 255 characters.';
        } else {
            $patient = $patientById[$patientId];
            $doctor = $doctorById[$doctorId];
            $values = [
                'patient_id' => $patientId,
                'doctor_id' => $doctorId,
                'nurse_id' => $nurseStaffId,
                'department_id' => $doctor['department_id'],
                'scheduled_at' => $scheduledAt->format('Y-m-d H:i:s'),
                'duration_minutes' => 30,
                'reason' => $reason !== '' ? $reason : null,
                'patient_name' => $patient['full_name'],
                'doctor_name' => $doctor['full_name'],
                'appointment_date' => $scheduledAt->format('Y-m-d'),
                'appointment_time' => $scheduledAt->format('H:i:s'),
                'department' => $doctor['department_name'],
                'status' => $scheduledStatus,
                'created_by' => $nurseUserId
            ];
            $insertValues = [];
            foreach ($values as $column => $value) {
                if (isset($appointmentColumns[$column])) {
                    $insertValues[$column] = $value;
                }
            }
            $columns = array_keys($insertValues);
            $quoted = array_map(static function ($column) {
                return '`' . str_replace('`', '``', $column) . '`';
            }, $columns);
            $stmt = $pdo->prepare(
                'INSERT INTO appointments (' . implode(', ', $quoted) . ') VALUES (' .
                implode(', ', array_fill(0, count($columns), '?')) . ')'
            );
            $stmt->execute(array_values($insertValues));
            nurse_set_flash('Appointment created successfully.');
            header('Location: nurse-appointments.php');
            exit;
        }
    } elseif (in_array($formAction, ['reschedule', 'complete', 'cancel'], true)) {
        $appointmentId = filter_var($_POST['appointment_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$appointmentId) {
            $error = 'Select a valid appointment.';
        } else {
            $check = $pdo->prepare("SELECT a.id FROM appointments a WHERE a.id = ? AND $ownershipSql");
            $check->execute(array_merge([$appointmentId], $ownershipParams));
            if (!$check->fetchColumn()) {
                http_response_code(404);
                $error = 'The appointment was not found in your assigned patients.';
            } elseif ($formAction === 'reschedule') {
                $scheduledInput = is_string($_POST['scheduled_at'] ?? null) ? trim($_POST['scheduled_at']) : '';
                $scheduledAt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $scheduledInput);
                $dateErrors = DateTimeImmutable::getLastErrors();
                $validDate = $scheduledAt
                    && (!$dateErrors || (!$dateErrors['warning_count'] && !$dateErrors['error_count']))
                    && $scheduledAt->format('Y-m-d\TH:i') === $scheduledInput
                    && $scheduledAt > new DateTimeImmutable();
                if (!$validDate) {
                    $error = 'Enter a valid future date and time.';
                } else {
                    $updates = [
                        'scheduled_at' => $scheduledAt->format('Y-m-d H:i:s'),
                        'status' => $scheduledStatus
                    ];
                    if (isset($appointmentColumns['appointment_date'])) {
                        $updates['appointment_date'] = $scheduledAt->format('Y-m-d');
                    }
                    if (isset($appointmentColumns['appointment_time'])) {
                        $updates['appointment_time'] = $scheduledAt->format('H:i:s');
                    }
                    $setSql = implode(', ', array_map(static function ($column) {
                        return '`' . $column . '` = ?';
                    }, array_keys($updates)));
                    $update = $pdo->prepare(
                        "UPDATE appointments SET $setSql WHERE id = ? AND $ownershipSql"
                    );
                    $update->execute(array_merge(array_values($updates), [$appointmentId], $ownershipParams));
                    nurse_set_flash('Appointment rescheduled.');
                    header('Location: nurse-appointments.php');
                    exit;
                }
            } else {
                $nextStatus = $formAction === 'complete' ? $completedStatus : $cancelledStatus;
                $update = $pdo->prepare("UPDATE appointments SET status = ? WHERE id = ? AND $ownershipSql");
                $update->execute(array_merge([$nextStatus, $appointmentId], $ownershipParams));
                nurse_set_flash($formAction === 'complete' ? 'Appointment marked complete.' : 'Appointment cancelled.');
                header('Location: nurse-appointments.php');
                exit;
            }
        }
    }
}

$statsStmt = $pdo->prepare(
    "SELECT COUNT(*) AS all_count,
            SUM(DATE(a.scheduled_at) = CURDATE() AND LOWER(a.status) NOT IN ('cancelled', 'completed')) AS today_count,
            SUM(a.scheduled_at >= NOW() AND LOWER(a.status) IN ('scheduled', 'confirmed', 'checked_in')) AS upcoming_count,
            SUM(LOWER(a.status) = 'completed') AS completed_count,
            SUM(LOWER(a.status) IN ('cancelled', 'canceled')) AS cancelled_count
     FROM appointments a WHERE $ownershipSql"
);
$statsStmt->execute($ownershipParams);
$stats = $statsStmt->fetch() ?: [];
$filterSql = '';
$params = $ownershipParams;
if ($filter === 'Today') {
    $filterSql = " AND DATE(a.scheduled_at) = CURDATE()";
} elseif ($filter === 'Upcoming') {
    $filterSql = " AND a.scheduled_at >= NOW() AND LOWER(a.status) IN ('scheduled','confirmed','checked_in')";
} elseif ($filter === 'Completed') {
    $filterSql = " AND LOWER(a.status) = 'completed'";
} elseif ($filter === 'Cancelled') {
    $filterSql = " AND LOWER(a.status) IN ('cancelled','canceled')";
}
if ($search !== '') {
    $filterSql .= ' AND (p.full_name LIKE ? OR COALESCE(a.reason, a.notes, \'\') LIKE ? OR CAST(a.id AS CHAR) LIKE ?)';
    array_push($params, '%' . $search . '%', '%' . $search . '%', '%' . $search . '%');
}
$appointmentsStmt = $pdo->prepare(
    "SELECT a.id, a.scheduled_at, a.status, a.reason, a.notes, p.full_name AS patient_name,
            du.full_name AS doctor_name, adm.room_id, r.room_number
     FROM appointments a
     JOIN patients p ON p.id = a.patient_id
     LEFT JOIN staff ds ON ds.id = a.doctor_id
     LEFT JOIN users du ON du.id = ds.user_id
     LEFT JOIN admissions adm ON adm.id = (
        SELECT own_adm.id FROM admissions own_adm
        WHERE own_adm.patient_id = a.patient_id
          AND own_adm.attending_staff_id = ?
          AND own_adm.status = 'admitted'
        ORDER BY own_adm.id DESC LIMIT 1
     )
     LEFT JOIN rooms r ON r.id = adm.room_id
     WHERE $ownershipSql $filterSql
     ORDER BY a.scheduled_at ASC, a.id DESC
     LIMIT 150"
);
$appointmentsStmt->execute(array_merge([$nurseStaffId], $ownershipParams, array_slice($params, count($ownershipParams))));
$appointments = $appointmentsStmt->fetchAll();

nurse_page_header('Appointments', 'appointments');
?>
<section class="stats-grid" aria-label="Appointment summary">
  <article class="stat-card"><span class="stat-icon">▦</span><div class="stat-copy"><span>Today's Appointments</span><strong><?= number_format((int)($stats['today_count'] ?? 0)) ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon amber">◷</span><div class="stat-copy"><span>Upcoming</span><strong><?= number_format((int)($stats['upcoming_count'] ?? 0)) ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon green">✓</span><div class="stat-copy"><span>Completed</span><strong><?= number_format((int)($stats['completed_count'] ?? 0)) ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon red">×</span><div class="stat-copy"><span>Cancelled</span><strong><?= number_format((int)($stats['cancelled_count'] ?? 0)) ?></strong></div></article>
</section>
<?php if ($error !== ''): ?><div class="flash error" role="alert"><?= nurse_h($error) ?></div><?php endif; ?>
<section class="panel">
  <div class="panel-header"><div><h2>Appointment Schedule</h2><span class="muted">Appointments for patients assigned to your care</span></div><button class="button button-primary" type="button" id="open-create">＋ Add Appointment</button></div>
  <div class="panel-body">
    <form class="toolbar" method="get">
      <label class="search-field"><span aria-hidden="true">⌕</span><input type="search" name="q" value="<?= nurse_h($search) ?>" placeholder="Search patient, reason, or appointment ID"></label>
      <input type="hidden" name="filter" value="<?= nurse_h($filter) ?>">
      <button class="button" type="submit">Search</button>
    </form>
    <nav class="filter-tabs" aria-label="Appointment filters">
      <?php foreach ($validFilters as $tab): ?>
        <a class="filter-tab<?= $filter === $tab ? ' active' : '' ?>" href="?<?= http_build_query(['filter' => $tab, 'q' => $search]) ?>"><?= nurse_h($tab) ?><?php if ($tab === 'All'): ?><span class="count"><?= number_format((int)($stats['all_count'] ?? 0)) ?></span><?php endif; ?></a>
      <?php endforeach; ?>
    </nav>
  </div>
  <div class="table-wrap"><table>
    <thead><tr><th>Date &amp; Time</th><th>Patient</th><th>Doctor</th><th>Room</th><th>Reason</th><th>Status</th><th>Actions</th></tr></thead>
    <tbody>
      <?php if (!$appointments): ?><tr><td class="empty-state" colspan="7">No appointments match this view.</td></tr>
      <?php else: foreach ($appointments as $appointment):
          $statusClass = strtolower(str_replace(' ', '-', (string)$appointment['status']));
          $localDate = $appointment['scheduled_at'] ? date('Y-m-d\TH:i', strtotime($appointment['scheduled_at'])) : '';
      ?>
        <tr>
          <td><?= $appointment['scheduled_at'] ? nurse_h(date('d M Y, h:i A', strtotime($appointment['scheduled_at']))) : '—' ?></td>
          <td><span class="patient-cell"><span class="avatar-small"><?= nurse_h(strtoupper(substr((string)$appointment['patient_name'], 0, 1))) ?></span><?= nurse_h($appointment['patient_name']) ?></span></td>
          <td><?= nurse_h($appointment['doctor_name'] ?? 'Unassigned') ?></td>
          <td><?= nurse_h($appointment['room_number'] ?? '—') ?></td>
          <td><?= nurse_h($appointment['reason'] ?? $appointment['notes'] ?? 'General consultation') ?></td>
          <td><span class="pill <?= nurse_h($statusClass) ?>"><?= nurse_h(ucwords(str_replace('_', ' ', (string)$appointment['status']))) ?></span></td>
          <td><div class="row-actions">
            <?php if (!in_array(strtolower((string)$appointment['status']), ['completed', 'cancelled', 'canceled', 'no_show'], true)): ?>
              <button class="button button-small" type="button" data-reschedule="<?= (int)$appointment['id'] ?>" data-datetime="<?= nurse_h($localDate) ?>">Reschedule</button>
              <form class="task-form" method="post"><input type="hidden" name="csrf_token" value="<?= nurse_h($csrfToken) ?>"><input type="hidden" name="appointment_id" value="<?= (int)$appointment['id'] ?>"><button class="button button-small" name="action" value="complete">Complete</button></form>
              <form class="task-form" method="post"><input type="hidden" name="csrf_token" value="<?= nurse_h($csrfToken) ?>"><input type="hidden" name="appointment_id" value="<?= (int)$appointment['id'] ?>"><button class="button button-small button-danger" name="action" value="cancel">Cancel</button></form>
            <?php endif; ?>
          </div></td>
        </tr>
      <?php endforeach; endif; ?>
    </tbody>
  </table></div>
</section>
<div class="modal-backdrop<?= $formAction === 'create' && $error !== '' ? ' open' : '' ?>" id="create-modal"><form class="modal" method="post">
  <h2>Schedule Appointment</h2><input type="hidden" name="csrf_token" value="<?= nurse_h($csrfToken) ?>"><input type="hidden" name="action" value="create">
  <div class="form-grid">
    <label class="form-field">Assigned Patient<select name="patient_id" required><option value="">Select patient</option><?php foreach ($patientOptions as $patient): ?><option value="<?= (int)$patient['id'] ?>" <?= $formValues['patient_id'] === (string)$patient['id'] ? 'selected' : '' ?>><?= nurse_h($patient['full_name']) ?></option><?php endforeach; ?></select></label>
    <label class="form-field">Doctor<select name="doctor_id" required><option value="">Select doctor</option><?php foreach ($doctorOptions as $doctor): ?><option value="<?= (int)$doctor['id'] ?>" <?= $formValues['doctor_id'] === (string)$doctor['id'] ? 'selected' : '' ?>><?= nurse_h($doctor['full_name']) ?><?= $doctor['department_name'] ? ' — ' . nurse_h($doctor['department_name']) : '' ?></option><?php endforeach; ?></select></label>
    <label class="form-field">Date and time<input type="datetime-local" name="scheduled_at" min="<?= nurse_h(date('Y-m-d\TH:i')) ?>" value="<?= nurse_h($formValues['scheduled_at']) ?>" required></label>
    <label class="form-field">Reason<input type="text" name="reason" maxlength="255" value="<?= nurse_h($formValues['reason']) ?>" placeholder="Routine check-up"></label>
  </div>
  <?php if (!$patientOptions): ?><p class="muted">There are no currently assigned patients to schedule.</p><?php endif; ?>
  <?php if (!$doctorOptions): ?><p class="muted">No active doctors are available.</p><?php endif; ?>
  <div class="modal-actions"><button class="button" type="button" data-close>Cancel</button><button class="button button-primary" type="submit">Save Appointment</button></div>
</form></div>
<div class="modal-backdrop" id="reschedule-modal"><form class="modal" method="post"><h2>Reschedule Appointment</h2><input type="hidden" name="csrf_token" value="<?= nurse_h($csrfToken) ?>"><input type="hidden" name="action" value="reschedule"><input type="hidden" name="appointment_id" id="reschedule-id"><label class="form-field">New date and time<input type="datetime-local" name="scheduled_at" id="reschedule-datetime" min="<?= nurse_h(date('Y-m-d\TH:i')) ?>" required></label><div class="modal-actions"><button class="button" type="button" data-close>Cancel</button><button class="button button-primary" type="submit">Save Changes</button></div></form></div>
<script>
const createModal=document.getElementById('create-modal');
document.getElementById('open-create').addEventListener('click',()=>createModal.classList.add('open'));
document.querySelectorAll('[data-close]').forEach(button=>button.addEventListener('click',()=>button.closest('.modal-backdrop').classList.remove('open')));
document.querySelectorAll('[data-reschedule]').forEach(button=>button.addEventListener('click',()=>{
  document.getElementById('reschedule-id').value=button.dataset.reschedule;
  document.getElementById('reschedule-datetime').value=button.dataset.datetime;
  document.getElementById('reschedule-modal').classList.add('open');
}));
</script>
<?php nurse_page_footer(); ?>
