<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_members".
 *
 * @property int $id 主键ID
 * @property string $card_no 卡号
 * @property string $name 姓名
 * @property string $phone 手机号
 * @property string $level 等级：普通/白银/黄金/铂金
 * @property float $balance 储值余额
 * @property int $points 可用积分
 * @property float $total_consume 累计消费
 * @property int $consume_count 消费次数
 * @property int $card_count 持有卡券数量
 * @property string|null $joined_at 入会日期
 * @property string|null $created_at
 * @property string|null $updated_at
 */
class TblMembers extends \yii\db\ActiveRecord
{


    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return 'tbl_members';
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [
            [['joined_at'], 'default', 'value' => null],
            [['level'], 'default', 'value' => '普通'],
            [['total_consume'], 'default', 'value' => 0.00],
            [['card_count'], 'default', 'value' => 0],
            [['card_no', 'name', 'phone'], 'required'],
            [['balance', 'total_consume'], 'number'],
            [['points', 'consume_count', 'card_count'], 'integer'],
            [['joined_at', 'created_at', 'updated_at'], 'safe'],
            [['card_no', 'name'], 'string', 'max' => 50],
            [['phone', 'level'], 'string', 'max' => 20],
            [['card_no'], 'unique'],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'card_no' => 'Card No',
            'name' => 'Name',
            'phone' => 'Phone',
            'level' => 'Level',
            'balance' => 'Balance',
            'points' => 'Points',
            'total_consume' => 'Total Consume',
            'consume_count' => 'Consume Count',
            'card_count' => 'Card Count',
            'joined_at' => 'Joined At',
            'created_at' => 'Created At',
            'updated_at' => 'Updated At',
        ];
    }

}
