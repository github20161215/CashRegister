using System.Collections;
using System.Drawing;
using System.Drawing.Imaging;
using System.Reflection;

// 小票模板 V2 GDI 渲染回归测试（2026-11-18 P0/P1）。
//
// 不依赖物理打印机：用 203dpi 位图 + PageUnit=Inch/PageScale=0.01 模拟打印机
// 页面单位（1/100 英寸），通过反射调用真实的 TicketLayoutRenderer：
//   1. 字号 small/normal/large 有明确映射且递增；
//   2. 结构非法/图片启用但缺失 → Validate 抛异常（fail-closed）；
//   3. 字段开关/顺序/隐私/客单裁剪（VisibleText 与 Render 同源）；
//   4. 对齐 left/right 的实际像素位置不同；
//   5. 58mm 长文本不超宽；
//   6. 图片 data URL 可真实绘制。
//
// 运行前先构建收银端：
//   dotnet build CashRegister/CashRegister.csproj -c Debug
// 然后：
//   dotnet run --project tools/TicketLayoutRendererTests -c Release

const float Dpi = 203f;
int pass = 0, fail = 0;
void Check(string name, bool ok, string detail = "")
{
    if (ok) { pass++; Console.WriteLine($"PASS {name}"); }
    else { fail++; Console.WriteLine($"FAIL {name}" + (detail.Length > 0 ? $" — {detail}" : "")); }
}

string repoRoot = FindRepoRoot();
string dllPath = args.Length > 0
    ? Path.GetFullPath(args[0])
    : Path.Combine(repoRoot, "CashRegister", "bin", "Debug", "net8.0-windows", "CashRegister.dll");
if (!File.Exists(dllPath))
{
    Console.Error.WriteLine($"SKIP: CashRegister.dll not found: {dllPath}");
    Console.Error.WriteLine("Build it first: dotnet build CashRegister/CashRegister.csproj -c Debug");
    return 2;
}

var asm = Assembly.LoadFrom(dllPath);
var dtoT = asm.GetType("CashRegister.ReceiptDto", true);
var itemT = asm.GetType("CashRegister.ReceiptItemDto", true);
var layoutT = asm.GetType("CashRegister.TicketLayoutDto", true);
var fieldT = asm.GetType("CashRegister.TicketFieldLayoutDto", true);
var imageT = asm.GetType("CashRegister.TicketImageLayoutDto", true);
var ctxT = asm.GetType("CashRegister.ReceiptContextDto", true);
var ctxItemT = asm.GetType("CashRegister.ReceiptContextItemDto", true);
var rendererT = asm.GetType("CashRegister.TicketLayoutRenderer", true);
var validateM = rendererT.GetMethod("Validate", BindingFlags.Static | BindingFlags.NonPublic)
    ?? throw new InvalidOperationException("Validate not found");
var renderM = rendererT.GetMethod("Render", BindingFlags.Static | BindingFlags.NonPublic)
    ?? throw new InvalidOperationException("Render not found");
var visibleM = rendererT.GetMethod("VisibleText", BindingFlags.Static | BindingFlags.NonPublic)
    ?? throw new InvalidOperationException("VisibleText not found");
var pointSizeM = rendererT.GetMethod("PointSize", BindingFlags.Static | BindingFlags.NonPublic)
    ?? throw new InvalidOperationException("PointSize not found");
var maskFieldM = rendererT.GetMethod("MaskField", BindingFlags.Static | BindingFlags.NonPublic)
    ?? throw new InvalidOperationException("MaskField not found");

object New(Type t) => Activator.CreateInstance(t);
void Set(object o, string p, object v) => o.GetType().GetProperty(p).SetValue(o, v);
object MakeList(Type itemType) => Activator.CreateInstance(typeof(List<>).MakeGenericType(itemType));
void Add(object list, object item) => ((IList)list).Add(item);
float PointSize(string size) => (float)pointSizeM.Invoke(null, new object[] { size });

object MakeField(string k, int on, string size = "normal", string align = "left", int privacy = 0,
                 string text = "", int order = 0)
{
    var f = New(fieldT);
    Set(f, "K", k); Set(f, "On", on); Set(f, "FontSize", size); Set(f, "Align", align);
    Set(f, "Privacy", privacy); Set(f, "Text", text); Set(f, "Order", order);
    return f;
}

object MakeLayout(string type, IEnumerable<object> fields, int version = 2, string imageDataUrl = null)
{
    var l = New(layoutT);
    Set(l, "LayoutVersion", version);
    Set(l, "Type", type);
    var list = MakeList(fieldT);
    int i = 0;
    foreach (var f in fields) { Set(f, "Order", i++); Add(list, f); }
    Set(l, "Fields", list);
    if (imageDataUrl != null)
    {
        var img = New(imageT);
        Set(img, "Path", "receipt-assets/TEST/abcdef1234567890.png");
        Set(img, "On", 1);
        Set(img, "DataUrl", imageDataUrl);
        Set(l, "Image", img);
    }
    return l;
}

object MakeItem(string name, string spec, double qty, double price, string note = "", string addon = "")
{
    var it = New(itemT);
    Set(it, "Name", name); Set(it, "Spec", spec); Set(it, "Qty", qty);
    Set(it, "Price", price); Set(it, "Amount", Math.Round(price * qty, 2));
    Set(it, "Note", note); Set(it, "Addon", addon);
    return it;
}

object MakeReceipt(bool guest = false)
{
    var r = New(dtoT);
    Set(r, "DocType", guest ? "guest" : "settle");
    Set(r, "ShopName", "示范门店");
    Set(r, "OrderNo", "20261118001");
    Set(r, "TableNo", "A08");
    Set(r, "Address", "广州市天河区示例路 1 号");
    Set(r, "Phone", "020-88886666");
    Set(r, "Operator", "苏");
    Set(r, "PrintedAt", "2026-11-18 12:30:00");
    Set(r, "TotalAmount", 42.0);
    Set(r, "PayMethod", "微信支付");
    Set(r, "MemberName", "张三丰");
    Set(r, "MemberPhone", "13800138000");
    Set(r, "MemberCardNo", "6222021234567890");
    var items = MakeList(itemT);
    Add(items, MakeItem("宫保鸡丁", "微辣", 1, 38, "不要花生"));
    Add(items, MakeItem("米饭", "", 2, 2));
    Set(r, "Items", items);
    return r;
}

object MakeContext(bool guest)
{
    var c = New(ctxT);
    Set(c, "Type", guest ? "guest" : "settle");
    Set(c, "DocType", guest ? "guest" : "settle");
    Set(c, "ShopName", "示范门店");
    Set(c, "OrderNo", "20261118001");
    Set(c, "TableNo", "A08");
    Set(c, "OrderTime", "2026-11-18 12:00:00");
    Set(c, "Operator", "苏");
    Set(c, "OperatedAt", "2026-11-18 12:30:00");
    Set(c, "Total", "42.00");
    Set(c, "AmountDue", "42.00");
    Set(c, "Payment", "微信支付 42.00");
    Set(c, "MemberName", "张**");
    Set(c, "MemberPhone", guest ? "" : "138****8000");
    Set(c, "MemberCardNo", guest ? "" : "6222********7890");
    var masked = MakeList(typeof(string));
    Add(masked, "memberPhone");
    Add(masked, "memberName");
    Add(masked, "memberCardNo");
    Set(c, "Masked", masked);
    var items = MakeList(ctxItemT);
    var it = New(ctxItemT);
    Set(it, "Name", "宫保鸡丁"); Set(it, "Spec", "微辣"); Set(it, "Qty", 1);
    Set(it, "Price", "38.00"); Set(it, "Amount", "38.00"); Set(it, "Note", "不要花生");
    Add(items, it);
    Set(c, "Items", items);
    return c;
}

Graphics NewPrinterGraphics(Bitmap bmp)
{
    var g = Graphics.FromImage(bmp);
    g.PageUnit = GraphicsUnit.Inch;
    g.PageScale = 0.01f;
    return g;
}

(float MinX, float MaxX, int Ink) RenderAndMeasure(object receipt, object layout, float widthUnits,
                                                  float heightUnits = 600f)
{
    int pxW = Math.Max(200, (int)Math.Ceiling(widthUnits / 100f * Dpi) + 20);
    int pxH = Math.Max(200, (int)Math.Ceiling(heightUnits / 100f * Dpi));
    using var bmp = new Bitmap(pxW, pxH, PixelFormat.Format32bppArgb);
    bmp.SetResolution(Dpi, Dpi);
    using (var g = NewPrinterGraphics(bmp))
    {
        g.Clear(Color.White);
        renderM.Invoke(null, new object[]
        {
            g, new RectangleF(0, 0, widthUnits, heightUnits), receipt, layout
        });
    }
    BitmapData data = bmp.LockBits(new Rectangle(0, 0, pxW, pxH), ImageLockMode.ReadOnly,
        PixelFormat.Format32bppArgb);
    try
    {
        int bytes = Math.Abs(data.Stride) * pxH;
        byte[] buf = new byte[bytes];
        System.Runtime.InteropServices.Marshal.Copy(data.Scan0, buf, 0, bytes);
        int minX = int.MaxValue, maxX = -1, ink = 0;
        for (int y = 0; y < pxH; y++)
        {
            int row = y * data.Stride;
            for (int x = 0; x < pxW; x++)
            {
                int i = row + x * 4;
                if (buf[i] < 245 || buf[i + 1] < 245 || buf[i + 2] < 245)
                {
                    ink++;
                    if (x < minX) minX = x;
                    if (x > maxX) maxX = x;
                }
            }
        }
        float up = 100f / Dpi;
        return (minX == int.MaxValue ? 0 : minX * up, maxX < 0 ? 0 : maxX * up, ink);
    }
    finally { bmp.UnlockBits(data); }
}

List<string> VisibleText(object receipt, object layout)
    => (List<string>)visibleM.Invoke(null, new object[] { receipt, layout });

bool Throws(Action a)
{
    try { a(); return false; }
    catch (TargetInvocationException) { return true; }
    catch { return true; }
}

try
{
    // 1. 字号映射
    float small = PointSize("small"), normal = PointSize("normal"), large = PointSize("large");
    Check("GDI 字号 small/normal/large 明确且递增",
        Math.Abs(small - 7.5f) < 0.01 && Math.Abs(normal - 8.5f) < 0.01 && Math.Abs(large - 11f) < 0.01,
        $"small={small} normal={normal} large={large}");

    // 2. 结构/图片 fail-closed
    var emptyLayout = MakeLayout("settle", Array.Empty<object>());
    Check("GDI 空 fields 版式拒绝出票",
        Throws(() => { validateM.Invoke(null, new object[] { emptyLayout }); }));
    var badVersion = MakeLayout("settle", new[] { MakeField("docType", 1) }, version: 1);
    Check("GDI layoutVersion!=2 拒绝出票",
        Throws(() => { validateM.Invoke(null, new object[] { badVersion }); }));
    var imageNoData = MakeLayout("settle", new[] { MakeField("docType", 1) }, imageDataUrl: null);
    var imgOn = New(imageT);
    Set(imgOn, "Path", "receipt-assets/TEST/abcdef1234567890.png");
    Set(imgOn, "On", 1);
    Set(imgOn, "DataUrl", "");
    Set(imageNoData, "Image", imgOn);
    Check("GDI 图片启用但资源缺失拒绝出票",
        Throws(() => { validateM.Invoke(null, new object[] { imageNoData }); }));

    // 3. 字段开关/顺序/隐私（VisibleText 与 Render 同源）
    var settleFields = new List<object>
    {
        MakeField("docType", 1, "large", "center"),
        MakeField("shopName", 1, "large", "center"),
        MakeField("orderNo", 1, "normal", "left"),
        MakeField("amountDue", 1, "large", "right"),
        MakeField("payment", 1, "normal", "right"),
        MakeField("memberPhone", 1, "normal", "left", privacy: 1),
        MakeField("items", 1, "normal", "left"),
        MakeField("qty", 1), MakeField("unitPrice", 1), MakeField("subtotal", 1),
        MakeField("itemNote", 1),
        MakeField("footer", 0, "small", "center", text: "不应出现"),
    };
    var settleLayout = MakeLayout("settle", settleFields);
    var settleReceipt = MakeReceipt();
    var settleText = VisibleText(settleReceipt, settleLayout);
    string joined = string.Join(" | ", settleText);
    Check("GDI 字段开关/标题/金额/菜品列生效",
        joined.Contains("结账单") && joined.Contains("示范门店")
        && joined.Contains("应付金额 42.00") && joined.Contains("支付信息 微信支付 42.00")
        && joined.Contains("宫保鸡丁（微辣）") && joined.Contains("38.00")
        && joined.Contains("不要花生") && !joined.Contains("不应出现"),
        joined);
    Check("GDI 会员手机号按隐私开关脱敏",
        joined.Contains("138****8000") && !joined.Contains("13800138000"), joined);

    // 服务端已脱敏上下文不得二次掩码
    var maskedReceipt = MakeReceipt();
    Set(maskedReceipt, "Context", MakeContext(false));
    string maskedText = string.Join(" | ", VisibleText(maskedReceipt, settleLayout));
    Check("GDI 服务端已脱敏字段不二次掩码",
        maskedText.Contains("138****8000") && !maskedText.Contains("13****00"), maskedText);

    // 4. 客单：即使注入 orderNo/amountDue/payment 也不输出
    var guestFields = new List<object>
    {
        MakeField("docType", 1, "large", "center"),
        MakeField("shopName", 1, "large", "center"),
        MakeField("orderNo", 1), MakeField("amountDue", 1, "large", "right"),
        MakeField("payment", 1), MakeField("items", 1),
        MakeField("qty", 1), MakeField("unitPrice", 1), MakeField("subtotal", 1),
    };
    var guestLayout = MakeLayout("guest", guestFields);
    string guestText = string.Join(" | ", VisibleText(MakeReceipt(guest: true), guestLayout));
    Check("GDI 客单不输出订单号/金额/支付/菜品金额",
        guestText.Contains("客单") && !guestText.Contains("20261118001")
        && !guestText.Contains("42.00") && !guestText.Contains("微信支付")
        && !guestText.Contains("38.00"), guestText);

    // 5. 对齐：同一金额 left 与 right 的像素位置不同
    const float Width80 = 72f / 25.4f * 100f;
    var leftLayout = MakeLayout("settle", new[] { MakeField("amountDue", 1, "normal", "left") });
    var rightLayout = MakeLayout("settle", new[] { MakeField("amountDue", 1, "normal", "right") });
    var leftM = RenderAndMeasure(settleReceipt, leftLayout, Width80, 200f);
    var rightM = RenderAndMeasure(settleReceipt, rightLayout, Width80, 200f);
    Check("GDI 左/右对齐实际位置不同且不超宽",
        leftM.Ink > 0 && rightM.Ink > 0
        && rightM.MinX > leftM.MinX + 20
        && rightM.MaxX <= Width80 + 2 && leftM.MaxX <= Width80 + 2,
        $"left=[{leftM.MinX:0.0},{leftM.MaxX:0.0}] right=[{rightM.MinX:0.0},{rightM.MaxX:0.0}]");

    // 6. 字号：同一文本 large 的墨迹多于 normal
    var normalLayout = MakeLayout("settle", new[] { MakeField("shopName", 1, "normal", "center") });
    var largeLayout = MakeLayout("settle", new[] { MakeField("shopName", 1, "large", "center") });
    var normalM = RenderAndMeasure(settleReceipt, normalLayout, Width80, 200f);
    var largeM = RenderAndMeasure(settleReceipt, largeLayout, Width80, 200f);
    Check("GDI large 字号墨迹多于 normal", largeM.Ink > normalM.Ink,
        $"normalInk={normalM.Ink} largeInk={largeM.Ink}");

    // 7. 58mm 长文本不超宽
    const float Width58 = 189.16f;
    var longReceipt = MakeReceipt();
    var longItems = MakeList(itemT);
    Add(longItems, MakeItem("超长菜名测试招牌特色大份拼盘礼盒装", "加辣加葱加香菜少油少盐", 3, 12.5,
        "不要香菜不要葱不要蒜打包带走请提供餐具"));
    Set(longReceipt, "Items", longItems);
    var longLayout = MakeLayout("settle", new List<object>
    {
        MakeField("docType", 1, "large", "center"),
        MakeField("items", 1), MakeField("qty", 1), MakeField("unitPrice", 1),
        MakeField("subtotal", 1), MakeField("itemNote", 1),
        MakeField("address", 1),
    });
    var longM = RenderAndMeasure(longReceipt, longLayout, Width58, 900f);
    Check("GDI 58mm 长菜名/备注/地址不超宽且正常出墨",
        longM.Ink > 0 && longM.MaxX <= Width58 + 2,
        $"maxX={longM.MaxX:0.0} limit={Width58}");

    // 8. 图片 data URL 真实绘制
    byte[] png;
    using (var bmp = new Bitmap(32, 16))
    using (var g = Graphics.FromImage(bmp))
    {
        g.Clear(Color.Black);
        using var ms = new MemoryStream();
        bmp.Save(ms, ImageFormat.Png);
        png = ms.ToArray();
    }
    var pngLayout = MakeLayout("settle",
        new[] { MakeField("docType", 1, "large", "center") },
        imageDataUrl: "data:image/png;base64," + Convert.ToBase64String(png));
    var pngM = RenderAndMeasure(settleReceipt, pngLayout, Width80, 300f);
    Check("GDI 图片 data URL 可真实绘制", pngM.Ink > 0, $"ink={pngM.Ink}");

    // 9. 充值单：本金/赠送/到账/支付快照
    var rechargeReceipt = New(dtoT);
    Set(rechargeReceipt, "DocType", "recharge");
    Set(rechargeReceipt, "ShopName", "示范门店");
    Set(rechargeReceipt, "MemberName", "张三丰");
    Set(rechargeReceipt, "MemberPhone", "13800138000");
    Set(rechargeReceipt, "MemberCardNo", "6222021234567890");
    Set(rechargeReceipt, "MemberLevel", "金卡");
    Set(rechargeReceipt, "Balance", 110.0);
    Set(rechargeReceipt, "RechargeAmount", 100.0);
    Set(rechargeReceipt, "GiftAmount", 10.0);
    Set(rechargeReceipt, "CreditedAmount", 110.0);
    Set(rechargeReceipt, "PayMethod", "现金");
    var rechargeLayout = MakeLayout("recharge", new List<object>
    {
        MakeField("docType", 1, "large", "center"),
        MakeField("memberCardNo", 1, "normal", "left", privacy: 1),
        MakeField("memberName", 1, "normal", "left", privacy: 1),
        MakeField("rechargeAmount", 1, "large", "right"),
        MakeField("giftAmount", 1, "normal", "right"),
        MakeField("creditedAmount", 1, "large", "right"),
        MakeField("payment", 1, "normal", "left"),
    });
    string rechargeText = string.Join(" | ", VisibleText(rechargeReceipt, rechargeLayout));
    Check("GDI 充值单显示充值/赠送/到账/支付快照",
        rechargeText.Contains("充值单") && rechargeText.Contains("充值金额 100.00")
        && rechargeText.Contains("赠送金额 10.00") && rechargeText.Contains("到账金额 110.00")
        && rechargeText.Contains("支付信息 现金 100.00")
        && rechargeText.Contains("6222********7890") && !rechargeText.Contains("6222021234567890"),
        rechargeText);

    // 10. 撤单/退单共用版式，标题不同
    var refundLayout = MakeLayout("cancel_refund", new List<object>
    {
        MakeField("docType", 1, "large", "center"),
        MakeField("refundTotal", 1, "large", "right"),
        MakeField("refundMethod", 1, "normal", "left"),
        MakeField("remark", 1, "normal", "left"),
    });
    var cancelReceipt = New(dtoT);
    Set(cancelReceipt, "DocType", "cancel");
    Set(cancelReceipt, "RefundTotal", 8.0);
    Set(cancelReceipt, "RefundMethod", "原路退回");
    Set(cancelReceipt, "Remark", "顾客撤单");
    string cancelText = string.Join(" | ", VisibleText(cancelReceipt, refundLayout));
    var refundReceipt = New(dtoT);
    Set(refundReceipt, "DocType", "refund");
    Set(refundReceipt, "RefundTotal", 8.0);
    Set(refundReceipt, "RefundMethod", "原路退回");
    Set(refundReceipt, "Remark", "顾客退菜");
    string refundText = string.Join(" | ", VisibleText(refundReceipt, refundLayout));
    Check("GDI 撤单/退单共用版式且标题分别为撤单/退菜单",
        cancelText.Contains("撤单") && !cancelText.Contains("退菜单")
        && refundText.Contains("退菜单")
        && cancelText.Contains("退款合计 8.00") && refundText.Contains("退款方式 原路退回")
        && refundText.Contains("备注 顾客退菜"),
        cancelText + " || " + refundText);

    // 11. 23 语言字段标签（C# resx）
    var lT = asm.GetType("CashRegister.L", true);
    var setLocaleM = lT.GetMethod("SetLocale", BindingFlags.Public | BindingFlags.Static);
    var trM = lT.GetMethod("T", BindingFlags.Public | BindingFlags.Static);
    string T(string key, params object[] args)
        => (string)trM.Invoke(null, new object[] { key, args });
    bool SetLocale(string code)
        => (bool)setLocaleM.Invoke(null, new object[] { code, false });

    string[] allLocales =
    {
        "zh-CN", "zh-TW", "en-US", "es-ES", "ja-JP", "ko-KR", "th-TH", "vi-VN",
        "ms-MY", "id-ID", "ar-SA", "de-DE", "fr-FR", "pt-BR", "it-IT", "tr-TR",
        "ug-CN", "ru-RU", "lo-LA", "km-KH", "my-MM", "fil-PH", "bo-CN",
    };
    string missingLocale = "";
    foreach (string loc in allLocales)
    {
        if (!SetLocale(loc)) { missingLocale = "SetLocale:" + loc; break; }
        foreach (string key in new[] { "TplField_memberPhone", "TplField_amountDue", "TplType_settle", "TplGroup_header" })
        {
            string value = T(key);
            if (string.IsNullOrWhiteSpace(value) || value == key)
            {
                missingLocale = loc + ":" + key;
                break;
            }
        }
        if (missingLocale.Length > 0) break;
    }
    Check("C# 23 语言字段/类型/分组标签完整", missingLocale.Length == 0, missingLocale);

    SetLocale("en-US");
    string settleTextEn = string.Join(" | ", VisibleText(settleReceipt, settleLayout));
    Check("GDI 英文标签（en-US）",
        settleTextEn.Contains("Mobile Number 138****8000")
        && settleTextEn.Contains("Amount Due 42.00")
        && settleTextEn.Contains("Settlement Receipt"), settleTextEn);
    SetLocale("zh-CN");

    // 12. 脱敏规则与 PHP 一致
    Check("GDI 脱敏规则与 PHP 一致",
        (string)maskFieldM.Invoke(null, new object[] { "memberPhone", "13800138000" }) == "138****8000"
        && (string)maskFieldM.Invoke(null, new object[] { "memberName", "张三丰" }) == "张**"
        && (string)maskFieldM.Invoke(null, new object[] { "memberCardNo", "6222021234567890" }) == "6222********7890");

    // 12. 离线隐私兜底：旧固定版式不得回落原始 PII
    var printerT = asm.GetType("CashRegister.ReceiptPrinter", true);
    var legacyNameM = printerT.GetMethod("LegacyMemberName", BindingFlags.Static | BindingFlags.NonPublic);
    var legacyPhoneM = printerT.GetMethod("LegacyMemberPhone", BindingFlags.Static | BindingFlags.NonPublic);
    var legacyPayerM = printerT.GetMethod("LegacyPayerName", BindingFlags.Static | BindingFlags.NonPublic);
    var redactReceipt = MakeReceipt();
    Set(redactReceipt, "OfflinePrivacy", true);
    string redactedName = (string)legacyNameM.Invoke(null, new[] { redactReceipt });
    string redactedPhone = (string)legacyPhoneM.Invoke(null, new[] { redactReceipt });
    string redactedPayer = (string)legacyPayerM.Invoke(null, new object[] { redactReceipt, "张三丰" });
    Check("离线旧版式会员姓名/手机号/付款人强制隐藏",
        redactedName == "" && redactedPhone == "" && redactedPayer == "",
        $"{redactedName} / {redactedPhone} / {redactedPayer}");
    Set(redactReceipt, "OfflinePrivacy", false);
    Check("在线旧版式保持原有会员信息显示",
        (string)legacyNameM.Invoke(null, new[] { redactReceipt }) == "张三丰"
        && (string)legacyPhoneM.Invoke(null, new[] { redactReceipt }) == "13800138000");

    // 13. 版式缓存：离线使用最后一次已保存模板，隐私开关继续生效
    var cacheT = asm.GetType("CashRegister.TicketLayoutCache", true);
    var cachePathProp = cacheT.GetProperty("CachePath", BindingFlags.Static | BindingFlags.NonPublic | BindingFlags.Public);
    var cacheTryGetM = cacheT.GetMethod("TryGet", BindingFlags.Static | BindingFlags.NonPublic);
    var cacheSetM = cacheT.GetMethod("Set", BindingFlags.Static | BindingFlags.NonPublic);
    var entryT = cacheT.GetNestedType("Entry", BindingFlags.NonPublic | BindingFlags.Public);
    Check("离线缓存类型可访问", cachePathProp != null && cacheTryGetM != null && cacheSetM != null && entryT != null);
    if (cachePathProp != null && cacheTryGetM != null && cacheSetM != null && entryT != null)
    {
        object? oldPath = cachePathProp.GetValue(null);
        string tmpCache = Path.Combine(Path.GetTempPath(), "lsf-tpl-cache-" + Guid.NewGuid().ToString("N") + ".json");
        try
        {
            cachePathProp.SetValue(null, tmpCache);
            var cacheLayout = MakeLayout("settle", new[]
            {
                MakeField("docType", 1, "large", "center"),
                MakeField("memberName", 1, "normal", "left", privacy: 1),
                MakeField("memberPhone", 1, "normal", "left", privacy: 1),
                MakeField("memberCardNo", 1, "normal", "left", privacy: 1),
            });
            cacheSetM.Invoke(null, new object[] { "settle|示范门店", true, cacheLayout, "" });
            object[] callArgs = { "settle|示范门店", null };
            bool hit = (bool)cacheTryGetM.Invoke(null, callArgs);
            object entry = callArgs[1];
            bool hasTemplate = (bool)entryT.GetProperty("HasTemplate").GetValue(entry);
            object cachedLayout = entryT.GetProperty("Layout").GetValue(entry);
            string cachedText = string.Join(" | ", VisibleText(MakeReceipt(), cachedLayout));
            Check("缓存版式按 privacy 开关脱敏（在线）",
                hit && hasTemplate && cachedText.Contains("138****8000")
                && cachedText.Contains("张**") && !cachedText.Contains("13800138000")
                && !cachedText.Contains("张三丰"), cachedText);

            cacheSetM.Invoke(null, new object[] { "guest|示范门店", false, null, "" });
            object[] callArgs2 = { "guest|示范门店", null };
            bool hit2 = (bool)cacheTryGetM.Invoke(null, callArgs2);
            Check("缓存「无模板」状态可区分",
                hit2 && !(bool)entryT.GetProperty("HasTemplate").GetValue(callArgs2[1]));

            // 离线回落决策（Form1 与测试共用 TicketLayoutFallback）
            var fallbackT = asm.GetType("CashRegister.TicketLayoutFallback", true);
            var applyM = fallbackT.GetMethod("Apply", BindingFlags.Static | BindingFlags.NonPublic);
            var layoutProp = dtoT.GetProperty("Layout");
            var redactProp = dtoT.GetProperty("OfflinePrivacy");
            var fbCached = MakeReceipt();
            applyM.Invoke(null, new object[] { fbCached, "settle|示范门店" });
            string fbCachedText = string.Join(" | ", VisibleText(fbCached, layoutProp.GetValue(fbCached)));
            Check("离线回落：命中缓存版式但隐藏会员敏感字段",
                layoutProp.GetValue(fbCached) != null
                && (bool)redactProp.GetValue(fbCached)
                && !fbCachedText.Contains("138****8000") && !fbCachedText.Contains("13800138000")
                && !fbCachedText.Contains("张**") && !fbCachedText.Contains("张三丰")
                && !fbCachedText.Contains("6222********7890") && !fbCachedText.Contains("6222021234567890"),
                fbCachedText);

            var fbNone = MakeReceipt();
            applyM.Invoke(null, new object[] { fbNone, "guest|示范门店" });
            Check("离线回落：即使上次无模板也强制隐藏敏感字段",
                layoutProp.GetValue(fbNone) == null && (bool)redactProp.GetValue(fbNone));

            var fbUnknown = MakeReceipt();
            applyM.Invoke(null, new object[] { fbUnknown, "unknown|示范门店" });
            Check("离线回落：无缓存/未知状态强制隐藏敏感字段",
                layoutProp.GetValue(fbUnknown) == null && (bool)redactProp.GetValue(fbUnknown));

            File.WriteAllText(tmpCache, "{broken");
            object[] callArgs3 = { "settle|示范门店", null };
            bool hit3 = (bool)cacheTryGetM.Invoke(null, callArgs3);
            Check("缓存损坏按未知处理（触发脱敏兜底）", !hit3);
        }
        finally
        {
            if (oldPath != null) cachePathProp.SetValue(null, oldPath);
            try { if (File.Exists(tmpCache)) File.Delete(tmpCache); } catch { }
        }
    }
    else
    {
        Check("缓存版式按 privacy 开关脱敏（在线）", false, "cache API 不可用");
        Check("缓存「无模板」状态可区分", false, "cache API 不可用");
        Check("缓存损坏按未知处理（触发脱敏兜底）", false, "cache API 不可用");
    }
}
catch (Exception ex)
{
    fail++;
    Console.WriteLine($"FAIL 未处理异常 — {ex.GetBaseException().Message}");
}
Console.WriteLine();
Console.WriteLine($"===== TICKET LAYOUT GDI PASS={pass} FAIL={fail} =====");
return fail == 0 ? 0 : 1;

static string FindRepoRoot()
{
    var dir = new DirectoryInfo(AppContext.BaseDirectory);
    while (dir != null)
    {
        if (Directory.Exists(Path.Combine(dir.FullName, "CashRegister"))
            && Directory.Exists(Path.Combine(dir.FullName, "backend-interface-yii2.0.55")))
            return dir.FullName;
        dir = dir.Parent;
    }
    return Directory.GetCurrentDirectory();
}
