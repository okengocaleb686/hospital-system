<?php
session_start();
require_once __DIR__ . '/db.php';

if (!isset($_SESSION['user_id'])) {
  header('Location: index.html');
  exit;
}

$currentUserId = (int)$_SESSION['user_id'];
$currentUserName = htmlspecialchars($_SESSION['user_name'] ?? 'User', ENT_QUOTES);
$currentUserRole = $_SESSION['user_role'] ?? 'staff';
$currentPatientNumber = '';
$patientMessageFlash = '';
if ($currentUserRole === 'patient') {
  $patientColumns = [];
  foreach ($pdo->query('SHOW COLUMNS FROM patients')->fetchAll() as $column) {
    $patientColumns[$column['Field']] = true;
  }
  $patientNumberSelect = isset($patientColumns['patient_number'])
    ? 'patient_number'
    : "CONCAT('PAT-', LPAD(id, 5, '0')) AS patient_number";
  $patientNumberStmt = $pdo->prepare('SELECT ' . $patientNumberSelect . ' FROM patients WHERE user_id = ? LIMIT 1');
  $patientNumberStmt->execute([$currentUserId]);
  $currentPatientNumber = (string)($patientNumberStmt->fetchColumn() ?: '');
  $patientMessageFlash = $_SESSION['patient_message_flash'] ?? '';
  unset($_SESSION['patient_message_flash']);
}

// Fetch distinct conversation partners from the messages table
function getConversationPartners($pdo, $userId): array {
  $stmt = $pdo->prepare("
    SELECT u.id, u.full_name, u.role, u.email,
           (SELECT m2.body
            FROM messages m2
            WHERE (m2.sender_id = u.id AND m2.recipient_id = ?)
               OR (m2.sender_id = ? AND m2.recipient_id = u.id)
            ORDER BY m2.created_at DESC, m2.id DESC
            LIMIT 1) AS last_message,
           MAX(m.created_at) AS last_message_at,
           COUNT(CASE WHEN m.recipient_id = ? AND m.read_at IS NULL THEN 1 END) AS unread_count
    FROM users u
    JOIN messages m ON (m.sender_id = u.id AND m.recipient_id = ?)
                    OR (m.sender_id = ? AND m.recipient_id = u.id)
    WHERE u.id <> ?
    GROUP BY u.id, u.full_name, u.role, u.email
    ORDER BY last_message_at DESC
  ");
  $stmt->execute([$userId, $userId, $userId, $userId, $userId, $userId]);
  return $stmt->fetchAll();
}

// Fetch messages between current user and a partner
function getMessagesBetween($pdo, $userId, $partnerId): array {
  $stmt = $pdo->prepare("
    SELECT m.id, m.sender_id, m.recipient_id, m.body, m.created_at,
           s.full_name AS sender_name
    FROM messages m
    JOIN users s ON s.id = m.sender_id
    WHERE (m.sender_id = ? AND m.recipient_id = ?)
       OR (m.sender_id = ? AND m.recipient_id = ?)
    ORDER BY m.created_at ASC
  ");
  $stmt->execute([$userId, $partnerId, $partnerId, $userId]);
  return $stmt->fetchAll();
}

// Mark messages from partner as read
function markMessagesRead($pdo, $userId, $partnerId): void {
  $stmt = $pdo->prepare("
    UPDATE messages SET read_at = CURRENT_TIMESTAMP
    WHERE recipient_id = ? AND sender_id = ? AND read_at IS NULL
  ");
  $stmt->execute([$userId, $partnerId]);
}

// Get unread count for current user
function getUnreadCount($pdo, $userId): int {
  $stmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE recipient_id = ? AND read_at IS NULL");
  $stmt->execute([$userId]);
  return (int)$stmt->fetchColumn();
}

// Get total chats count
function getTotalChats($pdo, $userId): int {
  $stmt = $pdo->prepare("
    SELECT COUNT(DISTINCT CASE WHEN sender_id = ? THEN recipient_id ELSE sender_id END) AS total
    FROM messages WHERE sender_id = ? OR recipient_id = ?
  ");
  $stmt->execute([$userId, $userId, $userId]);
  return (int)$stmt->fetchColumn();
}

function getMessageCounts($pdo, $userId): array {
  $stmt = $pdo->prepare("
    SELECT COUNT(CASE WHEN sender_id = ? THEN 1 END) AS sent,
           COUNT(CASE WHEN recipient_id = ? THEN 1 END) AS received
    FROM messages
    WHERE sender_id = ? OR recipient_id = ?
  ");
  $stmt->execute([$userId, $userId, $userId, $userId]);
  $counts = $stmt->fetch();
  return ['sent' => (int)$counts['sent'], 'received' => (int)$counts['received']];
}

$partners = getConversationPartners($pdo, $currentUserId);
$search = $_GET['q'] ?? '';
if ($search !== '') {
  $partners = array_filter($partners, fn($p) =>
    stripos($p['full_name'], $search) !== false ||
    stripos($p['last_message'] ?? '', $search) !== false
  );
}
$selectedFilter = is_string($_GET['filter'] ?? null) ? $_GET['filter'] : 'all';
if (!in_array($selectedFilter, ['all', 'unread', 'doctors'], true)) {
  $selectedFilter = 'all';
}
if ($currentUserRole === 'patient' && $selectedFilter !== 'all') {
  $partners = array_values(array_filter($partners, static function ($partner) use ($selectedFilter) {
    if ($selectedFilter === 'unread') {
      return (int)$partner['unread_count'] > 0;
    }
    return ($partner['role'] ?? '') === 'doctor';
  }));
}

$activeName = $_GET['chat'] ?? '';
$activePartner = null;
if ($activeName !== '') {
  foreach ($partners as $p) {
    if ($p['full_name'] === $activeName) {
      $activePartner = $p;
      break;
    }
  }
}
if ($activePartner === null && !empty($partners)) {
  $activePartner = $partners[0];
  $activeName = $activePartner['full_name'];
}

$messages = [];
if ($activePartner) {
  $activePartnerId = (int)$activePartner['id'];
  markMessagesRead($pdo, $currentUserId, $activePartnerId);
  foreach ($partners as $index => $partner) {
    if ((int)$partner['id'] === $activePartnerId) {
      $partners[$index]['unread_count'] = 0;
      break;
    }
  }
  $messages = getMessagesBetween($pdo, $currentUserId, $activePartnerId);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['message']) && $activePartner) {
  $stmt = $pdo->prepare("
    INSERT INTO messages (sender_id, recipient_id, body, created_at)
    VALUES (?, ?, ?, CURRENT_TIMESTAMP)
  ");
  $stmt->execute([$currentUserId, (int)$activePartner['id'], $_POST['message']]);
  header('Location: messages.php?chat=' . urlencode($activeName));
  exit;
}

$currentUserNameParts = explode(' ', $_SESSION['user_name'] ?? 'User');
$currentUserAvatar = strtoupper(($currentUserNameParts[0][0] ?? 'U') . ($currentUserNameParts[1][0] ?? 'U'));

$unreadCount = getUnreadCount($pdo, $currentUserId);
$totalChats = getTotalChats($pdo, $currentUserId);
$messageCounts = $currentUserRole === 'doctor'
  ? getMessageCounts($pdo, $currentUserId)
  : ['sent' => 0, 'received' => 0];

$partnerAvatar = '';
if ($activePartner) {
  $nameParts = explode(' ', $activePartner['full_name']);
  $partnerAvatar = strtoupper(($nameParts[0][0] ?? 'U') . ($nameParts[1][0] ?? 'U'));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>HMS - Messages</title>
<style>
  *{margin:0;padding:0;box-sizing:border-box;font-family:'Segoe UI',Arial,sans-serif}
  body{display:flex;background:#f4f6f9;color:#1a2340}
  .sidebar{position:sticky;top:0;height:100vh;display:flex;flex-direction:column;padding:17px 10px;color:#fff;background:linear-gradient(180deg,#121c40,#0c1737 72%,#101a3c)}.brand{display:flex;align-items:center;gap:7px;padding:0 4px;color:#fff;text-decoration:none}.brand-mark{width:37px;height:40px;display:grid;place-items:center}.brand-mark svg{width:36px;height:36px}.brand-name{display:block;font-size:23px;font-weight:730;line-height:1}.brand-caption{display:block;margin-top:3px;font-size:8px;white-space:nowrap}.profile{display:flex;align-items:center;gap:9px;margin:20px 2px;padding:0 4px}.avatar{width:40px;height:40px;display:grid;place-items:center;border-radius:50%;color:#fff;background:#e58a42;font-size:12px;font-weight:700}.profile h2{margin:0 0 3px;font-size:12px}.profile p{margin:0;color:#aab8d5;font-size:10px}.nav-list{display:grid;gap:3px;margin:0;padding:0;list-style:none}.nav-link{min-height:35px;display:flex;align-items:center;gap:9px;padding:0 9px;border-radius:7px;color:#e0e6f4;font-size:10px;text-decoration:none}.nav-link:hover{color:#fff;background:rgba(255,255,255,.09)}.nav-link.active{color:#fff;background:#f07830;box-shadow:0 5px 14px rgba(240,120,48,.22)}.nav-link svg{width:17px;height:17px;flex:0 0 auto}.sidebar-bottom{margin-top:auto;padding-top:10px}.sidebar-divider{height:1px;margin:0 6px 8px;background:rgba(255,255,255,.17)}
  .main{flex:1;padding:28px 32px}
  .top{display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:24px}
  .top h2{font-size:38px}.top p{color:#555}
  .top-right{display:flex;align-items:center;gap:18px}
  .search-box{width:240px;height:42px;display:flex;align-items:center;gap:8px;padding:0 13px;border:1px solid #ddd;border-radius:999px;background:#fff;color:#5a6678}
  .search-box svg{width:18px;height:18px;flex:0 0 auto}
  .search{width:100%;min-width:0;padding:0;border:0;outline:0;background:transparent}
  .bell{width:28px;height:28px;display:grid;place-items:center;position:relative;color:#34445c}
  .bell svg{width:20px;height:20px}
  .bell i{position:absolute;top:-3px;right:-4px;min-width:16px;height:16px;display:grid;place-items:center;padding:0 4px;border:1px solid #fff;background:#e85d3d;color:#fff;font-size:10px;border-radius:50%;font-style:normal}
  .date-label{display:flex;align-items:center;gap:7px;white-space:nowrap}
  .date-label svg{width:17px;height:17px;flex:0 0 auto}
  .stats{display:flex;gap:20px;margin-bottom:20px}
  .card{flex:1;background:#fff;border-radius:14px;padding:20px;display:flex;gap:16px;align-items:center;box-shadow:0 2px 10px rgba(0,0,0,.05)}
  .card .icon{font-size:32px}.card small{color:#666}.card h3{font-size:38px}.card p{font-size:13px;color:#666}
  .green{color:#059669}
  .chat-wrap{display:flex;gap:20px}
  .chat-list{width:42%;background:#fff;border-radius:16px;padding:20px;box-shadow:0 2px 10px rgba(0,0,0,.05)}
  .chat-list h3{display:flex;align-items:center;gap:8px;font-size:20px;margin-bottom:12px}
  .chat-list h3 svg{width:18px;height:18px;color:#66758a}
  .chat-search-wrap{height:42px;display:flex;align-items:center;gap:8px;margin-bottom:14px;padding:0 12px;border:1px solid #ddd;border-radius:10px;background:#fff;color:#5a6678}
  .chat-search-wrap svg{width:18px;height:18px;flex:0 0 auto}
  .chat-search{width:100%;min-width:0;padding:0;border:0;outline:0;background:transparent}
  .person{display:flex;gap:12px;padding:12px;border-radius:12px;cursor:pointer;align-items:center;text-decoration:none;color:#1a2340}
  .person.active{background:#ffe3b8}
  .person img{width:48px;height:48px;border-radius:50%;object-fit:cover}
  .person .meta{flex:1}.person .meta b{font-size:15px}.person .meta p{font-size:13px;color:#333;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
  .person .time{font-size:12px;color:#555;text-align:right}
  .badge{background:#059669;color:#fff;padding:2px 7px;border-radius:6px;font-size:12px}
  .chat-window{flex:1;background:#fff;border-radius:16px;display:flex;flex-direction:column;box-shadow:0 2px 10px rgba(0,0,0,.05);overflow:hidden}
  .chat-head{display:flex;align-items:center;gap:12px;padding:16px 20px;border-bottom:1px solid #eee}
  .chat-head img{width:48px;height:48px;border-radius:50%;object-fit:cover}
  .chat-head .name{flex:1}.chat-head .name b{font-size:18px}.chat-head .name p{color:#059669;font-size:13px}
  .chat-head .actions{font-size:20px;display:flex;gap:16px}
  .messages{flex:1;padding:20px;background:#eef0f2;display:flex;flex-direction:column;gap:14px;min-height:420px}
  .msg{max-width:70%;padding:12px 16px;border-radius:18px;font-size:15px;line-height:1.4}
  .msg small{display:block;font-size:12px;color:#059669;margin-top:6px}
  .msg.in{background:#fff;align-self:flex-start}
  .msg.out{background:#e58a42;color:#fff;align-self:flex-end}
  .msg.out small{color:#fff;text-align:right}
  .input-row{display:flex;gap:12px;padding:14px;background:#fff}
  .input-row input{flex:1;padding:13px 16px;border:1px solid #ddd;border-radius:999px}
  .input-row button{display:inline-flex;align-items:center;justify-content:center;gap:7px;background:#059669;color:#fff;border:0;padding:0 22px;border-radius:999px;font-weight:600;cursor:pointer}
  .input-row button svg{width:17px;height:17px;flex:0 0 auto}
  @media(max-width:900px){.sidebar{display:none}.chat-wrap{flex-direction:column}.chat-list,.chat-window{width:100%}}
  body.doctor-messages{display:grid;grid-template-columns:208px minmax(0,1fr);min-height:100vh;background:#f4f7fb}
  .doctor-messages .sidebar{position:sticky;top:0;width:208px;height:100vh;padding:18px 12px;background:linear-gradient(180deg,#08785c,#07543f)}
  .doctor-messages .brand{gap:9px;padding:0 4px}
  .doctor-messages .brand-mark{width:38px;height:40px}
  .doctor-messages .profile{display:grid;justify-items:center;gap:0;margin:20px 0 18px;padding:0;text-align:center}
  .doctor-messages .profile .avatar{width:66px;height:66px;margin-bottom:8px;border:3px solid rgba(255,255,255,.8);background:#eefaf5;color:#07543f;font-size:18px}
  .doctor-messages .profile h2{font-size:13px}
  .doctor-messages .profile p{color:#e0f0e9;font-size:10px}
  .doctor-messages .profile .online{margin-top:5px;color:#baf0d7;font-size:10px}
  .doctor-messages .profile .online::before{display:inline-block;width:7px;height:7px;margin-right:5px;border-radius:50%;background:#32c878;content:""}
  .doctor-messages .nav-list{gap:4px}
  .doctor-messages .nav-link{min-height:38px;color:#e7f3ef;font-size:11px}
  .doctor-messages .nav-link > span:first-child{width:17px;height:17px;flex:0 0 17px}
  .doctor-messages .nav-link > span:first-child svg{display:block;width:17px;height:17px}
  .doctor-messages .nav-link.active{background:#28a47c;box-shadow:0 5px 14px rgba(0,0,0,.12)}
  .doctor-messages .main{min-width:0;padding:20px 28px 12px;display:flex;flex-direction:column}
  .doctor-messages .top{align-items:center;margin-bottom:14px}
  .doctor-messages .top h2{color:#101b39;font-size:25px;text-transform:uppercase}
  .doctor-messages .top p{margin-top:3px;color:#26344c;font-size:15px}
  .doctor-messages .top-right{gap:20px;color:#1a2340;font-size:12px}
  .doctor-messages .search-box{width:min(440px,100%);height:42px;border-color:#cbd2db}
  .doctor-messages .search{width:100%;height:auto;padding:0;border:0;text-align:left}
  .doctor-messages .doctor-search{margin:0 0 14px}
  .doctor-messages .doctor-search .search{display:block}
  .doctor-messages .dashboard-card-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin-bottom:16px}
  .doctor-messages .dashboard-card{min-width:0;min-height:96px;display:flex;align-items:flex-start;gap:10px;padding:13px 12px;border:1px solid #e7edf1;border-radius:10px;background:#fff;box-shadow:0 2px 8px rgba(30,55,88,.06);transition:border-color .18s ease,box-shadow .18s ease,transform .18s ease}
  .doctor-messages .dashboard-card:hover{transform:translateY(-1px);border-color:#c8dfd4;box-shadow:0 5px 14px rgba(30,55,88,.09)}
  .doctor-messages .dashboard-card-icon{width:35px;height:35px;flex:0 0 auto;display:grid;place-items:center;border-radius:50%;color:#059669;background:#ecfdf5}
  .doctor-messages .dashboard-card-icon svg{width:18px;height:18px}
  .doctor-messages .dashboard-card-icon.tone-blue{color:#2676d2;background:#eaf3ff}
  .doctor-messages .dashboard-card-icon.tone-amber{color:#b7791f;background:#fff6dc}
  .doctor-messages .dashboard-card-copy{min-width:0;flex:1}
  .doctor-messages .dashboard-card-copy h2{margin:1px 0 3px;color:#536176;font-size:10px;font-weight:600;line-height:1.3}
  .doctor-messages .dashboard-card-value{color:#17243a;font-size:22px;font-weight:750;line-height:1.1}
  .doctor-messages .dashboard-card-link{display:inline-block;margin-top:6px;color:#08785c;font-size:9px;font-weight:650;text-decoration:none}
  .doctor-messages .dashboard-card-link:hover,.doctor-messages .dashboard-card-link:focus-visible{color:#07543f;text-decoration:underline}
  .doctor-messages .dashboard-card-link:focus-visible{outline:2px solid rgba(8,120,92,.3);outline-offset:3px;border-radius:2px}
  .doctor-messages .chat-wrap{flex:1;min-height:390px;gap:14px}
  .doctor-messages .chat-list{width:34%;min-width:250px;padding:0;background:transparent;box-shadow:none}
  .doctor-messages .chat-list h3{display:none}
  .doctor-messages .chat-search-wrap{height:42px;margin-bottom:12px;padding:0 13px;border-color:#cbd2db;border-radius:22px;background:#fff}
  .doctor-messages .person{min-width:0;gap:10px;padding:13px 10px;border-radius:0;background:#f1f5f8}
  .doctor-messages .person+.person{border-top:1px solid #fff}
  .doctor-messages .person.active{background:#d9f0e5}
  .doctor-messages .person .avatar-small{width:40px!important;height:40px!important;flex:0 0 40px!important;background:#d9eee4!important;color:#08785c!important}
  .doctor-messages .person .meta{min-width:0}
  .doctor-messages .person .meta b{display:block;overflow:hidden;font-size:13px;text-overflow:ellipsis;white-space:nowrap}
  .doctor-messages .person .meta p{overflow:hidden;color:#526174;font-size:10px;text-overflow:ellipsis}
  .doctor-messages .person .time{font-size:10px}
  .doctor-messages .badge{display:inline-block;margin-top:3px;background:#087fa8}
  .doctor-messages .chat-window{min-width:0;min-height:390px;border-radius:14px}
  .doctor-messages .chat-head{min-height:62px;padding:10px 16px}
  .doctor-messages .chat-head .avatar-small{width:40px!important;height:40px!important;flex:0 0 40px!important;background:#d9eee4!important;color:#08785c!important}
  .doctor-messages .chat-head .name b{font-size:15px}
  .doctor-messages .chat-head .name p{color:#23805b;font-size:11px}
  .doctor-messages .chat-head .actions{display:none}
  .doctor-messages .messages{min-height:280px;overflow-y:auto;padding:14px;background:#fff}
  .doctor-messages .msg{max-width:76%;padding:10px 13px;border-radius:16px;font-size:13px}
  .doctor-messages .msg.in{background:#e2e5e8;color:#18223a}
  .doctor-messages .msg.out{background:#9bd5b0;color:#18223a}
  .doctor-messages .msg small{color:#526174;font-size:10px}
  .doctor-messages .msg.out small{text-align:right}
  .doctor-messages .input-row{gap:8px;padding:10px 14px;border-top:1px solid #edf1f5}
  .doctor-messages .input-row input{min-width:0;padding:10px 13px;border-radius:8px}
  .doctor-messages .input-row button{min-height:40px;padding:0 18px;border-radius:8px;background:#16865f}
  .doctor-messages .page-footer{padding:10px 0 0;color:#8994a4;font-size:10px;text-align:center}
  @media(max-width:1050px){
    body.doctor-messages{grid-template-columns:185px minmax(0,1fr)}
    .doctor-messages .sidebar{width:185px}
    .doctor-messages .main{padding:18px 16px 10px}
    .doctor-messages .dashboard-card-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:9px}
  }
  @media(max-width:900px){
    body.doctor-messages{display:block}
    .doctor-messages .sidebar{display:flex;width:100%;height:auto;position:static}
    .doctor-messages .profile,.doctor-messages .sidebar-bottom{display:none}
    .doctor-messages .nav-list{display:flex;overflow-x:auto}
    .doctor-messages .nav-link{white-space:nowrap}
    .doctor-messages .chat-wrap{flex-direction:column}
    .doctor-messages .chat-list,.doctor-messages .chat-window{width:100%}
    .doctor-messages .chat-list{max-height:250px;overflow-y:auto}
    .doctor-messages .chat-window{min-height:420px}
  }
  @media(max-width:600px){
    .doctor-messages .main{padding:14px 10px}
    .doctor-messages .top{align-items:flex-start;gap:8px}
    .doctor-messages .top-right{gap:10px;font-size:10px}
    .doctor-messages .top h2{font-size:21px}
    .doctor-messages .top p{font-size:12px}
    .doctor-messages .dashboard-card-grid{grid-template-columns:1fr;gap:7px}
    .doctor-messages .dashboard-card{min-height:80px;padding:10px}
    .doctor-messages .dashboard-card-icon{width:31px;height:31px}
    .doctor-messages .dashboard-card-icon svg{width:16px;height:16px}
    .doctor-messages .dashboard-card-copy h2{font-size:10px}
    .doctor-messages .dashboard-card-value{font-size:19px}
    .doctor-messages .dashboard-card-link{margin-top:3px}
    .doctor-messages .msg{max-width:90%}
  }
  body.patient-messages{display:grid;grid-template-columns:202px minmax(0,1fr);min-height:100vh;background:#f4f6fb}
  .patient-messages .sidebar{width:202px;background:linear-gradient(180deg,#084a9b,#053a78)}
  .patient-messages .nav-link.active{background:#2874d6;box-shadow:0 5px 14px rgba(20,66,133,.25)}
  .patient-messages .main{min-width:0;padding:20px 20px 12px;display:flex;flex-direction:column}
  .patient-messages .top{align-items:center;margin-bottom:12px}
  .patient-messages .top h2{color:#101b39;font-size:25px;text-transform:uppercase}
  .patient-messages .top p{margin-top:4px;color:#26344c;font-size:13px}
  .patient-messages .top-right{gap:15px;font-size:10px}
  .patient-messages .chat-wrap{flex:1;min-height:390px;gap:14px}
  .patient-messages .chat-list{width:36%;min-width:240px;padding:12px;border:1px solid #e7ebf2;background:#fff}
  .patient-messages .chat-list h3{display:none}
  .patient-messages .chat-search-wrap{display:none}
  .patient-messages .person{min-width:0;gap:10px;padding:12px 9px;border-radius:9px}
  .patient-messages .person+.person{margin-top:5px}
  .patient-messages .person.active{background:#e5f0ff}
  .patient-messages .person .avatar-small{width:40px!important;height:40px!important;flex:0 0 40px!important;background:#dcecff!important;color:#1763bb!important}
  .patient-messages .person .meta{min-width:0}
  .patient-messages .person .meta b{display:block;overflow:hidden;font-size:12px;text-overflow:ellipsis;white-space:nowrap}
  .patient-messages .person .meta p{overflow:hidden;color:#526174;font-size:10px;text-overflow:ellipsis}
  .patient-messages .person .time{font-size:9px}
  .patient-messages .badge{display:inline-block;margin-top:3px;background:#2874d6}
  .patient-messages .chat-window{min-width:0;min-height:390px;border:1px solid #e7ebf2;border-radius:14px}
  .patient-messages .chat-head{min-height:62px;padding:10px 15px}
  .patient-messages .chat-head .avatar-small{width:40px!important;height:40px!important;flex:0 0 40px!important;background:#dcecff!important;color:#1763bb!important}
  .patient-messages .chat-head .name b{font-size:14px}
  .patient-messages .chat-head .name p{color:#23805b;font-size:10px}
  .patient-messages .messages{min-height:280px;overflow-y:auto;padding:14px;background:#f7f8fa}
  .patient-messages .msg{max-width:76%;padding:10px 13px;border-radius:16px;font-size:12px}
  .patient-messages .msg.in{background:#e5e7eb;color:#18223a}
  .patient-messages .msg.out{background:#176bd0;color:#fff}
  .patient-messages .msg small{color:#637087;font-size:9px}
  .patient-messages .msg.out small{color:#eaf3ff}
  .patient-messages .input-row{gap:8px;padding:10px 12px;border-top:1px solid #edf1f5}
  .patient-messages .input-row input{min-width:0;padding:10px 13px;border-radius:8px}
  .patient-messages .input-row button{min-height:40px;padding:0 16px;border-radius:8px;background:#1262c6}
  .patient-messages .patient-toolbar{display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:center;gap:10px;margin-bottom:12px;padding:10px;border:1px solid #e7ebf2;border-radius:11px;background:#fff}
  .patient-messages .patient-search{height:40px;display:flex;align-items:center;gap:8px;padding:0 10px;border:1px solid #dfe5ee;border-radius:8px}
  .patient-messages .patient-search svg{width:17px;height:17px;flex:0 0 auto;color:#586980}
  .patient-messages .patient-search input{width:100%;height:34px;border:0;outline:0;background:transparent;font-size:11px}
  .patient-messages .message-filters{display:flex;gap:6px}
  .patient-messages .message-filters a{min-width:55px;padding:8px 10px;border-radius:7px;color:#4f5c70;background:#edf0f5;font-size:10px;font-weight:650;text-align:center}
  .patient-messages .message-filters a.active{color:#fff;background:#1262c6}
  .patient-messages .patient-flash{margin:0 0 10px;padding:9px 11px;border:1px solid #c5e8d4;border-radius:8px;color:#176540;background:#e9f8ef;font-size:10px}
  .patient-messages .page-footer{padding:10px 0 0;color:#8994a4;font-size:10px;text-align:center}
  @media(max-width:1050px){body.patient-messages{grid-template-columns:185px minmax(0,1fr)}.patient-messages .sidebar{width:185px}.patient-messages .main{padding:18px 14px 10px}}
  @media(max-width:900px){body.patient-messages{display:block}.patient-messages .sidebar{display:flex;width:100%;height:auto;position:static}.patient-messages .profile,.patient-messages .sidebar-bottom{display:none}.patient-messages .nav-list{display:flex;overflow-x:auto}.patient-messages .nav-link{white-space:nowrap}.patient-messages .chat-wrap{flex-direction:column}.patient-messages .chat-list,.patient-messages .chat-window{width:100%}.patient-messages .chat-list{max-height:250px;overflow-y:auto}.patient-messages .chat-window{min-height:420px}}
  @media(max-width:600px){.patient-messages .main{padding:14px 10px}.patient-messages .top{align-items:flex-start;gap:8px}.patient-messages .top-right{gap:8px;font-size:9px}.patient-messages .top h2{font-size:20px}.patient-messages .top p{font-size:11px}.patient-messages .patient-toolbar{grid-template-columns:1fr}.patient-messages .message-filters{justify-content:flex-start}.patient-messages .msg{max-width:90%}}
</style>
<link rel="stylesheet" href="dashboard-sidebar.css">
</head>
<body class="<?= $currentUserRole === 'doctor' ? 'doctor-messages' : ($currentUserRole === 'patient' ? 'patient-messages' : '') ?>">

<aside class="sidebar" id="sidebar" aria-label="Messages navigation">
<?php if ($currentUserRole === 'doctor'): ?>
  <a class="brand" href="doctor dashboard.php" aria-label="HMS doctor dashboard">
    <span class="brand-mark" aria-hidden="true"><svg viewBox="0 0 36 36" fill="none"><path d="M18 2 31 6v11c0 8.5-5.3 13.7-13 17C10.3 30.7 5 25.5 5 17V6L18 2Z" fill="currentColor"/><path d="M16 8h4v7h7v4h-7v7h-4v-7H9v-4h7V8Z" fill="#07543f"/></svg></span>
    <span><span class="brand-name">HMS</span><span class="brand-caption">Hospital Management System</span></span>
  </a>
  <div class="profile">
    <div class="avatar"><?= htmlspecialchars($currentUserAvatar, ENT_QUOTES, 'UTF-8') ?></div>
    <h2><?= $currentUserName ?></h2>
    <p>Consultant Physician</p>
    <span class="online">Online</span>
  </div>
  <nav aria-label="Doctor navigation">
    <ul class="nav-list">
      <li><a class="nav-link" href="doctor dashboard.php"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7h-6v7H4a1 1 0 0 1-1-1V10Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg></span><span class="nav-label">Dashboard</span></a></li>
      <li><a class="nav-link" href="doctor-patients.php"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><circle cx="17" cy="9" r="2.5" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-5a5 5 0 0 1 5 5h-3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><span class="nav-label">My Patients</span></a></li>
      <li><a class="nav-link" href="doctor-appointments.php"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><span class="nav-label">Appointments</span></a></li>
      <li><a class="nav-link" href="doctor-schedule.php"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="M12 7v5l3 2" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><span class="nav-label">Schedule</span></a></li>
      <li><a class="nav-link" href="doctor-prescriptions.php"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M8 5a4 4 0 0 0-5.7 5.7l10 10A4 4 0 0 0 18 15L8 5Zm-4 5 5.7-5.7M14 5h7m-3.5-3.5v7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><span class="nav-label">Prescriptions</span></a></li>
      <li><a class="nav-link" href="doctor-lab-results.php"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M9 3h6m-5 0v7l-5 9a1.5 1.5 0 0 0 1.3 2h11.4a1.5 1.5 0 0 0 1.3-2l-5-9V3m-7 12h12" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><span class="nav-label">Lab Results</span></a></li>
      <li><a class="nav-link" href="doctor-reports.php"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M4 20V11m8 9V4m8 16v-6" stroke="currentColor" stroke-width="3" stroke-linecap="round"/><path d="M2 21h20" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><span class="nav-label">Reports</span></a></li>
      <li><a class="nav-link active" href="messages.php" aria-current="page"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M4 5h16v12H9l-5 4V5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 10h8m-8 4h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><span class="nav-label">Messages</span></a></li>
    </ul>
  </nav>
  <div class="sidebar-bottom">
    <div class="sidebar-divider"></div>
    <a class="nav-link" href="doctor-settings.php"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="m12 3 2 1 2-.3 1 2 2 1-.3 2 1 2-1 2 .3 2-2 1-1 2-2-.3-2 1-2-1-2 .3-1-2-2-1 .3-2-1-2 1-2-.3-2 2-1 1-2 2 .3 2-1Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/></svg></span><span class="nav-label">Settings</span></a>
    <a class="nav-link" href="logout.php"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5m5-4 4-4-4-4m4 4H9" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><span class="nav-label">Logout</span></a>
  </div>
<?php elseif ($currentUserRole === 'patient'): ?>
  <a class="brand" href="patient dashboard.php" aria-label="HMS patient dashboard">
    <span class="brand-mark" aria-hidden="true"><svg viewBox="0 0 36 36" fill="none"><path d="M18 2 31 6v11c0 8.5-5.3 13.7-13 17C10.3 30.7 5 25.5 5 17V6L18 2Z" fill="currentColor"/><path d="M16 8h4v7h7v4h-7v7h-4v-7H9v-4h7V8Z" fill="#0752ab"/></svg></span>
    <span><span class="brand-name">HMS</span><span class="brand-caption">Hospital Management System</span></span>
  </a>
  <div class="profile">
    <div class="avatar"><?= htmlspecialchars($currentUserAvatar, ENT_QUOTES, 'UTF-8') ?></div>
    <h2><?= $currentUserName ?></h2>
    <p>Patient ID: <?= htmlspecialchars($currentPatientNumber, ENT_QUOTES, 'UTF-8') ?></p>
    <span class="online">Online</span>
  </div>
  <nav aria-label="Patient navigation">
    <ul class="nav-list">
      <li><a class="nav-link" href="patient dashboard.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7h-6v7H4a1 1 0 0 1-1-1V10Z" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Dashboard</span></a></li>
      <li><a class="nav-link" href="patient-prescriptions.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M8 4h8a4 4 0 0 1 0 8H8a4 4 0 0 1 0-8Zm0 8h8a4 4 0 0 1 0 8H8a4 4 0 0 1 0-8Z" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">My Prescriptions</span></a></li>
      <li><a class="nav-link" href="patient-appointments.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">My Appointments</span></a></li>
      <li><a class="nav-link" href="patient-medical-records.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 3h10l4 4v14H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z" stroke="currentColor" stroke-width="2"/><path d="M14 3v5h5M8 13h8m-8 4h8" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Medical Records</span></a></li>
      <li><a class="nav-link" href="patient-billing.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="6" width="18" height="14" rx="2" stroke="currentColor" stroke-width="2"/><path d="M3 10h18m-9 4h4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Bills &amp; Payments</span></a></li>
      <li><a class="nav-link" href="patient-lab-results.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 3h6m-5 0v7l-6 10a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1l-6-10V3" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="nav-label">Lab Results</span></a></li>
      <li><a class="nav-link active" href="messages.php" aria-current="page"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 5h16v12H9l-5 4V5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 10h8m-8 4h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Messages</span><?php if ($unreadCount > 0): ?><span class="nav-count"><?= number_format($unreadCount) ?></span><?php endif; ?></a></li>
      <li><a class="nav-link" href="patient-profile-settings.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/><path d="m19 15 2 1-2 4-2-1-2 1v2h-5v-2l-2-1-2 1-2-4 2-1v-2l-2-1 2-4 2 1 2-1V6h5v2l2 1 2-1 2 4-2 1v2Z" stroke="currentColor" stroke-width="1.5"/></svg><span class="nav-label">Profile Settings</span></a></li>
    </ul>
  </nav>
  <div class="sidebar-bottom">
    <div class="sidebar-divider"></div>
    <a class="nav-link" href="logout.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5m5-4 4-4-4-4m4 4H9" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="nav-label">Logout</span></a>
  </div>
<?php else: ?>
  <a class="brand" href="admin dashboard.php">
    <div class="brand-mark"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="10" stroke="#fff" stroke-width="2"/><path d="M9 12l2 2 4-4" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></div>
    <div class="brand-name">HMS</div>
    <div class="brand-caption">Hospital Management System</div>
  </a>
  <div class="profile">
    <div class="avatar"><?= htmlspecialchars($currentUserAvatar) ?></div>
    <div><h2><?= $currentUserName ?></h2><p><?= ucfirst($currentUserRole) ?></p></div>
  </div>
  <ul class="nav-list">
    <li><a class="nav-link" href="admin dashboard.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7h-6v7H4a1 1 0 0 1-1-1V10Z" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Dashboard</span></a></li>
    <li><a class="nav-link" href="user management.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><circle cx="17" cy="9" r="2.5" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-5a5 5 0 0 1 5 5h-3" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Users Management</span></a></li>
    <li><a class="nav-link" href="department-management.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="14" y="3" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="3" y="14" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="14" y="14" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Departments</span></a></li>
    <li><a class="nav-link" href="staff-management.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="7" r="3" stroke="currentColor" stroke-width="2"/><path d="M5 21v-2a7 7 0 0 1 14 0v2H5Zm7-10v6m-3-3h6" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Staff Management</span></a></li>
    <li><a class="nav-link" href="patient-records.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 3h10l4 4v14H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z" stroke="currentColor" stroke-width="2"/><path d="M14 3v5h5M8 13h8m-8 4h8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Patient Records</span></a></li>
    <li><a class="nav-link" href="appointments.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Appointments</span></a></li>
    <li><a class="nav-link" href="billing-payments.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="6" width="18" height="14" rx="2" stroke="currentColor" stroke-width="2"/><path d="M3 10h18m-9 4h4m-12-8V4h15v2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Billing</span></a></li>
    <li><a class="nav-link" href="inventory.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 3 9 5v8l-9 5-9-5V8l9-5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="m3 8 9 5 9-5m-9 5v8" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg><span class="nav-label">Inventory</span></a></li>
    <li><a class="nav-link" href="laboratory.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 3h6m-5 0v7l-5 9a1.5 1.5 0 0 0 1.3 2h11.4a1.5 1.5 0 0 0 1.3-2l-5-9V3m-7 12h12" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="nav-label">Laboratory</span></a></li>
    <li><a class="nav-link" href="reports-analytics.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 20V11m8 9V4m8 16v-6" stroke="currentColor" stroke-width="3" stroke-linecap="round"/><path d="M2 21h20" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Reports</span></a></li>
    <li><a class="nav-link" href="system-settings.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 3 2 1 2-.3 1 2 2 1-.3 2 1 2-1 2 .3 2-2 1-1 2-2-.3-2 1-2-1-2 .3-1-2-2-1 .3-2-1-2 1-2-.3-2 2-1 1-2 2 .3 2-1Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">System Settings</span></a></li>
    <li><a class="nav-link active" href="#"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 5h16v12H9l-5 4V5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 10h8m-8 4h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Messages</span></a></li>
  </ul>
  <div class="sidebar-bottom"><div class="sidebar-divider"></div><a class="nav-link" href="logout.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5m5-4 4-4-4-4m4 4H9" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="nav-label">Logout</span></a></div>
<?php endif; ?>
</aside>

<main class="main">
  <div class="top">
    <div><h2>Messages</h2><p>Welcome back, <?= $currentUserRole === 'doctor' ? 'Dr. ' : '' ?><?= $currentUserName ?></p></div>
    <div class="top-right">
      <?php if ($currentUserRole !== 'doctor' && $currentUserRole !== 'patient'): ?>
        <label class="search-box">
          <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="11" cy="11" r="7" stroke="currentColor" stroke-width="2"/><path d="m16 16 4 4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
          <input class="search" placeholder="Search..." aria-label="Search">
        </label>
      <?php endif; ?>
      <span class="bell" role="img" aria-label="<?= $unreadCount ?> unread messages"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9Zm-8 12h4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg><i><?= $unreadCount ?></i></span>
      <b class="date-label"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg><?= date('d M Y | h:i A') ?></b>
    </div>
  </div>

  <?php if ($currentUserRole === 'patient'): ?>
    <?php if ($patientMessageFlash !== ''): ?><div class="patient-flash" role="status"><?= htmlspecialchars($patientMessageFlash, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <form class="patient-toolbar" method="get" role="search">
      <label class="patient-search"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="11" cy="11" r="6" stroke="currentColor" stroke-width="2"/><path d="m16 16 4 4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><input type="search" name="q" value="<?= htmlspecialchars((string)$search, ENT_QUOTES, 'UTF-8') ?>" placeholder="Search conversations..." aria-label="Search conversations"></label>
      <input type="hidden" name="filter" value="<?= htmlspecialchars($selectedFilter, ENT_QUOTES, 'UTF-8') ?>">
      <nav class="message-filters" aria-label="Filter conversations">
        <?php foreach (['all' => 'All', 'unread' => 'Unread', 'doctors' => 'Doctors'] as $filterKey => $filterLabel): ?>
          <a class="<?= $selectedFilter === $filterKey ? 'active' : '' ?>" href="?<?= htmlspecialchars(http_build_query(['filter' => $filterKey, 'q' => (string)$search]), ENT_QUOTES, 'UTF-8') ?>" <?= $selectedFilter === $filterKey ? 'aria-current="page"' : '' ?>><?= htmlspecialchars($filterLabel, ENT_QUOTES, 'UTF-8') ?></a>
        <?php endforeach; ?>
      </nav>
    </form>
  <?php endif; ?>

  <?php if ($currentUserRole === 'doctor'): ?>
    <form class="doctor-search" method="GET" role="search">
      <label class="search-box">
        <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="11" cy="11" r="7" stroke="currentColor" stroke-width="2"/><path d="m16 16 4 4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
        <input class="search" name="q" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>" placeholder="Search conversations by patient or message..." aria-label="Search conversations">
      </label>
    </form>
  <?php endif; ?>

  <?php if ($currentUserRole === 'doctor'): ?>
    <section class="dashboard-card-grid" aria-label="Message summary">
      <article class="dashboard-card"><span class="dashboard-card-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2" stroke="currentColor" stroke-width="2"/><path d="m4 7 8 6 8-6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="dashboard-card-copy"><h2>Unread</h2><div class="dashboard-card-value"><?= number_format($unreadCount) ?></div><a class="dashboard-card-link" href="#conversation-list">View inbox</a></div></article>
      <article class="dashboard-card"><span class="dashboard-card-icon tone-blue"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 5h16v11H9l-5 4V5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M8 9h8m-8 3h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="dashboard-card-copy"><h2>Total Conversations</h2><div class="dashboard-card-value"><?= number_format($totalChats) ?></div><a class="dashboard-card-link" href="#conversation-list">Browse conversations</a></div></article>
      <article class="dashboard-card"><span class="dashboard-card-icon tone-amber"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 12h13m-5-5 5 5-5 5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><path d="M4 5h6" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="dashboard-card-copy"><h2>Messages Sent</h2><div class="dashboard-card-value"><?= number_format($messageCounts['sent']) ?></div><a class="dashboard-card-link" href="#chat-window">View messages</a></div></article>
      <article class="dashboard-card"><span class="dashboard-card-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M19 12H6m5 5-5-5 5-5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><path d="M20 5h-6" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="dashboard-card-copy"><h2>Messages Received</h2><div class="dashboard-card-value"><?= number_format($messageCounts['received']) ?></div><a class="dashboard-card-link" href="#chat-window">View messages</a></div></article>
    </section>
  <?php elseif ($currentUserRole !== 'patient'): ?>
    <div class="stats">
      <div class="card"><div class="icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18m-12 5 2 2 4-4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></div><div><small>Unread</small><h3><?= number_format($unreadCount) ?></h3><p>New messages</p></div></div>
      <div class="card"><div class="icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="4" width="14" height="17" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 2v4m6-4v4M3 9h14m-8 4h3m-3 4h3m4-4 3 3 4-4m-4 4V9" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></div><div><small>Total Conversations</small><h3><?= number_format($totalChats) ?></h3><p class="green">Active conversations</p></div></div>
    </div>
  <?php endif; ?>

  <div class="chat-wrap">
    <section class="chat-list" id="conversation-list">
      <h3><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="11" cy="11" r="7" stroke="currentColor" stroke-width="2"/><path d="m16 16 4 4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>Search Messages</h3>
      <form method="GET" role="search" class="chat-search-wrap">
        <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="11" cy="11" r="7" stroke="currentColor" stroke-width="2"/><path d="m16 16 4 4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
        <input class="chat-search" name="q" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>" placeholder="Search conversations..." aria-label="Search conversations">
      </form>
      <?php if (empty($partners)): ?>
        <div style="padding:20px;color:#6b7280;font-size:13px;text-align:center">No conversations yet.</div>
      <?php else: foreach ($partners as $p): ?>
        <?php
        $pNameParts = explode(' ', $p['full_name']);
        $pAvatar = strtoupper(($pNameParts[0][0] ?? 'U') . ($pNameParts[1][0] ?? 'U'));
        $activeClass = $p['full_name'] === $activeName ? ' active' : '';
        $badge = $p['unread_count'] > 0 ? '<span class="badge">' . (int)$p['unread_count'] . '</span>' : '';
        $lastMessage = trim((string)($p['last_message'] ?? ''));
        ?>
        <a class="person<?= $activeClass ?>" href="?<?= htmlspecialchars(http_build_query(['chat' => $p['full_name'], 'q' => (string)$search, 'filter' => $selectedFilter]), ENT_QUOTES, 'UTF-8') ?>">
          <div class="avatar-small" style="width:48px;height:48px;border-radius:50%;color:#fff;background:#e58a42;display:grid;place-items:center;font-size:12px;font-weight:700;flex:0 0"><?= htmlspecialchars($pAvatar) ?></div>
          <div class="meta"><b><?= htmlspecialchars($p['full_name'], ENT_QUOTES, 'UTF-8') ?></b><p><?= htmlspecialchars($lastMessage !== '' ? $lastMessage : ucfirst($p['role']), ENT_QUOTES, 'UTF-8') ?></p></div>
          <div class="time"><?= date('h:i A', strtotime($p['last_message_at'])) ?><br><?= $badge ?></div>
        </a>
      <?php endforeach; endif; ?>
    </section>

    <section class="chat-window" id="chat-window">
      <div class="chat-head">
        <?php if ($activePartner): ?>
          <div class="avatar-small" style="width:48px;height:48px;border-radius:50%;color:#fff;background:#e58a42;display:grid;place-items:center;font-size:12px;font-weight:700;flex:0 0"><?= htmlspecialchars($partnerAvatar) ?></div>
          <div class="name"><b><?= htmlspecialchars($activePartner['full_name'], ENT_QUOTES, 'UTF-8') ?></b><p><?= htmlspecialchars(ucfirst($activePartner['role']), ENT_QUOTES, 'UTF-8') ?> · Conversation</p></div>
        <?php else: ?>
          <div style="width:48px;height:48px;border-radius:50%;color:#fff;background:#e58a42;display:grid;place-items:center;font-size:12px;font-weight:700;flex:0 0">—</div>
          <div class="name"><b>Select a conversation</b><p>Choose a contact from the list</p></div>
        <?php endif; ?>
      </div>
      <div class="messages">
        <?php if (empty($messages)): ?>
          <div style="color:#6b7280;font-size:13px;text-align:center;padding-top:40px">No messages yet. Start a conversation.</div>
        <?php else: foreach ($messages as $m): ?>
          <?php
          $isOut = (int)$m['sender_id'] === $currentUserId;
          $senderName = htmlspecialchars($m['sender_name'] ?? '', ENT_QUOTES);
          ?>
          <div class="msg <?= $isOut ? 'out' : 'in' ?>">
            <?= $isOut
              ? htmlspecialchars($m['body'], ENT_QUOTES, 'UTF-8')
              : ($currentUserRole === 'doctor'
                ? htmlspecialchars($m['body'], ENT_QUOTES, 'UTF-8')
                : '<strong>' . $senderName . ':</strong> ' . htmlspecialchars($m['body'], ENT_QUOTES, 'UTF-8')) ?>
            <small><?= date('h:i A', strtotime($m['created_at'])) ?></small>
          </div>
        <?php endforeach; endif; ?>
      </div>
      <?php if ($activePartner): ?>
        <form class="input-row" method="POST">
          <input name="message" placeholder="Type a message..." aria-label="Message to <?= htmlspecialchars($activePartner['full_name'], ENT_QUOTES, 'UTF-8') ?>" required>
          <button type="submit"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m22 2-7 20-4-9-9-4 20-7ZM22 2 11 13" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg><span>Send</span></button>
        </form>
      <?php endif; ?>
    </section>
  </div>
  <?php if (in_array($currentUserRole, ['doctor', 'patient'], true)): ?>
    <footer class="page-footer">© <?= date('Y') ?> Hospital Management System. All rights reserved.</footer>
  <?php endif; ?>
</main>

<script>
  const messageList = document.querySelector(".messages");
  if (messageList) messageList.scrollTop = messageList.scrollHeight;
</script>
</body>
</html>
