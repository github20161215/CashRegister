<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_order_payment".
 *
 * @property int $id
 * @property int|null $store_id
 * @property int $order_id
 * @property string|null $order_no
 * @property string $method
 * @property float $amount
 * @property string|null $transaction_no
 * @property string|null $status
 * @property int|null $operator_id
 * @property string|null $operator_name
 * @property string|null $remark
 * @property string|null $paid_at
 * @property string|null $created_at
 * @property string|null $updated_at
 */
class TblOrderPayment extends \yii\db\ActiveRecord
{
    public static function tableName()
    {
        return 'tbl_order_payment';
    }

    public function rules()
    {
        return [
            [['order_id', 'method', 'amount'], 'required'],
            [['store_id', 'order_id', 'operator_id'], 'integer'],
            [['amount'], 'number'],
            [['paid_at', 'created_at', 'updated_at'], 'safe'],
            [['order_no', 'method', 'status'], 'string', 'max' => 50],
            [['transaction_no'], 'string', 'max' => 100],
            [['operator_name'], 'string', 'max' => 50],
            [['remark'], 'string', 'max' => 255],
        ];
    }

    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'store_id' => '门店ID',
            'order_id' => '订单ID',
            'order_no' => '订单号',
            'method' => '支付方式',
            'amount' => '支付金额',
            'transaction_no' => '第三方交易号',
            'status' => '状态',
            'operator_id' => '操作员ID',
            'operator_name' => '操作员姓名',
            'remark' => '备注',
            'paid_at' => '支付时间',
        ];
    }

    public function getOrder()
    {
        return $this->hasOne(TblOrders::class, ['Id' => 'order_id']);
    }

    /**
     * 记录支付
     */
    public static function record($orderId, $method, $amount, $options = [])
    {
        $model = new self();
        $model->store_id = $options['store_id'] ?? 1;
        $model->order_id = $orderId;
        $model->order_no = $options['order_no'] ?? null;
        $model->method = $method;
        $model->amount = $amount;
        $model->transaction_no = $options['transaction_no'] ?? null;
        $model->status = $options['status'] ?? 'success';
        $model->operator_id = $options['operator_id'] ?? null;
        $model->operator_name = $options['operator_name'] ?? null;
        $model->remark = $options['remark'] ?? null;
        $model->paid_at = date('Y-m-d H:i:s');
        return $model->save() ? $model : null;
    }

    /**
     * 获取订单的支付记录
     */
    public static function getByOrder($orderId)
    {
        return self::find()
            ->where(['order_id' => $orderId])
            ->orderBy(['id' => SORT_ASC])
            ->asArray()
            ->all();
    }
}
