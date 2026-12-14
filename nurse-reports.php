<?php
require_once __DIR__ . '/nurse-page-common.php';

$reportTypes = ['Patient Care', 'Medication', 'Shift Summary', 'Incident'];
$reviewStatuses = ['Pending Review', 'Under Review', 'Completed'];
$search = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
$statusFilter = is_string($_GET['status'] ?? null) ? $_GET['status'] : 'All';
if (!in_array($statusFilter, array_merge(['All'], $reviewStatuses), true)) {
    $statusFilter = 'All';
}

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $exportStmt = $pdo->prepare(
        'SELECT id, title, report_type, date_from, date_to, notes, review_status, created_at
         FROM reports WHERE created_by = ? ORDER BY created_at DESC, id DESC'
    );
    $exportStmt->execute([$nurseUserId]);
    $filename = 'nurse-reports-' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $output = fopen('php://output', 'w');
    if ($output === false) {
        throw new RuntimeException('Unable to create the report export.');
    }
    fputcsv($output, ['ID', 'Title', 'Report Type', 'From', 'To', 'Notes', 'Review Status', 'Created At']);
    while ($row = $exportStmt->fetch()) {
        $values = array_values($row);
        foreach ($values as &$value) {
            if (is_string($value) && preg_match('/^[=+\-@\t\r]/', $value)) {
                $value = "'" . $value;
            }
        }
        unset($value);
        fputcsv($output, $values);
    }
    fclose($output);
    exit;
}

$error = '';
$formAction = '';
$formValues = ['title' => '', 'report_type' => 'Patient Care', 'date_from' => date('Y-m-d'), 'date_to' => date('Y-m-d'), 'notes' => ''];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $formAction = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (!nurse_valid_csrf()) {
        http_response_code(400);
        $error = 'Your form session expired. Reload the page and try again.';
    } elseif ($formAction === 'create') {
        $title = is_string($_POST['title'] ?? null) ? trim($_POST['title']) : '';
        $type = is_string($_POST['report_type'] ?? null) ? $_POST['report_type'] : '';
        $dateFrom = is_string($_POST['date_from'] ?? null) ? trim($_POST['date_from']) : '';
        $dateTo = is_string($_POST['date_to'] ?? null) ? trim($_POST['date_to']) : '';
        $notes = is_string($_POST['notes'] ?? null) ? trim($_POST['notes']) : '';
        $formValues = ['title' => $title, 'report_type' => $type, 'date_from' => $dateFrom, 'date_to' => $dateTo, 'notes' => $notes];
        $from = DateTimeImmutable::createFromFormat('!Y-m-d', $dateFrom);
        $to = DateTimeImmutable::createFromFormat('!Y-m-d', $dateTo);
        $fromErrors = DateTimeImmutable::getLastErrors();
        $toErrors = DateTimeImmutable::getLastErrors();
        $fromValid = $from && (!$fromErrors || (!$fromErrors['warning_count'] && !$fromErrors['error_count'])) && $from->format('Y-m-d') === $dateFrom;
        $toValid = $to && (!$toErrors || (!$toErrors['warning_count'] && !$toErrors['error_count'])) && $to->format('Y-m-d') === $dateTo;
        if ($title === '' || strlen($title) > 150 || !in_array($type, $reportTypes, true)
            || !$fromValid || !$toValid || $from > $to || strlen($notes) > 255) {
            $error = 'Check the title, report type, date range, and notes length.';
        } else {
            $insert = $pdo->prepare(
                'INSERT INTO reports (title, report_type, date_from, date_to, notes, created_by, review_status)
                 VALUES (?, ?, ?, ?, ?, ?, \'Pending Review\')'
            );
            $insert->execute([$title, $type, $dateFrom, $dateTo, $notes !== '' ? $notes : null, $nurseUserId]);
            nurse_set_flash('Report submitted for review.');
            header('Location: nurse-reports.php');
            exit;
        }
    } elseif ($formAction === 'review_status') {
        $reportId = filter_var($_POST['report_id'] ?? null, FILTER_VALIDATE_INT);
        $nextStatus = is_string($_POST['review_status'] ?? null) ? $_POST['review_status'] : '';
        if (!$reportId || !in_array($nextStatus, $reviewStatuses, true)) {
            $error = 'Choose a valid report and review status.';
        } else {
            $currentStmt = $pdo->prepare('SELECT review_status FROM reports WHERE id = ? AND created_by = ?');
            $currentStmt->execute([$reportId, $nurseUserId]);
            $currentStatus = $currentStmt->fetchColumn();
            if ($currentStatus === false) {
                $error = 'The report was not found in your reports.';
                http_response_code(404);
            } elseif ($currentStatus === $nextStatus) {
                nurse_set_flash('Report status is already up to date.');
                header('Location: nurse-reports.php');
                exit;
            } else {
                $update = $pdo->prepare('UPDATE reports SET review_status = ? WHERE id = ? AND created_by = ?');
                $update->execute([$nextStatus, $reportId, $nurseUserId]);
                nurse_set_flash('Report review status updated.');
                header('Location: nurse-reports.php');
                exit;
            }
        }
    }
}

$statsStmt = $pdo->prepare(
    "SELECT COUNT(*) AS all_count,
            SUM(created_at >= DATE_SUB(CURRENT_DATE, INTERVAL 7 DAY)) AS week_count,
            SUM(review_status = 'Pending Review') AS pending_count,
            SUM(review_status = 'Completed') AS completed_count
     FROM reports WHERE created_by = ?"
);
$statsStmt->execute([$nurseUserId]);
$stats = $statsStmt->fetch() ?: [];
$where = 'WHERE created_by = ?';
$params = [$nurseUserId];
if ($statusFilter !== 'All') {
    $where .= ' AND review_status = ?';
    $params[] = $statusFilter;
}
if ($search !== '') {
    $where .= ' AND (title LIKE ? OR report_type LIKE ? OR notes LIKE ?)';
    array_push($params, '%' . $search . '%', '%' . $search . '%', '%' . $search . '%');
}
$reportsStmt = $pdo->prepare(
    "SELECT id, title, report_type, date_from, date_to, notes, review_status, created_at
     FROM reports $where ORDER BY created_at DESC, id DESC LIMIT 200"
);
$reportsStmt->execute($params);
$reports = $reportsStmt->fetchAll();

$patientChartStmt = $pdo->prepare(
    "SELECT DATE(admitted_at) AS report_day, COUNT(*) AS total
     FROM admissions
     WHERE attending_staff_id = ? AND admitted_at >= DATE_SUB(CURRENT_DATE, INTERVAL 6 DAY)
     GROUP BY DATE(admitted_at)"
);
$patientChartStmt->execute([$nurseStaffId]);
$patientChartRows = $patientChartStmt->fetchAll();
$patientChartCounts = [];
foreach ($patientChartRows as $row) {
    $patientChartCounts[$row['report_day']] = (int)$row['total'];
}
$taskChartStmt = $pdo->prepare(
    "SELECT COUNT(*) AS total, SUM(status = 'done') AS completed
     FROM nurse_tasks WHERE assigned_to = ? AND created_at >= DATE_SUB(CURRENT_DATE, INTERVAL 6 DAY)"
);
$taskChartStmt->execute([$nurseUserId]);
$taskChart = $taskChartStmt->fetch() ?: ['total' => 0, 'completed' => 0];
$taskPercent = (int)$taskChart['total'] > 0
    ? (int)round(((int)$taskChart['completed'] / (int)$taskChart['total']) * 100)
    : 0;

nurse_page_header('Reports', 'reports');
?>
<section class="stats-grid" aria-label="Report summary">
  <article class="stat-card"><span class="stat-icon">▥</span><div class="stat-copy"><span>Total Reports</span><strong><?= number_format((int)($stats['all_count'] ?? 0)) ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon">▦</span><div class="stat-copy"><span>This Week</span><strong><?= number_format((int)($stats['week_count'] ?? 0)) ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon amber">◷</span><div class="stat-copy"><span>Pending Review</span><strong><?= number_format((int)($stats['pending_count'] ?? 0)) ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon green">✓</span><div class="stat-copy"><span>Completed</span><strong><?= number_format((int)($stats['completed_count'] ?? 0)) ?></strong></div></article>
</section>
<?php if ($error !== ''): ?><div class="flash error" role="alert"><?= nurse_h($error) ?></div><?php endif; ?>
<section class="report-grid">
  <article class="panel">
    <div class="panel-header"><div><h2>Patient Admissions</h2><span class="muted">New admissions in the last seven days</span></div></div>
    <div class="panel-body"><div class="chart-bars" role="img" aria-label="Daily admissions for the past seven days">
      <?php for ($offset = 6; $offset >= 0; $offset--):
          $day = new DateTimeImmutable('-' . $offset . ' days');
          $key = $day->format('Y-m-d');
          $value = $patientChartCounts[$key] ?? 0;
          $height = max(4, min(100, $value * 18));
      ?><div class="chart-bar" style="height:<?= (int)$height ?>%"><b><?= number_format($value) ?></b><span><?= nurse_h($day->format('D')) ?></span></div><?php endfor; ?>
    </div></div>
  </article>
  <article class="panel">
    <div class="panel-header"><div><h2>Task Completion</h2><span class="muted">Tasks created in the last seven days</span></div></div>
    <div class="panel-body"><div class="chart-bars" role="img" aria-label="<?= $taskPercent ?> percent of recent tasks completed">
      <div class="chart-bar" style="height:<?= max(4, $taskPercent) ?>%"><b><?= $taskPercent ?>%</b><span>Completed</span></div>
      <div class="chart-bar" style="height:<?= max(4, 100 - $taskPercent) ?>%;background:linear-gradient(180deg,#f3c879,#d99b26)"><b><?= number_format((int)$taskChart['total'] - (int)$taskChart['completed']) ?></b><span>Remaining</span></div>
    </div></div>
  </article>
</section>
<section class="panel">
  <div class="panel-header"><div><h2>My Reports</h2><span class="muted">Saved reports and review status</span></div><div class="row-actions"><a class="button" href="?export=csv">Export CSV</a><button class="button button-primary" type="button" id="open-report">＋ Create Report</button></div></div>
  <div class="panel-body">
    <form class="toolbar" method="get">
      <label class="search-field"><span aria-hidden="true">⌕</span><input type="search" name="q" value="<?= nurse_h($search) ?>" placeholder="Search reports"></label>
      <select class="select-field" name="status"><?php foreach (array_merge(['All'], $reviewStatuses) as $status): ?><option value="<?= nurse_h($status) ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= nurse_h($status) ?></option><?php endforeach; ?></select>
      <button class="button" type="submit">Filter</button>
    </form>
  </div>
  <div class="table-wrap"><table>
    <thead><tr><th>Report</th><th>Type</th><th>Period</th><th>Created</th><th>Status</th><th>Action</th></tr></thead>
    <tbody>
      <?php if (!$reports): ?><tr><td class="empty-state" colspan="6">No reports match this view.</td></tr>
      <?php else: foreach ($reports as $report):
          $statusClass = strtolower(str_replace(' ', '-', $report['review_status']));
      ?>
        <tr><td><strong><?= nurse_h($report['title']) ?></strong><?php if ($report['notes']): ?><br><span class="muted"><?= nurse_h($report['notes']) ?></span><?php endif; ?></td><td><?= nurse_h($report['report_type']) ?></td><td><?= nurse_h(($report['date_from'] ?? '—') . ' – ' . ($report['date_to'] ?? '—')) ?></td><td><?= nurse_h(date('d M Y', strtotime($report['created_at']))) ?></td><td><span class="pill <?= nurse_h($statusClass) ?>"><?= nurse_h($report['review_status']) ?></span></td><td>
          <form method="post" class="row-actions"><input type="hidden" name="csrf_token" value="<?= nurse_h($csrfToken) ?>"><input type="hidden" name="action" value="review_status"><input type="hidden" name="report_id" value="<?= (int)$report['id'] ?>"><select class="select-field" name="review_status" aria-label="Update report status"><?php foreach ($reviewStatuses as $status): ?><option value="<?= nurse_h($status) ?>" <?= $report['review_status'] === $status ? 'selected' : '' ?>><?= nurse_h($status) ?></option><?php endforeach; ?></select><button class="button button-small" type="submit">Save</button></form>
        </td></tr>
      <?php endforeach; endif; ?>
    </tbody>
  </table></div>
</section>
<div class="modal-backdrop<?= $formAction === 'create' && $error !== '' ? ' open' : '' ?>" id="report-modal"><form class="modal" method="post">
  <h2>Create Report</h2><input type="hidden" name="csrf_token" value="<?= nurse_h($csrfToken) ?>"><input type="hidden" name="action" value="create">
  <div class="form-grid">
    <label class="form-field full">Report title<input type="text" name="title" maxlength="150" value="<?= nurse_h($formValues['title']) ?>" required></label>
    <label class="form-field">Report type<select name="report_type"><?php foreach ($reportTypes as $type): ?><option value="<?= nurse_h($type) ?>" <?= $formValues['report_type'] === $type ? 'selected' : '' ?>><?= nurse_h($type) ?></option><?php endforeach; ?></select></label>
    <label class="form-field">From<input type="date" name="date_from" value="<?= nurse_h($formValues['date_from']) ?>" required></label>
    <label class="form-field">To<input type="date" name="date_to" value="<?= nurse_h($formValues['date_to']) ?>" required></label>
    <label class="form-field full">Notes<input type="text" name="notes" maxlength="255" value="<?= nurse_h($formValues['notes']) ?>" placeholder="Optional summary"></label>
  </div>
  <div class="modal-actions"><button class="button" type="button" data-close>Cancel</button><button class="button button-primary" type="submit">Submit for Review</button></div>
</form></div>
<script>
document.getElementById('open-report').addEventListener('click',()=>document.getElementById('report-modal').classList.add('open'));
document.querySelectorAll('[data-close]').forEach(button=>button.addEventListener('click',()=>button.closest('.modal-backdrop').classList.remove('open')));
</script>
<?php nurse_page_footer(); ?>
