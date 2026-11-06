<?php

declare(strict_types=1);

$config = require dirname(__DIR__) . '/app/bootstrap.php';

function fail_download(int $status): never
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=UTF-8');
    echo $status === 404 ? "Download not found\n" : "Download unavailable\n";
    exit;
}

$token = (string)($_GET['token'] ?? '');
if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
    fail_download(404);
}
$stmt = $pdo->prepare(
    "SELECT * FROM admin_download_tokens
     WHERE token_hash=? AND expires_at>=? AND used_count<max_uses
     LIMIT 1"
);
$stmt->execute([hash('sha256', $token), gmdate('c')]);
$row = $stmt->fetch();
if (!$row) {
    fail_download(404);
}

$root = realpath($config['downloadDir']);
$file = realpath($config['downloadDir'] . '/' . $row['file_name']);
if ($root === false || $file === false || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !is_file($file)) {
    fail_download(404);
}

$pdo->beginTransaction();
try {
    $upd = $pdo->prepare(
        'UPDATE admin_download_tokens SET used_count=used_count+1
         WHERE id=? AND used_count<max_uses AND expires_at>=?'
    );
    $upd->execute([(int)$row['id'], gmdate('c')]);
    if ($upd->rowCount() !== 1) {
        $pdo->rollBack();
        fail_download(404);
    }
    $pdo->prepare(
        'INSERT INTO admin_audit(actor_id,action,target_type,target_id,details_json,ip,user_agent,created_at)
         VALUES(?,?,?,?,?,?,?,?)'
    )->execute([
        (int)$row['created_by'],
        'download_used',
        'download_token',
        (string)$row['id'],
        json_encode(['file' => $row['file_name']], JSON_UNESCAPED_SLASHES),
        substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64),
        substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500),
        gmdate('c'),
    ]);
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('download token update failed: ' . $e->getMessage());
    fail_download(503);
}

$size = filesize($file);
$start = 0;
$end = $size - 1;
$status = 200;
$range = (string)($_SERVER['HTTP_RANGE'] ?? '');
if ($range !== '' && preg_match('/^bytes=(\d*)-(\d*)$/', $range, $matches) === 1) {
    if ($matches[1] !== '') {
        $start = (int)$matches[1];
    }
    if ($matches[2] !== '') {
        $end = (int)$matches[2];
    }
    if ($matches[1] === '' && $matches[2] !== '') {
        $suffix = max(1, (int)$matches[2]);
        $start = max(0, $size - $suffix);
        $end = $size - 1;
    }
    if ($start < 0 || $start > $end || $end >= $size) {
        header('Content-Range: bytes */' . $size);
        fail_download(416);
    }
    $status = 206;
}

$length = $end - $start + 1;
http_response_code($status);
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . basename($file) . '"');
header('Content-Length: ' . $length);
header('Accept-Ranges: bytes');
header('Cache-Control: private, no-store');
if ($status === 206) {
    header("Content-Range: bytes {$start}-{$end}/{$size}");
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
    exit;
}
$handle = fopen($file, 'rb');
if ($handle === false) {
    exit;
}
fseek($handle, $start);
$remaining = $length;
while ($remaining > 0 && !feof($handle)) {
    $chunk = fread($handle, min(1024 * 1024, $remaining));
    if ($chunk === false || $chunk === '') {
        break;
    }
    echo $chunk;
    flush();
    $remaining -= strlen($chunk);
}
fclose($handle);
