using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Text.Json;
using System.Text.Json.Serialization;
using System.Threading;

namespace CashRegister
{
    /// <summary>台账条目（WP-08，契约 §8.4.2）：key = task_id</summary>
    public class PrintLedgerEntry
    {
        public long TaskId { get; set; }
        /// <summary>
        /// intent = 已上报意图（可能已出纸）；done = 确认完成；
        /// retry = 上次「零字节确定失败」，允许重试（C44-02）；
        /// uncertain = 已向服务端确认「结果不确定」（C45-02，终态，不再参与对账）
        /// </summary>
        public string ExecState { get; set; } = "intent";
        /// <summary>服务端认领次数（attempts，首次认领为 1），不是打印份数</summary>
        public int Attempt { get; set; }
        /// <summary>任务份数（服务端 copies，1..5）；与 <see cref="Attempt"/> 分开记录</summary>
        public int Copies { get; set; } = 1;
        public string MachineCode { get; set; } = string.Empty;
        public string DocType { get; set; } = string.Empty;
        /// <summary>最近一次确定失败的 error_code（retry 态用，便于现场排查）</summary>
        public string ErrorCode { get; set; } = string.Empty;
        public DateTime UpdatedAt { get; set; }
        /// <summary>服务端已确认该任务结局的时间（C45-01；0 值 = 尚未确认）</summary>
        public DateTime AckConfirmedAt { get; set; }
    }

    /// <summary>
    /// 待确认 ack 条目（C45-01/C45-02）：执行结局已经产生（可能已出纸），
    /// 但服务端尚未确认收到。必须持久化，由下一轮 tick 重发，直到 ack 成功。
    ///
    /// 反例（修复前）：打印成功 → 写本地 done → AckAsync 抛错 → 服务端仍停在
    /// claimed/intent，而 poll 又不会重发（exec_state=intent 被排除），
    /// 已出纸的任务服务端永远不知道（§65 C45-01）。
    /// </summary>
    public sealed class PrintAckOutboxItem
    {
        public long TaskId { get; set; }
        /// <summary>目标状态：done / failed / uncertain</summary>
        public string ExecState { get; set; } = "failed";
        public string ErrorCode { get; set; } = string.Empty;
        public string Error { get; set; } = string.Empty;
        public DateTime QueuedAt { get; set; }
    }

    /// <summary>
    /// 台账读取状态（C44-01 fail-closed）：
    ///   Ok        台账可读（Entries 有效，可能为空）
    ///   Absent    文件不存在或空文件 —— 唯一允许当作「空台账」的情况
    ///   Unreadable 读取/反序列化失败 —— 禁止当作空台账，禁止覆盖
    /// </summary>
    public enum LedgerState
    {
        Ok = 0,
        Absent = 1,
        Unreadable = 2,
    }

    /// <summary>单任务台账查询结果（带读取状态，避免「查不到」与「读不了」混淆）</summary>
    public sealed class LedgerLookup
    {
        public LedgerState State { get; init; }
        public PrintLedgerEntry? Entry { get; init; }
        public string Error { get; init; } = string.Empty;

        /// <summary>台账不可读：调用方必须 fail-closed（零字节不打印 + ack uncertain）</summary>
        public bool IsUnreadable => State == LedgerState.Unreadable;
    }

    /// <summary>
    /// 台账存储抽象（C44-07）：生产用 <see cref="FilePrintLedgerStore"/>（文件实现），
    /// 测试可注入内存/故障实现，真实覆盖 PrintAgent 的台账分支。
    /// </summary>
    public interface IPrintLedgerStore
    {
        LedgerLookup Check(long taskId);
        bool WriteIntent(long taskId, int attempt, string machineCode, string docType, int copies = 1);
        /// <summary>写 done：**同一次落盘**同时登记待确认 ack（C45-01，杜绝「已出纸但没记待发」窗口）</summary>
        bool WriteDone(long taskId);
        /// <summary>零字节确定失败：把本次 intent 降级为可重试（C44-02），不清除历史</summary>
        bool MarkRetryable(long taskId, string errorCode, string reason);
        IReadOnlyList<long> StaleIntents(TimeSpan olderThan);

        // ---- 待确认 ack outbox（C45-01/C45-02） ----

        /// <summary>登记一条待确认 ack（同一 taskId 幂等覆盖）</summary>
        bool QueueAck(long taskId, string execState, string errorCode, string error);
        /// <summary>待确认 ack（按入队时间升序）</summary>
        IReadOnlyList<PrintAckOutboxItem> PendingAcks(int max);
        /// <summary>ack 已被服务端确认：移出待发集；uncertain 结局把台账置为 uncertain 终态</summary>
        bool ConfirmAck(long taskId);
        /// <summary>
        /// 待确认 ack 容量上限（C46-02）：达到上限时 <see cref="QueueAck"/> 拒绝新条目、
        /// 调用方必须暂停领取/打印并优先补发——未确认的 ack 永不丢弃。
        /// </summary>
        int AckCapacity { get; }
    }

    /// <summary>
    /// 收银端本地执行台账（WP-08，C33-10；契约 §6.3/§8.4.2 R-8.1~R-8.5）。
    ///
    /// 目的：cloud + local/net（agent 执行）的「近似恰好一次」——认领后先写 intent，
    /// 打印成功后写 done；重认领时台账命中 done → 直接 ack(done) 不重复出纸。
    ///
    /// 落盘规则（R-8.1~R-8.3）：
    ///   - 写 .tmp → Flush(true) → 目标不存在：File.Move；目标已存在：File.Replace；
    ///   - 进程锁（Mutex）覆盖整个「读-改-写」，防并发写坏 JSON；
    ///   - 仅保留最近 MaxEntries 条（按 UpdatedAt 倒序裁剪），避免无限增长。
    ///
    /// 失败语义（R-8.4）：done 落盘失败返回 false，调用方**禁止 ack(done)**，
    /// 必须 ack(uncertain) 走人工确认——宁可人工确认，不可重复出纸。
    ///
    /// fail-closed（C44-01）：只有「文件不存在 / 空文件」视为空台账；读取或反序列化
    /// 失败时**既不当作空台账，也不覆盖原文件**——否则「已出纸但 ack 丢失」的任务会被
    /// 当成首次打印重复出纸。损坏文件原样保留供人工处理。
    ///
    /// 待确认 ack（C45-01/C45-02）：执行结局（done/failed/uncertain）在产生时即登记到
    /// 同一文件的 `acks` 集合；`WriteDone` 与 ack 登记**共用一次落盘**，因此不存在
    /// 「已出纸但没记待发」的窗口。ack 成功才移出集合；失败则下一 tick 重发。
    ///
    /// 反序列化单一入口（R-8.7b）：<see cref="JsonOpts"/> 同时供 ReceiptPrinter 使用，
    /// 契约 payload 是 camelCase、C# 属性是 PascalCase，必须 PropertyNameCaseInsensitive。
    /// </summary>
    internal static class PrintLedger
    {
        private const string FileName = "print-ledger.json";
        private const int MaxEntries = 500;
        private const string MutexName = @"Local\CashRegister.PrintLedger";
        private const string PathEnv = "PRINT_LEDGER_PATH";

        /// <summary>
        /// 待确认 ack 容量（C46-02）：满则**拒绝**新条目（不丢旧的），
        /// 由 PrintAgent 暂停领取/打印并优先补发。修复前按时间丢弃最旧条目，
        /// 一次几分钟的断网就能把「已出纸」的 done ack 丢掉 → 服务端永久 claimed/intent。
        /// </summary>
        public const int AckCapacity = 500;

        /// <summary>台账状态值（对外语义，勿随意改：与契约 §8.4.2 对齐）</summary>
        public const string StateIntent = "intent";
        public const string StateDone = "done";
        public const string StateRetry = "retry";
        public const string StateUncertain = "uncertain";

        /// <summary>进程内串行（Mutex 之外的快速路径；Windows 下 Mutex 可重入同线程）</summary>
        private static readonly object Gate = new object();

        /// <summary>
        /// 契约载荷/台账共用反序列化入口（R-8.7b）：camelCase ↔ PascalCase 大小写不敏感。
        /// 禁止在 ReceiptPrinter / PrintLedger 各配一套 options。
        /// </summary>
        public static readonly JsonSerializerOptions JsonOpts = new()
        {
            PropertyNameCaseInsensitive = true,
            PropertyNamingPolicy = JsonNamingPolicy.CamelCase,
            DefaultIgnoreCondition = JsonIgnoreCondition.WhenWritingNull,
            WriteIndented = false,
        };

        /// <summary>台账文件路径（PRINT_LEDGER_PATH 可覆盖，测试/多实例隔离用）</summary>
        public static string LedgerPath
        {
            get
            {
                string? env = Environment.GetEnvironmentVariable(PathEnv);
                return string.IsNullOrWhiteSpace(env)
                    ? Path.Combine(AppContext.BaseDirectory, FileName)
                    : env!;
            }
        }

        /// <summary>查台账（带读取状态；Unreadable 时调用方必须 fail-closed）</summary>
        public static LedgerLookup Check(long taskId)
        {
            return WithLock(() =>
            {
                var r = Read();
                if (r.State == LedgerState.Unreadable)
                    return new LedgerLookup { State = LedgerState.Unreadable, Error = r.Error };
                return new LedgerLookup
                {
                    State = r.State,
                    Entry = r.Entries.FirstOrDefault(e => e.TaskId == taskId),
                };
            });
        }

        /// <summary>
        /// 写 intent（打印前调用；与服务端 print-task-intent 双写，C28-01）。
        /// 返回 false = 台账不可写/不可读 —— 调用方**禁止继续打印**
        /// （无台账无法保证不重复出纸；损坏台账也不得被覆盖，C44-01）。
        /// </summary>
        public static bool WriteIntent(long taskId, int attempt, string machineCode, string docType,
                                       int copies = 1)
        {
            bool ok = TryUpdate(snap =>
            {
                var e = Upsert(snap, taskId);
                e.ExecState = StateIntent;
                e.Attempt = Math.Max(1, attempt);
                e.Copies = Math.Max(1, Math.Min(5, copies));
                e.MachineCode = machineCode ?? string.Empty;
                e.DocType = docType ?? string.Empty;
                e.ErrorCode = string.Empty;
                e.UpdatedAt = DateTime.Now;
                e.AckConfirmedAt = default;
                return true;
            }, "intent");
            if (!ok) return false;
            // 回读校验：Move/Replace 成功但内容不可读时同样视为失败
            var check = Check(taskId);
            return check.State != LedgerState.Unreadable
                && check.Entry != null && check.Entry.ExecState == StateIntent;
        }

        /// <summary>
        /// 写 done（打印成功后调用）。返回 false = 落盘失败 —— 调用方必须 ack(uncertain)（R-8.4）。
        /// **同一次落盘**登记 done 待确认 ack（C45-01）：避免「写 done 成功、登记 ack 前崩溃」
        /// 造成已出纸任务永久无人 ack。
        /// C46-02：outbox 已满且该任务无待发项时同样返回 false（宁可报 uncertain，
        /// 也不能出现「有 done 却无处上报」的半截状态）。
        /// </summary>
        public static bool WriteDone(long taskId)
        {
            bool ok = TryUpdate(snap =>
            {
                // 先判容量：不允许「记了 done 却登记不了 ack」的中间态
                if (!TryQueueAckCore(snap, taskId, StateDone, string.Empty, string.Empty, out _))
                {
                    return false;
                }
                var e = Upsert(snap, taskId);
                e.ExecState = StateDone;
                e.ErrorCode = string.Empty;
                e.UpdatedAt = DateTime.Now;
                e.AckConfirmedAt = default;
                return true;
            }, "done");
            if (!ok) return false;
            var check = Check(taskId);
            return check.State != LedgerState.Unreadable
                && check.Entry != null && check.Entry.ExecState == StateDone;
        }

        /// <summary>
        /// 零字节确定失败（C44-02）：把 intent 降级为 retry，使下一次认领可以真正重打。
        /// 只有「未写出任何字节」的失败才能调用本方法；可能已写字节时必须保留 intent。
        /// 返回 false = 台账不可写（C45-04：调用方**不得**返回可重试 failed）。
        /// </summary>
        public static bool MarkRetryable(long taskId, string errorCode, string reason)
        {
            return TryUpdate(snap =>
            {
                var e = Upsert(snap, taskId);
                e.ExecState = StateRetry;
                e.ErrorCode = string.IsNullOrEmpty(errorCode) ? "E_NET_UNREACHABLE" : errorCode;
                e.UpdatedAt = DateTime.Now;
                return true;
            }, "retry:" + (reason ?? ""));
        }

        /// <summary>
        /// 超租约仍停留 intent 且**没有待确认 ack** 的任务（T-33：ack 丢失/进程崩溃）——
        /// 调用方 ack uncertain，禁止自动重打（可能已出纸）。
        /// 已有待确认 ack 的条目跳过：那条 ack 正在重发中，重复登记只会造成重复上报（C45-02）。
        /// 台账不可读时返回空（无法对账，交人工）。
        /// </summary>
        public static List<long> StaleIntents(TimeSpan olderThan)
        {
            return WithLock(() =>
            {
                var r = Read();
                if (r.State == LedgerState.Unreadable)
                {
                    System.Diagnostics.Debug.WriteLine("[PrintLedger] 台账不可读，跳过 intent 对账: " + r.Error);
                    return new List<long>();
                }
                var cutoff = DateTime.Now - olderThan;
                var pendingAck = r.Acks.Select(a => a.TaskId).ToHashSet();
                return r.Entries
                    .Where(e => e.ExecState == StateIntent && e.UpdatedAt < cutoff
                                && !pendingAck.Contains(e.TaskId))
                    .Select(e => e.TaskId)
                    .ToList();
            });
        }

        // ---------- 待确认 ack outbox（C45-01/C45-02） ----------

        /// <summary>
        /// 登记一条待确认 ack（同一 taskId 幂等覆盖：只保留最新结局）。
        /// 返回 false = 台账不可读/不可写，**或 outbox 已满拒绝新条目**（C46-02：
        /// 已满时绝不丢弃旧条目；调用方必须把该结局留在内存待发并暂停新打印）。
        /// </summary>
        public static bool QueueAck(long taskId, string execState, string errorCode, string error)
        {
            return TryUpdate(snap =>
                TryQueueAckCore(snap, taskId, execState, errorCode, error, out _),
                "queue-ack:" + execState);
        }

        /// <summary>待确认 ack（按入队时间升序，最多 max 条）；台账不可读返回空</summary>
        public static IReadOnlyList<PrintAckOutboxItem> PendingAcks(int max = 50)
        {
            return WithLock(() =>
            {
                var r = Read();
                if (r.State == LedgerState.Unreadable)
                {
                    System.Diagnostics.Debug.WriteLine("[PrintLedger] 台账不可读，无法读取待确认 ack: " + r.Error);
                    return (IReadOnlyList<PrintAckOutboxItem>)new List<PrintAckOutboxItem>();
                }
                return r.Acks
                    .OrderBy(a => a.QueuedAt)
                    .ThenBy(a => a.TaskId)
                    .Take(Math.Max(1, max))
                    .ToList();
            });
        }

        /// <summary>
        /// 服务端已确认该 taskId 的 ack：移出待发集；若该 ack 是 uncertain 结局，
        /// 台账条目转为 uncertain 终态（此后不再参与 StaleIntents 对账，C45-02）。
        /// </summary>
        public static bool ConfirmAck(long taskId)
        {
            return TryUpdate(snap =>
            {
                var a = snap.Acks.FirstOrDefault(x => x.TaskId == taskId);
                if (a == null) return false;   // 无待发项：无事可做（不落盘）

                snap.Acks.Remove(a);
                var e = snap.Entries.FirstOrDefault(x => x.TaskId == taskId);
                if (e != null)
                {
                    e.AckConfirmedAt = DateTime.Now;
                    if (a.ExecState == StateUncertain)
                    {
                        e.ExecState = StateUncertain;
                        if (!string.IsNullOrEmpty(a.ErrorCode)) e.ErrorCode = a.ErrorCode;
                    }
                }
                return true;
            }, "confirm-ack");
        }

        /// <summary>
        /// 入队核心（C46-02）：同一 taskId 幂等覆盖；**新**条目在 outbox 已满时直接拒绝
        /// （rejected=true），既不清旧也不半写。
        /// </summary>
        private static bool TryQueueAckCore(PrintSnapshot snap, long taskId, string execState,
                                            string errorCode, string error, out bool rejected)
        {
            rejected = false;
            var item = snap.Acks.FirstOrDefault(a => a.TaskId == taskId);
            if (item == null)
            {
                if (snap.Acks.Count >= AckCapacity)
                {
                    rejected = true;
                    System.Diagnostics.Debug.WriteLine(
                        "[PrintLedger] 待确认 ack 已达容量上限 " + AckCapacity + "，拒绝新条目 task=" + taskId
                        + "（未确认 ack 不丢弃，调用方应暂停打印并优先补发）");
                    return false;
                }
                item = new PrintAckOutboxItem { TaskId = taskId, QueuedAt = DateTime.Now };
                snap.Acks.Add(item);
            }
            item.ExecState = string.IsNullOrEmpty(execState) ? "failed" : execState;
            item.ErrorCode = errorCode ?? string.Empty;
            item.Error = error ?? string.Empty;
            if (item.QueuedAt == default) item.QueuedAt = DateTime.Now;
            return true;
        }

        private static PrintLedgerEntry Upsert(PrintSnapshot snap, long taskId)
        {
            var e = snap.Entries.FirstOrDefault(x => x.TaskId == taskId);
            if (e != null) return e;
            e = new PrintLedgerEntry { TaskId = taskId };
            snap.Entries.Add(e);
            return e;
        }

        // ---------- 诊断/测试辅助（同程序集可见） ----------

        /// <summary>当前台账条目快照（测试断言用；不可读时返回空）</summary>
        internal static List<PrintLedgerEntry> SnapshotEntries()
        {
            return WithLock(() =>
            {
                var r = Read();
                return r.State == LedgerState.Unreadable
                    ? new List<PrintLedgerEntry>()
                    : r.Entries.Select(Clone).ToList();
            });
        }

        /// <summary>当前待确认 ack 快照（测试断言用）</summary>
        internal static List<PrintAckOutboxItem> SnapshotAcks()
        {
            return WithLock(() =>
            {
                var r = Read();
                return r.State == LedgerState.Unreadable
                    ? new List<PrintAckOutboxItem>()
                    : r.Acks.Select(a => new PrintAckOutboxItem
                    {
                        TaskId = a.TaskId, ExecState = a.ExecState, ErrorCode = a.ErrorCode,
                        Error = a.Error, QueuedAt = a.QueuedAt,
                    }).ToList();
            });
        }

        /// <summary>把某任务的 UpdatedAt 往前调（测试用：构造「超租约 intent」而不手工改文件）</summary>
        internal static bool SetUpdatedAt(long taskId, DateTime ts)
        {
            return TryUpdate(snap =>
            {
                var e = snap.Entries.FirstOrDefault(x => x.TaskId == taskId);
                if (e == null) return false;
                e.UpdatedAt = ts;
                return true;
            }, "touch");
        }

        private static PrintLedgerEntry Clone(PrintLedgerEntry e) => new()
        {
            TaskId = e.TaskId, ExecState = e.ExecState, Attempt = e.Attempt, Copies = e.Copies,
            MachineCode = e.MachineCode, DocType = e.DocType, ErrorCode = e.ErrorCode,
            UpdatedAt = e.UpdatedAt, AckConfirmedAt = e.AckConfirmedAt,
        };

        // ---------- 读 / 写 ----------

        /// <summary>台账内存快照（一次读出的 entries + acks，保证两集合取自同一版本）</summary>
        private sealed class PrintSnapshot
        {
            public List<PrintLedgerEntry> Entries { get; set; } = new();
            public List<PrintAckOutboxItem> Acks { get; set; } = new();
            public LedgerState State { get; set; } = LedgerState.Ok;
            public string Error { get; set; } = "";
        }

        /// <summary>落盘结构（v2）：entries + acks 同文件，单次原子替换</summary>
        private sealed class LedgerFile
        {
            public int Version { get; set; } = 2;
            public List<PrintLedgerEntry> Entries { get; set; } = new();
            public List<PrintAckOutboxItem> Acks { get; set; } = new();
        }

        /// <summary>
        /// 读台账（C44-01）：只有「不存在 / 空文件」返回 Absent（空台账）；
        /// 任何读取或反序列化异常返回 Unreadable，**不吞掉**成空台账。
        /// 兼容 v1（根为数组，仅 entries）：老版本收银机升级后首次读取不丢历史。
        /// </summary>
        private static PrintSnapshot Read()
        {
            string path = LedgerPath;
            if (!File.Exists(path))
                return new PrintSnapshot { State = LedgerState.Absent };

            string json;
            try
            {
                json = File.ReadAllText(path);
            }
            catch (Exception ex)
            {
                return new PrintSnapshot
                {
                    State = LedgerState.Unreadable,
                    Error = "读取台账失败：" + ex.Message,
                };
            }
            if (string.IsNullOrWhiteSpace(json))
                return new PrintSnapshot { State = LedgerState.Absent };

            try
            {
                using var doc = JsonDocument.Parse(json);
                if (doc.RootElement.ValueKind == JsonValueKind.Array)
                {
                    // v1 兼容：根数组 = 仅 entries
                    var legacy = JsonSerializer.Deserialize<List<PrintLedgerEntry>>(json, JsonOpts);
                    if (legacy == null || legacy.Any(x => x == null))
                        return Corrupt("台账内容为 null 或含空条目（v1 数组）");
                    return new PrintSnapshot { State = LedgerState.Ok, Entries = legacy };
                }
                if (doc.RootElement.ValueKind == JsonValueKind.Object)
                {
                    var f = JsonSerializer.Deserialize<LedgerFile>(json, JsonOpts);
                    if (f == null)
                        return Corrupt("台账内容为 null（非对象）");
                    var entries = f.Entries ?? new List<PrintLedgerEntry>();
                    var acks = f.Acks ?? new List<PrintAckOutboxItem>();
                    if (entries.Any(x => x == null) || acks.Any(x => x == null))
                        return Corrupt("台账含空条目");
                    return new PrintSnapshot { State = LedgerState.Ok, Entries = entries, Acks = acks };
                }
                return Corrupt("台账根节点既不是数组也不是对象");
            }
            catch (Exception ex)
            {
                return Corrupt("台账反序列化失败：" + ex.Message);
            }
        }

        private static PrintSnapshot Corrupt(string error)
            => new PrintSnapshot { State = LedgerState.Unreadable, Error = error };

        /// <summary>
        /// 读-改-写（fail-closed）：台账不可读时**直接失败且不落盘**，原文件保留。
        /// </summary>
        private static bool TryUpdate(Func<PrintSnapshot, bool> mutate, string tag)
        {
            try
            {
                return WithLock(() =>
                {
                    var snap = Read();
                    if (snap.State == LedgerState.Unreadable)
                    {
                        System.Diagnostics.Debug.WriteLine(
                            "[PrintLedger] " + tag + " 拒绝写入：台账不可读（fail-closed）: " + snap.Error);
                        return false;
                    }
                    if (!mutate(snap)) return false;   // 无实际变更（如 ConfirmAck 无待发项）
                    Save(snap);
                    return true;
                });
            }
            catch (Exception ex)
            {
                System.Diagnostics.Debug.WriteLine("[PrintLedger] " + tag + " 落盘失败: " + ex.Message);
                return false;
            }
        }

        /// <summary>R-8.1/R-8.2：写 .tmp → Flush(true) → Move（首建）/ Replace（已存在）</summary>
        private static void Save(PrintSnapshot snap)
        {
            string path = LedgerPath;
            string dir = Path.GetDirectoryName(path) ?? ".";
            if (string.IsNullOrEmpty(dir)) dir = ".";
            if (!Directory.Exists(dir)) Directory.CreateDirectory(dir);

            var entries = snap.Entries;
            if (entries.Count > MaxEntries)
            {
                // C46-02：仍有待确认 ack 的条目**永远保留**（否则 ack 确认后无处回写状态），
                // 其余按 UpdatedAt 倒序裁剪。
                var pendingIds = snap.Acks.Select(a => a.TaskId).ToHashSet();
                var pinned = entries.Where(e => pendingIds.Contains(e.TaskId)).ToList();
                var rest = entries.Where(e => !pendingIds.Contains(e.TaskId))
                                  .OrderByDescending(e => e.UpdatedAt)
                                  .Take(Math.Max(0, MaxEntries - pinned.Count));
                entries = pinned.Concat(rest).ToList();
            }
            // C46-02：待确认 ack **永不裁剪**（修复前 >500 丢弃最旧 → 已出纸的 done 永久丢失）。
            // 容量由 QueueAck 在入队处拒绝，配合 PrintAgent 的「满即暂停打印」形成闭环。
            var acks = snap.Acks;

            var file = new LedgerFile { Version = 2, Entries = entries, Acks = acks };

            string tmp = path + ".tmp";
            using (var fs = new FileStream(tmp, FileMode.Create, FileAccess.Write, FileShare.None))
            {
                JsonSerializer.Serialize(fs, file, JsonOpts);
                fs.Flush(true);   // 落盘（写穿到磁盘，避免掉电丢台账）
            }

            if (File.Exists(path)) File.Replace(tmp, path, null);
            else File.Move(tmp, path);
        }

        /// <summary>进程锁覆盖「读-改-写」（R-8.3）</summary>
        private static T WithLock<T>(Func<T> body)
        {
            lock (Gate)
            {
                using var mutex = new Mutex(false, MutexName);
                bool acquired = false;
                try
                {
                    try { acquired = mutex.WaitOne(TimeSpan.FromSeconds(5)); }
                    catch (AbandonedMutexException) { acquired = true; }   // 上次持有进程崩溃 → 视为已获得
                    if (!acquired) throw new TimeoutException("台账进程锁等待超时");
                    return body();
                }
                finally
                {
                    if (acquired)
                    {
                        try { mutex.ReleaseMutex(); } catch { /* 非持有线程释放，忽略 */ }
                    }
                }
            }
        }
    }

    /// <summary>
    /// 文件台账实现（C44-07 默认注入）：薄适配层，语义与静态 <see cref="PrintLedger"/> 完全一致。
    /// </summary>
    public sealed class FilePrintLedgerStore : IPrintLedgerStore
    {
        public static readonly FilePrintLedgerStore Instance = new FilePrintLedgerStore();

        public LedgerLookup Check(long taskId) => PrintLedger.Check(taskId);

        public bool WriteIntent(long taskId, int attempt, string machineCode, string docType,
                                int copies = 1)
            => PrintLedger.WriteIntent(taskId, attempt, machineCode, docType, copies);

        public bool WriteDone(long taskId) => PrintLedger.WriteDone(taskId);

        public bool MarkRetryable(long taskId, string errorCode, string reason)
            => PrintLedger.MarkRetryable(taskId, errorCode, reason);

        public IReadOnlyList<long> StaleIntents(TimeSpan olderThan) => PrintLedger.StaleIntents(olderThan);

        public bool QueueAck(long taskId, string execState, string errorCode, string error)
            => PrintLedger.QueueAck(taskId, execState, errorCode, error);

        public IReadOnlyList<PrintAckOutboxItem> PendingAcks(int max) => PrintLedger.PendingAcks(max);

        public bool ConfirmAck(long taskId) => PrintLedger.ConfirmAck(taskId);

        public int AckCapacity => PrintLedger.AckCapacity;
    }
}
