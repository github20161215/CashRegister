using System;
using System.IO;
using System.IO.Ports;
using System.Linq;
using System.Text.Json;

namespace CashRegister
{
    /// <summary>
    /// 顾客显示屏（收银机背面朝客的 8 位 LED 数码客显）驱动。
    ///
    /// 这类屏不是第二块显示器，而是走串口（RS-232 / USB 转串口）的独立设备：
    ///   - 主机侧出现一个 COM 口（设备管理器 → 端口 COM 和 LPT）
    ///   - 指令集普遍兼容 PD-800 / ESC-POS 客显协议：
    ///       0x0C                      清屏
    ///       ESC Q A &lt;data&gt; CR        写第一行（金额行）
    ///       ESC Q B &lt;data&gt; CR        写第二行（找零/提示行）
    ///   - 少数老屏只认纯文本：0x0C 清屏后直接写 ASCII 字符
    ///
    /// 配置保存在 exe 目录 customerdisplay.json（与 cashdrawer.json 同一套模式），
    /// 字段：enabled / port / baud / protocol(escpos|plain)。
    /// 端口打开失败只记日志、不影响收银流程。
    /// </summary>
    internal static class CustomerDisplay
    {
        public sealed class Config
        {
            public bool Enabled { get; set; } = true;
            public string Port { get; set; } = "COM1";
            public int Baud { get; set; } = 2400;
            public string Protocol { get; set; } = "escpos";   // escpos | plain
        }

        private static string SettingsFile =>
            Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "customerdisplay.json");

        private static readonly JsonSerializerOptions JsonOpt = new() { PropertyNameCaseInsensitive = true };

        // ===================== 配置 =====================

        public static Config Load()
        {
            try
            {
                if (File.Exists(SettingsFile))
                {
                    var c = JsonSerializer.Deserialize<Config>(File.ReadAllText(SettingsFile), JsonOpt);
                    if (c != null) return c;
                }
            }
            catch { /* 损坏就用默认 */ }
            return new Config();
        }

        public static void Save(Config c)
        {
            File.WriteAllText(SettingsFile, JsonSerializer.Serialize(c,
                new JsonSerializerOptions { WriteIndented = true }));
        }

        /// <summary>本机可用串口（USB 转串口也在此枚举）</summary>
        public static string[] AvailablePorts()
        {
            try { return SerialPort.GetPortNames().OrderBy(p => p).ToArray(); }
            catch { return Array.Empty<string>(); }
        }

        // ===================== 显示 =====================

        /// <summary>显示两行内容（超长自动截断，只取 ASCII 可见字符）</summary>
        public static void Show(string line1, string line2)
        {
            var cfg = Load();
            if (!cfg.Enabled || string.IsNullOrWhiteSpace(cfg.Port)) return;
            Write(cfg, BuildEscPos(line1, line2, cfg));
        }

        /// <summary>清屏</summary>
        public static void Clear()
        {
            var cfg = Load();
            if (!cfg.Enabled || string.IsNullOrWhiteSpace(cfg.Port)) return;
            Write(cfg, new byte[] { 0x0C });
        }

        /// <summary>
        /// 测试：向配置的端口下发「全 8 + 金额」测试画面。
        /// 成功返回 null，失败返回错误说明（供页面 toast）。
        /// </summary>
        public static string? Test()
        {
            var cfg = Load();
            if (string.IsNullOrWhiteSpace(cfg.Port)) return "未配置串口号，请先在下方选择 COM 口并保存";
            var ports = AvailablePorts();
            if (!ports.Contains(cfg.Port))
                return $"串口 {cfg.Port} 不存在（本机检测到：{(ports.Length > 0 ? string.Join(", ", ports) : "无")}）";
            try
            {
                Write(cfg, BuildEscPos("88888888", "8888.88", cfg));
                return null;
            }
            catch (Exception ex)
            {
                return "下发失败：" + ex.Message;
            }
        }

        // ===================== 指令组装与下发 =====================

        private static byte[] BuildEscPos(string line1, string line2, Config cfg)
        {
            // 客显常用宽度 8~12 字符，统一右对齐到 10 位，数码管只认 ASCII
            using var ms = new MemoryStream();
            ms.WriteByte(0x0C);                                     // 清屏
            if (cfg.Protocol == "plain")
            {
                byte[] Ascii(string s) => System.Text.Encoding.ASCII.GetBytes(Clean(s, 10));
                ms.Write(Ascii(line1)); ms.WriteByte(0x0D);
                ms.Write(Ascii(line2)); ms.WriteByte(0x0D);
            }
            else
            {
                void Line(byte slot, string s)
                {
                    ms.Write(new byte[] { 0x1B, 0x51, slot });       // ESC Q A / ESC Q B
                    ms.Write(System.Text.Encoding.ASCII.GetBytes(Clean(s, 10)));
                    ms.WriteByte(0x0D);                              // CR
                }
                Line(0x41, line1);
                Line(0x42, line2);
            }
            return ms.ToArray();
        }

        /// <summary>去掉非 ASCII 字符并右对齐（数码管显示中文会乱码，金额用数字最稳）</summary>
        private static string Clean(string s, int width)
        {
            if (string.IsNullOrEmpty(s)) s = "";
            var sb = new System.Text.StringBuilder();
            foreach (char c in s)
                if (c >= 0x20 && c <= 0x7E) sb.Append(c);
            string t = sb.ToString();
            return t.Length > width ? t[^width..] : t.PadLeft(width);
        }

        private static void Write(Config cfg, byte[] data)
        {
            using var port = new SerialPort(cfg.Port, cfg.Baud, Parity.None, 8, StopBits.One);
            port.Open();
            port.Write(data, 0, data.Length);
            // 给便宜的单片机一点消化时间，避免立即关口丢字节
            System.Threading.Thread.Sleep(50);
        }
    }
}
