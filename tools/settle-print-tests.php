<?php

declare(strict_types=1);

/**
 * 点餐宝结账后前台自动打印结账单（settle）测试（隔离库）。
 *
 * 前置：LICENSE_TEST_DSN 指向已执行 db/schema.sql 的空库。
 * 覆盖：部分收款不打印、最终收齐一张票、会员余额、幂等/并发、事务回滚、
 *       无前台机、USB local、网口 net、状态查询、重打、并台组、收银端不重复。
 *
 * 用法：php tools/settle-print-tests.php
 */

$root = dirname(__DIR__);
$dsn = getenv('LICENSE_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306;dbname=cashreg_settle_print_test';
$user = getenv('LICENSE_TEST_USER') ?: 'wsluser';
$pass = getenv('LICENSE_TEST_PASS') ?: 'wsluser';

defined('YII_DEBUG') or define('YII_DEBUG', false);
defined('YII_ENV') or define('YII_ENV', 'test');
require $root . '/backend-interface-yii2.0.55/vendor/autoload.php';
require $root . '/backend-interface-yii2.0.55/vendor/yiisoft/yii2/Yii.php';

$config = require $root . '/backend-interface-yii2.0.55/config/web.php';
$config['components']['db'] = [
    'class' => \yii\db\Connection::class,
    'dsn' => $dsn, 'username' => $user, 'password' => $pass, 'charset' => 'utf8mb4',
];
new \yii\web\Application($config);

use app\controllers\TblgoodsController;
use app\print\PrintPlanner;

$pdo = Yii::$app->db->getMasterPdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$shop = 'S-SETTLE-T';
$shopB = 'S-SETTLE-B';
$machine = 'SETTLETEST01';
$machineB = 'SETTLETEST02';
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

function row(PDO $pdo, string $sql, array $params = []): array
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return is_array($r) ? $r : [];
}

function rows(PDO $pdo, string $sql, array $params = []): array
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function cleanupShop(PDO $pdo, string $shop): void
{
    foreach ([
        'DELETE FROM tbl_print_plan_items WHERE shop_code=:s',
        'DELETE FROM tbl_print_tasks WHERE shop_code=:s',
        'DELETE FROM tbl_print_events WHERE shop_code=:s',
        'DELETE FROM tbl_client_actions WHERE shop_code=:s',
        'DELETE FROM tbl_order_cancel_audits WHERE shop_code=:s',
        'DELETE FROM tbl_order_refund_items WHERE shop_code=:s',
        'DELETE FROM tbl_order_refunds WHERE shop_code=:s',
        'DELETE FROM tbl_order_payment WHERE shop_code=:s',
        'DELETE FROM tbl_order_items WHERE shop_code=:s',
        'DELETE FROM tbl_orders WHERE shop_code=:s',
        'DELETE FROM tbl_tables WHERE shop_code=:s',
        'DELETE FROM tbl_products WHERE shop_code=:s',
        'DELETE FROM tbl_printers WHERE shop_code=:s',
        'DELETE FROM tbl_print_agent_heartbeat WHERE shop_code=:s',
        'DELETE FROM tbl_device_binds WHERE shop_code=:s',
        'DELETE FROM tbl_member_logs WHERE member_id IN (SELECT id FROM tbl_members WHERE shop_code=:s)',
        'DELETE FROM tbl_member_level WHERE shop_code=:s',
        'DELETE FROM tbl_members WHERE shop_code=:s',
        'DELETE FROM tbl_cashiers WHERE shop_code=:s',
        'DELETE FROM tbl_op_logs WHERE operator_no=:s',
    ] as $sql) {
        $params = str_contains($sql, 'operator_no=:s')
            ? [':s' => 'SETTLE-WAITER']
            : [':s' => $shop];
        execSql($pdo, $sql, $params);
    }
}

function setMachine(string $code): void
{
    Yii::$app->request->headers->set('X-Machine-Code', $code);
}

function callAction(TblgoodsController $controller, string $method, array $body): array
{
    Yii::$app->request->setRawBody(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    return $controller->{$method}();
}

function settleOrder(TblgoodsController $controller, int $orderId, float $amount,
                     array $extra = []): array
{
    $body = array_merge([
        'orderId' => $orderId,
        'method' => '现金',
        'amount' => $amount,
        'clientActionId' => 'settle-' . $orderId . '-' . bin2hex(random_bytes(4)),
        'operatorNo' => 'SETTLE-WAITER',
        'device' => '点餐宝-前台测试',
    ], $extra);
    return callAction($controller, 'actionPosOrderPay', $body);
}

function makeProduct(PDO $pdo, string $shop, string $name, float $price = 10.0): int
{
    execSql($pdo,
        "INSERT INTO tbl_products(shop_code,code,name,category,price,stock_qty,use_stock,soldout,price_mode,stall_id)
         VALUES(:s,:code,:name,'测试',:price,1000,0,0,'unit',0)",
        [':s' => $shop, ':code' => 'SP-' . bin2hex(random_bytes(4)), ':name' => $name, ':price' => $price]);
    return (int)$pdo->lastInsertId();
}

function makeOrder(PDO $pdo, string $shop, string $orderNo, string $tableNo, float $amount,
                   array $overrides = []): int
{
    $o = array_merge([
        'Status' => '进行中',
        'People' => 2,
        'ItemCount' => 1,
        'QtyCount' => 1,
        'Remark' => '',
        'ServiceFee' => 0,
        'PromoId' => 0,
        'PromoName' => '',
        'PromoAmount' => 0,
        'MemberId' => 0,
        'MemberName' => '',
        'MemberLevel' => '',
        'MemberDiscount' => 0,
        'CouponId' => 0,
        'CouponName' => '',
        'CouponDiscount' => 0,
        'merged_into_id' => 0,
    ], $overrides);
    execSql($pdo,
        "INSERT INTO tbl_orders(shop_code,OrderNo,TableNo,merged_into_id,People,Status,Time,Waiter,Cashier,
             Amount,Subtotal,ItemCount,QtyCount,Dishes,Remark,ServiceFee,PromoId,PromoName,PromoAmount,
             MemberId,MemberName,MemberLevel,MemberDiscount,CouponId,CouponName,CouponDiscount)
         VALUES(:s,:no,:tn,:merge,:people,:st,:t,'SETTLE-WAITER','测试',
             :amount,:amount,:items,:qty,'[]',:remark,:fee,:pid,:pname,:pamt,
             :mid,:mname,:mlvl,:mdis,:cid,:cname,:cdis)",
        [
            ':s' => $shop, ':no' => $orderNo, ':tn' => $tableNo, ':merge' => (int)$o['merged_into_id'],
            ':people' => (int)$o['People'], ':st' => (string)$o['Status'], ':t' => date('Y-m-d H:i:s'),
            ':amount' => $amount, ':items' => (int)$o['ItemCount'], ':qty' => (int)$o['QtyCount'],
            ':remark' => (string)$o['Remark'], ':fee' => $o['ServiceFee'],
            ':pid' => (int)$o['PromoId'], ':pname' => (string)$o['PromoName'], ':pamt' => $o['PromoAmount'],
            ':mid' => (int)$o['MemberId'], ':mname' => (string)$o['MemberName'], ':mlvl' => (string)$o['MemberLevel'],
            ':mdis' => $o['MemberDiscount'], ':cid' => (int)$o['CouponId'],
            ':cname' => (string)$o['CouponName'], ':cdis' => $o['CouponDiscount'],
        ]);
    return (int)$pdo->lastInsertId();
}

function makeItem(PDO $pdo, string $shop, int $orderId, int $productId, string $name,
                  int $qty, int $returnQty = 0, int $refundedQty = 0, float $price = 10.0): int
{
    execSql($pdo,
        "INSERT INTO tbl_order_items(shop_code,order_id,product_id,product_name,price,qty,spec,
             served_qty,return_qty,refunded_qty,item_note)
         VALUES(:s,:o,:p,:name,:price,:qty,'微辣',0,:ret,:ref,'不要葱')",
        [':s' => $shop, ':o' => $orderId, ':p' => $productId, ':name' => $name,
         ':price' => $price, ':qty' => $qty, ':ret' => $returnQty, ':ref' => $refundedQty]);
    return (int)$pdo->lastInsertId();
}

function makeTable(PDO $pdo, string $shop, string $tableNo, int $orderId, float $amount = 0): int
{
    execSql($pdo,
        "INSERT INTO tbl_tables(shop_code,TableNo,Area,People,Status,OrderId,Amount,OrderedCount)
         VALUES(:s,:t,'测试区',2,'用餐中',:o,:a,1)",
        [':s' => $shop, ':t' => $tableNo, ':o' => $orderId, ':a' => $amount]);
    return (int)$pdo->lastInsertId();
}

function makeMember(PDO $pdo, string $shop, string $name, float $balance): int
{
    execSql($pdo,
        "INSERT INTO tbl_members(shop_code,card_no,name,phone,level,balance,points,status)
         VALUES(:s,:card,:name,:phone,'普通',:bal,0,'正常')",
        [':s' => $shop, ':card' => 'CARD-' . bin2hex(random_bytes(4)),
         ':name' => $name, ':phone' => '139' . random_int(10000000, 99999999), ':bal' => $balance]);
    return (int)$pdo->lastInsertId();
}

function makeCashier(PDO $pdo, string $shop, string $no, string $name): void
{
    execSql($pdo,
        "INSERT INTO tbl_cashiers(employee_no,name,phone,password_hash,role,shop_code,status,token,token_expires_at)
         VALUES(:no,:name,'13900000000','x','店长',:s,'正常',:token,:exp)",
        [':no' => $no, ':name' => $name, ':s' => $shop, ':token' => 'token-' . bin2hex(random_bytes(6)),
         ':exp' => date('Y-m-d H:i:s', time() + 86400)]);
}

function bindMachine(PDO $pdo, string $machine, string $shop, string $name): void
{
    execSql($pdo,
        "INSERT INTO tbl_device_binds(machine_code,shop_code,terminal_no,bind_code,device_name,bound_at,status,created_at)
         VALUES(:m,:s,'01','TEST',:name,:t,'正常',:t)",
        [':m' => $machine, ':s' => $shop, ':name' => $name, ':t' => date('Y-m-d H:i:s')]);
}

function eventsOf(PDO $pdo, string $shop, int $orderId): array
{
    return rows($pdo,
        "SELECT * FROM tbl_print_events WHERE shop_code=:s AND order_id=:o AND event_type='settle' ORDER BY id ASC",
        [':s' => $shop, ':o' => $orderId]);
}

function eventById(PDO $pdo, string $shop, string $eventId): array
{
    return row($pdo,
        'SELECT * FROM tbl_print_events WHERE shop_code=:s AND event_id=:e LIMIT 1',
        [':s' => $shop, ':e' => $eventId]);
}

function payloadOf(array $event): array
{
    $p = json_decode((string)($event['payload'] ?? ''), true);
    return is_array($p) ? $p : [];
}

function planOne(PDO $pdo, string $shop, string $eventId): array
{
    $event = eventById($pdo, $shop, $eventId);
    if (!$event) throw new RuntimeException('event not found: ' . $eventId);
    $planner = new PrintPlanner();
    $pdo->beginTransaction();
    try {
        $r = $planner->planEvent($pdo, $event);
        $pdo->commit();
        return $r;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/**
 * 两个独立 PHP 进程同时执行同一收款请求，验证订单行锁/唯一事件。
 */
function runPair(string $root, string $dsn, string $user, string $pass, string $shop, string $machine,
                 string $action, array $bodyA, array $bodyB): array
{
    $dir = sys_get_temp_dir() . '/cr_settle_conc_' . bin2hex(random_bytes(4));
    @mkdir($dir, 0777, true);
    $start = $dir . '/start';
    $procs = [];
    $outs = [];
    foreach ([$bodyA, $bodyB] as $i => $body) {
        $job = $dir . '/job' . $i . '.json';
        file_put_contents($job, json_encode([
            'shop' => $shop, 'machine' => $machine, 'action' => $action,
            'body' => $body, 'start' => $start,
        ], JSON_UNESCAPED_UNICODE));
        $cmd = [PHP_BINARY, $root . '/tools/order-reversal-concurrent-worker.php', $job];
        $desc = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $procs[$i] = proc_open($cmd, $desc, $pipes, $root, [
            'LICENSE_TEST_DSN' => $dsn,
            'LICENSE_TEST_USER' => $user,
            'LICENSE_TEST_PASS' => $pass,
            'SystemRoot' => getenv('SystemRoot') ?: 'C:\\Windows',
        ]);
        $outs[$i] = $pipes;
    }
    usleep(800000);
    touch($start);
    $results = [];
    foreach ($procs as $i => $proc) {
        $stdout = stream_get_contents($outs[$i][1]);
        $stderr = stream_get_contents($outs[$i][2]);
        fclose($outs[$i][1]);
        fclose($outs[$i][2]);
        $code = proc_close($proc);
        $decoded = json_decode((string)$stdout, true);
        $results[$i] = is_array($decoded)
            ? $decoded
            : ['success' => false, 'message' => 'worker output invalid: ' . $stdout . ' ' . $stderr, 'exit' => $code];
    }
    array_map('unlink', glob($dir . '/*'));
    @rmdir($dir);
    return $results;
}

// ============================================================
// 初始化
// ============================================================
cleanupShop($pdo, $shop);
cleanupShop($pdo, $shopB);
bindMachine($pdo, $machine, $shop, '结账打印测试机');
bindMachine($pdo, $machineB, $shopB, '跨店测试机');
makeCashier($pdo, $shop, 'SETTLE-WAITER', '点餐宝测试服务员');
setMachine($machine);
$controller = new TblgoodsController('tblgoods', Yii::$app);

// ============================================================
// 1. 部分收款不生成事件；最终收齐恰好一张；同 clientActionId 幂等
// ============================================================
$p1 = makeProduct($pdo, $shop, '部分收款菜');
$o1 = makeOrder($pdo, $shop, 'SETTLE-PART-1', 'ST-01', 10);
makeItem($pdo, $shop, $o1, $p1, '部分收款菜', 1);
makeTable($pdo, $shop, 'ST-01', $o1, 10);

$partial = settleOrder($controller, $o1, 4, ['clientActionId' => 'settle-part-a']);
check('部分收款请求成功', !empty($partial['success']), json_encode($partial, JSON_UNESCAPED_UNICODE));
check('部分收款未结账', empty($partial['data']['settled']));
check('部分收款不返回 printEventId', empty($partial['data']['printEventId']));
check('部分收款不写 settle 事件', count(eventsOf($pdo, $shop, $o1)) === 0);
check('部分收款订单仍进行中',
    (string)scalar($pdo, 'SELECT Status FROM tbl_orders WHERE Id=:o', [':o' => $o1]) === '进行中');

$finalBody = [
    'orderId' => $o1, 'method' => '现金', 'amount' => 6,
    'clientActionId' => 'settle-part-b', 'operatorNo' => 'SETTLE-WAITER',
    'device' => '点餐宝-前台测试',
];
$final = callAction($controller, 'actionPosOrderPay', $finalBody);
check('最终收齐结账成功', !empty($final['success']) && !empty($final['data']['settled']),
    json_encode($final, JSON_UNESCAPED_UNICODE));
$ev1 = eventsOf($pdo, $shop, $o1);
check('最终收齐恰好一个 settle 事件', count($ev1) === 1, 'count=' . count($ev1));
$ev1Id = (string)($final['data']['printEventId'] ?? '');
check('pos-order-pay 返回 printEventId 且与事件一致',
    $ev1Id !== '' && $ev1 && (string)$ev1[0]['event_id'] === $ev1Id);
check('pos-order-pay 返回 frontPrintStatus=queued', (string)($final['data']['frontPrintStatus'] ?? '') === 'queued');
check('未规划时 frontPrintTaskId=0', (int)($final['data']['frontPrintTaskId'] ?? -1) === 0);
check('订单已结账',
    (string)scalar($pdo, 'SELECT Status FROM tbl_orders WHERE Id=:o', [':o' => $o1]) === '已结账');
check('桌台已待清台',
    (string)scalar($pdo, 'SELECT Status FROM tbl_tables WHERE OrderId=:o', [':o' => $o1]) === '待清台');

$ep1 = payloadOf($ev1[0]);
check('事件 sourceCode=waiter', (string)$ev1[0]['source_code'] === 'waiter');
check('事件保留原始 device 文本', (string)$ev1[0]['device'] === '点餐宝-前台测试');
check('事件 requestId 基于门店+订单稳定',
    (string)$ev1[0]['request_id'] === 'settle:' . $shop . ':' . $o1);
check('事件行由服务端订单明细重建', count($ep1['lines'] ?? []) === 1
    && (int)$ep1['lines'][0]['qty'] === 1
    && (float)$ep1['lines'][0]['price'] === 10.0
    && (float)$ep1['lines'][0]['amount'] === 10.0);
check('事件 context 含服务端应收/支付',
    (string)($ep1['context']['amountDue'] ?? '') === '10.00'
    && str_contains((string)($ep1['context']['payment'] ?? ''), '现金'));

$snap = json_decode((string)scalar($pdo,
    'SELECT response_snapshot FROM tbl_client_actions WHERE shop_code=:s AND client_action_id=:a',
    [':s' => $shop, ':a' => 'settle-part-b']), true);
check('printEventId 进入 clientActionId 幂等快照',
    is_array($snap) && (string)($snap['data']['printEventId'] ?? '') === $ev1Id);

$retry = callAction($controller, 'actionPosOrderPay', $finalBody);
check('同一 clientActionId 重试返回同一 printEventId',
    !empty($retry['success']) && (string)($retry['data']['printEventId'] ?? '') === $ev1Id);
check('同一 clientActionId 重试不重复收款',
    (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_order_payment WHERE order_id=:o', [':o' => $o1]) === 2);
check('同一 clientActionId 重试不重复事件', count(eventsOf($pdo, $shop, $o1)) === 1);

$afterSettled = settleOrder($controller, $o1, 6, ['clientActionId' => 'settle-part-c']);
check('结账后用新 clientActionId 再收款失败', empty($afterSettled['success']),
    json_encode($afterSettled, JSON_UNESCAPED_UNICODE));
check('结账后仍只有一个 settle 事件', count(eventsOf($pdo, $shop, $o1)) === 1);

// ============================================================
// 2. 会员余额抵扣 + 现金补收：部分不打印，最终一张，金额覆盖会员抵扣
// ============================================================
$p2 = makeProduct($pdo, $shop, '会员结账菜');
$o2 = makeOrder($pdo, $shop, 'SETTLE-MEMBER-1', 'ST-02', 10, ['MemberLevel' => '普通']);
makeItem($pdo, $shop, $o2, $p2, '会员结账菜', 1);
makeTable($pdo, $shop, 'ST-02', $o2, 10);
$memberId = makeMember($pdo, $shop, '会员甲', 100);

$mBal = settleOrder($controller, $o2, 0, [
    'method' => '会员余额', 'balanceUsed' => 5, 'memberId' => $memberId,
    'clientActionId' => 'settle-member-bal',
]);
check('会员余额部分抵扣成功', !empty($mBal['success']) && empty($mBal['data']['settled']),
    json_encode($mBal, JSON_UNESCAPED_UNICODE));
check('会员余额部分抵扣不打印', count(eventsOf($pdo, $shop, $o2)) === 0);
check('会员余额已扣减 5',
    abs((float)scalar($pdo, 'SELECT balance FROM tbl_members WHERE id=:i', [':i' => $memberId]) - 95.0) < 0.001);

$mCash = settleOrder($controller, $o2, 5, ['clientActionId' => 'settle-member-cash']);
check('会员+现金收齐结账成功', !empty($mCash['success']) && !empty($mCash['data']['settled']),
    json_encode($mCash, JSON_UNESCAPED_UNICODE));
$ev2 = eventsOf($pdo, $shop, $o2);
check('会员支付路径恰好一个 settle 事件', count($ev2) === 1);
$ep2 = payloadOf($ev2[0]);
check('结账票含会员余额抵扣', (string)($ep2['balanceUsed'] ?? '') === '5.00');
check('结账票含实收现金', (string)($ep2['received'] ?? '') === '5.00');
check('结账票支付方式包含会员余额',
    str_contains((string)($ep2['payMethod'] ?? ''), '会员余额'));
check('结账票 context 支付摘要含会员余额',
    str_contains((string)($ep2['context']['payment'] ?? ''), '会员余额'));
check('会员支付积分已发放',
    (int)scalar($pdo, 'SELECT points FROM tbl_members WHERE id=:i', [':i' => $memberId]) === 10);
check('会员支付两笔流水（余额+现金）',
    (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_order_payment WHERE order_id=:o', [':o' => $o2]) === 2);

// ============================================================
// 3. 并台组：只生成主单一张 settle，内容覆盖整组
// ============================================================
$p3a = makeProduct($pdo, $shop, '并台菜A');
$p3b = makeProduct($pdo, $shop, '并台菜B');
$o3m = makeOrder($pdo, $shop, 'SETTLE-GROUP-M', 'ST-03M', 10);
$o3c = makeOrder($pdo, $shop, 'SETTLE-GROUP-C', 'ST-03C', 20, ['merged_into_id' => $o3m]);
makeItem($pdo, $shop, $o3m, $p3a, '并台菜A', 1);
makeItem($pdo, $shop, $o3c, $p3b, '并台菜B', 2);
makeTable($pdo, $shop, 'ST-03M', $o3m, 10);
makeTable($pdo, $shop, 'ST-03C', $o3c, 10);
$g = settleOrder($controller, $o3m, 30, ['clientActionId' => 'settle-group-1']);
check('并台组收齐成功', !empty($g['success']) && !empty($g['data']['settled']),
    json_encode($g, JSON_UNESCAPED_UNICODE));
check('并台组主单恰好一张 settle', count(eventsOf($pdo, $shop, $o3m)) === 1);
check('并台子单不单独生成事件', count(eventsOf($pdo, $shop, $o3c)) === 0);
$ev3 = eventsOf($pdo, $shop, $o3m);
$ep3 = payloadOf($ev3[0]);
check('并台票覆盖整组有效菜品',
    count($ep3['lines'] ?? []) === 2
    && array_sum(array_map(static fn($l) => (int)$l['qty'], $ep3['lines'])) === 3);
check('并台票金额为整组应收', (float)($ep3['total'] ?? 0) === 30.0);
check('并台子单已结账',
    (string)scalar($pdo, 'SELECT Status FROM tbl_orders WHERE Id=:o', [':o' => $o3c]) === '已结账');
check('并台组两桌都待清台',
    (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_tables WHERE shop_code=:s AND OrderId IN (:a,:b) AND Status='待清台'",
        [':s' => $shop, ':a' => $o3m, ':b' => $o3c]) === 2);

// ============================================================
// 4. 已退菜数量不进入结账单
// ============================================================
$p4 = makeProduct($pdo, $shop, '退菜过滤');
$o4 = makeOrder($pdo, $shop, 'SETTLE-RETURN-1', 'ST-04', 20);
makeItem($pdo, $shop, $o4, $p4, '退菜过滤', 3, 1, 1); // 有效 1
makeTable($pdo, $shop, 'ST-04', $o4, 20);
$r4 = settleOrder($controller, $o4, 20, ['clientActionId' => 'settle-return-1']);
check('退菜订单结账成功', !empty($r4['success']));
$ep4 = payloadOf(eventsOf($pdo, $shop, $o4)[0]);
check('退菜/退款数量不进入结账票',
    count($ep4['lines'] ?? []) === 1
    && (int)$ep4['lines'][0]['qty'] === 1
    && (float)$ep4['lines'][0]['amount'] === 10.0);

// ============================================================
// 5. 主收银机自身结账不生成 waiter settle 事件
// ============================================================
$p5 = makeProduct($pdo, $shop, '收银台结账菜');
$o5 = makeOrder($pdo, $shop, 'SETTLE-CASHIER-1', 'ST-05', 10);
makeItem($pdo, $shop, $o5, $p5, '收银台结账菜', 1);
makeTable($pdo, $shop, 'ST-05', $o5, 10);
$r5 = settleOrder($controller, $o5, 10, [
    'device' => '收银台-01', 'clientActionId' => 'settle-cashier-1',
]);
check('收银台自身结账成功', !empty($r5['success']) && !empty($r5['data']['settled']));
check('收银台结账不返回 printEventId', empty($r5['data']['printEventId']));
check('收银台结账不生成 waiter settle 事件', count(eventsOf($pdo, $shop, $o5)) === 0);

// ============================================================
// 6. 打印事件写入失败 → 结账整体回滚
// ============================================================
$p6 = makeProduct($pdo, $shop, '回滚测试菜');
$o6 = makeOrder($pdo, $shop, 'SETTLE-ROLLBACK-1', 'ST-06', 10);
makeItem($pdo, $shop, $o6, $p6, '回滚测试菜', 1);
makeTable($pdo, $shop, 'ST-06', $o6, 10);
$reqId6 = 'settle:' . $shop . ':' . $o6;
$pdo->exec('DROP TRIGGER IF EXISTS trg_settle_print_fail');
$triggerOk = true;
try {
    $pdo->exec("CREATE TRIGGER trg_settle_print_fail BEFORE INSERT ON tbl_print_events
                FOR EACH ROW BEGIN
                  IF NEW.request_id = '{$reqId6}' THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced settle print event failure';
                  END IF;
                END");
} catch (Throwable $e) {
    $triggerOk = false;
    echo 'TRIGGER_SETUP_ERROR ' . $e->getMessage() . "\n";
}
check('打印失败触发器创建成功', $triggerOk);
if ($triggerOk) {
    $r6 = settleOrder($controller, $o6, 10, ['clientActionId' => 'settle-rollback-1']);
    check('打印事件写入失败时结账失败', empty($r6['success']), json_encode($r6, JSON_UNESCAPED_UNICODE));
    check('失败原因含 E_SETTLE_PRINT_EVENT_FAILED',
        str_contains((string)($r6['message'] ?? ''), 'E_SETTLE_PRINT_EVENT_FAILED'));
    check('打印事件失败订单仍进行中',
        (string)scalar($pdo, 'SELECT Status FROM tbl_orders WHERE Id=:o', [':o' => $o6]) === '进行中');
    check('打印事件失败不写支付流水',
        (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_order_payment WHERE order_id=:o', [':o' => $o6]) === 0);
    check('打印事件失败不写 settle 事件', count(eventsOf($pdo, $shop, $o6)) === 0);
    check('打印事件失败不写幂等快照',
        (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_client_actions WHERE shop_code=:s AND client_action_id=:a',
            [':s' => $shop, ':a' => 'settle-rollback-1']) === 0);
    $pdo->exec('DROP TRIGGER IF EXISTS trg_settle_print_fail');
}

// ============================================================
// 7. 无前台打印机 → 结账成功，事件 skipped/no_front_printer
// ============================================================
execSql($pdo, 'DELETE FROM tbl_printers WHERE shop_code=:s', [':s' => $shop]);
execSql($pdo, 'DELETE FROM tbl_print_agent_heartbeat WHERE shop_code=:s', [':s' => $shop]);
$p7 = makeProduct($pdo, $shop, '无打印机菜');
$o7 = makeOrder($pdo, $shop, 'SETTLE-NOPRINTER-1', 'ST-07', 10);
makeItem($pdo, $shop, $o7, $p7, '无打印机菜', 1);
makeTable($pdo, $shop, 'ST-07', $o7, 10);
$r7 = settleOrder($controller, $o7, 10, ['clientActionId' => 'settle-noprinter-1']);
check('无前台打印机时结账仍成功', !empty($r7['success']) && !empty($r7['data']['settled']));
$ev7Id = (string)($r7['data']['printEventId'] ?? '');
check('无前台打印机仍写 settle 事件', $ev7Id !== '' && count(eventsOf($pdo, $shop, $o7)) === 1);
try {
    $plan7 = planOne($pdo, $shop, $ev7Id);
    check('无前台打印机事件规划为 skipped', ($plan7['status'] ?? '') === 'skipped', json_encode($plan7, JSON_UNESCAPED_UNICODE));
} catch (Throwable $e) {
    check('无前台打印机事件规划为 skipped', false, $e->getMessage());
}
$ev7 = eventById($pdo, $shop, $ev7Id);
check('无前台打印机 plan_error=no_front_printer',
    (string)($ev7['plan_error'] ?? '') === 'no_front_printer');
$st7 = callAction($controller, 'actionSettlePrintStatus', ['orderId' => $o7, 'printEventId' => $ev7Id]);
check('状态查询返回 skipped_no_printer',
    !empty($st7['success']) && (string)($st7['data']['taskStatus'] ?? '') === 'skipped_no_printer',
    json_encode($st7, JSON_UNESCAPED_UNICODE));
check('状态查询给出未配置前台机提示',
    (string)($st7['data']['errorCode'] ?? '') === 'E_FRONT_PRINTER_MISSING'
    && str_contains((string)($st7['data']['message'] ?? ''), '未配置前台打印机'));

// ============================================================
// 8. USB 前台机 → local task，绑定正确代理/打印机；旧版式含金额摘要
// ============================================================
execSql($pdo,
    "INSERT INTO tbl_printers(shop_code,name,type,connection,address,local_name,bound_machine_code,
         paper_spec,front_doc_types,status,is_default,enabled)
     VALUES(:s,'前台USB','小票机','USB','','TP586L-A',:m,'80mm','settle','在线',1,1)",
    [':s' => $shop, ':m' => $machine]);
$usbPrinterId = (int)$pdo->lastInsertId();

$p8 = makeProduct($pdo, $shop, 'USB结账菜');
$o8 = makeOrder($pdo, $shop, 'SETTLE-USB-1', 'ST-08', 10, [
    'ServiceFee' => 2, 'PromoId' => 0, 'PromoName' => '活动优惠',
    'PromoAmount' => 1, 'MemberDiscount' => 1, 'CouponDiscount' => 1,
]);
makeItem($pdo, $shop, $o8, $p8, 'USB结账菜', 1);
makeTable($pdo, $shop, 'ST-08', $o8, 10);
$r8 = settleOrder($controller, $o8, 9, [
    'changeAmount' => 1, 'paidAmount' => 10, 'clientActionId' => 'settle-usb-1',
]);
check('USB 场景结账成功', !empty($r8['success']) && !empty($r8['data']['settled']),
    json_encode($r8, JSON_UNESCAPED_UNICODE));
$ev8Id = (string)($r8['data']['printEventId'] ?? '');
$ev8 = eventById($pdo, $shop, $ev8Id);
$ep8 = payloadOf($ev8);
check('结账票含服务费/优惠/券/实收/找零/实付',
    (string)($ep8['serviceFee'] ?? '') === '2.00'
    && (string)($ep8['discount'] ?? '') === '2.00'
    && (string)($ep8['couponDiscount'] ?? '') === '1.00'
    && (string)($ep8['received'] ?? '') === '9.00'
    && (string)($ep8['change'] ?? '') === '1.00'
    && (string)($ep8['tendered'] ?? '') === '10.00');
check('结账票 context 支付摘要完整',
    str_contains((string)($ep8['context']['payment'] ?? ''), '服务费')
    && str_contains((string)($ep8['context']['payment'] ?? ''), '找零'));
try {
    $plan8 = planOne($pdo, $shop, $ev8Id);
    check('USB 事件规划为 planned', ($plan8['status'] ?? '') === 'planned', json_encode($plan8, JSON_UNESCAPED_UNICODE));
} catch (Throwable $e) {
    check('USB 事件规划为 planned', false, $e->getMessage());
}
$task8 = row($pdo, 'SELECT * FROM tbl_print_tasks WHERE shop_code=:s AND event_id=:e LIMIT 1',
    [':s' => $shop, ':e' => $ev8Id]);
check('USB 生成 local 任务', (string)($task8['route'] ?? '') === 'local');
check('USB 任务绑定正确打印机', (int)($task8['printer_id'] ?? 0) === $usbPrinterId);
check('USB 任务指定正确代理与系统打印机名',
    (string)($task8['target_agent_id'] ?? '') === 'SETTLETEST01'
    && (string)($task8['local_name'] ?? '') === 'TP586L-A',
    'agent=' . ($task8['target_agent_id'] ?? '') . ' local=' . ($task8['local_name'] ?? ''));
check('USB local 任务载荷为 receipt_json', (string)($task8['payload_format'] ?? '') === 'receipt_json');
$receipt8 = json_decode((string)($task8['payload'] ?? ''), true);
check('USB 80mm 票面 paperWidth=80', (int)($receipt8['paperWidth'] ?? 0) === 80);
$summaryLabels = array_map(static fn($r) => (string)($r['label'] ?? ''), (array)($receipt8['summary'] ?? []));
check('旧版式结账单包含服务费/优惠/应收/支付摘要',
    in_array('服务费', $summaryLabels, true)
    && in_array('优惠', $summaryLabels, true)
    && in_array('券抵扣', $summaryLabels, true)
    && in_array('应收', $summaryLabels, true)
    && in_array('支付', $summaryLabels, true),
    implode(',', $summaryLabels));

// ============================================================
// 9. 网口前台机 → net task；状态查询/门店隔离/任务终态
// ============================================================
execSql($pdo, 'DELETE FROM tbl_printers WHERE shop_code=:s', [':s' => $shop]);
execSql($pdo,
    "INSERT INTO tbl_printers(shop_code,name,type,connection,address,local_name,paper_spec,front_doc_types,status,is_default,enabled)
     VALUES(:s,'前台网口','小票机','网口','192.168.50.20:9100','','58mm','settle','在线',1,1)",
    [':s' => $shop]);
$netPrinterId = (int)$pdo->lastInsertId();

$p9 = makeProduct($pdo, $shop, '网口结账菜');
$o9 = makeOrder($pdo, $shop, 'SETTLE-NET-1', 'ST-09', 10);
makeItem($pdo, $shop, $o9, $p9, '网口结账菜', 1);
makeTable($pdo, $shop, 'ST-09', $o9, 10);
$r9 = settleOrder($controller, $o9, 10, ['clientActionId' => 'settle-net-1']);
check('网口场景结账成功', !empty($r9['success']) && !empty($r9['data']['settled']));
$ev9Id = (string)($r9['data']['printEventId'] ?? '');
try {
    $plan9 = planOne($pdo, $shop, $ev9Id);
    check('网口事件规划为 planned', ($plan9['status'] ?? '') === 'planned', json_encode($plan9, JSON_UNESCAPED_UNICODE));
} catch (Throwable $e) {
    check('网口事件规划为 planned', false, $e->getMessage());
}
$task9 = row($pdo, 'SELECT * FROM tbl_print_tasks WHERE shop_code=:s AND event_id=:e LIMIT 1',
    [':s' => $shop, ':e' => $ev9Id]);
check('网口生成 net 任务', (string)($task9['route'] ?? '') === 'net');
check('网口任务目标 IP/端口正确',
    (string)($task9['target_ip'] ?? '') === '192.168.50.20'
    && (int)($task9['target_port'] ?? 0) === 9100);
check('网口任务载荷为 escpos_raw', (string)($task9['payload_format'] ?? '') === 'escpos_raw');
$raw9 = base64_decode((string)($task9['payload'] ?? ''), true);
check('网口 ESC/POS 载荷非空', is_string($raw9) && strlen($raw9) > 50);

$st9 = callAction($controller, 'actionSettlePrintStatus', ['orderId' => $o9, 'printEventId' => $ev9Id]);
check('net 状态查询成功', !empty($st9['success']), json_encode($st9, JSON_UNESCAPED_UNICODE));
check('net 状态 taskStatus=pending / route=net / 打印机名正确',
    (string)($st9['data']['taskStatus'] ?? '') === 'pending'
    && (string)($st9['data']['route'] ?? '') === 'net'
    && (string)($st9['data']['printerName'] ?? '') === '前台网口');
check('net 状态返回真实 frontPrintTaskId',
    (int)($st9['data']['frontPrintTaskId'] ?? 0) === (int)($task9['id'] ?? -1));

$task9Id = (int)$task9['id'];
execSql($pdo, "UPDATE tbl_print_tasks SET status='done', done_at=:t WHERE id=:i",
    [':t' => date('Y-m-d H:i:s'), ':i' => $task9Id]);
$st9done = callAction($controller, 'actionSettlePrintStatus', ['orderId' => $o9, 'printEventId' => $ev9Id]);
check('打印完成后 taskStatus=done',
    (string)($st9done['data']['taskStatus'] ?? '') === 'done'
    && (string)($st9done['data']['printedAt'] ?? '') !== '');

$otherEvent = 'ev_not_exists_1';
$stOther = callAction($controller, 'actionSettlePrintStatus', ['orderId' => $o9, 'printEventId' => $otherEvent]);
check('eventId 不属于订单时返回 E_SETTLE_PRINT_NOT_FOUND',
    empty($stOther['success']) && (string)($stOther['code'] ?? '') === 'E_SETTLE_PRINT_NOT_FOUND');

setMachine($machineB);
$stB = callAction($controller, 'actionSettlePrintStatus', ['orderId' => $o9, 'printEventId' => $ev9Id]);
check('跨门店查询订单被拒绝',
    empty($stB['success']) && (string)($stB['code'] ?? '') === 'E_ORDER_NOT_FOUND',
    json_encode($stB, JSON_UNESCAPED_UNICODE));
setMachine($machine);

$refToken = new ReflectionMethod(TblgoodsController::class, 'tokenRoutes');
$refToken->setAccessible(true);
$tokenRoutes = $refToken->invoke($controller);
$refPublic = new ReflectionMethod(TblgoodsController::class, 'publicRoutes');
$refPublic->setAccessible(true);
$publicRoutes = $refPublic->invoke($controller);
check('settle-print-status 受登录保护',
    in_array('settle-print-status', $tokenRoutes, true)
    && !in_array('settle-print-status', $publicRoutes, true));
check('settle-reprint 受登录保护',
    in_array('settle-reprint', $tokenRoutes, true)
    && !in_array('settle-reprint', $publicRoutes, true));

$refPaper = new ReflectionMethod(PrintPlanner::class, 'paperWidthFromSpec');
$refPaper->setAccessible(true);
check('纸张规格 58mm/80mm 映射正确',
    (int)$refPaper->invoke(null, '58mm') === 58
    && (int)$refPaper->invoke(null, '80mm 热敏') === 80);

// 9.1 前台结账单开关关闭：事件 skipped/front_doc_disabled，状态查询明确区分
execSql($pdo, 'UPDATE tbl_printers SET front_doc_types=:t WHERE id=:i',
    [':t' => '', ':i' => $netPrinterId]);
$pDis = makeProduct($pdo, $shop, '关闭前台结账打印菜');
$oDis = makeOrder($pdo, $shop, 'SETTLE-DISABLED-1', 'ST-12', 10);
makeItem($pdo, $shop, $oDis, $pDis, '关闭前台结账打印菜', 1);
makeTable($pdo, $shop, 'ST-12', $oDis, 10);
$rDis = settleOrder($controller, $oDis, 10, ['clientActionId' => 'settle-disabled-1']);
check('前台结账单关闭时结账仍成功', !empty($rDis['success']) && !empty($rDis['data']['settled']));
$evDisId = (string)($rDis['data']['printEventId'] ?? '');
try {
    $planDis = planOne($pdo, $shop, $evDisId);
    check('前台结账单关闭 → planner skipped',
        ($planDis['status'] ?? '') === 'skipped', json_encode($planDis, JSON_UNESCAPED_UNICODE));
} catch (Throwable $e) {
    check('前台结账单关闭 → planner skipped', false, $e->getMessage());
}
$stDis = callAction($controller, 'actionSettlePrintStatus', ['orderId' => $oDis, 'printEventId' => $evDisId]);
check('状态查询区分 front_doc_disabled',
    !empty($stDis['success'])
    && (string)($stDis['data']['taskStatus'] ?? '') === 'skipped_front_doc_disabled'
    && (string)($stDis['data']['errorCode'] ?? '') === 'E_FRONT_DOC_DISABLED'
    && str_contains((string)($stDis['data']['message'] ?? ''), '未开启前台打印'),
    json_encode($stDis, JSON_UNESCAPED_UNICODE));
execSql($pdo, 'UPDATE tbl_printers SET front_doc_types=:t WHERE id=:i',
    [':t' => 'settle', ':i' => $netPrinterId]);

// ============================================================
// 10. 重打：独立事件、同 clientActionId 幂等、仅已结账订单
// ============================================================
$rptBody = [
    'orderId' => $o9, 'clientActionId' => 'settle-reprint-1',
    'operatorNo' => 'SETTLE-WAITER', 'device' => '点餐宝-前台测试',
];
$rpt1 = callAction($controller, 'actionSettleReprint', $rptBody);
check('已结账订单重打成功', !empty($rpt1['success']), json_encode($rpt1, JSON_UNESCAPED_UNICODE));
$rptEvId = (string)($rpt1['data']['printEventId'] ?? '');
check('重打返回新的独立 printEventId', $rptEvId !== '' && $rptEvId !== $ev9Id);
$rptEv = eventById($pdo, $shop, $rptEvId);
check('重打事件 requestId 与自动事件隔离',
    str_starts_with((string)($rptEv['request_id'] ?? ''), 'settle-reprint:'));
check('重打事件仍为 settle 前台票', (string)($rptEv['event_type'] ?? '') === 'settle'
    && (string)($rptEv['source_code'] ?? '') === 'waiter');
$rptPayload = payloadOf($rptEv);
check('重打使用订单当前结账快照',
    count($rptPayload['lines'] ?? []) === 1
    && (float)($rptPayload['total'] ?? 0) === 10.0
    && (string)($rptPayload['payMethod'] ?? '') === '现金');
check('重打不改变自动事件', count(eventsOf($pdo, $shop, $o9)) === 2);

$rpt2 = callAction($controller, 'actionSettleReprint', $rptBody);
check('同一 clientActionId 重打返回同一事件',
    !empty($rpt2['success']) && (string)($rpt2['data']['printEventId'] ?? '') === $rptEvId);
check('同一 clientActionId 重打不重复事件', count(eventsOf($pdo, $shop, $o9)) === 2);

$p10 = makeProduct($pdo, $shop, '未结账重打菜');
$o10 = makeOrder($pdo, $shop, 'SETTLE-NOT-SETTLED', 'ST-10', 10);
makeItem($pdo, $shop, $o10, $p10, '未结账重打菜', 1);
makeTable($pdo, $shop, 'ST-10', $o10, 10);
$rptBad = callAction($controller, 'actionSettleReprint', [
    'orderId' => $o10, 'clientActionId' => 'settle-reprint-bad',
    'operatorNo' => 'SETTLE-WAITER', 'device' => '点餐宝-前台测试',
]);
check('未结账订单禁止重打',
    empty($rptBad['success']) && (string)($rptBad['code'] ?? '') === 'E_SETTLE_REPRINT_NOT_ALLOWED',
    json_encode($rptBad, JSON_UNESCAPED_UNICODE));
check('未结账订单不写重打事件', count(eventsOf($pdo, $shop, $o10)) === 0);

// ============================================================
// 11. 两个并发最后一笔收款 → 只成功一个、只一张 settle
// ============================================================
$p11 = makeProduct($pdo, $shop, '并发结账菜');
$o11 = makeOrder($pdo, $shop, 'SETTLE-CONC-1', 'ST-11', 10);
makeItem($pdo, $shop, $o11, $p11, '并发结账菜', 1);
makeTable($pdo, $shop, 'ST-11', $o11, 10);
$conc = runPair($root, $dsn, $user, $pass, $shop, $machine, 'actionPosOrderPay',
    [
        'orderId' => $o11, 'method' => '现金', 'amount' => 10,
        'clientActionId' => 'settle-conc-a', 'operatorNo' => 'SETTLE-WAITER',
        'device' => '点餐宝-并发A',
    ],
    [
        'orderId' => $o11, 'method' => '现金', 'amount' => 10,
        'clientActionId' => 'settle-conc-b', 'operatorNo' => 'SETTLE-WAITER',
        'device' => '点餐宝-并发B',
    ]);
$okCount = (int)!empty($conc[0]['success']) + (int)!empty($conc[1]['success']);
check('并发最后一笔收款恰好一个成功', $okCount === 1, json_encode($conc, JSON_UNESCAPED_UNICODE));
check('并发收款只一张 settle 事件', count(eventsOf($pdo, $shop, $o11)) === 1);
check('并发收款只有一笔支付流水',
    (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_order_payment WHERE order_id=:o', [':o' => $o11]) === 1);
$concEvent = eventsOf($pdo, $shop, $o11)[0];
$concOk = !empty($conc[0]['success']) ? $conc[0] : $conc[1];
check('并发成功响应返回同一 printEventId',
    (string)($concOk['data']['printEventId'] ?? '') === (string)$concEvent['event_id']);

echo "\nSETTLE PRINT PASS={$passCount} FAIL={$failCount}\n";
exit($failCount === 0 ? 0 : 1);
