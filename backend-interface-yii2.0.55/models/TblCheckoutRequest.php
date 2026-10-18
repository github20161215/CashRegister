<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_CheckoutRequest".
 *
 * @property int $id
 * @property string|null $Items
 * @property float|null $TotalAmount
 */
class TblCheckoutRequest extends \yii\db\ActiveRecord
{


    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return 'tbl_CheckoutRequest';
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [
            [['Items'], 'default', 'value' => null],
            [['TotalAmount'], 'default', 'value' => 0],
            [['TotalAmount'], 'number'],
            [['Items'], 'string', 'max' => 300],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'Items' => 'Items',
            'TotalAmount' => 'Total Amount',
        ];
    }

}
