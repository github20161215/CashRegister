<?php

declare(strict_types=1);

/**
 * OFF-04 license status / A5 export matrix tests (offline).
 *
 * Requires MySQL (LICENSE_TEST_DSN), sodium and ffi.
 * Run with: php.exe -c offline/staging/server/php/php.ini tools/license-status-tests.php
 */

$root = dirname(__DIR__);
$service = $root . '/backend-interface-yii2.0.55/services/license';
foreach ([
    'LicenseFailure.php', 'LicenseCanonicalizer.php', 'LicenseIssuer.php', 'LicenseVerifier.php',
    'FeatureCatalog.php', 'DeviceFingerprintVerifier.php', 'LicensePayloadValidator.php',
    'EntitlementProjector.php', 'LicenseScope.php', 'LicenseProviderInterface.php',
    'LicenseAuditService.php', 'LicenseImporter.php', 'DeviceRegistryService.php',
    'DeviceSeatService.php', 'LicenseRevocationService.php', 'DatabaseLicenseProvider.php',
    'LicenseRoutePolicy.php', 'LicenseGate.php', 'AtomicFile.php', 'ClockKey.php', 'Dpapi.php',
    'LicenseClock.php', 'LicenseClockSyncService.php',
] as $file) {
    require $service . '/' . $file;
}

use app\services\license\ClockKey;
use app\services\license\DatabaseLicenseProvider;
use app\services\license\DeviceFingerprintVerifier;
use app\services\license\DeviceSeatService;
use app\services\license\FeatureCatalog;
use app\services\license\LicenseAuditService;
use app\services\license\LicenseClock;
use app\services\license\LicenseClockSyncService;
use app\services\license\LicenseFailure;
use app\services\license\LicenseGate;
use app\services\license\LicenseImporter;
use app\services\license\LicenseIssuer;
use app\services\license\LicensePayloadValidator;
use app\services\license\LicenseRevocationService;
use app\services\license\LicenseRoutePolicy;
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

$catalog = new FeatureCatalog($root . '/shared/license/license-features-v1.json');
$policy = new LicenseRoutePolicy($root . '/shared/license/route-catalog-v1.json');
$validator = new LicensePayloadValidator();
$fingerprints = new DeviceFingerprintVerifier();
$keypair = sodium_crypto_sign_keypair();
$public = base64_encode(sodium_crypto_sign_publickey($keypair));
$private = base64_encode(sodium_crypto_sign_secretkey($keypair));
$verifier = new LicenseVerifier(['status-test' => $public]);

$workDir = $root . '/work/offline-off-04-2026-10-31/status-tests';
if (!is_dir($workDir) && !mkdir($workDir, 0770, true) && !is_dir($workDir)) {
    fwrite(STDERR, "cannot create {$workDir}\n");
    exit(2);
}

$now = new DateTimeImmutable('2026-10-31T12:00:00Z');
$systemNow = static function () use (&$now): DateTimeImmutable {
    return $now;
};
$componentsA = [
    'machineGuid' => hash('sha256', 'status-machine'),
    'systemVolume' => hash('sha256', 'status-volume'),
    'baseboardUuid' => hash('sha256', 'status-board'),
];
$componentsB = [
    'machineGuid' => hash('sha256', 'other-machine'),
    'systemVolume' => hash('sha256', 'other-volume'),
    'baseboardUuid' => hash('sha256', 'other-board'),
];

$created = [];
function makeContext(string $suffix): array
{
    global $pdo, $workDir, $now, $systemNow, $created, $catalog, $verifier, $validator, $fingerprints, $componentsA;
    $id = 'LSF-STATUSTEST-' . strtoupper(bin2hex(random_bytes(6))) . '-' . $suffix;
    $key = ClockKey::generate();
    $keyPath = $workDir . '/key-' . $id . '.json';
    ClockKey::storeProtected($keyPath, $key, 'clock-v1');
    $loaded = ClockKey::load($keyPath);
    $statePath = $workDir . '/state-' . $id . '.json';
    @unlink($statePath);
    $pdo->prepare('DELETE FROM tbl_license_clock WHERE installation_id=:id')->execute([':id' => $id]);
    $pdo->prepare('DELETE FROM tbl_license_entitlements WHERE license_id IN (
        SELECT id FROM tbl_licenses WHERE installation_id=:id)')->execute([':id' => $id]);
    $pdo->prepare('DELETE FROM tbl_licenses WHERE installation_id=:id')->execute([':id' => $id]);
    $scope = new LicenseScope('offline', '', $id);
    $clock = new LicenseClock($pdo, $id, $statePath, $loaded, new LicenseAuditService($pdo), $systemNow);
    $scopeKey = $scope->key();
    foreach (['tbl_license_clock_syncs', 'tbl_license_clock_sync_state', 'tbl_license_revocations', 'tbl_license_revocation_state'] as $table) {
        $col = str_contains($table, 'revocation') ? 'scope_key' : 'scope_key';
        $pdo->prepare("DELETE FROM {$table} WHERE {$col}=:s")->execute([':s' => $scopeKey]);
    }
    $audit = new LicenseAuditService($pdo);
    $seats = new DeviceSeatService($pdo, $audit);
    $revocations = new LicenseRevocationService($pdo, $verifier, $audit, $clock);
    $importer = new LicenseImporter($pdo, $verifier, $validator, $catalog, $fingerprints, $clock);
    $provider = new DatabaseLicenseProvider(
        $pdo, $catalog, $verifier, $validator, $seats, null, $revocations,
        $clock, $componentsA, $fingerprints
    );
    $sync = new LicenseClockSyncService($pdo, $verifier, $clock, $audit);
    $created[] = ['id' => $id, 'scopeKey' => $scopeKey, 'keyPath' => $keyPath, 'statePath' => $statePath];
    return [$id, $scope, $clock, $importer, $provider, $revocations, $sync];
}

// ---- trial: active -> expired via clock anchors -> base/entitlements -> revoked
[$trialId, $trialScope, $trialClock, $trialImporter, $trialProvider, $trialRevocations, $trialSync]
    = makeContext('TRIAL');
$trialNo = 'STATUS-TRIAL-001';
$trialPayload = [
    'licenseNo' => $trialNo,
    'deploymentMode' => 'offline',
    'installationId' => $trialId,
    'customerName' => 'Status Trial',
    'status' => 'active',
    'sequence' => 1,
    'issuedAt' => '2026-10-31T12:00:00Z',
    'catalogVersion' => 1,
    'software' => ['licenseType' => 'trial', 'upgradeMode' => 'lifetime'],
    'hardwareFingerprint' => ['version' => 1, 'matchMin' => 2, 'components' => $componentsA],
    'entitlements' => [
        ['code' => 'base.trial', 'billingMode' => 'trial', 'quantity' => 1,
            'validFrom' => '2026-10-30T12:00:00Z', 'validUntil' => '2026-11-07T12:00:00Z', 'status' => 'active'],
        ['code' => 'scan_order', 'billingMode' => 'annual_subscription', 'quantity' => 1,
            'validFrom' => '2026-10-30T12:00:00Z', 'validUntil' => '2026-11-07T12:00:00Z', 'status' => 'active'],
        ['code' => 'tablet_seat', 'billingMode' => 'perpetual_device', 'quantity' => 1,
            'validFrom' => '2026-10-30T12:00:00Z', 'validUntil' => null, 'status' => 'active'],
        ['code' => 'kds_seat', 'billingMode' => 'perpetual_device', 'quantity' => 1,
            'validFrom' => '2026-10-30T12:00:00Z', 'validUntil' => null, 'status' => 'active'],
    ],
];
$trialImporter->import(LicenseIssuer::sign($trialPayload, 'status-test', $private), $trialScope, $componentsA);
$snapshot = $trialProvider->getSnapshot($trialScope);
check('状态：trial 导入后 active', $snapshot['status'] === 'active', json_encode($snapshot['status']));
check('状态：trial base 权益可评估', $snapshot['entitlements']['base.trial']['status'] === 'active');
check('状态：trial observations 记录', (int)$pdo->query(
    'SELECT COUNT(*) FROM tbl_license_trial_observations WHERE installation_id=' . $pdo->quote($trialId)
)->fetchColumn() === 1);
$trialProvider->checkFeature($trialScope, 'cashier.basic');
check('状态：trial 业务功能放行', true);

$now = new DateTimeImmutable('2026-11-08T12:00:00Z');
$syncPayload = [
    'documentType' => 'clock-sync', 'deploymentMode' => 'offline', 'installationId' => $trialId,
    'sequence' => 1, 'nonce' => bin2hex(random_bytes(12)),
    'trustedUtc' => '2026-11-08T12:00:00Z', 'issuedAt' => '2026-11-08T12:00:00Z',
];
$trialSync->import(LicenseIssuer::sign($syncPayload, 'status-test', $private), $trialScope);
$snapshot = $trialProvider->getSnapshot($trialScope);
check('状态：锚点推进后 trial 过期', $snapshot['status'] === 'expired', json_encode($snapshot['status']));
expectFailure('状态：过期业务拒绝', 'E_LICENSE_EXPIRED', static function () use ($trialProvider, $trialScope): void {
    $trialProvider->checkFeature($trialScope, 'cashier.basic');
});
$route = (new LicenseGate($policy, $trialProvider, null))->authorize('reportexport', 'cashier', $trialScope);
check('状态：过期后只读导出放行', $route['kind'] === 'exportReadOnly');

$baseNo = 'STATUS-BASE-001';
$basePayload = [
    'licenseNo' => $baseNo,
    'deploymentMode' => 'offline',
    'installationId' => $trialId,
    'customerName' => 'Status Base',
    'status' => 'active',
    'sequence' => 2,
    'issuedAt' => '2026-11-08T12:00:00Z',
    'catalogVersion' => 1,
    'software' => ['licenseType' => 'lifetime', 'upgradeMode' => 'lifetime'],
    'hardwareFingerprint' => ['version' => 1, 'matchMin' => 2, 'components' => $componentsA],
    'entitlements' => [
        ['code' => 'base.lifetime', 'billingMode' => 'perpetual', 'quantity' => 1,
            'validFrom' => '2026-11-08T12:00:00Z', 'validUntil' => null, 'status' => 'active'],
        ['code' => 'scan_order', 'billingMode' => 'annual_subscription', 'quantity' => 1,
            'validFrom' => '2026-11-08T12:00:00Z', 'validUntil' => '2027-11-08T12:00:00Z', 'status' => 'active'],
        ['code' => 'tablet_seat', 'billingMode' => 'perpetual_device', 'quantity' => 1,
            'validFrom' => '2026-11-08T12:00:00Z', 'validUntil' => null, 'status' => 'active'],
        ['code' => 'kds_seat', 'billingMode' => 'perpetual_device', 'quantity' => 1,
            'validFrom' => '2026-11-08T12:00:00Z', 'validUntil' => null, 'status' => 'active'],
    ],
];
$trialImporter->import(LicenseIssuer::sign($basePayload, 'status-test', $private), $trialScope, $componentsA);
$snapshot = $trialProvider->getSnapshot($trialScope);
check('状态：base + entitlement 导入后 active', $snapshot['status'] === 'active', json_encode($snapshot['status']));
$trialProvider->checkFeature($trialScope, 'scan_order.shop');
check('状态：base + scan_order 放行', true);

$revocationPayload = [
    'documentType' => 'revocation', 'deploymentMode' => 'offline', 'installationId' => $trialId,
    'sequence' => 1, 'nonce' => bin2hex(random_bytes(12)),
    'revokedAt' => '2026-11-08T12:00:00Z', 'licenses' => [$trialNo, $baseNo],
];
$trialRevocations->import(LicenseIssuer::sign($revocationPayload, 'status-test', $private), $trialScope);
$snapshot = $trialProvider->getSnapshot($trialScope);
check('状态：吊销后 revoked', $snapshot['status'] === 'revoked', json_encode($snapshot['status']));
expectFailure('状态：吊销业务拒绝', 'E_LICENSE_REVOKED', static function () use ($trialProvider, $trialScope): void {
    $trialProvider->checkFeature($trialScope, 'cashier.basic');
});
(new LicenseGate($policy, $trialProvider, null))->authorize('reportexport', 'cashier', $trialScope);
check('状态：吊销后只读导出放行', true);

// ---- clock anomaly
[$clockId, $clockScope, $clock, $clockImporter, $clockProvider] = makeContext('CLOCK');
$clockPayload = $basePayload;
$clockPayload['licenseNo'] = 'STATUS-CLOCK-001';
$clockPayload['installationId'] = $clockId;
$clockPayload['sequence'] = 1;
$clockPayload['issuedAt'] = '2026-11-08T12:00:00Z';
$clockImporter->import(LicenseIssuer::sign($clockPayload, 'status-test', $private), $clockScope, $componentsA);
$now = new DateTimeImmutable('2026-10-31T12:00:00Z'); // rollback vs max_seen 2026-11-08
$snapshot = $clockProvider->getSnapshot($clockScope);
check('状态：时间回拨 clock_anomaly', $snapshot['status'] === 'clock_anomaly', json_encode($snapshot['status']));
expectFailure('状态：时钟异常业务拒绝', 'E_LICENSE_CLOCK_ANOMALY', static function () use ($clockProvider, $clockScope): void {
    $clockProvider->checkFeature($clockScope, 'cashier.basic');
});
(new LicenseGate($policy, $clockProvider, null))->authorize('stock-export', 'cashier', $clockScope);
check('状态：时钟异常只读导出放行', true);

// ---- fingerprint mismatch
[$fpId, $fpScope, $fpClock, $fpImporter, $fpProvider] = makeContext('FP');
$fpPayload = $basePayload;
$fpPayload['licenseNo'] = 'STATUS-FP-001';
$fpPayload['installationId'] = $fpId;
$fpPayload['sequence'] = 1;
$fpPayload['hardwareFingerprint']['components'] = $componentsA;
$now = new DateTimeImmutable('2026-11-08T12:00:00Z');
$fpImporter->import(LicenseIssuer::sign($fpPayload, 'status-test', $private), $fpScope, $componentsA);
$fpAudit = new LicenseAuditService($pdo);
$fpProvider2 = new DatabaseLicenseProvider(
    $pdo, $catalog, $verifier, $validator, new DeviceSeatService($pdo, $fpAudit),
    null, new LicenseRevocationService($pdo, $verifier, $fpAudit, $fpClock),
    $fpClock, $componentsB, $fingerprints
);
$snapshot = $fpProvider2->getSnapshot($fpScope);
check('状态：指纹不匹配 fingerprint_mismatch', $snapshot['status'] === 'fingerprint_mismatch', json_encode($snapshot['status']));
expectFailure('状态：指纹不匹配业务拒绝', 'E_LICENSE_FINGERPRINT_MISMATCH', static function () use ($fpProvider2, $fpScope): void {
    $fpProvider2->checkFeature($fpScope, 'cashier.basic');
});
expectFailure(
    '状态：指纹异常只读导出拒绝',
    'E_LICENSE_FINGERPRINT_MISMATCH',
    static function () use ($policy, $fpProvider2, $fpScope): void {
        (new LicenseGate($policy, $fpProvider2, null))->authorize('pos-order-export', 'cashier', $fpScope);
    }
);

// ---- suspended license: business and export both rejected
[$suspId, $suspScope, $suspClock, $suspImporter, $suspProvider] = makeContext('SUSP');
$suspPayload = $basePayload;
$suspPayload['licenseNo'] = 'STATUS-SUSP-001';
$suspPayload['installationId'] = $suspId;
$suspPayload['sequence'] = 1;
$suspPayload['status'] = 'suspended';
$now = new DateTimeImmutable('2026-11-08T12:00:00Z');
$suspImporter->import(LicenseIssuer::sign($suspPayload, 'status-test', $private), $suspScope, $componentsA);
$snapshot = $suspProvider->getSnapshot($suspScope);
check('状态：suspended 导入后 suspended', $snapshot['status'] === 'suspended', json_encode($snapshot['status']));
expectFailure('状态：suspended 业务拒绝', 'E_LICENSE_SUSPENDED', static function () use ($suspProvider, $suspScope): void {
    $suspProvider->checkFeature($suspScope, 'cashier.basic');
});
expectFailure('状态：suspended 只读导出拒绝', 'E_LICENSE_SUSPENDED', static function () use ($policy, $suspProvider, $suspScope): void {
    (new LicenseGate($policy, $suspProvider, null))->authorize('reportexport', 'cashier', $suspScope);
});

// ---- no license
[$noneId, $noneScope, $noneClock, $noneImporter, $noneProvider] = makeContext('NONE');
$snapshot = $noneProvider->getSnapshot($noneScope);
check('状态：无证 not_activated', $snapshot['status'] === 'not_activated', json_encode($snapshot['status']));
expectFailure('状态：无证业务拒绝', 'E_LICENSE_NOT_ACTIVATED', static function () use ($noneProvider, $noneScope): void {
    $noneProvider->checkFeature($noneScope, 'cashier.basic');
});
expectFailure('状态：无证只读导出也拒绝', 'E_LICENSE_NOT_ACTIVATED', static function () use ($policy, $noneProvider, $noneScope): void {
    (new LicenseGate($policy, $noneProvider, null))->authorize('reportexport', 'cashier', $noneScope);
});

// ---- route policy
check('路由：exportReadOnly 分类', $policy->classify('reportexport', 'cashier')['kind'] === 'exportReadOnly');
check('路由：stock-export 分类', $policy->classify('stock-export', 'cashier')['kind'] === 'exportReadOnly');
check('路由：pos-order-export 分类', $policy->classify('pos-order-export', 'cashier')['kind'] === 'exportReadOnly');

// Cleanup.
foreach ($created as $item) {
    $pdo->prepare('DELETE FROM tbl_license_entitlements WHERE license_id IN (
        SELECT id FROM tbl_licenses WHERE installation_id=:id)')->execute([':id' => $item['id']]);
    $pdo->prepare('DELETE FROM tbl_licenses WHERE installation_id=:id')->execute([':id' => $item['id']]);
    $pdo->prepare('DELETE FROM tbl_license_clock WHERE installation_id=:id')->execute([':id' => $item['id']]);
    $pdo->prepare('DELETE FROM tbl_license_clock_syncs WHERE scope_key=:s')->execute([':s' => $item['scopeKey']]);
    $pdo->prepare('DELETE FROM tbl_license_clock_sync_state WHERE scope_key=:s')->execute([':s' => $item['scopeKey']]);
    $pdo->prepare('DELETE FROM tbl_license_revocations WHERE scope_key=:s')->execute([':s' => $item['scopeKey']]);
    $pdo->prepare('DELETE FROM tbl_license_revocation_state WHERE scope_key=:s')->execute([':s' => $item['scopeKey']]);
    $pdo->prepare('DELETE FROM tbl_license_trial_observations WHERE installation_id=:id')->execute([':id' => $item['id']]);
    @unlink($item['keyPath']);
    @unlink($item['statePath']);
}

echo "\n===== LICENSE STATUS PASS={$passCount} FAIL={$failCount} =====\n";
exit($failCount === 0 ? 0 : 1);
