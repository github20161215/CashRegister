# 随收银端分发的复杂文字字体

票据打印使用 GDI（`TextRenderer`）绘制。Windows 自带的 `微软雅黑` 不含缅甸文等复杂文字字形，
GDI+ 对缅文整形也不完整；缺失字形会直接画成空白或叠字。为保证 Win7 / Win10 门店机不依赖
“机器上碰巧装了什么字体”，以下字体随安装包分发，并由 `ReceiptFonts.cs` 通过
`PrivateFontCollection` + `AddFontResourceEx(FR_PRIVATE)` 加载给 GDI。

| 文件 | 用途 | 来源 | 授权 |
|---|---|---|---|
| `NotoSansMyanmar-Regular.ttf` / `-Bold.ttf` | 缅甸语 my-MM | https://github.com/notofonts/myanmar | SIL OFL 1.1 |
| `NotoSansKhmer-Regular.ttf` / `-Bold.ttf` | 高棉语 km-KH | https://github.com/notofonts/khmer | SIL OFL 1.1 |
| `NotoSansLao-Regular.ttf` / `-Bold.ttf` | 老挝语 lo-LA | https://github.com/notofonts/lao | SIL OFL 1.1 |
| `NotoSansThai-Regular.ttf` / `-Bold.ttf` | 泰语 th-TH | https://github.com/notofonts/thai | SIL OFL 1.1 |
| `NotoSansArabic-Regular.ttf` / `-Bold.ttf` | 阿拉伯语 ar-SA、维吾尔语 ug-CN | https://github.com/notofonts/arabic | SIL OFL 1.1 |
| `NotoSerifTibetan-Regular.ttf` / `-Bold.ttf` | 藏语 bo-CN | https://github.com/notofonts/tibetan | SIL OFL 1.1 |

完整授权文本见 `Licenses/`。字体文件未做修改（仅重命名为稳定文件名）。

运行时按字符所属文字体系选择字体；不支持的字符仍回退到系统基础字体。
`ReceiptPrinter.CountTextInkPixels()` 与 `PrintPayloadTests` 的
`TestComplexScriptRendering()` 用于门禁：资源键存在但渲染为空白时测试失败。
