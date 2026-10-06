<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_role".
 *
 * @property int $id
 * @property int|null $store_id
 * @property string $name
 * @property string|null $description
 * @property string|null $permissions
 * @property int|null $sort
 * @property int|null $status
 * @property string|null $created_at
 * @property string|null $updated_at
 */
class TblRole extends \yii\db\ActiveRecord
{
    public static function tableName()
    {
        return 'tbl_role';
    }

    public function rules()
    {
        return [
            [['name'], 'required'],
            [['store_id', 'sort', 'status'], 'integer'],
            [['permissions'], 'safe'],
            [['created_at', 'updated_at'], 'safe'],
            [['name'], 'string', 'max' => 50],
            [['description'], 'string', 'max' => 255],
        ];
    }

    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'store_id' => '门店ID',
            'name' => '角色名称',
            'description' => '角色描述',
            'permissions' => '权限JSON',
            'sort' => '排序',
            'status' => '状态',
        ];
    }

    /**
     * 检查是否有权限
     */
    public function hasPermission($key)
    {
        $perms = json_decode($this->permissions, true);
        if (!$perms) return false;
        if (in_array('*', $perms)) return true;
        return in_array($key, $perms);
    }

    /**
     * 获取角色列表
     */
    public static function getList($storeId = 1)
    {
        return self::find()
            ->where(['store_id' => $storeId, 'status' => 1])
            ->orderBy(['sort' => SORT_ASC, 'id' => SORT_ASC])
            ->asArray()
            ->all();
    }
}
