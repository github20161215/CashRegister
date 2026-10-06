<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_deposits".
 *
 * @property int $id
 * @property string $order_no 订金单号
 * @property string $customer_name 客户姓名
 * @property string|null $event_type 事由，如 婚宴/公司年会/生日宴
 * @property string $phone 联系电话
 * @property string $reserve_time 预订时间
 * @property int $table_count 桌数
 * @property int $people_count 人数
 * @property float $amount 订金金额
 * @property string|null $pay_method 支付方式：微信/现金/银行卡
 * @property string $status 待核销/已核销/已退
 * @property string|null $remark 备注
 * @property string|null $created_at
 * @property string|null $verified_at 核销时间
 * @property string|null $refunded_at 退款时间
 */
class TblDeposits extends \yii\db\ActiveRecord
{


    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return 'tbl_deposits';
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [
            [['event_type', 'pay_method', 'remark', 'verified_at', 'refunded_at'], 'default', 'value' => null],
            [['people_count'], 'default', 'value' => 0],
            [['status'], 'default', 'value' => '待核销'],
            [['order_no', 'customer_name', 'phone', 'reserve_time', 'amount'], 'required'],
            [['reserve_time', 'created_at', 'verified_at', 'refunded_at'], 'safe'],
            [['table_count', 'people_count'], 'integer'],
            [['amount'], 'number'],
            [['order_no', 'customer_name', 'event_type'], 'string', 'max' => 50],
            [['phone', 'pay_method', 'status'], 'string', 'max' => 20],
            [['remark'], 'string', 'max' => 255],
            [['order_no'], 'unique'],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'order_no' => 'Order No',
            'customer_name' => 'Customer Name',
            'event_type' => 'Event Type',
            'phone' => 'Phone',
            'reserve_time' => 'Reserve Time',
            'table_count' => 'Table Count',
            'people_count' => 'People Count',
            'amount' => 'Amount',
            'pay_method' => 'Pay Method',
            'status' => 'Status',
            'remark' => 'Remark',
            'created_at' => 'Created At',
            'verified_at' => 'Verified At',
            'refunded_at' => 'Refunded At',
        ];
    }

}
