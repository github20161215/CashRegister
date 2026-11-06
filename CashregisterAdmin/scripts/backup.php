<?php

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

$backupDir = rtrim(env_or_default('LSF_ADMIN_BACKUP_DIR', '/backups'), '/\\');
if (!is_dir($backupDir) && !mkdir($backupDir, 0700, true) && !is_dir($backupDir)) {
    throw new RuntimeException('Cannot create admin backup directory');
}

$timestamp = gmdate('Ymd-His');
$target = $backupDir . '/admin-' . $timestamp . '.sqlite';
$quotedTarget = str_replace("'", "''", $target);
$pdo->exec("VACUUM INTO '{$quotedTarget}'");
@chmod($target, 0600);

$keepSeconds = 30 * 86400;
foreach (glob($backupDir . '/admin-*.sqlite') ?: [] as $file) {
    if (is_file($file) && filemtime($file) < time() - $keepSeconds) {
        @unlink($file);
    }
}

echo 'ADMIN_BACKUP=' . $target . "\n";
echo 'SHA256=' . hash_file('sha256', $target) . "\n";
