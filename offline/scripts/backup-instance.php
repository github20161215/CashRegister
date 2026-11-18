<?php

declare(strict_types=1);

use app\services\backup\BackupContainer;
use app\services\license\AtomicFile;

/**
 * OFF-06 encrypted offline backup tool.
 *
 * Creates an envelope-encrypted container with:
 *   - mysqldump --single-transaction of the application database;
 *   - data/uploads;
 *   - config/offline.env, config/server.json, config/installation.json;
 *   - license/clock.state;
 *   - manifest.json + SHA256SUMS.
 *
 * Never included: config/mysql-root.txt, config/admin-initial-password.txt,
 * license/clock.key, backups/backup.key (offline/backup/exclusions.json).
 *
 * Usage:
 *   php backup-instance.php --install-root=C:\Lishoufu --data-root=C:\ProgramData\Lishoufu
 *       [--out=FILE] [--recovery-passphrase-file=FILE] [--recovery-passphrase=PASS] [--json] [--force]
 *   php backup-instance.php ... --verify --container=FILE [--extract-to=DIR]
 *
 * Exit codes: 0 success, 2 failure (BACKUP_FAIL on stderr).
 */

$opts = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z0-9-]+)=(.*)$/', $arg, $m)) $opts[$m[1]] = $m[2];
    elseif (preg_match('/^--([a-z0-9-]+)$/', $arg, $m)) $opts[$m[1]] = true;
}

$installRoot = rtrim((string)($opts['install-root'] ?? 'C:\\Lishoufu'), "\\/");
$dataRoot = rtrim((string)($opts['data-root'] ?? 'C:\\ProgramData\\Lishoufu'), "\\/");
$jsonOutput = isset($opts['json']);
$verifyOnly = isset($opts['verify']) || isset($opts['extract-to']);
$force = isset($opts['force']);
$testMode = getenv('LSF_BACKUP_TEST') === '1' && isset($opts['test-mode']);
$testKillAfter = (string)($opts['test-kill-after'] ?? '');

$serviceRoots = [
    __DIR__ . '/../staging/server/backend/services',
    __DIR__ . '/../backend/services',
    __DIR__ . '/../../backend-interface-yii2.0.55/services',
];
$serviceRoot = null;
foreach ($serviceRoots as $candidate) {
    if (is_file($candidate . '/backup/BackupContainer.php') && is_file($candidate . '/license/Dpapi.php')) {
        $serviceRoot = $candidate;
        break;
    }
}
if ($serviceRoot === null) {
    fwrite(STDERR, "BACKUP_FAIL backup services not found\n");
    exit(2);
}
require_once $serviceRoot . '/license/LicenseFailure.php';
require_once $serviceRoot . '/license/LicenseCanonicalizer.php';
require_once $serviceRoot . '/license/Dpapi.php';
require_once $serviceRoot . '/license/AtomicFile.php';
require_once $serviceRoot . '/license/LicenseVerifier.php';
require_once $serviceRoot . '/crypto/Aes256Gcm.php';
require_once $serviceRoot . '/backup/BackupContainer.php';

function failWith(string $message): void
{
    throw new RuntimeException($message);
}

function maybeTestKill(string $stage, string $option, bool $testMode): void
{
    if ($testMode && $option !== '' && $option === $stage) {
        fwrite(STDERR, 'BACKUP_TEST_KILL ' . $stage . PHP_EOL);
        exit(137);
    }
}

function writeResult(array $result, bool $jsonOutput): void
{
    // Do not exit here: the caller returns so the outer finally can remove the
    // plaintext staging directory and temporary tar/extract trees.
    if ($jsonOutput) {
        echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    } else {
        echo 'BACKUP_OK ' . json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
    }
}

function readPassphrase(array $opts): string
{
    if (isset($opts['recovery-passphrase-file'])) {
        $raw = @file_get_contents((string)$opts['recovery-passphrase-file']);
        if (!is_string($raw)) failWith('cannot read recovery passphrase file');
        $line = preg_split('/\R/', $raw)[0] ?? '';
        return trim($line);
    }
    return trim((string)($opts['recovery-passphrase'] ?? ''));
}

/**
 * @return array{key:string,keyId:string}
 */
function loadOrCreateBackupKey(string $path, bool $create = true): ?array
{
    if (is_file($path)) {
        $raw = @file_get_contents($path);
        $doc = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($doc)
            || (int)($doc['version'] ?? 0) !== 1
            || ($doc['cipher'] ?? '') !== 'dpapi-localmachine'
            || !is_string($doc['keyId'] ?? null)
            || preg_match('/^[A-Za-z0-9._-]{1,40}$/D', (string)$doc['keyId']) !== 1
            || !is_string($doc['protected'] ?? null)) {
            failWith('backup.key is invalid; refusing to regenerate over it');
        }
        $protected = base64_decode((string)$doc['protected'], true);
        if ($protected === false || $protected === '') failWith('backup.key payload is invalid');
        $key = \app\services\license\Dpapi::unprotect($protected);
        if (strlen($key) !== BackupContainer::KEY_BYTES) failWith('backup.key length is invalid');
        return ['key' => $key, 'keyId' => (string)$doc['keyId']];
    }
    if (!$create) return null;
    $key = random_bytes(BackupContainer::KEY_BYTES);
    $doc = [
        'version' => 1,
        'keyId' => 'local-backup-v1',
        'cipher' => 'dpapi-localmachine',
        'protected' => base64_encode(\app\services\license\Dpapi::protect($key)),
    ];
    $json = json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (!AtomicFile::replace($path, $json . "\n")) failWith('cannot write backup.key atomically');
    return ['key' => $key, 'keyId' => 'local-backup-v1'];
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
    if ($dbname === '' || preg_match('/^[A-Za-z0-9_]+$/D', $dbname) !== 1) failWith('offline.env DB_DSN has an invalid dbname');
    return [
        'host' => (string)($parts['host'] ?? '127.0.0.1'),
        'port' => (int)($parts['port'] ?? 3306),
        'dbname' => $dbname,
    ];
}

/** @return array{code:int,stdout:string,stderr:string} */
function runProcess(array $command): array
{
    $proc = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) failWith('cannot start process: ' . $command[0]);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    return ['code' => $code, 'stdout' => (string)$stdout, 'stderr' => (string)$stderr];
}

function copyFileChecked(string $src, string $dst, string $label): void
{
    if (!is_file($src)) failWith("backup source missing: {$label}");
    if (!copy($src, $dst)) failWith("cannot copy backup source: {$label}");
}

function copyUploads(string $src, string $dst): array
{
    if (!is_dir($src)) failWith('uploads directory is missing');
    if (!is_dir($dst) && !mkdir($dst, 0770, true) && !is_dir($dst)) failWith('cannot create backup uploads directory');
    $count = 0;
    $bytes = 0;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        $path = $item->getPathname();
        $relative = substr($path, strlen($src));
        $relative = ltrim(str_replace('\\', '/', $relative), '/');
        if (str_contains($relative, "\r") || str_contains($relative, "\n")) {
            failWith('uploads contains a filename with a newline; refusing backup');
        }
        if ($item->isLink()) failWith('uploads contains a reparse/symlink; refusing backup: ' . $relative);
        if ($item->isDir()) {
            $target = $dst . '/' . $relative;
            if (!is_dir($target) && !mkdir($target, 0770, true) && !is_dir($target)) {
                failWith('cannot create backup uploads subdirectory: ' . $relative);
            }
            continue;
        }
        $target = $dst . '/' . $relative;
        $parent = dirname($target);
        if (!is_dir($parent) && !mkdir($parent, 0770, true) && !is_dir($parent)) {
            failWith('cannot create backup uploads parent: ' . $relative);
        }
        if (!copy($path, $target)) failWith('cannot copy upload: ' . $relative);
        $count++;
        $bytes += (int)filesize($path);
    }
    return ['files' => $count, 'bytes' => $bytes];
}

/** @return list<array{path:string,size:int,sha256:string}> */
function listStagedFiles(string $stage): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($iterator as $item) {
        if ($item->isLink() || !$item->isFile()) continue;
        $path = $item->getPathname();
        $relative = ltrim(str_replace('\\', '/', substr($path, strlen($stage))), '/');
        if ($relative === 'SHA256SUMS') continue;
        $sha = hash_file('sha256', $path);
        $files[] = ['path' => $relative, 'size' => (int)filesize($path), 'sha256' => (string)$sha];
    }
    usort($files, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']));
    return $files;
}

function writeSha256Sums(string $stage, array $files): void
{
    $lines = [];
    foreach ($files as $file) $lines[] = $file['sha256'] . '  ' . $file['path'];
    if (file_put_contents($stage . '/SHA256SUMS', implode("\n", $lines) . "\n", LOCK_EX) === false) {
        failWith('cannot write SHA256SUMS');
    }
}

/**
 * @param list<string> $allowList
 * @return list<array{path:string,size:int,sha256:string}>
 */
function verifyExtracted(string $dir, array $allowList): array
{
    $manifestPath = $dir . '/manifest.json';
    $sumsPath = $dir . '/SHA256SUMS';
    if (!is_file($manifestPath) || !is_file($sumsPath)) failWith('backup manifest or SHA256SUMS is missing');
    $manifest = json_decode((string)file_get_contents($manifestPath), true);
    if (!is_array($manifest) || (int)($manifest['schemaVersion'] ?? 0) !== 1
        || !is_array($manifest['files'] ?? null)) {
        failWith('backup manifest is invalid');
    }
    $seen = [];
    foreach (explode("\n", trim((string)file_get_contents($sumsPath))) as $line) {
        if ($line === '') continue;
        if (preg_match('/^([a-f0-9]{64})  (.+)$/D', $line, $m) !== 1) failWith('SHA256SUMS line is invalid');
        $relative = $m[2];
        if (!safeRelativePath($relative)) failWith('SHA256SUMS has an unsafe path: ' . $relative);
        $full = $dir . '/' . $relative;
        if (!is_file($full)) failWith('backup file missing: ' . $relative);
        if (!hash_equals($m[1], (string)hash_file('sha256', $full))) failWith('backup SHA-256 mismatch: ' . $relative);
        $seen[$relative] = true;
    }
    foreach ($manifest['files'] as $file) {
        if (!is_array($file) || !is_string($file['path'] ?? null)) failWith('backup manifest file entry is invalid');
        if (!safeRelativePath($file['path']) || !isset($seen[$file['path']])) {
            failWith('backup manifest file is not covered by SHA256SUMS: ' . $file['path']);
        }
    }
    foreach ($allowList as $forbidden) {
        if (is_file($dir . '/' . $forbidden)) failWith('backup contains forbidden path: ' . $forbidden);
    }
    $walk = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($walk as $item) {
        if ($item->isLink()) failWith('backup contains a reparse/symlink: ' . $item->getPathname());
        if (!$item->isFile()) continue;
        $relative = ltrim(str_replace('\\', '/', substr($item->getPathname(), strlen($dir))), '/');
        if ($relative === 'SHA256SUMS') continue;
        if (!isset($seen[$relative])) failWith('backup contains a file not covered by SHA256SUMS: ' . $relative);
    }
    return [
        'manifest' => $manifest,
        'files' => count($seen),
        'plainBytes' => array_sum(array_map(static fn(array $f): int => (int)$f['size'], $manifest['files'])),
    ];
}

function safeRelativePath(string $path): bool
{
    $path = str_replace('\\', '/', $path);
    if ($path === '' || $path[0] === '/' || str_contains($path, "\0")) return false;
    if (preg_match('/^[A-Za-z]:/', $path) === 1) return false;
    $parts = explode('/', rtrim($path, '/'));
    if ($parts === []) return false;
    foreach ($parts as $part) {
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
        if (!is_string($normalized) || !safeRelativePath($normalized)) {
            failWith('backup tar has an unsafe entry: ' . $entry);
        }
    }
    // Verbose listing gives the entry type in column 1; reject symlinks and
    // hardlinks before extraction (the backup tool itself never creates them).
    $verbose = runProcess(['tar.exe', '-tvf', $tarPath]);
    if ($verbose['code'] !== 0) failWith('cannot inspect backup tar: ' . trim($verbose['stderr']));
    foreach (explode("\n", trim($verbose['stdout'])) as $line) {
        $line = rtrim($line, "\r");
        if (trim($line) === '') continue;
        $type = $line[0] ?? '';
        if ($type !== '-' && $type !== 'd') failWith('backup tar contains a non-file entry');
    }
}

function selectRecipient(
    array $header,
    string $passphrase,
    ?array $localKey,
    string $vendorSecretKey,
    array $vendorPublicKeys
): array {
    $recipients = $header['recipients'];
    if ($vendorSecretKey !== '') {
        foreach ($recipients as $recipient) {
            if (is_array($recipient) && ($recipient['type'] ?? '') === 'vendor-x25519') {
                return ['recipient' => $recipient,
                    'dek' => BackupContainer::unwrapVendor($recipient, $vendorSecretKey, $vendorPublicKeys),
                    'type' => 'vendor-x25519'];
            }
        }
        failWith('backup has no vendor recovery recipient');
    }
    if ($passphrase !== '') {
        foreach ($recipients as $recipient) {
            if (is_array($recipient) && ($recipient['type'] ?? '') === 'argon2id') {
                return ['recipient' => $recipient, 'dek' => BackupContainer::unwrapPassphrase($recipient, $passphrase), 'type' => 'argon2id'];
            }
        }
        failWith('backup has no passphrase recovery recipient');
    }
    if ($localKey === null) failWith('backup.key is missing; provide --recovery-passphrase-file');
    foreach ($recipients as $recipient) {
        if (is_array($recipient) && ($recipient['type'] ?? '') === 'local-dpapi') {
            return ['recipient' => $recipient,
                'dek' => BackupContainer::unwrapLocal($recipient, $localKey['key']),
                'type' => 'local-dpapi'];
        }
    }
    failWith('backup has no local recipient');
}

$containerPath = (string)($opts['container'] ?? ($opts['out'] ?? ''));
$passphrase = readPassphrase($opts);
$backupsDir = $dataRoot . '/backups';
$backupKeyPath = $backupsDir . '/backup.key';
$stage = null;
$tarPath = null;
$extractDir = null;
$tempExtract = false;
$failureMessage = null;
$lockHandle = null;

try {
    if (!is_dir($backupsDir) && !mkdir($backupsDir, 0770, true) && !is_dir($backupsDir)) {
        failWith('cannot create backups directory');
    }
    if (is_file($backupsDir . '/maintenance.flag')) {
        failWith('maintenance.flag exists; restore is in progress');
    }
    if (is_file($backupsDir . '/restore.journal.json')) {
        failWith('pending restore journal; run restore-instance.php --recover-only first');
    }
    $lockHandle = @fopen($backupsDir . '/maintenance.lock', 'c');
    if ($lockHandle === false) failWith('cannot open maintenance lock');
    if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
        failWith('another backup/restore is already running');
    }
    if (is_file($backupsDir . '/maintenance.flag')) {
        failWith('maintenance.flag exists; restore is in progress');
    }
    // We hold the exclusive lock, so any remaining staging/temp tree is stale.
    // Remove it immediately; plaintext must not survive a killed run.
    foreach (['.stage-*', '.backup-*.tar', '.verify-*', '*.lsfbak.tmp-*',
                 '.restore-stage-*', '.restore-*.tar', '.restore-*'] as $pattern) {
        foreach (glob($backupsDir . '/' . $pattern) ?: [] as $stale) {
            if (is_dir($stale)) @removeTree($stale); else @unlink($stale);
        }
    }
    if ($verifyOnly) {
        if ($containerPath === '') failWith('--verify/--extract-to requires --container=FILE');
        if (!is_file($containerPath)) failWith('backup container is missing');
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
        if ($passphrase === '' && $vendorSecretKey === '' && is_file($backupKeyPath)) {
            $localKey = loadOrCreateBackupKey($backupKeyPath, false);
        }
        $opened = BackupContainer::open($containerPath);
        $selected = selectRecipient($opened['header'], $passphrase, $localKey, $vendorSecretKey, $vendorPublicKeys);
        $tarPath = $backupsDir . '/.verify-' . bin2hex(random_bytes(6)) . '.tar';
        $decrypted = BackupContainer::decryptToFile($containerPath, $selected['dek'], $tarPath);
        validateTarEntries($tarPath);
        $extractTo = (string)($opts['extract-to'] ?? '');
        if ($extractTo !== '') {
            $extractDir = rtrim($extractTo, "\\/");
            if (is_dir($extractDir) && count(scandir($extractDir)) > 2) {
                failWith('extract directory is not empty');
            }
            if (!is_dir($extractDir) && !mkdir($extractDir, 0770, true) && !is_dir($extractDir)) {
                failWith('cannot create extract directory');
            }
        } else {
            $extractDir = $backupsDir . '/.verify-' . bin2hex(random_bytes(6));
            if (!mkdir($extractDir, 0770, true) && !is_dir($extractDir)) failWith('cannot create verify directory');
            $tempExtract = true;
        }
        $r = runProcess(['tar.exe', '-xf', $tarPath, '-C', $extractDir]);
        if ($r['code'] !== 0) failWith('cannot extract backup tar: ' . trim($r['stderr']));
        $verified = verifyExtracted($extractDir, backupExclusions());
        $counts = [
            'db' => is_file($extractDir . '/db/' . (string)($opened['header']['database'] ?? '') . '.sql') ? 1 : 0,
        ];
        writeResult([
            'ok' => true,
            'verified' => true,
            'container' => $containerPath,
            'containerSize' => (int)filesize($containerPath),
            'payloadSize' => $decrypted['size'],
            'payloadSha256' => $decrypted['sha256'],
            'recipientType' => $selected['type'],
            'recipientKeyId' => (string)($selected['recipient']['keyId'] ?? ''),
            'installationId' => (string)$verified['manifest']['installationId'],
            'shopCode' => (string)$verified['manifest']['shopCode'],
            'files' => $verified['files'],
            'plainBytes' => $verified['plainBytes'],
            'manifestSha256' => (string)hash_file('sha256', $extractDir . '/manifest.json'),
            'extractedTo' => $extractTo !== '' ? $extractDir : null,
            'databaseDumpPresent' => $counts['db'] === 1,
        ], $jsonOutput);
        return;
    }

    $envPath = $dataRoot . '/config/offline.env';
    $serverPath = $dataRoot . '/config/server.json';
    $installationPath = $dataRoot . '/config/installation.json';
    $clockStatePath = $dataRoot . '/license/clock.state';
    foreach ([$envPath, $serverPath, $installationPath, $clockStatePath] as $required) {
        if (!is_file($required)) failWith('backup required file missing: ' . $required);
    }
    $env = parse_ini_file($envPath, false, INI_SCANNER_NORMAL);
    if (!is_array($env)) failWith('cannot parse offline.env');
    $dsn = (string)($env['DB_DSN'] ?? '');
    if ($dsn === '') failWith('offline.env has no DB_DSN');
    $db = parseDsn($dsn);
    $installation = json_decode((string)file_get_contents($installationPath), true);
    if (!is_array($installation) || (string)($installation['installationId'] ?? '') === '') {
        failWith('installation.json is invalid');
    }
    try {
        $schemaPdo = new PDO(
            "mysql:host={$db['host']};port={$db['port']};dbname={$db['dbname']};charset=utf8mb4",
            (string)($env['DB_USER'] ?? ''),
            (string)($env['DB_PASS'] ?? ''),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
        $schemaMigrations = $schemaPdo->query(
            'SELECT filename, sha256, size, kind FROM schema_migrations ORDER BY filename'
        )->fetchAll();
    } catch (Throwable $e) {
        failWith('cannot read schema_migrations: ' . $e->getMessage());
    }
    if ($schemaMigrations === []) failWith('schema_migrations is empty');

    $vendorRecipientDoc = null;
    $vendorRecipientKeyId = '';
    $vendorPublicKey = '';
    $vendorRecipientFile = (string)($opts['vendor-recipient-file'] ?? '');
    if ($vendorRecipientFile !== '') {
        if (!is_file($vendorRecipientFile)) failWith('vendor recovery recipient file is missing');
        $vendorRecipientDoc = json_decode((string)file_get_contents($vendorRecipientFile), true);
        if (!is_array($vendorRecipientDoc)) failWith('vendor recovery recipient document is invalid');
        $vendorPublicKeysFile = (string)($opts['vendor-public-keys-file']
            ?? ($installRoot . '/server/license/public-keys.json'));
        if (!is_file($vendorPublicKeysFile)) failWith('vendor public keys file is missing');
        $vendorPublicKeys = json_decode((string)file_get_contents($vendorPublicKeysFile), true);
        if (!is_array($vendorPublicKeys) || $vendorPublicKeys === []) failWith('vendor public keys are invalid');
        $verifiedDoc = (new \app\services\license\LicenseVerifier($vendorPublicKeys))->verify($vendorRecipientDoc);
        $payload = $verifiedDoc['payload'];
        if (($payload['documentType'] ?? '') !== 'recovery-recipient'
            || preg_match('/^[A-Za-z0-9._-]{1,40}$/D', (string)($payload['keyId'] ?? '')) !== 1
            || !is_string($payload['x25519PublicKey'] ?? null)
            || base64_decode($payload['x25519PublicKey'], true) === false
            || strlen((string)base64_decode($payload['x25519PublicKey'], true)) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
            failWith('vendor recovery recipient payload is invalid');
        }
        if (isset($payload['validUntil']) && is_string($payload['validUntil'])
            && new DateTimeImmutable($payload['validUntil']) < new DateTimeImmutable('now')) {
            failWith('vendor recovery recipient has expired');
        }
        $vendorRecipientKeyId = (string)$payload['keyId'];
        $vendorPublicKey = (string)$payload['x25519PublicKey'];
    }

    $runId = gmdate('Ymd\THis\Z') . '-' . bin2hex(random_bytes(4));
    $stage = $backupsDir . '/.stage-' . $runId;
    foreach (['db', 'config', 'license', 'uploads'] as $sub) {
        if (!mkdir($stage . '/' . $sub, 0770, true) && !is_dir($stage . '/' . $sub)) {
            failWith('cannot create backup staging directory');
        }
    }
    copyFileChecked($envPath, $stage . '/config/offline.env', 'config/offline.env');
    copyFileChecked($serverPath, $stage . '/config/server.json', 'config/server.json');
    copyFileChecked($installationPath, $stage . '/config/installation.json', 'config/installation.json');
    copyFileChecked($clockStatePath, $stage . '/license/clock.state', 'license/clock.state');
    $uploadCounts = copyUploads($dataRoot . '/data/uploads', $stage . '/uploads');

    $mysqldump = $installRoot . '/server/mysql/bin/mysqldump.exe';
    if (!is_file($mysqldump)) failWith('mysqldump is missing: ' . $mysqldump);
    $cnf = tempnam(sys_get_temp_dir(), 'lsf-backup-');
    if ($cnf === false) failWith('cannot create temporary MySQL client config');
    try {
        $cnfText = "[client]\nuser=" . (string)($env['DB_USER'] ?? '') . "\n"
            . 'password=' . (string)($env['DB_PASS'] ?? '') . "\n"
            . 'host=' . $db['host'] . "\nport=" . $db['port'] . "\n";
        if (file_put_contents($cnf, $cnfText, LOCK_EX) === false) failWith('cannot write temporary MySQL client config');
        @chmod($cnf, 0600);
        $dumpPath = $stage . '/db/' . $db['dbname'] . '.sql';
        $dumpOut = fopen($dumpPath, 'wb');
        if (!is_resource($dumpOut)) failWith('cannot create database dump file');
        $proc = proc_open([
            $mysqldump,
            '--defaults-extra-file=' . $cnf,
            '--single-transaction',
            '--routines',
            '--triggers',
            '--events',
            '--default-character-set=utf8mb4',
            '--set-gtid-purged=OFF',
            '--no-tablespaces',
            $db['dbname'],
        ], [0 => ['pipe', 'r'], 1 => $dumpOut, 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            fclose($dumpOut);
            failWith('cannot start mysqldump');
        }
        fclose($pipes[0]);
        $dumpErr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        fclose($dumpOut);
        $dumpCode = proc_close($proc);
        if ($dumpCode !== 0) failWith('mysqldump failed: ' . trim((string)$dumpErr));
        if (!is_file($dumpPath) || filesize($dumpPath) === 0) failWith('mysqldump produced an empty file');
    } finally {
        @unlink($cnf);
    }

    $files = listStagedFiles($stage);
    $dbDump = null;
    foreach ($files as $file) {
        if ($file['path'] === 'db/' . $db['dbname'] . '.sql') $dbDump = $file;
    }
    if ($dbDump === null) failWith('database dump missing from staging manifest');
    $clockState = null;
    foreach ($files as $file) {
        if ($file['path'] === 'license/clock.state') $clockState = $file;
    }
    if ($clockState === null) failWith('clock.state missing from staging manifest');

    $mode = ($passphrase !== '' || $vendorRecipientDoc !== null) ? 'portable' : 'local-only';
    $manifest = [
        'schemaVersion' => 1,
        'format' => 'lsf-offline-backup-manifest',
        'createdAt' => gmdate('c'),
        'source' => $dataRoot,
        'installationId' => (string)$installation['installationId'],
        'shopCode' => (string)($installation['shopCode'] ?? ''),
        'productVersion' => (string)($installation['productVersion'] ?? ''),
        'database' => $db['dbname'],
        'mode' => $mode,
        'schemaMigrations' => $schemaMigrations,
        'databaseDump' => $dbDump,
        'clockState' => $clockState,
        'uploads' => $uploadCounts,
        'files' => $files,
        'excluded' => backupExclusions(),
    ];
    $manifestJson = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if (!is_string($manifestJson)) failWith('cannot encode backup manifest');
    if (file_put_contents($stage . '/manifest.json', $manifestJson . "\n", LOCK_EX) === false) {
        failWith('cannot write backup manifest');
    }
    $files = listStagedFiles($stage);
    writeSha256Sums($stage, $files);
    maybeTestKill('stage', $testKillAfter, $testMode);

    $tarPath = $backupsDir . '/.backup-' . $runId . '.tar';
    $tar = runProcess(['tar.exe', '-cf', $tarPath, '-C', $stage, '.']);
    if ($tar['code'] !== 0) failWith('cannot create backup tar: ' . trim($tar['stderr']));
    maybeTestKill('tar', $testKillAfter, $testMode);

    $localKey = loadOrCreateBackupKey($backupKeyPath);
    $dek = random_bytes(BackupContainer::KEY_BYTES);
    $recipients = [BackupContainer::wrapLocal($dek, $localKey['key'], $localKey['keyId'])];
    if ($passphrase !== '') {
        $recipients[] = BackupContainer::wrapPassphrase($dek, $passphrase);
    }
    if ($vendorRecipientDoc !== null) {
        $recipients[] = BackupContainer::wrapVendor($dek, $vendorRecipientDoc, $vendorPublicKey);
    }
    if ($containerPath === '') {
        $containerPath = $backupsDir . '/Lishoufu-backup-' . $runId . '.lsfbak';
    }
    if (file_exists($containerPath) && !$force) failWith('backup container already exists (use --force): ' . $containerPath);
    $metadata = [
        'createdAt' => gmdate('c'),
        'installationId' => (string)$installation['installationId'],
        'shopCode' => (string)($installation['shopCode'] ?? ''),
        'productVersion' => (string)($installation['productVersion'] ?? ''),
        'database' => $db['dbname'],
        'mode' => $mode,
        'kdf' => $passphrase !== ''
            ? ['algorithm' => 'argon2id13', 'version' => 19, 'memlimitKiB' => 65536, 'opslimit' => 3, 'parallelism' => 1]
            : null,
    ];
    $created = BackupContainer::create($tarPath, $containerPath, $metadata, $dek, $recipients);
    sodium_memzero($dek);
    $containerHash = hash_file('sha256', $containerPath);
    $result = [
        'ok' => true,
        'container' => $containerPath,
        'containerSize' => (int)filesize($containerPath),
        'containerSha256' => (string)$containerHash,
        'mode' => $mode,
        'installationId' => (string)$installation['installationId'],
        'shopCode' => (string)($installation['shopCode'] ?? ''),
        'database' => $db['dbname'],
        'payloadSha256' => (string)$created['header']['payload']['sha256'],
        'chunkCount' => (int)$created['header']['payload']['chunkCount'],
        'manifestSha256' => (string)hash_file('sha256', $stage . '/manifest.json'),
        'files' => count($files),
        'uploads' => $uploadCounts,
        'recipients' => array_map(static fn(array $r): array => [
            'type' => (string)$r['type'], 'keyId' => (string)$r['keyId'],
        ], $created['header']['recipients']),
        'backupKeyId' => $localKey['keyId'],
    ];
    writeResult($result, $jsonOutput);
    return;
} catch (Throwable $e) {
    // Do not exit() here: exit skips finally and would leave decrypted staging
    // data behind. Record the failure, let finally clean, then exit.
    $failureMessage = str_replace(["\r", "\n"], ' ', $e->getMessage());
} finally {
    if (is_string($stage) && is_dir($stage)) @removeTree($stage);
    if (is_string($tarPath) && is_file($tarPath)) @unlink($tarPath);
    if ($tempExtract && is_string($extractDir) && is_dir($extractDir)) @removeTree($extractDir);
    if (is_resource($lockHandle)) {
        @flock($lockHandle, LOCK_UN);
        @fclose($lockHandle);
    }
}
if ($failureMessage !== null) {
    fwrite(STDERR, 'BACKUP_FAIL ' . $failureMessage . PHP_EOL);
    exit(2);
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
