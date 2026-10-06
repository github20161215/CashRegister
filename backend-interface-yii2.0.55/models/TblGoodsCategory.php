<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_goods_category".
 *
 * @property int $id
 * @property int|null $store_id
 * @property string $name
 * @property string|null $name_en
 * @property int|null $sort
 * @property int|null $status
 * @property string|null $created_at
 * @property string|null $updated_at
 */
class TblGoodsCategory extends \yii\db\ActiveRecord
{
    public static function tableName()
    {
        return 'tbl_goods_category';
    }

    public function rules()
    {
        return [
            [['name'], 'required'],
            [['store_id', 'sort', 'status'], 'integer'],
            [['created_at', 'updated_at'], 'safe'],
            [['name', 'name_en'], 'string', 'max' => 100],
        ];
    }

    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'store_id' => '门店ID',
            'name' => '分类名称',
            'name_en' => '英文名',
            'sort' => '排序',
            'status' => '状态',
            'created_at' => '创建时间',
            'updated_at' => '更新时间',
        ];
    }

    /**
     * 获取分类列表（带菜品数量）
     */
    public static function getList($storeId = 1)
    {
        return self::find()
            ->where(['store_id' => $storeId, 'status' => 1])
            ->orderBy(['sort' => SORT_ASC, 'id' => SORT_ASC])
            ->asArray()
            ->all();
    }
}
