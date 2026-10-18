using System;
using System.Runtime.InteropServices;

namespace CashRegister
{
    /// <summary>小票机实时状态（供首页状态栏展示）</summary>
    public class PrinterStatusInfo
    {
        public string Name = "";
        public bool Found;              // 是否检测到小票机
        public bool Online;             // 是否在线可用
        public string StatusText = "未检测到";
    }

    /// <summary>
    /// 小票机状态检测：不用 WMI（免装 System.Management），直接走 winspool P/Invoke。
    /// 打印机选择复用 CashDrawer.Resolve（与出票、开钱箱同一台机器，口径一致）。
    /// 「使用脱机打印机」（WorkOffline，之前 TP586L 离线的根因）对应
    /// PRINTER_INFO_2.Attributes 的 PRINTER_ATTRIBUTE_WORK_OFFLINE(0x400) 位。
    /// </summary>
    public static class PrinterStatus
    {
        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Auto)]
        private struct PRINTER_INFO_2
        {
            public IntPtr pServerName;
            public IntPtr pPrinterName;
            public IntPtr pShareName;
            public IntPtr pPortName;
            public IntPtr pDriverName;
            public IntPtr pComment;
            public IntPtr pLocation;
            public IntPtr pDevMode;
            public IntPtr pSepFile;
            public IntPtr pPrintProcessor;
            public IntPtr pDataType;
            public IntPtr pParameters;
            public IntPtr pSecurityDescriptor;
            public uint Attributes;
            public uint Priority;
            public uint DefaultPriority;
            public uint StartTime;
            public uint UntilTime;
            public uint Status;
            public uint cJobs;
            public uint AveragePPM;
        }

        [DllImport("winspool.drv", CharSet = CharSet.Auto, SetLastError = true)]
        private static extern bool OpenPrinter(string pPrinterName, out IntPtr hPrinter, IntPtr pDefault);

        [DllImport("winspool.drv", SetLastError = true)]
        private static extern bool ClosePrinter(IntPtr hPrinter);

        [DllImport("winspool.drv", CharSet = CharSet.Auto, SetLastError = true)]
        private static extern bool GetPrinter(IntPtr hPrinter, int level, IntPtr pBuffer, int cbBuf, out int pcbNeeded);

        // PRINTER_STATUS_*
        private const uint ST_BUSY = 0x200;
        private const uint ST_ERROR = 0x2;
        private const uint ST_PAPER_JAM = 0x8;
        private const uint ST_PAPER_OUT = 0x10;
        private const uint ST_PAPER_PROBLEM = 0x40;
        private const uint ST_OFFLINE = 0x80;
        private const uint ST_NOT_AVAILABLE = 0x1000;
        private const uint ST_PROCESSING = 0x4000;
        private const uint ST_TONER_LOW = 0x20000;
        private const uint ST_USER_INTERVENTION = 0x100000;
        private const uint ST_DOOR_OPEN = 0x400000;
        // PRINTER_ATTRIBUTE_WORK_OFFLINE（勾了「使用脱机打印机」）
        private const uint ATTR_WORK_OFFLINE = 0x400;

        public static PrinterStatusInfo Query()
        {
            var info = new PrinterStatusInfo();

            // 与出票/钱箱同一台小票机：先取手工选择，再自动识别
            string name = null;
            try
            {
                var list = CashDrawer.InstalledPrinters();
                name = CashDrawer.LoadChoice() ?? CashDrawer.Resolve(list) ?? CashDrawer.AutoPick(list);
            }
            catch { }

            if (string.IsNullOrWhiteSpace(name))
            {
                info.StatusText = "未检测到小票机";
                return info;
            }
            info.Name = name;
            info.Found = true;

            if (!OpenPrinter(name, out IntPtr h, IntPtr.Zero))
            {
                info.Online = false;
                info.StatusText = "无法访问";
                return info;
            }

            try
            {
                GetPrinter(h, 2, IntPtr.Zero, 0, out int needed);
                if (needed <= 0)
                {
                    info.StatusText = "状态未知";
                    return info;
                }
                IntPtr buf = Marshal.AllocHGlobal(needed);
                try
                {
                    if (!GetPrinter(h, 2, buf, needed, out _))
                    {
                        info.StatusText = "状态未知";
                        return info;
                    }
                    var pi = (PRINTER_INFO_2)Marshal.PtrToStructure(buf, typeof(PRINTER_INFO_2));
                    uint st = pi.Status;
                    bool workOffline = (pi.Attributes & ATTR_WORK_OFFLINE) != 0;

                    bool blocked = workOffline
                        || (st & (ST_OFFLINE | ST_ERROR | ST_PAPER_OUT | ST_PAPER_JAM
                                  | ST_PAPER_PROBLEM | ST_NOT_AVAILABLE
                                  | ST_USER_INTERVENTION | ST_DOOR_OPEN)) != 0;
                    info.Online = !blocked;

                    if (workOffline) info.StatusText = "已脱机（勾选了使用脱机打印机）";
                    else if ((st & ST_OFFLINE) != 0) info.StatusText = "脱机";
                    else if ((st & (ST_PAPER_OUT | ST_PAPER_JAM | ST_PAPER_PROBLEM)) != 0) info.StatusText = "缺纸/卡纸";
                    else if ((st & ST_DOOR_OPEN) != 0) info.StatusText = "机盖未合";
                    else if ((st & (ST_ERROR | ST_NOT_AVAILABLE | ST_USER_INTERVENTION)) != 0) info.StatusText = "故障，需人工检查";
                    else if (st == 0) info.StatusText = "就绪";
                    else if ((st & (ST_BUSY | ST_PROCESSING | ST_TONER_LOW)) != 0) info.StatusText = "就绪";
                    else info.StatusText = "就绪";
                }
                finally { Marshal.FreeHGlobal(buf); }
            }
            finally
            {
                if (h != IntPtr.Zero) ClosePrinter(h);
            }
            return info;
        }
    }
}
