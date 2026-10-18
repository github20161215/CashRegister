<?php
// KDS E2E 测试数据复位：把测试票行全部重置到 pending_prep、清标记
// 用法：php kds_reset.php
$pdo = new PDO('mysql:host=127.0.0.1;dbname=CashRegister;charset=utf8mb4',
    getenv('DB_USER') ?: 'wsluser', getenv('DB_PASS') ?: 'wsluser', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
]);
$n = $pdo->exec("UPDATE tbl_kds_tickets SET state='pending_prep', done_qty=0, last_stage='', call_flag=0, cook_flag=0, rush_flag=0, rush_at=NULL, returned=0, return_qty=0, return_notified=0");
echo "reset tickets: {$n}\n";
