<?php

declare(strict_types=1);

namespace app\print;

require_once __DIR__ . '/TicketTemplateRegistry.php';

/**
 * 统一票据上下文（2026-11-18 小票模板 V2 P0）。
 *
 * 字段键与 {@see TicketTemplateRegistry} 完全一致，禁止再维护第三套名称。
 * PHP 预览、ESC/POS、GDI（C# ReceiptContextDto）和 local 打印载荷共用这份
 * 数据结构；隐私字段在这里一次性脱敏，下游渲染不再二次脱敏（防重复掩码）。
 *
 * 零外部依赖：console worker / smoke / web 均可直接加载。
 */
final class ReceiptContext
{
    /** 客单禁止出现的字段（即使被注入版式也不得输出） */
    public const GUEST_FORBIDDEN = [
        'orderNo', 'total', 'discount', 'couponDiscount', 'earnPoints', 'amountDue',
        'payment', 'balance', 'points', 'refundTotal', 'refundMethod',
        'rechargeAmount', 'giftAmount', 'giftPoints', 'creditedAmount',
    ];

    /** 空上下文骨架（键 = 注册表字段键） */
    public static function blank(): array
    {
        $out = [];
        foreach ([
            'type', 'docType', 'shopName', 'subtitle', 'pickupNo', 'tableNo', 'people',
            'source', 'orderNo', 'orderTime',
            'memberCardNo', 'memberFaceNo', 'memberName', 'memberLevel', 'memberPhone',
            'balance', 'points', 'receiver', 'receiverPhone', 'deliveryAddress', 'deliveryTime',
            'total', 'discount', 'couponDiscount', 'earnPoints', 'amountDue', 'payment',
            'refundTotal', 'refundMethod', 'rechargeAmount', 'giftAmount', 'giftPoints',
            'creditedAmount', 'remark', 'operatedAt', 'operator', 'waiter', 'contact',
            'address', 'footer', 'image',
        ] as $k) {
            $out[$k] = '';
        }
        $out['people'] = 0;
        $out['items'] = [];
        $out['_masked'] = [];
        $out['masked'] = [];
        return $out;
    }

    /** 事件类型/别名 → 模板类型键（全链路唯一映射） */
    public static function ticketType(string $docType): string
    {
        return TicketTemplateRegistry::templateTypeForDocType($docType);
    }

    /** 打印事件 payload → 统一上下文 */
    public static function fromEvent(string $docType, array $payload, array $order, array $lines,
                                     array $extra = []): array
    {
        $ctx = self::blank();
        $ticketType = self::ticketType($docType);
        $ctx['type'] = $ticketType;
        $ctx['docType'] = $docType;
        $ctx['shopName'] = (string)($extra['shopName'] ?? '');
        $ctx['address'] = (string)($extra['address'] ?? '');
        $ctx['contact'] = (string)($extra['contact'] ?? '');
        $ctx['subtitle'] = (string)($payload['subtitle'] ?? ($extra['subtitle'] ?? ''));
        $ctx['orderNo'] = (string)($order['OrderNo'] ?? ($payload['bizRef']['bizNo'] ?? ''));
        $ctx['tableNo'] = (string)($order['TableNo'] ?? ($payload['bizRef']['tableNo'] ?? ''));
        $ctx['pickupNo'] = (string)($order['pickupNo'] ?? ($payload['pickupNo'] ?? ''));
        $ctx['people'] = (int)($payload['people'] ?? 0);
        $ctx['source'] = self::sourceLabel((string)($payload['sourceCode'] ?? ''));
        $ctx['orderTime'] = (string)($payload['orderTime'] ?? ($payload['bizRef']['orderTime'] ?? ''));
        $ctx['operatedAt'] = (string)($payload['occurredAt'] ?? date('Y-m-d H:i:s'));
        $ctx['operator'] = (string)($payload['operatorName'] ?? '');
        $ctx['waiter'] = (string)($payload['waiterName'] ?? '');
        $ctx['remark'] = (string)($payload['reason'] ?? ($payload['remark'] ?? ''));
        $ctx['footer'] = (string)($payload['footer'] ?? '');
        $ctx['items'] = self::itemsFromLines($lines);

        // 业务快照（收银端/服务端显式传入，优先于从明细推算）
        foreach ((array)($payload['context'] ?? []) as $k => $v) {
            // type/docType 以事件为准，禁止业务快照覆盖单据类型
            if (in_array($k, ['items', '_masked', 'masked', 'type', 'docType'], true)) continue;
            if (array_key_exists($k, $ctx)) $ctx[$k] = $v;
        }
        foreach (['memberCardNo', 'memberFaceNo', 'memberName', 'memberLevel', 'memberPhone',
                  'balance', 'points', 'receiver', 'receiverPhone', 'deliveryAddress',
                  'deliveryTime', 'total', 'discount', 'couponDiscount', 'earnPoints',
                  'amountDue', 'payment', 'refundTotal', 'refundMethod', 'rechargeAmount',
                  'giftAmount', 'giftPoints', 'creditedAmount'] as $k) {
            if (!array_key_exists($k, $payload)) continue;
            if ($payload[$k] !== null && $payload[$k] !== '') $ctx[$k] = $payload[$k];
        }

        // 退款/撤单：事件本身不带金额时按明细合计（只是票面展示，不参与资金计算）
        if ($ticketType === 'cancel_refund' && self::isBlank($ctx['refundTotal'])) {
            $sum = 0.0;
            foreach ($ctx['items'] as $it) $sum += (float)($it['amount'] ?? 0);
            if ($sum > 0) $ctx['refundTotal'] = number_format(round($sum, 2), 2, '.', '');
        }
        if ($ticketType === 'cancel_refund' && self::isBlank($ctx['refundMethod'])) {
            $fund = (string)($payload['fundMode'] ?? '');
            if ($fund !== '') $ctx['refundMethod'] = self::fundModeLabel($fund);
        }
        if ($ticketType === 'recharge') {
            if (self::isBlank($ctx['rechargeAmount'])) $ctx['rechargeAmount'] = self::money($payload['amount'] ?? 0);
            if (self::isBlank($ctx['creditedAmount'])) {
                $ctx['creditedAmount'] = self::money((float)($payload['amount'] ?? 0) + (float)($payload['gift'] ?? 0));
            }
            if (self::isBlank($ctx['giftAmount'])) $ctx['giftAmount'] = self::money($payload['gift'] ?? 0);
            if (self::isBlank($ctx['giftPoints'])) $ctx['giftPoints'] = (string)($payload['giftPoints'] ?? '');
            if (self::isBlank($ctx['payment']) && (string)($payload['payMethod'] ?? '') !== '') {
                $ctx['payment'] = (string)$payload['payMethod'] . ' ' . self::money($payload['amount'] ?? 0);
            }
        }
        if ($ticketType === 'settle') {
            if (self::isBlank($ctx['total'])) $ctx['total'] = self::money($payload['total'] ?? 0);
            if (self::isBlank($ctx['amountDue'])) {
                $ctx['amountDue'] = self::money($payload['amountDue'] ?? ($payload['total'] ?? 0));
            }
        }
        // 金额字段统一两位小数（业务快照可能传数字 42，票面必须显示 42.00）
        foreach (['balance', 'total', 'discount', 'couponDiscount', 'amountDue',
                  'refundTotal', 'rechargeAmount', 'giftAmount', 'creditedAmount'] as $k) {
            if (!self::isBlank($ctx[$k] ?? '') && is_numeric($ctx[$k])) {
                $ctx[$k] = self::money($ctx[$k]);
            }
        }
        return $ctx;
    }

    /** 收银端 snapshot（例如充值结果）→ 统一上下文 */
    public static function fromSnapshot(string $docType, array $snapshot): array
    {
        $ctx = self::blank();
        $ctx['type'] = self::ticketType($docType);
        $ctx['docType'] = $snapshot['docType'] ?? $docType;
        foreach ($snapshot as $k => $v) {
            if (array_key_exists($k, $ctx) && $k !== 'items' && $k !== '_masked') $ctx[$k] = $v;
        }
        if (!empty($snapshot['items']) && is_array($snapshot['items'])) {
            $ctx['items'] = self::itemsFromLines($snapshot['items']);
        }
        return $ctx;
    }

    /**
     * 按版式应用隐私脱敏并做类型级裁剪（客单永不出现订单号/金额/支付）。
     * 返回的上下文即最终展示值，下游渲染不得再次 mask（防二次掩码）。
     */
    public static function finalize(array $ctx, array $layout): array
    {
        $type = (string)($layout['type'] ?? ($ctx['type'] ?? ''));
        $ctx['type'] = $type;
        // 幂等：已脱敏字段不得二次掩码（预览→打印/服务端→C# 共用同一上下文）
        $alreadyMasked = is_array($ctx['_masked'] ?? null) ? $ctx['_masked'] : [];
        $ctx['_masked'] = $alreadyMasked;
        foreach ((array)($layout['fields'] ?? []) as $f) {
            if (!is_array($f) || empty($f['privacy'])) continue;
            $k = (string)($f['k'] ?? '');
            if (!TicketTemplateRegistry::isSensitive($k)) continue;
            if (!empty($alreadyMasked[$k])) continue;
            if (!array_key_exists($k, $ctx) || $ctx[$k] === '' || $ctx[$k] === null) continue;
            $ctx[$k] = TicketTemplateRegistry::maskField($k, (string)$ctx[$k], true);
            $ctx['_masked'][$k] = true;
        }
        if ($type === 'guest') {
            foreach (self::GUEST_FORBIDDEN as $k) {
                $ctx[$k] = '';
            }
            foreach ($ctx['items'] as &$it) {
                unset($it['price'], $it['amount'], $it['unitPrice']);
            }
            unset($it);
        }
        $ctx['image'] = (string)(($layout['image']['path'] ?? '') ?: '');
        $ctx['masked'] = array_keys($ctx['_masked']);
        return $ctx;
    }

    /** 明细行 → 上下文 items（字段键与注册表 items 语义一致） */
    public static function itemsFromLines(array $lines): array
    {
        $out = [];
        foreach ($lines as $l) {
            if (!is_array($l)) continue;
            $name = trim((string)($l['name'] ?? ($l['product_name'] ?? '')));
            if ($name === '') continue;
            $qty = (int)($l['qty'] ?? 0);
            if ($qty <= 0) $qty = 1;
            $price = round((float)($l['price'] ?? ($l['unitPrice'] ?? 0)), 2);
            $amount = round((float)($l['amount'] ?? ($price * $qty)), 2);
            $it = [
                'name' => $name,
                'qty' => $qty,
                'spec' => trim((string)($l['spec'] ?? '')),
                'unit' => trim((string)($l['unit'] ?? '')),
                'price' => number_format($price, 2, '.', ''),
                'amount' => number_format($amount, 2, '.', ''),
                'note' => trim((string)($l['itemNote'] ?? ($l['note'] ?? ''))),
                'comboItems' => [],
            ];
            $extras = [];
            foreach ([
                'addon' => (string)($l['addon'] ?? ''),
                'taste' => (string)($l['taste'] ?? ''),
                'skuName' => (string)($l['skuName'] ?? ''),
            ] as $k => $v) {
                $v = trim($v);
                if ($v !== '') { $it[$k] = $v; $extras[] = $v; }
            }
            foreach ((array)($l['comboItems'] ?? []) as $sub) {
                $sn = trim((string)(is_array($sub) ? ($sub['name'] ?? '') : $sub));
                if ($sn !== '') $it['comboItems'][] = ['name' => $sn];
            }
            $out[] = $it;
        }
        return $out;
    }

    /** 上下文是否为空值 */
    private static function isBlank($v): bool
    {
        return $v === null || $v === '' || (is_string($v) && trim($v) === '');
    }

    private static function money($n): string
    {
        return number_format(round((float)$n, 2), 2, '.', '');
    }

    /** 打印来源代码 → 中文展示名 */
    private static function sourceLabel(string $code): string
    {
        $map = [
            'pos' => '收银台', 'cashier' => '收银台', 'h5' => '扫码点餐',
            'waiter' => '点餐宝', 'kds' => 'KDS', 'mobile' => '手机点餐',
            'wechat' => '微信小程序', 'unknown' => '',
        ];
        $c = strtolower(trim($code));
        return $map[$c] ?? $code;
    }

    /** 退款资金方式 */
    private static function fundModeLabel(string $mode): string
    {
        $map = ['cash' => '退现金', 'balance' => '转储值', 'original' => '原路退回'];
        return $map[strtolower(trim($mode))] ?? $mode;
    }
}
