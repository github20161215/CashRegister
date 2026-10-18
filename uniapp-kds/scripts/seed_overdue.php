<?php
/**
 * 造「超时展示」测试数据：插入若干不同下单时间的 KDS 票行
 * 覆盖：距超时(<10min) / 一级超时(10~20min) / 二级超时(>=20min) / done 不显示
 * 用法：php scripts/seed_overdue.php [clean]
 */
$clean = in_array('clean', $argv, true);
$p = new PDO("mysql:host=127.0.0.1;port=3306;dbname=CashRegister;charset=utf8mb4",
  getenv('DB_USER') ?: 'wsluser', getenv('DB_PASS') ?: 'wsluser',
  [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$shop = 'SH-1027';

if ($clean) {
  $n = $p->exec("DELETE FROM tbl_kds_tickets WHERE item_id >= 900000");
  echo "已清理测试票 {$n} 行\n";
  exit;
}

// item_id 唯一，用 9xxxxx 段避免与真实数据冲突
$rows = [
  ['宫保鸡丁(超时测试)', 'pending_prep',  3,  'A1', '1号桌'],
  ['水煮牛肉(超时测试)', 'pending_cook',  13, 'A1', '1号桌'],
  ['凉拌木耳(超时测试)', 'pending_serve', 25, 'A2', '2号桌'],
  ['麻婆豆腐(超时测试)', 'pending_prep',  45, 'B1', '3号桌'],
];
$p->exec("DELETE FROM tbl_kds_tickets WHERE item_id >= 900000");
$st = $p->prepare("INSERT INTO tbl_kds_tickets
  (shop_code, order_id, order_no, item_id, product_id, product_name, total_qty, done_qty,
   spec, item_note, table_no, order_type, source, stall_id, state, last_stage, order_time)
  VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
$i = 0;
foreach ($rows as $r) {
  $i++;
  $st->execute([
    $shop, 90000 + $i, 'TEST-OVER-' . $i, 900000 + $i, 900 + $i, $r[0], 1, 0,
    '', '超时测试', $r[4], '堂食', '收银机', 0, $r[1], '', 
    date('Y-m-d H:i:s', time() - $r[2] * 60)
  ]);
  echo "插入 {$r[0]}  state={$r[1]}  等待{$r[2]}分钟\n";
}
echo "\n完成，共 " . count($rows) . " 行。清理：php scripts/seed_overdue.php clean\n";
