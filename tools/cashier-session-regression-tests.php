<?php

declare(strict_types=1);

/**
 * 登录/令牌长期回归测试（2026-11-17 离线版问题 ③）。
 *
 * 覆盖：
 *  1. 同一员工连续两次登录返回同一有效令牌（多端不再互踢）；
 *  2. 公开 table-list 携带 Bearer、剩余不足 3 天时续期到 7 天；
 *  3. 无令牌 table-open 返回真实 HTTP 401；
 *  4. 停用账号不能登录，且携带其令牌访问公开路由不会续期。
 *
 * 使用测试库（默认 cashreg_print_planner_test）与本机 PHP 内置服务器；
 * 所有测试账号/设备绑定在 finally 中删除，服务器进程在 finally 中终止。
 * 可用环境变量覆盖：LSF_SESSION_TEST_DSN / LSF_SESSION_TEST_USER / LSF_SESSION_TEST_PASS。
 */

$root = dirname(__DIR__);
$dsn  = getenv('LSF_SESSION_TEST_DSN')
    ?: 'mysql:host=127.0.0.1;port=3306;dbname=cashreg_print_planner_test;charset=utf8mb4';
$user = getenv('LSF_SESSION_TEST_USER') ?: 'wsluser';
$pass = getenv('LSF_SESSION_TEST_PASS') ?: 'wsluser';

try {
    $pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (Throwable $e) {
    fwrite(STDERR, "SKIP: cannot connect to session test DB: {$e->getMessage()}\n");
    exit(2);
}
foreach (['tbl_cashiers', 'tbl_device_binds'] as $table) {
    $st = $pdo->prepare('SHOW TABLES LIKE ?');
    $st->execute([$table]);
    if (!$st->fetchColumn()) {
        fwrite(STDERR, "SKIP: test DB is missing {$table}; run the offline migrations first\n");
        exit(2);
    }
}

$suffix = strtoupper(bin2hex(random_bytes(3)));
$shop = 'T-SESS-' . $suffix;
$machineCode = 'TMC' . $suffix;
$normalNo = 'TWA' . $suffix;
$disabledNo = 'TWB' . $suffix;
$password = 'Regress123!';

$cleanup = static function (PDO $pdo, string $shopCode) use ($machineCode): void {
    $pdo->prepare('DELETE FROM tbl_cashiers WHERE shop_code = ?')->execute([$shopCode]);
    $pdo->prepare('DELETE FROM tbl_device_binds WHERE machine_code = ?')->execute([$machineCode]);
};
$cleanup($pdo, $shop);

/* ---------- 启动本机 PHP 内置服务器（随机空闲端口） ---------- */
$probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($probe === false) {
    fwrite(STDERR, "SKIP: cannot allocate a local test port: {$errstr}\n");
    exit(2);
}
$name = stream_socket_get_name($probe, false);
$port = (int)substr($name, strrpos($name, ':') + 1);
fclose($probe);

$logFile = tempnam(sys_get_temp_dir(), 'lsf-session-test-');
$descriptors = [
    0 => ['pipe', 'r'],
    1 => ['file', $logFile, 'a'],
    2 => ['file', $logFile, 'a'],
];
$env = getenv();
$env['DB_DSN'] = $dsn;
$env['DB_USER'] = $user;
$env['DB_PASS'] = $pass;
$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $root . '/backend-interface-yii2.0.55/web'],
    $descriptors,
    $pipes,
    $root,
    $env);
if (!is_resource($server)) {
    @unlink($logFile);
    fwrite(STDERR, "SKIP: cannot start the PHP test server\n");
    exit(2);
}

$base = "http://127.0.0.1:{$port}/index.php";
$passCount = 0;
$failCount = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $passCount, $failCount;
    if ($ok) {
        $passCount++;
        echo "PASS {$name}\n";
    } else {
        $failCount++;
        echo "FAIL {$name}" . ($detail !== '' ? " — {$detail}" : ''), "\n";
    }
}

/** @return array{0:int,1:string} [HTTP status, body] */
function httpPost(string $url, array $body, array $headers = []): array
{
    $lines = ['Content-Type: application/json'];
    foreach ($headers as $k => $v) $lines[] = $k . ': ' . $v;
    $ctx = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => implode("\r\n", $lines),
        'content' => json_encode($body, JSON_UNESCAPED_UNICODE),
        'ignore_errors' => true,
        'timeout' => 5,
    ]]);
    $raw = @file_get_contents($url, false, $ctx);
    $status = 0;
    if (isset($http_response_header[0])
        && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $status = (int)$m[1];
    }
    return [$status, $raw === false ? '' : (string)$raw];
}

function waitForPing(string $base, int $timeoutSeconds = 15): bool
{
    $deadline = microtime(true) + $timeoutSeconds;
    do {
        [$status] = httpPost($base . '?r=tblgoods/ping', []);
        if ($status === 200) return true;
        usleep(200000);
    } while (microtime(true) < $deadline);
    return false;
}

try {
    if (!waitForPing($base)) {
        check('PHP 测试服务器启动', false, 'ping timeout; log=' . $logFile);
        throw new RuntimeException('server not ready');
    }
    check('PHP 测试服务器启动', true);

    /* ---------- fixtures ---------- */
    $pdo->prepare(
        "INSERT INTO tbl_device_binds
           (machine_code,shop_code,terminal_no,bind_code,device_name,bound_at,status,created_at)
         VALUES (?,?,'01',?,'regression',NOW(),'正常',NOW())"
    )->execute([$machineCode, $shop, (string)random_int(10000000, 99999999)]);
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $insertCashier = $pdo->prepare(
        "INSERT INTO tbl_cashiers
           (employee_no,name,password_hash,role,shop_code,status,token,created_at)
         VALUES (?,?,?,'服务员',?,?, '',NOW())"
    );
    $insertCashier->execute([$normalNo, '回归正常账号', $hash, $shop, '正常']);
    $insertCashier->execute([$disabledNo, '回归停用账号', $hash, $shop, '停用']);

    $loginHeaders = ['X-Machine-Code' => $machineCode];
    [$s1, $b1] = httpPost($base . '?r=tblgoods/login',
        ['employeeNo' => $normalNo, 'password' => $password], $loginHeaders);
    $j1 = json_decode($b1, true) ?: [];
    $token1 = (string)($j1['token'] ?? '');
    [$s2, $b2] = httpPost($base . '?r=tblgoods/login',
        ['employeeNo' => $normalNo, 'password' => $password], $loginHeaders);
    $j2 = json_decode($b2, true) ?: [];
    $token2 = (string)($j2['token'] ?? '');
    check(
        '连续两次登录返回同一有效令牌',
        $s1 === 200 && $s2 === 200 && $token1 !== '' && hash_equals($token1, $token2),
        json_encode(['s1' => $s1, 's2' => $s2, 't1' => substr($token1, 0, 8), 't2' => substr($token2, 0, 8)]));

    // 剩余 1 天 → 公开 table-list 续期到 7 天
    $pdo->prepare('UPDATE tbl_cashiers SET token_expires_at = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE employee_no = ?')
        ->execute([$normalNo]);
    $expiryBefore = (string)$pdo->query(
        'SELECT token_expires_at FROM tbl_cashiers WHERE employee_no = '
        . $pdo->quote($normalNo))->fetchColumn();
    [$sList] = httpPost($base . '?r=tblgoods/table-list', [],
        ['Authorization' => 'Bearer ' . $token1, 'X-Machine-Code' => $machineCode]);
    $expiryAfter = (string)$pdo->query(
        'SELECT token_expires_at FROM tbl_cashiers WHERE employee_no = '
        . $pdo->quote($normalNo))->fetchColumn();
    check(
        '公开 table-list 携带 Bearer 时续期到 7 天',
        $sList === 200 && strtotime($expiryAfter) >= time() + 86400 * 6,
        json_encode(['http' => $sList, 'before' => $expiryBefore, 'after' => $expiryAfter]));

    // 无令牌 table-open：真实 HTTP 401
    [$sOpen, $bOpen] = httpPost($base . '?r=tblgoods/table-open', ['tableId' => 1]);
    $jOpen = json_decode($bOpen, true) ?: [];
    check(
        '无令牌 table-open 返回真实 HTTP 401',
        $sOpen === 401,
        json_encode(['http' => $sOpen, 'body' => $jOpen]));

    // 停用账号：不能登录
    [$sDis, $bDis] = httpPost($base . '?r=tblgoods/login',
        ['employeeNo' => $disabledNo, 'password' => $password], $loginHeaders);
    $jDis = json_decode($bDis, true) ?: [];
    $disabledMessage = (string)($jDis['message'] ?? '');
    check(
        '停用账号不能登录',
        $sDis === 200 && empty($jDis['success']) && str_contains($disabledMessage, '停用'),
        json_encode(['http' => $sDis, 'body' => $jDis], JSON_UNESCAPED_UNICODE));

    // 停用账号持有令牌：公开路由不得续期
    $disabledToken = 'disabled-' . $suffix;
    $pdo->prepare(
        'UPDATE tbl_cashiers SET token = ?, token_expires_at = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE employee_no = ?'
    )->execute([$disabledToken, $disabledNo]);
    $disabledExpiryBefore = (string)$pdo->query(
        'SELECT token_expires_at FROM tbl_cashiers WHERE employee_no = '
        . $pdo->quote($disabledNo))->fetchColumn();
    [$sDisList] = httpPost($base . '?r=tblgoods/table-list', [],
        ['Authorization' => 'Bearer ' . $disabledToken, 'X-Machine-Code' => $machineCode]);
    $disabledExpiryAfter = (string)$pdo->query(
        'SELECT token_expires_at FROM tbl_cashiers WHERE employee_no = '
        . $pdo->quote($disabledNo))->fetchColumn();
    check(
        '停用账号的令牌不续期',
        $sDisList === 200 && $disabledExpiryBefore === $disabledExpiryAfter,
        json_encode(['http' => $sDisList, 'before' => $disabledExpiryBefore, 'after' => $disabledExpiryAfter]));
} catch (Throwable $e) {
    $failCount++;
    echo "FAIL 未处理异常 — {$e->getMessage()}\n";
} finally {
    $cleanup($pdo, $shop);
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    @unlink($logFile);
}

echo "\n===== CASHIER SESSION PASS={$passCount} FAIL={$failCount} =====\n";
exit($failCount === 0 ? 0 : 1);
