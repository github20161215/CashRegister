<?php

declare(strict_types=1);

namespace app\print;

require_once __DIR__ . '/TicketTemplateRegistry.php';
require_once __DIR__ . '/ReceiptContext.php';

/**
 * receipt_json 公共生成器（WP-03/R-3.5，C33-06，契约 §6.3 schema，schemaVersion=1）。
 *
 * 单一数据源：Planner 写 local 任务时调用；WP-07 的 ESC/POS 渲染复用同一份
 * items/summary 数据骨架（禁止另起计价逻辑）；M2 侧
 * TblgoodsPrinterTrait::buildReceiptJson() 已改为委托本类（口径只有一份）。
 *
 * 本类必须保持**零外部依赖**（不用 Yii / PDO）：web、console worker 与
 * smoke 探针三处都能独立加载（smoke 进程没有 Yii 容器）。
 *
 * @throws \RuntimeException E_PAYLOAD_INVALID：未知 docType / 订单类缺 orderNo /
 *                          items 为空 / qty<=0 / amount 与等式不符——非法载荷
 *                          整票失败，零出纸（C40-02），禁止静默丢行。
 */
final class ReceiptJsonBuilder
{
    /** §3.1 后厨类（summary 为空数组） */
    public const KITCHEN_TYPES = ['make', 'rush', 'refund', 'cancel', 'transfer', 'start', 'merge', 'table_change'];

    /** 单据类型 → 票面标题（契约 §3.1/§3.2 中文名） */
    private const TITLES = [
        'make' => '制作单', 'rush' => '催菜单', 'refund' => '退菜单', 'cancel' => '撤菜单',
        'transfer' => '转菜单', 'start' => '起菜单', 'merge' => '并台单', 'table_change' => '转台单',
        'settle' => '结账单', 'prebill' => '预结单', 'guest' => '客单',
        'deposit' => '订金收据', 'recharge' => '充值单（储值凭证）',
        'shift' => '交班单', 'storage' => '寄存单（商品寄存凭证）',
    ];

    /** meta 时间项 label 按单据类型对齐（契约 §9.2：催菜=催菜时间 等） */
    private const TIME_LABELS = [
        'make' => '时间', 'rush' => '催菜时间', 'refund' => '退菜时间', 'cancel' => '撤单时间',
        'transfer' => '转菜时间', 'start' => '起菜时间', 'merge' => '并台时间', 'table_change' => '转台时间',
        'settle' => '结账时间', 'prebill' => '预结时间', 'guest' => '时间',
        'deposit' => '订金时间', 'recharge' => '充值时间',
        'shift' => '交班时间', 'storage' => '寄存时间',
    ];

    /** 订单类单据：orderNo 必填（deposit/recharge/shift/storage 走 bizNo，不在此列） */
    public const ORDER_TYPES = [
        'make', 'rush', 'refund', 'cancel', 'transfer', 'start', 'merge', 'table_change',
        'settle', 'prebill', 'guest',
    ];

    /** 无菜品明细的单据（充值/订金/交班/寄存）：items 允许为空 */
    public const ITEMS_OPTIONAL_TYPES = ['recharge', 'deposit', 'shift', 'storage'];

    public static function docTypeTitle(string $docType): string
    {
        return self::TITLES[$docType] ?? '';
    }

    public static function isKitchenType(string $docType): bool
    {
        return in_array($docType, self::KITCHEN_TYPES, true);
    }

    /**
     * @param array $event  打印事件（含 eventType/sourceCode/occurredAt/operatorName，可含 subtitle/footer）
     * @param array $order  订单行（OrderNo/TableNo/pickupNo）
     * @param array $lines  明细行（name/spec/addon/taste/skuName/qty/price|unitPrice[/amount]）
     * @param array $options layout/context/ticketType/shopInfo/imageDataUrl（2026-11-18 V2 打印链路）
     */
    public static function build(array $event, array $order, array $lines, array $options = []): array
    {
        $docType = (string)($event['eventType'] ?? ($event['event_type'] ?? ''));

        // ---- C40-02 硬校验：非法载荷整票失败（抛领域异常，Planner 捕获后标任务 failed，
        //      零出纸），禁止静默丢行/造部分票/未知类型回退 ----
        if (!isset(self::TITLES[$docType])) {
            throw new \RuntimeException('E_PAYLOAD_INVALID: 未知单据类型 docType=' . $docType);
        }
        $orderNo = (string)($order['OrderNo'] ?? ($event['bizRef']['bizNo'] ?? ''));
        if (in_array($docType, self::ORDER_TYPES, true) && $orderNo === '') {
            throw new \RuntimeException('E_PAYLOAD_INVALID: 订单类单据缺少 orderNo（docType=' . $docType . '）');
        }
        if (!$lines && !in_array($docType, self::ITEMS_OPTIONAL_TYPES, true)) {
            throw new \RuntimeException('E_PAYLOAD_INVALID: 明细行 items 为空（docType=' . $docType . '）');
        }

        // ---- 生效版式（可选）：任何结构/解码失败必须整票失败，禁止打印默认票 ----
        $layout = $options['layout'] ?? null;
        $ticketType = (string)($options['ticketType'] ?? TicketTemplateRegistry::templateTypeForDocType($docType));
        if ($layout !== null) {
            try {
                TicketTemplateRegistry::assertNormalizedLayout($ticketType, $layout);
            } catch (\InvalidArgumentException $e) {
                throw new \RuntimeException('E_TPL_LAYOUT_INVALID: 生效模板结构非法（docType=' . $docType . '）');
            }
        }

        $items = [];
        $total = 0.0;
        foreach ($lines as $idx => $l) {
            $qty = (int)($l['qty'] ?? 0);
            if ($qty <= 0) {
                throw new \RuntimeException('E_PAYLOAD_INVALID: 第 ' . $idx . " 行 qty 必须 > 0（got {$qty}），禁止静默丢行");
            }
            $price = round((float)($l['price'] ?? ($l['unitPrice'] ?? 0)), 2);
            $amount = round($price * $qty, 2);            // 字段校验：amount=round(price×qty,2)
            // 入参显式带 amount 时必须与等式一致（C40-02 ④），不一致整票失败
            if (isset($l['amount']) && abs((float)$l['amount'] - $amount) > 0.005) {
                throw new \RuntimeException('E_PAYLOAD_INVALID: 第 ' . $idx . ' 行 amount 与 round(price×qty,2) 不等式'
                    . '（amount=' . $l['amount'] . '，期望=' . $amount . '）');
            }
            $total += $amount;
            $it = [
                'name'   => (string)($l['name'] ?? ($l['product_name'] ?? '')),
                'spec'   => (string)($l['spec'] ?? ''),
                'qty'    => $qty,
                'price'  => $price,
                'amount' => $amount,
            ];
            // 可选补充字段：有值才带（加料/口味/SKU 名/菜品备注）
            foreach (['addon', 'taste', 'skuName'] as $optKey) {
                $v = trim((string)($l[$optKey] ?? ''));
                if ($v !== '') $it[$optKey] = $v;
            }
            $note = trim((string)($l['itemNote'] ?? ($l['note'] ?? '')));
            if ($note !== '') $it['note'] = $note;
            $items[] = $it;
        }

        // 后厨类 summary 为空数组（契约 §6.3），前台类才合计
        $summary = [];
        if (!in_array($docType, self::KITCHEN_TYPES, true)) {
            $summary = [['label' => '合计', 'value' => number_format(round($total, 2), 2, '.', '')]];
        }

        // 无自定义模板的旧固定版式：结账单补充服务费/优惠/应收/支付摘要。
        // 金额只取打印事件里的服务端结账快照，不在此另算计价逻辑。
        $legacyCtx = $options['legacyContext'] ?? null;
        if ($docType === 'settle' && $layout === null && is_array($legacyCtx) && $legacyCtx) {
            $money = static function ($v): string {
                return number_format(round((float)$v, 2), 2, '.', '');
            };
            $rows = [['label' => '合计', 'value' => $money($total)]];
            $fee = $legacyCtx['serviceFee'] ?? '';
            $hasFee = is_numeric($fee) && abs((float)$fee) > 0.001;
            if ($hasFee) {
                $rows[] = ['label' => '服务费', 'value' => $money($fee)];
            }
            $discount = $legacyCtx['discount'] ?? '';
            $hasDiscount = is_numeric($discount) && abs((float)$discount) > 0.001;
            if ($hasDiscount) {
                $rows[] = ['label' => '优惠', 'value' => '-' . $money($discount)];
            }
            $coupon = $legacyCtx['couponDiscount'] ?? '';
            $hasCoupon = is_numeric($coupon) && abs((float)$coupon) > 0.001;
            if ($hasCoupon) {
                $rows[] = ['label' => '券抵扣', 'value' => '-' . $money($coupon)];
            }
            $due = $legacyCtx['amountDue'] ?? '';
            $dueNum = is_numeric($due) ? round((float)$due, 2) : round(
                $total + ($hasFee ? (float)$fee : 0)
                - ($hasDiscount ? (float)$discount : 0)
                - ($hasCoupon ? (float)$coupon : 0), 2);
            if ($hasFee || $hasDiscount || $hasCoupon || abs($dueNum - round($total, 2)) > 0.005) {
                $rows[] = ['label' => '应收', 'value' => $money($dueNum)];
            }
            $payment = trim((string)($legacyCtx['payment'] ?? ''));
            if ($payment !== '') {
                $rows[] = ['label' => '支付', 'value' => $payment];
            }
            $summary = $rows;
        }

        $meta = [];
        $occurredAt = (string)($event['occurredAt'] ?? date('Y-m-d H:i:s'));
        $meta[] = ['label' => self::TIME_LABELS[$docType] ?? '时间', 'value' => $occurredAt];
        $operator = trim((string)($event['operatorName'] ?? ''));
        if ($operator !== '') $meta[] = ['label' => '操作员', 'value' => $operator];
        $reason = trim((string)($event['reason'] ?? ''));
        if ($reason !== '') $meta[] = ['label' => '原因', 'value' => $reason];
        // 转台/并台单：来源桌 → 目标桌必须明确展示。
        // 2026-11-19 修复：只对转台/并台生效；此前以 toTableNo 兜底订单桌号，
        // 导致普通结账单/客单也带出「来源桌(空)/目标桌」两行。
        if (in_array($docType, ['merge', 'table_change'], true)) {
            $fromTableNo = trim((string)($event['fromTableNo'] ?? ''));
            $toTableNo = trim((string)($event['toTableNo'] ?? ($order['TableNo'] ?? '')));
            $meta[] = ['label' => '来源桌', 'value' => $fromTableNo];
            $meta[] = ['label' => '目标桌', 'value' => $toTableNo];
        }

        $out = [
            'schemaVersion' => 1,
            'docType'       => $docType,
            'title'         => self::TITLES[$docType],
            'orderNo'       => $orderNo,
            'tableNo'       => (string)($order['TableNo'] ?? ''),
            'pickupNo'      => (string)($order['pickupNo'] ?? ''),
            'meta'          => $meta,
            'items'         => $items,
            'summary'       => $summary,
        ];
        $subtitle = trim((string)($event['subtitle'] ?? ''));
        if ($subtitle !== '') $out['subtitle'] = $subtitle;
        $footer = trim((string)($event['footer'] ?? ''));
        if ($footer !== '') $out['footer'] = $footer;
        $out['printedAt'] = date('Y-m-d H:i:s');

        // ---- V2 生效版式 + 统一上下文（无自定义模板时不附加，保持旧固定版式）----
        if ($layout !== null) {
            $locale = TicketFieldLabels::normalizeLocale((string)($options['locale'] ?? ''));
            $context = $options['context'] ?? null;
            if (!is_array($context)) {
                $context = ReceiptContext::fromEvent($docType, $event + [
                    'context' => (array)($options['context'] ?? []),
                ], $order, $lines, (array)($options['shopInfo'] ?? []));
            }
            $context = ReceiptContext::finalize($context, $layout);
            $out['ticketType'] = $ticketType;
            $out['locale'] = $locale;
            $out['layout'] = $layout;
            $out['context'] = $context;
            $imageData = (string)($options['imageDataUrl'] ?? '');
            if ($imageData !== '' && !empty($layout['image']['on'])) {
                $out['layout']['image']['dataUrl'] = $imageData;
            }
        }
        return $out;
    }
}
