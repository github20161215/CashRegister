<?php

declare(strict_types=1);

/**
 * MySQL-backed H5 QR-session flow test.
 *
 * This exercises the controller actions directly against an isolated schema:
 * QR -> session -> locked table open -> recover -> order submit -> H5 payment.
 * It intentionally does not touch a production database.
 */

$root = dirname(__DIR__);
$dsn = getenv('LICENSE_TEST_DSN') ?: '';
$user = getenv('LICENSE_TEST_USER') ?: '';
$pass = getenv('LICENSE_TEST_PASS') ?: '';
if ($dsn === '') {
    fwrite(STDERR, "LICENSE_TEST_DSN is required\n");
    exit(2);
}

$key = base64_encode(random_bytes(SODIUM_CRYPTO_AEAD_AES256GCM_KEYBYTES));
putenv('LICENSE_QR_KEYS_JSON=' . json_encode(['test-v1' => $key], JSON_UNESCAPED_SLASHES));
putenv('LICENSE_QR_CURRENT_KEY=test-v1');
putenv('LICENSE_ENFORCEMENT=0');

defined('YII_DEBUG') or define('YII_DEBUG', false);
defined('YII_ENV') or define('YII_ENV', 'test');
require $root . '/backend-interface-yii2.0.55/vendor/autoload.php';
require $root . '/backend-interface-yii2.0.55/vendor/yiisoft/yii2/Yii.php';

$config = require $root . '/backend-interface-yii2.0.55/config/web.php';
$config['components']['db'] = [
    'class' => \yii\db\Connection::class,
    'dsn' => $dsn,
    'username' => $user,
    'password' => $pass,
    'charset' => 'utf8mb4',
];
new \yii\web\Application($config);

use app\controllers\TblgoodsController;
use app\services\license\H5SessionService;
use app\services\license\LicenseFailure;
use app\services\license\LicenseRoutePolicy;
use app\services\license\TableQrService;
use app\services\license\TokenCipher;

$pdo = Yii::$app->db->getMasterPdo();
$shop = 'S-H5I';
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

function actionBody(array $body, string $sessionToken = ''): void
{
    Yii::$app->request->setRawBody(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    Yii::$app->request->headers->set('X-H5-Session', $sessionToken);
}

function scalar(PDO $pdo, string $sql, array $params = [])
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchColumn();
}

$cleanup = [
    'DELETE FROM tbl_h5_sessions WHERE shop_code=:shop',
    'DELETE FROM tbl_table_qr_tokens WHERE shop_code=:shop',
    'DELETE FROM tbl_client_actions WHERE shop_code=:shop',
    'DELETE FROM tbl_print_events WHERE shop_code=:shop',
    'DELETE FROM tbl_order_payment WHERE shop_code=:shop',
    'DELETE FROM tbl_order_keys WHERE order_id IN (SELECT Id FROM tbl_orders WHERE shop_code=:shop)',
    'DELETE FROM tbl_pickups WHERE shop_code=:shop',
    'DELETE FROM tbl_order_items WHERE shop_code=:shop',
    'DELETE FROM tbl_orders WHERE shop_code=:shop',
    'DELETE FROM tbl_tables WHERE shop_code=:shop',
    'DELETE FROM tbl_products WHERE shop_code=:shop',
    'DELETE FROM tbl_op_logs WHERE operator_name=:operator',
];
foreach ($cleanup as $sql) {
    $st = $pdo->prepare($sql);
    $st->execute(str_contains($sql, ':operator')
        ? [':operator' => '顾客扫码点餐']
        : [':shop' => $shop]);
}

$pdo->prepare(
    "INSERT INTO tbl_tables (shop_code,TableNo,Area,People,Status,Enabled,OrderId)
     VALUES (:shop,'H5-01','集成测试区',2,'空闲',1,0)"
)->execute([':shop' => $shop]);
$tableId = (int)$pdo->lastInsertId();
// 老板端二维码 URL 依赖门店 H5 下单地址；隔离库无安装器种子，测试内显式配置。
$pdo->prepare(
    "INSERT INTO tbl_shop_settings (shop_code,skey,svalue,updated_at)
     VALUES (:shop,'h5_order_url','http://192.168.1.10:8080/h5/',NOW())
     ON DUPLICATE KEY UPDATE svalue=VALUES(svalue), updated_at=VALUES(updated_at)"
)->execute([':shop' => $shop]);
$pdo->prepare(
    "INSERT INTO tbl_products (shop_code,code,name,category,price,soldout,use_stock,price_mode)
     VALUES (:shop,'H5-P01','H5测试菜','测试',12.50,0,0,'unit')"
)->execute([':shop' => $shop]);
$productId = (int)$pdo->lastInsertId();

$cipher = new TokenCipher(['test-v1' => $key], 'test-v1');
$qr = new TableQrService($pdo, $cipher);
$qrToken = $qr->createOrRotate($shop, $tableId);
$sessions = new H5SessionService($pdo, $qr, 3600);
$session = $sessions->open($qrToken, true);
$sessionToken = (string)$session['sessionToken'];

$controller = new TblgoodsController('tblgoods', Yii::$app);

$pdo->prepare('DELETE FROM tbl_cashiers WHERE employee_no=:employee')
    ->execute([':employee' => 'H5-LICENSE-OWNER']);
$pdo->prepare(
    "INSERT INTO tbl_cashiers
     (employee_no,name,password_hash,role,shop_code,status,token,token_expires_at)
     VALUES ('H5-LICENSE-OWNER','授权店长','x','店长',:shop,'正常','h5-license-token',:expires)"
)->execute([
    ':shop' => $shop,
    ':expires' => date('Y-m-d H:i:s', time() + 3600),
]);
Yii::$app->request->headers->set('Authorization', 'Bearer h5-license-token');
$shopMethod = new ReflectionMethod(TblgoodsController::class, 'licenseRequestShopCode');
$shopMethod->setAccessible(true);
check('授权作用域使用 Bearer 账号门店', $shopMethod->invoke($controller) === $shop);
$pdo->prepare('DELETE FROM tbl_kds_devices WHERE shop_code=:shop AND device_code=:code')
    ->execute([':shop' => $shop, ':code' => 'KDS-SCOPE-TEST']);
$pdo->prepare(
    "INSERT INTO tbl_kds_devices(shop_code,device_code,name,login_token,status)
     VALUES(:shop,'KDS-SCOPE-TEST','授权作用域 KDS','kds-scope-token',1)"
)->execute([':shop' => $shop]);
Yii::$app->request->headers->set('Authorization', '');
Yii::$app->request->headers->set('X-Machine-Code', 'KDS-SCOPE-TEST');
Yii::$app->request->headers->set('X-Kds-Token', 'kds-scope-token');
check('KDS 授权作用域使用设备所属门店', $shopMethod->invoke($controller) === $shop);
Yii::$app->request->headers->set('X-Machine-Code', '');
Yii::$app->request->headers->set('X-Kds-Token', '');
Yii::$app->request->headers->set('Authorization', 'Bearer h5-license-token');
$authGateMethod = new ReflectionMethod(TblgoodsController::class, 'authGate');
$authGateMethod->setAccessible(true);
Yii::$app->request->headers->set('Authorization', '');
Yii::$app->request->headers->set('X-H5-Session', $sessionToken);
check(
    'AuthGate：匿名 H5 可进入 pos-promo-match',
    $authGateMethod->invoke($controller, 'pos-promo-match') === true
);
Yii::$app->request->headers->set('Authorization', 'Bearer h5-license-token');
$adminGateMethod = new ReflectionMethod(TblgoodsController::class, 'checkLicenseAdminGate');
$adminGateMethod->setAccessible(true);
check('授权管理：店长可以导入许可证', $adminGateMethod->invoke($controller, 'license-import') === true);
$pdo->prepare('DELETE FROM tbl_cashiers WHERE employee_no=:employee')
    ->execute([':employee' => 'H5-LICENSE-CASHIER']);
$pdo->prepare(
    "INSERT INTO tbl_cashiers
     (employee_no,name,password_hash,role,shop_code,status,token,token_expires_at)
     VALUES ('H5-LICENSE-CASHIER','普通收银员','x','收银员',:shop,'正常','h5-cashier-token',:expires)"
)->execute([
    ':shop' => $shop,
    ':expires' => date('Y-m-d H:i:s', time() + 3600),
]);
Yii::$app->request->headers->set('Authorization', 'Bearer h5-cashier-token');
check('授权管理：普通收银员不能导入许可证', $adminGateMethod->invoke($controller, 'license-import') === false);
Yii::$app->request->headers->set('Authorization', 'Bearer h5-license-token');
actionBody([]);
$rentalConfig = $controller->actionLicenseRental();
check(
    '在线续约未配置时 fail-closed',
    ($rentalConfig['code'] ?? 0) === 503
        && ($rentalConfig['errorCode'] ?? '') === 'E_LICENSE_SERVICE_NOT_CONFIGURED'
);
actionBody([]);
$qrData1 = $controller->actionBossTableQr();
$qrData2 = $controller->actionBossTableQr();
$qrUrl1 = (string)($qrData1['data']['areas'][0]['tables'][0]['url'] ?? '');
$qrUrl2 = (string)($qrData2['data']['areas'][0]['tables'][0]['url'] ?? '');
check(
    '老板端二维码使用稳定 qrToken',
    $qrUrl1 !== '' && $qrUrl1 === $qrUrl2
        && str_contains($qrUrl1, 'qrToken=')
        && !str_contains($qrUrl1, 'shopCode=')
        && !str_contains($qrUrl1, 'tableId=')
);
actionBody(['tableId' => $tableId]);
$rotated = $controller->actionBossTableQrRotate();
$rotatedUrl = (string)($rotated['data']['url'] ?? '');
check(
    '老板端显式换码生成新 qrToken',
    ($rotated['code'] ?? 0) === 200 && $rotatedUrl !== '' && $rotatedUrl !== $qrUrl1
);
$oldQrRejected = false;
try {
    $sessions->open($qrToken, true);
} catch (\app\services\license\LicenseFailure $e) {
    $oldQrRejected = $e->errorCode() === 'E_TABLE_QR_INVALID';
}
check('换码后旧桌贴立即失效', $oldQrRejected);
Yii::$app->request->headers->set('Authorization', '');

// The body deliberately includes tableId=999 to prove it is ignored.
actionBody(['tableId' => 999, 'people' => 3], $sessionToken);
$opened = $controller->actionH5TableOpen();
check(
    'H5 开台成功且 tableId 只取 Session',
    ($opened['success'] ?? false) === true
        && (int)($opened['data']['tableId'] ?? 0) === $tableId
        && (string)($opened['data']['orderKey'] ?? '') !== ''
);
$orderId = (int)($opened['data']['orderId'] ?? 0);
$orderKey = (string)($opened['data']['orderKey'] ?? '');
check(
    'H5 开台写入正确桌台人数',
    (int)scalar($pdo, 'SELECT People FROM tbl_orders WHERE Id=:id AND shop_code=:shop', [':id' => $orderId, ':shop' => $shop]) === 3
        && (int)scalar($pdo, 'SELECT OrderId FROM tbl_tables WHERE Id=:id AND shop_code=:shop', [':id' => $tableId, ':shop' => $shop]) === $orderId
);

actionBody([], $sessionToken);
$recovered = $controller->actionH5OrderRecover();
check(
    'H5 已有订单恢复',
    ($recovered['success'] ?? false) === true
        && (int)($recovered['data']['orderId'] ?? 0) === $orderId
        && (string)($recovered['data']['orderKey'] ?? '') === $orderKey
);

actionBody([
    'orderId' => $orderId,
    'items' => [['productId' => $productId, 'qty' => 2, 'spec' => '']],
    'remark' => '',
    'clientActionId' => 'h5_it_submit_001',
], $sessionToken);
$submitted = $controller->actionH5OrderSubmit();
check(
    'H5 Session 下单',
    ($submitted['success'] ?? false) === true
        && (int)scalar($pdo, 'SELECT COALESCE(SUM(qty),0) FROM tbl_order_items WHERE order_id=:id AND shop_code=:shop', [':id' => $orderId, ':shop' => $shop]) === 2
);

actionBody(['orderId' => $orderId], $sessionToken);
$detail = $controller->actionH5TableDetail();
check(
    'H5 桌台明细按 Session 范围读取',
    ($detail['success'] ?? false) === true
        && count((array)($detail['data']['items'] ?? [])) === 1
        && (string)($detail['data']['orderKey'] ?? '') === $orderKey
);

actionBody(['orderId' => $orderId], $sessionToken);
$status = $controller->actionH5OrderStatus();
check(
    'H5 订单状态按 Session 范围读取',
    ($status['success'] ?? false) === true
        && (int)($status['data']['orderId'] ?? 0) === $orderId
);

actionBody([
    'orderId' => $orderId,
    'orderKey' => $orderKey,
    'method' => '扫码支付',
    'amount' => 25.00,
], $sessionToken);
$paid = $controller->actionH5OrderPay();
check(
    'H5 Session 支付并结账',
    ($paid['success'] ?? false) === true
        && ($paid['data']['settled'] ?? false) === true
        && (string)scalar($pdo, 'SELECT Status FROM tbl_orders WHERE Id=:id AND shop_code=:shop', [':id' => $orderId, ':shop' => $shop]) === '已结账'
        && (string)scalar($pdo, 'SELECT Status FROM tbl_tables WHERE Id=:id AND shop_code=:shop', [':id' => $tableId, ':shop' => $shop]) === '待清台'
);

$second = $sessions->open($qr->ensureActive($shop, $tableId), true);
actionBody(['people' => 2], $second['sessionToken']);
$busy = $controller->actionH5TableOpen();
check(
    'H5 同一桌不可重复开台',
    ($busy['success'] ?? true) === false && ($busy['errorCode'] ?? '') === 'E_H5_TABLE_BUSY'
);

actionBody([
    'orderId' => $orderId,
    'orderKey' => str_repeat('f', 32),
    'method' => '扫码支付',
    'amount' => 1,
], $sessionToken);
$badPay = $controller->actionH5OrderPay();
check(
    'H5 错误支付凭据拒绝',
    ($badPay['success'] ?? true) === false && ($badPay['errorCode'] ?? '') === 'E_H5_PAYMENT_FORBIDDEN'
);

$channelMethod = new ReflectionMethod(TblgoodsController::class, 'licenseRequestChannel');
$channelMethod->setAccessible(true);
$policy = new LicenseRoutePolicy($root . '/shared/license/route-catalog-v1.json');
check('旧匿名 H5 开台归类为 h5', $channelMethod->invoke($controller, 'table-open') === 'h5');
Yii::$app->request->headers->set('X-H5-Session', $sessionToken);
check(
    'pos-promo-match 携带 H5 Session 时归类为 h5',
    $channelMethod->invoke($controller, 'pos-promo-match') === 'h5'
);
Yii::$app->request->headers->set('X-H5-Session', '');
check(
    'pos-promo-match 收银调用归类为 cashier',
    $channelMethod->invoke($controller, 'pos-promo-match') === 'cashier'
);
try {
    $policy->classify('table-open', 'h5');
    check('旧匿名 H5 开台被路由策略拒绝', false, 'no exception');
} catch (LicenseFailure $e) {
    check('旧匿名 H5 开台被路由策略拒绝', $e->errorCode() === 'E_LICENSE_ROUTE_UNMAPPED', $e->errorCode());
}
check(
    '新 H5 开台映射扫码年度权益',
    $policy->classify('h5-table-open', 'h5')['feature'] === 'scan_order.shop'
);

putenv('LICENSE_ENFORCEMENT=0');
actionBody([], 'expired-legacy-session');
$legacyCoupons = $controller->actionH5PromoCoupons();
check(
    '兼容：flag=0 时旧 H5 无有效 Session 仍可读取领券列表',
    ($legacyCoupons['success'] ?? false) === true
        && !isset($legacyCoupons['errorCode'])
);

$pdo->prepare(
    'UPDATE tbl_h5_sessions SET expires_at=:expired
      WHERE shop_code=:shop AND session_hash=:hash'
)->execute([
    ':expired' => date('Y-m-d H:i:s', time() - 60),
    ':shop' => $shop,
    ':hash' => hash('sha256', $sessionToken),
]);
putenv('LICENSE_ENFORCEMENT=1');
$gateMethod = new ReflectionMethod(TblgoodsController::class, 'checkLicenseGate');
$gateMethod->setAccessible(true);
actionBody([], $sessionToken);
check(
    'Gate：h5-session-open 忽略过期旧 Session',
    $gateMethod->invoke($controller, 'h5-session-open') === true
);
actionBody(['orderId' => $orderId], $sessionToken);
$expiredGate = $gateMethod->invoke($controller, 'h5-order-recover');
check(
    'Gate：过期 Session 仍阻断受保护 H5 请求',
    $expiredGate === false
        && str_starts_with((string)(Yii::$app->response->data['errorCode'] ?? ''), 'E_H5_SESSION_')
);
putenv('LICENSE_ENFORCEMENT=0');

echo "\n===== H5 FLOW PASS={$passCount} FAIL={$failCount} =====\n";
exit($failCount === 0 ? 0 : 1);
