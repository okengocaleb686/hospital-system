<?php
require_once __DIR__ . '/staff-page-common.php';

$statuses = ['todo', 'in_progress', 'done'];
$priorities = ['High', 'Medium', 'Low'];
$filters = ['All', 'Today', 'In Progress', 'Completed', 'Overdue', 'Priority High'];
$filter = is_string($_GET['filter'] ?? null) ? $_GET['filter'] : 'All';
if (!in_array($filter, $filters, true)) {
    $filter = 'All';
}
$search = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
$error = '';
$formAction = '';
$formValues = ['title' => '', 'description' => '', 'priority' => 'Medium', 'due_at' => '', 'patient_id' => ''];

$patientStmt = $pdo->prepare(
    'SELECT p.id, p.full_name FROM patients p
     WHERE ' . staff_patient_scope_sql() . '
     ORDER BY p.full_name'
);
$patientStmt->execute(staff_patient_scope_params());
$patientOptions = $patientStmt->fetchAll();
$patientIds = array_fill_keys(array_map(static function ($patient) {
    return (int)$patient['id'];
}, $patientOptions), true);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $formAction = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (!staff_valid_csrf()) {
        http_response_code(400);
        $error = 'Your form session expired. Reload the page and try again.';
    } elseif ($formAction === 'create') {
        $title = is_string($_POST['title'] ?? null) ? trim($_POST['title']) : '';
        $description = is_string($_POST['description'] ?? null) ? trim($_POST['description']) : '';
        $priority = is_string($_POST['priority'] ?? null) ? $_POST['priority'] : '';
        $patientId = filter_var($_POST['patient_id'] ?? null, FILTER_VALIDATE_INT);
        $dueInput = is_string($_POST['due_at'] ?? null) ? trim($_POST['due_at']) : '';
        $dueAt = null;
        $validDue = true;
        if ($dueInput !== '') {
            $dueAt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $dueInput);
            $dateErrors = DateTimeImmutable::getLastErrors();
            $validDue = $dueAt
                && (!$dateErrors || (!$dateErrors['warning_count'] && !$dateErrors['error_count']))
                && $dueAt->format('Y-m-d\TH:i') === $dueInput;
        }
        $formValues = ['title' => $title, 'description' => $description, 'priority' => $priority, 'due_at' => $dueInput, 'patient_id' => $patientId ? (string)$patientId : ''];
        if ($title === '' || strlen($title) > 180 || strlen($description) > 5000
            || !in_array($priority, $priorities, true) || !$validDue
            || ($patientId && !isset($patientIds[$patientId]))) {
            $error = 'Check the title, description, priority, due date, and patient.';
        } else {
            $insert = $pdo->prepare(
                'INSERT INTO nurse_tasks (assigned_to, patient_id, title, description, priority, status, due_at, created_by)
                 VALUES (?, ?, ?, ?, ?, \'todo\', ?, ?)'
            );
            $insert->execute([$staffUserId, $patientId ?: null, $title, $description !== '' ? $description : null, $priority, $dueAt ? $dueAt->format('Y-m-d H:i:s') : null, $staffUserId]);
            staff_set_flash('Task added to your task board.');
            header('Location: staff-tasks.php');
            exit;
        }
    } elseif ($formAction === 'move') {
        $taskId = filter_var($_POST['task_id'] ?? null, FILTER_VALIDATE_INT);
        $nextStatus = is_string($_POST['status'] ?? null) ? $_POST['status'] : '';
        if (!$taskId || !in_array($nextStatus, $statuses, true)) {
            $error = 'Choose a valid task and status.';
        } else {
            $update = $pdo->prepare('UPDATE nurse_tasks SET status = ? WHERE id = ? AND assigned_to = ?');
            $update->execute([$nextStatus, $taskId, $staffUserId]);
            if ($update->rowCount() === 0) {
                $check = $pdo->prepare('SELECT id FROM nurse_tasks WHERE id = ? AND assigned_to = ?');
                $check->execute([$taskId, $staffUserId]);
                if (!$check->fetchColumn()) {
                    http_response_code(404);
                    $error = 'The task was not found in your task list.';
                }
            }
            if ($error === '') {
                staff_set_flash('Task status updated.');
                header('Location: staff-tasks.php');
                exit;
            }
        }
    }
}

$statsStmt = $pdo->prepare(
    "SELECT COUNT(*) AS all_count,
            SUM(DATE(due_at) = CURDATE() AND status <> 'done') AS today_count,
            SUM(status = 'in_progress') AS progress_count,
            SUM(status = 'done') AS done_count,
            SUM(due_at < NOW() AND status <> 'done') AS overdue_count
     FROM nurse_tasks WHERE assigned_to = ?"
);
$statsStmt->execute([$staffUserId]);
$stats = $statsStmt->fetch() ?: [];
$where = 'WHERE t.assigned_to = ?';
$params = [$staffUserId];
if ($filter === 'Today') {
    $where .= ' AND DATE(t.due_at) = CURDATE() AND t.status <> \'done\'';
} elseif ($filter === 'In Progress') {
    $where .= ' AND t.status = \'in_progress\'';
} elseif ($filter === 'Completed') {
    $where .= ' AND t.status = \'done\'';
} elseif ($filter === 'Overdue') {
    $where .= ' AND t.due_at < NOW() AND t.status <> \'done\'';
} elseif ($filter === 'Priority High') {
    $where .= ' AND t.priority = \'High\'';
}
if ($search !== '') {
    $where .= ' AND (t.title LIKE ? OR t.description LIKE ? OR p.full_name LIKE ?)';
    array_push($params, '%' . $search . '%', '%' . $search . '%', '%' . $search . '%');
}
$taskStmt = $pdo->prepare(
    "SELECT t.*, p.full_name AS patient_name, adm.room_id FROM nurse_tasks t
     LEFT JOIN patients p ON p.id = t.patient_id
     LEFT JOIN admissions adm ON adm.patient_id = p.id AND adm.status = 'admitted'
     $where
     ORDER BY FIELD(t.status, 'todo', 'in_progress', 'done'),
              CASE t.priority WHEN 'High' THEN 1 WHEN 'Medium' THEN 2 ELSE 3 END,
              t.due_at IS NULL, t.due_at, t.id DESC
     LIMIT 250"
);
$taskStmt->execute($params);
$tasks = $taskStmt->fetchAll();
$totalTasks = (int)($stats['all_count'] ?? 0);
$completedTasks = (int)($stats['done_count'] ?? 0);
$completionPercent = $totalTasks > 0 ? (int)round($completedTasks / $totalTasks * 100) : 0;

staff_page_header('My Tasks - Staff Dashboard', 'tasks');
?>
<form class="task-search task-search-top" method="get" role="search">
  <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="11" cy="11" r="6" stroke="currentColor" stroke-width="2"/><path d="m16 16 4 4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
  <input type="search" name="q" value="<?= staff_h($search) ?>" placeholder="Search tasks..." aria-label="Search tasks">
  <input type="hidden" name="filter" value="<?= staff_h($filter) ?>">
  <button class="button button-small" type="submit">Search</button>
</form>
<section class="task-stats" aria-label="Task summary">
  <article class="task-stat-card"><span class="task-stat-icon blue" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M8 6h12M8 12h12M8 18h12M4 6h.01M4 12h.01M4 18h.01" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg></span><div><span>My Tasks</span><strong><?= number_format($totalTasks) ?></strong></div></article>
  <article class="task-stat-card"><span class="task-stat-icon green" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="m5 12 4 4L19 6" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div><span>Completed</span><strong><?= number_format($completedTasks) ?></strong></div></article>
  <article class="task-stat-card"><span class="task-stat-icon amber" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="M12 7v5l3 2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div><span>In Progress</span><strong><?= number_format((int)($stats['progress_count'] ?? 0)) ?></strong></div></article>
  <article class="task-stat-card"><span class="task-stat-icon red" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M12 3 22 21H2L12 3Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M12 9v5m0 3h.01" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div><span>Overdue</span><strong><?= number_format((int)($stats['overdue_count'] ?? 0)) ?></strong></div></article>
</section>
<?php if ($error !== ''): ?><div class="flash error" role="alert"><?= staff_h($error) ?></div><?php endif; ?>
<nav class="task-filter-bar" aria-label="Filter tasks">
  <div class="task-filter-tabs">
    <?php foreach ($filters as $tab): ?><a class="filter-tab<?= $filter === $tab ? ' active' : '' ?>" href="?<?= http_build_query(['filter' => $tab, 'q' => $search]) ?>"><?= staff_h($tab) ?></a><?php endforeach; ?>
    <button class="button button-primary task-add-button" type="button" id="open-task">＋ Add New Task</button>
  </div>
</nav>
<section class="panel task-table-panel" aria-labelledby="task-progress-heading">
  <div class="task-progress-heading">
    <h2 id="task-progress-heading">Task Progress</h2>
    <strong><?= $completionPercent ?>% completed</strong>
  </div>
  <div class="task-progress-track" role="progressbar" aria-label="Task completion" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $completionPercent ?>"><span style="width: <?= $completionPercent ?>%"></span></div>
  <div class="table-wrap">
    <table class="task-table">
      <thead><tr><th scope="col">#</th><th scope="col">Task</th><th scope="col">Patient</th><th scope="col">Priority</th><th scope="col">Due Time</th><th scope="col">Status</th><th scope="col">Action</th></tr></thead>
      <tbody>
        <?php if (!$tasks): ?>
          <tr><td class="empty-state" colspan="7">No tasks match this view. Add a task to get started.</td></tr>
        <?php else: foreach ($tasks as $index => $task):
          $status = $task['status'];
          $nextStatus = $status === 'todo' ? 'in_progress' : ($status === 'in_progress' ? 'done' : 'todo');
          $actionLabel = $status === 'todo' ? 'Start' : ($status === 'in_progress' ? 'Complete' : 'Reopen');
          $statusLabel = $status === 'todo' ? 'Pending' : ($status === 'in_progress' ? 'In Progress' : 'Completed');
          $priorityClass = strtolower($task['priority']);
          $overdue = $task['due_at'] && strtotime($task['due_at']) < time() && $status !== 'done';
          $patientName = $task['patient_name'] ?: '—';
        ?>
          <tr>
            <td class="task-row-number"><?= $index + 1 ?>.</td>
            <td><strong class="task-row-title"><?= staff_h($task['title']) ?></strong><?php if (!empty($task['description'])): ?><span class="task-row-description"><?= staff_h($task['description']) ?></span><?php endif; ?></td>
            <td><?= staff_h($patientName) ?><?php if ($task['room_id']): ?><span class="task-room">Room <?= staff_h($task['room_id']) ?></span><?php endif; ?></td>
            <td><span class="task-priority <?= staff_h($priorityClass) ?>"><?= staff_h($task['priority']) ?></span></td>
            <td><?= $task['due_at'] ? staff_h(date('h:i A', strtotime($task['due_at']))) : '—' ?><?php if ($overdue): ?><span class="task-overdue-label">Overdue</span><?php endif; ?></td>
            <td><span class="task-status <?= staff_h($status) ?>"><?= staff_h($statusLabel) ?></span></td>
            <td><form method="post" class="task-action-form"><input type="hidden" name="csrf_token" value="<?= staff_h($staffCsrfToken) ?>"><input type="hidden" name="action" value="move"><input type="hidden" name="task_id" value="<?= (int)$task['id'] ?>"><button class="button button-small<?= $status === 'in_progress' ? ' button-primary' : '' ?>" name="status" value="<?= staff_h($nextStatus) ?>"><?= staff_h($actionLabel) ?></button></form></td>
          </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</section>
<div class="modal-backdrop<?= $formAction === 'create' && $error !== '' ? ' open' : '' ?>" id="task-modal"><form class="modal" method="post">
  <h2>Add Task</h2><input type="hidden" name="csrf_token" value="<?= staff_h($staffCsrfToken) ?>"><input type="hidden" name="action" value="create">
  <div class="form-grid"><label class="form-field full">Task title<input name="title" maxlength="180" value="<?= staff_h($formValues['title']) ?>" required></label>
    <label class="form-field">Priority<select name="priority"><?php foreach ($priorities as $priority): ?><option value="<?= staff_h($priority) ?>" <?= $formValues['priority'] === $priority ? 'selected' : '' ?>><?= staff_h($priority) ?></option><?php endforeach; ?></select></label>
    <label class="form-field">Due date and time<input type="datetime-local" name="due_at" value="<?= staff_h($formValues['due_at']) ?>"></label>
    <label class="form-field full">Patient (optional)<select name="patient_id"><option value="">General task</option><?php foreach ($patientOptions as $patient): ?><option value="<?= (int)$patient['id'] ?>" <?= $formValues['patient_id'] === (string)$patient['id'] ? 'selected' : '' ?>><?= staff_h($patient['full_name']) ?></option><?php endforeach; ?></select></label>
    <label class="form-field full">Description<textarea name="description" maxlength="5000"><?= staff_h($formValues['description']) ?></textarea></label>
  </div><div class="modal-actions"><button class="button" type="button" data-close>Cancel</button><button class="button button-primary" type="submit">Save Task</button></div>
</form></div>
<script>document.getElementById('open-task').addEventListener('click',()=>document.getElementById('task-modal').classList.add('open'));document.querySelectorAll('[data-close]').forEach(button=>button.addEventListener('click',()=>button.closest('.modal-backdrop').classList.remove('open')));</script>
<?php staff_page_footer(); ?>
