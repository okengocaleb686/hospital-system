<?php
require_once __DIR__ . '/nurse-page-common.php';

$contactsStmt = $pdo->prepare(
    "SELECT u.id, u.full_name, u.role,
            (SELECT MAX(m.created_at)
             FROM messages m
             WHERE (m.sender_id = u.id AND m.recipient_id = ?)
                OR (m.sender_id = ? AND m.recipient_id = u.id)) AS last_message_at,
            (SELECT m.body
             FROM messages m
             WHERE (m.sender_id = u.id AND m.recipient_id = ?)
                OR (m.sender_id = ? AND m.recipient_id = u.id)
             ORDER BY m.created_at DESC, m.id DESC LIMIT 1) AS last_message,
            (SELECT COUNT(*) FROM messages m
             WHERE m.sender_id = u.id AND m.recipient_id = ? AND m.read_at IS NULL) AS unread_count
     FROM users u
     WHERE u.id <> ? AND u.role IN ('admin', 'doctor', 'nurse', 'staff')
     ORDER BY last_message_at IS NULL, last_message_at DESC, u.full_name"
);
$contactsStmt->execute([$nurseUserId, $nurseUserId, $nurseUserId, $nurseUserId, $nurseUserId, $nurseUserId]);
$contacts = $contactsStmt->fetchAll();
$contactsById = [];
foreach ($contacts as $contact) {
    $contactsById[(int)$contact['id']] = $contact;
}

$search = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
$visibleContacts = array_values(array_filter($contacts, static function ($contact) use ($search) {
    return $search === ''
        || stripos($contact['full_name'], $search) !== false
        || stripos($contact['role'], $search) !== false
        || stripos((string)($contact['last_message'] ?? ''), $search) !== false;
}));
$activeId = filter_var($_GET['chat'] ?? null, FILTER_VALIDATE_INT);
$activePartner = $activeId && isset($contactsById[$activeId]) ? $contactsById[$activeId] : null;
if (!$activePartner && $contacts) {
    $activePartner = $contacts[0];
    $activeId = (int)$activePartner['id'];
}
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (!nurse_valid_csrf()) {
        http_response_code(400);
        $error = 'Your form session expired. Reload the page and try again.';
    } elseif ($action === 'send') {
        $recipientId = filter_var($_POST['recipient_id'] ?? null, FILTER_VALIDATE_INT);
        $body = is_string($_POST['body'] ?? null) ? trim($_POST['body']) : '';
        if (!$recipientId || !isset($contactsById[$recipientId]) || $recipientId === $nurseUserId
            || $body === '' || strlen($body) > 5000) {
            $error = 'Choose a valid staff recipient and enter a message of 1–5,000 characters.';
        } else {
            $sendStmt = $pdo->prepare(
                'INSERT INTO messages (sender_id, recipient_id, body, created_at)
                 VALUES (?, ?, ?, CURRENT_TIMESTAMP)'
            );
            $sendStmt->execute([$nurseUserId, $recipientId, $body]);
            header('Location: nurse-messages.php?' . http_build_query(['chat' => $recipientId]));
            exit;
        }
    }
}

if ($activePartner) {
    $markRead = $pdo->prepare(
        'UPDATE messages SET read_at = CURRENT_TIMESTAMP
         WHERE sender_id = ? AND recipient_id = ? AND read_at IS NULL'
    );
    $markRead->execute([$activeId, $nurseUserId]);
    $messageStmt = $pdo->prepare(
        'SELECT m.id, m.sender_id, m.recipient_id, m.body, m.created_at, u.full_name AS sender_name
         FROM messages m
         JOIN users u ON u.id = m.sender_id
         WHERE (m.sender_id = ? AND m.recipient_id = ?)
            OR (m.sender_id = ? AND m.recipient_id = ?)
         ORDER BY m.created_at, m.id
         LIMIT 500'
    );
    $messageStmt->execute([$nurseUserId, $activeId, $activeId, $nurseUserId]);
    $conversation = $messageStmt->fetchAll();
} else {
    $conversation = [];
}

$countsStmt = $pdo->prepare(
    'SELECT COUNT(CASE WHEN sender_id = ? THEN 1 END) AS sent_count,
            COUNT(CASE WHEN recipient_id = ? THEN 1 END) AS received_count
     FROM messages WHERE sender_id = ? OR recipient_id = ?'
);
$countsStmt->execute([$nurseUserId, $nurseUserId, $nurseUserId, $nurseUserId]);
$messageCounts = $countsStmt->fetch() ?: ['sent_count' => 0, 'received_count' => 0];
$unreadTotalStmt = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE recipient_id = ? AND read_at IS NULL');
$unreadTotalStmt->execute([$nurseUserId]);
$unreadTotal = (int)$unreadTotalStmt->fetchColumn();

nurse_page_header('Messages', 'messages');
?>
<section class="stats-grid" aria-label="Message summary">
  <article class="stat-card"><span class="stat-icon">▤</span><div class="stat-copy"><span>Staff Contacts</span><strong><?= number_format(count($contacts)) ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon red">✉</span><div class="stat-copy"><span>Unread Messages</span><strong><?= number_format($unreadTotal) ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon green">↗</span><div class="stat-copy"><span>Messages Sent</span><strong><?= number_format((int)$messageCounts['sent_count']) ?></strong></div></article>
  <article class="stat-card"><span class="stat-icon">↙</span><div class="stat-copy"><span>Messages Received</span><strong><?= number_format((int)$messageCounts['received_count']) ?></strong></div></article>
</section>
<?php if ($error !== ''): ?><div class="flash error" role="alert"><?= nurse_h($error) ?></div><?php endif; ?>
<section class="message-layout" aria-label="Staff messages">
  <aside class="message-list">
    <div class="message-list-head"><h2>Conversations</h2><p>Choose a hospital staff member to message</p>
      <form method="get" class="toolbar" style="margin:10px 0 0"><label class="search-field"><span aria-hidden="true">⌕</span><input type="search" name="q" value="<?= nurse_h($search) ?>" placeholder="Search contacts"></label><?php if ($activePartner): ?><input type="hidden" name="chat" value="<?= (int)$activeId ?>"><?php endif; ?></form>
    </div>
    <?php if (!$visibleContacts): ?><div class="empty-state">No staff contacts found.</div>
    <?php else: foreach ($visibleContacts as $contact):
        $contactId = (int)$contact['id'];
        $parts = preg_split('/\s+/', trim($contact['full_name']), -1, PREG_SPLIT_NO_EMPTY);
        $avatar = strtoupper(substr($parts[0] ?? 'U', 0, 1) . substr($parts[1] ?? '', 0, 1));
    ?>
      <a class="message-partner<?= $activeId === $contactId ? ' active' : '' ?>" href="?<?= http_build_query(['chat' => $contactId, 'q' => $search]) ?>">
        <span class="avatar-small"><?= nurse_h($avatar) ?></span>
        <span class="partner-meta"><strong><?= nurse_h($contact['full_name']) ?></strong><span><?= nurse_h($contact['last_message'] ?? ucfirst($contact['role'])) ?></span></span>
        <?php if ((int)$contact['unread_count'] > 0): ?><span class="nav-count"><?= number_format((int)$contact['unread_count']) ?></span><?php endif; ?>
      </a>
    <?php endforeach; endif; ?>
  </aside>
  <section class="chat-panel">
    <?php if (!$activePartner): ?>
      <div class="empty-state">No staff accounts are available to message.</div>
    <?php else:
        $activeParts = preg_split('/\s+/', trim($activePartner['full_name']), -1, PREG_SPLIT_NO_EMPTY);
        $activeAvatar = strtoupper(substr($activeParts[0] ?? 'U', 0, 1) . substr($activeParts[1] ?? '', 0, 1));
    ?>
      <header class="chat-head"><span class="avatar-small"><?= nurse_h($activeAvatar) ?></span><div><h2><?= nurse_h($activePartner['full_name']) ?></h2><p><?= nurse_h(ucfirst($activePartner['role'])) ?> · Hospital staff</p></div></header>
      <div class="chat-body" id="chat-body">
        <?php if (!$conversation): ?><div class="empty-state">Start a conversation with <?= nurse_h($activePartner['full_name']) ?>.</div><?php endif; ?>
        <?php foreach ($conversation as $message): $sent = (int)$message['sender_id'] === $nurseUserId; ?>
          <article class="chat-message<?= $sent ? ' sent' : '' ?>"><?= nl2br(nurse_h($message['body'])) ?><time><?= nurse_h(date('d M Y, h:i A', strtotime($message['created_at']))) ?></time></article>
        <?php endforeach; ?>
      </div>
      <form class="chat-compose" method="post">
        <input type="hidden" name="csrf_token" value="<?= nurse_h($csrfToken) ?>"><input type="hidden" name="action" value="send"><input type="hidden" name="recipient_id" value="<?= (int)$activeId ?>">
        <textarea name="body" maxlength="5000" rows="2" placeholder="Write a message..." required aria-label="Message"></textarea>
        <button class="button button-primary" type="submit">Send</button>
      </form>
    <?php endif; ?>
  </section>
</section>
<script>
const chatBody=document.getElementById('chat-body');
if(chatBody)chatBody.scrollTop=chatBody.scrollHeight;
</script>
<?php nurse_page_footer(); ?>
