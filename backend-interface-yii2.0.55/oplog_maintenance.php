<?php
/**
 * 操作日志每日维护脚本（oplog_maintenance.php）
 *
 * 用途一（每日计划任务，默认模式）：
 *   1) 把「昨天」的操作日志按 门店/角色 汇总进 tbl_oplog_daily（先删后插，幂等）；
 *   2) 把 90 天前的日志从 tbl_op_logs 搬到冷表 tbl_oplogs_archive（分批事务，可重跑）。
 *
 * 用途二（一次性初始化，--init）：
 *   建两张表 + 把今天之前的全部历史日志回填进汇总表。
 *
 * 用法：
 *   C:\php83\php.exe oplog_maintenance.php            每日任务（计划任务用这条）
 *   C:\php83\php.exe oplog_maintenance.php --init     首次初始化（建表+全量回填）
 *   C:\php83\php.exe oplog_maintenance.php --days=90  自定义归档阈值天数
 *
 * 退出码：0 成功；1 失败（计划任务可据此告警）。
 */

error_reporting(E_ALL & ~E_DEPRECATED);
set_time_limit(0);

$host = '127.0.0.1';
$port = 3306;
$name = 'CashRegister';
// 本地开发默认账号；其它环境请用 DB_USER / DB_PASS 环境变量覆盖
$user = getenv('DB_USER') ?: 'wsluser';
$pass = getenv('DB_PASS') ?: 'wsluser';

$init = in_array('--init', $argv, true);
$keepDays = 90;
foreach ($argv as $a) {
    if (preg_match('/^--days=(\d+)$/', $a, $m)) $keepDays = max(7, (int)$m[1]);
}

try {
    $pdo = new PDO(
        "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
        $user,
        $pass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
} catch (Throwable $e) {
    fwrite(STDERR, '[FAIL] 数据库连接失败: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

logLine("==== 操作日志维护开始 " . date('Y-m-d H:i:s') . " (init=" . var_export($init, true) . ", keepDays={$keepDays}) ====");

/* ---------------- 1. 建表（幂等） ---------------- */
$pdo->exec("
CREATE TABLE IF NOT EXISTS `tbl_oplog_daily` (
  `id` bigint NOT NULL AUTO_INCREMENT,
  `stat_date` date NOT NULL COMMENT '统计日期',
  `shop_code` varchar(20) NOT NULL DEFAULT '' COMMENT '员工所属门店，系统日志为空',
  `role` varchar(30) NOT NULL DEFAULT '' COMMENT '角色（汇总时按员工表映射）',
  `log_count` int NOT NULL DEFAULT 0 COMMENT '日志条数',
  `important_count` int NOT NULL DEFAULT 0 COMMENT '重要/敏感条数(level<>\'\')',
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_date_shop_role` (`stat_date`, `shop_code`, `role`),
  KEY `idx_date` (`stat_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='操作日志按日汇总(夜间任务生成)'
");
logLine('[OK] tbl_oplog_daily 就绪');

$pdo->exec("CREATE TABLE IF NOT EXISTS `tbl_oplogs_archive` LIKE `tbl_op_logs`");
logLine('[OK] tbl_oplogs_archive 就绪');

/* ---------------- 2. 工号 → 门店/角色 映射 ---------------- */
// 汇总时按当时的员工表映射；员工改角色/调店会产生少量历史偏差，可接受
$map = [];   // employee_no => [shop_code, role]
foreach ($pdo->query("SELECT employee_no, shop_code, role FROM tbl_cashiers WHERE employee_no <> ''") as $r) {
    $map[(string)$r['employee_no']] = [(string)$r['shop_code'], (string)$r['role']];
}

/**
 * 把 [from, to] 日期区间（含两端）的日志聚合进 tbl_oplog_daily
 * 幂等：先删区间内旧汇总再插入。
 */
function aggregateRange(PDO $pdo, array $map, string $from, string $to): int
{
    $st = $pdo->prepare(
        "SELECT operator_no, COUNT(*) c, SUM(level <> '') imp
           FROM tbl_op_logs
          WHERE created_at >= :f AND created_at < :t2
          GROUP BY operator_no"
    );
    $st->execute([':f' => $from . ' 00:00:00', ':t2' => $to . ' 23:59:59']);
    $rows = $st->fetchAll();

    // 按 shop/role 归并
    $agg = [];
    foreach ($rows as $r) {
        $no = (string)$r['operator_no'];
        if ($no === '') {
            $k = ['' , '系统'];                    // 无工号 → 系统日志（全局）
        } elseif (isset($map[$no])) {
            $k = $map[$no];
        } else {
            continue;                              // 员工已删且无记录 → 与在线查询口径一致，不计入
        }
        $key = $k[0] . '|' . $k[1];
        if (!isset($agg[$key])) $agg[$key] = ['shop' => $k[0], 'role' => $k[1], 'c' => 0, 'imp' => 0];
        $agg[$key]['c']   += (int)$r['c'];
        $agg[$key]['imp'] += (int)$r['imp'];
    }

    $pdo->beginTransaction();
    $del = $pdo->prepare("DELETE FROM tbl_oplog_daily WHERE stat_date >= :f AND stat_date <= :t");
    $del->execute([':f' => $from, ':t' => $to]);
    $ins = $pdo->prepare(
        "INSERT INTO tbl_oplog_daily (stat_date, shop_code, role, log_count, important_count)
         VALUES (:d, :s, :r, :c, :i)"
    );
    $n = 0;
    foreach ($agg as $a) {
        // shop/role 可能横跨多天（区间模式），逐天落行
        for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
            $ins->execute([':d' => $d, ':s' => $a['shop'], ':r' => $a['role'], ':c' => $a['c'], ':i' => $a['imp']]);
            $n++;
        }
    }
    $pdo->commit();
    return $n;
}

if ($init) {
    /* ---------------- 初始化：全量回填今天之前的历史 ---------------- */
    $minDate = $pdo->query("SELECT DATE(MIN(created_at)) FROM tbl_op_logs")->fetchColumn();
    $maxDate = date('Y-m-d', strtotime('yesterday'));
    $n = 0;
    if ($minDate && $minDate <= $maxDate) {
        // 按天聚合（日志量小，逐天足够快且逻辑统一）
        for ($d = $minDate; $d <= $maxDate; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
            $n += aggregateRange($pdo, $map, $d, $d);
        }
    }
    logLine("[OK] 初始化完成：回填汇总行 {$n} 条（区间 {$minDate} ~ {$maxDate}）");
} else {
    /* ---------------- 每日任务 ---------------- */
    // 2.1 汇总昨天（补跑：万一某天没跑，把汇总表里缺的最后日期到昨天之间都补上）
    $last = $pdo->query("SELECT MAX(stat_date) FROM tbl_oplog_daily")->fetchColumn();
    $start = $last ? date('Y-m-d', strtotime($last . ' +1 day')) : date('Y-m-d', strtotime('today -30 day'));
    $end = date('Y-m-d', strtotime('yesterday'));
    if ($start <= $end) {
        $n = aggregateRange($pdo, $map, $start, $end);
        logLine("[OK] 汇总 {$start} ~ {$end}：写入 {$n} 行");
    } else {
        logLine('[OK] 昨日汇总已存在，跳过');
    }

    // 2.2 归档 90 天前的日志（分批事务，每批 2000 条，失败可重跑）
    $cut = date('Y-m-d 00:00:00', strtotime("today -{$keepDays} day"));
    $moved = 0;
    while (true) {
        $pdo->beginTransaction();
        try {
            $ids = $pdo->prepare(
                "SELECT id FROM tbl_op_logs WHERE created_at < :cut ORDER BY id ASC LIMIT 2000"
            );
            $ids->execute([':cut' => $cut]);
            $idList = array_column($ids->fetchAll(), 'id');
            if (!$idList) {
                $pdo->commit();
                break;
            }
            $ph = implode(',', array_fill(0, count($idList), '?'));
            $ins = $pdo->prepare("INSERT INTO tbl_oplogs_archive SELECT * FROM tbl_op_logs WHERE id IN ($ph)");
            $ins->execute($idList);
            $del = $pdo->prepare("DELETE FROM tbl_op_logs WHERE id IN ($ph)");
            $del->execute($idList);
            $pdo->commit();
            $moved += count($idList);
            if (count($idList) < 2000) break;   // 取不满说明搬完了
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
    logLine("[OK] 归档完成：{$moved} 条（>{$keepDays} 天，截止 {$cut}）已转入 tbl_oplogs_archive");
}

logLine('==== 维护结束 ====');
exit(0);

/* ---------------- 工具 ---------------- */
function logLine(string $s): void
{
    echo $s . PHP_EOL;
    // 同步写一份日志文件，方便计划任务排查
    @file_put_contents(__DIR__ . '/runtime/oplog_maintenance.log', '[' . date('Y-m-d H:i:s') . '] ' . $s . PHP_EOL, FILE_APPEND);
}
