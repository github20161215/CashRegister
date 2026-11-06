using System;
using System.Collections.Generic;
using System.Globalization;
using System.IO;
using System.Resources;
using System.Text.Json;
using System.Windows.Forms;

namespace CashRegister
{
    /// <summary>
    /// Cashier native UI and receipt localization.
    ///
    /// 23 product locales ship native resources: zh-CN (neutral), zh-TW, en-US and
    /// the 20 draft locales. Each supported locale uses its own CultureInfo; a key
    /// missing from a satellite resource falls back to en-US (never to the neutral
    /// Chinese resource).
    /// </summary>
    internal static class L
    {
        private static readonly ResourceManager Rm =
            new ResourceManager("CashRegister.UiStrings", typeof(L).Assembly);
        private static readonly CultureInfo EnUs = CultureInfo.GetCultureInfo("en-US");
        private static CultureInfo _culture = CultureInfo.GetCultureInfo("zh-CN");

        public static string Locale { get; private set; } = "zh-CN";
        public static string Direction => IsRtl(Locale) ? "rtl" : "ltr";

        static L()
        {
            if (!SetLocale(ResolveLocale(), persist: false))
                SetLocale("zh-CN", persist: false);
        }

        public static string T(string key, params object[] args)
        {
            string text = ResolveText(Rm, key, _culture, EnUs);
            string formatted = args.Length == 0
                ? text
                : string.Format(CultureInfo.CurrentCulture, text, args);
            return formatted.Replace("\r\n", "\n").Replace("\n", Environment.NewLine);
        }

        /// <summary>
        /// Select a supported locale. The BCP 47 code is kept as-is and drives the
        /// native resource lookup, number/date formatting and UI culture.
        /// Unknown codes are rejected without changing the active locale.
        /// </summary>
        public static bool SetLocale(string code, bool persist = true)
        {
            string? normalized = Normalize(code);
            if (normalized == null) return false;

            CultureInfo culture;
            try
            {
                culture = CultureInfo.GetCultureInfo(normalized);
            }
            catch (CultureNotFoundException)
            {
                return false;
            }

            Locale = normalized;
            _culture = culture;
            CultureInfo.CurrentCulture = culture;
            CultureInfo.CurrentUICulture = culture;
            if (persist) Persist(Locale);
            return true;
        }

        /// <summary>
        /// Look up a key with an explicit fallback culture. A missing key in the
        /// requested culture is retried in <paramref name="fallbackCulture"/> and
        /// finally rendered as the key itself; it never falls back to the neutral
        /// zh-CN resource set.
        /// </summary>
        internal static string ResolveText(
            ResourceManager manager, string key, CultureInfo culture, CultureInfo fallbackCulture)
        {
            string? text = Lookup(manager, key, culture);
            if (string.IsNullOrEmpty(text) && !Equals(culture, fallbackCulture))
                text = Lookup(manager, key, fallbackCulture);
            return string.IsNullOrEmpty(text) ? key : text!;
        }

        private static string? Lookup(ResourceManager manager, string key, CultureInfo culture)
        {
            // zh-CN ships as the neutral resource (UiStrings.resx); the satellite
            // lookup must target the invariant culture or it would see no resource set.
            CultureInfo lookupCulture = culture.Name == "zh-CN"
                ? CultureInfo.InvariantCulture
                : culture;
            return manager.GetResourceSet(lookupCulture, createIfNotExists: true, tryParents: false)
                ?.GetString(key);
        }

        public static string LocaleFile => Path.Combine(
            AppDomain.CurrentDomain.BaseDirectory, "locale.json");

        /// <summary>Locale that a fresh process would restore from locale.json / OS culture.</summary>
        internal static string ResolveLocale()
        {
            string fromEnv = Environment.GetEnvironmentVariable("LSF_LOCALE") ?? "";
            if (!string.IsNullOrWhiteSpace(fromEnv)) return fromEnv;

            try
            {
                if (File.Exists(LocaleFile))
                {
                    using var doc = JsonDocument.Parse(File.ReadAllText(LocaleFile));
                    if (doc.RootElement.TryGetProperty("locale", out var locale))
                        return locale.GetString() ?? "";
                }
            }
            catch { /* damaged locale file falls through to OS culture */ }

            return CultureInfo.CurrentUICulture.Name;
        }

        private static void Persist(string code)
        {
            try
            {
                File.WriteAllText(LocaleFile,
                    JsonSerializer.Serialize(new { locale = code },
                        new JsonSerializerOptions { WriteIndented = true }));
            }
            catch { /* read-only installs keep the process locale */ }
        }

        /// <summary>
        /// Win32 MessageBox options for the active locale. RTL locales must pass
        /// both RtlReading and RightAlign so native dialogs lay out right-to-left.
        /// </summary>
        internal static MessageBoxOptions MessageBoxOptionsForCurrentLocale()
            => Direction == "rtl"
                ? MessageBoxOptions.RtlReading | MessageBoxOptions.RightAlign
                : default;

        public static DialogResult ShowMessage(string text)
            => ShowMessage(text, null, MessageBoxButtons.OK, MessageBoxIcon.Information);

        /// <summary>
        /// Single entry point for native message boxes so every call site gets the
        /// localized caption and RTL layout without repeating the locale check.
        /// </summary>
        public static DialogResult ShowMessage(
            string text,
            string? caption,
            MessageBoxButtons buttons = MessageBoxButtons.OK,
            MessageBoxIcon icon = MessageBoxIcon.Information)
        {
            string title = string.IsNullOrWhiteSpace(caption) ? T("AppTitle") : caption!;
            return MessageBox.Show(text, title, buttons, icon,
                MessageBoxDefaultButton.Button1, MessageBoxOptionsForCurrentLocale());
        }

        private static readonly HashSet<string> SupportedLocales =
            new(StringComparer.OrdinalIgnoreCase)
            {
                "zh-CN", "zh-TW", "en-US", "es-ES", "ja-JP", "ko-KR",
                "th-TH", "vi-VN", "ms-MY", "id-ID", "ar-SA", "de-DE",
                "fr-FR", "pt-BR", "it-IT", "tr-TR", "ug-CN", "ru-RU",
                "lo-LA", "km-KH", "my-MM", "fil-PH", "bo-CN"
            };

        private static readonly Dictionary<string, string> LegacyLocales =
            new(StringComparer.OrdinalIgnoreCase)
            {
                ["en"] = "en-US", ["es"] = "es-ES", ["ja"] = "ja-JP",
                ["ko"] = "ko-KR", ["th"] = "th-TH", ["vi"] = "vi-VN",
                ["ms"] = "ms-MY", ["id"] = "id-ID", ["ar"] = "ar-SA",
                ["de"] = "de-DE", ["fr"] = "fr-FR", ["pt"] = "pt-BR",
                ["it"] = "it-IT", ["tr"] = "tr-TR", ["ug"] = "ug-CN",
                ["ru"] = "ru-RU", ["lo"] = "lo-LA", ["km"] = "km-KH",
                ["my"] = "my-MM", ["fil"] = "fil-PH", ["bo"] = "bo-CN"
            };

        private static string? Normalize(string code)
        {
            code = (code ?? "").Trim();
            if (code.Length == 0) return null;

            string canonical = code.Replace('_', '-');
            foreach (string supported in SupportedLocales)
            {
                if (canonical.Equals(supported, StringComparison.OrdinalIgnoreCase))
                    return supported;
            }
            if (LegacyLocales.TryGetValue(canonical, out string? mapped)) return mapped;
            if (canonical.StartsWith("zh", StringComparison.OrdinalIgnoreCase))
            {
                return canonical.IndexOf("TW", StringComparison.OrdinalIgnoreCase) >= 0
                    || canonical.IndexOf("HK", StringComparison.OrdinalIgnoreCase) >= 0
                    || canonical.IndexOf("Hant", StringComparison.OrdinalIgnoreCase) >= 0
                    ? "zh-TW"
                    : "zh-CN";
            }
            return null;
        }

        private static bool IsRtl(string code)
            => code.Equals("ar-SA", StringComparison.OrdinalIgnoreCase)
               || code.Equals("ug-CN", StringComparison.OrdinalIgnoreCase);

        private static readonly Dictionary<string, string> SourceDocTitles = new()
        {
            ["结账单"] = "DocSettle",
            ["点餐单"] = "DocGuest",
            ["制作单"] = "DocMake",
            ["退菜单"] = "DocRefund",
            ["撤菜单"] = "DocCancel",
            ["配菜单"] = "DocPrep",
            ["传菜单"] = "DocServe",
            ["后厨单"] = "DocKitchen",
            ["交班单"] = "DocShift"
        };

        public static string DocTitle(string source, string fallbackKey)
        {
            if (!string.IsNullOrWhiteSpace(source)
                && SourceDocTitles.TryGetValue(source.Trim(), out var key))
                return T(key);
            return string.IsNullOrWhiteSpace(source) ? T(fallbackKey) : source;
        }

        // receipt_json 的 meta label 由服务端按中文下发；退/撤单据的已知标签在收银端按 locale 渲染。
        private static readonly Dictionary<string, string> SourceMetaLabels = new()
        {
            ["退菜时间"] = "RefundTimeLabel",
            ["撤单时间"] = "CancelTimeLabel",
            ["原因"] = "ReasonLabel",
            ["操作员"] = "OperatorLabel"
        };

        public static string MetaLabel(string source)
        {
            if (!string.IsNullOrWhiteSpace(source)
                && SourceMetaLabels.TryGetValue(source.Trim(), out var key))
                return T(key);
            return source ?? string.Empty;
        }

        // 前台票面的系统副标题；档口名等业务数据原样显示。
        private static readonly Dictionary<string, string> SourceSubtitles = new()
        {
            ["前台"] = "FrontDeskLabel"
        };

        public static string DocSubtitle(string source)
        {
            if (!string.IsNullOrWhiteSpace(source)
                && SourceSubtitles.TryGetValue(source.Trim(), out var key))
                return T(key);
            return source ?? string.Empty;
        }
    }
}
