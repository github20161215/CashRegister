<?php

declare(strict_types=1);

namespace app\print;

require_once __DIR__ . '/TicketTemplateRegistry.php';
require_once __DIR__ . '/TicketFieldLabels.php';
require_once __DIR__ . '/ReceiptContext.php';

/**
 * v2 字段版式的统一语义渲染器（2026-11-18 小票模板 V2 P0）。
 *
 * 预览（PHP 行数组）、ESC/POS（物理行）和 C# GDI 三端必须同源：
 *   · 字段开关/顺序/字号/对齐/隐私语义只在本类定义一次；
 *   · items 子列（数量/单价/小计/序号/名称独占一行/套餐明细）也在本类消费；
 *   · 客单禁止字段在这里兜底剔除（即使版式被注入也不输出）。
 *
 * 本类只做排版，不取业务数据；上下文由 {@see ReceiptContext} 提供。
 * 零外部依赖（不依赖 Yii/PDO），console 测试可直接加载。
 */
final class TicketV2Renderer
{
    /** 字体大小合法值 */
    public const SIZES = ['small', 'normal', 'large'];

    /** 菜品列开关（不是独立行，由 items 行消费） */
    private const ITEM_FLAG_KEYS = [
        'unitPrice', 'qty', 'subtotal', 'itemNote', 'itemNo',
        'itemNameOwnLine', 'qtyUnit', 'qtyBeforePrice', 'comboDetail',
    ];

    /** 单据类型 → 票面标题（与预览/打印保持一致，23 语言） */
    public static function docTitle(string $ticketType, string $docType = '', string $locale = 'zh-CN'): string
    {
        $docType = strtolower(trim($docType));
        if ($ticketType === 'cancel_refund') {
            return TicketFieldLabels::label($docType === 'cancel' ? 'doc_cancel' : 'doc_refund', $locale);
        }
        if ($ticketType === 'settle' && $docType === 'prebill') {
            return TicketFieldLabels::label('doc_prebill', $locale);
        }
        return match ($ticketType) {
            'settle' => TicketFieldLabels::typeName('settle', $locale),
            'guest' => TicketFieldLabels::typeName('guest', $locale),
            'recharge' => TicketFieldLabels::typeName('recharge', $locale),
            'kitchen' => TicketFieldLabels::typeName('kitchen', $locale),
            default => $ticketType,
        };
    }

    /**
     * 预览行（逻辑行，不折行；前端 CSS 负责换行）。
     * @return array<int,array{t:string,a:string,size:string,big:int}>
     */
    public static function rows(array $layout, array $context, string $locale = 'zh-CN'): array
    {
        self::assertLayout($layout);
        $type = (string)$layout['type'];
        $fields = self::sortedFields($layout);
        $flags = self::flags($layout);
        $items = self::items($context);
        $rows = [];
        foreach ($fields as $f) {
            if (empty($f['on'])) continue;
            $k = (string)($f['k'] ?? '');
            $align = self::align($f);
            $size = self::size($f);
            $privacy = !empty($f['privacy']);
            $text = trim((string)($f['text'] ?? ''));

            if ($k === 'items') {
                foreach (self::previewItemRows($items, $flags, $align, $size, $locale) as $line) $rows[] = $line;
                continue;
            }
            if (in_array($k, self::ITEM_FLAG_KEYS, true)) continue;
            if (self::isForbidden($type, $k)) continue;

            $pair = self::fieldValue($k, $text, $context, $type, $privacy, $locale);
            if ($pair === null) continue;
            [$label, $value] = $pair;
            $line = $label !== '' ? $label . ' ' . $value : $value;
            if (trim($line) === '') continue;
            $rows[] = ['t' => $line, 'a' => $align, 'size' => $size, 'big' => $size === 'large' ? 1 : 0];
        }
        return $rows;
    }

    /**
     * ESC/POS 物理行（按显示宽度折行；长文本不截断）。
     * @return array<int,array{t:string,a:string,size:string}>
     */
    public static function escposRows(array $layout, array $context, int $cols, string $locale = 'zh-CN'): array
    {
        self::assertLayout($layout);
        $cols = max(16, $cols);
        $type = (string)$layout['type'];
        $fields = self::sortedFields($layout);
        $flags = self::flags($layout);
        $items = self::items($context);
        $out = [];
        foreach ($fields as $f) {
            if (empty($f['on'])) continue;
            $k = (string)($f['k'] ?? '');
            $align = self::align($f);
            $size = self::size($f);
            $privacy = !empty($f['privacy']);
            $text = trim((string)($f['text'] ?? ''));

            if ($k === 'items') {
                foreach (self::escposItemRows($items, $flags, $align, $size, $cols, $locale) as $line) $out[] = $line;
                continue;
            }
            if (in_array($k, self::ITEM_FLAG_KEYS, true)) continue;
            if (self::isForbidden($type, $k)) continue;
            if ($k === 'image') {
                // 图片由 EscPosRenderer 以光栅指令输出；保留字段顺序位置。
                // 以版式 image.on 为准（上下文可能由外部载荷提供，不能作为唯一依据）。
                if (!empty($layout['image']['on'])) {
                    $out[] = ['t' => '', 'a' => 'center', 'size' => 'normal', 'image' => true];
                }
                continue;
            }

            $pair = self::fieldValue($k, $text, $context, $type, $privacy, $locale);
            if ($pair === null) continue;
            [$label, $value] = $pair;
            $line = $label !== '' ? $label . ' ' . $value : $value;
            if (trim($line) === '') continue;
            foreach (self::wrap($line, self::effectiveCols($cols, $size)) as $t) {
                $out[] = ['t' => $t, 'a' => $align, 'size' => $size];
            }
        }
        return $out;
    }

    /** 校验已归一化 v2 版式；非法直接抛错（打印链路 fail-closed） */
    public static function assertLayout(array $layout): void
    {
        TicketTemplateRegistry::assertNormalizedLayout((string)($layout['type'] ?? ''), $layout);
    }

    /** 字段是否被类型级禁止（客单） */
    public static function isForbidden(string $ticketType, string $key): bool
    {
        return $ticketType === 'guest' && in_array($key, ReceiptContext::GUEST_FORBIDDEN, true);
    }

    /** 按 order 排序（缺省保持原顺序） */
    public static function sortedFields(array $layout): array
    {
        $fields = is_array($layout['fields'] ?? null) ? $layout['fields'] : [];
        usort($fields, static function ($a, $b) {
            $oa = isset($a['order']) ? (int)$a['order'] : PHP_INT_MAX;
            $ob = isset($b['order']) ? (int)$b['order'] : PHP_INT_MAX;
            return $oa <=> $ob;
        });
        return $fields;
    }

    /** 字段开关映射：key => bool */
    public static function flags(array $layout): array
    {
        $flags = [];
        foreach ((array)($layout['fields'] ?? []) as $f) {
            if (is_array($f)) $flags[(string)($f['k'] ?? '')] = !empty($f['on']);
        }
        return $flags;
    }

    // ============================================================
    // 字段取值（唯一语义来源）
    // ============================================================

    /**
     * @return array{0:string,1:string}|null [标签, 值]；空值返回 null（不渲染）
     */
    private static function fieldValue(string $key, string $text, array $ctx,
                                       string $type, bool $privacy,
                                       string $locale = 'zh-CN'): ?array
    {
        $has = static fn(string $k): bool => array_key_exists($k, $ctx)
            && $ctx[$k] !== null && $ctx[$k] !== '';
        $v = static fn(string $k): string => (string)($ctx[$k] ?? '');
        $L = static fn(string $k): string => TicketFieldLabels::label($k, $locale);
        $mask = static function (string $k) use ($ctx, $privacy, $v, $L): string {
            if (!$privacy || !TicketTemplateRegistry::isSensitive($k)) return $v($k);
            if (!empty($ctx['_masked'][$k])) return $v($k);   // 已由 ReceiptContext 脱敏，禁止二次掩码
            return TicketTemplateRegistry::maskField($k, $v($k), true);
        };

        switch ($key) {
            case 'image':
                return $has('image') ? ['', '[' . $L('image') . ']'] : null;
            case 'docType':
                return ['', self::docTitle($type, $v('docType'), $locale)];
            case 'shopName':
                return $has('shopName') ? ['', $v('shopName')] : null;
            case 'subtitle':
                $val = $text !== '' ? $text : $v('subtitle');
                return trim($val) !== '' ? ['', $val] : null;
            case 'pickupNo':
                return $has('pickupNo') ? [$L('pickupNo'), $v('pickupNo')] : null;
            case 'tableNo':
                return $has('tableNo') ? [$L('tableNo'), $v('tableNo')] : null;
            case 'people':
                return (int)($ctx['people'] ?? 0) > 0
                    ? ['', TicketFieldLabels::peopleLine((int)$ctx['people'], $locale)] : null;
            case 'source':
                return $has('source') ? [$L('source'), $v('source')] : null;
            case 'orderNo':
                return $has('orderNo') ? [$L('orderNo'), $v('orderNo')] : null;
            case 'orderTime':
                return $has('orderTime') ? [$L('orderTime'), $v('orderTime')] : null;
            case 'memberCardNo':
                return $has('memberCardNo') ? [$L('memberCardNo'), $mask('memberCardNo')] : null;
            case 'memberFaceNo':
                return $has('memberFaceNo') ? [$L('memberFaceNo'), $mask('memberFaceNo')] : null;
            case 'memberName':
                return $has('memberName') ? [$L('memberName'), $mask('memberName')] : null;
            case 'memberLevel':
                return $has('memberLevel') ? [$L('memberLevel'), $v('memberLevel')] : null;
            case 'memberPhone':
                return $has('memberPhone') ? [$L('memberPhone'), $mask('memberPhone')] : null;
            case 'balance':
                return $has('balance') ? [$L('balance'), $v('balance')] : null;
            case 'points':
                return $has('points') ? [$L('points'), $v('points')] : null;
            case 'receiver':
                return $has('receiver') ? [$L('receiver'), $mask('receiver')] : null;
            case 'receiverPhone':
                return $has('receiverPhone') ? [$L('receiverPhone'), $mask('receiverPhone')] : null;
            case 'deliveryAddress':
                return $has('deliveryAddress') ? [$L('deliveryAddress'), $v('deliveryAddress')] : null;
            case 'deliveryTime':
                return $has('deliveryTime') ? [$L('deliveryTime'), $v('deliveryTime')] : null;
            case 'itemCount':
                $qty = 0;
                foreach (self::items($ctx) as $it) $qty += (int)($it['qty'] ?? 0);
                return $qty > 0 ? ['', TicketFieldLabels::itemCountLine($qty, $locale)] : null;
            case 'total':
                return $has('total') ? [$L('total'), $v('total')] : null;
            case 'discount':
                return $has('discount') && (float)$ctx['discount'] > 0
                    ? [$L('discount'), '-' . $v('discount')] : null;
            case 'couponDiscount':
                return $has('couponDiscount') && (float)$ctx['couponDiscount'] > 0
                    ? [$L('couponDiscount'), '-' . $v('couponDiscount')] : null;
            case 'earnPoints':
                return $has('earnPoints') ? [$L('earnPoints'), $v('earnPoints')] : null;
            case 'amountDue':
                return $has('amountDue') ? [$L('amountDue'), $v('amountDue')] : null;
            case 'payment':
                return $has('payment') ? [$L('payment'), $v('payment')] : null;
            case 'refundTotal':
                return $has('refundTotal') ? [$L('refundTotal'), $v('refundTotal')] : null;
            case 'refundMethod':
                return $has('refundMethod') ? [$L('refundMethod'), $v('refundMethod')] : null;
            case 'rechargeAmount':
                return $has('rechargeAmount') ? [$L('rechargeAmount'), $v('rechargeAmount')] : null;
            case 'giftAmount':
                return $has('giftAmount') ? [$L('giftAmount'), $v('giftAmount')] : null;
            case 'giftPoints':
                return $has('giftPoints') ? [$L('giftPoints'), $v('giftPoints')] : null;
            case 'creditedAmount':
                return $has('creditedAmount') ? [$L('creditedAmount'), $v('creditedAmount')] : null;
            case 'remark':
                return $has('remark') ? [$L('remark'), $v('remark')] : null;
            case 'operatedAt':
                return $has('operatedAt') ? [$L('operatedAt'), $v('operatedAt')] : null;
            case 'operator':
                return $has('operator') ? [$L('operator'), $v('operator')] : null;
            case 'waiter':
                return $has('waiter') ? [$L('waiter'), $v('waiter')] : null;
            case 'contact':
                return $has('contact') ? [$L('contact'), $v('contact')] : null;
            case 'address':
                return $has('address') ? [$L('address'), $v('address')] : null;
            case 'footer':
                $val = $text !== '' ? $text : $v('footer');
                return trim($val) !== '' ? ['', $val] : null;
        }
        return null;
    }

    // ============================================================
    // 菜品行
    // ============================================================

    /** 预览：与旧编辑器预览输出保持一致（单行拼接） */
    private static function previewItemRows(array $items, array $flags, string $align,
                                            string $size, string $locale = 'zh-CN'): array
    {
        $rows = [];
        $showNo = !empty($flags['itemNo']);
        $nameOwnLine = !empty($flags['itemNameOwnLine']);
        $showQty = !empty($flags['qty']);
        $showUnitPrice = !empty($flags['unitPrice']);
        $showSubtotal = !empty($flags['subtotal']);
        $showUnit = !empty($flags['qtyUnit']);
        $qtyFirst = !empty($flags['qtyBeforePrice']);
        $showNote = !empty($flags['itemNote']);
        $showCombo = !empty($flags['comboDetail']);

        $idx = 0;
        foreach ($items as $it) {
            $idx++;
            $name = trim((string)($it['name'] ?? ''));
            if ($name === '') continue;
            $spec = trim((string)($it['spec'] ?? ''));
            $display = ($showNo ? $idx . '. ' : '') . $name . ($spec !== '' ? '（' . $spec . '）' : '');
            $qty = (int)($it['qty'] ?? 0);
            $unit = $showUnit && !empty($it['unit']) ? (string)$it['unit'] : '';
            $qtyText = $showQty ? $qty . ($unit !== '' ? $unit : '') : '';
            $priceText = $showUnitPrice && isset($it['price']) ? (string)$it['price'] : '';
            $amountText = $showSubtotal && isset($it['amount']) ? (string)$it['amount'] : '';

            if ($nameOwnLine) {
                $rows[] = ['t' => $display, 'a' => $align, 'big' => $size === 'large' ? 1 : 0, 'size' => $size];
                $nums = self::numberParts($qtyText, $priceText, $amountText, $qtyFirst, false);
                if ($nums !== []) {
                    $rows[] = ['t' => '  ' . implode('  ', $nums), 'a' => 'right', 'big' => 0, 'size' => 'normal'];
                }
            } else {
                $parts = [$display];
                foreach (self::numberParts($qtyText, $priceText, $amountText, $qtyFirst, true) as $n) $parts[] = $n;
                $rows[] = ['t' => implode('  ', $parts), 'a' => $align, 'big' => $size === 'large' ? 1 : 0, 'size' => $size];
            }
            foreach (self::itemExtras($it, $locale) as $extra) {
                $rows[] = ['t' => '  ' . $extra, 'a' => 'left', 'big' => 0, 'size' => 'small'];
            }
            if ($showNote && trim((string)($it['note'] ?? '')) !== '') {
                $rows[] = ['t' => '  ' . TicketFieldLabels::label('itemNote', $locale) . ': '
                    . trim((string)$it['note']), 'a' => 'left', 'big' => 0, 'size' => 'small'];
            }
            if ($showCombo && !empty($it['comboItems']) && is_array($it['comboItems'])) {
                foreach ($it['comboItems'] as $sub) {
                    $subName = trim((string)(is_array($sub) ? ($sub['name'] ?? '') : $sub));
                    if ($subName !== '') {
                        $rows[] = ['t' => '  - ' . $subName, 'a' => 'left', 'big' => 0, 'size' => 'small'];
                    }
                }
            }
        }
        return $rows;
    }

    /** ESC/POS：名称/规格不截断，数量/单价/小计右对齐，四列不重叠 */
    private static function escposItemRows(array $items, array $flags, string $align,
                                          string $size, int $cols, string $locale = 'zh-CN'): array
    {
        $rows = [];
        $showNo = !empty($flags['itemNo']);
        $nameOwnLine = !empty($flags['itemNameOwnLine']);
        $showQty = !empty($flags['qty']);
        $showUnitPrice = !empty($flags['unitPrice']);
        $showSubtotal = !empty($flags['subtotal']);
        $showUnit = !empty($flags['qtyUnit']);
        $qtyFirst = !empty($flags['qtyBeforePrice']);
        $showNote = !empty($flags['itemNote']);
        $showCombo = !empty($flags['comboDetail']);
        $effCols = self::effectiveCols($cols, $size);

        $idx = 0;
        foreach ($items as $it) {
            $idx++;
            $name = trim((string)($it['name'] ?? ''));
            if ($name === '') continue;
            $spec = trim((string)($it['spec'] ?? ''));
            $display = ($showNo ? $idx . '. ' : '') . $name . ($spec !== '' ? '（' . $spec . '）' : '');
            $qty = (int)($it['qty'] ?? 0);
            $unit = $showUnit && !empty($it['unit']) ? (string)$it['unit'] : '';
            $qtyText = $showQty ? $qty . ($unit !== '' ? $unit : '') : '';
            $priceText = $showUnitPrice && isset($it['price']) ? (string)$it['price'] : '';
            $amountText = $showSubtotal && isset($it['amount']) ? (string)$it['amount'] : '';

            $nums = self::numberParts($qtyText, $priceText, $amountText, $qtyFirst, true, true);
            $numLine = implode(' ', $nums);
            $numW = self::width($numLine);

            if ($nameOwnLine) {
                foreach (self::wrap($display, $effCols) as $t) $rows[] = ['t' => $t, 'a' => $align, 'size' => $size];
                if ($numLine !== '') $rows[] = ['t' => $numLine, 'a' => 'right', 'size' => 'normal'];
            } else {
                $nameCols = $numLine !== '' ? max(1, $effCols - $numW - 1) : $effCols;
                $nameRows = self::wrap($display, $nameCols);
                if (!$nameRows) $nameRows = [''];
                $first = array_shift($nameRows);
                if ($numLine !== '' && self::width($first) <= $nameCols) {
                    $pad = max(1, $effCols - self::width($first) - $numW);
                    $rows[] = ['t' => $first . str_repeat(' ', $pad) . $numLine, 'a' => 'left', 'size' => $size];
                } else {
                    $rows[] = ['t' => $first, 'a' => $align, 'size' => $size];
                    if ($numLine !== '') $rows[] = ['t' => $numLine, 'a' => 'right', 'size' => 'normal'];
                }
                foreach ($nameRows as $t) $rows[] = ['t' => '  ' . $t, 'a' => 'left', 'size' => $size];
            }
            foreach (self::itemExtras($it, $locale) as $extra) {
                foreach (self::wrap($extra, $effCols, '  ') as $t) {
                    $rows[] = ['t' => $t, 'a' => 'left', 'size' => 'small'];
                }
            }
            if ($showNote && trim((string)($it['note'] ?? '')) !== '') {
                $noteLine = TicketFieldLabels::label('itemNote', $locale) . ': ' . trim((string)$it['note']);
                foreach (self::wrap($noteLine, $effCols, '  ') as $t) {
                    $rows[] = ['t' => $t, 'a' => 'left', 'size' => 'small'];
                }
            }
            if ($showCombo && !empty($it['comboItems']) && is_array($it['comboItems'])) {
                foreach ($it['comboItems'] as $sub) {
                    $subName = trim((string)(is_array($sub) ? ($sub['name'] ?? '') : $sub));
                    if ($subName === '') continue;
                    foreach (self::wrap('- ' . $subName, $effCols, '  ') as $t) {
                        $rows[] = ['t' => $t, 'a' => 'left', 'size' => 'small'];
                    }
                }
            }
        }
        return $rows;
    }

    /** 加料/做法：V2 上下文要求打印，始终随菜品输出（长文本由调用方折行） */
    private static function itemExtras(array $it, string $locale = 'zh-CN'): array
    {
        $out = [];
        $addon = trim((string)($it['addon'] ?? ''));
        if ($addon !== '') $out[] = '+ ' . $addon;
        $taste = trim((string)($it['taste'] ?? ''));
        if ($taste !== '') $out[] = TicketFieldLabels::label('taste', $locale) . ': ' . $taste;
        $sku = trim((string)($it['skuName'] ?? ''));
        if ($sku !== '') $out[] = $sku;
        return $out;
    }

    /** 数字列（数量、单价、小计）；ESC/POS 用 @/x 前缀保持可读 */
    private static function numberParts(string $qtyText, string $priceText, string $amountText,
                                        bool $qtyFirst, bool $prefixQty, bool $escpos = false): array
    {
        $nums = [];
        $pushQty = static function () use (&$nums, $qtyText, $prefixQty, $escpos): void {
            if ($qtyText === '') return;
            $nums[] = ($prefixQty || $escpos) ? 'x' . $qtyText : $qtyText;
        };
        $pushPrice = static function () use (&$nums, $priceText): void {
            if ($priceText === '') return;
            $nums[] = '@' . $priceText;
        };
        if ($qtyFirst) { $pushQty(); $pushPrice(); }
        else { $pushPrice(); $pushQty(); }
        if ($amountText !== '') $nums[] = $amountText;
        return $nums;
    }

    // ============================================================
    // 基础
    // ============================================================

    private static function items(array $ctx): array
    {
        return is_array($ctx['items'] ?? null) ? $ctx['items'] : [];
    }

    private static function align(array $field): string
    {
        $a = (string)($field['align'] ?? 'left');
        return in_array($a, ['left', 'center', 'right'], true) ? $a : 'left';
    }

    private static function size(array $field): string
    {
        $s = (string)($field['fontSize'] ?? 'normal');
        return in_array($s, self::SIZES, true) ? $s : 'normal';
    }

    /** 大号字在 ESC/POS 是倍宽，可用列数减半 */
    private static function effectiveCols(int $cols, string $size): int
    {
        return $size === 'large' ? max(8, intdiv($cols, 2)) : $cols;
    }

    /** 显示宽度（中文/全角=2） */
    public static function width(string $text): int
    {
        return function_exists('mb_strwidth') ? mb_strwidth($text, 'UTF-8') : strlen($text);
    }

    /** 按显示宽度折行（中文占 2 列），不截断 */
    public static function wrap(string $text, int $cols, string $indent = ''): array
    {
        $text = trim($text);
        if ($text === '') return [];
        if (!preg_match('//u', $text)) return [trim($text)];
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $indentW = self::width($indent);
        $out = [];
        $cur = $indent;
        $curW = $indentW;
        foreach ($chars as $ch) {
            $cw = self::width($ch);
            if ($curW + $cw > $cols && $curW > $indentW) {
                $out[] = $cur;
                $cur = $indent;
                $curW = $indentW;
            }
            $cur .= $ch;
            $curW += $cw;
        }
        if (trim($cur) !== '') $out[] = $cur;
        return $out;
    }
}
