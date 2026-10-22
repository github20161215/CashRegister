<?php
/**
 * P0 快捷单续单 + P2-1 zombieSweep 守卫 + P2-3 Dishes 聚合口径 专项回归
 * 自造自清：所有造的数据 remark 含 SMOKE-QO快捷单回归，结束自动删除。
 * 用法：C:/php83/php.exe scripts\test_quick_order.php [--keep]
 */
error_reporting(E_ALL); ini_set('display_errors', '1');
date_default_timezone_set('Asia/Shanghai');
if (PHP_SAPI !== 'cli') exit("只能命令行运行\n");

const MC   = 'A07C-95D8-5FF0-52D5-B6C1-345A-63F7-A3C8';
const EMP  = 'GX1027';
const MARK = 'SMOKE-QO快捷单回归';
$BASE = getenv('TEST_BASE') ?: 'http://127.0.0.1:8081';   // 可用 TEST_BASE 指定（如后端挂在 8083）
$KEEP = in_array('--keep', $argv, true);

function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $cfg = @include __DIR__ . '/../config/db.php';
    preg_match('/host=([^;]+)/', (string)$cfg['dsn'], $m) ? $host = $m[1] : $host = '127.0.0.1';
    preg_match('/port=(\d+)/', (string)$cfg['dsn'], $m)   ? $port = $m[1] : $port = '3306';
    preg_match('/dbname=([^;]+)/', (string)$cfg['dsn'], $m) ? $name = $m[1] : $name = 'CashRegister';
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
        (string)$cfg['username'], (string)$cfg['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    return $pdo;
}
function shopCode(): string {
    static $s = null; if ($s !== null) return $s;
    $st = db()->prepare("SELECT shop_code FROM tbl_device_binds
                          WHERE REPLACE(machine_code,'-','') = REPLACE(?,'-','') AND status='正常' ORDER BY id DESC LIMIT 1");
    $st->execute([MC]);
    return (string)($st->fetchColumn() ?: 'SH-1027');
}
function req(string $route, array $body = [], array $headers = []): array {
    global $BASE;
    $hdr = "Content-Type: application/json";
    foreach ($headers as $k => $v) $hdr .= "\r\n{$k}: {$v}";
    $ctx = ['http' => ['method'=>'POST','header'=>$hdr,'timeout'=>20,'ignore_errors'=>true,
        'content'=>json_encode($body, JSON_UNESCAPED_UNICODE)]];
    $raw = @file_get_contents($BASE.'/index.php?r='.$route, false, stream_context_create($ctx));
    return ['status' => -1, 'body' => json_decode((string)$raw, true) ?: [], 'raw' => (string)$raw];
}
$pass = 0; $fail = 0;
function chk(string $n, bool $c, string $extra = ''): void {
    global $pass, $fail;
    if ($c) { $pass++; echo "  [PASS] $n\n"; }
    else    { $fail++; echo "  [FAIL] $n  $extra\n"; }
}

$SC = shopCode(); $pdo = db(); $hMC = ['X-Machine-Code' => MC];
echo "== P0 快捷单：建单回执 + 二次续单 ==\n";

// 登录拿 token（退菜接口走 L2 令牌鉴权）
$lr = req('tblgoods/login', ['employeeNo' => EMP, 'password' => '123456']);
$token = (string)($lr['body']['token'] ?? '');
if ($token === '') exit("登录失败，无法继续：" . json_encode($lr['body'], JSON_UNESCAPED_UNICODE) . "\n");
$hAuth = $hMC + ['Authorization' => 'Bearer ' . $token];

// 测试菜品：在售、有价、非套餐
$p = $pdo->query("SELECT Id, Price, name AS ProductName FROM tbl_products
                   WHERE shop_code = " . $pdo->quote($SC) . " AND Price > 0 AND soldout = 0 ORDER BY Id LIMIT 1")->fetch();
if (!$p) exit("无在售菜品可测\n");
$pid = (int)$p['Id']; $price = (float)$p['Price'];
$stockBefore = (float)$pdo->query("SELECT stock_qty FROM tbl_products WHERE Id=$pid")->fetchColumn();
echo "  测试菜品: {$p['ProductName']}(#$pid) 单价 $price\n";

$base0 = (int)$pdo->query("SELECT COUNT(*) FROM tbl_orders WHERE shop_code=" . $pdo->quote($SC) . " AND remark=" . $pdo->quote(MARK))->fetchColumn();

// ① 首次快捷单：orderId=0 + quickTable=0000 → 服务端建单，回执必须带 orderId（Form1 透传的契约）
$r = req('tblgoods/table-order-submit',
    ['orderId'=>0, 'quickTable'=>'0000', 'items'=>[['productId'=>$pid,'qty'=>1]],
     'operatorNo'=>EMP, 'device'=>'SMOKE-QO', 'remark'=>MARK], $hMC);
$oid = (int)($r['body']['data']['orderId'] ?? 0);
chk('首次快捷单建单成功且回执带 orderId（P0 契约）',
    ($r['body']['success'] ?? false) === true && $oid > 0, json_encode($r['body'], JSON_UNESCAPED_UNICODE));
if (!$oid) exit("首次建单失败，无法继续\n");

// ② 修复后的客户端第二次下单：带真实 orderId → 必须续单
$r2 = req('tblgoods/table-order-submit',
    ['orderId'=>$oid, 'quickTable'=>'0000', 'items'=>[['productId'=>$pid,'qty'=>1]],
     'operatorNo'=>EMP, 'device'=>'SMOKE-QO', 'remark'=>MARK], $hMC);
chk('二次下单（携带 orderId）成功', ($r2['body']['success'] ?? false) === true, json_encode($r2['body'], JSON_UNESCAPED_UNICODE));
$made = (int)$pdo->query("SELECT COUNT(*) FROM tbl_orders WHERE shop_code=" . $pdo->quote($SC) . " AND remark=" . $pdo->quote(MARK))->fetchColumn() - $base0;
chk('两次下单只产生 1 笔订单（不重复建单）', $made === 1, "新增=$made");

// ③ P2-3：同名菜两行 → Dishes 聚合为 1 条 qty=2（下单/退菜同口径）
$o = $pdo->query("SELECT Dishes, ItemCount, Amount, QtyCount FROM tbl_orders WHERE Id=$oid")->fetch();
$d = json_decode((string)$o['Dishes'], true) ?: [];
chk('Dishes 按 菜名+单价 聚合为 1 条 qty=2', count($d) === 1 && (int)($d[0]['qty'] ?? 0) === 2, (string)$o['Dishes']);
chk('ItemCount=1 / QtyCount=2', (int)$o['ItemCount'] === 1 && (int)$o['QtyCount'] === 2, json_encode($o, JSON_UNESCAPED_UNICODE));
chk('Amount = 2×单价', abs((float)$o['Amount'] - 2 * $price) < 0.01, (string)$o['Amount']);

echo "== P2-3 退菜重算同口径 ==\n";
// GX1027 是收银员角色：临时设置退菜密码（测试完在清理段还原）
$TEST_RP_PWD = '246810';
$rpHashBefore = $pdo->query("SELECT return_password_hash FROM tbl_cashiers WHERE employee_no = " . $pdo->quote(EMP) . " ORDER BY id DESC LIMIT 1")->fetchColumn();
$pdo->prepare("UPDATE tbl_cashiers SET return_password_hash = ? WHERE employee_no = ?")
    ->execute([password_hash($TEST_RP_PWD, PASSWORD_DEFAULT), EMP]);
$itemId = (int)$pdo->query("SELECT id FROM tbl_order_items WHERE order_id=$oid AND product_id=$pid AND (qty - return_qty) > 0 ORDER BY id ASC LIMIT 1")->fetchColumn();
$r3 = req('tblgoods/order-item-return',
    ['orderId'=>$oid, 'itemId'=>$itemId, 'qty'=>1, 'reason'=>MARK, 'operatorNo'=>EMP, 'device'=>'SMOKE-QO', 'returnPassword'=>$TEST_RP_PWD], $hAuth);
chk('退 1 份成功', ($r3['body']['success'] ?? false) === true, json_encode($r3['body'], JSON_UNESCAPED_UNICODE));
$o2 = $pdo->query("SELECT Dishes, ItemCount, Amount, QtyCount FROM tbl_orders WHERE Id=$oid")->fetch();
$d2 = json_decode((string)$o2['Dishes'], true) ?: [];
chk('退后 Dishes 仍 1 条 qty=1（口径一致）', count($d2) === 1 && (int)($d2[0]['qty'] ?? 0) === 1, (string)$o2['Dishes']);
chk('退后 Amount = 单价', abs((float)$o2['Amount'] - $price) < 0.01, (string)$o2['Amount']);

echo "== P2-1 全退单不被 zombieSweep 作废 ==\n";
// 退掉最后 1 份 → ItemCount=0、订单仍进行中；回拨 90 分钟后触发清扫，订单必须还在
$itemId2 = (int)$pdo->query("SELECT id FROM tbl_order_items WHERE order_id=$oid AND product_id=$pid AND (qty - return_qty) > 0 ORDER BY id ASC LIMIT 1")->fetchColumn();
$r4 = req('tblgoods/order-item-return',
    ['orderId'=>$oid, 'itemId'=>$itemId2, 'qty'=>1, 'reason'=>MARK, 'operatorNo'=>EMP, 'device'=>'SMOKE-QO', 'returnPassword'=>$TEST_RP_PWD], $hAuth);
chk('全退完成', ($r4['body']['success'] ?? false) === true, json_encode($r4['body'], JSON_UNESCAPED_UNICODE));
$pdo->prepare("UPDATE tbl_orders SET Time = ? WHERE Id = ?")->execute([date('Y-m-d H:i:s', time() - 5400), $oid]);
req('tblgoods/table-ping', [], $hMC);   // 触发 zombieSweep（table-ping 内嵌清扫）
usleep(300000);
$st = (string)$pdo->query("SELECT Status FROM tbl_orders WHERE Id=$oid")->fetchColumn();
chk('全退单回拨 90 分钟后未被自动作废（守卫生效）', $st !== '已作废', "Status=$st");

// 清扫不该误伤：快速核对「从未点单」的老单仍会被扫（正向对照）——造一笔 0 明细的进行中单
$pdo->prepare("INSERT INTO tbl_orders (OrderNo, shop_code, TableNo, People, Status, Time, Amount, ItemCount, HoldFlag, remark)
               VALUES ('SMOKE-QO-Z', ?, '0000', 1, '进行中', ?, 0, 0, 0, ?)")
    ->execute([$SC, date('Y-m-d H:i:s', time() - 5400), MARK]);
$zid = (int)$pdo->lastInsertId();
req('tblgoods/table-ping', [], $hMC);
usleep(300000);
$zs = (string)$pdo->query("SELECT Status FROM tbl_orders WHERE Id=$zid")->fetchColumn();
chk('正向对照：从未点单 90 分钟仍被清扫作废（清扫功能未坏）', $zs === '已作废', "Status=$zs");

echo "\n===== 结果：PASS=$pass FAIL=$fail =====\n";

/* ---------------- 清理 ---------------- */
if (!$KEEP) {
    $del = static function (string $sql, array $p) use ($pdo): void { $pdo->prepare($sql)->execute($p); };
    $del("DELETE FROM tbl_kds_tickets WHERE order_id = ?", [$zid]);
    $del("DELETE FROM tbl_order_items WHERE order_id = ?", [$zid]);
    $del("DELETE FROM tbl_orders WHERE Id = ?", [$zid]);
    $del("DELETE FROM tbl_kds_tickets WHERE order_id = ?", [$oid]);
    $del("DELETE FROM tbl_order_items WHERE order_id = ?", [$oid]);
    $del("DELETE FROM tbl_orders WHERE Id = ?", [$oid]);
    // 操作日志（退菜/清扫写入 detail 字段）与库存流水按标记清理；菜品库存按测试前快照还原
    $del("DELETE FROM tbl_op_logs WHERE detail LIKE ?", ['%' . MARK . '%']);
    $del("DELETE FROM tbl_stock_log WHERE remark LIKE ?", ['%' . MARK . '%']);
    $del("UPDATE tbl_products SET stock_qty = ? WHERE Id = ?", [$stockBefore, $pid]);
    // 还原退菜密码
    $del("UPDATE tbl_cashiers SET return_password_hash = ? WHERE employee_no = ?",
        [$rpHashBefore !== false && $rpHashBefore !== null ? $rpHashBefore : null, EMP]);
    $cnt = 0;
    foreach (['tbl_orders','tbl_order_items','tbl_kds_tickets','tbl_op_logs'] as $t) {
        $col = $t === 'tbl_op_logs' ? 'detail' : 'remark';
        try { $c = $pdo->query("SELECT COUNT(*) FROM $t WHERE $col LIKE " . $pdo->quote('%' . MARK . '%'))->fetchColumn(); $cnt += (int)$c; } catch (\Throwable $e) {}
    }
    echo "清理完成（剩余残留标记行：{$cnt}，仅统计用途）\n";
} else {
    echo "--keep：保留测试数据（订单 #$oid / #$zid）\n";
}
exit($fail > 0 ? 1 : 0);
