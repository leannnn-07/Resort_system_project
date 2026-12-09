<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

header('Content-Type: application/json; charset=UTF-8');

$rid = (int)($_REQUEST['resort_id'] ?? 0);
$r   = $rid > 0 ? resort_by_id($pdo, $rid) : null;
if (!$r) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Resort not found.']);
    exit;
}

$guestId = (int)($_SESSION['guest_id'] ?? 0);
$guestRow = null;
if ($guestId > 0) {
    $gSt = $pdo->prepare('SELECT guest_id, first_name, middle_name, last_name, email FROM guest WHERE guest_id = ? AND archived_at IS NULL');
    $gSt->execute([$guestId]);
    $guestRow = $gSt->fetch() ?: null;
    if (!$guestRow) {
        $guestId = 0;
    }
}

$tok = (string)($_COOKIE['vista_chat_tok'] ?? '');
if (!preg_match('/^[a-f0-9]{32}$/', $tok)) {
    $tok = (string)($_SESSION['chat_tok'] ?? '');
    if (!preg_match('/^[a-f0-9]{32}$/', $tok)) {
        $tok = bin2hex(random_bytes(16));
    }
}
$_SESSION['chat_tok'] = $tok;
if (!headers_sent()) {
    setcookie('vista_chat_tok', $tok, [
        'expires'  => time() + 86400 * 30,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function find_guest_thread(PDO $pdo, int $rid, int $guestId, string $tok): ?array
{
    if ($guestId > 0) {
        $st = $pdo->prepare('SELECT * FROM chat_thread WHERE resort_id = ? AND guest_id = ? ORDER BY thread_id DESC LIMIT 1');
        $st->execute([$rid, $guestId]);
        if ($row = $st->fetch()) {
            return $row;
        }
    }
    $st = $pdo->prepare('SELECT * FROM chat_thread WHERE resort_id = ? AND session_token = ? ORDER BY thread_id DESC LIMIT 1');
    $st->execute([$rid, $tok]);
    $row = $st->fetch() ?: null;
    if ($row && $guestId > 0 && empty($row['guest_id'])) {
        $pdo->prepare('UPDATE chat_thread SET guest_id = ? WHERE thread_id = ?')->execute([$guestId, (int)$row['thread_id']]);
        $row['guest_id'] = $guestId;
    }
    return $row;
}

$action = (string)($_REQUEST['action'] ?? 'poll');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'send') {
    csrf_check();
    $body = trim((string)($_POST['body'] ?? ''));
    if ($body === '' || mb_strlen($body) > 1000) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => 'Enter a message (up to 1000 characters).']);
        exit;
    }

    $thread = find_guest_thread($pdo, $rid, $guestId, $tok);
    if (!$thread) {
        if ($guestRow) {
            $vName  = format_full_name((string)$guestRow['first_name'], (string)($guestRow['middle_name'] ?? ''), (string)$guestRow['last_name']);
            $vEmail = (string)$guestRow['email'];
        } else {
            $vName  = trim((string)($_POST['visitor_name'] ?? ''));
            $vEmail = strtolower(trim((string)($_POST['visitor_email'] ?? '')));
            if ($vName === '' || mb_strlen($vName) > 120) {
                http_response_code(422);
                echo json_encode(['ok' => false, 'error' => 'Please enter your name before starting a chat.']);
                exit;
            }
            if ($vEmail !== '' && !filter_var($vEmail, FILTER_VALIDATE_EMAIL)) {
                http_response_code(422);
                echo json_encode(['ok' => false, 'error' => 'Enter a valid email address or leave it blank.']);
                exit;
            }
        }
        $insT = $pdo->prepare(
            "INSERT INTO chat_thread (resort_id, guest_id, session_token, visitor_name, visitor_email, status, last_message_at, unread_for_staff, unread_for_guest)
             VALUES (?, ?, ?, ?, ?, 'Open', NOW(), 1, 0)"
        );
        $insT->execute([$rid, $guestId > 0 ? $guestId : null, $tok, $vName, $vEmail !== '' ? $vEmail : null]);
        $threadId   = (int)$pdo->lastInsertId();
        $senderName = $vName;
    } else {
        $threadId   = (int)$thread['thread_id'];
        $senderName = (string)$thread['visitor_name'];
        $pdo->prepare("UPDATE chat_thread SET status = 'Open', last_message_at = NOW(), unread_for_staff = 1, unread_for_guest = 0 WHERE thread_id = ?")
            ->execute([$threadId]);
    }

    $insM = $pdo->prepare(
        "INSERT INTO chat_message (thread_id, sender_type, sender_id, sender_name, body)
         VALUES (?, 'guest', ?, ?, ?)"
    );
    $insM->execute([$threadId, $guestId > 0 ? $guestId : null, $senderName, $body]);
    $msgId = (int)$pdo->lastInsertId();

    $mRow = $pdo->prepare('SELECT message_id, sender_type, sender_name, body, created_at FROM chat_message WHERE message_id = ?');
    $mRow->execute([$msgId]);
    $msg = $mRow->fetch();

    echo json_encode([
        'ok'        => true,
        'thread_id' => $threadId,
        'message'   => $msg,
    ]);
    exit;
}

// Poll messages
$after  = max(0, (int)($_GET['after'] ?? 0));
$isOpen = !empty($_GET['open']);
$thread = find_guest_thread($pdo, $rid, $guestId, $tok);

if (!$thread) {
    echo json_encode(['ok' => true, 'thread_id' => 0, 'status' => 'Open', 'unread' => 0, 'messages' => []]);
    exit;
}

$tid = (int)$thread['thread_id'];
if ($isOpen && (int)$thread['unread_for_guest'] === 1) {
    $pdo->prepare('UPDATE chat_thread SET unread_for_guest = 0 WHERE thread_id = ?')->execute([$tid]);
    $thread['unread_for_guest'] = 0;
}

$st = $pdo->prepare('SELECT message_id, sender_type, sender_name, body, created_at FROM chat_message WHERE thread_id = ? AND message_id > ? ORDER BY message_id ASC LIMIT 100');
$st->execute([$tid, $after]);

echo json_encode([
    'ok'        => true,
    'thread_id' => $tid,
    'status'    => (string)$thread['status'],
    'unread'    => (int)$thread['unread_for_guest'],
    'messages'  => $st->fetchAll(),
]);
