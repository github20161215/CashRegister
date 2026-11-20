<?php

declare(strict_types=1);

/**
 * 退菜/撤单/结账后退款统一冲减集成测试（隔离库）。
 *
 * 覆盖问题 2 起；后续问题按 2 → 3 → 1 顺序追加场景。
 * 前置：LICENSE_TEST_DSN 指向已执行 schema.sql + 20261031_01_order_reversal.sql
 *       + 20261119_01_order_cancel_audit.sql 的空库（撤单现在强制写结构化审计）。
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
use app\print\PrintPlanner;

$pdo = Yii::$app->db->getMasterPdo();
$shop = 'S-REV-T';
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

function callAction(TblgoodsController $controller, string $method, array $body): array
{
    Yii::$app->request->setRawBody(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    return $controller->{$method}();
}

function cleanupShop(PDO $pdo, string $shop): void
{
    foreach ([
        'DELETE FROM tbl_print_plan_items WHERE shop_code=:s',
        'DELETE FROM tbl_print_tasks WHERE shop_code=:s',
        'DELETE FROM tbl_print_events WHERE shop_code=:s',
        'DELETE FROM tbl_client_actions WHERE shop_code=:s',
        'DELETE FROM tbl_order_cancel_audits WHERE shop_code=:s',
        'DELETE FROM tbl_kds_tickets WHERE shop_code=:s',
        'DELETE FROM tbl_kds_devices WHERE shop_code=:s',
        'DELETE FROM tbl_pickups WHERE shop_code=:s',
        'DELETE FROM tbl_member_logs WHERE member_id IN (SELECT id FROM tbl_members WHERE shop_code=:s)',
        'DELETE FROM tbl_members WHERE shop_code=:s',
        'DELETE FROM tbl_member_level WHERE shop_code=:s',
        'DELETE FROM tbl_order_refund_items WHERE shop_code=:s',
        'DELETE FROM tbl_order_refunds WHERE shop_code=:s',
        'DELETE FROM tbl_order_payment WHERE shop_code=:s',
        'DELETE FROM tbl_stock_flows WHERE shop_code=:s',
        'DELETE FROM tbl_order_items WHERE shop_code=:s',
        'DELETE FROM tbl_orders WHERE shop_code=:s',
        'DELETE FROM tbl_tables WHERE shop_code=:s',
        'DELETE FROM tbl_products WHERE shop_code=:s',
        'DELETE FROM tbl_printers WHERE shop_code=:s',
        'DELETE FROM tbl_device_binds WHERE shop_code=:s',
        'DELETE FROM tbl_print_agent_heartbeat WHERE shop_code=:s',
        'DELETE FROM tbl_op_logs WHERE device=:s',
        'DELETE FROM tbl_cashiers WHERE shop_code=:s',
    ] as $sql) {
        execSql($pdo, $sql, [':s' => $shop]);
    }
}

function makeProduct(PDO $pdo, string $shop, string $name, float $stock = 100.0): int
{
    execSql($pdo,
        "INSERT INTO tbl_products(shop_code,code,name,category,price,stock_qty,use_stock,soldout,price_mode,stall_id)
         VALUES(:s,:code,:name,'测试',10.00,:stock,1,0,'unit',0)",
        [':s' => $shop, ':code' => 'P-' . bin2hex(random_bytes(3)), ':name' => $name, ':stock' => $stock]);
    return (int)$pdo->lastInsertId();
}

function makeOrder(PDO $pdo, string $shop, string $orderNo, string $tableNo, string $status, array $amounts = []): int
{
    execSql($pdo,
        "INSERT INTO tbl_orders(shop_code,OrderNo,TableNo,Status,Time,Cashier,Amount,Subtotal,Discount,
             ItemCount,QtyCount,Dishes,ServiceFee,PromoAmount,MemberDiscount,CouponDiscount)
         VALUES(:s,:no,:table,:st,:t,'测试',:amount,:sub,0,:items,:qty,'[]',0,0,0,0)",
        [
            ':s' => $shop, ':no' => $orderNo, ':table' => $tableNo, ':st' => $status,
            ':t' => date('Y-m-d H:i:s'), ':amount' => $amounts['amount'] ?? 0,
            ':sub' => $amounts['subtotal'] ?? 0, ':items' => $amounts['items'] ?? 0,
            ':qty' => $amounts['qty'] ?? 0,
        ]);
    return (int)$pdo->lastInsertId();
}

function makeItem(PDO $pdo, string $shop, int $orderId, int $productId, string $name, int $qty,
                  int $returnQty = 0, int $servedQty = 0, float $price = 10.0): int
{
    execSql($pdo,
        "INSERT INTO tbl_order_items(shop_code,order_id,product_id,product_name,price,qty,spec,
             served_qty,return_qty,refunded_qty,item_note)
         VALUES(:s,:o,:p,:name,:price,:qty,'微辣',:served,:ret,0,'不要葱')",
        [':s' => $shop, ':o' => $orderId, ':p' => $productId, ':name' => $name,
         ':price' => $price, ':qty' => $qty, ':served' => $servedQty, ':ret' => $returnQty]);
    return (int)$pdo->lastInsertId();
}

function makeKdsTicket(PDO $pdo, string $shop, int $orderId, string $orderNo, int $itemId, int $productId,
                       string $name, int $total, int $returnQty = 0, string $state = 'pending_prep'): int
{
    execSql($pdo,
        "INSERT INTO tbl_kds_tickets(shop_code,order_id,order_no,item_id,product_id,product_name,
             total_qty,done_qty,spec,taste,addon,item_note,table_no,state,return_qty,returned,return_notified)
         VALUES(:s,:o,:no,:item,:p,:name,:total,0,'微辣','','','不要葱','T-01',:state,:ret,:retd,1)",
        [':s' => $shop, ':o' => $orderId, ':no' => $orderNo, ':item' => $itemId,
         ':p' => $productId, ':name' => $name, ':total' => $total, ':state' => $state,
         ':ret' => $returnQty, ':retd' => $returnQty > 0 ? 1 : 0]);
    return (int)$pdo->lastInsertId();
}

function makeMenuPrinter(PDO $pdo, string $shop): int
{
    // 与生产一致：id=14 前台小票机，id=15 后厨网口机
    execSql($pdo,
        "INSERT INTO tbl_printers(id,shop_code,name,type,connection,address,local_name,enabled,is_default,status)
         VALUES(15,:s,'后厨','厨打机','网口','192.168.1.5:9100','',1,0,'在线')",
        [':s' => $shop]);
    execSql($pdo,
        "INSERT INTO tbl_printers(id,shop_code,name,type,connection,address,local_name,enabled,is_default,status,front_doc_types)
         VALUES(14,:s,'TP586L-A','小票机','USB','','TP586L-A',1,1,'在线',
                'settle,guest,recharge,refund_cancel,storage,shift')",
        [':s' => $shop]);
    execSql($pdo,
        "INSERT INTO tbl_print_agent_heartbeat(shop_code,machine_code,last_beat_at,created_at)
         VALUES(:s,'REVTEST01',:t,:t)",
        [':s' => $shop, ':t' => date('Y-m-d H:i:s')]);
    return 15;
}

function makePayment(PDO $pdo, string $shop, int $orderId, string $orderNo, float $amount,
                     int $seq = 1, string $method = 'cash'): void
{
    execSql($pdo,
        "INSERT INTO tbl_order_payment(shop_code,order_id,order_no,method,amount,status,paid_at,pay_seq)
         VALUES(:s,:o,:no,:method,:a,'success',:t,:seq)",
        [':s' => $shop, ':o' => $orderId, ':no' => $orderNo, ':method' => $method, ':a' => $amount,
         ':t' => date('Y-m-d H:i:s'), ':seq' => $seq]);
}

/** 历史退款行（origin 原路退回已停用，只能直接构造历史数据）。 */
function makeHistoricalRefund(PDO $pdo, string $shop, int $orderId, string $orderNo, float $amount,
                              string $fundMode = 'origin', string $type = 'partial'): int
{
    $now = date('Y-m-d H:i:s');
    execSql($pdo,
        "INSERT INTO tbl_order_refunds(shop_code,order_id,order_no,amount,refund_type,reason,fund_mode,status,
             requested_no,requested_name,requested_at,approved_no,approved_name,approved_at)
         VALUES(:s,:o,:no,:a,:type,'菜品问题',:mode,'已退款','REV-MGR','退菜测试店长',:t,'REV-MGR','退菜测试店长',:t)",
        [':s' => $shop, ':o' => $orderId, ':no' => $orderNo, ':a' => $amount,
         ':type' => $type, ':mode' => $fundMode, ':t' => $now]);
    return (int)$pdo->lastInsertId();
}

cleanupShop($pdo, $shop);
makeMenuPrinter($pdo, $shop);
execSql($pdo,
    "INSERT INTO tbl_device_binds(machine_code,shop_code,terminal_no,bind_code,device_name,bound_at,status,created_at)
     VALUES('REVTEST01',:s,'01','TEST','集成测试',:t,'正常',:t)",
    [':s' => $shop, ':t' => date('Y-m-d H:i:s')]);
execSql($pdo,
    "INSERT INTO tbl_cashiers(employee_no,name,phone,password_hash,return_password_hash,role,shop_code,status,token,token_expires_at)
     VALUES('REV-MGR','退菜测试店长','13900000000','x',:p,'店长',:s,'正常','rev-boss-token',:e)",
    [':p' => password_hash('4444', PASSWORD_DEFAULT), ':s' => $shop, ':e' => date('Y-m-d H:i:s', time() + 86400)]);
Yii::$app->request->headers->set('X-Machine-Code', 'REV-TEST-01');

$controller = new TblgoodsController('tblgoods', Yii::$app);

// ============================================================
// 场景 A：3 份先退 1 份，再整单撤单 → 库存只 +2，KDS 关闭，撤菜单一张
// ============================================================
$pid = makeProduct($pdo, $shop, '撤单测试菜', 100);
$orderA = makeOrder($pdo, $shop, 'REV-CANCEL-A', 'T-01', '进行中',
    ['amount' => 20, 'subtotal' => 20, 'items' => 1, 'qty' => 2]);
$itemA = makeItem($pdo, $shop, $orderA, $pid, '撤单测试菜', 3, 1);
execSql($pdo, "INSERT INTO tbl_tables(shop_code,TableNo,Area,Status,OrderId,Amount,OrderedCount)
               VALUES(:s,'T-01','测试区','用餐中',:o,20,2)", [':s' => $shop, ':o' => $orderA]);
$tableA = (int)$pdo->lastInsertId();
$kdsA = makeKdsTicket($pdo, $shop, $orderA, 'REV-CANCEL-A', $itemA, $pid, '撤单测试菜', 3, 1);

// 2026-11-19 起撤单必须可识别操作员（审计要求），此处使用已种子的店长账号
$cancelBody = ['orderId' => $orderA, 'tableId' => $tableA, 'reason' => '客人离店',
    'operatorNo' => 'REV-MGR', 'cancelPassword' => '4444', 'clientActionId' => 'test_cancel_a'];
$resA = callAction($controller, 'actionTableOrderCancel', $cancelBody);
check('撤单成功', !empty($resA['success']), json_encode($resA, JSON_UNESCAPED_UNICODE));
check('撤单后库存只回补未退的 2 份', (float)scalar($pdo,
    'SELECT stock_qty FROM tbl_products WHERE id=:p', [':p' => $pid]) === 102.0,
    'stock=' . scalar($pdo, 'SELECT stock_qty FROM tbl_products WHERE id=:p', [':p' => $pid]));
check('撤单后订单为已作废', (string)scalar($pdo,
    'SELECT Status FROM tbl_orders WHERE Id=:o', [':o' => $orderA]) === '已作废');
check('撤单后明细 return_qty 拉满为 3', (int)scalar($pdo,
    'SELECT return_qty FROM tbl_order_items WHERE id=:i', [':i' => $itemA]) === 3);
check('撤单后 KDS 票 return_qty=3/returned=1', (int)scalar($pdo,
    'SELECT return_qty FROM tbl_kds_tickets WHERE id=:t', [':t' => $kdsA]) === 3
    && (int)scalar($pdo, 'SELECT returned FROM tbl_kds_tickets WHERE id=:t', [':t' => $kdsA]) === 1);
check('撤单后桌台释放', (string)scalar($pdo,
    'SELECT Status FROM tbl_tables WHERE id=:t', [':t' => $tableA]) === '空闲');
$evA = $pdo->query("SELECT * FROM tbl_print_events WHERE shop_code='{$shop}' AND event_type='cancel'")->fetch(PDO::FETCH_ASSOC);
check('撤单生成一张 cancel 打印事件', $evA !== false);
$payloadA = $evA ? json_decode((string)$evA['payload'], true) : [];
check('撤单事件只含未退的 2 份', (int)($payloadA['lines'][0]['qty'] ?? 0) === 2,
    json_encode($payloadA['lines'] ?? null, JSON_UNESCAPED_UNICODE));
check('撤单事件携带原因/操作员/原单号', ($payloadA['reason'] ?? '') === '客人离店'
    && ($payloadA['operatorName'] ?? '') !== '' && ($payloadA['bizRef']['bizNo'] ?? '') === 'REV-CANCEL-A');

// 同一动作重试：库存/事件/状态均不再变化
$resA2 = callAction($controller, 'actionTableOrderCancel', $cancelBody);
check('同一撤单请求重试返回成功快照', !empty($resA2['success']));
check('撤单重试库存仍为 102', (float)scalar($pdo,
    'SELECT stock_qty FROM tbl_products WHERE id=:p', [':p' => $pid]) === 102.0);
check('撤单重试仍只有一张撤单事件', (int)scalar($pdo,
    "SELECT COUNT(*) FROM tbl_print_events WHERE shop_code=:s AND event_type='cancel'", [':s' => $shop]) === 1);

// 打印计划：生成后厨任务
$planner = new PrintPlanner();
$plan = $planner->planEvent($pdo, $evA);
check('撤单事件可被 Planner 规划', ($plan['status'] ?? '') === 'planned', json_encode($plan, JSON_UNESCAPED_UNICODE));
$taskA = $pdo->query("SELECT * FROM tbl_print_tasks WHERE shop_code='{$shop}' AND doc_type='cancel' AND route='net' ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
check('撤单生成后厨打印任务', $taskA !== false);
check('撤单打印任务目标为后厨网口机', $taskA && $taskA['route'] === 'net'
    && $taskA['target_ip'] === '192.168.1.5' && (int)$taskA['target_port'] === 9100,
    $taskA ? json_encode([$taskA['route'], $taskA['target_ip'], $taskA['target_port']]) : '');
$taskAFront = $pdo->query("SELECT * FROM tbl_print_tasks WHERE shop_code='{$shop}' AND doc_type='cancel'
    AND ref='REV-CANCEL-A' AND route='local'")->fetch(PDO::FETCH_ASSOC);
check('撤单同时生成前台 local 退/撤菜单任务', $taskAFront && (int)$taskAFront['printer_id'] === 14
    && $taskAFront['local_name'] === 'TP586L-A' && $taskAFront['target_agent_id'] === 'REVTEST01',
    $taskAFront ? json_encode([$taskAFront['route'], $taskAFront['printer_id'], $taskAFront['local_name']]) : 'missing');

// ============================================================
// 场景 B：打印事件写失败 → 整单事务回滚（订单/库存/KDS 不变）
// ============================================================
$pidB = makeProduct($pdo, $shop, '事务回滚菜', 50);
$orderB = makeOrder($pdo, $shop, 'REV-CANCEL-B', 'T-02', '进行中',
    ['amount' => 30, 'subtotal' => 30, 'items' => 1, 'qty' => 3]);
$itemB = makeItem($pdo, $shop, $orderB, $pidB, '事务回滚菜', 3, 0);
$kdsB = makeKdsTicket($pdo, $shop, $orderB, 'REV-CANCEL-B', $itemB, $pidB, '事务回滚菜', 3);
$failBase = 'test_cancel_rollback';
// M4 起退菜/撤单事件幂等键为 <clientActionId>#return-can#v<configVersion>#<orderId>。
$failReq = $failBase . '#return-can#v1#' . $orderB;
execSql($pdo,
    "INSERT INTO tbl_print_events(shop_code,request_id,event_id,event_type,source_code,biz_type,biz_no,
         order_id,payload,payload_hash,plan_status,created_at)
     VALUES(:s,:rid,'ev_dup','cancel','pos','order','REV-CANCEL-B',:o,'{}','x','skipped',:t)",
    [':s' => $shop, ':rid' => $failReq, ':o' => $orderB, ':t' => date('Y-m-d H:i:s')]);
$resB = callAction($controller, 'actionTableOrderCancel', [
    'orderId' => $orderB, 'reason' => '回滚测试', 'operatorNo' => 'REV-MGR',
    'cancelPassword' => '4444', 'clientActionId' => $failBase,
]);
check('打印事件冲突时撤单失败', empty($resB['success']), json_encode($resB, JSON_UNESCAPED_UNICODE));
check('打印失败时订单仍为进行中', (string)scalar($pdo,
    'SELECT Status FROM tbl_orders WHERE Id=:o', [':o' => $orderB]) === '进行中');
check('打印失败时库存不变', (float)scalar($pdo,
    'SELECT stock_qty FROM tbl_products WHERE id=:p', [':p' => $pidB]) === 50.0);
check('打印失败时明细 return_qty 不变', (int)scalar($pdo,
    'SELECT return_qty FROM tbl_order_items WHERE id=:i', [':i' => $itemB]) === 0);
check('打印失败时 KDS 票未被关闭', (int)scalar($pdo,
    'SELECT return_qty FROM tbl_kds_tickets WHERE id=:t', [':t' => $kdsB]) === 0);

// ============================================================
// 场景 C：先退 1 份结算，再整单退款 → 只按剩余 2 份回库，退款明细/打印各一次
// ============================================================
$pidC = makeProduct($pdo, $shop, '整单退款菜', 100);
$orderC = makeOrder($pdo, $shop, 'REV-REFUND-C', 'T-03', '已结账',
    ['amount' => 20, 'subtotal' => 30, 'items' => 1, 'qty' => 2]);
$itemC = makeItem($pdo, $shop, $orderC, $pidC, '整单退款菜', 3, 1);
makePayment($pdo, $shop, $orderC, 'REV-REFUND-C', 20);
$kdsC = makeKdsTicket($pdo, $shop, $orderC, 'REV-REFUND-C', $itemC, $pidC, '整单退款菜', 3, 1);
$refundBodyC = [
    'orderId' => $orderC, 'reason' => '顾客取消', 'reasonText' => '整单不要了',
    'fundMode' => 'cash', 'operatorNo' => 'REV-MGR', 'clientActionId' => 'test_refund_c',
];
$resC = callAction($controller, 'actionPosOrderRefund', $refundBodyC);
check('整单退款成功', !empty($resC['success']), json_encode($resC, JSON_UNESCAPED_UNICODE));
check('整单退款只回补剩余 2 份', (float)scalar($pdo,
    'SELECT stock_qty FROM tbl_products WHERE id=:p', [':p' => $pidC]) === 102.0,
    'stock=' . scalar($pdo, 'SELECT stock_qty FROM tbl_products WHERE id=:p', [':p' => $pidC]));
check('整单退款金额=实收 20', abs((float)scalar($pdo,
    'SELECT amount FROM tbl_order_refunds WHERE order_id=:o', [':o' => $orderC]) - 20.0) < 0.001);
check('整单退款明细 qty=2', (int)scalar($pdo,
    'SELECT qty FROM tbl_order_refund_items WHERE order_id=:o', [':o' => $orderC]) === 2);
check('整单退款订单状态=已退单', (string)scalar($pdo,
    'SELECT Status FROM tbl_orders WHERE Id=:o', [':o' => $orderC]) === '已退单');
check('整单退款订单 RefundAmount=20', abs((float)scalar($pdo,
    'SELECT RefundAmount FROM tbl_orders WHERE Id=:o', [':o' => $orderC]) - 20.0) < 0.001);
check('整单退款 KDS return_qty=3', (int)scalar($pdo,
    'SELECT return_qty FROM tbl_kds_tickets WHERE id=:t', [':t' => $kdsC]) === 3);
$evC = $pdo->query("SELECT * FROM tbl_print_events WHERE shop_code='{$shop}' AND event_type='refund' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
check('整单退款生成退菜单打印事件', $evC !== false);
$payloadC = $evC ? json_decode((string)$evC['payload'], true) : [];
check('退菜单只含本次退的 2 份', (int)($payloadC['lines'][0]['qty'] ?? 0) === 2);
check('退菜单包含原因与菜品备注', ($payloadC['reason'] ?? '') !== '' && ($payloadC['lines'][0]['itemNote'] ?? '') === '不要葱');
// Planner 必须支持 refund，并生成后厨退菜单任务
$planC = $evC ? (new \app\print\PrintPlanner())->planEvent($pdo, $evC) : null;
$taskC = $pdo->query("SELECT * FROM tbl_print_tasks WHERE shop_code='{$shop}' AND doc_type='refund'
                      AND ref='REV-REFUND-C' AND route='net' ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
check('refund 事件可被 Planner 生成后厨退菜单任务', $taskC !== false
    && $taskC['route'] === 'net' && $taskC['target_ip'] === '192.168.1.5'
    && (int)$taskC['target_port'] === 9100,
    $taskC ? json_encode([$taskC['route'], $taskC['target_ip'], $taskC['target_port']]) : 'missing');
$taskCFront = $pdo->query("SELECT * FROM tbl_print_tasks WHERE shop_code='{$shop}' AND doc_type='refund'
    AND ref='REV-REFUND-C' AND route='local'")->fetch(PDO::FETCH_ASSOC);
check('refund 事件同时生成前台 local 退菜单任务', $taskCFront && (int)$taskCFront['printer_id'] === 14
    && $taskCFront['local_name'] === 'TP586L-A' && $taskCFront['target_agent_id'] === 'REVTEST01',
    $taskCFront ? json_encode([$taskCFront['route'], $taskCFront['printer_id'], $taskCFront['local_name']]) : 'missing');
$resC2 = callAction($controller, 'actionPosOrderRefund', $refundBodyC);
check('整单退款重试返回成功快照', !empty($resC2['success']));
check('整单退款重试库存仍为 102', (float)scalar($pdo,
    'SELECT stock_qty FROM tbl_products WHERE id=:p', [':p' => $pidC]) === 102.0);
check('整单退款重试只有一条退款记录', (int)scalar($pdo,
    'SELECT COUNT(*) FROM tbl_order_refunds WHERE order_id=:o', [':o' => $orderC]) === 1);

// ============================================================
// 场景 D：结账后连续 3 次部分退款（每次 1 份）→ 金额/库存/KDS 逐次累计
// ============================================================
$pidD = makeProduct($pdo, $shop, '部分退款菜', 100);
$orderD = makeOrder($pdo, $shop, 'REV-REFUND-D', 'T-04', '已结账',
    ['amount' => 30, 'subtotal' => 30, 'items' => 1, 'qty' => 3]);
$itemD = makeItem($pdo, $shop, $orderD, $pidD, '部分退款菜', 3);
makePayment($pdo, $shop, $orderD, 'REV-REFUND-D', 30);
$kdsD = makeKdsTicket($pdo, $shop, $orderD, 'REV-REFUND-D', $itemD, $pidD, '部分退款菜', 3);
$amountsD = [];
for ($n = 1; $n <= 3; $n++) {
    $resD = callAction($controller, 'actionPosOrderRefund', [
        'orderId' => $orderD, 'reason' => '菜品问题', 'reasonText' => '第' . $n . '次部分退款',
        'fundMode' => 'cash', 'operatorNo' => 'REV-MGR',
        'items' => [['itemId' => $itemD, 'qty' => 1]],
        'clientActionId' => 'test_refund_d_' . $n,
    ]);
    check('第 ' . $n . ' 次部分退款成功', !empty($resD['success']), json_encode($resD, JSON_UNESCAPED_UNICODE));
    $amountsD[] = round((float)($resD['data']['amount'] ?? 0), 2);
}
check('3 次部分退款金额各 10', $amountsD === [10.0, 10.0, 10.0], json_encode($amountsD));
check('3 次部分退款库存累计 +3', (float)scalar($pdo,
    'SELECT stock_qty FROM tbl_products WHERE id=:p', [':p' => $pidD]) === 103.0);
check('3 次部分退款后 order.refunded_qty=3', (int)scalar($pdo,
    'SELECT refunded_qty FROM tbl_order_items WHERE id=:i', [':i' => $itemD]) === 3);
check('3 次部分退款后订单=已退单', (string)scalar($pdo,
    'SELECT Status FROM tbl_orders WHERE Id=:o', [':o' => $orderD]) === '已退单');
check('3 次部分退款后 RefundAmount=30', abs((float)scalar($pdo,
    'SELECT RefundAmount FROM tbl_orders WHERE Id=:o', [':o' => $orderD]) - 30.0) < 0.001);
check('3 条退款记录/3 条退款明细', (int)scalar($pdo,
    'SELECT COUNT(*) FROM tbl_order_refunds WHERE order_id=:o', [':o' => $orderD]) === 3
    && (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_order_refund_items WHERE order_id=:o', [':o' => $orderD]) === 3);
check('3 次退款 KDS return_qty=3', (int)scalar($pdo,
    'SELECT return_qty FROM tbl_kds_tickets WHERE id=:t', [':t' => $kdsD]) === 3);
check('3 次退款生成 3 张退菜单事件', (int)scalar($pdo,
    "SELECT COUNT(*) FROM tbl_print_events WHERE shop_code=:s AND event_type='refund'
       AND JSON_EXTRACT(payload,'$.bizRef.bizNo')='REV-REFUND-D'", [':s' => $shop]) === 3);

// ============================================================
// 场景 E：折扣+服务费订单部分退款，按实收净额按行权重分摊
// ============================================================
$pidE1 = makeProduct($pdo, $shop, '折扣菜A', 100);
$pidE2 = makeProduct($pdo, $shop, '折扣菜B', 100);
$orderE = makeOrder($pdo, $shop, 'REV-REFUND-E', 'T-05', '已结账',
    ['amount' => 200, 'subtotal' => 200, 'items' => 2, 'qty' => 4]);
$itemE1 = makeItem($pdo, $shop, $orderE, $pidE1, '折扣菜A', 2, 0, 0, 50.0);
$itemE2 = makeItem($pdo, $shop, $orderE, $pidE2, '折扣菜B', 2, 0, 0, 50.0);
execSql($pdo, "UPDATE tbl_orders SET ServiceFee=10, PromoAmount=10, MemberDiscount=5, CouponDiscount=5
                WHERE Id=:o", [':o' => $orderE]);
makePayment($pdo, $shop, $orderE, 'REV-REFUND-E', 90);
$resE = callAction($controller, 'actionPosOrderRefund', [
    'orderId' => $orderE, 'reason' => '上错菜', 'fundMode' => 'cash', 'operatorNo' => 'REV-MGR',
    'items' => [['itemId' => $itemE1, 'qty' => 1]],
    'clientActionId' => 'test_refund_e_1',
]);
check('折扣订单部分退款 1 份成功', !empty($resE['success']), json_encode($resE, JSON_UNESCAPED_UNICODE));
check('折扣订单退款按实收权重=22.5', abs((float)($resE['data']['amount'] ?? 0) - 22.5) < 0.001,
    'amount=' . ($resE['data']['amount'] ?? 'missing'));
$resE2 = callAction($controller, 'actionPosOrderRefund', [
    'orderId' => $orderE, 'reason' => '顾客取消', 'fundMode' => 'cash', 'operatorNo' => 'REV-MGR',
    'items' => [['itemId' => $itemE1, 'qty' => 1], ['itemId' => $itemE2, 'qty' => 2]],
    'clientActionId' => 'test_refund_e_2',
]);
check('剩余全部退款成功', !empty($resE2['success']), json_encode($resE2, JSON_UNESCAPED_UNICODE));
check('剩余退款金额=67.5（合计 90）', abs((float)($resE2['data']['amount'] ?? 0) - 67.5) < 0.001,
    'amount=' . ($resE2['data']['amount'] ?? 'missing'));
check('折扣订单退款合计=实收 90', abs((float)scalar($pdo,
    'SELECT RefundAmount FROM tbl_orders WHERE Id=:o', [':o' => $orderE]) - 90.0) < 0.001,
    'refund=' . scalar($pdo, 'SELECT RefundAmount FROM tbl_orders WHERE Id=:o', [':o' => $orderE]));

// ============================================================
// 场景 F：进行中退菜 → 库存 +1、订单剩 2、KDS 剩 2、退菜单一张
// ============================================================
$pidF = makeProduct($pdo, $shop, '进行中退菜', 100);
$orderF = makeOrder($pdo, $shop, 'REV-RETURN-F', 'T-06', '进行中',
    ['amount' => 30, 'subtotal' => 30, 'items' => 1, 'qty' => 3]);
$itemF = makeItem($pdo, $shop, $orderF, $pidF, '进行中退菜', 3);
$kdsF = makeKdsTicket($pdo, $shop, $orderF, 'REV-RETURN-F', $itemF, $pidF, '进行中退菜', 3);
$retBodyF = [
    'orderId' => $orderF, 'itemId' => $itemF, 'qty' => 1, 'reason' => '顾客改单',
    'operatorNo' => 'REV-MGR', 'clientActionId' => 'test_return_f',
];
$resF = callAction($controller, 'actionOrderItemReturn', $retBodyF);
check('进行中退菜成功', !empty($resF['success']), json_encode($resF, JSON_UNESCAPED_UNICODE));
check('进行中退菜库存 +1', (float)scalar($pdo,
    'SELECT stock_qty FROM tbl_products WHERE id=:p', [':p' => $pidF]) === 101.0);
check('进行中退菜订单金额剩 20', abs((float)scalar($pdo,
    'SELECT Amount FROM tbl_orders WHERE Id=:o', [':o' => $orderF]) - 20.0) < 0.001);
check('进行中退菜 KDS 剩 2', (int)scalar($pdo,
    'SELECT total_qty - done_qty - return_qty FROM tbl_kds_tickets WHERE id=:t', [':t' => $kdsF]) === 2
    && (int)scalar($pdo, 'SELECT return_qty FROM tbl_kds_tickets WHERE id=:t', [':t' => $kdsF]) === 1);
$evF = $pdo->query("SELECT * FROM tbl_print_events WHERE shop_code='{$shop}' AND event_type='refund'
                    ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
check('进行中退菜生成退菜单', $evF !== false);
$payloadF = $evF ? json_decode((string)$evF['payload'], true) : [];
check('进行中退菜单数量/原因/备注完整', (int)($payloadF['lines'][0]['qty'] ?? 0) === 1
    && ($payloadF['reason'] ?? '') === '顾客改单' && ($payloadF['lines'][0]['itemNote'] ?? '') === '不要葱');
$resF2 = callAction($controller, 'actionOrderItemReturn', $retBodyF);
check('同一退菜请求重试返回成功快照', !empty($resF2['success']));
check('退菜重试库存仍为 101', (float)scalar($pdo,
    'SELECT stock_qty FROM tbl_products WHERE id=:p', [':p' => $pidF]) === 101.0);
check('退菜重试只有一张退菜单', (int)scalar($pdo,
    "SELECT COUNT(*) FROM tbl_print_events WHERE shop_code=:s AND event_type='refund'
       AND JSON_EXTRACT(payload,'$.bizRef.bizNo')='REV-RETURN-F'", [':s' => $shop]) === 1);

// ============================================================
// 场景 G：已上 1 份的 3 份菜最多退 2 份；超退拒绝且无副作用
// ============================================================
$pidG = makeProduct($pdo, $shop, '已上菜退菜', 50);
$orderG = makeOrder($pdo, $shop, 'REV-RETURN-G', 'T-07', '进行中',
    ['amount' => 30, 'subtotal' => 30, 'items' => 1, 'qty' => 3]);
$itemG = makeItem($pdo, $shop, $orderG, $pidG, '已上菜退菜', 3, 0, 1);
makeKdsTicket($pdo, $shop, $orderG, 'REV-RETURN-G', $itemG, $pidG, '已上菜退菜', 3);
$over = callAction($controller, 'actionOrderItemReturn', [
    'orderId' => $orderG, 'itemId' => $itemG, 'qty' => 3, 'reason' => '超退测试',
    'operatorNo' => 'REV-MGR', 'clientActionId' => 'test_return_g_over',
]);
check('已上 1 份后退 3 份被拒绝', empty($over['success']), json_encode($over, JSON_UNESCAPED_UNICODE));
check('超退拒绝后库存不变', (float)scalar($pdo,
    'SELECT stock_qty FROM tbl_products WHERE id=:p', [':p' => $pidG]) === 50.0);
check('超退拒绝后 return_qty 不变', (int)scalar($pdo,
    'SELECT return_qty FROM tbl_order_items WHERE id=:i', [':i' => $itemG]) === 0);
$okG = callAction($controller, 'actionOrderItemReturn', [
    'orderId' => $orderG, 'itemId' => $itemG, 'qty' => 2, 'reason' => '未上的退掉',
    'operatorNo' => 'REV-MGR', 'clientActionId' => 'test_return_g_ok',
]);
check('已上 1 份后可退未上的 2 份', !empty($okG['success']), json_encode($okG, JSON_UNESCAPED_UNICODE));
check('后 2 份退完 KDS 剩 1（已上的那份仍保留）', (int)scalar($pdo,
    'SELECT total_qty - done_qty - return_qty FROM tbl_kds_tickets WHERE order_id=:o', [':o' => $orderG]) === 1);
check('后 2 份退完库存 +2', (float)scalar($pdo,
    'SELECT stock_qty FROM tbl_products WHERE id=:p', [':p' => $pidG]) === 52.0);
$again = callAction($controller, 'actionOrderItemReturn', [
    'orderId' => $orderG, 'itemId' => $itemG, 'qty' => 1, 'reason' => '再退已上',
    'operatorNo' => 'REV-MGR', 'clientActionId' => 'test_return_g_again',
]);
check('已上桌部分不能再退', empty($again['success']));

// ============================================================
// 场景 H：H5 下单客单 → route=local / printer_id=14 / TP586L-A，不落后厨
// ============================================================
$pidH = makeProduct($pdo, $shop, 'H5客单菜', 100);
$orderH = makeOrder($pdo, $shop, 'REV-GUEST-H', '', '进行中',
    ['amount' => 0, 'subtotal' => 0, 'items' => 0, 'qty' => 0]);
$resH = callAction($controller, 'actionTableOrderSubmit', [
    'orderId' => $orderH,
    'device' => 'H5扫码点餐',
    'items' => [['productId' => $pidH, 'qty' => 2]],
    'clientActionId' => 'test_guest_h',
]);
check('H5 下单成功', !empty($resH['success']), json_encode($resH, JSON_UNESCAPED_UNICODE));
$guestEvent = $pdo->query("SELECT * FROM tbl_print_events WHERE shop_code='{$shop}' AND event_type='guest'
                           AND JSON_EXTRACT(payload,'$.bizRef.bizNo')='REV-GUEST-H'")->fetch(PDO::FETCH_ASSOC);
check('H5 下单生成 guest 打印事件', $guestEvent !== false);
$makeEvent = $pdo->query("SELECT * FROM tbl_print_events WHERE shop_code='{$shop}' AND event_type='make'
                          AND JSON_EXTRACT(payload,'$.bizRef.bizNo')='REV-GUEST-H'")->fetch(PDO::FETCH_ASSOC);
check('H5 下单同时生成后厨 make 事件', $makeEvent !== false);
$plannerH = new PrintPlanner();
if ($guestEvent) $plannerH->planEvent($pdo, $guestEvent);
if ($makeEvent) $plannerH->planEvent($pdo, $makeEvent);
$taskGuest = $pdo->query("SELECT * FROM tbl_print_tasks WHERE shop_code='{$shop}' AND doc_type='guest'")->fetch(PDO::FETCH_ASSOC);
check('H5 客单任务 route=local', $taskGuest && $taskGuest['route'] === 'local',
    $taskGuest ? json_encode([$taskGuest['route'], $taskGuest['printer_id']]) : 'missing');
check('H5 客单任务 printer_id=14 / local_name=TP586L-A',
    $taskGuest && (int)$taskGuest['printer_id'] === 14 && $taskGuest['local_name'] === 'TP586L-A',
    $taskGuest ? json_encode([$taskGuest['printer_id'], $taskGuest['local_name']]) : 'missing');
check('H5 客单任务绑定收银代理 REVTEST01', $taskGuest && $taskGuest['target_agent_id'] === 'REVTEST01',
    $taskGuest ? 'agent=' . $taskGuest['target_agent_id'] : 'missing');
check('H5 客单任务不落 192.168.1.5:9100', $taskGuest && $taskGuest['target_ip'] !== '192.168.1.5'
    && (int)$taskGuest['target_port'] !== 9100);
$taskMake = $pdo->query("SELECT * FROM tbl_print_tasks WHERE shop_code='{$shop}' AND doc_type='make'")->fetch(PDO::FETCH_ASSOC);
check('后厨 make 任务仍落 192.168.1.5:9100', $taskMake
    && $taskMake['route'] === 'net' && $taskMake['target_ip'] === '192.168.1.5'
    && (int)$taskMake['target_port'] === 9100,
    $taskMake ? json_encode([$taskMake['route'], $taskMake['target_ip'], $taskMake['target_port']]) : 'missing');

// 收银代理离线：USB 前台机必须明确 no_front_agent，不得改投后厨
execSql($pdo, 'DELETE FROM tbl_print_agent_heartbeat WHERE shop_code=:s', [':s' => $shop]);
$orderH2 = makeOrder($pdo, $shop, 'REV-GUEST-H2', '', '进行中',
    ['amount' => 0, 'subtotal' => 0, 'items' => 0, 'qty' => 0]);
$resH2 = callAction($controller, 'actionTableOrderSubmit', [
    'orderId' => $orderH2, 'device' => 'H5扫码点餐',
    'items' => [['productId' => $pidH, 'qty' => 1]], 'clientActionId' => 'test_guest_h2',
]);
check('代理离线时 H5 下单仍成功', !empty($resH2['success']), json_encode($resH2, JSON_UNESCAPED_UNICODE));
$guestEvent2 = $pdo->query("SELECT * FROM tbl_print_events WHERE shop_code='{$shop}' AND event_type='guest'
                            AND JSON_EXTRACT(payload,'$.bizRef.bizNo')='REV-GUEST-H2'")->fetch(PDO::FETCH_ASSOC);
$planH2 = $guestEvent2 ? $plannerH->planEvent($pdo, $guestEvent2) : null;
$eventRowH2 = $guestEvent2 ? $pdo->query('SELECT plan_status, plan_error FROM tbl_print_events WHERE id=' . (int)$guestEvent2['id'])->fetch(PDO::FETCH_ASSOC) : null;
check('代理离线时客单明确 no_front_agent', $eventRowH2 && $eventRowH2['plan_status'] === 'skipped'
    && $eventRowH2['plan_error'] === 'no_front_agent',
    $eventRowH2 ? json_encode($eventRowH2) : 'missing event');
$guestTask2 = $pdo->query("SELECT COUNT(*) FROM tbl_print_tasks WHERE shop_code='{$shop}'
                            AND ref='REV-GUEST-H2'")->fetchColumn();
check('代理离线时不创建任何客单任务（尤其不落 192.168.1.5）', (int)$guestTask2 === 0,
    'tasks=' . $guestTask2);

// ============================================================
// 场景 I：H5 菜品备注 → item_note → 详情/KDS/客单全部可见
// ============================================================
execSql($pdo,
    "INSERT INTO tbl_print_agent_heartbeat(shop_code,machine_code,last_beat_at,created_at)
     VALUES(:s,'REVTEST01',:t,:t)
     ON DUPLICATE KEY UPDATE last_beat_at=VALUES(last_beat_at)",
    [':s' => $shop, ':t' => date('Y-m-d H:i:s')]);
$pidI = makeProduct($pdo, $shop, '备注测试菜', 100);
$orderI = makeOrder($pdo, $shop, 'REV-NOTE-I', '', '进行中',
    ['amount' => 0, 'subtotal' => 0, 'items' => 0, 'qty' => 0]);
$resI = callAction($controller, 'actionTableOrderSubmit', [
    'orderId' => $orderI, 'device' => 'H5扫码点餐',
    'items' => [['productId' => $pidI, 'qty' => 1, 'remark' => '不要香菜']],
    'clientActionId' => 'test_note_i',
]);
check('带备注 H5 下单成功', !empty($resI['success']), json_encode($resI, JSON_UNESCAPED_UNICODE));
$itemI = (int)scalar($pdo, 'SELECT id FROM tbl_order_items WHERE order_id=:o ORDER BY id ASC LIMIT 1', [':o' => $orderI]);
check('备注独立落 item_note', (string)scalar($pdo,
    'SELECT item_note FROM tbl_order_items WHERE id=:i', [':i' => $itemI]) === '不要香菜');
$makeEventI = $pdo->query("SELECT * FROM tbl_print_events WHERE shop_code='{$shop}' AND event_type='make'
                           AND JSON_EXTRACT(payload,'$.bizRef.bizNo')='REV-NOTE-I'")->fetch(PDO::FETCH_ASSOC);
$payloadMI = $makeEventI ? json_decode((string)$makeEventI['payload'], true) : [];
check('制作单事件带 itemNote', ($payloadMI['lines'][0]['itemNote'] ?? '') === '不要香菜');
$detailI = callAction($controller, 'actionTableOrderDetail', ['orderId' => $orderI]);
check('订单详情返回 itemNote', !empty($detailI['success'])
    && ($detailI['data']['items'][0]['itemNote'] ?? '') === '不要香菜',
    json_encode($detailI['data']['items'][0] ?? null, JSON_UNESCAPED_UNICODE));
// KDS 轮询建票时写入 item_note
execSql($pdo, "INSERT INTO tbl_kds_devices(shop_code,device_code,name,modes,range_hours,login_token,status)
               VALUES(:s,'NOTE-KDS','备注KDS','prep,cook',24,'note-token',1)",
    [':s' => $shop]);
Yii::$app->request->headers->set('X-Kds-Token', 'note-token');
Yii::$app->request->headers->set('X-Machine-Code', 'NOTE-KDS');
callAction($controller, 'actionKdsPoll', []);
check('KDS 建票写入 item_note', (string)scalar($pdo,
    'SELECT item_note FROM tbl_kds_tickets WHERE item_id=:i', [':i' => $itemI]) === '不要香菜');
Yii::$app->request->headers->set('X-Machine-Code', 'REV-TEST-01');
Yii::$app->request->headers->remove('X-Kds-Token');
// 客单实际打印载荷（local receipt_json）包含备注
$guestEventI = $pdo->query("SELECT * FROM tbl_print_events WHERE shop_code='{$shop}' AND event_type='guest'
                             AND JSON_EXTRACT(payload,'$.bizRef.bizNo')='REV-NOTE-I'")->fetch(PDO::FETCH_ASSOC);
if ($guestEventI) (new PrintPlanner())->planEvent($pdo, $guestEventI);
$guestTaskI = $pdo->query("SELECT * FROM tbl_print_tasks WHERE shop_code='{$shop}' AND doc_type='guest'
                            AND ref='REV-NOTE-I'")->fetch(PDO::FETCH_ASSOC);
$guestPayloadI = $guestTaskI ? json_decode((string)$guestTaskI['payload'], true) : [];
check('客单打印载荷包含菜品备注', ($guestPayloadI['items'][0]['note'] ?? '') === '不要香菜',
    json_encode($guestPayloadI['items'][0] ?? null, JSON_UNESCAPED_UNICODE));

// ============================================================
// 场景 J：订单详情区分顾客实交/找零/会员抵扣/优惠/实际收入（多笔支付）
// ============================================================
$pidJ1 = makeProduct($pdo, $shop, '支付明细A', 100);
$pidJ2 = makeProduct($pdo, $shop, '支付明细B', 100);
$orderJ = makeOrder($pdo, $shop, 'REV-PAY-J', 'T-08', '已结账',
    ['amount' => 200, 'subtotal' => 200, 'items' => 2, 'qty' => 4]);
$itemJ1 = makeItem($pdo, $shop, $orderJ, $pidJ1, '支付明细A', 2, 0, 0, 50.0);
$itemJ2 = makeItem($pdo, $shop, $orderJ, $pidJ2, '支付明细B', 2, 0, 0, 50.0);
execSql($pdo, "UPDATE tbl_orders SET ServiceFee=10, PromoAmount=10, MemberDiscount=10, CouponDiscount=10
                WHERE Id=:o", [':o' => $orderJ]);
execSql($pdo,
    "INSERT INTO tbl_order_payment(shop_code,order_id,order_no,method,amount,balance_used,change_amount,
         status,paid_at,pay_seq)
     VALUES(:s,:o,'REV-PAY-J','cash',100,30,20,'success',:t,1)",
    [':s' => $shop, ':o' => $orderJ, ':t' => date('Y-m-d H:i:s')]);
execSql($pdo,
    "INSERT INTO tbl_order_payment(shop_code,order_id,order_no,method,amount,balance_used,change_amount,
         status,paid_at,pay_seq)
     VALUES(:s,:o,'REV-PAY-J','scan',50,0,0,'success',:t,2)",
    [':s' => $shop, ':o' => $orderJ, ':t' => date('Y-m-d H:i:s')]);
$detailJ = callAction($controller, 'actionPosOrderDetail', ['id' => $orderJ]);
$dJ = $detailJ['data'] ?? [];
check('详情返回应收合计 180', abs((float)($dJ['payableTotal'] ?? 0) - 180.0) < 0.001,
    json_encode(['payableTotal' => $dJ['payableTotal'] ?? null]));
check('详情顾客实交=170（含找零）', abs((float)($dJ['tenderedTotal'] ?? 0) - 170.0) < 0.001,
    'tendered=' . ($dJ['tenderedTotal'] ?? 'null'));
check('详情找零=20', abs((float)($dJ['changeTotal'] ?? 0) - 20.0) < 0.001);
check('详情会员余额抵扣=30', abs((float)($dJ['balanceUsedTotal'] ?? 0) - 30.0) < 0.001);
check('详情优惠合计=30', abs((float)($dJ['discountTotal'] ?? 0) - 30.0) < 0.001);
check('详情实际收入=180', abs((float)($dJ['actualIncome'] ?? 0) - 180.0) < 0.001,
    'income=' . ($dJ['actualIncome'] ?? 'null'));
check('详情多笔支付且逐笔有实交/找零/入账', count($dJ['payments'] ?? []) === 2
    && abs((float)($dJ['payments'][0]['tenderedAmount'] ?? 0) - 120.0) < 0.001
    && abs((float)($dJ['payments'][0]['actualIncome'] ?? 0) - 130.0) < 0.001);
check('详情返回可部分退款的明细', count($dJ['items'] ?? []) === 2
    && (int)($dJ['items'][0]['effectiveQty'] ?? 0) === 2);
$resJ = callAction($controller, 'actionPosOrderRefund', [
    'orderId' => $orderJ, 'reason' => '菜品问题', 'fundMode' => 'cash', 'operatorNo' => 'REV-MGR',
    'items' => [['itemId' => $itemJ1, 'qty' => 1]], 'clientActionId' => 'test_pay_j_refund',
]);
check('支付明细订单部分退款成功', !empty($resJ['success']), json_encode($resJ, JSON_UNESCAPED_UNICODE));
$detailJ2 = callAction($controller, 'actionPosOrderDetail', ['id' => $orderJ]);
$dJ2 = $detailJ2['data'] ?? [];
check('详情退款合计=45（1/4 权重）', abs((float)($dJ2['refundedTotal'] ?? 0) - 45.0) < 0.001,
    'refunded=' . ($dJ2['refundedTotal'] ?? 'null'));
check('详情净收入=135（实际收入180-退款45）', abs((float)($dJ2['netIncome'] ?? 0) - 135.0) < 0.001);
check('详情返回退款记录与退款明细', count($dJ2['refunds'] ?? []) === 1
    && count($dJ2['refundItems'] ?? []) === 1 && (int)($dJ2['refundItems'][0]['qty'] ?? 0) === 1);

// ============================================================
// 场景 K：再次扫码读取旧菜（只读）→ 只提交新菜，不重复旧菜
// ============================================================
$pidK1 = makeProduct($pdo, $shop, '旧菜', 100);
$pidK2 = makeProduct($pdo, $shop, '新加菜', 100);
$orderK = makeOrder($pdo, $shop, 'REV-RESCAN-K', 'T-09', '进行中',
    ['amount' => 20, 'subtotal' => 20, 'items' => 1, 'qty' => 2]);
$itemKOld = makeItem($pdo, $shop, $orderK, $pidK1, '旧菜', 2);
execSql($pdo, "UPDATE tbl_orders SET Dishes=:d WHERE Id=:o",
    [':d' => json_encode([['name' => '旧菜', 'price' => 10.0, 'qty' => 2]], JSON_UNESCAPED_UNICODE), ':o' => $orderK]);
$detailK = callAction($controller, 'actionTableOrderDetail', ['orderId' => $orderK]);
check('再次扫码可读取已下单旧菜', !empty($detailK['success'])
    && count($detailK['data']['items'] ?? []) === 1
    && (int)($detailK['data']['items'][0]['qty'] ?? 0) === 2
    && (int)($detailK['data']['items'][0]['effQty'] ?? 0) === 2);
$resK = callAction($controller, 'actionTableOrderSubmit', [
    'orderId' => $orderK, 'device' => 'H5扫码点餐',
    'items' => [['productId' => $pidK2, 'qty' => 1]],
    'clientActionId' => 'test_rescan_k',
]);
check('再次扫码只提交新菜成功', !empty($resK['success']), json_encode($resK, JSON_UNESCAPED_UNICODE));
check('再次扫码后旧菜数量未被重复写入', (int)scalar($pdo,
    'SELECT qty FROM tbl_order_items WHERE id=:i', [':i' => $itemKOld]) === 2);
check('再次扫码后订单只有旧菜+新菜两行', (int)scalar($pdo,
    'SELECT COUNT(*) FROM tbl_order_items WHERE order_id=:o', [':o' => $orderK]) === 2);
check('再次扫码后新菜数量=1', (int)scalar($pdo,
    "SELECT qty FROM tbl_order_items WHERE order_id=:o AND product_name='新加菜'", [':o' => $orderK]) === 1);

// ============================================================
// 场景 L：收银员申请 → 店长审批退款；审批重试只退一次
// ============================================================
execSql($pdo, "INSERT INTO tbl_cashiers(employee_no,name,password_hash,role,shop_code,status)
    VALUES('REV-CASH','退菜收银员','x','收银员',:s,'正常')", [':s' => $shop]);
$pidL = makeProduct($pdo, $shop, '审批退款菜', 100);
$orderL = makeOrder($pdo, $shop, 'REV-APPROVE-L', 'T-10', '已结账',
    ['amount' => 20, 'subtotal' => 20, 'items' => 1, 'qty' => 2]);
$itemL = makeItem($pdo, $shop, $orderL, $pidL, '审批退款菜', 2);
makePayment($pdo, $shop, $orderL, 'REV-APPROVE-L', 20);
execSql($pdo, "INSERT INTO tbl_member_level(shop_code,name,points_rate) VALUES(:s,'测试金卡',2)",
    [':s' => $shop]);
execSql($pdo, "INSERT INTO tbl_members(shop_code,card_no,name,phone,level,balance,points,status)
    VALUES(:s,'UI-M-001','退款会员','13900000001','测试金卡',0,100,'正常')", [':s' => $shop]);
$memberL = (int)$pdo->lastInsertId();
execSql($pdo, 'UPDATE tbl_orders SET MemberId=:m,MemberName=:n,MemberLevel=:l WHERE Id=:o',
    [':m' => $memberL, ':n' => '退款会员', ':l' => '测试金卡', ':o' => $orderL]);
$reqL = callAction($controller, 'actionPosOrderRefund', [
    'orderId' => $orderL, 'reason' => '菜品问题', 'fundMode' => 'cash', 'operatorNo' => 'REV-CASH',
    'items' => [['itemId' => $itemL, 'qty' => 1]], 'clientActionId' => 'test_approve_req_l',
]);
check('收银员提交部分退款审批', !empty($reqL['data']) && empty($reqL['data']['executed']),
    json_encode($reqL, JSON_UNESCAPED_UNICODE));
$refundL = (int)scalar($pdo, 'SELECT id FROM tbl_order_refunds WHERE order_id=:o AND status=:st',
    [':o' => $orderL, ':st' => '待审批']);
$approveBody = ['id' => $refundL, 'approve' => true, 'operatorNo' => 'REV-MGR', 'clientActionId' => 'test_approve_exec_l'];
$appL = callAction($controller, 'actionPosRefundApprove', $approveBody);
check('店长审批退款成功', !empty($appL['success']), json_encode($appL, JSON_UNESCAPED_UNICODE));
check('审批退款库存 +1', (float)scalar($pdo, 'SELECT stock_qty FROM tbl_products WHERE id=:p', [':p' => $pidL]) === 101.0);
check('审批退款金额=10', abs((float)scalar($pdo,
    'SELECT amount FROM tbl_order_refunds WHERE id=:i', [':i' => $refundL]) - 10.0) < 0.001);
check('审批退款同步扣回积分 20（100→80，倍率2）', (int)scalar($pdo,
    'SELECT points FROM tbl_members WHERE id=:i', [':i' => $memberL]) === 80);
$appL2 = callAction($controller, 'actionPosRefundApprove', $approveBody);
check('审批退款重试返回快照', !empty($appL2['success']));
check('审批退款重试库存仍为 101', (float)scalar($pdo, 'SELECT stock_qty FROM tbl_products WHERE id=:p', [':p' => $pidL]) === 101.0);
check('审批退款只一条退款明细', (int)scalar($pdo,
    'SELECT COUNT(*) FROM tbl_order_refund_items WHERE order_id=:o', [':o' => $orderL]) === 1);

// ============================================================
// 场景 M：print-event 接受并严格校验 refund（不退业务数据，只落打印事件）
// ============================================================
$pidM = makeProduct($pdo, $shop, '事件退菜单', 100);
$orderM = makeOrder($pdo, $shop, 'REV-PRINTEVENT-M', 'T-11', '进行中',
    ['amount' => 20, 'subtotal' => 20, 'items' => 1, 'qty' => 2]);
$itemM = makeItem($pdo, $shop, $orderM, $pidM, '事件退菜单', 2);
$peBody = [
    'eventType' => 'refund', 'requestId' => 'test_pe_refund#evt',
    'bizRef' => ['bizType' => 'order', 'orderId' => $orderM],
    'lines' => [['lineId' => $itemM, 'qty' => 1]],
    'reason' => '客诉退菜', 'operatorNo' => 'REV-MGR', 'device' => '收银台',
];
$pe = callAction($controller, 'actionPrintEvent', $peBody);
check('print-event 接受 refund 类型', !empty($pe['success']), json_encode($pe, JSON_UNESCAPED_UNICODE));
$peRow = $pdo->query("SELECT * FROM tbl_print_events WHERE shop_code='{$shop}' AND request_id='test_pe_refund#evt'")->fetch(PDO::FETCH_ASSOC);
$pePayload = $peRow ? json_decode((string)$peRow['payload'], true) : [];
check('print-event refund 载荷含数量/原因/备注', ($pePayload['eventType'] ?? '') === 'refund'
    && (int)($pePayload['lines'][0]['qty'] ?? 0) === 1
    && ($pePayload['reason'] ?? '') === '客诉退菜'
    && ($pePayload['lines'][0]['itemNote'] ?? '') === '不要葱');
$peBad = callAction($controller, 'actionPrintEvent', array_merge($peBody, [
    'requestId' => 'test_pe_refund_bad#evt',
    'lines' => [['lineId' => $itemM, 'qty' => 99]],
]));
check('print-event refund 超剩余数量被拒绝', empty($peBad['success'])
    && (($peBad['code'] ?? '') === 'E_PARAM_INVALID'), json_encode($peBad, JSON_UNESCAPED_UNICODE));

// ============================================================
// 场景 N：前台 USB 小票机显式绑定机器码（无心跳也投 local）
// ============================================================
execSql($pdo, "UPDATE tbl_printers SET bound_machine_code='BOUNDTEST01' WHERE id=14 AND shop_code=:s", [':s'=>$shop]);
$orderN = makeOrder($pdo, $shop, 'REV-BIND-N', '', '进行中',
    ['amount' => 0, 'subtotal' => 0, 'items' => 0, 'qty' => 0]);
$resN = callAction($controller, 'actionTableOrderSubmit', [
    'orderId' => $orderN, 'device' => 'H5扫码点餐',
    'items' => [['productId' => $pidH, 'qty' => 1]], 'clientActionId' => 'test_bind_n',
]);
$guestN = $pdo->query("SELECT * FROM tbl_print_events WHERE shop_code='{$shop}' AND event_type='guest'
                       AND JSON_EXTRACT(payload,'$.bizRef.bizNo')='REV-BIND-N'")->fetch(PDO::FETCH_ASSOC);
if ($guestN) (new \app\print\PrintPlanner())->planEvent($pdo, $guestN);
$taskN = $pdo->query("SELECT * FROM tbl_print_tasks WHERE shop_code='{$shop}' AND doc_type='guest'
                      AND ref='REV-BIND-N'")->fetch(PDO::FETCH_ASSOC);
check('绑定机器码后前台 USB 任务使用绑定代理', !empty($resN['success']) && $taskN
    && $taskN['route'] === 'local' && $taskN['target_agent_id'] === 'BOUNDTEST01',
    $taskN ? json_encode([$taskN['route'], $taskN['local_name'], $taskN['target_agent_id']]) : 'missing');

// 场景 N2：printer-save 对绑定机器码做规范化，网口设备不得保存绑定值
$saveN = callAction($controller, 'actionPrinterSave', [
    'id' => 14, 'name' => 'TP586L-A', 'type' => '小票机', 'connection' => 'USB',
    'localName' => 'TP586L-A', 'boundMachineCode' => ' ab-cd 12 ', 'enabled' => 1, 'isDefault' => 1,
]);
check('printer-save 规范化 USB 绑定机器码为空串以外的字母数字',
    (int)($saveN['code'] ?? 0) === 200
    && (string)scalar($pdo, 'SELECT bound_machine_code FROM tbl_printers WHERE id=14 AND shop_code=:s', [':s' => $shop]) === 'ABCD12',
    json_encode($saveN['data']['list'] ?? $saveN, JSON_UNESCAPED_UNICODE));
$saveNetN = callAction($controller, 'actionPrinterSave', [
    'id' => 14, 'name' => 'TP586L-A', 'type' => '小票机', 'connection' => '网口',
    'address' => '192.168.1.66:9100', 'boundMachineCode' => 'SHOULDNOTSTORE', 'enabled' => 1, 'isDefault' => 1,
]);
check('网口小票机保存时清空绑定机器码',
    (int)($saveNetN['code'] ?? 0) === 200
    && (string)scalar($pdo, 'SELECT bound_machine_code FROM tbl_printers WHERE id=14 AND shop_code=:s', [':s' => $shop]) === '',
    json_encode($saveNetN['data']['list'] ?? $saveNetN, JSON_UNESCAPED_UNICODE));
// 还原前台 USB 配置，避免影响后续场景
callAction($controller, 'actionPrinterSave', [
    'id' => 14, 'name' => 'TP586L-A', 'type' => '小票机', 'connection' => 'USB',
    'localName' => 'TP586L-A', 'boundMachineCode' => 'REVTEST01', 'enabled' => 1, 'isDefault' => 1,
]);

// ============================================================
// 场景 O：原路退回未接入 → 明确拒绝，改用现金/人工退款记录
// ============================================================
$pidO = makeProduct($pdo, $shop, '原路退款菜', 100);
$orderO = makeOrder($pdo, $shop, 'REV-ORIGIN-O', 'T-12', '已结账',
    ['amount' => 10, 'subtotal' => 10, 'items' => 1, 'qty' => 1]);
$itemO = makeItem($pdo, $shop, $orderO, $pidO, '原路退款菜', 1);
makePayment($pdo, $shop, $orderO, 'REV-ORIGIN-O', 10);
$originO = callAction($controller, 'actionPosOrderRefund', [
    'orderId' => $orderO, 'reason' => '顾客取消', 'fundMode' => 'origin',
    'operatorNo' => 'REV-MGR', 'clientActionId' => 'test_origin_o',
]);
check('原路退回未接入时返回明确错误', empty($originO['success'])
    && ($originO['code'] ?? '') === 'E_ORIGIN_REFUND_UNAVAILABLE',
    json_encode($originO, JSON_UNESCAPED_UNICODE));
check('原路退回被拒绝后库存不变', (float)scalar($pdo,
    'SELECT stock_qty FROM tbl_products WHERE id=:p', [':p' => $pidO]) === 100.0);
$cashO = callAction($controller, 'actionPosOrderRefund', [
    'orderId' => $orderO, 'reason' => '顾客取消', 'fundMode' => 'cash',
    'operatorNo' => 'REV-MGR', 'clientActionId' => 'test_cash_o',
]);
check('现金/人工退款记录成功', !empty($cashO['success'])
    && (string)scalar($pdo, 'SELECT fund_mode FROM tbl_order_refunds WHERE order_id=:o', [':o' => $orderO]) === 'cash',
    json_encode($cashO, JSON_UNESCAPED_UNICODE));

// ============================================================
// 场景 P：部分退款后的报表营业额与支付渠道净额同步扣减
// ============================================================
$reportBefore = callAction($controller, 'actionReportsummary', ['range' => 'today']);
$payBefore = callAction($controller, 'actionReportexport', [
    'range' => 'today', 'sections' => ['summary', 'pay'],
]);
$pidP = makeProduct($pdo, $shop, '报表退款菜', 100);
$orderP = makeOrder($pdo, $shop, 'REV-REPORT-P', 'T-13', '已结账',
    ['amount' => 100, 'subtotal' => 100, 'items' => 1, 'qty' => 2]);
$itemP = makeItem($pdo, $shop, $orderP, $pidP, '报表退款菜', 2, 0, 0, 50.0);
makePayment($pdo, $shop, $orderP, 'REV-REPORT-P', 100);
$resP = callAction($controller, 'actionPosOrderRefund', [
    'orderId' => $orderP, 'reason' => '菜品问题', 'fundMode' => 'cash', 'operatorNo' => 'REV-MGR',
    'items' => [['itemId' => $itemP, 'qty' => 1]], 'clientActionId' => 'test_report_p',
]);
check('报表场景部分退款成功', !empty($resP['success']), json_encode($resP, JSON_UNESCAPED_UNICODE));
$reportAfter = callAction($controller, 'actionReportsummary', ['range' => 'today']);
$payAfter = callAction($controller, 'actionReportexport', [
    'range' => 'today', 'sections' => ['summary', 'pay'],
]);
$revBefore = (float)($reportBefore['data']['Stats']['Revenue'] ?? 0);
$revAfter = (float)($reportAfter['data']['Stats']['Revenue'] ?? 0);
$cashBefore = (float)($reportBefore['data']['Payments']['cash'] ?? 0);
$cashAfter = (float)($reportAfter['data']['Payments']['cash'] ?? 0);
check('报表营业额按退款净额增加 50（100 收-50 退）', abs(($revAfter - $revBefore) - 50.0) < 0.02,
    'delta=' . ($revAfter - $revBefore));
check('报表现金渠道净额增加 50（不是 100）', abs(($cashAfter - $cashBefore) - 50.0) < 0.02,
    'delta=' . ($cashAfter - $cashBefore));
$payExportBefore = 0.0; $payExportAfter = 0.0;
foreach (($payBefore['data']['rows']['pay'] ?? []) as $row) if (in_array((string)$row['m'], ['现金','cash'], true)) $payExportBefore = (float)$row['amt'];
foreach (($payAfter['data']['rows']['pay'] ?? []) as $row) if (in_array((string)$row['m'], ['现金','cash'], true)) $payExportAfter = (float)$row['amt'];
check('报表导出支付构成现金净额只增 50', abs(($payExportAfter - $payExportBefore) - 50.0) < 0.02,
    'delta=' . ($payExportAfter - $payExportBefore));

// ============================================================
// 场景 Q：老板端全部接口按退款净额计算（实收 100、部分退 50；全额退款排除）
// ============================================================
$bossDay = date('Y-m-d', strtotime('-1 day'));
$bossAt = $bossDay . ' 12:00:00';
$pidQ = makeProduct($pdo, $shop, '老板端净额菜', 100);
$orderQ = makeOrder($pdo, $shop, 'REV-BOSS-NET-Q', 'T-BOSS', '已结账',
    ['amount' => 100, 'subtotal' => 100, 'items' => 1, 'qty' => 2]);
$itemQ = makeItem($pdo, $shop, $orderQ, $pidQ, '老板端净额菜', 2, 0, 0, 50.0);
makePayment($pdo, $shop, $orderQ, 'REV-BOSS-NET-Q', 100);
execSql($pdo, 'UPDATE tbl_orders SET Time=:t WHERE Id=:o', [':t' => $bossAt, ':o' => $orderQ]);
execSql($pdo, 'UPDATE tbl_order_payment SET paid_at=:t WHERE order_id=:o', [':t' => $bossAt, ':o' => $orderQ]);
$resQ = callAction($controller, 'actionPosOrderRefund', [
    'orderId' => $orderQ, 'reason' => '菜品问题', 'fundMode' => 'cash', 'operatorNo' => 'REV-MGR',
    'items' => [['itemId' => $itemQ, 'qty' => 1]], 'clientActionId' => 'test_boss_net_q',
]);
check('老板端净额场景部分退款成功', !empty($resQ['success']), json_encode($resQ, JSON_UNESCAPED_UNICODE));

// 全额退款订单必须从老板端净额中整单排除；创建一个对照单。
$pidQF = makeProduct($pdo, $shop, '老板端全额退款菜', 100);
$orderQF = makeOrder($pdo, $shop, 'REV-BOSS-FULL-Q', 'T-BOSS', '已结账',
    ['amount' => 100, 'subtotal' => 100, 'items' => 1, 'qty' => 1]);
$itemQF = makeItem($pdo, $shop, $orderQF, $pidQF, '老板端全额退款菜', 1, 0, 0, 100.0);
makePayment($pdo, $shop, $orderQF, 'REV-BOSS-FULL-Q', 100);
$bossAtFull = $bossDay . ' 13:00:00';
execSql($pdo, 'UPDATE tbl_orders SET Time=:t WHERE Id=:o', [':t' => $bossAtFull, ':o' => $orderQF]);
execSql($pdo, 'UPDATE tbl_order_payment SET paid_at=:t WHERE order_id=:o', [':t' => $bossAtFull, ':o' => $orderQF]);
$resQF = callAction($controller, 'actionPosOrderRefund', [
    'orderId' => $orderQF, 'reason' => '顾客取消', 'fundMode' => 'cash', 'operatorNo' => 'REV-MGR',
    'clientActionId' => 'test_boss_full_q',
]);
check('老板端净额场景全额退款成功',
    !empty($resQF['success']) && (string)scalar($pdo, 'SELECT Status FROM tbl_orders WHERE Id=:o', [':o' => $orderQF]) === '已退单',
    json_encode($resQF, JSON_UNESCAPED_UNICODE));

Yii::$app->request->headers->set('Authorization', 'Bearer rev-boss-token');
$dashQ = callAction($controller, 'actionBossDashboard', ['date' => $bossDay]);
$dashDataQ = $dashQ['data'] ?? [];
$weekQ = $dashDataQ['Week'] ?? [];
$weekDayQ = 0.0;
foreach ($weekQ as $wRow) {
    if ((string)($wRow['Date'] ?? '') === date('m-d', strtotime($bossDay))) $weekDayQ = (float)($wRow['Amount'] ?? 0);
}
check('老板首页 Revenue 净额 50', abs((float)($dashDataQ['Today']['Revenue'] ?? 0) - 50.0) < 0.02,
    json_encode($dashDataQ['Today'] ?? null, JSON_UNESCAPED_UNICODE));
check('老板首页现金支付净额 50', abs((float)($dashDataQ['Payments']['cash'] ?? 0) - 50.0) < 0.02,
    json_encode($dashDataQ['Payments'] ?? null, JSON_UNESCAPED_UNICODE));
check('老板首页近 7 天趋势当日净额 50', abs($weekDayQ - 50.0) < 0.02, 'amount=' . $weekDayQ);
check('老板首页客单价净额 50', abs((float)($dashDataQ['Today']['AvgPrice'] ?? 0) - 50.0) < 0.02,
    'avg=' . ($dashDataQ['Today']['AvgPrice'] ?? 0));

$salesQ = callAction($controller, 'actionBossSalesDetail', [
    'range' => 'custom', 'dateFrom' => $bossDay, 'dateTo' => $bossDay,
]);
$salesDataQ = $salesQ['data'] ?? [];
$distSumQ = 0.0;
foreach (($salesDataQ['Dist'] ?? []) as $dRow) $distSumQ += (float)($dRow['Amount'] ?? 0);
check('老板营业明细 Revenue 净额 50', abs((float)($salesDataQ['Revenue'] ?? 0) - 50.0) < 0.02,
    json_encode($salesDataQ, JSON_UNESCAPED_UNICODE));
check('老板营业明细 Received 净额 50', abs((float)($salesDataQ['Received'] ?? 0) - 50.0) < 0.02);
check('老板营业明细现金支付净额 50', abs((float)($salesDataQ['Payments']['cash'] ?? 0) - 50.0) < 0.02);
check('老板营业明细客单价净额 50', abs((float)($salesDataQ['AvgPrice'] ?? 0) - 50.0) < 0.02,
    'avg=' . ($salesDataQ['AvgPrice'] ?? 0));
check('老板营业明细订单数排除全额退款单', (int)($salesDataQ['Orders'] ?? 0) === 1,
    'orders=' . ($salesDataQ['Orders'] ?? 0));
check('老板营业明细时段/日趋势合计净额 50', abs($distSumQ - 50.0) < 0.02, 'dist=' . $distSumQ);

$reconQ = callAction($controller, 'actionBossRecon', ['date' => $bossDay]);
$reconDataQ = $reconQ['data'] ?? [];
$cashChannelQ = 0.0;
foreach (($reconDataQ['Channels'] ?? []) as $ch) {
    if ((string)($ch['method'] ?? '') === '现金') $cashChannelQ = (float)($ch['amount'] ?? 0);
}
check('老板对账 Revenue 净额 50', abs((float)($reconDataQ['Revenue'] ?? 0) - 50.0) < 0.02,
    json_encode($reconDataQ, JSON_UNESCAPED_UNICODE));
check('老板对账 Received 净额 50', abs((float)($reconDataQ['Received'] ?? 0) - 50.0) < 0.02);
check('老板对账现金渠道净额 50', abs($cashChannelQ - 50.0) < 0.02, 'cash=' . $cashChannelQ);
check('老板对账退款记录含部分+全额 150', abs((float)($reconDataQ['Refund'] ?? 0) - 150.0) < 0.02,
    'refund=' . ($reconDataQ['Refund'] ?? 0));

$listQ = callAction($controller, 'actionBossOrderList', [
    'tab' => 'all', 'page' => 1, 'pageSize' => 50, 'dateFrom' => $bossDay, 'dateTo' => $bossDay,
]);
$listDataQ = $listQ['data'] ?? [];
$partialRowQ = null; $fullRowQ = null;
foreach (($listDataQ['list'] ?? []) as $row) {
    if ((string)($row['orderNo'] ?? '') === 'REV-BOSS-NET-Q') $partialRowQ = $row;
    if ((string)($row['orderNo'] ?? '') === 'REV-BOSS-FULL-Q') $fullRowQ = $row;
}
check('老板订单列表订单合计净额 50', abs((float)($listDataQ['sum'] ?? 0) - 50.0) < 0.02,
    'sum=' . ($listDataQ['sum'] ?? 0));
check('老板订单列表部分退款行金额 50', $partialRowQ
    && abs((float)($partialRowQ['amount'] ?? 0) - 50.0) < 0.02,
    json_encode($partialRowQ, JSON_UNESCAPED_UNICODE));
check('老板订单列表全额退款行净额 0（不计入合计）', $fullRowQ
    && abs((float)($fullRowQ['amount'] ?? 0)) < 0.02,
    json_encode($fullRowQ, JSON_UNESCAPED_UNICODE));

// ============================================================
// 场景 R：跨渠道退款净额（扫码收 100 现金退 50；银行卡收 100 转储值退 50；
// 混合支付部分退款；多次退款后整单退款）。NetPayments 允许负值，但合计必须等于净额。
// ============================================================
$crossDay = date('Y-m-d', strtotime('-2 days'));
$pidR = makeProduct($pdo, $shop, '跨渠道退款菜', 100);
$orderR = makeOrder($pdo, $shop, 'REV-CROSS-R', 'T-CROSS', '已结账',
    ['amount' => 100, 'subtotal' => 100, 'items' => 1, 'qty' => 2]);
$itemR = makeItem($pdo, $shop, $orderR, $pidR, '跨渠道退款菜', 2, 0, 0, 50.0);
makePayment($pdo, $shop, $orderR, 'REV-CROSS-R', 100, 1, '扫码');
$crossAt = $crossDay . ' 12:00:00';
execSql($pdo, 'UPDATE tbl_orders SET Time=:t WHERE Id=:o', [':t' => $crossAt, ':o' => $orderR]);
execSql($pdo, 'UPDATE tbl_order_payment SET paid_at=:t WHERE order_id=:o', [':t' => $crossAt, ':o' => $orderR]);
$resR = callAction($controller, 'actionPosOrderRefund', [
    'orderId' => $orderR, 'reason' => '跨渠道', 'fundMode' => 'cash', 'operatorNo' => 'REV-MGR',
    'items' => [['itemId' => $itemR, 'qty' => 1]], 'clientActionId' => 'test_cross_r',
]);
check('跨渠道：扫码收款 100、现金退 50 成功', !empty($resR['success']), json_encode($resR, JSON_UNESCAPED_UNICODE));

$summaryR = callAction($controller, 'actionReportsummary', [
    'range' => 'custom', 'from' => $crossDay, 'to' => $crossDay,
]);
$dataR = $summaryR['data'] ?? [];
$netR = $dataR['NetPayments'] ?? [];
$sumNetR = array_sum(array_map('floatval', $netR));
check('收银报表：扫码销售 100 / 现金退款 50 / 净额 cash=-50',
    abs((float)($dataR['SalesPayments']['scan'] ?? 0) - 100.0) < 0.02
    && abs((float)($dataR['RefundPayments']['cash'] ?? 0) - 50.0) < 0.02
    && abs((float)($netR['scan'] ?? 0) - 100.0) < 0.02
    && abs((float)($netR['cash'] ?? 0) + 50.0) < 0.02,
    json_encode(['sales' => $dataR['SalesPayments'] ?? null, 'refund' => $dataR['RefundPayments'] ?? null, 'net' => $netR], JSON_UNESCAPED_UNICODE));
check('收银报表：净渠道合计 = Revenue 50', abs($sumNetR - 50.0) < 0.02 && abs((float)($dataR['Stats']['Revenue'] ?? 0) - 50.0) < 0.02,
    'sum=' . $sumNetR . ' revenue=' . ($dataR['Stats']['Revenue'] ?? 0));
check('收银报表：RefundByFundMode.cash=50（现金交班）', abs((float)($dataR['RefundByFundMode']['cash'] ?? 0) - 50.0) < 0.02,
    json_encode($dataR['RefundByFundMode'] ?? null, JSON_UNESCAPED_UNICODE));

$exportR = callAction($controller, 'actionReportexport', [
    'range' => 'custom', 'from' => $crossDay, 'to' => $crossDay, 'sections' => ['pay'],
]);
$scanExportR = null; $cashExportR = null;
foreach (($exportR['data']['rows']['pay'] ?? []) as $row) {
    if ((string)($row['m'] ?? '') === '扫码') $scanExportR = $row;
    if ((string)($row['m'] ?? '') === '现金') $cashExportR = $row;
}
check('导出：扫码净额 100、现金净额 -50，含 sales/refund/net',
    $scanExportR && abs((float)$scanExportR['amt'] - 100.0) < 0.02
    && $cashExportR && abs((float)$cashExportR['amt'] + 50.0) < 0.02
    && abs((float)$cashExportR['sales']) < 0.02 && abs((float)$cashExportR['refund'] - 50.0) < 0.02
    && (int)($scanExportR['salesCount'] ?? -1) === 1 && (int)($scanExportR['refundCount'] ?? -1) === 0
    && (int)($cashExportR['salesCount'] ?? -1) === 0 && (int)($cashExportR['refundCount'] ?? -1) === 1,
    json_encode([$scanExportR, $cashExportR], JSON_UNESCAPED_UNICODE));

$dashR = callAction($controller, 'actionBossDashboard', ['date' => $crossDay]);
$dashDataR = $dashR['data'] ?? [];
$dashNetSumR = array_sum(array_map('floatval', $dashDataR['NetPayments'] ?? []));
check('老板首页：扫码 100 / 现金 -50 / 合计 50',
    abs((float)($dashDataR['SalesPayments']['scan'] ?? 0) - 100.0) < 0.02
    && abs((float)($dashDataR['RefundPayments']['cash'] ?? 0) - 50.0) < 0.02
    && abs((float)($dashDataR['NetPayments']['cash'] ?? 0) + 50.0) < 0.02
    && abs($dashNetSumR - 50.0) < 0.02,
    json_encode(['sales' => $dashDataR['SalesPayments'] ?? null, 'refund' => $dashDataR['RefundPayments'] ?? null, 'net' => $dashDataR['NetPayments'] ?? null], JSON_UNESCAPED_UNICODE));

$salesCrossR = callAction($controller, 'actionBossSalesDetail', [
    'range' => 'custom', 'dateFrom' => $crossDay, 'dateTo' => $crossDay,
]);
$salesCrossDataR = $salesCrossR['data'] ?? [];
$salesNetSumR = array_sum(array_map('floatval', $salesCrossDataR['NetPayments'] ?? []));
check('营业明细：扫码 100 / 现金 -50 / 合计 50 == Revenue',
    abs((float)($salesCrossDataR['SalesPayments']['scan'] ?? 0) - 100.0) < 0.02
    && abs((float)($salesCrossDataR['NetPayments']['cash'] ?? 0) + 50.0) < 0.02
    && abs($salesNetSumR - (float)($salesCrossDataR['Revenue'] ?? 0)) < 0.02
    && abs($salesNetSumR - 50.0) < 0.02,
    json_encode(['sales' => $salesCrossDataR['SalesPayments'] ?? null, 'net' => $salesCrossDataR['NetPayments'] ?? null, 'revenue' => $salesCrossDataR['Revenue'] ?? null], JSON_UNESCAPED_UNICODE));

$reconR = callAction($controller, 'actionBossRecon', ['date' => $crossDay]);
$reconDataR = $reconR['data'] ?? [];
$reconScanR = 0.0; $reconCashR = 0.0; $reconCashRefundCount = -1; $reconScanSalesCount = -1;
foreach (($reconDataR['Channels'] ?? []) as $ch) {
    if ((string)($ch['method'] ?? '') === '扫码') { $reconScanR = (float)$ch['amount']; $reconScanSalesCount = (int)($ch['salesCount'] ?? -1); }
    if ((string)($ch['method'] ?? '') === '现金') { $reconCashR = (float)$ch['amount']; $reconCashRefundCount = (int)($ch['refundCount'] ?? -1); }
}
foreach (($reconDataR['RefundChannels'] ?? []) as $ch) {
    if ((string)($ch['method'] ?? '') === '现金') $reconCashRefundCount = (int)($ch['refundCount'] ?? $ch['count'] ?? -1);
}
check('对账：扫码 100 / 现金 -50 / 合计 50 == Received',
    abs($reconScanR - 100.0) < 0.02 && abs($reconCashR + 50.0) < 0.02
    && abs(($reconScanR + $reconCashR) - (float)($reconDataR['Received'] ?? 0)) < 0.02,
    json_encode(['channels' => $reconDataR['Channels'] ?? null, 'received' => $reconDataR['Received'] ?? null], JSON_UNESCAPED_UNICODE));
check('对账退款渠道使用独立 refundCount（现金 1、扫码销售 1、不借用销售笔数）',
    $reconCashRefundCount === 1 && $reconScanSalesCount === 1,
    'cashRefundCount=' . $reconCashRefundCount . ' scanSalesCount=' . $reconScanSalesCount);

// 银行卡收 100、转储值退 50：净银行卡 100、会员 -50，合计 50。
$cardDay = date('Y-m-d', strtotime('-3 days'));
$orderRCard = makeOrder($pdo, $shop, 'REV-CROSS-CARD-R', 'T-CROSS', '已结账',
    ['amount' => 100, 'subtotal' => 100, 'items' => 1, 'qty' => 2]);
$itemRCard = makeItem($pdo, $shop, $orderRCard, makeProduct($pdo, $shop, '银行卡退款菜', 100), '银行卡退款菜', 2, 0, 0, 50.0);
makePayment($pdo, $shop, $orderRCard, 'REV-CROSS-CARD-R', 100, 1, '银行卡');
$cardAt = $cardDay . ' 13:00:00';
execSql($pdo, 'UPDATE tbl_orders SET Time=:t WHERE Id=:o', [':t' => $cardAt, ':o' => $orderRCard]);
execSql($pdo, 'UPDATE tbl_order_payment SET paid_at=:t WHERE order_id=:o', [':t' => $cardAt, ':o' => $orderRCard]);
$cardResR = callAction($controller, 'actionPosOrderRefund', [
    'orderId' => $orderRCard, 'reason' => '转储值', 'fundMode' => 'balance', 'operatorNo' => 'REV-MGR',
    'items' => [['itemId' => $itemRCard, 'qty' => 1]], 'clientActionId' => 'test_cross_card_r',
]);
$salesCardR = callAction($controller, 'actionBossSalesDetail', [
    'range' => 'custom', 'dateFrom' => $cardDay, 'dateTo' => $cardDay,
]);
$cardDataR = $salesCardR['data'] ?? [];
$cardNetSumR = array_sum(array_map('floatval', $cardDataR['NetPayments'] ?? []));
check('银行卡收 100、转储值退 50：净额 card=100 / member=-50 / 合计 50',
    !empty($cardResR['success'])
    && abs((float)($cardDataR['SalesPayments']['card'] ?? 0) - 100.0) < 0.02
    && abs((float)($cardDataR['RefundPayments']['member'] ?? 0) - 50.0) < 0.02
    && abs((float)($cardDataR['NetPayments']['member'] ?? 0) + 50.0) < 0.02
    && abs($cardNetSumR - 50.0) < 0.02
    && abs((float)($cardDataR['RefundByFundMode']['member'] ?? 0) - 50.0) < 0.02,
    json_encode(['sales' => $cardDataR['SalesPayments'] ?? null, 'refund' => $cardDataR['RefundPayments'] ?? null, 'net' => $cardDataR['NetPayments'] ?? null], JSON_UNESCAPED_UNICODE));

// 混合支付：扫码 60 + 现金 40，部分退现金 30 → 净扫码 60、现金 10，合计 70。
$mixDay = date('Y-m-d', strtotime('-4 days'));
$orderRMix = makeOrder($pdo, $shop, 'REV-CROSS-MIX-R', 'T-CROSS', '已结账',
    ['amount' => 100, 'subtotal' => 100, 'items' => 1, 'qty' => 2]);
$itemRMix = makeItem($pdo, $shop, $orderRMix, makeProduct($pdo, $shop, '混合支付退款菜', 100), '混合支付退款菜', 1, 0, 0, 30.0);
makeItem($pdo, $shop, $orderRMix, makeProduct($pdo, $shop, '混合支付配菜', 100), '混合支付配菜', 1, 0, 0, 70.0);
makePayment($pdo, $shop, $orderRMix, 'REV-CROSS-MIX-R', 60, 1, '扫码');
makePayment($pdo, $shop, $orderRMix, 'REV-CROSS-MIX-R', 40, 2, '现金');
$mixAt = $mixDay . ' 14:00:00';
execSql($pdo, 'UPDATE tbl_orders SET Time=:t WHERE Id=:o', [':t' => $mixAt, ':o' => $orderRMix]);
execSql($pdo, 'UPDATE tbl_order_payment SET paid_at=:t WHERE order_id=:o', [':t' => $mixAt, ':o' => $orderRMix]);
$mixResR = callAction($controller, 'actionPosOrderRefund', [
    'orderId' => $orderRMix, 'reason' => '混合退款', 'fundMode' => 'cash', 'operatorNo' => 'REV-MGR',
    'items' => [['itemId' => $itemRMix, 'qty' => 1]], 'clientActionId' => 'test_cross_mix_r',
]);
$mixSummaryR = callAction($controller, 'actionReportsummary', [
    'range' => 'custom', 'from' => $mixDay, 'to' => $mixDay,
]);
$mixDataR = $mixSummaryR['data'] ?? [];
$mixNetR = $mixDataR['NetPayments'] ?? [];
check('混合支付扫码 60+现金 40、现金退 30：净扫码 60 / 现金 10 / 合计 70',
    !empty($mixResR['success'])
    && abs((float)($mixDataR['SalesPayments']['scan'] ?? 0) - 60.0) < 0.02
    && abs((float)($mixDataR['SalesPayments']['cash'] ?? 0) - 40.0) < 0.02
    && abs((float)($mixNetR['cash'] ?? 0) - 10.0) < 0.02
    && abs(array_sum(array_map('floatval', $mixNetR)) - 70.0) < 0.02,
    json_encode(['sales' => $mixDataR['SalesPayments'] ?? null, 'net' => $mixNetR], JSON_UNESCAPED_UNICODE));

// 多次退款后整单退款：全额退款订单从销售/净额排除，RefundByFundMode 保留现金退款总额。
$fullDay = date('Y-m-d', strtotime('-5 days'));
$orderRFull = makeOrder($pdo, $shop, 'REV-CROSS-FULL-R', 'T-CROSS', '已结账',
    ['amount' => 100, 'subtotal' => 100, 'items' => 1, 'qty' => 4]);
$itemRFull = makeItem($pdo, $shop, $orderRFull, makeProduct($pdo, $shop, '多次退款菜', 100), '多次退款菜', 4, 0, 0, 25.0);
makePayment($pdo, $shop, $orderRFull, 'REV-CROSS-FULL-R', 100, 1, '扫码');
$fullAt = $fullDay . ' 15:00:00';
execSql($pdo, 'UPDATE tbl_orders SET Time=:t WHERE Id=:o', [':t' => $fullAt, ':o' => $orderRFull]);
execSql($pdo, 'UPDATE tbl_order_payment SET paid_at=:t WHERE order_id=:o', [':t' => $fullAt, ':o' => $orderRFull]);
foreach ([1, 2] as $k) {
    $part = callAction($controller, 'actionPosOrderRefund', [
        'orderId' => $orderRFull, 'reason' => '多次退款', 'fundMode' => 'cash', 'operatorNo' => 'REV-MGR',
        'items' => [['itemId' => $itemRFull, 'qty' => 1]], 'clientActionId' => 'test_cross_full_part_' . $k,
    ]);
    check('多次退款第 ' . $k . ' 次部分退款成功', !empty($part['success']), json_encode($part, JSON_UNESCAPED_UNICODE));
}
$fullRes = callAction($controller, 'actionPosOrderRefund', [
    'orderId' => $orderRFull, 'reason' => '整单退款', 'fundMode' => 'cash', 'operatorNo' => 'REV-MGR',
    'clientActionId' => 'test_cross_full_final',
]);
check('多次退款后整单退款成功且订单已退单',
    !empty($fullRes['success']) && (string)scalar($pdo, 'SELECT Status FROM tbl_orders WHERE Id=:o', [':o' => $orderRFull]) === '已退单',
    json_encode($fullRes, JSON_UNESCAPED_UNICODE));
$fullSummaryR = callAction($controller, 'actionReportsummary', [
    'range' => 'custom', 'from' => $fullDay, 'to' => $fullDay,
]);
$fullDataR = $fullSummaryR['data'] ?? [];
$fullNetSumR = array_sum(array_map('floatval', $fullDataR['NetPayments'] ?? []));
check('多次退款后整单退款：销售/净额排除该单，退款交班 cash=100',
    abs($fullNetSumR) < 0.02
    && abs((float)($fullDataR['RefundByFundMode']['cash'] ?? 0) - 100.0) < 0.02,
    json_encode(['net' => $fullDataR['NetPayments'] ?? null, 'refundByFundMode' => $fullDataR['RefundByFundMode'] ?? null], JSON_UNESCAPED_UNICODE));

// ============================================================
// 场景 S：扫码收 100、现金全额退 100。全额退款不在 RefundPayments/RefundChannels，
// 但必须在 RefundByFundMode/RefundByFundModeCounts 中显示（页面“退款资金方式”）。
// ============================================================
$fullCashDay = date('Y-m-d', strtotime('-6 days'));
$orderS = makeOrder($pdo, $shop, 'REV-FUND-FULL-S', 'T-FUND', '已结账',
    ['amount' => 100, 'subtotal' => 100, 'items' => 1, 'qty' => 1]);
$itemS = makeItem($pdo, $shop, $orderS, makeProduct($pdo, $shop, '全额现金退款菜', 100), '全额现金退款菜', 1, 0, 0, 100.0);
makePayment($pdo, $shop, $orderS, 'REV-FUND-FULL-S', 100, 1, '扫码');
$fullCashAt = $fullCashDay . ' 10:00:00';
execSql($pdo, 'UPDATE tbl_orders SET Time=:t WHERE Id=:o', [':t' => $fullCashAt, ':o' => $orderS]);
execSql($pdo, 'UPDATE tbl_order_payment SET paid_at=:t WHERE order_id=:o', [':t' => $fullCashAt, ':o' => $orderS]);
$fullCashRes = callAction($controller, 'actionPosOrderRefund', [
    'orderId' => $orderS, 'reason' => '整单现金退款', 'fundMode' => 'cash', 'operatorNo' => 'REV-MGR',
    'clientActionId' => 'test_fund_full_cash_s',
]);
check('扫码 100 现金全退 100 成功', !empty($fullCashRes['success']),
    json_encode($fullCashRes, JSON_UNESCAPED_UNICODE));
$fullCashSummary = callAction($controller, 'actionReportsummary', [
    'range' => 'custom', 'from' => $fullCashDay, 'to' => $fullCashDay,
]);
$fullCashData = $fullCashSummary['data'] ?? [];
$fullCashNetSum = array_sum(array_map('floatval', $fullCashData['NetPayments'] ?? []));
$fullCashRefundPaySum = array_sum(array_map('floatval', $fullCashData['RefundPayments'] ?? []));
check('全额现金退款：RefundByFundMode.cash=100 且 counts.cash=1',
    abs((float)($fullCashData['RefundByFundMode']['cash'] ?? 0) - 100.0) < 0.02
    && (int)($fullCashData['RefundByFundModeCounts']['cash'] ?? 0) === 1,
    json_encode(['mode' => $fullCashData['RefundByFundMode'] ?? null,
        'counts' => $fullCashData['RefundByFundModeCounts'] ?? null], JSON_UNESCAPED_UNICODE));
check('全额现金退款：RefundPayments 为空、净额合计 0（不重复扣款）',
    abs($fullCashRefundPaySum) < 0.02 && abs($fullCashNetSum) < 0.02,
    json_encode(['refundPayments' => $fullCashData['RefundPayments'] ?? null,
        'net' => $fullCashData['NetPayments'] ?? null], JSON_UNESCAPED_UNICODE));
$fullCashRecon = callAction($controller, 'actionBossRecon', ['date' => $fullCashDay]);
$fullCashReconData = $fullCashRecon['data'] ?? [];
check('全额现金退款：对账 RefundChannels 为空，但退款资金方式显示现金 100/1 笔',
    count($fullCashReconData['RefundChannels'] ?? []) === 0
    && abs((float)($fullCashReconData['RefundByFundMode']['cash'] ?? 0) - 100.0) < 0.02
    && (int)($fullCashReconData['RefundByFundModeCounts']['cash'] ?? 0) === 1,
    json_encode(['refundChannels' => $fullCashReconData['RefundChannels'] ?? null,
        'mode' => $fullCashReconData['RefundByFundMode'] ?? null,
        'counts' => $fullCashReconData['RefundByFundModeCounts'] ?? null], JSON_UNESCAPED_UNICODE));
$fullCashDash = callAction($controller, 'actionBossDashboard', ['date' => $fullCashDay]);
$fullCashSales = callAction($controller, 'actionBossSalesDetail', [
    'range' => 'custom', 'dateFrom' => $fullCashDay, 'dateTo' => $fullCashDay,
]);
check('全额现金退款：老板首页/营业明细同样返回 cash=100/1 笔',
    abs((float)($fullCashDash['data']['RefundByFundMode']['cash'] ?? 0) - 100.0) < 0.02
    && (int)($fullCashDash['data']['RefundByFundModeCounts']['cash'] ?? 0) === 1
    && abs((float)($fullCashSales['data']['RefundByFundMode']['cash'] ?? 0) - 100.0) < 0.02
    && (int)($fullCashSales['data']['RefundByFundModeCounts']['cash'] ?? 0) === 1,
    json_encode(['dashboard' => $fullCashDash['data']['RefundByFundModeCounts'] ?? null,
        'sales' => $fullCashSales['data']['RefundByFundModeCounts'] ?? null], JSON_UNESCAPED_UNICODE));

// ============================================================
// 场景 T：历史 origin 部分退 50（扫码原支付 100）。RefundChannels 必须按扫码
// 分摊金额 50 且 refundCount=1；不能出现“金额 50 / 0 笔”。
// ============================================================
$originDay = date('Y-m-d', strtotime('-7 days'));
$orderT = makeOrder($pdo, $shop, 'REV-ORIGIN-PART-T', 'T-FUND', '已结账',
    ['amount' => 100, 'subtotal' => 100, 'items' => 1, 'qty' => 2]);
$itemT = makeItem($pdo, $shop, $orderT, makeProduct($pdo, $shop, '原路部分退款菜', 100), '原路部分退款菜', 2, 0, 0, 50.0);
makePayment($pdo, $shop, $orderT, 'REV-ORIGIN-PART-T', 100, 1, '扫码');
$originAt = $originDay . ' 11:00:00';
execSql($pdo, 'UPDATE tbl_orders SET Time=:t,RefundAmount=50 WHERE Id=:o', [':t' => $originAt, ':o' => $orderT]);
execSql($pdo, 'UPDATE tbl_order_payment SET paid_at=:t WHERE order_id=:o', [':t' => $originAt, ':o' => $orderT]);
execSql($pdo, 'UPDATE tbl_order_items SET refunded_qty=1 WHERE id=:i', [':i' => $itemT]);
makeHistoricalRefund($pdo, $shop, $orderT, 'REV-ORIGIN-PART-T', 50.0, 'origin', 'partial');
$originSummary = callAction($controller, 'actionReportsummary', [
    'range' => 'custom', 'from' => $originDay, 'to' => $originDay,
]);
$originData = $originSummary['data'] ?? [];
$originNetSum = array_sum(array_map('floatval', $originData['NetPayments'] ?? []));
check('origin 部分退 50：退款资金方式 origin=50/1 笔',
    abs((float)($originData['RefundByFundMode']['origin'] ?? 0) - 50.0) < 0.02
    && (int)($originData['RefundByFundModeCounts']['origin'] ?? 0) === 1,
    json_encode(['mode' => $originData['RefundByFundMode'] ?? null,
        'counts' => $originData['RefundByFundModeCounts'] ?? null], JSON_UNESCAPED_UNICODE));
$originRecon = callAction($controller, 'actionBossRecon', ['date' => $originDay]);
$originReconData = $originRecon['data'] ?? [];
$originScanAmount = 0.0; $originScanCount = -1; $originScanSalesCount = -1;
foreach (($originReconData['RefundChannels'] ?? []) as $ch) {
    if ((string)($ch['method'] ?? '') === '扫码') {
        $originScanAmount = (float)($ch['amount'] ?? 0);
        $originScanCount = (int)($ch['refundCount'] ?? -1);
    }
}
foreach (($originReconData['SalesChannels'] ?? []) as $ch) {
    if ((string)($ch['method'] ?? '') === '扫码') $originScanSalesCount = (int)($ch['salesCount'] ?? -1);
}
check('origin 部分退 50：RefundChannels 扫码金额 50 且退款笔数 1（销售笔数仍为 1）',
    abs($originScanAmount - 50.0) < 0.02 && $originScanCount === 1 && $originScanSalesCount === 1,
    'amount=' . $originScanAmount . ' refundCount=' . $originScanCount . ' salesCount=' . $originScanSalesCount);
check('origin 部分退 50：净额扫码 50、合计 50，不重复扣减',
    abs((float)($originData['SalesPayments']['scan'] ?? 0) - 100.0) < 0.02
    && abs((float)($originData['NetPayments']['scan'] ?? 0) - 50.0) < 0.02
    && abs($originNetSum - 50.0) < 0.02,
    json_encode(['sales' => $originData['SalesPayments'] ?? null,
        'refund' => $originData['RefundPayments'] ?? null,
        'net' => $originData['NetPayments'] ?? null], JSON_UNESCAPED_UNICODE));
$originExport = callAction($controller, 'actionReportexport', [
    'range' => 'custom', 'from' => $originDay, 'to' => $originDay, 'sections' => ['pay'],
]);
$originExportScan = null;
foreach (($originExport['data']['rows']['pay'] ?? []) as $row) {
    if ((string)($row['m'] ?? '') === '扫码') $originExportScan = $row;
}
check('origin 部分退 50：导出扫码 refundCount=1、refund=50，资金方式笔数存在',
    $originExportScan
    && (int)($originExportScan['refundCount'] ?? -1) === 1
    && abs((float)($originExportScan['refund'] ?? 0) - 50.0) < 0.02
    && (int)($originExport['data']['rows']['refundByFundModeCounts']['origin'] ?? 0) === 1,
    json_encode($originExportScan, JSON_UNESCAPED_UNICODE));

// ============================================================
// 场景 U：部分现金退 50 后整单退 50。全额后订单变已退单，RefundPayments 清空，
// 但退款资金方式必须保留 cash=100/2 笔。
// ============================================================
$cashSplitDay = date('Y-m-d', strtotime('-8 days'));
$orderU = makeOrder($pdo, $shop, 'REV-CASH-SPLIT-U', 'T-FUND', '已结账',
    ['amount' => 100, 'subtotal' => 100, 'items' => 1, 'qty' => 2]);
$itemU = makeItem($pdo, $shop, $orderU, makeProduct($pdo, $shop, '先部分后全退菜', 100), '先部分后全退菜', 2, 0, 0, 50.0);
makePayment($pdo, $shop, $orderU, 'REV-CASH-SPLIT-U', 100, 1, '扫码');
$cashSplitAt = $cashSplitDay . ' 12:00:00';
execSql($pdo, 'UPDATE tbl_orders SET Time=:t WHERE Id=:o', [':t' => $cashSplitAt, ':o' => $orderU]);
execSql($pdo, 'UPDATE tbl_order_payment SET paid_at=:t WHERE order_id=:o', [':t' => $cashSplitAt, ':o' => $orderU]);
$partU = callAction($controller, 'actionPosOrderRefund', [
    'orderId' => $orderU, 'reason' => '先部分退', 'fundMode' => 'cash', 'operatorNo' => 'REV-MGR',
    'items' => [['itemId' => $itemU, 'qty' => 1]], 'clientActionId' => 'test_cash_split_u1',
]);
$fullU = callAction($controller, 'actionPosOrderRefund', [
    'orderId' => $orderU, 'reason' => '再整单退', 'fundMode' => 'cash', 'operatorNo' => 'REV-MGR',
    'clientActionId' => 'test_cash_split_u2',
]);
check('部分现金退 50 后全退 50 成功', !empty($partU['success']) && !empty($fullU['success']),
    json_encode([$partU, $fullU], JSON_UNESCAPED_UNICODE));
$cashSplitSummary = callAction($controller, 'actionReportsummary', [
    'range' => 'custom', 'from' => $cashSplitDay, 'to' => $cashSplitDay,
]);
$cashSplitData = $cashSplitSummary['data'] ?? [];
$cashSplitRecon = callAction($controller, 'actionBossRecon', ['date' => $cashSplitDay]);
$cashSplitReconData = $cashSplitRecon['data'] ?? [];
check('部分现金 50 后全退 50：资金方式 cash=100/2 笔',
    abs((float)($cashSplitData['RefundByFundMode']['cash'] ?? 0) - 100.0) < 0.02
    && (int)($cashSplitData['RefundByFundModeCounts']['cash'] ?? 0) === 2
    && abs((float)($cashSplitReconData['RefundByFundMode']['cash'] ?? 0) - 100.0) < 0.02
    && (int)($cashSplitReconData['RefundByFundModeCounts']['cash'] ?? 0) === 2,
    json_encode(['mode' => $cashSplitData['RefundByFundMode'] ?? null,
        'counts' => $cashSplitData['RefundByFundModeCounts'] ?? null], JSON_UNESCAPED_UNICODE));
check('部分现金 50 后全退 50：RefundPayments/净额不重复扣减',
    abs(array_sum(array_map('floatval', $cashSplitData['RefundPayments'] ?? []))) < 0.02
    && abs(array_sum(array_map('floatval', $cashSplitData['NetPayments'] ?? []))) < 0.02,
    json_encode(['refund' => $cashSplitData['RefundPayments'] ?? null,
        'net' => $cashSplitData['NetPayments'] ?? null], JSON_UNESCAPED_UNICODE));

// ============================================================
// 场景 V：混合支付扫码 60 + 现金 40，历史 origin 部分退 50。
// 金额按 30/20 分摊，两个受影响渠道各记 1 笔退款，不能有金额无笔数。
// ============================================================
$mixedOriginDay = date('Y-m-d', strtotime('-9 days'));
$orderV = makeOrder($pdo, $shop, 'REV-ORIGIN-MIX-V', 'T-FUND', '已结账',
    ['amount' => 100, 'subtotal' => 100, 'items' => 1, 'qty' => 2]);
$itemV = makeItem($pdo, $shop, $orderV, makeProduct($pdo, $shop, '混合原路退款菜', 100), '混合原路退款菜', 2, 0, 0, 50.0);
makePayment($pdo, $shop, $orderV, 'REV-ORIGIN-MIX-V', 60, 1, '扫码');
makePayment($pdo, $shop, $orderV, 'REV-ORIGIN-MIX-V', 40, 2, '现金');
$mixedOriginAt = $mixedOriginDay . ' 13:00:00';
execSql($pdo, 'UPDATE tbl_orders SET Time=:t,RefundAmount=50 WHERE Id=:o', [':t' => $mixedOriginAt, ':o' => $orderV]);
execSql($pdo, 'UPDATE tbl_order_payment SET paid_at=:t WHERE order_id=:o', [':t' => $mixedOriginAt, ':o' => $orderV]);
execSql($pdo, 'UPDATE tbl_order_items SET refunded_qty=1 WHERE id=:i', [':i' => $itemV]);
makeHistoricalRefund($pdo, $shop, $orderV, 'REV-ORIGIN-MIX-V', 50.0, 'origin', 'partial');
$mixedOriginSummary = callAction($controller, 'actionReportsummary', [
    'range' => 'custom', 'from' => $mixedOriginDay, 'to' => $mixedOriginDay,
]);
$mixedOriginData = $mixedOriginSummary['data'] ?? [];
$mixedOriginRecon = callAction($controller, 'actionBossRecon', ['date' => $mixedOriginDay]);
$mixedOriginReconData = $mixedOriginRecon['data'] ?? [];
$mixOrigScanAmt = 0.0; $mixOrigCashAmt = 0.0; $mixOrigScanCnt = -1; $mixOrigCashCnt = -1;
foreach (($mixedOriginReconData['RefundChannels'] ?? []) as $ch) {
    if ((string)($ch['method'] ?? '') === '扫码') {
        $mixOrigScanAmt = (float)($ch['amount'] ?? 0);
        $mixOrigScanCnt = (int)($ch['refundCount'] ?? -1);
    }
    if ((string)($ch['method'] ?? '') === '现金') {
        $mixOrigCashAmt = (float)($ch['amount'] ?? 0);
        $mixOrigCashCnt = (int)($ch['refundCount'] ?? -1);
    }
}
check('混合支付 origin 退 50：分摊扫码 30/现金 20，各 1 笔',
    abs($mixOrigScanAmt - 30.0) < 0.02 && $mixOrigScanCnt === 1
    && abs($mixOrigCashAmt - 20.0) < 0.02 && $mixOrigCashCnt === 1,
    'scan=' . $mixOrigScanAmt . '/' . $mixOrigScanCnt . ' cash=' . $mixOrigCashAmt . '/' . $mixOrigCashCnt);
check('混合支付 origin 退 50：资金方式 origin=50/1 笔，净额扫码 30/现金 20',
    abs((float)($mixedOriginData['RefundByFundMode']['origin'] ?? 0) - 50.0) < 0.02
    && (int)($mixedOriginData['RefundByFundModeCounts']['origin'] ?? 0) === 1
    && abs((float)($mixedOriginData['NetPayments']['scan'] ?? 0) - 30.0) < 0.02
    && abs((float)($mixedOriginData['NetPayments']['cash'] ?? 0) - 20.0) < 0.02,
    json_encode(['mode' => $mixedOriginData['RefundByFundMode'] ?? null,
        'counts' => $mixedOriginData['RefundByFundModeCounts'] ?? null,
        'net' => $mixedOriginData['NetPayments'] ?? null], JSON_UNESCAPED_UNICODE));

// ============================================================
// 场景 W：三渠道 origin 退 1.00，按 1/3 分摊产生分级尾差。金额合计必须精确
// 等于 1.00；每个实际分到金额的渠道 refundCount 必须为 1，不能因尾差出现
// “金额 > 0 / 0 笔”。
// ============================================================
$roundingDay = date('Y-m-d', strtotime('-10 days'));
$orderW = makeOrder($pdo, $shop, 'REV-ORIGIN-ROUND-W', 'T-FUND', '已结账',
    ['amount' => 3, 'subtotal' => 3, 'items' => 1, 'qty' => 3]);
$itemW = makeItem($pdo, $shop, $orderW, makeProduct($pdo, $shop, '三渠道尾差菜', 100), '三渠道尾差菜', 3, 0, 0, 1.0);
makePayment($pdo, $shop, $orderW, 'REV-ORIGIN-ROUND-W', 1, 1, '扫码');
makePayment($pdo, $shop, $orderW, 'REV-ORIGIN-ROUND-W', 1, 2, '现金');
makePayment($pdo, $shop, $orderW, 'REV-ORIGIN-ROUND-W', 1, 3, '银行卡');
$roundingAt = $roundingDay . ' 14:00:00';
execSql($pdo, 'UPDATE tbl_orders SET Time=:t,RefundAmount=1 WHERE Id=:o', [':t' => $roundingAt, ':o' => $orderW]);
execSql($pdo, 'UPDATE tbl_order_payment SET paid_at=:t WHERE order_id=:o', [':t' => $roundingAt, ':o' => $orderW]);
execSql($pdo, 'UPDATE tbl_order_items SET refunded_qty=1 WHERE id=:i', [':i' => $itemW]);
makeHistoricalRefund($pdo, $shop, $orderW, 'REV-ORIGIN-ROUND-W', 1.0, 'origin', 'partial');
$roundingRecon = callAction($controller, 'actionBossRecon', ['date' => $roundingDay]);
$roundingData = $roundingRecon['data'] ?? [];
$roundingSum = 0.0; $roundingRows = 0; $roundingBad = [];
foreach (($roundingData['RefundChannels'] ?? []) as $ch) {
    $amt = (float)($ch['amount'] ?? 0);
    $cnt = (int)($ch['refundCount'] ?? 0);
    $roundingRows++;
    $roundingSum += $amt;
    if ($amt > 0.0001 && $cnt !== 1) $roundingBad[] = $ch;
}
check('三渠道 origin 退 1.00：分级尾差后金额合计仍为 1.00，3 个渠道各 1 笔',
    $roundingRows === 3 && abs($roundingSum - 1.0) < 0.005 && count($roundingBad) === 0,
    json_encode(['rows' => $roundingRows, 'sum' => $roundingSum,
        'bad' => $roundingBad, 'channels' => $roundingData['RefundChannels'] ?? null], JSON_UNESCAPED_UNICODE));
$roundingSummary = callAction($controller, 'actionReportsummary', [
    'range' => 'custom', 'from' => $roundingDay, 'to' => $roundingDay,
]);
$roundingSummaryData = $roundingSummary['data'] ?? [];
check('三渠道 origin 退 1.00：RefundPayments 合计 1.00、资金方式 origin=1.00/1 笔、净额合计 2.00',
    abs(array_sum(array_map('floatval', $roundingSummaryData['RefundPayments'] ?? [])) - 1.0) < 0.005
    && abs((float)($roundingSummaryData['RefundByFundMode']['origin'] ?? 0) - 1.0) < 0.02
    && (int)($roundingSummaryData['RefundByFundModeCounts']['origin'] ?? 0) === 1
    && abs(array_sum(array_map('floatval', $roundingSummaryData['NetPayments'] ?? [])) - 2.0) < 0.02,
    json_encode(['refund' => $roundingSummaryData['RefundPayments'] ?? null,
        'mode' => $roundingSummaryData['RefundByFundMode'] ?? null,
        'counts' => $roundingSummaryData['RefundByFundModeCounts'] ?? null,
        'net' => $roundingSummaryData['NetPayments'] ?? null], JSON_UNESCAPED_UNICODE));

echo "\nRESULT pass={$passCount} fail={$failCount}\n";
exit($failCount === 0 ? 0 : 1);
