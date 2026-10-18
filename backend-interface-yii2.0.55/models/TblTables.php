<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_tables".
 *
 * @property int $Id
 * @property string|null $TableNo 桌号如 A01、B05
 * @property string|null $Area 区域大厅 / 包间 / 靠窗区
 * @property string|null $People 就餐人数这桌坐几个人
 * @property string|null $Status 桌台状态注释：空闲 / 用餐中 / 已预订 / 待清台
 * @property string|null $Waiter 负责服务员对接该桌的服务员
 * @property string|null $OrderedCount 已点菜品种类数已经下单多少个菜品
 * @property string|null $ServedCount 已上菜品数量已经端上桌的菜数
 * @property string|null $Amount 消费金额当前桌累计消费
 * @property string|null $Duration 用餐时长单位：分钟
 * @property string|null $OrderId 关联订单 ID绑定主订单编号
 * @property string|null $CustomerName 客户姓名预订人姓名
 * @property string|null $ReservedTime 预订时间预定到店时间
 * @property string|null $RemainingTime 剩余等待时间预订倒计时
 * @property string|null $Deposit 押金订台押金金额
 */
class TblTables extends \yii\db\ActiveRecord
{


    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return 'tbl_tables';
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [
            [['TableNo', 'Area', 'People', 'Status', 'Waiter', 'OrderedCount', 'ServedCount', 'Amount', 'Duration', 'OrderId', 'CustomerName', 'ReservedTime', 'RemainingTime', 'Deposit'], 'default', 'value' => null],
            [['TableNo', 'Area', 'People', 'Status', 'Waiter', 'OrderedCount', 'ServedCount', 'Amount', 'Duration', 'OrderId', 'CustomerName', 'ReservedTime', 'RemainingTime', 'Deposit'], 'string', 'max' => 100],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels()
    {
        return [
            'Id' => 'ID',
            'TableNo' => 'Table No',
            'Area' => 'Area',
            'People' => 'People',
            'Status' => 'Status',
            'Waiter' => 'Waiter',
            'OrderedCount' => 'Ordered Count',
            'ServedCount' => 'Served Count',
            'Amount' => 'Amount',
            'Duration' => 'Duration',
            'OrderId' => 'Order ID',
            'CustomerName' => 'Customer Name',
            'ReservedTime' => 'Reserved Time',
            'RemainingTime' => 'Remaining Time',
            'Deposit' => 'Deposit',
        ];
    }

}
