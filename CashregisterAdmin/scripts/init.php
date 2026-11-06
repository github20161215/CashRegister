<?php

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

$schema = file_get_contents(dirname(__DIR__) . '/migrations/schema.sql');
if ($schema === false) {
    throw new RuntimeException('Cannot read schema.sql');
}
$pdo->exec($schema);
$userColumns = $pdo->query('PRAGMA table_info(admin_users)')->fetchAll();
$hasMustChangePassword = false;
foreach ($userColumns as $column) {
    if (($column['name'] ?? '') === 'must_change_password') {
        $hasMustChangePassword = true;
        break;
    }
}
if (!$hasMustChangePassword) {
    $pdo->exec('ALTER TABLE admin_users ADD COLUMN must_change_password INTEGER NOT NULL DEFAULT 1');
}

$count = (int)$pdo->query('SELECT COUNT(*) FROM admin_users')->fetchColumn();
if ($count === 0) {
    $passwordFile = getenv('LSF_ADMIN_INITIAL_PASSWORD_FILE') ?: '';
    $password = $passwordFile !== '' ? trim((string)@file_get_contents($passwordFile)) : '';
    if (strlen($password) < 16) {
        throw new RuntimeException('Initial password file must contain at least 16 characters');
    }
    $username = trim((string)(getenv('LSF_ADMIN_INITIAL_USER') ?: 'admin'));
    $displayName = trim((string)(getenv('LSF_ADMIN_INITIAL_NAME') ?: '系统管理员'));
    if (preg_match('/^[A-Za-z0-9._-]{3,40}$/', $username) !== 1) {
        throw new RuntimeException('Invalid initial username');
    }
    $now = gmdate('c');
    $stmt = $pdo->prepare(
        'INSERT INTO admin_users(username,password_hash,display_name,role,active,must_change_password,created_at,updated_at)
         VALUES (?,?,?,?,1,1,?,?)'
    );
    $stmt->execute([
        $username,
        password_hash($password, PASSWORD_DEFAULT),
        $displayName,
        'admin',
        $now,
        $now,
    ]);
    echo "CREATED_ADMIN={$username}\n";
} else {
    echo "ADMIN_ALREADY_INITIALIZED\n";
}

echo 'DATABASE=' . $databaseFile . "\n";
