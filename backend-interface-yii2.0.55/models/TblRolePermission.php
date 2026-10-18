<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_role_permission".
 *
 * @property int $id
 * @property int $role_id
 * @property string $permission_key
 * @property string|null $created_at
 */
class TblRolePermission extends \yii\db\ActiveRecord
{
    public static function tableName()
    {
        return 'tbl_role_permission';
    }

    public function rules()
    {
        return [
            [['role_id', 'permission_key'], 'required'],
            [['role_id'], 'integer'],
            [['created_at'], 'safe'],
            [['permission_key'], 'string', 'max' => 100],
        ];
    }

    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'role_id' => '角色ID',
            'permission_key' => '权限标识',
            'created_at' => '创建时间',
        ];
    }

    public function getRole()
    {
        return $this->hasOne(TblRole::class, ['id' => 'role_id']);
    }
}
