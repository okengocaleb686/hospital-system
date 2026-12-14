<?php
session_start();
require_once __DIR__ . '/db.php';
if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'doctor') {
    header('Location: index.html');
    exit;
}
$doctorName = $_SESSION['user_name'] ?? 'Doctor';
$initials = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $doctorName), 0, 2)) ?: 'DR';
$search = trim($_GET['q'] ?? '');
$filter = trim($_GET['status'] ?? 'All');
$validFilters = ['All','Pending','Normal','Abnormal','Critical','Completed'];
if (!in_array($filter,$validFilters,true)) $filter='All';
$validStatuses=['Pending','In Progress','Completed','Cancelled'];
$validPriorities=['Normal','Urgent'];
$testTypes=['Blood Test','Urine Test','X-Ray','MRI','Malaria Test','Other'];
foreach($pdo->query("SELECT DISTINCT test_type FROM laboratory_tests WHERE test_type<>'' ORDER BY test_type")->fetchAll(PDO::FETCH_COLUMN) as $existingType){
    if(!in_array($existingType,$testTypes,true))$testTypes[]=$existingType;
}
$patientOptions=$pdo->query('SELECT id,full_name FROM patients ORDER BY full_name')->fetchAll();
if(empty($_SESSION['doctor_lab_results_csrf']))$_SESSION['doctor_lab_results_csrf']=bin2hex(random_bytes(32));
$csrfToken=$_SESSION['doctor_lab_results_csrf'];
$message=$_SESSION['doctor_lab_results_flash']??'';
unset($_SESSION['doctor_lab_results_flash']);
if($_SERVER['REQUEST_METHOD']==='POST'){
    $token=$_POST['csrf_token']??'';
    $action=is_string($_POST['action']??null)?$_POST['action']:'';
    if(!is_string($token)||!hash_equals($csrfToken,$token)){
        http_response_code(400);
        $message='Your session expired. Reload the page and try again.';
    }elseif($action==='create_test'){
        $patientId=is_string($_POST['patient_id']??null)?filter_var($_POST['patient_id'],FILTER_VALIDATE_INT):false;
        $testType=is_string($_POST['test_type']??null)?trim($_POST['test_type']):'';
        $testDate=is_string($_POST['test_date']??null)?trim($_POST['test_date']):'';
        $priority=is_string($_POST['priority']??null)?trim($_POST['priority']):'';
        $status=is_string($_POST['status']??null)?trim($_POST['status']):'';
        $result=is_string($_POST['result']??null)?trim($_POST['result']):'';
        $validTestDate=DateTimeImmutable::createFromFormat('!Y-m-d',$testDate);
        $dateErrors=DateTimeImmutable::getLastErrors();
        $testDateValid=$validTestDate&&(!$dateErrors||(!$dateErrors['warning_count']&&!$dateErrors['error_count']))
            &&$validTestDate->format('Y-m-d')===$testDate;
        if(!is_int($patientId)||$patientId<1||!in_array($testType,$testTypes,true)||!$testDateValid
            ||!in_array($priority,$validPriorities,true)||!in_array($status,$validStatuses,true)||strlen($result)>10000){
            $message='Check the patient, test details, date, priority, and status.';
        }else{
            $patientStmt=$pdo->prepare('SELECT full_name FROM patients WHERE id=?');
            $patientStmt->execute([$patientId]);
            $patientName=$patientStmt->fetchColumn();
            if($patientName===false){
                $message='The selected patient is no longer available.';
            }else{
                $stmt=$pdo->prepare(
                    "INSERT INTO laboratory_tests (patient_id,patient_name,doctor_name,test_type,test_date,priority,status,result,created_by)
                     VALUES (?,?,?,?,?,?,?,?,?)"
                );
                $stmt->execute([$patientId,$patientName,$doctorName,$testType,$testDate,$priority,$status,$result!==''?$result:null,(int)$_SESSION['user_id']]);
                $_SESSION['doctor_lab_results_flash']='Lab result added successfully.';
                header('Location: doctor-lab-results.php?status=All');
                exit;
            }
        }
    }elseif($action==='save_result'){
        $id=filter_var($_POST['id']??'',FILTER_VALIDATE_INT);
        $status=is_string($_POST['status']??null)?trim($_POST['status']):'';
        $result=is_string($_POST['result']??null)?trim($_POST['result']):'';
        if(!is_int($id)||$id<1||!in_array($status,$validStatuses,true)||strlen($result)>10000){
            $message='Check the result status and findings.';
        }else{
            $existsStmt=$pdo->prepare('SELECT id FROM laboratory_tests WHERE id=? AND doctor_name=?');
            $existsStmt->execute([$id,$doctorName]);
            if(!$existsStmt->fetchColumn()){
                $message='Lab result was not found or is no longer available.';
            }else{
                $stmt=$pdo->prepare("UPDATE laboratory_tests SET status=?, result=NULLIF(?, ''), updated_at=CURRENT_TIMESTAMP WHERE id=? AND doctor_name=?");
                $stmt->execute([$status,$result,$id,$doctorName]);
                $_SESSION['doctor_lab_results_flash']='Lab result updated successfully.';
                header('Location: doctor-lab-results.php?status='.urlencode($filter).'&q='.urlencode($search));
                exit;
            }
        }
    }else{
        $message='Unsupported lab result action.';
    }
}
$baseWhere="WHERE doctor_name=?";
$baseParams=[$doctorName];
if($search!==''){$baseWhere.=" AND (patient_name LIKE ? OR test_type LIKE ? OR CAST(id AS CHAR) LIKE ?)";$baseParams[]="%$search%";$baseParams[]="%$search%";$baseParams[]="%$search%";}
$criticalCondition="(LOWER(COALESCE(result,'')) LIKE '%critical%' OR LOWER(COALESCE(result,'')) LIKE '%high%')";
$abnormalCondition="(LOWER(COALESCE(result,'')) LIKE '%abnormal%' OR LOWER(COALESCE(result,'')) LIKE '%low%')";
$normalCondition="(result IS NULL OR (LOWER(result) LIKE '%normal%' AND LOWER(result) NOT LIKE '%abnormal%'))";
$filterCountStmt=$pdo->prepare(
 "SELECT COUNT(*) AS all_count,
         SUM(CASE WHEN status='Pending' THEN 1 ELSE 0 END) AS pending_count,
         SUM(CASE WHEN status='Completed' AND ".$normalCondition." THEN 1 ELSE 0 END) AS normal_count,
         SUM(CASE WHEN status='Completed' AND ".$abnormalCondition." AND NOT ".$criticalCondition." THEN 1 ELSE 0 END) AS abnormal_count,
         SUM(CASE WHEN status='Completed' AND ".$criticalCondition." THEN 1 ELSE 0 END) AS critical_count,
         SUM(CASE WHEN status='Completed' THEN 1 ELSE 0 END) AS completed_count
  FROM laboratory_tests ".$baseWhere
);
$filterCountStmt->execute($baseParams);$filterCountRow=$filterCountStmt->fetch();
$filterCounts=[
 'All'=>(int)$filterCountRow['all_count'],
 'Pending'=>(int)$filterCountRow['pending_count'],
 'Normal'=>(int)$filterCountRow['normal_count'],
 'Abnormal'=>(int)$filterCountRow['abnormal_count'],
 'Critical'=>(int)$filterCountRow['critical_count'],
 'Completed'=>(int)$filterCountRow['completed_count']
];
$where=$baseWhere;$params=$baseParams;
if($filter==='Pending'){$where.=" AND status='Pending'";}
elseif(in_array($filter,['Normal','Abnormal','Critical'],true)){$where.=" AND status='Completed'";$resultFilter=strtolower($filter);}
elseif($filter==='Completed'){$where.=" AND status='Completed'";}
$stmt=$pdo->prepare("SELECT * FROM laboratory_tests $where ORDER BY test_date DESC,id DESC");
$stmt->execute($params);$rows=$stmt->fetchAll();
if(isset($resultFilter)){ $rows=array_values(array_filter($rows,function($row)use($resultFilter){$result=strtolower((string)$row['result']);$critical=str_contains($result,'critical')||str_contains($result,'high');$abnormal=str_contains($result,'abnormal')||str_contains($result,'low');if($resultFilter==='critical')return $critical;if($resultFilter==='abnormal')return $abnormal&&!$critical;return $row['result']===null||(str_contains($result,'normal')&&!str_contains($result,'abnormal'));}));}
$totalStmt=$pdo->prepare("SELECT COUNT(*) FROM laboratory_tests WHERE doctor_name=?");$totalStmt->execute([$doctorName]);$total=(int)$totalStmt->fetchColumn();
$pending=(int)$pdo->query("SELECT COUNT(*) FROM laboratory_tests WHERE doctor_name=".($pdo->quote($doctorName))." AND status IN ('Pending','In Progress')")->fetchColumn();
$critical=(int)$pdo->query("SELECT COUNT(*) FROM laboratory_tests WHERE doctor_name=".($pdo->quote($doctorName))." AND LOWER(COALESCE(result,'')) LIKE '%critical%'")->fetchColumn();
$completedToday=(int)$pdo->query("SELECT COUNT(*) FROM laboratory_tests WHERE doctor_name=".($pdo->quote($doctorName))." AND status='Completed' AND test_date=CURDATE()")->fetchColumn();
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Lab Results | HMS Hospital</title><link rel="stylesheet" href="doctor-pages.css"></head>
<body><div class="app-shell"><aside class="sidebar" id="sidebar"><a class="brand" href="doctor dashboard.php"><span class="brand-mark">+</span><span><span class="brand-name">HMS</span><span class="brand-caption">Hospital Management System</span></span></a><div class="profile"><div class="avatar"><?= htmlspecialchars($initials) ?></div><h2><?= htmlspecialchars($doctorName) ?></h2><p>Consultant Physician</p><span class="online">● Online</span></div><nav><ul class="nav-list"><li><a class="nav-link" href="doctor dashboard.php">Dashboard</a></li><li><a class="nav-link" href="doctor-patients.php">My Patients</a></li><li><a class="nav-link" href="doctor-appointments.php">Appointments</a></li><li><a class="nav-link" href="doctor-schedule.php">Schedule</a></li><li><a class="nav-link" href="doctor-prescriptions.php">Prescriptions</a></li><li><a class="nav-link active" href="doctor-lab-results.php" aria-current="page">Lab Results</a></li><li><a class="nav-link" href="doctor-reports.php">Reports</a></li><li><a class="nav-link" href="messages.php">Messages</a></li></ul></nav><div class="sidebar-bottom"><div class="sidebar-divider"></div><a class="nav-link" href="logout.php">Logout</a></div></aside><button class="sidebar-backdrop" id="sidebar-backdrop"></button>
<main class="main"><header class="topbar"><button class="top-button menu-toggle" id="menu-toggle">☰</button><div><h1>LAB RESULTS</h1><p>Welcome back, Dr. <?= htmlspecialchars($doctorName) ?> 👋</p></div><div class="top-actions"><span class="top-date"><?= date('j M Y | h:i A') ?></span></div></header>
<?php if($message):?><div class="flash"><?=htmlspecialchars($message)?></div><?php endif;?>
<form class="toolbar" method="get"><label class="search"><svg viewBox="0 0 24 24" fill="none"><circle cx="11" cy="11" r="7" stroke="currentColor" stroke-width="2"/><path d="m20 20-4-4" stroke="currentColor" stroke-width="2"/></svg><input name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search lab results by patient, test, or ID..."></label></form>
<section class="dashboard-card-grid" aria-label="Lab results summary">
<article class="dashboard-card"><span class="dashboard-card-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 3h6m-5 0v7l-5 9a1.5 1.5 0 0 0 1.3 2h11.4a1.5 1.5 0 0 0 1.3-2l-5-9V3m-7 12h12" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="dashboard-card-copy"><h2>Total Tests</h2><div class="dashboard-card-value"><?=number_format($total)?></div><a class="dashboard-card-link" href="doctor-lab-results.php">View results</a></div></article>
<article class="dashboard-card"><span class="dashboard-card-icon tone-amber"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="M12 7v5l3 2" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="dashboard-card-copy"><h2>Pending</h2><div class="dashboard-card-value"><?=number_format($pending)?></div><a class="dashboard-card-link" href="doctor-lab-results.php">Review results</a></div></article>
<article class="dashboard-card"><span class="dashboard-card-icon tone-red"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3 22 20H2L12 3Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M12 9v5m0 3h.01" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="dashboard-card-copy"><h2>Critical</h2><div class="dashboard-card-value"><?=number_format($critical)?></div><a class="dashboard-card-link" href="doctor-lab-results.php">Review results</a></div></article>
<article class="dashboard-card"><span class="dashboard-card-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18m-12 5 2 2 4-4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="dashboard-card-copy"><h2>Completed Today</h2><div class="dashboard-card-value"><?=number_format($completedToday)?></div><a class="dashboard-card-link" href="doctor-lab-results.php">View results</a></div></article>
</section>
<div class="patient-filter-bar"><span class="filter-heading">Filter lab results</span><nav class="patient-filters" aria-label="Filter lab results by status"><?php foreach($validFilters as $tab):?><a class="patient-filter <?= strtolower($tab) ?> <?= $filter===$tab?'active':'' ?>" href="?status=<?=urlencode($tab)?>&q=<?=urlencode($search)?>" <?=$filter===$tab?'aria-current="page"':''?>><span><?=htmlspecialchars($tab)?></span><span class="filter-count"><?=number_format($filterCounts[$tab])?></span></a><?php endforeach;?></nav></div>
<section class="panel"><div class="panel-header"><h2>Lab Results</h2><button class="button button-primary" type="button" id="add-lab-result">＋ Add Lab Result</button></div><div class="table-wrap"><table><thead><tr><th>#</th><th>Patient</th><th>Test Type</th><th>Date</th><th>Result Value</th><th>Actions</th></tr></thead><tbody><?php if(!$rows):?><tr><td colspan="6" class="empty">No lab results found.</td></tr><?php else:foreach($rows as $index=>$row):$text=strtolower((string)$row['result']);$cls=str_contains($text,'critical')?'lab-critical':(str_contains($text,'abnormal')||str_contains($text,'low')||str_contains($text,'high')?'lab-abnormal':'lab-normal');$statusClass=strtolower(str_replace(' ','-',$row['status']));?><tr><td><?= $index+1 ?>.</td><td><div class="patient-cell"><span class="avatar-small"><?= strtoupper(substr($row['patient_name'],0,1)) ?></span><?= htmlspecialchars($row['patient_name']) ?></div></td><td><?= htmlspecialchars($row['test_type']) ?></td><td><?= date('d M Y',strtotime($row['test_date'])) ?></td><td><?php if($row['status']==='Completed'):?><span class="pill <?=$cls?>"><?= htmlspecialchars($row['result'] ?: 'Completed') ?></span><?php else:?><span class="pill lab-pending"><?= htmlspecialchars($row['status']) ?></span><?php endif;?></td><td><button class="button" type="button" onclick='openLab(<?= (int)$row['id'] ?>,<?= json_encode($row['status']) ?>,<?= json_encode($row['result'] ?: '') ?>)'>View / Update</button></td></tr><?php endforeach;endif;?></tbody></table></div></section><footer class="footer">© <?=date('Y')?> Hospital Management System. All rights reserved.</footer></main></div>
<div class="modal-backdrop" id="add-modal"><form class="modal" method="post"><h2>Add Lab Result</h2><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrfToken,ENT_QUOTES,'UTF-8')?>"><input type="hidden" name="action" value="create_test"><div class="form-grid"><label>Patient<select name="patient_id" required><option value="">Select a patient</option><?php foreach($patientOptions as $patient):?><option value="<?=(int)$patient['id']?>"><?=htmlspecialchars($patient['full_name'])?></option><?php endforeach;?></select></label><label>Test type<select name="test_type" required><?php foreach($testTypes as $testType):?><option value="<?=htmlspecialchars($testType,ENT_QUOTES,'UTF-8')?>"><?=htmlspecialchars($testType)?></option><?php endforeach;?></select></label><label>Test date<input type="date" name="test_date" value="<?=date('Y-m-d')?>" required></label><label>Priority<select name="priority" required><?php foreach($validPriorities as $priority):?><option value="<?=htmlspecialchars($priority)?>"><?=htmlspecialchars($priority)?></option><?php endforeach;?></select></label><label>Status<select name="status" required><?php foreach($validStatuses as $status):?><option value="<?=htmlspecialchars($status)?>" <?=$status==='Pending'?'selected':''?>><?=htmlspecialchars($status)?></option><?php endforeach;?></select></label><label class="full">Result / findings<textarea class="textarea" name="result" maxlength="10000" placeholder="Add findings or leave blank until results are available"></textarea></label></div><div class="modal-actions"><button class="button" type="button" id="close-add-modal">Cancel</button><button class="button button-primary" type="submit">Save Lab Result</button></div></form></div>
<div class="modal-backdrop" id="update-modal"><form class="modal" method="post"><h2>Update Lab Result</h2><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrfToken,ENT_QUOTES,'UTF-8')?>"><input type="hidden" name="action" value="save_result"><input type="hidden" name="id" id="lab-id"><div class="form-grid"><label>Status<select name="status" id="lab-status"><option>Pending</option><option>In Progress</option><option>Completed</option><option>Cancelled</option></select></label><label class="full">Result / findings<textarea class="textarea" name="result" id="lab-result" maxlength="10000"></textarea></label></div><div class="modal-actions"><button class="button" type="button" id="close-modal">Cancel</button><button class="button button-primary" type="submit">Save result</button></div></form></div>
<script>const sidebar=document.getElementById('sidebar'),backdrop=document.getElementById('sidebar-backdrop');document.getElementById('menu-toggle').onclick=()=>{sidebar.classList.add('open');backdrop.classList.add('open')};backdrop.onclick=()=>{sidebar.classList.remove('open');backdrop.classList.remove('open')};const addModal=document.getElementById('add-modal'),updateModal=document.getElementById('update-modal');document.getElementById('add-lab-result').onclick=()=>addModal.classList.add('open');document.getElementById('close-add-modal').onclick=()=>addModal.classList.remove('open');function openLab(id,status,result){document.getElementById('lab-id').value=id;document.getElementById('lab-status').value=status;document.getElementById('lab-result').value=result;updateModal.classList.add('open')}document.getElementById('close-modal').onclick=()=>updateModal.classList.remove('open')</script></body></html>
