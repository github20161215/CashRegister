<?php

declare(strict_types=1);

namespace app\print;

/**
 * direct 首轨执行器（WP-05，M4；契约 §6.2/§16.9，P0 清单 §7）。
 *
 * 单执行方规则（R-5.1~R-5.4，写死）：
 *   - 本类（由 print-worker 调用）只认领 **direct 门店 & route='net' & status='pending'
 *     & attempts=0** 的首轨任务（direct = 门店 print_mode ≠ 'cloud'）；
 *   - attempts ≥ 1 的 pending 任务只归门店 agent poll（已转 cloud 语义）；
 *   - 两侧条件互斥且并集完备，worker 与 poll 不可能同时恢复同一任务；
 *   - poll 侧排除条件为 NOT (direct & route=net & status=pending & attempts=0)，
 *     与本类认领条件严格互补。
 *
 * 失败分阶段（T-30/T-32，契约 §6.2）：
 *   - connect 未建立 / 已建立但零字节写出 → 确定失败：**原任务行**重置 pending
 *     （attempts+1、claimed_by=''、exec_state='none'、last_error 结构化前缀）→ 转 cloud；
 *     禁止 INSERT 新行（C38-05：任务表无 error_code 列，分类写 last_error 前缀）；
 *   - 已写部分字节 / 写超时 / 写完无响应 → 结果不确定：置 uncertain（终态），
 *     禁止转队列、禁止自动重试；
 *   - 全部字节写出且无超时 → done。
 *
 * 写前意图（R-5.6，C38-02）：connect 成功后、写首个字节之前置 exec_state='intent'
 * （仅服务端同事务 UPDATE；本地台账属收银端 PrintAgent，服务端不可访问）。
 * 崩溃恢复语义：recoverExpired() 中 exec_state='intent' 的租约过期行 → 保留 intent
 * 转 uncertain（禁止当作可直发重试，否则半截票重复出纸）；无 intent（connect 阶段
 * 崩溃，零字节）→ 重置 pending 转 cloud，exec_state 清回 none。
 *
 * 任务不变式（T-30/T-32 断言）：全程该事件对应任务始终只有 1 行
 * （SELECT COUNT(*) FROM tbl_print_tasks WHERE event_id=? = 1）。
 *
 * 本类 PDO 直连（与 PrintPlanner/PrintPlanConsumer 一致，console / smoke 共用），
 * 事务无关、无 Yii 依赖。
 */
final class DirectDispatcher
{
    /** direct 任务认领租约（秒）：claimed 且过期可被本类 recoverExpired() 回收 */
    public const LEASE_SECONDS = 60;

    /** TCP 连接超时（秒） */
    public const CONNECT_TIMEOUT = 3;

    /** 写超时（秒）：与 legacy sendToNetPrinter 的 stream_set_timeout 一致 */
    public const WRITE_TIMEOUT = 5;

    /** claimed_by 前缀：worker 认领的行与 agent 认领（机器码）互不干扰 */
    public const CLAIM_PREFIX = 'worker:';

    /** 写超时（秒）；构造可注入，仅供测试缩短等待 */
    private int $writeTimeout;

    public function __construct(int $writeTimeout = self::WRITE_TIMEOUT)
    {
        $this->writeTimeout = max(1, $writeTimeout);
    }

    /**
     * 启动/每轮回收：本类认领（claimed_by LIKE 'worker:%'）且租约已过的行。
     *   - exec_state='intent'（connect 成功后崩溃，可能已写字节）→ 保留 intent 转 uncertain；
     *   - 无 intent（connect 阶段崩溃，确定零字节）→ 重置 pending 转 cloud，exec_state='none'。
     * agent 认领的行（claimed_by=机器码）不在此回收——归 poll 限原机恢复（WP-06）。
     *
     * @return array {recovered_uncertain: int, recovered_cloud: int}
     */
    public function recoverExpired(\PDO $pdo): array
    {
        $out = ['recovered_uncertain' => 0, 'recovered_cloud' => 0];
        $st = $pdo->query(
            "SELECT id, exec_state FROM tbl_print_tasks
              WHERE status = 'claimed'
                AND claimed_by LIKE '" . self::CLAIM_PREFIX . "%'
                AND lease_until IS NOT NULL AND lease_until < NOW()");
        $rows = $st->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            if ((string)$r['exec_state'] === 'intent') {
                // ② 已写字节后崩溃：结果不确定，禁止重试（契约 §6.2 / C38-02）
                $u = $pdo->prepare(
                    "UPDATE tbl_print_tasks
                        SET status = 'uncertain',
                            last_error = CONCAT('error_code:worker_intent_orphan|租约过期仍处 intent（疑似崩溃），转人工确认'),
                            lease_until = NULL
                      WHERE id = ? AND status = 'claimed' AND exec_state = 'intent'");
                $u->execute([(int)$r['id']]);
                $out['recovered_uncertain'] += $u->rowCount();
            } else {
                // ① connect 阶段崩溃：确定零字节，转 cloud（原行重置，禁止 INSERT）
                $c = $pdo->prepare(
                    "UPDATE tbl_print_tasks
                        SET status = 'pending', attempts = attempts + 1,
                            claimed_by = '', claimed_at = NULL, lease_until = NULL,
                            exec_state = 'none',
                            last_error = 'error_code:worker_lease_expired|worker 崩溃回收（零字节）'
                      WHERE id = ? AND status = 'claimed' AND exec_state <> 'intent'");
                $c->execute([(int)$r['id']]);
                $out['recovered_cloud'] += $c->rowCount();
            }
        }
        return $out;
    }

    /**
     * 认领一批 direct 首轨任务（SKIP LOCKED）：
     * route='net' AND status='pending' AND attempts=0，且门店 print_mode ≠ 'cloud'
     * （tbl_shop_settings 无 cloud 记录即视为 direct，与 printModeIsCloud 缺省 direct 一致）。
     *
     * @param string|null $shopCode 仅测试用：限定单店（生产不传 = 服务所有门店）
     * @return array 认领的任务行
     */
    public function claimBatch(\PDO $pdo, int $limit, string $workerTag, ?string $shopCode = null): array
    {
        $limit = max(1, min(100, $limit));
        $shopCond = $shopCode !== null ? ' AND shop_code = :shop' : '';
        $claimed = [];
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare(
                "SELECT id, shop_code, doc_type, ref, event_id, target_ip, target_port, copies, payload
                   FROM tbl_print_tasks
                  WHERE route = 'net'
                    AND status = 'pending'
                    AND attempts = 0
                    {$shopCond}
                    AND shop_code NOT IN (
                        SELECT shop_code FROM tbl_shop_settings
                         WHERE skey = 'print_mode' AND svalue = 'cloud')
                  ORDER BY id ASC
                  LIMIT {$limit}
                  FOR UPDATE SKIP LOCKED");
            $params = $shopCode !== null ? [':shop' => $shopCode] : [];
            $st->execute($params);
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC);
            $upd = $pdo->prepare(
                "UPDATE tbl_print_tasks
                    SET status = 'claimed', claimed_by = ?, claimed_at = NOW(),
                        lease_until = DATE_ADD(NOW(), INTERVAL " . self::LEASE_SECONDS . " SECOND)
                  WHERE id = ?");
            foreach ($rows as $r) {
                $upd->execute([$workerTag, (int)$r['id']]);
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
     * 执行单个已认领的 direct 任务，按写前/写后阶段分类落终态。
     * @return string 'done'|'cloud'|'uncertain'|'lost'（lost=认领被抢，跳过）
     */
    public function processTask(\PDO $pdo, array $row, string $workerTag): string
    {
        $id = (int)$row['id'];

        // 防御性重锁：确认仍由本 worker 认领（租约回收/其他实例竞态防护）
        $chk = $pdo->prepare(
            "SELECT id FROM tbl_print_tasks
              WHERE id = ? AND status = 'claimed' AND claimed_by = ?");
        $chk->execute([$id, $workerTag]);
        if (!$chk->fetchColumn()) {
            return 'lost';
        }

        $ip = (string)$row['target_ip'];
        $port = (int)$row['target_port'];
        $bytes = base64_decode((string)$row['payload'], true);
        if ($bytes === false || $bytes === '') {
            // 载荷非法：确定失败零出纸，重置转 cloud（agent 侧按 E_PAYLOAD 校验终态）
            return $this->resetToCloud($pdo, $id, 'error_code:payload_invalid|base64 解码失败或为空');
        }
        // 份数（2026-11-19）：与 PrintAgent 的 net 分支同口径——打印机自身不做份数，
        // 由服务端把同一字节流重复投递。缺这一步时档口规则 copies=2 实际只出一张。
        $copies = max(1, min(5, (int)($row['copies'] ?? 1)));
        if ($copies > 1) $bytes = str_repeat($bytes, $copies);

        // ---- 阶段 1：connect（未建立 = 确定失败零字节）----
        $errno = 0;
        $errstr = '';
        $fp = @fsockopen($ip, $port, $errno, $errstr, self::CONNECT_TIMEOUT);
        if (!$fp) {
            return $this->resetToCloud($pdo, $id,
                'error_code:net_unreachable|' . ($errstr !== '' ? $errstr : '网络不可达') . "（errno={$errno}）");
        }

        // ---- R-5.6 写前意图：connect 成功、写首字节之前（仅服务端 UPDATE）----
        $intent = $pdo->prepare(
            "UPDATE tbl_print_tasks SET exec_state = 'intent'
              WHERE id = ? AND status = 'claimed' AND claimed_by = ?");
        $intent->execute([$id, $workerTag]);
        if ($intent->rowCount() === 0) {
            fclose($fp);
            return 'lost';
        }

        // ---- 阶段 2：写字节（分阶段判定 T-30/T-32）----
        stream_set_timeout($fp, $this->writeTimeout);
        $total = strlen($bytes);
        $sent = 0;
        while ($sent < $total) {
            $n = @fwrite($fp, substr($bytes, $sent));
            if ($n === false || $n === 0) break;
            $sent += $n;
        }
        @fflush($fp);
        $meta = stream_get_meta_data($fp);
        @fclose($fp);

        switch (self::classifyOutcome($sent, $total, !empty($meta['timed_out']))) {
            case 'cloud':
                // 已写 0 字节即失败 → 确定失败（零字节）
                return $this->resetToCloud($pdo, $id, 'error_code:net_write_failed|连接已建立但零字节写出');
            case 'uncertain_partial':
                // 已写部分字节 → 结果不确定：禁止转队列、禁止自动重试
                return $this->markUncertain($pdo, $id,
                    "error_code:net_write_timeout|已写 {$sent}/{$total} 字节后中断");
            case 'uncertain_timeout':
                // 写完但响应超时 → 结果不确定
                return $this->markUncertain($pdo, $id,
                    'error_code:net_post_write_timeout|字节已写完但打印机响应超时');
            default:
                return $this->markDone($pdo, $id, $workerTag);
        }
    }

    /**
     * 写阶段结果分类（T-30/T-32 判定的唯一实现；纯函数，供单测与 processTask 共用）：
     *   - 已写 0 字节（是否超时无关）→ 'cloud'（确定失败，原行重置转 cloud）；
     *   - 已写部分字节（含写超时中断）→ 'uncertain_partial'；
     *   - 全部字节写完但流超时（写完无响应）→ 'uncertain_timeout'；
     *   - 全部字节写完且无超时 → 'done'。
     *
     * 说明：Windows 回环缓冲可吸收数 MB 写入，"写阻塞超时"在该平台难以稳定构造，
     * 故本分类函数同时作为可确定性验证的判定契约（见 scripts/test_direct_dispatcher.php）。
     */
    public static function classifyOutcome(int $sent, int $total, bool $timedOut): string
    {
        if ($sent <= 0) return 'cloud';
        if ($sent < $total) return 'uncertain_partial';
        if ($timedOut) return 'uncertain_timeout';
        return 'done';
    }

    /**
     * 跑一批 direct 首轨任务。
     * @param string|null $shopCode 仅测试用：限定单店（生产不传 = 服务所有门店）
     * @return array ['claimed'=>n, 'done'=>n, 'cloud'=>n, 'uncertain'=>n, 'lost'=>n, 'ms'=>耗时]
     */
    public function runBatch(\PDO $pdo, int $limit, string $workerTag, ?string $shopCode = null): array
    {
        $t0 = microtime(true);
        $r = ['claimed' => 0, 'done' => 0, 'cloud' => 0, 'uncertain' => 0, 'lost' => 0, 'ms' => 0];
        $rows = $this->claimBatch($pdo, $limit, $workerTag, $shopCode);
        $r['claimed'] = count($rows);
        foreach ($rows as $row) {
            $res = $this->processTask($pdo, $row, $workerTag);
            if (isset($r[$res])) $r[$res]++;
            else $r['lost']++;
        }
        $r['ms'] = (int)round((microtime(true) - $t0) * 1000);
        return $r;
    }

    /** 确定失败（零字节）：原任务行重置 pending 转 cloud（attempts+1，exec_state 清回 none）。禁止 INSERT。 */
    private function resetToCloud(\PDO $pdo, int $id, string $lastError): string
    {
        $st = $pdo->prepare(
            "UPDATE tbl_print_tasks
                SET status = 'pending', attempts = attempts + 1,
                    claimed_by = '', claimed_at = NULL, lease_until = NULL,
                    exec_state = 'none', last_error = ?
              WHERE id = ?");
        $st->execute([mb_substr($lastError, 0, 250), $id]);
        return 'cloud';
    }

    /** 结果不确定：uncertain 终态。保留 exec_state='intent'（人工处置依据），禁止自动重试。 */
    private function markUncertain(\PDO $pdo, int $id, string $lastError): string
    {
        $st = $pdo->prepare(
            "UPDATE tbl_print_tasks
                SET status = 'uncertain', last_error = ?, lease_until = NULL
              WHERE id = ?");
        $st->execute([mb_substr($lastError, 0, 250), $id]);
        return 'uncertain';
    }

    /** 全部字节写出且无超时：done（exec_state 由执行方覆盖为 done，无残留）。 */
    private function markDone(\PDO $pdo, int $id, string $workerTag): string
    {
        $st = $pdo->prepare(
            "UPDATE tbl_print_tasks
                SET status = 'done', done_at = NOW(), exec_state = 'done', last_error = '',
                    lease_until = NULL
              WHERE id = ? AND status = 'claimed' AND claimed_by = ?");
        $st->execute([$id, $workerTag]);
        return 'done';
    }
}
