<?php

declare(strict_types=1);

/**
 * 撤单/撤台密码、原因与结构化审计回归（2026-11-19）。
 *
 * 每次运行重建隔离库 cashreg_cancel_audit_test：
 *   schema.sql → 删除审计表 → 连跑两次迁移（验证建表与幂等）→ 跑场景。
 *
 * 用法：
 *   M1_TEST_USER=wsluser M1_TEST_PASS=wsluser php tools/order-cancel-audit-tests.php
 *
 * 验证安装包 SQL 资源时：
 *   CANCEL_AUDIT_SQL_SOURCE=offline/install-resources/db \
 *   M1_TEST_USER=wsluser M1_TEST_PASS=wsluser php tools/order-cancel-audit-tests.php
 *
 * 默认 SQL 源为根目录 db；安装包路径必须单独跑一次（历史 blocker：
 * offline/install-resources/db 未同步会导致新机器缺审计表）。
 */

$root = dirname(__DIR__);
$sqlSource = getenv('CANCEL_AUDIT_SQL_SOURCE') ?: ($root . '/db');
$sqlSource = rtrim(str_replace('\\', '/', $sqlSource), '/');
$dsnBase = getenv('M1_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('M1_TEST_USER') ?: 'wsluser';
$pass = getenv('M1_TEST_PASS') ?: 'wsluser';
const TEST_DB = 'cashreg_cancel_audit_test';
const SHOP = 'SH-CANCEL-AUDIT';
const MACHINE = 'CANCEL-TEST-01';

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

function row(PDO $pdo, string $sql, array $params = []): ?array
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r === false ? null : $r;
}

function callAction(\app\controllers\TblgoodsController $controller, string $method, array $body): array
{
    Yii::$app->request->setRawBody(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    return $controller->{$method}();
}

function makeCashier(PDO $pdo, string $shop, string $no, string $name, string $role,
                     string $token, ?string $pwd = null, string $phone = ''): void
{
    $pdo->prepare(
        'INSERT INTO tbl_cashiers
           (employee_no,name,phone,password_hash,return_password_hash,role,shop_code,status,token,token_expires_at)
         VALUES (?,?,?,\'x\',?,?,?,? ,? ,?)'
    )->execute([
        $no, $name, $phone !== '' ? $phone : ('139' . substr(str_pad((string)random_int(0, 99999999), 8, '0', STR_PAD_LEFT), 0, 8)),
        $pwd !== null ? password_hash($pwd, PASSWORD_DEFAULT) : null,
        $role, $shop, '正常', $token, date('Y-m-d H:i:s', time() + 86400),
    ]);
}

/** 建菜品 + 订单 + 一行明细，返回 [orderId, productId, itemId] */
function makeOrder(PDO $pdo, string $shop, string $orderNo, string $tableNo,
                   float $amount, int $qty, float $stock = 100.0, int $mergedInto = 0): array
{
    execSql($pdo,
        "INSERT INTO tbl_products(shop_code,code,name,category,price,stock_qty,use_stock,soldout,price_mode,stall_id)
         VALUES(:s,:code,:name,'测试',10.00,:stock,1,0,'unit',0)",
        [':s' => $shop, ':code' => 'P-' . $orderNo, ':name' => '菜-' . $orderNo, ':stock' => $stock]);
    $pid = (int)$pdo->lastInsertId();

    execSql($pdo,
        "INSERT INTO tbl_orders(shop_code,OrderNo,TableNo,Status,Time,Cashier,Amount,Subtotal,Discount,
             ItemCount,QtyCount,Dishes,ServiceFee,PromoAmount,MemberDiscount,CouponDiscount,merged_into_id)
         VALUES(:s,:no,:table,'进行中',:t,'测试',:amount,:sub,0,1,:qty,'[]',0,0,0,0,:merged)",
        [':s' => $shop, ':no' => $orderNo, ':table' => $tableNo, ':t' => date('Y-m-d H:i:s'),
         ':amount' => $amount, ':sub' => $amount, ':qty' => $qty, ':merged' => $mergedInto]);
    $oid = (int)$pdo->lastInsertId();

    execSql($pdo,
        "INSERT INTO tbl_order_items(shop_code,order_id,product_id,product_name,price,qty,spec,served_qty,return_qty,refunded_qty,item_note)
         VALUES(:s,:o,:p,:n,10.00,:qty,'',0,0,0,'')",
        [':s' => $shop, ':o' => $oid, ':p' => $pid, ':n' => '菜-' . $orderNo, ':qty' => $qty]);
    $iid = (int)$pdo->lastInsertId();
    return [$oid, $pid, $iid];
}

function makeTable(PDO $pdo, string $shop, string $tableNo, int $orderId, float $amount, int $qty): int
{
    execSql($pdo,
        "INSERT INTO tbl_tables(shop_code,TableNo,Area,Status,OrderId,Amount,OrderedCount)
         VALUES(:s,:no,'测试区','用餐中',:o,:a,:q)",
        [':s' => $shop, ':no' => $tableNo, ':o' => $orderId, ':a' => $amount, ':q' => $qty]);
    return (int)$pdo->lastInsertId();
}

function makeKds(PDO $pdo, string $shop, string $orderNo, int $orderId, int $itemId, int $pid, int $qty): void
{
    execSql($pdo,
        "INSERT INTO tbl_kds_tickets(shop_code,order_id,order_no,item_id,product_id,product_name,total_qty,state,order_time,table_no)
         VALUES(:s,:o,:no,:i,:p,:n,:q,'pending_prep',:t,'')",
        [':s' => $shop, ':o' => $orderId, ':no' => $orderNo, ':i' => $itemId, ':p' => $pid,
         ':n' => '菜-' . $orderNo, ':q' => $qty, ':t' => date('Y-m-d H:i:s')]);
}

function makePickup(PDO $pdo, string $shop, string $orderNo, int $orderId): void
{
    execSql($pdo,
        "INSERT INTO tbl_pickups(shop_code,pickup_no,prefix,seq,order_id,source,table_no,status)
         VALUES(:s,'A-001','A',1,:o,'堂食','','制作中')",
        [':s' => $shop, ':o' => $orderId]);
}

function auditsOf(PDO $pdo, string $shop, string $orderNo): array
{
    $st = $pdo->prepare('SELECT * FROM tbl_order_cancel_audits WHERE shop_code = ? AND order_no = ? ORDER BY id ASC');
    $st->execute([$shop, $orderNo]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

// ============================================================
// 隔离库：schema + 审计表迁移（删表后连跑两次，验证建表与幂等）
// ============================================================
$base = pdoBase($dsnBase, $user, $pass);
$base->exec('DROP DATABASE IF EXISTS `' . TEST_DB . '`');
$base->exec('CREATE DATABASE `' . TEST_DB . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci');
$pdo = pdoBase($dsnBase, $user, $pass, TEST_DB);
echo "SQL_SOURCE {$sqlSource}\n";
if (!is_file($sqlSource . '/schema.sql')) {
    fwrite(STDERR, "schema missing: {$sqlSource}/schema.sql\n");
    exit(2);
}
$migration = $sqlSource . '/migrations/20261119_01_order_cancel_audit.sql';
if (!is_file($migration)) {
    fwrite(STDERR, "migration missing: {$migration}\n");
    exit(2);
}
runFile($pdo, TEST_DB, $sqlSource . '/schema.sql');
$pdo->exec('DROP TABLE IF EXISTS `tbl_order_cancel_audits`');
runFile($pdo, TEST_DB, $migration);
$exists1 = scalar($pdo, "SHOW TABLES LIKE 'tbl_order_cancel_audits'");
runFile($pdo, TEST_DB, $migration);   // 幂等复跑
$exists2 = scalar($pdo, "SHOW TABLES LIKE 'tbl_order_cancel_audits'");
check('迁移创建 tbl_order_cancel_audits', $exists1 === 'tbl_order_cancel_audits');
check('迁移可重复执行（幂等）', $exists2 === 'tbl_order_cancel_audits');

// ---------- 种子数据 ----------
execSql($pdo, 'INSERT INTO tbl_sys_shop_info(shop_code,shop_name) VALUES(?,?)', [SHOP, '撤单审计测试店']);
execSql($pdo,
    "INSERT INTO tbl_device_binds(machine_code,shop_code,terminal_no,bind_code,device_name,bound_at,status,created_at)
     VALUES(:m,:s,'01','TEST','撤单审计测试',:t,'正常',:t)",
    [':m' => MACHINE, ':s' => SHOP, ':t' => date('Y-m-d H:i:s')]);

makeCashier($pdo, SHOP, 'MGR', '测试店长', '店长', 'cancel-mgr-token', '1111', '13900000001');
makeCashier($pdo, SHOP, 'ADMIN', '测试管理员', '管理员', 'cancel-admin-token', '2222', '13900000002');
makeCashier($pdo, SHOP, 'BOSS', '测试老板', '老板', 'cancel-boss-token', '3333', '13900000003');
makeCashier($pdo, SHOP, 'CASH', '测试收银员', '收银员', 'cancel-cash-token', '1234', '13900000004');
makeCashier($pdo, SHOP, 'CASH2', '未设密码收银员', '收银员', 'cancel-cash2-token', null, '13900000005');
makeCashier($pdo, SHOP, 'CASH3', '另一收银员', '收银员', 'cancel-cash3-token', '5678', '13900000006');
// 管理层未设置密码：门店开启撤单密码时必须被后端拒绝
makeCashier($pdo, SHOP, 'MGR2', '未设密码店长', '店长', 'cancel-mgr2-token', null, '13900000007');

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
Yii::$app->request->headers->set('X-Machine-Code', MACHINE);
$controller = new \app\controllers\TblgoodsController('tblgoods', Yii::$app);

try {
    // ========================================================
    // 1. 直接点餐撤单：密码正确 → 成功 + 审计 + 原语义
    // ========================================================
    [$q1, $qp1, $qi1] = makeOrder($pdo, SHOP, 'CA-Q1', '', 20, 2);
    makePickup($pdo, SHOP, 'CA-Q1', $q1);
    makeKds($pdo, SHOP, 'CA-Q1', $q1, $qi1, $qp1, 2);
    $bodyQ1 = [
        'orderId' => $q1, 'tableId' => 0, 'reason' => '顾客取消',
        'cancelPassword' => '1234', 'operatorNo' => 'CASH', 'device' => '收银机',
        'clientActionId' => 'audit_q1',
    ];
    $resQ1 = callAction($controller, 'actionTableOrderCancel', $bodyQ1);
    check('直接点餐撤单成功（收银员密码正确）', !empty($resQ1['success']),
        json_encode($resQ1, JSON_UNESCAPED_UNICODE));
    check('撤单后订单已作废', (string)scalar($pdo, 'SELECT Status FROM tbl_orders WHERE Id=?', [$q1]) === '已作废');
    check('撤单后库存只回补有效 2 份', (float)scalar($pdo,
        'SELECT stock_qty FROM tbl_products WHERE id=?', [$qp1]) === 102.0);
    $kdsQ1 = row($pdo, 'SELECT return_qty, returned FROM tbl_kds_tickets WHERE item_id=?', [$qi1]);
    check('撤单后 KDS 票整票关闭', $kdsQ1 && (int)$kdsQ1['return_qty'] === 2 && (int)$kdsQ1['returned'] === 1);
    check('撤单后取餐队列删除', (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_pickups WHERE order_id=?', [$q1]) === 0);
    check('撤单生成 cancel 打印事件', (int)scalar($pdo,
        "SELECT COUNT(*) FROM tbl_print_events WHERE shop_code=? AND event_type='cancel'", [SHOP]) === 1);

    $aQ1 = auditsOf($pdo, SHOP, 'CA-Q1');
    check('直接点餐生成一条审计', count($aQ1) === 1);
    $aQ1 = $aQ1[0] ?? [];
    check('审计订单模式=quick', ($aQ1['order_mode'] ?? '') === 'quick');
    check('审计原因=用户填写', ($aQ1['reason'] ?? '') === '顾客取消');
    check('审计操作员工/角色/设备',
        ($aQ1['operator_no'] ?? '') === 'CASH'
        && ($aQ1['operator_name'] ?? '') === '测试收银员'
        && ($aQ1['operator_role'] ?? '') === '收银员'
        && ($aQ1['device'] ?? '') === '收银机');
    check('审计密码标记 required=1/verified=1',
        (int)($aQ1['password_required'] ?? 0) === 1
        && (int)($aQ1['password_verified'] ?? 0) === 1);
    check('审计金额/项数正确',
        (float)($aQ1['total_amount'] ?? 0) === 20.0 && (int)($aQ1['item_count'] ?? 0) === 1);
    $snapQ1 = json_decode((string)($aQ1['items_snapshot'] ?? '[]'), true);
    check('审计快照记录有效菜品数量',
        is_array($snapQ1) && count($snapQ1) === 1 && (int)($snapQ1[0]['qty'] ?? 0) === 2);
    check('审计记录不保存密码/哈希',
        strpos(json_encode($aQ1, JSON_UNESCAPED_UNICODE), '1234') === false
        && strpos(json_encode($aQ1, JSON_UNESCAPED_UNICODE), '$2y$') === false);

    // ========================================================
    // 2. 桌台撤单：密码正确 → 成功 + 桌台释放 + 审计 table
    // ========================================================
    [$t1, $tp1, $ti1] = makeOrder($pdo, SHOP, 'CA-T1', 'T-01', 30, 3);
    $tableT1 = makeTable($pdo, SHOP, 'T-01', $t1, 30, 3);
    $bodyT1 = [
        'orderId' => $t1, 'tableId' => $tableT1, 'reason' => '客人离店',
        'cancelPassword' => '1234', 'operatorNo' => 'CASH', 'device' => '收银机',
        'clientActionId' => 'audit_t1',
    ];
    $resT1 = callAction($controller, 'actionTableOrderCancel', $bodyT1);
    check('桌台撤单成功（收银员密码正确）', !empty($resT1['success']),
        json_encode($resT1, JSON_UNESCAPED_UNICODE));
    check('桌台撤单后桌台释放', (string)scalar($pdo, 'SELECT Status FROM tbl_tables WHERE Id=?', [$tableT1]) === '空闲');
    $aT1 = auditsOf($pdo, SHOP, 'CA-T1')[0] ?? [];
    check('桌台审计 mode=table 且记录桌台',
        ($aT1['order_mode'] ?? '') === 'table'
        && (int)($aT1['table_id'] ?? 0) === $tableT1
        && ($aT1['table_no'] ?? '') === 'T-01');
    check('桌台审计金额=30', (float)($aT1['total_amount'] ?? 0) === 30.0);

    // ========================================================
    // 3. 原因校验：空/全空格/超 100 字/缺操作员
    // ========================================================
    [$r1, $rp1, $ri1] = makeOrder($pdo, SHOP, 'CA-R1', '', 10, 1);
    $reasonBase = [
        'orderId' => $r1, 'tableId' => 0, 'cancelPassword' => '1234',
        'operatorNo' => 'CASH', 'device' => '收银机', 'clientActionId' => 'audit_r1',
    ];
    $resEmpty = callAction($controller, 'actionTableOrderCancel', array_merge($reasonBase, ['reason' => '']));
    check('空原因拒绝并返回 E_CANCEL_REASON_REQUIRED',
        empty($resEmpty['success']) && ($resEmpty['code'] ?? '') === 'E_CANCEL_REASON_REQUIRED',
        json_encode($resEmpty, JSON_UNESCAPED_UNICODE));
    $resSpace = callAction($controller, 'actionTableOrderCancel', array_merge($reasonBase, ['reason' => '   ']));
    check('全空格原因拒绝', empty($resSpace['success']) && ($resSpace['code'] ?? '') === 'E_CANCEL_REASON_REQUIRED');
    $resLong = callAction($controller, 'actionTableOrderCancel',
        array_merge($reasonBase, ['reason' => str_repeat('长', 101)]));
    check('超过 100 字原因拒绝', empty($resLong['success']) && ($resLong['code'] ?? '') === 'E_CANCEL_REASON_REQUIRED');
    $resNoOp = callAction($controller, 'actionTableOrderCancel',
        ['orderId' => $r1, 'reason' => '顾客取消', 'cancelPassword' => '1234', 'clientActionId' => 'audit_no_op']);
    check('缺少操作员拒绝并返回 E_CANCEL_OPERATOR_REQUIRED',
        empty($resNoOp['success']) && ($resNoOp['code'] ?? '') === 'E_CANCEL_OPERATOR_REQUIRED',
        json_encode($resNoOp, JSON_UNESCAPED_UNICODE));
    check('原因校验失败不写审计', count(auditsOf($pdo, SHOP, 'CA-R1')) === 0);
    check('原因校验失败订单仍为进行中',
        (string)scalar($pdo, 'SELECT Status FROM tbl_orders WHERE Id=?', [$r1]) === '进行中');

    // ========================================================
    // 4. 密码校验：缺密码 / 错误 / 未设置
    // ========================================================
    [$r2, $rp2, $ri2] = makeOrder($pdo, SHOP, 'CA-R2', '', 10, 1);
    $pwdBase = [
        'orderId' => $r2, 'tableId' => 0, 'reason' => '顾客取消',
        'operatorNo' => 'CASH', 'device' => '收银机',
    ];
    $resNoPwd = callAction($controller, 'actionTableOrderCancel', array_merge($pwdBase, ['clientActionId' => 'audit_p1']));
    check('缺密码拒绝并返回 E_CANCEL_PASSWORD_REQUIRED',
        empty($resNoPwd['success']) && ($resNoPwd['code'] ?? '') === 'E_CANCEL_PASSWORD_REQUIRED');
    $resBadPwd = callAction($controller, 'actionTableOrderCancel',
        array_merge($pwdBase, ['cancelPassword' => '9999', 'clientActionId' => 'audit_p2']));
    check('错误密码拒绝并返回 E_CANCEL_PASSWORD_INVALID',
        empty($resBadPwd['success']) && ($resBadPwd['code'] ?? '') === 'E_CANCEL_PASSWORD_INVALID');
    $resNoSet = callAction($controller, 'actionTableOrderCancel',
        array_merge($pwdBase, ['operatorNo' => 'CASH2', 'cancelPassword' => '1234', 'clientActionId' => 'audit_p3']));
    check('未设密码员工拒绝并返回 E_CANCEL_PASSWORD_NOT_SET',
        empty($resNoSet['success']) && ($resNoSet['code'] ?? '') === 'E_CANCEL_PASSWORD_NOT_SET');
    check('密码校验失败不写审计', count(auditsOf($pdo, SHOP, 'CA-R2')) === 0);

    // ========================================================
    // 5. 2026-11-20 新规则：店长/管理员/老板撤单同样必须验密
    // ========================================================
    foreach ([
        ['MGR', '店长', 'CA-M1', '1111'],
        ['ADMIN', '管理员', 'CA-A1', '2222'],
        ['BOSS', '老板', 'CA-B1', '3333'],
    ] as [$opNo, $role, $orderNo, $rolePwd]) {
        [$oid] = makeOrder($pdo, SHOP, $orderNo, '', 10, 1);
        $cancelBase = [
            'orderId' => $oid, 'tableId' => 0, 'reason' => '管理层撤销',
            'operatorNo' => $opNo, 'device' => '收银机',
        ];
        $resNoPwd = callAction($controller, 'actionTableOrderCancel',
            array_merge($cancelBase, ['clientActionId' => 'audit_' . $orderNo . '_nopwd']));
        check("{$role}缺密码撤单被拒绝", empty($resNoPwd['success'])
            && ($resNoPwd['code'] ?? '') === 'E_CANCEL_PASSWORD_REQUIRED',
            json_encode($resNoPwd, JSON_UNESCAPED_UNICODE));
        $resShort = callAction($controller, 'actionTableOrderCancel',
            array_merge($cancelBase, ['cancelPassword' => '12', 'clientActionId' => 'audit_' . $orderNo . '_short']));
        check("{$role}非 4-8 位数字密码被拒绝", empty($resShort['success'])
            && ($resShort['code'] ?? '') === 'E_CANCEL_PASSWORD_INVALID',
            json_encode($resShort, JSON_UNESCAPED_UNICODE));
        $resBad = callAction($controller, 'actionTableOrderCancel',
            array_merge($cancelBase, ['cancelPassword' => '9999', 'clientActionId' => 'audit_' . $orderNo . '_bad']));
        check("{$role}错误密码撤单被拒绝", empty($resBad['success'])
            && ($resBad['code'] ?? '') === 'E_CANCEL_PASSWORD_INVALID',
            json_encode($resBad, JSON_UNESCAPED_UNICODE));
        check("{$role}密码校验失败不写审计", count(auditsOf($pdo, SHOP, $orderNo)) === 0);
        $res = callAction($controller, 'actionTableOrderCancel',
            array_merge($cancelBase, ['cancelPassword' => $rolePwd, 'clientActionId' => 'audit_' . $orderNo]));
        $audit = auditsOf($pdo, SHOP, $orderNo)[0] ?? [];
        check("{$role}正确密码撤单成功并写审计", !empty($res['success'])
            && count(auditsOf($pdo, SHOP, $orderNo)) === 1,
            json_encode($res, JSON_UNESCAPED_UNICODE));
        check("{$role}审计 password_required=1/verified=1",
            (int)($audit['password_required'] ?? -1) === 1
            && (int)($audit['password_verified'] ?? -1) === 1);
    }
    // 管理层未设置密码：即使角色最高权限也必须拒绝
    [$mgrNoPwdOrder] = makeOrder($pdo, SHOP, 'CA-M2', '', 10, 1);
    $resMgrNoPwd = callAction($controller, 'actionTableOrderCancel', [
        'orderId' => $mgrNoPwdOrder, 'tableId' => 0, 'reason' => '未设密码店长撤销',
        'operatorNo' => 'MGR2', 'cancelPassword' => '1234', 'device' => '收银机',
        'clientActionId' => 'audit_m2',
    ]);
    check('未设置密码的店长撤单被拒绝并返回 E_CANCEL_PASSWORD_NOT_SET',
        empty($resMgrNoPwd['success']) && ($resMgrNoPwd['code'] ?? '') === 'E_CANCEL_PASSWORD_NOT_SET',
        json_encode($resMgrNoPwd, JSON_UNESCAPED_UNICODE));
    check('未设密码店长撤单不写审计', count(auditsOf($pdo, SHOP, 'CA-M2')) === 0);

    // ========================================================
    // 6. 门店关闭撤单密码 → 所有角色免密，但仍须原因与审计
    // ========================================================
    execSql($pdo,
        "INSERT INTO tbl_shop_settings(shop_code,skey,svalue,updated_at)
         VALUES(:s,'pos_settings',:v,:t)
         ON DUPLICATE KEY UPDATE svalue=VALUES(svalue),updated_at=VALUES(updated_at)",
        [':s' => SHOP, ':v' => json_encode(['cashier' => ['cancelRequirePassword' => false]]), ':t' => date('Y-m-d H:i:s')]);
    [$s1] = makeOrder($pdo, SHOP, 'CA-S1', '', 10, 1);
    $resOff = callAction($controller, 'actionTableOrderCancel', [
        'orderId' => $s1, 'tableId' => 0, 'reason' => '顾客取消',
        'operatorNo' => 'CASH', 'device' => '收银机', 'clientActionId' => 'audit_s1',
    ]);
    $aOff = auditsOf($pdo, SHOP, 'CA-S1')[0] ?? [];
    check('关闭撤单密码后收银员可免密撤单', !empty($resOff['success']),
        json_encode($resOff, JSON_UNESCAPED_UNICODE));
    check('关闭密码仍写审计且标记 required=0',
        count(auditsOf($pdo, SHOP, 'CA-S1')) === 1
        && (int)($aOff['password_required'] ?? -1) === 0);
    [$s2] = makeOrder($pdo, SHOP, 'CA-S2', '', 10, 1);
    $resMgrOff = callAction($controller, 'actionTableOrderCancel', [
        'orderId' => $s2, 'tableId' => 0, 'reason' => '店长撤销',
        'operatorNo' => 'MGR', 'device' => '收银机', 'clientActionId' => 'audit_s2',
    ]);
    $aMgrOff = auditsOf($pdo, SHOP, 'CA-S2')[0] ?? [];
    check('关闭撤单密码后店长同样免密撤单', !empty($resMgrOff['success']),
        json_encode($resMgrOff, JSON_UNESCAPED_UNICODE));
    check('关闭密码店长审计标记 required=0',
        count(auditsOf($pdo, SHOP, 'CA-S2')) === 1
        && (int)($aMgrOff['password_required'] ?? -1) === 0);
    // 恢复默认开启
    execSql($pdo, "DELETE FROM tbl_shop_settings WHERE shop_code=? AND skey='pos_settings'", [SHOP]);

    // ========================================================
    // 7. 并台组：每个订单一条审计，共享批次号
    // ========================================================
    [$g1, $gp1, $gi1] = makeOrder($pdo, SHOP, 'CA-G1', 'G-01', 20, 2);
    [$g2, $gp2, $gi2] = makeOrder($pdo, SHOP, 'CA-G2', 'G-02', 10, 1, 100.0, $g1);
    $tableG1 = makeTable($pdo, SHOP, 'G-01', $g1, 20, 2);
    $tableG2 = makeTable($pdo, SHOP, 'G-02', $g2, 10, 1);
    $resG = callAction($controller, 'actionTableOrderCancel', [
        'orderId' => $g2, 'tableId' => $tableG1, 'reason' => '并台整组撤销',
        'cancelPassword' => '1234', 'operatorNo' => 'CASH', 'device' => '收银机',
        'clientActionId' => 'audit_merge',
    ]);
    $aG1 = auditsOf($pdo, SHOP, 'CA-G1');
    $aG2 = auditsOf($pdo, SHOP, 'CA-G2');
    check('并台组撤单成功', !empty($resG['success']), json_encode($resG, JSON_UNESCAPED_UNICODE));
    check('并台组每个订单各一条审计', count($aG1) === 1 && count($aG2) === 1);
    check('并台组审计共享同一 cancel_batch_id',
        ($aG1[0]['cancel_batch_id'] ?? '') !== '' && ($aG1[0]['cancel_batch_id'] ?? '') === ($aG2[0]['cancel_batch_id'] ?? ''));
    check('并台组订单全部作废',
        (string)scalar($pdo, 'SELECT Status FROM tbl_orders WHERE Id=?', [$g1]) === '已作废'
        && (string)scalar($pdo, 'SELECT Status FROM tbl_orders WHERE Id=?', [$g2]) === '已作废');
    check('并台组桌台全部释放',
        (string)scalar($pdo, 'SELECT Status FROM tbl_tables WHERE Id=?', [$tableG1]) === '空闲'
        && (string)scalar($pdo, 'SELECT Status FROM tbl_tables WHERE Id=?', [$tableG2]) === '空闲');

    // ========================================================
    // 8. 同一 clientActionId 重试：不重复作废/不重复审计
    // ========================================================
    [$d1, $dp1, $di1] = makeOrder($pdo, SHOP, 'CA-D1', '', 10, 1);
    $bodyD1 = [
        'orderId' => $d1, 'tableId' => 0, 'reason' => '顾客取消',
        'cancelPassword' => '1234', 'operatorNo' => 'CASH', 'device' => '收银机',
        'clientActionId' => 'audit_retry_d1',
    ];
    $resD1 = callAction($controller, 'actionTableOrderCancel', $bodyD1);
    $resD1b = callAction($controller, 'actionTableOrderCancel', $bodyD1);
    check('首次撤单成功', !empty($resD1['success']));
    check('同键重试返回成功快照', !empty($resD1b['success']));
    check('同键重试不重复审计', count(auditsOf($pdo, SHOP, 'CA-D1')) === 1);
    check('同键重试库存不重复回补',
        (float)scalar($pdo, 'SELECT stock_qty FROM tbl_products WHERE id=?', [$dp1]) === 101.0);

    // ========================================================
    // 9. 审计写入失败 → 整单回滚（订单/库存/KDS/桌台均不变）
    // ========================================================
    [$f1, $fp1, $fi1] = makeOrder($pdo, SHOP, 'CA-F1', 'F-01', 20, 2);
    $tableF1 = makeTable($pdo, SHOP, 'F-01', $f1, 20, 2);
    makeKds($pdo, SHOP, 'CA-F1', $f1, $fi1, $fp1, 2);
    execSql($pdo, 'RENAME TABLE tbl_order_cancel_audits TO tbl_order_cancel_audits_tmp');
    try {
        $resF = callAction($controller, 'actionTableOrderCancel', [
            'orderId' => $f1, 'tableId' => $tableF1, 'reason' => '审计失败测试',
            'cancelPassword' => '1234', 'operatorNo' => 'CASH', 'device' => '收银机',
            'clientActionId' => 'audit_fail_f1',
        ]);
    } finally {
        execSql($pdo, 'RENAME TABLE tbl_order_cancel_audits_tmp TO tbl_order_cancel_audits');
    }
    check('审计写入失败返回 E_CANCEL_AUDIT_FAILED',
        empty($resF['success']) && ($resF['code'] ?? '') === 'E_CANCEL_AUDIT_FAILED',
        json_encode($resF, JSON_UNESCAPED_UNICODE));
    check('审计失败订单仍为进行中',
        (string)scalar($pdo, 'SELECT Status FROM tbl_orders WHERE Id=?', [$f1]) === '进行中');
    check('审计失败库存未回补',
        (float)scalar($pdo, 'SELECT stock_qty FROM tbl_products WHERE id=?', [$fp1]) === 100.0);
    check('审计失败 KDS 票未关闭',
        (int)scalar($pdo, 'SELECT return_qty FROM tbl_kds_tickets WHERE item_id=?', [$fi1]) === 0);
    check('审计失败桌台未释放',
        (string)scalar($pdo, 'SELECT Status FROM tbl_tables WHERE Id=?', [$tableF1]) === '用餐中');

    // ========================================================
    // 10. 审计查询：权限 + 过滤 + 字段 + 不泄露密码
    // ========================================================
    $totalAudits = (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_order_cancel_audits WHERE shop_code=?', [SHOP]);
    Yii::$app->request->headers->set('Authorization', 'Bearer cancel-mgr-token');
    $resList = callAction($controller, 'actionCancelAudits', [
        'page' => 1, 'pageSize' => 50,
        'dateFrom' => date('Y-m-d'), 'dateTo' => date('Y-m-d'),
    ]);
    $listData = $resList['data'] ?? [];
    check('老板/店长可查询撤单审计', ($resList['code'] ?? 0) === 200 && is_array($listData),
        json_encode($resList, JSON_UNESCAPED_UNICODE));
    check('审计列表总数与库一致', (int)($listData['total'] ?? -1) === $totalAudits,
        'total=' . ($listData['total'] ?? 'null') . ' db=' . $totalAudits);
    $listJson = json_encode($resList, JSON_UNESCAPED_UNICODE);
    check('审计接口不返回密码/哈希',
        strpos($listJson, '1234') === false && strpos($listJson, '$2y$') === false
        && strpos($listJson, 'return_password_hash') === false);
    $firstAudit = ($listData['list'] ?? [])[0] ?? [];
    check('审计行包含需求字段',
        isset($firstAudit['canceledAt'], $firstAudit['orderNo'], $firstAudit['orderMode'],
            $firstAudit['tableNo'], $firstAudit['operatorName'], $firstAudit['device'],
            $firstAudit['reason'], $firstAudit['totalAmount'], $firstAudit['itemCount'],
            $firstAudit['passwordVerified']));

    $resOp = callAction($controller, 'actionCancelAudits', ['page' => 1, 'pageSize' => 50, 'operatorNo' => 'CASH']);
    $opList = $resOp['data']['list'] ?? [];
    check('按操作员工过滤',
        $opList !== [] && count(array_filter($opList, fn($r) => $r['operatorNo'] !== 'CASH')) === 0);

    $resMode = callAction($controller, 'actionCancelAudits', ['page' => 1, 'pageSize' => 50, 'orderMode' => 'table']);
    $modeList = $resMode['data']['list'] ?? [];
    check('按直接点餐/桌台过滤',
        $modeList !== [] && count(array_filter($modeList, fn($r) => $r['orderMode'] !== 'table')) === 0);

    $resKw = callAction($controller, 'actionCancelAudits', ['page' => 1, 'pageSize' => 50, 'keyword' => 'CA-Q1']);
    check('按订单号关键字过滤', count($resKw['data']['list'] ?? []) === 1
        && (($resKw['data']['list'][0]['orderNo'] ?? '') === 'CA-Q1'));

    $resReasonKw = callAction($controller, 'actionCancelAudits', ['page' => 1, 'pageSize' => 50, 'keyword' => '并台整组']);
    check('按原因关键字过滤', count($resReasonKw['data']['list'] ?? []) === 2);

    $yesterday = date('Y-m-d', time() - 86400);
    $resOld = callAction($controller, 'actionCancelAudits', ['page' => 1, 'pageSize' => 50,
        'dateFrom' => $yesterday, 'dateTo' => $yesterday]);
    check('按日期范围过滤（昨天为空）', (int)($resOld['data']['total'] ?? -1) === 0);

    Yii::$app->request->headers->set('Authorization', 'Bearer cancel-cash-token');
    $resForbidden = callAction($controller, 'actionCancelAudits', ['page' => 1]);
    check('普通收银员无权查看审计',
        ($resForbidden['code'] ?? '') === 'E_CANCEL_AUDIT_FORBIDDEN',
        json_encode($resForbidden, JSON_UNESCAPED_UNICODE));
    Yii::$app->request->headers->remove('Authorization');
    $resAnon = callAction($controller, 'actionCancelAudits', ['page' => 1]);
    check('无令牌不可查看审计', ($resAnon['code'] ?? '') === 'E_CANCEL_AUDIT_FORBIDDEN');
} catch (\Throwable $e) {
    $failCount++;
    echo "FAIL 未处理异常 — {$e->getMessage()}\n";
    echo $e->getTraceAsString() . "\n";
}

echo "\nRESULT pass={$passCount} fail={$failCount}\n";
if ($failCount === 0) {
    $base->exec('DROP DATABASE IF EXISTS `' . TEST_DB . '`');
    echo "TEST_DB_DROPPED " . TEST_DB . "\n";
    exit(0);
}
echo "TEST_DB_KEPT " . TEST_DB . " (diagnostics)\n";
exit(1);
