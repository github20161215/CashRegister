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

		// 点餐宝登录页没有 token，也没有收银机的 X-Machine-Code。
		// 与 tblgoods/login 共用 publicLoginShopCode()：令牌 > 机器码绑定 >
		// 唯一门店；多门店且无法确定时为空作用域，绝不跨店列出员工。
		$shopCode = $this->publicLoginShopCode();
		if ($shopCode === '') {
			return ['code' => 200, 'data' => []];
		}

		$hiddenRoles = \Yii::$app->db->createCommand(
			"SELECT `name` FROM tbl_roles WHERE shop_code = '' AND pos_visible = 0"
		)->queryColumn();

		$rows = \app\models\TblCashiers::find()
			->where(['shop_code' => $shopCode, 'status' => '正常'])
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


	/**
	 * 点餐宝：预约详情（B5-14）。
	 * 路由：index.php?r=tblgoods/waiter-reservation-detail（tokenRoutes）
	 * POST JSON: { reservationId? , tableId? }
	 *
	 * 店铺归属取登录员工 token 的门店，不取默认店；跨店 id 一律 404。
	 * 手机号只回 masked 值，不返回原始号码。
	 */
	public function actionWaiterReservationDetail()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$cashier = $this->requestTokenCashier();
		if (!$cashier) {
			return ['success' => false, 'code' => 401, 'message' => '登录已失效，请重新登录', 'data' => null];
		}
		$shop = (string)$cashier['shop_code'];
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$resvId = (int)($data['reservationId'] ?? 0);
		$tableId = (int)($data['tableId'] ?? 0);
		if ($resvId <= 0 && $tableId <= 0) {
			return ['success' => false, 'code' => 400, 'message' => '缺少预约或桌台参数', 'data' => null];
		}

		$db = \Yii::$app->db;
		$resv = null;
		$table = null;
		if ($tableId > 0) {
			$table = $db->createCommand(
				'SELECT Id, TableNo, Area, Status, Enabled, ReservationId, OrderId, People
				   FROM tbl_tables WHERE Id = :i AND shop_code = :c LIMIT 1',
				[':i' => $tableId, ':c' => $shop])->queryOne();
			if (!$table) {
				return ['success' => false, 'code' => 404, 'message' => '桌台不存在或不属于本店', 'data' => null];
			}
			if ($resvId <= 0) $resvId = (int)($table['ReservationId'] ?? 0);
		}
		if ($resvId > 0) {
			$resv = $db->createCommand(
				'SELECT * FROM tbl_reservations WHERE id = :i AND shop_code = :c LIMIT 1',
				[':i' => $resvId, ':c' => $shop])->queryOne();
		} elseif ($tableId > 0) {
			// 桌台未回写 ReservationId 时，取该桌最近一条待核销/已核销预约
			$resv = $db->createCommand(
				"SELECT * FROM tbl_reservations
				  WHERE shop_code = :c AND table_id = :t
				  ORDER BY FIELD(status, '待核销','已核销','已退','已过期'), id DESC LIMIT 1",
				[':c' => $shop, ':t' => $tableId])->queryOne();
		}
		if (!$resv) {
			return ['success' => false, 'code' => 404, 'message' => '预约不存在或不属于本店', 'data' => null];
		}
		if ($tableId <= 0) {
			$table = $db->createCommand(
				'SELECT Id, TableNo, Area, Status, Enabled, ReservationId, OrderId, People
				   FROM tbl_tables WHERE shop_code = :c AND (Id = :t OR ReservationId = :r) ORDER BY Id ASC LIMIT 1',
				[':c' => $shop, ':t' => (int)$resv['table_id'], ':r' => (int)$resv['id']])->queryOne();
		}

		$now = $this->shanghaiNow();
		$status = (string)$resv['status'];
		$statusCode = $this->reservationStatusCode($status);
		$endAt = (string)($resv['end_at'] ?? '');
		$notExpired = $endAt === '' || $endAt > $now;
		$payload = [
			'id'            => (int)$resv['id'],
			'depositNo'     => (string)$resv['deposit_no'],
			'customerName'  => (string)$resv['customer_name'],
			'phoneMasked'   => $this->waiterMaskPhone((string)$resv['phone']),
			'guestCount'    => (int)$resv['guest_count'],
			'bookDate'      => (string)($resv['book_date'] ?? ''),
			'bookTime'      => (string)($resv['book_time'] ?? ''),
			'startAt'       => (string)($resv['start_at'] ?? ''),
			'endAt'         => $endAt,
			'meal'          => (string)($resv['meal'] ?? ''),
			'keepMode'      => (string)($resv['keep_mode'] ?? ''),
			'depositAmount' => round((float)$resv['deposit_amount'], 2),
			'depositDest'   => (string)($resv['deposit_dest'] ?? ''),
			'status'        => $status,
			'statusCode'    => $statusCode,
			'canOpen'       => $status === '待核销' && $notExpired,
			'canCancel'     => $status === '待核销',
			'remark'        => (string)($resv['remark'] ?? ''),
			'tableCount'    => (int)($resv['table_count'] ?? 1),
			'tableId'       => (int)($resv['table_id'] ?? ($table['Id'] ?? 0)),
			'tableNo'       => (string)($resv['table_no'] ?? ($table['TableNo'] ?? '')),
			'area'          => (string)($resv['area'] ?? ($table['Area'] ?? '')),
			'orderId'       => (int)($resv['order_id'] ?? 0),
		];
		return ['success' => true, 'message' => '', 'data' => $payload];
	}


	/** 手机号脱敏：11 位显示 138****8000；其他长度保留首尾，中间打码。 */
	private function waiterMaskPhone(string $phone): string
	{
		$digits = preg_replace('/\D+/', '', trim($phone));
		$len = strlen((string)$digits);
		if ($len === 0) return '';
		if ($len >= 11) return substr($digits, 0, 3) . '****' . substr($digits, -4);
		if ($len > 4) return substr($digits, 0, 2) . str_repeat('*', $len - 4) . substr($digits, -2);
		return str_repeat('*', $len);
	}
}
