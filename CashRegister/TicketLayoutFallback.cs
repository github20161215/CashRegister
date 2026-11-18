using System;

namespace CashRegister
{
    /// <summary>
    /// 模板接口不可用时的隐私安全回落（2026-11-18 收紧规则）。
    ///
    /// 统一规定：**离线时强制隐藏全部会员敏感字段**（姓名/手机号/卡号/卡面号/联系电话），
    /// 不依赖缓存里的 privacy 开关，也不依赖「上次是否配置过模板」。
    /// 缓存版式仍用于非敏感字段（门店名/桌台/金额/菜品等），保证离线票可用。
    ///
    ///   · 有缓存且缓存为「有模板」→ 用缓存版式，但敏感字段在渲染层强制隐藏；
    ///   · 缓存为「无模板」/从未成功查询/缓存损坏 → 旧版式，敏感字段隐藏。
    ///
    /// 这样即使另一台设备刚开启隐私保护、本机尚未更新缓存就断网，也不会输出 PII。
    /// </summary>
    internal static class TicketLayoutFallback
    {
        internal static void Apply(ReceiptDto receipt, string cacheKey)
        {
            if (receipt == null) return;
            // 离线统一隐私模式：与缓存内容无关
            receipt.OfflinePrivacy = true;
            if (TicketLayoutCache.TryGet(cacheKey, out var entry))
            {
                if (entry.HasTemplate && entry.Layout != null)
                {
                    if (entry.Layout.Image != null && !string.IsNullOrWhiteSpace(entry.ImageDataUrl))
                        entry.Layout.Image.DataUrl = entry.ImageDataUrl;
                    receipt.Layout = entry.Layout;
                    return;
                }
                if (!entry.HasTemplate)
                {
                    receipt.Layout = null;
                    return;
                }
            }
            receipt.Layout = null;
        }
    }
}
