using System;

namespace CashRegister
{
    /// <summary>
    /// 载荷分支判定（WP-08，R-8.6，C37-05/C38-04）——纯函数，供 PrintAgent 与测试共用。
    ///
    /// 执行顺序（不可颠倒）：
    ///   ① 先校验 payloadVersion：超 maxSupportedPayloadVersion → failed + E_PAYLOAD_VERSION，
    ///      零字节不打印（禁止降级当文本打印，C27-06）；
    ///   ② 再按 payloadFormat 分支：net + escpos_raw 才 base64 解码；
    ///      local + receipt_json 直接 JSON 反序列化，**禁止对 local 载荷 base64 解码**
    ///      （现状缺陷货：PrintAgent.cs 原在判断 Route 之前就 Convert.FromBase64String）。
    /// </summary>
    internal static class PrintPayloadGuard
    {
        /// <summary>本机支持的最高载荷结构版本（契约 §6.3 schemaVersion=1）</summary>
        public const int MaxSupportedPayloadVersion = 1;

        /// <summary>版本是否可执行（≤0 视为缺省 1，兼容历史行）</summary>
        public static bool IsVersionSupported(int payloadVersion)
        {
            int v = payloadVersion <= 0 ? 1 : payloadVersion;
            return v <= MaxSupportedPayloadVersion;
        }

        /// <summary>是否应对载荷做 base64 解码（仅 net + escpos_raw）</summary>
        public static bool ShouldBase64Decode(string? route, string? payloadFormat)
        {
            return !IsLocal(route) && string.Equals(payloadFormat, "escpos_raw", StringComparison.OrdinalIgnoreCase);
        }

        /// <summary>是否本机驱动路由（local）</summary>
        public static bool IsLocal(string? route)
        {
            return string.Equals(route, "local", StringComparison.OrdinalIgnoreCase);
        }

        /// <summary>
        /// 路由/格式组合是否合法；返回 null=合法，否则返回 errorCode。
        /// net 必须 escpos_raw；local 必须 receipt_json（C38-04）。
        /// </summary>
        public static string? FormatError(string? route, string? payloadFormat)
        {
            string fmt = payloadFormat ?? string.Empty;
            if (IsLocal(route))
            {
                return string.Equals(fmt, "receipt_json", StringComparison.OrdinalIgnoreCase)
                    ? null : "E_PAYLOAD_FORMAT";
            }
            return string.Equals(fmt, "escpos_raw", StringComparison.OrdinalIgnoreCase)
                ? null : "E_PAYLOAD_FORMAT";
        }
    }
}
