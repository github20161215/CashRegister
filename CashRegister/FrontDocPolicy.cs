using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Text.Json;
using System.Text.Json.Serialization;
using System.Threading.Tasks;

namespace CashRegister
{
    /// <summary>
    /// 前台小票机「按单据类型开关」的本机执行策略（2026-11-19）。
    ///
    /// 规则来源只有服务端 tbl_printers.front_doc_types：本机不维护第二份规则。
    /// - 优先使用 printerslist 返回的默认小票机配置；
    /// - 网络失败时使用最后一次成功缓存（离线仍能按门店配置拦截）；
    /// - 从未成功读取且无缓存时 fail-closed（不猜测配置，不允许出前台纸）；
    /// - 成功读取但门店没有启用中的小票机时也 fail-closed（与后端 no_front_printer 一致）。
    ///
    /// 映射与后端 app\print\FrontDocTypes 一致：
    ///   prebill → settle；refund/cancel → refund_cancel；deposit → storage；
    ///   空/未知 → settle（fail-closed，未知类型不能绕过结账单开关）。
    /// </summary>
    internal static class FrontDocPolicy
    {
        private const int Version = 1;
        private static readonly object Gate = new();
        private static readonly TimeSpan Ttl = TimeSpan.FromMinutes(5);

        private static List<string> _types = new();
        private static bool _hasConfig;
        private static bool _configKnown;
        private static bool _refreshing;
        private static string _printerName = string.Empty;
        private static DateTime _fetchedUtc = DateTime.MinValue;

        /// <summary>测试可覆盖的缓存路径</summary>
        internal static string CachePath { get; set; } =
            Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "front-doc-types-cache.json");

        internal sealed class FileModel
        {
            public int Version { get; set; }
            public bool HasConfig { get; set; }
            public List<string> Types { get; set; } = new();
            public string PrinterName { get; set; } = string.Empty;
            public string CachedAt { get; set; } = string.Empty;
        }

        /// <summary>按当前缓存判断单据是否开启前台打印。</summary>
        internal static bool IsEnabled(string docType, out string reason)
        {
            lock (Gate)
            {
                // 严格 fail-closed：没有成功读取过门店打印机配置，不猜测、不许出前台纸。
                if (!_configKnown)
                {
                    reason = "无法确认前台打印配置，请检查打印机设置或网络";
                    return false;
                }
                if (!_hasConfig)
                {
                    reason = "门店未配置启用中的前台小票机";
                    return false;
                }
                string key = Map(docType);
                if (_types.Contains(key, StringComparer.Ordinal))
                {
                    reason = string.Empty;
                    return true;
                }
                reason = string.IsNullOrEmpty(_printerName)
                    ? "该单据未开启前台打印"
                    : $"「{_printerName}」未开启该单据的前台打印";
                return false;
            }
        }

        /// <summary>
        /// 打印前调用：已有缓存时立即按缓存判断，并在后台刷新；
        /// 从未成功读取时最多等待 1.5s 拉取，失败按旧行为放行，避免离线打印被网络超时卡住。
        /// </summary>
        internal static async Task<(bool Enabled, string Reason)> CheckAsync(ApiClient api, string docType)
        {
            bool hasCache;
            lock (Gate) hasCache = _fetchedUtc != DateTime.MinValue;
            if (hasCache)
            {
                _ = RefreshInBackgroundAsync(api);
            }
            else
            {
                await RefreshWithTimeoutAsync(api, 1500);
            }
            bool ok = IsEnabled(docType, out string reason);
            return (ok, reason);
        }

        /// <summary>用服务端最新打印机列表覆盖缓存（保存/检测/列表刷新后调用）。</summary>
        internal static void Set(IEnumerable<PrinterDto>? printers)
        {
            var list = printers?.ToList() ?? new List<PrinterDto>();
            var front = list.FirstOrDefault(p => p.Enabled && string.Equals(p.Type, "小票机", StringComparison.Ordinal));
            var anyFront = front ?? list.FirstOrDefault(p => string.Equals(p.Type, "小票机", StringComparison.Ordinal));
            lock (Gate)
            {
                if (anyFront == null)
                {
                    // 门店已成功读取列表但没有小票机：本机同样不出前台纸（与后端 no_front_printer 一致）。
                    _hasConfig = false;
                    _types = new List<string>();
                    _printerName = string.Empty;
                }
                else if (front == null)
                {
                    // 登记过小票机但全部停用：本机入口也不应继续出前台纸。
                    _hasConfig = true;
                    _types = new List<string>();
                    _printerName = anyFront.Name ?? string.Empty;
                }
                else
                {
                    _hasConfig = true;
                    _types = (front.FrontDocTypes ?? new List<string>())
                        .Select(x => (x ?? string.Empty).Trim().ToLowerInvariant())
                        .Where(x => x.Length > 0)
                        .Distinct(StringComparer.Ordinal)
                        .ToList();
                    _printerName = front.Name ?? string.Empty;
                }
                _configKnown = true;   // 成功读取过服务端列表（即使列表为空）
                _fetchedUtc = DateTime.UtcNow;
                SaveLocked();
            }
        }

        /// <summary>强制下次打印重新拉取（例如门店切换/重新登录）。</summary>
        internal static void Invalidate()
        {
            lock (Gate) _fetchedUtc = DateTime.MinValue;
        }

        private static async Task RefreshInBackgroundAsync(ApiClient api)
        {
            lock (Gate)
            {
                if (_refreshing || DateTime.UtcNow - _fetchedUtc < Ttl) return;
                _refreshing = true;
            }
            try
            {
                await RefreshWithTimeoutAsync(api, 1500);
            }
            finally
            {
                lock (Gate) _refreshing = false;
            }
        }

        /// <summary>
        /// 拉取并覆盖缓存；超时/失败时使用最后一次成功缓存；没有成功缓存则保持
        /// “配置未知”并 fail-closed，保证不会绕过门店未确认的单据开关。
        /// 同时记录本次尝试时间，避免每次出票都等 1.5s。
        /// </summary>
        private static async Task RefreshWithTimeoutAsync(ApiClient api, int timeoutMs)
        {
            var fetch = api.GetPrintersAsync();
            var done = await Task.WhenAny(fetch, Task.Delay(timeoutMs));
            if (done == fetch)
            {
                try
                {
                    var list = await fetch;
                    Set(list);
                    return;
                }
                catch
                {
                    // 网络失败：落回缓存
                }
            }
            else
            {
                _ = fetch.ContinueWith(static t => { _ = t.Exception; }, TaskScheduler.Default);
            }
            lock (Gate)
            {
                if (_fetchedUtc == DateTime.MinValue) LoadLocked();
                // 即使无缓存也标记本次尝试时间，避免每次出票都等 1.5s。
                _fetchedUtc = DateTime.UtcNow;
            }
        }

        private static string Map(string docType)
        {
            string t = (docType ?? string.Empty).Trim().ToLowerInvariant();
            switch (t)
            {
                case "":
                case "settle":
                    return "settle";
                case "prebill":
                    return "settle";
                case "refund":
                case "cancel":
                    return "refund_cancel";
                case "deposit":
                    return "storage";
                default:
                    return t;
            }
        }

        private static void SaveLocked()
        {
            try
            {
                string path = CachePath;
                var model = new FileModel
                {
                    Version = Version,
                    HasConfig = _hasConfig,
                    Types = _types.ToList(),
                    PrinterName = _printerName,
                    CachedAt = DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss"),
                };
                string? dir = Path.GetDirectoryName(path);
                if (!string.IsNullOrWhiteSpace(dir)) Directory.CreateDirectory(dir);
                string tmp = path + ".tmp";
                File.WriteAllText(tmp, JsonSerializer.Serialize(model, JsonOpts));
                if (File.Exists(path)) File.Replace(tmp, path, null);
                else File.Move(tmp, path);
            }
            catch
            {
                // 缓存写入失败不影响出票；下次成功读取会再写。
            }
        }

        private static void LoadLocked()
        {
            try
            {
                string path = CachePath;
                if (!File.Exists(path)) return;
                var model = JsonSerializer.Deserialize<FileModel>(File.ReadAllText(path), JsonOpts);
                if (model == null || model.Version != Version) return;
                _hasConfig = model.HasConfig;
                _types = (model.Types ?? new List<string>())
                    .Select(x => (x ?? string.Empty).Trim().ToLowerInvariant())
                    .Where(x => x.Length > 0)
                    .Distinct(StringComparer.Ordinal)
                    .ToList();
                _printerName = model.PrinterName ?? string.Empty;
                _configKnown = true;
                _fetchedUtc = DateTime.UtcNow;
            }
            catch
            {
                // 缓存损坏：保持“未知”，按旧行为放行。
            }
        }

        private static readonly JsonSerializerOptions JsonOpts = new()
        {
            PropertyNameCaseInsensitive = true,
            PropertyNamingPolicy = JsonNamingPolicy.CamelCase,
            DefaultIgnoreCondition = JsonIgnoreCondition.WhenWritingNull,
            WriteIndented = false,
        };
    }
}
