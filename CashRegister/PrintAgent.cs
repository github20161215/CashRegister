using System;
using System.Collections.Generic;
using System.Linq;
using System.Net.Http.Json;
using System.Net.Sockets;
using System.Text.Json;
using System.Text.Json.Serialization;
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
        public string Payload { get; set; } = "";     // base64 ESC/POS
        public int Copies { get; set; } = 1;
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
    /// </summary>
    internal sealed class PrintAgent
    {
        // 轮询间隔（毫秒）
        private const int POLL_INTERVAL = 3000;
        // TCP 连接超时（秒）
        private const int TCP_TIMEOUT = 3;

        private readonly Func<ApiClient> _getClient;
        private System.Threading.Timer? _timer;
        private int _running = 0; // 0=空闲 1=执行中（防重入）

        /// <summary>会话失效（AuthGate code=401）：触发一次后自动暂停轮询，待登录/绑定成功后由宿主调 Resume() 恢复</summary>
        public event Action? SessionExpired;

        private PrintAgent(Func<ApiClient> getClient)
        {
            _getClient = getClient;
        }

        /// <summary>
        /// 启动打印代理轮询。
        /// 必须传 Func 而非缓存 ApiClient 引用：收银端有「后端地址自愈 / 应急改址」能力，
        /// 切换地址时会整体重建 ApiClient，若自己缓存引用，换址后打印会静默失效。
        /// </summary>
        public static PrintAgent Start(Func<ApiClient> clientProvider)
        {
            var agent = new PrintAgent(clientProvider);
            // 立即跑一轮，之后每 3 秒触发
            agent._timer = new System.Threading.Timer(
                callback: _ => { _ = agent.TickAsync(); },
                state: null,
                dueTime: 1000,           // 启动 1 秒后首次执行
                period: POLL_INTERVAL);
            return agent;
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
            _timer = new System.Threading.Timer(
                callback: _ => agentTick(),
                state: null,
                dueTime: 1000,
                period: POLL_INTERVAL);
        }

        // Resume 与 Start 共用的 tick 目标（保持行为一致）
        private void agentTick() { _ = TickAsync(); }

        /// <summary>单轮：poll → 逐条执行 → 批量 ack</summary>
        private async Task TickAsync()
        {
            // 防重入：上一轮还没跑完就跳过（网络慢时不叠加）
            if (Interlocked.CompareExchange(ref _running, 1, 0) != 0)
                return;

            try
            {
                var client = _getClient();
                if (client == null) return;

                // 1. poll 拉取任务 + 探测清单
                var pollResp = await client.PrintTaskPollAsync(5);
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
                var results = new List<object>();
                var probeResults = new List<object>();

                // 2. 逐条执行打印任务
                foreach (var t in data.Tasks)
                {
                    bool ok = false;
                    string error = "";

                    try
                    {
                        var bytes = Convert.FromBase64String(t.Payload);
                        if (t.Copies > 1)
                            bytes = RepeatBytes(bytes, t.Copies);

                        if (t.Route == "local")
                        {
                            // 本机驱动打印（USB / 蓝牙）—— 复用现有 ReceiptPrinter
                            // TODO: 如需 local 路由，在此调 ReceiptPrinter.PrintTo(t.LocalName, ...)
                            // 目前后端只走 net 路由，local 预留
                            ok = false;
                            error = "本机打印尚未实现 local 路由";
                        }
                        else
                        {
                            // 网口 RAW 9100 透传
                            SendRaw(t.Ip, t.Port, bytes);
                            ok = true;
                        }
                    }
                    catch (Exception ex)
                    {
                        ok = false;
                        error = ex.Message.Length > 200 ? ex.Message[..200] : ex.Message;
                    }

                    results.Add(new { id = t.Id, ok, error });
                }

                // 3. 探测：对本店网口打印机做 TCP 连通性测试
                foreach (var p in data.Probe)
                {
                    bool online;
                    try
                    {
                        using var c = new TcpClient();
                        var ar = c.BeginConnect(p.Ip, p.Port, null, null);
                        var completed = ar.AsyncWaitHandle.WaitOne(TimeSpan.FromSeconds(TCP_TIMEOUT));
                        online = completed && c.Connected;
                        if (c.Connected) c.Close();
                    }
                    catch
                    {
                        online = false;
                    }
                    probeResults.Add(new { printerId = p.PrinterId, online });
                }

                // 4. 批量回传结果
                if (results.Count > 0 || probeResults.Count > 0)
                {
                    await client.PrintTaskAckAsync(results, probeResults);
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

        /// <summary>网口 RAW 9100 透传：字节原样写，不解析。连接超时 3 秒。</summary>
        private static void SendRaw(string ip, int port, byte[] bytes)
        {
            using var c = new TcpClient();
            var ar = c.BeginConnect(ip, port, null, null);
            if (!ar.AsyncWaitHandle.WaitOne(TimeSpan.FromSeconds(TCP_TIMEOUT)))
            {
                c.Close();
                throw new TimeoutException($"连接 {ip}:{port} 超时（{TCP_TIMEOUT}s）");
            }
            c.EndConnect(ar);
            using var s = c.GetStream();
            s.Write(bytes, 0, bytes.Length);
            s.Flush();
        }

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
