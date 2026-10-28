<?php

declare(strict_types=1);

namespace app\print;

/**
 * 原认领机长期离线回收（C44-06，契约 §8.4.2 / T-37）。
 *
 * 场景：local/net 任务被某台收银机认领（status=claimed）后，该机断电/重装/换机，
 * 永远不会再 poll，也不会 ack —— 任务会永久停在 claimed，既不重试也不进人工处置列表。
 *
 * 规则（严格，不转派）：
 *   ① 仅处理 `status='claimed'` 且 `claimed_by` 非空、非 worker 首轨行（`worker:` 前缀归
 *      DirectDispatcher::recoverExpired 的 30s 租约回收）；
 *   ② 任务认领时间超 CLAIM_AGE_MINUTES（60 分钟）；
 *   ③ 且 `tbl_print_agent_heartbeat` 中该 (shop_code, machine_code) 无 10 分钟内的心跳；
 *   ④ 命中 → `status='uncertain'`、`exec_state='uncertain'`、`last_error=error_code:E_AGENT_OFFLINE|…`。
 *
 * **不转派其他机器**：本机可能已经出纸（只差 ack），转派等于重复出纸；
 * uncertain 是唯一安全出口，由人工在 print-task-list 里处置（printed / not_printed）。
 *
 * 未绑定心跳表的历史机器（升级前就已认领）同样命中 —— 缺行即视为「心跳缺失」。
 */
final class OfflineTaskRecovery
{
    /** 认领机心跳缺失阈值（分钟） */
    public const AGENT_OFFLINE_MINUTES = 10;

    /** 任务认领时长阈值（分钟）：太新的认领可能只是网络抖动，先不动 */
    public const CLAIM_AGE_MINUTES = 60;

    /** 单轮最多处理条数 */
    public const MAX_PER_RUN = 100;

    public const ERROR_CODE = 'E_AGENT_OFFLINE';

    /**
     * 回收一批长期离线的 claimed 任务。
     * @return array{scanned:int,recovered:int,ids:int[]}
     */
    public function recover(\PDO $pdo, int $limit = self::MAX_PER_RUN): array
    {
        $limit = max(1, min(500, $limit));

        $scan = $pdo->prepare(
            "SELECT id FROM tbl_print_tasks t
              WHERE t.status = 'claimed'
                AND t.claimed_by <> ''
                AND t.claimed_by NOT LIKE 'worker:%'
                AND t.claimed_at IS NOT NULL
                AND t.claimed_at < DATE_SUB(NOW(), INTERVAL " . self::CLAIM_AGE_MINUTES . " MINUTE)
                AND NOT EXISTS (
                    SELECT 1 FROM tbl_print_agent_heartbeat h
                     WHERE h.shop_code = t.shop_code
                       AND h.machine_code = t.claimed_by
                       AND h.last_beat_at > DATE_SUB(NOW(), INTERVAL " . self::AGENT_OFFLINE_MINUTES . " MINUTE))
              ORDER BY t.id ASC
              LIMIT {$limit}");
        $scan->execute();
        $ids = array_map('intval', $scan->fetchAll(\PDO::FETCH_COLUMN));
        if ($ids === []) {
            return ['scanned' => 0, 'recovered' => 0, 'ids' => []];
        }

        $in = implode(',', array_fill(0, count($ids), '?'));
        $upd = $pdo->prepare(
            "UPDATE tbl_print_tasks
                SET status = 'uncertain', exec_state = 'uncertain', lease_until = NULL,
                    last_error = ?
              WHERE id IN ({$in}) AND status = 'claimed'");
        // last_error 前缀结构化（C38-05）：error_code:E_AGENT_OFFLINE|<说明>
        $upd->execute(array_merge([
            'error_code:' . self::ERROR_CODE . '|原认领机心跳缺失 > '
                . self::AGENT_OFFLINE_MINUTES . 'min 且认领 > ' . self::CLAIM_AGE_MINUTES
                . 'min，禁止转派（可能已出纸），转人工确认',
        ], $ids));

        return ['scanned' => count($ids), 'recovered' => $upd->rowCount(), 'ids' => $ids];
    }
}
