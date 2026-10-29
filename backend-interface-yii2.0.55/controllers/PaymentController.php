<?php

namespace app\controllers;

use app\models\TblOrderPayment;
use app\models\TblOrders;

/**
 * 支付管理控制器
 */
class PaymentController extends \yii\web\Controller
{
    use AuthGate, LicenseGateTrait;

    // 纯无状态 API（Bearer / 机器码 / KDS 自定义 header 鉴权，无 cookie/session），CSRF 不适用；决策依据见 controllers/AuthGate.php 头注
    public $enableCsrfValidation = false;

    /** L2 必须登录令牌：退款（伪造收款记录/任意退款属高危） */
    protected function tokenRoutes()
    {
        return ['refund'];
    }

    /**
     * 订单支付（支持组合支付）
     * POST /payment/pay
     * {order_id, order_no?, payments:[{method, amount, transaction_no?}], operator_id?, operator_name?}
     */
    public function actionPay()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = json_decode(\Yii::$app->request->getRawBody(), true);

        $orderId = $data['order_id'] ?? 0;
        $payments = $data['payments'] ?? [];

        if (!$orderId || empty($payments)) {
            return ['code' => 400, 'message' => '参数错误'];
        }

        $order = TblOrders::findOne($orderId);
        if (!$order) return ['code' => 404, 'message' => '订单不存在'];

        // 计算支付总额
        $totalPaid = 0;
        foreach ($payments as $p) {
            $totalPaid += (float)($p['amount'] ?? 0);
        }

        // 记录每笔支付
        $paymentRecords = [];
        foreach ($payments as $p) {
            $record = TblOrderPayment::record($orderId, $p['method'], $p['amount'], [
                'order_no' => $data['order_no'] ?? null,
                'transaction_no' => $p['transaction_no'] ?? null,
                'operator_id' => $data['operator_id'] ?? null,
                'operator_name' => $data['operator_name'] ?? null,
            ]);
            if ($record) {
                $paymentRecords[] = $record->id;
            }
        }

        return [
            'code' => 200,
            'message' => '支付成功',
            'data' => [
                'order_id' => $orderId,
                'total_paid' => $totalPaid,
                'payment_count' => count($paymentRecords),
                'payment_ids' => $paymentRecords,
            ]
        ];
    }

    /**
     * 退款
     * POST /payment/refund
     * {order_id, payment_id?, amount, reason, operator_id?, operator_name?}
     */
    public function actionRefund()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = json_decode(\Yii::$app->request->getRawBody(), true);

        $orderId = $data['order_id'] ?? 0;
        $amount = (float)($data['amount'] ?? 0);

        if (!$orderId || $amount <= 0) {
            return ['code' => 400, 'message' => '参数错误'];
        }

        // 记录退款（负数金额）
        $record = TblOrderPayment::record($orderId, 'refund', -$amount, [
            'status' => 'refunded',
            'operator_id' => $data['operator_id'] ?? null,
            'operator_name' => $data['operator_name'] ?? null,
            'remark' => $data['reason'] ?? '退款',
        ]);

        if ($record) {
            return ['code' => 200, 'message' => '退款成功', 'refund_id' => $record->id];
        }
        return ['code' => 500, 'message' => '退款失败'];
    }

    /**
     * 获取订单支付记录
     * GET /payment/order-payments?order_id=
     */
    public function actionOrderPayments()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $orderId = \Yii::$app->request->get('order_id', 0);

        if (!$orderId) return ['code' => 400, 'message' => '参数错误'];

        $list = TblOrderPayment::getByOrder($orderId);
        $total = array_sum(array_column($list, 'amount'));

        return ['code' => 200, 'data' => ['list' => $list, 'total' => $total]];
    }

    /**
     * 支付方式列表（可配置）
     * GET /payment/methods
     */
    public function actionMethods()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $methods = [
            ['key' => 'cash', 'name' => '现金', 'icon' => 'cash', 'enabled' => true],
            ['key' => 'scan', 'name' => '扫码支付', 'icon' => 'qrcode', 'enabled' => true],
            ['key' => 'member', 'name' => '会员余额', 'icon' => 'member', 'enabled' => true],
            ['key' => 'card', 'name' => '银行卡', 'icon' => 'card', 'enabled' => true],
            ['key' => 'coupon', 'name' => '优惠券', 'icon' => 'coupon', 'enabled' => false],
        ];
        return ['code' => 200, 'data' => $methods];
    }

    /**
     * 交接班收款汇总
     * GET /payment/shift-summary?start_time=&end_time=
     */
    public function actionShiftSummary()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $startTime = \Yii::$app->request->get('start_time', date('Y-m-d 00:00:00'));
        $endTime = \Yii::$app->request->get('end_time', date('Y-m-d H:i:s'));

        $payments = TblOrderPayment::find()
            ->select(['method', 'SUM(amount) as total', 'COUNT(*) as count'])
            ->where(['between', 'paid_at', $startTime, $endTime])
            ->andWhere(['status' => 'success'])
            ->groupBy('method')
            ->asArray()
            ->all();

        $totalAmount = 0;
        $result = [];
        foreach ($payments as $p) {
            $result[$p['method']] = [
                'amount' => (float)$p['total'],
                'count' => (int)$p['count'],
            ];
            $totalAmount += (float)$p['total'];
        }

        return ['code' => 200, 'data' => ['methods' => $result, 'total' => $totalAmount]];
    }
}
