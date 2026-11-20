<?php

declare(strict_types=1);

/**
 * KDS 关联档口过滤回归（2026-11-19）。
 *
 * 覆盖需求表格中的全部场景：
 *   全部模式 / 单项命中 / 未关联隐藏 / 其他档口隐藏 / 多档口命中一次 /
 *   分类默认命中 / 单品排除 / 单品追加 / 退菜单不跨档口 / 空档口兼容。
 *
 * 额外覆盖：
 *   - tbl_products.stall_id 旧字段不得作为 KDS 路由权威来源；
 *   - 已存在的历史票在配置变更后的下一次轮询按当前有效配置过滤；
 *   - counts / tickets / returns 使用同一过滤结果；
 *   - 同一个多档口菜品只产生一张票。
 *
 * 前置：LICENSE_TEST_DSN 指向已执行 db/schema.sql（含 20261031_01_order_reversal.sql）
 * 的隔离测试库。所有数据按唯一 shop_code 创建，finally 中清理。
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
$suffix = strtoupper(bin2hex(random_bytes(3)));
$shop = 'S-KDS-STALL-' . $suffix;
$deviceCode = 'KDS-STALL-' . $suffix;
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
    return $controller->{$method}();
}

/** @return array<int,array> item_id => ticket */
function ticketsByItem(array $poll): array
{
    $out = [];
    foreach (($poll['data']['tickets'] ?? []) as $t) {
        $out[(int)$t['itemId']] = $t;
    }
    return $out;
}

/** @param array<string,int> $itemIds key => item_id @return string[] */
function visibleKeys(array $poll, array $itemIds): array
{
    $byItem = ticketsByItem($poll);
    $out = [];
    foreach ($itemIds as $key => $itemId) {
        if (isset($byItem[$itemId])) $out[] = $key;
    }
    sort($out);
    return $out;
}

/** @param string[] $expected */
function checkVisible(string $name, array $poll, array $itemIds, array $expected): void
{
    $actual = visibleKeys($poll, $itemIds);
    sort($expected);
    check($name, $actual === $expected,
        'actual=' . json_encode($actual, JSON_UNESCAPED_UNICODE)
        . ' expected=' . json_encode($expected, JSON_UNESCAPED_UNICODE));
}

/** counts.prep 必须与同一批 tickets 中「仍需制作」的行数一致 */
function checkCountsConsistent(string $name, array $poll): void
{
    $prep = 0;
    foreach (($poll['data']['tickets'] ?? []) as $t) {
        if ((string)$t['state'] === 'pending_prep' && empty($t['fullyReturned'])) $prep++;
    }
    $api = (int)($poll['data']['counts']['prep'] ?? -1);
    check($name, $api === $prep, "counts.prep={$api} tickets.prep={$prep}");
}

function insertStall(PDO $pdo, string $shop, string $name, string $code): int
{
    $pdo->prepare(
        "INSERT INTO tbl_stalls (shop_code,name,code,printer_id,status,auto_print,copies,areas)
         VALUES (?,?,?,0,'营业中',1,1,'')"
    )->execute([$shop, $name, $code]);
    return (int)$pdo->lastInsertId();
}

function insertCategory(PDO $pdo, string $shop, string $name): int
{
    $pdo->prepare('INSERT INTO tbl_product_categories (shop_code,name,sort,created_at) VALUES (?,?,1,NOW())')
        ->execute([$shop, $name]);
    return (int)$pdo->lastInsertId();
}

function insertProduct(PDO $pdo, string $shop, string $code, string $name,
                       string $category, int $legacyStallId): int
{
    $pdo->prepare(
        "INSERT INTO tbl_products
           (shop_code,code,name,category,price,soldout,use_stock,price_mode,stall_id)
         VALUES (?,?,?,?,10.00,0,0,'unit',?)"
    )->execute([$shop, $code, $name, $category, $legacyStallId]);
    return (int)$pdo->lastInsertId();
}

function insertItem(PDO $pdo, string $shop, int $orderId, int $productId, string $name,
                    int $qty, int $returnQty = 0): int
{
    $pdo->prepare(
        'INSERT INTO tbl_order_items
           (shop_code,order_id,product_id,product_name,price,qty,spec,return_qty,item_note)
         VALUES (?,?,?,?,10.00,?,\'\',?,\'\')'
    )->execute([$shop, $orderId, $productId, $name, $qty, $returnQty]);
    return (int)$pdo->lastInsertId();
}

function setDeviceStalls(PDO $pdo, int $deviceId, string $stalls): void
{
    execSql($pdo, 'UPDATE tbl_kds_devices SET stalls=? WHERE id=?', [$stalls, $deviceId]);
}

function mapCategory(PDO $pdo, string $shop, int $categoryId, string $categoryName, int $stallId): void
{
    $pdo->prepare(
        'INSERT INTO stall_category_map (shop_code,category_id,category_name,stall_id) VALUES (?,?,?,?)'
    )->execute([$shop, $categoryId, $categoryName, $stallId]);
}

function mapItem(PDO $pdo, string $shop, int $productId, int $stallId, string $action): void
{
    $pdo->prepare(
        'INSERT INTO stall_item_map (shop_code,product_id,stall_id,action) VALUES (?,?,?,?)'
    )->execute([$shop, $productId, $stallId, $action]);
}

$cleanup = static function (PDO $pdo, string $shopCode): void {
    foreach ([
        'tbl_kds_tickets', 'tbl_order_items', 'tbl_orders', 'tbl_products',
        'stall_item_map', 'stall_category_map', 'tbl_stalls', 'tbl_product_categories',
        'tbl_kds_devices', 'tbl_op_logs',
    ] as $table) {
        $column = $table === 'tbl_op_logs' ? 'device' : 'shop_code';
        $pdo->prepare("DELETE FROM {$table} WHERE {$column} = ?")->execute([$shopCode]);
    }
};

try {
    $cleanup($pdo, $shop);

    // ---- 基础数据：档口 A/B/C、分类、菜品 ----
    $stallA = insertStall($pdo, $shop, '档口A', 'A');
    $stallB = insertStall($pdo, $shop, '档口B', 'B');
    $stallC = insertStall($pdo, $shop, '档口C', 'C');

    $catHot   = insertCategory($pdo, $shop, 'KDS-STALL-HOT-' . $suffix);
    $catCold  = insertCategory($pdo, $shop, 'KDS-STALL-COLD-' . $suffix);
    $catBoth  = insertCategory($pdo, $shop, 'KDS-STALL-BOTH-' . $suffix);
    $catNone  = insertCategory($pdo, $shop, 'KDS-STALL-NONE-' . $suffix);

    $catNames = [
        'hot'  => 'KDS-STALL-HOT-' . $suffix,
        'cold' => 'KDS-STALL-COLD-' . $suffix,
        'both' => 'KDS-STALL-BOTH-' . $suffix,
        'none' => 'KDS-STALL-NONE-' . $suffix,
    ];

    // 分类默认：热菜→A，凉菜→B，双档→A+B，未映射→无
    mapCategory($pdo, $shop, $catHot, $catNames['hot'], $stallA);
    mapCategory($pdo, $shop, $catCold, $catNames['cold'], $stallB);
    mapCategory($pdo, $shop, $catBoth, $catNames['both'], $stallA);
    mapCategory($pdo, $shop, $catBoth, $catNames['both'], $stallB);

    $productKeys = ['A_ONLY', 'B_ONLY', 'NO_MAP', 'MULTI_AB', 'EXCLUDED', 'ADDED', 'LEGACY_A', 'MULTI_BC', 'RETURN_B'];
    $productIds = [];
    $productIds['A_ONLY']   = insertProduct($pdo, $shop, 'P-A1-' . $suffix, 'A-直接菜品', $catNames['hot'], 0);
    $productIds['B_ONLY']   = insertProduct($pdo, $shop, 'P-B1-' . $suffix, 'B-其他档口菜', $catNames['cold'], 0);
    $productIds['NO_MAP']   = insertProduct($pdo, $shop, 'P-N0-' . $suffix, '未关联菜', $catNames['none'], 0);
    $productIds['MULTI_AB'] = insertProduct($pdo, $shop, 'P-M2-' . $suffix, '双档菜', $catNames['both'], 0);
    $productIds['EXCLUDED'] = insertProduct($pdo, $shop, 'P-X1-' . $suffix, '排除菜', $catNames['hot'], 0);
    $productIds['ADDED']    = insertProduct($pdo, $shop, 'P-AD-' . $suffix, '追加菜', $catNames['none'], 0);
    $productIds['LEGACY_A'] = insertProduct($pdo, $shop, 'P-LG-' . $suffix, '旧字段菜', $catNames['cold'], $stallA);
    $productIds['MULTI_BC'] = insertProduct($pdo, $shop, 'P-MC-' . $suffix, '凉菜加C', $catNames['cold'], 0);
    $productIds['RETURN_B'] = insertProduct($pdo, $shop, 'P-RT-' . $suffix, '退菜B', $catNames['cold'], 0);

    // 单品例外：排除 A / 追加 A / 凉菜追加 C
    mapItem($pdo, $shop, $productIds['EXCLUDED'], $stallA, 'exclude');
    mapItem($pdo, $shop, $productIds['ADDED'], $stallA, 'add');
    mapItem($pdo, $shop, $productIds['MULTI_BC'], $stallC, 'add');

    // ---- 订单与明细（唯一 shop；每个菜品一行） ----
    $now = date('Y-m-d H:i:s');
    $pdo->prepare(
        "INSERT INTO tbl_orders (shop_code,OrderNo,TableNo,Status,Time,Cashier)
         VALUES (?,'KDS-STALL-ORDER-1','K-01','进行中',?,'测试')"
    )->execute([$shop, $now]);
    $orderId = (int)$pdo->lastInsertId();

    $itemIds = [];
    foreach ($productKeys as $key) {
        $qty = $key === 'RETURN_B' ? 3 : 2;
        $returnQty = $key === 'RETURN_B' ? 1 : 0;
        $name = '菜-' . $key;
        $itemIds[$key] = insertItem($pdo, $shop, $orderId, $productIds[$key], $name, $qty, $returnQty);
    }

    // ---- KDS 设备：初始不关联档口 ----
    $pdo->prepare(
        "INSERT INTO tbl_kds_devices
           (shop_code,device_code,name,modes,stalls,range_hours,login_token,logged_phone,status)
         VALUES (?,?,'KDS 档口测试','prep,cook','',24,?, '',1)"
    )->execute([$shop, $deviceCode, 'kds-stall-token']);
    $deviceId = (int)$pdo->lastInsertId();

    Yii::$app->request->headers->set('X-Kds-Token', 'kds-stall-token');
    Yii::$app->request->headers->set('X-Machine-Code', $deviceCode);
    $controller = new TblgoodsController('tblgoods', Yii::$app);

    // ---- 场景 1：全部模式（device.stalls 为空）----
    $pollAll = callAction($controller, 'actionKdsPoll');
    checkVisible('全部模式：未关联档口显示全部（含未映射/旧字段菜）',
        $pollAll, $itemIds, $productKeys);
    check('全部模式：counts.prep = 9',
        (int)($pollAll['data']['counts']['prep'] ?? -1) === 9,
        json_encode($pollAll['data']['counts'] ?? null, JSON_UNESCAPED_UNICODE));
    check('全部模式：退菜单在全部模式可见',
        count($pollAll['data']['returns'] ?? []) === 1
        && (int)($pollAll['data']['returns'][0]['itemId'] ?? 0) === $itemIds['RETURN_B'],
        json_encode(array_column($pollAll['data']['returns'] ?? [], 'itemId')));

    // 建票快照：stall_id 只保存首个有效档口，且不再读取 tbl_products.stall_id
    $snap = [];
    foreach ($productKeys as $key) {
        $snap[$key] = (int)scalar($pdo,
            'SELECT stall_id FROM tbl_kds_tickets WHERE shop_code=? AND item_id=?',
            [$shop, $itemIds[$key]]);
    }
    check('多档口菜 ticket.stall_id = 首个有效档口 A',
        $snap['MULTI_AB'] === $stallA, 'stall_id=' . $snap['MULTI_AB']);
    check('凉菜+追加C 首个有效档口 = B',
        $snap['MULTI_BC'] === $stallB, 'stall_id=' . $snap['MULTI_BC']);
    check('未关联菜 ticket.stall_id = 0', $snap['NO_MAP'] === 0, 'stall_id=' . $snap['NO_MAP']);
    check('旧字段 stall_id=A 不覆盖分类默认 B',
        $snap['LEGACY_A'] === $stallB, 'stall_id=' . $snap['LEGACY_A']);
    check('多档口菜品只生成一张票',
        (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_kds_tickets WHERE shop_code=? AND item_id=?',
            [$shop, $itemIds['MULTI_AB']]) === 1);

    // ---- 场景 2：KDS 关联档口 A ----
    setDeviceStalls($pdo, $deviceId, (string)$stallA);
    $pollA = callAction($controller, 'actionKdsPoll');
    checkVisible('单项命中 / 分类默认命中 / 单品追加显示；其他档口与未关联隐藏',
        $pollA, $itemIds, ['A_ONLY', 'MULTI_AB', 'ADDED']);
    checkCountsConsistent('档口A：counts 与 tickets 口径一致', $pollA);
    check('档口A：退菜单不跨档口泄漏（RETURN_B 属于 B）',
        count($pollA['data']['returns'] ?? []) === 0,
        json_encode(array_column($pollA['data']['returns'] ?? [], 'itemId')));
    check('档口A：旧字段 stall_id=A 的 LEGACY_A（实际属 B）仍隐藏',
        !isset(ticketsByItem($pollA)[$itemIds['LEGACY_A']]));
    check('档口A：未关联档口菜品（ticket.stall_id=0）不再宽放显示',
        !isset(ticketsByItem($pollA)[$itemIds['NO_MAP']]));
    check('档口A：单品排除优先于分类默认（EXCLUDED 隐藏）',
        !isset(ticketsByItem($pollA)[$itemIds['EXCLUDED']]));

    // ---- 场景 3：KDS 关联档口 A、B（多档口命中）----
    setDeviceStalls($pdo, $deviceId, $stallA . ',' . $stallB);
    $pollAB = callAction($controller, 'actionKdsPoll');
    checkVisible('多档口命中：有效档口 B、C 与设备 A、B 有交集 → 显示一次',
        $pollAB, $itemIds,
        ['A_ONLY', 'B_ONLY', 'MULTI_AB', 'ADDED', 'LEGACY_A', 'MULTI_BC', 'RETURN_B']);
    checkCountsConsistent('档口A,B：counts 与 tickets 口径一致', $pollAB);
    $abTickets = ticketsByItem($pollAB);
    check('多档口菜品 MULTI_AB 只出现一次',
        count(array_filter($pollAB['data']['tickets'] ?? [],
            static fn($t) => (int)$t['itemId'] === $itemIds['MULTI_AB'])) === 1);
    check('退菜单 RETURN_B 只在关联 B 的屏出现（returns 1 条）',
        count($pollAB['data']['returns'] ?? []) === 1
        && (int)($pollAB['data']['returns'][0]['itemId'] ?? 0) === $itemIds['RETURN_B'],
        json_encode(array_column($pollAB['data']['returns'] ?? [], 'itemId')));

    // ---- 场景 4：设备仍为 A；修正配置影响已存在的历史票 ----
    setDeviceStalls($pdo, $deviceId, (string)$stallA);
    execSql($pdo, 'DELETE FROM stall_category_map WHERE shop_code=? AND category_id=?', [$shop, $catHot]);
    $pollChanged = callAction($controller, 'actionKdsPoll');
    checkVisible('配置变更后下一次轮询生效：删除热菜分类映射，A_ONLY 立即隐藏',
        $pollChanged, $itemIds, ['MULTI_AB', 'ADDED']);

    // 恢复分类映射：历史票重新可见（证明过滤不依赖过期 ticket.stall_id）
    mapCategory($pdo, $shop, $catHot, $catNames['hot'], $stallA);
    $pollRestored = callAction($controller, 'actionKdsPoll');
    checkVisible('恢复分类映射后历史票重新可见（按当前配置解析）',
        $pollRestored, $itemIds, ['A_ONLY', 'MULTI_AB', 'ADDED']);

    // 删除单品追加：ADDED 立即隐藏
    execSql($pdo, 'DELETE FROM stall_item_map WHERE shop_code=? AND product_id=? AND action=?',
        [$shop, $productIds['ADDED'], 'add']);
    $pollNoAdd = callAction($controller, 'actionKdsPoll');
    checkVisible('删除单品 add：追加菜下一次轮询隐藏',
        $pollNoAdd, $itemIds, ['A_ONLY', 'MULTI_AB']);

    // 给未映射菜补 add：无需分类映射也能加入指定档口
    mapItem($pdo, $shop, $productIds['NO_MAP'], $stallA, 'add');
    $pollAddNone = callAction($controller, 'actionKdsPoll');
    checkVisible('单品 add 可把分类未映射的菜品加入档口',
        $pollAddNone, $itemIds, ['A_ONLY', 'MULTI_AB', 'NO_MAP']);

    // ---- 场景 5：空档口兼容（设备不关联 + 菜品未关联）----
    setDeviceStalls($pdo, $deviceId, '');
    $pollEmpty = callAction($controller, 'actionKdsPoll');
    checkVisible('空档口兼容：设备未关联档口时未关联菜品仍显示',
        $pollEmpty, $itemIds, $productKeys);

    // ---- 场景 6：批量解析性能（需求 §4.3 方案 C 的前置条件）----
    // 追加 40 个不同菜品到热菜分类（默认 → A），验证轮询不随菜品数量产生 N+1。
    $perfItemIds = [];
    for ($i = 1; $i <= 40; $i++) {
        $pid = insertProduct($pdo, $shop, 'P-PERF-' . $i . '-' . $suffix,
            '性能菜-' . $i, $catNames['hot'], 0);
        $perfItemIds[] = insertItem($pdo, $shop, $orderId, $pid, '性能菜-' . $i, 1);
    }
    setDeviceStalls($pdo, $deviceId, (string)$stallA);
    $perfStart = microtime(true);
    $pollPerf = callAction($controller, 'actionKdsPoll');
    $perfElapsed = microtime(true) - $perfStart;
    $perfVisible = 0;
    $perfTickets = ticketsByItem($pollPerf);
    foreach ($perfItemIds as $itemId) {
        if (isset($perfTickets[$itemId])) $perfVisible++;
    }
    check('批量解析性能：40 个新增菜品全部命中档口 A',
        $perfVisible === 40, "visible={$perfVisible}/40");
    check('批量解析性能：本轮轮询 < 5 秒（批量加载，无 N+1）',
        $perfElapsed < 5.0, sprintf('%.3fs', $perfElapsed));
    checkCountsConsistent('批量解析性能：counts 与 tickets 仍一致', $pollPerf);
} catch (Throwable $e) {
    $failCount++;
    echo "FAIL 未处理异常 — {$e->getMessage()}\n";
    echo $e->getTraceAsString() . "\n";
} finally {
    $cleanup($pdo, $shop);
}

echo "\n===== KDS STALL FILTER PASS={$passCount} FAIL={$failCount} =====\n";
exit($failCount === 0 ? 0 : 1);
