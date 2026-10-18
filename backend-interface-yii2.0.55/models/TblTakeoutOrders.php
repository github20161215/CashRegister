<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_takeout_orders".
 *
 * @property int $id
 * @property string $platform 平台：美团/饿了么/京东/抖音
 * @property string $order_no 平台订单号
 * @property string $customer_name 客户姓名
 * @property string|null $customer_gender 先生/女士
 * @property string $items_text 菜品明细文本
 * @property float $total_amount 订单金额
 * @property string $status 待接单/配送中/待骑手/已完成
 * @property string|null $status_detail 状态详情，如 骑手已取餐 / 已出餐3分钟
 * @property string|null $created_at
 * @property string|null $accepted_at 接单时间
 */
class TblTakeoutOrders extends \yii\db\ActiveRecord
{


    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return 'tbl_takeout_orders';
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [
            [['customer_gender', 'status_detail', 'accepted_at'], 'default', 'value' => null],
            [['status'], 'default', 'value' => '待接单'],
            [['platform', 'order_no', 'customer_name', 'items_text', 'total_amount'], 'required'],
            [['total_amount'], 'number'],
            [['created_at', 'accepted_at'], 'safe'],
            [['platform', 'status'], 'string', 'max' => 20],
            [['order_no', 'customer_name', 'status_detail'], 'string', 'max' => 50],
            [['customer_gender'], 'string', 'max' => 10],
            [['items_text'], 'string', 'max' => 255],
            [['platform', 'order_no'], 'unique', 'targetAttribute' => ['platform', 'order_no']],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'platform' => 'Platform',
            'order_no' => 'Order No',
            'customer_name' => 'Customer Name',
            'customer_gender' => 'Customer Gender',
            'items_text' => 'Items Text',
            'total_amount' => 'Total Amount',
            'status' => 'Status',
            'status_detail' => 'Status Detail',
            'created_at' => 'Created At',
            'accepted_at' => 'Accepted At',
        ];
    }

}
