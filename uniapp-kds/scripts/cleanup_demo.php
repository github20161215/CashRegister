<?php
// KDS 演示环境复位：清掉造单产生的脏数据，让桌台恢复空闲
//
// 用法：
//   php scripts/cleanup_demo.php                # 预览（不写库），只处理今天起的订单
//   php scripts/cleanup_demo.php --apply        # 实际执行
//   php scripts/cleanup_demo.php --all          # 不限日期（连历史数据一起清，慎用）
//   php scripts/cleanup_demo.php --wipe         # KDS 票行改为直接删除
//
// 处理内容：
//   1) tbl_orders：Status=进行中 且 ReceivedAmount=0 的订单 → 已作废
//   2) tbl_tables：Status 为 用餐中/待清台 的桌台 → 空闲，清空占用字段
//   3) tbl_kds_tickets：演示票行 → pending_prep / 清标记（--wipe 则删除）
//
// 安全：默认只处理「今天 00:00 之后」创建的订单，避免误伤历史真实数据。
$apply = in_array('--apply', $argv, true);
$wipe  = in_array('--wipe', $argv, true);
$all   = in_array('--all', $argv, true);
$today = date('Y-m-d');

$pdo = new PDO('mysql:host=127.0.0.1;dbname=CashRegister;charset=utf8mb4',
    getenv('DB_USER') ?: 'wsluser', getenv('DB_PASS') ?: 'wsluser', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

echo ($apply ? "模式：APPLY（写库）\n" : "模式：DRY-RUN（只预览，加 --apply 才写库）\n");
echo '范围：' . ($all ? "全部日期（含历史）" : "仅 {$today} 起的订单") . "\n";
echo "----------------------------------------\n";

$whereOrder = "Status='进行中' AND (ReceivedAmount IS NULL OR ReceivedAmount=0)";
if (!$all) {
    // 只认标准日期格式 YYYY-MM-DD ...，避免误伤 Time 为 202609192230 这类老数据
    $whereOrder .= " AND Time REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}' AND Time >= " . $pdo->quote($today . ' 00:00:00');
}

$orders = $pdo->query("SELECT Id, OrderNo, TableNo, Status, Time, ReceivedAmount FROM tbl_orders WHERE {$whereOrder}")->fetchAll();
echo '[1] 可作废订单（进行中且未收款）: ' . count($orders) . " 单\n";
foreach ($orders as $o) {
    echo "    #{$o['Id']} {$o['OrderNo']} 桌台{$o['TableNo']} {$o['Time']} 已收{$o['ReceivedAmount']}\n";
}

// 只复位“与可作废订单关联 或 本身无单”的桌台
$skipTids = [];
if (!$all) {
    $old = $pdo->query("SELECT DISTINCT Id FROM tbl_orders WHERE Status='进行中' AND Time < " . $pdo->quote($today . ' 00:00:00') . " AND Time REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}'")->fetchAll();
    foreach ($old as $r) { $skipTids[] = (int)$r['Id']; }
}
$tables = $pdo->query("SELECT Id, TableNo, Area, Status, OrderId FROM tbl_tables WHERE Status IN ('用餐中','待清台')")->fetchAll();
$tables = array_values(array_filter($tables, function ($t) use ($skipTids) {
    return !in_array((int)$t['OrderId'], $skipTids, true) || (int)$t['OrderId'] === 0;
}));
echo '[2] 可复位桌台: ' . count($tables) . " 个\n";
foreach ($tables as $t) {
    echo "    {$t['TableNo']}(Id={$t['Id']}) {$t['Area']} {$t['Status']} OrderId={$t['OrderId']}\n";
}

$tickets = $pdo->query('SELECT COUNT(*) c FROM tbl_kds_tickets')->fetch();
echo "[3] KDS 票行: {$tickets['c']} 条" . ($wipe ? '（将删除）' : '（将重置为 pending_prep）') . "\n";

if (!$apply) {
    echo "----------------------------------------\n未写库。确认无误后执行： php scripts/cleanup_demo.php --apply\n";
    exit(0);
}

$pdo->beginTransaction();
try {
    $n1 = $pdo->exec("UPDATE tbl_orders SET Status='已作废' WHERE {$whereOrder}");
    $idList = array_map(function ($t) { return (int)$t['Id']; }, $tables);
    $n2 = 0;
    if ($idList) {
        $n2 = $pdo->exec('UPDATE tbl_tables SET Status=\'空闲\', Waiter=\'\', OrderedCount=0, ServedCount=0,
            Amount=0, Duration=0, OrderId=0, CustomerName=\'\', ReservedTime=\'\', RemainingTime=\'\', Deposit=0
            WHERE Id IN (' . implode(',', $idList) . ')');
    }
    if ($wipe) {
        $n3 = $pdo->exec('DELETE FROM tbl_kds_tickets');
    } else {
        $n3 = $pdo->exec("UPDATE tbl_kds_tickets SET state='pending_prep', done_qty=0, last_stage='',
            call_flag=0, cook_flag=0, rush_flag=0, rush_at=NULL, returned=0, return_qty=0, return_notified=0");
    }
    $pdo->commit();
    echo "----------------------------------------\n";
    echo "✓ 作废订单 {$n1} 单 | 复位桌台 {$n2} 个 | " . ($wipe ? "删除票行 {$n3}" : "重置票行 {$n3}") . "\n";
} catch (Throwable $e) {
    $pdo->rollBack();
    echo '✗ 失败已回滚: ' . $e->getMessage() . "\n";
    exit(1);
}

$s = $pdo->query('SELECT Status, COUNT(*) c FROM tbl_tables GROUP BY Status');
echo '当前桌台分布: ';
foreach ($s as $r) { echo $r['Status'] . '=' . $r['c'] . '  '; }
echo "\n";
