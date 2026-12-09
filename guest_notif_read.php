<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false]);
    exit;
}

csrf_check();
$_SESSION['guest_notif_seen_at'] = date('Y-m-d H:i:s');
echo json_encode(['ok' => true]);
