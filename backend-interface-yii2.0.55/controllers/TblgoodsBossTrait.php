<?php

namespace app\controllers;

/**
 * TblgoodsController 业务域拆分 — Boss
 * 老板端（boss-*）：门店/员工/角色/权限/订单/报表/对账/菜品/分类/规格/加料/组合/活动/桌台/交接班等管理接口，以及 bossOk/bossFail 响应与老板令牌签发。
 *
 * 本 trait 合并进 TblgoodsController（方法间 private 交叉调用不受影响）；
 * 路由、鉴权壳（AuthGate / publicRoutes / tokenRoutes / orderKeyRoutes）见 TblgoodsController.php。
 * 由拆分工具按语义方法块生成，增量修改正常进行。
 */
trait TblgoodsBossTrait
{



	/* ===================== 老板端（老板助手 H5）=====================
	   与收银端共用同一套后台与数据库，差异：
	   1) 凭据用「手机号 + 密码」或「手机号 + 短信验证码」；
	   2) 只放行店长/管理员/老板角色；
	   3) 登录成功后签发 token，后续接口用 Authorization: Bearer <token> 鉴权；
	   4) 返回结构统一为 { code, message, data }，与前端 request.js 的约定一致。
	*/

	/**
	 * 老板端可登录的角色
	 * 与 tbl_roles 对应：老板（scope=all，全部门店）/ 店长（scope=shop，本店）/ 管理员。
	 * 「老板」角色已在 tbl_roles 中建好（is_system=1），不再是无对应记录的空角色。
	 */
	private function bossRoles()
	{
		return ['店长', '管理员', '老板'];
	}


	/** 老板端统一成功响应 */
	private function bossOk($data = [], $message = '')
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		return ['code' => 200, 'message' => $message, 'data' => $data];
	}


	/** 老板端统一失败响应 */
	private function bossFail($message, $code = 400, $extra = [])
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		return array_merge(['code' => $code, 'message' => $message, 'data' => null], $extra);
	}


	/** 门店资料编辑权限：老板（全部门店）或店长/管理员（本店） */
	private function canManageShop($boss)
	{
		$shop = (string)($boss->shop_code ?? '');
		if ($this->roleScope($boss->role, $shop) === 'all') return true;
		return in_array((string)$boss->role, ['店长', '管理员'], true);
	}


	/** 按手机号查老板端账号（不限店铺：老板可能在多店都有账号，取最早注册的一条） */
	private function findBossByPhone($phone)
	{
		return \app\models\TblCashiers::find()
			->where(['phone' => $phone])
			->andWhere(['in', 'role', $this->bossRoles()])
			->orderBy(['id' => SORT_ASC])
			->one();
	}


	/** 签发登录令牌（有效期 7 天；现有令牌有效时沿用并顺延，避免多端互踢） */
	private function issueBossToken($cashier)
	{
		$now = date('Y-m-d H:i:s');
		$existing = trim((string)($cashier->token ?? ''));
		$expires  = (string)($cashier->token_expires_at ?? '');

		// 同一员工可能同时在收银机和点餐宝登录（收银机常用店长/收银员工号）。
		// 旧实现每次登录都换新令牌，一端登录立即把另一端顶下线：点餐宝开台
		// 收到 401，只能提示「登录已过期，请重新登录」（2026-11-17 现场反馈）。
		// 现有令牌仍有效时沿用并顺延 7 天，避免多端互踢；已过期/已登出才签发新令牌。
		if ($existing !== '' && ($expires === '' || $expires >= $now)) {
			\Yii::$app->db->createCommand()->update('tbl_cashiers', [
				'token_expires_at' => date('Y-m-d H:i:s', time() + 7 * 86400),
				'last_login_at'    => $now,
			], ['id' => $cashier->id])->execute();
			return $existing;
		}

		$token = bin2hex(random_bytes(16));
		\Yii::$app->db->createCommand()->update('tbl_cashiers', [
			'token'            => $token,
			'token_expires_at' => date('Y-m-d H:i:s', time() + 7 * 86400),
			'last_login_at'    => $now,
		], ['id' => $cashier->id])->execute();
		return $token;
	}


	/** 取当前登录的老板账号（令牌无效返回 null） */
	private function currentBoss()
	{
		$header = (string)\Yii::$app->request->headers->get('Authorization', '');
		$token = trim(preg_replace('/^Bearer\s+/i', '', $header));
		if ($token === '') {
			$body = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
			$token = trim((string)($body['token'] ?? ''));
		}
		if ($token === '') {
			return null;
		}
		$cashier = \app\models\TblCashiers::find()->where(['token' => $token])->one();
		if (!$cashier) {
			return null;
		}
		if (!empty($cashier->token_expires_at) && date('Y-m-d H:i:s') > $cashier->token_expires_at) {
			return null;
		}
		if ($cashier->status !== '正常') {
			return null;
		}
		return $cashier;
	}


	/** 登录成功后的会话数据（用户 + 所在门店） */
	private function bossSessionPayload($cashier, $token)
	{
		$shop = \Yii::$app->db->createCommand(
			'SELECT shop_name, shop_code, business_type, phone, address, business_hours
			   FROM tbl_sys_shop_info WHERE shop_code = :c LIMIT 1',
			[':c' => (string)$cashier->shop_code])->queryOne() ?: [];

		return [
			'token' => $token,
			'mustChangePassword' => (int)$cashier->must_change_password === 1,
			'user'  => [
				'employeeNo' => $cashier->employee_no,
				'name'       => $cashier->name,
				'role'       => $cashier->role,
				'phone'      => (string)$cashier->phone,
			],
			'shop'  => [
				'shopCode'    => (string)$cashier->shop_code,
				'shopName'    => $shop['shop_name'] ?? '',
				'businessType'=> $shop['business_type'] ?? '',
				'address'     => $shop['address'] ?? '',
				'phone'       => $shop['phone'] ?? '',
			],
		];
	}


	/**
	 * 老板端「手机号 + 密码」登录
	 * POST JSON: { phone, password }
	 * 路由：index.php?r=tblgoods/boss-login
	 */
	public function actionBossLogin()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$phone    = preg_replace('/\D/', '', (string)($data['phone'] ?? ''));
		$password = (string)($data['password'] ?? '');

		if (!preg_match('/^1[3-9]\d{9}$/', $phone)) {
			return $this->bossFail('请输入正确的手机号');
		}
		if ($password === '') {
			return $this->bossFail('请输入密码');
		}

		$cashier = $this->findBossByPhone($phone);
		if (!$cashier) {
			return $this->bossFail('该手机号未开通老板端账号');
		}
		if ($cashier->status !== '正常') {
			return $this->bossFail('该账号已被停用，请联系管理员');
		}

		// 与收银端同一套连续输错锁定规则
		$maxFail = 5;
		$lockMinutes = 15;
		$now = date('Y-m-d H:i:s');

		if (!empty($cashier->locked_until)) {
			if ($now < $cashier->locked_until) {
				return $this->bossFail('连续输错次数过多，账号已临时锁定，请稍后再试', 423, ['locked' => true]);
			}
			$cashier->fail_count = 0;
			$cashier->locked_until = null;
		}

		if (!password_verify($password, $cashier->password_hash)) {
			$cashier->fail_count = (int)$cashier->fail_count + 1;
			if ($cashier->fail_count >= $maxFail) {
				$cashier->locked_until = date('Y-m-d H:i:s', time() + $lockMinutes * 60);
				$cashier->save();
				$this->writeOpLog($cashier->employee_no, '老板端登录', $cashier->employee_no,
					"连续输错 {$maxFail} 次，账号已锁定 {$lockMinutes} 分钟", '警告', '老板助手');
				return $this->bossFail("连续输错 {$maxFail} 次，账号已锁定 {$lockMinutes} 分钟，可联系店长解锁", 423, ['locked' => true]);
			}
			$cashier->save();
			$left = $maxFail - $cashier->fail_count;
			return $this->bossFail("密码错误，还可尝试 {$left} 次");
		}

		$cashier->fail_count = 0;
		$cashier->locked_until = null;
		$cashier->save();

		$token = $this->issueBossToken($cashier);
		$this->writeOpLog($cashier->employee_no, '老板端登录', $cashier->employee_no,
			'手机号密码登录成功', '', '老板助手');

		return $this->bossOk($this->bossSessionPayload($cashier, $token), '登录成功');
	}


	/**
	 * 门店管理页数据（需登录）
	 * POST JSON: { token? }  或 请求头 Authorization: Bearer <token>
	 * 路由：index.php?r=tblgoods/boss-shop-info
	 */
	public function actionBossShopInfo()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}

		$shopCode = (string)$boss->shop_code;
		$db = \Yii::$app->db;
		// 数据范围：老板（角色 data_scope=all）看全部门店汇总，其余角色只看本店
		$cross = $this->isCrossShop($boss->role, (string)$boss->shop_code);

		$shop = $db->createCommand(
			'SELECT shop_name, shop_code, business_type, phone, address, business_hours
			   FROM tbl_sys_shop_info WHERE shop_code = :c LIMIT 1',
			[':c' => $shopCode])->queryOne() ?: [];

		// 各模块真实统计（本店过滤；跨门店角色改为全量汇总）
		if ($cross) {
			$tableCount  = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_tables')->queryScalar();
			$areaCount   = (int)$db->createCommand('SELECT COUNT(DISTINCT Area) FROM tbl_tables')->queryScalar();
			$memberCount = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_members')->queryScalar();
			$dishCount   = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_products')->queryScalar();
			$catCount    = (int)$db->createCommand('SELECT COUNT(DISTINCT category) FROM tbl_products')->queryScalar();
			$staffCount  = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_cashiers')->queryScalar();
			$deviceCount = (int)$db->createCommand("SELECT COUNT(*) FROM tbl_device_binds WHERE status = '正常'")->queryScalar();
		} else {
			$tableCount  = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_tables WHERE shop_code = :c', [':c' => $shopCode])->queryScalar();
			$areaCount   = (int)$db->createCommand('SELECT COUNT(DISTINCT Area) FROM tbl_tables WHERE shop_code = :c', [':c' => $shopCode])->queryScalar();
			$memberCount = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_members WHERE shop_code = :c', [':c' => $shopCode])->queryScalar();
			$dishCount   = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_products WHERE shop_code = :c', [':c' => $shopCode])->queryScalar();
			$catCount    = (int)$db->createCommand('SELECT COUNT(DISTINCT category) FROM tbl_products WHERE shop_code = :c', [':c' => $shopCode])->queryScalar();
			$staffCount  = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_cashiers WHERE shop_code = :c', [':c' => $shopCode])->queryScalar();
			$deviceCount = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_device_binds WHERE shop_code = :c AND status = :s', [':c' => $shopCode, ':s' => '正常'])->queryScalar();
		}
		$payCount    = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_payment_methods')->queryScalar();
		// 加料配置现在写在 tbl_addon_group / tbl_addon_item；tbl_goods_addon 是旧表，
		// 继续统计它会让「已配置加料」的首页始终显示未配置
		$addonCount  = $cross
			? (int)$db->createCommand('SELECT COUNT(*) FROM tbl_addon_group WHERE status = 1')->queryScalar()
			: (int)$db->createCommand('SELECT COUNT(*) FROM tbl_addon_group WHERE shop_code = :c AND status = 1',
				[':c' => $shopCode])->queryScalar();
		$addonItemCount = $cross
			? (int)$db->createCommand('SELECT COUNT(*) FROM tbl_addon_item i JOIN tbl_addon_group g ON g.id = i.group_id WHERE i.status = 1 AND g.status = 1')->queryScalar()
			: (int)$db->createCommand('SELECT COUNT(*) FROM tbl_addon_item i
			                            JOIN tbl_addon_group g ON g.id = i.group_id
			                           WHERE i.status = 1 AND g.status = 1 AND g.shop_code = :c',
				[':c' => $shopCode])->queryScalar();
		$promoCount  = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_marketing_campaign')->queryScalar();
		// 门店管理入口：门店总数 + 有收银设备在线的营业中门店数
		$shopCount      = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_sys_shop_info')->queryScalar();
		$openShopCount  = (int)$db->createCommand("SELECT COUNT(DISTINCT shop_code) FROM tbl_device_binds WHERE status = '正常'")->queryScalar();

		$num = function ($n, $unit) {
			return $n > 0 ? $n . $unit : '';
		};

		$groups = [
			[
				'title' => '门店与桌台',
				'items' => [
					['key' => 'shops',    'icon' => 'store',  'title' => '门店管理', 'desc' => '门店列表、营业状态、绑定码',
					 'right' => $shopCount ? "{$shopCount} 家 · {$openShopCount} 家营业中" : '暂无门店', 'ready' => true],
					['key' => 'tables',   'icon' => 'table',  'title' => '桌台管理', 'desc' => '区域划分、桌台增删、二维码',
					 'right' => $tableCount ? "{$areaCount} 区 · {$tableCount} 桌" : '暂无桌台', 'ready' => true],
					['key' => 'payments', 'icon' => 'pay',    'title' => '结账方式', 'desc' => '支付方式开关与排序',
					 'right' => $payCount ? "{$payCount} 种" : '未配置', 'ready' => $payCount > 0],
					['key' => 'addons',   'icon' => 'add-c',  'title' => '加料设置', 'desc' => '加料分组、加价',
					 'right' => $addonCount ? "{$addonCount} 组 · {$addonItemCount} 项" : '未配置', 'ready' => $addonCount > 0],
				],
			],
			[
				'title' => '营销',
				'items' => [
					['key' => 'members', 'icon' => 'member', 'title' => '会员管理', 'desc' => '会员资料、储值、等级',
					 'right' => $memberCount ? "{$memberCount} 人" : '暂无会员', 'ready' => true],
					['key' => 'promos',  'icon' => 'promo',  'title' => '优惠活动', 'desc' => '满减、折扣、优惠券',
					 'right' => $promoCount ? "{$promoCount} 个进行中" : '暂无活动', 'ready' => $promoCount > 0],
				],
			],
			[
				'title' => '扫码点餐',
				'items' => [
					['key' => 'scan-setting', 'icon' => 'scan', 'title' => '扫码点餐设置', 'desc' => '用餐方式、支付时机',
					 'right' => $tableCount ? '已启用' : '未启用', 'ready' => $tableCount > 0],
					['key' => 'table-qr',     'icon' => 'qr',   'title' => '桌台二维码', 'desc' => '下载、批量打印',
					 'right' => $tableCount ? "{$tableCount} 张" : '暂无桌台', 'ready' => $tableCount > 0],
				],
			],
			[
				'title' => '菜品与权限',
				'items' => [
					['key' => 'dishes', 'icon' => 'dish',  'title' => '菜品管理', 'desc' => '菜品、分类、规格、套餐',
					 'right' => $dishCount ? "{$dishCount} 个菜品 · {$catCount} 个分类" : '暂无菜品', 'ready' => true],
					['key' => 'staff',  'icon' => 'staff', 'title' => '员工与权限', 'desc' => '账号、角色、权限',
					 'right' => $staffCount ? "{$staffCount} 个账号" : '暂无账号', 'ready' => true],
				],
			],
		];

		return $this->bossOk([
			'shop' => [
				'shopName'      => $shop['shop_name'] ?? '',
				'shopCode'      => $shopCode,
				'businessType'  => $shop['business_type'] ?? '',
				'phone'         => $shop['phone'] ?? '',
				'address'       => $shop['address'] ?? '',
				'businessHours' => $shop['business_hours'] ?? '',
				// 有收银设备在线上即视为营业中
				'status'        => $deviceCount > 0 ? '营业中' : '待启用',
			],
			'user'  => [
				'employeeNo' => $boss->employee_no,
				'name'       => $boss->name,
				'role'       => $boss->role,
				'phone'      => (string)$boss->phone,
				// all = 老板（全部门店） / shop = 店长等（仅本店）
				'scope'      => $cross ? 'all' : 'shop',
				'scopeText'  => $cross ? '全部门店' : '本店',
			],
			'stats' => [
				'scope'         => $cross ? 'all' : 'shop',
				'scopeText'     => $cross ? '全部门店' : '本店',
				'shopCount'     => $shopCount,
				'openShopCount' => $openShopCount,
				'tableCount'  => $tableCount,
				'tableArea'   => $areaCount,
				'memberCount' => $memberCount,
				'dishCount'   => $dishCount,
				'dishCats'    => $catCount,
				'staffCount'  => $staffCount,
				'deviceCount' => $deviceCount,
			],
			'groups' => $groups,
		]);
	}


	/**
	 * 老板端：保存本店门店资料（名称 / 地址 / 电话 / 营业时间 / 业态）
	 * POST JSON: { shopName?, address?, phone?, businessHours?, businessType? }
	 * 路由：index.php?r=tblgoods/boss-shop-save
	 *
	 * 作用域固定为当前登录账号的 shop_code，绝不使用 currentShopCode()：
	 * 老板端网页没有机器码，若走默认店会把资料写到别的门店（2026-11-16 反馈）。
	 * 收银端 / 点餐宝 / H5 读取同一张 tbl_sys_shop_info，保存后自动同步，无需额外推送。
	 */
	public function actionBossShopSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}
		if (!$this->canManageShop($boss)) {
			return $this->bossFail('仅老板、店长或管理员可修改门店资料', 403);
		}

		$db = \Yii::$app->db;
		$shopCode = (string)$boss->shop_code;
		if ($shopCode === '') {
			return $this->bossFail('当前账号未绑定门店，无法保存门店资料');
		}

		$body = $this->requestBody();
		$map = [
			'shopName'      => 'shop_name',
			'address'       => 'address',
			'phone'         => 'phone',
			'businessHours' => 'business_hours',
			'businessType'  => 'business_type',
		];
		$upd = [];
		foreach ($map as $in => $col) {
			if (!array_key_exists($in, $body)) continue;
			$val = trim((string)$body[$in]);
			if ($col === 'shop_name') {
				if ($val === '') return $this->bossFail('门店名称不能为空');
				$val = mb_substr($val, 0, 100);
			} elseif ($col === 'address') {
				$val = mb_substr($val, 0, 200);
			} elseif ($col === 'phone') {
				$val = mb_substr($val, 0, 30);
			} elseif ($col === 'business_hours') {
				$val = mb_substr($val, 0, 50);
			} elseif ($col === 'business_type') {
				$val = mb_substr($val, 0, 20);
			}
			$upd[$col] = $val === '' ? null : $val;
		}
		if (!$upd) {
			return $this->bossFail('没有需要保存的内容');
		}

		$exists = $db->createCommand(
			'SELECT id FROM tbl_sys_shop_info WHERE shop_code = :c LIMIT 1',
			[':c' => $shopCode])->queryOne();
		if (!$exists) {
			return $this->bossFail('门店不存在，请联系管理员检查安装数据');
		}

		$upd['updated_at'] = date('Y-m-d H:i:s');
		$db->createCommand()->update('tbl_sys_shop_info', $upd, ['shop_code' => $shopCode])->execute();

		$shop = $db->createCommand(
			'SELECT shop_name, shop_code, business_type, phone, address, business_hours
			   FROM tbl_sys_shop_info WHERE shop_code = :c LIMIT 1',
			[':c' => $shopCode])->queryOne() ?: [];

		$this->writeOpLog($boss->employee_no, '修改门店资料', $shopCode,
			'门店名称/地址/联系方式已更新', '重要', '老板助手', (string)$boss->name);

		return $this->bossOk([
			'shop' => [
				'shopName'      => (string)($shop['shop_name'] ?? ''),
				'shopCode'      => (string)($shop['shop_code'] ?? $shopCode),
				'businessType'  => (string)($shop['business_type'] ?? ''),
				'phone'         => (string)($shop['phone'] ?? ''),
				'address'       => (string)($shop['address'] ?? ''),
				'businessHours' => (string)($shop['business_hours'] ?? ''),
			],
		], '门店资料已保存');
	}


	/**
	 * 老板端「门店列表」（门店管理 → 门店管理，分页展示全部门店）
	 * POST JSON: { page?, pageSize? }   pageSize 默认 10，最大 50
	 * 路由：index.php?r=tblgoods/boss-shop-list
	 * 说明：
	 *   - 营业状态 = 该门店是否有「正常」状态的收银设备；有 → 营业中，无 → 待启用；
	 *   - 每家门店铺带设备/桌台/员工/会员数量与最近绑定时间，供列表与详情展示。
	 */
	public function actionBossShopList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}

		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$page     = max(1, (int)($data['page'] ?? 1));
		$pageSize = (int)($data['pageSize'] ?? 10);
		if ($pageSize < 1 || $pageSize > 50) $pageSize = 10;

		$db = \Yii::$app->db;
		$total = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_sys_shop_info')->queryScalar();
		$pages = max(1, (int)ceil($total / $pageSize));
		if ($page > $pages) $page = $pages;
		$offset = ($page - 1) * $pageSize;

		// LIMIT/OFFSET 已强制转 int，直接内插，避免 PDO 绑定字符串导致语法问题
		$rows = $db->createCommand(
			"SELECT id, shop_name, shop_code, business_type, phone, address, business_hours, updated_at
			   FROM tbl_sys_shop_info
			  ORDER BY id ASC
			  LIMIT $pageSize OFFSET $offset")->queryAll();

		// 按本页门店批量统计，避免 N+1
		$codes = array_values(array_filter(array_column($rows, 'shop_code')));
		$devMap = $tableMap = $staffMap = $memberMap = $lastBindMap = [];
		$shopCodeOfBoss = (string)$boss->shop_code;

		if ($codes) {
			// Yii2 的位置参数绑定要求键从 1 开始，这里统一改成命名参数（:c0、:c1 …），最稳妥
			$placeholders = [];
			$params = [];
			foreach ($codes as $i => $c) {
				$placeholders[] = ":c{$i}";
				$params[":c{$i}"] = $c;
			}
			$ph = implode(',', $placeholders);

			foreach ($db->createCommand(
				"SELECT shop_code, COUNT(*) c FROM tbl_device_binds
				  WHERE status = '正常' AND shop_code IN ($ph) GROUP BY shop_code", $params)->queryAll() as $r) {
				$devMap[$r['shop_code']] = (int)$r['c'];
			}
			foreach ($db->createCommand(
				"SELECT shop_code, COUNT(*) c FROM tbl_tables
				  WHERE shop_code IN ($ph) GROUP BY shop_code", $params)->queryAll() as $r) {
				$tableMap[$r['shop_code']] = (int)$r['c'];
			}
			foreach ($db->createCommand(
				"SELECT shop_code, COUNT(*) c FROM tbl_cashiers
				  WHERE shop_code IN ($ph) GROUP BY shop_code", $params)->queryAll() as $r) {
				$staffMap[$r['shop_code']] = (int)$r['c'];
			}
			foreach ($db->createCommand(
				"SELECT shop_code, COUNT(*) c FROM tbl_members
				  WHERE shop_code IN ($ph) GROUP BY shop_code", $params)->queryAll() as $r) {
				$memberMap[$r['shop_code']] = (int)$r['c'];
			}
			foreach ($db->createCommand(
				"SELECT shop_code, MAX(bound_at) t FROM tbl_device_binds
				  WHERE shop_code IN ($ph) GROUP BY shop_code", $params)->queryAll() as $r) {
				$lastBindMap[$r['shop_code']] = (string)$r['t'];
			}
		}

		$list = [];
		foreach ($rows as $r) {
			$code = (string)$r['shop_code'];
			$dev  = $devMap[$code] ?? 0;
			$list[] = [
				'shopId'        => (int)$r['id'],
				'shopCode'      => $code,
				'shopName'      => $r['shop_name'],
				'businessType'  => $r['business_type'] ?: '',
				'phone'         => $r['phone'] ?: '',
				'address'       => $r['address'] ?: '',
				'businessHours' => $r['business_hours'] ?: '',
				'status'        => $dev > 0 ? '营业中' : '待启用',
				'open'          => $dev > 0,
				'deviceCount'   => $dev,
				'tableCount'    => $tableMap[$code] ?? 0,
				'staffCount'    => $staffMap[$code] ?? 0,
				'memberCount'   => $memberMap[$code] ?? 0,
				'lastBindAt'    => $lastBindMap[$code] ?? '',
				'isCurrent'     => $code === $shopCodeOfBoss,
				'updatedAt'     => (string)($r['updated_at'] ?? ''),
			];
		}

		// 全量汇总（顶部统计条用）
		$openShopTotal  = (int)$db->createCommand("SELECT COUNT(DISTINCT shop_code) FROM tbl_device_binds WHERE status = '正常'")->queryScalar();
		$deviceTotal    = (int)$db->createCommand("SELECT COUNT(*) FROM tbl_device_binds WHERE status = '正常'")->queryScalar();

		return $this->bossOk([
			'list'     => $list,
			'total'    => $total,
			'page'     => $page,
			'pageSize' => $pageSize,
			'pages'    => $pages,
			'summary'  => [
				'shopTotal'   => $total,
				'openTotal'   => $openShopTotal,
				'pendingTotal'=> max(0, $total - $openShopTotal),
				'deviceTotal' => $deviceTotal,
			],
			'currentShopCode' => $shopCodeOfBoss,
		]);
	}


	/**
	 * 老板端「生成门店绑定码」（门店管理列表 → 每行的「绑定码」按钮）
	 * POST JSON: { shopCode, validMinutes?, terminalNo? }
	 * 路由：index.php?r=tblgoods/boss-bind-code
	 * 说明：为指定门店生成 8 位绑定码，10 分钟（可配）内有效、一次性；
	 *      生成时会把该门店尚未使用的旧码作废，避免一店多码造成混乱。
	 */
	public function actionBossBindCode()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}

		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = trim((string)($data['shopCode'] ?? ''));
		if ($shopCode === '') {
			return $this->bossFail('请选择要生成绑定码的门店');
		}

		$shop = \Yii::$app->db->createCommand(
			'SELECT shop_code, shop_name FROM tbl_sys_shop_info WHERE shop_code = :c LIMIT 1',
			[':c' => $shopCode])->queryOne();
		if (!$shop) {
			return $this->bossFail("门店 {$shopCode} 不存在，请刷新后重试");
		}

		$minutes = (int)($data['validMinutes'] ?? 10);
		if ($minutes < 5 || $minutes > 1440) $minutes = 10;

		$row = $this->createBindCodeRow($shopCode, (string)($data['terminalNo'] ?? ''), $minutes, true);

		$this->writeOpLog($boss->employee_no, '生成门店绑定码', $shopCode,
			"为门店「{$shop['shop_name']}」生成绑定码 {$row['code']}（{$minutes} 分钟内有效）",
			'重要', '老板助手', $boss->name);

		return $this->bossOk([
			'bindCode'     => $row['code'],
			'shopCode'     => $shopCode,
			'shopName'     => $shop['shop_name'],
			'validMinutes' => $row['minutes'],
			'createdAt'    => $row['createdAt'],
			'expiresAt'    => $row['expiresAt'],
		], '绑定码已生成');
	}


	/**
	 * 老板端「操作日志查询」（门店管理 → 顶部「日志查询」入口）
	 * POST JSON: { page?, pageSize?, role?, operatorNo?, keyword? }
	 * 路由：index.php?r=tblgoods/boss-oplog-list
	 * 说明：
	 *   1) 范围限定为登录账号所在门店的员工操作记录（含这些员工操作其它门店时的留痕），
	 *      以及无工号的系统日志（仅在「全部」视图下展示）；
	 *   2) 日志表本身不落角色，这里用工号回查 tbl_cashiers.role 做映射，
	 *      既避免跨表 JOIN 的字符集排序冲突，也省去每次查询的额外开销；
	 *   3) 支持按「角色」「指定工号」「关键词」筛选；分页为游标式（beforeId/afterId），
	 *      深翻页不退化；角色页签条数与顶部汇总 = 日汇总表 tbl_oplog_daily（夜间任务维护，
	 *      见 oplog_maintenance.php）+ 当天实时补算，不再对日志全表 GROUP BY。
	 * 注意：方法名必须写成 BossOplog（不能是 BossOpLog），否则路由会变成 boss-op-log-list 而 404。
	 */
	public function actionBossOplogList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}

		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$page     = max(1, (int)($data['page'] ?? 1));
		$pageSize = (int)($data['pageSize'] ?? 10);
		if ($pageSize < 1 || $pageSize > 50) $pageSize = 10;

		$role       = trim((string)($data['role'] ?? ''));
		$operatorNo = trim((string)($data['operatorNo'] ?? ''));
		$keyword    = trim((string)($data['keyword'] ?? ''));

		// ---- 1. 数据范围 + 员工：工号 → 姓名 / 角色 ---------------------------
		$scope    = $this->bossLogScope($boss);
		$db       = $scope['db'];
		$shopCode = $scope['shopCode'];
		$cross    = $scope['cross'];
		$scopeTxt = $scope['scopeText'];
		$roleOf   = $scope['roleOf'];
		$nameOf   = $scope['nameOf'];
		$staffNos = $scope['staffNos'];

		// ---- 2. 筛选条件 ------------------------------------------------------
		$where  = [];
		$params = [];
		$namedIn = function ($nos, $prefix, &$params) {
			$ph = [];
			foreach ($nos as $i => $no) {
				$ph[] = ":{$prefix}{$i}";
				$params[":{$prefix}{$i}"] = $no;
			}
			return implode(',', $ph);
		};

		if ($role !== '' && $role !== '全部') {
			$nos = [];
			foreach ($roleOf as $no => $r) {
				if ($r === $role) $nos[] = $no;
			}
			if (!$nos) $nos = ['__none__'];   // 该角色没有员工 → 空结果
			$where[] = 'operator_no IN (' . $namedIn($nos, 'r', $params) . ')';
		} elseif ($operatorNo !== '') {
			$where[] = 'operator_no = :on';
			$params[':on'] = $operatorNo;
		} else {
			// 全部：本店员工 + 无工号的系统日志
			$in = $staffNos ? $namedIn($staffNos, 's', $params) : "''";
			$where[] = "(operator_no IN ({$in}) OR operator_no = '')";
		}

		if ($keyword !== '') {
			$kw = '%' . $keyword . '%';
			$where[] = "(action LIKE :kw1 OR target LIKE :kw2 OR detail LIKE :kw3 OR operator_name LIKE :kw4)";
			$params[':kw1'] = $kw;
			$params[':kw2'] = $kw;
			$params[':kw3'] = $kw;
			$params[':kw4'] = $kw;
		}
		$whereSql = $where ? (' WHERE ' . implode(' AND ', $where)) : '';

		// ---- 3. 游标分页（代替 LIMIT/OFFSET，日志再翻多深都不掉速）-----------
		// afterId：上一页（取比它新的 pageSize 条再倒序回来）；beforeId：下一页；都不传 = 第一页
		$beforeId = (int)($data['beforeId'] ?? 0);
		$afterId  = (int)($data['afterId'] ?? 0);

		$cursorSql    = '';
		$cursorParams = [];
		$orderDir     = 'DESC';
		if ($afterId > 0) {
			$cursorSql = ' AND id > :cafter';
			$cursorParams[':cafter'] = $afterId;
			$orderDir = 'ASC';
		} elseif ($beforeId > 0) {
			$cursorSql = ' AND id < :cbefore';
			$cursorParams[':cbefore'] = $beforeId;
		}

		// LIMIT 已强制转 int，直接内插，避免 PDO 把数字当字符串绑定
		$rows = $db->createCommand(
			"SELECT id, operator_no, operator_name, action, target, detail, level, device, created_at
			   FROM tbl_op_logs{$whereSql}{$cursorSql}
			  ORDER BY id {$orderDir}
			  LIMIT $pageSize", $params + $cursorParams)->queryAll();
		if ($orderDir === 'ASC') $rows = array_reverse($rows);

		$list = [];
		foreach ($rows as $r) {
			$no    = (string)$r['operator_no'];
			$level = (string)$r['level'];
			$name  = (string)$r['operator_name'];
			if ($name === '') $name = $nameOf[$no] ?? '系统';

			$list[] = [
				'id'         => (int)$r['id'],
				'time'       => (string)$r['created_at'],
				'operatorNo' => $no,
				'operator'   => $no === '' ? '系统' : $name,
				'role'       => $no === '' ? '系统' : ($roleOf[$no] ?? '其他'),
				'action'     => (string)$r['action'],
				'target'     => (string)$r['target'],
				'detail'     => (string)$r['detail'],
				'level'      => $level,
				'levelText'  => $level === 'danger' ? '敏感' : ($level === '重要' ? '重要' : ''),
				'device'     => (string)$r['device'],
			];
		}

		// ---- 4. 统计：历史走日汇总表 tbl_oplog_daily，当天实时补算 ------------
		// 开日志页不再对全表 GROUP BY / COUNT，页签和汇总秒出
		$histSql = $cross
			? "SELECT role, SUM(log_count) c, SUM(important_count) imp
			     FROM tbl_oplog_daily GROUP BY role"
			: "SELECT role, SUM(log_count) c, SUM(important_count) imp
			     FROM tbl_oplog_daily
			    WHERE shop_code = :hs OR role = '系统'
			    GROUP BY role";
		$histRole = [];
		foreach ($db->createCommand($histSql, $cross ? [] : [':hs' => $shopCode])->queryAll() as $g) {
			$histRole[(string)$g['role']] = ['c' => (int)$g['c'], 'imp' => (int)$g['imp']];
		}

		// 当天实时（范围口径与列表查询一致：本店员工 ∪ 无工号系统日志）
		$scopeParams = [];
		$scopeIn = $staffNos ? $namedIn($staffNos, 'g', $scopeParams) : "''";
		$scopeSql = "(operator_no IN ({$scopeIn}) OR operator_no = '')";
		$todayRole = [];
		foreach ($db->createCommand(
			"SELECT operator_no, COUNT(*) c, SUM(level <> '') imp FROM tbl_op_logs
			  WHERE {$scopeSql} AND created_at >= :t0 GROUP BY operator_no",
			$scopeParams + [':t0' => date('Y-m-d') . ' 00:00:00'])->queryAll() as $g) {
			$no = (string)$g['operator_no'];
			$r = $no === '' ? '系统' : ($roleOf[$no] ?? '其他');
			if (!isset($todayRole[$r])) $todayRole[$r] = ['c' => 0, 'imp' => 0];
			$todayRole[$r]['c']   += (int)$g['c'];
			$todayRole[$r]['imp'] += (int)$g['imp'];
		}

		// 历史 + 当天合并 → 页签条数 / 总数 / 重要数
		$roleCount = [];
		$scopeTotal = 0;
		$importantCount = 0;
		foreach (array_unique(array_merge(array_keys($histRole), array_keys($todayRole))) as $r) {
			$c = ($histRole[$r]['c'] ?? 0) + ($todayRole[$r]['c'] ?? 0);
			$roleCount[$r] = $c;
			$scopeTotal += $c;
			$importantCount += ($histRole[$r]['imp'] ?? 0) + ($todayRole[$r]['imp'] ?? 0);
		}
		$todayCount = array_sum(array_column($todayRole, 'c'));

		// 列表总数：带关键词/按工号筛选时实时 COUNT（idx_operator 索引，代价可控）；
		// 按角色或全部时直接取合并统计，不再 COUNT 全表
		if (($keyword !== '' || $operatorNo !== '') && !($role !== '' && $role !== '全部')) {
			$listTotal = (int)$db->createCommand("SELECT COUNT(*) FROM tbl_op_logs{$whereSql}", $params)->queryScalar();
		} elseif ($role !== '' && $role !== '全部') {
			$listTotal = $roleCount[$role] ?? 0;
		} else {
			$listTotal = $scopeTotal;
		}
		$pages = max(1, (int)ceil($listTotal / $pageSize));

		// 角色页签：常用角色在前，其余按条数追加
		$roleTabs = [['name' => '全部', 'count' => $scopeTotal]];
		foreach (['店长', '管理员', '老板', '经理', '收银员', '服务员', '后厨'] as $p) {
			if (isset($roleCount[$p])) {
				$roleTabs[] = ['name' => $p, 'count' => $roleCount[$p]];
				unset($roleCount[$p]);
			}
		}
		foreach ($roleCount as $r => $c) {
			$roleTabs[] = ['name' => $r, 'count' => $c];
		}

		return $this->bossOk([
			'list'     => $list,
			'total'    => $listTotal,
			'page'     => $page,
			'pageSize' => $pageSize,
			'pages'    => $pages,
			'role'     => $role,
			'scope'    => $cross ? 'all' : 'shop',
			'shop'     => [
				// 跨门店角色不指向具体门店，直接给出范围文案，前端原样展示
				'shopCode' => $cross ? 'ALL' : $shopCode,
				'shopName' => $cross ? '全部门店' : (string)$db->createCommand(
					'SELECT shop_name FROM tbl_sys_shop_info WHERE shop_code = :c LIMIT 1',
					[':c' => $shopCode])->queryScalar(),
			],
			'roles'    => $roleTabs,
			'summary'  => [
				'total'          => $scopeTotal,
				'todayCount'     => $todayCount,
				'importantCount' => $importantCount,
				'staffCount'     => count($roleOf),
				'scopeText'      => $scopeTxt,
			],
		]);
	}


	/**
	 * 老板端日志视图上下文：数据范围（跨店 / 本店）+ 员工工号映射
	 * 「操作日志列表」与「操作日志远程打印」共用，保证两处口径一致。
	 */
	private function bossLogScope($boss)
	{
		$db = \Yii::$app->db;
		$shopCode = (string)$boss->shop_code;
		// 数据范围：老板（角色 data_scope=all）覆盖全部门店，其余角色仅本店
		$cross = $this->isCrossShop($boss->role, (string)$boss->shop_code);

		$staff = $cross
			? $db->createCommand('SELECT employee_no, name, role FROM tbl_cashiers')->queryAll()
			: $db->createCommand('SELECT employee_no, name, role FROM tbl_cashiers WHERE shop_code = :c',
				[':c' => $shopCode])->queryAll();

		$roleOf = $nameOf = [];
		$staffNos = [];
		foreach ($staff as $s) {
			$no = (string)$s['employee_no'];
			if ($no === '') continue;
			$staffNos[]  = $no;
			$roleOf[$no] = (string)$s['role'];
			$nameOf[$no] = (string)$s['name'];
		}
		// 当前登录人始终纳入（登录人可能不挂在本店员工表里）
		$myNo = (string)$boss->employee_no;
		if ($myNo !== '' && !isset($roleOf[$myNo])) {
			$staffNos[]    = $myNo;
			$roleOf[$myNo] = (string)$boss->role;
			$nameOf[$myNo] = (string)$boss->name;
		}

		return [
			'db'        => $db,
			'shopCode'  => $shopCode,
			'cross'     => $cross,
			'scopeText' => $cross ? '全部门店' : '本店',
			'roleOf'    => $roleOf,
			'nameOf'    => $nameOf,
			'staffNos'  => array_values(array_unique($staffNos)),
		];
	}


	/**
	 * 操作日志远程打印（打印最近 N 条，默认 5 条）
	 * POST JSON: { limit?=5, role?, keyword?, operatorNo?, printerId?, ids? }
	 * 路由：index.php?r=tblgoods/boss-oplog-print
	 */
	public function actionBossOplogPrint()
	{
		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}

		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$limit = (int)($data['limit'] ?? 5);
		if ($limit < 1) $limit = 5;
		if ($limit > 50) $limit = 50;

		$role = trim((string)($data['role'] ?? ''));
		if ($role === '全部') $role = '';
		$operatorNo = trim((string)($data['operatorNo'] ?? ''));
		$keyword    = trim((string)($data['keyword'] ?? ''));
		$ids        = array_values(array_filter(array_map('intval', (array)($data['ids'] ?? []))));

		$scope = $this->bossLogScope($boss);
		$db    = $scope['db'];

		// ---- 1. 取要打印的日志（与列表同一套筛选口径）------------------------
		if ($ids) {
			$ph = [];
			$params = [];
			foreach ($ids as $i => $id) {
				$ph[] = ":pid{$i}";
				$params[":pid{$i}"] = $id;
			}
			$rows = $db->createCommand(
				"SELECT id, operator_no, operator_name, action, target, detail, level, device, created_at
				   FROM tbl_op_logs WHERE id IN (" . implode(',', $ph) . ")
				  ORDER BY id DESC LIMIT " . count($ids), $params)->queryAll();
		} else {
			$where  = [];
			$params = [];
			if ($role !== '') {
				$nos = [];
				foreach ($scope['roleOf'] as $no => $r) {
					if ($r === $role) $nos[] = $no;
				}
				if (!$nos) $nos = ['__none__'];      // 该角色没有员工 → 空结果
				$ph = [];
				foreach ($nos as $i => $no) {
					$ph[] = ":r{$i}";
					$params[":r{$i}"] = $no;
				}
				$where[] = 'operator_no IN (' . implode(',', $ph) . ')';
			} elseif ($operatorNo !== '') {
				$where[] = 'operator_no = :on';
				$params[':on'] = $operatorNo;
			} else {
				// 全部：本店员工 + 无工号的系统日志
				$list = $scope['staffNos'];
				if ($list) {
					$ph = [];
					foreach ($list as $i => $no) {
						$ph[] = ":s{$i}";
						$params[":s{$i}"] = $no;
					}
					$where[] = '(operator_no IN (' . implode(',', $ph) . ") OR operator_no = '')";
				} else {
					$where[] = "operator_no = ''";
				}
			}
			if ($keyword !== '') {
				$kw = '%' . $keyword . '%';
				$where[] = '(action LIKE :kw1 OR target LIKE :kw2 OR detail LIKE :kw3 OR operator_name LIKE :kw4)';
				$params[':kw1'] = $kw;
				$params[':kw2'] = $kw;
				$params[':kw3'] = $kw;
				$params[':kw4'] = $kw;
			}
			$whereSql = $where ? (' WHERE ' . implode(' AND ', $where)) : '';
			$rows = $db->createCommand(
				"SELECT id, operator_no, operator_name, action, target, detail, level, device, created_at
				   FROM tbl_op_logs{$whereSql}
				  ORDER BY id DESC
				  LIMIT {$limit}", $params)->queryAll();
		}

		if (!$rows) {
			return $this->bossFail('当前筛选下没有可打印的日志记录');
		}

		// ---- 2. 整理成票面行 ---------------------------------------------------
		$lines = [];
		foreach ($rows as $r) {
			$no   = (string)$r['operator_no'];
			$name = (string)$r['operator_name'];
			if ($name === '') {
				$name = $no === '' ? '系统' : ($scope['nameOf'][$no] ?? '其他');
			}
			$lv = (string)$r['level'];
			$lines[] = [
				'time'   => substr((string)$r['created_at'], 5),          // 10-02 00:36:20
				'level'  => $lv === 'danger' ? '敏感' : ($lv === '重要' ? '重要' : ''),
				'action' => (string)$r['action'],
				'target' => (string)$r['target'],
				'who'    => $no === '' ? '系统' : ($name . '（' . ($scope['roleOf'][$no] ?? '其他') . '）'),
				'detail' => (string)$r['detail'],
				'device' => (string)$r['device'],
			];
		}

		// ---- 3. 解析目标打印机 -------------------------------------------------
		$printer = $this->resolveNetPrinter($scope['shopCode'], (int)($data['printerId'] ?? 0));
		if (!$printer) {
			return $this->bossFail('未找到可用的网络小票机，请先在打印机配置里新增「网口 + IP:端口」');
		}

		// ---- 4. 组票 + 发送 ----------------------------------------------------
		$filterText = $this->bossOplogFilterText($role, $keyword, $operatorNo, $ids);
		$shopName = (string)$db->createCommand(
			'SELECT shop_name FROM tbl_sys_shop_info WHERE shop_code = :c LIMIT 1',
			[':c' => $scope['shopCode']])->queryScalar();
		if ($shopName === '') $shopName = $scope['scopeText'];

		$body = $this->oplogReceiptBody($shopName, $lines, $filterText, $printer['name']);

		// 干跑模式：只回票面文本、不发给打印机（排查排版 / 校验编码用）
		if (!empty($data['preview'])) {
			return $this->bossOk([
				'count'   => count($lines),
				'printer' => ['name' => $printer['name'], 'address' => $printer['ip'] . ':' . $printer['port']],
				'filter'  => $filterText,
				'preview' => true,
				'text'    => implode("\n", array_column($body, 't')),
			], '票面预览（未发送）');
		}

		$payload = $this->buildOplogReceipt($body);
		$err = '';
		if (!$this->dispatchNetPrint($scope['shopCode'], 'oplog', '', (int)$printer['id'], $printer['ip'], $printer['port'], $payload, $err)) {
			\Yii::warning('远程打印日志失败：' . $err . "（{$printer['ip']}:{$printer['port']}）", 'oplog');
			return $this->bossFail('打印失败：' . $err);
		}

		// ---- 5. 审计 + 计数 ----------------------------------------------------
		$this->writeOpLog(
			(string)$boss->employee_no,
			'远程打印日志',
			$scope['scopeText'],
			'打印最近 ' . count($lines) . ' 条 · ' . $printer['name'],
			'',
			'老板助手',
			(string)$boss->name
		);
		if (!empty($printer['id']) && !$this->printModeIsCloud($scope['shopCode'])) {
			$db->createCommand('UPDATE tbl_printers SET today_prints = today_prints + 1 WHERE id = :i',
				[':i' => (int)$printer['id']])->execute();
		}

		return $this->bossOk([
			'count'   => count($lines),
			'printer' => ['name' => $printer['name'], 'address' => $printer['ip'] . ':' . $printer['port']],
			'filter'  => $filterText,
		], '已发送到 ' . $printer['name']);
	}


	/** 打印范围文案（打在票面上，便于日后追溯是谁在什么筛选下打的） */
	private function bossOplogFilterText($role, $keyword, $operatorNo, $ids = [])
	{
		$parts = [];
		if ($ids) $parts[] = '指定 ' . count($ids) . ' 条';
		if ($role !== '') $parts[] = '角色：' . $role;
		if ($operatorNo !== '') $parts[] = '工号：' . $operatorNo;
		if ($keyword !== '') $parts[] = '关键词：' . $keyword;
		return $parts ? implode(' · ', $parts) : '全部记录';
	}


	/**
	 * 老板账号列表（仅 scope=all 的登录人可用）
	 * POST JSON: {}
	 * 路由：index.php?r=tblgoods/boss-account-list
	 * 返回 pos_visible=0 的角色账号（老板等），用于老板助手内自助管理。
	 */
	public function actionBossAccountList()
	{
		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}
		if ($this->roleScope($boss->role, (string)$boss->shop_code) !== 'all') {
			return $this->bossFail('仅老板（全部门店范围）可管理老板账号', 403);
		}

		$db = \Yii::$app->db;
		$hiddenRoles = $db->createCommand("SELECT `name` FROM tbl_roles WHERE shop_code = '' AND pos_visible = 0")->queryColumn();
		if (!$hiddenRoles) {
			$hiddenRoles = ['__none__'];
		}
		$ph = [];
		$params = [];
		foreach ($hiddenRoles as $i => $n) {
			$ph[] = ':r' . $i;
			$params[':r' . $i] = $n;
		}

		$rows = $db->createCommand(
			'SELECT id, employee_no, name, phone, role, shop_code, status, fail_count, locked_until, last_login_at, created_at
			   FROM tbl_cashiers WHERE role IN (' . implode(',', $ph) . ')
			  ORDER BY id ASC', $params)->queryAll();

		$shopNames = [];
		foreach ($db->createCommand('SELECT shop_code, shop_name FROM tbl_sys_shop_info')->queryAll() as $s) {
			$shopNames[$s['shop_code']] = $s['shop_name'];
		}

		$list = [];
		foreach ($rows as $r) {
			$locked = !empty($r['locked_until']) && date('Y-m-d H:i:s') < $r['locked_until'];
			$list[] = [
				'id'          => (int)$r['id'],
				'employeeNo'  => $r['employee_no'],
				'name'        => $r['name'],
				'phone'       => (string)$r['phone'],
				'role'        => $r['role'],
				'shopCode'    => (string)$r['shop_code'],
				'shopName'    => $shopNames[(string)$r['shop_code']] ?? '',
				'status'      => $r['status'] === '正常' ? '启用' : '停用',
				'locked'      => $locked,
				'lastLogin'   => (string)($r['last_login_at'] ?: ''),
			];
		}

		return $this->bossOk([
			'list'    => $list,
			'total'   => count($list),
			'roles'   => $hiddenRoles,
			'caller'  => ['employeeNo' => $boss->employee_no, 'name' => $boss->name],
		]);
	}


	/**
	 * 老板账号保存（新增 / 修改资料与密码，仅 scope=all 的登录人可用）
	 * POST JSON: { id?, name, phone, password?, status?, role? }
	 * 路由：index.php?r=tblgoods/boss-account-save
	 */
	public function actionBossAccountSave()
	{
		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}
		if ($this->roleScope($boss->role, (string)$boss->shop_code) !== 'all') {
			return $this->bossFail('仅老板（全部门店范围）可管理老板账号', 403);
		}

		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id       = (int)($data['id'] ?? 0);
		$name     = trim((string)($data['name'] ?? ''));
		$phone    = preg_replace('/\D/', '', (string)($data['phone'] ?? ''));
		$password = (string)($data['password'] ?? '');
		$status   = ($data['status'] ?? '') === '停用' ? '停用' : '正常';
		$role     = trim((string)($data['role'] ?? '老板'));

		if ($name === '' || mb_strlen($name) > 12) {
			return $this->bossFail('请输入姓名（12 字以内）');
		}
		// 编辑时允许 phone 留空 = 不修改手机号
		if ($phone !== '' && !preg_match('/^1[3-9]\d{9}$/', $phone)) {
			return $this->bossFail('请输入正确的手机号');
		}
		if ($id === 0 && $phone === '') {
			return $this->bossFail('请输入正确的手机号');
		}
		if ($password !== '' && strlen($password) < 6) {
			return $this->bossFail('密码至少 6 位');
		}

		$db = \Yii::$app->db;

		// 角色必须属于「收银端隐藏」角色
		$roleOk = $db->createCommand(
			"SELECT COUNT(*) FROM tbl_roles WHERE `name` = :n AND shop_code = '' AND pos_visible = 0",
			[':n' => $role])->queryScalar();
		if (!$roleOk) {
			return $this->bossFail('仅可创建收银端隐藏角色（如老板）的账号');
		}

		// 手机号全局唯一（老板端登录按手机号全局查找，避免撞号）
		if ($phone !== '') {
			$dup = $db->createCommand(
				'SELECT COUNT(*) FROM tbl_cashiers WHERE phone = :p AND id <> :id',
				[':p' => $phone, ':id' => $id])->queryScalar();
			if ((int)$dup > 0) {
				return $this->bossFail('该手机号已被使用');
			}
		}

		if ($id > 0) {
			$row = $db->createCommand(
				'SELECT id, employee_no, name, phone FROM tbl_cashiers WHERE id = :id LIMIT 1',
				[':id' => $id])->queryOne();
			if (!$row) {
				return $this->bossFail('账号不存在');
			}
			if ($phone === '') {
				$phone = (string)$row['phone'];   // 留空 = 保持原手机号
			}
			$upd = ['name' => $name, 'phone' => $phone, 'status' => $status];
			if ($password !== '') {
				$upd['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
				$upd['fail_count'] = 0;
				$upd['locked_until'] = null;
			}
			$db->createCommand()->update('tbl_cashiers', $upd, ['id' => $id])->execute();

			$this->writeOpLog($boss->employee_no, '修改老板账号', $row['employee_no'],
				"修改「{$name}」资料" . ($password !== '' ? '并重置密码' : ''), '重要', '老板助手');

			return $this->bossOk(['id' => $id], '账号已保存');
		}

		// 新增：工号 = 现有最大 GX 编号 + 1
		$maxNum = 1000;
		foreach ($db->createCommand('SELECT employee_no FROM tbl_cashiers')->queryColumn() as $no) {
			if (preg_match('/(\d{4})$/', (string)$no, $m)) {
				$maxNum = max($maxNum, (int)$m[1]);
			}
		}
		$newNo = 'GX' . ($maxNum + 1);

		$db->createCommand()->insert('tbl_cashiers', [
			'employee_no'   => $newNo,
			'name'          => $name,
			'phone'         => $phone,
			'password_hash' => password_hash($password !== '' ? $password : (string)random_int(100000, 999999), PASSWORD_DEFAULT),
			'role'          => $role,
			'parttime'      => 0,
			'shop_code'     => (string)$boss->shop_code,
			'status'        => $status,
			'permissions'   => '{}',
			'token'         => '',
		])->execute();
		$newId = (int)$db->getLastInsertID();

		$this->writeOpLog($boss->employee_no, '新建老板账号', $newNo,
			"新增「{$name}」（{$role}），手机号 {$phone}", '重要', '老板助手');

		return $this->bossOk(['id' => $newId, 'employeeNo' => $newNo], '账号已创建');
	}


	/**
	 * 老板账号启用/停用（仅 scope=all 的登录人可用）
	 * POST JSON: { id, status: 启用|停用 }
	 * 路由：index.php?r=tblgoods/boss-account-toggle
	 */
	public function actionBossAccountToggle()
	{
		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}
		if ($this->roleScope($boss->role, (string)$boss->shop_code) !== 'all') {
			return $this->bossFail('仅老板（全部门店范围）可管理老板账号', 403);
		}

		$data   = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id     = (int)($data['id'] ?? 0);
		$status = ($data['status'] ?? '') === '停用' ? '停用' : '正常';

		if ($id <= 0) {
			return $this->bossFail('缺少账号参数');
		}
		$row = \app\models\TblCashiers::findOne($id);
		if (!$row) {
			return $this->bossFail('账号不存在');
		}
		if ((int)$row->id === (int)$boss->id) {
			return $this->bossFail('不能停用当前登录的账号');
		}

		$row->status = $status;
		$row->save(false);

		if ($status === '停用') {
			// 停用即作废令牌（双保险：currentBoss 也会拦停用账号）
			\app\models\TblCashiers::updateAll(['token' => ''], ['id' => $id]);
		}
		// 同时清掉锁定状态，启用后可正常尝试登录
		\app\models\TblCashiers::updateAll(
			['fail_count' => 0, 'locked_until' => null],
			['id' => $id]
		);

		$this->writeOpLog($boss->employee_no, $status === '停用' ? '停用老板账号' : '启用老板账号',
			$row->employee_no, "「{$row->name}」已{$status}", '重要', '老板助手');

		return $this->bossOk(['id' => $id, 'status' => $status], "账号已{$status}");
	}


	/**
	 * 员工账号列表（收银端角色账号，按登录人店铺过滤）
	 * POST JSON: {}
	 * 路由：index.php?r=tblgoods/boss-staff-list
	 * 返回：{ list, total, stats{total,online,disabled}, roles, loginMethods{password,card} }
	 */
	public function actionBossStaffList()
	{
		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}
		if (!$this->canManageStaff($boss)) {
			return $this->bossFail('仅老板或店长可管理员工账号', 403);
		}
		$shop = (string)$boss->shop_code;

		$roles = $this->staffRoles($shop);
		$ph = [];
		$params = [':shop' => $shop];
		foreach ($roles as $i => $n) {
			$ph[] = ':r' . $i;
			$params[':r' . $i] = $n;
		}
		$rows = \Yii::$app->db->createCommand(
			'SELECT id, employee_no, name, phone, role, status, last_login_at, token, token_expires_at, created_at,
			        return_password_hash
			   FROM tbl_cashiers
			  WHERE role IN (' . implode(',', $ph) . ') AND shop_code = :shop
			  ORDER BY status ASC, id ASC', $params)->queryAll();

		$now = date('Y-m-d H:i:s');
		$list = [];
		$online = 0;
		$disabled = 0;
		foreach ($rows as $r) {
			$isOn = $r['status'] === '正常' && (string)$r['token'] !== ''
				&& !empty($r['token_expires_at']) && $r['token_expires_at'] > $now;
			if ($isOn) $online++;
			if ($r['status'] !== '正常') $disabled++;
			$list[] = [
				'id'          => (int)$r['id'],
				'employeeNo'  => $r['employee_no'],
				'name'        => $r['name'],
				'phone'       => (string)$r['phone'],
				'role'        => $r['role'],
				'status'      => $r['status'] === '正常' ? '启用' : '停用',
				'online'      => $isOn,
				'lastLoginAt' => (string)($r['last_login_at'] ?: ''),
				'createdAt'   => (string)($r['created_at'] ?: ''),
				// 只回是否已设置，绝不回哈希本身
				'hasReturnPwd' => (string)($r['return_password_hash'] ?? '') !== '',
			];
		}

		return $this->bossOk([
			'list'     => $list,
			'total'    => count($list),
			'stats'    => ['total' => count($list), 'online' => $online, 'disabled' => $disabled],
			'roles'    => $roles,
			'loginMethods' => [
				'password' => $this->shopSetting($shop, 'login_password', '1') === '1',
				'card'     => $this->shopSetting($shop, 'login_card', '0') === '1',
			],
		]);
	}


	/**
	 * 员工账号保存（新增 / 修改）
	 * POST JSON: { id?, employeeNo?, name, phone, password?, role, status?, returnPassword?, clearReturnPassword? }
	 * employeeNo 仅新增时生效（自定义工号，留空则自动生成 GX 编号）；工号是账号唯一标识，创建后不可改。
	 * returnPassword：收银退菜/撤单密码（4-8 位数字，同一密码）。留空=不修改；clearReturnPassword=true=清除。
	 * 路由：index.php?r=tblgoods/boss-staff-save
	 */
	public function actionBossStaffSave()
	{
		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}
		if (!$this->canManageStaff($boss)) {
			return $this->bossFail('仅老板或店长可管理员工账号', 403);
		}

		$data     = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id       = (int)($data['id'] ?? 0);
		$name     = trim((string)($data['name'] ?? ''));
		$phone    = preg_replace('/\D/', '', (string)($data['phone'] ?? ''));
		$password = (string)($data['password'] ?? '');
		$role     = trim((string)($data['role'] ?? ''));
		$status   = ($data['status'] ?? '') === '停用' ? '停用' : '正常';
		$employeeNo = trim((string)($data['employeeNo'] ?? ''));
		$returnPwd  = trim((string)($data['returnPassword'] ?? ''));
		$clearReturnPwd = !empty($data['clearReturnPassword']);

		if ($name === '' || mb_strlen($name) > 12) {
			return $this->bossFail('请输入姓名（12 字以内）');
		}
		// 自定义工号：仅新增时接受；2-20 位字母/数字/下划线/短横线，且全库唯一
		if ($id === 0 && $employeeNo !== '' && !preg_match('/^[A-Za-z0-9_-]{2,20}$/', $employeeNo)) {
			return $this->bossFail('工号只能填 2-20 位字母、数字、下划线或短横线');
		}
		if ($phone !== '' && !preg_match('/^1[3-9]\d{9}$/', $phone)) {
			return $this->bossFail('请输入正确的手机号');
		}
		if ($id === 0 && $phone === '') {
			return $this->bossFail('请输入正确的手机号');
		}
		if ($password !== '' && strlen($password) < 6) {
			return $this->bossFail('密码至少 6 位');
		}
		// 收银退菜/撤单密码：4-8 位纯数字（同一密码），与登录密码相互独立
		if ($returnPwd !== '' && !preg_match('/^\d{4,8}$/', $returnPwd)) {
			return $this->bossFail('退菜/撤单密码只能是 4-8 位数字');
		}
		$db = \Yii::$app->db;
		$shop = (string)$boss->shop_code;
		$bossIsOwner = $this->roleScope($boss->role, $shop) === 'all';
		// 目标员工归属门店：编辑时以员工现有门店为准（老板可跨店编辑），新增时用老板所在门店
		$targetShop = $shop;
		$currentRole = '';
		if ($id > 0) {
			$existing = $db->createCommand(
				'SELECT shop_code, role FROM tbl_cashiers WHERE id = :id LIMIT 1', [':id' => $id])->queryOne();
			if ($existing) {
				$currentRole = (string)$existing['role'];
				if ((string)$existing['shop_code'] !== '') $targetShop = (string)$existing['shop_code'];
			}
		}
		// B5 M1-R2：普通员工角色下拉/保存只接受 data_scope<>all 的角色；
		// 全门店角色只能由老板走 owner-only 接口分配。老板编辑既有全门店角色员工时，
		// 若角色未变化则允许保留（否则会锁死老板改姓名/手机号）。
		$assignable = in_array($role, $this->staffRoles($targetShop), true);
		$keepExistingOwnerRole = $bossIsOwner && $id > 0 && $role === $currentRole
			&& $this->isAllScopeGlobalRole($role);
		if (!$assignable && !$keepExistingOwnerRole) {
			if ($this->isAllScopeGlobalRole($role)) {
				if (!$bossIsOwner) {
					return $this->bossFail('全门店角色只能由老板分配，店长不能分配', 403);
				}
				return $this->bossFail('全门店角色需通过老板专用分配接口（boss-staff-assign-owner-role）');
			}
			return $this->bossFail('该角色不属于目标员工所在门店，不能分配');
		}

		// 手机号全局唯一
		if ($phone !== '') {
			$dup = $db->createCommand(
				'SELECT COUNT(*) FROM tbl_cashiers WHERE phone = :p AND id <> :id',
				[':p' => $phone, ':id' => $id])->queryScalar();
			if ((int)$dup > 0) {
				return $this->bossFail('该手机号已被使用');
			}
		}

		if ($id > 0) {
			$row = $db->createCommand(
				'SELECT id, employee_no, name, role, shop_code FROM tbl_cashiers WHERE id = :id LIMIT 1',
				[':id' => $id])->queryOne();
			if (!$row) {
				return $this->bossFail('账号不存在');
			}
			if ($this->roleScope($boss->role, (string)$boss->shop_code) !== 'all' && (string)$row['shop_code'] !== $shop) {
				return $this->bossFail('无权操作其他门店的员工', 403);
			}
			$oldPhone = $db->createCommand(
				'SELECT phone FROM tbl_cashiers WHERE id = :id', [':id' => $id])->queryScalar();
			$upd = [
				'name'   => $name,
				'phone'  => $phone !== '' ? $phone : (string)$oldPhone,
				'role'   => $role,
				'status' => $status,
			];
			if ($password !== '') {
				$upd['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
				$upd['fail_count'] = 0;
				$upd['locked_until'] = null;
			}
			// 退菜/撤单密码：清除 / 重新设置 / 留空不动，三种情况分开处理
			if ($clearReturnPwd) {
				$upd['return_password_hash'] = null;
			} elseif ($returnPwd !== '') {
				$upd['return_password_hash'] = password_hash($returnPwd, PASSWORD_DEFAULT);
			}
			$db->createCommand()->update('tbl_cashiers', $upd, ['id' => $id])->execute();
			if ($status === '停用') {
				$db->createCommand()->update('tbl_cashiers', ['token' => ''], ['id' => $id])->execute();
			}

			$rpLog = $clearReturnPwd ? '，清除退菜/撤单密码' : ($returnPwd !== '' ? '，设置退菜/撤单密码' : '');
			$this->writeOpLog($boss->employee_no, '修改员工账号', $row['employee_no'],
				"修改「{$name}」（{$role}）" . ($password !== '' ? '并重置密码' : '') . $rpLog, '重要', '老板助手');

			return $this->bossOk(['id' => $id], '账号已保存');
		}

		// 新增工号：优先用老板自定义的，留空则回退「现有最大 GX 编号 + 1」
		if ($employeeNo !== '') {
			$dupNo = $db->createCommand(
				'SELECT COUNT(*) FROM tbl_cashiers WHERE employee_no = :n',
				[':n' => $employeeNo])->queryScalar();
			if ((int)$dupNo > 0) {
				return $this->bossFail('该工号已被使用，请换一个');
			}
			$newNo = $employeeNo;
		} else {
			$maxNum = 1000;
			foreach ($db->createCommand('SELECT employee_no FROM tbl_cashiers')->queryColumn() as $no) {
				if (preg_match('/(\d{4})$/', (string)$no, $m)) {
					$maxNum = max($maxNum, (int)$m[1]);
				}
			}
			$newNo = 'GX' . ($maxNum + 1);
		}

		$db->createCommand()->insert('tbl_cashiers', [
			'employee_no'   => $newNo,
			'name'          => $name,
			'phone'         => $phone,
			'password_hash' => password_hash($password !== '' ? $password : (string)random_int(100000, 999999), PASSWORD_DEFAULT),
			'return_password_hash' => $returnPwd !== '' ? password_hash($returnPwd, PASSWORD_DEFAULT) : null,
			'role'          => $role,
			'parttime'      => 0,
			'shop_code'     => $shop,
			'status'        => $status,
			'permissions'   => '{}',
			'token'         => '',
		])->execute();
		$newId = (int)$db->getLastInsertID();

		$this->writeOpLog($boss->employee_no, '新建员工账号', $newNo,
			"新增「{$name}」（{$role}），手机号 {$phone}" . ($returnPwd !== '' ? '，已设退菜/撤单密码' : ''), '重要', '老板助手');

		return $this->bossOk(['id' => $newId, 'employeeNo' => $newNo], '账号已创建');
	}


	/**
	 * 员工账号启用/停用
	 * POST JSON: { id, status: 启用|停用 }
	 * 路由：index.php?r=tblgoods/boss-staff-toggle
	 */
	public function actionBossStaffToggle()
	{
		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}
		if (!$this->canManageStaff($boss)) {
			return $this->bossFail('仅老板或店长可管理员工账号', 403);
		}

		$data   = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id     = (int)($data['id'] ?? 0);
		$status = ($data['status'] ?? '') === '停用' ? '停用' : '正常';
		if ($id <= 0) {
			return $this->bossFail('缺少账号参数');
		}

		$row = \app\models\TblCashiers::findOne($id);
		if (!$row) {
			return $this->bossFail('账号不存在');
		}
		if ($this->roleScope($boss->role, (string)$boss->shop_code) !== 'all' && (string)$row->shop_code !== (string)$boss->shop_code) {
			return $this->bossFail('无权操作其他门店的员工', 403);
		}
		if ((int)$row->id === (int)$boss->id) {
			return $this->bossFail('不能停用当前登录的账号');
		}

		$row->status = $status;
		$row->save(false);
		\app\models\TblCashiers::updateAll(['token' => ''], ['id' => $id]);
		\app\models\TblCashiers::updateAll(['fail_count' => 0, 'locked_until' => null], ['id' => $id]);

		$this->writeOpLog($boss->employee_no, $status === '停用' ? '停用员工账号' : '启用员工账号',
			$row->employee_no, "「{$row->name}」已{$status}", '重要', '老板助手');

		return $this->bossOk(['id' => $id, 'status' => $status], "账号已{$status}");
	}


	/**
	 * 老板专用：把「全局全门店角色」分配给员工（M1-R2）。
	 * POST JSON: { id, role, confirm:'ASSIGN_ALL_SCOPE_ROLE' }
	 * 普通员工角色下拉/保存接口不接受 data_scope=all；只有本接口 + 老板令牌 + 显式确认可分配。
	 * 路由：index.php?r=tblgoods/boss-staff-assign-owner-role
	 */
	public function actionBossStaffAssignOwnerRole()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		$bossShop = (string)$boss->shop_code;
		if ($this->roleScope($boss->role, $bossShop) !== 'all') {
			return $this->bossFail('仅老板可分配全门店角色', 403);
		}

		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id = (int)($data['id'] ?? 0);
		$role = trim((string)($data['role'] ?? ''));
		$confirm = trim((string)($data['confirm'] ?? ''));
		if ($confirm !== 'ASSIGN_ALL_SCOPE_ROLE') {
			return $this->bossFail('分配全门店角色需要显式确认');
		}
		if ($id <= 0 || $role === '') return $this->bossFail('缺少员工或角色参数');

		$db = \Yii::$app->db;
		$target = $db->createCommand(
			'SELECT id, employee_no, name, role, shop_code FROM tbl_cashiers WHERE id = :id LIMIT 1',
			[':id' => $id])->queryOne();
		if (!$target) return $this->bossFail('员工账号不存在');

		// M1-R4 P2：与角色创建/更新共用同一把锁，保证冲突检查 + 写入原子串行
		$lock = $this->acquireRoleNameLock();
		if ($lock === '') {
			return $this->bossFail('角色数据正在变更，请稍后重试', 409);
		}
		try {

		$roleRow = $db->createCommand(
			"SELECT id, `name` FROM tbl_roles
			  WHERE `name` = :n AND shop_code = '' AND data_scope = 'all' LIMIT 1",
			[':n' => $role])->queryOne();
		if (!$roleRow) return $this->bossFail('目标角色不是可分配的全局全门店角色');

		// M1-R3：目标员工门店若存在同名门店角色，按名称解析会命中门店角色，
		// 写入全门店角色名会“分配成功但权限不生效”。必须 fail closed，且不改任何字段。
		$targetShop = (string)$target['shop_code'];
		if ($targetShop !== '') {
			$sameNameShopRole = (int)$db->createCommand(
				'SELECT COUNT(*) FROM tbl_roles WHERE `name` = :n AND shop_code = :s',
				[':n' => $role, ':s' => $targetShop])->queryScalar();
			if ($sameNameShopRole > 0) {
				return $this->bossFail(
					'目标员工门店存在同名角色「' . $role . '」，无法安全分配全门店角色',
					409,
					['conflict' => 'same_name_shop_role', 'shopCode' => $targetShop]
				);
			}
		}

		$db->createCommand()->update('tbl_cashiers', ['role' => $role], ['id' => $id])->execute();
		$this->writeOpLog($boss->employee_no, '分配全门店角色', (string)$target['employee_no'],
			'「' . $target['name'] . '」角色 ' . $target['role'] . ' → ' . $role, '重要', '老板助手', (string)$boss->name);
		return $this->bossOk(['id' => $id, 'role' => $role], '全门店角色已分配');
		} finally {
			$this->releaseRoleNameLock($lock);
		}
	}


	/**
	 * 角色权限读取（全部收银端角色 + 权限目录 + 各角色已勾选项）
	 * POST JSON: {}
	 * 路由：index.php?r=tblgoods/boss-role-perm
	 */
	public function actionBossRolePerm()
	{
		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}
		if (!$this->canManageStaff($boss)) {
			return $this->bossFail('仅老板或店长可配置角色权限', 403);
		}

		$bossShop = (string)$boss->shop_code;
		$isOwner = $this->roleScope($boss->role, $bossShop) === 'all';
		$catalog = $this->permCatalog();
		$roles = $this->editableRoles($bossShop, $isOwner);
		$db = \Yii::$app->db;

		$roleList = [];
		foreach ($roles as $name) {
			if ($isOwner) {
				$rows = $db->createCommand(
					"SELECT id, `name`, shop_code, is_system, pos_visible, permissions
					   FROM tbl_roles WHERE `name` = :n AND data_scope <> 'all'
					  ORDER BY shop_code ASC, id ASC",
					[':n' => $name])->queryAll();
			} else {
				$rows = $db->createCommand(
					"SELECT id, `name`, shop_code, is_system, pos_visible, permissions
					   FROM tbl_roles WHERE `name` = :n AND shop_code = :s AND data_scope <> 'all'
					  ORDER BY id ASC",
					[':n' => $name, ':s' => $bossShop])->queryAll();
			}
			foreach ($rows as $r) {
				$p = json_decode((string)$r['permissions'], true);
				if (!is_array($p)) $p = [];
				$checked = 0;
				$normalized = [];
				foreach ($catalog as $items) {
					foreach (array_keys($items) as $k) {
						$normalized[$k] = empty($p[$k]) ? 0 : 1;
						if ($normalized[$k]) $checked++;
					}
				}
				$roleList[] = [
					'id' => (int)$r['id'],
					'name' => (string)$r['name'],
					'shopCode' => (string)$r['shop_code'],
					'checked' => $checked,
					'permissions' => $normalized,
					'isSystem' => (int)$r['is_system'],
					'posVisible' => (int)$r['pos_visible'],
				];
			}
		}

		return $this->bossOk(['catalog' => $catalog, 'roles' => $roleList]);
	}


	/**
	 * 角色权限保存
	 * POST JSON: { role, permissions: { key: 0|1, ... } }
	 * 路由：index.php?r=tblgoods/boss-role-perm-save
	 */
	public function actionBossRolePermSave()
	{
		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}
		if (!$this->canManageStaff($boss)) {
			return $this->bossFail('仅老板或店长可配置角色权限', 403);
		}

		$data  = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$roleId = (int)($data['roleId'] ?? $data['id'] ?? 0);
		$role  = trim((string)($data['role'] ?? ''));
		$perms = (array)($data['permissions'] ?? []);
		$bossShop = (string)$boss->shop_code;
		$isOwner = $this->roleScope($boss->role, $bossShop) === 'all';
		$db = \Yii::$app->db;

		if ($roleId > 0) {
			$row = $db->createCommand(
				'SELECT id, `name`, shop_code, is_system, data_scope, permissions FROM tbl_roles WHERE id = :i LIMIT 1',
				[':i' => $roleId])->queryOne();
		} else {
			if ($role === '') return $this->bossFail('请选择正确的岗位角色');
			$params = [':n' => $role];
			$sql = 'SELECT id, `name`, shop_code, is_system, data_scope, permissions FROM tbl_roles WHERE `name` = :n';
			if ($isOwner) {
				$sql .= " AND (shop_code = :s OR shop_code = '') ORDER BY CASE WHEN shop_code = :s2 THEN 0 ELSE 1 END";
				$params[':s'] = $bossShop;
				$params[':s2'] = $bossShop;
			} else {
				$sql .= ' AND shop_code = :s';
				$params[':s'] = $bossShop;
			}
			$sql .= ' LIMIT 1';
			$row = $db->createCommand($sql, $params)->queryOne();
		}
		if (!$row) return $this->bossFail('角色不存在');
		if ((string)$row['data_scope'] === 'all') {
			return $this->bossFail('全门店角色固定全部权限，不可修改');
		}
		if (!$isOwner && (string)$row['shop_code'] !== $bossShop) {
			return $this->bossFail('无权修改其他门店或全局角色权限', 403);
		}
		if (!$isOwner && (int)$row['is_system'] === 1) {
			return $this->bossFail('店长不能修改全局内置角色权限', 403);
		}

		// 只接受目录内的键，值为 0/1（allowlist）
		$unknown = [];
		$clean = $this->normalizePermissions($perms, $unknown);

		$upd = [
			'permissions' => json_encode($clean, JSON_UNESCAPED_UNICODE),
			'updated_at'  => date('Y-m-d H:i:s'),
		];
		if ($this->roleHasUpdatedByColumn()) $upd['updated_by'] = (string)$boss->employee_no;
		$db->createCommand()->update('tbl_roles', $upd, ['id' => $row['id']])->execute();

		$on = array_sum($clean);
		$this->writeOpLog($boss->employee_no, '修改角色权限', (string)$row['name'],
			"调整「{$row['name']}」权限，开启 {$on} 项", '重要', '老板助手');

		return $this->bossOk(['role' => (string)$row['name'], 'roleId' => (int)$row['id'], 'checked' => $on], '权限已保存');
	}


	/** tbl_roles 是否已具备 updated_by（兼容未执行 M1 迁移的旧库） */
	private function roleHasUpdatedByColumn()
	{
		static $has = null;
		if ($has === null) {
			try {
				$has = (int)\Yii::$app->db->createCommand(
					"SELECT COUNT(*) FROM information_schema.COLUMNS
					  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_roles' AND COLUMN_NAME = 'updated_by'"
				)->queryScalar() > 0;
			} catch (\Throwable $e) {
				$has = false;
			}
		}
		return $has;
	}


	/**
	 * 角色管理列表（B5-05）
	 * POST JSON: {}
	 * 返回：{ roles:[{id,name,isSystem,posVisible,dataScope,permissions,checked,staffCount,remark}],
	 *        catalog:{组:{key:label}} }
	 * 路由：index.php?r=tblgoods/boss-role-list
	 */
	public function actionBossRoleList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		if (!$this->canManageStaff($boss)) {
			return $this->bossFail('仅老板或店长可管理角色', 403);
		}

		$db = \Yii::$app->db;
		$bossShop = (string)$boss->shop_code;
		$isOwner = $this->roleScope($boss->role, $bossShop) === 'all';
		$cols = 'id, `name`, shop_code, is_system, permissions, data_scope, pos_visible, remark, sort_order, created_at, updated_at';
		if ($this->roleHasUpdatedByColumn()) $cols .= ', updated_by';

		if ($isOwner) {
			$rows = $db->createCommand(
				"SELECT {$cols} FROM tbl_roles ORDER BY shop_code ASC, sort_order ASC, id ASC"
			)->queryAll();
		} else {
			// 店长：全局模板（只读）+ 本门店角色；同名时门店角色覆盖全局模板
			$rows = $db->createCommand(
				"SELECT {$cols} FROM tbl_roles
				  WHERE (shop_code = :s) OR (shop_code = '' AND pos_visible = 1 AND data_scope <> 'all')
				  ORDER BY CASE WHEN shop_code = :s2 THEN 0 ELSE 1 END, sort_order ASC, id ASC",
				[':s' => $bossShop, ':s2' => $bossShop])->queryAll();
		}
		$seen = [];
		$deduped = [];
		foreach ($rows as $r) {
			$name = (string)$r['name'];
			if (isset($seen[$name])) continue;
			$seen[$name] = true;
			$deduped[] = $r;
		}

		$staffCounts = [];
		foreach ($db->createCommand(
			'SELECT role, shop_code, COUNT(*) n FROM tbl_cashiers GROUP BY role, shop_code')->queryAll() as $r) {
			$staffCounts[(string)$r['role'] . "\0" . (string)$r['shop_code']] = (int)$r['n'];
		}

		$catalog = $this->permCatalog();
		$permKeys = [];
		foreach ($catalog as $items) foreach (array_keys($items) as $k) $permKeys[$k] = true;

		$list = [];
		foreach ($deduped as $r) {
			$perms = json_decode((string)($r['permissions'] ?? ''), true);
			if (!is_array($perms)) $perms = [];
			$isAll = (string)$r['data_scope'] === 'all';
			$isGlobal = (string)$r['shop_code'] === '';
			$checked = 0;
			$normalized = [];
			foreach (array_keys($permKeys) as $k) {
				$normalized[$k] = empty($perms[$k]) ? 0 : 1;
				if ($normalized[$k]) $checked++;
			}
			$staffCount = (string)$r['shop_code'] === ''
				? array_sum(array_map(static function ($k) use ($staffCounts, $r) {
					return strpos($k, (string)$r['name'] . "\0") === 0 ? $staffCounts[$k] : 0;
				}, array_keys($staffCounts)))
				: ($staffCounts[(string)$r['name'] . "\0" . (string)$r['shop_code']] ?? 0);
			$list[] = [
				'id'          => (int)$r['id'],
				'name'        => (string)$r['name'],
				'shopCode'    => (string)$r['shop_code'],
				'isSystem'    => (int)$r['is_system'] === 1,
				'posVisible'  => (int)$r['pos_visible'] === 1,
				'dataScope'   => $isAll ? 'all' : 'shop',
				'allPermissions' => $isAll,
				'permissions' => $isAll ? array_fill_keys(array_keys($permKeys), 1) : $normalized,
				'checked'     => $isAll ? count($permKeys) : $checked,
				'staffCount'  => $staffCount,
				'remark'      => (string)($r['remark'] ?? ''),
				'sortOrder'   => (int)($r['sort_order'] ?? 0),
				'updatedBy'   => (string)($r['updated_by'] ?? ''),
				'canEdit'     => !$isAll && ($isOwner || !$isGlobal),
				'canRename'   => !$isAll && (int)$r['is_system'] === 0 && ($isOwner || !$isGlobal),
				'canDelete'   => !$isAll && (int)$r['is_system'] === 0 && ($isOwner || !$isGlobal),
			];
		}
		return $this->bossOk(['roles' => $list, 'catalog' => $catalog, 'isOwner' => $isOwner]);
	}


	/**
	 * 角色保存：新增 / 重命名 / 复制 / 修改权限（B5-05）
	 * POST JSON:
	 *   { action:'create', name, permissions?, remark?, dataScope? }
	 *   { action:'update', id, name, permissions, remark?, dataScope? }
	 *   { action:'copy',   id, name }
	 * 约束：
	 *   - 权限 key 必须来自后端 allowlist，未知 key 直接拒绝；
	 *   - 系统内置角色允许改权限，但不允许重命名（代码按角色名做数据范围判断）；
	 *   - 角色名全局唯一。
	 * 路由：index.php?r=tblgoods/boss-role-save
	 */
	public function actionBossRoleSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		if (!$this->canManageStaff($boss)) {
			return $this->bossFail('仅老板或店长可管理角色', 403);
		}

		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$action = trim((string)($data['action'] ?? 'create'));
		$id = (int)($data['id'] ?? 0);
		$name = trim((string)($data['name'] ?? ''));
		$remark = trim((string)($data['remark'] ?? ''));
		$bossShop = (string)$boss->shop_code;
		$isOwner = $this->roleScope($boss->role, $bossShop) === 'all';
		// B5 M1-R1 P0-1：只有真正的全门店老板才能设置 all；店长请求一律强制 shop
		$scope = ($isOwner && ((string)($data['dataScope'] ?? 'shop') === 'all')) ? 'all' : 'shop';
		$db = \Yii::$app->db;

		if ($name === '' || mb_strlen($name) > 40) {
			return $this->bossFail('请输入角色名称（40 字以内）');
		}

		// M1-R4 P2：冲突检查 + 写入必须在同一把数据库命名锁内串行化
		$lock = $this->acquireRoleNameLock();
		if ($lock === '') {
			return $this->bossFail('角色数据正在变更，请稍后重试', 409);
		}
		try {

		if ($action === 'copy') {
			$src = $db->createCommand('SELECT * FROM tbl_roles WHERE id = :i LIMIT 1', [':i' => $id])->queryOne();
			if (!$src) return $this->bossFail('被复制的角色不存在');
			if ((string)$src['data_scope'] === 'all') {
				return $this->bossFail('全门店最高权限角色不可复制');
			}
			if (!$isOwner && (string)$src['shop_code'] !== '' && (string)$src['shop_code'] !== $bossShop) {
				return $this->bossFail('无权复制其他门店的角色', 403);
			}
			// 店长复制全局模板 → 强制落到本店；老板复制保持源角色门店归属
			$targetShop = $isOwner ? (string)$src['shop_code'] : $bossShop;
			$targetScope = $isOwner ? ((string)$src['data_scope'] === 'all' ? 'all' : 'shop') : 'shop';
			if ($targetScope === 'all') $targetShop = '';
			$dup = $db->createCommand(
				'SELECT id FROM tbl_roles WHERE `name` = :n AND shop_code = :s LIMIT 1',
				[':n' => $name, ':s' => $targetShop])->queryOne();
			if ($dup) return $this->bossFail('本门店已存在同名角色');
			if ($this->roleNameScopeConflict($name, $targetShop, $targetScope)) {
				return $this->bossFail($targetScope === 'all'
					? '全门店角色名不能与任何门店角色重名'
					: '门店角色名不能与全门店角色重名');
			}
			$maxSort = (int)$db->createCommand('SELECT IFNULL(MAX(sort_order), 0) FROM tbl_roles')->queryScalar();
			$cols = [
				'name' => $name,
				'shop_code' => $targetShop,
				'is_system' => 0,
				'permissions' => (string)($src['permissions'] ?? '{}'),
				'data_scope' => $targetScope,
				'pos_visible' => 1,
				'remark' => $remark !== '' ? $remark : (string)($src['remark'] ?? ''),
				'sort_order' => $maxSort + 1,
			];
			if ($this->roleHasUpdatedByColumn()) $cols['created_by'] = (string)$boss->employee_no;
			$db->createCommand()->insert('tbl_roles', $cols)->execute();
			$newId = (int)$db->getLastInsertID();
			$this->writeOpLog($boss->employee_no, '复制角色', $name, '复制自「' . $src['name'] . '」', '', '老板助手', (string)$boss->name);
			return $this->bossOk(['id' => $newId, 'name' => $name, 'shopCode' => $targetShop], '角色已复制');
		}

		if ($id > 0) {
			$role = $db->createCommand('SELECT * FROM tbl_roles WHERE id = :i LIMIT 1', [':i' => $id])->queryOne();
			if (!$role) return $this->bossFail('角色不存在');
			if ((string)$role['data_scope'] === 'all') {
				return $this->bossFail('全门店角色固定全部权限，不可修改');
			}
			if ((string)$role['data_scope'] !== 'all' && $scope === 'all') {
				return $this->bossFail('既有角色不能原地升级为全门店，请新建全局全门店角色');
			}
			if (!$isOwner && (string)$role['shop_code'] !== $bossShop) {
				return $this->bossFail('无权修改其他门店或全局角色', 403);
			}
			if (!$isOwner && (int)$role['is_system'] === 1) {
				return $this->bossFail('店长不能修改全局内置角色', 403);
			}
			$isSystem = (int)$role['is_system'] === 1;
			if ($isSystem && $scope === 'all') {
				return $this->bossFail('内置角色不可设为全门店范围');
			}
			if ($isSystem && $name !== (string)$role['name']) {
				return $this->bossFail('内置角色不可重命名，只能修改权限');
			}
			if ($name !== (string)$role['name']) {
				$dup = $db->createCommand(
					'SELECT id FROM tbl_roles WHERE `name` = :n AND shop_code = :s AND id <> :i LIMIT 1',
					[':n' => $name, ':s' => (string)$role['shop_code'], ':i' => $id])->queryOne();
				if ($dup) return $this->bossFail('本门店已存在同名角色');
				if ($this->roleNameScopeConflict($name, (string)$role['shop_code'], $scope, $id)) {
					return $this->bossFail('门店角色名不能与全门店角色重名');
				}
			}

			$permsIn = array_key_exists('permissions', $data) ? (array)$data['permissions'] : null;
			$unknown = [];
			$clean = $permsIn === null
				? (json_decode((string)$role['permissions'], true) ?: [])
				: $this->normalizePermissions($permsIn, $unknown);
			if ($unknown) {
				return $this->bossFail('权限包含未定义的 key：' . implode(', ', array_slice($unknown, 0, 10)),
					400, ['unknownPermissions' => array_values($unknown)]);
			}

			$upd = [
				'name' => $name,
				'permissions' => json_encode($clean, JSON_UNESCAPED_UNICODE),
				'data_scope' => $scope,
				'remark' => $remark,
				'updated_at' => date('Y-m-d H:i:s'),
			];
			if ($this->roleHasUpdatedByColumn()) $upd['updated_by'] = (string)$boss->employee_no;

			$tx = $db->beginTransaction();
			try {
				$db->createCommand()->update('tbl_roles', $upd, ['id' => $id])->execute();
				// 角色改名 → 只同步该角色归属门店的员工；全局角色跳过有同名门店角色的门店
				if ((string)$role['name'] !== $name) {
					if ((string)$role['shop_code'] !== '') {
						$db->createCommand()->update('tbl_cashiers', ['role' => $name],
							['role' => (string)$role['name'], 'shop_code' => (string)$role['shop_code']])->execute();
					} else {
						// 两表 shop_code 排序规则不同，先取门店列表再作为值传入，避免 1267
						$overrideShops = $db->createCommand(
							"SELECT shop_code FROM tbl_roles WHERE `name` = :n AND shop_code <> ''",
							[':n' => (string)$role['name']])->queryColumn();
						$cond = ['role' => (string)$role['name']];
						if ($overrideShops) {
							$cond = ['and', ['role' => (string)$role['name']], ['not in', 'shop_code', $overrideShops]];
						}
						$db->createCommand()->update('tbl_cashiers', ['role' => $name], $cond)->execute();
					}
				}
				$tx->commit();
			} catch (\Throwable $e) {
				if ($tx->isActive) $tx->rollBack();
				return $this->bossFail('保存失败：' . $e->getMessage());
			}
			$this->writeOpLog($boss->employee_no, '保存角色', $name,
				'权限开启 ' . array_sum($clean) . ' 项，数据范围：' . ($scope === 'all' ? '全部门店' : '仅本店'),
				'重要', '老板助手', (string)$boss->name);
			return $this->bossOk(['id' => $id, 'name' => $name, 'shopCode' => (string)$role['shop_code']], '角色已保存');
		}

		// 新增：店长只能建本店角色；老板可指定门店，data_scope=all 落为全局模板
		$targetShop = $isOwner ? trim((string)($data['shopCode'] ?? $bossShop)) : $bossShop;
		if ($scope === 'all') $targetShop = '';
		$dup = $db->createCommand(
			'SELECT id FROM tbl_roles WHERE `name` = :n AND shop_code = :s LIMIT 1',
			[':n' => $name, ':s' => $targetShop])->queryOne();
		if ($dup) return $this->bossFail('本门店已存在同名角色');
		if ($this->roleNameScopeConflict($name, $targetShop, $scope)) {
			return $this->bossFail($scope === 'all'
				? '全门店角色名不能与任何门店角色重名'
				: '门店角色名不能与全门店角色重名');
		}
		$permsIn = (array)($data['permissions'] ?? []);
		$unknown = [];
		$clean = $this->normalizePermissions($permsIn, $unknown);
		if ($unknown) {
			return $this->bossFail('权限包含未定义的 key：' . implode(', ', array_slice($unknown, 0, 10)),
				400, ['unknownPermissions' => array_values($unknown)]);
		}
		$maxSort = (int)$db->createCommand('SELECT IFNULL(MAX(sort_order), 0) FROM tbl_roles')->queryScalar();
		$cols = [
			'name' => $name,
			'shop_code' => $targetShop,
			'is_system' => 0,
			'permissions' => json_encode($clean, JSON_UNESCAPED_UNICODE),
			'data_scope' => $scope,
			'pos_visible' => 1,
			'remark' => $remark,
			'sort_order' => $maxSort + 1,
		];
		if ($this->roleHasUpdatedByColumn()) $cols['created_by'] = (string)$boss->employee_no;
		$db->createCommand()->insert('tbl_roles', $cols)->execute();
		$newId = (int)$db->getLastInsertID();
		$this->writeOpLog($boss->employee_no, '新增角色', $name,
			'权限开启 ' . array_sum($clean) . ' 项', '重要', '老板助手', (string)$boss->name);
		return $this->bossOk(['id' => $newId, 'name' => $name, 'shopCode' => $targetShop], '角色已创建');
		} finally {
			$this->releaseRoleNameLock($lock);
		}
	}


	/**
	 * 删除角色（B5-05）
	 * POST JSON: { id }
	 * 内置角色不可删除；仍有员工使用的角色必须拒绝并要求先迁移员工。
	 * 路由：index.php?r=tblgoods/boss-role-delete
	 */
	public function actionBossRoleDelete()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		if (!$this->canManageStaff($boss)) {
			return $this->bossFail('仅老板或店长可管理角色', 403);
		}

		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id = (int)($data['id'] ?? 0);
		$db = \Yii::$app->db;
		$bossShop = (string)$boss->shop_code;
		$isOwner = $this->roleScope($boss->role, $bossShop) === 'all';
		$role = $db->createCommand(
			'SELECT id, `name`, shop_code, is_system, data_scope FROM tbl_roles WHERE id = :i LIMIT 1',
			[':i' => $id])->queryOne();
		if (!$role) return $this->bossFail('角色不存在');
		if ((int)$role['is_system'] === 1) {
			return $this->bossFail('内置角色不可删除');
		}
		if ((string)$role['data_scope'] === 'all') {
			return $this->bossFail('全门店角色不可删除');
		}
		if (!$isOwner && (string)$role['shop_code'] !== $bossShop) {
			return $this->bossFail('无权删除其他门店或全局角色', 403);
		}

		$q = \app\models\TblCashiers::find()->where(['role' => (string)$role['name']]);
		if ((string)$role['shop_code'] !== '') {
			// 门店角色只统计本店引用；全局角色由老板删除时统计全部门店
			$q->andWhere(['shop_code' => (string)$role['shop_code']]);
		}
		$used = (int)$q->count();
		if ($used > 0) {
			return $this->bossFail(
				'角色「' . $role['name'] . '」还有 ' . $used . ' 名员工使用，请先把这些员工迁移到其他角色',
				400,
				['staffCount' => $used]
			);
		}

		$db->createCommand()->delete('tbl_roles', ['id' => $id])->execute();
		$this->writeOpLog($boss->employee_no, '删除角色', (string)$role['name'], '删除自定义角色', '重要', '老板助手', (string)$boss->name);
		return $this->bossOk(['id' => $id], '角色已删除');
	}


	/**
	 * 登录方式开关保存（账号密码 / 刷员工卡）
	 * POST JSON: { password: 0|1, card: 0|1 }
	 * 路由：index.php?r=tblgoods/boss-login-method-save
	 */
	public function actionBossLoginMethodSave()
	{
		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}
		if (!$this->canManageStaff($boss)) {
			return $this->bossFail('仅老板或店长可修改登录方式', 403);
		}

		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$pwd  = empty($data['password']) ? '0' : '1';
		$card = empty($data['card']) ? '0' : '1';
		if ($pwd === '0' && $card === '0') {
			return $this->bossFail('至少保留一种登录方式');
		}

		$shop = $this->currentShopCode();
		$this->setShopSetting($shop, 'login_password', $pwd);
		$this->setShopSetting($shop, 'login_card', $card);

		$this->writeOpLog($boss->employee_no, '修改登录方式', $shop,
			"账号密码登录：" . ($pwd === '1' ? '开' : '关') . "，刷员工卡登录：" . ($card === '1' ? '开' : '关'), '一般', '老板助手');

		return $this->bossOk(['password' => $pwd === '1', 'card' => $card === '1'], '登录方式已保存');
	}


	/* ==================== 营销活动（老板助手） ==================== */

	/** 老板端可管理的活动类型 */
	private function bossPromoTypes()
	{
		return ['满减', '折扣', '优惠券'];
	}


	/**
	 * 优惠活动列表（老板助手）
	 * POST JSON: {}
	 * 路由：index.php?r=tblgoods/boss-promo-list
	 * 返回：{ stats{ongoing,ended,upcoming}, list:[{id,ptype,name,ruleText,sub,dateText,status,enabled,
	 *        dateStart,dateEnd,timeStart,timeEnd,weekDays,scopeType,scopeValues,memberOnly,noStack,
	 *        usedCount,benefitTotal,issued}] }
	 */
	public function actionBossPromoList()
	{
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$shop = $this->currentShopCode();
		$today = date('Y-m-d');
		$db = \Yii::$app->db;

		$rows = $db->createCommand(
			'SELECT * FROM tbl_promotions WHERE shop_code = :c ORDER BY enabled DESC, id DESC',
			[':c' => $shop])->queryAll();

		// 优惠券发放统计（一次查全店按 promo_id 汇总）
		$issuedMap = [];
		foreach ($db->createCommand(
			'SELECT promo_id, COUNT(*) n FROM tbl_member_coupons
			  WHERE shop_code = :c AND promo_id > 0 GROUP BY promo_id',
			[':c' => $shop])->queryAll() as $r) {
			$issuedMap[(int)$r['promo_id']] = (int)$r['n'];
		}

		$stats = ['ongoing' => 0, 'ended' => 0, 'upcoming' => 0];
		$list = [];
		foreach ($rows as $r) {
			$ptype = (string)$r['ptype'];
			// 老板端只管理三类；买赠/储值赠送/会员日/第二件半价由收银端配置
			if (!in_array($ptype, $this->bossPromoTypes(), true)) continue;
			$status = $this->promoStatusOf($r, $today);
			$stats[$status === '进行中' ? 'ongoing' : ($status === '已结束' ? 'ended' : 'upcoming')]++;

			$rule = json_decode((string)$r['rule_json'], true);
			$rule = is_array($rule) ? $rule : [];
			$scopeType = (string)($r['scope_type'] ?? '全店');
			$scopeVals = json_decode((string)($r['scope_values'] ?? ''), true);
			$scopeVals = is_array($scopeVals) ? $scopeVals : [];

			// 副标题：适用范围 + 规则补充（不叠加/仅会员/时段/周几）
			$subParts = [];
			$subParts[] = $scopeType === '分类' ? ($scopeVals ? implode('、', $scopeVals) . '可用' : '全场通用') : '全场通用';
			$t1 = (string)($r['time_start'] ?? '');
			$t2 = (string)($r['time_end'] ?? '');
			if ($t1 !== '' && $t2 !== '') $subParts[] = $t1 . '-' . $t2;
			$wd = trim((string)($r['week_days'] ?? ''));
			if ($wd !== '') {
				$names = [1 => '周一', 2 => '周二', 3 => '周三', 4 => '周四', 5 => '周五', 6 => '周六', 7 => '周日'];
				$days = array_values(array_filter(array_map('intval', explode(',', $wd))));
				$subParts[] = implode('至', array_map(fn($d) => $names[$d] ?? $d, $days));
			}
			if ((int)($r['member_only'] ?? 0) === 1) $subParts[] = '仅会员';
			if ((int)($r['no_member_stack'] ?? 0) === 1) $subParts[] = '不与其他活动叠加';

			$issued = ($ptype === '优惠券') ? ($issuedMap[(int)$r['id']] ?? 0) : null;
			$list[] = [
				'id'          => (int)$r['id'],
				'ptype'       => $ptype,
				'name'        => (string)$r['name'],
				'ruleText'    => $this->promoRuleText($ptype, $rule),
				'sub'         => implode(' · ', $subParts),
				'dateText'    => $this->promoDateText($r),
				'status'      => $status,
				'enabled'     => (int)$r['enabled'] === 1,
				'dateStart'   => (string)($r['date_start'] ?? ''),
				'dateEnd'     => (string)($r['date_end'] ?? ''),
				'timeStart'   => $t1,
				'timeEnd'     => $t2,
				'weekDays'    => $wd === '' ? [] : array_map('intval', explode(',', $wd)),
				'scopeType'   => $scopeType,
				'scopeValues' => $scopeVals,
				'memberOnly'  => (int)($r['member_only'] ?? 0) === 1,
				'noStack'     => (int)($r['no_member_stack'] ?? 0) === 1,
				'usedCount'   => (int)($r['used_count'] ?? 0),
				'benefitTotal'=> round((float)($r['benefit_total'] ?? 0), 2),
				'rule'        => $rule,
				'issued'      => $issued,
			];
		}
		return $this->bossOk(['stats' => $stats, 'list' => $list]);
	}


	/**
	 * 优惠活动保存（新建 / 编辑）
	 * POST JSON: { id(0=新建), ptype(满减|折扣|优惠券), name,
	 *   threshold, offAmount,            // 满减
	 *   discountRate,                    // 折扣（8.8 = 8.8 折）
	 *   amount, minConsume, perLimit, validDays,  // 优惠券
	 *   dateStart(''=当天起长期), dateEnd(''=长期), timeStart(''), timeEnd(''),
	 *   weekDays([1-7]，空=每天), scopeType('全店'|'分类'), scopeValues([分类名...]),
	 *   memberOnly, noStack, enabled(1=保存并启用 0=存为草稿), operatorNo }
	 * 路由：index.php?r=tblgoods/boss-promo-save
	 */
	public function actionBossPromoSave()
	{
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		if (!$this->canManageStaff($boss)) return $this->bossFail('仅老板或店长可管理营销活动', 403);
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = $this->requestBody();
		$shop = $this->currentShopCode();
		$db = \Yii::$app->db;

		$id = (int)($data['id'] ?? 0);
		$ptype = trim((string)($data['ptype'] ?? ''));
		if (!in_array($ptype, $this->bossPromoTypes(), true)) {
			return $this->bossFail('活动类型不合法');
		}
		$name = mb_substr(trim((string)($data['name'] ?? '')), 0, 50);
		if ($name === '') return $this->bossFail('请填写活动名称');

		// 规则按类型整理
		$rule = [];
		if ($ptype === '满减') {
			$threshold = round((float)($data['threshold'] ?? 0), 2);
			$off = round((float)($data['offAmount'] ?? 0), 2);
			if ($threshold <= 0) return $this->bossFail('请填写优惠门槛');
			if ($off <= 0) return $this->bossFail('请填写优惠金额');
			if ($off >= $threshold) return $this->bossFail('优惠金额需小于门槛金额');
			$rule = ['threshold' => $threshold, 'offAmount' => $off];
		} elseif ($ptype === '折扣') {
			$rate = round((float)($data['discountRate'] ?? 0), 2);
			if ($rate <= 0 || $rate >= 10) return $this->bossFail('折扣需在 0-10 之间（如 8.8 表示 8.8 折）');
			$rule = ['discountRate' => $rate];
		} else {
			$amount = round((float)($data['amount'] ?? 0), 2);
			$minConsume = round(max(0, (float)($data['minConsume'] ?? 0)), 2);
			$perLimit = max(1, (int)($data['perLimit'] ?? 1));
			$validDays = max(0, (int)($data['validDays'] ?? 30));
			if ($amount <= 0) return $this->bossFail('请填写券面金额');
			$rule = ['amount' => $amount, 'minConsume' => $minConsume, 'perLimit' => $perLimit, 'validDays' => $validDays];
		}

		// 日期 / 时段 / 周几
		$dateStart = trim((string)($data['dateStart'] ?? ''));
		$dateEnd = trim((string)($data['dateEnd'] ?? ''));
		$dateStart = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStart) ? $dateStart : '';
		$dateEnd = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateEnd) ? $dateEnd : '';
		if ($dateStart !== '' && $dateEnd !== '' && $dateEnd < $dateStart) {
			return $this->bossFail('结束日期不能早于开始日期');
		}
		$timeStart = preg_match('/^\d{2}:\d{2}$/', trim((string)($data['timeStart'] ?? ''))) ? trim((string)($data['timeStart'] ?? '')) : '';
		$timeEnd = preg_match('/^\d{2}:\d{2}$/', trim((string)($data['timeEnd'] ?? ''))) ? trim((string)($data['timeEnd'] ?? '')) : '';
		if ($timeStart !== '' && $timeEnd !== '' && $timeEnd <= $timeStart) {
			return $this->bossFail('结束时间需晚于开始时间');
		}
		$weekDays = array_values(array_unique(array_filter(array_map('intval', (array)($data['weekDays'] ?? [])), fn($d) => $d >= 1 && $d <= 7)));
		sort($weekDays);

		// 适用范围
		$scopeType = trim((string)($data['scopeType'] ?? '全店')) === '分类' ? '分类' : '全店';
		$scopeValues = array_values(array_filter(array_map('trim', (array)($data['scopeValues'] ?? [])), fn($v) => $v !== ''));
		if ($scopeType === '分类' && !$scopeValues) $scopeType = '全店';

		$cols = [
			'name'            => $name,
			'ptype'           => $ptype,
			'rule_json'       => json_encode($rule, JSON_UNESCAPED_UNICODE),
			'date_start'      => $dateStart !== '' ? $dateStart : null,
			'date_end'        => $dateEnd !== '' ? $dateEnd : null,
			'time_start'      => $timeStart,
			'time_end'        => $timeEnd,
			'week_days'       => $weekDays ? implode(',', $weekDays) : '',
			'scope_type'      => $scopeType,
			'scope_values'    => $scopeType === '分类' ? json_encode($scopeValues, JSON_UNESCAPED_UNICODE) : '',
			'member_only'     => !empty($data['memberOnly']) ? 1 : 0,
			'no_member_stack' => !empty($data['noStack']) ? 1 : 0,
			'enabled'         => !empty($data['enabled']) ? 1 : 0,
			'updated_at'      => date('Y-m-d H:i:s'),
		];

		if ($id > 0) {
			$old = $db->createCommand('SELECT id, ptype, enabled FROM tbl_promotions WHERE id = :i AND shop_code = :c',
				[':i' => $id, ':c' => $shop])->queryOne();
			if (!$old) return $this->bossFail('活动不存在');
			if ((string)$old['ptype'] !== $ptype) return $this->bossFail('活动类型不可更改，请新建活动');
			$db->createCommand()->update('tbl_promotions', $cols, ['id' => $id, 'shop_code' => $shop])->execute();
			$verb = '编辑活动';
		} else {
			$cols['shop_code'] = $shop;
			$cols['created_at'] = date('Y-m-d H:i:s');
			$db->createCommand()->insert('tbl_promotions', $cols)->execute();
			$id = (int)$db->getLastInsertID();
			$verb = '新建活动';
		}
		$this->writeOpLog((string)($data['operatorNo'] ?? ''), $verb, $name,
			$ptype . ' · ' . $this->promoRuleText($ptype, $rule) .
			($cols['enabled'] ? '（启用）' : '（草稿）'), '', '老板助手', (string)$boss->name);
		return $this->bossOk(['id' => $id], $cols['enabled'] ? '活动已保存并启用' : '已存为草稿');
	}


	/**
	 * 优惠活动启用 / 停用
	 * POST JSON: { id, enabled(bool), operatorNo }
	 * 路由：index.php?r=tblgoods/boss-promo-toggle
	 */
	public function actionBossPromoToggle()
	{
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		if (!$this->canManageStaff($boss)) return $this->bossFail('仅老板或店长可管理营销活动', 403);
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = $this->requestBody();
		$id = (int)($data['id'] ?? 0);
		$enabled = !empty($data['enabled']) ? 1 : 0;
		if ($id <= 0) return $this->bossFail('缺少活动');
		$shop = $this->currentShopCode();
		$row = \Yii::$app->db->createCommand('SELECT id, name FROM tbl_promotions WHERE id = :i AND shop_code = :c',
			[':i' => $id, ':c' => $shop])->queryOne();
		if (!$row) return $this->bossFail('活动不存在');
		\Yii::$app->db->createCommand()->update('tbl_promotions',
			['enabled' => $enabled, 'updated_at' => date('Y-m-d H:i:s')], ['id' => $id, 'shop_code' => $shop])->execute();
		$this->writeOpLog((string)($data['operatorNo'] ?? ''), $enabled ? '启用活动' : '停用活动', (string)$row['name'],
			'', '', '老板助手', (string)$boss->name);
		return $this->bossOk(['id' => $id, 'enabled' => $enabled], $enabled ? '活动已启用' : '活动已停用');
	}


	/**
	 * 优惠活动删除（有使用记录 / 已发过券的不允许删，只能停用）
	 * POST JSON: { id, operatorNo }
	 * 路由：index.php?r=tblgoods/boss-promo-delete
	 */
	public function actionBossPromoDelete()
	{
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		if (!$this->canManageStaff($boss)) return $this->bossFail('仅老板或店长可管理营销活动', 403);
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = $this->requestBody();
		$id = (int)($data['id'] ?? 0);
		if ($id <= 0) return $this->bossFail('缺少活动');
		$shop = $this->currentShopCode();
		$db = \Yii::$app->db;
		$row = $db->createCommand('SELECT id, name, ptype, used_count, benefit_total FROM tbl_promotions WHERE id = :i AND shop_code = :c',
			[':i' => $id, ':c' => $shop])->queryOne();
		if (!$row) return $this->bossFail('活动不存在');
		if ((int)$row['used_count'] > 0) {
			return $this->bossFail('该活动已有 ' . $row['used_count'] . ' 次使用记录，不能删除，只能停用');
		}
		if ((string)$row['ptype'] === '优惠券') {
			$issued = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_member_coupons WHERE shop_code = :c AND promo_id = :p',
				[':c' => $shop, ':p' => $id])->queryScalar();
			if ($issued > 0) return $this->bossFail('该券已发放 ' . $issued . ' 张，不能删除，只能停用');
		}
		$db->createCommand()->delete('tbl_promotions', ['id' => $id, 'shop_code' => $shop])->execute();
		$this->writeOpLog((string)($data['operatorNo'] ?? ''), '删除活动', (string)$row['name'],
			(string)$row['ptype'], '', '老板助手', (string)$boss->name);
		return $this->bossOk(['id' => $id], '活动已删除');
	}


	/**
	 * 扫码点餐设置读取
	 * POST JSON: {}
	 * 路由：index.php?r=tblgoods/boss-dine-setting
	 */
	public function actionBossDineSetting()
	{
		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}
		$shop = $this->currentShopCode();

		$modes = json_decode($this->shopSetting($shop, 'dine_modes', '["堂食"]'), true);
		if (!is_array($modes) || !$modes) $modes = ['堂食'];
		$modes = array_values(array_intersect($this->dineModeList(), $modes));

		return $this->bossOk([
			'dineModes'      => $modes ?: ['堂食'],
			'payTiming'      => $this->shopSetting($shop, 'pay_timing', 'prepay') === 'postpay' ? 'postpay' : 'prepay',
			'confirmOrder'   => $this->shopSetting($shop, 'confirm_order', '1') === '1',
			'requireDiners'  => $this->shopSetting($shop, 'require_diners', '0') === '1',
			'selfAdd'        => $this->shopSetting($shop, 'self_add', '1') === '1',
			'mergeOrders'    => $this->shopSetting($shop, 'merge_orders', '0') === '1',
			'h5Url'          => (string)$this->shopSetting($shop, 'h5_order_url', ''),
			'shopName'       => (string)\Yii::$app->db->createCommand(
				'SELECT shop_name FROM tbl_sys_shop_info WHERE shop_code = :c LIMIT 1',
				[':c' => $shop])->queryScalar(),
		]);
	}


	/**
	 * 扫码点餐设置保存
	 * POST JSON: { dineModes:[], payTiming, confirmOrder, requireDiners, selfAdd, mergeOrders, h5Url }
	 * 路由：index.php?r=tblgoods/boss-dine-setting-save
	 */
	public function actionBossDineSettingSave()
	{
		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}
		if (!$this->canManageStaff($boss)) {
			return $this->bossFail('仅老板或店长可修改扫码点餐设置', 403);
		}

		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shop = $this->currentShopCode();

		$modes = array_values(array_intersect(
			$this->dineModeList(),
			array_map('strval', (array)($data['dineModes'] ?? []))
		));
		if (!$modes) {
			return $this->bossFail('至少选择一种用餐方式');
		}
		$pay = ($data['payTiming'] ?? '') === 'postpay' ? 'postpay' : 'prepay';
		$h5Url = trim((string)($data['h5Url'] ?? ''));
		if ($h5Url !== '' && !preg_match('#^https?://#i', $h5Url)) {
			return $this->bossFail('点餐地址需以 http:// 或 https:// 开头');
		}
		if ($h5Url !== '') {
			// Table QR labels must be scannable from a phone; a loopback address
			// points the phone at itself and breaks the H5 flow.
			$h5Host = rtrim(strtolower((string)parse_url($h5Url, PHP_URL_HOST)), '.');
			if ($h5Host === '' || str_starts_with($h5Host, '127.') || str_starts_with($h5Host, '169.254.')
				|| in_array($h5Host, ['localhost', '::1', '[::1]', '::', '[::]', '0.0.0.0'], true)) {
				return $this->bossFail('点餐地址不能使用本机回环地址，请填写店内局域网地址', 400, [
					'errorCode' => 'E_H5_URL_LOOPBACK',
				]);
			}
		}

		$this->setShopSetting($shop, 'dine_modes', json_encode($modes, JSON_UNESCAPED_UNICODE));
		$this->setShopSetting($shop, 'pay_timing', $pay);
		$this->setShopSetting($shop, 'confirm_order', empty($data['confirmOrder']) ? '0' : '1');
		$this->setShopSetting($shop, 'require_diners', empty($data['requireDiners']) ? '0' : '1');
		$this->setShopSetting($shop, 'self_add', empty($data['selfAdd']) ? '0' : '1');
		$this->setShopSetting($shop, 'merge_orders', empty($data['mergeOrders']) ? '0' : '1');
		$this->setShopSetting($shop, 'h5_order_url', $h5Url);

		$this->writeOpLog($boss->employee_no, '修改扫码点餐设置', $shop,
			'用餐方式：' . implode('、', $modes) . '；支付时机：' . ($pay === 'prepay' ? '先付后吃' : '先吃后付'), '一般', '老板助手');

		return $this->bossOk(['dineModes' => $modes, 'payTiming' => $pay], '设置已保存');
	}


	/**
	 * 桌台二维码数据：启用桌台按区域分组 + 二维码链接
	 * POST JSON: {}
	 * 路由：index.php?r=tblgoods/boss-table-qr
	 */
	public function actionBossTableQr()
	{
		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}
		$shop = (string)$boss->shop_code;

		$rows = \Yii::$app->db->createCommand(
			'SELECT Id, TableNo, Area FROM tbl_tables
			  WHERE shop_code = :c AND Enabled = 1
			  ORDER BY Area ASC, TableNo ASC', [':c' => $shop])->queryAll();

		$shopName = (string)\Yii::$app->db->createCommand(
			'SELECT shop_name FROM tbl_sys_shop_info WHERE shop_code = :c LIMIT 1',
			[':c' => $shop])->queryScalar();

		$modes = json_decode($this->shopSetting($shop, 'dine_modes', '["堂食"]'), true);
		if (!is_array($modes) || !$modes) $modes = ['堂食'];
		$pay = $this->shopSetting($shop, 'pay_timing', 'prepay') === 'postpay' ? '先吃后付' : '先付后吃';

		// 按区域分组（自然序排桌号）
		$groups = [];
		foreach ($rows as $r) {
			$area = trim((string)$r['Area']) !== '' ? trim((string)$r['Area']) : '未分区';
			$groups[$area][] = $r;
		}
		try {
			$base = $this->h5OrderBase($shop);
		} catch (\app\services\license\LicenseFailure $e) {
			return $this->bossFail('点餐地址未配置为店内局域网地址，请先在扫码点餐设置中填写', 503, [
				'errorCode' => $e->errorCode(),
			]);
		}
		try {
			$this->tableQrService();
		} catch (\Throwable $e) {
			return $this->bossFail('桌台二维码密钥未配置，请联系安装人员', 503, [
				'errorCode' => $e instanceof \app\services\license\LicenseFailure
					? $e->errorCode()
					: 'E_TABLE_QR_KEY_MISSING',
			]);
		}
		$areas = [];
		$total = 0;
		foreach ($groups as $area => $list) {
			$nos = array_column($list, 'TableNo');
			natsort($nos);
			$nos = array_values($nos);
			$tables = [];
			foreach ($list as $r) {
				$tables[] = [
					'id'      => (int)$r['Id'],
					'tableNo' => (string)$r['TableNo'],
					'url'     => $this->tableQrUrl($base, $shop, (int)$r['Id']),
				];
			}
			$total += count($tables);
			$areas[] = [
				'area'   => $area,
				'count'  => count($tables),
				'from'   => $nos[0] ?? '',
				'to'     => $nos[count($nos) - 1] ?? '',
				'tables' => $tables,
			];
		}

		return $this->bossOk([
			'shopName'   => $shopName,
			'shopCode'   => $shop,
			'h5Base'     => $base,
			'dineText'   => implode(' · ', $modes),
			'payText'    => $pay,
			'tipText'    => '扫码即可点餐，' . $pay,
			'areas'      => $areas,
			'total'      => $total,
		]);
	}


	/**
	 * 桌台二维码打印（直发门店网络小票机）
	 * POST JSON: { tableIds:[], preview?:bool }
	 * 路由：index.php?r=tblgoods/boss-table-qr-print
	 */
	public function actionBossTableQrPrint()
	{
		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}
		$shop = (string)$boss->shop_code;

		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$ids = array_values(array_filter(array_map('intval', (array)($data['tableIds'] ?? []))));
		if (!$ids) {
			return $this->bossFail('请选择要打印的桌台');
		}
		if (count($ids) > 50) {
			return $this->bossFail('单次最多打印 50 张二维码');
		}

		// 取桌台（限本店启用桌台）
		$ph = [];
		$params = [':c' => $shop];
		foreach ($ids as $i => $id) {
			$ph[] = ':t' . $i;
			$params[':t' . $i] = $id;
		}
		$rows = \Yii::$app->db->createCommand(
			'SELECT Id, TableNo, Area FROM tbl_tables
			  WHERE shop_code = :c AND Enabled = 1 AND Id IN (' . implode(',', $ph) . ')
			  ORDER BY Area ASC, TableNo ASC', $params)->queryAll();
		if (!$rows) {
			return $this->bossFail('所选桌台不存在或已停用');
		}

		$shopName = (string)\Yii::$app->db->createCommand(
			'SELECT shop_name FROM tbl_sys_shop_info WHERE shop_code = :c LIMIT 1',
			[':c' => $shop])->queryScalar();
		if ($shopName === '') $shopName = '立收富';

		$modes = json_decode($this->shopSetting($shop, 'dine_modes', '["堂食"]'), true);
		if (!is_array($modes) || !$modes) $modes = ['堂食'];
		$pay = $this->shopSetting($shop, 'pay_timing', 'prepay') === 'postpay' ? '先吃后付' : '先付后吃';
		try {
			$base = $this->h5OrderBase($shop);
		} catch (\app\services\license\LicenseFailure $e) {
			return $this->bossFail('点餐地址未配置为店内局域网地址，请先在扫码点餐设置中填写', 503, [
				'errorCode' => $e->errorCode(),
			]);
		}
		try {
			$this->tableQrService();
		} catch (\Throwable $e) {
			return $this->bossFail('桌台二维码密钥未配置，请联系安装人员', 503, [
				'errorCode' => $e instanceof \app\services\license\LicenseFailure
					? $e->errorCode()
					: 'E_TABLE_QR_KEY_MISSING',
			]);
		}

		// 组票：店名 → 桌名（大字） → 区域·用餐方式 → QR → 提示
		$bytes = "\x1b\x40\x1c\x26";
		$bytes .= "\x1b\x61\x01" . $this->gb($shopName) . "\n";
		foreach ($rows as $r) {
			$area = trim((string)$r['Area']) !== '' ? trim((string)$r['Area']) : '未分区';
			$bytes .= "\n\n";
			$bytes .= "\x1d\x21\x11" . $this->gb((string)$r['TableNo'] . ' 桌') . "\n\x1d\x21\x00";
			$bytes .= $this->gb($area . ' · ' . implode('/', $modes)) . "\n";
			$bytes .= "\n";
			$bytes .= $this->escPosQr($this->tableQrUrl($base, $shop, (int)$r['Id']));
			$bytes .= "\n";
			$bytes .= $this->gb('扫码即可点餐，' . $pay) . "\n";
			$bytes .= $this->gb('如需帮助请联系店员') . "\n";
			$bytes .= "\n\n\n\x1d\x56\x42\x00";
		}

		$printer = $this->resolveNetPrinter($shop, (int)($data['printerId'] ?? 0));
		if (!$printer) {
			return $this->bossFail('未找到可用的网络小票机，请先在打印机配置里新增「网口 + IP:端口」');
		}

		if (!empty($data['preview'])) {
			return $this->bossOk([
				'count'   => count($rows),
				'printer' => ['name' => $printer['name'], 'address' => $printer['ip'] . ':' . $printer['port']],
				'preview' => true,
				'tables'  => array_map(fn($r) => [
					'tableNo' => $r['TableNo'],
					'url'     => $this->tableQrUrl($base, $shop, (int)$r['Id']),
				], $rows),
			], '票面预览（未发送）');
		}

		if (!$this->dispatchNetPrint($shop, 'qr', '', (int)$printer['id'], $printer['ip'], $printer['port'], $bytes, $err)) {
			\Yii::warning('桌台二维码打印失败：' . $err, 'print');
			return $this->bossFail('打印失败：' . $err);
		}

		$this->writeOpLog($boss->employee_no, '打印桌台二维码', $shop,
			'打印 ' . count($rows) . ' 张（' . implode('、', array_column($rows, 'TableNo')) . '）· ' . $printer['name'],
			'', '老板助手');
		if (!empty($printer['id']) && !$this->printModeIsCloud($shop)) {
			\Yii::$app->db->createCommand('UPDATE tbl_printers SET today_prints = today_prints + 1 WHERE id = :i',
				[':i' => (int)$printer['id']])->execute();
		}

		return $this->bossOk([
			'count'   => count($rows),
			'printer' => ['name' => $printer['name'], 'address' => $printer['ip'] . ':' . $printer['port']],
		], '已发送 ' . count($rows) . ' 张到 ' . $printer['name']);
	}

	/**
	 * Explicitly rotate one table QR. Normal downloads never rotate tokens because
	 * that would silently invalidate already printed table stickers.
	 */
	public function actionBossTableQrRotate()
	{
		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}
		$shop = (string)$boss->shop_code;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$tableId = (int)($data['tableId'] ?? 0);
		if ($tableId <= 0) {
			return $this->bossFail('请选择要重新生成二维码的桌台');
		}
		$table = \Yii::$app->db->createCommand(
			'SELECT Id, TableNo, Area FROM tbl_tables
			  WHERE Id=:id AND shop_code=:shop AND Enabled=1 LIMIT 1',
			[':id' => $tableId, ':shop' => $shop]
		)->queryOne();
		if (!$table) {
			return $this->bossFail('桌台不存在或已停用');
		}
		try {
			// Validate the LAN base before rotating: a failed URL must not
			// invalidate the already printed QR sticker.
			$base = $this->h5OrderBase($shop);
		} catch (\app\services\license\LicenseFailure $e) {
			return $this->bossFail('点餐地址未配置为店内局域网地址，请先在扫码点餐设置中填写', 503, [
				'errorCode' => $e->errorCode(),
			]);
		}
		try {
			// Validate the signing key before touching the old token as well.
			$this->tableQrService();
		} catch (\Throwable $e) {
			return $this->bossFail('桌台二维码密钥未配置，请联系安装人员', 503, [
				'errorCode' => $e instanceof \app\services\license\LicenseFailure
					? $e->errorCode()
					: 'E_TABLE_QR_KEY_MISSING',
			]);
		}
		try {
			$token = $this->tableQrService()->createOrRotate($shop, $tableId);
			$url = $base . '#/pages/index/index?qrToken=' . rawurlencode($token);
			$this->writeOpLog(
				$boss->employee_no,
				'重新生成桌台二维码',
				(string)$table['Area'] . '-' . (string)$table['TableNo'],
				'旧桌贴立即失效，需重新打印',
				'重要',
				'老板助手',
				(string)$boss->name
			);
			return $this->bossOk([
				'tableId' => $tableId,
				'tableNo' => (string)$table['TableNo'],
				'area' => (string)$table['Area'],
				'url' => $url,
			], '新二维码已生成，旧桌贴已失效');
		} catch (\Throwable $e) {
			return $this->bossFail('重新生成二维码失败', 400, [
				'errorCode' => $e instanceof \app\services\license\LicenseFailure
					? $e->errorCode()
					: 'E_TABLE_QR_ROTATE',
			]);
		}
	}


	/**
	 * 桌台列表（按区域 + 状态 + 实时点餐进度）
	 * 路由：index.php?r=tblgoods/boss-table-list（需 token）
	 * 返回 areas（区域名数组）、list（桌台卡片数据）、summary（四状态计数）
	 */
	public function actionBossTableList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}

		return $this->bossOk($this->tableListCore((string)$boss->shop_code));
	}


	/**
	 * 添加 / 编辑桌台（桌台管理页右侧「保存设置」）
	 * 路由：index.php?r=tblgoods/boss-table-save（需 token）
	 * 参数：id=0 新增；tableNo / area / people / tableType(方桌|圆桌|卡座|包间) /
	 *       bookable(0|1) / enabled(0|1) / waiterNo(开台服务员工号，可空=不改)
	 * 规则：使用中（非空闲）桌台不能改桌号/区域、不能停用；已停用桌台可重新启用。
	 */
	public function actionBossTableSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->tableSaveCore($this->bossTableCtx($boss), $data);
		return $r['ok'] ? $this->bossOk($r['data'] ?? [], $r['message']) : $this->bossFail($r['message']);
	}


	/**
	 * 开台：空闲桌 → 用餐中，同时生成一张进行中的订单
	 * 路由：index.php?r=tblgoods/boss-table-open（需 token）
	 * 参数：tableId、people（默认桌台预设人数）
	 */
	public function actionBossTableOpen()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->tableOpenCore($this->bossTableCtx($boss), $data);
		$out = is_array($r['data'] ?? null) ? $r['data'] : [];
		if (!empty($r['requiresChoice'])) {
			$out['requiresChoice'] = true;
		}
		return !empty($r['ok'])
			? $this->bossOk($out, (string)($r['message'] ?? ''))
			: $this->bossFail((string)($r['message'] ?? '开台失败'), 400, [
				'data' => $out,
				'requiresChoice' => !empty($r['requiresChoice']),
			]);
	}


	/**
	 * 清台 / 取消预订：待清台或已预订的桌恢复为空闲
	 * 路由：index.php?r=tblgoods/boss-table-clean（需 token）
	 * 参数：tableId
	 */
	public function actionBossTableClean()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->tableCleanCore($this->bossTableCtx($boss), $data);
		return $r['ok'] ? $this->bossOk($r['data'] ?? [], $r['message']) : $this->bossFail($r['message']);
	}


	/**
	 * 新增预订：空闲桌 → 已预订
	 * 路由：index.php?r=tblgoods/boss-table-reserve（需 token）
	 * 参数：tableId、customerName、reservedTime(HH:MM)、deposit、depositPaid
	 */
	public function actionBossTableReserve()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->tableReserveCore($this->bossTableCtx($boss), $data);
		return $r['ok'] ? $this->bossOk($r['data'] ?? [], $r['message']) : $this->bossFail($r['message']);
	}


	/**
	 * 换台：用餐中桌台整单换到空闲桌
	 * 路由：index.php?r=tblgoods/boss-table-move（需 token）
	 * 参数：fromId（用餐中）、toId（空闲）
	 */
	public function actionBossTableMove()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->tableMoveCore($this->bossTableCtx($boss), $data);
		return $r['ok'] ? $this->bossOk($r['data'] ?? [], $r['message']) : $this->bossFail($r['message']);
	}


	/**
	 * 并台：把源桌的消费并入目标桌，源桌恢复空闲
	 * 路由：index.php?r=tblgoods/boss-table-merge（需 token）
	 * 参数：fromId（用餐中）、toId（用餐中）
	 */
	public function actionBossTableMerge()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) {
			return $this->bossFail('登录已过期，请重新登录', 401);
		}
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->tableMergeCore($this->bossTableCtx($boss), $data);
		return $r['ok'] ? $this->bossOk($r['data'] ?? [], $r['message']) : $this->bossFail($r['message']);
	}


	/**
	 * 区域列表（持久化区域 + 历史区域）
	 * 路由：index.php?r=tblgoods/boss-table-area-list（需 token）
	 */
	public function actionBossTableAreaList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		return $this->bossOk($this->tableAreaListCore((string)$boss->shop_code));
	}


	/**
	 * 新增 / 重命名 / 排序区域
	 * 路由：index.php?r=tblgoods/boss-table-area-save（需 token）
	 * 参数：action=create|rename|sort, name, id, ids[]
	 */
	public function actionBossTableAreaSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->tableAreaSaveCore($this->bossTableCtx($boss), $data);
		return !empty($r['ok'])
			? $this->bossOk($r['data'] ?? [], (string)($r['message'] ?? ''))
			: $this->bossFail((string)($r['message'] ?? '区域保存失败'));
	}


	// ==================== 交班记录（老板端查询）====================
	// 数据来自收银端「确认交班」落库的 tbl_shifts（含明细快照），老板看全部门店、店长看本店。

	/** 交班记录行统一出参 */
	private function bossShiftRow($r)
	{
		return [
			'id'            => (int)$r['id'],
			'shiftNo'       => (string)$r['shift_no'],
			'shopCode'      => (string)$r['shop_code'],
			'shopName'      => (string)($r['shop_name'] ?? ''),
			'cashierName'   => (string)$r['cashier_name'],
			'closedByName'  => (string)$r['closed_by_name'],
			'openedAt'      => (string)$r['opened_at'],
			'closedAt'      => (string)($r['closed_at'] ?? ''),
			'status'        => (string)$r['status'],
			'openingCash'   => round((float)$r['opening_cash'], 2),
			'cashIncome'    => round((float)$r['cash_income'], 2),
			'cashExpense'   => round((float)$r['cash_expense'], 2),
			'expectedCash'  => round((float)$r['expected_cash'], 2),
			'actualCash'    => round((float)$r['actual_cash'], 2),
			'diffCash'      => round((float)$r['diff_cash'], 2),
			'totalAmount'   => round((float)$r['total_amount'], 2),
			'doneCount'     => (int)$r['done_count'],
			'pendingCount'  => (int)$r['pending_count'],
			'discountTotal' => round((float)$r['discount_total'], 2),
			'remark'        => (string)$r['remark'],
		];
	}


	/**
	 * 交班记录列表（分页 + 汇总）
	 * 入参：page / pageSize / status('' | 已交班 | 进行中) / keyword(收银员·班次号) / onlyDiff(只看差额异常)
	 */
	public function actionBossShiftList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);

		$data     = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$page     = max(1, (int)($data['page'] ?? 1));
		$pageSize = (int)($data['pageSize'] ?? 10);
		if ($pageSize < 1 || $pageSize > 50) $pageSize = 10;
		$status   = trim((string)($data['status'] ?? ''));
		$keyword  = trim((string)($data['keyword'] ?? ''));
		$onlyDiff = !empty($data['onlyDiff']);

		$scope  = $this->bossLogScope($boss);
		$db     = $scope['db'];
		$cross  = $scope['cross'];

		$where = []; $params = [];
		if (!$cross) {
			$where[] = 's.shop_code = :c';
			$params[':c'] = $scope['shopCode'];
		}
		if ($status !== '' && $status !== '全部') {
			$where[] = 's.status = :st';
			$params[':st'] = $status;
		}
		if ($keyword !== '') {
			$where[] = '(s.cashier_name LIKE :kw OR s.shift_no LIKE :kw OR s.closed_by_name LIKE :kw)';
			$params[':kw'] = '%' . $keyword . '%';
		}
		if ($onlyDiff) $where[] = 'ABS(s.diff_cash) > 0.005';
		$w = $where ? (' WHERE ' . implode(' AND ', $where)) : '';

		$total = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_shifts s' . $w, $params)->queryScalar();

		$rows = $db->createCommand(
			'SELECT s.*, i.shop_name FROM tbl_shifts s
			 LEFT JOIN tbl_sys_shop_info i ON i.shop_code = s.shop_code' . $w . '
			 ORDER BY s.opened_at DESC, s.id DESC
			 LIMIT ' . (($page - 1) * $pageSize) . ', ' . $pageSize, $params)->queryAll();

		$list = [];
		foreach ($rows as $r) $list[] = $this->bossShiftRow($r);

		$agg = $db->createCommand(
			'SELECT COUNT(*) AS n,
			        SUM(CASE WHEN DATE(s.opened_at) = CURDATE() THEN 1 ELSE 0 END) AS today,
			        SUM(CASE WHEN ABS(s.diff_cash) > 0.005 THEN 1 ELSE 0 END) AS diffN,
			        COALESCE(SUM(s.total_amount), 0) AS amt
			 FROM tbl_shifts s' . $w, $params)->queryOne();

		$shopName = (string)$db->createCommand('SELECT shop_name FROM tbl_sys_shop_info WHERE shop_code = :c LIMIT 1',
			[':c' => $scope['shopCode']])->queryScalar();

		return $this->bossOk([
			'list'     => $list,
			'total'    => $total,
			'page'     => $page,
			'pageSize' => $pageSize,
			'pages'    => (int)ceil($total / max(1, $pageSize)),
			'summary'  => [
				'total'      => (int)($agg['n'] ?? 0),
				'todayCount' => (int)($agg['today'] ?? 0),
				'diffCount'  => (int)($agg['diffN'] ?? 0),
				'amount'     => round((float)($agg['amt'] ?? 0), 2),
			],
			'scope'    => $cross ? 'all' : 'shop',
			'shopName' => $shopName,
		]);
	}


	/** 交班记录详情：含收款汇总、订单明细与菜品快照（交班时定格）、现金支出流水 */
	public function actionBossShiftDetail()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);

		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id = (int)($data['id'] ?? 0);
		if ($id <= 0) return $this->bossFail('参数错误');

		$scope = $this->bossLogScope($boss);
		$db    = $scope['db'];
		$row = $db->createCommand('SELECT * FROM tbl_shifts WHERE id = :i', [':i' => $id])->queryOne();
		if (!$row) return $this->bossFail('交班记录不存在');
		if (!$scope['cross'] && (string)$row['shop_code'] !== $scope['shopCode']) {
			return $this->bossFail('无权查看该门店交班记录');
		}

		$row['shop_name'] = (string)$db->createCommand(
			'SELECT shop_name FROM tbl_sys_shop_info WHERE shop_code = :c LIMIT 1',
			[':c' => (string)$row['shop_code']])->queryScalar();

		$out = $this->bossShiftRow($row);
		$out['payments'] = json_decode((string)$row['payments'], true) ?: [];
		$snap = json_decode((string)($row['snapshot'] ?? ''), true) ?: [];
		$out['details'] = $snap['details'] ?? [];
		$out['sold']    = $snap['sold'] ?? [];

		$out['cashouts'] = [];
		foreach ($db->createCommand(
			'SELECT amount, reason, operator_name, created_at FROM tbl_shift_cashouts WHERE shift_id = :i ORDER BY id ASC',
			[':i' => $id])->queryAll() as $c) {
			$out['cashouts'][] = [
				'amount'       => round((float)$c['amount'], 2),
				'reason'       => (string)$c['reason'],
				'operatorName' => (string)$c['operator_name'],
				'time'         => mb_substr((string)$c['created_at'], 11, 5),
			];
		}

		return $this->bossOk($out);
	}


	/**
	 * 交班单远程打印（老板助手 H5 → 门店网络小票机）
	 * 入参：id（班次 id，必填）/ preview（true=只回票面文本不打印）/ printerId（可选，指定打印机）
	 * 进行中班次用实时统计（shiftStatsCore），已交班用交班时定格的快照。
	 */
	public function actionBossShiftPrint()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);

		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id = (int)($data['id'] ?? 0);
		if ($id <= 0) return $this->bossFail('参数错误');

		$scope = $this->bossLogScope($boss);
		$db    = $scope['db'];
		$row = $db->createCommand('SELECT * FROM tbl_shifts WHERE id = :i', [':i' => $id])->queryOne();
		if (!$row) return $this->bossFail('交班记录不存在');
		if (!$scope['cross'] && (string)$row['shop_code'] !== $scope['shopCode']) {
			return $this->bossFail('无权打印该门店交班记录');
		}

		$shopName = (string)$db->createCommand(
			'SELECT shop_name FROM tbl_sys_shop_info WHERE shop_code = :c LIMIT 1',
			[':c' => (string)$row['shop_code']])->queryScalar();
		if ($shopName === '') $shopName = $scope['scopeText'];

		$isOpen = (string)$row['status'] === '进行中';

		// ---- 收款/订单/菜品：进行中实时统计，已交班用定格快照 ----
		if ($isOpen) {
			$st = $this->shiftStatsCore((string)$row['shop_code'], (string)$row['opened_at']);
			$payments = $st['payments'];
			$details  = $st['details'];
			$sold     = $st['sold'];
			$done     = (int)$st['done'];
			$pending  = (int)$st['pending'];
			$discount = round((float)$st['discount'], 2);
			$total    = round((float)$st['total'], 2);
			// 进行中班次的现金字段实时算（tbl_shifts 里这些列交班时才落库）
			$cashIncome = round((float)$st['payments']['cash'], 2);
			$cashOut    = $this->shiftCashOutTotal((int)$row['id']);
			$row['cash_income']  = $cashIncome;
			$row['cash_expense'] = $cashOut;
			$row['expected_cash'] = round((float)$row['opening_cash'] + $cashIncome - $cashOut, 2);
		} else {
			$payments = json_decode((string)$row['payments'], true) ?: [];
			$snap = json_decode((string)($row['snapshot'] ?? ''), true) ?: [];
			$details  = $snap['details'] ?? [];
			$sold     = $snap['sold'] ?? [];
			$done     = (int)$row['done_count'];
			$pending  = (int)$row['pending_count'];
			$discount = round((float)$row['discount_total'], 2);
			$total    = round((float)$row['total_amount'], 2);
		}

		// ---- 现金支出流水 ----
		$cashouts = [];
		foreach ($db->createCommand(
			'SELECT amount, reason, operator_name, created_at FROM tbl_shift_cashouts WHERE shift_id = :i ORDER BY id ASC',
			[':i' => $id])->queryAll() as $c) {
			$cashouts[] = [
				'amount' => round((float)$c['amount'], 2),
				'reason' => (string)$c['reason'],
				'time'   => mb_substr((string)$c['created_at'], 11, 5),
			];
		}

		// ---- 解析打印机 + 组票 ----
		$printer = $this->resolveNetPrinter($scope['shopCode'], (int)($data['printerId'] ?? 0));
		if (!$printer) {
			return $this->bossFail('未找到可用的网络小票机，请先在打印机配置里新增「网口 + IP:端口」');
		}

		$body = $this->shiftReceiptBody($row, $shopName, $payments, $details, $sold, $cashouts, [
			'done' => $done, 'pending' => $pending, 'discount' => $discount, 'total' => $total,
		], $printer['name']);

		if (!empty($data['preview'])) {
			return $this->bossOk([
				'id'      => $id,
				'printer' => ['name' => $printer['name'], 'address' => $printer['ip'] . ':' . $printer['port']],
				'preview' => true,
				'text'    => implode("\n", array_column($body, 't')),
			], '票面预览（未发送）');
		}

		// 交班单前台开关：选中了已登记的小票机时，必须勾选「交班单」才允许远程补打。
		// 内置默认网口（id=0，门店尚未登记打印机的旧兜底）视为人工例外，保留兼容。
		if ((int)($printer['id'] ?? 0) > 0) {
			try {
				$prow = $db->createCommand(
					'SELECT type, front_doc_types FROM tbl_printers WHERE id = :i AND shop_code = :c LIMIT 1',
					[':i' => (int)$printer['id'], ':c' => (string)$scope['shopCode']])->queryOne();
			} catch (\Throwable $e) {
				$prow = null;   // 旧库未迁移：保持远程补打旧行为
			}
			if ($prow && (string)$prow['type'] === '小票机'
				&& !\app\print\FrontDocTypes::enabled((string)($prow['front_doc_types'] ?? ''), 'shift')) {
				return $this->bossFail('该单据未开启前台打印', 400,
					['errorCode' => 'E_FRONT_DOC_DISABLED']);
			}
		}

		$payload = $this->buildEscPosReceipt($body);
		$err = '';
		if (!$this->dispatchNetPrint($scope['shopCode'], 'shift', (string)$row['shift_no'], (int)$printer['id'], $printer['ip'], $printer['port'], $payload, $err)) {
			\Yii::warning('远程打印交班单失败：' . $err . "（{$printer['ip']}:{$printer['port']}）", 'shift');
			return $this->bossFail('打印失败：' . $err);
		}

		// ---- 审计 + 计数 ----
		$this->writeOpLog(
			(string)$boss->employee_no,
			'远程打印交班单',
			(string)$row['shift_no'],
			($isOpen ? '进行中班次' : '已交班') . ' · ' . (string)$row['cashier_name'] . ' · ' . $printer['name'],
			'',
			'老板助手',
			(string)$boss->name
		);
		if (!empty($printer['id']) && !$this->printModeIsCloud($scope['shopCode'])) {
			$db->createCommand('UPDATE tbl_printers SET today_prints = today_prints + 1 WHERE id = :i',
				[':i' => (int)$printer['id']])->execute();
		}

		return $this->bossOk([
			'id'      => $id,
			'printed' => true,
			'printer' => ['name' => $printer['name'], 'address' => $printer['ip'] . ':' . $printer['port']],
		], '已发送到打印机');
	}


	// ==================== 桌台业务内核（老板端 / 收银端共用）====================
	// $ctx = ['shopCode' => 店铺编号, 'opNo' => 操作人工号, 'opName' => 操作人姓名,
	//         'source' => 日志来源（老板助手 / 收银端）, 'device' => 设备名]
	// 内核方法统一返回 ['ok' => bool, 'message' => string, 'data' => array]

	/** 老板端上下文 */
	private function bossTableCtx($boss)
	{
		return [
			'shopCode' => (string)$boss->shop_code,
			'opNo'     => (string)$boss->employee_no,
			'opName'   => (string)$boss->name,
			'source'   => '老板助手',
			'device'   => '老板助手',
		];
	}


	/**
	 * 老板端经营总览（设计稿 02-经营总览）
	 * 路由：index.php?r=tblgoods/boss-dashboard
	 * 返回：今日营收卡（较昨日增幅）+ 订单数/客单价/退款单 + 近7天营业额 + 今日支付构成
	 * 口径与 reportsummary 一致：营业日起 08:00，实收 = amount + balance_used，不含已退单
	 */
	/**
	 * 老板端统一净额口径：
	 * - 已退单（全额退款）整单排除；
	 * - 已结账订单的部分退款从营业额/实收/支付渠道中扣除；
	 * - 时间按成功支付时间归属，与 reportStats / 财务报表一致。
	 */
	private function bossNetRevenue($shop, $s, $e): float
	{
		$gross = (float)\Yii::$app->db->createCommand(
			"SELECT COALESCE(SUM(p.amount + p.balance_used),0)
			   FROM tbl_order_payment p JOIN tbl_orders o ON o.Id = p.order_id
			  WHERE p.status='success' AND p.shop_code=:shop AND o.Status<>'已退单'
			    AND p.paid_at BETWEEN :s AND :e",
			[':shop' => $shop, ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e)]
		)->queryScalar();
		$refund = $this->reportRefundTotals($shop, $s, $e);
		return round(max(0, $gross - (float)$refund['total']), 2);
	}

	/** 老板端营业额（订单应收口径）：已退单排除，部分退款按订单累计退款额扣除。 */
	private function bossNetOrderRevenue($shop, $s, $e): float
	{
		return round((float)\Yii::$app->db->createCommand(
			"SELECT COALESCE(SUM(GREATEST(o.Amount - COALESCE(o.RefundAmount,0),0)),0)
			   FROM tbl_orders o
			  WHERE o.shop_code=:shop AND o.Status<>'已退单'
			    AND o.Time BETWEEN :s AND :e",
			[':shop' => $shop, ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e)]
		)->queryScalar(), 2);
	}

	/** 老板端原销售渠道收款构成（不含已退单）。 */
	private function bossSalesPayments($shop, $s, $e): array
	{
		return $this->reportSalesPayments($shop, $s, $e);
	}

	/** 老板端退款资金方式构成（部分退款参与净额；全额退款仅在 RefundByFundMode 交班口径）。 */
	private function bossRefundPayments($shop, $s, $e): array
	{
		return $this->reportRefundChannels($shop, $s, $e);
	}

	/** 老板端净支付构成：允许负值，不得逐渠道 max(0)。 */
	private function bossNetPayments($shop, $s, $e): array
	{
		return $this->reportNetPayments(
			$this->bossSalesPayments($shop, $s, $e),
			$this->bossRefundPayments($shop, $s, $e)
		);
	}

	/** 老板端退款按资金方式（含部分+全额；供现金交班）。 */
	private function bossRefundByFundMode($shop, $s, $e): array
	{
		return $this->reportRefundByFundMode($shop, $s, $e);
	}

	/** 老板端退款资金方式笔数（部分+全额）。 */
	private function bossRefundByFundModeCounts($shop, $s, $e): array
	{
		return $this->reportRefundByFundModeCounts($shop, $s, $e);
	}

	/** 区间内已退款金额（含部分/全额，按原支付时间归属）。 */
	private function bossRefundAmount($shop, $s, $e): float
	{
		return round((float)\Yii::$app->db->createCommand(
			"SELECT COALESCE(SUM(rf.amount),0) FROM tbl_order_refunds rf
			   JOIN tbl_orders o ON o.Id = rf.order_id
			  WHERE rf.shop_code=:shop AND rf.status='已退款'
			    AND EXISTS (SELECT 1 FROM tbl_order_payment p
			                 WHERE p.order_id=o.Id AND p.status='success'
			                   AND p.paid_at BETWEEN :s AND :e)",
			[':shop' => $shop, ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e)]
		)->queryScalar(), 2);
	}

	/** 区间内退款记录数（含部分/全额，按原支付时间归属）。 */
	private function bossRefundCount($shop, $s, $e): int
	{
		return (int)\Yii::$app->db->createCommand(
			"SELECT COUNT(*) FROM tbl_order_refunds rf
			   JOIN tbl_orders o ON o.Id = rf.order_id
			  WHERE rf.shop_code=:shop AND rf.status='已退款'
			    AND EXISTS (SELECT 1 FROM tbl_order_payment p
			                 WHERE p.order_id=o.Id AND p.status='success'
			                   AND p.paid_at BETWEEN :s AND :e)",
			[':shop' => $shop, ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e)]
		)->queryScalar();
	}

	public function actionBossDashboard()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$shop = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$dashDay = trim((string)($data['date'] ?? ''));
		$hasDashDay = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dashDay) === 1
			&& strtotime($dashDay) !== false;
		$now = time();
		if ($hasDashDay) {
			$sToday = strtotime($dashDay . ' 08:00:00');
			$eToday = strtotime($dashDay . ' 23:59:59');
		} else {
			$sToday = strtotime(date('Y-m-d 08:00:00'));
			$eToday = $now;
		}

		// —— 今日核心指标（复用 reportStats：订单数/实收/客单价）——
		$today = $this->reportStats($sToday, $eToday);

		// —— 昨日全天（08:00–23:59）用于环比 ——
		$yest = $this->reportStats($sToday - 86400, $sToday - 1);
		$growth = null;
		if ($yest['revenue'] > 0.005) {
			$growth = round(($today['revenue'] - $yest['revenue']) / $yest['revenue'] * 100, 1);
		}

		// —— 退款记录数：今日成功收款对应的部分/全额退款 ——
		$refunds = $this->bossRefundCount($shop, $sToday, $eToday);

		// —— 近 7 天营业额（自然日聚合，已扣部分退款；全额退款订单排除）——
		$weekAnchor = $hasDashDay ? strtotime($dashDay . ' 00:00:00') : strtotime(date('Y-m-d 00:00:00'));
		$wStart = strtotime(date('Y-m-d 00:00:00', $weekAnchor - 6 * 86400));
		$wEnd = $weekAnchor + 86400;
		$wRows = \Yii::$app->db->createCommand(
			"SELECT DATE_FORMAT(p.paid_at, '%Y-%m-%d') d, ROUND(SUM(p.amount + p.balance_used), 2) amt
			 FROM tbl_order_payment p JOIN tbl_orders o ON o.Id = p.order_id
			 WHERE p.status='success' AND p.shop_code=:shop AND o.Status<>'已退单'
			   AND p.paid_at >= :s AND p.paid_at < :e
			 GROUP BY d",
			[':shop' => $shop, ':s' => date('Y-m-d H:i:s', $wStart), ':e' => date('Y-m-d H:i:s', $wEnd)]
		)->queryAll();
		$wMap = [];
		foreach ($wRows as $r) $wMap[$r['d']] = (float)$r['amt'];
		$refundDay = $this->reportRefundByTime($shop, $wStart, $wEnd, '%Y-%m-%d');
		foreach ($wMap as $d => $amt) {
			$wMap[$d] = round(max(0, $amt - (float)($refundDay[$d] ?? 0)), 2);
		}
		$weekNames = ['周日', '周一', '周二', '周三', '周四', '周五', '周六']; // date('w') 0=周日
		$week = [];
		for ($i = 6; $i >= 0; $i--) {
			$t = $weekAnchor - $i * 86400;
			$key = date('Y-m-d', $t);
			$week[] = [
				'Date'   => date('m-d', $t),
				'Label'  => $hasDashDay ? date('m-d', $t) : ($i === 0 ? '今天' : ($weekNames[date('w', $t)] ?? '')),
				'Amount' => $wMap[$key] ?? 0.0,
			];
		}

		// —— 今日支付构成：Sales / Refund / Net 三分项；Net 允许负值 ——
		$salesPayments = $this->bossSalesPayments($shop, $sToday, $eToday);
		$refundPayments = $this->bossRefundPayments($shop, $sToday, $eToday);
		$netPayments = $this->reportNetPayments($salesPayments, $refundPayments);
		$refundByFundMode = $this->bossRefundByFundMode($shop, $sToday, $eToday);
		$refundByFundModeCounts = $this->bossRefundByFundModeCounts($shop, $sToday, $eToday);

		return ['code' => 200, 'data' => [
			'Shop' => ['ShopCode' => $shop, 'ShopName' => $this->shopNameOf($shop)],
			'Today' => [
				'Revenue'     => $today['revenue'],
				'Orders'      => $today['orders'],
				'AvgPrice'    => $today['avg'],
				'Refunds'     => $refunds,
				'RevYesterday'=> $yest['revenue'],
				'Growth'      => $growth, // 百分比数值，null=昨日无数据
			],
			'Week'     => $week,
			'Payments' => $netPayments,
			'SalesPayments' => $salesPayments,
			'RefundPayments' => $refundPayments,
			'NetPayments' => $netPayments,
			'RefundByFundMode' => $refundByFundMode,
			'RefundByFundModeCounts' => $refundByFundModeCounts,
		]];
	}


	// ==================== 老板端·经营总览二级页（10-05） ====================

	/**
	 * 营业额明细（今日/本周/本月/自定义）
	 * 路由：index.php?r=tblgoods/boss-sales-detail
	 * 入参：range=today|week|month|custom，dateFrom/dateTo（custom 用，Y-m-d）
	 */
	public function actionBossSalesDetail()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		if (!$this->currentBoss()) return $this->bossFail('登录已过期，请重新登录', 401);
		$shop = $this->currentShopCode();
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$range = (string)($data['range'] ?? 'today');

		// —— 计算区间（口径与 reportsummary 一致：今日从 08:00 起）——
		$today0 = strtotime(date('Y-m-d 00:00:00'));
		if ($range === 'week') {
			$s = strtotime(date('Y-m-d 08:00:00', strtotime('-6 days')));
			$e = time();
			$label = '近7天';
		} elseif ($range === 'month') {
			$s = strtotime(date('Y-m-01 08:00:00'));
			$e = time();
			$label = '本月';
		} elseif ($range === 'custom') {
			$from = trim((string)($data['dateFrom'] ?? ''));
			$to = trim((string)($data['dateTo'] ?? ''));
			if ($from === '' || $to === '' || strtotime($from) === false || strtotime($to) === false) {
				return $this->bossFail('请选择起止日期');
			}
			if (strtotime($from) > strtotime($to)) list($from, $to) = [$to, $from];
			$s = strtotime($from . ' 08:00:00');
			$e = strtotime($to . ' 23:59:59');
			$label = $from . ' ~ ' . $to;
		} else {
			$range = 'today';
			$s = strtotime(date('Y-m-d 08:00:00'));
			$e = time();
			$label = '今日';
		}

		// —— 核心指标（净额：排除已退单，扣部分退款）——
		$rev = $this->bossNetRevenue($shop, $s, $e);
		$recv = $rev;

		// 已支付订单数（部分退款订单仍计 1 单；全额退款订单排除）；菜品数按有效数量。
		$stat = $this->reportStats($s, $e);
		$orders = (int)$stat['orders'];
		$qty = (float)$db->createCommand(
			"SELECT COALESCE(SUM(GREATEST(i.qty - i.return_qty - i.refunded_qty,0)),0)
			   FROM tbl_order_items i JOIN tbl_orders o ON o.Id = i.order_id
			  WHERE i.shop_code=:c AND o.shop_code=:c AND o.Status<>'已退单'
			    AND o.Time BETWEEN :s AND :e",
			[':c' => $shop, ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e)])->queryScalar();

		// —— 较上期增幅（等长前置区间，净额）——
		$prevS = $s - ($e - $s);
		$prevE = $s - 1;
		if ($range === 'today') {
			$prevS = $s - 86400;
			$prevE = $e - 86400;
		}
		$prevRev = $this->bossNetRevenue($shop, $prevS, $prevE);
		$growth = null;
		if ($prevRev > 0.005) $growth = round(($rev - $prevRev) / $prevRev * 100, 1);

		// —— 支付构成：Sales / Refund / Net 三分项；Net 允许负值 ——
		$salesPayments = $this->bossSalesPayments($shop, $s, $e);
		$refundPayments = $this->bossRefundPayments($shop, $s, $e);
		$netPayments = $this->reportNetPayments($salesPayments, $refundPayments);
		$refundByFundMode = $this->bossRefundByFundMode($shop, $s, $e);
		$refundByFundModeCounts = $this->bossRefundByFundModeCounts($shop, $s, $e);

		// —— 分布图：today 按小时（08–22），其余按日；均扣部分退款 ——
		$dist = [];
		if ($range === 'today') {
			$map = [];
			foreach ($db->createCommand(
				"SELECT DATE_FORMAT(p.paid_at, '%H') h, ROUND(SUM(p.amount + p.balance_used),2) amt
				 FROM tbl_order_payment p JOIN tbl_orders o ON o.Id = p.order_id
				 WHERE p.status='success' AND p.shop_code=:c AND o.Status<>'已退单'
				   AND p.paid_at BETWEEN :s AND :e GROUP BY h",
				[':c' => $shop, ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e)])->queryAll() as $r) {
				$map[(int)$r['h']] = (float)$r['amt'];
			}
			$refundHour = $this->reportRefundByTime($shop, $s, $e, '%H');
			for ($h = 8; $h <= 22; $h++) {
				$dist[] = ['Label' => $h . '时',
					'Amount' => round(max(0, ($map[$h] ?? 0.0) - (float)($refundHour[(string)$h] ?? 0)), 2)];
			}
			$distLabel = '时段分布';
		} else {
			$map = [];
			foreach ($db->createCommand(
				"SELECT DATE_FORMAT(p.paid_at, '%Y-%m-%d') d, ROUND(SUM(p.amount + p.balance_used),2) amt
				 FROM tbl_order_payment p JOIN tbl_orders o ON o.Id = p.order_id
				 WHERE p.status='success' AND p.shop_code=:c AND o.Status<>'已退单'
				   AND p.paid_at BETWEEN :s AND :e GROUP BY d",
				[':c' => $shop, ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e)])->queryAll() as $r) {
				$map[$r['d']] = (float)$r['amt'];
			}
			$refundDay = $this->reportRefundByTime($shop, $s, $e, '%Y-%m-%d');
			for ($t = strtotime(date('Y-m-d 00:00:00', $s)); $t <= $today0; $t += 86400) {
				$key = date('Y-m-d', $t);
				$dist[] = ['Label' => date('m-d', $t),
					'Amount' => round(max(0, ($map[$key] ?? 0.0) - (float)($refundDay[$key] ?? 0)), 2)];
			}
			$distLabel = '每日营业额';
		}

		return $this->bossOk([
			'Range'    => $range,
			'Label'    => $label,
			'Revenue'  => round($rev, 2),
			'Received' => round($recv, 2),
			'Growth'   => $growth,
			'Orders'   => $orders,
			'AvgPrice' => $orders > 0 ? round($rev / $orders, 1) : 0,
			'AvgDishes' => $orders > 0 ? round($qty / $orders, 1) : 0,
			'Payments' => $netPayments,
			'SalesPayments' => $salesPayments,
			'RefundPayments' => $refundPayments,
			'NetPayments' => $netPayments,
			'RefundByFundMode' => $refundByFundMode,
			'RefundByFundModeCounts' => $refundByFundModeCounts,
			'DistLabel' => $distLabel,
			'Dist'     => $dist,
		]);
	}


	/**
	 * 订单列表（老板端）：来源 tab + 分页 + 当日合计
	 * 路由：index.php?r=tblgoods/boss-order-list
	 * 入参：tab=all|dine|scan|takeout，page，pageSize
	 */
	public function actionBossOrderList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		if (!$this->currentBoss()) return $this->bossFail('登录已过期，请重新登录', 401);
		$shop = $this->currentShopCode();
		$db = \Yii::$app->db;

		// 顺带清扫 0 菜品超时单：不再只依赖收银端轮询，老板/店长打开订单列表也会触发（60 秒节流），
		// 避免收银机一关、空壳单就挂在「进行中」（2026-10-21）
		static $lastBossSweep = [];
		if (($lastBossSweep[$shop] ?? 0) + 60 <= time()) {
			$lastBossSweep[$shop] = time();
			try { $this->zombieSweep($db, $shop); } catch (\Throwable $e) { /* 不影响列表 */ }
		}

		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$tab = (string)($data['tab'] ?? 'all');
		$page = max(1, (int)($data['page'] ?? 1));
		$pageSize = (int)($data['pageSize'] ?? 20);
		if ($pageSize < 1 || $pageSize > 50) $pageSize = 20;
		$dateFrom = trim((string)($data['dateFrom'] ?? ''));
		$dateTo = trim((string)($data['dateTo'] ?? ''));
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) $dateFrom = '';
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) $dateTo = '';
		if ($dateFrom !== '' && $dateTo !== '' && strtotime($dateFrom) > strtotime($dateTo)) {
			list($dateFrom, $dateTo) = [$dateTo, $dateFrom];
		}

		// 来源：POS 点餐（有收银员）= 堂食；无收银员 = 无收银员渠道（扫码点餐/点餐宝自助）；外卖暂无渠道
		// 注意：Cashier 可能为 NULL（开台占位单多为 NULL），直接 `= ''` / `<> ''` 会让这些单
		// 既不在堂食也不在自助里 —— counts 加不齐、且被行上标为「扫码点餐」却在 tab 里找不到。
		// 故统一用 COALESCE 归一化后再比较。
		$tabWhere = [
			'all'    => '1=1',
			'dine'   => "COALESCE(o.Cashier, '') <> ''",
			'scan'   => "COALESCE(o.Cashier, '') = ''",
			'takeout'=> '1=0',
		];
		$tw = $tabWhere[$tab] ?? '1=1';

		$dateWhere = [];
		$params = [':c' => $shop];
		$orderDate = "COALESCE(DATE(o.Time), DATE((SELECT MIN(opf.paid_at) FROM tbl_order_payment opf WHERE opf.order_id = o.Id AND opf.status = 'success')))";
		if ($dateFrom !== '') {
			$dateWhere[] = "{$orderDate} >= :bdf";
			$params[':bdf'] = $dateFrom;
		}
		if ($dateTo !== '') {
			$dateWhere[] = "{$orderDate} < :bdt";
			$params[':bdt'] = date('Y-m-d', strtotime($dateTo) + 86400);
		}
		$dateSql = $dateWhere ? ' AND ' . implode(' AND ', $dateWhere) : '';
		$baseNoTab = "FROM tbl_orders o WHERE o.shop_code = :c{$dateSql}";
		$base = "{$baseNoTab} AND $tw";

		$counts = [];
		foreach ($tabWhere as $k => $w2) {
			$counts[$k] = $k === 'takeout' ? 0 : (int)$db->createCommand(
				"SELECT COUNT(*) {$baseNoTab} AND $w2", $params)->queryScalar();
		}

		$total = (int)$db->createCommand("SELECT COUNT(*) $base", $params)->queryScalar();
		// 订单合计按退款净额：部分退款扣减；全额退款订单（已退单）排除。
		$sum = (float)$db->createCommand(
			"SELECT COALESCE(SUM(GREATEST(o.Amount - COALESCE(o.RefundAmount,0),0)),0) $base AND o.Status <> '已退单'",
			$params)->queryScalar();

		$rows = $db->createCommand(
			"SELECT o.* $base ORDER BY o.Id DESC LIMIT " . (($page - 1) * $pageSize) . ', ' . $pageSize,
			$params)->queryAll();
		$liveDishes = $this->orderDishesByOrderIds($db, $shop, array_column($rows, 'Id'));
		$list = [];
		foreach ($rows as $r) {
			// 菜品摘要：前两个菜名 × 数量
			$oid = (int)$r['Id'];
			$dishes = array_key_exists($oid, $liveDishes)
				? $liveDishes[$oid]
				: (json_decode((string)$r['Dishes'], true) ?: []);
			$names = [];
			$qty = 0;
			foreach ($dishes as $d) { $qty += (float)($d['qty'] ?? 0); }
			foreach (array_slice($dishes, 0, 2) as $d) {
				$names[] = (string)($d['name'] ?? '') . '×' . rtrim(rtrim(number_format((float)($d['qty'] ?? 0), 1), '0'), '.');
			}
			$more = count($dishes) - 2;
			if ($more > 0) $names[] = '等 ' . count($dishes) . ' 项';
			$source = ((string)$r['Cashier'] !== '') ? '堂食' : '扫码点餐';
			// 最近一次收款时间
			$paidAt = (string)$db->createCommand(
				"SELECT MAX(paid_at) FROM tbl_order_payment WHERE order_id = :i AND status = 'success'",
				[':i' => (int)$r['Id']])->queryScalar();
			$list[] = [
				'id'        => (int)$r['Id'],
				'orderNo'   => (string)$r['OrderNo'],
				'tableNo'   => (string)$r['TableNo'],
				'source'    => $source,
				'status'    => (string)$r['Status'],
				'summary'   => implode('，', array_filter($names)),
				'qty'       => $qty,
				'time'      => (string)$r['Time'],
				'paidAt'    => $paidAt,
				'payMethod' => (string)$r['PayMethod'],
				'cashier'   => (string)$r['Cashier'],
				'memberName'=> (string)$r['MemberName'],
				// amount 为退款后净额；grossAmount/refundAmount 保留原始金额与累计退款，供 UI 展示。
				'amount'    => round(max(0, (float)$r['Amount'] - (float)$r['RefundAmount']), 2),
				'grossAmount' => round((float)$r['Amount'], 2),
				'refundAmount' => round((float)$r['RefundAmount'], 2),
			];
		}
		$dateLabel = '';
		if ($dateFrom !== '' && $dateTo !== '') {
			$dateLabel = $dateFrom === $dateTo ? $dateFrom : ($dateFrom . ' ~ ' . $dateTo);
		} elseif ($dateFrom !== '') {
			$dateLabel = $dateFrom . ' 起';
		} elseif ($dateTo !== '') {
			$dateLabel = '截至 ' . $dateTo;
		}
		return $this->bossOk([
			'list' => $list, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize,
			'pages' => (int)ceil($total / max(1, $pageSize)),
			'counts' => $counts,
			'sum' => round($sum, 2),
			'summaryText' => ($dateLabel !== '' ? $dateLabel . ' 下单' : '全部日期'),
		]);
	}


	/**
	 * 订单详情（老板端，复用收银端逻辑 + token 鉴权）
	 * 路由：index.php?r=tblgoods/boss-order-detail  入参：id
	 */
	public function actionBossOrderDetail()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		if (!$this->currentBoss()) return $this->bossFail('登录已过期，请重新登录', 401);
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id = (int)($data['id'] ?? 0);
		if ($id <= 0) return $this->bossFail('参数错误');

		$row = $db->createCommand('SELECT * FROM tbl_orders WHERE Id = :i AND shop_code = :c',
			[':i' => $id, ':c' => $this->currentShopCode()])->queryOne();
		if (!$row) return $this->bossFail('订单不存在');

		// 历史订单快照可能缺加菜；订单详情统一从真实明细行重建。
		$liveDishMap = $this->orderDishesByOrderIds($db, $this->currentShopCode(), [$id]);
		$dishes = array_key_exists($id, $liveDishMap)
			? $liveDishMap[$id]
			: (json_decode((string)$row['Dishes'], true) ?: []);
		$payments = [];
		$tenderedTotal = 0.0;
		$changeTotal = 0.0;
		$actualIncome = 0.0;
		$balanceUsedTotal = 0.0;
		foreach ($db->createCommand(
			"SELECT method, amount, balance_used, change_amount, tendered_amount, payer_name, paid_at
			   FROM tbl_order_payment WHERE order_id = :i AND status = 'success' ORDER BY id ASC",
			[':i' => $id])->queryAll() as $p) {
			$net = round((float)$p['amount'], 2);
			$bal = round((float)$p['balance_used'], 2);
			$change = round((float)$p['change_amount'], 2);
			$tendered = round((float)$p['tendered_amount'], 2);
			if ($tendered <= 0.001) $tendered = round($net + $change, 2);
			$income = round($net + $bal, 2);
			$tenderedTotal += $tendered;
			$changeTotal += $change;
			$actualIncome += $income;
			$balanceUsedTotal += $bal;
			$payments[] = [
				'method' => (string)$p['method'],
				'amount' => $net,
				'balanceUsed' => $bal,
				'changeAmount' => $change,
				'tenderedAmount' => $tendered,
				'actualIncome' => $income,
				'paidAt' => (string)$p['paid_at'],
			];
		}
		if (!$payments) {
			$actualIncome = round((float)$row['ReceivedAmount'] + (float)$row['BalanceUsed'], 2);
			$changeTotal = round((float)$row['ChangeAmount'], 2);
			$tenderedTotal = round((float)($row['TenderedAmount'] ?? 0), 2);
			if ($tenderedTotal <= 0.001) $tenderedTotal = round($actualIncome + $changeTotal, 2);
			$balanceUsedTotal = round((float)$row['BalanceUsed'], 2);
		}
		if ($payments) {
			if ($changeTotal <= 0.001 && (float)$row['ChangeAmount'] > 0.001) {
				$changeTotal = round((float)$row['ChangeAmount'], 2);
			}
			$orderTendered = round((float)($row['TenderedAmount'] ?? 0), 2);
			if ($orderTendered > 0.001) {
				$tenderedTotal = $orderTendered;
			} elseif ($tenderedTotal <= 0.001) {
				$tenderedTotal = round($actualIncome + $changeTotal, 2);
			}
		}
		// 优惠明细
		$discounts = [];
		if ((float)$row['PromoAmount'] > 0.001) $discounts[] = ['name' => '活动 · ' . (string)$row['PromoName'], 'amount' => round((float)$row['PromoAmount'], 2)];
		if ((float)$row['MemberDiscount'] > 0.001) $discounts[] = ['name' => '会员折扣 · ' . (string)$row['MemberLevel'], 'amount' => round((float)$row['MemberDiscount'], 2)];
		if ((float)$row['CouponDiscount'] > 0.001) $discounts[] = ['name' => '优惠券 · ' . (string)$row['CouponName'], 'amount' => round((float)$row['CouponDiscount'], 2)];
		if ((float)$row['Discount'] > 0.001 && !$discounts) $discounts[] = ['name' => '整单优惠', 'amount' => round((float)$row['Discount'], 2)];

		$source = ((string)$row['Cashier'] !== '') ? '堂食' : '扫码点餐';
		return $this->bossOk([
			'id'        => (int)$row['Id'],
			'orderNo'   => (string)$row['OrderNo'],
			'tableNo'   => (string)$row['TableNo'],
			'source'    => $source,
			'status'    => (string)$row['Status'],
			'people'    => (int)$row['People'],
			'time'      => (string)$row['Time'],
			'payMethod' => (string)$row['PayMethod'],
			'cashier'   => (string)$row['Cashier'],
			'waiter'    => (string)$row['Waiter'],
			'memberName' => (string)$row['MemberName'],
			'amount'    => round((float)$row['Amount'], 2),
			'dueAmount' => round((float)$row['Amount'], 2),
			'tenderedAmount' => round($tenderedTotal, 2),
			'paidAmount'     => round($tenderedTotal, 2),
			'changeAmount'   => round($changeTotal, 2),
			'changeTotal'    => round($changeTotal, 2),
			'tenderedTotal'  => round($tenderedTotal, 2),
			'netAppliedAmount' => round($actualIncome, 2),
			'actualIncome'     => round($actualIncome, 2),
			'balanceUsedAmount'=> round($balanceUsedTotal, 2),
			'receivedAmount'   => round($actualIncome - $balanceUsedTotal, 2),
			'subtotal'  => round((float)$row['Subtotal'], 2),
			'serviceFee' => round((float)$row['ServiceFee'], 2),
			'discounts' => $discounts,
			'dishes'    => array_map(function ($d) {
				return [
					'name'  => (string)($d['name'] ?? ''),
					'spec'  => (string)($d['spec'] ?? ''),
					'price' => round((float)($d['price'] ?? 0), 2),
					'qty'   => round((float)($d['qty'] ?? 0), 2),
				];
			}, $dishes),
			'payments'  => $payments,
			'refundAmount' => round((float)$row['RefundAmount'], 2),
			'remark'    => (string)$row['Remark'],
		]);
	}


	/**
	 * 对账报表（按营业日）
	 * 路由：index.php?r=tblgoods/boss-recon  入参：date（默认今天，Y-m-d）
	 */
	public function actionBossRecon()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		if (!$this->currentBoss()) return $this->bossFail('登录已过期，请重新登录', 401);
		$shop = $this->currentShopCode();
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$date = trim((string)($data['date'] ?? date('Y-m-d')));
		if (strtotime($date) === false) $date = date('Y-m-d');
		$s = date('Y-m-d H:i:s', strtotime($date . ' 00:00:00'));
		$e = date('Y-m-d H:i:s', strtotime($date . ' 23:59:59'));

		// 营业额（应收口径）：排除已退单，扣已结账订单的部分退款
		$revenue = $this->bossNetOrderRevenue($shop, strtotime($s), strtotime($e));
		// 实收合计（收款流水，净额）
		$received = $this->bossNetRevenue($shop, strtotime($s), strtotime($e));
		// 退款（部分+全额，按原支付时间归属）
		$refund = $this->bossRefundAmount($shop, strtotime($s), strtotime($e));
		// 优惠让利（活动+会员折扣+优惠券）
		$discount = (float)$db->createCommand(
			"SELECT COALESCE(SUM(PromoAmount + MemberDiscount + CouponDiscount),0) FROM tbl_orders
			 WHERE shop_code=:c AND Status<>'已退单' AND Time BETWEEN :s AND :e",
			[':c' => $shop, ':s' => $s, ':e' => $e])->queryScalar();

		// 支付渠道分账：原销售 / 退款资金方式 / 净额（允许负值）
		$channelCounts = [];
		foreach ($db->createCommand(
			"SELECT p.method m, COUNT(*) n
			 FROM tbl_order_payment p JOIN tbl_orders o ON o.Id = p.order_id
			 WHERE p.status='success' AND p.shop_code=:c AND o.Status<>'已退单'
			   AND p.paid_at BETWEEN :s AND :e GROUP BY p.method",
			[':c' => $shop, ':s' => $s, ':e' => $e])->queryAll() as $r) {
			$key = $this->reportPayKey((string)$r['m']);
			$channelCounts[$key] = ($channelCounts[$key] ?? 0) + (int)$r['n'];
		}
		$channelLabels = ['cash' => '现金', 'card' => '银行卡', 'member' => '会员余额', 'group' => '团购券核销', 'scan' => '扫码'];
		$salesPayments = $this->bossSalesPayments($shop, strtotime($s), strtotime($e));
		$refundPayments = $this->bossRefundPayments($shop, strtotime($s), strtotime($e));
		$refundCounts = $this->reportRefundChannelCounts($shop, strtotime($s), strtotime($e));
		$netPayments = $this->reportNetPayments($salesPayments, $refundPayments);
		$refundByFundMode = $this->bossRefundByFundMode($shop, strtotime($s), strtotime($e));
		$refundByFundModeCounts = $this->bossRefundByFundModeCounts($shop, strtotime($s), strtotime($e));
		// 三段渠道分别构建：销售笔数、退款笔数、净额互不复用。
		$salesChannels = [];
		foreach ($salesPayments as $key => $amount) {
			$count = (int)($channelCounts[$key] ?? 0);
			if (abs((float)$amount) < 0.005 && $count === 0) continue;
			$salesChannels[] = ['method' => $channelLabels[$key] ?? $key,
				'count' => $count, 'salesCount' => $count, 'refundCount' => 0,
				'amount' => round((float)$amount, 2)];
		}
		$refundChannels = [];
		foreach ($refundPayments as $key => $amount) {
			$count = (int)($refundCounts[$key] ?? 0);
			if (abs((float)$amount) < 0.005 && $count === 0) continue;
			$refundChannels[] = ['method' => $channelLabels[$key] ?? $key,
				'count' => $count, 'salesCount' => 0, 'refundCount' => $count,
				'amount' => round((float)$amount, 2)];
		}
		$channels = [];
		foreach ($netPayments as $key => $amount) {
			$salesCount = (int)($channelCounts[$key] ?? 0);
			$refundCount = (int)($refundCounts[$key] ?? 0);
			if (abs((float)$amount) < 0.005 && $salesCount === 0 && $refundCount === 0) continue;
			$channels[] = ['method' => $channelLabels[$key] ?? $key,
				'count' => $salesCount + $refundCount,
				'salesCount' => $salesCount, 'refundCount' => $refundCount,
				'amount' => round((float)$amount, 2), 'net' => round((float)$amount, 2)];
		}
		usort($salesChannels, function ($a, $b) { return $b['amount'] <=> $a['amount']; });
		usort($refundChannels, function ($a, $b) { return $b['amount'] <=> $a['amount']; });
		usort($channels, function ($a, $b) { return $b['amount'] <=> $a['amount']; });

		// 当日交班（对账用）
		$shifts = [];
		foreach ($db->createCommand(
			"SELECT s.* FROM tbl_shifts s WHERE s.shop_code=:c AND s.opened_at BETWEEN :s AND :e ORDER BY s.id",
			[':c' => $shop, ':s' => $s, ':e' => $e])->queryAll() as $r) {
			$shifts[] = [
				'id' => (int)$r['id'],
				'shiftNo' => (string)$r['shift_no'],
				'cashierName' => (string)$r['cashier_name'],
				'openedAt' => (string)$r['opened_at'],
				'closedAt' => (string)$r['closed_at'],
				'totalAmount' => round((float)$r['total_amount'], 2),
				'cashAmount' => round((float)$r['cash_amount'], 2),
				'diffCash' => round((float)$r['diff_cash'], 2),
				'status' => (string)$r['status'],
			];
		}

		// 菜品销售从真实明细聚合，不能读取历史订单可能残缺的 Dishes 快照。
		$dishes = [];
		foreach ($db->createCommand(
			"SELECT i.product_name name,
			        SUM(GREATEST(i.qty - i.return_qty - i.refunded_qty, 0)) qty,
			        SUM(i.price * GREATEST(i.qty - i.return_qty - i.refunded_qty, 0)) amount
			   FROM tbl_order_items i
			   JOIN tbl_orders o ON o.Id = i.order_id AND o.shop_code = i.shop_code
			  WHERE o.shop_code = :c AND o.Status <> '已退单' AND o.Time BETWEEN :s AND :e
			  GROUP BY i.product_name
			 HAVING qty > 0",
			[':c' => $shop, ':s' => $s, ':e' => $e])->queryAll() as $d) {
			$dishes[] = [
				'name' => (string)$d['name'],
				'qty' => round((float)$d['qty'], 1),
				'amount' => round((float)$d['amount'], 2),
			];
		}
		usort($dishes, function ($a, $b) { return $b['amount'] <=> $a['amount']; });

		return $this->bossOk([
			'Date' => $date,
			'Weekday' => ['周日','周一','周二','周三','周四','周五','周六'][(int)date('w', strtotime($date))],
			'Revenue' => round($revenue, 2),
			'Received' => round($received, 2),
			'Refund' => round($refund, 2),
			'Discount' => round($discount, 2),
			'Channels' => $channels,
			'SalesChannels' => $salesChannels,
			'RefundChannels' => $refundChannels,
			'RefundByFundMode' => $refundByFundMode,
			'RefundByFundModeCounts' => $refundByFundModeCounts,
			'Shifts' => $shifts,
			'Dishes' => $dishes,
		]);
	}


	/**
	 * 会员管理列表（老板端）：搜索 + tab 筛选 + 统计
	 * 路由：index.php?r=tblgoods/boss-member-list
	 * 入参：keyword，tab=all|stored|new|sleep，page，pageSize
	 */
	public function actionBossMemberList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		if (!$this->currentBoss()) return $this->bossFail('登录已过期，请重新登录', 401);
		$shop = $this->currentShopCode();
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$keyword = trim((string)($data['keyword'] ?? ''));
		$tab = (string)($data['tab'] ?? 'all');
		$page = max(1, (int)($data['page'] ?? 1));
		$pageSize = (int)($data['pageSize'] ?? 10);
		if ($pageSize < 1 || $pageSize > 50) $pageSize = 10;

		$where = ['shop_code = :c']; $params = [':c' => $shop];
		if ($keyword !== '') {
			$where[] = '(name LIKE :kw OR phone LIKE :kw OR card_no LIKE :kw)';
			$params[':kw'] = '%' . $keyword . '%';
		}
		if ($tab === 'stored') $where[] = 'balance + gift_balance > 0.001';
		if ($tab === 'new') $where[] = 'created_at >= ' . date('Y-m-01 00:00:00');
		if ($tab === 'sleep') {
			// 沉睡：90 天无消费记录（也无消费流水）
			$where[] = "status = '正常' AND Id NOT IN (
				SELECT DISTINCT member_id FROM tbl_member_logs WHERE type = '消费' AND created_at >= :sleepAt
				UNION SELECT DISTINCT Id FROM tbl_orders WHERE MemberId IS NOT NULL AND MemberId > 0
				  AND Time >= :sleepAt2)";
			$params[':sleepAt'] = date('Y-m-d H:i:s', strtotime('-90 days'));
			$params[':sleepAt2'] = date('Y-m-d H:i:s', strtotime('-90 days'));
		}
		$w = ' WHERE ' . implode(' AND ', $where);

		// —— 统计 ——
		$stat = $db->createCommand(
			"SELECT COUNT(*) n,
			        COALESCE(SUM(balance + gift_balance),0) bal,
			        COALESCE(SUM(CASE WHEN created_at >= :month THEN 1 ELSE 0 END),0) newN,
			        COALESCE(SUM(total_consume),0) consume,
			        COALESCE(SUM(consume_count),0) consumeN
			 FROM tbl_members WHERE shop_code = :c",
			[':c' => $shop, ':month' => date('Y-m-01 00:00:00')])->queryOne();
		$balTotal = (float)$stat['bal'];
		$consumeTotal = (float)$stat['consume'];
		$usedPct = ($consumeTotal + $balTotal) > 0.001 ? round($consumeTotal / ($consumeTotal + $balTotal) * 100) : 0;

		$total = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_members' . $w, $params)->queryScalar();
		$rows = $db->createCommand(
			'SELECT id, card_no, name, phone, level, balance, gift_balance, points, total_consume, consume_count, status, joined_at, created_at
			 FROM tbl_members' . $w . ' ORDER BY id DESC LIMIT ' . (($page - 1) * $pageSize) . ', ' . $pageSize,
			$params)->queryAll();
		$list = [];
		foreach ($rows as $r) {
			$lastConsume = (string)$db->createCommand(
				"SELECT MAX(created_at) FROM tbl_member_logs WHERE member_id = :i AND type = '消费'",
				[':i' => (int)$r['id']])->queryScalar();
			$list[] = [
				'id' => (int)$r['id'],
				'cardNo' => (string)$r['card_no'],
				'name' => (string)$r['name'],
				'phone' => (string)$r['phone'],
				'level' => (string)$r['level'],
				'balance' => round((float)$r['balance'] + (float)$r['gift_balance'], 2),
				'points' => (int)$r['points'],
				'consumeCount' => (int)$r['consume_count'],
				'totalConsume' => round((float)$r['total_consume'], 2),
				'status' => (string)$r['status'],
				'joinedAt' => (string)($r['joined_at'] ?: substr((string)$r['created_at'], 0, 10)),
				'lastConsumeAt' => $lastConsume,
			];
		}
		return $this->bossOk([
			'list' => $list, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize,
			'pages' => (int)ceil($total / max(1, $pageSize)),
			'stats' => [
				'members' => (int)$stat['n'],
				'newThisMonth' => (int)$stat['newN'],
				'balanceTotal' => round($balTotal, 2),
				'usedPct' => $usedPct,
			],
		]);
	}


	/**
	 * 会员详情（老板端）：基本资料 + 统计 + 最近流水
	 * 路由：index.php?r=tblgoods/boss-member-detail  入参：id
	 */
	public function actionBossMemberDetail()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		if (!$this->currentBoss()) return $this->bossFail('登录已过期，请重新登录', 401);
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id = (int)($data['id'] ?? 0);
		if ($id <= 0) return $this->bossFail('参数错误');
		$m = $db->createCommand('SELECT * FROM tbl_members WHERE id = :i AND shop_code = :c',
			[':i' => $id, ':c' => $this->currentShopCode()])->queryOne();
		if (!$m) return $this->bossFail('会员不存在');

		$logs = [];
		foreach ($db->createCommand(
			'SELECT id, type, title, amount, principal_amount, gift_amount, promotion_id, promotion_name,
			        balance_before, balance_after, pay_method, points_change, status, remark, created_at
			 FROM tbl_member_logs WHERE member_id = :i ORDER BY id DESC LIMIT 15',
			[':i' => $id])->queryAll() as $r) {
			$logs[] = [
				'id' => (int)$r['id'],
				'type' => (string)$r['type'],
				'title' => (string)$r['title'],
				'amount' => round((float)$r['amount'], 2),
				'principalAmount' => round((float)($r['principal_amount'] ?? 0), 2),
				'giftAmount' => round((float)($r['gift_amount'] ?? 0), 2),
				'promotionId' => (int)($r['promotion_id'] ?? 0),
				'promotionName' => (string)($r['promotion_name'] ?? ''),
				'balanceBefore' => round((float)($r['balance_before'] ?? 0), 2),
				'balanceAfter' => round((float)($r['balance_after'] ?? 0), 2),
				'payMethod' => (string)$r['pay_method'],
				'pointsChange' => (int)$r['points_change'],
				'status' => (string)$r['status'],
				'remark' => (string)$r['remark'],
				'createdAt' => (string)$r['created_at'],
			];
		}
		$levels = [];
		foreach ($db->createCommand(
			'SELECT name FROM tbl_member_level WHERE shop_code = :c AND status = 1 ORDER BY level',
			[':c' => $this->currentShopCode()])->queryAll() as $r) {
			$levels[] = (string)$r['name'];
		}
		if (!$levels) $levels = ['普通', '白银', '黄金', '铂金'];

		return $this->bossOk([
			'id' => (int)$m['id'],
			'cardNo' => (string)$m['card_no'],
			'name' => (string)$m['name'],
			'phone' => (string)$m['phone'],
			'gender' => (string)$m['gender'],
			'birthday' => (string)$m['birthday'],
			'level' => (string)$m['level'],
			// tbl_members.balance 已包含赠送金额；本金 = 余额 − 赠送账本，避免重复加总。
			'balance' => round((float)$m['balance'], 2),
			'balanceBase' => round(max(0, (float)$m['balance'] - (float)$m['gift_balance']), 2),
			'balanceGift' => round((float)$m['gift_balance'], 2),
			'rechargeTotal' => round((float)$m['recharge_total'], 2),
			'giftTotal' => round((float)$m['gift_total'], 2),
			'points' => (int)$m['points'],
			'totalConsume' => round((float)$m['total_consume'], 2),
			'consumeCount' => (int)$m['consume_count'],
			'avgConsume' => (int)$m['consume_count'] > 0 ? round((float)$m['total_consume'] / (int)$m['consume_count'], 0) : 0,
			'status' => (string)$m['status'],
			'joinedAt' => (string)($m['joined_at'] ?: substr((string)$m['created_at'], 0, 10)),
			'logs' => $logs,
			'levels' => $levels,
		]);
	}


	/**
	 * 会员充值报价（老板端）
	 * 路由：index.php?r=tblgoods/boss-member-recharge-quote
	 * 入参：memberId、amount(本金)、promoId(可选)
	 */
	public function actionBossMemberRechargeQuote()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		if (!in_array((string)$boss->role, $this->bossRoles(), true)) {
			return $this->bossFail('当前账号无权查看充值报价', 403);
		}
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->memberRechargeQuoteCore((string)$boss->shop_code, $data);
		return !empty($r['ok'])
			? $this->bossOk($r['data'] ?? [], (string)($r['message'] ?? ''))
			: $this->bossFail((string)($r['message'] ?? '充值报价失败'));
	}


	/**
	 * 会员储值充值（老板端）
	 * 路由：index.php?r=tblgoods/boss-member-recharge
	 * 入参：memberId、amount、promoId(可选)、payMethod、clientActionId(必填)
	 */
	public function actionBossMemberRecharge()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		if (!in_array((string)$boss->role, $this->bossRoles(), true)) {
			return $this->bossFail('当前账号无权进行会员充值', 403);
		}
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->memberRechargeCore(
			(string)$boss->shop_code,
			$data,
			(string)$boss->employee_no,
			(string)$boss->name
		);
		return !empty($r['ok'])
			? $this->bossOk($r['data'] ?? [], (string)($r['message'] ?? ''))
			: $this->bossFail((string)($r['message'] ?? '充值失败'));
	}


	/**
	 * 会员资料编辑 / 调整等级（老板端）
	 * 路由：index.php?r=tblgoods/boss-member-save
	 * 入参：id, action=profile|level, name/phone/gender/birthday 或 level
	 */
	public function actionBossMemberSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id = (int)($data['id'] ?? 0);
		$act = (string)($data['action'] ?? 'profile');
		if ($id <= 0) return $this->bossFail('参数错误');
		$m = $db->createCommand('SELECT * FROM tbl_members WHERE id = :i AND shop_code = :c',
			[':i' => $id, ':c' => $this->currentShopCode()])->queryOne();
		if (!$m) return $this->bossFail('会员不存在');

		if ($act === 'level') {
			$level = trim((string)($data['level'] ?? ''));
			if ($level === '') return $this->bossFail('请选择等级');
			$levels = [];
			foreach ($db->createCommand('SELECT name FROM tbl_member_level WHERE shop_code = :c AND status = 1 ORDER BY level',
				[':c' => $this->currentShopCode()])->queryAll() as $r) $levels[] = (string)$r['name'];
			if (!$levels) $levels = ['普通', '白银', '黄金', '铂金'];
			if (!in_array($level, $levels, true)) return $this->bossFail('等级不存在');
			$db->createCommand()->update('tbl_members', ['level' => $level, 'updated_at' => date('Y-m-d H:i:s')], ['id' => $id])->execute();
			$this->writeOpLog($boss->employee_no, '调整会员等级', (string)$m['card_no'],
				(string)$m['name'] . '：' . (string)$m['level'] . ' → ' . $level, '', '老板助手', (string)$boss->name);
			return $this->bossOk(['level' => $level], '等级已调整为 ' . $level);
		}

		// profile
		$name = trim((string)($data['name'] ?? ''));
		$phone = trim((string)($data['phone'] ?? ''));
		$gender = trim((string)($data['gender'] ?? ''));
		$birthday = trim((string)($data['birthday'] ?? ''));
		if ($name === '') return $this->bossFail('请输入姓名');
		if ($phone !== '' && !preg_match('/^1\d{10}$/', $phone)) return $this->bossFail('手机号格式不正确');
		if ($phone !== '') {
			$dup = $db->createCommand('SELECT id FROM tbl_members WHERE shop_code = :c AND phone = :p AND id <> :i',
				[':c' => $this->currentShopCode(), ':p' => $phone, ':i' => $id])->queryScalar();
			if ($dup) return $this->bossFail('该手机号已被其它会员使用');
		}
		$db->createCommand()->update('tbl_members', [
			'name' => $name, 'phone' => $phone, 'gender' => $gender, 'birthday' => $birthday,
			'updated_at' => date('Y-m-d H:i:s'),
		], ['id' => $id])->execute();
		$this->writeOpLog($boss->employee_no, '编辑会员资料', (string)$m['card_no'],
			(string)$m['name'] . ' → ' . $name, '', '老板助手', (string)$boss->name);
		return $this->bossOk([], '资料已保存');
	}


	/**
	 * 老板端：菜品列表（分类 tab 计数 / 搜索含拼音首字母 / 统计）
	 * 路由：index.php?r=tblgoods/boss-goods-list
	 */
	public function actionBossGoodsList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		$db = \Yii::$app->db;
		$shop = $this->currentShopCode();
		$body = $this->requestBody();
		$cat = trim((string)($body['category'] ?? ''));
		$kw = trim((string)($body['keyword'] ?? ''));

		$rows = $db->createCommand(
			'SELECT id, code, name, category, image, description, price, orig_price, member_price,
			        unit, tag, spec, addons, price_mode, soldout, sales, use_stock, stock_qty, alert_qty, soldout_auto
			   FROM tbl_products WHERE shop_code = :c ORDER BY category, id',
			[':c' => $shop])->queryAll();
		// 规格/加料 ID 关系一次取全量，避免逐菜品 N+1
		$specRelMap  = $this->shopProductSpecMap($shop);
		$addonRelMap = $this->shopProductAddonMap($shop);

		$cats = [];
		$pyMap = [];
		foreach ($rows as $r) {
			$cats[$r['category']] = ($cats[$r['category']] ?? 0) + 1;
			$pyMap[$r['id']] = $this->pinyinInitials($r['name']);
		}

		$list = [];
		foreach ($rows as $r) {
			if ($cat !== '' && $r['category'] !== $cat) continue;
			if ($kw !== '') {
				$hit = (mb_stripos($r['name'], $kw) !== false) || (stripos($pyMap[$r['id']] ?? '', strtoupper($kw)) === 0);
				if (!$hit) continue;
			}
			$row = $this->goodsRowOf($r);
			// 规格/加料按 ID 关系下发（改名不断链）；前端勾选后整份回传
			$pid = (int)$r['id'];
			$row['specGroupIds']  = $specRelMap[$pid] ?? [];
			$row['addonGroupIds'] = array_map('intval', $addonRelMap[$pid] ?? []);
			$list[] = $row;
		}

		$tabs = [['name' => '全部', 'count' => count($rows)]];
		foreach ($cats as $name => $n) $tabs[] = ['name' => (string)$name, 'count' => (int)$n];

		$on = 0;
		foreach ($rows as $r) if (!(int)$r['soldout']) $on++;

		return $this->bossOk([
			'tabs'    => $tabs,
			'stats'   => ['total' => count($rows), 'onShelf' => $on],
			'list'    => $list,
		]);
	}


	/**
	 * 老板端：菜品图片上传（base64 dataURL）
	 * 路由：index.php?r=tblgoods/boss-goods-upload
	 */
	public function actionBossGoodsUpload()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		$body = $this->requestBody();
		$dataUrl = (string)($body['image'] ?? '');
		if (!preg_match('#^data:image/(png|jpe?g);base64,#', $dataUrl, $mm)) {
			return $this->bossFail('仅支持 png/jpg 图片');
		}
		$bin = base64_decode(substr($dataUrl, strlen($mm[0])), true);
		if ($bin === false || strlen($bin) > 3 * 1024 * 1024) {
			return $this->bossFail('图片无效或超过 3MB');
		}
		$info = @getimagesizefromstring($bin);
		if (!$info || empty($info['mime']) || !in_array($info['mime'], ['image/jpeg', 'image/png'], true)) {
			return $this->bossFail('图片内容不是有效的 JPG / PNG');
		}
		// 落到本店铺目录，和收银台上传保持同一套 uploads 结构，便于统一备份/清理
		$rel = 'uploads/goods/' . $this->currentShopCode() . '/' . date('Ym');
		$dir = \Yii::getAlias('@webroot') . '/' . $rel;
		if (!is_dir($dir) && !@mkdir($dir, 0777, true)) {
			return $this->bossFail('创建图片目录失败');
		}
		$ext = $mm[1] === 'png' ? 'png' : 'jpg';
		$file = 'g' . date('YmdHis') . '_' . substr(md5($bin), 0, 6) . '.' . $ext;
		if (@file_put_contents($dir . '/' . $file, $bin) === false) {
			return $this->bossFail('图片保存失败');
		}
		// 只回相对路径，由老板 H5 用 imgUrl() 拼自己的后端基址
		return $this->bossOk(['url' => $rel . '/' . $file, 'path' => $rel . '/' . $file]);
	}


	/**
	 * 老板端：菜品保存（新增/编辑）与删除
	 * 路由：index.php?r=tblgoods/boss-goods-save
	 */
	public function actionBossGoodsSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		if (!$this->canManageGoods($boss)) return $this->bossFail('仅老板、店长或管理员可管理菜品', 403);
		$db = \Yii::$app->db;
		$shop = $this->currentShopCode();
		$body = $this->requestBody();
		$action = (string)($body['action'] ?? 'save');

		if ($action === 'delete') {
			$id = (int)($body['id'] ?? 0);
			$g = $db->createCommand('SELECT name FROM tbl_products WHERE shop_code = :c AND id = :i',
				[':c' => $shop, ':i' => $id])->queryOne();
			if (!$g) return $this->bossFail('菜品不存在');
			$db->createCommand()->delete('tbl_products', ['id' => $id])->execute();
			// 规格/加料关系与 SKU 一并清理，避免留下孤儿数据
			$db->createCommand()->delete('tbl_product_spec_group', ['shop_code' => $shop, 'product_id' => $id])->execute();
			$db->createCommand()->delete('tbl_product_addon_group', ['shop_code' => $shop, 'product_id' => $id])->execute();
			$db->createCommand()->delete('tbl_product_sku', ['shop_code' => $shop, 'product_id' => $id])->execute();
			$this->writeOpLog($boss->employee_no, '删除菜品', (string)$g['name'], '', '', '老板助手', (string)$boss->name);
			return $this->bossOk([], '已删除');
		}

		if ($action === 'batch') {
			$ids = array_values(array_unique(array_filter(array_map('intval', (array)($body['ids'] ?? [])))));
			$op = (string)($body['op'] ?? '');
			// 未知操作必须拒绝：以前缺少白名单时，任何 op 都会落到下面的删除分支语义
			if (!in_array($op, ['on', 'off', 'delete'], true)) return $this->bossFail('未知的批量操作');
			if (!$ids) return $this->bossFail('请选择菜品');

			// 条件必须同时限制店铺与目标 ID，否则会作用于本店全部菜品
			$conds = ['and', ['shop_code' => $shop], ['in', 'id', $ids]];
			$relConds = ['and', ['shop_code' => $shop], ['in', 'product_id', $ids]];

			$affected = 0;
			$tx = $db->beginTransaction();
			try {
				if ($op === 'on') {
					$affected = $db->createCommand()->update('tbl_products',
						['soldout' => 0, 'soldout_at' => null], $conds)->execute();
				} elseif ($op === 'off') {
					$affected = $db->createCommand()->update('tbl_products',
						['soldout' => 1, 'soldout_at' => date('Y-m-d H:i:s')], $conds)->execute();
				} else {
					// 规格/加料关系与 SKU 必须同批清理，否则留下孤儿数据
					$db->createCommand()->delete('tbl_product_spec_group', $relConds)->execute();
					$db->createCommand()->delete('tbl_product_addon_group', $relConds)->execute();
					$db->createCommand()->delete('tbl_product_sku', $relConds)->execute();
					$affected = $db->createCommand()->delete('tbl_products', $conds)->execute();
				}
				$tx->commit();
			} catch (\Throwable $e) {
				$tx->rollBack();
				throw $e;
			}

			$this->writeOpLog($boss->employee_no, '批量' . ($op === 'on' ? '上架' : ($op === 'off' ? '下架' : '删除')),
				$affected . '个菜品', '', '', '老板助手', (string)$boss->name);
			return $this->bossOk(['affected' => $affected], '批量操作成功');
		}

		if ($action === 'toggle') {
			$id = (int)($body['id'] ?? 0);
			$on = (int)!empty($body['on']);
			$r = $db->createCommand('SELECT name FROM tbl_products WHERE shop_code = :c AND id = :i',
				[':c' => $shop, ':i' => $id])->queryOne();
			if (!$r) return $this->bossFail('菜品不存在');
			$db->createCommand()->update('tbl_products',
				['soldout' => $on ? 0 : 1, 'soldout_at' => $on ? null : date('Y-m-d H:i:s')],
				['id' => $id])->execute();
			return $this->bossOk(['soldout' => $on ? 0 : 1], $on ? '已上架' : '已下架（沽清）');
		}

		// save：新增 / 编辑
		$id = (int)($body['id'] ?? 0);
		$name = trim((string)($body['name'] ?? ''));
		$category = trim((string)($body['category'] ?? ''));
		$price = round((float)($body['price'] ?? 0), 2);
		if ($name === '' || $category === '' || $price <= 0) {
			return $this->bossFail('请填写菜品名称、分类与售价');
		}

		// B5-01：新建/编辑菜品只能选择「启用中」的分类。
		// 兼容老数据：分类表里完全没有该名称时，仅允许编辑原有菜品并保持原分类不变。
		$catRow = $db->createCommand(
			'SELECT id, status, deleted_at FROM tbl_product_categories WHERE shop_code = :c AND name = :n LIMIT 1',
			[':c' => $shop, ':n' => $category])->queryOne();
		if ($catRow) {
			if ((int)$catRow['status'] !== 1 || !empty($catRow['deleted_at'])) {
				return $this->bossFail('分类「' . $category . '」已停用或已删除，请选择启用中的分类');
			}
		} else {
			$legacyCat = '';
			if ($id > 0) {
				$legacyCat = (string)$db->createCommand(
					'SELECT category FROM tbl_products WHERE shop_code = :c AND id = :i',
					[':c' => $shop, ':i' => $id])->queryScalar();
			}
			if ($id === 0 || $legacyCat !== $category) {
				return $this->bossFail('分类「' . $category . '」不存在或已停用，请先在分类管理中添加或启用');
			}
		}
		// 规格 / 加料：新逻辑按「组 ID」整份提交；不传表示不动（兼容老客户端仍走 spec/addons 文本）
		$specGroupsIn  = array_key_exists('specGroups', $body)  ? (array)$body['specGroups']  : null;
		$addonGroupsIn = array_key_exists('addonGroups', $body) ? (array)$body['addonGroups'] : null;
		$priceMode     = ((string)($body['priceMode'] ?? '') === 'sku') ? 'sku' : 'unit';

		$data = [
			'name'         => $name,
			'category'     => $category,
			'price'        => $price,
			'orig_price'   => ($body['origPrice'] ?? null) !== null && ($body['origPrice'] ?? '') !== '' ? round((float)$body['origPrice'], 2) : null,
			'member_price' => ($body['memberPrice'] ?? null) !== null && ($body['memberPrice'] ?? '') !== '' ? round((float)$body['memberPrice'], 2) : null,
			'unit'         => trim((string)($body['unit'] ?? '份')) ?: '份',
			'tag'          => trim((string)($body['tag'] ?? '')),
			'spec'         => trim((string)($body['spec'] ?? '')),
			'addons'       => trim((string)($body['addons'] ?? '')),
			'description'  => trim((string)($body['description'] ?? '')),
			'image'        => $this->imagePath($body['image'] ?? ''),
			'use_stock'    => (int)!empty($body['useStock']),
			'stock_qty'    => round((float)($body['stockQty'] ?? 0), 2),
			'alert_qty'    => round((float)($body['alertQty'] ?? 0), 2),
			'soldout_auto' => (int)!empty($body['soldoutAuto']),
			'price_mode'   => $priceMode,
			'updated_at'   => date('Y-m-d H:i:s'),
		];
		if ($id > 0) {
			$old = $db->createCommand('SELECT id, name FROM tbl_products WHERE shop_code = :c AND id = :i',
				[':c' => $shop, ':i' => $id])->queryOne();
			if (!$old) return $this->bossFail('菜品不存在');
			$db->createCommand()->update('tbl_products', $data, ['id' => $id])->execute();
			$this->syncProductGroups($db, $shop, $id, $specGroupsIn, $addonGroupsIn);
			$this->writeOpLog($boss->employee_no, '编辑菜品', (string)$old['name'],
				$old['name'] . ' → ' . $name, '', '老板助手', (string)$boss->name);
			return $this->bossOk(['id' => $id], '菜品已保存');
		}
		$maxId = (int)$db->createCommand("SELECT IFNULL(MAX(CAST(SUBSTRING(code, 3) AS UNSIGNED)), 0) FROM tbl_products WHERE shop_code = :c",
			[':c' => $shop])->queryScalar();
		$data['shop_code'] = $shop;
		$data['code'] = 'D-' . sprintf('%04d', $maxId + 1);
		$data['created_at'] = date('Y-m-d H:i:s');
		$db->createCommand()->insert('tbl_products', $data)->execute();
		$newId = (int)$db->getLastInsertID();
		$this->syncProductGroups($db, $shop, $newId, $specGroupsIn, $addonGroupsIn);
		$this->writeOpLog($boss->employee_no, '新增菜品', $data['code'] . ' ' . $name,
			'¥' . $price, '', '老板助手', (string)$boss->name);
		return $this->bossOk(['id' => $newId, 'code' => $data['code']], '菜品已创建');
	}


	/**
	 * 按 ID 关系重算一批菜品的 spec 兼容文本（组名逗号分隔）。
	 * B5-02：规格管理页关联/解除菜品后，菜品编辑页与老接口读到的文本保持一致。
	 */
	private function refreshProductSpecText($db, $shop, array $productIds)
	{
		foreach (array_values(array_unique(array_map('intval', $productIds))) as $pid) {
			if ($pid <= 0) continue;
			// 只按 group_id 关联：两张表的 shop_code 排序规则不同，列与列比较会触发 1267
			$names = $db->createCommand(
				'SELECT g.name FROM tbl_product_spec_group r
				   JOIN tbl_goods_spec_group g ON g.id = r.group_id
				  WHERE r.shop_code = :c AND r.product_id = :p AND g.status = 1
				  ORDER BY r.sort, g.sort, g.id',
				[':c' => $shop, ':p' => $pid])->queryColumn();
			$db->createCommand()->update('tbl_products', ['spec' => implode(',', $names)],
				['id' => $pid, 'shop_code' => $shop])->execute();
		}
	}


	/**
	 * 同步「菜品-规格组 / 加料组」ID 关系，并把组名回写到 spec / addons 文本字段做兼容。
	 *
	 * @param array|null $specGroups  [['groupId'=>int,'inSku'=>0|1], ...]；null=本次不处理
	 * @param array|null $addonGroups [groupId, ...]；null=本次不处理
	 */
	private function syncProductGroups($db, $shop, $productId, $specGroups, $addonGroups)
	{
		if ($specGroups !== null) {
			$wanted = [];
			foreach ($specGroups as $sg) {
				if (is_array($sg)) {
					$gid = (int)($sg['groupId'] ?? $sg['id'] ?? 0);
					$inSku = !empty($sg['inSku']) ? 1 : 0;
				} else {
					$gid = (int)$sg;
					$inSku = 0;
				}
				if ($gid <= 0) continue;
				$wanted[$gid] = $inSku;
			}
			$db->createCommand()->delete('tbl_product_spec_group',
				['shop_code' => $shop, 'product_id' => $productId])->execute();
			$names = [];
			if ($wanted) {
				$ids = implode(',', array_map('intval', array_keys($wanted)));
				foreach ($db->createCommand(
					'SELECT id, name, type FROM tbl_goods_spec_group
					  WHERE shop_code = :c AND id IN (' . $ids . ') AND status = 1
					  ORDER BY sort, id',
					[':c' => $shop])->queryAll() as $g) {
					$gid = (int)$g['id'];
					// 多选组不能作为 SKU 维度：组合矩阵无法收敛
					$inSku = ($wanted[$gid] && (int)$g['type'] === 1) ? 1 : 0;
					$db->createCommand()->insert('tbl_product_spec_group', [
						'shop_code'  => $shop,
						'product_id' => $productId,
						'group_id'   => $gid,
						'in_sku'     => $inSku,
						'sort'       => count($names),
					])->execute();
					$names[] = (string)$g['name'];
				}
			}
			$db->createCommand()->update('tbl_products', ['spec' => implode(',', $names)],
				['id' => $productId, 'shop_code' => $shop])->execute();
		}

		if ($addonGroups !== null) {
			$aIds = [];
			foreach ($addonGroups as $ag) {
				$gid = (int)(is_array($ag) ? ($ag['groupId'] ?? $ag['id'] ?? 0) : $ag);
				if ($gid > 0) $aIds[] = $gid;
			}
			$db->createCommand()->delete('tbl_product_addon_group',
				['shop_code' => $shop, 'product_id' => $productId])->execute();
			$names = [];
			if ($aIds) {
				foreach ($db->createCommand(
					'SELECT id, name FROM tbl_addon_group
					  WHERE shop_code = :c AND id IN (' . implode(',', $aIds) . ') AND status = 1
					  ORDER BY sort, id',
					[':c' => $shop])->queryAll() as $g) {
					$db->createCommand()->insert('tbl_product_addon_group', [
						'shop_code'  => $shop,
						'product_id' => $productId,
						'group_id'   => (int)$g['id'],
						'sort'       => count($names),
					])->execute();
					$names[] = (string)$g['name'];
				}
			}
			$db->createCommand()->update('tbl_products', ['addons' => implode(',', $names)],
				['id' => $productId, 'shop_code' => $shop])->execute();
		}
	}


	/**
	 * 老板端：分类列表（含菜品计数 / 隐藏状态 / 回收站）
	 * 路由：index.php?r=tblgoods/boss-category-list
	 */
	public function actionBossCategoryList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		$db = \Yii::$app->db;
		$shop = $this->currentShopCode();

		$cats = $db->createCommand(
			'SELECT id, name, sort, status, deleted_at FROM tbl_product_categories
			  WHERE shop_code = :c AND deleted_at IS NULL ORDER BY sort, id',
			[':c' => $shop])->queryAll();
		$counts = [];
		foreach ($db->createCommand('SELECT category, COUNT(*) n FROM tbl_products WHERE shop_code = :c GROUP BY category',
			[':c' => $shop])->queryAll() as $r) $counts[$r['category']] = (int)$r['n'];
		$trashCount = (int)$db->createCommand(
			'SELECT COUNT(*) FROM tbl_product_categories WHERE shop_code = :c AND deleted_at IS NOT NULL',
			[':c' => $shop])->queryScalar();

		$list = [];
		foreach ($cats as $c) {
			$list[] = [
				'id'     => (int)$c['id'],
				'name'   => (string)$c['name'],
				'sort'   => (int)$c['sort'],
				'status' => (int)$c['status'],
				'goods'  => $counts[$c['name']] ?? 0,
			];
		}
		return $this->bossOk(['list' => $list, 'trashCount' => $trashCount]);
	}


	/**
	 * 老板端：分类保存（新增/改名/排序/隐藏/回收站恢复/彻底删除）
	 * 路由：index.php?r=tblgoods/boss-category-save
	 */
	public function actionBossCategorySave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		if (!$this->canManageGoods($boss)) return $this->bossFail('仅老板、店长或管理员可管理分类', 403);
		$db = \Yii::$app->db;
		$shop = $this->currentShopCode();
		$body = $this->requestBody();
		$action = (string)($body['action'] ?? 'save');

		if ($action === 'order') {
			$ids = array_map('intval', (array)($body['ids'] ?? []));
			$tx = $db->beginTransaction();
			try {
				foreach ($ids as $i => $cid) {
					$db->createCommand()->update('tbl_product_categories', ['sort' => $i + 1],
						['id' => $cid, 'shop_code' => $shop])->execute();
				}
				$tx->commit();
			} catch (\Throwable $e) {
				if ($tx->isActive) $tx->rollBack();
				return $this->bossFail('排序保存失败：' . $e->getMessage());
			}
			return $this->bossOk([], '排序已保存');
		}
		if ($action === 'trash') {
			// 移入回收站（30 天内可恢复）；有商品的分类必须先迁移商品，禁止直接删除
			$id = (int)($body['id'] ?? 0);
			$cat = $db->createCommand(
				'SELECT id, name, deleted_at FROM tbl_product_categories WHERE shop_code = :c AND id = :i LIMIT 1',
				[':c' => $shop, ':i' => $id])->queryOne();
			if (!$cat) return $this->bossFail('分类不存在');
			if (!empty($cat['deleted_at'])) return $this->bossFail('分类已在回收站中');
			$inUse = (int)$db->createCommand(
				'SELECT COUNT(*) FROM tbl_products WHERE shop_code = :c AND category = :n',
				[':c' => $shop, ':n' => (string)$cat['name']])->queryScalar();
			if ($inUse > 0) {
				return $this->bossFail('分类「' . $cat['name'] . '」下还有 ' . $inUse . ' 个菜品，请先把菜品迁移到其他分类后再删除');
			}
			$db->createCommand()->update('tbl_product_categories', ['deleted_at' => date('Y-m-d H:i:s')],
				['id' => $id, 'shop_code' => $shop])->execute();
			$this->writeOpLog($boss->employee_no, '删除分类', (string)$cat['name'], '移入回收站', '', '老板助手', (string)$boss->name);
			return $this->bossOk([], '已移入回收站');
		}
		if ($action === 'restore') {
			$id = (int)($body['id'] ?? 0);
			$cat = $db->createCommand(
				'SELECT id, name, deleted_at FROM tbl_product_categories WHERE shop_code = :c AND id = :i LIMIT 1',
				[':c' => $shop, ':i' => $id])->queryOne();
			if (!$cat) return $this->bossFail('分类不存在');
			if (empty($cat['deleted_at'])) return $this->bossOk([], '分类未删除，无需恢复');
			$dup = $db->createCommand(
				'SELECT id FROM tbl_product_categories
				  WHERE shop_code = :c AND name = :n AND deleted_at IS NULL AND id <> :i LIMIT 1',
				[':c' => $shop, ':n' => (string)$cat['name'], ':i' => $id])->queryScalar();
			if ($dup) return $this->bossFail('已存在同名分类「' . $cat['name'] . '」，请先改名后再恢复');
			$db->createCommand()->update('tbl_product_categories', ['deleted_at' => null],
				['id' => $id, 'shop_code' => $shop])->execute();
			return $this->bossOk([], '已恢复');
		}
		if ($action === 'purge') {
			// 彻底删除：只允许删回收站内、且没有商品引用的分类
			$id = (int)($body['id'] ?? 0);
			$cat = $db->createCommand(
				'SELECT id, name, deleted_at FROM tbl_product_categories WHERE shop_code = :c AND id = :i LIMIT 1',
				[':c' => $shop, ':i' => $id])->queryOne();
			if (!$cat) return $this->bossFail('分类不存在');
			if (empty($cat['deleted_at'])) return $this->bossFail('请先把分类移入回收站，再彻底删除');
			$inUse = (int)$db->createCommand(
				'SELECT COUNT(*) FROM tbl_products WHERE shop_code = :c AND category = :n',
				[':c' => $shop, ':n' => (string)$cat['name']])->queryScalar();
			if ($inUse > 0) {
				return $this->bossFail('分类「' . $cat['name'] . '」下还有 ' . $inUse . ' 个菜品，不能彻底删除');
			}
			$db->createCommand()->delete('tbl_product_categories', ['id' => $id, 'shop_code' => $shop])->execute();
			$this->writeOpLog($boss->employee_no, '彻底删除分类', (string)$cat['name'], '', '重要', '老板助手', (string)$boss->name);
			return $this->bossOk([], '已彻底删除');
		}
		if ($action === 'trash-list') {
			$rows = $db->createCommand(
				'SELECT id, name, deleted_at FROM tbl_product_categories
				  WHERE shop_code = :c AND deleted_at IS NOT NULL ORDER BY deleted_at DESC',
				[':c' => $shop])->queryAll();
			$list = [];
			foreach ($rows as $r) $list[] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'deletedAt' => (string)$r['deleted_at']];
			return $this->bossOk(['list' => $list]);
		}

		$id = (int)($body['id'] ?? 0);
		$name = trim((string)($body['name'] ?? ''));
		if ($name === '') return $this->bossFail('请填写分类名称');
		$dup = $db->createCommand('SELECT id FROM tbl_product_categories WHERE shop_code = :c AND name = :n AND deleted_at IS NULL AND id != :i',
			[':c' => $shop, ':n' => $name, ':i' => $id])->queryScalar();
		if ($dup) return $this->bossFail('分类「' . $name . '」已存在');

		if ($id > 0) {
			$oldName = $db->createCommand('SELECT name FROM tbl_product_categories WHERE shop_code = :c AND id = :i',
				[':c' => $shop, ':i' => $id])->queryScalar();
			if ($oldName === false || $oldName === null) return $this->bossFail('分类不存在');
			$oldName = (string)$oldName;
			$tx = $db->beginTransaction();
			try {
				$db->createCommand()->update('tbl_product_categories', ['name' => $name, 'sort' => (int)($body['sort'] ?? 0)],
					['id' => $id, 'shop_code' => $shop])->execute();
				if ($oldName !== $name) {
					// 分类改名后同步商品上的分类文本（收银端/顾客端下次刷新读到同一份分类）
					$db->createCommand('UPDATE tbl_products SET category = :n WHERE shop_code = :c AND category = :o',
						[':n' => $name, ':c' => $shop, ':o' => $oldName])->execute();
				}
				$tx->commit();
			} catch (\Throwable $e) {
				if ($tx->isActive) $tx->rollBack();
				return $this->bossFail('保存失败：' . $e->getMessage());
			}
			$this->writeOpLog($boss->employee_no, '编辑分类', $oldName,
				$oldName . ' → ' . $name, '', '老板助手', (string)$boss->name);
			return $this->bossOk(['id' => $id], '分类已保存');
		}
		$maxSort = (int)$db->createCommand('SELECT IFNULL(MAX(sort), 0) FROM tbl_product_categories WHERE shop_code = :c AND deleted_at IS NULL',
			[':c' => $shop])->queryScalar();
		$db->createCommand()->insert('tbl_product_categories', [
			'shop_code' => $shop, 'name' => $name, 'sort' => $maxSort + 1,
			'status' => (int)($body['status'] ?? 1), 'created_at' => date('Y-m-d H:i:s'),
		])->execute();
		$newId = (int)$db->getLastInsertID();
		$this->writeOpLog($boss->employee_no, '新增分类', $name, '', '', '老板助手', (string)$boss->name);
		return $this->bossOk(['id' => $newId], '分类已创建');
	}


	/**
	 * 老板端：分类显隐切换
	 * 路由：index.php?r=tblgoods/boss-category-toggle
	 */
	public function actionBossCategoryToggle()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		if (!$this->canManageGoods($boss)) return $this->bossFail('仅老板、店长或管理员可管理分类', 403);
		$db = \Yii::$app->db;
		$body = $this->requestBody();
		$id = (int)($body['id'] ?? 0);
		$on = (int)!empty($body['on']);
		$shop = $this->currentShopCode();
		$cat = $db->createCommand(
			'SELECT id, name FROM tbl_product_categories WHERE shop_code = :c AND id = :i AND deleted_at IS NULL LIMIT 1',
			[':c' => $shop, ':i' => $id])->queryOne();
		if (!$cat) return $this->bossFail('分类不存在');
		$db->createCommand()->update('tbl_product_categories', ['status' => $on],
			['id' => $id, 'shop_code' => $shop])->execute();
		$this->writeOpLog($boss->employee_no, $on ? '启用分类' : '隐藏分类', (string)$cat['name'],
			'', '', '老板助手', (string)$boss->name);
		return $this->bossOk([], $on ? '已上架' : '已隐藏');
	}


	/**
	 * 老板端：规格组列表（含关联菜品数）
	 * 路由：index.php?r=tblgoods/boss-spec-list
	 */
	public function actionBossSpecList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		$db = \Yii::$app->db;
		$shop = $this->currentShopCode();

		$groups = $db->createCommand(
			'SELECT id, name, type, required, sort, in_sku, min_sel, max_sel FROM tbl_goods_spec_group
			  WHERE shop_code = :c AND status = 1 ORDER BY sort, id',
			[':c' => $shop])->queryAll();

		// 菜品池（关联菜品弹窗数据源）与「组→菜品」关系一次性取全量，避免逐组 N+1
		$products = [];
		foreach ($db->createCommand(
			'SELECT id, name, category, soldout FROM tbl_products WHERE shop_code = :c ORDER BY category, id',
			[':c' => $shop])->queryAll() as $p) {
			$products[] = [
				'id'       => (int)$p['id'],
				'name'     => (string)$p['name'],
				'category' => (string)$p['category'],
				'soldout'  => (int)$p['soldout'] === 1,
			];
		}
		$relByGroup = [];
		foreach ($db->createCommand(
			'SELECT product_id, group_id, in_sku FROM tbl_product_spec_group WHERE shop_code = :c ORDER BY product_id',
			[':c' => $shop])->queryAll() as $r) {
			$relByGroup[(int)$r['group_id']][] = [
				'productId' => (int)$r['product_id'],
				'inSku'     => (int)($r['in_sku'] ?? 0) === 1,
			];
		}

		$list = [];
		foreach ($groups as $g) {
			$items = $db->createCommand(
				'SELECT id, name, price_diff, image, is_default FROM tbl_goods_spec_item WHERE group_id = :g AND status = 1 ORDER BY sort, id',
				[':g' => (int)$g['id']])->queryAll();
			$relations = $relByGroup[(int)$g['id']] ?? [];
			$relatedIds = array_column($relations, 'productId');
			// 关联菜品数：优先按 ID 关系；未回填关系的老菜品仍按 spec 组名文本兜底
			$legacyIds = [];
			foreach ($db->createCommand(
				'SELECT id FROM tbl_products WHERE shop_code = :c AND spec LIKE :kw',
				[':c' => $shop, ':kw' => '%' . $g['name'] . '%'])->queryColumn() as $pid) {
				$legacyIds[] = (int)$pid;
			}
			$allRelated = array_values(array_unique(array_merge($relatedIds, $legacyIds)));
			$itemsOut = [];
			foreach ($items as $it) {
				$itemsOut[] = [
					'id'        => (int)$it['id'],
					'name'      => (string)$it['name'],
					'priceDiff' => (float)$it['price_diff'],
					'image'     => $this->imagePath($it['image'] ?? ''),
					'isDefault' => (int)($it['is_default'] ?? 0) === 1,
				];
			}
			$list[] = [
				'id'         => (int)$g['id'],
				'name'       => (string)$g['name'],
				'required'   => (int)$g['required'],
				'multi'      => (int)$g['type'] === 2,
				'inSku'      => (int)($g['in_sku'] ?? 0) === 1,
				'minSel'     => (int)($g['min_sel'] ?? 0),
				'maxSel'     => (int)($g['max_sel'] ?? 0),
				'relate'     => count($allRelated),
				'productIds' => $allRelated,
				'relations'  => $relations,
				'items'      => $itemsOut,
			];
		}
		return $this->bossOk(['list' => $list, 'products' => $products]);
	}


	/**
	 * 老板端：规格组保存（新增/编辑/删除）
	 * 路由：index.php?r=tblgoods/boss-spec-save
	 */
	public function actionBossSpecSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		if (!$this->canManageGoods($boss)) return $this->bossFail('仅老板、店长或管理员可管理规格', 403);
		$db = \Yii::$app->db;
		$shop = $this->currentShopCode();
		$body = $this->requestBody();
		$action = (string)($body['action'] ?? 'save');

		if ($action === 'delete') {
			$id = (int)($body['id'] ?? 0);
			$group = $db->createCommand(
				'SELECT id, name FROM tbl_goods_spec_group WHERE id = :i AND shop_code = :c AND status = 1 LIMIT 1',
				[':i' => $id, ':c' => $shop])->queryOne();
			if (!$group) return $this->bossFail('规格组不存在');

			// B5-02：仍被菜品引用的规格组必须拒绝删除，并列出引用菜品
			$refs = $db->createCommand(
				'SELECT DISTINCT p.id, p.name FROM tbl_product_spec_group r
				   JOIN tbl_products p ON p.id = r.product_id AND p.shop_code = r.shop_code
				  WHERE r.shop_code = :c AND r.group_id = :g
				  ORDER BY p.id',
				[':c' => $shop, ':g' => $id])->queryAll();
			if (!$refs) {
				// 老数据：没有关系表记录时按 spec 文本兜底
				$refs = $db->createCommand(
					'SELECT id, name FROM tbl_products WHERE shop_code = :c AND spec LIKE :kw ORDER BY id',
					[':c' => $shop, ':kw' => '%' . $group['name'] . '%'])->queryAll();
			}
			if ($refs) {
				$names = [];
				foreach (array_slice($refs, 0, 10) as $r) $names[] = (string)$r['name'];
				$more = count($refs) > 10 ? ' 等 ' . count($refs) . ' 个菜品' : '';
				return $this->bossFail(
					'规格组「' . $group['name'] . '」仍被 ' . count($refs) . ' 个菜品引用：'
					. implode('、', $names) . $more . '。请先在「关联菜品」中解除引用后再删除',
					400,
					['products' => array_map(static function ($r) {
						return ['id' => (int)$r['id'], 'name' => (string)$r['name']];
					}, $refs)]
				);
			}

			$tx = $db->beginTransaction();
			try {
				$db->createCommand()->update('tbl_goods_spec_group', ['status' => 0, 'updated_at' => date('Y-m-d H:i:s')],
					['id' => $id, 'shop_code' => $shop])->execute();
				$db->createCommand()->update('tbl_goods_spec_item', ['status' => 0],
					['group_id' => $id])->execute();
				$db->createCommand()->delete('tbl_product_spec_group',
					['shop_code' => $shop, 'group_id' => $id])->execute();
				$tx->commit();
			} catch (\Throwable $e) {
				if ($tx->isActive) $tx->rollBack();
				return $this->bossFail('删除失败：' . $e->getMessage());
			}
			$this->writeOpLog($boss->employee_no, '删除规格组', (string)$group['name'], '', '重要', '老板助手', (string)$boss->name);
			return $this->bossOk([], '规格组已删除');
		}

		if ($action === 'relate') {
			// B5-02：从规格管理页关联/解除菜品，写入与菜品编辑页同一张关系表
			$id = (int)($body['id'] ?? 0);
			$group = $db->createCommand(
				'SELECT id, name, type, in_sku FROM tbl_goods_spec_group
				  WHERE id = :i AND shop_code = :c AND status = 1 LIMIT 1',
				[':i' => $id, ':c' => $shop])->queryOne();
			if (!$group) return $this->bossFail('规格组不存在');

			$productIds = [];
			foreach ((array)($body['productIds'] ?? []) as $pid) {
				$pid = (int)$pid;
				if ($pid > 0) $productIds[$pid] = $pid;
			}
			$productIds = array_values($productIds);

			if ($productIds) {
				$ph = [];
				$params = [':c' => $shop];
				foreach ($productIds as $i => $pid) {
					$ph[] = ':p' . $i;
					$params[':p' . $i] = $pid;
				}
				$valid = $db->createCommand(
					'SELECT id FROM tbl_products WHERE shop_code = :c AND id IN (' . implode(',', $ph) . ')',
					$params)->queryColumn();
				if (count($valid) !== count($productIds)) {
					return $this->bossFail('存在本店不存在的菜品，请重新选择');
				}
			}

			// 记录变化前后涉及的菜品，统一刷新 spec 兼容文本；
			// 已存在的关联保留该菜品原有的 in_sku 设置，新增关联才用规格组默认值。
			$beforeRows = $db->createCommand(
				'SELECT product_id, in_sku FROM tbl_product_spec_group WHERE shop_code = :c AND group_id = :g',
				[':c' => $shop, ':g' => $id])->queryAll();
			$beforeIds = [];
			$beforeInSku = [];
			foreach ($beforeRows as $r) {
				$pid = (int)$r['product_id'];
				$beforeIds[] = $pid;
				$beforeInSku[$pid] = (int)$r['in_sku'];
			}
			$affected = array_values(array_unique(array_merge($beforeIds, $productIds)));

			$defaultInSku = ((int)$group['in_sku'] === 1 && (int)$group['type'] === 1) ? 1 : 0;
			$tx = $db->beginTransaction();
			try {
				$db->createCommand()->delete('tbl_product_spec_group',
					['shop_code' => $shop, 'group_id' => $id])->execute();
				$sort = 0;
				foreach ($productIds as $pid) {
					$db->createCommand()->insert('tbl_product_spec_group', [
						'shop_code'  => $shop,
						'product_id' => $pid,
						'group_id'   => $id,
						'in_sku'     => array_key_exists($pid, $beforeInSku) ? $beforeInSku[$pid] : $defaultInSku,
						'sort'       => $sort++,
					])->execute();
				}
				$this->refreshProductSpecText($db, $shop, $affected);
				$tx->commit();
			} catch (\Throwable $e) {
				if ($tx->isActive) $tx->rollBack();
				return $this->bossFail('关联失败：' . $e->getMessage());
			}
			$this->writeOpLog($boss->employee_no, '规格关联菜品', (string)$group['name'],
				'关联 ' . count($productIds) . ' 个菜品', '', '老板助手', (string)$boss->name);
			return $this->bossOk(['id' => $id, 'count' => count($productIds)], '关联已保存');
		}

		$id = (int)($body['id'] ?? 0);
		$name = trim((string)($body['name'] ?? ''));
		$required = (int)!empty($body['required']);
		$multi = (int)!empty($body['multi']);
		// 参与 SKU 的组必须是单选组：多选组无法收敛成有限的组合矩阵
		$inSku = (!$multi && !empty($body['inSku'])) ? 1 : 0;
		$minSel = max(0, (int)($body['minSel'] ?? 0));
		$maxSel = max(0, (int)($body['maxSel'] ?? 0));
		if ($maxSel > 0 && $minSel > $maxSel) return $this->bossFail('最少选择数不能大于最多选择数');
		if ($name === '') return $this->bossFail('请填写规格组名称');
		$itemsIn = (array)($body['items'] ?? []);
		if ($id === 0 && !$itemsIn) return $this->bossFail('请至少添加一个规格项');

		$now = date('Y-m-d H:i:s');
		$isNew = $id === 0;
		$tx = $db->beginTransaction();
		try {
			if (!$isNew) {
				$db->createCommand()->update('tbl_goods_spec_group',
					['name' => $name, 'required' => $required, 'type' => $multi ? 2 : 1,
					 'in_sku' => $inSku, 'min_sel' => $minSel, 'max_sel' => $maxSel, 'updated_at' => $now],
					['id' => $id, 'shop_code' => $shop])->execute();
			} else {
				$maxSort = (int)$db->createCommand('SELECT IFNULL(MAX(sort), 0) FROM tbl_goods_spec_group WHERE shop_code = :c',
					[':c' => $shop])->queryScalar();
				$db->createCommand()->insert('tbl_goods_spec_group', [
					'store_id' => 0, 'shop_code' => $shop, 'name' => $name,
					'type' => $multi ? 2 : 1, 'required' => $required,
					'in_sku' => $inSku, 'min_sel' => $minSel, 'max_sel' => $maxSel,
					'sort' => $maxSort + 1, 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
				])->execute();
				$id = (int)$db->getLastInsertID();
			}
			// 规格项：带 id 的走更新、不带 id 的新建，保证 SKU 组合键与历史订单引用的规格项 ID 稳定
			$keepIds = [];
			$sort = 0;
			foreach ($itemsIn as $it) {
				$iname = trim((string)($it['name'] ?? ''));
				if ($iname === '') continue;
				$cols = [
					'name'       => $iname,
					'price_diff' => round((float)($it['priceDiff'] ?? 0), 2),
					'image'      => $this->imagePath($it['image'] ?? ''),
					'is_default' => (int)!empty($it['isDefault']),
					'sort'       => $sort++,
					'status'     => 1,
					'updated_at' => $now,
				];
				$iid = (int)($it['id'] ?? 0);
				$hit = 0;
				if ($iid > 0) {
					$hit = (int)$db->createCommand(
						'SELECT id FROM tbl_goods_spec_item WHERE id = :i AND group_id = :g',
						[':i' => $iid, ':g' => $id])->queryScalar();
				}
				if ($hit > 0) {
					$db->createCommand()->update('tbl_goods_spec_item', $cols, ['id' => $hit])->execute();
					$keepIds[] = $hit;
				} else {
					$cols['group_id']   = $id;
					$cols['created_at'] = $now;
					$db->createCommand()->insert('tbl_goods_spec_item', $cols)->execute();
					$keepIds[] = (int)$db->getLastInsertID();
				}
			}
			// 未保留的项软删除（status=0），不物理删除，避免 SKU 组合与历史订单引用悬空
			$cond = ['group_id' => $id];
			if ($keepIds) $cond = ['and', $cond, ['not in', 'id', $keepIds]];
			$db->createCommand()->update('tbl_goods_spec_item',
				['status' => 0, 'updated_at' => $now], $cond)->execute();
			$tx->commit();
		} catch (\Throwable $e) {
			if ($tx->isActive) $tx->rollBack();
			return $this->bossFail('保存失败：' . $e->getMessage());
		}
		$this->writeOpLog($boss->employee_no, $isNew ? '新增规格组' : '编辑规格组', $name,
			count($itemsIn) . ' 个规格项', '', '老板助手', (string)$boss->name);
		return $this->bossOk(['id' => $id], '规格组已保存');
	}


	/**
	 * 老板端：结账方式列表
	 * 路由：index.php?r=tblgoods/boss-pay-list
	 */
	public function actionBossPayList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		$this->ensurePaymentMethods($this->currentShopCode());
		$list = [];
		foreach (\Yii::$app->db->createCommand(
			'SELECT id, name, display_name, type, remark, enabled, sort_order, count_in_cash
			   FROM tbl_payment_methods ORDER BY sort_order, id')->queryAll() as $r) {
			$list[] = [
				'id'          => (int)$r['id'],
				'name'        => (string)$r['name'],
				'displayName' => (string)($r['display_name'] ?? ''),
				'type'        => (string)$r['type'],
				'desc'        => $this->payMethodDesc($r),
				'enabled'     => (bool)$r['enabled'],
				'countInCash' => (bool)$r['count_in_cash'],
			];
		}
		return $this->bossOk(['list' => $list]);
	}


	/**
	 * 老板端：结账方式保存（启用开关 + 显示顺序 + 自定义显示名）
	 * 路由：index.php?r=tblgoods/boss-pay-save
	 */
	public function actionBossPaySave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		$db = \Yii::$app->db;
		$body = $this->requestBody();
		$items = (array)($body['items'] ?? []);
		if (!$items) return $this->bossFail('没有需要保存的内容');

		$now = date('Y-m-d H:i:s');
		$enabledCount = 0;
		foreach ($items as $it) {
			$id = (int)($it['id'] ?? 0);
			if ($id <= 0) continue;
			$upd = ['sort_order' => (int)($it['sort'] ?? 0)];
			if (array_key_exists('enabled', $it)) $upd['enabled'] = (int)!empty($it['enabled']);
			if (array_key_exists('displayName', $it)) {
				$dn = trim((string)($it['displayName'] ?? ''));
				$upd['display_name'] = $dn !== '' ? $dn : null;
			}
			$db->createCommand()->update('tbl_payment_methods', $upd, ['id' => $id])->execute();
			if (!empty($it['enabled'])) $enabledCount++;
		}
		$this->writeOpLog($boss->employee_no, '结账方式设置', "启用 {$enabledCount} 种",
			'保存启用/顺序/显示名', '', '老板助手', (string)$boss->name);
		return $this->bossOk(['saved' => true, 'enabled' => $enabledCount], '结账方式已保存');
	}


	/**
	 * 老板端：加料组列表（含关联菜品数）
	 * 路由：index.php?r=tblgoods/boss-addon-list
	 */
	public function actionBossAddonList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		$db = \Yii::$app->db;
		$shop = $this->currentShopCode();

		$groups = $db->createCommand(
			'SELECT id, name, multi, required, sort, min_sel, max_sel FROM tbl_addon_group
			  WHERE shop_code = :c AND status = 1 ORDER BY sort, id',
			[':c' => $shop])->queryAll();
		$list = [];
		foreach ($groups as $g) {
			$items = $db->createCommand(
				'SELECT id, name, price FROM tbl_addon_item WHERE group_id = :g AND status = 1 ORDER BY sort, id',
				[':g' => (int)$g['id']])->queryAll();
			// 关联菜品数：优先按 ID 关系，未回填关系的老菜品仍按 addons 组名文本兜底
			$relate = (int)$db->createCommand(
				'SELECT COUNT(DISTINCT p.id) FROM tbl_products p
				   LEFT JOIN tbl_product_addon_group r
				          ON r.product_id = p.id AND r.group_id = :g AND r.shop_code = p.shop_code
				  WHERE p.shop_code = :c AND p.soldout = 0
				    AND (r.id IS NOT NULL
				         OR p.addons = :a OR p.addons LIKE :l OR p.addons LIKE :r OR p.addons LIKE :b)',
				[':c' => $shop, ':g' => (int)$g['id'], ':a' => $g['name'],
				 ':l' => $g['name'] . ',%', ':r' => '%,' . $g['name'], ':b' => '%,' . $g['name'] . ',%'])->queryScalar();
			$itemsOut = [];
			foreach ($items as $it) {
				$itemsOut[] = ['id' => (int)$it['id'], 'name' => (string)$it['name'], 'price' => (float)$it['price']];
			}
			$list[] = [
				'id'       => (int)$g['id'],
				'name'     => (string)$g['name'],
				'required' => (int)$g['required'],
				'multi'    => (int)$g['multi'] === 1,
				'minSel'   => (int)($g['min_sel'] ?? 0),
				'maxSel'   => (int)($g['max_sel'] ?? 0),
				'relate'   => $relate,
				'items'    => $itemsOut,
			];
		}
		return $this->bossOk(['list' => $list]);
	}


	/**
	 * 老板端：加料组保存（新增/编辑/删除，重建加料项）
	 * 路由：index.php?r=tblgoods/boss-addon-save
	 */
	public function actionBossAddonSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		$db = \Yii::$app->db;
		$shop = $this->currentShopCode();
		$body = $this->requestBody();
		$action = (string)($body['action'] ?? 'save');

		if ($action === 'delete') {
			$id = (int)($body['id'] ?? 0);
			$name = (string)$db->createCommand('SELECT name FROM tbl_addon_group WHERE shop_code = :c AND id = :i',
				[':c' => $shop, ':i' => $id])->queryScalar();
			$db->createCommand()->update('tbl_addon_group', ['status' => 0], ['id' => $id, 'shop_code' => $shop])->execute();
			$this->writeOpLog($boss->employee_no, '删除加料组', $name, '', '', '老板助手', (string)$boss->name);
			return $this->bossOk([], '加料组已删除');
		}

		$id = (int)($body['id'] ?? 0);
		$name = trim((string)($body['name'] ?? ''));
		$multi = (int)!empty($body['multi']);
		$required = (int)!empty($body['required']);
		$minSel = max(0, (int)($body['minSel'] ?? 0));
		$maxSel = max(0, (int)($body['maxSel'] ?? 0));
		if ($maxSel > 0 && $minSel > $maxSel) return $this->bossFail('最少选择数不能大于最多选择数');
		if ($name === '') return $this->bossFail('请填写加料组名称');
		$itemsIn = (array)($body['items'] ?? []);
		if ($id === 0 && !$itemsIn) return $this->bossFail('请至少添加一个加料项');

		$now = date('Y-m-d H:i:s');
		if ($id > 0) {
			$db->createCommand()->update('tbl_addon_group',
				['name' => $name, 'multi' => $multi, 'required' => $required,
				 'min_sel' => $minSel, 'max_sel' => $maxSel, 'updated_at' => $now],
				['id' => $id, 'shop_code' => $shop])->execute();
		} else {
			$maxSort = (int)$db->createCommand('SELECT IFNULL(MAX(sort), 0) FROM tbl_addon_group WHERE shop_code = :c',
				[':c' => $shop])->queryScalar();
			$db->createCommand()->insert('tbl_addon_group', [
				'shop_code' => $shop, 'name' => $name, 'multi' => $multi, 'required' => $required,
				'min_sel' => $minSel, 'max_sel' => $maxSel,
				'sort' => $maxSort + 1, 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
			])->execute();
			$id = (int)$db->getLastInsertID();
		}
		// 加料项同样按 id 复用，保证历史订单里的加料项 ID 引用稳定
		$keepIds = [];
		$sort = 0;
		foreach ($itemsIn as $it) {
			$iname = trim((string)($it['name'] ?? ''));
			if ($iname === '') continue;
			$cols = [
				'name'       => $iname,
				'price'      => round((float)($it['price'] ?? 0), 2),
				'sort'       => $sort++,
				'status'     => 1,
				'updated_at' => $now,
			];
			$iid = (int)($it['id'] ?? 0);
			$hit = 0;
			if ($iid > 0) {
				$hit = (int)$db->createCommand(
					'SELECT id FROM tbl_addon_item WHERE id = :i AND group_id = :g',
					[':i' => $iid, ':g' => $id])->queryScalar();
			}
			if ($hit > 0) {
				$db->createCommand()->update('tbl_addon_item', $cols, ['id' => $hit])->execute();
				$keepIds[] = $hit;
			} else {
				$cols['group_id']   = $id;
				$cols['created_at'] = $now;
				$db->createCommand()->insert('tbl_addon_item', $cols)->execute();
				$keepIds[] = (int)$db->getLastInsertID();
			}
		}
		$cond = ['group_id' => $id];
		if ($keepIds) $cond = ['and', $cond, ['not in', 'id', $keepIds]];
		$db->createCommand()->update('tbl_addon_item',
			['status' => 0, 'updated_at' => $now], $cond)->execute();
		$this->writeOpLog($boss->employee_no, '保存加料组', $name, count($itemsIn) . ' 个加料项', '', '老板助手', (string)$boss->name);
		return $this->bossOk(['id' => $id], '加料组已保存');
	}


	/** SKU 组合数上限：超出则拒绝生成，避免多维笛卡尔积炸出行数（如 5 组 ×10 项 = 10 万） */
	private function skuComboLimit()
	{
		return 200;
	}


	/**
	 * 老板端：菜品 SKU 列表（定价模式 + 参与 SKU 的规格组 + 组合清单）
	 * 路由：index.php?r=tblgoods/boss-sku-list
	 * 入参：{ productId }
	 */
	public function actionBossSkuList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		$db = \Yii::$app->db;
		$shop = $this->currentShopCode();
		$body = $this->requestBody();
		$productId = (int)($body['productId'] ?? 0);
		if ($productId <= 0) return $this->bossFail('缺少菜品 ID');

		$p = $db->createCommand(
			'SELECT id, name, price, price_mode FROM tbl_products WHERE id = :i AND shop_code = :c',
			[':i' => $productId, ':c' => $shop])->queryOne();
		if (!$p) return $this->bossFail('菜品不存在');

		$rels = $db->createCommand(
			'SELECT r.group_id, r.in_sku, g.name, g.type, g.required, g.min_sel, g.max_sel
			   FROM tbl_product_spec_group r
			   JOIN tbl_goods_spec_group g ON g.id = r.group_id AND g.status = 1
			  WHERE r.shop_code = :c AND r.product_id = :p ORDER BY r.sort, r.id',
			[':c' => $shop, ':p' => $productId])->queryAll();

		$groups = [];
		$comboSize = 1;
		foreach ($rels as $r) {
			$items = $db->createCommand(
				'SELECT id, name, price_diff, image, is_default FROM tbl_goods_spec_item
				  WHERE group_id = :g AND status = 1 ORDER BY sort, id',
				[':g' => (int)$r['group_id']])->queryAll();
			$itemsOut = [];
			foreach ($items as $it) {
				$itemsOut[] = [
					'id'        => (int)$it['id'],
					'name'      => (string)$it['name'],
					'priceDiff' => round((float)$it['price_diff'], 2),
					'image'     => $this->imagePath($it['image'] ?? ''),
					'isDefault' => (int)($it['is_default'] ?? 0) === 1,
				];
			}
			// 多选组（可同时勾多项）不能作为 SKU 维度，否则组合不可控
			$inSku = (int)$r['in_sku'] === 1 && (int)$r['type'] === 1;
			$groups[] = [
				'id'       => (int)$r['group_id'],
				'name'     => (string)$r['name'],
				'multi'    => (int)$r['type'] === 2,
				'required' => (int)$r['required'] === 1,
				'minSel'   => (int)($r['min_sel'] ?? 0),
				'maxSel'   => (int)($r['max_sel'] ?? 0),
				'inSku'    => $inSku,
				'items'    => $itemsOut,
			];
			if ($inSku) $comboSize *= max(1, count($itemsOut));
		}

		$nameOfItem = [];
		foreach ($groups as $g) {
			foreach ($g['items'] as $it) $nameOfItem[(int)$it['id']] = (string)$it['name'];
		}
		$skus = $db->createCommand(
			'SELECT id, combo_key, spec_item_ids, sku_name, sku_code, barcode, price,
			        member_price, stock_qty, use_stock, status, sort
			   FROM tbl_product_sku WHERE shop_code = :c AND product_id = :p ORDER BY sort, id',
			[':c' => $shop, ':p' => $productId])->queryAll();
		$skuOut = [];
		foreach ($skus as $s) {
			$ids = array_values(array_filter(array_map('intval', explode(',', (string)$s['spec_item_ids']))));
			$names = [];
			foreach ($ids as $iid) {
				if (isset($nameOfItem[$iid])) $names[] = $nameOfItem[$iid];
			}
			$skuOut[] = [
				'id'          => (int)$s['id'],
				'comboKey'    => (string)$s['combo_key'],
				'specItemIds' => $ids,
				'name'        => (string)$s['sku_name'],
				'specNames'   => $names,
				'skuCode'     => (string)$s['sku_code'],
				'barcode'     => (string)$s['barcode'],
				'price'       => round((float)$s['price'], 2),
				'memberPrice' => $s['member_price'] !== null ? round((float)$s['member_price'], 2) : null,
				'stockQty'    => round((float)$s['stock_qty'], 2),
				'useStock'    => (int)$s['use_stock'] === 1,
				'status'      => (int)$s['status'],
			];
		}

		return $this->bossOk([
			'productId'   => $productId,
			'productName' => (string)$p['name'],
			'priceMode'   => ((string)($p['price_mode'] ?? 'unit') === 'sku') ? 'sku' : 'unit',
			'basePrice'   => round((float)$p['price'], 2),
			'specGroups'  => $groups,
			'comboSize'   => $comboSize,
			'comboLimit'  => $this->skuComboLimit(),
			'skus'        => $skuOut,
		]);
	}


	/**
	 * 老板端：按「参与 SKU 的单选规格组」生成组合矩阵
	 * 路由：index.php?r=tblgoods/boss-sku-generate
	 * 入参：{ productId }
	 * 说明：已存在的组合不会被覆盖（价格/库存保持原值）；默认价 = 菜品价 + 规格项加价之和
	 */
	public function actionBossSkuGenerate()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		$db = \Yii::$app->db;
		$shop = $this->currentShopCode();
		$body = $this->requestBody();
		$productId = (int)($body['productId'] ?? 0);
		if ($productId <= 0) return $this->bossFail('缺少菜品 ID');

		$p = $db->createCommand(
			'SELECT id, name, price FROM tbl_products WHERE id = :i AND shop_code = :c',
			[':i' => $productId, ':c' => $shop])->queryOne();
		if (!$p) return $this->bossFail('菜品不存在');

		$dims = [];
		foreach ($db->createCommand(
			'SELECT r.group_id, g.name FROM tbl_product_spec_group r
			   JOIN tbl_goods_spec_group g ON g.id = r.group_id AND g.status = 1
			  WHERE r.shop_code = :c AND r.product_id = :p AND r.in_sku = 1 AND g.type = 1
			  ORDER BY r.sort, r.id',
			[':c' => $shop, ':p' => $productId])->queryAll() as $r) {
			$items = $db->createCommand(
				'SELECT id, name, price_diff FROM tbl_goods_spec_item
				  WHERE group_id = :g AND status = 1 ORDER BY sort, id',
				[':g' => (int)$r['group_id']])->queryAll();
			if (!$items) continue;
			$dims[] = ['groupId' => (int)$r['group_id'], 'items' => $items];
		}
		if (!$dims) {
			return $this->bossFail('请先在商品编辑里勾选至少一个「参与 SKU」的单选规格组');
		}

		$total = 1;
		foreach ($dims as $d) $total *= count($d['items']);
		$limit = $this->skuComboLimit();
		if ($total > $limit) {
			return $this->bossFail('组合数 ' . $total . ' 超过上限 ' . $limit
				. '，请减少参与 SKU 的规格组或规格项');
		}

		$existKeys = [];
		foreach ($db->createCommand(
			'SELECT combo_key FROM tbl_product_sku WHERE shop_code = :c AND product_id = :p',
			[':c' => $shop, ':p' => $productId])->queryColumn() as $k) {
			$existKeys[(string)$k] = true;
		}

		$combos = [[]];
		foreach ($dims as $d) {
			$next = [];
			foreach ($combos as $c) {
				foreach ($d['items'] as $it) {
					$next[] = array_merge($c, [$it]);
				}
			}
			$combos = $next;
		}

		$now = date('Y-m-d H:i:s');
		$base = (float)$p['price'];
		$generated = 0;
		foreach ($combos as $c) {
			$ids = array_map(function ($it) { return (int)$it['id']; }, $c);
			sort($ids, SORT_NUMERIC);
			$key = implode('-', $ids);
			if (isset($existKeys[$key])) continue;
			$diff = 0.0;
			$names = [];
			foreach ($c as $it) {
				$diff += (float)$it['price_diff'];
				$names[] = (string)$it['name'];
			}
			$db->createCommand()->insert('tbl_product_sku', [
				'shop_code'     => $shop,
				'product_id'    => $productId,
				'combo_key'     => $key,
				'spec_item_ids' => implode(',', $ids),
				'sku_name'      => implode('/', $names),
				'sku_code'      => '',
				'barcode'       => '',
				'price'         => round($base + $diff, 2),
				'member_price'  => null,
				'stock_qty'     => 0,
				'use_stock'     => 0,
				'status'        => 1,
				'sort'          => 0,
				'created_at'    => $now,
				'updated_at'    => $now,
			])->execute();
			$existKeys[$key] = true;
			$generated++;
		}

		$this->writeOpLog($boss->employee_no, '生成SKU组合', (string)$p['name'],
			'新增 ' . $generated . ' 个组合，共 ' . $total, '', '老板助手', (string)$boss->name);
		return $this->bossOk(['generated' => $generated, 'total' => $total],
			$generated > 0 ? ('已生成 ' . $generated . ' 个组合') : '没有新增组合');
	}


	/**
	 * 老板端：SKU 批量维护（定价/库存/条码/上下架/清零库存/删除 + 切换定价模式）
	 * 路由：index.php?r=tblgoods/boss-sku-save
	 * 入参：
	 *   { productId, action?: 'save'|'delete'|'status'|'stock-zero', ids?: [], skus?: [
	 *       { id, price?, memberPrice?, stockQty?, useStock?, barcode?, skuCode?, status?, sort? } ],
	 *     priceMode?: 'unit'|'sku' }
	 */
	public function actionBossSkuSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		$db = \Yii::$app->db;
		$shop = $this->currentShopCode();
		$body = $this->requestBody();
		$productId = (int)($body['productId'] ?? 0);
		if ($productId <= 0) return $this->bossFail('缺少菜品 ID');

		$ids = array_values(array_unique(array_filter(array_map('intval', (array)($body['ids'] ?? [])))));
		$action = (string)($body['action'] ?? 'save');
		$now = date('Y-m-d H:i:s');
		$where = ['shop_code' => $shop, 'product_id' => $productId];
		$affected = 0;

		if ($action === 'delete') {
			if (!$ids) return $this->bossFail('请先选择要删除的组合');
			$affected = $db->createCommand()->delete('tbl_product_sku',
				['and', $where, ['in', 'id', $ids]])->execute();
			$this->writeOpLog($boss->employee_no, '删除SKU组合', '#' . $productId,
				$affected . ' 个组合', '', '老板助手', (string)$boss->name);
			return $this->bossOk(['affected' => $affected], '已删除 ' . $affected . ' 个组合');
		}

		if ($action === 'status') {
			if (!$ids) return $this->bossFail('请先选择组合');
			$on = (int)!empty($body['on']);
			$affected = $db->createCommand()->update('tbl_product_sku',
				['status' => $on, 'updated_at' => $now],
				['and', $where, ['in', 'id', $ids]])->execute();
			return $this->bossOk(['affected' => $affected], $on ? '已上架' : '已下架');
		}

		if ($action === 'stock-zero') {
			if (!$ids) return $this->bossFail('请先选择组合');
			$affected = $db->createCommand()->update('tbl_product_sku',
				['stock_qty' => 0, 'updated_at' => $now],
				['and', $where, ['in', 'id', $ids]])->execute();
			return $this->bossOk(['affected' => $affected], '库存已清零');
		}

		// 逐行保存（只更新显式传入的字段，避免批量操作误伤未涉及列）
		// 金额与库存不允许为负：负售价会让结账算成倒找钱，负库存会绕过售罄判断
		foreach ((array)($body['skus'] ?? []) as $row) {
			$sid = (int)($row['id'] ?? 0);
			if ($sid <= 0) continue;
			$cols = ['updated_at' => $now];
			if (array_key_exists('price', $row)) {
				$pv = round((float)$row['price'], 2);
				if ($pv < 0) return $this->bossFail('组合 #' . $sid . ' 售价不能为负数');
				$cols['price'] = $pv;
			}
			if (array_key_exists('memberPrice', $row)) {
				$mp = $row['memberPrice'];
				if ($mp === null || $mp === '') {
					$cols['member_price'] = null;
				} else {
					$mv = round((float)$mp, 2);
					if ($mv < 0) return $this->bossFail('组合 #' . $sid . ' 会员价不能为负数');
					$cols['member_price'] = $mv;
				}
			}
			if (array_key_exists('stockQty', $row)) {
				$sv = round((float)$row['stockQty'], 2);
				if ($sv < 0) return $this->bossFail('组合 #' . $sid . ' 库存不能为负数（清零请用「库存清零」）');
				$cols['stock_qty'] = $sv;
			}
			if (array_key_exists('useStock', $row))    $cols['use_stock'] = (int)!empty($row['useStock']);
			if (array_key_exists('barcode', $row))     $cols['barcode'] = trim((string)$row['barcode']);
			if (array_key_exists('skuCode', $row))     $cols['sku_code'] = trim((string)$row['skuCode']);
			if (array_key_exists('status', $row))      $cols['status'] = (int)!empty($row['status']);
			if (array_key_exists('sort', $row))        $cols['sort'] = (int)$row['sort'];
			$affected += $db->createCommand()->update('tbl_product_sku', $cols,
				['and', $where, ['id' => $sid]])->execute();
		}

		// 切换菜品定价模式（统一价 / 按 SKU 定价）
		if (array_key_exists('priceMode', $body)) {
			$mode = ((string)$body['priceMode'] === 'sku') ? 'sku' : 'unit';
			$db->createCommand()->update('tbl_products', ['price_mode' => $mode],
				['id' => $productId, 'shop_code' => $shop])->execute();
		}

		$this->writeOpLog($boss->employee_no, '保存SKU设置', '#' . $productId,
			$affected . ' 个组合', '', '老板助手', (string)$boss->name);
		return $this->bossOk(['affected' => $affected], '已保存 ' . $affected . ' 个组合');
	}


	/**
	 * 老板端：套餐列表（tab 计数 / 摘要 / 月售）
	 * 路由：index.php?r=tblgoods/boss-combo-list
	 */
	public function actionBossComboList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		$db = \Yii::$app->db;
		$shop = $this->currentShopCode();

		$combos = $db->createCommand(
			'SELECT id, name, price, time_type, time_desc, status FROM tbl_combos
			  WHERE shop_code = :c ORDER BY sort, id',
			[':c' => $shop])->queryAll();
		$gRows = $db->createCommand('SELECT id, combo_id, name, pick_count FROM tbl_combo_groups ORDER BY sort, id')->queryAll();
		$gMap = [];
		foreach ($gRows as $g) $gMap[$g['combo_id']][] = $g;
		$iRows = $db->createCommand('SELECT group_id, product_name, product_price, extra_price FROM tbl_combo_items ORDER BY sort, id')->queryAll();
		$iMap = [];
		foreach ($iRows as $i) $iMap[$i['group_id']][] = $i;

		$list = [];
		foreach ($combos as $c) {
			$summary = [];
			foreach ($gMap[$c['id']] ?? [] as $g) {
				$items = $iMap[$g['id']] ?? [];
				if ($items) {
					$names = [];
					foreach ($items as $it) $names[] = (string)$it['product_name'];
					$summary[] = implode(' + ', $names);
				} else {
					$summary[] = $g['name'] . ($g['pick_count'] > 1 ? ' ×' . $g['pick_count'] : '');
				}
			}
			$sales = (int)$db->createCommand(
				'SELECT IFNULL(SUM(qty), 0) FROM tbl_order_items WHERE shop_code = :c AND product_name = :n AND product_id = 0',
				[':c' => $shop, ':n' => $c['name']])->queryScalar();
			$orig = 0.0;
			foreach ($gMap[$c['id']] ?? [] as $g) {
				foreach ($iMap[$g['id']] ?? [] as $it) {
					$orig += (float)$it['product_price'] + (float)$it['extra_price'];
				}
			}
			$list[] = [
				'id'       => (int)$c['id'],
				'name'     => (string)$c['name'],
				'price'    => (float)$c['price'],
				'origPrice' => $orig > 0 ? round($orig, 2) : null,
				'save'     => $orig > 0 && $orig > (float)$c['price'] ? round($orig - (float)$c['price'], 2) : null,
				'timeType' => (string)$c['time_type'],
				'timeDesc' => (string)$c['time_desc'],
				'status'   => (string)$c['status'] === '在用' ? 1 : 0,
				'summary'  => implode(' + ', array_slice($summary, 0, 2)),
				'summaryMore' => count($summary) > 2 ? count($summary) - 2 : 0,
				'sales'    => $sales,
			];
		}
		$on = 0;
		foreach ($list as $c) if ($c['status']) $on++;
		return $this->bossOk(['list' => $list, 'stats' => ['total' => count($list), 'onSale' => $on]]);
	}


	/**
	 * 老板端：套餐详情（组 + 项 + 可选菜品池）
	 * 路由：index.php?r=tblgoods/boss-combo-detail
	 */
	public function actionBossComboDetail()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		$db = \Yii::$app->db;
		$shop = $this->currentShopCode();
		$body = $this->requestBody();
		$id = (int)($body['id'] ?? 0);

		// id=0 表示「新增套餐」：只回菜品池，前端用空表单进入编辑态
		$c = null;
		if ($id > 0) {
			$c = $db->createCommand('SELECT * FROM tbl_combos WHERE shop_code = :c AND id = :i',
				[':c' => $shop, ':i' => $id])->queryOne();
			if (!$c) return $this->bossFail('套餐不存在');
		}

		$groups = [];
		if ($id > 0) {
			foreach ($db->createCommand('SELECT id, name, pick_count, required FROM tbl_combo_groups WHERE combo_id = :i ORDER BY sort, id',
				[':i' => $id])->queryAll() as $g) {
				$items = [];
				foreach ($db->createCommand('SELECT id, product_id, product_name, product_price, extra_price FROM tbl_combo_items WHERE group_id = :g ORDER BY sort, id',
					[':g' => (int)$g['id']])->queryAll() as $it) {
					$items[] = [
						'id' => (int)$it['id'], 'productId' => (int)$it['product_id'],
						'name' => (string)$it['product_name'], 'price' => (float)$it['product_price'],
						'extra' => (float)$it['extra_price'],
					];
				}
				$groups[] = [
					'id' => (int)$g['id'], 'name' => (string)$g['name'],
					'pickCount' => (int)$g['pick_count'], 'required' => (int)$g['required'], 'items' => $items,
				];
			}
		}
		$pool = [];
		foreach ($db->createCommand(
			'SELECT id, name, price, category FROM tbl_products WHERE shop_code = :c AND soldout = 0 ORDER BY category, id',
			[':c' => $shop])->queryAll() as $p) {
			$pool[] = ['id' => (int)$p['id'], 'name' => (string)$p['name'], 'price' => (float)$p['price'], 'category' => (string)$p['category']];
		}
		return $this->bossOk([
			'id' => $id,
			'name' => $c ? (string)$c['name'] : '',
			'price' => $c ? (float)$c['price'] : 0,
			'timeType' => $c ? (string)$c['time_type'] : '全天',
			'timeDesc' => $c ? (string)$c['time_desc'] : '',
			'status' => $c ? ((string)$c['status'] === '在用' ? 1 : 0) : 1,
			'groups' => $groups, 'pool' => $pool,
		]);
	}


	/**
	 * 老板端：套餐保存（基础信息 + 组项重选 + 上下架）
	 * 路由：index.php?r=tblgoods/boss-combo-save
	 */
	public function actionBossComboSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
		if (!$this->canManageGoods($boss)) return $this->bossFail('仅老板、店长或管理员可管理套餐', 403);
		$db = \Yii::$app->db;
		$shop = $this->currentShopCode();
		$body = $this->requestBody();
		$id = (int)($body['id'] ?? 0);
		$action = (string)($body['action'] ?? 'save');

		if ($action === 'delete') {
			$row = $db->createCommand('SELECT id, name FROM tbl_combos WHERE shop_code = :c AND id = :i',
				[':c' => $shop, ':i' => $id])->queryOne();
			if (!$row) return $this->bossFail('套餐不存在');
			$txn = $db->beginTransaction();
			try {
				$gids = $db->createCommand('SELECT id FROM tbl_combo_groups WHERE combo_id = :i', [':i' => $id])->queryColumn();
				if ($gids) {
					$db->createCommand()->delete('tbl_combo_items', ['group_id' => array_map('intval', $gids)])->execute();
				}
				$db->createCommand()->delete('tbl_combo_groups', ['combo_id' => $id])->execute();
				// 只删套餐自身；tbl_products 普通菜品不受影响
				$db->createCommand()->delete('tbl_combos', ['id' => $id, 'shop_code' => $shop])->execute();
				$txn->commit();
			} catch (\Throwable $e) {
				if ($txn->isActive) $txn->rollBack();
				return $this->bossFail('删除失败：' . $e->getMessage());
			}
			$this->writeOpLog($boss->employee_no, '删除套餐', (string)$row['name'], '', '重要', '老板助手', (string)$boss->name);
			return $this->bossOk(['id' => $id], '套餐已删除');
		}

		if ($id > 0) {
			$c = $db->createCommand('SELECT id FROM tbl_combos WHERE shop_code = :c AND id = :i',
				[':c' => $shop, ':i' => $id])->queryOne();
			if (!$c) return $this->bossFail('套餐不存在');
		}

		if ($action === 'toggle') {
			$on = (int)!empty($body['on']);
			if ($id <= 0) return $this->bossFail('套餐不存在');
			$db->createCommand()->update('tbl_combos', ['status' => $on ? '在用' : '停用', 'updated_at' => date('Y-m-d H:i:s')],
				['id' => $id])->execute();
			return $this->bossOk([], $on ? '套餐已上架' : '套餐已下架');
		}

		$name = trim((string)($body['name'] ?? ''));
		$price = round((float)($body['price'] ?? 0), 2);
		$statusIn = array_key_exists('status', $body) ? $body['status'] : true;
		$status = ($statusIn === false || $statusIn === 0 || $statusIn === '0' || $statusIn === '停用')
			? '停用' : '在用';
		if ($name === '' || $price <= 0) return $this->bossFail('请填写套餐名称与售价');
		$timeType = trim((string)($body['timeType'] ?? '全天')) ?: '全天';
		if (!in_array($timeType, ['全天', '时段'], true)) $timeType = '全天';
		$timeDesc = trim((string)($body['timeDesc'] ?? ''));

		$groupsIn = (array)($body['groups'] ?? []);
		if ($id === 0 && !$groupsIn) return $this->bossFail('请至少添加一个内容组');

		// 校验分组与菜品（新建和编辑同一口径）
		$productIds = [];
		foreach ($groupsIn as $gIn) {
			$gName = trim((string)($gIn['name'] ?? ''));
			if ($gName === '') return $this->bossFail('内容组名称不能为空');
			$pids = array_values(array_unique(array_filter(array_map('intval', (array)($gIn['productIds'] ?? [])))));
			if (!$pids) return $this->bossFail('内容组「' . $gName . '」请至少选择一个菜品');
			$pick = max(1, (int)($gIn['pickCount'] ?? 1));
			if (!empty($gIn['required']) && $pick > count($pids)) {
				return $this->bossFail('内容组「' . $gName . '」必选 ' . $pick . ' 份，但只选了 ' . count($pids) . ' 个菜品');
			}
			foreach ($pids as $pid) $productIds[] = $pid;
		}
		$productIds = array_values(array_unique($productIds));
		if ($productIds) {
			$ph = [];
			$params = [':c' => $shop];
			foreach ($productIds as $i => $pid) { $ph[] = ':p' . $i; $params[':p' . $i] = $pid; }
			$valid = $db->createCommand(
				'SELECT id FROM tbl_products WHERE shop_code = :c AND id IN (' . implode(',', $ph) . ')',
				$params)->queryColumn();
			if (count($valid) !== count($productIds)) {
				return $this->bossFail('存在本店不存在的菜品，请重新选择');
			}
		}

		$txn = $db->beginTransaction();
		try {
			if ($id > 0) {
				$db->createCommand()->update('tbl_combos', [
					'name' => $name, 'price' => $price,
					'time_type' => $timeType, 'time_desc' => $timeDesc,
					'status' => $status,
					'updated_at' => date('Y-m-d H:i:s'),
				], ['id' => $id, 'shop_code' => $shop])->execute();
			} else {
				$maxSort = (int)$db->createCommand(
					'SELECT IFNULL(MAX(sort), 0) FROM tbl_combos WHERE shop_code = :c', [':c' => $shop])->queryScalar();
				$db->createCommand()->insert('tbl_combos', [
					'shop_code' => $shop, 'name' => $name, 'price' => $price,
					'time_type' => $timeType, 'time_desc' => $timeDesc, 'status' => $status,
					'sort' => $maxSort + 1,
				])->execute();
				$id = (int)$db->getLastInsertID();
			}

			if ($groupsIn) {
				$oldGroupIds = [];
				foreach ($db->createCommand('SELECT id FROM tbl_combo_groups WHERE combo_id = :i', [':i' => $id])->queryAll() as $g) {
					$oldGroupIds[] = (int)$g['id'];
				}
				if ($oldGroupIds) {
					$db->createCommand()->delete('tbl_combo_items', ['group_id' => $oldGroupIds])->execute();
				}
				$db->createCommand()->delete('tbl_combo_groups', ['combo_id' => $id])->execute();
				$sort = 0;
				foreach ($groupsIn as $gIn) {
					$gName = trim((string)($gIn['name'] ?? ''));
					$db->createCommand()->insert('tbl_combo_groups', [
						'combo_id' => $id, 'name' => $gName,
						'pick_count' => max(1, (int)($gIn['pickCount'] ?? 1)),
						'required' => (int)!empty($gIn['required']), 'sort' => $sort++,
					])->execute();
					$gid = (int)$db->getLastInsertID();
					$isort = 0;
					foreach (array_values(array_unique(array_filter(array_map('intval', (array)($gIn['productIds'] ?? []))))) as $pid) {
						$p = $db->createCommand('SELECT id, name, price FROM tbl_products WHERE shop_code = :c AND id = :i',
							[':c' => $shop, ':i' => (int)$pid])->queryOne();
						if (!$p) continue;
						$db->createCommand()->insert('tbl_combo_items', [
							'group_id' => $gid, 'product_id' => (int)$p['id'], 'product_name' => $p['name'],
							'product_price' => $p['price'], 'extra_price' => 0, 'sort' => $isort++,
						])->execute();
					}
				}
			}
			$txn->commit();
		} catch (\Throwable $e) {
			if ($txn->isActive) $txn->rollBack();
			return $this->bossFail('保存失败：' . $e->getMessage());
		}
		$this->writeOpLog($boss->employee_no, $action === 'save' && (int)($body['id'] ?? 0) === 0 ? '新增套餐' : '编辑套餐',
			(string)$name, '¥' . $price . '，' . count($groupsIn) . ' 个分组', '', '老板助手', (string)$boss->name);
		return $this->bossOk(['id' => $id], '套餐已保存');
	}


	/**
	 * 老板端退出登录（作废令牌）
	 * 路由：index.php?r=tblgoods/boss-logout
	 */
	public function actionBossLogout()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$boss = $this->currentBoss();
		if ($boss) {
			\Yii::$app->db->createCommand()->update('tbl_cashiers',
				['token' => '', 'token_expires_at' => null], ['id' => $boss->id])->execute();
			$this->writeOpLog($boss->employee_no, '老板端退出', $boss->employee_no, '退出登录', '', '老板助手');
		}
		return $this->bossOk(['ok' => true], '已退出登录');
	}


    /** 判断是否有管理权限（店长 / 管理员 / 跨门店老板） */
    private function isBoss($employeeNo)
    {
        if (!$employeeNo) {
            return false;
        }
        $op = $this->findCashier($employeeNo);
        if (!$op) {
            return false;
        }
        return in_array($op->role, ['店长', '管理员']) || $this->isCrossShop($op->role, (string)$op->shop_code);
    }}
