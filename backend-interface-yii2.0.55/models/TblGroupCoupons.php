<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_group_coupons".
 *
 * @property int $id
 * @property string $platform 平台：美团/抖音/饿了么/快手
 * @property string $coupon_name 券名称，如 双人套餐 5 折券
 * @property string $coupon_code 券码
 * @property float $deduct_amount 可抵扣金额
 * @property string|null $valid_from 有效期起
 * @property string|null $valid_to 有效期止
 * @property string|null $apply_store 适用门店
 * @property float|null $platform_subsidy 平台补贴金额
 * @property string $status 未使用/已核销
 * @property string|null $cashier 收银员
 * @property string|null $verified_at 核销时间
 * @property string|null $created_at
 */
class TblGroupCoupons extends \yii\db\ActiveRecord
{


    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return 'tbl_group_coupons';
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [
            [['valid_from', 'valid_to', 'cashier', 'verified_at'], 'default', 'value' => null],
            [['apply_store'], 'default', 'value' => '全部门店通用'],
            [['platform_subsidy'], 'default', 'value' => 0.00],
            [['status'], 'default', 'value' => '未使用'],
            [['platform', 'coupon_name', 'coupon_code', 'deduct_amount'], 'required'],
            [['deduct_amount', 'platform_subsidy'], 'number'],
            [['valid_from', 'valid_to', 'verified_at', 'created_at'], 'safe'],
            [['platform', 'status'], 'string', 'max' => 20],
            [['coupon_name'], 'string', 'max' => 100],
            [['coupon_code'], 'string', 'max' => 30],
            [['apply_store', 'cashier'], 'string', 'max' => 50],
            [['coupon_code'], 'unique'],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'platform' => 'Platform',
            'coupon_name' => 'Coupon Name',
            'coupon_code' => 'Coupon Code',
            'deduct_amount' => 'Deduct Amount',
            'valid_from' => 'Valid From',
            'valid_to' => 'Valid To',
            'apply_store' => 'Apply Store',
            'platform_subsidy' => 'Platform Subsidy',
            'status' => 'Status',
            'cashier' => 'Cashier',
            'verified_at' => 'Verified At',
            'created_at' => 'Created At',
        ];
    }

}
