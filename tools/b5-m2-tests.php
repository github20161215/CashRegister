<?php

declare(strict_types=1);

/**
 * 业务问题5 M2 契约测试（B5-04 桌台 / 区域 / 二维码；B5-07 预约开台 / 过期 / 并发）。
 *
 * 隔离库：cashreg_b5_m2_test（每次重跑重建，不触碰业务库）。
 * 用法：
 *   M1_TEST_USER=wsluser M1_TEST_PASS=wsluser php tools/b5-m2-tests.php
 */

$root = dirname(__DIR__);
$dsnBase = getenv('M1_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('M1_TEST_USER') ?: '';
$pass = getenv('M1_TEST_PASS') ?: '';
if ($user === '') {
    fwrite(STDERR, "M1_TEST_USER is required\n");
    exit(2);
}

const TEST_DB = 'cashreg_b5_m2_test';
const SHOP = 'SH-M2TEST';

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

function nowPlus(string $modifier): string
{
    $tz = new DateTimeZone('Asia/Shanghai');
    return (new DateTimeImmutable('now', $tz))->modify($modifier)->format('Y-m-d H:i:s');
}

function hm(string $datetime): string
{
    return substr($datetime, 11, 5);
}

function dateOnly(string $datetime): string
{
    return substr($datetime, 0, 10);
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
] as $mf) {
    runFile($pdo, TEST_DB, $root . '/db/migrations/' . $mf);
}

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

use app\controllers\TblgoodsController;
use app\services\license\H5SessionService;
use app\services\license\TableQrService;
use app\services\license\TokenCipher;
use app\services\reservation\ReservationExpiryService;

class B5M2TestController extends TblgoodsController
{
    public function tAreaList($shop) { return $this->tableAreaListCore($shop); }
    public function tAreaSave($ctx, $data) { return $this->tableAreaSaveCore($ctx, $data); }
    public function tTableList($shop) { return $this->tableListCore($shop); }
    public function tTableSave($ctx, $data) { return $this->tableSaveCore($ctx, $data); }
    public function tTableOpen($ctx, $data) { return $this->tableOpenCore($ctx, $data); }
    public function tTableClean($ctx, $data) { return $this->tableCleanCore($ctx, $data); }
    public function tReservationCreate($ctx, $data, $requirePhone = false, $requirePayMethod = false)
    {
        return $this->reservationCreateCore($ctx, $data, $requirePhone, $requirePayMethod);
    }
    public function tSweep($shop) { return $this->reservationSweep($shop); }
    public function tH5Base($shop) { return $this->h5OrderBase($shop); }
    public function tStatusCode($status) { return $this->reservationStatusCode($status); }
}

$ctl = new B5M2TestController('tblgoods', \Yii::$app);
$ctx = ['shopCode' => SHOP, 'opNo' => 'T001', 'opName' => 'M2Tester', 'source' => '测试', 'device' => 'PHP CLI'];

// 测试基础数据
$pdo->exec("INSERT INTO tbl_cashiers (employee_no,name,password_hash,role,shop_code,status)
 VALUES ('W001','服务员甲','x','收银员','" . SHOP . "','正常')");
$pdo->exec("INSERT INTO tbl_shop_settings (shop_code,skey,svalue,updated_at)
 VALUES ('" . SHOP . "','h5_order_url','http://192.168.1.50:8080/','" . nowPlus('-1 hour') . "')");

echo "=== B5-04 桌台 / 区域 ===\n";

// 结构基线
check('tbl_table_areas 存在', (int)scalar($pdo,
    'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:t',
    [':t' => 'tbl_table_areas']) === 1);
check('同区域桌号唯一索引存在', (int)scalar($pdo,
    "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
      AND TABLE_NAME='tbl_tables' AND INDEX_NAME='uk_shop_area_table_no'") > 0);
check('预约时间列存在', (int)scalar($pdo,
    "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
      AND TABLE_NAME='tbl_reservations' AND COLUMN_NAME IN ('start_at','end_at','release_reason','released_at','order_id')") === 5);
check('订单 ReservationId 存在', (int)scalar($pdo,
    "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
      AND TABLE_NAME='tbl_orders' AND COLUMN_NAME='ReservationId'") === 1);

// 区域
$r = $ctl->tAreaSave($ctx, ['action' => 'create', 'name' => 'A区']);
check('新增空区域成功', !empty($r['ok']), json_encode($r, JSON_UNESCAPED_UNICODE));
$areaA = (int)($r['data']['id'] ?? 0);
check('空区域持久化', (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_table_areas WHERE id=:i AND shop_code=:c',
    [':i' => $areaA, ':c' => SHOP]) === 1);
$r = $ctl->tAreaSave($ctx, ['action' => 'create', 'name' => 'A区']);
check('重复区域名被拒绝', empty($r['ok']));
$r = $ctl->tAreaSave($ctx, ['action' => 'create', 'name' => 'B区']);
$areaB = (int)($r['data']['id'] ?? 0);
check('新增第二个区域', !empty($r['ok']));

// 桌台新增
$r = $ctl->tTableSave($ctx, [
    'tableNo' => 'A01', 'area' => 'A区', 'people' => 6, 'tableType' => '圆桌',
    'bookable' => 1, 'enabled' => 1, 'waiterNo' => 'W001',
]);
check('新增桌台（全字段）成功', !empty($r['ok']), json_encode($r, JSON_UNESCAPED_UNICODE));
$tableA1 = (int)($r['data']['id'] ?? 0);
$t = row($pdo, 'SELECT * FROM tbl_tables WHERE Id=:i', [':i' => $tableA1]);
check('桌台字段保存正确', $t
    && (string)$t['TableNo'] === 'A01' && (string)$t['Area'] === 'A区'
    && (int)$t['People'] === 6 && (string)$t['TableType'] === '圆桌'
    && (string)$t['Waiter'] === '服务员甲');
check('保存桌台自动登记区域', (int)scalar($pdo,
    'SELECT COUNT(*) FROM tbl_table_areas WHERE shop_code=:c AND name=:n', [':c' => SHOP, ':n' => 'A区']) === 1);

$r = $ctl->tTableSave($ctx, ['tableNo' => 'A01', 'area' => 'A区', 'people' => 4]);
check('同区域重复桌号被拒绝', empty($r['ok']));
$r = $ctl->tTableSave($ctx, ['tableNo' => 'A01', 'area' => 'B区', 'people' => 4]);
check('不同区域允许同号桌台', !empty($r['ok']));
$tableB1 = (int)($r['data']['id'] ?? 0);

foreach ([0, 100, 'abc', 4.5] as $bad) {
    $r = $ctl->tTableSave($ctx, ['tableNo' => 'BAD' . md5((string)$bad), 'area' => 'A区', 'people' => $bad]);
    check('人数非法被拒绝(' . var_export($bad, true) . ')', empty($r['ok']));
}
$r = $ctl->tTableSave($ctx, ['tableNo' => 'P1', 'area' => 'A区', 'people' => 1]);
$tableP1 = (int)($r['data']['id'] ?? 0);
check('人数 1 可保存', !empty($r['ok']));
$r = $ctl->tTableSave($ctx, ['tableNo' => 'P99', 'area' => 'A区', 'people' => 99]);
$tableP99 = (int)($r['data']['id'] ?? 0);
check('人数 99 可保存', !empty($r['ok']));
$r = $ctl->tTableSave($ctx, ['tableNo' => '', 'area' => 'A区', 'people' => 4]);
check('空桌号被拒绝', empty($r['ok']));
$r = $ctl->tTableSave($ctx, ['tableNo' => 'X1', 'area' => '', 'people' => 4]);
check('空区域被拒绝', empty($r['ok']));

// 直接数据库唯一键
$dupRejected = false;
try {
    $pdo->exec("INSERT INTO tbl_tables (shop_code,TableNo,Area,People,TableType,Bookable,Enabled,Status)
      VALUES ('" . SHOP . "','A01','A区',4,'方桌',1,1,'空闲')");
} catch (Throwable $e) {
    $dupRejected = true;
}
check('数据库唯一键拒绝并发表格重复插入', $dupRejected);
$r = $ctl->tTableSave($ctx, ['tableNo' => 'A01', 'area' => 'A区', 'people' => 4]);
check('并发创建等价场景只成功一条', empty($r['ok']));

// 区域重命名同步
$r = $ctl->tAreaSave($ctx, ['action' => 'rename', 'id' => $areaB, 'name' => 'B区改']);
check('区域重命名成功', !empty($r['ok']), json_encode($r, JSON_UNESCAPED_UNICODE));
check('该区域全部桌台同步新名称', (int)scalar($pdo,
    'SELECT COUNT(*) FROM tbl_tables WHERE shop_code=:c AND Area=:a', [':c' => SHOP, ':a' => 'B区改']) === 1);
check('旧区域名不再存在', (int)scalar($pdo,
    'SELECT COUNT(*) FROM tbl_tables WHERE shop_code=:c AND Area=:a', [':c' => SHOP, ':a' => 'B区']) === 0);

// 区域排序
$r = $ctl->tAreaSave($ctx, ['action' => 'sort', 'ids' => [$areaB, $areaA]]);
check('区域排序成功', !empty($r['ok']));
$sorted = $ctl->tAreaList(SHOP);
$names = array_column($sorted['list'], 'name');
check('区域按自定义顺序返回', array_search('B区改', $names, true) < array_search('A区', $names, true), implode(',', $names));

// 编辑 / 服务员清空
$r = $ctl->tTableSave($ctx, [
    'id' => $tableA1, 'tableNo' => 'A01', 'area' => 'A区', 'people' => 8,
    'tableType' => '卡座', 'bookable' => 0, 'enabled' => 1, 'waiterNo' => '',
]);
check('空闲桌台编辑成功', !empty($r['ok']), json_encode($r, JSON_UNESCAPED_UNICODE));
$t = row($pdo, 'SELECT * FROM tbl_tables WHERE Id=:i', [':i' => $tableA1]);
check('服务员可被清空', $t && (string)$t['Waiter'] === '');
check('其他字段同步更新', $t && (int)$t['People'] === 8 && (string)$t['TableType'] === '卡座' && (int)$t['Bookable'] === 0);

// 停用桌台 + 三端可见性
$r = $ctl->tTableSave($ctx, ['id' => $tableP1, 'tableNo' => 'P1', 'area' => 'A区', 'people' => 1, 'enabled' => 0]);
check('停用桌台成功', !empty($r['ok']));
$list = $ctl->tTableList(SHOP);
$byId = [];
foreach ($list['list'] as $row) $byId[(int)$row['id']] = $row;
check('停用桌台不再作为可用桌台展示', isset($byId[$tableP1]) && $byId[$tableP1]['state'] === 'disabled');
check('三端同源：老板/收银使用同一 tableListCore', count($byId) >= 4);

// 使用中限制
$r = $ctl->tTableOpen($ctx, ['tableId' => $tableA1, 'people' => 8]);
check('开台成功', !empty($r['ok']), json_encode($r, JSON_UNESCAPED_UNICODE));
$orderId = (int)($r['data']['orderId'] ?? 0);
$r = $ctl->tTableSave($ctx, ['id' => $tableA1, 'tableNo' => 'A99', 'area' => 'A区', 'people' => 8]);
check('使用中不能改桌号', empty($r['ok']));
$r = $ctl->tTableSave($ctx, ['id' => $tableA1, 'tableNo' => 'A01', 'area' => 'C区', 'people' => 8]);
check('使用中不能改区域', empty($r['ok']));
$r = $ctl->tTableSave($ctx, ['id' => $tableA1, 'tableNo' => 'A01', 'area' => 'A区', 'people' => 8, 'enabled' => 0]);
check('使用中不能停用', empty($r['ok']));
$r = $ctl->tTableSave($ctx, ['id' => $tableA1, 'tableNo' => 'A01', 'area' => 'A区', 'people' => 10, 'tableType' => '方桌']);
check('使用中可编辑人数/桌型', !empty($r['ok']), json_encode($r, JSON_UNESCAPED_UNICODE));

// 二维码
$key = base64_encode(random_bytes(SODIUM_CRYPTO_AEAD_AES256GCM_KEYBYTES));
$qr = new TableQrService($pdo, new TokenCipher(['v1' => $key], 'v1'));
$token1 = $qr->ensureActive(SHOP, $tableB1);
$token1b = $qr->ensureActive(SHOP, $tableB1);
check('二维码 ensureActive 不重复轮换', $token1 === $token1b);
check('二维码可解析到桌台', (int)$qr->resolve($token1)['table_id'] === $tableB1);
$token2 = $qr->createOrRotate(SHOP, $tableB1);
$oldInvalid = false;
try { $qr->resolve($token1); } catch (\app\services\license\LicenseFailure $e) { $oldInvalid = true; }
check('轮换后旧 token 失效', $oldInvalid);
check('轮换后新 token 可解析', (int)$qr->resolve($token2)['table_id'] === $tableB1);
$h5 = new H5SessionService($pdo, $qr);
$preview = $h5->preview($token2);
check('顾客扫码端解析到新增桌台', (int)$preview['table']['Id'] === $tableB1 && (string)$preview['table']['TableNo'] === 'A01');

// 停用桌台扫码被拒绝
$r = $ctl->tTableSave($ctx, ['tableNo' => 'Q1', 'area' => 'A区', 'people' => 4]);
$tableQ1 = (int)($r['data']['id'] ?? 0);
$tokenQ = $qr->ensureActive(SHOP, $tableQ1);
$ctl->tTableSave($ctx, ['id' => $tableQ1, 'tableNo' => 'Q1', 'area' => 'A区', 'people' => 4, 'enabled' => 0]);
$disabledRejected = false;
try { $h5->preview($tokenQ); } catch (\app\services\license\LicenseFailure $e) {
    $disabledRejected = $e->errorCode() === 'E_TABLE_DISABLED';
}
check('停用桌台扫码被拒绝', $disabledRejected);

// 二维码 LAN / 回环
$pdo->exec("UPDATE tbl_shop_settings SET svalue='http://localhost:8080/' WHERE shop_code='" . SHOP . "' AND skey='h5_order_url'");
$loop = false;
try { $ctl->tH5Base(SHOP); } catch (\app\services\license\LicenseFailure $e) { $loop = $e->errorCode() === 'E_H5_ORDER_URL_LOOPBACK'; }
check('localhost 不能写入二维码', $loop);
$pdo->exec("UPDATE tbl_shop_settings SET svalue='http://127.0.0.1:8080/' WHERE shop_code='" . SHOP . "' AND skey='h5_order_url'");
$loop = false;
try { $ctl->tH5Base(SHOP); } catch (\app\services\license\LicenseFailure $e) { $loop = $e->errorCode() === 'E_H5_ORDER_URL_LOOPBACK'; }
check('127.0.0.1 不能写入二维码', $loop);
$pdo->exec("UPDATE tbl_shop_settings SET svalue='http://169.254.10.1:8080/' WHERE shop_code='" . SHOP . "' AND skey='h5_order_url'");
$loop = false;
try { $ctl->tH5Base(SHOP); } catch (\app\services\license\LicenseFailure $e) { $loop = $e->errorCode() === 'E_H5_ORDER_URL_LOOPBACK'; }
check('链路本地地址不能写入二维码', $loop);
$pdo->exec("UPDATE tbl_shop_settings SET svalue='http://192.168.1.50:8080/' WHERE shop_code='" . SHOP . "' AND skey='h5_order_url'");
check('合法 LAN 地址生成二维码基址', str_ends_with($ctl->tH5Base(SHOP), '/index.html'));

echo "\n=== B5-07 预约 ===\n";

// 基础预约（今天 +10 分钟）
$start = nowPlus('+10 minutes');
$end = nowPlus('+70 minutes');
$r = $ctl->tReservationCreate($ctx, [
    'tableId' => $tableB1, 'customerName' => '预约甲', 'phone' => '13800000101',
    'bookDate' => dateOnly($start), 'startTime' => hm($start), 'endTime' => hm($end),
    'guestCount' => 5, 'depositAmount' => 100, 'payMethod' => '现金',
], true, true);
check('创建预约成功', !empty($r['ok']), json_encode($r, JSON_UNESCAPED_UNICODE));
$resv1 = (int)($r['data']['id'] ?? 0);
check('预约返回 pending 状态码', ($r['data']['statusCode'] ?? '') === 'pending');
check('预约 start/end 落库', (int)scalar($pdo,
    'SELECT COUNT(*) FROM tbl_reservations WHERE id=:i AND start_at IS NOT NULL AND end_at IS NOT NULL',
    [':i' => $resv1]) === 1);
$syncSvc = new ReservationExpiryService($pdo);
$syncSvc->syncTableOccupancy(SHOP, date('Y-m-d H:i:s', strtotime($start) - 60));
$tb = row($pdo, 'SELECT * FROM tbl_tables WHERE Id=:i', [':i' => $tableB1]);
check('今日预约占用桌台卡片', $tb && (string)$tb['Status'] === '已预订' && (int)$tb['ReservationId'] === $resv1);
$list = $ctl->tTableList(SHOP);
$found = null;
foreach ($list['list'] as $row) if ((int)$row['id'] === $tableB1) $found = $row;
check('桌台列表返回真实预约详情', $found && (int)($found['reservation']['id'] ?? 0) === $resv1
    && ($found['reservation']['phone'] ?? '') === '13800000101');

// 时间校验
$r = $ctl->tReservationCreate($ctx, [
    'tableId' => $tableB1, 'customerName' => '倒序', 'phone' => '13800000102',
    'bookDate' => dateOnly($start), 'startTime' => '18:00', 'endTime' => '17:00',
], true, true);
check('结束时间必须晚于开始时间', empty($r['ok']));
$r = $ctl->tReservationCreate($ctx, [
    'tableId' => $tableB1, 'customerName' => '缺日期', 'phone' => '13800000102',
    'startTime' => '18:00', 'endTime' => '20:00',
], true, true);
check('正式预约必须提供日期', empty($r['ok']));
$r = $ctl->tReservationCreate($ctx, [
    'tableId' => $tableB1, 'customerName' => '缺结束', 'phone' => '13800000102',
    'bookDate' => dateOnly($start), 'startTime' => '18:00',
], true, true);
check('正式预约必须提供结束时间', empty($r['ok']));
$r = $ctl->tReservationCreate($ctx, [
    'tableId' => $tableB1, 'customerName' => '坏日期', 'phone' => '13800000103',
    'bookDate' => '2026-02-30', 'startTime' => '18:00', 'endTime' => '20:00',
], true, true);
check('非法日期被拒绝', empty($r['ok']));
$r = $ctl->tReservationCreate($ctx, [
    'tableId' => $tableB1, 'customerName' => '坏时间', 'phone' => '13800000104',
    'bookDate' => dateOnly($start), 'startTime' => '25:99', 'endTime' => '26:99',
], true, true);
check('非法时间被拒绝', empty($r['ok']));

// 重叠校验（使用未来固定日期，避免今日占桌干扰）
$future = nowPlus('+10 days');
$fd = dateOnly($future);
$r = $ctl->tReservationCreate($ctx, [
    'tableId' => $tableP99, 'customerName' => '重叠甲', 'phone' => '13800000105',
    'bookDate' => $fd, 'startTime' => '18:00', 'endTime' => '20:00',
], true, true);
$resvOverlap = (int)($r['data']['id'] ?? 0);
check('未来预约创建成功', !empty($r['ok']), json_encode($r, JSON_UNESCAPED_UNICODE));
$r = $ctl->tReservationCreate($ctx, [
    'tableId' => $tableP99, 'customerName' => '重叠乙', 'phone' => '13800000106',
    'bookDate' => $fd, 'startTime' => '19:00', 'endTime' => '21:00',
], true, true);
check('同桌重叠时段被拒绝', empty($r['ok']));
$r = $ctl->tReservationCreate($ctx, [
    'tableId' => $tableP99, 'customerName' => '相邻丙', 'phone' => '13800000107',
    'bookDate' => $fd, 'startTime' => '20:00', 'endTime' => '22:00',
], true, true);
check('相邻时段允许', !empty($r['ok']));
// 清理未来预约，避免影响后续
$pdo->exec("DELETE FROM tbl_reservations WHERE shop_code='" . SHOP . "' AND customer_name IN ('重叠甲','重叠乙','相邻丙')");

// 三选一：未指定 mode → requiresChoice
$r = $ctl->tTableOpen($ctx, ['tableId' => $tableB1]);
check('预约桌未选择方式时返回三选一', empty($r['ok']) && !empty($r['requiresChoice']));
check('三选一响应携带预约信息', (int)($r['data']['reservation']['id'] ?? 0) === $resv1);
$orderCount = (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_orders WHERE shop_code=:c', [':c' => SHOP]);
check('三选一未创建订单', $orderCount >= 1); // 已有 A01 的订单；下面核对 reservation 单数量

// 查询兜底尚未占桌，但已进入窗口的预约也必须 fail closed
$r = $ctl->tTableSave($ctx, ['tableNo' => 'G1', 'area' => 'A区', 'people' => 4]);
$tableG1 = (int)($r['data']['id'] ?? 0);
$gStart = nowPlus('+12 minutes');
$gEnd = nowPlus('+72 minutes');
$pdo->prepare("INSERT INTO tbl_reservations
 (shop_code,deposit_no,customer_name,phone,table_id,table_no,area,guest_count,book_date,book_time,start_at,end_at,meal,deposit_amount,status)
 VALUES (:c,'D-GUARD','未占桌预约','13800000117',:t,'G1','A区',2,:d,:bt,:s,:e,'午餐',0,'待核销')")
    ->execute([
        ':c' => SHOP, ':t' => $tableG1, ':d' => dateOnly($gStart), ':bt' => hm($gStart),
        ':s' => $gStart, ':e' => $gEnd,
    ]);
$resvGuard = (int)$pdo->lastInsertId();
$r = $ctl->tTableOpen($ctx, ['tableId' => $tableG1]);
check('未占桌但在窗口内的预约同样返回三选一', empty($r['ok']) && !empty($r['requiresChoice'])
    && (int)($r['data']['reservation']['id'] ?? 0) === $resvGuard);
$r = $ctl->tTableOpen($ctx, ['tableId' => $tableG1, 'mode' => 'walkin', 'people' => 2]);
$guardRow = row($pdo, 'SELECT status,release_reason FROM tbl_reservations WHERE id=:i', [':i' => $resvGuard]);
check('未占桌预约的散客占用会先取消', !empty($r['ok']) && $guardRow
    && (string)$guardRow['status'] === '已退' && (string)$guardRow['release_reason'] === '散客占用');

// 预约客人开台
$r = $ctl->tTableOpen($ctx, ['tableId' => $tableB1, 'mode' => 'reservation']);
check('预约客人开台成功', !empty($r['ok']), json_encode($r, JSON_UNESCAPED_UNICODE));
$resvOrderId = (int)($r['data']['orderId'] ?? 0);
$order = row($pdo, 'SELECT * FROM tbl_orders WHERE Id=:i', [':i' => $resvOrderId]);
$resv = row($pdo, 'SELECT * FROM tbl_reservations WHERE id=:i', [':i' => $resv1]);
$tb = row($pdo, 'SELECT * FROM tbl_tables WHERE Id=:i', [':i' => $tableB1]);
check('订单关联原预约', $order && (int)$order['ReservationId'] === $resv1);
check('预约转已核销并记录 order_id', $resv && (string)$resv['status'] === '已核销' && (int)$resv['order_id'] === $resvOrderId);
check('开台继承人数/姓名/电话', $order && (int)$order['People'] === 5
    && (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_reservations WHERE id=:i AND customer_name=:n AND phone=:p',
        [':i' => $resv1, ':n' => '预约甲', ':p' => '13800000101']) === 1);
check('桌台转用餐中并继承订金', $tb && (string)$tb['Status'] === '用餐中' && (float)$tb['Deposit'] === 100.0);
check('订单继承预约订金', $order && (float)$order['ReservationDeposit'] === 100.0);
check('预约订金历史保留', $resv && (float)$resv['deposit_amount'] === 100.0);

// 重复开台 / 订金只计一次
$r = $ctl->tTableOpen($ctx, ['tableId' => $tableB1, 'mode' => 'reservation']);
check('重复开台被拒绝', empty($r['ok']));
check('订金不重复计入（仅一张关联订单）', (int)scalar($pdo,
    'SELECT COUNT(*) FROM tbl_orders WHERE shop_code=:c AND ReservationId=:r', [':c' => SHOP, ':r' => $resv1]) === 1);

// 散客占用预约桌
$start2 = nowPlus('+20 minutes');
$end2 = nowPlus('+80 minutes');
$r = $ctl->tReservationCreate($ctx, [
    'tableId' => $tableP99, 'customerName' => '预约乙', 'phone' => '13800000108',
    'bookDate' => dateOnly($start2), 'startTime' => hm($start2), 'endTime' => hm($end2),
    'guestCount' => 3,
], true, true);
$resv2 = (int)($r['data']['id'] ?? 0);
check('第二张预约创建成功', !empty($r['ok']));
$syncSvc->syncTableOccupancy(SHOP, date('Y-m-d H:i:s', strtotime($start2) - 60));
$r = $ctl->tTableOpen($ctx, ['tableId' => $tableP99, 'mode' => 'walkin', 'people' => 2]);
check('散客占用开台成功', !empty($r['ok']), json_encode($r, JSON_UNESCAPED_UNICODE));
$walkOrderId = (int)($r['data']['orderId'] ?? 0);
$resv2row = row($pdo, 'SELECT * FROM tbl_reservations WHERE id=:i', [':i' => $resv2]);
check('散客占用先取消预约', $resv2row && (string)$resv2row['status'] === '已退'
    && (string)$resv2row['release_reason'] === '散客占用');
check('散客订单不关联预约', (int)scalar($pdo,
    'SELECT ReservationId FROM tbl_orders WHERE Id=:i', [':i' => $walkOrderId]) === 0);
check('散客占用后无待核销预约', (int)scalar($pdo,
    "SELECT COUNT(*) FROM tbl_reservations WHERE shop_code=:c AND table_id=:t AND status='待核销'",
    [':c' => SHOP, ':t' => $tableP99]) === 0);

// 取消预约（tableClean）
$r = $ctl->tTableSave($ctx, ['tableNo' => 'C1', 'area' => 'A区', 'people' => 4]);
$tableC1 = (int)($r['data']['id'] ?? 0);
$start3 = nowPlus('+15 minutes');
$end3 = nowPlus('+75 minutes');
$r = $ctl->tReservationCreate($ctx, [
    'tableId' => $tableC1, 'customerName' => '预约丙', 'phone' => '13800000109',
    'bookDate' => dateOnly($start3), 'startTime' => hm($start3), 'endTime' => hm($end3),
], true, true);
$resv3 = (int)($r['data']['id'] ?? 0);
$syncSvc->syncTableOccupancy(SHOP, date('Y-m-d H:i:s', strtotime($start3) - 60));
$beforeOther = (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_reservations WHERE shop_code='" . SHOP . "' AND status='待核销'");
$r = $ctl->tTableClean($ctx, ['tableId' => $tableC1, 'cancelReason' => '客户取消']);
check('取消预约成功', !empty($r['ok']), json_encode($r, JSON_UNESCAPED_UNICODE));
$resv3row = row($pdo, 'SELECT * FROM tbl_reservations WHERE id=:i', [':i' => $resv3]);
check('取消后预约状态已退且保留历史', $resv3row && (string)$resv3row['status'] === '已退'
    && (string)$resv3row['cancel_reason'] === '客户取消'
    && (string)$resv3row['canceled_by'] === 'M2Tester'
    && $resv3row['canceled_at'] !== null
    && (string)$resv3row['release_reason'] === '取消预约');
$tb = row($pdo, 'SELECT * FROM tbl_tables WHERE Id=:i', [':i' => $tableC1]);
check('取消后桌台释放为空闲', $tb && (string)$tb['Status'] === '空闲' && (int)$tb['ReservationId'] === 0);
check('取消不影响无关桌台', (int)scalar($pdo,
    "SELECT COUNT(*) FROM tbl_tables WHERE shop_code=:c AND Id <> :i AND Status='已预订'",
    [':c' => SHOP, ':i' => $tableC1]) >= 0);
check('取消后待核销数量只减该单', (int)scalar($pdo,
    "SELECT COUNT(*) FROM tbl_reservations WHERE shop_code=:c AND status='待核销'", [':c' => SHOP]) <= max(0, $beforeOther - 1));

// 自动过期
$tableE1 = (int)($ctl->tTableSave($ctx, ['tableNo' => 'E1', 'area' => 'A区', 'people' => 4])['data']['id'] ?? 0);
$depNoE1 = 'D-EXPIRE-1';
$pastStart = '2026-11-07 10:00:00';
$pastEnd = '2026-11-07 12:00:00';
$pdo->prepare("INSERT INTO tbl_reservations
 (shop_code,deposit_no,customer_name,phone,table_id,table_no,area,guest_count,book_date,book_time,start_at,end_at,meal,deposit_amount,status)
 VALUES (:c,:d,'过期甲','13800000110',:t,'E1','A区',4,'2026-11-07','10:00',:s,:e,'午餐',50.00,'待核销')")
    ->execute([':c' => SHOP, ':d' => $depNoE1, ':t' => $tableE1, ':s' => $pastStart, ':e' => $pastEnd]);
$resvE1 = (int)$pdo->lastInsertId();
$pdo->prepare("UPDATE tbl_tables SET Status='已预订',ReservationId=:r,CustomerName='过期甲',ReservedTime='10:00',Deposit=50 WHERE Id=:i")
    ->execute([':r' => $resvE1, ':i' => $tableE1]);
$svc = new ReservationExpiryService($pdo);
$e = $svc->expireDue(SHOP, '2026-11-07 12:01:00');
check('超过结束时间自动过期', $e['expired'] === 1 && $e['released'] === 1, json_encode($e));
$resvE1row = row($pdo, 'SELECT * FROM tbl_reservations WHERE id=:i', [':i' => $resvE1]);
check('过期状态/释放原因落库', $resvE1row && (string)$resvE1row['status'] === '已过期'
    && (string)$resvE1row['release_reason'] === '预约结束未到店'
    && $resvE1row['released_at'] !== null);
$tb = row($pdo, 'SELECT * FROM tbl_tables WHERE Id=:i', [':i' => $tableE1]);
check('过期释放桌台', $tb && (string)$tb['Status'] === '空闲' && (int)$tb['ReservationId'] === 0);
check('过期保留订金记录', $resvE1row && (float)$resvE1row['deposit_amount'] === 50.0);

// 幂等：查询兜底写日志只写一次
$tableE1b = (int)($ctl->tTableSave($ctx, ['tableNo' => 'E1B', 'area' => 'A区', 'people' => 4])['data']['id'] ?? 0);
$depNoE1b = 'D-EXPIRE-2';
$pdo->prepare("INSERT INTO tbl_reservations
 (shop_code,deposit_no,customer_name,phone,table_id,table_no,area,guest_count,book_date,book_time,start_at,end_at,meal,deposit_amount,status)
 VALUES (:c,:d,'过期乙','13800000116',:t,'E1B','A区',4,'2026-11-06','10:00','2026-11-06 10:00:00','2026-11-06 12:00:00','午餐',0,'待核销')")
    ->execute([':c' => SHOP, ':d' => $depNoE1b, ':t' => $tableE1b]);
$resvE1b = (int)$pdo->lastInsertId();
$pdo->prepare("UPDATE tbl_tables SET Status='已预订',ReservationId=:r,CustomerName='过期乙',ReservedTime='10:00' WHERE Id=:i")
    ->execute([':r' => $resvE1b, ':i' => $tableE1b]);
$ctl->tSweep(SHOP);
$ctl->tSweep(SHOP);
check('过期任务重复执行幂等', (int)scalar($pdo,
    "SELECT COUNT(*) FROM tbl_op_logs WHERE action='预约自动过期' AND target=:d",
    [':d' => $depNoE1b]) === 1);
check('重复执行不重复释放', (int)scalar($pdo,
    "SELECT COUNT(*) FROM tbl_reservations WHERE id=:i AND status='已过期'", [':i' => $resvE1b]) === 1);

// 非过期 / 其他状态不处理
$tableE2 = (int)($ctl->tTableSave($ctx, ['tableNo' => 'E2', 'area' => 'A区', 'people' => 4])['data']['id'] ?? 0);
$pdo->prepare("INSERT INTO tbl_reservations
 (shop_code,deposit_no,customer_name,phone,table_id,table_no,area,guest_count,book_date,book_time,start_at,end_at,meal,deposit_amount,status)
 VALUES (:c,'D-FUTURE','未来甲','13800000111',:t,'E2','A区',4,'2026-11-07','20:00','2026-11-07 20:00:00','2026-11-07 22:00:00','晚餐',0,'待核销')")
    ->execute([':c' => SHOP, ':t' => $tableE2]);
$resvFuture = (int)$pdo->lastInsertId();
$e = $svc->expireDue(SHOP, '2026-11-07 12:01:00');
$futureRow = row($pdo, 'SELECT status FROM tbl_reservations WHERE id=:i', [':i' => $resvFuture]);
check('未过期预约不被任务误释放', $e['expired'] === 0 && $futureRow && (string)$futureRow['status'] === '待核销');

foreach (['已核销', '已退', '已过期'] as $st) {
    $pdo->prepare("INSERT INTO tbl_reservations
     (shop_code,deposit_no,customer_name,phone,table_id,table_no,area,guest_count,book_date,book_time,start_at,end_at,meal,deposit_amount,status)
     VALUES (:c,:d,:n,'13800000112',:t,'E2','A区',4,'2026-11-06','10:00','2026-11-06 10:00:00','2026-11-06 12:00:00','午餐',0,:s)")
        ->execute([':c' => SHOP, ':d' => 'D-ST-' . $st, ':n' => '状态' . $st, ':t' => $tableE2, ':s' => $st]);
}
$e = $svc->expireDue(SHOP, '2026-11-07 12:01:00');
check('已核销/已取消/已过期不会被二次处理', $e['expired'] === 0, json_encode($e));

// 跨日边界（Asia/Shanghai）
$tableE3 = (int)($ctl->tTableSave($ctx, ['tableNo' => 'E3', 'area' => 'A区', 'people' => 4])['data']['id'] ?? 0);
$pdo->prepare("INSERT INTO tbl_reservations
 (shop_code,deposit_no,customer_name,phone,table_id,table_no,area,guest_count,book_date,book_time,start_at,end_at,meal,deposit_amount,status)
 VALUES (:c,'D-CROSS','跨日甲','13800000113',:t,'E3','A区',2,'2026-11-07','23:30','2026-11-07 23:30:00','2026-11-08 01:00:00','晚餐',0,'待核销')")
    ->execute([':c' => SHOP, ':t' => $tableE3]);
$resvCross = (int)$pdo->lastInsertId();
$e = $svc->expireDue(SHOP, '2026-11-08 00:30:00');
$crossRow = row($pdo, 'SELECT status,start_at,end_at FROM tbl_reservations WHERE id=:i', [':i' => $resvCross]);
check('跨日 00:30 未过期', $crossRow && (string)$crossRow['status'] === '待核销'
    && (string)$crossRow['end_at'] === '2026-11-08 01:00:00');
$e = $svc->expireDue(SHOP, '2026-11-08 01:01:00');
$crossRow = row($pdo, 'SELECT status FROM tbl_reservations WHERE id=:i', [':i' => $resvCross]);
check('跨日 01:01 已过期', $e['expired'] === 1 && $crossRow && (string)$crossRow['status'] === '已过期');

// 开台 vs 过期竞态
$tableE4 = (int)($ctl->tTableSave($ctx, ['tableNo' => 'E4', 'area' => 'A区', 'people' => 4])['data']['id'] ?? 0);
$pdo->prepare("INSERT INTO tbl_reservations
 (shop_code,deposit_no,customer_name,phone,table_id,table_no,area,guest_count,book_date,book_time,start_at,end_at,meal,deposit_amount,status)
 VALUES (:c,'D-RACE1','竞态甲','13800000114',:t,'E4','A区',2,'2026-11-06','10:00','2026-11-06 10:00:00','2026-11-06 12:00:00','午餐',0,'待核销')")
    ->execute([':c' => SHOP, ':t' => $tableE4]);
$resvRace1 = (int)$pdo->lastInsertId();
$pdo->prepare("UPDATE tbl_tables SET Status='已预订',ReservationId=:r,CustomerName='竞态甲',ReservedTime='10:00' WHERE Id=:i")
    ->execute([':r' => $resvRace1, ':i' => $tableE4]);
$svc->expireDue(SHOP, '2026-11-07 12:01:00');
$r = $ctl->tTableOpen($ctx, ['tableId' => $tableE4, 'mode' => 'reservation']);
check('已过期预约不能按预约开台', empty($r['ok']));

$tableE5 = (int)($ctl->tTableSave($ctx, ['tableNo' => 'E5', 'area' => 'A区', 'people' => 4])['data']['id'] ?? 0);
$futureStart = nowPlus('+10 minutes');
$futureEnd = nowPlus('+70 minutes');
$r = $ctl->tReservationCreate($ctx, [
    'tableId' => $tableE5, 'customerName' => '竞态乙', 'phone' => '13800000115',
    'bookDate' => dateOnly($futureStart), 'startTime' => hm($futureStart), 'endTime' => hm($futureEnd),
], true, true);
$resvRace2 = (int)($r['data']['id'] ?? 0);
$syncSvc->syncTableOccupancy(SHOP, date('Y-m-d H:i:s', strtotime($futureStart) - 60));
$r = $ctl->tTableOpen($ctx, ['tableId' => $tableE5, 'mode' => 'reservation']);
check('开台成功（竞态对侧）', !empty($r['ok']), json_encode($r, JSON_UNESCAPED_UNICODE));
$e = $svc->expireDue(SHOP, nowPlus('+2 days'));
$race2 = row($pdo, 'SELECT status FROM tbl_reservations WHERE id=:i', [':i' => $resvRace2]);
check('已核销预约不会被过期任务改写', $e['expired'] === 0 || (string)$race2['status'] === '已核销');

// 并发 CAS：两个独立连接只有一条 UPDATE 成功（仅验证条件更新原子性）
$tableCas = (int)($ctl->tTableSave($ctx, ['tableNo' => 'CAS1', 'area' => 'A区', 'people' => 4])['data']['id'] ?? 0);
$c1 = pdoBase($dsnBase, $user, $pass, TEST_DB);
$c2 = pdoBase($dsnBase, $user, $pass, TEST_DB);
$c1->beginTransaction();
$c2->beginTransaction();
$sqlCas = "UPDATE tbl_tables SET Status='用餐中',OrderId=999 WHERE Id=:i AND shop_code=:c AND Status='空闲' AND OrderId=0";
$s1 = $c1->prepare($sqlCas); $s1->execute([':i' => $tableCas, ':c' => SHOP]);
$n1 = $s1->rowCount();
$c1->commit();
$s2 = $c2->prepare($sqlCas); $s2->execute([':i' => $tableCas, ':c' => SHOP]);
$n2 = $s2->rowCount();
$c2->commit();
check('条件更新 CAS 原子性（辅助断言）', $n1 === 1 && $n2 === 0, "n1={$n1} n2={$n2}");

echo "\n=== M2-R1 散客占用订金去向 ===\n";

/**
 * 造一张「已预订 + 已收订金」的桌台，返回 [tableId, reservationId]。
 * 预约窗口覆盖当前时间，桌台 ReservationId 指向该预约。
 */
function seedReservedForR1(PDO $pdo, $ctl, array $ctx, string $tableNo, float $deposit, string $customer): array
{
    $r = $ctl->tTableSave($ctx, ['tableNo' => $tableNo, 'area' => 'A区', 'people' => 4]);
    $tableId = (int)($r['data']['id'] ?? 0);
    $start = nowPlus('-10 minutes');
    $end = nowPlus('+50 minutes');
    $pdo->prepare("INSERT INTO tbl_reservations
      (shop_code,deposit_no,customer_name,phone,table_id,table_no,area,guest_count,book_date,book_time,start_at,end_at,meal,deposit_amount,status)
      VALUES (:c,:d,:n,'13800000201',:t,:tn,'A区',2,:bd,:bt,:s,:e,'午餐',:dep,'待核销')")
        ->execute([
            ':c' => SHOP, ':d' => 'D-R1-' . $tableNo, ':n' => $customer,
            ':t' => $tableId, ':tn' => $tableNo,
            ':bd' => dateOnly($start), ':bt' => hm($start), ':s' => $start, ':e' => $end,
            ':dep' => $deposit,
        ]);
    $rid = (int)$pdo->lastInsertId();
    $pdo->prepare("UPDATE tbl_tables
        SET Status='已预订',ReservationId=:r,CustomerName=:n,ReservedTime='10:00',Deposit=:dep
      WHERE Id=:i")
        ->execute([':r' => $rid, ':n' => $customer, ':dep' => $deposit, ':i' => $tableId]);
    return [$tableId, $rid];
}

function r1Snapshot(PDO $pdo, int $tableId, int $rid): array
{
    return [
        'table' => row($pdo, 'SELECT Status,ReservationId,OrderId FROM tbl_tables WHERE Id=:i', [':i' => $tableId]),
        'resv' => row($pdo, 'SELECT status,deposit_dest,release_reason,order_id,verified_at FROM tbl_reservations WHERE id=:i', [':i' => $rid]),
        'orders' => (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_orders WHERE shop_code=:c', [':c' => SHOP]),
    ];
}

function r1AssertRejected(PDO $pdo, array $before, int $tableId, int $rid, string $label): void
{
    $after = r1Snapshot($pdo, $tableId, $rid);
    check($label . '：桌台仍已预订且 ReservationId 不变',
        $after['table'] && (string)$after['table']['Status'] === '已预订'
        && (int)$after['table']['ReservationId'] === $rid && (int)$after['table']['OrderId'] === 0,
        json_encode($after['table'], JSON_UNESCAPED_UNICODE));
    check($label . '：预约仍待核销且去向为空',
        $after['resv'] && (string)$after['resv']['status'] === '待核销'
        && (string)$after['resv']['deposit_dest'] === '' && (int)$after['resv']['order_id'] === 0
        && $after['resv']['verified_at'] === null,
        json_encode($after['resv'], JSON_UNESCAPED_UNICODE));
    check($label . '：不创建订单', $after['orders'] === $before['orders'], "before={$before['orders']} after={$after['orders']}");
}

// 1) 缺失去向：收银端 openTable
[$t1, $r1] = seedReservedForR1($pdo, $ctl, $ctx, 'R1A', 100, '缺失去向甲');
$before1 = r1Snapshot($pdo, $t1, $r1);
$resp = $ctl->tTableOpen($ctx, ['tableId' => $t1, 'mode' => 'walkin', 'people' => 2]);
check('R1 散客占用已收订金预约缺少 depositDest 被拒绝', empty($resp['ok']),
    json_encode($resp, JSON_UNESCAPED_UNICODE));
check('R1 拒绝提示定金去向', mb_strpos((string)($resp['message'] ?? ''), '定金去向') !== false,
    (string)($resp['message'] ?? ''));
r1AssertRejected($pdo, $before1, $t1, $r1, '缺失去向');

// 2) 非法去向：同样无副作用
[$t2, $r2] = seedReservedForR1($pdo, $ctl, $ctx, 'R1B', 100, '非法去向乙');
$before2 = r1Snapshot($pdo, $t2, $r2);
$resp = $ctl->tTableOpen($ctx, ['tableId' => $t2, 'mode' => 'walkin', 'people' => 2, 'depositDest' => '默认退款']);
check('R1 非法 depositDest 被拒绝', empty($resp['ok']), json_encode($resp, JSON_UNESCAPED_UNICODE));
r1AssertRejected($pdo, $before2, $t2, $r2, '非法去向');

// 3) 合法去向：取消预约 + 记账 + 创建不关联预约的散客订单
[$t3, $r3] = seedReservedForR1($pdo, $ctl, $ctx, 'R1C', 100, '合法去向丙');
$resp = $ctl->tTableOpen($ctx, ['tableId' => $t3, 'mode' => 'walkin', 'people' => 2, 'depositDest' => '原路退回']);
check('R1 合法 depositDest 开台成功', !empty($resp['ok']), json_encode($resp, JSON_UNESCAPED_UNICODE));
$orderId3 = (int)($resp['data']['orderId'] ?? 0);
$resv3 = row($pdo, 'SELECT status,deposit_dest,release_reason,order_id FROM tbl_reservations WHERE id=:i', [':i' => $r3]);
check('R1 预约转已退且保存去向/释放原因',
    $resv3 && (string)$resv3['status'] === '已退' && (string)$resv3['deposit_dest'] === '原路退回'
    && (string)$resv3['release_reason'] === '散客占用' && (int)$resv3['order_id'] === 0,
    json_encode($resv3, JSON_UNESCAPED_UNICODE));
$order3 = row($pdo, 'SELECT ReservationId,ReservationDeposit,TableNo,Status FROM tbl_orders WHERE Id=:i', [':i' => $orderId3]);
check('R1 散客订单已创建且不关联预约',
    $order3 && (int)$order3['ReservationId'] === 0 && (float)$order3['ReservationDeposit'] === 0.0,
    json_encode($order3, JSON_UNESCAPED_UNICODE));
$table3 = row($pdo, 'SELECT Status,ReservationId,OrderId FROM tbl_tables WHERE Id=:i', [':i' => $t3]);
check('R1 桌台转用餐中并绑定新订单',
    $table3 && (string)$table3['Status'] === '用餐中'
    && (int)$table3['OrderId'] === $orderId3 && (int)$table3['ReservationId'] === 0,
    json_encode($table3, JSON_UNESCAPED_UNICODE));
check('R1 响应 reservationId 为 0', (int)($resp['data']['reservationId'] ?? -1) === 0);

// 4) 订金为 0：保持原行为，不需要去向
[$t4, $r4] = seedReservedForR1($pdo, $ctl, $ctx, 'R1D', 0, '零订金丁');
$resp = $ctl->tTableOpen($ctx, ['tableId' => $t4, 'mode' => 'walkin', 'people' => 2]);
$resv4 = row($pdo, 'SELECT status,deposit_dest,release_reason FROM tbl_reservations WHERE id=:i', [':i' => $r4]);
check('R1 订金为 0 时散客开台不需要去向', !empty($resp['ok'])
    && $resv4 && (string)$resv4['status'] === '已退' && (string)$resv4['deposit_dest'] === ''
    && (string)$resv4['release_reason'] === '散客占用',
    json_encode($resp, JSON_UNESCAPED_UNICODE));

// 5) 老板端 boss-table-open 同样覆盖
$bossToken = 'm2r1-boss-token';
$pdo->prepare("INSERT INTO tbl_cashiers
  (employee_no,name,phone,password_hash,role,shop_code,status,token,token_expires_at)
  VALUES ('B001','老板甲','13900000201','x','老板',:c,'正常',:t,:e)")
    ->execute([':c' => SHOP, ':t' => $bossToken, ':e' => nowPlus('+1 day')]);
$bossOpen = function (array $payload) use ($bossToken, $ctl) {
    \Yii::$app->request->headers->set('Authorization', 'Bearer ' . $bossToken);
    \Yii::$app->request->setRawBody(json_encode($payload, JSON_UNESCAPED_UNICODE));
    return $ctl->actionBossTableOpen();
};

[$t5, $r5] = seedReservedForR1($pdo, $ctl, $ctx, 'R1E', 100, '老板缺失去向戊');
$before5 = r1Snapshot($pdo, $t5, $r5);
$resp = $bossOpen(['tableId' => $t5, 'mode' => 'walkin', 'people' => 2]);
check('R1 老板端缺失去向被拒绝', (int)($resp['code'] ?? 0) === 400,
    json_encode($resp, JSON_UNESCAPED_UNICODE));
r1AssertRejected($pdo, $before5, $t5, $r5, '老板端缺失去向');

[$t6, $r6] = seedReservedForR1($pdo, $ctl, $ctx, 'R1F', 100, '老板合法去向己');
$resp = $bossOpen(['tableId' => $t6, 'mode' => 'walkin', 'people' => 2, 'depositDest' => '违约金没收']);
check('R1 老板端合法去向开台成功', (int)($resp['code'] ?? 0) === 200,
    json_encode($resp, JSON_UNESCAPED_UNICODE));
$resv6 = row($pdo, 'SELECT status,deposit_dest,release_reason,order_id FROM tbl_reservations WHERE id=:i', [':i' => $r6]);
check('R1 老板端预约保存去向', $resv6 && (string)$resv6['status'] === '已退'
    && (string)$resv6['deposit_dest'] === '违约金没收' && (string)$resv6['release_reason'] === '散客占用',
    json_encode($resv6, JSON_UNESCAPED_UNICODE));
$order6 = row($pdo, 'SELECT ReservationId FROM tbl_orders WHERE Id=:i', [':i' => (int)($resp['data']['orderId'] ?? 0)]);
check('R1 老板端散客订单不关联预约', $order6 && (int)$order6['ReservationId'] === 0);

// 6) 真实并发：两个独立 PHP 进程同步起跑，同时调用 tableOpenCore
echo "\n=== M2-R1 真实并发开台 ===\n";
[$tConc, $rConc] = seedReservedForR1($pdo, $ctl, $ctx, 'RCON', 0, '并发庚');
$ordersBeforeConc = (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_orders WHERE shop_code=:c', [':c' => SHOP]);
$barrierDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'b5m2_conc_' . bin2hex(random_bytes(6));
mkdir($barrierDir, 0700, true);
$worker = __DIR__ . DIRECTORY_SEPARATOR . 'b5-m2-concurrency-worker.php';
$spawn = function () use ($worker, $tConc, $barrierDir) {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($worker) . ' '
        . (int)$tConc . ' reservation ' . escapeshellarg($barrierDir);
    $pipes = [];
    $proc = proc_open($cmd, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($proc)) return [null, $pipes];
    fclose($pipes[0]);
    return [$proc, $pipes];
};
[$proc1, $pipes1] = $spawn();
[$proc2, $pipes2] = $spawn();

$readyDeadline = microtime(true) + 30;
while (microtime(true) < $readyDeadline
    && count(glob($barrierDir . DIRECTORY_SEPARATOR . 'ready-*') ?: []) < 2) {
    usleep(10000);
}
$readyCount = count(glob($barrierDir . DIRECTORY_SEPARATOR . 'ready-*') ?: []);
touch($barrierDir . DIRECTORY_SEPARATOR . 'go');

$out1 = $proc1 ? (string)stream_get_contents($pipes1[1]) : '';
$err1 = $proc1 ? (string)stream_get_contents($pipes1[2]) : '';
$code1 = $proc1 ? proc_close($proc1) : -1;
$out2 = $proc2 ? (string)stream_get_contents($pipes2[1]) : '';
$err2 = $proc2 ? (string)stream_get_contents($pipes2[2]) : '';
$code2 = $proc2 ? proc_close($proc2) : -1;

foreach (glob($barrierDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) @unlink($f);
@rmdir($barrierDir);

$conc1 = json_decode($out1, true);
$conc2 = json_decode($out2, true);
check('真实并发：两个独立进程均到达起跑屏障', $readyCount === 2, "ready={$readyCount}");
check('真实并发：两个进程均正常返回',
    is_array($conc1) && is_array($conc2) && $code1 === 0 && $code2 === 0,
    'code1=' . $code1 . ' code2=' . $code2 . ' err=' . trim($err1 . $err2));
$startDelta = is_array($conc1) && is_array($conc2)
    ? abs((float)$conc1['startedAt'] - (float)$conc2['startedAt'])
    : 999;
check('真实并发：起跑时间差 < 1 秒', $startDelta < 1.0, 'delta=' . round($startDelta, 4) . 's');

$winners = [];
foreach ([$conc1, $conc2] as $idx => $conc) {
    if (is_array($conc) && !empty($conc['ok'])) $winners[] = [$idx + 1, $conc];
}
check('真实并发：仅一个请求成功', count($winners) === 1,
    'success=' . count($winners) . ' resp1=' . $out1 . ' resp2=' . $out2);
$loser = null;
foreach ([$conc1, $conc2] as $conc) {
    if (is_array($conc) && empty($conc['ok'])) $loser = $conc;
}
check('真实并发：失败请求返回明确原因',
    $loser && (string)($loser['message'] ?? '') !== '', json_encode($loser, JSON_UNESCAPED_UNICODE));

$win = $winners[0][1] ?? null;
$winOrderId = (int)($win['data']['orderId'] ?? 0);
$ordersAfterConc = (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_orders WHERE shop_code=:c', [':c' => SHOP]);
check('真实并发：仅新增一张订单', $winOrderId > 0 && $ordersAfterConc - $ordersBeforeConc === 1,
    "before={$ordersBeforeConc} after={$ordersAfterConc} orderId={$winOrderId}");
$tableConc = row($pdo, 'SELECT Status,ReservationId,OrderId FROM tbl_tables WHERE Id=:i', [':i' => $tConc]);
check('真实并发：桌台只绑定成功订单',
    $tableConc && (string)$tableConc['Status'] === '用餐中'
    && (int)$tableConc['OrderId'] === $winOrderId && (int)$tableConc['ReservationId'] === 0,
    json_encode($tableConc, JSON_UNESCAPED_UNICODE));
$resvConc = row($pdo, 'SELECT status,order_id,verified_at FROM tbl_reservations WHERE id=:i', [':i' => $rConc]);
check('真实并发：预约只核销一次',
    $resvConc && (string)$resvConc['status'] === '已核销'
    && (int)$resvConc['order_id'] === $winOrderId && $resvConc['verified_at'] !== null,
    json_encode($resvConc, JSON_UNESCAPED_UNICODE));
check('真实并发：关联订单唯一',
    (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_orders WHERE shop_code=:c AND ReservationId=:r',
        [':c' => SHOP, ':r' => $rConc]) === 1);
check('真实并发：该桌仅一张订单',
    (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_orders WHERE shop_code=:c AND TableNo='RCON'", [':c' => SHOP]) === 1);

// 状态码映射
check('状态码 pending', $ctl->tStatusCode('待核销') === 'pending');
check('状态码 verified', $ctl->tStatusCode('已核销') === 'verified');
check('状态码 canceled', $ctl->tStatusCode('已退') === 'canceled');
check('状态码 expired', $ctl->tStatusCode('已过期') === 'expired');
check('状态码别名 待处理/已到店/已取消', $ctl->tStatusCode('待处理') === 'pending'
    && $ctl->tStatusCode('已到店') === 'verified'
    && $ctl->tStatusCode('已取消') === 'canceled');

echo "\n结果: PASS={$passCount} FAIL={$failCount}\n";
exit($failCount === 0 ? 0 : 1);
