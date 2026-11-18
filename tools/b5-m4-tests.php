<?php

declare(strict_types=1);

/**
 * 业务问题5 M4 契约测试
 * （B5-10 档口↔打印机多对多；B5-11 KDS 五阶段打印；B5-12 阶段/档口/模板/退菜路由）。
 *
 * 隔离库：cashreg_b5_m4_test（每次重跑重建；全部通过后删除，失败时保留便于排查）。
 * 用法：
 *   M1_TEST_USER=wsluser M1_TEST_PASS=wsluser php tools/b5-m4-tests.php
 */

$root = dirname(__DIR__);
$dsnBase = getenv('M1_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('M1_TEST_USER') ?: '';
$pass = getenv('M1_TEST_PASS') ?: '';
if ($user === '') {
    fwrite(STDERR, "M1_TEST_USER is required\n");
    exit(2);
}

const TEST_DB = 'cashreg_b5_m4_test';
const SHOP = 'SH-1027';
const SHOP_B = 'SH-M4B';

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

function evidence(string $label, $value): void
{
    echo 'EVIDENCE ' . $label . '=' . (is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_UNICODE)) . "\n";
}

function pdoBase(string $dsnBase, string $user, string $pass, string $db = ''): PDO
{
    return new PDO($dsnBase . ($db !== '' ? ';dbname=' . $db : ''), $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
        PDO::ATTR_EMULATE_PREPARES => true,
    ]);
}

function splitSql(string $sql): array
{
    $stmts = [];
    $cur = '';
    $inStr = false;
    $esc = false;
    $len = strlen($sql);
    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        if ($inStr) {
            $cur .= $ch;
            if ($esc) { $esc = false; continue; }
            if ($ch === '\\') { $esc = true; continue; }
            if ($ch === "'") {
                if ($i + 1 < $len && $sql[$i + 1] === "'") { $cur .= "'"; $i++; continue; }
                $inStr = false;
            }
            continue;
        }
        if ($ch === "'") { $inStr = true; $cur .= $ch; continue; }
        if ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-') {
            while ($i < $len && $sql[$i] !== "\n") $i++;
            $cur .= "\n";
            continue;
        }
        if ($ch === ';') { $stmts[] = trim($cur); $cur = ''; continue; }
        $cur .= $ch;
    }
    if (trim($cur) !== '') $stmts[] = trim($cur);
    return array_values(array_filter($stmts, static fn($s) => $s !== ''));
}

function runFile(PDO $pdo, string $db, string $file): void
{
    $pdo->exec("USE `{$db}`");
    foreach (splitSql(file_get_contents($file)) as $stmt) {
        if (preg_match('/^(SELECT|EXECUTE|SHOW|DESCRIBE)\b/i', ltrim($stmt))) {
            $st = $pdo->query($stmt);
            if ($st) $st->fetchAll();
        } else {
            $pdo->exec($stmt);
        }
    }
}

function scalar(PDO $pdo, string $sql, array $params = [])
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchColumn();
}

function row(PDO $pdo, string $sql, array $params = []): ?array
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r === false ? null : $r;
}

function rows(PDO $pdo, string $sql, array $params = []): array
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function nowPlus(string $modifier): string
{
    $tz = new DateTimeZone('Asia/Shanghai');
    return (new DateTimeImmutable('now', $tz))->modify($modifier)->format('Y-m-d H:i:s');
}

// ---------- 隔离库 ----------
$base = pdoBase($dsnBase, $user, $pass);
$base->exec('DROP DATABASE IF EXISTS `' . TEST_DB . '`');
$base->exec('CREATE DATABASE `' . TEST_DB . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci');
$pdo = pdoBase($dsnBase, $user, $pass, TEST_DB);
runFile($pdo, TEST_DB, $root . '/db/schema.sql');
foreach ([
    '20261106_01_m1_categories_roles.sql',
    '20261106_02_m1_role_scope.sql',
    '20261106_03_m1_role_shops_guard.sql',
    '20261106_04_m2_tables_reservations.sql',
    '20261107_01_m3_payment_recharge_coupon.sql',
    '20261107_02_m4_stall_print_kds.sql',
] as $mf) {
    runFile($pdo, TEST_DB, $root . '/db/migrations/' . $mf);
}

// 供 PrintPlanConsumer 独立使用（与 Yii 连接分离，模拟真实 worker）
$pdoWorker = pdoBase($dsnBase, $user, $pass, TEST_DB);

// ---------- Yii 启动 ----------
defined('YII_DEBUG') or define('YII_DEBUG', false);
defined('YII_ENV') or define('YII_ENV', 'test');
require $root . '/backend-interface-yii2.0.55/vendor/autoload.php';
require $root . '/backend-interface-yii2.0.55/vendor/yiisoft/yii2/Yii.php';
$config = require $root . '/backend-interface-yii2.0.55/config/web.php';
$config['components']['db'] = [
    'class' => \yii\db\Connection::class,
    'dsn' => $dsnBase . ';dbname=' . TEST_DB,
    'username' => $user,
    'password' => $pass,
    'charset' => 'utf8mb4',
];
new \yii\web\Application($config);

class B5M4TestController extends \app\controllers\TblgoodsController
{
    public const DEVICE_CODE = 'KDS-M4-01';
    public const DEVICE_TOKEN = 'm4-kds-token';

    public function tRaw(array $data, bool $kds = false, string $machine = ''): void
    {
        \Yii::$app->request->headers->remove('Authorization');
        \Yii::$app->request->headers->remove('X-Kds-Token');
        \Yii::$app->request->headers->remove('X-Machine-Code');
        if ($kds) {
            \Yii::$app->request->headers->set('X-Kds-Token', self::DEVICE_TOKEN);
            \Yii::$app->request->headers->set('X-Machine-Code', self::DEVICE_CODE);
        }
        if ($machine !== '') \Yii::$app->request->headers->set('X-Machine-Code', $machine);
        \Yii::$app->request->setRawBody(json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    public function tStallList() { $this->tRaw([]); return $this->actionStallList(); }
    public function tStallSave(array $d) { $this->tRaw($d); return $this->actionStallSave(); }
    public function tStallDelete(int $id) { $this->tRaw(['id' => $id]); return $this->actionStallDelete(); }
    public function tStallMapSave(array $map) { $this->tRaw(['map' => $map]); return $this->actionStallMapSave(); }
    public function tPrinterList() { $this->tRaw([]); return $this->actionPrinterslist(); }
    public function tPrinterSave(array $d) { $this->tRaw($d); return $this->actionPrinterSave(); }
    public function tPrinterToggle(int $id, bool $on) { $this->tRaw(['id' => $id, 'enabled' => $on]); return $this->actionPrinterToggle(); }
    public function tPrinterDelete(int $id) { $this->tRaw(['id' => $id]); return $this->actionPrinterDelete(); }

    public function tDeviceGet() { $this->tRaw([], true); return $this->actionKdsDeviceGet(); }
    public function tDeviceSave(array $d) { $this->tRaw($d, true); return $this->actionKdsDeviceSave(); }
    public function tKdsPoll() { $this->tRaw([], true); return $this->actionKdsPoll(); }
    public function tKdsPrep(int $ticketId, int $qty, string $stage) {
        $this->tRaw(['stage' => $stage, 'items' => [['id' => $ticketId, 'qty' => $qty]]], true);
        return $this->actionKdsPrep();
    }
    public function tTemplateSave(array $d) { $this->tRaw($d, true); return $this->actionKdsTemplateSave(); }
    public function tTemplateDelete(int $id) { $this->tRaw(['id' => $id], true); return $this->actionKdsTemplateDelete(); }

    public function tOrderSubmit(array $d) { $this->tRaw($d); return $this->actionTableOrderSubmit(); }
    public function tOrderItemReturn(array $d) { $this->tRaw($d); return $this->actionOrderItemReturn(); }

    public function tAppendStage(string $shop, string $stage, array $order, array $lines,
                                 int $version, string $requestId): bool
    {
        return $this->appendStagePrintEvent(\Yii::$app->db, $shop, $stage, $order, $lines,
            ['device' => 'KDS', 'opName' => '测试'], $version, $requestId);
    }

    public function tLine(array $item, int $qty, int $categoryId, int $stallId): array
    {
        return $this->stagePrintLine($item, $qty, $categoryId, $stallId);
    }
}

$ctl = new B5M4TestController('tblgoods', \Yii::$app);

// ---------- 基础数据 ----------
$pdo->exec("INSERT INTO tbl_cashiers (employee_no,name,phone,password_hash,role,shop_code,status,token,token_expires_at)
 VALUES ('B001','老板甲','13800002001','x','老板','" . SHOP . "','正常','m4-boss-token','" . nowPlus('+1 day') . "'),
        ('MGR001','店长甲','13800002002','x','店长','" . SHOP . "','正常','m4-mgr-token','" . nowPlus('+1 day') . "')");
$pdo->exec("INSERT INTO tbl_product_categories (shop_code,name,sort,created_at,status)
 VALUES ('" . SHOP . "','热菜',1,NOW(),1),('" . SHOP . "','凉菜',2,NOW(),1)");
$hotCatId = (int)scalar($pdo, "SELECT id FROM tbl_product_categories WHERE shop_code=:c AND name='热菜'", [':c' => SHOP]);
$coldCatId = (int)scalar($pdo, "SELECT id FROM tbl_product_categories WHERE shop_code=:c AND name='凉菜'", [':c' => SHOP]);
$pdo->exec("INSERT INTO tbl_products (shop_code,code,name,category,price,stall_id,soldout,use_stock,created_at,updated_at)
 VALUES ('" . SHOP . "','M4-001','宫保鸡丁','热菜',10.00,0,0,0,NOW(),NOW()),
        ('" . SHOP . "','M4-002','鱼香肉丝','热菜',12.00,0,0,0,NOW(),NOW()),
        ('" . SHOP . "','M4-003','拍黄瓜','凉菜',6.00,0,0,0,NOW(),NOW())");
$pid1 = (int)scalar($pdo, "SELECT id FROM tbl_products WHERE shop_code=:c AND code='M4-001'", [':c' => SHOP]);
$pid2 = (int)scalar($pdo, "SELECT id FROM tbl_products WHERE shop_code=:c AND code='M4-002'", [':c' => SHOP]);
$pid3 = (int)scalar($pdo, "SELECT id FROM tbl_products WHERE shop_code=:c AND code='M4-003'", [':c' => SHOP]);

// KDS 设备（设置/轮询/划菜均走真实设备鉴权）
$pdo->prepare("INSERT INTO tbl_kds_devices
    (shop_code,device_code,name,modes,stalls,sources,range_hours,voice,return_notify,timeout1,timeout2,sort_by,login_token,logged_phone,status)
    VALUES (:c,:d,'M4 后厨屏','prep,cook,serve','','',24,1,1,10,20,'time',:t,'13800002002',1)")
    ->execute([':c' => SHOP, ':d' => B5M4TestController::DEVICE_CODE, ':t' => B5M4TestController::DEVICE_TOKEN]);

// 跨店数据（用于越权/唯一键边界）
$pdo->exec("INSERT INTO tbl_printers (shop_code,name,type,connection,address,status,enabled,created_at,updated_at)
 VALUES ('" . SHOP_B . "','外店打印机','厨打机','网口','192.0.2.99:9100','在线',1,NOW(),NOW())");
$shopBPrinter = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO tbl_stalls (shop_code,name,code,printer_id,status,created_at,updated_at)
 VALUES ('" . SHOP_B . "','外店档口','R1',0,'营业中',NOW(),NOW())");
$shopBStall = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO print_templates (shop_code,name,stage,title,enabled,created_at,updated_at)
 VALUES ('" . SHOP_B . "','外店模板','prep','B',1,NOW(),NOW())");
$shopBTemplate = (int)$pdo->lastInsertId();

// ---------- 通用动作 ----------
$printer = function (string $name, string $type, string $addr, bool $default = false) use ($ctl): int {
    $r = $ctl->tPrinterSave(['name' => $name, 'type' => $type, 'connection' => '网口',
        'address' => $addr, 'enabled' => true, 'isDefault' => $default]);
    return (int)($r['data']['id'] ?? 0);
};
$stallIdOf = function (string $name) use ($pdo): int {
    return (int)scalar($pdo, 'SELECT id FROM tbl_stalls WHERE shop_code=:c AND name=:n ORDER BY id DESC LIMIT 1',
        [':c' => SHOP, ':n' => $name]);
};
$stallSave = function (string $name, string $code, array $printerIds = [], bool $auto = true) use ($ctl, $stallIdOf): array {
    $data = ['name' => $name, 'code' => $code, 'printerIds' => $printerIds, 'autoPrint' => $auto];
    $id = $stallIdOf($name);
    if ($id > 0) $data['id'] = $id;
    return $ctl->tStallSave($data);
};
$stallItem = function (array $resp, string $name): ?array {
    foreach (($resp['data']['list'] ?? []) as $s) if ((string)$s['name'] === $name) return $s;
    return null;
};
$printerItem = function (array $resp, string $name): ?array {
    foreach (($resp['data'] ?? []) as $p) if ((string)$p['name'] === $name) return $p;
    return null;
};
$saveRoutes = function (array $routes) use ($ctl): array {
    return $ctl->tDeviceSave(['stageRoutes' => $routes]);
};
$saveStagePrint = function (array $flags) use ($ctl): array {
    return $ctl->tDeviceSave(['stagePrint' => $flags]);
};
$allOn = ['order' => true, 'prep' => true, 'cook' => true, 'serve' => true, 'return' => true];
$allOff = ['order' => false, 'prep' => false, 'cook' => false, 'serve' => false, 'return' => false];
$with = function (array $baseFlags, array $patch): array { return array_merge($baseFlags, $patch); };

$submitOrder = function (string $clientActionId, array $items = []) use ($ctl, $pid1): array {
    if (!$items) $items = [['productId' => $pid1, 'qty' => 1]];
    return $ctl->tOrderSubmit([
        'orderMode' => 'quick', 'items' => $items, 'clientActionId' => $clientActionId,
        'operatorNo' => 'MGR001', 'device' => '收银台', 'remark' => '',
    ]);
};
$orderIdOf = function (array $resp): int { return (int)($resp['data']['orderId'] ?? 0); };
$firstItemId = function (int $orderId) use ($pdo): int {
    return (int)scalar($pdo, 'SELECT id FROM tbl_order_items WHERE order_id=:o ORDER BY id ASC LIMIT 1', [':o' => $orderId]);
};
$orderNoOf = function (int $orderId) use ($pdo): string {
    return (string)scalar($pdo, 'SELECT OrderNo FROM tbl_orders WHERE Id=:o', [':o' => $orderId]);
};
$pollTickets = function () use ($ctl): array {
    $r = $ctl->tKdsPoll();
    return is_array($r['data']['tickets'] ?? null) ? $r['data']['tickets'] : [];
};
$ticketOf = function (int $orderId, int $itemId = 0) use ($pollTickets): ?array {
    foreach ($pollTickets() as $t) {
        if ((int)$t['orderId'] !== $orderId) continue;
        if ($itemId > 0 && (int)$t['itemId'] !== $itemId) continue;
        return $t;
    }
    return null;
};
$returnItem = function (int $orderId, int $itemId, int $qty, string $clientActionId) use ($ctl): array {
    return $ctl->tOrderItemReturn(['orderId' => $orderId, 'itemId' => $itemId, 'qty' => $qty,
        'reason' => 'M4 测试退菜', 'operatorNo' => 'MGR001', 'device' => '收银台',
        'clientActionId' => $clientActionId]);
};
$eventsOf = function (int $orderId) use ($pdo): array {
    $out = [];
    foreach (rows($pdo, 'SELECT * FROM tbl_print_events WHERE order_id=:o ORDER BY id ASC', [':o' => $orderId]) as $r) {
        $r['payloadArr'] = json_decode((string)$r['payload'], true) ?: [];
        $out[] = $r;
    }
    return $out;
};
$eventsOfStage = function (int $orderId, string $stage) use ($eventsOf): array {
    return array_values(array_filter($eventsOf($orderId),
        static fn($e) => (string)($e['payloadArr']['stage'] ?? '') === $stage));
};
$tasksOfEvent = function (string $eventId) use ($pdo): array {
    return rows($pdo, 'SELECT * FROM tbl_print_tasks WHERE event_id=:e ORDER BY id ASC', [':e' => $eventId]);
};
// 按订单 id + 阶段取任务（订单号 OrderNo 允许同秒重复，任务归属以事件 order_id 为准）
$tasksOfOrderStage = function (int $orderId, string $stage) use ($pdo): array {
    return rows($pdo, 'SELECT t.* FROM tbl_print_tasks t
        JOIN tbl_print_events e ON e.event_id = t.event_id
        WHERE e.order_id = :o AND t.stage = :s ORDER BY t.id ASC',
        [':o' => $orderId, ':s' => $stage]);
};
$payloadText = function (array $task): string {
    if ((string)$task['payload_format'] === 'receipt_json') {
        $j = json_decode((string)$task['payload'], true);
        return is_array($j) ? json_encode($j, JSON_UNESCAPED_UNICODE) : (string)$task['payload'];
    }
    $raw = base64_decode((string)$task['payload'], true);
    if ($raw === false) return '';
    $u = @iconv('GB18030', 'UTF-8//IGNORE', $raw);
    return $u === false ? $raw : $u;
};
$planAll = function (int $limit = 300) use ($pdoWorker): array {
    $consumer = new \app\print\PrintPlanConsumer();
    return $consumer->runBatch($pdoWorker, $limit);
};

// =====================================================================
// B5-10 档口 ↔ 打印机 多对多
// =====================================================================
echo "\n=== B5-10 档口与打印机多对多 ===\n";
$P1 = $printer('热菜厨打', '厨打机', '192.0.2.11:9100');
$P2 = $printer('传菜厨打', '厨打机', '192.0.2.12:9100');
$P3 = $printer('备用厨打', '厨打机', '192.0.2.13:9100');
$PF = $printer('前台小票', '小票机', '192.0.2.10:9100', true);
check('打印机创建成功', $P1 > 0 && $P2 > 0 && $P3 > 0 && $PF > 0, json_encode([$P1, $P2, $P3, $PF]));

$r = $stallSave('热菜档', 'R1', [$P1, $P2]);
$S1 = $stallIdOf('热菜档');
check('档口新增并绑定两台打印机', ($r['code'] ?? 0) === 200 && $S1 > 0, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = $stallSave('凉菜档', '', []);
$S2 = $stallIdOf('凉菜档');
check('连续新增第 1 个无编号档口成功', ($r['code'] ?? 0) === 200 && $S2 > 0, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = $stallSave('主食档', '', []);
$S3 = $stallIdOf('主食档');
check('连续新增第 2 个无编号档口成功', ($r['code'] ?? 0) === 200 && $S3 > 0, json_encode($r, JSON_UNESCAPED_UNICODE));
check('无编号档口落库为 NULL 且允许并存',
    (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_stalls WHERE shop_code=:c AND code IS NULL', [':c' => SHOP]) === 2);
$r = $stallSave('重复编号档', 'R1', []);
check('同店重复档口编号被拒绝', ($r['code'] ?? 0) !== 200, json_encode($r, JSON_UNESCAPED_UNICODE));
check('不同门店可复用同一档口编号',
    (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_stalls WHERE shop_code=:c AND code=:code', [':c' => SHOP_B, ':code' => 'R1']) === 1
    && (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_stalls WHERE shop_code=:c AND code=:code', [':c' => SHOP, ':code' => 'R1']) === 1);

// 双向可见
$list = $ctl->tStallList();
$s1row = $stallItem($list, '热菜档');
$pr = $ctl->tPrinterList();
$p1row = $printerItem($pr, '热菜厨打');
$p2row = $printerItem($pr, '传菜厨打');
check('档口列表返回 printerIds 两台',
    $s1row && array_map('intval', $s1row['printerIds']) === [$P1, $P2],
    json_encode($s1row['printerIds'] ?? null));
check('打印机列表反向显示所属档口',
    $p1row && in_array($S1, array_map('intval', $p1row['stallIds']), true)
    && $p2row && in_array($S1, array_map('intval', $p2row['stallIds']), true),
    json_encode([$p1row['stallIds'] ?? null, $p2row['stallIds'] ?? null]));

// 多档口一台打印机
$r = $ctl->tPrinterSave(['id' => $P3, 'name' => '备用厨打', 'type' => '厨打机', 'connection' => '网口',
    'address' => '192.0.2.13:9100', 'enabled' => true, 'stallIds' => [$S1, $S2]]);
$pr = $ctl->tPrinterList();
$p3row = $printerItem($pr, '备用厨打');
$list = $ctl->tStallList();
$s1row = $stallItem($list, '热菜档');
check('一台打印机可关联多个档口',
    ($r['code'] ?? 0) === 200 && $p3row
    && array_map('intval', $p3row['stallIds']) === [$S1, $S2]
    && in_array($P3, array_map('intval', $s1row['printerIds']), true),
    json_encode($p3row['stallIds'] ?? null));
check('数据库映射行数与多对多关系一致',
    (int)scalar($pdo, 'SELECT COUNT(*) FROM stall_printer_map WHERE shop_code=:c AND stall_id=:s', [':c' => SHOP, ':s' => $S1]) === 3);
evidence('b5_10_mapping', [
    'stalls' => ['S1' => $S1, 'S2' => $S2, 'S3' => $S3],
    'printers' => ['P1' => $P1, 'P2' => $P2, 'P3' => $P3, 'PF' => $PF],
    'S1_printerIds' => array_map('intval', $s1row['printerIds'] ?? []),
    'P3_stallIds' => array_map('intval', $p3row['stallIds'] ?? []),
    'map_rows_S1' => (int)scalar($pdo, 'SELECT COUNT(*) FROM stall_printer_map WHERE shop_code=:c AND stall_id=:s',
        [':c' => SHOP, ':s' => $S1]),
    'empty_code_stalls' => (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_stalls WHERE shop_code=:c AND code IS NULL',
        [':c' => SHOP]),
]);

// 非法/跨店/重复
$beforeMap = array_map('intval', array_column(rows($pdo,
    'SELECT printer_id FROM stall_printer_map WHERE shop_code=:c AND stall_id=:s ORDER BY printer_id',
    [':c' => SHOP, ':s' => $S1]), 'printer_id'));
$r = $stallSave('热菜档', 'R1', [$P1, 999999]);
check('档口绑定不存在的打印机被拒绝', ($r['code'] ?? 0) !== 200, json_encode($r, JSON_UNESCAPED_UNICODE));
$afterMap = array_map('intval', array_column(rows($pdo,
    'SELECT printer_id FROM stall_printer_map WHERE shop_code=:c AND stall_id=:s ORDER BY printer_id',
    [':c' => SHOP, ':s' => $S1]), 'printer_id'));
check('非法绑定失败后原映射未被破坏', $beforeMap === $afterMap, json_encode([$beforeMap, $afterMap]));
$r = $stallSave('热菜档', 'R1', [$shopBPrinter]);
check('档口绑定他店打印机被拒绝', ($r['code'] ?? 0) !== 200, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = $ctl->tPrinterSave(['id' => $P3, 'name' => '备用厨打', 'type' => '厨打机', 'connection' => '网口',
    'address' => '192.0.2.13:9100', 'enabled' => true, 'stallIds' => [$S1, $shopBStall, 999999]]);
$p3row = $printerItem($ctl->tPrinterList(), '备用厨打');
check('打印机关联忽略他店/不存在档口', ($r['code'] ?? 0) === 200 && $p3row
    && array_map('intval', $p3row['stallIds']) === [$S1],
    json_encode($p3row['stallIds'] ?? null));

// 删除保护
$r = $ctl->tPrinterDelete($P2);
check('被档口绑定的打印机禁止删除', ($r['code'] ?? 0) === 400, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = $ctl->tStallMapSave([$hotCatId => [$S1], $coldCatId => [$S2]]);
check('分类→档口矩阵保存成功', ($r['code'] ?? 0) === 200, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = $ctl->tStallDelete($S1);
check('仍被分类矩阵引用的档口禁止删除', ($r['code'] ?? 0) === 400, json_encode($r, JSON_UNESCAPED_UNICODE));

// 无悬空：独立档口删除时清理映射
$P9 = $printer('临时打印机', '厨打机', '192.0.2.19:9100');
$r = $stallSave('临时档口', 'R9', [$P9]);
$S9 = $stallIdOf('临时档口');
$del = $ctl->tStallDelete($S9);
check('未被引用的档口可删除且清理打印机映射',
    ($r['code'] ?? 0) === 200 && ($del['code'] ?? 0) === 200
    && (int)scalar($pdo, 'SELECT COUNT(*) FROM stall_printer_map WHERE shop_code=:c AND stall_id=:s', [':c' => SHOP, ':s' => $S9]) === 0,
    json_encode($del, JSON_UNESCAPED_UNICODE));
$del = $ctl->tPrinterDelete($P9);
check('解除档口绑定后打印机可删除', ($del['code'] ?? 0) === 200, json_encode($del, JSON_UNESCAPED_UNICODE));

// 为后续阶段测试收敛为一台打印机，避免重复计数
$r = $stallSave('热菜档', 'R1', [$P1]);
$mapS1 = rows($pdo, 'SELECT printer_id FROM stall_printer_map WHERE shop_code=:c AND stall_id=:s ORDER BY printer_id',
    [':c' => SHOP, ':s' => $S1]);
check('档口打印机可替换为单台', ($r['code'] ?? 0) === 200 && count($mapS1) === 1
    && (int)$mapS1[0]['printer_id'] === $P1,
    json_encode(['resp' => $r, 'map' => $mapS1], JSON_UNESCAPED_UNICODE));

// =====================================================================
// B5-11 KDS 五阶段打印
// =====================================================================
echo "\n=== B5-11 KDS 五阶段打印开关 ===\n";
$r = $ctl->tDeviceGet();
$sp = $r['data']['device']['stagePrint'] ?? [];
check('默认开关：配菜/退菜开，下单/制作/传菜关',
    ($r['code'] ?? 0) === 200
    && $sp['order'] === false && $sp['prep'] === true && $sp['cook'] === false
    && $sp['serve'] === false && $sp['return'] === true,
    json_encode($sp, JSON_UNESCAPED_UNICODE));
$defaultVersion = (int)($sp['version'] ?? 0);

$r = $saveStagePrint($allOn);
$sp = $r['data']['device']['stagePrint'] ?? [];
check('五阶段开关可全部开启', ($r['code'] ?? 0) === 200
    && $sp['order'] && $sp['prep'] && $sp['cook'] && $sp['serve'] && $sp['return'],
    json_encode($sp, JSON_UNESCAPED_UNICODE));
$versionOn = (int)($sp['version'] ?? 0);
check('开关变化递增配置版本', $versionOn > $defaultVersion, "default={$defaultVersion} on={$versionOn}");
$r = $saveStagePrint($allOn);
$sp = $r['data']['device']['stagePrint'] ?? [];
check('重复保存相同开关不递增版本', (int)($sp['version'] ?? 0) === $versionOn,
    json_encode($sp, JSON_UNESCAPED_UNICODE));

// 五个布尔开关的 32 种组合逐一落库并回读
$stageKeys = ['order', 'prep', 'cook', 'serve', 'return'];
$matrixOk = 0;
for ($mask = 0; $mask < 32; $mask++) {
    $want = [];
    foreach ($stageKeys as $bit => $key) $want[$key] = (bool)(($mask >> $bit) & 1);
    $saveStagePrint($want);
    $got = $ctl->tDeviceGet()['data']['device']['stagePrint'] ?? [];
    $match = true;
    foreach ($stageKeys as $key) if ((bool)($got[$key] ?? null) !== $want[$key]) $match = false;
    if ($match) $matrixOk++;
}
check('五阶段开关 32 种开启/关闭组合全部可持久化', $matrixOk === 32, "matched={$matrixOk}/32");
$saveStagePrint($allOn);

// 下单开关独立
$saveStagePrint($with($allOn, ['order' => false]));
$rA = $submitOrder('m4-b11-order-off');
$oA = $orderIdOf($rA);
check('下单开关关闭：下单成功但不产生下单打印事件',
    $oA > 0 && count($eventsOfStage($oA, 'order')) === 0 && count($eventsOfStage($oA, 'prep')) === 1,
    json_encode(['resp' => $rA, 'events' => array_map(fn($e) => $e['payloadArr']['stage'] ?? '', $eventsOf($oA))], JSON_UNESCAPED_UNICODE));
$planAll();

// 配菜开关独立
$saveStagePrint($with($allOn, ['prep' => false]));
$rB = $submitOrder('m4-b11-prep-off');
$oB = $orderIdOf($rB);
check('配菜开关关闭：只产生下单事件',
    $oB > 0 && count($eventsOfStage($oB, 'order')) === 1 && count($eventsOfStage($oB, 'prep')) === 0,
    json_encode(['resp' => $rB, 'events' => array_map(fn($e) => $e['payloadArr']['stage'] ?? '', $eventsOf($oB))], JSON_UNESCAPED_UNICODE));
$planAll();

// 制作开关独立
$saveStagePrint($with($allOn, ['cook' => false]));
$rC = $submitOrder('m4-b11-cook-off');
$oC = $orderIdOf($rC);
$itemC = $firstItemId($oC);
$ticketC = $ticketOf($oC, $itemC);
$prepC = $ticketC ? $ctl->tKdsPrep((int)$ticketC['id'], 1, 'prep') : [];
check('制作开关关闭：配菜完成推进状态但不产生制作打印事件',
    $ticketC && ($prepC['code'] ?? 0) === 200 && count($eventsOfStage($oC, 'cook')) === 0,
    json_encode(['prep' => $prepC, 'events' => array_map(fn($e) => $e['payloadArr']['stage'] ?? '', $eventsOf($oC))], JSON_UNESCAPED_UNICODE));
check('业务继续：票行进入待制作', (int)scalar($pdo,
    'SELECT COUNT(*) FROM tbl_kds_tickets WHERE order_id=:o AND state=:s', [':o' => $oC, ':s' => 'pending_cook']) === 1);
$planAll();

// 传菜开关独立
$saveStagePrint($with($allOn, ['serve' => false]));
$rD = $submitOrder('m4-b11-serve-off');
$oD = $orderIdOf($rD);
$itemD = $firstItemId($oD);
$ticketD = $ticketOf($oD, $itemD);
$prepD = $ctl->tKdsPrep((int)$ticketD['id'], 1, 'prep');
$cookD = $ctl->tKdsPrep((int)$ticketD['id'], 1, 'cook');
check('传菜开关关闭：制作完成推进状态但不产生传菜打印事件',
    ($prepD['code'] ?? 0) === 200 && ($cookD['code'] ?? 0) === 200
    && count($eventsOfStage($oD, 'cook')) === 1 && count($eventsOfStage($oD, 'serve')) === 0,
    json_encode(['prep' => $prepD, 'cook' => $cookD,
        'events' => array_map(fn($e) => $e['payloadArr']['stage'] ?? '', $eventsOf($oD))], JSON_UNESCAPED_UNICODE));
check('业务继续：票行进入待传菜', (int)scalar($pdo,
    'SELECT COUNT(*) FROM tbl_kds_tickets WHERE order_id=:o AND state=:s', [':o' => $oD, ':s' => 'pending_serve']) === 1);
$planAll();

// 退菜开关独立
$saveStagePrint($with($allOn, ['return' => false]));
$rE = $submitOrder('m4-b11-return-off');
$oE = $orderIdOf($rE);
$itemE = $firstItemId($oE);
$ticketE = $ticketOf($oE, $itemE);
$retE = $returnItem($oE, $itemE, 1, 'm4-b11-return-off-act');
check('退菜开关关闭：退菜业务成功但不产生退菜打印事件',
    $ticketE && !empty($retE['success']) && count($eventsOfStage($oE, 'return')) === 0,
    json_encode(['ret' => $retE, 'events' => array_map(fn($e) => $e['payloadArr']['stage'] ?? '', $eventsOf($oE))], JSON_UNESCAPED_UNICODE));
check('业务继续：订单明细已累计退菜数量', (int)scalar($pdo,
    'SELECT return_qty FROM tbl_order_items WHERE id=:i', [':i' => $itemE]) === 1);
$planAll();

// 全开：五阶段完整链路
$saveStagePrint($allOn);
$sp = $ctl->tDeviceGet()['data']['device']['stagePrint'] ?? [];
check('恢复五阶段全开', $sp['order'] && $sp['prep'] && $sp['cook'] && $sp['serve'] && $sp['return'],
    json_encode($sp, JSON_UNESCAPED_UNICODE));
$rF = $submitOrder('m4-b11-full');
$oF = $orderIdOf($rF);
$noF = $orderNoOf($oF);
$itemF = $firstItemId($oF);
$ticketF = $ticketOf($oF, $itemF);
$prepF = $ticketF ? $ctl->tKdsPrep((int)$ticketF['id'], 1, 'prep') : [];
$cookF = $ticketF ? $ctl->tKdsPrep((int)$ticketF['id'], 1, 'cook') : [];
$retF = $returnItem($oF, $itemF, 1, 'm4-b11-full-ret');
check('全开链路：下单/配菜/制作/传菜/退菜事件各一条',
    $oF > 0 && ($prepF['code'] ?? 0) === 200 && ($cookF['code'] ?? 0) === 200 && !empty($retF['success'])
    && count($eventsOfStage($oF, 'order')) === 1 && count($eventsOfStage($oF, 'prep')) === 1
    && count($eventsOfStage($oF, 'cook')) === 1 && count($eventsOfStage($oF, 'serve')) === 1
    && count($eventsOfStage($oF, 'return')) === 1,
    json_encode(['submit' => $rF, 'prep' => $prepF, 'cook' => $cookF, 'ret' => $retF,
        'events' => array_map(fn($e) => $e['payloadArr']['stage'] ?? '', $eventsOf($oF))], JSON_UNESCAPED_UNICODE));

// 重复划菜/重复阶段提交：不重复产生阶段事件
$prepAgainF = $ticketF ? $ctl->tKdsPrep((int)$ticketF['id'], 1, 'prep') : [];
$cookAgainF = $ticketF ? $ctl->tKdsPrep((int)$ticketF['id'], 1, 'cook') : [];
check('同一票行重复划菜不重复产生阶段事件',
    ($prepAgainF['data']['affected'] ?? -1) === 0 && ($cookAgainF['data']['affected'] ?? -1) === 0
    && count($eventsOfStage($oF, 'cook')) === 1 && count($eventsOfStage($oF, 'serve')) === 1,
    json_encode(['prepAgain' => $prepAgainF, 'cookAgain' => $cookAgainF,
        'events' => array_map(fn($e) => $e['payloadArr']['stage'] ?? '', $eventsOf($oF))], JSON_UNESCAPED_UNICODE));

$planF = $planAll();
$tasksF = rows($pdo, 'SELECT t.* FROM tbl_print_tasks t
    JOIN tbl_print_events e ON e.event_id = t.event_id
    WHERE e.order_id = :o ORDER BY t.id ASC', [':o' => $oF]);
$stageSet = array_values(array_unique(array_map(fn($t) => (string)$t['stage'], $tasksF)));
sort($stageSet);
check('五阶段任务全部落库', $stageSet === ['cook', 'order', 'prep', 'return', 'serve'],
    json_encode($stageSet));
check('阶段任务携带幂等键/配置来源/打印机', count(array_filter($tasksF,
    fn($t) => (string)$t['task_key'] !== '' && (string)$t['config_source'] !== '' && (int)$t['printer_id'] > 0)) >= 5,
    json_encode(array_map(fn($t) => [$t['stage'], $t['task_key'], $t['config_source'], $t['printer_id']], $tasksF)));
evidence('b5_11_stage_tasks', array_map(fn($t) => [
    'id' => (int)$t['id'], 'stage' => (string)$t['stage'], 'status' => (string)$t['status'],
    'printer_id' => (int)$t['printer_id'], 'stall_id' => (int)$t['stall_id'],
    'template_id' => (int)$t['template_id'], 'config_source' => (string)$t['config_source'],
    'task_key' => (string)$t['task_key'], 'doc_type' => (string)$t['doc_type'],
], $tasksF));
check('任务唯一键 uk_shop_task_key 无重复',
    (int)scalar($pdo, 'SELECT COUNT(*) FROM (SELECT shop_code,task_key,COUNT(*) n FROM tbl_print_tasks WHERE task_key IS NOT NULL GROUP BY shop_code,task_key HAVING n>1) x') === 0);

// 阶段打印不是客单
$guestLeak = 0;
$titleLeak = 0;
foreach ($tasksF as $t) {
    if ((string)$t['doc_type'] === 'guest' || (string)$t['ticket_type'] === 'guest') $guestLeak++;
    $text = $payloadText($t);
    if (strpos($text, '客单') !== false || strpos($text, '结账单') !== false) $titleLeak++;
}
check('阶段打印任务不含客单/结账单', $guestLeak === 0 && $titleLeak === 0,
    json_encode(['guest' => $guestLeak, 'title' => $titleLeak]));
check('退菜单阶段任务票面为退菜单',
    (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_print_tasks t JOIN tbl_print_events e ON e.event_id=t.event_id
        WHERE e.order_id=:o AND t.stage='return' AND t.doc_type='refund'", [':o' => $oF]) >= 1);
check('配菜/制作/传菜单任务票面为制作单',
    (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_print_tasks t JOIN tbl_print_events e ON e.event_id=t.event_id
        WHERE e.order_id=:o AND t.stage IN ('order','prep','cook','serve') AND t.doc_type='make'", [':o' => $oF]) >= 4);

// 重复消费幂等
$taskCountF = count($tasksF);
$planF2 = $planAll();
$taskCountF2 = (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_print_tasks t
    JOIN tbl_print_events e ON e.event_id=t.event_id WHERE e.order_id=:o", [':o' => $oF]);
check('重复消费不重复建任务', $taskCountF2 === $taskCountF,
    json_encode(['batch1' => $planF, 'batch2' => $planF2, 'before' => $taskCountF, 'after' => $taskCountF2]));
$prepEventF = $eventsOfStage($oF, 'prep')[0] ?? null;
$consumer = new \app\print\PrintPlanConsumer();
$staleResult = $prepEventF ? $consumer->processEvent($pdoWorker, $prepEventF) : '';
check('已规划事件再次处理被静默跳过', $staleResult === 'skipped',
    'result=' . (string)$staleResult);

// 同一 clientActionId 重复下单
$beforeEventsF = count($eventsOf($oF));
$rFagain = $submitOrder('m4-b11-full');
check('同 clientActionId 重复下单不重复建事件',
    $orderIdOf($rFagain) === $oF && count($eventsOf($oF)) === $beforeEventsF,
    json_encode(['again' => $rFagain, 'events' => count($eventsOf($oF))]));

// 同 requestId 直接重复写阶段事件
$directReq = 'M4-B11-DIRECT-' . bin2hex(random_bytes(4));
$fakeOrder = ['Id' => 900001, 'OrderNo' => 'M4-DIRECT', 'TableNo' => ''];
$line = $ctl->tLine(['id' => 990001, 'product_id' => $pid1, 'product_name' => '宫保鸡丁',
    'spec' => '', 'addon' => '', 'taste' => '', 'item_note' => '', 'price' => 10], 1, $hotCatId, $S1);
$firstAppend = $ctl->tAppendStage(SHOP, 'prep', $fakeOrder, [$line], 1, $directReq);
$secondAppend = $ctl->tAppendStage(SHOP, 'prep', $fakeOrder, [$line], 1, $directReq);
check('同 requestId 串行重复写只落一条事件',
    $firstAppend === true && $secondAppend === false
    && (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_print_events WHERE shop_code=:c AND request_id=:r',
        [':c' => SHOP, ':r' => $directReq]) === 1,
    json_encode([$firstAppend, $secondAppend]));
$planAll();
check('串行重复事件只建一票任务',
    (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_print_tasks t JOIN tbl_print_events e ON e.event_id=t.event_id
        WHERE e.request_id=:r AND t.status<>'skipped_no_printer'", [':r' => $directReq]) === 1);

// 关闭开关后历史任务保留
$saveStagePrint($with($allOn, ['prep' => false]));
$rG = $submitOrder('m4-b11-history-off');
$oG = $orderIdOf($rG);
check('关闭配菜后新订单不再产生配菜事件', count($eventsOfStage($oG, 'prep')) === 0);
$planAll();
check('关闭开关不影响历史任务', count(rows($pdo,
    'SELECT t.* FROM tbl_print_tasks t JOIN tbl_print_events e ON e.event_id=t.event_id
      WHERE e.order_id=:o AND t.stage=:s', [':o' => $oF, ':s' => 'prep'])) ===
    count(array_filter($tasksF, fn($t) => (string)$t['stage'] === 'prep')));
$saveStagePrint($allOn);

// 无可用打印机：明确落 skipped_no_printer，业务继续
$saveRoutes([
    ['stage' => 'prep', 'stallId' => $S1, 'printerId' => 0, 'templateId' => 0],
]);
$rH = $submitOrder('m4-b11-no-printer');
$oH = $orderIdOf($rH);
$planH = $planAll();
$evH = $eventsOfStage($oH, 'prep')[0] ?? null;
$skipTasksH = $evH ? rows($pdo, 'SELECT * FROM tbl_print_tasks WHERE event_id=:e AND status=:s',
    [':e' => $evH['event_id'], ':s' => 'skipped_no_printer']) : [];
check('无可用打印机：事件标记 skipped 并落 skipped_no_printer 任务',
    $evH && (string)$evH['plan_status'] === 'skipped' && count($skipTasksH) === 1,
    json_encode(['plan' => $planH, 'event' => $evH ? ['plan_status' => $evH['plan_status'],
        'summary' => $evH['plan_summary']] : null, 'tasks' => $skipTasksH], JSON_UNESCAPED_UNICODE));
check('无可用打印机不阻塞业务：订单与明细存在',
    (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_orders WHERE Id=:o', [':o' => $oH]) === 1
    && (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_order_items WHERE order_id=:o', [':o' => $oH]) >= 1);
check('跳过任务保留阶段/档口/幂等键',
    $skipTasksH && (string)$skipTasksH[0]['stage'] === 'prep'
    && (int)$skipTasksH[0]['stall_id'] === $S1 && (string)$skipTasksH[0]['task_key'] !== '');
evidence('b5_11_skipped_no_printer', [
    'orderId' => $oH,
    'event_id' => $evH['event_id'] ?? '',
    'plan_status' => $evH['plan_status'] ?? '',
    'plan_summary' => $evH['plan_summary'] ?? '',
    'task' => $skipTasksH[0] ?? null,
]);

// 打印机停用：同样跳过
$saveRoutes([
    ['stage' => 'prep', 'stallId' => $S1, 'printerId' => $P1, 'templateId' => 0],
]);
$ctl->tPrinterToggle($P1, false);
$rI = $submitOrder('m4-b11-disabled');
$oI = $orderIdOf($rI);
$planI = $planAll();
$evI = $eventsOfStage($oI, 'prep')[0] ?? null;
$skipTasksI = $evI ? rows($pdo, 'SELECT * FROM tbl_print_tasks WHERE event_id=:e AND status=:s',
    [':e' => $evI['event_id'], ':s' => 'skipped_no_printer']) : [];
check('打印机停用：落 skipped_no_printer 且订单成功',
    $evI && (string)$evI['plan_status'] === 'skipped' && count($skipTasksI) === 1
    && (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_orders WHERE Id=:o', [':o' => $oI]) === 1,
    json_encode(['plan' => $planI, 'event' => $evI ? $evI['plan_config'] ?? '' : null, 'skip' => $skipTasksI], JSON_UNESCAPED_UNICODE));
$ctl->tPrinterToggle($P1, true);
$saveRoutes([]);

// 双进程并发同 requestId
$worker = __DIR__ . DIRECTORY_SEPARATOR . 'b5-m4-concurrency-worker.php';
$runWorkers = function (string $requestId) use ($worker, $pid1, $hotCatId, $S1): array {
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'b5m4_' . bin2hex(random_bytes(6));
    mkdir($dir, 0700, true);
    $args = [SHOP, 'prep', '900002', 'M4-CONC', (string)$pid1, '990002', (string)$S1,
        (string)$hotCatId, $requestId, '1'];
    $spawn = function () use ($worker, $dir, $args) {
        $parts = [escapeshellarg(PHP_BINARY), escapeshellarg($worker)];
        foreach ($args as $a) $parts[] = escapeshellarg($a);
        $parts[] = escapeshellarg($dir);
        $cmd = implode(' ', $parts);
        $pipes = [];
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) return [null, []];
        fclose($pipes[0]);
        return [$proc, $pipes];
    };
    [$p1, $pipes1] = $spawn();
    [$p2, $pipes2] = $spawn();
    $deadline = microtime(true) + 30;
    while (microtime(true) < $deadline && count(glob($dir . DIRECTORY_SEPARATOR . 'ready-*') ?: []) < 2) {
        usleep(10000);
    }
    $ready = count(glob($dir . DIRECTORY_SEPARATOR . 'ready-*') ?: []);
    touch($dir . DIRECTORY_SEPARATOR . 'go');
    $out1 = $p1 ? (string)stream_get_contents($pipes1[1]) : '';
    $err1 = $p1 ? (string)stream_get_contents($pipes1[2]) : '';
    $code1 = $p1 ? proc_close($p1) : -1;
    $out2 = $p2 ? (string)stream_get_contents($pipes2[1]) : '';
    $err2 = $p2 ? (string)stream_get_contents($pipes2[2]) : '';
    $code2 = $p2 ? proc_close($p2) : -1;
    foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) @unlink($f);
    @rmdir($dir);
    return [$ready, $code1, $code2, $err1 . $err2, json_decode($out1, true), json_decode($out2, true), $out1, $out2];
};
$concReq = 'M4-CONC-' . bin2hex(random_bytes(6));
[$readyC, $cc1, $cc2, $errC, $ca, $cb, $rawCA, $rawCB] = $runWorkers($concReq);
$createdFlags = array_filter([(bool)($ca['created'] ?? false), (bool)($cb['created'] ?? false)]);
$eventConc = (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_print_events WHERE shop_code=:c AND request_id=:r',
    [':c' => SHOP, ':r' => $concReq]);
$planConc = $planAll();
$taskConc = (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_print_tasks t JOIN tbl_print_events e ON e.event_id=t.event_id
    WHERE e.request_id=:r AND t.status<>'skipped_no_printer'", [':r' => $concReq]);
check('双进程并发同 requestId：两进程到达屏障且只落一条事件',
    $readyC === 2 && $cc1 === 0 && $cc2 === 0 && is_array($ca) && is_array($cb)
    && count($createdFlags) === 1 && $eventConc === 1,
    "ready={$readyC} codes={$cc1}/{$cc2} err=" . trim($errC)
    . " events={$eventConc} out={$rawCA} {$rawCB}");
check('并发同 requestId 只建一票任务', $taskConc === 1,
    'tasks=' . $taskConc . ' plan=' . json_encode($planConc));
evidence('b5_11_concurrency', [
    'requestId' => $concReq, 'ready' => $readyC, 'exitCodes' => [$cc1, $cc2],
    'outputs' => [$ca, $cb], 'event_rows' => $eventConc, 'task_rows' => $taskConc,
    'plan' => $planConc,
]);

// =====================================================================
// B5-12 KDS 阶段路由 / 模板 / 退菜路由
// =====================================================================
echo "\n=== B5-12 阶段路由与打印模板 ===\n";
$T1 = (int)($ctl->tTemplateSave(['name' => '热菜模板', 'stage' => 'prep', 'title' => 'M4-TPL-A',
    'subtitle' => 'M4-SUB-A', 'footer' => 'M4-FOOT-A', 'enabled' => true])['data']['id'] ?? 0);
$T2 = (int)($ctl->tTemplateSave(['name' => '制作模板', 'stage' => 'cook', 'title' => 'M4-TPL-COOK',
    'enabled' => true])['data']['id'] ?? 0);
check('打印模板创建成功', $T1 > 0 && $T2 > 0, json_encode([$T1, $T2]));

// 多打印机便于验证回退
$r = $stallSave('热菜档', 'R1', [$P1, $P2, $P3]);
check('热菜档恢复绑定三台打印机', ($r['code'] ?? 0) === 200);

$routesMain = [
    ['stage' => 'order', 'stallId' => 0, 'printerId' => $P1, 'templateId' => 0],
    ['stage' => 'prep', 'stallId' => 0, 'printerId' => $P3, 'templateId' => 0],       // 通配，应被精确路由压过
    ['stage' => 'prep', 'stallId' => $S1, 'printerId' => $P1, 'templateId' => $T1],
    ['stage' => 'cook', 'stallId' => $S1, 'printerId' => $P2, 'templateId' => $T2],
    ['stage' => 'serve', 'stallId' => $S1, 'printerId' => $P2, 'templateId' => 0],
    ['stage' => 'return', 'stallId' => $S1, 'printerId' => $P1, 'templateId' => 0],
];
$r = $saveRoutes($routesMain);
check('阶段路由保存成功（含通配与精确）', ($r['code'] ?? 0) === 200, json_encode($r, JSON_UNESCAPED_UNICODE));

$rK = $submitOrder('m4-b12-route');
$oK = $orderIdOf($rK);
$noK = $orderNoOf($oK);
$itemK = $firstItemId($oK);
$ticketK = $ticketOf($oK, $itemK);
$prepK = $ticketK ? $ctl->tKdsPrep((int)$ticketK['id'], 1, 'prep') : [];
$cookK = $ticketK ? $ctl->tKdsPrep((int)$ticketK['id'], 1, 'cook') : [];
$retK = $returnItem($oK, $itemK, 1, 'm4-b12-route-ret');
$planK = $planAll();

$orderTaskK = $tasksOfOrderStage($oK, 'order');
$prepTaskK = $tasksOfOrderStage($oK, 'prep');
$cookTaskK = $tasksOfOrderStage($oK, 'cook');
$serveTaskK = $tasksOfOrderStage($oK, 'serve');
$returnTaskK = array_values(array_filter($tasksOfOrderStage($oK, 'return'),
    fn($t) => strpos((string)$t['target_key'], 'front:') !== 0));
check('下单阶段使用通配路由', count($orderTaskK) === 1
    && (int)$orderTaskK[0]['printer_id'] === $P1
    && (string)$orderTaskK[0]['config_source'] === 'kds_stage',
    json_encode($orderTaskK));
check('配菜阶段精确路由优先于通配/档口回退', count($prepTaskK) === 1
    && (int)$prepTaskK[0]['printer_id'] === $P1
    && (int)$prepTaskK[0]['template_id'] === $T1
    && (string)$prepTaskK[0]['config_source'] === 'kds_stage'
    && strpos((string)$prepTaskK[0]['target_key'], 'kds:prep:') === 0,
    json_encode($prepTaskK));
check('配菜模板覆盖票面标题/副标题', count($prepTaskK) === 1
    && strpos($payloadText($prepTaskK[0]), 'M4-TPL-A') !== false
    && strpos($payloadText($prepTaskK[0]), 'M4-SUB-A') !== false,
    substr($prepTaskK ? $payloadText($prepTaskK[0]) : '', 0, 300));
check('制作/传菜路由到各自打印机', count($cookTaskK) === 1 && (int)$cookTaskK[0]['printer_id'] === $P2
    && count($serveTaskK) === 1 && (int)$serveTaskK[0]['printer_id'] === $P2,
    json_encode([$cookTaskK, $serveTaskK]));
check('制作模板生效', count($cookTaskK) === 1
    && strpos($payloadText($cookTaskK[0]), 'M4-TPL-COOK') !== false);
check('退菜路由回原档口且只打印一张后厨退菜单',
    !empty($retK['success']) && count($returnTaskK) === 1
    && (int)$returnTaskK[0]['stall_id'] === $S1 && (int)$returnTaskK[0]['printer_id'] === $P1
    && (string)$returnTaskK[0]['config_source'] === 'kds_stage',
    json_encode($returnTaskK));
evidence('b5_12_route_matrix', [
    'orderId' => $oK,
    'order' => array_map(fn($t) => [$t['stage'], $t['stall_id'], $t['printer_id'], $t['template_id'], $t['config_source'], $t['target_key']], $orderTaskK),
    'prep' => array_map(fn($t) => [$t['stage'], $t['stall_id'], $t['printer_id'], $t['template_id'], $t['config_source'], $t['target_key']], $prepTaskK),
    'cook' => array_map(fn($t) => [$t['stage'], $t['stall_id'], $t['printer_id'], $t['template_id'], $t['config_source'], $t['target_key']], $cookTaskK),
    'serve' => array_map(fn($t) => [$t['stage'], $t['stall_id'], $t['printer_id'], $t['template_id'], $t['config_source'], $t['target_key']], $serveTaskK),
    'return' => array_map(fn($t) => [$t['stage'], $t['stall_id'], $t['printer_id'], $t['template_id'], $t['config_source'], $t['target_key']], $returnTaskK),
]);

// 重复退菜请求不重复出票
$retK2 = $returnItem($oK, $itemK, 1, 'm4-b12-route-ret');
$planAll();
$returnTaskK2 = array_values(array_filter($tasksOfOrderStage($oK, 'return'),
    fn($t) => strpos((string)$t['target_key'], 'front:') !== 0));
check('重复退菜不重复退菜单',
    !empty($retK2['success']) && count($eventsOfStage($oK, 'return')) === 1 && count($returnTaskK2) === 1,
    json_encode(['resp' => $retK2, 'events' => count($eventsOfStage($oK, 'return')),
        'tasks' => count($returnTaskK2)]));

// 配菜/制作/传菜按「阶段 + 原档口」分别路由（凉菜档 S2）
$routesCold = array_merge($routesMain, [
    ['stage' => 'prep', 'stallId' => $S2, 'printerId' => $P2, 'templateId' => 0],
    ['stage' => 'cook', 'stallId' => $S2, 'printerId' => $P1, 'templateId' => 0],
    ['stage' => 'serve', 'stallId' => $S2, 'printerId' => $P3, 'templateId' => 0],
]);
$r = $saveRoutes($routesCold);
$rCold = $submitOrder('m4-b12-cold-route', [['productId' => $pid3, 'qty' => 1]]);
$oCold = $orderIdOf($rCold);
$noCold = $orderNoOf($oCold);
$itemCold = $firstItemId($oCold);
$ticketCold = $ticketOf($oCold, $itemCold);
$prepCold = $ticketCold ? $ctl->tKdsPrep((int)$ticketCold['id'], 1, 'prep') : [];
$cookCold = $ticketCold ? $ctl->tKdsPrep((int)$ticketCold['id'], 1, 'cook') : [];
$planAll();
$prepColdTasks = $tasksOfOrderStage($oCold, 'prep');
$cookColdTasks = $tasksOfOrderStage($oCold, 'cook');
$serveColdTasks = $tasksOfOrderStage($oCold, 'serve');
check('配菜/制作/传菜按阶段+原档口分别路由',
    ($r['code'] ?? 0) === 200 && $ticketCold && (int)$ticketCold['stallId'] === $S2
    && count($prepColdTasks) === 1 && (int)$prepColdTasks[0]['printer_id'] === $P2
    && (int)$prepColdTasks[0]['stall_id'] === $S2
    && count($cookColdTasks) === 1 && (int)$cookColdTasks[0]['printer_id'] === $P1
    && (int)$cookColdTasks[0]['stall_id'] === $S2
    && count($serveColdTasks) === 1 && (int)$serveColdTasks[0]['printer_id'] === $P3
    && (int)$serveColdTasks[0]['stall_id'] === $S2,
    json_encode(['ticket' => $ticketCold, 'prep' => $prepColdTasks,
        'cook' => $cookColdTasks, 'serve' => $serveColdTasks], JSON_UNESCAPED_UNICODE));
evidence('b5_12_cold_stall_matrix', [
    'ticket_stall' => (int)($ticketCold['stallId'] ?? 0),
    'prep' => array_map(fn($t) => [(int)$t['stall_id'], (int)$t['printer_id'], (string)$t['target_key']], $prepColdTasks),
    'cook' => array_map(fn($t) => [(int)$t['stall_id'], (int)$t['printer_id'], (string)$t['target_key']], $cookColdTasks),
    'serve' => array_map(fn($t) => [(int)$t['stall_id'], (int)$t['printer_id'], (string)$t['target_key']], $serveColdTasks),
]);

// 模板/打印机停用后行为明确：模板停用 → 仍出票但按默认票面，任务快照不冒充已用模板
$ctl->tTemplateSave(['id' => $T2, 'name' => '制作模板', 'stage' => 'cook',
    'title' => 'M4-TPL-COOK', 'enabled' => false]);
$rO = $submitOrder('m4-b12-template-disabled');
$oO = $orderIdOf($rO);
$noO = $orderNoOf($oO);
$itemO = $firstItemId($oO);
$ticketO = $ticketOf($oO, $itemO);
$ctl->tKdsPrep((int)$ticketO['id'], 1, 'prep');
$planAll();
$cookDisabled = $tasksOfOrderStage($oO, 'cook');
check('模板停用：仍按路由打印机出票且使用默认票面',
    count($cookDisabled) === 1 && (int)$cookDisabled[0]['printer_id'] === $P2
    && (int)$cookDisabled[0]['template_id'] === 0 && (string)$cookDisabled[0]['template_name'] === ''
    && strpos($payloadText($cookDisabled[0]), 'M4-TPL-COOK') === false,
    json_encode($cookDisabled));
$ctl->tTemplateSave(['id' => $T2, 'name' => '制作模板', 'stage' => 'cook',
    'title' => 'M4-TPL-COOK', 'enabled' => true]);

// 模板修改只影响新任务
$edit = $ctl->tTemplateSave(['id' => $T1, 'name' => '热菜模板', 'stage' => 'prep',
    'title' => 'M4-TPL-B', 'subtitle' => 'M4-SUB-B', 'footer' => 'M4-FOOT-B', 'enabled' => true]);
$rL = $submitOrder('m4-b12-template-new');
$oL = $orderIdOf($rL);
$noL = $orderNoOf($oL);
$planAll();
$prepTaskL = $tasksOfOrderStage($oL, 'prep');
check('模板修改后新任务使用新票面',
    ($edit['code'] ?? 0) === 200 && count($prepTaskL) === 1
    && strpos($payloadText($prepTaskL[0]), 'M4-TPL-B') !== false
    && strpos($payloadText($prepTaskL[0]), 'M4-SUB-B') !== false,
    json_encode(['edit' => $edit, 'task' => $prepTaskL]));
check('历史任务保留创建时票面',
    strpos($payloadText($prepTaskK[0]), 'M4-TPL-A') !== false
    && strpos($payloadText($prepTaskK[0]), 'M4-TPL-B') === false);
evidence('b5_12_template_snapshot', [
    'template_id' => $T1,
    'old_task' => ['id' => (int)$prepTaskK[0]['id'], 'template_id' => (int)$prepTaskK[0]['template_id'],
        'template_name' => (string)$prepTaskK[0]['template_name'], 'hasA' => strpos($payloadText($prepTaskK[0]), 'M4-TPL-A') !== false],
    'new_task' => ['id' => (int)$prepTaskL[0]['id'], 'template_id' => (int)$prepTaskL[0]['template_id'],
        'template_name' => (string)$prepTaskL[0]['template_name'], 'hasB' => strpos($payloadText($prepTaskL[0]), 'M4-TPL-B') !== false],
]);

// 删除 KDS 路由 → 回退到档口/打印机规则
$routesNoPrep = array_values(array_filter($routesMain,
    fn($r) => (string)$r['stage'] !== 'prep'));
$r = $saveRoutes($routesNoPrep);
$rM = $submitOrder('m4-b12-route-fallback');
$oM = $orderIdOf($rM);
$noM = $orderNoOf($oM);
$planM = $planAll();
$prepTaskM = $tasksOfOrderStage($oM, 'prep');
$fallbackTargets = array_map(fn($t) => (string)$t['target_key'], $prepTaskM);
sort($fallbackTargets);
check('删除阶段路由后回退档口多打印机规则',
    ($r['code'] ?? 0) === 200 && count($prepTaskM) === 3
    && count(array_filter($prepTaskM, fn($t) => (string)$t['config_source'] === 'kds_fallback')) === 3
    && count(array_filter($prepTaskM, fn($t) => (int)$t['stall_id'] === $S1)) === 3,
    json_encode(['plan' => $planM, 'tasks' => $prepTaskM]));
$expectedFallbackTargets = ['stall:' . $S1 . ':p' . $P1, 'stall:' . $S1 . ':p' . $P2, 'stall:' . $S1 . ':p' . $P3];
sort($expectedFallbackTargets);
check('回退目标键为 stall:<id>:p<printer>',
    $fallbackTargets === $expectedFallbackTargets,
    json_encode($fallbackTargets));

// 删除退菜路由 → 仍按原档口回退
$routesNoReturn = array_values(array_filter($routesNoPrep, fn($r) => (string)$r['stage'] !== 'return'));
$saveRoutes($routesNoReturn);
$rN = $submitOrder('m4-b12-return-fallback');
$oN = $orderIdOf($rN);
$noN = $orderNoOf($oN);
$itemN = $firstItemId($oN);
$ticketN = $ticketOf($oN, $itemN);
$retN = $returnItem($oN, $itemN, 1, 'm4-b12-return-fallback-act');
$planAll();
$returnTaskN = array_values(array_filter($tasksOfOrderStage($oN, 'return'),
    fn($t) => strpos((string)$t['target_key'], 'front:') !== 0));
check('删除退菜路由后仍回退到菜品原档口',
    !empty($retN['success']) && count($returnTaskN) === 3
    && count(array_filter($returnTaskN, fn($t) => (int)$t['stall_id'] === $S1)) === 3
    && count(array_filter($returnTaskN, fn($t) => (string)$t['config_source'] === 'kds_fallback')) === 3,
    json_encode($returnTaskN));

// 路由保存校验：非法/重复/跨店，整体回滚
$saveRoutes($routesMain);
$beforeRoutes = (int)scalar($pdo, 'SELECT COUNT(*) FROM kds_stage_route WHERE shop_code=:c', [':c' => SHOP]);
$r = $saveRoutes([['stage' => 'bad', 'stallId' => $S1, 'printerId' => $P1, 'templateId' => 0]]);
check('非法阶段被拒绝', ($r['code'] ?? 0) !== 200);
$r = $saveRoutes([
    ['stage' => 'prep', 'stallId' => $S1, 'printerId' => $P1, 'templateId' => 0],
    ['stage' => 'prep', 'stallId' => $S1, 'printerId' => $P2, 'templateId' => 0],
]);
check('同阶段/档口重复配置被拒绝', ($r['code'] ?? 0) !== 200);
check('路由保存失败整体回滚',
    (int)scalar($pdo, 'SELECT COUNT(*) FROM kds_stage_route WHERE shop_code=:c', [':c' => SHOP]) === $beforeRoutes
    && (int)scalar($pdo, "SELECT COUNT(*) FROM kds_stage_route WHERE shop_code=:c AND stage='prep' AND stall_id=:s AND printer_id=:p",
        [':c' => SHOP, ':s' => $S1, ':p' => $P1]) === 1,
    'before=' . $beforeRoutes . ' after=' . (int)scalar($pdo, 'SELECT COUNT(*) FROM kds_stage_route WHERE shop_code=:c', [':c' => SHOP]));
foreach ([
    ['stall', ['stage' => 'prep', 'stallId' => $shopBStall, 'printerId' => $P1, 'templateId' => 0]],
    ['printer', ['stage' => 'prep', 'stallId' => $S1, 'printerId' => $shopBPrinter, 'templateId' => 0]],
    ['template', ['stage' => 'prep', 'stallId' => $S1, 'printerId' => $P1, 'templateId' => $shopBTemplate]],
] as $case) {
    $r = $saveRoutes([$case[1]]);
    check('跨店' . $case[0] . '被拒绝', ($r['code'] ?? 0) !== 200, json_encode($r, JSON_UNESCAPED_UNICODE));
}
check('跨店校验失败后原路由仍完整',
    (int)scalar($pdo, 'SELECT COUNT(*) FROM kds_stage_route WHERE shop_code=:c', [':c' => SHOP]) === $beforeRoutes);

// 删除保护 + 历史任务快照
$T10 = (int)($ctl->tTemplateSave(['name' => '临时模板', 'stage' => 'prep', 'title' => 'M4-TPL-TEMP',
    'enabled' => true])['data']['id'] ?? 0);
$P10 = $printer('临时厨打', '厨打机', '192.0.2.20:9100');
$r = $stallSave('临时测试档', 'R10', [$P10]);
$S10 = $stallIdOf('临时测试档');
$routesWith10 = array_merge($routesMain, [
    ['stage' => 'prep', 'stallId' => $S10, 'printerId' => $P10, 'templateId' => $T10],
]);
$saveRoutes($routesWith10);
$histReq = 'M4-B12-HIST-' . bin2hex(random_bytes(4));
$histOrder = ['Id' => 900010, 'OrderNo' => 'M4-HIST', 'TableNo' => ''];
$histLine = $ctl->tLine(['id' => 990010, 'product_id' => $pid2, 'product_name' => '鱼香肉丝',
    'spec' => '', 'addon' => '', 'taste' => '', 'item_note' => '', 'price' => 12], 1, $hotCatId, $S10);
$histAppend = $ctl->tAppendStage(SHOP, 'prep', $histOrder, [$histLine], 1, $histReq);
$planAll();
$histTask = row($pdo, "SELECT t.* FROM tbl_print_tasks t JOIN tbl_print_events e ON e.event_id=t.event_id
    WHERE e.request_id=:r AND t.status<>'skipped_no_printer' LIMIT 1", [':r' => $histReq]);
check('临时路由任务落库（模板/打印机/档口快照）',
    $histAppend === true && $histTask
    && (int)$histTask['template_id'] === $T10 && (string)$histTask['template_name'] === '临时模板'
    && (int)$histTask['printer_id'] === $P10 && (int)$histTask['stall_id'] === $S10
    && strpos($payloadText($histTask), 'M4-TPL-TEMP') !== false,
    json_encode($histTask));

$r = $ctl->tTemplateDelete($T10);
check('被阶段路由引用的模板禁止删除', ($r['code'] ?? 0) === 400, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = $ctl->tPrinterDelete($P10);
check('被阶段路由/档口引用的打印机禁止删除', ($r['code'] ?? 0) === 400, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = $ctl->tStallDelete($S10);
check('被阶段路由引用的档口禁止删除', ($r['code'] ?? 0) === 400, json_encode($r, JSON_UNESCAPED_UNICODE));

// 移除路由后依次解除引用
$routesAfter10 = array_values(array_filter($routesWith10,
    fn($r) => !((string)$r['stage'] === 'prep' && (int)$r['stallId'] === $S10)));
$r = $saveRoutes($routesAfter10);
check('移除临时路由成功', ($r['code'] ?? 0) === 200);
$r = $ctl->tTemplateDelete($T10);
check('解除路由后模板可删除', ($r['code'] ?? 0) === 200, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = $ctl->tPrinterDelete($P10);
check('模板删除后打印机仍被档口映射引用，禁止删除', ($r['code'] ?? 0) === 400);
$r = $stallSave('临时测试档', 'R10', []);
check('清空临时档口打印机映射', ($r['code'] ?? 0) === 200);
$r = $ctl->tPrinterDelete($P10);
check('解除档口映射后打印机可删除', ($r['code'] ?? 0) === 200, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = $ctl->tStallDelete($S10);
check('无引用后档口可删除', ($r['code'] ?? 0) === 200, json_encode($r, JSON_UNESCAPED_UNICODE));

check('删除后无悬空路由/映射',
    (int)scalar($pdo, 'SELECT COUNT(*) FROM kds_stage_route WHERE shop_code=:c AND (stall_id=:s OR printer_id=:p OR template_id=:t)',
        [':c' => SHOP, ':s' => $S10, ':p' => $P10, ':t' => $T10]) === 0
    && (int)scalar($pdo, 'SELECT COUNT(*) FROM stall_printer_map WHERE shop_code=:c AND (stall_id=:s OR printer_id=:p)',
        [':c' => SHOP, ':s' => $S10, ':p' => $P10]) === 0);
$histAfter = row($pdo, 'SELECT * FROM tbl_print_tasks WHERE id=:i', [':i' => (int)$histTask['id']]);
check('删除模板/打印机/档口后历史任务快照保留',
    $histAfter && (int)$histAfter['template_id'] === $T10
    && (string)$histAfter['template_name'] === '临时模板'
    && (int)$histAfter['printer_id'] === $P10 && (int)$histAfter['stall_id'] === $S10
    && strpos($payloadText($histAfter), 'M4-TPL-TEMP') !== false,
    json_encode($histAfter));
evidence('b5_12_delete_protection', [
    'template_id' => $T10, 'printer_id' => $P10, 'stall_id' => $S10,
    'route_refs_after' => (int)scalar($pdo, 'SELECT COUNT(*) FROM kds_stage_route
        WHERE shop_code=:c AND (stall_id=:s OR printer_id=:p OR template_id=:t)',
        [':c' => SHOP, ':s' => $S10, ':p' => $P10, ':t' => $T10]),
    'map_refs_after' => (int)scalar($pdo, 'SELECT COUNT(*) FROM stall_printer_map
        WHERE shop_code=:c AND (stall_id=:s OR printer_id=:p)', [':c' => SHOP, ':s' => $S10, ':p' => $P10]),
    'history_task' => [
        'id' => (int)($histAfter['id'] ?? 0), 'stage' => (string)($histAfter['stage'] ?? ''),
        'stall_id' => (int)($histAfter['stall_id'] ?? 0), 'printer_id' => (int)($histAfter['printer_id'] ?? 0),
        'template_id' => (int)($histAfter['template_id'] ?? 0), 'template_name' => (string)($histAfter['template_name'] ?? ''),
        'task_key' => (string)($histAfter['task_key'] ?? ''),
    ],
]);

// =====================================================================
// M4-R1 P1-02：KDS 组合保存原子性
// =====================================================================
echo "\n=== M4-R1 P1-02 KDS 组合保存原子性 ===\n";
$cfgSnapshot = function () use ($pdo): array {
    $r = row($pdo, 'SELECT * FROM kds_print_config WHERE shop_code=:c', [':c' => SHOP]) ?: [];
    return [
        'order' => (int)($r['stage_order'] ?? 0), 'prep' => (int)($r['stage_prep'] ?? 0),
        'cook' => (int)($r['stage_cook'] ?? 0), 'serve' => (int)($r['stage_serve'] ?? 0),
        'return' => (int)($r['stage_return'] ?? 0), 'version' => (int)($r['config_version'] ?? 0),
    ];
};
$routesSnapshot = function () use ($pdo): array {
    return rows($pdo, 'SELECT stage,stall_id,printer_id,template_id,enabled,sort
        FROM kds_stage_route WHERE shop_code=:c ORDER BY sort,id', [':c' => SHOP]);
};
$deviceRow = function () use ($pdo): array {
    return row($pdo, 'SELECT name,modes,stalls,range_hours,sort_by FROM tbl_kds_devices WHERE device_code=:d',
        [':d' => B5M4TestController::DEVICE_CODE]) ?: [];
};
$kdsLogCount = function () use ($pdo): int {
    return (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_op_logs WHERE action='KDS 保存设置'");
};
$invalidRoute = [['stage' => 'bad', 'stallId' => $S1, 'printerId' => $P1, 'templateId' => 0]];
$validRoute = [['stage' => 'prep', 'stallId' => $S1, 'printerId' => $P1, 'templateId' => 0]];

$cfgBase = $cfgSnapshot();
$routesBase = $routesSnapshot();
$deviceBase = $deviceRow();
$logBase = (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_op_logs WHERE action='KDS 保存设置'");
$r = $ctl->tDeviceSave(['stagePrint' => $allOff, 'stageRoutes' => $invalidRoute]);
check('P1-02 五阶段开关+非法路由：返回失败',
    ($r['code'] ?? 0) !== 200, json_encode($r, JSON_UNESCAPED_UNICODE));
check('P1-02 非法路由失败后开关/版本不变', $cfgSnapshot() === $cfgBase,
    json_encode(['before' => $cfgBase, 'after' => $cfgSnapshot()]));
check('P1-02 非法路由失败后路由不变', $routesSnapshot() === $routesBase);
check('P1-02 非法路由失败后不写操作日志', $kdsLogCount() === $logBase);

foreach ([
    ['跨店档口', ['stage' => 'prep', 'stallId' => $shopBStall, 'printerId' => $P1, 'templateId' => 0]],
    ['跨店打印机', ['stage' => 'prep', 'stallId' => $S1, 'printerId' => $shopBPrinter, 'templateId' => 0]],
    ['跨店模板', ['stage' => 'prep', 'stallId' => $S1, 'printerId' => $P1, 'templateId' => $shopBTemplate]],
] as [$label, $badRoute]) {
    $r = $ctl->tDeviceSave(['stagePrint' => $allOff, 'stageRoutes' => [$badRoute]]);
    check('P1-02 五阶段开关+' . $label . '：失败且全部不变',
        ($r['code'] ?? 0) !== 200 && $cfgSnapshot() === $cfgBase
        && $routesSnapshot() === $routesBase && $deviceRow() === $deviceBase
        && $kdsLogCount() === $logBase,
        json_encode(['resp' => $r, 'cfg' => $cfgSnapshot(), 'routes' => $routesSnapshot()], JSON_UNESCAPED_UNICODE));
}

// 普通设备字段 + 非法路由：设备字段也不得部分保存
$r = $ctl->tDeviceSave([
    'name' => 'M4-R1 不应保存', 'modes' => ['cook'], 'rangeHours' => 7,
    'stagePrint' => $allOff, 'stageRoutes' => $invalidRoute,
]);
$devAfter = $deviceRow();
check('P1-02 普通设备字段+非法路由：返回失败且设备字段不变',
    ($r['code'] ?? 0) !== 200 && $devAfter === $deviceBase,
    json_encode(['resp' => $r, 'before' => $deviceBase, 'after' => $devAfter], JSON_UNESCAPED_UNICODE));

// DB 写入失败（路由表触发器）→ 开关/版本/设备/路由全部回滚
$pdo->exec('DROP TRIGGER IF EXISTS `m4r1_fail_route`');
$triggerOk = true;
try {
    $pdo->exec("CREATE TRIGGER `m4r1_fail_route` BEFORE INSERT ON `kds_stage_route`
        FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M4R1 forced route failure'");
} catch (Throwable $e) {
    $triggerOk = false;
    echo 'trigger create error: ' . $e->getMessage() . "\n";
}
$r = $triggerOk ? $ctl->tDeviceSave([
    'name' => 'M4-R1 触发器回滚', 'stagePrint' => $allOff, 'stageRoutes' => $validRoute,
]) : ['code' => 0, 'message' => 'trigger unavailable'];
$pdo->exec('DROP TRIGGER IF EXISTS `m4r1_fail_route`');
check('P1-02 路由写入故障：返回失败且开关/版本/设备/路由全部回滚',
    $triggerOk && ($r['code'] ?? 0) !== 200 && $cfgSnapshot() === $cfgBase
    && $deviceRow() === $deviceBase && $routesSnapshot() === $routesBase
    && $kdsLogCount() === $logBase,
    json_encode(['trigger' => $triggerOk, 'resp' => $r, 'cfg' => $cfgSnapshot(),
        'device' => $deviceRow(), 'routes' => $routesSnapshot()], JSON_UNESCAPED_UNICODE));

// 有效组合：开关/版本/设备/路由同时成功
$r = $ctl->tDeviceSave([
    'name' => 'M4-R1 原子保存成功', 'stagePrint' => $allOff, 'stageRoutes' => $validRoute,
]);
$cfgAfter = $cfgSnapshot();
$routesAfter = $routesSnapshot();
$devAfter = $deviceRow();
check('P1-02 有效开关+有效路由：两类配置同时成功',
    ($r['code'] ?? 0) === 200 && $cfgAfter['order'] === 0 && $cfgAfter['prep'] === 0
    && $cfgAfter['cook'] === 0 && $cfgAfter['serve'] === 0 && $cfgAfter['return'] === 0
    && $cfgAfter['version'] > $cfgBase['version']
    && count($routesAfter) === 1 && (string)$routesAfter[0]['stage'] === 'prep'
    && (int)$routesAfter[0]['stall_id'] === $S1 && (int)$routesAfter[0]['printer_id'] === $P1
    && (string)($devAfter['name'] ?? '') === 'M4-R1 原子保存成功',
    json_encode(['resp' => $r, 'cfg' => $cfgAfter, 'routes' => $routesAfter, 'device' => $devAfter], JSON_UNESCAPED_UNICODE));
check('P1-02 成功保存后才写操作日志', $kdsLogCount() === $logBase + 1,
    'before=' . $logBase . ' after=' . $kdsLogCount());
evidence('m4_r1_p1_02_atomic', [
    'cfg_before' => $cfgBase, 'cfg_after' => $cfgAfter,
    'device_before' => $deviceBase, 'device_after' => $devAfter,
    'routes_before' => $routesBase, 'routes_after' => $routesAfter,
    'log_before' => $logBase, 'log_after' => $kdsLogCount(),
]);

// =====================================================================
// M4-R1 P2-01：打印机保存与档口关联完整事务
// =====================================================================
echo "\n=== M4-R1 P2-01 打印机保存事务 ===\n";
$P11 = $printer('原子打印机', '厨打机', '192.0.2.31:9100');
$r = $stallSave('原子档口', 'R11', []);
$S11 = $stallIdOf('原子档口');
$p11Before = row($pdo, 'SELECT id,name,is_default,enabled,address FROM tbl_printers WHERE id=:i', [':i' => $P11]);
$s11Before = row($pdo, 'SELECT printer_id,printer_no,printer_status FROM tbl_stalls WHERE id=:i', [':i' => $S11]);
$defaultBefore = (int)scalar($pdo, 'SELECT id FROM tbl_printers WHERE shop_code=:c AND is_default=1 AND enabled=1 ORDER BY id LIMIT 1', [':c' => SHOP]);
$printerLogBefore = (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_op_logs WHERE action='修改打印机' AND target=:t", [':t' => '回滚改名']);

$pdo->exec('DROP TRIGGER IF EXISTS `m4r1_fail_map`');
$mapTriggerOk = true;
try {
    $pdo->exec("CREATE TRIGGER `m4r1_fail_map` BEFORE INSERT ON `stall_printer_map`
        FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M4R1 forced map failure'");
} catch (Throwable $e) {
    $mapTriggerOk = false;
    echo 'map trigger create error: ' . $e->getMessage() . "\n";
}
$r = $mapTriggerOk ? $ctl->tPrinterSave([
    'id' => $P11, 'name' => '回滚改名', 'type' => '厨打机', 'connection' => '网口',
    'address' => '192.0.2.31:9100', 'enabled' => true, 'isDefault' => true, 'stallIds' => [$S11],
]) : ['code' => 0, 'message' => 'trigger unavailable'];
$p11AfterFail = row($pdo, 'SELECT id,name,is_default,enabled,address FROM tbl_printers WHERE id=:i', [':i' => $P11]);
$s11AfterFail = row($pdo, 'SELECT printer_id,printer_no,printer_status FROM tbl_stalls WHERE id=:i', [':i' => $S11]);
$defaultAfterFail = (int)scalar($pdo, 'SELECT id FROM tbl_printers WHERE shop_code=:c AND is_default=1 AND enabled=1 ORDER BY id LIMIT 1', [':c' => SHOP]);
check('P2-01 映射失败：打印机/默认机/主打印机/映射全部回滚',
    $mapTriggerOk && ($r['code'] ?? 0) === 500
    && $p11AfterFail === $p11Before && $s11AfterFail === $s11Before
    && $defaultAfterFail === $defaultBefore
    && (int)scalar($pdo, 'SELECT COUNT(*) FROM stall_printer_map WHERE shop_code=:c AND printer_id=:p', [':c' => SHOP, ':p' => $P11]) === 0,
    json_encode(['trigger' => $mapTriggerOk, 'resp' => $r, 'p_before' => $p11Before,
        'p_after' => $p11AfterFail, 's_before' => $s11Before, 's_after' => $s11AfterFail,
        'default_before' => $defaultBefore, 'default_after' => $defaultAfterFail], JSON_UNESCAPED_UNICODE));
check('P2-01 失败不写操作日志',
    (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_op_logs WHERE action='修改打印机' AND target=:t", [':t' => '回滚改名']) === $printerLogBefore);

// 新增打印机 + 映射失败：新增行也回滚
$r = $mapTriggerOk ? $ctl->tPrinterSave([
    'name' => '回滚新增打印机', 'type' => '厨打机', 'connection' => '网口',
    'address' => '192.0.2.32:9100', 'enabled' => true, 'stallIds' => [$S11],
]) : ['code' => 0, 'message' => 'trigger unavailable'];
check('P2-01 新增打印机映射失败：不残留打印机/映射',
    $mapTriggerOk && ($r['code'] ?? 0) === 500
    && (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_printers WHERE shop_code=:c AND name=:n', [':c' => SHOP, ':n' => '回滚新增打印机']) === 0
    && (int)scalar($pdo, 'SELECT COUNT(*) FROM stall_printer_map WHERE shop_code=:c AND stall_id=:s', [':c' => SHOP, ':s' => $S11]) === 0,
    json_encode($r, JSON_UNESCAPED_UNICODE));
$pdo->exec('DROP TRIGGER IF EXISTS `m4r1_fail_map`');

$r = $ctl->tPrinterSave([
    'id' => $P11, 'name' => '成功关联', 'type' => '厨打机', 'connection' => '网口',
    'address' => '192.0.2.31:9100', 'enabled' => true, 'stallIds' => [$S11],
]);
$p11Ok = row($pdo, 'SELECT name FROM tbl_printers WHERE id=:i', [':i' => $P11]);
$s11Ok = row($pdo, 'SELECT printer_id,printer_no FROM tbl_stalls WHERE id=:i', [':i' => $S11]);
check('P2-01 无故障时打印机+映射+主打印机同事务成功',
    ($r['code'] ?? 0) === 200 && (string)($p11Ok['name'] ?? '') === '成功关联'
    && (int)($s11Ok['printer_id'] ?? 0) === $P11 && (string)($s11Ok['printer_no'] ?? '') === '成功关联'
    && (int)scalar($pdo, 'SELECT COUNT(*) FROM stall_printer_map WHERE shop_code=:c AND printer_id=:p AND stall_id=:s',
        [':c' => SHOP, ':p' => $P11, ':s' => $S11]) === 1,
    json_encode(['resp' => $r, 'printer' => $p11Ok, 'stall' => $s11Ok], JSON_UNESCAPED_UNICODE));
check('P2-01 成功提交后才写操作日志',
    (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_op_logs WHERE action='修改打印机' AND target=:t", [':t' => '成功关联']) === 1);
evidence('m4_r1_p2_01_atomic', [
    'printer_before' => $p11Before, 'printer_after_fail' => $p11AfterFail,
    'stall_before' => $s11Before, 'stall_after_fail' => $s11AfterFail,
    'default_before' => $defaultBefore, 'default_after_fail' => $defaultAfterFail,
    'success_printer' => $p11Ok, 'success_stall' => $s11Ok,
    'map_trigger' => $mapTriggerOk,
]);

// =====================================================================
// 汇总
// =====================================================================
echo "\nB5_M4_TESTS PASS={$passCount} FAIL={$failCount}\n";
if ($failCount === 0) {
    $base->exec('DROP DATABASE IF EXISTS `' . TEST_DB . '`');
    echo "TEST_DB_DROPPED " . TEST_DB . "\n";
    exit(0);
}
echo "TEST_DB_KEPT " . TEST_DB . " (diagnostics)\n";
exit(1);
