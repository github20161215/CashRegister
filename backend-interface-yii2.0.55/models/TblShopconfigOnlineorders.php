<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_shopconfig_onlineorders".
 *
 * @property int $id
 * @property string $order_no 订单号
 * @property string $source 来源：小程序自提/H5 商城/抖音团购
 * @property string $customer_name 客户姓名
 * @property string $items_text 菜品明细
 * @property float $total_amount 订单金额
 * @property string $status 待接单/待发货/已完成
 * @property string|null $created_at
 */
class TblShopconfigOnlineorders extends \yii\db\ActiveRecord
{


    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return 'tbl_shopconfig_onlineorders';
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [
            [['status'], 'default', 'value' => '待接单'],
            [['order_no', 'source', 'customer_name', 'items_text', 'total_amount'], 'required'],
            [['total_amount'], 'number'],
            [['created_at'], 'safe'],
            [['order_no', 'customer_name'], 'string', 'max' => 50],
            [['source'], 'string', 'max' => 30],
            [['items_text'], 'string', 'max' => 255],
            [['status'], 'string', 'max' => 20],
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
            'source' => 'Source',
            'customer_name' => 'Customer Name',
            'items_text' => 'Items Text',
            'total_amount' => 'Total Amount',
            'status' => 'Status',
            'created_at' => 'Created At',
        ];
    }

}
