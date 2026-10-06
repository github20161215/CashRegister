<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_shop_config".
 *
 * @property int $id
 * @property string $shop_name 店铺名称
 * @property string|null $online_url 线上地址
 * @property string $status 营业中/已打烊
 * @property int|null $today_orders 今日线上订单
 * @property int|null $today_visits 今日访问量
 * @property int|null $on_sale_count 在售商品数
 * @property int|null $pending_count 待处理数
 * @property string|null $updated_at
 */
class TblShopConfig extends \yii\db\ActiveRecord
{


    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return 'tbl_shop_config';
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [
            [['online_url'], 'default', 'value' => null],
            [['status'], 'default', 'value' => '营业中'],
            [['pending_count'], 'default', 'value' => 0],
            [['shop_name'], 'required'],
            [['today_orders', 'today_visits', 'on_sale_count', 'pending_count'], 'integer'],
            [['updated_at'], 'safe'],
            [['shop_name'], 'string', 'max' => 100],
            [['online_url'], 'string', 'max' => 200],
            [['status'], 'string', 'max' => 20],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'shop_name' => 'Shop Name',
            'online_url' => 'Online Url',
            'status' => 'Status',
            'today_orders' => 'Today Orders',
            'today_visits' => 'Today Visits',
            'on_sale_count' => 'On Sale Count',
            'pending_count' => 'Pending Count',
            'updated_at' => 'Updated At',
        ];
    }

}
