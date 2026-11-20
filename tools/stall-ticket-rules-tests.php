<?php

declare(strict_types=1);

/**
 * 后厨档口按单据类型独立开关/份数测试（隔离库）。
 *
 * 覆盖：四类规则保存/回填/全关、旧数据迁移、make/rush/refund/cancel/transfer_merge
 * 独立份数与 doc_disabled、转台/并台事件生成与 Planner 路由、幂等/业务不回滚、
 * KDS 全局阶段路由多档口份数聚合、旧库未迁移/规则行部分缺失兼容。
 *
 * 用法：php tools/stall-ticket-rules-tests.php
 */

$root = dirname(__DIR__);
$dsn = getenv('LICENSE_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306;dbname=cashreg_stall_rules_test';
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
use app\print\StallTicketRules;

$pdo = Yii::$app->db->getMasterPdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$shop = 'S-STALLRULES-T';
$machine = 'STALLRULES01';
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
        'DELETE FROM stall_ticket_rules WHERE shop_code=:s',
        'DELETE FROM stall_printer_map WHERE shop_code=:s',
        'DELETE FROM stall_category_map WHERE shop_code=:s',
        'DELETE FROM stall_item_map WHERE shop_code=:s',
        'DELETE FROM kds_stage_route WHERE shop_code=:s',
        'DELETE FROM tbl_kds_tickets WHERE shop_code=:s',
        'DELETE FROM tbl_stock_flows WHERE shop_code=:s',
        'DELETE FROM tbl_order_items WHERE shop_code=:s',
        'DELETE FROM tbl_orders WHERE shop_code=:s',
        'DELETE FROM tbl_tables WHERE shop_code=:s',
        'DELETE FROM tbl_products WHERE shop_code=:s',
        'DELETE FROM tbl_product_categories WHERE shop_code=:s',
        'DELETE FROM tbl_stalls WHERE shop_code=:s',
        'DELETE FROM tbl_printers WHERE shop_code=:s',
        'DELETE FROM tbl_device_binds WHERE shop_code=:s',
        'DELETE FROM tbl_cashiers WHERE shop_code=:s',
    ] as $sql) execSql($pdo, $sql, [':s' => $shop]);
}

function callAction(TblgoodsController $controller, string $method, array $body): array
{
    Yii::$app->request->setRawBody(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    return $controller->{$method}();
}

function stallList(TblgoodsController $controller): array
{
    $r = $controller->actionStallList();
    return (array)($r['data']['list'] ?? []);
}

function findStall(array $list, int $id): array
{
    foreach ($list as $s) if ((int)($s['id'] ?? 0) === $id) return $s;
    return [];
}

function saveStall(TblgoodsController $controller, string $name, int $printerId, array $rules): int
{
    $r = callAction($controller, 'actionStallSave', [
        'name' => $name, 'code' => substr(md5($name), 0, 4), 'printerIds' => [$printerId],
        'autoPrint' => 1, 'ticketRules' => $rules, 'operatorNo' => 'STALLRULES-OP',
        'device' => '测试', 'operatorName' => '测试店长',
    ]);
    $id = (int)scalar(Yii::$app->db->getMasterPdo(),
        'SELECT id FROM tbl_stalls WHERE shop_code=:s AND name=:n ORDER BY id DESC LIMIT 1',
        [':s' => $GLOBALS['shop'], ':n' => $name]);
    return $id;
}

function rule(bool $enabled, int $copies): array
{
    return ['enabled' => $enabled, 'copies' => $copies];
}

function allRules(bool $make, int $makeC, bool $refund, int $refundC,
                  bool $transfer, int $transferC, bool $rush, int $rushC): array
{
    return [
        'make' => ['enabled' => $make, 'copies' => $makeC],
        'refund_cancel' => ['enabled' => $refund, 'copies' => $refundC],
        'transfer_merge' => ['enabled' => $transfer, 'copies' => $transferC],
        'rush' => ['enabled' => $rush, 'copies' => $rushC],
    ];
}

function makePrinter(PDO $pdo, string $shop, string $name): int
{
    execSql($pdo,
        "INSERT INTO tbl_printers(shop_code,name,type,connection,address,status,enabled,is_default)
         VALUES(:s,:n,'厨打机','网口','127.0.0.1:19901','在线',1,1)",
        [':s' => $shop, ':n' => $name]);
    return (int)$pdo->lastInsertId();
}

function makeProduct(PDO $pdo, string $shop, string $name): int
{
    execSql($pdo,
        "INSERT INTO tbl_products(shop_code,code,name,category,price,stock_qty,use_stock,soldout,price_mode,stall_id)
         VALUES(:s,:c,:n,'测试',10.00,100,1,0,'unit',0)",
        [':s' => $shop, ':c' => 'SR-' . bin2hex(random_bytes(4)), ':n' => $name]);
    return (int)$pdo->lastInsertId();
}

function makeIdleTable(PDO $pdo, string $shop, string $tableNo): int
{
    execSql($pdo,
        "INSERT INTO tbl_tables(shop_code,TableNo,Area,People,Status,Amount,OrderedCount)
         VALUES(:s,:t,'测试区',2,'空闲',0,0)",
        [':s' => $shop, ':t' => $tableNo]);
    return (int)$pdo->lastInsertId();
}

function makeTableOrder(PDO $pdo, string $shop, string $tableNo, string $orderNo, int $stallId,
                        int $qty = 2): array
{
    execSql($pdo,
        "INSERT INTO tbl_tables(shop_code,TableNo,Area,People,Status,Amount,OrderedCount)
         VALUES(:s,:t,'测试区',2,'用餐中',20,1)",
        [':s' => $shop, ':t' => $tableNo]);
    $tableId = (int)$pdo->lastInsertId();
    execSql($pdo,
        "INSERT INTO tbl_orders(shop_code,OrderNo,TableNo,People,Status,Time,Waiter,Cashier,
             Amount,Subtotal,ItemCount,QtyCount,Dishes)
         VALUES(:s,:no,:t,2,'进行中',:now,'测试','测试',20,20,1,:q,'[]')",
        [':s' => $shop, ':no' => $orderNo, ':t' => $tableNo, ':now' => date('Y-m-d H:i:s'), ':q' => $qty]);
    $orderId = (int)$pdo->lastInsertId();
    execSql($pdo, 'UPDATE tbl_tables SET OrderId=:o WHERE Id=:t', [':o' => $orderId, ':t' => $tableId]);
    $pid = makeProduct($pdo, $shop, '测试菜' . $orderNo);
    execSql($pdo,
        "INSERT INTO tbl_order_items(shop_code,order_id,product_id,product_name,price,qty,spec,
             served_qty,return_qty,refunded_qty,item_note)
         VALUES(:s,:o,:p,:n,10.00,:q,'',0,0,0,'')",
        [':s' => $shop, ':o' => $orderId, ':p' => $pid, ':n' => '测试菜' . $orderNo, ':q' => $qty]);
    $itemId = (int)$pdo->lastInsertId();
    execSql($pdo,
        "INSERT INTO tbl_kds_tickets(shop_code,order_id,order_no,item_id,product_id,product_name,
             total_qty,done_qty,spec,taste,addon,item_note,table_no,state,return_qty,returned,return_notified,stall_id)
         VALUES(:s,:o,:no,:i,:p,:n,:q,0,'','','','',:t,'pending_prep',0,0,1,:st)",
        [':s' => $shop, ':o' => $orderId, ':no' => $orderNo, ':i' => $itemId, ':p' => $pid,
         ':n' => '测试菜' . $orderNo, ':q' => $qty, ':t' => $tableNo, ':st' => $stallId]);
    return [$tableId, $orderId, $itemId, $pid];
}

function insertEvent(PDO $pdo, string $shop, string $eventType, string $orderNo, array $lines,
                     array $extra = []): string
{
    $eventId = 'ev_sr_' . bin2hex(random_bytes(8));
    $payload = array_merge([
        'requestId' => 'stallrules:' . $eventId,
        'eventType' => $eventType,
        'sourceCode' => 'pos',
        'device' => '测试',
        'bizRef' => ['bizType' => 'order', 'bizNo' => $orderNo, 'orderId' => 0, 'tableNo' => 'SR-01'],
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
         ':h' => hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE)), ':at' => date('Y-m-d H:i:s')]);
    return $eventId;
}

function planOne(PDO $pdo, string $shop, string $eventId): array
{
    $event = row($pdo, 'SELECT * FROM tbl_print_events WHERE shop_code=:s AND event_id=:e',
        [':s' => $shop, ':e' => $eventId]);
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

function tasksOf(PDO $pdo, string $eventId): array
{
    return rows($pdo, 'SELECT * FROM tbl_print_tasks WHERE event_id=:e ORDER BY id ASC', [':e' => $eventId]);
}

// ============================================================
// 初始化
// ============================================================
cleanupShop($pdo, $shop);
execSql($pdo,
    "INSERT INTO tbl_device_binds(machine_code,shop_code,terminal_no,bind_code,device_name,bound_at,status,created_at)
     VALUES(:m,:s,'01','TEST','档口规则测试',:t,'正常',:t)",
    [':m' => $machine, ':s' => $shop, ':t' => date('Y-m-d H:i:s')]);
execSql($pdo,
    "INSERT INTO tbl_cashiers(employee_no,name,phone,password_hash,role,shop_code,status,token,token_expires_at)
     VALUES('STALLRULES-OP','测试店长','13900000000','x','店长',:s,'正常','stallrules-token',:e)",
    [':s' => $shop, ':e' => date('Y-m-d H:i:s', time() + 86400)]);
Yii::$app->request->headers->set('X-Machine-Code', $machine);
$controller = new TblgoodsController('tblgoods', Yii::$app);

$printer = makePrinter($pdo, $shop, '热菜厨打机');

// 0. 归一化
check('规则归一化: 非法 doc_type 忽略，份数夹取 1..5',
    StallTicketRules::normalize([
        'make' => ['enabled' => true, 'copies' => 9],
        'refund_cancel' => ['enabled' => 1, 'copies' => 0],
        'bogus' => ['enabled' => true, 'copies' => 3],
    ]) === [
        'make' => ['enabled' => true, 'copies' => 5],
        'refund_cancel' => ['enabled' => true, 'copies' => 1],
        'transfer_merge' => ['enabled' => false, 'copies' => 1],
        'rush' => ['enabled' => false, 'copies' => 1],
    ]);

// 0.1 转台/并台票面字段
$moveReceipt = \app\print\ReceiptJsonBuilder::build([
    'eventType' => 'table_change', 'occurredAt' => date('Y-m-d H:i:s'),
    'operatorName' => '测试', 'fromTableNo' => 'A01', 'toTableNo' => 'B02',
    'subtitle' => 'A01 → B02',
], ['OrderNo' => 'SR-T', 'TableNo' => 'B02'], [
    ['name' => '测试菜', 'qty' => 1, 'price' => 10.0],
], []);
$metaLabels = array_column((array)($moveReceipt['meta'] ?? []), 'label');
check('转台票面标题/来源桌/目标桌',
    (string)($moveReceipt['title'] ?? '') === '转台单'
    && in_array('来源桌', $metaLabels, true) && in_array('目标桌', $metaLabels, true)
    && (string)($moveReceipt['subtitle'] ?? '') === 'A01 → B02');
$mergeReceipt = \app\print\ReceiptJsonBuilder::build([
    'eventType' => 'merge', 'occurredAt' => date('Y-m-d H:i:s'),
    'operatorName' => '测试', 'fromTableNo' => 'A01', 'toTableNo' => 'B02',
], ['OrderNo' => 'SR-M', 'TableNo' => 'B02'], [
    ['name' => '测试菜', 'qty' => 1, 'price' => 10.0],
], []);
check('并台票面标题', (string)($mergeReceipt['title'] ?? '') === '并台单');

// 2026-11-19：来源桌/目标桌只属于转台/并台单；普通结账单/客单不得出现空「来源桌」行。
$settleReceipt = \app\print\ReceiptJsonBuilder::build([
    'eventType' => 'settle', 'occurredAt' => date('Y-m-d H:i:s'),
    'operatorName' => '测试',
], ['OrderNo' => 'SR-S', 'TableNo' => 'A01'], [
    ['name' => '测试菜', 'qty' => 1, 'price' => 10.0],
], []);
$settleMetaLabels = array_column((array)($settleReceipt['meta'] ?? []), 'label');
check('普通结账单不包含来源桌/目标桌',
    !in_array('来源桌', $settleMetaLabels, true) && !in_array('目标桌', $settleMetaLabels, true),
    implode(',', $settleMetaLabels));
$guestReceipt = \app\print\ReceiptJsonBuilder::build([
    'eventType' => 'guest', 'occurredAt' => date('Y-m-d H:i:s'),
    'operatorName' => '测试',
], ['OrderNo' => 'SR-G', 'TableNo' => 'A01'], [
    ['name' => '测试菜', 'qty' => 1, 'price' => 10.0],
], []);
$guestMetaLabels = array_column((array)($guestReceipt['meta'] ?? []), 'label');
check('客单不包含来源桌/目标桌',
    !in_array('来源桌', $guestMetaLabels, true) && !in_array('目标桌', $guestMetaLabels, true),
    implode(',', $guestMetaLabels));
check('转台/并台单仍保留来源桌/目标桌',
    in_array('来源桌', $metaLabels, true) && in_array('目标桌', $metaLabels, true));

// 1. stall-save/list 四类保存、回填、全关
$rules1 = allRules(true, 2, false, 1, true, 3, true, 1);
$stallId = saveStall($controller, '规则档口', $printer, $rules1);
$row = findStall(stallList($controller), $stallId);
check('stall-save 保存四类规则并回填', ($row['ticketRules'] ?? null) === $rules1,
    json_encode($row['ticketRules'] ?? null, JSON_UNESCAPED_UNICODE));
check('stall-list 返回摘要', (string)($row['rulesSummary'] ?? '') === '制作单×2、转台/并台×3、催菜单×1',
    (string)($row['rulesSummary'] ?? ''));
check('兼容字段 ticketTypes 只含制作单', (string)($row['ticketTypes'] ?? '') === '制作单');

$allOff = allRules(false, 1, false, 1, false, 1, false, 1);
$stallOffId = saveStall($controller, '全关档口', $printer, $allOff);
$rowOff = findStall(stallList($controller), $stallOffId);
check('全部不勾选允许保存且回填仍为全关', ($rowOff['ticketRules'] ?? null) === $allOff,
    json_encode($rowOff['ticketRules'] ?? null, JSON_UNESCAPED_UNICODE));
check('全关档口摘要为空', (string)($rowOff['rulesSummary'] ?? '') === '');

// 2. Planner：四类独立份数 / doc_disabled
$line = [[
    'lineId' => 1, 'productId' => 1, 'name' => '测试菜', 'spec' => '', 'qty' => 1,
    'price' => 10.0, 'amount' => 10.0, 'stallId' => $stallId,
]];
$makeEv = insertEvent($pdo, $shop, 'make', 'SR-MAKE-1', $line);
$makePlan = planOne($pdo, $shop, $makeEv);
$makeTasks = tasksOf($pdo, $makeEv);
check('制作单开启 → 使用 make.copies=2',
    ($makePlan['status'] ?? '') === 'planned'
    && count($makeTasks) === 1 && (int)$makeTasks[0]['copies'] === 2);

$rushEv = insertEvent($pdo, $shop, 'rush', 'SR-RUSH-1', $line);
planOne($pdo, $shop, $rushEv);
$rushTasks = tasksOf($pdo, $rushEv);
check('催菜单开启 → 使用 rush.copies=1',
    count($rushTasks) === 1 && (int)$rushTasks[0]['copies'] === 1);

$refundEv = insertEvent($pdo, $shop, 'refund', 'SR-REFUND-1', $line);
planOne($pdo, $shop, $refundEv);
check('退菜关闭 → 无后厨任务，plan_error=doc_disabled',
    count(tasksOf($pdo, $refundEv)) === 0
    && (string)scalar($pdo, 'SELECT plan_error FROM tbl_print_events WHERE event_id=:e', [':e' => $refundEv]) === 'doc_disabled');

$transferEv = insertEvent($pdo, $shop, 'table_change', 'SR-TRANSFER-1', $line);
planOne($pdo, $shop, $transferEv);
$transferTasks = tasksOf($pdo, $transferEv);
check('转台/并台开启 → 使用 transfer_merge.copies=3',
    count($transferTasks) === 1 && (int)$transferTasks[0]['copies'] === 3);

// 全关档口：任何一类都不出任务
$allOffLine = [[
    'lineId' => 2, 'productId' => 1, 'name' => '测试菜', 'spec' => '', 'qty' => 1,
    'price' => 10.0, 'amount' => 10.0, 'stallId' => $stallOffId,
]];
foreach (['make', 'rush', 'refund', 'table_change'] as $t) {
    $ev = insertEvent($pdo, $shop, $t, 'SR-OFF-' . $t, $allOffLine);
    planOne($pdo, $shop, $ev);
    check('全关档口 ' . $t . ' 无任务', count(tasksOf($pdo, $ev)) === 0);
}

// 2.2 多个档口/打印机：按各自规则和份数分别落任务
$printer2 = makePrinter($pdo, $shop, '主食厨打机');
$stallA = saveStall($controller, '多档A', $printer, allRules(true, 2, false, 1, false, 1, false, 1));
$stallB = saveStall($controller, '多档B', $printer2, allRules(true, 3, false, 1, false, 1, false, 1));
$multiEv = insertEvent($pdo, $shop, 'make', 'SR-MULTI-1', [
    ['lineId' => 9, 'productId' => 1, 'name' => '多档菜A', 'spec' => '', 'qty' => 1,
     'price' => 10.0, 'amount' => 10.0, 'stallId' => $stallA],
    ['lineId' => 10, 'productId' => 1, 'name' => '多档菜B', 'spec' => '', 'qty' => 1,
     'price' => 10.0, 'amount' => 10.0, 'stallId' => $stallB],
]);
planOne($pdo, $shop, $multiEv);
$multiTasks = tasksOf($pdo, $multiEv);
$copiesByPrinter = [];
foreach ($multiTasks as $t) $copiesByPrinter[(int)$t['printer_id']] = (int)$t['copies'];
check('多档口按各自 make.copies 落任务',
    count($multiTasks) === 2
    && ($copiesByPrinter[$printer] ?? 0) === 2
    && ($copiesByPrinter[$printer2] ?? 0) === 3,
    json_encode($copiesByPrinter));

// 3. 转台/并台业务事件 + Planner
$moveRules = allRules(true, 1, true, 1, true, 2, true, 1);
$moveStallId = saveStall($controller, '转台档口', $printer, $moveRules);
[$tA, $oA] = makeTableOrder($pdo, $shop, 'SR-A', 'SR-ORDER-A', $moveStallId, 2);
$tB = makeIdleTable($pdo, $shop, 'SR-B');
$move = callAction($controller, 'actionTableMove', ['fromId' => $tA, 'toId' => $tB, 'operatorNo' => 'STALLRULES-OP', 'device' => '测试']);
check('转台业务成功', !empty($move['success']), json_encode($move, JSON_UNESCAPED_UNICODE));
$moveEv = row($pdo, "SELECT * FROM tbl_print_events WHERE shop_code=:s AND order_id=:o AND event_type='table_change' ORDER BY id DESC LIMIT 1",
    [':s' => $shop, ':o' => $oA]);
check('转台生成 table_change 事件并携带来源/目标/明细',
    !empty($moveEv)
    && (string)(json_decode((string)$moveEv['payload'], true)['fromTableNo'] ?? '') === 'SR-A'
    && (string)(json_decode((string)$moveEv['payload'], true)['toTableNo'] ?? '') === 'SR-B'
    && count(json_decode((string)$moveEv['payload'], true)['lines'] ?? []) === 1);
if ($moveEv) {
    planOne($pdo, $shop, (string)$moveEv['event_id']);
    $mt = tasksOf($pdo, (string)$moveEv['event_id']);
    check('转台按 transfer_merge.copies=2 生成任务', count($mt) === 1 && (int)$mt[0]['copies'] === 2);
}
$moveAgain = callAction($controller, 'actionTableMove', ['fromId' => $tA, 'toId' => $tB, 'operatorNo' => 'STALLRULES-OP', 'device' => '测试']);
check('转台重试业务失败且不重复事件',
    empty($moveAgain['success'])
    && (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_print_events WHERE shop_code=:s AND event_type='table_change' AND order_id=:o",
        [':s' => $shop, ':o' => $oA]) === 1);

[$tC, $oC] = makeTableOrder($pdo, $shop, 'SR-C', 'SR-ORDER-C', $moveStallId, 1);
[$tD, $oD] = makeTableOrder($pdo, $shop, 'SR-D', 'SR-ORDER-D', $moveStallId, 1);
$merge = callAction($controller, 'actionTableMerge', ['fromId' => $tC, 'toId' => $tD, 'operatorNo' => 'STALLRULES-OP', 'device' => '测试']);
check('并台业务成功', !empty($merge['success']), json_encode($merge, JSON_UNESCAPED_UNICODE));
$mergeEv = row($pdo, "SELECT * FROM tbl_print_events WHERE shop_code=:s AND order_id=:o AND event_type='merge' ORDER BY id DESC LIMIT 1",
    [':s' => $shop, ':o' => $oD]);
$mergePayload = $mergeEv ? (json_decode((string)$mergeEv['payload'], true) ?: []) : [];
check('并台生成 merge 事件并覆盖两单明细',
    !empty($mergeEv)
    && (string)($mergePayload['fromTableNo'] ?? '') === 'SR-C'
    && (string)($mergePayload['toTableNo'] ?? '') === 'SR-D'
    && count($mergePayload['lines'] ?? []) === 2,
    json_encode($mergePayload, JSON_UNESCAPED_UNICODE));
if ($mergeEv) {
    planOne($pdo, $shop, (string)$mergeEv['event_id']);
    $mt = tasksOf($pdo, (string)$mergeEv['event_id']);
    check('并台按 transfer_merge.copies=2 生成任务', count($mt) === 1 && (int)$mt[0]['copies'] === 2);
}
$mergeAgain = callAction($controller, 'actionTableMerge', ['fromId' => $tC, 'toId' => $tD, 'operatorNo' => 'STALLRULES-OP', 'device' => '测试']);
check('并台重试业务失败且不重复事件',
    empty($mergeAgain['success'])
    && (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_print_events WHERE shop_code=:s AND event_type='merge' AND order_id=:o",
        [':s' => $shop, ':o' => $oD]) === 1);

// 4. 旧客户端只传 ticketTypes/copies：只更新制作单，保留其它三类
$before = findStall(stallList($controller), $moveStallId)['ticketRules'];
callAction($controller, 'actionStallSave', [
    'id' => $moveStallId, 'name' => '转台档口', 'code' => 'T',
    'printerIds' => [$printer], 'autoPrint' => 1,
    'ticketTypes' => '客单', 'copies' => 4, 'operatorNo' => 'STALLRULES-OP',
]);
$after = findStall(stallList($controller), $moveStallId)['ticketRules'];
check('旧客户端映射只改 make，保留 refund/transfer/rush',
    ($after['make'] ?? null) === ['enabled' => false, 'copies' => 4]
    && ($after['refund_cancel'] ?? null) === $before['refund_cancel']
    && ($after['transfer_merge'] ?? null) === $before['transfer_merge']
    && ($after['rush'] ?? null) === $before['rush'],
    json_encode($after, JSON_UNESCAPED_UNICODE));

// 4.1 打印事件写入失败：换台业务仍成功，只记录 printWarning
[$tE, $oE] = makeTableOrder($pdo, $shop, 'SR-E', 'SR-ORDER-E', $moveStallId, 1);
$tF = makeIdleTable($pdo, $shop, 'SR-F');
$pdo->exec('DROP TRIGGER IF EXISTS trg_sr_move_fail');
$pdo->exec("CREATE TRIGGER trg_sr_move_fail BEFORE INSERT ON tbl_print_events
            FOR EACH ROW BEGIN
              IF NEW.event_type = 'table_change' THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced table print failure';
              END IF;
            END");
$failMove = callAction($controller, 'actionTableMove', [
    'fromId' => $tE, 'toId' => $tF, 'operatorNo' => 'STALLRULES-OP', 'device' => '测试',
]);
$pdo->exec('DROP TRIGGER IF EXISTS trg_sr_move_fail');
check('打印事件失败不回滚换台业务',
    !empty($failMove['success'])
    && str_contains((string)($failMove['data']['printWarning'] ?? ''), '转台打印事件写入失败'),
    json_encode($failMove, JSON_UNESCAPED_UNICODE));
check('打印事件失败不留下半写事件',
    (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_print_events WHERE shop_code=:s AND order_id=:o AND event_type='table_change'",
        [':s' => $shop, ':o' => $oE]) === 0);

// 5. 迁移：旧 ticket_types/copies → 四类规则；重跑不覆盖用户修改
$migration = $root . '/db/migrations/20261119_03_stall_ticket_rules.sql';
execSql($pdo, "INSERT INTO tbl_stalls(shop_code,name,code,status,auto_print,copies,ticket_types)
    VALUES(:s,'迁移档口','MIG','营业中',1,2,'制作单,客单')", [':s' => $shop]);
$legacyId = (int)$pdo->lastInsertId();
$migPdo = new PDO($dsn, $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::MYSQL_ATTR_MULTI_STATEMENTS => true,
]);
$migPdo->exec((string)file_get_contents($migration));
$legacyRules = rows($pdo, 'SELECT doc_type,copies,enabled FROM stall_ticket_rules
    WHERE shop_code=:s AND stall_id=:i ORDER BY doc_type ASC', [':s' => $shop, ':i' => $legacyId]);
$byType = [];
foreach ($legacyRules as $r) $byType[(string)$r['doc_type']] = $r;
check('旧制作单迁移为 make=1/份数2', (int)($byType['make']['enabled'] ?? -1) === 1 && (int)($byType['make']['copies'] ?? 0) === 2);
check('旧客单不生成后厨规则', !isset($byType['客单']));
check('迁移默认 transfer_merge=0', (int)($byType['transfer_merge']['enabled'] ?? -1) === 0);

execSql($pdo, 'UPDATE stall_ticket_rules SET enabled=0,copies=4 WHERE shop_code=:s AND stall_id=:i AND doc_type=:d',
    [':s' => $shop, ':i' => $legacyId, ':d' => 'make']);
$migPdo->exec((string)file_get_contents($migration));
check('迁移重跑不覆盖用户修改',
    (int)scalar($pdo, 'SELECT enabled FROM stall_ticket_rules WHERE shop_code=:s AND stall_id=:i AND doc_type=:d',
        [':s' => $shop, ':i' => $legacyId, ':d' => 'make']) === 0
    && (int)scalar($pdo, 'SELECT copies FROM stall_ticket_rules WHERE shop_code=:s AND stall_id=:i AND doc_type=:d',
        [':s' => $shop, ':i' => $legacyId, ':d' => 'make']) === 4);

// ============================================================
// 6. KDS 全局阶段路由（stall_id=0）：多档口份数聚合
// ============================================================

function stageLine(int $lineId, int $categoryId): array
{
    return [
        'lineId' => $lineId, 'productId' => 1, 'categoryId' => $categoryId,
        'name' => '阶段菜', 'spec' => '', 'qty' => 1, 'price' => 10.0, 'amount' => 10.0,
    ];
}

function addStageRoute(PDO $pdo, string $shop, string $stage, int $printerId): void
{
    execSql($pdo,
        'INSERT INTO kds_stage_route(shop_code,stage,stall_id,printer_id,template_id,enabled,sort)
         VALUES(:s,:st,0,:p,0,1,0)',
        [':s' => $shop, ':st' => $stage, ':p' => $printerId]);
}

$routePrinter = makePrinter($pdo, $shop, '阶段路由机');
// 改成 USB/local 路由，任务 payload 落 receipt_json，便于直接校验聚合明细行数。
execSql($pdo, "UPDATE tbl_printers SET connection='USB', address='', local_name='阶段路由机'
    WHERE id=:p", [':p' => $routePrinter]);

// 6.1 单行命中多个候选档口（2 份/3 份）→ 聚合任务取最大 3 份
$stageA = saveStall($controller, '阶段多档A', $printer, allRules(true, 2, false, 1, false, 1, false, 1));
$stageB = saveStall($controller, '阶段多档B', makePrinter($pdo, $shop, '阶段多档B机'),
    allRules(true, 3, false, 1, false, 1, false, 1));
$catMulti = 9101;
execSql($pdo,
    "INSERT INTO stall_category_map(shop_code,category_id,category_name,stall_id)
     VALUES(:s,:c,'阶段菜',:a),(:s,:c,'阶段菜',:b)",
    [':s' => $shop, ':c' => $catMulti, ':a' => $stageA, ':b' => $stageB]);
addStageRoute($pdo, $shop, 'prep', $routePrinter);
$evStageMulti = insertEvent($pdo, $shop, 'make', 'SR-STAGE-MULTI',
    [stageLine(21, $catMulti)], ['stage' => 'prep']);
planOne($pdo, $shop, $evStageMulti);
$stTasks = tasksOf($pdo, $evStageMulti);
check('全局阶段路由+多档口不同份数 → 聚合任务取最大份数 3',
    count($stTasks) === 1 && (int)$stTasks[0]['copies'] === 3
    && (string)$stTasks[0]['config_source'] === 'kds_stage'
    && (int)$stTasks[0]['stall_id'] === 0,
    json_encode(array_map(static fn($t) => [
        'copies' => (int)$t['copies'], 'source' => $t['config_source'], 'stall' => (int)$t['stall_id'],
    ], $stTasks), JSON_UNESCAPED_UNICODE));

// 6.2 多行聚合同一阶段路由目标：首行 2 份、次行 3 份 → 仍取最大 3 份
$catA = 9102;
$catB = 9103;
execSql($pdo, "INSERT INTO stall_category_map(shop_code,category_id,category_name,stall_id)
    VALUES(:s,:ca,'阶段A',:a),(:s,:cb,'阶段B',:b)",
    [':s' => $shop, ':ca' => $catA, ':cb' => $catB, ':a' => $stageA, ':b' => $stageB]);
addStageRoute($pdo, $shop, 'cook', $routePrinter);
$evStageLines = insertEvent($pdo, $shop, 'make', 'SR-STAGE-LINES',
    [stageLine(22, $catA), stageLine(23, $catB)], ['stage' => 'cook']);
planOne($pdo, $shop, $evStageLines);
$slTasks = tasksOf($pdo, $evStageLines);
$slPayload = $slTasks ? (json_decode((string)$slTasks[0]['payload'], true) ?: []) : [];
check('全局阶段路由多行聚合 → 份数取各行最大值 3（不沿用首行 2）',
    count($slTasks) === 1 && (int)$slTasks[0]['copies'] === 3
    && count((array)($slPayload['items'] ?? [])) === 2,
    json_encode(array_map(static fn($t) => (int)$t['copies'], $slTasks)));

// 6.3 候选档口部分关闭：只按已启用规则取最大份数（4），不能因存在关闭项退化为 1
$stageC = saveStall($controller, '阶段启用C', makePrinter($pdo, $shop, '阶段C机'),
    allRules(true, 4, false, 1, false, 1, false, 1));
$stageD = saveStall($controller, '阶段关闭D', makePrinter($pdo, $shop, '阶段D机'),
    allRules(false, 1, false, 1, false, 1, false, 1));
$catMixed = 9104;
execSql($pdo, "INSERT INTO stall_category_map(shop_code,category_id,category_name,stall_id)
    VALUES(:s,:c,'阶段混合',:a),(:s,:c,'阶段混合',:b)",
    [':s' => $shop, ':c' => $catMixed, ':a' => $stageC, ':b' => $stageD]);
addStageRoute($pdo, $shop, 'serve', $routePrinter);
$evStageMixed = insertEvent($pdo, $shop, 'make', 'SR-STAGE-MIXED',
    [stageLine(24, $catMixed)], ['stage' => 'serve']);
planOne($pdo, $shop, $evStageMixed);
$smTasks = tasksOf($pdo, $evStageMixed);
check('全局阶段路由候选部分关闭 → 按启用档口最大份数 4',
    count($smTasks) === 1 && (int)$smTasks[0]['copies'] === 4,
    json_encode(array_map(static fn($t) => (int)$t['copies'], $smTasks)));

// 6.4 候选档口全部关闭 → doc_disabled，不生成聚合任务
$stageE = saveStall($controller, '阶段关闭E', makePrinter($pdo, $shop, '阶段E机'),
    allRules(false, 1, false, 1, false, 1, false, 1));
$stageF = saveStall($controller, '阶段关闭F', makePrinter($pdo, $shop, '阶段F机'),
    allRules(false, 1, false, 1, false, 1, false, 1));
$catOff = 9105;
execSql($pdo, "INSERT INTO stall_category_map(shop_code,category_id,category_name,stall_id)
    VALUES(:s,:c,'阶段全关',:a),(:s,:c,'阶段全关',:b)",
    [':s' => $shop, ':c' => $catOff, ':a' => $stageE, ':b' => $stageF]);
addStageRoute($pdo, $shop, 'order', $routePrinter);
$evStageOff = insertEvent($pdo, $shop, 'make', 'SR-STAGE-OFF',
    [stageLine(25, $catOff)], ['stage' => 'order']);
planOne($pdo, $shop, $evStageOff);
check('全局阶段路由候选全部关闭 → doc_disabled 且无任务',
    count(tasksOf($pdo, $evStageOff)) === 0
    && (string)scalar($pdo, 'SELECT plan_error FROM tbl_print_events WHERE event_id=:e',
        [':e' => $evStageOff]) === 'doc_disabled');

// ============================================================
// 7. 旧库兼容：stall_ticket_rules 未迁移 / 规则行部分缺失
// ============================================================

function insertLegacyStall(PDO $pdo, string $shop, string $name, string $ticketTypes,
                           int $copies, int $printerId): int
{
    execSql($pdo,
        "INSERT INTO tbl_stalls(shop_code,name,code,status,auto_print,ticket_types,copies,printer_id)
         VALUES(:s,:n,:c,'营业中',1,:t,:cp,:p)",
        [':s' => $shop, ':n' => $name, ':c' => 'LG' . bin2hex(random_bytes(2)),
         ':t' => $ticketTypes, ':cp' => $copies, ':p' => $printerId]);
    return (int)$pdo->lastInsertId();
}

function legacyLine(int $lineId, int $stallId): array
{
    return [
        'lineId' => $lineId, 'productId' => 1, 'name' => '旧库菜', 'spec' => '', 'qty' => 1,
        'price' => 10.0, 'amount' => 10.0, 'stallId' => $stallId,
    ];
}

// 7.1 新表整体不存在（迁移未执行）：必须读旧 ticket_types，不能把缺失值当制作单开启
$rulesBackup = 'stall_ticket_rules_sr_bak';
execSql($pdo, "DROP TABLE IF EXISTS `{$rulesBackup}`");
try {
    execSql($pdo, "RENAME TABLE stall_ticket_rules TO `{$rulesBackup}`");

    $oldNoMake = insertLegacyStall($pdo, $shop, '旧库客单档', '客单', 2, $printer);
    $evOldMake = insertEvent($pdo, $shop, 'make', 'SR-LEGACY-NOMAKE',
        [legacyLine(31, $oldNoMake)]);
    planOne($pdo, $shop, $evOldMake);
    check('旧库未迁移：ticket_types=客单 → make 不开启（doc_disabled）',
        count(tasksOf($pdo, $evOldMake)) === 0
        && (string)scalar($pdo, 'SELECT plan_error FROM tbl_print_events WHERE event_id=:e',
            [':e' => $evOldMake]) === 'doc_disabled',
        json_encode(tasksOf($pdo, $evOldMake), JSON_UNESCAPED_UNICODE));

    $oldMake = insertLegacyStall($pdo, $shop, '旧库制作档', '制作单,客单', 4, $printer);
    $evOldMakeOn = insertEvent($pdo, $shop, 'make', 'SR-LEGACY-MAKE',
        [legacyLine(32, $oldMake)]);
    planOne($pdo, $shop, $evOldMakeOn);
    $oldMakeTasks = tasksOf($pdo, $evOldMakeOn);
    check('旧库未迁移：ticket_types 含制作单 → make 使用旧 copies=4',
        count($oldMakeTasks) === 1 && (int)$oldMakeTasks[0]['copies'] === 4,
        json_encode(array_map(static fn($t) => (int)$t['copies'], $oldMakeTasks)));

    $evOldRush = insertEvent($pdo, $shop, 'rush', 'SR-LEGACY-RUSH',
        [legacyLine(33, $oldNoMake)]);
    planOne($pdo, $shop, $evOldRush);
    $oldRushTasks = tasksOf($pdo, $evOldRush);
    check('旧库未迁移：rush 保持开启并使用旧 copies=2（与迁移口径一致）',
        count($oldRushTasks) === 1 && (int)$oldRushTasks[0]['copies'] === 2,
        json_encode(array_map(static fn($t) => (int)$t['copies'], $oldRushTasks)));
} finally {
    execSql($pdo, "RENAME TABLE `{$rulesBackup}` TO stall_ticket_rules");
}

// 7.2 新表存在但整档口无规则行（迁移跳过）：仍按旧 ticket_types 判定
$partialNone = insertLegacyStall($pdo, $shop, '旧库漏迁档', '客单', 3, $printer);
$evPartialNone = insertEvent($pdo, $shop, 'make', 'SR-PARTIAL-NONE',
    [legacyLine(34, $partialNone)]);
planOne($pdo, $shop, $evPartialNone);
check('规则行整档缺失：ticket_types=客单 → make 不开启',
    count(tasksOf($pdo, $evPartialNone)) === 0
    && (string)scalar($pdo, 'SELECT plan_error FROM tbl_print_events WHERE event_id=:e',
        [':e' => $evPartialNone]) === 'doc_disabled');

// 7.3 规则行部分缺失：已存在行优先；缺失类别按旧 ticket_types 补齐
$partialRush = insertLegacyStall($pdo, $shop, '旧库部分行档', '客单', 3, $printer);
execSql($pdo, "INSERT INTO stall_ticket_rules(shop_code,stall_id,doc_type,copies,enabled)
    VALUES(:s,:i,'rush',2,1)", [':s' => $shop, ':i' => $partialRush]);
$evPartialMake = insertEvent($pdo, $shop, 'make', 'SR-PARTIAL-MAKE',
    [legacyLine(35, $partialRush)]);
planOne($pdo, $shop, $evPartialMake);
check('规则行部分缺失：缺失 make 按旧 ticket_types=客单 → 不开启',
    count(tasksOf($pdo, $evPartialMake)) === 0
    && (string)scalar($pdo, 'SELECT plan_error FROM tbl_print_events WHERE event_id=:e',
        [':e' => $evPartialMake]) === 'doc_disabled');
$evPartialRush = insertEvent($pdo, $shop, 'rush', 'SR-PARTIAL-RUSH',
    [legacyLine(36, $partialRush)]);
planOne($pdo, $shop, $evPartialRush);
$prTasks = tasksOf($pdo, $evPartialRush);
check('规则行部分缺失：已有 rush 行优先（copies=2，不用旧 copies=3）',
    count($prTasks) === 1 && (int)$prTasks[0]['copies'] === 2,
    json_encode(array_map(static fn($t) => (int)$t['copies'], $prTasks)));

// 7.4 规则行只关闭 make：关闭行必须生效；缺失 rush 行按旧数据补齐
$partialOff = insertLegacyStall($pdo, $shop, '旧库关闭行档', '制作单', 5, $printer);
execSql($pdo, "INSERT INTO stall_ticket_rules(shop_code,stall_id,doc_type,copies,enabled)
    VALUES(:s,:i,'make',1,0)", [':s' => $shop, ':i' => $partialOff]);
$evRowOff = insertEvent($pdo, $shop, 'make', 'SR-PARTIAL-OFF',
    [legacyLine(37, $partialOff)]);
planOne($pdo, $shop, $evRowOff);
check('规则行只关闭 make：make 按行关闭，不回退旧默认开启',
    count(tasksOf($pdo, $evRowOff)) === 0);
$evRowRush = insertEvent($pdo, $shop, 'rush', 'SR-PARTIAL-RUSH2',
    [legacyLine(38, $partialOff)]);
planOne($pdo, $shop, $evRowRush);
$pr2Tasks = tasksOf($pdo, $evRowRush);
check('规则行部分缺失：缺失 rush 按旧 copies=5 补齐',
    count($pr2Tasks) === 1 && (int)$pr2Tasks[0]['copies'] === 5,
    json_encode(array_map(static fn($t) => (int)$t['copies'], $pr2Tasks)));

echo "\nSTALL TICKET RULES PASS={$passCount} FAIL={$failCount}\n";
exit($failCount === 0 ? 0 : 1);
