<?php

declare(strict_types=1);

use app\services\license\AtomicFile;

/**
 * OFF-05 LAN IP change tool.
 *
 * Rewrites tbl_shop_settings.h5_order_url, server.json and installation.json
 * after DHCP gives the machine a new address. Run elevated (or as SYSTEM):
 * offline.env and installation.json are ACL-restricted.
 *
 * The update is transactional across the DB and both files:
 *   - a journal with the original DB/file state is written first;
 *   - the DB row update runs inside a transaction and is committed last;
 *   - server.json/installation.json are atomically replaced;
 *   - any failure rolls the DB back and restores both files;
 *   - a crash/kill leaves the journal, and the next run (or --recover-only)
 *     restores the old state before doing anything else.
 *
 * Usage:
 *   php update-lan-url.php --data-root=C:\ProgramData\Lishoufu
 *        [--lan-ip=192.168.1.10] [--http-port=8081] [--shop=SH-0001] [--json]
 *   php update-lan-url.php --data-root=C:\ProgramData\Lishoufu --recover-only [--json]
 *
 * Exit codes: 0 success, 2 failure. A single line LAN_URL_UPDATE_OK/FAIL is
 * printed for installer/diagnostic wrappers.
 */

$opts = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z0-9-]+)=(.*)$/', $arg, $m)) $opts[$m[1]] = $m[2];
    elseif (preg_match('/^--([a-z0-9-]+)$/', $arg, $m)) $opts[$m[1]] = true;
}

$dataRoot = rtrim((string)($opts['data-root'] ?? 'C:\\ProgramData\\Lishoufu'), "\\/");
$httpPort = (int)($opts['http-port'] ?? 8081);
$jsonOutput = isset($opts['json']);
$recoverOnly = isset($opts['recover-only']);
$testMode = getenv('LSF_LAN_UPDATE_TEST') === '1' && isset($opts['test-mode']);
$testKillAfter = (string)($opts['test-kill-after'] ?? '');
define('LSF_LAN_UPDATE_TEST_MODE', $testMode);

$atomicFileCandidates = [
    __DIR__ . '/../staging/server/backend/services/license/AtomicFile.php', // repo: offline/scripts
    __DIR__ . '/../backend/services/license/AtomicFile.php',                 // installed: server/scripts
    __DIR__ . '/../backend-interface-yii2.0.55/services/license/AtomicFile.php', // repo without staging
];
foreach ($atomicFileCandidates as $candidate) {
    if (is_file($candidate)) {
        require_once $candidate;
        break;
    }
}
if (!class_exists(AtomicFile::class)) {
    fwrite(STDERR, "LAN_URL_UPDATE_FAIL AtomicFile.php not found\n");
    exit(2);
}

function failWith(string $message): void
{
    throw new RuntimeException($message);
}

function writeResult(array $result, bool $jsonOutput): void
{
    if ($jsonOutput) {
        echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    } else {
        echo 'LAN_URL_UPDATE_OK ' . json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
    }
    exit(0);
}

/**
 * Detect the primary non-loopback IPv4 address (same order as the installer).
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
    $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lsf-lan-' . bin2hex(random_bytes(6)) . '.ps1';
    if (file_put_contents($file, $script, LOCK_EX) === false) return '';
    try {
        $out = shell_exec('powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File ' . escapeshellarg($file) . ' 2>NUL');
    } finally {
        @unlink($file);
    }
    return trim((string)$out);
}

/**
 * Restore the explicit server.json ACE after an atomic replace: the temp file
 * inherits only SYSTEM/Administrators, while the cashier client needs Users:R.
 */
function restoreServerJsonAcl(string $path): bool
{
    // Test harnesses run non-elevated and cannot replace a SYSTEM/admin-only
    // file; keep their existing ACL so the transaction/recovery paths can be
    // exercised. This requires both the env guard and --test-mode.
    if (defined('LSF_LAN_UPDATE_TEST_MODE') && LSF_LAN_UPDATE_TEST_MODE) {
        return true;
    }
    $system = '*S-1-5-18';
    $admins = '*S-1-5-32-544';
    $users = '*S-1-5-32-545';
    $cmd = 'icacls.exe ' . escapeshellarg($path) . ' /inheritance:r /grant:r '
        . escapeshellarg($system . ':F') . ' ' . escapeshellarg($admins . ':F') . ' '
        . escapeshellarg($users . ':R') . ' /C';
    exec($cmd, $out, $code);
    if ($code !== 0) return false;
    exec('icacls.exe ' . escapeshellarg($path), $aclOut, $aclCode);
    return $aclCode === 0 && preg_match('/(?:S-1-5-32-545|BUILTIN\\\\Users)/iu', implode("\n", $aclOut)) === 1;
}

function upsertH5Url(PDO $pdo, string $shopCode, string $url): void
{
    $pdo->prepare("INSERT INTO tbl_shop_settings(shop_code,skey,svalue,updated_at)
        VALUES(:shop,'h5_order_url',:url,:now)
        ON DUPLICATE KEY UPDATE svalue=VALUES(svalue),updated_at=VALUES(updated_at)")
        ->execute([':shop' => $shopCode, ':url' => $url, ':now' => gmdate('Y-m-d H:i:s')]);
}

function deleteH5Url(PDO $pdo, string $shopCode): void
{
    $pdo->prepare("DELETE FROM tbl_shop_settings WHERE shop_code=:shop AND skey='h5_order_url'")
        ->execute([':shop' => $shopCode]);
}

function restoreOldH5Url(PDO $pdo, string $shopCode, string $oldUrl): void
{
    if ($oldUrl === '') {
        deleteH5Url($pdo, $shopCode);
    } else {
        upsertH5Url($pdo, $shopCode, $oldUrl);
    }
}

function readJournal(string $path): array
{
    $raw = file_get_contents($path);
    $journal = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($journal) || (int)($journal['version'] ?? 0) !== 1
        || !in_array((string)($journal['status'] ?? ''), ['prepared', 'committed'], true)) {
        failWith('LAN update journal is invalid or unreadable: ' . $path);
    }
    if ((string)($journal['shopCode'] ?? '') === '') {
        failWith('LAN update journal has no shopCode');
    }
    if ((string)($journal['status'] ?? '') === 'prepared'
        && (!is_string($journal['serverJson'] ?? null)
            || !is_string($journal['installationJson'] ?? null)
            || !is_string($journal['oldH5Url'] ?? null))) {
        failWith('LAN update journal has no original state');
    }
    return $journal;
}

function writeJournal(string $path, array $journal): bool
{
    $json = json_encode($journal, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    return is_string($json) && AtomicFile::replace($path, $json . "\n");
}

/**
 * Restore the original DB row and files recorded in the journal.
 *
 * @return string recovery action
 */
function recoverJournal(
    PDO $pdo,
    string $journalPath,
    array $journal,
    string $serverPath,
    string $installationPath
): string {
    $status = (string)$journal['status'];
    if ($status === 'committed') {
        if (!@unlink($journalPath)) failWith('cannot remove committed LAN update journal');
        return 'journal-cleaned';
    }

    $shopCode = (string)$journal['shopCode'];
    $oldUrl = (string)$journal['oldH5Url'];
    $pdo->beginTransaction();
    try {
        restoreOldH5Url($pdo, $shopCode, $oldUrl);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    $serverOriginal = (string)$journal['serverJson'];
    $currentServer = is_file($serverPath) ? file_get_contents($serverPath) : false;
    if ($currentServer !== $serverOriginal) {
        if (!AtomicFile::replace($serverPath, $serverOriginal)) {
            failWith('cannot restore server.json from LAN update journal');
        }
    }
    if (!restoreServerJsonAcl($serverPath)) {
        failWith('cannot restore server.json ACL from LAN update journal');
    }
    $installationOriginal = (string)$journal['installationJson'];
    $currentInstallation = is_file($installationPath) ? file_get_contents($installationPath) : false;
    // A read-only target that was never written is already the original;
    // replacing it would fail for no reason. A missing installation.json is
    // recreated from the journal.
    if ($currentInstallation !== $installationOriginal
        && !AtomicFile::replace($installationPath, $installationOriginal)) {
        failWith('cannot restore installation.json from LAN update journal');
    }
    if (!@unlink($journalPath)) failWith('cannot remove LAN update journal');
    return 'rolled-back-old-state';
}

/**
 * Test-only crash simulation. Guarded by LSF_LAN_UPDATE_TEST=1; exit() skips
 * the catch/finally blocks, so the PDO transaction rolls back on disconnect and
 * the journal/files are left exactly as a process kill would leave them.
 */
function maybeTestKill(string $stage, string $option, bool $testMode): void
{
    if ($testMode && $option !== '' && $option === $stage) {
        fwrite(STDERR, 'LAN_URL_UPDATE_TEST_KILL ' . $stage . PHP_EOL);
        exit(137);
    }
}

$envPath = $dataRoot . '/config/offline.env';
$serverPath = $dataRoot . '/config/server.json';
$installationPath = $dataRoot . '/config/installation.json';
$journalPath = $dataRoot . '/config/lan-update.journal.json';
$lockPath = $dataRoot . '/config/lan-update.lock';
$lockHandle = null;
$pdo = null;
$inTransaction = false;
$journalWritten = false;
$journal = null;

try {
    if (!is_file($envPath)) failWith("missing {$envPath}");
    $env = parse_ini_file($envPath, false, INI_SCANNER_NORMAL);
    if (!is_array($env)) failWith('cannot parse offline.env');
    $dsn = (string)($env['DB_DSN'] ?? '');
    if ($dsn === '') failWith('offline.env has no DB_DSN');

    $lockHandle = @fopen($lockPath, 'c');
    if ($lockHandle === false) failWith('cannot open LAN update lock file: ' . $lockPath);
    if (!flock($lockHandle, LOCK_EX | LOCK_NB)) failWith('another LAN update is already running');

    // Recovery-only with no journal needs neither the DB nor a LAN address.
    if ($recoverOnly && !is_file($journalPath)) {
        writeResult([
            'ok' => true,
            'recovered' => false,
            'action' => '',
            'journalPending' => false,
        ], $jsonOutput);
    }

    $pdo = new PDO($dsn, (string)($env['DB_USER'] ?? ''), (string)($env['DB_PASS'] ?? ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $recovered = false;
    $recoveryAction = '';
    if (is_file($journalPath)) {
        $journal = readJournal($journalPath);
        $recoveryAction = recoverJournal($pdo, $journalPath, $journal, $serverPath, $installationPath);
        $recovered = true;
        $journal = null;
    }
    if ($recoverOnly) {
        writeResult([
            'ok' => true,
            'recovered' => $recovered,
            'action' => $recoveryAction,
            'journalPending' => is_file($journalPath),
        ], $jsonOutput);
    }

    // A new update must have both derived config files. Missing/unreadable
    // installation.json is an error before the DB transaction starts, not a
    // silent one-file update.
    foreach ([$serverPath, $installationPath] as $required) {
        if (!is_file($required)) failWith("missing {$required}");
    }
    $serverOriginal = file_get_contents($serverPath);
    if (!is_string($serverOriginal)) failWith('cannot read server.json');
    $installationOriginal = file_get_contents($installationPath);
    if (!is_string($installationOriginal)) failWith('cannot read installation.json');

    $lanIp = trim((string)($opts['lan-ip'] ?? ''));
    if ($lanIp === '') $lanIp = detectLanIp();
    if (filter_var($lanIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
        failWith("cannot determine a valid LAN IPv4 address (use --lan-ip=...): {$lanIp}");
    }
    if (str_starts_with($lanIp, '127.') || $lanIp === '0.0.0.0' || str_starts_with($lanIp, '169.254.')) {
        failWith("LAN IP must be a routable non-loopback IPv4 address: {$lanIp}");
    }
    if ($httpPort < 1 || $httpPort > 65535) failWith("invalid HTTP port: {$httpPort}");
    $lanUrl = "http://{$lanIp}:{$httpPort}/";

    $shopCode = trim((string)($opts['shop'] ?? ''));
    if ($shopCode === '' && is_string($installationOriginal)) {
        $installationProbe = json_decode($installationOriginal, true);
        if (is_array($installationProbe)) $shopCode = (string)($installationProbe['shopCode'] ?? '');
    }
    if ($shopCode === '') {
        $shopCode = (string)($pdo->query('SELECT shop_code FROM tbl_sys_shop_info LIMIT 1')->fetchColumn() ?: '');
    }
    if ($shopCode === '') failWith('cannot determine shop code; pass --shop=');

    $server = json_decode($serverOriginal, true);
    if (!is_array($server)) failWith('server.json is not a JSON object');
    $server['lanUrl'] = $lanUrl;
    $server['httpPort'] = $httpPort;
    if (empty($server['url'])) $server['url'] = "http://127.0.0.1:{$httpPort}/";
    $newServerJson = json_encode($server, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if (!is_string($newServerJson)) failWith('cannot encode server.json');

    $installation = json_decode($installationOriginal, true);
    if (!is_array($installation)) failWith('installation.json is not a JSON object');
    $installation['lanIp'] = $lanIp;
    $installation['lanUrl'] = $lanUrl;
    $installation['httpPort'] = $httpPort;
    $newInstallationJson = json_encode($installation, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if (!is_string($newInstallationJson)) failWith('cannot encode installation.json');

    // Hold the row lock until every file is written and committed.
    $pdo->beginTransaction();
    $inTransaction = true;
    $stmt = $pdo->prepare("SELECT svalue FROM tbl_shop_settings
        WHERE shop_code=:shop AND skey='h5_order_url' LIMIT 1 FOR UPDATE");
    $stmt->execute([':shop' => $shopCode]);
    $oldUrl = (string)($stmt->fetchColumn() ?: '');

    $journal = [
        'version' => 1,
        'status' => 'prepared',
        'shopCode' => $shopCode,
        'oldH5Url' => $oldUrl,
        'newH5Url' => $lanUrl,
        'serverJson' => $serverOriginal,
        'installationJson' => $installationOriginal,
        'createdAt' => gmdate('c'),
        'updatedAt' => gmdate('c'),
    ];
    if (!writeJournal($journalPath, $journal)) failWith('cannot write LAN update journal');
    $journalWritten = true;
    maybeTestKill('journal', $testKillAfter, $testMode);

    upsertH5Url($pdo, $shopCode, $lanUrl);
    maybeTestKill('db', $testKillAfter, $testMode);

    if (!AtomicFile::replace($serverPath, $newServerJson . "\n")
        || !restoreServerJsonAcl($serverPath)) {
        failWith('cannot update server.json atomically');
    }
    maybeTestKill('server', $testKillAfter, $testMode);

    if (!AtomicFile::replace($installationPath, $newInstallationJson . "\n")) {
        failWith('cannot update installation.json atomically');
    }
    maybeTestKill('installation', $testKillAfter, $testMode);

    $pdo->commit();
    $inTransaction = false;
    maybeTestKill('commit', $testKillAfter, $testMode);

    // Marking the journal committed is the commit point for crash recovery. If
    // this write fails the catch path restores the old state.
    $journal['status'] = 'committed';
    $journal['updatedAt'] = gmdate('c');
    if (!writeJournal($journalPath, $journal)) failWith('cannot mark LAN update committed');
    $journalWritten = false;
    @unlink($journalPath);

    writeResult([
        'ok' => true,
        'transactional' => true,
        'shopCode' => $shopCode,
        'lanIp' => $lanIp,
        'lanUrl' => $lanUrl,
        'oldUrl' => $oldUrl,
        'httpPort' => $httpPort,
        'h5Url' => $lanUrl,
        'bossUrl' => $lanUrl . 'boss/',
        'kdsUrl' => $lanUrl . 'kds/',
        'waiterUrl' => $lanUrl . 'waiter/',
        'serverJsonAclOk' => true,
        'serverJsonAclMode' => $testMode ? 'test-skip' : 'users-read',
        'installationJsonUpdated' => true,
        'journalPending' => is_file($journalPath),
    ], $jsonOutput);
} catch (Throwable $e) {
    if ($inTransaction && $pdo instanceof PDO && $pdo->inTransaction()) {
        try { $pdo->rollBack(); } catch (Throwable $ignored) { }
    }
    $recoveryError = '';
    if ($journalWritten && is_file($journalPath) && $pdo instanceof PDO) {
        try {
            // Always read the on-disk journal: an in-memory status may be
            // "committed" while the atomic status write actually failed.
            $journalData = readJournal($journalPath);
            recoverJournal($pdo, $journalPath, $journalData, $serverPath, $installationPath);
        } catch (Throwable $recoveryFailure) {
            $recoveryError = '; recovery failed: ' . $recoveryFailure->getMessage();
        }
    }
    $message = str_replace(["\r", "\n"], ' ', $e->getMessage() . $recoveryError);
    fwrite(STDERR, 'LAN_URL_UPDATE_FAIL ' . $message . PHP_EOL);
    exit(2);
} finally {
    if (is_resource($lockHandle)) {
        @flock($lockHandle, LOCK_UN);
        @fclose($lockHandle);
    }
}
