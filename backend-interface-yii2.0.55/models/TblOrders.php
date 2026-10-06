<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_orders".
 *
 * @property int $Id
 * @property string|null $OrderNo
 * @property string|null $TableNo
 * @property int|null $People
 * @property string|null $Status
 * @property string|null $Time
 * @property string|null $Cashier
 * @property string|null $Waiter
 * @property float|null $Amount
 * @property float|null $Subtotal
 * @property float|null $Discount
 * @property int|null $ItemCount
 * @property int|null $QtyCount
 * @property string|null $Dishes
 */
class TblOrders extends \yii\db\ActiveRecord
{


    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return 'tbl_orders';
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [
            [['OrderNo', 'TableNo', 'Status', 'Time', 'Cashier', 'Waiter', 'Dishes'], 'default', 'value' => null],
            [['QtyCount'], 'default', 'value' => 0],
            [['People', 'ItemCount', 'QtyCount'], 'integer'],
            [['Amount', 'Subtotal', 'Discount'], 'number'],
            [['Dishes'], 'string'],
            [['OrderNo', 'TableNo', 'Status', 'Time', 'Cashier', 'Waiter'], 'string', 'max' => 100],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels()
    {
        return [
            'Id' => 'ID',
            'OrderNo' => 'Order No',
            'TableNo' => 'Table No',
            'People' => 'People',
            'Status' => 'Status',
            'Time' => 'Time',
            'Cashier' => 'Cashier',
            'Waiter' => 'Waiter',
            'Amount' => 'Amount',
            'Subtotal' => 'Subtotal',
            'Discount' => 'Discount',
            'ItemCount' => 'Item Count',
            'QtyCount' => 'Qty Count',
            'Dishes' => 'Dishes',
        ];
    }

}
