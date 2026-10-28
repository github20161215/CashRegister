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

$second = $sessions->open($qrToken, true);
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

echo "\n===== H5 FLOW PASS={$passCount} FAIL={$failCount} =====\n";
exit($failCount === 0 ? 0 : 1);
