<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_storages".
 *
 * @property int $id
 * @property string $voucher_no 凭证号
 * @property string $member_name 会员姓名
 * @property string $member_phone 会员手机号
 * @property string|null $member_level 会员等级
 * @property string $product_name 商品名称
 * @property string|null $spec 规格
 * @property int $quantity 数量
 * @property string|null $unit 单位
 * @property string $location 存放位置，如 A 区 3 号柜
 * @property string|null $remark 备注
 * @property string $status 在存/已取出
 * @property string $stored_at 存入时间
 * @property string|null $picked_at 取出时间
 * @property string|null $created_at
 */
class TblStorages extends \yii\db\ActiveRecord
{


    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return 'tbl_storages';
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [
            [['member_level', 'spec', 'remark', 'picked_at'], 'default', 'value' => null],
            [['quantity'], 'default', 'value' => 1],
            [['unit'], 'default', 'value' => '瓶'],
            [['status'], 'default', 'value' => '在存'],
            [['voucher_no', 'member_name', 'member_phone', 'product_name', 'location', 'stored_at'], 'required'],
            [['quantity'], 'integer'],
            [['stored_at', 'picked_at', 'created_at'], 'safe'],
            [['voucher_no', 'member_name', 'spec', 'location'], 'string', 'max' => 50],
            [['member_phone', 'member_level', 'status'], 'string', 'max' => 20],
            [['product_name'], 'string', 'max' => 100],
            [['unit'], 'string', 'max' => 10],
            [['remark'], 'string', 'max' => 255],
            [['voucher_no'], 'unique'],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'voucher_no' => 'Voucher No',
            'member_name' => 'Member Name',
            'member_phone' => 'Member Phone',
            'member_level' => 'Member Level',
            'product_name' => 'Product Name',
            'spec' => 'Spec',
            'quantity' => 'Quantity',
            'unit' => 'Unit',
            'location' => 'Location',
            'remark' => 'Remark',
            'status' => 'Status',
            'stored_at' => 'Stored At',
            'picked_at' => 'Picked At',
            'created_at' => 'Created At',
        ];
    }

}
