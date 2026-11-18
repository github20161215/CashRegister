using System.Text.Json;
using CashRegister;

// 退菜响应反序列化回归：后端 code 既可能是数字 200，也可能是字符串业务码。
// 运行：dotnet run --project tools/CashRegisterDtoTests
int pass = 0;
int fail = 0;

void Check(string name, bool ok, string detail = "")
{
    if (ok)
    {
        pass++;
        Console.WriteLine($"PASS {name}");
    }
    else
    {
        fail++;
        Console.WriteLine($"FAIL {name}{(detail.Length > 0 ? " — " + detail : "")}");
    }
}

var opts = new JsonSerializerOptions(JsonSerializerDefaults.Web);

// 任务中的实际出错样例（后端退菜成功响应）
const string errorSample = "{\"code\":200,\"success\":true,\"message\":\"已退 1 份，金额已同步\"}";
var sample = JsonSerializer.Deserialize<SaveResultDto>(errorSample, opts);
Check("数字 code 200 可反序列化", sample is not null);
Check("数字 code 200 -> 字符串 \"200\"", sample?.Code == "200", sample?.Code ?? "<null>");
Check("success/message 正常", sample?.Success == true && sample?.Message == "已退 1 份，金额已同步");

// 业务错误码保持字符串语义
const string businessError = "{\"success\":false,\"code\":\"E_RETURN_LIMIT\",\"message\":\"退菜数量超过可退数量\"}";
var biz = JsonSerializer.Deserialize<SaveResultDto>(businessError, opts);
Check("字符串业务码 E_RETURN_LIMIT 保持原样", biz?.Code == "E_RETURN_LIMIT", biz?.Code ?? "<null>");
Check("业务失败 success=false", biz?.Success == false);

// 缺省 / null / 其它数字形态
var missing = JsonSerializer.Deserialize<SaveResultDto>("{\"success\":true,\"message\":\"ok\"}", opts);
Check("缺少 code -> 空字符串", missing?.Code == "", missing?.Code ?? "<null>");

var nullCode = JsonSerializer.Deserialize<SaveResultDto>("{\"code\":null}", opts);
Check("code=null -> 空字符串", nullCode?.Code == "", nullCode?.Code ?? "<null>");

var decimalCode = JsonSerializer.Deserialize<SaveResultDto>("{\"code\":200.5}", opts);
Check("小数 code -> InvariantCulture 字符串", decimalCode?.Code == "200.5", decimalCode?.Code ?? "<null>");

// 2026-11-18：V2 生效版式响应（bossOk 只有 code=200，没有 success 字段）
const string layoutSample = """
{
  "code": 200,
  "message": "",
  "data": {
    "hasTemplate": true,
    "ticketType": "settle",
    "docTitle": "结账单",
    "imageDataUrl": "data:image/png;base64,AAAA",
    "layout": {
      "layoutVersion": 2,
      "type": "settle",
      "image": { "path": "receipt-assets/SH-1/abcdef1234567890.png", "on": 1 },
      "fields": [
        { "k": "docType", "on": 1, "fontSize": "large", "align": "center", "privacy": 0, "text": "", "order": 0 },
        { "k": "amountDue", "on": 1, "fontSize": "large", "align": "right", "privacy": 0, "text": "", "order": 1 }
      ]
    }
  }
}
""";
var layoutRes = JsonSerializer.Deserialize<TicketLayoutResponseDto>(layoutSample, opts);
Check("tpl-layout(code=200 无 success) 可反序列化",
    layoutRes is not null && layoutRes.Code == 200 && layoutRes.Data?.HasTemplate == true);
Check("tpl-layout 版式字段/图片 data URL 完整",
    layoutRes?.Data?.Layout?.LayoutVersion == 2
    && layoutRes.Data.Layout.Fields.Count == 2
    && layoutRes.Data.Layout.Fields[1].K == "amountDue"
    && layoutRes.Data.Layout.Fields[1].Align == "right"
    && layoutRes.Data.ImageDataUrl.StartsWith("data:image/png;base64,"));

// 服务端 local 打印载荷：layout + 已脱敏 context（masked 列表防二次掩码）
const string receiptSample = """
{
  "schemaVersion": 1,
  "docType": "settle",
  "title": "结账单",
  "ticketType": "settle",
  "layout": { "layoutVersion": 2, "type": "settle",
    "fields": [{ "k": "memberPhone", "on": 1, "fontSize": "normal", "align": "left", "privacy": 1, "text": "", "order": 0 }] },
  "context": {
    "type": "settle", "docType": "settle", "shopName": "示范门店",
    "memberPhone": "138****8000", "masked": ["memberPhone"],
    "items": [{ "name": "宫保鸡丁", "qty": 1, "price": "38.00", "amount": "38.00" }]
  },
  "items": []
}
""";
var rcpt = JsonSerializer.Deserialize<ReceiptDto>(receiptSample, opts);
Check("receipt_json(layout+context) 可反序列化",
    rcpt?.Layout?.LayoutVersion == 2 && rcpt.Context?.MemberPhone == "138****8000"
    && rcpt.Context.Masked.Contains("memberPhone")
    && rcpt.Context.Items.Count == 1 && rcpt.Context.Items[0].Amount == "38.00");

Console.WriteLine($"\n===== CASHREGISTER DTO PASS={pass} FAIL={fail} =====");
return fail == 0 ? 0 : 1;
