<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_store".
 *
 * @property int $id
 * @property string $store_name
 * @property string|null $store_code
 * @property string|null $phone
 * @property string|null $address
 * @property string|null $business_hours
 * @property int|null $status
 * @property string|null $created_at
 * @property string|null $updated_at
 */
class TblStore extends \yii\db\ActiveRecord
{
    public static function tableName()
    {
        return 'tbl_store';
    }

    public function rules()
    {
        return [
            [['store_name'], 'required'],
            [['status'], 'integer'],
            [['created_at', 'updated_at'], 'safe'],
            [['store_name', 'store_code', 'phone'], 'string', 'max' => 50],
            [['address', 'business_hours'], 'string', 'max' => 255],
        ];
    }

    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'store_name' => '门店名称',
            'store_code' => '门店编码',
            'phone' => '联系电话',
            'address' => '地址',
            'business_hours' => '营业时间',
            'status' => '状态',
            'created_at' => '创建时间',
            'updated_at' => '更新时间',
        ];
    }
}
