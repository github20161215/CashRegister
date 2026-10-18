<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_goods_addon".
 *
 * @property int $id
 * @property int|null $store_id
 * @property string|null $group_name
 * @property string $name
 * @property string|null $name_en
 * @property float|null $price
 * @property int|null $sort
 * @property int|null $status
 * @property string|null $created_at
 * @property string|null $updated_at
 */
class TblGoodsAddon extends \yii\db\ActiveRecord
{
    public static function tableName()
    {
        return 'tbl_goods_addon';
    }

    public function rules()
    {
        return [
            [['name'], 'required'],
            [['store_id', 'sort', 'status'], 'integer'],
            [['price'], 'number'],
            [['created_at', 'updated_at'], 'safe'],
            [['group_name', 'name', 'name_en'], 'string', 'max' => 100],
        ];
    }

    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'store_id' => '门店ID',
            'group_name' => '加料分组',
            'name' => '加料名称',
            'name_en' => '英文名',
            'price' => '加料价格',
            'sort' => '排序',
            'status' => '状态',
        ];
    }

    /**
     * 获取加料列表（按分组）
     */
    public static function getListByGroup($storeId = 1)
    {
        $addons = self::find()
            ->where(['store_id' => $storeId, 'status' => 1])
            ->orderBy(['group_name' => SORT_ASC, 'sort' => SORT_ASC])
            ->asArray()
            ->all();

        $result = [];
        foreach ($addons as $a) {
            $group = $a['group_name'] ?: '默认分组';
            if (!isset($result[$group])) {
                $result[$group] = ['group_name' => $group, 'items' => []];
            }
            $result[$group]['items'][] = [
                'id' => $a['id'],
                'name' => $a['name'],
                'name_en' => $a['name_en'],
                'price' => (float)$a['price'],
            ];
        }
        return array_values($result);
    }
}
