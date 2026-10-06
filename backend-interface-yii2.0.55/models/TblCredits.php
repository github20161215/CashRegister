<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_credits".
 *
 * @property int $id
 * @property string $order_no 挂账单号
 * @property string $customer_name 客户名称（个人/企业）
 * @property string|null $event_desc 事由，如 生日宴 3 桌
 * @property string|null $contact_name 联系人
 * @property string|null $contact_phone 联系电话
 * @property float $amount 挂账金额
 * @property float $paid_amount 已结清金额
 * @property string $credit_time 挂账时间
 * @property string $due_date 约定结清日期
 * @property string $status 未结清/部分结清/已结清
 * @property string|null $remark 备注
 * @property string|null $created_at
 * @property string|null $settled_at 结清时间
 */
class TblCredits extends \yii\db\ActiveRecord
{


    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return 'tbl_credits';
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [
            [['event_desc', 'contact_name', 'contact_phone', 'remark', 'settled_at'], 'default', 'value' => null],
            [['paid_amount'], 'default', 'value' => 0.00],
            [['status'], 'default', 'value' => '未结清'],
            [['order_no', 'customer_name', 'amount', 'credit_time', 'due_date'], 'required'],
            [['amount', 'paid_amount'], 'number'],
            [['credit_time', 'due_date', 'created_at', 'settled_at'], 'safe'],
            [['order_no', 'contact_name'], 'string', 'max' => 50],
            [['customer_name', 'event_desc'], 'string', 'max' => 100],
            [['contact_phone', 'status'], 'string', 'max' => 20],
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
            'event_desc' => 'Event Desc',
            'contact_name' => 'Contact Name',
            'contact_phone' => 'Contact Phone',
            'amount' => 'Amount',
            'paid_amount' => 'Paid Amount',
            'credit_time' => 'Credit Time',
            'due_date' => 'Due Date',
            'status' => 'Status',
            'remark' => 'Remark',
            'created_at' => 'Created At',
            'settled_at' => 'Settled At',
        ];
    }

}
