<?php

namespace app\models;

use Yii;

/**
 * This is the model class for table "tbl_shift".
 *
 * @property int $Id
 * @property string|null $Payments 收款方式汇总	字典类型，key 是支付方式（scan/cash/card/member/group/refund），value 是金额
 * @property int|null $DoneCount 已完成订单数	本班次正常结账的订单数量
 * @property int|null $RefundCount 已退款订单数	本班次发生退款的订单数量
 * @property int|null $PendingCount 挂单未结数	已下单但还没结账的订单数量
 * @property float|null $DiscountTotal 优惠总额	本班次所有订单的折扣 + 优惠券减免合计
 * @property float|null $TotalAmount 本班次实收合计	所有已结订单的实收金额总和
 * @property float|null $OpeningCash 备用金（开班）	开班时钱箱里预放的现金，用于找零
 * @property float|null $CashIncome 现金收入	本班次用现金支付的总额
 * @property float|null $CashExpense 现金支出	本班次退菜、备用等支出的现金
 * @property float|null $ExpectedCash 应有现金	系统计算的应有钱箱金额 = 备用金 + 现金收入 - 现金支出
 * @property float|null $ActualCash 实点现金	收银员实际清点钱箱得到的现金总额
 */
class TblShift extends \yii\db\ActiveRecord
{


    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return 'tbl_shift';
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [
            [['Payments'], 'default', 'value' => null],
            [['ActualCash'], 'default', 'value' => 0],
            [['DoneCount', 'RefundCount', 'PendingCount'], 'integer'],
            [['DiscountTotal', 'TotalAmount', 'OpeningCash', 'CashIncome', 'CashExpense', 'ExpectedCash', 'ActualCash'], 'number'],
            [['Payments'], 'string', 'max' => 100],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels()
    {
        return [
            'Id' => 'ID',
            'Payments' => 'Payments',
            'DoneCount' => 'Done Count',
            'RefundCount' => 'Refund Count',
            'PendingCount' => 'Pending Count',
            'DiscountTotal' => 'Discount Total',
            'TotalAmount' => 'Total Amount',
            'OpeningCash' => 'Opening Cash',
            'CashIncome' => 'Cash Income',
            'CashExpense' => 'Cash Expense',
            'ExpectedCash' => 'Expected Cash',
            'ActualCash' => 'Actual Cash',
        ];
    }

}
