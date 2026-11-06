<?php

declare(strict_types=1);

/**
 * OFF-06 backup retention: 7 daily + 4 weekly containers.
 *
 * Layout:
 *   backups/daily/Lishoufu-backup-YYYYMMDD-HHMMSS.lsfbak
 *   backups/weekly/Lishoufu-backup-week-YYYY-Www.lsfbak
 *   backups/manual/**            never pruned by this tool
 *
 * The first scheduled backup of each ISO week is copied (not moved) to the
 * weekly archive. Only files matching the strict patterns above are touched;
 * local-only containers stay on the machine and are never selected or moved
 * off-machine by this tool.
 *
 * Usage:
 *   php backup-retention.php --data-root=C:\ProgramData\Lishoufu
 *       [--daily-keep=7] [--weekly-keep=4] [--json]
 *
 * Exit codes: 0 success, 2 failure (RETENTION_FAIL on stderr).
 */

const DAILY_PATTERN = '/^Lishoufu-backup-\d{8}-\d{6}\.lsfbak$/D';
const WEEKLY_PATTERN = '/^Lishoufu-backup-week-\d{4}-W\d{2}\.lsfbak$/D';

$opts = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z0-9-]+)=(.*)$/', $arg, $m)) $opts[$m[1]] = $m[2];
    elseif (preg_match('/^--([a-z0-9-]+)$/', $arg, $m)) $opts[$m[1]] = true;
}

$dataRoot = rtrim((string)($opts['data-root'] ?? 'C:\\ProgramData\\Lishoufu'), "\\/");
$dailyKeep = max(1, (int)($opts['daily-keep'] ?? 7));
$weeklyKeep = max(1, (int)($opts['weekly-keep'] ?? 4));
$jsonOutput = isset($opts['json']);
$backupsDir = $dataRoot . '/backups';
$dailyDir = $backupsDir . '/daily';
$weeklyDir = $backupsDir . '/weekly';

function retentionFail(string $message): void
{
    throw new RuntimeException($message);
}

function ensureDir(string $dir): void
{
    if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
        retentionFail('cannot create backup directory: ' . $dir);
    }
}

function isLink(string $path): bool
{
    if (is_link($path)) return true;
    $stat = @lstat($path);
    if (!is_array($stat)) return true;
    // Windows PHP reports Win32 attributes in lstat()['mode'], not POSIX type
    // bits; only FILE_ATTRIBUTE_REPARSE_POINT (0x400) is a link/junction.
    if (PHP_OS_FAMILY === 'Windows') {
        return (((int)$stat['mode']) & 0x400) !== 0;
    }
    return (((int)$stat['mode']) & 0120000) !== 0;
}

/**
 * @return list<string> absolute file paths matching the strict pattern, newest first
 */
function listContainers(string $dir, string $pattern): array
{
    if (!is_dir($dir)) return [];
    $files = [];
    foreach (scandir($dir) ?: [] as $name) {
        if ($name === '.' || $name === '..') continue;
        if (preg_match($pattern, $name) !== 1) continue;
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        if (isLink($path) || !is_file($path)) continue;
        $files[] = $name;
    }
    rsort($files, SORT_STRING);
    return array_map(static fn(string $name): string => $dir . DIRECTORY_SEPARATOR . $name, $files);
}

function containerName(string $path): string
{
    return basename(str_replace('\\', '/', $path));
}

function copyVerify(string $source, string $target): void
{
    $tmp = $target . '.tmp-' . bin2hex(random_bytes(6));
    $sourceHash = hash_file('sha256', $source);
    if (!is_string($sourceHash) || !copy($source, $tmp)) {
        @unlink($tmp);
        retentionFail('cannot copy weekly backup');
    }
    @chmod($tmp, 0640);
    $copyHash = hash_file('sha256', $tmp);
    if (!is_string($copyHash) || !hash_equals($sourceHash, $copyHash)) {
        @unlink($tmp);
        retentionFail('weekly backup copy failed SHA-256 verification');
    }
    if (!@rename($tmp, $target)) {
        @unlink($tmp);
        retentionFail('cannot publish weekly backup copy');
    }
}

$lockHandle = null;
$failure = null;
$result = [
    'ok' => true,
    'week' => date('o-\WW'),
    'promoted' => null,
    'removedDaily' => [],
    'removedWeekly' => [],
];
try {
    ensureDir($backupsDir);
    if (is_file($backupsDir . '/maintenance.flag')) {
        retentionFail('maintenance.flag exists; restore is in progress');
    }
    ensureDir($dailyDir);
    ensureDir($weeklyDir);
    $lockHandle = @fopen($backupsDir . '/maintenance.lock', 'c');
    if ($lockHandle === false) retentionFail('cannot open maintenance lock');
    if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
        retentionFail('another backup/restore is already running');
    }
    if (is_file($backupsDir . '/maintenance.flag')) {
        retentionFail('maintenance.flag exists; restore is in progress');
    }

    $daily = listContainers($dailyDir, DAILY_PATTERN);
    $weekly = listContainers($weeklyDir, WEEKLY_PATTERN);

    // Promote the newest daily container once per ISO week. Copying keeps the
    // daily file for its own 7-day window. Only a container that actually
    // belongs to the current ISO week may become this week's archive; a stale
    // daily file left by a missed run must not be relabelled.
    if ($daily !== []) {
        $week = (string)$result['week'];
        $newest = basename($daily[0]);
        $fileWeek = '';
        if (preg_match('/^Lishoufu-backup-(\d{8})-\d{6}\.lsfbak$/D', $newest, $m) === 1) {
            $date = DateTimeImmutable::createFromFormat('!Ymd', $m[1]);
            if ($date instanceof DateTimeImmutable) $fileWeek = $date->format('o-\WW');
        }
        if ($fileWeek === $week) {
            $weeklyName = 'Lishoufu-backup-week-' . $week . '.lsfbak';
            $weeklyTarget = $weeklyDir . DIRECTORY_SEPARATOR . $weeklyName;
            if (!is_file($weeklyTarget)) {
                copyVerify($daily[0], $weeklyTarget);
                $result['promoted'] = $weeklyName;
            }
        }
        $weekly = listContainers($weeklyDir, WEEKLY_PATTERN);
    }

    foreach (array_slice($daily, $dailyKeep) as $path) {
        if (!@unlink($path)) retentionFail('cannot remove daily backup: ' . containerName($path));
        $result['removedDaily'][] = containerName($path);
    }
    foreach (array_slice($weekly, $weeklyKeep) as $path) {
        if (!@unlink($path)) retentionFail('cannot remove weekly backup: ' . containerName($path));
        $result['removedWeekly'][] = containerName($path);
    }

    $result['dailyCount'] = count(listContainers($dailyDir, DAILY_PATTERN));
    $result['weeklyCount'] = count(listContainers($weeklyDir, WEEKLY_PATTERN));
    $result['dailyKeep'] = $dailyKeep;
    $result['weeklyKeep'] = $weeklyKeep;
} catch (Throwable $e) {
    $failure = str_replace(["\r", "\n"], ' ', $e->getMessage());
} finally {
    if (is_resource($lockHandle)) {
        @flock($lockHandle, LOCK_UN);
        @fclose($lockHandle);
    }
}

if ($failure !== null) {
    fwrite(STDERR, 'RETENTION_FAIL ' . $failure . PHP_EOL);
    exit(2);
}
if ($jsonOutput) {
    echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
} else {
    echo 'RETENTION_OK ' . json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
}
