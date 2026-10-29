using System;
using System.Diagnostics;
using System.IO;
using System.Net.Http;
using System.Security.Cryptography;
using System.Text.Json;
using System.Threading.Tasks;

namespace CashRegister
{
    /// <summary>
    /// 收银端自动升级：查清单 → 下载增量补丁 → 校验 → 交给同目录 upgrade.ps1 完成「停程序/备份/覆盖/重启」。
    ///
    /// 清单地址：{后端基址}/uploads/download/update.json，结构：
    /// {
    ///   "latest": "2026.10.21.3",
    ///   "releasedAt": "2026-10-21 11:30",
    ///   "notes": ["..."],
    ///   "variants": [
    ///     { "base": "2026.10.20.2", "packages": { "win10": {"url":"x.zip","size":123,"md5":"..."}, "win7": {...} } }
    ///   ]
    /// }
    /// 只做「基线完全匹配」的补丁，跨版本一律提示用完整安装包，避免覆盖出半新半旧。
    /// </summary>
    public static class UpdateService
    {
        /// <summary>当前安装版本（upgrade.ps1 每次升级后写入 version.txt）</summary>
        public static string CurrentVersion
        {
            get
            {
                try
                {
                    var p = Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "version.txt");
                    if (File.Exists(p))
                    {
                        var v = File.ReadAllText(p).Trim();
                        if (v.Length > 0) return v;
                    }
                }
                catch { }
                try { return System.Windows.Forms.Application.ProductVersion.Split('+')[0]; }
                catch { return "0.0.0"; }
            }
        }

        /// <summary>发布平台标识：net8 包给 Win10，net6 包给 Win7</summary>
        public static string Platform
        {
            get
            {
#if NET8_0
                return "win10";
#else
                return "win7";
#endif
            }
        }

        public sealed class UpdateCheckResult
        {
            public bool Ok { get; set; }
            public string Message { get; set; } = "";
            public string Current { get; set; } = "";
            public string Latest { get; set; } = "";
            public bool HasUpdate { get; set; }
            public bool CanApply { get; set; }
            public string BlockReason { get; set; } = "";
            public string[] Notes { get; set; } = Array.Empty<string>();
            public string ReleasedAt { get; set; } = "";
            public string Url { get; set; } = "";
            public long Size { get; set; }
            public string Md5 { get; set; } = "";
        }

        /// <summary>版本号比较：YYYY.MM.DD.N 逐段数字比大小，非数字段按字符串比</summary>
        public static int CompareVersion(string a, string b)
        {
            var pa = (a ?? "").Trim().Split('.');
            var pb = (b ?? "").Trim().Split('.');
            int n = Math.Max(pa.Length, pb.Length);
            for (int i = 0; i < n; i++)
            {
                string sa = i < pa.Length ? pa[i] : "0";
                string sb = i < pb.Length ? pb[i] : "0";
                bool na = int.TryParse(sa, out int va);
                bool nb = int.TryParse(sb, out int vb);
                int c = (na && nb) ? va.CompareTo(vb) : string.CompareOrdinal(sa, sb);
                if (c != 0) return c > 0 ? 1 : -1;
            }
            return 0;
        }

        /// <summary>拉取清单并判断本机能否直接升级（网络异常只返回 Ok=false，不抛）</summary>
        public static async Task<UpdateCheckResult> CheckAsync(string serverBase, int timeoutSeconds = 8)
        {
            var r = new UpdateCheckResult { Current = CurrentVersion };
            if (string.IsNullOrWhiteSpace(serverBase))
            {
                r.Message = "未配置后端地址，无法检查更新";
                return r;
            }
            string url = serverBase.TrimEnd('/') + "/uploads/download/update.json?t=" + DateTime.Now.Ticks;
            try
            {
                using var http = new HttpClient { Timeout = TimeSpan.FromSeconds(timeoutSeconds) };
                http.DefaultRequestHeaders.Add("X-Machine-Code", MachineCode.Get());
                string json = await http.GetStringAsync(url);
                using var doc = JsonDocument.Parse(json);
                var root = doc.RootElement;

                r.Latest = (root.TryGetProperty("latest", out var lv) ? lv.GetString() : "") ?? "";
                r.ReleasedAt = (root.TryGetProperty("releasedAt", out var rt) ? rt.GetString() : "") ?? "";
                if (root.TryGetProperty("notes", out var notes) && notes.ValueKind == JsonValueKind.Array)
                {
                    var list = new System.Collections.Generic.List<string>();
                    foreach (var n in notes.EnumerateArray())
                    {
                        var s = n.GetString();
                        if (!string.IsNullOrWhiteSpace(s)) list.Add(s!);
                    }
                    r.Notes = list.ToArray();
                }
                if (r.Latest.Length == 0)
                {
                    r.Message = "更新清单格式不正确";
                    return r;
                }

                r.HasUpdate = CompareVersion(r.Latest, r.Current) > 0;
                r.Ok = true;
                if (!r.HasUpdate)
                {
                    r.Message = "已是最新版本";
                    return r;
                }

                // 找基线完全等于本机版本的补丁；找不到就不允许自动装
                if (root.TryGetProperty("variants", out var variants) && variants.ValueKind == JsonValueKind.Array)
                {
                    foreach (var v in variants.EnumerateArray())
                    {
                        string baseVer = (v.TryGetProperty("base", out var bv) ? bv.GetString() : "") ?? "";
                        if (CompareVersion(baseVer, r.Current) != 0) continue;
                        if (!v.TryGetProperty("packages", out var pkgs)) continue;
                        if (!pkgs.TryGetProperty(Platform, out var pkg)) continue;
                        r.Url = (pkg.TryGetProperty("url", out var u) ? u.GetString() : "") ?? "";
                        r.Size = pkg.TryGetProperty("size", out var sz) && sz.TryGetInt64(out long size) ? size : 0;
                        r.Md5 = ((pkg.TryGetProperty("md5", out var m) ? m.GetString() : "") ?? "").ToLowerInvariant();
                        if (r.Url.Length > 0)
                        {
                            if (!r.Url.StartsWith("http", StringComparison.OrdinalIgnoreCase))
                                r.Url = serverBase.TrimEnd('/') + "/uploads/download/" + r.Url.TrimStart('/');
                            r.CanApply = true;
                        }
                        break;
                    }
                }
                if (!r.CanApply)
                {
                    r.BlockReason = $"本机版本 {r.Current} 没有对应的增量包，请下载完整安装包升级（或联系客服）";
                }
                return r;
            }
            catch (Exception ex)
            {
                r.Message = "检查更新失败：" + ex.Message;
                return r;
            }
        }

        /// <summary>下载升级包到临时目录，progress 回调 (已下载, 总大小)</summary>
        public static async Task<string> DownloadAsync(string url, long expectSize, IProgress<(long got, long total)> progress)
        {
            string dir = Path.Combine(Path.GetTempPath(), "CashRegisterUpdate");
            Directory.CreateDirectory(dir);
            string ext = Path.GetExtension(new Uri(url).AbsolutePath);
            if (string.IsNullOrEmpty(ext)) ext = ".zip";
            string file = Path.Combine(dir, "update" + ext);
            try { if (File.Exists(file)) File.Delete(file); } catch { }

            using var http = new HttpClient { Timeout = TimeSpan.FromMinutes(10) };
            using var resp = await http.GetAsync(url, HttpCompletionOption.ResponseHeadersRead);
            resp.EnsureSuccessStatusCode();
            long total = resp.Content.Headers.ContentLength ?? expectSize;
            await using (var src = await resp.Content.ReadAsStreamAsync())
            await using (var dst = new FileStream(file, FileMode.Create, FileAccess.Write, FileShare.None))
            {
                var buf = new byte[81920];
                long got = 0;
                int n;
                while ((n = await src.ReadAsync(buf, 0, buf.Length)) > 0)
                {
                    await dst.WriteAsync(buf, 0, n);
                    got += n;
                    progress?.Report((got, total));
                }
            }
            return file;
        }

        public static string Md5OfFile(string path)
        {
            using var fs = File.OpenRead(path);
            using var md5 = MD5.Create();
            return Convert.ToHexString(md5.ComputeHash(fs)).ToLowerInvariant();
        }

        /// <summary>
        /// 交给安装目录的 upgrade.ps1 执行（它会关程序、备份 server.json、覆盖、重启）。
        /// 调用后本进程应尽快退出，否则脚本会强杀。
        /// </summary>
        public static void StartInstaller(string zipPath, bool force)
        {
            string dir = AppDomain.CurrentDomain.BaseDirectory.TrimEnd('\\');
            string ps1 = Path.Combine(dir, "upgrade.ps1");
            if (!File.Exists(ps1))
                throw new FileNotFoundException("安装目录里没有 upgrade.ps1，无法自动升级，请用完整安装包覆盖升级。");

            string logDir = Path.Combine(
                Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
                "CashRegister",
                "Logs");
            Directory.CreateDirectory(logDir);
            string logPath = Path.Combine(logDir, "upgrade-last.log");

            var psi = new ProcessStartInfo
            {
                FileName = "powershell.exe",
                UseShellExecute = true,
                WindowStyle = ProcessWindowStyle.Hidden,
                WorkingDirectory = dir
            };
            psi.ArgumentList.Add("-NoProfile");
            psi.ArgumentList.Add("-ExecutionPolicy");
            psi.ArgumentList.Add("Bypass");
            psi.ArgumentList.Add("-File");
            psi.ArgumentList.Add(ps1);
            psi.ArgumentList.Add("-ZipPath");
            psi.ArgumentList.Add(zipPath);
            psi.ArgumentList.Add("-InstallDir");
            psi.ArgumentList.Add(dir);
            psi.ArgumentList.Add("-LogPath");
            psi.ArgumentList.Add(logPath);
            psi.ArgumentList.Add("-OriginalPid");
            psi.ArgumentList.Add(Environment.ProcessId.ToString());
            psi.ArgumentList.Add("-Silent");
            if (force) psi.ArgumentList.Add("-Force");
            Process.Start(psi);
        }
    }
}
