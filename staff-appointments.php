<?php
require_once __DIR__ . '/staff-page-common.php';

$scopeSql = staff_appointment_scope_sql();
$scopeParams = staff_appointment_scope_params();
$filters = ['All', 'Today', 'Upcoming', 'Completed', 'Cancelled'];
$filter = is_string($_GET['filter'] ?? null) ? $_GET['filter'] : 'All';
if (!in_array($filter, $filters, true)) {
    $filter = 'All';
}
$search = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
$error = '';
$formAction = '';
$formValues = ['patient_id' => '', 'doctor_id' => '', 'scheduled_at' => '', 'reason' => ''];

$patientStmt = $pdo->prepare(
    'SELECT p.id, p.full_name FROM patients p WHERE ' . staff_patient_scope_sql() . ' ORDER BY p.full_name'
);
$patientStmt->execute(staff_patient_scope_params());
$patientOptions = $patientStmt->fetchAll();
$patientById = [];
foreach ($patientOptions as $patient) {
    $patientById[(int)$patient['id']] = $patient;
}
$doctorStmt = $pdo->prepare(
    "SELECT s.id, u.full_name AS doctor_name, d.name AS department_name
     FROM staff s JOIN users u ON u.id = s.user_id AND u.role = 'doctor'
     LEFT JOIN departments d ON d.id = s.department_id
     WHERE s.staff_type = 'doctor' AND s.status = 'Active' AND s.department_id = ?
     ORDER BY u.full_name"
);
$doctorStmt->execute([$staffDepartmentId]);
$doctorOptions = $doctorStmt->fetchAll();
$doctorById = [];
foreach ($doctorOptions as $doctor) {
    $doctorById[(int)$doctor['id']] = $doctor;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $formAction = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (!staff_valid_csrf()) {
        http_response_code(400);
        $error = 'Your form session expired. Reload the page and try again.';
    } elseif ($formAction === 'create') {
        $patientId = filter_var($_POST['patient_id'] ?? null, FILTER_VALIDATE_INT);
        $doctorId = filter_var($_POST['doctor_id'] ?? null, FILTER_VALIDATE_INT);
        $scheduledInput = is_string($_POST['scheduled_at'] ?? null) ? trim($_POST['scheduled_at']) : '';
        $reason = is_string($_POST['reason'] ?? null) ? trim($_POST['reason']) : '';
        $formValues = ['patient_id' => $patientId ? (string)$patientId : '', 'doctor_id' => $doctorId ? (string)$doctorId : '', 'scheduled_at' => $scheduledInput, 'reason' => $reason];
        $scheduledAt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $scheduledInput);
        $dateErrors = DateTimeImmutable::getLastErrors();
        $validDate = $scheduledAt
            && (!$dateErrors || (!$dateErrors['warning_count'] && !$dateErrors['error_count']))
            && $scheduledAt->format('Y-m-d\TH:i') === $scheduledInput
            && $scheduledAt > new DateTimeImmutable();
        if (!$patientId || !$doctorId || !$validDate || strlen($reason) > 255
            || !isset($patientById[$patientId]) || !isset($doctorById[$doctorId])) {
            $error = 'Choose a department patient, active doctor, future date, and a reason under 255 characters.';
        } else {
            $patient = $patientById[$patientId];
            $doctor = $doctorById[$doctorId];
            $insert = $pdo->prepare(
                'INSERT INTO appointments
                    (patient_id, doctor_id, department_id, scheduled_at, duration_minutes, reason,
                     patient_name, doctor_name, appointment_date, appointment_time, department, status, created_by)
                 VALUES (?, ?, ?, ?, 30, ?, ?, ?, ?, ?, ?, \'scheduled\', ?)'
            );
            $insert->execute([
                $patientId, $doctorId, $staffDepartmentId, $scheduledAt->format('Y-m-d H:i:s'),
                $reason !== '' ? $reason : null, $patient['full_name'], $doctor['doctor_name'],
                $scheduledAt->format('Y-m-d'), $scheduledAt->format('H:i:s'),
                $doctor['department_name'], $staffUserId
            ]);
            staff_set_flash('Appointment booked successfully.');
            header('Location: staff-appointments.php');
            exit;
        }
    } elseif ($formAction === 'update_status') {
        $appointmentId = filter_var($_POST['appointment_id'] ?? null, FILTER_VALIDATE_INT);
        $nextStatus = is_string($_POST['status'] ?? null) ? $_POST['status'] : '';
        if (!$appointmentId || !in_array($nextStatus, ['checked_in', 'completed', 'cancelled'], true)) {
            $error = 'Choose a valid appointment and status.';
        } else {
            $check = $pdo->prepare("SELECT a.id FROM appointments a WHERE a.id = ? AND $scopeSql");
            $check->execute(array_merge([$appointmentId], $scopeParams));
            if (!$check->fetchColumn()) {
                http_response_code(404);
                $error = 'The appointment was not found in your department.';
            } else {
                $update = $pdo->prepare("UPDATE appointments a SET a.status = ? WHERE a.id = ? AND $scopeSql");
                $update->execute(array_merge([$nextStatus, $appointmentId], $scopeParams));
                staff_set_flash('Appointment status updated.');
                header('Location: staff-appointments.php');
                exit;
            }
        }
    }
}

$statsStmt = $pdo->prepare(
    "SELECT COUNT(*) AS all_count,
            SUM(DATE(a.scheduled_at) = CURDATE() AND LOWER(a.status) NOT IN ('cancelled', 'completed', 'no_show')) AS today_count,
            SUM(a.scheduled_at >= NOW() AND LOWER(a.status) IN ('scheduled', 'confirmed', 'checked_in')) AS upcoming_count,
            SUM(LOWER(a.status) = 'completed') AS completed_count,
            SUM(LOWER(a.status) IN ('cancelled', 'no_show')) AS cancelled_count
     FROM appointments a WHERE $scopeSql"
);
$statsStmt->execute($scopeParams);
$stats = $statsStmt->fetch() ?: [];
$filterSql = '';
$params = $scopeParams;
if ($filter === 'Today') {
    $filterSql = ' AND DATE(a.scheduled_at) = CURDATE()';
} elseif ($filter === 'Upcoming') {
    $filterSql = " AND a.scheduled_at >= NOW() AND LOWER(a.status) IN ('scheduled', 'confirmed', 'checked_in')";
} elseif ($filter === 'Completed') {
    $filterSql = " AND LOWER(a.status) = 'completed'";
} elseif ($filter === 'Cancelled') {
    $filterSql = " AND LOWER(a.status) IN ('cancelled', 'no_show')";
}
if ($search !== '') {
    $filterSql .= ' AND (p.full_name LIKE ? OR COALESCE(a.reason, a.notes, \'\') LIKE ? OR CAST(a.id AS CHAR) LIKE ?)';
    array_push($params, '%' . $search . '%', '%' . $search . '%', '%' . $search . '%');
}
$appointmentsStmt = $pdo->prepare(
    "SELECT a.id, a.scheduled_at, a.status, a.reason, p.full_name AS patient_name,
            u.full_name AS doctor_name, d.name AS department_name
     FROM appointments a
     JOIN patients p ON p.id = a.patient_id
     LEFT JOIN staff doctor ON doctor.id = a.doctor_id
     LEFT JOIN users u ON u.id = doctor.user_id
     LEFT JOIN departments d ON d.id = a.department_id
     WHERE $scopeSql $filterSql
     ORDER BY a.scheduled_at DESC, a.id DESC LIMIT 250"
);
$appointmentsStmt->execute($params);
$appointments = $appointmentsStmt->fetchAll();

staff_page_header('Appointments', 'appointments');
?>
<section class="stats-grid" aria-label="Appointment summary">
  <article class="stat-card"><span class="stat-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg></span><div class="stat-copy"><span>Today</span><strong><?= number_format((int)($stats['today_count'] ?? 0)) ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon amber" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M7 3v4m10-4v4M3 10h18m-12 4h2m4 0h2" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg></span><div class="stat-copy"><span>Upcoming</span><strong><?= number_format((int)($stats['upcoming_count'] ?? 0)) ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon green" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/><polyline points="22 4 12 14.01 9 11.01" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="stat-copy"><span>Completed</span><strong><?= number_format((int)($stats['completed_count'] ?? 0)) ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon red" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="1.8"/><line x1="15" y1="9" x2="9" y2="15" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/><line x1="9" y1="9" x2="15" y2="15" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="stat-copy"><span>Cancelled / No-show</span><strong><?= number_format((int)($stats['cancelled_count'] ?? 0)) ?></strong></div></article>
</section>
<?php if ($error !== ''): ?><div class="flash error" role="alert"><?= staff_h($error) ?></div><?php endif; ?>
<section class="panel">
  <div class="panel-header"><div><h2>Appointments</h2><span class="muted">Manage visits scheduled for your department</span></div><button class="button button-primary" id="open-appointment" type="button">＋ Book Appointment</button></div>
  <form class="toolbar" method="get"><label class="search-field"><input type="search" name="q" value="<?= staff_h($search) ?>" placeholder="Search patient, doctor, reason, or ID"></label><input type="hidden" name="filter" value="<?= staff_h($filter) ?>"><button class="button" type="submit">Search</button></form>
  <nav class="filter-tabs" aria-label="Filter appointments"><?php foreach ($filters as $tab): ?><a class="filter-tab<?= $filter === $tab ? ' active' : '' ?>" href="?<?= http_build_query(['filter' => $tab, 'q' => $search]) ?>"><?= staff_h($tab) ?></a><?php endforeach; ?></nav>
  <div class="table-wrap"><table><thead><tr><th>Patient</th><th>Date & time</th><th>Reason</th><th>Doctor</th><th>Status</th><th>Actions</th></tr></thead><tbody>
    <?php if (!$appointments): ?><tr><td class="empty-state" colspan="6">No appointments match this view.</td></tr>
    <?php else: foreach ($appointments as $appointment): $status = strtolower($appointment['status']); ?>
      <tr><td><strong><?= staff_h($appointment['patient_name']) ?></strong></td><td><?= staff_h(date('D, d M Y · h:i A', strtotime($appointment['scheduled_at']))) ?></td><td><?= staff_h($appointment['reason'] ?: 'General consultation') ?></td><td><?= staff_h($appointment['doctor_name'] ?: 'Unassigned') ?></td><td><span class="pill <?= staff_h($status) ?>"><?= staff_h(ucwords(str_replace('_', ' ', $status))) ?></span></td><td>
        <?php if (!in_array($status, ['completed', 'cancelled', 'no_show'], true)): ?>
          <form method="post" class="row-actions"><input type="hidden" name="csrf_token" value="<?= staff_h($staffCsrfToken) ?>"><input type="hidden" name="action" value="update_status"><input type="hidden" name="appointment_id" value="<?= (int)$appointment['id'] ?>">
            <?php if ($status === 'scheduled' || $status === 'confirmed'): ?><button class="button button-small" name="status" value="checked_in">Check in</button><?php endif; ?>
            <button class="button button-small" name="status" value="completed">Complete</button><button class="button button-small button-danger" name="status" value="cancelled">Cancel</button>
          </form>
        <?php else: ?>—<?php endif; ?>
      </td></tr>
    <?php endforeach; endif; ?>
  </tbody></table></div>
</section>
<div class="modal-backdrop<?= $formAction === 'create' && $error !== '' ? ' open' : '' ?>" id="appointment-modal"><form class="modal" method="post">
  <h2>Book Appointment</h2><input type="hidden" name="csrf_token" value="<?= staff_h($staffCsrfToken) ?>"><input type="hidden" name="action" value="create">
  <?php if ($staffDepartmentId === null): ?><div class="flash error" style="margin:16px">A department must be assigned to your staff profile before booking appointments.</div><?php endif; ?>
  <div class="form-grid"><label class="form-field full">Patient<select name="patient_id" required><option value="">Select a department patient</option><?php foreach ($patientOptions as $patient): ?><option value="<?= (int)$patient['id'] ?>" <?= $formValues['patient_id'] === (string)$patient['id'] ? 'selected' : '' ?>><?= staff_h($patient['full_name']) ?></option><?php endforeach; ?></select></label>
    <label class="form-field full">Doctor<select name="doctor_id" required><option value="">Select a doctor</option><?php foreach ($doctorOptions as $doctor): ?><option value="<?= (int)$doctor['id'] ?>" <?= $formValues['doctor_id'] === (string)$doctor['id'] ? 'selected' : '' ?>><?= staff_h($doctor['doctor_name']) ?></option><?php endforeach; ?></select></label>
    <label class="form-field">Date and time<input type="datetime-local" name="scheduled_at" value="<?= staff_h($formValues['scheduled_at']) ?>" required></label>
    <label class="form-field">Reason<input name="reason" maxlength="255" value="<?= staff_h($formValues['reason']) ?>"></label>
  </div><div class="modal-actions"><button class="button" type="button" data-close>Cancel</button><button class="button button-primary" type="submit" <?= !$staffDepartmentId || !$patientOptions || !$doctorOptions ? 'disabled' : '' ?>>Book</button></div>
</form></div>
<script>document.getElementById('open-appointment').addEventListener('click',()=>document.getElementById('appointment-modal').classList.add('open'));document.querySelectorAll('[data-close]').forEach(button=>button.addEventListener('click',()=>button.closest('.modal-backdrop').classList.remove('open')));</script>
<?php staff_page_footer(); ?>
