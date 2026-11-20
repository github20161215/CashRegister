<?php

declare(strict_types=1);

/**
 * OFF-06 diagnostics bundle.
 *
 * Builds an unencrypted but secret-free ZIP for support:
 *   summary.json, license.json, backups.json, services/ports/system, redacted
 *   logs/**, exclusions.json, scan.json, manifest.json, SHA256SUMS.
 *
 * Never included: config/offline.env, config/mysql-root.txt,
 * config/admin-initial-password.txt, license/clock.key, backups/backup.key,
 * recovery passphrases or vendor private keys. Logs are redacted before they
 * are written; the finished tree is scanned again and generation fails if any
 * forbidden name or unredacted credential pattern remains.
 *
 * Usage:
 *   php diagnose-instance.php --install-root=C:\Lishoufu --data-root=C:\ProgramData\Lishoufu
 *       [--out=FILE] [--no-logs] [--json]
 *
 * Exit codes: 0 success, 2 failure (DIAG_FAIL on stderr).
 */

$opts = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z0-9-]+)=(.*)$/', $arg, $m)) $opts[$m[1]] = $m[2];
    elseif (preg_match('/^--([a-z0-9-]+)$/', $arg, $m)) $opts[$m[1]] = true;
}

$installRoot = rtrim((string)($opts['install-root'] ?? 'C:\\Lishoufu'), "\\/");
$dataRoot = rtrim((string)($opts['data-root'] ?? 'C:\\ProgramData\\Lishoufu'), "\\/");
$jsonOutput = isset($opts['json']);
$includeLogs = !isset($opts['no-logs']);
$testMode = getenv('LSF_DIAG_TEST') === '1' && isset($opts['test-mode']);
$testKillAfter = (string)($opts['test-kill-after'] ?? '');
$testFailAfter = (string)($opts['test-fail-after'] ?? '');
$injectLeak = $testMode && isset($opts['test-inject-leak']);
$force = isset($opts['force']);

$diagDir = $dataRoot . '/diagnostics';
$backupsDir = $dataRoot . '/backups';
$runId = gmdate('Ymd\THis\Z') . '-' . bin2hex(random_bytes(4));
$stage = $diagDir . '/.diag-' . $runId;
$finalPath = (string)($opts['out'] ?? ($diagDir . '/Lishoufu-diagnostics-' . $runId . '.zip'));
$zipTmp = $finalPath . '.tmp-' . $runId;
$lockHandle = null;
$failure = null;

const DIAG_MAX_LOG_FILE = 2097152;
const DIAG_MAX_LOG_TOTAL = 67108864;
const DIAG_MAX_LOG_FILES = 200;

function failWith(string $message): void
{
    throw new RuntimeException($message);
}

function maybeTestKill(string $stageName, string $option, bool $testMode): void
{
    if ($testMode && $option !== '' && $option === $stageName) {
        fwrite(STDERR, 'DIAG_TEST_KILL ' . $stageName . PHP_EOL);
        exit(137);
    }
}

function writeJson(string $path, array $value): void
{
    $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if (!is_string($json) || file_put_contents($path, $json . "\n", LOCK_EX) === false) {
        failWith('cannot write diagnostics file: ' . basename($path));
    }
}

/** @return array{code:int,stdout:string,stderr:string,timedOut:bool} */
function runProcess(array $command, int $timeoutSeconds = 30): array
{
    $proc = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) failWith('cannot start process: ' . $command[0]);
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $stdout = '';
    $stderr = '';
    $timedOut = false;
    $deadline = microtime(true) + $timeoutSeconds;
    while (true) {
        $status = proc_get_status($proc);
        $chunk = stream_get_contents($pipes[1]);
        if (is_string($chunk)) $stdout .= $chunk;
        $chunk = stream_get_contents($pipes[2]);
        if (is_string($chunk)) $stderr .= $chunk;
        if (!$status['running']) {
            $code = (int)($status['exitcode']);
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
    return ['code' => $code, 'stdout' => (string)$stdout, 'stderr' => (string)$stderr, 'timedOut' => $timedOut];
}

function readJsonFile(string $path): ?array
{
    if (!is_file($path)) return null;
    $raw = @file_get_contents($path);
    if (!is_string($raw)) return null;
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

function isReparse(string $path): bool
{
    if (is_link($path)) return true;
    $stat = @lstat($path);
    if (!is_array($stat)) return true;
    // Windows PHP's lstat() mode carries Win32 attributes, not POSIX type
    // bits; only FILE_ATTRIBUTE_REPARSE_POINT (0x400) means a link/junction.
    if (PHP_OS_FAMILY === 'Windows') {
        return (((int)$stat['mode']) & 0x400) !== 0;
    }
    return (((int)$stat['mode']) & 0120000) !== 0;
}

function removeTree(string $path): void
{
    if (!is_dir($path)) return;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        if ($item->isDir() && !$item->isLink()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($path);
}

/** @return array{host:string,port:int,dbname:string} */
function parseDsn(string $dsn): array
{
    $parts = [];
    foreach (explode(';', $dsn) as $part) {
        $kv = explode('=', $part, 2);
        if (count($kv) === 2) $parts[strtolower(trim($kv[0]))] = trim($kv[1]);
    }
    return [
        'host' => (string)($parts['host'] ?? '127.0.0.1'),
        'port' => (int)($parts['port'] ?? 3306),
        'dbname' => (string)($parts['dbname'] ?? ''),
    ];
}

/** @return list<string> */
function backupExclusions(): array
{
    $defaults = [
        'config/mysql-root.txt',
        'config/admin-initial-password.txt',
        'license/clock.key',
        'backups/backup.key',
    ];
    $path = __DIR__ . '/../backup/exclusions.json';
    if (!is_file($path)) return $defaults;
    $decoded = json_decode((string)file_get_contents($path), true);
    if (!is_array($decoded) || !is_array($decoded['neverInclude'] ?? null)) return $defaults;
    $list = [];
    foreach ($decoded['neverInclude'] as $item) {
        if (is_string($item) && $item !== '') $list[] = str_replace('\\', '/', $item);
    }
    return $list === [] ? $defaults : array_values(array_unique($list));
}

/**
 * Sensitive literal values from offline.env; values are never written anywhere.
 * @return list<string>
 */
function sensitiveValues(?array $env): array
{
    if (!is_array($env)) return [];
    $values = [];
    foreach ($env as $key => $value) {
        if (!is_string($value) || strlen($value) < 4) continue;
        if (preg_match('/(PASS|SECRET|TOKEN|PRIVATE)/i', (string)$key) !== 1) continue;
        if (preg_match('/(_FILE|_PATH|_DIR|_ID)$/i', (string)$key) === 1) continue;
        $values[] = $value;
    }
    return array_values(array_unique($values));
}

function normalizeLogText(string $text): string
{
    if (str_starts_with($text, "\xFF\xFE")) {
        return (string)mb_convert_encoding(substr($text, 2), 'UTF-8', 'UTF-16LE');
    }
    if (str_starts_with($text, "\xFE\xFF")) {
        return (string)mb_convert_encoding(substr($text, 2), 'UTF-8', 'UTF-16BE');
    }
    // WinSW/PowerShell redirects may emit BOM-less UTF-16LE. A run of NUL
    // bytes in ASCII text is the reliable signal.
    $sample = substr($text, 0, 200);
    if (substr_count($sample, "\0") > strlen($sample) / 4) {
        $converted = @mb_convert_encoding($text, 'UTF-8', 'UTF-16LE');
        if (is_string($converted) && $converted !== '') return $converted;
    }
    return $text;
}

/** @return array{text:string,count:int} */
function redactText(string $text, array $secretValues): array
{
    $text = normalizeLogText($text);
    $count = 0;
    $replace = static function (array $m) use (&$count): string {
        if (($m[3] ?? '') === '[REDACTED]') return $m[0];
        $count++;
        return $m[1] . $m[2] . '[REDACTED]';
    };
    $text = preg_replace_callback(
        '/(?i)\b(password|passwd|pwd|db_pass|passphrase|secret|api[_-]?key|private[_-]?key|login_token)\b(\s*[:=]\s*)([^\s,;"\']+)/',
        $replace,
        $text
    ) ?? $text;
    $text = preg_replace_callback(
        '/(?i)("(?:password|passwd|pwd|db_pass|passphrase|secret|token|login_token|api[_-]?key|private[_-]?key)"\s*:\s*")([^"]*)(")/',
        static function (array $m) use (&$count): string {
            if ($m[2] === '[REDACTED]') return $m[0];
            $count++;
            return $m[1] . '[REDACTED]' . $m[3];
        },
        $text
    ) ?? $text;
    $text = preg_replace_callback(
        '/(?i)\bBearer\s+([A-Za-z0-9._~+\/=-]{8,})/',
        static function (array $m) use (&$count): string {
            if ($m[1] === '[REDACTED]') return $m[0];
            $count++;
            return 'Bearer [REDACTED]';
        },
        $text
    ) ?? $text;
    foreach ($secretValues as $value) {
        if ($value === '' || $value === '[REDACTED]') continue;
        $replaced = str_replace($value, '[REDACTED]', $text);
        if ($replaced !== $text) {
            $count++;
            $text = $replaced;
        }
    }
    return ['text' => $text, 'count' => $count];
}

/** @return array<string,mixed> */
function systemSummary(): array
{
    $script = <<<'PS'
[Console]::OutputEncoding=[Text.Encoding]::UTF8
try {
  $services = @('LishoufuMySQL','LishoufuPHP','LishoufuWeb','LishoufuSvc','LishoufuPrintWorker') | ForEach-Object {
    $s = Get-Service -Name $_ -ErrorAction SilentlyContinue
    if ($s) { [pscustomobject]@{ name=$_; status=[string]$s.Status; startType=[string]$s.StartType } }
    else { [pscustomobject]@{ name=$_; status='Missing'; startType='' } }
  }
  $ports = @(Get-NetTCPConnection -State Listen -ErrorAction SilentlyContinue |
    Where-Object { @(8081,8082,9000,3306,9100) -contains $_.LocalPort } |
    Select-Object LocalAddress,LocalPort,OwningProcess)
  $route = Get-NetRoute -DestinationPrefix '0.0.0.0/0' -ErrorAction SilentlyContinue |
    Sort-Object -Property RouteMetric, ifIndex | Select-Object -First 1
  $lanIp = $null
  if ($null -ne $route) {
    $lanIp = Get-NetIPAddress -InterfaceIndex $route.InterfaceIndex -AddressFamily IPv4 -ErrorAction SilentlyContinue |
      Where-Object { $_.IPAddress -notmatch '^(127\.|169\.254\.|0\.)' } |
      Sort-Object -Property SkipAsSource, PrefixLength -Descending |
      Select-Object -First 1 -ExpandProperty IPAddress
  }
  $fw = Get-NetFirewallRule -DisplayName 'Lishoufu HTTP 8081' -ErrorAction SilentlyContinue
  $fwOk = $false
  if ($fw) {
    $pf = $fw | Get-NetFirewallPortFilter
    $af = $fw | Get-NetFirewallAddressFilter
    $profiles = @($fw.Profile.ToString().Split(',') | ForEach-Object { $_.Trim() })
    $fwOk = ([string]$fw.Enabled -eq 'True') -and ($fw.Direction -eq 'Inbound') -and
      ($fw.Action -eq 'Allow') -and (([string]$pf.Protocol).ToUpperInvariant() -eq 'TCP') -and
      (($profiles -contains 'Domain') -and ($profiles -contains 'Private') -and ($profiles -contains 'Public')) -and
      (@($af.RemoteAddress | ForEach-Object { [string]$_ }) -contains 'LocalSubnet')
  }
  [pscustomobject]@{
    services=@($services)
    ports=@($ports)
    os=[Environment]::OSVersion.VersionString
    computer=$env:COMPUTERNAME
    lan=[pscustomobject]@{
      currentIp=$lanIp
      firewallRule=$(if ($fw) { 'Lishoufu HTTP 8081' } else { $null })
      firewallOk=$fwOk
      firewallProfiles=$(if ($fw) { @($fw.Profile.ToString().Split(',') | ForEach-Object { $_.Trim() }) } else { @() })
      listen8081=@($ports | Where-Object { $_.LocalPort -eq 8081 } | Select-Object -ExpandProperty LocalAddress -Unique)
    }
  } | ConvertTo-Json -Depth 6 -Compress
} catch {
  [pscustomobject]@{ error=$_.Exception.Message } | ConvertTo-Json -Compress
}
PS;
    $r = runProcess([
        'powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass',
        '-Command', $script,
    ], 30);
    $decoded = json_decode(trim($r['stdout']), true);
    if (!is_array($decoded)) {
        return ['available' => false, 'error' => trim($r['stderr'] !== '' ? $r['stderr'] : $r['stdout'])];
    }
    $decoded['available'] = !isset($decoded['error']);
    return $decoded;
}

/** @return array<string,mixed> */
function licenseSummary(string $installRoot, string $dataRoot, ?array $env, string $installationId): array
{
    $dsn = is_array($env) ? (string)($env['DB_DSN'] ?? '') : '';
    if ($dsn === '') return ['available' => false, 'error' => 'offline.env DB_DSN is missing'];
    $db = parseDsn($dsn);
    try {
        $pdo = new PDO(
            "mysql:host={$db['host']};port={$db['port']};dbname={$db['dbname']};charset=utf8mb4",
            (string)($env['DB_USER'] ?? ''),
            (string)($env['DB_PASS'] ?? ''),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
        $out = [
            'available' => true,
            'database' => $db['dbname'],
            'serverVersion' => (string)$pdo->query('SELECT VERSION()')->fetchColumn(),
            'queryErrors' => [],
        ];
        $rowSet = static function (string $label, callable $query) use (&$out): mixed {
            try {
                return $query();
            } catch (Throwable $e) {
                $out['queryErrors'][] = $label . ': ' . $e->getMessage();
                return null;
            }
        };
        $out['licensesByStatus'] = $rowSet('licenses', fn() => $pdo->query(
            'SELECT status, COUNT(*) AS n FROM tbl_licenses GROUP BY status ORDER BY status'
        )->fetchAll());
        $out['licenseExpiry'] = $rowSet('licenseExpiry', fn() => $pdo->query(
            'SELECT MAX(valid_until) AS maxValidUntil, COUNT(*) AS n FROM tbl_licenses'
        )->fetch());
        $out['entitlements'] = $rowSet('entitlements', fn() => $pdo->query(
            'SELECT entitlement_code, status, SUM(quantity) AS quantity
               FROM tbl_license_entitlements GROUP BY entitlement_code, status
              ORDER BY entitlement_code, status'
        )->fetchAll());
        $out['activeAssignments'] = $rowSet('activeAssignments', fn() => $pdo->query(
            "SELECT e.entitlement_code, COUNT(*) AS n
               FROM tbl_license_device_assignments a
               JOIN tbl_license_entitlements e ON e.id=a.entitlement_id
              WHERE a.status='active' GROUP BY e.entitlement_code ORDER BY e.entitlement_code"
        )->fetchAll());
        $out['devices'] = $rowSet('devices', fn() => $pdo->query(
            'SELECT device_type, status, COUNT(*) AS n FROM tbl_registered_devices
              GROUP BY device_type, status ORDER BY device_type, status'
        )->fetchAll());
        $out['clock'] = $rowSet('clock', function () use ($pdo, $installationId): ?array {
            $stmt = $pdo->prepare(
                'SELECT installation_id,last_trusted_utc,max_seen_utc,anomaly_count,last_anomaly_at,last_source,updated_at
                   FROM tbl_license_clock WHERE installation_id=:id LIMIT 1'
            );
            $stmt->execute([':id' => $installationId]);
            $row = $stmt->fetch();
            return $row ?: null;
        });
        $out['schemaMigrations'] = $rowSet('schemaMigrations', fn() => $pdo->query(
            'SELECT COUNT(*) AS n FROM schema_migrations'
        )->fetch());
        $out['latestMigration'] = $rowSet('latestMigration', fn() => $pdo->query(
            'SELECT filename, kind FROM schema_migrations ORDER BY filename DESC LIMIT 1'
        )->fetch() ?: null);
        $manifestPath = $installRoot . '/server/migrations/migrations.json';
        $manifest = readJsonFile($manifestPath);
        $installed = [];
        if (is_array($manifest)) {
            $schemaEntry = $manifest['schema'] ?? null;
            if (is_array($schemaEntry) && is_string($schemaEntry['path'] ?? null)) {
                $installed[$schemaEntry['path']] = (string)($schemaEntry['sha256'] ?? '');
            }
            foreach ((array)($manifest['migrations'] ?? []) as $entry) {
                if (is_array($entry) && is_string($entry['path'] ?? null)) {
                    $installed[$entry['path']] = (string)($entry['sha256'] ?? '');
                }
            }
        }
        $dbRows = $rowSet('schemaRows', fn() => $pdo->query(
            'SELECT filename, sha256 FROM schema_migrations'
        )->fetchAll());
        $dbSet = [];
        foreach ((array)$dbRows as $row) $dbSet[(string)$row['filename']] = (string)$row['sha256'];
        ksort($installed);
        ksort($dbSet);
        $out['schemaCompatible'] = ($installed !== [] && ($dbSet !== []) && $installed === $dbSet);
        $out['queryErrors'] = $out['queryErrors'] === [] ? null : $out['queryErrors'];
        return $out;
    } catch (Throwable $e) {
        return ['available' => false, 'error' => $e->getMessage()];
    }
}

/** @return array<string,mixed> */
function backupInventory(string $backupsDir): array
{
    $dirs = ['root' => $backupsDir, 'daily' => $backupsDir . '/daily', 'weekly' => $backupsDir . '/weekly', 'manual' => $backupsDir . '/manual'];
    $inventory = ['count' => 0, 'localOnly' => 0, 'portable' => 0, 'invalidHeader' => 0, 'items' => []];
    foreach ($dirs as $label => $dir) {
        if (!is_dir($dir)) continue;
        foreach (scandir($dir) ?: [] as $name) {
            if (!str_ends_with(strtolower($name), '.lsfbak')) continue;
            $path = $dir . DIRECTORY_SEPARATOR . $name;
            if (isReparse($path) || !is_file($path)) continue;
            if ($inventory['count'] >= 500) break 2;
            $item = [
                'area' => $label, 'name' => $name, 'size' => (int)filesize($path),
                'modifiedAt' => gmdate('c', (int)filemtime($path)),
                'format' => null, 'version' => null, 'createdAt' => null,
                'mode' => null, 'recipients' => [], 'payloadSha256' => null,
            ];
            $fh = @fopen($path, 'rb');
            if (!$fh) { $inventory['invalidHeader']++; continue; }
            try {
                $prefix = fread($fh, 12);
                if (!is_string($prefix) || strlen($prefix) !== 12 || substr($prefix, 0, 8) !== "LSFBAK1\n") {
                    $inventory['invalidHeader']++;
                    continue;
                }
                $len = unpack('N', substr($prefix, 8, 4))[1] ?? 0;
                if ($len <= 0 || $len > 1048576) { $inventory['invalidHeader']++; continue; }
                $header = json_decode((string)fread($fh, $len), true);
                if (!is_array($header)) { $inventory['invalidHeader']++; continue; }
                $item['format'] = $header['format'] ?? null;
                $item['version'] = $header['version'] ?? null;
                $item['createdAt'] = $header['metadata']['createdAt'] ?? null;
                $item['mode'] = $header['metadata']['mode'] ?? null;
                $item['payloadSha256'] = $header['payload']['sha256'] ?? null;
                foreach ((array)($header['recipients'] ?? []) as $recipient) {
                    if (is_array($recipient)) {
                        $item['recipients'][] = [
                            'type' => (string)($recipient['type'] ?? ''),
                            'keyId' => (string)($recipient['keyId'] ?? ''),
                        ];
                    }
                }
            } finally {
                fclose($fh);
            }
            if ($item['mode'] === 'local-only') $inventory['localOnly']++;
            if ($item['mode'] === 'portable') $inventory['portable']++;
            $inventory['count']++;
            $inventory['items'][] = $item;
        }
    }
    return $inventory;
}

/**
 * @return array{files:int,redactions:int,totalBytes:int,skipped:int}
 */
function collectLogs(string $installRoot, string $dataRoot, string $stage, array $secretValues): array
{
    $sources = [
        'data' => $dataRoot . '/data/logs',
        'diagnostics' => $dataRoot . '/diagnostics',
        'nginx' => $installRoot . '/server/nginx/logs',
    ];
    $stats = ['files' => 0, 'redactions' => 0, 'totalBytes' => 0, 'skipped' => 0];
    foreach ($sources as $label => $root) {
        if (!is_dir($root)) continue;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($iterator as $item) {
            if ($stats['files'] >= DIAG_MAX_LOG_FILES) break 2;
            $path = $item->getPathname();
            if (isReparse($path) || !$item->isFile()) continue;
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (!in_array($ext, ['log', 'txt', 'jsonl'], true)) continue;
            $relative = ltrim(str_replace('\\', '/', substr($path, strlen($root))), '/');
            if ($relative === '' || str_contains($relative, '..')) continue;
            // Never read our own staging tree or a previous bundle back into
            // the new bundle.
            if (str_contains('/' . $relative, '/.diag-')) continue;
            if (str_ends_with(strtolower($relative), '.zip')) continue;
            $size = (int)filesize($path);
            if ($size <= 0) continue;
            if ($stats['totalBytes'] + min($size, DIAG_MAX_LOG_FILE) > DIAG_MAX_LOG_TOTAL) {
                $stats['skipped']++;
                continue;
            }
            $read = min($size, DIAG_MAX_LOG_FILE);
            $fh = @fopen($path, 'rb');
            if (!$fh) { $stats['skipped']++; continue; }
            if ($size > $read) fseek($fh, $size - $read);
            $text = (string)stream_get_contents($fh);
            fclose($fh);
            $redacted = redactText($text, $secretValues);
            $target = $stage . '/logs/' . $label . '/' . $relative;
            $parent = dirname($target);
            if (!is_dir($parent) && !mkdir($parent, 0770, true) && !is_dir($parent)) {
                failWith('cannot create diagnostics logs directory');
            }
            if (file_put_contents($target, $redacted['text'], LOCK_EX) === false) {
                failWith('cannot write redacted log: ' . $label . '/' . $relative);
            }
            $stats['files']++;
            $stats['redactions'] += $redacted['count'];
            $stats['totalBytes'] += strlen($redacted['text']);
        }
    }
    return $stats;
}

/**
 * @param list<string> $exclusions
 * @param list<string> $secretValues
 * @return array{hits:list<string>,filesScanned:int,forbiddenNames:list<string>}
 */
function scanBundle(string $stage, array $exclusions, array $secretValues): array
{
    $forbiddenNames = ['offline.env', 'mysql-root.txt', 'admin-initial-password.txt', 'clock.key', 'backup.key', 'db.php', 'db.local.php'];
    $forbiddenExt = ['pem', 'key', 'pfx', 'p12'];
    $hits = [];
    $filesScanned = 0;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($iterator as $item) {
        if (isReparse($item->getPathname()) || !$item->isFile()) {
            $hits[] = 'unexpected non-file entry: ' . $item->getPathname();
            continue;
        }
        $relative = ltrim(str_replace('\\', '/', substr($item->getPathname(), strlen($stage))), '/');
        if ($relative === 'SHA256SUMS') continue;
        $name = strtolower(basename($relative));
        if (in_array($name, $forbiddenNames, true)) {
            $hits[] = 'forbidden file name: ' . $relative;
            continue;
        }
        if (in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), $forbiddenExt, true)) {
            $hits[] = 'forbidden file type: ' . $relative;
            continue;
        }
        foreach ($exclusions as $excluded) {
            if ($relative === $excluded) $hits[] = 'forbidden path: ' . $relative;
        }
        if ($item->getSize() > 5 * 1024 * 1024) continue;
        $text = @file_get_contents($item->getPathname());
        if (!is_string($text)) continue;
        $filesScanned++;
        $patterns = [
            '/(?i)\b(password|passwd|pwd|db_pass|passphrase|secret|api[_-]?key|private[_-]?key)\b(\s*[:=]\s*)(?!\[REDACTED\])[^\s,;"\']{3,}/',
            '/(?i)"(?:password|passwd|pwd|db_pass|passphrase|secret|token|login_token|api[_-]?key|private[_-]?key)"\s*:\s*"(?!\[REDACTED\])[^"]{3,}"/',
            '/(?i)\bBearer\s+(?!\[REDACTED\])[A-Za-z0-9._~+\/=-]{8,}/',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                $hits[] = 'credential pattern in ' . $relative;
                break;
            }
        }
        foreach ($secretValues as $value) {
            if ($value !== '' && str_contains($text, $value)) {
                $hits[] = 'known secret value in ' . $relative;
                break;
            }
        }
    }
    return ['hits' => array_values(array_unique($hits)), 'filesScanned' => $filesScanned, 'forbiddenNames' => $forbiddenNames];
}

function zipStage(string $stage, string $zipPath): int
{
    if (!class_exists('ZipArchive')) failWith('ZipArchive is not available');
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        failWith('cannot create diagnostics zip');
    }
    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($iterator as $item) {
        if (!$item->isFile() || $item->isLink()) continue;
        $relative = ltrim(str_replace('\\', '/', substr($item->getPathname(), strlen($stage))), '/');
        $files[] = $relative;
    }
    sort($files, SORT_STRING);
    foreach ($files as $relative) {
        if (!$zip->addFile($stage . '/' . $relative, $relative)) {
            $zip->close();
            failWith('cannot add file to diagnostics zip: ' . $relative);
        }
    }
    $zip->close();
    return count($files);
}

try {
    if (is_file($backupsDir . '/restore.journal.json')) {
        failWith('pending restore journal; run restore-instance.php --recover-only first');
    }
    foreach ([$diagDir, dirname($finalPath)] as $dir) {
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            failWith('cannot create diagnostics directory');
        }
    }
    $lockHandle = @fopen($backupsDir . '/maintenance.lock', 'c');
    if ($lockHandle === false) {
        if (!is_dir($backupsDir)) {
            @mkdir($backupsDir, 0770, true);
            $lockHandle = @fopen($backupsDir . '/maintenance.lock', 'c');
        }
        if ($lockHandle === false) failWith('cannot open maintenance lock');
    }
    if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
        failWith('another backup/restore is already running');
    }
    // A killed diagnostics run leaves only redacted staging and a temp zip.
    foreach (glob($diagDir . '/.diag-*') ?: [] as $stale) {
        if (is_dir($stale)) removeTree($stale); else @unlink($stale);
    }
    foreach (glob(dirname($finalPath) . '/*.zip.tmp-*') ?: [] as $stale) {
        @unlink($stale);
    }
    if (file_exists($finalPath) && !$force) failWith('diagnostics bundle already exists (use --force): ' . $finalPath);

    if (!is_dir($stage) && !mkdir($stage, 0770, true) && !is_dir($stage)) {
        failWith('cannot create diagnostics staging directory');
    }
    if (!mkdir($stage . '/logs', 0770, true) && !is_dir($stage . '/logs')) {
        failWith('cannot create diagnostics logs staging directory');
    }

    $installation = readJsonFile($dataRoot . '/config/installation.json');
    $installationId = is_array($installation) ? (string)($installation['installationId'] ?? '') : '';
    $env = is_file($dataRoot . '/config/offline.env')
        ? (@parse_ini_file($dataRoot . '/config/offline.env', false, INI_SCANNER_NORMAL) ?: null)
        : null;
    $secretValues = sensitiveValues($env);

    if ($injectLeak) {
        // Test-only: prove that the final scan aborts a bundle containing a
        // forbidden path instead of shipping it.
        if (!is_dir($stage . '/config')) @mkdir($stage . '/config', 0770, true);
        file_put_contents($stage . '/config/offline.env', implode('=', ['DB_PASS', 'DIAG-LEAK-SENTINEL']) . "\n");
        $secretValues[] = 'DIAG-LEAK-SENTINEL';
    }

    $serverConfig = readJsonFile($dataRoot . '/config/server.json');
    $summary = [
        'schemaVersion' => 1,
        'generatedAt' => date('c'),
        'installRoot' => $installRoot,
        'dataRoot' => $dataRoot,
        'installation' => is_array($installation) ? [
            'installationId' => $installation['installationId'] ?? null,
            'shopCode' => $installation['shopCode'] ?? null,
            'productVersion' => $installation['productVersion'] ?? null,
            'lanIp' => $installation['lanIp'] ?? null,
            'lanUrl' => $installation['lanUrl'] ?? null,
            'httpPort' => $installation['httpPort'] ?? null,
        ] : null,
        'server' => is_array($serverConfig) ? [
            'url' => $serverConfig['url'] ?? null,
            'lanUrl' => $serverConfig['lanUrl'] ?? null,
        ] : null,
        'configPresence' => [
            'offlineEnv' => is_file($dataRoot . '/config/offline.env'),
            'serverJson' => is_file($dataRoot . '/config/server.json'),
            'installationJson' => is_file($dataRoot . '/config/installation.json'),
            'clockKey' => is_file($dataRoot . '/license/clock.key'),
            'clockState' => is_file($dataRoot . '/license/clock.state'),
            'backupKey' => is_file($backupsDir . '/backup.key'),
            'restoreJournal' => is_file($backupsDir . '/restore.journal.json'),
            'recoveryRecipient' => is_file($dataRoot . '/config/recovery-recipient.json'),
        ],
        'envKeys' => is_array($env) ? array_keys($env) : [],
        'database' => is_array($env) && isset($env['DB_DSN']) ? [
            'host' => parseDsn((string)$env['DB_DSN'])['host'],
            'port' => parseDsn((string)$env['DB_DSN'])['port'],
            'name' => parseDsn((string)$env['DB_DSN'])['dbname'],
        ] : null,
        'php' => [
            'version' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'osFamily' => PHP_OS_FAMILY,
            'uname' => php_uname('s') . ' ' . php_uname('r'),
            'extensions' => array_values(array_map('strval', get_loaded_extensions())),
            'memoryLimit' => ini_get('memory_limit'),
        ],
        'time' => ['now' => date('c'), 'timezone' => date_default_timezone_get()],
        'disk' => [
            'dataRootFreeBytes' => @disk_free_space($dataRoot) ?: null,
            'dataRootTotalBytes' => @disk_total_space($dataRoot) ?: null,
            'installRootFreeBytes' => @disk_free_space($installRoot) ?: null,
            'installRootTotalBytes' => @disk_total_space($installRoot) ?: null,
        ],
        'tcp' => [],
        'testMode' => $testMode,
    ];
    sort($summary['php']['extensions'], SORT_STRING);
    foreach ([8081, 8082, 9000, 3306, 9100] as $port) {
        $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 1.0);
        $summary['tcp'][(string)$port] = $fp !== false;
        if ($fp !== false) @fclose($fp);
    }
    $system = systemSummary();
    $lanConfiguredIp = '';
    $lanUrl = '';
    if (is_array($installation)) {
        $lanConfiguredIp = (string)($installation['lanIp'] ?? '');
        $lanUrl = (string)($installation['lanUrl'] ?? '');
    }
    if (is_array($serverConfig)) {
        if ($lanUrl === '') $lanUrl = (string)($serverConfig['lanUrl'] ?? '');
        if ($lanConfiguredIp === '' && $lanUrl !== '') {
            $lanHost = parse_url($lanUrl, PHP_URL_HOST);
            if (is_string($lanHost)) $lanConfiguredIp = $lanHost;
        }
    }
    $lanCurrentIp = (string)($system['lan']['currentIp'] ?? '');
    $lanHttpStatus = 0;
    if ($lanUrl !== '') {
        $ctx = stream_context_create(['http' => ['timeout' => 2, 'ignore_errors' => true]]);
        @file_get_contents(rtrim($lanUrl, '/') . '/', false, $ctx);
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', (string)$http_response_header[0], $m)) {
            $lanHttpStatus = (int)$m[1];
        }
    }
    $lanSummary = [
        'configuredIp' => $lanConfiguredIp !== '' ? $lanConfiguredIp : null,
        'currentIp' => $lanCurrentIp !== '' ? $lanCurrentIp : null,
        'ipChanged' => ($lanConfiguredIp !== '' && $lanCurrentIp !== '' && $lanConfiguredIp !== $lanCurrentIp),
        'lanUrl' => $lanUrl !== '' ? $lanUrl : null,
        'urls' => $lanUrl !== '' ? [
            'h5' => $lanUrl,
            'boss' => $lanUrl . 'boss/',
            'kds' => $lanUrl . 'kds/',
            'waiter' => $lanUrl . 'waiter/',
            'ping' => $lanUrl . 'index.php?r=tblgoods/ping',
        ] : null,
        'httpStatusH5' => $lanHttpStatus,
        'firewallRule' => $system['lan']['firewallRule'] ?? null,
        'firewallOk' => (bool)($system['lan']['firewallOk'] ?? false),
        'firewallProfiles' => $system['lan']['firewallProfiles'] ?? [],
        'listen8081' => $system['lan']['listen8081'] ?? [],
        'message' => ($lanConfiguredIp !== '' && $lanCurrentIp !== '' && $lanConfiguredIp !== $lanCurrentIp)
            ? "stored LAN IP {$lanConfiguredIp} is stale (current {$lanCurrentIp}); run update-lan-url.ps1 before reprinting table QR labels"
            : null,
    ];
    $summary['lan'] = $lanSummary;
    $servicesJson = ['available' => $system['available'] ?? false, 'services' => $system['services'] ?? []];
    if (isset($system['error'])) $servicesJson['error'] = $system['error'];
    $portsJson = ['available' => $system['available'] ?? false, 'ports' => $system['ports'] ?? []];
    if (isset($system['error'])) $portsJson['error'] = $system['error'];
    $systemJson = [
        'available' => $system['available'] ?? false,
        'os' => $system['os'] ?? (php_uname('s') . ' ' . php_uname('v')),
        'computer' => $system['computer'] ?? null,
        'phpOsFamily' => PHP_OS_FAMILY,
    ];
    if (isset($system['error'])) $systemJson['error'] = $system['error'];
    $health = ['available' => false];
    $healthRaw = @file_get_contents('http://127.0.0.1:8082/health', false, stream_context_create([
        'http' => ['timeout' => 2, 'ignore_errors' => true],
    ]));
    if (is_string($healthRaw)) {
        $health = ['available' => true, 'body' => substr($healthRaw, 0, 2048)];
    }
    $license = licenseSummary($installRoot, $dataRoot, $env, $installationId);
    $backups = backupInventory($backupsDir);

    writeJson($stage . '/summary.json', $summary);
    writeJson($stage . '/lan.json', $lanSummary);
    writeJson($stage . '/system.json', $systemJson);
    writeJson($stage . '/services.json', $servicesJson);
    writeJson($stage . '/ports.json', ['tcp' => $summary['tcp']] + $portsJson);
    writeJson($stage . '/health.json', $health);
    writeJson($stage . '/license.json', $license);
    writeJson($stage . '/backups.json', $backups);
    $logStats = $includeLogs
        ? collectLogs($installRoot, $dataRoot, $stage, $secretValues)
        : ['files' => 0, 'redactions' => 0, 'totalBytes' => 0, 'skipped' => 0];
    writeJson($stage . '/logs.json', $logStats);
    writeJson($stage . '/exclusions.json', [
        'schemaVersion' => 1,
        'neverInclude' => backupExclusions(),
        'includedOnPurpose' => [
            'summary.json (no config values or credentials)',
            'license.json (status/counts/clock anchors only)',
            'backups.json (container header metadata only)',
            'logs/** (redacted tails only)',
        ],
    ]);

    maybeTestKill('collect', $testKillAfter, $testMode);
    if ($testMode && $testFailAfter === 'collect') {
        failWith('injected diagnostics failure after collect');
    }

    $scan = scanBundle($stage, backupExclusions(), $secretValues);
    writeJson($stage . '/scan.json', [
        'filesScanned' => $scan['filesScanned'],
        'forbiddenNames' => $scan['forbiddenNames'],
        'hits' => $scan['hits'],
        'passed' => $scan['hits'] === [],
    ]);
    if ($scan['hits'] !== []) {
        failWith('diagnostics bundle contains forbidden content: ' . implode('; ', array_slice($scan['hits'], 0, 5)));
    }

    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($iterator as $item) {
        if (!$item->isFile() || $item->isLink()) continue;
        $relative = ltrim(str_replace('\\', '/', substr($item->getPathname(), strlen($stage))), '/');
        if ($relative === 'SHA256SUMS') continue;
        $files[] = [
            'path' => $relative,
            'size' => (int)$item->getSize(),
            'sha256' => (string)hash_file('sha256', $item->getPathname()),
        ];
    }
    usort($files, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']));
    $manifest = [
        'schemaVersion' => 1,
        'format' => 'lsf-offline-diagnostics-manifest',
        'createdAt' => date('c'),
        'installationId' => $installationId,
        'shopCode' => is_array($installation) ? (string)($installation['shopCode'] ?? '') : '',
        'files' => $files,
        'excluded' => backupExclusions(),
        'redactedLogs' => $logStats,
        'secretScanHits' => count($scan['hits']),
    ];
    writeJson($stage . '/manifest.json', $manifest);
    $all = [];
    foreach ($files as $file) $all[] = $file['sha256'] . '  ' . $file['path'];
    $manifestHash = hash_file('sha256', $stage . '/manifest.json');
    $all[] = $manifestHash . '  manifest.json';
    if (file_put_contents($stage . '/SHA256SUMS', implode("\n", $all) . "\n", LOCK_EX) === false) {
        failWith('cannot write diagnostics SHA256SUMS');
    }

    $entryCount = zipStage($stage, $zipTmp);
    maybeTestKill('zip', $testKillAfter, $testMode);
    if ($testMode && $testFailAfter === 'zip') {
        failWith('injected diagnostics failure after zip');
    }
    if (file_exists($finalPath) && !$force) failWith('diagnostics bundle already exists');
    if (file_exists($finalPath) && !@unlink($finalPath)) {
        failWith('cannot replace existing diagnostics bundle');
    }
    if (!@rename($zipTmp, $finalPath)) failWith('cannot publish diagnostics bundle');

    $result = [
        'ok' => true,
        'bundle' => $finalPath,
        'size' => (int)filesize($finalPath),
        'sha256' => (string)hash_file('sha256', $finalPath),
        'createdAt' => date('c'),
        'entries' => $entryCount,
        'files' => count($files),
        'redactedLogs' => $logStats,
        'secretScanHits' => 0,
        'licenseAvailable' => (bool)($license['available'] ?? false),
        'backupContainers' => (int)($backups['count'] ?? 0),
        'localOnlyContainers' => (int)($backups['localOnly'] ?? 0),
        'portableContainers' => (int)($backups['portable'] ?? 0),
    ];
} catch (Throwable $e) {
    $failure = str_replace(["\r", "\n"], ' ', $e->getMessage());
} finally {
    if (is_string($stage) && is_dir($stage)) removeTree($stage);
    if (is_string($zipTmp) && is_file($zipTmp)) @unlink($zipTmp);
    if (is_resource($lockHandle)) {
        @flock($lockHandle, LOCK_UN);
        @fclose($lockHandle);
    }
}

if ($failure !== null) {
    fwrite(STDERR, 'DIAG_FAIL ' . $failure . PHP_EOL);
    exit(2);
}
if ($jsonOutput) {
    echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
} else {
    echo 'DIAG_OK ' . json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
}
exit(0);
