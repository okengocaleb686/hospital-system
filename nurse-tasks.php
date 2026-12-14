<?php
require_once __DIR__ . '/nurse-page-common.php';

$taskStatuses = ['todo', 'in_progress', 'done'];
$priorityOptions = ['High', 'Medium', 'Low'];
$filters = ['All', 'Today', 'In Progress', 'Completed', 'Overdue'];
$filter = is_string($_GET['filter'] ?? null) ? $_GET['filter'] : 'All';
if (!in_array($filter, $filters, true)) {
    $filter = 'All';
}
$search = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
$error = '';
$formAction = '';
$formValues = ['title' => '', 'description' => '', 'priority' => 'Medium', 'due_at' => '', 'patient_id' => ''];
$patientStmt = $pdo->prepare(
    "SELECT DISTINCT p.id, p.full_name
     FROM patients p
     JOIN admissions adm ON adm.patient_id = p.id AND adm.status = 'admitted'
     WHERE adm.attending_staff_id = ?
     ORDER BY p.full_name"
);
$patientStmt->execute([$nurseStaffId]);
$patientOptions = $patientStmt->fetchAll();
$assignedPatientIds = array_fill_keys(array_map(static function ($patient) {
    return (int)$patient['id'];
}, $patientOptions), true);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $formAction = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (!nurse_valid_csrf()) {
        http_response_code(400);
        $error = 'Your form session expired. Reload the page and try again.';
    } elseif ($formAction === 'create') {
        $title = is_string($_POST['title'] ?? null) ? trim($_POST['title']) : '';
        $description = is_string($_POST['description'] ?? null) ? trim($_POST['description']) : '';
        $priority = is_string($_POST['priority'] ?? null) ? $_POST['priority'] : '';
        $patientId = filter_var($_POST['patient_id'] ?? null, FILTER_VALIDATE_INT);
        $dueInput = is_string($_POST['due_at'] ?? null) ? trim($_POST['due_at']) : '';
        $formValues = [
            'title' => $title,
            'description' => $description,
            'priority' => $priority,
            'due_at' => $dueInput,
            'patient_id' => $patientId ? (string)$patientId : ''
        ];
        $dueAt = null;
        $validDue = true;
        if ($dueInput !== '') {
            $dueAt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $dueInput);
            $dateErrors = DateTimeImmutable::getLastErrors();
            $validDue = $dueAt
                && (!$dateErrors || (!$dateErrors['warning_count'] && !$dateErrors['error_count']))
                && $dueAt->format('Y-m-d\TH:i') === $dueInput;
        }
        if ($title === '' || strlen($title) > 180 || strlen($description) > 5000
            || !in_array($priority, $priorityOptions, true) || !$validDue
            || ($patientId && !isset($assignedPatientIds[$patientId]))) {
            $error = 'Check the task title, description, priority, due date, and assigned patient.';
        } else {
            $insert = $pdo->prepare(
                'INSERT INTO nurse_tasks (assigned_to, patient_id, title, description, priority, status, due_at, created_by)
                 VALUES (?, ?, ?, ?, ?, \'todo\', ?, ?)'
            );
            $insert->execute([
                $nurseUserId,
                $patientId ?: null,
                $title,
                $description !== '' ? $description : null,
                $priority,
                $dueAt ? $dueAt->format('Y-m-d H:i:s') : null,
                $nurseUserId
            ]);
            nurse_set_flash('Task added to your task board.');
            header('Location: nurse-tasks.php');
            exit;
        }
    } elseif ($formAction === 'move') {
        $taskId = filter_var($_POST['task_id'] ?? null, FILTER_VALIDATE_INT);
        $nextStatus = is_string($_POST['status'] ?? null) ? $_POST['status'] : '';
        if (!$taskId || !in_array($nextStatus, $taskStatuses, true)) {
            $error = 'Choose a valid task and status.';
        } else {
            $update = $pdo->prepare('UPDATE nurse_tasks SET status = ? WHERE id = ? AND assigned_to = ?');
            $update->execute([$nextStatus, $taskId, $nurseUserId]);
            if ($update->rowCount() !== 1) {
                $error = 'The task was not found or has not changed.';
                http_response_code(404);
            } else {
                nurse_set_flash('Task status updated.');
                header('Location: nurse-tasks.php');
                exit;
            }
        }
    }
}

$statsStmt = $pdo->prepare(
    'SELECT COUNT(*) AS all_count,
            SUM(DATE(due_at) = CURDATE() AND status <> \'done\') AS today_count,
            SUM(status = \'in_progress\') AS progress_count,
            SUM(status = \'done\') AS done_count,
            SUM(due_at < NOW() AND status <> \'done\') AS overdue_count
     FROM nurse_tasks WHERE assigned_to = ?'
);
$statsStmt->execute([$nurseUserId]);
$stats = $statsStmt->fetch() ?: [];
$where = 'WHERE t.assigned_to = ?';
$params = [$nurseUserId];
if ($filter === 'Today') {
    $where .= ' AND DATE(t.due_at) = CURDATE() AND t.status <> \'done\'';
} elseif ($filter === 'In Progress') {
    $where .= ' AND t.status = \'in_progress\'';
} elseif ($filter === 'Completed') {
    $where .= ' AND t.status = \'done\'';
} elseif ($filter === 'Overdue') {
    $where .= ' AND t.due_at < NOW() AND t.status <> \'done\'';
}
if ($search !== '') {
    $where .= ' AND (t.title LIKE ? OR t.description LIKE ? OR p.full_name LIKE ?)';
    array_push($params, '%' . $search . '%', '%' . $search . '%', '%' . $search . '%');
}
$taskStmt = $pdo->prepare(
    "SELECT t.*, p.full_name AS patient_name
     FROM nurse_tasks t
     LEFT JOIN patients p ON p.id = t.patient_id
     $where
     ORDER BY FIELD(t.status, 'todo', 'in_progress', 'done'),
              CASE t.priority WHEN 'High' THEN 1 WHEN 'Medium' THEN 2 ELSE 3 END,
              t.due_at IS NULL, t.due_at, t.id DESC
     LIMIT 250"
);
$taskStmt->execute($params);
$tasks = $taskStmt->fetchAll();
$tasksByStatus = ['todo' => [], 'in_progress' => [], 'done' => []];
foreach ($tasks as $task) {
    $tasksByStatus[$task['status']][] = $task;
}

nurse_page_header('Tasks', 'tasks');
?>
<section class="stats-grid" aria-label="Task summary">
  <article class="stat-card"><span class="stat-icon">☷</span><div class="stat-copy"><span>Today's Tasks</span><strong><?= number_format((int)($stats['today_count'] ?? 0)) ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon amber">◷</span><div class="stat-copy"><span>In Progress</span><strong><?= number_format((int)($stats['progress_count'] ?? 0)) ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon green">✓</span><div class="stat-copy"><span>Completed</span><strong><?= number_format((int)($stats['done_count'] ?? 0)) ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon red">!</span><div class="stat-copy"><span>Overdue</span><strong><?= number_format((int)($stats['overdue_count'] ?? 0)) ?></strong></div></article>
</section>
<?php if ($error !== ''): ?><div class="flash error" role="alert"><?= nurse_h($error) ?></div><?php endif; ?>
<section class="panel">
  <div class="panel-header"><div><h2>My Task Board</h2><span class="muted">Plan and track your nursing work</span></div><button class="button button-primary" type="button" id="open-task">＋ Add Task</button></div>
  <div class="panel-body">
    <form class="toolbar" method="get">
      <label class="search-field"><span aria-hidden="true">⌕</span><input type="search" name="q" value="<?= nurse_h($search) ?>" placeholder="Search tasks or patients"></label>
      <input type="hidden" name="filter" value="<?= nurse_h($filter) ?>">
      <button class="button" type="submit">Search</button>
    </form>
    <nav class="filter-tabs" aria-label="Filter tasks">
      <?php foreach ($filters as $tab): ?>
        <a class="filter-tab<?= $filter === $tab ? ' active' : '' ?>" href="?<?= http_build_query(['filter' => $tab, 'q' => $search]) ?>"><?= nurse_h($tab) ?><?php if ($tab === 'All'): ?><span class="count"><?= number_format((int)($stats['all_count'] ?? 0)) ?></span><?php endif; ?></a>
      <?php endforeach; ?>
    </nav>
  </div>
</section>
<?php if (!$tasks): ?>
  <section class="panel"><div class="empty-state">No tasks match this view. Add a task to get started.</div></section>
<?php else: ?>
  <section class="kanban-grid" aria-label="Tasks by status">
    <?php foreach (['todo' => 'To Do', 'in_progress' => 'In Progress', 'done' => 'Completed'] as $status => $label): ?>
      <div class="kanban-column">
        <h3><?= nurse_h($label) ?><span class="muted"><?= count($tasksByStatus[$status]) ?></span></h3>
        <?php foreach ($tasksByStatus[$status] as $task):
            $nextStatus = $status === 'todo' ? 'in_progress' : ($status === 'in_progress' ? 'done' : 'todo');
            $nextLabel = $status === 'todo' ? 'Start task' : ($status === 'in_progress' ? 'Mark complete' : 'Reopen');
        ?>
          <article class="task-card">
            <div class="row-actions"><span class="pill <?= nurse_h(strtolower($task['priority'])) ?>"><?= nurse_h($task['priority']) ?></span><?php if ($task['due_at'] && strtotime($task['due_at']) < time() && $status !== 'done'): ?><span class="pill missed">Overdue</span><?php endif; ?></div>
            <h4><?= nurse_h($task['title']) ?></h4>
            <?php if ($task['description']): ?><p><?= nl2br(nurse_h($task['description'])) ?></p><?php endif; ?>
            <div class="task-meta"><span><?= nurse_h($task['patient_name'] ?? 'General task') ?></span><span><?= $task['due_at'] ? nurse_h(date('d M, h:i A', strtotime($task['due_at']))) : 'No due date' ?></span></div>
            <form class="task-form" method="post" style="margin-top:10px"><input type="hidden" name="csrf_token" value="<?= nurse_h($csrfToken) ?>"><input type="hidden" name="action" value="move"><input type="hidden" name="task_id" value="<?= (int)$task['id'] ?>"><button class="button button-small" name="status" value="<?= nurse_h($nextStatus) ?>"><?= nurse_h($nextLabel) ?></button></form>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endforeach; ?>
  </section>
<?php endif; ?>
<div class="modal-backdrop<?= $formAction === 'create' && $error !== '' ? ' open' : '' ?>" id="task-modal"><form class="modal" method="post">
  <h2>Add Task</h2><input type="hidden" name="csrf_token" value="<?= nurse_h($csrfToken) ?>"><input type="hidden" name="action" value="create">
  <div class="form-grid">
    <label class="form-field full">Task title<input type="text" name="title" maxlength="180" value="<?= nurse_h($formValues['title']) ?>" required></label>
    <label class="form-field">Priority<select name="priority"><?php foreach ($priorityOptions as $priority): ?><option value="<?= nurse_h($priority) ?>" <?= $formValues['priority'] === $priority ? 'selected' : '' ?>><?= nurse_h($priority) ?></option><?php endforeach; ?></select></label>
    <label class="form-field">Due date and time<input type="datetime-local" name="due_at" value="<?= nurse_h($formValues['due_at']) ?>"></label>
    <label class="form-field full">Patient (optional)<select name="patient_id"><option value="">General task</option><?php foreach ($patientOptions as $patient): ?><option value="<?= (int)$patient['id'] ?>" <?= $formValues['patient_id'] === (string)$patient['id'] ? 'selected' : '' ?>><?= nurse_h($patient['full_name']) ?></option><?php endforeach; ?></select></label>
    <label class="form-field full">Description<textarea name="description" maxlength="5000"><?= nurse_h($formValues['description']) ?></textarea></label>
  </div>
  <div class="modal-actions"><button class="button" type="button" data-close>Cancel</button><button class="button button-primary" type="submit">Save Task</button></div>
</form></div>
<script>
document.getElementById('open-task').addEventListener('click',()=>document.getElementById('task-modal').classList.add('open'));
document.querySelectorAll('[data-close]').forEach(button=>button.addEventListener('click',()=>button.closest('.modal-backdrop').classList.remove('open')));
</script>
<?php nurse_page_footer(); ?>
