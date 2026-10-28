using System;
using System.Collections.Generic;
using System.Globalization;
using System.IO;
using System.Resources;
using System.Text.Json;

namespace CashRegister
{
    /// <summary>
    /// Cashier native UI and receipt localization.
    /// Released resource cultures are zh-CN (neutral), zh-TW and en-US.
    /// The other supported locales use English until reviewed translations exist.
    /// </summary>
    internal static class L
    {
        private static readonly ResourceManager Rm =
            new ResourceManager("CashRegister.UiStrings", typeof(L).Assembly);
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
            string text = Rm.GetString(key, _culture) ?? key;
            string formatted = args.Length == 0
                ? text
                : string.Format(CultureInfo.CurrentCulture, text, args);
            return formatted.Replace("\r\n", "\n").Replace("\n", Environment.NewLine);
        }

        /// <summary>
        /// Select a supported locale. All 23 product locales retain their BCP 47 code,
        /// but native resources fall back to English until a reviewed resource exists.
        /// </summary>
        public static bool SetLocale(string code, bool persist = true)
        {
            string? normalized = Normalize(code);
            if (normalized == null) return false;

            Locale = normalized;
            _culture = Locale switch
            {
                "zh-TW" => CultureInfo.GetCultureInfo("zh-TW"),
                _ when Locale.StartsWith("zh", StringComparison.OrdinalIgnoreCase)
                    => CultureInfo.GetCultureInfo("zh-CN"),
                _ => CultureInfo.GetCultureInfo("en-US")
            };
            CultureInfo.CurrentUICulture = _culture;
            if (persist) Persist(Locale);
            return true;
        }

        public static string LocaleFile => Path.Combine(
            AppDomain.CurrentDomain.BaseDirectory, "locale.json");

        private static string ResolveLocale()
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
    }
}
