<?php
require_once __DIR__ . '/staff-page-common.php';

$weekInput = is_string($_GET['week'] ?? null) ? trim($_GET['week']) : '';
$weekDate = $weekInput !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', $weekInput) : new DateTimeImmutable('today');
$weekErrors = DateTimeImmutable::getLastErrors();
if (!$weekDate || ($weekErrors && ($weekErrors['warning_count'] || $weekErrors['error_count']))
    || ($weekInput !== '' && $weekDate->format('Y-m-d') !== $weekInput)) {
    $weekDate = new DateTimeImmutable('today');
}
$weekStart = $weekDate->modify('monday this week')->setTime(0, 0);
$weekEnd = $weekStart->modify('+7 days');
$error = '';
$formAction = '';
$formValues = ['starts_at' => '', 'ends_at' => '', 'reason' => ''];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $formAction = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (!staff_valid_csrf()) {
        http_response_code(400);
        $error = 'Your form session expired. Reload the page and try again.';
    } elseif ($formAction === 'request_time_off') {
        $startsInput = is_string($_POST['starts_at'] ?? null) ? trim($_POST['starts_at']) : '';
        $endsInput = is_string($_POST['ends_at'] ?? null) ? trim($_POST['ends_at']) : '';
        $reason = is_string($_POST['reason'] ?? null) ? trim($_POST['reason']) : '';
        $formValues = ['starts_at' => $startsInput, 'ends_at' => $endsInput, 'reason' => $reason];
        $startsAt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $startsInput);
        $endsAt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $endsInput);
        $startErrors = DateTimeImmutable::getLastErrors();
        $endErrors = DateTimeImmutable::getLastErrors();
        $validStart = $startsAt && (!$startErrors || (!$startErrors['warning_count'] && !$startErrors['error_count']))
            && $startsAt->format('Y-m-d\TH:i') === $startsInput;
        $validEnd = $endsAt && (!$endErrors || (!$endErrors['warning_count'] && !$endErrors['error_count']))
            && $endsAt->format('Y-m-d\TH:i') === $endsInput;
        if (!$validStart || !$validEnd || $startsAt <= new DateTimeImmutable() || $endsAt <= $startsAt
            || $endsAt->diff($startsAt)->days > 90 || strlen($reason) > 255) {
            $error = 'Enter a future time-off period no longer than 90 days and an optional reason under 255 characters.';
        } else {
            $overlap = $pdo->prepare(
                "SELECT COUNT(*) FROM staff_time_off_requests
                 WHERE user_id = ? AND status IN ('Pending', 'Approved')
                   AND starts_at < ? AND ends_at > ?"
            );
            $overlap->execute([$staffUserId, $endsAt->format('Y-m-d H:i:s'), $startsAt->format('Y-m-d H:i:s')]);
            if ((int)$overlap->fetchColumn() > 0) {
                $error = 'This request overlaps another pending or approved time-off request.';
            } else {
                $insert = $pdo->prepare(
                    "INSERT INTO staff_time_off_requests (user_id, starts_at, ends_at, reason, status)
                     VALUES (?, ?, ?, NULLIF(?, ''), 'Pending')"
                );
                $insert->execute([$staffUserId, $startsAt->format('Y-m-d H:i:s'), $endsAt->format('Y-m-d H:i:s'), $reason]);
                staff_set_flash('Time-off request submitted for approval.');
                header('Location: staff-schedule.php?week=' . rawurlencode($weekStart->format('Y-m-d')));
                exit;
            }
        }
    }
}

$scheduleStmt = $pdo->prepare(
    'SELECT a.id, a.scheduled_at, a.status, a.reason, p.full_name AS patient_name,
            u.full_name AS doctor_name, d.name AS department_name
     FROM appointments a
     JOIN patients p ON p.id = a.patient_id
     LEFT JOIN staff doctor ON doctor.id = a.doctor_id
     LEFT JOIN users u ON u.id = doctor.user_id
     LEFT JOIN departments d ON d.id = a.department_id
     WHERE ' . staff_appointment_scope_sql() . '
       AND a.scheduled_at >= ? AND a.scheduled_at < ?
     ORDER BY a.scheduled_at'
);
$scheduleStmt->execute(array_merge(staff_appointment_scope_params(), [$weekStart->format('Y-m-d H:i:s'), $weekEnd->format('Y-m-d H:i:s')]));
$appointments = $scheduleStmt->fetchAll();
$appointmentsByDay = [];
foreach ($appointments as $appointment) {
    $dayIndex = (int)date('N', strtotime($appointment['scheduled_at']));
    $appointmentsByDay[$dayIndex][] = $appointment;
}
$timeOffStmt = $pdo->prepare(
    'SELECT id, starts_at, ends_at, reason, status
     FROM staff_time_off_requests WHERE user_id = ?
     ORDER BY starts_at DESC LIMIT 10'
);
$timeOffStmt->execute([$staffUserId]);
$timeOffRequests = $timeOffStmt->fetchAll();
$nextWeek = $weekStart->modify('+7 days')->format('Y-m-d');
$previousWeek = $weekStart->modify('-7 days')->format('Y-m-d');
$weekDays = [];
for ($offset = 0; $offset < 7; $offset++) {
    $weekDays[] = $weekStart->modify('+' . $offset . ' days');
}

staff_page_header('Schedule', 'schedule');
?>
<section class="stats-grid" aria-label="Schedule summary">
  <article class="stat-card"><span class="stat-icon">▦</span><div class="stat-copy"><span>Appointments This Week</span><strong><?= number_format(count($appointments)) ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon green">◷</span><div class="stat-copy"><span>Usual Shift</span><strong><?= staff_h($staffProfile['shift'] ?: 'Not set') ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon amber">➜</span><div class="stat-copy"><span>Department</span><strong><?= staff_h($staffProfile['department_name'] ?: 'Unassigned') ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon purple">☷</span><div class="stat-copy"><span>Time-off Requests</span><strong><?= number_format(count(array_filter($timeOffRequests, static function ($request) { return $request['status'] === 'Pending'; }))) ?></strong></div></article>
</section>
<?php if ($error !== ''): ?><div class="flash error" role="alert"><?= staff_h($error) ?></div><?php endif; ?>
<section class="panel">
  <div class="panel-header"><div><h2>Weekly Schedule</h2><span class="muted"><?= staff_h($weekStart->format('d M')) ?> – <?= staff_h($weekStart->modify('+6 days')->format('d M Y')) ?></span></div>
    <div class="row-actions"><a class="button" href="?week=<?= staff_h($previousWeek) ?>">‹ Previous</a><a class="button" href="?week=<?= staff_h((new DateTimeImmutable('today'))->modify('monday this week')->format('Y-m-d')) ?>">This week</a><a class="button" href="?week=<?= staff_h($nextWeek) ?>">Next ›</a><button class="button button-primary" type="button" id="open-time-off">＋ Request Time Off</button></div>
  </div>
  <div class="schedule-grid">
    <?php foreach ($weekDays as $index => $day): $dayNumber = $index + 1; ?>
      <article class="schedule-day"><h3><?= staff_h($day->format('D')) ?><span><?= staff_h($day->format('j M')) ?></span></h3>
        <?php if (empty($appointmentsByDay[$dayNumber])): ?><p class="muted">No appointments</p>
        <?php else: foreach ($appointmentsByDay[$dayNumber] as $appointment):
          $eventClass = strtolower($appointment['status']) === 'completed' ? 'done' : (strtolower($appointment['status']) === 'cancelled' ? 'cancelled' : '');
        ?>
          <div class="schedule-event <?= staff_h($eventClass) ?>"><strong><?= staff_h(date('h:i A', strtotime($appointment['scheduled_at']))) ?></strong><span><?= staff_h($appointment['patient_name']) ?></span><span><?= staff_h($appointment['reason'] ?: 'Appointment') ?></span></div>
        <?php endforeach; endif; ?>
      </article>
    <?php endforeach; ?>
  </div>
</section>
<section class="panel"><div class="panel-header"><div><h2>My Time-off Requests</h2><span class="muted">Requests are saved for manager review</span></div></div>
  <div class="table-wrap"><table><thead><tr><th>From</th><th>To</th><th>Reason</th><th>Status</th></tr></thead><tbody>
    <?php if (!$timeOffRequests): ?><tr><td class="empty-state" colspan="4">No time-off requests yet.</td></tr>
    <?php else: foreach ($timeOffRequests as $request): ?><tr><td><?= staff_h(date('d M Y, h:i A', strtotime($request['starts_at']))) ?></td><td><?= staff_h(date('d M Y, h:i A', strtotime($request['ends_at']))) ?></td><td><?= staff_h($request['reason'] ?: '—') ?></td><td><span class="pill <?= strtolower($request['status']) ?>"><?= staff_h($request['status']) ?></span></td></tr><?php endforeach; endif; ?>
  </tbody></table></div>
</section>
<div class="modal-backdrop<?= $formAction === 'request_time_off' && $error !== '' ? ' open' : '' ?>" id="time-off-modal"><form class="modal" method="post">
  <h2>Request Time Off</h2><input type="hidden" name="csrf_token" value="<?= staff_h($staffCsrfToken) ?>"><input type="hidden" name="action" value="request_time_off">
  <div class="form-grid"><label class="form-field">Start<input type="datetime-local" name="starts_at" value="<?= staff_h($formValues['starts_at']) ?>" required></label><label class="form-field">End<input type="datetime-local" name="ends_at" value="<?= staff_h($formValues['ends_at']) ?>" required></label><label class="form-field full">Reason (optional)<input name="reason" maxlength="255" value="<?= staff_h($formValues['reason']) ?>"></label></div>
  <div class="modal-actions"><button class="button" type="button" data-close>Cancel</button><button class="button button-primary" type="submit">Submit Request</button></div>
</form></div>
<script>document.getElementById('open-time-off').addEventListener('click',()=>document.getElementById('time-off-modal').classList.add('open'));document.querySelectorAll('[data-close]').forEach(button=>button.addEventListener('click',()=>button.closest('.modal-backdrop').classList.remove('open')));</script>
<?php staff_page_footer(); ?>
