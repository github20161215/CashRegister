using System;
using System.Collections.Generic;
using System.Linq;
using System.Runtime.InteropServices;
using System.Text;

namespace CashRegister
{
    /// <summary>
    /// 打印机管理 —— 把「本机系统打印机」和「数据库里登记的设备」合成一份真实列表。
    ///
    /// 数据来源（都是真实数据，没有任何模拟）：
    ///   1) 本机：winspool EnumPrinters(level 2) 枚举系统打印机，读实时队列状态（脱机/缺纸/卡纸）
    ///   2) 数据库：tbl_printers 里本店登记的「网口 / 蓝牙」设备（这些设备操作系统不一定有驱动）
    ///   USB 设备优先以「本机」为准：数据库记录的 local_name 指向系统打印机名，两边合并成一条。
    ///
    /// 状态判定规则：
    ///   本机 → 队列状态位；网口 → 由服务端做 TCP 连通性探测后回写（见后端 actionPrinterDetect）
    /// </summary>
    internal static class PrinterManager
    {
        // ===================== 本机打印机枚举 =====================

        /// <summary>系统 PDF / XPS / Fax / OneNote 等虚拟设备，开不了钱箱也打不了小票</summary>
        private static readonly string[] VirtualKeywords =
        {
            "fax", "print to pdf", "xps", "onenote", "pdf", "虚拟", "microsoft print", "adobe"
        };

        // PRINTER_INFO_2.Attributes
        private const uint ATTR_DEFAULT = 0x00000004;
        private const uint ATTR_NETWORK = 0x00000010;
        private const uint ATTR_LOCAL = 0x00000040;
        private const uint ATTR_WORK_OFFLINE = 0x00000400;

        // PRINTER_INFO_2.Status 位
        private const uint ST_ERROR = 0x00000002;
        private const uint ST_PAPER_OUT = 0x00000010;
        private const uint ST_PAPER_PROBLEM = 0x00000040;
        private const uint ST_OFFLINE = 0x00000080;
        private const uint ST_NOT_AVAILABLE = 0x00001000;
        private const uint ST_NO_TONER = 0x00040000;
        private const uint ST_USER_INTERVENTION = 0x00100000;
        private const uint ST_DOOR_OPEN = 0x00400000;

        [StructLayout(LayoutKind.Sequential)]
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
            public IntPtr pDatatype;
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

        private const int PRINTER_ENUM_LOCAL = 0x00000002;
        private const int PRINTER_ENUM_CONNECTIONS = 0x00000004;

        [DllImport("winspool.drv", EntryPoint = "EnumPrintersW", SetLastError = true, CharSet = CharSet.Unicode)]
        private static extern bool EnumPrinters(int flags, string? name, int level, IntPtr pPrinterEnum,
            int cbBuf, out int pcbNeeded, out int pcReturned);

        /// <summary>枚举本机所有打印机（含实时状态）</summary>
        public static List<PrinterDto> ListPcPrinters()
        {
            var list = new List<PrinterDto>();
            IntPtr buf = IntPtr.Zero;
            try
            {
                int needed, returned;
                EnumPrinters(PRINTER_ENUM_LOCAL | PRINTER_ENUM_CONNECTIONS, null, 2, IntPtr.Zero, 0,
                    out needed, out returned);
                if (needed <= 0) return list;

                buf = Marshal.AllocHGlobal(needed);
                if (!EnumPrinters(PRINTER_ENUM_LOCAL | PRINTER_ENUM_CONNECTIONS, null, 2, buf, needed,
                        out needed, out returned))
                {
                    return list;
                }

                int stride = Marshal.SizeOf<PRINTER_INFO_2>();
                for (int i = 0; i < returned; i++)
                {
                    var info = Marshal.PtrToStructure<PRINTER_INFO_2>(buf + i * stride);
                    string name = Str(info.pPrinterName);
                    if (string.IsNullOrWhiteSpace(name)) continue;

                    string port = Str(info.pPortName);
                    string driver = Str(info.pDriverName);
                    bool virtualDev = VirtualKeywords.Any(k => name.ToLowerInvariant().Contains(k));
                    bool network = (info.Attributes & ATTR_NETWORK) != 0
                                   || (!string.IsNullOrWhiteSpace(port) && LooksLikeIp(port));

                    var (status, detail) = JudgeStatus(info.Status, info.Attributes);

                    list.Add(new PrinterDto
                    {
                        Key = "pc:" + name,
                        Source = "pc",
                        Id = 0,
                        Name = name,
                        PcName = name,
                        Type = virtualDev ? "虚拟设备" : (LooksLikeReceipt(name, driver) ? "小票机" : "其他"),
                        Connection = network ? "网口" : "USB",
                        Address = network ? NormalizeNetPort(port) : "",
                        LocalName = name,
                        PaperSpec = "",
                        Extra = driver,
                        Status = status,
                        StatusDetail = detail,
                        IsDefault = (info.Attributes & ATTR_DEFAULT) != 0,
                        Enabled = true,
                        Bound = false,
                        IsVirtual = virtualDev,
                        PortName = port,
                        JobCount = (int)info.cJobs,
                    });
                }
            }
            catch
            {
                // 拿不到就返回空列表，页面会提示
            }
            finally
            {
                if (buf != IntPtr.Zero) Marshal.FreeHGlobal(buf);
            }
            return list;
        }

        private static string Str(IntPtr p) => p == IntPtr.Zero ? string.Empty : Marshal.PtrToStringUni(p) ?? string.Empty;

        private static bool LooksLikeIp(string s)
        {
            var parts = s.Split('.');
            return parts.Length == 4 && parts.All(p => int.TryParse(p, out var n) && n >= 0 && n <= 255);
        }

        /// <summary>把裸 IP 端口补成 IP:9100，便于与数据库记录比对</summary>
        private static string NormalizeNetPort(string port)
        {
            if (string.IsNullOrWhiteSpace(port)) return "";
            return port.Contains(':') ? port : port + ":9100";
        }

        /// <summary>名称/驱动名像小票机（POS / 热敏 / 汉印 / 芯烨…）</summary>
        private static bool LooksLikeReceipt(string name, string driver)
        {
            string s = (name + " " + driver).ToLowerInvariant();
            string[] kw = { "pos", "receipt", "thermal", "热敏", "小票", "票据", "收据",
                            "hprt", "汉印", "tp5", "gprinter", "佳博", "xprinter", "芯烨", "epson", "tm-" };
            return kw.Any(k => s.Contains(k));
        }

        /// <summary>队列状态位 → (在线/离线/异常, 说明)</summary>
        private static (string status, string detail) JudgeStatus(uint st, uint attrs)
        {
            if ((attrs & ATTR_WORK_OFFLINE) != 0) return ("离线", "已设为脱机使用");
            if ((st & ST_OFFLINE) != 0) return ("离线", "设备脱机");
            if ((st & ST_NOT_AVAILABLE) != 0) return ("离线", "设备不可用");
            if ((st & ST_DOOR_OPEN) != 0) return ("异常", "机盖未合上");
            if ((st & ST_NO_TONER) != 0) return ("异常", "耗材用尽");
            if ((st & ST_PAPER_OUT) != 0) return ("异常", "缺纸");
            if ((st & ST_PAPER_PROBLEM) != 0) return ("异常", "走纸异常");
            if ((st & (ST_ERROR | ST_USER_INTERVENTION)) != 0) return ("异常", "设备报错，需人工处理");
            return ("在线", "");
        }

        // ===================== 合并 =====================

        /// <summary>
        /// 把数据库记录和本机打印机合并成一份列表。
        /// 规则：数据库记录若 local_name 指向本机某台打印机 → 合并为一条（本机状态优先，
        /// 名称/类型/默认等信息用数据库里的业务配置）；其余本机打印机单列（bound=false）。
        /// </summary>
        public static List<PrinterDto> Merge(List<PrinterDto> dbList, List<PrinterDto> pcList)
        {
            var result = new List<PrinterDto>();
            var usedPc = new HashSet<string>(StringComparer.OrdinalIgnoreCase);

            foreach (var db in dbList)
            {
                db.Source = "db";
                db.Key = "db:" + db.Id;
                db.Bound = true;

                var pc = FindPc(pcList, db);
                if (pc != null)
                {
                    usedPc.Add(pc.Name);
                    db.PcName = pc.Name;
                    db.PortName = pc.PortName;
                    db.JobCount = pc.JobCount;
                    db.IsVirtual = pc.IsVirtual;
                    if (db.Enabled)
                    {
                        // 本机设备的真实状态以系统队列为准
                        db.Status = pc.Status;
                        db.StatusDetail = pc.StatusDetail;
                        if (pc.Status == "在线") db.OfflineMinutes = 0;
                    }
                    if (string.IsNullOrWhiteSpace(db.PaperSpec)) db.PaperSpec = pc.PaperSpec;
                    if (pc.IsDefault && !db.IsDefault) { /* 系统默认不影响业务默认 */ }
                }
                else if (db.Enabled && string.IsNullOrWhiteSpace(db.LastCheckAt))
                {
                    db.Status = "未知";
                    db.StatusDetail = "尚未检测";
                }
                result.Add(db);
            }

            // 未接入业务的本机打印机也列出来，供「添加为设备」
            foreach (var pc in pcList)
            {
                if (usedPc.Contains(pc.Name)) continue;
                result.Add(pc);
            }

            // 排序：异常/离线/停用优先 → 默认 → 其他
            return result
                .OrderByDescending(p => Order(p))
                .ThenBy(p => p.Name, StringComparer.CurrentCulture)
                .ToList();
        }

        private static int Order(PrinterDto p)
        {
            if (!p.Enabled) return 4;
            return p.Status switch
            {
                "异常" => 3,
                "离线" => 2,
                "未知" => 1,
                _ => 0
            };
        }

        private static PrinterDto? FindPc(List<PrinterDto> pcList, PrinterDto db)
        {
            if (!string.IsNullOrWhiteSpace(db.LocalName))
            {
                var hit = pcList.FirstOrDefault(p =>
                    string.Equals(p.Name, db.LocalName, StringComparison.OrdinalIgnoreCase));
                if (hit != null) return hit;
            }
            // 网口设备：按 IP 端口匹配（系统里也可能装了同台网络打印机）
            if (!string.IsNullOrWhiteSpace(db.Address))
            {
                string addr = db.Address.Contains(':') ? db.Address : db.Address + ":9100";
                string ip = addr.Split(':')[0];
                var hit = pcList.FirstOrDefault(p =>
                    p.Connection == "网口" && p.Address.StartsWith(ip, StringComparison.OrdinalIgnoreCase));
                if (hit != null) return hit;
            }
            return null;
        }
    }
}
