<?php

declare(strict_types=1);

namespace app\print;

/**
 * poll 兜底规划的**可终止执行器**（C47-03，C48-01/C48-02 根因修复）。
 *
 * 契约：poll 兜底单次**端到端 ≤ 2s**（wall-clock，从 poll 兜底入口算起，
 * 含 workerHealthy/acquireRateLimit 等前置检查、认领、规划、序列化、进程启停）。
 *
 * C48-01 根因链（探针实证，见 tasks.md §76）：
 *   ① PHP 在 Windows 上默认经 cmd.exe 包装层启动子进程 → `bypass_shell => true` 修复；
 *   ② 终止本身（TerminateProcess，0~20ms 生效）可靠，但**首个** OS 快照可能撞上
 *      表项滞留窗口（实测 8~112ms）——单次快照证明不了「已消失」；
 *   ③ tasklist 单次 470~650ms 且方差大：放进 2s 预算只容一次，慢环境下确认赶不上
 *      deadline → 只能报 terminated=0（§74 Codex 复验观察到的形态）。
 *
 * 修复方案（可证明的内核级证据，不依赖工具单次快照）：
 *   - 终止：`proc_terminate(9)`（bypass_shell 直连句柄 = TerminateProcess，内核原语）；
 *   - 证明：{@see OsProcProbe} 常驻 PowerShell 受控 helper 轮询 OS 进程表
 *     （单次 8~16ms）直到 GONE，并附带 `StartTime.Ticks` 实例身份（PID 复用可鉴别）；
 *   - `terminated=1` **只认 OS 级证据**（helper 确认 GONE，或 helper 不可用时
 *     tasklist 确认消失）；proc 句柄状态只作终止是否生效的辅助信号；
 *   - helper 不可用/确认超时 → terminated=0 + hard_ceiling_ms=0（fail-closed，
 *     绝不谎报）；
 *   - 终止升级（taskkill /F /T、POSIX 组杀）只在 proc 句柄仍存活时执行——
 *     本子进程实例未退出前 PID 不可能被复用，杜绝误杀无关进程。
 *
 * C48-02（2s 上界一致性）：
 *   - 绝对 deadline 从**入口时间戳**算起（调用方传入 poll 兜底入口的 t0）；
 *   - 为 kill / OS 确认 / proc_close / 文件清理预留 `KILL_RESERVE_MS`（500ms）：
 *     最迟 1500ms 发起终止；OS 确认子预算 {@see OS_CONFIRM_BUDGET_MS}=350ms，
 *     实测确认耗时 8~150ms，余量充足；
 *   - `hard_ceiling_ms` 只在「wall ≤ budget 且终止已获 OS 级确认（或正常结束）
 *     且临时文件清理完成」时报 budget，否则一律 0（unknown）。
 *
 * 无法使用时（`proc_open` 被禁、找不到 php CLI / yii 入口）：`isSupported()` 返回 false，
 * 调用方跳过兜底规划——宁可少一次兜底，也不在 Web 请求里跑无法中断的规划。
 */
final class FallbackSupervisor
{
    /** 契约：兜底单次端到端 ≤ 2s（含认领、规划、序列化、进程启停） */
    public const DEADLINE_MS = 2000;

    /** 等待子进程的轮询间隔（微秒） */
    public const POLL_INTERVAL_US = 20000;

    /** 终止信号发出后等待进程消失的上限（毫秒） */
    public const TERM_WAIT_MS = 1500;

    /** 先尝试 TerminateProcess 的快速等待；超时才退回 taskkill /T 杀整棵树 */
    public const KILL_FAST_WAIT_MS = 300;

    /**
     * C48-02：为 kill / OS 确认 / proc_close / 文件清理预留的毫秒数（最迟 budget-该值 发起终止）。
     * 取值依据（实测，见 tasks.md §76）：终止后 supervisor 收尾（确认 135~152ms + close/清理）
     * ~170ms，supervisor 返回后 HTTP/框架收尾 ~290ms → kill 线 1350 时总 wall ~1810ms，余量 ~190ms。
     */
    public const KILL_RESERVE_MS = 650;

    /** 终止发起后，OS 级确认（轮询进程表至 GONE）的子预算（毫秒） */
    public const OS_CONFIRM_BUDGET_MS = 350;

    /** C48-02：入口剩余预算低于该值时不再启动子进程（启动了也来不及做任何事） */
    public const MIN_RUN_BUDGET_MS = 200;

    /** 子进程入口（Yii console 动作） */
    public const CHILD_ROUTE = 'print-worker/fallback';

    private int $deadlineMs;

    /** @var OsProcProbe|null 惰性创建的 OS 级查询器（本轮生命周期内复用） */
    private ?OsProcProbe $probe = null;

    public function __construct(int $deadlineMs = self::DEADLINE_MS)
    {
        $this->deadlineMs = max(100, $deadlineMs);
    }

    public function __destruct()
    {
        if ($this->probe !== null) {
            $this->probe->stop();
            $this->probe = null;
        }
    }

    /** 当前配置下的硬上界（毫秒）；0 = 无法证明（unknown） */
    public function hardCeilingMs(): int
    {
        return $this->isSupported() ? $this->deadlineMs : 0;
    }

    /** 是否具备「可终止执行」的前提：php CLI + yii 入口 + proc_open */
    public function isSupported(): bool
    {
        return $this->phpBinary() !== '' && is_file($this->yiiEntry()) && $this->procOpenAvailable();
    }

    /** php CLI 可执行文件；空串 = 找不到（此时不支持受控执行） */
    public function phpBinary(): string
    {
        $env = getenv('PRINT_PHP_BINARY');
        if (is_string($env) && $env !== '') {
            // 运维开关：显式禁用受控执行（此时兜底规划整体跳过，绝不在请求里跑不可中断的活）
            if (in_array(strtolower($env), ['off', 'none', 'disable', '0'], true)) {
                return '';
            }
            if (@is_file($env)) {
                return $env;
            }
        }
        // 常规部署（php -S / CLI / 计划任务）：进程自身就是 php CLI
        if (in_array(PHP_SAPI, ['cli', 'cli-server', 'phpdbg'], true) && @is_file(PHP_BINARY)) {
            return PHP_BINARY;
        }
        // php-fpm / apache 模块：PHP_BINARY 不是 CLI，退回 PHP_BINDIR 下的 php
        $cand = rtrim((string)PHP_BINDIR, '/\\') . DIRECTORY_SEPARATOR
            . (PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php');
        if (@is_file($cand)) {
            return $cand;
        }
        return '';
    }

    public function yiiEntry(): string
    {
        return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'yii';
    }

    /**
     * OS 级 PID 存活查询（单次快照，tasklist 后端）。
     * 返回 true 表示「存活**或无法证明已死**」（fail-closed：证明不了就不当它死了）。
     * 注意：单次快照可能撞上终止后的表项滞留窗口（8~112ms），只能作兜底后端；
     * 生产路径的终止确认用 {@see OsProcProbe::confirmGone()} 轮询。
     */
    public static function isPidAlive(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }
        if (PHP_OS_FAMILY === 'Windows') {
            if (!function_exists('exec')) {
                return true;   // 无法查询 → 无法证明 → 按存活处理
            }
            $out = [];
            $rc = 1;
            @exec('tasklist /FI "PID eq ' . $pid . '" /FO CSV /NH 2>NUL', $out, $rc);
            if ($rc !== 0 && $out === []) {
                return true;   // tasklist 不可用/被策略阻止 → 无法证明
            }
            // CSV 行形如 "php.exe","23716","Console",...；按整字段匹配，避免 2371 误配 23716
            foreach ($out as $line) {
                if (preg_match('/"\s*' . $pid . '\s*"/', (string)$line)) {
                    return true;
                }
            }
            return false;
        }
        return function_exists('posix_kill') ? @posix_kill($pid, 0) : true;
    }

    /**
     * 独立的 OS 级「进程实例已消失」确认（供测试在 supervisor 返回后使用，无预算压力）。
     * 启动独立 helper（~300-650ms），轮询至 GONE / 身份变更 / deadline。
     * 返回 true = 有 OS 级证据证明原实例已消失；false = 到期仍存活；null = 查询通道故障。
     */
    public static function osConfirmGoneStandalone(
        int $pid,
        ?string $expectedIdentity = null,
        int $budgetMs = 5000
    ): ?bool
    {
        if ($pid <= 0) {
            return false;
        }
        if (!OsProcProbe::platformSupported()) {
            // POSIX：kill(0) 是充分的 OS 级查询
            if (PHP_OS_FAMILY !== 'Windows') {
                return !@posix_kill($pid, 0) ? true : false;
            }
            return null;
        }
        $probe = new OsProcProbe();
        try {
            if (!$probe->ensureStarted(microtime(true) + $budgetMs / 1000)) {
                return null;
            }
            $currentIdentity = $probe->identityOf($pid);   // 当前实例身份
            if ($currentIdentity === null) {
                $r = $probe->query($pid);
                if ($r['state'] === 'gone') {
                    return true;
                }
                if ($r['state'] === 'unknown') {
                    return null;
                }
                // alive 但拿不到身份：无法证明原实例是否已消失
                return false;
            }
            // 已知期望身份时必须按实例身份判定：同 PID 但 ticks 不同说明 PID 已被复用，
            // 原进程实例已经消失；仍以 confirmGone 处理 GONE 与身份变化。
            return $probe->confirmGone(
                $pid,
                $currentIdentity,
                microtime(true) + $budgetMs / 1000,
                $expectedIdentity
            );
        } finally {
            $probe->stop();
        }
    }

    /**
     * 在受控子进程里跑一次兜底规划，父请求最多等 budget（从 $entryT0 起算）。
     *
     * @param float|null $entryT0 poll 兜底**入口**的 microtime(true)（C48-02：
     *   workerHealthy/acquireRateLimit 等前置检查的耗时一并计入 2s 预算；null = 以本调用时刻为入口）。
     * @return array{
     *   supervised:int,supported:int,budget_ms:int,hard_ceiling_ms:int,wall_ms:int,
     *   timed_out:int,terminated:int,kill_ms:int,child_pid:int,child_exit:?int,
     *   child_identity:?string,os_backend:string,os_evidence:string,result:?array,error:string
     * }
     */
    public function run(string $shopCode, ?int $deadlineMs = null, ?float $entryT0 = null): array
    {
        $budget = max(100, $deadlineMs ?? $this->deadlineMs);
        $t0 = $entryT0 ?? microtime(true);
        $out = [
            'supervised'      => 1,
            'supported'       => 1,
            'budget_ms'       => $budget,
            'hard_ceiling_ms' => 0,     // 只有证明得了才填
            'wall_ms'         => 0,
            'timed_out'       => 0,
            'terminated'      => 0,
            'kill_ms'         => 0,
            'child_pid'       => 0,
            'child_exit'      => null,
            'child_identity'  => null,
            'os_backend'      => '',
            'os_evidence'     => '',
            'result'          => null,
            'error'           => '',
        ];
        $elapsedMs = static fn (): int => (int)round((microtime(true) - $t0) * 1000);

        $php = $this->phpBinary();
        $yii = $this->yiiEntry();
        if ($php === '' || !is_file($yii) || !$this->procOpenAvailable()) {
            $out['supported'] = 0;
            $out['error'] = 'supervisor_unavailable';
            return $out;                       // hard_ceiling_ms 保持 0（unknown）
        }

        // C48-02：入口已消耗掉大部分预算（前置检查过慢/重入）→ 不再启动子进程
        if ($elapsedMs() >= $budget - self::MIN_RUN_BUDGET_MS) {
            $out['wall_ms'] = $elapsedMs();
            $out['error'] = 'budget_exhausted';
            return $out;                       // hard_ceiling_ms 保持 0（unknown）
        }

        $resultFile = @tempnam(sys_get_temp_dir(), 'pfb_');
        if ($resultFile === false || $resultFile === '') {
            $out['supported'] = 0;
            $out['error'] = 'tempnam_failed';
            return $out;
        }
        $logFile = $resultFile . '.log';

        $descriptors = [
            0 => ['file', $this->nullDevice(), 'r'],
            1 => ['file', $logFile, 'a'],
            2 => ['file', $logFile, 'a'],
        ];
        $cmd = [
            $php,
            $yii,
            self::CHILD_ROUTE,
            '--shop=' . $shopCode,
            '--result=' . $resultFile,
        ];

        // C48-01：bypass_shell => true —— Windows 上跳过 cmd.exe 包装层，
        // proc 句柄直接持有真实 PHP 进程（proc_get_status / proc_terminate 才对得上）
        $proc = @proc_open($cmd, $descriptors, $pipes, dirname($yii), null, ['bypass_shell' => true]);
        if (!is_resource($proc)) {
            $this->cleanup($resultFile, $logFile);
            $out['supported'] = 0;
            $out['error'] = 'proc_open_failed';
            return $out;
        }

        $st = proc_get_status($proc);
        $pid = (int)($st['pid'] ?? 0);
        $out['child_pid'] = $pid;

        // 受控 helper 尽早启动（与子进程执行重叠）：超时路径的 OS 级确认依赖它。
        // 启动 deadline = 终止发起线——冷启动再慢也不允许把 kill 推迟过终止线；
        // 届时未就绪则确认退回 tasklist（fail-closed，可能因此报 0）。
        $killAtMs = $budget - self::KILL_RESERVE_MS;
        $probeReady = false;
        if (OsProcProbe::platformSupported()) {
            $this->probe = $this->probe ?? new OsProcProbe();
            $probeReady = $this->probe->ensureStarted(min($t0 + ($killAtMs - 50) / 1000, $t0 + $budget / 1000));
        }

        // C48-02：终止发起线 = budget - KILL_RESERVE_MS（为 kill/确认/close/清理预留收尾时间）。
        // 等待：wall-clock 到终止线即 kill（纯 PHP、慢查询、等锁一视同仁）。
        $timedOut = false;
        $closed = false;
        while (true) {
            $st = proc_get_status($proc);
            if (empty($st['running'])) break;
            if ($elapsedMs() >= $killAtMs) {
                $timedOut = true;
                break;
            }
            usleep(self::POLL_INTERVAL_US);
        }

        if ($timedOut) {
            $killT0 = microtime(true);
            $out['timed_out'] = 1;

            // 先捕获实例身份（StartTime.Ticks，PID 复用鉴别的依据；查不到只损失鉴别力）
            $identity = $probeReady ? $this->probe->identityOf($pid) : null;
            if ($identity !== null) {
                $out['child_identity'] = $identity;
                $out['os_evidence'] = 'identity_captured';
            }

            // ① 终止：TerminateProcess（内核原语，实测 0~20ms 生效）
            @proc_terminate($proc, 9);
            $procGone = $this->waitExit($proc, self::KILL_FAST_WAIT_MS);
            if (!$procGone) {
                // 句柄仍存活 ⇒ 实例未退出 ⇒ PID 必属本子进程，taskkill /T 不会误伤
                if (PHP_OS_FAMILY === 'Windows' && function_exists('exec')) {
                    @exec('taskkill /F /T /PID ' . $pid . ' 2>&1', $ignored, $rc);
                } elseif ($pid > 0 && function_exists('posix_kill')) {
                    @posix_kill(-$pid, 9);
                    @posix_kill($pid, 9);
                }
                $procGone = $this->waitExit($proc, self::TERM_WAIT_MS);
            }

            // ② OS 级证明：轮询进程表直到原实例消失（含 PID 复用鉴别），有独立子预算
            $confirmAbs = min($killT0 + self::OS_CONFIRM_BUDGET_MS / 1000, $t0 + $budget / 1000);
            $proved = false;
            if ($probeReady) {
                $out['os_backend'] = 'helper';
                $r = $this->probe->confirmGone($pid, $identity, $confirmAbs);
                if ($r === true) {
                    $proved = true;
                    $out['os_evidence'] = $out['os_evidence'] === 'identity_captured' && $identity !== null
                        ? 'helper_gone_identity' : 'helper_gone';
                } elseif ($r === false) {
                    $out['os_evidence'] = 'helper_still_alive_at_deadline';
                } else {
                    $out['os_evidence'] = 'helper_unknown';
                }
            }
            if (!$proved) {
                // helper 不可用/未证明 → tasklist 兜底（慢，可能赶不上 deadline → 如实报 0）
                $out['os_backend'] = $out['os_backend'] === '' ? 'tasklist' : $out['os_backend'] . '+tasklist';
                $tlDeadline = min($confirmAbs, microtime(true) + 0.4);
                if ($this->confirmGoneTasklist($pid, $tlDeadline)) {
                    $proved = true;
                    $out['os_evidence'] = $out['os_evidence'] === '' ? 'tasklist_gone' : $out['os_evidence'] . '+tasklist_gone';
                }
            }

            if ($procGone) {
                $st = proc_get_status($proc);
                $out['child_exit'] = isset($st['exitcode']) && (int)$st['exitcode'] >= 0
                    ? (int)$st['exitcode'] : null;
                @proc_close($proc);
                $closed = true;
            }
            // terminated 只认 OS 级证据；句柄状态不作为证明
            $out['terminated'] = $proved ? 1 : 0;
            if (!$proved) {
                $out['error'] = $out['error'] !== '' ? $out['error'] : 'terminate_failed';
            }
            $out['kill_ms'] = (int)round((microtime(true) - $killT0) * 1000);
        }

        if (!$closed) {
            $st = proc_get_status($proc);
            $out['child_exit'] = isset($st['exitcode']) && (int)$st['exitcode'] >= 0
                ? (int)$st['exitcode'] : null;
            @proc_close($proc);
        }

        // 子进程正常结束（未被杀）→ 读结果文件；被杀的写入可能不完整，忽略
        if (!$timedOut && is_file($resultFile)) {
            $raw = (string)@file_get_contents($resultFile);
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $out['result'] = $decoded;
            } else {
                $out['error'] = 'child_result_unparsable';
            }
        }

        $cleaned = $this->cleanup($resultFile, $logFile);
        // ---- C48-02 可证明性（三条件缺一不可，否则报 0=unknown）----
        //   ① 完整 wall（含 OS 确认、proc_close 与文件清理）≤ budget；
        //   ② 结局可判定：正常结束，或终止已获 OS 级证据确认；
        //   ③ 临时结果/日志文件清理完成。
        $out['wall_ms'] = $elapsedMs();
        $outcomeOk = $timedOut ? ($out['terminated'] === 1) : true;
        if ($out['wall_ms'] <= $budget && $outcomeOk && $cleaned) {
            $out['hard_ceiling_ms'] = $budget;
        }
        if ($timedOut && $out['terminated'] === 1 && !$cleaned) {
            $out['error'] = $out['error'] !== '' ? $out['error'] : 'cleanup_failed';
        }
        return $out;
    }

    /** 等待进程消失；true = 已退出 */
    private function waitExit($proc, int $ms): bool
    {
        $deadline = microtime(true) + $ms / 1000;
        while (microtime(true) < $deadline) {
            $st = proc_get_status($proc);
            if (empty($st['running'])) return true;
            usleep(10000);
        }
        return false;
    }

    /**
     * tasklist 兜底确认（轮询直到消失或超过 $absDeadline）。
     * tasklist 单次 ~450-650ms；确认赶不上 deadline 时如实返回 false（上层报 0）。
     * 注意：本方法不做 taskkill 升级——升级只允许发生在 proc 句柄仍存活的窗口内
     * （见 run()），此处 PID 可能已进入复用窗口，按 PID 强杀有误伤风险。
     */
    private function confirmGoneTasklist(int $pid, float $absDeadline): bool
    {
        if ($pid <= 0) {
            return false;
        }
        while (microtime(true) < $absDeadline) {
            if (!self::isPidAlive($pid)) {
                return true;
            }
            usleep(50000);
        }
        return false;
    }

    private function procOpenAvailable(): bool
    {
        if (!function_exists('proc_open')) return false;
        $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
        return !in_array('proc_open', $disabled, true);
    }

    private function nullDevice(): string
    {
        return PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    }

    /** 清理临时文件；返回是否两个文件都确认删除（C48-02 可证明性条件③） */
    private function cleanup(string $resultFile, string $logFile): bool
    {
        @unlink($resultFile);
        @unlink($logFile);
        clearstatcache(true, $resultFile);
        clearstatcache(true, $logFile);
        return !is_file($resultFile) && !is_file($logFile);
    }
}
