<?php
session_start();
require_once __DIR__ . '/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'patient') {
    header('Location: index.html');
    exit;
}

$patientName = $_SESSION['user_name'] ?? 'Patient';
$patientUserId = (int)$_SESSION['user_id'];

// Get patient ID from patients table
$patientStmt = $pdo->prepare('SELECT id FROM patients WHERE user_id = ?');
$patientStmt->execute([$patientUserId]);
$patientId = (int)$patientStmt->fetchColumn();

$patientInitials = '';
$nameParts = explode(' ', $patientName);
if (count($nameParts) >= 2) {
    $patientInitials = strtoupper($nameParts[0][0] . $nameParts[1][0]);
} else {
    $patientInitials = strtoupper(substr($patientName, 0, 2));
}

// ==================== DATABASE QUERIES ====================

// 1. MY SCHEDULE (TODAY) - Patient's appointments for today
$scheduleStmt = $pdo->prepare(
    'SELECT a.*, d.full_name AS doctor_name, dep.name AS department_name
     FROM appointments a
     LEFT JOIN staff s ON s.id = a.doctor_id
     LEFT JOIN users d ON d.id = s.user_id
     LEFT JOIN departments dep ON dep.id = a.department_id
     WHERE a.patient_id = ?
       AND DATE(a.scheduled_at) = CURDATE()
     ORDER BY a.scheduled_at ASC
     LIMIT 10'
);
$scheduleStmt->execute([$patientId]);
$scheduleRows = $scheduleStmt->fetchAll();

// 2. HEALTH OVERVIEW - Patient's conditions, allergies, blood group, etc.
$healthStmt = $pdo->prepare(
    'SELECT p.*, COUNT(DISTINCT a.id) as total_appointments,
            COUNT(DISTINCT pr.id) as total_prescriptions,
            COUNT(DISTINCT lt.id) as total_lab_results
     FROM patients p
     LEFT JOIN appointments a ON a.patient_id = p.id
     LEFT JOIN prescriptions pr ON pr.patient_id = p.id
     LEFT JOIN laboratory_tests lt ON lt.patient_id = p.id
     WHERE p.id = ?
     GROUP BY p.id'
);
$healthStmt->execute([$patientId]);
$healthOverview = $healthStmt->fetch();

// 3. RECENT VISITS - Patient's recent appointments
$recentVisitsStmt = $pdo->prepare(
    'SELECT a.*, d.full_name AS doctor_name, dep.name AS department_name
     FROM appointments a
     LEFT JOIN staff s ON s.id = a.doctor_id
     LEFT JOIN users d ON d.id = s.user_id
     LEFT JOIN departments dep ON dep.id = a.department_id
     WHERE a.patient_id = ?
     ORDER BY a.scheduled_at DESC
     LIMIT 10'
);
$recentVisitsStmt->execute([$patientId]);
$recentVisits = $recentVisitsStmt->fetchAll();

// 4. MEDICATION SCHEDULE - Active prescriptions for this patient
$prescriptionsStmt = $pdo->prepare(
    'SELECT pr.*, pi.medication_name, pi.dosage, pi.frequency, pi.duration_days
     FROM prescriptions pr
     JOIN prescription_items pi ON pi.prescription_id = pr.id
     WHERE pr.patient_id = ?
       AND pr.status = "active"
     ORDER BY pr.prescribed_at DESC
     LIMIT 10'
);
$prescriptionsStmt->execute([$patientId]);
$prescriptionRows = $prescriptionsStmt->fetchAll();

// 5. UPCOMING MEDICATIONS - Medication reminders (using prescription_items as scheduled meds)
$medsStmt = $pdo->prepare(
    'SELECT pi.*, pr.prescribed_at, pr.status
     FROM prescription_items pi
     JOIN prescriptions pr ON pr.id = pi.prescription_id
     WHERE pr.patient_id = ?
       AND pr.status = "active"
     ORDER BY pi.medication_name
     LIMIT 10'
);
$medsStmt->execute([$patientId]);
$medRows = $medsStmt->fetchAll();

// 6. UPCOMING APPOINTMENTS - Future appointments
$upcomingStmt = $pdo->prepare(
    'SELECT a.*, d.full_name AS doctor_name, dep.name AS department_name
     FROM appointments a
     LEFT JOIN staff s ON s.id = a.doctor_id
     LEFT JOIN users d ON d.id = s.user_id
     LEFT JOIN departments dep ON dep.id = a.department_id
     WHERE a.patient_id = ?
       AND a.scheduled_at > NOW()
     ORDER BY a.scheduled_at ASC
     LIMIT 8'
);
$upcomingStmt->execute([$patientId]);
$upcomingRows = $upcomingStmt->fetchAll();

// 7. RECENT LAB RESULTS - Recent lab results
$labResultsStmt = $pdo->prepare(
    'SELECT lt.*
     FROM laboratory_tests lt
     WHERE lt.patient_id = ?
     ORDER BY lt.test_date DESC
     LIMIT 8'
);
$labResultsStmt->execute([$patientId]);
$labResults = $labResultsStmt->fetchAll();

// 8. BILLING - Invoices for this patient
$billingStmt = $pdo->prepare(
    'SELECT 
        COALESCE(SUM(ii.quantity * ii.unit_price), 0) as total_bills,
        COALESCE((SELECT SUM(p.amount) FROM payments p JOIN invoices inv ON inv.id = p.invoice_id WHERE inv.patient_id = ? AND p.status = "completed"), 0) as total_paid
     FROM invoices i
     LEFT JOIN invoice_items ii ON ii.invoice_id = i.id
     WHERE i.patient_id = ?'
);
$billingStmt->execute([$patientId, $patientId]);
$billing = $billingStmt->fetch();
$totalBills = (float)($billing['total_bills'] ?? 0);
$totalPaid = (float)($billing['total_paid'] ?? 0);
$totalUnpaid = $totalBills - $totalPaid;

// 9. IMPORTANT ALERTS - Notifications for this patient
$alertsStmt = $pdo->prepare(
    'SELECT n.*
     FROM notifications n
     WHERE n.user_id = ?
     ORDER BY n.created_at DESC
     LIMIT 6'
);
$alertsStmt->execute([$patientUserId]);
$alertsRows = $alertsStmt->fetchAll();

// 10. RECENT MESSAGES
$unreadStmt = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE recipient_id = ? AND read_at IS NULL');
$unreadStmt->execute([$patientUserId]);
$unreadMessages = (int)$unreadStmt->fetchColumn();

$messagesStmt = $pdo->prepare(
    'SELECT m.*, s.full_name AS sender_name
     FROM messages m
     JOIN users s ON s.id = m.sender_id
     WHERE m.recipient_id = ?
     ORDER BY m.created_at DESC
     LIMIT 5'
);
$messagesStmt->execute([$patientUserId]);
$messagesRows = $messagesStmt->fetchAll();

// Summary stats for summary cards
$upcomingAppointments = count($upcomingRows);
$activePrescriptions = count($prescriptionRows);
$labResultsCount = count($labResults);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#0b3975">
  <title>Patient Dashboard | HMS Hospital</title>
  <style>
    :root {
      color-scheme: light;
      font-family: Inter, "Segoe UI", Arial, sans-serif;
      color: #17243a;
      background: #f3f6fb;
      font-synthesis: none;
      text-rendering: optimizeLegibility;
      -webkit-font-smoothing: antialiased;
      --blue: #2874d6;
      --muted: #78859a;
      --line: #e8edf4;
      --shadow: 0 3px 12px rgba(30, 55, 88, .055);
    }

    * { box-sizing: border-box; }
    body { min-width: 320px; min-height: 100vh; margin: 0; }
    a { color: inherit; }
    button { font: inherit; }

    .app-shell { min-height: 100vh; display: grid; grid-template-columns: 166px minmax(0, 1fr); }

    .sidebar { position: sticky; top: 0; height: 100vh; display: flex; flex-direction: column; padding: 17px 10px; color: #fff; background: linear-gradient(180deg,#121c40,#0c1737 72%,#101a3c) }
    .brand { display: flex; align-items: center; gap: 7px; padding: 0 4px; color: #fff; text-decoration: none; }
    .brand-mark { width: 37px; height: 40px; display: grid; place-items: center; }
    .brand-mark svg { width: 36px; height: 36px; }
    .brand-name { display: block; font-size: 23px; font-weight: 730; line-height: 1; }
    .brand-caption { display: block; margin-top: 3px; font-size: 8px; white-space: nowrap; }

    .profile { display: flex; align-items: center; gap: 9px; margin: 20px 2px; padding: 0 4px; }
    .avatar { width: 40px; height: 40px; display: grid; place-items: center; border-radius: 50%; color: #fff; background: #e58a42; font-size: 12px; font-weight: 700; }
    .profile h2 { margin: 0 0 3px; font-size: 12px; }
    .profile p { margin: 0; color: #aab8d5; font-size: 10px; }

    .nav-list { display: grid; gap: 3px; margin: 0; padding: 0; list-style: none; }
    .nav-link { min-height: 35px; display: flex; align-items: center; gap: 9px; padding: 0 9px; border-radius: 7px; color: #e0e6f4; font-size: 10px; text-decoration: none; }
    .nav-link svg { width: 17px; height: 17px; flex: 0 0 auto; }
    .nav-link:hover { color: #fff; background: rgba(255,255,255,.09); }
    .nav-link.active { color: #fff; background: #f07830; box-shadow: 0 5px 14px rgba(240,120,48,.22); }
    .sidebar-bottom { margin-top: auto; padding-top: 10px; }
    .sidebar-divider { height: 1px; margin: 0 6px 8px; background: rgba(255,255,255,.17); }

    .main-content { min-width: 0; padding: 13px 17px 7px; }
    .topbar { min-height: 46px; display: flex; align-items: center; justify-content: space-between; gap: 12px; margin: 0 2px 9px; }
    .welcome-copy h1 { margin: 0; color: #17243a; font-size: 16px; font-weight: 740; line-height: 1.25; }
    .welcome-copy p { margin: 4px 0 0; color: #67758b; font-size: 11px; }
    .wave { color: #e9aa31; }
    .topbar-actions { display: flex; align-items: center; gap: 12px; }

    .topbar-button {
      position: relative;
      width: 28px;
      height: 30px;
      display: grid;
      place-items: center;
      padding: 0;
      border: 0;
      border-radius: 6px;
      color: #34445c;
      background: transparent;
      cursor: pointer;
    }
    .topbar-button:hover { color: var(--blue); background: #eaf1fa; }
    .topbar-button svg { width: 18px; height: 18px; }
    .notification-count { position: absolute; top: -1px; right: -2px; width: 14px; height: 14px; display: grid; place-items: center; border: 1px solid #fff; border-radius: 50%; color: #fff; background: #e83f50; font-size: 8px; font-weight: 700; }
    .date-time { color: #49566b; font-size: 9px; white-space: nowrap; }
    .menu-toggle { display: none; }

    .notification-panel { position: absolute; z-index: 30; top: 60px; right: 20px; width: min(300px, calc(100vw - 32px)); padding: 13px; border: 1px solid var(--line); border-radius: 10px; background: #fff; box-shadow: 0 12px 30px rgba(25, 45, 70, .16); }
    .notification-panel[hidden] { display: none; }
    .notification-panel h2 { margin: 0 0 8px; font-size: 13px; }
    .notification-panel p { margin: 0; padding: 8px 0; border-top: 1px solid var(--line); color: #59667b; font-size: 11px; line-height: 1.4; }

    .summary-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 9px; margin-bottom: 10px; }
    .summary-card { min-width: 0; min-height: 79px; display: flex; align-items: flex-start; gap: 8px; padding: 10px 9px; border: 1px solid #edf1f6; border-radius: 9px; background: #fff; box-shadow: var(--shadow); }
    .summary-icon { width: 34px; height: 34px; flex: 0 0 auto; display: grid; place-items: center; border-radius: 50%; }
    .summary-icon svg { width: 18px; height: 18px; }
    .tone-blue { color: #2775cb; background: #e8f1ff; }
    .tone-green { color: #299968; background: #e8f7ef; }
    .tone-purple { color: #7952bd; background: #f1eaff; }
    .tone-orange { color: #d78a1c; background: #fff3df; }
    .tone-red { color: #d94d58; background: #ffeaeb; }
    .summary-info { min-width: 0; flex: 1; }
    .summary-info h2 { margin: 1px 0 2px; color: #4a5669; font-size: 9px; font-weight: 550; line-height: 1.25; }
    .summary-value { color: #18243a; font-size: 20px; font-weight: 750; line-height: 1.1; white-space: nowrap; }
    .summary-value.bill { color: #bb3944; font-size: 14px; }
    .summary-link { display: inline-block; margin-top: 5px; color: #3673b5; font-size: 9px; font-weight: 600; text-decoration: none; }
    .summary-link:hover { text-decoration: underline; }

    .dashboard-grid { display: grid; grid-template-columns: minmax(0, 1.4fr) minmax(0, 1fr); gap: 12px; }
    .left-column { min-width: 0; display: grid; gap: 12px; }
    .right-column { min-width: 0; display: grid; gap: 12px; }
    .split-panels { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 12px; }

    .panel { min-width: 0; padding: 11px; border: 1px solid #edf1f6; border-radius: 9px; background: #fff; box-shadow: var(--shadow); }
    .panel-header { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 8px; }
    .panel-title { display: flex; align-items: center; gap: 6px; min-width: 0; margin: 0; color: #17243a; font-size: 11px; font-weight: 700; }
    .panel-title svg { width: 14px; height: 14px; flex: 0 0 auto; color: #397fc7; }
    .panel-link { flex: 0 0 auto; color: #3376ba; font-size: 9px; font-weight: 600; text-decoration: none; }
    .panel-link:hover { text-decoration: underline; }

    .link-row { margin-top: 10px; padding-top: 8px; border-top: 1px solid #f0f2f6; text-align: right; }
    .link-row a { display: inline-flex; align-items: center; gap: 4px; color: #3376ba; font-size: 9px; font-weight: 600; text-decoration: none; transition: gap .15s ease; }
    .link-row a:hover { gap: 6px; text-decoration: underline; }
    .link-row a svg { width: 12px; height: 12px; }

    .schedule-list { display: grid; }
    .schedule-item { min-height: 42px; display: grid; grid-template-columns: 55px 10px minmax(0, 1fr); align-items: start; gap: 8px; padding: 7px 0; border-bottom: 1px solid #f0f2f6; }
    .schedule-item:last-child { border-bottom: 0; }
    .schedule-time { padding-top: 1px; color: #3376ba; font-size: 9px; font-weight: 700; white-space: nowrap; }
    .timeline { position: relative; height: 100%; display: flex; justify-content: center; }
    .timeline::before { position: absolute; top: 7px; bottom: -7px; width: 1px; background: #dce5ef; content: ""; }
    .schedule-item:last-child .timeline::before { display: none; }
    .timeline-dot { z-index: 1; width: 7px; height: 7px; margin-top: 4px; border: 2px solid #4f91dc; border-radius: 50%; background: #fff; }
    .schedule-name { color: #263248; font-size: 9px; font-weight: 650; line-height: 1.3; }
    .schedule-meta { margin-top: 3px; color: #738096; font-size: 9px; line-height: 1.3; }
    .status-pill { display: inline-block; padding: 2px 7px; border-radius: 999px; font-size: 7px; font-weight: 650; white-space: nowrap; }
    .status-complete { color: #25815e; background: #e8f7ef; }
    .status-upcoming { color: #3272b4; background: #e2f0ff; }
    .status-pending { color: #d99320; background: #fff5e3; }

    .health-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
    .health-item { display: grid; gap: 4px; padding: 8px; border: 1px solid #edf1f6; border-radius: 7px; background: #fafbfd; }
    .health-label { color: #59667a; font-size: 8px; font-weight: 550; text-transform: uppercase; letter-spacing: .3px; }
    .health-value { color: #18243a; font-size: 11px; font-weight: 650; }
    .health-value.condition { color: #c45059; }
    .health-value.allergy { color: #25815e; }
    .health-value.blood { color: #c45059; }

    .table-wrap { width: 100%; overflow-x: auto; }
    table { width: 100%; border-collapse: collapse; text-align: left; }
    th { padding: 5px 4px 8px; color: #758197; font-size: 8px; font-weight: 550; white-space: nowrap; }
    td { padding: 7px 4px; border-top: 1px solid #f0f2f6; color: #364257; font-size: 8px; white-space: nowrap; }
    .visit-cell { display: inline-flex; align-items: center; gap: 6px; font-weight: 600; }
    .visit-initials { width: 20px; height: 20px; display: grid; place-items: center; border-radius: 50%; color: #286cb2; background: #e8f1fb; font-size: 7px; font-weight: 700; }
    .visit-status { display: inline-block; padding: 2px 7px; border-radius: 999px; font-size: 7px; font-weight: 650; }
    .visit-completed { color: #25815e; background: #e8f7ef; }
    .visit-scheduled { color: #3272b4; background: #e2f0ff; }
    .visit-cancelled { color: #b64d56; background: #fee2e2; }

    .medication-list { display: grid; gap: 8px; }
    .medication-item { display: grid; grid-template-columns: 34px minmax(0, 1fr) auto; align-items: center; gap: 8px; padding: 8px; border: 1px solid #edf1f5; border-radius: 7px; background: #fff; }
    .medication-icon { width: 30px; height: 30px; display: grid; place-items: center; border-radius: 50%; color: #21946a; background: #e8f7f0; }
    .medication-icon svg { width: 16px; height: 16px; }
    .medication-copy strong { display: block; color: #344158; font-size: 9px; }
    .medication-copy span { display: block; margin-top: 3px; color: #778499; font-size: 8px; }
    .medication-time { color: #69768a; font-size: 8px; white-space: nowrap; }
    .active-pill { padding: 3px 6px; border-radius: 5px; color: #25805d; background: #e5f5ec; font-size: 8px; }

    .lab-row { min-height: 30px; display: grid; grid-template-columns: minmax(0, 1fr) auto auto; align-items: center; gap: 9px; padding: 6px 1px; border-bottom: 1px solid #f0f1f5; }
    .lab-row:last-child { border-bottom: 0; }
    .lab-name { color: #39465b; font-size: 8px; font-weight: 600; }
    .lab-date { color: #738095; font-size: 8px; white-space: nowrap; }
    .normal-pill { padding: 3px 6px; border-radius: 5px; color: #25805d; background: #e5f5ec; font-size: 8px; }

    .billing-row { min-height: 28px; display: flex; align-items: center; justify-content: space-between; gap: 8px; padding: 5px 1px; border-bottom: 1px solid #f0f2f5; color: #59667a; font-size: 9px; }
    .billing-row strong { color: #344158; font-size: 9px; }
    .billing-row strong.paid { color: #25845f; }
    .billing-row strong.unpaid { color: #c64a53; }
    .pay-button { width: 100%; min-height: 27px; margin-top: 10px; border: 0; border-radius: 5px; color: #fff; background: #1768d3; font-size: 9px; font-weight: 650; cursor: pointer; }
    .pay-button:hover { background: #125aba; }

    .alert-grid { display: grid; gap: 9px; }
    .alert-item { display: grid; grid-template-columns: 28px minmax(0, 1fr); gap: 9px; padding: 8px 0; border-bottom: 1px solid #f0f2f6; }
    .alert-item:last-child { border-bottom: 0; }
    .alert-icon { width: 26px; height: 26px; display: grid; place-items: center; border-radius: 50%; color: #d94048; background: #ffeded; }
    .alert-icon svg { width: 14px; height: 14px; }
    .alert-icon.purple { color: #8251c1; background: #f2eaff; }
    .alert-icon.orange { color: #d78a1c; background: #fff3df; }
    .alert-icon.blue { color: #348bc6; background: #eaf5fb; }
    .alert-item div strong { display: block; color: #364256; font-size: 9px; font-weight: 650; line-height: 1.35; }
    .alert-item div p { margin: 3px 0 0; color: #7b8798; font-size: 8px; line-height: 1.35; }
    .alert-item div small { display: block; margin-top: 3px; color: #8290a1; font-size: 7px; }

    .message-list { display: grid; gap: 8px; }
    .message-item { display: grid; grid-template-columns: 30px minmax(0, 1fr) auto; align-items: center; gap: 8px; padding: 8px 0; border-bottom: 1px solid #f0f2f6; }
    .message-item:last-child { border-bottom: 0; }
    .message-avatar { width: 28px; height: 28px; display: grid; place-items: center; border-radius: 50%; color: #286cb2; background: #e5eff9; font-size: 8px; font-weight: 700; }
    .message-copy { min-width: 0; }
    .message-copy strong { display: block; color: #304056; font-size: 9px; }
    .message-copy span { display: block; margin-top: 3px; color: #7d899a; font-size: 8px; line-height: 1.4; }
    .message-time { color: #8290a1; font-size: 8px; white-space: nowrap; }
    .unread-dot { display: inline-block; width: 6px; height: 6px; margin-left: 6px; border-radius: 50%; background: #2874d6; }

    .appointment-list { display: grid; gap: 8px; }
    .appointment-item { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 8px; padding: 8px 9px; border: 1px solid #edf1f6; border-radius: 7px; background: #fff; }
    .appointment-name { color: #263248; font-size: 9px; font-weight: 650; }
    .appointment-type { display: block; margin-top: 2px; color: #647289; font-size: 8px; }
    .appointment-time { color: #3376ba; font-size: 8px; white-space: nowrap; text-align: right; }

    .quick-actions { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 7px; }
    .quick-action { min-height: 57px; display: flex; align-items: center; justify-content: flex-start; gap: 8px; padding: 8px; border: 1px solid #e8f0fa; border-radius: 7px; color: #2867a7; background: #f1f7ff; font-size: 9px; font-weight: 650; text-align: left; cursor: pointer; transition: background .15s ease, border-color .15s ease; }
    .quick-action:hover { border-color: #b6d1ed; background: #e7f1ff; }
    .quick-action svg { width: 16px; height: 16px; flex: 0 0 auto; }

    .action-message { min-height: 0; margin: 0; color: #3376ba; font-size: 9px; line-height: 1.4; }
    .action-message:not(:empty) { margin-top: 8px; }
    .footer { padding: 10px 0 0; color: #8994a4; font-size: 8px; text-align: center; }
    .sidebar-backdrop { display: none; }

    .empty-state { padding: 16px 8px; text-align: center; color: #78859a; font-size: 9px; }

    @media (max-width: 1100px) {
      .split-panels { grid-template-columns: minmax(0, 1fr); }
    }
    @media (max-width: 900px) {
      .app-shell { grid-template-columns: 185px minmax(0, 1fr); }
      .main-content { padding-right: 12px; padding-left: 12px; }
      .summary-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
      .dashboard-grid { grid-template-columns: minmax(0, 1fr); }
    }
    @media (max-width: 700px) {
      .app-shell { display: block; }
      .sidebar { position: fixed; left: 0; top: 0; width: 245px; transform: translateX(-105%); transition: transform .2s ease; }
      .sidebar.open { transform: translateX(0); }
      .sidebar-backdrop { position: fixed; z-index: 15; inset: 0; display: block; border: 0; background: rgba(12,27,46,.42); }
      .sidebar-backdrop[hidden] { display: none; }
      .main-content { padding: 11px 11px 8px; }
      .topbar { justify-content: flex-start; gap: 8px; }
      .menu-toggle { display: grid; }
      .welcome-copy { flex: 1; min-width: 0; }
      .welcome-copy h1 { font-size: 15px; }
      .welcome-copy p { font-size: 10px; }
      .topbar-actions { gap: 4px; }
      .date-time { display: none; }
      .summary-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 7px; }
      .summary-card { min-height: 88px; gap: 7px; padding: 10px 8px; }
      .summary-icon { width: 35px; height: 35px; }
      .summary-value { font-size: 18px; }
      .summary-link { font-size: 9px; }
      .notification-panel { top: 52px; right: 10px; }
      .quick-actions { grid-template-columns: minmax(0, 1fr); }
    }
    @media (min-width: 701px) and (max-width: 760px) {
      .menu-toggle { display: grid; }
    }
    @media (max-width: 380px) {
      .summary-grid { grid-template-columns: minmax(0, 1fr); }
    }
    @media (prefers-reduced-motion: reduce) { *, *::before, *::after { scroll-behavior: auto !important; transition-duration: .01ms !important; } }
  </style>
  <link rel="stylesheet" href="dashboard-sidebar.css">
  <script src="messages-nav.js" defer></script>
</head>
<body data-user-role="patient">
  <div class="app-shell">
    <aside class="sidebar" id="sidebar" aria-label="Patient navigation">
      <a class="brand" href="#dashboard" aria-label="HMS Hospital patient dashboard">
        <span class="brand-mark" aria-hidden="true"><svg viewBox="0 0 36 36" fill="none"><path d="M18 2 31 6v11c0 8.5-5.3 13.7-13 17C10.3 30.7 5 25.5 5 17V6L18 2Z" fill="currentColor"/><path d="M16 8h4v7h7v4h-7v7h-4v-7H9v-4h7V8Z" fill="#0b3975"/></svg></span>
        <span><span class="brand-name">HMS</span><span class="brand-caption">Hospital Management System</span></span>
      </a>
      <div class="profile" id="profile">
        <div class="avatar" aria-hidden="true"><?= htmlspecialchars($patientInitials) ?></div>
        <div class="profile-copy"><h2><?= htmlspecialchars($patientName) ?></h2><p>Patient</p><span class="online">Online</span></div>
      </div>
      <nav aria-label="Dashboard sections">
        <ul class="nav-list">
          <li><a class="nav-link active" href="#dashboard" aria-current="page"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7h-6v7H4a1 1 0 0 1-1-1V10Z" fill="currentColor"/></svg><span class="nav-label">Dashboard</span></a></li>
          <li><a class="nav-link" href="patient-prescriptions.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M8 4h8a4 4 0 0 1 0 8H8a4 4 0 0 1 0-8Zm0 8h8a4 4 0 0 1 0 8H8a4 4 0 0 1 0-8Z" stroke="currentColor" stroke-width="2"/><path d="m7 17 10-10" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">My Prescriptions</span></a></li>
          <li><a class="nav-link" href="patient-appointments.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">My Appointments</span></a></li>
          <li><a class="nav-link" href="patient-medical-records.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="4" y="5" width="16" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M8 3v4m8-4v4M4 10h16m-11 4h6m-6 4h6" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Medical Records</span></a></li>
          <li><a class="nav-link" href="patient-billing.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="6" width="18" height="14" rx="2" stroke="currentColor" stroke-width="2"/><path d="M3 10h18m-9 4h4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Bills &amp; Payments</span></a></li>
          <li><a class="nav-link" href="patient-lab-results.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 3h6m-5 0v7l-6 10a1 1 0 0 0 1 1h14a1 1 0 0 0-1-1l-6-10V3" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><path d="M7 16h10" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Lab Results</span></a></li>
          <li><a class="nav-link" href="messages.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 5h16v12H9l-5 4V5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 10h8m-8 4h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Messages</span><?php if ($unreadMessages > 0): ?><span class="nav-count"><?= number_format($unreadMessages) ?></span><?php endif; ?></a></li>
          <li><a class="nav-link" href="patient-profile-settings.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 3 2 1 2-.3 1 2 2 1-.3 2 1 2-1 2 .3 2-2 1-1 2-2-.3-2 1-2-1-2 .3-1-2-2-1 .3-2-1-2 1-2-.3-2 2-1 1-2 2 .3 2-1Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Profile Settings</span></a></li>
        </ul>
      </nav>
      <div class="sidebar-bottom">
        <div class="sidebar-divider"></div>
        <a class="nav-link" href="logout.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5m5-4 4-4-4-4m4 4H9" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="nav-label">Logout</span></a>
      </div>
    </aside>
    <button class="sidebar-backdrop" id="sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>

    <main class="main-content" id="dashboard">
      <header class="topbar">
        <button class="topbar-button menu-toggle" id="menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false" aria-controls="sidebar"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
        <div class="welcome-copy"><h1>PATIENT DASHBOARD</h1><p>Welcome back, <?= htmlspecialchars($patientName) ?> <span class="wave" aria-hidden="true">👋</span></p></div>
        <div class="topbar-actions">
          <button class="topbar-button" id="notifications-toggle" type="button" aria-label="Notifications, <?= number_format($unreadMessages + count($alertsRows)) ?> unread" aria-expanded="false" aria-controls="notification-panel"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9Zm-8 12h4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg><?php if ($unreadMessages + count($alertsRows) > 0): ?><span class="notification-count" aria-hidden="true"><?= number_format($unreadMessages + count($alertsRows)) ?></span><?php endif; ?></button>
          <button class="topbar-button" type="button" aria-label="Today's date"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg></button>
          <time class="date-time" datetime="<?= date('c') ?>"><?= date('d M Y | h:i A') ?></time>
        </div>
      </header>

      <section class="summary-grid" aria-label="Patient account summary">
        <article class="summary-card">
          <span class="summary-icon tone-blue"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18m-12 4h2m4 0h2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span>
          <div class="summary-info"><h2>Upcoming Appointments</h2><div class="summary-value"><?= number_format($upcomingAppointments) ?></div><a class="summary-link" href="#upcoming-appointments">View all</a></div>
        </article>
        <article class="summary-card">
          <span class="summary-icon tone-green"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M8 4h8a4 4 0 0 1 0 8H8a4 4 0 0 1 0-8Zm0 8h8a4 4 0 0 1 0 8H8a4 4 0 0 1 0-8Z" stroke="currentColor" stroke-width="2"/><path d="m7 17 10-10" stroke="currentColor" stroke-width="2"/></svg></span>
          <div class="summary-info"><h2>Active Prescriptions</h2><div class="summary-value"><?= number_format($activePrescriptions) ?></div><a class="summary-link" href="patient-prescriptions.php?status=active">View all</a></div>
        </article>
        <article class="summary-card">
          <span class="summary-icon tone-purple"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 3h6m-5 0v7l-6 10a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1l-6-10V3" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><path d="M7 16h10" stroke="currentColor" stroke-width="2"/></svg></span>
          <div class="summary-info"><h2>Lab Results</h2><div class="summary-value"><?= number_format($labResultsCount) ?></div><a class="summary-link" href="patient-lab-results.php">View all</a></div>
        </article>
        <article class="summary-card">
          <span class="summary-icon tone-orange"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 5h16v12H9l-5 4V5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 10h8m-8 4h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span>
          <div class="summary-info"><h2>Messages</h2><div class="summary-value"><?= number_format($unreadMessages) ?></div><a class="summary-link" href="#messages">View all</a></div>
        </article>
      </section>

      <div class="dashboard-grid">
        <div class="left-column">
          <section class="panel" id="schedule" aria-labelledby="schedule-heading">
            <div class="panel-header">
              <h2 class="panel-title" id="schedule-heading"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>My Appointments Today</h2>
              <a class="panel-link" href="#upcoming-appointments">View all</a>
            </div>
            <div class="schedule-list">
              <?php if (!$scheduleRows): ?>
                <div class="empty-state">No appointments scheduled for today.</div>
              <?php else: foreach ($scheduleRows as $appt): $time = date('h:i A', strtotime($appt['scheduled_at'])); $statusClass = $appt['status'] === 'completed' ? 'status-complete' : ($appt['status'] === 'scheduled' || $appt['status'] === 'confirmed' ? 'status-upcoming' : 'status-pending'); ?>
                <div class="schedule-item"><time class="schedule-time"><?= htmlspecialchars($time) ?></time><span class="timeline"><span class="timeline-dot"></span></span><div><div class="schedule-name"><?= htmlspecialchars($appt['doctor_name'] ? 'Dr. ' . $appt['doctor_name'] : 'Doctor') ?></div><div class="schedule-meta"><?= htmlspecialchars($appt['reason'] ?? 'General') ?> · <?= htmlspecialchars($appt['department_name'] ?? 'Clinic') ?></div></div><span class="status-pill <?= htmlspecialchars($statusClass) ?>"><?= htmlspecialchars(ucfirst($appt['status'])) ?></span></div>
              <?php endforeach; endif; ?>
            </div>
          </section>

          <section class="panel" id="health-overview" aria-labelledby="health-heading">
            <div class="panel-header">
              <h2 class="panel-title" id="health-heading"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3a7 7 0 0 0-7 7c0 4 7 11 7 11s7-7 7-11a7 7 0 0 0-7-7Z" stroke="currentColor" stroke-width="2"/><circle cx="12" cy="10" r="2" stroke="currentColor" stroke-width="2"/></svg>Health Overview</h2>
            </div>
            <div class="health-grid">
              <div class="health-item"><span class="health-label">Condition</span><span class="health-value condition"><?= htmlspecialchars($healthOverview['medical_condition'] ?? 'None') ?></span></div>
              <div class="health-item"><span class="health-label">Allergies</span><span class="health-value allergy"><?= htmlspecialchars($healthOverview['allergies'] ?? 'No Known Allergies') ?></span></div>
              <div class="health-item"><span class="health-label">Blood Group</span><span class="health-value blood"><?= htmlspecialchars($healthOverview['blood_type'] ?? 'Unknown') ?></span></div>
              <div class="health-item"><span class="health-label">Last Visit</span><span class="health-value"><?= $healthOverview['last_visit'] ? date('d M Y', strtotime($healthOverview['last_visit'])) : '—' ?></span></div>
              <div class="health-item"><span class="health-label">Total Appointments</span><span class="health-value"><?= number_format($healthOverview['total_appointments'] ?? 0) ?></span></div>
              <div class="health-item"><span class="health-label">Total Prescriptions</span><span class="health-value"><?= number_format($healthOverview['total_prescriptions'] ?? 0) ?></span></div>
              <div class="health-item"><span class="health-label">Total Lab Results</span><span class="health-value"><?= number_format($healthOverview['total_lab_results'] ?? 0) ?></span></div>
              <div class="health-item"><span class="health-label">Care Status</span><span class="health-value"><?= htmlspecialchars($healthOverview['care_status'] ?? 'Outpatient') ?></span></div>
            </div>
          </section>

          <div class="split-panels">
            <section class="panel" id="visits" aria-labelledby="visits-heading">
              <div class="panel-header">
                <h2 class="panel-title" id="visits-heading"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="4" y="5" width="16" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M8 3v4m8-4v4M4 10h16" stroke="currentColor" stroke-width="2"/></svg>Recent Visits</h2>
              </div>
              <div class="table-wrap">
                <table>
                  <thead><tr><th>Date</th><th>Doctor</th><th>Department</th><th>Status</th></tr></thead>
                  <tbody>
                    <?php if (!$recentVisits): ?>
                      <tr><td colspan="4" class="empty-state">No recent visits.</td></tr>
                    <?php else: foreach ($recentVisits as $visit): $statusClass = $visit['status'] === 'completed' ? 'visit-completed' : ($visit['status'] === 'cancelled' ? 'visit-cancelled' : 'visit-scheduled'); ?>
                      <tr><td><?= date('d M Y', strtotime($visit['scheduled_at'])) ?></td><td><?= htmlspecialchars($visit['doctor_name'] ? 'Dr. ' . $visit['doctor_name'] : 'Doctor') ?></td><td><?= htmlspecialchars($visit['department_name'] ?? 'General') ?></td><td><span class="visit-status <?= htmlspecialchars($statusClass) ?>"><?= htmlspecialchars(ucfirst($visit['status'])) ?></span></td></tr>
                    <?php endforeach; endif; ?>
                  </tbody>
                </table>
              </div>
              <div class="link-row"><a href="patient-medical-records.php?type=visits">View all visits <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 12h14m-4-5 5 5-5 5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></a></div>
            </section>

            <section class="panel" id="prescriptions" aria-labelledby="prescriptions-heading">
              <div class="panel-header"><h2 class="panel-title" id="prescriptions-heading">Medication Schedule</h2></div>
              <div class="medication-list">
                <?php if (!$prescriptionRows): ?>
                  <div class="empty-state">No active prescriptions.</div>
                <?php else: foreach ($prescriptionRows as $pres): ?>
                  <div class="medication-item">
                    <span class="medication-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M8 4h8a4 4 0 0 1 0 8H8a4 4 0 0 1 0-8Zm0 8h8a4 4 0 0 1 0 8H8a4 4 0 0 1 0-8Z" stroke="currentColor" stroke-width="2"/><path d="m7 17 10-10" stroke="currentColor" stroke-width="2"/></svg></span>
                    <div class="medication-copy"><strong><?= htmlspecialchars($pres['medication_name'] ?? 'Medication') ?></strong><span><?= htmlspecialchars($pres['dosage'] ?? '') ?> · <?= htmlspecialchars($pres['frequency'] ?? '') ?></span></div>
                    <time class="medication-time"><?= date('d M Y', strtotime($pres['prescribed_at'])) ?></time>
                    <span class="active-pill">Active</span>
                  </div>
                <?php endforeach; endif; ?>
              </div>
              <div class="link-row"><a href="patient-prescriptions.php">View all prescriptions <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 12h14m-4-5 5 5-5 5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></a></div>
            </section>
          </div>
        </div>

        <div class="right-column">
          <section class="panel" id="upcoming-medications" aria-labelledby="meds-heading">
            <div class="panel-header"><h2 class="panel-title" id="meds-heading">Upcoming Medications</h2></div>
            <div class="medication-list">
              <?php if (!$medRows): ?>
                <div class="empty-state">No medication reminders.</div>
              <?php else: foreach ($medRows as $med): ?>
                <div class="medication-item">
                  <span class="medication-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><rect x="5" y="3" width="14" height="18" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M9 7h6m-6 4h6m-6 4h3" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg></span>
                  <div class="medication-copy"><strong><?= htmlspecialchars($med['medication_name'] ?? 'Medication') ?></strong><span><?= htmlspecialchars($med['dosage'] ?? '') ?> · <?= htmlspecialchars($med['frequency'] ?? '') ?></span></div>
                  <span class="active-pill"><?= htmlspecialchars($med['status']) ?></span>
                </div>
              <?php endforeach; endif; ?>
            </div>
          </section>

          <section class="panel" id="lab-results" aria-labelledby="lab-heading">
            <div class="panel-header"><h2 class="panel-title" id="lab-heading">Recent Lab Results</h2></div>
            <div class="info-list">
              <?php if (!$labResults): ?>
                <div class="empty-state">No lab results available.</div>
              <?php else: foreach ($labResults as $lab): ?>
                <div class="lab-row"><span class="lab-name"><?= htmlspecialchars($lab['test_type'] ?? 'Lab Test') ?></span><time class="lab-date"><?= $lab['test_date'] ? date('d M Y', strtotime($lab['test_date'])) : '—' ?></time><span class="normal-pill"><?= htmlspecialchars(ucfirst((string)($lab['status'] ?? 'Unknown'))) ?></span></div>
              <?php endforeach; endif; ?>
            </div>
          </section>

          <section class="panel" id="billing" aria-labelledby="billing-heading">
            <div class="panel-header"><h2 class="panel-title" id="billing-heading">Billing Overview</h2></div>
            <div class="billing-row"><span>Total Bills</span><strong>KSh <?= number_format($totalBills) ?></strong></div>
            <div class="billing-row"><span>Paid</span><strong class="paid">KSh <?= number_format($totalPaid) ?></strong></div>
            <div class="billing-row"><span>Unpaid</span><strong class="unpaid">KSh <?= number_format($totalUnpaid) ?></strong></div>
            <?php if ($totalUnpaid > 0): ?>
              <button class="pay-button" type="button" onclick="location.href='patient-billing.php'">View Bills</button>
            <?php endif; ?>
          </section>

          <section class="panel alerts-panel" id="settings" aria-labelledby="alerts-heading">
            <div class="panel-header"><h2 class="panel-title" id="alerts-heading"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 3 10 18H2L12 3Z" stroke="#dc6262" stroke-width="2" stroke-linejoin="round"/><path d="M12 9v5m0 3h.01" stroke="#dc6262" stroke-width="2" stroke-linecap="round"/></svg>Important Alerts</h2></div>
            <div class="alert-grid">
              <?php if (!$alertsRows): ?>
                <div class="empty-state">No recent alerts.</div>
              <?php else: foreach ($alertsRows as $alert):
                $urgent = stripos($alert['title'], 'critical') !== false || stripos($alert['message'], 'high') !== false || stripos($alert['message'], 'elevated') !== false;
                $medAlert = stripos($alert['title'], 'medication') !== false || stripos($alert['notification_type'], 'med') !== false;
                $billAlert = stripos($alert['title'], 'payment') !== false || stripos($alert['message'], 'outstanding') !== false || stripos($alert['message'], 'bill') !== false;
                $iconClass = $urgent ? '' : ($medAlert ? 'purple' : ($billAlert ? 'orange' : 'blue'));
              ?>
                <article class="alert-item"><span class="alert-icon <?= htmlspecialchars($iconClass) ?>"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 3 10 18H2L12 3Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M12 9v5m0 3h.01" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div><strong><?= htmlspecialchars($alert['title'] ?? 'Notification') ?></strong><p><?= htmlspecialchars($alert['message']) ?></p><small><?= date('d M Y, g:i A', strtotime($alert['created_at'])) ?></small></div></article>
              <?php endforeach; endif; ?>
            </div>
          </section>

          <section class="panel" id="messages" aria-labelledby="messages-heading">
            <div class="panel-header">
              <h2 class="panel-title" id="messages-heading"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 5h16v12H9l-5 4V5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 10h8m-8 4h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>Recent Messages</h2>
              <a class="panel-link" href="messages.php">View all</a>
            </div>
            <div class="message-list">
              <?php if (!$messagesRows): ?>
                <div class="empty-state">No messages.</div>
              <?php else: foreach ($messagesRows as $msg):
                $parts = explode(' ', $msg['sender_name']);
                $avatar = count($parts) >= 2 ? strtoupper($parts[0][0] . $parts[1][0]) : strtoupper(substr($msg['sender_name'], 0, 2));
                $unread = $msg['read_at'] === null ? '<span class="unread-dot"></span>' : '';
              ?>
                <article class="message-item"><span class="message-avatar"><?= htmlspecialchars($avatar) ?></span><div class="message-copy"><strong><?= htmlspecialchars($msg['sender_name']) ?></strong><span><?= htmlspecialchars($msg['body']) ?></span></div><time class="message-time"><?= date('g:i A', strtotime($msg['created_at'])) ?><?= $unread ?></time></article>
              <?php endforeach; endif; ?>
            </div>
          </section>

          <section class="panel" id="upcoming-appointments" aria-labelledby="upcoming-heading">
            <div class="panel-header">
              <h2 class="panel-title" id="upcoming-heading"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18m-12 4h2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>Upcoming Appointments</h2>
              <a class="panel-link" href="#schedule-heading">View today</a>
            </div>
            <div class="appointment-list">
              <?php if (!$upcomingRows): ?>
                <div class="empty-state">No upcoming appointments.</div>
              <?php else: foreach ($upcomingRows as $appt): ?>
                <div class="appointment-item"><span class="appointment-name"><?= htmlspecialchars($appt['doctor_name'] ? 'Dr. ' . $appt['doctor_name'] : 'Doctor') ?></span><span class="appointment-type"><?= htmlspecialchars($appt['reason'] ?? 'Consultation') ?></span><time class="appointment-time"><?= date('d M, g:i A', strtotime($appt['scheduled_at'])) ?></time></div>
              <?php endforeach; endif; ?>
            </div>
          </section>

          <section class="panel" id="quick-actions" aria-labelledby="quick-heading">
            <div class="panel-header"><h2 class="panel-title" id="quick-heading">Quick Actions</h2></div>
            <div class="quick-actions">
              <button class="quick-action" type="button" onclick="location.href='#upcoming-appointments'"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18m-12 4h2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>Book Appointment</button>
              <button class="quick-action" type="button" onclick="location.href='#prescriptions'"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M8 4h8a4 4 0 0 1 0 8H8a4 4 0 0 1 0-8Zm0 8h8a4 4 0 0 1 0 8H8a4 4 0 0 1 0-8Z" stroke="currentColor" stroke-width="2"/><path d="m7 17 10-10" stroke="currentColor" stroke-width="2"/></svg>View Prescriptions</button>
              <button class="quick-action" type="button" onclick="location.href='patient-lab-results.php'"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 3h6m-5 0v7l-6 10a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1l-6-10V3" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><path d="M7 16h10" stroke="currentColor" stroke-width="2"/></svg>Lab Results</button>
              <button class="quick-action" type="button" onclick="location.href='patient-billing.php'"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="6" width="18" height="14" rx="2" stroke="currentColor" stroke-width="2"/><path d="M3 10h18m-9 4h4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>View Bills</button>
            </div>
            <p class="action-message" id="action-message" role="status" aria-live="polite"></p>
          </section>
        </div>
      </div>

      <footer class="footer">© 2026 Hospital Management System. All rights reserved.</footer>
    </main>
  </div>

  <section class="notification-panel" id="notification-panel" aria-label="Notifications" hidden>
    <h2>Notifications</h2>
    <?php if ($alertsRows): foreach ($alertsRows as $alert): ?>
      <p><?= htmlspecialchars($alert['message']) ?></p>
    <?php endforeach; else: ?>
      <p>No new notifications.</p>
    <?php endif; ?>
  </section>
  <script>
    const sidebar = document.querySelector("#sidebar");
    const menuToggle = document.querySelector("#menu-toggle");
    const backdrop = document.querySelector("#sidebar-backdrop");
    const notificationsToggle = document.querySelector("#notifications-toggle");
    const notificationPanel = document.querySelector("#notification-panel");
    const actionMessage = document.querySelector("#action-message");

    function setSidebarOpen(open) {
      sidebar.classList.toggle("open", open);
      backdrop.hidden = !open;
      menuToggle.setAttribute("aria-expanded", String(open));
      menuToggle.setAttribute("aria-label", open ? "Close navigation" : "Open navigation");
    }

    menuToggle.addEventListener("click", () => setSidebarOpen(!sidebar.classList.contains("open")));
    backdrop.addEventListener("click", () => setSidebarOpen(false));
    sidebar.querySelectorAll("a[href^='#']").forEach((link) => {
      link.addEventListener("click", () => {
        sidebar.querySelectorAll(".nav-link").forEach((item) => {
          item.classList.remove("active");
          item.removeAttribute("aria-current");
        });
        link.classList.add("active");
        link.setAttribute("aria-current", "page");
        setSidebarOpen(false);
      });
    });
    notificationsToggle.addEventListener("click", () => {
      const open = notificationPanel.hidden;
      notificationPanel.hidden = !open;
      notificationsToggle.setAttribute("aria-expanded", String(open));
    });
    document.querySelectorAll("[data-action]").forEach((button) => {
      button.addEventListener("click", () => {
        actionMessage.textContent = `${button.dataset.action} requires a connected hospital system.`;
      });
    });
    document.addEventListener("keydown", (event) => {
      if (event.key === "Escape") {
        notificationPanel.hidden = true;
        notificationsToggle.setAttribute("aria-expanded", "false");
        setSidebarOpen(false);
      }
    });
  </script>
</body>
</html>
