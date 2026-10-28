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

use app\services\license\DeviceFingerprintVerifier;
use app\services\license\EntitlementProjector;
use app\services\license\FeatureCatalog;
use app\services\license\LicenseCanonicalizer;
use app\services\license\LicenseFailure;
use app\services\license\LicenseIssuer;
use app\services\license\LicensePayloadValidator;
use app\services\license\LicenseVerifier;

$pass = 0;
$fail = 0;
$skip = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "PASS {$name}\n";
    } else {
        $fail++;
        echo "FAIL {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

function expectLicenseFailure(string $name, string $code, callable $fn): void
{
    try {
        $fn();
        check($name, false, 'no exception');
    } catch (LicenseFailure $e) {
        check($name, $e->errorCode() === $code, $e->errorCode());
    }
}

$canonical = LicenseCanonicalizer::encode([
    'z' => 1,
    'a' => ['y' => true, 'x' => null],
]);
check('JCS：对象键稳定排序', $canonical === '{"a":{"x":null,"y":true},"z":1}', $canonical);
expectLicenseFailure('JCS：拒绝浮点数', 'E_LICENSE_FLOAT_UNSUPPORTED', static function (): void {
    LicenseCanonicalizer::encode(['amount' => 1.5]);
});
expectLicenseFailure('JCS：只接受 ASCII 对象键', 'E_LICENSE_KEY_UNSUPPORTED', static function (): void {
    LicenseCanonicalizer::encode(['菜名' => '测试']);
});

$fingerprint = new DeviceFingerprintVerifier();
$expected = [
    'version' => 1,
    'matchMin' => 2,
    'components' => [
        'machineGuid' => str_repeat('a', 64),
        'systemVolume' => str_repeat('b', 64),
        'baseboardUuid' => str_repeat('c', 64),
    ],
];
check('指纹：三项匹配', $fingerprint->verify([
    'machineGuid' => str_repeat('a', 64),
    'systemVolume' => str_repeat('b', 64),
    'baseboardUuid' => str_repeat('c', 64),
], $expected));
check('指纹：两项匹配', $fingerprint->verify([
    'machineGuid' => str_repeat('a', 64),
    'systemVolume' => str_repeat('b', 64),
    'baseboardUuid' => str_repeat('x', 64),
], $expected));
check('指纹：一项不通过', !$fingerprint->verify([
    'machineGuid' => str_repeat('a', 64),
    'systemVolume' => str_repeat('x', 64),
    'baseboardUuid' => str_repeat('x', 64),
], $expected));
check('指纹：缺失项不视为匹配', !$fingerprint->verify([
    'machineGuid' => str_repeat('a', 64),
], $expected));

$catalog = new FeatureCatalog($root . '/shared/license/license-features-v1.json');
check('功能：基础 + 扫码', $catalog->check('scan_order.shop', [
    'base.lifetime' => ['status' => 'active', 'quantity' => 1],
    'scan_order' => ['status' => 'active', 'quantity' => 1],
]));
check('功能：基础过期后点位不能绕过', !$catalog->check('tablet.basic', [
    'base.lifetime' => ['status' => 'expired', 'quantity' => 1],
    'tablet_seat' => ['status' => 'active', 'quantity' => 1],
]));
check('功能：基础 + 永久 KDS 点位', $catalog->check('kds.basic', [
    'base.lifetime' => ['status' => 'active', 'quantity' => 1],
    'kds_seat' => ['status' => 'active', 'quantity' => 2],
]));
check('功能：内置语言包不依赖业务权益', $catalog->check('i18n.all', []));
expectLicenseFailure('功能：未知功能默认拒绝', 'E_LICENSE_FEATURE_UNKNOWN', static function () use ($catalog): void {
    $catalog->check('unknown.feature', []);
});

$projector = new EntitlementProjector();
$projected = $projector->project([
    ['code' => 'scan_order', 'status' => 'active', 'quantity' => 1, 'validUntil' => '2026-12-31', 'sourceSequence' => 1],
    ['code' => 'scan_order', 'status' => 'active', 'quantity' => 1, 'validUntil' => '2027-12-31', 'sourceSequence' => 2],
], new DateTimeImmutable('2026-10-28'));
check('权益投影：取最高 sequence', $projected['scan_order']['validUntil'] === '2027-12-31');
check('权益投影：不累加历史数量', $projected['scan_order']['quantity'] === 1);

$validator = new LicensePayloadValidator();
$base = static fn(string $code): array => [
    'code' => $code,
    'billingMode' => 'perpetual',
    'quantity' => 1,
    'validFrom' => '2026-10-28',
    'validUntil' => null,
    'status' => 'active',
];
$lifetimePayload = [
    'licenseNo' => 'TEST-001',
    'deploymentMode' => 'offline',
    'software' => ['licenseType' => 'lifetime'],
    'sequence' => 1,
    'catalogVersion' => 1,
    'entitlements' => [$base('base.lifetime')],
];
$validator->validate($lifetimePayload, 1);
check('许可证：显式 base.lifetime 通过', true);

expectLicenseFailure('许可证：缺少 base 拒绝', 'E_LICENSE_BASE_MISSING', static function () use ($validator, $lifetimePayload): void {
    $p = $lifetimePayload;
    $p['entitlements'] = [];
    $validator->validate($p, 1);
});
expectLicenseFailure('许可证：base 类型冲突拒绝', 'E_LICENSE_BASE_MISMATCH', static function () use ($validator, $lifetimePayload, $base): void {
    $p = $lifetimePayload;
    $p['entitlements'][] = $base('base.trial');
    $validator->validate($p, 1);
});
expectLicenseFailure('许可证：catalogVersion 不匹配拒绝', 'E_LICENSE_CATALOG_MISMATCH', static function () use ($validator, $lifetimePayload): void {
    $validator->validate($lifetimePayload, 2);
});

if (!function_exists('sodium_crypto_sign_keypair')) {
    $skip++;
    echo "SKIP Ed25519 签名/验签 — 本机 PHP 未加载 sodium\n";
} else {
    $keypair = sodium_crypto_sign_keypair();
    $public = sodium_crypto_sign_publickey($keypair);
    $private = sodium_crypto_sign_secretkey($keypair);
    $payload['catalogVersion'] = 1;
    $envelope = LicenseIssuer::sign($lifetimePayload, 'test-key-1', base64_encode($private));
    $verifier = new LicenseVerifier([
        'test-key-1' => base64_encode($public),
        'test-key-2' => base64_encode($public),
    ]);
    $verified = $verifier->verify($envelope);
    check('Ed25519：有效许可证通过', $verified['payload']['licenseNo'] === 'TEST-001');

    $tamperedKey = $envelope;
    $tamperedKey['keyId'] = 'test-key-2';
    expectLicenseFailure('Ed25519：keyId 在签名范围', 'E_LICENSE_SIGNATURE_INVALID', static function () use ($verifier, $tamperedKey): void {
        $verifier->verify($tamperedKey);
    });

    $tamperedPayload = $envelope;
    $tamperedPayload['payload']['licenseNo'] = 'TEST-002';
    expectLicenseFailure('Ed25519：payload 篡改拒绝', 'E_LICENSE_SIGNATURE_INVALID', static function () use ($verifier, $tamperedPayload): void {
        $verifier->verify($tamperedPayload);
    });
}

echo "\n===== LICENSE CORE PASS={$pass} FAIL={$fail} SKIP={$skip} =====\n";
exit($fail === 0 ? 0 : 1);
