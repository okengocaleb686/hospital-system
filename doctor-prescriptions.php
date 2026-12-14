<?php
session_start();
require_once __DIR__.'/db.php';
if(!isset($_SESSION['user_id'])||($_SESSION['user_role']??'')!=='doctor'){header('Location:index.html');exit;}
$doctorName=$_SESSION['user_name']??'Doctor';
$initials=strtoupper(substr(preg_replace('/[^A-Za-z]/','',$doctorName),0,2))?:'DR';
$search=trim($_GET['q']??'');$filter=trim($_GET['status']??'All');
$valid=['All','active','renewal','completed','cancelled'];
if(!in_array($filter,$valid,true))$filter='All';
$message=$_SESSION['doctor_prescriptions_flash']??'';
unset($_SESSION['doctor_prescriptions_flash']);
$doctorUserId=(int)$_SESSION['user_id'];
$doctorStaffStmt=$pdo->prepare('SELECT id FROM staff WHERE user_id=?');
$doctorStaffStmt->execute([$doctorUserId]);
$doctorId=(int)$doctorStaffStmt->fetchColumn();
if($doctorId<1)throw new RuntimeException('Your doctor staff profile is not configured.');
if(empty($_SESSION['doctor_prescriptions_csrf']))$_SESSION['doctor_prescriptions_csrf']=bin2hex(random_bytes(32));
$csrfToken=$_SESSION['doctor_prescriptions_csrf'];
$prescriptionFormOpen=false;
$prescriptionFormValues=['patient_id'=>'','medication'=>'','dosage'=>'','instructions'=>''];
if($_SERVER['REQUEST_METHOD']==='POST'){
 $token=$_POST['csrf_token']??'';
 if(!is_string($token)||!hash_equals($csrfToken,$token)){http_response_code(400);$message='Your session expired. Reload the page and try again.';}
 else{
  $id=(int)($_POST['id']??0);$action=trim($_POST['action']??'');
  if($action==='renew'&&$id>0){
   $pdo->beginTransaction();
   $stmt=$pdo->prepare("INSERT INTO prescriptions (patient_id,prescriber_id,appointment_id,medication,dosage,instructions,notes,prescribed_at,status) SELECT patient_id,prescriber_id,appointment_id,medication,dosage,instructions,notes,CURRENT_TIMESTAMP,'active' FROM prescriptions WHERE id=? AND prescriber_id=? AND status='active' AND prescribed_at < DATE_SUB(CURDATE(), INTERVAL 20 DAY)");
   $stmt->execute([$id,$doctorId]);
   if($stmt->rowCount()>0){
    $archiveStmt=$pdo->prepare("UPDATE prescriptions SET status='completed' WHERE id=? AND prescriber_id=? AND status='active'");
    $archiveStmt->execute([$id,$doctorId]);
    if($archiveStmt->rowCount()!==1){$pdo->rollBack();throw new RuntimeException('Could not archive the renewed prescription.');}
    $pdo->commit();
    $_SESSION['doctor_prescriptions_flash']='Renewed prescription added to the record.';
    header('Location: doctor-prescriptions.php?status='.urlencode($filter).'&q='.urlencode($search));exit;
   }
   $pdo->rollBack();$message='This prescription is not eligible for renewal.';
  }elseif($action==='create'){
   $prescriptionFormOpen=true;
   foreach($prescriptionFormValues as $field=>$value)$prescriptionFormValues[$field]=is_string($_POST[$field]??null)?trim($_POST[$field]):$value;
   $patientId=filter_var($prescriptionFormValues['patient_id'],FILTER_VALIDATE_INT);$medication=$prescriptionFormValues['medication'];$dosage=$prescriptionFormValues['dosage'];$instructions=$prescriptionFormValues['instructions'];
   $patientStmt=$pdo->prepare('SELECT id FROM patients WHERE id=?');$patientStmt->execute([is_int($patientId)?$patientId:0]);$validPatient=$patientStmt->fetchColumn();
   if(is_int($patientId)&&$patientId>0&&$validPatient&&$medication!==''&&strlen($medication)<=150&&strlen($dosage)<=120&&strlen($instructions)<=10000){
     $stmt=$pdo->prepare("INSERT INTO prescriptions(patient_id,prescriber_id,medication,dosage,instructions,notes,status) VALUES(?,?,?,?,?,NULL,'active')");
     $stmt->execute([$patientId,$doctorId,$medication,$dosage!==''?$dosage:null,$instructions!==''?$instructions:null]);
    $_SESSION['doctor_prescriptions_flash']='New prescription created successfully.';
    header('Location: doctor-prescriptions.php');
    exit;
   }else{$message='Select a valid patient, enter a medication, and check the field lengths.';}
  }else{$message='Unsupported prescription action.';}
 }
}
$where="WHERE pr.prescriber_id=?";$params=[$doctorId];$join=" LEFT JOIN patients p ON p.id = pr.patient_id";
if($search!==''){$where.=" AND (p.full_name LIKE ? OR pr.medication LIKE ? OR pr.dosage LIKE ? OR pr.instructions LIKE ? OR pr.notes LIKE ?)";for($i=0;$i<5;$i++)$params[]="%$search%";}
$filterCountStmt=$pdo->prepare(
 "SELECT COUNT(*) AS all_count,
         SUM(CASE WHEN pr.status='active' THEN 1 ELSE 0 END) AS active_count,
         SUM(CASE WHEN pr.status='active' AND pr.prescribed_at < DATE_SUB(CURDATE(),INTERVAL 20 DAY) THEN 1 ELSE 0 END) AS renewal_count,
         SUM(CASE WHEN pr.status='completed' THEN 1 ELSE 0 END) AS completed_count,
         SUM(CASE WHEN pr.status='cancelled' THEN 1 ELSE 0 END) AS cancelled_count
  FROM prescriptions pr".$join." ".$where
);
$filterCountStmt->execute($params);$filterCountRow=$filterCountStmt->fetch();
$filterCounts=[
 'All'=>(int)$filterCountRow['all_count'],
 'active'=>(int)$filterCountRow['active_count'],
 'renewal'=>(int)$filterCountRow['renewal_count'],
 'completed'=>(int)$filterCountRow['completed_count'],
 'cancelled'=>(int)$filterCountRow['cancelled_count']
];
if($filter==='active')$where.=" AND pr.status='active'";
elseif($filter==='renewal')$where.=" AND pr.status='active' AND pr.prescribed_at < DATE_SUB(CURDATE(),INTERVAL 20 DAY)";
elseif($filter==='completed')$where.=" AND pr.status='completed'";
elseif($filter==='cancelled')$where.=" AND pr.status='cancelled'";
$stmt=$pdo->prepare("SELECT pr.*, COALESCE(NULLIF(p.full_name,''),CONCAT('Patient #',pr.patient_id)) AS patient_name, COALESCE(NULLIF(pr.medication,''),NULLIF(pr.notes,''),'Medication not specified') AS medication FROM prescriptions pr$join $where ORDER BY pr.prescribed_at DESC,pr.id DESC");$stmt->execute($params);$rows=$stmt->fetchAll();
$countStmt=$pdo->prepare('SELECT COUNT(*) FROM prescriptions WHERE prescriber_id=? AND status=?');
$countStmt->execute([$doctorId,'active']);$active=(int)$countStmt->fetchColumn();
$countStmt=$pdo->prepare('SELECT COUNT(*) FROM prescriptions WHERE prescriber_id=? AND DATE(prescribed_at)=CURDATE()');
$countStmt->execute([$doctorId]);$today=(int)$countStmt->fetchColumn();
$countStmt=$pdo->prepare("SELECT COUNT(*) FROM prescriptions WHERE prescriber_id=? AND status='active' AND prescribed_at < DATE_SUB(CURDATE(),INTERVAL 20 DAY)");
$countStmt->execute([$doctorId]);$renewal=(int)$countStmt->fetchColumn();
$countStmt=$pdo->prepare('SELECT COUNT(*) FROM prescriptions WHERE prescriber_id=? AND status=?');
$countStmt->execute([$doctorId,'completed']);$completed=(int)$countStmt->fetchColumn();
$patients=$pdo->query("SELECT id,full_name FROM patients ORDER BY full_name")->fetchAll();
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Prescriptions | HMS Hospital</title><link rel="stylesheet" href="doctor-pages.css"></head>
<body><div class="app-shell"><aside class="sidebar" id="sidebar"><a class="brand" href="doctor dashboard.php"><span class="brand-mark">+</span><span><span class="brand-name">HMS</span><span class="brand-caption">Hospital Management System</span></span></a><div class="profile"><div class="avatar"><?=htmlspecialchars($initials)?></div><h2><?=htmlspecialchars($doctorName)?></h2><p>Consultant Physician</p><span class="online">● Online</span></div><nav><ul class="nav-list"><li><a class="nav-link" href="doctor dashboard.php">Dashboard</a></li><li><a class="nav-link" href="doctor-patients.php">My Patients</a></li><li><a class="nav-link" href="doctor-appointments.php">Appointments</a></li><li><a class="nav-link" href="doctor-schedule.php">Schedule</a></li><li><a class="nav-link active" href="doctor-prescriptions.php" aria-current="page">Prescriptions</a></li><li><a class="nav-link" href="doctor-lab-results.php">Lab Results</a></li><li><a class="nav-link" href="doctor-reports.php">Reports</a></li><li><a class="nav-link" href="messages.php">Messages</a></li></ul></nav><div class="sidebar-bottom"><div class="sidebar-divider"></div><a class="nav-link" href="logout.php">Logout</a></div></aside><button class="sidebar-backdrop" id="sidebar-backdrop"></button>
<main class="main"><header class="topbar"><button class="top-button menu-toggle" id="menu-toggle">☰</button><div><h1>PRESCRIPTIONS</h1><p>Welcome back, Dr. <?=htmlspecialchars($doctorName)?> 👋</p></div><div class="top-actions"><span class="top-date"><?=date('j M Y | h:i A')?></span></div></header>
<?php if($message):?><div class="flash"><?=htmlspecialchars($message)?></div><?php endif;?>
<form class="toolbar" method="get"><label class="search"><svg viewBox="0 0 24 24" fill="none"><circle cx="11" cy="11" r="7" stroke="currentColor" stroke-width="2"/><path d="m20 20-4-4" stroke="currentColor" stroke-width="2"/></svg><input name="q" value="<?=htmlspecialchars($search)?>" placeholder="Search prescriptions by patient, medication, or ID..."></label></form>
<section class="dashboard-card-grid" aria-label="Prescription summary">
<article class="dashboard-card"><span class="dashboard-card-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M8 5a4 4 0 0 0-5.7 5.7l10 10A4 4 0 0 0 18 15L8 5Zm-4 5 5.7-5.7M14 5h7m-3.5-3.5v7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="dashboard-card-copy"><h2>Active Prescriptions</h2><div class="dashboard-card-value"><?=number_format($active)?></div><a class="dashboard-card-link" href="doctor-prescriptions.php">View prescriptions</a></div></article>
<article class="dashboard-card"><span class="dashboard-card-icon tone-blue"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18m-9 5h6m-2-2 2 2-2 2" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="dashboard-card-copy"><h2>Issued Today</h2><div class="dashboard-card-value"><?=number_format($today)?></div><a class="dashboard-card-link" href="doctor-prescriptions.php">View prescriptions</a></div></article>
<article class="dashboard-card"><span class="dashboard-card-icon tone-amber"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="M12 7v5l3 2" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="dashboard-card-copy"><h2>Review Due (20+ days)</h2><div class="dashboard-card-value"><?=number_format($renewal)?></div><a class="dashboard-card-link" href="doctor-prescriptions.php">Review prescriptions</a></div></article>
<article class="dashboard-card"><span class="dashboard-card-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="m8 12 2.5 2.5L16 9" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="dashboard-card-copy"><h2>Completed</h2><div class="dashboard-card-value"><?=number_format($completed)?></div><a class="dashboard-card-link" href="doctor-prescriptions.php">View prescriptions</a></div></article>
</section>
<div class="patient-filter-bar prescription-filter-bar"><span class="filter-heading">Filter prescriptions</span><nav class="patient-filters" aria-label="Filter prescriptions by status"><?php foreach($valid as $tab){$label=$tab==='renewal'?'Review Due':($tab==='All'?'All':ucfirst($tab));?><a class="patient-filter <?=$filter===$tab?'active':''?>" href="?status=<?=urlencode($tab)?>&q=<?=urlencode($search)?>" <?=$filter===$tab?'aria-current="page"':''?>><span><?=htmlspecialchars($label)?></span><span class="filter-count"><?=number_format($filterCounts[$tab])?></span></a><?php } ?></nav><button class="button button-primary new-prescription-button" type="button" id="new-rx">＋ New Prescription</button></div>
<section class="panel"><div class="panel-header"><h2>Prescriptions</h2></div><div class="table-wrap"><table><thead><tr><th>#</th><th>Patient</th><th>Medication</th><th>Dosage</th><th>Instructions</th><th>Status</th><th>Actions</th></tr></thead><tbody><?php if(!$rows):?><tr><td colspan="7" class="empty">No prescriptions found.</td></tr><?php else:foreach($rows as $i=>$row):$status=$row['status'];$class=$status==='active'?'completed':($status==='cancelled'?'critical':'pending');$canRenew=$status==='active'&&strtotime($row['prescribed_at'])<strtotime('-20 days');?><tr><td><?=$i+1?>.</td><td><div class="patient-cell"><span class="avatar-small"><?=strtoupper(substr($row['patient_name'],0,1))?></span><?=htmlspecialchars($row['patient_name'])?></div></td><td><?=htmlspecialchars($row['medication'])?></td><td><?=htmlspecialchars($row['dosage']?:'—')?></td><td title="<?=htmlspecialchars($row['instructions']??'',ENT_QUOTES,'UTF-8')?>"><?=htmlspecialchars(mb_strimwidth($row['instructions']??'',0,70,'…','UTF-8')?:'—')?></td><td><span class="pill <?=$class?>"><?=ucfirst($status)?></span></td><td><?php if($canRenew):?><form method="post" style="display:inline"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrfToken)?>"><input type="hidden" name="action" value="renew"><input type="hidden" name="id" value="<?=(int)$row['id']?>"><button class="button">Renew</button></form><?php else:?>—<?php endif;?></td></tr><?php endforeach;endif;?></tbody></table></div></section><footer class="footer">© <?=date('Y')?> Hospital Management System. All rights reserved.</footer></main></div>
<div class="modal-backdrop <?=$prescriptionFormOpen?'open':''?>" id="modal"><form class="modal" method="post"><h2>New Prescription</h2><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrfToken)?>"><input type="hidden" name="action" value="create"><div class="form-grid"><label>Patient<select name="patient_id" required><option value="">Select patient</option><?php foreach($patients as $p):?><option value="<?=(int)$p['id']?>" <?=$prescriptionFormValues['patient_id']===(string)$p['id']?'selected':''?>><?=htmlspecialchars($p['full_name'])?></option><?php endforeach;?></select></label><label>Medication<input name="medication" maxlength="150" value="<?=htmlspecialchars($prescriptionFormValues['medication'],ENT_QUOTES,'UTF-8')?>" required></label><label>Dosage / duration<input name="dosage" maxlength="120" value="<?=htmlspecialchars($prescriptionFormValues['dosage'],ENT_QUOTES,'UTF-8')?>"></label><label>Instructions<textarea class="textarea" name="instructions" maxlength="10000"><?=htmlspecialchars($prescriptionFormValues['instructions'],ENT_QUOTES,'UTF-8')?></textarea></label></div><div class="modal-actions"><button class="button" type="button" id="close-modal">Cancel</button><button class="button button-primary" type="submit">Create prescription</button></div></form></div>
<script>const sidebar=document.getElementById('sidebar'),backdrop=document.getElementById('sidebar-backdrop');document.getElementById('menu-toggle').onclick=()=>{sidebar.classList.add('open');backdrop.classList.add('open')};backdrop.onclick=()=>{sidebar.classList.remove('open');backdrop.classList.remove('open')};const modal=document.getElementById('modal');document.getElementById('new-rx').onclick=()=>modal.classList.add('open');document.getElementById('close-modal').onclick=()=>modal.classList.remove('open')</script></body></html>
