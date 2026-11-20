using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Net;
using System.Net.Sockets;
using System.Resources;
using System.Text;
using System.Text.Json;
using System.Text.RegularExpressions;
using System.Threading;
using System.Threading.Tasks;
using System.Windows.Forms;

namespace CashRegister
{
    /// <summary>
    /// WP-08 载荷 / 台账 / 打印代理真实行为测试。
    ///
    /// 覆盖（C44-01~C44-03、C44-07）：
    ///   ① receipt_json camelCase 反序列化断言真实值非默认；
    ///   ② local 载荷禁止 base64 解码；net 载荷 base64 往返；渲染路径真实执行；
    ///   ③ 台账 intent→done 原子落盘与失败语义；
    ///   ④ 台账 fail-closed（损坏 JSON / 不可读 / 空文件），C44-01；
    ///   ⑤ 零字节确定失败 → 台账 retry → 下次可真正重打，C44-02；
    ///   ⑥ 不可重试错误码（版本/格式/无打印机）零字节直落 failed，C44-03；
    ///   ⑦ **PrintAgent 真集成**：注入假传输/假 API/真台账，验证执行顺序、
    ///      失败后台账、ack 丢失对账、intent 上报失败不阻断，C44-07。
    ///
    /// 退出码 0 = 全部通过。
    /// </summary>
    internal static class Program
    {
        private static int _pass;
        private static int _fail;

        private static void Check(string name, bool ok, string detail = "")
        {
            if (ok)
            {
                _pass++;
                Console.WriteLine("PASS " + name + (detail.Length > 0 ? " — " + detail : ""));
            }
            else
            {
                _fail++;
                Console.WriteLine("FAIL " + name + (detail.Length > 0 ? " — " + detail : ""));
            }
        }

        /// <summary>V-1：后厨制作单（kitchen 类，summary 为空数组）</summary>
        private const string KitchenJson =
            "{\"schemaVersion\":1,\"docType\":\"make\",\"title\":\"制作单\",\"orderNo\":\"20261027001\"," +
            "\"tableNo\":\"A12\",\"pickupNo\":\"\",\"meta\":[{\"label\":\"时间\",\"value\":\"2026-10-27 17:00:00\"}]," +
            "\"items\":[{\"name\":\"宫保鸡丁\",\"spec\":\"大份·微辣\",\"qty\":2,\"price\":28.5,\"amount\":57.0," +
            "\"addon\":\"加蛋\",\"taste\":\"不要香菜\",\"note\":\"不要葱\"}],\"summary\":[],\"printedAt\":\"2026-10-27 17:00:01\"}";

        /// <summary>V-1b：前台结账单（含 meta 两行 + summary + footer）</summary>
        private const string SettleJson =
            "{\"schemaVersion\":1,\"docType\":\"settle\",\"title\":\"结账单\",\"orderNo\":\"20261027002\"," +
            "\"tableNo\":\"B03\",\"pickupNo\":\"021\",\"meta\":[{\"label\":\"结账时间\",\"value\":\"2026-10-27 17:10:00\"}," +
            "{\"label\":\"操作员\",\"value\":\"张三\"}],\"items\":[{\"name\":\"米饭\",\"qty\":3,\"price\":3,\"amount\":9}]," +
            "\"summary\":[{\"label\":\"合计\",\"value\":\"9.00\"}],\"footer\":\"谢谢光临，欢迎再来！\"," +
            "\"printedAt\":\"2026-10-27 17:10:02\"}";

        [STAThread]
        private static int Main(string[] args)
        {
            // C46-05：v2 台账跨进程恢复用——子进程只做一次「读台账 + 确认全部待发 ack」后退出
            if (args.Length >= 2 && args[0] == "--child-drain")
            {
                return ChildDrain(args[1]);
            }

            // 发布包验收：直接从发布目录的 satellite 读取复杂文字资源
            if (args.Length >= 2 && args[0] == "--probe-resources")
            {
                return ProbePublishedResources(args[1]);
            }

            // 票据视觉验收：把结账单 / 交班单渲染成 PNG（真实 ReceiptPrinter 代码）
            if (args.Length >= 3 && args[0] == "--render-receipt")
            {
                return RenderReceiptSamples(args[1], args[2]);
            }

            // 本任务证据：退菜单/撤菜单（receipt_json 契约排版，真实 RenderContract）
            if (args.Length >= 3 && args[0] == "--render-reversal")
            {
                return RenderReversalSamples(args[1], args[2]);
            }

            Console.WriteLine("== WP-08 载荷/台账/打印代理真实行为测试 ==");
            TestComplexScriptRendering();
            TestLocalization();
            TestReceiptJsonDeserialization();
            TestPollAttemptsCopiesContract();
            TestTableOrderItemOrderIdRoundtrip();
            TestLocalPayloadRejectsBase64();
            TestNetPayloadBase64Roundtrip();
            TestPayloadGuard();
            TestRenderPath();
            TestLedgerAtomicity();
            TestLedgerStaleIntents();
            TestLedgerFailureSemantics();
            TestLedgerCorruptJsonFailClosed();
            TestLedgerUnreadableFailClosed();
            TestLedgerEmptyFileIsNotCorrupt();
            TestLedgerAttemptAndCopies();
            TestLedgerRetryState();
            TestAgentVersionGate();
            TestAgentIntentAuditFields();
            TestAgentLedgerDoneSkipsPrint();
            TestAgentLedgerIntentBlocks();
            TestAgentConnectFailureThenRetrySucceeds();
            TestAgentNonRetryableCodes();
            TestAgentUncertainAfterWriteKeepsIntent();
            TestAgentCorruptLedgerFailClosed();
            TestAgentUnreadableLedgerFailClosed();
            TestAgentEmptyLedgerIsNotCorrupt();
            TestAgentStaleIntentReconciled();
            TestAgentDoneWriteFailure();
            TestAgentIntentWriteFailure();
            TestAgentIntentReportFailureStillPrints();
            TestLedgerAckOutbox();
            TestLedgerLegacyV1File();
            TestAgentDoneAckLossResent();
            TestAgentFailedAckLossResent();
            TestAgentUncertainAckLossResentOnce();
            TestAgentMultiTaskAckFailureOrderRestored();
            TestAgentMarkRetryableFailure();

            // ---- C46-01：生产 HTTP 适配层必须真正判断「服务端是否受理」 ----
            TestHttpContractEvaluate();
            TestHttpContractRealServer();
            TestHttpContractTimeout();
            TestAgentRealHttpAckRejectedKeepsOutbox();
            TestAgentRealHttpIntentRejectedStopsPrint();

            // ---- C46-02：outbox 满不丢未确认 ack，改暂停领取/打印 ----
            TestLedgerOutboxCapacityNoDrop();
            TestAgentPausesWhenOutboxNearCapacity();

            // ---- C46-03：QueueAck / ConfirmAck 返回值 ----
            TestAgentQueueAckFailureKeepsMemory();
            TestAgentConfirmAckFailureRetries();

            // ---- C47-01：intent 明确 4xx 拒绝必须零字节终止 ----
            TestIntentPolicyClassification();
            TestAgentIntentRejectedZeroBytes();
            TestAgentIntentTransientStillPrints();

            // ---- C47-02：心跳与领取解耦 ----
            TestAgentHeartbeatWhilePaused();
            TestAgentHeartbeatRealHttp();

            // ---- C47-04：QueueAck 持久化失败立即暂停 ----
            TestAgentQueueAckFailurePausesImmediately();
            TestAgentQueueAckRecoveredResumes();

            // ---- C48-03：intent 明确拒绝后台账降级失败 → uncertain（不返回可重试 failed） ----
            TestAgentIntentRejectedRetryMarkFailure();

            // ---- C48-04：暂停期间心跳 401/403 → 停止轮询并触发 SessionExpired ----
            TestAgentHeartbeatAuthFailureStopsAgent();
            TestAgentHeartbeatRealHttpAuthFailure();

            // ---- C46-05：v2 台账跨进程恢复 ----
            TestLedgerV2CrossProcessDrain();

            Console.WriteLine();
            Console.WriteLine($"RESULT pass={_pass} fail={_fail}");
            return _fail == 0 ? 0 : 1;
        }

        /// <summary>
        /// 票据视觉验收入口：用生产 ReceiptPrinter.Render / RenderShift 渲染
        /// 结账单与交班单 PNG，验证票据关键标签在目标语言下的字形表现。
        /// </summary>
        private static int RenderReceiptSamples(string locale, string outDir)
        {
            if (!L.SetLocale(locale, persist: false))
            {
                Console.WriteLine("RENDER FAIL 无法切换语言 " + locale);
                return 1;
            }
            Directory.CreateDirectory(outDir);

            var settle = new ReceiptDto
            {
                DocType = "settle",
                SchemaVersion = 1,
                ShopName = L.T("BrandName"),
                Title = "结账单",
                Address = "Test Road 88",
                Phone = "021-12345678",
                OrderNo = "20261030001",
                PickupNo = "021",
                TableNo = "A12",
                People = 2,
                Waiter = "W01",
                Operator = "GX1027",
                OpenTime = "2026-10-30 18:20",
                Items = new List<ReceiptItemDto>
                {
                    new() { Name = "Kung Pao Chicken", Spec = "Large", Qty = 2, Price = 28.5, Amount = 57, Addon = "Egg", Taste = "No coriander" },
                    new() { Name = "Rice", Qty = 3, Price = 3, Amount = 9 },
                },
                Payments = new List<ReceiptPaymentDto>
                {
                    new() { Method = L.T("ScanPay"), Amount = 46, ChangeAmount = 0 },
                    new() { Method = L.T("MemberBalance"), Amount = 20, BalanceUsed = 20 },
                },
                TotalAmount = 66,
                Received = 66,
                BalanceUsed = 20,
                Change = 0,
                Remain = 0,
                PayMethod = L.T("ScanPay"),
                Footer = L.T("ThankYou"),
                PrintedAt = "2026-10-30 18:25:00",
                Summary = new List<ReceiptSummaryDto>
                {
                    new() { Label = L.T("AmountDue"), Value = "66.00" },
                },
            };

            var shift = new ShiftDto
            {
                Payments = new Dictionary<string, double>
                {
                    ["scan"] = 320, ["cash"] = 150, ["card"] = 60,
                    ["member"] = 38.5, ["group"] = 0,
                },
                DoneCount = 12,
                PendingCount = 1,
                RefundCount = 0,
                DiscountTotal = 8,
                TotalAmount = 568.5,
                OpeningCash = 200,
                CashIncome = 320,
                CashExpense = 20,
                ExpectedCash = 500,
                ActualCash = 500,
                Operator = "GX1027",
                Details = new List<ShiftOrderDto>
                {
                    new() { OrderNo = "20261030001", TableNo = "A12", Time = "18:25", PayMethod = L.T("Cash"), Amount = 66, Settled = true },
                    new() { OrderNo = "20261030002", TableNo = "B03", Time = "18:40", PayMethod = L.T("ScanPay"), Amount = 88, Settled = true },
                },
                Sold = new List<ShiftSoldDto>
                {
                    new() { Name = "Kung Pao Chicken", Qty = 6, Amount = 171 },
                    new() { Name = "Rice", Qty = 9, Amount = 27 },
                },
            };

            int failures = 0;
            failures += RenderOne(outDir, "settle-" + locale + ".png", 576, 2600, 203, g => ReceiptPrinter.Render(g, new RectangleF(0, 0, 576, 2600), settle));
            failures += RenderOne(outDir, "shift-" + locale + ".png", 576, 3400, 203, g => ReceiptPrinter.RenderShift(g, new RectangleF(0, 0, 576, 3400), shift));
            Console.WriteLine("RENDER " + (failures == 0 ? "PASS" : "FAIL") + " " + locale + " -> " + outDir);
            return failures == 0 ? 0 : 1;
        }

        /// <summary>退菜单、撤菜单真实契约排版（服务端 receipt_json 的同一渲染入口）。</summary>
        private static int RenderReversalSamples(string locale, string outDir)
        {
            if (!L.SetLocale(locale, persist: false))
            {
                Console.WriteLine("RENDER FAIL 无法切换语言 " + locale);
                return 1;
            }
            Directory.CreateDirectory(outDir);

            var refund = new ReceiptDto
            {
                SchemaVersion = 1,
                DocType = "refund",
                ShopName = L.T("BrandName"),
                Title = "退菜单",
                Subtitle = "热菜档",
                OrderNo = "20261031001",
                TableNo = "A12",
                Operator = "GX1027",
                Meta = new List<ReceiptMetaDto>
                {
                    new() { Label = "退菜时间", Value = "2026-10-31 12:18:06" },
                    new() { Label = "操作员", Value = "GX1027" },
                    new() { Label = "原因", Value = "顾客改单：不要葱" },
                },
                Items = new List<ReceiptItemDto>
                {
                    new()
                    {
                        Name = "宫保鸡丁", Spec = "大份·微辣", Addon = "加蛋", Taste = "不要香菜",
                        Note = "不要葱", Qty = 1, Price = 28.5, Amount = 28.5,
                    },
                },
                Footer = "后厨请停止制作该菜品",
                PrintedAt = "2026-10-31 12:18:06",
            };

            var cancel = new ReceiptDto
            {
                SchemaVersion = 1,
                DocType = "cancel",
                ShopName = L.T("BrandName"),
                Title = "撤菜单",
                Subtitle = "前台",
                OrderNo = "20261031002",
                TableNo = "B03",
                Operator = "GX1027",
                Meta = new List<ReceiptMetaDto>
                {
                    new() { Label = "撤单时间", Value = "2026-10-31 12:26:40" },
                    new() { Label = "操作员", Value = "GX1027" },
                    new() { Label = "原因", Value = "客人离店" },
                },
                Items = new List<ReceiptItemDto>
                {
                    new() { Name = "米饭", Qty = 2, Price = 3, Amount = 6, Note = "少盐" },
                    new() { Name = "宫保鸡丁", Spec = "大份", Qty = 1, Price = 28.5, Amount = 28.5 },
                },
                Footer = "整单作废，后厨立即停止制作",
                PrintedAt = "2026-10-31 12:26:40",
            };

            int failures = 0;
            failures += RenderOne(outDir, "refund-" + locale + ".png", 576, 1500, 203,
                g => ReceiptPrinter.RenderContract(g, new RectangleF(0, 0, 576, 1500), refund));
            failures += RenderOne(outDir, "cancel-" + locale + ".png", 576, 1500, 203,
                g => ReceiptPrinter.RenderContract(g, new RectangleF(0, 0, 576, 1500), cancel));
            Console.WriteLine("RENDER REVERSAL " + (failures == 0 ? "PASS" : "FAIL") + " " + locale + " -> " + outDir);
            return failures == 0 ? 0 : 1;
        }

        private static int RenderOne(string dir, string name, int width, int height, int dpi, Action<Graphics> paint)
        {
            try
            {
                using var bitmap = new Bitmap(width, height);
                bitmap.SetResolution(dpi, dpi);
                using (var graphics = Graphics.FromImage(bitmap))
                {
                    graphics.Clear(Color.White);
                    paint(graphics);
                }
                bitmap.Save(Path.Combine(dir, name), System.Drawing.Imaging.ImageFormat.Png);
                return 0;
            }
            catch (Exception ex)
            {
                Console.WriteLine("RENDER FAIL " + name + " — " + ex.GetType().Name + ": " + ex.Message);
                return 1;
            }
        }

        /// <summary>
        /// 发布包验收入口：从 <paramref name="releaseDir"/> 下各 locale 的
        /// CashRegister.resources.dll 读取 AppTitle / CrashBody / ShiftTitle，
        /// 证明发布包内确实带有对应语言的卫星资源。
        /// </summary>
        private static int ProbePublishedResources(string releaseDir)
        {
            var probes = new[]
            {
                ("ja-JP", new[] { "AppTitle", "CrashBody", "ShiftTitle" }),
                ("ar-SA", new[] { "AppTitle", "CrashBody", "ShiftTitle" }),
                ("bo-CN", new[] { "AppTitle", "CrashBody", "ShiftTitle" }),
                ("zh-CN", new[] { "AppTitle", "CrashBody", "ShiftTitle" }),
            };
            int failures = 0;
            foreach (var (locale, keys) in probes)
            {
                try
                {
                    Dictionary<string, string> values;
                    if (locale == "zh-CN")
                    {
                        values = ManifestResourceValuesFrom(
                            Path.Combine(releaseDir, "CashRegister.dll"),
                            "CashRegister.UiStrings.resources");
                    }
                    else
                    {
                        string satellite = Path.Combine(releaseDir, locale, "CashRegister.resources.dll");
                        values = ManifestResourceValuesFrom(
                            satellite, "CashRegister.UiStrings." + locale + ".resources");
                    }
                    string sample = string.Join(" | ", keys.Select(key =>
                        values.TryGetValue(key, out var value) ? value.Replace("\n", "\\n") : "<missing>"));
                    bool ok = keys.All(key => values.TryGetValue(key, out var value)
                                              && !string.IsNullOrWhiteSpace(value));
                    Console.WriteLine((ok ? "PROBE PASS " : "PROBE FAIL ") + locale + " — " + sample);
                    if (!ok) failures++;
                }
                catch (Exception ex)
                {
                    Console.WriteLine("PROBE FAIL " + locale + " — " + ex.GetType().Name + ": " + ex.Message);
                    failures++;
                }
            }
            Console.WriteLine("PROBE RESULT fail=" + failures);
            return failures == 0 ? 0 : 1;
        }

        private static Dictionary<string, string> ManifestResourceValuesFrom(
            string assemblyPath, string resourceName)
        {
            var values = new Dictionary<string, string>(StringComparer.Ordinal);
            var assembly = System.Reflection.Assembly.LoadFrom(assemblyPath);
            using Stream stream = assembly.GetManifestResourceStream(resourceName)
                ?? throw new InvalidOperationException("Missing resource: " + resourceName);
            using var reader = new ResourceReader(stream);
            foreach (System.Collections.DictionaryEntry item in reader)
            {
                if (item.Key is string key && item.Value is string value) values[key] = value;
            }
            return values;
        }

        /// <summary>
        /// C46-05 子进程入口：在**独立进程**里读 v2 台账并确认全部待发 ack，
        /// 验证「落盘 → 另一进程读取 → 清空」跨进程语义（Mutex + 原子替换 + acks 集合）。
        /// </summary>
        private static int ChildDrain(string ledgerPath)
        {
            Environment.SetEnvironmentVariable("PRINT_LEDGER_PATH", ledgerPath);
            var pending = PrintLedger.PendingAcks(1000);
            int entries = PrintLedger.SnapshotEntries().Count;
            int confirmed = 0;
            foreach (var a in pending)
            {
                if (PrintLedger.ConfirmAck(a.TaskId)) confirmed++;
            }
            Console.WriteLine("CHILD pending=" + pending.Count + " entries=" + entries
                              + " confirmed=" + confirmed
                              + " ids=" + string.Join(",", pending.Select(p => p.TaskId + ":" + p.ExecState)));
            return 0;
        }

        // ==================== 台账工具 ====================

        private static string NewLedgerPath()
            => Path.Combine(Path.GetTempPath(), "print-ledger-" + Guid.NewGuid().ToString("N") + ".json");

        /// <summary>用临时台账路径跑一段测试，结束后还原环境变量并清理文件</summary>
        private static void WithLedger(string path, Action body)
        {
            Environment.SetEnvironmentVariable("PRINT_LEDGER_PATH", path);
            try { body(); }
            finally
            {
                Environment.SetEnvironmentVariable("PRINT_LEDGER_PATH", null);
                TryDelete(path);
                TryDelete(path + ".tmp");
            }
        }

        private static void TryDelete(string path)
        {
            try { if (File.Exists(path)) File.Delete(path); } catch { }
        }

        // ==================== ① 反序列化（camelCase → PascalCase，真实值非默认） ====================

        /// <summary>
        /// 复杂文字渲染门禁：资源键存在不等于票面能画出字。
        /// 用生产绘制路径把每个资源值画到白底位图，缺字形时 GDI+ 不落任何像素，计数为 0。
        /// </summary>
        private static void TestComplexScriptRendering()
        {
            var required = new (string Locale, ReceiptScript Script)[]
            {
                ("my-MM", ReceiptScript.Myanmar),
                ("km-KH", ReceiptScript.Khmer),
                ("lo-LA", ReceiptScript.Lao),
                ("th-TH", ReceiptScript.Thai),
                ("bo-CN", ReceiptScript.Tibetan),
                ("ar-SA", ReceiptScript.Arabic),
                ("ug-CN", ReceiptScript.Arabic)
            };

            foreach (var (locale, script) in required)
            {
                Check($"FONT 随包字体已加载 {locale} ({script})",
                    ReceiptFonts.HasBundledFamily(script),
                    ReceiptPrinter.FontDiagnostics());
            }

            var gdiExpect = new Dictionary<ReceiptScript, string>
            {
                [ReceiptScript.Myanmar] = "Noto Sans Myanmar",
                [ReceiptScript.Khmer] = "Noto Sans Khmer",
                [ReceiptScript.Lao] = "Noto Sans Lao",
                [ReceiptScript.Thai] = "Noto Sans Thai",
                [ReceiptScript.Tibetan] = "Noto Serif Tibetan",
                [ReceiptScript.Arabic] = "Noto Sans Arabic"
            };
            using (var probeBitmap = new Bitmap(16, 16))
            using (var probeGraphics = Graphics.FromImage(probeBitmap))
            using (Font baseFont = ReceiptFonts.Base(8.5f, FontStyle.Regular))
            {
                foreach (var pair in gdiExpect)
                {
                    Font selected = ReceiptFonts.ResolveForGraphics(baseFont, pair.Key, probeGraphics);
                    string face = ReceiptFonts.GdiFaceName(selected);
                    Check($"FONT GDI 实际选用 {pair.Key} 随包字体",
                        face.IndexOf(pair.Value, StringComparison.OrdinalIgnoreCase) >= 0,
                        face);
                }
            }

            foreach (var (locale, _) in required)
            {
                L.SetLocale(locale, persist: false);
                var values = ManifestResourceValues(locale);
                var blank = new List<string>();
                foreach (var pair in values)
                {
                    if (string.IsNullOrWhiteSpace(pair.Value)) continue;
                    if (ReceiptPrinter.CountTextInkPixels(pair.Value, 8.5f, FontStyle.Regular) == 0)
                        blank.Add(pair.Key);
                }
                Check($"FONT {locale} 全部 {values.Count} 键实际绘制有墨迹",
                    blank.Count == 0,
                    blank.Count == 0 ? "ink>0" : "blank=" + string.Join(",", blank.Take(10)));
            }

            // 明确盯住本次阻断涉及的票据标签，避免只测正文资源。
            L.SetLocale("my-MM", persist: false);
            string[] myanmarKeys =
            {
                "AppTitle", "ShiftTitle", "PaymentSummary", "PaymentMethod",
                "ThankYou", "Cash", "BankCard", "MemberBalance"
            };
            var untranslated = myanmarKeys
                .Where(key => !ManifestResourceValues("my-MM")[key]
                    .Any(c => ReceiptFonts.ScriptOf(c) == ReceiptScript.Myanmar))
                .ToList();
            var noInk = myanmarKeys
                .Where(key => ReceiptPrinter.CountTextInkPixels(
                    ManifestResourceValues("my-MM")[key], 8.5f, FontStyle.Regular) == 0)
                .ToList();
            Check("FONT my-MM 票据关键标签含缅甸文且有墨迹",
                untranslated.Count == 0 && noInk.Count == 0,
                "notMyanmar=" + string.Join(",", untranslated)
                + " blank=" + string.Join(",", noInk));
        }

        /// <summary>23 个产品 locale（zh-CN 为中性资源，其余为 satellite）。</summary>
        private static readonly string[] AllLocales =
        {
            "zh-CN", "zh-TW", "en-US", "es-ES", "ja-JP", "ko-KR", "th-TH",
            "vi-VN", "ms-MY", "id-ID", "ar-SA", "de-DE", "fr-FR", "pt-BR",
            "it-IT", "tr-TR", "ug-CN", "ru-RU", "lo-LA", "km-KH", "my-MM",
            "fil-PH", "bo-CN"
        };

        private static void TestLocalization()
        {
            Environment.SetEnvironmentVariable("LSF_LOCALE", "zh-CN");
            try
            {
                Check("I18N-C# 简体中文资源", L.SetLocale("zh-CN") && L.T("AppTitle") == "收银系统",
                    L.T("AppTitle"));
                Check("I18N-C# 繁体中文资源", L.SetLocale("zh-TW") && L.T("AppTitle") == "收銀系統",
                    L.T("AppTitle"));
                Check("I18N-C# 英文资源", L.SetLocale("en-US") && L.T("AppTitle") == "Cashier",
                    L.T("AppTitle"));

                var neutralValues = ManifestResourceValues("");
                var neutralKeys = new HashSet<string>(neutralValues.Keys, StringComparer.Ordinal);
                int neutralKeyCount = neutralKeys.Count;
                Check($"I18N-C# 中性资源 {neutralKeyCount} 键", neutralKeyCount > 0, $"keys={neutralKeyCount}");

                var enValues = ManifestResourceValues("en-US");
                foreach (string locale in AllLocales)
                {
                    string culture = locale == "zh-CN" ? "" : locale;
                    var values = ManifestResourceValues(culture);
                    var keys = new HashSet<string>(values.Keys, StringComparer.Ordinal);
                    var empty = neutralKeys
                        .Where(key => !values.TryGetValue(key, out var value) || string.IsNullOrWhiteSpace(value))
                        .ToList();
                    Check($"I18N-C# {locale} {neutralKeyCount} 键完整非空",
                        keys.SetEquals(neutralKeys) && empty.Count == 0,
                        $"keys={keys.Count} empty={empty.Count}");

                    int placeholderMismatch = 0;
                    int newlineMismatch = 0;
                    foreach (string key in neutralKeys)
                    {
                        if (!values.TryGetValue(key, out var value)) continue;
                        if (!SameCounts(PlaceholderCounts(value), PlaceholderCounts(neutralValues[key])))
                            placeholderMismatch++;
                        if (value.Count(c => c == '\n') != neutralValues[key].Count(c => c == '\n'))
                            newlineMismatch++;
                    }
                    Check($"I18N-C# {locale} 占位符与换行一致",
                        placeholderMismatch == 0 && newlineMismatch == 0,
                        $"placeholder={placeholderMismatch} newline={newlineMismatch}");

                    Check($"I18N-C# {locale} 可加载且 Locale 保持原值",
                        L.SetLocale(locale, persist: false) && L.Locale == locale,
                        L.Locale);
                    Check($"I18N-C# {locale} CurrentCulture/CurrentUICulture 生效",
                        CultureInfo.CurrentCulture.Name == locale
                        && CultureInfo.CurrentUICulture.Name == locale,
                        CultureInfo.CurrentCulture.Name + "/" + CultureInfo.CurrentUICulture.Name);
                }

                // 退菜单/撤菜单标题必须按 locale 渲染，不能回退中文源文
                var docTitleProblems = new List<string>();
                foreach (string locale in AllLocales)
                {
                    L.SetLocale(locale, persist: false);
                    string refundTitle = L.DocTitle("退菜单", "DocRefund");
                    string cancelTitle = L.DocTitle("撤菜单", "DocCancel");
                    if (refundTitle != L.T("DocRefund")) docTitleProblems.Add(locale + ":refund");
                    if (cancelTitle != L.T("DocCancel")) docTitleProblems.Add(locale + ":cancel");
                    if (locale != "zh-CN" && (refundTitle == "退菜单" || cancelTitle == "撤菜单"))
                        docTitleProblems.Add(locale + ":zh-fallback");
                }
                Check("I18N-C# 23 locale 退菜单/撤菜单标题本地化",
                    docTitleProblems.Count == 0, string.Join(",", docTitleProblems.Take(5)));

                var metaLabelProblems = new List<string>();
                foreach (string locale in AllLocales)
                {
                    L.SetLocale(locale, persist: false);
                    var pairs = new[]
                    {
                        ("退菜时间", "RefundTimeLabel", "退菜时间"),
                        ("撤单时间", "CancelTimeLabel", "撤单时间"),
                        ("原因", "ReasonLabel", "原因"),
                        ("操作员", "OperatorLabel", "操作员")
                    };
                    foreach (var (source, key, sourceText) in pairs)
                    {
                        string localized = L.MetaLabel(source);
                        if (localized != L.T(key)) metaLabelProblems.Add(locale + ":" + key);
                        // zh-CN/zh-TW 允许与中文源文相同；其余 locale 相同即视为未翻译回退。
                        if (locale != "zh-CN" && locale != "zh-TW" && localized == sourceText)
                            metaLabelProblems.Add(locale + ":" + key + ":zh-fallback");
                    }
                }
                Check("I18N-C# 23 locale 退/撤单据 meta 标签本地化",
                    metaLabelProblems.Count == 0, string.Join(",", metaLabelProblems.Take(5)));

                var subtitleProblems = new List<string>();
                foreach (string locale in AllLocales)
                {
                    L.SetLocale(locale, persist: false);
                    string subtitle = L.DocSubtitle("前台");
                    if (subtitle != L.T("FrontDeskLabel")) subtitleProblems.Add(locale + ":label");
                    if (locale != "zh-CN" && locale != "zh-TW" && subtitle == "前台")
                        subtitleProblems.Add(locale + ":zh-fallback");
                }
                Check("I18N-C# 23 locale 前台副标题本地化",
                    subtitleProblems.Count == 0, string.Join(",", subtitleProblems.Take(5)));

                // 所有带占位符的键在 23 locale 下都能格式化，且不残留 {n}
                var placeholderKeys = neutralValues
                    .Where(kv => PlaceholderCounts(kv.Value).Count > 0)
                    .Select(kv => kv.Key)
                    .ToList();
                var renderedProblems = new List<string>();
                foreach (string locale in AllLocales)
                {
                    L.SetLocale(locale, persist: false);
                    foreach (string key in placeholderKeys)
                    {
                        int maxIndex = PlaceholderCounts(neutralValues[key]).Keys
                            .Select(token => int.TryParse(token.Trim('{', '}'), out var index) ? index : -1)
                            .DefaultIfEmpty(-1).Max();
                        object[] args = Enumerable.Range(0, maxIndex + 1)
                            .Select(index => (object)("V" + index)).ToArray();
                        string rendered = L.T(key, args);
                        if (Regex.IsMatch(rendered, @"\{\d+\}"))
                            renderedProblems.Add(locale + ":" + key);
                    }
                }
                Check("I18N-C# 23 locale 占位符格式化不残留",
                    renderedProblems.Count == 0, string.Join(",", renderedProblems.Take(5)));

                // 复杂文字必须显示本语种文字，不能是英文回退
                var scriptRules = new (string Locale, string Pattern, string Label)[]
                {
                    ("ja-JP", "[぀-ヿ]", "日文假名"),
                    ("ko-KR", "[가-힯]", "韩文"),
                    ("ru-RU", "[Ѐ-ӿ]", "西里尔"),
                    ("th-TH", "[฀-๿]", "泰文"),
                    ("lo-LA", "[຀-໿]", "老挝文"),
                    ("km-KH", "[ក-៿]", "高棉文"),
                    ("my-MM", "[က-႟]", "缅甸文"),
                    ("bo-CN", "[ༀ-࿿]", "藏文"),
                    ("ar-SA", "[؀-ۿ]", "阿拉伯文"),
                    ("ug-CN", "[؀-ۿ]", "维吾尔文")
                };
                foreach (var rule in scriptRules)
                {
                    L.SetLocale(rule.Locale, persist: false);
                    var values = ManifestResourceValues(rule.Locale);
                    int hits = values.Values.Count(value => Regex.IsMatch(value, rule.Pattern));
                    Check($"I18N-C# {rule.Locale} 使用{rule.Label}",
                        hits >= neutralKeyCount * 0.40, $"hits={hits}/{neutralKeyCount}");
                }

                L.SetLocale("ja-JP", persist: false);
                Check("I18N-C# 日语 AppTitle 不是英文回退",
                    L.T("AppTitle") != enValues["AppTitle"]
                    && Regex.IsMatch(L.T("AppTitle"), "[぀-ヿ一-龯]"),
                    L.T("AppTitle"));
                Check("I18N-C# 日语 AppTitle 非中文源文",
                    L.T("AppTitle") != neutralValues["AppTitle"], L.T("AppTitle"));

                L.SetLocale("ar-SA", persist: false);
                Check("I18N-C# 阿拉伯语 RTL", L.Direction == "rtl", L.Locale + "/" + L.Direction);
                var rtlOptions = L.MessageBoxOptionsForCurrentLocale();
                Check("I18N-C# 阿拉伯语 MessageBox RTL 选项",
                    rtlOptions.HasFlag(MessageBoxOptions.RtlReading)
                    && rtlOptions.HasFlag(MessageBoxOptions.RightAlign),
                    rtlOptions.ToString());
                L.SetLocale("ug-CN", persist: false);
                Check("I18N-C# 维吾尔语 RTL", L.Direction == "rtl", L.Locale + "/" + L.Direction);
                Check("I18N-C# 维吾尔语 MessageBox RTL 选项",
                    L.MessageBoxOptionsForCurrentLocale()
                        .HasFlag(MessageBoxOptions.RtlReading | MessageBoxOptions.RightAlign));
                var directionProblems = new List<string>();
                foreach (string locale in AllLocales.Where(code => code != "ar-SA" && code != "ug-CN"))
                {
                    L.SetLocale(locale, persist: false);
                    if (L.Direction != "ltr") directionProblems.Add(locale);
                }
                Check("I18N-C# 非 RTL locale 方向为 ltr",
                    directionProblems.Count == 0, string.Join(",", directionProblems));
                L.SetLocale("en-US", persist: false);
                Check("I18N-C# 英文 MessageBox 无 RTL 选项",
                    L.MessageBoxOptionsForCurrentLocale() == default);

                Check("I18N-C# 非法 locale 拒绝并保持原值",
                    L.SetLocale("ar-SA", persist: false)
                    && !L.SetLocale("not-a-locale") && L.Locale == "ar-SA", L.Locale);
                Check("I18N-C# 空 locale 拒绝",
                    !L.SetLocale("") && L.Locale == "ar-SA", L.Locale);
                Check("I18N-C# 非法 locale 不改变 Culture",
                    CultureInfo.CurrentUICulture.Name == "ar-SA", CultureInfo.CurrentUICulture.Name);

                L.SetLocale("en-US");
                string crash = L.T("CrashBody", "boom", "trace");
                Check("I18N-C# 崩溃占位符与真实换行",
                    crash.Contains("boom") && crash.Contains("trace")
                    && crash.Contains(Environment.NewLine)
                    && !crash.Contains("\\n"), crash.Replace(Environment.NewLine, "|"));
                Check("I18N-C# 打印异常占位符",
                    L.T("PrinterUnavailable", "XP-80T").Contains("XP-80T"),
                    L.T("PrinterUnavailable", "XP-80T"));

                Check("I18N-C# 中文单据标题映射",
                    L.SetLocale("zh-TW") && L.DocTitle("结账单", "DocSettle") == "結帳單",
                    L.DocTitle("结账单", "DocSettle"));

                string[] receiptKeys =
                {
                    "PickupNo", "OrderNoLabel", "TableLabel", "ColumnName",
                    "ColumnQty", "ColumnUnitPrice", "ColumnAmount", "AmountDue",
                    "PaymentDetails", "ShiftTitle", "PaymentSummary", "ThankYou"
                };
                var receiptProblems = new List<string>();
                foreach (string locale in AllLocales)
                {
                    L.SetLocale(locale, persist: false);
                    if (receiptKeys.Any(key => string.IsNullOrWhiteSpace(L.T(key))))
                        receiptProblems.Add(locale);
                }
                Check("I18N-C# 23 locale 票据关键标签非空",
                    receiptProblems.Count == 0, string.Join(",", receiptProblems));

                TestLocalePersistence();
                TestResourceFallbackIsEnglish();

                L.SetLocale("zh-TW", persist: false);
                var api = new ApiClient("http://127.0.0.1:1/");
                Check("I18N-C# API 默认带 X-Locale", api.LocaleHeader == "zh-TW", api.LocaleHeader);
                api.SetLocale("en-US");
                Check("I18N-C# API 切换后 X-Locale 更新", api.LocaleHeader == "en-US", api.LocaleHeader);
            }
            finally
            {
                L.SetLocale("zh-CN", persist: false);
                Environment.SetEnvironmentVariable("LSF_LOCALE", null);
            }
        }

        /// <summary>locale.json 持久化 + 新进程从文件恢复。</summary>
        private static void TestLocalePersistence()
        {
            string backup = null;
            string envBackup = Environment.GetEnvironmentVariable("LSF_LOCALE");
            try
            {
                if (File.Exists(L.LocaleFile))
                    backup = File.ReadAllText(L.LocaleFile);

                Environment.SetEnvironmentVariable("LSF_LOCALE", null);
                L.SetLocale("ja-JP", persist: true);
                Check("I18N-C# locale.json 已写入",
                    File.Exists(L.LocaleFile)
                    && File.ReadAllText(L.LocaleFile).Contains("\"ja-JP\""),
                    L.LocaleFile);
                Check("I18N-C# 启动解析返回持久化 locale",
                    L.ResolveLocale() == "ja-JP", L.ResolveLocale());

                // 模拟重启：从磁盘解析出的 code 重新 SetLocale
                L.SetLocale("zh-CN", persist: false);
                string restored = L.ResolveLocale();
                Check("I18N-C# 重启后恢复日语",
                    L.SetLocale(restored, persist: false)
                    && L.Locale == "ja-JP" && L.T("AppTitle") == "レジシステム",
                    L.Locale + "/" + L.T("AppTitle"));
            }
            finally
            {
                Environment.SetEnvironmentVariable("LSF_LOCALE", envBackup);
                try
                {
                    if (backup != null) File.WriteAllText(L.LocaleFile, backup);
                    else if (File.Exists(L.LocaleFile)) File.Delete(L.LocaleFile);
                }
                catch { }
            }
        }

        /// <summary>
        /// 缺失键必须回退 en-US，绝不能回退中性简体中文资源。
        /// 用内存 ResourceManager 构造「只有 en-US 有该键」的场景。
        /// </summary>
        private static void TestResourceFallbackIsEnglish()
        {
            var enUs = CultureInfo.GetCultureInfo("en-US");
            var frFr = CultureInfo.GetCultureInfo("fr-FR");
            var sets = new Dictionary<string, ResourceSet>
            {
                ["en-US"] = BuildResourceSet(new Dictionary<string, string>
                {
                    ["OnlyEnglish"] = "English fallback",
                    ["Shared"] = "English shared"
                }),
                ["fr-FR"] = BuildResourceSet(new Dictionary<string, string>
                {
                    ["Shared"] = "French shared"
                }),
                [""] = BuildResourceSet(new Dictionary<string, string>
                {
                    ["OnlyChinese"] = "仅中文",
                    ["Shared"] = "中文共享"
                })
            };
            try
            {
                var manager = new DictionaryResourceManager(sets);
                Check("I18N-C# 缺失键回退 en-US 而不是中文",
                    L.ResolveText(manager, "OnlyEnglish", frFr, enUs) == "English fallback",
                    L.ResolveText(manager, "OnlyEnglish", frFr, enUs));
                Check("I18N-C# 存在键优先使用本语种",
                    L.ResolveText(manager, "Shared", frFr, enUs) == "French shared",
                    L.ResolveText(manager, "Shared", frFr, enUs));
                Check("I18N-C# 不回退中性中文资源",
                    L.ResolveText(manager, "OnlyChinese", frFr, enUs) == "OnlyChinese",
                    L.ResolveText(manager, "OnlyChinese", frFr, enUs));
            }
            finally
            {
                foreach (var set in sets.Values) set.Dispose();
            }
        }

        private static ResourceSet BuildResourceSet(Dictionary<string, string> values)
        {
            // ResourceWriter 关闭时会同时关闭底层流；先取字节再重新开流。
            var buffer = new MemoryStream();
            using (var writer = new ResourceWriter(buffer))
            {
                foreach (var pair in values) writer.AddResource(pair.Key, pair.Value);
            }
            return new ResourceSet(new MemoryStream(buffer.ToArray()));
        }

        private sealed class DictionaryResourceManager : ResourceManager
        {
            private readonly Dictionary<string, ResourceSet> _sets;
            public DictionaryResourceManager(Dictionary<string, ResourceSet> sets) => _sets = sets;
            public override ResourceSet? GetResourceSet(
                CultureInfo culture, bool createIfNotExists, bool tryParents)
                => _sets.TryGetValue(culture.Name, out var set) ? set : null;
        }

        private static Dictionary<string, int> PlaceholderCounts(string text)
        {
            var counts = new Dictionary<string, int>(StringComparer.Ordinal);
            foreach (Match match in Regex.Matches(text, @"\{[A-Za-z0-9_]+\}"))
            {
                counts[match.Value] = counts.TryGetValue(match.Value, out var count) ? count + 1 : 1;
            }
            return counts;
        }

        private static bool SameCounts(Dictionary<string, int> left, Dictionary<string, int> right)
            => left.Count == right.Count
               && left.All(pair => right.TryGetValue(pair.Key, out var count) && count == pair.Value);

        private static Dictionary<string, string> ManifestResourceValues(string culture)
        {
            var values = new Dictionary<string, string>(StringComparer.Ordinal);
            var assembly = string.IsNullOrEmpty(culture)
                ? typeof(L).Assembly
                : typeof(L).Assembly.GetSatelliteAssembly(CultureInfo.GetCultureInfo(culture));
            string name = "CashRegister.UiStrings" +
                (string.IsNullOrEmpty(culture) ? "" : "." + culture) + ".resources";
            using Stream stream = assembly.GetManifestResourceStream(name)
                ?? throw new InvalidOperationException("Missing resource: " + name);
            using var reader = new ResourceReader(stream);
            foreach (System.Collections.DictionaryEntry item in reader)
            {
                if (item.Key is string key && item.Value is string value) values[key] = value;
            }
            return values;
        }

        private static HashSet<string> ManifestResourceKeys(string culture)
            => new(ManifestResourceValues(culture).Keys, StringComparer.Ordinal);

        /// <summary>
        /// 2026-11-20：poll 下发 attempts/copies 两个独立字段，agent 不得混用。
        /// 用服务端真实 camelCase 响应形状反序列化验证契约。
        /// </summary>
        private static void TestPollAttemptsCopiesContract()
        {
            const string json = "{\"success\":true,\"data\":{\"tasks\":[{\"id\":901,\"route\":\"net\","
                + "\"ip\":\"192.0.2.10\",\"port\":9100,\"docType\":\"make\",\"payload\":\"\","
                + "\"copies\":2,\"attempts\":3,\"payloadFormat\":\"escpos_raw\",\"payloadVersion\":1}],"
                + "\"probe\":[]}}";
            var resp = JsonSerializer.Deserialize<PrintTaskPollResponse>(
                json, new JsonSerializerOptions(JsonSerializerDefaults.Web));
            var t = resp?.Data?.Tasks?.FirstOrDefault();
            Check("poll JSON attempts/copies 独立反序列化",
                t != null && t.Attempts == 3 && t.Copies == 2,
                $"attempts={t?.Attempts} copies={t?.Copies}");
        }

        private static void TestReceiptJsonDeserialization()
        {
            var dto = JsonSerializer.Deserialize<ReceiptDto>(KitchenJson, PrintLedger.JsonOpts);

            Check("V-1 反序列化不为 null", dto != null);
            if (dto == null) return;

            Check("V-1 schemaVersion==1", dto.SchemaVersion == 1, "got " + dto.SchemaVersion);
            Check("V-1 docType/docTitle 非空", dto.DocType == "make" && dto.Title == "制作单",
                dto.DocType + "/" + dto.Title);
            Check("V-1 orderNo/tableNo 映射", dto.OrderNo == "20261027001" && dto.TableNo == "A12",
                dto.OrderNo + "/" + dto.TableNo);
            Check("V-1 meta 真实值", dto.Meta.Count == 1 && dto.Meta[0].Label == "时间"
                && dto.Meta[0].Value == "2026-10-27 17:00:00");
            Check("V-1 items 非空且 qty>0", dto.Items.Count == 1 && dto.Items[0].Qty > 0,
                "qty=" + (dto.Items.Count > 0 ? dto.Items[0].Qty : 0));
            if (dto.Items.Count > 0)
            {
                var it = dto.Items[0];
                double expect = Math.Round(it.Price * it.Qty, 2);
                Check("V-1 amount==round(price×qty,2)", Math.Abs(it.Amount - expect) < 0.005,
                    $"amount={it.Amount} expect={expect}");
                Check("V-1 规格/加料/做法/备注映射", it.Spec == "大份·微辣" && it.Addon == "加蛋"
                    && it.Taste == "不要香菜" && it.Note == "不要葱");
            }
            Check("V-1 后厨类 summary 为空", dto.Summary.Count == 0);
            Check("V-1 printedAt 非空", !string.IsNullOrWhiteSpace(dto.PrintedAt), dto.PrintedAt);

            var settle = JsonSerializer.Deserialize<ReceiptDto>(SettleJson, PrintLedger.JsonOpts);
            Check("V-1b 结账单 meta 两行", settle != null && settle.Meta.Count == 2,
                "meta=" + (settle?.Meta.Count ?? -1));
            Check("V-1b summary 合计 9.00", settle != null && settle.Summary.Count == 1
                && settle.Summary[0].Label == "合计" && settle.Summary[0].Value == "9.00");
            Check("V-1b footer/pickupNo 映射", settle != null && settle.Footer == "谢谢光临，欢迎再来！"
                && settle.PickupNo == "021");
        }

        /// <summary>
        /// C49-06：后端明细的 orderId 必须经 C# DTO 反序列化，再由 Form1 同口径 camelCase
        /// 序列化回 WebView；任一环节丢字段，混合催菜都无法按真实订单分区。
        /// </summary>
        private static void TestTableOrderItemOrderIdRoundtrip()
        {
            const string json = "{\"success\":true,\"data\":{\"order\":{\"id\":900}," +
                "\"items\":[{\"id\":77,\"orderId\":901,\"productId\":5,\"name\":\"测试菜\"," +
                "\"qty\":1,\"ticketId\":0}]}}";
            var dto = JsonSerializer.Deserialize<TableOrderDetailResponseDto>(
                json, new JsonSerializerOptions { PropertyNameCaseInsensitive = true });
            Check("C49-06 C# DTO 反序列化保留明细 orderId",
                dto?.Data?.Items.Count == 1 && dto.Data.Items[0].OrderId == 901,
                "orderId=" + (dto?.Data?.Items.FirstOrDefault()?.OrderId ?? -1));

            var webJson = JsonSerializer.Serialize(dto, new JsonSerializerOptions
            {
                PropertyNamingPolicy = JsonNamingPolicy.CamelCase
            });
            using var doc = JsonDocument.Parse(webJson);
            var item = doc.RootElement.GetProperty("data").GetProperty("items")[0];
            Check("C49-06 C# → WebView 序列化仍含 camelCase orderId",
                item.TryGetProperty("orderId", out var oid) && oid.GetInt32() == 901,
                item.ToString());
        }

        // ==================== ② local 载荷禁止 base64 ====================

        private static void TestLocalPayloadRejectsBase64()
        {
            Check("V-2 local 载荷为 JSON 明文", KitchenJson.TrimStart().StartsWith("{"));
            Check("V-2 local+receipt_json 不做 base64", !PrintPayloadGuard.ShouldBase64Decode("local", "receipt_json"));

            bool threw = false;
            try { Convert.FromBase64String(KitchenJson); }
            catch (FormatException) { threw = true; }
            Check("V-2 对 receipt_json 直接 base64 解码会抛异常（故必须先分支）", threw);

            var dto = JsonSerializer.Deserialize<ReceiptDto>(KitchenJson, PrintLedger.JsonOpts);
            Check("V-2 分支后 local 载荷可正常反序列化", dto != null && dto.DocType == "make");
        }

        // ==================== ③ net 载荷 base64 往返 ====================

        private static void TestNetPayloadBase64Roundtrip()
        {
            byte[] raw = { 0x1B, 0x40, 0x41, 0x1B, 0x64, 0x03 };   // ESC @ A ESC d 3
            string b64 = Convert.ToBase64String(raw);
            byte[] back = Convert.FromBase64String(b64);
            Check("V-3 escpos_raw base64 往返一致", raw.SequenceEqual(back), b64);
            Check("V-3 net+escpos_raw 需要 base64", PrintPayloadGuard.ShouldBase64Decode("net", "escpos_raw"));
            Check("V-3 net+receipt_json 非法组合",
                PrintPayloadGuard.FormatError("net", "receipt_json") == "E_PAYLOAD_FORMAT");
            Check("V-3 local+escpos_raw 非法组合",
                PrintPayloadGuard.FormatError("local", "escpos_raw") == "E_PAYLOAD_FORMAT");
            Check("V-3 合法组合返回 null",
                PrintPayloadGuard.FormatError("net", "escpos_raw") == null
                && PrintPayloadGuard.FormatError("local", "receipt_json") == null);
        }

        // ==================== ④ 版本闸门 ====================

        private static void TestPayloadGuard()
        {
            Check("版本 1 支持", PrintPayloadGuard.IsVersionSupported(1));
            Check("版本 0 视为 1（历史行兼容）", PrintPayloadGuard.IsVersionSupported(0));
            Check("版本 2 不支持", !PrintPayloadGuard.IsVersionSupported(2),
                "max=" + PrintPayloadGuard.MaxSupportedPayloadVersion);
        }

        // ==================== ⑤ 渲染路径真实执行（不出纸） ====================

        private static void TestRenderPath()
        {
            try
            {
                var dto = JsonSerializer.Deserialize<ReceiptDto>(SettleJson, PrintLedger.JsonOpts)!;
                using var bmp = new Bitmap(576, 900);
                using var g = Graphics.FromImage(bmp);
                g.Clear(Color.White);
                ReceiptPrinter.RenderContract(g, new RectangleF(0, 0, 576, 900), dto);

                int dark = 0;
                for (int y = 0; y < bmp.Height; y += 4)
                {
                    for (int x = 0; x < bmp.Width; x += 4)
                    {
                        var c = bmp.GetPixel(x, y);
                        if (c.R < 128 && c.G < 128 && c.B < 128) dark++;
                    }
                }
                Check("V-1 渲染路径执行并产生内容像素", dark > 50, "dark(采样)=" + dark);

                var kitchen = JsonSerializer.Deserialize<ReceiptDto>(KitchenJson, PrintLedger.JsonOpts)!;
                using var bmp2 = new Bitmap(576, 900);
                using var g2 = Graphics.FromImage(bmp2);
                g2.Clear(Color.White);
                ReceiptPrinter.RenderContract(g2, new RectangleF(0, 0, 576, 900), kitchen);
                Check("V-1 后厨类渲染无异常", true);
            }
            catch (Exception ex)
            {
                Check("V-1 渲染路径执行", false, ex.GetType().Name + ": " + ex.Message);
            }
        }

        // ==================== ⑥ 台账：intent→done 原子落盘 ====================

        private static void TestLedgerAtomicity()
        {
            string path = NewLedgerPath();
            WithLedger(path, () =>
            {
                Check("台账写入前无文件", !File.Exists(path));

                bool intentOk = PrintLedger.WriteIntent(101, 1, "MC-TEST", "make");
                var e1 = PrintLedger.Check(101);
                Check("R-8.1 首建（File.Move）写 intent",
                    intentOk && e1.State != LedgerState.Unreadable
                    && e1.Entry != null && e1.Entry.ExecState == PrintLedger.StateIntent);
                Check("R-8.1 .tmp 已清除", !File.Exists(path + ".tmp"));

                bool doneOk = PrintLedger.WriteDone(101);
                var e2 = PrintLedger.Check(101);
                Check("R-8.2 已存在（File.Replace）写 done",
                    doneOk && e2.Entry != null && e2.Entry.ExecState == PrintLedger.StateDone);
                Check("R-8.2 .tmp 已清除", !File.Exists(path + ".tmp"));

                string json = File.ReadAllText(path);
                var list = PrintLedger.SnapshotEntries();
                Check("台账 JSON 可回读且 camelCase",
                    json.Contains("\"entries\"") && list.Count == 1 && list[0].TaskId == 101, json);
                Check("台账仅一条（重认领判重依据）", list.Count(e => e.TaskId == 101) == 1);

                bool doneAgain = PrintLedger.WriteDone(101);
                Check("WriteDone 幂等", doneAgain
                    && PrintLedger.Check(101).Entry!.ExecState == PrintLedger.StateDone);
            });
        }

        // ==================== ⑦ 台账：超租约 intent 对账 ====================

        private static void TestLedgerStaleIntents()
        {
            string path = NewLedgerPath();
            WithLedger(path, () =>
            {
                PrintLedger.WriteIntent(201, 1, "MC-TEST", "make");
                PrintLedger.WriteDone(201);
                PrintLedger.WriteIntent(202, 1, "MC-TEST", "make");
                PrintLedger.SetUpdatedAt(202, DateTime.Now.AddMinutes(-2));

                var stale = PrintLedger.StaleIntents(TimeSpan.FromSeconds(60));
                Check("T-33 超租约 intent 被识别", stale.Contains(202L), "stale=" + string.Join(",", stale));
                Check("T-33 已完成任务不参与对账", !stale.Contains(201L));
            });
        }

        // ==================== ⑧ 台账不可写 ====================

        private static void TestLedgerFailureSemantics()
        {
            string badPath = Path.GetTempPath().TrimEnd('\\', '/');   // 指向目录 → 必然写失败
            Environment.SetEnvironmentVariable("PRINT_LEDGER_PATH", badPath);
            try
            {
                bool intentOk = PrintLedger.WriteIntent(301, 1, "MC-TEST", "make");
                Check("R-8.4 台账不可写时 intent 返回 false（调用方禁止打印）", !intentOk);
                bool doneOk = PrintLedger.WriteDone(301);
                Check("R-8.4 台账不可写时 done 返回 false（调用方必须 ack uncertain）", !doneOk);
            }
            finally
            {
                Environment.SetEnvironmentVariable("PRINT_LEDGER_PATH", null);
                try { string stray = badPath + ".tmp"; if (File.Exists(stray)) File.Delete(stray); } catch { }
            }
        }

        // ==================== ⑨ C44-01：损坏 JSON fail-closed ====================

        private static void TestLedgerCorruptJsonFailClosed()
        {
            string path = NewLedgerPath();
            const string corrupt = "{ this is not a ledger ";
            File.WriteAllText(path, corrupt);
            WithLedger(path, () =>
            {
                var look = PrintLedger.Check(401);
                Check("C44-01 损坏 JSON → State=Unreadable", look.State == LedgerState.Unreadable,
                    look.State + " / " + look.Error);
                Check("C44-01 损坏 JSON 不得返回空台账（Entry 为 null 且 IsUnreadable）",
                    look.IsUnreadable && look.Entry == null);
                Check("C44-01 损坏时 WriteIntent 返回 false（fail-closed）",
                    !PrintLedger.WriteIntent(401, 1, "MC-TEST", "make"));
                Check("C44-01 损坏时 WriteDone 返回 false",
                    !PrintLedger.WriteDone(401));
                Check("C44-01 损坏文件被原样保留（不覆盖、不清空）",
                    File.ReadAllText(path) == corrupt, File.ReadAllText(path));
                Check("C44-01 损坏时对账返回空且不抛异常",
                    PrintLedger.StaleIntents(TimeSpan.FromSeconds(1)).Count == 0);
                Check("C44-01 损坏时未产生 .tmp 残留", !File.Exists(path + ".tmp"));
            });
        }

        // ==================== ⑩ C44-01：台账不可读（独占句柄）fail-closed ====================

        private static void TestLedgerUnreadableFailClosed()
        {
            string path = NewLedgerPath();
            WithLedger(path, () =>
            {
                PrintLedger.WriteIntent(402, 1, "MC-TEST", "make");   // 先写一条合法台账

                // 独占打开（FileShare.None）→ 任何读取都会 IOException（真实「不可读」场景）
                using (var hold = new FileStream(path, FileMode.Open, FileAccess.ReadWrite, FileShare.None))
                {
                    var look = PrintLedger.Check(402);
                    Check("C44-01 文件被独占占用 → State=Unreadable", look.State == LedgerState.Unreadable,
                        look.State + " / " + look.Error);
                    Check("C44-01 不可读时 WriteIntent 返回 false（禁止覆盖）",
                        !PrintLedger.WriteIntent(403, 1, "MC-TEST", "make"));
                }

                // 释放后仍可读，说明前面没把文件写坏
                var after = PrintLedger.Check(402);
                Check("C44-01 不可读期间未破坏文件（释放后仍可读）",
                    after.State == LedgerState.Ok && after.Entry != null
                    && after.Entry.ExecState == PrintLedger.StateIntent);
            });
        }

        // ==================== ⑪ C44-01：空文件才允许视为空台账 ====================

        private static void TestLedgerEmptyFileIsNotCorrupt()
        {
            string path = NewLedgerPath();
            File.WriteAllText(path, "");
            WithLedger(path, () =>
            {
                var look = PrintLedger.Check(501);
                Check("C44-01 空文件 → 不是 Unreadable（视为空台账）",
                    look.State != LedgerState.Unreadable && look.Entry == null, look.State.ToString());
                Check("C44-01 空文件可正常写入 intent",
                    PrintLedger.WriteIntent(501, 1, "MC-TEST", "make")
                    && PrintLedger.Check(501).Entry!.ExecState == PrintLedger.StateIntent);
            });
        }

        // ==================== 台账审计：Attempt 与 Copies 分开 ====================

        private static void TestLedgerAttemptAndCopies()
        {
            string path = NewLedgerPath();
            WithLedger(path, () =>
            {
                bool ok = PrintLedger.WriteIntent(551, 2, "MC-TEST", "make", 3);
                var e = PrintLedger.Check(551).Entry;
                Check("台账 Attempt 记录认领次数、Copies 单独记录份数",
                    ok && e != null && e.Attempt == 2 && e.Copies == 3,
                    $"attempt={e?.Attempt} copies={e?.Copies}");

                string json = File.ReadAllText(path);
                Check("台账 JSON 同时落 attempt 与 copies",
                    json.Contains("\"attempt\":2") && json.Contains("\"copies\":3"), json);

                PrintLedger.WriteIntent(552, 1, "MC-TEST", "make");
                var def = PrintLedger.Check(552).Entry;
                Check("台账缺省 copies=1（兼容旧调用）",
                    def != null && def.Attempt == 1 && def.Copies == 1,
                    $"attempt={def?.Attempt} copies={def?.Copies}");
            });
        }

        // ==================== ⑫ C44-02：零字节确定失败 → retry 态 ====================

        private static void TestLedgerRetryState()
        {
            string path = NewLedgerPath();
            WithLedger(path, () =>
            {
                PrintLedger.WriteIntent(601, 1, "MC-TEST", "make");
                bool ok = PrintLedger.MarkRetryable(601, "E_NET_UNREACHABLE", "连接被拒绝");
                var e = PrintLedger.Check(601).Entry;
                Check("C44-02 MarkRetryable → 台账状态 retry（不再挡重试）",
                    ok && e != null && e.ExecState == PrintLedger.StateRetry, e?.ExecState ?? "null");
                Check("C44-02 retry 态记录 error_code", e != null && e.ErrorCode == "E_NET_UNREACHABLE",
                    e?.ErrorCode ?? "");
                Check("C44-02 retry 态不参与 intent 对账（不会被误判 uncertain）",
                    !PrintLedger.StaleIntents(TimeSpan.Zero).Contains(601L));
                Check("C44-02 retry 态可再次写 intent（重试路径通畅）",
                    PrintLedger.WriteIntent(601, 2, "MC-TEST", "make")
                    && PrintLedger.Check(601).Entry!.ExecState == PrintLedger.StateIntent);
            });
        }

        // ==================== PrintAgent 集成测试（C44-07） ====================

        private static PrintTaskItem NetTask(long id, string? payloadB64 = null, int version = 1,
                                             string fmt = "escpos_raw")
            => new()
            {
                Id = (int)id,
                Route = "net",
                Ip = "127.0.0.1",
                Port = 9100,
                DocType = "make",
                Payload = payloadB64 ?? Convert.ToBase64String(new byte[] { 0x1B, 0x40, 0x41, 0x1B, 0x64, 0x03 }),
                PayloadFormat = fmt,
                PayloadVersion = version,
                Copies = 1,
            };

        private static PrintTaskItem LocalTask(long id, string json, string localName)
            => new()
            {
                Id = (int)id,
                Route = "local",
                DocType = "make",
                LocalName = localName,
                Payload = json,
                PayloadFormat = "receipt_json",
                PayloadVersion = 1,
                Copies = 1,
            };

        private static PrintAgent NewAgent(IPrintAgentApi api, IPrintTransport transport, IPrintLedgerStore ledger)
            => PrintAgent.CreateForTest(api, transport, ledger);

        private static void Tick(PrintAgent agent) => agent.TickOnceAsync().GetAwaiter().GetResult();

        private static PrintAckResult AckOf(FakeApi api, long id)
            => api.LastAck.FirstOrDefault(r => r.Id == id) ?? new PrintAckResult { Id = id, ExecState = "(missing)" };

        private static void TestAgentVersionGate()
        {
            string path = NewLedgerPath();
            WithLedger(path, () =>
            {
                var api = new FakeApi();
                var tx = new FakeTransport();
                api.QueueTask(NetTask(701, version: 2));
                Tick(NewAgent(api, tx, FilePrintLedgerStore.Instance));

                var a = AckOf(api, 701);
                Check("C44-07 执行顺序①：版本不支持 → ack failed E_PAYLOAD_VERSION",
                    a.ExecState == "failed" && a.ErrorCode == "E_PAYLOAD_VERSION", a.ExecState + "/" + a.ErrorCode);
                Check("C44-07 版本闸门零字节不打印", tx.Calls == 0, "transport calls=" + tx.Calls);
                Check("C44-07 版本闸门不写本地台账、不上报 intent",
                    PrintLedger.Check(701).Entry == null && api.IntentIds.Count == 0);
            });
        }

        /// <summary>
        /// 2026-11-20 审计修复：台账 attempt 必须取服务端 attempts，不能再用 copies 冒充。
        /// </summary>
        private static void TestAgentIntentAuditFields()
        {
            var ledger = new FaultyLedger();
            var api = new FakeApi();
            var tx = new FakeTransport();
            var task = NetTask(730);
            task.Attempts = 2;
            task.Copies = 3;
            api.QueueTask(task);
            Tick(NewAgent(api, tx, ledger));
            Check("C44 台账 intent 使用任务 attempts/copies（不混用）",
                ledger.LastIntentAttempt == 2 && ledger.LastIntentCopies == 3,
                $"attempt={ledger.LastIntentAttempt} copies={ledger.LastIntentCopies}");
        }

        private static void TestAgentLedgerDoneSkipsPrint()
        {
            string path = NewLedgerPath();
            WithLedger(path, () =>
            {
                PrintLedger.WriteDone(702);                     // 上次已成功出纸
                var api = new FakeApi();
                var tx = new FakeTransport();
                api.QueueTask(NetTask(702));
                Tick(NewAgent(api, tx, FilePrintLedgerStore.Instance));

                var a = AckOf(api, 702);
                Check("C44-07 台账 done → 直接 ack done（R-8.5 不重复出纸）",
                    a.Ok && a.ExecState == "done", a.ExecState + "/" + a.ErrorCode);
                Check("C44-07 台账 done 时不投递、不重报 intent",
                    tx.Calls == 0 && api.IntentIds.Count == 0, "tx=" + tx.Calls);
            });
        }

        private static void TestAgentLedgerIntentBlocks()
        {
            string path = NewLedgerPath();
            WithLedger(path, () =>
            {
                PrintLedger.WriteIntent(703, 1, "MC-TEST", "make");   // 上次执行中断
                var api = new FakeApi();
                var tx = new FakeTransport();
                api.QueueTask(NetTask(703));
                Tick(NewAgent(api, tx, FilePrintLedgerStore.Instance));

                var a = AckOf(api, 703);
                Check("C44-07 台账 intent → ack uncertain E_INTENT_NO_DONE（T-33 不重打）",
                    a.ExecState == "uncertain" && a.ErrorCode == "E_INTENT_NO_DONE",
                    a.ExecState + "/" + a.ErrorCode);
                Check("C44-07 台账 intent 时零字节", tx.Calls == 0, "tx=" + tx.Calls);
            });
        }

        /// <summary>C44-02 端到端：首次连接拒绝（零字节）→ 退避后第二次真正出纸</summary>
        private static void TestAgentConnectFailureThenRetrySucceeds()
        {
            string path = NewLedgerPath();
            WithLedger(path, () =>
            {
                var api = new FakeApi();
                var tx = new FakeTransport { NextError = new PrintConnectException("连接 127.0.0.1:9100 失败：拒绝") };

                // 第 1 轮：连接被拒（零字节）
                api.QueueTask(NetTask(704));
                Tick(NewAgent(api, tx, FilePrintLedgerStore.Instance));
                var a1 = AckOf(api, 704);
                Check("C44-02 首次连接拒绝 → ack failed E_NET_UNREACHABLE",
                    a1.ExecState == "failed" && a1.ErrorCode == "E_NET_UNREACHABLE",
                    a1.ExecState + "/" + a1.ErrorCode);
                Check("C44-02 零字节失败后台账不再是 intent（改为 retry）",
                    PrintLedger.Check(704).Entry?.ExecState == PrintLedger.StateRetry,
                    PrintLedger.Check(704).Entry?.ExecState ?? "null");

                // 第 2 轮：后端退避到期重新下发（attempts=2）→ 必须真正出纸
                api.QueueTask(NetTask(704));
                Tick(NewAgent(api, tx, FilePrintLedgerStore.Instance));
                var a2 = AckOf(api, 704);
                Check("C44-02 第二次下发 → ack done（真正出纸）",
                    a2.Ok && a2.ExecState == "done", a2.ExecState + "/" + a2.ErrorCode);
                Check("C44-02 第二次确有字节写出", tx.BytesWritten > 0, "bytes=" + tx.BytesWritten);
                Check("C44-02 两轮都上报了服务端 intent（重试不是空转）",
                    api.IntentIds.Count == 2 && api.IntentIds.All(x => x == 704),
                    "intents=" + string.Join(",", api.IntentIds));
                Check("C44-02 成功后台账 done",
                    PrintLedger.Check(704).Entry?.ExecState == PrintLedger.StateDone);
            });
        }

        private static void TestAgentNonRetryableCodes()
        {
            string path = NewLedgerPath();
            WithLedger(path, () =>
            {
                var api = new FakeApi();
                var tx = new FakeTransport();
                // 同一轮下发四条：① net + receipt_json（格式与路由不匹配）
                //                ② net + 非 base64 载荷
                //                ③ local 缺打印机名
                //                ④ local + 坏 JSON
                api.QueueTask(
                    NetTask(711, fmt: "receipt_json"),
                    NetTask(712, payloadB64: "这不是base64!!"),
                    LocalTask(713, KitchenJson, ""),
                    LocalTask(714, "{ broken", "测试打印机"));

                Tick(NewAgent(api, tx, FilePrintLedgerStore.Instance));

                Check("C44-03 格式/路由不匹配 → failed E_PAYLOAD_FORMAT",
                    AckOf(api, 711).ExecState == "failed" && AckOf(api, 711).ErrorCode == "E_PAYLOAD_FORMAT",
                    AckOf(api, 711).ErrorCode);
                Check("C44-03 非法 base64 → failed E_PAYLOAD_FORMAT",
                    AckOf(api, 712).ExecState == "failed" && AckOf(api, 712).ErrorCode == "E_PAYLOAD_FORMAT",
                    AckOf(api, 712).ErrorCode);
                Check("C44-03 local 缺打印机 → failed E_LOCAL_NO_PRINTER",
                    AckOf(api, 713).ExecState == "failed" && AckOf(api, 713).ErrorCode == "E_LOCAL_NO_PRINTER",
                    AckOf(api, 713).ErrorCode);
                Check("C44-03 receipt_json 损坏 → failed E_PAYLOAD_FORMAT",
                    AckOf(api, 714).ExecState == "failed" && AckOf(api, 714).ErrorCode == "E_PAYLOAD_FORMAT",
                    AckOf(api, 714).ErrorCode);
                Check("C44-03 上述四种全部零字节（未触达传输/驱动）", tx.Calls == 0, "tx=" + tx.Calls);
                Check("C44-03 零字节失败后台账均为 retry（不残留 intent）",
                    new[] { 711L, 712L, 713L, 714L }.All(id =>
                        PrintLedger.Check(id).Entry?.ExecState == PrintLedger.StateRetry));
            });
        }

        private static void TestAgentUncertainAfterWriteKeepsIntent()
        {
            string path = NewLedgerPath();
            WithLedger(path, () =>
            {
                var api = new FakeApi();
                // 连接已建立后中断：可能已写字节 → 必须 uncertain 且保留 intent
                var tx = new FakeTransport { NextError = new IOException("对端重置连接（写入过程中）") };
                api.QueueTask(NetTask(721));
                Tick(NewAgent(api, tx, FilePrintLedgerStore.Instance));

                var a1 = AckOf(api, 721);
                Check("C44-07 连接后中断 → ack uncertain E_AGENT_WRITE_UNCERTAIN",
                    a1.ExecState == "uncertain" && a1.ErrorCode == "E_AGENT_WRITE_UNCERTAIN",
                    a1.ExecState + "/" + a1.ErrorCode);
                Check("C45-02 不确定结局在 ack 确认后落为 uncertain 终态（不再反复命中 intent 对账）",
                    PrintLedger.Check(721).Entry?.ExecState == PrintLedger.StateUncertain,
                    PrintLedger.Check(721).Entry?.ExecState ?? "null");

                // 再次下发（服务端不会，但人工重置后可能）：仍不得出纸
                api.QueueTask(NetTask(721));
                Tick(NewAgent(api, tx, FilePrintLedgerStore.Instance));
                var a2 = AckOf(api, 721);
                Check("C44-07 重下发时按台账拦截为 uncertain（E_ALREADY_UNCERTAIN）",
                    a2.ExecState == "uncertain" && a2.ErrorCode == "E_ALREADY_UNCERTAIN", a2.ErrorCode);
                Check("C44-07 拦截后投递次数未增加", tx.Calls == 1, "tx=" + tx.Calls);
            });
        }

        private static void TestAgentCorruptLedgerFailClosed()
        {
            string path = NewLedgerPath();
            const string corrupt = "{ corrupted ledger ...";
            File.WriteAllText(path, corrupt);
            WithLedger(path, () =>
            {
                var api = new FakeApi();
                var tx = new FakeTransport();
                api.QueueTask(NetTask(731));
                Tick(NewAgent(api, tx, FilePrintLedgerStore.Instance));

                var a = AckOf(api, 731);
                Check("C44-01 agent：损坏台账 → ack uncertain E_LEDGER_READ_FAILED",
                    a.ExecState == "uncertain" && a.ErrorCode == "E_LEDGER_READ_FAILED",
                    a.ExecState + "/" + a.ErrorCode);
                Check("C44-01 agent：损坏台账零字节不打印", tx.Calls == 0, "tx=" + tx.Calls);
                Check("C44-01 agent：不上报 intent（无台账不执行）", api.IntentIds.Count == 0);
                Check("C44-01 agent：损坏文件原样保留", File.ReadAllText(path) == corrupt);
            });
        }

        private static void TestAgentUnreadableLedgerFailClosed()
        {
            string path = NewLedgerPath();
            WithLedger(path, () =>
            {
                PrintLedger.WriteIntent(732, 1, "MC-OTHER", "make");
                var api = new FakeApi();
                var tx = new FakeTransport();
                api.QueueTask(NetTask(732));

                using (var hold = new FileStream(path, FileMode.Open, FileAccess.ReadWrite, FileShare.None))
                {
                    Tick(NewAgent(api, tx, FilePrintLedgerStore.Instance));
                    var a = AckOf(api, 732);
                    Check("C44-01 agent：台账不可读 → ack uncertain E_LEDGER_READ_FAILED",
                        a.ExecState == "uncertain" && a.ErrorCode == "E_LEDGER_READ_FAILED", a.ErrorCode);
                    Check("C44-01 agent：台账不可读零字节", tx.Calls == 0, "tx=" + tx.Calls);
                }
            });
        }

        private static void TestAgentEmptyLedgerIsNotCorrupt()
        {
            string path = NewLedgerPath();
            File.WriteAllText(path, "");
            WithLedger(path, () =>
            {
                var api = new FakeApi();
                var tx = new FakeTransport();
                api.QueueTask(NetTask(733));
                Tick(NewAgent(api, tx, FilePrintLedgerStore.Instance));
                var a = AckOf(api, 733);
                Check("C44-01 agent：空台账照常打印（不是 fail-closed）",
                    a.Ok && a.ExecState == "done" && tx.BytesWritten > 0, a.ExecState + "/" + tx.BytesWritten);
            });
        }

        private static void TestAgentStaleIntentReconciled()
        {
            string path = NewLedgerPath();
            WithLedger(path, () =>
            {
                // 造一条超租约 intent（上一轮 ack 丢失 / 进程崩溃）
                PrintLedger.WriteIntent(741, 1, "MC-TEST", "make");
                PrintLedger.SetUpdatedAt(741, DateTime.Now.AddMinutes(-5));

                var api = new FakeApi();     // 本轮 poll 无任务
                var tx = new FakeTransport();
                Tick(NewAgent(api, tx, FilePrintLedgerStore.Instance));

                var a = AckOf(api, 741);
                Check("C44-07 ack 丢失对账：超租约 intent → ack uncertain E_INTENT_NO_DONE",
                    a.ExecState == "uncertain" && a.ErrorCode == "E_INTENT_NO_DONE",
                    a.ExecState + "/" + a.ErrorCode);
                Check("C44-07 对账不触发任何投递", tx.Calls == 0, "tx=" + tx.Calls);
            });
        }

        private static void TestAgentDoneWriteFailure()
        {
            var api = new FakeApi();
            var tx = new FakeTransport();
            var ledger = new FaultyLedger { FailDone = true };
            api.QueueTask(NetTask(751));
            Tick(NewAgent(api, tx, ledger));

            var a = AckOf(api, 751);
            Check("R-8.4 done 落盘失败 → ack uncertain E_LEDGER_DONE_FAILED",
                a.ExecState == "uncertain" && a.ErrorCode == "E_LEDGER_DONE_FAILED", a.ErrorCode);
            Check("R-8.4 done 落盘失败时字节确实已写出（因此只能 uncertain）",
                tx.BytesWritten > 0, "bytes=" + tx.BytesWritten);
        }

        private static void TestAgentIntentWriteFailure()
        {
            var api = new FakeApi();
            var tx = new FakeTransport();
            var ledger = new FaultyLedger { FailIntent = true };
            api.QueueTask(NetTask(752));
            Tick(NewAgent(api, tx, ledger));

            var a = AckOf(api, 752);
            Check("C44-07 台账 intent 落盘失败 → ack failed E_LEDGER_INTENT_FAILED",
                a.ExecState == "failed" && a.ErrorCode == "E_LEDGER_INTENT_FAILED", a.ErrorCode);
            Check("C44-07 台账不可写时零字节不打印", tx.Calls == 0, "tx=" + tx.Calls);
        }

        /// <summary>
        /// C47-01 补充：intent 上报遇到**传输层异常**（InvalidOperationException 模拟「ApiClient 未就绪」）
        /// 属于「无法判定」，按 §8.4.2 降级继续打印（明确 4xx 拒绝才零字节终止）。
        /// </summary>
        private static void TestAgentIntentReportFailureStillPrints()
        {
            string path = NewLedgerPath();
            WithLedger(path, () =>
            {
                var api = new FakeApi { IntentThrows = true };
                var tx = new FakeTransport();
                api.QueueTask(NetTask(753));
                Tick(NewAgent(api, tx, FilePrintLedgerStore.Instance));

                var a = AckOf(api, 753);
                Check("C47-01 intent 传输失败（无法判定）不阻断打印（台账已 intent 兜底）",
                    a.Ok && a.ExecState == "done" && tx.BytesWritten > 0, a.ExecState);
            });
        }

        // ==================== C45-01/C45-02：待确认 ack outbox ====================

        private static void TestLedgerAckOutbox()
        {
            string path = NewLedgerPath();
            WithLedger(path, () =>
            {
                Check("C45-01 初始无待确认 ack", PrintLedger.PendingAcks(10).Count == 0);

                bool doneOk = PrintLedger.WriteDone(801);
                var acks = PrintLedger.PendingAcks(10);
                Check("C45-01 WriteDone 同一次落盘登记 done 待确认 ack",
                    doneOk && acks.Count == 1 && acks[0].TaskId == 801 && acks[0].ExecState == "done",
                    string.Join(",", acks.Select(a => a.TaskId + ":" + a.ExecState)));

                PrintLedger.QueueAck(801, "done", "", "");
                Check("C45-01 同一 taskId 重复入队只保留一条（去重）",
                    PrintLedger.PendingAcks(10).Count == 1);

                Check("C45-01 QueueAck(failed) 保留 errorCode",
                    PrintLedger.QueueAck(802, "failed", "E_NET_UNREACHABLE", "连接被拒绝")
                    && PrintLedger.PendingAcks(10).Any(a => a.TaskId == 802
                        && a.ErrorCode == "E_NET_UNREACHABLE" && a.Error == "连接被拒绝"));

                Check("C45-01 ConfirmAck 移出待发集",
                    PrintLedger.ConfirmAck(801)
                    && PrintLedger.PendingAcks(10).All(a => a.TaskId != 801));
                Check("C45-01 重复 ConfirmAck 幂等（无待发项返回 false）", !PrintLedger.ConfirmAck(801));
                Check("C45-01 done 确认后台账仍为 done",
                    PrintLedger.Check(801).Entry?.ExecState == PrintLedger.StateDone);
                Check("C45-01 done 确认记录 AckConfirmedAt",
                    PrintLedger.Check(801).Entry?.AckConfirmedAt != default);

                // 待确认 ack 与台账同文件：重开进程（重新 Set 环境变量）后仍在
                Check("C45-01 待确认 ack 已持久化（跨进程可见）",
                    PrintLedger.SnapshotAcks().Any(a => a.TaskId == 802));
            });
        }

        /// <summary>C45-01：v1 台账（根为数组）必须仍可读，不能因升级丢历史</summary>
        private static void TestLedgerLegacyV1File()
        {
            string path = NewLedgerPath();
            File.WriteAllText(path, "[{\"taskId\":9,\"execState\":\"done\",\"attempt\":1}]");
            WithLedger(path, () =>
            {
                var look = PrintLedger.Check(9);
                Check("C45-01 v1 数组台账仍可读（升级不丢历史）",
                    look.State == LedgerState.Ok && look.Entry?.ExecState == PrintLedger.StateDone,
                    look.State.ToString());
                Check("C45-01 v1 台账无待确认 ack", PrintLedger.PendingAcks(10).Count == 0);

                PrintLedger.WriteDone(10);
                Check("C45-01 升级写入后历史条目保留",
                    PrintLedger.SnapshotEntries().Count == 2 && PrintLedger.Check(9).Entry != null,
                    "entries=" + PrintLedger.SnapshotEntries().Count);
            });
        }

        /// <summary>C45-01：done 已出纸 → ack 失败 → 下一 tick 补发 done（不重打、不等离线回收）</summary>
        private static void TestAgentDoneAckLossResent()
        {
            string path = NewLedgerPath();
            WithLedger(path, () =>
            {
                var api = new FakeApi { AckFailTimes = 1 };
                var tx = new FakeTransport();
                api.QueueTask(NetTask(901));

                Tick(NewAgent(api, tx, FilePrintLedgerStore.Instance));
                Check("C45-01 第 1 轮 ack 抛错被捕获（不冒泡到 Tick）",
                    api.AckCalls == 1 && api.AckBatches.Count == 0,
                    "calls=" + api.AckCalls + " ok=" + api.AckBatches.Count);
                Check("C45-01 已出纸且台账写 done",
                    tx.BytesWritten > 0
                    && PrintLedger.Check(901).Entry?.ExecState == PrintLedger.StateDone);
                Check("C45-01 done 结局留在待确认 outbox",
                    PrintLedger.PendingAcks(10).Any(a => a.TaskId == 901 && a.ExecState == "done"),
                    string.Join(",", PrintLedger.PendingAcks(10).Select(a => a.TaskId + ":" + a.ExecState)));

                Tick(NewAgent(api, tx, FilePrintLedgerStore.Instance));   // 本轮 poll 无任务
                var a2 = AckOf(api, 901);
                Check("C45-01 第 2 轮补发 done ack",
                    api.AckCalls == 2 && a2.ExecState == "done" && a2.Ok,
                    a2.ExecState + " calls=" + api.AckCalls);
                Check("C45-01 补发成功后 outbox 清空", PrintLedger.PendingAcks(10).Count == 0);
                Check("C45-01 补发不重新打印", tx.Calls == 1, "tx=" + tx.Calls);

                Tick(NewAgent(api, tx, FilePrintLedgerStore.Instance));
                Check("C45-01 已确认后不再重复发送", api.AckCalls == 2, "calls=" + api.AckCalls);
            });
        }

        /// <summary>C45-05：failed ack 丢失后补发（且不破坏 retry 态）</summary>
        private static void TestAgentFailedAckLossResent()
        {
            string path = NewLedgerPath();
            WithLedger(path, () =>
            {
                var api = new FakeApi { AckFailTimes = 1 };
                var tx = new FakeTransport { NextError = new PrintConnectException("连接被拒绝") };
                api.QueueTask(NetTask(911));
                Tick(NewAgent(api, tx, FilePrintLedgerStore.Instance));

                Check("C45-05 failed 结局留在待确认 outbox",
                    PrintLedger.PendingAcks(10).Any(a => a.TaskId == 911 && a.ExecState == "failed"
                        && a.ErrorCode == "E_NET_UNREACHABLE"),
                    string.Join(",", PrintLedger.PendingAcks(10).Select(a => a.TaskId + ":" + a.ExecState)));

                Tick(NewAgent(api, tx, FilePrintLedgerStore.Instance));
                var a = AckOf(api, 911);
                Check("C45-05 failed ack 丢失后补发（errorCode 保留）",
                    api.AckCalls == 2 && a.ExecState == "failed" && a.ErrorCode == "E_NET_UNREACHABLE",
                    a.ExecState + "/" + a.ErrorCode);
                Check("C45-05 补发 failed 后 outbox 清空", PrintLedger.PendingAcks(10).Count == 0);
                Check("C45-05 failed 补发不改变台账 retry（重试路径仍通畅）",
                    PrintLedger.Check(911).Entry?.ExecState == PrintLedger.StateRetry,
                    PrintLedger.Check(911).Entry?.ExecState ?? "null");
            });
        }

        /// <summary>C45-02：stale-intent 的 uncertain ack 只成功发送一次，且失败下轮重发</summary>
        private static void TestAgentUncertainAckLossResentOnce()
        {
            string path = NewLedgerPath();
            WithLedger(path, () =>
            {
                PrintLedger.WriteIntent(921, 1, "MC-TEST", "make");
                PrintLedger.SetUpdatedAt(921, DateTime.Now.AddMinutes(-5));

                var api = new FakeApi { AckFailTimes = 1 };
                var tx = new FakeTransport();
                Tick(NewAgent(api, tx, FilePrintLedgerStore.Instance));

                Check("C45-02 第 1 轮 uncertain ack 失败",
                    api.AckCalls == 1 && api.AckBatches.Count == 0, "calls=" + api.AckCalls);
                Check("C45-02 uncertain 结局留在 outbox",
                    PrintLedger.PendingAcks(10).Any(a => a.TaskId == 921 && a.ExecState == "uncertain"));
                Check("C45-02 ack 未成功时台账仍是 intent（对账不被吞掉）",
                    PrintLedger.Check(921).Entry?.ExecState == PrintLedger.StateIntent);

                Tick(NewAgent(api, tx, FilePrintLedgerStore.Instance));
                Check("C45-02 第 2 轮补发 uncertain",
                    api.AckCalls == 2 && AckOf(api, 921).ExecState == "uncertain",
                    AckOf(api, 921).ExecState);
                Check("C45-02 ack 成功后 outbox 清空", PrintLedger.PendingAcks(10).Count == 0);
                Check("C45-02 ack 成功后台账转 uncertain 终态",
                    PrintLedger.Check(921).Entry?.ExecState == PrintLedger.StateUncertain,
                    PrintLedger.Check(921).Entry?.ExecState ?? "null");

                Tick(NewAgent(api, tx, FilePrintLedgerStore.Instance));
                Check("C45-02 已确认的 uncertain 不再每 3 秒重复上报",
                    api.AckCalls == 2 && api.AckBatches.Count == 1,
                    "calls=" + api.AckCalls + " ok=" + api.AckBatches.Count);
            });
        }

        /// <summary>C45-05：多任务批量 ack 失败后，顺序恢复且不重复</summary>
        private static void TestAgentMultiTaskAckFailureOrderRestored()
        {
            string path = NewLedgerPath();
            WithLedger(path, () =>
            {
                var api = new FakeApi { AckFailTimes = 1 };
                var tx = new FakeTransport();
                api.QueueTask(NetTask(931), NetTask(932), NetTask(933));
                Tick(NewAgent(api, tx, FilePrintLedgerStore.Instance));

                Check("C45-05 三个任务都出纸且首轮 ack 整体失败",
                    tx.Calls == 3 && api.AckCalls == 1 && api.AckBatches.Count == 0, "tx=" + tx.Calls);
                var pend = PrintLedger.PendingAcks(10);
                Check("C45-05 三条均已持久化待确认",
                    pend.Count == 3
                    && pend.Select(p => p.TaskId).OrderBy(x => x).SequenceEqual(new long[] { 931, 932, 933 }),
                    string.Join(",", pend.Select(p => p.TaskId)));

                Tick(NewAgent(api, tx, FilePrintLedgerStore.Instance));
                var resend = api.LastAttempt;
                Check("C45-05 批量重发顺序与首次一致（931→932→933）",
                    resend.Select(r => r.Id).SequenceEqual(new long[] { 931, 932, 933 }),
                    string.Join(",", resend.Select(r => r.Id)));
                Check("C45-05 每条只补发一次（去重）",
                    resend.Count == 3 && resend.Select(r => r.Id).Distinct().Count() == 3,
                    "count=" + resend.Count);
                Check("C45-05 重发后 outbox 清空", PrintLedger.PendingAcks(10).Count == 0);
                Check("C45-05 重发不重复出纸", tx.Calls == 3, "tx=" + tx.Calls);

                Tick(NewAgent(api, tx, FilePrintLedgerStore.Instance));
                Check("C45-05 全部确认后不再发送", api.AckCalls == 2, "calls=" + api.AckCalls);
            });
        }

        /// <summary>C45-04：WriteIntent 成功但 MarkRetryable 失败 → 不得返回可重试 failed</summary>
        private static void TestAgentMarkRetryableFailure()
        {
            var api = new FakeApi();
            var tx = new FakeTransport { NextError = new PrintConnectException("连接被拒绝") };
            var ledger = new FaultyLedger { FailMarkRetryable = true };
            api.QueueTask(NetTask(941));
            Tick(NewAgent(api, tx, ledger));

            var a = AckOf(api, 941);
            Check("C45-04 MarkRetryable 失败 → ack uncertain E_LEDGER_RETRY_MARK_FAILED",
                a.ExecState == "uncertain" && a.ErrorCode == "E_LEDGER_RETRY_MARK_FAILED",
                a.ExecState + "/" + a.ErrorCode);
            Check("C45-04 该分支零字节（未出纸）",
                tx.Calls == 1 && tx.BytesWritten == 0, "calls=" + tx.Calls + " bytes=" + tx.BytesWritten);
            Check("C45-04 未上报可重试 failed（不会落入后端退避重试）", a.ExecState != "failed");
        }

        // ==================== C46-01：HTTP 契约（纯判定） ====================

        private const string AckOkJson = "{\"success\":true,\"data\":{\"accepted\":1}}";
        private const string AckRejectedJson =
            "{\"success\":false,\"code\":\"E_PARAM_INVALID\",\"message\":\"execState 必须为 done/failed/uncertain\",\"data\":null}";

        private static Exception? TryRun(Action body)
        {
            try { body(); return null; }
            catch (Exception ex) { return ex; }
        }

        private static void TestHttpContractEvaluate()
        {
            var ok = PrintApiHttp.Evaluate(200, AckOkJson);
            Check("C46-01 判定：200+success:true → 受理", ok.Success && ok.HttpStatus == 200);

            foreach (int status in new[] { 400, 404, 500, 502, 503 })
            {
                var ex = TryRun(() => PrintApiHttp.Evaluate(status, AckRejectedJson));
                var pa = ex as PrintApiException;
                Check($"C46-01 判定：HTTP {status} → 抛异常（状态码保留，业务码透传，不得当作受理）",
                    pa != null && pa.HttpStatus == status && pa.ErrorCode == "E_PARAM_INVALID",
                    (ex == null ? "未抛" : ex.GetType().Name + " " + ex.Message));
            }

            var plain500 = TryRun(() => PrintApiHttp.Evaluate(500, "<html>500 Internal Server Error</html>"))
                as PrintApiException;
            Check("C46-01 判定：HTTP 500 + 非 JSON 响应体 → 抛 E_HTTP_STATUS",
                plain500 != null && plain500.HttpStatus == 500 && plain500.ErrorCode == PrintApiHttp.CodeHttpStatus,
                plain500?.Message ?? "未抛");

            var biz = TryRun(() => PrintApiHttp.Evaluate(200,
                "{\"success\":false,\"code\":\"E_NOT_OWNER\",\"message\":\"任务不属于本机\"}")) as PrintApiException;
            Check("C46-01 判定：200+success:false → 抛异常并保留服务端业务码",
                biz != null && biz.HttpStatus == 200 && biz.ErrorCode == "E_NOT_OWNER", biz?.Message ?? "未抛");

            var noFlag = TryRun(() => PrintApiHttp.Evaluate(200, "{\"data\":{\"accepted\":1}}")) as PrintApiException;
            Check("C46-01 判定：200 但缺 success 字段 → 视为未受理",
                noFlag != null && noFlag.ErrorCode == PrintApiHttp.CodeNotAccepted, noFlag?.Message ?? "未抛");

            var html = TryRun(() => PrintApiHttp.Evaluate(200, "<html><body>gateway error</body></html>"))
                as PrintApiException;
            Check("C46-01 判定：200 但响应体不是 JSON（网关错误页）→ 抛 E_BAD_RESPONSE",
                html != null && html.ErrorCode == PrintApiHttp.CodeBadResponse, html?.Message ?? "未抛");

            var empty = TryRun(() => PrintApiHttp.Evaluate(200, "")) as PrintApiException;
            Check("C46-01 判定：200 但空 body → 视为未受理（契约要求 {success:true}）",
                empty != null && empty.ErrorCode == PrintApiHttp.CodeBadResponse, empty?.Message ?? "未抛");

            var numericCode = PrintApiHttp.Evaluate(200, "{\"success\":true,\"code\":0}");
            Check("C46-01 判定：数字 code 不引起解析失败", numericCode.Success && numericCode.Code == "0", numericCode.Code);
        }

        // ==================== C46-01/C46-05：真实 HTTP（本地服务）契约 ====================

        private static void TestHttpContractRealServer()
        {
            using var server = new MiniHttpServer((_, _) => (200, AckOkJson, 0));
            var client = NewHttpClient(server.BaseUrl);
            var results = new List<PrintAckResult>
            {
                new() { Id = 5001, Ok = true, ExecState = "done" },
            };

            var okEx = TryRun(() => client.PrintTaskAckAsync(results, new List<object>()).GetAwaiter().GetResult());
            Check("C46-01 真实 HTTP：200+success:true → ack 不抛", okEx == null, okEx?.Message ?? "");
            Check("C46-01 真实 HTTP：请求确实到达服务端（路径 + device + results）",
                server.LastPath.Contains("print-task-ack") && server.LastBody.Contains("\"device\"")
                && server.LastBody.Contains("5001") && server.LastBody.Contains("\"execState\":\"done\""),
                server.LastPath + " body=" + Trunc(server.LastBody, 120));

            // 400 / 500：服务端明确拒绝，必须抛（修复前 Task 正常完成 → outbox 被误清）
            server.Responder = (_, _) => (400, AckRejectedJson, 0);
            var e400 = TryRun(() => client.PrintTaskAckAsync(results, new List<object>()).GetAwaiter().GetResult())
                as PrintApiException;
            Check("C46-01 真实 HTTP：400 → 抛 PrintApiException(400)", e400 != null && e400.HttpStatus == 400,
                e400?.Message ?? "未抛");

            server.Responder = (_, _) => (500, "{\"success\":false,\"code\":\"E_SERVER\"}", 0);
            var e500 = TryRun(() => client.PrintTaskAckAsync(results, new List<object>()).GetAwaiter().GetResult())
                as PrintApiException;
            Check("C46-01 真实 HTTP：500 → 抛 PrintApiException(500)", e500 != null && e500.HttpStatus == 500,
                e500?.Message ?? "未抛");

            server.Responder = (_, _) => (200, AckRejectedJson, 0);
            var e200f = TryRun(() => client.PrintTaskAckAsync(results, new List<object>()).GetAwaiter().GetResult())
                as PrintApiException;
            Check("C46-01 真实 HTTP：200+success:false → 抛（业务未受理）",
                e200f != null && e200f.HttpStatus == 200 && e200f.ErrorCode == "E_PARAM_INVALID",
                e200f?.Message ?? "未抛");

            // intent 同样必须校验状态与业务成功
            server.Responder = (_, _) => (400, "{\"success\":false,\"code\":\"E_NOT_OWNER\",\"message\":\"非认领机\"}", 0);
            var i400 = TryRun(() => client.PrintTaskIntentAsync(5001).GetAwaiter().GetResult()) as PrintApiException;
            Check("C46-01 真实 HTTP：intent 400 → 抛（E_NOT_OWNER 不再被静默吞掉）",
                i400 != null && i400.HttpStatus == 400 && i400.ErrorCode == "E_NOT_OWNER", i400?.Message ?? "未抛");

            server.Responder = (_, _) => (200, "{\"success\":true,\"data\":{\"accepted\":1}}", 0);
            var iok = TryRun(() => client.PrintTaskIntentAsync(5001).GetAwaiter().GetResult());
            Check("C46-01 真实 HTTP：intent 200+success:true → 不抛", iok == null, iok?.Message ?? "");
            Check("C46-01 真实 HTTP：intent 请求体含 taskId/machineCode",
                server.LastPath.Contains("print-task-intent") && server.LastBody.Contains("\"taskId\":5001")
                && server.LastBody.Contains("\"machineCode\""), Trunc(server.LastBody, 120));
        }

        private static void TestHttpContractTimeout()
        {
            // 服务端接受连接但 5s 不响应：客户端 300ms 必须超时并抛（不得当作已受理）
            using var server = new MiniHttpServer((_, _) => (200, AckOkJson, 5000));
            var client = NewHttpClient(server.BaseUrl);
            client.Http.Timeout = TimeSpan.FromMilliseconds(300);

            var sw = Stopwatch.StartNew();
            var ex = TryRun(() => client.PrintTaskAckAsync(
                new List<PrintAckResult> { new() { Id = 5002, Ok = true, ExecState = "done" } },
                new List<object>()).GetAwaiter().GetResult());
            sw.Stop();

            Check("C46-01 真实 HTTP：超时 → 抛异常（不重试、不当作受理）", ex != null, "未抛");
            Check("C46-01 真实 HTTP：超时类型为取消/超时类异常",
                ex is TaskCanceledException || ex is OperationCanceledException
                || ex is TimeoutException || ex is System.Net.Http.HttpRequestException,
                ex?.GetType().Name ?? "null");
            Check("C46-01 真实 HTTP：300ms 阈值附近返回（<2000ms，不等服务端）",
                sw.ElapsedMilliseconds < 2000, sw.ElapsedMilliseconds + "ms");
        }

        /// <summary>
        /// 真实 HTTP 客户端工厂（C46-05）：禁用连接复用。
        /// 本地极简服务每请求一条连接；若客户端把「服务端已关闭的连接」放回池中复用，
        /// 第二个请求会偶发 connection reset，造成与被测逻辑无关的假失败。
        /// </summary>
        private static ApiClient NewHttpClient(string baseUrl)
        {
            var c = new ApiClient(baseUrl);
            c.Http.DefaultRequestHeaders.ConnectionClose = true;
            return c;
        }

        private static string Trunc(string s, int max)
            => string.IsNullOrEmpty(s) ? "" : (s.Length > max ? s.Substring(0, max) + "…" : s);

        private static string PollJson(params PrintTaskItem[] tasks)
            => JsonSerializer.Serialize(new
            {
                success = true,
                data = new { tasks, probe = Array.Empty<object>() },
            }, PrintLedger.JsonOpts);

        /// <summary>
        /// C46-01 回归主证据：服务端 400 时，已出纸任务的 done ack **必须留在 outbox**；
        /// 服务端恢复后补发成功才清空，全程不重复出纸。
        /// （修复前此处会直接 ConfirmAck → 服务端永久 claimed/intent）
        /// </summary>
        private static void TestAgentRealHttpAckRejectedKeepsOutbox()
        {
            string path = NewLedgerPath();
            WithLedger(path, () =>
            {
                int ackMode = 0;      // 0=400 拒绝，1=受理
                int pollCount = 0;
                using var server = new MiniHttpServer((p, _) =>
                {
                    if (p.Contains("print-task-poll"))
                    {
                        pollCount++;
                        return (200, pollCount == 1 ? PollJson(NetTask(5101)) : PollJson(), 0);
                    }
                    if (p.Contains("print-task-intent"))
                        return (200, "{\"success\":true,\"data\":{\"accepted\":1}}", 0);
                    return ackMode == 0 ? (400, AckRejectedJson, 0) : (200, AckOkJson, 0);
                });

                var client = NewHttpClient(server.BaseUrl);
                var tx = new FakeTransport();
                var agent = NewAgent(new ApiClientPrintApi(() => client), tx, FilePrintLedgerStore.Instance);

                Tick(agent);
                Check("C46-01 真实 HTTP：400 时已出纸（字节已写）", tx.Calls == 1 && tx.BytesWritten > 0);
                Check("C46-01 真实 HTTP：400 时 done ack 未被清除（留在 outbox）",
                    PrintLedger.PendingAcks(10).Any(a => a.TaskId == 5101 && a.ExecState == "done"),
                    string.Join(",", PrintLedger.PendingAcks(10).Select(a => a.TaskId + ":" + a.ExecState)));
                Check("C46-01 真实 HTTP：400 时台账仍为 done（本地已出纸事实不变）",
                    PrintLedger.Check(5101).Entry?.ExecState == PrintLedger.StateDone);

                ackMode = 1;
                Tick(agent);
                Check("C46-01 真实 HTTP：服务端恢复后补发并清空 outbox",
                    PrintLedger.PendingAcks(10).Count == 0,
                    string.Join(",", PrintLedger.PendingAcks(10).Select(a => a.TaskId + ":" + a.ExecState)));
                Check("C46-01 真实 HTTP：全程只出纸一次（补发不是重打）", tx.Calls == 1, "tx=" + tx.Calls);
            });
        }

        /// <summary>
        /// C47-01（修正 §68 的错误断言）：intent 被服务端**明确拒绝**（400 E_NOT_OWNER）时
        /// 必须零字节终止——不调用驱动、不写 9100，台账 intent 降级为 retry（安全可重试），
        /// 并 ack(failed) 让服务端看到拒绝原因。旧断言「intent 4xx 不阻断打印」是错的：
        /// 任务已不归本机，继续出纸会产生服务端无法归属的实体票。
        /// </summary>
        private static void TestAgentRealHttpIntentRejectedStopsPrint()
        {
            string path = NewLedgerPath();
            WithLedger(path, () =>
            {
                int pollCount = 0;
                string ackBody = "";
                using var server = new MiniHttpServer((p, body) =>
                {
                    if (p.Contains("print-task-poll"))
                    {
                        pollCount++;
                        return (200, pollCount == 1 ? PollJson(NetTask(5201)) : PollJson(), 0);
                    }
                    if (p.Contains("print-task-heartbeat"))
                        return (200, "{\"success\":true,\"data\":{\"serverTime\":\"2026-10-27 10:00:00\"}}", 0);
                    if (p.Contains("print-task-intent"))
                        return (400, "{\"success\":false,\"code\":\"E_NOT_OWNER\",\"message\":\"非认领机\"}", 0);
                    ackBody = body;
                    return (200, AckOkJson, 0);
                });

                var client = NewHttpClient(server.BaseUrl);
                var tx = new FakeTransport();
                var agent = NewAgent(new ApiClientPrintApi(() => client), tx, FilePrintLedgerStore.Instance);
                Tick(agent);

                Check("C47-01 真实 HTTP：intent 400 E_NOT_OWNER → 零字节、不调用驱动",
                    tx.Calls == 0 && tx.BytesWritten == 0, "calls=" + tx.Calls + " bytes=" + tx.BytesWritten);
                Check("C47-01 真实 HTTP：intent 被拒后台账降级为 retry（不是残留 intent）",
                    PrintLedger.Check(5201).Entry?.ExecState == PrintLedger.StateRetry,
                    PrintLedger.Check(5201).Entry?.ExecState ?? "null");
                Check("C47-01 真实 HTTP：ack(failed) 带服务端业务码 E_NOT_OWNER",
                    ackBody.Contains("\"execState\":\"failed\"") && ackBody.Contains("E_NOT_OWNER"),
                    Trunc(ackBody, 240));
                Check("C47-01 真实 HTTP：结局已上报（outbox 无残留）",
                    PrintLedger.PendingAcks(10).Count == 0, "pending=" + PrintLedger.PendingAcks(10).Count);
            });
        }

        // ==================== C47-01：intent 结局分类（明确拒绝 vs 无法判定） ====================

        private static void TestIntentPolicyClassification()
        {
            string code = "", reason = "";
            PrintIntentOutcome Cls(Exception? e) => PrintIntentPolicy.Classify(e, out code, out reason);

            Check("C47-01 分类：intent 成功 → Accepted", Cls(null) == PrintIntentOutcome.Accepted);
            Check("C47-01 分类：400 E_NOT_OWNER → Rejected（任务已不归本机）",
                Cls(new PrintApiException("非认领机", 400, "E_NOT_OWNER")) == PrintIntentOutcome.Rejected
                && code == "E_NOT_OWNER", code);
            Check("C47-01 分类：404 E_TASK_NOT_FOUND → Rejected",
                Cls(new PrintApiException("不存在", 404, "E_TASK_NOT_FOUND")) == PrintIntentOutcome.Rejected, code);
            Check("C47-01 分类：400 E_PARAM_INVALID → Rejected",
                Cls(new PrintApiException("缺 taskId", 400, "E_PARAM_INVALID")) == PrintIntentOutcome.Rejected, code);
            Check("C47-01 分类：200 + success=false code=401（会话失效）→ Rejected",
                Cls(new PrintApiException("会话失效", 200, "401")) == PrintIntentOutcome.Rejected, code);
            Check("C47-01 分类：HTTP 500 → Transient（降级继续打印）",
                Cls(new PrintApiException("网关错误", 500, "E_HTTP_STATUS")) == PrintIntentOutcome.Transient);
            Check("C47-01 分类：408/429 → Transient（稍后再来，不是拒绝）",
                Cls(new PrintApiException("超时", 408, "E_HTTP_STATUS")) == PrintIntentOutcome.Transient
                && Cls(new PrintApiException("限流", 429, "E_HTTP_STATUS")) == PrintIntentOutcome.Transient);
            Check("C47-01 分类：2xx + E_NOT_ACCEPTED / E_BAD_RESPONSE → Transient（无法判定）",
                Cls(new PrintApiException("未受理", 200, "E_NOT_ACCEPTED")) == PrintIntentOutcome.Transient
                && Cls(new PrintApiException("坏响应", 200, "E_BAD_RESPONSE")) == PrintIntentOutcome.Transient);
            Check("C47-01 分类：传输异常（连接失败/超时）→ Transient",
                Cls(new HttpRequestException("连接被拒绝")) == PrintIntentOutcome.Transient
                && Cls(new TaskCanceledException("请求超时")) == PrintIntentOutcome.Transient);
        }

        private static void TestAgentIntentRejectedZeroBytes()
        {
            string path = NewLedgerPath();
            WithLedger(path, () =>
            {
                var api = new FakeApi { IntentError = new PrintApiException("任务不属于本机", 400, "E_NOT_OWNER") };
                var tx = new FakeTransport();
                api.QueueTask(NetTask(5301));
                var agent = NewAgent(api, tx, FilePrintLedgerStore.Instance);

                Tick(agent);
                var a = AckOf(api, 5301);
                Check("C47-01 intent 明确拒绝 → 零字节、不调用驱动/不写 9100", tx.Calls == 0, "tx=" + tx.Calls);
                Check("C47-01 intent 明确拒绝 → ack failed + 服务端业务码 E_NOT_OWNER",
                    a.ExecState == "failed" && a.ErrorCode == "E_NOT_OWNER", a.ExecState + "/" + a.ErrorCode);
                Check("C47-01 intent 明确拒绝 → 台账降级为 retry（不留残 intent 阻断将来重试）",
                    PrintLedger.Check(5301).Entry?.ExecState == PrintLedger.StateRetry,
                    PrintLedger.Check(5301).Entry?.ExecState ?? "null");

                // 服务端重新把任务交给本机（换绑/人工重置后）：retry 态允许真正打印
                api.QueueTask(NetTask(5301));
                Tick(agent);
                Check("C47-01 拒绝后任务重归本机 → 可正常打印（retry 不阻断）",
                    tx.Calls == 1 && PrintLedger.Check(5301).Entry?.ExecState == PrintLedger.StateDone,
                    "tx=" + tx.Calls + " state=" + (PrintLedger.Check(5301).Entry?.ExecState ?? "null"));
            });
        }

        private static void TestAgentIntentTransientStillPrints()
        {
            string path = NewLedgerPath();
            WithLedger(path, () =>
            {
                var api = new FakeApi
                {
                    IntentError = new PrintApiException("网关错误", 502, "E_HTTP_STATUS"),
                };
                var tx = new FakeTransport();
                api.QueueTask(NetTask(5401));
                var agent = NewAgent(api, tx, FilePrintLedgerStore.Instance);

                Tick(agent);
                var a1 = AckOf(api, 5401);
                Check("C47-01 intent 5xx（无法判定）→ 按降级策略继续打印",
                    tx.BytesWritten > 0 && a1.Ok && a1.ExecState == "done", a1.ExecState);

                // 网络超时（TaskCanceledException）同样属于「无法判定」：不能因为心跳式抖动就停打
                api.IntentError = new TaskCanceledException("请求超时");
                api.QueueTask(NetTask(5402));
                Tick(agent);
                var a2 = AckOf(api, 5402);
                Check("C47-01 intent 超时（无法判定）→ 继续打印并 ack done",
                    a2.Ok && a2.ExecState == "done", a2.ExecState);
                Check("C47-01 两条都靠台账 intent 兜底，未重复出纸",
                    PrintLedger.Check(5401).Entry?.ExecState == PrintLedger.StateDone
                    && PrintLedger.Check(5402).Entry?.ExecState == PrintLedger.StateDone);
            });
        }

        // ==================== C47-02：心跳与领取解耦 ====================

        private static void TestAgentHeartbeatWhilePaused()
        {
            var ledger = new FaultyLedger { AckCapacity = 500 };
            for (int i = 1; i <= 485; i++) ledger.QueueAck(7100 + i, "done", "", "");

            var api = new FakeApi { AckFailTimes = int.MaxValue };   // 网络断：补发必失败 → 一直暂停
            var tx = new FakeTransport();
            api.QueueTask(NetTask(7600));
            var agent = NewAgent(api, tx, ledger);

            Tick(agent);
            Check("C47-02 暂停领取期间仍调用 heartbeat-only 心跳", api.HeartbeatCalls == 1,
                "hb=" + api.HeartbeatCalls);
            Check("C47-02 暂停期间不 poll、不打印", api.PollCalls == 0 && tx.Calls == 0,
                "poll=" + api.PollCalls + " tx=" + tx.Calls);

            Tick(agent);
            Check("C47-02 每轮暂停都刷新心跳（不依赖 poll）", api.HeartbeatCalls == 2,
                "hb=" + api.HeartbeatCalls);

            // 心跳与领取彻底解耦：恢复网络后照常领取/打印
            api.AckFailTimes = 0;
            for (int i = 0; i < 12 && api.PollCalls == 0; i++) Tick(agent);
            Check("C47-02 恢复后重新领取并打印（心跳不影响领取语义）",
                api.PollCalls >= 1 && tx.Calls == 1, "poll=" + api.PollCalls + " tx=" + tx.Calls);
        }

        private static void TestAgentHeartbeatRealHttp()
        {
            string path = NewLedgerPath();
            WithLedger(path, () =>
            {
                int hb = 0, poll = 0;
                string hbBody = "";
                using var server = new MiniHttpServer((p, body) =>
                {
                    if (p.Contains("print-task-heartbeat"))
                    {
                        hb++;
                        hbBody = body;
                        return (200, "{\"success\":true,\"data\":{\"serverTime\":\"2026-10-27 10:00:00\"}}", 0);
                    }
                    if (p.Contains("print-task-poll"))
                    {
                        poll++;
                        return (200, "{\"success\":true,\"data\":{\"tasks\":[],\"probe\":[],\"serverTime\":\"x\"}}", 0);
                    }
                    return (400, "{\"success\":false,\"code\":\"E_HTTP_STATUS\"}", 0);
                });

                var ledger = new FaultyLedger { AckCapacity = 500 };
                for (int i = 1; i <= 490; i++) ledger.QueueAck(7200 + i, "done", "", "");
                var api = new ApiClientPrintApi(() => NewHttpClient(server.BaseUrl));
                var agent = NewAgent(api, new FakeTransport(), ledger);

                Tick(agent);
                Check("C47-02 真实 HTTP：暂停期间确实调用 print-task-heartbeat", hb == 1, "hb=" + hb);
                Check("C47-02 真实 HTTP：暂停期间完全不调用 print-task-poll", poll == 0, "poll=" + poll);
                Check("C47-02 真实 HTTP：心跳请求带设备标识（沿用机器认证）",
                    hbBody.Contains("\"device\""), Trunc(hbBody, 160));
            });
        }

        // ==================== C47-04：QueueAck 持久化失败立即暂停 ====================

        private static void TestAgentQueueAckFailurePausesImmediately()
        {
            var ledger = new FaultyLedger { FailQueueAck = true };
            var api = new FakeApi { AckFailTimes = int.MaxValue };
            var tx = new FakeTransport();
            api.QueueTask(NetTask(8301), NetTask(8302));
            var agent = NewAgent(api, tx, ledger);

            Tick(agent);
            Check("C47-04 首次 QueueAck 落盘失败 → 立即进入安全暂停（不等积压到阈值）",
                agent.AckPersistDegraded);
            Check("C47-04 首次失败后本轮立即停止出纸（同批第 2 条未执行）",
                tx.Calls == 1, "tx=" + tx.Calls);
            Check("C47-04 内存待发保留该结局（不静默丢失）", agent.InMemoryAckCount == 1,
                "mem=" + agent.InMemoryAckCount);

            int pollsBefore = api.PollCalls;
            Tick(agent);
            Check("C47-04 降级期间下一轮不再领取任务", api.PollCalls == pollsBefore,
                "poll=" + api.PollCalls);
            Check("C47-04 降级期间仍刷新心跳（不因暂停被判离线）", api.HeartbeatCalls >= 1,
                "hb=" + api.HeartbeatCalls);
            Check("C47-04 降级期间仍尝试重新落盘", agent.InMemoryAckCount == 1,
                "mem=" + agent.InMemoryAckCount);
        }

        private static void TestAgentQueueAckRecoveredResumes()
        {
            var ledger = new FaultyLedger { FailQueueAck = true };
            var api = new FakeApi { AckFailTimes = int.MaxValue };
            var tx = new FakeTransport();
            api.QueueTask(NetTask(8401));
            var agent = NewAgent(api, tx, ledger);

            Tick(agent);
            Check("C47-04 恢复前置：已进入安全暂停且结局在内存", agent.AckPersistDegraded
                && agent.InMemoryAckCount == 1);

            // 台账恢复可写 + 网络恢复 → 重新落盘 → 补发确认 → 自动解除暂停
            ledger.FailQueueAck = false;
            api.AckFailTimes = 0;
            api.QueueTask(NetTask(8402));
            Tick(agent);

            Check("C47-04 台账恢复后内存结局重新落盘（mem 归零）", agent.InMemoryAckCount == 0,
                "mem=" + agent.InMemoryAckCount);
            Check("C47-04 落盘/补发成功 → 自动解除安全暂停",
                !agent.AckPersistDegraded && !agent.AckBacklogPaused);
            Check("C47-04 恢复后立即重新领取并打印新任务", tx.Calls == 2, "tx=" + tx.Calls);
            Check("C47-04 恢复后待发 ack 全部确认（无残留）", ledger.PendingAcks(10).Count == 0,
                "pending=" + ledger.PendingAcks(10).Count);
        }

        // ==================== C48-03：intent 拒绝 + 台账降级失败 → uncertain ====================

        private static void TestAgentIntentRejectedRetryMarkFailure()
        {
            var ledger = new FaultyLedger { FailMarkRetryable = true };
            var api = new FakeApi
            {
                IntentError = new PrintApiException("任务不属于本机", 400, "E_NOT_OWNER"),
            };
            var tx = new FakeTransport();
            api.QueueTask(NetTask(5801));
            var agent = NewAgent(api, tx, ledger);

            Tick(agent);
            var a = AckOf(api, 5801);
            Check("C48-03 intent E_NOT_OWNER + MarkRetryable 失败 → 零字节（不调驱动）",
                tx.Calls == 0, "tx=" + tx.Calls);
            Check("C48-03 降级失败 → ack uncertain + E_LEDGER_RETRY_MARK_FAILED（不返回可重试 failed）",
                a.ExecState == "uncertain" && a.ErrorCode == "E_LEDGER_RETRY_MARK_FAILED",
                a.ExecState + "/" + a.ErrorCode);
            Check("C48-03 uncertain 确认后台账落为终态 uncertain（重发会被 E_ALREADY_UNCERTAIN 拦截，不重打）",
                ledger.Check(5801).Entry?.ExecState == PrintLedger.StateUncertain,
                ledger.Check(5801).Entry?.ExecState ?? "null");
            Check("C48-03 uncertain 属人工确认终态（后端不会退回 pending 自动重试）",
                !a.Ok && a.ExecState == "uncertain");
        }

        // ==================== C48-04：心跳 401/403 → SessionExpired ====================

        private static void TestAgentHeartbeatAuthFailureStopsAgent()
        {
            // 场景 ①：HTTP 401（一次性）→ 触发一次 SessionExpired，之后不再重复触发
            var ledger1 = new FaultyLedger { AckCapacity = 500 };
            for (int i = 1; i <= 485; i++) ledger1.QueueAck(8600 + i, "done", "", "");
            var api1 = new FakeApi
            {
                AckFailTimes = int.MaxValue,
                HeartbeatError = new PrintApiException("登录过期", 401, "E_HTTP_STATUS"),
                HeartbeatErrorTimes = 1,
            };
            var agent1 = NewAgent(api1, new FakeTransport(), ledger1);
            int expired1 = 0;
            agent1.SessionExpired += () => expired1++;

            Tick(agent1);
            Check("C48-04 暂停期间心跳 HTTP 401 → 触发 SessionExpired 并停止轮询",
                expired1 == 1, "expired=" + expired1);
            Tick(agent1);
            Check("C48-04 会话失效只触发一次（后续心跳正常不再重复触发）", expired1 == 1,
                "expired=" + expired1);

            // 场景 ②③：HTTP 403 / 2xx+业务码 E_UNAUTHORIZED 同样视为认证失效
            foreach (var (name, err) in new (string, Exception)[]
            {
                ("HTTP 403", new PrintApiException("禁止访问", 403, "E_HTTP_STATUS")),
                ("2xx + E_UNAUTHORIZED", new PrintApiException("未认证", 200, "E_UNAUTHORIZED")),
            })
            {
                var ledger = new FaultyLedger { AckCapacity = 500 };
                for (int i = 1; i <= 485; i++) ledger.QueueAck(8700 + i, "done", "", "");
                var api = new FakeApi
                {
                    AckFailTimes = int.MaxValue,
                    HeartbeatError = err,
                    HeartbeatErrorTimes = 1,
                };
                var agent = NewAgent(api, new FakeTransport(), ledger);
                int expired = 0;
                agent.SessionExpired += () => expired++;
                Tick(agent);
                Check($"C48-04 暂停期间心跳 {name} → 触发 SessionExpired", expired == 1,
                    "expired=" + expired);
            }

            // 场景 ④⑤：网络错误 / 5xx 仍只重试（不触发 SessionExpired）
            var ledger2 = new FaultyLedger { AckCapacity = 500 };
            for (int i = 1; i <= 485; i++) ledger2.QueueAck(8800 + i, "done", "", "");
            var api2 = new FakeApi
            {
                AckFailTimes = int.MaxValue,
                HeartbeatError = new HttpRequestException("网络不可达"),
                HeartbeatErrorTimes = 2,
            };
            var agent2 = NewAgent(api2, new FakeTransport(), ledger2);
            int expired2 = 0;
            agent2.SessionExpired += () => expired2++;
            Tick(agent2);
            Tick(agent2);
            Check("C48-04 心跳网络错误 → 只重试，不触发 SessionExpired",
                expired2 == 0 && api2.HeartbeatCalls == 2, "expired=" + expired2 + " hb=" + api2.HeartbeatCalls);

            var ledger3 = new FaultyLedger { AckCapacity = 500 };
            for (int i = 1; i <= 485; i++) ledger3.QueueAck(8900 + i, "done", "", "");
            var api3 = new FakeApi
            {
                AckFailTimes = int.MaxValue,
                HeartbeatError = new PrintApiException("网关错误", 502, "E_HTTP_STATUS"),
                HeartbeatErrorTimes = 1,
            };
            var agent3 = NewAgent(api3, new FakeTransport(), ledger3);
            int expired3 = 0;
            agent3.SessionExpired += () => expired3++;
            Tick(agent3);
            Check("C48-04 心跳 HTTP 5xx → 只重试，不触发 SessionExpired", expired3 == 0,
                "expired=" + expired3);
        }

        private static void TestAgentHeartbeatRealHttpAuthFailure()
        {
            // 真实 socket：heartbeat 返回 HTTP 401 / 403 → SessionExpired 必须触发
            foreach (var status in new[] { 401, 403 })
            {
                int hb = 0;
                using var server = new MiniHttpServer((p, _) =>
                {
                    if (p.Contains("print-task-heartbeat"))
                    {
                        hb++;
                        return (status, "{\"success\":false,\"code\":\"E_UNAUTHORIZED\",\"message\":\"登录过期\"}", 0);
                    }
                    // 其余端点（ack/poll）一律 400：保证补发失败 → 一直处于暂停分支 → 每轮只调心跳
                    return (400, "{\"success\":false,\"code\":\"E_HTTP_STATUS\"}", 0);
                });

                var ledger = new FaultyLedger { AckCapacity = 500 };
                for (int i = 1; i <= 485; i++) ledger.QueueAck(9000 + i, "done", "", "");
                var api = new ApiClientPrintApi(() => NewHttpClient(server.BaseUrl));
                var agent = NewAgent(api, new FakeTransport(), ledger);
                int expired = 0;
                agent.SessionExpired += () => expired++;

                Tick(agent);
                Check($"C48-04 真实 HTTP：心跳 {status} → 触发 SessionExpired", expired == 1,
                    "expired=" + expired + " hb=" + hb);
            }
        }

        // ==================== C46-02：outbox 容量（不丢未确认 ack） ====================

        private static void TestLedgerOutboxCapacityNoDrop()
        {
            string path = NewLedgerPath();
            WithLedger(path, () =>
            {
                int cap = PrintLedger.AckCapacity;
                for (int i = 1; i <= cap; i++) PrintLedger.QueueAck(6000 + i, "done", "", "");

                var all = PrintLedger.PendingAcks(cap);
                Check($"C46-02 outbox 可容纳满容量 {cap} 条", all.Count == cap, "count=" + all.Count);
                Check("C46-02 最旧一条仍在（不再按时间裁剪）",
                    all.Any(a => a.TaskId == 6001), "oldest=" + (all.Count > 0 ? all[0].TaskId : 0));

                bool accepted = PrintLedger.QueueAck(9999, "done", "", "");
                Check("C46-02 第 501 条被拒绝（返回 false，不挤掉任何旧条目）", !accepted);
                var after = PrintLedger.PendingAcks(cap);
                Check("C46-02 拒绝后容量仍为上限、旧条目零丢失、新条目未入队",
                    after.Count == cap && after.Any(a => a.TaskId == 6001) && after.All(a => a.TaskId != 9999),
                    "count=" + after.Count);

                Check("C46-02 满容量下同一 taskId 仍可更新结局（幂等覆盖不占新配额）",
                    PrintLedger.QueueAck(6001, "done", "E_X", "覆盖")
                    && PrintLedger.PendingAcks(cap).Count == cap);

                Check("C46-02 满容量时 WriteDone 返回 false（不允许「有 done 无待发 ack」）",
                    !PrintLedger.WriteDone(7777) && PrintLedger.Check(7777).Entry == null);

                PrintLedger.ConfirmAck(6001);
                Check("C46-02 确认腾出容量后新条目可以入队",
                    PrintLedger.QueueAck(9999, "done", "", "")
                    && PrintLedger.PendingAcks(cap).Any(a => a.TaskId == 9999)
                    && PrintLedger.PendingAcks(cap).Count == cap);
            });
        }

        private static void TestAgentPausesWhenOutboxNearCapacity()
        {
            var ledger = new FaultyLedger { AckCapacity = 500 };
            for (int i = 1; i <= 485; i++) ledger.QueueAck(7000 + i, "done", "", "");

            // 网络断：补发必然失败 → 容量降不下去
            var api = new FakeApi { AckFailTimes = int.MaxValue };
            var tx = new FakeTransport();
            api.QueueTask(NetTask(7500));
            var agent = NewAgent(api, tx, ledger);

            Tick(agent);
            Check("C46-02 接近容量 → 暂停领取（本轮不 poll）", api.PollCalls == 0, "poll=" + api.PollCalls);
            Check("C46-02 暂停时零字节不打印", tx.Calls == 0, "tx=" + tx.Calls);
            Check("C46-02 暂停期间旧待发 ack 一条不丢", ledger.PendingAcks(1000).Count == 485,
                "pending=" + ledger.PendingAcks(1000).Count);
            Check("C46-02 诊断标记 AckBacklogPaused=true", agent.AckBacklogPaused);
            Check("C46-02 暂停不丢弃本轮已领取的任务结局（未 poll 故无新结局）",
                ledger.PendingAcks(1000).All(a => a.TaskId != 7500));

            // 网络恢复 → 逐轮补发（每轮 ≤50 条）→ 降到阈值以下自动恢复领取
            api.AckFailTimes = 0;
            for (int i = 0; i < 12 && api.PollCalls == 0; i++) Tick(agent);
            Check("C46-02 补发到阈值以下后自动恢复领取", api.PollCalls >= 1, "poll=" + api.PollCalls);
            Check("C46-02 恢复后任务正常打印", tx.Calls == 1, "tx=" + tx.Calls);
            Check("C46-02 恢复后暂停标记清除", !agent.AckBacklogPaused);

            // 继续补发直到清空（每轮 ≤50 条）：验证「恢复网络后全部确认、一条不丢」
            for (int i = 0; i < 15 && ledger.PendingAcks(1000).Count > 0; i++) Tick(agent);
            Check("C46-02 恢复网络后 485 条待发 ack 全部被确认（outbox 清空、零丢失）",
                ledger.PendingAcks(1000).Count == 0, "left=" + ledger.PendingAcks(1000).Count);
            Check("C46-02 清空全过程不再重复出纸", tx.Calls == 1, "tx=" + tx.Calls);
        }

        // ==================== C46-03：QueueAck / ConfirmAck 返回值 ====================

        private static void TestAgentQueueAckFailureKeepsMemory()
        {
            // 场景：零字节连接失败（failed 结局不写台账 ack，唯一持久化路径就是 SendAcksAsync 的 QueueAck）
            //       + 台账写失败 + ack 同时抛错 → 结局只能靠内存待发兜住，绝不允许静默丢。
            var ledger = new FaultyLedger { FailQueueAck = true };
            var api = new FakeApi { AckFailTimes = 1 };
            var tx = new FakeTransport { NextError = new PrintConnectException("连接 127.0.0.1:9100 失败：拒绝") };
            api.QueueTask(NetTask(8101));
            var agent = NewAgent(api, tx, ledger);

            Tick(agent);
            Check("C46-03 QueueAck 失败且台账未存 ack（唯一通道断）", ledger.PendingAcks(10).Count == 0,
                "pending=" + ledger.PendingAcks(10).Count);
            Check("C46-03 QueueAck 失败时结局未静默丢失（进入内存待发）",
                agent.InMemoryAckCount == 1, "mem=" + agent.InMemoryAckCount);
            Check("C46-03 第 1 轮 ack 抛错且未确认",
                api.AckCalls == 1 && api.AckBatches.Count == 0, "calls=" + api.AckCalls);

            Tick(agent);
            Check("C46-03 下一轮从内存补发同一结局（failed + errorCode）",
                api.AckCalls == 2
                && api.LastAttempt.Any(r => r.Id == 8101 && r.ExecState == "failed"
                                             && r.ErrorCode == "E_NET_UNREACHABLE"),
                "calls=" + api.AckCalls + " ids=" + string.Join(",", api.LastAttempt.Select(r => r.Id + ":" + r.ExecState)));
            Check("C46-03 补发成功后内存待发清空", agent.InMemoryAckCount == 0, "mem=" + agent.InMemoryAckCount);
            Check("C46-03 全程只出纸一次（零字节，未重打）", tx.Calls == 1 && tx.BytesWritten == 0,
                "tx=" + tx.Calls + " bytes=" + tx.BytesWritten);
            Check("C46-03 补发成功后不再重复发送", api.AckBatches.Count == 1, "batches=" + api.AckBatches.Count);

            Tick(agent);
            Check("C46-03 已补发后下一轮不再发送", api.AckCalls == 2, "calls=" + api.AckCalls);
        }

        private static void TestAgentConfirmAckFailureRetries()
        {
            var ledger = new FaultyLedger { FailConfirmAck = true };
            var api = new FakeApi();
            var tx = new FakeTransport();
            api.QueueTask(NetTask(8201));
            var agent = NewAgent(api, tx, ledger);

            Tick(agent);
            Check("C46-03 ack 已被受理（服务端 1 次成功批次）", api.AckBatches.Count == 1);
            Check("C46-03 ConfirmAck 失败 → 条目保留可重发（不被当成已清空）",
                ledger.PendingAcks(10).Any(a => a.TaskId == 8201), "pending=" + ledger.PendingAcks(10).Count);

            Tick(agent);
            Check("C46-03 下一轮重复发送同一 ack（服务端幂等，不丢）",
                api.AckCalls == 2 && api.LastAttempt.Any(r => r.Id == 8201),
                "calls=" + api.AckCalls);
            Check("C46-03 重复 ack 不触发重新打印", tx.Calls == 1, "tx=" + tx.Calls);
        }

        // ==================== C46-05：v2 台账跨进程恢复 ====================

        private static void TestLedgerV2CrossProcessDrain()
        {
            string path = NewLedgerPath();
            WithLedger(path, () =>
            {
                PrintLedger.WriteDone(8801);
                PrintLedger.WriteDone(8802);
                PrintLedger.WriteIntent(8803, 1, "MC-TEST", "make");
                PrintLedger.QueueAck(8803, "uncertain", "E_INTENT_NO_DONE", "台账超租约");

                string json = File.ReadAllText(path);
                Check("C46-05 v2 文件结构（version=2 + entries + acks）",
                    json.Contains("\"version\":2") && json.Contains("\"entries\"") && json.Contains("\"acks\""),
                    Trunc(json, 100));

                var psi = new ProcessStartInfo(Environment.ProcessPath!)
                {
                    RedirectStandardOutput = true,
                    RedirectStandardError = true,
                    UseShellExecute = false,
                };
                psi.ArgumentList.Add("--child-drain");
                psi.ArgumentList.Add(path);

                string stdout = "", stderr = "";
                int exit = -1;
                using (var p = Process.Start(psi)!)
                {
                    stdout = p.StandardOutput.ReadToEnd();
                    stderr = p.StandardError.ReadToEnd();
                    if (!p.WaitForExit(30000)) { try { p.Kill(); } catch { } }
                    exit = p.HasExited ? p.ExitCode : -1;
                }

                Check("C46-05 子进程退出码 0", exit == 0, "exit=" + exit + " " + Trunc(stderr, 120));
                Check("C46-05 跨进程读到 3 条待发 ack（v2 可读）", stdout.Contains("pending=3"), Trunc(stdout.Trim(), 160));
                Check("C46-05 跨进程读到 3 条台账条目", stdout.Contains("entries=3"), Trunc(stdout.Trim(), 160));
                Check("C46-05 子进程确认全部 3 条", stdout.Contains("confirmed=3"), Trunc(stdout.Trim(), 160));

                Check("C46-05 父进程看到 outbox 已清空、条目保留",
                    PrintLedger.PendingAcks(10).Count == 0 && PrintLedger.SnapshotEntries().Count == 3,
                    "pending=" + PrintLedger.PendingAcks(10).Count
                    + " entries=" + PrintLedger.SnapshotEntries().Count);
                Check("C46-05 uncertain 确认后落为终态（跨进程生效）",
                    PrintLedger.Check(8803).Entry?.ExecState == PrintLedger.StateUncertain,
                    PrintLedger.Check(8803).Entry?.ExecState ?? "null");
                Check("C46-05 done 条目未被确认流程改写",
                    PrintLedger.Check(8801).Entry?.ExecState == PrintLedger.StateDone
                    && PrintLedger.Check(8802).Entry?.ExecState == PrintLedger.StateDone);
            });
        }

        // ==================== 本地 HTTP 服务（真实 socket，无额外依赖） ====================

        /// <summary>
        /// 极简 HTTP/1.1 服务（TCP 直连）：用于「真实 HTTP 语义」契约测试（C46-05）。
        /// 每个请求一条连接（响应带 Connection: close），响应体由 <see cref="Responder"/> 决定。
        /// </summary>
        private sealed class MiniHttpServer : IDisposable
        {
            private readonly TcpListener _listener;
            private readonly Thread _thread;
            private volatile bool _stop;

            public int Requests;
            public string LastPath = "";
            public string LastBody = "";
            public string BaseUrl { get; }

            /// <summary>(path, body) → (status, responseBody, delayMs)</summary>
            public Func<string, string, (int Status, string Body, int DelayMs)> Responder;

            public MiniHttpServer(Func<string, string, (int Status, string Body, int DelayMs)> responder)
            {
                Responder = responder;
                _listener = new TcpListener(IPAddress.Loopback, 0);
                _listener.Start();
                int port = ((IPEndPoint)_listener.LocalEndpoint).Port;
                BaseUrl = "http://127.0.0.1:" + port + "/";
                _thread = new Thread(Loop) { IsBackground = true };
                _thread.Start();
            }

            private void Loop()
            {
                while (!_stop)
                {
                    TcpClient client;
                    try { client = _listener.AcceptTcpClient(); }
                    catch { break; }
                    try { client.ReceiveTimeout = 5000; Handle(client); }
                    catch { /* 客户端已断开/超时，忽略 */ }
                    finally { try { client.Close(); } catch { } }
                }
            }

            private void Handle(TcpClient client)
            {
                var ns = client.GetStream();
                var buffer = new byte[16 * 1024];
                var head = new MemoryStream();
                int headerEnd = -1;
                while (headerEnd < 0)
                {
                    int n = ns.Read(buffer, 0, buffer.Length);
                    if (n <= 0) return;
                    head.Write(buffer, 0, n);
                    headerEnd = FindHeaderEnd(head.GetBuffer(), (int)head.Length);
                }

                byte[] all = head.ToArray();
                string headerText = Encoding.ASCII.GetString(all, 0, headerEnd);
                var lines = headerText.Split("\r\n");
                string path = lines[0].Split(' ').Length > 1 ? lines[0].Split(' ')[1] : "/";

                int contentLength = 0;
                foreach (var line in lines)
                {
                    int colon = line.IndexOf(':');
                    if (colon <= 0) continue;
                    if (line.Substring(0, colon).Trim().Equals("Content-Length", StringComparison.OrdinalIgnoreCase))
                    {
                        int.TryParse(line.Substring(colon + 1).Trim(), out contentLength);
                    }
                }

                int bodyStart = headerEnd + 4;
                var bodyBuf = new MemoryStream();
                bodyBuf.Write(all, bodyStart, all.Length - bodyStart);
                while (bodyBuf.Length < contentLength)
                {
                    int n = ns.Read(buffer, 0, buffer.Length);
                    if (n <= 0) break;
                    bodyBuf.Write(buffer, 0, n);
                }

                string body = Encoding.UTF8.GetString(bodyBuf.ToArray());
                LastPath = path;
                LastBody = body;
                Interlocked.Increment(ref Requests);

                var (status, respBody, delayMs) = Responder(path, body);
                if (delayMs > 0)
                {
                    // 分段等待：Dispose 时能及时退出（客户端超时场景）
                    int waited = 0;
                    while (waited < delayMs && !_stop)
                    {
                        Thread.Sleep(Math.Min(50, delayMs - waited));
                        waited += 50;
                    }
                }

                byte[] payload = Encoding.UTF8.GetBytes(respBody ?? "");
                string headOut = "HTTP/1.1 " + status + " " + ReasonOf(status) + "\r\n"
                    + "Content-Type: application/json; charset=utf-8\r\n"
                    + "Content-Length: " + payload.Length + "\r\n"
                    + "Connection: close\r\n\r\n";
                byte[] headBytes = Encoding.ASCII.GetBytes(headOut);
                ns.Write(headBytes, 0, headBytes.Length);
                ns.Write(payload, 0, payload.Length);
                ns.Flush();
            }

            private static string ReasonOf(int status) => status switch
            {
                200 => "OK",
                400 => "Bad Request",
                404 => "Not Found",
                500 => "Internal Server Error",
                502 => "Bad Gateway",
                _ => "Status",
            };

            private static int FindHeaderEnd(byte[] buf, int len)
            {
                for (int i = 0; i + 3 < len; i++)
                {
                    if (buf[i] == (byte)'\r' && buf[i + 1] == (byte)'\n'
                        && buf[i + 2] == (byte)'\r' && buf[i + 3] == (byte)'\n')
                    {
                        return i;
                    }
                }
                return -1;
            }

            public void Dispose()
            {
                _stop = true;
                try { _listener.Stop(); } catch { }
                try { _thread.Join(1000); } catch { }
            }
        }

        // ==================== 测试替身 ====================

        private sealed class FakeTransport : IPrintTransport
        {
            public int Calls;
            public int BytesWritten;
            /// <summary>下一次调用的异常（一次性；null=成功）</summary>
            public Exception? NextError;

            public void SendRaw(string ip, int port, byte[] bytes)
            {
                Calls++;
                if (NextError != null)
                {
                    var e = NextError;
                    NextError = null;
                    throw e;
                }
                BytesWritten += bytes?.Length ?? 0;
            }
        }

        private sealed class FakeApi : IPrintAgentApi
        {
            private readonly Queue<PrintTaskPollResponse> _polls = new();
            public readonly List<long> IntentIds = new();
            /// <summary>成功的 ack 批次（LastAck 取最后一次成功）</summary>
            public readonly List<List<PrintAckResult>> AckBatches = new();
            /// <summary>所有 ack 调用（含失败），用于断言重发次数与顺序</summary>
            public readonly List<List<PrintAckResult>> AckAttempts = new();
            public int AckCalls;
            /// <summary>C46-02：poll 调用次数（断言「暂停领取」时不被调用）</summary>
            public int PollCalls;
            /// <summary>C47-02：heartbeat-only 调用次数（断言暂停期间仍刷新心跳）</summary>
            public int HeartbeatCalls;
            /// <summary>下一次 IntentAsync 抛出的异常（null=成功）——C47-01 用它区分「明确拒绝」与「无法判定」</summary>
            public Exception? IntentError;
            public bool IntentThrows;
            /// <summary>C45-05：前 N 次 AckAsync 抛错（模拟 ack 丢包/断网），之后成功</summary>
            public int AckFailTimes;
            /// <summary>C48-04：心跳异常注入（配合 HeartbeatErrorTimes 限制次数；null=成功）</summary>
            public Exception? HeartbeatError;
            /// <summary>C48-04：HeartbeatError 生效的次数</summary>
            public int HeartbeatErrorTimes;

            public void QueueTask(params PrintTaskItem[] items)
            {
                _polls.Enqueue(new PrintTaskPollResponse
                {
                    Success = true,
                    Data = new PrintTaskPollData { Tasks = items.ToList(), Probe = new List<PrintProbeItem>() },
                });
            }

            public List<PrintAckResult> LastAck => AckBatches.Count > 0 ? AckBatches[^1] : new List<PrintAckResult>();
            public List<PrintAckResult> LastAttempt => AckAttempts.Count > 0 ? AckAttempts[^1] : new List<PrintAckResult>();

            public Task<PrintTaskPollResponse?> PollAsync(int max)
            {
                PollCalls++;
                var resp = _polls.Count > 0
                    ? _polls.Dequeue()
                    : new PrintTaskPollResponse
                    {
                        Success = true,
                        Data = new PrintTaskPollData { Tasks = new List<PrintTaskItem>(), Probe = new List<PrintProbeItem>() },
                    };
                return Task.FromResult<PrintTaskPollResponse?>(resp);
            }

            public Task IntentAsync(long taskId)
            {
                if (IntentError != null)
                {
                    var e = IntentError;
                    IntentError = null;
                    throw e;
                }
                if (IntentThrows) throw new InvalidOperationException("intent 上报失败（模拟断网）");
                IntentIds.Add(taskId);
                return Task.CompletedTask;
            }

            public Task HeartbeatAsync()
            {
                HeartbeatCalls++;
                if (HeartbeatError != null && HeartbeatErrorTimes > 0)
                {
                    HeartbeatErrorTimes--;
                    var e = HeartbeatError;
                    if (HeartbeatErrorTimes <= 0) HeartbeatError = null;
                    throw e;
                }
                return Task.CompletedTask;
            }

            public Task AckAsync(List<PrintAckResult> results, List<object> probe)
            {
                AckCalls++;
                AckAttempts.Add(new List<PrintAckResult>(results));
                if (AckFailTimes > 0)
                {
                    AckFailTimes--;
                    throw new HttpRequestException("ack 回传失败（模拟断网/网关超时）");
                }
                AckBatches.Add(new List<PrintAckResult>(results));
                return Task.CompletedTask;
            }
        }

        /// <summary>可控故障的内存台账（验证「落盘失败」分支；正常路径一律用真文件台账）</summary>
        private sealed class FaultyLedger : IPrintLedgerStore
        {
            public bool FailIntent;
            public bool FailDone;
            /// <summary>C45-04：MarkRetryable 落盘失败（磁盘变只读等）</summary>
            public bool FailMarkRetryable;
            /// <summary>C46-03：QueueAck 落盘失败（仅模拟 SendAcksAsync 的显式入队路径）</summary>
            public bool FailQueueAck;
            /// <summary>C46-03：ConfirmAck 落盘失败（ack 已受理但本地清不掉）</summary>
            public bool FailConfirmAck;
            /// <summary>C46-02：容量（≤0 = 不限制）</summary>
            public int AckCapacity { get; set; } = 0;

            private readonly Dictionary<long, string> _states = new();
            private readonly Dictionary<long, PrintAckOutboxItem> _acks = new();

            public LedgerLookup Check(long taskId)
            {
                var entry = _states.TryGetValue(taskId, out var s)
                    ? new PrintLedgerEntry { TaskId = taskId, ExecState = s }
                    : null;
                return new LedgerLookup { State = LedgerState.Ok, Entry = entry };
            }

            /// <summary>最近一次 WriteIntent 收到的真实认领次数/份数（审计字段回归）</summary>
            public int LastIntentAttempt = -1;
            public int LastIntentCopies = -1;

            public bool WriteIntent(long taskId, int attempt, string machineCode, string docType,
                                    int copies = 1)
            {
                LastIntentAttempt = attempt;
                LastIntentCopies = copies;
                if (FailIntent) return false;
                _states[taskId] = PrintLedger.StateIntent;
                return true;
            }

            public bool WriteDone(long taskId)
            {
                if (FailDone) return false;
                _states[taskId] = PrintLedger.StateDone;
                // 直接登记（不受 FailQueueAck 影响：该开关只用于模拟 SendAcksAsync 的显式入队）
                _acks[taskId] = new PrintAckOutboxItem
                {
                    TaskId = taskId, ExecState = "done", QueuedAt = DateTime.Now,
                };
                return true;
            }

            public bool MarkRetryable(long taskId, string errorCode, string reason)
            {
                if (FailMarkRetryable) return false;
                _states[taskId] = PrintLedger.StateRetry;
                return true;
            }

            public IReadOnlyList<long> StaleIntents(TimeSpan olderThan) => new List<long>();

            public bool QueueAck(long taskId, string execState, string errorCode, string error)
            {
                if (FailQueueAck) return false;
                if (AckCapacity > 0 && !_acks.ContainsKey(taskId) && _acks.Count >= AckCapacity) return false;
                _acks[taskId] = new PrintAckOutboxItem
                {
                    TaskId = taskId, ExecState = execState, ErrorCode = errorCode, Error = error,
                    QueuedAt = DateTime.Now,
                };
                return true;
            }

            public bool ConfirmAck(long taskId)
            {
                if (FailConfirmAck) return false;
                if (!_acks.TryGetValue(taskId, out var a)) return false;
                _acks.Remove(taskId);
                if (a.ExecState == "uncertain" && _states.ContainsKey(taskId))
                    _states[taskId] = PrintLedger.StateUncertain;
                return true;
            }

            public IReadOnlyList<PrintAckOutboxItem> PendingAcks(int max)
                => _acks.Values.OrderBy(a => a.QueuedAt).ThenBy(a => a.TaskId).Take(max).ToList();
        }
    }
}
