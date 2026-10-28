<?php

declare(strict_types=1);

namespace app\print;

/**
 * Outbox 规划消费器（WP-04，M3；契约 §4.1.2/§4.1.3）。
 *
 * 并发认领（C26-02/C26-04）：FOR UPDATE SKIP LOCKED 取
 *   plan_status='pending'
 *   或 plan_status='claimed' 且 plan_lease_until 已过（含失败退避到期）
 * → 置 claimed + 30s 租约 → 规划 → planned / skipped。
 *
 * 失败策略（C26-05）：plan_attempts+1，退避 10s/30s/90s（写 plan_lease_until 作为
 * 下次可重试时间），3 次后 plan_status='failed'（终态需人工）。
 * 启动先回收租约：claimed 且租约已过 → pending（退避到期的行回收后语义不变，
 * attempts 保留）。
 *
 * 心跳（C37-02/C28-02）：每个循环都写 `_global_` 行（空批也写）——由调用方
 * （PrintWorkerController）每轮调用 beat()。
 *
 * 本类使用 PDO 直连，与 PrintPlanner 一致（console / smoke 共用）。
 *
 * 可继承（C45-03）：非 final，仅为让兜底路径的「单事件超时」可被测试替换
 * （子类覆写 processEvent 构造慢查询）；生产装配不变。
 */
class PrintPlanConsumer
{
    /** 规划租约（秒）：claimed 且过期可被重新认领 */
    public const LEASE_SECONDS = 30;

    /** 失败退避（秒）：第 1/2 次失败后的重试间隔 */
    public const BACKOFF = [10, 30, 90];

    /** 最大规划重试次数，超过置 failed（终态） */
    public const MAX_ATTEMPTS = 3;

    private PrintPlanner $planner;

    public function __construct(?PrintPlanner $planner = null)
    {
        $this->planner = $planner ?? new PrintPlanner();
    }

    /** 上一事件的处理诊断（worker 日志用） */
    public string $lastError = '';

    /**
     * 启动回收：claimed 且租约已过 → pending（崩溃/重启恢复；退避未到期的行不动）。
     * @return int 回收行数
     */
    public function recoverExpiredLeases(\PDO $pdo): int
    {
        $st = $pdo->prepare(
            "UPDATE tbl_print_events
                SET plan_status = 'pending'
              WHERE plan_status = 'claimed'
                AND plan_lease_until IS NOT NULL
                AND plan_lease_until <= NOW()");
        $st->execute();
        return $st->rowCount();
    }

    /**
     * 认领一批待规划事件（SKIP LOCKED；批内逐行置 claimed + 30s 租约）。
     *
     * @param string|null $shopCode 只认领指定门店的事件（C44-05：poll 兜底必须按门店消费）；
     *                              null = 全门店（worker 全局行为，保持 §57 语义不变）
     * @return array 认领的事件行（含 id/shop_code/event_id/payload/event_type）
     */
    public function claimBatch(\PDO $pdo, int $limit, ?string $shopCode = null): array
    {
        $limit = max(1, min(100, $limit));
        $claimed = [];
        $shopFilter = ($shopCode !== null && $shopCode !== '') ? ' AND shop_code = :shop' : '';
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare(
                "SELECT id, shop_code, event_id, event_type, payload, plan_attempts
                   FROM tbl_print_events
                  WHERE (plan_status = 'pending'
                     OR (plan_status = 'claimed' AND plan_lease_until IS NOT NULL
                         AND plan_lease_until <= NOW())){$shopFilter}
                  ORDER BY id ASC
                  LIMIT {$limit}
                  FOR UPDATE SKIP LOCKED");
            $st->execute($shopFilter !== '' ? [':shop' => $shopCode] : []);
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC);
            $upd = $pdo->prepare(
                "UPDATE tbl_print_events
                    SET plan_status = 'claimed',
                        plan_lease_until = DATE_ADD(NOW(), INTERVAL " . self::LEASE_SECONDS . " SECOND)
                  WHERE id = ?");
            foreach ($rows as $r) {
                $upd->execute([(int)$r['id']]);
                $claimed[] = $r;
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        return $claimed;
    }

    /**
     * 处理单个已认领事件：规划 → planned/skipped（同事务写全）；
     * 异常 → attempts+1 退避（10s/30s/90s），3 次后 failed。
     * @return string 'planned'|'skipped'|'backoff'|'failed'
     */
    public function processEvent(\PDO $pdo, array $row): string
    {
        $this->lastError = '';
        try {
            $pdo->beginTransaction();
            // 防御性重读并加锁：确认仍是 claimed（避免与回收/其他实例竞态）
            $lock = $pdo->prepare('SELECT * FROM tbl_print_events WHERE id = ? FOR UPDATE');
            $lock->execute([(int)$row['id']]);
            $fresh = $lock->fetch(\PDO::FETCH_ASSOC);
            if (!is_array($fresh) || $fresh['plan_status'] !== 'claimed') {
                $pdo->commit();
                return 'skipped';   // 已被其他消费方处理，静默跳过（不重复消费）
            }
            $r = $this->planner->planEvent($pdo, $fresh);
            $pdo->commit();
            return $r['status'];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $this->lastError = mb_substr($e->getMessage(), 0, 240);
            return $this->markFailure($pdo, (int)$row['id'], (int)($row['plan_attempts'] ?? 0), $e);
        }
    }

    /** 失败退避：attempts+1；达上限置 failed（终态），否则写 10/30/90s 退避租约 */
    private function markFailure(\PDO $pdo, int $id, int $attempts, \Throwable $e): string
    {
        $newAttempts = $attempts + 1;
        try {
            if ($newAttempts >= self::MAX_ATTEMPTS) {
                $st = $pdo->prepare(
                    "UPDATE tbl_print_events
                        SET plan_status = 'failed', plan_attempts = ?, plan_lease_until = NULL,
                            plan_error = ?
                      WHERE id = ?");
                $st->execute([$newAttempts, mb_substr('E_PLAN_FAILED: ' . $e->getMessage(), 0, 250), $id]);
                return 'failed';
            }
            $backoff = self::BACKOFF[$newAttempts - 1] ?? self::BACKOFF[2];
            $st = $pdo->prepare(
                "UPDATE tbl_print_events
                    SET plan_attempts = ?, plan_status = 'claimed',
                        plan_lease_until = DATE_ADD(NOW(), INTERVAL " . (int)$backoff . " SECOND),
                        plan_error = ?
                  WHERE id = ?");
            $st->execute([$newAttempts, mb_substr($e->getMessage(), 0, 250), $id]);
            return 'backoff';
        } catch (\Throwable $e2) {
            $this->lastError .= ' | markFailure: ' . $e2->getMessage();
            return 'failed';
        }
    }

    /**
     * 跑一批：认领 + 逐个规划。
     * @param string|null $shopCode 仅处理指定门店（C44-05；null=全门店，worker 行为不变）
     * @return array ['claimed'=>n, 'planned'=>n, 'skipped'=>n, 'backoff'=>n, 'failed'=>n, 'ms'=>耗时]
     */
    public function runBatch(\PDO $pdo, int $batch, ?string $shopCode = null): array
    {
        $t0 = microtime(true);
        $r = ['claimed' => 0, 'planned' => 0, 'skipped' => 0, 'backoff' => 0, 'failed' => 0, 'ms' => 0];
        $rows = $this->claimBatch($pdo, $batch, $shopCode);
        $r['claimed'] = count($rows);
        foreach ($rows as $row) {
            $res = $this->processEvent($pdo, $row);
            if (isset($r[$res])) $r[$res]++;
            else $r['failed']++;
        }
        $r['ms'] = (int)round((microtime(true) - $t0) * 1000);
        return $r;
    }

    /**
     * 心跳（C37-02/C28-02）：每个循环都写 `_global_` 行（空批也写）。
     * last_beat_at 超 30s 判定 worker 不健康（契约 §4.1.3，不用 60s）。
     */
    public function beat(\PDO $pdo, string $workerId, int $batchNo, int $processedDelta, string $version = ''): void
    {
        $st = $pdo->prepare(
            'INSERT INTO tbl_print_worker_heartbeat
               (shop_code, worker_id, last_beat_at, last_batch_no, processed_total, version)
             VALUES (?, ?, NOW(), ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               last_beat_at = NOW(), last_batch_no = VALUES(last_batch_no),
               processed_total = processed_total + VALUES(processed_total), version = VALUES(version)');
        $st->execute(['_global_', $workerId, $batchNo, $processedDelta, $version]);
    }
}
