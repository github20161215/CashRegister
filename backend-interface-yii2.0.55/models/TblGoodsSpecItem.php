<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_goods_spec_item".
 *
 * @property int $id
 * @property int $group_id
 * @property string $name
 * @property string|null $name_en
 * @property float|null $price_diff
 * @property int|null $sort
 * @property int|null $status
 * @property string|null $created_at
 * @property string|null $updated_at
 */
class TblGoodsSpecItem extends \yii\db\ActiveRecord
{
    public static function tableName()
    {
        return 'tbl_goods_spec_item';
    }

    public function rules()
    {
        return [
            [['group_id', 'name'], 'required'],
            [['group_id', 'sort', 'status'], 'integer'],
            [['price_diff'], 'number'],
            [['created_at', 'updated_at'], 'safe'],
            [['name', 'name_en'], 'string', 'max' => 100],
        ];
    }

    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'group_id' => '规格组ID',
            'name' => '规格项名称',
            'name_en' => '英文名',
            'price_diff' => '加价金额',
            'sort' => '排序',
            'status' => '状态',
        ];
    }

    public function getGroup()
    {
        return $this->hasOne(TblGoodsSpecGroup::class, ['id' => 'group_id']);
    }
}
