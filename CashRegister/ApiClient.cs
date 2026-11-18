using System;
using System.Collections.Generic;
using System.Net.Http;
using System.Net.Http.Json;
using System.Text;
using System.Text.Json;
using System.Threading;
using System.Threading.Tasks;

namespace CashRegister
{
    public class ApiClient
    {
        private readonly HttpClient _httpClient;

        public ApiClient(string baseUrl)
        {
            _httpClient = new HttpClient { BaseAddress = new Uri(baseUrl) };
            // 每个请求都带上本机机器码，后端据此确定当前绑定的店铺（数据隔离依据）
            _httpClient.DefaultRequestHeaders.Add("X-Machine-Code", MachineCode.Get());
            _httpClient.DefaultRequestHeaders.Add("X-Locale", L.Locale);
        }

        /// <summary>
        /// 后端基址（不含结尾斜杠），如 "http://192.168.1.100:8081"。
        /// 页面侧拼图片等静态资源地址要用它：后端统一存相对路径
        /// （uploads/products/...），必须由各端补上自己的后端基址才能打开。
        /// </summary>
        public string BaseUrl
        {
            get
            {
                var u = _httpClient.BaseAddress;
                return u == null ? "" : u.ToString().TrimEnd('/');
            }
        }

        /// <summary>切换后续请求使用的界面语言，供业务翻译与服务端提示保持一致。</summary>
        public void SetLocale(string locale)
        {
            _httpClient.DefaultRequestHeaders.Remove("X-Locale");
            _httpClient.DefaultRequestHeaders.Add("X-Locale",
                string.IsNullOrWhiteSpace(locale) ? "en-US" : locale);
        }

        internal string LocaleHeader
            => _httpClient.DefaultRequestHeaders.TryGetValues("X-Locale", out var values)
                ? string.Join(",", values)
                : "";

        private static readonly JsonSerializerOptions WebJson =
            new JsonSerializerOptions(JsonSerializerDefaults.Web);

        /// <summary>
        /// POST JSON 并反序列化为 DTO。
        ///
        /// 业务失败时后端可能返回 `"data": []`（PHP 的 `?? []`），而 DTO 的 Data
        /// 是对象或 null。System.Text.Json 无法把 [] 绑定到对象，会抛 JsonException，
        /// 上层只能显示“网络异常，请检查收银服务”，把真正的业务原因（订单不存在/
        /// 未授权/缺少参数等）吞掉。这里先按原样反序列化；仅当因 data 类型不匹配
        /// 而失败时，把 data 置为 null 再试一次，让 Success/Message 正常回传。
        /// </summary>
        private async Task<T?> PostTypedAsync<T>(string route, object? payload) where T : class
            => await PostTypedAsync<T>(route, payload, CancellationToken.None);

        private async Task<T?> PostTypedAsync<T>(string route, object? payload, CancellationToken token)
            where T : class
        {
            var response = await _httpClient.PostAsJsonAsync(route, payload ?? new { }, token);
            string raw = await response.Content.ReadAsStringAsync();
            if (string.IsNullOrWhiteSpace(raw))
                throw new JsonException("服务端返回空响应");

            try
            {
                return JsonSerializer.Deserialize<T>(raw, WebJson);
            }
            catch (JsonException original)
            {
                string? sanitized = null;
                try { sanitized = NullOutNonObjectData(raw); }
                catch (JsonException) { /* 非 JSON（如 502/404 HTML） */ }
                if (sanitized == null)
                {
                    // 保留调用方原来的 JsonException 语义（上层映射为“网络异常”），
                    // 但补一句可诊断的提示：不是 JSON 通常是网关/PHP 服务错误页。
                    string hint = raw.TrimStart().StartsWith("<", StringComparison.Ordinal)
                        ? "（服务端返回 HTML 错误页，请检查 PHP/nginx 日志）"
                        : "";
                    throw new JsonException(original.Message + hint, original);
                }
                return JsonSerializer.Deserialize<T>(sanitized, WebJson);
            }
        }

        /// <summary>把根对象里的 data 置为 null 后返回；无需替换时返回 null。</summary>
        private static string? NullOutNonObjectData(string raw)
        {
            using var doc = JsonDocument.Parse(raw);
            if (doc.RootElement.ValueKind != JsonValueKind.Object) return null;

            bool hasData = false;
            foreach (var p in doc.RootElement.EnumerateObject())
            {
                if (!string.Equals(p.Name, "data", StringComparison.OrdinalIgnoreCase)) continue;
                hasData = true;
                if (p.Value.ValueKind is JsonValueKind.Object or JsonValueKind.Null) return null;
                break;
            }
            if (!hasData) return null;

            using var ms = new MemoryStream();
            using (var w = new Utf8JsonWriter(ms))
            {
                w.WriteStartObject();
                foreach (var p in doc.RootElement.EnumerateObject())
                {
                    w.WritePropertyName(p.Name);
                    if (string.Equals(p.Name, "data", StringComparison.OrdinalIgnoreCase))
                        w.WriteNullValue();
                    else
                        p.Value.WriteTo(w);
                }
                w.WriteEndObject();
            }
            return Encoding.UTF8.GetString(ms.ToArray());
        }

        // 获取商品列表
        public async Task<List<ProductDto>> GetProductsAsync()
        {
            //return await _httpClient.GetFromJsonAsync<List<ProductDto>>("index.php?r=tblgoods");

            //string rawJson = await _httpClient.GetStringAsync("index.php?r=tblgoods");

            // 弹窗显示服务器返回的原始内容
            //System.Windows.Forms.MessageBox.Show(rawJson, "接口原始返回");

            // 再尝试解析（如果解析失败，先注释掉下面这行，只看弹窗）
            var response = await _httpClient.GetFromJsonAsync<ApiResponse<List<ProductDto>>>("index.php?r=tblgoods");
            return response?.Data ?? new List<ProductDto>();
            //return System.Text.Json.JsonSerializer.Deserialize<List<ProductDto>>(rawJson);

        }

        // 提交结算
        public async Task<CheckoutResponseDto> CheckoutAsync(CheckoutRequestDto request)
        {
            return await PostTypedAsync<CheckoutResponseDto>("index.php?r=tblgoods/checkout", request) ?? new CheckoutResponseDto();
        }
        public async Task<SaveResultDto> SaveProductAsync(ProductDto product)
        {
            return await PostTypedAsync<SaveResultDto>("index.php?r=tblgoods/save", product) ?? new SaveResultDto();
        }

        public async Task<List<OrderDto>> GetOrdersAsync()
        {
            var response = await _httpClient.GetFromJsonAsync<ApiResponse<List<OrderDto>>>("index.php?r=tblgoods/orderlist");
            return response?.Data ?? new List<OrderDto>();
        }
        //桌台：整表数据（区域 / 桌台 / 汇总计数 / 本店员工），按机器码定位店铺
        public async Task<TableListDataDto> GetTablesAsync()
        {
            var response = await _httpClient.GetFromJsonAsync<TableListResponseDto>("index.php?r=tblgoods/table-list");
            return response?.Data ?? new TableListDataDto();
        }

        //桌台：开台（返回成功/失败与消息）
        public async Task<SaveResultDto> OpenTableAsync(OpenTableRequestDto request)
        {
            return await PostTypedAsync<SaveResultDto>("index.php?r=tblgoods/table-open", request) ?? new SaveResultDto();
        }

        //桌台：新增 / 编辑（桌型、可预订、启停、服务员…）
        public async Task<SaveResultDto> TableSaveAsync(object data)
        {
            return await PostTypedAsync<SaveResultDto>("index.php?r=tblgoods/table-save", data) ?? new SaveResultDto();
        }

        //桌台：清台 / 取消预订
        public async Task<SaveResultDto> TableCleanAsync(object data)
        {
            return await PostTypedAsync<SaveResultDto>("index.php?r=tblgoods/table-clean", data) ?? new SaveResultDto();
        }

        //桌台：新增预订
        public async Task<SaveResultDto> TableReserveAsync(object data)
        {
            return await PostTypedAsync<SaveResultDto>("index.php?r=tblgoods/table-reserve", data) ?? new SaveResultDto();
        }

        //桌台：换台
        public async Task<SaveResultDto> TableMoveAsync(object data)
        {
            return await PostTypedAsync<SaveResultDto>("index.php?r=tblgoods/table-move", data) ?? new SaveResultDto();
        }

        //桌台：并台
        public async Task<SaveResultDto> TableMergeAsync(object data)
        {
            return await PostTypedAsync<SaveResultDto>("index.php?r=tblgoods/table-merge", data) ?? new SaveResultDto();
        }

        //桌台：撤台（进行中订单整单作废 + 释放桌台）
        public async Task<SaveResultDto> TableOrderCancelAsync(object data)
        {
            return await PostTypedAsync<SaveResultDto>("index.php?r=tblgoods/table-order-cancel", data) ?? new SaveResultDto();
        }

        // C50-01：撤单回执必须携带 HTTP 状态与 code，供页面按 cancel 槽精确清幂等键
        public Task<(string Body, int Status)> TableOrderCancelRawAsync(object data)
        {
            return PostRawWithStatusAsync("table-order-cancel", data);
        }

        //后厨：等叫 / 起菜 / 催菜 标记（收银端催菜用）
        //C40-04：改走 PostRawWithStatusAsync（Form1.kdsFlag 分支自行解析 code + HTTP status），
        //原来的强类型反序列化拿不到状态码，409 在途状态无法透传给前端保留幂等键
        public Task<(string Body, int Status)> KdsFlagRawAsync(object data)
        {
            return PostRawWithStatusAsync("kds-flag", data);
        }

        //打印事件（WP-09：无 KDS 票的催菜行）→ 服务端 Outbox，由 Planner 异步出票
        public Task<(string Body, int Status)> PrintEventRawAsync(object data)
        {
            return PostRawWithStatusAsync("print-event", data);
        }

        //点餐：按明细行退菜
        public async Task<SaveResultDto> OrderItemReturnAsync(object data)
        {
            return await PostTypedAsync<SaveResultDto>("index.php?r=tblgoods/order-item-return", data) ?? new SaveResultDto();
        }

        //点餐：桌台订单明细（已下单菜品 + 桌台/订单信息）
        public async Task<TableOrderDetailResponseDto> GetTableOrderDetailAsync(object data)
        {
            return await PostTypedAsync<TableOrderDetailResponseDto>("index.php?r=tblgoods/table-order-detail", data)
                ?? new TableOrderDetailResponseDto();
        }

        //点餐：点菜 / 加菜下单
        public async Task<SaveResultDto> TableOrderSubmitAsync(object data)
        {
            return await PostTypedAsync<SaveResultDto>("index.php?r=tblgoods/table-order-submit", data) ?? new SaveResultDto();
        }

        //点餐：菜单（tbl_products 真实菜品 + 各菜品规格组 + 在售套餐）
        public async Task<PosMenuResponseDto> GetPosMenuAsync()
        {
            var response = await _httpClient.GetFromJsonAsync<PosMenuResponseDto>("index.php?r=tblgoods/pos-menu");
            return response ?? new PosMenuResponseDto();
        }

        //结账：桌台结账（订单已结账 + 桌台待清台）
        public async Task<SaveResultDto> TableCheckoutAsync(object data)
        {
            return await PostTypedAsync<SaveResultDto>("index.php?r=tblgoods/table-checkout", data)
                ?? new SaveResultDto();
        }

        //结账：会员查询（按手机号 / 后四位）
        public async Task<PosMemberLookupResponseDto> MemberLookupAsync(object data)
        {
            return await PostTypedAsync<PosMemberLookupResponseDto>("index.php?r=tblgoods/pos-member-lookup", data)
                ?? new PosMemberLookupResponseDto();
        }

        //会员：储值档位（本店启用的储值赠送活动）
        public async Task<RechargePlansResponseDto> GetRechargePlansAsync()
        {
            return await PostTypedAsync<RechargePlansResponseDto>("index.php?r=tblgoods/member-recharge-plans", new { })
                ?? new RechargePlansResponseDto();
        }

        //会员：储值充值（实收 + 按活动/手工赠送）
        public async Task<MemberRechargeResponseDto> MemberRechargeAsync(object data)
        {
            return await PostTypedAsync<MemberRechargeResponseDto>("index.php?r=tblgoods/member-recharge", data)
                ?? new MemberRechargeResponseDto();
        }

        //小票模板：生效版式（local 打印入口出票前按任务上下文重新查询）
        // 无自定义模板返回 HasTemplate=false（旧固定版式）；损坏返回 Success=false + ErrorCode。
        public async Task<TicketLayoutResponseDto> GetTicketLayoutAsync(string type, string docType, int stallId = 0)
        {
            // 短超时：离线收银必须尽快回落旧固定版式，不能阻塞出票。
            using var cts = new CancellationTokenSource(TimeSpan.FromSeconds(2.5));
            return await PostTypedAsync<TicketLayoutResponseDto>("index.php?r=tblgoods/tpl-layout",
                new { type, docType, stallId }, cts.Token) ?? new TicketLayoutResponseDto();
        }

        //会员：等级列表（含每级人数）
        public async Task<MemberLevelListResponseDto> GetMemberLevelsAsync()
        {
            return await PostTypedAsync<MemberLevelListResponseDto>("index.php?r=tblgoods/level-list", new { }) ?? new MemberLevelListResponseDto();
        }

        //会员：等级保存（新增/编辑）
        public async Task<ActionResultResponseDto> SaveMemberLevelAsync(object data)
        {
            return await PostTypedAsync<ActionResultResponseDto>("index.php?r=tblgoods/level-save", data) ?? new ActionResultResponseDto();
        }

        //会员：恢复默认等级
        public async Task<ActionResultResponseDto> ResetMemberLevelsAsync(object data)
        {
            return await PostTypedAsync<ActionResultResponseDto>("index.php?r=tblgoods/level-reset", data) ?? new ActionResultResponseDto();
        }

        //会员：创建会员（快速开卡）
        public async Task<MemberCreateResponseDto> MemberCreateAsync(object data)
        {
            return await PostTypedAsync<MemberCreateResponseDto>("index.php?r=tblgoods/member-create", data) ?? new MemberCreateResponseDto();
        }

        //会员：退卡（退未消费本金）
        public async Task<MemberRefundCardResponseDto> MemberRefundCardAsync(object data)
        {
            return await PostTypedAsync<MemberRefundCardResponseDto>("index.php?r=tblgoods/member-refund-card", data) ?? new MemberRefundCardResponseDto();
        }

        //会员：券规则预览（开卡弹窗「开卡可领」）
        public async Task<CouponRulesResponseDto> GetCouponRulesAsync()
        {
            return await PostTypedAsync<CouponRulesResponseDto>("index.php?r=tblgoods/member-coupon-rules", new { }) ?? new CouponRulesResponseDto();
        }

        //会员：持券列表（详情面板 / 结账页选券）
        public async Task<MemberCouponListResponseDto> GetMemberCouponsAsync(object data)
        {
            return await PostTypedAsync<MemberCouponListResponseDto>("index.php?r=tblgoods/member-coupon-list", data) ?? new MemberCouponListResponseDto();
        }

        //会员：手动发券（会员管理页「发券」按钮）
        public async Task<CouponIssueResponseDto> IssueMemberCouponAsync(object data)
        {
            return await PostTypedAsync<CouponIssueResponseDto>("index.php?r=tblgoods/member-coupon-issue", data) ?? new CouponIssueResponseDto();
        }

        //收款：订单收款进度与分笔明细（已收 / 剩余 / 每笔记录）
        public async Task<OrderPayInfoResponseDto> GetOrderPayInfoAsync(object data)
        {
            return await PostTypedAsync<OrderPayInfoResponseDto>("index.php?r=tblgoods/pos-order-pay-info", data) ?? new OrderPayInfoResponseDto();
        }

        //收款：记一笔收款（AA 分账 / 分笔收款，收齐自动结账）
        public async Task<OrderPayResponseDto> OrderPayAsync(object data)
        {
            return await PostTypedAsync<OrderPayResponseDto>("index.php?r=tblgoods/pos-order-pay", data) ?? new OrderPayResponseDto();
        }

        //服务费：读取本店服务费配置（无配置返回默认「不收」）
        public async Task<ServiceFeeConfigResponseDto> GetServiceFeeConfigAsync()
        {
            return await PostTypedAsync<ServiceFeeConfigResponseDto>("index.php?r=tblgoods/service-fee-get", new { }) ?? new ServiceFeeConfigResponseDto();
        }

        //服务费：保存本店服务费配置
        public async Task<ActionResultResponseDto> SaveServiceFeeConfigAsync(object data)
        {
            return await PostTypedAsync<ActionResultResponseDto>("index.php?r=tblgoods/service-fee-save", data) ?? new ActionResultResponseDto();
        }

        //商品管理：分页列表 + 统计 + 分类计数（每页 15 条）
        public async Task<ProductPageResponseDto> GetProductPageAsync(object data)
        {
            return await PostTypedAsync<ProductPageResponseDto>("index.php?r=product/page-list", data) ?? new ProductPageResponseDto();
        }

        //商品管理：新增 / 编辑商品
        public async Task<ProductActionResultDto> ProductSaveAsync(object data)
        {
            return await PostTypedAsync<ProductActionResultDto>("index.php?r=product/save", data) ?? new ProductActionResultDto();
        }

        //商品管理：规格组 / 加料组选项（菜品抽屉勾选）
        public async Task<ProductGroupOptionsResponseDto> GetProductGroupOptionsAsync()
        {
            return await PostTypedAsync<ProductGroupOptionsResponseDto>("index.php?r=product/group-options", new { })
                ?? new ProductGroupOptionsResponseDto();
        }

        //商品管理：新建规格组 / 加料组
        public async Task<ProductGroupSaveResponseDto> SaveProductGroupAsync(object data)
        {
            return await PostTypedAsync<ProductGroupSaveResponseDto>("index.php?r=product/group-save", data)
                ?? new ProductGroupSaveResponseDto();
        }

        //商品管理：改价 / 恢复原价
        public async Task<ProductActionResultDto> ProductPriceAsync(object data)
        {
            return await PostTypedAsync<ProductActionResultDto>("index.php?r=product/price", data) ?? new ProductActionResultDto();
        }

        //商品管理：改库存
        public async Task<ProductActionResultDto> ProductStockAsync(object data)
        {
            return await PostTypedAsync<ProductActionResultDto>("index.php?r=product/stock", data) ?? new ProductActionResultDto();
        }

        //商品管理：停售 / 恢复在售
        public async Task<ProductActionResultDto> ProductToggleAsync(object data)
        {
            return await PostTypedAsync<ProductActionResultDto>("index.php?r=product/toggle", data) ?? new ProductActionResultDto();
        }

        //商品管理：批量改价（按比例 / 按金额）
        public async Task<ProductActionResultDto> ProductBatchPriceAsync(object data)
        {
            return await PostTypedAsync<ProductActionResultDto>("index.php?r=product/batch-price", data) ?? new ProductActionResultDto();
        }

        //商品管理：分类 新增 / 重命名 / 删除
        public async Task<ProductActionResultDto> CategoryAddAsync(object data)
        {
            return await PostTypedAsync<ProductActionResultDto>("index.php?r=product/category-add", data) ?? new ProductActionResultDto();
        }
        public async Task<ProductActionResultDto> CategoryRenameAsync(object data)
        {
            return await PostTypedAsync<ProductActionResultDto>("index.php?r=product/category-rename", data) ?? new ProductActionResultDto();
        }
        public async Task<ProductActionResultDto> CategoryDeleteAsync(object data)
        {
            return await PostTypedAsync<ProductActionResultDto>("index.php?r=product/category-delete", data) ?? new ProductActionResultDto();
        }

        //商品管理：菜品图片上传（base64 → 服务端 web/uploads/products，返回可访问 URL）
        public async Task<ProductImageResultDto> UploadProductImageAsync(object data)
        {
            return await PostTypedAsync<ProductImageResultDto>("index.php?r=product/upload-image", data) ?? new ProductImageResultDto();
        }

        //套餐设置：列表（含在售菜品，供选菜弹窗）
        public async Task<ComboListResponseDto> GetComboListAsync(object data)
        {
            return await PostTypedAsync<ComboListResponseDto>("index.php?r=product/combo-list", data) ?? new ComboListResponseDto();
        }

        //套餐设置：详情（编辑回显）
        public async Task<ComboDetailResponseDto> GetComboDetailAsync(object data)
        {
            return await PostTypedAsync<ComboDetailResponseDto>("index.php?r=product/combo-detail", data) ?? new ComboDetailResponseDto();
        }

        //套餐设置：新增 / 编辑
        public async Task<ComboActionResultDto> ComboSaveAsync(object data)
        {
            return await PostTypedAsync<ComboActionResultDto>("index.php?r=product/combo-save", data) ?? new ComboActionResultDto();
        }

        //套餐设置：在用 / 停用
        public async Task<ComboActionResultDto> ComboToggleAsync(object data)
        {
            return await PostTypedAsync<ComboActionResultDto>("index.php?r=product/combo-toggle", data) ?? new ComboActionResultDto();
        }

        //套餐设置：删除
        public async Task<ComboActionResultDto> ComboDeleteAsync(object data)
        {
            return await PostTypedAsync<ComboActionResultDto>("index.php?r=product/combo-delete", data) ?? new ComboActionResultDto();
        }

        //优惠活动：列表 + 统计
        public async Task<PromoListResponseDto> GetPromoListAsync(object data)
        {
            return await PostTypedAsync<PromoListResponseDto>("index.php?r=product/promo-list", data) ?? new PromoListResponseDto();
        }

        //优惠活动：新增 / 编辑
        public async Task<PromoActionResultDto> PromoSaveAsync(object data)
        {
            return await PostTypedAsync<PromoActionResultDto>("index.php?r=product/promo-save", data) ?? new PromoActionResultDto();
        }

        //优惠活动：启用 / 停用
        public async Task<PromoActionResultDto> PromoToggleAsync(object data)
        {
            return await PostTypedAsync<PromoActionResultDto>("index.php?r=product/promo-toggle", data) ?? new PromoActionResultDto();
        }

        //优惠活动：复制重开
        public async Task<PromoActionResultDto> PromoCopyAsync(object data)
        {
            return await PostTypedAsync<PromoActionResultDto>("index.php?r=product/promo-copy", data) ?? new PromoActionResultDto();
        }

        //收银端活动匹配（结账页：按本单菜品/会员/时刻算出可用的活动与让利额）
        public async Task<PromoMatchResponseDto> PosPromoMatchAsync(object data)
        {
            return await PostTypedAsync<PromoMatchResponseDto>("index.php?r=product/pos-promo-match", data) ?? new PromoMatchResponseDto();
        }

        //交接班
        public async Task<ShiftDto> GetShiftDataAsync()
        {
            var response = await _httpClient.GetFromJsonAsync<ApiResponse<ShiftDto>>("index.php?r=tblgoods/shiftsummary");
            return response?.Data ?? new ShiftDto();
        }
        //交接班 —— 当前班次（有/无进行中班次 + 班次信息）
        public async Task<ShiftCurrentDto> GetShiftCurrentAsync()
        {
            var response = await _httpClient.PostAsJsonAsync("index.php?r=tblgoods/shiftcurrent", new { });
            var result = await response.Content.ReadFromJsonAsync<ApiResponse<ShiftCurrentDto>>();
            return result?.Data ?? new ShiftCurrentDto();
        }
        //交接班 —— 开班（录备用金）
        public async Task<ShiftOpenResponseDto> ShiftOpenAsync(object data)
        {
            return await PostTypedAsync<ShiftOpenResponseDto>("index.php?r=tblgoods/shiftopen", data) ?? new ShiftOpenResponseDto();
        }
        //交接班 —— 记一笔现金支出
        public async Task<ShiftCashOutResponseDto> ShiftCashOutAsync(object data)
        {
            return await PostTypedAsync<ShiftCashOutResponseDto>("index.php?r=tblgoods/shiftcashout", data) ?? new ShiftCashOutResponseDto();
        }
        //交接班 —— 确认交班（落库班次记录）
        public async Task<ShiftCloseResponseDto> ShiftCloseAsync(object data)
        {
            return await PostTypedAsync<ShiftCloseResponseDto>("index.php?r=tblgoods/shiftconfirm", data) ?? new ShiftCloseResponseDto();
        }
        //库存
        public async Task<List<StockDto>> GetStockAsync()
        {
            var response = await _httpClient.GetFromJsonAsync<ApiResponse<List<StockDto>>>("index.php?r=tblgoods/stocklist");
            return response?.Data ?? new List<StockDto>();
        }
        // 库存
        public async Task<List<MemberDto>> GetMembersAsync()
        {
            var response = await _httpClient.GetFromJsonAsync<ApiResponse<List<MemberDto>>>("index.php?r=tblgoods/memberslist");
            return response?.Data ?? new List<MemberDto>();
        }
        //统计
        public async Task<ReportDto> GetReportAsync(string range)
        {
            var response = await _httpClient.GetFromJsonAsync<ApiResponse<ReportDto>>($"index.php?r=tblgoods/reportsummary&range={range}");
            return response?.Data ?? new ReportDto();
        }
        // 档口
        public async Task<List<StallDto>> GetStallsAsync()
        {
            var response = await _httpClient.GetFromJsonAsync<ApiResponse<List<StallDto>>>("index.php?r=tblgoods/stalls-list");
            return response?.Data ?? new List<StallDto>();
        }

        public async Task<SaveResultDto> UpdateStallStatusAsync(int id, string status)
        {
            return await PostTypedAsync<SaveResultDto>("index.php?r=stalls/update-status", new { id, status }) ?? new SaveResultDto();
        }
        // 打印机管理
        public async Task<List<PrinterDto>> GetPrintersAsync()
        {
            var response = await _httpClient.GetFromJsonAsync<ApiResponse<List<PrinterDto>>>("index.php?r=tblgoods/printerslist");
            return response?.Data ?? new List<PrinterDto>();
        }

        /// <summary>全部检测：服务端对网口设备做真实 TCP 探测并回写状态</summary>
        public async Task<PrinterDetectDto> DetectPrintersAsync(List<int>? ids = null)
        {
            var resp = await _httpClient.PostAsJsonAsync("index.php?r=tblgoods/printer-detect", new { ids = ids ?? new List<int>() });
            var result = await resp.Content.ReadFromJsonAsync<PrinterDetectDto>();
            return result ?? new PrinterDetectDto();
        }

        /// <summary>新增 / 修改打印机</summary>
        public async Task<PrinterActionResultDto?> SavePrinterAsync(PrinterSaveDto dto)
        {
            var resp = await _httpClient.PostAsJsonAsync("index.php?r=tblgoods/printer-save", dto);
            return await resp.Content.ReadFromJsonAsync<PrinterActionResultDto>();
        }

        /// <summary>删除打印机</summary>
        public async Task<PrinterActionResultDto?> DeletePrinterAsync(int id, string operatorNo)
        {
            var resp = await _httpClient.PostAsJsonAsync("index.php?r=tblgoods/printer-delete", new { id, operatorNo });
            return await resp.Content.ReadFromJsonAsync<PrinterActionResultDto>();
        }

        /// <summary>启用 / 停用打印机</summary>
        public async Task<PrinterActionResultDto?> TogglePrinterAsync(int id, bool enabled, string operatorNo)
        {
            var resp = await _httpClient.PostAsJsonAsync("index.php?r=tblgoods/printer-toggle", new { id, enabled, operatorNo });
            return await resp.Content.ReadFromJsonAsync<PrinterActionResultDto>();
        }

        /// <summary>设为默认打印机</summary>
        public async Task<PrinterActionResultDto?> SetDefaultPrinterAsync(int id, string operatorNo)
        {
            var resp = await _httpClient.PostAsJsonAsync("index.php?r=tblgoods/printer-set-default", new { id, operatorNo });
            return await resp.Content.ReadFromJsonAsync<PrinterActionResultDto>();
        }

        /// <summary>设置门店打印路由：direct / cloud</summary>
        public async Task<PrinterActionResultDto?> SetPrinterModeAsync(string mode, string operatorNo)
        {
            var resp = await _httpClient.PostAsJsonAsync(
                "index.php?r=tblgoods/printer-mode-save",
                new { mode, operatorNo }
            );
            return await resp.Content.ReadFromJsonAsync<PrinterActionResultDto>();
        }

        /// <summary>网口打印机打测试页（真实出纸）</summary>
        public async Task<PrinterActionResultDto?> TestNetPrinterAsync(int id, string operatorNo)
        {
            var resp = await _httpClient.PostAsJsonAsync("index.php?r=tblgoods/printer-test", new { id, operatorNo });
            return await resp.Content.ReadFromJsonAsync<PrinterActionResultDto>();
        }

        /// <summary>打印计数 +1（本机驱动打完一张后回调）</summary>
        public async Task PrinterCountAsync(int id)
        {
            await _httpClient.PostAsJsonAsync("index.php?r=tblgoods/printer-count", new { id });
        }
        // 沽清 管理
        public async Task<List<ProductSoldoutDto>> GetSoldoutProductsAsync()
        {
            var response = await _httpClient.GetFromJsonAsync<ApiResponse<List<ProductSoldoutDto>>>("index.php?r=tblgoods/productsoldout-list");
            return response?.Data ?? new List<ProductSoldoutDto>();
        }
        public async Task ToggleSoldoutAsync(int id, bool soldout)
        {
            await _httpClient.PostAsJsonAsync("index.php?r=tblgoods/product-stoggle-soldout", new { id, soldout });
        }

        public async Task RestoreAllSoldoutAsync()
        {
            await _httpClient.PostAsJsonAsync("index.php?r=tblgoods/productsrestore-all", new { });
        }

        public async Task SoldoutAllAsync()
        {
            await _httpClient.PostAsJsonAsync("index.php?r=tblgoods/productssoldout-all", new { });
        }

        public async Task SoldoutByQtyAsync(int qty)
        {
            await _httpClient.PostAsJsonAsync("index.php?r=tblgoods/productssoldout-by-qty", new { qty });
        }
        // 外卖
        public async Task<List<TakeoutOrderDto>> GetTakeoutOrdersAsync()
        {
            var response = await _httpClient.GetFromJsonAsync<ApiResponse<List<TakeoutOrderDto>>>("index.php?r=tblgoods/takeoutlist");
            return response?.Data ?? new List<TakeoutOrderDto>();
        }

        public async Task AcceptTakeoutOrderAsync(int id)
        {
            await _httpClient.PostAsJsonAsync("index.php?r=takeout/accept", new { id });
        }

        public async Task RejectTakeoutOrderAsync(int id)
        {
            await _httpClient.PostAsJsonAsync("index.php?r=takeout/reject", new { id });
        }

        public async Task AcceptAllTakeoutAsync()
        {
            await _httpClient.PostAsJsonAsync("index.php?r=takeout/accept-all", new { });
        }
        // 订金
        public async Task<List<DepositDto>> GetDepositsAsync()
        {
            var response = await _httpClient.GetFromJsonAsync<ApiResponse<List<DepositDto>>>("index.php?r=tblgoods/depositslist");
            return response?.Data ?? new List<DepositDto>();
        }

        public async Task VerifyDepositAsync(int id)
        {
            await _httpClient.PostAsJsonAsync("index.php?r=deposits/verify", new { id });
        }
        // 取餐
        public async Task<CallQueueDataDto> GetCallQueueAsync()
        {
            var response = await _httpClient.GetFromJsonAsync<ApiResponse<CallQueueDataDto>>("index.php?r=tblgoods/calllist");
            return response?.Data ?? new CallQueueDataDto();
        }

        public async Task RecallAsync(int id)
        {
            await _httpClient.PostAsJsonAsync("index.php?r=call/recall", new { id });
        }

        public async Task MarkPickedAsync(int id)
        {
            await _httpClient.PostAsJsonAsync("index.php?r=call/picked", new { id });
        }
        // 挂账、
        public async Task<List<CreditDto>> GetCreditsAsync()
        {
            var response = await _httpClient.GetFromJsonAsync<ApiResponse<List<CreditDto>>>("index.php?r=tblgoods/creditslist");
            return response?.Data ?? new List<CreditDto>();
        }

        public async Task SettleCreditAsync(int id)
        {
            await _httpClient.PostAsJsonAsync("index.php?r=credits/settle", new { id });
        }
        // 存取
        public async Task<List<StorageDto>> GetStoragesAsync()
        {
            var response = await _httpClient.GetFromJsonAsync<ApiResponse<List<StorageDto>>>("index.php?r=tblgoods/storageslist");
            return response?.Data ?? new List<StorageDto>();
        }

        public async Task PickStorageAsync(int id)
        {
            await _httpClient.PostAsJsonAsync("index.php?r=storages/pick", new { id });
        }

        public async Task SaveStorageAsync(StorageSaveDto data)
        {
            await _httpClient.PostAsJsonAsync("index.php?r=storages/save", data);
        }
        // 团购券核销
        public async Task<CouponDataDto> GetCouponDataAsync()
        {
            var response = await _httpClient.GetFromJsonAsync<ApiResponse<CouponDataDto>>("index.php?r=tblgoods/groupcouponlist");
            return response?.Data ?? new CouponDataDto();
        }

        public async Task<SaveResultDto> VerifyCouponAsync(string code)
        {
            return await PostTypedAsync<SaveResultDto>("index.php?r=groupcoupon/verify", new { code }) ?? new SaveResultDto();
        }
        // 云店管理
        public async Task<CloudShopDataDto> GetCloudShopAsync()
        {
            var response = await _httpClient.GetFromJsonAsync<ApiResponse<CloudShopDataDto>>("index.php?r=tblgoods/cloudshop");
            return response?.Data ?? new CloudShopDataDto();
        }
        // 系统设置
        public async Task<Dictionary<string, string>> GetSettingsAsync()
        {
            var response = await _httpClient.GetFromJsonAsync<ApiResponse<Dictionary<string, string>>>("index.php?r=tblgoods/settingslist");
            return response?.Data ?? new Dictionary<string, string>();
        }

        public async Task SaveSettingsAsync(Dictionary<string, string> data)
        {
            await _httpClient.PostAsJsonAsync("index.php?r=settings/save", data);
        }

        public async Task ResetSettingsAsync()
        {
            await _httpClient.PostAsJsonAsync("index.php?r=settings/reset", new { });
        }

        public async Task<SettingsDataDto> GetAllSettingsAsync()
        {
            var response = await _httpClient.GetFromJsonAsync<ApiResponse<SettingsDataDto>>("index.php?r=settings/all");
            return response?.Data ?? new SettingsDataDto();
        }

        public async Task SaveAllSettingsAsync(SettingsSaveDto data)
        {
            await _httpClient.PostAsJsonAsync("index.php?r=settings/save-all", data);
        }

        public async Task ResetSettingsAsync(string section)
        {
            await _httpClient.PostAsJsonAsync("index.php?r=settings/reset-section", new { section });
        }

        /// <summary>
        /// 健康检查：探测收银服务是否可达（带超时，异常时返回 false，不抛出）
        /// 对应后端 index.php?r=tblgoods/ping
        /// </summary>
        public async Task<bool> PingAsync(int timeoutMs = 2000)
        {
            try
            {
                using var cts = new System.Threading.CancellationTokenSource(timeoutMs);
                using var resp = await _httpClient.GetAsync("index.php?r=tblgoods/ping", cts.Token);
                return resp.IsSuccessStatusCode;
            }
            catch
            {
                // 超时 / 连接被拒 / DNS 失败等，一律视为服务不可达
                return false;
            }
        }

        // ===================== 店铺绑定 =====================

        // 校验绑定码并把本机绑定到店铺（返回店铺名/门店编号/收银台号）
        public async Task<Dictionary<string, object>> BindVerifyAsync(object data)
        {
            var response = await _httpClient.PostAsJsonAsync("index.php?r=tblgoods/bind-verify", data);
            return await response.Content.ReadFromJsonAsync<Dictionary<string, object>>();
        }

        // 按机器码查询当前绑定（登录页自动带出店铺信息）
        public async Task<Dictionary<string, object>> GetShopInfoAsync(string machineCode)
        {
            var response = await _httpClient.PostAsJsonAsync("index.php?r=tblgoods/shop-info", new { machineCode });
            return await response.Content.ReadFromJsonAsync<Dictionary<string, object>>();
        }

        // 生成门店绑定码（老板端入口，也可用于测试）
        public async Task<Dictionary<string, object>> BindCodeCreateAsync(object data)
        {
            var response = await _httpClient.PostAsJsonAsync("index.php?r=tblgoods/bind-code-create", data);
            return await response.Content.ReadFromJsonAsync<Dictionary<string, object>>();
        }

        // 登录
        public async Task<LoginResultDto> LoginAsync(string employeeNo, string password)
        {
            var response = await _httpClient.PostAsJsonAsync("index.php?r=tblgoods/login", new { employeeNo, password });
            var result = await response.Content.ReadFromJsonAsync<LoginResultDto>();
            // 登录成功 → 记录会话令牌，后续所有请求自动携带（后端高危接口鉴权用）
            if (result != null && result.Success && !string.IsNullOrEmpty(result.Token))
            {
                SetAuthToken(result.Token);
            }
            return result;
        }

        /// <summary>首次登录/重置后的强制改密。</summary>
        public async Task<Dictionary<string, object>> ChangePasswordAsync(string oldPassword, string newPassword)
        {
            var response = await _httpClient.PostAsJsonAsync("index.php?r=tblgoods/change-password", new { oldPassword, newPassword });
            return await response.Content.ReadFromJsonAsync<Dictionary<string, object>>();
        }

        /// <summary>
        /// 设置会话令牌：之后所有请求自动带 Authorization: Bearer {token}。
        /// 令牌由登录接口签发（7 天有效），进程内有效，重启后重新登录获取。
        /// </summary>
        public void SetAuthToken(string token)
        {
            _httpClient.DefaultRequestHeaders.Authorization =
                new System.Net.Http.Headers.AuthenticationHeaderValue("Bearer", token);
        }

        /// <summary>清除会话令牌（登出/切换账号时调用）</summary>
        public void ClearAuthToken()
        {
            _httpClient.DefaultRequestHeaders.Authorization = null;
        }

        // 重置员工密码（newPwd 为空时由服务端生成随机初始密码）
        public async Task<SaveResultDto> StaffResetPwdAsync(string employeeNo, string newPwd, string operatorNo = "", string device = "")
        {
            return await PostTypedAsync<SaveResultDto>("index.php?r=tblgoods/staff-reset-pwd", new { employeeNo, newPwd, operatorNo, device }) ?? new SaveResultDto();
        }

        // 员工账号只允许停用，不提供删除（原 staff-delete 接口已改为一律拒绝）

        // 员工列表（员工管理页）
        public async Task<List<StaffDto>> GetStaffListAsync()
        {
            var response = await _httpClient.GetFromJsonAsync<ApiResponse<List<StaffDto>>>("index.php?r=tblgoods/staff-list");
            return response?.Data ?? new List<StaffDto>();
        }

        // 新建员工（工号后端自动生成）
        public async Task<StaffCreateResultDto> StaffCreateAsync(object data)
        {
            return await PostTypedAsync<StaffCreateResultDto>("index.php?r=tblgoods/staff-create", data) ?? new StaffCreateResultDto();
        }

        // 启用/停用员工账号
        public async Task<SaveResultDto> StaffToggleAsync(string employeeNo, string targetStatus, string operatorNo = "", string device = "")
        {
            return await PostTypedAsync<SaveResultDto>("index.php?r=tblgoods/staff-toggle", new { employeeNo, targetStatus, operatorNo, device }) ?? new SaveResultDto();
        }

        // 保存员工权限
        public async Task<SaveResultDto> StaffPermsSaveAsync(string employeeNo, object permissions, string operatorNo = "", string device = "")
        {
            return await PostTypedAsync<SaveResultDto>("index.php?r=tblgoods/staff-perms-save", new { employeeNo, permissions, operatorNo, device }) ?? new SaveResultDto();
        }

        // 角色与权限清单
        public async Task<RoleDataDto> GetRoleListAsync()
        {
            var response = await _httpClient.GetFromJsonAsync<ApiResponse<RoleDataDto>>("index.php?r=tblgoods/role-list");
            return response?.Data ?? new RoleDataDto();
        }

        // 保存角色（新建/修改）
        public async Task<SaveResultDto> RoleSaveAsync(object data)
        {
            return await PostTypedAsync<SaveResultDto>("index.php?r=tblgoods/role-save", data) ?? new SaveResultDto();
        }

        // 删除角色
        public async Task<SaveResultDto> RoleDeleteAsync(int id, string operatorNo)
        {
            return await PostTypedAsync<SaveResultDto>("index.php?r=tblgoods/role-delete", new { id, operatorNo }) ?? new SaveResultDto();
        }

        // 补记一条操作日志
        public async Task OpLogAddAsync(object data)
        {
            await _httpClient.PostAsJsonAsync("index.php?r=tblgoods/oplog-add", data);
        }

        // 操作日志分页查询
        public async Task<OpLogPageDto> GetOpLogListAsync(int page, int pageSize, string operatorNo, string keyword)
        {
            var response = await _httpClient.PostAsJsonAsync("index.php?r=tblgoods/oplog-list",
                new { page, pageSize, operatorNo, keyword });
            var body = await response.Content.ReadFromJsonAsync<ApiResponse<OpLogPageDto>>();
            return body?.Data ?? new OpLogPageDto { Notice = "加载操作日志失败" };
        }

        // 清空操作日志
        public async Task<SaveResultDto> OpLogClearAsync(string operatorNo)
        {
            return await PostTypedAsync<SaveResultDto>("index.php?r=tblgoods/oplog-clear", new { operatorNo }) ?? new SaveResultDto();
        }

        // 通用 POST 透传：页面 data 原样转发后端，返回完整响应原文（Form1 统一解析 code/message/data）
        public async Task<string> PostRawAsync(string route, object data)
        {
            var response = await _httpClient.PostAsJsonAsync("index.php?r=tblgoods/" + route, data);
            return await response.Content.ReadAsStringAsync();
        }

        // 通用 POST 透传（带 HTTP status，C40-04）：幂等动作需要区分「HTTP 5xx 保留键重试」
        // 与「4xx 业务错误清键换新」，PostRawAsync 不暴露状态码，无法支撑该判定
        public async Task<(string Body, int Status)> PostRawWithStatusAsync(string route, object data)
        {
            var response = await _httpClient.PostAsJsonAsync("index.php?r=tblgoods/" + route, data);
            return (await response.Content.ReadAsStringAsync(), (int)response.StatusCode);
        }

        // ===================== 打印任务代理 =====================

        /// <summary>拉取并认领本店待打印任务 + 探测清单</summary>
        public async Task<PrintTaskPollResponse?> PrintTaskPollAsync(int max = 5)
        {
            var resp = await _httpClient.PostAsJsonAsync(
                "index.php?r=tblgoods/print-task-poll", new { max });
            return await resp.Content.ReadFromJsonAsync<PrintTaskPollResponse>();
        }

        /// <summary>
        /// 回传打印结果 + 探测结果（C44-07：results 定型为 PrintAckResult，wire 字段不变）。
        ///
        /// C46-01：必须确认**服务端已受理**才返回，否则 PrintAgent 会把待发 outbox 里
        /// 已出纸的结局删掉（服务端仍停在 claimed/intent → 永久无人认领）。
        /// 判定规则见 <see cref="PrintApiHttp"/>：非 2xx / 非 JSON / success!==true 一律抛异常。
        /// </summary>
        public async Task PrintTaskAckAsync(List<PrintAckResult> results, List<object> probe)
        {
            var body = new
            {
                device = MachineCode.Get(),
                results,
                probe,
            };
            await PrintApiHttp.PostAsync(_httpClient, "index.php?r=tblgoods/print-task-ack", body)
                              .ConfigureAwait(false);
        }

        /// <summary>
        /// 打印前上报执行意图（WP-06，C28-01）：必须在调用驱动 / 写 9100 **之前**调用，
        /// 服务端记 exec_state='intent'，与本地台账 intent 双写（§8.4.2）。
        ///
        /// C46-01：同样校验 HTTP 状态与业务成功（E_NOT_OWNER / E_TASK_NOT_FOUND 等
        /// 4xx 必须让调用方可见，而不是静默当作已上报）。
        /// </summary>
        public async Task PrintTaskIntentAsync(long taskId)
        {
            await PrintApiHttp.PostAsync(_httpClient, "index.php?r=tblgoods/print-task-intent",
                    new { taskId, machineCode = MachineCode.Get() })
                              .ConfigureAwait(false);
        }

        /// <summary>
        /// heartbeat-only 心跳（C47-02）：只刷新「本机在线」的事实（门店级 + 逐机心跳），
        /// **不领取任务、不改写任何打印任务**。用于 ack 积压/持久化降级导致暂停领取的期间，
        /// 避免在线机器因心跳超过 10 分钟被离线回收批量判 uncertain。
        /// </summary>
        public async Task PrintTaskHeartbeatAsync()
        {
            await PrintApiHttp.PostAsync(_httpClient, "index.php?r=tblgoods/print-task-heartbeat",
                    new { device = MachineCode.Get() })
                              .ConfigureAwait(false);
        }

        /// <summary>
        /// 底层 HttpClient（契约测试/诊断用）：测试需要设置 Timeout 或替换 handler
        /// 来覆盖「真实 HTTP 语义」（C46-05），生产代码不得依赖此成员。
        /// </summary>
        internal HttpClient Http => _httpClient;

    }//
}
