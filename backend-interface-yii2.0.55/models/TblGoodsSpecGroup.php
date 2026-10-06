<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_goods_spec_group".
 *
 * @property int $id
 * @property int|null $store_id
 * @property string $name
 * @property int|null $type
 * @property int|null $required
 * @property int|null $sort
 * @property int|null $status
 * @property string|null $created_at
 * @property string|null $updated_at
 */
class TblGoodsSpecGroup extends \yii\db\ActiveRecord
{
    public static function tableName()
    {
        return 'tbl_goods_spec_group';
    }

    public function rules()
    {
        return [
            [['name'], 'required'],
            [['store_id', 'type', 'required', 'sort', 'status'], 'integer'],
            [['created_at', 'updated_at'], 'safe'],
            [['name'], 'string', 'max' => 100],
        ];
    }

    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'store_id' => '门店ID',
            'name' => '规格组名称',
            'type' => '选择类型 1单选 2多选',
            'required' => '是否必选',
            'sort' => '排序',
            'status' => '状态',
        ];
    }

    public function getItems()
    {
        return $this->hasMany(TblGoodsSpecItem::class, ['group_id' => 'id'])
            ->orderBy(['sort' => SORT_ASC]);
    }

    /**
     * 获取全部规格组（含规格项）
     */
    public static function getAllWithItems($storeId = 1)
    {
        $groups = self::find()
            ->where(['store_id' => $storeId, 'status' => 1])
            ->orderBy(['sort' => SORT_ASC])
            ->all();

        $result = [];
        foreach ($groups as $g) {
            $items = [];
            foreach ($g->items as $item) {
                $items[] = [
                    'id' => $item->id,
                    'name' => $item->name,
                    'name_en' => $item->name_en,
                    'price_diff' => (float)$item->price_diff,
                ];
            }
            $result[] = [
                'id' => $g->id,
                'name' => $g->name,
                'type' => (int)$g->type,
                'required' => (int)$g->required,
                'items' => $items,
            ];
        }
        return $result;
    }
}
