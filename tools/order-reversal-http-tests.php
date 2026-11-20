<?php

declare(strict_types=1);

/**
 * 退菜/撤单/退款 HTTP 集成测试（真实 PHP Web 服务 + 隔离库）。
 *
 * 环境变量：
 *   BASE_URL=http://127.0.0.1:8899
 *   LICENSE_TEST_DSN / LICENSE_TEST_USER / LICENSE_TEST_PASS
 *
 * 前置库需执行 db/migrations/20261119_01_order_cancel_audit.sql（撤单强制审计）。
 */

$root = dirname(__DIR__);
$base = rtrim(getenv('BASE_URL') ?: '', '/');
$dsn = getenv('LICENSE_TEST_DSN') ?: '';
$user = getenv('LICENSE_TEST_USER') ?: '';
$pass = getenv('LICENSE_TEST_PASS') ?: '';
if ($base === '' || $dsn === '') {
    fwrite(STDERR, "BASE_URL and LICENSE_TEST_DSN are required\n");
    exit(2);
}
$pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$shop = 'S-HTTP-T';
$machine = 'HTTP-TEST-01';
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
function httpPost(string $base, string $route, array $body, array $headers = []): array
{
    $raw = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $h = array_merge(['Content-Type: application/json', 'Content-Length: ' . strlen($raw)], $headers);
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'header' => implode("\r\n", $h), 'content' => $raw,
        'ignore_errors' => true, 'timeout' => 20,
    ]]);
    $out = @file_get_contents($base . '/index.php?r=' . $route, false, $ctx);
    $status = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) $status = (int)$m[1];
    $json = json_decode((string)$out, true);
    return [$status, is_array($json) ? $json : null, (string)$out];
}

foreach ([
    'DELETE FROM tbl_print_plan_items WHERE shop_code=:s','DELETE FROM tbl_print_tasks WHERE shop_code=:s',
    'DELETE FROM tbl_print_events WHERE shop_code=:s','DELETE FROM tbl_client_actions WHERE shop_code=:s',
    'DELETE FROM tbl_order_cancel_audits WHERE shop_code=:s',
    'DELETE FROM tbl_kds_tickets WHERE shop_code=:s','DELETE FROM tbl_kds_devices WHERE shop_code=:s',
    'DELETE FROM tbl_order_refund_items WHERE shop_code=:s','DELETE FROM tbl_order_refunds WHERE shop_code=:s',
    'DELETE FROM tbl_order_payment WHERE shop_code=:s','DELETE FROM tbl_stock_flows WHERE shop_code=:s',
    'DELETE FROM tbl_order_items WHERE shop_code=:s','DELETE FROM tbl_orders WHERE shop_code=:s',
    'DELETE FROM tbl_products WHERE shop_code=:s','DELETE FROM tbl_device_binds WHERE shop_code=:s',
    'DELETE FROM tbl_cashiers WHERE shop_code=:s','DELETE FROM tbl_op_logs WHERE device=:s',
] as $sql) execSql($pdo, $sql, [':s' => $shop]);

$t = date('Y-m-d H:i:s');
execSql($pdo, "INSERT INTO tbl_device_binds(machine_code,shop_code,terminal_no,bind_code,device_name,bound_at,status,created_at)
    VALUES('HTTPTEST01',:s,'01','TEST','HTTP测试',:t,'正常',:t)", [':s' => $shop, ':t' => $t]);
execSql($pdo, "INSERT INTO tbl_cashiers(employee_no,name,password_hash,return_password_hash,role,shop_code,status,token,token_expires_at)
    VALUES('HTTP-MGR','HTTP店长','x',:p,'店长',:s,'正常','http-token',:e)",
    [':p' => password_hash('4444', PASSWORD_DEFAULT), ':s' => $shop, ':e' => date('Y-m-d H:i:s', time() + 3600)]);
execSql($pdo, "INSERT INTO tbl_products(shop_code,code,name,category,price,stock_qty,use_stock,soldout,price_mode,stall_id)
    VALUES(:s,'HTTP-P1','HTTP菜品','测试',10.00,100,1,0,'unit',0)", [':s' => $shop]);
$pid = (int)$pdo->lastInsertId();
execSql($pdo, "INSERT INTO tbl_orders(shop_code,OrderNo,TableNo,Status,Time,Cashier,Amount,Subtotal,ItemCount,QtyCount,Dishes)
    VALUES(:s,'HTTP-ORDER-1','H-01','进行中',:t,'HTTP店长',0,0,0,0,'[]')", [':s' => $shop, ':t' => $t]);
$orderId = (int)$pdo->lastInsertId();
$headers = ['X-Machine-Code: ' . $machine, 'Authorization: Bearer http-token'];

// H5 下单（带备注）：HTTP 真链路
[$st, $res, $raw] = httpPost($base, 'tblgoods/table-order-submit', [
    'orderId' => $orderId, 'device' => 'H5扫码点餐',
    'items' => [['productId' => $pid, 'qty' => 3, 'remark' => '不要葱']],
    'clientActionId' => 'http_submit_1',
], $headers);
check('HTTP H5 下单成功', $st === 200 && !empty($res['success']), "status=$st raw=$raw");
$itemId = (int)scalar($pdo, 'SELECT id FROM tbl_order_items WHERE order_id=:o ORDER BY id ASC LIMIT 1', [':o' => $orderId]);
check('HTTP 下单备注落 item_note', (string)scalar($pdo, 'SELECT item_note FROM tbl_order_items WHERE id=:i', [':i' => $itemId]) === '不要葱');

// KDS 轮询建票
execSql($pdo, "INSERT INTO tbl_kds_devices(shop_code,device_code,name,modes,range_hours,login_token,status)
    VALUES(:s,'HTTP-KDS','HTTP KDS','prep,cook',24,'http-kds-token',1)", [':s' => $shop]);
$kdsHeaders = ['X-Kds-Token: http-kds-token', 'X-Machine-Code: HTTP-KDS'];
[$st, $poll, $raw] = httpPost($base, 'tblgoods/kds-poll', [], $kdsHeaders);
check('HTTP KDS 轮询成功', $st === 200 && !empty($poll['data']), "status=$st raw=$raw");

// HTTP 退菜 1 份（幂等重试）
[$st, $ret, $raw] = httpPost($base, 'tblgoods/order-item-return', [
    'orderId' => $orderId, 'itemId' => $itemId, 'qty' => 1, 'reason' => '顾客改单',
    'operatorNo' => 'HTTP-MGR', 'clientActionId' => 'http_return_1',
], $headers);
check('HTTP 退菜成功', $st === 200 && !empty($ret['success']), "status=$st raw=$raw");
[$st2, $ret2, $raw2] = httpPost($base, 'tblgoods/order-item-return', [
    'orderId' => $orderId, 'itemId' => $itemId, 'qty' => 1, 'reason' => '顾客改单',
    'operatorNo' => 'HTTP-MGR', 'clientActionId' => 'http_return_1',
], $headers);
check('HTTP 退菜重试返回成功快照', $st2 === 200 && !empty($ret2['success']), "status=$st2 raw=$raw2");
// 下单售出 3 → 97，退 1 → 98（重试不得再回库）
check('HTTP 退菜库存只 +1（97→98）', (float)scalar($pdo, 'SELECT stock_qty FROM tbl_products WHERE id=:p', [':p' => $pid]) === 98.0,
    'stock=' . scalar($pdo, 'SELECT stock_qty FROM tbl_products WHERE id=:p', [':p' => $pid]));
check('HTTP 退菜只一张退菜单', (int)scalar($pdo,
    "SELECT COUNT(*) FROM tbl_print_events WHERE shop_code=:s AND event_type='refund' AND JSON_EXTRACT(payload,'$.bizRef.bizNo')='HTTP-ORDER-1'", [':s' => $shop]) === 1);

// HTTP 撤单：店长同样必须验密；缺密码先被拒绝
[$stNoPwd, $cancelNoPwd, $rawNoPwd] = httpPost($base, 'tblgoods/table-order-cancel', [
    'orderId' => $orderId, 'reason' => 'HTTP撤单无密码', 'operatorNo' => 'HTTP-MGR',
    'clientActionId' => 'http_cancel_nopwd',
], $headers);
check('HTTP 店长缺撤单密码被拒绝', $stNoPwd === 200 && empty($cancelNoPwd['success'])
    && ($cancelNoPwd['code'] ?? '') === 'E_CANCEL_PASSWORD_REQUIRED',
    "status=$stNoPwd raw=$rawNoPwd");

// HTTP 撤单：只回补剩余 2 份
[$st, $cancel, $raw] = httpPost($base, 'tblgoods/table-order-cancel', [
    'orderId' => $orderId, 'reason' => 'HTTP撤单', 'operatorNo' => 'HTTP-MGR',
    'cancelPassword' => '4444',
    'clientActionId' => 'http_cancel_1',
], $headers);
check('HTTP 撤单成功', $st === 200 && !empty($cancel['success']), "status=$st raw=$raw");
// 撤单只回补未退的 2 份：98 → 100（若错误按原 qty 回库会变成 101）
check('HTTP 撤单库存只 +2（98→100）', (float)scalar($pdo, 'SELECT stock_qty FROM tbl_products WHERE id=:p', [':p' => $pid]) === 100.0,
    'stock=' . scalar($pdo, 'SELECT stock_qty FROM tbl_products WHERE id=:p', [':p' => $pid]));
check('HTTP 撤单生成 cancel 事件', (int)scalar($pdo,
    "SELECT COUNT(*) FROM tbl_print_events WHERE shop_code=:s AND event_type='cancel' AND JSON_EXTRACT(payload,'$.bizRef.bizNo')='HTTP-ORDER-1'", [':s' => $shop]) === 1);

// 撤单审计：HTTP 链路 + token 角色校验
[$st, $auditRes, $raw] = httpPost($base, 'tblgoods/cancel-audits', [
    'page' => 1, 'pageSize' => 20, 'keyword' => 'HTTP-ORDER-1',
], $headers);
check('HTTP 店长可查询撤单审计', $st === 200 && !empty($auditRes['data']['list'])
    && (string)($auditRes['data']['list'][0]['orderNo'] ?? '') === 'HTTP-ORDER-1',
    "status=$st raw=$raw");
check('HTTP 撤单审计不泄露密码', strpos((string)$raw, 'return_password_hash') === false
    && strpos((string)$raw, '$2y$') === false);

// HTTP 结账后部分退款
execSql($pdo, "INSERT INTO tbl_orders(shop_code,OrderNo,TableNo,Status,Time,Cashier,Amount,Subtotal,ItemCount,QtyCount,Dishes)
    VALUES(:s,'HTTP-REFUND-2','H-02','已结账',:t,'HTTP店长',20,20,1,2,'[]')", [':s' => $shop, ':t' => $t]);
$order2 = (int)$pdo->lastInsertId();
execSql($pdo, "INSERT INTO tbl_order_items(shop_code,order_id,product_id,product_name,price,qty,spec,served_qty,return_qty,refunded_qty,item_note)
    VALUES(:s,:o,:p,'HTTP菜品',10.00,2,'',0,0,0,'少盐')", [':s' => $shop, ':o' => $order2, ':p' => $pid]);
$item2 = (int)$pdo->lastInsertId();
execSql($pdo, "INSERT INTO tbl_order_payment(shop_code,order_id,order_no,method,amount,status,paid_at,pay_seq)
    VALUES(:s,:o,'HTTP-REFUND-2','cash',20,'success',:t,1)", [':s' => $shop, ':o' => $order2, ':t' => $t]);
[$st, $refund, $raw] = httpPost($base, 'tblgoods/pos-order-refund', [
    'orderId' => $order2, 'reason' => '菜品问题', 'fundMode' => 'cash', 'operatorNo' => 'HTTP-MGR',
    'items' => [['itemId' => $item2, 'qty' => 1]], 'clientActionId' => 'http_refund_2',
], $headers);
check('HTTP 部分退款成功', $st === 200 && !empty($refund['success']), "status=$st raw=$raw");
check('HTTP 部分退款金额=10', abs((float)($refund['data']['amount'] ?? 0) - 10.0) < 0.001,
    json_encode($refund['data'] ?? null, JSON_UNESCAPED_UNICODE));
check('HTTP 部分退款写退款明细', (int)scalar($pdo,
    'SELECT COUNT(*) FROM tbl_order_refund_items WHERE order_id=:o', [':o' => $order2]) === 1);

// HTTP 订单详情金额
[$st, $detail, $raw] = httpPost($base, 'tblgoods/pos-order-detail', ['id' => $order2], $headers);
check('HTTP 订单详情返回实交/找零/实际收入',
    $st === 200 && isset($detail['data']['tenderedTotal'], $detail['data']['changeTotal'], $detail['data']['actualIncome']),
    "status=$st raw=$raw");

echo "\nRESULT pass={$passCount} fail={$failCount}\n";
exit($failCount === 0 ? 0 : 1);
