<?php

declare(strict_types=1);

/**
 * Test-only helper: assign an 11-digit phone number to the built-in ADMIN
 * account so the Boss web UI can log in. Credentials are read from the
 * ACL-protected ProgramData offline.env and never printed.
 */

$options = getopt('', ['data-root::', 'phone:', 'dry-run']);
$dataRoot = rtrim((string)($options['data-root'] ?? 'C:\\ProgramData\\Lishoufu'), "\\/");
$phone = trim((string)($options['phone'] ?? ''));

if (preg_match('/^1[3-9][0-9]{9}$/D', $phone) !== 1) {
    fwrite(STDERR, "SET_ADMIN_PHONE_FAIL phone must be an 11-digit mainland mobile number\n");
    exit(2);
}

$envPath = $dataRoot . '/config/offline.env';
if (!is_file($envPath)) {
    fwrite(STDERR, "SET_ADMIN_PHONE_FAIL offline.env is missing: {$envPath}\n");
    exit(2);
}

$env = parse_ini_file($envPath, false, INI_SCANNER_RAW);
$dsn = is_array($env) ? (string)($env['DB_DSN'] ?? '') : '';
$user = is_array($env) ? (string)($env['DB_USER'] ?? '') : '';
$pass = is_array($env) ? (string)($env['DB_PASS'] ?? '') : '';
if ($dsn === '' || $user === '' || $pass === '') {
    fwrite(STDERR, "SET_ADMIN_PHONE_FAIL offline.env is missing DB_DSN/DB_USER/DB_PASS\n");
    exit(2);
}

try {
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $admin = $pdo->query(
        "SELECT id, employee_no, phone FROM tbl_cashiers WHERE employee_no='ADMIN' LIMIT 1"
    )->fetch();
    if (!$admin) {
        throw new RuntimeException('ADMIN account does not exist');
    }

    $st = $pdo->prepare('SELECT id, employee_no FROM tbl_cashiers WHERE phone=:phone LIMIT 1');
    $st->execute([':phone' => $phone]);
    $owner = $st->fetch();
    if ($owner && (string)$owner['employee_no'] !== 'ADMIN') {
        throw new RuntimeException('phone already belongs to another employee: ' . $owner['employee_no']);
    }

    $result = [
        'ok' => true,
        'dryRun' => isset($options['dry-run']),
        'employeeNo' => (string)$admin['employee_no'],
        'oldPhone' => (string)$admin['phone'],
        'newPhone' => $phone,
        'updated' => false,
    ];
    if (!isset($options['dry-run']) && (string)$admin['phone'] !== $phone) {
        $update = $pdo->prepare('UPDATE tbl_cashiers SET phone=:phone WHERE employee_no=\'ADMIN\'');
        $update->execute([':phone' => $phone]);
        $result['updated'] = $update->rowCount() === 1;
    }

    echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'SET_ADMIN_PHONE_FAIL ' . $e->getMessage() . PHP_EOL);
    exit(2);
}
