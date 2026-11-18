<?php

declare(strict_types=1);

/**
 * B5 M4 数据库迁移验证（隔离库，不触碰业务库）。
 *
 * 用法：
 *   M1_TEST_USER=wsluser M1_TEST_PASS=wsluser php tools/b5-m4-db-setup.php
 *
 * 覆盖：
 *   A. 空库执行 db/schema.sql + M1/M2/M3/M4 全部迁移
 *   B. 重复执行 M4 迁移（幂等）
 *   C. 模拟 M4 之前的旧库：删除 M4 表/列/索引后写入旧数据再增量迁移
 *      - tbl_stalls 空编号允许多个、同店非空编号去重
 *      - stall_printer_map 从 tbl_stalls.printer_id 回填
 *      - tbl_print_tasks 新列/状态宽度/幂等键
 *   D. 新旧库结构一致
 */

$root = dirname(__DIR__);
$dsnBase = getenv('M1_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('M1_TEST_USER') ?: '';
$pass = getenv('M1_TEST_PASS') ?: '';
if ($user === '') {
    fwrite(STDERR, "M1_TEST_USER is required\n");
    exit(2);
}

const FRESH_DB = 'cashreg_b5_m4_fresh';
const UPGRADE_DB = 'cashreg_b5_m4_upgrade';
const M4_MIGRATION = '20261107_02_m4_stall_print_kds.sql';
$MIGRATIONS = [
    '20261106_01_m1_categories_roles.sql',
    '20261106_02_m1_role_scope.sql',
    '20261106_03_m1_role_shops_guard.sql',
    '20261106_04_m2_tables_reservations.sql',
    '20261107_01_m3_payment_recharge_coupon.sql',
    M4_MIGRATION,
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

function runFile(PDO $pdo, string $db, string $file): void
{
    $pdo->exec("USE `{$db}`");
    foreach (splitSql(file_get_contents($file)) as $stmt) {
        if (preg_match('/^(SELECT|EXECUTE|SHOW|DESCRIBE)\b/i', ltrim($stmt))) {
            $st = $pdo->query($stmt);
            if ($st) $st->fetchAll();
        } else {
            $pdo->exec($stmt);
        }
    }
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

function row(PDO $pdo, string $sql, array $params = []): ?array
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r === false ? null : $r;
}

function rows(PDO $pdo, string $sql, array $params = []): array
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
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

function hasTable(PDO $pdo, string $db, string $table): bool
{
    return (int)scalar($pdo,
        'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=:d AND TABLE_NAME=:t',
        [':d' => $db, ':t' => $table]) === 1;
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

function structure(PDO $pdo, string $db, string $table): array
{
    $cols = [];
    $st = $pdo->prepare(
        'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
           FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=:d AND TABLE_NAME=:t
          ORDER BY ORDINAL_POSITION');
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
          ORDER BY INDEX_NAME, SEQ_IN_INDEX');
    $st->execute([':d' => $db, ':t' => $table]);
    foreach ($st->fetchAll() as $r) {
        $idx[(string)$r['INDEX_NAME']][] = (string)$r['COLUMN_NAME'] . ':' . (string)$r['NON_UNIQUE'];
    }
    ksort($idx);
    return ['columns' => $cols, 'indexes' => $idx];
}

$base = pdoBase($dsnBase, $user, $pass);
echo 'MySQL ' . $base->query('SELECT VERSION()')->fetchColumn() . "\n\n";

check('schema.sql 存在', is_file($root . '/db/schema.sql'));
$missing = array_values(array_filter(
    array_map(static fn($f) => $root . '/db/migrations/' . $f, $MIGRATIONS),
    static fn($f) => !is_file($f)
));
check('M1-M4 迁移文件齐全', $missing === [], implode(', ', $missing));

// ---------- A. 空库 ----------
dropCreate($base, FRESH_DB);
$fresh = pdoBase($dsnBase, $user, $pass);
runFile($fresh, FRESH_DB, $root . '/db/schema.sql');
foreach ($MIGRATIONS as $mf) runFile($fresh, FRESH_DB, $root . '/db/migrations/' . $mf);
check('空库建表 + 全部迁移成功', true);

foreach (['stall_printer_map', 'kds_print_config', 'kds_stage_route', 'print_templates'] as $t) {
    check("{$t} 表存在", hasTable($fresh, FRESH_DB, $t));
}
foreach (['stage', 'stall_id', 'template_id', 'template_name', 'config_source', 'task_key'] as $c) {
    check("tbl_print_tasks.{$c} 存在", hasColumn($fresh, FRESH_DB, 'tbl_print_tasks', $c));
}
check('tbl_print_tasks 任务幂等唯一键存在', hasIndex($fresh, FRESH_DB, 'tbl_print_tasks', 'uk_shop_task_key'));
check('tbl_stalls 同店编号唯一键存在', hasIndex($fresh, FRESH_DB, 'tbl_stalls', 'uk_shop_code'));

// ---------- B. 重复迁移 ----------
$before = [
    'stalls' => (int)scalar($fresh, 'SELECT COUNT(*) FROM tbl_stalls'),
    'tasks' => (int)scalar($fresh, 'SELECT COUNT(*) FROM tbl_print_tasks'),
];
$rerunOk = true;
try {
    foreach ($MIGRATIONS as $mf) runFile($fresh, FRESH_DB, $root . '/db/migrations/' . $mf);
} catch (Throwable $e) {
    $rerunOk = false;
    echo 'rerun error: ' . $e->getMessage() . "\n";
}
check('重复执行全部迁移不报错', $rerunOk);
check('重复迁移不改变业务数据',
    (int)scalar($fresh, 'SELECT COUNT(*) FROM tbl_stalls') === $before['stalls']
    && (int)scalar($fresh, 'SELECT COUNT(*) FROM tbl_print_tasks') === $before['tasks']);

// ---------- C. 旧库升级 ----------
dropCreate($base, UPGRADE_DB);
$up = pdoBase($dsnBase, $user, $pass);
runFile($up, UPGRADE_DB, $root . '/db/schema.sql');

// 还原 M4 之前形态
foreach (['stall_printer_map', 'kds_print_config', 'kds_stage_route', 'print_templates'] as $t) {
    $up->exec("DROP TABLE IF EXISTS `{$t}`");
}
dropIndexIfExists($up, UPGRADE_DB, 'tbl_print_tasks', 'uk_shop_task_key');
dropIndexIfExists($up, UPGRADE_DB, 'tbl_print_tasks', 'idx_shop_stage');
foreach (['stage', 'stall_id', 'template_id', 'template_name', 'config_source', 'task_key'] as $c) {
    dropColumnIfExists($up, UPGRADE_DB, 'tbl_print_tasks', $c);
}
$up->exec("ALTER TABLE `tbl_print_tasks` MODIFY COLUMN `status` varchar(10) NOT NULL DEFAULT 'pending' COMMENT 'pending/claimed/done/failed/uncertain/expired'");
dropIndexIfExists($up, UPGRADE_DB, 'tbl_stalls', 'uk_shop_code');
$up->exec("ALTER TABLE `tbl_stalls` MODIFY COLUMN `code` varchar(20) NOT NULL DEFAULT '' COMMENT '档口编号'");
$up->exec("ALTER TABLE `tbl_stalls` ADD UNIQUE KEY `uk_code` (`code`)");

// 还原 M2 旧约束：People 1..99（撤单释放桌台会写 0，M4 迁移需放宽为 0..99）
$up->exec("ALTER TABLE `tbl_tables` DROP CHECK `chk_tables_people_range`");
$up->exec("ALTER TABLE `tbl_tables` ADD CONSTRAINT `chk_tables_people_range` CHECK (`People` BETWEEN 1 AND 99)");
$up->exec("INSERT INTO tbl_tables (shop_code,Area,TableNo,People,Status)
 VALUES ('SH-M4','A区','A01',4,'空闲')");
$oldZeroRejected = false;
try {
    $up->exec("UPDATE tbl_tables SET People=0 WHERE shop_code='SH-M4' AND TableNo='A01'");
} catch (Throwable $e) {
    $oldZeroRejected = true;
}
check('M2 旧库 People=0 被旧 CHECK 拒绝（问题复现）', $oldZeroRejected);

// 旧数据：打印机 / 档口绑定 / 旧打印任务
$up->exec("INSERT INTO tbl_printers (shop_code,name,type,connection,address,status,enabled,created_at,updated_at)
 VALUES ('SH-M4','后厨网口机','厨打机','网口','192.168.1.90:9100','在线',1,NOW(),NOW())");
$printerId = (int)$up->lastInsertId();
$up->exec("INSERT INTO tbl_stalls (shop_code,name,code,printer_id,status,auto_print,created_at,updated_at)
 VALUES ('SH-M4','热菜','',0,'营业中',1,NOW(),NOW()),
        ('SH-M4','主食','M1',0,'营业中',1,NOW(),NOW()),
        ('SH-M4','汤品','T1',0,'营业中',1,NOW(),NOW())");
// 模拟历史脏库（缺少全局 uk_code 的老变体）：多个空编号 + 同店重复编号
$up->exec("ALTER TABLE `tbl_stalls` DROP INDEX `uk_code`");
$up->exec("INSERT INTO tbl_stalls (shop_code,name,code,printer_id,status,auto_print,created_at,updated_at)
 VALUES ('SH-M4','凉菜','',0,'营业中',1,NOW(),NOW()),
        ('SH-M4','面点','M1',0,'营业中',1,NOW(),NOW())");

// P1-01 边界：20 位重复、同店多重复、跨店同编号、候选值与已有编号撞车
$code20 = str_repeat('X', 20);
$multiCode = 'MULTI-CODE';
$up->exec("INSERT INTO tbl_stalls (shop_code,name,code,printer_id,status,auto_print,created_at,updated_at)
 VALUES ('SH-CODE20','最早保留','{$code20}',0,'营业中',1,NOW(),NOW()),
        ('SH-CODE20','重复A','{$code20}',0,'营业中',1,NOW(),NOW()),
        ('SH-CODE20','重复B','{$code20}',0,'营业中',1,NOW(),NOW()),
        ('SH-CODE20B','外店最早','{$code20}',0,'营业中',1,NOW(),NOW()),
        ('SH-CODE20B','外店重复A','{$code20}',0,'营业中',1,NOW(),NOW()),
        ('SH-CODE20B','外店重复B','{$code20}',0,'营业中',1,NOW(),NOW()),
        ('SH-MULTI','多重复1','{$multiCode}',0,'营业中',1,NOW(),NOW()),
        ('SH-MULTI','多重复2','{$multiCode}',0,'营业中',1,NOW(),NOW()),
        ('SH-MULTI','多重复3','{$multiCode}',0,'营业中',1,NOW(),NOW()),
        ('SH-MULTI','多重复4','{$multiCode}',0,'营业中',1,NOW(),NOW())");
$multiIds = array_map('intval', array_column(rows($up,
    "SELECT id FROM tbl_stalls WHERE shop_code='SH-MULTI' ORDER BY id ASC"), 'id'));
$collisionId = $multiIds[1] ?? 0;
$collisionSuffix = '#DUP' . $collisionId;
$collisionCandidate = substr($multiCode, 0, max(0, 20 - strlen($collisionSuffix))) . $collisionSuffix;
$up->prepare("INSERT INTO tbl_stalls (shop_code,name,code,printer_id,status,auto_print,created_at,updated_at)
    VALUES ('SH-MULTI','候选撞车',:c,0,'营业中',1,NOW(),NOW())")
    ->execute([':c' => $collisionCandidate]);

$hotId = (int)scalar($up, "SELECT id FROM tbl_stalls WHERE name='热菜'");
$up->prepare('UPDATE tbl_stalls SET printer_id=:p WHERE id=:i')->execute([':p' => $printerId, ':i' => $hotId]);
$up->exec("INSERT INTO tbl_print_tasks (shop_code,doc_type,ref,event_id,target_key,ticket_type,status,created_at)
 VALUES ('SH-M4','make','OLD-1','ev_old','stall:1','make','done',NOW())");

$upgradeOk = true;
try {
    runFile($up, UPGRADE_DB, $root . '/db/migrations/' . M4_MIGRATION);
} catch (Throwable $e) {
    $upgradeOk = false;
    echo 'upgrade error: ' . $e->getMessage() . "\n";
}
check('旧库增量迁移成功', $upgradeOk);
$peopleClause = (string)scalar($up,
    'SELECT cc.CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS cc
       JOIN information_schema.TABLE_CONSTRAINTS tc
         ON tc.CONSTRAINT_SCHEMA=cc.CONSTRAINT_SCHEMA AND tc.CONSTRAINT_NAME=cc.CONSTRAINT_NAME
      WHERE cc.CONSTRAINT_SCHEMA=:d AND tc.TABLE_NAME=:t AND cc.CONSTRAINT_NAME=:c LIMIT 1',
    [':d' => UPGRADE_DB, ':t' => 'tbl_tables', ':c' => 'chk_tables_people_range']);
$zeroNowOk = true;
try {
    $up->exec("UPDATE tbl_tables SET People=0 WHERE shop_code='SH-M4' AND TableNo='A01'");
} catch (Throwable $e) {
    $zeroNowOk = false;
    echo 'people zero error: ' . $e->getMessage() . "\n";
}
check('旧库升级后桌台 People=0 可写（撤单释放桌台不再被 CHECK 阻断）',
    $zeroNowOk && stripos($peopleClause, '0') !== false, $peopleClause);
check('旧库升级后新表齐全',
    hasTable($up, UPGRADE_DB, 'stall_printer_map') && hasTable($up, UPGRADE_DB, 'kds_print_config')
    && hasTable($up, UPGRADE_DB, 'kds_stage_route') && hasTable($up, UPGRADE_DB, 'print_templates'));
check('旧库升级后打印任务列齐全',
    hasColumn($up, UPGRADE_DB, 'tbl_print_tasks', 'stage')
    && hasColumn($up, UPGRADE_DB, 'tbl_print_tasks', 'task_key'));
check('旧库升级后任务幂等键存在', hasIndex($up, UPGRADE_DB, 'tbl_print_tasks', 'uk_shop_task_key'));
check('旧库空编号档口允许并存',
    (int)scalar($up, "SELECT COUNT(*) FROM tbl_stalls WHERE shop_code='SH-M4' AND code IS NULL") === 2);
check('旧库同店重复编号已去重',
    (int)scalar($up, "SELECT COUNT(*) FROM tbl_stalls WHERE shop_code='SH-M4' AND code LIKE 'M1%'") === 2
    && (int)scalar($up, "SELECT COUNT(DISTINCT code) FROM tbl_stalls WHERE shop_code='SH-M4' AND code IS NOT NULL") === 3);

$rows20 = rows($up, "SELECT id,name,code,CHAR_LENGTH(code) len FROM tbl_stalls WHERE shop_code='SH-CODE20' ORDER BY id ASC");
$codes20 = array_column($rows20, 'code');
check('20 位重复编号去重且长度不超 20',
    count($rows20) === 3 && count(array_unique($codes20)) === 3
    && max(array_map('intval', array_column($rows20, 'len'))) <= 20,
    json_encode($rows20, JSON_UNESCAPED_UNICODE));
check('20 位重复编号保留最早一行原编号',
    (string)($rows20[0]['code'] ?? '') === $code20
    && (string)($rows20[1]['code'] ?? '') !== $code20
    && (string)($rows20[2]['code'] ?? '') !== $code20);
$rows20b = rows($up, "SELECT id,name,code,CHAR_LENGTH(code) len FROM tbl_stalls WHERE shop_code='SH-CODE20B' ORDER BY id ASC");
check('不同门店可保留相同 20 位编号',
    count($rows20b) === 3 && (string)($rows20b[0]['code'] ?? '') === $code20
    && count(array_unique(array_column($rows20b, 'code'))) === 3,
    json_encode($rows20b, JSON_UNESCAPED_UNICODE));

$rowsMulti = rows($up, "SELECT id,name,code,CHAR_LENGTH(code) len FROM tbl_stalls WHERE shop_code='SH-MULTI' ORDER BY id ASC");
$codesMulti = array_column($rowsMulti, 'code');
$suffix2 = '#DUP' . $collisionId . 'X2';
$expected2 = substr($multiCode, 0, max(0, 20 - strlen($suffix2))) . $suffix2;
$collidedRow = row($up, 'SELECT id,name,code FROM tbl_stalls WHERE id=:i', [':i' => $collisionId]);
check('同店多个重复编号全部去重且长度不超 20',
    count($rowsMulti) === 5 && count(array_unique($codesMulti)) === 5
    && max(array_map('intval', array_column($rowsMulti, 'len'))) <= 20
    && (string)($rowsMulti[0]['code'] ?? '') === $multiCode,
    json_encode($rowsMulti, JSON_UNESCAPED_UNICODE));
check('候选值撞车时选择下一稳定候选',
    $collidedRow && (string)$collidedRow['code'] === $expected2
    && (string)$collidedRow['code'] !== $collisionCandidate,
    json_encode(['collision_candidate' => $collisionCandidate, 'expected' => $expected2,
        'actual' => $collidedRow], JSON_UNESCAPED_UNICODE));
check('升级后同店档口编号唯一键存在', hasIndex($up, UPGRADE_DB, 'tbl_stalls', 'uk_shop_code'));
check('档口↔打印机映射已回填',
    (int)scalar($up, 'SELECT COUNT(*) FROM stall_printer_map WHERE stall_id=:s AND printer_id=:p',
        [':s' => $hotId, ':p' => $printerId]) === 1);
$dupCodeRejected = false;
try {
    $up->exec("INSERT INTO tbl_stalls (shop_code,name,code,status) VALUES ('SH-M4','重复编号','M1','营业中')");
} catch (Throwable $e) {
    $dupCodeRejected = true;
}
check('迁移后同店重复非空编号被唯一键拒绝', $dupCodeRejected);
$crossShopOk = true;
try {
    $up->exec("INSERT INTO tbl_stalls (shop_code,name,code,status) VALUES ('SH-M4B','其他门店','M1','营业中')");
} catch (Throwable $e) {
    $crossShopOk = false;
}
check('迁移后不同门店可复用同一编号', $crossShopOk);
$newEmptyOk = true;
try {
    $up->exec("INSERT INTO tbl_stalls (shop_code,name,code,status) VALUES ('SH-M4','第三空编号',NULL,'营业中')");
} catch (Throwable $e) {
    $newEmptyOk = false;
}
check('数据库允许同店多个 NULL 编号档口', $newEmptyOk);

$beforeUp = [
    'stalls' => (int)scalar($up, 'SELECT COUNT(*) FROM tbl_stalls'),
    'map' => (int)scalar($up, 'SELECT COUNT(*) FROM stall_printer_map'),
    'tasks' => (int)scalar($up, 'SELECT COUNT(*) FROM tbl_print_tasks'),
];
$codeSnapshot = rows($up, 'SELECT id, shop_code, code FROM tbl_stalls ORDER BY id ASC');
$rerunUpOk = true;
try {
    runFile($up, UPGRADE_DB, $root . '/db/migrations/' . M4_MIGRATION);
} catch (Throwable $e) {
    $rerunUpOk = false;
    echo 'upgrade rerun error: ' . $e->getMessage() . "\n";
}
check('旧库重复迁移不报错', $rerunUpOk);
check('旧库重复迁移不改变数据',
    (int)scalar($up, 'SELECT COUNT(*) FROM tbl_stalls') === $beforeUp['stalls']
    && (int)scalar($up, 'SELECT COUNT(*) FROM stall_printer_map') === $beforeUp['map']
    && (int)scalar($up, 'SELECT COUNT(*) FROM tbl_print_tasks') === $beforeUp['tasks']);
$codeSnapshot2 = rows($up, 'SELECT id, shop_code, code FROM tbl_stalls ORDER BY id ASC');
check('旧库重复迁移不再次改名', $codeSnapshot2 === $codeSnapshot,
    json_encode(['before' => $codeSnapshot, 'after' => $codeSnapshot2], JSON_UNESCAPED_UNICODE));

// ---------- D. 结构一致 ----------
foreach (['stall_printer_map', 'kds_print_config', 'kds_stage_route', 'print_templates',
             'tbl_stalls', 'tbl_print_tasks'] as $table) {
    $a = structure($fresh, FRESH_DB, $table);
    $b = structure($up, UPGRADE_DB, $table);
    check("新旧结构一致 {$table}", $a === $b,
        'fresh=' . json_encode($a) . ' upgrade=' . json_encode($b));
}

echo "\n" . ($fails === 0 ? 'ALL CHECKS PASSED' : "FAILED: {$fails}") . "\n";
if ($fails === 0) {
    $fresh = null;
    $up = null;
    $base->exec('DROP DATABASE IF EXISTS `' . FRESH_DB . '`');
    $base->exec('DROP DATABASE IF EXISTS `' . UPGRADE_DB . '`');
    echo "TEST_DB_DROPPED " . FRESH_DB . ' ' . UPGRADE_DB . "\n";
} else {
    echo 'TEST_DB_KEPT ' . FRESH_DB . ' ' . UPGRADE_DB . " (diagnostics)\n";
}
exit($fails === 0 ? 0 : 1);
