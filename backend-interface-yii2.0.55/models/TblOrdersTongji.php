<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_orders_tongji".
 *
 * @property int $id
 * @property string $order_no 订单号
 * @property string|null $table_no 桌台号
 * @property string $status 状态：已完成/已退款/挂单
 * @property string|null $pay_method scan/cash/card/member/group
 * @property float $subtotal 菜品小计
 * @property float $discount 优惠金额
 * @property float $total_amount 实收金额
 * @property int|null $people 人数
 * @property string|null $created_at
 */
class TblOrdersTongji extends \yii\db\ActiveRecord
{


    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return 'tbl_orders_tongji';
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [
            [['table_no', 'pay_method'], 'default', 'value' => null],
            [['status'], 'default', 'value' => '已完成'],
            [['total_amount'], 'default', 'value' => 0.00],
            [['people'], 'default', 'value' => 0],
            [['order_no'], 'required'],
            [['subtotal', 'discount', 'total_amount'], 'number'],
            [['people'], 'integer'],
            [['created_at'], 'safe'],
            [['order_no'], 'string', 'max' => 50],
            [['table_no', 'status'], 'string', 'max' => 20],
            [['pay_method'], 'string', 'max' => 30],
            [['order_no'], 'unique'],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'order_no' => 'Order No',
            'table_no' => 'Table No',
            'status' => 'Status',
            'pay_method' => 'Pay Method',
            'subtotal' => 'Subtotal',
            'discount' => 'Discount',
            'total_amount' => 'Total Amount',
            'people' => 'People',
            'created_at' => 'Created At',
        ];
    }

}
