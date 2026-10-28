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
                throw new InvalidOperationException("未检测到小票打印机，请先安装小票机驱动并添加到系统打印机");

            PrintTo(name!, r);
            return name!;
        }

        /// <summary>打印到指定的系统打印机（打印机管理页「打印测试」/ 指定设备出单用）</summary>
        public static void PrintTo(string printerName, ReceiptDto r)
        {
            if (string.IsNullOrWhiteSpace(printerName))
                throw new InvalidOperationException("未指定打印机");

            using var pd = new PrintDocument();
            pd.PrinterSettings.PrinterName = printerName;
            if (!pd.PrinterSettings.IsValid)
                throw new InvalidOperationException("打印机不可用：" + printerName);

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
                throw new PrintPrinterMissingException("未指定打印机");

            using var pd = new PrintDocument();
            pd.PrinterSettings.PrinterName = printerName;
            if (!pd.PrinterSettings.IsValid)
                throw new PrintPrinterMissingException("打印机不可用：" + printerName);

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

            float L = area.Left;
            float W = area.Width;
            float y = area.Top + 4f;

            using var fShop = new Font("微软雅黑", 13f, FontStyle.Bold);
            using var fTitle = new Font("微软雅黑", 11f, FontStyle.Bold);
            using var fBold = new Font("微软雅黑", 9f, FontStyle.Bold);
            using var fNorm = new Font("微软雅黑", 8.5f);
            using var fSmall = new Font("微软雅黑", 7.5f);

            // ---------- 抬头：店名（本地调用方可能为空）+ 票面标题 + 副标题 ----------
            if (!string.IsNullOrWhiteSpace(r.ShopName))
                y = Center(g, r.ShopName, fShop, L, W, y, 2f);
            if (!string.IsNullOrWhiteSpace(r.Title))
                y = Center(g, r.Title, fTitle, L, W, y, 2f);
            if (!string.IsNullOrWhiteSpace(r.Subtitle))
                y = Center(g, r.Subtitle, fNorm, L, W, y, 1.5f);
            y = Hr(g, L, W, y);

            // ---------- 单据键值：有值才渲染 ----------
            if (!string.IsNullOrWhiteSpace(r.PickupNo))
                y = Center(g, "取餐号  " + r.PickupNo, fTitle, L, W, y, 1.5f);
            if (!string.IsNullOrWhiteSpace(r.OrderNo)) y = KV(g, "单号", "#" + r.OrderNo, fNorm, L, W, y);
            if (!string.IsNullOrWhiteSpace(r.TableNo))
            {
                string t = r.TableNo;
                if (!string.IsNullOrWhiteSpace(r.Area)) t += "（" + r.Area + "）";
                y = KV(g, "桌台", t, fNorm, L, W, y);
            }
            if (!string.IsNullOrWhiteSpace(r.Operator)) y = KV(g, "操作员", r.Operator, fNorm, L, W, y);
            if (!string.IsNullOrWhiteSpace(r.Remark)) y = KV(g, "备注", r.Remark, fNorm, L, W, y);

            // ---------- meta[]：时间 / 操作员 等（契约 §9.2 label 由服务端下发） ----------
            if (r.Meta != null && r.Meta.Count > 0)
            {
                foreach (var m in r.Meta)
                {
                    if (m == null || string.IsNullOrWhiteSpace(m.Label)) continue;
                    y = KV(g, m.Label, m.Value ?? string.Empty, fNorm, L, W, y);
                }
            }

            // ---------- 明细：品名（规格/SKU）+ 加料/做法 + 数量/单价/金额 ----------
            y = Hr(g, L, W, y);
            y = HeaderRow(g, fBold, L, W, y);
            if (r.Items == null || r.Items.Count == 0)
            {
                y = Center(g, "（无菜品明细）", fNorm, L, W, y, 2f);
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
                    y = ItemRow(g, fNorm, L, W, y, name, it.Spec ?? string.Empty, qty, it.Price, amt,
                        it.Addon ?? string.Empty, it.Taste ?? string.Empty);
                }
                y = Hr(g, L, W, y);
                y = LR(g, "数量合计 " + Num(qtySum), Money(amtSum), fSmall, L, W, y);
            }

            // ---------- summary[]：合计等（后厨类为空数组 → 不渲染） ----------
            if (r.Summary != null && r.Summary.Count > 0)
            {
                foreach (var s in r.Summary)
                {
                    if (s == null || string.IsNullOrWhiteSpace(s.Label)) continue;
                    y = LR(g, s.Label, s.Value ?? string.Empty, fBold, L, W, y);
                }
            }

            // ---------- 页脚 ----------
            y = Hr(g, L, W, y);
            if (!string.IsNullOrWhiteSpace(r.Footer))
                y = Center(g, r.Footer, fSmall, L, W, y, 1.5f);
            if (!string.IsNullOrWhiteSpace(r.PrintedAt))
                y = Center(g, "票面生成 " + r.PrintedAt, fSmall, L, W, y, 1.5f);
        }

        /// <summary>打印机管理「打印测试」：真实出纸，验证连接 / 走纸 / 切纸</summary>
        public static string PrintTestPage(string printerName, PrinterTestInfo info)
        {
            if (string.IsNullOrWhiteSpace(printerName))
                throw new InvalidOperationException("未指定打印机");

            using var pd = new PrintDocument();
            pd.PrinterSettings.PrinterName = printerName;
            if (!pd.PrinterSettings.IsValid)
                throw new InvalidOperationException("打印机不可用：" + printerName);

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

            float L = area.Left, W = area.Width, y = area.Top + 4f;

            using var fShop = new Font("微软雅黑", 13f, FontStyle.Bold);
            using var fTitle = new Font("微软雅黑", 11f, FontStyle.Bold);
            using var fBold = new Font("微软雅黑", 9f, FontStyle.Bold);
            using var fNorm = new Font("微软雅黑", 8.5f);
            using var fSmall = new Font("微软雅黑", 7.5f);

            y = Center(g, string.IsNullOrWhiteSpace(r.ShopName) ? "立收富" : r.ShopName, fShop, L, W, y, 3f);
            y = Center(g, "打印机测试页", fTitle, L, W, y, 3f);
            y = Hr(g, L, W, y);

            y = KV(g, "设备名称", r.PrinterName, fNorm, L, W, y);
            y = KV(g, "设备类型", r.Type, fNorm, L, W, y);
            y = KV(g, "连接方式", r.Connection, fNorm, L, W, y);
            y = KV(g, "通信地址", string.IsNullOrWhiteSpace(r.Address) ? "—" : r.Address, fNorm, L, W, y);
            if (!string.IsNullOrWhiteSpace(r.PaperSpec)) y = KV(g, "纸张规格", r.PaperSpec, fNorm, L, W, y);
            if (!string.IsNullOrWhiteSpace(r.Source)) y = KV(g, "输出通道", r.Source, fNorm, L, W, y);
            if (!string.IsNullOrWhiteSpace(r.Operator)) y = KV(g, "操作员", r.Operator, fNorm, L, W, y);
            y = KV(g, "打印时间", DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss"), fSmall, L, W, y);

            y = Hr(g, L, W, y);
            y = Center(g, "如您能看清以上内容，", fNorm, L, W, y, 1.5f);
            y = Center(g, "说明该打印机连接、走纸均正常。", fNorm, L, W, y, 3f);
            y = Hr(g, L, W, y);
            y = Center(g, "立收富 · 收银系统", fBold, L, W, y, 2f);
            y = Center(g, "* 测试页无需保留 *", fSmall, L, W, y, 2f);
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

            float L = area.Left;
            float W = area.Width;
            float y = area.Top + 4f;
            float right = L + W;

            using var fShop = new Font("微软雅黑", 13f, FontStyle.Bold);
            using var fTitle = new Font("微软雅黑", 10f, FontStyle.Bold);
            using var fBold = new Font("微软雅黑", 9f, FontStyle.Bold);
            using var fNorm = new Font("微软雅黑", 8.5f);
            using var fSmall = new Font("微软雅黑", 7.5f);

            // 客单（点餐单）：只给顾客核对菜品，不出现收款明细 / 实收找零 / 结清状态
            bool isGuest = string.Equals(r.DocType, "guest", StringComparison.OrdinalIgnoreCase);

            // ---------- 抬头 ----------
            y = Center(g, string.IsNullOrWhiteSpace(r.ShopName) ? "收银小票" : r.ShopName, fShop, L, W, y, 3f);
            y = Center(g, string.IsNullOrWhiteSpace(r.Title) ? "结账单" : r.Title, fTitle, L, W, y, 3f);
            if (!string.IsNullOrWhiteSpace(r.Address)) y = Center(g, r.Address, fSmall, L, W, y, 0.5f);
            if (!string.IsNullOrWhiteSpace(r.Phone)) y = Center(g, "电话：" + r.Phone, fSmall, L, W, y, 1f);
            y = Hr(g, L, W, y);

            // 收银点餐：顾客小票与结账小票都打同一个取餐号，并醒目放在单据头部。
            if (!string.IsNullOrWhiteSpace(r.PickupNo))
            {
                y = Center(g, "取餐号  " + r.PickupNo, fTitle, L, W, y, 2f);
                y = Center(g, "请凭此号等待叫号取餐", fSmall, L, W, y, 2f);
            }

            // ---------- 单据信息 ----------
            if (!string.IsNullOrWhiteSpace(r.OrderNo)) y = KV(g, "单号", "#" + r.OrderNo, fNorm, L, W, y);
            if (!string.IsNullOrWhiteSpace(r.TableNo))
            {
                string t = r.TableNo;
                if (!string.IsNullOrWhiteSpace(r.Area)) t += "（" + r.Area + "）";
                if (r.People > 0) t += "  " + r.People + " 人";
                y = KV(g, "桌台", t, fNorm, L, W, y);
            }
            else if (r.People > 0)
            {
                y = KV(g, "人数", r.People + " 人", fNorm, L, W, y);
            }
            if (!string.IsNullOrWhiteSpace(r.OpenTime))
                y = KV(g, string.IsNullOrWhiteSpace(r.PickupNo) ? "开台" : "下单", r.OpenTime, fNorm, L, W, y);
            if (!string.IsNullOrWhiteSpace(r.Waiter)) y = KV(g, "服务员", r.Waiter, fNorm, L, W, y);
            if (!string.IsNullOrWhiteSpace(r.Operator)) y = KV(g, "收银员", r.Operator, fNorm, L, W, y);
            y = KV(g, "打印时间", DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss"), fSmall, L, W, y);

            // ---------- 菜品明细 ----------
            y = Hr(g, L, W, y);
            y = HeaderRow(g, fBold, L, W, y);

            double qtySum = 0;
            double amtSum = 0;
            if (r.Items.Count == 0)
            {
                y = Center(g, "（无菜品明细）", fNorm, L, W, y, 2f);
            }
            else
            {
                foreach (var it in r.Items)
                {
                    double qty = it.Qty;
                    double amt = Math.Round(it.Price * qty, 2);
                    qtySum += qty;
                    amtSum = Math.Round(amtSum + amt, 2);
                    y = ItemRow(g, fNorm, L, W, y, it.Name, it.Spec, qty, it.Price, amt, it.Addon, it.Taste);
                }
            }

            y = Hr(g, L, W, y);
            y = LR(g, "项数 " + r.Items.Count + " 项", "数量合计 " + Num(qtySum), fSmall, L, W, y);
            if (Math.Abs(amtSum - r.TotalAmount) > 0.01 && amtSum > 0)
                y = LR(g, "菜品小计", Money(amtSum), fNorm, L, W, y);

            // ---------- 活动优惠 ----------
            if (r.PromoAmount > 0.005)
            {
                string promoLabel = "优惠活动";
                if (!string.IsNullOrWhiteSpace(r.PromoName))
                {
                    string pn = r.PromoName.Trim();
                    if (pn.Length > 12) pn = pn.Substring(0, 12);
                    promoLabel += "(" + pn + ")";
                }
                y = LR(g, promoLabel, "-" + Money(r.PromoAmount), fNorm, L, W, y);
            }

            // ---------- 会员折扣 ----------
            if (r.MemberDiscount > 0.005)
            {
                string mbrLabel = "会员折扣";
                if (!string.IsNullOrWhiteSpace(r.MemberLevel))
                    mbrLabel += "(" + r.MemberLevel.Trim() + "会员)";
                y = LR(g, mbrLabel, "-" + Money(r.MemberDiscount), fNorm, L, W, y);
            }

            // ---------- 会员券抵扣 ----------
            if (r.CouponDiscount > 0.005)
            {
                string cpnLabel = string.IsNullOrWhiteSpace(r.CouponName) ? "优惠券" : r.CouponName.Trim();
                y = LR(g, cpnLabel, "-" + Money(r.CouponDiscount), fNorm, L, W, y);
            }

            // ---------- 服务费 / 税额 ----------
            if (r.ServiceFee > 0.005)
            {
                string svcLabel = "服务费";
                if (!string.IsNullOrWhiteSpace(r.ServiceMode))
                    svcLabel += r.ServiceMode == "比例" ? "(" + r.ServiceRate.ToString("0.##") + "%)"
                        : r.ServiceMode == "人头" ? "(¥" + r.ServiceRate.ToString("0.##") + "/人)"
                        : "(固定)";
                y = LR(g, svcLabel, "+" + Money(r.ServiceFee), fNorm, L, W, y);
            }
            if (r.TaxAmount > 0.005)
                y = LR(g, "其中税额（价内）", Money(r.TaxAmount), fSmall, L, W, y);

            y = LR(g, "应收金额", Money(r.TotalAmount), fBold, L, W, y);

            // ---------- 收款明细（客单不出这一块） ----------
            if (!isGuest)
            {
                y = Hr(g, L, W, y);
                y = g_Text(g, "收款明细", fBold, L, y, 2f);
                if (r.Payments.Count == 0)
                {
                    y = g_Text(g, "  （尚未收款）", fNorm, L, y, 2f);
                }
                else
                {
                    int i = 0;
                    foreach (var p in r.Payments)
                    {
                        i++;
                        string left = "  " + i + ". ";
                        if (!string.IsNullOrWhiteSpace(p.PayerName)) left += p.PayerName + "  ";
                        left += string.IsNullOrWhiteSpace(p.Method) ? "收款" : p.Method;
                        double got = Math.Round(p.Amount + p.BalanceUsed, 2);
                        y = LR(g, left, Money(got), fNorm, L, W, y);
                        if (p.ChangeAmount > 0.005)
                            y = LR(g, "     找零", "-" + Money(p.ChangeAmount), fSmall, L, W, y);
                    }
                }

                y = Hr(g, L, W, y);
                y = LR(g, "实收合计", Money(r.Received), fBold, L, W, y);
                if (r.BalanceUsed > 0.005) y = LR(g, "其中会员余额抵扣", Money(r.BalanceUsed), fNorm, L, W, y);
                y = LR(g, "找零", Money(r.Change), fNorm, L, W, y);
                if (r.Remain > 0.005)
                    y = LR(g, "尚未收齐，还差", Money(r.Remain), fBold, L, W, y);
                if (!string.IsNullOrWhiteSpace(r.PayMethod)) y = KV(g, "支付方式", r.PayMethod, fNorm, L, W, y);
                if (!string.IsNullOrWhiteSpace(r.MemberName))
                {
                    string m = r.MemberName;
                    if (!string.IsNullOrWhiteSpace(r.MemberPhone)) m += "  " + r.MemberPhone;
                    y = KV(g, "会员", m, fNorm, L, W, y);
                }
            }
            if (!string.IsNullOrWhiteSpace(r.Remark)) y = KV(g, "备注", r.Remark, fNorm, L, W, y);

            // ---------- 页脚 ----------
            y = Hr(g, L, W, y);
            if (isGuest) y = Center(g, "本单为点餐单 · 请核对菜品", fSmall, L, W, y, 2f);
            else y = Center(g, r.Settled ? "本单已结清" : "本单未结清", fSmall, L, W, y, 2f);
            y = Center(g, "谢谢光临，欢迎再来！", fBold, L, W, y, 2f);
            y = Center(g, "* 请保留此单核对账目 *", fSmall, L, W, y, 2f);
        }

        /// <summary>打印交班单（真实统计 + 订单明细 + 菜品销量汇总），走收银小票机，返回实际使用的打印机名</summary>
        public static string PrintShift(ShiftDto r)
        {
            var printers = CashDrawer.InstalledPrinters();
            string? name = CashDrawer.Resolve(printers);
            if (string.IsNullOrWhiteSpace(name))
                throw new InvalidOperationException("未检测到小票打印机，请先安装小票机驱动并添加到系统打印机");

            using var pd = new PrintDocument();
            pd.PrinterSettings.PrinterName = name;
            if (!pd.PrinterSettings.IsValid)
                throw new InvalidOperationException("打印机不可用：" + name);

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

            float L = area.Left;
            float W = area.Width;
            float y = area.Top + 4f;
            float bottom = area.Bottom - 20f;   // 热敏驱动页高有限时防溢出（超出部分标注略）

            using var fTitle = new Font("微软雅黑", 11f, FontStyle.Bold);
            using var fBold = new Font("微软雅黑", 9f, FontStyle.Bold);
            using var fNorm = new Font("微软雅黑", 8.5f);
            using var fSmall = new Font("微软雅黑", 7.5f);

            // ---------- 抬头 ----------
            y = Center(g, "交班单", fTitle, L, W, y, 2f);
            y = Center(g, "统计日期 " + DateTime.Now.ToString("yyyy-MM-dd"), fNorm, L, W, y, 1f);
            if (!string.IsNullOrWhiteSpace(r.Operator)) y = KV(g, "收银员", r.Operator, fNorm, L, W, y);
            y = KV(g, "打印时间", DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss"), fSmall, L, W, y);

            // ---------- 收款汇总 ----------
            double P(string k) => r.Payments.TryGetValue(k, out var v) ? v : 0;
            y = Hr(g, L, W, y);
            y = g_Text(g, "收款汇总", fBold, L, y, 2f);
            y = LR(g, "  扫码支付（微信/支付宝）", Money(P("scan")), fNorm, L, W, y);
            y = LR(g, "  现金", Money(P("cash")), fNorm, L, W, y);
            y = LR(g, "  银行卡", Money(P("card")), fNorm, L, W, y);
            y = LR(g, "  会员余额", Money(P("member")), fNorm, L, W, y);
            if (Math.Abs(P("group")) > 0.005) y = LR(g, "  团购券核销", Money(P("group")), fNorm, L, W, y);
            if (Math.Abs(P("refund")) > 0.005) y = LR(g, "  退款", "-" + Money(Math.Abs(P("refund"))), fNorm, L, W, y);
            if (r.DiscountTotal > 0.005)
                y = LR(g, "  优惠合计（活动+会员+券）", "-" + Money(r.DiscountTotal), fNorm, L, W, y);
            y = LR(g, "本班次实收合计", Money(r.TotalAmount), fBold, L, W, y, 2f);

            // ---------- 订单概况 ----------
            y = Hr(g, L, W, y);
            string doneLine = "已完成 " + r.DoneCount + " 单 · 挂单未结 " + r.PendingCount + " 单";
            if (r.RefundCount > 0) doneLine += " · 退款 " + r.RefundCount + " 单";
            y = g_Text(g, doneLine, fNorm, L, y, 2f);

            // ---------- 现金清点 ----------
            y = Hr(g, L, W, y);
            y = g_Text(g, "现金清点", fBold, L, y, 2f);
            y = LR(g, "  备用金（开班）", Money(r.OpeningCash), fNorm, L, W, y);
            y = LR(g, "  现金收入", Money(r.CashIncome), fNorm, L, W, y);
            if (r.CashExpense > 0.005) y = LR(g, "  现金支出", "-" + Money(r.CashExpense), fNorm, L, W, y);
            y = LR(g, "  应有现金", Money(r.ExpectedCash), fNorm, L, W, y);
            if (r.ActualCash > 0.005)
            {
                y = LR(g, "  实点现金", Money(r.ActualCash), fNorm, L, W, y);
                double diff = Math.Round(r.ActualCash - r.ExpectedCash, 2);
                y = LR(g, "  差额", (diff >= 0 ? "+" : "") + Money(diff), fBold, L, W, y, 2f);
            }

            // ---------- 订单明细（每单一行：时间 桌台 单号尾号 方式 金额） ----------
            y = Hr(g, L, W, y);
            y = g_Text(g, "订单明细（" + r.Details.Count + " 笔）", fBold, L, y, 2f);
            if (r.Details.Count == 0)
            {
                y = g_Text(g, "  （本班次暂无收款）", fNorm, L, y, 2f);
            }
            else
            {
                foreach (var d in r.Details)
                {
                    if (y > bottom) { y = g_Text(g, "  （明细较多，其余略）", fSmall, L, y, 2f); break; }
                    string no = d.OrderNo.Length > 6 ? d.OrderNo.Substring(d.OrderNo.Length - 6) : d.OrderNo;
                    string left = "  " + (string.IsNullOrWhiteSpace(d.Time) ? "--:--" : d.Time) + " "
                        + (string.IsNullOrWhiteSpace(d.TableNo) ? "—" : d.TableNo) + " #" + no + " "
                        + (string.IsNullOrWhiteSpace(d.PayMethod) ? (d.Settled ? "已结" : "未结") : d.PayMethod);
                    if (!d.Settled) left += "(未结清)";
                    y = LR(g, left, Money(d.Amount), fNorm, L, W, y);
                }
            }

            // ---------- 菜品销量汇总 ----------
            if (r.Sold.Count > 0)
            {
                y = Hr(g, L, W, y);
                y = g_Text(g, "菜品销量汇总（" + r.Sold.Count + " 项）", fBold, L, y, 2f);
                foreach (var it in r.Sold)
                {
                    if (y > bottom) { y = g_Text(g, "  （菜品较多，其余略）", fSmall, L, y, 2f); break; }
                    string nm = it.Name.Length > 10 ? it.Name.Substring(0, 10) : it.Name;
                    y = LR(g, "  " + nm + " ×" + Num(it.Qty), Money(it.Amount), fNorm, L, W, y);
                }
            }

            // ---------- 页脚 ----------
            y = Hr(g, L, W, y);
            y = Center(g, "交接双方签字确认后归档", fSmall, L, W, y, 1.5f);
            y = Center(g, "立收富 · 收银系统", fSmall, L, W, y, 2f);
        }

        // ---------- 基础绘制原语 ----------
        private static string Money(double n) => Math.Round(n, 2).ToString("0.00");
        private static string Num(double n) => n == Math.Floor(n) ? ((int)n).ToString() : n.ToString("0.##");

        /// <summary>居中一行</summary>
        private static float Center(Graphics g, string text, Font f, float L, float W, float y, float gapAfter)
        {
            if (string.IsNullOrEmpty(text)) return y;
            var sz = g.MeasureString(text, f, new SizeF(W, 10000));
            var rect = new RectangleF(L, y, W, sz.Height);
            g.DrawString(text, f, Brushes.Black, rect, Centered);
            return y + sz.Height + gapAfter;
        }

        private static readonly StringFormat Centered = new()
        {
            Alignment = StringAlignment.Center,
            LineAlignment = StringAlignment.Near
        };

        /// <summary>左对齐一行（自动换行）</summary>
        private static float g_Text(Graphics g, string text, Font f, float L, float y, float gapAfter)
        {
            var sz = g.MeasureString(text, f);
            g.DrawString(text, f, Brushes.Black, L, y);
            return y + sz.Height + gapAfter;
        }

        /// <summary>标签：值（值紧跟标签，过长自动换行）</summary>
        private static float KV(Graphics g, string k, string v, Font f, float L, float W, float y, float gapAfter = 1.5f)
        {
            string label = k + "：";
            var szk = g.MeasureString(label, f);
            g.DrawString(label, f, Brushes.Black, L, y);
            float vx = L + szk.Width;
            float vw = Math.Max(10f, L + W - vx);
            var szv = g.MeasureString(v, f, new SizeF(vw, 10000));
            g.DrawString(v, f, Brushes.Black, new RectangleF(vx, y, vw, szv.Height));
            return y + Math.Max(szk.Height, szv.Height) + gapAfter;
        }

        /// <summary>左文本 + 右文本（同一行，右侧右对齐；左侧过长时自动换行）</summary>
        private static float LR(Graphics g, string left, string right, Font f, float L, float W, float y, float gapAfter = 1.5f)
        {
            var szr = g.MeasureString(right, f);
            float rightX = L + W - szr.Width;
            float maxLeft = Math.Max(10f, W - szr.Width - 6f);
            var szl = g.MeasureString(left, f, new SizeF(maxLeft, 10000));
            g.DrawString(left, f, Brushes.Black, new RectangleF(L, y, maxLeft, szl.Height));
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
        private static float Hr(Graphics g, float L, float W, float y)
        {
            y += 3f;
            using var pen = new Pen(Color.Black, 1.6f);
            g.DrawLine(pen, L, y, L + W, y);
            return y + 5f;
        }

        // ---------- 菜品表 ----------

        private const float ColName = 0.44f;   // 品名
        private const float ColQty = 0.14f;    // 数量
        private const float ColPrice = 0.19f;  // 单价
        // 余下 0.23 = 金额

        private static float HeaderRow(Graphics g, Font f, float L, float W, float y)
        {
            float x2 = L + W * ColName;
            float x3 = x2 + W * ColQty;
            float x4 = x3 + W * ColPrice;
            g.DrawString("品名", f, Brushes.Black, L, y);
            RightAt(g, "数量", f, x2 + W * ColQty, y);
            RightAt(g, "单价", f, x3 + W * ColPrice, y);
            RightAt(g, "金额", f, x4 + W * (1 - ColName - ColQty - ColPrice), y);
            var sz = g.MeasureString("品名", f);
            return y + sz.Height + 1.5f;
        }

        /// <summary>
        /// 菜品行。规格跟在菜名后面；加料与做法各起一行缩进显示 ——
        /// 客单/结账单上如果把它们塞进规格括号里，顾客和后厨都会漏看。
        /// </summary>
        private static float ItemRow(Graphics g, Font f, float L, float W, float y,
                                     string name, string spec, double qty, double price, double amt,
                                     string addon = "", string taste = "", Font fSub = null)
        {
            float x1 = L;
            float w1 = W * ColName - 2f;
            float x2 = L + W * ColName;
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
                string addonLine = "＋加料：" + addon.Trim();
                var sza = g.MeasureString(addonLine, fs, new SizeF(w1, 10000));
                g.DrawString(addonLine, fs, Brushes.Black, new RectangleF(x1, subY, w1, sza.Height));
                subY += sza.Height;
                h += sza.Height;
            }
            if (!string.IsNullOrWhiteSpace(taste))
            {
                string tasteLine = "　做法：" + taste.Trim();
                var szt = g.MeasureString(tasteLine, fs, new SizeF(w1, 10000));
                g.DrawString(tasteLine, fs, Brushes.Black, new RectangleF(x1, subY, w1, szt.Height));
                h += szt.Height;
            }

            return y + h + 1.5f;
        }
    }
}
