using System;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.Drawing.Imaging;
using System.Drawing.Printing;
using System.Drawing.Text;
using System.Globalization;
using System.Linq;
using System.Runtime.InteropServices;

namespace CashRegister
{
    /// <summary>打印机测试页内容</summary>
    internal sealed class PrinterTestInfo
    {
        public string ShopName { get; set; } = string.Empty;
        public string PrinterName { get; set; } = string.Empty;
        public string Type { get; set; } = string.Empty;
        public string Connection { get; set; } = string.Empty;
        public string Address { get; set; } = string.Empty;
        public string PaperSpec { get; set; } = string.Empty;
        public string Operator { get; set; } = string.Empty;
        /// <summary>输出通道说明，如「本机驱动」/「网络 192.168.1.143:9100」</summary>
        public string Source { get; set; } = string.Empty;
    }

    /// <summary>
    /// 小票打印 —— 结账单 / 预结单走小票机（热敏票据机）的 Windows 打印驱动，
    /// 与「开钱箱」共用同一台打印机（钱箱挂在它的 RJ11 口上）。
    ///
    /// 纸张：自动匹配驱动里宽度接近 80mm 的纸张（找不到则用驱动默认纸张）。
    /// 排版：等宽感观的小票样式 —— 抬头居中、菜品四列、金额右对齐、分隔线分节。
    /// </summary>
    internal static class ReceiptPrinter
    {
        /// <summary>打印结账小票，返回实际使用的打印机名</summary>
        public static string Print(ReceiptDto r)
        {
            var printers = CashDrawer.InstalledPrinters();
            string? name = CashDrawer.Resolve(printers);
            if (string.IsNullOrWhiteSpace(name))
                throw new InvalidOperationException(L.T("NoReceiptPrinter"));

            PrintTo(name!, r);
            return name!;
        }

        /// <summary>
        /// 打印前校验 V2 版式（fail-closed）：结构非法/图片不可读在 spool 之前失败，
        /// 避免打出半张默认票。layout=null 表示无自定义模板，保持旧固定版式。
        /// </summary>
        internal static void ValidatePayload(ReceiptDto r)
        {
            TicketLayoutRenderer.ValidateFor(r);
        }

        /// <summary>
        /// 旧固定版式的会员信息输出（离线隐私兜底）：
        /// OfflinePrivacy=true 时强制隐藏姓名/手机号/付款人姓名，不输出任何形式的 PII。
        /// </summary>
        internal static string LegacyMemberName(ReceiptDto r)
            => r.OfflinePrivacy ? "" : (r.MemberName ?? "");

        internal static string LegacyMemberPhone(ReceiptDto r)
            => r.OfflinePrivacy ? "" : (r.MemberPhone ?? "");

        internal static string LegacyPayerName(ReceiptDto r, string payerName)
            => r.OfflinePrivacy ? "" : (payerName ?? "");

        /// <summary>打印到指定的系统打印机（打印机管理页「打印测试」/ 指定设备出单用）</summary>
        public static void PrintTo(string printerName, ReceiptDto r)
        {
            if (string.IsNullOrWhiteSpace(printerName))
                throw new InvalidOperationException(L.T("NoPrinterSpecified"));
            ValidatePayload(r);

            using var pd = new PrintDocument();
            pd.PrinterSettings.PrinterName = printerName;
            if (!pd.PrinterSettings.IsValid)
                throw new InvalidOperationException(L.T("PrinterUnavailable", printerName));

            var paper = PickReceiptPaper(pd.PrinterSettings, NormalizePaperWidth(r.PaperWidth));
            if (paper != null) pd.DefaultPageSettings.PaperSize = paper;
            pd.DefaultPageSettings.Margins = new Margins(3, 3, 3, 3);
            pd.PrintController = new StandardPrintController();   // 不弹打印进度框

            pd.PrintPage += (s, e) =>
            {
                if (e.Graphics != null) Draw(e, r);
            };

            pd.Print();
        }

        /// <summary>
        /// 打印契约 receipt_json 票面到指定系统打印机（WP-08，R-8.7）。
        /// 入口：PrintAgent 的 local 路由（USB/蓝牙，系统驱动）——载荷由服务端 Planner
        /// 以 schemaVersion=1 生成（ReceiptJsonBuilder），此处不做任何取值/计价逻辑。
        /// </summary>
        internal static void PrintContractTo(string printerName, ReceiptDto r)
        {
            if (string.IsNullOrWhiteSpace(printerName))
                throw new PrintPrinterMissingException(L.T("NoPrinterSpecified"));
            ValidatePayload(r);

            using var pd = new PrintDocument();
            pd.PrinterSettings.PrinterName = printerName;
            if (!pd.PrinterSettings.IsValid)
                throw new PrintPrinterMissingException(L.T("PrinterUnavailable", printerName));

            var paper = PickReceiptPaper(pd.PrinterSettings, NormalizePaperWidth(r.PaperWidth));
            if (paper != null) pd.DefaultPageSettings.PaperSize = paper;
            pd.DefaultPageSettings.Margins = new Margins(3, 3, 3, 3);
            pd.PrintController = new StandardPrintController();

            pd.PrintPage += (s, e) =>
            {
                if (e.Graphics == null) return;
                var b = e.MarginBounds;
                if (b.Width < 100) b = e.PageBounds;
                RenderContract(e.Graphics, new RectangleF(b.Left, b.Top, b.Width, b.Height), r);
            };

            pd.Print();
        }

        /// <summary>
        /// 契约 receipt_json 排版（契约 §6.3；R-8.7「有值才渲染」）：
        /// title/subtitle/orderNo/tableNo/pickupNo/meta[]/items[]/summary[]/footer/printedAt
        /// 任一缺失留空不报错（向后兼容：现有本地 printReceipt 调用方新字段为空）。
        /// </summary>
        internal static void RenderContract(Graphics g, RectangleF area, ReceiptDto r)
        {
            // V2 自定义模板：字段开关/顺序/字号/对齐/隐私全部按服务端版式出票
            if (r.Layout != null)
            {
                TicketLayoutRenderer.Render(g, area, r, r.Layout);
                return;
            }
            g.TextRenderingHint = TextRenderingHint.SingleBitPerPixelGridFit;
            g.SmoothingMode = SmoothingMode.None;
            g.InterpolationMode = InterpolationMode.NearestNeighbor;

            // 左右各留 4 个点：阿拉伯/缅/藏文的字形超出测宽时不会被裁掉首尾。
            float leftX = area.Left + 12f;
            float W = area.Width - 20f;
            float y = area.Top + 4f;

            using var fShop = ReceiptFonts.Base(13f, FontStyle.Bold);
            using var fTitle = ReceiptFonts.Base(11f, FontStyle.Bold);
            using var fBold = ReceiptFonts.Base(9f, FontStyle.Bold);
            using var fNorm = ReceiptFonts.Base(8.5f, FontStyle.Regular);
            using var fSmall = ReceiptFonts.Base(7.5f, FontStyle.Regular);

            // ---------- 抬头：店名（本地调用方可能为空）+ 票面标题 + 副标题 ----------
            if (!string.IsNullOrWhiteSpace(r.ShopName))
                y = Center(g, r.ShopName, fShop, leftX, W, y, 2f);
            string contractTitle = L.DocTitle(r.Title, "DocSettle");
            if (!string.IsNullOrWhiteSpace(contractTitle))
                y = Center(g, contractTitle, fTitle, leftX, W, y, 2f);
            if (!string.IsNullOrWhiteSpace(r.Subtitle))
                y = Center(g, L.DocSubtitle(r.Subtitle), fNorm, leftX, W, y, 1.5f);
            y = Hr(g, leftX, W, y);

            // ---------- 单据键值：有值才渲染 ----------
            if (!string.IsNullOrWhiteSpace(r.PickupNo))
                y = Center(g, L.T("PickupNo") + "  " + r.PickupNo, fTitle, leftX, W, y, 1.5f);
            if (!string.IsNullOrWhiteSpace(r.OrderNo)) y = KV(g, L.T("OrderNoLabel"), "#" + r.OrderNo, fNorm, leftX, W, y);
            if (!string.IsNullOrWhiteSpace(r.TableNo))
            {
                string t = r.TableNo;
                if (!string.IsNullOrWhiteSpace(r.Area)) t += "（" + r.Area + "）";
                y = KV(g, L.T("TableLabel"), t, fNorm, leftX, W, y);
            }
            if (!string.IsNullOrWhiteSpace(r.Operator)) y = KV(g, L.T("OperatorLabel"), r.Operator, fNorm, leftX, W, y);
            if (!string.IsNullOrWhiteSpace(r.Remark)) y = KV(g, L.T("RemarkLabel"), r.Remark, fNorm, leftX, W, y);

            // ---------- meta[]：时间 / 操作员 等（契约 §9.2 label 由服务端下发） ----------
            if (r.Meta != null && r.Meta.Count > 0)
            {
                foreach (var m in r.Meta)
                {
                    if (m == null || string.IsNullOrWhiteSpace(m.Label)) continue;
                    y = KV(g, L.MetaLabel(m.Label), m.Value ?? string.Empty, fNorm, leftX, W, y);
                }
            }

            // ---------- 明细：品名（规格/SKU）+ 加料/做法 + 数量/单价/金额 ----------
            y = Hr(g, leftX, W, y);
            y = HeaderRow(g, fBold, leftX, W, y);
            if (r.Items == null || r.Items.Count == 0)
            {
                y = Center(g, L.T("NoItems"), fNorm, leftX, W, y, 2f);
            }
            else
            {
                double qtySum = 0;
                double amtSum = 0;
                foreach (var it in r.Items)
                {
                    if (it == null) continue;
                    double qty = it.Qty;
                    // amount 取服务端下发值；缺失（旧调用方/0）时按等式回算
                    double amt = it.Amount > 0.005 ? it.Amount : Math.Round(it.Price * qty, 2);
                    qtySum += qty;
                    amtSum = Math.Round(amtSum + amt, 2);
                    string name = it.Name ?? string.Empty;
                    if (!string.IsNullOrWhiteSpace(it.SkuName))
                        name = string.IsNullOrWhiteSpace(name) ? it.SkuName : name + "·" + it.SkuName;
                    y = ItemRow(g, fNorm, leftX, W, y, name, it.Spec ?? string.Empty, qty, it.Price, amt,
                        it.Addon ?? string.Empty, it.Taste ?? string.Empty, it.Note ?? string.Empty);
                }
                y = Hr(g, leftX, W, y);
                y = LR(g, L.T("QtyTotal") + " " + Num(qtySum), Money(amtSum), fSmall, leftX, W, y);
            }

            // ---------- summary[]：合计等（后厨类为空数组 → 不渲染） ----------
            if (r.Summary != null && r.Summary.Count > 0)
            {
                foreach (var s in r.Summary)
                {
                    if (s == null || string.IsNullOrWhiteSpace(s.Label)) continue;
                    y = LR(g, s.Label, s.Value ?? string.Empty, fBold, leftX, W, y);
                }
            }

            // ---------- 页脚 ----------
            y = Hr(g, leftX, W, y);
            if (!string.IsNullOrWhiteSpace(r.Footer))
                y = Center(g, r.Footer, fSmall, leftX, W, y, 1.5f);
            if (!string.IsNullOrWhiteSpace(r.PrintedAt))
                y = Center(g, L.T("GeneratedAt", r.PrintedAt), fSmall, leftX, W, y, 1.5f);
        }

        /// <summary>打印机管理「打印测试」：真实出纸，验证连接 / 走纸 / 切纸</summary>
        public static string PrintTestPage(string printerName, PrinterTestInfo info)
        {
            if (string.IsNullOrWhiteSpace(printerName))
                throw new InvalidOperationException(L.T("NoPrinterSpecified"));

            using var pd = new PrintDocument();
            pd.PrinterSettings.PrinterName = printerName;
            if (!pd.PrinterSettings.IsValid)
                throw new InvalidOperationException(L.T("PrinterUnavailable", printerName));

            var paper = PickReceiptPaper(pd.PrinterSettings, PaperWidthFromSpec(info.PaperSpec));
            if (paper != null) pd.DefaultPageSettings.PaperSize = paper;
            pd.DefaultPageSettings.Margins = new Margins(3, 3, 3, 3);
            pd.PrintController = new StandardPrintController();

            pd.PrintPage += (s, e) =>
            {
                if (e.Graphics == null) return;
                var b = e.MarginBounds;
                if (b.Width < 100) b = e.PageBounds;
                RenderTest(e.Graphics, new RectangleF(b.Left, b.Top, b.Width, b.Height), info);
            };

            pd.Print();
            return printerName;
        }

        /// <summary>测试页排版（坐标单位 1/100 英寸，与打印一致）</summary>
        internal static void RenderTest(Graphics g, RectangleF area, PrinterTestInfo r)
        {
            g.TextRenderingHint = TextRenderingHint.SingleBitPerPixelGridFit;
            g.SmoothingMode = SmoothingMode.None;
            g.InterpolationMode = InterpolationMode.NearestNeighbor;

            float leftX = area.Left + 12f, W = area.Width - 20f, y = area.Top + 4f;

            using var fShop = ReceiptFonts.Base(13f, FontStyle.Bold);
            using var fTitle = ReceiptFonts.Base(11f, FontStyle.Bold);
            using var fBold = ReceiptFonts.Base(9f, FontStyle.Bold);
            using var fNorm = ReceiptFonts.Base(8.5f, FontStyle.Regular);
            using var fSmall = ReceiptFonts.Base(7.5f, FontStyle.Regular);

            y = Center(g, string.IsNullOrWhiteSpace(r.ShopName) ? L.T("BrandName") : r.ShopName, fShop, leftX, W, y, 3f);
            y = Center(g, L.T("PrinterTestPage"), fTitle, leftX, W, y, 3f);
            y = Hr(g, leftX, W, y);

            y = KV(g, L.T("DeviceName"), r.PrinterName, fNorm, leftX, W, y);
            y = KV(g, L.T("DeviceType"), r.Type, fNorm, leftX, W, y);
            y = KV(g, L.T("ConnectionType"), r.Connection, fNorm, leftX, W, y);
            y = KV(g, L.T("AddressLabel"), string.IsNullOrWhiteSpace(r.Address) ? "—" : r.Address, fNorm, leftX, W, y);
            if (!string.IsNullOrWhiteSpace(r.PaperSpec)) y = KV(g, L.T("PaperSize"), r.PaperSpec, fNorm, leftX, W, y);
            if (!string.IsNullOrWhiteSpace(r.Source)) y = KV(g, L.T("OutputChannel"), r.Source, fNorm, leftX, W, y);
            if (!string.IsNullOrWhiteSpace(r.Operator)) y = KV(g, L.T("OperatorLabel"), r.Operator, fNorm, leftX, W, y);
            y = KV(g, L.T("PrintTime"), DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss", CultureInfo.InvariantCulture), fSmall, leftX, W, y);

            y = Hr(g, leftX, W, y);
            y = Center(g, L.T("TestSuccess1"), fNorm, leftX, W, y, 1.5f);
            y = Center(g, L.T("TestSuccess2"), fNorm, leftX, W, y, 3f);
            y = Hr(g, leftX, W, y);
            y = Center(g, L.T("TestFooter"), fBold, leftX, W, y, 2f);
            y = Center(g, L.T("TestNoKeep"), fSmall, leftX, W, y, 2f);
        }

        /// <summary>目标纸宽只接受 58/80；旧调用方未下发时按 80mm。</summary>
        private static int NormalizePaperWidth(int widthMm)
            => widthMm == 58 ? 58 : 80;

        private static int PaperWidthFromSpec(string? paperSpec)
            => !string.IsNullOrWhiteSpace(paperSpec)
               && paperSpec.Contains("58", StringComparison.Ordinal)
                ? 58
                : 80;

        /// <summary>挑一张宽度最接近目标纸宽的纸张；没有对应纸张时返回 null 使用驱动默认。</summary>
        private static PaperSize? PickReceiptPaper(PrinterSettings ps, int preferredMm)
        {
            PaperSize? best = null;
            float bestDiff = float.MaxValue;
            try
            {
                foreach (PaperSize p in ps.PaperSizes)
                {
                    float mm = p.Width / 100f * 25.4f;
                    if (mm < 45 || mm > 90) continue;
                    float diff = Math.Abs(mm - preferredMm);
                    if (diff < bestDiff)
                    {
                        best = p;
                        bestDiff = diff;
                    }
                }
            }
            catch { /* 拿不到纸张列表就用默认 */ }
            return best;
        }

        // ===================== 排版绘制 =====================

        private static void Draw(PrintPageEventArgs e, ReceiptDto r)
        {
            var b = e.MarginBounds;
            if (b.Width < 100) b = e.PageBounds;     // 驱动边距异常时退回整页
            Render(e.Graphics!, new RectangleF(b.Left, b.Top, b.Width, b.Height), r);
        }

        /// <summary>把结账清单排版绘制到指定区域（坐标单位 = 1/100 英寸，与打印时一致）</summary>
        internal static void Render(Graphics g, RectangleF area, ReceiptDto r)
        {
            // V2 自定义模板（local 收银端出单）：与预览/ESC-POS 同源语义
            if (r.Layout != null)
            {
                TicketLayoutRenderer.Render(g, area, r, r.Layout);
                return;
            }
            g.TextRenderingHint = TextRenderingHint.SingleBitPerPixelGridFit;   // 热敏点阵更锐利
            g.SmoothingMode = SmoothingMode.None;
            g.InterpolationMode = InterpolationMode.NearestNeighbor;

            // 左右各留 4 个点：阿拉伯/缅/藏文的字形超出测宽时不会被裁掉首尾。
            float leftX = area.Left + 12f;
            float W = area.Width - 20f;
            float y = area.Top + 4f;
            float right = leftX + W;

            using var fShop = ReceiptFonts.Base(13f, FontStyle.Bold);
            using var fTitle = ReceiptFonts.Base(10f, FontStyle.Bold);
            using var fBold = ReceiptFonts.Base(9f, FontStyle.Bold);
            using var fNorm = ReceiptFonts.Base(8.5f, FontStyle.Regular);
            using var fSmall = ReceiptFonts.Base(7.5f, FontStyle.Regular);

            // 客单（点餐单）：只给顾客核对菜品，不出现收款明细 / 实收找零 / 结清状态
            bool isGuest = string.Equals(r.DocType, "guest", StringComparison.OrdinalIgnoreCase);

            // ---------- 抬头 ----------
            y = Center(g, string.IsNullOrWhiteSpace(r.ShopName) ? L.T("CashierReceipt") : r.ShopName, fShop, leftX, W, y, 3f);
            y = Center(g, L.DocTitle(r.Title, isGuest ? "DocGuest" : "DocSettle"), fTitle, leftX, W, y, 3f);
            if (!string.IsNullOrWhiteSpace(r.Address)) y = Center(g, r.Address, fSmall, leftX, W, y, 0.5f);
            if (!string.IsNullOrWhiteSpace(r.Phone)) y = Center(g, L.T("PhonePrefix", r.Phone), fSmall, leftX, W, y, 1f);
            y = Hr(g, leftX, W, y);

            // 收银点餐：顾客小票与结账小票都打同一个取餐号，并醒目放在单据头部。
            if (!string.IsNullOrWhiteSpace(r.PickupNo))
            {
                y = Center(g, L.T("PickupNo") + "  " + r.PickupNo, fTitle, leftX, W, y, 2f);
                y = Center(g, L.T("PickupWait"), fSmall, leftX, W, y, 2f);
            }

            // ---------- 单据信息 ----------
            if (!string.IsNullOrWhiteSpace(r.OrderNo)) y = KV(g, L.T("OrderNoLabel"), "#" + r.OrderNo, fNorm, leftX, W, y);
            if (!string.IsNullOrWhiteSpace(r.TableNo))
            {
                string t = r.TableNo;
                if (!string.IsNullOrWhiteSpace(r.Area)) t += "（" + r.Area + "）";
                if (r.People > 0) t += "  " + L.T("PersonSuffix", r.People);
                y = KV(g, L.T("TableLabel"), t, fNorm, leftX, W, y);
            }
            else if (r.People > 0)
            {
                y = KV(g, L.T("PersonCount"), L.T("PersonSuffix", r.People), fNorm, leftX, W, y);
            }
            if (!string.IsNullOrWhiteSpace(r.OpenTime))
                y = KV(g, L.T(string.IsNullOrWhiteSpace(r.PickupNo) ? "OpenTable" : "PlaceOrder"), r.OpenTime, fNorm, leftX, W, y);
            if (!string.IsNullOrWhiteSpace(r.Waiter)) y = KV(g, L.T("Waiter"), r.Waiter, fNorm, leftX, W, y);
            if (!string.IsNullOrWhiteSpace(r.Operator)) y = KV(g, L.T("Cashier"), r.Operator, fNorm, leftX, W, y);
            y = KV(g, L.T("PrintTime"), DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss", CultureInfo.InvariantCulture), fSmall, leftX, W, y);

            // ---------- 菜品明细 ----------
            y = Hr(g, leftX, W, y);
            y = HeaderRow(g, fBold, leftX, W, y);

            double qtySum = 0;
            double amtSum = 0;
            if (r.Items.Count == 0)
            {
                y = Center(g, L.T("NoItems"), fNorm, leftX, W, y, 2f);
            }
            else
            {
                foreach (var it in r.Items)
                {
                    double qty = it.Qty;
                    double amt = Math.Round(it.Price * qty, 2);
                    qtySum += qty;
                    amtSum = Math.Round(amtSum + amt, 2);
                    y = ItemRow(g, fNorm, leftX, W, y, it.Name, it.Spec, qty, it.Price, amt,
                        it.Addon, it.Taste, it.Note);
                }
            }

            y = Hr(g, leftX, W, y);
            y = LR(g, L.T("ItemCount", r.Items.Count), L.T("QtyTotal") + " " + Num(qtySum), fSmall, leftX, W, y);
            if (Math.Abs(amtSum - r.TotalAmount) > 0.01 && amtSum > 0)
                y = LR(g, L.T("DishSubtotal"), Money(amtSum), fNorm, leftX, W, y);

            // ---------- 活动优惠 ----------
            if (r.PromoAmount > 0.005)
            {
                string promoLabel = L.T("Promotion");
                if (!string.IsNullOrWhiteSpace(r.PromoName))
                {
                    string pn = r.PromoName.Trim();
                    if (pn.Length > 12) pn = pn.Substring(0, 12);
                    promoLabel += "(" + pn + ")";
                }
                y = LR(g, promoLabel, "-" + Money(r.PromoAmount), fNorm, leftX, W, y);
            }

            // ---------- 会员折扣 ----------
            if (r.MemberDiscount > 0.005)
            {
                string mbrLabel = L.T("MemberDiscount");
                if (!string.IsNullOrWhiteSpace(r.MemberLevel))
                    mbrLabel += L.T("MemberSuffix", r.MemberLevel.Trim());
                y = LR(g, mbrLabel, "-" + Money(r.MemberDiscount), fNorm, leftX, W, y);
            }

            // ---------- 会员券抵扣 ----------
            if (r.CouponDiscount > 0.005)
            {
                string cpnLabel = string.IsNullOrWhiteSpace(r.CouponName) ? L.T("Coupon") : r.CouponName.Trim();
                y = LR(g, cpnLabel, "-" + Money(r.CouponDiscount), fNorm, leftX, W, y);
            }

            // ---------- 服务费 / 税额 ----------
            if (r.ServiceFee > 0.005)
            {
                string svcLabel = L.T("ServiceFee");
                if (!string.IsNullOrWhiteSpace(r.ServiceMode))
                    svcLabel += r.ServiceMode == "比例" ? "(" + r.ServiceRate.ToString("0.##", CultureInfo.InvariantCulture) + "%)"
                        : r.ServiceMode == "人头" ? L.T("PerPerson", r.ServiceRate.ToString("0.##", CultureInfo.InvariantCulture))
                        : L.T("Fixed");
                y = LR(g, svcLabel, "+" + Money(r.ServiceFee), fNorm, leftX, W, y);
            }
            if (r.TaxAmount > 0.005)
                y = LR(g, L.T("TaxIncluded"), Money(r.TaxAmount), fSmall, leftX, W, y);

            y = LR(g, L.T("AmountDue"), Money(r.TotalAmount), fBold, leftX, W, y);

            // ---------- 收款明细（客单不出这一块） ----------
            if (!isGuest)
            {
                y = Hr(g, leftX, W, y);
                y = g_Text(g, L.T("PaymentDetails"), fBold, leftX, y, 2f);
                if (r.Payments.Count == 0)
                {
                    y = g_Text(g, "  " + L.T("NotPaid"), fNorm, leftX, y, 2f);
                }
                else
                {
                    int i = 0;
                    foreach (var p in r.Payments)
                    {
                        i++;
                        string left = "  " + i + ". ";
                        string payer = LegacyPayerName(r, p.PayerName);
                        if (!string.IsNullOrWhiteSpace(payer)) left += payer + "  ";
                        left += string.IsNullOrWhiteSpace(p.Method) ? L.T("PaymentFallback") : p.Method;
                        double got = Math.Round(p.Amount + p.BalanceUsed, 2);
                        y = LR(g, left, Money(got), fNorm, leftX, W, y);
                        if (p.ChangeAmount > 0.005)
                            y = LR(g, "     " + L.T("Change"), "-" + Money(p.ChangeAmount), fSmall, leftX, W, y);
                    }
                }

                y = Hr(g, leftX, W, y);
                y = LR(g, L.T("ReceivedTotal"), Money(r.Received), fBold, leftX, W, y);
                if (r.BalanceUsed > 0.005) y = LR(g, L.T("BalanceUsed"), Money(r.BalanceUsed), fNorm, leftX, W, y);
                y = LR(g, L.T("Change"), Money(r.Change), fNorm, leftX, W, y);
                if (r.Remain > 0.005)
                    y = LR(g, L.T("RemainDue"), Money(r.Remain), fBold, leftX, W, y);
                if (!string.IsNullOrWhiteSpace(r.PayMethod)) y = KV(g, L.T("PaymentMethod"), r.PayMethod, fNorm, leftX, W, y);
                string memberName = LegacyMemberName(r);
                if (!string.IsNullOrWhiteSpace(memberName))
                {
                    string m = memberName;
                    string memberPhone = LegacyMemberPhone(r);
                    if (!string.IsNullOrWhiteSpace(memberPhone)) m += "  " + memberPhone;
                    y = KV(g, L.T("Member"), m, fNorm, leftX, W, y);
                }
            }
            if (!string.IsNullOrWhiteSpace(r.Remark)) y = KV(g, L.T("RemarkLabel"), r.Remark, fNorm, leftX, W, y);

            // ---------- 页脚 ----------
            y = Hr(g, leftX, W, y);
            if (isGuest) y = Center(g, L.T("GuestFooter"), fSmall, leftX, W, y, 2f);
            else y = Center(g, L.T(r.Settled ? "SettledFooter" : "UnsettledFooter"), fSmall, leftX, W, y, 2f);
            y = Center(g, L.T("ThankYou"), fBold, leftX, W, y, 2f);
            y = Center(g, L.T("KeepReceipt"), fSmall, leftX, W, y, 2f);
        }

        /// <summary>打印交班单（真实统计 + 订单明细 + 菜品销量汇总），走收银小票机，返回实际使用的打印机名</summary>
        public static string PrintShift(ShiftDto r)
        {
            var printers = CashDrawer.InstalledPrinters();
            string? name = CashDrawer.Resolve(printers);
            if (string.IsNullOrWhiteSpace(name))
                throw new InvalidOperationException(L.T("NoReceiptPrinter"));

            using var pd = new PrintDocument();
            pd.PrinterSettings.PrinterName = name;
            if (!pd.PrinterSettings.IsValid)
                throw new InvalidOperationException(L.T("PrinterUnavailable", name));

            var paper = PickReceiptPaper(pd.PrinterSettings, 80);
            if (paper != null) pd.DefaultPageSettings.PaperSize = paper;
            pd.DefaultPageSettings.Margins = new Margins(3, 3, 3, 3);
            pd.PrintController = new StandardPrintController();   // 不弹打印进度框

            pd.PrintPage += (s, e) =>
            {
                if (e.Graphics == null) return;
                var b = e.MarginBounds;
                if (b.Width < 100) b = e.PageBounds;
                RenderShift(e.Graphics, new RectangleF(b.Left, b.Top, b.Width, b.Height), r);
            };

            pd.Print();
            return name;
        }

        /// <summary>交班单排版：收款汇总 / 订单概况 / 现金清点 / 订单明细 / 菜品销量汇总</summary>
        internal static void RenderShift(Graphics g, RectangleF area, ShiftDto r)
        {
            g.TextRenderingHint = TextRenderingHint.SingleBitPerPixelGridFit;
            g.SmoothingMode = SmoothingMode.None;
            g.InterpolationMode = InterpolationMode.NearestNeighbor;

            // 左右各留 4 个点：阿拉伯/缅/藏文的字形超出测宽时不会被裁掉首尾。
            float leftX = area.Left + 12f;
            float W = area.Width - 20f;
            float y = area.Top + 4f;
            float bottom = area.Bottom - 20f;   // 热敏驱动页高有限时防溢出（超出部分标注略）

            using var fTitle = ReceiptFonts.Base(11f, FontStyle.Bold);
            using var fBold = ReceiptFonts.Base(9f, FontStyle.Bold);
            using var fNorm = ReceiptFonts.Base(8.5f, FontStyle.Regular);
            using var fSmall = ReceiptFonts.Base(7.5f, FontStyle.Regular);

            // ---------- 抬头 ----------
            y = Center(g, L.T("ShiftTitle"), fTitle, leftX, W, y, 2f);
            y = Center(g, L.T("StatsDate", DateTime.Now.ToString("yyyy-MM-dd", CultureInfo.InvariantCulture)), fNorm, leftX, W, y, 1f);
            if (!string.IsNullOrWhiteSpace(r.Operator)) y = KV(g, L.T("Cashier"), r.Operator, fNorm, leftX, W, y);
            y = KV(g, L.T("PrintTime"), DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss", CultureInfo.InvariantCulture), fSmall, leftX, W, y);

            // ---------- 收款汇总 ----------
            double P(string k) => r.Payments.TryGetValue(k, out var v) ? v : 0;
            y = Hr(g, leftX, W, y);
            y = g_Text(g, L.T("PaymentSummary"), fBold, leftX, y, 2f);
            y = LR(g, "  " + L.T("ScanPay"), Money(P("scan")), fNorm, leftX, W, y);
            y = LR(g, "  " + L.T("Cash"), Money(P("cash")), fNorm, leftX, W, y);
            y = LR(g, "  " + L.T("BankCard"), Money(P("card")), fNorm, leftX, W, y);
            y = LR(g, "  " + L.T("MemberBalance"), Money(P("member")), fNorm, leftX, W, y);
            if (Math.Abs(P("group")) > 0.005) y = LR(g, "  " + L.T("GroupCoupon"), Money(P("group")), fNorm, leftX, W, y);
            if (Math.Abs(P("refund")) > 0.005) y = LR(g, "  " + L.T("Refund"), "-" + Money(Math.Abs(P("refund"))), fNorm, leftX, W, y);
            if (r.DiscountTotal > 0.005)
                y = LR(g, "  " + L.T("DiscountTotal"), "-" + Money(r.DiscountTotal), fNorm, leftX, W, y);
            y = LR(g, L.T("ShiftReceived"), Money(r.TotalAmount), fBold, leftX, W, y, 2f);

            // ---------- 订单概况 ----------
            y = Hr(g, leftX, W, y);
            string doneLine = L.T("DoneCount", r.DoneCount) + " · " + L.T("PendingCount", r.PendingCount);
            if (r.RefundCount > 0) doneLine += " · " + L.T("RefundCount", r.RefundCount);
            y = g_Text(g, doneLine, fNorm, leftX, y, 2f);

            // ---------- 现金清点 ----------
            y = Hr(g, leftX, W, y);
            y = g_Text(g, L.T("CashCount"), fBold, leftX, y, 2f);
            y = LR(g, "  " + L.T("OpeningCash"), Money(r.OpeningCash), fNorm, leftX, W, y);
            y = LR(g, "  " + L.T("CashIncome"), Money(r.CashIncome), fNorm, leftX, W, y);
            if (r.CashExpense > 0.005) y = LR(g, "  " + L.T("CashExpense"), "-" + Money(r.CashExpense), fNorm, leftX, W, y);
            y = LR(g, "  " + L.T("ExpectedCash"), Money(r.ExpectedCash), fNorm, leftX, W, y);
            if (r.ActualCash > 0.005)
            {
                y = LR(g, "  " + L.T("ActualCash"), Money(r.ActualCash), fNorm, leftX, W, y);
                double diff = Math.Round(r.ActualCash - r.ExpectedCash, 2);
                y = LR(g, "  " + L.T("Variance"), (diff >= 0 ? "+" : "") + Money(diff), fBold, leftX, W, y, 2f);
            }

            // ---------- 订单明细（每单一行：时间 桌台 单号尾号 方式 金额） ----------
            y = Hr(g, leftX, W, y);
            y = g_Text(g, L.T("OrderDetailsCount", r.Details.Count), fBold, leftX, y, 2f);
            if (r.Details.Count == 0)
            {
                y = g_Text(g, "  " + L.T("NoPayments"), fNorm, leftX, y, 2f);
            }
            else
            {
                foreach (var d in r.Details)
                {
                    if (y > bottom) { y = g_Text(g, "  " + L.T("DetailsOmitted"), fSmall, leftX, y, 2f); break; }
                    string no = d.OrderNo.Length > 6 ? d.OrderNo.Substring(d.OrderNo.Length - 6) : d.OrderNo;
                    string left = "  " + (string.IsNullOrWhiteSpace(d.Time) ? "--:--" : d.Time) + " "
                        + (string.IsNullOrWhiteSpace(d.TableNo) ? "—" : d.TableNo) + " #" + no + " "
                        + (string.IsNullOrWhiteSpace(d.PayMethod) ? L.T(d.Settled ? "SettledShort" : "UnsettledShort") : d.PayMethod);
                    if (!d.Settled) left += L.T("UnsettledSuffix");
                    y = LR(g, left, Money(d.Amount), fNorm, leftX, W, y);
                }
            }

            // ---------- 菜品销量汇总 ----------
            if (r.Sold.Count > 0)
            {
                y = Hr(g, leftX, W, y);
                y = g_Text(g, L.T("SoldSummary", r.Sold.Count), fBold, leftX, y, 2f);
                foreach (var it in r.Sold)
                {
                    if (y > bottom) { y = g_Text(g, "  " + L.T("SoldOmitted"), fSmall, leftX, y, 2f); break; }
                    string nm = it.Name.Length > 10 ? it.Name.Substring(0, 10) : it.Name;
                    y = LR(g, "  " + nm + " ×" + Num(it.Qty), Money(it.Amount), fNorm, leftX, W, y);
                }
            }

            // ---------- 页脚 ----------
            y = Hr(g, leftX, W, y);
            y = Center(g, L.T("SignatureFooter"), fSmall, leftX, W, y, 1.5f);
            y = Center(g, L.T("TestFooter"), fSmall, leftX, W, y, 2f);
        }

        // ---------- 基础绘制原语 ----------
        // 票据金额/数量固定用不变文化：阿拉伯语/泰语等本地日历和数字形状不能影响票面金额。
        private static string Money(double n) => Math.Round(n, 2).ToString("0.00", CultureInfo.InvariantCulture);

        /// <summary>
        /// 页面单位（Display，打印机为 1/100 英寸）与设备像素的换算系数：
        /// 每设备像素对应的页面单位数 = 100 / DpiX。
        /// TextRenderer（GDI）按设备像素测量/绘制，而票面版面按页面单位计算，
        /// 不换算会在 203dpi 热敏机上把可用宽度算成一半，导致提前折行、表头叠字
        /// （2026-11-17 前台票排版故障根因）。
        /// </summary>
        private static float UnitsPerPixel(Graphics g)
            => g.DpiX > 0f ? 100f / g.DpiX : 1f;

        private static string Num(double n) => n == Math.Floor(n)
            ? ((int)n).ToString(CultureInfo.InvariantCulture)
            : n.ToString("0.##", CultureInfo.InvariantCulture);

        /// <summary>
        /// 字体渲染门禁：用生产绘制路径把文字画到白底位图，返回深色像素数。
        /// 资源存在但字体缺字形时 GDI+ 不画任何像素，值为 0，测试据此失败。
        /// </summary>
        internal static int CountTextInkPixels(string text, float pointSize, FontStyle style)
        {
            if (string.IsNullOrWhiteSpace(text)) return 0;
            const int width = 1000;
            const int height = 500;
            using var bitmap = new Bitmap(width, height, PixelFormat.Format32bppArgb);
            bitmap.SetResolution(203, 203);   // 与热敏打印机一致，避免 96dpi 小字号误判
            using (var graphics = Graphics.FromImage(bitmap))
            {
                graphics.Clear(Color.White);
                graphics.TextRenderingHint = TextRenderingHint.SingleBitPerPixelGridFit;
                using Font font = ReceiptFonts.Base(pointSize, style);
                ReceiptText.DrawWrapped(graphics, text, font,
                    new RectangleF(2, 2, width - 4, height - 4), StringAlignment.Near);
            }

            BitmapData data = bitmap.LockBits(
                new Rectangle(0, 0, width, height), ImageLockMode.ReadOnly, PixelFormat.Format32bppArgb);
            try
            {
                int bytes = Math.Abs(data.Stride) * height;
                byte[] buffer = new byte[bytes];
                Marshal.Copy(data.Scan0, buffer, 0, bytes);
                int ink = 0;
                for (int i = 0; i + 3 < bytes; i += 4)
                {
                    if (buffer[i] < 245 || buffer[i + 1] < 245 || buffer[i + 2] < 245)
                        ink++;
                }
                return ink;
            }
            finally
            {
                bitmap.UnlockBits(data);
            }
        }

        internal static string FontDiagnostics()
            => ReceiptFonts.DescribeFamilies() + " | errors="
               + string.Join("; ", ReceiptFonts.LoadErrors);

        /// <summary>居中一行（复杂文字逐段回退字体）</summary>
        private static float Center(Graphics g, string text, Font f, float leftX, float W, float y, float gapAfter)
        {
            if (string.IsNullOrEmpty(text)) return y;
            float up = UnitsPerPixel(g);
            SizeF sz = ReceiptText.MeasureWrapped(g, text, f, W, up);
            ReceiptText.DrawWrapped(g, text, f,
                new RectangleF(leftX, y, W, sz.Height), StringAlignment.Center, up);
            return y + sz.Height + gapAfter;
        }

        /// <summary>左对齐一行</summary>
        private static float g_Text(Graphics g, string text, Font f, float leftX, float y, float gapAfter)
        {
            float up = UnitsPerPixel(g);
            SizeF sz = ReceiptText.MeasureLine(g, text, f, up);
            ReceiptText.DrawLine(g, text, f, leftX, y, up);
            return y + sz.Height + gapAfter;
        }

        /// <summary>标签：值（值紧跟标签，过长自动换行）</summary>
        private static float KV(Graphics g, string k, string v, Font f, float leftX, float W, float y, float gapAfter = 1.5f)
        {
            float up = UnitsPerPixel(g);
            string label = k + ": ";
            SizeF szk = ReceiptText.MeasureLine(g, label, f, up);
            ReceiptText.DrawLine(g, label, f, leftX, y, up);
            float vx = leftX + szk.Width;
            float vw = Math.Max(10f, leftX + W - vx);
            SizeF szv = ReceiptText.MeasureWrapped(g, v, f, vw, up);
            ReceiptText.DrawWrapped(g, v, f,
                new RectangleF(vx, y, vw, szv.Height), StringAlignment.Near, up);
            return y + Math.Max(szk.Height, szv.Height) + gapAfter;
        }

        /// <summary>左文本 + 右文本（同一行，右侧右对齐；左侧过长时自动换行）</summary>
        private static float LR(Graphics g, string left, string right, Font f, float leftX, float W, float y, float gapAfter = 1.5f)
        {
            float up = UnitsPerPixel(g);
            SizeF szr = ReceiptText.MeasureLine(g, right, f, up);
            float rightX = leftX + W - szr.Width - 4f;
            float maxLeft = Math.Max(10f, W - szr.Width - 10f);
            SizeF szl = ReceiptText.MeasureWrapped(g, left, f, maxLeft, up);
            ReceiptText.DrawWrapped(g, left, f,
                new RectangleF(leftX, y, maxLeft, szl.Height), StringAlignment.Near, up);
            ReceiptText.DrawLine(g, right, f, rightX, y, up);
            return y + Math.Max(szl.Height, szr.Height) + gapAfter;
        }

        /// <summary>右对齐一个文本（返回其高度）</summary>
        private static float RightAt(Graphics g, string text, Font f, float right, float y)
        {
            float up = UnitsPerPixel(g);
            SizeF sz = ReceiptText.MeasureLine(g, text, f, up);
            ReceiptText.DrawLine(g, text, f, right - sz.Width, y, up);
            return sz.Height;
        }

        /// <summary>分隔线</summary>
        private static float Hr(Graphics g, float leftX, float W, float y)
        {
            y += 3f;
            using var pen = new Pen(Color.Black, 1.6f);
            g.DrawLine(pen, leftX, y, leftX + W, y);
            return y + 5f;
        }

        // ---------- 菜品表 ----------

        /// <summary>
        /// 列宽：拉丁/CJK 用原比例；缅甸/高棉/老挝/泰/藏/阿拉伯等文字较长，
        /// 收窄品名列、放宽数量与单价列，避免表头互相压盖。
        ///
        /// 默认列宽 40/14/21（金额 25%）：58mm 小票机可打印宽约 189 单位、
        /// 版面 W≈169 单位，原 44/14/19（金额 23%）会让"数量/单价/金额"三列
        /// 只剩 1~2 单位的缝，打印出来数字粘在一起（2026-11-17 前台票反馈）。
        /// </summary>
        private const float ColNameDefault = 0.40f;
        private const float ColQtyDefault = 0.14f;
        private const float ColPriceDefault = 0.21f;

        private static (float Name, float Qty, float Price) ColSpec()
        {
            string sample = L.T("ColumnQty") + L.T("ColumnUnitPrice");
            bool wide = sample.Any(c => ReceiptFonts.ScriptOf(c) != ReceiptScript.Default);
            return wide ? (0.36f, 0.22f, 0.20f) : (ColNameDefault, ColQtyDefault, ColPriceDefault);
        }

        private static float HeaderRow(Graphics g, Font f, float leftX, float W, float y)
        {
            var (colName, colQty, colPrice) = ColSpec();
            float x2 = leftX + W * colName;
            float x3 = x2 + W * colQty;
            float x4 = x3 + W * colPrice;
            float amountWidth = W * (1 - colName - colQty - colPrice);

            Font headerFont = f;
            Font? compact = null;
            if (colName != ColNameDefault && f.Size > 7f)
            {
                compact = ReceiptFonts.Base(7f, f.Style);
                headerFont = compact;
            }
            try
            {
                string name = L.T("ColumnName");
                // 表头右边界与明细数字列一致，避免表头与数字错位。
                DrawHeaderCell(g, name, headerFont, leftX, W * colName - 2f, alignRight: false, y);
                DrawHeaderCell(g, L.T("ColumnQty"), headerFont,
                    x2 + W * colQty, W * colQty + 2f, alignRight: true, y);
                DrawHeaderCell(g, L.T("ColumnUnitPrice"), headerFont,
                    x3 + W * colPrice, W * colPrice + 2f, alignRight: true, y);
                DrawHeaderCell(g, L.T("ColumnAmount"), headerFont,
                    x4 + amountWidth - 8f, amountWidth - 10f, alignRight: true, y);
                SizeF sz = ReceiptText.MeasureLine(g, name, headerFont, UnitsPerPixel(g));
                return y + sz.Height + 1.5f;
            }
            finally
            {
                compact?.Dispose();
            }
        }

        /// <summary>
        /// 表头列宽固定，部分语种（如缅甸语）译名较长会压到相邻列；
        /// 逐列尝试缩小字号，保证表头不重叠。
        /// </summary>
        private static void DrawHeaderCell(
            Graphics g, string text, Font f, float edge, float maxWidth, bool alignRight, float y)
        {
            Font use = f;
            Font? fitted = null;
            float up = UnitsPerPixel(g);
            if (maxWidth > 1f && ReceiptText.MeasureLine(g, text, f, up).Width > maxWidth)
            {
                for (float size = f.Size - 0.5f; size >= 5f; size -= 0.5f)
                {
                    Font candidate = ReceiptFonts.Base(size, f.Style);
                    if (ReceiptText.MeasureLine(g, text, candidate, up).Width <= maxWidth)
                    {
                        fitted = candidate;
                        use = candidate;
                        break;
                    }
                    candidate.Dispose();
                }
            }

            if (alignRight) RightAt(g, text, use, edge, y);
            else ReceiptText.DrawLine(g, text, use, edge, y, up);
            fitted?.Dispose();
        }

        /// <summary>
        /// 菜品行。规格跟在菜名后面；加料与做法各起一行缩进显示 ——
        /// 客单/结账单上如果把它们塞进规格括号里，顾客和后厨都会漏看。
        /// </summary>
        private static float ItemRow(Graphics g, Font f, float leftX, float W, float y,
                                     string name, string spec, double qty, double price, double amt,
                                     string addon = "", string taste = "", string note = "",
                                     Font fSub = null)
        {
            var (colName, colQty, colPrice) = ColSpec();
            float up = UnitsPerPixel(g);
            float x1 = leftX;
            float w1 = W * colName - 2f;
            float x2 = leftX + W * colName;
            float x3 = x2 + W * colQty;
            float x4 = x3 + W * colPrice;

            string nm = name;
            if (!string.IsNullOrWhiteSpace(spec)) nm += "（" + spec + "）";

            SizeF szn = ReceiptText.MeasureWrapped(g, nm, f, w1, up);
            ReceiptText.DrawWrapped(g, nm, f,
                new RectangleF(x1, y, w1, szn.Height), StringAlignment.Near, up);

            float h2 = RightAt(g, Num(qty), f, x2 + W * colQty, y);
            float h3 = RightAt(g, Money(price), f, x3 + W * colPrice, y);
            float h4 = RightAt(g, Money(amt), f,
                x4 + W * (1 - colName - colQty - colPrice) - 8f, y);

            float h = Math.Max(szn.Height, Math.Max(h2, Math.Max(h3, h4)));

            // 加料/做法/备注行下方没有数字列，按整行宽度折行，避免只用品名列宽度
            // 把「做法：不要香菜」拆成两行（2026-11-17 前台票反馈）。
            float subW = Math.Max(w1, W - 2f);
            float subY = y + h;
            Font fs = fSub ?? f;
            if (!string.IsNullOrWhiteSpace(addon))
            {
                string addonLine = "＋" + L.T("AddonLabel", addon.Trim());
                SizeF sza = ReceiptText.MeasureWrapped(g, addonLine, fs, subW, up);
                ReceiptText.DrawWrapped(g, addonLine, fs,
                    new RectangleF(x1, subY, subW, sza.Height), StringAlignment.Near, up);
                subY += sza.Height;
                h += sza.Height;
            }
            if (!string.IsNullOrWhiteSpace(taste))
            {
                string tasteLine = "　" + L.T("TasteLabel", taste.Trim());
                SizeF szt = ReceiptText.MeasureWrapped(g, tasteLine, fs, subW, up);
                ReceiptText.DrawWrapped(g, tasteLine, fs,
                    new RectangleF(x1, subY, subW, szt.Height), StringAlignment.Near, up);
                subY += szt.Height;
                h += szt.Height;
            }
            // 顾客菜品备注独立成行：不得与规格/做法混在一起，后厨小票同样要可见。
            if (!string.IsNullOrWhiteSpace(note))
            {
                string noteLine = "　" + L.T("RemarkLabel") + "：" + note.Trim();
                SizeF szn2 = ReceiptText.MeasureWrapped(g, noteLine, fs, subW, up);
                ReceiptText.DrawWrapped(g, noteLine, fs,
                    new RectangleF(x1, subY, subW, szn2.Height), StringAlignment.Near, up);
                h += szn2.Height;
            }

            return y + h + 1.5f;
        }
    }
}
