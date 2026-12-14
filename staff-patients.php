<?php
require_once __DIR__ . '/staff-page-common.php';

$search = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
$statusFilter = is_string($_GET['status'] ?? null) ? $_GET['status'] : 'All';
$validStatuses = ['All', 'Stable', 'Recovering', 'Critical', 'Admitted', 'Outpatient', 'Discharged'];
if (!in_array($statusFilter, $validStatuses, true)) {
    $statusFilter = 'All';
}
$error = '';
$formAction = '';
$formValues = ['full_name' => '', 'date_of_birth' => '', 'gender' => '', 'phone' => '', 'medical_condition' => '', 'ward' => ''];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $formAction = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (!staff_valid_csrf()) {
        http_response_code(400);
        $error = 'Your form session expired. Reload the page and try again.';
    } elseif ($formAction === 'create') {
        foreach ($formValues as $field => $unused) {
            $formValues[$field] = is_string($_POST[$field] ?? null) ? trim($_POST[$field]) : '';
        }
        $birthDate = DateTimeImmutable::createFromFormat('!Y-m-d', $formValues['date_of_birth']);
        $dateErrors = DateTimeImmutable::getLastErrors();
        $validBirthDate = $birthDate
            && (!$dateErrors || (!$dateErrors['warning_count'] && !$dateErrors['error_count']))
            && $birthDate->format('Y-m-d') === $formValues['date_of_birth']
            && $birthDate <= new DateTimeImmutable('today');
        if ($formValues['full_name'] === '' || strlen($formValues['full_name']) > 150
            || !$validBirthDate || !in_array($formValues['gender'], ['Female', 'Male', 'Other'], true)
            || $formValues['phone'] === '' || strlen($formValues['phone']) > 30
            || !preg_match('/^[0-9+().\s-]+$/', $formValues['phone'])
            || strlen($formValues['medical_condition']) > 150 || strlen($formValues['ward']) > 80) {
            $error = 'Check the patient name, date of birth, gender, phone, condition, and ward.';
        } else {
            $insert = $pdo->prepare(
                "INSERT INTO patients (full_name, date_of_birth, gender, phone, medical_condition, status, care_status, ward, created_by)
                 VALUES (?, ?, ?, ?, NULLIF(?, ''), 'New Patient', 'Outpatient', NULLIF(?, ''), ?)"
            );
            $insert->execute([
                $formValues['full_name'], $formValues['date_of_birth'], $formValues['gender'],
                $formValues['phone'], $formValues['medical_condition'], $formValues['ward'], $staffUserId
            ]);
            staff_set_flash('Patient record created.');
            header('Location: staff-patients.php');
            exit;
        }
    }
}

$scopeSql = staff_patient_scope_sql();
$scopeParams = staff_patient_scope_params();
$statsStmt = $pdo->prepare(
    "SELECT COUNT(*) AS total,
            SUM(DATE(p.created_at) = CURDATE()) AS new_today,
            SUM(p.care_status IN ('Admitted', 'Stable', 'Recovering', 'Critical')) AS in_care,
            SUM(p.care_status = 'Critical') AS critical
     FROM patients p WHERE $scopeSql"
);
$statsStmt->execute($scopeParams);
$stats = $statsStmt->fetch() ?: [];
$where = "WHERE $scopeSql";
$params = $scopeParams;
if ($statusFilter !== 'All') {
    if ($statusFilter === 'Admitted') {
        $where .= " AND p.care_status IN ('Admitted', 'Stable', 'Recovering', 'Critical')";
    } else {
        $where .= ' AND p.care_status = ?';
        $params[] = $statusFilter;
    }
}
if ($search !== '') {
    $where .= ' AND (p.full_name LIKE ? OR p.medical_condition LIKE ? OR p.ward LIKE ? OR CAST(p.id AS CHAR) LIKE ?)';
    array_push($params, '%' . $search . '%', '%' . $search . '%', '%' . $search . '%', '%' . $search . '%');
}
$patientsStmt = $pdo->prepare(
    "SELECT p.id, p.full_name, p.date_of_birth, p.medical_condition, p.care_status, p.ward, p.created_at,
            room.room_number
     FROM patients p
     LEFT JOIN admissions adm ON adm.id = (
        SELECT a2.id FROM admissions a2
        WHERE a2.patient_id = p.id AND a2.status = 'admitted'
        ORDER BY a2.admitted_at DESC, a2.id DESC LIMIT 1
     )
     LEFT JOIN rooms room ON room.id = adm.room_id
     $where
     ORDER BY p.updated_at DESC, p.id DESC LIMIT 250"
);
$patientsStmt->execute($params);
$patients = $patientsStmt->fetchAll();

staff_page_header('Patients', 'patients');
?>
<section class="stats-grid" aria-label="Patient summary">
  <article class="stat-card"><span class="stat-icon">♧</span><div class="stat-copy"><span>Total Patients</span><strong><?= number_format((int)($stats['total'] ?? 0)) ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon green">✓</span><div class="stat-copy"><span>New Today</span><strong><?= number_format((int)($stats['new_today'] ?? 0)) ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon amber">▦</span><div class="stat-copy"><span>In Care</span><strong><?= number_format((int)($stats['in_care'] ?? 0)) ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon purple">＋</span><div class="stat-copy"><span>Critical</span><strong><?= number_format((int)($stats['critical'] ?? 0)) ?></strong></div></article>
</section>
<?php if ($error !== ''): ?><div class="flash error" role="alert"><?= staff_h($error) ?></div><?php endif; ?>
<section class="panel">
  <div class="panel-header"><div><h2>Patient List</h2><span class="muted">Patients assigned to your department or added by you</span></div><button class="button button-primary" type="button" id="open-patient">＋ Add Patient</button></div>
  <form class="toolbar" method="get">
    <label class="search-field"><input type="search" name="q" value="<?= staff_h($search) ?>" placeholder="Search patient, condition, ward, or ID"></label>
    <select name="status" aria-label="Filter patient status"><?php foreach ($validStatuses as $status): ?><option value="<?= staff_h($status) ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= staff_h($status) ?></option><?php endforeach; ?></select>
    <button class="button" type="submit">Search</button>
  </form>
  <div class="table-wrap"><table><thead><tr><th>Patient</th><th>Age</th><th>Condition</th><th>Ward / Room</th><th>Status</th><th>Records</th></tr></thead><tbody>
    <?php if (!$patients): ?><tr><td class="empty-state" colspan="6">No patients match this view.</td></tr>
    <?php else: foreach ($patients as $patient):
      $age = (new DateTimeImmutable($patient['date_of_birth']))->diff(new DateTimeImmutable('today'))->y;
      $statusClass = strtolower(str_replace(' ', '_', $patient['care_status'] ?: 'outpatient'));
    ?>
      <tr><td><strong><?= staff_h($patient['full_name']) ?></strong><br><span class="muted">#<?= (int)$patient['id'] ?></span></td><td><?= (int)$age ?></td><td><?= staff_h($patient['medical_condition'] ?: '—') ?></td><td><?= staff_h($patient['ward'] ?: ($patient['room_number'] ? 'Room ' . $patient['room_number'] : '—')) ?></td><td><span class="pill <?= staff_h($statusClass) ?>"><?= staff_h($patient['care_status']) ?></span></td><td><a class="button button-small" href="staff-medical-records.php?patient=<?= (int)$patient['id'] ?>">View</a></td></tr>
    <?php endforeach; endif; ?>
  </tbody></table></div>
</section>
<div class="modal-backdrop<?= $formAction === 'create' && $error !== '' ? ' open' : '' ?>" id="patient-modal"><form class="modal" method="post">
  <h2>Add Patient</h2><input type="hidden" name="csrf_token" value="<?= staff_h($staffCsrfToken) ?>"><input type="hidden" name="action" value="create">
  <div class="form-grid"><label class="form-field full">Full name<input name="full_name" maxlength="150" value="<?= staff_h($formValues['full_name']) ?>" required></label>
    <label class="form-field">Date of birth<input type="date" name="date_of_birth" value="<?= staff_h($formValues['date_of_birth']) ?>" required></label>
    <label class="form-field">Gender<select name="gender" required><option value="">Select</option><?php foreach (['Female', 'Male', 'Other'] as $gender): ?><option value="<?= staff_h($gender) ?>" <?= $formValues['gender'] === $gender ? 'selected' : '' ?>><?= staff_h($gender) ?></option><?php endforeach; ?></select></label>
    <label class="form-field">Phone<input name="phone" maxlength="30" value="<?= staff_h($formValues['phone']) ?>" required></label>
    <label class="form-field">Condition<input name="medical_condition" maxlength="150" value="<?= staff_h($formValues['medical_condition']) ?>"></label>
    <label class="form-field full">Ward<input name="ward" maxlength="80" value="<?= staff_h($formValues['ward']) ?>"></label>
  </div><div class="modal-actions"><button class="button" type="button" data-close>Cancel</button><button class="button button-primary" type="submit">Save Patient</button></div>
</form></div>
<script>document.getElementById('open-patient').addEventListener('click',()=>document.getElementById('patient-modal').classList.add('open'));document.querySelectorAll('[data-close]').forEach(button=>button.addEventListener('click',()=>button.closest('.modal-backdrop').classList.remove('open')));</script>
<?php staff_page_footer(); ?>
