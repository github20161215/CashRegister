<?php

declare(strict_types=1);

namespace app\print;

require_once __DIR__ . '/TicketTemplateRegistry.php';
require_once __DIR__ . '/ReceiptContext.php';
require_once __DIR__ . '/TicketV2Renderer.php';
require_once __DIR__ . '/ReceiptJsonBuilder.php';

/**
 * ESC/POS 渲染器（WP-07，契约 §6.3/§9，T-10/T-21）。
 *
 * 数据骨架单一来源：输入必须是 {@see ReceiptJsonBuilder::build()} 产出的
 * receipt_json 结构——本类**只做排版不做计价**，items/summary 取值一律来自
 * 骨架字段，禁止另起一套取值逻辑（R-3.5）。
 *
 * 规则：
 *  - 58mm（32 列）/ 80mm（48 列）；菜名/规格/金额任一**不得截断**（T-10），
 *    放不下时缩进换行而非裁字（wrapByWidth 逐字符累积、超宽即换行）。
 *  - feed_lines 走纸行数由调用方按打印机配置传入（缺省 3，与现状 \n\n\n 一致，
 *    C25-15）；P0 的 tbl_printers 无 feed_lines 列（P1 迁移），由 Planner
 *    检测列存在性后取值，本类不查库。
 *  - RAW 9100 一律 status_unknown（T-21）：本类只产出打印字节，不产出、
 *    不伪造任何 paper_out/cover_open 之类的设备状态。
 *  - 输出 GB18030 字节流（中文小票机），init + 中文模式 + 逐行渲染 + 走纸 + 部分切。
 *
 * 零外部依赖（不用 Yii / PDO / mbstring 必需——mb_strwidth 缺失时降级按 1 列/字符）。
 */
final class EscPosRenderer
{
    /** 纸宽 → 可打印列数（§9.3 样张基准：80mm/48 列） */
    public const COLS = [58 => 32, 80 => 48];

    /** 默认走纸行数（C25-15：与现状 \n\n\n 一致） */
    public const DEFAULT_FEED_LINES = 3;

    /**
     * @param array $receipt receipt_json 结构（ReceiptJsonBuilder::build 产物）
     * @param array $opts    paperWidth: 58|80（默认 80）；feedLines: 走纸行数（默认 3）
     * @return string ESC/POS 原始字节流（未 base64）
     */
    public static function render(array $receipt, array $opts = []): string
    {
        $paper  = (int)($opts['paperWidth'] ?? 80);
        $cols   = self::COLS[$paper] ?? self::COLS[80];
        $feed   = (int)($opts['feedLines'] ?? self::DEFAULT_FEED_LINES);
        $feed   = max(0, min(10, $feed));
        $docType = (string)($receipt['docType'] ?? '');
        $kitchen = ReceiptJsonBuilder::isKitchenType($docType);

        // ---- V2 生效版式：与预览同源（TicketV2Renderer），结构非法整票失败 ----
        if (array_key_exists('layout', $receipt) && $receipt['layout'] !== null) {
            $locale = TicketFieldLabels::normalizeLocale(
                (string)($opts['locale'] ?? ($receipt['locale'] ?? '')));
            return self::renderV2($receipt, $paper, $cols, $feed, $opts, $locale);
        }

        $lines = [];   // ['t'=>text, 'a'=>'l|c|r', 'big'=>bool]

        // ---- 标题（大字居中）/ 副标题 ----
        $title = trim((string)($receipt['title'] ?? ''));
        if ($title !== '') $lines[] = ['t' => '【' . $title . '】', 'a' => 'c', 'big' => true];
        $subtitle = trim((string)($receipt['subtitle'] ?? ''));
        if ($subtitle !== '') {
            foreach (self::wrap((string)$subtitle, $cols) as $t) {
                $lines[] = ['t' => $t, 'a' => 'c', 'big' => false];
            }
        }

        // ---- 单号 / 桌台 / 取单号 ----
        $orderNo = trim((string)($receipt['orderNo'] ?? ''));
        if ($orderNo !== '') $lines[] = ['t' => '单号 ' . $orderNo, 'a' => 'l', 'big' => false];
        $tableNo = trim((string)($receipt['tableNo'] ?? ''));
        if ($tableNo !== '') $lines[] = ['t' => '桌台 ' . $tableNo, 'a' => 'l', 'big' => false];
        $pickupNo = trim((string)($receipt['pickupNo'] ?? ''));
        if ($pickupNo !== '') $lines[] = ['t' => '取单号 ' . $pickupNo, 'a' => 'l', 'big' => false];

        // ---- meta（时间/操作员等）----
        foreach ((array)($receipt['meta'] ?? []) as $m) {
            $label = trim((string)($m['label'] ?? ''));
            $value = trim((string)($m['value'] ?? ''));
            if ($label === '' && $value === '') continue;
            foreach (self::wrap(($label !== '' ? $label . ' ' : '') . $value, $cols) as $t) {
                $lines[] = ['t' => $t, 'a' => 'l', 'big' => false];
            }
        }
        $lines[] = ['t' => str_repeat('-', $cols), 'a' => 'l', 'big' => false];

        // ---- 明细（同一份 items 骨架）----
        foreach ((array)($receipt['items'] ?? []) as $it) {
            $name  = (string)($it['name'] ?? '');
            $spec  = trim((string)($it['spec'] ?? ''));
            $qty   = (int)($it['qty'] ?? 0);
            $extra = [];
            foreach (['addon', 'taste', 'skuName'] as $k) {
                $v = trim((string)($it[$k] ?? ''));
                if ($v !== '') $extra[] = $v;
            }
            $note = trim((string)($it['note'] ?? ''));
            if ($note !== '') $extra[] = '备注:' . $note;
            if ($kitchen) {
                // 后厨类（与 legacy kitchenTicketBody 同版式）：份数 x 菜名（规格），整宽折行
                $line = $qty . ' x ' . $name;
                if ($spec !== '') $line .= '（' . $spec . '）';
                foreach (self::wrap($line, $cols) as $t) {
                    $lines[] = ['t' => $t, 'a' => 'l', 'big' => false];
                }
            } else {
                // 前台类：菜名居左 + 金额居右（一行放不下 → 菜名折行，金额固定首行右侧）
                $amount = number_format(round((float)($it['amount'] ?? 0), 2), 2, '.', '');
                self::pushNameAmount($lines, $name, $amount, $cols);
                // 规格：缩进续行（不截断）——同一份 items 骨架，任何字段不得静默丢弃
                if ($spec !== '') {
                    foreach (self::wrap($spec, $cols, '  ') as $t) {
                        $lines[] = ['t' => $t, 'a' => 'l', 'big' => false];
                    }
                }
            }
            foreach ($extra as $e) {
                // 加料/口味/SKU：缩进续行（不截断）
                foreach (self::wrap('+ ' . $e, $cols, '  ') as $t) {
                    $lines[] = ['t' => $t, 'a' => 'l', 'big' => false];
                }
            }
        }
        $lines[] = ['t' => str_repeat('-', $cols), 'a' => 'l', 'big' => false];

        // ---- 合计（前台类非空，来自同一份 summary 骨架）----
        foreach ((array)($receipt['summary'] ?? []) as $s) {
            $label = trim((string)($s['label'] ?? ''));
            $value = trim((string)($s['value'] ?? ''));
            $line  = ($label !== '' ? $label . ' ' : '') . $value;
            foreach (self::wrap($line, $cols) as $t) {
                $lines[] = ['t' => $t, 'a' => 'r', 'big' => false];
            }
        }

        // ---- 页脚 / 打印时间 ----
        $footer = trim((string)($receipt['footer'] ?? ''));
        if ($footer !== '') {
            foreach (self::wrap($footer, $cols) as $t) {
                $lines[] = ['t' => $t, 'a' => 'c', 'big' => false];
            }
        }
        $printedAt = trim((string)($receipt['printedAt'] ?? ''));
        if ($printedAt !== '') $lines[] = ['t' => $printedAt, 'a' => 'c', 'big' => false];

        // ---- 字节流 ----
        $bytes  = "\x1b\x40";      // ESC @ 初始化
        $bytes .= "\x1c\x26";      // FS & 进入中文模式
        foreach ($lines as $ln) {
            if (!empty($ln['big'])) $bytes .= "\x1d\x21\x11";          // GS ! 倍宽倍高
            $bytes .= $ln['a'] === 'c' ? "\x1b\x61\x01" : ($ln['a'] === 'r' ? "\x1b\x61\x02" : "\x1b\x61\x00");
            $bytes .= self::gb((string)$ln['t']) . "\n";
            if (!empty($ln['big'])) $bytes .= "\x1d\x21\x00";          // 恢复字号
        }
        $bytes .= str_repeat("\n", $feed);                             // 走纸（feed_lines，默认 3）
        $bytes .= "\x1d\x56\x42\x00";                                  // GS V 部分切
        return $bytes;
    }

    /**
     * v2 版式渲染（2026-11-18）：字段开关/顺序/字号/对齐/隐私与预览同源。
     * 版式结构非法或图片启用但不可读时抛异常（fail-closed，禁止默认票）。
     */
    private static function renderV2(array $receipt, int $paper, int $cols, int $feed,
                                    array $opts, string $locale = 'zh-CN'): string
    {
        $layout = $receipt['layout'];
        if (!is_array($layout)) {
            throw new \RuntimeException('E_TPL_LAYOUT_INVALID: layout 非对象');
        }
        try {
            $expected = (string)($receipt['ticketType'] ?? TicketTemplateRegistry::templateTypeForDocType(
                (string)($receipt['docType'] ?? '')));
            TicketTemplateRegistry::assertNormalizedLayout($expected, $layout);
        } catch (\InvalidArgumentException $e) {
            throw new \RuntimeException('E_TPL_LAYOUT_INVALID: ' . $e->getMessage());
        }
        $context = $receipt['context'] ?? [];
        if (!is_array($context)) {
            throw new \RuntimeException('E_TPL_LAYOUT_INVALID: context 非对象');
        }
        $rows = TicketV2Renderer::escposRows($layout, $context, $cols, $locale);

        $bytes = "\x1b\x40";      // ESC @ 初始化
        $bytes .= "\x1c\x26";     // FS & 进入中文模式
        foreach ($rows as $ln) {
            if (!empty($ln['image'])) {
                $bytes .= self::imageBytes((string)($layout['image']['path'] ?? ''), $paper, $opts);
                continue;
            }
            $size = (string)($ln['size'] ?? 'normal');
            if ($size === 'large') $bytes .= "\x1d\x21\x11";           // GS ! 倍宽倍高
            elseif ($size === 'small') $bytes .= "\x1b\x4d\x01";       // ESC M 1 小字体
            $align = (string)($ln['a'] ?? 'left');
            $bytes .= ($align === 'center' || $align === 'c') ? "\x1b\x61\x01"
                : (($align === 'right' || $align === 'r') ? "\x1b\x61\x02" : "\x1b\x61\x00");
            $bytes .= self::gb((string)$ln['t']) . "\n";
            if ($size === 'large') $bytes .= "\x1d\x21\x00";
            elseif ($size === 'small') $bytes .= "\x1b\x4d\x00";
        }
        $bytes .= str_repeat("\n", $feed);
        $bytes .= "\x1d\x56\x42\x00";
        return $bytes;
    }

    /**
     * 顶部图片 → ESC/POS GS v 0 光栅指令。
     * 只接受受管相对路径（receipt-assets/<shop>/<hex>.<ext>）；地址逃逸/解码失败抛异常。
     */
    private static function imageBytes(string $path, int $paper, array $opts): string
    {
        $webRoot = (string)($opts['webRoot'] ?? (dirname(__DIR__) . '/web'));
        $full = TicketTemplateRegistry::resolveManagedAsset($webRoot, $path);
        if ($full === null) {
            throw new \RuntimeException('E_TPL_IMAGE_INVALID: 图片不存在或路径非法');
        }
        if (!function_exists('imagecreatefromstring')) {
            throw new \RuntimeException('E_TPL_IMAGE_UNAVAILABLE: 服务端缺少 GD 扩展，无法打印图片');
        }
        $raw = @file_get_contents($full);
        if ($raw === false || $raw === '') {
            throw new \RuntimeException('E_TPL_IMAGE_INVALID: 图片读取失败');
        }
        $src = @imagecreatefromstring($raw);
        if ($src === false) {
            throw new \RuntimeException('E_TPL_IMAGE_INVALID: 图片内容无法解码');
        }
        try {
            $maxW = $paper === 58 ? 384 : 576;
            $w = imagesx($src);
            $h = imagesy($src);
            if ($w <= 0 || $h <= 0) throw new \RuntimeException('E_TPL_IMAGE_INVALID: 图片尺寸非法');
            $scale = min(1.0, $maxW / $w);
            $outW = max(1, (int)round($w * $scale));
            $outH = max(1, (int)round($h * $scale));
            if ($outH > 480) {   // 限高，避免一张 logo 占满整卷
                $scale2 = 480 / $outH;
                $outW = max(1, (int)round($outW * $scale2));
                $outH = 480;
            }
            $canvas = imagecreatetruecolor($outW, $outH);
            imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
            imagecopyresampled($canvas, $src, 0, 0, 0, 0, $outW, $outH, $w, $h);
            $widthBytes = intdiv($outW + 7, 8);
            $raster = '';
            for ($y = 0; $y < $outH; $y++) {
                $row = str_repeat("\x00", $widthBytes);
                for ($x = 0; $x < $outW; $x++) {
                    $rgb = imagecolorat($canvas, $x, $y);
                    $r = ($rgb >> 16) & 0xFF;
                    $g = ($rgb >> 8) & 0xFF;
                    $b = $rgb & 0xFF;
                    $lum = (int)round(0.299 * $r + 0.587 * $g + 0.114 * $b);
                    if ($lum < 160) {
                        $byteIdx = intdiv($x, 8);
                        $bit = 7 - ($x % 8);
                        $row[$byteIdx] = chr(ord($row[$byteIdx]) | (1 << $bit));
                    }
                }
                $raster .= $row;
            }
            imagedestroy($canvas);
            return "\x1b\x61\x01" . "\x1d\x76\x30\x00"
                . chr($widthBytes & 0xFF) . chr(($widthBytes >> 8) & 0xFF)
                . chr($outH & 0xFF) . chr(($outH >> 8) & 0xFF)
                . $raster . "\n";
        } finally {
            imagedestroy($src);
        }
    }

    /** 菜名居左 + 金额居右：菜名放不下时折行续行，菜名与金额均不截断（T-10） */
    private static function pushNameAmount(array &$lines, string $name, string $amount, int $cols): void
    {
        $amountW = self::width($amount);
        $nameCols = max(1, $cols - $amountW - 1);
        $rows = self::wrap($name, $nameCols);
        if (!$rows) $rows = [''];
        $first = array_shift($rows);
        $pad = $cols - self::width($first) - $amountW;
        $lines[] = ['t' => $first . str_repeat(' ', max(1, $pad)) . $amount, 'a' => 'l', 'big' => false];
        foreach ($rows as $t) {
            $lines[] = ['t' => '  ' . $t, 'a' => 'l', 'big' => false];   // 续行缩进 2 列
        }
    }

    /** 显示宽度（中文/全角=2）：mb_strwidth 缺失时按 1 列/字符降级 */
    private static function width(string $text): int
    {
        return function_exists('mb_strwidth') ? mb_strwidth($text, 'UTF-8') : strlen($text);
    }

    /** 按显示宽度折行（中文占 2 列）；$indent 为续行前缀。**不截断**，放不下即换行 */
    private static function wrap(string $text, int $cols, string $indent = ''): array
    {
        $text = trim($text);
        if ($text === '') return [];
        if (!preg_match('//u', $text)) return [trim($text)];           // 非 UTF-8 兜底：整行交出，不裁字
        $chars   = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $indentW = self::width($indent);
        $out     = [];
        $cur     = $indent;
        $curW    = $indentW;
        foreach ($chars as $ch) {
            $cw = self::width($ch);
            if ($curW + $cw > $cols && $curW > $indentW) {
                $out[] = $cur;
                $cur   = $indent;
                $curW  = $indentW;
            }
            $cur  .= $ch;
            $curW += $cw;
        }
        if (trim($cur) !== '') $out[] = $cur;
        return $out;
    }

    /** UTF-8 → GB18030（中文小票机编码），转换失败时原样返回 */
    private static function gb(string $text): string
    {
        $s = @iconv('UTF-8', 'GB18030//IGNORE', $text);
        if ($s === false && function_exists('mb_convert_encoding')) {
            $s = @mb_convert_encoding($text, 'GB18030', 'UTF-8');
        }
        return $s === false || $s === null ? $text : $s;
    }
}
