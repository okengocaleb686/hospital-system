<?php
require_once __DIR__ . '/nurse-page-common.php';

$search = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
$filter = is_string($_GET['filter'] ?? null) ? $_GET['filter'] : 'All';
$validFilters = ['All', 'Due Today', 'Pending', 'Administered', 'Refused', 'Missed'];
if (!in_array($filter, $validFilters, true)) {
    $filter = 'All';
}
$error = '';
$formAction = '';
$formValues = ['item_id' => '', 'scheduled_at' => '', 'notes' => ''];
$itemStmt = $pdo->prepare(
    "SELECT DISTINCT pi.id, pi.medication_name, pi.dosage, pi.frequency, p.full_name AS patient_name
     FROM prescription_items pi
     JOIN prescriptions pr ON pr.id = pi.prescription_id AND pr.status = 'active'
     JOIN patients p ON p.id = pr.patient_id
     JOIN admissions adm ON adm.patient_id = p.id AND adm.status = 'admitted'
     WHERE adm.attending_staff_id = ?
     ORDER BY p.full_name, pi.medication_name"
);
$itemStmt->execute([$nurseStaffId]);
$prescriptionOptions = $itemStmt->fetchAll();
$prescriptionById = [];
foreach ($prescriptionOptions as $item) {
    $prescriptionById[(int)$item['id']] = $item;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $formAction = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (!nurse_valid_csrf()) {
        http_response_code(400);
        $error = 'Your form session expired. Reload the page and try again.';
    } elseif ($formAction === 'schedule') {
        $itemId = filter_var($_POST['item_id'] ?? null, FILTER_VALIDATE_INT);
        $scheduledInput = is_string($_POST['scheduled_at'] ?? null) ? trim($_POST['scheduled_at']) : '';
        $notes = is_string($_POST['notes'] ?? null) ? trim($_POST['notes']) : '';
        $formValues = [
            'item_id' => $itemId ? (string)$itemId : '',
            'scheduled_at' => $scheduledInput,
            'notes' => $notes
        ];
        $scheduledAt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $scheduledInput);
        $dateErrors = DateTimeImmutable::getLastErrors();
        $validDate = $scheduledAt
            && (!$dateErrors || (!$dateErrors['warning_count'] && !$dateErrors['error_count']))
            && $scheduledAt->format('Y-m-d\TH:i') === $scheduledInput
            && $scheduledAt >= new DateTimeImmutable('-5 minutes');
        if (!$itemId || !isset($prescriptionById[$itemId]) || !$validDate || strlen($notes) > 1000) {
            $error = 'Choose an active prescription for an assigned patient, a valid dose time, and notes under 1,000 characters.';
        } else {
            $insert = $pdo->prepare(
                'INSERT INTO medication_administrations
                    (prescription_item_id, administered_by, scheduled_at, status, notes)
                 VALUES (?, ?, ?, \'pending\', ?)'
            );
            $insert->execute([
                $itemId,
                $nurseStaffId,
                $scheduledAt->format('Y-m-d H:i:s'),
                $notes !== '' ? $notes : null
            ]);
            nurse_set_flash('Medication dose added to your schedule.');
            header('Location: nurse-medications.php');
            exit;
        }
    } elseif ($formAction === 'update_status') {
        $administrationId = filter_var($_POST['administration_id'] ?? null, FILTER_VALIDATE_INT);
        $nextStatus = is_string($_POST['status'] ?? null) ? $_POST['status'] : '';
        if (!$administrationId || !in_array($nextStatus, ['administered', 'refused', 'missed'], true)) {
            $error = 'Choose a valid medication dose and status.';
        } else {
            $update = $pdo->prepare(
                'UPDATE medication_administrations
                 SET status = ?, administered_at = ?
                 WHERE id = ? AND administered_by = ? AND status = \'pending\''
            );
            $update->execute([
                $nextStatus,
                $nextStatus === 'administered' ? date('Y-m-d H:i:s') : null,
                $administrationId,
                $nurseStaffId
            ]);
            if ($update->rowCount() !== 1) {
                $error = 'This dose is no longer pending or is not assigned to you.';
                http_response_code(409);
            } else {
                nurse_set_flash('Medication record updated.');
                header('Location: nurse-medications.php');
                exit;
            }
        }
    }
}

$statsStmt = $pdo->prepare(
    'SELECT COUNT(*) AS all_count,
            SUM(ma.status = \'pending\' AND DATE(ma.scheduled_at) = CURDATE()) AS due_count,
            SUM(ma.status = \'pending\') AS pending_count,
            SUM(ma.status = \'administered\') AS administered_count,
            SUM(ma.status = \'refused\') AS refused_count,
            SUM(ma.status = \'missed\') AS missed_count
     FROM medication_administrations ma
     WHERE ma.administered_by = ?'
);
$statsStmt->execute([$nurseStaffId]);
$stats = $statsStmt->fetch() ?: [];
$where = 'WHERE ma.administered_by = ?';
$params = [$nurseStaffId];
if ($filter === 'Due Today') {
    $where .= ' AND ma.status = \'pending\' AND DATE(ma.scheduled_at) = CURDATE()';
} elseif ($filter !== 'All') {
    $where .= ' AND ma.status = ?';
    $params[] = strtolower($filter);
}
if ($search !== '') {
    $where .= ' AND (p.full_name LIKE ? OR pi.medication_name LIKE ? OR CAST(ma.id AS CHAR) LIKE ?)';
    array_push($params, '%' . $search . '%', '%' . $search . '%', '%' . $search . '%');
}
$administrationsStmt = $pdo->prepare(
    "SELECT ma.id, ma.scheduled_at, ma.administered_at, ma.status, ma.notes,
            pi.medication_name, pi.dosage, pi.route, pi.frequency, pi.instructions,
            p.full_name AS patient_name, r.room_number
     FROM medication_administrations ma
     JOIN prescription_items pi ON pi.id = ma.prescription_item_id
     JOIN prescriptions pr ON pr.id = pi.prescription_id
     JOIN patients p ON p.id = pr.patient_id
     LEFT JOIN admissions adm ON adm.id = (
        SELECT a2.id FROM admissions a2
        WHERE a2.patient_id = p.id AND a2.attending_staff_id = ? AND a2.status = 'admitted'
        ORDER BY a2.id DESC LIMIT 1
     )
     LEFT JOIN rooms r ON r.id = adm.room_id
     $where
     ORDER BY ma.scheduled_at DESC, ma.id DESC
     LIMIT 200"
);
$administrationsStmt->execute(array_merge([$nurseStaffId], $params));
$administrations = $administrationsStmt->fetchAll();

nurse_page_header('Medications', 'medications');
?>
<section class="stats-grid" aria-label="Medication summary">
  <article class="stat-card"><span class="stat-icon amber">◷</span><div class="stat-copy"><span>Due Today</span><strong><?= number_format((int)($stats['due_count'] ?? 0)) ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon">▤</span><div class="stat-copy"><span>Pending Doses</span><strong><?= number_format((int)($stats['pending_count'] ?? 0)) ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon green">✓</span><div class="stat-copy"><span>Administered</span><strong><?= number_format((int)($stats['administered_count'] ?? 0)) ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon red">!</span><div class="stat-copy"><span>Refused / Missed</span><strong><?= number_format((int)($stats['refused_count'] ?? 0) + (int)($stats['missed_count'] ?? 0)) ?></strong></div></article>
</section>
<?php if ($error !== ''): ?><div class="flash error" role="alert"><?= nurse_h($error) ?></div><?php endif; ?>
<section class="panel">
  <div class="panel-header"><div><h2>Medication Administration</h2><span class="muted">Record doses from active prescriptions for your assigned patients</span></div><button class="button button-primary" type="button" id="open-schedule">＋ Add Dose</button></div>
  <div class="panel-body">
    <form class="toolbar" method="get">
      <label class="search-field"><span aria-hidden="true">⌕</span><input type="search" name="q" value="<?= nurse_h($search) ?>" placeholder="Search patient, medication, or dose ID"></label>
      <input type="hidden" name="filter" value="<?= nurse_h($filter) ?>">
      <button class="button" type="submit">Search</button>
    </form>
    <nav class="filter-tabs" aria-label="Filter medication doses">
      <?php foreach ($validFilters as $tab): ?>
        <a class="filter-tab<?= $filter === $tab ? ' active' : '' ?>" href="?<?= http_build_query(['filter' => $tab, 'q' => $search]) ?>"><?= nurse_h($tab) ?><?php if ($tab === 'All'): ?><span class="count"><?= number_format((int)($stats['all_count'] ?? 0)) ?></span><?php endif; ?></a>
      <?php endforeach; ?>
    </nav>
  </div>
  <div class="table-wrap"><table>
    <thead><tr><th>Scheduled</th><th>Patient / Room</th><th>Medication</th><th>Dosage / Route</th><th>Frequency</th><th>Status</th><th>Actions</th></tr></thead>
    <tbody>
      <?php if (!$administrations): ?><tr><td class="empty-state" colspan="7">No medication doses match this view.</td></tr>
      <?php else: foreach ($administrations as $dose): ?>
        <tr>
          <td><?= nurse_h(date('d M Y, h:i A', strtotime($dose['scheduled_at']))) ?></td>
          <td><strong><?= nurse_h($dose['patient_name']) ?></strong><br><span class="muted">Room <?= nurse_h($dose['room_number'] ?? '—') ?></span></td>
          <td><strong><?= nurse_h($dose['medication_name']) ?></strong><?php if ($dose['instructions']): ?><br><span class="muted"><?= nurse_h($dose['instructions']) ?></span><?php endif; ?></td>
          <td><?= nurse_h($dose['dosage'] ?? '—') ?><?= $dose['route'] ? ' · ' . nurse_h($dose['route']) : '' ?></td>
          <td><?= nurse_h($dose['frequency'] ?? '—') ?></td>
          <td><span class="pill <?= nurse_h($dose['status']) ?>"><?= nurse_h(ucfirst($dose['status'])) ?></span></td>
          <td><?php if ($dose['status'] === 'pending'): ?>
            <div class="row-actions">
              <?php foreach (['administered' => 'Given', 'refused' => 'Refused', 'missed' => 'Missed'] as $statusValue => $label): ?>
                <form class="task-form" method="post"><input type="hidden" name="csrf_token" value="<?= nurse_h($csrfToken) ?>"><input type="hidden" name="action" value="update_status"><input type="hidden" name="administration_id" value="<?= (int)$dose['id'] ?>"><button class="button button-small<?= $statusValue === 'administered' ? ' button-primary' : '' ?>" name="status" value="<?= nurse_h($statusValue) ?>"><?= nurse_h($label) ?></button></form>
              <?php endforeach; ?>
            </div>
          <?php else: ?><span class="muted"><?= $dose['administered_at'] ? nurse_h(date('d M, h:i A', strtotime($dose['administered_at']))) : '—' ?></span><?php endif; ?></td>
        </tr>
      <?php endforeach; endif; ?>
    </tbody>
  </table></div>
</section>
<div class="modal-backdrop<?= $formAction === 'schedule' && $error !== '' ? ' open' : '' ?>" id="schedule-modal"><form class="modal" method="post">
  <h2>Schedule Medication Dose</h2><input type="hidden" name="csrf_token" value="<?= nurse_h($csrfToken) ?>"><input type="hidden" name="action" value="schedule">
  <div class="form-grid">
    <label class="form-field full">Active prescription<select name="item_id" required><option value="">Select patient and medication</option><?php foreach ($prescriptionOptions as $item): ?><option value="<?= (int)$item['id'] ?>" <?= $formValues['item_id'] === (string)$item['id'] ? 'selected' : '' ?>><?= nurse_h($item['patient_name'] . ' — ' . $item['medication_name'] . ($item['dosage'] ? ' (' . $item['dosage'] . ')' : '')) ?></option><?php endforeach; ?></select></label>
    <label class="form-field">Dose date and time<input type="datetime-local" name="scheduled_at" min="<?= nurse_h(date('Y-m-d\TH:i', strtotime('-5 minutes'))) ?>" value="<?= nurse_h($formValues['scheduled_at']) ?>" required></label>
    <label class="form-field">Administration notes<input type="text" name="notes" maxlength="1000" value="<?= nurse_h($formValues['notes']) ?>" placeholder="Optional notes"></label>
  </div>
  <?php if (!$prescriptionOptions): ?><p class="muted">No active prescriptions are available for currently assigned patients.</p><?php endif; ?>
  <div class="modal-actions"><button class="button" type="button" data-close>Cancel</button><button class="button button-primary" type="submit">Save Dose</button></div>
</form></div>
<script>
const scheduleModal=document.getElementById('schedule-modal');
document.getElementById('open-schedule').addEventListener('click',()=>scheduleModal.classList.add('open'));
document.querySelectorAll('[data-close]').forEach(button=>button.addEventListener('click',()=>button.closest('.modal-backdrop').classList.remove('open')));
</script>
<?php nurse_page_footer(); ?>
