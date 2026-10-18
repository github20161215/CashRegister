<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_member_logs".
 *
 * @property int $id
 * @property int $member_id 会员ID
 * @property string $type 类型：消费/储值/积分兑换
 * @property string $title 标题，如：堂食·8号桌
 * @property float $amount 金额（储值为正，消费为负）
 * @property string|null $pay_method 支付方式
 * @property int|null $points_change 积分变动
 * @property string|null $status 状态
 * @property string|null $remark 备注
 * @property string|null $created_at
 */
class TblMemberLogs extends \yii\db\ActiveRecord
{


    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return 'tbl_member_logs';
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [
            [['pay_method', 'remark'], 'default', 'value' => null],
            [['amount'], 'default', 'value' => 0.00],
            [['points_change'], 'default', 'value' => 0],
            [['status'], 'default', 'value' => '已完成'],
            [['member_id', 'type', 'title'], 'required'],
            [['member_id', 'points_change'], 'integer'],
            [['amount'], 'number'],
            [['created_at'], 'safe'],
            [['type', 'status'], 'string', 'max' => 20],
            [['title'], 'string', 'max' => 100],
            [['pay_method'], 'string', 'max' => 30],
            [['remark'], 'string', 'max' => 255],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'member_id' => 'Member ID',
            'type' => 'Type',
            'title' => 'Title',
            'amount' => 'Amount',
            'pay_method' => 'Pay Method',
            'points_change' => 'Points Change',
            'status' => 'Status',
            'remark' => 'Remark',
            'created_at' => 'Created At',
        ];
    }

}
