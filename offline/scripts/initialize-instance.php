<?php

declare(strict_types=1);

final class InitializeFailure extends RuntimeException
{
}

/**
 * OFF-03 instance initializer.
 *
 * Creates the ProgramData layout, initializes portable MySQL, imports the schema
 * and migrations, creates the first shop/admin, writes config, applies ACLs and
 * the uploads junction, then emits install-report.json.
 *
 * This script is idempotence-hostile by design: it refuses to reuse an existing
 * data directory unless --allow-existing is passed.
 */

$opts = [];
foreach ($argv as $arg) {
    if (preg_match('/^--([a-z0-9-]+)=(.*)$/', $arg, $m)) $opts[$m[1]] = $m[2];
    elseif (preg_match('/^--([a-z0-9-]+)$/', $arg, $m)) $opts[$m[1]] = true;
}

$installRoot = rtrim((string)($opts['install-root'] ?? 'C:\\Lishoufu'), "\\/");
$dataRoot = rtrim((string)($opts['data-root'] ?? 'C:\\ProgramData\\Lishoufu'), "\\/");
$sourceRoot = rtrim((string)($opts['source-root'] ?? (dirname(__DIR__) . '/staging')), "\\/");
$mysqlPort = (int)($opts['mysql-port'] ?? 3306);
$shopName = (string)($opts['shop-name'] ?? '示范门店');
$shopCode = (string)($opts['shop-code'] ?? 'SH-0001');
$adminNo = (string)($opts['admin-no'] ?? 'ADMIN');
$adminName = (string)($opts['admin-name'] ?? '管理员');
$adminPhone = preg_replace('/\D/', '', (string)($opts['admin-phone'] ?? ''));
$adminPassword = (string)($opts['admin-password'] ?? '');
$reportPath = (string)($opts['report'] ?? ($dataRoot . '/diagnostics/install-report.json'));
$allowExisting = isset($opts['allow-existing']);
$licensePublicKeysJson = trim((string)($opts['license-public-keys-json'] ?? '{}'));
$licensePublicKeysFile = (string)($opts['license-public-keys-file'] ?? ($sourceRoot . '/server/license/public-keys.json'));
$productVersion = (string)($opts['product-version'] ?? '2026.11.16.2');
$lanIpOption = trim((string)($opts['lan-ip'] ?? ''));
$httpPort = (int)($opts['http-port'] ?? 8081);
$failureReportPath = (string)($opts['failure-report'] ?? ($dataRoot . '/diagnostics/initialize-failure.json'));
// Secrets are captured by reference so the failure handler can redact them if a
// child process or PDO error echoes connection material.
$dbPass = '';
$rootPass = '';
$initialPassword = '';
$installPhase = 'startup';
$cryptoProbeStatus = 'not-probed';
if ($adminPhone !== '' && preg_match('/^1[3-9]\d{9}$/', $adminPhone) !== 1) {
    fail('admin phone must be an 11-digit mainland mobile number');
}

function out(string $message): void { echo $message, PHP_EOL; }

/**
 * Failure is signalled by throwing, never by exit(): exit() skips finally
 * blocks, which used to leave a temporary mysqld running after a failed
 * install. The outermost exception handler prints OFF-03_FAIL and exits 2
 * only after PHP has unwound and cleaned up.
 */
function fail(string $message): void { throw new InitializeFailure($message); }

function processIsRunning($process): bool
{
    if (!is_resource($process)) return false;
    $status = @proc_get_status($process);
    return is_array($status) && !empty($status['running']);
}

function processId($process): int
{
    if (!is_resource($process)) return 0;
    $status = @proc_get_status($process);
    return is_array($status) ? (int)($status['pid'] ?? 0) : 0;
}

function waitForProcessExit($process, int $timeoutMs): bool
{
    $deadline = microtime(true) + $timeoutMs / 1000;
    while (microtime(true) < $deadline) {
        if (!processIsRunning($process)) return true;
        usleep(100000);
    }
    return !processIsRunning($process);
}

function waitForPortRelease(int $port, int $timeoutMs): bool
{
    $deadline = microtime(true) + $timeoutMs / 1000;
    while (microtime(true) < $deadline) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.25);
        if ($socket === false) return true;
        fclose($socket);
        usleep(100000);
    }
    return false;
}

/**
 * Child-process stderr uses the OEM code page on Windows and may not be valid
 * UTF-8. The cleanup outcome is embedded in install-report.json, so keep it
 * printable ASCII; otherwise json_encode() would fail and turn a successful
 * install into an error.
 */
function printableAscii(string $text, int $maxBytes = 500): string
{
    $text = str_replace(["\r\n", "\r", "\n", "\t"], ' ', $text);
    $text = preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '';
    return strlen($text) > $maxBytes ? substr($text, 0, $maxBytes) . '...' : $text;
}

/**
 * The failure report is designed to be attachable to a support ticket. Remove
 * generated database credentials before anything is persisted or printed.
 *
 * @param list<string> $secrets
 */
function redactSecrets(string $text, array $secrets): string
{
    foreach ($secrets as $secret) {
        if (is_string($secret) && strlen($secret) >= 6) {
            $text = str_replace($secret, '[redacted]', $text);
        }
    }
    return preg_replace('/((?:password|passwd|pwd)\s*[=:]\s*)[^\s;]+/i', '$1[redacted]', $text) ?? $text;
}

/**
 * Auto-detect the primary non-loopback IPv4 address used for customer H5 URLs
 * and table QR codes. --lan-ip overrides this for fixed-IP deployments.
 */
function detectLanIp(): string
{
    $script = <<<'PS'
$route = Get-NetRoute -DestinationPrefix '0.0.0.0/0' -ErrorAction SilentlyContinue |
    Sort-Object -Property RouteMetric, ifIndex | Select-Object -First 1
$ip = $null
if ($null -ne $route) {
    $ip = Get-NetIPAddress -InterfaceIndex $route.InterfaceIndex -AddressFamily IPv4 -ErrorAction SilentlyContinue |
        Where-Object { $_.IPAddress -notmatch '^(127\.|169\.254\.|0\.)' } |
        Sort-Object -Property SkipAsSource, PrefixLength -Descending |
        Select-Object -First 1 -ExpandProperty IPAddress
}
if (-not $ip) {
    $ip = Get-NetIPAddress -AddressFamily IPv4 -ErrorAction SilentlyContinue |
        Where-Object { $_.IPAddress -notmatch '^(127\.|169\.254\.|0\.)' } |
        Sort-Object -Property SkipAsSource, PrefixLength -Descending |
        Select-Object -First 1 -ExpandProperty IPAddress
}
if ($ip) { $ip }
PS;
    $psFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lsf-lan-' . bin2hex(random_bytes(6)) . '.ps1';
    if (file_put_contents($psFile, $script, LOCK_EX) === false) return '';
    try {
        [$code, $stdout] = run(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $psFile]);
    } finally {
        @unlink($psFile);
    }
    return $code === 0 ? trim($stdout) : '';
}

/**
 * Stop the temporary mysqld owned by this install. Never throws: it runs from
 * finally, possibly while another install failure is already unwinding.
 *
 * @return array{method:string,forcedKill:bool,portReleased:bool,warnings:array,errors:array}
 */
function stopTemporaryMysql($process, array $pipes, string $rootPass, string $mysqladmin, int $port): array
{
    $result = [
        'method' => 'none',
        'forcedKill' => false,
        'portReleased' => false,
        'warnings' => [],
        'errors' => [],
    ];
    try {
        if (!processIsRunning($process)) {
            $result['method'] = 'already-stopped';
        } else {
            $base = [$mysqladmin, '--host=127.0.0.1', "--port={$port}", '-uroot', '--connect-timeout=5'];
            $attempts = [];
            // The generated password only exists once the ALTER USER statements
            // have run; try it first, then fall back to the pre-password state.
            if ($rootPass !== '') $attempts[] = array_merge($base, ["--password={$rootPass}", 'shutdown']);
            $attempts[] = array_merge($base, ['shutdown']);
            $graceful = false;
            $lastError = '';
            foreach ($attempts as $command) {
                try {
                    [$code, , $stderr] = run($command);
                } catch (Throwable $e) {
                    $code = -1;
                    $stderr = $e->getMessage();
                }
                if ($code === 0) {
                    $graceful = true;
                    break;
                }
                $detail = printableAscii(trim((string)$stderr));
                if ($detail !== '') $lastError = $detail;
            }
            if ($graceful) {
                $result['method'] = 'mysqladmin';
            } else {
                $result['method'] = 'mysqladmin-failed';
                $result['warnings'][] = printableAscii('mysqladmin shutdown failed' . ($lastError !== '' ? ': ' . $lastError : ''));
            }
            if (processIsRunning($process) && !waitForProcessExit($process, 15000)) {
                $result['forcedKill'] = true;
                $pid = processId($process);
                if ($pid > 0) {
                    try {
                        run(['taskkill.exe', '/PID', (string)$pid, '/T', '/F']);
                    } catch (Throwable $e) {
                        $result['warnings'][] = printableAscii('taskkill failed: ' . $e->getMessage());
                    }
                }
                if (processIsRunning($process)) @proc_terminate($process, 9);
                if (!waitForProcessExit($process, 10000)) {
                    $result['errors'][] = 'temporary mysqld is still running after force kill';
                } else {
                    $result['warnings'][] = 'temporary mysqld was force-killed; InnoDB will recover on next start';
                }
            }
        }
    } catch (Throwable $e) {
        $result['errors'][] = printableAscii('cleanup exception: ' . $e->getMessage());
    } finally {
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) @fclose($pipe);
        }
        // proc_close() waits for process termination on Windows, so never call
        // it while mysqld is alive.
        if (is_resource($process) && !processIsRunning($process)) {
            @proc_close($process);
        }
        $result['portReleased'] = waitForPortRelease($port, 15000);
        if (!$result['portReleased']) {
            $result['errors'][] = "port {$port} is still listening after MySQL shutdown";
        }
    }
    return $result;
}

$mysqlCleanup = [
    'method' => 'none',
    'forcedKill' => false,
    'portReleased' => true,
    'warnings' => [],
    'errors' => [],
];
set_exception_handler(static function (Throwable $e) use (
    &$mysqlCleanup,
    &$installPhase,
    &$dbPass,
    &$rootPass,
    &$initialPassword,
    &$cryptoProbeStatus,
    $failureReportPath
): void {
    $message = $e instanceof InitializeFailure
        ? $e->getMessage()
        : get_class($e) . ': ' . $e->getMessage();
    if (!empty($mysqlCleanup['errors'])) {
        $message .= ' | mysql cleanup failed: ' . implode('; ', $mysqlCleanup['errors']);
    } elseif (!empty($mysqlCleanup['warnings'])) {
        $message .= ' | mysql cleanup: ' . implode('; ', $mysqlCleanup['warnings']);
    }
    $message = str_replace(["\r\n", "\r", "\n"], ' ', $message);

    // Machine-readable evidence for the installer and support. It must never
    // contain keys, passwords, tokens or ciphertext.
    try {
        $cryptoClass = 'app\\services\\crypto\\Aes256Gcm';
        $cryptoProbed = $cryptoProbeStatus === 'probed' && class_exists($cryptoClass, false);
        $failure = [
            'success' => false,
            'generatedAt' => gmdate('c'),
            'phase' => $installPhase,
            'error' => printableAscii(redactSecrets($message, [$dbPass, $rootPass, $initialPassword]), 2000),
            'errorClass' => get_class($e),
            'cryptoProbeStatus' => $cryptoProbed ? 'probed' : 'not-probed',
            // Unprobed values must stay null. Reporting false here would claim
            // a probe failed rather than never having run.
            'aes256gcmBackend' => $cryptoProbed ? $cryptoClass::backend() : null,
            'sodiumAvailable' => $cryptoProbed ? $cryptoClass::sodiumAvailable() : null,
            'opensslAvailable' => $cryptoProbed ? $cryptoClass::opensslAvailable() : null,
        ];
        $failureJson = json_encode(
            $failure,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR
        );
        $failureDir = dirname($failureReportPath);
        if (!is_dir($failureDir)) @mkdir($failureDir, 0770, true);
        if (is_dir($failureDir)) {
            @file_put_contents($failureReportPath, $failureJson . "\n", LOCK_EX);
        }
    } catch (Throwable $ignored) {
        // The OFF-03_FAIL line below is still emitted; diagnostics are best-effort.
    }

    // Keep the one-line OFF-03_FAIL contract even when a child process emitted
    // a multi-line error on stderr.
    fwrite(STDERR, "OFF-03_FAIL {$message}" . PHP_EOL);
    exit(2);
});

function run(array $command, string $cwd = '', ?string $stdinFile = null): array
{
    $descriptors = [0 => ['file', $stdinFile ?: 'php://stdin', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    if ($stdinFile === null) $descriptors[0] = ['pipe', 'r'];
    $proc = proc_open($command, $descriptors, $pipes, $cwd ?: null);
    if (!is_resource($proc)) fail('proc_open failed: ' . implode(' ', $command));
    if ($stdinFile === null) { fclose($pipes[0]); }
    $stdout = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]); fclose($pipes[2]);
    $code = proc_close($proc);
    return [$code, $stdout, $stderr];
}

// Diagnostics/setup helper: print the detected LAN IPv4 without installing.
if (isset($opts['print-lan-ip'])) {
    $detected = detectLanIp();
    if ($detected === '') {
        fwrite(STDERR, "LAN_IP_DETECT_FAIL" . PHP_EOL);
        exit(2);
    }
    echo $detected, PHP_EOL;
    exit(0);
}

// Fail closed: a stale success report from an earlier attempt must never be
// mistaken for the result of this run. This runs after the exception handler is
// registered, so even this early failure exits with OFF-03_FAIL/2.
if (is_file($reportPath) && !@unlink($reportPath)) {
    fail("cannot remove stale install report: {$reportPath}");
}
if (is_file($failureReportPath) && !@unlink($failureReportPath)) {
    fail("cannot remove stale failure report: {$failureReportPath}");
}

// Probe AES-256-GCM before the data-directory preflight. The failure report
// must describe the real environment even when the install refuses to reuse an
// existing MySQL data directory. If the staged crypto service is missing, the
// probe stays not-probed and the report uses null crypto fields; false would
// falsely claim the backends were probed and unavailable.
$cryptoServiceDir = $sourceRoot . '/server/backend/services/crypto';
if (is_file($cryptoServiceDir . '/Aes256Gcm.php')) {
    require_once $cryptoServiceDir . '/Aes256Gcm.php';
    $cryptoProbeStatus = 'probed';
    $installPhase = 'crypto-availability';
    if (!\app\services\crypto\Aes256Gcm::isAvailable()) {
        fail('AES-256-GCM is unavailable: neither libsodium AES-NI nor OpenSSL aes-256-gcm is usable');
    }
}
$installPhase = 'preflight';

if (is_dir($dataRoot . '/mysql/data') && !$allowExisting && count(scandir($dataRoot . '/mysql/data')) > 2) {
    fail("data directory already initialized: {$dataRoot}/mysql/data (use --allow-existing only for diagnostics)");
}

$dirs = [
    '', '/config', '/mysql/data', '/data/uploads', '/data/runtime', '/data/cache', '/data/logs',
    '/data/runtime/sessions', '/license', '/backups', '/diagnostics',
];
foreach ($dirs as $dir) {
    if (!is_dir($dataRoot . $dir) && !mkdir($dataRoot . $dir, 0770, true) && !is_dir($dataRoot . $dir)) {
        fail("cannot create {$dataRoot}{$dir}");
    }
}
foreach (['php.ini', 'php.exe'] as $required) {
    if (!is_file($sourceRoot . '/server/php/' . $required)) fail("missing staged PHP: {$sourceRoot}/server/php/{$required}");
}
$mysqld = $sourceRoot . '/server/mysql/bin/mysqld.exe';
$mysql = $sourceRoot . '/server/mysql/bin/mysql.exe';
$mysqladmin = $sourceRoot . '/server/mysql/bin/mysqladmin.exe';
if (!is_file($mysqld) || !is_file($mysql) || !is_file($mysqladmin)) fail('missing staged MySQL binaries');

$licenseServiceDir = $sourceRoot . '/server/backend/services/license';
foreach (['LicenseFailure.php', 'LicenseCanonicalizer.php', 'Dpapi.php', 'AtomicFile.php', 'ClockKey.php'] as $licenseFile) {
    if (!is_file($licenseServiceDir . '/' . $licenseFile)) {
        fail("missing staged license service: {$licenseServiceDir}/{$licenseFile}");
    }
    require_once $licenseServiceDir . '/' . $licenseFile;
}
if (!defined('SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES')) fail('PHP sodium extension is required');

// The early probe normally loaded and verified the adapter already. This is
// the defensive path for a staged tree that did not contain the crypto service
// at startup; fail closed with a clear message and keep the failure report at
// cryptoProbeStatus=not-probed/null.
if ($cryptoProbeStatus !== 'probed') {
    if (!is_file($cryptoServiceDir . '/Aes256Gcm.php')) {
        fail("missing staged crypto service: {$cryptoServiceDir}/Aes256Gcm.php");
    }
    require_once $cryptoServiceDir . '/Aes256Gcm.php';
    $cryptoProbeStatus = 'probed';
    $installPhase = 'crypto-availability';
    if (!\app\services\crypto\Aes256Gcm::isAvailable()) {
        fail('AES-256-GCM is unavailable: neither libsodium AES-NI nor OpenSSL aes-256-gcm is usable');
    }
    $installPhase = 'preflight';
}

if (is_file($licensePublicKeysFile)) {
    $fileJson = file_get_contents($licensePublicKeysFile);
    if (!is_string($fileJson)) fail("cannot read license public keys: {$licensePublicKeysFile}");
    $licensePublicKeysJson = trim($fileJson);
}
$publicKeys = json_decode($licensePublicKeysJson, true);
if (!is_array($publicKeys)) fail('invalid license public keys JSON');
if ($publicKeys === []) fail('offline install requires at least one vendor license public key');
foreach ($publicKeys as $keyId => $encodedKey) {
    $rawKey = is_string($encodedKey) ? base64_decode($encodedKey, true) : false;
    if (!is_string($keyId) || preg_match('/^[A-Za-z0-9._-]{1,40}$/D', $keyId) !== 1
        || $rawKey === false || strlen($rawKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
        fail("invalid license public key: {$keyId}");
    }
}

// The customer H5 site and table QR codes must be reachable from phones on the
// shop LAN, never from a loopback-only address. Refuse to install a QR URL that
// phones cannot open; OFF-09 still controls when 0.0.0.0:8081 is exposed.
$lanIp = $lanIpOption !== '' ? $lanIpOption : detectLanIp();
if (filter_var($lanIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
    fail("cannot determine a valid LAN IPv4 address (use --lan-ip=...): {$lanIp}");
}
if (str_starts_with($lanIp, '127.') || $lanIp === '0.0.0.0' || str_starts_with($lanIp, '169.254.')) {
    fail("LAN IP must be a routable non-loopback IPv4 address: {$lanIp}");
}
if ($httpPort !== 8081) fail("offline package HTTP port must be 8081 (got {$httpPort})");
$lanUrl = 'http://' . $lanIp . ':' . $httpPort . '/';
$localUrl = 'http://127.0.0.1:' . $httpPort . '/';

$dbName = 'CashRegister';
$dbUser = 'lishoufu';
$myIni = '[mysqld]' . PHP_EOL
    . 'basedir=' . str_replace('\\', '/', $installRoot . '/server/mysql') . PHP_EOL
    . 'datadir=' . str_replace('\\', '/', $dataRoot . '/mysql/data') . PHP_EOL
    . 'port=' . $mysqlPort . PHP_EOL
    . 'bind-address=127.0.0.1' . PHP_EOL
    . 'mysqlx=0' . PHP_EOL
    . 'skip-name-resolve' . PHP_EOL
    . 'character-set-server=utf8mb4' . PHP_EOL
    . 'collation-server=utf8mb4_0900_ai_ci' . PHP_EOL
    . 'default-time-zone=+08:00' . PHP_EOL
    . 'max_connections=100' . PHP_EOL
    . 'innodb_buffer_pool_size=256M' . PHP_EOL
    . 'log-error=' . str_replace('\\', '/', $dataRoot . '/data/logs/mysql-error.log') . PHP_EOL;
file_put_contents($dataRoot . '/mysql/my.ini', $myIni, LOCK_EX);
$dbPass = bin2hex(random_bytes(18));
$base = str_replace('\\', '/', $sourceRoot . '/server/mysql');
$data = str_replace('\\', '/', $dataRoot . '/mysql/data');
$log = str_replace('\\', '/', $dataRoot . '/data/logs/mysql-install.log');

$installPhase = 'mysql-init';
out('initialize MySQL data directory');
[$code, , $err] = run([$mysqld, '--initialize-insecure', "--basedir={$base}", "--datadir={$data}", "--log-error={$log}"]);
if ($code !== 0) fail("mysqld initialize failed: {$err}");

$installPhase = 'mysql-start';
out('start temporary MySQL');
$rootPass = '';
$mysqlPipes = [];
$mysqlProc = proc_open([$mysqld, "--basedir={$base}", "--datadir={$data}", "--port={$mysqlPort}", '--bind-address=127.0.0.1', '--mysqlx=0', '--skip-log-bin', '--console'], [
    0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
], $mysqlPipes);
if (!is_resource($mysqlProc)) fail('cannot start temporary mysqld');
fclose($mysqlPipes[0]);
try {
    $ready = false;
    for ($i = 0; $i < 60; $i++) {
        usleep(500000);
        [$pingCode] = run([$mysqladmin, '--host=127.0.0.1', "--port={$mysqlPort}", '-uroot', 'ping']);
        if ($pingCode === 0) { $ready = true; break; }
    }
    if (!$ready) fail('temporary MySQL did not become ready');

    $rootPass = bin2hex(random_bytes(18));
    $rootPdo = new PDO("mysql:host=127.0.0.1;port={$mysqlPort};charset=utf8mb4", 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $rootPdo->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
    $rootPdo->exec("CREATE USER '{$dbUser}'@'127.0.0.1' IDENTIFIED BY " . $rootPdo->quote($dbPass));
    $rootPdo->exec("GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES, CREATE TEMPORARY TABLES ON `{$dbName}`.* TO '{$dbUser}'@'127.0.0.1'");
    $rootPdo->exec("CREATE USER IF NOT EXISTS 'root'@'127.0.0.1' IDENTIFIED BY " . $rootPdo->quote($rootPass));
    $rootPdo->exec("ALTER USER 'root'@'localhost' IDENTIFIED BY " . $rootPdo->quote($rootPass));
    $rootPdo->exec("ALTER USER 'root'@'127.0.0.1' IDENTIFIED BY " . $rootPdo->quote($rootPass));
    $rootPdo->exec("GRANT ALL PRIVILEGES ON *.* TO 'root'@'127.0.0.1' WITH GRANT OPTION");
    $rootPdo->exec('FLUSH PRIVILEGES');
    $rootPdo = null;

    $installPhase = 'mysql-schema';
    $resourceRoot = rtrim((string)($opts['migrations-dir'] ?? ($sourceRoot . '/server/migrations')), "\/");
    $manifestPath = $resourceRoot . '/migrations.json';
    if (!is_file($manifestPath)) fail("migrations manifest missing: {$manifestPath}");
    $manifest = json_decode((string)file_get_contents($manifestPath), true);
    if (!is_array($manifest) || (int)($manifest['schemaVersion'] ?? 0) !== 1
        || !is_array($manifest['schema'] ?? null) || !is_array($manifest['migrations'] ?? null)) {
        fail('invalid migrations manifest');
    }
    $verifyEntry = static function (array $entry) use ($resourceRoot): array {
        $relative = (string)($entry['path'] ?? '');
        if ($relative === '' || str_contains($relative, '..') || str_contains($relative, '\\')
            || str_starts_with($relative, '/')) {
            fail("unsafe migration path: {$relative}");
        }
        $full = $resourceRoot . '/' . $relative;
        if (!is_file($full)) fail("migration resource missing: {$full}");
        $size = filesize($full); $sha = hash_file('sha256', $full);
        if ($size !== (int)($entry['size'] ?? -1) || $sha !== (string)($entry['sha256'] ?? '')) {
            fail("migration checksum/size mismatch: {$relative}");
        }
        return ['path' => $relative, 'full' => $full, 'size' => $size, 'sha256' => $sha];
    };
    $schemaEntry = $verifyEntry($manifest['schema']);
    $migrationEntries = [];
    foreach ($manifest['migrations'] as $entry) $migrationEntries[] = $verifyEntry($entry);

    // P1（2026-11-17）：首次登录强制改密迁移必须进入正式升级清单，且顺序在
    // 01/02 之后、04 之前。缺项或乱序时直接停止安装，不允许带着旧结构继续。
    $requiredMigration = '20261031_03_cashier_must_change_password.sql';
    $migrationOrder = array_column($migrationEntries, 'path');
    $requiredIndex = array_search($requiredMigration, $migrationOrder, true);
    if ($requiredIndex === false) {
        fail("migrations manifest missing required migration: {$requiredMigration}");
    }
    foreach (['20261031_01_order_reversal.sql', '20261031_02_front_printer_binding.sql'] as $prev) {
        $prevIndex = array_search($prev, $migrationOrder, true);
        if ($prevIndex !== false && $prevIndex > $requiredIndex) {
            fail("migration order invalid: {$requiredMigration} must follow {$prev}");
        }
    }
    $nextIndex = array_search('20261031_04_license_clock_sync.sql', $migrationOrder, true);
    if ($nextIndex !== false && $nextIndex < $requiredIndex) {
        fail("migration order invalid: {$requiredMigration} must precede 20261031_04_license_clock_sync.sql");
    }

    $appPdo = new PDO("mysql:host=127.0.0.1;port={$mysqlPort};dbname={$dbName};charset=utf8mb4", $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $import = function (array $entry) use ($mysql, $mysqlPort, $dbName, $dbUser, $dbPass): void {
        $cnf = tempnam(sys_get_temp_dir(), 'lsf-mysql-');
        if ($cnf === false) fail('cannot create temporary MySQL client config');
        try {
            if (file_put_contents($cnf, "[client]
user={$dbUser}
password={$dbPass}
host=127.0.0.1
port={$mysqlPort}
") === false) {
                fail('cannot write temporary MySQL client config');
            }
            @chmod($cnf, 0600);
            [$code, , $err] = run([$mysql, '--defaults-extra-file=' . $cnf, '--default-character-set=utf8mb4', $dbName], '', $entry['full']);
            if ($code !== 0) fail("SQL import failed {$entry['path']}: {$err}");
        } finally {
            // The file contains the application DB password; never leave it
            // behind on an exception path.
            @unlink($cnf);
        }
    };
    $appPdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
        filename varchar(191) NOT NULL, sha256 char(64) NOT NULL DEFAULT '', size bigint unsigned NOT NULL DEFAULT 0,
        kind varchar(16) NOT NULL DEFAULT 'migration', applied_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (filename)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci");
    $applyEntry = function (array $entry, string $kind) use ($appPdo, $import): void {
        $st = $appPdo->prepare('SELECT sha256 FROM schema_migrations WHERE filename=:f');
        $st->execute([':f' => $entry['path']]);
        $existing = $st->fetchColumn();
        if ($existing !== false) {
            if ((string)$existing !== $entry['sha256']) fail("schema_migrations checksum conflict: {$entry['path']}");
            return;
        }
        $import($entry);
        $appPdo->prepare('INSERT INTO schema_migrations(filename,sha256,size,kind) VALUES(:f,:h,:s,:k)')
            ->execute([':f' => $entry['path'], ':h' => $entry['sha256'], ':s' => $entry['size'], ':k' => $kind]);
    };
    $applyEntry($schemaEntry, 'schema');
    foreach ($migrationEntries as $entry) $applyEntry($entry, 'migration');

    // P1（2026-11-17）：迁移跑完后做只读结构校验。must_change_password 缺失时
    // 禁止继续创建管理员/写配置——否则首次登录会以 HTTP 500 暴露，现场无法定位。
    $mustChangeCol = (int)$appPdo->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_cashiers'
            AND COLUMN_NAME = 'must_change_password'"
    )->fetchColumn();
    if ($mustChangeCol < 1) {
        fail('schema verification failed: tbl_cashiers.must_change_password is missing; '
            . "ensure migration {$requiredMigration} is included and applied");
    }

    [$rootEmptyCode] = run([$mysql, '--host=127.0.0.1', "--port={$mysqlPort}", '-uroot', '-e', 'SELECT 1']);
    $rootEmptyRejected = $rootEmptyCode !== 0;

    $installPhase = 'mysql-admin';
    $initialPassword = $adminPassword !== '' ? $adminPassword : bin2hex(random_bytes(9));
    $hash = password_hash($initialPassword, PASSWORD_DEFAULT);
    $stmt = $appPdo->prepare('INSERT INTO tbl_cashiers(employee_no,name,phone,password_hash,role,shop_code,status,must_change_password)
        VALUES(:no,:name,:phone,:hash,\'店长\',:shop,\'正常\',1)');
    $stmt->execute([':no' => $adminNo, ':name' => $adminName, ':phone' => $adminPhone, ':hash' => $hash, ':shop' => $shopCode]);
    $appPdo->prepare('INSERT INTO tbl_sys_shop_info(shop_name,shop_code,business_type,business_hours)
        VALUES(:name,:code,\'中餐\',\'00:00-23:59\')')->execute([':name' => $shopName, ':code' => $shopCode]);
    $appPdo->prepare("INSERT INTO tbl_shop_settings(shop_code,skey,svalue,updated_at)
        VALUES(:shop,'h5_order_url',:url,:now)
        ON DUPLICATE KEY UPDATE svalue=VALUES(svalue),updated_at=VALUES(updated_at)")
        ->execute([':shop' => $shopCode, ':url' => $lanUrl, ':now' => gmdate('Y-m-d H:i:s')]);
    $adminRow = $appPdo->query("SELECT employee_no, phone, role, status, password_hash, must_change_password FROM tbl_cashiers WHERE employee_no = " . $appPdo->quote($adminNo) . " LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $shopRow = $appPdo->query("SELECT shop_name, shop_code FROM tbl_sys_shop_info WHERE shop_code = " . $appPdo->quote($shopCode) . " LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $h5OrderUrlRow = $appPdo->query("SELECT svalue FROM tbl_shop_settings WHERE shop_code = " . $appPdo->quote($shopCode) . " AND skey = 'h5_order_url' LIMIT 1")->fetchColumn();
    $dbVerify = [
        'tablesCount' => (int)$appPdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='{$dbName}'")->fetchColumn(),
        'admin' => $adminRow ? ['employeeNo' => $adminRow['employee_no'], 'phone' => $adminRow['phone'], 'role' => $adminRow['role'], 'status' => $adminRow['status'], 'hashPrefix' => substr((string)$adminRow['password_hash'], 0, 7), 'mustChangePassword' => (int)$adminRow['must_change_password']] : null,
        'passwordVerify' => $adminRow ? password_verify($initialPassword, (string)$adminRow['password_hash']) : false,
        'shop' => $shopRow,
        'h5OrderUrl' => $h5OrderUrlRow === false ? null : (string)$h5OrderUrlRow,
        'rootEmptyLoginRejected' => $rootEmptyRejected ?? null,
        'schemaMigrations' => $appPdo->query('SELECT filename,sha256,size,kind FROM schema_migrations ORDER BY filename')->fetchAll(PDO::FETCH_ASSOC),
    ];
} finally {
    $mysqlCleanup = stopTemporaryMysql($mysqlProc, $mysqlPipes, $rootPass, $mysqladmin, $mysqlPort);
}
if (!empty($mysqlCleanup['errors'])) {
    fail('temporary MySQL cleanup failed: ' . implode('; ', $mysqlCleanup['errors']));
}
$installPhase = 'mysql-stopped';

if ($adminPassword === '') {
    file_put_contents($dataRoot . '/config/admin-initial-password.txt', $initialPassword . "\n", LOCK_EX);
}

$installationId = 'LSF-' . strtoupper(bin2hex(random_bytes(8)));
$machineGuid = trim((string)@shell_exec('reg query "HKLM\\SOFTWARE\\Microsoft\\Cryptography" /v MachineGuid 2>NUL'));
preg_match('/([0-9a-fA-F-]{36})/', $machineGuid, $mg);
$volume = trim((string)@shell_exec('vol C: 2>NUL'));
preg_match('/([0-9A-F]{4}-[0-9A-F]{4})/', $volume, $vs);
$baseboardUuid = trim((string)@shell_exec(
    'powershell.exe -NoProfile -NonInteractive -Command "(Get-CimInstance Win32_ComputerSystemProduct -ErrorAction SilentlyContinue).UUID" 2>NUL'
));
$normalizeHardware = static function (string $value): string {
    return strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', $value));
};
$hardwareComponents = [
    'machineGuid' => hash('sha256', $normalizeHardware($mg[1] ?? '')),
    'systemVolume' => hash('sha256', $normalizeHardware($vs[1] ?? '')),
    'baseboardUuid' => hash('sha256', $normalizeHardware($baseboardUuid)),
];
$fingerprint = hash('sha256', strtoupper($mg[1] ?? 'UNKNOWN') . '|' . ($vs[1] ?? 'UNKNOWN') . '|' . $installationId);

$installPhase = 'license-clock';
$licenseDir = $dataRoot . '/license';
$clockKeyId = 'clock-v1';
$clockKey = \app\services\license\ClockKey::generate();
\app\services\license\ClockKey::storeProtected($licenseDir . '/clock.key', $clockKey, $clockKeyId);
$clockNow = gmdate('Y-m-d\TH:i:s\Z');
$clockState = [
    'version' => 1,
    'keyId' => $clockKeyId,
    'installationId' => $installationId,
    'lastTrustedUtc' => $clockNow,
    'maxSeenUtc' => $clockNow,
    'anomalyCount' => 0,
    'updatedAt' => $clockNow,
];
$clockState['hmac'] = base64_encode(hash_hmac(
    'sha256',
    \app\services\license\LicenseCanonicalizer::encode($clockState),
    $clockKey,
    true
));
if (file_put_contents(
    $licenseDir . '/clock.state',
    json_encode($clockState, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n",
    LOCK_EX
) === false) {
    fail("cannot write {$licenseDir}/clock.state");
}
// Verify now, while the installer still has access; these files are locked to
// SYSTEM/Administrators by the ACL phase below.
if (!is_file($licenseDir . '/clock.key') || !is_file($licenseDir . '/clock.state')) {
    fail('clock key/state was not written');
}

// Table QR tokens are AES-256-GCM sealed with a per-installation keyring. The
// key never leaves ProgramData (offline.env is ACL-restricted). Capability was
// verified at preflight; resolve the backend again so the success report
// records the implementation actually used by this install.
$installPhase = 'qr-keyring';
$aes256gcmBackend = \app\services\crypto\Aes256Gcm::backend();
if ($aes256gcmBackend === 'unavailable') {
    fail('AES-256-GCM is unavailable; table QR tokens cannot be issued');
}
$qrCurrentKeyVersion = 'qr-v1';
$qrKeyBytes = \app\services\crypto\Aes256Gcm::KEY_BYTES;
$qrKeys = [$qrCurrentKeyVersion => base64_encode(random_bytes($qrKeyBytes))];
$qrKeysJson = json_encode($qrKeys, JSON_UNESCAPED_SLASHES);
if ($qrKeysJson === false) fail('cannot encode QR keyring');

$publicKeysJson = json_encode($publicKeys, JSON_UNESCAPED_SLASHES);
$componentsJson = json_encode($hardwareComponents, JSON_UNESCAPED_SLASHES);
if ($publicKeysJson === false || $componentsJson === false) {
    fail('cannot encode license configuration');
}
$installPhase = 'config-write';
$envValues = [
    'DEPLOYMENT_MODE' => 'offline',
    'LICENSE_ENFORCEMENT' => '1',
    'LICENSE_INSTALLATION_ID' => $installationId,
    'LICENSE_PRODUCT_VERSION' => $productVersion,
    'LICENSE_PUBLIC_KEYS_JSON' => $publicKeysJson,
    'LICENSE_FINGERPRINT_COMPONENTS_JSON' => $componentsJson,
    'LICENSE_QR_KEYS_JSON' => $qrKeysJson,
    'LICENSE_QR_CURRENT_KEY' => $qrCurrentKeyVersion,
    'LICENSE_CLOCK_KEY_ID' => $clockKeyId,
    'LICENSE_CLOCK_KEY_FILE' => str_replace('\\', '/', $licenseDir . '/clock.key'),
    'LICENSE_CLOCK_STATE_FILE' => str_replace('\\', '/', $licenseDir . '/clock.state'),
    'LSF_LICENSE_DIR' => str_replace('\\', '/', $licenseDir),
    'LSF_DATA_DIR' => str_replace('\\', '/', $dataRoot . '/data'),
    'UPLOAD_DIR' => str_replace('\\', '/', $dataRoot . '/data/uploads'),
    'LAN_IP' => $lanIp,
    'LAN_URL' => $lanUrl,
    'DB_DSN' => "mysql:host=127.0.0.1;port={$mysqlPort};dbname={$dbName};charset=utf8mb4",
    'DB_USER' => $dbUser,
    'DB_PASS' => $dbPass,
];
$offlineEnv = '';
foreach ($envValues as $name => $value) {
    $value = (string)$value;
    if (str_contains($value, "\r") || str_contains($value, "\n")) {
        fail("offline.env value contains a newline: {$name}");
    }
    // Quote every value so semicolons (DB_DSN) and JSON quotes survive
    // INI_SCANNER_NORMAL parsing in db.php/license.php/config-service.php.
    $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
    $offlineEnv .= $name . '="' . $escaped . '"' . "\n";
}
if (file_put_contents($dataRoot . '/config/offline.env', $offlineEnv, LOCK_EX) === false) {
    fail('cannot write offline.env');
}
file_put_contents($dataRoot . '/config/mysql-root.txt', $rootPass . "\n", LOCK_EX);
file_put_contents($dataRoot . '/config/server.json', json_encode([
    'url' => $localUrl,
    'lanUrl' => $lanUrl,
    'httpPort' => $httpPort,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n", LOCK_EX);
file_put_contents($dataRoot . '/config/installation.json', json_encode([
    'schemaVersion' => 1,
    'installationId' => $installationId,
    'fingerprint' => $fingerprint,
    'machineGuid' => strtoupper($mg[1] ?? ''),
    'volumeSerial' => strtoupper($vs[1] ?? ''),
    'baseboardUuid' => strtoupper($baseboardUuid),
    'hardwareFingerprint' => [
        'version' => 1,
        'algorithm' => 'sha256',
        'matchMin' => 2,
        'components' => $hardwareComponents,
    ],
    'productVersion' => $productVersion,
    'clockKeyId' => $clockKeyId,
    'qrCurrentKeyVersion' => $qrCurrentKeyVersion,
    'lanIp' => $lanIp,
    'lanUrl' => $lanUrl,
    'httpPort' => $httpPort,
    'shopCode' => $shopCode,
    'createdAt' => gmdate('c'),
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n", LOCK_EX);

$installPhase = 'uploads-junction';
$uploadsTarget = $dataRoot . '/data/uploads';
$link = $installRoot . '/server/backend/web/uploads';
$junction = ['path' => $link, 'target' => $uploadsTarget, 'created' => false, 'message' => 'not attempted'];
$psLink = str_replace("'", "''", $link);
$psTarget = str_replace("'", "''", $uploadsTarget);
if (is_dir($installRoot . '/server/backend/web')) {
    if (is_link($link)) {
        $junction['created'] = true; $junction['message'] = 'existing junction';
    } else {
        if (is_dir($link) && count(scandir($link)) > 2) {
            // Preserve any legacy files before replacing the app-dir uploads folder.
            [$copyCode, , $copyErr] = run(['powershell.exe', '-NoProfile', '-Command',
                "Copy-Item -Path '{$psLink}\*' -Destination '{$psTarget}' -Recurse -Force -ErrorAction Stop"]);
            if ($copyCode !== 0) {
                $junction['message'] = 'uploads migration failed: ' . $copyErr;
            } else {
                run(['powershell.exe', '-NoProfile', '-Command',
                    "Remove-Item -Path '{$psLink}' -Recurse -Force -ErrorAction Stop"]);
            }
        } elseif (is_dir($link)) {
            @rmdir($link);
        }
        if (!file_exists($link)) {
            @mkdir(dirname($link), 0770, true);
            [$code, , $stderr] = run(['powershell.exe', '-NoProfile', '-Command',
                "New-Item -ItemType Junction -Path '{$psLink}' -Target '{$psTarget}' -Force | Out-Null"]);
            $junction['created'] = $code === 0;
            $junction['message'] = $code === 0 ? 'created' : $stderr;
        } elseif ($junction['message'] === 'not attempted') {
            $junction['message'] = 'existing non-empty directory/file; not replaced';
        }
    }
}
if ($junction['created']) {
    $verifyCommand = "\$t = (Get-Item -LiteralPath '{$psLink}' -Force).Target; if (\$t -is [array]) { \$t = \$t[0] }; [IO.Path]::GetFullPath(\$t)";
    [$vCode, $vOut, $vErr] = run(['powershell.exe', '-NoProfile', '-Command', $verifyCommand]);
    $resolvedActual = realpath(trim($vOut));
    $resolvedExpected = realpath($uploadsTarget);
    $junction['targetVerified'] = $vCode === 0 && $resolvedActual !== false && $resolvedExpected !== false
        && strcasecmp($resolvedActual, $resolvedExpected) === 0;
    if (!$junction['targetVerified']) {
        $junction['created'] = false;
        $junction['message'] = 'junction target verification failed: ' . trim($vOut . ' ' . $vErr);
    }
}
if (!$junction['created']) fail('uploads junction failed: ' . $junction['message']);

$installPhase = 'acl';
$acl = [];
$system = '*S-1-5-18';
$admins = '*S-1-5-32-544';
$users = '*S-1-5-32-545';

// icacls can return exit code 0 while reporting a partial failure (for example
// "Failed processing 1 files" when /T cannot reach a child). Treat both as a
// hard failure so a half-applied ACL can never be recorded as success.
$runAcl = function (array $command) use (&$acl): void {
    [$code, $stdout, $stderr] = run($command);
    $failed = $code !== 0
        || trim($stderr) !== ''
        || preg_match('/(?:Failed processing|失败处理)\s*[1-9]/iu', $stdout) === 1;
    $acl[] = [
        'command' => implode(' ', $command),
        'code' => $code,
        'ok' => !$failed,
        'stdout' => trim($stdout),
        'stderr' => trim($stderr),
    ];
    if ($failed) {
        fail('ACL failed: ' . implode(' ', $command) . ' ' . trim($stderr !== '' ? $stderr : $stdout));
    }
};

$aclSetup = [
    // Explicit inheritable full control for SYSTEM/Administrators. The root is
    // processed without /T: children inherit this, while the old inherited ACL
    // is removed at the very end (see $aclFinal).
    ['icacls.exe', $dataRoot, '/grant:r', "{$system}:(OI)(CI)F", "{$admins}:(OI)(CI)F", '/C'],
    // Traverse/list only on the root, config and data directories. These ACEs
    // are deliberately non-inheritable so Users cannot descend into MySQL data,
    // license, backups or uploads.
    ['icacls.exe', $dataRoot, '/grant:r', "{$users}:RX", '/C'],
    ['icacls.exe', $dataRoot . '\config', '/grant:r', "{$users}:RX", '/C'],
    ['icacls.exe', $dataRoot . '\data', '/grant:r', "{$users}:RX", '/C'],
    // Logs and diagnostics are the only readable subtrees.
    ['icacls.exe', $dataRoot . '\data\logs', '/grant:r', "{$users}:(OI)(CI)RX", '/T', '/C'],
    ['icacls.exe', $dataRoot . '\diagnostics', '/grant:r', "{$users}:(OI)(CI)RX", '/T', '/C'],
    // Explicit readable config only; secrets stay SYSTEM/Administrators.
    ['icacls.exe', $dataRoot . '\config\server.json', '/inheritance:r', '/grant:r', "{$system}:F", "{$admins}:F", "{$users}:R", '/C'],
    ['icacls.exe', $dataRoot . '\config\offline.env', '/inheritance:r', '/grant:r', "{$system}:F", "{$admins}:F", '/C'],
    ['icacls.exe', $dataRoot . '\config\mysql-root.txt', '/inheritance:r', '/grant:r', "{$system}:F", "{$admins}:F", '/C'],
    // Clock anchors: set the files' final DACLs before the license directory is
    // locked down, otherwise the unelevated installer loses traverse access to
    // its own files. The directory itself is restricted after secret checks.
    ['icacls.exe', $dataRoot . '\license\clock.key', '/inheritance:r', '/grant:r', "{$system}:F", "{$admins}:F", '/C'],
    ['icacls.exe', $dataRoot . '\license\clock.state', '/inheritance:r', '/grant:r', "{$system}:F", "{$admins}:F", '/C'],
];
if (is_file($dataRoot . '\config\admin-initial-password.txt')) {
    $aclSetup[] = ['icacls.exe', $dataRoot . '\config\admin-initial-password.txt', '/inheritance:r', '/grant:r', "{$system}:F", "{$admins}:F", '/C'];
}
foreach ($aclSetup as $command) $runAcl($command);

// Verify secret files before removing root inheritance. Their DACLs already
// have inheritance disabled, so this is their final state.
$aclSecret = [];
foreach ([
    'config/offline.env', 'config/mysql-root.txt', 'config/admin-initial-password.txt',
    'license/clock.key', 'license/clock.state',
] as $relative) {
    $path = $dataRoot . '/' . $relative;
    if (!is_file($path)) continue;
    [$code, $stdout, $stderr] = run(['icacls.exe', str_replace('/', '\\', $path)]);
    $leaked = preg_match('/(?:S-1-5-32-545|BUILTIN\\\\Users)/iu', $stdout) === 1;
    $aclSecret[] = [
        'path' => $relative,
        'code' => $code,
        'usersReadable' => $leaked,
        'stdout' => trim($stdout),
        'stderr' => trim($stderr),
    ];
    if ($code !== 0 || trim($stderr) !== '' || $leaked) {
        fail("secret ACL verification failed: {$relative}");
    }
}

// Remove the inherited root DACL last. Children keep their explicit Users ACEs
// and inherit only the SYSTEM/Administrators full-control ACE.
$runAcl(['icacls.exe', $dataRoot, '/inheritance:r', '/C']);

$aclVerify = [];
foreach (['', '\config', '\data', '\data\logs', '\diagnostics', '\license', '\config\server.json'] as $relative) {
    $path = $dataRoot . $relative;
    [$code, $stdout, $stderr] = run(['icacls.exe', $path]);
    $failed = $code !== 0
        || trim($stderr) !== ''
        || preg_match('/(?:Failed processing|失败处理)\s*[1-9]/iu', $stdout) === 1;
    $aclVerify[] = [
        'path' => $relative === '' ? '.' : ltrim($relative, '\\'),
        'code' => $code,
        'ok' => !$failed,
        'stdout' => trim($stdout),
        'stderr' => trim($stderr),
    ];
    if ($failed) fail('ACL verification failed: ' . $path);
}
$serverJsonAcl = (string)($aclVerify[count($aclVerify) - 1]['stdout'] ?? '');
if (preg_match('/(?:S-1-5-32-545|BUILTIN\\\\Users)/iu', $serverJsonAcl) !== 1) {
    fail('server.json is not readable by Users');
}
foreach ([
    'config/server.json', 'config/offline.env', 'config/installation.json', 'config/mysql-root.txt',
] as $requiredFile) {
    if (!is_file($dataRoot . '/' . $requiredFile)) fail("required config missing: {$requiredFile}");
}
if ($adminPassword === '' && !is_file($dataRoot . '/config/admin-initial-password.txt')) {
    fail('generated initial admin password file missing');
}

// Lock the license subtree only after every file has been verified. The service
// account is LocalSystem (SYSTEM); Users never traverse this subtree.
$runAcl(['icacls.exe', $dataRoot . '\license', '/inheritance:r', '/grant:r', "{$system}:(OI)(CI)F", "{$admins}:(OI)(CI)F", '/C']);

$installPhase = 'report-write';
$report = [
    'success' => true,
    'generatedAt' => gmdate('c'),
    'installRoot' => $installRoot,
    'dataRoot' => $dataRoot,
    'installationId' => $installationId,
    'productVersion' => $productVersion,
    'aes256gcmBackend' => $aes256gcmBackend,
    'hardwareFingerprint' => [
        'version' => 1,
        'algorithm' => 'sha256',
        'matchMin' => 2,
        'components' => $hardwareComponents,
    ],
    'clock' => ['keyId' => $clockKeyId, 'trustedUtc' => $clockNow, 'source' => 'installer'],
    'lan' => [
        'ip' => $lanIp,
        'url' => $lanUrl,
        'httpPort' => $httpPort,
        'source' => $lanIpOption !== '' ? 'option' : 'auto-detected',
        'urls' => [
            'h5' => $lanUrl,
            'boss' => $lanUrl . 'boss/',
            'kds' => $lanUrl . 'kds/',
            'waiter' => $lanUrl . 'waiter/',
        ],
    ],
    'qr' => ['currentKeyVersion' => $qrCurrentKeyVersion, 'keyCount' => count($qrKeys)],
    'shopCode' => $shopCode,
    'adminNo' => $adminNo,
    'mysql' => ['port' => $mysqlPort, 'database' => $dbName, 'user' => $dbUser, 'schema' => 'server/migrations/schema.sql', 'migrations' => 'server/migrations/migrations.json', 'verify' => $dbVerify ?? null, 'shutdown' => $mysqlCleanup],
    'acl' => $acl,
    'aclSecret' => $aclSecret,
    'aclVerify' => $aclVerify,
    'uploadsJunction' => $junction,
    'files' => ['offline.env', 'server.json', 'installation.json', 'mysql-root.txt', 'clock.key', 'clock.state', 'admin-initial-password.txt (only when generated)'],
];
if (!is_dir(dirname($reportPath)) && !@mkdir(dirname($reportPath), 0770, true) && !is_dir(dirname($reportPath))) {
    fail("cannot create report directory: " . dirname($reportPath));
}
$reportJson = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
if ($reportJson === false) fail('cannot encode install report: ' . json_last_error_msg());
if (file_put_contents($reportPath, $reportJson . "\n", LOCK_EX) === false) {
    fail("cannot write install report: {$reportPath}");
}
out('OFF-03_INIT_PASS installationId=' . $installationId);
