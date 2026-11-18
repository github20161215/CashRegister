<?php

declare(strict_types=1);

use app\services\backup\BackupContainer;
use app\services\license\AtomicFile;
use app\services\license\ClockKey;
use app\services\license\LicenseClock;

/**
 * OFF-06 restore tool.
 *
 * Restores a .lsfbak container into a target database and ProgramData root.
 * - auto detects same-machine (installation id + >=2 fingerprint components)
 *   vs new-machine;
 * - same-machine: restores business data, keeps the current license/device/
 *   revocation tables, restores config when the target DB matches the backup,
 *   and advances the clock to max(before, restored, system);
 * - new-machine: restores business data only, then quarantines licenses/
 *   entitlements/devices/clock/trials/rentals and clears all old login
 *   credentials;
 * - writes a restore journal + rollback DB dump/config/uploads before the
 *   destructive phase; failure or crash recovery restores the pre-restore state.
 *
 * Usage:
 *   php restore-instance.php --install-root=C:\Lishoufu --data-root=C:\ProgramData\Lishoufu
 *     --container=FILE [--recovery-passphrase-file=FILE]
 *     [--mode=auto|same|new] [--target-db=DB] [--json]
 *   php restore-instance.php --data-root=... --recover-only [--json]
 *
 * Exit codes: 0 success, 2 failure.
 */

$opts = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z0-9-]+)=(.*)$/', $arg, $m)) $opts[$m[1]] = $m[2];
    elseif (preg_match('/^--([a-z0-9-]+)$/', $arg, $m)) $opts[$m[1]] = true;
}

$installRoot = rtrim((string)($opts['install-root'] ?? 'C:\\Lishoufu'), "\\/");
$dataRoot = rtrim((string)($opts['data-root'] ?? 'C:\\ProgramData\\Lishoufu'), "\\/");
$jsonOutput = isset($opts['json']);
$recoverOnly = isset($opts['recover-only']);
$maintenanceToken = (string)($opts['maintenance-token'] ?? '');
$mode = (string)($opts['mode'] ?? 'auto');
$testMode = getenv('LSF_RESTORE_TEST') === '1' && isset($opts['test-mode']);
$testFailAfter = (string)($opts['test-fail-after'] ?? '');
$testKillAfter = (string)($opts['test-kill-after'] ?? '');
define('LSF_RESTORE_TEST_MODE', $testMode);

$serviceRoots = [
    __DIR__ . '/../staging/server/backend/services',
    __DIR__ . '/../backend/services',
    __DIR__ . '/../../backend-interface-yii2.0.55/services',
];
$serviceRoot = null;
foreach ($serviceRoots as $candidate) {
    if (is_file($candidate . '/backup/BackupContainer.php') && is_file($candidate . '/license/LicenseClock.php')) {
        $serviceRoot = $candidate;
        break;
    }
}
if ($serviceRoot === null) {
    fwrite(STDERR, "RESTORE_FAIL backup/license services not found\n");
    exit(2);
}
foreach (['license/LicenseFailure.php', 'license/LicenseCanonicalizer.php', 'license/Dpapi.php', 'license/AtomicFile.php',
             'license/LicenseVerifier.php', 'license/ClockKey.php', 'license/LicenseScope.php',
             'license/LicenseAuditService.php', 'license/LicenseClock.php',
             'crypto/Aes256Gcm.php', 'backup/BackupContainer.php'] as $file) {
    if (!is_file($serviceRoot . '/' . $file)) {
        fwrite(STDERR, 'RESTORE_FAIL missing service: ' . $file . "\n");
        exit(2);
    }
    require_once $serviceRoot . '/' . $file;
}

function failWith(string $message): void
{
    throw new RuntimeException($message);
}

function maybeTestKill(string $stage, string $option, bool $testMode): void
{
    if ($testMode && $option !== '' && $option === $stage) {
        fwrite(STDERR, 'RESTORE_TEST_KILL ' . $stage . PHP_EOL);
        exit(137);
    }
}

function writeResult(array $result, bool $jsonOutput): void
{
    if ($jsonOutput) {
        echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    } else {
        echo 'RESTORE_OK ' . json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
    }
}

function readPassphrase(array $opts): string
{
    if (isset($opts['recovery-passphrase-file'])) {
        $raw = @file_get_contents((string)$opts['recovery-passphrase-file']);
        if (!is_string($raw)) failWith('cannot read recovery passphrase file');
        return trim((string)(preg_split('/\R/', $raw)[0] ?? ''));
    }
    return trim((string)($opts['recovery-passphrase'] ?? ''));
}

/** @return array{key:string,keyId:string}|null */
function loadBackupKeyReadOnly(string $path): ?array
{
    if (!is_file($path)) return null;
    $raw = @file_get_contents($path);
    $doc = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($doc) || (int)($doc['version'] ?? 0) !== 1
        || ($doc['cipher'] ?? '') !== 'dpapi-localmachine'
        || !is_string($doc['keyId'] ?? null)
        || !is_string($doc['protected'] ?? null)) {
        failWith('backup.key is invalid');
    }
    $protected = base64_decode((string)$doc['protected'], true);
    if ($protected === false || $protected === '') failWith('backup.key payload is invalid');
    $key = \app\services\license\Dpapi::unprotect($protected);
    if (strlen($key) !== BackupContainer::KEY_BYTES) failWith('backup.key length is invalid');
    return ['key' => $key, 'keyId' => (string)$doc['keyId']];
}

/** @return array{host:string,port:int,dbname:string} */
function parseDsn(string $dsn): array
{
    $parts = [];
    foreach (explode(';', $dsn) as $part) {
        $kv = explode('=', $part, 2);
        if (count($kv) === 2) $parts[strtolower(trim($kv[0]))] = trim($kv[1]);
    }
    $dbname = (string)($parts['dbname'] ?? '');
    if ($dbname === '' || preg_match('/^[A-Za-z0-9_]+$/D', $dbname) !== 1) failWith('DB_DSN has an invalid dbname');
    return ['host' => (string)($parts['host'] ?? '127.0.0.1'), 'port' => (int)($parts['port'] ?? 3306), 'dbname' => $dbname];
}

/** @return array{code:int,stdout:string,stderr:string} */
function runProcess(array $command, ?string $stdinFile = null, ?string $stdoutFile = null): array
{
    $descriptors = [
        0 => $stdinFile !== null ? ['file', $stdinFile, 'r'] : ['pipe', 'r'],
        1 => $stdoutFile !== null ? ['file', $stdoutFile, 'w'] : ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open($command, $descriptors, $pipes);
    if (!is_resource($proc)) failWith('cannot start process: ' . $command[0]);
    if ($stdinFile === null && isset($pipes[0]) && is_resource($pipes[0])) fclose($pipes[0]);
    $stdout = ($stdoutFile === null && isset($pipes[1]) && is_resource($pipes[1]))
        ? (string)stream_get_contents($pipes[1]) : '';
    if ($stdoutFile === null && isset($pipes[1]) && is_resource($pipes[1])) fclose($pipes[1]);
    $stderr = isset($pipes[2]) && is_resource($pipes[2]) ? (string)stream_get_contents($pipes[2]) : '';
    if (isset($pipes[2]) && is_resource($pipes[2])) fclose($pipes[2]);
    $code = proc_close($proc);
    return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
}

/** @return array<string,string> */
function restoreServiceSnapshot(): array
{
    $names = ['LishoufuWeb', 'LishoufuPHP', 'LishoufuPrintWorker', 'LishoufuSvc'];
    if (defined('LSF_RESTORE_TEST_MODE') && LSF_RESTORE_TEST_MODE
        && getenv('LSF_RESTORE_TEST_SERVICE_STATE') !== false) {
        $override = trim((string)getenv('LSF_RESTORE_TEST_SERVICE_STATE'));
        $map = [];
        foreach ($names as $name) {
            $map[$name] = match (strtolower($override)) {
                'running' => 'Running',
                'stopped' => 'Stopped',
                'missing' => 'Missing',
                default => 'Missing',
            };
        }
        if (in_array(strtolower($override), ['running', 'stopped', 'missing'], true)) {
            return $map;
        }
        $decoded = json_decode($override, true);
        if (is_array($decoded)) {
            foreach ($names as $name) {
                if (isset($decoded[$name]) && is_string($decoded[$name])) $map[$name] = $decoded[$name];
            }
            return $map;
        }
        failWith('invalid LSF_RESTORE_TEST_SERVICE_STATE');
    }
    if (PHP_OS_FAMILY !== 'Windows') {
        return array_fill_keys($names, 'Missing');
    }
    $script = <<<'PS'
[Console]::OutputEncoding=[Text.Encoding]::UTF8
$items = @('LishoufuWeb','LishoufuPHP','LishoufuPrintWorker','LishoufuSvc') | ForEach-Object {
  $s = Get-Service -Name $_ -ErrorAction SilentlyContinue
  if ($s) { [pscustomobject]@{ name=$_; status=[string]$s.Status } }
  else { [pscustomobject]@{ name=$_; status='Missing' } }
}
ConvertTo-Json -InputObject @($items) -Compress
PS;
    $r = runProcess([
        'powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-Command', $script,
    ]);
    if ($r['code'] !== 0) {
        failWith('cannot inspect Lishoufu services: ' . trim($r['stderr']));
    }
    $decoded = json_decode(trim((string)$r['stdout']), true);
    if (!is_array($decoded)) failWith('Lishoufu service inspection returned invalid JSON');
    $map = [];
    foreach ($decoded as $row) {
        if (is_array($row) && is_string($row['name'] ?? null) && is_string($row['status'] ?? null)) {
            $map[(string)$row['name']] = (string)$row['status'];
        }
    }
    foreach ($names as $name) {
        if (!isset($map[$name])) failWith('Lishoufu service inspection is incomplete: ' . $name);
    }
    return $map;
}

/**
 * The restore core is not allowed to touch data while Nginx/PHP-CGI/PrintWorker/
 * config-service are online. The wrapper stops them, records the states and
 * passes a one-time token in backups/maintenance.flag.
 *
 * @param array<string,string> $opts
 */
function assertRestoreServiceGate(array $opts, string $dataRoot): void
{
    $states = restoreServiceSnapshot();
    $bad = [];
    $installed = false;
    foreach ($states as $name => $state) {
        if (!in_array($state, ['Stopped', 'Missing'], true)) {
            $bad[] = $name . '=' . $state;
        }
        if ($state !== 'Missing') $installed = true;
    }
    if ($bad !== []) {
        // StartPending/StopPending/Paused/Unknown are not safe restore states;
        // only exact Stopped or Missing may cross the gate.
        failWith('services are not fully stopped; only Stopped/Missing are allowed: ' . implode(', ', $bad));
    }
    if (!$installed) {
        // Lab/clean-VM checks without installed services keep working.
        return;
    }
    $token = trim((string)($opts['maintenance-token'] ?? ''));
    if ($token === '') {
        failWith('maintenance token is required when Lishoufu services are installed; run restore-with-services.ps1');
    }
    $flagPath = $dataRoot . '/backups/maintenance.flag';
    $raw = @file_get_contents($flagPath);
    $flag = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($flag)
        || (int)($flag['version'] ?? 0) !== 1
        || !is_string($flag['token'] ?? null)
        || !hash_equals((string)$flag['token'], $token)
        || ($flag['servicesStopped'] ?? false) !== true) {
        failWith('maintenance.flag is missing or invalid; run restore-with-services.ps1');
    }
    foreach ((array)($flag['servicesAfterStop'] ?? []) as $name => $state) {
        if (!in_array($state, ['Stopped', 'Missing'], true)) {
            failWith('maintenance.flag shows a service that is not exactly Stopped/Missing: ' . $name . '=' . $state);
        }
    }
}

function mysqlCnf(string $host, int $port, string $user, string $pass): string
{
    $file = tempnam(sys_get_temp_dir(), 'lsf-restore-');
    if ($file === false) failWith('cannot create temporary MySQL client config');
    $text = "[client]\nuser={$user}\npassword={$pass}\nhost={$host}\nport={$port}\n";
    if (file_put_contents($file, $text, LOCK_EX) === false) failWith('cannot write temporary MySQL client config');
    @chmod($file, 0600);
    return $file;
}

function validDbName(string $name): bool
{
    return $name !== '' && preg_match('/^[A-Za-z0-9_]+$/D', $name) === 1;
}

function dumpDatabase(string $mysqldump, string $cnf, string $db, string $outPath, array $tables = []): void
{
    if (!validDbName($db)) failWith('invalid target database name');
    $command = [$mysqldump, '--defaults-extra-file=' . $cnf, '--single-transaction', '--routines', '--triggers',
        '--events', '--default-character-set=utf8mb4', '--set-gtid-purged=OFF', '--no-tablespaces', $db];
    foreach ($tables as $table) $command[] = $table;
    $r = runProcess($command, null, $outPath);
    if ($r['code'] !== 0) failWith('mysqldump failed: ' . trim($r['stderr']));
    if (!is_file($outPath) || filesize($outPath) === 0) failWith('mysqldump produced an empty file');
}

function importSqlFile(string $mysql, string $cnf, string $db, string $sqlPath): void
{
    if (!validDbName($db)) failWith('invalid target database name');
    if (!is_file($sqlPath)) failWith('restore SQL file is missing: ' . $sqlPath);
    $r = runProcess([$mysql, '--defaults-extra-file=' . $cnf, '--default-character-set=utf8mb4', $db], $sqlPath);
    if ($r['code'] !== 0) failWith('mysql import failed: ' . trim($r['stderr']));
}

function dropAllTables(PDO $pdo, string $db): void
{
    $stmt = $pdo->prepare("SELECT TABLE_NAME AS table_name, TABLE_TYPE AS table_type
        FROM information_schema.tables WHERE table_schema=:db");
    $stmt->execute([':db' => $db]);
    $views = [];
    $tables = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (strcasecmp((string)$row['table_type'], 'VIEW') === 0) $views[] = (string)$row['table_name'];
        else $tables[] = (string)$row['table_name'];
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach ($views as $view) $pdo->exec('DROP VIEW IF EXISTS `' . str_replace('`', '``', $view) . '`');
    foreach ($tables as $table) $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', $table) . '`');
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
}

function tableCount(PDO $pdo, string $table): int
{
    try {
        return (int)$pdo->query('SELECT COUNT(*) FROM `' . str_replace('`', '``', $table) . '`')->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

function copyFile(string $src, string $dst): void
{
    if (!is_file($src)) failWith('restore file missing: ' . $src);
    $parent = dirname($dst);
    if (!is_dir($parent) && !mkdir($parent, 0770, true) && !is_dir($parent)) failWith('cannot create restore directory');
    if (!copy($src, $dst)) failWith('cannot copy restore file: ' . $src);
}

function copyTree(string $src, string $dst): void
{
    if (!is_dir($src)) failWith('restore uploads missing');
    if (!is_dir($dst) && !mkdir($dst, 0770, true) && !is_dir($dst)) failWith('cannot create restore uploads directory');
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        if ($item->isLink()) failWith('restore uploads contains a symlink');
        $relative = ltrim(str_replace('\\', '/', substr($item->getPathname(), strlen($src))), '/');
        $target = $dst . '/' . $relative;
        if ($item->isDir()) {
            if (!is_dir($target) && !mkdir($target, 0770, true) && !is_dir($target)) failWith('cannot create uploads directory');
        } else {
            if (!copy($item->getPathname(), $target)) failWith('cannot restore upload: ' . $relative);
        }
    }
}

function removeTree(string $path): void
{
    if (!is_dir($path)) return;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        if ($item->isDir() && !$item->isLink()) @rmdir($item->getPathname());
        else @unlink($item->getPathname());
    }
    @rmdir($path);
}

function safeRelativePath(string $path): bool
{
    $path = str_replace('\\', '/', $path);
    if ($path === '' || $path[0] === '/' || str_contains($path, "\0")) return false;
    if (preg_match('/^[A-Za-z]:/', $path) === 1) return false;
    foreach (explode('/', rtrim($path, '/')) as $part) {
        if ($part === '' || $part === '.' || $part === '..') return false;
    }
    return true;
}

function validateTarEntries(string $tarPath): void
{
    $list = runProcess(['tar.exe', '-tf', $tarPath]);
    if ($list['code'] !== 0) failWith('cannot list backup tar: ' . trim($list['stderr']));
    foreach (explode("\n", trim($list['stdout'])) as $entry) {
        $entry = rtrim($entry, "\r");
        if ($entry === '') continue;
        $normalized = preg_replace('#^\./#', '', $entry);
        if ($normalized === '.' || $normalized === '') continue;
        if (!is_string($normalized) || !safeRelativePath($normalized)) failWith('backup tar has an unsafe entry');
    }
    $verbose = runProcess(['tar.exe', '-tvf', $tarPath]);
    if ($verbose['code'] !== 0) failWith('cannot inspect backup tar: ' . trim($verbose['stderr']));
    foreach (explode("\n", trim($verbose['stdout'])) as $line) {
        $line = rtrim($line, "\r");
        if (trim($line) === '') continue;
        $type = $line[0] ?? '';
        if ($type !== '-' && $type !== 'd') failWith('backup tar contains a non-file entry');
    }
}

/** @return list<string> */
function exclusions(): array
{
    $defaults = ['config/mysql-root.txt', 'config/admin-initial-password.txt', 'license/clock.key', 'backups/backup.key'];
    $path = __DIR__ . '/../backup/exclusions.json';
    if (!is_file($path)) return $defaults;
    $decoded = json_decode((string)file_get_contents($path), true);
    if (!is_array($decoded) || !is_array($decoded['neverInclude'] ?? null)) return $defaults;
    $out = [];
    foreach ($decoded['neverInclude'] as $item) if (is_string($item) && $item !== '') $out[] = str_replace('\\', '/', $item);
    return $out === [] ? $defaults : array_values(array_unique($out));
}

function verifyExtracted(string $dir): array
{
    $manifestPath = $dir . '/manifest.json';
    $sumsPath = $dir . '/SHA256SUMS';
    if (!is_file($manifestPath) || !is_file($sumsPath)) failWith('backup manifest or SHA256SUMS is missing');
    $manifest = json_decode((string)file_get_contents($manifestPath), true);
    if (!is_array($manifest) || (int)($manifest['schemaVersion'] ?? 0) !== 1
        || !is_array($manifest['files'] ?? null)) failWith('backup manifest is invalid');
    $seen = [];
    foreach (explode("\n", trim((string)file_get_contents($sumsPath))) as $line) {
        if ($line === '') continue;
        if (preg_match('/^([a-f0-9]{64})  (.+)$/D', $line, $m) !== 1) failWith('SHA256SUMS line is invalid');
        if (!safeRelativePath($m[2])) failWith('SHA256SUMS has an unsafe path');
        $full = $dir . '/' . $m[2];
        if (!is_file($full) || !hash_equals($m[1], (string)hash_file('sha256', $full))) {
            failWith('backup SHA-256 mismatch: ' . $m[2]);
        }
        $seen[$m[2]] = true;
    }
    foreach ($manifest['files'] as $file) {
        if (!is_array($file) || !is_string($file['path'] ?? null) || !isset($seen[$file['path']])) {
            failWith('backup manifest file is not covered by SHA256SUMS');
        }
    }
    foreach (exclusions() as $forbidden) {
        if (is_file($dir . '/' . $forbidden)) failWith('backup contains forbidden path: ' . $forbidden);
    }
    $walk = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($walk as $item) {
        if ($item->isLink()) failWith('backup contains a symlink');
        if (!$item->isFile()) continue;
        $relative = ltrim(str_replace('\\', '/', substr($item->getPathname(), strlen($dir))), '/');
        if ($relative === 'SHA256SUMS') continue;
        if (!isset($seen[$relative])) failWith('backup contains an unlisted file: ' . $relative);
    }
    return $manifest;
}

function selectDek(
    array $header,
    string $passphrase,
    ?array $localKey,
    string $vendorSecretKey,
    array $vendorPublicKeys
): array {
    if ($vendorSecretKey !== '') {
        foreach ($header['recipients'] as $recipient) {
            if (is_array($recipient) && ($recipient['type'] ?? '') === 'vendor-x25519') {
                return ['dek' => BackupContainer::unwrapVendor($recipient, $vendorSecretKey, $vendorPublicKeys),
                    'type' => 'vendor-x25519', 'keyId' => (string)($recipient['keyId'] ?? '')];
            }
        }
        failWith('backup has no vendor recovery recipient');
    }
    if ($passphrase !== '') {
        foreach ($header['recipients'] as $recipient) {
            if (is_array($recipient) && ($recipient['type'] ?? '') === 'argon2id') {
                return ['dek' => BackupContainer::unwrapPassphrase($recipient, $passphrase), 'type' => 'argon2id',
                    'keyId' => (string)($recipient['keyId'] ?? '')];
            }
        }
        failWith('backup has no passphrase recipient');
    }
    if ($localKey === null) failWith('backup.key is missing; provide --recovery-passphrase-file');
    foreach ($header['recipients'] as $recipient) {
        if (is_array($recipient) && ($recipient['type'] ?? '') === 'local-dpapi') {
            return ['dek' => BackupContainer::unwrapLocal($recipient, $localKey['key']), 'type' => 'local-dpapi',
                'keyId' => (string)($recipient['keyId'] ?? '')];
        }
    }
    failWith('backup has no local recipient');
}

function extractContainer(
    string $container,
    string $stage,
    string $tarPath,
    string $passphrase,
    ?array $localKey,
    string $vendorSecretKey,
    array $vendorPublicKeys,
    string $testKillAfter,
    bool $testMode
): array {
    $opened = BackupContainer::open($container);
    $selected = selectDek($opened['header'], $passphrase, $localKey, $vendorSecretKey, $vendorPublicKeys);
    $decrypted = BackupContainer::decryptToFile($container, $selected['dek'], $tarPath);
    maybeTestKill('decrypt', $testKillAfter, $testMode);
    validateTarEntries($tarPath);
    if (!is_dir($stage) && !mkdir($stage, 0770, true) && !is_dir($stage)) failWith('cannot create restore staging directory');
    $r = runProcess(['tar.exe', '-xf', $tarPath, '-C', $stage]);
    if ($r['code'] !== 0) failWith('cannot extract backup tar: ' . trim($r['stderr']));
    maybeTestKill('unpack', $testKillAfter, $testMode);
    $manifest = verifyExtracted($stage);
    return ['manifest' => $manifest, 'header' => $opened['header'], 'recipient' => $selected,
        'payload' => $decrypted];
}

function assertBackupSchema(array $manifest, string $installRoot): void
{
    $path = $installRoot . '/server/migrations/migrations.json';
    $expected = is_file($path) ? json_decode((string)file_get_contents($path), true) : null;
    if (!is_array($expected) || !is_array($expected['schema'] ?? null) || !is_array($expected['migrations'] ?? null)) {
        failWith('installed migrations manifest is missing/invalid');
    }
    $expectedMap = [];
    foreach (array_merge([$expected['schema']], $expected['migrations']) as $entry) {
        if (!is_array($entry) || !is_string($entry['path'] ?? null) || !is_string($entry['sha256'] ?? null)) {
            failWith('installed migrations manifest entry is invalid');
        }
        $expectedMap[$entry['path']] = strtolower($entry['sha256']);
    }
    $rows = $manifest['schemaMigrations'] ?? null;
    if (!is_array($rows) || $rows === []) failWith('backup has no schema_migrations metadata');
    $backupMap = [];
    foreach ($rows as $row) {
        if (!is_array($row) || !is_string($row['filename'] ?? null) || !is_string($row['sha256'] ?? null)) {
            failWith('backup schema_migrations entry is invalid');
        }
        $backupMap[$row['filename']] = strtolower($row['sha256']);
    }
    if (count($backupMap) !== count($expectedMap)) {
        failWith('backup schema is incompatible with this package (migration count mismatch)');
    }
    foreach ($expectedMap as $filename => $sha) {
        if (!isset($backupMap[$filename]) || !hash_equals($sha, $backupMap[$filename])) {
            failWith('backup schema is older or incompatible with this package: ' . $filename);
        }
    }
    foreach ($backupMap as $filename => $sha) {
        if (!isset($expectedMap[$filename])) {
            failWith('backup schema is newer or incompatible with this package: ' . $filename);
        }
    }
}

function fingerprintMatches(array $backupInstall, array $currentInstall): int
{
    $a = $backupInstall['hardwareFingerprint']['components'] ?? [];
    $b = $currentInstall['hardwareFingerprint']['components'] ?? [];
    $match = 0;
    foreach (['machineGuid', 'systemVolume', 'baseboardUuid'] as $key) {
        if (isset($a[$key], $b[$key]) && is_string($a[$key]) && is_string($b[$key])
            && $a[$key] !== '' && hash_equals($a[$key], $b[$key])) {
            $match++;
        }
    }
    return $match;
}

/** @return array<string,mixed>|null */
function clockRow(PDO $pdo, string $installationId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM tbl_license_clock WHERE installation_id=:id LIMIT 1');
    $stmt->execute([':id' => $installationId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function stateAnchor(string $path): ?DateTimeImmutable
{
    if (!is_file($path)) return null;
    $doc = json_decode((string)@file_get_contents($path), true);
    if (!is_array($doc)) return null;
    $value = (string)($doc['lastTrustedUtc'] ?? $doc['maxSeenUtc'] ?? '');
    if ($value === '') return null;
    try { return new DateTimeImmutable($value, new DateTimeZone('UTC')); } catch (Throwable $e) { return null; }
}

function rowAnchor(?array $row, string $field): ?DateTimeImmutable
{
    if ($row === null) return null;
    $value = trim((string)($row[$field] ?? ''));
    if ($value === '') return null;
    try { return new DateTimeImmutable($value, new DateTimeZone('UTC')); } catch (Throwable $e) { return null; }
}

function maxAnchor(array $anchors): DateTimeImmutable
{
    $max = new DateTimeImmutable('2020-01-01T00:00:00Z', new DateTimeZone('UTC'));
    foreach ($anchors as $anchor) {
        if ($anchor instanceof DateTimeImmutable && $anchor > $max) $max = $anchor;
    }
    return $max;
}

function restoreServerJsonAcl(string $path): bool
{
    if (defined('LSF_RESTORE_TEST_MODE') && LSF_RESTORE_TEST_MODE) return true;
    $system = '*S-1-5-18';
    $admins = '*S-1-5-32-544';
    $users = '*S-1-5-32-545';
    exec('icacls.exe ' . escapeshellarg($path) . ' /inheritance:r /grant:r '
        . escapeshellarg($system . ':F') . ' ' . escapeshellarg($admins . ':F') . ' '
        . escapeshellarg($users . ':R') . ' /C', $out, $code);
    return $code === 0;
}

function writeRestoreFile(string $target, string $source, bool $serverJson = false): void
{
    $content = @file_get_contents($source);
    if (!is_string($content)) failWith('cannot read restore source: ' . $source);
    if (!AtomicFile::replace($target, $content)) failWith('cannot write restore target: ' . $target);
    if ($serverJson && !restoreServerJsonAcl($target)) failWith('cannot restore server.json ACL');
}

function writeJournal(string $path, array $journal): bool
{
    $json = json_encode($journal, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    return is_string($json) && AtomicFile::replace($path, $json . "\n");
}

function cleanupJournalTemps(array $journal): void
{
    foreach (['stage', 'tarPath'] as $key) {
        $path = $journal[$key] ?? null;
        if (!is_string($path) || $path === '') continue;
        if ($key === 'stage' && is_dir($path)) removeTree($path);
        elseif ($key === 'tarPath' && is_file($path)) @unlink($path);
    }
}

function readJournal(string $path): array
{
    $raw = @file_get_contents($path);
    $journal = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($journal) || (int)($journal['version'] ?? 0) !== 1
        || !in_array((string)($journal['status'] ?? ''), ['prepared', 'committed'], true)
        || !is_string($journal['rollbackDir'] ?? null)
        || !is_string($journal['targetDb'] ?? null)
        || !is_string($journal['mode'] ?? null)) {
        failWith('restore journal is invalid');
    }
    return $journal;
}

function restoreRollback(string $rollbackDir, string $dataRoot, PDO $pdo, string $db, string $mysql, string $cnf): void
{
    $rollbackSql = $rollbackDir . '/db.sql';
    if (!is_file($rollbackSql)) failWith('restore rollback database dump is missing');
    dropAllTables($pdo, $db);
    importSqlFile($mysql, $cnf, $db, $rollbackSql);
    foreach (['offline.env', 'server.json', 'installation.json'] as $name) {
        $source = $rollbackDir . '/config/' . $name;
        if (is_file($source)) {
            writeRestoreFile($dataRoot . '/config/' . $name, $source, $name === 'server.json');
        }
    }
    $clockSource = $rollbackDir . '/config/clock.state';
    if (is_file($clockSource)) {
        writeRestoreFile($dataRoot . '/license/clock.state', $clockSource);
    }
    $rollbackUploads = $rollbackDir . '/uploads';
    $uploads = $dataRoot . '/data/uploads';
    if (is_dir($rollbackUploads)) {
        removeTree($uploads);
        if (!@rename($rollbackUploads, $uploads)) failWith('cannot restore uploads directory');
    }
}

/**
 * Revoke every login/session/order credential after a restore. This applies to
 * both same-machine and new-machine restores so an older backup cannot
 * resurrect cashier/KDS/H5/orderKey credentials. Users re-login, devices
 * re-bind, and table QR labels are reprinted.
 */
function revokeRestoreCredentials(PDO $pdo): array
{
    $tables = ['tbl_device_binds', 'tbl_cashiers', 'tbl_kds_devices', 'tbl_h5_sessions',
        'tbl_h5_open_attempts', 'tbl_order_keys', 'tbl_table_qr_tokens',
        'tbl_print_agent_heartbeat', 'tbl_print_worker_heartbeat'];
    $before = [];
    foreach ($tables as $table) $before[$table] = tableCount($pdo, $table);
    $beforeCashierTokens = (int)$pdo->query("SELECT COUNT(*) FROM tbl_cashiers WHERE token<>''")->fetchColumn();
    $beforeKdsTokens = (int)$pdo->query("SELECT COUNT(*) FROM tbl_kds_devices WHERE login_token<>''")->fetchColumn();
    $pdo->beginTransaction();
    try {
        $statements = [
            "UPDATE tbl_cashiers SET token='', token_expires_at=NULL",
            "UPDATE tbl_kds_devices SET login_token='', logged_phone=''",
            'DELETE FROM tbl_device_binds',
            'DELETE FROM tbl_h5_sessions',
            'DELETE FROM tbl_h5_open_attempts',
            'DELETE FROM tbl_order_keys',
            'DELETE FROM tbl_table_qr_tokens',
            'DELETE FROM tbl_print_agent_heartbeat',
            'DELETE FROM tbl_print_worker_heartbeat',
        ];
        foreach ($statements as $sql) $pdo->exec($sql);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $after = [];
    foreach ($tables as $table) $after[$table] = tableCount($pdo, $table);
    return [
        'before' => $before,
        'after' => $after,
        'cashierTokensCleared' => $beforeCashierTokens,
        'kdsTokensCleared' => $beforeKdsTokens,
        'deviceBindsCleared' => ($before['tbl_device_binds'] ?? 0) - ($after['tbl_device_binds'] ?? 0),
        'h5SessionsCleared' => ($before['tbl_h5_sessions'] ?? 0) - ($after['tbl_h5_sessions'] ?? 0),
        'orderKeysCleared' => ($before['tbl_order_keys'] ?? 0) - ($after['tbl_order_keys'] ?? 0),
        'qrTokensCleared' => ($before['tbl_table_qr_tokens'] ?? 0) - ($after['tbl_table_qr_tokens'] ?? 0),
        'printHeartbeatsCleared' => ($before['tbl_print_agent_heartbeat'] ?? 0) + ($before['tbl_print_worker_heartbeat'] ?? 0),
    ];
}

function isolateNewMachine(PDO $pdo): array
{
    $before = [];
    $tables = ['tbl_licenses', 'tbl_license_entitlements', 'tbl_registered_devices',
        'tbl_license_device_assignments', 'tbl_license_clock'];
    foreach ($tables as $table) $before[$table] = tableCount($pdo, $table);
    $pdo->beginTransaction();
    try {
        $statements = [
            "UPDATE tbl_license_device_assignments SET status='released', released_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP()",
            "UPDATE tbl_registered_devices SET status='revoked', updated_at=UTC_TIMESTAMP()",
            "UPDATE tbl_license_entitlements SET status='inactive', updated_at=UTC_TIMESTAMP()",
            "UPDATE tbl_licenses SET status='inactive', updated_at=UTC_TIMESTAMP()",
            'DELETE FROM tbl_license_clock',
            'DELETE FROM tbl_license_clock_syncs',
            'DELETE FROM tbl_license_clock_sync_state',
            'DELETE FROM tbl_license_rentals',
            'DELETE FROM tbl_license_rental_state',
            'DELETE FROM tbl_license_revocations',
            'DELETE FROM tbl_license_revocation_state',
            'DELETE FROM tbl_license_trial_observations',
        ];
        foreach ($statements as $sql) $pdo->exec($sql);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $after = [];
    foreach ($tables as $table) $after[$table] = tableCount($pdo, $table);
    $credentials = revokeRestoreCredentials($pdo);
    return [
        'licenseBefore' => $before,
        'licenseAfter' => $after,
        'licensesInactive' => $after['tbl_licenses'] ?? 0,
        'credentials' => $credentials,
        'deviceBindsCleared' => $credentials['deviceBindsCleared'],
        'h5SessionsCleared' => $credentials['h5SessionsCleared'],
        'orderKeysCleared' => $credentials['orderKeysCleared'],
        'qrTokensCleared' => $credentials['qrTokensCleared'],
    ];
}

$backupsDir = $dataRoot . '/backups';
$journalPath = $backupsDir . '/restore.journal.json';
$stage = null;
$tarPath = null;
$rollbackDir = null;
$journalWritten = false;
$journal = null;
$failureMessage = null;
$pdo = null;
$cnf = null;
$lockHandle = null;

try {
    assertRestoreServiceGate($opts, $dataRoot);
    if (!is_dir($backupsDir) && !mkdir($backupsDir, 0770, true) && !is_dir($backupsDir)) {
        failWith('cannot create backups directory');
    }
    $lockHandle = @fopen($backupsDir . '/maintenance.lock', 'c');
    if ($lockHandle === false) failWith('cannot open maintenance lock');
    if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
        failWith('another backup/restore is already running');
    }
    // With the lock held and no restore journal, every temp tree is stale.
    // Remove it before a --recover-only/no-op return so plaintext never
    // survives a killed restore/backup.
    if (!is_file($journalPath)) {
        foreach (['.restore-stage-*', '.restore-*.tar', '.restore-*',
                     '.stage-*', '.backup-*.tar', '.verify-*', '*.lsfbak.tmp-*'] as $pattern) {
            foreach (glob($backupsDir . '/' . $pattern) ?: [] as $stale) {
                if (is_dir($stale)) removeTree($stale); else @unlink($stale);
            }
        }
    }
    $envPath = $dataRoot . '/config/offline.env';
    $installationPath = $dataRoot . '/config/installation.json';
    if (!is_file($envPath)) failWith('offline.env is missing');
    $env = parse_ini_file($envPath, false, INI_SCANNER_NORMAL);
    if (!is_array($env)) failWith('cannot parse offline.env');
    $dsn = (string)($env['DB_DSN'] ?? '');
    if ($dsn === '') failWith('offline.env has no DB_DSN');
    $dbInfo = parseDsn($dsn);
    $requestedDb = (string)($opts['target-db'] ?? $dbInfo['dbname']);
    if (!validDbName($requestedDb)) failWith('invalid target database');
    $dbUser = (string)($opts['db-user'] ?? ($env['DB_USER'] ?? ''));
    $dbPass = (string)($opts['db-pass'] ?? ($env['DB_PASS'] ?? ''));
    $mysql = $installRoot . '/server/mysql/bin/mysql.exe';
    $mysqldump = $installRoot . '/server/mysql/bin/mysqldump.exe';
    if (!is_file($mysql) || !is_file($mysqldump)) failWith('staged mysql/mysqldump is missing');

    $recoveryJournal = is_file($journalPath) ? readJournal($journalPath) : null;
    if ($recoverOnly && $recoveryJournal === null) {
        writeResult(['ok' => true, 'recovered' => false, 'action' => '', 'journalPending' => false], $jsonOutput);
        return;
    }
    // Recovery must use the journal's target DB, not the current CLI default.
    $connectDb = $recoveryJournal !== null ? (string)$recoveryJournal['targetDb'] : $requestedDb;
    if (!validDbName($connectDb)) failWith('invalid recovery target database');
    $pdo = new PDO("mysql:host={$dbInfo['host']};port={$dbInfo['port']};dbname={$connectDb};charset=utf8mb4", $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $cnf = mysqlCnf($dbInfo['host'], $dbInfo['port'], $dbUser, $dbPass);

    $recovered = false;
    $recoveryAction = '';
    if ($recoveryJournal !== null) {
        $journal = $recoveryJournal;
        if ((string)$journal['status'] === 'committed') {
            @unlink($journalPath);
            if (is_dir((string)$journal['rollbackDir'])) removeTree((string)$journal['rollbackDir']);
            cleanupJournalTemps($journal);
            $recoveryAction = 'journal-cleaned';
        } else {
            restoreRollback((string)$journal['rollbackDir'], $dataRoot, $pdo, $connectDb, $mysql, $cnf);
            @unlink($journalPath);
            if (is_dir((string)$journal['rollbackDir'])) removeTree((string)$journal['rollbackDir']);
            cleanupJournalTemps($journal);
            $recoveryAction = 'rolled-back-before-restore';
        }
        $recovered = true;
        $journal = null;
    }
    if ($recoverOnly) {
        writeResult(['ok' => true, 'recovered' => $recovered, 'action' => $recoveryAction,
            'journalPending' => is_file($journalPath)], $jsonOutput);
        return;
    }
    if ($connectDb !== $requestedDb) {
        $pdo = new PDO("mysql:host={$dbInfo['host']};port={$dbInfo['port']};dbname={$requestedDb};charset=utf8mb4", $dbUser, $dbPass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }
    $targetDb = $requestedDb;

    $container = (string)($opts['container'] ?? '');
    if ($container === '' || !is_file($container)) failWith('backup container is missing');
    $passphrase = readPassphrase($opts);
    $vendorSecretKey = '';
    $vendorPublicKeys = [];
    if (isset($opts['vendor-recovery-private-key-file'])) {
        $rawVendorKey = @file_get_contents((string)$opts['vendor-recovery-private-key-file']);
        if (!is_string($rawVendorKey) || trim($rawVendorKey) === '') failWith('cannot read vendor recovery private key');
        $vendorSecretKey = trim($rawVendorKey);
        $vendorPublicKeysFile = (string)($opts['vendor-public-keys-file']
            ?? ($installRoot . '/server/license/public-keys.json'));
        if (!is_file($vendorPublicKeysFile)) failWith('vendor public keys file is missing');
        $vendorPublicKeys = json_decode((string)file_get_contents($vendorPublicKeysFile), true);
        if (!is_array($vendorPublicKeys) || $vendorPublicKeys === []) failWith('vendor public keys are invalid');
    }
    $localKey = null;
    if ($passphrase === '' && $vendorSecretKey === '') {
        $localKey = loadBackupKeyReadOnly($backupsDir . '/backup.key');
    }
    $runId = gmdate('Ymd\THis\Z') . '-' . bin2hex(random_bytes(4));
    $stage = $backupsDir . '/.restore-stage-' . $runId;
    $tarPath = $backupsDir . '/.restore-' . $runId . '.tar';
    $extracted = extractContainer(
        $container, $stage, $tarPath, $passphrase, $localKey,
        $vendorSecretKey, $vendorPublicKeys, $testKillAfter, $testMode
    );
    $manifest = $extracted['manifest'];
    $backupDb = (string)($manifest['database'] ?? '');
    if (!validDbName($backupDb)) failWith('backup manifest has an invalid database name');
    assertBackupSchema($manifest, $installRoot);
    $backupInstall = json_decode((string)@file_get_contents($stage . '/config/installation.json'), true);
    if (!is_array($backupInstall) || (string)($backupInstall['installationId'] ?? '') === '') {
        failWith('backup installation.json is invalid');
    }
    $currentInstall = json_decode((string)@file_get_contents($installationPath), true);
    if (!is_array($currentInstall) || (string)($currentInstall['installationId'] ?? '') === '') {
        failWith('current installation.json is invalid');
    }
    $matched = fingerprintMatches($backupInstall, $currentInstall);
    $sameById = hash_equals((string)($backupInstall['installationId'] ?? ''), (string)($currentInstall['installationId'] ?? ''));
    if ($mode === 'auto') $mode = ($sameById && $matched >= 2) ? 'same' : 'new';
    if (!in_array($mode, ['same', 'new'], true)) failWith('invalid restore mode');
    if ($mode === 'same' && (!$sameById || $matched < 2)) failWith('same-machine restore requires matching installation id and >=2 fingerprint components');

    $clockKey = null;
    if ($mode === 'same') {
        $clockKeyPath = $dataRoot . '/license/clock.key';
        if (!is_file($clockKeyPath)) failWith('same-machine restore needs the current clock.key');
        $clockKey = ClockKey::load($clockKeyPath);
    }

    $currentClock = clockRow($pdo, (string)$currentInstall['installationId']);
    $currentStatePath = $dataRoot . '/license/clock.state';
    $currentStateAnchor = stateAnchor($currentStatePath);
    $currentCounts = [];
    foreach (['tbl_orders', 'tbl_products', 'tbl_licenses'] as $table) $currentCounts[$table] = tableCount($pdo, $table);

    $rollbackDir = $backupsDir . '/.restore-' . $runId;
    if (!mkdir($rollbackDir . '/config', 0770, true) && !is_dir($rollbackDir . '/config')) {
        failWith('cannot create restore rollback directory');
    }
    dumpDatabase($mysqldump, $cnf, $targetDb, $rollbackDir . '/db.sql');
    if ($mode === 'same') {
        dumpDatabase($mysqldump, $cnf, $targetDb, $rollbackDir . '/auth.sql', [
            'tbl_licenses', 'tbl_license_entitlements', 'tbl_registered_devices',
            'tbl_license_device_assignments', 'tbl_license_audits', 'tbl_license_trial_observations',
            'tbl_license_clock', 'tbl_license_rentals', 'tbl_license_rental_state',
            'tbl_license_revocations', 'tbl_license_revocation_state',
            'tbl_license_clock_syncs', 'tbl_license_clock_sync_state',
        ]);
    }
    foreach (['offline.env', 'server.json', 'installation.json'] as $name) {
        $src = $dataRoot . '/config/' . $name;
        if (is_file($src)) copyFile($src, $rollbackDir . '/config/' . $name);
    }
    if (is_file($currentStatePath)) copyFile($currentStatePath, $rollbackDir . '/config/clock.state');
    maybeTestKill('rollback-dump', $testKillAfter, $testMode);

    $journal = [
        'version' => 1,
        'status' => 'prepared',
        'mode' => $mode,
        'targetDb' => $targetDb,
        'rollbackDir' => $rollbackDir,
        'stage' => $stage,
        'tarPath' => $tarPath,
        'currentInstallationId' => (string)$currentInstall['installationId'],
        'backupInstallationId' => (string)$backupInstall['installationId'],
        'createdAt' => gmdate('c'),
    ];
    if (!writeJournal($journalPath, $journal)) failWith('cannot write restore journal');
    $journalWritten = true;

    $uploadsPath = $dataRoot . '/data/uploads';
    $rollbackUploads = $rollbackDir . '/uploads';
    if (is_dir($uploadsPath)) {
        if (!@rename($uploadsPath, $rollbackUploads)) failWith('cannot move current uploads to rollback');
    }
    dropAllTables($pdo, $targetDb);
    importSqlFile($mysql, $cnf, $targetDb, $stage . '/db/' . $backupDb . '.sql');
    maybeTestKill('db-import', $testKillAfter, $testMode);
    if ($testMode && $testFailAfter === 'db-import') throw new RuntimeException('test failure after database restore');

    $clockReport = null;
    $isolation = null;
    $authReport = null;
    $credentialReport = null;
    if ($mode === 'same') {
        $backupClockRow = clockRow($pdo, (string)$backupInstall['installationId']);
        $backupState = stateAnchor($stage . '/license/clock.state');
        $max = maxAnchor([
            rowAnchor($currentClock, 'last_trusted_utc'), rowAnchor($currentClock, 'max_seen_utc'),
            $currentStateAnchor, rowAnchor($backupClockRow, 'last_trusted_utc'),
            rowAnchor($backupClockRow, 'max_seen_utc'), $backupState,
            new DateTimeImmutable('now', new DateTimeZone('UTC')),
        ]);
        $maxCount = max((int)($currentClock['anomaly_count'] ?? 0), (int)($backupClockRow['anomaly_count'] ?? 0));
        importSqlFile($mysql, $cnf, $targetDb, $rollbackDir . '/auth.sql');
        $pdo->prepare('UPDATE tbl_license_clock SET anomaly_count=GREATEST(anomaly_count, :count), updated_at=UTC_TIMESTAMP() WHERE installation_id=:id')
            ->execute([':count' => $maxCount, ':id' => (string)$currentInstall['installationId']]);
        $clock = new LicenseClock($pdo, (string)$currentInstall['installationId'], $currentStatePath, $clockKey);
        $clockResult = $clock->advance($max, 'restore');
        $clockReport = [
            'before' => $currentClock ? [
                'lastTrustedUtc' => (string)$currentClock['last_trusted_utc'],
                'maxSeenUtc' => (string)$currentClock['max_seen_utc'],
                'anomalyCount' => (int)$currentClock['anomaly_count'],
            ] : null,
            'restored' => $backupClockRow ? [
                'lastTrustedUtc' => (string)$backupClockRow['last_trusted_utc'],
                'maxSeenUtc' => (string)$backupClockRow['max_seen_utc'],
                'anomalyCount' => (int)$backupClockRow['anomaly_count'],
            ] : null,
            'effectiveNow' => (string)$clockResult['effectiveNow'],
            'stateValid' => (bool)$clockResult['stateValid'],
        ];
        $authReport = [
            'currentRevocations' => tableCount($pdo, 'tbl_license_revocations'),
            'currentLicenses' => tableCount($pdo, 'tbl_licenses'),
        ];
        $credentialReport = revokeRestoreCredentials($pdo);
        if ($targetDb === $backupDb) {
            writeRestoreFile($dataRoot . '/config/offline.env', $stage . '/config/offline.env');
            writeRestoreFile($dataRoot . '/config/server.json', $stage . '/config/server.json', true);
            writeRestoreFile($dataRoot . '/config/installation.json', $stage . '/config/installation.json');
        }
    } else {
        $isolation = isolateNewMachine($pdo);
        $credentialReport = $isolation['credentials'] ?? null;
        // New machine keeps its current config/installation/clock.key/state.
    }
    maybeTestKill('isolation', $testKillAfter, $testMode);
    if ($testMode && $testFailAfter === 'isolation') throw new RuntimeException('test failure after isolation');

    if (!is_dir($uploadsPath) && !mkdir($uploadsPath, 0770, true) && !is_dir($uploadsPath)) {
        failWith('cannot create uploads directory');
    }
    copyTree($stage . '/uploads', $uploadsPath);
    maybeTestKill('uploads', $testKillAfter, $testMode);
    if ($testMode && $testFailAfter === 'uploads') throw new RuntimeException('test failure after uploads restore');

    $afterCounts = [];
    foreach (['tbl_orders', 'tbl_products', 'tbl_licenses', 'tbl_cashiers'] as $table) $afterCounts[$table] = tableCount($pdo, $table);
    $report = [
        'ok' => true,
        'mode' => $mode,
        'targetDb' => $targetDb,
        'backupInstallationId' => (string)$backupInstall['installationId'],
        'currentInstallationId' => (string)$currentInstall['installationId'],
        'fingerprintMatch' => $matched,
        'backupCreatedAt' => (string)($manifest['createdAt'] ?? ''),
        'recipientType' => (string)$extracted['recipient']['type'],
        'payloadSha256' => (string)$extracted['payload']['sha256'],
        'currentCounts' => $currentCounts,
        'afterCounts' => $afterCounts,
        'clock' => $clockReport,
        'auth' => $authReport,
        'isolation' => $isolation,
        'credentials' => $credentialReport,
        'configRestored' => $mode === 'same' && $targetDb === $backupDb,
        'completedAt' => gmdate('c'),
    ];
    // Commit the restore before writing the report: a report failure must not
    // roll back a fully restored database/files.
    $journal['status'] = 'committed';
    if (!writeJournal($journalPath, $journal)) failWith('cannot mark restore journal committed');
    $journalWritten = false;
    @unlink($journalPath);
    removeTree($rollbackDir);
    $rollbackDir = null;

    $diagDir = $dataRoot . '/diagnostics';
    if (!is_dir($diagDir) && !mkdir($diagDir, 0770, true) && !is_dir($diagDir)) failWith('cannot create diagnostics directory');
    $reportPath = $diagDir . '/restore-report.json';
    if (file_put_contents($reportPath, json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n", LOCK_EX) === false) {
        failWith('cannot write restore report');
    }
    $result = [
        'ok' => true,
        'mode' => $mode,
        'targetDb' => $targetDb,
        'backupInstallationId' => (string)$backupInstall['installationId'],
        'currentInstallationId' => (string)$currentInstall['installationId'],
        'fingerprintMatch' => $matched,
        'payloadSha256' => (string)$extracted['payload']['sha256'],
        'recipientType' => (string)$extracted['recipient']['type'],
        'clockEffectiveNow' => $clockReport['effectiveNow'] ?? null,
        'isolation' => $isolation,
        'credentials' => $credentialReport,
        'report' => $reportPath,
        'journalPending' => is_file($journalPath),
    ];
    writeResult($result, $jsonOutput);
    return;
} catch (Throwable $e) {
    $rollbackError = '';
    if ($journalWritten && is_array($journal) && is_dir((string)$journal['rollbackDir']) && $pdo instanceof PDO) {
        try {
            restoreRollback((string)$journal['rollbackDir'], $dataRoot, $pdo, (string)$journal['targetDb'], $mysql, $cnf);
            @unlink($journalPath);
            removeTree((string)$journal['rollbackDir']);
            $journalWritten = false;
        } catch (Throwable $re) {
            $rollbackError = '; rollback failed: ' . $re->getMessage();
        }
    }
    $failureMessage = str_replace(["\r", "\n"], ' ', $e->getMessage() . $rollbackError);
} finally {
    if (is_string($stage) && is_dir($stage)) @removeTree($stage);
    if (is_string($tarPath) && is_file($tarPath)) @unlink($tarPath);
    if ($cnf !== null) @unlink($cnf);
    if (is_string($rollbackDir) && is_dir($rollbackDir) && !$journalWritten) @removeTree($rollbackDir);
    if (is_resource($lockHandle)) {
        @flock($lockHandle, LOCK_UN);
        @fclose($lockHandle);
    }
}
if ($failureMessage !== null) {
    fwrite(STDERR, 'RESTORE_FAIL ' . $failureMessage . PHP_EOL);
    exit(2);
}
