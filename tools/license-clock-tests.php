<?php

declare(strict_types=1);

/**
 * OFF-04 LicenseClock + clock-sync tests.
 *
 * Requires MySQL (LICENSE_TEST_DSN), sodium and ffi (DPAPI). Run with the
 * staged PHP runtime:
 *   php.exe -c offline/staging/server/php/php.ini tools/license-clock-tests.php
 */

$root = dirname(__DIR__);
$service = $root . '/backend-interface-yii2.0.55/services/license';
foreach ([
    'LicenseFailure.php', 'LicenseCanonicalizer.php', 'LicenseIssuer.php', 'LicenseVerifier.php',
    'LicenseScope.php', 'AtomicFile.php', 'ClockKey.php', 'Dpapi.php', 'LicenseAuditService.php',
    'LicenseClock.php', 'LicenseClockSyncService.php',
] as $file) {
    require $service . '/' . $file;
}

use app\services\license\ClockKey;
use app\services\license\LicenseAuditService;
use app\services\license\LicenseClock;
use app\services\license\LicenseClockSyncService;
use app\services\license\LicenseFailure;
use app\services\license\LicenseIssuer;
use app\services\license\LicenseScope;
use app\services\license\LicenseVerifier;

$dsn = getenv('LICENSE_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306;dbname=cashreg_task_final_20261031;charset=utf8mb4';
$user = getenv('LICENSE_TEST_USER') ?: 'wsluser';
$pass = getenv('LICENSE_TEST_PASS') ?: 'wsluser';
if (!function_exists('sodium_crypto_sign_keypair') || !extension_loaded('ffi')) {
    fwrite(STDERR, "sodium and ffi are required\n");
    exit(2);
}
$pdo = new PDO($dsn, $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('CREATE TABLE IF NOT EXISTS tbl_license_clock (
  installation_id varchar(64) NOT NULL, last_trusted_utc datetime NOT NULL, max_seen_utc datetime NOT NULL,
  anomaly_count int unsigned NOT NULL DEFAULT 0, last_anomaly_at datetime DEFAULT NULL,
  last_source varchar(32) NOT NULL DEFAULT "system", state_hash char(64) NOT NULL DEFAULT "",
  updated_at datetime NOT NULL, PRIMARY KEY (installation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
$pdo->exec('CREATE TABLE IF NOT EXISTS tbl_license_clock_syncs (
  id bigint unsigned NOT NULL AUTO_INCREMENT, scope_key varchar(140) NOT NULL,
  deployment_mode varchar(16) NOT NULL, shop_code varchar(32) NOT NULL DEFAULT "",
  installation_id varchar(64) NOT NULL DEFAULT "", sequence bigint unsigned NOT NULL,
  trusted_utc datetime NOT NULL, nonce_hash char(64) NOT NULL, key_id varchar(40) NOT NULL,
  payload_json mediumtext NOT NULL, payload_hash char(64) NOT NULL, signature varchar(512) NOT NULL,
  imported_at datetime NOT NULL, created_at datetime NOT NULL, PRIMARY KEY (id),
  UNIQUE KEY uk_clock_sync_scope_sequence (scope_key,sequence),
  KEY idx_clock_sync_scope_nonce (scope_key,nonce_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
$pdo->exec('CREATE TABLE IF NOT EXISTS tbl_license_clock_sync_state (
  scope_key varchar(140) NOT NULL, last_sequence bigint unsigned NOT NULL DEFAULT 0,
  last_nonce_hash char(64) NOT NULL DEFAULT "", updated_at datetime NOT NULL,
  PRIMARY KEY (scope_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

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
        echo "FAIL {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}
function expectFailure(string $name, string $code, callable $fn): void
{
    try {
        $fn();
        check($name, false, 'no exception');
    } catch (LicenseFailure $e) {
        check($name, $e->errorCode() === $code, $e->errorCode());
    }
}

$workDir = $root . '/work/offline-off-04-2026-10-31/clock-tests';
if (!is_dir($workDir) && !mkdir($workDir, 0770, true) && !is_dir($workDir)) {
    fwrite(STDERR, "cannot create {$workDir}\n");
    exit(2);
}
$installationId = 'LSF-CLOCKTEST-' . strtoupper(bin2hex(random_bytes(6)));
$statePath = $workDir . '/clock-' . bin2hex(random_bytes(4)) . '.state';
$keyPath = $workDir . '/clock-' . bin2hex(random_bytes(4)) . '.key';
$key = ClockKey::generate();
ClockKey::storeProtected($keyPath, $key, 'clock-v1');
$loadedKey = ClockKey::load($keyPath);

$pdo->prepare('DELETE FROM tbl_license_clock WHERE installation_id=:id')->execute([':id' => $installationId]);
$scope = new LicenseScope('offline', '', $installationId);
$pdo->prepare('DELETE FROM tbl_license_clock_syncs WHERE scope_key=:scope')->execute([':scope' => $scope->key()]);
$pdo->prepare('DELETE FROM tbl_license_clock_sync_state WHERE scope_key=:scope')->execute([':scope' => $scope->key()]);

$t0 = new DateTimeImmutable('2026-10-31T12:00:00Z');
$now = $t0;
$systemNow = static function () use (&$now): DateTimeImmutable {
    return $now;
};
$clock = new LicenseClock(
    $pdo,
    $installationId,
    $statePath,
    $loadedKey,
    new LicenseAuditService($pdo),
    $systemNow
);

// 1. Fresh install bootstrap.
$s = $clock->observe();
check('时钟：首次启动建立锚点', !$s['anomaly'] && $s['effectiveNow'] === '2026-10-31T12:00:00Z', json_encode($s));
check('时钟：首次启动写入 clock.state', is_file($statePath) && $s['stateValid']);
check('时钟：首次启动写入数据库行', (int)$pdo->query("SELECT COUNT(*) FROM tbl_license_clock WHERE installation_id=" . $pdo->quote($installationId))->fetchColumn() === 1);

// 2. Normal progression.
$now = $t0->modify('+1 hour');
$s = $clock->observe();
check('时钟：正常前进推进锚点', !$s['anomaly'] && $s['effectiveNow'] === '2026-10-31T13:00:00Z', json_encode($s));

// 3. Timezone changes do not move the UTC instant.
$epoch = $now->getTimestamp();
$now = (new DateTimeImmutable('@' . $epoch))->setTimezone(new DateTimeZone('+08:00'));
$s = $clock->observe();
$east = $s['effectiveNow'];
$now = (new DateTimeImmutable('@' . $epoch))->setTimezone(new DateTimeZone('-05:00'));
$s = $clock->observe();
check('时钟：时区切换 effectiveNow 不变', $east === $s['effectiveNow'], "{$east} vs {$s['effectiveNow']}");

// 4. Rollback is latched and effectiveNow never regresses.
$now = $t0->modify('-2 hours');
$s = $clock->observe();
check('时钟：回拨进入异常', $s['anomaly'] && $s['anomalyType'] === 'rollback', json_encode($s));
check('时钟：回拨后 effectiveNow 不回退', $s['effectiveNow'] >= '2026-10-31T13:00:00Z', $s['effectiveNow']);
$rollbackCount = $s['anomalyCount'];
$s = $clock->observe();
check('时钟：重复回拨不重复计数', $s['anomalyCount'] === $rollbackCount, "{$rollbackCount} vs {$s['anomalyCount']}");

// 5. Correcting the system clock alone must not clear the restriction.
$now = $t0->modify('+2 hours');
$s = $clock->observe();
check('时钟：校正系统时间不自动清除异常', $s['anomaly'] && $s['anomalyType'] === 'rollback', json_encode($s));

// 6. Vendor clock-sync clears the latch and advances anchors.
$keypair = sodium_crypto_sign_keypair();
$private = base64_encode(sodium_crypto_sign_secretkey($keypair));
$public = base64_encode(sodium_crypto_sign_publickey($keypair));
$verifier = new LicenseVerifier(['clock-sync-test' => $public]);
$syncService = new LicenseClockSyncService(
    $pdo,
    $verifier,
    $clock,
    new LicenseAuditService($pdo)
);
$syncPayload = [
    'documentType' => 'clock-sync',
    'deploymentMode' => 'offline',
    'installationId' => $installationId,
    'sequence' => 1,
    'nonce' => bin2hex(random_bytes(12)),
    'trustedUtc' => '2026-10-31T14:00:00Z',
    'issuedAt' => '2026-10-31T14:00:00Z',
];
$syncEnvelope = LicenseIssuer::sign($syncPayload, 'clock-sync-test', $private);
$sync = $syncService->import($syncEnvelope, $scope);
check('时钟：clock-sync 导入推进锚点', !$sync['idempotent'] && $sync['sequence'] === 1);
$s = $clock->observe();
check('时钟：clock-sync 后恢复业务', !$s['anomaly'], json_encode($s));
check('时钟：clock-sync 后 effectiveNow 采用可信时间', $s['effectiveNow'] === '2026-10-31T14:00:00Z', $s['effectiveNow']);
check('时钟：异常计数保留', $s['anomalyCount'] === $rollbackCount, "{$rollbackCount} vs {$s['anomalyCount']}");
$again = $syncService->import($syncEnvelope, $scope);
check('时钟：clock-sync 重放幂等', $again['idempotent'] === true);
$stalePayload = $syncPayload;
$stalePayload['nonce'] = bin2hex(random_bytes(12));
$stalePayload['trustedUtc'] = '2026-10-31T13:30:00Z';
expectFailure(
    '时钟：旧 sequence clock-sync 拒绝',
    'E_CLOCK_SYNC_SEQUENCE_STALE',
    static function () use ($syncService, $scope, $stalePayload, $private): void {
        $syncService->import(LicenseIssuer::sign($stalePayload, 'clock-sync-test', $private), $scope);
    }
);

// 7. Future jump: never evaluate with the untrusted future time.
$now = $t0->modify('+5 days');
$s = $clock->observe();
check('时钟：未来 +24h 进入异常', $s['anomaly'] && $s['anomalyType'] === 'future', json_encode($s));
check('时钟：未来时间不用于评估', $s['effectiveNow'] <= '2026-10-31T14:00:00Z', $s['effectiveNow']);
$futureCount = $s['anomalyCount'];

// 8. clock-sync seq 2 with a corrected system time restores business.
$now = $t0->modify('+3 hours');
$syncPayload2 = $syncPayload;
$syncPayload2['sequence'] = 2;
$syncPayload2['nonce'] = bin2hex(random_bytes(12));
$syncPayload2['trustedUtc'] = '2026-10-31T15:00:00Z';
$syncPayload2['issuedAt'] = '2026-10-31T15:00:00Z';
$syncService->import(LicenseIssuer::sign($syncPayload2, 'clock-sync-test', $private), $scope);
$s = $clock->observe();
check('时钟：未来异常 clock-sync 恢复', !$s['anomaly'] && $s['effectiveNow'] === '2026-10-31T15:00:00Z', json_encode($s));

// 9. Tampered clock.state -> anomaly; repair keeps the latch until sync.
$state = json_decode((string)file_get_contents($statePath), true);
$state['lastTrustedUtc'] = '2026-11-01T00:00:00Z';
file_put_contents($statePath, json_encode($state, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
$s = $clock->observe();
check('时钟：HMAC 篡改进入异常', $s['anomaly'] && $s['anomalyType'] === 'state-invalid', json_encode($s));
$tamperCount = $s['anomalyCount'];
$s = $clock->observe();
check('时钟：篡改状态修复后仍保持异常', $s['anomaly'] && $s['stateValid'], json_encode($s));
check('时钟：篡改异常不重复计数', $s['anomalyCount'] === $tamperCount, "{$tamperCount} vs {$s['anomalyCount']}");
$syncPayload3 = $syncPayload;
$syncPayload3['sequence'] = 3;
$syncPayload3['nonce'] = bin2hex(random_bytes(12));
$syncPayload3['trustedUtc'] = '2026-10-31T15:30:00Z';
$syncPayload3['issuedAt'] = '2026-10-31T15:30:00Z';
$now = $t0->modify('+3 hours 30 minutes');
$syncService->import(LicenseIssuer::sign($syncPayload3, 'clock-sync-test', $private), $scope);
$s = $clock->observe();
check('时钟：clock-sync 清除 HMAC 异常', !$s['anomaly'], json_encode($s));

// 10. Damaged key fails closed on a separate installation.
$brokenId = $installationId . '-KEY';
$pdo->prepare('DELETE FROM tbl_license_clock WHERE installation_id=:id')->execute([':id' => $brokenId]);
$broken = new LicenseClock($pdo, $brokenId, $statePath, ['key' => '', 'keyId' => ''], null, $systemNow);
$s = $broken->observe();
check('时钟：密钥损坏 fail-closed', $s['anomaly'] && $s['anomalyType'] === 'key-invalid', json_encode($s));

// 11. DB anchor higher than state wins.
$dbId = $installationId . '-DB';
$dbState = $workDir . '/clock-db.state';
$pdo->prepare('DELETE FROM tbl_license_clock WHERE installation_id=:id')->execute([':id' => $dbId]);
$now = new DateTimeImmutable('2026-10-31T18:00:00Z');
$dbClock = new LicenseClock($pdo, $dbId, $dbState, $loadedKey, null, $systemNow);
$dbClock->observe();
$pdo->prepare('UPDATE tbl_license_clock SET last_trusted_utc=:a,max_seen_utc=:m WHERE installation_id=:id')
    ->execute([':a' => '2026-10-31 18:00:00', ':m' => '2026-10-31 18:00:00', ':id' => $dbId]);
$s = $dbClock->observe();
check('时钟：数据库锚点高于 state 时取最大值', $s['effectiveNow'] === '2026-10-31T18:00:00Z', $s['effectiveNow']);

// Cleanup test rows/files (state/key files are test-only).
$pdo->prepare('DELETE FROM tbl_license_clock WHERE installation_id IN (:a,:b,:c)')
    ->execute([':a' => $installationId, ':b' => $brokenId, ':c' => $dbId]);
$pdo->prepare('DELETE FROM tbl_license_clock_syncs WHERE scope_key=:scope')
    ->execute([':scope' => $scope->key()]);
$pdo->prepare('DELETE FROM tbl_license_clock_sync_state WHERE scope_key=:scope')
    ->execute([':scope' => $scope->key()]);
@unlink($statePath);
@unlink($keyPath);
@unlink($dbState);

echo "\n===== LICENSE CLOCK PASS={$passCount} FAIL={$failCount} =====\n";
exit($failCount === 0 ? 0 : 1);
