<?php

declare(strict_types=1);

/**
 * 业务问题5 M5 契约测试
 * （B5-13 点餐宝开台/点餐；B5-14 预约桌详情、预约开台、取消与订金去向）。
 *
 * 隔离库：cashreg_b5_m5_test（成功后删除；失败保留排查）。
 * 用法：
 *   M1_TEST_USER=wsluser M1_TEST_PASS=wsluser php tools/b5-m5-tests.php
 */

$root = dirname(__DIR__);
$dsnBase = getenv('M1_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('M1_TEST_USER') ?: '';
$pass = getenv('M1_TEST_PASS') ?: '';
if ($user === '') {
    fwrite(STDERR, "M1_TEST_USER is required\n");
    exit(2);
}

const TEST_DB = 'cashreg_b5_m5_test';
const SHOP = 'SH-1027';
const SHOP_B = 'SH-M5B';
const TOKEN_WAITER = 'm5-waiter-token';
const TOKEN_NO_PERM = 'm5-no-perm-token';
const TOKEN_OTHER_SHOP = 'm5-other-shop-token';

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

class B5M5TestController extends \app\controllers\TblgoodsController
{
    public function tRaw(array $data, string $token = '', string $machine = ''): void
    {
        \Yii::$app->request->headers->remove('Authorization');
        \Yii::$app->request->headers->remove('X-Machine-Code');
        if ($token !== '') \Yii::$app->request->headers->set('Authorization', 'Bearer ' . $token);
        if ($machine !== '') \Yii::$app->request->headers->set('X-Machine-Code', $machine);
        \Yii::$app->response->statusCode = 200;
        \Yii::$app->response->data = null;
        \Yii::$app->request->setRawBody(json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    public function tEnforce(string $route): bool
    {
        return $this->enforceRoutePermission($route);
    }

    private function tGate(string $route): array
    {
        $action = new \yii\base\Action($route, $this);
        $ok = $this->beforeAction($action);
        if ($ok) return ['gated' => true, 'httpStatus' => 200, 'data' => null];
        $data = \Yii::$app->response->data;
        return [
            'gated' => false,
            'httpStatus' => (int)\Yii::$app->response->statusCode,
            'data' => is_array($data) ? $data : ['success' => false, 'message' => 'denied'],
        ];
    }

    /** 真实 beforeAction()/authGate() + actionTableOpen */
    public function tOpenRoute(array $data, string $token = '', string $machine = ''): array
    {
        $this->tRaw($data, $token, $machine);
        $gate = $this->tGate('table-open');
        if (!$gate['gated']) {
            return array_merge($gate['data'], ['_httpStatus' => $gate['httpStatus']]);
        }
        return $this->actionTableOpen();
    }

    public function tOpenCore(array $ctx, array $data, string $cid = '', string $hash = ''): array
    {
        return $this->tableOpenCore($ctx, $data, $cid, $hash);
    }

    public function tTableList(string $shop): array
    {
        return $this->tableListCore($shop);
    }

    public function tDetail(array $data, string $token, string $machine = ''): array
    {
        $this->tRaw($data, $token, $machine);
        return $this->actionWaiterReservationDetail();
    }

    /** 真实 beforeAction()/authGate() + actionTableOrderSubmit */
    public function tOrderSubmit(array $data, string $token = '', string $machine = ''): array
    {
        $this->tRaw($data, $token, $machine);
        $gate = $this->tGate('table-order-submit');
        if (!$gate['gated']) {
            return array_merge($gate['data'], ['_httpStatus' => $gate['httpStatus']]);
        }
        return $this->actionTableOrderSubmit();
    }

    public function tOrderDetail(array $data, string $token): array
    {
        $this->tRaw($data, $token);
        return $this->actionPosOrderDetail();
    }
}

$ctl = new B5M5TestController('tblgoods', \Yii::$app);

// ---------- 基础数据 ----------
$pdo->exec("INSERT INTO tbl_roles (`name`,shop_code,is_system,permissions,data_scope,pos_visible,remark,sort_order)
 VALUES ('M5服务员','" . SHOP . "',0,'{\"open_order\":1}','shop',1,'M5 test',1),
        ('M5无权限','" . SHOP . "',0,'{\"open_order\":0}','shop',1,'M5 test',2)");
$pdo->exec("INSERT INTO tbl_cashiers
 (employee_no,name,phone,password_hash,role,shop_code,status,token,token_expires_at)
 VALUES ('M5W1','点餐服务员','13800009001','x','M5服务员','" . SHOP . "','正常','" . TOKEN_WAITER . "','" . nowPlus('+1 day') . "'),
        ('M5W0','无开台服务员','13800009002','x','M5无权限','" . SHOP . "','正常','" . TOKEN_NO_PERM . "','" . nowPlus('+1 day') . "'),
        ('M5W2','外店服务员','13800009003','x','服务员','" . SHOP_B . "','正常','" . TOKEN_OTHER_SHOP . "','" . nowPlus('+1 day') . "')");
$pdo->exec("INSERT INTO tbl_printers
 (shop_code,name,type,connection,address,status,enabled,is_default,created_at,updated_at)
 VALUES ('" . SHOP . "','M5打印','厨打机','网口','192.0.2.99:9100','在线',1,1,NOW(),NOW())");
$pdo->exec("INSERT INTO tbl_products (shop_code,code,name,category,price,soldout,use_stock,price_mode,created_at,updated_at)
 VALUES ('" . SHOP . "','M5-P01','M5测试菜','M5','12.00',0,0,'unit',NOW(),NOW())");
$productId = (int)scalar($pdo, "SELECT id FROM tbl_products WHERE shop_code=:c AND code='M5-P01'", [':c' => SHOP]);

$tableSeq = 0;
$makeTable = function (string $area, string $no, string $status = '空闲', int $enabled = 1,
                       int $reservationId = 0, int $orderId = 0, int $people = 4) use ($pdo): int {
    $pdo->prepare("INSERT INTO tbl_tables (shop_code,Area,TableNo,People,Status,Enabled,ReservationId,
        OrderId,OrderedCount,ServedCount,Amount,Duration,CustomerName,ReservedTime,RemainingTime,Deposit,TableType,Bookable)
        VALUES (:s,:a,:n,:p,:st,:en,:rid,:oid,0,0,0,0,'','','',0,'方桌',1)")
        ->execute([':s' => SHOP, ':a' => $area, ':n' => $no, ':p' => $people,
            ':st' => $status, ':en' => $enabled, ':rid' => $reservationId, ':oid' => $orderId]);
    return (int)$pdo->lastInsertId();
};
$makeOrder = function (string $tableNo, string $status = '进行中') use ($pdo): int {
    $pdo->prepare("INSERT INTO tbl_orders (shop_code,OrderNo,TableNo,People,Status,Time,Waiter,Amount,Subtotal,Discount,ItemCount,QtyCount,Dishes)
        VALUES (:s,:no,:t,4,:st,NOW(),'点餐服务员',0,0,0,0,0,'[]')")
        ->execute([':s' => SHOP, ':no' => 'M5O' . bin2hex(random_bytes(4)), ':t' => $tableNo, ':st' => $status]);
    return (int)$pdo->lastInsertId();
};
$resvSeq = 0;
$makeResv = function (int $tableId, string $tableNo, string $status = '待核销', float $deposit = 0.0,
                      int $guest = 4, string $endMod = '+2 hours', string $phone = '13800008000',
                      int $orderId = 0) use ($pdo, &$resvSeq): int {
    $resvSeq++;
    $bookDate = date('Y-m-d');
    $start = nowPlus('-1 hour');
    $end = nowPlus($endMod);
    $pdo->prepare("INSERT INTO tbl_reservations
        (shop_code,deposit_no,customer_name,phone,event_type,table_id,table_no,area,table_count,
         guest_count,book_date,book_time,start_at,end_at,meal,keep_mode,deposit_amount,pay_method,remark,
         status,order_id,created_at,created_by)
        VALUES (:s,:dn,'预约客人甲',:ph,'家宴',:tid,:tno,'M5区',1,:g,:bd,:bt,:sa,:ea,'晚餐','30分钟',:dep,'现金','M5 预约',
                :st,:oid,NOW(),'M5W1')")
        ->execute([':s' => SHOP, ':dn' => 'M5D' . date('Ymd') . str_pad((string)$resvSeq, 4, '0', STR_PAD_LEFT),
            ':ph' => $phone, ':tid' => $tableId, ':tno' => $tableNo, ':g' => $guest,
            ':bd' => $bookDate, ':bt' => date('H:i'), ':sa' => $start, ':ea' => $end,
            ':dep' => $deposit, ':st' => $status, ':oid' => $orderId]);
    $id = (int)$pdo->lastInsertId();
    if ($status === '待核销') {
        $pdo->prepare("UPDATE tbl_tables SET Status='已预订',ReservationId=:r,CustomerName='预约客人甲',
            ReservedTime=:bt,Deposit=:dep WHERE Id=:i")
            ->execute([':r' => $id, ':bt' => date('H:i'), ':dep' => $deposit, ':i' => $tableId]);
    }
    return $id;
};
$ctx = ['shopCode' => SHOP, 'opNo' => 'M5W1', 'opName' => '点餐服务员', 'source' => '点餐宝', 'device' => '点餐宝'];
$orderCount = function () use ($pdo): int { return (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_orders'); };
$tableRow = function (int $id) use ($pdo): ?array {
    return row($pdo, 'SELECT * FROM tbl_tables WHERE Id=:i', [':i' => $id]);
};
$resvRow = function (int $id) use ($pdo): ?array {
    return row($pdo, 'SELECT * FROM tbl_reservations WHERE id=:i', [':i' => $id]);
};

// =====================================================================
// B5-13 权限与开台
// =====================================================================
echo "\n=== B5-13 点餐宝开台 ===\n";
// P0：真实 beforeAction/authGate 矩阵（匿名/无效 token/未绑定机器/绑定设备/权限）
$pdo->exec("INSERT INTO tbl_device_binds
 (machine_code,shop_code,terminal_no,bind_code,device_name,bound_at,status,created_at)
 VALUES ('M5BOUND01','" . SHOP . "','01','M5','M5收银机',NOW(),'正常',NOW())");
$tAnon = $makeTable('M5区', 'M5-ANON');
$beforeOrders = $orderCount();
$beforeLogs = (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_op_logs');
$anonOpen = $ctl->tOpenRoute(['tableId' => $tAnon, 'people' => 2, 'clientActionId' => 'm5-anon-open']);
check('匿名请求 table-open：真实 HTTP 401 且零副作用',
    empty($anonOpen['success']) && (int)($anonOpen['code'] ?? 0) === 401
    && (int)($anonOpen['_httpStatus'] ?? 0) === 401 && $orderCount() === $beforeOrders
    && (string)($tableRow($tAnon)['Status'] ?? '') === '空闲'
    && (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_client_actions WHERE client_action_id='m5-anon-open'") === 0,
    json_encode($anonOpen, JSON_UNESCAPED_UNICODE));

$tAnonSubmit = $makeTable('M5区', 'M5-ANON-SUBMIT');
$anonOrder = $makeOrder('M5-ANON-SUBMIT');
$pdo->prepare("UPDATE tbl_tables SET Status='用餐中',OrderId=:o WHERE Id=:i")
    ->execute([':o' => $anonOrder, ':i' => $tAnonSubmit]);
$beforeItems = (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_order_items');
$anonSubmit = $ctl->tOrderSubmit([
    'orderId' => $anonOrder, 'operatorNo' => 'M5W1',
    'items' => [['productId' => $productId, 'qty' => 1]],
], '');
check('匿名请求 table-order-submit：真实 HTTP 401 且零副作用',
    empty($anonSubmit['success']) && (int)($anonSubmit['_httpStatus'] ?? 0) === 401
    && (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_order_items') === $beforeItems,
    json_encode($anonSubmit, JSON_UNESCAPED_UNICODE));

$tBadToken = $makeTable('M5区', 'M5-BAD-TOKEN');
$badToken = $ctl->tOpenRoute(['tableId' => $tBadToken, 'people' => 2], 'm5-invalid-token');
check('无效 token：真实 HTTP 401 且零副作用',
    empty($badToken['success']) && (int)($badToken['_httpStatus'] ?? 0) === 401
    && (string)($tableRow($tBadToken)['Status'] ?? '') === '空闲',
    json_encode($badToken, JSON_UNESCAPED_UNICODE));

$tUnbound = $makeTable('M5区', 'M5-UNBOUND');
$unbound = $ctl->tOpenRoute(['tableId' => $tUnbound, 'people' => 2], '', 'M5-UNBOUND-01');
check('未绑定机器码：真实 HTTP 401 且零副作用',
    empty($unbound['success']) && (int)($unbound['_httpStatus'] ?? 0) === 401
    && (string)($tableRow($tUnbound)['Status'] ?? '') === '空闲',
    json_encode($unbound, JSON_UNESCAPED_UNICODE));

check('匿名/无效 token/未绑定机器拒绝均不写操作日志',
    (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_op_logs') === $beforeLogs);
$noPermSubmit = $ctl->tOrderSubmit([
    'orderId' => $anonOrder, 'operatorNo' => 'M5W0',
    'items' => [['productId' => $productId, 'qty' => 1]],
], TOKEN_NO_PERM);
check('有 token 但 open_order=0：table-order-submit 真实 HTTP 403 且零副作用',
    empty($noPermSubmit['success']) && (int)($noPermSubmit['_httpStatus'] ?? 0) === 403
    && (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_order_items') === $beforeItems,
    json_encode($noPermSubmit, JSON_UNESCAPED_UNICODE));

$tBound = $makeTable('M5区', 'M5-BOUND');
$boundOpen = $ctl->tOpenRoute(['tableId' => $tBound, 'people' => 3,
    'operatorNo' => 'M5W1', 'clientActionId' => 'm5-bound-open'], '', 'M5-BOUND-01');
$boundOrderId = (int)($boundOpen['data']['orderId'] ?? 0);
check('合法绑定收银设备：无 token 也可开台',
    !empty($boundOpen['success']) && $boundOrderId > 0
    && (string)($tableRow($tBound)['Status'] ?? '') === '用餐中',
    json_encode($boundOpen, JSON_UNESCAPED_UNICODE));
$boundSubmit = $ctl->tOrderSubmit([
    'orderId' => $boundOrderId, 'operatorNo' => 'M5W1',
    'items' => [['productId' => $productId, 'qty' => 1]],
    'clientActionId' => 'm5-bound-submit',
], '', 'M5-BOUND-01');
check('合法绑定收银设备：无 token 也可点餐',
    !empty($boundSubmit['success'])
    && (int)scalar($pdo, 'SELECT order_id FROM tbl_order_items WHERE product_id=:p ORDER BY id DESC LIMIT 1',
        [':p' => $productId]) === $boundOrderId,
    json_encode($boundSubmit, JSON_UNESCAPED_UNICODE));
evidence('m5_auth_matrix', [
    'anonymous_open' => $anonOpen, 'anonymous_submit' => $anonSubmit,
    'invalid_token' => $badToken, 'unbound_machine' => $unbound,
    'bound_device_open' => $boundOpen, 'bound_device_submit' => $boundSubmit,
]);

$tDenied = $makeTable('M5区', 'M5-DENY');
$beforeOrders = $orderCount();
$beforeLogs = (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_op_logs');
$beforeActions = (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_client_actions WHERE client_action_id='m5-deny-1'");
$r = $ctl->tOpenRoute(['tableId' => $tDenied, 'people' => 2, 'clientActionId' => 'm5-deny-1'], TOKEN_NO_PERM);
$tDeniedAfter = $tableRow($tDenied);
check('无 open_order 权限：后端明确拒绝开台',
    empty($r['success']) && (int)($r['code'] ?? 0) === 403,
    json_encode($r, JSON_UNESCAPED_UNICODE));
check('无权限拒绝后桌台/订单/日志/幂等记录不变',
    $orderCount() === $beforeOrders && $tDeniedAfter
    && (string)$tDeniedAfter['Status'] === '空闲' && (int)$tDeniedAfter['OrderId'] === 0
    && (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_op_logs') === $beforeLogs
    && (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_client_actions WHERE client_action_id='m5-deny-1'") === $beforeActions);
$rAllowed = $ctl->tOpenRoute(['tableId' => $tDenied, 'people' => 2, 'clientActionId' => 'm5-allow-1'], TOKEN_WAITER);
check('有 open_order 权限：空闲桌开台成功', !empty($rAllowed['success']),
    json_encode($rAllowed, JSON_UNESCAPED_UNICODE));
$tAllowed = $tableRow($tDenied);
check('开台后桌台绑定订单且进入用餐中',
    $tAllowed && (string)$tAllowed['Status'] === '用餐中'
    && (int)$tAllowed['OrderId'] === (int)($rAllowed['data']['orderId'] ?? 0)
    && (int)$tAllowed['People'] === 2);
check('开台响应携带 tableId/tableNo/area/people/orderId',
    (int)($rAllowed['data']['tableId'] ?? 0) === $tDenied
    && (string)($rAllowed['data']['tableNo'] ?? '') === 'M5-DENY'
    && (int)($rAllowed['data']['people'] ?? 0) === 2
    && (int)($rAllowed['data']['orderId'] ?? 0) > 0,
    json_encode($rAllowed['data'] ?? null, JSON_UNESCAPED_UNICODE));
evidence('m5_permission_matrix', [
    'denied' => ['response' => $r, 'code' => $r['code'] ?? null],
    'allowed' => ['response' => $rAllowed],
]);

// 人数边界
$peopleResults = [];
foreach ([1, 99] as $i => $people) {
    $t = $makeTable('M5区', 'M5-P' . $people);
    $rr = $ctl->tOpenRoute(['tableId' => $t, 'people' => $people,
        'clientActionId' => 'm5-people-' . $people], TOKEN_WAITER);
    $peopleResults[$people] = ['ok' => !empty($rr['success']), 'resp' => $rr];
    check("人数 {$people} 开台成功", !empty($rr['success'])
        && (int)($rr['data']['people'] ?? 0) === $people,
        json_encode($rr, JSON_UNESCAPED_UNICODE));
}
foreach ([0, 100, -1, 1.5, 'abc', '-1'] as $idx => $bad) {
    $t = $makeTable('M5区', 'M5-BAD' . $idx);
    $before = $orderCount();
    $rr = $ctl->tOpenRoute(['tableId' => $t, 'people' => $bad,
        'clientActionId' => 'm5-bad-' . $idx], TOKEN_WAITER);
    $after = $tableRow($t);
    check('非法人数拒绝：' . var_export($bad, true),
        empty($rr['success']) && $orderCount() === $before
        && $after && (string)$after['Status'] === '空闲' && (int)$after['OrderId'] === 0,
        json_encode($rr, JSON_UNESCAPED_UNICODE));
}
evidence('m5_people_matrix', $peopleResults);

// 使用中/预约中/停用/不存在
$tDining = $makeTable('M5区', 'M5-DINING');
$diningOrder = $makeOrder('M5-DINING', '进行中');
$pdo->prepare("UPDATE tbl_tables SET Status='用餐中',OrderId=:o WHERE Id=:i")
    ->execute([':o' => $diningOrder, ':i' => $tDining]);
$tReserved = $makeTable('M5区', 'M5-RESV-NOMODE');
$resvNoMode = $makeResv($tReserved, 'M5-RESV-NOMODE');
$resvNoModeResp = $ctl->tOpenRoute(['tableId' => $tReserved], TOKEN_WAITER);
check('预约桌无 mode 返回三选一提示',
    empty($resvNoModeResp['success']) && !empty($resvNoModeResp['data']['requiresChoice']),
    json_encode($resvNoModeResp, JSON_UNESCAPED_UNICODE));
$tDisabled = $makeTable('M5区', 'M5-DISABLED', '空闲', 0);
$beforeOrders = $orderCount();
$stateCases = [
    ['用餐中', $tDining],
    ['预约中', $tReserved],
    ['停用', $tDisabled],
    ['不存在', 999999],
];
foreach ($stateCases as [$label, $tid]) {
    $rr = $ctl->tOpenRoute(['tableId' => $tid, 'people' => 2,
        'clientActionId' => 'm5-state-' . md5($label)], TOKEN_WAITER);
    check('不可开台状态拒绝：' . $label, empty($rr['success']),
        json_encode($rr, JSON_UNESCAPED_UNICODE));
}
check('不可开台状态拒绝后无订单副作用', $orderCount() === $beforeOrders);
$resvNoModeAfter = $resvRow($resvNoMode);
check('预约桌三选一失败不改预约/桌台',
    $resvNoModeAfter && (string)$resvNoModeAfter['status'] === '待核销'
    && (int)($tableRow($tReserved)['ReservationId'] ?? 0) === $resvNoMode);

// 开台后点餐使用同一订单
$tOrder = $makeTable('M5区', 'M5-ORDER');
$openOrder = $ctl->tOpenRoute(['tableId' => $tOrder, 'people' => 3,
    'clientActionId' => 'm5-order-open'], TOKEN_WAITER);
$openOrderId = (int)($openOrder['data']['orderId'] ?? 0);
$beforeSubmitOrders = $orderCount();
$submit = $ctl->tOrderSubmit([
    'orderId' => $openOrderId, 'operatorNo' => 'M5W1', 'device' => '点餐宝',
    'items' => [['productId' => $productId, 'qty' => 1]],
    'clientActionId' => 'm5-order-submit',
], TOKEN_WAITER);
$itemOrder = (int)scalar($pdo, 'SELECT order_id FROM tbl_order_items WHERE product_id=:p ORDER BY id DESC LIMIT 1',
    [':p' => $productId]);
check('点餐提交使用开台创建的订单，不另建快餐单',
    !empty($submit['success']) && $orderCount() === $beforeSubmitOrders
    && $itemOrder === $openOrderId,
    json_encode(['submit' => $submit, 'orderId' => $openOrderId, 'itemOrder' => $itemOrder,
        'orders' => $orderCount()], JSON_UNESCAPED_UNICODE));

// clientActionId 幂等（串行重试 / 不同 payload 冲突）
$tIdem = $makeTable('M5区', 'M5-IDEM');
$idemBody = ['tableId' => $tIdem, 'people' => 2, 'clientActionId' => 'm5-idem-open'];
$r1 = $ctl->tOpenRoute($idemBody, TOKEN_WAITER);
$r2 = $ctl->tOpenRoute($idemBody, TOKEN_WAITER);
$idemOrders = (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_orders WHERE TableNo=:t', [':t' => 'M5-IDEM']);
check('同一 clientActionId 重试返回首次开台结果且不重复建单',
    !empty($r1['success']) && !empty($r2['success'])
    && (int)($r1['data']['orderId'] ?? 0) === (int)($r2['data']['orderId'] ?? 0)
    && $idemOrders === 1,
    json_encode(['r1' => $r1, 'r2' => $r2, 'orders' => $idemOrders], JSON_UNESCAPED_UNICODE));
$r3 = $ctl->tOpenRoute(['tableId' => $tIdem, 'people' => 3, 'clientActionId' => 'm5-idem-open'], TOKEN_WAITER);
check('同一 clientActionId 不同 payload 明确冲突', empty($r3['success'])
    && (string)($r3['code'] ?? '') === 'E_ACTION_CONFLICT', json_encode($r3, JSON_UNESCAPED_UNICODE));

// =====================================================================
// B5-14 预约详情
// =====================================================================
echo "\n=== B5-14 预约详情 ===\n";
$tDetail = $makeTable('M5区', 'M5-DETAIL');
$resvDetail = $makeResv($tDetail, 'M5-DETAIL', '待核销', 20.0, 6, '+2 hours', '13800008000');
$detail = $ctl->tDetail(['reservationId' => $resvDetail], TOKEN_WAITER);
$d = $detail['data'] ?? [];
check('预约详情字段完整并返回脱敏手机号',
    !empty($detail['success'])
    && (string)($d['depositNo'] ?? '') !== ''
    && (string)($d['customerName'] ?? '') === '预约客人甲'
    && (string)($d['phoneMasked'] ?? '') === '138****8000'
    && (int)($d['guestCount'] ?? 0) === 6
    && (float)($d['depositAmount'] ?? -1) === 20.0
    && (string)($d['tableNo'] ?? '') === 'M5-DETAIL'
    && (string)($d['statusCode'] ?? '') === 'pending'
    && !empty($d['canOpen']) && !empty($d['canCancel']),
    json_encode($detail, JSON_UNESCAPED_UNICODE));
check('预约详情不返回原始手机号',
    strpos(json_encode($detail, JSON_UNESCAPED_UNICODE), '13800008000') === false);
$detailByTable = $ctl->tDetail(['tableId' => $tDetail], TOKEN_WAITER);
check('预约详情可按桌台读取', !empty($detailByTable['success'])
    && (int)($detailByTable['data']['id'] ?? 0) === $resvDetail);
$cross = $ctl->tDetail(['reservationId' => $resvDetail], TOKEN_OTHER_SHOP);
check('跨店预约详情不可读',
    empty($cross['success']) && (int)($cross['code'] ?? 0) === 404,
    json_encode($cross, JSON_UNESCAPED_UNICODE));
$noToken = $ctl->tDetail(['reservationId' => $resvDetail], '');
check('预约详情无登录令牌拒绝',
    empty($noToken['success']) && (int)($noToken['code'] ?? 0) === 401,
    json_encode($noToken, JSON_UNESCAPED_UNICODE));
evidence('m5_reservation_detail', ['detail' => $detail, 'cross_shop' => $cross, 'no_token' => $noToken]);

// =====================================================================
// B5-14 预约开台
// =====================================================================
echo "\n=== B5-14 预约开台 ===\n";
$tResvOpen = $makeTable('M5区', 'M5-RESV-OPEN');
$resvOpen = $makeResv($tResvOpen, 'M5-RESV-OPEN', '待核销', 25.0, 5);
$rOpen = $ctl->tOpenRoute([
    'tableId' => $tResvOpen, 'mode' => 'reservation', 'people' => 5,
    'clientActionId' => 'm5-resv-open',
], TOKEN_WAITER);
$resvAfter = $resvRow($resvOpen);
$tableAfter = $tableRow($tResvOpen);
$orderAfter = row($pdo, 'SELECT * FROM tbl_orders WHERE Id=:i', [':i' => (int)($rOpen['data']['orderId'] ?? 0)]);
check('预约开台成功并继承人数/订金/桌台',
    !empty($rOpen['success']) && $orderAfter
    && (int)$orderAfter['People'] === 5
    && (int)$orderAfter['ReservationId'] === $resvOpen
    && (float)$orderAfter['ReservationDeposit'] === 25.0
    && strpos((string)$orderAfter['Remark'], '预约开台') !== false
    && (string)$orderAfter['TableNo'] === 'M5-RESV-OPEN',
    json_encode(['resp' => $rOpen, 'order' => $orderAfter], JSON_UNESCAPED_UNICODE));
check('预约开台后预约转已核销并绑定 orderId',
    $resvAfter && (string)$resvAfter['status'] === '已核销'
    && (int)$resvAfter['order_id'] === (int)($rOpen['data']['orderId'] ?? 0),
    json_encode($resvAfter, JSON_UNESCAPED_UNICODE));
check('预约开台后桌台用餐中、订金/客户名/订单同步',
    $tableAfter && (string)$tableAfter['Status'] === '用餐中'
    && (int)$tableAfter['OrderId'] === (int)($rOpen['data']['orderId'] ?? 0)
    && (float)$tableAfter['Deposit'] === 25.0
    && (string)$tableAfter['CustomerName'] === '预约客人甲'
    && (int)$tableAfter['ReservationId'] === 0,
    json_encode($tableAfter, JSON_UNESCAPED_UNICODE));

// P2：预约手机号不得进入订单备注/订单详情/打印事件/任务
$resvOrderId = (int)($rOpen['data']['orderId'] ?? 0);
$resvSubmit = $ctl->tOrderSubmit([
    'orderId' => $resvOrderId, 'operatorNo' => 'M5W1', 'device' => '点餐宝',
    'items' => [['productId' => $productId, 'qty' => 1]],
    'clientActionId' => 'm5-resv-submit',
], TOKEN_WAITER);
$orderDetail = $ctl->tOrderDetail(['id' => $resvOrderId], TOKEN_WAITER);
$printEventPayload = json_encode(rows($pdo, 'SELECT payload FROM tbl_print_events WHERE order_id=:o',
    [':o' => $resvOrderId]), JSON_UNESCAPED_UNICODE);
// 用真实 Planner 生成打印任务，再检查任务票面（ESC/POS 字节流）不含原始手机号。
$consumer = new \app\print\PrintPlanConsumer();
$planRes = $consumer->runBatch($pdo, 300);
$printTasks = rows($pdo, 'SELECT payload,payload_format FROM tbl_print_tasks WHERE ref=:r',
    [':r' => (string)($orderAfter['OrderNo'] ?? '')]);
$taskText = '';
foreach ($printTasks as $pt) {
    if ((string)$pt['payload_format'] === 'receipt_json') {
        $taskText .= (string)$pt['payload'];
    } else {
        $raw = base64_decode((string)$pt['payload'], true);
        $taskText .= $raw === false ? '' : (string)@iconv('GB18030', 'UTF-8//IGNORE', $raw);
    }
}
$printTaskPayload = json_encode(['rows' => count($printTasks), 'text' => $taskText], JSON_UNESCAPED_UNICODE);
check('预约开台订单备注不含手机号（原始/脱敏均不写）',
    strpos((string)($orderAfter['Remark'] ?? ''), '13800008000') === false
    && strpos((string)($orderAfter['Remark'] ?? ''), '138****8000') === false,
    (string)($orderAfter['Remark'] ?? ''));
check('预约开台响应不含原始手机号',
    strpos(json_encode($rOpen, JSON_UNESCAPED_UNICODE), '13800008000') === false);
check('订单详情/打印事件/打印任务不含原始手机号',
    !empty($resvSubmit['success']) && count($printTasks) > 0
    && strpos(json_encode($orderDetail, JSON_UNESCAPED_UNICODE), '13800008000') === false
    && strpos($printEventPayload, '13800008000') === false
    && strpos($printTaskPayload, '13800008000') === false,
    json_encode(['orderDetail' => $orderDetail, 'events' => $printEventPayload,
        'tasks' => $printTaskPayload, 'plan' => $planRes], JSON_UNESCAPED_UNICODE));
evidence('m5_phone_leak', [
    'order_remark' => (string)($orderAfter['Remark'] ?? ''),
    'print_task_rows' => count($printTasks),
    'raw_phone_in_order_detail' => strpos(json_encode($orderDetail, JSON_UNESCAPED_UNICODE), '13800008000') !== false,
    'raw_phone_in_print_event' => strpos($printEventPayload, '13800008000') !== false,
    'raw_phone_in_print_task' => strpos($printTaskPayload, '13800008000') !== false,
    'response_has_raw_phone' => strpos(json_encode($rOpen, JSON_UNESCAPED_UNICODE), '13800008000') !== false,
]);

// 三端同源：老板/收银/点餐宝共用 tableListCore
$list = $ctl->tTableList(SHOP);
$listRow = null;
foreach (($list['list'] ?? []) as $row) {
    if ((int)$row['id'] === $tResvOpen) { $listRow = $row; break; }
}
check('三端读取到同一用餐状态/订单关联',
    $listRow && (string)$listRow['state'] === 'dining'
    && (int)$listRow['orderId'] === (int)($rOpen['data']['orderId'] ?? 0)
    && (int)$listRow['people'] === 5);
evidence('m5_three_end_sync', ['list_row' => $listRow, 'reservation' => $resvAfter, 'order' => $orderAfter]);

// =====================================================================
// B5-14 取消预约与订金去向
// =====================================================================
echo "\n=== B5-14 取消预约 ===\n";
$tCancel = $makeTable('M5区', 'M5-CANCEL');
$resvCancel = $makeResv($tCancel, 'M5-CANCEL', '待核销', 30.0, 4);
$beforeOrders = $orderCount();
$missingDest = $ctl->tOpenRoute([
    'tableId' => $tCancel, 'mode' => 'cancel', 'clientActionId' => 'm5-cancel-missing',
], TOKEN_WAITER);
$resvMissing = $resvRow($resvCancel);
check('有订金取消缺失去向：拒绝且无副作用',
    empty($missingDest['success']) && $orderCount() === $beforeOrders
    && (string)$resvMissing['status'] === '待核销'
    && (int)($tableRow($tCancel)['ReservationId'] ?? 0) === $resvCancel);
$badDest = $ctl->tOpenRoute([
    'tableId' => $tCancel, 'mode' => 'cancel', 'depositDest' => '非法去向',
    'clientActionId' => 'm5-cancel-bad',
], TOKEN_WAITER);
check('有订金取消非法去向：拒绝且无副作用',
    empty($badDest['success']) && $orderCount() === $beforeOrders
    && (string)($resvRow($resvCancel)['status'] ?? '') === '待核销');
$goodDest = $ctl->tOpenRoute([
    'tableId' => $tCancel, 'mode' => 'cancel', 'depositDest' => '原路退回',
    'clientActionId' => 'm5-cancel-good',
], TOKEN_WAITER);
$resvCancelled = $resvRow($resvCancel);
$tableCancelled = $tableRow($tCancel);
check('有订金取消合法去向：成功并释放桌台',
    !empty($goodDest['success']) && $orderCount() === $beforeOrders
    && (string)$resvCancelled['status'] === '已退'
    && (string)$resvCancelled['deposit_dest'] === '原路退回'
    && (string)$tableCancelled['Status'] === '空闲'
    && (int)$tableCancelled['ReservationId'] === 0
    && (int)$tableCancelled['OrderId'] === 0,
    json_encode(['resp' => $goodDest, 'resv' => $resvCancelled, 'table' => $tableCancelled], JSON_UNESCAPED_UNICODE));

$tNoDep = $makeTable('M5区', 'M5-NODEP');
$resvNoDep = $makeResv($tNoDep, 'M5-NODEP', '待核销', 0.0, 2);
$rNoDep = $ctl->tOpenRoute([
    'tableId' => $tNoDep, 'mode' => 'cancel', 'clientActionId' => 'm5-cancel-nodep',
], TOKEN_WAITER);
check('无订金取消成功且不需要去向',
    !empty($rNoDep['success']) && (string)($resvRow($resvNoDep)['status'] ?? '') === '已退'
    && (string)($tableRow($tNoDep)['Status'] ?? '') === '空闲');
$noDepAgain = $ctl->tOpenRoute([
    'tableId' => $tNoDep, 'mode' => 'cancel', 'clientActionId' => 'm5-cancel-nodep-2',
], TOKEN_WAITER);
check('重复取消已取消预约明确失败且无副作用',
    empty($noDepAgain['success']) && $orderCount() === $beforeOrders);
evidence('m5_cancel_matrix', [
    'missing_dest' => $missingDest, 'bad_dest' => $badDest,
    'good_dest' => $goodDest, 'no_deposit' => $rNoDep,
]);

// 已取消/已核销/已过期/超时待核销不能预约开台
$statusCases = [
    ['已核销', '已核销', '+2 hours'],
    ['已退', '已退', '+2 hours'],
    ['已过期', '已过期', '-1 hour'],
    ['待核销但已过 end_at', '待核销', '-1 hour'],
];
$statusResults = [];
foreach ($statusCases as $idx => [$label, $status, $endMod]) {
    $t = $makeTable('M5区', 'M5-STATUS' . $idx);
    $rid = $makeResv($t, 'M5-STATUS' . $idx, $status, 0.0, 2, $endMod);
    // 对非待核销状态，保留桌台 ReservationId 以验证状态拦截
    if ($status !== '待核销') {
        $pdo->prepare("UPDATE tbl_tables SET Status='已预订',ReservationId=:r WHERE Id=:i")
            ->execute([':r' => $rid, ':i' => $t]);
    }
    $before = $orderCount();
    $rr = $ctl->tOpenRoute([
        'tableId' => $t, 'mode' => 'reservation', 'people' => 2,
        'clientActionId' => 'm5-status-' . $idx,
    ], TOKEN_WAITER);
    $statusResults[$label] = $rr;
    check('不可用预约拒绝开台：' . $label,
        empty($rr['success']) && $orderCount() === $before,
        json_encode($rr, JSON_UNESCAPED_UNICODE));
}
evidence('m5_reservation_state_matrix', $statusResults);

// =====================================================================
// 双进程并发：散客 vs 散客；预约 vs 散客
// =====================================================================
echo "\n=== M5 并发开台 ===\n";
$worker = __DIR__ . DIRECTORY_SEPARATOR . 'b5-m5-concurrency-worker.php';
$runWorkers = function (array $a, array $b) use ($worker, $ctx): array {
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'b5m5_' . bin2hex(random_bytes(6));
    mkdir($dir, 0700, true);
    $fileA = $dir . DIRECTORY_SEPARATOR . 'a.json';
    $fileB = $dir . DIRECTORY_SEPARATOR . 'b.json';
    file_put_contents($fileA, json_encode($a, JSON_UNESCAPED_UNICODE));
    file_put_contents($fileB, json_encode($b, JSON_UNESCAPED_UNICODE));
    $spawn = function (string $file) use ($worker, $dir): array {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($worker) . ' '
            . escapeshellarg($file) . ' ' . escapeshellarg($dir);
        $pipes = [];
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) return [null, []];
        fclose($pipes[0]);
        return [$proc, $pipes];
    };
    [$p1, $pipes1] = $spawn($fileA);
    [$p2, $pipes2] = $spawn($fileB);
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

$tConc = $makeTable('M5区', 'M5-CONC');
[$readyC, $c1, $c2, $errC, $ca, $cb, $rawCA, $rawCB] = $runWorkers(
    ['tableId' => $tConc, 'mode' => 'walkin', 'people' => 2, 'clientActionId' => 'm5-conc-a'],
    ['tableId' => $tConc, 'mode' => 'walkin', 'people' => 2, 'clientActionId' => 'm5-conc-b']
);
$concOrders = (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_orders WHERE TableNo=:t', [':t' => 'M5-CONC']);
$concOk = (int)!empty($ca['ok']) + (int)!empty($cb['ok']);
check('双进程并发开同一空闲桌：仅一个成功、仅一张订单',
    $readyC === 2 && $c1 === 0 && $c2 === 0 && is_array($ca) && is_array($cb)
    && $concOk === 1 && $concOrders === 1,
    "ready={$readyC} codes={$c1}/{$c2} ok={$concOk} orders={$concOrders} err=" . trim($errC) . " out={$rawCA} {$rawCB}");

$tConcR = $makeTable('M5区', 'M5-CONC-R');
$resvConc = $makeResv($tConcR, 'M5-CONC-R', '待核销', 0.0, 3);
[$readyR, $r1c, $r2c, $errR, $ra, $rb, $rawRA, $rawRB] = $runWorkers(
    ['tableId' => $tConcR, 'mode' => 'reservation', 'people' => 3, 'clientActionId' => 'm5-conc-resv'],
    ['tableId' => $tConcR, 'mode' => 'walkin', 'people' => 3, 'clientActionId' => 'm5-conc-walkin']
);
$concROrders = (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_orders WHERE TableNo=:t', [':t' => 'M5-CONC-R']);
$resvConcAfter = $resvRow($resvConc);
$concROk = (int)!empty($ra['ok']) + (int)!empty($rb['ok']);
$resvStateOk = in_array((string)$resvConcAfter['status'], ['已核销', '已退'], true);
check('预约开台与散客占用并发：仅一个成功、无半写状态',
    $readyR === 2 && $r1c === 0 && $r2c === 0 && is_array($ra) && is_array($rb)
    && $concROk === 1 && $concROrders === 1 && $resvStateOk
    && (string)($tableRow($tConcR)['Status'] ?? '') === '用餐中',
    "ready={$readyR} codes={$r1c}/{$r2c} ok={$concROk} orders={$concROrders} resv={$resvConcAfter['status']} err=" . trim($errR) . " out={$rawRA} {$rawRB}");
evidence('m5_concurrency', [
    'walkin_walkin' => ['ready' => $readyC, 'codes' => [$c1, $c2], 'ok' => $concOk,
        'orders' => $concOrders, 'a' => $ca, 'b' => $cb],
    'reservation_walkin' => ['ready' => $readyR, 'codes' => [$r1c, $r2c], 'ok' => $concROk,
        'orders' => $concROrders, 'reservation' => $resvConcAfter, 'a' => $ra, 'b' => $rb],
]);

// =====================================================================
// 汇总
// =====================================================================
echo "\nB5_M5_TESTS PASS={$passCount} FAIL={$failCount}\n";
if ($failCount === 0) {
    $base->exec('DROP DATABASE IF EXISTS `' . TEST_DB . '`');
    echo "TEST_DB_DROPPED " . TEST_DB . "\n";
    exit(0);
}
echo "TEST_DB_KEPT " . TEST_DB . " (diagnostics)\n";
exit(1);
