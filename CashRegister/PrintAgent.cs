using System;
using System.Collections.Generic;
using System.Linq;
using System.Text.Json;
using System.Threading;
using System.Threading.Tasks;

namespace CashRegister
{
    // ==================== DTOs（与后端 PrintTaskTrait 对应） ====================

    /// <summary>poll 响应</summary>
    public class PrintTaskPollResponse
    {
        public bool Success { get; set; }
        public int Code { get; set; }                // 401=未授权的设备或会话已失效（AuthGate deny）
        public PrintTaskPollData? Data { get; set; }
    }

    public class PrintTaskPollData
    {
        public List<PrintTaskItem> Tasks { get; set; } = new();
        public List<PrintProbeItem> Probe { get; set; } = new();
        public string? ServerTime { get; set; }
    }

    public class PrintTaskItem
    {
        public int Id { get; set; }
        public string Route { get; set; } = "net";
        public string Ip { get; set; } = "";
        public int Port { get; set; } = 9100;
        public int PrinterId { get; set; }
        public string LocalName { get; set; } = "";
        public string DocType { get; set; } = "";
        /// <summary>escpos_raw=base64 字节流（net）/ receipt_json=结构化票面明文 JSON（local，C38-04）</summary>
        public string Payload { get; set; } = "";
        /// <summary>载荷格式（C38-04；poll 下发，先于任何解码判断，R-8.6）</summary>
        public string PayloadFormat { get; set; } = "escpos_raw";
        /// <summary>载荷结构版本（C38-04；超 PrintPayloadGuard.MaxSupportedPayloadVersion → failed）</summary>
        public int PayloadVersion { get; set; } = 1;
        public int Copies { get; set; } = 1;
        /// <summary>
        /// 本次认领是第几次尝试（服务端 poll 下发，首次为 1）。
        /// 仅写台账审计，不参与出纸/幂等判断；旧服务端未下发时按 1 兼容。
        /// </summary>
        public int Attempts { get; set; } = 1;
    }

    public class PrintProbeItem
    {
        public int PrinterId { get; set; }
        public string Ip { get; set; } = "";
        public int Port { get; set; } = 9100;
    }


    /// <summary>
    /// 收银端打印代理：后端上云后，网络打印机的投递动作从云端移交本机。
    /// 每 3 秒轮询后端拉取待打印任务 → 本地 TCP 9100 透传 → 回传结果。
    /// 设计依据：docs/print-agent-design.html
    ///
    /// 依赖注入（C44-07）：服务端接口 <see cref="IPrintAgentApi"/>、字节投递
    /// <see cref="IPrintTransport"/>、本地台账 <see cref="IPrintLedgerStore"/> 均可替换，
    /// 以便对「执行顺序 / 确定失败重试 / 不可重试错误 / 损坏台账 / ack 丢失」做真实回归。
    /// 生产构造：<see cref="Start"/>（ApiClient + TCP 9100 + 文件台账）。
    /// </summary>
    internal sealed partial class PrintAgent
    {
        // 轮询间隔（毫秒）
        private const int POLL_INTERVAL = 3000;
        // 任务认领租约（秒）：与服务端 PRINT_TASK_LEASE 对齐（台账 intent 超此值即判定 ack 丢失）
        private const int TASK_LEASE_SECONDS = 60;
        // 单轮最多补发的待确认 ack 条数（防极端积压时一轮打满网络）
        private const int MAX_PENDING_ACKS = 50;
        // C46-02：outbox 容量预留——留给「本轮已领取任务」的结局登记。
        // 达到 (容量 - 预留) 即暂停领取/打印，保证任何已出纸的任务都能落一条待发 ack。
        private const int ACK_OUTBOX_HEADROOM = 20;

        private readonly IPrintAgentApi _api;
        private readonly IPrintTransport _transport;
        private readonly IPrintLedgerStore _ledger;
        private System.Threading.Timer? _timer;
        private int _running = 0; // 0=空闲 1=执行中（防重入）

        /// <summary>
        /// 未能持久化的待发 ack（C46-03）：QueueAck 失败（outbox 满 / 台账不可写）时
        /// 结局不能静默丢，先留在内存，下一 tick 与持久 outbox 合并补发。
        /// </summary>
        private readonly Dictionary<long, PrintAckOutboxItem> _memAcks = new();
        /// <summary>
        /// C47-04：台账「写不进待发 ack」的降级标记。首次出现 QueueAck 失败（outbox 满 /
        /// 台账不可写）即置位，**立即停止领取与打印**——只存在内存里的结局进程一崩就没了，
        /// 不允许继续累积；等内存待发重新落盘或补发成功后才自动解除。
        /// </summary>
        private bool _ackPersistDegraded;

        /// <summary>上一次 tick 是否因 outbox 接近容量 / 持久化降级而暂停（诊断/日志用）</summary>
        internal bool AckBacklogPaused { get; private set; }
        /// <summary>内存待发 ack 条数（C46-03：QueueAck 失败时的兜底通道，测试/诊断用）</summary>
        internal int InMemoryAckCount => _memAcks.Count;
        /// <summary>C47-04：是否处于「结局写不进台账」的安全暂停态（测试/诊断用）</summary>
        internal bool AckPersistDegraded => _ackPersistDegraded;

        /// <summary>会话失效（AuthGate code=401）：触发一次后自动暂停轮询，待登录/绑定成功后由宿主调 Resume() 恢复</summary>
        public event Action? SessionExpired;

        private PrintAgent(IPrintAgentApi api, IPrintTransport transport, IPrintLedgerStore ledger)
        {
            _api = api;
            _transport = transport;
            _ledger = ledger;
        }

        /// <summary>
        /// 测试/诊断入口（C44-07）：注入可替换依赖，不启动计时器，由调用方显式 Tick。
        /// 生产入口 Start() 在 PrintAgent.Start.cs（依赖 ApiClient，测试工程不链接）。
        /// </summary>
        internal static PrintAgent CreateForTest(IPrintAgentApi api, IPrintTransport transport, IPrintLedgerStore ledger)
            => new PrintAgent(api, transport, ledger);

        private void StartTimer()
        {
            // 立即跑一轮，之后每 3 秒触发
            _timer = new System.Threading.Timer(
                callback: _ => { _ = TickAsync(); },
                state: null,
                dueTime: 1000,           // 启动 1 秒后首次执行
                period: POLL_INTERVAL);
        }

        public void Stop()
        {
            _timer?.Dispose();
            _timer = null;
        }

        /// <summary>恢复轮询（登录/绑定成功后调用；若在运行则无操作）</summary>
        public void Resume()
        {
            if (_timer != null) return;
            StartTimer();
        }

        /// <summary>测试入口：显式跑一轮 poll→执行→ack</summary>
        internal Task TickOnceAsync() => TickAsync();

        /// <summary>单轮：poll → 逐条执行 → 批量 ack</summary>
        private async Task TickAsync()
        {
            // 防重入：上一轮还没跑完就跳过（网络慢时不叠加）
            if (Interlocked.CompareExchange(ref _running, 1, 0) != 0)
                return;

            try
            {
                // 0. 先补发上轮未确认的 ack（C45-01/C45-02）。
                //    必须在 poll 之前：服务端在 ack 落库前会一直把任务算作 claimed，
                //    先补发能让「已出纸」尽快变成服务端可见的 done。
                await FlushPendingAcksAsync();

                // 0.5 C46-02/C47-04：待确认 ack 接近容量，或结局已写不进台账 → **暂停领取/打印**。
                //     继续 poll 只会再领回任务、再产生无处安放的结局（旧 ack 被丢 → 永久 claimed）。
                //     C47-02：暂停期间**仍要定时刷新逐机心跳**——否则本机明明在线，却因心跳超过
                //     10min 而被 OfflineTaskRecovery 批量判 uncertain（可自动确认的结果被迫人工处置）。
                if (AckBacklogNearCapacity() || _ackPersistDegraded)
                {
                    AckBacklogPaused = true;
                    System.Diagnostics.Debug.WriteLine(
                        "[PrintAgent] 待确认 ack 积压/持久化降级（待发 " + PendingAckCount() + "/" + _ledger.AckCapacity
                        + (_ackPersistDegraded ? "，台账写入已降级" : "")
                        + "），本轮暂停领取/打印，仅刷新心跳并优先补发");
                    await SendHeartbeatAsync();
                    return;
                }
                AckBacklogPaused = false;

                // 1. poll 拉取任务 + 探测清单
                PrintTaskPollResponse? pollResp;
                try
                {
                    pollResp = await _api.PollAsync(5);
                }
                catch (Exception ex)
                {
                    System.Diagnostics.Debug.WriteLine("[PrintAgent] poll 失败: " + ex.Message);
                    return;
                }

                if (pollResp?.Success != true || pollResp.Data == null)
                {
                    // 会话失效（未绑定/未登录/token 过期或被顶）：暂停轮询，避免每 3 秒空撞鉴权刷日志；
                    // 由宿主跳登录页，登录/绑定成功后 Resume() 恢复
                    if (pollResp != null && pollResp.Code == 401)
                    {
                        Stop();
                        SessionExpired?.Invoke();
                    }
                    return;
                }

                var data = pollResp.Data;
                var results = new List<PrintAckResult>();
                var probeResults = new List<object>();
                var processed = new HashSet<long>();

                // 2. 逐条执行打印任务
                //    顺序（WP-08，R-8.6/C28-01，不可颠倒）：
                //    ① 校验 payloadVersion → ② 查本地台账（done 直接 ack）→ ③ 写 intent（本地台账+服务端）
                //    → ④ 按 payloadFormat 分支执行 → ⑤ 按结局写台账 → ⑥ ack(execState)
                foreach (var t in data.Tasks)
                {
                    // C47-04：本轮已出现「结局写不进台账」→ 立即停止后续出纸。
                    // 未处理的任务保持 claimed（exec_state 仍是 none），30s 租约到期后由本机重新领取，
                    // 不会丢任务；继续打印只会制造更多只存在内存里的结局。
                    if (_ackPersistDegraded)
                    {
                        System.Diagnostics.Debug.WriteLine(
                            "[PrintAgent] 台账持久化降级：停止本轮剩余任务打印，task=" + t.Id + " 保持 claimed 待租约回收");
                        break;
                    }
                    processed.Add(t.Id);
                    var r = await ExecuteTaskAsync(t);
                    results.Add(r);
                    // C47-04：**每条结局产生后立刻**落盘（不是攒到批末）——否则「第 2 条打印时
                    // 第 1 条结局还只在内存」，进程崩溃就丢；也让本轮能立刻感知台账不可写。
                    PersistAck(r);
                }

                // 2.5 台账对账（T-33）：超租约仍停留 intent 且本轮未被 poll 下发的任务 →
                //     ack uncertain，不自动重打（可能已出纸，人工确认走 print-task-resolve）
                foreach (var staleId in _ledger.StaleIntents(TimeSpan.FromSeconds(TASK_LEASE_SECONDS)))
                {
                    if (!processed.Add(staleId)) continue;
                    var stale = new PrintAckResult
                    {
                        Id = staleId,
                        Ok = false,
                        ExecState = "uncertain",
                        ErrorCode = "E_INTENT_NO_DONE",
                        Error = "台账 intent 超租约未完成（ack 丢失或进程崩溃），禁止自动重打",
                    };
                    results.Add(stale);
                    PersistAck(stale);
                    System.Diagnostics.Debug.WriteLine("[PrintAgent] 台账对账：" + staleId + " → uncertain");
                }

                // 3. 探测：对本店网口打印机做 TCP 连通性测试
                foreach (var p in data.Probe)
                {
                    bool online;
                    try
                    {
                        // 探测只判连通性：写一字节后用 PrintConnectException 区分「连不上」
                        _transport.SendRaw(p.Ip, p.Port, Array.Empty<byte>());
                        online = true;
                    }
                    catch
                    {
                        online = false;
                    }
                    probeResults.Add(new { printerId = p.PrinterId, online });
                }

                // 4. 结果先持久化到待确认 ack outbox（C45-01），再批量回传
                if (results.Count > 0 || probeResults.Count > 0)
                {
                    await SendAcksAsync(results, probeResults);
                }
            }
            catch (Exception ex)
            {
                // 轮询失败不影响收银主流程，静默重试
                System.Diagnostics.Debug.WriteLine("[PrintAgent] TickAsync error: " + ex.Message);
            }
            finally
            {
                Interlocked.Exchange(ref _running, 0);
            }
        }

        /// <summary>
        /// <summary>
        /// C47-04：单条结局立即持久化（每条出纸后马上调用，不攒批）。
        /// 失败 → 记内存待发 + **立即**置安全暂停标记（本轮剩余任务不再打印）。
        /// </summary>
        private void PersistAck(PrintAckResult r)
        {
            bool persisted;
            try
            {
                persisted = _ledger.QueueAck(r.Id, r.ExecState, r.ErrorCode, r.Error);
            }
            catch (Exception ex)
            {
                persisted = false;
                System.Diagnostics.Debug.WriteLine("[PrintAgent] QueueAck 异常 task=" + r.Id + ": " + ex.Message);
            }
            if (persisted) return;

            // C46-03：没能持久化 → 保留内存待发（不能因为「写不进去」就静默丢掉结局）
            RememberAck(r);

            // C47-04：**立即**转入安全暂停态（不是等积压到 480）。只存在内存里的结局
            // 进程一崩就丢；本轮剩余任务不再打印，下一轮也只补发不领取。
            if (!_ackPersistDegraded)
            {
                _ackPersistDegraded = true;
                System.Diagnostics.Debug.WriteLine(
                    "[PrintAgent] 告警：ack 未能持久化（outbox 已满或台账不可写）task=" + r.Id
                    + "，立即暂停新任务打印，优先重新落盘/补发；若持续出现请检查磁盘/权限");
            }
        }

        /// <summary>
        /// 结果回传（C45-01/C46-03）：结局已在 <see cref="PersistAck"/> 中逐条持久化，
        /// 这里只负责发送；**只有 ack 成功才确认**（移出 outbox）。
        /// </summary>
        private async Task SendAcksAsync(List<PrintAckResult> results, List<object> probeResults)
        {
            try
            {
                await _api.AckAsync(results, probeResults);
            }
            catch (Exception ex)
            {
                // ack 丢失：持久 outbox + 内存待发都保留，下一 tick 重发（C45-01）
                System.Diagnostics.Debug.WriteLine(
                    $"[PrintAgent] ack 回传失败，{results.Count} 条待确认结果留待下轮重发: {ex.Message}");
                return;
            }

            foreach (var r in results)
            {
                if (!SafeConfirm(r.Id))
                {
                    System.Diagnostics.Debug.WriteLine(
                        "[PrintAgent] 告警：ack 已被服务端受理但本地确认失败 task=" + r.Id
                        + "（条目留在 outbox，下轮重发；服务端幂等）");
                }
                // 服务端已受理整批 → 内存副本可以安全移除（持久副本由 ConfirmAck 负责清理）
                _memAcks.Remove(r.Id);
            }

            MaybeClearPersistDegraded();
        }

        /// <summary>
        /// 重发所有未确认的 ack（C45-01/C45-02 + C46-03）：持久 outbox 与内存待发合并去重，
        /// 顺序沿用入队时间（同一批次内按 taskId 升序稳定）。成功 → 确认；失败 → 全部保留。
        /// </summary>
        private async Task FlushPendingAcksAsync()
        {
            // C47-04：先尝试把「只在内存里」的结局重新落盘（台账恢复可写/腾出容量后即可持久化）。
            // 这一步必须在读 pending 之前：落盘成功后它们就进入持久 outbox，进程崩溃也不会丢。
            RePersistMemoryAcks();

            IReadOnlyList<PrintAckOutboxItem> pending;
            try
            {
                pending = _ledger.PendingAcks(MAX_PENDING_ACKS);
            }
            catch (Exception ex)
            {
                System.Diagnostics.Debug.WriteLine("[PrintAgent] 读取待确认 ack 失败: " + ex.Message);
                pending = Array.Empty<PrintAckOutboxItem>();
            }

            var resend = new List<PrintAckResult>(pending.Count + _memAcks.Count);
            var seen = new HashSet<long>();
            foreach (var p in pending)
            {
                if (!seen.Add(p.TaskId)) continue;
                resend.Add(ToAckResult(p));
            }
            var fromMemory = new List<long>();
            if (_memAcks.Count > 0)
            {
                foreach (var m in _memAcks.Values.OrderBy(a => a.QueuedAt).ThenBy(a => a.TaskId))
                {
                    if (!seen.Add(m.TaskId)) continue;
                    resend.Add(ToAckResult(m));
                    fromMemory.Add(m.TaskId);
                }
            }

            if (resend.Count == 0)
            {
                MaybeClearPersistDegraded();
                return;
            }

            try
            {
                await _api.AckAsync(resend, new List<object>());
            }
            catch (Exception ex)
            {
                System.Diagnostics.Debug.WriteLine(
                    $"[PrintAgent] 待确认 ack 重发失败（下轮继续）{resend.Count} 条: {ex.Message}");
                return;
            }

            int confirmed = 0;
            foreach (var r in resend)
            {
                if (SafeConfirm(r.Id)) confirmed++;
                else
                {
                    System.Diagnostics.Debug.WriteLine(
                        "[PrintAgent] 告警：补发 ack 已被服务端受理但本地确认失败 task=" + r.Id
                        + "（条目留在 outbox，下轮重发；服务端幂等）");
                }
                // 整批已被服务端受理：无论这条来自持久 outbox 还是内存兜底，都清掉内存副本
                _memAcks.Remove(r.Id);
            }

            System.Diagnostics.Debug.WriteLine(
                $"[PrintAgent] 待确认 ack 补发 {resend.Count} 条，确认 {confirmed} 条"
                + (fromMemory.Count > 0 ? "（其中内存待发 " + fromMemory.Count + " 条）" : ""));

            MaybeClearPersistDegraded();
        }

        /// <summary>
        /// C47-04：把内存待发重新写回台账（成功即从内存移除，结局从此可持久恢复）。
        /// 台账仍不可写时静默保留，由安全暂停态继续兜住（不打印新任务）。
        /// </summary>
        private void RePersistMemoryAcks()
        {
            if (_memAcks.Count == 0) return;

            int saved = 0;
            foreach (var id in _memAcks.Keys.ToList())
            {
                var m = _memAcks[id];
                bool ok;
                try
                {
                    ok = _ledger.QueueAck(m.TaskId, m.ExecState, m.ErrorCode, m.Error);
                }
                catch (Exception ex)
                {
                    System.Diagnostics.Debug.WriteLine(
                        "[PrintAgent] 内存待发重新落盘异常 task=" + id + ": " + ex.Message);
                    ok = false;
                }
                if (!ok) continue;
                _memAcks.Remove(id);
                saved++;
            }
            if (saved > 0)
            {
                System.Diagnostics.Debug.WriteLine(
                    "[PrintAgent] 内存待发已重新落盘 " + saved + " 条（剩余内存 " + _memAcks.Count + " 条）");
            }
        }

        /// <summary>C47-04：内存待发清空 → 解除安全暂停（下一轮恢复领取/打印）</summary>
        private void MaybeClearPersistDegraded()
        {
            if (!_ackPersistDegraded) return;
            if (_memAcks.Count > 0) return;
            _ackPersistDegraded = false;
            System.Diagnostics.Debug.WriteLine("[PrintAgent] 待发 ack 已全部落盘/确认，解除安全暂停");
        }

        /// <summary>
        /// C47-02：心跳与领取解耦。暂停领取期间仍刷新逐机心跳（heartbeat-only 接口），
        /// 避免「本机在线但心跳超 10min」被离线回收批量判 uncertain。
        /// 心跳失败不影响暂停/补发主流程——但 C48-04：认证失效（HTTP 401/403 或
        /// E_UNAUTHORIZED/E_FORBIDDEN）必须与 poll 的 401 同等对待：暂停轮询并触发
        /// <see cref="SessionExpired"/>（暂停期间心跳是唯一的认证探测，吞掉它客户端
        /// 会永远「在线心跳失败」而不回登录页）。网络错误/5xx 仍只重试。
        /// </summary>
        private async Task SendHeartbeatAsync()
        {
            try
            {
                await _api.HeartbeatAsync();
            }
            catch (PrintApiException pae) when (IsAuthFailure(pae))
            {
                System.Diagnostics.Debug.WriteLine(
                    "[PrintAgent] 心跳认证失效（HTTP " + pae.HttpStatus + " code=" + pae.ErrorCode
                    + "）：停止轮询并回登录页");
                Stop();
                SessionExpired?.Invoke();
            }
            catch (Exception ex)
            {
                System.Diagnostics.Debug.WriteLine("[PrintAgent] 心跳上报失败（忽略，下轮再试）: " + ex.Message);
            }
        }

        /// <summary>C48-04：心跳响应是否属于「认证失效」（需重新登录，而非网络抖动）</summary>
        private static bool IsAuthFailure(PrintApiException e)
            => e.HttpStatus == 401 || e.HttpStatus == 403
               || string.Equals(e.ErrorCode, "E_UNAUTHORIZED", StringComparison.OrdinalIgnoreCase)
               || string.Equals(e.ErrorCode, "E_FORBIDDEN", StringComparison.OrdinalIgnoreCase);

        private static PrintAckResult ToAckResult(PrintAckOutboxItem p)
            => new()
            {
                Id = p.TaskId,
                Ok = p.ExecState == "done",
                ExecState = p.ExecState,
                ErrorCode = p.ErrorCode,
                Error = p.Error,
            };

        /// <summary>C46-03：QueueAck 失败时把结局留在内存（不静默丢）</summary>
        private void RememberAck(PrintAckResult r)
        {
            if (_memAcks.ContainsKey(r.Id))
            {
                _memAcks.Remove(r.Id);
            }
            _memAcks[r.Id] = new PrintAckOutboxItem
            {
                TaskId = r.Id,
                ExecState = string.IsNullOrEmpty(r.ExecState) ? "failed" : r.ExecState,
                ErrorCode = r.ErrorCode ?? string.Empty,
                Error = r.Error ?? string.Empty,
                QueuedAt = DateTime.Now,
            };
        }

        /// <summary>C46-03：确认失败不得抛到 Tick 外，也不得被当成「已清空」</summary>
        private bool SafeConfirm(long taskId)
        {
            try
            {
                return _ledger.ConfirmAck(taskId);
            }
            catch (Exception ex)
            {
                System.Diagnostics.Debug.WriteLine("[PrintAgent] ConfirmAck 异常 task=" + taskId + ": " + ex.Message);
                return false;
            }
        }

        /// <summary>待确认 ack 总数（持久 + 内存）</summary>
        private int PendingAckCount()
        {
            int persisted = 0;
            try
            {
                persisted = _ledger.PendingAcks(_ledger.AckCapacity).Count;
            }
            catch (Exception ex)
            {
                System.Diagnostics.Debug.WriteLine("[PrintAgent] 统计待确认 ack 失败: " + ex.Message);
            }
            return persisted + _memAcks.Count;
        }

        /// <summary>
        /// C46-02：outbox 接近容量（留出本轮结局的登记空间）→ 调用方必须暂停领取/打印。
        /// 台账不可读时 PendingAcks 返回空，此时打印本身会被 WriteIntent 的 fail-closed 拦住。
        /// </summary>
        private bool AckBacklogNearCapacity()
        {
            int cap = _ledger.AckCapacity;
            if (cap <= 0) return false;                     // 0/负数 = 实现不限制（测试替身）
            int threshold = Math.Max(1, cap - ACK_OUTBOX_HEADROOM);
            return PendingAckCount() >= threshold;
        }

        /// <summary>
        /// 执行单条任务并返回 ack 结果（WP-08，R-8.4~R-8.6）。
        /// 顺序固定：版本校验 → 台账 → intent 双写 → 按格式分支执行 → 台账结局 → ack(execState)。
        /// </summary>
        private async Task<PrintAckResult> ExecuteTaskAsync(PrintTaskItem t)
        {
            // ① R-8.6 先校验载荷版本：超版本 → failed + E_PAYLOAD_VERSION，零字节不打印
            //    （不可重试：调用方升级后才能打，后端按 errorCode 直接终态）
            if (!PrintPayloadGuard.IsVersionSupported(t.PayloadVersion))
            {
                return new PrintAckResult
                {
                    Id = t.Id, Ok = false, ExecState = "failed", ErrorCode = "E_PAYLOAD_VERSION",
                    Error = $"不支持的载荷版本 payloadVersion={t.PayloadVersion}"
                        + $"（本机最高 {PrintPayloadGuard.MaxSupportedPayloadVersion}），零字节不打印",
                };
            }

            // ② 台账：不可读 → fail-closed（C44-01，零字节不打印，禁止覆盖损坏文件）
            //          done → 直接 ack(done) 不重复出纸（R-8.5/T-18）
            //          intent → 不重打，uncertain（T-33）
            var led = _ledger.Check(t.Id);
            if (led.IsUnreadable)
            {
                return new PrintAckResult
                {
                    Id = t.Id, Ok = false, ExecState = "uncertain", ErrorCode = "E_LEDGER_READ_FAILED",
                    Error = "本地台账损坏或不可读，零字节不打印（fail-closed，需人工确认）",
                };
            }
            if (led.Entry != null && led.Entry.ExecState == PrintLedger.StateDone)
            {
                return new PrintAckResult { Id = t.Id, Ok = true, ExecState = "done" };
            }
            if (led.Entry != null && led.Entry.ExecState == PrintLedger.StateIntent)
            {
                return new PrintAckResult
                {
                    Id = t.Id, Ok = false, ExecState = "uncertain", ErrorCode = "E_INTENT_NO_DONE",
                    Error = "台账已 intent 但无 done（疑似上次执行中断），不自动重打",
                };
            }
            // 已向服务端确认过「结果不确定」（C45-02 的终态）：不得当成无记录重打，
            // 只能重复同一结论（服务端重复下发时才走到这里，通常是人工重置后）
            if (led.Entry != null && led.Entry.ExecState == PrintLedger.StateUncertain)
            {
                return new PrintAckResult
                {
                    Id = t.Id, Ok = false, ExecState = "uncertain", ErrorCode = "E_ALREADY_UNCERTAIN",
                    Error = "该任务已确认结果不确定并上报，禁止自动重打（需人工确认后补打）",
                };
            }
            // retry / 无记录 → 允许打印：前者是「上次零字节确定失败」（C44-02）

            // ③ 写前意图双写：本地台账 + 服务端 print-task-intent（C28-01，顺序不可颠倒）
            //    台账不可写 → 不打印（没有台账就无法保证「重认领不重复出纸」）
            if (!_ledger.WriteIntent(t.Id, t.Attempts, MachineCode.Get(), t.DocType, t.Copies))
            {
                return new PrintAckResult
                {
                    Id = t.Id, Ok = false, ExecState = "failed", ErrorCode = "E_LEDGER_INTENT_FAILED",
                    Error = "本地台账 intent 落盘失败，为保证不重复出纸本次不打印",
                };
            }
            // C47-01：intent 结局分流——明确拒绝必须零字节终止，只有「无法判定」才按降级策略继续
            Exception? intentError = null;
            try
            {
                await _api.IntentAsync(t.Id);
            }
            catch (Exception ex)
            {
                intentError = ex;
            }

            string icode, ireason;
            var outcome = PrintIntentPolicy.Classify(intentError, out icode, out ireason);
            if (outcome == PrintIntentOutcome.Rejected)
            {
                // 服务端明确拒绝（E_NOT_OWNER / E_TASK_NOT_FOUND / E_PARAM_INVALID…）：
                // 任务不归本机 / 已失效 / 请求非法 —— 继续出纸只会产生无法归属的实体票。
                // 零字节终止：不调用驱动、不写 9100。
                bool cleared = _ledger.MarkRetryable(t.Id, icode,
                    "intent 被服务端明确拒绝：" + ireason);
                System.Diagnostics.Debug.WriteLine(
                    "[PrintAgent] intent 被明确拒绝，零字节终止 task=" + t.Id
                    + " code=" + icode + "：" + ireason
                    + (cleared ? "（台账已降级为 retry）" : "（台账清理失败，残留 intent）"));

                if (!cleared)
                {
                    // C48-03：降级失败时台账仍是 intent（与 C45-04 同型）。若此时返回可重试
                    // failed，后端会退回 pending 重发，重发又被残留 intent 拦成 uncertain ——
                    // 形成 C44-02 同类死锁。只能按「结果不确定」上报，交人工确认。
                    return new PrintAckResult
                    {
                        Id = t.Id,
                        Ok = false,
                        ExecState = "uncertain",
                        ErrorCode = "E_LEDGER_RETRY_MARK_FAILED",
                        Error = "intent 被服务端明确拒绝（" + ireason + "），零字节不打印；"
                            + "台账 intent 降级失败（残留 intent 会阻断重试），转人工确认",
                    };
                }

                return new PrintAckResult
                {
                    Id = t.Id,
                    Ok = false,
                    ExecState = "failed",
                    ErrorCode = string.IsNullOrEmpty(icode) ? PrintIntentPolicy.CodeIntentRejected : icode,
                    Error = "服务端明确拒绝 intent（" + ireason + "），零字节不打印",
                };
            }
            if (outcome == PrintIntentOutcome.Transient)
            {
                // 无法判定（超时/连接失败/5xx/响应体不可解析）：按 §8.4.2 既有降级策略继续打印。
                // 本地台账已记 intent，ack 丢失时服务端仍可凭 exec_state/台账人工确认。
                System.Diagnostics.Debug.WriteLine(
                    "[PrintAgent] intent 回报结果未知（继续打印，台账 intent 兜底）task=" + t.Id
                    + " code=" + icode + "：" + ireason);
            }

            // ④ 执行（按 payloadFormat 分支；禁止对 local 载荷 base64 解码）
            if (TryDispatch(t, out string errorCode, out string error, out bool zeroBytes))
            {
                // ⑤ done 落盘（R-8.4：落盘失败禁止 ack(done)，必须 ack(uncertain)）
                if (_ledger.WriteDone(t.Id))
                {
                    return new PrintAckResult { Id = t.Id, Ok = true, ExecState = "done" };
                }
                return new PrintAckResult
                {
                    Id = t.Id, Ok = false, ExecState = "uncertain", ErrorCode = "E_LEDGER_DONE_FAILED",
                    Error = "台账 done 落盘失败，转人工确认",
                };
            }

            if (zeroBytes)
            {
                // ⑥ 零字节确定失败（C44-02）：把 intent 降级为 retry，下次认领可真正重打；
                //    后端收到 failed 后退避 10/30/90s（不可重试码除外，见 C44-03）
                if (_ledger.MarkRetryable(t.Id, errorCode, error))
                {
                    return new PrintAckResult
                    {
                        Id = t.Id, Ok = false, ExecState = "failed",
                        ErrorCode = string.IsNullOrEmpty(errorCode) ? "E_PRINT_FAILED" : errorCode,
                        Error = error ?? "",
                    };
                }

                // C45-04：降级失败时台账仍是 intent，若此时返回可重试 failed，
                // 后端会退回 pending 重发，而重发又被残留 intent 拦成 uncertain —— 死锁。
                // 因此只能按「结果不确定」上报，交人工确认（零字节，未出纸）。
                return new PrintAckResult
                {
                    Id = t.Id, Ok = false, ExecState = "uncertain",
                    ErrorCode = "E_LEDGER_RETRY_MARK_FAILED",
                    Error = "台账无法降级为 retry（残留 intent 会阻断重试），零字节不打印，转人工确认"
                        + (string.IsNullOrEmpty(error) ? "" : "；原始错误：" + error),
                };
            }

            // ⑦ 连接已建立后异常 / 本机驱动已 spool：结果不确定，保留 intent，禁止自动重打（T-32）
            return new PrintAckResult
            {
                Id = t.Id, Ok = false, ExecState = "uncertain",
                ErrorCode = string.IsNullOrEmpty(errorCode) ? "E_AGENT_WRITE_UNCERTAIN" : errorCode,
                Error = error ?? "",
            };
        }

        /// <summary>
        /// 按载荷格式执行；返回 true=已投递成功。
        /// zeroBytes=true 表示「一个字节都没写出」的确定失败（可重试/可直接终态），
        /// false 表示可能已写字节（只能 uncertain）。
        /// </summary>
        private bool TryDispatch(PrintTaskItem t, out string errorCode, out string error, out bool zeroBytes)
        {
            errorCode = "";
            error = "";
            zeroBytes = false;

            string? fmtErr = PrintPayloadGuard.FormatError(t.Route, t.PayloadFormat);
            if (fmtErr != null)
            {
                errorCode = fmtErr;
                error = $"载荷格式与路由不匹配：route={t.Route} payloadFormat={t.PayloadFormat}";
                zeroBytes = true;
                return false;
            }

            if (PrintPayloadGuard.IsLocal(t.Route))
            {
                if (string.IsNullOrWhiteSpace(t.LocalName))
                {
                    errorCode = "E_LOCAL_NO_PRINTER";
                    error = "local 任务缺少目标打印机名 localName";
                    zeroBytes = true;
                    return false;
                }

                ReceiptDto dto;
                try
                {
                    // local + receipt_json：直接 JSON 反序列化（单一入口 PrintLedger.JsonOpts，R-8.7b）
                    dto = JsonSerializer.Deserialize<ReceiptDto>(t.Payload, PrintLedger.JsonOpts)
                          ?? throw new InvalidOperationException("receipt_json 反序列化为 null");
                }
                catch (Exception ex)
                {
                    // 载荷非法：零字节、不可重试（重试同一份坏载荷没有意义）
                    errorCode = "E_PAYLOAD_FORMAT";
                    error = "receipt_json 解析失败：" + Truncate(ex.Message, 160);
                    zeroBytes = true;
                    return false;
                }

                try
                {
                    // 后厨档口规则份数口径为 1..5（PrintPlanner/DirectDispatcher 同源），
                    // 本机驱动路径不得再单独截断到 3，否则 copies=4/5 会少打。
                    int copies = Math.Max(1, Math.Min(5, t.Copies));
                    for (int i = 0; i < copies; i++) ReceiptPrinter.PrintContractTo(t.LocalName, dto);
                    return true;
                }
                catch (PrintPrinterMissingException ex)
                {
                    errorCode = "printer_missing";
                    error = Truncate(ex.Message, 200);
                    zeroBytes = true;
                    return false;
                }
                catch (PrintPayloadInvalidException ex)
                {
                    // V2 版式损坏/图片不可读：spool 前校验已失败，确定零出纸且不可重试
                    errorCode = ex.Message.StartsWith("E_TPL_IMAGE", StringComparison.Ordinal)
                        ? "E_TPL_IMAGE_INVALID" : "E_TPL_LAYOUT_INVALID";
                    error = Truncate(ex.Message, 200);
                    zeroBytes = true;
                    return false;
                }
                catch (Exception ex)
                {
                    // 驱动已接收 spool / 中途报错：无法判定是否出纸
                    errorCode = "E_AGENT_WRITE_UNCERTAIN";
                    error = Truncate(ex.Message, 200);
                    zeroBytes = false;
                    return false;
                }
            }

            // net + escpos_raw：base64 解码后 RAW 9100 透传
            byte[] bytes;
            try
            {
                bytes = Convert.FromBase64String(t.Payload ?? "");
            }
            catch (Exception ex)
            {
                errorCode = "E_PAYLOAD_FORMAT";
                error = "escpos_raw 非合法 base64：" + Truncate(ex.Message, 120);
                zeroBytes = true;
                return false;
            }
            if (t.Copies > 1) bytes = RepeatBytes(bytes, t.Copies);

            try
            {
                _transport.SendRaw(t.Ip, t.Port, bytes);
                return true;
            }
            catch (PrintConnectException ex)
            {
                // 连接未建立（零字节写出）：确定失败，可退避重试
                errorCode = "E_NET_UNREACHABLE";
                error = Truncate(ex.Message, 200);
                zeroBytes = true;
                return false;
            }
            catch (Exception ex)
            {
                errorCode = "E_AGENT_WRITE_UNCERTAIN";
                error = Truncate(ex.Message, 200);
                zeroBytes = false;
                return false;
            }
        }

        private static string Truncate(string s, int max)
            => string.IsNullOrEmpty(s) ? "" : (s.Length > max ? s[..max] : s);

        /// <summary>重复字节（多份打印）</summary>
        private static byte[] RepeatBytes(byte[] src, int times)
        {
            if (times <= 1) return src;
            var result = new byte[src.Length * times];
            for (int i = 0; i < times; i++)
                Buffer.BlockCopy(src, 0, result, i * src.Length, src.Length);
            return result;
        }
    }
}
