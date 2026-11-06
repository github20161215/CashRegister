<?php

/**
 * 数据库连接配置模板
 *
 * 使用方式：
 *   cp config/db.example.php config/db.php
 * 生产环境优先读取容器/服务环境变量；离线一体包读取
 *   %ProgramData%\Lishoufu\config\offline.env
 * 不得把真实密码写入本文件或仓库。
 */
$offlineEnv = getenv('LSF_OFFLINE_ENV') ?: 'C:\ProgramData\Lishoufu\config\offline.env';
$offlineExists = is_file($offlineEnv);
$local = $offlineExists ? (parse_ini_file($offlineEnv, false, INI_SCANNER_NORMAL) ?: []) : [];

$envModeRaw = getenv('DEPLOYMENT_MODE');
$envMode = ($envModeRaw !== false && trim((string)$envModeRaw) !== '') ? trim((string)$envModeRaw) : null;
$fileMode = isset($local['DEPLOYMENT_MODE']) ? trim((string)$local['DEPLOYMENT_MODE']) : '';
if ($envMode !== null && $fileMode !== '' && $envMode !== $fileMode) {
    throw new RuntimeException('DEPLOYMENT_MODE conflict between process environment and offline.env');
}
$deploymentMode = $envMode ?? ($fileMode !== '' ? $fileMode : 'cloud');

// WinSW injects DEPLOYMENT_MODE=offline. A missing/incomplete offline.env is a
// hard failure rather than silently falling back to a developer database.
if ($deploymentMode === 'offline') {
    if (!$offlineExists) {
        throw new RuntimeException('offline.env is missing for offline deployment: ' . $offlineEnv);
    }
    foreach (['DB_DSN', 'DB_USER', 'DB_PASS'] as $requiredField) {
        if (!isset($local[$requiredField]) || trim((string)$local[$requiredField]) === '') {
            throw new RuntimeException("offline.env is missing {$requiredField}");
        }
    }
}

$dsn  = getenv('DB_DSN')  ?: (string)($local['DB_DSN']  ?? 'mysql:host=127.0.0.1;port=3306;dbname=CashRegister');
$user = getenv('DB_USER') ?: (string)($local['DB_USER'] ?? 'YOUR_DB_USER');
$pass = getenv('DB_PASS') ?: (string)($local['DB_PASS'] ?? 'YOUR_DB_PASSWORD');

return [
    'class' => \yii\db\Connection::class,
    'dsn' => $dsn,
    'username' => $user,
    'password' => $pass,
    'charset' => 'utf8mb4',
];
