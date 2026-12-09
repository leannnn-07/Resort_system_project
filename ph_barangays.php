<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=UTF-8');

$code = trim((string)($_GET['code'] ?? ''));
if (!preg_match('/^\d{9}$/', $code)) {
    echo '[]';
    exit;
}

$cacheDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vista_ph_brgy';
if (!is_dir($cacheDir)) {
    @mkdir($cacheDir, 0755, true);
}
$cacheFile = $cacheDir . DIRECTORY_SEPARATOR . $code . '.json';

if (is_file($cacheFile) && (time() - (int)filemtime($cacheFile)) < 86400 * 30) {
    readfile($cacheFile);
    exit;
}

$url = 'https://psgc.gitlab.io/api/cities-municipalities/' . $code . '/barangays/';
$ctx = stream_context_create(['http' => ['timeout' => 10, 'user_agent' => 'VistaPH/1.0']]);
$raw = @file_get_contents($url, false, $ctx);
if (!$raw) {
    echo '[]';
    exit;
}

$rows = json_decode($raw, true);
if (!is_array($rows)) {
    echo '[]';
    exit;
}

$names = [];
foreach ($rows as $b) {
    $n = trim((string)($b['name'] ?? ''));
    if ($n !== '') {
        $names[] = $n;
    }
}
natcasesort($names);
$out = json_encode(array_values($names), JSON_UNESCAPED_UNICODE);
if ($out !== false) {
    @file_put_contents($cacheFile, $out);
    echo $out;
} else {
    echo '[]';
}
