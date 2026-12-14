<?php
require_once __DIR__ . '/staff-page-common.php';

$reportTypes = ['Patient Summary', 'Appointment Summary', 'Task Summary', 'Shift Summary', 'Incident'];
$statuses = ['All', 'Pending Review', 'Under Review', 'Completed'];
$statusFilter = is_string($_GET['status'] ?? null) ? $_GET['status'] : 'All';
if (!in_array($statusFilter, $statuses, true)) {
    $statusFilter = 'All';
}
$search = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');

if (($_GET['export'] ?? '') === 'csv') {
    $exportStmt = $pdo->prepare(
        'SELECT id, title, report_type, date_from, date_to, notes, review_status, created_at
         FROM reports WHERE created_by = ? ORDER BY created_at DESC, id DESC'
    );
    $exportStmt->execute([$staffUserId]);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="staff-reports-' . date('Y-m-d') . '.csv"');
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
$formValues = ['title' => '', 'report_type' => 'Shift Summary', 'date_from' => date('Y-m-d'), 'date_to' => date('Y-m-d'), 'notes' => ''];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $formAction = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (!staff_valid_csrf()) {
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
        $validFrom = $from && (!$fromErrors || (!$fromErrors['warning_count'] && !$fromErrors['error_count'])) && $from->format('Y-m-d') === $dateFrom;
        $validTo = $to && (!$toErrors || (!$toErrors['warning_count'] && !$toErrors['error_count'])) && $to->format('Y-m-d') === $dateTo;
        if ($title === '' || strlen($title) > 150 || !in_array($type, $reportTypes, true)
            || !$validFrom || !$validTo || $from > $to || strlen($notes) > 255) {
            $error = 'Check the title, report type, date range, and notes length.';
        } else {
            $insert = $pdo->prepare(
                "INSERT INTO reports (title, report_type, date_from, date_to, notes, created_by, review_status)
                 VALUES (?, ?, ?, ?, NULLIF(?, ''), ?, 'Pending Review')"
            );
            $insert->execute([$title, $type, $dateFrom, $dateTo, $notes, $staffUserId]);
            staff_set_flash('Report submitted for review.');
            header('Location: staff-reports.php');
            exit;
        }
    }
}

$reportStatsStmt = $pdo->prepare(
    "SELECT COUNT(*) AS all_count,
            SUM(created_at >= DATE_SUB(CURRENT_DATE, INTERVAL 7 DAY)) AS week_count,
            SUM(review_status = 'Pending Review') AS pending_count,
            SUM(review_status = 'Completed') AS completed_count
     FROM reports WHERE created_by = ?"
);
$reportStatsStmt->execute([$staffUserId]);
$reportStats = $reportStatsStmt->fetch() ?: [];
$scopeSql = staff_patient_scope_sql();
$admissionChartStmt = $pdo->prepare(
    "SELECT DATE(adm.admitted_at) AS report_day, COUNT(*) AS total
     FROM admissions adm JOIN patients p ON p.id = adm.patient_id
     WHERE adm.admitted_at >= DATE_SUB(CURRENT_DATE, INTERVAL 6 DAY)
       AND (adm.attending_staff_id = ? OR EXISTS (
          SELECT 1 FROM staff dept_staff
          WHERE dept_staff.id = adm.attending_staff_id AND dept_staff.department_id = ?
       ) OR p.created_by = ?)
     GROUP BY DATE(adm.admitted_at)"
);
$admissionChartStmt->execute([$staffId, $staffDepartmentId, $staffUserId]);
$admissionCounts = [];
foreach ($admissionChartStmt->fetchAll() as $row) {
    $admissionCounts[$row['report_day']] = (int)$row['total'];
}
$taskChartStmt = $pdo->prepare(
    "SELECT COUNT(*) AS total, SUM(status = 'done') AS completed
     FROM nurse_tasks WHERE assigned_to = ? AND created_at >= DATE_SUB(CURRENT_DATE, INTERVAL 6 DAY)"
);
$taskChartStmt->execute([$staffUserId]);
$taskChart = $taskChartStmt->fetch() ?: ['total' => 0, 'completed' => 0];
$taskPercent = (int)$taskChart['total'] > 0 ? (int)round(((int)$taskChart['completed'] / (int)$taskChart['total']) * 100) : 0;
$where = 'WHERE created_by = ?';
$params = [$staffUserId];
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

staff_page_header('Reports', 'reports');
?>
<section class="stats-grid" aria-label="Report summary">
  <article class="stat-card"><span class="stat-icon purple">▤</span><div class="stat-copy"><span>Total Reports</span><strong><?= number_format((int)($reportStats['all_count'] ?? 0)) ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon green">▦</span><div class="stat-copy"><span>This Week</span><strong><?= number_format((int)($reportStats['week_count'] ?? 0)) ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon amber">◷</span><div class="stat-copy"><span>Pending Review</span><strong><?= number_format((int)($reportStats['pending_count'] ?? 0)) ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon green">✓</span><div class="stat-copy"><span>Completed</span><strong><?= number_format((int)($reportStats['completed_count'] ?? 0)) ?></strong></div></article>
</section>
<?php if ($error !== ''): ?><div class="flash error" role="alert"><?= staff_h($error) ?></div><?php endif; ?>
<section class="report-grid">
  <article class="panel"><div class="panel-header"><div><h2>Patient Admissions</h2><span class="muted">Admissions in the last seven days</span></div></div><div class="panel-body"><div style="height:180px;display:flex;align-items:flex-end;justify-content:space-around;gap:8px">
    <?php for ($offset = 6; $offset >= 0; $offset--): $day = new DateTimeImmutable('-' . $offset . ' days'); $key = $day->format('Y-m-d'); $value = $admissionCounts[$key] ?? 0; $height = max(6, min(100, $value * 18)); ?><div title="<?= staff_h($day->format('d M') . ': ' . $value) ?>" style="height:<?= (int)$height ?>%;width:9%;min-height:12px;border-radius:5px 5px 0 0;background:#3984dc;position:relative"><span style="position:absolute;bottom:-20px;left:50%;transform:translateX(-50%);font-size:10px"><?= staff_h($day->format('D')) ?></span></div><?php endfor; ?>
  </div></div></article>
  <article class="panel"><div class="panel-header"><div><h2>Task Completion</h2><span class="muted"><?= $taskPercent ?>% of recent assigned tasks completed</span></div></div><div class="panel-body"><div style="height:180px;display:flex;align-items:center;justify-content:center"><div style="width:132px;height:132px;border-radius:50%;display:grid;place-items:center;background:conic-gradient(#2874d6 <?= $taskPercent ?>%,#e8edf4 <?= $taskPercent ?>% 100%)"><div style="width:88px;height:88px;border-radius:50%;display:grid;place-items:center;align-content:center;background:var(--surface)"><strong><?= $taskPercent ?>%</strong><span class="muted">Complete</span></div></div></div></div></article>
</section>
<section class="panel"><div class="panel-header"><div><h2>My Reports</h2><span class="muted">Reports created by your account</span></div><div class="row-actions"><a class="button" href="?export=csv">Export CSV</a><button class="button button-primary" type="button" id="open-report">＋ Create Report</button></div></div>
  <form class="toolbar" method="get"><label class="search-field"><input type="search" name="q" value="<?= staff_h($search) ?>" placeholder="Search reports"></label><select name="status"><?php foreach ($statuses as $status): ?><option value="<?= staff_h($status) ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= staff_h($status) ?></option><?php endforeach; ?></select><button class="button" type="submit">Filter</button></form>
  <div class="table-wrap"><table><thead><tr><th>Report</th><th>Type</th><th>Period</th><th>Created</th><th>Status</th></tr></thead><tbody>
    <?php if (!$reports): ?><tr><td class="empty-state" colspan="5">No reports match this view.</td></tr><?php else: foreach ($reports as $report): $statusClass = strtolower(str_replace(' ', '-', $report['review_status'])); ?><tr><td><strong><?= staff_h($report['title']) ?></strong><?php if ($report['notes']): ?><br><span class="muted"><?= staff_h($report['notes']) ?></span><?php endif; ?></td><td><?= staff_h($report['report_type']) ?></td><td><?= staff_h(($report['date_from'] ?: '—') . ' – ' . ($report['date_to'] ?: '—')) ?></td><td><?= staff_h(date('d M Y', strtotime($report['created_at']))) ?></td><td><span class="pill <?= staff_h($statusClass) ?>"><?= staff_h($report['review_status']) ?></span></td></tr><?php endforeach; endif; ?>
  </tbody></table></div>
</section>
<div class="modal-backdrop<?= $formAction === 'create' && $error !== '' ? ' open' : '' ?>" id="report-modal"><form class="modal" method="post">
  <h2>Create Report</h2><input type="hidden" name="csrf_token" value="<?= staff_h($staffCsrfToken) ?>"><input type="hidden" name="action" value="create">
  <div class="form-grid"><label class="form-field full">Title<input name="title" maxlength="150" value="<?= staff_h($formValues['title']) ?>" required></label><label class="form-field">Report type<select name="report_type"><?php foreach ($reportTypes as $type): ?><option value="<?= staff_h($type) ?>" <?= $formValues['report_type'] === $type ? 'selected' : '' ?>><?= staff_h($type) ?></option><?php endforeach; ?></select></label><label class="form-field">From<input type="date" name="date_from" value="<?= staff_h($formValues['date_from']) ?>" required></label><label class="form-field">To<input type="date" name="date_to" value="<?= staff_h($formValues['date_to']) ?>" required></label><label class="form-field full">Notes<input name="notes" maxlength="255" value="<?= staff_h($formValues['notes']) ?>"></label></div>
  <div class="modal-actions"><button class="button" type="button" data-close>Cancel</button><button class="button button-primary" type="submit">Submit for Review</button></div>
</form></div>
<script>document.getElementById('open-report').addEventListener('click',()=>document.getElementById('report-modal').classList.add('open'));document.querySelectorAll('[data-close]').forEach(button=>button.addEventListener('click',()=>button.closest('.modal-backdrop').classList.remove('open')));</script>
<?php staff_page_footer(); ?>
