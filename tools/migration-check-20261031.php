<?php

declare(strict_types=1);

/**
 * 2026-10-31 迁移检查：空库全量 schema + 历史快照分别执行 01/02/03 迁移各两次。
 *
 * 用法（隔离 MySQL）：
 *   php tools/migration-check-20261031.php
 * 环境变量：LICENSE_TEST_USER / LICENSE_TEST_PASS（默认 wsluser/wsluser）
 * 会 DROP/CREATE 两个专用测试库：
 *   cashreg_migcheck_20261031 / cashreg_hist_20261031
 */

$root = dirname(__DIR__);
$host = getenv('LICENSE_TEST_HOST') ?: '127.0.0.1';
$port = (int)(getenv('LICENSE_TEST_PORT') ?: 3306);
$user = getenv('LICENSE_TEST_USER') ?: 'wsluser';
$pass = getenv('LICENSE_TEST_PASS') ?: 'wsluser';
$freshDb = 'cashreg_migcheck_20261031';
$histDb = 'cashreg_hist_20261031';
$mig01 = $root . '/db/migrations/20261031_01_order_reversal.sql';
$mig02 = $root . '/db/migrations/20261031_02_front_printer_binding.sql';
$mig03 = $root . '/db/migrations/20261031_03_cashier_must_change_password.sql';
$schema = $root . '/db/schema.sql';
$snapshot = $root . '/work/退菜撤单与KDS一致性-2026-10-31/historical-schema-HEAD.sql';

$passCount = 0;
$failCount = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $passCount, $failCount;
    if ($ok) { $passCount++; echo "PASS {$name}\n"; }
    else { $failCount++; echo "FAIL {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}
function runSql(mysqli $db, string $path): void
{
    $sql = file_get_contents($path);
    if ($sql === false) throw new RuntimeException('read failed: ' . $path);
    if (!$db->multi_query($sql)) throw new RuntimeException('SQL failed: ' . $path . ' ' . $db->error);
    do {
        if ($res = $db->store_result()) $res->free();
        if ($db->errno) throw new RuntimeException('SQL failed: ' . $path . ' ' . $db->error);
    } while ($db->more_results() && $db->next_result());
}
function columnExists(mysqli $db, string $table, string $column): bool
{
    $st = $db->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
    $st->bind_param('ss', $table, $column);
    $st->execute();
    $n = (int)$st->get_result()->fetch_row()[0];
    return $n > 0;
}
function tableExists(mysqli $db, string $table): bool
{
    $st = $db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    $st->bind_param('s', $table);
    $st->execute();
    return (int)$st->get_result()->fetch_row()[0] > 0;
}
function scalar(mysqli $db, string $sql): string
{
    $r = $db->query($sql);
    return (string)($r->fetch_row()[0] ?? '');
}
function recreate(mysqli $db, string $name): void
{
    $db->query('DROP DATABASE IF EXISTS `' . $name . '`');
    if (!$db->query('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci')) {
        throw new RuntimeException('create db failed: ' . $db->error);
    }
    $db->select_db($name);
}

$db = new mysqli($host, $user, $pass, '', $port);
if ($db->connect_errno) { fwrite(STDERR, "connect failed: {$db->connect_error}\n"); exit(2); }
$db->set_charset('utf8mb4');

try {
    echo "== fresh schema + migrations x2 ==\n";
    recreate($db, $freshDb);
    runSql($db, $schema);
    check('schema.sql 已包含 tbl_printers.bound_machine_code', columnExists($db, 'tbl_printers', 'bound_machine_code'));
    foreach ([1, 2] as $round) {
        runSql($db, $mig01);
        runSql($db, $mig02);
        runSql($db, $mig03);
        check("第 {$round} 次执行 01+02+03 无错误", true);
    }
    foreach ([
        ['tbl_order_items', 'item_note'],
        ['tbl_order_items', 'refunded_qty'],
        ['tbl_kds_tickets', 'return_reason'],
        ['tbl_kds_tickets', 'last_return_qty'],
        ['tbl_kds_tickets', 'return_at'],
        ['tbl_order_refunds', 'refund_type'],
        ['tbl_order_refunds', 'items_json'],
        ['tbl_printers', 'bound_machine_code'],
        ['tbl_cashiers', 'must_change_password'],
    ] as [$t, $c]) {
        check("列 {$t}.{$c}", columnExists($db, $t, $c));
    }
    check('表 tbl_order_refund_items', tableExists($db, 'tbl_order_refund_items'));

    echo "== historical snapshot + migrations x2 ==\n";
    recreate($db, $histDb);
    runSql($db, $snapshot);
    $db->query("INSERT INTO tbl_order_items(order_id,product_id,product_name,price,qty,spec,served_qty,return_qty)
        VALUES(9001,501,'历史菜',12.50,3,'微辣',1,1)");
    $itemId = (int)$db->insert_id;
    $db->query("INSERT INTO tbl_kds_tickets(order_id,order_no,item_id,product_id,product_name,total_qty,done_qty,return_qty,state)
        VALUES(9001,'HIST-9001',{$itemId},501,'历史菜',3,1,1,'pending_prep')");
    $db->query("INSERT INTO tbl_order_refunds(order_id,order_no,amount,reason,status)
        VALUES(9001,'HIST-9001',12.50,'菜品问题','已退款')");
    $db->query("INSERT INTO tbl_printers(shop_code,name,type,connection,address,local_name,enabled,is_default)
        VALUES('S-HIST','历史前台','小票机','USB','','TP586L-A',1,1)");
    foreach ([1, 2] as $round) {
        runSql($db, $mig01);
        runSql($db, $mig02);
        runSql($db, $mig03);
        check("历史快照第 {$round} 次执行 01+02+03 无错误", true);
    }
    check('历史行保留', scalar($db, "SELECT CONCAT_WS('|',product_name,qty,spec,return_qty,refunded_qty,item_note) FROM tbl_order_items WHERE id={$itemId}") === '历史菜|3|微辣|1|0|');
    check('历史 KDS 保留', scalar($db, "SELECT CONCAT_WS('|',total_qty,done_qty,return_qty,last_return_qty) FROM tbl_kds_tickets WHERE item_id={$itemId}") === '3|1|1|0');
    check('历史退款保留', scalar($db, "SELECT CONCAT_WS('|',amount,reason,status,refund_type) FROM tbl_order_refunds WHERE order_id=9001") === '12.50|菜品问题|已退款|full');
    check('历史打印机绑定默认空', scalar($db, "SELECT bound_machine_code FROM tbl_printers WHERE shop_code='S-HIST'") === '');
} catch (Throwable $e) {
    fwrite(STDERR, 'EXCEPTION ' . $e->getMessage() . "\n");
    $failCount++;
}

echo "\nRESULT pass={$passCount} fail={$failCount}\n";
exit($failCount === 0 ? 0 : 1);
