<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_order_items".
 *
 * @property int $id
 * @property int $order_id 订单ID
 * @property int $product_id 菜品ID
 * @property string $product_name 菜品名称
 * @property float $price 单价
 * @property int $qty 数量
 */
class TblOrderItems extends \yii\db\ActiveRecord
{


    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return 'tbl_order_items';
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [
            [['qty'], 'default', 'value' => 1],
            [['order_id', 'product_id', 'product_name', 'price'], 'required'],
            [['order_id', 'product_id', 'qty'], 'integer'],
            [['price'], 'number'],
            [['product_name'], 'string', 'max' => 100],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'order_id' => 'Order ID',
            'product_id' => 'Product ID',
            'product_name' => 'Product Name',
            'price' => 'Price',
            'qty' => 'Qty',
        ];
    }

}
