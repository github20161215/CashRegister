using System;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.Drawing.Printing;
using System.Drawing.Text;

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

        /// <summary>打印到指定的系统打印机（打印机管理页「打印测试」/ 指定设备出单用）</summary>
        public static void PrintTo(string printerName, ReceiptDto r)
        {
            if (string.IsNullOrWhiteSpace(printerName))
                throw new InvalidOperationException(L.T("NoPrinterSpecified"));

            using var pd = new PrintDocument();
            pd.PrinterSettings.PrinterName = printerName;
            if (!pd.PrinterSettings.IsValid)
                throw new InvalidOperationException(L.T("PrinterUnavailable", printerName));

            var paper = PickReceiptPaper(pd.PrinterSettings);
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

            using var pd = new PrintDocument();
            pd.PrinterSettings.PrinterName = printerName;
            if (!pd.PrinterSettings.IsValid)
                throw new PrintPrinterMissingException(L.T("PrinterUnavailable", printerName));

            var paper = PickReceiptPaper(pd.PrinterSettings);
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
            g.TextRenderingHint = TextRenderingHint.SingleBitPerPixelGridFit;
            g.SmoothingMode = SmoothingMode.None;
            g.InterpolationMode = InterpolationMode.NearestNeighbor;

            float leftX = area.Left;
            float W = area.Width;
            float y = area.Top + 4f;

            using var fShop = new Font("微软雅黑", 13f, FontStyle.Bold);
            using var fTitle = new Font("微软雅黑", 11f, FontStyle.Bold);
            using var fBold = new Font("微软雅黑", 9f, FontStyle.Bold);
            using var fNorm = new Font("微软雅黑", 8.5f);
            using var fSmall = new Font("微软雅黑", 7.5f);

            // ---------- 抬头：店名（本地调用方可能为空）+ 票面标题 + 副标题 ----------
            if (!string.IsNullOrWhiteSpace(r.ShopName))
                y = Center(g, r.ShopName, fShop, leftX, W, y, 2f);
            string contractTitle = L.DocTitle(r.Title, "DocSettle");
            if (!string.IsNullOrWhiteSpace(contractTitle))
                y = Center(g, contractTitle, fTitle, leftX, W, y, 2f);
            if (!string.IsNullOrWhiteSpace(r.Subtitle))
                y = Center(g, r.Subtitle, fNorm, leftX, W, y, 1.5f);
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
                    y = KV(g, m.Label, m.Value ?? string.Empty, fNorm, leftX, W, y);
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
                        it.Addon ?? string.Empty, it.Taste ?? string.Empty);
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

            var paper = PickReceiptPaper(pd.PrinterSettings);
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

            float leftX = area.Left, W = area.Width, y = area.Top + 4f;

            using var fShop = new Font("微软雅黑", 13f, FontStyle.Bold);
            using var fTitle = new Font("微软雅黑", 11f, FontStyle.Bold);
            using var fBold = new Font("微软雅黑", 9f, FontStyle.Bold);
            using var fNorm = new Font("微软雅黑", 8.5f);
            using var fSmall = new Font("微软雅黑", 7.5f);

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
            y = KV(g, L.T("PrintTime"), DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss"), fSmall, leftX, W, y);

            y = Hr(g, leftX, W, y);
            y = Center(g, L.T("TestSuccess1"), fNorm, leftX, W, y, 1.5f);
            y = Center(g, L.T("TestSuccess2"), fNorm, leftX, W, y, 3f);
            y = Hr(g, leftX, W, y);
            y = Center(g, L.T("TestFooter"), fBold, leftX, W, y, 2f);
            y = Center(g, L.T("TestNoKeep"), fSmall, leftX, W, y, 2f);
        }

        /// <summary>挑一张宽度最接近 80mm 的纸张（58mm / 80mm 热敏纸都兼容）；没有就返回 null</summary>
        private static PaperSize? PickReceiptPaper(PrinterSettings ps)
        {
            PaperSize? best = null;
            float bestDiff = float.MaxValue;
            try
            {
                foreach (PaperSize p in ps.PaperSizes)
                {
                    float mm = p.Width / 100f * 25.4f;
                    if (mm < 45 || mm > 90) continue;
                    float diff = Math.Abs(mm - 80f);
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
            g.TextRenderingHint = TextRenderingHint.SingleBitPerPixelGridFit;   // 热敏点阵更锐利
            g.SmoothingMode = SmoothingMode.None;
            g.InterpolationMode = InterpolationMode.NearestNeighbor;

            float leftX = area.Left;
            float W = area.Width;
            float y = area.Top + 4f;
            float right = leftX + W;

            using var fShop = new Font("微软雅黑", 13f, FontStyle.Bold);
            using var fTitle = new Font("微软雅黑", 10f, FontStyle.Bold);
            using var fBold = new Font("微软雅黑", 9f, FontStyle.Bold);
            using var fNorm = new Font("微软雅黑", 8.5f);
            using var fSmall = new Font("微软雅黑", 7.5f);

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
            y = KV(g, L.T("PrintTime"), DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss"), fSmall, leftX, W, y);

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
                    y = ItemRow(g, fNorm, leftX, W, y, it.Name, it.Spec, qty, it.Price, amt, it.Addon, it.Taste);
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
                    svcLabel += r.ServiceMode == "比例" ? "(" + r.ServiceRate.ToString("0.##") + "%)"
                        : r.ServiceMode == "人头" ? L.T("PerPerson", r.ServiceRate.ToString("0.##"))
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
                        if (!string.IsNullOrWhiteSpace(p.PayerName)) left += p.PayerName + "  ";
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
                if (!string.IsNullOrWhiteSpace(r.MemberName))
                {
                    string m = r.MemberName;
                    if (!string.IsNullOrWhiteSpace(r.MemberPhone)) m += "  " + r.MemberPhone;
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

            var paper = PickReceiptPaper(pd.PrinterSettings);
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

            float leftX = area.Left;
            float W = area.Width;
            float y = area.Top + 4f;
            float bottom = area.Bottom - 20f;   // 热敏驱动页高有限时防溢出（超出部分标注略）

            using var fTitle = new Font("微软雅黑", 11f, FontStyle.Bold);
            using var fBold = new Font("微软雅黑", 9f, FontStyle.Bold);
            using var fNorm = new Font("微软雅黑", 8.5f);
            using var fSmall = new Font("微软雅黑", 7.5f);

            // ---------- 抬头 ----------
            y = Center(g, L.T("ShiftTitle"), fTitle, leftX, W, y, 2f);
            y = Center(g, L.T("StatsDate", DateTime.Now.ToString("yyyy-MM-dd")), fNorm, leftX, W, y, 1f);
            if (!string.IsNullOrWhiteSpace(r.Operator)) y = KV(g, L.T("Cashier"), r.Operator, fNorm, leftX, W, y);
            y = KV(g, L.T("PrintTime"), DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss"), fSmall, leftX, W, y);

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
        private static string Money(double n) => Math.Round(n, 2).ToString("0.00");
        private static string Num(double n) => n == Math.Floor(n) ? ((int)n).ToString() : n.ToString("0.##");

        /// <summary>居中一行</summary>
        private static float Center(Graphics g, string text, Font f, float leftX, float W, float y, float gapAfter)
        {
            if (string.IsNullOrEmpty(text)) return y;
            var sz = g.MeasureString(text, f, new SizeF(W, 10000));
            var rect = new RectangleF(leftX, y, W, sz.Height);
            g.DrawString(text, f, Brushes.Black, rect, Centered);
            return y + sz.Height + gapAfter;
        }

        private static readonly StringFormat Centered = new()
        {
            Alignment = StringAlignment.Center,
            LineAlignment = StringAlignment.Near
        };

        /// <summary>左对齐一行（自动换行）</summary>
        private static float g_Text(Graphics g, string text, Font f, float leftX, float y, float gapAfter)
        {
            var sz = g.MeasureString(text, f);
            g.DrawString(text, f, Brushes.Black, leftX, y);
            return y + sz.Height + gapAfter;
        }

        /// <summary>标签：值（值紧跟标签，过长自动换行）</summary>
        private static float KV(Graphics g, string k, string v, Font f, float leftX, float W, float y, float gapAfter = 1.5f)
        {
            string label = k + "：";
            var szk = g.MeasureString(label, f);
            g.DrawString(label, f, Brushes.Black, leftX, y);
            float vx = leftX + szk.Width;
            float vw = Math.Max(10f, leftX + W - vx);
            var szv = g.MeasureString(v, f, new SizeF(vw, 10000));
            g.DrawString(v, f, Brushes.Black, new RectangleF(vx, y, vw, szv.Height));
            return y + Math.Max(szk.Height, szv.Height) + gapAfter;
        }

        /// <summary>左文本 + 右文本（同一行，右侧右对齐；左侧过长时自动换行）</summary>
        private static float LR(Graphics g, string left, string right, Font f, float leftX, float W, float y, float gapAfter = 1.5f)
        {
            var szr = g.MeasureString(right, f);
            float rightX = leftX + W - szr.Width;
            float maxLeft = Math.Max(10f, W - szr.Width - 6f);
            var szl = g.MeasureString(left, f, new SizeF(maxLeft, 10000));
            g.DrawString(left, f, Brushes.Black, new RectangleF(leftX, y, maxLeft, szl.Height));
            g.DrawString(right, f, Brushes.Black, rightX, y);
            return y + Math.Max(szl.Height, szr.Height) + gapAfter;
        }

        /// <summary>右对齐一个文本（返回其高度）</summary>
        private static float RightAt(Graphics g, string text, Font f, float right, float y)
        {
            var sz = g.MeasureString(text, f);
            g.DrawString(text, f, Brushes.Black, right - sz.Width, y);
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

        private const float ColName = 0.44f;   // 品名
        private const float ColQty = 0.14f;    // 数量
        private const float ColPrice = 0.19f;  // 单价
        // 余下 0.23 = 金额

        private static float HeaderRow(Graphics g, Font f, float leftX, float W, float y)
        {
            float x2 = leftX + W * ColName;
            float x3 = x2 + W * ColQty;
            float x4 = x3 + W * ColPrice;
            string name = L.T("ColumnName");
            g.DrawString(name, f, Brushes.Black, leftX, y);
            RightAt(g, L.T("ColumnQty"), f, x2 + W * ColQty, y);
            RightAt(g, L.T("ColumnUnitPrice"), f, x3 + W * ColPrice, y);
            RightAt(g, L.T("ColumnAmount"), f, x4 + W * (1 - ColName - ColQty - ColPrice), y);
            var sz = g.MeasureString(name, f);
            return y + sz.Height + 1.5f;
        }

        /// <summary>
        /// 菜品行。规格跟在菜名后面；加料与做法各起一行缩进显示 ——
        /// 客单/结账单上如果把它们塞进规格括号里，顾客和后厨都会漏看。
        /// </summary>
        private static float ItemRow(Graphics g, Font f, float leftX, float W, float y,
                                     string name, string spec, double qty, double price, double amt,
                                     string addon = "", string taste = "", Font fSub = null)
        {
            float x1 = leftX;
            float w1 = W * ColName - 2f;
            float x2 = leftX + W * ColName;
            float x3 = x2 + W * ColQty;
            float x4 = x3 + W * ColPrice;

            string nm = name;
            if (!string.IsNullOrWhiteSpace(spec)) nm += "（" + spec + "）";

            var szn = g.MeasureString(nm, f, new SizeF(w1, 10000));
            g.DrawString(nm, f, Brushes.Black, new RectangleF(x1, y, w1, szn.Height));

            float h2 = RightAt(g, Num(qty), f, x2 + W * ColQty, y);
            float h3 = RightAt(g, Money(price), f, x3 + W * ColPrice, y);
            float h4 = RightAt(g, Money(amt), f, x4 + W * (1 - ColName - ColQty - ColPrice), y);

            float h = Math.Max(szn.Height, Math.Max(h2, Math.Max(h3, h4)));

            float subY = y + h;
            Font fs = fSub ?? f;
            if (!string.IsNullOrWhiteSpace(addon))
            {
                string addonLine = "＋" + L.T("AddonLabel", addon.Trim());
                var sza = g.MeasureString(addonLine, fs, new SizeF(w1, 10000));
                g.DrawString(addonLine, fs, Brushes.Black, new RectangleF(x1, subY, w1, sza.Height));
                subY += sza.Height;
                h += sza.Height;
            }
            if (!string.IsNullOrWhiteSpace(taste))
            {
                string tasteLine = "　" + L.T("TasteLabel", taste.Trim());
                var szt = g.MeasureString(tasteLine, fs, new SizeF(w1, 10000));
                g.DrawString(tasteLine, fs, Brushes.Black, new RectangleF(x1, subY, w1, szt.Height));
                h += szt.Height;
            }

            return y + h + 1.5f;
        }
    }
}
