<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$service = $root . '/backend-interface-yii2.0.55/services/license';

require $service . '/LicenseFailure.php';
require $service . '/LicenseCanonicalizer.php';
require $service . '/LicenseIssuer.php';
require $service . '/LicenseVerifier.php';
require $service . '/FeatureCatalog.php';
require $service . '/DeviceFingerprintVerifier.php';
require $service . '/LicensePayloadValidator.php';
require $service . '/EntitlementProjector.php';
require $service . '/LicenseScope.php';
require $service . '/LicenseProviderInterface.php';
require $service . '/LicenseAuditService.php';
require $service . '/LicenseImporter.php';
require $service . '/DeviceRegistryService.php';
require $service . '/DeviceSeatService.php';
require $service . '/DatabaseLicenseProvider.php';

use app\services\license\DatabaseLicenseProvider;
use app\services\license\DeviceFingerprintVerifier;
use app\services\license\DeviceSeatService;
use app\services\license\FeatureCatalog;
use app\services\license\LicenseAuditService;
use app\services\license\LicenseFailure;
use app\services\license\LicenseImporter;
use app\services\license\LicenseIssuer;
use app\services\license\LicensePayloadValidator;
use app\services\license\LicenseScope;
use app\services\license\LicenseVerifier;

$dsn = getenv('LICENSE_TEST_DSN') ?: '';
$user = getenv('LICENSE_TEST_USER') ?: '';
$pass = getenv('LICENSE_TEST_PASS') ?: '';
if ($dsn === '') {
    fwrite(STDERR, "LICENSE_TEST_DSN is required\n");
    exit(2);
}
if (!function_exists('sodium_crypto_sign_keypair')) {
    fwrite(STDERR, "sodium extension is required\n");
    exit(2);
}

$pdo = new PDO($dsn, $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('DELETE FROM tbl_h5_sessions');
$pdo->exec('DELETE FROM tbl_table_qr_tokens');
$pdo->exec('DELETE FROM tbl_license_device_assignments');
$pdo->exec('DELETE FROM tbl_license_entitlements');
$pdo->exec('DELETE FROM tbl_license_audits');
$pdo->exec('DELETE FROM tbl_licenses');
$pdo->exec('DELETE FROM tbl_registered_devices');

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
$fingerprints = new DeviceFingerprintVerifier();
$validator = new LicensePayloadValidator();
$keypair = sodium_crypto_sign_keypair();
$public = base64_encode(sodium_crypto_sign_publickey($keypair));
$private = base64_encode(sodium_crypto_sign_secretkey($keypair));
$verifier = new LicenseVerifier(['db-test-key' => $public]);
$imports = new LicenseImporter($pdo, $verifier, $validator, $catalog, $fingerprints);
$scope = new LicenseScope('offline', '', 'INST-DB-TEST');
$components = [
    'machineGuid' => hash('sha256', 'machine-guid'),
    'systemVolume' => hash('sha256', 'volume'),
    'baseboardUuid' => hash('sha256', 'board'),
];

$payload = [
    'licenseNo' => 'DB-TEST-001',
    'deploymentMode' => 'offline',
    'shopCode' => '',
    'installationId' => 'INST-DB-TEST',
    'hardwareFingerprint' => [
        'version' => 1,
        'matchMin' => 2,
        'components' => $components,
    ],
    'status' => 'active',
    'sequence' => 1,
    'issuedAt' => '2026-10-28T16:00:00+08:00',
    'catalogVersion' => 1,
    'software' => ['licenseType' => 'lifetime', 'upgradeMode' => 'lifetime'],
    'entitlements' => [
        ['code' => 'base.lifetime', 'billingMode' => 'perpetual', 'quantity' => 1,
            'validFrom' => '2026-10-28', 'validUntil' => null, 'status' => 'active'],
        ['code' => 'tablet_seat', 'billingMode' => 'perpetual_device', 'quantity' => 1,
            'validFrom' => '2026-10-28', 'validUntil' => null, 'status' => 'active'],
        ['code' => 'kds_seat', 'billingMode' => 'perpetual_device', 'quantity' => 1,
            'validFrom' => '2026-10-28', 'validUntil' => null, 'status' => 'active'],
    ],
];
$envelope = LicenseIssuer::sign($payload, 'db-test-key', $private);
$imported = $imports->import($envelope, $scope, $components);
check('导入：离线终身许可证', $imported['licenseId'] > 0);
$again = $imports->import($envelope, $scope, $components);
check('导入：相同 sequence 幂等', $again['idempotent'] === true && $again['licenseId'] === $imported['licenseId']);

$audit = new LicenseAuditService($pdo);
$seats = new DeviceSeatService($pdo, $audit);
$tablet1 = [
    'shopCode' => 'S-DB', 'deviceType' => 'tablet', 'deviceCode' => 'TAB-1',
    'deviceName' => '平板1', 'fingerprintHash' => hash('sha256', 'tab-1'),
];
$first = $seats->enroll($scope, 'tablet_seat', $tablet1);
check('点位：首台平板占用', $first['status'] === 'active');
$duplicate = $seats->enroll($scope, 'tablet_seat', $tablet1);
check('点位：同一平板幂等', (int)$duplicate['id'] === (int)$first['id']);
expectFailure('点位：第二台超限', 'E_LICENSE_SEAT_EXCEEDED', static function () use ($seats, $scope): void {
    $seats->enroll($scope, 'tablet_seat', [
        'shopCode' => 'S-DB', 'deviceType' => 'tablet', 'deviceCode' => 'TAB-2',
        'deviceName' => '平板2', 'fingerprintHash' => hash('sha256', 'tab-2'),
    ]);
});
$seats->release($scope, (int)$first['id'], 'tester');
$replacement = $seats->enroll($scope, 'tablet_seat', [
    'shopCode' => 'S-DB', 'deviceType' => 'tablet', 'deviceCode' => 'TAB-2',
    'deviceName' => '平板2', 'fingerprintHash' => hash('sha256', 'tab-2'),
]);
check('点位：释放后可重新占用', $replacement['status'] === 'active');

$provider = new DatabaseLicenseProvider($pdo, $catalog, $verifier, $validator, $seats);
$provider->checkFeature($scope, 'tablet.basic');
check('Provider：基础 + 永久点位放行', true);
$provider->checkFeature($scope, 'i18n.all');
check('Provider：内置语言包放行', true);
expectFailure('Provider：未购买扫码点餐拒绝', 'E_LICENSE_FEATURE_DENIED', static function () use ($provider, $scope): void {
    $provider->checkFeature($scope, 'scan_order.shop');
});

$kdsOne = $seats->enroll($scope, 'kds_seat', [
    'shopCode' => 'S-DB', 'deviceType' => 'kds', 'deviceCode' => 'KDS-1',
    'deviceName' => 'KDS 1', 'fingerprintHash' => hash('sha256', 'kds-1'),
]);
check('点位：首台 KDS 占用', $kdsOne['status'] === 'active');
$renewPayload = $payload;
$renewPayload['sequence'] = 2;
$imports->import(LicenseIssuer::sign($renewPayload, 'db-test-key', $private), $scope, $components);
expectFailure('点位：续费后仍按历史设备累计配额', 'E_LICENSE_SEAT_EXCEEDED', static function () use (
    $seats, $scope
): void {
    $seats->enroll($scope, 'kds_seat', [
        'shopCode' => 'S-DB', 'deviceType' => 'kds', 'deviceCode' => 'KDS-2',
        'deviceName' => 'KDS 2', 'fingerprintHash' => hash('sha256', 'kds-2'),
    ]);
});

$cloudScopeA = new LicenseScope('cloud', 'S-A', '');
$cloudScopeB = new LicenseScope('cloud', 'S-B', '');
$cloudPayload = $payload;
$cloudPayload['licenseNo'] = 'CLOUD-SCOPE-001';
$cloudPayload['deploymentMode'] = 'cloud';
$cloudPayload['shopCode'] = 'S-A';
$cloudPayload['installationId'] = '';
$imports->import(LicenseIssuer::sign($cloudPayload, 'db-test-key', $private), $cloudScopeA, $components);
$cloudAssignment = $seats->enroll($cloudScopeA, 'tablet_seat', [
    'shopCode' => 'S-A', 'deviceType' => 'tablet', 'deviceCode' => 'CLOUD-TAB-A',
    'deviceName' => 'Cloud A', 'fingerprintHash' => hash('sha256', 'cloud-a'),
]);
expectFailure('点位：不能为其他门店注册设备', 'E_LICENSE_SCOPE_SHOP', static function () use (
    $seats, $cloudScopeA
): void {
    $seats->enroll($cloudScopeA, 'tablet_seat', [
        'shopCode' => 'S-B', 'deviceType' => 'tablet', 'deviceCode' => 'CROSS-TAB-B',
        'deviceName' => 'Cross B', 'fingerprintHash' => hash('sha256', 'cross-b'),
    ]);
});

$cloudPayloadB = $cloudPayload;
$cloudPayloadB['shopCode'] = 'S-B';
$imports->import(LicenseIssuer::sign($cloudPayloadB, 'db-test-key', $private), $cloudScopeB, $components);
$cloudAssignmentB = $seats->enroll($cloudScopeB, 'tablet_seat', [
    'shopCode' => 'S-B', 'deviceType' => 'tablet', 'deviceCode' => 'CLOUD-TAB-B',
    'deviceName' => 'Cloud B', 'fingerprintHash' => hash('sha256', 'cloud-b'),
]);
expectFailure('点位：不能释放其他门店 assignment', 'E_LICENSE_SEAT_NOT_FOUND', static function () use (
    $seats, $cloudScopeA, $cloudAssignmentB
): void {
    $seats->release($cloudScopeA, (int)$cloudAssignmentB['id'], 'cross-shop');
});
$seats->release($cloudScopeA, (int)$cloudAssignment['id'], 'scope-owner');
check('点位：本店可以释放本店 assignment', true);

$gracePayload = $cloudPayload;
$gracePayload['licenseNo'] = 'GRACE-SCOPE-001';
$gracePayload['shopCode'] = 'S-GRACE';
$gracePayload['graceDays'] = 7;
$gracePayload['entitlements'][0]['validUntil'] = date('Y-m-d H:i:s', time() - 86400);
$gracePayload['entitlements'][] = [
    'code' => 'scan_order', 'billingMode' => 'annual_subscription', 'quantity' => 1,
    'validFrom' => date('Y-m-d', time() - 30 * 86400),
    'validUntil' => date('Y-m-d H:i:s', time() - 86400),
    'status' => 'active',
];
$graceScope = new LicenseScope('cloud', 'S-GRACE', '');
$imports->import(LicenseIssuer::sign($gracePayload, 'db-test-key', $private), $graceScope, $components);
$graceSnapshot = $provider->getSnapshot($graceScope);
check(
    'Provider：许可证到期后进入宽限期',
    $graceSnapshot['entitlements']['base.lifetime']['status'] === 'grace'
        && $graceSnapshot['entitlements']['scan_order']['status'] === 'grace'
);
$provider->checkFeature($graceScope, 'scan_order.shop');
check('Provider：宽限期内功能可用', true);

$offlineShopPayload = $payload;
$offlineShopPayload['licenseNo'] = 'OFFLINE-SHOP-001';
$offlineShopPayload['shopCode'] = 'S-OFFLINE';
$offlineShopPayload['installationId'] = 'INST-OFFLINE';
$offlineShopScope = new LicenseScope('offline', '', 'INST-OFFLINE');
$imports->import(
    LicenseIssuer::sign($offlineShopPayload, 'db-test-key', $private),
    $offlineShopScope,
    $components
);
$offlineDevice = $seats->enroll($offlineShopScope, 'tablet_seat', [
    'deviceType' => 'tablet', 'deviceCode' => 'OFFLINE-TAB',
    'deviceName' => '离线平板', 'fingerprintHash' => hash('sha256', 'offline-tab'),
]);
check('点位：离线设备可从许可证补全门店', $offlineDevice['status'] === 'active');

$expiredPayload = $gracePayload;
$expiredPayload['licenseNo'] = 'GRACE-EXPIRED-001';
$expiredPayload['shopCode'] = 'S-EXPIRED';
$expiredPayload['graceDays'] = 7;
$expiredUntil = date('Y-m-d H:i:s', time() - 10 * 86400);
$expiredPayload['entitlements'][0]['validUntil'] = $expiredUntil;
$expiredPayload['entitlements'][1]['validUntil'] = $expiredUntil;
$expiredScope = new LicenseScope('cloud', 'S-EXPIRED', '');
$imports->import(LicenseIssuer::sign($expiredPayload, 'db-test-key', $private), $expiredScope, $components);
expectFailure('Provider：超过宽限期后拒绝', 'E_LICENSE_FEATURE_DENIED', static function () use (
    $provider, $expiredScope
): void {
    $provider->checkFeature($expiredScope, 'scan_order.shop');
});

$conflictPayload = $payload;
$conflictPayload['customerName'] = 'changed payload';
$conflictEnvelope = LicenseIssuer::sign($conflictPayload, 'db-test-key', $private);
expectFailure('导入：同 sequence 不同 payload 冲突', 'E_LICENSE_SEQUENCE_CONFLICT', static function () use ($imports, $conflictEnvelope, $scope, $components): void {
    $imports->import($conflictEnvelope, $scope, $components);
});

echo "\n===== LICENSE DB PASS={$passCount} FAIL={$failCount} =====\n";
exit($failCount === 0 ? 0 : 1);
