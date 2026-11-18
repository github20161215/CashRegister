using System.Collections;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.Drawing.Text;
using System.Reflection;

// 票据排版长期回归测试（2026-11-17 离线版问题 ②）。
//
// 不依赖物理打印机：用 203dpi 位图 + PageUnit=Inch/PageScale=0.01 模拟打印机
// 页面单位（1/100 英寸），通过反射调用真实的 ReceiptPrinter.Render /
// RenderContract，断言：
//   1. 58mm 四列表头与数字列不重叠；
//   2. 客单、结账单、退菜单主要内容不超过可打印宽度；
//   3. 加料/做法/备注按整行宽度换行（不会只用品名列宽度硬折）；
//   4. 80mm 退菜单仍正常。
//
// 运行前先构建收银端：
//   dotnet build CashRegister/CashRegister.csproj -c Debug
// 然后：
//   dotnet run --project tools/ReceiptLayoutTests -c Release
// 可选第一个参数指定 CashRegister.dll 路径。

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
var payT = asm.GetType("CashRegister.ReceiptPaymentDto", true);
var metaT = asm.GetType("CashRegister.ReceiptMetaDto", true);
var summaryT = asm.GetType("CashRegister.ReceiptSummaryDto", true);
var printerT = asm.GetType("CashRegister.ReceiptPrinter", true);
var textT = asm.GetType("CashRegister.ReceiptText", true);
var render = printerT.GetMethod("Render", BindingFlags.NonPublic | BindingFlags.Static)
    ?? throw new InvalidOperationException("Render not found");
var renderContract = printerT.GetMethod("RenderContract", BindingFlags.NonPublic | BindingFlags.Static)
    ?? throw new InvalidOperationException("RenderContract not found");
var colSpec = printerT.GetMethod("ColSpec", BindingFlags.NonPublic | BindingFlags.Static);
var measureLine = textT.GetMethod("MeasureLine", BindingFlags.NonPublic | BindingFlags.Static);
var measureWrapped = textT.GetMethod("MeasureWrapped", BindingFlags.NonPublic | BindingFlags.Static);

object New(Type t) => Activator.CreateInstance(t);
void Set(object o, string p, object v) => o.GetType().GetProperty(p).SetValue(o, v);
object MakeList(Type itemType) => Activator.CreateInstance(typeof(List<>).MakeGenericType(itemType));
float Field(object tuple, string name) => (float)tuple.GetType().GetField(name).GetValue(tuple);

// 48mm 可打印宽（TP586L 驱动实测 189.16 单位）；80mm 纸按 72mm 可打印宽。
const float Width58mm = 189.16f;
const float Width80mm = 72f / 25.4f * 100f;

float UnitsPerPixel(Graphics g) => 100f / g.DpiX;

Graphics NewPrinterGraphics(Bitmap bmp)
{
    var g = Graphics.FromImage(bmp);
    g.PageUnit = GraphicsUnit.Inch;
    g.PageScale = 0.01f;
    return g;
}

object BuildItems()
{
    var items = MakeList(itemT);
    void Add(string name, string spec, string taste, double qty, double price)
    {
        var it = New(itemT);
        Set(it, "Name", name); Set(it, "Spec", spec); Set(it, "Taste", taste);
        Set(it, "Qty", qty); Set(it, "Price", price); Set(it, "Amount", price * qty);
        ((IList)items).Add(it);
    }
    Add("凉拌黄瓜", "", "", 1, 1);
    Add("香辛肉丝", "微辣·免葱", "", 1, 13);
    Add("啤酒", "", "", 1, 1);
    Add("酸菜肉丝", "微辣·免葱", "不要香菜", 2, 12);
    return items;
}

object BuildGuest()
{
    var dto = New(dtoT);
    Set(dto, "SchemaVersion", 1);
    Set(dto, "ShopName", "示范门店");
    Set(dto, "Title", "客单");
    Set(dto, "DocType", "guest");
    Set(dto, "PickupNo", "B-004");
    Set(dto, "OrderNo", "20261117163503800");
    Set(dto, "OpenTime", "2026-11-17 16:35:03");
    Set(dto, "Waiter", "苏");
    Set(dto, "Operator", "苏（1001）");
    Set(dto, "TotalAmount", 39.0);
    Set(dto, "Items", BuildItems());
    return dto;
}

object BuildSettle()
{
    var dto = BuildGuest();
    Set(dto, "Title", "结账单");
    Set(dto, "DocType", "settle");
    Set(dto, "TableNo", "A03");
    Set(dto, "Area", "大厅");
    Set(dto, "People", 4);
    Set(dto, "Received", 50.0);
    Set(dto, "Change", 11.0);
    Set(dto, "Settled", true);
    Set(dto, "PayMethod", "现金");
    var pays = MakeList(payT);
    var p = New(payT); Set(p, "Method", "现金"); Set(p, "Amount", 50.0);
    ((IList)pays).Add(p);
    Set(dto, "Payments", pays);
    return dto;
}

object BuildRefund()
{
    var dto = New(dtoT);
    Set(dto, "SchemaVersion", 1);
    Set(dto, "Title", "退菜单");
    Set(dto, "Subtitle", "前台");
    Set(dto, "DocType", "refund");
    Set(dto, "OrderNo", "20261117163503800");
    Set(dto, "TotalAmount", 1.0);
    Set(dto, "PrintedAt", "2026-11-17 16:49:53");
    var items = MakeList(itemT);
    var it = New(itemT);
    Set(it, "Name", "啤酒"); Set(it, "Qty", 1.0); Set(it, "Price", 1.0); Set(it, "Amount", 1.0);
    ((IList)items).Add(it);
    Set(dto, "Items", items);
    var meta = MakeList(metaT);
    void AddMeta(string label, string value)
    {
        var m = New(metaT); Set(m, "Label", label); Set(m, "Value", value);
        ((IList)meta).Add(m);
    }
    AddMeta("退菜时间", "2026-11-17 16:49:51");
    AddMeta("操作员", "苏");
    AddMeta("原因", "订单查询页手动退菜");
    Set(dto, "Meta", meta);
    var summary = MakeList(summaryT);
    var s = New(summaryT); Set(s, "Label", "合计"); Set(s, "Value", "1.00");
    ((IList)summary).Add(s);
    Set(dto, "Summary", summary);
    return dto;
}

/// 渲染到比可打印宽更宽的位图，返回 [ink 最大 X 像素, 是否有墨]。
(int MaxInkX, bool HasInk) RenderAndMeasure(object dto, float printableUnits, bool contract,
                                           float heightUnits = 700f)
{
    int widthUnits = (int)Math.Ceiling(printableUnits + 100f);
    int pxW = (int)Math.Round(widthUnits * Dpi / 100f);
    int pxH = (int)Math.Round(heightUnits * Dpi / 100f);
    using var bmp = new Bitmap(pxW, pxH);
    bmp.SetResolution((int)Dpi, (int)Dpi);
    using (var g = NewPrinterGraphics(bmp))
    {
        g.Clear(Color.White);
        g.TextRenderingHint = TextRenderingHint.SingleBitPerPixelGridFit;
        g.SmoothingMode = SmoothingMode.None;
        g.InterpolationMode = InterpolationMode.NearestNeighbor;
        var area = new RectangleF(0, 0, printableUnits, heightUnits);
        if (contract) renderContract.Invoke(null, new object[] { g, area, dto });
        else render.Invoke(null, new object[] { g, area, dto });
    }

    int maxInkX = -1;
    bool hasInk = false;
    for (int y = 0; y < pxH; y++)
    {
        for (int x = 0; x < pxW; x++)
        {
            var c = bmp.GetPixel(x, y);
            if (c.R < 245 || c.G < 245 || c.B < 245)
            {
                hasInk = true;
                if (x > maxInkX) maxInkX = x;
            }
        }
    }
    return (maxInkX, hasInk);
}

try
{
    // ---------- 0. 构造 203dpi 模拟打印机 Graphics ----------
    using var probeBmp = new Bitmap(100, 100);
    probeBmp.SetResolution((int)Dpi, (int)Dpi);
    using var probeG = NewPrinterGraphics(probeBmp);
    float up = UnitsPerPixel(probeG);
    var fNorm = new Font("微软雅黑", 8.5f, FontStyle.Regular, GraphicsUnit.Point);

    SizeF Measure(string text, float maxWidth = 100000f, Font font = null)
        => (SizeF)measureWrapped.Invoke(null,
            new object[] { probeG, text, font ?? fNorm, maxWidth, up });

    // ---------- 1. 58mm 四列几何：表头与数字列不重叠 ----------
    float W = Width58mm - 20f;
    var spec = colSpec.Invoke(null, null);
    float colName = Field(spec, "Item1"), colQty = Field(spec, "Item2"), colPrice = Field(spec, "Item3");
    float colAmount = 1f - colName - colQty - colPrice;

    float qtyHeader = Measure("数量").Width;
    float priceHeader = Measure("单价").Width;
    float amountHeader = Measure("金额").Width;
    float qtyValue = Measure("12").Width;
    float priceValue = Measure("13.00").Width;
    float amountValue = Measure("24.00").Width;

    float qtyEnd = W * (colName + colQty);
    float priceEnd = W * (colName + colQty + colPrice);
    float amountEnd = W - 8f;
    float priceStart = priceEnd - priceValue;
    float amountStart = amountEnd - amountValue;
    float qtyStart = qtyEnd - qtyValue;

    Check("58mm 数量列表头不与他人重叠",
        qtyStart >= W * colName + 1f && qtyHeader <= W * colQty + 2f,
        $"qtyStart={qtyStart:0.0} nameEnd={W * colName:0.0} qtyHeader={qtyHeader:0.0} qtyCol={W * colQty:0.0}");
    Check("58mm 单价列数字与数量列有间距",
        priceStart >= qtyEnd + 1f && priceHeader <= W * colPrice + 2f,
        $"priceStart={priceStart:0.0} qtyEnd={qtyEnd:0.0} priceHeader={priceHeader:0.0}");
    Check("58mm 金额列数字与单价列不重叠",
        amountStart >= priceEnd + 1f && amountHeader <= W * colAmount,
        $"amountStart={amountStart:0.0} priceEnd={priceEnd:0.0} amountHeader={amountHeader:0.0} amountCol={W * colAmount:0.0}");

    // ---------- 2. 主要内容不超过可打印宽度 ----------
    var guest = RenderAndMeasure(BuildGuest(), Width58mm, contract: false);
    Check("58mm 客单内容不超过可打印宽度",
        guest.HasInk && guest.MaxInkX <= Width58mm / up + 2,
        $"maxInkX={guest.MaxInkX} limit={(Width58mm / up):0.0}");

    var settle = RenderAndMeasure(BuildSettle(), Width58mm, contract: false);
    Check("58mm 结账单内容不超过可打印宽度",
        settle.HasInk && settle.MaxInkX <= Width58mm / up + 2,
        $"maxInkX={settle.MaxInkX} limit={(Width58mm / up):0.0}");

    var refund58 = RenderAndMeasure(BuildRefund(), Width58mm, contract: true);
    Check("58mm 退菜单内容不超过可打印宽度",
        refund58.HasInk && refund58.MaxInkX <= Width58mm / up + 2,
        $"maxInkX={refund58.MaxInkX} limit={(Width58mm / up):0.0}");

    var refund80Units = Width80mm;
    var refund80 = RenderAndMeasure(BuildRefund(), refund80Units, contract: true);
    Check("80mm 退菜单仍正常且内容不超宽",
        refund80.HasInk && refund80.MaxInkX <= refund80Units / up + 2,
        $"maxInkX={refund80.MaxInkX} limit={(refund80Units / up):0.0}");

    // ---------- 3. 加料/做法/备注按整行宽度换行 ----------
    float nameColW = W * colName - 2f;
    float fullColW = W - 2f;
    float tasteInNameCol = Measure("　做法：不要香菜", nameColW).Height;
    float tasteFullRow = Measure("　做法：不要香菜", fullColW).Height;
    Check("做法按整行宽度换行（不被品名列宽度硬折）",
        tasteFullRow < tasteInNameCol,
        $"nameColHeight={tasteInNameCol:0.0} fullRowHeight={tasteFullRow:0.0}");

    float noteInNameCol = Measure("　备注：不要香菜，不要葱，少油少盐，打包带走", nameColW).Height;
    float noteFullRow = Measure("　备注：不要香菜，不要葱，少油少盐，打包带走", fullColW).Height;
    Check("备注按整行宽度换行",
        noteFullRow <= noteInNameCol,
        $"nameColHeight={noteInNameCol:0.0} fullRowHeight={noteFullRow:0.0}");
}
catch (Exception ex)
{
    fail++;
    Console.WriteLine($"FAIL 未处理异常 — {ex.GetBaseException().Message}");
}
finally
{
}

Console.WriteLine();
Console.WriteLine($"===== RECEIPT LAYOUT PASS={pass} FAIL={fail} =====");
return fail == 0 ? 0 : 1;

static string FindRepoRoot()
{
    var dir = new DirectoryInfo(AppContext.BaseDirectory);
    while (dir != null)
    {
        if (Directory.Exists(Path.Combine(dir.FullName, "CashRegister"))
            && Directory.Exists(Path.Combine(dir.FullName, "backend-interface-yii2.0.55")))
        {
            return dir.FullName;
        }
        dir = dir.Parent;
    }
    return Directory.GetCurrentDirectory();
}
