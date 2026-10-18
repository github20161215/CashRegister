<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_goods".
 *
 * @property int $id
 * @property string|null $Name
 * @property float|null $Price
 * @property string|null $Category
 * @property string|null $ImagePath
 */
class TblGoods extends \yii\db\ActiveRecord
{


    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return 'tbl_goods';
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [
            [['Name', 'Category', 'ImagePath'], 'default', 'value' => null],
            [['Price'], 'default', 'value' => 0],
            [['Price'], 'number'],
            [['Name', 'Category'], 'string', 'max' => 100],
            [['ImagePath'], 'string', 'max' => 500],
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
            'Category' => 'Category',
            'ImagePath' => 'Image Path',
        ];
    }

}
