<?php

declare(strict_types=1);

/**
 * 业务问题5 M3 契约测试
 * （B5-06 实付与找零；B5-08 会员充值赠送/幂等；B5-09 新人券与充值短信）。
 *
 * 隔离库：cashreg_b5_m3_test（每次重跑重建，不触碰业务库）。
 * 用法：
 *   M1_TEST_USER=wsluser M1_TEST_PASS=wsluser php tools/b5-m3-tests.php
 */

$root = dirname(__DIR__);
$dsnBase = getenv('M1_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('M1_TEST_USER') ?: '';
$pass = getenv('M1_TEST_PASS') ?: '';
if ($user === '') {
    fwrite(STDERR, "M1_TEST_USER is required\n");
    exit(2);
}

const TEST_DB = 'cashreg_b5_m3_test';
const SHOP = 'SH-1027';
const BOSS_TOKEN = 'm3-boss-token';
const CASHIER_TOKEN = 'm3-cashier-token';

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

class B5M3TestController extends \app\controllers\TblgoodsController
{
    public function tRaw(array $data, string $token = ''): void
    {
        if ($token !== '') {
            \Yii::$app->request->headers->set('Authorization', 'Bearer ' . $token);
        } else {
            \Yii::$app->request->headers->remove('Authorization');
        }
        \Yii::$app->request->setRawBody(json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    public function tPay(array $d)
    {
        if (empty($d['clientActionId'])) $d['clientActionId'] = 'testpay-' . bin2hex(random_bytes(6));
        $this->tRaw($d);
        return $this->actionPosOrderPay();
    }
    public function tCheckout(array $d)
    {
        if (empty($d['clientActionId'])) $d['clientActionId'] = 'testchk-' . bin2hex(random_bytes(6));
        $this->tRaw($d);
        return $this->actionTableCheckout();
    }
    public function tOrderDetail(array $d) { $this->tRaw($d); return $this->actionPosOrderDetail(); }
    public function tOrderList(array $d) { $this->tRaw($d); return $this->actionPosOrderList(); }
    public function tOrderRefund(array $d) { $this->tRaw($d); return $this->actionPosOrderRefund(); }
    public function tBossOrderDetail(array $d) { $this->tRaw($d, BOSS_TOKEN); return $this->actionBossOrderDetail(); }
    public function tBossMemberDetail(array $d) { $this->tRaw($d, BOSS_TOKEN); return $this->actionBossMemberDetail(); }
    public function tBossRecharge(array $d) { $this->tRaw($d, BOSS_TOKEN); return $this->actionBossMemberRecharge(); }
    public function tBossQuote(array $d) { $this->tRaw($d, BOSS_TOKEN); return $this->actionBossMemberRechargeQuote(); }
    public function tRecharge(array $d) { $this->tRaw($d); return $this->actionMemberRecharge(); }
    public function tQuote(array $d) { $this->tRaw($d); return $this->actionMemberRechargeQuote(); }
    public function tPlans() { $this->tRaw([]); return $this->actionMemberRechargePlans(); }
    public function tMemberCreate(array $d) { $this->tRaw($d); return $this->actionMemberCreate(); }
    public function tCouponRules() { $this->tRaw([]); return $this->actionMemberCouponRules(); }
    public function tRechargeForShop($shop, array $d) { return $this->memberRechargeCore($shop, $d, 'C001', '收银员甲'); }
    public function tSendSms($shop, $phone, $scene, $content) { return $this->sendSmsCore($shop, $phone, $scene, $content); }
}

$ctl = new B5M3TestController('tblgoods', \Yii::$app);

// ---------- 基础数据 ----------
$pdo->exec("INSERT INTO tbl_cashiers (employee_no,name,phone,password_hash,role,shop_code,status,token,token_expires_at)
 VALUES ('C001','收银员甲','13800001001','x','收银员','" . SHOP . "','正常','" . CASHIER_TOKEN . "','" . nowPlus('+1 day') . "'),
        ('B001','老板甲','13800001002','x','老板','" . SHOP . "','正常','" . BOSS_TOKEN . "','" . nowPlus('+1 day') . "')");
$pdo->exec("INSERT INTO tbl_member_level (shop_code,name,status,sort) VALUES ('" . SHOP . "','普通',1,1)");

$members = [];
foreach ([
    ['M3M001', '充值甲', 0.0, '正常'],
    ['M3M002', '充值乙', 0.0, '正常'],
    ['M3M003', '充值丙', 0.0, '正常'],
    ['M3M004', '并发同键', 0.0, '正常'],
    ['M3M005', '并发异键', 0.0, '正常'],
    ['M3M006', '退卡会员', 0.0, '已退卡'],
    ['M3M007', '余额会员', 1000.0, '正常'],
    ['M3M008', '低余额会员', 5.0, '正常'],
    ['M3M009', '幂等会员', 1000.0, '正常'],
] as $i => $m) {
    $pdo->prepare('INSERT INTO tbl_members (shop_code,card_no,name,phone,level,balance,gift_balance,recharge_total,gift_total,card_count,status)
        VALUES (:shop,:card,:name,:phone,\'普通\',:bal,0,0,0,0,:st)')
        ->execute([':shop' => SHOP, ':card' => $m[0], ':name' => $m[1],
            ':phone' => '1390000' . str_pad((string)($i + 1), 4, '0', STR_PAD_LEFT),
            ':bal' => $m[2], ':st' => $m[3]]);
    $members[$m[0]] = (int)$pdo->lastInsertId();
}

// 储值活动：P1 充100送20 / P2 充200送50 / P3 停用 / P4 过期 / P5 周几不符 / P6 仅会员 / P7 未生效 / P8 时段不符
$promoInsert = $pdo->prepare("INSERT INTO tbl_promotions
    (shop_code,name,ptype,rule_json,date_start,date_end,time_start,time_end,week_days,member_only,enabled)
    VALUES (:shop,:name,'储值赠送',:rule,:ds,:de,:ts,:te,:wd,:mo,:en)");
$allDays = ((int)date('N') % 7) + 1;   // 除今天外的一天
$promos = [
    ['P1', '充100送20', 100, 20, null, null, '', '', '', 0, 1],
    ['P2', '充200送50', 200, 50, null, null, '', '', '', 0, 1],
    ['P3', '停用档', 50, 10, null, null, '', '', '', 0, 0],
    ['P4', '过期档', 50, 10, '2020-01-01', '2020-12-31', '', '', '', 0, 1],
    ['P5', '周几不符', 50, 10, null, null, '', '', (string)$allDays, 0, 1],
    ['P6', '仅会员档', 100, 15, null, null, '', '', '', 1, 1],
    ['P7', '未生效档', 50, 10, nowPlus('+2 days'), nowPlus('+30 days'), '', '', '', 0, 1],
    ['P8', '时段不符', 50, 10, null, null, date('H:i', time() - 10800), date('H:i', time() - 7200), '', 0, 1],
];
foreach ($promos as $p) {
    $promoInsert->execute([
        ':shop' => SHOP, ':name' => $p[1],
        ':rule' => json_encode(['recharge' => $p[2], 'giftAmount' => $p[3]], JSON_UNESCAPED_UNICODE),
        ':ds' => $p[4], ':de' => $p[5], ':ts' => $p[6], ':te' => $p[7],
        ':wd' => $p[8], ':mo' => $p[9], ':en' => $p[10],
    ]);
}
$promoIds = [];
foreach ($pdo->query("SELECT id,name FROM tbl_promotions WHERE shop_code='" . SHOP . "'") as $r) {
    $promoIds[(string)$r['name']] = (int)$r['id'];
}
$pid = function (string $name) use ($promoIds): int { return (int)($promoIds[$name] ?? 0); };

// 订单
$orderSeq = 0;
$makeOrder = function (float $amount, string $status = '进行中', array $extra = []) use ($pdo, &$orderSeq): int {
    $orderSeq++;
    $cols = array_merge([
        'shop_code' => SHOP,
        'OrderNo' => 'M3' . date('YmdHis') . str_pad((string)$orderSeq, 3, '0', STR_PAD_LEFT),
        'TableNo' => 'M3-' . $orderSeq,
        'Status' => $status,
        'Time' => date('Y-m-d H:i:s'),
        'Amount' => $amount,
        'Subtotal' => $amount,
        'ItemCount' => 1,
        'QtyCount' => 1,
        'Dishes' => '[]',
        'Cashier' => '收银员甲',
    ], $extra);
    $pdo->prepare('INSERT INTO tbl_orders (' . implode(',', array_keys($cols)) . ')
        VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_values($cols));
    return (int)$pdo->lastInsertId();
};

// =====================================================================
// B5-06 实付与找零
// =====================================================================
echo "\n=== B5-06 实付与找零 ===\n";

// 1) 现金 50 / 应收 10 / 找零 40 / 净收 10
$o1 = $makeOrder(10);
$r = $ctl->tPay(['orderId' => $o1, 'method' => '现金', 'amount' => 10, 'changeAmount' => 40,
    'paidAmount' => 50, 'operatorNo' => 'C001']);
check('现金收款成功', !empty($r['success']), json_encode($r, JSON_UNESCAPED_UNICODE));
check('响应区分实付/找零/净抵销',
    (float)($r['data']['tenderedAmount'] ?? -1) === 50.0
    && (float)($r['data']['changeAmount'] ?? -1) === 40.0
    && (float)($r['data']['netAppliedAmount'] ?? -1) === 10.0,
    json_encode($r['data'] ?? [], JSON_UNESCAPED_UNICODE));
$ord1 = row($pdo, 'SELECT ReceivedAmount,ChangeAmount,TenderedAmount,Status FROM tbl_orders WHERE Id=:i', [':i' => $o1]);
check('订单保存实收/找零/实付',
    $ord1 && (float)$ord1['ReceivedAmount'] === 10.0 && (float)$ord1['ChangeAmount'] === 40.0
    && (float)$ord1['TenderedAmount'] === 50.0 && (string)$ord1['Status'] === '已结账',
    json_encode($ord1, JSON_UNESCAPED_UNICODE));
$pay1 = row($pdo, 'SELECT amount,change_amount,tendered_amount FROM tbl_order_payment WHERE order_id=:i', [':i' => $o1]);
check('分笔流水保存净额/找零/实付',
    $pay1 && (float)$pay1['amount'] === 10.0 && (float)$pay1['change_amount'] === 40.0
    && (float)$pay1['tendered_amount'] === 50.0,
    json_encode($pay1, JSON_UNESCAPED_UNICODE));

// 3处口径一致：收银端列表 / 收银端详情 / 老板端详情
$detail1 = $ctl->tOrderDetail(['id' => $o1])['data'] ?? [];
check('收银端详情显示实付/找零/实际收入',
    (float)($detail1['tenderedTotal'] ?? -1) === 50.0
    && (float)($detail1['changeTotal'] ?? -1) === 40.0
    && (float)($detail1['actualIncome'] ?? -1) === 10.0
    && (float)($detail1['payments'][0]['tenderedAmount'] ?? -1) === 50.0,
    json_encode($detail1, JSON_UNESCAPED_UNICODE));
$list1 = $ctl->tOrderList(['page' => 1, 'pageSize' => 50]);
$row1 = null;
foreach (($list1['data']['list'] ?? []) as $lr) if ((int)$lr['id'] === $o1) $row1 = $lr;
check('收银端订单列表显示实付/找零',
    $row1 && (float)$row1['tenderedAmount'] === 50.0 && (float)$row1['changeAmount'] === 40.0
    && (float)$row1['actualIncome'] === 10.0,
    json_encode($row1, JSON_UNESCAPED_UNICODE));
$boss1 = $ctl->tBossOrderDetail(['id' => $o1]);
check('老板端详情显示实付/找零/实际收入',
    (int)($boss1['code'] ?? 0) === 200
    && (float)($boss1['data']['tenderedAmount'] ?? -1) === 50.0
    && (float)($boss1['data']['changeAmount'] ?? -1) === 40.0
    && (float)($boss1['data']['actualIncome'] ?? -1) === 10.0
    && (float)($boss1['data']['payments'][0]['tenderedAmount'] ?? -1) === 50.0,
    json_encode($boss1, JSON_UNESCAPED_UNICODE));

// 2) 现金 10 / 应收 10 / 找零 0
$o2 = $makeOrder(10);
$r = $ctl->tPay(['orderId' => $o2, 'method' => '现金', 'amount' => 10, 'changeAmount' => 0,
    'paidAmount' => 10, 'operatorNo' => 'C001']);
$ord2 = row($pdo, 'SELECT TenderedAmount,ChangeAmount FROM tbl_orders WHERE Id=:i', [':i' => $o2]);
check('现金无找零：实付=净收', !empty($r['success'])
    && (float)$ord2['TenderedAmount'] === 10.0 && (float)$ord2['ChangeAmount'] === 0.0);

// 3) 扫码 10：前端即使传找零也强制 0
$o3 = $makeOrder(10);
$r = $ctl->tPay(['orderId' => $o3, 'method' => '扫码支付', 'amount' => 10, 'changeAmount' => 40,
    'paidAmount' => 50, 'operatorNo' => 'C001']);
$ord3 = row($pdo, 'SELECT ReceivedAmount,ChangeAmount,TenderedAmount FROM tbl_orders WHERE Id=:i', [':i' => $o3]);
check('扫码支付默认找零 0、实付=实收', !empty($r['success'])
    && (float)$ord3['ChangeAmount'] === 0.0 && (float)$ord3['TenderedAmount'] === 10.0
    && (float)$ord3['ReceivedAmount'] === 10.0,
    json_encode($ord3, JSON_UNESCAPED_UNICODE));

// 4) 现金 50 + 会员余额 50
$o4 = $makeOrder(100);
$r = $ctl->tPay(['orderId' => $o4, 'method' => '现金', 'amount' => 50, 'changeAmount' => 0,
    'paidAmount' => 50, 'operatorNo' => 'C001']);
$r = $ctl->tPay(['orderId' => $o4, 'method' => '会员余额', 'amount' => 0, 'balanceUsed' => 50,
    'memberId' => $members['M3M007'], 'operatorNo' => 'C001']);
$ord4 = row($pdo, 'SELECT ReceivedAmount,BalanceUsed,ChangeAmount,TenderedAmount,Status FROM tbl_orders WHERE Id=:i', [':i' => $o4]);
check('混合支付：实付只含现金、净抵销含余额', !empty($r['success'])
    && (float)$ord4['ReceivedAmount'] === 50.0 && (float)$ord4['BalanceUsed'] === 50.0
    && (float)$ord4['TenderedAmount'] === 50.0 && (string)$ord4['Status'] === '已结账',
    json_encode($ord4, JSON_UNESCAPED_UNICODE));
$detail4 = $ctl->tOrderDetail(['id' => $o4])['data'] ?? [];
check('混合支付详情：实付 50 / 实际收入 100',
    (float)($detail4['tenderedTotal'] ?? -1) === 50.0
    && (float)($detail4['actualIncome'] ?? -1) === 100.0
    && (float)($detail4['balanceUsedTotal'] ?? -1) === 50.0);

// 5) 现金分多笔：10 + 20（第二笔实交 30、找零 10）
$o5 = $makeOrder(30);
$ctl->tPay(['orderId' => $o5, 'method' => '现金', 'amount' => 10, 'changeAmount' => 0, 'operatorNo' => 'C001']);
$ctl->tPay(['orderId' => $o5, 'method' => '现金', 'amount' => 20, 'changeAmount' => 10,
    'paidAmount' => 30, 'operatorNo' => 'C001']);
$ord5 = row($pdo, 'SELECT ReceivedAmount,ChangeAmount,TenderedAmount,Status FROM tbl_orders WHERE Id=:i', [':i' => $o5]);
check('分笔现金累计实付/找零',
    (float)$ord5['ReceivedAmount'] === 30.0 && (float)$ord5['ChangeAmount'] === 10.0
    && (float)$ord5['TenderedAmount'] === 40.0 && (string)$ord5['Status'] === '已结账',
    json_encode($ord5, JSON_UNESCAPED_UNICODE));

// 6) 历史订单无 TenderedAmount：净支付 + 旧找零推导；不得伪造成交付=应收
$o6 = $makeOrder(10, '已结账', ['ReceivedAmount' => 10, 'ChangeAmount' => 40, 'TenderedAmount' => 0]);
$detail6 = $ctl->tOrderDetail(['id' => $o6])['data'] ?? [];
check('历史订单详情回退净支付+旧找零', (float)($detail6['tenderedTotal'] ?? -1) === 50.0
    && (float)($detail6['changeTotal'] ?? -1) === 40.0,
    json_encode($detail6, JSON_UNESCAPED_UNICODE));
$o7 = $makeOrder(10, '已结账', ['ReceivedAmount' => 0, 'ChangeAmount' => 0, 'TenderedAmount' => 0]);
$detail7 = $ctl->tOrderDetail(['id' => $o7])['data'] ?? [];
check('历史无实收订单不被伪造成交付=应收', (float)($detail7['tenderedTotal'] ?? -1) === 0.0,
    json_encode($detail7, JSON_UNESCAPED_UNICODE));
$o8 = $makeOrder(30, '已结账');
$pdo->prepare("INSERT INTO tbl_order_payment (shop_code,order_id,order_no,method,amount,balance_used,change_amount,tendered_amount,status,paid_at)
    VALUES (:c,:o,'M3-HIST','现金',30,0,0,0,'success',:t)")
    ->execute([':c' => SHOP, ':o' => $o8, ':t' => date('Y-m-d H:i:s')]);
$detail8 = $ctl->tOrderDetail(['id' => $o8])['data'] ?? [];
check('历史分笔无 tendered_amount 时按净额+找零回退',
    (float)($detail8['tenderedTotal'] ?? -1) === 30.0
    && (float)($detail8['payments'][0]['tenderedAmount'] ?? -1) === 30.0,
    json_encode($detail8, JSON_UNESCAPED_UNICODE));

// 7) 退款金额不包含找零：订单 o1 净收 10 / 实交 50 / 找零 40
$r = $ctl->tOrderRefund(['orderId' => $o1, 'reason' => '顾客取消', 'fundMode' => 'cash',
    'operatorNo' => 'C001']);
$refund1 = row($pdo, 'SELECT amount,status FROM tbl_order_refunds WHERE order_id=:o ORDER BY id DESC LIMIT 1', [':o' => $o1]);
check('退款只按净支付计算，找零不计入', (int)($r['code'] ?? 0) === 200
    && $refund1 && (float)$refund1['amount'] === 10.0,
    json_encode([$r, $refund1], JSON_UNESCAPED_UNICODE));

// 8) 实付与净收+找零不一致：拒绝
$o9 = $makeOrder(10);
$r = $ctl->tPay(['orderId' => $o9, 'method' => '现金', 'amount' => 10, 'changeAmount' => 0,
    'paidAmount' => 99, 'operatorNo' => 'C001']);
check('现金实付与净收+找零不一致时拒绝', empty($r['success']), json_encode($r, JSON_UNESCAPED_UNICODE));

// =====================================================================
// M3-R1 快捷收款事务 + 收款幂等
// =====================================================================
echo "\n=== M3-R1 快捷收款事务 ===\n";
$orderCount = function () use ($pdo): int {
    return (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_orders');
};

$before = $orderCount();
$r = $ctl->tPay(['orderId' => 0, 'createQuick' => true, 'quickTotal' => 10, 'method' => '现金',
    'amount' => 10, 'changeAmount' => 40, 'paidAmount' => 999, 'clientActionId' => 'pay-quick-bad-paid']);
evidence('quick_fail_paid', ['before' => $before, 'after' => $orderCount(), 'response' => $r]);
check('快捷收款实付不一致：失败且不残留订单',
    empty($r['success']) && $orderCount() === $before,
    'before=' . $before . ' after=' . $orderCount() . ' resp=' . json_encode($r, JSON_UNESCAPED_UNICODE));

$r = $ctl->tPay(['orderId' => 0, 'createQuick' => true, 'quickTotal' => 100001, 'method' => '现金',
    'amount' => 100001, 'clientActionId' => 'pay-quick-too-big']);
evidence('quick_fail_too_big', ['before' => $before, 'after' => $orderCount(), 'response' => $r]);
check('快捷金额超过 10 万失败且不残留订单',
    empty($r['success']) && $orderCount() === $before,
    'before=' . $before . ' after=' . $orderCount() . ' resp=' . json_encode($r, JSON_UNESCAPED_UNICODE));

$r = $ctl->tPay(['orderId' => 0, 'createQuick' => true, 'quickTotal' => 10, 'method' => '现金',
    'amount' => 0, 'clientActionId' => 'pay-quick-zero']);
evidence('quick_fail_zero', ['before' => $before, 'after' => $orderCount(), 'response' => $r]);
check('快捷本笔收款为 0 失败且不残留订单',
    empty($r['success']) && $orderCount() === $before,
    'before=' . $before . ' after=' . $orderCount() . ' resp=' . json_encode($r, JSON_UNESCAPED_UNICODE));

// 事务故障注入：订单已建但会员余额不足 → 事务内抛错，订单必须回滚
$r = $ctl->tPay(['orderId' => 0, 'createQuick' => true, 'quickTotal' => 10, 'method' => '会员余额',
    'amount' => 0, 'balanceUsed' => 10, 'memberId' => $members['M3M008'], 'clientActionId' => 'pay-quick-fault']);
evidence('quick_fault_inject', ['before' => $before, 'after' => $orderCount(), 'response' => $r]);
check('快捷订单创建后事务故障：订单整体回滚',
    empty($r['success']) && $orderCount() === $before,
    'before=' . $before . ' after=' . $orderCount() . ' resp=' . json_encode($r, JSON_UNESCAPED_UNICODE));

$r = $ctl->tPay(['orderId' => 0, 'createQuick' => true, 'quickTotal' => 10, 'method' => '扫码支付',
    'amount' => 10, 'changeAmount' => 40, 'paidAmount' => 50, 'clientActionId' => 'pay-quick-scan']);
$quickScanOrder = (int)($r['data']['orderId'] ?? 0);
$quickScan = $quickScanOrder > 0 ? row($pdo, 'SELECT ChangeAmount,TenderedAmount,Status FROM tbl_orders WHERE Id=:i', [':i' => $quickScanOrder]) : null;
check('非现金快捷支付：找零归零并成功', !empty($r['success']) && $quickScan
    && (float)$quickScan['ChangeAmount'] === 0.0 && (float)$quickScan['TenderedAmount'] === 10.0
    && (string)$quickScan['Status'] === '已结账', json_encode($r, JSON_UNESCAPED_UNICODE));

$before = $orderCount();
$r = $ctl->tPay(['orderId' => 0, 'createQuick' => true, 'quickTotal' => 10, 'method' => '现金',
    'amount' => 10, 'changeAmount' => 40, 'paidAmount' => 50, 'clientActionId' => 'pay-quick-ok']);
$quickOrder = (int)($r['data']['orderId'] ?? 0);
$quickPayCount = $quickOrder > 0 ? (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_order_payment WHERE order_id=:o', [':o' => $quickOrder]) : -1;
evidence('quick_ok', ['before' => $before, 'after' => $orderCount(), 'orderId' => $quickOrder,
    'payments' => $quickPayCount, 'response' => $r]);
check('合法快捷收款：只创建一张订单和一笔支付流水',
    !empty($r['success']) && $orderCount() === $before + 1 && $quickOrder > 0 && $quickPayCount === 1,
    json_encode(['resp' => $r, 'count' => $orderCount(), 'pay' => $quickPayCount], JSON_UNESCAPED_UNICODE));

echo "\n=== M3-R1 收款幂等 ===\n";
// 串行重复（已结清 + 会员余额）：不重复扣余额、不重复加积分
$oIdem1 = $makeOrder(100);
$idemPayload = ['orderId' => $oIdem1, 'method' => '会员余额', 'amount' => 0,
    'balanceUsed' => 100, 'memberId' => $members['M3M009'], 'clientActionId' => 'pay-idem-settled'];
$r1 = $ctl->tPay($idemPayload);
$mAfter1 = row($pdo, 'SELECT balance,points FROM tbl_members WHERE id=:i', [':i' => $members['M3M009']]);
$r2 = $ctl->tPay($idemPayload);
$mAfter2 = row($pdo, 'SELECT balance,points FROM tbl_members WHERE id=:i', [':i' => $members['M3M009']]);
$payCount1 = (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_order_payment WHERE order_id=:o', [':o' => $oIdem1]);
evidence('payment_idem_serial', ['payments' => $payCount1,
    'balance1' => $mAfter1['balance'], 'balance2' => $mAfter2['balance'],
    'points1' => $mAfter1['points'], 'points2' => $mAfter2['points']]);
check('收款幂等：串行重复返回首次结果且不重复入账',
    !empty($r1['success']) && !empty($r2['success'])
    && (string)($r2['data']['clientActionId'] ?? '') === 'pay-idem-settled'
    && $payCount1 === 1
    && (float)$mAfter1['balance'] === 900.0 && (float)$mAfter2['balance'] === 900.0
    && (int)$mAfter1['points'] === (int)$mAfter2['points'],
    json_encode([$r1, $r2, $mAfter1, $mAfter2, $payCount1], JSON_UNESCAPED_UNICODE));

// 串行重复（部分收款，订单仍进行中）
$oIdem2 = $makeOrder(100);
$partial = ['orderId' => $oIdem2, 'method' => '现金', 'amount' => 10,
    'clientActionId' => 'pay-idem-partial'];
$ctl->tPay($partial);
$r2 = $ctl->tPay($partial);
$payCount2 = (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_order_payment WHERE order_id=:o', [':o' => $oIdem2]);
$ordIdem2 = row($pdo, 'SELECT ReceivedAmount,Status FROM tbl_orders WHERE Id=:i', [':i' => $oIdem2]);
evidence('payment_idem_partial', ['payments' => $payCount2, 'received' => $ordIdem2['ReceivedAmount'], 'response' => $r2]);
check('部分收款串行重复：只写一笔，订单金额不重复累计',
    !empty($r2['success']) && $payCount2 === 1
    && (float)$ordIdem2['ReceivedAmount'] === 10.0 && (string)$ordIdem2['Status'] === '进行中',
    json_encode([$r2, $payCount2, $ordIdem2], JSON_UNESCAPED_UNICODE));

// 同一 clientActionId 携带不同 payload：明确拒绝
$oIdem3 = $makeOrder(100);
$ctl->tPay(['orderId' => $oIdem3, 'method' => '现金', 'amount' => 10, 'clientActionId' => 'pay-idem-conflict']);
$rConflict = $ctl->tPay(['orderId' => $oIdem3, 'method' => '现金', 'amount' => 20, 'clientActionId' => 'pay-idem-conflict']);
$payCount3 = (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_order_payment WHERE order_id=:o', [':o' => $oIdem3]);
$ordIdem3 = row($pdo, 'SELECT ReceivedAmount FROM tbl_orders WHERE Id=:i', [':i' => $oIdem3]);
evidence('payment_idem_conflict', ['payments' => $payCount3, 'received' => $ordIdem3['ReceivedAmount'], 'response' => $rConflict]);
check('同一 clientActionId 不同 payload：明确拒绝且不重复收款',
    empty($rConflict['success']) && (string)($rConflict['code'] ?? '') === 'E_ACTION_CONFLICT'
    && $payCount3 === 1 && (float)$ordIdem3['ReceivedAmount'] === 10.0,
    json_encode([$rConflict, $payCount3, $ordIdem3], JSON_UNESCAPED_UNICODE));

// table-checkout 入口同样幂等
$oChk = $makeOrder(50);
$chkPayload = ['orderId' => $oChk, 'method' => '现金', 'amount' => 50, 'clientActionId' => 'chk-idem-1'];
$c1 = $ctl->tCheckout($chkPayload);
$c2 = $ctl->tCheckout($chkPayload);
$chkCount = (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_order_payment WHERE order_id=:o', [':o' => $oChk]);
check('table-checkout 串行重复只写一笔', !empty($c1['success']) && !empty($c2['success']) && $chkCount === 1,
    json_encode([$c1, $c2, $chkCount], JSON_UNESCAPED_UNICODE));

// 缺少 clientActionId：两个入口均拒绝
$oNoId = $makeOrder(10);
$ctl->tRaw(['orderId' => $oNoId, 'method' => '现金', 'amount' => 10]);
$noIdPay = $ctl->actionPosOrderPay();
$ctl->tRaw(['orderId' => $oNoId, 'method' => '现金', 'amount' => 10]);
$noIdChk = $ctl->actionTableCheckout();
check('两个收款入口缺少 clientActionId 均拒绝',
    empty($noIdPay['success']) && empty($noIdChk['success'])
    && (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_order_payment WHERE order_id=:o', [':o' => $oNoId]) === 0,
    json_encode([$noIdPay, $noIdChk], JSON_UNESCAPED_UNICODE));

// 双进程并发同键：只写一笔支付
$payWorker = __DIR__ . DIRECTORY_SEPARATOR . 'b5-m3-payment-concurrency-worker.php';
$runPayWorkers = function (array $payloadA, array $payloadB) use ($payWorker) {
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'b5m3pay_' . bin2hex(random_bytes(6));
    mkdir($dir, 0700, true);
    $fileA = $dir . DIRECTORY_SEPARATOR . 'a.json';
    $fileB = $dir . DIRECTORY_SEPARATOR . 'b.json';
    file_put_contents($fileA, json_encode($payloadA, JSON_UNESCAPED_UNICODE));
    file_put_contents($fileB, json_encode($payloadB, JSON_UNESCAPED_UNICODE));
    $spawn = function (string $file) use ($payWorker, $dir) {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($payWorker) . ' '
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

$oConc = $makeOrder(100);
$concPayload = ['orderId' => $oConc, 'method' => '现金', 'amount' => 10, 'clientActionId' => 'pay-conc-same'];
[$readyP, $cp1, $cp2, $errP, $pa, $pb, $rawPA, $rawPB] = $runPayWorkers($concPayload, $concPayload);
$concPayCount = (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_order_payment WHERE order_id=:o', [':o' => $oConc]);
$concOrd = row($pdo, 'SELECT ReceivedAmount FROM tbl_orders WHERE Id=:i', [':i' => $oConc]);
evidence('payment_conc_same', ['ready' => $readyP, 'payments' => $concPayCount,
    'received' => $concOrd['ReceivedAmount'], 'out1' => $pa, 'out2' => $pb]);
check('并发同键：两进程到达屏障且只写一笔支付',
    $readyP === 2 && $cp1 === 0 && $cp2 === 0 && is_array($pa) && is_array($pb)
    && !empty($pa['success']) && !empty($pb['success'])
    && $concPayCount === 1 && (float)$concOrd['ReceivedAmount'] === 10.0,
    "ready={$readyP} c={$cp1}/{$cp2} err=" . trim($errP) . " rows={$concPayCount} out={$rawPA} {$rawPB}");

$oConc2 = $makeOrder(100);
[$readyP2, $cp3, $cp4, $errP2, $pc, $pd, $rawPC, $rawPD] = $runPayWorkers(
    ['orderId' => $oConc2, 'method' => '现金', 'amount' => 10, 'clientActionId' => 'pay-conc-diff'],
    ['orderId' => $oConc2, 'method' => '现金', 'amount' => 20, 'clientActionId' => 'pay-conc-diff']
);
$conc2Count = (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_order_payment WHERE order_id=:o', [':o' => $oConc2]);
$conflictCount = 0;
foreach ([$pc, $pd] as $rr) {
    if (is_array($rr) && empty($rr['success']) && (string)($rr['code'] ?? '') === 'E_ACTION_CONFLICT') $conflictCount++;
}
evidence('payment_conc_diff_payload', ['ready' => $readyP2, 'payments' => $conc2Count,
    'conflicts' => $conflictCount, 'out1' => $pc, 'out2' => $pd]);
check('并发同键不同 payload：仅一笔入账且另一方明确冲突',
    $readyP2 === 2 && $cp3 === 0 && $cp4 === 0 && $conc2Count === 1 && $conflictCount === 1,
    "ready={$readyP2} c={$cp3}/{$cp4} rows={$conc2Count} conflict={$conflictCount} out={$rawPC} {$rawPD}");

// =====================================================================
// B5-08 会员充值赠送
// =====================================================================
echo "\n=== B5-08 会员充值赠送 ===\n";

$quote = $ctl->tQuote(['memberId' => $members['M3M001'], 'amount' => 100]);
$qd = $quote['data'] ?? [];
check('充值报价返回门槛/本金/赠送/到账',
    !empty($quote['success']) && (float)($qd['principal'] ?? -1) === 100.0
    && (float)($qd['gift'] ?? -1) === 20.0 && (float)($qd['creditAmount'] ?? -1) === 120.0,
    json_encode($quote, JSON_UNESCAPED_UNICODE));
check('报价只返回本店生效活动（排除停用/过期/周几/未生效/时段）',
    count($qd['plans'] ?? []) === 3 && ($qd['promoId'] ?? 0) === $pid('充100送20'),
    json_encode($qd['plans'] ?? [], JSON_UNESCAPED_UNICODE));

$quoteLow = $ctl->tQuote(['memberId' => $members['M3M001'], 'amount' => 50]);
check('未达门槛自动无赠送', !empty($quoteLow['success'])
    && (float)($quoteLow['data']['gift'] ?? -1) === 0.0
    && (float)($quoteLow['data']['creditAmount'] ?? -1) === 50.0);

$cases = [
    ['停用活动不可用', ['promoId' => $pid('停用档'), 'amount' => 100]],
    ['过期活动不可用', ['promoId' => $pid('过期档'), 'amount' => 100]],
    ['周几不符合活动不可用', ['promoId' => $pid('周几不符'), 'amount' => 100]],
    ['未生效活动不可用', ['promoId' => $pid('未生效档'), 'amount' => 100]],
    ['时段不符合活动不可用', ['promoId' => $pid('时段不符'), 'amount' => 100]],
    ['不存在活动不可用', ['promoId' => 999999, 'amount' => 100]],
    ['指定活动未达门槛明确拒绝', ['promoId' => $pid('充200送50'), 'amount' => 100]],
];
foreach ($cases as [$label, $payload]) {
    $r = $ctl->tQuote(['memberId' => $members['M3M001']] + $payload);
    check($label, empty($r['success']), json_encode($r, JSON_UNESCAPED_UNICODE));
}

// 1) 充 100 送 20
$r = $ctl->tRecharge(['memberId' => $members['M3M001'], 'amount' => 100, 'payMethod' => '现金',
    'promoId' => $pid('充100送20'), 'clientActionId' => 'rc-m3-001', 'operatorNo' => 'C001']);
$m1 = row($pdo, 'SELECT balance,gift_balance,recharge_total,gift_total FROM tbl_members WHERE id=:i', [':i' => $members['M3M001']]);
$log1 = row($pdo, 'SELECT * FROM tbl_member_logs WHERE member_id=:m AND client_action_id=:a', [':m' => $members['M3M001'], ':a' => 'rc-m3-001']);
check('充100送20：余额+120/本金+100/赠送+20', !empty($r['success'])
    && (float)$m1['balance'] === 120.0 && (float)$m1['gift_balance'] === 20.0
    && (float)$m1['recharge_total'] === 100.0 && (float)$m1['gift_total'] === 20.0,
    json_encode($m1, JSON_UNESCAPED_UNICODE));
check('充值响应本金/赠送/到账/余额一致',
    (float)($r['data']['amount'] ?? -1) === 100.0 && (float)($r['data']['gift'] ?? -1) === 20.0
    && (float)($r['data']['creditAmount'] ?? -1) === 120.0 && (float)($r['data']['balance'] ?? -1) === 120.0,
    json_encode($r['data'] ?? [], JSON_UNESCAPED_UNICODE));
check('充值流水完整记录本金/赠送/活动/操作人/余额前后',
    $log1 && (float)$log1['principal_amount'] === 100.0 && (float)$log1['gift_amount'] === 20.0
    && (int)$log1['promotion_id'] === $pid('充100送20') && (string)$log1['promotion_name'] === '充100送20'
    && (string)$log1['operator_no'] === 'C001' && (string)$log1['operator_name'] === '收银员甲'
    && (float)$log1['balance_before'] === 0.0 && (float)$log1['balance_after'] === 120.0
    && (string)$log1['pay_method'] === '现金',
    json_encode($log1, JSON_UNESCAPED_UNICODE));

// 6) 前端篡改赠送金额无效
$r = $ctl->tRecharge(['memberId' => $members['M3M002'], 'amount' => 100, 'giftAmount' => 999,
    'promoId' => $pid('充100送20'), 'clientActionId' => 'rc-m3-002', 'operatorNo' => 'C001']);
$m2 = row($pdo, 'SELECT balance,gift_balance FROM tbl_members WHERE id=:i', [':i' => $members['M3M002']]);
check('前端篡改 gift 金额无效', !empty($r['success'])
    && (float)$m2['balance'] === 120.0 && (float)$m2['gift_balance'] === 20.0
    && (float)($r['data']['gift'] ?? -1) === 20.0,
    json_encode($r, JSON_UNESCAPED_UNICODE));

// 2) 无活动充 100（独立门店）
$pdo->prepare("INSERT INTO tbl_members (shop_code,card_no,name,phone,level,balance,status)
    VALUES ('SH-M3-NOPLAN','M3N0001','无活动会员','13900009999','普通',0,'正常')")->execute();
$noPlanId = (int)$pdo->lastInsertId();
$r = $ctl->tRechargeForShop('SH-M3-NOPLAN', ['memberId' => $noPlanId, 'amount' => 100,
    'clientActionId' => 'rc-m3-noplan']);
$noPlan = row($pdo, 'SELECT balance,gift_balance,gift_total FROM tbl_members WHERE id=:i', [':i' => $noPlanId]);
check('无活动充100：余额+100、赠送0', !empty($r['ok'])
    && (float)$noPlan['balance'] === 100.0 && (float)$noPlan['gift_balance'] === 0.0
    && (float)$noPlan['gift_total'] === 0.0);

// 5) 未达门槛自动无赠送（m3 充 50）
$r = $ctl->tRecharge(['memberId' => $members['M3M003'], 'amount' => 50,
    'clientActionId' => 'rc-m3-003', 'operatorNo' => 'C001']);
$m3 = row($pdo, 'SELECT balance,gift_balance FROM tbl_members WHERE id=:i', [':i' => $members['M3M003']]);
check('未达门槛自动无赠送且充值成功', !empty($r['success'])
    && (float)$m3['balance'] === 50.0 && (float)$m3['gift_balance'] === 0.0);

// 7) 同一 clientActionId 串行重复只入账一次，并返回首次快照
$r2 = $ctl->tRecharge(['memberId' => $members['M3M001'], 'amount' => 100, 'payMethod' => '现金',
    'promoId' => $pid('充100送20'), 'clientActionId' => 'rc-m3-001', 'operatorNo' => 'C001']);
$m1b = row($pdo, 'SELECT balance,gift_balance,recharge_total,gift_total FROM tbl_members WHERE id=:i', [':i' => $members['M3M001']]);
$logCount = (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_member_logs WHERE member_id=:m AND client_action_id=:a',
    [':m' => $members['M3M001'], ':a' => 'rc-m3-001']);
check('同 clientActionId 串行重复只入账一次',
    !empty($r2['success']) && !empty($r2['data']['duplicate'])
    && (float)$m1b['balance'] === 120.0 && (float)$m1b['recharge_total'] === 100.0 && $logCount === 1,
    json_encode([$r2, $m1b, $logCount], JSON_UNESCAPED_UNICODE));
check('重复请求返回首次结果快照',
    (float)($r2['data']['amount'] ?? -1) === 100.0 && (float)($r2['data']['gift'] ?? -1) === 20.0
    && (float)($r2['data']['balance'] ?? -1) === 120.0
    && (int)($r2['data']['promoId'] ?? -1) === $pid('充100送20'));

// 退卡会员 / 缺幂等键 / 金额边界
$r = $ctl->tRecharge(['memberId' => $members['M3M006'], 'amount' => 100, 'clientActionId' => 'rc-m3-refunded']);
check('退卡会员不能充值', empty($r['success']));
$r = $ctl->tRecharge(['memberId' => $members['M3M003'], 'amount' => 100]);
check('缺少 clientActionId 被拒绝', empty($r['success']));
$r = $ctl->tRecharge(['memberId' => $members['M3M003'], 'amount' => 0, 'clientActionId' => 'rc-zero']);
check('充值金额 0 被拒绝', empty($r['success']));
$r = $ctl->tRecharge(['memberId' => $members['M3M003'], 'amount' => 100001, 'clientActionId' => 'rc-big']);
check('单笔超过 100000 被拒绝', empty($r['success']));

// 8/9) 双进程并发：同 clientActionId 只入账一次；不同 clientActionId 各入账一次
echo "\n=== B5-08 双进程并发 ===\n";
$worker = __DIR__ . DIRECTORY_SEPARATOR . 'b5-m3-concurrency-worker.php';
$runWorkers = function (array $args1, array $args2) use ($worker) {
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'b5m3_' . bin2hex(random_bytes(6));
    mkdir($dir, 0700, true);
    $spawn = function (array $args) use ($worker, $dir) {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($worker);
        foreach ($args as $a) $cmd .= ' ' . escapeshellarg((string)$a);
        $cmd .= ' ' . escapeshellarg($dir);
        $pipes = [];
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) return [null, []];
        fclose($pipes[0]);
        return [$proc, $pipes];
    };
    [$p1, $pipes1] = $spawn($args1);
    [$p2, $pipes2] = $spawn($args2);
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

[$ready, $c1, $c2, $err, $a, $b, $rawA, $rawB] = $runWorkers(
    [SHOP, $members['M3M004'], 100, $pid('充100送20'), 'rc-conc-same'],
    [SHOP, $members['M3M004'], 100, $pid('充100送20'), 'rc-conc-same']
);
check('并发同键：两进程均到达屏障并正常返回',
    $ready === 2 && $c1 === 0 && $c2 === 0 && is_array($a) && is_array($b),
    "ready={$ready} c1={$c1} c2={$c2} err=" . trim($err) . " out={$rawA} {$rawB}");
$concM = row($pdo, 'SELECT balance,gift_balance,recharge_total FROM tbl_members WHERE id=:i', [':i' => $members['M3M004']]);
$concLogs = (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_member_logs WHERE member_id=:m AND client_action_id=:a',
    [':m' => $members['M3M004'], ':a' => 'rc-conc-same']);
check('并发同键：仅入账一次', $concM && (float)$concM['balance'] === 120.0
    && (float)$concM['recharge_total'] === 100.0 && $concLogs === 1,
    json_encode([$concM, $concLogs], JSON_UNESCAPED_UNICODE));
$dupCount = 0;
foreach ([$a, $b] as $rr) if (is_array($rr) && !empty($rr['data']['duplicate'])) $dupCount++;
check('并发同键：一个首次、一个重复快照', is_array($a) && is_array($b)
    && !empty($a['ok']) && !empty($b['ok']) && $dupCount === 1,
    "dup={$dupCount} out={$rawA} {$rawB}");

[$ready2, $c3, $c4, $err2, $d1, $d2, $rawD1, $rawD2] = $runWorkers(
    [SHOP, $members['M3M005'], 100, $pid('充100送20'), 'rc-conc-a'],
    [SHOP, $members['M3M005'], 100, $pid('充100送20'), 'rc-conc-b']
);
$concM2 = row($pdo, 'SELECT balance,gift_balance,recharge_total,gift_total FROM tbl_members WHERE id=:i', [':i' => $members['M3M005']]);
$concLogs2 = (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_member_logs WHERE member_id=:m AND client_action_id IN (:a,:b)',
    [':m' => $members['M3M005'], ':a' => 'rc-conc-a', ':b' => 'rc-conc-b']);
check('并发异键：两笔均成功且不丢更新',
    $ready2 === 2 && $c3 === 0 && $c4 === 0 && is_array($d1) && is_array($d2)
    && !empty($d1['ok']) && !empty($d2['ok'])
    && empty($d1['data']['duplicate']) && empty($d2['data']['duplicate'])
    && $concM2 && (float)$concM2['balance'] === 240.0 && (float)$concM2['recharge_total'] === 200.0
    && (float)$concM2['gift_balance'] === 40.0 && $concLogs2 === 2,
    "ready={$ready2} c={$c3}/{$c4} err=" . trim($err2) . " out={$rawD1} {$rawD2}");

// 11) 老板端报价/充值 + 明细一致
$bossQuote = $ctl->tBossQuote(['memberId' => $members['M3M001'], 'amount' => 100]);
check('老板端报价与收银端口径一致', (int)($bossQuote['code'] ?? 0) === 200
    && (float)($bossQuote['data']['gift'] ?? -1) === 20.0
    && (float)($bossQuote['data']['creditAmount'] ?? -1) === 120.0,
    json_encode($bossQuote, JSON_UNESCAPED_UNICODE));
$r = $ctl->tBossRecharge(['memberId' => $members['M3M001'], 'amount' => 200,
    'promoId' => $pid('充200送50'), 'payMethod' => '银行卡', 'clientActionId' => 'rc-boss-001']);
check('老板端充值成功', (int)($r['code'] ?? 0) === 200 && (float)($r['data']['gift'] ?? -1) === 50.0,
    json_encode($r, JSON_UNESCAPED_UNICODE));
$bossDetail = $ctl->tBossMemberDetail(['id' => $members['M3M001']]);
$bd = $bossDetail['data'] ?? [];
check('老板端会员详情显示本金/赠送/累计一致',
    (int)($bossDetail['code'] ?? 0) === 200
    && (float)($bd['balance'] ?? -1) === 370.0
    && (float)($bd['balanceBase'] ?? -1) === 300.0
    && (float)($bd['balanceGift'] ?? -1) === 70.0
    && (float)($bd['rechargeTotal'] ?? -1) === 300.0
    && (float)($bd['giftTotal'] ?? -1) === 70.0,
    json_encode($bd, JSON_UNESCAPED_UNICODE));

// =====================================================================
// B5-09 新人券与充值短信
// =====================================================================
echo "\n=== B5-09 新人券与充值短信 ===\n";

$beforeCoupons = (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_member_coupons WHERE source='新人'");
$beforeCards = (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_member_coupons");
$r = $ctl->tMemberCreate(['name' => '新装会员', 'phone' => '13700009999', 'level' => '普通']);
$newId = (int)($r['data']['id'] ?? 0);
check('全新安装开卡成功', !empty($r['success']), json_encode($r, JSON_UNESCAPED_UNICODE));
check('全新安装开卡不生成新人券',
    $newId > 0 && (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_member_coupons WHERE member_id=:m', [':m' => $newId]) === 0
    && (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_member_coupons WHERE source='新人'") === $beforeCoupons
    && (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_member_coupons') === $beforeCards,
    "member={$newId}");
check('开卡响应兼容字段返回 0 且无新人券文案',
    (int)($r['data']['couponId'] ?? -1) === 0 && (float)($r['data']['couponAmount'] ?? -1) === 0.0);

$rules = $ctl->tCouponRules();
$scenes = array_column($rules['data']['rules'] ?? [], 'scene');
// 2026-11-16 已移除生日券硬编码，couponRules() 当前基线返回空；
// 本断言只约束「不再返回新人券」，不再要求已下线的生日券场景。
check('开卡权益不再返回新人券规则', !in_array('新人', $scenes, true),
    json_encode($scenes, JSON_UNESCAPED_UNICODE));

$smsBefore = (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_sms_outbox');
$r = $ctl->tRecharge(['memberId' => $members['M3M003'], 'amount' => 100, 'payMethod' => '现金',
    'clientActionId' => 'rc-m3-sms', 'operatorNo' => 'C001']);
$smsAfter = (int)scalar($pdo, 'SELECT COUNT(*) FROM tbl_sms_outbox');
check('充值不写短信 outbox、smsSent=false', !empty($r['success'])
    && $smsAfter === $smsBefore && empty($r['data']['smsSent']),
    "before={$smsBefore} after={$smsAfter}");

// 登录验证码短信能力保留
$smsOk = $ctl->tSendSms(SHOP, '13700001111', '登录', '【立收富】验证码 123456');
check('登录验证码短信能力保留', $smsOk === true
    && (int)scalar($pdo, "SELECT COUNT(*) FROM tbl_sms_outbox WHERE scene='登录' AND phone='13700001111'") === 1);
check('tbl_sms_codes 表仍存在', (int)scalar($pdo,
    "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_sms_codes'") === 1);

echo "\n结果: PASS={$passCount} FAIL={$failCount}\n";
exit($failCount === 0 ? 0 : 1);
