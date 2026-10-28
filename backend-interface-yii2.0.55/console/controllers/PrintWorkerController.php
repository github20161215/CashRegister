<?php

declare(strict_types=1);

namespace app\console\controllers;

use app\print\DirectDispatcher;
use app\print\OfflineTaskRecovery;
use app\print\PrintPlanConsumer;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Outbox 规划 worker（WP-04，M3；契约 §4.1.2/§4.1.3）。
 *
 * 用法：
 *   php yii print-worker/run                    # 常驻：每 --interval 秒一批
 *   php yii print-worker/run --batch=20 --interval=2
 *   php yii print-worker/run --once             # CI/测试：跑一批即退
 *
 * 部署（C27-04/C28-02）：每个后端实例一个全局 worker，服务其下所有门店；
 * 禁止按门店起多容器。SIGTERM 停止取新批，当前批处理完退出（租约 30s 自然回收）。
 *
 * 心跳（C37-02）：每个循环都写 `_global_` 行（空批也写）；last_beat_at 超 30s
 * 判定不健康，poll 兜底据此触发（§4.1.4）。
 *
 * 生产加固（§57.4，§58）：
 *  - 写库身份：认领/心跳/规划回写固定走主库 PDO（Connection::getMasterPdo()），
 *    显式不使用 getSlavePdo()——将来启用读写分离后 worker 也绝不落只读从库。
 *    （注：本版本 Yii2 Connection 只有 getMasterPdo()/getSlavePdo()，不存在 getPDO()；
 *    原实现 `getSlavePDO() ?: getPDO()` 因 `?:` 短路从未触发后者，无从库时行为正确，
 *    但启用读写分离后会静默落从库——此即 §57.4-1 要消除的隐患。）
 *  - 优雅停机：pcntl 可用（Linux 容器）时注册 SIGTERM/SIGINT 处理器，收到信号
 *    停止领取新批、完成当前批后以 0 退出；Windows 无 pcntl 扩展，提供
 *    PRINT_WORKER_STOP_AFTER_BATCH=<n> 环境钩子模拟同一停机路径（可自动化验证），
 *    强杀场景由 30s 租约自然回收兜底（契约 §4.1.3，不丢事件）。
 */
final class PrintWorkerController extends Controller
{
    /** 兜底子进程的目标门店（FallbackSupervisor 传入） */
    public $shop = '';

    /** 结果 JSON 输出路径（父进程读取；被杀时可能不存在或不完整） */
    public $result = '';

    /** 每批最多规划的事件数（≤100，契约单批总上限） */
    public $batch = 20;

    /** 批间隔秒（常驻模式） */
    public $interval = 2;

    /** 只跑一批即退出（CI/测试） */
    public $once = false;

    /** 优雅停机标志：SIGTERM/SIGINT（或测试钩子）置位后不再领取新批 */
    private static bool $stopRequested = false;

    /** 停机原因（worker_stop 日志用）：signal / stop_after_batch / once */
    private static string $stopReason = '';

    /**
     * 请求优雅停机（pcntl 信号处理器与测试钩子共用）：完成当前批后退出。
     * static 以便闭包捕获，幂等——首个信号决定 stop 原因。
     */
    public static function requestStop(string $reason = 'signal'): void
    {
        if (!self::$stopRequested) {
            self::$stopRequested = true;
            self::$stopReason = $reason;
        }
    }

    public function options($actionID): array
    {
        // C47-03：fallback 是「兜底子进程」入口，只接受 --shop/--result
        if ($actionID === 'fallback') {
            return ['shop', 'result'];
        }
        return ['batch', 'interval', 'once'];
    }

    public function actionRun(): int
    {
        // ---- §57.4-1：固定主库连接 ----
        // Connection::getMasterPdo() 返回主库 PDO；getSlavePdo() 在无从库时才回退主库，
        // 启用读写分离后会拿到只读从库——worker 的 FOR UPDATE 认领、心跳、
        // 规划回写都是写操作，必须显式主库。Planner/Consumer 均以 $pdo 注入，随之主库。
        $pdo = \Yii::$app->db->getMasterPdo();
        $consumer = new PrintPlanConsumer();
        $dispatcher = new DirectDispatcher();
        $recovery = new OfflineTaskRecovery();
        $workerId = (gethostname() ?: 'host') . ':' . getmypid();
        $version = 'm4-wp05';

        // ---- §57.4-2：优雅停机——注册 SIGTERM/SIGINT（pcntl 可用时） ----
        $pcntl = function_exists('pcntl_signal');
        if ($pcntl) {
            pcntl_async_signals(true);
            foreach ([SIGTERM, SIGINT] as $sig) {
                pcntl_signal($sig, static function (int $s) {
                    self::requestStop('signal');
                    // 立即记一条日志：容器编排层能确认信号已被接受
                    fwrite(STDERR, json_encode(
                        ['ts' => date('c'), 'event' => 'stop_signal_received', 'signal' => $s],
                        JSON_UNESCAPED_UNICODE
                    ) . "\n");
                });
            }
        }
        // 平台限制：Windows PHP 无 pcntl 扩展，SIGTERM 无法在进程内捕获；
        // 测试/开发环境提供与信号处理器同源的钩子（仅回归用，生产不设置）：
        //   PRINT_WORKER_PRESTOP=1            → 进入循环前已收到信号（§59.4-1 批前停机回归）
        //   PRINT_WORKER_SIGNAL_DURING_SLEEP=<n> → 第 n 批的间隔睡眠期间收到信号（§59.4-2 批间停机回归）
        //   PRINT_WORKER_STOP_AFTER_BATCH=<n> → 第 n 批完成后收到信号（当前批完成后退出）
        $stopAfterBatch = (int)getenv('PRINT_WORKER_STOP_AFTER_BATCH');
        $sigDuringSleep = (int)getenv('PRINT_WORKER_SIGNAL_DURING_SLEEP');
        if (getenv('PRINT_WORKER_PRESTOP')) {
            self::requestStop('signal');
        }

        // 启动先回收租约（C27-04）：claimed 且租约已过 → pending
        $recovered = $consumer->recoverExpiredLeases($pdo);
        if ($recovered > 0) {
            echo json_encode(['ts' => date('c'), 'event' => 'lease_recovered', 'count' => $recovered],
                JSON_UNESCAPED_UNICODE), "\n";
        }
        // 启动回收 direct 首轨 worker 认领（WP-05：intent 残留 → uncertain；零字节 → 转 cloud）
        $directRecovered = $dispatcher->recoverExpired($pdo);
        if ($directRecovered['recovered_uncertain'] + $directRecovered['recovered_cloud'] > 0) {
            echo json_encode(['ts' => date('c'), 'event' => 'direct_lease_recovered'] + $directRecovered,
                JSON_UNESCAPED_UNICODE), "\n";
        }

        $batchNo = 0;
        $total = 0;
        do {
            // ---- C43-01：批前停机检查（每轮领批之前必查）----
            // 信号可能在以下窗口到达：进入循环前（§59.3 复现场景）、批次间隔 sleep 中、
            // 批处理执行中。前两者必须在这里消化掉标志并直接退出——不领取新批，
            // 事件保持 pending；后者（批内到达）由 pcntl_signal_dispatch 消化，
            // 完成当前批后在本检查处退出。两种语义并存：
            //   ① 批内信号 → 完成当前批再退（不中断已认领事件的处理）；
            //   ② 批前/批间信号 → 不再领取新批（batches 不增长）。
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();   // 消化 sleep / 批处理期间到达的信号
            }
            if (self::$stopRequested) break;

            $batchNo++;
            $err = '';
            try {
                $r = $consumer->runBatch($pdo, $this->batch);
            } catch (\Throwable $e) {
                // 认领失败（连接抖动等）：本批作废，退避后继续，进程不退出
                $r = ['claimed' => 0, 'planned' => 0, 'skipped' => 0, 'backoff' => 0, 'failed' => 0, 'ms' => 0];
                $err = mb_substr($e->getMessage(), 0, 200);
            }
            $total += $r['claimed'];

            // ---- WP-05：direct 首轨执行（本批规划产生的 net 任务，attempts=0 者本类独占） ----
            // 与规划共用同一批大小与主库 PDO；失败不中断 worker（下一轮重试）。
            // 停机语义不变：批前检查（循环顶部）覆盖本段——信号在批内到达时，
            // direct 执行与规划一样完成当前批再退。
            $direct = ['claimed' => 0, 'done' => 0, 'cloud' => 0, 'uncertain' => 0, 'lost' => 0, 'ms' => 0];
            $directErr = '';
            if (!self::$stopRequested) {
                try {
                    $direct = $dispatcher->runBatch($pdo, $this->batch,
                        DirectDispatcher::CLAIM_PREFIX . $workerId);
                } catch (\Throwable $e) {
                    $directErr = mb_substr($e->getMessage(), 0, 200);
                }
            }
            // 心跳：每个循环都写，空批也写（C37-02）
            // 口径保持 M3（total_claimed / processed_total = 事件规划认领数）：direct 首轨计数
            // 走每批日志的 direct 字段与 direct_lease_recovered 事件，不改动 §57/§59 已验收口径。
            try {
                $consumer->beat($pdo, $workerId, $batchNo, $r['claimed'], $version);
            } catch (\Throwable $e) {
                $err = trim($err . ' | beat: ' . $e->getMessage(), ' |');
            }

            // ---- C44-06：原认领机长期离线回收（claimed>1h 且该机心跳缺失>10min → uncertain） ----
            // 不转派其他机器（可能已出纸），只进人工处置列表；worker 每轮顺带做，
            // 也可由 crontab 调 `php yii print-worker/recover` 独立执行。
            $offline = ['scanned' => 0, 'recovered' => 0];
            try {
                $offline = $recovery->recover($pdo, 50);
                if ($offline['recovered'] > 0) {
                    echo json_encode([
                        'ts' => date('c'), 'event' => 'agent_offline_recovered',
                        'count' => $offline['recovered'], 'ids' => $offline['ids'],
                    ], JSON_UNESCAPED_UNICODE), "\n";
                }
            } catch (\Throwable $e) {
                $err = trim($err . ' | offline_recover: ' . $e->getMessage(), ' |');
            }

            // stdout 单行 JSON 日志（C27-04：容器统一收集，禁止仅落本地文件）
            echo json_encode([
                'ts' => date('c'), 'batch' => $batchNo,
                'claimed' => $r['claimed'], 'planned' => $r['planned'], 'skipped' => $r['skipped'],
                'backoff' => $r['backoff'], 'failed' => $r['failed'], 'ms' => $r['ms'],
                'direct' => $direct, 'directErr' => $directErr,
                'offline' => ['scanned' => $offline['scanned'], 'recovered' => $offline['recovered']],
                'err' => $err,
            ], JSON_UNESCAPED_UNICODE), "\n";

            if ($this->once) {
                self::$stopReason = self::$stopReason !== '' ? self::$stopReason : 'once';
                break;
            }
            // 停机判定：信号（或测试钩子）置位 → 不再领取新批，当前批已完成
            //（此处 break 仅是快速路径；循环顶部的批前检查是权威关卡）
            if ($stopAfterBatch > 0 && $batchNo >= $stopAfterBatch) {
                self::requestStop('stop_after_batch');
            }
            if (self::$stopRequested) break;

            // 间隔睡眠拆成 1s 片，逐片响应信号（pcntl）/测试钩子，避免整段 sleep 卡住停机；
            // sleep 期间到达的信号由循环顶部的批前检查兜住（C43-01）
            $left = $this->interval;
            while ($left > 0 && !self::$stopRequested) {
                sleep(1);
                $left--;
                // 回归钩子：模拟信号在间隔睡眠期间到达（与 pcntl 处理器同走 requestStop('signal')）
                if ($sigDuringSleep > 0 && $batchNo >= $sigDuringSleep) {
                    self::requestStop('signal');
                    $sigDuringSleep = 0;
                }
                if (function_exists('pcntl_signal_dispatch')) {
                    pcntl_signal_dispatch();
                }
            }
        } while (true);

        echo json_encode([
            'ts' => date('c'), 'event' => 'worker_stop', 'reason' => self::$stopReason ?: 'loop_end',
            'batches' => $batchNo, 'total_claimed' => $total, 'pcntl' => $pcntl,
        ], JSON_UNESCAPED_UNICODE), "\n";
        return ExitCode::OK;
    }

    /**
     * 原认领机长期离线回收（C44-06，T-37）。
     *
     * 用法：php yii print-worker/recover        # 单次执行（crontab 可每小时跑）
     * 说明：worker 常驻时每轮也会顺带执行；本命令供「worker 未部署/需手工核查」场景。
     * 只把 claimed > 1h 且原机心跳缺失 > 10min 的任务置 uncertain，**不转派**。
     */
    public function actionRecover(): int
    {
        $pdo = \Yii::$app->db->getMasterPdo();
        $r = (new OfflineTaskRecovery())->recover($pdo);
        echo json_encode([
            'ts' => date('c'), 'event' => 'agent_offline_recovered',
            'scanned' => $r['scanned'], 'recovered' => $r['recovered'], 'ids' => $r['ids'],
        ], JSON_UNESCAPED_UNICODE), "\n";
        return ExitCode::OK;
    }

    /**
     * 兜底规划子进程入口（C47-03）。
     *
     * 用法：php yii print-worker/fallback --shop=SH-1027 --result=/tmp/x.json
     *
     * 只给 {@see \app\print\FallbackSupervisor} 调用：父请求（poll）按墙钟 2s 监控，
     * 超时直接 kill 本进程（连同进程树）。因此本命令**不做**自己的时限承诺，
     * 内部仍用 PollFallback 的协作式 deadline，尽量在被杀之前自然结束。
     *
     * 被 kill 时：已认领的事件保持 claimed（exec_state 不变），30s 租约到期后
     * 由 worker/poll 各自回收；MySQL 会回滚未提交事务，不会留下半成品计划。
     */
    public function actionFallback(): int
    {
        $shop = trim((string)$this->shop);
        $out = ['ok' => 0, 'error' => 'missing --shop'];

        if ($shop !== '') {
            $t0 = microtime(true);

            try {
                $fallback = new \app\print\PollFallback();
                $out = ['ok' => 1] + $fallback->run(\Yii::$app->db->getMasterPdo(), $shop);
            } catch (\Throwable $e) {
                $out = ['ok' => 0, 'error' => mb_substr($e->getMessage(), 0, 200)];
            }
            $out['child_ms'] = (int)round((microtime(true) - $t0) * 1000);
        }

        $json = (string)json_encode($out, JSON_UNESCAPED_UNICODE);
        if ((string)$this->result !== '') {
            @file_put_contents((string)$this->result, $json, LOCK_EX);
        }
        $this->stdout($json . "\n");
        return !empty($out['ok']) ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
    }
}
