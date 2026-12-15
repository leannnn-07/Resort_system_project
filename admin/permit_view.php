<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/layout.php';

$staffMember = require_login($pdo, true);
$isl         = super_island_scope($staffMember);
$appId = (int)($_GET['id'] ?? 0);
$doc   = (string)($_GET['doc'] ?? 'permit') === 'id' ? 'id' : 'permit';

if ($appId <= 0) {
    http_response_code(404);
    exit('Not found');
}

$st = $pdo->prepare('SELECT island_group, permit_file, valid_id_file FROM resort_application WHERE app_id = ?');
$st->execute([$appId]);
$row = $st->fetch();

$fileCol = $doc === 'id' ? 'valid_id_file' : 'permit_file';
if (!$row || empty($row[$fileCol])) {
    http_response_code(404);
    exit($doc === 'id' ? 'Valid ID document not found' : 'Permit document not found');
}
if ($isl !== null && $row['island_group'] !== $isl) {
    http_response_code(403);
    exit('Forbidden');
}

$file = basename((string)$row[$fileCol]);
$path = __DIR__ . '/../uploads/permits/' . $file;
if (!is_file($path)) {
    http_response_code(404);
    exit('File missing');
}

$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
$mime = [
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png'  => 'image/png',
    'webp' => 'image/webp',
    'pdf'  => 'application/pdf',
][$ext] ?? 'application/octet-stream';

header('Content-Type: ' . $mime);
header('Content-Disposition: inline; filename="' . $file . '"');
header('X-Content-Type-Options: nosniff');
header('Content-Length: ' . filesize($path));
readfile($path);
exit;
