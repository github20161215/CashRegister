<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_cashiers".
 *
 * @property int $id
 * @property string $employee_no 工号
 * @property string $name 姓名
 * @property string|null $phone 手机号
 * @property string $password_hash 密码哈希
 * @property string $role 角色：收银员/店长/管理员
 * @property string|null $shop_code 所属门店编号
 * @property string $status 正常/停用
 * @property string|null $last_login_at 最后登录时间
 * @property int $must_change_password
 * @property string|null $created_at
 */
class TblCashiers extends \yii\db\ActiveRecord
{


    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return 'tbl_cashiers';
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [
            [['phone', 'shop_code', 'last_login_at'], 'default', 'value' => null],
            [['role'], 'default', 'value' => '收银员'],
            [['status'], 'default', 'value' => '正常'],
            [['employee_no', 'name', 'password_hash'], 'required'],
            [['last_login_at', 'created_at'], 'safe'],
            [['must_change_password'], 'integer'],
            [['employee_no', 'shop_code'], 'string', 'max' => 30],
            [['name'], 'string', 'max' => 50],
            [['phone', 'role', 'status'], 'string', 'max' => 20],
            [['password_hash'], 'string', 'max' => 200],
            [['employee_no'], 'unique'],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'employee_no' => 'Employee No',
            'name' => 'Name',
            'phone' => 'Phone',
            'password_hash' => 'Password Hash',
            'role' => 'Role',
            'shop_code' => 'Shop Code',
            'status' => 'Status',
            'last_login_at' => 'Last Login At',
            'created_at' => 'Created At',
            'must_change_password' => 'Must Change Password',
        ];
    }

}
