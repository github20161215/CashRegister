using System;
using System.Collections.Generic;

namespace CashRegister
{
    /// <summary>服务端 intent 上报的三种结局（C47-01）</summary>
    internal enum PrintIntentOutcome
    {
        /// <summary>已受理（正常，继续打印）</summary>
        Accepted = 0,
        /// <summary>服务端**明确拒绝**（E_NOT_OWNER / E_TASK_NOT_FOUND / E_PARAM_INVALID…）：必须零字节终止</summary>
        Rejected = 1,
        /// <summary>无法判定（超时/DNS/连接失败/5xx/响应体不可解析）：按既有降级策略继续打印</summary>
        Transient = 2,
    }

    /// <summary>
    /// intent 结局分类（C47-01）。修复前的错误行为：`ExecuteTaskAsync` 捕获**所有**
    /// intent 异常后直接继续 `TryDispatch()`。但服务端 400 的语义是确定的——
    ///   - `E_NOT_OWNER`      任务已不归本机（被抢单/换绑），继续出纸会产生无法归属的实体票；
    ///   - `E_TASK_NOT_FOUND` 任务已不存在（人工删除/回滚），出纸即无凭证；
    ///   - `E_PARAM_INVALID`  请求本身非法（版本/字段不匹配），重试也不会成功。
    /// 这些必须**零字节终止**：不调用驱动、不写 9100，并把本地台账的 intent 降级为
    /// 「零字节确定失败」（retry），以便服务端把任务交给正确的机器后仍可正常打印。
    ///
    /// 反之，传输异常（`HttpRequestException` / `TaskCanceledException`）与 5xx / 408 / 429 /
    /// 响应体不可解析属于「不知道服务端有没有记下 intent」，按 §8.4.2 的既有降级策略处理：
    /// 本地台账已记 intent，继续打印，ack 丢失时服务端可凭 exec_state/台账人工确认。
    /// </summary>
    internal static class PrintIntentPolicy
    {
        /// <summary>服务端没给业务码时使用的本地码（仅用于审计，不影响判定）</summary>
        public const string CodeIntentRejected = "E_INTENT_REJECTED";

        /// <summary>
        /// 明确拒绝的业务码白名单（大小写不敏感）。
        /// 覆盖「HTTP 200 + success=false」的形态（例如 AuthGate 的 401/403 业务码）：
        /// 会话/归属已失效时同样不能出纸——出了纸也报不上去。
        /// </summary>
        private static readonly HashSet<string> DefiniteRejectCodes =
            new(StringComparer.OrdinalIgnoreCase)
            {
                "E_NOT_OWNER",
                "E_TASK_NOT_FOUND",
                "E_PARAM_INVALID",
                "E_TASK_STATE",
                "E_ALREADY_RESOLVED",
                "E_UNAUTHORIZED",
                "E_FORBIDDEN",
                "401",
                "403",
            };

        /// <summary>
        /// 分类一条 intent 异常。`ex == null` = 上报成功。
        /// </summary>
        /// <param name="code">出参：错误码（业务码优先；传输异常用异常类型名）</param>
        /// <param name="reason">出参：可读原因（写入 ack/日志）</param>
        public static PrintIntentOutcome Classify(Exception? ex, out string code, out string reason)
        {
            code = string.Empty;
            reason = string.Empty;
            if (ex == null) return PrintIntentOutcome.Accepted;

            reason = ex.Message ?? string.Empty;

            if (ex is PrintApiException pe)
            {
                code = pe.ErrorCode ?? string.Empty;
                int st = pe.HttpStatus;

                // ① 明确的客户端错误：4xx（408/429 例外——它们是「稍后再来」，不是拒绝）
                if (st >= 400 && st < 500 && st != 408 && st != 429)
                    return PrintIntentOutcome.Rejected;

                // ② 2xx 但 success=false 的业务拒绝（含 401/403 会话失效）
                if (DefiniteRejectCodes.Contains(code))
                    return PrintIntentOutcome.Rejected;

                // ③ 5xx / E_BAD_RESPONSE / E_NOT_ACCEPTED / 408 / 429 → 无法判定
                return PrintIntentOutcome.Transient;
            }

            // ④ 传输层异常（连接失败、超时、DNS、ApiClient 未就绪）
            code = ex.GetType().Name;
            return PrintIntentOutcome.Transient;
        }
    }
}
