<?php

declare(strict_types=1);

namespace app\services\order;

use yii\db\Connection;

require_once dirname(__DIR__, 2) . '/print/FrontDocTypes.php';

/**
 * 订单冲减统一服务：进行中退菜、未结账撤单、结账后整单/部分退款。
 *
 * 三条入口共享同一套口径：
 *   effectiveQty = qty - return_qty - refunded_qty
 *   - 库存只按本次实际退/撤数量回补，禁止使用原始 qty 重复回库；
 *   - KDS 的 return_qty 按累计退/退款数量同步，部分退菜不隐藏整票；
 *   - 退/撤打印事件、业务写库、幂等快照、操作日志在同一事务内完成；
 *   - 客户端 clientActionId 相同且载荷一致时原样返回首次响应快照。
 *
 * 部分退款的金额分摊（结账后）：
 *   退款金额以「累计实收 amount+balance_used」为上限，先扣除已退款金额；
 *   本次退款金额按各订单行「剩余可退数量 × 单价」的权重在全部剩余行中分摊，
 *   分摊采用分为单位的最大余数法，保证多行合计与本次应退金额完全相等。
 *   全退（本次覆盖所有剩余可退数量）时直接退剩余实收，不做比例猜测。
 *   活动/会员/优惠券/服务费已经体现在实收合计中，因此按实收净额分摊，
 *   不会把折扣或服务费重复退给顾客。
 */
final class OrderReversalService
{
    /** @var Connection */
    private $db;
    /** @var string */
    private $shopCode;
    /** @var string */
    private $opNo;
    /** @var string */
    private $opName;
    /** @var string */
    private $device;
    /** @var string */
    private $sourceCode;
    /** @var string 打印事件界面语言（23 语言标签） */
    private $locale;
    /** @var array<int,string>|null */
    private $specNameMap;
    /** @var array<int,string>|null */
    private $addonNameMap;

    public function __construct(
        Connection $db,
        string $shopCode,
        string $opNo = '',
        string $opName = '',
        string $device = '收银端',
        string $sourceCode = 'pos',
        string $locale = 'zh-CN'
    ) {
        $this->db = $db;
        $this->shopCode = $shopCode;
        $this->opNo = $opNo;
        $this->opName = $opName !== '' ? $opName : $opNo;
        $this->device = $device;
        $this->sourceCode = $sourceCode;
        $this->locale = $locale;
    }

    /**
     * 进行中订单退菜。
     *
     * @param array $lines [['itemId'=>int,'qty'=>int], ...]
     */
    public function returnItems(
        int $orderId,
        array $lines,
        string $reason,
        string $clientActionId = '',
        string $payloadHash = ''
    ): array {
        $clientActionId = trim($clientActionId);
        $hit = $this->guard($clientActionId, 'order-item-return', $payloadHash);
        if ($hit !== null) return $hit;

        $reason = mb_substr(trim($reason) !== '' ? trim($reason) : '顾客改单', 0, 100);
        $tx = $this->db->beginTransaction();
        try {
            $order = $this->lockOrder($orderId);
            if (!$order) throw new ReversalException('E_ORDER_NOT_FOUND', '订单不存在');
            if ((string)$order['Status'] !== '进行中') {
                throw new ReversalException('E_ORDER_STATUS', '订单已结束（' . $order['Status'] . '），不能退菜');
            }

            $want = $this->normalizeLines($lines);
            $itemRows = $this->lockOrderItems($orderId);
            $itemMap = [];
            foreach ($itemRows as $it) $itemMap[(int)$it['id']] = $it;

            $qtyByItem = [];
            $stockLines = [];
            $printLines = [];
            $newAmount = 0.0;
            $newQty = 0;
            $dishMap = [];

            foreach ($want as $itemId => $qty) {
                if (!isset($itemMap[$itemId])) {
                    throw new ReversalException('E_ITEM_NOT_FOUND', '菜品行不存在或不属于该订单');
                }
                $it = $itemMap[$itemId];
                $eff = max(0, (int)$it['qty'] - (int)$it['return_qty'] - (int)$it['refunded_qty']);
                $returnable = $eff - max(0, (int)$it['served_qty']);
                if ($returnable <= 0) {
                    throw new ReversalException('E_RETURN_LIMIT',
                        '「' . $it['product_name'] . '」已上桌或已退完，不可退菜');
                }
                if ($qty > $returnable) {
                    throw new ReversalException('E_RETURN_LIMIT',
                        '「' . $it['product_name'] . '」最多可退 ' . $returnable . ' 份');
                }
                $qtyByItem[$itemId] = $qty;
            }

            $now = date('Y-m-d H:i:s');
            foreach ($qtyByItem as $itemId => $qty) {
                $it = $itemMap[$itemId];
                $newReturn = (int)$it['return_qty'] + $qty;
                $this->db->createCommand()->update('tbl_order_items',
                    ['return_qty' => $newReturn], ['id' => $itemId])->execute();
                $itemMap[$itemId]['return_qty'] = $newReturn;

                $stockLines[] = [
                    'product_id' => (int)$it['product_id'],
                    'sku_id'     => (int)$it['sku_id'],
                    'qty'        => $qty,
                    'price'      => (float)$it['price'],
                ];
                $printLines[] = $this->printLine($it, $qty);
            }

            // 订单金额/件数/菜品数/Dishes 与桌台同步（与下单、旧退菜口径一致）
            foreach ($itemMap as $it) {
                $eff = max(0, (int)$it['qty'] - (int)$it['return_qty'] - (int)$it['refunded_qty']);
                $newAmount += (float)$it['price'] * $eff;
                if ((int)$it['combo_id'] === 0 || (float)$it['price'] > 0) $newQty += $eff;
                if ($eff > 0) {
                    $nm = (string)$it['product_name'];
                    $key = $nm . '|' . round((float)$it['price'], 2);
                    if (!isset($dishMap[$key])) {
                        $dishMap[$key] = ['name' => $nm, 'price' => round((float)$it['price'], 2), 'qty' => 0];
                    }
                    $dishMap[$key]['qty'] += $eff;
                }
            }
            $newAmount = round($newAmount, 2);
            $dishes = array_values($dishMap);
            $this->db->createCommand()->update('tbl_orders', [
                'Amount' => $newAmount,
                'Subtotal' => $newAmount,
                'QtyCount' => $newQty,
                'ItemCount' => count($dishes),
                'Dishes' => json_encode($dishes, JSON_UNESCAPED_UNICODE),
            ], ['Id' => $orderId, 'shop_code' => $this->shopCode])->execute();
            $this->syncTable($orderId, $newAmount, $newQty);

            $this->stockReturn($stockLines, 'TH-' . (string)$order['OrderNo']);

            // KDS：累计 return_qty，部分退菜保留剩余卡片
            $this->syncKdsItems($itemMap, $qtyByItem, $reason);

            // B5-11：退菜事件幂等键绑定门店+订单+阶段(return)+配置版本。
            $this->appendPrintEventForOrder($order, $printLines, 'refund', $reason,
                $clientActionId, 'return-rev', (int)$order['Id']);

            $names = [];
            foreach ($qtyByItem as $itemId => $qty) {
                $names[] = (string)$itemMap[$itemId]['product_name'] . ' × ' . $qty;
            }
            $response = [
                'code' => 200,
                'success' => true,
                'message' => '已退「' . implode('、', $names) . '」',
                'data' => [
                    'orderId' => $orderId,
                    'orderAmount' => $newAmount,
                    'items' => $this->refundedItemData($itemMap, $qtyByItem),
                ],
            ];
            $this->logOp('退菜', (string)$order['OrderNo'], '退 ' . implode('、', $names)
                . '，原因：' . $reason . '，订单金额 → ¥' . number_format($newAmount, 2), 'danger');
            $this->record($clientActionId, 'order-item-return', $payloadHash, $response);
            $tx->commit();
            return $response;
        } catch (\Throwable $e) {
            if ($tx->isActive) $tx->rollBack();
            throw $this->wrap($e);
        }
    }

    /**
     * 未结账整单撤单（含并台组）。
     */
    public function cancelOrder(
        int $orderId,
        int $tableId,
        string $reason,
        string $clientActionId = '',
        string $payloadHash = '',
        array $auditContext = []
    ): array {
        $clientActionId = trim($clientActionId);
        $hit = $this->guard($clientActionId, 'table-order-cancel', $payloadHash);
        if ($hit !== null) return $hit;

        $reason = trim($reason);
        if (mb_strlen($reason) < 2 || mb_strlen($reason) > 100) {
            throw new ReversalException('E_CANCEL_REASON_REQUIRED', '请填写 2-100 字的撤单原因');
        }
        $cancelBatchId = bin2hex(random_bytes(16));
        $auditOperatorRole = (string)($auditContext['operator_role'] ?? '');
        $auditPasswordRequired = !empty($auditContext['password_required']) ? 1 : 0;
        $auditPasswordVerified = !empty($auditContext['password_verified']) ? 1 : 0;
        $auditRequestIp = mb_substr((string)($auditContext['request_ip'] ?? ''), 0, 45);

        $tx = $this->db->beginTransaction();
        try {
            $root = $this->lockOrder($orderId);
            if (!$root) throw new ReversalException('E_ORDER_NOT_FOUND', '订单不存在');
            if ((string)$root['Status'] !== '进行中') {
                throw new ReversalException('E_ORDER_STATUS',
                    '只有「进行中」的订单可以撤台（当前：' . $root['Status'] . '）');
            }

            $rootId = (int)($root['merged_into_id'] ?? 0) > 0 ? (int)$root['merged_into_id'] : (int)$root['Id'];
            $ids = [$rootId];
            foreach ($this->db->createCommand(
                "SELECT Id FROM tbl_orders WHERE shop_code = :c AND merged_into_id = :r AND Status = '进行中' FOR UPDATE",
                [':c' => $this->shopCode, ':r' => $rootId])->queryAll() as $g) {
                $ids[] = (int)$g['Id'];
            }
            $ids = array_values(array_unique($ids));
            sort($ids);

            $orders = [];
            foreach ($ids as $oid) {
                $o = $oid === (int)$root['Id'] ? $root : $this->lockOrder($oid);
                if (!$o || (string)$o['Status'] !== '进行中') continue;
                $orders[$oid] = $o;
            }

            $now = date('Y-m-d H:i:s');
            $totalAmount = 0.0;
            $eventCount = 0;
            foreach ($orders as $oid => $o) {
                $totalAmount += (float)$o['Amount'];
                $items = $this->lockOrderItems($oid);
                $qtyByItem = [];
                $stockLines = [];
                $printLines = [];
                $itemsSnapshot = [];
                foreach ($items as $it) {
                    $eff = max(0, (int)$it['qty'] - (int)$it['return_qty'] - (int)$it['refunded_qty']);
                    // 未退数量才回库；已退过的部分绝不能按原 qty 再回一次。
                    if ($eff > 0) {
                        $stockLines[] = [
                            'product_id' => (int)$it['product_id'],
                            'sku_id'     => (int)$it['sku_id'],
                            'qty'        => $eff,
                            'price'      => (float)$it['price'],
                        ];
                        $printLines[] = $this->printLine($it, $eff);
                        // 审计快照只记录撤单前仍有效的菜品行（已退完的不计入）。
                        $itemsSnapshot[] = [
                            'itemId'    => (int)$it['id'],
                            'productId' => (int)$it['product_id'],
                            'name'      => (string)$it['product_name'],
                            'spec'      => (string)$it['spec'],
                            'qty'       => $eff,
                            'price'     => round((float)$it['price'], 2),
                            'amount'    => round((float)$it['price'] * $eff, 2),
                        ];
                    }
                    $qtyByItem[(int)$it['id']] = $eff;
                    // 撤单后该行不应再被任何退款/撤单流程回库。
                    $this->db->createCommand()->update('tbl_order_items',
                        ['return_qty' => (int)$it['qty']], ['id' => (int)$it['id']])->execute();
                }

                $this->db->createCommand()->update('tbl_orders',
                    ['Status' => '已作废', 'Remark' => $reason],
                    ['Id' => $oid, 'shop_code' => $this->shopCode])->execute();

                // 结构化审计：与订单作废/库存/桌台/KDS/打印在同一事务内；
                // 写入失败抛异常 → 外层回滚整单撤单（fail-closed）。
                $tblRow = $this->db->createCommand(
                    'SELECT Id, TableNo FROM tbl_tables
                      WHERE shop_code = :c AND OrderId = :o ORDER BY Id ASC LIMIT 1',
                    [':c' => $this->shopCode, ':o' => $oid])->queryOne();
                $auditTableId = $tblRow ? (int)$tblRow['Id'] : 0;
                $auditTableNo = $tblRow ? (string)$tblRow['TableNo'] : (string)$o['TableNo'];
                // 有真实桌台记录即桌台单；否则按订单桌号判断（空/0000 = 直接点餐）
                $orderMode = (!empty($tblRow) || ($auditTableNo !== '' && $auditTableNo !== '0000'))
                    ? 'table' : 'quick';
                try {
                    $this->db->createCommand()->insert('tbl_order_cancel_audits', [
                        'shop_code'          => $this->shopCode,
                        'cancel_batch_id'    => $cancelBatchId,
                        'order_id'           => $oid,
                        'order_no'           => mb_substr((string)$o['OrderNo'], 0, 100),
                        'order_mode'         => $orderMode,
                        'table_id'           => $auditTableId,
                        'table_no'           => mb_substr($auditTableNo, 0, 100),
                        'operator_no'        => mb_substr((string)$this->opNo, 0, 50),
                        'operator_name'      => mb_substr((string)$this->opName, 0, 50),
                        'operator_role'      => mb_substr($auditOperatorRole, 0, 20),
                        'device'             => mb_substr((string)$this->device, 0, 40),
                        'reason'             => mb_substr($reason, 0, 100),
                        'items_snapshot'     => json_encode($itemsSnapshot, JSON_UNESCAPED_UNICODE),
                        'item_count'         => count($itemsSnapshot),
                        'total_amount'       => round((float)$o['Amount'], 2),
                        'password_required'  => $auditPasswordRequired,
                        'password_verified'  => $auditPasswordVerified,
                        'client_action_id'   => mb_substr($clientActionId, 0, 64),
                        'canceled_at'        => $now,
                        'request_ip'         => $auditRequestIp,
                    ])->execute();
                } catch (\Throwable $e) {
                    throw new ReversalException('E_CANCEL_AUDIT_FAILED',
                        '撤单审计写入失败，撤单已回滚', 500);
                }

                if ($stockLines) {
                    $this->stockReturn($stockLines, 'CX-' . (string)$o['OrderNo']);
                }
                // KDS 票整票关闭：return_qty 拉满，订单状态也会让 poll 不再下发
                $this->closeKdsOrder($oid, $reason);
                $this->db->createCommand(
                    'DELETE FROM tbl_pickups WHERE shop_code = :c AND order_id = :o',
                    [':c' => $this->shopCode, ':o' => $oid])->execute();

                if ($printLines) {
                    $this->appendPrintEventForOrder($o, $printLines, 'cancel', $reason,
                        $clientActionId, 'return-can', $oid);
                    $eventCount++;
                }
                $this->logOp('撤单', (string)$o['OrderNo'],
                    '作废订单，原因：' . $reason . '，合计 ¥' . number_format((float)$o['Amount'], 2), 'danger');
            }

            $this->releaseTables($ids, $tableId);

            $response = [
                'code' => 200,
                'success' => true,
                'message' => trim((string)$root['TableNo']) === '' || trim((string)$root['TableNo']) === '0000'
                    ? '订单已取消' : '已撤台，订单已作废',
                'data' => [
                    'orderIds' => array_values(array_map('intval', array_keys($orders))),
                    'totalAmount' => round($totalAmount, 2),
                    'printEvents' => $eventCount,
                ],
            ];
            $this->record($clientActionId, 'table-order-cancel', $payloadHash, $response);
            $tx->commit();
            return $response;
        } catch (\Throwable $e) {
            if ($tx->isActive) $tx->rollBack();
            throw $this->wrap($e);
        }
    }

    /**
     * 结账后整单/部分退款。
     *
     * @param array $lines [['itemId'=>int,'qty'=>int], ...]；空数组=整单退款
     */
    public function refundOrder(
        int $orderId,
        array $lines,
        string $reason,
        string $reasonText = '',
        string $fundMode = 'cash',
        string $remark = '',
        string $clientActionId = '',
        string $payloadHash = '',
        int $refundId = 0,
        string $approvedNo = '',
        string $approvedName = ''
    ): array {
        $clientActionId = trim($clientActionId);
        $hit = $this->guard($clientActionId, 'pos-order-refund', $payloadHash);
        if ($hit !== null) return $hit;

        $reason = mb_substr(trim($reason), 0, 20);
        $reasonText = mb_substr(trim($reasonText), 0, 200);
        if ($reason === '') $reason = '其它';
        if (!in_array($fundMode, ['origin', 'cash', 'balance'], true)) $fundMode = 'cash';
        if ($fundMode === 'origin') {
            throw new ReversalException('E_ORIGIN_REFUND_UNAVAILABLE',
                '原路退回尚未接入支付渠道，请改用现金/人工退款或转储值');
        }
        $remark = mb_substr(trim($remark), 0, 200);

        $tx = $this->db->beginTransaction();
        try {
            $order = $this->lockOrder($orderId);
            if (!$order) throw new ReversalException('E_ORDER_NOT_FOUND', '订单不存在');
            if (!in_array((string)$order['Status'], ['已结账'], true)) {
                throw new ReversalException('E_ORDER_STATUS',
                    '仅已结账订单可以退单（当前：' . $order['Status'] . '）');
            }

            $items = $this->lockOrderItems($orderId);
            if (!$items) throw new ReversalException('E_NO_ITEMS', '订单没有菜品明细，无法退单');
            $itemMap = [];
            $refundable = [];
            $totalRemainingWeight = 0.0;
            foreach ($items as $it) {
                $id = (int)$it['id'];
                $itemMap[$id] = $it;
                $left = max(0, (int)$it['qty'] - (int)$it['return_qty'] - (int)$it['refunded_qty']);
                if ($left > 0) {
                    $refundable[$id] = $left;
                    $totalRemainingWeight += (float)$it['price'] * $left;
                }
            }
            if (!$refundable) throw new ReversalException('E_REFUND_EMPTY', '该订单已无可退菜品');

            $want = $lines ? $this->normalizeLines($lines) : $refundable;
            $qtyByItem = [];
            $requestedWeight = 0.0;
            foreach ($want as $itemId => $qty) {
                if (!isset($refundable[$itemId])) {
                    throw new ReversalException('E_REFUND_LIMIT', '菜品行不存在或已无剩余可退数量');
                }
                if ($qty > $refundable[$itemId]) {
                    throw new ReversalException('E_REFUND_LIMIT',
                        '「' . $itemMap[$itemId]['product_name'] . '」最多可退 ' . $refundable[$itemId] . ' 份');
                }
                $qtyByItem[$itemId] = $qty;
                $requestedWeight += (float)$itemMap[$itemId]['price'] * $qty;
            }

            $paidNet = $this->paidNet($orderId, $order);
            $alreadyRefunded = round((float)$this->db->createCommand(
                "SELECT COALESCE(SUM(amount),0) FROM tbl_order_refunds
                  WHERE shop_code = :c AND order_id = :o AND status = '已退款'",
                [':c' => $this->shopCode, ':o' => $orderId])->queryScalar(), 2);
            $remainingNet = round(max(0, $paidNet - $alreadyRefunded), 2);
            if ($remainingNet <= 0.001) {
                throw new ReversalException('E_REFUND_EMPTY', '该订单已无剩余可退金额');
            }

            $full = true;
            foreach ($refundable as $id => $left) {
                if (($qtyByItem[$id] ?? 0) !== $left) { $full = false; break; }
            }
            $refundCents = $full
                ? (int)round($remainingNet * 100)
                : (int)round($remainingNet * 100 * ($requestedWeight / max(0.0001, $totalRemainingWeight)));
            $refundCents = max(0, min((int)round($remainingNet * 100), $refundCents));
            if ($refundCents <= 0) {
                throw new ReversalException('E_REFUND_AMOUNT', '本次退款金额为 0，请检查折扣/实收');
            }
            $amount = round($refundCents / 100, 2);

            // 按行分摊退款金额（分为单位最大余数法，确保多行合计=退款金额）
            $weights = [];
            foreach ($qtyByItem as $itemId => $qty) {
                $weights[$itemId] = (int)round((float)$itemMap[$itemId]['price'] * $qty * 100);
            }
            $lineAmounts = $this->allocateCents($refundCents, $weights);

            $now = date('Y-m-d H:i:s');
            $refundType = $full ? 'full' : 'partial';
            $itemsJson = [];
            $stockLines = [];
            $printLines = [];
            $linesForRefund = [];
            foreach ($qtyByItem as $itemId => $qty) {
                $it = $itemMap[$itemId];
                $newRefunded = (int)$it['refunded_qty'] + $qty;
                $this->db->createCommand()->update('tbl_order_items',
                    ['refunded_qty' => $newRefunded], ['id' => $itemId])->execute();
                $itemMap[$itemId]['refunded_qty'] = $newRefunded;

                $lineAmount = round($lineAmounts[$itemId] / 100, 2);
                $linesForRefund[] = [
                    'order_item_id' => $itemId,
                    'product_id' => (int)$it['product_id'],
                    'product_name' => (string)$it['product_name'],
                    'qty' => $qty,
                    'refund_amount' => $lineAmount,
                    'stock_return_qty' => $qty,
                ];
                $itemsJson[] = $linesForRefund[count($linesForRefund) - 1];
                $stockLines[] = [
                    'product_id' => (int)$it['product_id'],
                    'sku_id'     => (int)$it['sku_id'],
                    'qty'        => $qty,
                    'price'      => (float)$it['price'],
                ];
                $printLines[] = $this->printLine($it, $qty);
            }

            // 全部可退行都退完 → 已退单；否则保持已结账，只累计退款金额
            $allDone = true;
            foreach ($itemMap as $it) {
                if ((int)$it['qty'] - (int)$it['return_qty'] - (int)$it['refunded_qty'] > 0) {
                    $allDone = false;
                    break;
                }
            }
            $newRefundTotal = round($alreadyRefunded + $amount, 2);
            $this->db->createCommand()->update('tbl_orders', [
                'Status' => $allDone ? '已退单' : '已结账',
                'RefundAmount' => $newRefundTotal,
                'RefundAt' => $now,
            ], ['Id' => $orderId, 'shop_code' => $this->shopCode])->execute();

            if ($refundId > 0) {
                $existing = $this->db->createCommand(
                    'SELECT id FROM tbl_order_refunds WHERE id = :i AND shop_code = :c AND order_id = :o LIMIT 1',
                    [':i' => $refundId, ':c' => $this->shopCode, ':o' => $orderId])->queryOne();
                if (!$existing) throw new ReversalException('E_REFUND_NOT_FOUND', '退单申请不存在');
                $this->db->createCommand()->update('tbl_order_refunds', [
                    'amount' => $amount,
                    'refund_type' => $refundType,
                    'items_json' => json_encode($linesForRefund, JSON_UNESCAPED_UNICODE),
                    'status' => '已退款',
                    'approved_no' => $approvedNo !== '' ? $approvedNo : $this->opNo,
                    'approved_name' => $approvedName !== '' ? $approvedName : $this->opName,
                    'approved_at' => $now,
                ], ['id' => $refundId])->execute();
                $refundRecordId = $refundId;
            } else {
                $this->db->createCommand()->insert('tbl_order_refunds', [
                    'shop_code'      => $this->shopCode,
                    'order_id'       => $orderId,
                    'order_no'       => (string)$order['OrderNo'],
                    'amount'         => $amount,
                    'refund_type'    => $refundType,
                    'items_json'     => json_encode($linesForRefund, JSON_UNESCAPED_UNICODE),
                    'reason'         => $reason,
                    'reason_text'    => $reasonText,
                    'fund_mode'      => $fundMode,
                    'remark'         => $remark,
                    'status'         => '已退款',
                    'requested_no'   => $this->opNo,
                    'requested_name' => $this->opName,
                    'requested_at'   => $now,
                    'approved_no'    => $approvedNo !== '' ? $approvedNo : $this->opNo,
                    'approved_name'  => $approvedName !== '' ? $approvedName : $this->opName,
                    'approved_at'    => $now,
                ])->execute();
                $refundRecordId = (int)$this->db->getLastInsertID();
            }

            foreach ($linesForRefund as $lr) {
                $this->db->createCommand()->insert('tbl_order_refund_items', [
                    'shop_code' => $this->shopCode,
                    'refund_id' => $refundRecordId,
                    'order_id' => $orderId,
                    'order_item_id' => (int)$lr['order_item_id'],
                    'product_id' => (int)$lr['product_id'],
                    'product_name' => (string)$lr['product_name'],
                    'qty' => (int)$lr['qty'],
                    'refund_amount' => (float)$lr['refund_amount'],
                    'stock_return_qty' => (int)$lr['stock_return_qty'],
                    'created_at' => $now,
                ])->execute();
            }

            // 转储值：退款金额退回会员余额
            if ($fundMode === 'balance' && (int)$order['MemberId'] > 0) {
                $member = $this->db->createCommand(
                    'SELECT Id, Balance FROM tbl_members WHERE Id = :i FOR UPDATE',
                    [':i' => (int)$order['MemberId']])->queryOne();
                if ($member) {
                    $this->db->createCommand(
                        'UPDATE tbl_members SET Balance = Balance + :a WHERE Id = :i',
                        [':a' => $amount, ':i' => (int)$member['Id']])->execute();
                    $this->db->createCommand()->insert('tbl_member_logs', [
                        'member_id' => (int)$member['Id'],
                        'type' => 'refund',
                        'title' => '退单退款转入储值',
                        'amount' => $amount,
                        'status' => '正常',
                        'remark' => mb_substr('退单 ' . (string)$order['OrderNo'] . ' · ' . $this->opName, 0, 200),
                        'created_at' => $now,
                    ])->execute();
                }
            }

            // 积分口径：退掉金额对应的消费积分同步扣回（已消费的积分不扣成负数）。
            if ((int)$order['MemberId'] > 0) {
                $member = $this->db->createCommand(
                    'SELECT Id, points, level FROM tbl_members WHERE Id = :i FOR UPDATE',
                    [':i' => (int)$order['MemberId']])->queryOne();
                if ($member) {
                    // 按等级名参数化查询，避免 tbl_members.level 与 tbl_member_level.name
                    // 排序规则不一致时直接 JOIN 报 Illegal mix of collations。
                    $rate = max(1, (int)$this->db->createCommand(
                        'SELECT points_rate FROM tbl_member_level WHERE shop_code = :c AND name = :n LIMIT 1',
                        [':c' => $this->shopCode, ':n' => (string)$member['level']])->queryScalar());
                    $pointsBack = min((int)$member['points'], (int)floor($amount * $rate));
                    if ($pointsBack > 0) {
                        $this->db->createCommand(
                            'UPDATE tbl_members SET points = points - :p, updated_at = :t WHERE Id = :i',
                            [':p' => $pointsBack, ':t' => $now, ':i' => (int)$member['Id']])->execute();
                        $this->db->createCommand()->insert('tbl_member_logs', [
                            'member_id' => (int)$member['Id'],
                            'type' => '积分',
                            'title' => '退款扣减积分',
                            'amount' => 0,
                            'pay_method' => '',
                            'points_change' => -$pointsBack,
                            'status' => '已完成',
                            'remark' => mb_substr('退单 ' . (string)$order['OrderNo'] . ' 扣回 ' . $pointsBack . ' 积分', 0, 200),
                            'created_at' => $now,
                        ])->execute();
                    }
                }
            }

            $this->stockReturn($stockLines, 'TK-' . (string)$order['OrderNo'] . '-' . $refundRecordId);
            $this->syncKdsItems($itemMap, $qtyByItem, $reasonText !== '' ? $reason . '（' . $reasonText . '）' : $reason);

            $this->appendPrintEventForOrder($order, $printLines, 'refund',
                $reasonText !== '' ? $reason . '：' . $reasonText : $reason,
                $clientActionId, 'return-rfd', (int)$order['Id'], ['fundMode' => $fundMode]);

            $response = [
                'code' => 200,
                'success' => true,
                'message' => $allDone ? '整单退款完成' : '部分退款完成',
                'data' => [
                    'orderId' => $orderId,
                    'refundId' => $refundRecordId,
                    'refundType' => $refundType,
                    'amount' => $amount,
                    'refundTotal' => $newRefundTotal,
                    'orderStatus' => $allDone ? '已退单' : '已结账',
                    'items' => $linesForRefund,
                ],
            ];
            $this->logOp('订单退款', (string)$order['OrderNo'],
                '退款 ¥' . number_format($amount, 2) . ' · ' . $reason
                . ($reasonText !== '' ? '：' . $reasonText : '')
                . ' · ' . ($fundMode === 'balance' ? '转储值' : ($fundMode === 'cash' ? '退现金' : '原路退回')),
                'danger');
            $this->record($clientActionId, 'pos-order-refund', $payloadHash, $response);
            $tx->commit();
            return $response;
        } catch (\Throwable $e) {
            if ($tx->isActive) $tx->rollBack();
            throw $this->wrap($e);
        }
    }

    // ============================================================
    // 幂等
    // ============================================================

    private function guard(string $clientActionId, string $actionType, string $payloadHash): ?array
    {
        if ($clientActionId === '') return null;
        if (strlen($clientActionId) > 64) {
            throw new ReversalException('E_ACTION_ID_INVALID', 'clientActionId 超长（上限 64 字符）');
        }
        $row = $this->db->createCommand(
            'SELECT action_type, payload_hash, response_snapshot FROM tbl_client_actions
              WHERE shop_code = :c AND client_action_id = :a LIMIT 1',
            [':c' => $this->shopCode, ':a' => $clientActionId])->queryOne();
        if (!$row) return null;
        if ((string)$row['action_type'] !== $actionType) {
            throw new ReversalException('E_ACTION_CONFLICT', '同一 clientActionId 已用于其它业务动作');
        }
        if (!hash_equals((string)$row['payload_hash'], (string)$payloadHash)) {
            throw new ReversalException('E_ACTION_CONFLICT', '同一 clientActionId 携带了不同内容');
        }
        $snap = json_decode((string)$row['response_snapshot'], true);
        if (!is_array($snap)) {
            throw new ReversalException('E_ACTION_IN_FLIGHT', '请求处理中，请稍后重试', 409);
        }
        return $snap;
    }

    private function record(string $clientActionId, string $actionType, string $payloadHash, array $response): void
    {
        if ($clientActionId === '') return;
        try {
            $this->db->createCommand()->insert('tbl_client_actions', [
                'shop_code' => $this->shopCode,
                'client_action_id' => $clientActionId,
                'action_type' => $actionType,
                'payload_hash' => $payloadHash !== '' ? $payloadHash : hash('sha256', json_encode($response, JSON_UNESCAPED_UNICODE)),
                'response_snapshot' => json_encode($response, JSON_UNESCAPED_UNICODE),
                'created_at' => date('Y-m-d H:i:s'),
            ])->execute();
        } catch (\Exception $e) {
            if (strpos($e->getMessage(), 'SQLSTATE[23000]') !== false) {
                throw new ReversalException('E_ACTION_IN_FLIGHT', '请求处理中，请稍后重试', 409);
            }
            throw $e;
        }
    }

    // ============================================================
    // 数据读取/计算
    // ============================================================

    private function lockOrder(int $orderId): ?array
    {
        $row = $this->db->createCommand(
            'SELECT * FROM tbl_orders WHERE Id = :i AND shop_code = :c FOR UPDATE',
            [':i' => $orderId, ':c' => $this->shopCode])->queryOne();
        return $row ?: null;
    }

    /** @return array<int,array> */
    private function lockOrderItems(int $orderId): array
    {
        return $this->db->createCommand(
            'SELECT * FROM tbl_order_items WHERE order_id = :o AND shop_code = :c ORDER BY id ASC FOR UPDATE',
            [':o' => $orderId, ':c' => $this->shopCode])->queryAll();
    }

    /** @return array<int,int> itemId => qty */
    private function normalizeLines(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $id = (int)($line['itemId'] ?? ($line['item_id'] ?? ($line['order_item_id'] ?? ($line['id'] ?? 0))));
            $qty = (int)($line['qty'] ?? 0);
            if ($id <= 0 || $qty <= 0) {
                throw new ReversalException('E_LINE_INVALID', '退菜/退款明细必须包含 itemId 与大于 0 的 qty');
            }
            $out[$id] = ($out[$id] ?? 0) + $qty;
        }
        if (!$out) throw new ReversalException('E_LINE_INVALID', '请选择要退的菜品');
        return $out;
    }

    private function syncTable(int $orderId, float $amount, int $qty): void
    {
        $tableId = (int)$this->db->createCommand(
            'SELECT Id FROM tbl_tables WHERE OrderId = :o AND shop_code = :c ORDER BY Id ASC LIMIT 1',
            [':o' => $orderId, ':c' => $this->shopCode])->queryScalar();
        if ($tableId > 0) {
            $this->db->createCommand()->update('tbl_tables',
                ['OrderedCount' => $qty, 'Amount' => $amount], ['Id' => $tableId])->execute();
        }
    }

    private function releaseTables(array $orderIds, int $tableId): void
    {
        if ($orderIds) {
            $ph = [];
            $bind = [':c' => $this->shopCode];
            foreach (array_values($orderIds) as $i => $oid) {
                $ph[] = ':o' . $i;
                $bind[':o' . $i] = (int)$oid;
            }
            $this->db->createCommand(
                "UPDATE tbl_tables SET Status='空闲', People=0, OrderedCount=0, ServedCount=0, Amount=0,
                        Duration=0, OrderId=0, MergeTo=0, CustomerName='', ReservedTime='', RemainingTime='', Deposit=0
                  WHERE shop_code = :c AND OrderId IN (" . implode(',', $ph) . ")", $bind)->execute();
        }
        if ($tableId > 0) {
            $this->db->createCommand(
                "UPDATE tbl_tables SET Status='空闲', People=0, OrderedCount=0, ServedCount=0, Amount=0,
                        Duration=0, OrderId=0, MergeTo=0, CustomerName='', ReservedTime='', RemainingTime='', Deposit=0
                  WHERE Id = :id AND shop_code = :c",
                [':id' => $tableId, ':c' => $this->shopCode])->execute();
        }
    }

    private function paidNet(int $orderId, array $order): float
    {
        $got = (float)$this->db->createCommand(
            "SELECT COALESCE(SUM(amount + balance_used),0) FROM tbl_order_payment
              WHERE order_id = :o AND status = 'success'",
            [':o' => $orderId])->queryScalar();
        if ($got > 0.001) return round($got, 2);
        return round(
            (float)$order['Amount'] + (float)$order['ServiceFee']
            - (float)$order['PromoAmount'] - (float)$order['MemberDiscount'] - (float)$order['CouponDiscount'],
            2
        );
    }

    /** @return array<int,int> itemId => allocated cents */
    private function allocateCents(int $totalCents, array $weights): array
    {
        $sum = array_sum($weights);
        $out = [];
        if ($sum <= 0) {
            $n = count($weights);
            $base = intdiv($totalCents, max(1, $n));
            $rest = $totalCents - $base * $n;
            $i = 0;
            foreach ($weights as $id => $_) {
                $out[$id] = $base + ($i < $rest ? 1 : 0);
                $i++;
            }
            return $out;
        }
        $used = 0;
        $fractions = [];
        foreach ($weights as $id => $w) {
            $exact = $totalCents * $w / $sum;
            $floor = (int)floor($exact);
            $out[$id] = $floor;
            $used += $floor;
            $fractions[$id] = $exact - $floor;
        }
        $left = $totalCents - $used;
        arsort($fractions);
        foreach (array_keys($fractions) as $id) {
            if ($left <= 0) break;
            $out[$id]++;
            $left--;
        }
        return $out;
    }

    // ============================================================
    // 库存 / KDS / 打印事件 / 日志
    // ============================================================

    /**
     * 退单回补库存（须在事务内）：SKU 管库存回 SKU，否则回菜品。
     * 相同 product+sku 合并，避免同一行拆多次写流水。
     */
    private function stockReturn(array $lines, string $refNo): void
    {
        $merged = [];
        foreach ($lines as $it) {
            $pid = (int)($it['product_id'] ?? 0);
            $qty = (float)($it['qty'] ?? 0);
            if ($pid <= 0 || $qty <= 0) continue;
            $key = $pid . '#' . (int)($it['sku_id'] ?? 0);
            if (!isset($merged[$key])) {
                $merged[$key] = [
                    'product_id' => $pid, 'sku_id' => (int)($it['sku_id'] ?? 0),
                    'qty' => 0, 'price' => (float)($it['price'] ?? 0),
                ];
            }
            $merged[$key]['qty'] += $qty;
        }
        $refNo = mb_substr($refNo, 0, 30);
        $now = date('Y-m-d H:i:s');
        foreach ($merged as $m) {
            $qty = round((float)$m['qty'], 2);
            if ($qty <= 0) continue;
            if ($m['sku_id'] > 0) {
                $sku = $this->db->createCommand(
                    'SELECT s.id, s.product_id, s.sku_name, s.stock_qty, s.use_stock, p.name AS product_name
                       FROM tbl_product_sku s JOIN tbl_products p ON p.id = s.product_id
                      WHERE s.id = :i AND s.shop_code = :c FOR UPDATE',
                    [':i' => $m['sku_id'], ':c' => $this->shopCode])->queryOne();
                if ($sku && (int)$sku['use_stock'] === 1) {
                    $before = (float)$sku['stock_qty'];
                    $after = round($before + $qty, 2);
                    $this->db->createCommand()->update('tbl_product_sku',
                        ['stock_qty' => $after, 'updated_at' => $now], ['id' => (int)$sku['id']])->execute();
                    $this->db->createCommand()->insert('tbl_stock_flows', [
                        'shop_code' => $this->shopCode,
                        'product_id' => (int)$sku['product_id'],
                        'product_name' => mb_substr((string)$sku['product_name']
                            . ((string)$sku['sku_name'] !== '' ? '（' . $sku['sku_name'] . '）' : ''), 0, 100),
                        'sku_id' => (int)$sku['id'],
                        'type' => '退单回补',
                        'change_qty' => $qty,
                        'before_qty' => $before,
                        'after_qty' => $after,
                        'price' => round((float)$m['price'], 2),
                        'ref_no' => $refNo,
                        'operator_name' => mb_substr($this->opName, 0, 50),
                    ])->execute();
                    continue;
                }
            }
            $p = $this->db->createCommand(
                'SELECT id, name, stock_qty, use_stock, soldout, soldout_auto FROM tbl_products
                  WHERE id = :i AND shop_code = :c FOR UPDATE',
                [':i' => $m['product_id'], ':c' => $this->shopCode])->queryOne();
            if (!$p || (int)$p['use_stock'] !== 1) continue;
            $before = (float)$p['stock_qty'];
            $after = round($before + $qty, 2);
            $attrs = ['stock_qty' => $after, 'updated_at' => $now];
            if ($after > 0 && (int)$p['soldout'] === 1 && (int)$p['soldout_auto'] === 1) {
                $attrs['soldout'] = 0;
                $attrs['soldout_at'] = null;
                $attrs['soldout_auto'] = 0;
            }
            $this->db->createCommand()->update('tbl_products', $attrs, ['id' => (int)$p['id']])->execute();
            $this->db->createCommand()->insert('tbl_stock_flows', [
                'shop_code' => $this->shopCode,
                'product_id' => (int)$p['id'],
                'product_name' => mb_substr((string)$p['name'], 0, 100),
                'sku_id' => 0,
                'type' => '退单回补',
                'change_qty' => $qty,
                'before_qty' => $before,
                'after_qty' => $after,
                'price' => round((float)$m['price'], 2),
                'ref_no' => $refNo,
                'operator_name' => mb_substr($this->opName, 0, 50),
            ])->execute();
        }
    }

    /**
     * 将本次退/退款数量同步到 KDS：return_qty 是累计值，不是只写第一次。
     *
     * @param array<int,array> $itemMap 已更新 return_qty/refunded_qty 的明细
     * @param array<int,int>   $qtyByItem 本次数量
     */
    private function syncKdsItems(array $itemMap, array $qtyByItem, string $reason): void
    {
        $now = date('Y-m-d H:i:s');
        foreach ($qtyByItem as $itemId => $qty) {
            if (!isset($itemMap[$itemId])) continue;
            $it = $itemMap[$itemId];
            $cumulative = (int)$it['return_qty'] + (int)$it['refunded_qty'];
            $this->db->createCommand(
                'UPDATE tbl_kds_tickets
                    SET return_qty = LEAST(total_qty, :q),
                        returned = IF(:q2 > 0, 1, 0),
                        last_return_qty = :last,
                        return_reason = :reason,
                        return_at = :t,
                        return_notified = 0
                  WHERE shop_code = :c AND item_id = :i',
                [
                    ':q' => $cumulative, ':q2' => $cumulative,
                    ':last' => $qty,
                    ':reason' => mb_substr($reason, 0, 200),
                    ':t' => $now, ':c' => $this->shopCode, ':i' => $itemId,
                ])->execute();
        }
    }

    private function closeKdsOrder(int $orderId, string $reason): void
    {
        $this->db->createCommand(
            'UPDATE tbl_kds_tickets
                SET return_qty = total_qty,
                    returned = 1,
                    last_return_qty = GREATEST(total_qty - return_qty, 0),
                    return_reason = :reason,
                    return_at = :t,
                    return_notified = 0
              WHERE shop_code = :c AND order_id = :o',
            [':reason' => mb_substr($reason, 0, 200), ':t' => date('Y-m-d H:i:s'),
             ':c' => $this->shopCode, ':o' => $orderId])->execute();
    }

    private function printLine(array $item, int $qty): array
    {
        $trace = $this->productTrace((int)$item['product_id']);
        $parts = $this->specParts($item);
        // B5-12：退菜单优先定位菜品原始档口（KDS 票在建票时落下的 stall_id）；
        // 无票时再按分类矩阵回退，避免退菜跑到错误档口。
        $stallId = 0;
        try {
            $stallId = (int)$this->db->createCommand(
                'SELECT stall_id FROM tbl_kds_tickets WHERE shop_code = :c AND item_id = :i ORDER BY id ASC LIMIT 1',
                [':c' => $this->shopCode, ':i' => (int)$item['id']])->queryScalar();
        } catch (\Throwable $e) {
            $stallId = 0;
        }
        return [
            'lineId' => (int)$item['id'],
            'productId' => (int)$item['product_id'],
            'name' => (string)$item['product_name'],
            'spec' => (string)$parts['spec'],
            'addon' => (string)$parts['addon'],
            'taste' => (string)$parts['taste'],
            'skuName' => (string)($item['sku_name'] ?? ''),
            'itemNote' => (string)($item['item_note'] ?? ''),
            'qty' => $qty,
            'stallId' => $stallId,
            'categoryId' => (int)$trace,
            'setParentLineId' => 0,
            'unitPrice' => round((float)$item['price'], 2),
            'price' => round((float)$item['price'], 2),
        ];
    }

    /** @return array{spec:string,addon:string,taste:string} */
    private function specParts(array $item): array
    {
        if ($this->specNameMap === null) {
            $this->specNameMap = [];
            foreach ($this->db->createCommand(
                'SELECT i.id, i.name FROM tbl_goods_spec_item i
                   JOIN tbl_goods_spec_group g ON g.id = i.group_id
                  WHERE g.shop_code = :c', [':c' => $this->shopCode])->queryAll() as $r) {
                $this->specNameMap[(int)$r['id']] = (string)$r['name'];
            }
        }
        if ($this->addonNameMap === null) {
            $this->addonNameMap = [];
            foreach ($this->db->createCommand(
                'SELECT i.id, i.name FROM tbl_addon_item i
                   JOIN tbl_addon_group g ON g.id = i.group_id
                  WHERE g.shop_code = :c', [':c' => $this->shopCode])->queryAll() as $r) {
                $this->addonNameMap[(int)$r['id']] = (string)$r['name'];
            }
        }
        $specIds = array_values(array_unique(array_filter(array_map('intval',
            explode(',', (string)($item['spec_item_ids'] ?? ''))))));
        $addonIds = array_values(array_unique(array_filter(array_map('intval',
            explode(',', (string)($item['addon_item_ids'] ?? ''))))));
        $specNames = [];
        foreach ($specIds as $id) if (isset($this->specNameMap[$id])) $specNames[] = $this->specNameMap[$id];
        $addonNames = [];
        foreach ($addonIds as $id) if (isset($this->addonNameMap[$id])) $addonNames[] = $this->addonNameMap[$id];
        $known = [];
        foreach (array_merge($specNames, $addonNames) as $n) $known[$n] = true;
        $skuName = (string)($item['sku_name'] ?? '');
        $taste = [];
        foreach (preg_split('/[·]/u', (string)($item['spec'] ?? '')) as $seg) {
            $seg = trim($seg);
            if ($seg === '' || isset($known[$seg]) || ($skuName !== '' && $seg === $skuName)) continue;
            $taste[] = $seg;
        }
        $specText = implode('·', $specNames);
        if ($specText === '' && $skuName !== '') $specText = $skuName;
        if ($specText === '' && !$specNames) $specText = trim((string)($item['spec'] ?? ''));
        return ['spec' => $specText, 'addon' => implode('·', $addonNames), 'taste' => implode('·', $taste)];
    }

    private function productTrace(int $productId): int
    {
        static $cache = [];
        if (array_key_exists($productId, $cache)) return $cache[$productId];
        // 注意：tbl_products.category 与 tbl_product_categories.name 排序规则不一致，
        // 直接 JOIN 会报 Illegal mix of collations；按现有 productTraceMap 口径分两次查。
        $category = (string)$this->db->createCommand(
            'SELECT category FROM tbl_products WHERE id = :i AND shop_code = :c LIMIT 1',
            [':i' => $productId, ':c' => $this->shopCode])->queryScalar();
        $cid = 0;
        if (trim($category) !== '') {
            $cid = (int)$this->db->createCommand(
                'SELECT id FROM tbl_product_categories WHERE shop_code = :c AND name = :n LIMIT 1',
                [':c' => $this->shopCode, ':n' => trim($category)])->queryScalar();
        }
        return $cache[$productId] = $cid;
    }

    /** @param array<int,array> $lines */
    private function appendPrintEventForOrder(
        array $order,
        array $lines,
        string $eventType,
        string $reason,
        string $clientActionId,
        string $suffix,
        int $orderSuffix,
        array $extra = []
    ): void {
        if (!$lines) return;
        // B5-11：stage_return 控制后厨退菜/撤单打印阶段；front_doc_types.refund_cancel
        // 独立控制前台副本。stage_return 关闭但前台副本开启时，仍建 frontOnly 事件，
        // 由 PrintPlanner 只投前台、不生成后厨档口任务。
        list($returnOn, $configVersion) = $this->stagePrintConfig('return');
        $frontOnly = false;
        if (!$returnOn) {
            if (!$this->frontRefundCancelEnabled()) return;
            $frontOnly = true;
        }
        $bizNo = (string)$order['OrderNo'];
        $requestId = $this->eventRequestId($clientActionId, $suffix . '#v' . $configVersion, $orderSuffix);
        $event = [
            'requestId' => $requestId,
            'shopCode' => $this->shopCode,
            'eventType' => $eventType,
            'sourceCode' => $this->sourceCode,
            'locale' => $this->locale,
            'device' => mb_substr($this->device, 0, 60),
            'bizRef' => [
                'bizType' => 'order',
                'bizNo' => $bizNo,
                'orderId' => (int)$order['Id'],
                'tableNo' => (string)$order['TableNo'],
            ],
            'lines' => $lines,
            'reason' => mb_substr($reason, 0, 200),
            'operatorName' => $this->opName !== '' ? $this->opName : '收银台',
            'occurredAt' => date('Y-m-d H:i:s'),
            'stage' => 'return',
            'stagePrint' => true,
            'configVersion' => $configVersion,
        ] + $extra;
        if ($frontOnly) $event['frontOnly'] = true;
        $payloadJson = json_encode($event, JSON_UNESCAPED_UNICODE);
        $this->db->createCommand()->insert('tbl_print_events', [
            'shop_code' => $this->shopCode,
            'request_id' => $requestId,
            'event_id' => 'ev_' . date('Ymd') . '_' . substr(bin2hex(random_bytes(12)), 0, 16),
            'event_type' => $eventType,
            'source_code' => $this->sourceCode,
            'device' => mb_substr($this->device, 0, 60),
            'biz_type' => 'order',
            'biz_no' => mb_substr($bizNo, 0, 64),
            'order_id' => (int)$order['Id'],
            'payload' => $payloadJson,
            'payload_hash' => hash('sha256', $payloadJson),
            'plan_status' => 'pending',
            'created_at' => date('Y-m-d H:i:s'),
        ])->execute();
    }

    /**
     * 前台小票机是否开启「退菜/撤台单」。
     * 旧库没有 front_doc_types 列时返回 false，保持「stage_return 决定是否建事件」的旧行为。
     */
    private function frontRefundCancelEnabled(): bool
    {
        try {
            $row = $this->db->createCommand(
                "SELECT front_doc_types FROM tbl_printers
                  WHERE shop_code = :c AND enabled = 1 AND type = '小票机'
                  ORDER BY is_default DESC, id ASC LIMIT 1",
                [':c' => $this->shopCode])->queryOne();
        } catch (\Throwable $e) {
            return false;   // 旧库未迁移：沿用 stage_return 旧行为
        }
        if (!$row) return false;
        return \app\print\FrontDocTypes::enabled((string)($row['front_doc_types'] ?? ''), 'refund_cancel');
    }

    /** KDS 阶段开关（退菜/撤单打印）：无配置时按默认开启，保持既有出票行为。 */
    private function stagePrintConfig(string $stage): array
    {
        $map = ['order' => 'stage_order', 'prep' => 'stage_prep', 'cook' => 'stage_cook',
            'serve' => 'stage_serve', 'return' => 'stage_return'];
        $col = $map[$stage] ?? '';
        if ($col === '') return [false, 1];
        try {
            $row = $this->db->createCommand(
                'SELECT ' . $col . ' AS onoff, config_version FROM kds_print_config WHERE shop_code = :c LIMIT 1',
                [':c' => $this->shopCode])->queryOne();
        } catch (\Throwable $e) {
            return [true, 1];   // 旧库未迁移时保持既有出票行为
        }
        if (!$row) return [$stage === 'return', 1];
        return [(int)$row['onoff'] === 1, max(1, (int)$row['config_version'])];
    }


    private function eventRequestId(string $clientActionId, string $suffix, int $orderSuffix): string
    {
        $tail = '#' . $suffix . ($orderSuffix > 0 ? '#' . $orderSuffix : '');
        $max = 64 - strlen($tail);
        $stem = $clientActionId !== ''
            ? substr($clientActionId, 0, max(1, $max))
            : 'srv_' . date('YmdHis') . '_' . substr(bin2hex(random_bytes(5)), 0, 8);
        return substr($stem, 0, max(1, $max)) . $tail;
    }

    private function refundedItemData(array $itemMap, array $qtyByItem): array
    {
        $out = [];
        foreach ($qtyByItem as $id => $qty) {
            $it = $itemMap[$id];
            $out[] = [
                'itemId' => $id,
                'name' => (string)$it['product_name'],
                'qty' => $qty,
                'returnQty' => (int)$it['return_qty'],
                'refundedQty' => (int)$it['refunded_qty'],
                'effectiveQty' => max(0, (int)$it['qty'] - (int)$it['return_qty'] - (int)$it['refunded_qty']),
            ];
        }
        return $out;
    }

    private function logOp(string $action, string $target, string $detail, string $level): void
    {
        $this->db->createCommand()->insert('tbl_op_logs', [
            'operator_no' => mb_substr($this->opNo, 0, 30),
            'operator_name' => mb_substr($this->opName, 0, 40),
            'action' => mb_substr($action, 0, 40),
            'target' => mb_substr($target, 0, 80),
            'detail' => mb_substr($detail, 0, 255),
            'level' => $level,
            'device' => mb_substr($this->device, 0, 40) ?: '收银台',
            'ip' => (string)(\Yii::$app->request->userIP ?? ''),
            'created_at' => date('Y-m-d H:i:s'),
        ])->execute();
    }

    private function wrap(\Throwable $e): \Throwable
    {
        if ($e instanceof ReversalException) return $e;
        \Yii::error('订单冲减失败：' . $e->getMessage(), 'order-reversal');
        return new ReversalException('E_REVERSAL_FAILED', $e->getMessage(), 500);
    }
}
