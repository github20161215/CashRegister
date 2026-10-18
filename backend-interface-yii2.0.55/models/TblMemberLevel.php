<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_member_level".
 *
 * @property int $id
 * @property int|null $store_id
 * @property string $name
 * @property int|null $level
 * @property float|null $discount
 * @property float|null $upgrade_threshold
 * @property float|null $recharge_gift
 * @property int|null $points_rate
 * @property string|null $description
 * @property int|null $sort
 * @property int|null $status
 * @property string|null $created_at
 * @property string|null $updated_at
 */
class TblMemberLevel extends \yii\db\ActiveRecord
{
    public static function tableName()
    {
        return 'tbl_member_level';
    }

    public function rules()
    {
        return [
            [['name'], 'required'],
            [['store_id', 'level', 'points_rate', 'sort', 'status'], 'integer'],
            [['discount', 'upgrade_threshold', 'recharge_gift'], 'number'],
            [['created_at', 'updated_at'], 'safe'],
            [['name'], 'string', 'max' => 50],
            [['description'], 'string', 'max' => 255],
        ];
    }

    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'store_id' => '门店ID',
            'name' => '等级名称',
            'level' => '等级数值',
            'discount' => '折扣百分比',
            'upgrade_threshold' => '升级所需消费',
            'recharge_gift' => '充值赠送比例',
            'points_rate' => '积分倍率',
            'description' => '权益描述',
            'sort' => '排序',
            'status' => '状态',
        ];
    }

    /**
     * 获取等级列表
     */
    public static function getList($storeId = 1)
    {
        return self::find()
            ->where(['store_id' => $storeId, 'status' => 1])
            ->orderBy(['level' => SORT_ASC, 'sort' => SORT_ASC])
            ->asArray()
            ->all();
    }

    /**
     * 根据消费金额计算应得等级
     */
    public static function calcLevel($totalConsume, $storeId = 1)
    {
        $levels = self::find()
            ->where(['store_id' => $storeId, 'status' => 1])
            ->andWhere(['<=', 'upgrade_threshold', $totalConsume])
            ->orderBy(['level' => SORT_DESC])
            ->one();
        return $levels ? $levels->id : 1;
    }
}
