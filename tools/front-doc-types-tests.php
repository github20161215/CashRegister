<?php

declare(strict_types=1);

/**
 * 前台打印机按单据类型开关测试（隔离库）。
 *
 * 前置：LICENSE_TEST_DSN 指向已执行 db/schema.sql 的空库。
 * 覆盖：printer-save/list 白名单、厨打机清空、非法值、默认值迁移、
 *       settle/guest/recharge 关闭跳过、refund/cancel 只关前台保留后厨、
 *       stage_return 与 frontDocTypes 互不覆盖、无前台机不回退后厨。
 *
 * 用法：php tools/front-doc-types-tests.php
 */

$root = dirname(__DIR__);
$dsn = getenv('LICENSE_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306;dbname=cashreg_front_doc_types_test';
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
use app\print\FrontDocTypes;
use app\print\PrintPlanner;

$pdo = Yii::$app->db->getMasterPdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$shop = 'S-FRONTDOC-T';
$machine = 'FRONTDOC01';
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

function rows(PDO $pdo, string $sql, array $params = []): array
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function row(PDO $pdo, string $sql, array $params = []): array
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return is_array($r) ? $r : [];
}

function cleanupShop(PDO $pdo, string $shop): void
{
    foreach ([
        'DELETE FROM tbl_print_plan_items WHERE shop_code=:s',
        'DELETE FROM tbl_print_tasks WHERE shop_code=:s',
        'DELETE FROM tbl_print_events WHERE shop_code=:s',
        'DELETE FROM tbl_client_actions WHERE shop_code=:s',
        'DELETE FROM stall_printer_map WHERE shop_code=:s',
        'DELETE FROM stall_category_map WHERE shop_code=:s',
        'DELETE FROM stall_item_map WHERE shop_code=:s',
        'DELETE FROM kds_stage_route WHERE shop_code=:s',
        'DELETE FROM kds_print_config WHERE shop_code=:s',
        'DELETE FROM tbl_kds_tickets WHERE shop_code=:s',
        'DELETE FROM tbl_stock_flows WHERE shop_code=:s',
        'DELETE FROM tbl_order_items WHERE shop_code=:s',
        'DELETE FROM tbl_orders WHERE shop_code=:s',
        'DELETE FROM tbl_tables WHERE shop_code=:s',
        'DELETE FROM tbl_products WHERE shop_code=:s',
        'DELETE FROM tbl_stalls WHERE shop_code=:s',
        'DELETE FROM tbl_printers WHERE shop_code=:s',
        'DELETE FROM tbl_print_agent_heartbeat WHERE shop_code=:s',
        'DELETE FROM tbl_device_binds WHERE shop_code=:s',
        'DELETE FROM tbl_cashiers WHERE shop_code=:s',
        'DELETE FROM tbl_op_logs WHERE operator_no=:s',
    ] as $sql) {
        execSql($pdo, $sql, [':s' => str_contains($sql, 'operator_no=:s') ? 'FRONTDOC-OP' : $shop]);
    }
}

function callAction(TblgoodsController $controller, string $method, array $body): array
{
    Yii::$app->request->setRawBody(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    return $controller->{$method}();
}

function listPrinters(TblgoodsController $controller): array
{
    $r = $controller->actionPrinterslist();
    return (array)($r['data'] ?? []);
}

function findPrinter(array $list, int $id): array
{
    foreach ($list as $p) {
        if ((int)($p['id'] ?? 0) === $id) return $p;
    }
    return [];
}

function planOne(PDO $pdo, string $shop, string $eventId): array
{
    $event = row($pdo, 'SELECT * FROM tbl_print_events WHERE shop_code=:s AND event_id=:e LIMIT 1',
        [':s' => $shop, ':e' => $eventId]);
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

function makeProduct(PDO $pdo, string $shop, string $name, float $stock = 10.0): int
{
    execSql($pdo,
        "INSERT INTO tbl_products(shop_code,code,name,category,price,stock_qty,use_stock,soldout,price_mode,stall_id)
         VALUES(:s,:c,:n,'测试',10.00,:st,1,0,'unit',0)",
        [':s' => $shop, ':c' => 'FD-' . bin2hex(random_bytes(4)), ':n' => $name, ':st' => $stock]);
    return (int)$pdo->lastInsertId();
}

function makeReturnOrder(PDO $pdo, string $shop, string $orderNo, string $tableNo): int
{
    execSql($pdo,
        "INSERT INTO tbl_orders(shop_code,OrderNo,TableNo,Status,Time,Waiter,Cashier,
             Amount,Subtotal,ItemCount,QtyCount,Dishes)
         VALUES(:s,:no,:t,'进行中',:now,'FRONTDOC-OP','测试',30,30,1,3,'[]')",
        [':s' => $shop, ':no' => $orderNo, ':t' => $tableNo, ':now' => date('Y-m-d H:i:s')]);
    return (int)$pdo->lastInsertId();
}

function makeReturnItem(PDO $pdo, string $shop, int $orderId, int $productId, string $name, int $qty): int
{
    execSql($pdo,
        "INSERT INTO tbl_order_items(shop_code,order_id,product_id,product_name,price,qty,spec,
             served_qty,return_qty,refunded_qty,item_note)
         VALUES(:s,:o,:p,:n,10.00,:q,'',0,0,0,'退菜测试')",
        [':s' => $shop, ':o' => $orderId, ':p' => $productId, ':n' => $name, ':q' => $qty]);
    return (int)$pdo->lastInsertId();
}

function makeReturnKds(PDO $pdo, string $shop, int $orderId, string $orderNo, int $itemId,
                       int $productId, string $name, int $qty, string $tableNo): void
{
    execSql($pdo,
        "INSERT INTO tbl_kds_tickets(shop_code,order_id,order_no,item_id,product_id,product_name,
             total_qty,done_qty,spec,taste,addon,item_note,table_no,state,return_qty,returned,return_notified)
         VALUES(:s,:o,:no,:i,:p,:n,:q,0,'','','','',:t,'pending_prep',0,0,1)",
        [':s' => $shop, ':o' => $orderId, ':no' => $orderNo, ':i' => $itemId,
         ':p' => $productId, ':n' => $name, ':q' => $qty, ':t' => $tableNo]);
}

function insertEvent(PDO $pdo, string $shop, string $eventType, string $orderNo,
                     array $lines, array $extra = []): string
{
    $eventId = 'ev_fd_' . bin2hex(random_bytes(8));
    $payload = array_merge([
        'requestId' => 'frontdoc:' . $eventId,
        'eventType' => $eventType,
        'sourceCode' => 'pos',
        'device' => '测试',
        'bizRef' => [
            'bizType' => 'order',
            'bizNo' => $orderNo,
            'orderId' => 0,
            'tableNo' => 'FD-01',
        ],
        'operatorName' => '测试',
        'occurredAt' => date('Y-m-d H:i:s'),
        'lines' => $lines,
    ], $extra);
    execSql($pdo,
        "INSERT INTO tbl_print_events(shop_code,request_id,event_id,event_type,source_code,device,
             biz_type,biz_no,order_id,payload,payload_hash,plan_status,created_at)
         VALUES(:s,:r,:e,:t,'pos','测试','order',:no,0,:p,:h,'pending',:at)",
        [':s' => $shop, ':r' => $payload['requestId'], ':e' => $eventId, ':t' => $eventType,
         ':no' => $orderNo, ':p' => json_encode($payload, JSON_UNESCAPED_UNICODE),
         ':h' => hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE)),
         ':at' => date('Y-m-d H:i:s')]);
    return $eventId;
}

// ============================================================
// 初始化
// ============================================================
cleanupShop($pdo, $shop);
execSql($pdo,
    "INSERT INTO tbl_device_binds(machine_code,shop_code,terminal_no,bind_code,device_name,bound_at,status,created_at)
     VALUES(:m,:s,'01','TEST','前台单据测试',:t,'正常',:t)",
    [':m' => $machine, ':s' => $shop, ':t' => date('Y-m-d H:i:s')]);
execSql($pdo,
    "INSERT INTO tbl_cashiers(employee_no,name,phone,password_hash,role,shop_code,status,token,token_expires_at)
     VALUES('FRONTDOC-OP','测试店长','13900000000','x','店长',:s,'正常','frontdoc-token',:e)",
    [':s' => $shop, ':e' => date('Y-m-d H:i:s', time() + 86400)]);
Yii::$app->request->headers->set('X-Machine-Code', $machine);
$controller = new TblgoodsController('tblgoods', Yii::$app);

// ============================================================
// 0. 白名单归一化
// ============================================================
check('归一化忽略非法值/去重/固定顺序',
    FrontDocTypes::normalize(['shift', 'bogus', 'settle', 'shift']) === 'settle,shift');
check('prebill 映射 settle', FrontDocTypes::keyForEventType('prebill') === 'settle');
check('refund/cancel 映射 refund_cancel',
    FrontDocTypes::keyForEventType('refund') === 'refund_cancel'
    && FrontDocTypes::keyForEventType('cancel') === 'refund_cancel');
check('deposit 映射 storage', FrontDocTypes::keyForEventType('deposit') === 'storage');
check('enabled 只认白名单',
    FrontDocTypes::enabled('settle,guest', 'settle')
    && !FrontDocTypes::enabled('settle,guest', 'recharge'));

// ============================================================
// 1. printer-save / printerslist 保存、回填、非法值、清空
// ============================================================
$save = callAction($controller, 'actionPrinterSave', [
    'name' => '前台网口小票机',
    'type' => '小票机',
    'connection' => '网口',
    'address' => '127.0.0.1:19882',
    'paperSpec' => '80mm',
    'enabled' => true,
    'isDefault' => true,
    'frontDocTypes' => ['guest', 'settle', 'bogus', 'settle'],
    'operatorNo' => 'FRONTDOC-OP',
]);
check('小票机保存成功', (int)($save['code'] ?? 0) === 200, json_encode($save, JSON_UNESCAPED_UNICODE));
$frontId = (int)($save['data']['id'] ?? 0);
$front = findPrinter(listPrinters($controller), $frontId);
check('printer-save 归一化并回填 frontDocTypes',
    ($front['frontDocTypes'] ?? null) === ['settle', 'guest'],
    json_encode($front['frontDocTypes'] ?? null, JSON_UNESCAPED_UNICODE));
check('printer-save 落库为规范顺序',
    (string)scalar($pdo, 'SELECT front_doc_types FROM tbl_printers WHERE id=:i',
        [':i' => $frontId]) === 'settle,guest');

$edit = callAction($controller, 'actionPrinterSave', [
    'id' => $frontId,
    'name' => '前台网口小票机',
    'type' => '小票机',
    'connection' => '网口',
    'address' => '127.0.0.1:19882',
    'paperSpec' => '80mm',
    'enabled' => true,
    'isDefault' => true,
    'frontDocTypes' => ['recharge'],
    'operatorNo' => 'FRONTDOC-OP',
]);
$front = findPrinter(listPrinters($controller), $frontId);
check('编辑后回填新选择', ($front['frontDocTypes'] ?? null) === ['recharge'],
    json_encode($front['frontDocTypes'] ?? null, JSON_UNESCAPED_UNICODE));

$empty = callAction($controller, 'actionPrinterSave', [
    'id' => $frontId,
    'name' => '前台网口小票机',
    'type' => '小票机',
    'connection' => '网口',
    'address' => '127.0.0.1:19882',
    'paperSpec' => '80mm',
    'enabled' => true,
    'isDefault' => true,
    'frontDocTypes' => [],
    'operatorNo' => 'FRONTDOC-OP',
]);
$front = findPrinter(listPrinters($controller), $frontId);
check('空选择允许保存', (int)($empty['code'] ?? 0) === 200);
check('空选择回填为空数组', ($front['frontDocTypes'] ?? null) === [],
    json_encode($front['frontDocTypes'] ?? null));

// 未提交字段：编辑时保留原值；新建默认空
execSql($pdo, "UPDATE tbl_printers SET front_doc_types='settle,guest' WHERE id=:i", [':i' => $frontId]);
callAction($controller, 'actionPrinterSave', [
    'id' => $frontId, 'name' => '前台网口小票机', 'type' => '小票机',
    'connection' => '网口', 'address' => '127.0.0.1:19882',
    'enabled' => true, 'isDefault' => true, 'operatorNo' => 'FRONTDOC-OP',
]);
check('旧页面未提交 frontDocTypes 时编辑保留原值',
    (string)scalar($pdo, 'SELECT front_doc_types FROM tbl_printers WHERE id=:i',
        [':i' => $frontId]) === 'settle,guest');

$newNoField = callAction($controller, 'actionPrinterSave', [
    'name' => '新小票机-未选', 'type' => '小票机', 'connection' => 'USB',
    'localName' => 'TP-NEW', 'enabled' => true, 'operatorNo' => 'FRONTDOC-OP',
]);
$newId = (int)($newNoField['data']['id'] ?? 0);
check('新建小票机未选择时默认空',
    (string)scalar($pdo, 'SELECT front_doc_types FROM tbl_printers WHERE id=:i',
        [':i' => $newId]) === '');

$kitchenSave = callAction($controller, 'actionPrinterSave', [
    'name' => '后厨网口机', 'type' => '厨打机', 'connection' => '网口',
    'address' => '127.0.0.1:19883', 'enabled' => true,
    'frontDocTypes' => ['settle', 'guest'], 'operatorNo' => 'FRONTDOC-OP',
]);
$kitchenId = (int)($kitchenSave['data']['id'] ?? 0);
check('厨打机不能保存前台单据',
    (string)scalar($pdo, 'SELECT front_doc_types FROM tbl_printers WHERE id=:i',
        [':i' => $kitchenId]) === ''
    && (findPrinter(listPrinters($controller), $kitchenId)['frontDocTypes'] ?? null) === []);

$labelSave = callAction($controller, 'actionPrinterSave', [
    'name' => '标签机', 'type' => '标签机', 'connection' => '网口',
    'address' => '127.0.0.1:19884', 'enabled' => true,
    'frontDocTypes' => ['shift'], 'operatorNo' => 'FRONTDOC-OP',
]);
$labelId = (int)($labelSave['data']['id'] ?? 0);
check('标签机不能保存前台单据',
    (string)scalar($pdo, 'SELECT front_doc_types FROM tbl_printers WHERE id=:i',
        [':i' => $labelId]) === '');

// ============================================================
// 2. 结账单/客单/充值单开关
// ============================================================
function setFront(PDO $pdo, int $id, string $types): void
{
    execSql($pdo, 'UPDATE tbl_printers SET front_doc_types=:t WHERE id=:i',
        [':t' => $types, ':i' => $id]);
}

setFront($pdo, $frontId, 'guest');
$beforePrints = (int)scalar($pdo, 'SELECT today_prints FROM tbl_printers WHERE id=:i', [':i' => $frontId]);

$settleEvent = insertEvent($pdo, $shop, 'settle', 'FD-SETTLE-1', [[
    'lineId' => 1, 'productId' => 1, 'name' => '测试菜', 'spec' => '', 'qty' => 1,
    'price' => 10.0, 'amount' => 10.0,
]]);
$plan = planOne($pdo, $shop, $settleEvent);
$ev = row($pdo, 'SELECT * FROM tbl_print_events WHERE event_id=:e', [':e' => $settleEvent]);
check('结账单关闭 → 事件 skipped',
    ($plan['status'] ?? '') === 'skipped' && (string)$ev['plan_error'] === 'front_doc_disabled',
    json_encode($plan, JSON_UNESCAPED_UNICODE));
check('结账单关闭 → 无前台任务',
    (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_print_tasks WHERE event_id=:e', [':e' => $settleEvent]) === 0);
check('结账单关闭 → 打印计数不增长',
    (int)scalar($pdo, 'SELECT today_prints FROM tbl_printers WHERE id=:i', [':i' => $frontId]) === $beforePrints);
check('结账单关闭 → 记录 front_doc_disabled 跳过项',
    (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_print_plan_items
        WHERE event_id=:e AND decision='skipped' AND skip_reason='front_doc_disabled'",
        [':e' => $settleEvent]) === 1);

$guestEvent = insertEvent($pdo, $shop, 'guest', 'FD-GUEST-1', [[
    'lineId' => 2, 'productId' => 1, 'name' => '测试菜', 'spec' => '', 'qty' => 1,
    'price' => 10.0, 'amount' => 10.0,
]]);
$plan = planOne($pdo, $shop, $guestEvent);
check('客单开启 → 生成前台任务',
    ($plan['status'] ?? '') === 'planned'
    && (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_print_tasks WHERE event_id=:e AND doc_type='guest'",
        [':e' => $guestEvent]) === 1);

setFront($pdo, $frontId, 'settle,guest');
$rechargeEvent = insertEvent($pdo, $shop, 'recharge', 'FD-RECHARGE-1', [[
    'lineId' => 3, 'productId' => 1, 'name' => '充值', 'spec' => '', 'qty' => 1,
    'price' => 100.0, 'amount' => 100.0,
]]);
$plan = planOne($pdo, $shop, $rechargeEvent);
check('充值单关闭 → 事件 skipped',
    ($plan['status'] ?? '') === 'skipped'
    && (string)row($pdo, 'SELECT plan_error FROM tbl_print_events WHERE event_id=:e',
        [':e' => $rechargeEvent])['plan_error'] === 'front_doc_disabled');

// 预结单归入结账单
setFront($pdo, $frontId, 'settle');
$prebillEvent = insertEvent($pdo, $shop, 'prebill', 'FD-PREBILL-1', [[
    'lineId' => 4, 'productId' => 1, 'name' => '测试菜', 'spec' => '', 'qty' => 1,
    'price' => 10.0, 'amount' => 10.0,
]]);
$plan = planOne($pdo, $shop, $prebillEvent);
check('预结单归入结账单开关（开启时出票）', ($plan['status'] ?? '') === 'planned');
setFront($pdo, $frontId, 'guest');
$prebillEvent2 = insertEvent($pdo, $shop, 'prebill', 'FD-PREBILL-2', [[
    'lineId' => 5, 'productId' => 1, 'name' => '测试菜', 'spec' => '', 'qty' => 1,
    'price' => 10.0, 'amount' => 10.0,
]]);
$plan = planOne($pdo, $shop, $prebillEvent2);
check('预结单归入结账单开关（关闭时跳过）', ($plan['status'] ?? '') === 'skipped');

// 2.1 多台小票机：只按默认启用的小票机配置路由
$secondSave = callAction($controller, 'actionPrinterSave', [
    'name' => '第二前台小票机', 'type' => '小票机', 'connection' => '网口',
    'address' => '127.0.0.1:19888', 'enabled' => true, 'isDefault' => false,
    'frontDocTypes' => ['guest'], 'operatorNo' => 'FRONTDOC-OP',
]);
$secondId = (int)($secondSave['data']['id'] ?? 0);
setFront($pdo, $frontId, 'settle');       // 默认前台机只勾结账单
setFront($pdo, $secondId, 'guest');       // 非默认机勾客单
$secondGuest = insertEvent($pdo, $shop, 'guest', 'FD-MULTI-GUEST', [[
    'lineId' => 20, 'productId' => 1, 'name' => '测试菜', 'spec' => '', 'qty' => 1,
    'price' => 10.0, 'amount' => 10.0,
]]);
$planMulti = planOne($pdo, $shop, $secondGuest);
check('多台小票机时非默认机的单据选择不参与路由',
    ($planMulti['status'] ?? '') === 'skipped'
    && (string)scalar($pdo, 'SELECT plan_error FROM tbl_print_events WHERE event_id=:e',
        [':e' => $secondGuest]) === 'front_doc_disabled');
execSql($pdo, 'UPDATE tbl_printers SET enabled=0 WHERE id=:i', [':i' => $secondId]);
setFront($pdo, $frontId, 'guest');

// ============================================================
// 3. 退菜/撤台：只关前台副本，后厨仍出票
// ============================================================
callAction($controller, 'actionStallSave', [
    'name' => '测试档口', 'code' => 'FD', 'printerId' => $kitchenId,
    'autoPrint' => 1, 'copies' => 1, 'areas' => '',
    'operatorNo' => 'FRONTDOC-OP',
]);
$stallId = (int)scalar($pdo,
    "SELECT id FROM tbl_stalls WHERE shop_code=:s AND name='测试档口'", [':s' => $shop]);
if ($stallId <= 0) {
    execSql($pdo,
        "INSERT INTO tbl_stalls(shop_code,name,code,printer_id,status,auto_print,copies,areas)
         VALUES(:s,'测试档口','FD',:p,'营业中',1,1,'')",
        [':s' => $shop, ':p' => $kitchenId]);
    $stallId = (int)$pdo->lastInsertId();
}
execSql($pdo,
    "INSERT INTO kds_print_config(shop_code,stage_order,stage_prep,stage_cook,stage_serve,stage_return,config_version)
     VALUES(:s,1,1,1,1,0,1)
     ON DUPLICATE KEY UPDATE stage_return=0",
    [':s' => $shop]);

$refundLines = [[
    'lineId' => 11, 'productId' => 1, 'name' => '退菜测试', 'spec' => '', 'qty' => 1,
    'price' => 10.0, 'amount' => 10.0, 'stallId' => $stallId,
]];
setFront($pdo, $frontId, 'refund_cancel');
$refundOn = insertEvent($pdo, $shop, 'refund', 'FD-REFUND-ON', $refundLines);
$planOn = planOne($pdo, $shop, $refundOn);
$tasksOn = rows($pdo, 'SELECT * FROM tbl_print_tasks WHERE event_id=:e', [':e' => $refundOn]);
$frontTasksOn = array_values(array_filter($tasksOn, static fn($t) => (int)$t['printer_id'] === $frontId));
$kitchenTasksOn = array_values(array_filter($tasksOn, static fn($t) => (int)$t['printer_id'] === $kitchenId));
check('退菜前台开启 → 前后台双路由',
    ($planOn['status'] ?? '') === 'planned' && count($frontTasksOn) === 1 && count($kitchenTasksOn) === 1,
    'tasks=' . count($tasksOn));
check('stage_return=0 不覆盖前台 refund_cancel 开启',
    count($frontTasksOn) === 1);

setFront($pdo, $frontId, 'settle,guest,recharge');
$refundOff = insertEvent($pdo, $shop, 'refund', 'FD-REFUND-OFF', $refundLines);
$planOff = planOne($pdo, $shop, $refundOff);
$tasksOff = rows($pdo, 'SELECT * FROM tbl_print_tasks WHERE event_id=:e', [':e' => $refundOff]);
$frontTasksOff = array_values(array_filter($tasksOff, static fn($t) => (int)$t['printer_id'] === $frontId));
$kitchenTasksOff = array_values(array_filter($tasksOff, static fn($t) => (int)$t['printer_id'] === $kitchenId));
check('退菜前台关闭 → 后厨任务仍存在',
    ($planOff['status'] ?? '') === 'planned' && count($kitchenTasksOff) === 1 && count($frontTasksOff) === 0,
    'tasks=' . json_encode(array_column($tasksOff, 'printer_id')));
check('退菜前台关闭 → 记录 front_doc_disabled 跳过项',
    (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_print_plan_items
        WHERE event_id=:e AND decision='skipped' AND skip_reason='front_doc_disabled'",
        [':e' => $refundOff]) === 1);
check('退菜前台关闭 → 事件仍为 planned（后厨已规划）',
    (string)scalar($pdo, 'SELECT plan_status FROM tbl_print_events WHERE event_id=:e',
        [':e' => $refundOff]) === 'planned');

// 撤台单共用同一开关
$cancelOff = insertEvent($pdo, $shop, 'cancel', 'FD-CANCEL-OFF', $refundLines);
$planCancel = planOne($pdo, $shop, $cancelOff);
$cancelTasks = rows($pdo, 'SELECT * FROM tbl_print_tasks WHERE event_id=:e', [':e' => $cancelOff]);
check('撤台单关闭 → 后厨仍出票、前台不出',
    ($planCancel['status'] ?? '') === 'planned'
    && count(array_filter($cancelTasks, static fn($t) => (int)$t['printer_id'] === $kitchenId)) === 1
    && count(array_filter($cancelTasks, static fn($t) => (int)$t['printer_id'] === $frontId)) === 0);

// 3.1 stage_return=0 + 前台 refund_cancel 开启：真实退菜业务仍成功，只出前台副本
execSql($pdo, 'UPDATE kds_print_config SET stage_return=0 WHERE shop_code=:s', [':s' => $shop]);
setFront($pdo, $frontId, 'refund_cancel');
$svcProduct = makeProduct($pdo, $shop, '真实退菜菜', 10);
$svcOrder = makeReturnOrder($pdo, $shop, 'FD-SERVICE-1', 'FD-SVC');
$svcItem = makeReturnItem($pdo, $shop, $svcOrder, $svcProduct, '真实退菜菜', 3);
makeReturnKds($pdo, $shop, $svcOrder, 'FD-SERVICE-1', $svcItem, $svcProduct, '真实退菜菜', 3, 'FD-SVC');
execSql($pdo,
    "INSERT INTO tbl_tables(shop_code,TableNo,Area,People,Status,OrderId,Amount,OrderedCount)
     VALUES(:s,'FD-SVC','测试区',2,'用餐中',:o,30,1)",
    [':s' => $shop, ':o' => $svcOrder]);
$ret = callAction($controller, 'actionOrderItemReturn', [
    'orderId' => $svcOrder, 'itemId' => $svcItem, 'qty' => 1,
    'reason' => '顾客退菜', 'clientActionId' => 'fd-service-return-1',
    'operatorNo' => 'FRONTDOC-OP', 'device' => '测试',
]);
check('stage_return=0 时真实退菜业务仍成功',
    !empty($ret['success']), json_encode($ret, JSON_UNESCAPED_UNICODE));
check('stage_return=0 时库存照常回补',
    abs((float)scalar($pdo, 'SELECT stock_qty FROM tbl_products WHERE id=:i', [':i' => $svcProduct]) - 11.0) < 0.001);
check('stage_return=0 时 KDS return_qty 照常更新',
    (int)scalar($pdo, 'SELECT return_qty FROM tbl_kds_tickets WHERE item_id=:i', [':i' => $svcItem]) === 1);
$svcEvent = row($pdo,
    "SELECT * FROM tbl_print_events WHERE shop_code=:s AND order_id=:o AND event_type='refund'
      ORDER BY id DESC LIMIT 1", [':s' => $shop, ':o' => $svcOrder]);
check('stage_return=0 + 前台开启时创建 frontOnly 事件',
    !empty($svcEvent) && !empty((json_decode((string)$svcEvent['payload'], true)['frontOnly'] ?? false)),
    json_encode($svcEvent, JSON_UNESCAPED_UNICODE));
if (!empty($svcEvent)) {
    $planSvc = planOne($pdo, $shop, (string)$svcEvent['event_id']);
    $svcTasks = rows($pdo, 'SELECT * FROM tbl_print_tasks WHERE event_id=:e', [':e' => $svcEvent['event_id']]);
    check('frontOnly 事件只生成前台任务，不生成后厨任务',
        ($planSvc['status'] ?? '') === 'planned'
        && count(array_filter($svcTasks, static fn($t) => (int)$t['printer_id'] === $frontId)) === 1
        && count(array_filter($svcTasks, static fn($t) => (int)$t['printer_id'] === $kitchenId)) === 0,
        json_encode(array_column($svcTasks, 'printer_id')));
}

// 3.2 stage_return=0 + 前台 refund_cancel 关闭：业务仍成功，但不建打印事件
setFront($pdo, $frontId, 'settle,guest');
$offProduct = makeProduct($pdo, $shop, '真实退菜菜2', 10);
$offOrder = makeReturnOrder($pdo, $shop, 'FD-SERVICE-2', 'FD-SVC2');
$offItem = makeReturnItem($pdo, $shop, $offOrder, $offProduct, '真实退菜菜2', 3);
makeReturnKds($pdo, $shop, $offOrder, 'FD-SERVICE-2', $offItem, $offProduct, '真实退菜菜2', 3, 'FD-SVC2');
execSql($pdo,
    "INSERT INTO tbl_tables(shop_code,TableNo,Area,People,Status,OrderId,Amount,OrderedCount)
     VALUES(:s,'FD-SVC2','测试区',2,'用餐中',:o,30,1)",
    [':s' => $shop, ':o' => $offOrder]);
$retOff = callAction($controller, 'actionOrderItemReturn', [
    'orderId' => $offOrder, 'itemId' => $offItem, 'qty' => 1,
    'reason' => '顾客退菜', 'clientActionId' => 'fd-service-return-2',
    'operatorNo' => 'FRONTDOC-OP', 'device' => '测试',
]);
check('两开关都关闭时真实退菜业务仍成功', !empty($retOff['success']),
    json_encode($retOff, JSON_UNESCAPED_UNICODE));
check('两开关都关闭时不建打印事件',
    (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_print_events
        WHERE shop_code=:s AND order_id=:o AND event_type='refund'",
        [':s' => $shop, ':o' => $offOrder]) === 0);

// 3.3 stage_return=1 + 前台 refund_cancel 关闭：业务成功、后厨照常、前台跳过
execSql($pdo, 'UPDATE kds_print_config SET stage_return=1 WHERE shop_code=:s', [':s' => $shop]);
setFront($pdo, $frontId, 'settle,guest');
$mixProduct = makeProduct($pdo, $shop, '真实退菜菜3', 10);
$mixOrder = makeReturnOrder($pdo, $shop, 'FD-SERVICE-3', 'FD-SVC3');
$mixItem = makeReturnItem($pdo, $shop, $mixOrder, $mixProduct, '真实退菜菜3', 3);
makeReturnKds($pdo, $shop, $mixOrder, 'FD-SERVICE-3', $mixItem, $mixProduct, '真实退菜菜3', 3, 'FD-SVC3');
execSql($pdo,
    "INSERT INTO tbl_tables(shop_code,TableNo,Area,People,Status,OrderId,Amount,OrderedCount)
     VALUES(:s,'FD-SVC3','测试区',2,'用餐中',:o,30,1)",
    [':s' => $shop, ':o' => $mixOrder]);
$retMix = callAction($controller, 'actionOrderItemReturn', [
    'orderId' => $mixOrder, 'itemId' => $mixItem, 'qty' => 1,
    'reason' => '顾客退菜', 'clientActionId' => 'fd-service-return-3',
    'operatorNo' => 'FRONTDOC-OP', 'device' => '测试',
]);
check('前台关闭时真实退菜业务仍成功', !empty($retMix['success']),
    json_encode($retMix, JSON_UNESCAPED_UNICODE));
check('前台关闭时库存/KDS 照常更新',
    abs((float)scalar($pdo, 'SELECT stock_qty FROM tbl_products WHERE id=:i', [':i' => $mixProduct]) - 11.0) < 0.001
    && (int)scalar($pdo, 'SELECT return_qty FROM tbl_kds_tickets WHERE item_id=:i', [':i' => $mixItem]) === 1);
$mixEvent = row($pdo,
    "SELECT * FROM tbl_print_events WHERE shop_code=:s AND order_id=:o AND event_type='refund'
      ORDER BY id DESC LIMIT 1", [':s' => $shop, ':o' => $mixOrder]);
check('前台关闭但 stage_return 开启时仍建后厨事件', !empty($mixEvent));
if (!empty($mixEvent)) {
    $planMix = planOne($pdo, $shop, (string)$mixEvent['event_id']);
    $mixTasks = rows($pdo, 'SELECT * FROM tbl_print_tasks WHERE event_id=:e', [':e' => $mixEvent['event_id']]);
    check('前台关闭 → 后厨任务存在、前台任务不存在',
        ($planMix['status'] ?? '') === 'planned'
        && count(array_filter($mixTasks, static fn($t) => (int)$t['printer_id'] === $kitchenId)) === 1
        && count(array_filter($mixTasks, static fn($t) => (int)$t['printer_id'] === $frontId)) === 0,
        json_encode(array_column($mixTasks, 'printer_id')));
}

// ============================================================
// 4. 无前台机/停用前台机：不回退后厨
// ============================================================
execSql($pdo, "UPDATE tbl_printers SET enabled=0 WHERE shop_code=:s AND type='小票机'", [':s' => $shop]);
$noFrontEvent = insertEvent($pdo, $shop, 'settle', 'FD-NOFRONT-1', [[
    'lineId' => 21, 'productId' => 1, 'name' => '测试菜', 'spec' => '', 'qty' => 1,
    'price' => 10.0, 'amount' => 10.0,
]]);
$planNoFront = planOne($pdo, $shop, $noFrontEvent);
$noFrontTasks = rows($pdo, 'SELECT * FROM tbl_print_tasks WHERE event_id=:e', [':e' => $noFrontEvent]);
check('前台机停用 → settle skipped/no_front_printer',
    ($planNoFront['status'] ?? '') === 'skipped'
    && (string)scalar($pdo, 'SELECT plan_error FROM tbl_print_events WHERE event_id=:e',
        [':e' => $noFrontEvent]) === 'no_front_printer');
check('前台机停用 → 不回退后厨机', count($noFrontTasks) === 0);
execSql($pdo, "UPDATE tbl_printers SET enabled=1 WHERE id=:i", [':i' => $frontId]);

// ============================================================
// 5. 迁移默认值：旧小票机保留前台行为，退菜撤台默认关闭
// ============================================================
$migration = $root . '/db/migrations/20261119_02_front_doc_types.sql';
check('迁移文件存在', is_file($migration));
$pdo->exec('ALTER TABLE tbl_printers DROP COLUMN front_doc_types');
execSql($pdo,
    "INSERT INTO tbl_printers(shop_code,name,type,connection,address,status,enabled,is_default)
     VALUES(:s,'旧小票机','小票机','网口','127.0.0.1:19885','在线',1,0)",
    [':s' => $shop]);
execSql($pdo,
    "INSERT INTO tbl_printers(shop_code,name,type,connection,address,status,enabled,is_default)
     VALUES(:s,'旧厨打机','厨打机','网口','127.0.0.1:19886','在线',1,0)",
    [':s' => $shop]);
$migPdo = new PDO($dsn, $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::MYSQL_ATTR_MULTI_STATEMENTS => true,
]);
$migOk = true;
try {
    $migPdo->exec((string)file_get_contents($migration));
} catch (Throwable $e) {
    $migOk = false;
    echo 'MIGRATION_ERROR ' . $e->getMessage() . "\n";
}
check('迁移执行成功', $migOk);
if ($migOk) {
    check('旧小票机迁移后保留 settle/guest/recharge/storage/shift，refund_cancel 关闭',
        (string)scalar($pdo, "SELECT front_doc_types FROM tbl_printers
            WHERE shop_code=:s AND name='旧小票机'", [':s' => $shop])
        === 'settle,guest,recharge,storage,shift');
    check('旧厨打机迁移后为空',
        (string)scalar($pdo, "SELECT front_doc_types FROM tbl_printers
            WHERE shop_code=:s AND name='旧厨打机'", [':s' => $shop]) === '');
    execSql($pdo,
        "INSERT INTO tbl_printers(shop_code,name,type,connection,address,status,enabled,is_default)
         VALUES(:s,'迁移后新小票机','小票机','网口','127.0.0.1:19887','在线',1,0)",
        [':s' => $shop]);
    check('迁移后新小票机默认空',
        (string)scalar($pdo, "SELECT front_doc_types FROM tbl_printers
            WHERE shop_code=:s AND name='迁移后新小票机'", [':s' => $shop]) === '');
    $secondOk = true;
    try {
        $migPdo->exec((string)file_get_contents($migration));
    } catch (Throwable $e) {
        $secondOk = false;
    }
    check('迁移可重复执行（幂等）', $secondOk);
    check('迁移重跑不重新开启用户关闭的前台单据',
        (string)scalar($pdo, "SELECT front_doc_types FROM tbl_printers
            WHERE shop_code=:s AND name='迁移后新小票机'", [':s' => $shop]) === '');
    check('迁移重跑不改变旧小票机默认值',
        (string)scalar($pdo, "SELECT front_doc_types FROM tbl_printers
            WHERE shop_code=:s AND name='旧小票机'", [':s' => $shop])
        === 'settle,guest,recharge,storage,shift');
}

echo "\nFRONT DOC TYPES PASS={$passCount} FAIL={$failCount}\n";
exit($failCount === 0 ? 0 : 1);
