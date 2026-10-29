<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$service = $root . '/backend-interface-yii2.0.55/services/license';
foreach ([
    'LicenseFailure.php', 'LicenseCanonicalizer.php', 'LicenseIssuer.php', 'LicenseVerifier.php',
    'FeatureCatalog.php', 'DeviceFingerprintVerifier.php', 'LicensePayloadValidator.php',
    'EntitlementProjector.php', 'LicenseScope.php', 'LicenseProviderInterface.php',
    'LicenseAuditService.php', 'LicenseImporter.php', 'DeviceRegistryService.php',
    'DeviceSeatService.php', 'LicenseRentalValidator.php', 'LicenseRentalService.php',
    'VendorLicenseClientInterface.php', 'CurlVendorLicenseClient.php',
    'LicenseRevocationService.php', 'DatabaseLicenseProvider.php',
] as $file) {
    require $service . '/' . $file;
}

use app\services\license\DatabaseLicenseProvider;
use app\services\license\CurlVendorLicenseClient;
use app\services\license\DeviceFingerprintVerifier;
use app\services\license\DeviceSeatService;
use app\services\license\FeatureCatalog;
use app\services\license\LicenseAuditService;
use app\services\license\LicenseFailure;
use app\services\license\LicenseImporter;
use app\services\license\LicenseIssuer;
use app\services\license\LicensePayloadValidator;
use app\services\license\LicenseRentalService;
use app\services\license\LicenseRentalValidator;
use app\services\license\LicenseRevocationService;
use app\services\license\LicenseScope;
use app\services\license\LicenseVerifier;

$dsn = getenv('LICENSE_TEST_DSN') ?: '';
$user = getenv('LICENSE_TEST_USER') ?: '';
$pass = getenv('LICENSE_TEST_PASS') ?: '';
if ($dsn === '' || !function_exists('sodium_crypto_sign_keypair')) {
    fwrite(STDERR, "LICENSE_TEST_DSN and sodium are required\n");
    exit(2);
}
$pdo = new PDO($dsn, $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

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

foreach ([
    'tbl_license_device_assignments', 'tbl_license_entitlements', 'tbl_license_audits',
    'tbl_license_revocations', 'tbl_license_revocation_state',
    'tbl_license_rentals', 'tbl_license_rental_state', 'tbl_licenses',
] as $table) {
    $pdo->exec("DELETE FROM `{$table}`");
}

$catalog = new FeatureCatalog($root . '/shared/license/license-features-v1.json');
$keypair = sodium_crypto_sign_keypair();
$private = base64_encode(sodium_crypto_sign_secretkey($keypair));
$public = base64_encode(sodium_crypto_sign_publickey($keypair));
$verifier = new LicenseVerifier(['rental-test' => $public]);
$validator = new LicensePayloadValidator();
$audit = new LicenseAuditService($pdo);
$seats = new DeviceSeatService($pdo, $audit);
$imports = new LicenseImporter($pdo, $verifier, $validator, $catalog, new DeviceFingerprintVerifier());
$rentals = new LicenseRentalService($pdo, $verifier, new LicenseRentalValidator(), $catalog, $audit, 'dev-A');
$revocations = new LicenseRevocationService($pdo, $verifier, $audit);
$provider = new DatabaseLicenseProvider($pdo, $catalog, $verifier, $validator, $seats, $rentals, $revocations);
$scope = new LicenseScope('cloud', 'S-RENT', '');

$licenseNo = 'RENT-RENEW-001';
$license = [
    'licenseNo' => $licenseNo,
    'deploymentMode' => 'cloud',
    'shopCode' => 'S-RENT',
    'installationId' => '',
    'customerName' => '续费测试店',
    'status' => 'active',
    'sequence' => 1,
    'issuedAt' => date(DATE_ATOM),
    'catalogVersion' => 1,
    'software' => ['licenseType' => 'lifetime', 'upgradeMode' => 'lifetime'],
    'entitlements' => [
        ['code' => 'base.lifetime', 'billingMode' => 'perpetual', 'quantity' => 1,
            'validFrom' => date('Y-m-d'), 'validUntil' => null, 'status' => 'active'],
        ['code' => 'scan_order', 'billingMode' => 'annual_subscription', 'quantity' => 1,
            'validFrom' => date('Y-m-d'), 'validUntil' => date('Y-m-d', strtotime('+1 year')), 'status' => 'active'],
    ],
];
$first = $imports->import(LicenseIssuer::sign($license, 'rental-test', $private), $scope);
check('续费：首个许可证导入', !$first['idempotent']);

$renewed = $license;
$renewed['sequence'] = 2;
$renewed['entitlements'][1]['validUntil'] = date('Y-m-d', strtotime('+2 years'));
$second = $imports->import(LicenseIssuer::sign($renewed, 'rental-test', $private), $scope);
check(
    '续费：同一 licenseNo 的新 sequence 可导入',
    !$second['idempotent']
        && (int)$pdo->query("SELECT COUNT(*) FROM tbl_licenses WHERE license_no='{$licenseNo}'")->fetchColumn() === 2
);
$snapshot = $provider->getSnapshot($scope);
check(
    '续费：Provider 使用最新 sequence 且不回滚日期',
    $snapshot['license']['sequence'] === 2
        && substr((string)$snapshot['entitlements']['scan_order']['validUntil'], 0, 10)
            === $renewed['entitlements'][1]['validUntil']
);
$againFirst = $imports->import(LicenseIssuer::sign($license, 'rental-test', $private), $scope);
check('续费：旧文件幂等重导不改变当前投影', $againFirst['idempotent'] === true);

$third = $renewed;
$third['sequence'] = 3;
$imports->import(LicenseIssuer::sign($third, 'rental-test', $private), $scope);
$future = $renewed;
$future['sequence'] = 10;
$imports->import(LicenseIssuer::sign($future, 'rental-test', $private), $scope);
$staleLicense = $renewed;
$staleLicense['sequence'] = 5;
expectFailure('续费：缺失的旧 sequence 被拒绝', 'E_LICENSE_SEQUENCE_STALE', static function () use (
    $imports, $staleLicense, $private, $scope
): void {
    $imports->import(LicenseIssuer::sign($staleLicense, 'rental-test', $private), $scope);
});

$now = time();
$rental = [
    'documentType' => 'rental',
    'licenseNo' => $licenseNo,
    'deploymentMode' => 'cloud',
    'shopCode' => 'S-RENT',
    'installationId' => '',
    'deviceId' => 'dev-A',
    'channel' => 'cashier',
    'nonce' => bin2hex(random_bytes(16)),
    'sequence' => 10,
    'catalogVersion' => 1,
    'rentalIssuedAt' => date(DATE_ATOM, $now - 60),
    'notBefore' => date(DATE_ATOM, $now - 60),
    'rentalExpiresAt' => date(DATE_ATOM, $now + 7 * 86400),
    'serverTime' => date(DATE_ATOM, $now),
    'graceDays' => 3,
    'entitlements' => [
        ['code' => 'base.lifetime', 'billingMode' => 'perpetual', 'quantity' => 1,
            'validUntil' => null, 'status' => 'active'],
        ['code' => 'scan_order', 'billingMode' => 'annual_subscription', 'quantity' => 1,
            'validUntil' => date(DATE_ATOM, $now + 365 * 86400), 'status' => 'active'],
    ],
    'devices' => [['deviceId' => 'dev-A', 'channel' => 'cashier']],
];
$rentalEnvelope = LicenseIssuer::sign($rental, 'rental-test', $private);
$stored = $rentals->store($rentalEnvelope, $scope, 'dev-A');
check('租约：签名租约入库', !$stored['idempotent']);
$provider->checkFeature($scope, 'scan_order.shop');
check('租约：Provider 放行扫码权益', true);
check('租约：相同 nonce 幂等', $rentals->store($rentalEnvelope, $scope, 'dev-A')['idempotent'] === true);

$reused = $rental;
$reused['sequence'] = 11;
$reused['rentalExpiresAt'] = date(DATE_ATOM, $now + 8 * 86400);
expectFailure('租约：nonce 换载荷拒绝', 'E_RENTAL_NONCE_CONFLICT', static function () use (
    $rentals, $reused, $private, $scope
): void {
    $rentals->store(LicenseIssuer::sign($reused, 'rental-test', $private), $scope, 'dev-A');
});

$staleRental = $rental;
$staleRental['sequence'] = 9;
$staleRental['nonce'] = bin2hex(random_bytes(16));
expectFailure('租约：旧 sequence 拒绝', 'E_RENTAL_SEQUENCE_STALE', static function () use (
    $rentals, $staleRental, $private, $scope
): void {
    $rentals->store(LicenseIssuer::sign($staleRental, 'rental-test', $private), $scope, 'dev-A');
});

$wrongDevice = $rental;
$wrongDevice['sequence'] = 11;
$wrongDevice['nonce'] = bin2hex(random_bytes(16));
expectFailure('租约：deviceId 不匹配拒绝', 'E_RENTAL_DEVICE_MISMATCH', static function () use (
    $rentals, $wrongDevice, $private, $scope
): void {
    $rentals->store(LicenseIssuer::sign($wrongDevice, 'rental-test', $private), $scope, 'dev-B');
});

$pdo->prepare(
    'UPDATE tbl_license_rentals SET rental_expires_at=:expires
      WHERE scope_key=:scope AND sequence=10'
)->execute([
    ':expires' => gmdate('Y-m-d H:i:s', time() - 3600),
    ':scope' => $scope->key(),
]);
$pdo->prepare(
    'UPDATE tbl_license_rental_state SET trusted_utc=:now,max_seen_utc=:now,updated_at=:now
      WHERE scope_key=:scope'
)->execute([':now' => gmdate('Y-m-d H:i:s'), ':scope' => $scope->key()]);
check('租约：到期后 3 天宽限期为 grace', $rentals->current($scope, 'dev-A')['status'] === 'grace');
$provider->checkFeature($scope, 'scan_order.shop');

$renewEnvelope = $rental;
$renewEnvelope['sequence'] = 12;
$renewEnvelope['nonce'] = bin2hex(random_bytes(16));
$renewEnvelope['rentalIssuedAt'] = date(DATE_ATOM);
$renewEnvelope['notBefore'] = date(DATE_ATOM);
$renewEnvelope['serverTime'] = date(DATE_ATOM);
$renewEnvelope['rentalExpiresAt'] = date(DATE_ATOM, time() + 7 * 86400);
$renewEnvelope = LicenseIssuer::sign($renewEnvelope, 'rental-test', $private);
$fakeClient = new class($renewEnvelope) implements \app\services\license\VendorLicenseClientInterface {
    public function __construct(private array $envelope) {}
    public function fetchRental(LicenseScope $scope, string $deviceId): array
    {
        return $this->envelope;
    }
};
$renewedRental = $rentals->renew($fakeClient, $scope, 'dev-A');
check(
    '租约：通过客户端接口续约',
    !$renewedRental['idempotent'] && $renewedRental['sequence'] === 12
        && $rentals->current($scope, 'dev-A')['status'] === 'active'
);
$lockPdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$lockName = substr('lsf-rental:' . hash('sha256', $scope->key()), 0, 64);
$lockPdo->prepare('SELECT GET_LOCK(:name,0)')->execute([':name' => $lockName]);
expectFailure('租约：并发续约只允许一个在途', 'E_RENTAL_IN_FLIGHT', static function () use (
    $rentals, $fakeClient, $scope
): void {
    $rentals->renew($fakeClient, $scope, 'dev-A');
});
$lockPdo->prepare('SELECT RELEASE_LOCK(:name)')->execute([':name' => $lockName]);
expectFailure('租约：厂商客户端禁止明文 HTTP', 'E_LICENSE_SERVICE_TLS_REQUIRED', static function () use ($scope): void {
    (new CurlVendorLicenseClient('http://license.example.test/v1/rentals'))
        ->fetchRental($scope, 'dev-A');
});

$pdo->prepare(
    'UPDATE tbl_license_rentals SET rental_expires_at=:expires,grace_days=0
      WHERE scope_key=:scope AND sequence=12'
)->execute([
    ':expires' => gmdate('Y-m-d H:i:s', time() - 3600),
    ':scope' => $scope->key(),
]);
$pdo->prepare(
    'UPDATE tbl_license_rental_state SET trusted_utc=:now,max_seen_utc=:now,updated_at=:now
      WHERE scope_key=:scope'
)->execute([':now' => gmdate('Y-m-d H:i:s'), ':scope' => $scope->key()]);
$expiredRentalSnapshot = $provider->getSnapshot($scope);
check(
    '租约：过期租约不覆盖仍有效的许可证权益',
    $expiredRentalSnapshot['rental'] === null
        && $expiredRentalSnapshot['entitlements']['scan_order']['status'] === 'active'
);
$provider->checkFeature($scope, 'scan_order.shop');

$revocation = [
    'documentType' => 'revocation',
    'deploymentMode' => 'cloud',
    'shopCode' => 'S-RENT',
    'installationId' => '',
    'sequence' => 1,
    'nonce' => bin2hex(random_bytes(16)),
    'revokedAt' => date(DATE_ATOM),
    'licenses' => [$licenseNo],
];
$revEnvelope = LicenseIssuer::sign($revocation, 'rental-test', $private);
$revoked = $revocations->import($revEnvelope, $scope);
check('吊销：签名清单导入', !$revoked['idempotent'] && $revoked['revokedCount'] === 1);
$revokedSnapshot = $provider->getSnapshot($scope);
check(
    '吊销：许可证和租约立即失效',
    $revokedSnapshot['status'] === 'revoked' && $revokedSnapshot['entitlements'] === []
);
check(
    '吊销：相同清单幂等',
    $revocations->import($revEnvelope, $scope)['idempotent'] === true
);

echo "\n===== RENTAL REVOCATION PASS={$passCount} FAIL={$failCount} =====\n";
exit($failCount === 0 ? 0 : 1);
