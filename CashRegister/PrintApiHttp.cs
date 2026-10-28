using System;
using System.Net.Http;
using System.Text;
using System.Text.Json;
using System.Threading;
using System.Threading.Tasks;

namespace CashRegister
{
    /// <summary>
    /// 打印域写接口「服务端是否真正受理」的判定结果（C46-01）。
    ///
    /// 背景（§67 C46-01）：修复前 <c>ApiClient.PrintTaskAckAsync</c> 只 await
    /// <c>PostAsJsonAsync</c>，不看 HTTP 状态也不看响应体。服务端返回 400/500 时
    /// Task 照常正常完成 → PrintAgent 认为 ack 成功 → 把待发 outbox 里「已出纸」的
    /// done 结局删掉，而服务端任务仍停在 claimed/intent，永久无人认领。
    /// 因此 ack / intent 必须在**服务端明确受理**后才算成功。
    /// </summary>
    public sealed class PrintApiException : Exception
    {
        /// <summary>HTTP 状态码（0 = 未拿到响应：连接失败/超时等，此时抛的是原始异常类型）</summary>
        public int HttpStatus { get; }
        /// <summary>判定原因码：E_HTTP_STATUS（非 2xx）/ E_BAD_RESPONSE（响应体不可解析）/ 服务端业务码</summary>
        public string ErrorCode { get; }
        public string ResponseBody { get; }

        public PrintApiException(string message, int httpStatus, string errorCode, string responseBody = "")
            : base(message)
        {
            HttpStatus = httpStatus;
            ErrorCode = errorCode ?? string.Empty;
            ResponseBody = responseBody ?? string.Empty;
        }
    }

    /// <summary>服务端 JSON 信封（{success, code, message}；code 既可能是字符串错误码也可能是数字）</summary>
    public sealed class PrintApiEnvelope
    {
        public bool Success { get; set; }
        public string Code { get; set; } = string.Empty;
        public string Message { get; set; } = string.Empty;
        public int HttpStatus { get; set; }

        /// <summary>响应体是否是可解析的 JSON 对象（false = 网关错误页/空 body）</summary>
        public bool Parsed { get; set; }
    }

    /// <summary>
    /// 打印域 POST 的统一契约（C46-01）：
    ///   ① 非 2xx → <see cref="PrintApiException"/>（E_HTTP_STATUS）；
    ///   ② 2xx 但响应体不是 JSON 对象 / 空 body → 抛（E_BAD_RESPONSE）；
    ///   ③ 2xx 且 <c>success !== true</c> → 抛（服务端业务码，缺省 E_NOT_ACCEPTED）；
    ///   ④ 只有 <c>success === true</c> 才正常返回。
    /// 传输异常（连接失败、超时、DNS）不在这里包：直接冒泡原始异常，保持与旧行为一致。
    /// </summary>
    internal static class PrintApiHttp
    {
        public const string CodeHttpStatus = "E_HTTP_STATUS";
        public const string CodeBadResponse = "E_BAD_RESPONSE";
        public const string CodeNotAccepted = "E_NOT_ACCEPTED";

        /// <summary>POST JSON 并校验服务端受理；未受理一律抛异常（调用方据此保留待发 ack）</summary>
        public static async Task<PrintApiEnvelope> PostAsync(HttpClient http, string url, object body,
                                                            CancellationToken ct = default)
        {
            if (http == null) throw new InvalidOperationException("ApiClient 未就绪（未登录或地址未配置）");

            string json = JsonSerializer.Serialize(body, PrintLedger.JsonOpts);
            using var req = new HttpRequestMessage(HttpMethod.Post, url)
            {
                Content = new StringContent(json, Encoding.UTF8, "application/json"),
            };
            using var resp = await http.SendAsync(req, HttpCompletionOption.ResponseContentRead, ct)
                                       .ConfigureAwait(false);
            string text = await resp.Content.ReadAsStringAsync().ConfigureAwait(false);
            return Evaluate((int)resp.StatusCode, text);
        }

        /// <summary>
        /// 纯判定入口（无 IO）：生产路径与逐分支回归共用同一份判定逻辑，
        /// 避免「测试替身直接 throw」掩盖真实的 HTTP 语义（C46-05）。
        /// </summary>
        public static PrintApiEnvelope Evaluate(int status, string body)
        {
            var env = Parse(body);
            env.HttpStatus = status;

            if (status < 200 || status >= 300)
            {
                // 400/500 也可能带业务码（E_NOT_OWNER / E_PARAM_INVALID）：优先透传业务码，
                // 便于现场区分「参数错」与「网关崩」，但 HttpStatus 始终保留原始状态码。
                string code = env.Parsed && env.Code.Length > 0 ? env.Code : CodeHttpStatus;
                throw new PrintApiException(
                    $"服务端未受理：HTTP {status}"
                        + (env.Parsed && env.Message.Length > 0 ? "（" + env.Message + "）" : "")
                        + (env.Code.Length > 0 ? " code=" + env.Code : ""),
                    status, code, body);
            }
            if (!env.Parsed)
            {
                throw new PrintApiException(
                    "服务端响应体不是合法 JSON 对象（无法确认是否受理）", status, CodeBadResponse, body);
            }
            if (!env.Success)
            {
                string code = env.Code.Length > 0 ? env.Code : CodeNotAccepted;
                throw new PrintApiException(
                    "服务端未受理：success=false"
                        + (env.Message.Length > 0 ? "（" + env.Message + "）" : "") + " code=" + code,
                    status, code, body);
            }
            return env;
        }

        private static PrintApiEnvelope Parse(string body)
        {
            var env = new PrintApiEnvelope { Parsed = false };
            if (string.IsNullOrWhiteSpace(body)) return env;
            try
            {
                using var doc = JsonDocument.Parse(body);
                var root = doc.RootElement;
                if (root.ValueKind != JsonValueKind.Object) return env;

                env.Parsed = true;
                if (root.TryGetProperty("success", out var s)
                    && (s.ValueKind == JsonValueKind.True || s.ValueKind == JsonValueKind.False))
                {
                    env.Success = s.GetBoolean();
                }
                if (root.TryGetProperty("code", out var c))
                {
                    env.Code = c.ValueKind == JsonValueKind.String
                        ? (c.GetString() ?? string.Empty)
                        : c.ToString();
                }
                if (root.TryGetProperty("message", out var m) && m.ValueKind == JsonValueKind.String)
                {
                    env.Message = m.GetString() ?? string.Empty;
                }
            }
            catch (JsonException)
            {
                env.Parsed = false;
            }
            return env;
        }
    }
}
