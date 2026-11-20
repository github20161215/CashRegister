<?php

declare(strict_types=1);

/**
 * 退菜/撤单/退款并发测试：两个独立 PHP 进程同时冲减同一订单行。
 * 预期：行锁后第二个请求只能看到已冲减后的余额，合计不超过可退数量。
 *
 * 前置库需执行 db/migrations/20261119_01_order_cancel_audit.sql（撤单强制审计）。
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
    'dsn' => $dsn, 'username' => $user, 'password' => $pass, 'charset' => 'utf8mb4',
];
new \yii\web\Application($config);

$pdo = Yii::$app->db->getMasterPdo();
$shop = 'S-CONC-T';
$machine = 'CONC-TEST-01';
$workDir = $root . '/work/退菜撤单与KDS一致性-2026-10-31/concurrency';
@mkdir($workDir, 0777, true);
$passCount = 0;
$failCount = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $passCount, $failCount;
    if ($ok) { $passCount++; echo "PASS {$name}\n"; }
    else { $failCount++; echo "FAIL {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

function execSql(PDO $pdo, string $sql, array $params = []): void
{
    $st = $pdo->prepare($sql); $st->execute($params);
}
function scalar(PDO $pdo, string $sql, array $params = [])
{
    $st = $pdo->prepare($sql); $st->execute($params); return $st->fetchColumn();
}
function cleanup(PDO $pdo, string $shop): void
{
    foreach ([
        'DELETE FROM tbl_print_plan_items WHERE shop_code=:s','DELETE FROM tbl_print_tasks WHERE shop_code=:s',
        'DELETE FROM tbl_print_events WHERE shop_code=:s','DELETE FROM tbl_client_actions WHERE shop_code=:s',
        'DELETE FROM tbl_order_cancel_audits WHERE shop_code=:s',
        'DELETE FROM tbl_kds_tickets WHERE shop_code=:s','DELETE FROM tbl_kds_devices WHERE shop_code=:s',
        'DELETE FROM tbl_pickups WHERE shop_code=:s','DELETE FROM tbl_order_refund_items WHERE shop_code=:s',
        'DELETE FROM tbl_order_refunds WHERE shop_code=:s','DELETE FROM tbl_order_payment WHERE shop_code=:s',
        'DELETE FROM tbl_stock_flows WHERE shop_code=:s','DELETE FROM tbl_order_items WHERE shop_code=:s',
        'DELETE FROM tbl_orders WHERE shop_code=:s','DELETE FROM tbl_tables WHERE shop_code=:s',
        'DELETE FROM tbl_products WHERE shop_code=:s','DELETE FROM tbl_printers WHERE shop_code=:s',
        'DELETE FROM tbl_device_binds WHERE shop_code=:s','DELETE FROM tbl_cashiers WHERE shop_code=:s',
        'DELETE FROM tbl_op_logs WHERE device=:s',
    ] as $sql) execSql($pdo, $sql, [':s' => $shop]);
}

function makeProduct(PDO $pdo, string $shop, string $name, float $stock = 100): int
{
    execSql($pdo, "INSERT INTO tbl_products(shop_code,code,name,category,price,stock_qty,use_stock,soldout,price_mode,stall_id)
        VALUES(:s,:c,:n,'测试',10.00,:st,1,0,'unit',0)",
        [':s'=>$shop,':c'=>'C-'.bin2hex(random_bytes(3)),':n'=>$name,':st'=>$stock]);
    return (int)$pdo->lastInsertId();
}
function makeOrder(PDO $pdo, string $shop, string $no, string $status, float $amount, int $qty): int
{
    execSql($pdo, "INSERT INTO tbl_orders(shop_code,OrderNo,TableNo,Status,Time,Cashier,Amount,Subtotal,ItemCount,QtyCount,Dishes)
        VALUES(:s,:no,'C-01',:st,:t,'测试',:a,:a,1,:q,'[]')",
        [':s'=>$shop,':no'=>$no,':st'=>$status,':t'=>date('Y-m-d H:i:s'),':a'=>$amount,':q'=>$qty]);
    return (int)$pdo->lastInsertId();
}
function makeItem(PDO $pdo, string $shop, int $orderId, int $pid, string $name, int $qty): int
{
    execSql($pdo, "INSERT INTO tbl_order_items(shop_code,order_id,product_id,product_name,price,qty,spec,served_qty,return_qty,refunded_qty,item_note)
        VALUES(:s,:o,:p,:n,10.00,:q,'',0,0,0,'并发')",
        [':s'=>$shop,':o'=>$orderId,':p'=>$pid,':n'=>$name,':q'=>$qty]);
    return (int)$pdo->lastInsertId();
}

/**
 * 启动两个 worker，等它们都完成启动后同时放行。
 * @return array{0:array,1:array} [响应, 响应]
 */
function runPair(string $root, string $dsn, string $user, string $pass, string $shop, string $machine,
                 string $action, array $bodyA, array $bodyB): array
{
    $dir = sys_get_temp_dir() . '/cr_conc_' . bin2hex(random_bytes(4));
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
        fclose($outs[$i][1]); fclose($outs[$i][2]);
        $code = proc_close($proc);
        $decoded = json_decode((string)$stdout, true);
        $results[$i] = is_array($decoded) ? $decoded : ['success'=>false, 'message'=>'worker output invalid: '.$stdout.' '.$stderr, 'exit'=>$code];
    }
    array_map('unlink', glob($dir . '/*'));
    @rmdir($dir);
    return $results;
}

cleanup($pdo, $shop);
execSql($pdo, "INSERT INTO tbl_device_binds(machine_code,shop_code,terminal_no,bind_code,device_name,bound_at,status,created_at)
    VALUES('CONCTEST01',:s,'01','TEST','并发测试',:t,'正常',:t)", [':s'=>$shop,':t'=>date('Y-m-d H:i:s')]);
execSql($pdo, "INSERT INTO tbl_cashiers(employee_no,name,password_hash,role,shop_code,status)
    VALUES('CONC-MGR','并发店长','x','店长',:s,'正常')", [':s'=>$shop]);

// 1) 并发退菜：3 份同时退 2+2 → 只允许一个成功，库存只 +2
$pid1 = makeProduct($pdo, $shop, '并发退菜');
$order1 = makeOrder($pdo, $shop, 'CONC-RETURN-1', '进行中', 30, 3);
$item1 = makeItem($pdo, $shop, $order1, $pid1, '并发退菜', 3);
execSql($pdo, "INSERT INTO tbl_kds_tickets(shop_code,order_id,order_no,item_id,product_id,product_name,total_qty,state,order_time,table_no)
    VALUES(:s,:o,'CONC-RETURN-1',:i,:p,'并发退菜',3,'pending_prep',:t,'C-01')",
    [':s'=>$shop,':o'=>$order1,':i'=>$item1,':p'=>$pid1,':t'=>date('Y-m-d H:i:s')]);
$res = runPair($root, $dsn, $user, $pass, $shop, $machine, 'actionOrderItemReturn',
    ['orderId'=>$order1,'itemId'=>$item1,'qty'=>2,'reason'=>'并发A','operatorNo'=>'CONC-MGR','clientActionId'=>'conc_return_a'],
    ['orderId'=>$order1,'itemId'=>$item1,'qty'=>2,'reason'=>'并发B','operatorNo'=>'CONC-MGR','clientActionId'=>'conc_return_b']);
$okCount = (int)!empty($res[0]['success']) + (int)!empty($res[1]['success']);
check('并发退菜恰好一个成功', $okCount === 1, json_encode($res, JSON_UNESCAPED_UNICODE));
check('并发退菜 return_qty 合计不超过可退=2', (int)scalar($pdo, 'SELECT return_qty FROM tbl_order_items WHERE id=:i', [':i'=>$item1]) === 2,
    'return_qty=' . scalar($pdo, 'SELECT return_qty FROM tbl_order_items WHERE id=:i', [':i'=>$item1]));
check('并发退菜库存只 +2', (float)scalar($pdo, 'SELECT stock_qty FROM tbl_products WHERE id=:p', [':p'=>$pid1]) === 102.0,
    'stock=' . scalar($pdo, 'SELECT stock_qty FROM tbl_products WHERE id=:p', [':p'=>$pid1]));
check('并发退菜只出一张退菜单', (int)scalar($pdo,
    "SELECT COUNT(*) FROM tbl_print_events WHERE shop_code=:s AND event_type='refund' AND JSON_EXTRACT(payload,'$.bizRef.bizNo')='CONC-RETURN-1'",
    [':s'=>$shop]) === 1);

// 2) 并发退款：3 份同时退 2+2 → 只允许一个成功，库存只 +2
$pid2 = makeProduct($pdo, $shop, '并发退款');
$order2 = makeOrder($pdo, $shop, 'CONC-REFUND-2', '已结账', 30, 3);
$item2 = makeItem($pdo, $shop, $order2, $pid2, '并发退款', 3);
execSql($pdo, "INSERT INTO tbl_order_payment(shop_code,order_id,order_no,method,amount,status,paid_at,pay_seq)
    VALUES(:s,:o,'CONC-REFUND-2','cash',30,'success',:t,1)", [':s'=>$shop,':o'=>$order2,':t'=>date('Y-m-d H:i:s')]);
execSql($pdo, "INSERT INTO tbl_kds_tickets(shop_code,order_id,order_no,item_id,product_id,product_name,total_qty,state,order_time,table_no)
    VALUES(:s,:o,'CONC-REFUND-2',:i,:p,'并发退款',3,'done',:t,'C-01')",
    [':s'=>$shop,':o'=>$order2,':i'=>$item2,':p'=>$pid2,':t'=>date('Y-m-d H:i:s')]);
$res2 = runPair($root, $dsn, $user, $pass, $shop, $machine, 'actionPosOrderRefund',
    ['orderId'=>$order2,'reason'=>'菜品问题','fundMode'=>'cash','operatorNo'=>'CONC-MGR','items'=>[['itemId'=>$item2,'qty'=>2]],'clientActionId'=>'conc_refund_a'],
    ['orderId'=>$order2,'reason'=>'菜品问题','fundMode'=>'cash','operatorNo'=>'CONC-MGR','items'=>[['itemId'=>$item2,'qty'=>2]],'clientActionId'=>'conc_refund_b']);
$okCount2 = (int)!empty($res2[0]['success']) + (int)!empty($res2[1]['success']);
check('并发退款恰好一个成功', $okCount2 === 1, json_encode($res2, JSON_UNESCAPED_UNICODE));
check('并发退款 refunded_qty=2', (int)scalar($pdo, 'SELECT refunded_qty FROM tbl_order_items WHERE id=:i', [':i'=>$item2]) === 2,
    'refunded=' . scalar($pdo, 'SELECT refunded_qty FROM tbl_order_items WHERE id=:i', [':i'=>$item2]));
check('并发退款库存只 +2', (float)scalar($pdo, 'SELECT stock_qty FROM tbl_products WHERE id=:p', [':p'=>$pid2]) === 102.0);
check('并发退款只一条退款记录', (int)scalar($pdo,
    'SELECT COUNT(*) FROM tbl_order_refunds WHERE order_id=:o', [':o'=>$order2]) === 1);

// 3) 并发撤单：只允许一个成功，库存只 +3
$pid3 = makeProduct($pdo, $shop, '并发撤单');
$order3 = makeOrder($pdo, $shop, 'CONC-CANCEL-3', '进行中', 30, 3);
$item3 = makeItem($pdo, $shop, $order3, $pid3, '并发撤单', 3);
execSql($pdo, "INSERT INTO tbl_kds_tickets(shop_code,order_id,order_no,item_id,product_id,product_name,total_qty,state,order_time,table_no)
    VALUES(:s,:o,'CONC-CANCEL-3',:i,:p,'并发撤单',3,'pending_prep',:t,'C-01')",
    [':s'=>$shop,':o'=>$order3,':i'=>$item3,':p'=>$pid3,':t'=>date('Y-m-d H:i:s')]);
$res3 = runPair($root, $dsn, $user, $pass, $shop, $machine, 'actionTableOrderCancel',
    ['orderId'=>$order3,'reason'=>'并发撤单A','operatorNo'=>'CONC-MGR','clientActionId'=>'conc_cancel_a'],
    ['orderId'=>$order3,'reason'=>'并发撤单B','operatorNo'=>'CONC-MGR','clientActionId'=>'conc_cancel_b']);
$okCount3 = (int)!empty($res3[0]['success']) + (int)!empty($res3[1]['success']);
check('并发撤单恰好一个成功', $okCount3 === 1, json_encode($res3, JSON_UNESCAPED_UNICODE));
check('并发撤单库存只 +3', (float)scalar($pdo, 'SELECT stock_qty FROM tbl_products WHERE id=:p', [':p'=>$pid3]) === 103.0,
    'stock=' . scalar($pdo, 'SELECT stock_qty FROM tbl_products WHERE id=:p', [':p'=>$pid3]));
check('并发撤单只一张撤菜单', (int)scalar($pdo,
    "SELECT COUNT(*) FROM tbl_print_events WHERE shop_code=:s AND event_type='cancel' AND JSON_EXTRACT(payload,'$.bizRef.bizNo')='CONC-CANCEL-3'",
    [':s'=>$shop]) === 1);

echo "\nRESULT pass={$passCount} fail={$failCount}\n";
exit($failCount === 0 ? 0 : 1);
