<?php
require_once __DIR__ . '/staff-page-common.php';

$patientStmt = $pdo->prepare(
    'SELECT p.id, p.full_name, p.medical_condition, p.care_status, p.ward,
            (SELECT r.room_number FROM admissions adm
             LEFT JOIN rooms r ON r.id = adm.room_id
             WHERE adm.patient_id = p.id AND adm.status = \'admitted\'
             ORDER BY adm.admitted_at DESC, adm.id DESC LIMIT 1) AS room_number
     FROM patients p
     WHERE ' . staff_patient_scope_sql() . '
     ORDER BY p.full_name'
);
$patientStmt->execute(staff_patient_scope_params());
$patients = $patientStmt->fetchAll();
$patientId = filter_var($_GET['patient'] ?? null, FILTER_VALIDATE_INT);
$activePatient = null;
foreach ($patients as $patient) {
    if ($patientId && (int)$patient['id'] === $patientId) {
        $activePatient = $patient;
        break;
    }
}
$vitals = $prescriptions = $labTests = [];
if ($patientId && !$activePatient) {
    http_response_code(404);
}
if ($activePatient) {
    $vitalsStmt = $pdo->prepare(
        'SELECT temperature_c, systolic_bp, diastolic_bp, heart_rate, respiratory_rate,
                oxygen_saturation, weight_kg, notes, recorded_at
         FROM patient_vitals WHERE patient_id = ? ORDER BY recorded_at DESC, id DESC LIMIT 30'
    );
    $vitalsStmt->execute([$patientId]);
    $vitals = $vitalsStmt->fetchAll();
    $prescriptionsStmt = $pdo->prepare(
        'SELECT pr.id, COALESCE(pr.medication, GROUP_CONCAT(DISTINCT pi.medication_name ORDER BY pi.id SEPARATOR \', \')) AS medication,
                pr.dosage, pr.status, pr.prescribed_at, u.full_name AS prescriber_name
         FROM prescriptions pr
         LEFT JOIN prescription_items pi ON pi.prescription_id = pr.id
         LEFT JOIN staff doctor ON doctor.id = pr.prescriber_id
         LEFT JOIN users u ON u.id = doctor.user_id
         WHERE pr.patient_id = ?
         GROUP BY pr.id, pr.medication, pr.dosage, pr.status, pr.prescribed_at, u.full_name
         ORDER BY pr.prescribed_at DESC LIMIT 30'
    );
    $prescriptionsStmt->execute([$patientId]);
    $prescriptions = $prescriptionsStmt->fetchAll();
    $labStmt = $pdo->prepare(
        'SELECT test_type, test_date, priority, status, result
         FROM laboratory_tests WHERE patient_id = ? ORDER BY test_date DESC, id DESC LIMIT 30'
    );
    $labStmt->execute([$patientId]);
    $labTests = $labStmt->fetchAll();
}

staff_page_header('Medical Records', 'records');
?>
<?php if (!$patients): ?>
  <section class="panel"><div class="empty-state">No patient records are currently available to your department.</div></section>
<?php else: ?>
  <section class="panel"><div class="panel-header"><div><h2>Patient Medical Records</h2><span class="muted">View records for patients assigned to you or your department</span></div></div>
    <form class="toolbar" method="get"><label class="form-field" style="min-width:260px;flex:1">Select patient<select name="patient" required><option value="">Choose a patient</option><?php foreach ($patients as $patient): ?><option value="<?= (int)$patient['id'] ?>" <?= $activePatient && (int)$activePatient['id'] === (int)$patient['id'] ? 'selected' : '' ?>><?= staff_h($patient['full_name']) ?></option><?php endforeach; ?></select></label><button class="button button-primary" type="submit">View Record</button></form>
  </section>
  <?php if ($activePatient): ?>
    <section class="stats-grid" aria-label="Patient record summary">
      <article class="stat-card"><span class="stat-icon">♧</span><div class="stat-copy"><span>Patient</span><strong><?= staff_h($activePatient['full_name']) ?></strong></div></article>
      <article class="stat-card"><span class="stat-icon amber">✚</span><div class="stat-copy"><span>Condition</span><strong><?= staff_h($activePatient['medical_condition'] ?: 'Not recorded') ?></strong></div></article>
      <article class="stat-card"><span class="stat-icon green">▣</span><div class="stat-copy"><span>Care Status</span><strong><?= staff_h($activePatient['care_status'] ?: 'Outpatient') ?></strong></div></article>
      <article class="stat-card"><span class="stat-icon purple">⌂</span><div class="stat-copy"><span>Ward / Room</span><strong><?= staff_h($activePatient['ward'] ?: ($activePatient['room_number'] ? 'Room ' . $activePatient['room_number'] : '—')) ?></strong></div></article>
    </section>
    <section class="panel"><div class="panel-header"><div><h2>Latest Vitals</h2><span class="muted">Most recent measurements recorded for this patient</span></div></div><div class="table-wrap"><table><thead><tr><th>Recorded</th><th>Temperature</th><th>Blood Pressure</th><th>Heart Rate</th><th>Resp. Rate</th><th>Oxygen</th><th>Weight</th></tr></thead><tbody>
      <?php if (!$vitals): ?><tr><td class="empty-state" colspan="7">No vital signs have been recorded.</td></tr><?php else: foreach ($vitals as $vital): ?><tr><td><?= staff_h(date('d M Y, h:i A', strtotime($vital['recorded_at']))) ?></td><td><?= $vital['temperature_c'] !== null ? staff_h($vital['temperature_c']) . ' °C' : '—' ?></td><td><?= $vital['systolic_bp'] !== null ? (int)$vital['systolic_bp'] . '/' . (int)$vital['diastolic_bp'] : '—' ?></td><td><?= $vital['heart_rate'] !== null ? (int)$vital['heart_rate'] . ' bpm' : '—' ?></td><td><?= $vital['respiratory_rate'] !== null ? (int)$vital['respiratory_rate'] . ' /min' : '—' ?></td><td><?= $vital['oxygen_saturation'] !== null ? staff_h($vital['oxygen_saturation']) . '%' : '—' ?></td><td><?= $vital['weight_kg'] !== null ? staff_h($vital['weight_kg']) . ' kg' : '—' ?></td></tr><?php if ($vital['notes']): ?><tr><td colspan="7"><span class="muted">Notes: <?= staff_h($vital['notes']) ?></span></td></tr><?php endif; ?><?php endforeach; endif; ?>
    </tbody></table></div></section>
    <section class="report-grid">
      <section class="panel"><div class="panel-header"><div><h2>Prescriptions</h2><span class="muted">Medication records</span></div></div><div class="table-wrap"><table><thead><tr><th>Medication</th><th>Prescribed</th><th>By</th><th>Status</th></tr></thead><tbody>
        <?php if (!$prescriptions): ?><tr><td class="empty-state" colspan="4">No prescriptions recorded.</td></tr><?php else: foreach ($prescriptions as $prescription): ?><tr><td><strong><?= staff_h($prescription['medication'] ?: 'Prescription #' . $prescription['id']) ?></strong><?php if ($prescription['dosage']): ?><br><span class="muted"><?= staff_h($prescription['dosage']) ?></span><?php endif; ?></td><td><?= staff_h(date('d M Y', strtotime($prescription['prescribed_at']))) ?></td><td><?= staff_h($prescription['prescriber_name'] ?: '—') ?></td><td><span class="pill <?= staff_h(strtolower($prescription['status'])) ?>"><?= staff_h(ucfirst($prescription['status'])) ?></span></td></tr><?php endforeach; endif; ?>
      </tbody></table></div></section>
      <section class="panel"><div class="panel-header"><div><h2>Laboratory Results</h2><span class="muted">Test history</span></div></div><div class="table-wrap"><table><thead><tr><th>Test</th><th>Date</th><th>Priority</th><th>Status / Result</th></tr></thead><tbody>
        <?php if (!$labTests): ?><tr><td class="empty-state" colspan="4">No laboratory results recorded.</td></tr><?php else: foreach ($labTests as $test): ?><tr><td><?= staff_h($test['test_type']) ?></td><td><?= staff_h(date('d M Y', strtotime($test['test_date']))) ?></td><td><?= staff_h($test['priority']) ?></td><td><span class="pill"><?= staff_h($test['status']) ?></span><?php if ($test['result']): ?><br><span class="muted"><?= staff_h($test['result']) ?></span><?php endif; ?></td></tr><?php endforeach; endif; ?>
      </tbody></table></div></section>
    </section>
  <?php elseif (!$patientId): ?><section class="panel"><div class="empty-state">Choose a patient to view their medical record.</div></section><?php endif; ?>
<?php endif; ?>
<?php staff_page_footer(); ?>