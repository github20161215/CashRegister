using System;
using System.Collections.Generic;
using System.Drawing;
using System.Drawing.Text;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Runtime.InteropServices;
using System.Text;
using System.Windows.Forms;

namespace CashRegister
{
    /// <summary>票据里需要单独字体的文字体系。</summary>
    internal enum ReceiptScript
    {
        Default,
        Myanmar,
        Khmer,
        Lao,
        Thai,
        Tibetan,
        Arabic
    }

    internal readonly struct ReceiptTextRun
    {
        public ReceiptTextRun(string text, ReceiptScript script)
        {
            Text = text;
            Script = script;
        }

        public string Text { get; }
        public ReceiptScript Script { get; }
    }

    /// <summary>
    /// 随包字体加载与字符级字体回退。
    ///
    /// 微软雅黑不含缅甸文等复杂文字字形，GDI+ 遇到缺失字形会直接不画（表现为整行空白）。
    /// 这里用 PrivateFontCollection 加载 CashRegister/Fonts 下的 OFL 字体，按字符所属
    /// 文字体系切分文本，再逐段选择字体绘制；同一段内的空格/标点/数字跟随该段字体，
    /// 避免把阿拉伯语单词拆成多段后左右顺序错乱。
    /// </summary>
    internal static class ReceiptFonts
    {
        private const uint FR_PRIVATE = 0x10;

        [DllImport("gdi32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern int AddFontResourceEx(string fileName, uint flags, IntPtr reserved);

        [DllImport("gdi32.dll")] private static extern IntPtr CreateCompatibleDC(IntPtr hdc);
        [DllImport("gdi32.dll")] private static extern IntPtr SelectObject(IntPtr hdc, IntPtr obj);
        [DllImport("gdi32.dll")] private static extern bool DeleteObject(IntPtr obj);
        [DllImport("gdi32.dll")] private static extern bool DeleteDC(IntPtr hdc);
        [DllImport("gdi32.dll", CharSet = CharSet.Unicode)]
        private static extern int GetTextFace(IntPtr hdc, int count, StringBuilder face);

        private static readonly object Gate = new();
        private static readonly Dictionary<ReceiptScript, FontFace> RegularFaces = new();
        private static readonly Dictionary<ReceiptScript, FontFace> BoldFaces = new();
        private static readonly Dictionary<string, Font> FontCache = new(StringComparer.Ordinal);
        private static readonly List<string> Errors = new();
        private static bool _loaded;

        private sealed class FontFace
        {
            public PrivateFontCollection Collection = null!;
            public FontFamily Family = null!;
            public FontStyle Style;
        }

        internal static IReadOnlyList<string> LoadErrors
        {
            get { EnsureLoaded(); return Errors; }
        }

        internal static void EnsureLoaded()
        {
            if (_loaded) return;
            lock (Gate)
            {
                if (_loaded) return;
                Load();
                _loaded = true;
            }
        }

        private static void Load()
        {
            string dir = Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "Fonts");
            if (!Directory.Exists(dir))
            {
                Errors.Add("字体目录不存在：" + dir);
                return;
            }

            foreach (string path in Directory.GetFiles(dir, "*.ttf").OrderBy(p => p, StringComparer.OrdinalIgnoreCase))
            {
                ReceiptScript script = ScriptFromFile(Path.GetFileName(path));
                if (script == ReceiptScript.Default) continue;

                bool bold = Path.GetFileName(path).IndexOf("-Bold", StringComparison.OrdinalIgnoreCase) >= 0;
                try
                {
                    var collection = new PrivateFontCollection();
                    collection.AddFontFile(path);
                    if (collection.Families.Length == 0)
                    {
                        Errors.Add("字体无可用字族：" + Path.GetFileName(path));
                        collection.Dispose();
                        continue;
                    }
                    // TextRenderer/GDI 只认系统字体表；FR_PRIVATE 让随包字体仅对本进程可见。
                    if (AddFontResourceEx(path, FR_PRIVATE, IntPtr.Zero) == 0)
                        Errors.Add("GDI 字体注册失败：" + Path.GetFileName(path));
                    var face = new FontFace
                    {
                        Collection = collection,
                        Family = collection.Families[0],
                        Style = bold ? FontStyle.Bold : FontStyle.Regular
                    };
                    (bold ? BoldFaces : RegularFaces)[script] = face;
                }
                catch (Exception ex)
                {
                    Errors.Add("字体加载失败：" + Path.GetFileName(path) + " — " + ex.Message);
                }
            }

            foreach (ReceiptScript script in new[]
                     {
                         ReceiptScript.Myanmar, ReceiptScript.Khmer, ReceiptScript.Lao,
                         ReceiptScript.Thai, ReceiptScript.Tibetan, ReceiptScript.Arabic
                     })
            {
                if (!RegularFaces.ContainsKey(script))
                    Errors.Add("缺少随包字体：" + script);
            }
        }

        private static ReceiptScript ScriptFromFile(string fileName)
        {
            if (fileName.IndexOf("Myanmar", StringComparison.OrdinalIgnoreCase) >= 0)
                return ReceiptScript.Myanmar;
            if (fileName.IndexOf("Khmer", StringComparison.OrdinalIgnoreCase) >= 0)
                return ReceiptScript.Khmer;
            if (fileName.IndexOf("Lao", StringComparison.OrdinalIgnoreCase) >= 0)
                return ReceiptScript.Lao;
            if (fileName.IndexOf("Thai", StringComparison.OrdinalIgnoreCase) >= 0)
                return ReceiptScript.Thai;
            if (fileName.IndexOf("Arabic", StringComparison.OrdinalIgnoreCase) >= 0)
                return ReceiptScript.Arabic;
            if (fileName.IndexOf("Tibetan", StringComparison.OrdinalIgnoreCase) >= 0)
                return ReceiptScript.Tibetan;
            return ReceiptScript.Default;
        }

        internal static bool HasBundledFamily(ReceiptScript script)
        {
            EnsureLoaded();
            return RegularFaces.ContainsKey(script);
        }

        /// <summary>基础字体：优先微软雅黑，缺失时退到 Segoe UI / 系统默认。</summary>
        internal static Font Base(float pointSize, FontStyle style)
        {
            foreach (string name in new[] { "微软雅黑", "Microsoft YaHei", "Segoe UI" })
            {
                try
                {
                    var font = new Font(name, pointSize, style, GraphicsUnit.Point);
                    if (string.Equals(font.Name, name, StringComparison.OrdinalIgnoreCase)
                        || name == "Segoe UI")
                        return font;
                    font.Dispose();
                }
                catch
                {
                    // try the next family
                }
            }
            return new Font(SystemFonts.DefaultFont.FontFamily, pointSize,
                FontStyle.Regular, GraphicsUnit.Point);
        }

        internal static ReceiptScript ScriptOf(char c)
        {
            int v = c;
            if ((v >= 0x1000 && v <= 0x109F) || (v >= 0xA9E0 && v <= 0xA9FF)
                || (v >= 0xAA60 && v <= 0xAA7F))
                return ReceiptScript.Myanmar;
            if ((v >= 0x1780 && v <= 0x17FF) || (v >= 0x19E0 && v <= 0x19FF))
                return ReceiptScript.Khmer;
            if (v >= 0x0E80 && v <= 0x0EFF)
                return ReceiptScript.Lao;
            if (v >= 0x0E00 && v <= 0x0E7F)
                return ReceiptScript.Thai;
            if (v >= 0x0F00 && v <= 0x0FFF)
                return ReceiptScript.Tibetan;
            if ((v >= 0x0600 && v <= 0x06FF) || (v >= 0x0750 && v <= 0x077F)
                || (v >= 0x08A0 && v <= 0x08FF) || (v >= 0xFB50 && v <= 0xFDFF)
                || (v >= 0xFE70 && v <= 0xFEFF))
                return ReceiptScript.Arabic;
            return ReceiptScript.Default;
        }

        private static bool IsNeutral(char c)
        {
            return char.IsWhiteSpace(c) || char.IsPunctuation(c) || char.IsSymbol(c)
                || char.IsDigit(c) || c == '‌' || c == '‍' || c == '‎' || c == '‏';
        }

        /// <summary>按文字体系切分；空格/标点/数字跟随当前段，保证阿拉伯语等不被打断。</summary>
        internal static List<ReceiptTextRun> Split(string text)
        {
            var runs = new List<ReceiptTextRun>();
            if (string.IsNullOrEmpty(text)) return runs;

            var buffer = new StringBuilder();
            ReceiptScript current = ReceiptScript.Default;
            bool started = false;

            void Flush()
            {
                if (buffer.Length == 0) return;
                runs.Add(new ReceiptTextRun(buffer.ToString(), current));
                buffer.Clear();
            }

            foreach (char c in text)
            {
                if (IsNeutral(c))
                {
                    buffer.Append(c);
                    continue;
                }
                ReceiptScript script = ScriptOf(c);
                if (!started)
                {
                    current = script;
                    started = true;
                }
                else if (script != current)
                {
                    Flush();
                    current = script;
                }
                buffer.Append(c);
            }
            Flush();
            return runs;
        }

        /// <summary>为一段文字选择基础字体或随包字体。</summary>
        internal static Font Resolve(Font baseFont, ReceiptScript script)
        {
            if (script == ReceiptScript.Default) return baseFont;
            EnsureLoaded();

            bool wantBold = (baseFont.Style & FontStyle.Bold) != 0;
            Dictionary<ReceiptScript, FontFace> faces = wantBold && BoldFaces.ContainsKey(script)
                ? BoldFaces
                : RegularFaces;
            if (!faces.TryGetValue(script, out FontFace? face))
                return baseFont;

            string key = face.Family.Name + "|" + baseFont.Size.ToString(CultureInfo.InvariantCulture)
                + "|" + (int)face.Style;
            lock (Gate)
            {
                if (FontCache.TryGetValue(key, out Font? cached))
                    return cached;
                Font font;
                try
                {
                    font = new Font(face.Family, baseFont.Size, face.Style, GraphicsUnit.Point);
                }
                catch
                {
                    font = new Font(face.Family, baseFont.Size, FontStyle.Regular, GraphicsUnit.Point);
                }
                FontCache[key] = font;
                return font;
            }
        }

        /// <summary>
        /// TextRenderer/GDI 按像素高度取字体；这里把 Point 字号按目标 Graphics 的 DPI
        /// 换算成像素，保证 96dpi 预览与 203dpi 热敏打印的字号一致。
        /// </summary>
        internal static Font ResolveForGraphics(Font baseFont, ReceiptScript script, Graphics g)
        {
            EnsureLoaded();

            FontFamily family = baseFont.FontFamily;
            FontStyle style = baseFont.Style;
            if (script != ReceiptScript.Default)
            {
                bool wantBold = (baseFont.Style & FontStyle.Bold) != 0;
                Dictionary<ReceiptScript, FontFace> faces = wantBold && BoldFaces.ContainsKey(script)
                    ? BoldFaces
                    : RegularFaces;
                if (faces.TryGetValue(script, out FontFace? face))
                {
                    family = face.Family;
                    style = face.Style;
                }
            }

            float pixels = baseFont.Unit == GraphicsUnit.Pixel
                ? baseFont.Size
                : baseFont.Size * g.DpiY / 72f;
            if (pixels < 1f) pixels = 1f;

            string key = "px|" + family.Name + "|" + pixels.ToString("0.##", CultureInfo.InvariantCulture)
                + "|" + (int)style;
            lock (Gate)
            {
                if (FontCache.TryGetValue(key, out Font? cached))
                    return cached;
                Font font;
                try
                {
                    font = new Font(family, pixels, style, GraphicsUnit.Pixel);
                }
                catch
                {
                    font = new Font(family, pixels, FontStyle.Regular, GraphicsUnit.Pixel);
                }
                FontCache[key] = font;
                return font;
            }
        }

        /// <summary>测试用：查询 GDI 在 SelectObject 后实际使用的字体面名。</summary>
        internal static string GdiFaceName(Font font)
        {
            IntPtr dc = CreateCompatibleDC(IntPtr.Zero);
            IntPtr hfont = font.ToHfont();
            try
            {
                IntPtr old = SelectObject(dc, hfont);
                var face = new StringBuilder(128);
                int count = GetTextFace(dc, face.Capacity, face);
                SelectObject(dc, old);
                return count > 0 ? face.ToString() : string.Empty;
            }
            finally
            {
                DeleteObject(hfont);
                DeleteDC(dc);
            }
        }

        internal static string DescribeFamilies()
        {
            EnsureLoaded();
            return string.Join(",", RegularFaces.Select(pair => pair.Key + "=" + pair.Value.Family.Name));
        }
    }

    /// <summary>
    /// 票据文字测量/绘制。走 TextRenderer（GDI/Uniscribe）而不是 Graphics.DrawString：
    /// GDI+ 对缅甸文等复杂文字整形不完整，会叠字/错位；GDI 能正确整形。
    /// 每段按文字体系选择随包字体，再按目标 Graphics 的 DPI 换算像素字号。
    ///
    /// 单位口径（2026-11-17 修复）：TextRenderer 的 MeasureText 返回**设备像素**，
    /// DrawText 也按**设备像素**定位，而票面版面坐标是 Graphics 的页面单位
    /// （打印机的 Display 单位 = 1/100 英寸）。因此调用方必须传入
    /// <c>unitsPerPixel</c>（每设备像素对应的页面单位数，打印时 = 100 / DpiX），
    /// 测量结果会换算回页面单位、绘制坐标会换算成设备像素。
    /// 位图/预览等坐标本身就是像素的 Graphics 保持默认值 1，行为不变。
    /// </summary>
    internal static class ReceiptText
    {
        private const TextFormatFlags LineFlags =
            TextFormatFlags.NoPrefix | TextFormatFlags.NoPadding | TextFormatFlags.SingleLine;

        internal static SizeF MeasureLine(Graphics g, string text, Font baseFont, float unitsPerPixel = 1f)
        {
            if (string.IsNullOrEmpty(text)) return SizeF.Empty;
            int width = 0;
            int height = 0;
            foreach (ReceiptTextRun run in ReceiptFonts.Split(text))
            {
                Font font = ReceiptFonts.ResolveForGraphics(baseFont, run.Script, g);
                Size size = TextRenderer.MeasureText(
                    g, run.Text, font, new Size(100000, 100000), LineFlags);
                width += size.Width;
                height = Math.Max(height, size.Height);
            }
            float k = unitsPerPixel > 0f ? unitsPerPixel : 1f;
            return new SizeF(width * k, height * k);
        }

        internal static float LineHeight(Graphics g, string text, Font baseFont, float unitsPerPixel = 1f)
        {
            float height = DefaultLineHeight(g, baseFont);
            foreach (ReceiptTextRun run in ReceiptFonts.Split(text))
                height = Math.Max(height,
                    GdiLineHeight(g, ReceiptFonts.ResolveForGraphics(baseFont, run.Script, g)));
            float k = unitsPerPixel > 0f ? unitsPerPixel : 1f;
            return height * k;
        }

        private static float DefaultLineHeight(Graphics g, Font baseFont)
            => GdiLineHeight(g, ReceiptFonts.ResolveForGraphics(baseFont, ReceiptScript.Default, g));

        private static float GdiLineHeight(Graphics g, Font font)
            => TextRenderer.MeasureText(g, "Ay", font, new Size(100000, 100000), LineFlags).Height;

        /// <summary>绘制一行，返回行高（页面单位）。x/y 为页面单位，内部换算成设备像素。</summary>
        internal static float DrawLine(Graphics g, string text, Font baseFont, float x, float y,
                                       float unitsPerPixel = 1f)
        {
            if (string.IsNullOrEmpty(text)) return 0;
            float k = unitsPerPixel > 0f ? 1f / unitsPerPixel : 1f;
            float cursor = x * k;
            float py = y * k;
            float height = 0;
            foreach (ReceiptTextRun run in ReceiptFonts.Split(text))
            {
                Font font = ReceiptFonts.ResolveForGraphics(baseFont, run.Script, g);
                Size size = TextRenderer.MeasureText(
                    g, run.Text, font, new Size(100000, 100000), LineFlags);
                TextRenderer.DrawText(
                    g, run.Text, font,
                    new Point((int)Math.Round(cursor), (int)Math.Round(py)),
                    Color.Black, LineFlags);
                cursor += size.Width;
                height = Math.Max(height, size.Height);
            }
            float up = unitsPerPixel > 0f ? unitsPerPixel : 1f;
            return height * up;
        }

        internal static float DrawLineRight(Graphics g, string text, Font baseFont, float right, float y,
                                            float unitsPerPixel = 1f)
        {
            SizeF size = MeasureLine(g, text, baseFont, unitsPerPixel);
            return DrawLine(g, text, baseFont, right - size.Width, y, unitsPerPixel);
        }

        internal static SizeF MeasureWrapped(Graphics g, string text, Font baseFont, float maxWidth,
                                             float unitsPerPixel = 1f)
        {
            List<string> lines = Wrap(g, text, baseFont, maxWidth, unitsPerPixel);
            float width = 0;
            float height = 0;
            foreach (string line in lines)
            {
                width = Math.Max(width, MeasureLine(g, line, baseFont, unitsPerPixel).Width);
                height += LineHeight(g, line, baseFont, unitsPerPixel);
            }
            return new SizeF(width, height);
        }

        internal static float DrawWrapped(
            Graphics g, string text, Font baseFont, RectangleF rect, StringAlignment alignment,
            float unitsPerPixel = 1f)
        {
            List<string> lines = Wrap(g, text, baseFont, rect.Width, unitsPerPixel);
            float y = rect.Top;
            foreach (string line in lines)
            {
                float lineWidth = MeasureLine(g, line, baseFont, unitsPerPixel).Width;
                float x = alignment switch
                {
                    StringAlignment.Center => rect.Left + (rect.Width - lineWidth) / 2f,
                    StringAlignment.Far => rect.Right - lineWidth,
                    _ => rect.Left
                };
                DrawLine(g, line, baseFont, x, y, unitsPerPixel);
                y += LineHeight(g, line, baseFont, unitsPerPixel);
            }
            return y - rect.Top;
        }

        private static List<string> Wrap(Graphics g, string text, Font baseFont, float maxWidth,
                                         float unitsPerPixel)
        {
            var result = new List<string>();
            if (string.IsNullOrEmpty(text)) return result;
            if (maxWidth < 1) maxWidth = 1;

            string normalized = text.Replace("\r\n", "\n").Replace('\r', '\n');
            foreach (string paragraph in normalized.Split('\n'))
            {
                if (paragraph.Length == 0)
                {
                    result.Add(string.Empty);
                    continue;
                }

                string line = string.Empty;
                foreach (string word in Words(paragraph))
                {
                    string candidate = line + word;
                    if (line.Length == 0 || MeasureLine(g, candidate, baseFont, unitsPerPixel).Width <= maxWidth)
                    {
                        line = candidate;
                    }
                    else
                    {
                        result.Add(line.TrimEnd());
                        line = word.TrimStart();
                    }

                    while (line.Length > 1 && MeasureLine(g, line, baseFont, unitsPerPixel).Width > maxWidth)
                    {
                        int cut = FitPrefix(g, line, baseFont, maxWidth, unitsPerPixel);
                        if (cut <= 0) cut = 1;
                        while (cut < line.Length && IsCombining(line[cut])) cut++;
                        // 收尾标点不单独换行（悬挂标点）：允许当前行超出 1 个字符，
                        // 否则「（微辣·免葱）」会把「）」挤到下一行。
                        while (cut < line.Length && IsClosingPunctuation(line[cut])) cut++;
                        result.Add(line.Substring(0, cut).TrimEnd());
                        line = line.Substring(cut).TrimStart();
                    }
                }
                // 硬切后行可能已被切空，不能补一条空行（否则票面每行菜品多出一行空白）。
                if (line.Trim().Length > 0) result.Add(line.TrimEnd());
            }
            return result;
        }

        /// <summary>
        /// 断行候选：空格、中文标点之后、左括号之前。
        /// 中文没有空格，若只按空格断行，长菜名会在词中间硬切（如「香辛肉丝（」/
        /// 「微辣·免葱）」）；在左括号前留断点后可排成「香辛肉丝」/「（微辣·免葱）」。
        /// </summary>
        private static List<string> Words(string paragraph)
        {
            var words = new List<string>();
            int start = 0;
            for (int i = 0; i < paragraph.Length; i++)
            {
                char c = paragraph[i];
                if (char.IsWhiteSpace(c) || IsBreakAfter(c))
                {
                    words.Add(paragraph.Substring(start, i - start + 1));
                    start = i + 1;
                }
                else if (i > start && IsBreakBefore(c))
                {
                    words.Add(paragraph.Substring(start, i - start));
                    start = i;
                }
            }
            if (start < paragraph.Length) words.Add(paragraph.Substring(start));
            if (words.Count == 0) words.Add(paragraph);
            return words;
        }

        private static bool IsBreakAfter(char c)
            => c == '，' || c == '。' || c == '、' || c == '；' || c == '：'
               || c == '！' || c == '？' || c == '）' || c == ')';

        private static bool IsBreakBefore(char c)
            => c == '（' || c == '(' || c == '【' || c == '[' || c == '《' || c == '“';

        private static bool IsClosingPunctuation(char c)
            => c == '）' || c == ')' || c == '，' || c == '。' || c == '、'
               || c == '；' || c == '：' || c == '！' || c == '？'
               || c == '”' || c == '】' || c == '》';

        private static int FitPrefix(Graphics g, string text, Font baseFont, float maxWidth,
                                     float unitsPerPixel)
        {
            int low = 1;
            int high = text.Length;
            int best = 0;
            while (low <= high)
            {
                int mid = (low + high) / 2;
                if (MeasureLine(g, text.Substring(0, mid), baseFont, unitsPerPixel).Width <= maxWidth)
                {
                    best = mid;
                    low = mid + 1;
                }
                else
                {
                    high = mid - 1;
                }
            }
            return best;
        }

        private static bool IsCombining(char c)
        {
            UnicodeCategory category = CharUnicodeInfo.GetUnicodeCategory(c);
            return category == UnicodeCategory.NonSpacingMark
                || category == UnicodeCategory.SpacingCombiningMark
                || category == UnicodeCategory.EnclosingMark;
        }
    }
}
