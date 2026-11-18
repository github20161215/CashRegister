<?php

declare(strict_types=1);

/**
 * Test-only helper: reset the built-in ADMIN password, set
 * must_change_password=1, and write the generated password to an
 * ACL-restricted local file. Database credentials are read from offline.env.
 */

$options = getopt('', ['data-root::', 'out::', 'skip-force-change']);
$dataRoot = rtrim((string)($options['data-root'] ?? 'C:\\ProgramData\\Lishoufu'), "\\/");
$outPath = (string)($options['out'] ?? ($dataRoot . '/config/admin-reset-password.txt'));
$outPath = rtrim($outPath, "\\/");
if ($outPath === '' || is_dir($outPath)) {
    fwrite(STDERR, "RESET_ADMIN_PASSWORD_FAIL invalid output path\n");
    exit(2);
}

$envPath = $dataRoot . '/config/offline.env';
if (!is_file($envPath)) {
    fwrite(STDERR, "RESET_ADMIN_PASSWORD_FAIL offline.env is missing: {$envPath}\n");
    exit(2);
}

$env = parse_ini_file($envPath, false, INI_SCANNER_RAW);
$dsn = is_array($env) ? (string)($env['DB_DSN'] ?? '') : '';
$user = is_array($env) ? (string)($env['DB_USER'] ?? '') : '';
$pass = is_array($env) ? (string)($env['DB_PASS'] ?? '') : '';
if ($dsn === '' || $user === '' || $pass === '') {
    fwrite(STDERR, "RESET_ADMIN_PASSWORD_FAIL offline.env is missing DB_DSN/DB_USER/DB_PASS\n");
    exit(2);
}

$password = bin2hex(random_bytes(9));
$hash = password_hash($password, PASSWORD_DEFAULT);
$mustChangePassword = isset($options['skip-force-change']) ? 0 : 1;
if (!is_string($hash) || $hash === '') {
    fwrite(STDERR, "RESET_ADMIN_PASSWORD_FAIL password hash failed\n");
    exit(2);
}

try {
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $update = $pdo->prepare(
        "UPDATE tbl_cashiers
            SET password_hash=:hash, must_change_password=:mustChange, status='正常', role='店长',
                fail_count=0, locked_until=NULL, token='', token_expires_at=NULL
          WHERE employee_no='ADMIN'"
    );
    $update->execute([':hash' => $hash, ':mustChange' => $mustChangePassword]);
    if ($update->rowCount() !== 1) {
        throw new RuntimeException('ADMIN account was not updated');
    }

    $parent = dirname($outPath);
    if (!is_dir($parent) && !mkdir($parent, 0770, true) && !is_dir($parent)) {
        throw new RuntimeException('cannot create output directory');
    }
    if (file_put_contents($outPath, $password . PHP_EOL, LOCK_EX) === false) {
        throw new RuntimeException('cannot write reset password file');
    }

    $acl = null;
    $aclCode = 0;
    $aclOutput = [];
    exec(
        'icacls.exe ' . escapeshellarg($outPath) .
        ' /inheritance:r /grant:r "*S-1-5-18:F" "*S-1-5-32-544:F" /C 2>&1',
        $aclOutput,
        $aclCode
    );
    $acl = trim(implode("\n", $aclOutput));
    if ($aclCode !== 0) {
        @unlink($outPath);
        throw new RuntimeException('cannot restrict reset password file ACL');
    }

    $row = $pdo->query(
        "SELECT employee_no, phone, role, status, shop_code
           FROM tbl_cashiers WHERE employee_no='ADMIN' LIMIT 1"
    )->fetch();

    echo json_encode([
        'ok' => true,
        'employeeNo' => 'ADMIN',
        'phone' => (string)($row['phone'] ?? ''),
        'role' => (string)($row['role'] ?? ''),
        'status' => (string)($row['status'] ?? ''),
        'shopCode' => (string)($row['shop_code'] ?? ''),
        'failCountReset' => true,
        'lockReset' => true,
        'oldTokenCleared' => true,
        'mustChangePassword' => $mustChangePassword === 1,
        'passwordFile' => $outPath,
        'aclCode' => $aclCode,
        'acl' => $acl,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'RESET_ADMIN_PASSWORD_FAIL ' . $e->getMessage() . PHP_EOL);
    exit(2);
}
