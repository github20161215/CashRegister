using System;
using System.Collections.Generic;
using System.Threading.Tasks;

namespace CashRegister
{
    /// <summary>
    /// PrintAgent 生产装配（C44-07 拆分）：单独成文件，因为依赖 ApiClient，
    /// 而测试工程只链接 PrintAgent.cs + PrintAgentDeps.cs（不拖入整个 HTTP 客户端栈）。
    /// </summary>
    internal sealed partial class PrintAgent
    {
        /// <summary>
        /// 启动打印代理轮询（生产入口）。
        /// 必须传 Func 而非缓存 ApiClient 引用：收银端有「后端地址自愈 / 应急改址」能力，
        /// 切换地址时会整体重建 ApiClient，若自己缓存引用，换址后打印会静默失效。
        /// </summary>
        public static PrintAgent Start(Func<ApiClient> clientProvider)
        {
            int timeoutSeconds = 10;
            string? configured = Environment.GetEnvironmentVariable("LSF_PRINT_TCP_TIMEOUT_SECONDS");
            if (int.TryParse(configured, out int parsed) && parsed >= 1 && parsed <= 60) {
                timeoutSeconds = parsed;
            }
            var agent = new PrintAgent(
                new ApiClientPrintApi(() => clientProvider()),
                new TcpPrintTransport(timeoutSeconds),
                FilePrintLedgerStore.Instance);
            agent.StartTimer();
            return agent;
        }
    }

    /// <summary>
    /// ApiClient 适配层：每次调用取最新客户端（换址会整体重建 ApiClient，缓存引用会静默失效）。
    /// </summary>
    public sealed class ApiClientPrintApi : IPrintAgentApi
    {
        private readonly Func<ApiClient?> _getClient;

        public ApiClientPrintApi(Func<ApiClient?> getClient)
        {
            _getClient = getClient;
        }

        private ApiClient Client =>
            _getClient() ?? throw new InvalidOperationException("ApiClient 未就绪（未登录或地址未配置）");

        public Task<PrintTaskPollResponse?> PollAsync(int max) => Client.PrintTaskPollAsync(max);

        public Task IntentAsync(long taskId) => Client.PrintTaskIntentAsync(taskId);

        public Task AckAsync(List<PrintAckResult> results, List<object> probe)
            => Client.PrintTaskAckAsync(results, probe);

        public Task HeartbeatAsync() => Client.PrintTaskHeartbeatAsync();
    }
}
