<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/backend-interface-yii2.0.55/services/license/LicenseFailure.php';
require $root . '/backend-interface-yii2.0.55/services/license/EntitlementProjector.php';
require $root . '/backend-interface-yii2.0.55/services/license/FeatureCatalog.php';
require $root . '/backend-interface-yii2.0.55/services/license/DeviceSeatService.php';
require $root . '/backend-interface-yii2.0.55/services/license/H5SessionService.php';
require $root . '/backend-interface-yii2.0.55/services/license/TableQrService.php';
require $root . '/backend-interface-yii2.0.55/services/crypto/Aes256Gcm.php';
require $root . '/backend-interface-yii2.0.55/services/license/TokenCipher.php';
require $root . '/backend-interface-yii2.0.55/services/license/LicenseScope.php';
require $root . '/backend-interface-yii2.0.55/services/license/LicenseProviderInterface.php';
require $root . '/backend-interface-yii2.0.55/services/license/LicenseRoutePolicy.php';
require $root . '/backend-interface-yii2.0.55/services/license/LicenseGate.php';

use app\services\license\FeatureCatalog;
use app\services\license\LicenseGate;
use app\services\license\LicenseFailure;
use app\services\license\LicenseProviderInterface;
use app\services\license\LicenseRoutePolicy;
use app\services\license\LicenseScope;

$policy = new LicenseRoutePolicy($root . '/shared/license/route-catalog-v1.json');
$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "PASS {$name}\n";
    } else {
        $fail++;
        echo "FAIL {$name}" . ($detail !== '' ? " — {$detail}" : ''), "\n";
    }
}

$cases = [
    ['cashier', 'table-order-submit', 'cashier.basic', 'cashier'],
    ['tablet', 'table-order-submit', 'tablet.basic', 'tablet'],
    ['kds', 'kds-poll', 'kds.basic', 'kds'],
    ['h5', 'h5-order-submit', 'scan_order.shop', 'h5'],
    ['h5', 'h5-order-recover', null, 'h5'],
    ['cashier', 'print-task-poll', 'cashier.basic', 'cashier'],
    ['cashier', 'tpl-list', 'cashier.basic', 'cashier'],
    ['cashier', 'printerslist', 'cashier.basic', 'cashier'],
    ['kds', 'printerslist', 'kds.basic', 'kds'],
    ['cashier', 'pos-promo-match', 'cashier.basic', 'cashier'],
    ['h5', 'pos-promo-match', null, 'h5'],
];
foreach ($cases as [$channel, $action, $feature, $expectedChannel]) {
    $route = $policy->classify($action, $channel);
    check("路由 {$channel}/{$action}", $route['feature'] === $feature && $route['channel'] === $expectedChannel);
}
check('恢复路由放行', $policy->classify('license-summary', 'cashier')['kind'] === 'recovery');
check('公开路由放行', $policy->classify('login', 'cashier')['kind'] === 'exempt');
check('H5 开会话不受旧 Session 影响', $policy->classify('h5-session-open', 'h5')['kind'] === 'exempt');
check('H5 写请求必须校验 Session',
    ($policy->classify('h5-table-open', 'h5')['requiresSession'] ?? false) === true);
try {
    $policy->classify('unknown-action', 'cashier');
    check('未知路由默认拒绝', false, 'no exception');
} catch (LicenseFailure $e) {
    check('未知路由默认拒绝', $e->errorCode() === 'E_LICENSE_ROUTE_UNMAPPED', $e->errorCode());
}

$fake = new class($policy) implements LicenseProviderInterface {
    public array $allowed = ['cashier.basic' => true];
    public function __construct(private LicenseRoutePolicy $policy) {}
    public function getSnapshot(LicenseScope $scope): array { return []; }
    public function getFeatureCatalog(): FeatureCatalog {
        return new FeatureCatalog(dirname(__DIR__) . '/shared/license/license-features-v1.json');
    }
    public function getEntitlement(LicenseScope $scope, string $code): ?array { return null; }
    public function checkFeature(LicenseScope $scope, string $featureCode): void {
        if (empty($this->allowed[$featureCode])) {
            throw new LicenseFailure('E_LICENSE_FEATURE_DENIED', 'denied');
        }
    }
    public function enrollDevice(LicenseScope $scope, string $entitlementCode, array $device): array { return []; }
    public function releaseDevice(LicenseScope $scope, int $deviceId, string $operator): void {}
    public function verifyTrial(LicenseScope $scope, string $trialLicense): array { return []; }
};
$scope = new LicenseScope('cloud', 'S1');
$gate = new LicenseGate($policy, $fake, null);
check('Gate：收银基础权益放行', $gate->authorize('table-order-submit', 'cashier', $scope)['feature'] === 'cashier.basic');
$fake->allowed = [];
try {
    $gate->authorize('table-order-submit', 'cashier', $scope);
    check('Gate：缺失功能拒绝', false, 'no exception');
} catch (LicenseFailure $e) {
    check('Gate：缺失功能拒绝', $e->errorCode() === 'E_LICENSE_FEATURE_DENIED', $e->errorCode());
}
try {
    $gate->authorize('h5-order-pay', 'h5', $scope);
    check('Gate：H5 无 Session 拒绝', false, 'no exception');
} catch (LicenseFailure $e) {
    check('Gate：H5 无 Session 拒绝', $e->errorCode() === 'E_H5_SESSION_REQUIRED', $e->errorCode());
}

echo "\n===== ROUTE POLICY PASS={$pass} FAIL={$fail} =====\n";
exit($fail === 0 ? 0 : 1);
