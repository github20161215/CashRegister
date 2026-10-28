<?php

declare(strict_types=1);

namespace app\print;

/**
 * OS 级进程表查询器（C48-01 根因修复的可证明方案：受控 helper）。
 *
 * 背景（探针实证，见 tasks.md §76）：
 *   - `proc_terminate`（bypass_shell 直连句柄 = TerminateProcess）终止本身可靠（0~20ms 生效）；
 *   - 但终止后的**首个** OS 快照仍可能列出垂死进程（表项滞留窗口实测 8~112ms）；
 *   - 本机 PHP 无 COM / FFI；tasklist 单次 470~650ms 且方差大——放进 2s 预算只容一次，
 *     慢环境下确认赶不上 deadline 就只能报 terminated=0（Codex §74 观察到的形态）。
 *
 * 方案：启动一个**常驻 PowerShell 受控 helper**（一次性启动 ~300-650ms），之后每查询一次
 * OS 进程表只需 8~16ms——`Get-Process -Id X`（底层 NtQuerySystemInformation，即任务管理器
 * 同源数据），并附带 `StartTime.Ticks` 作为进程实例身份，可识别 PID 复用（同 PID 不同
 * 创建时刻 = 原实例已消失）。这是独立于 PHP proc 句柄的 OS 级证据。
 *
 * PowerShell 不可用/启动失败时，调用方退回 {@see FallbackSupervisor::isPidAlive()}（tasklist，
 * fail-closed）。本类所有故障路径都返回 unknown，绝不谎报。
 */
final class OsProcProbe
{
    /** 单次查询的等待上限（毫秒） */
    public const QUERY_TIMEOUT_MS = 2000;

    /** helper 启动等待 READY 的上限（毫秒） */
    public const STARTUP_TIMEOUT_MS = 4000;

    /** @var resource|null 常驻 helper 进程句柄 */
    private $proc = null;

    /** @var array<int, resource> [0=>stdin, 1=>stdout, 2=>stderr] */
    private array $pipes = [];

    private bool $startupFailed = false;

    public function __destruct()
    {
        $this->stop();
    }

    /** 是否值得尝试（仅 Windows；POSIX 用 posix_kill 语义即可，无需 helper） */
    public static function platformSupported(): bool
    {
        return PHP_OS_FAMILY === 'Windows' && function_exists('proc_open');
    }

    /**
     * 启动并预热 helper（幂等）。$absDeadline = 放弃时刻（microtime(true)）。
     * 返回 false = 启动失败（此后不再重试，调用方走 tasklist 兜底）。
     */
    public function ensureStarted(float $absDeadline): bool
    {
        if (!self::platformSupported() || $this->startupFailed) {
            return false;
        }
        if (is_resource($this->proc)) {
            return true;
        }
        if (microtime(true) >= $absDeadline) {
            return false;
        }
        $cmd = 'powershell -NoProfile -NonInteractive -ExecutionPolicy Bypass -EncodedCommand '
            . base64_encode(iconv('UTF-8', 'UTF-16LE', self::script()));
        $proc = @proc_open(
            $cmd,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true]
        );
        if (!is_resource($proc)) {
            $this->startupFailed = true;
            return false;
        }
        $this->proc = $proc;
        $this->pipes = $pipes;
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        // 等 READY（丢弃启动横幅等无关输出）
        $buf = '';
        $deadline = min($absDeadline, microtime(true) + self::STARTUP_TIMEOUT_MS / 1000);
        while (microtime(true) < $deadline) {
            $chunk = $this->readAvail($pipes[1], 100);
            if ($chunk === null) {
                break;                       // helper 已死
            }
            $buf .= $chunk;
            if (strpos($buf, 'READY') !== false) {
                return true;
            }
        }
        $this->stop();
        $this->startupFailed = true;
        return false;
    }

    /**
     * 查询一次 OS 进程表。
     * @return array{state:'alive'|'gone'|'unknown', ticks:?string}
     */
    public function query(int $pid): array
    {
        if (!is_resource($this->proc) || $pid <= 0) {
            return ['state' => 'unknown', 'ticks' => null];
        }
        if (!@fwrite($this->pipes[0], $pid . "\n")) {
            $this->stop();
            return ['state' => 'unknown', 'ticks' => null];
        }
        $buf = '';
        $deadline = microtime(true) + self::QUERY_TIMEOUT_MS / 1000;
        while (microtime(true) < $deadline) {
            $chunk = $this->readAvail($this->pipes[1], 20);
            if ($chunk === null) {
                break;                       // helper 死了
            }
            $buf .= $chunk;
            $lines = explode("\n", $buf);
            $last = array_pop($lines);       // 未完成的尾行放回
            foreach ($lines as $line) {
                $line = trim($line);
                if (strpos($line, 'ALIVE') === 0) {
                    $ticks = trim(substr($line, 5));
                    return ['state' => 'alive', 'ticks' => ($ticks !== '' && $ticks !== '?') ? $ticks : null];
                }
                if ($line === 'GONE') {
                    return ['state' => 'gone', 'ticks' => null];
                }
                // READY/BYE 等无关行忽略，继续等应答
            }
            $buf = $last;
        }
        $this->stop();
        return ['state' => 'unknown', 'ticks' => null];
    }

    /** 捕获进程实例身份（StartTime.Ticks）；null = 查不到（不影响后续，仅失去复用鉴别力） */
    public function identityOf(int $pid): ?string
    {
        $r = $this->query($pid);
        return $r['state'] === 'alive' ? $r['ticks'] : null;
    }

    /**
     * 轮询确认「该 PID 的**原进程实例**已从 OS 进程表消失」。
     *
     * @param string|null $identityTicks kill 前捕获的实例身份（StartTime.Ticks）；
     *   为 null 时退化为纯 PID 判断（GONE 即消失）。
     * @param string|null $expectedIdentity 独立复核时保存的原实例身份；非 null 时优先于
     *   $identityTicks，同 PID 不同 ticks 即视为原实例已消失。
     * @return bool|null true=已消失（OS 级证据）；false=到 deadline 仍存活；null=查询通道故障
     */
    public function confirmGone(
        int $pid,
        ?string $identityTicks,
        float $absDeadline,
        ?string $expectedIdentity = null,
        int $pollIntervalMs = 8
    ): ?bool
    {
        if (!is_resource($this->proc)) {
            return null;
        }
        $identityTicks = $expectedIdentity ?? $identityTicks;
        while (microtime(true) < $absDeadline) {
            $r = $this->query($pid);
            if ($r['state'] === 'gone') {
                return true;
            }
            if ($r['state'] === 'alive') {
                // 身份比对：同 PID 但创建时刻不同 = 原 PID 实例已消失（PID 被复用）
                if ($identityTicks !== null && $r['ticks'] !== null && $r['ticks'] !== $identityTicks) {
                    return true;
                }
                // 已有期望身份但当前实例创建时间不可读：无法证明原实例消失
                if ($expectedIdentity !== null && $r['ticks'] === null) {
                    return null;
                }
                usleep($pollIntervalMs * 1000);
                continue;
            }
            return null;                     // unknown
        }
        return false;
    }

    /** 结束 helper（幂等） */
    public function stop(): void
    {
        if (!is_resource($this->proc)) {
            return;
        }
        @fwrite($this->pipes[0], "EXIT\n");
        // 给 helper 一点时间自行退出，再关闭句柄
        $until = microtime(true) + 0.5;
        while (microtime(true) < $until) {
            $st = proc_get_status($this->proc);
            if (empty($st['running'])) {
                break;
            }
            $this->readAvail($this->pipes[1], 20);
            usleep(10000);
        }
        @proc_close($this->proc);
        $this->proc = null;
        $this->pipes = [];
    }

    /** 非阻塞读管道；返回 null = 管道已关闭（进程死亡） */
    private function readAvail($stream, int $waitMs): ?string
    {
        $r = [$stream];
        $w = null;
        $e = null;
        if (!stream_select($r, $w, $e, 0, $waitMs * 1000)) {
            return '';
        }
        $chunk = @fread($stream, 8192);
        if ($chunk === false || ($chunk === '' && feof($stream))) {
            return null;
        }
        return $chunk;
    }

    /** helper 的 PowerShell 脚本：READY 握手 + 每行一个 PID → ALIVE <StartTime.Ticks>|GONE */
    private static function script(): string
    {
        return <<<'PS'
[Console]::Out.WriteLine('READY'); [Console]::Out.Flush()
while ($true) {
  $line = [Console]::In.ReadLine()
  if ($null -eq $line -or $line -eq 'EXIT') { break }
  $q = [int]$line
  try {
    $p = Get-Process -Id $q -ErrorAction Stop
    try { [Console]::Out.WriteLine('ALIVE ' + $p.StartTime.Ticks) }
    catch { [Console]::Out.WriteLine('ALIVE ?') }
  } catch { [Console]::Out.WriteLine('GONE') }
  [Console]::Out.Flush()
}
[Console]::Out.WriteLine('BYE')
PS;
    }
}
