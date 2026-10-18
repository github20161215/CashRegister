<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_goods_combo".
 *
 * @property int $id
 * @property int|null $store_id
 * @property int|null $category_id
 * @property string $name
 * @property string|null $name_en
 * @property float|null $price
 * @property float|null $original_price
 * @property string|null $image
 * @property string|null $description
 * @property string|null $items
 * @property int|null $sort
 * @property int|null $status
 * @property string|null $created_at
 * @property string|null $updated_at
 */
class TblGoodsCombo extends \yii\db\ActiveRecord
{
    public static function tableName()
    {
        return 'tbl_goods_combo';
    }

    public function rules()
    {
        return [
            [['name'], 'required'],
            [['store_id', 'category_id', 'sort', 'status'], 'integer'],
            [['price', 'original_price'], 'number'],
            [['items'], 'safe'],
            [['created_at', 'updated_at'], 'safe'],
            [['name', 'name_en'], 'string', 'max' => 100],
            [['image', 'description'], 'string', 'max' => 500],
        ];
    }

    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'store_id' => '门店ID',
            'category_id' => '分类ID',
            'name' => '套餐名称',
            'name_en' => '英文名',
            'price' => '套餐价',
            'original_price' => '原价',
            'image' => '图片',
            'description' => '描述',
            'items' => '套餐菜品JSON',
            'sort' => '排序',
            'status' => '状态',
        ];
    }

    public function getCategory()
    {
        return $this->hasOne(TblGoodsCategory::class, ['id' => 'category_id']);
    }

    /**
     * 获取套餐列表
     */
    public static function getList($storeId = 1, $categoryId = null)
    {
        $query = self::find()
            ->where(['store_id' => $storeId, 'status' => 1]);
        if ($categoryId) {
            $query->andWhere(['category_id' => $categoryId]);
        }
        return $query->orderBy(['sort' => SORT_ASC, 'id' => SORT_DESC])
            ->asArray()
            ->all();
    }
}
