using System;
using System.Collections.Generic;
using System.Drawing.Printing;
using System.IO;
using System.Linq;
using System.Runtime.InteropServices;
using System.Text.Json;
using System.Windows.Forms;

namespace CashRegister
{
    /// <summary>
    /// 钱箱控制 —— 钱箱挂在小票机（热敏票据打印机）的 RJ11 口上，
    /// 靠向打印机发送 ESC/POS 开箱指令触发，不需要单独的驱动。
    ///
    /// 打开链路：
    ///   本模块 → Windows 打印后台(spooler) 以 RAW 方式把指令字节直接送进打印机
    ///          → 打印机通过 RJ11 输出开箱脉冲 → 钱箱弹开
    ///
    /// 前置条件：小票机必须已装好驱动、出现在系统的「打印机和扫描仪」列表里。
    ///          没有驱动时，设备虽然插着 USB，但没有任何打印通道可以下发指令。
    /// </summary>
    internal static class CashDrawer
    {
        // ESC p m t1 t2（m=0 → 钱箱接在打印机的 2 号引脚）：绝大多数小票机的标准开箱指令
        private static readonly byte[] CmdEscP = { 0x1B, 0x70, 0x00, 0x19, 0xFA };
        // DLE DC4 n m t：部分机型（个别汉印 / 佳博固件）只认这一条
        private static readonly byte[] CmdDleDc4 = { 0x10, 0x14, 0x01, 0x00, 0x05 };

        // 小票机常见关键词（强匹配：命中即认定是小票机）
        private static readonly string[] StrongKeywords =
        {
            "pos", "receipt", "thermal", "热敏", "小票", "票据", "收据",
            "hprt", "汉印", "gprinter", "佳博", "xprinter", "芯烨", "epson", "tm-", "snbc"
        };

        // 弱匹配（型号里的常见数字，排在强匹配之后判断）
        private static readonly string[] WeakKeywords = { "58", "80", "xp-" };

        // 虚拟打印机：开不了钱箱，自动挑选时要排除
        private static readonly string[] VirtualKeywords =
        {
            "fax", "print to pdf", "xps", "onenote", "pdf", "虚拟", "microsoft print", "adobe"
        };

        private sealed class CashDrawerSettings
        {
            public string Printer { get; set; } = string.Empty;
        }

        private static string SettingsFile =>
            Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "cashdrawer.json");

        // ===================== 打印机发现与选择 =====================

        /// <summary>系统里已安装的打印机名</summary>
        public static List<string> InstalledPrinters()
        {
            var list = new List<string>();
            try
            {
                foreach (string name in PrinterSettings.InstalledPrinters) list.Add(name);
            }
            catch { /* 拿不到就当没有 */ }
            return list;
        }

        /// <summary>是否是虚拟打印机（Print to PDF / XPS / Fax / OneNote 等）</summary>
        public static bool IsVirtual(string name)
        {
            string n = (name ?? string.Empty).ToLowerInvariant();
            return VirtualKeywords.Any(k => n.Contains(k));
        }

        /// <summary>自动挑选：优先小票机关键词，其次非虚拟的系统默认打印机；找不到返回 null</summary>
        public static string? AutoPick(List<string> printers)
        {
            var real = printers.Where(p => !IsVirtual(p)).ToList();
            if (real.Count == 0) return null;

            foreach (string kw in StrongKeywords)
            {
                var hit = real.FirstOrDefault(p => p.ToLowerInvariant().Contains(kw));
                if (hit != null) return hit;
            }
            foreach (string kw in WeakKeywords)
            {
                var hit = real.FirstOrDefault(p => p.ToLowerInvariant().Contains(kw));
                if (hit != null) return hit;
            }
            try
            {
                string def = new PrinterSettings().PrinterName;
                if (!string.IsNullOrWhiteSpace(def) && printers.Contains(def) && !IsVirtual(def))
                    return def;
            }
            catch { /* 忽略 */ }
            return null;
        }

        /// <summary>本次要用的钱箱打印机：已保存的配置优先，否则自动挑</summary>
        public static string? Resolve(List<string> printers)
        {
            string? saved = LoadChoice();
            if (!string.IsNullOrWhiteSpace(saved) && printers.Contains(saved!)) return saved;
            return AutoPick(printers);
        }

        public static string? LoadChoice()
        {
            try
            {
                if (!File.Exists(SettingsFile)) return null;
                var s = JsonSerializer.Deserialize<CashDrawerSettings>(File.ReadAllText(SettingsFile));
                return string.IsNullOrWhiteSpace(s?.Printer) ? null : s!.Printer;
            }
            catch { return null; }
        }

        public static void SaveChoice(string printer)
        {
            try
            {
                File.WriteAllText(SettingsFile,
                    JsonSerializer.Serialize(new CashDrawerSettings { Printer = printer }));
            }
            catch { /* 写不进去不影响本次开箱 */ }
        }

        /// <summary>清除指定，恢复「自动挑选小票机」</summary>
        public static void ClearChoice()
        {
            try
            {
                if (File.Exists(SettingsFile)) File.Delete(SettingsFile);
            }
            catch { /* 删不掉就保持原样，不影响本次开箱 */ }
        }

        /// <summary>让收银员指定钱箱接在哪台打印机上（小票机型号不一时用得上）</summary>
        public static string? PromptSelect(IWin32Window owner, List<string> printers, string? current)
        {
            using var f = new Form
            {
                Text = "选择钱箱连接的小票打印机",
                Size = new System.Drawing.Size(460, 210),
                StartPosition = FormStartPosition.CenterParent,
                FormBorderStyle = FormBorderStyle.FixedDialog,
                MaximizeBox = false,
                MinimizeBox = false,
                ShowInTaskbar = false
            };

            bool anyReceipt = printers.Any(p => !IsVirtual(p));

            var lbl = new Label
            {
                Left = 18,
                Top = 14,
                Width = 410,
                Height = 40,
                Text = anyReceipt
                    ? "钱箱通过小票机的 RJ11 口连接，请选择用于开钱箱的打印机："
                    : "未检测到小票打印机（POS / 热敏收据机）。\n请先安装小票机驱动并添加到系统打印机，否则钱箱无法打开。"
            };

            var cb = new ComboBox
            {
                Left = 18,
                Top = 62,
                Width = 410,
                DropDownStyle = ComboBoxStyle.DropDownList
            };
            foreach (string p in printers)
                cb.Items.Add(IsVirtual(p) ? p + "（虚拟设备，开不了钱箱）" : p);
            if (!string.IsNullOrWhiteSpace(current))
            {
                int idx = printers.FindIndex(p => p == current);
                if (idx >= 0) cb.SelectedIndex = idx;
            }
            if (cb.SelectedIndex < 0 && cb.Items.Count > 0) cb.SelectedIndex = 0;

            var ok = new Button
            {
                Text = "确定并开钱箱",
                Left = 250,
                Top = 106,
                Width = 178,
                Height = 34,
                DialogResult = DialogResult.OK
            };
            var cancel = new Button
            {
                Text = "取消",
                Left = 150,
                Top = 106,
                Width = 90,
                Height = 34,
                DialogResult = DialogResult.Cancel
            };

            f.Controls.AddRange(new Control[] { lbl, cb, ok, cancel });
            f.AcceptButton = ok;
            f.CancelButton = cancel;

            if (f.ShowDialog(owner) != DialogResult.OK) return null;
            int sel = cb.SelectedIndex;
            return (sel >= 0 && sel < printers.Count) ? printers[sel] : null;
        }

        // ===================== 打开钱箱 =====================

        /// <summary>向指定打印机发送开钱箱指令。spooler 收下数据即算成功（硬件是单向的，收不到回执）</summary>
        public static void Open(string printerName)
        {
            if (RawWrite(printerName, CmdEscP)) return;      // 标准指令
            if (RawWrite(printerName, CmdDleDc4)) return;    // 兼容机型
            throw new InvalidOperationException("向打印机发送开箱指令失败，请确认打印机在线且名称正确");
        }

        /// <summary>把原始字节以 RAW 方式写进打印机队列</summary>
        private static bool RawWrite(string printerName, byte[] data)
        {
            IntPtr hPrinter = IntPtr.Zero;
            if (!OpenPrinter(printerName.Normalize(), out hPrinter, IntPtr.Zero)) return false;
            try
            {
                var di = new DocInfoA
                {
                    pDocName = "OpenCashDrawer",
                    pOutputFile = null,
                    pDataType = "RAW"
                };
                if (!StartDocPrinter(hPrinter, 1, ref di)) return false;
                try
                {
                    if (!StartPagePrinter(hPrinter)) return false;
                    IntPtr p = Marshal.AllocCoTaskMem(data.Length);
                    try
                    {
                        Marshal.Copy(data, 0, p, data.Length);
                        return WritePrinter(hPrinter, p, data.Length, out _);
                    }
                    finally { Marshal.FreeCoTaskMem(p); }
                }
                finally
                {
                    EndPagePrinter(hPrinter);
                    EndDocPrinter(hPrinter);
                }
            }
            finally { ClosePrinter(hPrinter); }
        }

        // ===================== winspool.drv =====================

        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Ansi)]
        private struct DocInfoA
        {
            [MarshalAs(UnmanagedType.LPStr)] public string pDocName;
            [MarshalAs(UnmanagedType.LPStr)] public string? pOutputFile;
            [MarshalAs(UnmanagedType.LPStr)] public string pDataType;
        }

        [DllImport("winspool.drv", EntryPoint = "OpenPrinterA", SetLastError = true, CharSet = CharSet.Ansi)]
        private static extern bool OpenPrinter(string szPrinter, out IntPtr hPrinter, IntPtr pd);

        [DllImport("winspool.drv", EntryPoint = "ClosePrinter", SetLastError = true)]
        private static extern bool ClosePrinter(IntPtr hPrinter);

        [DllImport("winspool.drv", EntryPoint = "StartDocPrinterA", SetLastError = true, CharSet = CharSet.Ansi)]
        private static extern bool StartDocPrinter(IntPtr hPrinter, int level, ref DocInfoA di);

        [DllImport("winspool.drv", EntryPoint = "EndDocPrinter", SetLastError = true)]
        private static extern bool EndDocPrinter(IntPtr hPrinter);

        [DllImport("winspool.drv", EntryPoint = "StartPagePrinter", SetLastError = true)]
        private static extern bool StartPagePrinter(IntPtr hPrinter);

        [DllImport("winspool.drv", EntryPoint = "EndPagePrinter", SetLastError = true)]
        private static extern bool EndPagePrinter(IntPtr hPrinter);

        [DllImport("winspool.drv", EntryPoint = "WritePrinter", SetLastError = true)]
        private static extern bool WritePrinter(IntPtr hPrinter, IntPtr pBytes, int dwCount, out int dwWritten);
    }
}
