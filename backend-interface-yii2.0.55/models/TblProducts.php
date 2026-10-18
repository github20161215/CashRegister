<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_products".
 *
 * @property int $id
 * @property string $name 菜品名称
 * @property string|null $category 分类
 * @property int $soldout 是否沽清（1沽清 0在售）
 * @property float $stock_qty 剩余份数
 * @property string|null $soldout_at 沽清时间
 * @property float $price 售价
 * @property int $sales 月售
 * @property string|null $created_at
 * @property string|null $updated_at
 */
class TblProducts extends \yii\db\ActiveRecord
{


    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return 'tbl_products';
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [
            [['category', 'soldout_at'], 'default', 'value' => null],
            [['sales'], 'default', 'value' => 0],
            [['price'], 'default', 'value' => 0.00],
            [['name'], 'required'],
            [['soldout', 'sales'], 'integer'],
            [['stock_qty', 'price'], 'number'],
            [['soldout_at', 'created_at', 'updated_at'], 'safe'],
            [['name'], 'string', 'max' => 100],
            [['category'], 'string', 'max' => 50],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'name' => 'Name',
            'category' => 'Category',
            'soldout' => 'Soldout',
            'stock_qty' => 'Stock Qty',
            'soldout_at' => 'Soldout At',
            'price' => 'Price',
            'sales' => 'Sales',
            'created_at' => 'Created At',
            'updated_at' => 'Updated At',
        ];
    }

}
