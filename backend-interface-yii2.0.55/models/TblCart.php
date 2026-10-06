<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_cart".
 *
 * @property int $id
 * @property string|null $Name
 * @property float|null $Price
 * @property int|null $Qty
 */
class TblCart extends \yii\db\ActiveRecord
{


    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return 'tbl_cart';
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [
            [['Name'], 'default', 'value' => null],
            [['Qty'], 'default', 'value' => 0],
            [['Price'], 'number'],
            [['Qty'], 'integer'],
            [['Name'], 'string', 'max' => 100],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'Name' => 'Name',
            'Price' => 'Price',
            'Qty' => 'Qty',
        ];
    }

}
