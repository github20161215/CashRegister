<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_stalls".
 *
 * @property int $id
 * @property string $name 档口名称
 * @property string $code 档口编号，如 A1、B2
 * @property string|null $printer_no 厨打机编号
 * @property string $status 营业中/已停业
 * @property string $printer_status 在线/离线/未绑定/已拆除
 * @property int|null $offline_minutes 离线分钟数
 * @property float $today_revenue 今日营业额
 * @property int $today_orders 今日订单数
 * @property string|null $created_at
 * @property string|null $updated_at
 */
class TblStalls extends \yii\db\ActiveRecord
{


    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return 'tbl_stalls';
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [
            [['printer_no'], 'default', 'value' => null],
            [['status'], 'default', 'value' => '营业中'],
            [['printer_status'], 'default', 'value' => '在线'],
            [['today_orders'], 'default', 'value' => 0],
            [['today_revenue'], 'default', 'value' => 0.00],
            [['name', 'code'], 'required'],
            [['offline_minutes', 'today_orders'], 'integer'],
            [['today_revenue'], 'number'],
            [['created_at', 'updated_at'], 'safe'],
            [['name', 'printer_no'], 'string', 'max' => 50],
            [['code', 'status', 'printer_status'], 'string', 'max' => 20],
            [['code'], 'unique'],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'name' => 'Name',
            'code' => 'Code',
            'printer_no' => 'Printer No',
            'status' => 'Status',
            'printer_status' => 'Printer Status',
            'offline_minutes' => 'Offline Minutes',
            'today_revenue' => 'Today Revenue',
            'today_orders' => 'Today Orders',
            'created_at' => 'Created At',
            'updated_at' => 'Updated At',
        ];
    }

}
