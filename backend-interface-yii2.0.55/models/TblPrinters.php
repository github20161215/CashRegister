<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_printers".
 *
 * @property int $id
 * @property string $name 打印机名称
 * @property string $type 类型：小票机/厨打机/标签机
 * @property string $connection 连接方式：USB/网口/蓝牙
 * @property string|null $address 地址（MAC/IP）
 * @property string|null $paper_spec 纸张规格，如 80mm 热敏
 * @property string|null $extra 附加信息，如刀切正常
 * @property string $status 在线/离线
 * @property int|null $offline_minutes 离线分钟数
 * @property int $is_default 是否默认打印机
 * @property int $today_prints 今日打印张数
 * @property int $enabled 是否启用（1启用 0停用）
 * @property string|null $created_at
 * @property string|null $updated_at
 */
class TblPrinters extends \yii\db\ActiveRecord
{


    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return 'tbl_printers';
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [
            [['address', 'paper_spec', 'extra'], 'default', 'value' => null],
            [['status'], 'default', 'value' => '在线'],
            [['today_prints'], 'default', 'value' => 0],
            [['enabled'], 'default', 'value' => 1],
            [['name', 'type', 'connection'], 'required'],
            [['offline_minutes', 'is_default', 'today_prints', 'enabled'], 'integer'],
            [['created_at', 'updated_at'], 'safe'],
            [['name'], 'string', 'max' => 50],
            [['type', 'status'], 'string', 'max' => 20],
            [['connection', 'paper_spec'], 'string', 'max' => 30],
            [['address', 'extra'], 'string', 'max' => 100],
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
            'type' => 'Type',
            'connection' => 'Connection',
            'address' => 'Address',
            'paper_spec' => 'Paper Spec',
            'extra' => 'Extra',
            'status' => 'Status',
            'offline_minutes' => 'Offline Minutes',
            'is_default' => 'Is Default',
            'today_prints' => 'Today Prints',
            'enabled' => 'Enabled',
            'created_at' => 'Created At',
            'updated_at' => 'Updated At',
        ];
    }

}
