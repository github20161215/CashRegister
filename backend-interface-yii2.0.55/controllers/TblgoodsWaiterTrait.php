<?php

namespace app\controllers;

/**
 * 点餐宝（waiter）域接口
 *
 * 按域拆分约定（trait 拆分 e7f240d）里的「点餐宝」域。
 * 当前只有登录前员工名册；后续点餐宝专属接口放这里。
 */
trait TblgoodsWaiterTrait
{
	/**
	 * 点餐宝登录页员工名册
	 * GET r=tblgoods/staff-roster（publicRoutes L0 公开）
	 *
	 * 为什么单独开接口而不复用 staff-list：点餐宝登录页是「登录前」调用，
	 * 既无 token 也无绑定机器码（点餐宝没有绑定流程），而 staff-list 落 L1
	 * 必然 401；staff-list 又是员工管理页数据源（含手机号明文/permissions），
	 * 不宜整体公开。本接口只返回选工号所需的最少字段，且仅含「正常」状态
	 * 员工，不含 pos_visible=0 的角色账号（如老板——只在老板助手出现）。
	 */
	public function actionStaffRoster()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

		$hiddenRoles = \Yii::$app->db->createCommand(
			"SELECT `name` FROM tbl_roles WHERE pos_visible = 0"
		)->queryColumn();

		$rows = \app\models\TblCashiers::find()
			->where(['shop_code' => $this->currentShopCode(), 'status' => '正常'])
			->orderBy(['id' => SORT_ASC])
			->asArray()
			->all();

		$list = [];
		foreach ($rows as $r) {
			if (in_array($r['role'], $hiddenRoles, true)) {
				continue; // 老板等管理侧角色：不出现在接单端
			}
			$list[] = [
				'employeeNo' => $r['employee_no'],
				'name'       => $r['name'],
				'role'       => $r['role'],
			];
		}

		return ['code' => 200, 'data' => $list];
	}
}
