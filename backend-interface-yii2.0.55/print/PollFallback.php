<?php

declare(strict_types=1);

namespace app\print;

/**
 * poll 兜底消费（契约 §4.1.4；C27-05 → C44-04/C44-05 加固）。
 *
 * 触发条件：Outbox worker 心跳不健康（`tbl_print_worker_heartbeat.last_beat_at`
 * 最早/最新一条都超 30s）。此时由收银端 poll 顺手把**本店**事件规划掉，
 * 避免 worker 挂掉后本店整晚不出票。
 *
 * C44-04 健康判定：改 `SELECT MAX(last_beat_at)`。原 `LIMIT 1` 无排序，
 * worker 重启会累积多行（worker_id=host:pid），命中旧行就把健康 worker 判成超时。
 * 旧行清理：`last_beat_at` 超 HEARTBEAT_RETENTION_HOURS 的行直接删除（兜底路径顺带做，
 * 每店最多 30s 一次，成本可忽略）。
 *
 * C44-05 消费范围：**必须按当前 shop_code** 认领（`PrintPlanConsumer::claimBatch($pdo,$n,$shop)`）。
 * 原实现调无门店过滤的 runBatch()，A 店 poll 会规划 B 店事件（跨租户越权 + 抢 worker 的活）。
 * 限频：`print_poll_fallback_at` 用「条件 UPDATE → 冲突 INSERT → 回读 token」三步 CAS，
 * 多台收银机同时 poll 只有一个能拿到（原实现是先读后写，存在竞态）。
 * 截止：单次 ≤ MAX_TASKS 条，且每规划一条前检查 deadline（默认 2000ms）；
 * 超时未规划的事件保持 claimed，由 30s 租约自然回收（不丢事件）。
 *
 * C46-04 会话变量恢复：`applyHardLimit()` 先读**原值**再下发，`clearHardLimit()` 按原值
 * 逐个恢复（修复前只恢复 max_execution_time，innodb_lock_wait_timeout 被永久改小，
 * 同一 PDO 后续正常业务查询也会 1s 超时）。
 *
 * C47-03 执行边界：本类的 deadline 只是**协作式**的（步间检查 + 语句级硬限），
 * 无法抢占纯 PHP 段，因此**不再对外声称 2s 硬上界**（原 hardCeilingMs 在数据库
 * 未下发硬限时也固定报 3000ms，属于误导性上界，已删除）。真正的 2s 端到端
 * 硬上限由 {@see FallbackSupervisor} 用「可 kill 的子进程」保证：本类现在只在
 * **子进程内**运行（`php yii print-worker/fallback`），被杀时事件保持 claimed，
 * 由 30s 租约回收。
 */
final class PollFallback
{
    /** 单次兜底最多规划的事件数（契约 §4.1.4） */
    public const MAX_TASKS = 5;

    /** 兜底规划截止（毫秒）：超时不再规划新事件，剩余交租约回收 */
    public const DEADLINE_MS = 2000;

    /** 每店限频间隔（秒） */
    public const RATE_LIMIT_SECONDS = 30;

    /** worker 健康阈值（秒）：last_beat_at 超此值判定不健康（契约 §4.1.3，不用 60s） */
    public const WORKER_UNHEALTHY_SECONDS = 30;

    /** 旧 worker 心跳保留时长（小时）：兜底路径顺带清理，避免无限累积 */
    public const HEARTBEAT_RETENTION_HOURS = 24;

    /** 低于此剩余预算就不再**开始**新阶段/新事件（避免用 1s 锁等待去赌 0.2s 预算） */
    public const MIN_BUDGET_MS = 200;

    /** 限频键（tbl_shop_settings.skey） */
    public const RATE_KEY = 'print_poll_fallback_at';

    private PrintPlanConsumer $consumer;

    /** 截止毫秒；≤0 表示「进入即超时」（仅测试/紧急停用兜底规划用） */
    private int $deadlineMs;

    public function __construct(?PrintPlanConsumer $consumer = null, int $deadlineMs = self::DEADLINE_MS)
    {
        $this->consumer = $consumer ?? new PrintPlanConsumer();
        $this->deadlineMs = $deadlineMs;
    }

    /**
     * worker 是否健康（C44-04）：取全表 MAX(last_beat_at)。
     * 空表 = 从未启动过 worker → 不健康（需要兜底）。
     */
    public function workerHealthy(\PDO $pdo): bool
    {
        $st = $pdo->query('SELECT MAX(last_beat_at) FROM tbl_print_worker_heartbeat');
        $beat = $st ? $st->fetchColumn() : null;
        if ($beat === null || $beat === false || $beat === '') {
            return false;
        }
        return strtotime((string)$beat) > time() - self::WORKER_UNHEALTHY_SECONDS;
    }

    /** 清理超保留期的 worker 心跳行（C44-04：worker 重启累积旧行的策略） */
    public function cleanStaleWorkerHeartbeats(\PDO $pdo): int
    {
        $st = $pdo->prepare(
            'DELETE FROM tbl_print_worker_heartbeat
              WHERE last_beat_at < DATE_SUB(NOW(), INTERVAL ' . self::HEARTBEAT_RETENTION_HOURS . ' HOUR)');
        $st->execute();
        return $st->rowCount();
    }

    /**
     * 原子抢占限频令牌（C44-05）。
     * 步骤：① 条件 UPDATE（只有过期/空值才改）→ ② 未命中且行不存在则 INSERT（唯一索引冲突=别人抢到）
     * → ③ 回读 token 确认持有。任一步失败即视为未抢到。
     */
    public function acquireRateLimit(\PDO $pdo, string $shopCode): bool
    {
        $now = date('Y-m-d H:i:s');
        $floor = date('Y-m-d H:i:s', time() - self::RATE_LIMIT_SECONDS);
        // 唯一 token：即使同一秒内并发，回读也能区分持有者
        $token = $now . '|' . bin2hex(random_bytes(4));

        $upd = $pdo->prepare(
            'UPDATE tbl_shop_settings SET svalue = ?, updated_at = ?
              WHERE shop_code = ? AND skey = ? AND (svalue = \'\' OR svalue < ?)');
        $upd->execute([$token, $now, $shopCode, self::RATE_KEY, $floor]);
        $got = $upd->rowCount() === 1;

        if (!$got) {
            // 行可能不存在（首次）——插入；并发下第二个 INSERT 撞唯一键 → 未抢到
            $exists = $pdo->prepare('SELECT 1 FROM tbl_shop_settings WHERE shop_code = ? AND skey = ?');
            $exists->execute([$shopCode, self::RATE_KEY]);
            if ($exists->fetchColumn() === false) {
                try {
                    $ins = $pdo->prepare(
                        'INSERT INTO tbl_shop_settings (shop_code, skey, svalue, updated_at) VALUES (?,?,?,?)');
                    $ins->execute([$shopCode, self::RATE_KEY, $token, $now]);
                    $got = true;
                } catch (\PDOException $e) {
                    $got = false;   // 唯一键冲突：别人刚插入
                }
            }
        }
        if (!$got) {
            return false;
        }

        // 回读确认：token 仍是我们写的才算持有（防极端并发下被后写者覆盖）
        $chk = $pdo->prepare('SELECT svalue FROM tbl_shop_settings WHERE shop_code = ? AND skey = ?');
        $chk->execute([$shopCode, self::RATE_KEY]);
        return (string)$chk->fetchColumn() === $token;
    }

    /** 是否已过截止时间（C44-05） */
    public function expired(float $t0): bool
    {
        if ($this->deadlineMs <= 0) return true;
        return (microtime(true) - $t0) * 1000 >= $this->deadlineMs;
    }

    /** 剩余预算（毫秒）；deadline≤0 时返回 0 */
    public function remainingMs(float $t0): int
    {
        if ($this->deadlineMs <= 0) return 0;
        $used = (int)ceil((microtime(true) - $t0) * 1000);
        return max(0, $this->deadlineMs - $used);
    }

    /**
     * 下发语句级硬时限（C45-03 / C46-04）并**记录原值**。
     *
     * 只靠「每条事件前检查」无法中断一次慢查询：单条 SELECT / 等锁一旦卡住，
     * 整个 poll 就被拖住。这里把剩余预算下推给 MySQL：
     *   - `max_execution_time`（毫秒）→ SELECT 超时直接报 3024 并中止；
     *   - `innodb_lock_wait_timeout`（秒，MySQL 最小 1）→ 等行锁超时中止。
     *
     * C46-04：原实现 `clearHardLimit()` 只恢复 `max_execution_time`，
     * `innodb_lock_wait_timeout` 被永久改小 → 同一 PDO 后续正常业务查询也会 1s 超时。
     * 现返回原值快照，由 {@see self::clearHardLimit()} 逐个恢复。
     *
     * @return array{budget_ms:int,restore:array<string,int>} budget_ms=0 表示未下发
     */
    public function applyHardLimit(\PDO $pdo, float $t0): array
    {
        $out = ['budget_ms' => 0, 'restore' => []];
        if ($this->deadlineMs <= 0) return $out;   // 已停用（测试/紧急关闭）→ 不下发也不恢复

        $ms = max(50, $this->remainingMs($t0));
        $lockWait = $this->lockWaitSeconds($ms);

        // ① 先读原值（读不到就不下发该变量，避免「改小却恢复不了」）
        $restore = [];
        foreach (['max_execution_time', 'innodb_lock_wait_timeout'] as $name) {
            try {
                $restore[$name] = (int)$pdo->query('SELECT @@SESSION.' . $name)->fetchColumn();
            } catch (\Throwable $e) {
                // 老版本/权限不足：该变量不参与本轮硬限，也不参与恢复
            }
        }

        // ② 逐个下发；任一失败即回滚已下发的变量并退化为步间检查
        $applied = [];
        try {
            if (isset($restore['max_execution_time'])) {
                $pdo->exec('SET SESSION max_execution_time = ' . $ms);
                $applied['max_execution_time'] = $ms;
            }
            if (isset($restore['innodb_lock_wait_timeout'])) {
                $pdo->exec('SET SESSION innodb_lock_wait_timeout = ' . $lockWait);
                $applied['innodb_lock_wait_timeout'] = $lockWait;
            }
        } catch (\Throwable $e) {
            $this->restoreSession($pdo, $restore, array_keys($applied));
            return $out;
        }

        $out['budget_ms'] = $applied === [] ? 0 : $ms;
        $out['restore'] = $restore;
        return $out;
    }

    /**
     * 恢复会话变量原值（C46-04）：只恢复本轮真正下发过的变量，且用**原值**而非固定默认，
     * 避免把现场调优过的会话参数覆盖成 0/50。
     *
     * @param array<string,int> $restore applyHardLimit() 返回的原值快照
     */
    public function clearHardLimit(\PDO $pdo, array $restore = []): void
    {
        $this->restoreSession($pdo, $restore, array_keys($restore));
    }

    /** @param array<string,int> $restore @param string[] $names */
    private function restoreSession(\PDO $pdo, array $restore, array $names): void
    {
        foreach ($names as $name) {
            if (!isset($restore[$name])) continue;   // 原值未知 → 不碰
            try {
                $pdo->exec('SET SESSION ' . $name . ' = ' . (int)$restore[$name]);
            } catch (\Throwable $e) {
                // 忽略：不支持该变量的版本无需恢复
            }
        }
    }

    /** 等锁秒数（MySQL 取值范围 1..1073741824，这里限制在 1..50，避免异常放大） */
    private function lockWaitSeconds(int $ms): int
    {
        return max(1, min(50, (int)ceil($ms / 1000)));
    }

    /**
     * 按门店跑一次兜底规划（C44-05：只认本店事件；C45-03/C46-04：认领与单事件两阶段都有硬时限，
     * 且会话变量按原值恢复）。
     * @return array{shop:string,claimed:int,planned:int,skipped:int,backoff:int,failed:int,left:int,ms:int,
     *               deadline:int,timed_out:int,budget_ms:int,db_hard_limit:int,over_budget:int}
     */
    public function run(\PDO $pdo, string $shopCode): array
    {
        $t0 = microtime(true);
        $out = [
            'shop' => $shopCode, 'claimed' => 0, 'planned' => 0, 'skipped' => 0,
            'backoff' => 0, 'failed' => 0, 'left' => 0, 'ms' => 0,
            'deadline' => $this->deadlineMs, 'timed_out' => 0, 'budget_ms' => 0,
            // db_hard_limit：本阶段是否**真正**下发了 max_execution_time/innodb_lock_wait_timeout。
            // 0 = 未下发（老版本/权限不足/已停用）→ 只有协作式步间检查，
            // 这种路径的 2s 由外层 FallbackSupervisor 的 kill 保证，不再谎报 ceiling。
            'db_hard_limit' => 0, 'over_budget' => 0,
        ];

        // ---- 阶段一：认领（同样受语句级硬时限保护，防慢 SELECT / 等锁拖死整个 poll）----
        $lim = $this->applyHardLimit($pdo, $t0);
        $out['budget_ms'] = $lim['budget_ms'];
        $out['db_hard_limit'] = $lim['budget_ms'] > 0 ? 1 : 0;
        try {
            $rows = $this->consumer->claimBatch($pdo, self::MAX_TASKS, $shopCode);
        } catch (\Throwable $e) {
            // 超时/异常：本批为 0 条，事件保持 pending（下一轮再来），不拖垮 poll
            $rows = [];
            $out['error'] = 'claim: ' . mb_substr($e->getMessage(), 0, 160);
            if ($this->expired($t0)) $out['timed_out'] = 1;
        } finally {
            // C46-04：按**原值**恢复两个会话变量（原实现漏了 innodb_lock_wait_timeout）
            $this->clearHardLimit($pdo, $lim['restore']);
        }
        $out['claimed'] = count($rows);

        // 测试钩子（C47-03/C47-05）：模拟「已认领、规划阶段纯 PHP 卡住」。
        // 这一段 MySQL 的 max_execution_time 完全管不到，正是必须靠父进程 kill 兜住的形态；
        // 生产不设该环境变量即为 0（不产生任何行为差异）。
        $sleepAfterClaimMs = (int)getenv('PRINT_FALLBACK_TEST_PHP_SLEEP_MS');
        if ($sleepAfterClaimMs > 0) {
            usleep(min(10000, $sleepAfterClaimMs) * 1000);
        }

        // ---- 阶段二：逐事件规划（每条前重新下发「剩余预算」，单条也不能突破 2s）----
        foreach ($rows as $row) {
            // 剩余预算已不足以安全开始一条事件（等锁最小 1s）：不规划，交 30s 租约回收
            if ($this->expired($t0) || $this->remainingMs($t0) < self::MIN_BUDGET_MS) {
                $out['left']++;
                $out['timed_out'] = 1;
                continue;
            }
            $lim = $this->applyHardLimit($pdo, $t0);
            $out['budget_ms'] = $lim['budget_ms'];
            if ($lim['budget_ms'] > 0) $out['db_hard_limit'] = 1;
            try {
                $res = $this->consumer->processEvent($pdo, $row);
                if (isset($out[$res]) && is_int($out[$res])) $out[$res]++;
                else $out['failed']++;
            } catch (\Throwable $e) {
                // 单条超时/异常被 MySQL 中止：记为一次失败（租约/退避由事件自身状态兜底）
                $out['failed']++;
                $out['error'] = 'event: ' . mb_substr($e->getMessage(), 0, 160);
            } finally {
                $this->clearHardLimit($pdo, $lim['restore']);
            }
            if ($this->expired($t0)) $out['timed_out'] = 1;
        }
        $out['ms'] = (int)round((microtime(true) - $t0) * 1000);
        // C46-04：纯 PHP 段（无法被 MySQL 抢占）超限时如实上报，供上层告警/调参
        $out['over_budget'] = ($this->deadlineMs > 0 && $out['ms'] > $this->deadlineMs) ? 1 : 0;
        return $out;
    }

    /**
     * 兜底入口（**保留给测试/CLI**）：worker 健康 → 跳过；限频未抢到 → 跳过；否则按本店跑。
     *
     * 注意（C47-03）：poll 的 Web 请求路径**不再**直接调用本方法——因为本方法在调用方进程内
     * 同步执行、无法被抢占。生产走 {@see FallbackSupervisor}（子进程 + 到点 kill），
     * 触发条件判定后把 `run()` 交给子进程。本方法仅供测试与运维脚本复用。
     * @return array 结果；含 'skipped' 表示未执行
     */
    public function runIfNeeded(\PDO $pdo, string $shopCode): array
    {
        if ($this->workerHealthy($pdo)) {
            return ['skipped' => 'worker_healthy', 'shop' => $shopCode];
        }
        if (!$this->acquireRateLimit($pdo, $shopCode)) {
            return ['skipped' => 'rate_limited', 'shop' => $shopCode];
        }
        $r = $this->run($pdo, $shopCode);
        $r['heartbeat_cleaned'] = $this->cleanStaleWorkerHeartbeats($pdo);
        return $r;
    }
}
