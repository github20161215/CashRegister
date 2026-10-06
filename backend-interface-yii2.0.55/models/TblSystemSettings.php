<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_system_settings".
 *
 * @property int $id
 * @property string $setting_key 配置键
 * @property string $setting_value 配置值
 * @property string $setting_type 类型：bool/int/string/select
 * @property string|null $remark 说明
 * @property string|null $updated_at
 */
class TblSystemSettings extends \yii\db\ActiveRecord
{


    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return 'tbl_system_settings';
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [
            [['remark'], 'default', 'value' => null],
            [['setting_type'], 'default', 'value' => 'string'],
            [['setting_key', 'setting_value'], 'required'],
            [['updated_at'], 'safe'],
            [['setting_key'], 'string', 'max' => 50],
            [['setting_value'], 'string', 'max' => 200],
            [['setting_type'], 'string', 'max' => 20],
            [['remark'], 'string', 'max' => 255],
            [['setting_key'], 'unique'],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'setting_key' => 'Setting Key',
            'setting_value' => 'Setting Value',
            'setting_type' => 'Setting Type',
            'remark' => 'Remark',
            'updated_at' => 'Updated At',
        ];
    }

}
