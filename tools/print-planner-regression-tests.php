<?php

declare(strict_types=1);

/**
 * PrintPlanner 长期回归测试（2026-11-17 离线版问题 ①）。
 *
 * 覆盖：
 *  1. 分类已存在但未配置档口：生成 skipped=unmapped_item，不得生成默认制作单；
 *  2. 已配置档口：只进入对应档口；
 *  3. 档口无打印机：skipped=no_printer；
 *  4. 单机门店（全店无档口配置）：仍兜底，且优先选择厨打机而非默认小票机。
 *
 * 依赖一个已迁移的测试库（默认 cashreg_print_planner_test），可用环境变量覆盖：
 *   LSF_PLANNER_TEST_DSN / LSF_PLANNER_TEST_USER / LSF_PLANNER_TEST_PASS
 *
 * 所有测试数据按唯一 shop_code 创建，finally 中删除；不触碰业务库。
 */

$root = dirname(__DIR__);
require $root . '/backend-interface-yii2.0.55/print/ReceiptJsonBuilder.php';
require $root . '/backend-interface-yii2.0.55/print/EscPosRenderer.php';
require $root . '/backend-interface-yii2.0.55/print/PrintPlanner.php';

$dsn  = getenv('LSF_PLANNER_TEST_DSN')
    ?: 'mysql:host=127.0.0.1;port=3306;dbname=cashreg_print_planner_test;charset=utf8mb4';
$user = getenv('LSF_PLANNER_TEST_USER') ?: 'wsluser';
$pass = getenv('LSF_PLANNER_TEST_PASS') ?: 'wsluser';

try {
    $pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (Throwable $e) {
    fwrite(STDERR, "SKIP: cannot connect to planner test DB: {$e->getMessage()}\n");
    exit(2);
}

$requiredTables = [
    'tbl_printers', 'tbl_stalls', 'tbl_product_categories', 'stall_category_map',
    'stall_item_map', 'tbl_print_events', 'tbl_print_tasks', 'tbl_print_plan_items',
];
foreach ($requiredTables as $table) {
    $st = $pdo->prepare('SHOW TABLES LIKE ?');
    $st->execute([$table]);
    if (!$st->fetchColumn()) {
        fwrite(STDERR, "SKIP: test DB is missing {$table}; run the offline migrations first\n");
        exit(2);
    }
}

$suffix = strtoupper(bin2hex(random_bytes(3)));
$shop = 'T-PLAN-' . $suffix;
$singleShop = 'T-FB-' . $suffix;

$cleanup = static function (PDO $pdo, string $shopCode): void {
    foreach ([
        'tbl_print_tasks', 'tbl_print_plan_items', 'tbl_print_events',
        'tbl_printers', 'tbl_stalls', 'stall_category_map', 'stall_item_map',
        'tbl_product_categories',
    ] as $table) {
        $pdo->prepare("DELETE FROM {$table} WHERE shop_code = ?")->execute([$shopCode]);
    }
};
$cleanup($pdo, $shop);
$cleanup($pdo, $singleShop);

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

function plannerEvent(PDO $pdo, string $shop, string $eventId, int $categoryId): array
{
    $payload = json_encode([
        'eventType' => 'make',
        'sourceCode' => 'test',
        'bizRef' => ['bizNo' => $eventId, 'tableNo' => ''],
        'lines' => [[
            'lineId' => 1, 'productId' => 1, 'categoryId' => $categoryId,
            'name' => '测试菜', 'price' => 10, 'qty' => 1,
        ]],
    ], JSON_UNESCAPED_UNICODE);
    $pdo->prepare(
        "INSERT INTO tbl_print_events
           (shop_code,request_id,event_id,event_type,source_code,device,biz_type,biz_no,
            payload,payload_hash,plan_status,created_at)
         VALUES (?,?,?,'make','test','regression','order',?,?,?,'pending',NOW())"
    )->execute([$shop, 'req-' . $eventId, $eventId, $eventId, $payload, hash('sha256', $payload)]);
    return $pdo->query(
        'SELECT * FROM tbl_print_events WHERE shop_code = ' . $pdo->quote($shop)
        . ' AND event_id = ' . $pdo->quote($eventId) . ' LIMIT 1'
    )->fetch(PDO::FETCH_ASSOC);
}

function plan(PDO $pdo, array $event): array
{
    $planner = new app\print\PrintPlanner();
    $pdo->beginTransaction();
    try {
        $result = $planner->planEvent($pdo, $event);
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function insertPrinter(PDO $pdo, string $shop, string $name, string $type,
                       string $address, int $isDefault): int
{
    $pdo->prepare(
        "INSERT INTO tbl_printers
           (shop_code,name,type,connection,address,enabled,is_default,status,created_at)
         VALUES (?,?,?,'网口',?,1,?,'在线',NOW())"
    )->execute([$shop, $name, $type, $address, $isDefault]);
    return (int)$pdo->lastInsertId();
}

function insertCategory(PDO $pdo, string $shop, string $name): int
{
    $pdo->prepare('INSERT INTO tbl_product_categories (shop_code,name,sort,created_at) VALUES (?,?,1,NOW())')
        ->execute([$shop, $name]);
    return (int)$pdo->lastInsertId();
}

function insertStall(PDO $pdo, string $shop, string $name, string $code, int $printerId): int
{
    $pdo->prepare(
        "INSERT INTO tbl_stalls
           (shop_code,name,code,printer_id,status,auto_print,copies,areas,created_at,updated_at)
         VALUES (?,?,?,?,'营业中',1,1,'',NOW(),NOW())"
    )->execute([$shop, $name, $code, $printerId]);
    return (int)$pdo->lastInsertId();
}

try {
    /* ---------------- 场景 1：已配置档口的门店 ---------------- */
    $kitchen = insertPrinter($pdo, $shop, '回归厨打机', '厨打机', '127.0.0.1:19201', 0);
    $front   = insertPrinter($pdo, $shop, '回归小票机', '小票机', '127.0.0.1:19202', 1);
    $mappedCat   = insertCategory($pdo, $shop, '回归热菜');
    $unmappedCat = insertCategory($pdo, $shop, '回归凉菜');
    $stallWithPrinter = insertStall($pdo, $shop, '回归热菜档', 'T1', $kitchen);
    $stallNoPrinter   = insertStall($pdo, $shop, '回归无纸档', 'T2', 0);
    $pdo->prepare('INSERT INTO stall_category_map (shop_code,category_id,category_name,stall_id) VALUES (?,?,?,?)')
        ->execute([$shop, $mappedCat, '回归热菜', $stallWithPrinter]);

    $boundEvent = plannerEvent($pdo, $shop, 'reg-bound-' . $suffix, $mappedCat);
    plan($pdo, $boundEvent);
    $st = $pdo->prepare('SELECT target_key, decision, skip_reason, printer_id FROM tbl_print_plan_items WHERE event_id = ?');
    $st->execute([$boundEvent['event_id']]);
    $items = $st->fetchAll(PDO::FETCH_ASSOC);
    $st = $pdo->prepare('SELECT target_key, printer_id FROM tbl_print_tasks WHERE event_id = ?');
    $st->execute([$boundEvent['event_id']]);
    $tasks = $st->fetchAll(PDO::FETCH_ASSOC);
    check(
        '已配置档口：只进入对应档口',
        count($items) === 1 && $items[0]['decision'] === 'planned'
            && $items[0]['target_key'] === 'stall:' . $stallWithPrinter
            && count($tasks) === 1 && (int)$tasks[0]['printer_id'] === $kitchen,
        json_encode(['items' => $items, 'tasks' => $tasks], JSON_UNESCAPED_UNICODE));

    $unmappedEvent = plannerEvent($pdo, $shop, 'reg-unmapped-' . $suffix, $unmappedCat);
    $unmappedResult = plan($pdo, $unmappedEvent);
    $st = $pdo->prepare('SELECT target_key, decision, skip_reason FROM tbl_print_plan_items WHERE event_id = ?');
    $st->execute([$unmappedEvent['event_id']]);
    $items = $st->fetchAll(PDO::FETCH_ASSOC);
    $st = $pdo->prepare('SELECT COUNT(*) FROM tbl_print_tasks WHERE event_id = ?');
    $st->execute([$unmappedEvent['event_id']]);
    $taskCount = (int)$st->fetchColumn();
    check(
        '分类存在但未配档口：skipped=unmapped_item，不生成默认制作单',
        $unmappedResult['status'] === 'skipped' && $taskCount === 0
            && count($items) === 1 && $items[0]['decision'] === 'skipped'
            && $items[0]['skip_reason'] === 'unmapped_item',
        json_encode(['result' => $unmappedResult, 'items' => $items, 'tasks' => $taskCount], JSON_UNESCAPED_UNICODE));

    $unknownCatEvent = plannerEvent($pdo, $shop, 'reg-unknown-cat-' . $suffix, 0);
    $unknownCatResult = plan($pdo, $unknownCatEvent);
    $st = $pdo->prepare('SELECT target_key, decision, skip_reason FROM tbl_print_plan_items WHERE event_id = ?');
    $st->execute([$unknownCatEvent['event_id']]);
    $items = $st->fetchAll(PDO::FETCH_ASSOC);
    $st = $pdo->prepare('SELECT COUNT(*) FROM tbl_print_tasks WHERE event_id = ?');
    $st->execute([$unknownCatEvent['event_id']]);
    $taskCount = (int)$st->fetchColumn();
    check(
        '已配置档口但分类无法识别：skipped=unmapped_item，不回退默认制作单',
        $unknownCatResult['status'] === 'skipped' && $taskCount === 0
            && count($items) === 1 && $items[0]['decision'] === 'skipped'
            && $items[0]['skip_reason'] === 'unmapped_item',
        json_encode(['result' => $unknownCatResult, 'items' => $items, 'tasks' => $taskCount],
            JSON_UNESCAPED_UNICODE));

    $pdo->prepare('INSERT INTO stall_category_map (shop_code,category_id,category_name,stall_id) VALUES (?,?,?,?)')
        ->execute([$shop, $unmappedCat, '回归凉菜', $stallNoPrinter]);
    $noPrinterEvent = plannerEvent($pdo, $shop, 'reg-noprinter-' . $suffix, $unmappedCat);
    plan($pdo, $noPrinterEvent);
    $st = $pdo->prepare('SELECT target_key, decision, skip_reason FROM tbl_print_plan_items WHERE event_id = ?');
    $st->execute([$noPrinterEvent['event_id']]);
    $items = $st->fetchAll(PDO::FETCH_ASSOC);
    $st = $pdo->prepare('SELECT COUNT(*) FROM tbl_print_tasks WHERE event_id = ?');
    $st->execute([$noPrinterEvent['event_id']]);
    $taskCount = (int)$st->fetchColumn();
    check(
        '档口无打印机：skipped=no_printer',
        $taskCount === 0 && count($items) === 1
            && $items[0]['decision'] === 'skipped' && $items[0]['skip_reason'] === 'no_printer',
        json_encode(['items' => $items, 'tasks' => $taskCount], JSON_UNESCAPED_UNICODE));

    /* ---------------- 场景 2：单机门店（全店无档口配置） ---------------- */
    $singleKitchen = insertPrinter($pdo, $singleShop, '单机厨打机', '厨打机', '127.0.0.1:19203', 0);
    insertPrinter($pdo, $singleShop, '单机小票机', '小票机', '127.0.0.1:19204', 1);
    $singleCat = insertCategory($pdo, $singleShop, '单机热菜');
    $singleEvent = plannerEvent($pdo, $singleShop, 'reg-single-' . $suffix, $singleCat);
    plan($pdo, $singleEvent);
    $st = $pdo->prepare('SELECT target_key, decision, printer_id FROM tbl_print_plan_items WHERE event_id = ?');
    $st->execute([$singleEvent['event_id']]);
    $items = $st->fetchAll(PDO::FETCH_ASSOC);
    check(
        '单机门店：仍兜底且优先厨打机（不落到默认小票机）',
        count($items) === 1 && $items[0]['decision'] === 'planned'
            && (int)$items[0]['printer_id'] === $singleKitchen
            && $items[0]['target_key'] === 'printer:' . $singleKitchen,
        json_encode($items, JSON_UNESCAPED_UNICODE));
} catch (Throwable $e) {
    $fail++;
    echo "FAIL 未处理异常 — {$e->getMessage()}\n";
} finally {
    $cleanup($pdo, $shop);
    $cleanup($pdo, $singleShop);
}

echo "\n===== PRINT PLANNER PASS={$pass} FAIL={$fail} =====\n";
exit($fail === 0 ? 0 : 1);
