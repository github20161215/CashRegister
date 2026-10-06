<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_CheckoutResponse".
 *
 * @property int $id
 * @property int|null $Success
 * @property int|null $SaleId
 * @property string|null $Message
 */
class TblCheckoutResponse extends \yii\db\ActiveRecord
{


    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return 'tbl_CheckoutResponse';
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [
            [['SaleId', 'Message'], 'default', 'value' => null],
            [['Success'], 'default', 'value' => 0],
            [['Success', 'SaleId'], 'integer'],
            [['Message'], 'string', 'max' => 100],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'Success' => 'Success',
            'SaleId' => 'Sale ID',
            'Message' => 'Message',
        ];
    }

}
