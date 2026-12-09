<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/layout.php';

$staffMember = require_login($pdo, false, 'staff');
$RID         = (int)$resort['resort_id'];
$self        = 'messages.php';

// AJAX polling for live thread updates
if (($_GET['ajax'] ?? '') === 'poll') {
    header('Content-Type: application/json; charset=UTF-8');
    $tid   = (int)($_GET['thread'] ?? 0);
    $after = max(0, (int)($_GET['after'] ?? 0));
    if ($tid <= 0) {
        echo json_encode(['ok' => false, 'messages' => []]);
        exit;
    }
    $chk = $pdo->prepare('SELECT status FROM chat_thread WHERE thread_id = ? AND resort_id = ?');
    $chk->execute([$tid, $RID]);
    $tRow = $chk->fetch();
    if (!$tRow) {
        echo json_encode(['ok' => false, 'messages' => []]);
        exit;
    }
    $pdo->prepare('UPDATE chat_thread SET unread_for_staff = 0 WHERE thread_id = ? AND resort_id = ?')->execute([$tid, $RID]);
    $st = $pdo->prepare('SELECT message_id, sender_type, sender_name, body, created_at FROM chat_message WHERE thread_id = ? AND message_id > ? ORDER BY message_id ASC LIMIT 100');
    $st->execute([$tid, $after]);
    echo json_encode(['ok' => true, 'status' => $tRow['status'], 'messages' => $st->fetchAll()]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $tid    = (int)($_POST['thread_id'] ?? 0);
    $isAjax = !empty($_POST['ajax']);

    try {
        if ($tid <= 0) {
            throw new RuntimeException('Select a conversation.');
        }
        $chk = $pdo->prepare('SELECT * FROM chat_thread WHERE thread_id = ? AND resort_id = ?');
        $chk->execute([$tid, $RID]);
        $tRow = $chk->fetch();
        if (!$tRow) {
            throw new RuntimeException('Conversation not found.');
        }

        if ($action === 'reply') {
            $body = trim((string)($_POST['body'] ?? ''));
            if ($body === '' || mb_strlen($body) > 1000) {
                throw new RuntimeException('Enter a reply (up to 1000 characters).');
            }
            $sName = (string)($staffMember['full_name'] ?? 'Resort Staff');
            $pdo->prepare(
                "INSERT INTO chat_message (thread_id, sender_type, sender_id, sender_name, body)
                 VALUES (?, 'staff', ?, ?, ?)"
            )->execute([$tid, (int)$staffMember['staff_id'], $sName, $body]);
            $msgId = (int)$pdo->lastInsertId();
            $pdo->prepare("UPDATE chat_thread SET status = 'Open', last_message_at = NOW(), unread_for_staff = 0, unread_for_guest = 1 WHERE thread_id = ?")
                ->execute([$tid]);

            if ($isAjax) {
                header('Content-Type: application/json; charset=UTF-8');
                $m = $pdo->prepare('SELECT message_id, sender_type, sender_name, body, created_at FROM chat_message WHERE message_id = ?');
                $m->execute([$msgId]);
                echo json_encode(['ok' => true, 'message' => $m->fetch()]);
                exit;
            }
        } elseif ($action === 'toggle_status') {
            $nextSt = $tRow['status'] === 'Resolved' ? 'Open' : 'Resolved';
            $pdo->prepare('UPDATE chat_thread SET status = ?, unread_for_staff = 0 WHERE thread_id = ?')->execute([$nextSt, $tid]);
            flash("Conversation marked as $nextSt.");
        }
    } catch (RuntimeException $e) {
        if ($isAjax) {
            header('Content-Type: application/json; charset=UTF-8');
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
            exit;
        }
        flash($e->getMessage(), 'error');
    }
    redirect($self . '?thread=' . $tid);
}

$q      = trim((string)($_GET['q'] ?? ''));
$status = (string)($_GET['status'] ?? '');
if (!in_array($status, ['Open', 'Resolved'], true)) {
    $status = '';
}

$where  = ['t.resort_id = ?'];
$params = [$RID];
if ($status !== '') {
    $where[]  = 't.status = ?';
    $params[] = $status;
}
if ($q !== '') {
    $like     = '%' . $q . '%';
    $where[]  = '(t.visitor_name LIKE ? OR COALESCE(t.visitor_email, \'\') LIKE ?)';
    $params[] = $like;
    $params[] = $like;
}

$st = $pdo->prepare(
    "SELECT t.*,
            (SELECT m.body FROM chat_message m WHERE m.thread_id = t.thread_id ORDER BY m.message_id DESC LIMIT 1) AS last_body
       FROM chat_thread t
      WHERE " . implode(' AND ', $where) . "
      ORDER BY t.unread_for_staff DESC, t.last_message_at DESC, t.thread_id DESC
      LIMIT 100"
);
$st->execute($params);
$threads = $st->fetchAll();

$activeTid = (int)($_GET['thread'] ?? 0);
if ($activeTid <= 0 && $threads) {
    $activeTid = (int)$threads[0]['thread_id'];
}

$activeThread = null;
$messages     = [];
if ($activeTid > 0) {
    $at = $pdo->prepare('SELECT * FROM chat_thread WHERE thread_id = ? AND resort_id = ?');
    $at->execute([$activeTid, $RID]);
    $activeThread = $at->fetch() ?: null;
    if ($activeThread) {
        if ((int)$activeThread['unread_for_staff'] === 1) {
            $pdo->prepare('UPDATE chat_thread SET unread_for_staff = 0 WHERE thread_id = ?')->execute([$activeTid]);
            $activeThread['unread_for_staff'] = 0;
        }
        $ms = $pdo->prepare('SELECT message_id, sender_type, sender_name, body, created_at FROM chat_message WHERE thread_id = ? ORDER BY message_id ASC LIMIT 200');
        $ms->execute([$activeTid]);
        $messages = $ms->fetchAll();
    }
}

$lastMsgId = $messages ? (int)end($messages)['message_id'] : 0;

admin_start('Customer messages', 'messages');
admin_head('Customer messages', 'Live customer service inquiries for ' . $resort['name'] . '.');
?>

<form method="get" class="filters" role="search">
  <input type="search" name="q" value="<?= h($q) ?>" placeholder="Search guest name or email…" aria-label="Search conversations" maxlength="80">
  <select name="status" aria-label="Status" onchange="this.form.submit()">
    <option value="">All conversations</option>
    <option value="Open"<?= $status === 'Open' ? ' selected' : '' ?>>Open</option>
    <option value="Resolved"<?= $status === 'Resolved' ? ' selected' : '' ?>>Resolved</option>
  </select>
  <button class="btn primary" type="submit">Filter</button>
  <?php if ($q !== '' || $status !== ''): ?><a class="btn" href="<?= h($self) ?>">Clear</a><?php endif; ?>
</form>

<div class="chat-inbox">
  <aside class="panel flush chat-list" aria-label="Conversations">
    <?php if (!$threads): ?>
      <p class="empty">No customer messages yet. Guests browsing <?= h($resort['name']) ?> can message your team anytime.</p>
    <?php else: ?>
      <?php foreach ($threads as $t):
          $tid = (int)$t['thread_id'];
          $isAct = $tid === $activeTid;
          $unread = (int)$t['unread_for_staff'] === 1 && !$isAct;
      ?>
        <a class="chat-item<?= $isAct ? ' is-active' : '' ?><?= $unread ? ' is-unread' : '' ?>" href="<?= h($self . '?thread=' . $tid) ?>">
          <div class="chat-item-top">
            <strong><?= h($t['visitor_name']) ?></strong>
            <span class="badge <?= $t['status'] === 'Resolved' ? 'confirmed' : 'pending' ?>"><?= h($t['status']) ?></span>
          </div>
          <p class="chat-item-prev"><?= h(mb_strimwidth((string)($t['last_body'] ?? ''), 0, 68, '…')) ?></p>
          <small class="muted"><?= h(date('M j, g:i A', strtotime((string)$t['last_message_at']))) ?></small>
        </a>
      <?php endforeach; ?>
    <?php endif; ?>
  </aside>

  <section class="panel chat-pane" aria-label="Conversation thread"
           data-admin-chat
           data-thread-id="<?= (int)($activeThread['thread_id'] ?? 0) ?>"
           data-last-id="<?= $lastMsgId ?>">
    <?php if (!$activeThread): ?>
      <p class="empty">Select a conversation on the left to read and reply.</p>
    <?php else: ?>
      <div class="chat-pane-head">
        <div>
          <h2><?= h($activeThread['visitor_name']) ?></h2>
          <p class="muted"><?= !empty($activeThread['visitor_email']) ? h($activeThread['visitor_email']) . ' · ' : '' ?>Started <?= h(date('M j, Y g:i A', strtotime((string)$activeThread['created_at']))) ?></p>
        </div>
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="toggle_status">
          <input type="hidden" name="thread_id" value="<?= (int)$activeThread['thread_id'] ?>">
          <button class="btn sm" type="submit"><?= $activeThread['status'] === 'Resolved' ? 'Reopen' : 'Mark resolved' ?></button>
        </form>
      </div>

      <div class="chat-log" data-chat-log>
        <?php foreach ($messages as $m): $isStaff = $m['sender_type'] === 'staff'; ?>
          <div class="chat-msg <?= $isStaff ? 'is-me' : 'is-them' ?>" data-msg-id="<?= (int)$m['message_id'] ?>">
            <div class="chat-bubble"><?= nl2br(h($m['body'])) ?></div>
            <small class="chat-meta"><?= h($m['sender_name']) ?> · <?= h(date('g:i A', strtotime((string)$m['created_at']))) ?></small>
          </div>
        <?php endforeach; ?>
      </div>

      <form method="post" class="chat-compose" data-admin-chat-form>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="reply">
        <input type="hidden" name="thread_id" value="<?= (int)$activeThread['thread_id'] ?>">
        <textarea name="body" rows="2" maxlength="1000" required placeholder="Reply to <?= h($activeThread['visitor_name']) ?>…"></textarea>
        <button class="btn primary" type="submit">Send reply</button>
      </form>
    <?php endif; ?>
  </section>
</div>
<?php admin_end(); ?>
