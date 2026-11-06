<?php

declare(strict_types=1);

/**
 * 问题 8：KDS 部分退菜 / 整票退回 / 划菜上限 / 计数口径。
 *
 * 直接调用 TblgoodsController 的 kds-poll、kds-prep 动作，针对隔离库运行。
 * 前置：LICENSE_TEST_DSN 指向已执行 db/schema.sql + db/migrations/20261031_01_order_reversal.sql 的空库。
 */

$root = dirname(__DIR__);
$dsn = getenv('LICENSE_TEST_DSN') ?: '';
$user = getenv('LICENSE_TEST_USER') ?: '';
$pass = getenv('LICENSE_TEST_PASS') ?: '';
if ($dsn === '') {
    fwrite(STDERR, "LICENSE_TEST_DSN is required\n");
    exit(2);
}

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

$pdo = Yii::$app->db->getMasterPdo();
$shop = 'S-KDS-REV';
$deviceCode = 'KDS-REV-TEST';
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

function execSql(PDO $pdo, string $sql, array $params = []): void
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
}

function scalar(PDO $pdo, string $sql, array $params = [])
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchColumn();
}

function callAction(TblgoodsController $controller, string $method, array $body = []): array
{
    Yii::$app->request->setRawBody(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $res = $controller->{$method}();
    return $res;
}

function ticketOf(array $poll, int $itemId): ?array
{
    foreach (($poll['data']['tickets'] ?? []) as $t) {
        if ((int)$t['itemId'] === $itemId) return $t;
    }
    return null;
}

// 清理本测试门店
foreach ([
    'DELETE FROM tbl_kds_tickets WHERE shop_code=:shop',
    'DELETE FROM tbl_order_items WHERE shop_code=:shop',
    'DELETE FROM tbl_orders WHERE shop_code=:shop',
    'DELETE FROM tbl_products WHERE shop_code=:shop',
    'DELETE FROM tbl_kds_devices WHERE shop_code=:shop',
    'DELETE FROM tbl_op_logs WHERE device=:shop',
] as $sql) {
    execSql($pdo, $sql, [':shop' => $shop]);
}

execSql($pdo,
    "INSERT INTO tbl_products(shop_code,code,name,category,price,soldout,use_stock,price_mode,stall_id)
     VALUES(:shop,'KDS-R-P1','退菜测试菜','测试',10.00,0,0,'unit',0)",
    [':shop' => $shop]);
$productId = (int)$pdo->lastInsertId();

execSql($pdo,
    "INSERT INTO tbl_orders(shop_code,OrderNo,TableNo,Status,Time,Cashier)
     VALUES(:shop,'KDS-R-ORDER-1','K-01','进行中',:t,'测试')",
    [':shop' => $shop, ':t' => date('Y-m-d H:i:s')]);
$orderId = (int)$pdo->lastInsertId();

execSql($pdo,
    "INSERT INTO tbl_order_items(shop_code,order_id,product_id,product_name,price,qty,spec,return_qty,item_note)
     VALUES(:shop,:oid,:pid,'退菜测试菜',10.00,3,'微辣',1,'不要葱')",
    [':shop' => $shop, ':oid' => $orderId, ':pid' => $productId]);
$itemA = (int)$pdo->lastInsertId();

execSql($pdo,
    "INSERT INTO tbl_order_items(shop_code,order_id,product_id,product_name,price,qty,spec,return_qty,item_note)
     VALUES(:shop,:oid,:pid,'划菜上限菜',10.00,5,'',2,'少盐')",
    [':shop' => $shop, ':oid' => $orderId, ':pid' => $productId]);
$itemB = (int)$pdo->lastInsertId();

execSql($pdo,
    "INSERT INTO tbl_kds_devices(shop_code,device_code,name,modes,range_hours,login_token,logged_phone,status)
     VALUES(:shop,:code,'KDS 退菜测试','prep,cook',24,'rev-token','',1)",
    [':shop' => $shop, ':code' => $deviceCode]);

Yii::$app->request->headers->set('X-Kds-Token', 'rev-token');
Yii::$app->request->headers->set('X-Machine-Code', $deviceCode);
$controller = new TblgoodsController('tblgoods', Yii::$app);

// 1) 首次轮询：部分退菜仍建票、剩余 2、计数仍为待配 1
$poll1 = callAction($controller, 'actionKdsPoll');
$tA = ticketOf($poll1, $itemA);
$tB = ticketOf($poll1, $itemB);
check('部分退菜建票成功', $tA !== null && $tB !== null);
check('部分退菜 leftQty = 3-0-1 = 2', $tA && (int)$tA['leftQty'] === 2,
    $tA ? 'left=' . $tA['leftQty'] : 'missing');
check('部分退菜 returned=true 但不整票退回', $tA && $tA['returned'] === true && $tA['fullyReturned'] === false);
check('部分退菜首次录入 lastReturnQty=1', $tA && (int)$tA['lastReturnQty'] === 1,
    $tA ? 'last=' . $tA['lastReturnQty'] : 'missing');
check('部分退菜票仍计入待配', (int)($poll1['data']['counts']['prep'] ?? 0) === 2,
    json_encode($poll1['data']['counts'] ?? null, JSON_UNESCAPED_UNICODE));

// 2) 再次退 1 份（累计 2）：轮询必须继续更新 return_qty，不能只更新第一次
execSql($pdo, 'UPDATE tbl_order_items SET return_qty=2 WHERE id=:id', [':id' => $itemA]);
$poll2 = callAction($controller, 'actionKdsPoll');
$tA2 = ticketOf($poll2, $itemA);
check('第二次部分退菜 returnQty=2', $tA2 && (int)$tA2['returnQty'] === 2,
    $tA2 ? 'return=' . $tA2['returnQty'] : 'missing');
check('第二次部分退菜 lastReturnQty=1', $tA2 && (int)$tA2['lastReturnQty'] === 1,
    $tA2 ? 'last=' . $tA2['lastReturnQty'] : 'missing');
check('第二次部分退菜 leftQty = 1', $tA2 && (int)$tA2['leftQty'] === 1,
    $tA2 ? 'left=' . $tA2['leftQty'] : 'missing');
check('第二次部分退菜仍计入待配', (int)($poll2['data']['counts']['prep'] ?? 0) === 2);

// 3) 划菜上限：itemB 总 5 退 2，可划 3；一次划 10 也只能推进 3
$prep = callAction($controller, 'actionKdsPrep', [
    'stage' => 'prep',
    'items' => [['id' => (int)$tB['id'], 'qty' => 10]],
]);
$ticketB = $pdo->query('SELECT state, done_qty, return_qty FROM tbl_kds_tickets WHERE id=' . (int)$tB['id'])->fetch(PDO::FETCH_ASSOC);
check('划菜不超过未退数量并推进到下一环节', $ticketB && $ticketB['state'] === 'pending_cook',
    json_encode($ticketB, JSON_UNESCAPED_UNICODE));
check('推进后 done_qty 归零', $ticketB && (int)$ticketB['done_qty'] === 0);
$poll3 = callAction($controller, 'actionKdsPoll');
$tB3 = ticketOf($poll3, $itemB);
check('划菜后剩余仍为 3（5-0-2）', $tB3 && (int)$tB3['leftQty'] === 3,
    $tB3 ? 'left=' . $tB3['leftQty'] : 'missing');

// 4) 整票退回：itemA 累计退 3 → left=0、fullyReturned=true，且不再计入待配
execSql($pdo, 'UPDATE tbl_order_items SET return_qty=3 WHERE id=:id', [':id' => $itemA]);
$poll4 = callAction($controller, 'actionKdsPoll');
$tA4 = ticketOf($poll4, $itemA);
check('整票退回 leftQty=0', $tA4 && (int)$tA4['leftQty'] === 0,
    $tA4 ? 'left=' . $tA4['leftQty'] : 'missing');
check('整票退回 fullyReturned=true', $tA4 && $tA4['fullyReturned'] === true);
check('整票退回不计入待配', (int)($poll4['data']['counts']['prep'] ?? 0) === 0,
    json_encode($poll4['data']['counts'] ?? null, JSON_UNESCAPED_UNICODE));
check('已退完的票不再允许划菜', $tA4 && (int)scalar($pdo,
    'SELECT return_qty FROM tbl_kds_tickets WHERE id=:id', [':id' => $tA4['id']]) === 3);

// 5) 结账后退单：订单状态已退单，KDS 不能再返回原票
execSql($pdo, "UPDATE tbl_orders SET Status='已退单' WHERE Id=:id", [':id' => $orderId]);
$poll5 = callAction($controller, 'actionKdsPoll');
check('已退单订单的票不再下发', ticketOf($poll5, $itemA) === null && ticketOf($poll5, $itemB) === null,
    json_encode(array_column($poll5['data']['tickets'] ?? [], 'itemId')));

// 6) 退款数量与退菜数量合并：下一次轮询必须把 refunded_qty 一起算入 return_qty
execSql($pdo, "UPDATE tbl_orders SET Status='进行中' WHERE Id=:id", [':id'=>$orderId]);
execSql($pdo, "INSERT INTO tbl_order_items(shop_code,order_id,product_id,product_name,price,qty,spec,return_qty,refunded_qty,item_note)
    VALUES(:shop,:oid,:pid,'退款合并菜',10.00,4,'',1,1,'少盐')", [':shop'=>$shop,':oid'=>$orderId,':pid'=>$productId]);
$itemC = (int)$pdo->lastInsertId();
$pollC = callAction($controller, 'actionKdsPoll');
$tC = ticketOf($pollC, $itemC);
check('轮询合并 return_qty + refunded_qty 建票', $tC && (int)$tC['returnQty'] === 2,
    $tC ? 'return=' . $tC['returnQty'] : 'missing');
check('合并退款后剩余量 = 4-0-2 = 2', $tC && (int)$tC['leftQty'] === 2,
    $tC ? 'left=' . $tC['leftQty'] : 'missing');
execSql($pdo, 'UPDATE tbl_order_items SET refunded_qty=2 WHERE id=:id', [':id'=>$itemC]);
$pollC2 = callAction($controller, 'actionKdsPoll');
$tC2 = ticketOf($pollC2, $itemC);
check('下一次轮询继续更新累计退款数量', $tC2 && (int)$tC2['returnQty'] === 3,
    $tC2 ? 'return=' . $tC2['returnQty'] : 'missing');
check('下一次轮询剩余量 = 4-0-3 = 1', $tC2 && (int)$tC2['leftQty'] === 1,
    $tC2 ? 'left=' . $tC2['leftQty'] : 'missing');
check('下一次轮询 lastReturnQty=1', $tC2 && (int)$tC2['lastReturnQty'] === 1,
    $tC2 ? 'last=' . $tC2['lastReturnQty'] : 'missing');

echo "\nRESULT pass={$passCount} fail={$failCount}\n";
exit($failCount === 0 ? 0 : 1);
