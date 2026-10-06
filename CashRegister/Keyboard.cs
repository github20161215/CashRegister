using System;
using System.Diagnostics;
using System.IO;
using System.Text.Json;
using System.Threading;

namespace CashRegister
{
    /// <summary>
    /// 软键盘控制：收银机通常没有物理键盘，输入框聚焦时由页面通知宿主弹出系统触摸键盘，
    /// 失焦后收回。开关：exe 目录 keyboard.json {"enabled":true}；
    /// 文件缺失或 false 时不弹出（开发机不受影响）。
    /// 优先 TabTip（Windows 触摸键盘，Win7 需 Tablet PC 组件），没有则退回 osk（屏幕键盘）。
    /// </summary>
    public static class Keyboard
    {
        private static int _shown;          // 0=未弹出 1=已弹出（避免重复启动 / 重复杀进程）
        private static bool? _enabled;      // 配置缓存（进程内读一次）

        private static bool Enabled()
        {
            if (_enabled.HasValue) return _enabled.Value;
            bool on = false;
            try
            {
                string cfg = Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "keyboard.json");
                if (File.Exists(cfg))
                {
                    var doc = JsonSerializer.Deserialize<JsonElement>(File.ReadAllText(cfg));
                    if (doc.TryGetProperty("enabled", out var e))
                    {
                        on = e.ValueKind == JsonValueKind.True
                          || (e.ValueKind == JsonValueKind.String && e.GetString() == "1");
                    }
                }
            }
            catch { /* 配置坏了按关闭处理 */ }
            _enabled = on;
            return on;
        }

        private static string FindKeyboard()
        {
            try
            {
                // Windows 触摸键盘（Win7：需已安装「Tablet PC 可选组件」）
                string tab = Path.Combine(
                    Environment.GetFolderPath(Environment.SpecialFolder.CommonProgramFiles),
                    "microsoft shared", "ink", "TabTip.exe");
                if (File.Exists(tab)) return tab;
            }
            catch { }
            try
            {
                // 屏幕键盘（所有 Windows 都有）
                string osk = Path.Combine(
                    Environment.GetFolderPath(Environment.SpecialFolder.Windows),
                    "System32", "osk.exe");
                if (File.Exists(osk)) return osk;
            }
            catch { }
            return null;
        }

        public static void Show()
        {
            if (!Enabled()) return;
            if (Interlocked.Exchange(ref _shown, 1) == 1) return;
            string path = FindKeyboard();
            if (path == null) { Interlocked.Exchange(ref _shown, 0); return; }
            try
            {
                Process.Start(new ProcessStartInfo(path) { UseShellExecute = true });
            }
            catch
            {
                Interlocked.Exchange(ref _shown, 0);
            }
        }

        public static void Hide()
        {
            if (Interlocked.Exchange(ref _shown, 0) == 0) return;
            foreach (var name in new[] { "TabTip", "osk" })
            {
                try
                {
                    foreach (var p in Process.GetProcessesByName(name))
                    {
                        try { p.Kill(); } catch { }
                        p.Dispose();
                    }
                }
                catch { }
            }
        }
    }
}
