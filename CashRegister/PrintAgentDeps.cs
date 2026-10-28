using System;
using System.Collections.Generic;
using System.Net.Sockets;
using System.Text.Json.Serialization;
using System.Threading.Tasks;

namespace CashRegister
{
    /// <summary>
    /// 打印代理的服务端依赖（C44-07）：poll / intent / ack 三个动作。
    /// 生产实现为 <see cref="ApiClientPrintApi"/>；测试可注入假实现，真实覆盖执行顺序与失败分支。
    /// </summary>
    public interface IPrintAgentApi
    {
        Task<PrintTaskPollResponse?> PollAsync(int max);
        Task IntentAsync(long taskId);
        Task AckAsync(List<PrintAckResult> results, List<object> probe);
        /// <summary>
        /// C47-02：heartbeat-only 心跳（不领取任务、不改写打印任务）。
        /// 暂停领取期间由 <see cref="PrintAgent"/> 每轮调用，保证「在线但积压」不被判离线。
        /// </summary>
        Task HeartbeatAsync();
    }

    /// <summary>单个任务的 ack 结果项（wire 字段与后端 PrintTaskTrait::actionPrintTaskAck 对齐）</summary>
    public sealed class PrintAckResult
    {
        [JsonPropertyName("id")] public long Id { get; set; }
        [JsonPropertyName("ok")] public bool Ok { get; set; }
        [JsonPropertyName("execState")] public string ExecState { get; set; } = "failed";
        [JsonPropertyName("errorCode")] public string ErrorCode { get; set; } = string.Empty;
        [JsonPropertyName("error")] public string Error { get; set; } = string.Empty;
    }

    /// <summary>
    /// 字节投递依赖（C44-07）：net 走 TCP RAW 9100（<see cref="TcpPrintTransport"/>），
    /// 测试注入假传输以构造「连接失败（零字节）」与「连接后中断（可能已写字节）」两类结局。
    /// </summary>
    public interface IPrintTransport
    {
        /// <summary>
        /// 连接阶段的失败必须抛 <see cref="PrintConnectException"/>（零字节 ⇒ 确定失败可重试）；
        /// 连接建立后的异常原样抛出（可能已写字节 ⇒ uncertain）。
        /// </summary>
        void SendRaw(string ip, int port, byte[] bytes);
    }

    /// <summary>连接阶段异常（零字节写出 ⇒ 确定失败，可重试）</summary>
    public sealed class PrintConnectException : Exception
    {
        public PrintConnectException(string message) : base(message) { }
        public PrintConnectException(string message, Exception inner) : base(message, inner) { }
    }

    /// <summary>
    /// 本机打印机不存在/未就绪（零字节写出 ⇒ 确定失败，且**不可重试**：
    /// 重试同一台不存在的打印机没有意义，须人工修配置后补打）。
    /// </summary>
    public sealed class PrintPrinterMissingException : Exception
    {
        public PrintPrinterMissingException(string message) : base(message) { }
    }

    /// <summary>TCP RAW 9100 透传（生产实现）：连接超时 3 秒，期间失败归为连接阶段</summary>
    public sealed class TcpPrintTransport : IPrintTransport
    {
        private readonly int _timeoutSeconds;

        public TcpPrintTransport(int timeoutSeconds = 3)
        {
            _timeoutSeconds = Math.Max(1, timeoutSeconds);
        }

        public void SendRaw(string ip, int port, byte[] bytes)
        {
            using var c = new TcpClient();
            try
            {
                var ar = c.BeginConnect(ip, port, null, null);
                if (!ar.AsyncWaitHandle.WaitOne(TimeSpan.FromSeconds(_timeoutSeconds)))
                {
                    c.Close();
                    throw new PrintConnectException($"连接 {ip}:{port} 超时（{_timeoutSeconds}s）");
                }
                c.EndConnect(ar);
            }
            catch (PrintConnectException)
            {
                throw;
            }
            catch (Exception ex)
            {
                throw new PrintConnectException($"连接 {ip}:{port} 失败：{ex.Message}", ex);
            }

            using var s = c.GetStream();
            s.Write(bytes, 0, bytes.Length);
            s.Flush();
        }
    }
}
