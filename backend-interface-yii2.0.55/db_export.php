<?php
/**
 * 数据库结构快照导出工具（长期保留）
 *
 * 用 SHOW CREATE TABLE 导出完整结构（索引/外键/注释/字符集），不含业务数据，
 * 输出到 db/schema.sql，作为「新机器一键重建」的权威快照。
 *
 * 用法：
 *   php db_export.php schema              → 重新生成 db/schema.sql
 *   php db_export.php table tbl_a tbl_b   → 只打印指定表结构到 stdout
 *
 * 何时用：结构变更并验证无误后，重新生成快照，保持与库一致。
 */

// 可通过 DB_NAME 指定源库（迁移验证时用隔离库导出，避免触碰业务库）
$DB   = getenv('DB_NAME') ?: 'CashRegister';
$HOST = '127.0.0.1';
$PORT = 3306;
// 本地开发默认账号；其它环境请用 DB_USER / DB_PASS 环境变量覆盖
$USER = getenv('DB_USER') ?: 'wsluser';
$PASS = getenv('DB_PASS') ?: 'wsluser';

/** 项目根目录（backend-interface-yii2.0.55 的上一级） */
define('PROJECT_ROOT', dirname(__DIR__));

$pdo = new PDO("mysql:host=$HOST;port=$PORT;dbname=$DB;charset=utf8mb4", $USER, $PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$mode = $argv[1] ?? 'schema';

function allTables(PDO $pdo, string $DB): array {
    return $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = '$DB' AND TABLE_TYPE = 'BASE TABLE'
        ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN);
}

/** 导出单表结构（SHOW CREATE TABLE 原文，改为幂等形式） */
function createTableSql(PDO $pdo, string $t): string {
    $r = $pdo->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_ASSOC);
    $sql = $r['Create Table'] ?? array_values($r)[1];
    return preg_replace('/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', $sql) . ';';
}

if ($mode === 'schema') {
    $tables = allTables($pdo, $DB);
    $out  = "-- ==================================================================\n";
    $out .= "-- 立收富餐饮系统 全量结构快照（自动生成，勿手工编辑）\n";
    $out .= "-- 用途: 新机器 / 灾难恢复时一键重建全部表结构\n";
    $out .= "-- 生成: php backend-interface-yii2.0.55/db_export.php schema（源库 " . $DB . "，MySQL 8.0）\n";
    $out .= "-- 执行: mysql -u<user> -p " . $DB . " < db/schema.sql\n";
    $out .= "-- 注意: 本文件只含结构，不含任何业务数据；全部语句幂等，可重复执行\n";
    $out .= "-- ==================================================================\n\n";
    $out .= "SET NAMES utf8mb4;\n";
    $out .= "SET FOREIGN_KEY_CHECKS = 0;\n\n";
    foreach ($tables as $t) {
        $out .= "-- ---------------------------- $t ----------------------------\n";
        $out .= createTableSql($pdo, $t) . "\n\n";
    }
    $out .= "SET FOREIGN_KEY_CHECKS = 1;\n";
    @mkdir(PROJECT_ROOT . '/db', 0777, true);
    $path = PROJECT_ROOT . '/db/schema.sql';
    file_put_contents($path, $out);
    echo "已写出 $path\n";
    echo "表数量: " . count($tables) . "\n";
    echo "字节数: " . strlen($out) . "\n";
} elseif ($mode === 'table') {
    foreach (array_slice($argv, 2) as $t) {
        echo "-- ===== $t =====\n";
        echo createTableSql($pdo, $t) . "\n\n";
    }
} else {
    fwrite(STDERR, "未知模式: $mode（可用: schema | table <表名...>）\n");
    exit(1);
}
