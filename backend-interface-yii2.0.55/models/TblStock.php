<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_stock".
 *
 * @property int $id 主键ID
 * @property string $code 菜品编号
 * @property string $name 菜品名称
 * @property string|null $sub_name 副标题/备注（如：招牌烤鱼原料）
 * @property string $unit 单位（份/条/斤/瓶）
 * @property string|null $category 菜品类型（热菜/配菜/饮品原料）
 * @property float $stock_qty 库存数量
 * @property float $warning_qty 预警值
 * @property float $avg_price 平均加权进价
 * @property int $enabled 是否启用库存（1启用 0不启用）
 * @property string|null $created_at 创建时间
 * @property string|null $updated_at 更新时间
 */
class TblStock extends \yii\db\ActiveRecord
{


    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return 'tbl_stock';
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [
            [['sub_name', 'category'], 'default', 'value' => null],
            [['unit'], 'default', 'value' => '份'],
            [['avg_price'], 'default', 'value' => 0.00],
            [['enabled'], 'default', 'value' => 1],
            [['code', 'name'], 'required'],
            [['stock_qty', 'warning_qty', 'avg_price'], 'number'],
            [['enabled'], 'integer'],
            [['created_at', 'updated_at'], 'safe'],
            [['code', 'category'], 'string', 'max' => 50],
            [['name', 'sub_name'], 'string', 'max' => 100],
            [['unit'], 'string', 'max' => 20],
            [['code'], 'unique'],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'code' => 'Code',
            'name' => 'Name',
            'sub_name' => 'Sub Name',
            'unit' => 'Unit',
            'category' => 'Category',
            'stock_qty' => 'Stock Qty',
            'warning_qty' => 'Warning Qty',
            'avg_price' => 'Avg Price',
            'enabled' => 'Enabled',
            'created_at' => 'Created At',
            'updated_at' => 'Updated At',
        ];
    }

}
