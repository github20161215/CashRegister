using Microsoft.Web.WebView2.Core;
using System;
using System.Drawing.Printing;
using System.Globalization;
using System.IO;
using System.Net.NetworkInformation;
using System.Text.Json;
using System.Threading;
using System.Threading.Tasks;
using System.Windows.Forms;

namespace CashRegister
{
    public partial class Form1 : Form
    {
        private Microsoft.Web.WebView2.WinForms.WebView2 webView;
        private ApiClient api = CreateApiClient();
        private PrintAgent? _printAgent;   // 打印代理：后端上云后由本机代投网络打印机

        // 后端地址：优先读 exe 目录 server.json 的 {"url":"http://x.x.x.x:8081/"}，缺省 localhost
        private static ApiClient CreateApiClient()
        {
            try
            {
                string cfg = Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "server.json");
                if (File.Exists(cfg))
                {
                    var doc = JsonSerializer.Deserialize<JsonElement>(File.ReadAllText(cfg));
                    if (doc.TryGetProperty("url", out var u))
                    {
                        var url = u.GetString();
                        if (!string.IsNullOrWhiteSpace(url))
                            return new ApiClient(url.TrimEnd('/') + "/");
                    }
                }
            }
            catch { }
            return new ApiClient("http://localhost:8081/");
        }

        // ===== 网络状态监测 =====
        private System.Windows.Forms.Timer netTimer;   // 定时轮询（默认 10 秒）
        private string _lastNetState = null;           // 上次推送的状态，避免同一状态重复刷

        // ===== 页面导航防抖（连点返回白屏）=====
        // 连点两次返回，第二次 GoBack 会打断第一次尚未完成的导航，WebView2 停在半截 → 白屏。
        // 三处保护：600ms 防抖、导航进行中忽略、拦下「返回登录页」。
        private int _navInFlight = 0;                   // 1 = 有导航未完成
        private DateTime _navStartedAt = DateTime.MinValue;
        private DateTime _lastBackAt = DateTime.MinValue;

        public Form1()
        {
            InitializeComponent();
            SetupWebView();
            _printAgent = PrintAgent.Start(() => api);   // 启动打印代理（3 秒轮询，独立于 netTimer）
            _printAgent.SessionExpired += OnSessionExpired;  // 轮询探测到会话失效（401）→ 回登录页
            this.FormClosed += (s, e) => { try { netTimer?.Stop(); } catch { } _printAgent?.Stop(); };
        }

        private async void SetupWebView()
        {

            // 启动即全屏（无边框铺满整个屏幕，配合触摸收银；页面右上角有「关闭软件」按钮）
            this.FormBorderStyle = FormBorderStyle.None;
            this.WindowState = FormWindowState.Maximized;
            this.Text = L.T("AppTitle");                           // 任务栏显示文字
            this.KeyPreview = true;                                // F11 在 全屏 ↔ 1366x768 窗口 之间切换（调试用）
            this.KeyDown += (s, e) => { if (e.KeyCode == Keys.F11) ToggleFullscreen(); };

            webView = new Microsoft.Web.WebView2.WinForms.WebView2();
            webView.Dock = DockStyle.Fill;                         // 填满窗口
            webView.DefaultBackgroundColor = Color.White;          // 初始化期间显示白色，避免黑屏
            this.Controls.Add(webView);

            try
            {
                // 优先用随程序携带的固定版 WebView2 运行时（WebView2Runtime 目录），否则用系统 Evergreen
                // 固定版布局：<目录>\<版本号>\msedgewebview2.exe，向下最多探测两层
                string fixedRuntime = null;
                string vr = Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "WebView2Runtime");
                if (Directory.Exists(vr))
                {
                    foreach (var d in Directory.EnumerateDirectories(vr))
                    {
                        if (File.Exists(Path.Combine(d, "msedgewebview2.exe"))) { fixedRuntime = d; break; }
                        foreach (var d2 in Directory.EnumerateDirectories(d))
                        {
                            if (File.Exists(Path.Combine(d2, "msedgewebview2.exe"))) { fixedRuntime = d; break; }
                        }
                        if (fixedRuntime != null) break;
                    }
                }

                // 指定独立的用户数据目录（避免默认目录损坏/被占用导致黑屏）
                string userDataFolder = Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "WebView2Data");

                Log($"WebView2 检测: fixedRuntime={fixedRuntime ?? "(空,用系统Evergreen)"}");
                Microsoft.Web.WebView2.Core.CoreWebView2Environment env = null;
                if (fixedRuntime != null)
                {
                    try
                    {
                        env = await Microsoft.Web.WebView2.Core.CoreWebView2Environment.CreateAsync(
                            browserExecutableFolder: fixedRuntime,
                            userDataFolder: userDataFolder);
                        Log("固定版运行时初始化成功");
                    }
                    catch (Exception exf)
                    {
                        Log("固定版初始化失败,回退系统Evergreen: " + exf.Message);
                        env = null;
                    }
                }
                if (env == null)
                {
                    env = await Microsoft.Web.WebView2.Core.CoreWebView2Environment.CreateAsync(
                        browserExecutableFolder: null,
                        userDataFolder: userDataFolder);
                }

                await webView.EnsureCoreWebView2Async(env);
                Log("WebView2 初始化成功");
            }
            catch (Exception ex)
            {
                Log("WebView2 初始化失败: " + ex.Message);
                L.ShowMessage(L.T("WebViewInitFailed", ex.Message), L.T("ErrorTitle"),
                    MessageBoxButtons.OK, MessageBoxIcon.Error);
                return;
            }

            // 把网页文件所在的目录设为虚拟主机根目录
            string htmlFolder = Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "wwwroot");
            webView.CoreWebView2.SetVirtualHostNameToFolderMapping(
                "app.local", htmlFolder, CoreWebView2HostResourceAccessKind.Allow);

            // 监听网页发来的消息
            webView.CoreWebView2.WebMessageReceived += OnWebMessageReceived;

            // 把后端基址注入到每个页面（在任何页面脚本执行前生效）。
            // wwwroot 侧 App.imgUrl() 用它把后端返回的相对图片路径（uploads/products/...）
            // 拼成可访问的绝对地址——否则收银台上传的菜品图在点餐 H5 / 点餐宝上打不开。
            try
            {
                await webView.CoreWebView2.AddScriptToExecuteOnDocumentCreatedAsync(
                    "window.__LSF_API_BASE__ = " + JsonSerializer.Serialize(api.BaseUrl) + ";" +
                    "window.__LSF_LOCALE__ = " + JsonSerializer.Serialize(L.Locale) + ";");
            }
            catch (Exception exScript)
            {
                Log("注入宿主环境失败（页面将回落默认配置）：" + exScript.Message);
            }

            // 加载失败时给出提示，并写入日志便于排查
            webView.CoreWebView2.NavigationStarting += (s, e) =>
            {
                Log("开始导航: " + e.Uri);
                _navInFlight = 1;
                _navStartedAt = DateTime.UtcNow;

                // 返回操作落到登录页时拦下来：登录页会自动跳转，来回弹容易白屏。
                bool fromBack = _lastBackAt != DateTime.MinValue
                                && (DateTime.UtcNow - _lastBackAt).TotalMilliseconds < 1000;
                if (fromBack
                    && (e.Uri ?? "").IndexOf("/login.html", StringComparison.OrdinalIgnoreCase) >= 0)
                {
                    e.Cancel = true;
                    Log("返回目标是登录页，已改为回工作台");
                    BeginInvoke(new Action(() => webView.CoreWebView2.Navigate("http://app.local/main.html")));
                }
            };

            webView.CoreWebView2.NavigationCompleted += async (s, e) =>
            {
                _navInFlight = 0;
                Log($"导航完成: IsSuccess={e.IsSuccess}, Status={e.WebErrorStatus}");
                if (!e.IsSuccess)
                {
                    // ConnectionAborted / OperationCanceled 是「新导航打断旧导航」的良性中断，
                    // 快速换页时必现，不弹窗打扰收银员；其余错误也只记日志，避免全屏模式下卡一个模态框。
                    if (e.WebErrorStatus == CoreWebView2WebErrorStatus.ConnectionAborted
                        || e.WebErrorStatus == CoreWebView2WebErrorStatus.OperationCanceled)
                        Log("导航被新页面打断（正常现象，忽略）");
                    else
                        Log("页面加载失败：" + e.WebErrorStatus);
                }

                // 换页后重新推送一次网络状态（新页面需要初始值）
                _lastNetState = null;
                await CheckNetworkAsync();

                // 强制触发一次重绘（规避 WebView2 首帧不绘制的已知问题）
                BeginInvoke(new Action(() =>
                {
                    var h = Height;
                    Height = h + 1;
                    Height = h;
                    Log("已触发强制重绘");
                }));

                // 运行时自诊断：检查 DOM 并截图
                try
                {
                    var info = await webView.CoreWebView2.ExecuteScriptAsync(
                        "JSON.stringify({title:document.title," +
                        "bodyLen:document.body?document.body.innerHTML.length:-1," +
                        "containerH:(function(){var el=document.querySelector('.login-container');return el?el.offsetHeight:null;})()," +
                        "panels:document.querySelectorAll('.brand-panel,.form-panel').length})");
                    Log("DOM诊断: " + info);

                    using var ms = new MemoryStream();
                    await webView.CoreWebView2.CapturePreviewAsync(
                        Microsoft.Web.WebView2.Core.CoreWebView2CapturePreviewImageFormat.Png, ms);
                    File.WriteAllBytes(
                        Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "webview-preview.png"),
                        ms.ToArray());
                    Log("渲染截图已保存: webview-preview.png");
                }
                catch (Exception ex)
                {
                    Log("诊断失败: " + ex.Message);
                }
            };

            // 启动网络状态监测（页面上的"网络已连接/未连接"指示灯数据来源）
            StartNetworkMonitor();

            // 加载网页
            webView.CoreWebView2.Navigate("http://app.local/login.html");
        }

        // ===================== 会话失效处理 =====================
        /// <summary>
        /// 打印轮询探测到 AuthGate 401（未绑定/未登录/token 过期或被顶）时回调：
        /// 回到登录页重新完成绑定/登录。事件在定时器线程触发，需切回 UI 线程导航；
        /// 当前已在登录页时跳过，避免用户输入绑定码/账号到一半被刷新丢失。
        /// 轮询已被 PrintAgent 暂停，登录或绑定成功后由对应 case 调 Resume() 恢复。
        /// </summary>
        private void OnSessionExpired()
        {
            Log("会话失效（AuthGate 401），返回登录页，打印轮询已暂停");
            try
            {
                BeginInvoke(new Action(() =>
                {
                    try
                    {
                        var src = webView?.CoreWebView2?.Source ?? "";
                        if (src.IndexOf("login.html", StringComparison.OrdinalIgnoreCase) < 0)
                            webView.CoreWebView2.Navigate("http://app.local/login.html");
                    }
                    catch (Exception ex) { Log("跳转登录页失败: " + ex.Message); }
                }));
            }
            catch { /* 窗口已关闭，忽略 */ }
        }

        // ===================== 网络状态监测 =====================
        /// <summary>
        /// 启动网络监测：启动时先测一次，之后每 10 秒轮询一次，
        /// 并在系统网络状态变化（拔网线 / 断 WiFi）时立即重测。
        /// </summary>
        private void StartNetworkMonitor()
        {
            _ = CheckNetworkAsync();

            try
            {
                NetworkChange.NetworkAvailabilityChanged += (s, e) =>
                {
                    // 该事件在后台线程触发，需切回 UI 线程再处理
                    try { BeginInvoke(new Action(() => { _ = CheckNetworkAsync(); })); }
                    catch { /* 窗口已关闭，忽略 */ }
                };
            }
            catch (Exception ex) { Log("注册网络变化事件失败: " + ex.Message); }

            netTimer = new System.Windows.Forms.Timer { Interval = 10000 };
            netTimer.Tick += (s, e) => { _ = CheckNetworkAsync(); };
            netTimer.Start();

            Log("网络状态监测已启动（间隔 10 秒）");
        }

        /// <summary>
        /// 检测一次网络状态并推送给页面（仅在状态发生变化时推送）。
        /// state 取值：
        ///   online          —— 本机有网络 且 收银服务可达（绿色）
        ///   offline         —— 本机网络断开（红色）
        ///   service-offline —— 本机有网络，但连不上收银服务（橙色）
        /// </summary>
        private async Task CheckNetworkAsync()
        {
            if (webView?.CoreWebView2 == null) return;

            bool hasNetwork;
            try { hasNetwork = NetworkInterface.GetIsNetworkAvailable(); }
            catch { hasNetwork = true; }   // 探测本身异常时不误报"断网"

            // Offline installs use 127.0.0.1 and must remain usable even when
            // Windows has no WLAN/Ethernet interface up. The backend probe is
            // authoritative; GetIsNetworkAvailable() only distinguishes a
            // failed remote/LAN connection from a machine with no network.
            bool serviceOk = await api.PingAsync(2000);
            string state;
            string detail;
            if (serviceOk)
            {
                state = "online";
                detail = hasNetwork
                    ? "本机网络与收银服务均正常"
                    : "本机收银服务正常（当前离线单机模式）";
            }
            else if (!hasNetwork)
            {
                state = "offline";
                detail = "本机网络已断开，且收银服务不可达";
            }
            else
            {
                state = "service-offline";
                detail = "本机有网络，但连接不上收银服务（localhost:8081），请检查服务是否已启动";
            }

            // 状态没变化就不重复推送
            if (_lastNetState == state) return;
            _lastNetState = state;

            Log($"网络状态: {state} —— {detail}");

            try
            {
                var msg = new
                {
                    action = "networkStatus",
                    data = new
                    {
                        state,
                        online = state == "online",
                        network = hasNetwork,
                        service = serviceOk,
                        detail,
                        checkedAt = DateTime.Now.ToString("HH:mm:ss", CultureInfo.InvariantCulture)
                    }
                };
                webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msg, JsonOpts));
            }
            catch (Exception ex) { Log("推送网络状态失败: " + ex.Message); }

            // 连不上后端 → 尝试候选地址自愈（内部有 60s 节流与并发保护）
            if (state == "service-offline") _ = TrySelfHealAsync();
            // 首次连通时把「当前地址 + 店铺」记入候选簿，供以后自愈使用
            if (serviceOk && !_bootRemembered) { _bootRemembered = true; _ = RememberCurrentAsync(); }
        }

        // ===================== 服务器地址自愈（应急改址） =====================
        // 为什么做成本地能力：后端地址变化时收银端连不上后端、登录页同样连不上，
        // 根本没法走后端鉴权 → 所以「改地址」这一步必须不依赖后端。
        // 鉴权如何绕开死结：新地址 ping 通之后，拿店长账号去【新地址】登录校验，
        // 不依赖旧后端，也就不存在「要先连上才能鉴权」的循环。
        // 两层策略：① 候选地址簿自愈（无感自动切）② 手动填写 + 店长校验。
        // 【2026-10-11】原第一层「扫网段找后端」（原生 TCP 扫 192.168.x.1-254 的 8081）
        //   已删除：那是「后端跑在店里」时代的产物，现在后端只在云端，
        //   店里网段里扫不出任何后端，纯属白等 8 秒 + 误导。别再按旧思路加回来。

        private const int ApiPort = 8081;
        private static readonly string ServerCfgPath = Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "server.json");
        private static readonly string CandidateCfgPath = Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "api_candidates.json");
        private static readonly string[] ManagerRoles = { "店长", "老板", "管理员" };
        private static readonly HttpClient ProbeHttp = new HttpClient { Timeout = System.Threading.Timeout.InfiniteTimeSpan };
        private bool _healing = false;
        private bool _bootRemembered = false;
        private DateTime _lastHealAt = DateTime.MinValue;

        private class ApiCandidate
        {
            public string url { get; set; } = "";
            public string shop { get; set; } = "";
            public string shopCode { get; set; } = "";
            public bool ok { get; set; } = true;
        }

        private class ApiAddressBook
        {
            public string lastShopCode { get; set; } = "";
            public string lastShopName { get; set; } = "";
            public List<ApiCandidate> items { get; set; } = new List<ApiCandidate>();
        }

        /// <summary>规范化基址：补协议 + 去尾斜杠；空串原样返回</summary>
        private static string NormalizeBase(string url)
        {
            var u = (url ?? "").Trim();
            if (u.Length == 0) return "";
            if (!u.StartsWith("http://", StringComparison.OrdinalIgnoreCase) &&
                !u.StartsWith("https://", StringComparison.OrdinalIgnoreCase)) u = "http://" + u;
            return u.TrimEnd('/');
        }

        /// <summary>去重比较用键</summary>
        private static string BaseKey(string url) { return NormalizeBase(url).ToLowerInvariant(); }

        /// <summary>
        /// 离线版 LAN 地址：初始化/update-lan-url 写入 ProgramData 的 server.json /
        /// installation.json。收银端自身走 127.0.0.1，但「服务器地址」页面和二维码
        /// 必须展示手机/其他电脑可访问的地址。
        /// </summary>
        private static (string lanUrl, string lanIp, bool found) ReadLanEndpointInfo()
        {
            try
            {
                string dir = Path.Combine(
                    Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData),
                    "Lishoufu", "config");
                foreach (var name in new[] { "server.json", "installation.json" })
                {
                    string path = Path.Combine(dir, name);
                    if (!File.Exists(path)) continue;
                    using var doc = JsonDocument.Parse(File.ReadAllText(path));
                    string? url = null;
                    if (doc.RootElement.TryGetProperty("lanUrl", out var u))
                        url = u.GetString();
                    if (string.IsNullOrWhiteSpace(url) && doc.RootElement.TryGetProperty("lanIp", out var ipEl))
                    {
                        var ip = ipEl.GetString();
                        if (!string.IsNullOrWhiteSpace(ip))
                            url = "http://" + ip + ":8081/";
                    }
                    if (string.IsNullOrWhiteSpace(url)) continue;
                    url = url!.Trim();
                    if (!url.EndsWith("/", StringComparison.Ordinal)) url += "/";
                    string host = "";
                    try { host = new Uri(url).Host; } catch { }
                    return (url, host, true);
                }
            }
            catch { }
            return ("", "", false);
        }

        private static string? ReadServerUrl()
        {
            try
            {
                if (File.Exists(ServerCfgPath))
                {
                    using var doc = JsonDocument.Parse(File.ReadAllText(ServerCfgPath));
                    if (doc.RootElement.TryGetProperty("url", out var u))
                    {
                        var s = u.GetString();
                        if (!string.IsNullOrWhiteSpace(s)) return NormalizeBase(s!);
                    }
                }
            }
            catch { }
            return null;
        }

        private static void WriteServerUrl(string url)
        {
            try
            {
                File.WriteAllText(ServerCfgPath, JsonSerializer.Serialize(
                    new Dictionary<string, string> { { "url", NormalizeBase(url) + "/" } },
                    new JsonSerializerOptions { WriteIndented = true }));
            }
            catch { }
        }

        private static ApiAddressBook LoadAddressBook()
        {
            try
            {
                if (File.Exists(CandidateCfgPath))
                {
                    var bk = JsonSerializer.Deserialize<ApiAddressBook>(File.ReadAllText(CandidateCfgPath));
                    if (bk != null)
                    {
                        if (bk.items == null) bk.items = new List<ApiCandidate>();
                        return bk;
                    }
                }
            }
            catch { }
            return new ApiAddressBook();
        }

        private static void SaveAddressBook(ApiAddressBook bk)
        {
            try { File.WriteAllText(CandidateCfgPath, JsonSerializer.Serialize(bk, new JsonSerializerOptions { WriteIndented = true })); }
            catch { }
        }

        /// <summary>把一次成功连接记入候选簿（最近成功的排最前，最多留 8 条）</summary>
        private void RememberCandidate(string url, string shop, string shopCode)
        {
            var bk = LoadAddressBook();
            var key = BaseKey(url);
            bk.items.RemoveAll(c => BaseKey(c.url) == key);
            bk.items.Insert(0, new ApiCandidate { url = NormalizeBase(url), shop = shop, shopCode = shopCode, ok = true });
            if (bk.items.Count > 8) bk.items.RemoveRange(8, bk.items.Count - 8);
            if (!string.IsNullOrEmpty(shopCode)) { bk.lastShopCode = shopCode; bk.lastShopName = shop; }
            SaveAddressBook(bk);
        }

        /// <summary>启动后首次连通：把当前地址与店铺记入候选簿（自愈的种子数据）</summary>
        private async Task RememberCurrentAsync()
        {
            try
            {
                var pr = await ProbeAsync(api.BaseUrl, 2500);
                if (pr.ok) RememberCandidate(api.BaseUrl, pr.shop, pr.shopCode);
            }
            catch { }
        }

        /// <summary>探测某基址是不是本项目的后端（免鉴权 kds-ping，返回店铺名便于核对）</summary>
        private static async Task<(bool ok, string shop, string shopCode, long ms, string msg)> ProbeAsync(string url, int timeoutMs = 2500)
        {
            var baseUrl = NormalizeBase(url);
            if (baseUrl.Length == 0) return (false, "", "", 0, "地址为空");
            var sw = System.Diagnostics.Stopwatch.StartNew();
            try
            {
                using var cts = new System.Threading.CancellationTokenSource(timeoutMs);
                using var resp = await ProbeHttp.GetAsync(baseUrl + "/index.php?r=tblgoods/kds-ping", cts.Token);
                var body = await resp.Content.ReadAsStringAsync(cts.Token);
                sw.Stop();
                if (!resp.IsSuccessStatusCode) return (false, "", "", sw.ElapsedMilliseconds, "HTTP " + (int)resp.StatusCode);
                using var doc = JsonDocument.Parse(body);
                var r = doc.RootElement;
                if (!(r.TryGetProperty("ok", out var okEl) && okEl.ValueKind == JsonValueKind.True))
                    return (false, "", "", sw.ElapsedMilliseconds, "该地址不是收银后端");
                var shop = r.TryGetProperty("shop", out var s) ? (s.GetString() ?? "") : "";
                var code = r.TryGetProperty("shopCode", out var sc) ? (sc.GetString() ?? "") : "";
                return (true, shop, code, sw.ElapsedMilliseconds, "OK");
            }
            catch (OperationCanceledException) { sw.Stop(); return (false, "", "", sw.ElapsedMilliseconds, "连接超时"); }
            catch (Exception ex) { sw.Stop(); return (false, "", "", sw.ElapsedMilliseconds, ex.Message); }
        }

        /// <summary>切换后端基址：写 server.json → 重建 ApiClient → 重注入页面基址 → 重推网络状态</summary>
        private async Task ApplyApiBaseAsync(string url, string? token)
        {
            var baseUrl = NormalizeBase(url);
            if (baseUrl.Length == 0) throw new InvalidOperationException("请填写服务器地址");

            var pr = await ProbeAsync(baseUrl, 2500);
            if (!pr.ok) throw new InvalidOperationException("无法连接该地址：" + pr.msg);

            // HttpClient.BaseAddress 首次请求后不可修改 → 必须整体重建，不能改字符串
            var oldUrl = api.BaseUrl;
            api = new ApiClient(baseUrl + "/");
            if (!string.IsNullOrEmpty(token)) api.SetAuthToken(token!);
            WriteServerUrl(baseUrl);
            RememberCandidate(baseUrl, pr.shop, pr.shopCode);

            try
            {
                if (webView?.CoreWebView2 != null)
                {
                    // 页面侧拼图片等静态资源地址用（后端只存相对路径）
                    await webView.CoreWebView2.ExecuteScriptAsync(
                        "window.__LSF_API_BASE__ = " + JsonSerializer.Serialize(api.BaseUrl) + ";");
                }
            }
            catch (Exception ex) { Log("重新注入后端基址失败: " + ex.Message); }

            _lastNetState = null;          // 强制重推网络状态，让指示灯立刻刷新
            _bootRemembered = true;
            await CheckNetworkAsync();
            Log($"后端地址已切换：{oldUrl} → {baseUrl}（{pr.shop}）");
        }

        /// <summary>候选地址自愈：连不上时并发探测候选择优，命中即自动切换</summary>
        private async Task TrySelfHealAsync()
        {
            if (_healing) return;
            if ((DateTime.Now - _lastHealAt).TotalSeconds < 60) return;
            _healing = true; _lastHealAt = DateTime.Now;
            try
            {
                var bk = LoadAddressBook();
                var curKey = BaseKey(api.BaseUrl);
                var cands = new List<string>();
                foreach (var c in bk.items)
                    if (BaseKey(c.url) != curKey && !cands.Contains(c.url)) cands.Add(c.url);
                if (cands.Count == 0) { Log("后端不可达，且无历史候选地址可尝试"); return; }

                foreach (var u in cands)
                {
                    var pr = await ProbeAsync(u, 2000);
                    if (!pr.ok) continue;

                    bool sameShop = string.IsNullOrEmpty(bk.lastShopCode) ||
                                    string.IsNullOrEmpty(pr.shopCode) ||
                                    pr.shopCode == bk.lastShopCode;
                    if (sameShop)
                    {
                        Log($"自愈：候选地址可用，自动切换 → {u}（{pr.shop}）");
                        await ApplyApiBaseAsync(u, null);
                        PushToPage("apiBaseChanged", new { from = curKey, to = u, shop = pr.shop, auto = true });
                    }
                    else
                    {
                        // 店铺对不上（可能连到了隔壁门店的后端）→ 不自动切，只提示
                        Log($"自愈：{u} 可连通但店铺不符（{pr.shopCode} ≠ {bk.lastShopCode}），不自动切换");
                        PushToPage("apiBaseSuggest", new { url = u, shop = pr.shop, shopCode = pr.shopCode, reason = "店铺不一致" });
                    }
                    return;
                }
                Log("自愈：全部历史候选地址均不可达");
            }
            catch (Exception ex) { Log("自愈异常: " + ex.Message); }
            finally { _healing = false; }
        }

        private void PushToPage(string action, object data)
        {
            try { webView?.CoreWebView2?.PostWebMessageAsJson(JsonSerializer.Serialize(new { action, data }, JsonOpts)); }
            catch { }
        }

        /// <summary>F11 切换 全屏 ↔ 普通窗口（调试时方便看到任务栏/其它窗口）</summary>
        private void ToggleFullscreen()
        {
            if (this.FormBorderStyle == FormBorderStyle.None)
            {
                this.WindowState = FormWindowState.Normal;
                this.FormBorderStyle = FormBorderStyle.Sizable;
                this.Size = new Size(1366, 768);
            }
            else
            {
                this.FormBorderStyle = FormBorderStyle.None;
                this.WindowState = FormWindowState.Maximized;
            }
            PushWindowState();
        }

        /// <summary>
        /// 「向下还原」：最大化 → 居中窗口（桌面露出来，方便不配键鼠的收银员回到 Windows）；
        /// 窗口态 → 重新最大化。全程保持无边框，避免系统标题栏和页面自绘按钮重复。
        /// </summary>
        private void SetRestoreDown(bool restore)
        {
            if (restore)
            {
                var wa = Screen.FromControl(this).WorkingArea;
                int w = Math.Max(640, Math.Min(1200, wa.Width - 80));
                int h = Math.Max(480, Math.Min(760, wa.Height - 80));
                this.FormBorderStyle = FormBorderStyle.None;
                this.WindowState = FormWindowState.Normal;
                this.Size = new Size(w, h);
                this.Location = new Point(wa.Left + (wa.Width - w) / 2, wa.Top + (wa.Height - h) / 2);
            }
            else
            {
                this.FormBorderStyle = FormBorderStyle.None;
                this.WindowState = FormWindowState.Maximized;
            }
            PushWindowState();
        }

        /// <summary>把当前「是否最大化」回报给页面，页面据此切换「向下还原 / 最大化」按钮文案</summary>
        private void PushWindowState()
        {
            PushToPage("appWindowState", new { maximized = this.WindowState == FormWindowState.Maximized });
        }

        // 简易日志（写在 exe 目录下 webview.log）
        private void Log(string msg)
        {
            try
            {
                File.AppendAllText(
                    Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "webview.log"),
                    $"[{DateTime.Now:HH:mm:ss}] {msg}\r\n");
            }
            catch { /* 日志失败不影响主流程 */ }
        }

        /// <summary>
        /// 桌台写操作统一回执：先把结果回传给页面（弹提示用），成功时再刷新一次桌台数据。
        /// 页面监听 action = "tableActionResult"（含 success / message / code / httpStatus /
        /// networkError / actionKind，C40-04 + C41-01）与 "renderTables"。
        /// actionKind：携带幂等键的动作必须回传确定槽名（kdsFlag→"rush-kds"、
        /// printEvent→"rush-event"、submitTableOrder→"order"），页面按它精确清槽；
        /// 不持幂等键的操作（开台/转台/并台等）留空，页面不做清槽动作。
        /// </summary>
        private async Task PostTableResult(SaveResultDto result, int httpStatus = 0, bool networkError = false, string actionKind = "")
        {
            bool ok = result?.Success ?? false;
            string message = string.IsNullOrEmpty(result?.Message)
                ? (ok ? "操作成功" : "操作失败")
                : result!.Message;
            string code = result?.Code ?? "";
            try
            {
                webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                    new { action = "tableActionResult", data = new { success = ok, message, code, httpStatus, networkError, actionKind } }, JsonOpts));
            }
            catch (Exception ex) { Log("回传桌台结果失败: " + ex.Message); }

            if (!ok) return;
            try
            {
                var data = await api.GetTablesAsync();
                webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                    new { action = "renderTables", data }, JsonOpts));
            }
            catch (Exception ex) { Log("刷新桌台数据失败: " + ex.Message); }
        }

        /// <summary>
        /// 解析桌台类原始响应（C40-04）：HTTP 5xx / 非 JSON 响应视为网络异常
        /// （networkError=true，前端保留幂等键原样重试）；正常响应透传后端 code 错误码
        /// （E_ACTION_IN_FLIGHT / E_ACTION_CONFLICT 等），前端按「成功或 4xx≠409」清键。
        /// </summary>
        private static SaveResultDto ParseSaveResult(string raw, int httpStatus, out bool networkError)
        {
            networkError = httpStatus >= 500;
            var r = new SaveResultDto { Message = "服务暂不可用，请稍后重试" };
            if (networkError) return r;   // 5xx：服务端临时故障，不解析业务语义
            r.Message = "";
            try
            {
                using var doc = JsonDocument.Parse(raw);
                var root = doc.RootElement;
                if (root.TryGetProperty("success", out var okEl) && okEl.ValueKind == JsonValueKind.True)
                    r.Success = true;
                // bossOk 形态 {code:200,...}（无 success 键）也视为成功
                else if (root.TryGetProperty("code", out var cEl) && cEl.ValueKind == JsonValueKind.Number
                         && cEl.GetInt32() == 200)
                    r.Success = true;
                if (root.TryGetProperty("message", out var msgEl) && msgEl.ValueKind == JsonValueKind.String)
                    r.Message = msgEl.GetString() ?? "";
                if (root.TryGetProperty("code", out var codeEl) && codeEl.ValueKind == JsonValueKind.String)
                    r.Code = codeEl.GetString() ?? "";
            }
            catch
            {
                // 非 JSON 响应 = 无法确认结果 → 按网络异常处理（保留幂等键）
                networkError = true;
                r = new SaveResultDto { Message = "响应异常，请检查收银服务" };
            }
            return r;
        }

        // ===== 自动升级（设置 → 系统升级）=====
        private bool _updating;

        private static string SvcFail(Exception ex)
            => L.T("ServiceConnectionFailed") + ex.Message;

        /// <summary>
        /// 下载并安装最新增量包。成功后由 upgrade.ps1 关掉本程序、覆盖文件并重新启动，
        /// 所以这里只负责「检查 → 下载 → 校验 md5 → 拉起安装脚本 → 退出」。
        /// </summary>
        private async Task RunUpdateAsync()
        {
            if (_updating) return;
            _updating = true;
            void Send(string action, object data) => PushToPage(action, data);

            try
            {
                Send("updateResult", new { success = true, message = L.T("CheckingUpdates"), phase = "check" });
                var info = await UpdateService.CheckAsync(api.BaseUrl, 10);
                if (!info.Ok)
                {
                    Send("updateResult", new { success = false, message = info.Message, phase = "check" });
                    return;
                }
                if (!info.HasUpdate)
                {
                    Send("updateResult", new { success = false, message = L.T("LatestVersion", info.Current), phase = "check" });
                    return;
                }
                if (!info.CanApply || string.IsNullOrWhiteSpace(info.Url))
                {
                    Send("updateResult", new { success = false, message = info.BlockReason.Length > 0 ? info.BlockReason : L.T("NoIncrementalPackage"), phase = "check" });
                    return;
                }

                Send("updateResult", new { success = true, message = L.T("DownloadingVersion", info.Latest), phase = "download" });
                var last = 0;
                var progress = new Progress<(long got, long total)>(p =>
                {
                    int pct = p.total > 0 ? (int)(p.got * 100 / p.total) : 0;
                    if (pct == last) return;          // 1% 粒度，避免刷爆页面
                    last = pct;
                    Send("updateProgress", new { percent = pct, got = p.got, total = p.total });
                });
                string zip = await UpdateService.DownloadAsync(info.Url, info.Size, progress);

                if (info.Size > 0)
                {
                    long real = new FileInfo(zip).Length;
                    if (real != info.Size)
                    {
                        try { File.Delete(zip); } catch { }
                        Send("updateResult", new { success = false, message = L.T("PackageSizeMismatch", info.Size, real), phase = "verify" });
                        return;
                    }
                }
                if (!string.IsNullOrWhiteSpace(info.Md5))
                {
                    string realMd5 = UpdateService.Md5OfFile(zip);
                    if (!string.Equals(realMd5, info.Md5, StringComparison.OrdinalIgnoreCase))
                    {
                        try { File.Delete(zip); } catch { }
                        Send("updateResult", new { success = false, message = L.T("PackageChecksumFailed"), phase = "verify" });
                        return;
                    }
                }

                Send("updateResult", new { success = true, message = L.T("InstallingRestart"), phase = "install" });
                UpdateService.StartInstaller(zip, force: true);
                Log("自动升级：已拉起 upgrade.ps1，包 " + zip);

                await Task.Delay(3000);              // 让独立升级进程完成启动，再退出宿主
                BeginInvoke((Action)(() =>
                {
                    try { Application.Exit(); } catch { }
                }));
            }
            catch (Exception ex)
            {
                Log("自动升级失败: " + ex.Message);
                Send("updateResult", new { success = false, message = L.T("UpdateFailed", ex.Message), phase = "error" });
            }
            finally
            {
                _updating = false;
            }
        }

        // 处理网页发来的消息
        private async void OnWebMessageReceived(object sender, CoreWebView2WebMessageReceivedEventArgs e)
        {
            string json = e.WebMessageAsJson;
            using var doc = JsonDocument.Parse(json);
            var root = doc.RootElement;
            string action = root.GetProperty("action").GetString();

            switch (action)
            {
                case "loadProductPage":
                {
                    // 商品管理：分页列表（每页 15 条）
                    var req = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText()) ?? new Dictionary<string, object>();
                    ProductPageResponseDto res;
                    try { res = await api.GetProductPageAsync(req); }
                    catch (Exception ex) { res = new ProductPageResponseDto { Success = false, Message = SvcFail(ex) }; }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "productPageResult", data = res }, JsonOpts));
                    break;
                }
                case "productSave":
                {
                    var req = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText()) ?? new Dictionary<string, object>();
                    ProductActionResultDto res;
                    try { res = await api.ProductSaveAsync(req); }
                    catch (Exception ex) { res = new ProductActionResultDto { Success = false, Message = SvcFail(ex) }; }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "productSaveResult", data = res }, JsonOpts));
                    break;
                }
                case "loadProductGroups":
                {
                    ProductGroupOptionsResponseDto res;
                    try { res = await api.GetProductGroupOptionsAsync(); }
                    catch (Exception ex)
                    {
                        res = new ProductGroupOptionsResponseDto { Success = false, Message = SvcFail(ex) };
                    }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "productGroupOptionsResult", data = res }, JsonOpts));
                    break;
                }
                case "saveProductGroup":
                {
                    var req = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText()) ?? new Dictionary<string, object>();
                    ProductGroupSaveResponseDto res;
                    try { res = await api.SaveProductGroupAsync(req); }
                    catch (Exception ex)
                    {
                        res = new ProductGroupSaveResponseDto { Success = false, Message = SvcFail(ex) };
                    }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "productGroupSaveResult", data = res }, JsonOpts));
                    break;
                }
                case "loadPromos":
                {
                    var req = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText()) ?? new Dictionary<string, object>();
                    PromoListResponseDto res;
                    try { res = await api.GetPromoListAsync(req); }
                    catch (Exception ex) { res = new PromoListResponseDto { Success = false, Message = SvcFail(ex) }; }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "promoListResult", data = res }, JsonOpts));
                    break;
                }
                case "promoSave":
                {
                    var req = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText()) ?? new Dictionary<string, object>();
                    PromoActionResultDto res;
                    try { res = await api.PromoSaveAsync(req); }
                    catch (Exception ex) { res = new PromoActionResultDto { Success = false, Message = SvcFail(ex) }; }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "promoSaveResult", data = res }, JsonOpts));
                    break;
                }
                case "promoToggle":
                {
                    var req = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText()) ?? new Dictionary<string, object>();
                    PromoActionResultDto res;
                    try { res = await api.PromoToggleAsync(req); }
                    catch (Exception ex) { res = new PromoActionResultDto { Success = false, Message = SvcFail(ex) }; }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "promoToggleResult", data = res }, JsonOpts));
                    break;
                }
                case "promoCopy":
                {
                    var req = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText()) ?? new Dictionary<string, object>();
                    PromoActionResultDto res;
                    try { res = await api.PromoCopyAsync(req); }
                    catch (Exception ex) { res = new PromoActionResultDto { Success = false, Message = SvcFail(ex) }; }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "promoCopyResult", data = res }, JsonOpts));
                    break;
                }
                case "posPromoMatch":
                {
                    var req = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText()) ?? new Dictionary<string, object>();
                    PromoMatchResponseDto res;
                    try { res = await api.PosPromoMatchAsync(req); }
                    catch (Exception ex) { res = new PromoMatchResponseDto { Success = false, Message = SvcFail(ex) }; }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "posPromoMatchResult", data = res }, JsonOpts));
                    break;
                }
                case "loadCombos":
                {
                    var req = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText()) ?? new Dictionary<string, object>();
                    ComboListResponseDto res;
                    try { res = await api.GetComboListAsync(req); }
                    catch (Exception ex) { res = new ComboListResponseDto { Success = false, Message = SvcFail(ex) }; }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "comboListResult", data = res }, JsonOpts));
                    break;
                }
                case "comboDetail":
                {
                    var req = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText()) ?? new Dictionary<string, object>();
                    ComboDetailResponseDto res;
                    try { res = await api.GetComboDetailAsync(req); }
                    catch (Exception ex) { res = new ComboDetailResponseDto { Success = false, Message = SvcFail(ex) }; }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "comboDetailResult", data = res }, JsonOpts));
                    break;
                }
                case "comboSave":
                {
                    var req = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText()) ?? new Dictionary<string, object>();
                    ComboActionResultDto res;
                    try { res = await api.ComboSaveAsync(req); }
                    catch (Exception ex) { res = new ComboActionResultDto { Success = false, Message = SvcFail(ex) }; }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "comboSaveResult", data = res }, JsonOpts));
                    break;
                }
                case "comboToggle":
                {
                    var req = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText()) ?? new Dictionary<string, object>();
                    ComboActionResultDto res;
                    try { res = await api.ComboToggleAsync(req); }
                    catch (Exception ex) { res = new ComboActionResultDto { Success = false, Message = SvcFail(ex) }; }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "comboToggleResult", data = res }, JsonOpts));
                    break;
                }
                case "comboDelete":
                {
                    var req = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText()) ?? new Dictionary<string, object>();
                    ComboActionResultDto res;
                    try { res = await api.ComboDeleteAsync(req); }
                    catch (Exception ex) { res = new ComboActionResultDto { Success = false, Message = SvcFail(ex) }; }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "comboDeleteResult", data = res }, JsonOpts));
                    break;
                }
                case "productPrice":
                {
                    var req = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText()) ?? new Dictionary<string, object>();
                    ProductActionResultDto res;
                    try { res = await api.ProductPriceAsync(req); }
                    catch (Exception ex) { res = new ProductActionResultDto { Success = false, Message = SvcFail(ex) }; }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "productActionResult", op = "price", data = res }, JsonOpts));
                    break;
                }
                case "productStock":
                {
                    var req = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText()) ?? new Dictionary<string, object>();
                    ProductActionResultDto res;
                    try { res = await api.ProductStockAsync(req); }
                    catch (Exception ex) { res = new ProductActionResultDto { Success = false, Message = SvcFail(ex) }; }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "productActionResult", op = "stock", data = res }, JsonOpts));
                    break;
                }
                case "productToggle":
                {
                    var req = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText()) ?? new Dictionary<string, object>();
                    ProductActionResultDto res;
                    try { res = await api.ProductToggleAsync(req); }
                    catch (Exception ex) { res = new ProductActionResultDto { Success = false, Message = SvcFail(ex) }; }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "productActionResult", op = "toggle", data = res }, JsonOpts));
                    break;
                }
                case "productBatchPrice":
                {
                    var req = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText()) ?? new Dictionary<string, object>();
                    ProductActionResultDto res;
                    try { res = await api.ProductBatchPriceAsync(req); }
                    catch (Exception ex) { res = new ProductActionResultDto { Success = false, Message = SvcFail(ex) }; }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "productActionResult", op = "batch", data = res }, JsonOpts));
                    break;
                }
                case "categoryAdd":
                {
                    var req = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText()) ?? new Dictionary<string, object>();
                    ProductActionResultDto res;
                    try { res = await api.CategoryAddAsync(req); }
                    catch (Exception ex) { res = new ProductActionResultDto { Success = false, Message = SvcFail(ex) }; }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "productActionResult", op = "categoryAdd", data = res }, JsonOpts));
                    break;
                }
                case "categoryRename":
                {
                    var req = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText()) ?? new Dictionary<string, object>();
                    ProductActionResultDto res;
                    try { res = await api.CategoryRenameAsync(req); }
                    catch (Exception ex) { res = new ProductActionResultDto { Success = false, Message = SvcFail(ex) }; }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "productActionResult", op = "categoryRename", data = res }, JsonOpts));
                    break;
                }
                case "categoryDelete":
                {
                    var req = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText()) ?? new Dictionary<string, object>();
                    ProductActionResultDto res;
                    try { res = await api.CategoryDeleteAsync(req); }
                    catch (Exception ex) { res = new ProductActionResultDto { Success = false, Message = SvcFail(ex) }; }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "productActionResult", op = "categoryDelete", data = res }, JsonOpts));
                    break;
                }

                case "uploadProductImage":
                {
                    // 菜品图片上传：前端发 base64，服务端存盘并返回 URL
                    var req = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText()) ?? new Dictionary<string, object>();
                    ProductImageResultDto res;
                    try { res = await api.UploadProductImageAsync(req); }
                    catch (Exception ex) { res = new ProductImageResultDto { Success = false, Message = SvcFail(ex) }; }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "productImageResult", data = res }, JsonOpts));
                    break;
                }

                case "checkout bak":
                    // 网页提交结算
                   // var request = JsonSerializer.Deserialize<CheckoutRequestDto>(  root.GetProperty("data").GetRawText() );
                    //MessageBox.Show(root.GetProperty("data").GetRawText(), "网页发来的结算数据");
                   // var result = await api.CheckoutAsync(request);
                    //MessageBox.Show($"结算结果：Success={result.Success}, SaleId={result.SaleId}, Message={result.Message}", "API 返回");

                    // 把结果推回网页
                   // string resultJson = JsonSerializer.Serialize(result);
                   // webView.CoreWebView2.PostWebMessageAsJson(
                    //    $"{{\"action\":\"checkoutResult\",\"data\":{resultJson}}}");

                    // 如果需要，这里可以调用打印机
                   // if (result.Success)
                   // {
                    //    PrintReceipt(request);
                   // }
                    break;
                case "checkout":
                    var request = JsonSerializer.Deserialize<CheckoutRequestDto>(
                        root.GetProperty("data").GetRawText(), JsonInOpts);
                    var result = await api.CheckoutAsync(request);

                    string resultJson = JsonSerializer.Serialize(result);
                    webView.CoreWebView2.PostWebMessageAsJson(
                        $"{{\"action\":\"checkoutResult\",\"data\":{resultJson}}}");
                    break;

                case "loadOrders":
                    var orders = await api.GetOrdersAsync();
                    string ordersJson = JsonSerializer.Serialize(orders);
                    webView.CoreWebView2.PostWebMessageAsJson(
                        $"{{\"action\":\"renderOrders\",\"data\":{ordersJson}}}");
                    break;

                //桌台：整表数据（区域 / 桌台 / 汇总 / 员工）→ 桌台图 + 桌台管理页共用
                case "loadTables":
                    var tableListData = await api.GetTablesAsync();
                    string tablesJson = JsonSerializer.Serialize(tableListData, JsonOpts);
                    webView.CoreWebView2.PostWebMessageAsJson(
                        $"{{\"action\":\"renderTables\",\"data\":{tablesJson}}}");
                    break;

                //桌台：轻量变更指纹（前端 1.5 秒轮询，指纹变化才拉全量 loadTables；
                //顾客扫码下单/加菜约 1.5 秒内自动出现在桌台图，不再需要手动刷新）
                case "tablePing":
                    await RelayPosApi("table-ping", null, "tablePingResult");
                    break;

                //桌台：收银默认桌台（0000 号，无则自动创建并开台；有未结账单则续点）→ 首页「收银点单」直接进
                case "loadDefaultTable":
                {
                    var dtReq = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText())!;
                    bool dtOk = false;
                    string dtMsg = L.T("NetworkError");
                    string dtJson = "null";
                    try
                    {
                        var dtRaw = await api.PostRawAsync("table-default", dtReq);
                        using var dtdoc = JsonDocument.Parse(dtRaw);
                        var dtroot = dtdoc.RootElement;
                        if (dtroot.TryGetProperty("success", out var dtOkEl))
                            dtOk = dtOkEl.ValueKind == JsonValueKind.True;
                        if (dtroot.TryGetProperty("message", out var dtMsgEl) && dtMsgEl.ValueKind == JsonValueKind.String)
                            dtMsg = dtMsgEl.GetString() ?? "";
                        if (dtroot.TryGetProperty("data", out var dtDataEl) && dtDataEl.ValueKind == JsonValueKind.Object)
                            dtJson = dtDataEl.GetRawText();
                    }
                    catch (Exception ex)
                    {
                        Log("获取默认桌台失败: " + ex.Message);
                    }
                    webView.CoreWebView2.PostWebMessageAsJson(
                        "{\"action\":\"defaultTableResult\",\"data\":{\"success\":" + (dtOk ? "true" : "false") +
                        ",\"message\":" + JsonSerializer.Serialize(dtMsg) +
                        ",\"data\":" + dtJson + "}}");
                    break;
                }

                //桌台：开台
                case "openTable":
                    // ⚠️ 必须用 JsonInOpts：页面传的是 {tableId, people, operatorNo, device}（camelCase），
                    //    而 OpenTableRequestDto 的属性是 PascalCase。用默认选项会丢值 → tableId=0
                    //    → 后端报「桌台不存在」（2026-10-11 修）。
                    var openReq = JsonSerializer.Deserialize<OpenTableRequestDto>(
                        root.GetProperty("data").GetRawText(), JsonInOpts);
                    var openResult = await api.OpenTableAsync(openReq!);
                    await PostTableResult(openResult);
                    break;

                //桌台：新增 / 编辑（含停用、启用）
                case "saveTable":
                    var tableSaveResult = await api.TableSaveAsync(JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText())!);
                    await PostTableResult(tableSaveResult);
                    break;

                //桌台：清台 / 取消预订
                case "cleanTable":
                    var tableCleanResult = await api.TableCleanAsync(JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText())!);
                    await PostTableResult(tableCleanResult);
                    break;

                //桌台：新增预订
                case "reserveTable":
                    var tableReserveResult = await api.TableReserveAsync(JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText())!);
                    await PostTableResult(tableReserveResult);
                    break;

                //桌台：换台
                case "moveTable":
                    var tableMoveResult = await api.TableMoveAsync(JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText())!);
                    await PostTableResult(tableMoveResult);
                    break;

                //桌台：并台
                case "mergeTable":
                    var tableMergeResult = await api.TableMergeAsync(JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText())!);
                    await PostTableResult(tableMergeResult);
                    break;

                //桌台：撤台（进行中订单整单作废）
                case "cancelTableOrder":
                {
                    // C50-01：撤单也持 cancel 幂等槽，必须回传 HTTP 状态/code，
                    // 页面据此在成功或明确 4xx 失败后清槽；5xx/网络异常保留原键重试。
                    SaveResultDto tableCancelResult;
                    bool cancelNetworkError = false;
                    int cancelHttpStatus = 0;
                    try
                    {
                        var (cancelRaw, cancelStatus) = await api.TableOrderCancelRawAsync(
                            JsonSerializer.Deserialize<Dictionary<string, object>>(
                                root.GetProperty("data").GetRawText())!);
                        tableCancelResult = ParseSaveResult(cancelRaw, cancelStatus, out cancelNetworkError);
                        cancelHttpStatus = cancelStatus;
                    }
                    catch (Exception ex)
                    {
                        Log("撤单失败: " + ex.Message);
                        tableCancelResult = new SaveResultDto { Message = L.T("NetworkError") };
                        cancelNetworkError = true;
                    }
                    await PostTableResult(tableCancelResult, cancelHttpStatus, cancelNetworkError, actionKind: "cancel");
                    break;
                }

                //后厨：催菜 / 等叫 / 起菜
                case "kdsFlag":
                {
                    // C40-04：走带 HTTP status 的原始通道并解析后端 code，回执透传
                    // code/httpStatus/networkError——前端按「成功或 4xx≠409」清幂等键，
                    // 5xx / 409 在途 / 网络异常保留键原样重试
                    SaveResultDto kdsFlagResult;
                    bool kdsNetworkError = false;
                    int kdsHttpStatus = 0;
                    try
                    {
                        var (kdsRaw, kdsStatus) = await api.KdsFlagRawAsync(
                            JsonSerializer.Deserialize<Dictionary<string, object>>(
                                root.GetProperty("data").GetRawText())!);
                        kdsFlagResult = ParseSaveResult(kdsRaw, kdsStatus, out kdsNetworkError);
                        kdsHttpStatus = kdsStatus;
                    }
                    catch (Exception ex)
                    {
                        // 网络异常合成回执（带 networkError=true），前端保留幂等键原样重试；
                        // 不再让 async void 异常逃逸（崩溃风险），也不再靠"丢回执"偶然保键
                        Log("催菜/等叫/起菜失败: " + ex.Message);
                        kdsFlagResult = new SaveResultDto { Message = L.T("NetworkError") };
                        kdsNetworkError = true;
                    }
                    await PostTableResult(kdsFlagResult, kdsHttpStatus, kdsNetworkError, actionKind: "rush-kds");
                    break;
                }

                //打印事件：无 KDS 票的催菜行（WP-09 R-9.1 / R-9.2）
                case "printEvent":
                {
                    SaveResultDto printEventResult;
                    bool printEventNetworkError = false;
                    int printEventHttpStatus = 0;
                    try
                    {
                        var (eventRaw, eventStatus) = await api.PrintEventRawAsync(
                            JsonSerializer.Deserialize<Dictionary<string, object>>(
                                root.GetProperty("data").GetRawText())!);
                        printEventResult = ParseSaveResult(eventRaw, eventStatus, out printEventNetworkError);
                        printEventHttpStatus = eventStatus;
                    }
                    catch (Exception ex)
                    {
                        Log("打印事件提交失败: " + ex.Message);
                        printEventResult = new SaveResultDto { Message = L.T("NetworkError") };
                        printEventNetworkError = true;
                    }
                    await PostTableResult(printEventResult, printEventHttpStatus, printEventNetworkError,
                        actionKind: "rush-event");
                    break;
                }

                //点餐：按明细行退菜
                case "orderItemReturn":
                {
                    SaveResultDto itemReturnResult;
                    bool itemReturnNetworkError = false;
                    try
                    {
                        itemReturnResult = await api.OrderItemReturnAsync(JsonSerializer.Deserialize<Dictionary<string, object>>(
                            root.GetProperty("data").GetRawText())!);
                    }
                    catch (Exception ex)
                    {
                        // JSON 类型不兼容、网络中断等异常不能冒泡到 WinForms 全局异常框；
                        // 回传失败结果让订单页显示明确提示，页面原有幂等键处理保持不变。
                        Log("退菜提交失败: " + ex.Message);
                        itemReturnResult = new SaveResultDto { Message = SvcFail(ex) };
                        itemReturnNetworkError = true;
                    }
                    // actionKind=return：订单查询页据此只刷新退菜相关视图，不影响桌台图
                    await PostTableResult(itemReturnResult, networkError: itemReturnNetworkError, actionKind: "return");
                    break;
                }

                //点餐：加载菜单（tbl_products + 菜品规格组 + 在售套餐）
                case "loadPosMenu":
                    var posMenu = await api.GetPosMenuAsync();
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "renderPosMenu", data = posMenu.Data, combos = posMenu.Combos, categories = posMenu.Categories }, JsonOpts));
                    break;

                //点餐：加载桌台订单明细（已下单只读区 + 桌台/订单信息）
                case "loadTableOrder":
                {
                    var detailReq = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText())!;
                    TableOrderDetailResponseDto detailRes;
                    try { detailRes = await api.GetTableOrderDetailAsync(detailReq); }
                    catch (Exception ex)
                    {
                        Log("加载桌台订单明细失败: " + ex.Message);
                        detailRes = new TableOrderDetailResponseDto { Success = false, Message = L.T("NetworkError") };
                    }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "renderTableOrder", data = detailRes }, JsonOpts));
                    break;
                }

                //点餐：点菜 / 加菜下单（成功后自动重推订单明细；回执带库存告警 stockTip）
                case "submitTableOrder":
                {
                    var orderReq = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText())!;
                    bool orderOk = false;
                    string orderMsg = L.T("NetworkError");
                    string stockTip = "";
                    string orderMode = "";
                    string pickupNo = "";
                    long newOrderId = 0;
                    string errorCode = "";
                    bool networkError = false;
                    int orderHttpStatus = 0;
                    try
                    {
                        // C40-04：改走带 HTTP status 的通道——幂等键保留判定需要区分
                        // 「HTTP 5xx 保留键重试」与「4xx 业务错误清键换新」
                        var (raw, status) = await api.PostRawWithStatusAsync("table-order-submit", orderReq);
                        orderHttpStatus = status;
                        using var odoc = JsonDocument.Parse(raw);
                        var oroot = odoc.RootElement;
                        orderOk = oroot.TryGetProperty("success", out var okEl) && okEl.ValueKind == JsonValueKind.True;
                        if (oroot.TryGetProperty("message", out var msgEl) && msgEl.ValueKind == JsonValueKind.String)
                            orderMsg = msgEl.GetString() ?? "";
                        // 错误码透传（E_ACTION_CONFLICT/E_ACTION_IN_FLIGHT 等）：前端按码决定清键或保留重试
                        if (oroot.TryGetProperty("code", out var codeEl) && codeEl.ValueKind == JsonValueKind.String)
                            errorCode = codeEl.GetString() ?? "";
                        if (oroot.TryGetProperty("data", out var dEl) && dEl.ValueKind == JsonValueKind.Object)
                        {
                            if (dEl.TryGetProperty("stockTip", out var tipEl) && tipEl.ValueKind == JsonValueKind.String)
                                stockTip = tipEl.GetString() ?? "";
                            if (dEl.TryGetProperty("orderMode", out var omEl) && omEl.ValueKind == JsonValueKind.String)
                                orderMode = omEl.GetString() ?? "";
                            if (dEl.TryGetProperty("pickupNo", out var pnEl) && pnEl.ValueKind == JsonValueKind.String)
                                pickupNo = pnEl.GetString() ?? "";
                            // 快捷单延迟建单：首次下单由服务端建新单，回执带新 orderId。
                            // 不透传的话前端写回分支永远不成立，二次下单会重复建单。
                            if (dEl.TryGetProperty("orderId", out var oidEl) && oidEl.ValueKind == JsonValueKind.Number)
                                newOrderId = oidEl.GetInt64();
                        }
                        // C40-03/C40-04：HTTP 5xx = 服务端临时故障 → 按网络异常处理（前端保留幂等键同 ID 重试）
                        if (status >= 500) networkError = true;
                    }
                    catch (Exception ex)
                    {
                        Log("点餐下单失败: " + ex.Message);
                        networkError = true;
                    }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "tableActionResult", data = new
                        {
                            success = orderOk, message = orderMsg, stockTip,
                            orderId = newOrderId, orderMode, pickupNo,
                            code = errorCode, httpStatus = orderHttpStatus, networkError,
                            actionKind = "order"   // C41-01：页面按回执自带槽名精确清幂等键
                        } }, JsonOpts));
                    if (orderOk)
                    {
                        try
                        {
                            // 快捷单首次下单后 orderReq.orderId 仍是 0，刷新明细必须改用回执新单号，
                            // 否则后端按桌台找不到进行中订单，明细刷新必然报「桌台尚未开台」。
                            var refreshReq = new Dictionary<string, object>(orderReq);
                            if (newOrderId > 0) refreshReq["orderId"] = newOrderId;
                            var orderRefresh = await api.GetTableOrderDetailAsync(refreshReq);
                            webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                                new { action = "renderTableOrder", data = orderRefresh }, JsonOpts));
                        }
                        catch (Exception ex) { Log("刷新桌台订单明细失败: " + ex.Message); }
                    }
                    break;
                }
                //收款：订单收款进度（已收 / 剩余 / 分笔明细）
                case "loadOrderPayInfo":
                {
                    var piReq = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText())!;
                    OrderPayInfoResponseDto piRes;
                    try { piRes = await api.GetOrderPayInfoAsync(piReq); }
                    catch (Exception ex)
                    {
                        Log("加载收款进度失败: " + ex.Message);
                        piRes = new OrderPayInfoResponseDto { Success = false, Message = L.T("NetworkError") };
                    }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "renderOrderPayInfo", data = piRes }, JsonOpts));
                    break;
                }

                //收款：记一笔收款（AA 分账 / 分笔收款，收齐自动结账）
                case "orderPay":
                {
                    var opReq = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText())!;
                    OrderPayResponseDto opRes;
                    try { opRes = await api.OrderPayAsync(opReq); }
                    catch (Exception ex)
                    {
                        Log("收款失败: " + ex.Message);
                        opRes = new OrderPayResponseDto { Success = false, Message = L.T("NetworkError") };
                    }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "orderPayResult", data = opRes }, JsonOpts));
                    break;
                }

                //服务费：读取本店配置（结账页 / 设置页）
                case "serviceFeeGet":
                {
                    ServiceFeeConfigResponseDto sfRes;
                    try { sfRes = await api.GetServiceFeeConfigAsync(); }
                    catch (Exception ex)
                    {
                        Log("读取服务费配置失败: " + ex.Message);
                        sfRes = new ServiceFeeConfigResponseDto { Success = false, Message = L.T("NetworkError") };
                    }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "serviceFeeGetResult", data = sfRes }, JsonOpts));
                    break;
                }

                //服务费：保存本店配置（设置页）
                case "serviceFeeSave":
                {
                    var sfReq = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText())!;
                    ActionResultResponseDto sfSave;
                    try { sfSave = await api.SaveServiceFeeConfigAsync(sfReq); }
                    catch (Exception ex)
                    {
                        Log("保存服务费配置失败: " + ex.Message);
                        sfSave = new ActionResultResponseDto { Success = false, Message = L.T("NetworkError") };
                    }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "serviceFeeSaveResult", data = sfSave }, JsonOpts));
                    break;
                }

                //结账：会员查询（按手机号 / 后四位）
                case "memberLookup":
                {
                    var mkReq = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText())!;
                    PosMemberLookupResponseDto mkRes;
                    try { mkRes = await api.MemberLookupAsync(mkReq); }
                    catch (Exception ex)
                    {
                        Log("会员查询失败: " + ex.Message);
                        mkRes = new PosMemberLookupResponseDto { Success = false, Message = L.T("NetworkError") };
                    }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new
                        {
                            action = "memberLookupResult",
                            data = new
                            {
                                success = mkRes.Success,
                                message = mkRes.Message,
                                members = mkRes.Data?.Members ?? new List<PosMemberDto>()
                            }
                        }, JsonOpts));
                    break;
                }

                // 交接班
                // 打开钱箱（结账页「钱箱」按钮）：钱箱挂在小票机 RJ11 口，靠打印机指令触发
                case "openCashDrawer":
                    OpenCashDrawer();
                    break;

                // ---------- 首页状态：今日营业统计（复用报表接口）+ 小票机实时状态 ----------
                case "homeStatus":
                    {
                        double revenue = 0, avg = 0, revPrevWeek = 0;
                        int orderCnt = 0;
                        bool statsOk = false;
                        try
                        {
                            var rep = await api.GetReportAsync("today");
                            var st = rep.Stats;
                            revenue = st.Revenue;
                            orderCnt = st.Orders;
                            avg = st.AvgPrice;
                            revPrevWeek = st.RevPrevWeek ?? 0;
                            statsOk = true;
                        }
                        catch (Exception exStats) { Log("首页营业统计失败：" + exStats.Message); }

                        PrinterStatusInfo pr = null;
                        try { pr = await Task.Run(() => PrinterStatus.Query()); }
                        catch (Exception exPr) { Log("小票机状态检测失败：" + exPr.Message); }

                        var homeMsg = new
                        {
                            action = "homeStatusResult",
                            data = new
                            {
                                success = statsOk,
                                revenue,
                                orders = orderCnt,
                                avg,
                                revPrevWeek,
                                printer = pr == null ? null : new
                                {
                                    name = pr.Name,
                                    found = pr.Found,
                                    online = pr.Online,
                                    statusText = pr.StatusText
                                }
                            }
                        };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(homeMsg, JsonOpts));
                        break;
                    }

                // ---------- 全屏模式：窗口控制 / 软键盘弹出收回 ----------
                // 无边框全屏没有系统标题栏，页面上那组自绘按钮（common.js 注入）走这三个动作。
                case "appMinimize":
                    this.BeginInvoke((Action)(() => { try { this.WindowState = FormWindowState.Minimized; } catch { } }));
                    break;

                // 向下还原 ↔ 最大化来回切（无边框，不切出系统标题栏）
                case "appRestoreDown":
                    this.BeginInvoke((Action)(() =>
                    {
                        try { SetRestoreDown(this.WindowState == FormWindowState.Maximized); }
                        catch (Exception ex) { Log("窗口还原失败：" + ex.Message); }
                    }));
                    break;

                case "appClose":
                    this.BeginInvoke((Action)(() => { try { this.Close(); } catch { } }));
                    break;

                case "keyboardShow":
                    _ = Task.Run(() => Keyboard.Show());
                    break;

                case "keyboardHide":
                    _ = Task.Run(() => Keyboard.Hide());
                    break;

                // 打印结账小票（结账页「打印小票」按钮）：走小票机驱动，内容由页面组装
                case "printReceipt":
                    {
                        ReceiptDto receipt = new ReceiptDto();
                        try
                        {
                            receipt = JsonSerializer.Deserialize<ReceiptDto>(
                                root.GetProperty("data").GetRawText(), JsonInOpts) ?? new ReceiptDto();
                        }
                        catch (Exception exDto)
                        {
                            ReplyPrintReceipt(false, "小票内容解析失败：" + exDto.Message, "");
                            break;
                        }

                        try
                        {
                            // 前台单据开关：设置里未勾选该单据时，本机入口也不出纸。
                            // 规则来自服务端 front_doc_types（缓存 5 分钟），不在 C# 维护第二份。
                            var gate = await FrontDocPolicy.CheckAsync(api, receipt.DocType);
                            if (!gate.Enabled)
                            {
                                Log("前台单据未开启：" + (receipt.DocType ?? "") + " / " + gate.Reason);
                                ReplyPrintReceipt(false, L.T("FrontDocDisabled"), "", "E_FRONT_DOC_DISABLED");
                                break;
                            }

                            // 2026-11-18：出票前按任务上下文重新查询生效模板（落库后立即生效）。
                            // 无模板 → Layout=null 走旧版式；模板损坏 → 明确失败、零出纸。
                            await ApplyTicketLayoutAsync(receipt);
                            string used = await Task.Run(() => ReceiptPrinter.Print(receipt));
                            Log("打印小票：" + used);
                            ReplyPrintReceipt(true, "小票已发送到打印机", used);
                        }
                        catch (Exception ex)
                        {
                            Log("打印小票失败：" + ex.Message);
                            ReplyPrintReceipt(false, ex.Message, "");
                        }
                        break;
                    }

                case "loadShiftData":
                    var shiftData = await api.GetShiftDataAsync();
                    string shiftJson = JsonSerializer.Serialize(shiftData, JsonOpts);
                    webView.CoreWebView2.PostWebMessageAsJson(
                        $"{{\"action\":\"renderShiftData\",\"data\":{shiftJson}}}");
                    break;

                case "confirmShift":
                    // 兼容旧调用（已由 shiftClose 取代）
                    goto case "shiftClose";

                // ---------- 交接班：开班 / 当前班次 / 现金支出 / 交班落库 ----------
                case "shiftCurrent":
                    {
                        var cur = await api.GetShiftCurrentAsync();
                        webView.CoreWebView2.PostWebMessageAsJson(
                            JsonSerializer.Serialize(new { action = "shiftCurrentResult", data = cur }, JsonOpts));
                    }
                    break;

                case "shiftOpen":
                    {
                        var payload = root.TryGetProperty("data", out var op) && op.ValueKind == JsonValueKind.Object
                            ? JsonSerializer.Deserialize<JsonElement>(op.GetRawText())
                            : JsonSerializer.Deserialize<JsonElement>("{}");
                        var res = await api.ShiftOpenAsync(payload);
                        webView.CoreWebView2.PostWebMessageAsJson(
                            JsonSerializer.Serialize(new { action = "shiftOpenResult", data = res }, JsonOpts));
                    }
                    break;

                case "shiftCashout":
                    {
                        var payload = root.TryGetProperty("data", out var cp) && cp.ValueKind == JsonValueKind.Object
                            ? JsonSerializer.Deserialize<JsonElement>(cp.GetRawText())
                            : JsonSerializer.Deserialize<JsonElement>("{}");
                        var res = await api.ShiftCashOutAsync(payload);
                        webView.CoreWebView2.PostWebMessageAsJson(
                            JsonSerializer.Serialize(new { action = "shiftCashoutResult", data = res }, JsonOpts));
                    }
                    break;

                case "shiftClose":
                    {
                        var payload = root.TryGetProperty("data", out var clp) && clp.ValueKind == JsonValueKind.Object
                            ? JsonSerializer.Deserialize<JsonElement>(clp.GetRawText())
                            : JsonSerializer.Deserialize<JsonElement>("{}");
                        var res = await api.ShiftCloseAsync(payload);
                        webView.CoreWebView2.PostWebMessageAsJson(
                            JsonSerializer.Serialize(new { action = "shiftCloseResult", data = res }, JsonOpts));
                    }
                    break;

                // ---------- 订单查询 / 退单 / 挂单（orders 页，透传 pos-order-*） ----------
                case "ordersList":
                    await RelayPosApi("pos-order-list", CaseData(root), "ordersListResult");
                    break;

                // 撤单审计记录（仅老板/店长/管理员；后端 cancel-audits 二次校验角色）
                case "cancelAudits":
                    await RelayPosApi("cancel-audits", CaseData(root), "cancelAuditsResult");
                    break;

                case "ordersDetail":
                    await RelayPosApi("pos-order-detail", CaseData(root), "ordersDetailResult");
                    break;

                case "ordersRefund":
                    await RelayPosApi("pos-order-refund", CaseData(root), "ordersRefundResult");
                    break;

                case "ordersRefundApprove":
                    await RelayPosApi("pos-refund-approve", CaseData(root), "ordersRefundApproveResult");
                    break;

                case "ordersHold":
                    await RelayPosApi("pos-order-hold", CaseData(root), "ordersHoldResult");
                    break;

                case "ordersResume":
                    await RelayPosApi("pos-order-resume", CaseData(root), "ordersResumeResult");
                    break;

                case "ordersExport":
                    await RelayPosApi("pos-order-export", CaseData(root), "ordersExportResult");
                    break;

                case "exportCsv":
                    {
                        string name = "导出";
                        string csv = "";
                        if (root.TryGetProperty("data", out var exd) && exd.ValueKind == JsonValueKind.Object)
                        {
                            if (exd.TryGetProperty("name", out var en) && en.ValueKind == JsonValueKind.String)
                                name = en.GetString() ?? "导出";
                            if (exd.TryGetProperty("csv", out var ec) && ec.ValueKind == JsonValueKind.String)
                                csv = ec.GetString() ?? "";
                        }
                        try
                        {
                            ExportCsvFile(name, csv);
                        }
                        catch (Exception ex)
                        {
                            Log("导出 CSV 失败：" + ex.Message);
                            ReplyExportCsv(false, L.T("ExportFailed", ex.Message));
                        }
                    }
                    break;

                case "exportXlsx":
                    {
                        // 订单导出改用真正的 Excel：xlsx 字节在页面侧按 OOXML 生成好（base64），此处只负责落盘
                        string name = "导出";
                        string base64 = "";
                        if (root.TryGetProperty("data", out var xxd) && xxd.ValueKind == JsonValueKind.Object)
                        {
                            if (xxd.TryGetProperty("name", out var xn) && xn.ValueKind == JsonValueKind.String)
                                name = xn.GetString() ?? "导出";
                            if (xxd.TryGetProperty("base64", out var xb) && xb.ValueKind == JsonValueKind.String)
                                base64 = xb.GetString() ?? "";
                        }
                        try
                        {
                            ExportXlsxFile(name, base64);
                        }
                        catch (Exception ex)
                        {
                            Log("导出 Excel 失败：" + ex.Message);
                            ReplyExportXlsx(false, L.T("ExportFailed", ex.Message));
                        }
                    }
                    break;

                case "printShift":
                    {
                        // 交班单：用前端当前页面的真实统计数据（含订单明细/菜品汇总）打印
                        var shiftPrint = root.TryGetProperty("data", out var sd) && sd.ValueKind == JsonValueKind.Object
                            ? JsonSerializer.Deserialize<ShiftDto>(sd.GetRawText(), JsonOpts) ?? new ShiftDto()
                            : new ShiftDto();
                        try
                        {
                            // 交班单同受前台单据开关控制：未勾选时不出纸并明确提示。
                            var gate = await FrontDocPolicy.CheckAsync(api, "shift");
                            if (!gate.Enabled)
                            {
                                L.ShowMessage(L.T("FrontDocDisabled"));
                                break;
                            }
                            string usedPrinter = ReceiptPrinter.PrintShift(shiftPrint);
                            Log("交班单已打印：" + usedPrinter);
                        }
                        catch (Exception ex)
                        {
                            L.ShowMessage(L.T("PrintShiftFailed", ex.Message));
                        }
                    }
                    break;

                // ---------- 库存管理（stock / purchase / count / suppliers 页，透传 stock-*） ----------
                case "stockList":
                    await RelayPosApi("stock-list", CaseData(root), "stockListResult");
                    break;

                case "stockProducts":
                    await RelayPosApi("stock-products", CaseData(root), "stockProductsResult");
                    break;

                case "stockPurchaseSave":
                    await RelayPosApi("stock-purchase-save", CaseData(root), "stockPurchaseSaveResult");
                    break;

                case "stockPurchaseStockin":
                    await RelayPosApi("stock-purchase-stockin", CaseData(root), "stockPurchaseStockinResult");
                    break;

                case "stockPurchaseList":
                    await RelayPosApi("stock-purchase-list", CaseData(root), "stockPurchaseListResult");
                    break;

                case "stockPurchaseDetail":
                    await RelayPosApi("stock-purchase-detail", CaseData(root), "stockPurchaseDetailResult");
                    break;

                case "stockReturn":
                    await RelayPosApi("stock-return", CaseData(root), "stockReturnResult");
                    break;

                case "stockCountCreate":
                    await RelayPosApi("stock-count-create", CaseData(root), "stockCountCreateResult");
                    break;

                case "stockCountSave":
                    await RelayPosApi("stock-count-save", CaseData(root), "stockCountSaveResult");
                    break;

                case "stockCountSubmit":
                    await RelayPosApi("stock-count-submit", CaseData(root), "stockCountSubmitResult");
                    break;

                case "stockCountList":
                    await RelayPosApi("stock-count-list", CaseData(root), "stockCountListResult");
                    break;

                case "stockSupplierList":
                    await RelayPosApi("stock-supplier-list", CaseData(root), "stockSupplierListResult");
                    break;

                case "stockSupplierSave":
                    await RelayPosApi("stock-supplier-save", CaseData(root), "stockSupplierSaveResult");
                    break;

                case "stockSupplierToggle":
                    await RelayPosApi("stock-supplier-toggle", CaseData(root), "stockSupplierToggleResult");
                    break;

                case "stockExport":
                    await RelayPosApi("stock-export", CaseData(root), "stockExportResult");
                    break;

                case "stockFlowList":
                    await RelayPosApi("stock-flow-list", CaseData(root), "stockFlowListResult");
                    break;

                // 库存设置：库存不足是否禁止下单（门店级开关）
                case "stockSettings":
                    await RelayPosApi("stock-settings", CaseData(root), "stockSettingsResult");
                    break;

                case "stockSettingsSave":
                    await RelayPosApi("stock-settings-save", CaseData(root), "stockSettingsSaveResult");
                    break;
                // 库存 end
                //  会员
                case "loadMembers":
                {
                    try
                    {
                        var members = await api.GetMembersAsync();
                        string membersJson = JsonSerializer.Serialize(members, JsonOpts);
                        webView.CoreWebView2.PostWebMessageAsJson(
                            $"{{\"action\":\"renderMembers\",\"data\":{membersJson}}}");
                    }
                    catch (Exception ex)
                    {
                        // 会员列表加载失败（如后端 500）不能冒泡到 WinForms 全局异常框；
                        // 页面收到 memberListError 后显示明确提示，会员管理页仍可继续操作。
                        Log("加载会员列表失败: " + ex.Message);
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                            new { action = "memberListError", data = new { message = SvcFail(ex) } }, JsonOpts));
                    }
                    break;
                }

                case "memberLevelList":
                {
                    MemberLevelListResponseDto mlRes;
                    try { mlRes = await api.GetMemberLevelsAsync(); }
                    catch (Exception ex)
                    {
                        Log("等级列表获取失败: " + ex.Message);
                        mlRes = new MemberLevelListResponseDto { Success = false, Message = L.T("NetworkError") };
                    }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new
                        {
                            action = "memberLevelListResult",
                            data = new
                            {
                                success = mlRes.Success,
                                message = mlRes.Message,
                                levels = mlRes.Data?.Levels ?? new List<MemberLevelDto>()
                            }
                        }, JsonOpts));
                    break;
                }

                case "memberLevelSave":
                {
                    var lsReq = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText())!;
                    ActionResultResponseDto lsRes;
                    try { lsRes = await api.SaveMemberLevelAsync(lsReq); }
                    catch (Exception ex)
                    {
                        Log("等级保存失败: " + ex.Message);
                        lsRes = new ActionResultResponseDto { Success = false, Message = L.T("NetworkError") };
                    }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "memberLevelSaveResult", data = new { success = lsRes.Success, message = lsRes.Message } }, JsonOpts));
                    break;
                }

                case "memberLevelReset":
                {
                    var lrReq = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText())!;
                    ActionResultResponseDto lrRes;
                    try { lrRes = await api.ResetMemberLevelsAsync(lrReq); }
                    catch (Exception ex)
                    {
                        Log("等级重置失败: " + ex.Message);
                        lrRes = new ActionResultResponseDto { Success = false, Message = L.T("NetworkError") };
                    }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "memberLevelResetResult", data = new { success = lrRes.Success, message = lrRes.Message } }, JsonOpts));
                    break;
                }

                case "memberCreate":
                {
                    var mcReq = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText())!;
                    MemberCreateResponseDto mcRes;
                    try { mcRes = await api.MemberCreateAsync(mcReq); }
                    catch (Exception ex)
                    {
                        Log("开卡失败: " + ex.Message);
                        mcRes = new MemberCreateResponseDto { Success = false, Message = L.T("NetworkError") };
                    }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new
                        {
                            action = "memberCreateResult",
                            data = new { success = mcRes.Success, message = mcRes.Message, mcRes.Data }
                        }, JsonOpts));
                    break;
                }

                case "memberRefundCard":
                {
                    var rfReq = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText())!;
                    MemberRefundCardResponseDto rfRes;
                    try { rfRes = await api.MemberRefundCardAsync(rfReq); }
                    catch (Exception ex)
                    {
                        Log("退卡失败: " + ex.Message);
                        rfRes = new MemberRefundCardResponseDto { Success = false, Message = L.T("NetworkError") };
                    }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new
                        {
                            action = "memberRefundCardResult",
                            data = new { success = rfRes.Success, message = rfRes.Message, rfRes.Data }
                        }, JsonOpts));
                    break;
                }

                case "memberRechargePlans":
                {
                    RechargePlansResponseDto rpRes;
                    try { rpRes = await api.GetRechargePlansAsync(); }
                    catch (Exception ex)
                    {
                        Log("储值档位获取失败: " + ex.Message);
                        rpRes = new RechargePlansResponseDto { Success = false, Message = L.T("NetworkError") };
                    }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new
                        {
                            action = "memberRechargePlansResult",
                            data = new
                            {
                                success = rpRes.Success,
                                message = rpRes.Message,
                                plans = rpRes.Data?.Plans ?? new List<RechargePlanDto>()
                            }
                        }, JsonOpts));
                    break;
                }

                case "memberRecharge":
                {
                    var rcReq = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText())!;
                    MemberRechargeResponseDto rcRes;
                    try { rcRes = await api.MemberRechargeAsync(rcReq); }
                    catch (Exception ex)
                    {
                        Log("会员储值失败: " + ex.Message);
                        rcRes = new MemberRechargeResponseDto { Success = false, Message = L.T("NetworkError") };
                    }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new
                        {
                            action = "memberRechargeResult",
                            data = new
                            {
                                success = rcRes.Success,
                                message = rcRes.Message,
                                rcRes.Data
                            }
                        }, JsonOpts));
                    break;
                }

                case "recharge":
                    L.ShowMessage(L.T("FeatureRecharge"));
                    break;

                case "memberCouponRules":
                {
                    CouponRulesResponseDto crRes;
                    try { crRes = await api.GetCouponRulesAsync(); }
                    catch (Exception ex)
                    {
                        Log("券规则获取失败: " + ex.Message);
                        crRes = new CouponRulesResponseDto { Success = false, Message = L.T("NetworkError") };
                    }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new
                        {
                            action = "memberCouponRulesResult",
                            data = new
                            {
                                success = crRes.Success,
                                message = crRes.Message,
                                rules = crRes.Data?.Rules ?? new List<CouponRuleDto>(),
                                topPlan = crRes.Data?.TopPlan
                            }
                        }, JsonOpts));
                    break;
                }

                case "memberCouponList":
                {
                    var clReq = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText())!;
                    MemberCouponListResponseDto clRes;
                    try { clRes = await api.GetMemberCouponsAsync(clReq); }
                    catch (Exception ex)
                    {
                        Log("持券列表获取失败: " + ex.Message);
                        clRes = new MemberCouponListResponseDto { Success = false, Message = L.T("NetworkError") };
                    }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new
                        {
                            action = "memberCouponListResult",
                            data = new
                            {
                                success = clRes.Success,
                                message = clRes.Message,
                                coupons = clRes.Data?.Coupons ?? new List<MemberCouponDto>()
                            }
                        }, JsonOpts));
                    break;
                }

                case "memberCouponIssue":
                {
                    var ciReq = JsonSerializer.Deserialize<Dictionary<string, object>>(
                        root.GetProperty("data").GetRawText())!;
                    CouponIssueResponseDto ciRes;
                    try { ciRes = await api.IssueMemberCouponAsync(ciReq); }
                    catch (Exception ex)
                    {
                        Log("发券失败: " + ex.Message);
                        ciRes = new CouponIssueResponseDto { Success = false, Message = L.T("NetworkError") };
                    }
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "memberCouponIssueResult", data = new { success = ciRes.Success, message = ciRes.Message, ciRes.Data } }, JsonOpts));
                    break;
                }

                case "deduct":
                    L.ShowMessage(L.T("FeatureBalanceDeduct"));
                    break;

                case "pointsExchange":
                    L.ShowMessage(L.T("FeaturePointsExchange"));
                    break;

                case "sendSms":
                    L.ShowMessage(L.T("FeatureSendSms"));
                    break;

                case "sendCoupon":
                    L.ShowMessage(L.T("FeatureSendCoupon"));
                    break;

                case "quickCard":
                    L.ShowMessage(L.T("FeatureQuickCard"));
                    break;
                // 统计
                case "loadReport":
                    await RelayPosApi("reportsummary", CaseData(root), "renderReport");
                    break;

                case "reportExport":
                    await RelayPosApi("reportexport", CaseData(root), "reportExportResult");
                    break;
                // 档口管理（设计稿 12/33：卡片 + 分类→档口打印项分配）
                case "loadStalls":
                    await RelayPosApi("stall-list", null, "renderStalls");
                    break;

                case "stallSave":
                    await RelayPosApi("stall-save", CaseData(root), "stallSaveResult");
                    break;

                case "stallAuto":
                    await RelayPosApi("stall-auto", CaseData(root), "stallAutoResult");
                    break;

                case "stallStatus":
                    await RelayPosApi("stall-status", CaseData(root), "stallStatusResult");
                    break;

                case "loadStallMap":
                    await RelayPosApi("stall-map", null, "renderStallMap");
                    break;

                case "stallMapSave":
                    await RelayPosApi("stall-map-save", CaseData(root), "stallMapSaveResult");
                    break;

                case "stallRecommend":
                    await RelayPosApi("stall-recommend", null, "renderStallMap");
                    break;

                case "stallReconnect":
                    await RelayPosApi("stall-reconnect", null, "renderStalls");
                    break;

                // 档口单品例外（分类为默认，单品只存差异）
                case "loadItemMap":
                    await RelayPosApi("item-map", null, "renderItemMap");
                    break;

                case "itemMapSave":
                    await RelayPosApi("item-map-save", CaseData(root), "itemMapSaveResult");
                    break;

                // 小票模板（半自定义：区块顺序/开关/对齐/大字/票头票尾）
                case "loadTpl":
                    await RelayPosApi("tpl-list", null, "renderTpl");
                    break;

                case "tplSave":
                    await RelayPosApi("tpl-save", CaseData(root), "tplSaveResult");
                    break;

                case "tplPreview":
                    await RelayPosApi("tpl-preview", CaseData(root), "tplPreviewResult");
                    break;

                case "tplImageUpload":
                    await RelayPosApi("tpl-image-upload", CaseData(root), "tplImageUploadResult");
                    break;

                case "tplImageDelete":
                    await RelayPosApi("tpl-image-delete", CaseData(root), "tplImageDeleteResult");
                    break;
                // 打印机管理（数据库设备 + 本机系统打印机，全部真实数据）
                case "loadPrinters":
                    await PushPrinterList();
                    break;

                case "detectAllPrinters":
                    await DetectAllPrinters(root);
                    break;

                case "printTest":
                    await PrinterTest(root);
                    break;

                case "printerSave":
                    await PrinterSave(root);
                    break;

                case "printerDelete":
                    await PrinterDelete(root);
                    break;

                case "printerToggle":
                    await PrinterToggle(root);
                    break;

                case "printerSetDefault":
                    await PrinterSetDefault(root);
                    break;

                case "printerModeSave":
                    await PrinterModeSave(root);
                    break;

                case "printerCount":
                    await PrinterCount(root);
                    break;

                // 指定「收银机小票机」（结账小票 + 钱箱共用），传空 pcName = 恢复自动挑选
                case "printerUseAsReceipt":
                    await PrinterUseAsReceipt(root);
                    break;

                // ---------- 顾客显示屏（收银机背面 LED 客显，串口） ----------
                case "customerDisplayConfigGet":
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(new
                    {
                        action = "customerDisplayConfigResult",
                        data = new
                        {
                            success = true,
                            cfg = CustomerDisplay.Load(),
                            ports = CustomerDisplay.AvailablePorts()
                        }
                    }, JsonOpts));
                    break;

                case "customerDisplayConfigSave":
                    {
                        string err = null;
                        try
                        {
                            var cfg = JsonSerializer.Deserialize<CustomerDisplay.Config>(
                                root.GetProperty("data").GetRawText(), JsonOpts) ?? new CustomerDisplay.Config();
                            CustomerDisplay.Save(cfg);
                        }
                        catch (Exception ex) { err = ex.Message; }
                        ReplyCustomerDisplaySave(err == null, err == null ? "顾客显示屏配置已保存" : "保存失败：" + err);
                    }
                    break;

                case "customerDisplayTest":
                    string cdErr = await Task.Run(() => CustomerDisplay.Test());
                    ReplyCustomerDisplaySave(cdErr == null,
                        cdErr == null ? "测试指令已下发，请看顾客显示屏画面" : cdErr);
                    break;

                // 结账金额实时展示：{line1: "合计 128.50", line2: "应收 128.50"} 之类，由页面组装
                case "customerDisplayShow":
                    {
                        var d = root.TryGetProperty("data", out var cd) && cd.ValueKind == JsonValueKind.Object
                            ? cd : JsonDocument.Parse("{}").RootElement;
                        string l1 = d.TryGetProperty("line1", out var p1) ? p1.GetString() : null;
                        string l2 = d.TryGetProperty("line2", out var p2) ? p2.GetString() : null;
                        _ = Task.Run(() =>
                        {
                            try { CustomerDisplay.Show(l1, l2); }
                            catch (Exception cde) { Log("客显下发失败：" + cde.Message); }
                        });
                    }
                    break;

                // 沽清管理（设计稿 14：卡片开关 + 全部恢复/全部沽清/按份数沽清）
                case "loadSoldoutProducts":
                    await RelayPosApi("soldout-list", null, "renderProducts");
                    break;

                case "toggleSoldout":
                    await RelayPosApi("soldout-toggle", CaseData(root), "soldoutToggleResult");
                    break;

                case "restoreAllSoldout":
                    await RelayPosApi("soldout-restore-all", CaseData(root), "renderProducts");
                    break;

                case "soldoutAll":
                    await RelayPosApi("soldout-all", CaseData(root), "renderProducts");
                    break;

                case "soldoutByQty":
                    await RelayPosApi("soldout-by-qty", CaseData(root), "renderProducts");
                    break;
                // 聚好外卖
                case "loadTakeoutOrders":
                    {
                        var ordersTakeout = await api.GetTakeoutOrdersAsync();
                        var msg = new { action = "renderTakeoutOrders", data = ordersTakeout };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msg, JsonOpts));
                        break;
                    }

                case "acceptTakeoutOrder":
                    {
                        var id = root.GetProperty("data").GetProperty("id").GetInt32();
                        await api.AcceptTakeoutOrderAsync(id);
                        var ordersacceptTakeout = await api.GetTakeoutOrdersAsync();
                        var msg = new { action = "renderTakeoutOrders", data = ordersacceptTakeout };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msg, JsonOpts));
                        break;
                    }

                case "rejectTakeoutOrder":
                    {
                        var id = root.GetProperty("data").GetProperty("id").GetInt32();
                        await api.RejectTakeoutOrderAsync(id);
                        var ordersrejectTakeout = await api.GetTakeoutOrdersAsync();
                        var msg = new { action = "renderTakeoutOrders", data = ordersrejectTakeout };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msg, JsonOpts));
                        break;
                    }

                case "acceptAllTakeout":
                    {
                        await api.AcceptAllTakeoutAsync();
                        var ordersacceptAllTakeout = await api.GetTakeoutOrdersAsync();
                        var msg = new { action = "renderTakeoutOrders", data = ordersacceptAllTakeout };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msg, JsonOpts));
                        break;
                    }
                // 定金
                case "loadDeposits":
                    {
                        var deposits = await api.GetDepositsAsync();
                        var msg = new { action = "renderDeposits", data = deposits };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msg, JsonOpts));
                        break;
                    }

                case "verifyDeposit":
                    {
                        var id = root.GetProperty("data").GetProperty("id").GetInt32();
                        await api.VerifyDepositAsync(id);
                        var deposits = await api.GetDepositsAsync();
                        var msg = new { action = "renderDeposits", data = deposits };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msg, JsonOpts));
                        break;
                    }

                case "addDeposit":
                    L.ShowMessage(L.T("FeatureDeposit"));
                    break;
                // 叫号
                case "loadCallQueue":
                    {
                        var data = await api.GetCallQueueAsync();
                        var msg = new { action = "renderCallQueue", data };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msg, JsonOpts));
                        break;
                    }

                case "recall":
                    {
                        var id = root.GetProperty("data").GetProperty("id").GetInt32();
                        await api.RecallAsync(id);
                        var data = await api.GetCallQueueAsync();
                        var msg = new { action = "renderCallQueue", data };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msg, JsonOpts));
                        break;
                    }

                case "picked":
                    {
                        var id = root.GetProperty("data").GetProperty("id").GetInt32();
                        await api.MarkPickedAsync(id);
                        var data = await api.GetCallQueueAsync();
                        var msg = new { action = "renderCallQueue", data };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msg, JsonOpts));
                        break;
                    }
                // 挂账（credit-* 走 RelayPosApi，分页 10/页）
                case "loadCredits":
                    await RelayPosApi("credit-list", CaseData(root), "creditListResult");
                    break;

                case "settleCredit":
                    await RelayPosApi("credit-settle", CaseData(root), "creditSettleResult");
                    break;

                case "batchRemind":
                    await RelayPosApi("credit-remind", CaseData(root), "creditRemindResult");
                    break;

                case "addCredit":
                    await RelayPosApi("credit-save", CaseData(root), "creditSaveResult");
                    break;

                // 存取（storage-* 全走 RelayPosApi；会员选择/凭证/柜位由页面弹窗实现，打印凭证复用 printReceipt）
                case "loadStorages":
                    await RelayPosApi("storage-list", CaseData(root), "storageListResult");
                    break;

                case "saveStorage":
                    await RelayPosApi("storage-save", CaseData(root), "storageSaveResult");
                    break;

                case "pickStorage":
                    await RelayPosApi("storage-pick", CaseData(root), "storagePickResult");
                    break;

                case "storageLocations":
                    await RelayPosApi("storage-locations", CaseData(root), "storageLocationsResult");
                    break;

                // 预订与订金（reservation-* 全走 RelayPosApi；定金收据由页面组 ReceiptDto 走 printReceipt）
                case "loadReservations":
                    await RelayPosApi("reservation-list", CaseData(root), "reservationListResult");
                    break;

                case "saveReservation":
                    await RelayPosApi("reservation-save", CaseData(root), "reservationSaveResult");
                    break;

                case "verifyReservation":
                    await RelayPosApi("reservation-verify", CaseData(root), "reservationVerifyResult");
                    break;

                case "cancelReservation":
                    await RelayPosApi("reservation-cancel", CaseData(root), "reservationCancelResult");
                    break;

                case "loadReserveTables":
                    await RelayPosApi("reservation-tables", CaseData(root), "reserveTablesResult");
                    break;

                // 叫号取餐（pickup-* 全走 RelayPosApi；语音播报本地 SAPI 合成）
                case "loadPickups":
                    await RelayPosApi("pickup-list", CaseData(root), "pickupListResult");
                    break;

                case "pickupCook":
                    await RelayPosApi("pickup-cook", CaseData(root), "pickupCookResult");
                    break;

                case "pickupCall":
                    await RelayPosApi("pickup-call", CaseData(root), "pickupCallResult");
                    break;

                case "pickupServe":
                    await RelayPosApi("pickup-serve", CaseData(root), "pickupServeResult");
                    break;

                case "pickupSpeak":
                    SpeakText(root.GetProperty("data").GetProperty("text").GetString() ?? "");
                    break;
                // 团购券 核销
                case "loadCoupon":
                    {
                        var data = await api.GetCouponDataAsync();
                        var msg = new { action = "renderCoupon", data };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msg, JsonOpts));
                        break;
                    }

                case "verifyCoupon":
                    {
                        var code = root.GetProperty("data").GetProperty("code").GetString();
                        var resultverifyCoupon = await api.VerifyCouponAsync(code);
                        if (resultverifyCoupon.Success)
                        {
                            var data = await api.GetCouponDataAsync();
                            var msg = new { action = "renderCoupon", data };
                            webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msg, JsonOpts));
                        }
                        else
                        {
                            L.ShowMessage(resultverifyCoupon.Message);
                        }
                        break;
                    }
                // 云店管理
                case "loadCloudShop":
                    {
                        var data = await api.GetCloudShopAsync();
                        var msg = new { action = "renderCloudShop", data };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msg, JsonOpts));
                        break;
                    }

                case "cloudQuickAction":
                    {
                        var type = root.GetProperty("data").GetProperty("type").GetString();
                        L.ShowMessage(L.T("QuickActionDev", type));
                        break;
                    }

                case "openOnlineOrder":
                    {
                        var id = root.GetProperty("data").GetProperty("id").GetInt32();
                        L.ShowMessage(L.T("OnlineOrderDev", id));
                        break;
                    }

                case "openOnlineShop":
                    L.ShowMessage(L.T("OnlineShopDev"));
                    break;
                // 系统设置（settings-* 走 RelayPosApi；deviceInfo 为本机实时信息）
                case "loadAllSettings":
                    await RelayPosApi("settings-get", CaseData(root), "settingsGetResult");
                    break;

                case "saveAllSettings":
                    await RelayPosApi("settings-save", CaseData(root), "settingsSaveResult");
                    break;

                case "paymentToggle":
                    await RelayPosApi("settings-payment-toggle", CaseData(root), "paymentToggleResult");
                    break;

                case "payMethodsGet":
                    await RelayPosApi("pos-pay-methods", CaseData(root), "payMethodsGetResult");
                    break;

                case "deviceInfo":
                    {
                        var info = BuildDeviceInfo();
                        var msg = new { action = "deviceInfoResult", data = info };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msg, JsonOpts));
                        break;
                    }

                // 自动升级：检查清单（只读，不改任何文件）
                case "checkUpdate":
                    {
                        var r = await UpdateService.CheckAsync(api.BaseUrl);
                        PushToPage("checkUpdateResult", r);
                        break;
                    }

                // 自动升级：下载 → 校验 → 交给 upgrade.ps1 安装（成功后本程序自动退出并重启）
                case "doUpdate":
                    _ = RunUpdateAsync();
                    break;

                // 登录
                case "login":
                    {
                        var employeeNo = root.GetProperty("data").GetProperty("employeeNo").GetString();
                        var password = root.GetProperty("data").GetProperty("password").GetString();
                        var resultlogin = await api.LoginAsync(employeeNo, password);

                        // 登录成功即恢复打印轮询（若因会话失效被暂停）
                        if (resultlogin?.Success == true) _printAgent?.Resume();

                        var msg = new { action = "loginResult", data = resultlogin };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msg, JsonOpts));
                        break;
                    }

                case "changePassword":
                    {
                        var oldPassword = root.GetProperty("data").GetProperty("oldPassword").GetString() ?? "";
                        var newPassword = root.GetProperty("data").GetProperty("newPassword").GetString() ?? "";
                        var changed = await api.ChangePasswordAsync(oldPassword, newPassword);
                        var msg = new { action = "changePasswordResult", data = changed };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msg, JsonOpts));
                        break;
                    }

                case "switchShop":
                    L.ShowMessage(L.T("SwitchShopDev"));
                    break;

                // 网络状态：页面主动请求检测一次（页面加载、点击指示灯重测时调用）
                case "checkNetwork":
                    {
                        _lastNetState = null;      // 强制重新推送
                        await CheckNetworkAsync();
                        break;
                    }

                case "loginByCard":
                    L.ShowMessage(L.T("CardLoginDev"));
                    break;

                case "loginByScan":
                    L.ShowMessage(L.T("ScanLoginDev"));
                    break;

                // 前端脚本异常上报（WebView2 无 DevTools，错误写入 webview.log 便于排查）
                case "pageError":
                    {
                        string errMsg = root.TryGetProperty("data", out var dErr) && dErr.TryGetProperty("message", out var mErr)
                            ? mErr.GetString() : L.T("PageErrorNoDetail");
                        Log("前端脚本异常: " + errMsg);
                        break;
                    }

                // ===== 店铺绑定 =====
                // 本机机器码（绑定页展示，供老板在后台核对登记）
                case "getMachineCode":
                    {
                        var mcMsg = new
                        {
                            action = "machineCodeResult",
                            data = new { machineCode = MachineCode.Get(), display = MachineCode.GetDisplay() }
                        };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(mcMsg, JsonOpts));
                        break;
                    }

                // 校验绑定码并绑定店铺（真伪/有效期/一次性由后端校验，成功带出店铺信息）
                case "bindShop":
                    {
                        root.TryGetProperty("data", out var dBind);
                        bool hasData = dBind.ValueKind == JsonValueKind.Object;

                        // 机器码兜底：页面若因时序/缓存未取到，直接用宿主算出的机器码，避免绑定被误判为失败
                        string bindMachine = hasData && dBind.TryGetProperty("machineCode", out var bm)
                            ? (bm.GetString() ?? "") : "";
                        if (string.IsNullOrWhiteSpace(bindMachine)) bindMachine = MachineCode.Get();

                        var bindResult = await api.BindVerifyAsync(new
                        {
                            bindCode = hasData && dBind.TryGetProperty("bindCode", out var bc) ? bc.GetString() : "",
                            machineCode = bindMachine,
                            terminalNo = hasData && dBind.TryGetProperty("terminalNo", out var bt) ? bt.GetString() : "",
                            deviceName = hasData && dBind.TryGetProperty("deviceName", out var bd) ? bd.GetString() : ""
                        });

                        // 绑定成功即恢复打印轮询（绑定后 L1 机器码路径已可用）
                        if (bindResult != null && bindResult.TryGetValue("success", out var bs)
                            && bs is System.Text.Json.JsonElement je && je.ValueKind == JsonValueKind.True)
                            _printAgent?.Resume();

                        var bindMsg = new { action = "bindShopResult", data = bindResult };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(bindMsg, JsonOpts));
                        break;
                    }

                // 登录页打开时按机器码带出当前绑定的店铺信息（未绑定时 bound=false）
                case "loadShopInfo":
                    {
                        var shopInfo = await api.GetShopInfoAsync(MachineCode.Get());
                        var shopMsg = new { action = "shopInfo", data = shopInfo };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(shopMsg, JsonOpts));
                        break;
                    }

                // 员工管理
                case "saveStaffPermissions":
                    {
                        var dPerm = root.GetProperty("data");
                        var rPerm = await api.StaffPermsSaveAsync(
                            dPerm.GetProperty("employeeNo").GetString(),
                            dPerm.GetProperty("permissions"),
                            dPerm.TryGetProperty("operatorNo", out var pop) ? pop.GetString() : "",
                            dPerm.TryGetProperty("device", out var pdv) ? pdv.GetString() : "");
                        var msgPerm = new { action = "saveStaffPermissionsResult", data = rPerm };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msgPerm, JsonOpts));
                        break;
                    }

                // 员工列表（员工管理页加载）
                case "staffList":
                    {
                        var staffRows = await api.GetStaffListAsync();
                        var msgList = new { action = "staffListResult", data = staffRows };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msgList, JsonOpts));
                        break;
                    }

                // ===== 角色管理 =====
                case "roleList":
                    {
                        var roleData = await api.GetRoleListAsync();
                        var msgRole = new { action = "roleListResult", data = roleData };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msgRole, JsonOpts));
                        break;
                    }

                case "roleSave":
                    {
                        var dRole = root.GetProperty("data");
                        var rRole = await api.RoleSaveAsync(new
                        {
                            id = dRole.TryGetProperty("id", out var rid) ? rid.GetInt32() : 0,
                            name = dRole.GetProperty("name").GetString(),
                            remark = dRole.TryGetProperty("remark", out var rmk) ? rmk.GetString() : "",
                            permissions = dRole.GetProperty("permissions"),
                            operatorNo = dRole.TryGetProperty("operatorNo", out var rop) ? rop.GetString() : ""
                        });
                        var msgRoleSave = new { action = "roleSaveResult", data = rRole };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msgRoleSave, JsonOpts));
                        break;
                    }

                case "roleDelete":
                    {
                        var dRoleDel = root.GetProperty("data");
                        var rRoleDel = await api.RoleDeleteAsync(
                            dRoleDel.GetProperty("id").GetInt32(),
                            dRoleDel.TryGetProperty("operatorNo", out var rdop) ? rdop.GetString() : "");
                        var msgRoleDel = new { action = "roleDeleteResult", data = rRoleDel };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msgRoleDel, JsonOpts));
                        break;
                    }

                // ===== 操作日志 =====
                case "logOp":
                    {
                        var dLog = root.GetProperty("data").GetRawText();
                        var logObj = JsonSerializer.Deserialize<Dictionary<string, object>>(dLog);
                        await api.OpLogAddAsync(logObj);
                        break;
                    }

                case "oplogList":
                    {
                        var dOplog = root.GetProperty("data");
                        var pageData = await api.GetOpLogListAsync(
                            dOplog.TryGetProperty("page", out var p) ? p.GetInt32() : 1,
                            dOplog.TryGetProperty("pageSize", out var ps) ? ps.GetInt32() : 20,
                            dOplog.TryGetProperty("operatorNo", out var on) ? on.GetString() : "",
                            dOplog.TryGetProperty("keyword", out var kw) ? kw.GetString() : "");
                        var msgOplog = new { action = "oplogListResult", data = pageData };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msgOplog, JsonOpts));
                        break;
                    }

                case "oplogClear":
                    {
                        var dClear = root.GetProperty("data");
                        var rClear = await api.OpLogClearAsync(
                            dClear.TryGetProperty("operatorNo", out var cop) ? cop.GetString() : "");
                        var msgClear = new { action = "oplogClearResult", data = rClear };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msgClear, JsonOpts));
                        break;
                    }

                case "createStaff":
                    {
                        var dCreate = root.GetProperty("data");
                        var rCreate = await api.StaffCreateAsync(new
                        {
                            name = dCreate.GetProperty("name").GetString(),
                            phone = dCreate.GetProperty("phone").GetString(),
                            role = dCreate.GetProperty("role").GetString(),
                            parttime = dCreate.GetProperty("parttime").GetBoolean(),
                            initPwd = dCreate.TryGetProperty("initPwd", out var ip) ? ip.GetString() : "",
                            operatorNo = dCreate.TryGetProperty("operatorNo", out var cop1) ? cop1.GetString() : "",
                            device = dCreate.TryGetProperty("device", out var cdv1) ? cdv1.GetString() : ""
                        });
                        var msgCreate = new { action = "staffCreateResult", data = rCreate };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msgCreate, JsonOpts));
                        break;
                    }

                case "toggleStaffStatus":
                    {
                        var dToggle = root.GetProperty("data");
                        var rToggle = await api.StaffToggleAsync(
                            dToggle.GetProperty("employeeNo").GetString(),
                            dToggle.GetProperty("targetStatus").GetString(),
                            dToggle.TryGetProperty("operatorNo", out var top) ? top.GetString() : "",
                            dToggle.TryGetProperty("device", out var tdv) ? tdv.GetString() : "");
                        var msgToggle = new { action = "staffToggleResult", data = rToggle };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msgToggle, JsonOpts));
                        break;
                    }

                case "resetStaffPwd":
                    {
                        var dReset = root.GetProperty("data");
                        var rReset = await api.StaffResetPwdAsync(
                            dReset.GetProperty("employeeNo").GetString(),
                            dReset.TryGetProperty("newPwd", out var rnp) ? rnp.GetString() : "",
                            dReset.TryGetProperty("operatorNo", out var rop2) ? rop2.GetString() : "",
                            dReset.TryGetProperty("device", out var rdv2) ? rdv2.GetString() : "");
                        var msgReset = new { action = "staffResetPwdResult", data = rReset };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msgReset, JsonOpts));
                        break;
                    }

                // 员工账号只允许「停用」，不允许删除（业务规则 2026-10-04）
                case "deleteStaff":
                    {
                        var msgDel = new { action = "staffDeleteResult", data = new { success = false, message = L.T("StaffDeleteDisabled") } };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msgDel, JsonOpts));
                        break;
                    }


                // +++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++
                // 跳转 点餐页
                case "goToOrder":
                case "goToDiancan":
                    webView.CoreWebView2.Navigate("http://app.local/diancan.html");
                    break;

                // 商品管理
                case "goToProducts":
                case "goToAdmin":
                    webView.CoreWebView2.Navigate("http://app.local/products.html");
                    break;

                // 订单查询
                case "goToOrders":
                    webView.CoreWebView2.Navigate("http://app.local/orders.html");
                    break;

                // 结算页
                case "goToPay":
                    webView.CoreWebView2.Navigate("http://app.local/pay.html");
                    break;

                // 返回工作台
                case "goBack":
                    {
                        // 防连点：600ms 内只认一次；导航未完成时忽略（导航超过 3 秒视为卡死放行）。
                        var nowUtc = DateTime.UtcNow;
                        if (_lastBackAt != DateTime.MinValue
                            && (nowUtc - _lastBackAt).TotalMilliseconds < 600)
                        {
                            Log("返回被防抖忽略（600ms 内重复点击）");
                            break;
                        }
                        if (Volatile.Read(ref _navInFlight) == 1
                            && (nowUtc - _navStartedAt).TotalMilliseconds < 3000)
                        {
                            Log("返回被忽略（上一次导航尚未完成）");
                            break;
                        }
                        _lastBackAt = nowUtc;
                        if (webView.CoreWebView2.CanGoBack)
                            webView.CoreWebView2.GoBack();
                        else
                            webView.CoreWebView2.Navigate("http://app.local/main.html");
                        break;
                    }

                // 统一导航（推荐用这个）
                case "navigate":
                    string page = root.GetProperty("page").GetString();
                    webView.CoreWebView2.Navigate($"http://app.local/{page}.html");
                    break;

                // 后端基址查询：页面侧拼图片等静态资源绝对地址用
                // （后端统一存相对路径 uploads/products/...，必须补基址才能打开）
                case "getApiBase":
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new { action = "apiBaseResult", data = new { baseUrl = api.BaseUrl } }, JsonOpts));
                    break;

                case "getLocale":
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                        new
                        {
                            action = "localeResult",
                            data = new { locale = L.Locale, direction = L.Direction }
                        }, JsonOpts));
                    break;

                case "setLocale":
                    {
                        string requested = root.TryGetProperty("data", out var localeData)
                            && localeData.TryGetProperty("locale", out var localeElement)
                            ? (localeElement.GetString() ?? "") : "";
                        bool changed = L.SetLocale(requested);
                        if (changed)
                        {
                            api.SetLocale(L.Locale);
                            try
                            {
                                await webView.CoreWebView2.AddScriptToExecuteOnDocumentCreatedAsync(
                                    "window.__LSF_LOCALE__ = " + JsonSerializer.Serialize(L.Locale) + ";");
                            }
                            catch (Exception exLocale)
                            {
                                Log("注入界面语言失败：" + exLocale.Message);
                            }
                        }
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(
                            new
                            {
                                action = "setLocaleResult",
                                data = new
                                {
                                    success = changed,
                                    locale = L.Locale,
                                    direction = L.Direction,
                                    message = changed ? L.T("LocaleSaved") : L.T("LocaleInvalid")
                                }
                            }, JsonOpts));
                        break;
                    }

                // ===== 服务器地址自愈（应急改址）=====
                // 弹窗数据：当前地址 / 候选簿（二维码与文案都用当前基址，见 common.js）
                case "apiBaseInfo":
                    {
                        var bk = LoadAddressBook();
                        var lan = ReadLanEndpointInfo();
                        string lanBase = lan.lanUrl.TrimEnd('/');
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(new
                        {
                            action = "apiBaseInfoResult",
                            data = new
                            {
                                baseUrl = api.BaseUrl,
                                lastShopName = bk.lastShopName,
                                candidates = bk.items.Select(c => new { c.url, c.shop, c.shopCode }).ToList(),
                                lanUrl = lan.found ? lan.lanUrl : "",
                                lanIp = lan.found ? lan.lanIp : "",
                                lanFound = lan.found,
                                lanEndpoints = lan.found ? (object)new
                                {
                                    h5 = lan.lanUrl,
                                    boss = lanBase + "/boss/",
                                    kds = lanBase + "/kds/",
                                    waiter = lanBase + "/waiter/",
                                    ping = lanBase + "/index.php?r=tblgoods/ping",
                                } : null,
                            }
                        }, JsonOpts));
                        break;
                    }

                // 测试连接（免鉴权 kds-ping，返回店铺名供人工核对）
                case "testApiBase":
                    {
                        var tUrl = NormalizeBase(root.GetProperty("url").GetString() ?? "");
                        var pr = await ProbeAsync(tUrl);
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(new
                        {
                            action = "testApiBaseResult",
                            data = new { url = tUrl, ok = pr.ok, shop = pr.shop, shopCode = pr.shopCode, ms = pr.ms, message = pr.msg }
                        }, JsonOpts));
                        break;
                    }

                // 应用新地址。requireAuth=true 时先在【新地址】上用店长账号登录校验：
                // 新地址已 ping 通，所以鉴权能正常走，不依赖旧后端（绕开鸡生蛋）
                case "applyApiBase":
                    {
                        var aUrl = NormalizeBase(root.GetProperty("url").GetString() ?? "");
                        bool requireAuth = root.TryGetProperty("requireAuth", out var ra) && ra.ValueKind == JsonValueKind.True;
                        string emp = "", pwd = "";
                        if (root.TryGetProperty("employeeNo", out var e1)) emp = e1.GetString() ?? "";
                        if (root.TryGetProperty("password", out var p1)) pwd = p1.GetString() ?? "";

                        bool ok = false; string message = "", shop = "", role = "", name = "", token = ""; bool loggedIn = false;
                        try
                        {
                            if (aUrl.Length == 0) throw new InvalidOperationException("请填写服务器地址");

                            var pr = await ProbeAsync(aUrl);
                            if (!pr.ok) throw new InvalidOperationException("无法连接该地址：" + pr.msg);
                            shop = pr.shop;

                            if (requireAuth)
                            {
                                if (emp.Trim().Length == 0 || pwd.Length == 0)
                                    throw new InvalidOperationException("请填写店长工号与密码");
                                var tmp = new ApiClient(aUrl + "/");
                                var lr = await tmp.LoginAsync(emp.Trim(), pwd);
                                if (lr == null || !lr.Success) throw new InvalidOperationException(lr?.Message ?? "账号或密码错误");
                                if (Array.IndexOf(ManagerRoles, lr.Role) < 0)
                                    throw new InvalidOperationException("当前账号角色为「" + lr.Role + "」，仅店长/老板可修改服务器地址");
                                role = lr.Role; name = lr.Name; token = lr.Token ?? ""; loggedIn = true;
                            }

                            await ApplyApiBaseAsync(aUrl, loggedIn ? token : null);
                            ok = true; message = L.T("ServerAddressUpdated");
                        }
                        catch (Exception ex) { ok = false; message = ex.Message; }

                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(new
                        {
                            action = "applyApiBaseResult",
                            data = new { ok, baseUrl = api.BaseUrl, shop, role, name, loggedIn, message }
                        }, JsonOpts));
                        break;
                    }

                // 恢复默认：按候选簿顺序回退到第一个可连通的地址（无则 localhost）
                case "restoreApiBase":
                    {
                        bool ok = false; string message = "", url = "";
                        try
                        {
                            var bk = LoadAddressBook();
                            var curKey = BaseKey(api.BaseUrl);
                            var cands = new List<string>();
                            foreach (var c in bk.items)
                                if (BaseKey(c.url) != curKey && !cands.Contains(c.url)) cands.Add(c.url);
                            cands.Add("http://localhost:" + ApiPort);

                            foreach (var u in cands)
                            {
                                var pr = await ProbeAsync(u, 2000);
                                if (!pr.ok) continue;
                                await ApplyApiBaseAsync(u, null);
                                url = u; ok = true; message = L.T("RestoredTo", u); break;
                            }
                            if (!ok) message = L.T("NoCandidateAddresses");
                        }
                        catch (Exception ex) { message = ex.Message; }
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(new
                        {
                            action = "restoreApiBaseResult",
                            data = new { ok, baseUrl = api.BaseUrl, url, message }
                        }, JsonOpts));
                        break;
                    }

            }
        }

        // ===== 叫号语音播报 =====
        /// <summary>语音播报：Windows SAPI（COM）本地合成；机器无语音引擎时静默忽略，不影响页面</summary>
        private void SpeakText(string text)
        {
            if (string.IsNullOrWhiteSpace(text)) return;
            Task.Run(() =>
            {
                try
                {
                    var t = Type.GetTypeFromProgID("SAPI.SpVoice");
                    if (t == null) return;
                    dynamic? voice = Activator.CreateInstance(t);
                    voice?.Speak(text, 1); // 1 = SVSFlagsAsync
                }
                catch { /* 无语音引擎/播报占用时忽略 */ }
            });
        }

        // ===== 钱箱 =====
        /// <summary>打开钱箱：钱箱挂在小票机（热敏打印机）的 RJ11 口，靠打印机指令触发</summary>
        private void OpenCashDrawer()
        {
            try
            {
                var printers = CashDrawer.InstalledPrinters();
                if (printers.Count == 0)
                {
                    L.ShowMessage(
                        L.T("NoPrinterInstalledBody"),
                        L.T("NoPrinterInstalledTitle"), MessageBoxButtons.OK, MessageBoxIcon.Warning);
                    ReplyCashDrawer(false, L.T("NoPrinterInstalledReply"));
                    return;
                }

                string? name = CashDrawer.Resolve(printers);
                if (string.IsNullOrWhiteSpace(name) || !printers.Contains(name!))
                {
                    // 没自动找到小票机 → 让收银员手动指定
                    name = CashDrawer.PromptSelect(this, printers, name);
                    if (string.IsNullOrWhiteSpace(name)) { ReplyCashDrawer(false, L.T("CashDrawerCancelled")); return; }
                    CashDrawer.SaveChoice(name!);
                }

                CashDrawer.Open(name!);
                Log("打开钱箱：" + name);
                ReplyCashDrawer(true, L.T("CashDrawerOpened"), name!);
            }
            catch (Exception ex)
            {
                Log("打开钱箱失败：" + ex.Message);
                ReplyCashDrawer(false, L.T("CashDrawerOpenFailed", ex.Message));
            }
        }

        private void ReplyCashDrawer(bool success, string message, string printer = "")
        {
            try
            {
                webView?.CoreWebView2?.PostWebMessageAsJson(JsonSerializer.Serialize(
                    new { action = "cashDrawerResult", data = new { success, message, printer } }, JsonOpts));
            }
            catch { /* 页面已关闭等情况忽略 */ }
        }

        /// <summary>
        /// 出票前查询生效模板（tpl-layout）。模板损坏/图片不可读 → 抛异常停止出票；
        /// 网络/旧服务端不可用 → 保持旧固定版式（离线仍可结账打印）。
        /// </summary>
        private async Task ApplyTicketLayoutAsync(ReceiptDto receipt)
        {
            // 版式只接受服务端权威结果：先清空页面可能夹带的 Layout/Context，
            // 避免预览页或旧客户端把过期/伪造版式带进真实出票。
            receipt.Layout = null;
            receipt.Context = null;
            receipt.OfflinePrivacy = false;
            string type = TicketLayoutRenderer.TicketTypeForDoc(receipt.DocType);
            if (type == "kitchen") return;   // 后厨继续走旧 sections 链路
            string cacheKey = type + "|" + (receipt.ShopName ?? string.Empty).Trim();
            try
            {
                var res = await api.GetTicketLayoutAsync(type, receipt.DocType ?? "", 0);
                bool ok = res.Success || res.Code == 200;
                if (!ok)
                {
                    if (!string.IsNullOrWhiteSpace(res.ErrorCode))
                        throw new PrintPayloadInvalidException(res.ErrorCode + "：" + res.Message);
                    TicketLayoutFallback.Apply(receipt, cacheKey);
                    return;
                }
                if (res.Data == null)
                {
                    TicketLayoutFallback.Apply(receipt, cacheKey);
                    return;
                }
                if (!res.Data.HasTemplate)
                {
                    // 明确「本店未配置模板」：缓存该状态，旧固定版式可正常显示会员信息
                    TicketLayoutCache.Set(cacheKey, false, null, string.Empty);
                    return;
                }
                if (res.Data.Layout == null)
                    throw new PrintPayloadInvalidException("E_TPL_LAYOUT_INVALID：生效模板为空");
                res.Data.Layout.Image ??= new TicketImageLayoutDto();
                if (!string.IsNullOrWhiteSpace(res.Data.ImageDataUrl))
                    res.Data.Layout.Image.DataUrl = res.Data.ImageDataUrl;
                TicketLayoutCache.Set(cacheKey, true, res.Data.Layout, res.Data.ImageDataUrl);
                receipt.Layout = res.Data.Layout;
            }
            catch (PrintPayloadInvalidException)
            {
                throw;   // 模板损坏：必须零出纸
            }
            catch (Exception)
            {
                // 离线/旧服务端：使用最近一次成功版式；没有缓存则旧版式+隐私兜底
                TicketLayoutFallback.Apply(receipt, cacheKey);
            }
        }

        private void ReplyPrintReceipt(bool success, string message, string printer, string code = "")
        {
            try
            {
                webView?.CoreWebView2?.PostWebMessageAsJson(JsonSerializer.Serialize(
                    new { action = "printReceiptResult", data = new { success, message, printer, code } }, JsonOpts));
            }
            catch { /* 页面已关闭等情况忽略 */ }
        }

        /// <summary>顾客显示屏 配置/测试 回执（printer 页消费）</summary>
        private void ReplyCustomerDisplaySave(bool success, string message)
        {
            try
            {
                webView?.CoreWebView2?.PostWebMessageAsJson(JsonSerializer.Serialize(
                    new { action = "customerDisplaySaveResult", data = new { success, message } }, JsonOpts));
            }
            catch { /* 页面已关闭等情况忽略 */ }
        }

        // ===================== 订单页通用透传 =====================

        /// <summary>从消息 root 提取 data 节点（无则 null）</summary>
        private static JsonElement? CaseData(JsonElement root)
        {
            if (root.TryGetProperty("data", out var d) && d.ValueKind == JsonValueKind.Object)
                return JsonSerializer.Deserialize<JsonElement>(d.GetRawText());
            return null;
        }

        /// <summary>
        /// 订单页接口透传：data 原样 POST 到 tblgoods/{route}，
        /// 把响应 {code,message,data} 统一转成 {action:resultAction, data:{success,message,data}} 回给页面。
        /// </summary>
        private async Task RelayPosApi(string route, JsonElement? data, string resultAction)
        {
            try
            {
                var payload = data.HasValue
                    ? JsonSerializer.Deserialize<JsonElement>(data.Value.GetRawText())
                    : JsonSerializer.Deserialize<JsonElement>("{}");
                string raw = await api.PostRawAsync(route, payload);

                string success = "false";
                string message = "";
                string dataJson = "null";
                using var doc = JsonDocument.Parse(raw);
                var el = doc.RootElement;
                if (el.TryGetProperty("code", out var c) && c.ValueKind == JsonValueKind.Number)
                    success = c.GetInt32() == 200 ? "true" : "false";
                if (el.TryGetProperty("message", out var m) && m.ValueKind == JsonValueKind.String)
                    message = m.GetString() ?? "";
                if (el.TryGetProperty("data", out var d) && d.ValueKind != JsonValueKind.Null)
                    dataJson = d.GetRawText();
                webView?.CoreWebView2?.PostWebMessageAsJson(
                    "{\"action\":\"" + resultAction + "\",\"data\":{\"success\":" + success +
                    ",\"message\":" + JsonSerializer.Serialize(message) +
                    ",\"data\":" + dataJson + "}}");
            }
            catch (Exception ex)
            {
                Log("订单接口 " + route + " 失败：" + ex.Message);
                try
                {
                    webView?.CoreWebView2?.PostWebMessageAsJson(
                        "{\"action\":\"" + resultAction + "\",\"data\":{\"success\":false,\"message\":" +
                        JsonSerializer.Serialize("请求失败：" + ex.Message) + ",\"data\":null}}");
                }
                catch { /* 页面已关闭等情况忽略 */ }
            }
        }

        /// <summary>导出 CSV：写入 文档\立收富导出\ 并在资源管理器中定位（BOM 防 Excel 乱码）</summary>
        private void ExportCsvFile(string name, string csv)
        {
            string safeName = string.IsNullOrWhiteSpace(name) ? "导出" : name;
            foreach (var ch in Path.GetInvalidFileNameChars()) safeName = safeName.Replace(ch, '_');
            string dir = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.MyDocuments), "立收富导出");
            Directory.CreateDirectory(dir);
            string file = Path.Combine(dir, safeName + "_" + DateTime.Now.ToString("yyyyMMdd_HHmmss", CultureInfo.InvariantCulture) + ".csv");
            File.WriteAllText(file, "\uFEFF" + csv, new System.Text.UTF8Encoding(true));
            Log("导出 CSV：" + file);
            ReplyExportCsv(true, "已导出 " + file, file);
            try { System.Diagnostics.Process.Start("explorer.exe", "/select,\"" + file + "\""); } catch { }
        }

        private void ReplyExportCsv(bool success, string message, string path = "")
        {
            try
            {
                webView?.CoreWebView2?.PostWebMessageAsJson(JsonSerializer.Serialize(
                    new { action = "exportCsvResult", data = new { success, message, path } }, JsonOpts));
            }
            catch { /* 页面已关闭等情况忽略 */ }
        }

        /// <summary>导出 Excel(.xlsx)：页面侧已按 OOXML 生成好字节（base64），这里解码落盘并定位</summary>
        private void ExportXlsxFile(string name, string base64)
        {
            if (string.IsNullOrWhiteSpace(base64)) throw new Exception("导出内容为空");
            byte[] bytes = Convert.FromBase64String(base64);
            string safeName = string.IsNullOrWhiteSpace(name) ? "导出" : name;
            foreach (var ch in Path.GetInvalidFileNameChars()) safeName = safeName.Replace(ch, '_');
            string dir = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.MyDocuments), "立收富导出");
            Directory.CreateDirectory(dir);
            string file = Path.Combine(dir, safeName + "_" + DateTime.Now.ToString("yyyyMMdd_HHmmss", CultureInfo.InvariantCulture) + ".xlsx");
            File.WriteAllBytes(file, bytes);
            Log("导出 Excel：" + file);
            ReplyExportXlsx(true, "已导出 " + file, file);
            try { System.Diagnostics.Process.Start("explorer.exe", "/select,\"" + file + "\""); } catch { }
        }

        private void ReplyExportXlsx(bool success, string message, string path = "")
        {
            try
            {
                webView?.CoreWebView2?.PostWebMessageAsJson(JsonSerializer.Serialize(
                    new { action = "exportXlsxResult", data = new { success, message, path } }, JsonOpts));
            }
            catch { /* 页面已关闭等情况忽略 */ }
        }

        // ===================== 打印机管理 =====================

        /// <summary>数据库设备 + 本机系统打印机 → 合并后推给页面</summary>
        private async Task PushPrinterList(string message = "", bool ok = true)
        {
            try
            {
                var dbList = await api.GetPrintersAsync();
                FrontDocPolicy.Set(dbList);
                var pcList = PrinterManager.ListPcPrinters();
                var merged = PrinterManager.Merge(dbList, pcList);

                var names = pcList.Select(p => p.Name).ToList();
                var msg = new
                {
                    action = "renderPrinters",
                    data = new
                    {
                        list = merged,
                        pcNames = names,
                        // 收银机小票机（结账小票 + 钱箱共用）：Saved = 手动指定的，Effective = 实际会用哪台
                        receiptSaved = CashDrawer.LoadChoice() ?? "",
                        receiptEffective = CashDrawer.Resolve(names) ?? "",
                        printMode = dbList.FirstOrDefault()?.PrintMode ?? "direct",
                        checkedAt = DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss", CultureInfo.InvariantCulture),
                        message,
                        ok,
                    }
                };
                webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msg, JsonOpts));
            }
            catch (Exception ex)
            {
                Log("加载打印机列表失败：" + ex.Message);
                var msg = new
                {
                    action = "renderPrinters",
                    data = new
                    {
                        list = new List<PrinterDto>(),
                        pcNames = new List<string>(),
                        receiptSaved = "",
                        receiptEffective = "",
                        printMode = "direct",
                        checkedAt = DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss", CultureInfo.InvariantCulture),
                        message = L.T("LoadPrinterFailed", ex.Message),
                        ok = false,
                    }
                };
                webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msg, JsonOpts));
            }
        }

        /// <summary>全部检测：网口设备走服务端 TCP 探测，本机设备取系统队列实时状态</summary>
        private async Task DetectAllPrinters(JsonElement root)
        {
            try
            {
                var ids = RootIds(root);            // 可选：只检测指定 id
                var detect = await api.DetectPrintersAsync(ids);
                var dbList = detect.List.Count > 0 ? detect.List : await api.GetPrintersAsync();
                FrontDocPolicy.Set(dbList);
                var pcList = PrinterManager.ListPcPrinters();
                var merged = PrinterManager.Merge(dbList, pcList);

                int online = merged.Count(p => p.Enabled && p.Status == "在线");
                int bad = merged.Count(p => p.Enabled && (p.Status == "离线" || p.Status == "异常"));

                var msg = new
                {
                    action = "renderPrinters",
                    data = new
                    {
                        list = merged,
                        pcNames = pcList.Select(p => p.Name).ToList(),
                        checkedAt = detect.CheckedAt == "" ? DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss", CultureInfo.InvariantCulture) : detect.CheckedAt,
                        message = $"检测完成：在线 {online} 台" + (bad > 0 ? $"，离线/异常 {bad} 台" : ""),
                        ok = true,
                    }
                };
                webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msg, JsonOpts));
            }
            catch (Exception ex)
            {
                Log("打印机检测失败：" + ex.Message);
                await PushPrinterList("检测失败：" + ex.Message, false);
            }
        }

        private List<int> RootIds(JsonElement root)
        {
            try
            {
                if (!root.TryGetProperty("data", out var d)) return new List<int>();
                if (!d.TryGetProperty("ids", out var ids) || ids.ValueKind != JsonValueKind.Array) return new List<int>();
                var list = new List<int>();
                foreach (var it in ids.EnumerateArray())
                    if (it.TryGetInt32(out int v)) list.Add(v);
                return list;
            }
            catch { return new List<int>(); }
        }

        /// <summary>打印测试：本机设备用系统驱动真打，网口设备走服务端 9100 直发</summary>
        private async Task PrinterTest(JsonElement root)
        {
            var d = root.GetProperty("data");
            string pcName = GetStr(d, "pcName");
            int dbId = GetInt(d, "dbId");
            string shopName = GetStr(d, "shopName");
            string operatorName = GetStr(d, "operatorName");
            string printerName = GetStr(d, "name");
            string type = GetStr(d, "type");
            string connection = GetStr(d, "connection");
            string address = GetStr(d, "address");
            string paperSpec = GetStr(d, "paperSpec");

            try
            {
                if (!string.IsNullOrWhiteSpace(pcName))
                {
                    // 本机打印机：走 Windows 打印驱动（真实出纸）
                    var installed = CashDrawer.InstalledPrinters();
                    if (!installed.Contains(pcName))
                        throw new InvalidOperationException("本机未找到打印机：" + pcName);

                    var info = new PrinterTestInfo
                    {
                        ShopName = shopName,
                        PrinterName = string.IsNullOrWhiteSpace(printerName) ? pcName : printerName,
                        Type = type,
                        Connection = connection,
                        Address = string.IsNullOrWhiteSpace(address) ? "本机 " + pcName : address,
                        PaperSpec = paperSpec,
                        Operator = operatorName,
                        Source = "本机驱动",
                    };

                    string used = await Task.Run(() => ReceiptPrinter.PrintTestPage(pcName, info));
                    if (dbId > 0) await api.PrinterCountAsync(dbId);
                    Log("打印测试页：" + used);
                    await PushPrinterList($"测试页已发送到「{used}」，请查看打印机是否出纸", true);
                }
                else if (dbId > 0)
                {
                    // 网络打印机：服务端直连 9100 发送 ESC/POS
                    var r = await api.TestNetPrinterAsync(dbId, operatorName);
                    if (r?.Data?.List != null && r.Data.List.Count > 0)
                    {
                        var pcList = PrinterManager.ListPcPrinters();
                        var merged = PrinterManager.Merge(r.Data.List, pcList);
                        var msg = new
                        {
                            action = "renderPrinters",
                            data = new
                            {
                                list = merged,
                                pcNames = pcList.Select(p => p.Name).ToList(),
                                checkedAt = DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss", CultureInfo.InvariantCulture),
                                message = r.Message,
                                ok = r.Code == 200,
                            }
                        };
                        webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msg, JsonOpts));
                    }
                    else
                    {
                        await PushPrinterList(r?.Message ?? "打印测试失败", false);
                    }
                }
                else
                {
                    await PushPrinterList("该设备没有可用的打印通道，请先绑定本机打印机或填写网口地址", false);
                }
            }
            catch (Exception ex)
            {
                Log("打印测试失败：" + ex.Message);
                await PushPrinterList("打印测试失败：" + ex.Message, false);
            }
        }

        /// <summary>新增 / 修改打印机</summary>
        private async Task PrinterSave(JsonElement root)
        {
            try
            {
                var dto = JsonSerializer.Deserialize<PrinterSaveDto>(
                    root.GetProperty("data").GetRawText(), JsonOpts) ?? new PrinterSaveDto();

                var r = await api.SavePrinterAsync(dto);
                if (r?.Data?.List != null && r.Data.List.Count > 0)
                {
                    FrontDocPolicy.Set(r.Data.List);
                    var pcList = PrinterManager.ListPcPrinters();
                    var merged = PrinterManager.Merge(r.Data.List, pcList);
                    var msg = new
                    {
                        action = "renderPrinters",
                        data = new
                        {
                            list = merged,
                            pcNames = pcList.Select(p => p.Name).ToList(),
                            checkedAt = DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss", CultureInfo.InvariantCulture),
                            message = r.Message,
                            ok = r.Code == 200,
                        }
                    };
                    webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msg, JsonOpts));
                }
                else
                {
                    await PushPrinterList(r?.Message ?? "保存失败", false);
                }
            }
            catch (Exception ex)
            {
                Log("保存打印机失败：" + ex.Message);
                await PushPrinterList("保存失败：" + ex.Message, false);
            }
        }

        /// <summary>删除打印机</summary>
        private async Task PrinterDelete(JsonElement root)
        {
            try
            {
                var d = root.GetProperty("data");
                var r = await api.DeletePrinterAsync(GetInt(d, "id"), GetStr(d, "operatorNo"));
                await AfterPrinterAction(r, "删除失败");
            }
            catch (Exception ex) { await PushPrinterList("删除失败：" + ex.Message, false); }
        }

        /// <summary>启用 / 停用打印机</summary>
        private async Task PrinterToggle(JsonElement root)
        {
            try
            {
                var d = root.GetProperty("data");
                bool enabled = true;
                if (d.TryGetProperty("enabled", out var en))
                    enabled = en.ValueKind == JsonValueKind.True || (en.ValueKind == JsonValueKind.String && en.GetString() == "true");
                var r = await api.TogglePrinterAsync(GetInt(d, "id"), enabled, GetStr(d, "operatorNo"));
                await AfterPrinterAction(r, "操作失败");
            }
            catch (Exception ex) { await PushPrinterList("操作失败：" + ex.Message, false); }
        }

        /// <summary>设为默认打印机</summary>
        private async Task PrinterSetDefault(JsonElement root)
        {
            try
            {
                var d = root.GetProperty("data");
                var r = await api.SetDefaultPrinterAsync(GetInt(d, "id"), GetStr(d, "operatorNo"));
                await AfterPrinterAction(r, "设置失败");
            }
            catch (Exception ex) { await PushPrinterList("设置失败：" + ex.Message, false); }
        }

        /// <summary>打印计数 +1（页面在本机打完一张后回调）</summary>
        private async Task PrinterCount(JsonElement root)
        {
            try
            {
                var d = root.GetProperty("data");
                int id = GetInt(d, "id");
                if (id > 0) await api.PrinterCountAsync(id);
            }
            catch { /* 计数失败不影响打印 */ }
        }

        /// <summary>
        /// 指定收银机小票机（结账小票 + 钱箱共用同一台）。
        /// 收银端打印走 Windows 驱动，所以这里必须用「系统打印机名」，写入 exe 目录 cashdrawer.json；
        /// 传空 pcName = 删掉指定，恢复自动挑选。
        /// </summary>
        private async Task PrinterUseAsReceipt(JsonElement root)
        {
            try
            {
                var d = root.GetProperty("data");
                string want = GetStr(d, "pcName");

                var printers = CashDrawer.InstalledPrinters();

                if (string.IsNullOrWhiteSpace(want))
                {
                    CashDrawer.ClearChoice();
                    Log("收银机小票机：恢复自动挑选");
                    await PushPrinterList("已恢复自动挑选（小票与钱箱共用同一台）", true);
                    return;
                }

                // 用系统里的真实名字回写，避免大小写/空格差异导致之后匹配不上
                string? real = printers.FirstOrDefault(x =>
                    string.Equals(x, want, StringComparison.OrdinalIgnoreCase));

                if (real == null)
                {
                    await PushPrinterList("本机系统打印机里找不到「" + want + "」，请先安装驱动", false);
                    return;
                }

                CashDrawer.SaveChoice(real);
                Log("收银机小票机已设为：" + real);
                await PushPrinterList("已把「" + real + "」设为收银机小票机（结账小票与钱箱共用）", true);
            }
            catch (Exception ex)
            {
                await PushPrinterList("设置失败：" + ex.Message, false);
            }
        }

        private async Task AfterPrinterAction(PrinterActionResultDto? r, string failPrefix)
        {
            if (r?.Code == 200 && r.Data?.List != null)
            {
                FrontDocPolicy.Set(r.Data.List);
                var pcList = PrinterManager.ListPcPrinters();
                var merged = PrinterManager.Merge(r.Data.List, pcList);
                var msg = new
                {
                    action = "renderPrinters",
                    data = new
                    {
                        list = merged,
                        pcNames = pcList.Select(p => p.Name).ToList(),
                        printMode = r.Data.List.FirstOrDefault()?.PrintMode ?? "direct",
                        checkedAt = DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss", CultureInfo.InvariantCulture),
                        message = r.Message,
                        ok = r.Code == 200,
                    }
                };
                webView.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(msg, JsonOpts));
            }
            else
            {
                await PushPrinterList(r?.Message ?? failPrefix, false);
            }
        }

        private async Task PrinterModeSave(JsonElement root)
        {
            try
            {
                var d = root.GetProperty("data");
                string mode = GetStr(d, "mode");
                if (mode != "direct" && mode != "cloud")
                {
                    await PushPrinterList("打印模式无效", false);
                    return;
                }
                var result = await api.SetPrinterModeAsync(mode, GetStr(d, "operatorNo"));
                await AfterPrinterAction(result, "打印模式设置失败");
            }
            catch (Exception ex)
            {
                await PushPrinterList("打印模式设置失败：" + ex.Message, false);
            }
        }

        private static string GetStr(JsonElement d, string key)
            => d.TryGetProperty(key, out var v) && v.ValueKind == JsonValueKind.String ? (v.GetString() ?? "") : "";

        private static int GetInt(JsonElement d, string key)
            => d.TryGetProperty(key, out var v) && v.TryGetInt32(out int n) ? n : 0;

        // 打印小票（保留原有逻辑）
        private void PrintReceipt(CheckoutRequestDto request)
        {
            try
            {
                PrintDocument pd = new PrintDocument();
                // pd.PrinterSettings.PrinterName = "你的打印机名称";

                pd.PrintPage += (s, e) =>
                {
                    var font = new Font("Courier New", 10);
                    float y = 10;
                    e.Graphics.DrawString("       收银小票", font, Brushes.Black, 10, y); y += 25;
                    e.Graphics.DrawString("------------------------", font, Brushes.Black, 10, y); y += 25;

                    foreach (var item in request.Items)
                    {
                        string line = $"{item.Name}  x{item.Qty}  {item.Price * item.Qty:F2}";
                        e.Graphics.DrawString(line, font, Brushes.Black, 10, y);
                        y += 22;
                    }

                    e.Graphics.DrawString("------------------------", font, Brushes.Black, 10, y); y += 25;
                    e.Graphics.DrawString($"总计：{request.TotalAmount:F2} 元", font, Brushes.Black, 10, y); y += 25;
                    e.Graphics.DrawString($"时间：{DateTime.Now:yyyy-MM-dd HH:mm:ss}", font, Brushes.Black, 10, y); y += 25;
                    e.Graphics.DrawString("       谢谢光临！", font, Brushes.Black, 10, y);
                };

                pd.Print();
            }
            catch (Exception ex)
            {
                Console.WriteLine("打印失败：" + ex.Message);
            }
        }
        // 退出快捷键
        protected override bool ProcessCmdKey(ref Message msg, Keys keyData)
        {
            if (keyData == (Keys.Control | Keys.Shift | Keys.Q))
            {
                Application.Exit();
                return true;
            }
            return base.ProcessCmdKey(ref msg, keyData);
        }
        private static readonly JsonSerializerOptions JsonOpts = new()
        {
            PropertyNamingPolicy = JsonNamingPolicy.CamelCase
        };

        /// <summary>
        /// 页面 → C# 的入参反序列化选项（与 JsonOpts 的区别：额外开了大小写不敏感）。
        ///
        /// ⚠️ 页面里 postMessage 传下来的键名是 camelCase（tableId / people / operatorNo…），
        /// 而 DTO 属性名是 PascalCase（TableId / People / OperatorNo…）。
        /// 直接写 JsonSerializer.Deserialize&lt;T&gt;(json)（= 默认选项，大小写敏感）会**静默丢值**：
        /// 属性保持默认 0/空，页面看到的是「操作失败」或后端报参数错，且不抛异常、极难排查。
        /// 2026-10-11 的「开台提示桌台不存在」就是 tableId 被丢成 0 导致的。
        ///
        /// 注意：HttpClientJsonExtensions（PostAsJsonAsync / GetFromJsonAsync）自带 Web 默认
        /// （camelCase 写出 + 大小写不敏感读入），所以 ApiClient 那侧不需要这套选项；
        /// 本选项只给 Form1.cs 里直接调用 JsonSerializer 的地方用。
        /// </summary>
        private static readonly JsonSerializerOptions JsonInOpts = new()
        {
            PropertyNamingPolicy = JsonNamingPolicy.CamelCase,
            PropertyNameCaseInsensitive = true
        };

        // ===== 关于本机：本机实时设备信息（设计稿 45） =====
        [System.Runtime.InteropServices.StructLayout(System.Runtime.InteropServices.LayoutKind.Sequential)]
        private struct NativeMemoryStatus
        {
            public uint dwLength;
            public uint dwMemoryLoad;
            public ulong ullTotalPhys;
            public ulong ullAvailPhys;
            public ulong ullTotalPageFile;
            public ulong ullAvailPageFile;
            public ulong ullTotalVirtual;
            public ulong ullAvailVirtual;
            public ulong ullAvailExtendedVirtual;
        }

        [System.Runtime.InteropServices.DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool GlobalMemoryStatusEx(ref NativeMemoryStatus lpBuffer);

        private static double DirSizeMB(string path)
        {
            try
            {
                if (!System.IO.Directory.Exists(path)) return 0;
                double bytes = 0;
                foreach (var f in System.IO.Directory.EnumerateFiles(path, "*", System.IO.SearchOption.AllDirectories))
                {
                    try { bytes += new System.IO.FileInfo(f).Length; } catch { }
                }
                return Math.Round(bytes / 1024 / 1024, 1);
            }
            catch { return 0; }
        }

        private object BuildDeviceInfo()
        {
            string sn = "";
            try { sn = MachineCode.GetDisplay(); } catch { }
            string os = Environment.OSVersion.VersionString;
            try
            {
                using (var key = Microsoft.Win32.Registry.LocalMachine.OpenSubKey(@"SOFTWARE\Microsoft\Windows NT\CurrentVersion"))
                {
                    if (key != null)
                    {
                        var name = key.GetValue("ProductName") as string;
                        var display = key.GetValue("DisplayVersion") as string;
                        if (!string.IsNullOrEmpty(name))
                            os = name + (string.IsNullOrEmpty(display) ? "" : " " + display);
                    }
                }
            }
            catch { }

            string appVer = Application.ProductVersion.Split('+')[0];

            var screen = Screen.PrimaryScreen != null ? Screen.PrimaryScreen.Bounds : new Rectangle(0, 0, 0, 0);
            string resolution = screen.Width + " × " + screen.Height + " 触控";

            string ram = "未知";
            try
            {
                var ms = new NativeMemoryStatus();
                ms.dwLength = (uint)System.Runtime.InteropServices.Marshal.SizeOf(typeof(NativeMemoryStatus));
                if (GlobalMemoryStatusEx(ref ms))
                    ram = (ms.ullTotalPhys / 1024 / 1024 / 1024) + " GB";
            }
            catch { }

            string ip = "未连接";
            string conn = "";
            try
            {
                foreach (var nic in System.Net.NetworkInformation.NetworkInterface.GetAllNetworkInterfaces())
                {
                    if (nic.OperationalStatus != System.Net.NetworkInformation.OperationalStatus.Up ||
                        nic.NetworkInterfaceType == System.Net.NetworkInformation.NetworkInterfaceType.Loopback) continue;
                    foreach (var ipi in nic.GetIPProperties().UnicastAddresses)
                    {
                        if (ipi.Address.AddressFamily == System.Net.Sockets.AddressFamily.InterNetwork)
                        {
                            ip = ipi.Address.ToString();
                            conn = nic.NetworkInterfaceType == System.Net.NetworkInformation.NetworkInterfaceType.Wireless80211 ? "无线" : "有线";
                            break;
                        }
                    }
                    if (conn != "") break;
                }
            }
            catch { }

            string disk = "未知";
            try
            {
                var drive = new DriveInfo(System.IO.Path.GetPathRoot(Application.StartupPath));
                double usedGB = (drive.TotalSize - drive.AvailableFreeSpace) / 1024.0 / 1024 / 1024;
                double totalGB = drive.TotalSize / 1024.0 / 1024 / 1024;
                disk = "已用 " + usedGB.ToString("F1") + " GB / " + totalGB.ToString("F0") + " GB";
            }
            catch { }

            double cacheMB = 0;
            try
            {
                string baseDir = AppDomain.CurrentDomain.BaseDirectory;
                cacheMB = DirSizeMB(System.IO.Path.Combine(baseDir, "WebView2Data", "EBWebView", "Default", "Cache"))
                        + DirSizeMB(System.IO.Path.Combine(baseDir, "WebView2Data", "EBWebView", "Default", "Code Cache"));
            }
            catch { }

            string online = "";
            try { online = new System.Net.NetworkInformation.Ping().Send("223.5.5.5", 800).Status == System.Net.NetworkInformation.IPStatus.Success ? "在线" : "离线"; }
            catch { online = "离线"; }

            return new
            {
                sn = sn,
                model = "立收富 POS 收银机",
                osVersion = os,
                appVersion = appVer,
                resolution = resolution,
                ram = ram,
                ip = ip,
                connection = conn,
                online = online,
                disk = disk,
                cacheSize = cacheMB,
                shopCode = MachineCode.Get()
            };
        }
    }
}
