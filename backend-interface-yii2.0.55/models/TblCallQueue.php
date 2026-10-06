<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_call_queue".
 *
 * @property int $id
 * @property string $call_no 取餐号，如 A-018
 * @property string $order_type 类型：堂食/外带/线上
 * @property string|null $table_no 桌号，如 8 号桌
 * @property string $status 制作中/待叫号/已叫号/已取餐
 * @property int $call_count 已叫号次数
 * @property string|null $ready_at 出餐时间
 * @property string|null $called_at 最近叫号时间
 * @property string|null $picked_at 取餐时间
 * @property int|null $wait_seconds 等待时长（秒）
 * @property string|null $created_at
 */
class TblCallQueue extends \yii\db\ActiveRecord
{


    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return 'tbl_call_queue';
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [
            [['table_no', 'ready_at', 'called_at', 'picked_at'], 'default', 'value' => null],
            [['status'], 'default', 'value' => '制作中'],
            [['wait_seconds'], 'default', 'value' => 0],
            [['call_no', 'order_type'], 'required'],
            [['call_count', 'wait_seconds'], 'integer'],
            [['ready_at', 'called_at', 'picked_at', 'created_at'], 'safe'],
            [['call_no', 'order_type', 'table_no', 'status'], 'string', 'max' => 20],
            [['call_no'], 'unique'],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'call_no' => 'Call No',
            'order_type' => 'Order Type',
            'table_no' => 'Table No',
            'status' => 'Status',
            'call_count' => 'Call Count',
            'ready_at' => 'Ready At',
            'called_at' => 'Called At',
            'picked_at' => 'Picked At',
            'wait_seconds' => 'Wait Seconds',
            'created_at' => 'Created At',
        ];
    }

}
