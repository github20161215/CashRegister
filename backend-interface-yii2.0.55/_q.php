<?php
$pdo = new PDO('mysql:host=127.0.0.1;port=3306;dbname=CashRegister;charset=utf8mb4', 'wsluser', 'wsluser', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
foreach ($pdo->query("SHOW COLUMNS FROM tbl_op_logs") as $c) echo $c['Field'].' '.$c['Type']."\n";
echo "--- 最近 6 条 ---\n";
foreach ($pdo->query("SELECT id,operator_no,operator_name,action,target,detail,level,device,created_at FROM tbl_op_logs ORDER BY id DESC LIMIT 6") as $r)
    echo json_encode($r, JSON_UNESCAPED_UNICODE)."\n";
