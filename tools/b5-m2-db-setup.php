<?php

declare(strict_types=1);

/**
 * B5 M2 数据库迁移验证（隔离库，不触碰业务库）。
 *
 * 用法：
 *   M1_TEST_USER=wsluser M1_TEST_PASS=wsluser php tools/b5-m2-db-setup.php
 *
 * 覆盖：
 *   A. 空库执行 db/schema.sql + M1/M2 全部迁移
 *   B. 重复执行 M2 迁移（幂等，不重复建列/索引/约束）
 *   C. 模拟 M2 之前的旧库：删除 M2 列/索引/表，写入历史脏数据后增量迁移
 *      - 人数 0/NULL 归一化
 *      - 空区域/空桌号归一化
 *      - 同区域重复桌号保留数据并建立唯一键
 *      - 预约 start_at/end_at 回填、已退预约 release_reason 回填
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

const FRESH_DB = 'cashreg_b5_m2_fresh';
const UPGRADE_DB = 'cashreg_b5_m2_upgrade';
$MIGRATIONS = [
    '20261106_01_m1_categories_roles.sql',
    '20261106_02_m1_role_scope.sql',
    '20261106_03_m1_role_shops_guard.sql',
    '20261106_04_m2_tables_reservations.sql',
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

function hasCheck(PDO $pdo, string $db, string $table, string $name): bool
{
    return (int)scalar($pdo,
        'SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
          WHERE CONSTRAINT_SCHEMA=:d AND TABLE_NAME=:t AND CONSTRAINT_NAME=:n AND CONSTRAINT_TYPE=\'CHECK\'',
        [':d' => $db, ':t' => $table, ':n' => $name]) > 0;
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

function dropCheckIfExists(PDO $pdo, string $db, string $table, string $name): void
{
    if (!hasCheck($pdo, $db, $table, $name)) return;
    $pdo->exec("ALTER TABLE `{$db}`.`{$table}` DROP CHECK `{$name}`");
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
check('M1/M2 迁移文件齐全', $missing === [], implode(', ', $missing));

// ---------- A. 空库 ----------
dropCreate($base, FRESH_DB);
$fresh = pdoBase($dsnBase, $user, $pass);
runFile($fresh, FRESH_DB, $schemaFile);
foreach ($MIGRATIONS as $mf) runFile($fresh, FRESH_DB, $root . '/db/migrations/' . $mf);
check('空库建表 + 全部迁移成功', true);

check('tbl_table_areas 存在',
    (int)scalar($fresh, 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=:d AND TABLE_NAME=:t',
        [':d' => FRESH_DB, ':t' => 'tbl_table_areas']) === 1);
check('tbl_tables.ReservationId 存在', hasColumn($fresh, FRESH_DB, 'tbl_tables', 'ReservationId'));
check('tbl_tables 同区域桌号唯一索引存在', hasIndex($fresh, FRESH_DB, 'tbl_tables', 'uk_shop_area_table_no'));
check('tbl_tables 人数 CHECK 存在', hasCheck($fresh, FRESH_DB, 'tbl_tables', 'chk_tables_people_range'));
check('tbl_tables 桌号/区域 CHECK 存在', hasCheck($fresh, FRESH_DB, 'tbl_tables', 'chk_tables_identity'));
foreach (['start_at', 'end_at', 'release_reason', 'released_at', 'order_id'] as $c) {
    check("tbl_reservations.{$c} 存在", hasColumn($fresh, FRESH_DB, 'tbl_reservations', $c));
}
check('tbl_orders.ReservationId 存在', hasColumn($fresh, FRESH_DB, 'tbl_orders', 'ReservationId'));
check('tbl_orders.ReservationDeposit 存在', hasColumn($fresh, FRESH_DB, 'tbl_orders', 'ReservationDeposit'));

// ---------- B. 重复迁移 ----------
$before = [
    'areas' => (int)scalar($fresh, 'SELECT COUNT(*) FROM tbl_table_areas'),
    'resv' => (int)scalar($fresh, 'SELECT COUNT(*) FROM tbl_reservations'),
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
        WHERE TABLE_SCHEMA=:d AND TABLE_NAME='tbl_tables' AND INDEX_NAME='uk_shop_area_table_no'",
        [':d' => FRESH_DB]) === 1);
check('重复迁移不改变业务数据',
    (int)scalar($fresh, 'SELECT COUNT(*) FROM tbl_table_areas') === $before['areas']
    && (int)scalar($fresh, 'SELECT COUNT(*) FROM tbl_reservations') === $before['resv']);

// ---------- C. 旧库升级 ----------
dropCreate($base, UPGRADE_DB);
$up = pdoBase($dsnBase, $user, $pass);
runFile($up, UPGRADE_DB, $schemaFile);

// 还原成 M2 之前的形态
dropCheckIfExists($up, UPGRADE_DB, 'tbl_tables', 'chk_tables_people_range');
dropCheckIfExists($up, UPGRADE_DB, 'tbl_tables', 'chk_tables_identity');
dropIndexIfExists($up, UPGRADE_DB, 'tbl_tables', 'uk_shop_area_table_no');
dropIndexIfExists($up, UPGRADE_DB, 'tbl_tables', 'idx_shop_reservation');
dropColumnIfExists($up, UPGRADE_DB, 'tbl_tables', 'ReservationId');
$up->exec("ALTER TABLE `tbl_tables`
  MODIFY COLUMN `TableNo` varchar(100) DEFAULT NULL,
  MODIFY COLUMN `Area` varchar(100) DEFAULT NULL,
  MODIFY COLUMN `People` tinyint DEFAULT '0'");
dropIndexIfExists($up, UPGRADE_DB, 'tbl_reservations', 'idx_shop_status_end');
dropIndexIfExists($up, UPGRADE_DB, 'tbl_reservations', 'idx_shop_table_start');
foreach (['start_at', 'end_at', 'release_reason', 'released_at', 'order_id'] as $c) {
    dropColumnIfExists($up, UPGRADE_DB, 'tbl_reservations', $c);
}
dropIndexIfExists($up, UPGRADE_DB, 'tbl_orders', 'idx_shop_reservation');
dropColumnIfExists($up, UPGRADE_DB, 'tbl_orders', 'ReservationDeposit');
dropColumnIfExists($up, UPGRADE_DB, 'tbl_orders', 'ReservationId');
$up->exec('DROP TABLE IF EXISTS `tbl_table_areas`');

// 历史脏数据：空区域/空桌号/人数 0 与 100/同区域重复桌号
$up->exec("INSERT INTO tbl_tables (shop_code,TableNo,Area,People,TableType,Bookable,Enabled,Status)
 VALUES ('SH-M2','A01','大厅',0,'方桌',1,1,'空闲'),
        ('SH-M2','A01','大厅',100,'方桌',1,1,'空闲'),
        ('SH-M2','',NULL,0,'方桌',1,1,'空闲'),
        ('SH-M2','B02','包间',8,'圆桌',1,1,'空闲')");
$up->exec("INSERT INTO tbl_reservations
 (shop_code,deposit_no,customer_name,phone,table_id,table_no,area,guest_count,book_date,book_time,meal,deposit_amount,status,canceled_at)
 VALUES
 ('SH-M2','D1','张三','13800000001',1,'A01','大厅',4,'2026-11-07','18:30','晚餐',100.00,'待核销',NULL),
 ('SH-M2','D2','李四','13800000002',1,'A01','大厅',2,'2026-11-06','bad','晚餐',0.00,'已退','2026-11-06 20:00:00'),
 ('SH-M2','D3','王五','13800000003',1,'A01','大厅',2,'2026-11-06','','午餐',0.00,'已核销',NULL)");

$upgradeOk = true;
try {
    runFile($up, UPGRADE_DB, $root . '/db/migrations/20261106_04_m2_tables_reservations.sql');
} catch (Throwable $e) {
    $upgradeOk = false;
    echo 'upgrade error: ' . $e->getMessage() . "\n";
}
check('旧库增量迁移成功', $upgradeOk);
check('旧库升级后同区域桌号唯一索引存在', hasIndex($up, UPGRADE_DB, 'tbl_tables', 'uk_shop_area_table_no'));
check('旧库升级后人数 CHECK 存在', hasCheck($up, UPGRADE_DB, 'tbl_tables', 'chk_tables_people_range'));

$people = $up->query('SELECT People FROM tbl_tables WHERE shop_code=\'SH-M2\'')->fetchAll(PDO::FETCH_COLUMN);
check('历史人数归一化到 1-99', count($people) > 0 && count(array_filter($people, static fn($p) => (int)$p >= 1 && (int)$p <= 99)) === count($people), implode(',', $people));
check('空区域归一化为未分区',
    (int)scalar($up, "SELECT COUNT(*) FROM tbl_tables WHERE shop_code='SH-M2' AND Area='未分区'") >= 1);
check('空桌号已补齐', (int)scalar($up, "SELECT COUNT(*) FROM tbl_tables WHERE shop_code='SH-M2' AND TableNo=''") === 0);
check('重复桌号保留且已去重',
    (int)scalar($up, "SELECT COUNT(*) FROM tbl_tables WHERE shop_code='SH-M2'") === 4
    && (int)scalar($up, "SELECT COUNT(DISTINCT CONCAT(Area,'|',TableNo)) FROM tbl_tables WHERE shop_code='SH-M2'") === 4);
check('区域表回填（含未分区）',
    (int)scalar($up, "SELECT COUNT(*) FROM tbl_table_areas WHERE shop_code='SH-M2'") >= 2);

$back = $up->query("SELECT deposit_no,start_at,end_at,release_reason,released_at FROM tbl_reservations WHERE shop_code='SH-M2' ORDER BY deposit_no")->fetchAll();
check('历史预约 start_at/end_at 已回填', count($back) === 3 && count(array_filter($back, static fn($r) => $r['start_at'] !== null && $r['end_at'] !== null)) === 3);
$d2 = null;
foreach ($back as $r) if ($r['deposit_no'] === 'D2') $d2 = $r;
check('已退预约 release_reason/released_at 回填',
    $d2 && $d2['release_reason'] !== '' && $d2['released_at'] !== null);

$dupRejected = false;
try {
    $up->exec("INSERT INTO tbl_tables (shop_code,TableNo,Area,People,TableType,Bookable,Enabled,Status)
      VALUES ('SH-M2','A01','大厅',4,'方桌',1,1,'空闲')");
} catch (Throwable $e) {
    $dupRejected = true;
}
check('数据库唯一键拒绝重复桌号', $dupRejected);

$beforeUp = [
    'tables' => (int)scalar($up, "SELECT COUNT(*) FROM tbl_tables WHERE shop_code='SH-M2'"),
    'resv' => (int)scalar($up, "SELECT COUNT(*) FROM tbl_reservations WHERE shop_code='SH-M2'"),
];
$rerunUpOk = true;
try {
    runFile($up, UPGRADE_DB, $root . '/db/migrations/20261106_04_m2_tables_reservations.sql');
} catch (Throwable $e) {
    $rerunUpOk = false;
    echo 'upgrade rerun error: ' . $e->getMessage() . "\n";
}
check('旧库重复迁移不报错', $rerunUpOk);
check('旧库重复迁移不改数据',
    (int)scalar($up, "SELECT COUNT(*) FROM tbl_tables WHERE shop_code='SH-M2'") === $beforeUp['tables']
    && (int)scalar($up, "SELECT COUNT(*) FROM tbl_reservations WHERE shop_code='SH-M2'") === $beforeUp['resv']);

// ---------- D. 新旧结构一致 ----------
foreach (['tbl_table_areas', 'tbl_tables', 'tbl_reservations', 'tbl_orders'] as $table) {
    $a = structure($fresh, FRESH_DB, $table);
    $b = structure($up, UPGRADE_DB, $table);
    check("新旧结构一致 {$table}", $a === $b,
        'fresh=' . json_encode($a) . ' upgrade=' . json_encode($b));
}

// ---------- E. 事务回滚 ----------
$up->beginTransaction();
$n0 = (int)scalar($up, "SELECT COUNT(*) FROM tbl_tables WHERE shop_code='SH-M2'");
try {
    $up->exec("INSERT INTO tbl_tables (shop_code,TableNo,Area,People,TableType,Bookable,Enabled,Status)
      VALUES ('SH-M2','ROLLBACK','大厅',4,'方桌',1,1,'空闲')");
    $up->exec("INSERT INTO tbl_tables (shop_code,TableNo,Area,People,TableType,Bookable,Enabled,Status)
      VALUES ('SH-M2','ROLLBACK','大厅',4,'方桌',1,1,'空闲')");
} catch (Throwable $e) {
    // 期望唯一键冲突
}
$up->rollBack();
check('事务回滚后无残留',
    (int)scalar($up, "SELECT COUNT(*) FROM tbl_tables WHERE shop_code='SH-M2'") === $n0);

echo "\n" . ($fails === 0 ? 'ALL CHECKS PASSED' : "FAILED: {$fails}") . "\n";
exit($fails === 0 ? 0 : 1);
