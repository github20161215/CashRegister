<?php
/**
 * M1 迁移隔离库验证脚本（P0 v1.3 rev.3 §3.6 / 契约 §11.3~§11.5 / tasks.md §39.3 A-1~A-2）
 *
 * 只操作两个临时库（cashreg_m1_pathA / cashreg_m1_pathB），不触碰任何业务库。
 *
 * 路径 A：空库 → 仅执行 squash 后 db/schema.sql
 * 路径 B：旧库基线（cashregister_accept_20261025_144618 结构 + tbl_print_tasks 数据）→ 3 迁移连续执行两遍
 * 验证：  四张打印相关表 SHOW CREATE TABLE 结构 diff 为空（A vs B）
 *         迁移第二遍全部 skipped_existing（无报错）
 *         回滚 → 与快照原始结构一致 → 再迁移 → 再次与 A 一致
 *         契约 §11.5 ②⑤⑥ 验收 SQL
 *
 * 用法：
 *   M1_TEST_USER=... M1_TEST_PASS=... php tools/m1_validate.php
 * 可选：
 *   M1_TEST_DSN=mysql:host=127.0.0.1;port=3306
 *   M1_BASELINE_DB=cashregister_accept_20261025_144618
 */

const DEFAULT_BASELINE_DB = 'cashregister_accept_20261025_144618';
const PATH_A      = 'cashreg_m1_pathA';
const PATH_B      = 'cashreg_m1_pathB';
const ROOT        = __DIR__ . '/..';

$failures = [];
function check(string $name, bool $ok, string $detail = ''): void {
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $name . ($detail !== '' ? "  -- {$detail}" : '') . PHP_EOL;
    if (!$ok) { $GLOBALS['failures'][] = $name . ($detail !== '' ? " -- {$detail}" : ''); }
}

$dsn = getenv('M1_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$dbUser = getenv('M1_TEST_USER');
$dbPass = getenv('M1_TEST_PASS');
if ($dbUser === false || $dbPass === false) {
    fwrite(STDERR, "必须显式设置 M1_TEST_USER 与 M1_TEST_PASS（可选 M1_TEST_DSN）。\n");
    exit(2);
}
$baselineDb = getenv('M1_BASELINE_DB') ?: DEFAULT_BASELINE_DB;

$pdo = new PDO($dsn, $dbUser, $dbPass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
    PDO::ATTR_EMULATE_PREPARES => true,
]);
echo 'mysql ' . $pdo->query('SELECT VERSION()')->fetchColumn() . PHP_EOL . PHP_EOL;
$hasBaseline = $pdo->query("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=" . $pdo->quote($baselineDb))->fetchColumn();
if (!$hasBaseline) {
    fwrite(STDERR, "基线库不存在：{$baselineDb}。可用 M1_BASELINE_DB 指定。\n");
    exit(2);
}

/** 按引号感知方式切分 SQL 文件为单条语句（剥掉 -- 注释行） */
function splitSql(string $sql): array {
    $stmts = []; $cur = ''; $inStr = false; $esc = false; $len = strlen($sql);
    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        if ($inStr) {
            $cur .= $ch;
            if ($esc) { $esc = false; continue; }
            if ($ch === '\\') { $esc = true; continue; }
            if ($ch === "'") { $inStr = false; }
            continue;
        }
        if ($ch === "'") { $inStr = true; $cur .= $ch; continue; }
        if ($ch === '-' && $i + 1 < $len && $sql[$i+1] === '-') {
            while ($i < $len && $sql[$i] !== "\n") { $i++; }
            $cur .= "\n"; continue;
        }
        if ($ch === ';') { $stmts[] = $cur; $cur = ''; continue; }
        $cur .= $ch;
    }
    if (trim($cur) !== '') { $stmts[] = $cur; }
    return array_values(array_filter(array_map('trim', $stmts), fn($s) => $s !== ''));
}

function runFile(PDO $pdo, string $db, string $file): void {
    $pdo->exec("USE `{$db}`");
    foreach (splitSql(file_get_contents($file)) as $stmt) {
        try { $pdo->exec($stmt); }
        catch (PDOException $e) { throw new RuntimeException("{$file} 语句失败: " . $e->getMessage() . "\nSQL: " . substr($stmt, 0, 200)); }
    }
}

function runSqlContent(PDO $pdo, string $db, string $content, array &$skippedExisting): void {
    $pdo->exec("USE `{$db}`");
    foreach (splitSql($content) as $stmt) {
        $rows = runStmt($pdo, $stmt);
        // 跳过分支经 EXECUTE 执行，捕获行值而非语句文本
        foreach ($rows as $r) {
            $v = (string)reset($r);
            if (str_starts_with($v, 'skipped_existing')) { $skippedExisting[] = $v; }
        }
    }
}

function showCreate(PDO $pdo, string $db, string $table): string {
    $st = $pdo->query("SHOW CREATE TABLE `{$db}`.`{$table}`");
    $row = $st->fetch(PDO::FETCH_NUM);
    $st->closeCursor();
    $ddl = $row[1] ?? '';
    return preg_replace('/AUTO_INCREMENT=\d+/', 'AUTO_INCREMENT=X', $ddl); // 归一化自增值
}

/** 读取全库表/列/索引语义签名；刻意忽略注释和 AUTO_INCREMENT，比较结构而非展示文本。 */
function schemaSignature(PDO $pdo, string $db): array {
    $tableRows = $pdo->query(
        "SELECT TABLE_NAME, ENGINE, TABLE_COLLATION
           FROM information_schema.TABLES
          WHERE TABLE_SCHEMA=" . $pdo->quote($db) . "
          ORDER BY TABLE_NAME"
    )->fetchAll(PDO::FETCH_ASSOC);
    $columnRows = $pdo->query(
        "SELECT TABLE_NAME, COLUMN_NAME, ORDINAL_POSITION, COLUMN_DEFAULT, IS_NULLABLE,
                COLUMN_TYPE, CHARACTER_SET_NAME, COLLATION_NAME, EXTRA
           FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA=" . $pdo->quote($db) . "
          ORDER BY TABLE_NAME, ORDINAL_POSITION"
    )->fetchAll(PDO::FETCH_ASSOC);
    $indexRows = $pdo->query(
        "SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, SUB_PART, INDEX_TYPE
           FROM information_schema.STATISTICS
          WHERE TABLE_SCHEMA=" . $pdo->quote($db) . "
          ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX"
    )->fetchAll(PDO::FETCH_ASSOC);

    $sig = ['tables'=>[], 'columns'=>[], 'indexes'=>[]];
    foreach ($tableRows as $r) {
        $sig['tables'][$r['TABLE_NAME']] = [
            'engine' => $r['ENGINE'],
            'collation' => $r['TABLE_COLLATION'],
        ];
    }
    foreach ($columnRows as $r) {
        $sig['columns'][$r['TABLE_NAME'] . '.' . $r['COLUMN_NAME']] = [
            'position' => (int)$r['ORDINAL_POSITION'],
            'default' => $r['COLUMN_DEFAULT'],
            'nullable' => $r['IS_NULLABLE'],
            'type' => $r['COLUMN_TYPE'],
            'charset' => $r['CHARACTER_SET_NAME'],
            'collation' => $r['COLLATION_NAME'],
            'extra' => $r['EXTRA'],
        ];
    }
    foreach ($indexRows as $r) {
        $key = $r['TABLE_NAME'] . '.' . $r['INDEX_NAME'] . '.' . $r['SEQ_IN_INDEX'];
        $sig['indexes'][$key] = [
            'non_unique' => (int)$r['NON_UNIQUE'],
            'column' => $r['COLUMN_NAME'],
            'sub_part' => $r['SUB_PART'],
            'type' => $r['INDEX_TYPE'],
        ];
    }
    return $sig;
}

function schemaSemanticDiff(array $a, array $b): array {
    $diff = [];
    foreach (['tables','columns','indexes'] as $section) {
        foreach (array_unique(array_merge(array_keys($a[$section]), array_keys($b[$section]))) as $key) {
            $left = $a[$section][$key] ?? null;
            $right = $b[$section][$key] ?? null;
            if ($left !== $right) {
                $diff[] = "{$section}:{$key}";
            }
        }
    }
    return $diff;
}

/** 执行任意单条语句并完整消费结果集（防 unbuffered 残留；SELECT 返回行） */
function runStmt(PDO $pdo, string $stmt): array {
    $st = $pdo->prepare($stmt);
    $st->execute();
    $rows = [];
    do { $rows = array_merge($rows, $st->fetchAll(PDO::FETCH_ASSOC)); } while ($st->nextRowset());
    $st->closeCursor();
    return $rows;
}

$printTables = ['tbl_print_tasks', 'tbl_print_events', 'tbl_print_plan_items', 'tbl_print_worker_heartbeat', 'tbl_client_actions'];

// ---------- 0. 重建临时库 ----------
echo "== 0. 重建临时库 ==" . PHP_EOL;
foreach ([PATH_A, PATH_B] as $db) {
    $pdo->exec("DROP DATABASE IF EXISTS `{$db}`");
    $pdo->exec("CREATE DATABASE `{$db}` DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci");
    check("重建 {$db}", true);
}
echo PHP_EOL;

// ---------- 1. 路径 A：空库仅 schema ----------
echo "== 1. 路径 A：空库 → db/schema.sql ==" . PHP_EOL;
runFile($pdo, PATH_A, ROOT . '/db/schema.sql');
check('schema.sql 全量执行', true);
foreach (['stall_item_map', 'tbl_ticket_templates'] as $requiredTable) {
    $exists = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=" . $pdo->quote(PATH_A) . " AND TABLE_NAME=" . $pdo->quote($requiredTable))->fetchColumn();
    check("路径 A 包含当前迁移表 {$requiredTable}", (int)$exists === 1);
}
$requiredStallColumns = ['ticket_types', 'copies', 'areas', 'tpl_header', 'tpl_footer'];
foreach ($requiredStallColumns as $requiredColumn) {
    $exists = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=" . $pdo->quote(PATH_A) . "
          AND TABLE_NAME='tbl_stalls' AND COLUMN_NAME=" . $pdo->quote($requiredColumn))->fetchColumn();
    check("路径 A 包含 tbl_stalls.{$requiredColumn}", (int)$exists === 1);
}
echo PHP_EOL;

// ---------- 2. 路径 B：快照结构 + tbl_print_tasks 数据 ----------
echo "== 2. 路径 B：旧库基线（" . $baselineDb . "） ==" . PHP_EOL;
$tables = $pdo->query("SHOW TABLES FROM `" . $baselineDb . "`")->fetchAll(PDO::FETCH_COLUMN);
foreach ($tables as $t) {
    $ddl = showCreate($pdo, $baselineDb, $t);
    // 摘掉 AUTO_INCREMENT 归一化占位，恢复原始可执行 DDL
    $ddl = preg_replace('/AUTO_INCREMENT=X/', 'AUTO_INCREMENT=1', $ddl);
    try {
        $pdo->exec("USE `" . PATH_B . "`");
        $pdo->exec($ddl);
    } catch (PDOException $e) {
        throw new RuntimeException("克隆 {$t} 失败: " . $e->getMessage());
    }
}
check('克隆基线结构（' . count($tables) . ' 张表）', true);

// 复制 tbl_print_tasks 数据（用于回填验证；该表快照中行数极少）
$src = $pdo->query("SELECT * FROM `" . $baselineDb . "`.`tbl_print_tasks`")->fetchAll(PDO::FETCH_ASSOC);
if ($src) {
    $cols = array_keys($src[0]);
    $st = $pdo->prepare("INSERT INTO `" . PATH_B . "`.`tbl_print_tasks` (`" . implode('`,`', $cols) . "`) VALUES (" . implode(',', array_fill(0, count($cols), '?')) . ")");
    foreach ($src as $row) { $st->execute(array_values($row)); }
}
check('复制 tbl_print_tasks 数据（' . count($src) . ' 行）', true);
echo PHP_EOL;

// ---------- 3. 路径 B 执行 3 迁移 ×2 ----------
echo "== 3. 路径 B：3 迁移连续执行两遍 ==" . PHP_EOL;
$migs = [
    'db/migrations/20261027_01_print_outbox.sql',
    'db/migrations/20261027_02_print_tasks_idem.sql',
    'db/migrations/20261027_03_client_actions.sql',
];
$skippedExisting = [];
foreach ([1, 2] as $round) {
    foreach ($migs as $m) {
        try {
            runSqlContent($pdo, PATH_B, file_get_contents(ROOT . '/' . $m), $skippedExisting);
            check("第 {$round} 遍 {$m}", true);
        } catch (Exception $e) {
            check("第 {$round} 遍 {$m}", false, $e->getMessage());
        }
    }
}
check('两遍 skipped_existing 记录数 = 13（12 列 + 1 键）', count($skippedExisting) === 13,
    '实际 ' . count($skippedExisting) . ' 条：' . implode(' / ', $skippedExisting));
echo PHP_EOL;

// ---------- 4. 结构 diff（A vs B，五张表） ----------
echo "== 4. 双路径结构 diff（C38-01 / A-1） ==" . PHP_EOL;
foreach ($printTables as $t) {
    $a = showCreate($pdo, PATH_A, $t);
    $b = showCreate($pdo, PATH_B, $t);
    if ($a === $b) {
        check("结构一致: {$t}", true);
    } else {
        check("结构一致: {$t}", false, "A/B DDL 不一致");
        file_put_contents(ROOT . '/tools/m1_diff_' . $t . '_A.sql', $a);
        file_put_contents(ROOT . '/tools/m1_diff_' . $t . '_B.sql', $b);
    }
}

$semanticDiff = schemaSemanticDiff(schemaSignature($pdo, PATH_A), schemaSignature($pdo, PATH_B));
check('全库表/列/索引语义结构一致（A vs B）', !$semanticDiff,
    $semanticDiff ? count($semanticDiff) . ' 项差异，示例：' . implode(', ', array_slice($semanticDiff, 0, 12)) : '');
echo PHP_EOL;

// ---------- 5. 契约 §11.5 ②⑤⑥ 验收 SQL（在路径 B 上） ----------
echo "== 5. 契约 §11.5 验收 SQL（路径 B） ==" . PHP_EOL;
$n = $pdo->query("SELECT COUNT(*) FROM `" . PATH_B . "`.`tbl_print_tasks` WHERE event_id='' OR split_bucket=''")->fetchColumn();
check('② 历史任务全部有 event_id/桶', $n == 0, "异常行={$n}");

$badLegacy = $pdo->query("SELECT COUNT(*) FROM `" . PATH_B . "`.`tbl_print_tasks`
    WHERE event_id <> CONCAT('legacy_', id) OR split_bucket <> 'all'
       OR ticket_type <> IF(doc_type = '', '', doc_type)")->fetchColumn();
check('历史任务回填内容正确（legacy_id/桶/ticket_type）', $badLegacy == 0, "异常行={$badLegacy}");

$n = $pdo->query("SELECT COUNT(*) FROM `" . PATH_B . "`.`tbl_print_events` e
    JOIN `" . PATH_B . "`.`tbl_print_plan_items` i ON i.event_id=e.event_id AND i.shop_code=e.shop_code
    GROUP BY e.event_id HAVING SUM(i.decision='planned') <> (SELECT COUNT(*) FROM `" . PATH_B . "`.`tbl_print_tasks` t WHERE t.event_id=e.event_id)")->fetchAll(PDO::FETCH_COLUMN);
check('⑤ 规划台账与任务数一致（空数据期恒过）', count($n) == 0);

$n = $pdo->query("SELECT shop_code, COUNT(*) total,
    SUM(status='pending') p, SUM(status='claimed') c, SUM(status='done') d,
    SUM(status='failed') f, SUM(status='uncertain') u, SUM(status='expired') x
    FROM `" . PATH_B . "`.`tbl_print_tasks` GROUP BY shop_code HAVING total <> p+c+d+f+u+x")->fetchAll(PDO::FETCH_ASSOC);
check('⑥ 状态总和守恒', count($n) == 0, $n ? json_encode($n, JSON_UNESCAPED_UNICODE) : '');
echo PHP_EOL;

// ---------- 6. 回滚测试：down ×3 → 与快照原始结构一致 → 再 up ×3 → 与 A 一致 ----------
echo "== 6. 回滚验证 ==" . PHP_EOL;
$downs = [
    'db/migrations/20261027_03_client_actions_down.sql',
    'db/migrations/20261027_02_print_tasks_idem_down.sql',
    'db/migrations/20261027_01_print_outbox_down.sql',
];
$emptySkips = [];
foreach ($downs as $d) {
    try { runSqlContent($pdo, PATH_B, file_get_contents(ROOT . '/' . $d), $emptySkips); check("回滚 {$d}", true); }
    catch (Exception $e) { check("回滚 {$d}", false, $e->getMessage()); }
}
// tbl_print_tasks 回滚后应与快照原始结构一致（含数据完整性：行数不变）
$orig = showCreate($pdo, $baselineDb, 'tbl_print_tasks');
$now  = showCreate($pdo, PATH_B, 'tbl_print_tasks');
check('回滚后 tbl_print_tasks 结构 = 快照原始结构', $orig === $now);
$cntAfter = $pdo->query("SELECT COUNT(*) FROM `" . PATH_B . "`.`tbl_print_tasks`")->fetchColumn();
check('回滚后数据行数不变', $cntAfter == count($src), "原 " . count($src) . " 行 / 现 {$cntAfter} 行");
$exists = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='" . PATH_B . "' AND TABLE_NAME IN ('tbl_print_events','tbl_print_plan_items','tbl_print_worker_heartbeat','tbl_client_actions')")->fetchColumn();
check('回滚后四张新表已删除', $exists == 0, "残留 {$exists} 张");

// 再迁移一次，确认可重进
$skips2 = [];
foreach ($migs as $m) { runSqlContent($pdo, PATH_B, file_get_contents(ROOT . '/' . $m), $skips2); }
$b2 = showCreate($pdo, PATH_B, 'tbl_print_tasks');
$a2 = showCreate($pdo, PATH_A, 'tbl_print_tasks');
check('重迁移后 tbl_print_tasks 与路径 A 一致', $a2 === $b2);
foreach (['tbl_print_events','tbl_print_plan_items','tbl_print_worker_heartbeat','tbl_client_actions'] as $t) {
    check("重迁移后 {$t} 与路径 A 一致", showCreate($pdo, PATH_A, $t) === showCreate($pdo, PATH_B, $t));
}
echo PHP_EOL;

// ---------- 汇总 ----------
echo str_repeat('=', 60) . PHP_EOL;
if ($failures) {
    echo "RESULT: FAIL（" . count($failures) . " 项）" . PHP_EOL;
    foreach ($failures as $f) { echo "  - {$f}" . PHP_EOL; }
    exit(1);
}
echo "RESULT: ALL PASS" . PHP_EOL;
echo "临时库保留待复审：cashreg_m1_pathA / cashreg_m1_pathB（复审完成后可 DROP）" . PHP_EOL;
