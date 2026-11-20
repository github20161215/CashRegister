using System;
using System.Collections.Generic;
using System.Globalization;
using System.Text.Json;
using System.Text.Json.Serialization;

namespace CashRegister
{
    public class ProductDto
    {
        public int id { get; set; }
        public string Name { get; set; } = string.Empty;
        public double Price { get; set; }
        public string Category { get; set; } = string.Empty;
        public int Stock { get; set; }   // 从 ProductadminDto 挪过来
        public int Sales { get; set; }   // 从 ProductadminDto 挪过来
    }

    public class CartItemDto
    {
        public string Name { get; set; } = string.Empty;
        public double Price { get; set; }
        public int Qty { get; set; }
    }

    public class CheckoutRequestDto
    {
        public List<CartItemDto> Items { get; set; } = new();
        public double TotalAmount { get; set; }
    }

    public class CheckoutResponseDto
    {
        public bool Success { get; set; }
        public int SaleId { get; set; }
        public string Message { get; set; } = string.Empty;
    }
    public class ApiResponse<T>
    {
        public int Code { get; set; }
        public T Data { get; set; }
    }
   

    /// <summary>
    /// 后端 code 字段既可能是数字 HTTP 状态码（200），也可能是字符串业务码
    /// （E_ACTION_CONFLICT / E_RETURN_LIMIT）。统一按字符串读取，避免
    /// System.Text.Json 抛 “Cannot get the value of a token type 'Number' as a string”。
    /// </summary>
    public sealed class FlexibleStringCodeConverter : JsonConverter<string>
    {
        // 默认情况下 string 转换器不会收到 JSON null；这里显式接管，
        // 保证 "code": null 也回落到空字符串，页面不会拿到 null。
        public override bool HandleNull => true;

        public override string Read(ref Utf8JsonReader reader, Type typeToConvert, JsonSerializerOptions options)
        {
            switch (reader.TokenType)
            {
                case JsonTokenType.String:
                    return reader.GetString() ?? string.Empty;
                case JsonTokenType.Number:
                    if (reader.TryGetInt64(out var integer))
                        return integer.ToString(CultureInfo.InvariantCulture);
                    if (reader.TryGetDecimal(out var dec))
                        return dec.ToString(CultureInfo.InvariantCulture);
                    return reader.GetDouble().ToString(CultureInfo.InvariantCulture);
                case JsonTokenType.Null:
                    return string.Empty;
                default:
                    throw new JsonException($"Unsupported code token type: {reader.TokenType}");
            }
        }

        public override void Write(Utf8JsonWriter writer, string value, JsonSerializerOptions options)
            => writer.WriteStringValue(value ?? string.Empty);
    }

    public class SaveResultDto
    {
        [JsonPropertyName("success")]
        public bool Success { get; set; }

        [JsonPropertyName("message")]
        public string Message { get; set; } = string.Empty;

        // C40-04：后端错误码透传（E_ACTION_IN_FLIGHT / E_ACTION_CONFLICT 等），
        // 前端按码决定清幂等键还是保留重试。
        // 退菜等接口成功时后端返回数字 code: 200，必须兼容数字和字符串两种形态。
        [JsonPropertyName("code")]
        [JsonConverter(typeof(FlexibleStringCodeConverter))]
        public string Code { get; set; } = "";
    }
    public class OrderDto
    {
        public int Id { get; set; }
        public string OrderNo { get; set; } = string.Empty;
        public string TableNo { get; set; } = string.Empty;
        public int People { get; set; }
        public string Status { get; set; } = string.Empty;
        public string Time { get; set; } = string.Empty;
        public string Cashier { get; set; } = string.Empty;
        public string Waiter { get; set; } = string.Empty;
        public double Amount { get; set; }
        public double Subtotal { get; set; }
        public double Discount { get; set; }
        public int ItemCount { get; set; }
        public int QtyCount { get; set; }
        public List<CartItemDto> Dishes { get; set; } = new();
    }
    // 桌台
    public class TableDto
    {
        public int Id { get; set; }
        public string TableNo { get; set; } = string.Empty;
        public string Area { get; set; } = string.Empty;
        public int People { get; set; }
        public string State { get; set; } = string.Empty;      // idle / dining / reserved / cleaning / disabled
        public string StateText { get; set; } = string.Empty;  // 空闲 / 用餐中 / 已预订 / 待清台 / 已停用
        public string Waiter { get; set; } = string.Empty;
        public int OrderedCount { get; set; }
        public int ServedCount { get; set; }
        public double Amount { get; set; }
        public int Duration { get; set; }
        public int OrderId { get; set; }
        public string CustomerName { get; set; } = string.Empty;
        public string ReservedTime { get; set; } = string.Empty;
        public string RemainingTime { get; set; } = string.Empty;
        public double Deposit { get; set; }
        public bool DepositPaid { get; set; }
        public string TableType { get; set; } = "方桌";          // 方桌 / 圆桌 / 卡座 / 包间
        public bool Bookable { get; set; } = true;               // 可被预订
        public bool Enabled { get; set; } = true;                // 启用状态
    }

    // 桌台汇总计数
    public class TableSummaryDto
    {
        public int Idle { get; set; }
        public int Dining { get; set; }
        public int Reserved { get; set; }
        public int Cleaning { get; set; }
        public int Disabled { get; set; }
    }

    // 开台服务员（本店在职员工）
    public class TableStaffDto
    {
        public string EmployeeNo { get; set; } = string.Empty;
        public string Name { get; set; } = string.Empty;
        public string Role { get; set; } = string.Empty;
    }

    // 桌台列表整体数据（区域 + 桌台 + 汇总 + 员工）
    public class TableListDataDto
    {
        public List<string> Areas { get; set; } = new();
        public List<TableDto> List { get; set; } = new();
        public TableSummaryDto Summary { get; set; } = new();
        public List<TableStaffDto> Staff { get; set; } = new();
    }

    // 桌台列表接口响应（收银端接口格式：{ success, data }）
    public class TableListResponseDto
    {
        public bool Success { get; set; }
        public TableListDataDto Data { get; set; } = new();
    }

    // 桌台
    public class OpenTableRequestDto
    {
        public int TableId { get; set; }
        public int People { get; set; }
        /// <summary>预约桌三选一：reservation=预约客人 / walkin=散客 / cancel=取消预约</summary>
        public string Mode { get; set; } = string.Empty;
        /// <summary>散客占用有订金的预约桌时的订金去向：原路退回 / 转门店储值 / 违约金没收</summary>
        public string DepositDest { get; set; } = string.Empty;
        public string OperatorNo { get; set; } = string.Empty;
        public string Device { get; set; } = string.Empty;
    }

    // ===== 桌台点餐（点菜 / 加菜续点） =====
    public class TableOrderItemDto
    {
        public int Id { get; set; }
        public int OrderId { get; set; }                       // 明细所属订单（并台时用于催菜分区校验）
        public int ProductId { get; set; }
        public string Name { get; set; } = string.Empty;
        public double Price { get; set; }
        public int Qty { get; set; }
        public int ReturnQty { get; set; }                    // 已退份数
        public int EffQty { get; set; }                       // 有效份数 = 下单份数 - 已退份数
        public string Spec { get; set; } = string.Empty;     // 做法/口味备注
        public int ServedQty { get; set; }                    // 已上份数
        public double Amount { get; set; }
        public string TableNo { get; set; } = string.Empty;  // 并台后的来源桌号
        public int TicketId { get; set; }                     // 后厨票号（0 = 尚未建票）
        public string KdsState { get; set; } = string.Empty; // 后厨票状态
        public int Called { get; set; }                       // 后厨叫号标记
        public int Rushed { get; set; }                       // 已催菜标记
        public double TaxRate { get; set; }                   // 税率%（价内拆分/价外加价）
        public string TaxType { get; set; } = string.Empty;   // 价内含税 | 价外加税
    }

    public class TableOrderInfoDto
    {
        public int Id { get; set; }
        public string OrderNo { get; set; } = string.Empty;
        public string OrderMode { get; set; } = string.Empty; // quick=收银点餐 / table=桌台点餐
        public string PickupNo { get; set; } = string.Empty;  // 收银点餐取餐号
        public string TableNo { get; set; } = string.Empty;
        public int People { get; set; }
        public string Status { get; set; } = string.Empty;
        public string Waiter { get; set; } = string.Empty;
        public string Remark { get; set; } = string.Empty;
        public string OrderTime { get; set; } = string.Empty; // 下单完整时间
        public string OpenTime { get; set; } = string.Empty;   // HH:mm
        public string OpenDate { get; set; } = string.Empty;   // yyyyMMdd
        public int DurationMin { get; set; }
        public double OrderedAmount { get; set; }
        public int DishCount { get; set; }
        public int ItemCount { get; set; }
        public int QtyCount { get; set; }
        public int MergeRoot { get; set; }
        public string MergeTableNo { get; set; } = string.Empty;
        public List<string> MergeTables { get; set; } = new();
        public bool IsMergeGroup { get; set; }
    }

    public class TableOrderTableDto
    {
        public int Id { get; set; }
        public string TableNo { get; set; } = string.Empty;
        public string Area { get; set; } = string.Empty;
        public int People { get; set; }
        public string Waiter { get; set; } = string.Empty;
        public string State { get; set; } = string.Empty;
    }

    public class TableOrderDetailDto
    {
        public TableOrderInfoDto Order { get; set; } = new();
        public TableOrderTableDto? Table { get; set; }
        public string ShopName { get; set; } = string.Empty;
        public List<TableOrderItemDto> Items { get; set; } = new();
    }

    // 点餐明细接口响应（{ success, message, data }）
    public class TableOrderDetailResponseDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public TableOrderDetailDto? Data { get; set; }
    }

    // 规格项（点餐页选规格的加价来源；金额一律以服务端为准）
    public class PosSpecItemDto
    {
        public int Id { get; set; }
        public string Name { get; set; } = string.Empty;
        public double PriceDiff { get; set; }
        public string Image { get; set; } = string.Empty;
        public bool IsDefault { get; set; }
    }

    // 规格组（菜品关联后点餐时必须先选；required=必选，multi=可多选）
    public class PosSpecGroupDto
    {
        public int Id { get; set; }
        public string Name { get; set; } = string.Empty;
        public bool Required { get; set; }
        public bool Multi { get; set; }
        public bool InSku { get; set; }                       // 该菜品下此组是否参与 SKU 组合定价
        public int MinSel { get; set; }                       // 最少选择数（0=不限制）
        public int MaxSel { get; set; }                       // 最多选择数（0=不限制）
        public List<PosSpecItemDto> Items { get; set; } = new();
    }

    // 加料项（加料组与规格组独立，price 为每份加价）
    public class PosAddonItemDto
    {
        public int Id { get; set; }
        public string Name { get; set; } = string.Empty;
        public double Price { get; set; }
    }

    // 加料组（随菜单下发；缺少该 DTO 会导致 C# 反序列化时静默丢弃 addonGroups）
    public class PosAddonGroupDto
    {
        public int Id { get; set; }
        public string Name { get; set; } = string.Empty;
        public bool Required { get; set; }
        public bool Multi { get; set; }
        public int MinSel { get; set; }
        public int MaxSel { get; set; }
        public List<PosAddonItemDto> Items { get; set; } = new();
    }

    // SKU 组合（skuMode=true 时由规格项组合决定售价和库存）
    public class PosProductSkuDto
    {
        public int Id { get; set; }
        public string ComboKey { get; set; } = string.Empty;
        public List<int> SpecItemIds { get; set; } = new();
        public string Name { get; set; } = string.Empty;
        public string SkuCode { get; set; } = string.Empty;
        public string Barcode { get; set; } = string.Empty;
        public double Price { get; set; }
        public double? MemberPrice { get; set; }
        public double StockQty { get; set; }
        public bool UseStock { get; set; }
        public int Status { get; set; }
        public bool Soldout { get; set; }
    }

    // 点餐菜单项（tbl_products）
    public class PosMenuItemDto
    {
        public int Id { get; set; }
        public string Name { get; set; } = string.Empty;
        public string Category { get; set; } = string.Empty;
        public string Image { get; set; } = string.Empty;      // 菜品图片相对路径
        public double Price { get; set; }
        public double StockQty { get; set; }
        public int Sales { get; set; }
        public bool Soldout { get; set; }
        public bool UseStock { get; set; }                    // 是否启用库存管控（决定卡片是否显示剩余数/售罄）
        public bool LowStock { get; set; }                     // 低于预警值（有货但快没了）
        public double TaxRate { get; set; }                   // 税率%
        public string TaxType { get; set; } = string.Empty;   // 价内含税 | 价外加税
        public double? MemberPrice { get; set; }              // 会员价（null=未设置，优先于等级折扣）
        public bool MemberDiscount { get; set; } = true;      // 参与会员等级折扣（false=固定价不打折）
        public bool PromoDiscount { get; set; } = true;       // 参与优惠活动（false=不参与满减/折扣类活动）
        public List<PosSpecGroupDto> SpecGroups { get; set; } = new();   // 关联的规格组（无则空数组）
        public List<PosAddonGroupDto> AddonGroups { get; set; } = new(); // 关联的加料组（无则空数组）
        public bool SkuMode { get; set; }                     // true=按 SKU 组合定价
        public List<PosProductSkuDto> Skus { get; set; } = new();        // 上架 SKU 组合
    }

    // 套餐候选菜品（tbl_combo_items）：price=单点价（弹窗展示用），extraPrice=选它要加的价
    public class PosComboItemDto
    {
        public int Id { get; set; }
        public int ProductId { get; set; }
        public string Name { get; set; } = string.Empty;
        public double Price { get; set; }
        public double ExtraPrice { get; set; }
        public bool Soldout { get; set; }
    }

    // 套餐分组（N 选 M）
    public class PosComboGroupDto
    {
        public int Id { get; set; }
        public string Name { get; set; } = string.Empty;
        public int PickCount { get; set; }
        public bool Required { get; set; }
        public List<PosComboItemDto> Items { get; set; } = new();
    }

    // 点餐页套餐（tbl_combos + 分组 + 候选菜品）
    public class PosComboDto
    {
        public int Id { get; set; }
        public string Name { get; set; } = string.Empty;
        public double Price { get; set; }
        public double OrigTotal { get; set; }                 // 划线原价（必选组取 pickCount 份 × 组内最贵之和）
        public bool Available { get; set; } = true;           // 在售菜品不足时 false → 点餐页置灰
        public List<PosComboGroupDto> Groups { get; set; } = new();
    }

    // 点餐菜单接口响应
    public class PosMenuResponseDto
    {
        public bool Success { get; set; }
        public List<PosMenuItemDto> Data { get; set; } = new();
        public List<PosComboDto> Combos { get; set; } = new();
        // 后端分类顺序（含暂无菜品的空分类），收银端点餐分类栏直接使用
        public List<string> Categories { get; set; } = new();
    }

    // 结账页会员查询项（tbl_members）
    public class PosMemberDto
    {
        public int Id { get; set; }
        public string CardNo { get; set; } = string.Empty;
        public string Name { get; set; } = string.Empty;
        public string Phone { get; set; } = string.Empty;
        public string Level { get; set; } = string.Empty;
        public string Gender { get; set; } = string.Empty;
        public string Birthday { get; set; } = string.Empty;
        public double Balance { get; set; }
        public double GiftBalance { get; set; }
        public double RechargeTotal { get; set; }
        public string Status { get; set; } = "正常";
        public int Points { get; set; }
        public double TotalConsume { get; set; }
        public int ConsumeCount { get; set; }
        public string JoinedAt { get; set; } = string.Empty;
        public double LevelRate { get; set; } = 1;            // 等级折扣率（0.95 = 95折）
        public string LevelColor { get; set; } = "#6b7280";   // 等级徽章色
    }

    // 会员查询接口响应
    public class PosMemberLookupDataDto
    {
        public List<PosMemberDto> Members { get; set; } = new();
        public int Matched { get; set; }
    }

    public class PosMemberLookupResponseDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public PosMemberLookupDataDto? Data { get; set; }
    }

    // ===== 会员储值充值 =====
    public class RechargePlanDto
    {
        public int PromoId { get; set; }
        public string Name { get; set; } = string.Empty;
        public double Recharge { get; set; }
        public double GiftAmount { get; set; }
    }

    public class RechargePlansResponseDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public RechargePlansDataDto? Data { get; set; }
    }

    public class RechargePlansDataDto
    {
        public List<RechargePlanDto> Plans { get; set; } = new();
    }

    public class MemberRechargeResponseDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public MemberRechargeDataDto? Data { get; set; }
    }

    public class MemberRechargeDataDto
    {
        public int MemberId { get; set; }
        public string Name { get; set; } = string.Empty;
        public double Amount { get; set; }
        public double Principal { get; set; }                 // 充值本金（与 Amount 同口径）
        public double Gift { get; set; }
        public double CreditAmount { get; set; }              // 到账总额 = 本金 + 赠送
        public int PromoId { get; set; }
        public string PromoName { get; set; } = string.Empty;
        public double Balance { get; set; }
        public double BalanceBefore { get; set; }             // 充值前余额
        public double BalanceAfter { get; set; }              // 充值后余额
        public double GiftBalance { get; set; }               // 充值后赠送账本
        public double RechargeTotal { get; set; }             // 累计充值（不含赠送）
        public double GiftTotal { get; set; }                 // 累计赠送
        public string PayMethod { get; set; } = string.Empty;
        public bool Upgraded { get; set; }                    // 储值联动自动升级
        public string UpgradeFrom { get; set; } = string.Empty;
        public string UpgradeTo { get; set; } = string.Empty;
        public bool SmsSent { get; set; }                     // B5-09 起固定 false（兼容旧客户端）
        public bool Duplicate { get; set; }                   // 幂等重复请求：返回首次结果快照
    }

    // 单笔收款记录（tbl_order_payment）
    public class OrderPaymentDto
    {
        public int Id { get; set; }
        public int PaySeq { get; set; }
        public string Method { get; set; } = string.Empty;
        public double Amount { get; set; }
        public double BalanceUsed { get; set; }
        public double ChangeAmount { get; set; }
        public int PayerSeq { get; set; }
        public string PayerName { get; set; } = string.Empty;
        public double ShareAmount { get; set; }
        public string MemberName { get; set; } = string.Empty;
        public string Operator { get; set; } = string.Empty;
        public string PaidAt { get; set; } = string.Empty;
    }

    // 订单收款进度（已收 / 剩余 / 分笔明细）
    public class OrderPayInfoDto
    {
        public int OrderId { get; set; }
        public string OrderNo { get; set; } = string.Empty;
        public string PickupNo { get; set; } = string.Empty;  // 收银点餐取餐号（下单客单/结账单共用）
        public string TableNo { get; set; } = string.Empty;
        public string Status { get; set; } = string.Empty;
        public double Total { get; set; }
        public double ServiceFee { get; set; }                // 服务费（已落到订单行的）
        public double ServiceRate { get; set; }
        public string ServiceMode { get; set; } = string.Empty;
        public double TaxAmount { get; set; }
        public int PromoId { get; set; }                      // 本单生效的优惠活动
        public string PromoName { get; set; } = string.Empty;
        public double PromoAmount { get; set; }               // 活动让利额（已落订单行）
        public double MemberDiscount { get; set; }            // 会员折扣让利额（已落订单行）
        public string MemberLevel { get; set; } = string.Empty;
        public int CouponId { get; set; }                     // 本单使用的会员券（已落订单行）
        public string CouponName { get; set; } = string.Empty;
        public double CouponDiscount { get; set; }
        public double Received { get; set; }
        public double ReceivedBalance { get; set; }
        public double Remain { get; set; }
        public bool Settled { get; set; }
        public string PayMethod { get; set; } = string.Empty;
        public int MemberId { get; set; }
        public string MemberName { get; set; } = string.Empty;
        public List<OrderPaymentDto> Payments { get; set; } = new();
    }

    public class OrderPayInfoResponseDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public OrderPayInfoDto? Data { get; set; }
    }

    // 收款结果（记一笔收款 / 分笔收款）
    public class OrderPayResultDto
    {
        public int OrderId { get; set; }
        public string OrderNo { get; set; } = string.Empty;
        public string TableNo { get; set; } = string.Empty;
        public double Total { get; set; }
        public double ServiceFee { get; set; }                // 本单服务费（订单行落库值）
        public int PromoId { get; set; }                      // 本单优惠活动（订单行落库值）
        public string PromoName { get; set; } = string.Empty;
        public double PromoAmount { get; set; }
        public double MemberDiscount { get; set; }            // 会员折扣让利额（订单行落库值）
        public string MemberLevel { get; set; } = string.Empty;
        public int CouponId { get; set; }                     // 本单使用的会员券（订单行落库值）
        public string CouponName { get; set; } = string.Empty;
        public double CouponDiscount { get; set; }
        public int PointsGiven { get; set; }                  // 收齐时按积分倍率发的积分
        public int PaySeq { get; set; }
        public double ThisPay { get; set; }
        public double PaidAmount { get; set; }
        public double BalanceUsed { get; set; }
        public string MemberName { get; set; } = string.Empty;
        public double ChangeAmount { get; set; }
        public double Received { get; set; }
        public double ReceivedBalance { get; set; }
        public double Remain { get; set; }
        public string PayMethod { get; set; } = string.Empty;
        public bool Settled { get; set; }
    }

    public class OrderPayResponseDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public OrderPayResultDto? Data { get; set; }
    }

    // 交接班
    public class ShiftDto
    {
        public Dictionary<string, double> Payments { get; set; } = new();
        public int DoneCount { get; set; }
        public int RefundCount { get; set; }
        public int PendingCount { get; set; }
        public double DiscountTotal { get; set; }
        public double TotalAmount { get; set; }
        public double OpeningCash { get; set; }
        public double CashIncome { get; set; }
        public double CashExpense { get; set; }
        public double ExpectedCash { get; set; }
        public double ActualCash { get; set; }
        public List<ShiftOrderDto> Details { get; set; } = new();   // 订单明细（本班次有收款的订单）
        public List<ShiftSoldDto> Sold { get; set; } = new();       // 菜品销量汇总（本班次已结订单）
        public string Operator { get; set; } = string.Empty;        // 收银员（前端登录态传入）
        public string Scope { get; set; } = "today";                // 统计口径：shift=本班次 / today=今日（未开班）
        public ShiftInfoDto? Shift { get; set; }                    // 进行中的班次（未开班为 null）
    }

    // 班次（tbl_shifts）
    public class ShiftInfoDto
    {
        public int Id { get; set; }
        public string ShiftNo { get; set; } = string.Empty;
        public string CashierNo { get; set; } = string.Empty;
        public string CashierName { get; set; } = string.Empty;
        public string OpenedAt { get; set; } = string.Empty;
        public double OpeningCash { get; set; }
        public double CashOut { get; set; }
        public string Status { get; set; } = string.Empty;
    }

    public class ShiftCurrentDto
    {
        public bool Active { get; set; }
        public ShiftInfoDto? Shift { get; set; }
    }

    // 开班
    public class ShiftOpenResponseDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public ShiftOpenDataDto? Data { get; set; }
    }

    public class ShiftOpenDataDto
    {
        public int Id { get; set; }
        public string ShiftNo { get; set; } = string.Empty;
        public string CashierName { get; set; } = string.Empty;
        public string OpenedAt { get; set; } = string.Empty;
        public double OpeningCash { get; set; }
    }

    // 现金支出
    public class ShiftCashOutResponseDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public ShiftCashOutDataDto? Data { get; set; }
    }

    public class ShiftCashOutDataDto
    {
        public double Amount { get; set; }
        public string Reason { get; set; } = string.Empty;
        public double CashOut { get; set; }
    }

    // 交班落库
    public class ShiftCloseResponseDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public ShiftCloseDataDto? Data { get; set; }
    }

    public class ShiftCloseDataDto
    {
        public int Id { get; set; }
        public string ShiftNo { get; set; } = string.Empty;
        public double TotalAmount { get; set; }
        public double OpeningCash { get; set; }
        public double CashIncome { get; set; }
        public double CashExpense { get; set; }
        public double ExpectedCash { get; set; }
        public double ActualCash { get; set; }
        public double DiffCash { get; set; }
        public int DoneCount { get; set; }
        public int PendingCount { get; set; }
        public double DiscountTotal { get; set; }
    }

    // 交班单 · 订单明细行
    public class ShiftOrderDto
    {
        public string OrderNo { get; set; } = string.Empty;
        public string TableNo { get; set; } = string.Empty;
        public string Time { get; set; } = string.Empty;
        public string PayMethod { get; set; } = string.Empty;
        public double Amount { get; set; }
        public bool Settled { get; set; }
    }

    // 交班单 · 菜品销量汇总行
    public class ShiftSoldDto
    {
        public string Name { get; set; } = string.Empty;
        public double Qty { get; set; }
        public double Amount { get; set; }
    }
    // 库存
    public class StockDto
    {
        public int Id { get; set; }
        public string Code { get; set; } = string.Empty;
        public string Name { get; set; } = string.Empty;
        public string SubName { get; set; } = string.Empty;
        public string Unit { get; set; } = string.Empty;
        public string Category { get; set; } = string.Empty;
        public int StockQty { get; set; }
        public int WarningQty { get; set; }
        public double AvgPrice { get; set; }
    }
    // 库存
    public class MemberDto
    {
        public int Id { get; set; }
        public string CardNo { get; set; } = string.Empty;
        public string Name { get; set; } = string.Empty;
        public string Phone { get; set; } = string.Empty;
        public string Level { get; set; } = string.Empty;
        public string Gender { get; set; } = string.Empty;
        public string Birthday { get; set; } = string.Empty;
        public double Balance { get; set; }
        public double GiftBalance { get; set; }
        public double RechargeTotal { get; set; }
        public int Points { get; set; }
        public double TotalConsume { get; set; }
        public int ConsumeCount { get; set; }
        public int CardCount { get; set; }
        public string Status { get; set; } = "正常";
        public string JoinedAt { get; set; } = string.Empty;
        public string CardType { get; set; } = "储值卡";
        public List<MemberLogDto> Logs { get; set; } = new();
    }

    // ==================== 会员等级（tbl_member_level） ====================
    public class MemberLevelDto
    {
        public int Id { get; set; }
        public string Name { get; set; } = string.Empty;
        public string BadgeColor { get; set; } = "#6b7280";
        public double Discount { get; set; }                  // 90 = 9折，100 = 不打折
        public string UpgradeType { get; set; } = "累计充值";  // 累计充值 | 累计消费
        public double UpgradeThreshold { get; set; }
        public List<string> Benefits { get; set; } = new();
        public bool AutoDemote { get; set; }
        public int PointsRate { get; set; } = 1;              // 积分倍率（消费 1 元得 N 积分）
        public int MemberCount { get; set; }
        public int Sort { get; set; }
        public int Status { get; set; }
    }

    public class MemberLevelListResponseDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public MemberLevelListDataDto? Data { get; set; }
    }

    public class MemberLevelListDataDto
    {
        public List<MemberLevelDto> Levels { get; set; } = new();
    }

    // ==================== 开卡 / 退卡 ====================
    public class MemberCreateResponseDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public MemberCreateDataDto? Data { get; set; }
    }

    public class MemberCreateDataDto
    {
        public int Id { get; set; }
        public string CardNo { get; set; } = string.Empty;
        public string Name { get; set; } = string.Empty;
        public string Phone { get; set; } = string.Empty;
        public string Level { get; set; } = string.Empty;
        public string Gender { get; set; } = string.Empty;
        public string Birthday { get; set; } = string.Empty;
        public double Balance { get; set; }
        public double GiftBalance { get; set; }
        public int Points { get; set; }
        public int CouponId { get; set; }                     // 自动发的新人券
        public string CouponTitle { get; set; } = string.Empty;
        public double CouponAmount { get; set; }
        public int CouponValidDays { get; set; }
        public bool BirthdayCoupon { get; set; }              // 生日当天开卡加发生日券
        public bool SmsSent { get; set; }                     // 开卡短信（模拟通道）
    }

    public class MemberRefundCardResponseDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public MemberRefundCardDataDto? Data { get; set; }
    }

    public class MemberRefundCardDataDto
    {
        public int MemberId { get; set; }
        public double Refunded { get; set; }                  // 退回的本金
        public double VoidedGift { get; set; }                // 作废的赠送
    }

    // ==================== 会员卡券（tbl_member_coupons） ====================
    public class MemberCouponDto
    {
        public int Id { get; set; }
        public string Title { get; set; } = string.Empty;
        public double Amount { get; set; }                    // 抵扣金额
        public double MinConsume { get; set; }                // 满减门槛（0=无门槛）
        public string Source { get; set; } = "手动";           // 新人/生日/手动
        public string Status { get; set; } = "待用";           // 待用/已用/已过期
        public string ExpireAt { get; set; } = string.Empty;
        public string CreatedAt { get; set; } = string.Empty;
    }

    public class MemberCouponListDataDto
    {
        public List<MemberCouponDto> Coupons { get; set; } = new();
    }

    public class MemberCouponListResponseDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public MemberCouponListDataDto? Data { get; set; }
    }

    public class CouponRuleDto
    {
        public string Scene { get; set; } = string.Empty;     // 新人/生日
        public string Title { get; set; } = string.Empty;
        public double Amount { get; set; }
        public double MinConsume { get; set; }
        public int ValidDays { get; set; }
    }

    public class CouponRulesDataDto
    {
        public List<CouponRuleDto> Rules { get; set; } = new();
        public RechargePlanDto? TopPlan { get; set; }          // 开卡预览用：最优惠储值档位
    }

    public class CouponRulesResponseDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public CouponRulesDataDto? Data { get; set; }
    }

    public class CouponIssueDataDto
    {
        public int CouponId { get; set; }
        public string Title { get; set; } = string.Empty;
        public double Amount { get; set; }
        public double MinConsume { get; set; }
        public int ValidDays { get; set; }
    }

    public class CouponIssueResponseDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public CouponIssueDataDto? Data { get; set; }
    }

    // 库存
    public class MemberLogDto
    {
        public int Id { get; set; }
        public string Type { get; set; } = string.Empty;
        public string Title { get; set; } = string.Empty;
        public double Amount { get; set; }
        public string PayMethod { get; set; } = string.Empty;
        public int PointsChange { get; set; }
        public string CreatedAt { get; set; } = string.Empty;
    }
    // 统计
    public class ReportDto
    {
        public ReportStatsDto Stats { get; set; } = new();
        public List<HourlyRevenueDto> Hourly { get; set; } = new();
        public PaymentDto Payments { get; set; } = new();
        public List<TopProductDto> TopProducts { get; set; } = new();
    }

    public class ReportStatsDto
    {
        public double Revenue { get; set; }
        public int Orders { get; set; }
        public double AvgPrice { get; set; }
        public double Turnover { get; set; }
        public double? RevPrevWeek { get; set; }   // 今日=上周同期营业额（首页同比用），其余区间=上一等长周期
    }

    public class HourlyRevenueDto
    {
        public string Hour { get; set; } = string.Empty;
        public double Amount { get; set; }
    }

    public class PaymentDto
    {
        public double Scan { get; set; }
        public double Cash { get; set; }
        public double Card { get; set; }
        public double Member { get; set; }
        public double Group { get; set; }
    }

    public class TopProductDto
    {
        public string Name { get; set; } = string.Empty;
        public int Qty { get; set; }
    }
    public class StallDto
    {
        public int Id { get; set; }
        public string Name { get; set; } = string.Empty;
        public string Code { get; set; } = string.Empty;
        public string PrinterNo { get; set; } = string.Empty;
        public string Status { get; set; } = string.Empty;
        public string PrinterStatus { get; set; } = string.Empty;
        public int OfflineMinutes { get; set; }
        public double TodayRevenue { get; set; }
        public int TodayOrders { get; set; }
    }
    // 打印机（统一列表项：数据库设备 + 本机系统打印机合并后的结果）
    public class PrinterDto
    {
        public int Id { get; set; }
        /// <summary>唯一键："db:2" / "pc:TP586L"</summary>
        public string Key { get; set; } = string.Empty;
        /// <summary>来源：db = 数据库登记设备；pc = 本机系统打印机</summary>
        public string Source { get; set; } = string.Empty;
        public string Name { get; set; } = string.Empty;
        public string Type { get; set; } = string.Empty;
        public string Connection { get; set; } = string.Empty;
        public string Address { get; set; } = string.Empty;
        /// <summary>对应的本机系统打印机名（USB 设备）</summary>
        public string LocalName { get; set; } = string.Empty;
        public string PaperSpec { get; set; } = string.Empty;
        public string Extra { get; set; } = string.Empty;
        /// <summary>前台小票机负责的单据（settle/guest/recharge/refund_cancel/storage/shift）；厨打机/标签机为空。</summary>
        public List<string> FrontDocTypes { get; set; } = new();
        /// <summary>在线 / 离线 / 异常 / 未知 / 停用</summary>
        public string Status { get; set; } = string.Empty;
        public string StatusDetail { get; set; } = string.Empty;
        public int OfflineMinutes { get; set; }
        public bool IsDefault { get; set; }
        public int TodayPrints { get; set; }
        public bool Enabled { get; set; } = true;

        public string LastOnlineAt { get; set; } = string.Empty;
        public string LastCheckAt { get; set; } = string.Empty;

        // ---- 以下字段由收银端本机枚举补充 ----
        /// <summary>本机系统打印机名（pc 项 = 名称；db 项 = 合并到的本机设备名）</summary>
        public string PcName { get; set; } = string.Empty;
        /// <summary>本机打印机端口（USB001 / 192.168.1.143）</summary>
        public string PortName { get; set; } = string.Empty;
        /// <summary>本机打印队列中的作业数</summary>
        public int JobCount { get; set; }
        /// <summary>是否虚拟设备（PDF / XPS / Fax / OneNote）</summary>
        public bool IsVirtual { get; set; }
        /// <summary>本机设备是否已被某条数据库记录接管</summary>
        public bool Bound { get; set; }

        /// <summary>门店打印路由：direct=后端直连，cloud=门店 PrintAgent 执行。</summary>
        public string PrintMode { get; set; } = string.Empty;
    }

    // 打印机检测结果
    public class PrinterDetectDto
    {
        public List<PrinterDto> List { get; set; } = new();
        public string CheckedAt { get; set; } = string.Empty;
    }

    // 打印机操作结果（保存/删除/启停/设为默认/测试）
    public class PrinterActionResultDto
    {
        public int Code { get; set; }
        public string Message { get; set; } = string.Empty;
        public PrinterListDataDto? Data { get; set; }
    }

    public class PrinterListDataDto
    {
        public int Id { get; set; }
        public List<PrinterDto> List { get; set; } = new();
    }

    // 打印机新增 / 修改入参
    public class PrinterSaveDto
    {
        public int Id { get; set; }
        public string Name { get; set; } = string.Empty;
        public string Type { get; set; } = "小票机";
        public string Connection { get; set; } = "USB";
        public string Address { get; set; } = string.Empty;
        public string LocalName { get; set; } = string.Empty;
        public string PaperSpec { get; set; } = string.Empty;
        public string Extra { get; set; } = string.Empty;
        public bool IsDefault { get; set; }
        public bool Enabled { get; set; } = true;
        public string OperatorNo { get; set; } = string.Empty;
        /// <summary>关联档口 id 列表（非 null 时服务端按此整体重绑该设备负责的档口）</summary>
        public List<int> StallIds { get; set; } = new();
        /// <summary>
        /// 前台小票机单据白名单；null = 旧页面未提交该字段，服务端编辑时保留原值。
        /// 新页面始终提交数组（空数组 = 全部关闭）。
        /// </summary>
        public List<string>? FrontDocTypes { get; set; }
    }

    public class ProductSoldoutDto
    {
        public int Id { get; set; }
        public string Name { get; set; } = string.Empty;
        public string Category { get; set; } = string.Empty;
        public int Soldout { get; set; }
        public double StockQty { get; set; }
        public DateTime? SoldoutAt { get; set; }
        public double Price { get; set; }
        public int Sales { get; set; }
        public DateTime CreatedAt { get; set; }
        public DateTime UpdatedAt { get; set; }
    }
    public class ToggleSoldoutDto
    {
        public int Id { get; set; }
        public bool Soldout { get; set; }
    }

    // 外卖
    public class TakeoutOrderDto
    {
        public int Id { get; set; }
        public string Platform { get; set; } = string.Empty;
        public string OrderNo { get; set; } = string.Empty;
        public string CustomerName { get; set; } = string.Empty;
        public string CustomerGender { get; set; } = string.Empty;
        public string ItemsText { get; set; } = string.Empty;
        public double TotalAmount { get; set; }
        public string Status { get; set; } = string.Empty;
        public string StatusDetail { get; set; } = string.Empty;
        public string CreatedAt { get; set; } = string.Empty;
        public string AcceptedAt { get; set; } = string.Empty;
    }
    //订金
    public class DepositDto
    {
        public int Id { get; set; }
        public string OrderNo { get; set; } = string.Empty;
        public string CustomerName { get; set; } = string.Empty;
        public string EventType { get; set; } = string.Empty;
        public string Phone { get; set; } = string.Empty;
        public string ReserveTime { get; set; } = string.Empty;
        public int TableCount { get; set; }
        public int PeopleCount { get; set; }
        public double Amount { get; set; }
        public string PayMethod { get; set; } = string.Empty;
        public string Status { get; set; } = string.Empty;
    }
    // 叫号取餐
    public class CallQueueDataDto
    {
        public CallingDto? Calling { get; set; }
        public List<CallItemDto> Queue { get; set; } = new();
        public List<RecentCallDto> Recent { get; set; } = new();
    }

    public class CallingDto
    {
        public int Id { get; set; }
        public string CallNo { get; set; } = string.Empty;
        public string OrderType { get; set; } = string.Empty;
        public string TableNo { get; set; } = string.Empty;
        public string ReadyTime { get; set; } = string.Empty;
        public int CallCount { get; set; }
    }

    public class CallItemDto
    {
        public int Id { get; set; }
        public string CallNo { get; set; } = string.Empty;
        public string OrderType { get; set; } = string.Empty;
        public string TableNo { get; set; } = string.Empty;
        public string Status { get; set; } = string.Empty;
    }

    public class RecentCallDto
    {
        public int Id { get; set; }
        public string CallNo { get; set; } = string.Empty;
        public string OrderType { get; set; } = string.Empty;
        public string TableNo { get; set; } = string.Empty;
        public string PickedTime { get; set; } = string.Empty;
        public string WaitText { get; set; } = string.Empty;
    }
    // 挂账
    public class CreditDto
    {
        public int Id { get; set; }
        public string OrderNo { get; set; } = string.Empty;
        public string CustomerName { get; set; } = string.Empty;
        public string ContactName { get; set; } = string.Empty;
        public string ContactPhone { get; set; } = string.Empty;
        public double Amount { get; set; }
        public double PaidAmount { get; set; }
        public string CreditTime { get; set; } = string.Empty;
        public string DueDate { get; set; } = string.Empty;
        public string Status { get; set; } = string.Empty;
        public bool IsOverdue { get; set; }
        public int OverdueDays { get; set; }
    }
    // 存取
    public class StorageDto
    {
        public int Id { get; set; }
        public string VoucherNo { get; set; } = string.Empty;
        public string MemberName { get; set; } = string.Empty;
        public string MemberPhone { get; set; } = string.Empty;
        public string MemberLevel { get; set; } = string.Empty;
        public string ProductName { get; set; } = string.Empty;
        public string Spec { get; set; } = string.Empty;
        public int Quantity { get; set; }
        public string Unit { get; set; } = string.Empty;
        public string Location { get; set; } = string.Empty;
        public string Remark { get; set; } = string.Empty;
        public string Status { get; set; } = string.Empty;
        public string StoredAt { get; set; } = string.Empty;
        public string PickedAt { get; set; } = string.Empty;
    }

    public class StorageSaveDto
    {
        public string ProductName { get; set; } = string.Empty;
        public string ProductSpec { get; set; } = string.Empty;
        public int Quantity { get; set; }
        public string Location { get; set; } = string.Empty;
        public string Remark { get; set; } = string.Empty;
    }
    // 团购券核销
    public class CouponDataDto
    {
        public CouponDetailDto? Coupon { get; set; }
        public List<CouponRecordDto> Records { get; set; } = new();
    }

    public class CouponDetailDto
    {
        public int Id { get; set; }
        public string Platform { get; set; } = string.Empty;
        public string CouponName { get; set; } = string.Empty;
        public string CouponCode { get; set; } = string.Empty;
        public double DeductAmount { get; set; }
        public string ValidRange { get; set; } = string.Empty;
        public string ApplyStore { get; set; } = string.Empty;
        public double PlatformSubsidy { get; set; }
        public bool Used { get; set; }
    }

    public class CouponRecordDto
    {
        public int Id { get; set; }
        public string Platform { get; set; } = string.Empty;
        public string CouponName { get; set; } = string.Empty;
        public double DeductAmount { get; set; }
        public string Cashier { get; set; } = string.Empty;
        public string VerifiedAt { get; set; } = string.Empty;
    }
    // 云店管理
    public class CloudShopDataDto
    {
        public CloudShopDto? Shop { get; set; }
        public List<OnlineOrderDto> Orders { get; set; } = new();
    }

    public class CloudShopDto
    {
        public string ShopName { get; set; } = string.Empty;
        public string OnlineUrl { get; set; } = string.Empty;
        public string Status { get; set; } = string.Empty;
        public int TodayOrders { get; set; }
        public int TodayVisits { get; set; }
        public int OnSaleCount { get; set; }
        public int PendingCount { get; set; }
    }

    public class OnlineOrderDto
    {
        public int Id { get; set; }
        public string OrderNo { get; set; } = string.Empty;
        public string Source { get; set; } = string.Empty;
        public string CustomerName { get; set; } = string.Empty;
        public string ItemsText { get; set; } = string.Empty;
        public double TotalAmount { get; set; }
        public string Status { get; set; } = string.Empty;
        public string CreatedAt { get; set; } = string.Empty;
    }
    // 登录
    public class LoginResultDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public string Name { get; set; } = string.Empty;
        public string Role { get; set; } = string.Empty;
        public string EmployeeNo { get; set; } = string.Empty;
        // 登录会话令牌（后端签发 7 天有效；ApiClient 自动随每个请求以 Bearer 头携带，
        // 用于后端 L2 高危接口（退款/员工/配置等）的鉴权）
        public string Token { get; set; } = string.Empty;
        public bool MustChangePassword { get; set; }
        /// <summary>是否已设置退菜/撤单密码（布尔值，不含哈希）；撤单弹窗用于提前提示</summary>
        public bool HasReturnPwd { get; set; }
    }
    // 系统设置
    public class SettingsDataDto
    {
        public ShopInfoDto? Shop { get; set; }
        public CashierSettingsDto? Cashier { get; set; }
        public List<PaymentMethodDto> Payments { get; set; } = new();
        public List<PrinterDto> Printers { get; set; } = new();
        public ReceiptTemplateDto? Receipt { get; set; }
        public List<StallDto> Stalls { get; set; } = new();
        public List<CategoryDto> Categories { get; set; } = new();
        public List<StaffDto> Staff { get; set; } = new();
    }

    public class SettingsSaveDto
    {
        public string Section { get; set; } = string.Empty;
        public Dictionary<string, object> Values { get; set; } = new();
    }

    // 以下是各模块的子 DTO
    public class ShopInfoDto
    {
        public string ShopName { get; set; } = string.Empty;
        public string ShopCode { get; set; } = string.Empty;
        public string BusinessType { get; set; } = string.Empty;
        public string Phone { get; set; } = string.Empty;
        public string BusinessHours { get; set; } = string.Empty;
        public string Address { get; set; } = string.Empty;
        public string InvoiceTitle { get; set; } = string.Empty;
        public string WifiName { get; set; } = string.Empty;
        public string WifiPassword { get; set; } = string.Empty;
    }

    public class CashierSettingsDto
    {
        public bool AutoEnter { get; set; }
        public bool AutoCashbox { get; set; }
        public int ReceiptCount { get; set; }
        public string RoundMode { get; set; } = "jiao";
        public int MaxDiscount { get; set; }
        public string CallPrefix { get; set; } = "A-";
        public bool AllowNegative { get; set; }
        public bool ForceCashCheck { get; set; }
    }

    public class PaymentMethodDto
    {
        public int Id { get; set; }
        public string Name { get; set; } = string.Empty;
        public string Desc { get; set; } = string.Empty;
        public string Type { get; set; } = string.Empty;
        public bool CountInCash { get; set; }
        public bool OpenToCustomer { get; set; }
        public bool IsCustom { get; set; }
        public bool Enabled { get; set; }
        public int SortOrder { get; set; }
    }

    public class ReceiptTemplateDto
    {
        public string ShopName { get; set; } = string.Empty;
        public string PhoneAddress { get; set; } = string.Empty;
        public bool ShowShopName { get; set; } = true;
        public bool ShowPhoneAddress { get; set; } = true;
        public bool ShowTableInfo { get; set; } = true;
        public bool ShowItems { get; set; } = true;
        public bool ShowDiscount { get; set; } = true;
        public bool ShowMember { get; set; } = true;
        public bool ShowPayment { get; set; } = true;
        public bool ShowCashier { get; set; } = true;
        public bool ShowInvoiceQr { get; set; } = true;
        public bool ShowFollowQr { get; set; } = true;
    }

    public class CategoryDto
    {
        public int Id { get; set; }
        public string Name { get; set; } = string.Empty;
        public int ProductCount { get; set; }
        public List<int> StallIds { get; set; } = new();
    }

    public class StaffDto
    {
        public int Id { get; set; }
        public string Name { get; set; } = string.Empty;
        public string EmployeeNo { get; set; } = string.Empty;
        public string Phone { get; set; } = string.Empty;
        public string Role { get; set; } = string.Empty;
        public int Parttime { get; set; }
        public string Status { get; set; } = string.Empty;
        public string LastLogin { get; set; } = string.Empty;
        public string Permissions { get; set; } = string.Empty;
    }

    // 新建员工结果
    public class StaffCreateResultDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public string EmployeeNo { get; set; } = string.Empty;
        public string InitPwd { get; set; } = string.Empty;
    }

    // 角色管理
    public class RoleDto
    {
        public int Id { get; set; }
        public string Name { get; set; } = string.Empty;
        public int IsSystem { get; set; }
        public string Permissions { get; set; } = string.Empty;
        public string Remark { get; set; } = string.Empty;
        public int StaffCount { get; set; }
    }

    // 权限清单项
    public class PermItemDto
    {
        public string PermKey { get; set; } = string.Empty;
        public string Name { get; set; } = string.Empty;
        public string GroupLabel { get; set; } = string.Empty;
        public string Description { get; set; } = string.Empty;
        public int IsSensitive { get; set; }
    }

    public class RoleDataDto
    {
        public List<RoleDto> Roles { get; set; } = new();
        public List<PermItemDto> Perms { get; set; } = new();
    }

    // 操作日志
    public class OpLogDto
    {
        public string Time { get; set; } = string.Empty;
        public string Operator { get; set; } = string.Empty;
        public string Op { get; set; } = string.Empty;
        public string Target { get; set; } = string.Empty;
        public string Detail { get; set; } = string.Empty;
        public string Level { get; set; } = string.Empty;
        public string Device { get; set; } = string.Empty;
    }

    public class OpLogPageDto
    {
        public int Total { get; set; }
        public int Page { get; set; }
        public int PageSize { get; set; }
        public List<OpLogDto> List { get; set; } = new();
        public string Notice { get; set; } = string.Empty;   // 无权限时的提示
    }

    // ===================== 小票打印（结账清单） =====================

    public class ReceiptItemDto
    {
        public string Name { get; set; } = string.Empty;
        /// <summary>规格（不含加料与做法），如「大份·微辣」</summary>
        public string Spec { get; set; } = string.Empty;
        /// <summary>SKU 组合名（按 SKU 定价的菜品，如「大份·少冰」）</summary>
        public string SkuName { get; set; } = string.Empty;
        /// <summary>加料明细，如「加蛋·加肠」</summary>
        public string Addon { get; set; } = string.Empty;
        /// <summary>做法/口味备注，如「不要香菜·少油」</summary>
        public string Taste { get; set; } = string.Empty;
        /// <summary>顾客菜品备注（item_note，独立于规格/做法）</summary>
        public string Note { get; set; } = string.Empty;
        public double Price { get; set; }
        public double Qty { get; set; }
        /// <summary>行金额 = round(price × qty, 2)（契约 §6.3 items[].amount；旧本地调用方不填，默认 0）</summary>
        public double Amount { get; set; }
    }

    /// <summary>票面信息行（契约 §6.3 meta[]；禁止裸 JsonElement 透传到渲染层，R-8.7）</summary>
    public class ReceiptMetaDto
    {
        public string Label { get; set; } = string.Empty;
        public string Value { get; set; } = string.Empty;
    }

    /// <summary>票面合计行（契约 §6.3 summary[]；后厨类为空数组）</summary>
    public class ReceiptSummaryDto
    {
        public string Label { get; set; } = string.Empty;
        public string Value { get; set; } = string.Empty;
    }

    public class ReceiptPaymentDto
    {
        public string Method { get; set; } = string.Empty;
        public double Amount { get; set; }
        public double BalanceUsed { get; set; }
        public double ChangeAmount { get; set; }
        public string PayerName { get; set; } = string.Empty;
    }

    /// <summary>结账小票的全部内容（由前端结账页组装，宿主只负责排版打印）</summary>
    public class ReceiptDto
    {
        /// <summary>载荷结构版本（契约 §6.3 schemaVersion；须与任务列 payload_version 一致。旧本地调用方不填=0）</summary>
        public int SchemaVersion { get; set; }
        /// <summary>目标打印机纸宽（58/80mm）；由服务端按 tbl_printers.paper_spec 下发，旧载荷按 80mm。</summary>
        public int PaperWidth { get; set; }
        /// <summary>副标题（契约 §6.3 subtitle，可选）</summary>
        public string Subtitle { get; set; } = string.Empty;
        /// <summary>单据类型："settle" 结账单 / "prebill" 预结单 / "guest" 客单 / "recharge" 充值单 / "cancel"/"refund" 撤单退单</summary>
        public string DocType { get; set; } = string.Empty;
        public string ShopName { get; set; } = string.Empty;
        public string Title { get; set; } = "结账单";
        public string Address { get; set; } = string.Empty;
        public string Phone { get; set; } = string.Empty;
        /// <summary>来源（堂食/扫码点餐/点餐宝…，V2 模板 source 字段）</summary>
        public string Source { get; set; } = string.Empty;
        /// <summary>订单时间（V2 模板 orderTime 字段）</summary>
        public string OrderTime { get; set; } = string.Empty;
        /// <summary>联系电话（V2 模板 contact 字段；留空时沿用 Phone）</summary>
        public string Contact { get; set; } = string.Empty;

        public string OrderNo { get; set; } = string.Empty;
        public string PickupNo { get; set; } = string.Empty;
        public string TableNo { get; set; } = string.Empty;
        public string Area { get; set; } = string.Empty;
        public int People { get; set; }
        public string Waiter { get; set; } = string.Empty;
        public string Operator { get; set; } = string.Empty;
        public string OpenTime { get; set; } = string.Empty;
        public string Remark { get; set; } = string.Empty;

        public List<ReceiptItemDto> Items { get; set; } = new();
        public List<ReceiptPaymentDto> Payments { get; set; } = new();
        /// <summary>票面信息行（契约 receipt_json meta[]：时间/操作员 等，有值才渲染）</summary>
        public List<ReceiptMetaDto> Meta { get; set; } = new();
        /// <summary>票面合计行（契约 receipt_json summary[]：后厨类为空）</summary>
        public List<ReceiptSummaryDto> Summary { get; set; } = new();
        /// <summary>页脚（契约 §6.3 footer，可选）</summary>
        public string Footer { get; set; } = string.Empty;
        /// <summary>服务端票面生成时间（契约 §6.3 printedAt）</summary>
        public string PrintedAt { get; set; } = string.Empty;

        public double TotalAmount { get; set; }
        public double Received { get; set; }
        public double BalanceUsed { get; set; }
        public double Change { get; set; }
        public double Remain { get; set; }
        public string PayMethod { get; set; } = string.Empty;

        public string MemberName { get; set; } = string.Empty;
        public string MemberPhone { get; set; } = string.Empty;
        /// <summary>会员卡号（V2 模板 memberCardNo；隐私开关由 Layout 控制）</summary>
        public string MemberCardNo { get; set; } = string.Empty;
        /// <summary>卡面号（V2 模板 memberFaceNo）</summary>
        public string MemberFaceNo { get; set; } = string.Empty;
        /// <summary>账户余额（V2 模板 balance）</summary>
        public double Balance { get; set; }
        /// <summary>账户积分（V2 模板 points）</summary>
        public string Points { get; set; } = string.Empty;
        /// <summary>获得积分（V2 模板 earnPoints）</summary>
        public string EarnPoints { get; set; } = string.Empty;
        /// <summary>优惠金额（V2 模板 discount；不填时按活动+会员折扣汇总）</summary>
        public double Discount { get; set; }

        /// <summary>退款合计（V2 撤单/退单模板 refundTotal）</summary>
        public double RefundTotal { get; set; }
        /// <summary>退款方式（V2 模板 refundMethod）</summary>
        public string RefundMethod { get; set; } = string.Empty;

        /// <summary>充值本金（V2 充值单 rechargeAmount）</summary>
        public double RechargeAmount { get; set; }
        /// <summary>赠送金额（V2 充值单 giftAmount）</summary>
        public double GiftAmount { get; set; }
        /// <summary>赠送积分（V2 充值单 giftPoints）</summary>
        public string GiftPoints { get; set; } = string.Empty;
        /// <summary>到账金额（V2 充值单 creditedAmount）</summary>
        public double CreditedAmount { get; set; }

        /// <summary>V2 生效版式（无自定义模板时为 null，走旧固定版式）</summary>
        public TicketLayoutDto? Layout { get; set; }
        /// <summary>V2 已脱敏展示上下文（服务端打印事件下发；local 由本机按 ReceiptDto 组装）</summary>
        public ReceiptContextDto? Context { get; set; }
        /// <summary>
        /// 离线统一隐私模式（2026-11-18）：模板接口不可用时，无论缓存内容如何，
        /// 强制隐藏全部会员敏感字段（姓名/手机号/卡号/卡面号/联系电话）。
        /// 不接受页面载荷设置，只由宿主在布局查询失败时置位。
        /// </summary>
        [JsonIgnore]
        public bool OfflinePrivacy { get; set; }

        public double ServiceFee { get; set; }                 // 服务费
        public string ServiceMode { get; set; } = string.Empty; // 比例/人头/固定（小票标签用）
        public double ServiceRate { get; set; }                 // 费率%或人头单价
        public double TaxAmount { get; set; }                   // 其中税额（价内拆分）
        public string PromoName { get; set; } = string.Empty;   // 生效的优惠活动名
        public double PromoAmount { get; set; }                 // 活动让利额
        public string MemberLevel { get; set; } = string.Empty; // 会员等级（小票折扣行标签）
        public double MemberDiscount { get; set; }              // 会员折扣让利额
        public string CouponName { get; set; } = string.Empty;  // 会员券名（小票券抵扣行标签）
        public double CouponDiscount { get; set; }              // 券抵扣额

        public bool Settled { get; set; }
    }

    // ===================== 小票模板 V2（layoutVersion=2）=====================

    /// <summary>单个字段版式（与 TicketTemplateRegistry 字段键一致）</summary>
    public class TicketFieldLayoutDto
    {
        public string K { get; set; } = string.Empty;
        public int On { get; set; }
        public string FontSize { get; set; } = "normal";
        public string Align { get; set; } = "left";
        public int Privacy { get; set; }
        public string Text { get; set; } = string.Empty;
        public int Order { get; set; }
    }

    /// <summary>顶部图片版式；DataUrl 只由服务端下发，不落库</summary>
    public class TicketImageLayoutDto
    {
        public string Path { get; set; } = string.Empty;
        public int On { get; set; }
        public string DataUrl { get; set; } = string.Empty;
    }

    /// <summary>V2 字段版式（layoutVersion 必须为 2）</summary>
    public class TicketLayoutDto
    {
        public int LayoutVersion { get; set; }
        public string Type { get; set; } = string.Empty;
        public TicketImageLayoutDto? Image { get; set; }
        public List<TicketFieldLayoutDto> Fields { get; set; } = new();
    }

    /// <summary>上下文菜品（价格/金额为已格式化的展示字符串）</summary>
    public class ReceiptContextItemDto
    {
        public string Name { get; set; } = string.Empty;
        public string Spec { get; set; } = string.Empty;
        public string Unit { get; set; } = string.Empty;
        public int Qty { get; set; }
        public string Price { get; set; } = string.Empty;
        public string Amount { get; set; } = string.Empty;
        public string Note { get; set; } = string.Empty;
        public string Addon { get; set; } = string.Empty;
        public string Taste { get; set; } = string.Empty;
        public string SkuName { get; set; } = string.Empty;
        public List<ReceiptContextItemDto> ComboItems { get; set; } = new();
    }

    /// <summary>
    /// 统一票据上下文（字段键与 TicketTemplateRegistry 完全一致）。
    /// 服务端打印事件下发的是已脱敏值；local 打印由 ReceiptDto 组装，
    /// 敏感字段在 ReceiptPrinter 按 Layout.privacy 脱敏（与服务端规则一致）。
    /// </summary>
    public class ReceiptContextDto
    {
        public string Type { get; set; } = string.Empty;
        public string DocType { get; set; } = string.Empty;
        public string ShopName { get; set; } = string.Empty;
        public string Subtitle { get; set; } = string.Empty;
        public string PickupNo { get; set; } = string.Empty;
        public string TableNo { get; set; } = string.Empty;
        public int People { get; set; }
        public string Source { get; set; } = string.Empty;
        public string OrderNo { get; set; } = string.Empty;
        public string OrderTime { get; set; } = string.Empty;
        public string MemberCardNo { get; set; } = string.Empty;
        public string MemberFaceNo { get; set; } = string.Empty;
        public string MemberName { get; set; } = string.Empty;
        public string MemberLevel { get; set; } = string.Empty;
        public string MemberPhone { get; set; } = string.Empty;
        public string Balance { get; set; } = string.Empty;
        public string Points { get; set; } = string.Empty;
        public string Receiver { get; set; } = string.Empty;
        public string ReceiverPhone { get; set; } = string.Empty;
        public string DeliveryAddress { get; set; } = string.Empty;
        public string DeliveryTime { get; set; } = string.Empty;
        public List<ReceiptContextItemDto> Items { get; set; } = new();
        public string Total { get; set; } = string.Empty;
        public string Discount { get; set; } = string.Empty;
        public string CouponDiscount { get; set; } = string.Empty;
        public string EarnPoints { get; set; } = string.Empty;
        public string AmountDue { get; set; } = string.Empty;
        public string Payment { get; set; } = string.Empty;
        public string RefundTotal { get; set; } = string.Empty;
        public string RefundMethod { get; set; } = string.Empty;
        public string RechargeAmount { get; set; } = string.Empty;
        public string GiftAmount { get; set; } = string.Empty;
        public string GiftPoints { get; set; } = string.Empty;
        public string CreditedAmount { get; set; } = string.Empty;
        public string Remark { get; set; } = string.Empty;
        public string OperatedAt { get; set; } = string.Empty;
        public string Operator { get; set; } = string.Empty;
        public string Waiter { get; set; } = string.Empty;
        public string Contact { get; set; } = string.Empty;
        public string Address { get; set; } = string.Empty;
        public string Footer { get; set; } = string.Empty;
        public string Image { get; set; } = string.Empty;
        /// <summary>服务端已完成脱敏的字段键（禁止二次掩码）</summary>
        public List<string> Masked { get; set; } = new();
    }

    /// <summary>生效版式查询响应（tpl-layout）</summary>
    public class TicketLayoutResponseDto
    {
        public bool Success { get; set; }
        /// <summary>服务端业务码（bossOk=200 / bossFail=400；成功响应不一定带 success）</summary>
        public int Code { get; set; }
        public string Message { get; set; } = string.Empty;
        public string ErrorCode { get; set; } = string.Empty;
        public TicketLayoutDataDto? Data { get; set; }
    }

    public class TicketLayoutDataDto
    {
        public bool HasTemplate { get; set; }
        public string TicketType { get; set; } = string.Empty;
        public string DocTitle { get; set; } = string.Empty;
        public TicketLayoutDto? Layout { get; set; }
        public string ImageDataUrl { get; set; } = string.Empty;
    }

    // ==================== 服务费配置（tbl_service_fee_config） ====================
    public class ServiceFeeConfigDto
    {
        public string Mode { get; set; } = "不收";             // 不收|比例|人头|固定
        public double RatePercent { get; set; } = 10;          // 比例模式费率%
        public double PerPerson { get; set; }                  // 人头模式每人金额
        public double FixedAmount { get; set; }                // 固定模式整单金额
        public double MinConsume { get; set; }                 // 菜品小计门槛，0=不限
        public bool AutoEnabled { get; set; } = true;          // 结账时自动加收
    }

    public class ServiceFeeConfigResponseDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public ServiceFeeConfigDto? Data { get; set; }
    }

    public class ActionResultResponseDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
    }

    // ==================== 商品管理（tbl_products 真实菜品库） ====================

    // 商品行（状态由后端推导：在售/临时价/即将售罄/已沽清/已停售）
    public class ProductRowDto
    {
        public int Id { get; set; }
        public string Code { get; set; } = string.Empty;
        public string Name { get; set; } = string.Empty;
        public string Image { get; set; } = string.Empty;
        public string Category { get; set; } = string.Empty;
        public bool Soldout { get; set; }
        public string Tag { get; set; } = string.Empty;
        public string Spec { get; set; } = string.Empty;
        public string Unit { get; set; } = "份";
        public double StockQty { get; set; }
        public double Price { get; set; }
        public double? OrigPrice { get; set; }
        public double? MemberPrice { get; set; }
        public double TaxRate { get; set; }
        public string TaxName { get; set; } = string.Empty;
        public string TaxType { get; set; } = "价内含税";
        public bool MemberDiscount { get; set; } = true;
        public bool PromoDiscount { get; set; } = true;
        public int Sales { get; set; }
        // 规格/加料组关系（按 ID；收银端菜品抽屉勾选后回传）
        public List<int> SpecGroupIds { get; set; } = new();
        public List<int> AddonGroupIds { get; set; } = new();
        public string Status { get; set; } = string.Empty;
    }

    // ==================== 规格组 / 加料组（收银端） ====================
    public class ProductGroupOptionDto
    {
        public int Id { get; set; }
        public string Name { get; set; } = string.Empty;
        public bool Multi { get; set; }
        public bool Required { get; set; }
    }

    public class ProductGroupOptionsDto
    {
        public List<ProductGroupOptionDto> SpecGroups { get; set; } = new();
        public List<ProductGroupOptionDto> AddonGroups { get; set; } = new();
    }

    public class ProductGroupOptionsResponseDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public ProductGroupOptionsDto? Data { get; set; }
    }

    public class ProductGroupSaveResultDto
    {
        public int Id { get; set; }
        public string Name { get; set; } = string.Empty;
        public string Kind { get; set; } = string.Empty;
    }

    public class ProductGroupSaveResponseDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public ProductGroupSaveResultDto? Data { get; set; }
    }

    // 菜品图片上传结果
    public class ProductImageResultDto
    {
        public bool Success { get; set; }
        public string Url { get; set; } = string.Empty;
        public string Message { get; set; } = string.Empty;
    }

    public class ProductCategoryDto
    {
        public string Name { get; set; } = string.Empty;
        public int Count { get; set; }
    }

    public class ProductStatsDto
    {
        public int OnSale { get; set; }
        public int OffSale { get; set; }
        public int TempPrice { get; set; }
    }

    public class ProductPageDataDto
    {
        public List<ProductRowDto> List { get; set; } = new();
        public int Total { get; set; }
        public int Page { get; set; }
        public int PageSize { get; set; }
        public ProductStatsDto Stats { get; set; } = new();
        public List<ProductCategoryDto> Categories { get; set; } = new();
    }

    public class ProductPageResponseDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public ProductPageDataDto? Data { get; set; }
    }

    // 通用结果（带可选 updated 计数）
    public class ProductActionResultDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public int Updated { get; set; }
    }

    // ==================== 套餐设置 ====================
    public class ComboActionResultDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public ComboSaveIdDto? Data { get; set; }
    }
    public class ComboSaveIdDto
    {
        public int Id { get; set; }
    }

    // 套餐列表项
    public class ComboRowDto
    {
        public int Id { get; set; }
        public string Name { get; set; } = string.Empty;
        public double Price { get; set; }
        public string TimeType { get; set; } = "全天";
        public string TimeDesc { get; set; } = string.Empty;
        public string Status { get; set; } = "在用";
        public int GroupCount { get; set; }
        public int ItemCount { get; set; }
        public double OrigTotal { get; set; }
    }

    // 在售菜品（选菜弹窗数据源）
    public class ComboProductDto
    {
        public int Id { get; set; }
        public string Name { get; set; } = string.Empty;
        public string Category { get; set; } = string.Empty;
        public double Price { get; set; }
    }

    public class ComboListDataDto
    {
        public List<ComboRowDto> List { get; set; } = new();
        public int Total { get; set; }
        public int ActiveCount { get; set; }
        public List<ComboProductDto> Products { get; set; } = new();
    }
    public class ComboListResponseDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public ComboListDataDto? Data { get; set; }
    }

    // 套餐详情
    public class ComboItemDto
    {
        public int Id { get; set; }
        public int ProductId { get; set; }
        public string Name { get; set; } = string.Empty;
        public double Price { get; set; }
        public double ExtraPrice { get; set; }
    }
    public class ComboGroupDto
    {
        public int Id { get; set; }
        public string Name { get; set; } = string.Empty;
        public int PickCount { get; set; }
        public bool Required { get; set; }
        public int ItemCount { get; set; }
        public List<ComboItemDto> Items { get; set; } = new();
    }
    public class ComboInfoDto
    {
        public int Id { get; set; }
        public string Name { get; set; } = string.Empty;
        public double Price { get; set; }
        public string TimeType { get; set; } = "全天";
        public string TimeDesc { get; set; } = string.Empty;
        public string Status { get; set; } = "在用";
    }
    public class ComboDetailDataDto
    {
        public ComboInfoDto Combo { get; set; } = new();
        public List<ComboGroupDto> Groups { get; set; } = new();
        public double OrigTotal { get; set; }
    }
    public class ComboDetailResponseDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public ComboDetailDataDto? Data { get; set; }
    }

    // ==================== 优惠活动 ====================
    public class PromoActionResultDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public ComboSaveIdDto? Data { get; set; }    // 复用 {id}
    }

    // 活动列表项（rule 为前端解析的规则对象）
    public class PromoRowDto
    {
        public int Id { get; set; }
        public string Name { get; set; } = string.Empty;
        public string Ptype { get; set; } = string.Empty;
        public System.Text.Json.JsonElement Rule { get; set; }
        public string DateStart { get; set; } = string.Empty;
        public string DateEnd { get; set; } = string.Empty;
        public string TimeStart { get; set; } = string.Empty;
        public string TimeEnd { get; set; } = string.Empty;
        public string WeekDays { get; set; } = string.Empty;
        public string Scope { get; set; } = string.Empty;
        public string ScopeType { get; set; } = "全店";      // 全店 / 分类 / 菜品
        public List<System.Text.Json.JsonElement> ScopeValues { get; set; } = new();
        public string ScopeDesc { get; set; } = string.Empty;
        public bool MemberOnly { get; set; }
        public bool NoMemberStack { get; set; }
        public bool Enabled { get; set; }
        public int UsedCount { get; set; }
        public int UsedMonth { get; set; }
        public double BenefitTotal { get; set; }
        public double BenefitMonth { get; set; }
        public string State { get; set; } = string.Empty;   // 进行中/待开始/已结束/已停用
    }

    public class PromoListDataDto
    {
        public List<PromoRowDto> Items { get; set; } = new();
        public Dictionary<string, int> Stats { get; set; } = new();
        public Dictionary<string, int> TypeCounts { get; set; } = new();
        public double MonthBenefit { get; set; }
        public List<string> Categories { get; set; } = new();          // 适用范围选择器素材
        public List<PromoProductDto> Products { get; set; } = new();
    }

    public class PromoProductDto
    {
        public int Id { get; set; }
        public string Name { get; set; } = string.Empty;
        public string Category { get; set; } = string.Empty;
        public double Price { get; set; }
    }

    public class PromoListResponseDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public PromoListDataDto? Data { get; set; }
    }

    // ============ 收银端活动匹配（结账页） ============
    public class PromoMatchItemDto
    {
        public int Id { get; set; }
        public string Name { get; set; } = string.Empty;
        public string Ptype { get; set; } = string.Empty;
        public double Amount { get; set; }          // 让利额
        public string Condition { get; set; } = string.Empty;
        public string ScopeDesc { get; set; } = string.Empty;
        public double PartAmount { get; set; }      // 适用的菜品金额
        public bool NoStack { get; set; }
    }

    public class PromoSkipItemDto
    {
        public int Id { get; set; }
        public string Name { get; set; } = string.Empty;
        public string Reason { get; set; } = string.Empty;
    }

    /// <summary>买赠应赠清单（点餐页据此自动加赠品行）</summary>
    public class PromoGiftDto
    {
        public int PromoId { get; set; }
        public string PromoName { get; set; } = string.Empty;
        public string RuleText { get; set; } = string.Empty;
        public int ProductId { get; set; }
        public string ProductName { get; set; } = string.Empty;
        public int PaidQty { get; set; }            // 本单该菜品已付费件数
        public int GiftQty { get; set; }            // 应赠份数
        public string ScopeDesc { get; set; } = string.Empty;
    }

    /// <summary>不减免本单金额的活动提示（储值赠送 / 买赠）</summary>
    public class PromoHintDto
    {
        public int Id { get; set; }
        public string Name { get; set; } = string.Empty;
        public string Ptype { get; set; } = string.Empty;
        public string RuleText { get; set; } = string.Empty;
        public string ScopeDesc { get; set; } = string.Empty;
        public string Tip { get; set; } = string.Empty;
    }

    public class PromoMatchDataDto
    {
        public double Subtotal { get; set; }
        public List<PromoMatchItemDto> Matched { get; set; } = new();
        public PromoMatchItemDto? Best { get; set; }
        public List<PromoSkipItemDto> Skipped { get; set; } = new();
        public List<PromoGiftDto> Gifts { get; set; } = new();
        public List<PromoHintDto> Hints { get; set; } = new();
        public string CheckedAt { get; set; } = string.Empty;
    }

    public class PromoMatchResponseDto
    {
        public bool Success { get; set; }
        public string Message { get; set; } = string.Empty;
        public PromoMatchDataDto? Data { get; set; }
    }
}//
