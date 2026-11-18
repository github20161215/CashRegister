<?php

declare(strict_types=1);

/**
 * B5 M3 数据库迁移验证（隔离库，不触碰业务库）。
 *
 * 用法：
 *   M1_TEST_USER=wsluser M1_TEST_PASS=wsluser php tools/b5-m3-db-setup.php
 *
 * 覆盖：
 *   A. 空库执行 db/schema.sql + M1/M2/M3 全部迁移
 *   B. 重复执行 M3 迁移（幂等）
 *   C. 模拟 M3 之前的旧库：删除 M3 列/索引，写入历史订单/支付/优惠券后增量迁移
 *      - 历史实付金额回填（分笔流水优先，订单实收+找零兜底）
 *      - 系统新人券删除、自建券/生日券保留、card_count 同步递减
 *   D. 新旧库结构一致（列/类型/可空/默认值/索引）
 */

$root = dirname(__DIR__);
$dsnBase = getenv('M1_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('M1_TEST_USER') ?: '';
$pass = getenv('M1_TEST_PASS') ?: '';
if ($user === '') {
    fwrite(STDERR, "M1_TEST_USER is required\n");
    exit(2);
}

const FRESH_DB = 'cashreg_b5_m3_fresh';
const UPGRADE_DB = 'cashreg_b5_m3_upgrade';
const M3_MIGRATION = '20261107_01_m3_payment_recharge_coupon.sql';
$MIGRATIONS = [
    '20261106_01_m1_categories_roles.sql',
    '20261106_02_m1_role_scope.sql',
    '20261106_03_m1_role_shops_guard.sql',
    '20261106_04_m2_tables_reservations.sql',
    M3_MIGRATION,
];

$fails = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $fails;
    if (!$ok) $fails++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($detail !== '' ? ' — ' . $detail : '') . PHP_EOL;
}

function pdoBase(string $dsnBase, string $user, string $pass): PDO
{
    return new PDO($dsnBase, $user, $pass, [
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

function runFile(PDO $pdo, string $db, string $file): int
{
    $pdo->exec("USE `{$db}`");
    $n = 0;
    foreach (splitSql(file_get_contents($file)) as $stmt) {
        if (preg_match('/^(SELECT|EXECUTE|SHOW|DESCRIBE)\b/i', ltrim($stmt))) {
            $st = $pdo->query($stmt);
            if ($st) $st->fetchAll();
        } else {
            $pdo->exec($stmt);
        }
        $n++;
    }
    return $n;
}

function dropCreate(PDO $pdo, string $db): void
{
    $pdo->exec("DROP DATABASE IF EXISTS `{$db}`");
    $pdo->exec("CREATE DATABASE `{$db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
}

function scalar(PDO $pdo, string $sql, array $params = [])
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchColumn();
}

function hasColumn(PDO $pdo, string $db, string $table, string $column): bool
{
    return (int)scalar($pdo,
        'SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA=:d AND TABLE_NAME=:t AND COLUMN_NAME=:c',
        [':d' => $db, ':t' => $table, ':c' => $column]) > 0;
}

function hasIndex(PDO $pdo, string $db, string $table, string $index): bool
{
    return (int)scalar($pdo,
        'SELECT COUNT(*) FROM information_schema.STATISTICS
          WHERE TABLE_SCHEMA=:d AND TABLE_NAME=:t AND INDEX_NAME=:i',
        [':d' => $db, ':t' => $table, ':i' => $index]) > 0;
}

function dropColumnIfExists(PDO $pdo, string $db, string $table, string $column): void
{
    if (!hasColumn($pdo, $db, $table, $column)) return;
    $pdo->exec("ALTER TABLE `{$db}`.`{$table}` DROP COLUMN `{$column}`");
}

function dropIndexIfExists(PDO $pdo, string $db, string $table, string $index): void
{
    if (!hasIndex($pdo, $db, $table, $index)) return;
    $pdo->exec("ALTER TABLE `{$db}`.`{$table}` DROP INDEX `{$index}`");
}

/** 结构快照：列（名称/类型/可空/默认值）+ 索引（名称/列/唯一） */
function structure(PDO $pdo, string $db, string $table): array
{
    $cols = [];
    $st = $pdo->prepare(
        'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
           FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=:d AND TABLE_NAME=:t
          ORDER BY ORDINAL_POSITION'
    );
    $st->execute([':d' => $db, ':t' => $table]);
    foreach ($st->fetchAll() as $r) {
        $cols[(string)$r['COLUMN_NAME']] = implode('|', [
            (string)$r['COLUMN_TYPE'], (string)$r['IS_NULLABLE'],
            $r['COLUMN_DEFAULT'] === null ? 'NULL' : (string)$r['COLUMN_DEFAULT'],
        ]);
    }
    $idx = [];
    $st = $pdo->prepare(
        'SELECT INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE
           FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=:d AND TABLE_NAME=:t
          ORDER BY INDEX_NAME, SEQ_IN_INDEX'
    );
    $st->execute([':d' => $db, ':t' => $table]);
    foreach ($st->fetchAll() as $r) {
        $idx[(string)$r['INDEX_NAME']][] = (string)$r['COLUMN_NAME'] . ':' . (string)$r['NON_UNIQUE'];
    }
    ksort($idx);
    return ['columns' => $cols, 'indexes' => $idx];
}

$base = pdoBase($dsnBase, $user, $pass);
echo 'MySQL ' . $base->query('SELECT VERSION()')->fetchColumn() . "\n\n";

$schemaFile = $root . '/db/schema.sql';
check('schema.sql 存在', is_file($schemaFile));
$missing = array_values(array_filter(
    array_map(static fn($f) => $root . '/db/migrations/' . $f, $MIGRATIONS),
    static fn($f) => !is_file($f)
));
check('M1/M2/M3 迁移文件齐全', $missing === [], implode(', ', $missing));

// ---------- A. 空库 ----------
dropCreate($base, FRESH_DB);
$fresh = pdoBase($dsnBase, $user, $pass);
runFile($fresh, FRESH_DB, $schemaFile);
foreach ($MIGRATIONS as $mf) runFile($fresh, FRESH_DB, $root . '/db/migrations/' . $mf);
check('空库建表 + 全部迁移成功', true);

check('tbl_orders.TenderedAmount 存在', hasColumn($fresh, FRESH_DB, 'tbl_orders', 'TenderedAmount'));
check('tbl_order_payment.tendered_amount 存在', hasColumn($fresh, FRESH_DB, 'tbl_order_payment', 'tendered_amount'));
foreach (['principal_amount', 'gift_amount', 'promotion_id', 'promotion_name', 'client_action_id',
             'balance_before', 'balance_after', 'operator_no', 'operator_name'] as $c) {
    check("tbl_member_logs.{$c} 存在", hasColumn($fresh, FRESH_DB, 'tbl_member_logs', $c));
}
check('tbl_member_logs 幂等唯一键存在', hasIndex($fresh, FRESH_DB, 'tbl_member_logs', 'uk_member_client_action'));
check('空库不包含系统新人券', (int)scalar($fresh, "SELECT COUNT(*) FROM tbl_member_coupons WHERE source='新人'") === 0);

// ---------- B. 重复迁移 ----------
$before = [
    'orders' => (int)scalar($fresh, 'SELECT COUNT(*) FROM tbl_orders'),
    'logs' => (int)scalar($fresh, 'SELECT COUNT(*) FROM tbl_member_logs'),
];
$rerunOk = true;
try {
    foreach ($MIGRATIONS as $mf) runFile($fresh, FRESH_DB, $root . '/db/migrations/' . $mf);
} catch (Throwable $e) {
    $rerunOk = false;
    echo 'rerun error: ' . $e->getMessage() . "\n";
}
check('重复执行全部迁移不报错', $rerunOk);
check('重复迁移不重复建索引',
    (int)scalar($fresh, "SELECT COUNT(DISTINCT INDEX_NAME) FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA=:d AND TABLE_NAME='tbl_member_logs' AND INDEX_NAME='uk_member_client_action'",
        [':d' => FRESH_DB]) === 1);
check('重复迁移不改变业务数据',
    (int)scalar($fresh, 'SELECT COUNT(*) FROM tbl_orders') === $before['orders']
    && (int)scalar($fresh, 'SELECT COUNT(*) FROM tbl_member_logs') === $before['logs']);

// ---------- C. 旧库升级 ----------
dropCreate($base, UPGRADE_DB);
$up = pdoBase($dsnBase, $user, $pass);
runFile($up, UPGRADE_DB, $schemaFile);

// 还原成 M3 之前的形态
dropColumnIfExists($up, UPGRADE_DB, 'tbl_orders', 'TenderedAmount');
dropColumnIfExists($up, UPGRADE_DB, 'tbl_order_payment', 'tendered_amount');
dropIndexIfExists($up, UPGRADE_DB, 'tbl_member_logs', 'uk_member_client_action');
foreach (['principal_amount', 'gift_amount', 'promotion_id', 'promotion_name', 'client_action_id',
             'balance_before', 'balance_after', 'operator_no', 'operator_name'] as $c) {
    dropColumnIfExists($up, UPGRADE_DB, 'tbl_member_logs', $c);
}

// 历史业务数据（表内 AUTO_INCREMENT 起点不固定，必须回读真实主键）
$up->exec("INSERT INTO tbl_members (shop_code,card_no,name,phone,level,balance,gift_balance,recharge_total,gift_total,card_count,status)
 VALUES ('SH-M3','M0000001','系统种子会员','13800000301','普通',0,0,0,0,2,'正常'),
        ('SH-M3','M0000002','生日券会员','13800000302','普通',0,0,0,0,1,'正常'),
        ('SH-M3','M0000003','自建券会员','13800000303','普通',0,0,0,0,2,'正常'),
        ('SH-M3','M0000004','已用种子会员','13800000304','普通',0,0,0,0,1,'正常'),
        ('SH-M3','M0000005','过期种子会员','13800000305','普通',0,0,0,0,1,'正常'),
        ('SH-M3','M0000006','无关会员','13800000306','普通',0,0,0,0,5,'正常')");
$m1 = (int)scalar($up, "SELECT id FROM tbl_members WHERE card_no='M0000001'");
$m2 = (int)scalar($up, "SELECT id FROM tbl_members WHERE card_no='M0000002'");
$m3 = (int)scalar($up, "SELECT id FROM tbl_members WHERE card_no='M0000003'");
$m4 = (int)scalar($up, "SELECT id FROM tbl_members WHERE card_no='M0000004'");
$m5 = (int)scalar($up, "SELECT id FROM tbl_members WHERE card_no='M0000005'");
$m6 = (int)scalar($up, "SELECT id FROM tbl_members WHERE card_no='M0000006'");
$up->prepare("INSERT INTO tbl_member_coupons (shop_code,member_id,title,amount,min_consume,source,status) VALUES
        ('SH-M3',:m1,'新人券',10.00,0.00,'新人','待用'),
        ('SH-M3',:m1,'新人券',10.00,0.00,'手动','待用'),
        ('SH-M3',:m2,'生日专属券',20.00,0.00,'生日','待用'),
        ('SH-M3',:m3,'新人券',10.00,0.00,'新人','待用'),
        ('SH-M3',:m3,'新人券',10.00,5.00,'新人','待用'),
        ('SH-M3',:m3,'新人券',10.00,0.00,'扫码领券','待用'),
        ('SH-M3',:m4,'生日专属券',20.00,0.00,'生日','待用'),
        ('SH-M3',:m4,'新人券',10.00,0.00,'新人','已用'),
        ('SH-M3',:m5,'生日专属券',20.00,0.00,'生日','待用'),
        ('SH-M3',:m5,'新人券',10.00,0.00,'新人','已过期')")
    ->execute([':m1' => $m1, ':m2' => $m2, ':m3' => $m3, ':m4' => $m4, ':m5' => $m5]);

$up->exec("INSERT INTO tbl_orders (shop_code,OrderNo,TableNo,Status,Time,Amount,Subtotal,ReceivedAmount,ChangeAmount)
 VALUES ('SH-M3','T001','A1','已结账','2026-11-07 10:00:00',10,10,10,40),
        ('SH-M3','T002','A2','已结账','2026-11-07 11:00:00',20,20,20,5),
        ('SH-M3','T003','A3','已结账','2026-11-07 12:00:00',30,30,0,0)");
$o1 = (int)scalar($up, "SELECT Id FROM tbl_orders WHERE OrderNo='T001'");
$o3 = (int)scalar($up, "SELECT Id FROM tbl_orders WHERE OrderNo='T003'");
$up->prepare("INSERT INTO tbl_order_payment (shop_code,order_id,order_no,method,amount,balance_used,change_amount,status,paid_at)
 VALUES ('SH-M3',:o1,'T001','现金',10,0,40,'success','2026-11-07 10:00:00'),
        ('SH-M3',:o3,'T003','扫码支付',30,0,0,'success','2026-11-07 12:00:00')")
    ->execute([':o1' => $o1, ':o3' => $o3]);
$up->prepare("INSERT INTO tbl_member_logs (member_id,type,title,amount,pay_method,status)
 VALUES (:m1,'储值','历史充值',50,'现金','已完成')")->execute([':m1' => $m1]);

$cardsBefore = array_map('intval', $up->query('SELECT card_count FROM tbl_members ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
$upgradeOk = true;
try {
    runFile($up, UPGRADE_DB, $root . '/db/migrations/' . M3_MIGRATION);
} catch (Throwable $e) {
    $upgradeOk = false;
    echo 'upgrade error: ' . $e->getMessage() . "\n";
}
check('旧库增量迁移成功', $upgradeOk);
check('旧库升级后 TenderedAmount 存在', hasColumn($up, UPGRADE_DB, 'tbl_orders', 'TenderedAmount'));
check('旧库升级后 tendered_amount 存在', hasColumn($up, UPGRADE_DB, 'tbl_order_payment', 'tendered_amount'));
check('旧库升级后幂等唯一键存在', hasIndex($up, UPGRADE_DB, 'tbl_member_logs', 'uk_member_client_action'));

check('历史分笔收款实付回填 amount+change',
    (float)scalar($up, "SELECT tendered_amount FROM tbl_order_payment WHERE order_id=:o1", [':o1' => $o1]) === 50.0);
check('历史订单实付回填（流水优先）',
    (float)scalar($up, "SELECT TenderedAmount FROM tbl_orders WHERE OrderNo='T001'") === 50.0);
check('历史订单实付回填（订单实收+找零兜底）',
    (float)scalar($up, "SELECT TenderedAmount FROM tbl_orders WHERE OrderNo='T002'") === 25.0);
check('历史订单实付回填（仅扫码流水）',
    (float)scalar($up, "SELECT TenderedAmount FROM tbl_orders WHERE OrderNo='T003'") === 30.0);

check('系统新人券已删除',
    (int)scalar($up, "SELECT COUNT(*) FROM tbl_member_coupons WHERE source='新人' AND title='新人券' AND amount=10.00 AND min_consume=0.00") === 0);
check('手动创建的「新人券」保留',
    (int)scalar($up, "SELECT COUNT(*) FROM tbl_member_coupons WHERE source='手动' AND title='新人券'") === 1);
check('生日券保留',
    (int)scalar($up, "SELECT COUNT(*) FROM tbl_member_coupons WHERE source='生日'") === 3);
check('条件不匹配的新人来源券保留（无法可靠判定）',
    (int)scalar($up, "SELECT COUNT(*) FROM tbl_member_coupons WHERE source IN ('新人','扫码领券')") === 2);
check('已使用/已过期系统新人券同样删除',
    (int)scalar($up, "SELECT COUNT(*) FROM tbl_member_coupons WHERE source='新人' AND title='新人券' AND amount=10.00 AND min_consume=0.00") === 0);
check('card_count 按仍有效券重算（有效种子删除后减 1）',
    (int)scalar($up, 'SELECT card_count FROM tbl_members WHERE id=:i', [':i' => $m1]) === 1);
check('已用种子券 + 有效生日券：card_count 仍为 1（不重复扣减）',
    (int)scalar($up, 'SELECT card_count FROM tbl_members WHERE id=:i', [':i' => $m4]) === 1);
check('已过期种子券不影响当前有效计数',
    (int)scalar($up, 'SELECT card_count FROM tbl_members WHERE id=:i', [':i' => $m5]) === 1);
check('有效生日券不受影响', (int)scalar($up, 'SELECT card_count FROM tbl_members WHERE id=:i', [':i' => $m2]) === 1);
check('自建/条件不匹配券仍计入有效卡券数',
    (int)scalar($up, 'SELECT card_count FROM tbl_members WHERE id=:i', [':i' => $m3]) === 2);
check('无种子券会员的 card_count 不被改动',
    (int)scalar($up, 'SELECT card_count FROM tbl_members WHERE id=:i', [':i' => $m6]) === 5);
$cardsAfterMigrate = array_map('intval', $up->query('SELECT card_count FROM tbl_members ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
check('card_count 迁移前后对照',
    true, 'before=' . json_encode($cardsBefore) . ' after=' . json_encode($cardsAfterMigrate)
    . ' active=' . json_encode(array_map('intval', $up->query(
        "SELECT COUNT(*) FROM tbl_member_coupons WHERE status='待用' GROUP BY member_id ORDER BY member_id")
        ->fetchAll(PDO::FETCH_COLUMN))));

$beforeUp = [
    'coupons' => (int)scalar($up, 'SELECT COUNT(*) FROM tbl_member_coupons'),
    'logs' => (int)scalar($up, 'SELECT COUNT(*) FROM tbl_member_logs'),
    'tendered' => (string)scalar($up, "SELECT TenderedAmount FROM tbl_orders WHERE OrderNo='T001'"),
    'cards' => array_map('intval', $up->query('SELECT card_count FROM tbl_members ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)),
];
$rerunUpOk = true;
try {
    runFile($up, UPGRADE_DB, $root . '/db/migrations/' . M3_MIGRATION);
} catch (Throwable $e) {
    $rerunUpOk = false;
    echo 'upgrade rerun error: ' . $e->getMessage() . "\n";
}
check('旧库重复迁移不报错', $rerunUpOk);
$cardsAfter = array_map('intval', $up->query('SELECT card_count FROM tbl_members ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
check('旧库重复迁移不改数据', (int)scalar($up, 'SELECT COUNT(*) FROM tbl_member_coupons') === $beforeUp['coupons']
    && (int)scalar($up, 'SELECT COUNT(*) FROM tbl_member_logs') === $beforeUp['logs']
    && (string)scalar($up, "SELECT TenderedAmount FROM tbl_orders WHERE OrderNo='T001'") === $beforeUp['tendered']
    && $cardsAfter === $beforeUp['cards']);

// ---------- D. 新旧结构一致 ----------
foreach (['tbl_orders', 'tbl_order_payment', 'tbl_member_logs', 'tbl_member_coupons'] as $table) {
    $a = structure($fresh, FRESH_DB, $table);
    $b = structure($up, UPGRADE_DB, $table);
    check("新旧结构一致 {$table}", $a === $b,
        'fresh=' . json_encode($a) . ' upgrade=' . json_encode($b));
}

// ---------- E. 唯一键防重 ----------
$dupRejected = false;
try {
    $up->prepare("INSERT INTO tbl_member_logs (member_id,type,title,client_action_id) VALUES (:m,'储值','重复','SAME-1')")
        ->execute([':m' => $m1]);
    $up->prepare("INSERT INTO tbl_member_logs (member_id,type,title,client_action_id) VALUES (:m,'储值','重复','SAME-1')")
        ->execute([':m' => $m1]);
} catch (Throwable $e) {
    $dupRejected = true;
}
check('数据库唯一键拒绝同会员同 clientActionId', $dupRejected);
$nullOk = true;
try {
    $up->prepare("INSERT INTO tbl_member_logs (member_id,type,title) VALUES (:m,'消费','A')")->execute([':m' => $m1]);
    $up->prepare("INSERT INTO tbl_member_logs (member_id,type,title) VALUES (:m,'消费','B')")->execute([':m' => $m1]);
} catch (Throwable $e) {
    $nullOk = false;
}
check('非充值流水 client_action_id=NULL 可多条共存', $nullOk);

echo "\n" . ($fails === 0 ? 'ALL CHECKS PASSED' : "FAILED: {$fails}") . "\n";
exit($fails === 0 ? 0 : 1);
