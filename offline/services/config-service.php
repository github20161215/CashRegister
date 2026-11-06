<?php

declare(strict_types=1);

/**
 * LishoufuSvc config API (localhost only).
 *
 * POST /config/server-address with Authorization: Bearer <cashier token>
 * body: {"url":"http://127.0.0.1:8081/","lanUrl":"http://192.168.1.10:8081/"}
 *
 * POST /backup/now with Authorization: Bearer <manager token>
 * body: {} (the manual backup entry; no paths are accepted from the request)
 *
 * The service validates the token directly against tbl_cashiers, then atomically
 * replaces %ProgramData%\Lishoufu\config\server.json. It never accepts a target
 * path or an arbitrary file write.
 */

const ROLE_ALLOW = ['老板', '店长', '管理员'];

function respond($conn, int $status, array $body): void
{
    $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $reason = [
        200 => 'OK', 400 => 'Bad Request', 401 => 'Unauthorized',
        403 => 'Forbidden', 404 => 'Not Found', 405 => 'Method Not Allowed',
        500 => 'Internal Server Error',
    ][$status] ?? 'Error';
    $payload = "HTTP/1.1 {$status} {$reason}\r\n"
        . "Content-Type: application/json; charset=utf-8\r\n"
        . "Content-Length: " . strlen($json) . "\r\n"
        . "Connection: close\r\n\r\n" . $json;
    @fwrite($conn, $payload);
    @fclose($conn);
}

function fail($conn, int $status, string $code, string $message): void
{
    respond($conn, $status, ['success' => false, 'code' => $status, 'errorCode' => $code, 'message' => $message]);
}

function configPath(): string
{
    return getenv('LSF_CONFIG_PATH') ?: 'C:\\ProgramData\\Lishoufu\\config\\server.json';
}

function readParams(): array
{
    $ini = getenv('LSF_OFFLINE_ENV') ?: dirname(configPath()) . DIRECTORY_SEPARATOR . 'offline.env';
    $params = is_file($ini) ? (parse_ini_file($ini, false, INI_SCANNER_NORMAL) ?: []) : [];
    return [
        'dsn' => getenv('LSF_DB_DSN') ?: (string)($params['DB_DSN'] ?? ''),
        'user' => getenv('LSF_DB_USER') ?: (string)($params['DB_USER'] ?? ''),
        'pass' => getenv('LSF_DB_PASS') ?: (string)($params['DB_PASS'] ?? ''),
    ];
}

function audit(string $event, array $data): void
{
    $dir = dirname(configPath());
    $log = getenv('LSF_AUDIT_LOG') ?: $dir . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'lishoufu-svc.log';
    if (!is_dir(dirname($log))) @mkdir(dirname($log), 0770, true);
    $line = json_encode(['at' => date('c'), 'event' => $event] + $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    @file_put_contents($log, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
}

function bearerToken(array $headers): string
{
    $value = $headers['authorization'] ?? '';
    return preg_match('/^Bearer\s+(.+)$/i', trim($value), $m) ? trim($m[1]) : '';
}

function validateUrl($value, string $name): string
{
    $url = trim((string)$value);
    if ($url === '' || strlen($url) > 512) throw new InvalidArgumentException("{$name} 必填且不超过 512 字符");
    $parts = parse_url($url);
    if (!$parts || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)
        || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
        throw new InvalidArgumentException("{$name} 必须是 http/https URL，且不得包含账号密码");
    }
    return rtrim($url, '/') . '/';
}

function runPowerShell(string $script): array
{
    $proc = proc_open(['powershell.exe', '-NoProfile', '-NonInteractive', '-Command', $script], [
        0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('无法启动文件替换器');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]); fclose($pipes[2]);
    $code = proc_close($proc);
    return [$code, trim((string)$stdout), trim((string)$stderr)];
}

function installRoot(): string
{
    $env = getenv('LSF_INSTALL_ROOT');
    if (is_string($env) && $env !== '') return rtrim($env, "\\/");
    return dirname(dirname(__DIR__));
}

function dataRoot(): string
{
    return dirname(dirname(configPath()));
}

/**
 * Run a bounded child process and return its output. Used only for the fixed
 * backup-now script path; the request cannot supply arguments.
 *
 * @return array{code:int,stdout:string,stderr:string,timedOut:bool}
 */
function runProcess(array $command, int $timeoutSeconds): array
{
    $proc = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('无法启动备份进程');
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $stdout = '';
    $stderr = '';
    $timedOut = false;
    $deadline = microtime(true) + $timeoutSeconds;
    while (true) {
        $status = proc_get_status($proc);
        $stdout .= (string)stream_get_contents($pipes[1]);
        $stderr .= (string)stream_get_contents($pipes[2]);
        if (!$status['running']) {
            $code = (int)$status['exitcode'];
            break;
        }
        if (microtime(true) >= $deadline) {
            $timedOut = true;
            proc_terminate($proc, 9);
            $code = 124;
            break;
        }
        usleep(50000);
    }
    fclose($pipes[1]);
    fclose($pipes[2]);
    $closed = proc_close($proc);
    if ($code === -1 && $closed >= 0) $code = $closed;
    return ['code' => $code, 'stdout' => trim($stdout), 'stderr' => trim($stderr), 'timedOut' => $timedOut];
}

function runBackupNow(): array
{
    $script = getenv('LSF_BACKUP_NOW_SCRIPT');
    if (!is_string($script) || $script === '') {
        $script = installRoot() . '/server/scripts/backup-now.ps1';
    }
    if (!is_file($script)) {
        throw new RuntimeException('备份入口不可用');
    }
    $result = runProcess([
        'powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass',
        '-File', $script,
        '-InstallRoot', installRoot(),
        '-DataRoot', dataRoot(),
        '-Json',
    ], 900);
    if ($result['timedOut']) throw new RuntimeException('备份超时，请查看诊断包/备份报告');
    if ($result['code'] !== 0) {
        $detail = $result['stderr'] !== '' ? $result['stderr'] : $result['stdout'];
        throw new RuntimeException('备份失败: ' . substr($detail, 0, 1000));
    }
    $decoded = json_decode($result['stdout'], true);
    if (!is_array($decoded)) throw new RuntimeException('备份报告无效');
    return $decoded;
}

function atomicWrite(string $target, array $payload): void
{
    $dir = dirname($target);
    if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
        throw new RuntimeException('无法创建配置目录');
    }
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "
";
    $tmp = tempnam($dir, 'server.');
    if ($tmp === false) throw new RuntimeException('无法创建临时配置');
    if (file_put_contents($tmp, $json, LOCK_EX) === false) {
        @unlink($tmp);
        throw new RuntimeException('临时配置写入失败');
    }
    $bak = $target . '.bak';
    $psTmp = str_replace("'", "''", $tmp);
    $psTarget = str_replace("'", "''", $target);
    $psBak = str_replace("'", "''", $bak);
    try {
        if (getenv('LSF_CONFIG_TEST_FAIL_REPLACE') === '1') {
            throw new RuntimeException('配置替换失败（注入），目标未修改');
        }
        // Test hook: kill after temp creation, before the single atomic replace.
        if (getenv('LSF_CONFIG_TEST_KILL_BEFORE_REPLACE') === '1') {
            @unlink($tmp);
            exit(9);
        }
        if (is_file($target)) {
            // File.Replace is a single filesystem operation: destination is never
            // absent, and the old content is written to $bak as part of the call.
            [$code, , $stderr] = runPowerShell(
                "[System.IO.File]::Replace('{$psTmp}','{$psTarget}','{$psBak}',\$true)"
            );
            if ($code !== 0) {
                throw new RuntimeException('配置原子替换失败，目标未修改: ' . $stderr);
            }
        } else {
            [$code, , $stderr] = runPowerShell(
                "[System.IO.File]::Move('{$psTmp}','{$psTarget}')"
            );
            if ($code !== 0) {
                throw new RuntimeException('配置创建失败，目标未修改: ' . $stderr);
            }
        }
        // Test hook: kill immediately after the atomic replace.
        if (getenv('LSF_CONFIG_TEST_KILL_AFTER_REPLACE') === '1') {
            exit(9);
        }
        @chmod($target, 0640);
    } catch (Throwable $e) {
        @unlink($tmp);
        throw $e;
    }
}


// WinSW injects DEPLOYMENT_MODE=offline. Refuse to start when the protected
// configuration is missing/incomplete or contradicts the hard offline mode.
if (getenv('DEPLOYMENT_MODE') === 'offline') {
    $ini = getenv('LSF_OFFLINE_ENV') ?: dirname(configPath()) . DIRECTORY_SEPARATOR . 'offline.env';
    $params = is_file($ini) ? (parse_ini_file($ini, false, INI_SCANNER_NORMAL) ?: []) : [];
    $fileMode = isset($params['DEPLOYMENT_MODE']) ? trim((string)$params['DEPLOYMENT_MODE']) : '';
    $missing = $params === [];
    foreach (['DB_DSN', 'DB_USER', 'DB_PASS'] as $requiredField) {
        if (!isset($params[$requiredField]) || trim((string)$params[$requiredField]) === '') {
            $missing = true;
        }
    }
    if ($missing || ($fileMode !== '' && $fileMode !== 'offline')) {
        fwrite(STDERR, "LishoufuSvc offline configuration missing/incomplete/conflicting: {$ini}\n");
        exit(2);
    }
}

$host = '127.0.0.1';
$port = (int)(getenv('LSF_CONFIG_PORT') ?: 8082);
$server = @stream_socket_server("tcp://{$host}:{$port}", $errno, $errstr);
if (!$server) {
    fwrite(STDERR, "LishoufuSvc listen failed: {$errstr} ({$errno})\n");
    exit(2);
}
audit('service_start', ['listen' => "{$host}:{$port}"]);

while (true) {
    $conn = @stream_socket_accept($server, -1, $peer);
    if (!$conn) continue;
    $remote = (string)$peer;
    // Only loopback clients. The listener itself is bound to 127.0.0.1, this is
    // a second line of defence against misconfiguration.
    if (!preg_match('/^(127\.0\.0\.1|\[::1\]):\d+$/', $remote)) {
        fail($conn, 403, 'E_CONFIG_LOCAL_ONLY', '仅允许本机访问配置服务');
        continue;
    }
    stream_set_timeout($conn, 5);
    $raw = '';
    while (!str_contains($raw, "\r\n\r\n") && strlen($raw) < 16384) {
        $chunk = fread($conn, 4096);
        if ($chunk === '' || $chunk === false) break;
        $raw .= $chunk;
    }
    $head = explode("\r\n\r\n", $raw, 2)[0] ?? '';
    $lines = explode("\r\n", $head);
    $requestLine = array_shift($lines) ?: '';
    $headers = [];
    foreach ($lines as $line) {
        $pos = strpos($line, ':');
        if ($pos === false) continue;
        $headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
    }
    if (!preg_match('/^(GET|POST)\s+(\S+)\s+HTTP\/1\.[01]$/', $requestLine, $m)) {
        fail($conn, 400, 'E_BAD_REQUEST', '请求格式错误');
        continue;
    }
    $method = $m[1];
    $path = parse_url($m[2], PHP_URL_PATH) ?: '/';
    $headerEnd = strpos($raw, "\r\n\r\n");
    $bodyRaw = $headerEnd === false ? '' : substr($raw, $headerEnd + 4);
    $contentLength = (int)($headers['content-length'] ?? 0);
    if (strtolower((string)($headers['expect'] ?? '')) === '100-continue') {
        @fwrite($conn, "HTTP/1.1 100 Continue\r\n\r\n");
    }
    if ($contentLength > 8192) {
        fail($conn, 400, 'E_CONFIG_INVALID', '请求体过大');
        continue;
    }
    while (strlen($bodyRaw) < $contentLength) {
        $chunk = fread($conn, $contentLength - strlen($bodyRaw));
        if ($chunk === '' || $chunk === false) break;
        $bodyRaw .= $chunk;
    }

    if ($method === 'GET' && $path === '/health') {
        respond($conn, 200, ['success' => true, 'service' => 'LishoufuSvc', 'listen' => "{$host}:{$port}"]);
        continue;
    }
    $knownPaths = ['/config/server-address', '/backup/now'];
    if (!in_array($path, $knownPaths, true)) {
        fail($conn, 404, 'E_NOT_FOUND', '接口不存在');
        continue;
    }
    if ($method !== 'POST') {
        fail($conn, 405, 'E_METHOD_NOT_ALLOWED', '仅支持 POST');
        continue;
    }

    $token = bearerToken($headers);
    if ($token === '') { fail($conn, 401, 'E_AUTH_REQUIRED', '需要店长/管理员/老板 token'); continue; }
    $params = readParams();
    if ($params['dsn'] === '') { fail($conn, 500, 'E_CONFIG_DB', '配置服务数据库未配置'); continue; }

    try {
        $pdo = new PDO($params['dsn'], $params['user'], $params['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        $stmt = $pdo->prepare('SELECT id, employee_no, role, status, token_expires_at FROM tbl_cashiers WHERE token = :t LIMIT 1');
        $stmt->execute([':t' => $token]);
        $cashier = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        audit('db_error', ['error' => $e->getMessage()]);
        fail($conn, 500, 'E_CONFIG_DB', '配置服务数据库不可用');
        continue;
    }
    if (!$cashier) { fail($conn, 401, 'E_UNAUTHORIZED', 'token 无效'); continue; }
    if ((string)$cashier['status'] !== '正常') { fail($conn, 403, 'E_ACCOUNT_DISABLED', '账号不可用'); continue; }
    if (!in_array((string)$cashier['role'], ROLE_ALLOW, true)) {
        fail($conn, 403, 'E_CONFIG_ROLE', '需要店长/管理员/老板权限');
        continue;
    }
    if (!empty($cashier['token_expires_at']) && strtotime((string)$cashier['token_expires_at']) < time()) {
        fail($conn, 401, 'E_TOKEN_EXPIRED', 'token 已过期');
        continue;
    }

    if ($path === '/backup/now') {
        try {
            if (trim($bodyRaw) !== '' && trim($bodyRaw) !== '{}') {
                throw new InvalidArgumentException('备份接口不接受参数');
            }
            $report = runBackupNow();
            audit('backup_now', [
                'actorNo' => (string)$cashier['employee_no'], 'role' => (string)$cashier['role'],
                'ok' => (bool)($report['ok'] ?? false),
                'container' => (string)($report['container'] ?? ''),
                'remote' => $remote,
            ]);
            respond($conn, 200, ['success' => true, 'data' => $report]);
        } catch (InvalidArgumentException $e) {
            fail($conn, 400, 'E_CONFIG_INVALID', $e->getMessage());
        } catch (Throwable $e) {
            audit('backup_now_error', ['error' => $e->getMessage()]);
            fail($conn, 500, 'E_BACKUP_FAILED', substr($e->getMessage(), 0, 500));
        }
        continue;
    }

    $body = json_decode($bodyRaw, true);
    try {
        if (!is_array($body)) throw new InvalidArgumentException('请求体必须是 JSON');
        $url = validateUrl($body['url'] ?? '', 'url');
        $lanUrl = array_key_exists('lanUrl', $body) ? validateUrl($body['lanUrl'], 'lanUrl') : '';
        $payload = ['url' => $url];
        if ($lanUrl !== '') $payload['lanUrl'] = $lanUrl;
        atomicWrite(configPath(), $payload);
        audit('config_updated', [
            'actorNo' => (string)$cashier['employee_no'], 'role' => (string)$cashier['role'],
            'url' => $url, 'lanUrl' => $lanUrl, 'remote' => $remote,
        ]);
        respond($conn, 200, ['success' => true, 'data' => $payload + ['updatedAt' => date('c')]]);
    } catch (InvalidArgumentException $e) {
        fail($conn, 400, 'E_CONFIG_INVALID', $e->getMessage());
    } catch (Throwable $e) {
        audit('config_error', ['error' => $e->getMessage()]);
        fail($conn, 500, 'E_CONFIG_WRITE', '配置写入失败');
    }
}
