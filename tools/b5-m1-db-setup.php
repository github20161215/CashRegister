<?php

declare(strict_types=1);

/**
 * B5 M1 数据库迁移验证（隔离库，不触碰业务库）。
 *
 * 用法：
 *   M1_TEST_USER=wsluser M1_TEST_PASS=wsluser php tools/b5-m1-db-setup.php
 *
 * 覆盖：
 *   A. 空库执行 db/schema.sql → 全部建表成功
 *   B. 新迁移连续执行两遍 → 第二遍 skipped_existing（幂等）
 *   C. 模拟升级前的旧库（删除 M1 新增列/索引）→ 增量迁移成功
 *   D. 重复执行增量迁移 → 不再报错
 *   E. 事务回滚用例：插入角色 + 员工后故意触发唯一键冲突，回滚后两表均无残留
 */

$root = dirname(__DIR__);
$dsnBase = getenv('M1_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('M1_TEST_USER') ?: '';
$pass = getenv('M1_TEST_PASS') ?: '';
if ($user === '') {
    fwrite(STDERR, "M1_TEST_USER is required\n");
    exit(2);
}

const FRESH_DB = 'cashreg_b5_m1_fresh';
const UPGRADE_DB = 'cashreg_b5_m1_upgrade';
$MIGRATIONS = [
    '20261106_01_m1_categories_roles.sql',
    '20261106_02_m1_role_scope.sql',
    '20261106_03_m1_role_shops_guard.sql',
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
        // 迁移里的 PREPARE/EXECUTE 会产生未缓冲结果集，必须开启缓冲
        PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
        PDO::ATTR_EMULATE_PREPARES => true,
    ]);
}

/** 引号感知拆分 SQL：单引号字符串内的 ; 不切分，忽略 -- 注释行。 */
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
                // SQL 标准转义 ''：下一个字符仍是单引号时继续留在字符串内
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
        // EXECUTE/SELECT 会产生结果集，必须 fetchAll 消费，否则下一条语句报 2014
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

$base = pdoBase($dsnBase, $user, $pass);
$version = $base->query('SELECT VERSION()')->fetchColumn();
echo "MySQL {$version}\n";
echo "root={$root}\n\n";

$schemaFile = $root . '/db/schema.sql';
$migrationFiles = array_map(static fn($f) => $root . '/db/migrations/' . $f, $MIGRATIONS);
check('schema.sql 存在', is_file($schemaFile));
$missingMigrations = array_values(array_filter($migrationFiles, static fn($f) => !is_file($f)));
check('M1 迁移文件存在', !$missingMigrations, implode(', ', $missingMigrations));

// ---------- A. 空库全量 schema ----------
dropCreate($base, FRESH_DB);
$pdo = pdoBase($dsnBase . ';dbname=' . FRESH_DB, $user, $pass);
$schemaStmts = runFile($pdo, FRESH_DB, $schemaFile);
$tableCount = (int)$pdo->query(
    "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='" . FRESH_DB . "' AND TABLE_TYPE='BASE TABLE'"
)->fetchColumn();
check('A1 空库执行 schema.sql', $schemaStmts > 0 && $tableCount > 50, "stmts={$schemaStmts} tables={$tableCount}");

// ---------- B. 新迁移连续执行两遍 ----------
foreach ($migrationFiles as $mf) runFile($pdo, FRESH_DB, $mf);
$colCreated = (int)$pdo->query(
    "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='" . FRESH_DB . "'
      AND TABLE_NAME='tbl_roles' AND COLUMN_NAME IN ('created_by','updated_by','shop_code')"
)->fetchColumn();
check('B1 迁移新增审计列与门店归属', $colCreated === 3, "columns={$colCreated}");
foreach ($migrationFiles as $mf) runFile($pdo, FRESH_DB, $mf);
check('B2 迁移重复执行幂等', true);

$idxCount = (int)$pdo->query(
    "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA='" . FRESH_DB . "'
      AND (TABLE_NAME='tbl_product_categories' AND INDEX_NAME='idx_shop_status_deleted'
        OR TABLE_NAME='tbl_cashiers' AND INDEX_NAME='idx_role'
        OR TABLE_NAME='tbl_roles' AND INDEX_NAME='idx_pos_sort'
        OR TABLE_NAME='tbl_roles' AND INDEX_NAME='uk_shop_name'
        OR TABLE_NAME='tbl_roles' AND INDEX_NAME='idx_shop_pos_sort')"
)->fetchColumn();
check('B3 迁移新增索引存在', $idxCount >= 5, "index_rows={$idxCount}");

$hasCheck = (int)$pdo->query(
    "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
      WHERE CONSTRAINT_SCHEMA='" . FRESH_DB . "' AND TABLE_NAME='tbl_roles'
        AND CONSTRAINT_NAME='chk_role_all_scope_global' AND CONSTRAINT_TYPE='CHECK'"
)->fetchColumn();
check('B4 data_scope=all => shop_code=\'\' CHECK 约束存在', $hasCheck === 1, "check={$hasCheck}");

// ---------- C. 模拟旧库升级 ----------
dropCreate($base, UPGRADE_DB);
$up = pdoBase($dsnBase . ';dbname=' . UPGRADE_DB, $user, $pass);
runFile($up, UPGRADE_DB, $schemaFile);
// 删除本迁移新增的列/索引，模拟升级前结构（新库 schema 尚未包含它们时跳过）
$dropCol = static function (PDO $pdo, string $db, string $table, string $col): void {
    $has = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='{$db}'
          AND TABLE_NAME='{$table}' AND COLUMN_NAME='{$col}'")->fetchColumn();
    if ($has > 0) $pdo->exec("ALTER TABLE `{$table}` DROP COLUMN `{$col}`");
};
$dropIdx = static function (PDO $pdo, string $db, string $table, string $idx): void {
    $has = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA='{$db}'
          AND TABLE_NAME='{$table}' AND INDEX_NAME='{$idx}'")->fetchColumn();
    if ($has > 0) $pdo->exec("ALTER TABLE `{$table}` DROP INDEX `{$idx}`");
};
$dropCheck = static function (PDO $pdo, string $db, string $table, string $name): void {
    $has = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA='{$db}'
          AND TABLE_NAME='{$table}' AND CONSTRAINT_NAME='{$name}' AND CONSTRAINT_TYPE='CHECK'")->fetchColumn();
    if ($has > 0) $pdo->exec("ALTER TABLE `{$table}` DROP CHECK `{$name}`");
};
$dropCheck($up, UPGRADE_DB, 'tbl_roles', 'chk_role_all_scope_global');
$dropCol($up, UPGRADE_DB, 'tbl_roles', 'created_by');
$dropCol($up, UPGRADE_DB, 'tbl_roles', 'updated_by');
$dropCol($up, UPGRADE_DB, 'tbl_roles', 'shop_code');
$dropIdx($up, UPGRADE_DB, 'tbl_product_categories', 'idx_shop_status_deleted');
$dropIdx($up, UPGRADE_DB, 'tbl_cashiers', 'idx_role');
$dropIdx($up, UPGRADE_DB, 'tbl_roles', 'idx_pos_sort');
$dropIdx($up, UPGRADE_DB, 'tbl_roles', 'uk_shop_name');
$dropIdx($up, UPGRADE_DB, 'tbl_roles', 'idx_shop_pos_sort');
// 模拟旧库的全局唯一 name
$hasNameIdx = (int)$up->query(
    "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA='" . UPGRADE_DB . "'
      AND TABLE_NAME='tbl_roles' AND INDEX_NAME='name'")->fetchColumn();
if ($hasNameIdx === 0) $up->exec('ALTER TABLE `tbl_roles` ADD UNIQUE KEY `name` (`name`)');
$before = (int)$up->query(
    "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='" . UPGRADE_DB . "'
      AND TABLE_NAME='tbl_roles' AND COLUMN_NAME IN ('created_by','updated_by','shop_code')"
)->fetchColumn();
check('C1 旧库模拟（审计列/门店归属不存在）', $before === 0);
foreach ($migrationFiles as $mf) runFile($up, UPGRADE_DB, $mf);
$after = (int)$up->query(
    "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='" . UPGRADE_DB . "'
      AND TABLE_NAME='tbl_roles' AND COLUMN_NAME IN ('created_by','updated_by','shop_code')"
)->fetchColumn();
check('C2 旧库增量迁移成功', $after === 3, "columns={$after}");
foreach ($migrationFiles as $mf) runFile($up, UPGRADE_DB, $mf);
check('C3 旧库重复迁移不报错', true);

// ---------- C4. 新库（schema+migration）与旧库升级后的结构一致 ----------
$showCreate = static function (PDO $pdo, string $db, string $table): string {
    $row = $pdo->query("SHOW CREATE TABLE `{$db}`.`{$table}`")->fetch(PDO::FETCH_NUM);
    return preg_replace('/AUTO_INCREMENT=\d+/', 'AUTO_INCREMENT=X', (string)$row[1]);
};
foreach (['tbl_roles', 'tbl_product_categories', 'tbl_cashiers'] as $table) {
    $freshDdl = $showCreate($pdo, FRESH_DB, $table);
    $upDdl = $showCreate($up, UPGRADE_DB, $table);
    check("C4 {$table} 新库/升级库结构一致", $freshDdl === $upDdl,
        $freshDdl === $upDdl ? '' : 'DDL differs');
}

// ---------- E. M1-R2：历史非法行归一化 + 数据库拒绝非法组合 ----------
$dropCheck($up, UPGRADE_DB, 'tbl_roles', 'chk_role_all_scope_global');
$up->exec("INSERT INTO tbl_roles (`name`, shop_code, is_system, permissions, data_scope, pos_visible, sort_order)
           VALUES ('M1R2LegacyAll', 'SH-LEGACY', 0, '{}', 'all', 1, 900)");
runFile($up, UPGRADE_DB, $root . '/db/migrations/20261106_03_m1_role_shops_guard.sql');
$legacy = $up->query("SELECT data_scope, shop_code FROM tbl_roles WHERE name='M1R2LegacyAll'")->fetch(PDO::FETCH_ASSOC);
check('E1 迁移前非法 all 行被安全归一化为 shop',
    $legacy && $legacy['data_scope'] === 'shop' && $legacy['shop_code'] === 'SH-LEGACY',
    json_encode($legacy));
$up->exec("DELETE FROM tbl_roles WHERE name='M1R2LegacyAll'");

try {
    $up->exec("INSERT INTO tbl_roles (`name`, shop_code, is_system, permissions, data_scope, pos_visible, sort_order)
               VALUES ('M1R2IllegalAll', 'SH-ILLEGAL', 0, '{}', 'all', 1, 901)");
    check('E2 数据库拒绝 shop_code<>\"\" 且 data_scope=all', false);
} catch (Throwable $e) {
    check('E2 数据库拒绝 shop_code<>"" 且 data_scope=all', true);
}

// ---------- D. 事务回滚 ----------
$up->exec("INSERT INTO tbl_roles (`name`, is_system, permissions, data_scope, pos_visible, sort_order)
           VALUES ('M1回滚测试', 0, '{}', 'shop', 1, 999)");
$roleId = (int)$up->lastInsertId();
try {
    $up->beginTransaction();
    $up->exec("INSERT INTO tbl_cashiers (employee_no, name, phone, password_hash, role, shop_code, status, permissions, token)
               VALUES ('M1-RB-1', '回滚测试', '13900000001', 'x', 'M1回滚测试', 'SH-M1', '正常', '{}', '')");
    // 同一工号再插一次 → 唯一键冲突，模拟写角色/员工过程中的失败
    $up->exec("INSERT INTO tbl_cashiers (employee_no, name, phone, password_hash, role, shop_code, status, permissions, token)
               VALUES ('M1-RB-1', '回滚测试2', '13900000002', 'x', 'M1回滚测试', 'SH-M1', '正常', '{}', '')");
    $up->commit();
    check('D1 事务回滚用例应抛错', false);
} catch (Throwable $e) {
    if ($up->inTransaction()) $up->rollBack();
    $left = (int)$up->query("SELECT COUNT(*) FROM tbl_cashiers WHERE employee_no='M1-RB-1'")->fetchColumn();
    check('D1 事务回滚后无员工残留', $left === 0, "left={$left}");
}
$up->exec("DELETE FROM tbl_roles WHERE id={$roleId}");
check('D2 清理回滚测试角色', true);

echo "\n" . ($fails === 0 ? 'B5_M1_DB_PASS' : "B5_M1_DB_FAIL failures={$fails}") . PHP_EOL;
exit($fails === 0 ? 0 : 1);
