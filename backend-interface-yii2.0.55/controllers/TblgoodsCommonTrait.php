<?php

namespace app\controllers;

/**
 * TblgoodsController 业务域拆分 — Common
 * 收银与公共底座：登录/桌台/订单/收款/会员/库存/设置/报表/外围（deposit/credit/pickup/takeout/sms 等），以及 currentShopCode、writeOpLog、recordPaymentCore 等全部共享私有方法。
 *
 * 本 trait 合并进 TblgoodsController（方法间 private 交叉调用不受影响）；
 * 路由、鉴权壳（AuthGate / publicRoutes / tokenRoutes / orderKeyRoutes）见 TblgoodsController.php。
 * 由拆分工具按语义方法块生成，增量修改正常进行。
 */
trait TblgoodsCommonTrait
{



	/**
	 * 健康检查（收银端"网络状态指示灯"用）
	 * GET / POST  index.php?r=tblgoods/ping
	 * 说明：不查数据库，能正常返回即代表收银服务可用，可据此区分
	 *      "本机断网"和"有网但连不上收银服务"两种情况。
	 */
	public function actionPing()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

		return [
			'success'    => true,
			'message'    => 'pong',
			'app'        => '立收富收银服务',
			'version'    => 'v3.2.1',
			'serverTime' => date('Y-m-d H:i:s'),
		];
	}


	/**
	 * 当前请求所属的店铺编号（数据隔离的依据）。
	 *
	 * 解析顺序（2026-11-16 统一多端作用域）：
	 *   1. 机器码绑定 → 绑定门店（收银端/KDS 的设备口径最权威，换绑后不会被旧令牌拉回原店）；
	 *   2. 登录令牌   → 令牌员工所属门店（老板端/点餐宝网页只带 Bearer，不带机器码）；
	 *   3. 全库唯一门店 → 单店离线实例（无令牌、无绑定）；
	 *   4. 多店且无法确定 → 回落默认店铺（存量云版老设备的兼容口径）。
	 *
	 * 换绑后：旧数据仍在原店铺，新写入的数据归新店铺。
	 * 禁止在这里再写一份令牌/唯一门店回退逻辑；登录/名册见 publicLoginShopCode()。
	 */
	protected function currentShopCode($default = 'SH-1027')
	{
		$mc = $this->machineCode();
		if ($mc !== '') {
			$row = \Yii::$app->db->createCommand(
				'SELECT shop_code FROM tbl_device_binds WHERE machine_code = :m AND status = :s ORDER BY id DESC LIMIT 1',
				[':m' => $mc, ':s' => '正常'])->queryOne();
			if ($row && (string)$row['shop_code'] !== '') return (string)$row['shop_code'];
		}

		// 浏览器类端（老板端/点餐宝）没有机器码，只带登录令牌。
		// 令牌在登录时已按机器码/唯一门店校验过，这里直接使用员工所属门店。
		$cashier = $this->requestTokenCashier();
		if ($cashier && (string)$cashier['shop_code'] !== '') {
			return (string)$cashier['shop_code'];
		}

		$shopCodes = \Yii::$app->db->createCommand(
			'SELECT shop_code FROM tbl_sys_shop_info
			  WHERE shop_code <> \'\' ORDER BY id ASC LIMIT 2'
		)->queryColumn();
		if (count($shopCodes) === 1) return (string)$shopCodes[0];

		return $default;
	}


	/**
	 * 公开登录接口（点餐宝登录页 / 收银端登录）的门店作用域。
	 *
	 * 解析顺序固定：
	 *   1. 有合法登录令牌 → 令牌员工所属门店；
	 *   2. 有合法机器码绑定 → currentShopCode('') 返回的绑定门店；
	 *   3. 无令牌、无绑定 → 仅当 tbl_sys_shop_info 恰有一个非空门店时使用该门店；
	 *   4. 多门店且无法确定 → 返回 ''，调用方必须拒绝，禁止跨店搜索工号。
	 *
	 * 员工名册与登录接口必须共用本方法，禁止各自维护一份回退逻辑。
	 */
	protected function publicLoginShopCode()
	{
		$cashier = $this->requestTokenCashier();
		if ($cashier && (string)$cashier['shop_code'] !== '') {
			return (string)$cashier['shop_code'];
		}
		// 机器码 → 唯一门店 → ''（无法确定时由调用方拒绝，禁止跨店查询工号）。
		// currentShopCode() 已统一实现这三步，这里不再保留第二份回退逻辑。
		return (string)$this->currentShopCode('');
	}


	/** 按工号/手机号查「本店铺」员工（数据隔离：跨店工号在本机不可见、不可操作） */
	private function findCashier($employeeNo, ?string $shopCode = null)
	{
		// 未显式传入时保持原有调用方兼容；传入 '' 表示作用域不确定，
		// 禁止执行无门店限制的员工查询。
		$scope = $shopCode !== null ? $shopCode : (string)$this->currentShopCode();
		if ($scope === '') {
			return null;
		}
		return \app\models\TblCashiers::find()
			->where([
				'and',
				['or', ['employee_no' => $employeeNo], ['phone' => $employeeNo]],
				['shop_code' => $scope],
			])->one();
	}


	/**
	 * 角色的数据范围（tbl_roles.data_scope）
	 * B5 M1-R1：角色按门店隔离——先找该员工所属门店的角色，找不到再回落全局模板（shop_code=''）。
	 * 老板 = all（全部门店），其余默认 shop（仅本店）。
	 * @return string 'all' | 'shop'
	 */
	private function roleScope($roleName, $shopCode = '')
	{
		$roleName = (string)$roleName;
		$shopCode = (string)$shopCode;
		if ($roleName === '') {
			return 'shop';
		}
		$db = \Yii::$app->db;
		$scope = false;
		if ($shopCode !== '') {
			$scope = $db->createCommand(
				'SELECT data_scope FROM tbl_roles WHERE `name` = :n AND shop_code = :s LIMIT 1',
				[':n' => $roleName, ':s' => $shopCode])->queryScalar();
		}
		if ($scope === false || $scope === null) {
			$scope = $db->createCommand(
				"SELECT data_scope FROM tbl_roles WHERE `name` = :n AND shop_code = '' LIMIT 1",
				[':n' => $roleName])->queryScalar();
		}
		return $scope === 'all' ? 'all' : 'shop';
	}


	/** 该角色是否跨门店（老板） */
	private function isCrossShop($roleName, $shopCode = '')
	{
		return $this->roleScope($roleName, $shopCode) === 'all';
	}


	/**
	 * 按角色解析可见的店铺编号
	 * @return array ['all' => bool, 'codes' => string[]]  all=true 表示不限门店
	 */
	private function scopeShopCodes($roleName, $ownShopCode)
	{
		if ($this->isCrossShop($roleName, (string)$ownShopCode)) {
			return ['all' => true, 'codes' => []];
		}
		return ['all' => false, 'codes' => array_values(array_filter([(string)$ownShopCode]))];
	}


	/**
	 * 生成一条 8 位店铺绑定码并入库（收银端登录页「绑定店铺」用）
	 * @param string $shopCode   店铺编号（须已存在于 tbl_sys_shop_info）
	 * @param string $terminalNo 预置收银台号，可空（绑定设备时也可再填）
	 * @param int    $minutes    有效分钟数
	 * @param bool   $revokeOld  true 时把该店铺尚未使用的旧码置为「已作废」，保证一店同时只有一个有效码
	 * @return array {code, expiresAt, minutes, createdAt}
	 */
	private function createBindCodeRow($shopCode, $terminalNo = '', $minutes = 10, $revokeOld = false)
	{
		$db = \Yii::$app->db;

		// 8 位码：前 4 位为门店前缀，后 4 位随机（去掉易混淆的 I/O/0/1）
		$pool = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
		$suffix = '';
		for ($i = 0; $i < 4; $i++) $suffix .= $pool[random_int(0, strlen($pool) - 1)];
		$code = '8K4D' . $suffix;

		$minutes = max(1, (int)$minutes);
		$now = date('Y-m-d H:i:s');
		$expiresAt = date('Y-m-d H:i:s', time() + $minutes * 60);

		if ($revokeOld) {
			$db->createCommand()->update('tbl_bind_codes',
				['status' => '已作废'],
				['and', ['shop_code' => $shopCode], ['status' => '待使用']])->execute();
		}

		$db->createCommand()->insert('tbl_bind_codes', [
			'bind_code'     => $code,
			'shop_code'     => $shopCode,
			'terminal_no'   => (string)$terminalNo,
			'valid_minutes' => $minutes,
			'created_at'    => $now,
			'expires_at'    => $expiresAt,
			'status'        => '待使用',
		])->execute();

		return ['code' => $code, 'expiresAt' => $expiresAt, 'minutes' => $minutes, 'createdAt' => $now];
	}


	/**
	 * 生成门店绑定码（收银端设备管理/联调测试入口）
	 * POST JSON: { shopCode, terminalNo?, validMinutes? }
	 */
	public function actionBindCodeCreate()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];

		$shopCode = trim((string)($data['shopCode'] ?? ''));
		if ($shopCode === '') {
			return ['success' => false, 'message' => '缺少店铺编号 shopCode'];
		}
		$shop = \Yii::$app->db->createCommand(
			'SELECT shop_code, shop_name FROM tbl_sys_shop_info WHERE shop_code = :c LIMIT 1',
			[':c' => $shopCode])->queryOne();
		if (!$shop) {
			return ['success' => false, 'message' => "店铺 {$shopCode} 不存在，请先在店铺信息中登记"];
		}

		$row = $this->createBindCodeRow($shopCode, (string)($data['terminalNo'] ?? ''),
			(int)($data['validMinutes'] ?? 10));

		return [
			'success'      => true,
			'message'      => "绑定码已生成，{$row['minutes']} 分钟内有效，只能使用一次",
			'bindCode'     => $row['code'],
			'shopName'     => $shop['shop_name'],
			'shopCode'     => $shopCode,
			'validMinutes' => $row['minutes'],
			'expiresAt'    => $row['expiresAt'],
		];
	}


	/**
	 * 校验绑定码并把本机绑定到店铺（10 分钟内有效、一次性）
	 * POST JSON: { bindCode, machineCode, terminalNo?, deviceName? }
	 * 返回：店铺名称 / 门店编号 / 本收银机编号
	 */
	public function actionBindVerify()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];

		$bindCode    = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($data['bindCode'] ?? '')));
		$machineCode = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($data['machineCode'] ?? $this->machineCode())));
		$terminalNo  = trim((string)($data['terminalNo'] ?? ''));
		$deviceName  = trim((string)($data['deviceName'] ?? ''));

		if (strlen($bindCode) !== 8) return ['success' => false, 'reason' => 'format',  'message' => '请输入完整的 8 位门店绑定码'];
		if ($machineCode === '')     return ['success' => false, 'reason' => 'machine', 'message' => '未获取到本机机器码，请重启收银程序再试'];

		// 1. 真伪：码是否存在
		$code = \Yii::$app->db->createCommand(
			'SELECT * FROM tbl_bind_codes WHERE bind_code = :c ORDER BY id DESC LIMIT 1',
			[':c' => $bindCode])->queryOne();
		if (!$code) {
			return ['success' => false, 'reason' => 'invalid', 'message' => '绑定码不存在，请核对是否输入正确'];
		}
		// 2. 一次性：是否已被使用
		if (!empty($code['used_at'])) {
			return ['success' => false, 'reason' => 'used', 'message' => '该绑定码已被使用，请让老板重新生成新的绑定码'];
		}
		// 3. 有效性：是否过期（默认 10 分钟）
		if (strtotime($code['expires_at']) < time()) {
			return ['success' => false, 'reason' => 'expired', 'message' => "绑定码已过期（有效期 {$code['valid_minutes']} 分钟），请让老板重新生成"];
		}
		// 4. 绑定码对应的店铺必须存在
		$shop = \Yii::$app->db->createCommand(
			'SELECT shop_name, shop_code, address FROM tbl_sys_shop_info WHERE shop_code = :c LIMIT 1',
			[':c' => $code['shop_code']])->queryOne();
		if (!$shop) {
			return ['success' => false, 'reason' => 'shop', 'message' => '绑定码对应的店铺不存在，请联系老板核实'];
		}

		$terminalNo = $terminalNo !== '' ? $terminalNo : ($code['terminal_no'] !== '' ? $code['terminal_no'] : '01');
		$now = date('Y-m-d H:i:s');

		$txn = \Yii::$app->db->beginTransaction();
		try {
			// 换绑场景：本机旧绑定标记为「已解绑」，历史保留（旧数据仍归属原店铺，不做改动）
			\Yii::$app->db->createCommand(
				'UPDATE tbl_device_binds SET status = :s2, unbound_at = :u WHERE machine_code = :m AND status = :s1',
				[':s2' => '已解绑', ':u' => $now, ':m' => $machineCode, ':s1' => '正常'])->execute();

			\Yii::$app->db->createCommand()->insert('tbl_device_binds', [
				'machine_code' => $machineCode,
				'shop_code'    => $shop['shop_code'],
				'terminal_no'  => $terminalNo,
				'bind_code'    => $bindCode,
				'device_name'  => $deviceName !== '' ? $deviceName : ('收银台 ' . $terminalNo),
				'bound_at'     => $now,
				'status'       => '正常',
				'created_at'   => $now,
			])->execute();

			// 绑定码标记为已使用（一次性）
			\Yii::$app->db->createCommand(
				'UPDATE tbl_bind_codes SET used_at = :u, used_machine = :m, status = :st WHERE id = :id',
				[':u' => $now, ':m' => $machineCode, ':st' => '已使用', ':id' => $code['id']])->execute();

			$txn->commit();
		} catch (\Throwable $e) {
			if ($txn->isActive) $txn->rollBack();
			\Yii::error('店铺绑定失败: ' . $e->getMessage(), 'shop-bind');
			return ['success' => false, 'reason' => 'db', 'message' => '绑定写入失败，请重试'];
		}

		$this->writeOpLog('', 'shop-bind', $shop['shop_code'],
			"设备绑定店铺 机器码={$machineCode} 绑定码={$bindCode} 收银台号={$terminalNo}", '重要', '收银台 ' . $terminalNo);

		return [
			'success'     => true,
			'message'     => '绑定成功',
			'machineCode' => $machineCode,
			'shopName'    => $shop['shop_name'],
			'shopCode'    => $shop['shop_code'],
			'terminalNo'  => $terminalNo,
			'address'     => $shop['address'],
			'boundAt'     => $now,
		];
	}


	/**
	 * 按机器码查询当前绑定（登录页打开时自动带出店铺信息）
	 * POST JSON: { machineCode? }  不传则取请求头 X-Machine-Code
	 */
	public function actionShopInfo()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$machineCode = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($data['machineCode'] ?? $this->machineCode())));

		// H5 扫码点餐：顾客手机没有机器码，允许凭二维码里的 shopCode 直接查店铺公开信息（只读）
		$shopCodeParam = trim((string)($data['shopCode'] ?? ''));
		if ($machineCode === '' && $shopCodeParam !== '') {
			$shop = \Yii::$app->db->createCommand(
				'SELECT shop_name, shop_code, address, phone, business_hours, business_type FROM tbl_sys_shop_info WHERE shop_code = :c LIMIT 1',
				[':c' => $shopCodeParam])->queryOne();
			if ($shop) {
				return [
					'success'       => true,
					'bound'         => true,
					'source'        => 'qrcode',
					'shopName'      => $shop['shop_name'],
					'shopCode'      => $shop['shop_code'],
					'address'       => $shop['address'] ?? '',
					'phone'         => $shop['phone'] ?? '',
					'businessHours' => $shop['business_hours'] ?? '',
					'businessType'  => $shop['business_type'] ?? '',
				];
			}
			return ['success' => false, 'bound' => false, 'message' => '二维码无效：未找到店铺 ' . $shopCodeParam];
		}

		if ($machineCode === '') {
			return ['success' => true, 'bound' => false, 'message' => '未获取到机器码'];
		}

		$bind = \Yii::$app->db->createCommand(
			'SELECT * FROM tbl_device_binds WHERE machine_code = :m AND status = :s ORDER BY id DESC LIMIT 1',
			[':m' => $machineCode, ':s' => '正常'])->queryOne();
		if (!$bind) {
			return ['success' => true, 'bound' => false, 'machineCode' => $machineCode, 'message' => '本机尚未绑定店铺'];
		}

		$shop = \Yii::$app->db->createCommand(
			'SELECT shop_name, shop_code, address, phone, business_hours, business_type FROM tbl_sys_shop_info WHERE shop_code = :c LIMIT 1',
			[':c' => $bind['shop_code']])->queryOne();

		return [
			'success'       => true,
			'bound'         => true,
			'machineCode'   => $machineCode,
			'shopName'      => $shop['shop_name'] ?? '',
			'shopCode'      => $bind['shop_code'],
			'terminalNo'    => $bind['terminal_no'],
			'address'       => $shop['address'] ?? '',
			'phone'         => $shop['phone'] ?? '',
			'businessHours' => $shop['business_hours'] ?? '',
			'businessType'  => $shop['business_type'] ?? '',
			'boundAt'       => $bind['bound_at'],
		];
	}


	/**
	 * 发送短信验证码（6 位，5 分钟有效，一次性；同号 60 秒内限发一次）
	 * POST JSON: { phone }
	 * 路由：index.php?r=tblgoods/sms-send
	 * 说明：当前未接短信网关，开发态把验证码放在 devCode 里直接回传，接入网关后删掉该字段即可。
	 */
	public function actionSmsSend()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data  = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$phone = preg_replace('/\D/', '', (string)($data['phone'] ?? ''));

		if (!preg_match('/^1[3-9]\d{9}$/', $phone)) {
			return $this->bossFail('请输入正确的手机号');
		}

		$cashier = $this->findBossByPhone($phone);
		if (!$cashier) {
			return $this->bossFail('该手机号未开通老板端账号');
		}
		if ($cashier->status !== '正常') {
			return $this->bossFail('该账号已被停用，请联系管理员');
		}

		$db = \Yii::$app->db;
		$now = date('Y-m-d H:i:s');

		// 频控：同一手机号 60 秒内只能发一次
		$last = $db->createCommand(
			'SELECT created_at FROM tbl_sms_codes WHERE phone = :p ORDER BY id DESC LIMIT 1',
			[':p' => $phone])->queryScalar();
		if ($last && (time() - strtotime($last)) < 60) {
			$wait = 60 - (time() - strtotime($last));
			return $this->bossFail("发送过于频繁，请 {$wait} 秒后再试", 429, ['retryAfter' => $wait]);
		}

		// 旧码全部作废，只保留最新的一个
		$db->createCommand()->update('tbl_sms_codes',
			['used_at' => $now],
			['and', ['phone' => $phone], ['used_at' => null]])->execute();

		$code = (string)random_int(100000, 999999);
		$minutes = 5;
		$db->createCommand()->insert('tbl_sms_codes', [
			'phone'      => $phone,
			'code'       => $code,
			'scene'      => '登录',
			'shop_code'  => (string)$cashier->shop_code,
			'send_count' => 1,
			'try_count'  => 0,
			'ip'         => \Yii::$app->request->userIP,
			'created_at' => $now,
			'expires_at' => date('Y-m-d H:i:s', time() + $minutes * 60),
		])->execute();

		\Yii::info("老板端验证码下发 {$phone} → {$code}", 'boss-sms');

		return $this->bossOk([
			'phone'     => $phone,
			'expiresIn' => $minutes * 60,
			'devMode'   => true,
			'devCode'   => $code,   // 未接短信网关，开发态直接回传
		], '验证码已发送');
	}


	/**
	 * 老板端「手机号 + 验证码」登录
	 * POST JSON: { phone, code }
	 * 路由：index.php?r=tblgoods/sms-login
	 */
	public function actionSmsLogin()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data  = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$phone = preg_replace('/\D/', '', (string)($data['phone'] ?? ''));
		$code  = preg_replace('/\D/', '', (string)($data['code'] ?? ''));

		if (!preg_match('/^1[3-9]\d{9}$/', $phone)) {
			return $this->bossFail('请输入正确的手机号');
		}
		if (!preg_match('/^\d{6}$/', $code)) {
			return $this->bossFail('请输入 6 位验证码');
		}

		$cashier = $this->findBossByPhone($phone);
		if (!$cashier) {
			return $this->bossFail('该手机号未开通老板端账号');
		}
		if ($cashier->status !== '正常') {
			return $this->bossFail('该账号已被停用，请联系管理员');
		}

		$db = \Yii::$app->db;
		$now = date('Y-m-d H:i:s');
		$row = $db->createCommand(
			'SELECT * FROM tbl_sms_codes WHERE phone = :p AND used_at IS NULL ORDER BY id DESC LIMIT 1',
			[':p' => $phone])->queryOne();

		if (!$row) {
			return $this->bossFail('请先获取验证码');
		}
		if ($now > $row['expires_at']) {
			return $this->bossFail('验证码已过期，请重新获取');
		}
		if (hash_equals((string)$row['code'], $code) !== true) {
			$tries = (int)$row['try_count'] + 1;
			if ($tries >= 5) {
				// 连续错 5 次直接作废，防暴力枚举
				$db->createCommand()->update('tbl_sms_codes',
					['try_count' => $tries, 'used_at' => $now], ['id' => $row['id']])->execute();
				return $this->bossFail('验证码错误次数过多，请重新获取');
			}
			$db->createCommand()->update('tbl_sms_codes',
				['try_count' => $tries], ['id' => $row['id']])->execute();
			return $this->bossFail('验证码错误，还可尝试 ' . (5 - $tries) . ' 次');
		}

		// 核销验证码（一次性）
		$db->createCommand()->update('tbl_sms_codes',
			['used_at' => $now], ['id' => $row['id']])->execute();

		// 验证码登录成功同样清零失败计数与锁定
		$db->createCommand()->update('tbl_cashiers',
			['fail_count' => 0, 'locked_until' => null], ['id' => $cashier->id])->execute();
		$cashier->fail_count = 0;
		$cashier->locked_until = null;

		$token = $this->issueBossToken($cashier);
		$this->writeOpLog($cashier->employee_no, '老板端登录', $cashier->employee_no,
			'手机号验证码登录成功', '', '老板助手');

		return $this->bossOk($this->bossSessionPayload($cashier, $token), '登录成功');
	}


	/** 解析打印机地址 → [ip, port]（支持 "192.168.1.143:9100" / "192.168.1.143" / "tcp://ip:port"） */
	private function parseNetAddress($address, $defaultPort = 9100)
	{
		$s = trim((string)$address);
		if ($s === '') return null;
		$s = (string)preg_replace('#^[a-zA-Z][a-zA-Z0-9+.\-]*://#', '', $s);
		if (strpos($s, ':') !== false) {
			$parts = explode(':', $s, 2);
			$ip   = trim($parts[0]);
			$port = (int)$parts[1];
		} else {
			$ip   = $s;
			$port = $defaultPort;
		}
		if (!filter_var($ip, FILTER_VALIDATE_IP)) return null;
		if ($port < 1 || $port > 65535) $port = $defaultPort;
		return [$ip, $port];
	}


	/**
	 * 组装票面文本行（纯文本形式，便于预览与排查）
	 * @param string $shopName    门店名（票头）
	 * @param array  $lines       日志行
	 * @param string $filter      打印范围文案
	 * @param string $printerName 打印机名（票尾标注）
	 * @return array [['t'=>文本, 'a'=>'c'|'l'（居中/左对齐）, 'big'=>bool（倍宽倍高）]]
	 */
	private function oplogReceiptBody($shopName, $lines, $filter, $printerName)
	{
		$COL  = self::RECEIPT_COLS;
		$hr   = str_repeat('-', $COL);
		$body = [
			['t' => '立收富 · 操作日志', 'a' => 'c', 'big' => true],
			['t' => $shopName,          'a' => 'c', 'big' => false],
			['t' => '老板助手远程打印',  'a' => 'c', 'big' => false],
			['t' => $hr,                'a' => 'l', 'big' => false],
			['t' => '打印时间：' . date('Y-m-d H:i:s'),   'a' => 'l', 'big' => false],
			['t' => '打印范围：' . $filter,               'a' => 'l', 'big' => false],
			['t' => '日志条数：' . count($lines) . ' 条', 'a' => 'l', 'big' => false],
			['t' => $hr,                'a' => 'l', 'big' => false],
		];

		$i = 0;
		foreach ($lines as $l) {
			$i++;
			$body[] = [
				't'   => '[' . $i . '] ' . $l['time'] . ($l['level'] !== '' ? '  ' . $l['level'] : ''),
				'a'   => 'l',
				'big' => false,
			];

			$act = $l['action'] . ($l['target'] !== '' ? ' · ' . $l['target'] : '');
			foreach ($this->wrapByWidth($act, $COL, '    ') as $t) {
				$body[] = ['t' => $t, 'a' => 'l', 'big' => false];
			}

			$who = $l['who'] . ($l['device'] !== '' ? ' · ' . $l['device'] : '');
			foreach ($this->wrapByWidth($who, $COL, '    ') as $t) {
				$body[] = ['t' => $t, 'a' => 'l', 'big' => false];
			}

			if ($l['detail'] !== '') {
				foreach ($this->wrapByWidth($l['detail'], $COL, '    ') as $t) {
					$body[] = ['t' => $t, 'a' => 'l', 'big' => false];
				}
			}

			$body[] = ['t' => $hr, 'a' => 'l', 'big' => false];
		}

		$body[] = ['t' => '共 ' . count($lines) . ' 条 · 由老板助手远程打印', 'a' => 'c', 'big' => false];
		$body[] = ['t' => $printerName, 'a' => 'c', 'big' => false];
		return $body;
	}


	/** 票面文本行 → ESC/POS 字节流（GB18030 中文 + 居中/倍宽指令 + 走纸 + 切纸） */
	private function buildOplogReceipt($body)
	{
		return $this->buildEscPosReceipt($body);
	}


	/** 通用 ESC/POS 渲染：把票面文本行渲染成可直发打印机的字节流 */
	private function buildEscPosReceipt($body)
	{
		$bytes  = "\x1b\x40";      // 初始化
		$bytes .= "\x1c\x26";      // 进入中文模式
		foreach ($body as $ln) {
			if (!empty($ln['big'])) $bytes .= "\x1d\x21\x11";          // 倍宽倍高
			$bytes .= ($ln['a'] === 'c' ? "\x1b\x61\x01" : "\x1b\x61\x00");
			$bytes .= $this->gb((string)$ln['t']) . "\n";
			if (!empty($ln['big'])) $bytes .= "\x1d\x21\x00";          // 恢复字号
		}
		$bytes .= "\n\n\n";                        // 走纸，避免内容压在切刀口
		$bytes .= "\x1d\x56\x42\x00";              // 切纸（部分切）
		return $bytes;
	}


	/** UTF-8 → GB18030（中文小票机编码），转换失败时原样返回 */
	private function gb($text)
	{
		$text = (string)$text;
		$s = @iconv('UTF-8', 'GB18030//IGNORE', $text);
		if ($s === false) {
			$s = @mb_convert_encoding($text, 'GB18030', 'UTF-8');
		}
		return $s === false || $s === null ? $text : $s;
	}


	/** 按显示宽度折行（中文占 2 列），$indent 为续行前缀，用于长菜名/长备注换行 */
	private function wrapByWidth($text, $cols, $indent = '')
	{
		$text = trim((string)$text);
		if ($text === '') return [];
		$chars   = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
		$indentW = mb_strwidth($indent, 'UTF-8');
		$out     = [];
		$cur     = $indent;
		$curW    = $indentW;
		foreach ($chars as $ch) {
			$cw = mb_strwidth($ch, 'UTF-8');
			if ($curW + $cw > $cols && $curW > $indentW) {
				$out[] = $cur;
				$cur   = $indent;
				$curW  = $indentW;
			}
			$cur  .= $ch;
			$curW += $cw;
		}
		if (trim($cur) !== '') $out[] = $cur;
		return $out;
	}


	/* ==================== 员工账号与角色权限（老板助手） ==================== */

	/**
	 * 权限目录：组 => [键 => 标签]（与收银端 tbl_roles.permissions 共用键名，新增键对收银端透明）
	 *
	 * B5 M1-R1 P0-3：discount / gift / view_cost 当前没有独立服务端拦截入口
	 * （折扣/赠菜随结账请求或活动买赠、成本随读接口字段下发），
	 * 按 Codex 返工要求从「可编辑权限目录 + allowlist」移除，
	 * 不再向老板端/收银端展示成“可关闭但实际不拦截”的权限。
	 */
	private function permCatalog()
	{
		return [
			'营业数据' => [
				'view_report'  => '查看营业额与报表',
				'export_recon' => '导出对账报表',
				'view_shift'   => '查看交班记录',
			],
			'订单与结账' => [
				'open_order' => '开台与点单',
				'checkout'   => '结账与收银',
				'refund'     => '退单 / 退菜',
				'hold_order' => '挂账',
			],
			'会员与营销' => [
				'member_edit'     => '会员新增与资料修改',
				'member_recharge' => '储值充值',
				'member_balance'  => '余额调整与退还',
				'coupon_verify'   => '优惠券核销',
			],
			'商品与库存' => [
				'soldout'      => '沽清与补货',
				'price_change' => '商品改价',
			],
			'系统操作' => [
				'do_shift' => '交接班操作',
				'view_log' => '查看操作日志',
			],
		];
	}


	/**
	 * 员工可分配角色（B5 M1-R1）：全局模板 pos_visible=1 + 本门店自定义角色。
	 * 同名时门店角色覆盖全局模板；不会把其他门店的角色暴露给本店。
	 */
	private function staffRoles($shopCode = '')
	{
		$shopCode = (string)$shopCode;
		if ($shopCode === '') {
			$rows = \Yii::$app->db->createCommand(
				"SELECT `name` FROM tbl_roles
				  WHERE pos_visible = 1 AND shop_code = '' AND data_scope <> 'all'
				  ORDER BY sort_order ASC, id ASC"
			)->queryColumn();
			return $rows ?: ['店长', '收银员', '服务员', '后厨'];
		}
		$rows = \Yii::$app->db->createCommand(
			"SELECT `name`, shop_code FROM tbl_roles
			  WHERE pos_visible = 1 AND data_scope <> 'all'
			    AND (shop_code = :s OR shop_code = '')
			  ORDER BY CASE WHEN shop_code = :s2 THEN 0 ELSE 1 END, sort_order ASC, id ASC",
			[':s' => $shopCode, ':s2' => $shopCode])->queryAll();
		$out = [];
		$seen = [];
		foreach ($rows as $r) {
			$name = (string)$r['name'];
			if (isset($seen[$name])) continue;
			$seen[$name] = true;
			$out[] = $name;
		}
		return $out ?: ['店长', '收银员', '服务员', '后厨'];
	}


	/**
	 * 角色名是否指向「全局全门店角色」（data_scope=all 且 shop_code=''）。
	 * 该类角色不进入任何普通员工角色下拉；只能由老板走 owner-only 分配接口。
	 */
	private function isAllScopeGlobalRole($roleName)
	{
		$roleName = (string)$roleName;
		if ($roleName === '') return false;
		return (int)\Yii::$app->db->createCommand(
			"SELECT COUNT(*) FROM tbl_roles WHERE `name` = :n AND shop_code = '' AND data_scope = 'all'",
			[':n' => $roleName])->queryScalar() > 0;
	}


	/**
	 * M1-R4：角色“冲突检查 + 写入”使用的数据库级互斥锁。
	 * MySQL GET_LOCK 是连接级命名锁，可跨请求串行化角色创建/更新/复制/全门店分配。
	 * @return string 锁名（获取成功）或 ''（超时/失败）
	 */
	protected function roleNameLockName()
	{
		$dbName = (string)\Yii::$app->db->createCommand('SELECT DATABASE()')->queryScalar();
		return 'lsf_role_name_' . substr(hash('sha256', $dbName), 0, 32);
	}


	protected function acquireRoleNameLock($timeoutSeconds = 5)
	{
		$name = $this->roleNameLockName();
		$got = \Yii::$app->db->createCommand(
			'SELECT GET_LOCK(:n, :t)',
			[':n' => $name, ':t' => max(1, (int)$timeoutSeconds)]
		)->queryScalar();
		return (string)$got === '1' ? $name : '';
	}


	protected function releaseRoleNameLock($lockName)
	{
		$lockName = (string)$lockName;
		if ($lockName === '') return;
		try {
			\Yii::$app->db->createCommand('SELECT RELEASE_LOCK(:n)', [':n' => $lockName])->queryScalar();
		} catch (\Throwable $e) {
			// 连接关闭时 MySQL 会自动释放；这里不因释放失败覆盖主流程结果
			\Yii::warning('RELEASE_LOCK failed: ' . $e->getMessage(), 'role-lock');
		}
	}


	/**
	 * M1-R3：角色名称在全门店/门店两个命名空间里的冲突检查。
	 *
	 * 运行期按名称解析「门店角色优先、全局模板回落」，因此：
	 *   - 全门店角色（data_scope=all, shop_code=''）不能与任何门店角色同名；
	 *   - 门店角色（shop_code<>''）不能与全局全门店角色同名；
	 *   - 两个不同门店之间同名门店角色仍允许（保留门店级覆盖语义）；
	 *   - 全局普通角色与门店角色同名仍允许（门店角色优先，无提权歧义）。
	 *
	 * @return bool true=存在冲突
	 */
	private function roleNameScopeConflict($name, $shopCode, $dataScope, $excludeId = 0)
	{
		$name = (string)$name;
		$shopCode = (string)$shopCode;
		$dataScope = (string)$dataScope;
		$excludeId = (int)$excludeId;
		if ($name === '') return false;

		$db = \Yii::$app->db;
		if ($dataScope === 'all') {
			$sql = "SELECT COUNT(*) FROM tbl_roles WHERE `name` = :n AND shop_code <> ''";
			$params = [':n' => $name];
			if ($excludeId > 0) { $sql .= ' AND id <> :id'; $params[':id'] = $excludeId; }
			return (int)$db->createCommand($sql, $params)->queryScalar() > 0;
		}
		if ($shopCode !== '') {
			$sql = "SELECT COUNT(*) FROM tbl_roles WHERE `name` = :n AND shop_code = '' AND data_scope = 'all'";
			$params = [':n' => $name];
			if ($excludeId > 0) { $sql .= ' AND id <> :id'; $params[':id'] = $excludeId; }
			return (int)$db->createCommand($sql, $params)->queryScalar() > 0;
		}
		return false;
	}


	/**
	 * 角色管理列表可见角色。
	 * - $allShops=true（老板）：全部角色（全局模板 + 各门店角色）；
	 * - false（店长）：全局模板（只读）+ 本门店角色；排除 data_scope=all。
	 * 同名时门店角色覆盖全局模板。
	 */
	private function manageableRoles($shopCode = '', $allShops = false)
	{
		$shopCode = (string)$shopCode;
		$db = \Yii::$app->db;
		if ($allShops) {
			return $db->createCommand(
				'SELECT `name` FROM tbl_roles ORDER BY shop_code ASC, sort_order ASC, id ASC'
			)->queryColumn() ?: ['老板', '店长', '收银员', '服务员', '后厨'];
		}
		if ($shopCode === '') {
			$rows = $db->createCommand(
				"SELECT `name` FROM tbl_roles WHERE shop_code = '' AND data_scope <> 'all'
				  ORDER BY sort_order ASC, id ASC"
			)->queryColumn();
			return $rows ?: ['店长', '收银员', '服务员', '后厨'];
		}
		$rows = $db->createCommand(
			"SELECT `name`, shop_code FROM tbl_roles
			  WHERE shop_code = :s OR (shop_code = '' AND data_scope <> 'all' AND pos_visible = 1)
			  ORDER BY CASE WHEN shop_code = :s2 THEN 0 ELSE 1 END, sort_order ASC, id ASC",
			[':s' => $shopCode, ':s2' => $shopCode])->queryAll();
		$out = [];
		$seen = [];
		foreach ($rows as $r) {
			$name = (string)$r['name'];
			if (isset($seen[$name])) continue;
			$seen[$name] = true;
			$out[] = $name;
		}
		return $out ?: ['店长', '收银员', '服务员', '后厨'];
	}


	/**
	 * 可编辑角色（权限编辑器/角色保存 allowlist）。
	 * - 老板：全部非全门店角色（可改全局模板与各门店角色）；
	 * - 店长：仅本门店自定义角色（全局模板只读，不可改）。
	 */
	private function editableRoles($shopCode = '', $allShops = false)
	{
		$shopCode = (string)$shopCode;
		$db = \Yii::$app->db;
		if ($allShops) {
			return $db->createCommand(
				"SELECT `name` FROM tbl_roles WHERE data_scope <> 'all' ORDER BY shop_code ASC, sort_order ASC, id ASC"
			)->queryColumn();
		}
		if ($shopCode === '') return [];
		return $db->createCommand(
			"SELECT `name` FROM tbl_roles WHERE shop_code = :s AND data_scope <> 'all'
			  ORDER BY sort_order ASC, id ASC",
			[':s' => $shopCode])->queryColumn();
	}


	/** 权限 key 的展示名（权限目录内查找；未知 key 原样返回） */
	private function permissionLabel($key)
	{
		foreach ($this->permCatalog() as $items) {
			if (isset($items[$key])) return $items[$key];
		}
		return (string)$key;
	}


	/**
	 * 权限 allowlist：所有合法的权限 key。
	 * @return string[]
	 */
	private function permissionAllowlist()
	{
		$keys = [];
		foreach ($this->permCatalog() as $items) {
			foreach (array_keys($items) as $k) $keys[] = $k;
		}
		return $keys;
	}


	/**
	 * 把前端提交的权限对象规范化成完整矩阵：未知 key 丢弃、值统一 0/1、
	 * 目录里未提交的 key 补 0（关）。
	 * @param array $input
	 * @param string[] $unknown 输出：被丢弃的未知 key
	 * @return array
	 */
	private function normalizePermissions(array $input, array &$unknown = [])
	{
		$allowed = array_fill_keys($this->permissionAllowlist(), true);
		$unknown = [];
		foreach (array_keys($input) as $k) {
			if (!isset($allowed[$k])) $unknown[] = (string)$k;
		}
		$clean = [];
		foreach ($this->permCatalog() as $items) {
			foreach (array_keys($items) as $k) {
				$clean[$k] = empty($input[$k]) ? 0 : 1;
			}
		}
		return $clean;
	}


	/** 员工管理操作权：老板（全部门店）或本店店长 */
	private function canManageStaff($boss)
	{
		$shop = (string)($boss->shop_code ?? '');
		return $this->roleScope($boss->role, $shop) === 'all' || (string)$boss->role === '店长';
	}


	/**
	 * 商品/分类/规格/套餐管理写操作：老板、店长、管理员。
	 * 收银员/服务员等普通角色即使拿到令牌也不能改商品配置（B5-01 验收要求）。
	 */
	private function canManageGoods($boss)
	{
		$shop = (string)($boss->shop_code ?? '');
		if ($this->roleScope($boss->role, $shop) === 'all') return true;
		return in_array((string)$boss->role, ['店长', '管理员'], true);
	}


	/* ==================== 扫码点餐设置与桌台二维码（老板助手） ==================== */

	/** 用餐方式与规则键的合法集合 */
	private function dineModeList()
	{
		return ['堂食', '到店自取', '外带'];
	}


	/** 活动当前状态：进行中 / 已结束 / 未开始（按日期区间，date_end 空 = 长期） */
	private function promoStatusOf($row, $today)
	{
		$ds = (string)($row['date_start'] ?? '');
		$de = (string)($row['date_end'] ?? '');
		if ($ds !== '' && $today < $ds) return '未开始';
		if ($de !== '' && $today > $de) return '已结束';
		return '进行中';
	}


	/** 日期展示文案（列表卡） */
	private function promoDateText($row)
	{
		$ds = (string)($row['date_start'] ?? '');
		$de = (string)($row['date_end'] ?? '');
		$short = function ($d) { return $d !== '' ? substr($d, 5) : ''; };
		if ($ds !== '' && $de !== '') return $short($ds) . ' 至 ' . $short($de);
		if ($ds !== '' && $de === '') return $short($ds) . ' 起长期有效';
		if ($ds === '' && $de !== '') return '至 ' . $short($de);
		return '长期有效';
	}


	/** 桌台二维码链接（扫码直达点餐首页并锁定桌台） */
	private function tableQrUrl($base, $shopCode, $tableId)
	{
		$token = $this->tableQrService()->ensureActive($shopCode, (int)$tableId);
		return $base . '#/pages/index/index?qrToken=' . rawurlencode($token);
	}


	/** ESC/POS：QR 码段（Model 2，纠错 M，模块 6） */
	private function escPosQr($data, $moduleSize = 6)
	{
		$bytes  = "\x1d\x28\x6b\x04\x00\x31\x80\x31\x32";              // 选 QR Model 2
		$bytes .= "\x1d\x28\x6b\x03\x00\x31\x43" . chr(max(1, min(16, $moduleSize)));
		$bytes .= "\x1d\x28\x6b\x03\x00\x31\x45\x31";                  // 纠错级 M
		$len = strlen($data) + 3;
		$bytes .= "\x1d\x28\x6b" . chr($len % 256) . chr(intval($len / 256)) . "\x31\x50\x30" . $data;
		$bytes .= "\x1d\x28\x6b\x03\x00\x31\x51\x30";                  // 打印
		return $bytes;
	}


	/* ==================== 桌台管理（老板助手） ==================== */

	/**
	 * 桌台状态归一化：库里历史值有空格/'进行中'等写法，统一映射为四种状态
	 */
	private function tableState($status)
	{
		$s = trim((string)$status);
		if ($s === '用餐中' || $s === '进行中' || $s === '就餐中') return 'dining';
		if ($s === '已预订' || $s === '预订') return 'reserved';
		if ($s === '待清台') return 'cleaning';
		if ($s === '挂单中') return 'hold';
		if ($s === '已停用' || $s === '停用') return 'disabled';
		return 'idle';
	}


	private function tableStateText($state)
	{
		static $m = ['idle' => '空闲', 'dining' => '用餐中', 'reserved' => '已预订', 'cleaning' => '待清台', 'hold' => '挂单中', 'disabled' => '已停用'];
		return isset($m[$state]) ? $m[$state] : '空闲';
	}


	/** 金额格式化（小票两位小数） */
	private function shiftMoney($n)
	{
		return number_format(round((float)$n, 2), 2, '.', '');
	}


	/** 左右两列对齐一行（放不下时金额换行右对齐） */
	private function lrCols($left, $right, $cols)
	{
		$left  = (string)$left;
		$right = (string)$right;
		$pad = $cols - mb_strwidth($left, 'UTF-8') - mb_strwidth($right, 'UTF-8');
		if ($pad >= 1) return $left . str_repeat(' ', $pad) . $right;
		return $left;   // 调用方自行补第二行
	}


	/**
	 * 组装交班单票面文本行（版式与收银端 ReceiptPrinter.RenderShift 保持一致）
	 * @return array [['t'=>文本, 'a'=>'c'|'l', 'big'=>bool]]
	 */
	private function shiftReceiptBody($row, $shopName, $payments, $details, $sold, $cashouts, $stat, $printerName)
	{
		$COL  = self::RECEIPT_COLS;
		$hr   = str_repeat('-', $COL);
		$P = function ($k) use ($payments) {
			return isset($payments[$k]) ? round((float)$payments[$k], 2) : 0.0;
		};
		$money = [$this, 'shiftMoney'];

		$openedAt = (string)$row['opened_at'];
		$closedAt = (string)($row['closed_at'] ?? '');
		$range = mb_substr($openedAt, 5, 11) . ' ~ ' . ($closedAt !== '' ? mb_substr($closedAt, 5, 11) : '进行中');

		$body = [
			['t' => '交班单', 'a' => 'c', 'big' => true],
			['t' => $shopName, 'a' => 'c', 'big' => false],
			['t' => '班次 ' . (string)$row['shift_no'] . ($closedAt === '' ? ' · 进行中' : ''), 'a' => 'c', 'big' => false],
			['t' => $hr, 'a' => 'l', 'big' => false],
			['t' => '收银员：' . (string)$row['cashier_name'], 'a' => 'l', 'big' => false],
			['t' => '班次时间：' . $range, 'a' => 'l', 'big' => false],
			['t' => '打印时间：' . date('Y-m-d H:i:s'), 'a' => 'l', 'big' => false],
			['t' => $hr, 'a' => 'l', 'big' => false],
			['t' => '收款汇总', 'a' => 'l', 'big' => false],
		];

		// ---- 收款汇总 ----
		$sumLines = [
			['扫码支付（微信/支付宝）', $P('scan')],
			['现金', $P('cash')],
			['银行卡', $P('card')],
			['会员余额', $P('member')],
		];
		if (abs($P('group')) > 0.005) $sumLines[] = ['团购券核销', $P('group')];
		if (abs($P('refund')) > 0.005) $sumLines[] = ['退款', -$P('refund')];
		if ($stat['discount'] > 0.005) $sumLines[] = ['优惠合计（活动+会员+券）', -$stat['discount']];
		foreach ($sumLines as $ln) {
			$body[] = ['t' => $this->lrCols('  ' . $ln[0], $this->shiftMoney($ln[1]), $COL), 'a' => 'l', 'big' => false];
		}
		$body[] = ['t' => $this->lrCols('本班次实收合计', $this->shiftMoney($stat['total']), $COL), 'a' => 'l', 'big' => false];

		// ---- 订单概况 ----
		$doneLine = '  已完成 ' . (int)$stat['done'] . ' 单 · 挂单未结 ' . (int)$stat['pending'] . ' 单';
		if ((int)$row['refund_count'] > 0) $doneLine .= ' · 退款 ' . (int)$row['refund_count'] . ' 单';
		$body[] = ['t' => $hr, 'a' => 'l', 'big' => false];
		$body[] = ['t' => '订单概况', 'a' => 'l', 'big' => false];
		$body[] = ['t' => $doneLine, 'a' => 'l', 'big' => false];

		// ---- 现金清点 ----
		$body[] = ['t' => $hr, 'a' => 'l', 'big' => false];
		$body[] = ['t' => '现金清点', 'a' => 'l', 'big' => false];
		$cashLines = [
			['  备用金（开班）', (float)$row['opening_cash'], false],
			['  现金收入', (float)$row['cash_income'], false],
		];
		if ((float)$row['cash_expense'] > 0.005) {
			$cashLines[] = ['  现金支出', -(float)$row['cash_expense'], false];
		}
		$cashLines[] = ['  应有现金', (float)$row['expected_cash'], false];
		if ((float)$row['actual_cash'] > 0.005 || $closedAt !== '') {
			$cashLines[] = ['  实点现金', (float)$row['actual_cash'], false];
			$diff = round((float)$row['diff_cash'], 2);
			$cashLines[] = ['  差额', $diff, true];
		}
		foreach ($cashLines as $ln) {
			$v = $this->shiftMoney($ln[1]);
			if ($ln[0] === '  差额' && $ln[1] >= 0) $v = '+' . $this->shiftMoney($ln[1]);
			$body[] = ['t' => $this->lrCols($ln[0], $v, $COL), 'a' => 'l', 'big' => false];
		}

		// ---- 现金支出流水 ----
		if ($cashouts) {
			$body[] = ['t' => $hr, 'a' => 'l', 'big' => false];
			$body[] = ['t' => '现金支出（' . count($cashouts) . ' 笔）', 'a' => 'l', 'big' => false];
			foreach ($cashouts as $c) {
				$l = '  ' . $c['time'] . ' ' . ($c['reason'] !== '' ? $c['reason'] : '现金支出');
				foreach ($this->wrapByWidth($l, $COL - 9, '    ') as $i => $t) {
					$body[] = ['t' => $i === 0 ? $this->lrCols($t, '-' . $this->shiftMoney($c['amount']), $COL) : $t, 'a' => 'l', 'big' => false];
				}
			}
		}

		// ---- 订单明细 ----
		$body[] = ['t' => $hr, 'a' => 'l', 'big' => false];
		$body[] = ['t' => '订单明细（' . count($details) . ' 笔）', 'a' => 'l', 'big' => false];
		if (!$details) {
			$body[] = ['t' => '  （本班次暂无收款）', 'a' => 'l', 'big' => false];
		} else {
			foreach (array_slice($details, 0, 30) as $d) {
				$no = (string)$d['orderNo'];
				$no = mb_strlen($no) > 6 ? mb_substr($no, -6) : $no;
				$left = '  ' . (string)$d['time'] . ' ' . ((string)$d['tableNo'] !== '' ? (string)$d['tableNo'] : '—')
					. ' #' . $no . ' ' . ((string)$d['payMethod'] !== '' ? (string)$d['payMethod'] : ((int)$d['settled'] === 1 ? '已结' : '未结'));
				if (!(int)$d['settled']) $left .= '(未结清)';
				$amt = $this->shiftMoney($d['amount']);
				$line = $this->lrCols($left, $amt, $COL);
				if ($line === $left) {   // 放不下 → 两行
					$body[] = ['t' => $left, 'a' => 'l', 'big' => false];
					$body[] = ['t' => $this->lrCols('', $amt, $COL), 'a' => 'l', 'big' => false];
				} else {
					$body[] = ['t' => $line, 'a' => 'l', 'big' => false];
				}
			}
			if (count($details) > 30) $body[] = ['t' => '  （明细较多，其余略）', 'a' => 'l', 'big' => false];
		}

		// ---- 菜品销量 ----
		if ($sold) {
			$body[] = ['t' => $hr, 'a' => 'l', 'big' => false];
			$body[] = ['t' => '菜品销量汇总（' . count($sold) . ' 项）', 'a' => 'l', 'big' => false];
			foreach (array_slice($sold, 0, 20) as $it) {
				$nm = mb_strlen((string)$it['name']) > 10 ? mb_substr((string)$it['name'], 0, 10) : (string)$it['name'];
				$qty = (float)$it['qty'];
				$qtyText = $qty == floor($qty) ? (string)(int)$qty : (string)$qty;
				$body[] = ['t' => $this->lrCols('  ' . $nm . ' ×' . $qtyText, $this->shiftMoney($it['amount']), $COL), 'a' => 'l', 'big' => false];
			}
			if (count($sold) > 20) $body[] = ['t' => '  （菜品较多，其余略）', 'a' => 'l', 'big' => false];
		}

		// ---- 备注 + 页脚 ----
		if ((string)($row['remark'] ?? '') !== '') {
			$body[] = ['t' => $hr, 'a' => 'l', 'big' => false];
			foreach ($this->wrapByWidth('备注：' . (string)$row['remark'], $COL, '    ') as $t) {
				$body[] = ['t' => $t, 'a' => 'l', 'big' => false];
			}
		}
		$body[] = ['t' => $hr, 'a' => 'l', 'big' => false];
		$body[] = ['t' => '交接双方签字确认后归档', 'a' => 'c', 'big' => false];
		$body[] = ['t' => '立收富 · 老板助手远程打印', 'a' => 'c', 'big' => false];
		$body[] = ['t' => $printerName, 'a' => 'c', 'big' => false];
		return $body;
	}


	/** 收银端上下文（操作人取请求参数，日志来源为收银端） */
	private function posTableCtx($data)
	{
		$no = trim((string)($data['operatorNo'] ?? ''));
		$name = '';
		if ($no !== '') {
			$op = $this->findCashier($no);
			if ($op) $name = (string)$op->name;
		}
		return [
			'shopCode' => $this->currentShopCode(),
			'opNo'     => $no,
			'opName'   => $name,
			'source'   => '收银端',
			'device'   => trim((string)($data['device'] ?? '')) ?: '收银台',
		];
	}


	/**
	 * 废弃桌台清理（T-01）：开台后长时间零菜品 → 自动释放桌台并作废订单。
	 *
	 * 判定（四条同时满足才动）：桌台「用餐中」+ 订单「进行中」+ ItemCount=0 + 未挂单；
	 * 并台从桌（MergeTo>0）跳过，交给主桌结账流程。
	 * - 20 分钟（zombie_warn_minutes，默认 20，0=关闭）：只提示不动数据；
	 * - 40 分钟（zombie_release_minutes，默认 40，0=关闭）：订单置「已作废」、桌台复位空闲，
	 *   写操作日志（级别=重要）。0 菜品无资金影响，误释放重新开台即可。
	 */
	private function zombieSweep($db, $shopCode)
	{
		$warnMin = 20;
		$releaseMin = 40;
		foreach ($db->createCommand(
			"SELECT skey, svalue FROM tbl_shop_settings
			  WHERE shop_code = :c AND skey IN ('zombie_warn_minutes','zombie_release_minutes')",
			[':c' => $shopCode])->queryAll() as $s) {
			$v = (int)$s['svalue'];
			if ($v < 0) continue;
			if ($s['skey'] === 'zombie_warn_minutes') $warnMin = $v;
			if ($s['skey'] === 'zombie_release_minutes') $releaseMin = $v;
		}
		$out = ['released' => [], 'warn' => []];
		if ($releaseMin <= 0 && $warnMin <= 0) return $out;

		$rows = $db->createCommand(
			"SELECT t.Id tid, t.TableNo, t.Area, o.Id oid, o.OrderNo, o.Time
			   FROM tbl_tables t JOIN tbl_orders o ON o.Id = t.OrderId
			  WHERE t.shop_code = :c AND t.Status = '用餐中' AND t.MergeTo = 0
			    AND o.shop_code = :c2 AND o.Status = '进行中' AND o.ItemCount = 0 AND o.HoldFlag = 0
			    AND NOT EXISTS (SELECT 1 FROM tbl_order_items oi
			                     WHERE oi.order_id = o.Id AND oi.shop_code = o.shop_code)",
			[':c' => $shopCode, ':c2' => $shopCode])->queryAll();

		$now = time();
		foreach ($rows as $r) {
			$ts = strtotime((string)$r['Time']);
			if (!$ts || $ts > $now) continue;
			$min = (int)floor(($now - $ts) / 60);
			if ($releaseMin > 0 && $min >= $releaseMin) {
				$db->createCommand()->update('tbl_orders',
					['Status' => '已作废'], ['Id' => (int)$r['oid']])->execute();
				$db->createCommand()->update('tbl_tables', [
					'Status' => '空闲', 'OrderedCount' => 0, 'ServedCount' => 0,
					'Amount' => 0, 'Duration' => 0, 'OrderId' => 0, 'MergeTo' => 0,
					'CustomerName' => '', 'ReservedTime' => '', 'RemainingTime' => '',
					'Deposit' => 0, 'ReservationId' => 0,
				], ['Id' => (int)$r['tid']])->execute();
				$this->writeOpLog(0, '废弃桌台自动释放',
					(string)$r['Area'] . '-' . (string)$r['TableNo'],
					'开台 ' . $min . ' 分钟未点单 · 单号 ' . (string)$r['OrderNo'] . ' 自动作废（0 菜品，无资金影响）',
					'重要', '系统');
				$out['released'][] = [
					'area'    => (string)$r['Area'],
					'tableNo' => (string)$r['TableNo'],
					'orderNo' => (string)$r['OrderNo'],
					'minutes' => $min,
				];
			} elseif ($warnMin > 0 && $min >= $warnMin) {
				$out['warn'][] = [
					'area'    => (string)$r['Area'],
					'tableNo' => (string)$r['TableNo'],
					'minutes' => $min,
				];
			}
		}

		// 0000 快捷台：单不挂桌（OrderId 不写桌台），废弃单同样按 0 菜品超时作废
		if ($releaseMin > 0) {
			$cut = date('Y-m-d H:i:s', $now - $releaseMin * 60);
			$old = $db->createCommand(
				"SELECT Id, OrderNo, Time FROM tbl_orders
				  WHERE shop_code = :c AND TableNo = '0000' AND Status = '进行中'
				    AND ItemCount = 0 AND HoldFlag = 0
				    AND NOT EXISTS (SELECT 1 FROM tbl_order_items oi
				                     WHERE oi.order_id = tbl_orders.Id AND oi.shop_code = tbl_orders.shop_code)",
				[':c' => $shopCode])->queryAll();
			foreach ($old as $o) {
				$ts = strtotime((string)$o['Time']);
				if (!$ts || $ts > $now || $ts > strtotime($cut)) continue;
				$db->createCommand()->update('tbl_orders',
					['Status' => '已作废'], ['Id' => (int)$o['Id']])->execute();
				$min = (int)floor(($now - $ts) / 60);
				$this->writeOpLog(0, '废弃桌台自动释放',
					'默认-0000',
					'快捷单 ' . $min . ' 分钟未下单 · 单号 ' . (string)$o['OrderNo'] . ' 自动作废（0 菜品，无资金影响）',
					'重要', '系统');
				$out['released'][] = [
					'area'    => '默认',
					'tableNo' => '0000',
					'orderNo' => (string)$o['OrderNo'],
					'minutes' => $min,
				];
			}
		}
		return $out;
	}

	/** 上海时区当前时间（M2 预约口径统一） */
	private function shanghaiNow()
	{
		return \app\services\reservation\ReservationExpiryService::nowShanghai();
	}


	/** 解析门店本地日期 + 时间，非法返回 null */
	private function parseShanghaiDateTime($date, $time)
	{
		$date = trim((string)$date);
		$time = trim((string)$time);
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $time)) {
			return null;
		}
		if (strlen($time) === 4) $time = '0' . $time; // 9:30 → 09:30
		$tz = new \DateTimeZone(\app\services\reservation\ReservationExpiryService::TIMEZONE);
		$dt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date . ' ' . (strlen($time) === 5 ? $time . ':00' : $time), $tz);
		if (!$dt) return null;
		$errors = \DateTimeImmutable::getLastErrors();
		if ($errors && ((int)$errors['warning_count'] > 0 || (int)$errors['error_count'] > 0)) return null;
		return $dt;
	}


	/** 预约状态码（API 唯一口径，兼容历史中文值） */
	protected function reservationStatusCode($status)
	{
		$map = [
			'待核销' => 'pending',
			'待处理' => 'pending',
			'已核销' => 'verified',
			'已到店' => 'verified',
			'已退'   => 'canceled',
			'已取消' => 'canceled',
			'已过期' => 'expired',
		];
		return $map[(string)$status] ?? 'pending';
	}


	/**
	 * 预约兜底（查询时执行）：过期释放 + 今日预约占桌。
	 * 只在确实发生状态变化时写操作日志，重复调用不会重复写。
	 */
	protected function reservationSweep($shopCode)
	{
		try {
			$svc = new \app\services\reservation\ReservationExpiryService(
				\Yii::$app->db->getMasterPdo()
			);
			$r = $svc->syncTableOccupancy((string)$shopCode);
			foreach ((array)($r['expiredItems'] ?? []) as $it) {
				$this->writeOpLog(0, '预约自动过期', (string)($it['depositNo'] ?? ''),
					'「' . (string)($it['customerName'] ?? '') . '」' . (string)($it['area'] ?? '') . '-' .
					(string)($it['tableNo'] ?? '') . ' 超过预约结束时间未到店，已释放桌台',
					'重要', '系统');
			}
			return $r;
		} catch (\Throwable $e) {
			\Yii::warning('预约过期兜底失败: ' . $e->getMessage(), 'reservation');
			return ['reserved' => 0, 'released' => 0, 'expired' => 0, 'items' => [], 'expiredItems' => []];
		}
	}


	/** 区域列表：持久化区域 + 历史表里存在但未登记的区域（虚拟行） */
	protected function tableAreaListCore($shopCode)
	{
		$db = \Yii::$app->db;
		$rows = $db->createCommand(
			'SELECT id, name, sort FROM tbl_table_areas WHERE shop_code = :c ORDER BY sort ASC, id ASC',
			[':c' => $shopCode])->queryAll();
		$counts = [];
		foreach ($db->createCommand(
			'SELECT Area, COUNT(*) c FROM tbl_tables WHERE shop_code = :c GROUP BY Area',
			[':c' => $shopCode])->queryAll() as $r) {
			$counts[(string)$r['Area']] = (int)$r['c'];
		}
		$list = [];
		$seen = [];
		foreach ($rows as $r) {
			$name = (string)$r['name'];
			$seen[$name] = true;
			$list[] = [
				'id' => (int)$r['id'], 'name' => $name, 'sort' => (int)$r['sort'],
				'tableCount' => $counts[$name] ?? 0, 'persisted' => true,
			];
		}
		foreach ($counts as $name => $count) {
			if ($name === '' || isset($seen[$name])) continue;
			$list[] = ['id' => 0, 'name' => $name, 'sort' => 0, 'tableCount' => $count, 'persisted' => false];
		}
		usort($list, static function ($a, $b) {
			if ($a['sort'] !== $b['sort']) return $a['sort'] <=> $b['sort'];
			return strcmp($a['name'], $b['name']);
		});
		return ['list' => $list, 'areas' => array_values(array_map(static fn($a) => $a['name'], $list))];
	}


	/** 保存桌台时确保区域已登记（同事务内调用） */
	private function tableAreaEnsure($db, $shopCode, $name)
	{
		$name = trim((string)$name);
		if ($name === '') return;
		$exists = $db->createCommand(
			'SELECT id FROM tbl_table_areas WHERE shop_code = :c AND name = :n LIMIT 1',
			[':c' => $shopCode, ':n' => $name])->queryScalar();
		if ($exists) return;
		$sort = (int)$db->createCommand(
			'SELECT COALESCE(MAX(sort), 0) + 1 FROM tbl_table_areas WHERE shop_code = :c',
			[':c' => $shopCode])->queryScalar();
		$db->createCommand()->insert('tbl_table_areas', [
			'shop_code' => $shopCode, 'name' => $name, 'sort' => $sort,
		])->execute();
	}


	/** 新增 / 重命名 / 排序区域 */
	protected function tableAreaSaveCore($ctx, $data)
	{
		$db = \Yii::$app->db;
		$shopCode = (string)$ctx['shopCode'];
		$action = trim((string)($data['action'] ?? 'create'));
		$name = trim((string)($data['name'] ?? ''));

		if ($action === 'sort') {
			$ids = array_values(array_filter(array_map('intval', (array)($data['ids'] ?? []))));
			if (!$ids) return ['ok' => false, 'message' => '请选择要排序的区域'];
			$tx = $db->beginTransaction();
			try {
				$valid = $db->createCommand(
					'SELECT id FROM tbl_table_areas WHERE shop_code = :c AND id IN (' . implode(',', $ids) . ')',
					[':c' => $shopCode])->queryColumn();
				$valid = array_map('intval', $valid);
				if (count($valid) !== count(array_unique($ids))) {
					$tx->rollBack();
					return ['ok' => false, 'message' => '区域不存在或不属于本店'];
				}
				foreach ($ids as $i => $id) {
					$db->createCommand()->update('tbl_table_areas', ['sort' => $i + 1],
						['id' => $id, 'shop_code' => $shopCode])->execute();
				}
				$tx->commit();
			} catch (\Throwable $e) {
				if ($tx->isActive) $tx->rollBack();
				return ['ok' => false, 'message' => '区域排序失败'];
			}
			$this->writeOpLog($ctx['opNo'], '区域排序', '桌台区域',
				'顺序：' . implode('、', array_map(static fn($id) => '#' . $id, $ids)), '', $ctx['device'], $ctx['opName']);
			return ['ok' => true, 'message' => '区域顺序已保存'];
		}

		if ($name === '') return ['ok' => false, 'message' => '区域名称不能为空'];
		if (mb_strlen($name) > 100) return ['ok' => false, 'message' => '区域名称不能超过 100 个字符'];

		if ($action === 'create') {
			$exists = $db->createCommand(
				'SELECT id FROM tbl_table_areas WHERE shop_code = :c AND name = :n LIMIT 1',
				[':c' => $shopCode, ':n' => $name])->queryScalar();
			if ($exists) return ['ok' => false, 'message' => '该区域已存在'];
			$sort = (int)$db->createCommand(
				'SELECT COALESCE(MAX(sort), 0) + 1 FROM tbl_table_areas WHERE shop_code = :c',
				[':c' => $shopCode])->queryScalar();
			try {
				$db->createCommand()->insert('tbl_table_areas', [
					'shop_code' => $shopCode, 'name' => $name, 'sort' => $sort,
				])->execute();
			} catch (\yii\db\IntegrityException $e) {
				return ['ok' => false, 'message' => '该区域已存在'];
			}
			$id = (int)$db->getLastInsertID();
			$this->writeOpLog($ctx['opNo'], '新增桌台区域', $name, '区域已持久化', '', $ctx['device'], $ctx['opName']);
			return ['ok' => true, 'message' => '区域已新增', 'data' => ['id' => $id, 'name' => $name, 'sort' => $sort]];
		}

		if ($action === 'rename') {
			$id = (int)($data['id'] ?? 0);
			if ($id <= 0) return ['ok' => false, 'message' => '请选择要重命名的区域'];
			$tx = $db->beginTransaction();
			try {
				$row = $db->createCommand(
					'SELECT id, name FROM tbl_table_areas WHERE id = :i AND shop_code = :c FOR UPDATE',
					[':i' => $id, ':c' => $shopCode])->queryOne();
				if (!$row) {
					$tx->rollBack();
					return ['ok' => false, 'message' => '区域不存在'];
				}
				$old = (string)$row['name'];
				if ($old === $name) {
					$tx->commit();
					return ['ok' => true, 'message' => '区域名称未变化'];
				}
				$dup = $db->createCommand(
					'SELECT id FROM tbl_table_areas WHERE shop_code = :c AND name = :n AND id <> :i LIMIT 1',
					[':c' => $shopCode, ':n' => $name, ':i' => $id])->queryScalar();
				if ($dup) {
					$tx->rollBack();
					return ['ok' => false, 'message' => '该区域名称已存在'];
				}
				$db->createCommand()->update('tbl_table_areas', ['name' => $name],
					['id' => $id, 'shop_code' => $shopCode])->execute();
				// 同一事务同步历史字符串列，保证三端读取同一份 tbl_tables 数据。
				$db->createCommand()->update('tbl_tables', ['Area' => $name],
					['shop_code' => $shopCode, 'Area' => $old])->execute();
				// 待核销预约展示的区域也同步，历史已核销/已退记录保持原样。
				$db->createCommand()->update('tbl_reservations', ['area' => $name],
					['shop_code' => $shopCode, 'area' => $old, 'status' => '待核销'])->execute();
				$tx->commit();
			} catch (\Throwable $e) {
				if ($tx->isActive) $tx->rollBack();
				return ['ok' => false, 'message' => '区域重命名失败'];
			}
			$this->writeOpLog($ctx['opNo'], '重命名桌台区域', $name,
				"「{$old}」→「{$name}」，该区域桌台已同步", '重要', $ctx['device'], $ctx['opName']);
			return ['ok' => true, 'message' => '区域已重命名', 'data' => ['id' => $id, 'name' => $name]];
		}

		return ['ok' => false, 'message' => '不支持的区域操作'];
	}


	/** 桌台列表数据（区域 + 状态 + 汇总 + 本店员工） */
	protected function tableListCore($shopCode)
	{
		$db = \Yii::$app->db;
		// 预约兜底：过期释放 + 今日进入窗口的预约占桌（幂等）
		$this->reservationSweep($shopCode);
		// 废弃桌台清理（T-01）：每次拉全量桌台图时先扫一遍，零菜品超时的自动释放
		$zombie = $this->zombieSweep($db, $shopCode);
		$rows = $db->createCommand(
			'SELECT Id, TableNo, Area, People, Status, Waiter, OrderedCount, ServedCount, Amount,
			        Duration, OrderId, MergeTo, CustomerName, ReservedTime, RemainingTime, Deposit,
			        TableType, Bookable, Enabled, ReservationId
			   FROM tbl_tables WHERE shop_code = :c ORDER BY Id ASC',
			[':c' => $shopCode])->queryAll();

		// 自愈：桌台 OrderId 指向的订单已不存在（订单被删但桌台未复位的历史脏数据）→
		// 否则桌台会成「幽灵占用」（显示用餐中 + 金额，点进去却查不到单）。直接复位为空闲。
		$refIds = [];
		foreach ($rows as $r) {
			$oid = (int)$r['OrderId'];
			if ($oid > 0) $refIds[$oid] = true;
		}
		if ($refIds) {
			$ids = array_keys($refIds);
			$ph = [];
			$b = [':c' => $shopCode];
			foreach ($ids as $i => $oid) { $ph[] = ':o' . $i; $b[':o' . $i] = $oid; }
			$alive = $db->createCommand(
				'SELECT Id FROM tbl_orders WHERE shop_code = :c AND Id IN (' . implode(',', $ph) . ')', $b
			)->queryColumn();
			$alive = array_map('intval', $alive);
			foreach ($rows as $i => $r) {
				$oid = (int)$r['OrderId'];
				if ($oid > 0 && !in_array($oid, $alive, true)) {
					$db->createCommand()->update('tbl_tables', [
						'Status' => '空闲', 'OrderedCount' => 0, 'ServedCount' => 0,
						'Amount' => 0, 'Duration' => 0, 'OrderId' => 0, 'MergeTo' => 0,
						'CustomerName' => '', 'ReservedTime' => '', 'RemainingTime' => '',
						'Deposit' => 0, 'ReservationId' => 0,
					], ['Id' => (int)$r['Id']])->execute();
					$rows[$i]['Status'] = '空闲';
					$rows[$i]['OrderedCount'] = 0;
					$rows[$i]['ServedCount'] = 0;
					$rows[$i]['Amount'] = 0;
					$rows[$i]['Duration'] = 0;
					$rows[$i]['OrderId'] = 0;
					$rows[$i]['MergeTo'] = 0;
					$rows[$i]['ReservationId'] = 0;
					$rows[$i]['CustomerName'] = '';
					$rows[$i]['ReservedTime'] = '';
					$rows[$i]['Deposit'] = 0;
				}
			}
		}

		// 本店在职员工（开台服务员下拉）
		$staff = [];
		foreach ($db->createCommand(
			'SELECT employee_no, name, role FROM tbl_cashiers WHERE shop_code = :c AND status = :s ORDER BY employee_no ASC',
			[':c' => $shopCode, ':s' => '正常'])->queryAll() as $p) {
			$staff[] = [
				'employeeNo' => (string)$p['employee_no'],
				'name'       => (string)$p['name'],
				'role'       => (string)$p['role'],
			];
		}

		$areas = [];
		$summary = ['idle' => 0, 'dining' => 0, 'reserved' => 0, 'cleaning' => 0, 'hold' => 0, 'disabled' => 0];

		// 挂单订单信息（OrderId → 挂单详情）
		$holdMap = [];
		foreach ($db->createCommand(
			'SELECT Id, HoldNo, HoldReason, HoldNote, HoldReminderAt FROM tbl_orders WHERE shop_code = :c AND HoldFlag = 1',
			[':c' => $shopCode])->queryAll() as $h) {
			$holdMap[(int)$h['Id']] = $h;
		}

		// 并台：桌台 Id → 桌号（从桌显示「已并 → X 号桌」），主桌统计组内桌数与合计金额
		$noById = [];
		$mergeCount = [];
		$mergeSum = [];
		foreach ($rows as $r) {
			$noById[(int)$r['Id']] = (string)$r['TableNo'];
			$mt = (int)($r['MergeTo'] ?? 0);
			if ($mt > 0) {
				$mergeCount[$mt] = ($mergeCount[$mt] ?? 0) + 1;
				$mergeSum[$mt] = round(($mergeSum[$mt] ?? 0) + (float)$r['Amount'], 2);
			}
		}

		// 当前预约详情（姓名/电话/人数/起止时间），用于三选一开台弹层
		$resvMap = [];
		$resvIds = [];
		foreach ($rows as $r) {
			$rid = (int)($r['ReservationId'] ?? 0);
			if ($rid > 0) $resvIds[$rid] = true;
		}
		if ($resvIds) {
			$ids = array_keys($resvIds);
			$ph = [];
			$b = [':c' => $shopCode];
			foreach ($ids as $i => $rid) { $ph[] = ':r' . $i; $b[':r' . $i] = $rid; }
			foreach ($db->createCommand(
				'SELECT id, customer_name, phone, guest_count, start_at, end_at, status, deposit_amount, deposit_no
				   FROM tbl_reservations WHERE shop_code = :c AND id IN (' . implode(',', $ph) . ')',
				$b)->queryAll() as $rv) {
				$resvMap[(int)$rv['id']] = $rv;
			}
		}

		$list = [];
		foreach ($rows as $r) {
			$state = (int)$r['Enabled'] === 0 ? 'disabled' : $this->tableState($r['Status']);
			$summary[$state]++;
			$area = trim((string)$r['Area']);
			if ($area === '') $area = '未分区';
			if (!in_array($area, $areas, true)) $areas[] = $area;
			$mergeTo = (int)($r['MergeTo'] ?? 0);
			$list[] = [
				'id'            => (int)$r['Id'],
				'tableNo'       => (string)$r['TableNo'],
				'area'          => $area,
				'people'        => (int)$r['People'],
				'state'         => $state,
				'stateText'     => $this->tableStateText($state),
				'waiter'        => trim((string)$r['Waiter']),
				'orderedCount'  => (int)$r['OrderedCount'],
				'servedCount'   => (int)$r['ServedCount'],
				'amount'        => round((float)$r['Amount'], 2),
				'duration'      => (int)$r['Duration'],
				'orderId'       => (int)$r['OrderId'],
				'mergeTo'       => $mergeTo,
				'mergeTableNo'  => $mergeTo > 0 ? ($noById[$mergeTo] ?? '') : '',
				'mergeCount'    => $mergeCount[(int)$r['Id']] ?? 0,
				'mergeAmount'   => round((float)$r['Amount'] + ($mergeSum[(int)$r['Id']] ?? 0), 2),
				'customerName'  => trim((string)$r['CustomerName']),
				'reservedTime'  => trim((string)$r['ReservedTime']),
				'remainingTime' => trim((string)$r['RemainingTime']),
				'deposit'       => round((float)$r['Deposit'], 2),
				'depositPaid'   => (float)$r['Deposit'] > 0,
				'tableType'     => trim((string)$r['TableType']) ?: '方桌',
				'bookable'      => (int)$r['Bookable'] === 1,
				'enabled'       => (int)$r['Enabled'] === 1,
				'reservationId' => (int)($r['ReservationId'] ?? 0),
				'reservation'   => (function () use ($r, $resvMap) {
					$rid = (int)($r['ReservationId'] ?? 0);
					$rv = $rid > 0 ? ($resvMap[$rid] ?? null) : null;
					if (!$rv) return null;
					return [
						'id'           => (int)$rv['id'],
						'depositNo'    => (string)$rv['deposit_no'],
						'customerName' => (string)$rv['customer_name'],
						'phone'        => (string)$rv['phone'],
						'guestCount'   => (int)$rv['guest_count'],
						'startAt'      => (string)($rv['start_at'] ?? ''),
						'endAt'        => (string)($rv['end_at'] ?? ''),
						'status'       => (string)$rv['status'],
						'depositAmount'=> round((float)$rv['deposit_amount'], 2),
					];
				})(),
			];
			// 挂单信息（挂单标记在订单上，桌台行补充展示 + 到时提醒）
			$hold = (int)$r['OrderId'] > 0 ? ($holdMap[(int)$r['OrderId']] ?? null) : null;
			if ($hold) {
				$list[count($list) - 1]['holdNo'] = (string)$hold['HoldNo'];
				$list[count($list) - 1]['holdReason'] = (string)$hold['HoldReason'];
				$list[count($list) - 1]['holdNote'] = (string)$hold['HoldNote'];
				$list[count($list) - 1]['holdDue'] = $hold['HoldReminderAt'] !== null && strtotime((string)$hold['HoldReminderAt']) <= time();
			}
		}
		return ['areas' => $areas, 'list' => $list, 'summary' => $summary, 'staff' => $staff, 'zombie' => $zombie];
	}


	/** 新增 / 编辑桌台（事务 + 数据库唯一键兜底） */
	protected function tableSaveCore($ctx, $data)
	{
		$id        = (int)($data['id'] ?? 0);
		$tableNo   = trim((string)($data['tableNo'] ?? ''));
		$area      = trim((string)($data['area'] ?? ''));
		$tableType = trim((string)($data['tableType'] ?? '方桌'));
		if (!in_array($tableType, ['方桌', '圆桌', '卡座', '包间'], true)) $tableType = '方桌';
		if ($tableNo === '' || $area === '') {
			return ['ok' => false, 'message' => '桌台编号和区域不能为空'];
		}
		if (mb_strlen($tableNo) > 100) return ['ok' => false, 'message' => '桌号不能超过 100 个字符'];
		if (mb_strlen($area) > 100) return ['ok' => false, 'message' => '区域名称不能超过 100 个字符'];

		$db = \Yii::$app->db;
		$shopCode = (string)$ctx['shopCode'];

		// 人数：0 / 100 / 非整数一律拒绝，不再静默 clamp。
		$people = null;
		if (array_key_exists('people', $data)) {
			$raw = $data['people'];
			if (is_int($raw)) {
				$people = $raw;
			} elseif (is_float($raw) && floor($raw) === $raw) {
				$people = (int)$raw;
			} elseif (is_string($raw) && preg_match('/^\d+$/', trim($raw))) {
				$people = (int)trim($raw);
			} else {
				return ['ok' => false, 'message' => '容纳人数必须为 1-99 的整数'];
			}
			if ($people < 1 || $people > 99) {
				return ['ok' => false, 'message' => '容纳人数必须为 1-99 的整数'];
			}
		}
		if ($people === null) {
			if ($id <= 0) {
				$people = 4;
			} else {
				$people = (int)$db->createCommand(
					'SELECT People FROM tbl_tables WHERE Id = :id AND shop_code = :c',
					[':id' => $id, ':c' => $shopCode])->queryScalar();
				if ($people < 1 || $people > 99) $people = 4;
			}
		}

		// 服务员：显式传 waiterNo 时解析姓名；空字符串表示清空。
		$waiterProvided = array_key_exists('waiterNo', $data);
		$waiterNo = $waiterProvided ? trim((string)$data['waiterNo']) : '';
		$waiter = '';
		if ($waiterProvided && $waiterNo !== '') {
			$waiter = (string)$db->createCommand(
				'SELECT name FROM tbl_cashiers WHERE shop_code = :c AND employee_no = :n AND status = :s LIMIT 1',
				[':c' => $shopCode, ':n' => $waiterNo, ':s' => '正常'])->queryScalar();
			if ($waiter === '') {
				return ['ok' => false, 'message' => '开台服务员不存在或已停用'];
			}
		}

		$tx = $db->beginTransaction();
		try {
			$row = null;
			if ($id > 0) {
				$row = $db->createCommand(
					'SELECT Id, Status, TableNo, Area, People, TableType, Bookable, Enabled, Waiter
					   FROM tbl_tables WHERE Id = :id AND shop_code = :c FOR UPDATE',
					[':id' => $id, ':c' => $shopCode])->queryOne();
				if (!$row) {
					$tx->rollBack();
					return ['ok' => false, 'message' => '桌台不存在'];
				}
			}

			$bookable = array_key_exists('bookable', $data)
				? (!empty($data['bookable']) ? 1 : 0)
				: ($row ? (int)$row['Bookable'] : 1);
			$enabled = array_key_exists('enabled', $data)
				? (!empty($data['enabled']) ? 1 : 0)
				: ($row ? (int)$row['Enabled'] : 1);

			if ($row) {
				$state = $this->tableState($row['Status']);
				$busy  = $state !== 'idle' && $state !== 'disabled';
				if ($busy && ($tableNo !== (string)$row['TableNo'] || $area !== (string)$row['Area'])) {
					$tx->rollBack();
					return ['ok' => false, 'message' => '桌台使用中不能修改桌号/区域，请先结账清台'];
				}
				if ($busy && $enabled === 0) {
					$tx->rollBack();
					return ['ok' => false, 'message' => '桌台使用中不能停用，请先结账清台'];
				}
				$this->tableAreaEnsure($db, $shopCode, $area);
				$attrs = [
					'People' => $people, 'TableType' => $tableType,
					'Bookable' => $bookable, 'Enabled' => $enabled,
				];
				if (!$busy) {
					$attrs['TableNo'] = $tableNo;
					$attrs['Area'] = $area;
					if ($enabled === 0) {
						$attrs['Status'] = '已停用';
					} elseif ((string)$row['Status'] === '已停用') {
						$attrs['Status'] = '空闲';
					}
				}
				if ($waiterProvided) {
					$attrs['Waiter'] = $waiter;
				}
				$db->createCommand()->update('tbl_tables', $attrs,
					['Id' => $id, 'shop_code' => $shopCode])->execute();
				if (!$busy && ($tableNo !== (string)$row['TableNo'] || $area !== (string)$row['Area'])) {
					$db->createCommand()->update('tbl_reservations',
						['table_no' => $tableNo, 'area' => $area],
						['shop_code' => $shopCode, 'table_id' => $id, 'status' => '待核销'])->execute();
				}
			} else {
				$this->tableAreaEnsure($db, $shopCode, $area);
				$db->createCommand()->insert('tbl_tables', [
					'shop_code' => $shopCode, 'TableNo' => $tableNo, 'Area' => $area,
					'People' => $people, 'TableType' => $tableType,
					'Bookable' => $bookable, 'Enabled' => $enabled,
					'Status' => $enabled === 1 ? '空闲' : '已停用',
					'Waiter' => $waiter,
				])->execute();
				$id = (int)$db->getLastInsertID();
			}
			$tx->commit();
		} catch (\yii\db\IntegrityException $e) {
			if ($tx->isActive) $tx->rollBack();
			return ['ok' => false, 'message' => "该区域已存在桌台「{$tableNo}」"];
		} catch (\Throwable $e) {
			if ($tx->isActive) $tx->rollBack();
			return ['ok' => false, 'message' => '桌台保存失败：' . $e->getMessage()];
		}

		$this->writeOpLog($ctx['opNo'], $id > 0 ? '编辑桌台' : '添加桌台',
			"{$area}-{$tableNo}", "{$people} 人桌 · {$tableType}" . (empty($enabled) ? ' · 已停用' : ''),
			'', $ctx['device'], $ctx['opName']);
		return [
			'ok' => true,
			'message' => $row ? '桌台已更新' : '桌台已添加',
			'data' => ['id' => $id, 'tableNo' => $tableNo, 'area' => $area, 'people' => $people],
		];
	}


	/** 预约出参（开台三选一弹层使用） */
	private function tableReservationPayload($rv, $tableRow = null)
	{
		if (!$rv) return null;
		return [
			'id'           => (int)$rv['id'],
			'depositNo'    => (string)$rv['deposit_no'],
			'customerName' => (string)$rv['customer_name'],
			'phone'        => (string)$rv['phone'],
			'guestCount'   => (int)$rv['guest_count'],
			'startAt'      => (string)($rv['start_at'] ?? ''),
			'endAt'        => (string)($rv['end_at'] ?? ''),
			'bookDate'     => (string)($rv['book_date'] ?? ''),
			'bookTime'     => (string)($rv['book_time'] ?? ''),
			'depositAmount'=> round((float)$rv['deposit_amount'], 2),
			'status'       => (string)$rv['status'],
			'statusCode'   => $this->reservationStatusCode($rv['status']),
			'tableId'      => (int)($rv['table_id'] ?? 0),
			'tableNo'      => (string)($rv['table_no'] ?? ''),
			'area'         => (string)($rv['area'] ?? ''),
			'remark'       => (string)($rv['remark'] ?? ''),
			'orderId'      => (int)($rv['order_id'] ?? 0),
		];
	}


	/** 查找桌台当前待核销预约（优先 ReservationId，其次同日待核销兜底） */
	private function findActiveTableReservation($db, $shopCode, $tableId, $now = null)
	{
		$now = $now !== null && $now !== '' ? $now : $this->shanghaiNow();
		$row = $db->createCommand(
			"SELECT * FROM tbl_reservations
			  WHERE shop_code = :c AND table_id = :t AND status = '待核销'
			    AND (start_at IS NULL OR start_at <= DATE_ADD(:now, INTERVAL 2 HOUR))
			    AND (end_at IS NULL OR end_at > :now2)
			  ORDER BY start_at ASC, id ASC LIMIT 1",
			[':c' => $shopCode, ':t' => $tableId, ':now' => $now, ':now2' => $now])->queryOne();
		return $row ?: null;
	}


	/** 释放桌台上的预约占用（仅当桌台仍由该预约占用且无订单） */
	private function releaseTableReservationLocked($db, $shopCode, $reservationId)
	{
		return (int)$db->createCommand(
			"UPDATE tbl_tables
			    SET Status='空闲', ReservationId=0, CustomerName='', ReservedTime='',
			        RemainingTime='', Deposit=0
			  WHERE shop_code=:c AND ReservationId=:r AND Status='已预订' AND OrderId=0",
			[':c' => $shopCode, ':r' => $reservationId])->execute();
	}


	/**
	 * 取消预约（调用方必须已持有桌台/预约行锁并开启事务）。
	 * 仅把待核销预约置为已退，并处理“转门店储值”；桌台释放由调用方执行。
	 *
	 * @return array{ok:bool,message:string,memberTip:string}
	 */
	private function cancelReservationLocked($db, $resv, $ctx, $reason, $remark, $depositDest = '', $releaseReason = '预约取消')
	{
		$shop = (string)$resv['shop_code'];
		$amount = round((float)$resv['deposit_amount'], 2);
		$dest = trim((string)$depositDest);
		// 已收订金必须显式给出三种去向之一；空字符串不再视为默认退款/没收。
		if ($amount > 0 && !in_array($dest, ['原路退回', '转门店储值', '违约金没收'], true)) {
			return [
				'ok' => false,
				'message' => $dest === '' ? '已收定金的预约必须指定定金去向' : '定金去向不正确',
				'memberTip' => '',
			];
		}

		$memberTip = '';
		if ($amount > 0 && $dest === '转门店储值') {
			$digits = preg_replace('/\D/', '', (string)$resv['phone']);
			$m = $db->createCommand(
				'SELECT id, name, phone, balance FROM tbl_members WHERE shop_code = :c AND phone = :p LIMIT 1',
				[':c' => $shop, ':p' => (string)$resv['phone']])->queryOne();
			if (!$m && $digits !== (string)$resv['phone']) {
				$m = $db->createCommand(
					'SELECT id, name, phone, balance FROM tbl_members WHERE shop_code = :c AND phone = :p LIMIT 1',
					[':c' => $shop, ':p' => $digits])->queryOne();
			}
			if (!$m && strlen($digits) >= 4) {
				$m = $db->createCommand(
					"SELECT id, name, phone, balance FROM tbl_members WHERE shop_code = :c AND phone LIKE :p ORDER BY id ASC LIMIT 1",
					[':c' => $shop, ':p' => '%' . substr($digits, -4)])->queryOne();
			}
			if (!$m) {
				return ['ok' => false, 'message' => '未找到手机号 ' . $resv['phone'] . ' 对应的会员，无法转门店储值', 'memberTip' => ''];
			}
			$db->createCommand(
				'UPDATE tbl_members SET balance = balance + :a, updated_at = :t WHERE id = :i',
				[':a' => $amount, ':t' => date('Y-m-d H:i:s'), ':i' => (int)$m['id']])->execute();
			$db->createCommand()->insert('tbl_member_logs', [
				'member_id' => (int)$m['id'],
				'type' => '储值',
				'title' => '预订定金转储值',
				'amount' => $amount,
				'pay_method' => '订金转储值',
				'points_change' => 0,
				'status' => '已完成',
				'remark' => '预订 ' . $resv['deposit_no'] . '（' . $resv['table_no'] . '）取消，定金转入储值余额',
				'created_at' => date('Y-m-d H:i:s'),
			])->execute();
			$memberTip = '已转入会员「' . $m['name'] . '（' . $m['phone'] . '）」储值余额';
		}

		$now = $this->shanghaiNow();
		$n = (int)$db->createCommand(
			"UPDATE tbl_reservations
			    SET status='已退', deposit_dest=:d, cancel_reason=:r, cancel_remark=:m,
			        canceled_at=:now, canceled_by=:by, release_reason=:rr, released_at=:now2
			  WHERE id=:i AND shop_code=:c AND status='待核销'",
			[
				':d' => $amount > 0 ? $dest : '',
				':r' => mb_substr((string)$reason, 0, 20),
				':m' => mb_substr((string)$remark, 0, 200),
				':now' => $now,
				':by' => (string)$ctx['opName'],
				':rr' => mb_substr((string)$releaseReason, 0, 100),
				':now2' => $now,
				':i' => (int)$resv['id'],
				':c' => $shop,
			])->execute();
		if ($n !== 1) {
			return ['ok' => false, 'message' => '预约状态已变化，请刷新后重试', 'memberTip' => ''];
		}
		return ['ok' => true, 'message' => '预约已取消', 'memberTip' => $memberTip];
	}


	/**
	 * 散客占用预约桌前的订金去向校验。
	 * 已收订金必须由请求显式指定「原路退回 / 转门店储值 / 违约金没收」之一；
	 * 订金为 0 时保持原行为（不要求去向，也不保存空字符串以外的值）。
	 *
	 * @return array{ok:bool,dest:string,message:string}
	 */
	private function walkInDepositDest($resv, $data)
	{
		$amount = round((float)$resv['deposit_amount'], 2);
		$dest = trim((string)($data['depositDest'] ?? ''));
		if ($amount > 0 && !in_array($dest, ['原路退回', '转门店储值', '违约金没收'], true)) {
			return [
				'ok' => false,
				'dest' => '',
				'message' => $dest === '' ? '已收定金的预约必须指定定金去向' : '定金去向不正确',
			];
		}
		return ['ok' => true, 'dest' => $amount > 0 ? $dest : '', 'message' => ''];
	}


	/**
	 * 开台（支持预约客人 / 散客 / 取消预约三选一）。
	 * 并发：全程持有 tbl_tables 行锁；预约开台再锁 tbl_reservations，
	 * 与过期/取消使用相同锁顺序，重复开台/过期竞态只会有一个成功。
	 */
	protected function tableOpenCore($ctx, $data, $clientActionId = '', $payloadHash = '')
	{
		$db = \Yii::$app->db;
		$shopCode = (string)$ctx['shopCode'];
		$id = (int)($data['tableId'] ?? 0);
		$mode = trim((string)($data['mode'] ?? ''));
		if (!in_array($mode, ['', 'reservation', 'walkin', 'cancel'], true)) {
			return ['ok' => false, 'message' => '开台方式不正确'];
		}

		// 人数：缺省/空串表示用桌台或预约人数；显式值只允许 1-99 的整数。
		$people = 0;
		if (array_key_exists('people', $data) && $data['people'] !== '' && $data['people'] !== null) {
			$raw = $data['people'];
			if (is_int($raw)) $people = $raw;
			elseif (is_float($raw) && floor($raw) === $raw) $people = (int)$raw;
			elseif (is_string($raw) && preg_match('/^\d+$/', trim($raw))) $people = (int)trim($raw);
			else return ['ok' => false, 'message' => '用餐人数必须为 1-99 的整数'];
			if ($people < 1 || $people > 99) return ['ok' => false, 'message' => '用餐人数必须为 1-99 的整数'];
		}

		$tx = $db->beginTransaction();
		try {
			$row = $db->createCommand(
				'SELECT * FROM tbl_tables WHERE Id = :id AND shop_code = :c FOR UPDATE',
				[':id' => $id, ':c' => $shopCode])->queryOne();
			if (!$row) {
				$tx->rollBack();
				return ['ok' => false, 'message' => '桌台不存在'];
			}
			$state = (int)$row['Enabled'] === 0 ? 'disabled' : $this->tableState($row['Status']);
			if ($state === 'disabled') {
				$tx->rollBack();
				return ['ok' => false, 'message' => '桌台已停用，请先在桌台管理中启用'];
			}

			$resv = null;
			if ($state === 'reserved') {
				// 先锁桌台，再锁预约；与过期任务锁顺序一致。
				$resvId = (int)($row['ReservationId'] ?? 0);
				if ($resvId > 0) {
					$resv = $db->createCommand(
						'SELECT * FROM tbl_reservations WHERE id = :i AND shop_code = :c FOR UPDATE',
						[':i' => $resvId, ':c' => $shopCode])->queryOne();
				}
				if (!$resv) {
					$resv = $this->findActiveTableReservation($db, $shopCode, $id);
					if ($resv) {
						$resv = $db->createCommand(
							'SELECT * FROM tbl_reservations WHERE id = :i AND shop_code = :c FOR UPDATE',
							[':i' => (int)$resv['id'], ':c' => $shopCode])->queryOne();
					}
				}
				if ($mode === '') {
					$tx->rollBack();
					return [
						'ok' => false,
						'message' => '该桌有预约，请选择「预约客人 / 散客 / 取消预约」',
						'requiresChoice' => true,
						'data' => ['reservation' => $this->tableReservationPayload($resv)],
					];
				}
				if ($resv && (string)$resv['status'] !== '待核销') {
					$tx->rollBack();
					return ['ok' => false, 'message' => '该预约已' . (string)$resv['status'] . '，不能开台'];
				}
				if ($mode === 'cancel') {
					if ($resv) {
						$reason = mb_substr(trim((string)($data['cancelReason'] ?? '')), 0, 20) ?: '门店取消';
						$remark = mb_substr(trim((string)($data['cancelRemark'] ?? '')), 0, 200);
						$dest = trim((string)($data['depositDest'] ?? ''));
						$amount = round((float)$resv['deposit_amount'], 2);
						if ($amount > 0 && !in_array($dest, ['原路退回', '转门店储值', '违约金没收'], true)) {
							$tx->rollBack();
							return ['ok' => false, 'message' => '已收定金的预约必须指定定金去向'];
						}
						$cancelled = $this->cancelReservationLocked($db, $resv, $ctx, $reason, $remark, $dest, '到店取消');
						if (empty($cancelled['ok'])) {
							$tx->rollBack();
							return ['ok' => false, 'message' => (string)($cancelled['message'] ?? '预约状态已变化，请刷新后重试')];
						}
					}
					if ($resv) {
						$this->releaseTableReservationLocked($db, $shopCode, (int)$resv['id']);
					} else {
						$db->createCommand()->update('tbl_tables', [
							'Status' => '空闲', 'ReservationId' => 0, 'CustomerName' => '',
							'ReservedTime' => '', 'RemainingTime' => '', 'Deposit' => 0,
						], ['Id' => $id, 'shop_code' => $shopCode])->execute();
					}
					$tx->commit();
					$this->writeOpLog($ctx['opNo'], '取消预约',
						(string)($resv['deposit_no'] ?? ($row['Area'] . '-' . $row['TableNo'])),
						'取消「' . (string)($resv['customer_name'] ?? $row['CustomerName']) . '」的预约',
						'重要', $ctx['device'], $ctx['opName']);
					return ['ok' => true, 'message' => '预约已取消', 'data' => ['cancelled' => true]];
				}
				if ($mode === 'walkin') {
					if ($resv) {
						// 已收订金必须在任何写入前给出明确去向，避免资金去向被静默丢弃。
						$destCheck = $this->walkInDepositDest($resv, $data);
						if (empty($destCheck['ok'])) {
							$tx->rollBack();
							return ['ok' => false, 'message' => (string)$destCheck['message']];
						}
						$cancelled = $this->cancelReservationLocked(
							$db, $resv, $ctx, '散客占用', '散客占用预约桌，系统自动取消原预约',
							(string)$destCheck['dest'], '散客占用'
						);
						if (empty($cancelled['ok'])) {
							$tx->rollBack();
							return ['ok' => false, 'message' => (string)($cancelled['message'] ?? '预约状态已变化，请刷新后重试')];
						}
						$this->releaseTableReservationLocked($db, $shopCode, (int)$resv['id']);
					}
				} elseif ($mode === 'reservation') {
					if (!$resv) {
						$tx->rollBack();
						return ['ok' => false, 'message' => '该桌没有有效预约'];
					}
					$now = $this->shanghaiNow();
					if ($resv['end_at'] !== null && (string)$resv['end_at'] <= $now) {
						$tx->rollBack();
						return ['ok' => false, 'message' => '预约已过期，不能按预约开台'];
					}
				}
			} elseif ($state === 'idle') {
				if ($mode === 'cancel') {
					$tx->rollBack();
					return ['ok' => false, 'message' => '该桌没有可取消的预约'];
				}
				// 查询兜底尚未占桌，但已进入 2 小时窗口的预约也要 fail closed：
				// 普通开台必须由店员明确选择预约客人/散客，不能让 H5 静默跳过预约。
				$active = $this->findActiveTableReservation($db, $shopCode, $id);
				if ($active) {
					$active = $db->createCommand(
						'SELECT * FROM tbl_reservations WHERE id = :i AND shop_code = :c FOR UPDATE',
						[':i' => (int)$active['id'], ':c' => $shopCode])->queryOne();
				}
				if ($mode === 'reservation') {
					$resv = $active;
					if (!$resv) {
						$tx->rollBack();
						return ['ok' => false, 'message' => '该桌没有有效预约'];
					}
					$now = $this->shanghaiNow();
					if ((string)$resv['status'] !== '待核销' || ($resv['end_at'] !== null && (string)$resv['end_at'] <= $now)) {
						$tx->rollBack();
						return ['ok' => false, 'message' => '预约已失效，不能按预约开台'];
					}
				} elseif ($active) {
					if ($mode === 'walkin') {
						// 查询兜底命中的预约同样可能有订金，必须在写入前明确去向。
						$destCheck = $this->walkInDepositDest($active, $data);
						if (empty($destCheck['ok'])) {
							$tx->rollBack();
							return ['ok' => false, 'message' => (string)$destCheck['message']];
						}
						$cancelled = $this->cancelReservationLocked(
							$db, $active, $ctx, '散客占用', '散客占用预约桌，系统自动取消原预约',
							(string)$destCheck['dest'], '散客占用'
						);
						if (empty($cancelled['ok'])) {
							$tx->rollBack();
							return ['ok' => false, 'message' => (string)($cancelled['message'] ?? '预约取消失败')];
						}
					} else {
						$tx->rollBack();
						return [
							'ok' => false,
							'message' => '该桌有预约，请选择「预约客人 / 散客 / 取消预约」',
							'requiresChoice' => true,
							'data' => ['reservation' => $this->tableReservationPayload($active)],
						];
					}
				} elseif ($mode === 'walkin') {
					// 无预约的空闲桌按普通散客开台。
				}
			} else {
				$tx->rollBack();
				return ['ok' => false, 'message' => '桌台当前不是空闲状态'];
			}

			if ($mode === 'reservation' && $resv && (string)$resv['status'] !== '待核销') {
				$tx->rollBack();
				return ['ok' => false, 'message' => '该预约已' . (string)$resv['status'] . '，不能开台'];
			}

			if ($people < 1) {
				$people = $resv && (int)$resv['guest_count'] > 0
					? (int)$resv['guest_count']
					: max(1, (int)$row['People']);
			}
			if ($people > 99) $people = 99;

			$orderRemark = '';
			$reservationDeposit = 0.0;
			if ($resv && $mode === 'reservation') {
				$reservationDeposit = round((float)$resv['deposit_amount'], 2);
				// M5-R1 P2：订单备注不写预约原始手机号（也不再写脱敏号）；
				// 手机号只由受登录保护的 waiter-reservation-detail 按脱敏规则返回。
				$orderRemark = '预约开台 ' . (string)$resv['deposit_no']
					. ' · ' . (string)$resv['customer_name'];
				if ($reservationDeposit > 0) $orderRemark .= ' · 订金 ¥' . number_format($reservationDeposit, 2);
				$orderRemark = mb_substr($orderRemark, 0, 200);
			}

			$db->createCommand()->insert('tbl_orders', [
				'shop_code' => $shopCode,
				'OrderNo'   => date('YmdHis') . mt_rand(100, 999),
				'TableNo'   => (string)$row['TableNo'],
				'ReservationId' => $resv && $mode === 'reservation' ? (int)$resv['id'] : 0,
				'ReservationDeposit' => $reservationDeposit,
				'People'    => $people,
				'Status'    => '进行中',
				'Time'      => date('Y-m-d H:i:s'),
				'Waiter'    => trim((string)$row['Waiter']) !== '' ? (string)$row['Waiter'] : $ctx['opName'],
				'Amount'    => 0, 'Subtotal' => 0, 'Discount' => 0,
				'ItemCount' => 0, 'QtyCount' => 0, 'Dishes' => '[]',
				'Remark'    => $orderRemark,
			])->execute();
			$orderId = (int)$db->getLastInsertID();

			$tableUpd = $db->createCommand()->update('tbl_tables', [
				'Status' => '用餐中', 'People' => $people,
				'OrderedCount' => 0, 'ServedCount' => 0, 'Amount' => 0, 'Duration' => 0,
				'OrderId' => $orderId, 'MergeTo' => 0,
				'CustomerName' => $resv && $mode === 'reservation' ? (string)$resv['customer_name'] : '',
				'ReservedTime' => $resv && $mode === 'reservation' ? (string)$resv['book_time'] : '',
				'RemainingTime' => '', 'Deposit' => $reservationDeposit, 'ReservationId' => 0,
			], ['Id' => $id, 'shop_code' => $shopCode]);
			$tableUpd->execute();

			if ($resv && $mode === 'reservation') {
				// 条件更新：只有仍为待核销时才核销；过期/取消竞态会在这里 fail closed。
				$verified = (int)$db->createCommand(
					"UPDATE tbl_reservations
					    SET status='已核销', verified_at=:now, verified_by=:by,
					        order_id=:oid, release_reason=''
					  WHERE id=:i AND shop_code=:c AND status='待核销'",
					[
						':now' => $this->shanghaiNow(),
						':by' => (string)$ctx['opName'],
						':oid' => $orderId,
						':i' => (int)$resv['id'],
						':c' => $shopCode,
					])->execute();
				if ($verified !== 1) {
					$tx->rollBack();
					return ['ok' => false, 'message' => '预约状态已变化，请刷新后重试'];
				}
			}

			$out = [
				'orderId' => $orderId,
				'tableId' => $id,
				'tableNo' => (string)$row['TableNo'],
				'area' => (string)$row['Area'],
				'people' => $people,
				'reservationId' => $resv && $mode === 'reservation' ? (int)$resv['id'] : 0,
			];
			if ($resv && $mode === 'reservation') {
				$out['reservation'] = $this->tableReservationPayload($resv);
				$out['reservation']['phone'] = $this->waiterMaskPhone((string)($resv['phone'] ?? ''));
				$out['reservation']['status'] = '已核销';
				$out['reservation']['statusCode'] = 'verified';
				$out['reservation']['orderId'] = $orderId;
			}
			// B5-13：同一 clientActionId 的开台/预约开台/取消预约走统一幂等记录，
			// 与订单/桌台/预约状态写入同一事务；网络重试返回首次结果，不重复建单。
			if ($clientActionId !== '') {
				$snapOut = $out;
				$orderKey = $this->orderKeyEnsure($orderId);
				if ($orderKey !== '') $snapOut['orderKey'] = $orderKey;
				$this->clientActionRecord($db, $shopCode, $clientActionId, 'table-open', $payloadHash, [
					'success' => true, 'message' => '已开台', 'data' => $snapOut,
				]);
			}
			$tx->commit();
			$this->writeOpLog($ctx['opNo'], $mode === 'reservation' ? '预约开台' : '桌台开台',
				"{$row['Area']}-{$row['TableNo']}",
				"{$people} 位 · 单号 {$orderId}" . ($resv && $mode === 'reservation' ? ' · 预约 ' . $resv['deposit_no'] : ''),
				'', $ctx['device'], $ctx['opName']);

			return ['ok' => true, 'message' => '已开台', 'data' => $out];
		} catch (\Throwable $e) {
			if ($tx->isActive) $tx->rollBack();
			if (strpos($e->getMessage(), 'E_ACTION_IN_FLIGHT') !== false) {
				return ['ok' => false, 'inFlight' => true, 'message' => '请求处理中，请稍后重试'];
			}
			return ['ok' => false, 'message' => '开台失败：' . $e->getMessage()];
		}
	}


	/** 清台 / 取消预订（取消时同步关闭预约，保留历史与订金记录） */
	protected function tableCleanCore($ctx, $data)
	{
		$db = \Yii::$app->db;
		$shopCode = (string)$ctx['shopCode'];
		$id = (int)($data['tableId'] ?? 0);

		$tx = $db->beginTransaction();
		try {
			$row = $db->createCommand(
				'SELECT * FROM tbl_tables WHERE Id = :id AND shop_code = :c FOR UPDATE',
				[':id' => $id, ':c' => $shopCode])->queryOne();
			if (!$row) {
				$tx->rollBack();
				return ['ok' => false, 'message' => '桌台不存在'];
			}
			$state = $this->tableState($row['Status']);
			if ($state !== 'cleaning' && $state !== 'reserved') {
				$tx->rollBack();
				return ['ok' => false, 'message' => '只有「待清台 / 已预订」的桌台可以执行此操作'];
			}

			$isCancel = $state === 'reserved';
			$memberTip = '';
			if ($isCancel) {
				$resv = null;
				$rid = (int)($row['ReservationId'] ?? 0);
				if ($rid > 0) {
					$resv = $db->createCommand(
						'SELECT * FROM tbl_reservations WHERE id = :i AND shop_code = :c FOR UPDATE',
						[':i' => $rid, ':c' => $shopCode])->queryOne();
				}
				if (!$resv) {
					$resv = $this->findActiveTableReservation($db, $shopCode, $id);
					if ($resv) {
						$resv = $db->createCommand(
							'SELECT * FROM tbl_reservations WHERE id = :i AND shop_code = :c FOR UPDATE',
							[':i' => (int)$resv['id'], ':c' => $shopCode])->queryOne();
					}
				}
				if ($resv) {
					if ((string)$resv['status'] !== '待核销') {
						$tx->rollBack();
						return ['ok' => false, 'message' => '该预约已' . (string)$resv['status'] . '，请刷新后重试'];
					}
					$reason = mb_substr(trim((string)($data['cancelReason'] ?? '')), 0, 20) ?: '门店取消';
					$remark = mb_substr(trim((string)($data['cancelRemark'] ?? '')), 0, 200);
					$dest = trim((string)($data['depositDest'] ?? ''));
					$amount = round((float)$resv['deposit_amount'], 2);
					if ($amount > 0 && !in_array($dest, ['原路退回', '转门店储值', '违约金没收'], true)) {
						$tx->rollBack();
						return ['ok' => false, 'message' => '已收定金的预约必须指定定金去向'];
					}
					$cancelled = $this->cancelReservationLocked(
						$db, $resv, $ctx, $reason, $remark, $dest, '取消预约'
					);
					if (empty($cancelled['ok'])) {
						$tx->rollBack();
						return ['ok' => false, 'message' => (string)($cancelled['message'] ?? '预约取消失败')];
					}
					$memberTip = (string)($cancelled['memberTip'] ?? '');
				}

				$db->createCommand()->update('tbl_tables', [
					'Status' => '空闲', 'Waiter' => '', 'OrderedCount' => 0, 'ServedCount' => 0,
					'Amount' => 0, 'Duration' => 0, 'OrderId' => 0, 'MergeTo' => 0,
					'CustomerName' => '', 'ReservedTime' => '', 'RemainingTime' => '',
					'Deposit' => 0, 'ReservationId' => 0,
				], ['Id' => $id, 'shop_code' => $shopCode])->execute();
			} else {
				$db->createCommand()->update('tbl_tables', [
					'Status' => '空闲', 'Waiter' => '', 'OrderedCount' => 0, 'ServedCount' => 0,
					'Amount' => 0, 'Duration' => 0, 'OrderId' => 0, 'MergeTo' => 0,
					'CustomerName' => '', 'ReservedTime' => '', 'RemainingTime' => '',
					'Deposit' => 0, 'ReservationId' => 0,
				], ['Id' => $id, 'shop_code' => $shopCode])->execute();
			}
			$tx->commit();
		} catch (\Throwable $e) {
			if ($tx->isActive) $tx->rollBack();
			return ['ok' => false, 'message' => '操作失败：' . $e->getMessage()];
		}

		$this->writeOpLog($ctx['opNo'], $isCancel ? '取消预订' : '桌台清台',
			"{$row['Area']}-{$row['TableNo']}",
			$isCancel ? "取消「{$row['CustomerName']}」的预订" : '已恢复空闲',
			'重要', $ctx['device'], $ctx['opName']);
		return ['ok' => true, 'message' => $isCancel ? '预订已取消' : '已清台',
			'data' => ['memberTip' => $memberTip ?? '']];
	}


	/**
	 * 撤台（手动作废进行中的订单并释放桌台）
	 * 与「清台」不同：清台只认「待清台/已预订」，撤台用于进行中订单整单作废
	 * （客人走了 / 开错台 / 重复开台），并台组会一起作废。
	 * 路由：index.php?r=tblgoods/table-order-cancel
	 * 入参：{ orderId? | tableId?, reason? }
	 */
	private function tableOrderCancelCore($ctx, $data)
	{
		$db = \Yii::$app->db;
		$shopCode = (string)$ctx['shopCode'];
		$orderId = (int)($data['orderId'] ?? 0);
		$tableId = (int)($data['tableId'] ?? 0);
		$reason  = trim((string)($data['reason'] ?? ''));

		// 操作员必须可识别：撤单审计要记录实际操作员工与角色
		$opNo = trim((string)($ctx['opNo'] ?? ''));
		$op = $opNo !== '' ? $this->findCashier($opNo, $shopCode) : null;
		if (!$op) {
			return ['ok' => false, 'code' => 'E_CANCEL_OPERATOR_REQUIRED',
				'message' => '未识别到操作员，请重新登录'];
		}

		// 撤单原因必须由用户真实填写，禁止固定默认值
		$reasonLen = mb_strlen($reason);
		if ($reasonLen < 2 || $reasonLen > 100) {
			return ['ok' => false, 'code' => 'E_CANCEL_REASON_REQUIRED',
				'message' => '请填写 2-100 字的撤单原因'];
		}

		// 门店设置：撤台/撤单是否需要密码（缺省开启）
		// 2026-11-20 客户要求：开启后所有角色（含店长/管理员/老板）都必须验密，
		// 旧的「管理层免密」约定不再适用；未设置密码的账号由 checkReturnPassword 拒绝。
		$pos = $this->posSettings($shopCode);
		$requirePwd = !array_key_exists('cancelRequirePassword', $pos['cashier'] ?? [])
			? true : (bool)$pos['cashier']['cancelRequirePassword'];
		$role = (string)$op->role;
		$pwdRequired = $requirePwd;
		$pwdVerified = false;
		if ($pwdRequired) {
			$state = $this->checkReturnPassword($op, (string)($data['cancelPassword'] ?? ''), true);
			if ($state !== true) {
				$map = [
					'NO_RETURN_PWD'   => ['E_CANCEL_PASSWORD_NOT_SET',
						'该账号尚未设置退菜/撤单密码，请让店长在员工账号中设置'],
					'NEED_RETURN_PWD' => ['E_CANCEL_PASSWORD_REQUIRED',
						'撤单需要输入退菜/撤单密码'],
					'BAD_RETURN_PWD'  => ['E_CANCEL_PASSWORD_INVALID',
						'撤单密码不正确'],
				];
				$hit = $map[$state] ?? ['E_CANCEL_PASSWORD_INVALID', '撤单未授权'];
				return ['ok' => false, 'code' => $hit[0], 'message' => $hit[1]];
			}
			$pwdVerified = true;
		}

		if ($orderId <= 0 && $tableId > 0) {
			$row = $db->createCommand('SELECT OrderId FROM tbl_tables WHERE Id = :id AND shop_code = :c',
				[':id' => $tableId, ':c' => $shopCode])->queryOne();
			$orderId = $row ? (int)$row['OrderId'] : 0;
		}
		if ($orderId <= 0) {
			return ['ok' => false, 'code' => 'E_ORDER_NOT_FOUND', 'message' => '该桌台没有进行中的订单'];
		}

		try {
			$svc = new \app\services\order\OrderReversalService(
				$db, $shopCode, $opNo, (string)$op->name,
				(string)$ctx['device'], 'pos', $this->requestLocale());
			$resp = $svc->cancelOrder(
				$orderId,
				$tableId,
				$reason,
				trim((string)($data['clientActionId'] ?? '')),
				hash('sha256', (string)\Yii::$app->request->getRawBody()),
				[
					'operator_role'     => $role,
					'password_required' => $pwdRequired,
					'password_verified' => $pwdVerified,
					'request_ip'        => (string)\Yii::$app->request->userIP,
				]
			);
			return [
				'ok' => !empty($resp['success']),
				'message' => (string)($resp['message'] ?? ''),
				'data' => (array)($resp['data'] ?? []),
			];
		} catch (\app\services\order\ReversalException $e) {
			return ['ok' => false, 'message' => $e->getMessage(), 'code' => $e->errorCode()];
		}
	}


	/** 宽松时间格式：9:30 / 09:30 / 09:30:00 → 09:30；非法返回 null */
	private function normalizeHm($value)
	{
		$value = trim((string)$value);
		if (!preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $value, $m)) return null;
		$h = (int)$m[1];
		$min = (int)$m[2];
		if ($h < 0 || $h > 23 || $min < 0 || $min > 59) return null;
		return sprintf('%02d:%02d', $h, $min);
	}


	/**
	 * 新增预约（B5-07 统一入口）。
	 *
	 * - 必填：customerName / tableId / 日期 / 开始时间 / 结束时间
	 * - 兼容旧调用：tableReserveCore 只传 reservedTime 时默认 2 小时；
	 *   未传日期时按今天，若开始时间已过则顺延到明天（旧行为）
	 * - 重叠校验在门店+桌台命名锁内执行，避免并发创建同一时段
	 */
	protected function reservationCreateCore($ctx, $data, $requirePhone = false, $requirePayMethod = false)
	{
		$db = \Yii::$app->db;
		$shopCode = (string)$ctx['shopCode'];
		$tableId = (int)($data['tableId'] ?? 0);
		$name = trim((string)($data['customerName'] ?? ''));
		$phone = preg_replace('/[\s\-]/', '', trim((string)($data['phone'] ?? '')));
		if ($name === '') return ['ok' => false, 'message' => '请填写客户姓名'];
		if ($requirePhone && $phone === '') return ['ok' => false, 'message' => '请填写联系电话'];
		if ($phone !== '' && !preg_match('/^[0-9+]{5,20}$/', $phone)) {
			return ['ok' => false, 'message' => '联系电话格式不正确'];
		}

		$startTimeRaw = $data['startTime'] ?? ($data['reservedTime'] ?? ($data['bookTime'] ?? ''));
		$startTime = $this->normalizeHm($startTimeRaw);
		if ($startTime === null) return ['ok' => false, 'message' => '请填写合法的开始时间（HH:MM）'];

		$dateProvided = trim((string)($data['bookDate'] ?? '')) !== '';
		if ($requirePhone && !$dateProvided) {
			return ['ok' => false, 'message' => '请选择预约日期'];
		}
		$bookDate = $dateProvided ? trim((string)$data['bookDate']) : substr($this->shanghaiNow(), 0, 10);
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $bookDate)) {
			return ['ok' => false, 'message' => '请选择合法的预约日期'];
		}
		$startAt = $this->parseShanghaiDateTime($bookDate, $startTime);
		if (!$startAt) return ['ok' => false, 'message' => '请选择合法的预约日期'];

		$now = new \DateTimeImmutable($this->shanghaiNow(), new \DateTimeZone(\app\services\reservation\ReservationExpiryService::TIMEZONE));
		if (!$dateProvided && $startAt <= $now) {
			$startAt = $startAt->modify('+1 day');
		}

		$endTimeRaw = $data['endTime'] ?? '';
		if (trim((string)$endTimeRaw) !== '') {
			$endTime = $this->normalizeHm($endTimeRaw);
			if ($endTime === null) return ['ok' => false, 'message' => '请填写合法的结束时间（HH:MM）'];
			$endAt = $this->parseShanghaiDateTime($startAt->format('Y-m-d'), $endTime);
			if (!$endAt) return ['ok' => false, 'message' => '结束时间格式不正确'];
		} elseif ($requirePhone) {
			return ['ok' => false, 'message' => '请填写结束时间'];
		} else {
			// 旧客户端只传 reservedTime：默认 2 小时，保持兼容。
			$endAt = $startAt->modify('+2 hours');
		}
		if ($endAt <= $startAt) {
			return ['ok' => false, 'message' => '结束时间必须晚于开始时间'];
		}

		$table = $db->createCommand(
			'SELECT Id, TableNo, Area, People, Bookable, Enabled, Status, OrderId
			   FROM tbl_tables WHERE Id = :i AND shop_code = :c',
			[':i' => $tableId, ':c' => $shopCode])->queryOne();
		if (!$table) return ['ok' => false, 'message' => '请选择有效的桌台'];
		if ((int)$table['Enabled'] === 0) return ['ok' => false, 'message' => '桌台已停用，请先在桌台管理中启用'];
		if ((int)$table['Bookable'] === 0) {
			return ['ok' => false, 'message' => '该桌台已关闭预订，请先在桌台管理中开启「可被预订」'];
		}
		$state = $this->tableState($table['Status']);
		if (in_array($state, ['dining', 'cleaning'], true)
			&& $startAt < $now->modify('+2 hours')) {
			return ['ok' => false, 'message' => '桌台当前使用中，暂不能预订这个时段'];
		}

		$guestCount = array_key_exists('guestCount', $data) ? (int)$data['guestCount'] : 0;
		if ($guestCount < 0 || $guestCount > 99) return ['ok' => false, 'message' => '预约人数需为 0-99'];
		if ($guestCount === 0) $guestCount = max(1, (int)$table['People']);
		if ($guestCount > 99) $guestCount = 99;

		$deposit = round((float)($data['depositAmount'] ?? ($data['deposit'] ?? 0)), 2);
		if ($deposit < 0) return ['ok' => false, 'message' => '定金金额不正确'];
		$paid = array_key_exists('depositPaid', $data) ? !empty($data['depositPaid']) : true;
		$depositAmount = $paid ? $deposit : 0;
		$payMethod = trim((string)($data['payMethod'] ?? ''));
		if ($depositAmount > 0 && $requirePayMethod && $payMethod === '') {
			return ['ok' => false, 'message' => '收取定金必须选择支付方式'];
		}
		if ($depositAmount > 0 && $payMethod === '') $payMethod = '现金';

		$meal = trim((string)($data['meal'] ?? ''));
		if (!in_array($meal, ['午餐', '晚餐'], true)) {
			$meal = (int)$startAt->format('H') < 15 ? '午餐' : '晚餐';
		}
		$keepMode = trim((string)($data['keepMode'] ?? ''));
		if (!in_array($keepMode, ['15分钟', '30分钟', '到店为止'], true)) $keepMode = '';
		$eventType = mb_substr(trim((string)($data['eventType'] ?? '')), 0, 50);
		$remark = mb_substr(trim((string)($data['remark'] ?? '')), 0, 200);

		$lockName = 'lsf_resv_' . substr(hash('sha256', $shopCode . '|' . $tableId), 0, 40);
		$locked = (int)$db->createCommand('SELECT GET_LOCK(:n, 5)', [':n' => $lockName])->queryScalar();
		if ($locked !== 1) {
			return ['ok' => false, 'message' => '该桌台预约繁忙，请稍后重试'];
		}

		$tx = $db->beginTransaction();
		try {
			$overlap = $db->createCommand(
				"SELECT id FROM tbl_reservations
				  WHERE shop_code = :c AND table_id = :t AND status = '待核销'
				    AND start_at IS NOT NULL AND end_at IS NOT NULL
				    AND start_at < :e AND end_at > :s
				  LIMIT 1",
				[
					':c' => $shopCode, ':t' => $tableId,
					':e' => $endAt->format('Y-m-d H:i:s'),
					':s' => $startAt->format('Y-m-d H:i:s'),
				])->queryScalar();
			if ($overlap) {
				$tx->rollBack();
				return ['ok' => false, 'message' => '该桌台在这个时段已有预订，请换桌或换时段'];
			}

			$depositNo = $this->nextDepositNo($db, $shopCode);
			$createdAt = $this->shanghaiNow();
			$db->createCommand()->insert('tbl_reservations', [
				'shop_code' => $shopCode,
				'deposit_no' => $depositNo,
				'customer_name' => $name,
				'phone' => $phone,
				'event_type' => $eventType,
				'table_id' => $tableId,
				'table_no' => (string)$table['TableNo'],
				'area' => (string)$table['Area'],
				'table_count' => 1,
				'guest_count' => $guestCount,
				'book_date' => $startAt->format('Y-m-d'),
				'book_time' => $startAt->format('H:i'),
				'start_at' => $startAt->format('Y-m-d H:i:s'),
				'end_at' => $endAt->format('Y-m-d H:i:s'),
				'meal' => $meal,
				'keep_mode' => $keepMode,
				'deposit_amount' => $depositAmount,
				'pay_method' => $depositAmount > 0 ? $payMethod : '',
				'remark' => $remark,
				'status' => '待核销',
				'release_reason' => '',
				'released_at' => null,
				'order_id' => 0,
				'created_at' => $createdAt,
				'created_by' => (string)$ctx['opName'],
			])->execute();
			$id = (int)$db->getLastInsertID();
			$tx->commit();
		} catch (\Throwable $e) {
			if ($tx->isActive) $tx->rollBack();
			return ['ok' => false, 'message' => '预约创建失败：' . $e->getMessage()];
		} finally {
			$db->createCommand('SELECT RELEASE_LOCK(:n)', [':n' => $lockName])->queryScalar();
		}

		// 今日预约进入 2 小时窗口时占用桌台（失败不影响预约本身）。
		try { $this->reservationSweep($shopCode); } catch (\Throwable $e) { /* 查询兜底会再次同步 */ }

		$this->writeOpLog($ctx['opNo'],
			$depositAmount > 0 ? '收取订金' : '新增预订（仅登记）',
			$depositNo,
			$name . ' · ' . $table['TableNo'] . ' · ' . $startAt->format('m-d H:i') . '-' . $endAt->format('H:i') .
			($depositAmount > 0 ? ' · 定金 ¥' . number_format($depositAmount, 2) . '（' . $payMethod . '）' : ''),
			'', $ctx['device'], $ctx['opName']);

		return [
			'ok' => true,
			'message' => '预订成功',
			'data' => [
				'id' => $id,
				'depositNo' => $depositNo,
				'customerName' => $name,
				'phone' => $phone,
				'eventType' => $eventType,
				'tableId' => $tableId,
				'tableNo' => (string)$table['TableNo'],
				'area' => (string)$table['Area'],
				'guestCount' => $guestCount,
				'bookDate' => $startAt->format('Y-m-d'),
				'bookTime' => $startAt->format('H:i'),
				'startAt' => $startAt->format('Y-m-d H:i:s'),
				'endAt' => $endAt->format('Y-m-d H:i:s'),
				'meal' => $meal,
				'depositAmount' => $depositAmount,
				'payMethod' => $depositAmount > 0 ? $payMethod : '',
				'remark' => $remark,
				'status' => '待核销',
				'statusCode' => 'pending',
			],
		];
	}


	/** 新增预订（收银/老板桌台图入口，兼容旧参数） */
	private function tableReserveCore($ctx, $data)
	{
		return $this->reservationCreateCore($ctx, $data, false, false);
	}


	/** 换台 */
	/**
	 * 转台/并台打印事件（2026-11-19）。
	 *
	 * - 业务已经成功后再调用；事件写入失败由调用方记日志，不回滚业务。
	 * - 事件类型统一：move→table_change，merge→merge；Planner 共用 transfer_merge 规则。
	 * - 明细由服务端订单行重建，stallId 优先取 KDS 票原始档口，categoryId 由商品分类回填。
	 */
	private function appendTableChangePrintEvent($db, $shopCode, $ctx, $mode, array $from, array $to,
		array $order, array $orderIds, $fromOrderNo = '')
	{
		$orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds))));
		if (!$orderIds) return '';
		$ph = [];
		$bind = [':c' => (string)$shopCode];
		foreach ($orderIds as $i => $oid) {
			$ph[] = ':o' . $i;
			$bind[':o' . $i] = $oid;
		}
		$items = $db->createCommand(
			'SELECT id, order_id, product_id, product_name, price, qty, return_qty, refunded_qty,
			        spec, item_note, sku_name
			   FROM tbl_order_items
			  WHERE shop_code = :c AND order_id IN (' . implode(',', $ph) . ')
			  ORDER BY order_id ASC, id ASC', $bind)->queryAll();
		if (!$items) return '';

		$productIds = [];
		$itemIds = [];
		foreach ($items as $it) {
			$productIds[] = (int)$it['product_id'];
			$itemIds[] = (int)$it['id'];
		}
		$trace = $this->productTraceMap($db, $shopCode, $productIds);

		$kdsStall = [];
		if ($itemIds) {
			$ph2 = [];
			$bind2 = [':c' => (string)$shopCode];
			foreach ($itemIds as $i => $iid) {
				$ph2[] = ':i' . $i;
				$bind2[':i' . $i] = $iid;
			}
			foreach ($db->createCommand(
				'SELECT item_id, MIN(stall_id) AS stall_id FROM tbl_kds_tickets
				  WHERE shop_code = :c AND item_id IN (' . implode(',', $ph2) . ') AND stall_id > 0
				  GROUP BY item_id', $bind2)->queryAll() as $r) {
				$kdsStall[(int)$r['item_id']] = (int)$r['stall_id'];
			}
		}

		$lines = [];
		foreach ($items as $it) {
			$eff = max(0, (int)$it['qty'] - (int)$it['return_qty'] - (int)$it['refunded_qty']);
			if ($eff <= 0 || (int)$it['product_id'] <= 0) continue;
			$pid = (int)$it['product_id'];
			$price = round((float)$it['price'], 2);
			$line = [
				'lineId' => (int)$it['id'],
				'productId' => $pid,
				'name' => (string)$it['product_name'],
				'spec' => (string)($it['spec'] ?? ''),
				'skuName' => (string)($it['sku_name'] ?? ''),
				'itemNote' => (string)($it['item_note'] ?? ''),
				'qty' => $eff,
				'stallId' => (int)($kdsStall[(int)$it['id']] ?? 0),
				'categoryId' => (int)($trace[$pid]['categoryId'] ?? 0),
				'unitPrice' => $price,
				'price' => $price,
			];
			$lines[] = $line;
		}
		if (!$lines) return '';

		$eventType = $mode === 'merge' ? 'merge' : 'table_change';
		$requestId = 'table-' . $mode . ':' . substr(sha1(
			$shopCode . '|' . (int)$from['Id'] . '|' . (int)$to['Id'] . '|' . (int)$order['Id']
			. '|' . microtime(true) . '|' . bin2hex(random_bytes(4))
		), 0, 40);
		$event = [
			'requestId' => $requestId,
			'shopCode' => (string)$shopCode,
			'eventType' => $eventType,
			'sourceCode' => $this->sourceFromDevice((string)($ctx['device'] ?? '')),
			'device' => mb_substr((string)($ctx['device'] ?? ''), 0, 60),
			'locale' => $this->requestLocale(),
			'bizRef' => [
				'bizType' => 'order',
				'bizNo' => (string)($order['OrderNo'] ?? ''),
				'orderId' => (int)($order['Id'] ?? 0),
				'tableNo' => (string)($to['TableNo'] ?? ''),
			],
			'operatorName' => (string)($ctx['opName'] ?? ''),
			'occurredAt' => date('Y-m-d H:i:s'),
			'fromTableNo' => (string)($from['TableNo'] ?? ''),
			'toTableNo' => (string)($to['TableNo'] ?? ''),
			'fromOrderNo' => (string)$fromOrderNo,
			'changeMode' => $mode,
			'subtitle' => (string)$from['TableNo'] . ' → ' . (string)$to['TableNo'],
			'people' => (int)($order['People'] ?? 0),
			'waiterName' => (string)($order['Waiter'] ?? ''),
			'lines' => $lines,
		];
		$payloadJson = json_encode($event, JSON_UNESCAPED_UNICODE);
		return $this->appendPrintEvent($db, $shopCode, $event, hash('sha256', $payloadJson));
	}


	private function tableMoveCore($ctx, $data)
	{
		$fromId = (int)($data['fromId'] ?? 0);
		$toId   = (int)($data['toId'] ?? 0);
		if ($fromId === $toId) {
			return ['ok' => false, 'message' => '不能换到同一张桌'];
		}

		$db = \Yii::$app->db;
		$shopCode = $ctx['shopCode'];
		$from = $db->createCommand('SELECT * FROM tbl_tables WHERE Id = :id AND shop_code = :c',
			[':id' => $fromId, ':c' => $shopCode])->queryOne();
		$to = $db->createCommand('SELECT * FROM tbl_tables WHERE Id = :id AND shop_code = :c',
			[':id' => $toId, ':c' => $shopCode])->queryOne();
		if (!$from || !$to) {
			return ['ok' => false, 'message' => '桌台不存在'];
		}
		if ($this->tableState($from['Status']) !== 'dining') {
			return ['ok' => false, 'message' => '只有「用餐中」的桌台可以换台'];
		}
		if ($this->tableState($to['Status']) !== 'idle') {
			return ['ok' => false, 'message' => '目标桌台不是空闲状态'];
		}

		$db->createCommand()->update('tbl_tables', [
			'Status' => '用餐中', 'People' => $from['People'], 'Waiter' => $from['Waiter'],
			'OrderedCount' => $from['OrderedCount'], 'ServedCount' => $from['ServedCount'],
			'Amount' => $from['Amount'], 'Duration' => $from['Duration'], 'OrderId' => $from['OrderId'],
			'MergeTo' => (int)$from['MergeTo'],   // 并台从桌换台：组关系跟着单一起走
			'CustomerName' => $from['CustomerName'], 'ReservedTime' => $from['ReservedTime'],
			'RemainingTime' => '', 'Deposit' => $from['Deposit'], 'ReservationId' => 0,
		], ['Id' => $to['Id']])->execute();
		$db->createCommand()->update('tbl_tables', [
			'Status' => '空闲', 'Waiter' => '', 'OrderedCount' => 0, 'ServedCount' => 0,
			'Amount' => 0, 'Duration' => 0, 'OrderId' => 0, 'MergeTo' => 0,
			'CustomerName' => '', 'ReservedTime' => '', 'RemainingTime' => '', 'Deposit' => 0,
		], ['Id' => $from['Id']])->execute();
		if ((int)$from['OrderId'] > 0) {
			$db->createCommand()->update('tbl_orders',
				['TableNo' => (string)$to['TableNo']], ['Id' => (int)$from['OrderId']])->execute();
		}

		$this->writeOpLog($ctx['opNo'], '桌台换台',
			"{$from['Area']}-{$from['TableNo']} → {$to['Area']}-{$to['TableNo']}",
			"整单换至「{$to['TableNo']}」", '重要', $ctx['device'], $ctx['opName']);

		// 转台打印事件：业务已完成后再写 Outbox；写失败只记日志，不回滚换台。
		$printEventId = '';
		$printWarning = '';
		try {
			$order = (int)$from['OrderId'] > 0
				? $db->createCommand('SELECT * FROM tbl_orders WHERE Id = :i AND shop_code = :c',
					[':i' => (int)$from['OrderId'], ':c' => $shopCode])->queryOne()
				: null;
			if ($order) {
				$printEventId = $this->appendTableChangePrintEvent(
					$db, $shopCode, $ctx, 'move', $from, $to, $order, [(int)$order['Id']]);
			}
		} catch (\Throwable $e) {
			$printWarning = '转台打印事件写入失败：' . $e->getMessage();
			\Yii::warning($printWarning, 'print');
		}
		return ['ok' => true, 'message' => '换台成功', 'data' => [
			'printEventId' => $printEventId,
			'printWarning' => $printWarning,
		]];
	}


	/**
	 * 并台（合台）：把「源桌」的订单并入「目标桌」的主单，组成一个结账组。
	 *   · 两桌都保持「用餐中」，各自仍可继续加菜（菜品留各自订单，金额各自累计）
	 *   · 从单 tbl_orders.merged_into_id = 主单 Id，从桌 tbl_tables.MergeTo = 主桌 Id
	 *   · 组内任意一桌发起结账都落到主单统一收（见 recordPaymentCore）
	 *   · 只允许「独立桌 → 独立桌 / 主桌」，保持单层组，不做多层嵌套
	 */
	private function tableMergeCore($ctx, $data)
	{
		$fromId = (int)($data['fromId'] ?? 0);
		$toId   = (int)($data['toId'] ?? 0);
		if ($fromId === $toId) {
			return ['ok' => false, 'message' => '不能并到同一张桌'];
		}

		$db = \Yii::$app->db;
		$shopCode = $ctx['shopCode'];
		$from = $db->createCommand('SELECT * FROM tbl_tables WHERE Id = :id AND shop_code = :c',
			[':id' => $fromId, ':c' => $shopCode])->queryOne();
		$to = $db->createCommand('SELECT * FROM tbl_tables WHERE Id = :id AND shop_code = :c',
			[':id' => $toId, ':c' => $shopCode])->queryOne();
		if (!$from || !$to) {
			return ['ok' => false, 'message' => '桌台不存在'];
		}
		if ($this->tableState($from['Status']) !== 'dining' || $this->tableState($to['Status']) !== 'dining') {
			return ['ok' => false, 'message' => '并台要求两张桌都处于「用餐中」状态'];
		}
		if ((int)$from['MergeTo'] > 0) {
			return ['ok' => false, 'message' => '该桌已并入其他桌台，请在主桌操作'];
		}
		if ((int)$to['MergeTo'] > 0) {
			return ['ok' => false, 'message' => '目标桌已并入其他桌台，不能作为主桌'];
		}

		$fromOrderId = (int)$from['OrderId'];
		$toOrderId   = (int)$to['OrderId'];
		if ($fromOrderId <= 0 || $toOrderId <= 0) {
			return ['ok' => false, 'message' => '两张桌都要先开台下单才能并台'];
		}
		if ($fromOrderId === $toOrderId) {
			return ['ok' => false, 'message' => '两张桌已绑定同一订单'];
		}
		// 源单若已是某组主单，说明存在多层组 → 拒绝（保证单层结构，结账口径才唯一）
		$fromHasChild = (int)$db->createCommand(
			'SELECT COUNT(*) FROM tbl_orders WHERE shop_code = :c AND merged_into_id = :f',
			[':c' => $shopCode, ':f' => $fromOrderId])->queryScalar();
		if ($fromHasChild > 0) {
			return ['ok' => false, 'message' => '该桌是并台主桌，不能再并入其他桌'];
		}

		$tx = $db->beginTransaction();
		try {
			$db->createCommand()->update('tbl_orders', ['merged_into_id' => $toOrderId],
				['Id' => $fromOrderId])->execute();
			$db->createCommand()->update('tbl_tables', ['MergeTo' => $toId],
				['Id' => $fromId])->execute();
			// 主单人数按组累加（结账页展示的是整组人数）
			$db->createCommand('UPDATE tbl_orders SET People = LEAST(99, People + :p) WHERE Id = :i AND shop_code = :c',
				[':p' => (int)$from['People'], ':i' => $toOrderId, ':c' => $shopCode])->execute();
			$tx->commit();
		} catch (\Exception $e) {
			if ($tx->isActive) $tx->rollBack();
			return ['ok' => false, 'message' => '并台失败：' . $e->getMessage()];
		}

		$this->writeOpLog($ctx['opNo'], '桌台并台',
			"{$from['Area']}-{$from['TableNo']} → {$to['Area']}-{$to['TableNo']}",
			"「{$from['TableNo']}」¥{$from['Amount']} 并入「{$to['TableNo']}」，统一结账", '重要', $ctx['device'], $ctx['opName']);

		// 并台打印事件：业务事务已提交后再写 Outbox；写失败只记日志，不回滚并台。
		$printEventId = '';
		$printWarning = '';
		try {
			$toOrder = $db->createCommand('SELECT * FROM tbl_orders WHERE Id = :i AND shop_code = :c',
				[':i' => $toOrderId, ':c' => $shopCode])->queryOne();
			$fromOrderNo = (string)$db->createCommand('SELECT OrderNo FROM tbl_orders WHERE Id = :i AND shop_code = :c',
				[':i' => $fromOrderId, ':c' => $shopCode])->queryScalar();
			if ($toOrder) {
				$printEventId = $this->appendTableChangePrintEvent(
					$db, $shopCode, $ctx, 'merge', $from, $to, $toOrder,
					[$fromOrderId, $toOrderId], $fromOrderNo);
			}
		} catch (\Throwable $e) {
			$printWarning = '并台打印事件写入失败：' . $e->getMessage();
			\Yii::warning($printWarning, 'print');
		}
		return ['ok' => true, 'message' => "并台成功：{$from['TableNo']} 并入 {$to['TableNo']}，两桌可分别加菜，结账统一收", 'data' => [
			'printEventId' => $printEventId,
			'printWarning' => $printWarning,
		]];
	}


	// ==================== 收银端点餐（点菜 / 加菜续点）内核 ====================

	/** 桌台订单明细：已下单菜品（只读）+ 桌台/订单信息，供点餐页右侧栏 */
	private function tableOrderDetailCore($ctx, $data)
	{
		$db = \Yii::$app->db;
		$shopCode = $ctx['shopCode'];
		$orderId = (int)($data['orderId'] ?? 0);
		$tableId = (int)($data['tableId'] ?? 0);

		$table = null;
		if ($tableId > 0) {
			$table = $db->createCommand('SELECT * FROM tbl_tables WHERE Id = :id AND shop_code = :c',
				[':id' => $tableId, ':c' => $shopCode])->queryOne();
			if ($table && $orderId <= 0) {
				$orderId = (int)$table['OrderId'];
			}
		}
		if ($orderId <= 0) {
			return ['ok' => false, 'message' => '该桌台尚未开台'];
		}
		$order = $db->createCommand('SELECT * FROM tbl_orders WHERE Id = :id AND shop_code = :c',
			[':id' => $orderId, ':c' => $shopCode])->queryOne();
		if (!$order) {
			return ['ok' => false, 'message' => '订单不存在'];
		}
		if (!$table) {
			$table = $db->createCommand('SELECT * FROM tbl_tables WHERE OrderId = :o AND shop_code = :c ORDER BY Id ASC LIMIT 1',
				[':o' => $orderId, ':c' => $shopCode])->queryOne();
		}
		$pickupNo = (string)$db->createCommand(
			'SELECT pickup_no FROM tbl_pickups WHERE shop_code = :c AND order_id = :o ORDER BY id DESC LIMIT 1',
			[':c' => $shopCode, ':o' => $orderId])->queryScalar();
		$orderMode = ($pickupNo !== '' || trim((string)$order['TableNo']) === ''
			|| trim((string)$order['TableNo']) === '0000') ? 'quick' : 'table';

		// 并台组：主单 + 全部「进行中」的从单一起出明细（点餐页右侧栏 / 结账页 / 客单都按整组看）
		$masterId = (int)($order['merged_into_id'] ?? 0) > 0 ? (int)$order['merged_into_id'] : (int)$order['Id'];
		$groupOrders = [];   // orderId => TableNo
		$masterRow = null;
		if ($masterId !== (int)$order['Id']) {
			$masterRow = $db->createCommand(
				'SELECT Id, TableNo, People FROM tbl_orders WHERE Id = :i AND shop_code = :c',
				[':i' => $masterId, ':c' => $shopCode])->queryOne();
			if (!$masterRow) {   // 主单已不存在 → 按独立单处理，避免整页报错
				$masterId = (int)$order['Id'];
			}
		}
		if ($masterRow) {
			$groupOrders[(int)$masterRow['Id']] = (string)$masterRow['TableNo'];
		}
		// 统一补齐：主单 + 组内全部「进行中」子单（从任一桌进都看到同一份整组明细）
		$rootId = $masterRow ? (int)$masterRow['Id'] : (int)$order['Id'];
		foreach ($db->createCommand(
			"SELECT Id, TableNo FROM tbl_orders
			  WHERE shop_code = :c AND merged_into_id = :r AND Status = '进行中'",
			[':c' => $shopCode, ':r' => $rootId])->queryAll() as $g) {
			$groupOrders[(int)$g['Id']] = (string)$g['TableNo'];
		}
		if (!isset($groupOrders[(int)$order['Id']])) {
			$groupOrders[(int)$order['Id']] = (string)$order['TableNo'];
		}

		$items = [];
		$orderedAmount = 0;
		$dishCount = 0;
		$gids = array_keys($groupOrders);
		$ph = [];
		$binds = [];
		foreach ($gids as $i => $gid) {
			$ph[] = ':g' . $i;
			$binds[':g' . $i] = (int)$gid;
		}
		$binds[':sc'] = $shopCode;
		// 规格 / 加料名称映射：一次性取本店全部，避免明细逐行查库（order-detail 是热路径）
		$specNameMap = null;
		$addonNameMap = null;
		foreach ($db->createCommand(
			"SELECT i.id, i.product_id, i.product_name, i.price, i.qty, i.spec, i.item_note,
			        i.served_qty, i.return_qty, i.refunded_qty,
			        i.sku_id, i.sku_name, i.spec_item_ids, i.addon_item_ids,
			        i.order_id, p.tax_rate AS tax_rate, p.tax_type AS tax_type,
			        t.id AS ticket_id, t.state AS kds_state, t.call_flag AS kds_call, t.rush_flag AS kds_rush
			   FROM tbl_order_items i
			   LEFT JOIN tbl_products p ON p.id = i.product_id
			    AND p.shop_code = i.shop_code COLLATE utf8mb4_unicode_ci
			   LEFT JOIN tbl_kds_tickets t ON t.item_id = i.id AND t.shop_code = i.shop_code
			  WHERE i.order_id IN (" . implode(',', $ph) . ") AND i.shop_code = :sc ORDER BY i.id ASC",
			$binds)->queryAll() as $r) {
			$qty = (int)$r['qty'];
			$returnQty = (int)($r['return_qty'] ?? 0);
			$refundedQty = (int)($r['refunded_qty'] ?? 0);
			$effQty = max(0, $qty - $returnQty - $refundedQty);
			$amount = round((float)$r['price'] * $effQty, 2);
			$orderedAmount += $amount;
			$dishCount += $effQty;
			// 规格 / 加料 / 做法拆开下发：小票与预结单要分开展示，加料混在规格里后厨会漏看
			$hasPickIds = trim((string)($r['spec_item_ids'] ?? '')) !== ''
				|| trim((string)($r['addon_item_ids'] ?? '')) !== '';
			$parts = null;
			if ($hasPickIds) {
				if ($specNameMap === null) $specNameMap = $this->specItemNameMap($shopCode);
				if ($addonNameMap === null) $addonNameMap = $this->addonItemNameMap($shopCode);
				$parts = $this->orderItemSpecParts((string)$r['spec'], (string)($r['spec_item_ids'] ?? ''),
					(string)($r['addon_item_ids'] ?? ''), (string)($r['sku_name'] ?? ''), $specNameMap, $addonNameMap);
			}
			$items[] = [
				'id'        => (int)$r['id'],
				'orderId'   => (int)$r['order_id'],
				'productId' => (int)$r['product_id'],
				'name'      => (string)$r['product_name'],
				'price'     => round((float)$r['price'], 2),
				'qty'       => $qty,
				'returnQty' => $returnQty,
				'refundedQty' => $refundedQty,
				'effQty'    => $effQty,
				'spec'      => (string)$r['spec'],
				'itemNote'  => (string)($r['item_note'] ?? ''),
				// specText=仅规格（不含加料/做法）；老明细取不到 ID 时前端回落用 spec
				'specText'  => $parts ? $parts['spec'] : trim((string)$r['spec']),
				'addonText' => $parts ? $parts['addon'] : '',
				'tasteText' => $parts ? $parts['taste'] : '',
				'skuId'     => (int)($r['sku_id'] ?? 0),
				'skuName'   => (string)($r['sku_name'] ?? ''),
				'specItemIds'  => $parts ? $parts['specItemIds'] : [],
				'addonItemIds' => $parts ? $parts['addonItemIds'] : [],
				'servedQty' => (int)$r['served_qty'],
				'amount'    => $amount,
				'tableNo'   => $groupOrders[(int)$r['order_id']] ?? '',   // 来源桌号（并台后标在菜品行上）
				// 后厨票号与标记：点餐页勾选「催菜」直接用它，不用再按菜名反查
				'ticketId'  => (int)($r['ticket_id'] ?? 0),
				'kdsState'  => (string)($r['kds_state'] ?? ''),
				'called'    => (int)($r['kds_call'] ?? 0),
				'rushed'    => (int)($r['kds_rush'] ?? 0),
				'taxRate'   => round((float)($r['tax_rate'] ?? 6), 2),
				'taxType'   => (string)($r['tax_type'] ?? '价内含税'),
			];
		}

		$openTs = strtotime((string)$order['Time']) ?: time();
		$durationMin = max(0, (int)floor((time() - $openTs) / 60));
		$shopName = (string)$db->createCommand(
			'SELECT shop_name FROM tbl_sys_shop_info WHERE shop_code = :c LIMIT 1',
			[':c' => $shopCode])->queryScalar();

		return ['ok' => true, 'data' => [
			'order' => [
				'id'            => (int)$order['Id'],
				'orderNo'       => (string)$order['OrderNo'],
				'orderMode'     => $orderMode,
				'pickupNo'      => $pickupNo,
				'tableNo'       => (string)$order['TableNo'],
				'people'        => (int)($masterRow ? $masterRow['People'] : $order['People']),
				'status'        => (string)$order['Status'],
				'waiter'        => (string)$order['Waiter'],
				'remark'        => (string)$order['Remark'],
				'orderTime'     => (string)$order['Time'],
				'openTime'      => date('H:i', $openTs),
				'openDate'      => date('Ymd', $openTs),
				'durationMin'   => $durationMin,
				'orderedAmount' => round($orderedAmount, 2),
				'dishCount'     => $dishCount,
				'itemCount'     => (int)$order['ItemCount'],
				'qtyCount'      => (int)$order['QtyCount'],
				// 并台组：mergeRoot 为统一结账的主单，mergeTables 为组内所有桌号
				'mergeRoot'     => $masterRow ? (int)$masterRow['Id'] : (int)$order['Id'],
				'mergeTableNo'  => $masterRow ? (string)$masterRow['TableNo'] : '',
				'mergeTables'   => array_values($groupOrders),
				'isMergeGroup'  => count($groupOrders) > 1,
			],
			'table' => $table ? [
				'id'      => (int)$table['Id'],
				'tableNo' => (string)$table['TableNo'],
				'area'    => (string)$table['Area'],
				'people'  => (int)$table['People'],
				'waiter'  => (string)$table['Waiter'],
				'state'   => $this->tableState($table['Status']),
			] : null,
			'shopName' => $shopName,
			'items'    => $items,
		]];
	}


	// ===================== 优惠活动公共计算（ProductController 与桌台下单共用） =====================

	/** 活动规则文案（满减/折扣/第二件半价/储值赠送/买赠） */
	protected function promoRuleText($ptype, array $rule): string
	{
		$n = function ($v) { return rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.'); };
		$ptype = (string)$ptype;
		if ($ptype === '满减')       return '满 ' . $n($rule['threshold'] ?? 0) . ' 减 ' . $n($rule['offAmount'] ?? 0);
		if ($ptype === '折扣' || $ptype === '会员日') return $n($rule['discountRate'] ?? 0) . ' 折';
		if ($ptype === '第二件半价') return '第 2 件 ' . $n($rule['rate'] ?? 50) . '%';
		if ($ptype === '储值赠送')   return '充 ' . $n($rule['recharge'] ?? 0) . ' 送 ' . $n($rule['giftAmount'] ?? 0);
		if ($ptype === '买赠')       return '买 ' . $n($rule['buyQty'] ?? 0) . ' 送 ' . $n($rule['giftQty'] ?? 0);
		if ($ptype === '优惠券') {
			$mc = round((float)($rule['minConsume'] ?? 0), 2);
			return ($mc > 0 ? '满 ' . $n($mc) . ' 可用' : '无门槛') . ' · 减 ' . $n($rule['amount'] ?? 0);
		}
		return '';
	}


	/**
	 * 活动生效校验：日期 / 时段 / 周几 / 仅会员。
	 * 不通过时返回 false 并通过 $reason 带回原因（供收银员向顾客解释）。
	 */
	protected function promoGatePass(array $row, $today, $hhmm, $weekday, $memberId, &$reason): bool
	{
		$reason = '';
		$ds = (string)($row['date_start'] ?? '');
		$de = (string)($row['date_end'] ?? '');
		if ($ds !== '' && $today < $ds) { $reason = '未到开始日期 ' . $ds; return false; }
		if ($de !== '' && $today > $de) { $reason = '已过结束日期 ' . $de; return false; }
		$t1 = (string)($row['time_start'] ?? '');
		$t2 = (string)($row['time_end'] ?? '');
		if ($t1 !== '' && $hhmm < $t1) { $reason = '未到生效时段（' . $t1 . ' 起）'; return false; }
		if ($t2 !== '' && $hhmm > $t2) { $reason = '已过生效时段（至 ' . $t2 . '）'; return false; }
		$wd = trim((string)($row['week_days'] ?? ''));
		if ($wd !== '') {
			$days = array_values(array_filter(array_map('intval', explode(',', $wd))));
			if (!in_array((int)$weekday, $days, true)) {
				$reason = '今日不生效（每周 ' . implode('、', $days) . '）';
				return false;
			}
		}
		if ((int)($row['member_only'] ?? 0) === 1 && (int)$memberId <= 0) {
			$reason = '仅会员可参与（本单未选会员）';
			return false;
		}
		return true;
	}


	/**
	 * 本单各菜品「买赠」应赠数量（服务端权威计算，用于下单校验与前端提示）
	 * @param string $shopCode
	 * @param array  $paidQtyByProduct  [productId => 已付费件数]（不含赠品）
	 * @param int    $memberId
	 * @return array [productId => ['giftQty'=>int,'promoName'=>string,'ruleText'=>string]]
	 */
	protected function buyGiftEarnedMap($shopCode, array $paidQtyByProduct, $memberId = 0): array
	{
		if (empty($paidQtyByProduct)) return [];
		$db = \Yii::$app->db;
		$rows = $db->createCommand(
			"SELECT * FROM tbl_promotions WHERE shop_code = :c AND enabled = 1 AND ptype = '买赠'",
			[':c' => $shopCode])->queryAll();
		if (!$rows) return [];

		$ts = time();
		$today = date('Y-m-d', $ts);
		$hhmm = date('H:i', $ts);
		$weekday = (int)date('N', $ts);

		// 范围是「分类」时需把菜品 id 映射到分类（命名参数，避开 PDO 位置参数坑）
		$catOf = [];
		$ph = [];
		$bind = [':c' => $shopCode];
		$i = 0;
		foreach (array_keys($paidQtyByProduct) as $pid) {
			$k = ':p' . $i++;
			$ph[] = $k;
			$bind[$k] = (int)$pid;
		}
		if ($ph) {
			foreach ($db->createCommand(
				'SELECT id, category FROM tbl_products WHERE shop_code = :c AND id IN (' . implode(',', $ph) . ')',
				$bind)->queryAll() as $r) {
				$catOf[(int)$r['id']] = (string)$r['category'];
			}
		}

		$out = [];
		foreach ($rows as $r) {
			$reason = '';
			if (!$this->promoGatePass($r, $today, $hhmm, $weekday, $memberId, $reason)) continue;
			$rule = json_decode((string)$r['rule_json'], true);
			$rule = is_array($rule) ? $rule : [];
			$buy = (float)($rule['buyQty'] ?? 0);
			$give = (float)($rule['giftQty'] ?? 0);
			if ($buy <= 0 || $give <= 0) continue;

			$scopeType = (string)($r['scope_type'] ?? '全店');
			$vals = json_decode((string)($r['scope_values'] ?? ''), true);
			$vals = is_array($vals) ? $vals : [];
			$valIds = $scopeType === '菜品' ? array_map('intval', $vals) : [];

			foreach ($paidQtyByProduct as $pid => $qty) {
				$pid = (int)$pid;
				if ($scopeType === '分类' && !in_array($catOf[$pid] ?? '', $vals, true)) continue;
				if ($scopeType === '菜品' && !in_array($pid, $valIds, true)) continue;
				$n = (int)floor(((float)$qty) / $buy) * (int)$give;
				if ($n <= 0) continue;
				if (!isset($out[$pid]) || $n > $out[$pid]['giftQty']) {
					$out[$pid] = [
						'giftQty'   => $n,
						'promoName' => (string)$r['name'],
						'ruleText'  => $this->promoRuleText('买赠', $rule),
					];
				}
			}
		}
		return $out;
	}


	/**
	 * 规格 / 加料的服务端重算与校验（下单唯一入口，前端传的金额一律不采信）
	 *
	 * 计价口径：
	 *   - 按 SKU 定价（tbl_products.price_mode='sku'）：以 tbl_product_sku.price 为基数，
	 *     参与 SKU 的规格组加价已包含在组合售价里，不重复累加；做法组（不参与 SKU）仍按
	 *     规格项 price_diff 累加。
	 *   - 统一价（默认）：菜品价 + 全部规格项 price_diff + 加料项 price。
	 *
	 * 校验（仅在菜品已建「规格组/加料组 ID 关系」时生效，老菜品回落旧口径不阻塞营业）：
	 *   选项归属、必选组未选、单选组多选、最少/最多选择数、SKU 组合存在且上架、SKU 库存。
	 *
	 * @param array $p        tbl_products 行（需含 id/name/price/price_mode）
	 * @param array $specIds  规格项 ID
	 * @param array $addonIds 加料项 ID
	 * @param int   $skuIdIn  前端传的 SKU ID（统一价模式下仅用于回写统计，不改价格）
	 * @param int   $qty      本行数量（用于 SKU 库存校验）
	 * @return array ok=false 带 message；ok=true 带 price/skuId/skuName/specItemIds/addonItemIds/autoSpec
	 */
	private function specPricingCore($db, $shopCode, array $p, array $specIds, array $addonIds, $skuIdIn, $qty)
	{
		$pid = (int)$p['id'];
		$pname = (string)$p['name'];
		$priceMode = ((string)($p['price_mode'] ?? 'unit') === 'sku') ? 'sku' : 'unit';
		$base = (float)$p['price'];
		$diff = 0.0;
		$sku = null;

		// 本菜品关联的规格组（按 ID）及其规格项
		$groups = [];
		$itemToGroup = [];
		foreach ($db->createCommand(
			'SELECT r.group_id, r.in_sku, g.name AS group_name, g.type, g.required,
			        g.min_sel, g.max_sel, i.id AS item_id, i.name AS item_name, i.price_diff
			   FROM tbl_product_spec_group r
			   JOIN tbl_goods_spec_group g ON g.id = r.group_id AND g.status = 1
			   JOIN tbl_goods_spec_item i ON i.group_id = g.id AND i.status = 1
			  WHERE r.shop_code = :c AND r.product_id = :p
			  ORDER BY r.sort, r.id, i.sort, i.id',
			[':c' => $shopCode, ':p' => $pid])->queryAll() as $r) {
			$gid = (int)$r['group_id'];
			if (!isset($groups[$gid])) {
				$groups[$gid] = [
					'name'     => (string)$r['group_name'],
					'type'     => (int)$r['type'],
					'required' => (int)$r['required'] === 1,
					'inSku'    => (int)$r['in_sku'] === 1,
					'minSel'   => (int)($r['min_sel'] ?? 0),
					'maxSel'   => (int)($r['max_sel'] ?? 0),
					'items'    => [],
				];
			}
			$groups[$gid]['items'][(int)$r['item_id']] = [
				'name'      => (string)$r['item_name'],
				'priceDiff' => (float)$r['price_diff'],
			];
			$itemToGroup[(int)$r['item_id']] = $gid;
		}

		if ($groups) {
			// 归属校验：只允许选本菜品关联规格组下的规格项
			foreach ($specIds as $iid) {
				if (!isset($itemToGroup[$iid])) {
					return ['ok' => false, 'message' => '「' . $pname . '」包含无效的规格选项，请重新选择'];
				}
			}
			$selCount = [];
			foreach ($specIds as $iid) {
				$gid = $itemToGroup[$iid];
				$selCount[$gid] = ($selCount[$gid] ?? 0) + 1;
			}
			// 必选 / 单选 / 上下限
			$comboIds = [];
			foreach ($groups as $gid => $g) {
				$n = (int)($selCount[$gid] ?? 0);
				if ($g['required'] && $n === 0) {
					return ['ok' => false, 'message' => '「' . $pname . '」请选择' . $g['name']];
				}
				if ($n === 0) continue;
				if ($g['type'] !== 2 && $n > 1) {
					return ['ok' => false, 'message' => '「' . $pname . '」的' . $g['name'] . '只能选一项'];
				}
				if ($g['maxSel'] > 0 && $n > $g['maxSel']) {
					return ['ok' => false, 'message' => '「' . $g['name'] . '」最多选 ' . $g['maxSel'] . ' 项'];
				}
				if ($g['minSel'] > 0 && $n < $g['minSel']) {
					return ['ok' => false, 'message' => '「' . $g['name'] . '」最少选 ' . $g['minSel'] . ' 项'];
				}
				if ($g['inSku']) {
					foreach ($specIds as $iid) {
						if ($itemToGroup[$iid] === $gid) $comboIds[] = $iid;
					}
				}
			}
			sort($comboIds, SORT_NUMERIC);
			$comboKey = implode('-', $comboIds);

			if ($priceMode === 'sku') {
				if ($comboKey === '') {
					return ['ok' => false, 'message' => '「' . $pname . '」按规格定价，请先选择规格'];
				}
				$sku = $db->createCommand(
					'SELECT id, sku_name, price, member_price, stock_qty, use_stock, status
					   FROM tbl_product_sku
					  WHERE shop_code = :c AND product_id = :p AND combo_key = :k LIMIT 1',
					[':c' => $shopCode, ':p' => $pid, ':k' => $comboKey])->queryOne();
				if (!$sku) {
					return ['ok' => false, 'message' => '「' . $pname . '」该规格组合尚未定价，请到老板端生成组合并设置价格'];
				}
				if ((int)$sku['status'] !== 1) {
					return ['ok' => false, 'message' => '「' . $pname . '」该规格已下架，请选择其他规格'];
				}
				// 库存：售罄（≤0）一律拒绝；还有货但不够时，与菜品级同口径——
				// 只有店铺开了「库存硬拦截」才拦，否则允许超卖不阻塞营业（扣减后出告警）
				if ((int)$sku['use_stock'] === 1) {
					$left = (float)$sku['stock_qty'];
					if (($left <= 0 || $this->stockHardBlockOn($shopCode)) && $left < $qty) {
						$leftTxt = ($left == floor($left)) ? (string)(int)$left
							: rtrim(rtrim(number_format($left, 2, '.', ''), '0'), '.');
						return ['ok' => false, 'message' => '「' . $pname . '（' . $sku['sku_name'] . '）」'
							. ($left <= 0 ? '已售完' : '仅剩 ' . $leftTxt . ' 份') . '，请选择其他规格'];
					}
				}
				$base = (float)$sku['price'];
			} elseif ($skuIdIn > 0) {
				$sku = $db->createCommand(
					'SELECT id, sku_name, price, member_price, stock_qty, use_stock, status
					   FROM tbl_product_sku
					  WHERE shop_code = :c AND product_id = :p AND id = :i LIMIT 1',
					[':c' => $shopCode, ':p' => $pid, ':i' => $skuIdIn])->queryOne();
				if (!$sku) $sku = null;
			}

			foreach ($specIds as $iid) {
				$gid = $itemToGroup[$iid];
				// 参与 SKU 的组，其加价已计入组合售价，不重复累加
				if ($priceMode === 'sku' && $groups[$gid]['inSku']) continue;
				$diff += $groups[$gid]['items'][$iid]['priceDiff'];
			}
		} else {
			// 未建 ID 关系的老菜品：沿用「只认本店启用项、累加加价」的旧口径，不做强校验
			if ($specIds) {
				foreach ($db->createCommand(
					'SELECT i.price_diff FROM tbl_goods_spec_item i
					   JOIN tbl_goods_spec_group g ON g.id = i.group_id
					  WHERE i.id IN (' . implode(',', $specIds) . ')
					    AND i.status = 1 AND g.status = 1 AND g.shop_code = :c',
					[':c' => $shopCode])->queryColumn() as $pd) {
					$diff += (float)$pd;
				}
			}
			if ($skuIdIn > 0) {
				$sku = $db->createCommand(
					'SELECT id, sku_name, price, member_price, stock_qty, use_stock, status
					   FROM tbl_product_sku
					  WHERE shop_code = :c AND product_id = :p AND id = :i LIMIT 1',
					[':c' => $shopCode, ':p' => $pid, ':i' => $skuIdIn])->queryOne();
				if (!$sku) $sku = null;
			}
		}

		// 加料：金额一律取服务端 tbl_addon_item.price
		// 关键：加料组信息【无论如何都要先加载】。以前整段校验被包在 if ($addonIds) 里，
		// 请求完全不传 addonItemIds 时必选加料组与 minSel 会被整个跳过，形成绕过路径。
		$addonPrice = 0.0;
		$addonNames = [];
		$aGroups = [];
		$aItemToGroup = [];
		foreach ($db->createCommand(
			'SELECT r.group_id, g.name AS group_name, g.required, g.min_sel, g.max_sel,
			        i.id AS item_id, i.name AS item_name, i.price
			   FROM tbl_product_addon_group r
			   JOIN tbl_addon_group g ON g.id = r.group_id AND g.status = 1
			   JOIN tbl_addon_item i ON i.group_id = g.id AND i.status = 1
			  WHERE r.shop_code = :c AND r.product_id = :p
			  ORDER BY r.sort, r.id, i.sort, i.id',
			[':c' => $shopCode, ':p' => $pid])->queryAll() as $r) {
			$gid = (int)$r['group_id'];
			if (!isset($aGroups[$gid])) {
				$aGroups[$gid] = [
					'name'     => (string)$r['group_name'],
					'required' => (int)$r['required'] === 1,
					'minSel'   => (int)($r['min_sel'] ?? 0),
					'maxSel'   => (int)($r['max_sel'] ?? 0),
					'items'    => [],
				];
			}
			$aGroups[$gid]['items'][(int)$r['item_id']] = [
				'name'  => (string)$r['item_name'],
				'price' => (float)$r['price'],
			];
			$aItemToGroup[(int)$r['item_id']] = $gid;
		}

		if ($aItemToGroup) {
			// 归属校验：请求里的加料项必须属于该菜品
			foreach ($addonIds as $iid) {
				if (!isset($aItemToGroup[$iid])) {
					return ['ok' => false, 'message' => '「' . $pname . '」包含无效的加料选项，请重新选择'];
				}
			}
			$aCount = [];
			foreach ($addonIds as $iid) {
				$gid = $aItemToGroup[$iid];
				$aCount[$gid] = ($aCount[$gid] ?? 0) + 1;
				$addonPrice += $aGroups[$gid]['items'][$iid]['price'];
				$addonNames[] = $aGroups[$gid]['items'][$iid]['name'];
			}
			// 必选 / 上下限：即使一个加料都没选也要走，否则必选加料形同虚设
			foreach ($aGroups as $gid => $g) {
				$n = (int)($aCount[$gid] ?? 0);
				if ($g['required'] && $n === 0) {
					return ['ok' => false, 'message' => '「' . $pname . '」请选择' . $g['name']];
				}
				if ($n === 0) continue;
				if ($g['maxSel'] > 0 && $n > $g['maxSel']) {
					return ['ok' => false, 'message' => '「' . $g['name'] . '」最多选 ' . $g['maxSel'] . ' 项'];
				}
				if ($g['minSel'] > 0 && $n < $g['minSel']) {
					return ['ok' => false, 'message' => '「' . $g['name'] . '」最少选 ' . $g['minSel'] . ' 项'];
				}
			}
		} elseif ($addonIds) {
			// 未建加料关系的老菜品：不校验归属，金额仍以服务端为准
			$aIn = implode(',', array_map('intval', $addonIds));
			foreach ($db->createCommand(
				'SELECT i.name, i.price FROM tbl_addon_item i
				   JOIN tbl_addon_group g ON g.id = i.group_id
				  WHERE i.id IN (' . $aIn . ')
				    AND i.status = 1 AND g.status = 1 AND g.shop_code = :c',
				[':c' => $shopCode])->queryAll() as $r) {
				$addonPrice += (float)$r['price'];
				$addonNames[] = (string)$r['name'];
			}
		}

		// 规格文字快照：前端没传时由服务端按选中项拼接，保证小票/KDS 一定有内容
		$specNames = [];
		foreach ($specIds as $iid) {
			if (isset($itemToGroup[$iid])) $specNames[] = $groups[$itemToGroup[$iid]]['items'][$iid]['name'];
		}
		$autoSpec = implode('/', array_merge($specNames, $addonNames));

		return [
			'ok'           => true,
			'price'        => round($base + $diff + $addonPrice, 2),
			'skuId'        => $sku ? (int)$sku['id'] : 0,
			'skuName'      => $sku ? (string)$sku['sku_name'] : '',
			'specItemIds'  => $specIds,
			'addonItemIds' => $addonIds,
			'autoSpec'     => $autoSpec,
			// 该组合是否自管库存：为真时下单的库存口径以 SKU 为准，菜品级不再重复拦截
			'skuUseStock'  => $sku ? (int)$sku['use_stock'] === 1 : false,
		];
	}


	/** 点菜 / 加菜下单：新加菜品入库并汇总到订单与桌台 */
	private function tableOrderSubmitCore($ctx, $data, $clientActionId = '', $payloadHash = '')
	{
		$db = \Yii::$app->db;
		$shopCode = $ctx['shopCode'];
		$orderId = (int)($data['orderId'] ?? 0);
		$itemsIn = isset($data['items']) && is_array($data['items']) ? $data['items'] : [];
		$remark = mb_substr(trim((string)($data['remark'] ?? '')), 0, 200);
		$quickRequested = trim((string)($data['orderMode'] ?? '')) === 'quick'
			|| trim((string)($data['quickTable'] ?? '')) === '0000';

		// 收银点餐与桌台点餐是两种独立模式。收银点餐首单延迟创建且不写 TableNo，
		// 不创建、不占用、不关联任何桌台。
		$createdOrderId = 0;   // 本次请求新建成（延迟建单）的订单头，事务失败时补偿删除
		if ($orderId <= 0 && $quickRequested) {
			if (empty($itemsIn)) {
				return ['ok' => false, 'message' => '请先选择菜品'];
			}
			$db->createCommand()->insert('tbl_orders', [
				'shop_code' => $shopCode,
				'OrderNo'   => date('YmdHis') . mt_rand(100, 999),
				'TableNo'   => '',
				'People'    => 0,
				'Status'    => '进行中',
				'Time'      => date('Y-m-d H:i:s'),
				'Waiter'    => (string)$ctx['opName'],
				'Amount'    => 0, 'Subtotal' => 0, 'Discount' => 0,
				'ItemCount' => 0, 'QtyCount' => 0, 'Dishes' => '[]',
			])->execute();
			$orderId = (int)$db->getLastInsertID();
			$createdOrderId = $orderId;
			$this->writeOpLog($ctx['opNo'], '收银点餐', '收银点餐',
				"首次下单建单 · 单号 {$orderId}", '', $ctx['device'], $ctx['opName']);
		}

		$order = $db->createCommand('SELECT * FROM tbl_orders WHERE Id = :id AND shop_code = :c',
			[':id' => $orderId, ':c' => $shopCode])->queryOne();
		if (!$order) {
			return ['ok' => false, 'message' => '订单不存在'];
		}
		$isQuickOrder = $quickRequested || trim((string)$order['TableNo']) === '';
		if (trim((string)$order['Status']) !== '进行中') {
			return ['ok' => false, 'message' => '订单已结束（' . $order['Status'] . '），不能再下单'];
		}
		if (empty($itemsIn) && $remark === '') {
			return ['ok' => false, 'message' => '请先选择菜品'];
		}

		// 价格/名称一律以服务端商品表为准，防止前端篡改；估清商品拒绝下单
		// 赠品行（isGift）：价格强制为 0，数量由服务端按「买赠」活动重新核算后夹取
		$newItems = [];
		$paidQtyNew = [];    // 本次新加的付费件数（赠品不计入）
		$skuStockPids = [];  // 由「自管库存的 SKU」承接的菜品：库存口径以 SKU 为准，菜品级不再重复拦
		foreach ($itemsIn as $it) {
			// 套餐行：展开成「主行（承载套餐价）+ 子菜行（真实菜品、price=0）」
			if (!empty($it['comboId'])) {
				$exp = $this->comboOrderExpand($db, $shopCode, (array)$it);
				if (empty($exp['ok'])) return $exp;
				$comboNote = mb_substr(trim((string)($it['remark'] ?? ($it['itemNote'] ?? ''))), 0, 200);
				foreach ($exp['items'] as $row) {
					$row['item_note'] = $comboNote;
					$newItems[] = $row;
					// 子菜行按菜品计入「付费件数」：库存硬拦截按菜品判，买赠应赠基数也认它
					if ((int)$row['product_id'] > 0) {
						$pid2 = (int)$row['product_id'];
						$paidQtyNew[$pid2] = ($paidQtyNew[$pid2] ?? 0) + (int)$row['qty'];
					}
				}
				continue;
			}
			$pid = (int)($it['productId'] ?? $it['id'] ?? 0);
			$qty = (int)($it['qty'] ?? 0);
			if ($pid <= 0 || $qty <= 0) {
				return ['ok' => false, 'message' => '菜品数量不合法'];
			}
			$qty = min(99, $qty);
			$isGift = !empty($it['isGift']);
			$p = $db->createCommand(
				'SELECT id, name, price, price_mode, soldout, use_stock, stock_qty FROM tbl_products WHERE id = :id AND shop_code = :c',
				[':id' => $pid, ':c' => $shopCode])->queryOne();
			if (!$p) {
				return ['ok' => false, 'message' => '菜品不存在或已删除（#' . $pid . '）'];
			}
			if (!$isGift && (int)$p['soldout'] === 1) {
				return ['ok' => false, 'message' => '「' . $p['name'] . '」已估清，暂时不能下单'];
			}
			$spec = mb_substr(trim((string)($it['spec'] ?? '')), 0, 100);
			$specIds = array_values(array_unique(array_filter(array_map('intval',
				is_array($it['specItemIds'] ?? null) ? $it['specItemIds'] : []))));
			$addonIds = array_values(array_unique(array_filter(array_map('intval',
				is_array($it['addonItemIds'] ?? null) ? $it['addonItemIds'] : []))));
			$skuIdIn = (int)($it['skuId'] ?? 0);
			// 菜品备注独立字段：禁止拼进 spec（KDS/小票要单独一行展示）
			$itemNote = mb_substr(trim((string)($it['remark'] ?? ($it['itemNote'] ?? ''))), 0, 200);
			if ($isGift) {
				// 赠品行价格强制为 0；不做规格组合校验，避免活动赠品被 SKU 未定价卡住
				$newItems[] = [
					'product_id' => $pid,
					'product_name' => (string)$p['name'],
					'price' => 0,
					'qty' => $qty,
					'spec' => $spec !== '' ? $spec : '赠品',
					'item_note' => $itemNote,
					'sku_id' => 0,
					'sku_name' => '',
					'spec_item_ids' => implode(',', $specIds),
					'addon_item_ids' => '',
					'is_gift' => true,
				];
			} else {
				// 规格/加料：服务端重算价 + 校验（归属、必选、上下限、SKU 组合与库存）
				$pr = $this->specPricingCore($db, $shopCode, $p, $specIds, $addonIds, $skuIdIn, $qty);
				if (empty($pr['ok'])) {
					return ['ok' => false, 'message' => $pr['message']];
				}
				// 前端没给规格文字时由服务端按选中项拼接，保证小票/KDS 一定有内容
				if ($spec === '') $spec = mb_substr((string)$pr['autoSpec'], 0, 100);
				// 该行由「自管库存的 SKU」承接 → 库存口径以 SKU 为准，菜品级不再重复拦截
				if (!empty($pr['skuUseStock'])) $skuStockPids[$pid] = true;
				$paidQtyNew[$pid] = ($paidQtyNew[$pid] ?? 0) + $qty;
				$newItems[] = [
					'product_id' => $pid,
					'product_name' => (string)$p['name'],
					'price' => (float)$pr['price'],
					'qty' => $qty,
					'spec' => $spec,
					'item_note' => $itemNote,
					'sku_id' => (int)$pr['skuId'],
					'sku_name' => (string)$pr['skuName'],
					'spec_item_ids' => implode(',', $specIds),
					'addon_item_ids' => implode(',', $addonIds),
					'is_gift' => false,
				];
			}
			// 启用库存管控的菜品：无货直接拒绝（防止卖不出的菜继续下单）。
			// 放在计价之后：若该行由自管库存的 SKU 承接，库存已在 specPricingCore 校验过，
			// 菜品级库存不能再把可售组合拦下来 —— 这是两级库存同时开启时的唯一口径。
			if (!$isGift && !isset($skuStockPids[$pid])
				&& (int)$p['use_stock'] === 1 && (float)$p['stock_qty'] <= 0) {
				$left = (float)$p['stock_qty'];
				return ['ok' => false, 'message' => '「' . $p['name'] . '」' . ($left < 0 ? '已超卖' : '库存为 0') . '，请先补货'];
			}
		}

		// 库存硬拦截（店铺开关 stock_hard_block）：下单数量超过剩余库存 → 整单拒绝
		// 关闭时仅由 stockSaleOutCore 在扣减后返回提示（允许超卖，不阻塞营业）
		if ($paidQtyNew && $this->stockHardBlockOn($shopCode)) {
			foreach ($paidQtyNew as $pid => $q) {
				// 该菜品本单由自管库存的 SKU 承接 → SKU 侧已按同样口径校验过，不重复拦
				if (isset($skuStockPids[$pid])) continue;
				$sp = $db->createCommand(
					'SELECT id, name, stock_qty, use_stock FROM tbl_products WHERE id = :i AND shop_code = :c',
					[':i' => $pid, ':c' => $shopCode])->queryOne();
				if (!$sp || (int)$sp['use_stock'] !== 1) continue;
				$left = (float)$sp['stock_qty'];
				if ($q > $left) {
					$leftTxt = ($left == floor($left)) ? (string)(int)$left
						: rtrim(rtrim(number_format($left, 2, '.', ''), '0'), '.');
					return ['ok' => false,
						'message' => '「' . $sp['name'] . '」库存不足：仅剩 ' . $leftTxt . '，本次需 ' . $q
							. '。请先补货或减少数量'];
				}
			}
		}

		// 赠品护栏：赠品只能是「买赠」活动覆盖的菜品，且数量不超过本单已付费件数应赠的总数
		$giftReq = [];
		foreach ($newItems as $ni) {
			if ($ni['is_gift']) $giftReq[$ni['product_id']] = ($giftReq[$ni['product_id']] ?? 0) + (int)$ni['qty'];
		}
		if ($giftReq) {
			// 本单已有明细：付费行计入应赠基数，赠品行计入「已赠」用于扣减
			// 套餐子项（combo_id>0、price=0）既不算付费也不算赠品，否则会被当成已赠品少送
			$paidQtyAll = $paidQtyNew;
			$giftedAlready = [];
			foreach ($db->createCommand(
				'SELECT product_id, qty, price FROM tbl_order_items WHERE order_id = :o AND shop_code = :c AND combo_id = 0',
				[':o' => $orderId, ':c' => $shopCode])->queryAll() as $r) {
				$k = (int)$r['product_id'];
				if ((float)$r['price'] > 0) $paidQtyAll[$k] = ($paidQtyAll[$k] ?? 0) + (int)$r['qty'];
				else $giftedAlready[$k] = ($giftedAlready[$k] ?? 0) + (int)$r['qty'];
			}
			$earned = $this->buyGiftEarnedMap($shopCode, $paidQtyAll, (int)($order['MemberId'] ?? 0));
			foreach ($newItems as $i => $ni) {
				if (!$ni['is_gift']) continue;
				$gpid = (int)$ni['product_id'];
				$left = (int)($earned[$gpid]['giftQty'] ?? 0) - (int)($giftedAlready[$gpid] ?? 0);
				if ($left <= 0) {
					return ['ok' => false, 'message' => '「' . $ni['product_name'] . '」不满足买赠条件，不能作为赠品下单'];
				}
				if ((int)$ni['qty'] > $left) $newItems[$i]['qty'] = $left;   // 超出应赠数量 → 夹取
				// 同批次多行赠品逐行扣减，避免重复领取
				$giftedAlready[$gpid] = (int)($giftedAlready[$gpid] ?? 0) + (int)$newItems[$i]['qty'];
			}
		}

		$stockAlerts = [];
		$pickupNo = $isQuickOrder
			? (string)$db->createCommand(
				'SELECT pickup_no FROM tbl_pickups WHERE shop_code = :c AND order_id = :o ORDER BY id DESC LIMIT 1',
				[':c' => $shopCode, ':o' => $orderId])->queryScalar()
			: '';
		$tx = $db->beginTransaction();
		try {
			$isNewOrder = (int)$order['QtyCount'] === 0;
			foreach ($newItems as $ik => $ni) {
				$db->createCommand()->insert('tbl_order_items', [
					'shop_code' => $shopCode,
					'order_id' => $orderId,
					'product_id' => $ni['product_id'],
					'product_name' => $ni['product_name'],
					'price' => $ni['price'],
					'qty' => $ni['qty'],
					'spec' => $ni['spec'],
					'item_note' => (string)($ni['item_note'] ?? ''),
					'combo_id' => (int)($ni['combo_id'] ?? 0),
					// 规格/加料落 ID 快照 + SKU 回写：退菜、KDS、小票、报表都能还原到具体组合
					'sku_id' => (int)($ni['sku_id'] ?? 0),
					'sku_name' => (string)($ni['sku_name'] ?? ''),
					'spec_item_ids' => (string)($ni['spec_item_ids'] ?? ''),
					'addon_item_ids' => (string)($ni['addon_item_ids'] ?? ''),
					'served_qty' => 0,
				])->execute();
				// 记录新行 ID：make 打印事件的 lines[].lineId（R-2.1：取得新行 ID 之后写事件）
				$newItems[$ik]['line_id'] = (int)$db->getLastInsertID();
			}

			// 收银点餐订单只生成一次取餐号；桌台点餐完全不进入叫号队列。
			if ($isQuickOrder && $pickupNo === '') {
				$pickupNo = $this->pickupEnqueue(
					$shopCode, $orderId, '外带', '', (string)$ctx['opName']);
			}

			// 售卖出库：扣减启用库存管控的菜品（扣到 0 自动估清），逐笔写库存流水
			if ($newItems) {
				$stockAlerts = $this->stockSaleOutCore($db, $shopCode, array_map(function ($ni) {
					return ['product_id' => $ni['product_id'], 'qty' => $ni['qty'], 'price' => $ni['price'],
						'sku_id' => (int)($ni['sku_id'] ?? 0)];
				}, $newItems), (string)$order['OrderNo'], $ctx['opName']);
			}

			// 重新汇总整单（含本次新加）
			$rows = $db->createCommand(
				'SELECT product_name, price, qty, combo_id FROM tbl_order_items WHERE order_id = :o AND shop_code = :c',
				[':o' => $orderId, ':c' => $shopCode])->queryAll();
			$subtotal = 0;
			$qtyCount = 0;
			$dishMap = [];
			foreach ($rows as $r) {
				$subtotal += (float)$r['price'] * (int)$r['qty'];
				// 套餐子菜行（price=0）不另计件数：套餐按主行算 1 件，否则「已下单 N 件」会虚高
				if ((int)$r['combo_id'] === 0 || (float)$r['price'] > 0) $qtyCount += (int)$r['qty'];
				// 与退菜重算同口径：按 菜名+单价 聚合，数量累加。
				// 只按菜名取首行会让同名多行的 Dishes 数量丢失，且与退菜后的聚合结果对不上
				$nm = (string)$r['product_name'];
				$key = $nm . '|' . round((float)$r['price'], 2);
				if (!isset($dishMap[$key])) {
					$dishMap[$key] = ['name' => $nm, 'price' => round((float)$r['price'], 2), 'qty' => 0];
				}
				$dishMap[$key]['qty'] += (int)$r['qty'];
			}
			$dishes = array_values($dishMap);
			$subtotal = round($subtotal, 2);

			$attrs = [
				'Subtotal' => $subtotal,
				'Amount' => $subtotal,
				'Discount' => 0,
				'ItemCount' => count($dishes),
				'QtyCount' => $qtyCount,
				'Dishes' => json_encode($dishes, JSON_UNESCAPED_UNICODE),
				'Cashier' => $ctx['opName'],
			];
			if ($remark !== '') {
				$attrs['Remark'] = $remark;
			}
			$db->createCommand()->update('tbl_orders', $attrs, ['Id' => $orderId])->execute();

			// 同步桌台计数（点餐/加菜后桌台图实时可见）
			$tableId = (int)$db->createCommand(
				'SELECT Id FROM tbl_tables WHERE OrderId = :o AND shop_code = :c ORDER BY Id ASC LIMIT 1',
				[':o' => $orderId, ':c' => $shopCode])->queryScalar();
			if ($tableId > 0) {
				$db->createCommand()->update('tbl_tables', [
					'OrderedCount' => $qtyCount,
					'Amount' => $subtotal,
				], ['Id' => $tableId])->execute();
			}

			// ---- M2 以下为本事务内新增：响应消息 / 打印事件 / 支付凭据 / 幂等快照 ----
			$msg = count($newItems) === 0 ? '备注已保存'
				: ($isNewOrder ? '下单成功' : '加菜成功');
			// 库存提示：售罄自动估清 / 低于预警值
			$soldNames = [];
			$lowNames = [];
			foreach ($stockAlerts as $a) {
				if ($a['state'] === 'soldout') $soldNames[] = (string)$a['name'];
				else $lowNames[] = (string)$a['name'] . ' 剩 ' . $a['left'];
			}
			$stockTip = '';
			if ($soldNames) $stockTip .= implode('、', $soldNames) . ' 已售罄，已自动估清';
			if ($lowNames) $stockTip .= ($stockTip !== '' ? '；' : '') . implode('、', $lowNames);

			// 打印事件链（R-2.1~R-2.4/C33-02/C33-04 + M4 B5-11）：
			// 「下单」与「配菜」是两个独立开关；事件在本业务事务内落 Outbox，
			// 写入失败抛异常 → 整单回滚（不允许「订单成了、打印静默消失」）。
			if ($newItems) {
				// 溯源字段服务端回填：Planner 按 categoryId 解析档口，禁止逐行查库。
				$traceOf = $this->productTraceMap($db, $shopCode, array_column($newItems, 'product_id'));
				$eventLines = [];
				foreach ($newItems as $ni) {
					$pid = (int)$ni['product_id'];
					$trace = isset($traceOf[$pid]) ? $traceOf[$pid] : ['categoryId' => 0];
					$eventLines[] = [
						'lineId' => (int)($ni['line_id'] ?? 0),
						'productId' => $pid,
						'name' => (string)$ni['product_name'],
						'spec' => (string)$ni['spec'],
						'itemNote' => (string)($ni['item_note'] ?? ''),
						'qty' => (int)$ni['qty'],
						'stallId' => 0,
						'categoryId' => (int)$trace['categoryId'],
						'setParentLineId' => (int)($ni['combo_id'] ?? 0),
						'unitPrice' => round((float)$ni['price'], 2),
					];
				}
				$lineKey = md5(json_encode(array_column($eventLines, 'lineId'), JSON_UNESCAPED_UNICODE) . '|' . count($eventLines));
				$printCtx = ['device' => (string)($ctx['device'] ?? ''), 'opName' => (string)($ctx['opName'] ?? '')];
				// 配菜：沿用既有 make 厨打事件（默认开启，保持既有出票行为）。
				list($prepOn, $prepVer) = $this->kdsStageEnabled($shopCode, 'prep');
				if ($prepOn) {
					$this->appendStagePrintEvent($db, $shopCode, 'prep', $order, $eventLines, $printCtx,
						$prepVer, $this->stagePrintRequestId('prep', $orderId, $lineKey, $prepVer));
				}
				// 下单：订单级下单单（默认关闭；开启后与配菜单并存）。
				list($orderOn, $orderVer) = $this->kdsStageEnabled($shopCode, 'order');
				if ($orderOn) {
					$this->appendStagePrintEvent($db, $shopCode, 'order', $order, $eventLines, $printCtx,
						$orderVer, $this->stagePrintRequestId('order', $orderId, $lineKey, $orderVer));
				}
			}

			// 支付凭据签发前移进同一事务（R-2.9/C37-04）：幂等快照必须含 orderKey，
			// 否则重试命中快照时 H5 会员支付拿不到支付凭据（R-2.10）
			$orderKey = $this->orderKeyEnsure($orderId);
			$finalData = ['orderId' => $orderId, 'orderMode' => $isQuickOrder ? 'quick' : 'table',
				'pickupNo' => $pickupNo, 'orderedAmount' => $subtotal, 'dishCount' => $qtyCount,
				'stockAlerts' => $stockAlerts, 'stockTip' => $stockTip];
			if ($orderKey !== '') $finalData['orderKey'] = $orderKey;

			// 业务幂等记录（C33-01）：同事务写最终响应快照 {success,message,data}（服务端最终值）；
			// 并发首事务未提交 → 唯一键冲突标记 E_ACTION_IN_FLIGHT，随本事务回滚后返回 409
			if ($clientActionId !== '') {
				$this->clientActionRecord($db, $shopCode, $clientActionId, 'table-order-submit',
					(string)$payloadHash, ['success' => true, 'message' => $msg, 'data' => $finalData]);
			}

			$tx->commit();
		} catch (\Exception $e) {
			if ($tx && $tx->isActive) $tx->rollBack();
			// 事务回滚后，本次请求「新建成」的空订单头一并补偿删除：首单建单在事务之外
			// （延迟建单，见上方 insert），否则明细/事件回滚后会留下一张没有明细的空单，
			// 与「整单要么全成、要么不留痕」的原子性口径不符（S6 事件原子性断言）。
			if ($createdOrderId > 0) {
				try {
					$db->createCommand()->delete('tbl_orders', ['Id' => $createdOrderId])->execute();
				} catch (\Exception $e2) {
					// 补偿删除失败不得掩盖原始错误；\Yii::error 留痕供对账清理（复审建议④）
					\Yii::error('M2 幂等回滚后空订单头补偿删除失败 orderId=' . $createdOrderId . '：' . $e2->getMessage(), 'print');
				}
			}
			// 并发首事务未提交（快照暂不可见）→ 409 让客户端退避重试（C33-01）
			if (strpos($e->getMessage(), 'E_ACTION_IN_FLIGHT') !== false) {
				return ['ok' => false, 'inFlight' => true, 'message' => '请求处理中，请稍后重试'];
			}
			return ['ok' => false, 'message' => '下单失败：' . $e->getMessage()];
		}

		$this->writeOpLog($ctx['opNo'],
			$isQuickOrder ? ($isNewOrder ? '收银点餐下单' : '收银点餐加菜')
				: ($isNewOrder ? '桌台点菜下单' : '桌台加菜下单'),
			$isQuickOrder ? '收银点餐' : (string)$order['TableNo'],
			(count($newItems) ? '新加 ' . count($newItems) . ' 项' : '仅整单备注') . ' · 整单 ¥' . $subtotal,
			'', $ctx['device'], $ctx['opName']);
		// M2/C33-03：make 厨打已改走打印事件链（事务内 appendPrintEvent），服务端不再直发
		// 厨打（M3 Planner 上线前厨打出纸暂停是预期行为，不保留双路径）；仅保留
		// mobileSrc（点餐宝/H5）整单客单直发，行为零改动。
		$device = (string)($ctx['device'] ?? '');
		if ($newItems && $this->isMobileSource($device)) {
			$this->stallKitchenPrint($db, $shopCode, $order, $newItems, $device, true);
		}
		return ['ok' => true, 'message' => $msg, 'data' => $finalData];
	}


	/** 会员查询（收银端）：按明文手机号 / 后四位查本店会员 */
	private function memberLookupCore($ctx, $data)
	{
		$db = \Yii::$app->db;
		$shop = $ctx['shopCode'];
		// 顺手做券的懒过期 + 生日扫发（结账页是当天触发自动发券的主要入口）
		$this->couponExpireSweep($shop);
		$this->birthdayCouponSweep($shop);
		$raw = preg_replace('/\s+/', '', trim((string)($data['phone'] ?? '')));
		if ($raw === '') {
			return ['ok' => false, 'message' => '请输入会员手机号'];
		}
		$digits = preg_replace('/\D/', '', $raw);

		$sel = 'SELECT id, card_no, name, phone, level, gender, birthday, balance, gift_balance, recharge_total, points, total_consume, consume_count, status, joined_at
		          FROM tbl_members WHERE shop_code = :c AND ';
		$rows = [];

		// 1) 明文精确匹配（收银员输入的 11 位手机号）
		$rows = $db->createCommand($sel . 'phone = :p', [':c' => $shop, ':p' => $raw])->queryAll();
		// 2) 输入含分隔符（空格/横线）时按纯数字再试一次
		if (!$rows && $digits !== $raw) {
			$rows = $db->createCommand($sel . 'phone = :p', [':c' => $shop, ':p' => $digits])->queryAll();
		}
		// 3) 兜底：按后四位模糊匹配
		if (!$rows && strlen($digits) >= 4) {
			$rows = $db->createCommand($sel . 'phone LIKE :p ORDER BY id ASC LIMIT 10',
				[':c' => $shop, ':p' => '%' . substr($digits, -4)])->queryAll();
		}

		if (!$rows) {
			return ['ok' => false, 'message' => '未找到该手机号对应的会员'];
		}

		$list = [];
		// 等级折扣与徽章色（按等级名匹配本店等级表；匹配不到 = 不打折）
		$lvlRows = $db->createCommand(
			'SELECT name, discount, badge_color FROM tbl_member_level WHERE shop_code = :c',
			[':c' => $shop])->queryAll();
		$lvlMap = [];
		foreach ($lvlRows as $lr) { $lvlMap[(string)$lr['name']] = $lr; }
		foreach ($rows as $m) {
			$lv = $lvlMap[(string)$m['level']] ?? null;
			$list[] = [
				'id'           => (int)$m['id'],
				'cardNo'       => (string)$m['card_no'],
				'name'         => (string)$m['name'],
				'phone'        => (string)$m['phone'],
				'level'        => (string)$m['level'],
				'gender'       => (string)$m['gender'],
				'birthday'     => $m['birthday'] ? date('Y-m-d', strtotime($m['birthday'])) : '',
				'balance'      => round((float)$m['balance'], 2),
				'giftBalance'  => round((float)$m['gift_balance'], 2),
				'rechargeTotal'=> round((float)$m['recharge_total'], 2),
				'status'       => (string)$m['status'],
				'points'       => (int)$m['points'],
				'totalConsume' => round((float)$m['total_consume'], 2),
				'consumeCount' => (int)$m['consume_count'],
				'joinedAt'     => (string)$m['joined_at'],
				// 等级折扣（95.00 → 0.95；100 或未匹配 → 1 不打折）与徽章色
				'levelRate'    => $lv ? round((float)$lv['discount'] / 100, 4) : 1,
				'levelColor'   => $lv ? (string)$lv['badge_color'] : '#6b7280',
			];
		}
		return ['ok' => true, 'message' => '', 'data' => ['members' => $list, 'matched' => count($list)]];
	}


	/**
	 * 会员折扣重算（服务端权威，防前端篡改）
	 * 规则（与设计稿一致）：菜品填了会员价(member_price>0) → 按会员价；
	 *   否则勾了「参与会员等级折扣」(member_discount=1) → 标准价×等级折扣率；否则不打折。
	 * 返回：[让利额, 等级名]；无会员 / 等级不打折 = [0, '']
	 */
	protected function computeMemberDiscount($shopCode, $orderId, $memberId, array $extraOrderIds = [])
	{
		if ($memberId <= 0) return [0.0, ''];
		$db = \Yii::$app->db;
		$m = $db->createCommand(
			'SELECT level FROM tbl_members WHERE id = :id AND shop_code = :c AND status = :s',
			[':id' => $memberId, ':c' => $shopCode, ':s' => '正常'])->queryOne();
		if (!$m) return [0.0, ''];
		$lv = $db->createCommand(
			'SELECT discount FROM tbl_member_level WHERE shop_code = :c AND name = :n',
			[':c' => $shopCode, ':n' => (string)$m['level']])->queryOne();
		$rate = $lv ? round((float)$lv['discount'] / 100, 4) : 1.0;
		if ($rate >= 0.9999) return [0.0, (string)$m['level']];
		// 并台组：extraOrderIds 传组内从单，折扣按整组菜品算，口径与统一结账一致
		$ids = array_merge([(int)$orderId], array_map('intval', $extraOrderIds));
		$ph = [];
		$binds = [];
		foreach ($ids as $i => $oid) {
			$ph[] = ':g' . $i;
			$binds[':g' . $i] = (int)$oid;
		}
		$binds[':sc'] = $shopCode;
		$items = $db->createCommand(
			"SELECT i.product_id, i.price, i.qty, p.member_price, p.member_discount
			   FROM tbl_order_items i LEFT JOIN tbl_products p ON p.id = i.product_id
			  WHERE i.order_id IN (" . implode(',', $ph) . ") AND i.shop_code = :sc AND i.price > 0",
			$binds)->queryAll();
		$full = 0.0;
		$pay = 0.0;
		foreach ($items as $it) {
			$price = round((float)$it['price'], 2);
			$qty = (int)$it['qty'];
			$full += $price * $qty;
			$mp = $it['member_price'] !== null ? round((float)$it['member_price'], 2) : 0.0;
			if ($mp > 0 && $mp < $price) {
				$pay += $mp * $qty;
			} elseif ((int)($it['member_discount'] ?? 1) === 1) {
				$pay += round($price * $rate, 2) * $qty;
			} else {
				$pay += $price * $qty;
			}
		}
		return [round(max(0, $full - $pay), 2), (string)$m['level']];
	}


	// ==================== 会员卡券 / 短信 / 充值联动升级 公共助手 ====================

	/**
	 * 店铺券规则（内置默认；后续要可配时换成配置表即可）。
	 * B5-09：已移除系统「新人券」规则，开卡不再自动发放新人券。
	 */
	protected function couponRules()
	{
		// 开卡权益必须以「真实配置」为准。此前这里硬编码了一张 ¥20 生日券，
		// 导致门店没有创建任何活动时，开卡页仍显示「生日专属券 ¥20」并在生日当天
		// 自动发券（2026-11-16 反馈）。当前系统还没有生日券的配置入口，先返回空；
		// 以后接入营销活动配置时，从活动表读取并保持同样的结构即可。
		return [];
	}


	/**
	 * 给会员发一张券（发券同时累加 card_count；调用方自管事务）
	 * 返回券行 id（参数不合法返回 0）
	 */
	protected function issueMemberCoupon($shopCode, $memberId, $title, $amount, $minConsume, $source, $validDays)
	{
		if ($memberId <= 0 || $amount <= 0) return 0;
		$db = \Yii::$app->db;
		$db->createCommand()->insert('tbl_member_coupons', [
			'shop_code'   => $shopCode,
			'member_id'   => $memberId,
			'title'       => mb_substr(trim($title), 0, 50),
			'amount'      => round($amount, 2),
			'min_consume' => round(max(0, $minConsume), 2),
			'source'      => in_array($source, ['新人', '生日', '手动', '扫码领券'], true) ? $source : '手动',
			'status'      => '待用',
			'expire_at'   => $validDays > 0 ? date('Y-m-d', strtotime('+' . (int)$validDays . ' days')) : null,
			'created_at'  => date('Y-m-d H:i:s'),
		])->execute();
		$newId = (int)$db->getLastInsertID();   // 必须在后续 UPDATE 前取，否则会被冲掉
		$db->createCommand(
			'UPDATE tbl_members SET card_count = card_count + 1, updated_at = :t WHERE id = :i AND shop_code = :c',
			[':i' => $memberId, ':c' => $shopCode, ':t' => date('Y-m-d H:i:s')])->execute();
		return $newId;
	}


	/** 懒过期：把本店已到期仍「待用」的券置「已过期」 */
	protected function couponExpireSweep($shopCode)
	{
		\Yii::$app->db->createCommand(
			"UPDATE tbl_member_coupons SET status = '已过期' WHERE shop_code = :c AND status = '待用' AND expire_at IS NOT NULL AND expire_at < :d",
			[':c' => $shopCode, ':d' => date('Y-m-d')])->execute();
	}


	/**
	 * 生日券扫发：今天过生日（月-日相同）且今年尚未领过生日券的会员自动发一张。
	 * 触发点：会员列表加载 / 结账页会员查询（会员表小，查询足够轻）。
	 */
	protected function birthdayCouponSweep($shopCode)
	{
		$db = \Yii::$app->db;
		$rule = $this->couponRules()['生日'] ?? null;
		if ($rule === null) {
			return;
		}
		$rows = $db->createCommand(
			"SELECT id FROM tbl_members
			  WHERE shop_code = :c AND status = '正常' AND birthday IS NOT NULL AND DATE_FORMAT(birthday, '%m-%d') = :md",
			[':c' => $shopCode, ':md' => date('m-d')])->queryAll();
		if (!$rows) return;
		$yearStart = date('Y') . '-01-01';
		foreach ($rows as $r) {
			$has = (int)$db->createCommand(
				"SELECT COUNT(*) FROM tbl_member_coupons WHERE member_id = :m AND source = '生日' AND created_at >= :y",
				[':m' => $r['id'], ':y' => $yearStart])->queryScalar();
			if ($has > 0) continue;
			$this->issueMemberCoupon($shopCode, (int)$r['id'], $rule['title'], $rule['amount'], $rule['minConsume'], '生日', $rule['validDays']);
			$m = $db->createCommand('SELECT card_no, name FROM tbl_members WHERE id = :i', [':i' => $r['id']])->queryOne();
			$this->writeOpLog('system', '生日自动发券', $m ? ($m['card_no'] . ' ' . $m['name']) : ('#' . $r['id']),
				'发放 ' . $rule['title'] . ' ¥' . (int)$rule['amount'] . '（无门槛，' . $rule['validDays'] . ' 天有效）');
		}
	}


	/**
	 * 发送短信。当前为**模拟通道**：落库 tbl_sms_outbox 即视为发送成功，前端可见发送结果。
	 * 接入真实服务商（阿里云/腾讯云 SMS）时，把「插入即成功」换成 API 调用；失败写 status=失败 + fail_reason。
	 */
	protected function sendSmsCore($shopCode, $phone, $scene, $content)
	{
		try {
			\Yii::$app->db->createCommand()->insert('tbl_sms_outbox', [
				'shop_code'  => $shopCode,
				'phone'      => $phone,
				'scene'      => mb_substr($scene, 0, 20),
				'content'    => mb_substr($content, 0, 200),
				'status'     => '已发送',
				'created_at' => date('Y-m-d H:i:s'),
			])->execute();
			return true;
		} catch (\Exception $e) {
			return false;
		}
	}


	/**
	 * 充值送联动升级：储值后按「累计充值」门槛自动升级（设计稿 47：赠送金额也计入累计额度）。
	 * 须在储值事务内、会员行已锁定后调用；返回 [是否升级, 原等级, 新等级]。
	 */
	protected function rechargeUpgradeCheck($shopCode, $memberId)
	{
		$db = \Yii::$app->db;
		$m = $db->createCommand('SELECT level, recharge_total, gift_total FROM tbl_members WHERE id = :i AND shop_code = :c',
			[':i' => $memberId, ':c' => $shopCode])->queryOne();
		if (!$m) return [false, '', ''];
		$cur = (string)$m['level'];
		$cum = round((float)$m['recharge_total'] + (float)$m['gift_total'], 2);   // 赠送金额计入
		$curSort = (int)($db->createCommand('SELECT sort FROM tbl_member_level WHERE shop_code = :c AND name = :n',
			[':c' => $shopCode, ':n' => $cur])->queryScalar() ?: 0);
		$target = $db->createCommand(
			"SELECT name FROM tbl_member_level
			  WHERE shop_code = :c AND upgrade_type = '累计充值' AND upgrade_threshold > 0 AND sort > :cs AND upgrade_threshold <= :cum
			  ORDER BY upgrade_threshold DESC LIMIT 1",
			[':c' => $shopCode, ':cs' => $curSort, ':cum' => $cum])->queryOne();
		if (!$target || (string)$target['name'] === $cur) return [false, $cur, ''];
		$target = (string)$target['name'];
		$db->createCommand()->update('tbl_members', ['level' => $target, 'updated_at' => date('Y-m-d H:i:s')], ['id' => $memberId])->execute();
		$db->createCommand()->insert('tbl_member_logs', [
			'member_id'     => $memberId,
			'type'          => '升级',
			'title'         => '自动升级 · ' . $target . '会员',
			'amount'        => 0,
			'pay_method'    => '',
			'points_change' => 0,
			'status'        => '已完成',
			'remark'        => '累计充值满 ¥' . number_format($cum, 2) . '（含赠送），由 ' . $cur . ' 升级',
			'created_at'    => date('Y-m-d H:i:s'),
		])->execute();
		return [true, $cur, $target];
	}


	/**
	 * 构建点餐宝最终结账的 settle 打印事件载荷。
	 *
	 * 只读取服务端订单明细/金额快照，不采信移动端传来的行或金额：
	 *   - lines 由主单 + 并台子单的有效数量（qty-return_qty-refunded_qty）重建；
	 *   - 金额、优惠、服务费、实收、找零、会员抵扣、支付方式均由收款内核传入；
	 *   - 并台组只生成主单一张票，明细覆盖整组。
	 *
	 * @param \yii\db\Connection $db
	 * @param string $shopCode
	 * @param array $order 主订单行
	 * @param array $orderIds 主单 + 并台子单 Id
	 * @param array $amounts 收款内核计算后的权威金额
	 * @param array $ctx 操作上下文（device/opName）
	 * @param string $requestId 稳定幂等键
	 * @return array
	 */
	private function buildSettlePrintEventPayload($db, $shopCode, array $order, array $orderIds,
		array $amounts, array $ctx, $requestId)
	{
		$shopCode = (string)$shopCode;
		$orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds))));
		if (!$orderIds) $orderIds = [(int)($order['Id'] ?? 0)];

		$ph = [];
		$bind = [':c' => $shopCode];
		foreach ($orderIds as $i => $oid) {
			$ph[] = ':o' . $i;
			$bind[':o' . $i] = $oid;
		}
		$rows = $db->createCommand(
			'SELECT id, product_id, product_name, spec, price, qty, return_qty, refunded_qty, item_note
			   FROM tbl_order_items
			  WHERE shop_code = :c AND order_id IN (' . implode(',', $ph) . ')
			  ORDER BY order_id ASC, id ASC', $bind)->queryAll();

		$lines = [];
		foreach ($rows as $r) {
			$effQty = max(0, (int)$r['qty'] - (int)$r['return_qty'] - (int)$r['refunded_qty']);
			if ($effQty <= 0) continue;
			$price = round((float)$r['price'], 2);
			$line = [
				'lineId'    => (int)$r['id'],
				'productId' => (int)$r['product_id'],
				'name'      => (string)$r['product_name'],
				'spec'      => (string)($r['spec'] ?? ''),
				'qty'       => $effQty,
				'price'     => $price,
				'amount'    => round($price * $effQty, 2),
			];
			$note = trim((string)($r['item_note'] ?? ''));
			if ($note !== '') $line['itemNote'] = $note;
			$lines[] = $line;
		}

		$money = static function ($v) {
			return number_format(round((float)$v, 2), 2, '.', '');
		};
		$total = round((float)($amounts['total'] ?? 0), 2);
		$serviceFee = round((float)($amounts['serviceFee'] ?? 0), 2);
		$promoAmount = round((float)($amounts['promoAmount'] ?? 0), 2);
		$memberDiscount = round((float)($amounts['memberDiscount'] ?? 0), 2);
		$couponDiscount = round((float)($amounts['couponDiscount'] ?? 0), 2);
		$discount = round($promoAmount + $memberDiscount, 2);
		$received = round((float)($amounts['received'] ?? 0), 2);
		$receivedBalance = round((float)($amounts['receivedBalance'] ?? 0), 2);
		$change = round((float)($amounts['change'] ?? 0), 2);
		$tendered = round((float)($amounts['tendered'] ?? 0), 2);
		$payMethod = trim((string)($amounts['payMethod'] ?? ''));
		if ($payMethod === '') $payMethod = '支付';
		$pointsGiven = (int)($amounts['pointsGiven'] ?? 0);
		$memberName = (string)($amounts['memberName'] ?? '');

		// 票面支付摘要：支付方式、实收、会员余额、服务费、找零全部来自收款内核。
		$payment = '';
		if ($received <= 0.001 && $receivedBalance > 0.001) {
			$payment = $payMethod . ' 实收 ¥' . $money($receivedBalance) . '（会员余额）';
		} else {
			$payment = $payMethod . ' 实收 ¥' . $money($received + $receivedBalance);
			if ($receivedBalance > 0.001) {
				$payment .= '（其中会员余额 ¥' . $money($receivedBalance) . '）';
			}
		}
		if ($serviceFee > 0.001) $payment .= '，服务费 ¥' . $money($serviceFee);
		if ($change > 0.001) $payment .= '，找零 ¥' . $money($change);
		if ($tendered > 0.001 && $change > 0.001) $payment .= '，顾客实付 ¥' . $money($tendered);

		$context = [
			'total'          => $money($total),
			'discount'       => $discount > 0.001 ? $money($discount) : '',
			'couponDiscount' => $couponDiscount > 0.001 ? $money($couponDiscount) : '',
			'amountDue'      => $money($total),
			// serviceFee 不是 V2 模板字段，仅给无自定义模板的旧固定版式补摘要用。
			'serviceFee'     => $money($serviceFee),
			'payment'        => $payment,
			'earnPoints'     => $pointsGiven > 0 ? (string)$pointsGiven : '',
			'memberName'     => $memberName,
			'memberLevel'    => (string)($order['MemberLevel'] ?? ''),
			'remark'         => (string)($order['Remark'] ?? ''),
			'waiter'         => (string)($order['Waiter'] ?? ''),
			'operator'       => (string)($ctx['opName'] ?? ''),
			'orderTime'      => (string)($order['Time'] ?? ''),
		];

		return [
			'requestId'    => (string)$requestId,
			'shopCode'     => $shopCode,
			'eventType'    => 'settle',
			'sourceCode'   => $this->sourceFromDevice((string)($ctx['device'] ?? '')),
			'device'       => mb_substr((string)($ctx['device'] ?? ''), 0, 60),
			'bizRef'       => [
				'bizType' => 'order',
				'bizNo'   => (string)($order['OrderNo'] ?? ''),
				'orderId' => (int)($order['Id'] ?? 0),
				'tableNo' => (string)($order['TableNo'] ?? ''),
			],
			'operatorName' => (string)($ctx['opName'] ?? ''),
			'occurredAt'   => date('Y-m-d H:i:s'),
			'people'       => (int)($order['People'] ?? 0),
			'waiterName'   => (string)($order['Waiter'] ?? ''),
			'orderTime'    => (string)($order['Time'] ?? ''),
			'remark'       => (string)($order['Remark'] ?? ''),
			'total'        => $money($total),
			'discount'     => $money($discount),
			'couponDiscount' => $money($couponDiscount),
			'amountDue'    => $money($total),
			'payment'      => $payment,
			'serviceFee'   => $money($serviceFee),
			'received'     => $money($received),
			'balanceUsed'  => $money($receivedBalance),
			'change'       => $money($change),
			'tendered'     => $money($tendered),
			'payMethod'    => $payMethod,
			'pointsGiven'  => $pointsGiven,
			'context'      => $context,
			'lines'        => $lines,
		];
	}


	/**
	 * 收款内核（整单结清 / AA 分笔收款共用）
	 *
	 * 语义：每调用一次就往 tbl_order_payment 记一笔收款；累计（实收 + 会员余额抵扣）≥ 订单应收时
	 *      才把订单置「已结账」、桌台置「待清台」；没收齐则订单保持「进行中」，可继续收下一笔。
	 *      所以「收到多少现金算多少，剩下的尾款再用扫码/银行卡一次性结清」天然成立。
	 *
	 * 入参：orderId、method(现金/扫码支付/银行卡)、amount(本笔实收)、balanceUsed(本笔会员余额抵扣)、
	 *      memberId、changeAmount(本笔找零)、payerSeq/payerName/shareAmount(分摊信息,可选)、remark
	 */
	private function recordPaymentCore($ctx, $data, $clientActionId = '', $payloadHash = '', $clientActionType = 'pos-order-pay')
	{
		$db = \Yii::$app->db;
		$shopCode = $ctx['shopCode'];
		$orderId = (int)($data['orderId'] ?? 0);
		$method = trim((string)($data['method'] ?? ($data['payMethod'] ?? '扫码支付')));
		$amount = round((float)($data['amount'] ?? 0), 2);           // 本笔实收（现金/扫码/刷卡入账额）
		$change = round((float)($data['changeAmount'] ?? 0), 2);     // 本笔找零（仅现金有意义）
		$paidInput = round((float)($data['paidAmount'] ?? ($data['tenderedAmount'] ?? 0)), 2); // 顾客实付/交付
		$memberId = (int)($data['memberId'] ?? 0);
		$balanceUsed = round((float)($data['balanceUsed'] ?? 0), 2); // 本笔会员余额抵扣
		$payerSeq = (int)($data['payerSeq'] ?? 0);
		$payerName = mb_substr(trim((string)($data['payerName'] ?? '')), 0, 50);
		$shareAmount = round((float)($data['shareAmount'] ?? 0), 2);
		$aaPlanTotal = round((float)($data['aaPlanTotal'] ?? 0), 2);   // AA 分摊计划合计（前端上报）
		$serviceFee = round((float)($data['serviceFee'] ?? 0), 2);     // 服务费（仅首笔收款生效，收银端按店铺配置算好）
		$serviceRate = round((float)($data['serviceRate'] ?? 0), 2);
		$serviceMode = trim((string)($data['serviceMode'] ?? ''));
		$taxAmount = round((float)($data['taxAmount'] ?? 0), 2);       // 其中税额（价内拆分，仅展示/财务用）
		$promoId = (int)($data['promoId'] ?? 0);                        // 本单生效的优惠活动（最优惠一条）
		$promoName = mb_substr(trim((string)($data['promoName'] ?? '')), 0, 50);
		$promoAmount = round((float)($data['promoAmount'] ?? 0), 2);    // 活动让利额（正数，仅首笔收款生效）
		$couponId = (int)($data['couponId'] ?? 0);                      // 本单使用的会员券（仅首笔收款生效，服务端权威校验）
		$remark = mb_substr(trim((string)($data['remark'] ?? '')), 0, 200);

		// 快捷收款延迟建单：进入收银点单不预建空单和桌台，由「确认收款」这一刻建单并收款。
		// 建单必须放在下方事务内：后续实付/金额/支付任一校验失败时整体回滚，订单与支付流水都不残留。
		$quickOpen = 0.0;
		$quickCreate = false;
		if ($orderId <= 0) {
			$quickOpen = round((float)($data['quickTotal'] ?? 0), 2);
			if (!empty($data['createQuick']) && $quickOpen > 0.001) {
				if ($quickOpen > 100000) {
					return ['ok' => false, 'message' => '收款金额不能超过 ¥100,000'];
				}
				$quickCreate = true;
			} else {
				return ['ok' => false, 'message' => '缺少订单号'];
			}
		}
		if (!in_array($method, ['现金', '扫码支付', '银行卡', '会员余额'], true)) {
			$method = '扫码支付';
		}
		if ($amount < 0 || $balanceUsed < 0) {
			return ['ok' => false, 'message' => '收款金额不合法'];
		}
		if ($serviceFee < 0 || $serviceFee > 99999) {
			return ['ok' => false, 'message' => '服务费金额不合法'];
		}
		if ($promoAmount < 0 || $promoAmount > 999999) {
			return ['ok' => false, 'message' => '优惠金额不合法'];
		}
		if (!in_array($serviceMode, ['', '比例', '人头', '固定'], true)) {
			$serviceMode = '';
		}
		if ($balanceUsed > 0 && $memberId <= 0) {
			return ['ok' => false, 'message' => '使用会员余额抵扣需先选择会员'];
		}
		// 会员余额收款硬校验：选了「会员余额」就必须真实抵扣余额并关联会员，
		// 否则会落出 member_id=0、没扣任何人钱的「空挂会员余额」收款（2026-10-21 修复）
		if ($method === '会员余额' && ($memberId <= 0 || $balanceUsed <= 0.001)) {
			return ['ok' => false, 'message' => '会员余额收款需先选择会员，且本笔须有余额抵扣金额'];
		}

		$tx = $db->beginTransaction();
		$settled = false;
		$received = 0.0;
		$receivedBalance = 0.0;
		$remain = 0.0;
		$thisPay = 0.0;
		$paySeq = 0;
		$tableNo = '';
		$orderNo = '';
		$total = 0.0;
		$memberName = '';
		$finalPay = $method;
		$quickCreated = false;
		$responseData = [];
		$finalMessage = '';
		try {
			// 快捷订单在事务内创建：任何后续校验/支付失败都会随事务回滚，不残留空订单。
			if ($quickCreate) {
				$db->createCommand()->insert('tbl_orders', [
					'shop_code' => $shopCode,
					'OrderNo'   => date('YmdHis') . mt_rand(100, 999),
					'TableNo'   => '',
					'People'    => 0,
					'Status'    => '进行中',
					'Time'      => date('Y-m-d H:i:s'),
					'Waiter'    => (string)$ctx['opName'],
					'Amount'    => $quickOpen, 'Subtotal' => $quickOpen, 'Discount' => 0,
					'ItemCount' => 0, 'QtyCount' => 0, 'Dishes' => '[]',
				])->execute();
				$orderId = (int)$db->getLastInsertID();
				$quickCreated = true;
			}
			$order = $db->createCommand('SELECT * FROM tbl_orders WHERE Id = :id AND shop_code = :c FOR UPDATE',
				[':id' => $orderId, ':c' => $shopCode])->queryOne();
			if (!$order) throw new \Exception('订单不存在');
			if (trim((string)$order['Status']) !== '进行中') {
				throw new \Exception('订单已结束（' . $order['Status'] . '），无需重复收款');
			}

			// 并台组：从单发起收款一律重定向到主单（统一结账，收款记录只落主单）
			$masterId = (int)($order['merged_into_id'] ?? 0);
			if ($masterId > 0 && $masterId !== $orderId) {
				$orderId = $masterId;
				$order = $db->createCommand('SELECT * FROM tbl_orders WHERE Id = :id AND shop_code = :c FOR UPDATE',
					[':id' => $orderId, ':c' => $shopCode])->queryOne();
				if (!$order) throw new \Exception('并台主订单不存在，请刷新后重试');
				if (trim((string)$order['Status']) !== '进行中') {
					throw new \Exception('并台主订单已结束（' . $order['Status'] . '），无需重复收款');
				}
			}
			// 组合支付：会员余额可能已在上一笔抵扣，最后一笔现金/扫码未带 memberId。
			// 积分发放与会员归属必须沿用订单行已落库的会员，否则收齐后漏发积分。
			if ($memberId <= 0 && (int)($order['MemberId'] ?? 0) > 0) {
				$memberId = (int)$order['MemberId'];
			}
			// 组内其他「进行中」订单：金额并入本单应收，结清时一起关单
			$childIds = [];
			$groupAmount = 0.0;
			foreach ($db->createCommand(
				"SELECT Id, Amount FROM tbl_orders
				  WHERE shop_code = :c AND merged_into_id = :m AND Status = '进行中'",
				[':c' => $shopCode, ':m' => $orderId])->queryAll() as $g) {
				$childIds[] = (int)$g['Id'];
				$groupAmount += (float)$g['Amount'];
			}
			$baseAmount = round((float)$order['Amount'] + $groupAmount, 2);   // 整组菜品金额合计

			$tableNo = (string)$order['TableNo'];
			$orderNo = (string)$order['OrderNo'];
			$total = $baseAmount;

			// 服务费：仅首笔收款（尚无成功收款记录且订单行未落服务费）时按收银端上报值落到订单行
			//   应收 = 菜品金额(Amount) + 服务费(ServiceFee)；AA 分账按含服务费的总额均摊
			$hadPayments = (int)$db->createCommand(
				"SELECT COUNT(*) FROM tbl_order_payment WHERE order_id = :o AND status = 'success'",
				[':o' => $orderId])->queryScalar() > 0;

			// 快捷收款（收银点餐无菜品、直接输金额收款）：首笔收款前允许收银端申报订单总额，
			// 以申报值作为本单应收（无菜品可依据，实收即应收）。可分多笔收齐，护栏：仅首笔生效、上限 10 万。
			$quickTotal = round((float)($data['quickTotal'] ?? 0), 2);
			if ((int)$order['ItemCount'] === 0 && !$hadPayments && $quickTotal <= 0.001) {
				// 未显式申报时以本笔收款金额作为申报应收（兼容结账页常规「确认收款」路径）
				$quickTotal = round((float)($data['amount'] ?? 0), 2);
			}
			if ((int)$order['ItemCount'] === 0 && !$childIds && !$hadPayments && $quickTotal > $total) {
				if ($quickTotal > 100000) {
					throw new \Exception('快捷收款金额不能超过 ¥100,000');
				}
				$db->createCommand()->update('tbl_orders', [
					'Amount'   => $quickTotal,
					'Subtotal' => $quickTotal,
				], ['Id' => $orderId])->execute();
				$order['Amount'] = $quickTotal;
				$total = $quickTotal;
			}

			$orderFee = round((float)$order['ServiceFee'], 2);
			if (!$hadPayments && $orderFee <= 0.001 && $serviceFee > 0.001) {
				$db->createCommand()->update('tbl_orders', [
					'ServiceFee'  => $serviceFee,
					'ServiceRate' => $serviceRate,
					'ServiceMode' => $serviceMode,
					'TaxAmount'   => $taxAmount,
				], ['Id' => $orderId])->execute();
				$orderFee = $serviceFee;
			} elseif ($hadPayments || $orderFee > 0.001) {
				$serviceFee = $orderFee;   // 已有收款/已落服务费 → 以订单行为准，防止重复加收
			}

			// 优惠活动让利：与同服务费一样的护栏 —— 仅首笔收款落库，已落库则以订单行为准，防止重复减钱
			//   让利额上限 = 菜品原价合计（任何情况下不允许把订单减成负数）
			$orderPromo = round((float)($order['PromoAmount'] ?? 0), 2);
			if (!$hadPayments && $orderPromo <= 0.001 && $promoAmount > 0.001) {
				$promoAmount = round(min($promoAmount, $baseAmount), 2);
				if ($promoAmount > 0.001) {
					$db->createCommand()->update('tbl_orders', [
						'PromoId'     => $promoId,
						'PromoName'   => $promoName,
						'PromoAmount' => $promoAmount,
					], ['Id' => $orderId])->execute();
					$orderPromo = $promoAmount;
					$this->bumpPromoStat($shopCode, $promoId, $promoAmount);
				}
			} elseif ($hadPayments || $orderPromo > 0.001) {
				$orderPromo = $orderPromo > 0 ? $orderPromo : 0;
				$promoAmount = $orderPromo;
				$promoId = (int)($order['PromoId'] ?? 0);
				$promoName = (string)($order['PromoName'] ?? '');
			}

			// 会员折扣（等级折扣/会员价）：服务端按会员等级重算为权威值，仅首笔收款落库，防前端篡改
			$orderMbr = round((float)($order['MemberDiscount'] ?? 0), 2);
			if (!$hadPayments && $orderMbr <= 0.001 && $memberId > 0) {
				list($mbrCalc, $mbrLevel) = $this->computeMemberDiscount($shopCode, $orderId, $memberId, $childIds);
				if ($mbrCalc > 0.001) {
					$mbrCalc = round(min($mbrCalc, $baseAmount), 2);
					$db->createCommand()->update('tbl_orders', [
						'MemberDiscount' => $mbrCalc,
						'MemberLevel'    => $mbrLevel,
					], ['Id' => $orderId])->execute();
					$orderMbr = $mbrCalc;
				}
			} else {
				$orderMbr = $orderMbr > 0 ? $orderMbr : 0;
			}

			// 优惠券抵扣：与活动/会员折扣同样的护栏 —— 仅首笔收款落库；服务端按券行权威校验
			//   （会员本人 / 待用 / 未过期 / 满减门槛按菜品金额），券面额与服务端折后余额始终兜底为正
			$orderCpn = round((float)($order['CouponDiscount'] ?? 0), 2);
			$couponName = '';
			if (!$hadPayments && $orderCpn <= 0.001 && $couponId > 0) {
				$cpn = $db->createCommand(
					'SELECT * FROM tbl_member_coupons WHERE id = :i AND shop_code = :c FOR UPDATE',
					[':i' => $couponId, ':c' => $shopCode])->queryOne();
				if ($cpn) {
					if ($memberId <= 0 || (int)$cpn['member_id'] !== $memberId) {
						throw new \Exception('该券不属于当前会员，不能使用');
					}
					if ((string)$cpn['status'] !== '待用') {
						throw new \Exception('券不可用（' . $cpn['status'] . '）');
					}
					if ($cpn['expire_at'] !== null && (string)$cpn['expire_at'] < date('Y-m-d')) {
						throw new \Exception('券已过期');
					}
					if (round((float)$cpn['min_consume'], 2) > $baseAmount + 0.001) {
						throw new \Exception('未达用券门槛（满 ¥' . number_format((float)$cpn['min_consume'], 2) . ' 可用）');
					}
					$cpnBase = round($baseAmount - $orderPromo - $orderMbr, 2);
					$cpnDisc = round(min((float)$cpn['amount'], max(0, $cpnBase)), 2);
					if ($cpnDisc > 0.001 && round($cpnBase - $cpnDisc + $orderFee, 2) <= 0.001) {
						$cpnDisc = round(max(0, $cpnBase + $orderFee - 0.01), 2);   // 至少保留 1 分应收
					}
					if ($cpnDisc > 0.001) {
						$db->createCommand()->update('tbl_orders', [
							'CouponId'       => (int)$cpn['id'],
							'CouponName'     => (string)$cpn['title'],
							'CouponDiscount' => $cpnDisc,
						], ['Id' => $orderId])->execute();
						$db->createCommand()->update('tbl_member_coupons', [
							'status'        => '已用',
							'used_at'       => date('Y-m-d H:i:s'),
							'used_order_no' => (string)$order['OrderNo'],
						], ['id' => (int)$cpn['id']])->execute();
						$db->createCommand(
							'UPDATE tbl_members SET card_count = GREATEST(card_count - 1, 0), updated_at = :t WHERE id = :i',
							[':i' => $memberId, ':t' => date('Y-m-d H:i:s')])->execute();
						$orderCpn = $cpnDisc;
						$couponName = (string)$cpn['title'];
					}
				}
			} else {
				$orderCpn = $orderCpn > 0 ? $orderCpn : 0;
				$couponId = (int)($order['CouponId'] ?? 0);
				$couponName = (string)($order['CouponName'] ?? '');
			}

			$total = round($total + $orderFee - $orderPromo - $orderMbr - $orderCpn, 2);
			if ($total <= 0) throw new \Exception('订单应收金额为 0，无法收款');

			// 已收汇总（订单行已加锁 → 无并发重复收款）
			$agg = $db->createCommand(
				'SELECT COALESCE(SUM(amount),0) AS cash, COALESCE(SUM(balance_used),0) AS bal, COUNT(*) AS n
				   FROM tbl_order_payment WHERE order_id = :o AND status = :s',
				[':o' => $orderId, ':s' => 'success'])->queryOne();
			$received = round((float)$agg['cash'], 2);
			$receivedBalance = round((float)$agg['bal'], 2);
			$paySeq = (int)$agg['n'] + 1;
			$remain = round($total - $received - $receivedBalance, 2);

			$thisPay = round($amount + $balanceUsed, 2);
			if ($thisPay <= 0) throw new \Exception('本笔收款金额为 0，请先输入收款金额');
			if ($thisPay > $remain + 0.01) {
				throw new \Exception('收款金额超过剩余应收 ¥' . number_format($remain, 2));
			}
			// 非现金支付默认不找零；现金的顾客实付 = 净收款 + 找零。
			if ($change < 0) $change = 0;
			if ($method !== '现金') { $change = 0; $paidInput = 0; }
			// 注意：amount 是「本笔净入账」，change 是找零；实付 = amount + change。
			// 因此不能再用 change > amount 判断（应收 10、实交 50、找零 40 是合法场景）。
			if ($change > 99999) throw new \Exception('找零金额不合法');
			$tendered = round($amount + $change, 2);
			if ($paidInput > 0 && abs($paidInput - $tendered) > 0.02) {
				throw new \Exception('实付金额与净收款+找零不一致，请刷新后重试');
			}

			// AA 分账护栏：没有认领位的收款（整单收款 / 尾差）不能替未付款的 AA 位结账
			//   前端每笔 AA 位收款都会上报「分摊计划合计」→ 据此算出真正的尾差额度
			if ($payerSeq <= 0) {
				$aaPlan = round((float)$db->createCommand(
					"SELECT aa_plan_total FROM tbl_order_payment
					  WHERE order_id = :o AND status = 'success' AND payer_seq > 0 AND aa_plan_total > 0
					  ORDER BY id DESC LIMIT 1",
					[':o' => $orderId])->queryScalar(), 2);
				if ($aaPlan > 0) {
					$aaMaxTail = round(max(0, $total - $aaPlan), 2);
					if ($thisPay > $aaMaxTail + 0.02) {
						$aaLeftAmt = round($remain - $aaMaxTail, 2);
						throw new \Exception('AA 还有 ¥' . number_format($aaLeftAmt, 2) .
							' 未收清，请逐位收款（本单最多只能收尾差 ¥' . number_format($aaMaxTail, 2) . '）');
					}
				}
			}

			// 会员余额抵扣（行锁校验 → 扣减 → 流水）
			if ($balanceUsed > 0) {
				$m = $db->createCommand(
					'SELECT id, name, balance, total_consume, consume_count FROM tbl_members
					  WHERE id = :id AND shop_code = :c FOR UPDATE',
					[':id' => $memberId, ':c' => $shopCode])->queryOne();
				if (!$m) throw new \Exception('会员不存在或不属于本店');
				$avail = round((float)$m['balance'], 2);
				if ($balanceUsed > $avail + 0.001) {
					throw new \Exception('会员余额不足（可用 ¥' . number_format($avail, 2) . '）');
				}
				$memberName = (string)$m['name'];
				$db->createCommand()->update('tbl_members', [
					'balance'       => round($avail - $balanceUsed, 2),
					'total_consume' => round((float)$m['total_consume'] + $balanceUsed, 2),
					'consume_count' => (int)$m['consume_count'] + 1,
					'updated_at'    => date('Y-m-d H:i:s'),
				], ['id' => $memberId])->execute();
				$db->createCommand()->insert('tbl_member_logs', [
					'member_id'     => $memberId,
					'type'          => '消费',
					'title'         => '堂食·' . $tableNo . '桌',
					'amount'        => -$balanceUsed,
					'pay_method'    => '会员余额',
					'points_change' => 0,
					'status'        => '已完成',
					'remark'        => '收银端结账抵扣 · 单号 ' . $orderNo,
					'created_at'    => date('Y-m-d H:i:s'),
				])->execute();
			}

			// 记一笔分笔收款
			$rowMethod = $amount > 0 ? $method : '会员余额';
			$db->createCommand()->insert('tbl_order_payment', [
				'store_id'      => 1,
				'shop_code'     => $shopCode,
				'order_id'      => $orderId,
				'order_no'      => $orderNo,
				'pay_seq'       => $paySeq,
				'method'        => $rowMethod,
				'amount'        => $amount,
				'balance_used'  => $balanceUsed,
				'change_amount' => $amount > 0 ? $change : 0,
				'tendered_amount' => $amount > 0 ? $tendered : 0,
				'payer_seq'     => $payerSeq,
				'payer_name'    => $payerName,
				'share_amount'  => $shareAmount,
				'aa_plan_total' => $aaPlanTotal,
				'member_id'     => $balanceUsed > 0 ? $memberId : 0,
				'member_name'   => $memberName,
				'status'        => 'success',
				'operator_id'   => 0,
				'operator_name' => (string)$ctx['opName'],
				'remark'        => $remark,
				'paid_at'       => date('Y-m-d H:i:s'),
				'created_at'    => date('Y-m-d H:i:s'),
				'updated_at'    => date('Y-m-d H:i:s'),
			])->execute();

			$received = round($received + $amount, 2);
			$receivedBalance = round($receivedBalance + $balanceUsed, 2);
			$remain = round($total - $received - $receivedBalance, 2);
			$settled = $remain <= 0.01;

			// 积分倍率：订单收齐时按「实收合计 × 会员等级积分倍率」一次性发积分。
			// 订单「进行中 → 已结账」只发生一次（上方已按状态拦截重复收款），天然防重发。
			$pointsGiven = 0;
			if ($settled && $memberId > 0) {
				$mp = $db->createCommand('SELECT name, level FROM tbl_members WHERE id = :i AND shop_code = :c',
					[':i' => $memberId, ':c' => $shopCode])->queryOne();
				if ($mp) {
					if ($memberName === '') $memberName = (string)$mp['name'];
					$lvRate = $db->createCommand('SELECT points_rate FROM tbl_member_level WHERE shop_code = :c AND name = :n',
						[':c' => $shopCode, ':n' => (string)$mp['level']])->queryScalar();
					$rate = max(1, (int)($lvRate ?: 1));
					$paidAll = round($received + $receivedBalance, 2);
					$pointsGiven = (int)floor($paidAll * $rate);
					if ($pointsGiven > 0) {
						$db->createCommand('UPDATE tbl_members SET points = points + :p, updated_at = :t WHERE id = :i AND shop_code = :c',
							[':p' => $pointsGiven, ':i' => $memberId, ':c' => $shopCode, ':t' => date('Y-m-d H:i:s')])->execute();
						$db->createCommand()->insert('tbl_member_logs', [
							'member_id'     => $memberId,
							'type'          => '积分',
							'title'         => '消费积分',
							'amount'        => 0,
							'pay_method'    => '',
							'points_change' => $pointsGiven,
							'status'        => '已完成',
							'remark'        => '消费 ¥' . number_format($paidAll, 2) . ' × ' . $rate . ' 倍 · 单号 ' . $orderNo,
							'created_at'    => date('Y-m-d H:i:s'),
						])->execute();
					}
				}
			}

			// 汇总支付方式：各笔实收方式去重 + 会员余额
			$methods = $db->createCommand(
				"SELECT DISTINCT method FROM tbl_order_payment
				  WHERE order_id = :o AND status = 'success' AND amount > 0",
				[':o' => $orderId])->queryColumn();
			if ($receivedBalance > 0) $methods[] = '会员余额';
			$finalPay = implode('+', array_values(array_unique($methods))) ?: '会员余额';

			$orderChangeTotal = round((float)$order['ChangeAmount'] + ($amount > 0 ? $change : 0), 2);
			$orderTenderedTotal = round((float)($order['TenderedAmount'] ?? 0) + ($amount > 0 ? $tendered : 0), 2);
			$upd = [
				'PayMethod'      => $finalPay,
				'Cashier'        => (string)$ctx['opName'],
				'ReceivedAmount' => $received,
				'BalanceUsed'    => $receivedBalance,
				'ChangeAmount'   => $orderChangeTotal,
				'TenderedAmount' => $orderTenderedTotal,
			];
			if ($balanceUsed > 0) {
				$upd['MemberId'] = $memberId;
				$upd['MemberName'] = $memberName;
			}
			if ($settled) {
				$upd['Status'] = '已结账';
			}
			$db->createCommand()->update('tbl_orders', $upd, ['Id' => $orderId])->execute();

			if ($settled) {
				// 并台组：组内其余订单一起置「已结账」（实收记在主单，各自 Amount 保留供对账统计）
				if ($childIds) {
					$phs = [];
					$b = [':pm' => $finalPay, ':sc' => $shopCode];
					foreach ($childIds as $i => $cid) {
						$phs[] = ':c' . $i;
						$b[':c' . $i] = (int)$cid;
					}
					$db->createCommand(
						"UPDATE tbl_orders SET Status = '已结账', PayMethod = :pm
						  WHERE Id IN (" . implode(',', $phs) . ") AND shop_code = :sc", $b)->execute();
				}
				// 组内所有桌一起置「待清台」，并解除并台标记
				$allIds = array_merge([$orderId], $childIds);
				$phs2 = [];
				$b2 = [':sc' => $shopCode];
				foreach ($allIds as $i => $tid) {
					$phs2[] = ':t' . $i;
					$b2[':t' . $i] = (int)$tid;
				}
				$db->createCommand(
					"UPDATE tbl_tables SET Status = '待清台', MergeTo = 0
					  WHERE OrderId IN (" . implode(',', $phs2) . ") AND shop_code = :sc", $b2)->execute();
			}

			// 点餐宝/移动端最终收齐：在同一事务内写 settle 前台打印事件。
			// 主收银机自身结账不在此生成（它走本地打印），避免重复出两张结账单。
			$settlePrintEventId = '';
			$settlePrintStatus = '';
			$settlePrintTaskId = 0;
			if ($settled && $this->isMobileSource((string)($ctx['device'] ?? ''))) {
				$settleRequestId = 'settle:' . $shopCode . ':' . $orderId;
				$existingEventId = $db->createCommand(
					'SELECT event_id FROM tbl_print_events WHERE shop_code = :c AND request_id = :r LIMIT 1',
					[':c' => $shopCode, ':r' => $settleRequestId])->queryScalar();
				if ($existingEventId !== false && (string)$existingEventId !== '') {
					// 同一订单的自动 settle 事件已存在（理论上的重试窗口）→ 复用，绝不写第二张。
					$settlePrintEventId = (string)$existingEventId;
				} else {
					$settleEvent = $this->buildSettlePrintEventPayload(
						$db, $shopCode, $order, array_merge([$orderId], $childIds), [
							'total'          => $total,
							'serviceFee'     => $orderFee,
							'promoAmount'    => $orderPromo,
							'memberDiscount' => $orderMbr,
							'couponDiscount' => $orderCpn,
							'received'       => $received,
							'receivedBalance' => $receivedBalance,
							'change'         => $orderChangeTotal,
							'tendered'       => $orderTenderedTotal,
							'payMethod'      => $finalPay,
							'pointsGiven'    => $pointsGiven,
							'memberName'     => $memberName,
						], $ctx, $settleRequestId);
					try {
						$settlePrintEventId = $this->appendPrintEvent(
							$db, $shopCode, $settleEvent,
							hash('sha256', json_encode($settleEvent, JSON_UNESCAPED_UNICODE)));
					} catch (\Throwable $pe) {
						throw new \Exception('E_SETTLE_PRINT_EVENT_FAILED: 结账单打印事件写入失败，本次结账已回滚，请重试', 0, $pe);
					}
				}
				$settlePrintStatus = 'queued';
			}

			$isQuickOrder = trim((string)$tableNo) === '' || trim((string)$tableNo) === '0000';
			$finalMessage = $settled ? ($isQuickOrder ? '结账成功' : '结账成功，桌台已置为待清台') : '收款成功';
			$responseData = [
				'orderId'         => $orderId,
				'orderNo'         => $orderNo,
				'tableNo'         => $tableNo,
				'total'           => $total,
				'serviceFee'      => round((float)$orderFee ?? 0, 2),
				'promoId'         => $promoId,
				'promoName'       => $promoName,
				'promoAmount'     => $orderPromo,
				'memberDiscount'  => $orderMbr,
				'memberLevel'     => (string)($order['MemberLevel'] ?? ''),
				'couponId'        => $couponId,
				'couponName'      => $couponName,
				'couponDiscount'  => $orderCpn,
				'pointsGiven'     => $pointsGiven,
				'paySeq'          => $paySeq,
				'thisPay'         => $thisPay,
				'paidAmount'      => $amount,                 // 兼容旧字段：本笔净收款
				'tenderedAmount'  => $tendered,               // 顾客实付/交付（净收款+找零）
				'netAppliedAmount'=> $thisPay,                // 本笔实际抵销订单金额（含会员余额）
				'balanceUsed'     => $balanceUsed,
				'memberName'      => $memberName,
				'changeAmount'    => $change,
				'received'        => $received,
				'receivedBalance' => $receivedBalance,
				'remain'          => max(0, $remain),
				'payMethod'       => $finalPay,
				'settled'         => $settled,
				'printEventId'    => $settlePrintEventId,
				'frontPrintStatus'=> $settlePrintStatus,
				'frontPrintTaskId'=> $settlePrintTaskId,
				'clientActionId'  => $clientActionId,
			];

			// 收款幂等记录：与支付/余额/积分在同一事务内落快照；并发同键由唯一键兜底，
			// 冲突时整笔收款回滚（会员余额、积分、支付流水均不会重复）。
			if ($clientActionId !== '') {
				$this->clientActionRecord(
					$db, $shopCode, $clientActionId, $clientActionType,
					$payloadHash !== '' ? $payloadHash : hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE)),
					['success' => true, 'message' => $finalMessage, 'data' => $responseData]
				);
			}

			$tx->commit();
		} catch (\Exception $e) {
			if ($tx && $tx->isActive) $tx->rollBack();
			if (strpos($e->getMessage(), 'E_ACTION_IN_FLIGHT') !== false) {
				return ['ok' => false, 'inFlight' => true, 'message' => '请求处理中，请稍后重试'];
			}
			return ['ok' => false, 'message' => $e->getMessage()];
		}

		// 操作日志（每笔收款都留痕；收齐则记为「桌台结账」）
		$detail = '¥' . $thisPay . ' · ' . ($amount > 0 ? $method : '会员余额');
		if ($orderFee > 0.001) $detail .= ' · 含服务费¥' . $orderFee . ($serviceMode !== '' ? '（' . $serviceMode . '）' : '');
		if ($orderPromo > 0.001) $detail .= ' · 优惠-¥' . number_format($orderPromo, 2);
		if ($orderMbr > 0.001) $detail .= ' · 会员折扣-¥' . number_format($orderMbr, 2) . (string)($order['MemberLevel'] ?? '');
		if ($orderCpn > 0.001) $detail .= ' · ' . $couponName . '-¥' . number_format($orderCpn, 2);
		if ($pointsGiven > 0) $detail .= ' · 积分+' . $pointsGiven;
		if ($balanceUsed > 0) $detail .= ' · ' . $memberName . '余额抵 ¥' . $balanceUsed;
		if ($change > 0) $detail .= ' · 实收¥' . $amount . ' 找零¥' . $change;
		if ($payerName !== '') $detail .= ' · ' . $payerName . ($payerSeq > 0 ? '（第' . $payerSeq . '位）' : '');
		$detail .= $settled ? ' · 已收齐' : ' · 已收¥' . $received . ' 余¥' . $remain;
		$this->writeOpLog($ctx['opNo'], $settled ? '桌台结账' : '桌台收款', $tableNo,
			$detail, '重要', $ctx['device'], $ctx['opName']);
		// 建单日志只在事务提交成功后写，回滚不留成功类日志。
		if ($quickCreated) {
			$this->writeOpLog($ctx['opNo'], '收银直接收款', '收银点餐',
				"首次收款建单 · 单号 {$orderId} · ¥" . number_format($quickOpen, 2),
				'', $ctx['device'], $ctx['opName']);
		}

		return ['ok' => true, 'message' => $finalMessage, 'data' => $responseData];
	}


	/**
	 * 累加优惠活动统计（用单数 / 让利额）
	 *   - used_count / benefit_total：累计
	 *   - used_month / benefit_month：本月（按 stat_month 判断跨月，跨月先归零再计）
	 */
	private function bumpPromoStat($shopCode, $promoId, $amount)
	{
		if ($promoId <= 0 || $amount <= 0.001) return;
		$db = \Yii::$app->db;
		$row = $db->createCommand(
			'SELECT id, stat_month FROM tbl_promotions WHERE id = :i AND shop_code = :c',
			[':i' => $promoId, ':c' => $shopCode])->queryOne();
		if (!$row) return;   // 活动不存在或不属于本店 → 不统计
		$statMonth = (string)($row['stat_month'] ?? '');

		$month = date('Y-m');
		$amt = number_format($amount, 2, '.', '');
		$pid = (int)$promoId;
		if ($statMonth !== $month) {
			$sql = "UPDATE tbl_promotions SET used_count = used_count + 1,
			           benefit_total = benefit_total + {$amt},
			           used_month = 1, benefit_month = {$amt}, stat_month = '{$month}'
			         WHERE id = {$pid} AND shop_code = :c";
		} else {
			$sql = "UPDATE tbl_promotions SET used_count = used_count + 1,
			           benefit_total = benefit_total + {$amt},
			           used_month = used_month + 1, benefit_month = benefit_month + {$amt}
			         WHERE id = {$pid} AND shop_code = :c";
		}
		$db->createCommand($sql, [':c' => $shopCode])->execute();
	}


	/** 订单收款进度（结账页 / AA 分账面板初始化） */
	private function orderPayInfoCore($ctx, $data)
	{
		$db = \Yii::$app->db;
		$shopCode = $ctx['shopCode'];
		$orderId = (int)($data['orderId'] ?? 0);
		if ($orderId <= 0) {
			return ['ok' => false, 'message' => '缺少订单号'];
		}

		$order = $db->createCommand('SELECT * FROM tbl_orders WHERE Id = :id AND shop_code = :c',
			[':id' => $orderId, ':c' => $shopCode])->queryOne();
		if (!$order) {
			return ['ok' => false, 'message' => '订单不存在'];
		}
		// 并台组：从单一律按主单口径展示收款进度
		if ((int)($order['merged_into_id'] ?? 0) > 0) {
			$orderId = (int)$order['merged_into_id'];
			$order = $db->createCommand('SELECT * FROM tbl_orders WHERE Id = :id AND shop_code = :c',
				[':id' => $orderId, ':c' => $shopCode])->queryOne();
			if (!$order) {
				return ['ok' => false, 'message' => '并台主订单不存在'];
			}
		}
		$groupAmount = (float)$db->createCommand(
			"SELECT COALESCE(SUM(Amount),0) FROM tbl_orders
			  WHERE shop_code = :c AND merged_into_id = :m AND Status = '进行中'",
			[':c' => $shopCode, ':m' => $orderId])->queryScalar();

		$rows = $db->createCommand(
			"SELECT id, pay_seq, method, amount, balance_used, change_amount, payer_seq, payer_name,
			        share_amount, member_id, member_name, remark, operator_name, paid_at
			   FROM tbl_order_payment
			  WHERE order_id = :o AND status = 'success'
			  ORDER BY pay_seq ASC",
			[':o' => $orderId])->queryAll();

		$payments = [];
		$received = 0.0;
		$receivedBalance = 0.0;
		foreach ($rows as $r) {
			$received = round($received + (float)$r['amount'], 2);
			$receivedBalance = round($receivedBalance + (float)$r['balance_used'], 2);
			$payments[] = [
				'id'           => (int)$r['id'],
				'paySeq'       => (int)$r['pay_seq'],
				'method'       => (string)$r['method'],
				'amount'       => round((float)$r['amount'], 2),
				'balanceUsed'  => round((float)$r['balance_used'], 2),
				'changeAmount' => round((float)$r['change_amount'], 2),
				'payerSeq'     => (int)$r['payer_seq'],
				'payerName'    => (string)$r['payer_name'],
				'shareAmount'  => round((float)$r['share_amount'], 2),
				'memberName'   => (string)$r['member_name'],
				'operator'     => (string)$r['operator_name'],
				'paidAt'       => (string)$r['paid_at'],
			];
		}

		// 应收 = 菜品金额 + 服务费 − 活动让利 − 会员折扣 − 券抵扣（首笔收款时落到订单行）
		$orderFee = round((float)$order['ServiceFee'], 2);
		$orderPromo = round((float)($order['PromoAmount'] ?? 0), 2);
		$orderMbr = round((float)($order['MemberDiscount'] ?? 0), 2);
		$orderCpn = round((float)($order['CouponDiscount'] ?? 0), 2);
		$total = round((float)$order['Amount'] + $groupAmount + $orderFee - $orderPromo - $orderMbr - $orderCpn, 2);
		$remain = round($total - $received - $receivedBalance, 2);

		return ['ok' => true, 'message' => '', 'data' => [
			'orderId'         => $orderId,
			'orderNo'         => (string)$order['OrderNo'],
			'pickupNo'        => (string)$db->createCommand(
				'SELECT pickup_no FROM tbl_pickups WHERE shop_code = :c AND order_id = :o ORDER BY id DESC LIMIT 1',
				[':c' => $shopCode, ':o' => $orderId])->queryScalar(),
			'tableNo'         => (string)$order['TableNo'],
			'status'          => (string)$order['Status'],
			'total'           => $total,
			'serviceFee'      => $orderFee,
			'promoId'         => (int)($order['PromoId'] ?? 0),
			'promoName'       => (string)($order['PromoName'] ?? ''),
			'promoAmount'     => $orderPromo,
			'memberDiscount'  => $orderMbr,
			'memberLevel'     => (string)($order['MemberLevel'] ?? ''),
			'couponId'        => (int)($order['CouponId'] ?? 0),
			'couponName'      => (string)($order['CouponName'] ?? ''),
			'couponDiscount'  => $orderCpn,
			'serviceRate'     => round((float)$order['ServiceRate'], 2),
			'serviceMode'     => (string)$order['ServiceMode'],
			'taxAmount'       => round((float)$order['TaxAmount'], 2),
			'received'        => $received,
			'receivedBalance' => $receivedBalance,
			'remain'          => max(0, $remain),
			'settled'         => trim((string)$order['Status']) === '已结账',
			'payMethod'       => (string)$order['PayMethod'],
			'memberId'        => (int)$order['MemberId'],
			'memberName'      => (string)$order['MemberName'],
			'payments'        => $payments,
		]];
	}


	// ==================== 收银端桌台接口（按机器码定位店铺，无需登录令牌）====================
	// 说明：收银端用 App.post 调用；操作人工号由页面传入（operatorNo），服务端据此记日志。
	// 路由：table-list / table-save / table-open / table-clean / table-reserve / table-move / table-merge

	/** 桌台列表 路由：index.php?r=tblgoods/table-list */
	public function actionTableList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		return ['success' => true, 'data' => $this->tableListCore($this->currentShopCode())];
	}

	/** 桌台变更指纹 路由：index.php?r=tblgoods/table-ping
	 *  收银端桌台图 1.5 秒轻量轮询：指纹（菜品/订单/桌台聚合）有变化才拉全量 table-list，
	 *  替代旧的 15 秒全量轮询 —— 顾客扫码下单/加菜后约 1.5 秒内自动出现在桌台图。 */
	public function actionTablePing()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$c = $this->currentShopCode();
		// 废弃桌台清理随 1.5 秒轮询顺带执行：按店铺节流到 60 秒一次，平时几乎零开销；
		// 真有释放时指纹会变，收银端自动拉全量桌台图并弹出提示
		static $lastSweep = [];
		if (($lastSweep[$c] ?? 0) + 60 <= time()) {
			$lastSweep[$c] = time();
			try { $this->zombieSweep(\Yii::$app->db, $c); } catch (\Throwable $e) { /* 不影响指纹 */ }
		}
		$r = \Yii::$app->db->createCommand(
			"SELECT
			   (SELECT COALESCE(MAX(id),0)   FROM tbl_order_items WHERE shop_code = :c1) AS it,
			   (SELECT COALESCE(MAX(Id),0)   FROM tbl_orders      WHERE shop_code = :c2) AS od,
			   (SELECT COUNT(*)              FROM tbl_tables      WHERE shop_code = :c3) AS tc,
			   (SELECT COALESCE(ROUND(SUM(Amount)*100),0) FROM tbl_tables WHERE shop_code = :c4) AS ta,
			   (SELECT COALESCE(SUM(Status <> '空闲'),0)  FROM tbl_tables WHERE shop_code = :c5) AS tb",
			[':c1' => $c, ':c2' => $c, ':c3' => $c, ':c4' => $c, ':c5' => $c])->queryOne();
		return ['success' => true, 'data' => ['fingerprint' => md5(implode('|', $r))]];
	}


	/** 新增/编辑桌台 路由：index.php?r=tblgoods/table-save */
	public function actionTableSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->tableSaveCore($this->posTableCtx($data), $data);
		return ['success' => $r['ok'], 'message' => $r['message'], 'data' => !empty($r['ok']) ? ($r['data'] ?? null) : null];
	}


	/** 开台 路由：index.php?r=tblgoods/table-open */
	public function actionTableOpen()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$rawBody = (string)\Yii::$app->request->getRawBody();
		$data = json_decode($rawBody, true) ?: [];
		$clientActionId = trim((string)($data['clientActionId'] ?? ''));
		$shopCode = $this->currentShopCode();
		if ($clientActionId !== '') {
			$guard = $this->clientActionGuard($shopCode, $clientActionId, 'table-open', $rawBody);
			if ($guard !== null) return $guard;
		}
		$r = $this->withOrderKey($this->tableOpenCore(
			$this->posTableCtx($data), $data, $clientActionId,
			$clientActionId !== '' ? hash('sha256', $rawBody) : ''
		));
		if (!empty($r['inFlight'])) {
			// 并发首事务未提交 → 再查一次快照；已提交则返回首次结果，否则 409 退避。
			if ($clientActionId !== '') {
				$again = $this->clientActionGuard($shopCode, $clientActionId, 'table-open', $rawBody);
				if ($again !== null) return $again;
			}
			return $this->clientActionError(409, 'E_ACTION_IN_FLIGHT', (string)($r['message'] ?? '请求处理中，请稍后重试'));
		}
		if (empty($r['ok']) && $clientActionId !== '') {
			// 并发同键：首笔已提交、本笔在桌台行锁后看到「已占用」→ 返回首次快照。
			$again = $this->clientActionGuard($shopCode, $clientActionId, 'table-open', $rawBody);
			if ($again !== null) return $again;
		}
		$out = is_array($r['data'] ?? null) ? $r['data'] : [];
		if (!empty($r['requiresChoice'])) {
			$out['requiresChoice'] = true;
		}
		return ['success' => !empty($r['ok']), 'message' => (string)($r['message'] ?? ''), 'data' => !empty($r['ok']) ? $out : null];
	}


	/** 清台 / 取消预订 路由：index.php?r=tblgoods/table-clean */
	public function actionTableClean()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->tableCleanCore($this->posTableCtx($data), $data);
		return ['success' => $r['ok'], 'message' => $r['message'], 'data' => !empty($r['ok']) ? ($r['data'] ?? null) : null];
	}


	/** 撤台（进行中订单整单作废） 路由：index.php?r=tblgoods/table-order-cancel */
	public function actionTableOrderCancel()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->tableOrderCancelCore($this->posTableCtx($data), $data);
		$out = [
			'success' => $r['ok'],
			'message' => $r['message'],
			'data' => !empty($r['ok']) ? ($r['data'] ?? null) : null,
		];
		if (!empty($r['code'])) {
			// code 供 C# SaveResultDto 透传给页面；errorCode 与各端新接口命名保持一致
			$out['code'] = (string)$r['code'];
			$out['errorCode'] = (string)$r['code'];
		}
		return $out;
	}


	/**
	 * 撤单审计记录查询（仅老板/店长/管理员）
	 * 路由：index.php?r=tblgoods/cancel-audits
	 * POST JSON: { page, pageSize, dateFrom, dateTo, operatorNo, orderMode, keyword }
	 */
	public function actionCancelAudits()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$viewer = $this->requestTokenCashier();
		if (!$viewer || !in_array((string)$viewer['role'], ['老板', '店长', '管理员'], true)) {
			return $this->clientActionError(403, 'E_CANCEL_AUDIT_FORBIDDEN',
				'仅老板/店长可查看撤单记录');
		}

		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$page = max(1, (int)($data['page'] ?? 1));
		$pageSize = (int)($data['pageSize'] ?? 20);
		if ($pageSize < 1 || $pageSize > 50) $pageSize = 20;

		$where = ['a.shop_code = :c'];
		$params = [':c' => $shopCode];
		$dateFrom = trim((string)($data['dateFrom'] ?? ''));
		$dateTo = trim((string)($data['dateTo'] ?? ''));
		if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
			$where[] = 'a.canceled_at >= :df';
			$params[':df'] = $dateFrom . ' 00:00:00';
		}
		if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
			$where[] = 'a.canceled_at < :dt';
			$params[':dt'] = date('Y-m-d', strtotime($dateTo) + 86400) . ' 00:00:00';
		}
		$operatorNo = trim((string)($data['operatorNo'] ?? ''));
		if ($operatorNo !== '') {
			$where[] = 'a.operator_no = :op';
			$params[':op'] = $operatorNo;
		}
		$orderMode = trim((string)($data['orderMode'] ?? ''));
		if (in_array($orderMode, ['quick', 'table'], true)) {
			$where[] = 'a.order_mode = :mode';
			$params[':mode'] = $orderMode;
		}
		$keyword = trim((string)($data['keyword'] ?? ''));
		if ($keyword !== '') {
			$where[] = '(a.order_no LIKE :kw OR a.table_no LIKE :kw OR a.reason LIKE :kw OR a.operator_name LIKE :kw)';
			$params[':kw'] = '%' . $keyword . '%';
		}
		$w = ' WHERE ' . implode(' AND ', $where);

		$total = (int)$db->createCommand(
			'SELECT COUNT(*) FROM tbl_order_cancel_audits a' . $w, $params)->queryScalar();
		$sumAmount = round((float)$db->createCommand(
			'SELECT COALESCE(SUM(a.total_amount),0) FROM tbl_order_cancel_audits a' . $w, $params
		)->queryScalar(), 2);

		$rows = $db->createCommand(
			'SELECT a.* FROM tbl_order_cancel_audits a' . $w
			. ' ORDER BY a.id DESC LIMIT ' . (($page - 1) * $pageSize) . ', ' . $pageSize,
			$params)->queryAll();

		$list = [];
		foreach ($rows as $r) {
			$items = json_decode((string)($r['items_snapshot'] ?? ''), true);
			$list[] = [
				'id'               => (int)$r['id'],
				'batchId'          => (string)$r['cancel_batch_id'],
				'orderId'          => (int)$r['order_id'],
				'orderNo'          => (string)$r['order_no'],
				'orderMode'        => (string)$r['order_mode'],
				'tableId'          => (int)$r['table_id'],
				'tableNo'          => (string)$r['table_no'],
				'operatorNo'       => (string)$r['operator_no'],
				'operatorName'     => (string)$r['operator_name'],
				'operatorRole'     => (string)$r['operator_role'],
				'device'           => (string)$r['device'],
				'reason'           => (string)$r['reason'],
				'items'            => is_array($items) ? $items : [],
				'itemCount'        => (int)$r['item_count'],
				'totalAmount'      => round((float)$r['total_amount'], 2),
				'passwordRequired' => (int)$r['password_required'] === 1,
				'passwordVerified' => (int)$r['password_verified'] === 1,
				'clientActionId'   => (string)$r['client_action_id'],
				'canceledAt'       => (string)$r['canceled_at'],
				'requestIp'        => (string)$r['request_ip'],
			];
		}

		$operators = [];
		foreach ($db->createCommand(
			'SELECT operator_no, MAX(operator_name) AS operator_name
			   FROM tbl_order_cancel_audits WHERE shop_code = :c
			  GROUP BY operator_no ORDER BY operator_no ASC',
			[':c' => $shopCode])->queryAll() as $op) {
			if ((string)$op['operator_no'] === '') continue;
			$operators[] = [
				'operatorNo'   => (string)$op['operator_no'],
				'operatorName' => (string)$op['operator_name'],
			];
		}

		return $this->bossOk([
			'list'      => $list,
			'total'     => $total,
			'page'      => $page,
			'pageSize'  => $pageSize,
			'pages'     => max(1, (int)ceil($total / $pageSize)),
			'summary'   => ['count' => $total, 'amount' => $sumAmount],
			'operators' => $operators,
		]);
	}


	/** 旧版客户端兼容：收银点餐不再创建 0000 桌台，首次提交菜品时才按快餐单建单。 */
	public function actionTableDefault()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		return ['success' => true, 'message' => '收银点餐无需桌台', 'data' => [
			'orderMode' => 'quick',
			'tableId' => 0,
			'tableNo' => '',
			'area' => '收银点餐',
			'people' => 0,
			'waiter' => '',
			'orderId' => 0,
			'state' => 'new',
			'resumed' => false,
		]];
	}


	/** 新增预订 路由：index.php?r=tblgoods/table-reserve */
	public function actionTableReserve()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->tableReserveCore($this->posTableCtx($data), $data);
		return ['success' => $r['ok'], 'message' => $r['message'], 'data' => !empty($r['ok']) ? ($r['data'] ?? null) : null];
	}


	/** 换台 路由：index.php?r=tblgoods/table-move */
	public function actionTableMove()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->tableMoveCore($this->posTableCtx($data), $data);
		return ['success' => $r['ok'], 'message' => $r['message'], 'data' => !empty($r['ok']) ? ($r['data'] ?? null) : null];
	}


	/** 并台 路由：index.php?r=tblgoods/table-merge */
	public function actionTableMerge()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->tableMergeCore($this->posTableCtx($data), $data);
		return ['success' => $r['ok'], 'message' => $r['message'], 'data' => !empty($r['ok']) ? ($r['data'] ?? null) : null];
	}


	public function actionTableOrderDetail()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->withOrderKey($this->tableOrderDetailCore($this->posTableCtx($data), $data), (int)($data['orderId'] ?? 0));
		return ['success' => $r['ok'], 'message' => $r['message'] ?? '', 'data' => !empty($r['ok']) ? ($r['data'] ?? null) : null];
	}


	/** 点菜 / 加菜下单 路由：index.php?r=tblgoods/table-order-submit */
	public function actionTableOrderSubmit()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$rawBody = \Yii::$app->request->getRawBody();
		$data = json_decode($rawBody, true) ?: [];

		// 业务幂等三态判定（C33-01/R-2.2 表格）：写业务数据之前；
		// 命中快照原样返回首次响应（HTTP 200），不重复执行业务
		$clientActionId = trim((string)($data['clientActionId'] ?? ''));
		if ($clientActionId !== '') {
			$guard = $this->clientActionGuard($this->currentShopCode(), $clientActionId, 'table-order-submit', $rawBody);
			if ($guard !== null) return $guard;
		}

		$r = $this->withOrderKey(
			$this->tableOrderSubmitCore($this->posTableCtx($data), $data, $clientActionId, hash('sha256', (string)$rawBody)),
			(int)($data['orderId'] ?? 0));
		// 并发首事务未提交（快照暂不可见）→ 409 E_ACTION_IN_FLIGHT，客户端退避重试
		if (!empty($r['inFlight'])) {
			return $this->clientActionError(409, 'E_ACTION_IN_FLIGHT', (string)($r['message'] ?? '请求处理中，请稍后重试'));
		}
		return ['success' => $r['ok'], 'message' => $r['message'], 'data' => !empty($r['ok']) ? ($r['data'] ?? null) : null];
	}


	/**
	 * 退菜（点餐宝/收银端：进行中订单按行退菜） 路由：index.php?r=tblgoods/order-item-return
	 * POST JSON: { orderId, itemId, qty, reason, operatorNo, device, returnPassword? }
	 * 规则：
	 *   - 仅「进行中」订单可退；店长/管理员/老板免密，其余角色须带本人退菜密码（店长端员工账号中设置）
	 *   - 已上桌数量（served_qty）不可退；退菜后重算订单金额并回补库存
	 *   - 写操作日志，所有端（收银机/点餐宝）共享同一份账
	 */
	public function actionOrderItemReturn()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$ctx = $this->posTableCtx($data);
		$db = \Yii::$app->db;

		$orderId = (int)($data['orderId'] ?? 0);
		$itemId  = (int)($data['itemId'] ?? 0);
		$qty     = (int)($data['qty'] ?? 0);
		$reason  = mb_substr(trim((string)($data['reason'] ?? '顾客改单')), 0, 100);

		// 权限：店长/管理员免密；收银员等须输入本人退菜密码
		$op = $this->findCashier($ctx['opNo']);
		if (!$op) {
			return ['success' => false, 'code' => 'NO_OPERATOR', 'message' => '未识别到操作员，请重新登录'];
		}
		$rpState = $this->checkReturnPassword($op, (string)($data['returnPassword'] ?? ''));
		if ($rpState !== true) {
			$msgMap = [
				'NO_RETURN_PWD'  => '该账号尚未设置退菜密码，请让店长在员工账号中设置',
				'NEED_RETURN_PWD' => '退菜需要输入退菜密码',
				'BAD_RETURN_PWD' => '退菜密码不正确',
			];
			return ['success' => false, 'code' => $rpState, 'message' => $msgMap[$rpState] ?? '退菜未授权'];
		}

		if ($orderId <= 0 || $itemId <= 0 || $qty <= 0) {
			return ['success' => false, 'message' => '参数错误'];
		}

		try {
			$svc = new \app\services\order\OrderReversalService(
				$db, (string)$ctx['shopCode'], (string)$ctx['opNo'], (string)$op->name,
				(string)$ctx['device'], 'pos', $this->requestLocale());
			return $svc->returnItems(
				$orderId,
				[['itemId' => $itemId, 'qty' => $qty]],
				$reason,
				trim((string)($data['clientActionId'] ?? '')),
				hash('sha256', (string)\Yii::$app->request->getRawBody())
			);
		} catch (\app\services\order\ReversalException $e) {
			return ['success' => false, 'code' => $e->errorCode(), 'message' => $e->getMessage()];
		}
	}


	/**
	 * 校验退菜/撤单密码（员工个人密码，店长端员工账号中设置，4-8 位数字）
	 * - 默认模式（退菜单行）：店长 / 管理员 / 老板免密，其余角色比对本人 return_password_hash
	 * - requireForAllRoles=true（撤单/撤台）：所有角色都必须比对本人密码，未设置密码直接拒绝
	 * @return true|string true=通过，其余为失败原因码（NO_RETURN_PWD / NEED_RETURN_PWD / BAD_RETURN_PWD）
	 */
	private function checkReturnPassword($op, $pwd, bool $requireForAllRoles = false)
	{
		if (!$requireForAllRoles && in_array((string)$op->role, ['店长', '管理员', '老板'], true)) {
			return true;
		}
		$hash = (string)\Yii::$app->db->createCommand(
			'SELECT return_password_hash FROM tbl_cashiers WHERE id = :id LIMIT 1',
			[':id' => (int)$op->id])->queryScalar();
		if ($hash === '') {
			return 'NO_RETURN_PWD';
		}
		$pwd = trim($pwd);
		if ($pwd === '') {
			return 'NEED_RETURN_PWD';
		}
		// 后端同样强制 4-8 位数字，不能只依赖前端输入框校验
		if (preg_match('/^\d{4,8}$/', $pwd) !== 1) {
			return 'BAD_RETURN_PWD';
		}
		return password_verify($pwd, $hash) ? true : 'BAD_RETURN_PWD';
	}


	/** 桌台结账 / 收款（一次性收清剩余） 路由：index.php?r=tblgoods/table-checkout */

	public function actionTableCheckout()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$rawBody = \Yii::$app->request->getRawBody();
		$data = json_decode($rawBody, true) ?: [];
		$clientActionId = trim((string)($data['clientActionId'] ?? ''));
		if ($clientActionId === '') {
			return ['success' => false, 'message' => '缺少 clientActionId（收款幂等键必填）', 'data' => []];
		}
		$shopCode = $this->currentShopCode();
		$guard = $this->clientActionGuard($shopCode, $clientActionId, 'table-checkout', $rawBody);
		if ($guard !== null) return $guard;
		$r = $this->recordPaymentCore(
			$this->posTableCtx($data), $data, $clientActionId, hash('sha256', (string)$rawBody), 'table-checkout');
		if (!empty($r['inFlight'])) {
			$again = $this->clientActionGuard($shopCode, $clientActionId, 'table-checkout', $rawBody);
			if ($again !== null) return $again;
			return $this->clientActionError(409, 'E_ACTION_IN_FLIGHT', '请求处理中，请稍后重试');
		}
		if (empty($r['ok'])) {
			// 并发同键：首笔已提交、本笔在订单锁后失败 → 返回首次快照，不把已成功的收款当失败。
			$again = $this->clientActionGuard($shopCode, $clientActionId, 'table-checkout', $rawBody);
			if ($again !== null) return $again;
		}
		return ['success' => $r['ok'], 'message' => $r['message'], 'data' => !empty($r['ok']) ? ($r['data'] ?? null) : null];
	}


	/** AA 分账 / 分笔收款（可多次调用，收齐自动结账） 路由：index.php?r=tblgoods/pos-order-pay */
	public function actionPosOrderPay()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$rawBody = \Yii::$app->request->getRawBody();
		$data = json_decode($rawBody, true) ?: [];
		$clientActionId = trim((string)($data['clientActionId'] ?? ''));
		if ($clientActionId === '') {
			return ['success' => false, 'message' => '缺少 clientActionId（收款幂等键必填）', 'data' => []];
		}
		$shopCode = $this->currentShopCode();
		$guard = $this->clientActionGuard($shopCode, $clientActionId, 'pos-order-pay', $rawBody);
		if ($guard !== null) return $guard;
		$r = $this->recordPaymentCore(
			$this->posTableCtx($data), $data, $clientActionId, hash('sha256', (string)$rawBody), 'pos-order-pay');
		if (!empty($r['inFlight'])) {
			$again = $this->clientActionGuard($shopCode, $clientActionId, 'pos-order-pay', $rawBody);
			if ($again !== null) return $again;
			return $this->clientActionError(409, 'E_ACTION_IN_FLIGHT', '请求处理中，请稍后重试');
		}
		if (empty($r['ok'])) {
			$again = $this->clientActionGuard($shopCode, $clientActionId, 'pos-order-pay', $rawBody);
			if ($again !== null) return $again;
		}
		return ['success' => $r['ok'], 'message' => $r['message'], 'data' => !empty($r['ok']) ? ($r['data'] ?? null) : null];
	}


	/**
	 * 结账单打印状态查询（点餐宝成功页轮询） 路由：index.php?r=tblgoods/settle-print-status
	 *
	 * 只允许查询当前门店订单；eventId 必须属于该订单，禁止跨店/跨订单读取。
	 */
	public function actionSettlePrintStatus()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$orderId = (int)($data['orderId'] ?? 0);
		$eventId = trim((string)($data['printEventId'] ?? ''));
		if ($orderId <= 0) {
			return $this->clientActionError(400, 'E_PARAM_INVALID', '缺少订单号');
		}
		$shopCode = $this->currentShopCode();
		$db = \Yii::$app->db;
		$order = $db->createCommand(
			'SELECT Id, OrderNo FROM tbl_orders WHERE Id = :o AND shop_code = :c LIMIT 1',
			[':o' => $orderId, ':c' => $shopCode])->queryOne();
		if (!$order) {
			return $this->clientActionError(404, 'E_ORDER_NOT_FOUND', '订单不存在');
		}

		if ($eventId !== '') {
			$event = $db->createCommand(
				"SELECT * FROM tbl_print_events
				  WHERE shop_code = :c AND event_id = :e AND order_id = :o AND event_type = 'settle'
				  ORDER BY id DESC LIMIT 1",
				[':c' => $shopCode, ':e' => $eventId, ':o' => $orderId])->queryOne();
		} else {
			$event = $db->createCommand(
				"SELECT * FROM tbl_print_events
				  WHERE shop_code = :c AND order_id = :o AND event_type = 'settle'
				  ORDER BY id DESC LIMIT 1",
				[':c' => $shopCode, ':o' => $orderId])->queryOne();
		}
		if (!$event) {
			return $this->clientActionError(404, 'E_SETTLE_PRINT_NOT_FOUND', '未找到结账单打印事件');
		}

		$task = $db->createCommand(
			"SELECT * FROM tbl_print_tasks
			  WHERE shop_code = :c AND event_id = :e AND doc_type = 'settle'
			  ORDER BY id DESC LIMIT 1",
			[':c' => $shopCode, ':e' => (string)$event['event_id']])->queryOne();

		$printerName = '';
		if ($task && (int)($task['printer_id'] ?? 0) > 0) {
			$printerName = (string)$db->createCommand(
				'SELECT name FROM tbl_printers WHERE id = :i AND shop_code = :c LIMIT 1',
				[':i' => (int)$task['printer_id'], ':c' => $shopCode])->queryScalar();
		}

		$planStatus = (string)($event['plan_status'] ?? 'pending');
		$eventStatus = in_array($planStatus, ['pending', 'planned', 'skipped', 'failed'], true)
			? $planStatus : 'pending';
		$planError = trim((string)($event['plan_error'] ?? ''));
		$noLines = in_array($planError, ['no_lines', 'unsupported_type'], true);
		$frontDocDisabled = $planError === 'front_doc_disabled';

		if ($task) {
			$taskStatus = (string)($task['status'] ?? 'pending');
			if ($taskStatus === 'expired') $taskStatus = 'failed';
		} elseif ($eventStatus === 'planned') {
			$taskStatus = 'pending';
		} elseif ($eventStatus === 'skipped' && $noLines) {
			// 事件本身无法生成票据，不是「没有前台打印机」，不能误导门店去查打印机。
			$taskStatus = 'failed';
		} elseif ($eventStatus === 'skipped' && $frontDocDisabled) {
			// 门店在打印机设置里未勾选该单据，不是打印机故障。
			$taskStatus = 'skipped_front_doc_disabled';
		} elseif ($eventStatus === 'skipped') {
			$taskStatus = 'skipped_no_printer';
		} elseif ($eventStatus === 'failed') {
			$taskStatus = 'failed';
		} else {
			$taskStatus = 'pending';
		}
		if (!in_array($taskStatus, ['pending', 'claimed', 'done', 'failed', 'uncertain',
			'skipped_no_printer', 'skipped_front_doc_disabled'], true)) {
			$taskStatus = 'pending';
		}

		$error = trim((string)($task['last_error'] ?? ''));
		$code = '';
		if ($taskStatus === 'done') {
			$message = '已发送到打印机';
		} elseif ($taskStatus === 'claimed') {
			$message = '正在打印';
		} elseif ($taskStatus === 'uncertain') {
			$message = '打印结果不确定，请到前台确认';
			$code = 'E_PRINT_UNCERTAIN';
		} elseif ($taskStatus === 'skipped_front_doc_disabled') {
			$message = '该单据未开启前台打印';
			$code = 'E_FRONT_DOC_DISABLED';
		} elseif ($taskStatus === 'skipped_no_printer') {
			if ($planError === 'no_front_printer') {
				$message = '未配置前台打印机，请检查打印设置';
				$code = 'E_FRONT_PRINTER_MISSING';
			} elseif ($planError === 'no_front_agent') {
				$message = '前台打印机所在收银机离线';
				$code = 'E_FRONT_PRINT_AGENT_OFFLINE';
			} elseif ($planError === 'no_front_address') {
				$message = '前台网口打印机地址无效';
				$code = 'E_FRONT_PRINTER_MISSING';
			} elseif ($planError === 'no_front_local_name') {
				$message = '前台 USB 打印机未配置本机名称';
				$code = 'E_FRONT_PRINTER_MISSING';
			} else {
				$message = '未找到可用的前台打印机';
				$code = 'E_FRONT_PRINTER_MISSING';
			}
		} elseif ($taskStatus === 'failed') {
			if ($noLines) {
				$message = '订单无有效菜品，无法生成结账单';
				$code = 'E_SETTLE_PRINT_NOT_FOUND';
			} else {
				$message = '打印失败' . ($error !== '' ? '：' . $error : '');
				$code = 'E_PRINT_FAILED';
			}
		} else {
			$message = '排队中，等待前台打印机';
		}

		return ['success' => true, 'message' => 'ok', 'data' => [
			'orderId'         => $orderId,
			'orderNo'         => (string)($order['OrderNo'] ?? ''),
			'printEventId'    => (string)$event['event_id'],
			'eventStatus'     => $eventStatus,
			'taskStatus'      => $taskStatus,
			'frontPrintTaskId' => $task ? (int)$task['id'] : 0,
			'printerName'     => $printerName,
			'route'           => $task ? (string)($task['route'] ?? '') : '',
			'message'         => $message,
			'errorCode'       => $code,
			'printedAt'       => $task ? (string)($task['done_at'] ?? '') : '',
		]];
	}


	/**
	 * 重打结账单（点餐宝成功页） 路由：index.php?r=tblgoods/settle-reprint
	 *
	 * 只允许已结账订单；每次重打生成独立 settle 事件（requestId 与自动事件隔离），
	 * 使用订单当前结账快照；clientActionId 幂等重试返回同一事件。
	 */
	public function actionSettleReprint()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$rawBody = \Yii::$app->request->getRawBody();
		$data = json_decode($rawBody, true) ?: [];
		$ctx = $this->posTableCtx($data);
		$shopCode = (string)$ctx['shopCode'];
		$orderId = (int)($data['orderId'] ?? 0);
		$clientActionId = trim((string)($data['clientActionId'] ?? ''));
		if ($orderId <= 0) {
			return $this->clientActionError(400, 'E_PARAM_INVALID', '缺少订单号');
		}
		if ($clientActionId !== '' && strlen($clientActionId) > 64) {
			return $this->clientActionError(400, 'E_ACTION_ID_INVALID', 'clientActionId 超长');
		}
		if ($clientActionId !== '') {
			$guard = $this->clientActionGuard($shopCode, $clientActionId, 'settle-reprint', $rawBody);
			if ($guard !== null) return $guard;
		}

		$db = \Yii::$app->db;
		$tx = $db->beginTransaction();
		try {
			$order = $db->createCommand(
				'SELECT * FROM tbl_orders WHERE Id = :o AND shop_code = :c FOR UPDATE',
				[':o' => $orderId, ':c' => $shopCode])->queryOne();
			if (!$order) {
				$tx->rollBack();
				return $this->clientActionError(404, 'E_ORDER_NOT_FOUND', '订单不存在');
			}
			if (trim((string)$order['Status']) !== '已结账') {
				$tx->rollBack();
				return $this->clientActionError(400, 'E_SETTLE_REPRINT_NOT_ALLOWED', '仅已结账订单可重打结账单');
			}

			$childIds = array_map('intval', array_column($db->createCommand(
				'SELECT Id FROM tbl_orders WHERE shop_code = :c AND merged_into_id = :m AND Id <> :o ORDER BY Id ASC',
				[':c' => $shopCode, ':m' => $orderId, ':o' => $orderId])->queryAll(), 'Id'));
			$orderIds = array_merge([$orderId], $childIds);

			$baseAmount = round((float)$db->createCommand(
				'SELECT COALESCE(SUM(Amount),0) FROM tbl_orders
				  WHERE shop_code = :c AND (Id = :o OR merged_into_id = :o)',
				[':c' => $shopCode, ':o' => $orderId])->queryScalar(), 2);
			$serviceFee = round((float)($order['ServiceFee'] ?? 0), 2);
			$promoAmount = round((float)($order['PromoAmount'] ?? 0), 2);
			$memberDiscount = round((float)($order['MemberDiscount'] ?? 0), 2);
			$couponDiscount = round((float)($order['CouponDiscount'] ?? 0), 2);
			$total = round($baseAmount + $serviceFee - $promoAmount - $memberDiscount - $couponDiscount, 2);

			$requestSeed = $clientActionId !== ''
				? $clientActionId
				: ((string)microtime(true) . '|' . bin2hex(random_bytes(6)));
			$requestId = 'settle-reprint:' . sha1($shopCode . '|' . $orderId . '|' . $requestSeed);
			$existingEventId = $db->createCommand(
				'SELECT event_id FROM tbl_print_events WHERE shop_code = :c AND request_id = :r LIMIT 1',
				[':c' => $shopCode, ':r' => $requestId])->queryScalar();
			if ($existingEventId !== false && (string)$existingEventId !== '') {
				$eventId = (string)$existingEventId;
			} else {
				$settleEvent = $this->buildSettlePrintEventPayload(
					$db, $shopCode, $order, $orderIds, [
						'total'          => $total,
						'serviceFee'     => $serviceFee,
						'promoAmount'    => $promoAmount,
						'memberDiscount' => $memberDiscount,
						'couponDiscount' => $couponDiscount,
						'received'       => round((float)($order['ReceivedAmount'] ?? 0), 2),
						'receivedBalance' => round((float)($order['BalanceUsed'] ?? 0), 2),
						'change'         => round((float)($order['ChangeAmount'] ?? 0), 2),
						'tendered'       => round((float)($order['TenderedAmount'] ?? 0), 2),
						'payMethod'      => (string)($order['PayMethod'] ?? ''),
						'pointsGiven'    => 0,
						'memberName'     => (string)($order['MemberName'] ?? ''),
					], $ctx, $requestId);
				try {
					$eventId = $this->appendPrintEvent(
						$db, $shopCode, $settleEvent,
						hash('sha256', json_encode($settleEvent, JSON_UNESCAPED_UNICODE)));
				} catch (\Throwable $pe) {
					throw new \Exception('E_SETTLE_PRINT_EVENT_FAILED: 重打结账单事件写入失败，请重试', 0, $pe);
				}
			}

			$out = [
				'orderId'          => $orderId,
				'printEventId'     => $eventId,
				'frontPrintStatus' => 'queued',
				'frontPrintTaskId' => 0,
			];
			if ($clientActionId !== '') {
				$this->clientActionRecord($db, $shopCode, $clientActionId, 'settle-reprint',
					hash('sha256', (string)$rawBody),
					['success' => true, 'message' => '已提交重打', 'data' => $out]);
			}
			$tx->commit();
			return ['success' => true, 'message' => '已提交重打', 'data' => $out];
		} catch (\Exception $e) {
			if ($tx->isActive) $tx->rollBack();
			if (strpos($e->getMessage(), 'E_ACTION_IN_FLIGHT') !== false) {
				return $this->clientActionError(409, 'E_ACTION_IN_FLIGHT', '请求处理中，请稍后重试');
			}
			if (strpos($e->getMessage(), 'E_SETTLE_PRINT_EVENT_FAILED') !== false) {
				return $this->clientActionError(500, 'E_SETTLE_PRINT_EVENT_FAILED', $e->getMessage());
			}
			return $this->clientActionError(500, 'E_SETTLE_REPRINT_FAILED', $e->getMessage());
		}
	}


	/** 订单收款进度与分笔明细 路由：index.php?r=tblgoods/pos-order-pay-info */
	public function actionPosOrderPayInfo()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->withOrderKey($this->orderPayInfoCore($this->posTableCtx($data), $data), (int)($data['orderId'] ?? 0));
		return ['success' => $r['ok'], 'message' => $r['message'], 'data' => !empty($r['ok']) ? ($r['data'] ?? null) : null];
	}


	/** 会员查询（收银端结账页） 路由：index.php?r=tblgoods/pos-member-lookup */
	public function actionPosMemberLookup()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->memberLookupCore($this->posTableCtx($data), $data);
		return ['success' => $r['ok'], 'message' => $r['message'], 'data' => !empty($r['ok']) ? ($r['data'] ?? null) : null];
	}


	/** 结账页支付方式（收银端动态渲染：启用 + 排序 + 自定义显示名） 路由：index.php?r=tblgoods/pos-pay-methods */
	public function actionPosPayMethods()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$rows = \Yii::$app->db->createCommand(
			'SELECT name, type, display_name, remark FROM tbl_payment_methods
			  WHERE enabled = 1 ORDER BY sort_order, id')->queryAll();
		$list = [];
		foreach ($rows as $r) {
			$list[] = [
				'key'   => (string)$r['name'],
				'label' => trim((string)$r['display_name']) !== '' ? (string)$r['display_name'] : (string)$r['name'],
				'type'  => (string)$r['type'],
			];
		}
		return ['success' => true, 'message' => 'ok', 'data' => ['list' => $list]];
	}


	/**
	 * 储值赠送活动生效校验：enabled + 日期 + 时段 + 周几 + 仅会员。
	 * @return array{ok:bool,reason:string,threshold:float,gift:float,rule:array}
	 */
	private function rechargePromoEligibility($row)
	{
		if ((int)($row['enabled'] ?? 1) !== 1) {
			return ['ok' => false, 'reason' => '活动已停用', 'threshold' => 0.0, 'gift' => 0.0, 'rule' => []];
		}
		$reason = '';
		$today = date('Y-m-d');
		$hhmm = date('H:i');
		$weekday = (int)date('N');
		if (!$this->promoGatePass($row, $today, $hhmm, $weekday, 1, $reason)) {
			return ['ok' => false, 'reason' => $reason, 'threshold' => 0.0, 'gift' => 0.0, 'rule' => []];
		}
		$rule = json_decode((string)($row['rule_json'] ?? ''), true);
		$rule = is_array($rule) ? $rule : [];
		$threshold = round((float)($rule['recharge'] ?? 0), 2);
		$gift = round((float)($rule['giftAmount'] ?? 0), 2);
		if ($threshold <= 0 || $gift < 0) {
			return ['ok' => false, 'reason' => '活动规则无效', 'threshold' => 0.0, 'gift' => 0.0, 'rule' => $rule];
		}
		return ['ok' => true, 'reason' => '', 'threshold' => $threshold, 'gift' => $gift, 'rule' => $rule];
	}


	/**
	 * 充值报价内核：返回本店可用储值活动、门槛、本金、赠送与到账总额。
	 * 指定 promoId 时严格校验（不存在/停用/过期/未生效/未达门槛 → 明确失败）。
	 *
	 * @return array{ok:bool,message:string,plans:array,selected:?array,gift:float,creditAmount:float,promoId:int,promoName:string,threshold:float}
	 */
	private function rechargeQuoteCore($shopCode, $amount, $wantId)
	{
		$db = \Yii::$app->db;
		$rows = $db->createCommand(
			'SELECT * FROM tbl_promotions WHERE shop_code = :c AND ptype = :t ORDER BY id ASC',
			[':c' => $shopCode, ':t' => '储值赠送'])->queryAll();
		$plans = [];
		$best = null;
		$wantRow = null;
		foreach ($rows as $r) {
			$elig = $this->rechargePromoEligibility($r);
			if ($wantId > 0 && (int)$r['id'] === $wantId) {
				$wantRow = ['row' => $r, 'elig' => $elig];
			}
			if (empty($elig['ok'])) continue;
			$plan = [
				'promoId'      => (int)$r['id'],
				'name'         => (string)$r['name'],
				'threshold'    => $elig['threshold'],
				'recharge'     => $elig['threshold'],   // 兼容旧档位字段
				'giftAmount'   => $elig['gift'],
				'creditAmount' => round($elig['threshold'] + $elig['gift'], 2),
				'qualified'    => $amount + 0.001 >= $elig['threshold'],
			];
			$plans[] = $plan;
			if ($amount + 0.001 >= $elig['threshold']) {
				if ($best === null || $elig['gift'] >= $best['giftAmount']) {
					$best = [
						'promoId'    => $plan['promoId'],
						'name'       => $plan['name'],
						'threshold'  => $plan['threshold'],
						'giftAmount' => $plan['giftAmount'],
					];
				}
			}
		}
		usort($plans, function ($a, $b) { return $a['threshold'] - $b['threshold']; });

		if ($wantId > 0) {
			if (!$wantRow) {
				return ['ok' => false, 'message' => '指定活动不存在或不属于本店', 'plans' => $plans,
					'selected' => null, 'gift' => 0.0, 'creditAmount' => $amount,
					'promoId' => 0, 'promoName' => '', 'threshold' => 0.0];
			}
			if (empty($wantRow['elig']['ok'])) {
				return ['ok' => false, 'message' => '指定活动不可用：' . $wantRow['elig']['reason'], 'plans' => $plans,
					'selected' => null, 'gift' => 0.0, 'creditAmount' => $amount,
					'promoId' => 0, 'promoName' => '', 'threshold' => 0.0];
			}
			$gate = $wantRow['elig']['threshold'];
			if ($amount + 0.001 < $gate) {
				return ['ok' => false,
					'message' => '未达活动门槛（充 ¥' . number_format($gate, 2) . ' 送 ¥' . number_format($wantRow['elig']['gift'], 2) . '）',
					'plans' => $plans, 'selected' => null, 'gift' => 0.0, 'creditAmount' => $amount,
					'promoId' => 0, 'promoName' => '', 'threshold' => 0.0];
			}
			$sel = [
				'promoId'      => (int)$wantRow['row']['id'],
				'name'         => (string)$wantRow['row']['name'],
				'threshold'    => $gate,
				'giftAmount'   => $wantRow['elig']['gift'],
				'creditAmount' => round($amount + $wantRow['elig']['gift'], 2),
			];
			return ['ok' => true, 'message' => '', 'plans' => $plans, 'selected' => $sel,
				'gift' => $sel['giftAmount'], 'creditAmount' => $sel['creditAmount'],
				'promoId' => $sel['promoId'], 'promoName' => $sel['name'], 'threshold' => $gate];
		}

		if ($best === null) {
			return ['ok' => true, 'message' => '', 'plans' => $plans, 'selected' => null,
				'gift' => 0.0, 'creditAmount' => $amount, 'promoId' => 0, 'promoName' => '', 'threshold' => 0.0];
		}
		return ['ok' => true, 'message' => '', 'plans' => $plans,
			'selected' => [
				'promoId'      => $best['promoId'],
				'name'         => $best['name'],
				'threshold'    => $best['threshold'],
				'giftAmount'   => $best['giftAmount'],
				'creditAmount' => round($amount + $best['giftAmount'], 2),
			],
			'gift' => $best['giftAmount'], 'creditAmount' => round($amount + $best['giftAmount'], 2),
			'promoId' => $best['promoId'], 'promoName' => $best['name'], 'threshold' => $best['threshold']];
	}


	/** 充值报价：验证会员/本金后返回可用活动、门槛、赠送与到账总额。 */
	protected function memberRechargeQuoteCore($shopCode, $data)
	{
		$db = \Yii::$app->db;
		$memberId = (int)($data['memberId'] ?? 0);
		$amount = round((float)($data['amount'] ?? 0), 2);
		$wantId = (int)($data['promoId'] ?? 0);
		if ($memberId <= 0) return ['ok' => false, 'message' => '缺少会员', 'data' => null];
		if ($amount <= 0) return ['ok' => false, 'message' => '充值金额必须大于 0', 'data' => null];
		if ($amount > 100000) return ['ok' => false, 'message' => '单笔充值不能超过 ¥100,000', 'data' => null];
		$m = $db->createCommand(
			'SELECT id, name, status FROM tbl_members WHERE id = :i AND shop_code = :c',
			[':i' => $memberId, ':c' => $shopCode])->queryOne();
		if (!$m) return ['ok' => false, 'message' => '会员不存在或不属于本店', 'data' => null];
		if ((string)$m['status'] !== '正常') return ['ok' => false, 'message' => '该会员已退卡，不能储值', 'data' => null];
		$q = $this->rechargeQuoteCore($shopCode, $amount, $wantId);
		if (empty($q['ok'])) return ['ok' => false, 'message' => (string)$q['message'], 'data' => null];
		return ['ok' => true, 'message' => '', 'data' => [
			'memberId'     => $memberId,
			'memberName'   => (string)$m['name'],
			'principal'    => $amount,
			'promoId'      => (int)$q['promoId'],
			'promoName'    => (string)$q['promoName'],
			'threshold'    => round((float)$q['threshold'], 2),
			'gift'         => round((float)$q['gift'], 2),
			'creditAmount' => round((float)$q['creditAmount'], 2),
			'plans'        => $q['plans'],
			'selected'     => $q['selected'],
		]];
	}


	/** 充值报价接口 路由：index.php?r=tblgoods/member-recharge-quote */
	public function actionMemberRechargeQuote()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->memberRechargeQuoteCore($this->currentShopCode(), $data);
		return ['success' => !empty($r['ok']), 'message' => (string)($r['message'] ?? ''), 'data' => $r['data'] ?? null];
	}


	/** 储值档位：本店当前生效的「储值赠送」活动（按充值门槛升序） 路由：index.php?r=tblgoods/member-recharge-plans */
	public function actionMemberRechargePlans()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$shopCode = $this->currentShopCode();
		$q = $this->rechargeQuoteCore($shopCode, 0, 0);
		$plans = [];
		foreach ($q['plans'] as $p) {
			$plans[] = [
				'promoId'      => (int)$p['promoId'],
				'name'         => (string)$p['name'],
				'recharge'     => round((float)$p['threshold'], 2),
				'threshold'    => round((float)$p['threshold'], 2),
				'giftAmount'   => round((float)$p['giftAmount'], 2),
				'creditAmount' => round((float)$p['creditAmount'], 2),
			];
		}
		return ['success' => true, 'message' => '', 'data' => ['plans' => $plans]];
	}


	/** 充值流水 → 首次结果快照（幂等重复请求返回同一份数据） */
	private function rechargeSnapshotFromLog($row, $memberName, $duplicate = true)
	{
		$principal = round((float)$row['principal_amount'], 2);
		$gift = round((float)$row['gift_amount'], 2);
		return [
			'memberId'    => (int)$row['member_id'],
			'name'        => (string)$memberName,
			'amount'      => $principal,
			'principal'   => $principal,
			'gift'        => $gift,
			'creditAmount'=> round($principal + $gift, 2),
			'promoId'     => (int)$row['promotion_id'],
			'promoName'   => (string)$row['promotion_name'],
			'balance'     => round((float)$row['balance_after'], 2),
			'balanceBefore' => round((float)$row['balance_before'], 2),
			'balanceAfter'  => round((float)$row['balance_after'], 2),
			'payMethod'   => (string)$row['pay_method'],
			'upgraded'    => false,
			'upgradeFrom' => '',
			'upgradeTo'   => '',
			'smsSent'     => false,
			'duplicate'   => $duplicate,
		];
	}


	/**
	 * 会员储值充值内核（收银端 / 老板端共用）。
	 *
	 * 幂等：clientActionId 必填；同一会员 + 同一 clientActionId 只入账一次，
	 *      重复/并发请求返回首次结果快照。
	 * 赠送：在会员行锁内重新计算，不信任前端提交的赠送金额；指定活动失效或未达门槛明确拒绝。
	 * 短信：B5-09 起充值不再发送短信、不写 tbl_sms_outbox；保留 smsSent=false 兼容旧客户端。
	 *
	 * @return array{ok:bool,message:string,data?:array}
	 */
	protected function memberRechargeCore($shopCode, $data, $operatorNo = '', $operatorName = '')
	{
		$db = \Yii::$app->db;
		$memberId = (int)($data['memberId'] ?? 0);
		$amount = round((float)($data['amount'] ?? 0), 2);
		$payMethod = trim((string)($data['payMethod'] ?? '现金'));
		if (!in_array($payMethod, ['现金', '扫码支付', '银行卡'], true)) $payMethod = '现金';
		$wantId = (int)($data['promoId'] ?? 0);
		$actionId = trim((string)($data['clientActionId'] ?? ''));
		$operatorNo = mb_substr(trim((string)$operatorNo), 0, 30);
		$operatorName = mb_substr(trim((string)$operatorName), 0, 40);
		if ($memberId <= 0) return ['ok' => false, 'message' => '缺少会员'];
		if ($amount <= 0) return ['ok' => false, 'message' => '充值金额必须大于 0'];
		if ($amount > 100000) return ['ok' => false, 'message' => '单笔充值不能超过 ¥100,000'];
		if ($actionId === '' || strlen($actionId) > 64) {
			return ['ok' => false, 'message' => '缺少或非法 clientActionId（幂等键必填，最长 64 字符）'];
		}

		// 资金操作审计口径：操作人以登录令牌为准；body 的 operatorNo 仅作旧客户端兜底，
		// 防止普通收银员在请求体里冒用店长工号。
		$authOp = $this->requestTokenCashier();
		if ($authOp) {
			$operatorNo = mb_substr((string)$authOp['employee_no'], 0, 30);
			$operatorName = mb_substr((string)$authOp['name'], 0, 40);
		}

		// 手工赠送：与储值活动互斥；赠送是真金白银，仅店长及以上可操作。
		$manualMode = array_key_exists('manualGift', $data);
		$manualGift = round((float)($data['manualGift'] ?? 0), 2);
		if ($manualMode) {
			if ($manualGift < 0 || $manualGift > 100000) {
				return ['ok' => false, 'message' => '手工赠送金额不能为负且不能超过 ¥100,000'];
			}
			if ($wantId > 0) {
				return ['ok' => false, 'message' => '手工赠送与储值活动不能同时使用'];
			}
			$role = $authOp ? (string)$authOp['role'] : '';
			if ($role === '' && $operatorNo !== '') {
				$opRow = $db->createCommand(
					'SELECT role FROM tbl_cashiers WHERE employee_no = :n AND shop_code = :c AND status = :s LIMIT 1',
					[':n' => $operatorNo, ':c' => $shopCode, ':s' => '正常'])->queryOne();
				$role = $opRow ? (string)$opRow['role'] : '';
			}
			if (!in_array($role, ['老板', '店长', '管理员'], true)) {
				return ['ok' => false, 'message' => '手工赠送金额需要店长及以上权限'];
			}
		}

		$txn = $db->beginTransaction();
		$upgraded = false;
		$upFrom = '';
		$upTo = '';
		try {
			$m = $db->createCommand(
				'SELECT id, card_no, name, phone, balance, gift_balance, recharge_total, gift_total, status
				   FROM tbl_members WHERE id = :id AND shop_code = :c FOR UPDATE',
				[':id' => $memberId, ':c' => $shopCode])->queryOne();
			if (!$m) throw new \Exception('会员不存在或不属于本店');
			if ((string)$m['status'] !== '正常') throw new \Exception('该会员已退卡，不能储值');

			// 行锁内查幂等键（current read）；并发同 id 在此处串行化。
			$existing = $db->createCommand(
				'SELECT * FROM tbl_member_logs
				  WHERE member_id = :m AND client_action_id = :a LIMIT 1 FOR UPDATE',
				[':m' => $memberId, ':a' => $actionId])->queryOne();
			if ($existing) {
				$txn->commit();
				return ['ok' => true, 'message' => '充值成功（重复请求，已返回首次结果）',
					'data' => $this->rechargeSnapshotFromLog($existing, (string)$m['name'], true)];
			}

			if ($manualMode) {
				// 手工赠送：金额已在开事务前校验并做权限判断，这里不再读取活动规则。
				$gift = max(0, $manualGift);
				$promoId = 0;
				$promoName = $gift > 0 ? '手工赠送' : '';
			} else {
				// 服务端权威重算赠送；指定活动失效/未达门槛在此明确失败（无任何写入）。
				$q = $this->rechargeQuoteCore($shopCode, $amount, $wantId);
				if (empty($q['ok'])) throw new \Exception((string)$q['message']);
				$gift = round((float)$q['gift'], 2);
				$promoId = (int)$q['promoId'];
				$promoName = (string)$q['promoName'];
			}

			$balanceBefore = round((float)$m['balance'], 2);
			$newBalance = round($balanceBefore + $amount + $gift, 2);
			$db->createCommand()->update('tbl_members', [
				'balance'        => $newBalance,
				'gift_balance'   => round((float)$m['gift_balance'] + $gift, 2),   // 赠送账本（退卡只退本金）
				'recharge_total' => round((float)$m['recharge_total'] + $amount, 2), // 累计充值（不含赠送）
				'gift_total'     => round((float)$m['gift_total'] + $gift, 2),       // 累计赠送
				'updated_at'     => date('Y-m-d H:i:s'),
			], ['id' => $memberId])->execute();

			$remark = '充值 · 本金 ¥' . number_format($amount, 2);
			if ($gift > 0) $remark .= '，赠送 ¥' . number_format($gift, 2) . '（' . $promoName . '）';
			$remark .= '，到账 ¥' . number_format($amount + $gift, 2) . '，付款方式 ' . $payMethod;
			try {
				$db->createCommand()->insert('tbl_member_logs', [
					'member_id'       => $memberId,
					'type'            => '储值',
					'title'           => '储值充值',
					'amount'          => $amount,
					'principal_amount'=> $amount,
					'gift_amount'     => $gift,
					'promotion_id'    => $promoId,
					'promotion_name'  => mb_substr($promoName, 0, 50),
					'client_action_id'=> $actionId,
					'balance_before'  => $balanceBefore,
					'balance_after'   => $newBalance,
					'operator_no'     => $operatorNo,
					'operator_name'   => $operatorName,
					'pay_method'      => $payMethod,
					'points_change'   => 0,
					'status'          => '已完成',
					'remark'          => mb_substr($remark, 0, 255),
					'created_at'      => date('Y-m-d H:i:s'),
				])->execute();
			} catch (\Exception $e) {
				// 唯一键冲突：并发首事务已入账（本事务尚未提交）→ 回滚后返回首次快照。
				if (strpos($e->getMessage(), 'SQLSTATE[23000]') !== false) {
					$txn->rollBack();
					$row = $db->createCommand(
						'SELECT * FROM tbl_member_logs WHERE member_id = :m AND client_action_id = :a LIMIT 1',
						[':m' => $memberId, ':a' => $actionId])->queryOne();
					if ($row) {
						return ['ok' => true, 'message' => '充值成功（重复请求，已返回首次结果）',
							'data' => $this->rechargeSnapshotFromLog($row, (string)$m['name'], true)];
					}
				}
				throw $e;
			}

			// 充值送联动升级：累计充值门槛（赠送金额计入）在事务内判断并升级，防止并发双升
			list($upgraded, $upFrom, $upTo) = $this->rechargeUpgradeCheck($shopCode, $memberId);

			$after = $db->createCommand(
				'SELECT balance, gift_balance, recharge_total, gift_total FROM tbl_members WHERE id = :i',
				[':i' => $memberId])->queryOne() ?: [];
			$txn->commit();
		} catch (\Exception $e) {
			if ($txn->isActive) $txn->rollBack();
			return ['ok' => false, 'message' => $e->getMessage()];
		}

		if ($upgraded) {
			$this->writeOpLog($operatorNo, '会员自动升级', $m['card_no'] . ' ' . $m['name'],
				$upFrom . ' → ' . $upTo . '（累计充值满门槛，赠送金额计入）', '', '', $operatorName);
		}
		// B5-09：充值不再发送短信、不写 tbl_sms_outbox；smsSent 固定 false 兼容旧客户端。
		$this->writeOpLog($operatorNo, '会员储值', $m['card_no'] . ' ' . $m['name'],
			'本金 ¥' . number_format($amount, 2)
			. ($gift > 0 ? '，赠送 ¥' . number_format($gift, 2) . '（' . $promoName . '）' : '，无赠送')
			. '，到账 ¥' . number_format($amount + $gift, 2)
			. '，付款方式 ' . $payMethod
			. '，幂等键 ' . $actionId
			. ($upgraded ? '；' . $upFrom . ' → ' . $upTo : ''),
			'重要', '', $operatorName);
		return ['ok' => true, 'message' => '', 'data' => [
			'memberId'     => $memberId,
			'name'         => (string)$m['name'],
			'amount'       => $amount,
			'principal'    => $amount,
			'gift'         => $gift,
			'creditAmount' => round($amount + $gift, 2),
			'promoId'      => $promoId,
			'promoName'    => $promoName,
			'manualGift'   => $manualMode,
			'balance'      => $newBalance,
			'balanceBefore'=> $balanceBefore,
			'balanceAfter' => $newBalance,
			'giftBalance'  => round((float)($after['gift_balance'] ?? ($m['gift_balance'] + $gift)), 2),
			'rechargeTotal'=> round((float)($after['recharge_total'] ?? ($m['recharge_total'] + $amount)), 2),
			'giftTotal'    => round((float)($after['gift_total'] ?? ($m['gift_total'] + $gift)), 2),
			'payMethod'    => $payMethod,
			'upgraded'     => $upgraded,
			'upgradeFrom'  => $upFrom,
			'upgradeTo'    => $upTo,
			'smsSent'      => false,
			'duplicate'    => false,
			'clientActionId' => $actionId,
		]];
	}


	/**
	 * 会员储值充值 路由：index.php?r=tblgoods/member-recharge
	 * 入参：memberId、amount(本金)、promoId(可选,指定档位)、payMethod、clientActionId(必填)、operatorNo
	 */
	public function actionMemberRecharge()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$operatorNo = trim((string)($data['operatorNo'] ?? ''));
		$operatorName = '';
		if ($operatorNo !== '') {
			$op = $this->findCashier($operatorNo);
			if ($op) $operatorName = (string)$op->name;
		}
		$r = $this->memberRechargeCore($this->currentShopCode(), $data, $operatorNo, $operatorName);
		return ['success' => !empty($r['ok']), 'message' => (string)($r['message'] ?? ''), 'data' => $r['data'] ?? null];
	}


	/** 会员等级列表（含每级人数） 路由：index.php?r=tblgoods/level-list */
	public function actionLevelList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$shopCode = $this->currentShopCode();
		$db = \Yii::$app->db;
		$rows = $db->createCommand(
			'SELECT id, name, badge_color, discount, upgrade_type, upgrade_threshold, benefits, auto_demote, points_rate, sort, status
			   FROM tbl_member_level WHERE shop_code = :c ORDER BY sort ASC, id ASC',
			[':c' => $shopCode])->queryAll();
		$counts = [];
		foreach ($db->createCommand(
			'SELECT level, COUNT(*) AS n FROM tbl_members WHERE shop_code = :c AND status = :s GROUP BY level',
			[':c' => $shopCode, ':s' => '正常'])->queryAll() as $r) {
			$counts[(string)$r['level']] = (int)$r['n'];
		}
		$list = [];
		foreach ($rows as $r) {
			$list[] = [
				'id'               => (int)$r['id'],
				'name'             => (string)$r['name'],
				'badgeColor'       => (string)$r['badge_color'],
				'discount'         => round((float)$r['discount'], 2),
				'upgradeType'      => (string)$r['upgrade_type'],
				'upgradeThreshold' => round((float)$r['upgrade_threshold'], 2),
				'benefits'         => array_values(array_filter(explode(',', (string)$r['benefits']))),
				'autoDemote'       => (int)$r['auto_demote'] === 1,
				'pointsRate'       => max(1, (int)$r['points_rate']),
				'memberCount'      => $counts[(string)$r['name']] ?? 0,
				'sort'             => (int)$r['sort'],
				'status'           => (int)$r['status'],
			];
		}
		return ['success' => true, 'message' => '', 'data' => ['levels' => $list]];
	}


	/**
	 * 等级保存（新增/编辑） 路由：index.php?r=tblgoods/level-save
	 * 入参：id(0=新增)、name、badgeColor、discount(50~100，100=不打折)、upgradeType、upgradeThreshold、benefits(数组)、autoDemote
	 * 规则：最多 6 级；等级名本店唯一；改名的旧会员不自动跟随（编辑提示里说明，已在本店的会员按新规则下一单起生效）
	 */
	public function actionLevelSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();
		$id = (int)($data['id'] ?? 0);
		$name = mb_substr(trim((string)($data['name'] ?? '')), 0, 20);
		$discount = round((float)($data['discount'] ?? 100), 2);
		if ($name === '') return ['success' => false, 'message' => '请填写等级名称'];
		if ($discount < 50 || $discount > 100) return ['success' => false, 'message' => '折扣须在 50 ~ 100 之间（100 = 不打折）'];
		$dup = $db->createCommand(
			'SELECT id FROM tbl_member_level WHERE shop_code = :c AND name = :n AND id != :i',
			[':c' => $shopCode, ':n' => $name, ':i' => $id])->queryScalar();
		if ($dup) return ['success' => false, 'message' => '等级名「' . $name . '」已存在'];

		$payload = [
			'name'              => $name,
			'badge_color'       => (string)($data['badgeColor'] ?? '#6b7280'),
			'discount'          => $discount,
			'upgrade_type'      => trim((string)($data['upgradeType'] ?? '累计充值')) === '累计消费' ? '累计消费' : '累计充值',
			'upgrade_threshold' => round(max(0, (float)($data['upgradeThreshold'] ?? 0)), 2),
			'benefits'          => implode(',', array_slice((array)($data['benefits'] ?? []), 0, 6)),
			'auto_demote'       => !empty($data['autoDemote']) ? 1 : 0,
			'points_rate'       => min(99, max(1, (int)($data['pointsRate'] ?? 1))),
			'updated_at'        => date('Y-m-d H:i:s'),
		];
		if ($id > 0) {
			$exists = $db->createCommand('SELECT id FROM tbl_member_level WHERE id = :i AND shop_code = :c',
				[':i' => $id, ':c' => $shopCode])->queryScalar();
			if (!$exists) return ['success' => false, 'message' => '等级不存在或不属于本店'];
			$db->createCommand()->update('tbl_member_level', $payload, ['id' => $id])->execute();
		} else {
			$cnt = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_member_level WHERE shop_code = :c',
				[':c' => $shopCode])->queryScalar();
			if ($cnt >= 6) return ['success' => false, 'message' => '最多 6 个等级'];
			$payload['shop_code'] = $shopCode;
			$payload['store_id'] = 1;
			$payload['level'] = $cnt + 1;
			$payload['recharge_gift'] = 0;
			$payload['sort'] = $cnt + 1;
			$payload['status'] = 1;
			$payload['created_at'] = date('Y-m-d H:i:s');
			$db->createCommand()->insert('tbl_member_level', $payload)->execute();
		}
		$this->writeOpLog($data['operatorNo'] ?? '', $id > 0 ? '会员等级修改' : '会员等级新增', $name,
			'折扣 ' . $discount . ' 折 · 升级门槛 ¥' . $payload['upgrade_threshold'] . '（' . $payload['upgrade_type'] . '） · 积分倍率 ' . $payload['points_rate'] . ' 倍');
		return ['success' => true, 'message' => '已保存', 'data' => []];
	}


	/** 恢复默认等级（普通/白银/黄金/铂金，删掉多余级；已挂靠已删等级的会员按不打折处理） 路由：index.php?r=tblgoods/level-reset */
	public function actionLevelReset()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$txn = $db->beginTransaction();
		try {
			$db->createCommand()->delete('tbl_member_level', ['shop_code' => $shopCode])->execute();
			$defaults = [
				['普通', '#6b7280', 100.00, 0],
				['白银', '#94a3b8', 98.00, 500],
				['黄金', '#f59e0b', 95.00, 2000],
				['铂金', '#a855f7', 90.00, 5000],
			];
			foreach ($defaults as $i => $d) {
				$db->createCommand()->insert('tbl_member_level', [
					'shop_code' => $shopCode, 'store_id' => 1, 'name' => $d[0], 'badge_color' => $d[1],
					'level' => $i + 1, 'discount' => $d[2], 'upgrade_type' => '累计充值',
					'upgrade_threshold' => $d[3], 'recharge_gift' => 0, 'points_rate' => 1,
					'sort' => $i + 1, 'status' => 1, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
				])->execute();
			}
			$txn->commit();
		} catch (\Exception $e) {
			if ($txn->isActive) $txn->rollBack();
			return ['success' => false, 'message' => $e->getMessage()];
		}
		$this->writeOpLog('', '会员等级恢复默认', $shopCode, '重置为 普通/白银/黄金/铂金 四级');
		return ['success' => true, 'message' => '已恢复默认', 'data' => []];
	}


	/**
	 * 创建会员（快速开卡） 路由：index.php?r=tblgoods/member-create
	 * 入参：phone(11位必填)、name(必填)、gender、birthday、level、recommender、operatorNo
	 * 规则：手机号本店唯一（明文存储）；卡号自动 M+4位递增；等级须为本店已配置等级。
	 */
	public function actionMemberCreate()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();
		$raw = preg_replace('/\D/', '', (string)($data['phone'] ?? ''));
		$name = mb_substr(trim((string)($data['name'] ?? '')), 0, 20);
		if (strlen($raw) !== 11) return ['success' => false, 'message' => '请输入 11 位手机号'];
		if ($name === '') return ['success' => false, 'message' => '请填写会员姓名'];
		$phone = $raw;   // 明文存储
		$dup = $db->createCommand('SELECT id FROM tbl_members WHERE shop_code = :c AND phone = :p',
			[':c' => $shopCode, ':p' => $raw])->queryScalar();
		if ($dup) return ['success' => false, 'message' => '该手机号已开卡（' . $phone . '）'];

		$level = mb_substr(trim((string)($data['level'] ?? '普通')), 0, 20);
		$lvExists = $db->createCommand('SELECT id FROM tbl_member_level WHERE shop_code = :c AND name = :n',
			[':c' => $shopCode, ':n' => $level])->queryScalar();
		if (!$lvExists) $level = '普通';

		// 卡号：M + 7 位递增
		$last = (string)$db->createCommand(
			"SELECT card_no FROM tbl_members WHERE shop_code = :c AND card_no LIKE 'M%' ORDER BY id DESC LIMIT 1",
			[':c' => $shopCode])->queryScalar();
		$nextNum = $last !== '' ? ((int)substr($last, 1)) + 1 : 1286;
		$cardNo = 'M' . str_pad((string)$nextNum, 7, '0', STR_PAD_LEFT);

		$gender = trim((string)($data['gender'] ?? '保密'));
		if (!in_array($gender, ['女', '男', '保密'], true)) $gender = '保密';
		$birthday = trim((string)($data['birthday'] ?? ''));
		$birthday = preg_match('/^\d{4}-\d{2}-\d{2}$/', $birthday) ? $birthday : null;
		$recommender = mb_substr(trim((string)($data['recommender'] ?? '')), 0, 50);

		$db->createCommand()->insert('tbl_members', [
			'shop_code' => $shopCode, 'card_no' => $cardNo, 'name' => $name, 'gender' => $gender,
			'birthday' => $birthday, 'recommender' => $recommender, 'phone' => $phone,
			'level' => $level, 'balance' => 0, 'gift_balance' => 0, 'recharge_total' => 0,
			'points' => 0, 'total_consume' => 0, 'consume_count' => 0, 'card_count' => 0,
			'status' => '正常', 'sync_dining' => !empty($data['syncDining']) || !isset($data['syncDining']) ? 1 : 0,
			'joined_at' => date('Y-m-d'), 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
		])->execute();
		$mid = (int)$db->getLastInsertID();

		// B5-09：开卡不再自动发「新人券」；仅生日当天开卡保留生日专属券。
		$couponId = 0;
		$rule = ['title' => '', 'amount' => 0, 'validDays' => 0];
		$bdCoupon = false;
		$bRule = $this->couponRules()['生日'] ?? null;
		if ($bRule !== null && $birthday !== null
			&& date('m-d', strtotime($birthday)) === date('m-d') && (float)$bRule['amount'] > 0) {
			$this->issueMemberCoupon($shopCode, $mid, $bRule['title'], $bRule['amount'], $bRule['minConsume'], '生日', $bRule['validDays']);
			$bdCoupon = true;
		}
		// B5-09：开卡默认不发短信；只有调用方显式 notifySms=1 才发送。
		$smsSent = false;
		if (!empty($data['notifySms'])) {
			$smsSent = $this->sendSmsCore($shopCode, $phone, '开卡',
				'【立收富】' . $name . '，欢迎成为本店会员！卡号 ' . $cardNo . '（' . $level . '会员）。立收富收银');
		}

		$this->writeOpLog($data['operatorNo'] ?? '', '会员开卡', $cardNo . ' ' . $name,
			$level . '会员 · ' . $phone . ($recommender !== '' ? ' · 推荐人 ' . $recommender : '') .
			($bdCoupon ? ' · 生日券' : '') . ($smsSent ? ' · 已发短信' : ''));
		return ['success' => true, 'message' => '开卡成功', 'data' => [
			'id' => $mid, 'cardNo' => $cardNo, 'name' => $name, 'phone' => $phone,
			'level' => $level, 'gender' => $gender, 'birthday' => (string)$birthday,
			'balance' => 0, 'giftBalance' => 0, 'points' => 0,
			// 兼容旧客户端字段：新人券已移除，固定返回 0/空。
			'couponId' => $couponId,
			'couponTitle' => $rule['title'],
			'couponAmount' => 0,
			'couponValidDays' => 0,
			'birthdayCoupon' => $bdCoupon,
			'smsSent' => $smsSent,
		]];
	}


	/**
	 * 会员退卡 路由：index.php?r=tblgoods/member-refund-card
	 * 规则：只退未消费本金 = 余额 − 剩余赠送（赠送不可提现，直接作废）；退卡后余额清零、状态=已退卡，历史保留。
	 */
	public function actionMemberRefundCard()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();
		$memberId = (int)($data['memberId'] ?? 0);
		if ($memberId <= 0) return ['success' => false, 'message' => '缺少会员'];
		$txn = $db->beginTransaction();
		try {
			$m = $db->createCommand(
				'SELECT id, card_no, name, balance, gift_balance, status FROM tbl_members WHERE id = :id AND shop_code = :c FOR UPDATE',
				[':id' => $memberId, ':c' => $shopCode])->queryOne();
			if (!$m) throw new \Exception('会员不存在或不属于本店');
			if ((string)$m['status'] !== '正常') throw new \Exception('该会员已退卡，不能重复操作');
			$balance = round((float)$m['balance'], 2);
			$gift = round((float)$m['gift_balance'], 2);
			$principal = round(max(0, $balance - $gift), 2);
			if ($balance <= 0.001) throw new \Exception('该会员余额为 0，无需退卡（可直接停用）');

			$db->createCommand()->insert('tbl_member_logs', [
				'member_id' => $memberId, 'type' => '退卡', 'title' => '退卡退款',
				'amount' => -$principal, 'pay_method' => '现金', 'points_change' => 0,
				'status' => '已完成',
				'remark' => '退本金 ¥' . number_format($principal, 2) . '，赠送 ¥' . number_format(min($gift, $balance), 2) . ' 作废',
				'created_at' => date('Y-m-d H:i:s'),
			])->execute();
			$db->createCommand()->update('tbl_members', [
				'balance' => 0, 'gift_balance' => 0, 'status' => '已退卡', 'updated_at' => date('Y-m-d H:i:s'),
			], ['id' => $memberId])->execute();
			$txn->commit();
		} catch (\Exception $e) {
			if ($txn->isActive) $txn->rollBack();
			return ['success' => false, 'message' => $e->getMessage()];
		}
		$this->writeOpLog($data['operatorNo'] ?? '', '会员退卡', $m['card_no'] . ' ' . $m['name'],
			'退本金 ¥' . number_format($principal, 2) . '，赠送作废，余额清零');
		return ['success' => true, 'message' => '', 'data' => [
			'memberId' => $memberId, 'refunded' => $principal, 'voidedGift' => round(min($gift, $balance), 2),
		]];
	}


	/** 券规则预览（开卡弹窗「开卡可领」） 路由：index.php?r=tblgoods/member-coupon-rules */
	public function actionMemberCouponRules()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$shopCode = $this->currentShopCode();
		$rules = [];
		foreach ($this->couponRules() as $scene => $r) {
			$rules[] = [
				'scene'      => $scene,
				'title'      => $r['title'],
				'amount'     => $r['amount'],
				'minConsume' => $r['minConsume'],
				'validDays'  => $r['validDays'],
			];
		}
		// 顺带给开卡预览一条最优惠的储值档位（与 member-recharge-plans 共用生效校验：
		// 日期/时段/周几/启用状态一致，避免预览到不可用活动）
		$q = $this->rechargeQuoteCore($shopCode, 0, 0);
		$best = null;
		foreach (($q['plans'] ?? []) as $p) {
			if ($best === null || (float)$p['giftAmount'] > $best['giftAmount']) {
				$best = [
					'recharge'   => round((float)$p['threshold'], 2),
					'giftAmount' => round((float)$p['giftAmount'], 2),
				];
			}
		}
		return ['success' => true, 'message' => '', 'data' => ['rules' => $rules, 'topPlan' => $best]];
	}


	/**
	 * 会员持券列表（会员详情面板 / 结账页选券）
	 * 入参：memberId；返回全部券（待用排前），查询前先做懒过期。
	 * 路由：index.php?r=tblgoods/member-coupon-list
	 */
	public function actionMemberCouponList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();
		$memberId = (int)($data['memberId'] ?? 0);
		if ($memberId <= 0) {
			return ['success' => false, 'message' => '缺少会员', 'data' => ['coupons' => []]];
		}
		$this->couponExpireSweep($shopCode);
		$rows = \Yii::$app->db->createCommand(
			"SELECT id, title, amount, min_consume, source, status, expire_at, created_at
			   FROM tbl_member_coupons
			  WHERE shop_code = :c AND member_id = :m
			  ORDER BY status = '待用' DESC, expire_at ASC, id DESC",
			[':c' => $shopCode, ':m' => $memberId])->queryAll();
		$coupons = [];
		foreach ($rows as $r) {
			$coupons[] = [
				'id'        => (int)$r['id'],
				'title'     => (string)$r['title'],
				'amount'    => round((float)$r['amount'], 2),
				'minConsume' => round((float)$r['min_consume'], 2),
				'source'    => (string)$r['source'],
				'status'    => (string)$r['status'],
				'expireAt'  => (string)($r['expire_at'] ?? ''),
				'createdAt' => (string)$r['created_at'],
			];
		}
		return ['success' => true, 'message' => '', 'data' => ['coupons' => $coupons]];
	}


	/**
	 * 手动发券（会员管理页「发券」按钮）
	 * 入参：memberId、amount(抵扣金额>0)、minConsume(0=无门槛)、validDays(默认30)、title(可选，默认「专项代金券」)、operatorNo
	 * 路由：index.php?r=tblgoods/member-coupon-issue
	 */
	public function actionMemberCouponIssue()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();
		$memberId = (int)($data['memberId'] ?? 0);
		$amount = round((float)($data['amount'] ?? 0), 2);
		$minConsume = round(max(0, (float)($data['minConsume'] ?? 0)), 2);
		$validDays = (int)($data['validDays'] ?? 30);
		$title = mb_substr(trim((string)($data['title'] ?? '')), 0, 50);
		if ($title === '') $title = '专项代金券';
		if ($memberId <= 0) return ['success' => false, 'message' => '缺少会员'];
		if ($amount <= 0 || $amount > 10000) return ['success' => false, 'message' => '券面额须在 0 ~ 10000 之间'];
		if ($validDays < 0 || $validDays > 3650) return ['success' => false, 'message' => '有效期不合法（0 = 永久）'];
		$m = $db->createCommand(
			'SELECT id, card_no, name, status FROM tbl_members WHERE id = :i AND shop_code = :c',
			[':i' => $memberId, ':c' => $shopCode])->queryOne();
		if (!$m) return ['success' => false, 'message' => '会员不存在或不属于本店'];
		if ((string)$m['status'] !== '正常') return ['success' => false, 'message' => '该会员已退卡，不能发券'];

		$cid = $this->issueMemberCoupon($shopCode, $memberId, $title, $amount, $minConsume, '手动', $validDays);
		$this->writeOpLog($data['operatorNo'] ?? '', '会员发券', $m['card_no'] . ' ' . $m['name'],
			$title . ' ¥' . number_format($amount, 2) . ($minConsume > 0 ? '（满 ¥' . number_format($minConsume, 2) . ' 可用）' : '（无门槛）') .
			($validDays > 0 ? '，' . $validDays . ' 天有效' : '，永久有效'));
		return ['success' => true, 'message' => '发券成功', 'data' => [
			'couponId' => $cid, 'title' => $title, 'amount' => $amount,
			'minConsume' => $minConsume, 'validDays' => $validDays,
		]];
	}


	/** 服务费配置读取（无配置行时返回默认值：不收） 路由：index.php?r=tblgoods/service-fee-get */
	public function actionServiceFeeGet()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$shopCode = $this->currentShopCode();
		$row = \Yii::$app->db->createCommand(
			'SELECT * FROM tbl_service_fee_config WHERE shop_code = :c LIMIT 1',
			[':c' => $shopCode])->queryOne();
		return ['success' => true, 'message' => '', 'data' => [
			'mode'        => $row ? (string)$row['mode'] : '不收',
			'ratePercent' => $row ? round((float)$row['rate_percent'], 2) : 10,
			'perPerson'   => $row ? round((float)$row['per_person'], 2) : 0,
			'fixedAmount' => $row ? round((float)$row['fixed_amount'], 2) : 0,
			'minConsume'  => $row ? round((float)$row['min_consume'], 2) : 0,
			'autoEnabled' => $row ? (int)$row['auto_enabled'] === 1 : true,
		]];
	}


	/** 服务费配置保存（覆盖式 upsert） 路由：index.php?r=tblgoods/service-fee-save */
	public function actionServiceFeeSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();

		$mode = trim((string)($data['mode'] ?? '不收'));
		if (!in_array($mode, ['不收', '比例', '人头', '固定'], true)) {
			return ['success' => false, 'message' => '服务费模式不合法'];
		}
		$rate = round((float)($data['ratePercent'] ?? 10), 2);
		$perPerson = round((float)($data['perPerson'] ?? 0), 2);
		$fixed = round((float)($data['fixedAmount'] ?? 0), 2);
		$minConsume = round((float)($data['minConsume'] ?? 0), 2);
		$auto = !empty($data['autoEnabled']) ? 1 : 0;
		if ($rate < 0 || $rate > 100) return ['success' => false, 'message' => '服务费率应在 0-100 之间'];
		if ($perPerson < 0 || $fixed < 0 || $minConsume < 0) return ['success' => false, 'message' => '金额不能为负'];

		$opNo = (string)($data['operatorNo'] ?? '');
		$op = \Yii::$app->db->createCommand(
			'SELECT name FROM tbl_cashiers WHERE employee_no = :n AND shop_code = :c LIMIT 1',
			[':n' => $opNo, ':c' => $shopCode])->queryOne();
		$opName = $op ? (string)$op['name'] : $opNo;

		$exists = \Yii::$app->db->createCommand(
			'SELECT id FROM tbl_service_fee_config WHERE shop_code = :c LIMIT 1',
			[':c' => $shopCode])->queryScalar();
		$cols = [
			'mode'         => $mode,
			'rate_percent' => $rate,
			'per_person'   => $perPerson,
			'fixed_amount' => $fixed,
			'min_consume'  => $minConsume,
			'auto_enabled' => $auto,
			'updated_at'   => date('Y-m-d H:i:s'),
			'updated_by'   => mb_substr($opName, 0, 50),
		];
		if ($exists) {
			\Yii::$app->db->createCommand()->update('tbl_service_fee_config', $cols, ['shop_code' => $shopCode])->execute();
		} else {
			$cols['shop_code'] = $shopCode;
			\Yii::$app->db->createCommand()->insert('tbl_service_fee_config', $cols)->execute();
		}
		$this->writeOpLog($opNo ?: 'system', '服务费设置', $shopCode,
			$mode . ($mode === '比例' ? ' ' . $rate . '%' : '') .
			($mode === '人头' ? ' ¥' . $perPerson . '/人' : '') .
			($mode === '固定' ? ' ¥' . $fixed . '/单' : '') .
			($minConsume > 0 ? ' · 低消¥' . $minConsume : ''), '', '收银端', $opName);
		return ['success' => true, 'message' => '服务费设置已保存', 'data' => ['mode' => $mode]];
	}


	/** 收银端点餐菜单（tbl_products：价格/月售/库存/估清） 路由：index.php?r=tblgoods/pos-menu */
	public function actionPosMenu()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		try {
			$shopCode = $this->h5OptionalShopCode() ?? $this->currentShopCode();
		} catch (\Throwable $e) {
			return ['success' => false, 'code' => 403, 'errorCode' => 'E_H5_SESSION_INVALID',
				'message' => '扫码会话已失效，请重新扫描桌台二维码'];
		}
		// B5-01：分类以 tbl_product_categories 为唯一数据源；隐藏/已删除分类下的菜品不再下发。
		// 分类表为空的历史库保持原行为（按菜品 category 文本展示）。
		$catRows = \Yii::$app->db->createCommand(
			'SELECT name, status, deleted_at FROM tbl_product_categories
			  WHERE shop_code = :c ORDER BY sort ASC, id ASC',
			[':c' => $shopCode])->queryAll();
		$catState = [];
		$orderedCategories = [];
		foreach ($catRows as $c) {
			$catState[(string)$c['name']] = [
				'status' => (int)$c['status'],
				'deleted' => !empty($c['deleted_at']),
			];
			if ((int)$c['status'] === 1 && empty($c['deleted_at'])) {
				$orderedCategories[] = (string)$c['name'];
			}
		}

		$rows = \Yii::$app->db->createCommand(
			'SELECT id, name, category, spec, addons, price_mode, price, orig_price, stock_qty, sales, soldout, use_stock, alert_qty, tax_rate, tax_type, member_price, member_discount, promo_discount, image
			   FROM tbl_products WHERE shop_code = :c ORDER BY category ASC, id ASC',
			[':c' => $shopCode])->queryAll();
		if ($catState) {
			$rows = array_values(array_filter($rows, static function ($r) use ($catState) {
				$cat = (string)$r['category'];
				if (!isset($catState[$cat])) return true; // 分类表未登记的历史分类：保留
				return $catState[$cat]['status'] === 1 && !$catState[$cat]['deleted'];
			}));
		}
		// 规格/加料/SKU 一律按 shop 一次性取全量再内存映射，避免逐菜品 N+1 查询
		$specMap      = $this->shopSpecGroupMap($shopCode);
		$specRelMap   = $this->shopProductSpecMap($shopCode);
		$addonMap     = $this->shopAddonGroupMap($shopCode);
		$addonRelMap  = $this->shopProductAddonMap($shopCode);
		$skuMap       = $this->shopProductSkuMap($shopCode);
		$list = [];
		foreach ($rows as $r) {
			$stock = (float)$r['stock_qty'];
			$useStock = (int)$r['use_stock'] === 1;
			$alertQty = (float)$r['alert_qty'];
			$pid = (int)$r['id'];
			$priceMode = ((string)($r['price_mode'] ?? 'unit') === 'sku') ? 'sku' : 'unit';
			// 只下发上架的 SKU；售罄（启用库存且为 0）也一并下发，前端置灰而不是隐藏，
			// 避免顾客/收银员误以为该规格不存在
			$skuList = [];
			foreach (($skuMap[$pid] ?? []) as $sku) {
				if ((int)$sku['status'] !== 1) continue;
				$sku['soldout'] = $sku['useStock'] && $sku['stockQty'] <= 0;
				$skuList[] = $sku;
			}
			$list[] = [
				'id'       => (int)$r['id'],
				'name'     => (string)$r['name'],
				'category' => (string)$r['category'],
				'price'    => round((float)$r['price'], 2),
				'origPrice'=> $r['orig_price'] !== null ? round((float)$r['orig_price'], 2) : null,
				'stockQty' => ($stock == floor($stock)) ? (int)$stock : round($stock, 1),
				'sales'    => (int)$r['sales'],
				// 启用库存管控且库存耗尽 → 视为已估清（无需人工再点沽清）
				'soldout'  => ((int)$r['soldout'] === 1) || ($useStock && $stock <= 0),
				'useStock' => $useStock,
				'lowStock' => $useStock && $stock > 0 && $stock < $alertQty,
				'taxRate'  => round((float)$r['tax_rate'], 2),
				'taxType'  => (string)$r['tax_type'],
				// 会员价（null=未设置）与「参与会员等级折扣」开关（1=参与）；「参与优惠活动」开关
				'memberPrice'   => $r['member_price'] !== null ? round((float)$r['member_price'], 2) : null,
				'memberDiscount' => (int)$r['member_discount'] === 1,
				'promoDiscount' => (int)$r['promo_discount'] === 1,
				'image'    => $this->imagePath($r['image']),
				// 规格组：优先按 ID 关系取（改名不断链），没建关系时回落到 spec 组名文本
				'specGroups'  => $this->specGroupsOfProduct($pid, (string)($r['spec'] ?? ''), $specMap, $specRelMap),
				// 加料组：随菜单下发，收银端/点餐宝/顾客端才能真正选到已关联的加料
				'addonGroups' => $this->addonGroupsOfProduct($pid, (string)($r['addons'] ?? ''), $addonMap, $addonRelMap),
				// skuMode=true 时价格与库存以 skus 为准；false 时沿用菜品价 + 规格项加价
				'skuMode'     => $priceMode === 'sku',
				'skus'        => $skuList,
			];
		}
		$locale = $this->requestLocale();
		[$list, $combos] = $this->localizeMenuData(
			$shopCode,
			$list,
			$this->shopComboList($shopCode),
			$locale
		);

		// 分类顺序即顾客/收银端看到的点餐分类顺序；空分类也要下发，新增分类后三端立即可见。
		$categories = $orderedCategories;
		foreach ($list as $g) {
			$cat = (string)($g['category'] ?? '');
			if ($cat !== '' && !in_array($cat, $categories, true)) $categories[] = $cat;
		}
		return [
			'success' => true,
			'data' => $list,
			'combos' => $combos,
			'categories' => $categories,
			'locale' => $locale,
		];
	}


	/**
	 * 本店在售套餐（含分组与候选菜品），供收银端点餐页「套餐」区展示与选菜。
	 * 分组语义与老板端一致：required 组必须正好选 pick_count 样，选做组 0..pick_count 样；
	 * 划线原价按「必选组取 pick_count 份 × 组内最贵菜品」之和算（与套餐设置页同一口径）。
	 */
	private function shopComboList($shopCode)
	{
		$db = \Yii::$app->db;
		$combos = $db->createCommand(
			"SELECT id, name, price FROM tbl_combos WHERE shop_code = :c AND status = '在用' ORDER BY sort, id",
			[':c' => $shopCode])->queryAll();
		if (!$combos) return [];

		$out = [];
		foreach ($combos as $c) {
			$cid = (int)$c['id'];
			$groups = [];
			$orig = 0.0;
			$available = true;
			foreach ($db->createCommand(
				'SELECT id, name, pick_count, required FROM tbl_combo_groups WHERE combo_id = :i ORDER BY sort, id',
				[':i' => $cid])->queryAll() as $g) {
				$items = [];
				$prices = [];
				foreach ($db->createCommand(
					'SELECT i.id, i.product_id, i.product_name, i.product_price, i.extra_price, p.soldout
					   FROM tbl_combo_items i LEFT JOIN tbl_products p ON p.id = i.product_id
					  WHERE i.group_id = :g ORDER BY i.sort, i.id',
					[':g' => (int)$g['id']])->queryAll() as $it) {
					$soldout = (int)($it['soldout'] ?? 0) === 1;
					$pp = round((float)$it['product_price'], 2);
					$prices[] = $pp;
					$items[] = [
						'id'         => (int)$it['id'],
						'productId'  => (int)$it['product_id'],
						'name'       => (string)$it['product_name'],
						'price'      => $pp,                                   // 单点价，仅供弹窗展示「原价」
						'extraPrice' => round((float)$it['extra_price'], 2),   // 选它要加的价
						'soldout'    => $soldout,
					];
				}
				if (!$items) continue;                       // 空组忽略（老板端删了菜品可能只剩壳）
				$pick = max(1, (int)$g['pick_count']);
				$required = (int)$g['required'] === 1;
				// 可选项不足 / 必选组里没有在售菜品 → 这个套餐点不了
				$onSale = 0;
				foreach ($items as $x) { if (!$x['soldout']) $onSale++; }
				if ($onSale < ($required ? $pick : 0)) $available = false;
				if ($required) {
					rsort($prices);
					$orig += array_sum(array_slice($prices, 0, $pick));
				}
				$groups[] = [
					'id'        => (int)$g['id'],
					'name'      => (string)$g['name'],
					'pickCount' => $pick,
					'required'  => $required,
					'items'     => $items,
				];
			}
			if (!$groups) continue;                          // 没配分组/菜品 → 点餐页不展示
			$out[] = [
				'id'        => $cid,
				'name'      => (string)$c['name'],
				'price'     => round((float)$c['price'], 2),
				'origTotal' => round($orig, 2),
				'available' => $available,
				'groups'    => $groups,
			];
		}
		return $out;
	}


	/**
	 * 套餐下单展开：主行（product_id=0，承载套餐价）+ 子菜行（真实菜品、price=0）。
	 * 客户端只传「选了哪些套餐项」，价格一律按 tbl_combos / tbl_combo_items 在服务端重算。
	 */
	private function comboOrderExpand($db, $shopCode, array $it)
	{
		$cid = (int)($it['comboId'] ?? 0);
		$qty = min(99, (int)($it['qty'] ?? 0));
		if ($cid <= 0 || $qty <= 0) return ['ok' => false, 'message' => '套餐数量不合法'];

		$combo = $db->createCommand(
			"SELECT id, name, price FROM tbl_combos WHERE id = :i AND shop_code = :c AND status = '在用'",
			[':i' => $cid, ':c' => $shopCode])->queryOne();
		if (!$combo) return ['ok' => false, 'message' => '套餐不存在或已停用'];
		$comboName = (string)$combo['name'];

		$itemByGroup = [];
		foreach ($db->createCommand(
			'SELECT i.id, i.group_id, i.product_id, i.product_name, i.extra_price, p.soldout
			   FROM tbl_combo_items i LEFT JOIN tbl_products p ON p.id = i.product_id
			  WHERE i.group_id IN (SELECT id FROM tbl_combo_groups WHERE combo_id = :i)',
			[':i' => $cid])->queryAll() as $r) {
			$itemByGroup[(int)$r['group_id']][(int)$r['id']] = $r;
		}
		if (!$itemByGroup) return ['ok' => false, 'message' => '套餐「' . $comboName . '」未配置可选菜品'];

		$pickIds = array_values(array_unique(array_filter(array_map('intval',
			is_array($it['picks'] ?? null) ? $it['picks'] : []))));
		$perGroup = [];
		foreach ($pickIds as $pick) {
			$hit = null;
			foreach ($itemByGroup as $gid => $items) {
				if (isset($items[$pick])) { $hit = [$gid, $items[$pick]]; break; }
			}
			if (!$hit) return ['ok' => false, 'message' => '套餐「' . $comboName . '」里有非法选项'];
			$perGroup[$hit[0]][] = $hit[1];
		}

		$groups = $db->createCommand(
			'SELECT id, name, pick_count, required FROM tbl_combo_groups WHERE combo_id = :i ORDER BY sort, id',
			[':i' => $cid])->queryAll();
		foreach ($groups as $g) {
			$gid = (int)$g['id'];
			// 空组（菜品被删后只剩壳）不参与校验，与点餐页只展示「有菜品的组」同一口径，
			// 否则一个没有菜品的「必选组」会让整个套餐永远点不了
			if (!isset($itemByGroup[$gid])) continue;
			$pick = max(1, (int)$g['pick_count']);
			$n = count($perGroup[$gid] ?? []);
			if ((int)$g['required'] === 1 && $n !== $pick) {
				return ['ok' => false, 'message' => '套餐「' . $comboName . '」的「' . $g['name'] . '」要选 ' . $pick . ' 样'];
			}
			if ($n > $pick) {
				return ['ok' => false, 'message' => '套餐「' . $comboName . '」的「' . $g['name'] . '」最多选 ' . $pick . ' 样'];
			}
		}

		$extra = 0.0;
		$names = [];
		$children = [];
		foreach ($groups as $g) {
			foreach ($perGroup[(int)$g['id']] ?? [] as $r) {
				if ((int)($r['soldout'] ?? 0) === 1) {
					return ['ok' => false, 'message' => '套餐里「' . $r['product_name'] . '」已估清，暂时不能下单'];
				}
				$extra += (float)$r['extra_price'];
				$names[] = (string)$r['product_name'];
				$children[] = [
					'product_id'   => (int)$r['product_id'],
					'product_name' => (string)$r['product_name'],
					'price'        => 0.0,
					'qty'          => $qty,
					'spec'         => '套餐·' . $comboName,
					'is_gift'      => false,
					'combo_id'     => $cid,
				];
			}
		}
		if (!$children) return ['ok' => false, 'message' => '套餐「' . $comboName . '」还没选菜'];

		$main = [
			'product_id'   => 0,
			'product_name' => '套餐·' . $comboName,
			'price'        => round((float)$combo['price'] + $extra, 2),
			'qty'          => $qty,
			'spec'         => '含：' . implode('/', array_slice($names, 0, 8)),
			'is_gift'      => false,
			'combo_id'     => $cid,
		];
		return ['ok' => true, 'items' => array_merge([$main], $children)];
	}


	/**
	 * 本店规格组（组名 → 组结构），供点餐端把菜品上的 spec 还原成「可选规格 + 加价」。
	 * 数据源与老板端「规格管理」完全一致：tbl_goods_spec_group / tbl_goods_spec_item。
	 */
	/**
	 * 本店启用的规格组（含规格项），以「组名」为 key。
	 * 组名仍是老口径的匹配键（兼容 tbl_products.spec 文本），
	 * 新逻辑一律走 shopProductSpecMap() 的 ID 关系。
	 */
	private function shopSpecGroupMap($shopCode)
	{
		$map = [];
		$rows = \Yii::$app->db->createCommand(
			'SELECT g.id, g.name, g.type, g.required, g.in_sku, g.min_sel, g.max_sel,
			        i.id AS item_id, i.name AS item_name, i.price_diff, i.image, i.is_default
			   FROM tbl_goods_spec_group g
			   JOIN tbl_goods_spec_item i ON i.group_id = g.id AND i.status = 1
			  WHERE g.shop_code = :c AND g.status = 1
			  ORDER BY g.sort, g.id, i.sort, i.id',
			[':c' => $shopCode])->queryAll();
		foreach ($rows as $r) {
			$name = (string)$r['name'];
			if (!isset($map[$name])) {
				$map[$name] = [
					'id'       => (int)$r['id'],
					'name'     => $name,
					'required' => (int)$r['required'] === 1,   // 必选：不选不能下单
					'multi'    => (int)$r['type'] === 2,       // 多选：可同时勾多项
					'inSku'    => (int)($r['in_sku'] ?? 0) === 1, // 该组是否为 SKU 维度（菜品维度单独覆盖）
					'minSel'   => (int)($r['min_sel'] ?? 0),   // 最少选择数，0=不限制
					'maxSel'   => (int)($r['max_sel'] ?? 0),   // 最多选择数，0=不限制
					'items'    => [],
				];
			}
			$map[$name]['items'][] = [
				'id'        => (int)$r['item_id'],
				'name'      => (string)$r['item_name'],
				'priceDiff' => round((float)$r['price_diff'], 2),
				'image'     => $this->imagePath($r['image'] ?? ''),
				'isDefault' => (int)($r['is_default'] ?? 0) === 1,
			];
		}
		return $map;
	}


	/** 本店「菜品-规格组」ID 关系：product_id => [['groupId','inSku','sort']] */
	private function shopProductSpecMap($shopCode)
	{
		$map = [];
		$rows = \Yii::$app->db->createCommand(
			'SELECT product_id, group_id, in_sku, sort FROM tbl_product_spec_group
			  WHERE shop_code = :c ORDER BY sort, id',
			[':c' => $shopCode])->queryAll();
		foreach ($rows as $r) {
			$map[(int)$r['product_id']][] = [
				'groupId' => (int)$r['group_id'],
				'inSku'   => (int)$r['in_sku'] === 1,
				'sort'    => (int)$r['sort'],
			];
		}
		return $map;
	}


	/** 本店启用的加料组（含加料项），以 groupId 为 key */
	private function shopAddonGroupMap($shopCode)
	{
		$map = [];
		$rows = \Yii::$app->db->createCommand(
			'SELECT g.id, g.name, g.multi, g.required, g.min_sel, g.max_sel,
			        i.id AS item_id, i.name AS item_name, i.price
			   FROM tbl_addon_group g
			   JOIN tbl_addon_item i ON i.group_id = g.id AND i.status = 1
			  WHERE g.shop_code = :c AND g.status = 1
			  ORDER BY g.sort, g.id, i.sort, i.id',
			[':c' => $shopCode])->queryAll();
		foreach ($rows as $r) {
			$gid = (int)$r['id'];
			if (!isset($map[$gid])) {
				$map[$gid] = [
					'id'       => $gid,
					'name'     => (string)$r['name'],
					'required' => (int)$r['required'] === 1,
					'multi'    => (int)$r['multi'] === 1,
					'minSel'   => (int)($r['min_sel'] ?? 0),
					'maxSel'   => (int)($r['max_sel'] ?? 0),
					'items'    => [],
				];
			}
			$map[$gid]['items'][] = [
				'id'    => (int)$r['item_id'],
				'name'  => (string)$r['item_name'],
				'price' => round((float)$r['price'], 2),
			];
		}
		return $map;
	}


	/** 本店「菜品-加料组」ID 关系：product_id => [groupId] */
	private function shopProductAddonMap($shopCode)
	{
		$map = [];
		$rows = \Yii::$app->db->createCommand(
			'SELECT product_id, group_id, sort FROM tbl_product_addon_group
			  WHERE shop_code = :c ORDER BY sort, id',
			[':c' => $shopCode])->queryAll();
		foreach ($rows as $r) {
			$map[(int)$r['product_id']][] = (int)$r['group_id'];
		}
		return $map;
	}


	/** 规格项 id => name（一次性取本店全部，供票面还原规格文字，避免逐行查询） */
	private function specItemNameMap($shopCode)
	{
		$map = [];
		foreach (\Yii::$app->db->createCommand(
			'SELECT i.id, i.name FROM tbl_goods_spec_item i
			   JOIN tbl_goods_spec_group g ON g.id = i.group_id
			  WHERE g.shop_code = :c', [':c' => $shopCode])->queryAll() as $r) {
			$map[(int)$r['id']] = (string)$r['name'];
		}
		return $map;
	}

	/** 加料项 id => name（同上，一次性取本店全部） */
	private function addonItemNameMap($shopCode)
	{
		$map = [];
		foreach (\Yii::$app->db->createCommand(
			'SELECT i.id, i.name FROM tbl_addon_item i
			   JOIN tbl_addon_group g ON g.id = i.group_id
			  WHERE g.shop_code = :c', [':c' => $shopCode])->queryAll() as $r) {
			$map[(int)$r['id']] = (string)$r['name'];
		}
		return $map;
	}

	/**
	 * 订单明细 → 票面「规格 / 加料 / 做法」三段文字。
	 *
	 * 下单时前端只回传 ID，`spec` 列存的是「规格·加料·做法」拼起来的文字快照。
	 * 这里按 ID 还原出规格与加料，文字快照里剔除这两部分后剩下的就是做法/口味，
	 * 于是 KDS 票、小票、预结单都能分开展示 —— 后厨最容易漏的就是加料，
	 * 混在规格括号里会被直接忽略。
	 *
	 * 老明细（没存 ID）还原不出规格名 → 原样沿用 spec 文本，行为与改造前一致。
	 *
	 * @param string $rawSpec      明细 spec 文字快照
	 * @param string $specIdsCsv   明细 spec_item_ids（逗号分隔）
	 * @param string $addonIdsCsv  明细 addon_item_ids（逗号分隔）
	 * @param string $skuName      明细 sku_name（按 SKU 定价时的组合名）
	 * @return array ['spec'=>string,'addon'=>string,'taste'=>string,'specItemIds'=>int[],'addonItemIds'=>int[]]
	 */
	private function orderItemSpecParts($rawSpec, $specIdsCsv, $addonIdsCsv, $skuName,
		array $specNameMap, array $addonNameMap)
	{
		$specIds = array_values(array_unique(array_filter(array_map('intval',
			explode(',', (string)$specIdsCsv)))));
		$addonIds = array_values(array_unique(array_filter(array_map('intval',
			explode(',', (string)$addonIdsCsv)))));

		$specNames = [];
		foreach ($specIds as $id) {
			if (isset($specNameMap[$id])) $specNames[] = $specNameMap[$id];
		}
		$addonNames = [];
		foreach ($addonIds as $id) {
			if (isset($addonNameMap[$id])) $addonNames[] = $addonNameMap[$id];
		}

		// 做法 = 文字快照剔除规格名、加料名、组合名之后的剩余片段（前端统一用「·」连接）
		$known = [];
		foreach ($specNames as $n) $known[$n] = true;
		foreach ($addonNames as $n) $known[$n] = true;
		$taste = [];
		foreach (preg_split('/[·]/u', (string)$rawSpec) as $seg) {
			$seg = trim($seg);
			if ($seg === '' || isset($known[$seg])) continue;
			if ($skuName !== '' && $seg === $skuName) continue;
			$taste[] = $seg;
		}

		$specText = implode('·', $specNames);
		if ($specText === '' && $skuName !== '') $specText = $skuName;
		// 规格项被删/改名导致还原不出名字时，退回文字快照，票面不留空
		if ($specText === '' && !$specNames) $specText = trim((string)$rawSpec);

		return [
			'spec'         => $specText,
			'addon'        => implode('·', $addonNames),
			'taste'        => implode('·', $taste),
			'specItemIds'  => $specIds,
			'addonItemIds' => $addonIds,
		];
	}

	/** 本店 SKU：product_id => [sku...]；只下发启用中的组合由调用方按 status 过滤 */
	private function shopProductSkuMap($shopCode)
	{
		$map = [];
		$rows = \Yii::$app->db->createCommand(
			'SELECT id, product_id, combo_key, spec_item_ids, sku_name, sku_code, barcode,
			        price, member_price, stock_qty, use_stock, status, sort
			   FROM tbl_product_sku WHERE shop_code = :c ORDER BY product_id, sort, id',
			[':c' => $shopCode])->queryAll();
		foreach ($rows as $r) {
			$map[(int)$r['product_id']][] = [
				'id'          => (int)$r['id'],
				'comboKey'    => (string)$r['combo_key'],
				'specItemIds' => array_values(array_filter(array_map('intval',
					explode(',', (string)$r['spec_item_ids'])))),
				'name'        => (string)$r['sku_name'],
				'skuCode'     => (string)$r['sku_code'],
				'barcode'     => (string)$r['barcode'],
				'price'       => round((float)$r['price'], 2),
				'memberPrice' => $r['member_price'] !== null ? round((float)$r['member_price'], 2) : null,
				'stockQty'    => round((float)$r['stock_qty'], 2),
				'useStock'    => (int)$r['use_stock'] === 1,
				'status'      => (int)$r['status'],
			];
		}
		return $map;
	}


	/**
	 * 菜品规格组：优先按关系表（ID）取；没建关系时回落到 spec 文本里的组名，
	 * 兼容尚未回填关系的老菜品（回落项不参与 SKU）。
	 * inSku 以「菜品-规格组」关系为准，规格组自身的 in_sku 只作为默认提示。
	 */
	private function specGroupsOfProduct($productId, $spec, array $specMap, array $relMap = [])
	{
		$out = [];
		$used = [];
		foreach (($relMap[$productId] ?? []) as $rel) {
			foreach ($specMap as $name => $g) {
				if ((int)$g['id'] !== (int)$rel['groupId']) continue;
				$g['inSku'] = (bool)$rel['inSku'];
				$out[] = $g;
				$used[(int)$g['id']] = true;
				break;
			}
		}
		foreach (preg_split('/[,，、]/u', (string)$spec) ?: [] as $name) {
			$name = trim($name);
			if ($name === '' || !isset($specMap[$name])) continue;
			if (isset($used[(int)$specMap[$name]['id']])) continue;
			$g = $specMap[$name];
			$g['inSku'] = false;
			$out[] = $g;
			$used[(int)$g['id']] = true;
		}
		return $out;
	}


	/** 菜品加料组：按 ID 关系取；未建关系时回落到 addons 组名文本（兼容老数据） */
	private function addonGroupsOfProduct($productId, $addons, array $addonMap, array $relMap = [])
	{
		$out = [];
		$used = [];
		foreach (($relMap[$productId] ?? []) as $gid) {
			if (!isset($addonMap[$gid])) continue;
			$out[] = $addonMap[$gid];
			$used[$gid] = true;
		}
		foreach ($addonMap as $gid => $g) {
			if (isset($used[$gid])) continue;
			if (in_array($g['name'], preg_split('/[,，、]/u', (string)$addons) ?: [], true)) {
				$out[] = $g;
				$used[$gid] = true;
			}
		}
		return $out;
	}


	/** 门店名（boss-dashboard 用） */
	private function shopNameOf($shopCode)
	{
		$name = \Yii::$app->db->createCommand(
			'SELECT shop_name FROM tbl_sys_shop_info WHERE shop_code = :c LIMIT 1',
			[':c' => $shopCode]
		)->queryScalar();
		return (string)($name ?: $shopCode);
	}


	/** 请求体 JSON（老板端各 action 共用） */
	private function requestBody()
	{
		return json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
	}


	/**
	 * 图片路径归一化：数据库里只存「相对路径」（uploads/ 之下的路径），
	 * 由各端渲染时自行拼自己的后端基址。
	 *
	 * 背景：之前上传接口用 Yii::$app->request->hostInfo 拼了绝对地址，收银台是用
	 * http://localhost:8081 调接口的，于是库里存成了 http://localhost:8081/uploads/xxx.jpg
	 * ——这个地址只有收银机自己能打开，顾客手机的扫码点餐 H5、点餐宝、老板 H5 全部 404。
	 *
	 * 本方法同时承担三个职责：
	 *   1) 写入：把客户端可能回传的绝对地址 / dataURL 统一收敛为相对路径后再入库；
	 *   2) 读取：历史脏数据（绝对地址）在输出时自动剥成相对路径，无需等迁移；
	 *   3) 安全：只放行 uploads/ 开头且不含 .. 的路径，避免存进外链或目录穿越。
	 *
	 * @param  mixed $v 原始值（相对路径 / 绝对 URL / dataURL / null）
	 * @return string   相对路径（'' = 无图）
	 */
	protected function imagePath($v)
	{
		$v = trim((string)$v);
		if ($v === '') return '';
		if (stripos($v, 'data:image/') === 0) return '';   // base64 不允许直接入库
		if (preg_match('#^https?://[^/]+(/.*)$#i', $v, $m)) $v = $m[1];  // 剥协议+主机+端口
		$v = ltrim(str_replace('\\', '/', $v), '/');
		if (strpos($v, 'uploads/') !== 0) return '';       // 只认站内 uploads 目录
		if (strpos($v, '..') !== false) return '';
		return $v;
	}


	private function pinyinInitials($str)
	{
		$out = '';
		$gb = @iconv('UTF-8', 'GBK//IGNORE', (string)$str);
		if ($gb === false) return '';
		$len = strlen($gb);
		for ($i = 0; $i < $len; $i++) {
			$hi = ord($gb[$i]);
			if ($hi < 0x81) {
				if (preg_match('/[a-zA-Z0-9]/', $gb[$i])) $out .= strtoupper($gb[$i]);
				continue;
			}
			if ($i + 1 >= $len) break;
			$lo = ord($gb[++$i]);
			$code = ($hi << 8) | $lo;
			foreach (self::$pyRanges as $r) {
				if ($code >= $r[0] && $code <= $r[1]) { $out .= $r[2]; break; }
			}
		}
		return $out;
	}


	/** 商品行映射 */
	private function goodsRowOf($r)
	{
		return [
			'id'          => (int)$r['id'],
			'code'        => (string)$r['code'],
			'name'        => (string)$r['name'],
			'category'    => (string)$r['category'],
			'image'       => $this->imagePath($r['image'] ?? ''),
			'description' => (string)($r['description'] ?? ''),
			'price'       => (float)$r['price'],
			'origPrice'   => $r['orig_price'] !== null ? (float)$r['orig_price'] : null,
			'memberPrice' => $r['member_price'] !== null ? (float)$r['member_price'] : null,
			'unit'        => (string)($r['unit'] ?: '份'),
			'tag'         => (string)($r['tag'] ?? ''),
			'spec'        => (string)($r['spec'] ?? ''),
			'addons'      => (string)($r['addons'] ?? ''),
			// 定价模式：sku=按 SKU 组合定价（价格/库存以 tbl_product_sku 为准）
			'priceMode'   => ((string)($r['price_mode'] ?? 'unit') === 'sku') ? 'sku' : 'unit',
			'soldout'     => (int)$r['soldout'],
			'sales'       => (int)$r['sales'],
			'useStock'    => (int)$r['use_stock'],
			'stockQty'    => (float)$r['stock_qty'],
			'alertQty'    => (float)$r['alert_qty'],
			'soldoutAuto' => (int)$r['soldout_auto'],
		];
	}


	/** 支付方式说明文案（按 type 映射，remark 优先） */
	private function payMethodDesc($r)
	{
		$remark = trim((string)($r['remark'] ?? ''));
		if ($remark !== '') return $remark;
		$map = [
			'现金'   => '自动计算找零',
			'扫码'   => '扫码枪 / 收款码 / 聚合码',
			'银行卡' => 'POS 刷卡',
			'会员'   => '储值余额抵扣，可组合支付',
			'团购券' => '第三方团购券核销',
			'挂账'   => '需具备挂账权限的员工才能操作',
		];
		return $map[(string)$r['type']] ?? '';
	}


	/**
	 * P1（2026-11-17）：登录前只读结构检查 tbl_cashiers.must_change_password。
	 *
	 * 该列由正式迁移 20261031_03_cashier_must_change_password.sql 添加。若数据库
	 * 版本落后，旧代码会在 query 时抛「Unknown column」并以 HTTP 500 暴露，
	 * 现场无法判断是密码错还是迁移未执行。这里明确返回 503 + errorCode，
	 * 要求先执行迁移，绝不吞掉错误继续登录。
	 *
	 * @return array|null null=结构就绪；否则为可直接输出的 JSON 错误体。
	 */
	protected function cashierSchemaError(): ?array
	{
		try {
			$ok = (int)\Yii::$app->db->createCommand(
				"SELECT COUNT(*) FROM information_schema.COLUMNS
				  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_cashiers'
				    AND COLUMN_NAME = 'must_change_password'"
			)->queryScalar();
		} catch (\Throwable $e) {
			\Yii::error('tbl_cashiers schema check failed: ' . $e->getMessage(), 'schema');
			\Yii::$app->response->statusCode = 503;
			return [
				'success' => false, 'code' => 503, 'errorCode' => 'E_SCHEMA_CHECK_FAILED',
				'message' => '数据库结构检查失败，请联系管理员执行正式迁移后重试',
			];
		}
		if ($ok < 1) {
			\Yii::error(
				'tbl_cashiers.must_change_password missing; migration 20261031_03 not applied',
				'schema');
			\Yii::$app->response->statusCode = 503;
			return [
				'success' => false, 'code' => 503, 'errorCode' => 'E_SCHEMA_MIGRATION_REQUIRED',
				'message' => '数据库缺少 tbl_cashiers.must_change_password，请执行迁移 '
					. '20261031_03_cashier_must_change_password.sql 后重试',
			];
		}
		return null;
	}


	/**
		密码哈希：示例数据里的 password_hash 是占位符。实际用 password_hash('123456', PASSWORD_DEFAULT) 生成，存到数据库。
		记住工号：用 localStorage 保存工号，下次打开自动填充。
	*/
	 public function actionLogin()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		
		$rawBody = \Yii::$app->request->getRawBody();
        $post = \Yii::$app->request->post();
        $get = \Yii::$app->request->getQueryParams();
		// 写入日志 @runtime/logs/app.log
		if( 1 == 2 ){
			\Yii::info([
				'action' => 'action-index',
				'GET参数' => $get,
				'POST参数' => $post,
				'原始body' => $rawBody,
			], 'request-log');
		}

		//return;
        $data = json_decode(\Yii::$app->request->getRawBody(), true);

        $employeeNo = $data['employeeNo'] ?? '';
        $password = $data['password'] ?? '';

        if (!$employeeNo || !$password) {
            return ['success' => false, 'message' => '请输入工号和密码'];
        }

        // 与点餐宝员工名册共用同一门店作用域：令牌 → 机器码绑定 → 唯一门店；
        // 多门店且无法确定时拒绝登录，绝不在全局范围按工号匹配。
        $shopCode = $this->publicLoginShopCode();
        if ($shopCode === '') {
            return ['success' => false, 'message' => '无法确定当前门店，请联系管理员绑定门店后再登录'];
        }

        $cashier = $this->findCashier($employeeNo, $shopCode);

        if (!$cashier) {
            return ['success' => false, 'message' => '工号不存在'];
        }

        if ($cashier->status !== '正常') {
            return ['success' => false, 'message' => '该账号已被停用'];
        }

        // ===== 连续输错锁定 =====
        $maxFail = 5;          // 连续失败上限
        $lockMinutes = 15;     // 锁定时长（分钟）
        $now = date('Y-m-d H:i:s');

        if (!empty($cashier->locked_until)) {
            if ($now < $cashier->locked_until) {
                // 仍在锁定期内：不透露剩余次数，只提示锁定
                return ['success' => false, 'locked' => true,
                        'message' => '连续输错次数过多，账号已临时锁定，请稍后再试或联系店长解锁'];
            }
            // 锁定已过期：自动解锁，清零计数
            $cashier->fail_count = 0;
            $cashier->locked_until = null;
        }

        // 验证密码
        if (!password_verify($password, $cashier->password_hash)) {
            $cashier->fail_count = (int)$cashier->fail_count + 1;

            if ($cashier->fail_count >= $maxFail) {
                // 达到上限：锁定
                $cashier->locked_until = date('Y-m-d H:i:s', time() + $lockMinutes * 60);
                $cashier->save();
                \Yii::error("账号 {$employeeNo} 连续输错 {$cashier->fail_count} 次，已锁定 {$lockMinutes} 分钟", 'login-lock');
                return ['success' => false, 'locked' => true,
                        'message' => "连续输错 {$maxFail} 次，账号已锁定 {$lockMinutes} 分钟，可联系店长立即解锁"];
            }

            $cashier->save();
            $left = $maxFail - $cashier->fail_count;
            return ['success' => false,
                    'message' => "密码错误，还可尝试 {$left} 次"];
        }

        // 登录成功：清零失败计数与锁定时间，签发会话令牌
        $cashier->fail_count = 0;
        $cashier->locked_until = null;
        $cashier->last_login_at = $now;
        $cashier->save();

        // 签发 7 天有效令牌（收银端 C# 与点餐宝登录后携带，用于 L2 高危接口鉴权）
        $token = $this->issueBossToken($cashier);

        return [
            'success' => true,
            'message' => '登录成功',
            'token' => $token,
            'name' => $cashier->name,
            'role' => $cashier->role,
            'employeeNo' => $cashier->employee_no,
            'shopCode' => $cashier->shop_code,
            'mustChangePassword' => (int)$cashier->must_change_password === 1,
            // 只回布尔值，不返回密码/哈希；撤单弹窗据此提前提示「未设置退菜/撤单密码」
            'hasReturnPwd' => (string)($cashier->return_password_hash ?? '') !== '',
        ];
    }

    /**
     * 首次登录/管理员重置后的强制改密。
     * POST JSON: { oldPassword, newPassword }，Authorization: Bearer <token>
     */
    public function actionChangePassword()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $header = (string)\Yii::$app->request->headers->get('Authorization', '');
        $token = trim(preg_replace('/^Bearer\s+/i', '', $header));
        $data = json_decode((string)\Yii::$app->request->getRawBody(), true) ?: [];
        $old = (string)($data['oldPassword'] ?? '');
        $new = (string)($data['newPassword'] ?? '');
        if ($token === '') { \Yii::$app->response->statusCode = 401; return ['success' => false, 'code' => 401, 'errorCode' => 'E_AUTH_REQUIRED', 'message' => '需要登录令牌']; }
        if ($old === '' || mb_strlen($new) < 8 || mb_strlen($new) > 64) {
            \Yii::$app->response->statusCode = 400;
            return ['success' => false, 'code' => 400, 'errorCode' => 'E_PASSWORD_INVALID', 'message' => '原密码必填，新密码需 8~64 位'];
        }
        if (hash_equals($old, $new)) {
            \Yii::$app->response->statusCode = 400;
            return ['success' => false, 'code' => 400, 'errorCode' => 'E_PASSWORD_SAME', 'message' => '新密码不能与原密码相同'];
        }
        $cashier = \app\models\TblCashiers::find()->where(['token' => $token, 'status' => '正常'])->one();
        if (!$cashier || !password_verify($old, (string)$cashier->password_hash)) {
            \Yii::$app->response->statusCode = 401;
            return ['success' => false, 'code' => 401, 'errorCode' => 'E_PASSWORD_INVALID', 'message' => '原密码错误'];
        }
        $cashier->password_hash = password_hash($new, PASSWORD_DEFAULT);
        $cashier->must_change_password = 0;
        $cashier->fail_count = 0;
        $cashier->locked_until = null;
        if (!$cashier->save()) {
            \Yii::$app->response->statusCode = 500;
            return ['success' => false, 'code' => 500, 'errorCode' => 'E_PASSWORD_SAVE', 'message' => '密码保存失败'];
        }
        // 首次密码文件在改密成功后销毁；备份/诊断包排除该文件。
        $initialFile = getenv('LSF_INITIAL_PASSWORD_FILE') ?: 'C:\ProgramData\Lishoufu\config\admin-initial-password.txt';
        if (is_file($initialFile)) @unlink($initialFile);
        \Yii::info("员工 {$cashier->employee_no} 完成强制改密", 'staff');
        return ['success' => true, 'message' => '密码已修改', 'mustChangePassword' => false];
    }


    /**
     * 店长/管理员手动解锁（立即恢复登录，清零失败计数）
     * POST JSON: { operatorNo: 店长工号, employeeNo: 要解锁的工号 }
     */
    public function actionUnlock()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $data = json_decode(\Yii::$app->request->getRawBody(), true);
        $operatorNo = $data['operatorNo'] ?? '';
        $employeeNo = $data['employeeNo'] ?? '';

        if (!$operatorNo || !$employeeNo) {
            return ['success' => false, 'message' => '请提供操作人工号和目标工号'];
        }

        $operator = $this->findCashier($operatorNo);
        if (!$operator || !in_array($operator->role, ['店长', '管理员'])) {
            return ['success' => false, 'message' => '只有店长或管理员可以解锁账号'];
        }

        $cashier = $this->findCashier($employeeNo);
        if (!$cashier) {
            return ['success' => false, 'message' => '工号不存在'];
        }

        $cashier->fail_count = 0;
        $cashier->locked_until = null;
        $cashier->save();

        \Yii::info("{$operator->name}({$operator->employee_no}) 解锁了 {$cashier->employee_no}", 'login-lock');
        $this->writeOpLog(
            $operatorNo,
            '解锁账号',
            "{$cashier->name}（{$cashier->employee_no}）",
            '店长手动解锁登录锁定',
            'warn',
            $data['device'] ?? ''
        );
        return ['success' => true, 'message' => "已解锁 {$cashier->name}（{$cashier->employee_no}），可重新登录"];
    }


    /**
     * 员工账号 启用/停用
     * POST JSON: { employeeNo, targetStatus: 启用|停用 }
     * 停用账号无法登录（actionLogin 已有 status 校验）；至少保留一位启用中的店长
     */
    public function actionStaffToggle()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $data = json_decode(\Yii::$app->request->getRawBody(), true);
        $employeeNo = $data['employeeNo'] ?? '';
        $target = $data['targetStatus'] ?? '';

        if (!in_array($target, ['启用', '停用'])) {
            return ['success' => false, 'message' => '无效的状态'];
        }

        $cashier = $this->findCashier($employeeNo);
        if (!$cashier) {
            return ['success' => false, 'message' => '工号不存在'];
        }

        if ($target === '停用' && $cashier->role === '店长') {
            $activeBoss = \app\models\TblCashiers::find()
                ->where(['role' => '店长', 'status' => '正常', 'shop_code' => $this->currentShopCode()])->count();
            if ($activeBoss <= 1) {
                return ['success' => false, 'message' => '门店至少需要保留一位启用的店长'];
            }
        }

        $cashier->status = $target === '启用' ? '正常' : '停用';
        // 停用时同时清空锁定与失败计数，避免恢复后带旧状态
        if ($target === '停用') {
            $cashier->fail_count = 0;
            $cashier->locked_until = null;
        }
        $cashier->save();

        $this->writeOpLog(
            $data['operatorNo'] ?? '',
            $target === '启用' ? '启用账号' : '停用账号',
            "{$cashier->name}（{$cashier->employee_no}）",
            $target === '启用' ? '恢复账号登录' : '停用后该账号无法登录',
            $target === '启用' ? '' : 'danger',
            $data['device'] ?? ''
        );

        return ['success' => true, 'message' => "已{$target} {$cashier->name}（{$cashier->employee_no}）"];
    }


    /**
     * 重置员工密码：支持店长自定义新密码（newPwd，6~20位）；不传则保留随机 6 位数字兜底
     * 同步清零锁定与失败计数。操作日志不记录密码明文。
     * POST JSON: { employeeNo, newPwd? }
     */
    public function actionStaffResetPwd()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $data = json_decode(\Yii::$app->request->getRawBody(), true);
        $employeeNo = $data['employeeNo'] ?? '';
        $newPwd = trim((string)($data['newPwd'] ?? ''));

        $cashier = $this->findCashier($employeeNo);
        if (!$cashier) {
            return ['success' => false, 'message' => '工号不存在'];
        }

        $isCustom = $newPwd !== '';
        if ($isCustom) {
            if (mb_strlen($newPwd) < 6 || mb_strlen($newPwd) > 20) {
                return ['success' => false, 'message' => '新密码长度需为 6~20 位'];
            }
        } else {
            $newPwd = (string)random_int(100000, 999999);
        }
        $cashier->password_hash = password_hash($newPwd, PASSWORD_DEFAULT);
        $cashier->must_change_password = 1;
        $cashier->fail_count = 0;
        $cashier->locked_until = null;
        if (!$cashier->save()) {
            return ['success' => false, 'message' => '保存失败，请重试'];
        }

        \Yii::info("重置员工 {$cashier->employee_no} 密码", 'staff');
        $this->writeOpLog(
            $data['operatorNo'] ?? '',
            '重置密码',
            "{$cashier->name}（{$cashier->employee_no}）",
            $isCustom ? '重置为自定义密码' : '重置为随机初始密码',
            '',
            $data['device'] ?? ''
        );
        return [
            'success' => true,
            'message' => "已重置 {$cashier->name}（{$cashier->employee_no}）的密码",
        ];
    }


    /**
     * 删除员工：已停用（业务规则变更 2026-10-04）
     * 员工账号只允许"停用"，不允许物理删除（保留历史操作/订单关联），此接口一律拒绝。
     * POST JSON: { employeeNo }
     */
    public function actionStaffDelete()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $data = json_decode(\Yii::$app->request->getRawBody(), true);
        $employeeNo = $data['employeeNo'] ?? '';

        $cashier = $this->findCashier($employeeNo);
        if (!$cashier) {
            return ['success' => false, 'message' => '工号不存在'];
        }

        return [
            'success' => false,
            'message' => '员工账号仅支持停用，不允许删除，请使用「停用」操作',
        ];
    }


    /**
     * 员工列表（员工管理页数据源）
     * GET r=tblgoods/staff-list
     * 返回 code/data 结构，手机号明文，状态映射为 启用/停用
     * 不含 pos_visible=0 的角色账号（如老板——只在老板助手出现）
     */
    public function actionStaffList()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        // 隐藏角色名单（PHP 侧过滤，规避跨表 JOIN 字符集差异）
        $hiddenRoles = \Yii::$app->db->createCommand(
            "SELECT `name` FROM tbl_roles WHERE shop_code = '' AND pos_visible = 0"
        )->queryColumn();

        $rows = \app\models\TblCashiers::find()
            ->where(['shop_code' => $this->currentShopCode()])
            ->orderBy(['id' => SORT_ASC])
            ->asArray()
            ->all();

        $list = [];
        foreach ($rows as $r) {
            if (in_array($r['role'], $hiddenRoles)) {
                continue; // 老板等管理侧角色：收银端不可见
            }
            $phone = (string)$r['phone'];

            $list[] = [
                'id'          => (int)$r['id'],
                'name'        => $r['name'],
                'phone'       => $phone,
                'employeeNo'  => $r['employee_no'],
                'role'        => $r['role'],
                'parttime'    => (int)($r['parttime'] ?? 0),
                'lastLogin'   => $r['last_login_at'] ?: '',
                'status'      => $r['status'] === '正常' ? '启用' : '停用',
                'permissions' => $r['permissions'] ?: '',
            ];
        }

        return ['code' => 200, 'data' => $list];
    }


    /**
     * 新建员工（写库）
     * POST JSON: { name, phone, role, parttime, initPwd? }
     * 工号自动生成（现有最大编号+1），初始密码默认6位随机数字
     */
    public function actionStaffCreate()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $data = json_decode(\Yii::$app->request->getRawBody(), true);
        $name     = trim($data['name'] ?? '');
        $phone    = trim($data['phone'] ?? '');
        $role     = trim($data['role'] ?? '');
        $parttime = !empty($data['parttime']) ? 1 : 0;
        $initPwd  = (string)($data['initPwd'] ?? '');

        if ($name === '' || $phone === '' || $role === '') {
            return ['success' => false, 'message' => '姓名、手机号、角色不能为空'];
        }
        // B5 M1-R1：只能分配本店可见角色（全局模板 pos_visible=1 + 本店自定义），
        // 不能把其他门店的自定义角色分配给本店员工。
        $staffShop = $this->currentShopCode();
        if (!in_array($role, $this->staffRoles($staffShop), true)) {
            return ['success' => false, 'message' => "角色「{$role}」不属于本店或不可分配"];
        }
        if (!preg_match('/^1\d{10}$/', $phone)) {
            return ['success' => false, 'message' => '手机号格式不正确'];
        }

        // 手机号唯一校验（限本店铺）
        $dupPhone = \app\models\TblCashiers::find()
            ->where(['phone' => $phone, 'shop_code' => $this->currentShopCode()])->exists();
        if ($dupPhone) {
            return ['success' => false, 'message' => '该手机号已被其他员工使用'];
        }

        // 同名在职员工校验（限本店铺）
        $dupName = \app\models\TblCashiers::find()
            ->where(['name' => $name, 'status' => '正常', 'shop_code' => $this->currentShopCode()])->exists();
        if ($dupName) {
            return ['success' => false, 'message' => '已存在同名在职员工'];
        }

        // 工号自动生成：本店铺内现有最大数字编号 +1（保留原前缀风格）
        $maxRow = \app\models\TblCashiers::find()
            ->select('employee_no')
            ->where(['shop_code' => $this->currentShopCode()])
            ->orderBy("LENGTH(employee_no) DESC, employee_no DESC")
            ->asArray()
            ->column();
        $maxNum = 1000;
        foreach ($maxRow as $no) {
            if (preg_match('/(\d{4})$/', $no, $m)) {
                $maxNum = max($maxNum, (int)$m[1]);
            }
        }
        $newNo = 'GX' . ($maxNum + 1);

        if ($initPwd === '') {
            $initPwd = (string)random_int(100000, 999999);
        }

        $cashier = new \app\models\TblCashiers();
        $cashier->shop_code    = $this->currentShopCode();   // 归属当前绑定店铺
        $cashier->employee_no  = $newNo;
        $cashier->name         = $name;
        $cashier->phone        = $phone;
        $cashier->role         = $role;
        $cashier->parttime     = $parttime;
        $cashier->password_hash = password_hash($initPwd, PASSWORD_DEFAULT);
        $cashier->status       = '正常';
        if (!$cashier->save(false)) {
            return ['success' => false, 'message' => '保存失败，请重试'];
        }

        \Yii::info("新建员工 {$newNo}（{$name}，{$role}）", 'staff');
        $this->writeOpLog(
            $data['operatorNo'] ?? '',
            '新建员工',
            "{$name}（{$newNo}）",
            "角色：" . ($parttime ? '兼职收银' : $role) . "，初始密码 {$initPwd}",
            '',
            $data['device'] ?? ''
        );
        return [
            'success' => true,
            'message' => "已创建员工 {$name}，工号 {$newNo}，初始密码 {$initPwd}",
            'employeeNo' => $newNo,
            'initPwd' => $initPwd,
        ];
    }


    /**
     * 保存员工权限（JSON 存库）
     * POST JSON: { employeeNo, permissions: {permKey: 0|1, ...} }
     */
    public function actionStaffPermsSave()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $data = json_decode(\Yii::$app->request->getRawBody(), true);
        $employeeNo = $data['employeeNo'] ?? '';
        $perms = $data['permissions'] ?? null;

        if (!is_array($perms)) {
            return ['success' => false, 'message' => '权限数据无效'];
        }

        $cashier = $this->findCashier($employeeNo);
        if (!$cashier) {
            return ['success' => false, 'message' => '工号不存在'];
        }

        $cashier->permissions = json_encode($perms, JSON_UNESCAPED_UNICODE);
        if (!$cashier->save(false)) {
            return ['success' => false, 'message' => '保存失败，请重试'];
        }

        $onCount = count(array_filter($perms));
        $this->writeOpLog(
            $data['operatorNo'] ?? '',
            '保存权限',
            "{$cashier->name}（{$cashier->employee_no}）",
            "保存权限配置（开启 {$onCount} 项）",
            '',
            $data['device'] ?? ''
        );

        return ['success' => true, 'message' => "已保存 {$cashier->name} 的权限"];
    }


    // ============================================================
    // 操作日志（落库 tbl_op_logs，仅店长/管理员可查看）
    // ============================================================

    /**
     * 写一条操作日志（服务端统一入口，前端无法直接伪造操作人）
     * @param string $operatorNo 操作人工号（后端按库中姓名落库）
     */
    /**
     * 写操作日志
     * @param string $nameOverride 操作人姓名（老板端等无机器码场景下 currentShopCode 会回落默认店，
     *                             直接用登录账号的姓名，避免反查不到人而写了空名字）
     */
    protected function writeOpLog($operatorNo, $action, $target, $detail, $level = '', $device = '', $nameOverride = '')
    {
        try {
            $name = (string)$nameOverride;
            if ($name === '' && $operatorNo) {
                $op = $this->findCashier($operatorNo);
                if ($op) {
                    $name = $op->name;
                }
            }
            \Yii::$app->db->createCommand()->insert('tbl_op_logs', [
                'operator_no'   => (string)$operatorNo,
                'operator_name' => $name,
                'action'        => mb_substr((string)$action, 0, 40),
                'target'        => mb_substr((string)$target, 0, 80),
                'detail'        => mb_substr((string)$detail, 0, 255),
                'level'         => (string)$level,
                'device'        => mb_substr((string)$device, 0, 40) ?: '收银台',
                'ip'            => (string)\Yii::$app->request->userIP,
                'created_at'    => date('Y-m-d H:i:s'),
            ])->execute();
        } catch (\Throwable $e) {
            \Yii::warning('写操作日志失败: ' . $e->getMessage(), 'oplog');
        }
    }


    /**
     * 前端补记一条操作日志（查看、打开页面等纯前端行为）
     * POST JSON: { operatorNo, action, target, detail, level, device }
     */
    public function actionOplogAdd()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $data = json_decode(\Yii::$app->request->getRawBody(), true);
        $this->writeOpLog(
            $data['operatorNo'] ?? '',
            $data['action'] ?? '',
            $data['target'] ?? '',
            $data['detail'] ?? '',
            $data['level'] ?? '',
            $data['device'] ?? ''
        );
        return ['success' => true, 'message' => 'ok'];
    }


    /**
     * 操作日志分页查询（仅店长/管理员）
     * POST JSON: { operatorNo, page, pageSize, keyword }
     */
    public function actionOplogList()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $data = json_decode(\Yii::$app->request->getRawBody(), true);
        $operatorNo = $data['operatorNo'] ?? '';
        $page     = max(1, (int)($data['page'] ?? 1));
        $pageSize = min(100, max(1, (int)($data['pageSize'] ?? 20)));

        if (!$this->isBoss($operatorNo)) {
            return ['code' => 403,
                    'message' => '只有店长或管理员可以查看操作日志',
                    'data' => ['total' => 0, 'page' => 1, 'pageSize' => $pageSize, 'list' => [],
                               'notice' => '只有店长或管理员可以查看操作日志']];
        }

        $keyword  = trim((string)($data['keyword'] ?? ''));

        $where = '';
        if ($keyword !== '') {
            $kw = addslashes($keyword);
            $where = " WHERE (action LIKE '%{$kw}%' OR target LIKE '%{$kw}%' "
                   . "OR detail LIKE '%{$kw}%' OR operator_name LIKE '%{$kw}%') ";
        }

        $total = (int)\Yii::$app->db
            ->createCommand("SELECT COUNT(*) FROM tbl_op_logs{$where}")
            ->queryScalar();

        $offset = ($page - 1) * $pageSize;
        $rows = \Yii::$app->db->createCommand(
            "SELECT operator_name, action, target, detail, level, device, created_at
             FROM tbl_op_logs{$where}
             ORDER BY id DESC LIMIT {$offset}, {$pageSize}"
        )->queryAll();

        $list = [];
        foreach ($rows as $r) {
            $list[] = [
                'time'     => $r['created_at'],
                'operator' => $r['operator_name'] ?: '未知',
                'op'       => $r['action'],
                'target'   => $r['target'],
                'detail'   => $r['detail'],
                'level'    => $r['level'],
                'device'   => $r['device'],
            ];
        }

        return [
            'code' => 200,
            'data' => ['total' => $total, 'page' => $page, 'pageSize' => $pageSize, 'list' => $list],
        ];
    }


    /**
     * 清空操作日志（仅店长/管理员，清空行为本身也会留痕）
     * POST JSON: { operatorNo }
     */
    public function actionOplogClear()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $data = json_decode(\Yii::$app->request->getRawBody(), true);
        $operatorNo = $data['operatorNo'] ?? '';

        if (!$this->isBoss($operatorNo)) {
            return ['success' => false, 'message' => '只有店长或管理员可以清空操作日志'];
        }

        $count = (int)\Yii::$app->db->createCommand('SELECT COUNT(*) FROM tbl_op_logs')->queryScalar();
        \Yii::$app->db->createCommand('DELETE FROM tbl_op_logs')->execute();
        $this->writeOpLog($operatorNo, '清空日志', '操作日志', "清空 {$count} 条历史日志", 'danger');

        return ['success' => true, 'message' => "已清空 {$count} 条操作日志"];
    }


    // ============================================================
    // 角色管理（落库 tbl_roles + tbl_perms）
    // ============================================================

    /**
     * 角色写操作必须由店长/管理员/老板令牌发起（不能只依赖前端传的 operatorNo）。
     * @return array|null 通过时返回员工行（含 shop_code/role），失败时已输出 403 并返回 null
     */
    private function currentRoleAdmin()
    {
        $cashier = $this->requestTokenCashier();
        if (!$cashier) {
            $this->denyWithStatus(403, 'E_ROLE_ADMIN_REQUIRED', '该操作需要登录后由店长或老板执行');
            return null;
        }
        $role = (string)$cashier['role'];
        $shop = (string)($cashier['shop_code'] ?? '');
        if (!in_array($role, ['店长', '管理员', '老板'], true) && !$this->isCrossShop($role, $shop)) {
            $this->denyWithStatus(403, 'E_ROLE_ADMIN_REQUIRED', '仅店长或老板可管理角色');
            return null;
        }
        return $cashier;
    }

    /**
     * 角色与权限清单（员工管理页初始化）
     * GET r=tblgoods/role-list
     * 仅返回 pos_visible=1 的角色——老板等管理侧角色不在收银端出现
     */
    public function actionRoleList()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $admin = $this->currentRoleAdmin();
        if (!$admin) return ['code' => 403, 'message' => '仅店长或老板可管理角色'];
        $adminShop = (string)($admin['shop_code'] ?? '');
        $isOwner = $this->isCrossShop($admin['role'], $adminShop);

        $roles = \Yii::$app->db->createCommand(
            "SELECT id, `name`, shop_code, is_system, permissions, data_scope, remark
               FROM tbl_roles
              WHERE pos_visible = 1 AND data_scope <> 'all'
                AND (shop_code = :s OR shop_code = '')
              ORDER BY CASE WHEN shop_code = :s2 THEN 0 ELSE 1 END, sort_order ASC, id ASC",
            [':s' => $adminShop, ':s2' => $adminShop]
        )->queryAll();

        $out = [];
        $seen = [];
        foreach ($roles as $r) {
            $name = (string)$r['name'];
            if (isset($seen[$name])) continue;
            $seen[$name] = true;
            $isGlobal = (string)$r['shop_code'] === '';
            $out[] = [
                'id'          => (int)$r['id'],
                'name'        => $name,
                'shopCode'    => (string)$r['shop_code'],
                'isSystem'    => (int)$r['is_system'],
                'permissions' => $r['permissions'] ?: '{}',
                'dataScope'   => $r['data_scope'] === 'all' ? 'all' : 'shop',
                'remark'      => $r['remark'],
                'staffCount'  => (int)\app\models\TblCashiers::find()
                    ->where(['role' => $name, 'shop_code' => $adminShop])->count(),
                // 店长：全局模板只读；老板：可编辑（老板角色本身仍固定）
                'canEdit'     => ($r['data_scope'] !== 'all') && ($isOwner || !$isGlobal),
                'canDelete'   => ((int)$r['is_system'] === 0 && $r['data_scope'] !== 'all')
                    && ($isOwner || (!$isGlobal && (string)$r['shop_code'] === $adminShop)),
            ];
        }

        $perms = [];
        $allowed = array_fill_keys($this->permissionAllowlist(), true);
        foreach (\Yii::$app->db->createCommand(
            "SELECT perm_key, `name`, group_label, description, is_sensitive
             FROM tbl_perms ORDER BY sort_order ASC, id ASC"
        )->queryAll() as $p) {
            // P0-3：不在 allowlist 的历史权限不再向前端展示
            if (!isset($allowed[$p['perm_key']])) continue;
            $perms[] = [
                'permKey'     => $p['perm_key'],
                'name'        => $p['name'],
                'groupLabel'  => $p['group_label'],
                'description' => $p['description'],
                'isSensitive' => (int)$p['is_sensitive'],
            ];
        }

        return ['code' => 200, 'data' => ['roles' => $out, 'perms' => $perms]];
    }


    /**
     * 保存角色（新建或修改）
     * POST JSON: { id?, name, remark, permissions:{...}, operatorNo }
     * 角色改名会同步更新该角色下员工的 role 字段
     * B5 M1-R1：店长只能操作本门店自定义角色；data_scope 由后端强制 shop，不信任客户端。
     */
    public function actionRoleSave()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $admin = $this->currentRoleAdmin();
        if (!$admin) return ['success' => false, 'code' => 403];
        $adminShop = (string)($admin['shop_code'] ?? '');
        $isOwner = $this->isCrossShop($admin['role'], $adminShop);

        $data = json_decode(\Yii::$app->request->getRawBody(), true);
        $id = (int)($data['id'] ?? 0);
        $name = trim($data['name'] ?? '');
        $remark = trim($data['remark'] ?? '');
        $permsIn = $data['permissions'] ?? [];
        $operatorNo = $data['operatorNo'] ?? '';
        // 数据范围：店长强制 shop；老板可显式 all
        $scope = $isOwner && (($data['dataScope'] ?? 'shop') === 'all') ? 'all' : 'shop';

        if ($name === '') {
            return ['success' => false, 'message' => '请输入角色名称'];
        }
        if (!is_array($permsIn)) {
            return ['success' => false, 'message' => '权限数据无效'];
        }
        // P0-3：只接受当前权限目录内的 key，目录外键丢弃
        $unknown = [];
        $perms = $this->normalizePermissions($permsIn, $unknown);

        $db = \Yii::$app->db;
        $permJson = json_encode($perms, JSON_UNESCAPED_UNICODE);
        $onCount = count(array_filter($perms));

        // M1-R4 P2：冲突检查 + 写入必须在同一把数据库命名锁内串行化
        $lock = $this->acquireRoleNameLock();
        if ($lock === '') {
            return ['success' => false, 'message' => '角色数据正在变更，请稍后重试'];
        }
        try {

        if ($id > 0) {
            $old = $db->createCommand(
                'SELECT `name`, shop_code, is_system, data_scope FROM tbl_roles WHERE id = :id',
                [':id' => $id])->queryOne();
            if (!$old) {
                return ['success' => false, 'message' => '角色不存在'];
            }
            if ((string)$old['data_scope'] === 'all') {
                return ['success' => false, 'message' => '全门店角色固定全部权限，不可修改'];
            }
            if ((string)$old['data_scope'] !== 'all' && $scope === 'all') {
                return ['success' => false, 'message' => '既有角色不能原地升级为全门店，请新建全局全门店角色'];
            }
            if (!$isOwner && (string)$old['shop_code'] !== $adminShop) {
                return ['success' => false, 'message' => '无权修改其他门店的全局角色', 'code' => 403];
            }
            if (!$isOwner && (int)$old['is_system'] === 1) {
                return ['success' => false, 'message' => '店长不能修改全局内置角色', 'code' => 403];
            }
            if ((int)$old['is_system'] === 1 && $scope === 'all') {
                return ['success' => false, 'message' => '内置角色不可设为全门店范围'];
            }
            if ((int)$old['is_system'] === 1 && (string)$old['name'] !== $name) {
                return ['success' => false, 'message' => '内置角色不可重命名，只能修改权限'];
            }
            $targetShop = (string)$old['shop_code'];
            $dup = $db->createCommand(
                'SELECT id FROM tbl_roles WHERE `name` = :n AND shop_code = :s AND id <> :i LIMIT 1',
                [':n' => $name, ':s' => $targetShop, ':i' => $id])->queryOne();
            if ($dup) {
                return ['success' => false, 'message' => '本门店已存在同名角色'];
            }
            if ($name !== (string)$old['name']
                && $this->roleNameScopeConflict($name, $targetShop, $scope, $id)) {
                return ['success' => false, 'message' => '门店角色名不能与全门店角色重名'];
            }
            $upd = ['name' => $name, 'permissions' => $permJson, 'data_scope' => $scope, 'remark' => $remark];
            if ($this->roleHasUpdatedByColumn()) $upd['updated_by'] = (string)$admin['employee_no'];
            $tx = $db->beginTransaction();
            try {
                $db->createCommand()->update('tbl_roles', $upd, ['id' => $id])->execute();
                // 角色改名 → 同步该角色归属门店的员工；全局角色只同步没有同名门店角色的员工
                if ((string)$old['name'] !== $name) {
                    if ($targetShop !== '') {
                        $db->createCommand()->update('tbl_cashiers', ['role' => $name],
                            ['role' => (string)$old['name'], 'shop_code' => $targetShop])->execute();
                    } else {
                        // 两表 shop_code 排序规则不同，先取门店列表再作为值传入，避免 1267
                        $overrideShops = $db->createCommand(
                            "SELECT shop_code FROM tbl_roles WHERE `name` = :n AND shop_code <> ''",
                            [':n' => (string)$old['name']])->queryColumn();
                        $cond = ['role' => (string)$old['name']];
                        if ($overrideShops) {
                            $cond = ['and', ['role' => (string)$old['name']], ['not in', 'shop_code', $overrideShops]];
                        }
                        $db->createCommand()->update('tbl_cashiers', ['role' => $name], $cond)->execute();
                    }
                }
                $tx->commit();
            } catch (\Throwable $e) {
                if ($tx->isActive) $tx->rollBack();
                return ['success' => false, 'message' => '保存失败：' . $e->getMessage()];
            }
            $scopeText = $scope === 'all' ? '全部门店' : '仅本店';
            $this->writeOpLog($operatorNo, '保存角色', $name,
                "修改角色默认权限（开启 {$onCount} 项，数据范围：{$scopeText}）");
            return ['success' => true, 'message' => "角色「{$name}」已保存", 'id' => $id];
        }

        // 新建：店长只能建本店角色；老板可指定门店，data_scope=all 时落为全局模板
        $targetShop = $isOwner ? trim((string)($data['shopCode'] ?? $adminShop)) : $adminShop;
        if ($scope === 'all') $targetShop = '';
        $dup = $db->createCommand(
            'SELECT id FROM tbl_roles WHERE `name` = :n AND shop_code = :s LIMIT 1',
            [':n' => $name, ':s' => $targetShop])->queryOne();
        if ($dup) {
            return ['success' => false, 'message' => '本门店已存在同名角色'];
        }
        if ($this->roleNameScopeConflict($name, $targetShop, $scope)) {
            return ['success' => false, 'message' => $scope === 'all'
                ? '全门店角色名不能与任何门店角色重名'
                : '门店角色名不能与全门店角色重名'];
        }
        $cols = [
            'name' => $name,
            'shop_code' => $targetShop,
            'is_system' => 0,
            'permissions' => $permJson,
            'data_scope' => $scope,
            'remark' => $remark,
            'sort_order' => (int)$db->createCommand('SELECT IFNULL(MAX(sort_order),0)+1 FROM tbl_roles')->queryScalar(),
        ];
        if ($this->roleHasUpdatedByColumn()) $cols['created_by'] = (string)$admin['employee_no'];
        $db->createCommand()->insert('tbl_roles', $cols)->execute();
        $newId = (int)$db->getLastInsertID();

        $scopeText = $scope === 'all' ? '全部门店' : '仅本店';
        $this->writeOpLog($operatorNo, '新建角色', $name,
            "新增角色（开启 {$onCount} 项权限，数据范围：{$scopeText}）");
        return ['success' => true, 'message' => "角色「{$name}」已创建", 'id' => $newId];
        } finally {
            $this->releaseRoleNameLock($lock);
        }
    }


    /**
     * 删除角色（系统内置角色不可删；有员工使用时不可删）
     * POST JSON: { id, operatorNo }
     * B5 M1-R1：店长只能删本店自定义角色，且只统计本店员工；老板可跨店。
     */
    public function actionRoleDelete()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $admin = $this->currentRoleAdmin();
        if (!$admin) return ['success' => false, 'code' => 403];
        $adminShop = (string)($admin['shop_code'] ?? '');
        $isOwner = $this->isCrossShop($admin['role'], $adminShop);

        $data = json_decode(\Yii::$app->request->getRawBody(), true);
        $id = (int)($data['id'] ?? 0);
        $operatorNo = $data['operatorNo'] ?? '';

        $db = \Yii::$app->db;
        $role = $db->createCommand(
            'SELECT `name`, shop_code, is_system, data_scope FROM tbl_roles WHERE id = :id',
            [':id' => $id])->queryOne();
        if (!$role) {
            return ['success' => false, 'message' => '角色不存在'];
        }
        if ((int)$role['is_system'] === 1) {
            return ['success' => false, 'message' => '系统内置角色不可删除'];
        }
        if ((string)$role['data_scope'] === 'all') {
            return ['success' => false, 'message' => '全门店角色不可删除'];
        }
        if (!$isOwner && (string)$role['shop_code'] !== $adminShop) {
            return ['success' => false, 'message' => '无权删除其他门店的全局角色', 'code' => 403];
        }

        $q = \app\models\TblCashiers::find()->where(['role' => $role['name']]);
        if ((string)$role['shop_code'] !== '') {
            $q->andWhere(['shop_code' => (string)$role['shop_code']]);
        }
        $used = (int)$q->count();
        if ($used > 0) {
            return ['success' => false, 'message' => "还有 {$used} 名员工使用该角色，请先调整他们的角色"];
        }

        $db->createCommand()->delete('tbl_roles', ['id' => $id])->execute();
        $this->writeOpLog($operatorNo, '删除角色', $role['name'], '删除自定义角色', 'danger');

        return ['success' => true, 'message' => "角色「{$role['name']}」已删除"];
    }

	
	// 安全修复（2026-10-06）：已删除调试遗留接口 actionLoginResetPwd ——
	// 该接口允许匿名重置任意员工密码（还可 GET 直接调用），正式重置入口为
	// staff-reset-pwd（已列入 L2 令牌级白名单，需登录后才能操作）。

    public function actionIndex()
    {
		
		$list = Tblgoods::find()
			->where(['shop_code' => $this->currentShopCode()])
			->asArray()->all();
		
		return  \yii\helpers\Json::encode(['code'=>200,'data'=>$list]);
		//$arr = \yii\helpers\Json::decode($jsonStr,true); // true=返回数组，不是对象
		
    }

	
	public function actionSave(){
		$model = new Tblgoods();
		//print_r( \Yii::$app->request->post() );exit;
		
		$model->load(  \Yii::$app->request->post(),'');
		$model->shop_code = $this->currentShopCode();   // 商品归属当前绑定店铺
		if( $model->save() ){
			return \yii\helpers\Json::encode( ['code'=>200,'id'=>$model->id,'err'=>0] );
		}else{
			return \yii\helpers\Json::encode( ['code'=>200,'id'=>$model->id,'err'=>$model->getErrors()] );
		}

	}

	
	
	
	public function actionCheckout(){
		$model = new TblCheckoutRequest();
		//print_r( \Yii::$app->request->post() );exit;
		
		$rawBody = \Yii::$app->request->getRawBody();
        $post = \Yii::$app->request->post();
        $get = \Yii::$app->request->getQueryParams();
		
        // 写入日志 @runtime/logs/app.log  
        \Yii::info([
            'action' => 'action-index',
            'GET参数' => $get,
            'POST参数' => $post,
            '原始body' => $rawBody,
        ], 'request-log');
		
		$res = \yii\helpers\Json::decode($rawBody,true);
		$totalAmount = $res['totalAmount'];
		$goods =  \yii\helpers\Json::encode( $res['items'] );
		
		//$goods =  $res['items'];
		
		$model->load(  ['Items'=>$goods , 'TotalAmount'=>$totalAmount],'');
		$model->shop_code = $this->currentShopCode();   // 结算单归属当前绑定店铺
		if( $model->save() ){
			$ret = \yii\helpers\Json::encode( ['Success'=>true,'SaleId'=>$model->id,'Message'=>'核算成功'] );
		}else{
			$ret = \yii\helpers\Json::encode( ['Success'=>false,'SaleId'=>0,'Message'=>$model->getErrors()['Items'][0]] );
		}
		
		
		//exit();
		return  $ret;
	}


	/** 订单操作人（工号 → 员工） */
	protected function posOperator($operatorNo)
	{
		$no = trim((string)$operatorNo);
		if ($no === '') return null;
		return $this->findCashier($no);
	}


	/**
	 * 从真实明细表生成菜品汇总，修复历史订单 Dishes 只保存首行造成加菜缺失的问题。
	 * 返回值包含“有明细但已全部退完”的订单（空数组）；完全无明细的订单不出现在映射中，
	 * 调用方仍可回落到订单快照，兼容无菜品的快捷收款单。
	 *
	 * @return array<int,array<int,array{name:string,price:float,qty:int}>>
	 */
	private function orderDishesByOrderIds($db, $shopCode, array $orderIds)
	{
		$orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds))));
		if (!$orderIds) return [];

		$ph = [];
		$bind = [':c' => $shopCode];
		foreach ($orderIds as $i => $oid) {
			$ph[] = ':o' . $i;
			$bind[':o' . $i] = $oid;
		}
		$rows = $db->createCommand(
			'SELECT order_id, product_name, price, qty, return_qty
			   FROM tbl_order_items
			  WHERE shop_code = :c AND order_id IN (' . implode(',', $ph) . ')
			  ORDER BY order_id ASC, id ASC',
			$bind)->queryAll();

		$out = [];
		$map = [];
		foreach ($rows as $r) {
			$oid = (int)$r['order_id'];
			if (!isset($out[$oid])) {
				$out[$oid] = [];
				$map[$oid] = [];
			}
			$eff = max(0, (int)$r['qty'] - (int)$r['return_qty']);
			if ($eff <= 0) continue;
			$name = (string)$r['product_name'];
			$price = round((float)$r['price'], 2);
			$key = $name . '|' . number_format($price, 2, '.', '');
			if (!isset($map[$oid][$key])) {
				$map[$oid][$key] = ['name' => $name, 'price' => $price, 'qty' => 0];
			}
			$map[$oid][$key]['qty'] += $eff;
		}
		foreach ($map as $oid => $items) {
			$out[$oid] = array_values($items);
		}
		return $out;
	}


	/** 组装订单查询的 WHERE（状态除外，供列表/计数/导出共用） */
	private function posOrderWhere($data, &$params)
	{
		$where = ['o.shop_code = :c'];
		$params = [':c' => $this->currentShopCode()];

		$keyword = trim((string)($data['keyword'] ?? ''));
		if ($keyword !== '') {
			$where[] = '(o.OrderNo LIKE :kw OR o.TableNo LIKE :kw OR o.MemberName LIKE :kw OR o.Cashier LIKE :kw OR o.Waiter LIKE :kw
				OR EXISTS (SELECT 1 FROM tbl_pickups pk WHERE pk.shop_code = o.shop_code AND pk.order_id = o.Id AND pk.pickup_no LIKE :kw))';
			$params[':kw'] = '%' . $keyword . '%';
		}
		// 日期口径：
		// - order（默认）：按下单日期。Time 有少量历史值只有 "HH:MM"，这类旧单回落到首笔收款日期；
		// - payment：按收款日期，供对账场景显式选择。
		// 收银端筛选框写的是「下单日期」，因此默认必须是 order，不能再用收款日期冒充下单日期。
		$dateFrom = trim((string)($data['dateFrom'] ?? ''));
		$dateTo = trim((string)($data['dateTo'] ?? ''));
		$dateMode = trim((string)($data['dateMode'] ?? 'order'));
		if (!in_array($dateMode, ['order', 'payment'], true)) $dateMode = 'order';
		if ($dateFrom !== '' || $dateTo !== '') {
			if ($dateMode === 'payment') {
				if ($dateFrom !== '') {
					$where[] = "EXISTS (SELECT 1 FROM tbl_order_payment pf WHERE pf.order_id = o.Id AND pf.status = 'success' AND pf.paid_at >= :df)";
					$params[':df'] = $dateFrom . ' 00:00:00';
				}
				if ($dateTo !== '') {
					$where[] = "EXISTS (SELECT 1 FROM tbl_order_payment pt WHERE pt.order_id = o.Id AND pt.status = 'success' AND pt.paid_at < :dt)";
					$params[':dt'] = date('Y-m-d', strtotime($dateTo) + 86400) . ' 00:00:00';
				}
			} else {
				$orderDate = "COALESCE(DATE(o.Time), DATE((SELECT MIN(opf.paid_at) FROM tbl_order_payment opf WHERE opf.order_id = o.Id AND opf.status = 'success')))";
				if ($dateFrom !== '') {
					$where[] = "{$orderDate} >= :dfd";
					$params[':dfd'] = $dateFrom;
				}
				if ($dateTo !== '') {
					$where[] = "{$orderDate} < :dtd";
					$params[':dtd'] = date('Y-m-d', strtotime($dateTo) + 86400);
				}
			}
		}
		$payMethod = trim((string)($data['payMethod'] ?? ''));
		if ($payMethod !== '' && $payMethod !== '不限') {
			$where[] = "(o.PayMethod = :pm OR EXISTS (SELECT 1 FROM tbl_order_payment pp WHERE pp.order_id = o.Id AND pp.method = :pm))";
			$params[':pm'] = $payMethod;
		}
		$cashier = trim((string)($data['cashier'] ?? ''));
		if ($cashier !== '' && $cashier !== '不限') {
			$where[] = 'o.Cashier = :ca';
			$params[':ca'] = $cashier;
		}
		$minAmt = (float)($data['minAmt'] ?? 0);
		$maxAmt = (float)($data['maxAmt'] ?? 0);
		if ($minAmt > 0) { $where[] = 'o.Amount >= :amin'; $params[':amin'] = $minAmt; }
		if ($maxAmt > 0) { $where[] = 'o.Amount <= :amax'; $params[':amax'] = $maxAmt; }
		if (!empty($data['holdOnly'])) $where[] = 'o.HoldFlag = 1';

		return $where;
	}


	/** 订单行 → 前端结构 */
	private function posOrderRow($r)
	{
		$tableNo = (string)$r['TableNo'];
		$pickupNo = (string)($r['PickupNo'] ?? '');
		$subtotal = round((float)$r['Subtotal'], 2);
		$serviceFee = round((float)($r['ServiceFee'] ?? 0), 2);
		$due = round($subtotal + $serviceFee
			- (float)($r['PromoAmount'] ?? 0)
			- (float)($r['MemberDiscount'] ?? 0)
			- (float)($r['CouponDiscount'] ?? 0), 2);
		$paidTotal = round((float)($r['PaidTotal'] ?? 0), 2);
		// 实付/找零口径：优先分笔流水（列表查询带 PaidCount/PaidCash/PaidChange/PaidBalance），
		// 历史单没有分笔记录时回落到订单行上的实收/找零，禁止把历史单伪造成「实交=应收」。
		$paidCount = (int)($r['PaidCount'] ?? 0);
		$received = $paidCount > 0
			? round((float)($r['PaidCash'] ?? 0), 2)
			: round((float)($r['ReceivedAmount'] ?? 0), 2);
		$change = $paidCount > 0
			? round((float)($r['PaidChange'] ?? 0), 2)
			: round((float)($r['ChangeAmount'] ?? 0), 2);
		$balanceUsed = $paidCount > 0
			? round((float)($r['PaidBalance'] ?? 0), 2)
			: round((float)($r['BalanceUsed'] ?? 0), 2);
		// 历史分笔流水可能早于 change_amount 字段：金额为 0 时回落到订单行的旧值。
		if ($change <= 0.001 && (float)($r['ChangeAmount'] ?? 0) > 0.001) {
			$change = round((float)$r['ChangeAmount'], 2);
		}
		if ($received <= 0.001 && (float)($r['ReceivedAmount'] ?? 0) > 0.001) {
			$received = round((float)$r['ReceivedAmount'], 2);
		}
		if ($balanceUsed <= 0.001 && (float)($r['BalanceUsed'] ?? 0) > 0.001) {
			$balanceUsed = round((float)$r['BalanceUsed'], 2);
		}
		$tendered = round((float)($r['TenderedAmount'] ?? 0), 2);
		if ($tendered <= 0.001) $tendered = round($received + $change, 2);
		$netApplied = round($received + $balanceUsed, 2);
		return [
			'id'           => (int)$r['Id'],
			'orderNo'      => (string)$r['OrderNo'],
			'orderMode'    => ($pickupNo !== '' || trim($tableNo) === '' || trim($tableNo) === '0000') ? 'quick' : 'table',
			'pickupNo'     => $pickupNo,
			'tableNo'      => $tableNo,
			'people'       => (int)$r['People'],
			'status'       => (string)$r['Status'],
			'time'         => (string)$r['Time'],
			'payMethod'    => (string)$r['PayMethod'],
			'amount'       => round((float)$r['Amount'], 2),
			'settledAmount'=> $paidTotal > 0.001 ? $paidTotal : $due,
			'dueAmount'    => $due,
			'receivedAmount' => $received,
			'tenderedAmount' => $tendered,
			'paidAmount'   => $tendered,       // 订单口径：顾客实付/交付
			'changeAmount' => $change,
			'balanceUsedAmount' => $balanceUsed,
			'netAppliedAmount'  => $netApplied,
			'actualIncome' => $netApplied,
			'subtotal'     => $subtotal,
			'discount'     => round((float)$r['Discount'], 2),
			// 仅用于单据展示「应收合计 = 菜品 + 服务费 − 各类优惠」；金额计算仍以结账内核为准
			'serviceFee'   => $serviceFee,
			'serviceMode'  => (string)($r['ServiceMode'] ?? ''),
			'serviceRate'  => round((float)($r['ServiceRate'] ?? 0), 2),
			'itemCount'    => (int)$r['ItemCount'],
			'qtyCount'     => (int)$r['QtyCount'],
			'memberName'   => (string)$r['MemberName'],
			'cashier'      => (string)$r['Cashier'],
			'waiter'       => (string)$r['Waiter'],
			'holdFlag'     => (int)$r['HoldFlag'],
			'holdNo'       => (string)$r['HoldNo'],
			'holdReason'   => (string)$r['HoldReason'],
			'holdNote'     => (string)$r['HoldNote'],
			'refundAmount' => round((float)($r['RefundAmount'] ?? 0), 2),
		];
	}


	/**
	 * 订单查询列表（分页 + 筛选 + tab 计数 + 今日汇总 + 收银员下拉）
	 * status：''=全部 / 已结账 / 待结账 / 已退单 / 待审批（退单审批）
	 */
	// ==================== 库存管理（10-03） ====================

	/** 生成单号：JH/PD-YYYYMMDD-NNN（当日递增） */
	private function stockGenNo($db, $shopCode, $prefix, $table)
	{
		$day = date('Ymd');
		$last = (string)$db->createCommand(
			"SELECT order_no FROM {$table} WHERE shop_code = :c AND order_no LIKE :l ORDER BY id DESC LIMIT 1",
			[':c' => $shopCode, ':l' => $prefix . '-' . $day . '-%'])->queryScalar();
		$seq = 1;
		if ($last !== '' && preg_match('/-(\d+)$/', $last, $m)) $seq = (int)$m[1] + 1;
		return sprintf('%s-%s-%03d', $prefix, $day, $seq);
	}


	/** 库存列表：KPI + 分页 + 筛选（仅启用库存的菜品） */
	public function actionStockList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];

		$page = max(1, (int)($data['page'] ?? 1));
		$pageSize = (int)($data['pageSize'] ?? 15);
		if ($pageSize < 1 || $pageSize > 100) $pageSize = 15;
		$filter = (string)($data['filter'] ?? 'all');
		$kw = trim((string)($data['keyword'] ?? ''));
		$category = trim((string)($data['category'] ?? ''));

		$where = ['shop_code = :c', 'use_stock = 1'];
		$params = [':c' => $shopCode];
		if ($filter === 'low') $where[] = 'stock_qty < alert_qty';
		if ($filter === 'normal') $where[] = 'stock_qty >= alert_qty';
		if ($category !== '') { $where[] = 'category = :cat'; $params[':cat'] = $category; }
		if ($kw !== '') {
			$where[] = '(code LIKE :kw OR name LIKE :kw)';
			$params[':kw'] = '%' . $kw . '%';
		}
		$w = ' WHERE ' . implode(' AND ', $where);

		$counts = [
			'all' => (int)$db->createCommand(
				'SELECT COUNT(*) FROM tbl_products WHERE shop_code = :c AND use_stock = 1', [':c' => $shopCode])->queryScalar(),
			'low' => (int)$db->createCommand(
				'SELECT COUNT(*) FROM tbl_products WHERE shop_code = :c AND use_stock = 1 AND stock_qty < alert_qty',
				[':c' => $shopCode])->queryScalar(),
		];
		$counts['normal'] = $counts['all'] - $counts['low'];
		$noUse = (int)$db->createCommand(
			'SELECT COUNT(*) FROM tbl_products WHERE shop_code = :c AND use_stock = 0', [':c' => $shopCode])->queryScalar();

		$total = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_products' . $w, $params)->queryScalar();
		$rows = $db->createCommand(
			'SELECT id, code, name, spec, unit, category, tag, stock_qty, alert_qty, avg_cost
			   FROM tbl_products' . $w . '
			 ORDER BY (stock_qty < alert_qty) DESC, id ASC
			 LIMIT ' . (($page - 1) * $pageSize) . ', ' . $pageSize, $params)->queryAll();
		$list = [];
		foreach ($rows as $r) {
			$qty = (float)$r['stock_qty'];
			$list[] = [
				'id'          => (int)$r['id'],
				'code'        => (string)$r['code'],
				'name'        => (string)$r['name'],
				'spec'        => (string)$r['spec'],
				'unit'        => (string)$r['unit'],
				'category'    => (string)$r['category'],
				'tag'         => (string)$r['tag'],
				'stockQty'    => round($qty, 2),
				'low'         => $qty < (float)$r['alert_qty'],
				'alertQty'    => round((float)$r['alert_qty'], 2),
				'avgCost'     => round((float)$r['avg_cost'], 2),
				'stockAmount' => round($qty * (float)$r['avg_cost'], 2),
			];
		}

		$totalAmount = (float)$db->createCommand(
			'SELECT COALESCE(SUM(stock_qty * avg_cost), 0) FROM tbl_products WHERE shop_code = :c AND use_stock = 1',
			[':c' => $shopCode])->queryScalar();
		$tp = $db->createCommand(
			"SELECT COUNT(*) AS c, COALESCE(SUM(total_amount), 0) AS amt FROM tbl_stock_purchases
			  WHERE shop_code = :c AND status = '已入库' AND stocked_at >= :t",
			[':c' => $shopCode, ':t' => date('Y-m-d 00:00:00')])->queryOne();

		return $this->bossOk([
			'list' => $list, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize,
			'pages' => (int)ceil($total / max(1, $pageSize)),
			'categories' => $db->createCommand(
				'SELECT DISTINCT category FROM tbl_products WHERE shop_code = :c AND use_stock = 1 AND category <> \'\' ORDER BY category ASC',
				[':c' => $shopCode])->queryColumn(),
			'kpi' => [
				'totalAmount'         => round($totalAmount, 2),
				'useCount'            => $counts['all'],
				'noUseCount'          => $noUse,
				'lowCount'            => $counts['low'],
				'todayPurchaseCount'  => (int)$tp['c'],
				'todayPurchaseAmount' => round((float)$tp['amt'], 2),
			],
			'counts' => $counts,
		]);
	}


	/** 进货页可选商品（含未启用库存的，前端置灰引导去开启） */
	public function actionStockProducts()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();

		$rows = $db->createCommand(
			'SELECT p.id, p.code, p.name, p.spec, p.unit, p.category, p.use_stock, p.stock_qty, p.avg_cost,
			        (SELECT pi.price FROM tbl_stock_purchase_items pi
			          JOIN tbl_stock_purchases sp ON sp.id = pi.purchase_id
			         WHERE pi.product_id = p.id AND sp.status = \'已入库\'
			         ORDER BY sp.id DESC LIMIT 1) AS last_price
			   FROM tbl_products p
			  WHERE p.shop_code = :c
			  ORDER BY p.use_stock DESC, p.id ASC
			  LIMIT 500', [':c' => $shopCode])->queryAll();

		$list = [];
		foreach ($rows as $r) {
			$qty = (float)$r['stock_qty'];
			$list[] = [
				'id'        => (int)$r['id'],
				'code'      => (string)$r['code'],
				'name'      => (string)$r['name'],
				'spec'      => (string)$r['spec'],
				'unit'      => (string)$r['unit'],
				'category'  => (string)$r['category'],
				'useStock'  => (int)$r['use_stock'] === 1,
				'stockQty'  => round($qty, 2),
				'avgCost'   => round((float)$r['avg_cost'], 2),
				'lastPrice' => $r['last_price'] === null ? round((float)$r['avg_cost'], 2) : round((float)$r['last_price'], 2),
			];
		}
		return $this->bossOk(['list' => $list]);
	}


	/**
	 * 保存进货单（草稿 / 确认入库）。
	 * 入参：{ id(编辑草稿), draft(bool), supplierId, purchaseDate, items:[{productId,qty,price}], operatorNo }
	 */
	public function actionStockPurchaseSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];

		$id = (int)($data['id'] ?? 0);
		$draft = !empty($data['draft']);
		$op = $this->posOperator($data['operatorNo'] ?? '');
		if (!$op) return $this->bossFail('请先登录');

		$items = [];
		foreach ((array)($data['items'] ?? []) as $it) {
			$pid = (int)($it['productId'] ?? 0);
			$qty = round((float)($it['qty'] ?? 0), 2);
			$price = round((float)($it['price'] ?? 0), 2);
			if ($pid <= 0 || $qty <= 0) continue;
			$items[] = ['productId' => $pid, 'qty' => $qty, 'price' => max(0, $price)];
		}
		if (!$draft && count($items) === 0) return $this->bossFail('请先添加进货商品');

		$supplierId = (int)($data['supplierId'] ?? 0);
		$supplier = null;
		if ($supplierId > 0) {
			$supplier = $db->createCommand('SELECT * FROM tbl_stock_suppliers WHERE id = :i AND shop_code = :c',
				[':i' => $supplierId, ':c' => $shopCode])->queryOne();
		}
		if (!$draft && !$supplier) return $this->bossFail('请选择供应商');

		$purchaseDate = trim((string)($data['purchaseDate'] ?? ''));
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $purchaseDate)) $purchaseDate = date('Y-m-d');
		$now = date('Y-m-d H:i:s');

		$txn = $db->beginTransaction();
		try {
			if ($id > 0) {
				$pur = $db->createCommand(
					"SELECT * FROM tbl_stock_purchases WHERE id = :i AND shop_code = :c AND status = '草稿'",
					[':i' => $id, ':c' => $shopCode])->queryOne();
				if (!$pur) { $txn->rollBack(); return $this->bossFail('进货草稿不存在或已入库'); }
				$db->createCommand()->update('tbl_stock_purchases', [
					'supplier_id' => $supplierId,
					'supplier_name' => $supplier ? (string)$supplier['name'] : '',
					'purchase_date' => $purchaseDate,
					'operator_no' => (string)$op->employee_no,
					'operator_name' => (string)$op->name,
				], ['id' => $id])->execute();
				$orderNo = (string)$pur['order_no'];
			} else {
				$orderNo = $this->stockGenNo($db, $shopCode, 'JH', 'tbl_stock_purchases');
				$db->createCommand()->insert('tbl_stock_purchases', [
					'shop_code' => $shopCode, 'order_no' => $orderNo,
					'supplier_id' => $supplierId,
					'supplier_name' => $supplier ? (string)$supplier['name'] : '',
					'purchase_date' => $purchaseDate,
					'status' => '草稿',
					'operator_no' => (string)$op->employee_no,
					'operator_name' => (string)$op->name,
					'created_at' => $now,
				])->execute();
				$id = (int)$db->getLastInsertID();
			}

			$db->createCommand()->delete('tbl_stock_purchase_items',
				['purchase_id' => $id])->execute();
			$totalQty = 0;
			$totalAmt = 0;
			foreach ($items as $it) {
				$p = $db->createCommand('SELECT name, unit FROM tbl_products WHERE id = :i AND shop_code = :c',
					[':i' => $it['productId'], ':c' => $shopCode])->queryOne();
				if (!$p) continue;
				$sub = round($it['qty'] * $it['price'], 2);
				$db->createCommand()->insert('tbl_stock_purchase_items', [
					'purchase_id' => $id, 'shop_code' => $shopCode,
					'product_id' => $it['productId'], 'product_name' => (string)$p['name'],
					'unit' => (string)$p['unit'], 'qty' => $it['qty'], 'price' => $it['price'],
					'subtotal' => $sub,
				])->execute();
				$totalQty += $it['qty'];
				$totalAmt += $sub;
			}
			$db->createCommand()->update('tbl_stock_purchases', [
				'total_qty' => round($totalQty, 2), 'total_amount' => round($totalAmt, 2),
			], ['id' => $id])->execute();

			$msg = '进货草稿已保存';
			if (!$draft) {
				$this->stockPurchaseExec($db, $shopCode, $id, $orderNo, (string)$op->name);
				$msg = '已确认入库，库存已更新';
			}
			$txn->commit();
		} catch (\Exception $e) {
			$txn->rollBack();
			return $this->bossFail('保存失败：' . $e->getMessage());
		}

		$this->writeOpLog((string)$op->employee_no, $draft ? '保存进货草稿' : '进货入库', $orderNo,
			'供应商 ' . ($supplier ? (string)$supplier['name'] : '未选') . '，' . count($items) . ' 种商品，合计 ¥' . number_format($totalAmt, 2),
			'', '收银端', (string)$op->name);
		return $this->bossOk(['id' => $id, 'orderNo' => $orderNo, 'draft' => $draft], $msg);
	}


	/** 草稿确认入库（事务内：加库存 + 加权进价 + 流水） */
	public function actionStockPurchaseStockin()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id = (int)($data['id'] ?? 0);
		$op = $this->posOperator($data['operatorNo'] ?? '');
		if (!$op) return $this->bossFail('请先登录');

		$pur = $db->createCommand(
			"SELECT * FROM tbl_stock_purchases WHERE id = :i AND shop_code = :c AND status = '草稿'",
			[':i' => $id, ':c' => $shopCode])->queryOne();
		if (!$pur) return $this->bossFail('进货草稿不存在或已入库');
		if ((int)$pur['supplier_id'] <= 0) return $this->bossFail('请先选择供应商');

		$items = $db->createCommand('SELECT * FROM tbl_stock_purchase_items WHERE purchase_id = :p',
			[':p' => $id])->queryAll();
		if (count($items) === 0) return $this->bossFail('草稿中没有商品明细');

		$txn = $db->beginTransaction();
		try {
			$this->stockPurchaseExec($db, $shopCode, $id, (string)$pur['order_no'], (string)$op->name);
			$txn->commit();
		} catch (\Exception $e) {
			$txn->rollBack();
			return $this->bossFail('入库失败：' . $e->getMessage());
		}
		$this->writeOpLog((string)$op->employee_no, '进货入库', (string)$pur['order_no'],
			'供应商 ' . (string)$pur['supplier_name'] . '，合计 ¥' . number_format((float)$pur['total_amount'], 2),
			'', '收银端', (string)$op->name);
		return $this->bossOk(['id' => $id, 'orderNo' => (string)$pur['order_no']], '已确认入库，库存已更新');
	}


	/**
	 * 库存变动 → 同步估清状态（须在事务内调用）
	 * 规则：启用库存的菜品，库存 ≤0 → 自动估清（soldout_auto=1，可被补货自动解除）；
	 *       库存 >0 且此前是「自动估清」→ 自动恢复在售；人工沽清(soldout_auto=0)不自动恢复。
	 */
	private function stockSyncSoldout($db, $shopCode, $productId, $qty)
	{
		$p = $db->createCommand(
			'SELECT use_stock, soldout, soldout_auto FROM tbl_products WHERE id = :i AND shop_code = :c',
			[':i' => (int)$productId, ':c' => $shopCode])->queryOne();
		if (!$p || (int)$p['use_stock'] !== 1) return;
		if ((float)$qty <= 0) {
			if ((int)$p['soldout'] !== 1) {
				$db->createCommand()->update('tbl_products',
					['soldout' => 1, 'soldout_at' => date('Y-m-d H:i:s'), 'soldout_auto' => 1],
					['id' => (int)$productId])->execute();
			}
		} elseif ((int)$p['soldout'] === 1 && (int)$p['soldout_auto'] === 1) {
			$db->createCommand()->update('tbl_products',
				['soldout' => 0, 'soldout_at' => null, 'soldout_auto' => 0],
				['id' => (int)$productId])->execute();
		}
	}


	/**
	 * 售卖出库：按订单明细扣减启用库存的菜品（须在事务内调用）
	 * 只扣 use_stock=1 的菜品；扣到 ≤0 自动估清；每笔写库存流水（type=售卖出库）。
	 * @param array $items [['product_id'=>int,'qty'=>float,'price'=>float], ...]
	 * @return array 库存告警 [['productId','name','left','state'=>'soldout'|'low'], ...]
	 */
	private function stockSaleOutCore($db, $shopCode, $items, $refNo, $opName)
	{
		$merged = [];
		foreach ($items as $it) {
			$pid = (int)($it['product_id'] ?? 0);
			$qty = (float)($it['qty'] ?? 0);
			$skuId = (int)($it['sku_id'] ?? 0);
			if ($pid <= 0 || $qty <= 0) continue;
			$key = $pid . '#' . $skuId;
			if (!isset($merged[$key])) {
				$merged[$key] = ['product_id' => $pid, 'sku_id' => $skuId, 'qty' => 0, 'price' => 0];
			}
			$merged[$key]['qty'] += $qty;
			if (empty($merged[$key]['price'])) $merged[$key]['price'] = (float)($it['price'] ?? 0);
		}
		$alerts = [];
		// SKU 级优先：SKU 启用了库存管控就扣 SKU，这部分数量不再重复扣菜品级库存；
		// 未启用 SKU 库存的行照旧走菜品级。
		$leftover = [];
		foreach ($merged as $m) {
			$pid = $m['product_id'];
			$done = false;
			if ($m['sku_id'] > 0) {
				$res = $this->skuStockCore($db, $shopCode, $m, '售卖出库', -1, $refNo, $opName);
				if ($res !== null) {
					$alerts = array_merge($alerts, $res);
					$done = true;
				}
			}
			if ($done) continue;
			if (!isset($leftover[$pid])) $leftover[$pid] = ['qty' => 0, 'price' => 0];
			$leftover[$pid]['qty'] += $m['qty'];
			if (empty($leftover[$pid]['price'])) $leftover[$pid]['price'] = $m['price'];
		}
		foreach ($leftover as $pid => $m) {
			// 这里只取元数据（名称、预警值、是否估清）；库存值本身不参与计算，
			// 真正的扣减交给下面的条件更新语句。
			$p = $db->createCommand(
				'SELECT id, name, stock_qty, alert_qty, use_stock, soldout FROM tbl_products
				  WHERE id = :i AND shop_code = :c',
				[':i' => $pid, ':c' => $shopCode])->queryOne();
			if (!$p || (int)$p['use_stock'] !== 1) continue;
			$qty = (float)$m['qty'];
			$now = date('Y-m-d H:i:s');
			$hard = $this->stockHardBlockOn($shopCode);

			// 扣减必须是一次原子运算，不能「读出来减完再写回」：
			// 两笔并发订单会读到同一个余量，后写入的那笔覆盖前一笔的结果，
			// 库存凭空少扣一份，最终账实不符。
			$params = [':q' => $qty, ':t' => $now, ':i' => $pid, ':c' => $shopCode];
			$guard = '';
			if ($hard) {
				// 开了库存硬拦截：余量不足时影响 0 行，直接让整单回滚，不允许超卖
				$guard = ' AND stock_qty >= :q2';
				$params[':q2'] = $qty;
			}
			$affected = $db->createCommand(
				'UPDATE tbl_products
				    SET stock_qty = stock_qty - :q, updated_at = :t
				  WHERE id = :i AND shop_code = :c AND use_stock = 1' . $guard,
				$params)->execute();
			if ($affected <= 0) {
				// 走到这里只有两种可能：菜品已被删除/停用库存，或硬拦截下余量不足
				if ($hard) {
					$leftNow = (float)$db->createCommand(
						'SELECT stock_qty FROM tbl_products WHERE id = :i', [':i' => $pid])->queryScalar();
					$leftTxt = ($leftNow == floor($leftNow)) ? (string)(int)$leftNow
						: rtrim(rtrim(number_format($leftNow, 2, '.', ''), '0'), '.');
					throw new \yii\db\Exception('「' . (string)$p['name'] . '」库存不足：仅剩 '
						. $leftTxt . '，本次需 ' . rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.')
						. '，请调整数量');
				}
				continue;
			}

			// 同一事务内的 UPDATE 持有该行的排他锁直到提交，其它事务此刻改不动这行，
			// 所以紧接着重读得到的一定是本次扣减后的真实值。
			$cur = $db->createCommand(
				'SELECT name, stock_qty, alert_qty, soldout FROM tbl_products WHERE id = :i',
				[':i' => $pid])->queryOne();
			$after = (float)$cur['stock_qty'];
			// before 由 after 反推，保证库存流水的 before/after 首尾相接、与最终库存一致
			$before = round($after + $qty, 2);

			if ($after <= 0 && (int)$cur['soldout'] !== 1) {
				$db->createCommand()->update('tbl_products',
					['soldout' => 1, 'soldout_at' => $now, 'soldout_auto' => 1],
					['id' => $pid, 'shop_code' => $shopCode])->execute();
			}

			$db->createCommand()->insert('tbl_stock_flows', [
				'shop_code' => $shopCode, 'product_id' => $pid,
				'product_name' => (string)$cur['name'], 'type' => '售卖出库',
				'change_qty' => -$qty, 'before_qty' => $before, 'after_qty' => $after,
				'price' => round($m['price'], 2), 'ref_no' => $refNo, 'operator_name' => $opName,
			])->execute();

			if ($after <= 0) {
				$alerts[] = ['productId' => $pid, 'name' => (string)$cur['name'],
					'left' => max(0, $after), 'oversold' => $after < 0, 'state' => 'soldout'];
			} elseif ($after < (float)$cur['alert_qty']) {
				$alerts[] = ['productId' => $pid, 'name' => (string)$cur['name'],
					'left' => $after, 'oversold' => false, 'state' => 'low'];
			}
		}
		return $alerts;
	}


	/**
	 * SKU 级库存变动（须在事务内调用）：扣减或回补 tbl_product_sku.stock_qty，并写库存流水。
	 *
	 * 该 SKU 未启用库存管控（use_stock=0）时返回 null —— 由调用方回落到菜品级库存处理，
	 * 这样「SKU 管库存」与「菜品管库存」两种配置都能正确扣减，且不会重复扣。
	 *
	 * @param array  $m    ['product_id'=>int,'sku_id'=>int,'qty'=>float,'price'=>float]
	 * @param string $type 售卖出库 / 退单回补
	 * @param int    $sign -1 扣减 / +1 回补
	 * @return array|null 告警数组（仅扣减产生，回补返回空数组）；null=未启用 SKU 库存
	 */
	private function skuStockCore($db, $shopCode, $m, $type, $sign, $refNo, $opName)
	{
		$s = $db->createCommand(
			'SELECT s.id, s.product_id, s.sku_name, s.stock_qty, s.use_stock, p.name AS product_name
			   FROM tbl_product_sku s
			   JOIN tbl_products p ON p.id = s.product_id
			  WHERE s.id = :i AND s.shop_code = :c FOR UPDATE',
			[':i' => (int)$m['sku_id'], ':c' => $shopCode])->queryOne();
		if (!$s || (int)$s['use_stock'] !== 1) return null;

		$qty = (float)$m['qty'];
		$before = (float)$s['stock_qty'];

		if ($sign < 0) {
			// 扣减：用「带余量条件」的原子更新兜住并发。
			// 前置校验在事务外读库存，两单可能同时读到同一余量并各自通过；
			// 只靠「先读后写」最终会把库存扣成负数。条件更新影响 0 行即余量不足，
			// 抛异常让整单回滚 —— 售卖出库宁可下单失败，也不能超卖。
			$affected = $db->createCommand(
				'UPDATE tbl_product_sku
				    SET stock_qty = stock_qty - :q, updated_at = :t
				  WHERE id = :i AND shop_code = :c AND use_stock = 1 AND stock_qty >= :q2',
				[':q' => $qty, ':t' => date('Y-m-d H:i:s'), ':i' => (int)$s['id'],
				 ':c' => $shopCode, ':q2' => $qty])->execute();
			if ($affected <= 0) {
				throw new \yii\db\Exception('「' . (string)$s['product_name']
					. ($s['sku_name'] !== '' ? '（' . $s['sku_name'] . '）' : '')
					. '」该规格库存不足，仅剩 ' . $before . '，请调整数量');
			}
			$after = round($before - $qty, 2);
		} else {
			// 回补：加回去不设上限
			$after = round($before + $sign * $qty, 2);
			$db->createCommand()->update('tbl_product_sku',
				['stock_qty' => $after, 'updated_at' => date('Y-m-d H:i:s')],
				['id' => (int)$s['id']])->execute();
		}
		$db->createCommand()->insert('tbl_stock_flows', [
			'shop_code' => $shopCode,
			'product_id' => (int)$s['product_id'],
			'product_name' => (string)$s['product_name']
				. ($s['sku_name'] !== '' ? '（' . $s['sku_name'] . '）' : ''),
			'sku_id' => (int)$s['id'],
			'type' => $type,
			'change_qty' => $sign * $qty,
			'before_qty' => $before,
			'after_qty' => $after,
			'price' => round((float)$m['price'], 2),
			'ref_no' => $refNo,
			'operator_name' => $opName,
		])->execute();

		if ($sign > 0) return [];    // 回补不产生告警
		$alerts = [];
		if ($after <= 0) {
			$alerts[] = ['productId' => (int)$s['product_id'], 'skuId' => (int)$s['id'],
				'name' => (string)$s['product_name'] . '（' . $s['sku_name'] . '）',
				'left' => max(0, $after), 'oversold' => $after < 0, 'state' => 'soldout'];
		}
		return $alerts;
	}


	/**
	 * 退单回补：把订单明细退回库存（须在事务内调用）；回补后 >0 自动解除自动估清。
	 * SKU 级扣过的回补到 SKU，其余回补到菜品。
	 * @param array $items [['product_id'=>int,'sku_id'=>int,'qty'=>float,'price'=>float], ...]
	 */
	private function stockReturnBackCore($db, $shopCode, $items, $refNo, $opName)
	{
		$merged = [];
		foreach ($items as $it) {
			$pid = (int)($it['product_id'] ?? 0);
			$qty = (float)($it['qty'] ?? 0);
			$skuId = (int)($it['sku_id'] ?? 0);
			if ($pid <= 0 || $qty <= 0) continue;
			$key = $pid . '#' . $skuId;
			if (!isset($merged[$key])) {
				$merged[$key] = ['product_id' => $pid, 'sku_id' => $skuId, 'qty' => 0, 'price' => 0];
			}
			$merged[$key]['qty'] += $qty;
		}
		$leftover = [];
		foreach ($merged as $m) {
			$pid = $m['product_id'];
			$done = false;
			if ($m['sku_id'] > 0) {
				$done = $this->skuStockCore($db, $shopCode, $m, '退单回补', 1, $refNo, $opName) !== null;
			}
			if ($done) continue;
			$leftover[$pid] = ($leftover[$pid] ?? 0) + $m['qty'];
		}
		foreach ($leftover as $pid => $qty) {
			$p = $db->createCommand(
				'SELECT id, name, stock_qty, use_stock, soldout, soldout_auto FROM tbl_products
				  WHERE id = :i AND shop_code = :c FOR UPDATE',
				[':i' => $pid, ':c' => $shopCode])->queryOne();
			if (!$p || (int)$p['use_stock'] !== 1) continue;
			$before = (float)$p['stock_qty'];
			$after = round($before + $qty, 2);
			$attrs = ['stock_qty' => $after, 'updated_at' => date('Y-m-d H:i:s')];
			if ($after > 0 && (int)$p['soldout'] === 1 && (int)$p['soldout_auto'] === 1) {
				$attrs['soldout'] = 0;
				$attrs['soldout_at'] = null;
				$attrs['soldout_auto'] = 0;
			}
			$db->createCommand()->update('tbl_products', $attrs, ['id' => $pid])->execute();
			$db->createCommand()->insert('tbl_stock_flows', [
				'shop_code' => $shopCode, 'product_id' => $pid,
				'product_name' => (string)$p['name'], 'type' => '退单回补',
				'change_qty' => $qty, 'before_qty' => $before, 'after_qty' => $after,
				'price' => 0, 'ref_no' => $refNo, 'operator_name' => $opName,
			])->execute();
		}
	}


	/** 进货入库核心：加库存 + 加权平均进价重算 + 库存流水（须在事务内调用） */
	private function stockPurchaseExec($db, $shopCode, $purchaseId, $orderNo, $opName)
	{
		$items = $db->createCommand('SELECT * FROM tbl_stock_purchase_items WHERE purchase_id = :p',
			[':p' => $purchaseId])->queryAll();
		foreach ($items as $it) {
			$p = $db->createCommand(
				'SELECT id, name, stock_qty, avg_cost, use_stock, soldout, soldout_auto FROM tbl_products WHERE id = :i AND shop_code = :c FOR UPDATE',
				[':i' => (int)$it['product_id'], ':c' => $shopCode])->queryOne();
			if (!$p || (int)$p['use_stock'] !== 1) continue;
			$before = (float)$p['stock_qty'];
			$qty = (float)$it['qty'];
			$price = (float)$it['price'];
			$after = $before + $qty;
			$newCost = $after > 0 ? (($before * (float)$p['avg_cost']) + ($qty * $price)) / $after : $price;
			$attrs = [
				'stock_qty' => round($after, 2), 'avg_cost' => round($newCost, 2),
				'updated_at' => date('Y-m-d H:i:s'),
			];
			// 补货到货 → 自动解除「库存耗尽自动估清」（人工沽清保持不动）
			if ($after > 0 && (int)$p['soldout'] === 1 && (int)$p['soldout_auto'] === 1) {
				$attrs['soldout'] = 0;
				$attrs['soldout_at'] = null;
				$attrs['soldout_auto'] = 0;
			}
			$db->createCommand()->update('tbl_products', $attrs, ['id' => (int)$p['id']])->execute();
			$db->createCommand()->insert('tbl_stock_flows', [
				'shop_code' => $shopCode, 'product_id' => (int)$p['id'],
				'product_name' => (string)$p['name'], 'type' => '进货',
				'change_qty' => $qty, 'before_qty' => $before, 'after_qty' => round($after, 2),
				'price' => $price, 'ref_no' => $orderNo, 'operator_name' => $opName,
			])->execute();
		}
		$db->createCommand()->update('tbl_stock_purchases',
			['status' => '已入库', 'stocked_at' => date('Y-m-d H:i:s')],
			['id' => $purchaseId])->execute();
	}


	/** 进货记录（分页） */
	public function actionStockPurchaseList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];

		$page = max(1, (int)($data['page'] ?? 1));
		$pageSize = (int)($data['pageSize'] ?? 15);
		if ($pageSize < 1 || $pageSize > 100) $pageSize = 15;
		$kw = trim((string)($data['keyword'] ?? ''));

		$where = ['shop_code = :c'];
		$params = [':c' => $shopCode];
		if ($kw !== '') {
			$where[] = '(order_no LIKE :kw OR supplier_name LIKE :kw)';
			$params[':kw'] = '%' . $kw . '%';
		}
		$w = ' WHERE ' . implode(' AND ', $where);

		$total = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_stock_purchases' . $w, $params)->queryScalar();
		$rows = $db->createCommand(
			'SELECT * FROM tbl_stock_purchases' . $w . '
			 ORDER BY id DESC LIMIT ' . (($page - 1) * $pageSize) . ', ' . $pageSize, $params)->queryAll();

		$list = [];
		foreach ($rows as $r) {
			$names = $db->createCommand(
				'SELECT product_name, qty, unit FROM tbl_stock_purchase_items WHERE purchase_id = :p ORDER BY id ASC LIMIT 3',
				[':p' => (int)$r['id']])->queryAll();
			$itemCount = (int)$db->createCommand(
				'SELECT COUNT(*) FROM tbl_stock_purchase_items WHERE purchase_id = :p',
				[':p' => (int)$r['id']])->queryScalar();
			$desc = [];
			foreach ($names as $n) {
				$q = rtrim(rtrim(number_format((float)$n['qty'], 2), '0'), '.');
				$desc[] = (string)$n['product_name'] . '×' . $q . (string)$n['unit'];
			}
			$list[] = [
				'id'           => (int)$r['id'],
				'orderNo'      => (string)$r['order_no'],
				'supplierName' => (string)$r['supplier_name'],
				'purchaseDate' => (string)$r['purchase_date'],
				'totalQty'     => round((float)$r['total_qty'], 2),
				'totalAmount'  => round((float)$r['total_amount'], 2),
				'status'       => (string)$r['status'],
				'operatorName' => (string)$r['operator_name'],
				'createdAt'    => (string)$r['created_at'],
				'itemCount'    => $itemCount,
				'itemDesc'     => implode('、', $desc) . ($itemCount > 3 ? ' 等' : ''),
			];
		}
		return $this->bossOk([
			'list' => $list, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize,
			'pages' => (int)ceil($total / max(1, $pageSize)),
		]);
	}


	/** 进货单详情（草稿回填 / 记录查看） */
	public function actionStockPurchaseDetail()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id = (int)($data['id'] ?? 0);
		$pur = $db->createCommand('SELECT * FROM tbl_stock_purchases WHERE id = :i AND shop_code = :c',
			[':i' => $id, ':c' => $this->currentShopCode()])->queryOne();
		if (!$pur) return $this->bossFail('进货单不存在');
		$items = [];
		foreach ($db->createCommand('SELECT * FROM tbl_stock_purchase_items WHERE purchase_id = :p ORDER BY id ASC',
			[':p' => $id])->queryAll() as $it) {
			$items[] = [
				'productId'   => (int)$it['product_id'],
				'productName' => (string)$it['product_name'],
				'unit'        => (string)$it['unit'],
				'qty'         => round((float)$it['qty'], 2),
				'price'       => round((float)$it['price'], 2),
				'subtotal'    => round((float)$it['subtotal'], 2),
			];
		}
		return $this->bossOk([
			'id' => (int)$pur['id'], 'orderNo' => (string)$pur['order_no'],
			'supplierId' => (int)$pur['supplier_id'], 'supplierName' => (string)$pur['supplier_name'],
			'purchaseDate' => (string)$pur['purchase_date'], 'status' => (string)$pur['status'],
			'totalQty' => round((float)$pur['total_qty'], 2),
			'totalAmount' => round((float)$pur['total_amount'], 2),
			'operatorName' => (string)$pur['operator_name'],
			'items' => $items,
		]);
	}


	/** 库存退货（按商品扣减） */
	public function actionStockReturn()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$productId = (int)($data['productId'] ?? 0);
		$qty = round((float)($data['qty'] ?? 0), 2);
		$reason = trim((string)($data['reason'] ?? ''));
		$op = $this->posOperator($data['operatorNo'] ?? '');
		if (!$op) return $this->bossFail('请先登录');
		if ($productId <= 0 || $qty <= 0) return $this->bossFail('请填写正确的退货数量');

		$p = $db->createCommand('SELECT * FROM tbl_products WHERE id = :i AND shop_code = :c AND use_stock = 1',
			[':i' => $productId, ':c' => $shopCode])->queryOne();
		if (!$p) return $this->bossFail('该菜品未启用库存');
		if ($qty > (float)$p['stock_qty']) return $this->bossFail('退货数量不能大于当前库存');

		$before = (float)$p['stock_qty'];
		$after = round($before - $qty, 2);
		$txn = $db->beginTransaction();
		try {
			$db->createCommand()->update('tbl_products',
				['stock_qty' => $after, 'updated_at' => date('Y-m-d H:i:s')],
				['id' => $productId])->execute();
			// 退货出库后库存可能归零 → 同步估清（补货入库会自动恢复，人工沽清不受影响）
			$this->stockSyncSoldout($db, $shopCode, $productId, $after);
			$db->createCommand()->insert('tbl_stock_flows', [
				'shop_code' => $shopCode, 'product_id' => $productId,
				'product_name' => (string)$p['name'], 'type' => '退货',
				'change_qty' => -$qty, 'before_qty' => $before, 'after_qty' => $after,
				'price' => (float)$p['avg_cost'], 'ref_no' => $reason !== '' ? $reason : '库存退货',
				'operator_name' => (string)$op->name,
			])->execute();
			$txn->commit();
		} catch (\Exception $e) {
			$txn->rollBack();
			return $this->bossFail('退货失败：' . $e->getMessage());
		}
		$this->writeOpLog((string)$op->employee_no, '库存退货', (string)$p['name'],
			'退货 ' . $qty . (string)$p['unit'] . '，原因：' . ($reason !== '' ? $reason : '未填写'),
			'', '收银端', (string)$op->name);
		return $this->bossOk(['stockQty' => $after], '已退货 ' . $qty . (string)$p['unit'] . '，库存已更新');
	}


	/** 创建 / 恢复盘点单 */
	public function actionStockCountCreate()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$scope = (string)($data['scope'] ?? '全部');
		if (!in_array($scope, ['全部', '分类'], true)) $scope = '全部';
		$category = trim((string)($data['category'] ?? ''));
		if ($scope === '分类' && $category === '') return $this->bossFail('请选择盘点分类');

		// 已有进行中/暂存的单 → 恢复
		$active = $db->createCommand(
			"SELECT * FROM tbl_stock_counts WHERE shop_code = :c AND status IN ('进行中','暂存') ORDER BY id DESC LIMIT 1",
			[':c' => $shopCode])->queryOne();
		$resumeOnly = !empty($data['resumeOnly']);
		if (!$active && $resumeOnly) {
			return $this->bossOk(['resumed' => false, 'none' => true]);
		}
		if ($active) {
			return $this->bossOk(['resumed' => true] + $this->stockCountPayload($db, $active),
				'已恢复进行中的盘点单 ' . (string)$active['order_no']);
		}

		$op = $this->posOperator($data['operatorNo'] ?? '');
		$orderNo = $this->stockGenNo($db, $shopCode, 'PD', 'tbl_stock_counts');
		$db->createCommand()->insert('tbl_stock_counts', [
			'shop_code' => $shopCode, 'order_no' => $orderNo,
			'scope' => $scope, 'category' => $scope === '分类' ? $category : '',
			'status' => '进行中',
			'operator_no' => $op ? (string)$op->employee_no : '',
			'operator_name' => $op ? (string)$op->name : '',
			'started_at' => date('Y-m-d H:i:s'),
		])->execute();
		$id = (int)$db->getLastInsertID();

		$w = 'shop_code = :c AND use_stock = 1';
		$params = [':c' => $shopCode];
		if ($scope === '分类') {
			$w .= ' AND category = :cat';
			$params[':cat'] = $category;
		}
		foreach ($db->createCommand('SELECT * FROM tbl_products WHERE ' . $w . ' ORDER BY id ASC', $params)->queryAll() as $p) {
			$db->createCommand()->insert('tbl_stock_count_items', [
				'count_id' => $id, 'shop_code' => $shopCode,
				'product_id' => (int)$p['id'], 'product_name' => (string)$p['name'],
				'unit' => (string)$p['unit'], 'book_qty' => (float)$p['stock_qty'],
				'actual_qty' => null, 'diff' => 0, 'diff_amount' => 0,
			])->execute();
		}

		$row = $db->createCommand('SELECT * FROM tbl_stock_counts WHERE id = :i', [':i' => $id])->queryOne();
		return $this->bossOk(['resumed' => false] + $this->stockCountPayload($db, $row), '盘点单已创建');
	}


	/** 盘点单 + 明细 */
	private function stockCountPayload($db, $c)
	{
		$items = [];
		$done = 0;
		foreach ($db->createCommand(
			'SELECT i.*, p.avg_cost, p.code AS p_code FROM tbl_stock_count_items i
			  LEFT JOIN tbl_products p ON p.id = i.product_id
			 WHERE i.count_id = :i ORDER BY i.id ASC',
			[':i' => (int)$c['id']])->queryAll() as $it) {
			$actual = $it['actual_qty'] === null ? null : round((float)$it['actual_qty'], 2);
			if ($actual !== null) $done++;
			$items[] = [
				'productId'   => (int)$it['product_id'],
				'productCode' => (string)($it['p_code'] ?? ''),
				'productName' => (string)$it['product_name'],
				'unit'        => (string)$it['unit'],
				'bookQty'     => round((float)$it['book_qty'], 2),
				'actualQty'   => $actual,
				'diff'        => round((float)$it['diff'], 2),
				'diffAmount'  => round((float)$it['diff_amount'], 2),
				'avgCost'     => round((float)$it['avg_cost'], 2),
			];
		}
		return [
			'id' => (int)$c['id'], 'orderNo' => (string)$c['order_no'],
			'scope' => (string)$c['scope'], 'category' => (string)$c['category'],
			'status' => (string)$c['status'],
			'operatorName' => (string)$c['operator_name'],
			'startedAt' => (string)$c['started_at'],
			'submittedAt' => $c['submitted_at'] !== null ? (string)$c['submitted_at'] : '',
			'totalPlant' => round((float)$c['total_plant'], 2),
			'totalLoss' => round((float)$c['total_loss'], 2),
			'lossAmount' => round((float)$c['loss_amount'], 2),
			'doneCount' => $done, 'itemCount' => count($items),
			'items' => $items,
		];
	}


	/** 盘点暂存 */
	public function actionStockCountSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id = (int)($data['id'] ?? 0);
		$c = $db->createCommand(
			"SELECT * FROM tbl_stock_counts WHERE id = :i AND shop_code = :c AND status IN ('进行中','暂存')",
			[':i' => $id, ':c' => $shopCode])->queryOne();
		if (!$c) return $this->bossFail('盘点单不存在或已提交');

		$txn = $db->beginTransaction();
		try {
			$this->stockCountApplyItems($db, $shopCode, $id, (array)($data['items'] ?? []), false, (string)$c['order_no']);
			$db->createCommand()->update('tbl_stock_counts', ['status' => '暂存'], ['id' => $id])->execute();
			$txn->commit();
		} catch (\Exception $e) {
			$txn->rollBack();
			return $this->bossFail('暂存失败：' . $e->getMessage());
		}
		return $this->bossOk(['id' => $id], '盘点单已暂存');
	}


	/** 提交盘点单：库存调整为实盘数 + 盈亏流水 */
	public function actionStockCountSubmit()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id = (int)($data['id'] ?? 0);
		$op = $this->posOperator($data['operatorNo'] ?? '');
		if (!$op) return $this->bossFail('请先登录');

		$c = $db->createCommand(
			"SELECT * FROM tbl_stock_counts WHERE id = :i AND shop_code = :c AND status IN ('进行中','暂存')",
			[':i' => $id, ':c' => $shopCode])->queryOne();
		if (!$c) return $this->bossFail('盘点单不存在或已提交');

		$txn = $db->beginTransaction();
		try {
			$totals = $this->stockCountApplyItems($db, $shopCode, $id, (array)($data['items'] ?? []), true,
				(string)$c['order_no'], (string)$op->name);
			$db->createCommand()->update('tbl_stock_counts', [
				'status' => '已提交',
				'total_plant' => $totals['plant'],
				'total_loss' => $totals['loss'],
				'loss_amount' => round($totals['lossAmount'], 2),
				'submitted_at' => date('Y-m-d H:i:s'),
			], ['id' => $id])->execute();
			$txn->commit();
		} catch (\Exception $e) {
			$txn->rollBack();
			return $this->bossFail('提交失败：' . $e->getMessage());
		}
		$this->writeOpLog((string)$op->employee_no, '提交盘点单', (string)$c['order_no'],
			'盘盈 ' . $totals['plant'] . ' 项，盘亏 ' . $totals['loss'] . ' 项，盈亏合计 ¥' . number_format($totals['lossAmount'], 2),
			'', '收银端', (string)$op->name);
		return $this->bossOk(['id' => $id] + $totals, '盘点已提交，库存已按实盘调整');
	}


	/** 应用盘点明细（事务内调用）。$adjust=true 时同步库存并记流水 */
	private function stockCountApplyItems($db, $shopCode, $countId, $items, $adjust, $orderNo, $opName = '')
	{
		$actualMap = [];
		foreach ($items as $it) {
			$pid = (int)($it['productId'] ?? 0);
			if ($pid <= 0) continue;
			$actualMap[$pid] = isset($it['actualQty']) && $it['actualQty'] !== null
				? round((float)$it['actualQty'], 2) : null;
		}
		$plant = 0;
		$loss = 0;
		$lossAmount = 0;
		$rows = $db->createCommand('SELECT * FROM tbl_stock_count_items WHERE count_id = :i', [':i' => $countId])->queryAll();
		foreach ($rows as $it) {
			$pid = (int)$it['product_id'];
			if (!array_key_exists($pid, $actualMap)) continue;
			$actual = $actualMap[$pid];
			$book = (float)$it['book_qty'];
			$diff = $actual === null ? 0 : round($actual - $book, 2);
			$avgCost = 0;
			if ($diff != 0) {
				$p = $db->createCommand('SELECT avg_cost FROM tbl_products WHERE id = :i AND shop_code = :c',
					[':i' => $pid, ':c' => $shopCode])->queryOne();
				$avgCost = $p ? (float)$p['avg_cost'] : 0;
			}
			$diffAmount = round($diff * $avgCost, 2);
			$db->createCommand()->update('tbl_stock_count_items', [
				'actual_qty' => $actual, 'diff' => $diff, 'diff_amount' => $diffAmount,
			], ['id' => (int)$it['id']])->execute();

			if ($adjust && $actual !== null && $diff != 0) {
				$p = $db->createCommand('SELECT name, stock_qty FROM tbl_products WHERE id = :i AND shop_code = :c FOR UPDATE',
					[':i' => $pid, ':c' => $shopCode])->queryOne();
				if ($p) {
					$db->createCommand()->update('tbl_products', [
						'stock_qty' => $actual, 'updated_at' => date('Y-m-d H:i:s'),
					], ['id' => $pid])->execute();
					// 盘点调整后同步估清：实盘为 0 → 自动估清；盘盈恢复 → 自动回到在售
					$this->stockSyncSoldout($db, $shopCode, $pid, $actual);
					$db->createCommand()->insert('tbl_stock_flows', [
						'shop_code' => $shopCode, 'product_id' => $pid,
						'product_name' => (string)$p['name'],
						'type' => $diff > 0 ? '盘盈' : '盘亏',
						'change_qty' => $diff, 'before_qty' => (float)$p['stock_qty'],
						'after_qty' => $actual, 'price' => $avgCost,
						'ref_no' => $orderNo, 'operator_name' => $opName,
					])->execute();
				}
			}
			if ($diff > 0) $plant++;
			if ($diff < 0) $loss++;
			$lossAmount += $diffAmount;
		}
		return ['plant' => $plant, 'loss' => $loss, 'lossAmount' => round($lossAmount, 2)];
	}


	/** 盘点记录（分页） */
	public function actionStockCountList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$page = max(1, (int)($data['page'] ?? 1));
		$pageSize = (int)($data['pageSize'] ?? 15);
		if ($pageSize < 1 || $pageSize > 100) $pageSize = 15;

		$total = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_stock_counts WHERE shop_code = :c',
			[':c' => $shopCode])->queryScalar();
		$rows = $db->createCommand(
			'SELECT * FROM tbl_stock_counts WHERE shop_code = :c ORDER BY id DESC
			 LIMIT ' . (($page - 1) * $pageSize) . ', ' . $pageSize, [':c' => $shopCode])->queryAll();
		$list = [];
		foreach ($rows as $r) {
			$list[] = [
				'id' => (int)$r['id'], 'orderNo' => (string)$r['order_no'],
				'scope' => (string)$r['scope'], 'category' => (string)$r['category'],
				'status' => (string)$r['status'],
				'operatorName' => (string)$r['operator_name'],
				'startedAt' => (string)$r['started_at'],
				'submittedAt' => $r['submitted_at'] !== null ? (string)$r['submitted_at'] : '',
				'totalPlant' => round((float)$r['total_plant'], 2),
				'totalLoss' => round((float)$r['total_loss'], 2),
				'lossAmount' => round((float)$r['loss_amount'], 2),
			];
		}
		return $this->bossOk([
			'list' => $list, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize,
			'pages' => (int)ceil($total / max(1, $pageSize)),
		]);
	}


	/**
	 * 供应商列表（含进货统计，分页）
	 * POST JSON: { page?, pageSize?(默认 15，最大 100), keyword?(名称/联系人) }
	 * 返回 data: {list, total, page, pageSize, pages, activeCount, monthCount, pendingCount}
	 * 说明：activeCount / monthCount / pendingCount 为全店全量统计，不随分页或关键字变化。
	 */
	public function actionStockSupplierList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];

		$page = max(1, (int)($data['page'] ?? 1));
		$pageSize = (int)($data['pageSize'] ?? 15);
		if ($pageSize < 1 || $pageSize > 100) $pageSize = 15;
		$kw = trim((string)($data['keyword'] ?? ''));

		$where = ['shop_code = :c'];
		$params = [':c' => $shopCode];
		if ($kw !== '') {
			$where[] = '(name LIKE :kw OR contact LIKE :kw)';
			$params[':kw'] = '%' . $kw . '%';
		}
		$w = implode(' AND ', $where);

		$total = (int)$db->createCommand("SELECT COUNT(*) FROM tbl_stock_suppliers WHERE $w", $params)->queryScalar();
		$pages = max(1, (int)ceil($total / $pageSize));
		if ($page > $pages) $page = $pages;
		$offset = ($page - 1) * $pageSize;

		$monthCount = (int)$db->createCommand(
			"SELECT COUNT(*) FROM tbl_stock_purchases WHERE shop_code = :c AND status = '已入库' AND stocked_at >= :t",
			[':c' => $shopCode, ':t' => date('Y-m-01 00:00:00')])->queryScalar();

		// 全量统计（不随分页 / 搜索变化）
		$activeCount = (int)$db->createCommand(
			"SELECT COUNT(*) FROM tbl_stock_suppliers WHERE shop_code = :c AND status = '启用'",
			[':c' => $shopCode])->queryScalar();
		$pendingCount = (int)$db->createCommand(
			'SELECT COUNT(*) FROM tbl_stock_suppliers WHERE shop_code = :c AND pending_amount > 0',
			[':c' => $shopCode])->queryScalar();

		$list = [];
		foreach ($db->createCommand(
			"SELECT * FROM tbl_stock_suppliers WHERE $w
			  ORDER BY is_default DESC, (status = '启用') DESC, id ASC
			  LIMIT $offset, $pageSize", $params)->queryAll() as $r) {
			$sid = (int)$r['id'];
			$m30 = $db->createCommand(
				"SELECT COUNT(*) AS c, COALESCE(SUM(total_amount), 0) AS amt FROM tbl_stock_purchases
				  WHERE shop_code = :c AND supplier_id = :s AND status = '已入库' AND stocked_at >= :t",
				[':c' => $shopCode, ':s' => $sid, ':t' => date('Y-m-d H:i:s', strtotime('-30 days'))])->queryOne();
			$last = $db->createCommand(
				"SELECT purchase_date, stocked_at FROM tbl_stock_purchases
				  WHERE shop_code = :c AND supplier_id = :s AND status = '已入库'
				  ORDER BY id DESC LIMIT 1", [':c' => $shopCode, ':s' => $sid])->queryOne();
			$lastDesc = '';
			if ($last) {
				$firstItem = $db->createCommand(
					'SELECT product_name, qty, unit FROM tbl_stock_purchase_items WHERE purchase_id = ' .
					'(SELECT id FROM tbl_stock_purchases WHERE shop_code = :c AND supplier_id = :s AND status = \'已入库\' ORDER BY id DESC LIMIT 1) ' .
					'ORDER BY id ASC LIMIT 1', [':c' => $shopCode, ':s' => $sid])->queryOne();
				$lastDesc = date('m-d', strtotime((string)$last['purchase_date'])) .
					($firstItem ? ' ' . $firstItem['product_name'] . ' ×' . rtrim(rtrim(number_format((float)$firstItem['qty'], 2), '0'), '.') . (string)$firstItem['unit'] : '');
			}
			$list[] = [
				'id'            => $sid,
				'name'          => (string)$r['name'],
				'contact'       => (string)$r['contact'],
				'phone'         => (string)$r['phone'],
				'settleType'    => (string)$r['settle_type'],
				'category'      => (string)$r['category'],
				'address'       => (string)$r['address'],
				'pendingAmount' => round((float)$r['pending_amount'], 2),
				'isDefault'     => (int)$r['is_default'] === 1,
				'status'        => (string)$r['status'],
				'm30Count'      => (int)$m30['c'],
				'm30Amount'     => round((float)$m30['amt'], 2),
				'lastPurchase'  => $lastDesc,
			];
		}

		return $this->bossOk([
			'list' => $list,
			'total' => $total,
			'page' => $page,
			'pageSize' => $pageSize,
			'pages' => $pages,
			'activeCount' => $activeCount,
			'monthCount' => $monthCount,
			'pendingCount' => $pendingCount,
		]);
	}


	/** 供应商保存（新增/修改，可设默认） */
	public function actionStockSupplierSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];

		$id = (int)($data['id'] ?? 0);
		$name = trim((string)($data['name'] ?? ''));
		if ($name === '') return $this->bossFail('请填写供应商名称');
		$settleType = (string)($data['settleType'] ?? '现结');
		if (!in_array($settleType, ['现结', '周结', '月结'], true)) $settleType = '现结';
		$isDefault = !empty($data['isDefault']);

		$fields = [
			'name' => $name,
			'contact' => trim((string)($data['contact'] ?? '')),
			'phone' => trim((string)($data['phone'] ?? '')),
			'settle_type' => $settleType,
			'category' => trim((string)($data['category'] ?? '')),
			'address' => trim((string)($data['address'] ?? '')),
			'pending_amount' => round(max(0, (float)($data['pendingAmount'] ?? 0)), 2),
		];

		if ($isDefault) {
			$db->createCommand()->update('tbl_stock_suppliers', ['is_default' => 0],
				['shop_code' => $shopCode])->execute();
			$fields['is_default'] = 1;
		}

		if ($id > 0) {
			$old = $db->createCommand('SELECT id FROM tbl_stock_suppliers WHERE id = :i AND shop_code = :c',
				[':i' => $id, ':c' => $shopCode])->queryOne();
			if (!$old) return $this->bossFail('供应商不存在');
			$db->createCommand()->update('tbl_stock_suppliers', $fields, ['id' => $id])->execute();
			$msg = '已保存「' . $name . '」';
		} else {
			$db->createCommand()->insert('tbl_stock_suppliers', $fields + [
				'shop_code' => $shopCode, 'status' => '启用',
			])->execute();
			$id = (int)$db->getLastInsertID();
			$msg = '已新增「' . $name . '」';
		}
		$this->writeOpLog((string)($data['operatorNo'] ?? ''), '保存供应商', $name,
			($id > 0 ? '编辑' : '新增') . '供应商信息', '', '收银端');
		return $this->bossOk(['id' => $id], $msg);
	}


	/** 供应商启用/停用 */
	public function actionStockSupplierToggle()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id = (int)($data['id'] ?? 0);
		$r = $db->createCommand('SELECT * FROM tbl_stock_suppliers WHERE id = :i AND shop_code = :c',
			[':i' => $id, ':c' => $shopCode])->queryOne();
		if (!$r) return $this->bossFail('供应商不存在');
		$new = (string)$r['status'] === '启用' ? '停用' : '启用';
		$db->createCommand()->update('tbl_stock_suppliers', ['status' => $new], ['id' => $id])->execute();
		$this->writeOpLog((string)($data['operatorNo'] ?? ''), '供应商' . $new, (string)$r['name'], '', '', '收银端');
		return $this->bossOk(['status' => $new], '已' . $new . '「' . (string)$r['name'] . '」');
	}


	/** 库存导出（全量启用库存行，前端组装 CSV） */
	public function actionStockExport()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$rows = $db->createCommand(
			'SELECT code, name, spec, unit, category, stock_qty, alert_qty, avg_cost
			   FROM tbl_products WHERE shop_code = :c AND use_stock = 1
			 ORDER BY (stock_qty < alert_qty) DESC, id ASC LIMIT 2000', [':c' => $shopCode])->queryAll();
		$list = [];
		foreach ($rows as $r) {
			$qty = (float)$r['stock_qty'];
			$list[] = [
				'code' => (string)$r['code'], 'name' => (string)$r['name'],
				'spec' => (string)$r['spec'], 'unit' => (string)$r['unit'],
				'category' => (string)$r['category'],
				'stockQty' => round($qty, 2),
				'low' => $qty < (float)$r['alert_qty'] ? '不足' : '正常',
				'alertQty' => round((float)$r['alert_qty'], 2),
				'avgCost' => round((float)$r['avg_cost'], 2),
				'stockAmount' => round($qty * (float)$r['avg_cost'], 2),
			];
		}
		return $this->bossOk(['list' => $list]);
	}


	/* ===================== 门店级键值配置（库存开关等） ===================== */

	/** 读取门店级配置（不存在返回默认值） */
	private function shopSetting($shopCode, $key, $default = '')
	{
		$v = \Yii::$app->db->createCommand(
			'SELECT svalue FROM tbl_shop_settings WHERE shop_code = :c AND skey = :k',
			[':c' => $shopCode, ':k' => $key])->queryScalar();
		return ($v === false || $v === null) ? (string)$default : (string)$v;
	}


	/** 写入门店级配置（存在则覆盖） */
	private function setShopSetting($shopCode, $key, $value)
	{
		\Yii::$app->db->createCommand(
			'INSERT INTO tbl_shop_settings (shop_code, skey, svalue, updated_at)
			 VALUES (:c, :k, :v, :t)
			 ON DUPLICATE KEY UPDATE svalue = VALUES(svalue), updated_at = VALUES(updated_at)',
			[':c' => $shopCode, ':k' => $key, ':v' => (string)$value, ':t' => date('Y-m-d H:i:s')])->execute();
	}


	/** 是否开启「库存不足禁止下单」（缺省关闭＝只提示不拦截） */
	private function stockHardBlockOn($shopCode)
	{
		return $this->shopSetting($shopCode, 'stock_hard_block', '0') === '1';
	}


	/**
	 * 库存设置读取（收银端库存页 / 点餐页共用）
	 * 路由：index.php?r=tblgoods/stock-settings
	 */
	public function actionStockSettings()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$shopCode = $this->currentShopCode();
		return $this->bossOk([
			'hardBlock' => $this->stockHardBlockOn($shopCode),
		]);
	}


	/**
	 * 库存设置保存
	 * 入参：hardBlock(bool) / operatorNo
	 * 路由：index.php?r=tblgoods/stock-settings-save
	 */
	public function actionStockSettingsSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$op = $this->posOperator($data['operatorNo'] ?? '');
		if (!$op) return $this->bossFail('请先登录');

		$hard = !empty($data['hardBlock']);
		$this->setShopSetting($shopCode, 'stock_hard_block', $hard ? '1' : '0');
		$this->writeOpLog((string)$op->employee_no, '修改库存设置', '库存管理',
			'库存不足拦截下单：' . ($hard ? '开启' : '关闭'), '', '收银端', (string)$op->name);
		return $this->bossOk(['hardBlock' => $hard], $hard ? '已开启：库存不足将禁止下单' : '已关闭：库存不足仅提示');
	}


	/**
	 * 库存流水（售卖出库 / 退单回补 / 进货 / 退货 / 盘盈 / 盘亏）分页查询
	 * 入参：page / pageSize / type（空或'全部'=不限）/ keyword（菜品名）/ productId
	 */
	public function actionStockFlowList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];

		$page = max(1, (int)($data['page'] ?? 1));
		$pageSize = (int)($data['pageSize'] ?? 15);
		if ($pageSize < 1 || $pageSize > 100) $pageSize = 15;
		$type = trim((string)($data['type'] ?? ''));
		$kw = trim((string)($data['keyword'] ?? ''));
		$productId = (int)($data['productId'] ?? 0);

		$where = ['shop_code = :c'];
		$params = [':c' => $shopCode];
		if ($type !== '' && $type !== '全部') { $where[] = 'type = :t'; $params[':t'] = $type; }
		if ($productId > 0) { $where[] = 'product_id = :p'; $params[':p'] = $productId; }
		if ($kw !== '') { $where[] = 'product_name LIKE :kw'; $params[':kw'] = '%' . $kw . '%'; }
		$w = ' WHERE ' . implode(' AND ', $where);

		$total = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_stock_flows' . $w, $params)->queryScalar();
		$rows = $db->createCommand(
			'SELECT * FROM tbl_stock_flows' . $w . ' ORDER BY id DESC
			 LIMIT ' . (($page - 1) * $pageSize) . ', ' . $pageSize, $params)->queryAll();

		$list = [];
		foreach ($rows as $r) {
			$list[] = [
				'id'           => (int)$r['id'],
				'productId'    => (int)$r['product_id'],
				'productName'  => (string)$r['product_name'],
				'type'         => (string)$r['type'],
				'changeQty'    => round((float)$r['change_qty'], 2),
				'beforeQty'    => round((float)$r['before_qty'], 2),
				'afterQty'     => round((float)$r['after_qty'], 2),
				'price'        => round((float)$r['price'], 2),
				'refNo'        => (string)$r['ref_no'],
				'operatorName' => (string)$r['operator_name'],
				'createdAt'    => (string)$r['created_at'],
			];
		}

		// 今日出入库汇总（卖出出库 / 进货+退单回补+盘盈）
		$todayStart = date('Y-m-d') . ' 00:00:00';
		$sumOut = (float)$db->createCommand(
			"SELECT COALESCE(SUM(-change_qty), 0) FROM tbl_stock_flows
			  WHERE shop_code = :c AND type = '售卖出库' AND created_at >= :d",
			[':c' => $shopCode, ':d' => $todayStart])->queryScalar();
		$sumIn = (float)$db->createCommand(
			"SELECT COALESCE(SUM(change_qty), 0) FROM tbl_stock_flows
			  WHERE shop_code = :c AND type IN ('进货','退单回补','盘盈') AND created_at >= :d",
			[':c' => $shopCode, ':d' => $todayStart])->queryScalar();

		return $this->bossOk([
			'list' => $list, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize,
			'pages' => (int)ceil($total / max(1, $pageSize)),
			'types' => ['全部', '售卖出库', '退单回补', '进货', '退货', '盘盈', '盘亏'],
			'summary' => ['todayOut' => round($sumOut, 2), 'todayIn' => round($sumIn, 2)],
		]);
	}


	public function actionPosOrderList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$shopCode = $this->currentShopCode();
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];

		$page = max(1, (int)($data['page'] ?? 1));
		$pageSize = (int)($data['pageSize'] ?? 20);
		if ($pageSize < 1 || $pageSize > 50) $pageSize = 20;
		$status = trim((string)($data['status'] ?? ''));

		$where = $this->posOrderWhere($data, $params);
		// 「全部」不显示已作废（废弃桌台自动释放产生，0 菜品无资金意义；追溯走操作日志）
		if ($status === '') $where[] = "o.Status <> '已作废'";
		$w = ' WHERE ' . implode(' AND ', $where);

		// ---- 待审批 tab：退单申请单 ----
		if ($status === '待审批') {
			$rows = $db->createCommand(
				'SELECT r.id AS refund_id, r.*, o.OrderNo, o.TableNo, o.People, o.Status AS OStatus,
				        o.Amount AS OAmount, o.ItemCount, o.QtyCount, o.Cashier, o.Time AS OTime
				   FROM tbl_order_refunds r
				   JOIN tbl_orders o ON o.Id = r.order_id
				  WHERE r.shop_code = :c AND r.status = :st
				  ORDER BY r.id DESC', [':c' => $shopCode, ':st' => '待审批'])->queryAll();
			$list = [];
			foreach ($rows as $r) {
				$list[] = [
					'refundId'      => (int)$r['refund_id'],
					'id'            => (int)$r['order_id'],
					'orderNo'       => (string)$r['OrderNo'],
					'tableNo'       => (string)$r['TableNo'],
					'people'        => (int)$r['People'],
					'status'        => '待审批',
					'time'          => (string)$r['requested_at'],
					'payMethod'     => (string)$r['fund_mode'],
					'amount'        => round((float)$r['amount'], 2),
					'itemCount'     => (int)$r['ItemCount'],
					'qtyCount'      => (int)$r['QtyCount'],
					'refundReason'  => (string)$r['reason'],
					'refundRemark'  => (string)$r['remark'],
					'requestedName' => (string)$r['requested_name'],
					'cashier'       => (string)$r['Cashier'],
				];
			}
			$pendingCount = count($list);
			$pendingAmount = 0.0;
			foreach ($list as $pendingOrder) {
				$pendingAmount += (float)($pendingOrder['amount'] ?? 0);
			}
			$st = $this->shiftStatsCore($shopCode, date('Y-m-d 00:00:00'));
			return $this->bossOk([
				'list' => $list, 'total' => $pendingCount, 'page' => 1, 'pageSize' => $pageSize,
				'pages' => 1,
				'counts' => ['all' => (int)$db->createCommand("SELECT COUNT(*) FROM tbl_orders WHERE shop_code = :c AND Status <> '已作废'", [':c' => $shopCode])->queryScalar(),
					'ongoing' => (int)$db->createCommand("SELECT COUNT(*) FROM tbl_orders WHERE shop_code = :c AND Status = '进行中'", [':c' => $shopCode])->queryScalar(),
					'done' => 0, 'pending' => 0, 'refunded' => 0, 'approval' => $pendingCount],
				'summary' => ['count' => $pendingCount, 'amount' => round($pendingAmount, 2)],
				'today' => ['count' => (int)$st['done'], 'amount' => round((float)$st['total'], 2)],
				'cashiers' => $this->posOrderCashiers($db, $shopCode),
			]);
		}

		if ($status !== '' && in_array($status, self::POS_ORDER_STATUSES, true)) {
			$where[] = 'o.Status = :st';
			$params[':st'] = $status;
		}
		$w = ' WHERE ' . implode(' AND ', $where);

		$total = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_orders o' . $w, $params)->queryScalar();
		$rows = $db->createCommand(
			'SELECT o.*,
			        (SELECT p.pickup_no FROM tbl_pickups p
			          WHERE p.shop_code = o.shop_code AND p.order_id = o.Id
			          ORDER BY p.id DESC LIMIT 1) AS PickupNo,
			        (SELECT COALESCE(SUM(pay.amount + pay.balance_used), 0)
			           FROM tbl_order_payment pay
			          WHERE pay.order_id = o.Id AND pay.status = \'success\') AS PaidTotal,
			        (SELECT COUNT(*) FROM tbl_order_payment pay
			          WHERE pay.order_id = o.Id AND pay.status = \'success\') AS PaidCount,
			        (SELECT COALESCE(SUM(pay.amount), 0) FROM tbl_order_payment pay
			          WHERE pay.order_id = o.Id AND pay.status = \'success\') AS PaidCash,
			        (SELECT COALESCE(SUM(pay.change_amount), 0) FROM tbl_order_payment pay
			          WHERE pay.order_id = o.Id AND pay.status = \'success\') AS PaidChange,
			        (SELECT COALESCE(SUM(pay.balance_used), 0) FROM tbl_order_payment pay
			          WHERE pay.order_id = o.Id AND pay.status = \'success\') AS PaidBalance
			   FROM tbl_orders o' . $w . '
			 ORDER BY o.Id DESC
			 LIMIT ' . (($page - 1) * $pageSize) . ', ' . $pageSize, $params)->queryAll();

		$list = [];
		foreach ($rows as $r) $list[] = $this->posOrderRow($r);

		// tab 计数（同筛选、不含状态）
		// 键名映射：进行中→ongoing / 已结账→done / 待结账→pending / 已退单→refunded
		$countKey = ['进行中' => 'ongoing', '已结账' => 'done', '待结账' => 'pending', '已退单' => 'refunded'];
		$counts = [];
		foreach (self::POS_ORDER_STATUSES as $s) {
			$counts[$countKey[$s] ?? 'refunded']
				= (int)$db->createCommand('SELECT COUNT(*) FROM tbl_orders o' . $w . ' AND o.Status = :st',
					array_merge($params, [':st' => $s]))->queryScalar();
		}
		$counts['all'] = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_orders o' . $w, $params)->queryScalar();
		$counts['approval'] = (int)$db->createCommand(
			'SELECT COUNT(*) FROM tbl_order_refunds WHERE shop_code = :c AND status = :st',
			[':c' => $shopCode, ':st' => '待审批'])->queryScalar();

		// 顶部汇总复用列表 WHERE 与行金额口径，避免“下单日期”和“收款日期”混算。
		$summaryRow = $db->createCommand(
			"SELECT COUNT(*) AS cnt,
			        ROUND(COALESCE(SUM(
			            CASE WHEN paid_total > 0.001 THEN paid_total ELSE due_amount END
			        ), 0), 2) AS amount
			   FROM (
			        SELECT o.Id,
			               ROUND(o.Amount + COALESCE(o.ServiceFee, 0)
			                   - COALESCE(o.PromoAmount, 0)
			                   - COALESCE(o.MemberDiscount, 0)
			                   - COALESCE(o.CouponDiscount, 0), 2) AS due_amount,
			               (SELECT COALESCE(SUM(pay.amount + pay.balance_used), 0)
			                  FROM tbl_order_payment pay
			                 WHERE pay.order_id = o.Id AND pay.status = 'success') AS paid_total
			          FROM tbl_orders o
			          $w
			   ) summary_orders",
			$params)->queryOne();
		$summary = [
			'count' => (int)($summaryRow['cnt'] ?? 0),
			'amount' => round((float)($summaryRow['amount'] ?? 0), 2),
		];

		$st = $this->shiftStatsCore($shopCode, date('Y-m-d 00:00:00'));

		return $this->bossOk([
			'list' => $list, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize,
			'pages' => (int)ceil($total / max(1, $pageSize)),
			'counts' => $counts,
			'summary' => $summary,
			'today' => ['count' => (int)$st['done'], 'amount' => round((float)$st['total'], 2)],
			'cashiers' => $this->posOrderCashiers($db, $shopCode),
		]);
	}


	/** 本店订单出现过的收银员（筛选下拉） */
	private function posOrderCashiers($db, $shopCode)
	{
		$out = [];
		foreach ($db->createCommand(
			"SELECT DISTINCT Cashier FROM tbl_orders WHERE shop_code = :c AND Cashier <> '' ORDER BY Cashier ASC",
			[':c' => $shopCode])->queryAll() as $r) {
			$out[] = (string)$r['Cashier'];
		}
		return $out;
	}


	/** 订单详情：菜品明细 + 收款记录 + 退单记录 */
	public function actionPosOrderDetail()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id = (int)($data['id'] ?? 0);
		if ($id <= 0) return $this->bossFail('参数错误');

		$row = $db->createCommand('SELECT * FROM tbl_orders WHERE Id = :i AND shop_code = :c',
			[':i' => $id, ':c' => $this->currentShopCode()])->queryOne();
		if (!$row) return $this->bossFail('订单不存在');

		// 历史订单的 Dishes 可能停在首笔下单快照；详情以真实明细行为准，全部退完时返回空列表。
		$liveDishMap = $this->orderDishesByOrderIds($db, $this->currentShopCode(), [$id]);
		$dishes = array_key_exists($id, $liveDishMap)
			? $liveDishMap[$id]
			: (json_decode((string)$row['Dishes'], true) ?: []);
		$payments = [];
		$tenderedTotal = 0.0;
		$actualIncome = 0.0;
		$changeTotal = 0.0;
		$balanceUsedTotal = 0.0;
		foreach ($db->createCommand(
			"SELECT method, amount, balance_used, change_amount, tendered_amount, payer_name, paid_at
			   FROM tbl_order_payment WHERE order_id = :i AND status = 'success' ORDER BY id ASC",
			[':i' => $id])->queryAll() as $p) {
			$net = round((float)$p['amount'], 2);
			$bal = round((float)$p['balance_used'], 2);
			$change = round((float)$p['change_amount'], 2);
			// 顾客实交 = 净收款 + 找零；实际收入 = 净收款 + 会员余额抵扣
			$tendered = round((float)$p['tendered_amount'], 2);
			if ($tendered <= 0.001) $tendered = round($net + $change, 2);
			$income = round($net + $bal, 2);
			$tenderedTotal += $tendered;
			$actualIncome += $income;
			$changeTotal += $change;
			$balanceUsedTotal += $bal;
			$payments[] = [
				'method'         => (string)$p['method'],
				'amount'         => $net,
				'balanceUsed'    => $bal,
				'changeAmount'   => $change,
				'tenderedAmount' => $tendered,
				'actualIncome'   => $income,
				'payerName'      => (string)$p['payer_name'],
				'paidAt'         => (string)$p['paid_at'],
			];
		}
		// 无分笔记录的遗留单：回落到订单行上的实收/余额/找零
		if (!$payments) {
			$actualIncome = round((float)$row['ReceivedAmount'] + (float)$row['BalanceUsed'], 2);
			$changeTotal = round((float)$row['ChangeAmount'], 2);
			$tenderedTotal = round((float)($row['TenderedAmount'] ?? 0), 2);
			if ($tenderedTotal <= 0.001) $tenderedTotal = round($actualIncome + $changeTotal, 2);
			$balanceUsedTotal = round((float)$row['BalanceUsed'], 2);
		}
		// 历史分笔流水缺少 change/tendered 时，以订单行旧值为准（迁移已回填，这里是兜底）。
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
		$refund = $db->createCommand(
			'SELECT * FROM tbl_order_refunds WHERE order_id = :i ORDER BY id DESC LIMIT 1',
			[':i' => $id])->queryOne();
		$refunds = [];
		foreach ($db->createCommand(
			'SELECT id, amount, refund_type, reason, reason_text, fund_mode, status, requested_name,
			        requested_at, approved_name, approved_at, items_json
			   FROM tbl_order_refunds WHERE order_id = :i ORDER BY id ASC',
			[':i' => $id])->queryAll() as $rf) {
			$refunds[] = [
				'id' => (int)$rf['id'],
				'amount' => round((float)$rf['amount'], 2),
				'refundType' => (string)($rf['refund_type'] ?? 'full'),
				'reason' => (string)$rf['reason'],
				'reasonText' => (string)$rf['reason_text'],
				'fundMode' => (string)$rf['fund_mode'],
				'status' => (string)$rf['status'],
				'requestedName' => (string)$rf['requested_name'],
				'requestedAt' => (string)$rf['requested_at'],
				'approvedName' => (string)$rf['approved_name'],
				'approvedAt' => (string)$rf['approved_at'],
				'items' => json_decode((string)($rf['items_json'] ?? ''), true) ?: [],
			];
		}
		$refundItems = [];
		foreach ($db->createCommand(
			'SELECT rif.order_item_id, rif.product_id, rif.product_name, rif.qty, rif.refund_amount,
			        rif.stock_return_qty, rif.refund_id
			   FROM tbl_order_refund_items rif
			   JOIN tbl_order_refunds rf ON rf.id = rif.refund_id
			  WHERE rif.order_id = :i AND rf.status = :st ORDER BY rif.id ASC',
			[':i' => $id, ':st' => '已退款'])->queryAll() as $ri) {
			$refundItems[] = [
				'itemId' => (int)$ri['order_item_id'],
				'productId' => (int)$ri['product_id'],
				'name' => (string)$ri['product_name'],
				'qty' => (int)$ri['qty'],
				'refundAmount' => round((float)$ri['refund_amount'], 2),
				'stockReturnQty' => (int)$ri['stock_return_qty'],
				'refundId' => (int)$ri['refund_id'],
			];
		}

		$out = $this->posOrderRow($row);
		$paidTotal = 0.0;
		foreach ($payments as $payment) {
			$paidTotal += (float)$payment['amount'] + (float)$payment['balanceUsed'];
		}
		if ($paidTotal > 0.001) $out['settledAmount'] = round($paidTotal, 2);
		// 订单详情的金额口径以分笔流水为准（无流水时用订单行回退值）。
		$out['tenderedTotal']     = round($tenderedTotal, 2);
		$out['paidAmount']        = round($tenderedTotal, 2);   // 顾客实付/交付
		$out['changeTotal']       = round($changeTotal, 2);
		$out['changeAmount']      = round($changeTotal, 2);
		$out['actualIncome']      = round($actualIncome, 2);
		$out['netAppliedTotal']   = round($actualIncome, 2);
		$out['balanceUsedTotal']  = round($balanceUsedTotal, 2);
		$out['receivedAmount']    = round($actualIncome - $balanceUsedTotal, 2);
		$out['tenderedAmount']    = round($tenderedTotal, 2);
		$out['balanceUsedAmount'] = round($balanceUsedTotal, 2);
		$out['netAppliedAmount']  = round($actualIncome, 2);
		if ((string)($out['pickupNo'] ?? '') === '') {
			$out['pickupNo'] = (string)$db->createCommand(
				'SELECT pickup_no FROM tbl_pickups WHERE shop_code = :c AND order_id = :o ORDER BY id DESC LIMIT 1',
				[':c' => $this->currentShopCode(), ':o' => $id])->queryScalar();
		}
		$out['dishes'] = array_map(function ($d) {
			return [
				'name'  => (string)($d['name'] ?? ''),
				'spec'  => (string)($d['spec'] ?? ''),
				'price' => round((float)($d['price'] ?? 0), 2),
				'qty'   => round((float)($d['qty'] ?? 0), 2),
			];
		}, $dishes);
		$out['items'] = [];
		foreach ($db->createCommand(
			'SELECT id, product_id, product_name, spec, price, qty, served_qty, return_qty, refunded_qty, item_note
			   FROM tbl_order_items WHERE order_id = :o AND shop_code = :c ORDER BY id ASC',
			[':o' => $id, ':c' => $this->currentShopCode()])->queryAll() as $it) {
			$effective = max(0, (int)$it['qty'] - (int)$it['return_qty'] - (int)$it['refunded_qty']);
			// 可退数量 = 未上桌且未退/未退款的数量；已上桌的菜 service 会拒绝。
			$returnable = max(0, (int)$it['qty'] - (int)$it['served_qty']
				- (int)$it['return_qty'] - (int)$it['refunded_qty']);
			$out['items'][] = [
				'id' => (int)$it['id'],
				'productId' => (int)$it['product_id'],
				'name' => (string)$it['product_name'],
				'spec' => (string)($it['spec'] ?? ''),
				'price' => round((float)$it['price'], 2),
				'qty' => (int)$it['qty'],
				'servedQty' => (int)$it['served_qty'],
				'returnQty' => (int)$it['return_qty'],
				'refundedQty' => (int)$it['refunded_qty'],
				'effectiveQty' => $effective,
				'returnableQty' => $returnable,
				'itemNote' => (string)($it['item_note'] ?? ''),
			];
		}
		$out['payments'] = $payments;
		$discountTotal = round((float)($row['PromoAmount'] ?? 0)
			+ (float)($row['MemberDiscount'] ?? 0) + (float)($row['CouponDiscount'] ?? 0), 2);
		$payable = round((float)$row['Amount'] + (float)$row['ServiceFee'] - $discountTotal, 2);
		$refundedTotal = round((float)($row['RefundAmount'] ?? 0), 2);
		$out['tenderedTotal'] = round($tenderedTotal, 2);       // 顾客实交
		$out['actualIncome'] = round($actualIncome, 2);         // 实际收入（已实现收款）
		$out['changeTotal'] = round($changeTotal, 2);           // 找零
		$out['balanceUsedTotal'] = round($balanceUsedTotal, 2); // 会员余额抵扣
		$out['discountTotal'] = $discountTotal;                 // 优惠合计
		$out['payableTotal'] = $payable;                        // 应收合计
		$out['refundedTotal'] = $refundedTotal;
		$out['netIncome'] = round($actualIncome - $refundedTotal, 2); // 扣退款后的净收入
		$out['refunds'] = $refunds;
		$out['refundItems'] = $refundItems;
		$out['remark'] = (string)$row['Remark'];
		$out['memberLevel'] = (string)$row['MemberLevel'];
		$out['memberDiscount'] = round((float)$row['MemberDiscount'], 2);
		$out['promoName'] = (string)$row['PromoName'];
		$out['promoAmount'] = round((float)$row['PromoAmount'], 2);
		$out['couponName'] = (string)$row['CouponName'];
		$out['couponDiscount'] = round((float)$row['CouponDiscount'], 2);
		if ($refund) {
			$out['refund'] = [
				'id'          => (int)$refund['id'],
				'amount'      => round((float)$refund['amount'], 2),
				'reason'      => (string)$refund['reason'],
				'reasonText'  => (string)$refund['reason_text'],
				'fundMode'    => (string)$refund['fund_mode'],
				'status'      => (string)$refund['status'],
				'requestedName' => (string)$refund['requested_name'],
				'requestedAt' => (string)$refund['requested_at'],
				'approvedName'  => (string)$refund['approved_name'],
			];
		}
		return $this->bossOk($out);
	}


	/** 退款金额 = 累计实收（无收款记录的遗留单回退订单金额） */
	private function posOrderPaidTotal($db, $order)
	{
		$got = (float)$db->createCommand(
			"SELECT COALESCE(SUM(amount + balance_used),0) FROM tbl_order_payment
			  WHERE order_id = :i AND status = 'success'", [':i' => (int)$order['Id']])->queryScalar();
		return round($got > 0.001 ? $got : (float)$order['Amount'], 2);
	}


	/**
	 * 退单：店长/管理员直接退款；收银员提交审批（店长在「待审批」批准后自动退款）。
	 * 入参：orderId / reason(顾客取消|上错菜|菜品问题|其它) / reasonText / fundMode(origin|cash|balance) / remark / operatorNo
	 */
	public function actionPosOrderRefund()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$orderId = (int)($data['orderId'] ?? 0);
		$reason = trim((string)($data['reason'] ?? ''));
		$fundMode = trim((string)($data['fundMode'] ?? 'cash'));
		if ($orderId <= 0 || $reason === '') return $this->bossFail('参数错误');
		if (!in_array($fundMode, ['origin', 'cash', 'balance'], true)) $fundMode = 'cash';

		$order = $db->createCommand('SELECT * FROM tbl_orders WHERE Id = :i AND shop_code = :c',
			[':i' => $orderId, ':c' => $this->currentShopCode()])->queryOne();
		if (!$order) return $this->bossFail('订单不存在');

		$op = $this->posOperator($data['operatorNo'] ?? '');
		$opNo = $op ? (string)$op->employee_no : trim((string)($data['operatorNo'] ?? ''));
		$opName = $op ? (string)$op->name : '';
		$role = $op ? (string)$op->role : '';
		$lines = array_values((array)($data['items'] ?? []));
		$reasonText = trim((string)($data['reasonText'] ?? ''));
		$remark = trim((string)($data['remark'] ?? ''));
		$clientActionId = trim((string)($data['clientActionId'] ?? ''));
		$payloadHash = hash('sha256', (string)\Yii::$app->request->getRawBody());

		// 店长及以上 → 直接退款（整单/按明细部分退款共用 OrderReversalService）
		if ($role === '店长' || $role === '管理员') {
			try {
				$svc = new \app\services\order\OrderReversalService(
					$db, $this->currentShopCode(), $opNo, $opName, '收银端', 'pos', $this->requestLocale());
				$resp = $svc->refundOrder($orderId, $lines, $reason, $reasonText, $fundMode, $remark,
					$clientActionId, $payloadHash);
				$resp['data']['executed'] = true;
				return $resp;
			} catch (\app\services\order\ReversalException $e) {
				return $this->bossFail($e->getMessage(), $e->httpStatus(), ['code' => $e->errorCode()]);
			}
		}

		// 收银员 → 提交审批（部分退款的最终金额由审批执行时按实收/分摊计算）
		if ((string)$order['Status'] === '已退单') return $this->bossFail('该订单已退单');
		if ((string)$order['Status'] !== '已结账') return $this->bossFail('仅已结账订单可以退单');
		$dup = $db->createCommand(
			'SELECT id FROM tbl_order_refunds WHERE order_id = :i AND status = :st LIMIT 1',
			[':i' => $orderId, ':st' => '待审批'])->queryScalar();
		if ($dup) return $this->bossFail('该订单已有待审批的退单申请');
		$amount = $lines ? 0.0 : $this->posOrderPaidTotal($db, $order);
		$db->createCommand()->insert('tbl_order_refunds', [
			'shop_code'      => $this->currentShopCode(),
			'order_id'       => $orderId,
			'order_no'       => (string)$order['OrderNo'],
			'amount'         => $amount,
			'refund_type'    => $lines ? 'partial' : 'full',
			'items_json'     => $lines ? json_encode($lines, JSON_UNESCAPED_UNICODE) : null,
			'reason'         => mb_substr($reason, 0, 20),
			'reason_text'    => mb_substr($reasonText, 0, 200),
			'fund_mode'      => $fundMode,
			'remark'         => mb_substr($remark, 0, 200),
			'status'         => '待审批',
			'requested_no'   => $opNo,
			'requested_name' => $opName,
			'requested_at'   => date('Y-m-d H:i:s'),
		])->execute();
		$this->writeOpLog($opNo, '提交退单申请', (string)$order['OrderNo'],
			($lines ? '部分退款 ' . count($lines) . ' 行' : '整单退款') . ' · 原因：' . $reason,
			'', '收银端', $opName);
		return $this->bossOk(['executed' => false, 'amount' => $amount,
			'refundType' => $lines ? 'partial' : 'full'], '退单申请已提交，等待店长审批');
	}


	/**
	 * 退单审批（店长/管理员）：approve=true 执行退款，false 驳回。
	 */
	public function actionPosRefundApprove()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id = (int)($data['id'] ?? 0);
		$approve = !empty($data['approve']);
		if ($id <= 0) return $this->bossFail('参数错误');

		// 审批通过也属于退款动作：同 clientActionId 重试必须返回首次快照，
		// 不能因为退款申请已变成「已退款」就报「该申请已处理」。
		$clientActionId = trim((string)($data['clientActionId'] ?? ''));
		if ($clientActionId !== '') {
			$guard = $this->clientActionGuard(
				$this->currentShopCode(), $clientActionId, 'pos-order-refund',
				(string)\Yii::$app->request->getRawBody());
			if ($guard !== null) return $guard;
		}

		$op = $this->posOperator($data['operatorNo'] ?? '');
		if (!$op) return $this->bossFail('请先登录');
		$role = (string)$op->role;
		if ($role !== '店长' && $role !== '管理员') return $this->bossFail('仅店长及以上可以审批退单');

		$refund = $db->createCommand('SELECT * FROM tbl_order_refunds WHERE id = :i AND shop_code = :c',
			[':i' => $id, ':c' => $this->currentShopCode()])->queryOne();
		if (!$refund) return $this->bossFail('退单申请不存在');
		if ((string)$refund['status'] !== '待审批') return $this->bossFail('该申请已处理');

		$order = $db->createCommand('SELECT * FROM tbl_orders WHERE Id = :i',
			[':i' => (int)$refund['order_id']])->queryOne();
		if (!$order) return $this->bossFail('原订单不存在');

		if (!$approve) {
			$db->createCommand()->update('tbl_order_refunds', [
				'status' => '已驳回',
				'approved_no' => (string)$op->employee_no,
				'approved_name' => (string)$op->name,
				'approved_at' => date('Y-m-d H:i:s'),
			], 'id = :i', [':i' => $id])->execute();
			$this->writeOpLog((string)$op->employee_no, '驳回退单申请', (string)$refund['order_no'],
				'申请人：' . (string)$refund['requested_name'], '', '收银端', (string)$op->name);
			return $this->bossOk(['approved' => false], '已驳回该退单申请');
		}

		if ((string)$order['Status'] === '已退单') {
			// 订单已被其它途径退掉 → 申请作废
			$db->createCommand()->update('tbl_order_refunds', ['status' => '已驳回',
				'approved_no' => (string)$op->employee_no, 'approved_name' => (string)$op->name,
				'approved_at' => date('Y-m-d H:i:s')], 'id = :i', [':i' => $id])->execute();
			return $this->bossFail('原订单已退单，该申请已自动作废');
		}

		$lines = json_decode((string)($refund['items_json'] ?? ''), true);
		$lines = is_array($lines) ? array_values($lines) : [];
		try {
			$svc = new \app\services\order\OrderReversalService(
				$db, $this->currentShopCode(), (string)$op->employee_no, (string)$op->name, '收银端', 'pos', $this->requestLocale());
			$resp = $svc->refundOrder((int)$refund['order_id'], $lines,
				(string)$refund['reason'], (string)$refund['reason_text'], (string)$refund['fund_mode'],
				(string)$refund['remark'], trim((string)($data['clientActionId'] ?? '')),
				hash('sha256', (string)\Yii::$app->request->getRawBody()), (int)$refund['id'],
				(string)$op->employee_no, (string)$op->name);
			$resp['data']['approved'] = true;
			return $resp;
		} catch (\app\services\order\ReversalException $e) {
			return $this->bossFail($e->getMessage(), $e->httpStatus(), ['code' => $e->errorCode()]);
		}
	}


	/**
	 * 挂单：订单标记挂单（不占桌语义 → 桌台置「挂单中」，不锁库存），可从订单查询「待结账」取回。
	 * 入参：orderId / reason / note / remindMin(0|10|30) / operatorNo
	 */
	public function actionPosOrderHold()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$orderId = (int)($data['orderId'] ?? 0);
		$reason = trim((string)($data['reason'] ?? ''));
		$remindMin = (int)($data['remindMin'] ?? 0);
		if ($orderId <= 0 || $reason === '') return $this->bossFail('参数错误');
		if (!in_array($remindMin, [0, 10, 30], true)) $remindMin = 0;

		$order = $db->createCommand('SELECT * FROM tbl_orders WHERE Id = :i AND shop_code = :c',
			[':i' => $orderId, ':c' => $this->currentShopCode()])->queryOne();
		if (!$order) return $this->bossFail('订单不存在');
		if (!in_array((string)$order['Status'], ['待结账', '进行中'], true)) {
			return $this->bossFail('当前状态（' . $order['Status'] . '）不能挂单');
		}
		if ((int)$order['HoldFlag'] === 1) return $this->bossFail('该订单已在挂单中');

		// 并台组：组内单不能单独挂单（挂单会把该单移出「进行中」，统一结账时金额会漏算）
		$inGroup = (int)($order['merged_into_id'] ?? 0) > 0
			|| (int)$db->createCommand(
				'SELECT COUNT(*) FROM tbl_orders WHERE shop_code = :c AND merged_into_id = :i',
				[':c' => $this->currentShopCode(), ':i' => $orderId])->queryScalar() > 0;
		if ($inGroup) return $this->bossFail('该单属于并台组，不能单独挂单，请先统一结账');

		// 挂单号：当日 G-001 递增
		$seq = (int)$db->createCommand(
			"SELECT COUNT(*) FROM tbl_orders WHERE shop_code = :c AND HoldNo <> '' AND HoldNo LIKE :p",
			[':c' => $this->currentShopCode(), ':p' => 'G-' . date('md') . '%'])->queryScalar();
		$holdNo = 'G-' . date('md') . '-' . str_pad((string)($seq + 1), 3, '0', STR_PAD_LEFT);

		$op = $this->posOperator($data['operatorNo'] ?? '');
		$db->createCommand()->update('tbl_orders', [
			'HoldFlag' => 1,
			'HoldNo' => $holdNo,
			'HoldReason' => mb_substr($reason, 0, 20),
			'HoldNote' => mb_substr(trim((string)($data['note'] ?? '')), 0, 200),
			'HoldReminderAt' => $remindMin > 0 ? date('Y-m-d H:i:s', time() + $remindMin * 60) : null,
			'Status' => '待结账',
		], 'Id = :i', [':i' => $orderId])->execute();

		// 关联桌台 → 挂单中
		$db->createCommand("UPDATE tbl_tables SET Status = '挂单中' WHERE shop_code = :c AND OrderId = :i",
			[':c' => $this->currentShopCode(), ':i' => $orderId])->execute();

		$this->writeOpLog($op ? (string)$op->employee_no : '', '挂单', (string)$order['OrderNo'],
			$holdNo . ' · ' . $reason . (trim((string)($data['note'] ?? '')) !== '' ? ' · ' . trim((string)($data['note'] ?? '')) : ''),
			'', '收银端', $op ? (string)$op->name : '');
		return $this->bossOk(['holdNo' => $holdNo], '已挂单 ' . $holdNo . '，可在订单查询·待结账取回');
	}


	/** 取回挂单：解除挂单标记，桌台恢复就餐 */
	public function actionPosOrderResume()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$orderId = (int)($data['orderId'] ?? 0);
		if ($orderId <= 0) return $this->bossFail('参数错误');

		$order = $db->createCommand('SELECT * FROM tbl_orders WHERE Id = :i AND shop_code = :c',
			[':i' => $orderId, ':c' => $this->currentShopCode()])->queryOne();
		if (!$order) return $this->bossFail('订单不存在');
		if ((int)$order['HoldFlag'] !== 1) return $this->bossFail('该订单不在挂单中');

		// 挂单靠 Status='待结账' 表达「未结账但已挂起」，而收款内核（recordPaymentCore）只接受
		// Status='进行中'。取回挂单意味着这单重新回到正常就餐流程 → 状态一并改回「进行中」，
		// 否则取回后仍无法收款（会报「订单已结束（待结账），无需重复收款」）。
		$db->createCommand()->update('tbl_orders', [
			'HoldFlag' => 0,
			'Status'   => '进行中',
		], 'Id = :i AND Status = :st', [':i' => $orderId, ':st' => '待结账'])->execute();
		$db->createCommand("UPDATE tbl_tables SET Status = '就餐中' WHERE shop_code = :c AND OrderId = :i AND Status = '挂单中'",
			[':c' => $this->currentShopCode(), ':i' => $orderId])->execute();

		$op = $this->posOperator($data['operatorNo'] ?? '');
		$this->writeOpLog($op ? (string)$op->employee_no : '', '取回挂单', (string)$order['OrderNo'],
			(string)$order['HoldNo'], '', '收银端', $op ? (string)$op->name : '');
		return $this->bossOk(['orderNo' => (string)$order['OrderNo']], '已取回挂单');
	}


	/** 导出：按当前筛选导出（上限 2000 行），前端拼 CSV 交 C# 落盘 */
	public function actionPosOrderExport()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$where = $this->posOrderWhere($data, $params);
		if (trim((string)($data['status'] ?? '')) === '') $where[] = "o.Status <> '已作废'";
		$w = ' WHERE ' . implode(' AND ', $where);
		$rows = $db->createCommand('SELECT o.* FROM tbl_orders o' . $w . ' ORDER BY o.Id DESC LIMIT 2000', $params)->queryAll();
		$out = [];
		foreach ($rows as $r) $out[] = $this->posOrderRow($r);
		return $this->bossOk(['count' => count($out), 'rows' => $out]);
	}


    public function actionOrderlist(){
	//  [{"name": "水煮牛肉","price": "18.2","qty": "3"},{"name": "水煮牛肉","price": "18.2","qty": "3"}]
		$list = Tblorders::find()
			->where(['shop_code' => $this->currentShopCode()])
			->asArray()->all();

		foreach ($list as $k=>$row) {
			$jsonArr = json_decode($row['Dishes'], true);
			
			if($jsonArr === null){
				$jsonArr = [];
			}
			$list[$k]['Dishes'] = $jsonArr;
		}
		
		return  \yii\helpers\Json::encode(['code'=>200,'data'=>$list]);
	}

	public function actionOrdersave(){
		$model = new Tblorders();
		//print_r( \Yii::$app->request->post() );exit;


		$rawBody = \Yii::$app->request->getRawBody();
        $post = \Yii::$app->request->post();
        $get = \Yii::$app->request->getQueryParams();

		$res = \yii\helpers\Json::decode($rawBody,true);

		$model->load(   $post,'');
		$model->shop_code = $this->currentShopCode();   // 订单归属当前绑定店铺
		if( $model->save() ){
			$ret = \yii\helpers\Json::encode( ['Success'=>true,'SaleId'=>$model->Id,'Message'=>'核算成功'] );
		}else{
			$ret = \yii\helpers\Json::encode( ['Success'=>false,'SaleId'=>0,'Message'=>$model->getErrors()['Items'][0]] );
		}
		
		
        // 写入日志 @runtime/logs/app.log     
        \Yii::info([
            'action' => 'action-index',
            'GET参数' => $get,
            'POST参数' => $post,
            '原始body' => $rawBody,
            'ret' => $ret,
        ], 'request-log');
		//exit();
		return  $ret;
	}

	
	
	// 说明：旧的 tableslist / tablesave 桩方法已删除（前者不做店铺隔离、后者是半成品且路由与
	// pos-table-save 冲突——PHP 方法名大小写不敏感）。收银端桌台统一用上面的一组 action。
	/* ===================== 交接班（班次）===================== */

	/** 本机进行中的班次（一个设备同一时刻只允许一个进行中班次） */
	protected function currentOpenShift($shopCode, $machineCode)
	{
		return \Yii::$app->db->createCommand(
			'SELECT * FROM tbl_shifts WHERE shop_code = :c AND machine_code = :m AND status = :s ORDER BY id DESC LIMIT 1',
			[':c' => $shopCode, ':m' => $machineCode, ':s' => '进行中'])->queryOne();
	}


	/** 班次内现金支出合计（退菜 / 备用等） */
	protected function shiftCashOutTotal($shiftId)
	{
		return round((float)\Yii::$app->db->createCommand(
			'SELECT COALESCE(SUM(amount),0) FROM tbl_shift_cashouts WHERE shift_id = :i',
			[':i' => (int)$shiftId])->queryScalar(), 2);
	}


	/**
	 * 班次统计内核：按 [from, to) 的收款记录汇总（收款方式 / 订单概况 / 订单明细 / 菜品销量）。
	 * 口径锚定 tbl_order_payment.paid_at —— 订单表 Time 列格式混杂（"16:24" / 完整时间），不可作过滤依据。
	 * $to 传 null 表示统计到此刻。
	 */
	protected function shiftStatsCore($shopCode, $from, $to = null)
	{
		$db = \Yii::$app->db;
		$sql = 'SELECT order_id, order_no, method, amount, balance_used, change_amount, paid_at
			 FROM tbl_order_payment
			 WHERE shop_code = :c AND status = :s AND paid_at >= :f';
		$params = [':c' => $shopCode, ':s' => 'success', ':f' => $from];
		if ($to !== null) {
			$sql .= ' AND paid_at < :t';
			$params[':t'] = $to;
		}
		$sql .= ' ORDER BY paid_at ASC, id ASC';
		$pays = $db->createCommand($sql, $params)->queryAll();

		$map = ['scan' => 0.0, 'cash' => 0.0, 'card' => 0.0, 'member' => 0.0, 'group' => 0.0, 'refund' => 0.0];
		$methodKey = [
			'扫码支付' => 'scan', '微信支付' => 'scan', '支付宝' => 'scan', '微信/支付宝' => 'scan',
			'现金' => 'cash', '银行卡' => 'card', '会员余额' => 'member', '团购券核销' => 'group',
		];
		$byOrder = [];   // order_no => ['amt' => 实收合计, 'methods' => [], 'time' => 首笔收款时间]
		foreach ($pays as $p) {
			$key = $methodKey[(string)$p['method']] ?? 'scan';
			// 本笔实收 = 收款金额 − 找零 + 会员余额抵扣
			$got = round((float)$p['amount'] + (float)$p['balance_used'], 2);
			$map[$key] = round($map[$key] + $got, 2);

			$ono = (string)$p['order_no'];
			if (!isset($byOrder[$ono])) {
				$byOrder[$ono] = ['amt' => 0.0, 'methods' => [], 'time' => (string)$p['paid_at']];
			}
			$byOrder[$ono]['amt'] = round($byOrder[$ono]['amt'] + $got, 2);
			if ($got > 0.001 && !in_array((string)$p['method'], $byOrder[$ono]['methods'], true)) {
				$byOrder[$ono]['methods'][] = (string)$p['method'];
			}
		}

		// ---- 区间内有收款记录的订单 ----
		$done = 0; $pending = 0; $disc = 0.0;
		$orderRows = [];
		if ($byOrder) {
			$in = [];
			foreach (array_keys($byOrder) as $i => $no) $in[":o$i"] = $no;
			$rows = $db->createCommand(
				'SELECT Id, OrderNo, TableNo, Status, Time, PromoAmount, MemberDiscount, CouponDiscount
				 FROM tbl_orders WHERE shop_code = :c AND OrderNo IN (' . implode(',', array_keys($in)) . ')',
				array_merge([':c' => $shopCode], $in))->queryAll();
			foreach ($rows as $o) {
				$ono = (string)$o['OrderNo'];
				$orderRows[$ono] = $o;
				if ((string)$o['Status'] === '已结账') {
					$done++;
					$disc = round($disc + (float)$o['PromoAmount'] + (float)$o['MemberDiscount'] + (float)$o['CouponDiscount'], 2);
				} else {
					$pending++;   // 有收款但尚未结清（AA 分笔进行中等）
				}
			}
		}

		$total = round(array_sum($map), 2);   // refund 在 map 里为负数，自动冲减

		// ---- 订单明细（按首笔收款时间排序） ----
		$details = [];
		foreach ($byOrder as $ono => $info) {
			$o = $orderRows[$ono] ?? null;
			$details[] = [
				'orderNo'   => $ono,
				'tableNo'   => (string)($o['TableNo'] ?? ''),
				'time'      => mb_substr($info['time'], 11, 5),
				'payMethod' => implode('/', $info['methods']),
				'amount'    => $info['amt'],
				'settled'   => $o !== null && (string)$o['Status'] === '已结账',
			];
		}
		usort($details, function ($a, $b) { return strcmp($a['time'], $b['time']); });

		// ---- 菜品销量汇总（区间内已结账订单） ----
		$sold = [];
		$doneIds = [];
		foreach ($orderRows as $ono => $o) {
			if ((string)$o['Status'] === '已结账') $doneIds[] = (int)$o['Id'];
		}
		if ($doneIds) {
			$in = [];
			foreach ($doneIds as $i => $id) $in[":d$i"] = $id;
			$rows = $db->createCommand(
				'SELECT product_name AS name, SUM(qty) AS qty, SUM(price * qty) AS amount
				 FROM tbl_order_items
				 WHERE shop_code = :c AND order_id IN (' . implode(',', array_keys($in)) . ')
				 GROUP BY product_name ORDER BY qty DESC, amount DESC',
				array_merge([':c' => $shopCode], $in))->queryAll();
			foreach ($rows as $r) {
				$sold[] = [
					'name'   => (string)$r['name'],
					'qty'    => round((float)$r['qty'], 2),
					'amount' => round((float)$r['amount'], 2),
				];
			}
		}

		return [
			'payments' => $map,
			'done'     => $done,
			'pending'  => $pending,
			'discount' => $disc,
			'total'    => $total,
			'details'  => $details,
			'sold'     => $sold,
		];
	}


	/**
	 * 交接班 · 日结：有进行中班次 → 统计本班次（opened_at 至今）；无 → 回退今日（兼容未开班场景）。
	 * Scope 字段告诉前端当前口径是 shift（本班次）还是 today（今日）。
	 */
	public  function  actionShiftsummary(){
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$shopCode = $this->currentShopCode();
		$shift = $this->currentOpenShift($shopCode, $this->machineCode());
		$from = $shift ? (string)$shift['opened_at'] : date('Y-m-d 00:00:00');

		$st = $this->shiftStatsCore($shopCode, $from);
		$openingCash = $shift ? round((float)$shift['opening_cash'], 2) : 0.0;
		$cashOut = $shift ? $this->shiftCashOutTotal((int)$shift['id']) : 0.0;
		$cashIncome = $st['payments']['cash'];

		return ['code' => 200, 'data' => [
			'Payments'      => $st['payments'],
			'DoneCount'     => $st['done'],
			'RefundCount'   => 0,          // 退款流程未上线，暂无数据源
			'PendingCount'  => $st['pending'],
			'DiscountTotal' => $st['discount'],
			'TotalAmount'   => $st['total'],
			'OpeningCash'   => $openingCash,
			'CashIncome'    => $cashIncome,
			'CashExpense'   => $cashOut,
			'ExpectedCash'  => round($openingCash + $cashIncome - $cashOut, 2),
			'Details'       => $st['details'],
			'Sold'          => $st['sold'],
			'Scope'         => $shift ? 'shift' : 'today',
			'Shift'         => $shift ? [
				'id'          => (int)$shift['id'],
				'shiftNo'     => (string)$shift['shift_no'],
				'cashierNo'   => (string)$shift['cashier_no'],
				'cashierName' => (string)$shift['cashier_name'],
				'openedAt'    => (string)$shift['opened_at'],
				'openingCash' => $openingCash,
				'cashOut'     => $cashOut,
				'status'      => (string)$shift['status'],
			] : null,
		]];
	}


	/** 开班：录入备用金，建立本机班次（已有进行中班次则拒绝） */
	public  function  actionShiftopen(){
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();
		$mc = $this->machineCode();
		$openingCash = round(max(0, (float)($data['openingCash'] ?? 0)), 2);
		$operatorNo = trim((string)($data['operatorNo'] ?? ''));

		$exist = $this->currentOpenShift($shopCode, $mc);
		if ($exist) {
			return ['success' => false, 'message' => '本机已有进行中的班次（' . $exist['cashier_name'] . ' '
				. mb_substr((string)$exist['opened_at'], 11, 5) . ' 开班），请先交班'];
		}
		if ($openingCash > 99999) return ['success' => false, 'message' => '备用金金额过大，请核对'];

		$cashier = $operatorNo !== '' ? $this->findCashier($operatorNo) : null;
		$name = $cashier ? (string)$cashier->name : trim((string)($data['operatorName'] ?? ''));
		$shiftNo = 'S' . date('YmdHis');
		$now = date('Y-m-d H:i:s');

		\Yii::$app->db->createCommand()->insert('tbl_shifts', [
			'shop_code'    => $shopCode,
			'shift_no'     => $shiftNo,
			'cashier_no'   => $operatorNo,
			'cashier_name' => $name,
			'machine_code' => $mc,
			'opened_at'    => $now,
			'opening_cash' => $openingCash,
			'status'       => '进行中',
			'created_at'   => $now,
			'updated_at'   => $now,
		])->execute();
		$id = (int)\Yii::$app->db->getLastInsertID();

		$this->writeOpLog($operatorNo, '开班', $shiftNo, '备用金 ¥' . number_format($openingCash, 2));

		return ['success' => true, 'message' => '', 'data' => [
			'id' => $id, 'shiftNo' => $shiftNo, 'cashierName' => $name,
			'openedAt' => $now, 'openingCash' => $openingCash,
		]];
	}


	/** 当前班次（页面初始化用：有无进行中班次 + 班次基本信息） */
	public  function  actionShiftcurrent(){
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$shopCode = $this->currentShopCode();
		$shift = $this->currentOpenShift($shopCode, $this->machineCode());
		if (!$shift) {
			return ['code' => 200, 'data' => ['active' => false, 'shift' => null]];
		}
		return ['code' => 200, 'data' => ['active' => true, 'shift' => [
			'id'          => (int)$shift['id'],
			'shiftNo'     => (string)$shift['shift_no'],
			'cashierNo'   => (string)$shift['cashier_no'],
			'cashierName' => (string)$shift['cashier_name'],
			'openedAt'    => (string)$shift['opened_at'],
			'openingCash' => round((float)$shift['opening_cash'], 2),
			'cashOut'     => $this->shiftCashOutTotal((int)$shift['id']),
		]]];
	}


	/** 记一笔现金支出（退菜 / 备用），交班时计入应有现金 */
	public  function  actionShiftcashout(){
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();
		$shift = $this->currentOpenShift($shopCode, $this->machineCode());
		if (!$shift) return ['success' => false, 'message' => '当前没有进行中的班次，请先开班'];

		$amount = round((float)($data['amount'] ?? 0), 2);
		$reason = mb_substr(trim((string)($data['reason'] ?? '')), 0, 100);
		$operatorNo = trim((string)($data['operatorNo'] ?? ''));
		if ($amount <= 0) return ['success' => false, 'message' => '请输入大于 0 的支出金额'];
		if ($amount > 99999) return ['success' => false, 'message' => '支出金额过大，请核对'];
		if ($reason === '') $reason = '其他';

		$cashier = $operatorNo !== '' ? $this->findCashier($operatorNo) : null;
		$name = $cashier ? (string)$cashier->name : (string)($data['operatorName'] ?? '');
		$now = date('Y-m-d H:i:s');

		\Yii::$app->db->createCommand()->insert('tbl_shift_cashouts', [
			'shop_code'     => $shopCode,
			'shift_id'      => (int)$shift['id'],
			'amount'        => $amount,
			'reason'        => $reason,
			'operator_no'   => $operatorNo,
			'operator_name' => $name,
			'created_at'    => $now,
		])->execute();

		$this->writeOpLog($operatorNo, '现金支出', (string)$shift['shift_no'], $reason . ' ¥' . number_format($amount, 2));

		return ['success' => true, 'message' => '', 'data' => [
			'amount'  => $amount,
			'reason'  => $reason,
			'cashOut' => $this->shiftCashOutTotal((int)$shift['id']),
		]];
	}


	/** 确认交班：落库班次记录（汇总 + 明细快照 + 实点现金 + 差额），此后该班次不可再收款 */
	public  function  actionShiftconfirm(){
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();
		$db = \Yii::$app->db;
		$operatorNo = trim((string)($data['operatorNo'] ?? ''));
		$actualCash = round(max(0, (float)($data['actualCash'] ?? 0)), 2);
		$remark = mb_substr(trim((string)($data['remark'] ?? '')), 0, 200);

		$shift = $this->currentOpenShift($shopCode, $this->machineCode());
		if (!$shift) return ['success' => false, 'message' => '当前没有进行中的班次'];

		$cashier = $operatorNo !== '' ? $this->findCashier($operatorNo) : null;
		$byName = $cashier ? (string)$cashier->name : (string)($data['operatorName'] ?? '');

		$st = $this->shiftStatsCore($shopCode, (string)$shift['opened_at']);
		$openingCash = round((float)$shift['opening_cash'], 2);
		$cashOut = $this->shiftCashOutTotal((int)$shift['id']);
		$cashIncome = $st['payments']['cash'];
		$expected = round($openingCash + $cashIncome - $cashOut, 2);
		$diff = round($actualCash - $expected, 2);
		$now = date('Y-m-d H:i:s');

		$db->createCommand()->update('tbl_shifts', [
			'closed_at'      => $now,
			'closed_by_no'   => $operatorNo,
			'closed_by_name' => $byName,
			'cash_income'    => $cashIncome,
			'cash_expense'   => $cashOut,
			'expected_cash'  => $expected,
			'actual_cash'    => $actualCash,
			'diff_cash'      => $diff,
			'done_count'     => $st['done'],
			'refund_count'   => 0,
			'pending_count'  => $st['pending'],
			'discount_total' => $st['discount'],
			'total_amount'   => $st['total'],
			'payments'       => json_encode($st['payments'], JSON_UNESCAPED_UNICODE),
			'snapshot'       => json_encode(['details' => $st['details'], 'sold' => $st['sold']], JSON_UNESCAPED_UNICODE),
			'status'         => '已交班',
			'remark'         => $remark,
			'updated_at'     => $now,
		], ['id' => (int)$shift['id'], 'shop_code' => $shopCode])->execute();

		$this->writeOpLog($operatorNo, '交班', (string)$shift['shift_no'],
			'本班实收 ¥' . number_format($st['total'], 2) . '，实点现金 ¥' . number_format($actualCash, 2)
			. '，应有现金 ¥' . number_format($expected, 2) . '，差额 ' . ($diff >= 0 ? '+' : '') . number_format($diff, 2));

		return ['success' => true, 'message' => '', 'data' => [
			'id'            => (int)$shift['id'],
			'shiftNo'       => (string)$shift['shift_no'],
			'totalAmount'   => $st['total'],
			'openingCash'   => $openingCash,
			'cashIncome'    => $cashIncome,
			'cashExpense'   => $cashOut,
			'expectedCash'  => $expected,
			'actualCash'    => $actualCash,
			'diffCash'      => $diff,
			'doneCount'     => $st['done'],
			'pendingCount'  => $st['pending'],
			'discountTotal' => $st['discount'],
		]];
	}

	public  function  actionMemberslist(){
		 \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$shopCode = $this->currentShopCode();
		// 会员页加载：券懒过期 + 生日扫发（当天生日的会员自动领生日券）。
		// 两者都是可选副作用：券表/规则异常时不能让会员列表 500。
		try {
			$this->couponExpireSweep($shopCode);
			$this->birthdayCouponSweep($shopCode);
		} catch (\Throwable $e) {
			\Yii::warning('memberslist coupon sweep failed: ' . $e->getMessage(), __METHOD__);
		}

        $members = \app\models\TblMembers::find()
            ->where(['shop_code' => $shopCode])
            ->all();
        // 等级徽章色映射
        $colorMap = [];
        foreach (\Yii::$app->db->createCommand(
            'SELECT name, badge_color FROM tbl_member_level WHERE shop_code = :c',
            [':c' => $this->currentShopCode()])->queryAll() as $lr) {
            $colorMap[(string)$lr['name']] = (string)$lr['badge_color'];
        }
        $result = [];

        foreach ($members as $m) {
            $logs = \app\models\TblMemberLogs::find()
                ->where(['member_id' => $m->id])
                ->orderBy(['created_at' => SORT_DESC])
                ->limit(10)
                ->all();

            $logList = [];
            foreach ($logs as $l) {
                $logList[] = [
                    'Id' => $l->id,
                    'Type' => $l->type,
                    'Title' => $l->title,
                    'Amount' => (float)$l->amount,
                    'PayMethod' => $l->pay_method,
                    'PointsChange' => (int)$l->points_change,
                    'CreatedAt' => date('Y-m-d H:i', strtotime($l->created_at)),
                ];
            }

            $result[] = [
                'Id' => $m->id,
                'CardNo' => $m->card_no,
                'Name' => $m->name,
                'Phone' => $m->phone,
                'Level' => $m->level,
                'Gender' => (string)$m->gender,
                'Birthday' => $m->birthday ? date('Y-m-d', strtotime($m->birthday)) : '',
                'Balance' => (float)$m->balance,
                'GiftBalance' => round((float)$m->gift_balance, 2),
                'RechargeTotal' => round((float)$m->recharge_total, 2),
                'GiftTotal' => round((float)$m->gift_total, 2),
                'Points' => (int)$m->points,
                'TotalConsume' => (float)$m->total_consume,
                'ConsumeCount' => (int)$m->consume_count,
                'CardCount' => (int)$m->card_count,
                'Status' => (string)$m->status,
                'LevelColor' => $colorMap[(string)$m->level] ?? '#6b7280',
                'JoinedAt' => $m->joined_at,
                'CardType' => '储值卡',
                'Logs' => $logList,
            ];
        }

        return ['code' => 200, 'data' => $result];
	}

	/**
	 * 营业报表（收银机端·设计稿09）
	 * 口径：实收 = Σ(收款额 − 找零 + 储值抵扣)，锚定 tbl_order_payment.paid_at，
	 *       已退单订单不计入营业额（导出明细中单独标注）。与订单页/交班口径一致，可对账。
	 * 入参：range=today|week|month|lastmonth|custom，custom 需 from/to（Y-m-d）
	 */
	public function actionReportsummary()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$raw = json_decode(\Yii::$app->request->getRawBody() ?: '[]', true) ?: [];
		$range = isset($raw['range']) ? (string)$raw['range'] : 'today';
		$from  = isset($raw['from']) ? (string)$raw['from'] : '';
		$to    = isset($raw['to']) ? (string)$raw['to'] : '';

		$now = time();
		switch ($range) {
			case 'week':
				$s = strtotime('monday this week 00:00:00'); $e = $now; $label = '本周'; break;
			case 'month':
				$s = strtotime(date('Y-m-01 00:00:00')); $e = $now; $label = '本月'; break;
			case 'lastmonth':
				$s = strtotime(date('Y-m-01 00:00:00', strtotime('-1 month')));
				$e = strtotime(date('Y-m-t 23:59:59', strtotime('-1 month'))); $label = '上月'; break;
			case 'custom':
				if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
					return ['code' => 400, 'message' => '自定义日期格式不正确'];
				}
				if (strtotime($from) > strtotime($to)) { $tmp = $from; $from = $to; $to = $tmp; }
				$s = strtotime($from . ' 00:00:00');
				$e = min(strtotime($to . ' 23:59:59'), $now);
				$label = $from === $to ? $from : $from . ' ~ ' . $to;
				break;
			default:
				$range = 'today';
				$s = strtotime(date('Y-m-d 08:00:00')); $e = $now; $label = '今日';
		}
		$len = max(1, $e - $s);
		// 上一周期（等长前移）；今日另有上周同日
		$ps = $s - $len; $pe = $s - 1;
		$ws = $s - 86400 * 7; $we = $e - 86400 * 7;

		$cur  = $this->reportStats($s, $e);
		$prev = $this->reportStats($ps, $pe);
		$week = $range === 'today' ? $this->reportStats($ws, $we) : null;

		// 趋势：今日按小时（08:00–22:00），其余按日
		if ($range === 'today') {
			$rows = \Yii::$app->db->createCommand(
				"SELECT DATE_FORMAT(p.paid_at, '%H:00') h, ROUND(SUM(p.amount + p.balance_used), 2) amt
				 FROM tbl_order_payment p JOIN tbl_orders o ON o.Id = p.order_id
				 WHERE p.status='success' AND p.shop_code=:shop AND o.Status<>'已退单'
				   AND p.paid_at BETWEEN :s AND :e GROUP BY h",
				[':shop' => $this->currentShopCode(), ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e)]
			)->queryAll();
			$map = [];
			foreach ($rows as $r) $map[$r['h']] = (float)$r['amt'];
			foreach ($this->reportRefundByTime($this->currentShopCode(), $s, $e, '%H:00') as $k => $v) {
				$map[$k] = round(($map[$k] ?? 0) - $v, 2);
			}
			$hourly = [];
			for ($h = 8; $h <= 22; $h++) {
				$key = str_pad($h, 2, '0', STR_PAD_LEFT) . ':00';
				$hourly[] = ['Hour' => $key, 'Amount' => max(0, $map[$key] ?? 0.0)];
			}
			$granularity = 'hour';
		} else {
			$rows = \Yii::$app->db->createCommand(
				"SELECT DATE_FORMAT(p.paid_at, '%m-%d') d, ROUND(SUM(p.amount + p.balance_used), 2) amt
				 FROM tbl_order_payment p JOIN tbl_orders o ON o.Id = p.order_id
				 WHERE p.status='success' AND p.shop_code=:shop AND o.Status<>'已退单'
				   AND p.paid_at BETWEEN :s AND :e GROUP BY d",
				[':shop' => $this->currentShopCode(), ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e)]
			)->queryAll();
			$map = [];
			foreach ($rows as $r) $map[$r['d']] = (float)$r['amt'];
			foreach ($this->reportRefundByTime($this->currentShopCode(), $s, $e, '%m-%d') as $k => $v) {
				$map[$k] = round(($map[$k] ?? 0) - $v, 2);
			}
			$hourly = [];
			for ($t = $s; $t <= $e; $t += 86400) {
				$key = date('m-d', $t);
				$hourly[] = ['Hour' => $key, 'Amount' => max(0, $map[$key] ?? 0.0)];
			}
			$granularity = 'day';
		}

		// 支付方式构成：SalesPayments（原销售渠道）/ RefundPayments（退款资金方式）/ NetPayments（允许负值）
		$shopCode = $this->currentShopCode();
		$salesPayments = $this->reportSalesPayments($shopCode, $s, $e);
		$refundPayments = $this->reportRefundChannels($shopCode, $s, $e);
		$netPayments = $this->reportNetPayments($salesPayments, $refundPayments);
		$refundByFundMode = $this->reportRefundByFundMode($shopCode, $s, $e);
		$refundByFundModeCounts = $this->reportRefundByFundModeCounts($shopCode, $s, $e);

		// 菜品销量 TOP5（已收款的订单）
		$top = \Yii::$app->db->createCommand(
			"SELECT i.product_name name,
			        SUM(GREATEST(i.qty - i.return_qty - i.refunded_qty, 0)) qty,
			        ROUND(SUM(GREATEST(i.qty - i.return_qty - i.refunded_qty, 0) * i.price), 2) amt
			 FROM tbl_order_items i
			 INNER JOIN tbl_orders o ON o.Id = i.order_id
			 WHERE o.shop_code=:shop AND o.Status = '已结账'
			   AND EXISTS (SELECT 1 FROM tbl_order_payment p WHERE p.order_id = o.Id AND p.status='success' AND p.paid_at BETWEEN :s AND :e)
			 GROUP BY i.product_name ORDER BY qty DESC LIMIT 5",
			[':shop' => $this->currentShopCode(), ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e)]
		)->queryAll();
		$topList = [];
		foreach ($top as $p) {
			$topList[] = ['Name' => (string)$p['name'], 'Qty' => (int)$p['qty'], 'Amount' => (float)$p['amt']];
		}

		// 高峰时段：今日找午市贡献；其余找贡献最高的自然日
		$peakText = '';
		if ($range === 'today') {
			$lunch = 0.0;
			foreach ($hourly as $pt) {
				if ((int)substr($pt['Hour'], 0, 2) >= 11 && (int)substr($pt['Hour'], 0, 2) <= 13) $lunch += $pt['Amount'];
			}
			if ($cur['revenue'] > 0.005) {
				$peakText = '午市 11:00–14:00 贡献 ¥' . number_format($lunch, 2) . '，占当前营业额 ' . round($lunch / $cur['revenue'] * 100, 1) . '%';
			}
		} else {
			$best = null;
			foreach ($hourly as $pt) { if ($best === null || $pt['Amount'] > $best['Amount']) $best = $pt; }
			if ($best && $best['Amount'] > 0 && $cur['revenue'] > 0.005) {
				$peakText = '最高单日 ' . $best['Hour'] . ' 贡献 ¥' . number_format($best['Amount'], 2) . '，占比 ' . round($best['Amount'] / $cur['revenue'] * 100, 1) . '%';
			}
		}

		return [
			'code' => 200,
			'data' => [
				'Range' => ['Label' => $label, 'Start' => date('Y-m-d H:i', $s), 'End' => date('Y-m-d H:i', $e)],
				'Stats' => [
					'Revenue' => $cur['revenue'],
					'Orders' => $cur['orders'],
					'AvgPrice' => $cur['avg'],
					'TableOrders' => $cur['tableOrders'],
					'QuickOrders' => $cur['quickOrders'],
					'TableRevenue' => $cur['tableRevenue'],
					'QuickRevenue' => $cur['quickRevenue'],
					'Turnover' => $cur['turnover'],
					'DineIn' => $cur['tableOrders'],
					'Takeaway' => $cur['quickOrders'],
					'LunchTurnover' => $cur['lunchTurnover'],
					'RevPrev' => $prev['revenue'],
					'RevPrevWeek' => $week ? $week['revenue'] : null,
					'AvgPrev' => $prev['avg'],
					'TurnoverPrev' => $prev['turnover'],
				],
				'Granularity' => $granularity,
				'Hourly' => $hourly,
				// Payments 保留为 NetPayments 的兼容别名；三分项并列返回，禁止逐渠道 max(0)。
				'Payments' => $netPayments,
				'SalesPayments' => $salesPayments,
				'RefundPayments' => $refundPayments,
				'NetPayments' => $netPayments,
				'RefundByFundMode' => $refundByFundMode,
				'RefundByFundModeCounts' => $refundByFundModeCounts,
				'TopProducts' => $topList,
				'PeakText' => $peakText,
			],
		];
	}


	/** 部分退款：订单仍为已结账，报表必须从原支付净额中扣除；整单已退单由原查询排除。 */
	private function reportRefundTotals($shop, $s, $e)
	{
		$row = \Yii::$app->db->createCommand(
			"SELECT COALESCE(SUM(rf.amount),0) total,
			        COALESCE(SUM(CASE WHEN COALESCE(TRIM(o.TableNo),'') <> '' THEN rf.amount ELSE 0 END),0) table_refund,
			        COALESCE(SUM(CASE WHEN COALESCE(TRIM(o.TableNo),'') = '' THEN rf.amount ELSE 0 END),0) quick_refund
			   FROM tbl_order_refunds rf
			   JOIN tbl_orders o ON o.Id = rf.order_id
			  WHERE rf.shop_code = :shop AND rf.status = '已退款' AND o.Status = '已结账'
			    AND EXISTS (SELECT 1 FROM tbl_order_payment p WHERE p.order_id = o.Id
			                 AND p.status = 'success' AND p.paid_at BETWEEN :s AND :e)",
			[':shop' => $shop, ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e)]
		)->queryOne() ?: [];
		return [
			'total' => round((float)($row['total'] ?? 0), 2),
			'table' => round((float)($row['table_refund'] ?? 0), 2),
			'quick' => round((float)($row['quick_refund'] ?? 0), 2),
		];
	}

	/** 部分退款按订单首笔支付时间分摊到日/小时，供趋势图扣减。 */
	private function reportRefundByTime($shop, $s, $e, $format)
	{
		$rows = \Yii::$app->db->createCommand(
			"SELECT x.k, ROUND(SUM(x.amount),2) amt FROM (
			   SELECT rf.id, rf.amount, DATE_FORMAT(MIN(p.paid_at), :fmt) k
			     FROM tbl_order_refunds rf
			     JOIN tbl_orders o ON o.Id = rf.order_id
			     JOIN tbl_order_payment p ON p.order_id = o.Id AND p.status = 'success'
			    WHERE rf.shop_code = :shop AND rf.status = '已退款' AND o.Status = '已结账'
			      AND p.paid_at BETWEEN :s AND :e
			    GROUP BY rf.id
			 ) x GROUP BY x.k",
			[':shop' => $shop, ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e),
			 ':fmt' => $format]
		)->queryAll();
		$out = [];
		foreach ($rows as $r) $out[(string)$r['k']] = round((float)$r['amt'], 2);
		return $out;
	}

	/** 原销售渠道的收款构成（不含已退单；不做退款冲减）。 */
	private function reportSalesPayments($shop, $s, $e): array
	{
		$out = ['scan' => 0.0, 'cash' => 0.0, 'card' => 0.0, 'member' => 0.0, 'group' => 0.0];
		foreach (\Yii::$app->db->createCommand(
			"SELECT p.method m, ROUND(SUM(p.amount + p.balance_used),2) amt
			   FROM tbl_order_payment p JOIN tbl_orders o ON o.Id = p.order_id
			  WHERE p.status='success' AND p.shop_code=:shop AND o.Status<>'已退单'
			    AND p.paid_at BETWEEN :s AND :e
			  GROUP BY p.method",
			[':shop' => $shop, ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e)]
		)->queryAll() as $r) {
			$key = $this->reportPayKey((string)$r['m']);
			$out[$key] = round(($out[$key] ?? 0.0) + (float)$r['amt'], 2);
		}
		return $out;
	}

	/** 净支付构成 = 原销售渠道 - 退款资金渠道；允许负数（扫码收款、现金退款是正常路径）。 */
	private function reportNetPayments(array $sales, array $refunds): array
	{
		$out = [];
		foreach (['scan', 'cash', 'card', 'member', 'group'] as $key) {
			$out[$key] = round((float)($sales[$key] ?? 0) - (float)($refunds[$key] ?? 0), 2);
		}
		return $out;
	}

	/** 退款按资金方式汇总（部分+全额；供现金交班；不参与 Sales/Net 的订单净额）。 */
	private function reportRefundByFundMode($shop, $s, $e): array
	{
		$out = ['cash' => 0.0, 'member' => 0.0, 'origin' => 0.0];
		foreach ($this->reportRefundByFundModeRows($shop, $s, $e) as $r) {
			$out[$r['key']] = round($out[$r['key']] + (float)$r['amt'], 2);
		}
		return $out;
	}

	/** 退款资金方式笔数（部分+全额；与退款资金方式金额同口径）。 */
	private function reportRefundByFundModeCounts($shop, $s, $e): array
	{
		$out = ['cash' => 0, 'member' => 0, 'origin' => 0];
		foreach ($this->reportRefundByFundModeRows($shop, $s, $e) as $r) {
			$out[$r['key']] += (int)$r['n'];
		}
		return $out;
	}

	/** fund_mode 行：cash / member(余额) / origin(历史原路退回)。 */
	private function reportRefundByFundModeRows($shop, $s, $e): array
	{
		$rows = \Yii::$app->db->createCommand(
			"SELECT rf.fund_mode m, COUNT(*) n, ROUND(SUM(rf.amount),2) amt
			   FROM tbl_order_refunds rf JOIN tbl_orders o ON o.Id = rf.order_id
			  WHERE rf.shop_code=:shop AND rf.status='已退款'
			    AND EXISTS (SELECT 1 FROM tbl_order_payment p
			                 WHERE p.order_id=o.Id AND p.status='success'
			                   AND p.paid_at BETWEEN :s AND :e)
			  GROUP BY rf.fund_mode",
			[':shop' => $shop, ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e)]
		)->queryAll();
		$out = [];
		foreach ($rows as $r) {
			$mode = (string)$r['m'];
			$key = $mode === 'balance' ? 'member' : ($mode === 'cash' ? 'cash' : 'origin');
			if (!isset($out[$key])) $out[$key] = ['key' => $key, 'n' => 0, 'amt' => 0.0];
			$out[$key]['n'] += (int)$r['n'];
			$out[$key]['amt'] += (float)$r['amt'];
		}
		return array_values($out);
	}

	/** 渠道退款金额/笔数：origin 按原支付通道分摊；每个受影响渠道各计 1 笔（混合退款不会出现有金额无笔数）。 */
	private function reportRefundChannelBreakdown($shop, $s, $e): array
	{
		$refunds = \Yii::$app->db->createCommand(
			"SELECT rf.id, rf.order_id, rf.amount, rf.fund_mode
			   FROM tbl_order_refunds rf JOIN tbl_orders o ON o.Id = rf.order_id
			  WHERE rf.shop_code = :shop AND rf.status = '已退款' AND o.Status = '已结账'
			    AND EXISTS (SELECT 1 FROM tbl_order_payment p WHERE p.order_id = o.Id
			                 AND p.status = 'success' AND p.paid_at BETWEEN :s AND :e)",
			[':shop' => $shop, ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e)]
		)->queryAll();
		$amounts = ['scan' => 0.0, 'cash' => 0.0, 'card' => 0.0, 'member' => 0.0, 'group' => 0.0];
		$counts = ['scan' => 0, 'cash' => 0, 'card' => 0, 'member' => 0, 'group' => 0];
		if (!$refunds) return ['amounts' => $amounts, 'counts' => $counts];

		$ids = array_values(array_unique(array_map('intval', array_column($refunds, 'order_id'))));
		$ph = [];
		$bind = [':shop' => $shop, ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e)];
		foreach ($ids as $i => $id) {
			$ph[] = ':o' . $i;
			$bind[':o' . $i] = $id;
		}
		$payments = [];
		foreach (\Yii::$app->db->createCommand(
			"SELECT order_id, method, SUM(amount + balance_used) amt
			   FROM tbl_order_payment
			  WHERE shop_code = :shop AND status = 'success' AND paid_at BETWEEN :s AND :e
			    AND order_id IN (" . implode(',', $ph) . ")
			  GROUP BY order_id, method", $bind)->queryAll() as $p) {
			$payments[(int)$p['order_id']][(string)$p['method']] = round((float)$p['amt'], 2);
		}

		foreach ($refunds as $rf) {
			$cents = (int)round((float)$rf['amount'] * 100);
			if ($cents <= 0) continue;
			$mode = (string)$rf['fund_mode'];
			if ($mode === 'balance') { $amounts['member'] += $cents; $counts['member']++; continue; }
			if ($mode === 'cash') { $amounts['cash'] += $cents; $counts['cash']++; continue; }
			// origin（历史数据）：按该订单原支付通道权重分摊；无支付记录时记现金。
			$weights = [];
			foreach (($payments[(int)$rf['order_id']] ?? []) as $method => $amt) {
				$key = $this->reportPayKey($method);
				$weights[$key] = ($weights[$key] ?? 0) + (int)round($amt * 100);
			}
			if (!$weights || array_sum($weights) <= 0) { $amounts['cash'] += $cents; $counts['cash']++; continue; }
			$alloc = $this->allocateReportCents($cents, $weights);
			foreach ($alloc as $key => $part) {
				if ($part <= 0) continue;
				$amounts[$key] += $part;
				$counts[$key]++;
			}
		}
		foreach ($amounts as $k => $v) $amounts[$k] = round($v / 100, 2);
		return ['amounts' => $amounts, 'counts' => $counts];
	}

	/** 支付渠道退款金额：原路退回按历史原支付通道分摊，现金/储值按 fund_mode 直接扣减。 */
	private function reportRefundChannels($shop, $s, $e): array
	{
		return $this->reportRefundChannelBreakdown($shop, $s, $e)['amounts'];
	}

	/** 支付渠道退款笔数：与 reportRefundChannels 同口径，origin 退款至少记到实际分摊渠道，不能出现金额>0但0笔。 */
	private function reportRefundChannelCounts($shop, $s, $e): array
	{
		return $this->reportRefundChannelBreakdown($shop, $s, $e)['counts'];
	}

	private function reportPayKey($method)
	{
		switch (strtolower(trim((string)$method))) {
			case '现金': case 'cash': return 'cash';
			case '银行卡': case 'card': return 'card';
			case '会员余额': case 'member': case 'balance': return 'member';
			case '团购券核销': case 'group': case 'voucher': return 'group';
			case '扫码': case 'scan': return 'scan';
			default: return 'scan';
		}
	}

	/** 分单位最大余数法，保证渠道扣减合计等于退款金额。 */
	private function allocateReportCents($total, $weights)
	{
		$sum = array_sum($weights);
		$out = [];
		if ($sum <= 0) return $out;
		$used = 0;
		$fractions = [];
		foreach ($weights as $key => $w) {
			$exact = $total * $w / $sum;
			$floor = (int)floor($exact);
			$out[$key] = $floor;
			$used += $floor;
			$fractions[$key] = $exact - $floor;
		}
		arsort($fractions);
		foreach (array_keys($fractions) as $key) {
			if ($used >= $total) break;
			$out[$key]++;
			$used++;
		}
		return $out;
	}

	/** 区间内实收统计（不含已退单） */
	private function reportStats($s, $e)
	{
		$row = \Yii::$app->db->createCommand(
			"SELECT COUNT(DISTINCT p.order_id) orders,
					ROUND(SUM(p.amount + p.balance_used), 2) revenue,
					COUNT(DISTINCT CASE WHEN COALESCE(TRIM(o.TableNo), '') <> '' THEN p.order_id END) table_cnt,
					COUNT(DISTINCT CASE WHEN COALESCE(TRIM(o.TableNo), '') = '' THEN p.order_id END) quick_cnt,
					ROUND(SUM(CASE WHEN COALESCE(TRIM(o.TableNo), '') <> '' THEN p.amount + p.balance_used ELSE 0 END), 2) table_revenue,
					ROUND(SUM(CASE WHEN COALESCE(TRIM(o.TableNo), '') = '' THEN p.amount + p.balance_used ELSE 0 END), 2) quick_revenue,
					COUNT(DISTINCT CASE WHEN p.paid_at >= DATE_FORMAT(p.paid_at, '%Y-%m-%d 11:00:00')
						  AND p.paid_at <  DATE_FORMAT(p.paid_at, '%Y-%m-%d 14:00:00')
						  AND COALESCE(TRIM(o.TableNo), '') <> '' THEN p.order_id END) lunch_cnt
			 FROM tbl_order_payment p JOIN tbl_orders o ON o.Id = p.order_id
			 WHERE p.status='success' AND p.shop_code=:shop AND o.Status<>'已退单'
			   AND p.paid_at BETWEEN :s AND :e",
			[':shop' => $this->currentShopCode(), ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e)]
		)->queryOne();

		$tableOrders = (int)($row['table_cnt'] ?? 0);
		$quickOrders = (int)($row['quick_cnt'] ?? 0);
		// 部分退款订单仍为已结账：先从原支付净额扣除，再计算人均/桌均。
		$refund = $this->reportRefundTotals($this->currentShopCode(), $s, $e);
		$tableRevenue = round(max(0, (float)($row['table_revenue'] ?? 0) - $refund['table']), 2);
		$quickRevenue = round(max(0, (float)($row['quick_revenue'] ?? 0) - $refund['quick']), 2);
		$orders = $tableOrders + $quickOrders;
		$revenue = round($tableRevenue + $quickRevenue, 2);
		$lunchCnt = (int)($row['lunch_cnt'] ?? 0);
		$tables = (int)\Yii::$app->db->createCommand(
			"SELECT COUNT(*) FROM tbl_tables WHERE shop_code=:shop AND Enabled=1 AND Status<>'已停用'",
			[':shop' => $this->currentShopCode()]
		)->queryScalar();

		return [
			'revenue' => $revenue,
			'orders' => $orders,
			'avg' => $orders > 0 ? round($revenue / $orders, 2) : 0.0,
			'tableOrders' => $tableOrders,
			'quickOrders' => $quickOrders,
			'tableRevenue' => $tableRevenue,
			'quickRevenue' => $quickRevenue,
			'turnover' => $tables > 0 ? round($tableOrders / $tables, 1) : 0.0,
			'dineIn' => $tableOrders,
			'takeaway' => $quickOrders,
			'lunchTurnover' => $tables > 0 ? round($lunchCnt / $tables, 1) : 0.0,
		];
	}


	/**
	 * 报表导出数据（设计稿65）：汇总按日 / 订单明细 / 菜品TOP50 / 支付构成
	 * 入参：range|from+to；sections:[summary,detail,top,pay]（缺省全出）
	 */
	public function actionReportexport()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$raw = json_decode(\Yii::$app->request->getRawBody() ?: '[]', true) ?: [];
		$range = isset($raw['range']) ? (string)$raw['range'] : 'today';
		$from  = isset($raw['from']) ? (string)$raw['from'] : '';
		$to    = isset($raw['to']) ? (string)$raw['to'] : '';
		$shop  = $this->currentShopCode();

		$now = time();
		switch ($range) {
			case 'week': $s = strtotime('monday this week 00:00:00'); $e = $now; break;
			case 'month': $s = strtotime(date('Y-m-01 00:00:00')); $e = $now; break;
			case 'lastmonth':
				$s = strtotime(date('Y-m-01 00:00:00', strtotime('-1 month')));
				$e = strtotime(date('Y-m-t 23:59:59', strtotime('-1 month'))); break;
			case 'custom':
				if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
					return ['code' => 400, 'message' => '自定义日期格式不正确'];
				}
				if (strtotime($from) > strtotime($to)) { $tmp = $from; $from = $to; $to = $tmp; }
				$s = strtotime($from . ' 00:00:00');
				$e = min(strtotime($to . ' 23:59:59'), $now); break;
			default: $s = strtotime(date('Y-m-d 08:00:00')); $e = $now;
		}
		$sd = date('Y-m-d H:i:s', $s); $ed = date('Y-m-d H:i:s', $e);
		$sections = isset($raw['sections']) && is_array($raw['sections']) ? $raw['sections'] : ['summary', 'detail', 'top', 'pay'];
		$has = function ($k) use ($sections) { return in_array($k, $sections, true); };
		$out = [];

		// ① 营业额汇总（按日）
		if ($has('summary')) {
			$out['summary'] = \Yii::$app->db->createCommand(
				"SELECT DATE(p.paid_at) d, COUNT(DISTINCT p.order_id) orders,
						ROUND(SUM(p.amount + p.balance_used), 2) revenue
				 FROM tbl_order_payment p JOIN tbl_orders o ON o.Id = p.order_id
				 WHERE p.status='success' AND p.shop_code=:shop AND o.Status<>'已退单'
				   AND p.paid_at BETWEEN :s AND :e
				 GROUP BY d ORDER BY d",
				[':shop' => $shop, ':s' => $sd, ':e' => $ed]
			)->queryAll();
			$refundDay = $this->reportRefundByTime($shop, $s, $e, '%Y-%m-%d');
			foreach ($out['summary'] as &$row) {
				$row['revenue'] = round(max(0, (float)$row['revenue'] - ($refundDay[(string)$row['d']] ?? 0)), 2);
			}
			unset($row);
		}

		// ② 订单明细（逐单，最多 5000 行）
		if ($has('detail')) {
			$out['detail'] = \Yii::$app->db->createCommand(
				"SELECT o.Time t, o.OrderNo no, o.TableNo tbl, o.Status st, o.PayMethod pm,
						o.Cashier cashier, ROUND(o.RefundAmount, 2) refund,
						ROUND(GREATEST((SELECT SUM(p.amount + p.balance_used)
							   FROM tbl_order_payment p WHERE p.order_id = o.Id AND p.status='success') - o.RefundAmount, 0), 2) received
				 FROM tbl_orders o
				 WHERE o.shop_code=:shop
				   AND EXISTS (SELECT 1 FROM tbl_order_payment p WHERE p.order_id = o.Id AND p.status='success' AND p.paid_at BETWEEN :s AND :e)
				 ORDER BY o.Time DESC LIMIT 5000",
				[':shop' => $shop, ':s' => $sd, ':e' => $ed]
			)->queryAll();
		}

		// ③ 菜品销量排行 TOP50
		if ($has('top')) {
			$out['top'] = \Yii::$app->db->createCommand(
				"SELECT i.product_name name,
				        SUM(GREATEST(i.qty - i.return_qty - i.refunded_qty, 0)) qty,
				        ROUND(SUM(GREATEST(i.qty - i.return_qty - i.refunded_qty, 0) * i.price), 2) amt
				 FROM tbl_order_items i
				 INNER JOIN tbl_orders o ON o.Id = i.order_id
				 WHERE o.shop_code=:shop AND o.Status IN ('已结账','已退单')
				   AND EXISTS (SELECT 1 FROM tbl_order_payment p WHERE p.order_id = o.Id AND p.status='success' AND p.paid_at BETWEEN :s AND :e)
				 GROUP BY i.product_name ORDER BY qty DESC LIMIT 50",
				[':shop' => $shop, ':s' => $sd, ':e' => $ed]
			)->queryAll();
		}

		// ④ 支付方式构成：SalesPayments / RefundPayments / NetPayments（净额允许负值）
		if ($has('pay')) {
			$salesRows = \Yii::$app->db->createCommand(
				"SELECT p.method m, COUNT(*) cnt, ROUND(SUM(p.amount + p.balance_used), 2) amt
				 FROM tbl_order_payment p JOIN tbl_orders o ON o.Id = p.order_id
				 WHERE p.status='success' AND p.shop_code=:shop AND o.Status<>'已退单'
				   AND p.paid_at BETWEEN :s AND :e
				 GROUP BY m",
				[':shop' => $shop, ':s' => $sd, ':e' => $ed]
			)->queryAll();
			$salesByKey = []; $countByKey = []; $labelByKey = [];
			foreach ($salesRows as $row) {
				$key = $this->reportPayKey((string)$row['m']);
				$salesByKey[$key] = round(($salesByKey[$key] ?? 0) + (float)$row['amt'], 2);
				$countByKey[$key] = (int)($countByKey[$key] ?? 0) + (int)$row['cnt'];
				$labelByKey[$key] = (string)$row['m'];
			}
			$refundChannels = $this->reportRefundChannels($shop, $s, $e);
			$refundCounts = $this->reportRefundChannelCounts($shop, $s, $e);
			$labels = ['scan' => '扫码', 'cash' => '现金', 'card' => '银行卡', 'member' => '会员余额', 'group' => '团购券核销'];
			$keys = array_values(array_unique(array_merge(array_keys($salesByKey), array_keys($refundChannels))));
			$payRowsOut = [];
			foreach ($keys as $key) {
				$salesAmt = round((float)($salesByKey[$key] ?? 0), 2);
				$refundAmt = round((float)($refundChannels[$key] ?? 0), 2);
				$netAmt = round($salesAmt - $refundAmt, 2);
				if (abs($salesAmt) < 0.005 && abs($refundAmt) < 0.005 && abs($netAmt) < 0.005) continue;
				$salesCount = (int)($countByKey[$key] ?? 0);
				$refundCount = (int)($refundCounts[$key] ?? 0);
				$payRowsOut[] = [
					'm' => $labels[$key] ?? ($labelByKey[$key] ?? $key),
					// cnt 保留旧列（销售笔数）；退款笔数必须单独提供，不能复用销售 count。
					'cnt' => $salesCount,
					'salesCount' => $salesCount,
					'refundCount' => $refundCount,
					'sales' => $salesAmt,
					'refund' => $refundAmt,
					'net' => $netAmt,
					// amt 保留旧导出列语义：净额
					'amt' => $netAmt,
				];
			}
			usort($payRowsOut, function ($a, $b) { return $b['net'] <=> $a['net']; });
			$out['pay'] = $payRowsOut;
			$out['refundByFundMode'] = $this->reportRefundByFundMode($shop, $s, $e);
			$out['refundByFundModeCounts'] = $this->reportRefundByFundModeCounts($shop, $s, $e);
		}

		return ['code' => 200, 'data' => [
			'range' => ['from' => date('Y-m-d', $s), 'to' => date('Y-m-d', $e)],
			'rows' => $out,
		]];
	}


	/** 厨房单票面（$tplHeader/$tplFooter 为档口自定义模板文字，留空用默认） */
	private function kitchenTicketBody($stallName, $order, $items, $tplHeader = '', $tplFooter = '', $layout = null)
	{
		// 半自定义模板：有版式走统一渲染，无版式走下方固定版式（升级前行为完全不变）
		if (is_array($layout)) {
			return $this->renderTicketBody($layout, [
				'type' => 'kitchen',
				'stallName' => (string)$stallName,
				'orderNo' => (string)($order['OrderNo'] ?? ''),
				'tableNo' => (string)($order['TableNo'] ?? ''),
				'time' => date('H:i:s'),
				'items' => $items,
				'remark' => (string)($order['Remark'] ?? ''),
				'headerDefault' => (string)$tplHeader,
				'footerDefault' => trim((string)$tplFooter) !== '' ? (string)$tplFooter : '立收富 · 厨房单',
			]);
		}
		$COL = self::RECEIPT_COLS;
		$hr = str_repeat('-', $COL);
		$body = [
			['t' => '【' . $stallName . '】', 'a' => 'c', 'big' => true],
		];
		$tplHeader = trim((string)$tplHeader);
		if ($tplHeader !== '') {
			foreach ($this->wrapByWidth($tplHeader, $COL) as $t) {
				$body[] = ['t' => $t, 'a' => 'c', 'big' => false];
			}
		}
		$body[] = ['t' => '单号 ' . (string)$order['OrderNo'], 'a' => 'l', 'big' => false];
		$body[] = ['t' => '桌台 ' . (string)$order['TableNo'], 'a' => 'l', 'big' => false];
		$body[] = ['t' => '时间 ' . date('H:i:s'), 'a' => 'l', 'big' => false];
		$body[] = ['t' => $hr, 'a' => 'l', 'big' => false];
		$total = 0;
		foreach ($items as $it) {
			$qty = (int)$it['qty'];
			$total += $qty;
			$line = $qty . ' x ' . $it['product_name'];
			if (!empty($it['spec'])) $line .= '（' . $it['spec'] . '）';
			foreach ($this->wrapByWidth($line, $COL) as $t) {
				$body[] = ['t' => $t, 'a' => 'l', 'big' => false];
			}
		}
		$body[] = ['t' => $hr, 'a' => 'l', 'big' => false];
		$body[] = ['t' => '共 ' . $total . ' 件', 'a' => 'l', 'big' => false];
		$remark = trim((string)($order['Remark'] ?? ''));
		if ($remark !== '') {
			$body[] = ['t' => '备注：' . $remark, 'a' => 'l', 'big' => false];
		}
		$tplFooter = trim((string)$tplFooter);
		$body[] = ['t' => $tplFooter !== '' ? $tplFooter : '立收富 · 厨房单', 'a' => 'c', 'big' => false];
		return $body;
	}


	/**
	 * 客单票面（档口勾了「客单」时，由该档口的网口小票机出给顾客核对）。
	 * 按**整单**明细出，不含价格 —— 客单只用于核对菜品，结账金额以结账单为准。
	 */
	private function guestTicketBody($stallName, $order, $items, $layout = null)
	{
		// 半自定义模板：有版式走统一渲染，无版式走下方固定版式（升级前行为完全不变）
		if (is_array($layout)) {
			return $this->renderTicketBody($layout, [
				'type' => 'guest',
				'stallName' => (string)$stallName,
				'orderNo' => (string)($order['OrderNo'] ?? ''),
				'tableNo' => (string)($order['TableNo'] ?? ''),
				'time' => date('H:i:s'),
				'items' => $items,
				'remark' => '',
				'headerDefault' => '',
				'footerDefault' => '请核对菜品，如有出入请联系服务员',
			]);
		}
		$COL = self::RECEIPT_COLS;
		$hr = str_repeat('-', $COL);
		$body = [
			['t' => '客单', 'a' => 'c', 'big' => true],
			['t' => '单号 ' . (string)$order['OrderNo'], 'a' => 'l', 'big' => false],
			['t' => '桌台 ' . (string)$order['TableNo'], 'a' => 'l', 'big' => false],
			['t' => '时间 ' . date('H:i:s'), 'a' => 'l', 'big' => false],
			['t' => '出品 ' . $stallName, 'a' => 'l', 'big' => false],
			['t' => $hr, 'a' => 'l', 'big' => false],
		];
		$total = 0;
		foreach ($items as $it) {
			$qty = (int)$it['qty'];
			$total += $qty;
			$line = $qty . ' x ' . $it['product_name'];
			if (!empty($it['spec'])) $line .= '（' . $it['spec'] . '）';
			foreach ($this->wrapByWidth($line, $COL) as $t) {
				$body[] = ['t' => $t, 'a' => 'l', 'big' => false];
			}
		}
		$body[] = ['t' => $hr, 'a' => 'l', 'big' => false];
		$body[] = ['t' => '共 ' . $total . ' 件', 'a' => 'l', 'big' => false];
		$body[] = ['t' => '请核对菜品，如有出入请联系服务员', 'a' => 'c', 'big' => false];
		return $body;
	}


	/** 单台 TCP 连通性探测（端口通即视为在线） */
	private function tcpProbe($ip, $port, $timeout = 2.0)
	{
		$fp = @fsockopen($ip, $port, $errno, $errstr, $timeout);
		if ($fp) {
			@fclose($fp);
			return true;
		}
		return false;
	}


	/** 沽清列表载荷 */
	private function soldoutListPayload($db, $shopCode)
	{
		$list = [];
		$soldoutCnt = 0;
		$lowCnt = 0;
		foreach ($db->createCommand(
			'SELECT id, name, category, price, unit, soldout, soldout_auto, soldout_at, use_stock, stock_qty
			   FROM tbl_products WHERE shop_code = :c ORDER BY id ASC', [':c' => $shopCode])->queryAll() as $r) {
			$soldout = (int)$r['soldout'] === 1;
			$stock = (float)$r['stock_qty'];
			if ($soldout) $soldoutCnt++;
			elseif ($stock <= self::SOLDOUT_LOW_QTY) $lowCnt++;
			$list[] = [
				'id' => (int)$r['id'],
				'name' => (string)$r['name'],
				'category' => (string)$r['category'],
				'price' => round((float)$r['price'], 2),
				'unit' => (string)$r['unit'],
				'soldout' => $soldout,
				'soldoutAuto' => (int)$r['soldout_auto'] === 1,
				'soldoutAt' => $r['soldout_at'],
				'useStock' => (int)$r['use_stock'] === 1,
				'stockQty' => $stock,
			];
		}

		// 分类 tabs（含全部菜品计数，含沽清）
		$categories = [];
		foreach ($db->createCommand(
			'SELECT name FROM tbl_product_categories WHERE shop_code = :c ORDER BY sort ASC, id ASC',
			[':c' => $shopCode])->queryAll() as $c) {
			$categories[] = ['name' => (string)$c['name'], 'count' => 0];
		}
		$catIdx = [];
		foreach ($categories as $i => $c) $catIdx[$c['name']] = $i;
		foreach ($list as $p) {
			if (isset($catIdx[$p['category']])) $categories[$catIdx[$p['category']]]['count']++;
		}

		return [
			'list' => $list,
			'summary' => ['soldout' => $soldoutCnt, 'low' => $lowCnt, 'total' => count($list)],
			'categories' => $categories,
		];
	}


	/** 沽清管理列表 路由：index.php?r=tblgoods/soldout-list */
	public function actionSoldoutList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		return $this->bossOk($this->soldoutListPayload(\Yii::$app->db, $this->currentShopCode()));
	}


	/** 单品沽清/恢复 路由：index.php?r=tblgoods/soldout-toggle */
	public function actionSoldoutToggle()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id = (int)($data['id'] ?? 0);
		$to = !empty($data['soldout']);

		$p = $db->createCommand(
			'SELECT id, name, soldout, stock_qty FROM tbl_products WHERE id = :i AND shop_code = :c',
			[':i' => $id, ':c' => $shopCode])->queryOne();
		if (!$p) return $this->bossFail('菜品不存在');
		if (((int)$p['soldout'] === 1) === $to) {
			return $this->bossOk($this->soldoutListPayload($db, $shopCode));
		}

		$qtyTxt = rtrim(rtrim((string)$p['stock_qty'], '0'), '.');
		if ($to) {
			// 人工沽清：soldout_auto=0，补货不自动恢复
			$db->createCommand()->update('tbl_products', [
				'soldout' => 1, 'soldout_at' => date('Y-m-d H:i:s'), 'soldout_auto' => 0,
			], ['id' => $id])->execute();
			$this->writeOpLog($data['operatorNo'] ?? '', '菜品沽清', (string)$p['name'],
				'人工沽清 · 剩余 ' . $qtyTxt . ' 份', '', $data['device'] ?? '', $data['operatorName'] ?? '');
		} else {
			$db->createCommand()->update('tbl_products', [
				'soldout' => 0, 'soldout_at' => null, 'soldout_auto' => 0,
			], ['id' => $id])->execute();
			$this->writeOpLog($data['operatorNo'] ?? '', '菜品恢复在售', (string)$p['name'],
				'剩余 ' . $qtyTxt . ' 份', '', $data['device'] ?? '', $data['operatorName'] ?? '');
		}
		return $this->bossOk($this->soldoutListPayload($db, $shopCode));
	}


	/** 全部恢复在售 路由：index.php?r=tblgoods/soldout-restore-all */
	public function actionSoldoutRestoreAll()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$n = $db->createCommand()->update('tbl_products', [
			'soldout' => 0, 'soldout_at' => null, 'soldout_auto' => 0,
		], ['soldout' => 1, 'shop_code' => $shopCode])->execute();
		$this->writeOpLog($data['operatorNo'] ?? '', '沽清全部恢复', '', '恢复 ' . $n . ' 个菜品为在售', '', $data['device'] ?? '', $data['operatorName'] ?? '');
		return $this->bossOk($this->soldoutListPayload($db, $shopCode));
	}


	/** 全部沽清 路由：index.php?r=tblgoods/soldout-all */
	public function actionSoldoutAll()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$n = $db->createCommand()->update('tbl_products', [
			'soldout' => 1, 'soldout_at' => date('Y-m-d H:i:s'), 'soldout_auto' => 0,
		], ['and', ['soldout' => 0], ['shop_code' => $shopCode]])->execute();
		$this->writeOpLog($data['operatorNo'] ?? '', '菜品全部沽清', '', '沽清 ' . $n . ' 个菜品', '', $data['device'] ?? '', $data['operatorName'] ?? '');
		return $this->bossOk($this->soldoutListPayload($db, $shopCode));
	}


	/** 按份数沽清：剩余 ≤ N 份的批量沽清 路由：index.php?r=tblgoods/soldout-by-qty */
	public function actionSoldoutByQty()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$qty = max(0, (int)($data['qty'] ?? 3));

		$names = [];
		foreach ($db->createCommand(
			'SELECT name FROM tbl_products WHERE shop_code = :c AND soldout = 0 AND stock_qty <= :q ORDER BY stock_qty ASC',
			[':c' => $shopCode, ':q' => $qty])->queryAll() as $r) {
			$names[] = (string)$r['name'];
		}
		$n = count($names);
		if ($n) {
			$db->createCommand()->update('tbl_products', [
				'soldout' => 1, 'soldout_at' => date('Y-m-d H:i:s'), 'soldout_auto' => 0,
			], ['and', ['soldout' => 0], ['<=', 'stock_qty', $qty], ['shop_code' => $shopCode]])->execute();
			$this->writeOpLog($data['operatorNo'] ?? '', '按份数沽清', '',
				'剩余 ≤ ' . $qty . ' 份 · 沽清 ' . $n . ' 项：' . implode('、', array_slice($names, 0, 8)) . ($n > 8 ? ' 等' : ''),
				'', $data['device'] ?? '', $data['operatorName'] ?? '');
		}
		return $this->bossOk($this->soldoutListPayload($db, $shopCode));
	}

	// 沽清管理 end
	
	public function actionTakeoutlist()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $datas = \app\models\TblTakeoutOrders::find()
            ->all();


        return ['code' => 200 ,'sum'=>count($datas) , 'data' => $datas ];
    }


    public function actionDepositslist()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $deposits = \app\models\TblDeposits::find()
            ->orderBy(['reserve_time' => SORT_DESC])
            ->all();

        $result = [];
        foreach ($deposits as $d) {
            $result[] = [
                'id' => $d->id,
                'order_no' => $d->order_no,
                'customer_name' => $d->customer_name,
                'event_type' => $d->event_type,
                'phone' => $d->phone,
                'reserve_time' => date('m-d H:i', strtotime($d->reserve_time)),
                'table_count' => (int)$d->table_count,
                'people_count' => (int)$d->people_count,
                'amount' => (float)$d->amount,
                'pay_method' => $d->pay_method,
                'status' => $d->status,
            ];
        }

        return ['code' => 200, 'data' => $result];
    }


    public function actionDepositsVerify()
    {
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = json_decode(\Yii::$app->request->getRawBody(), true);

        $deposit = \app\models\Deposits::findOne($data['id']);
        if (!$deposit) return ['success' => false, 'message' => '订金记录不存在'];

        $deposit->status = '已核销';
        $deposit->verified_at = date('Y-m-d H:i:s');
        $deposit->save();

        return ['success' => true];
    }


	
	public function actionCalllist()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        // 正在叫号（最近一次叫号的）
        $calling = \app\models\TblCallQueue::find()
            ->where(['Status' => '已叫号'])
            ->orderBy(['CalledTime' => SORT_DESC])
            ->one();

        $callingData = null;
        if ($calling) {
            $callingData = [
                'Id' => $calling->Id,
                'CallNo' => $calling->CallNo,
                'OrderType' => $calling->OrderType,
                'TableNo' => $calling->TableNo,
                'ReadyTime' => date('H:i', strtotime($calling->ReadyTime)),
                'CallCount' => (int)$calling->CallCount,
            ];
        }

        // 待取餐队列
        $queue = \app\models\TblCallQueue::find()
            ->where(['in', 'Status', ['待叫号', '制作中']])
            ->orderBy(['CalledTime' => SORT_ASC])
            ->all();

        $queueData = [];
        foreach ($queue as $q) {
            $queueData[] = [
                'Id' => $q->Id,
                'CallNo' => $q->CallNo,
                'OrderType' => $q->OrderType,
                'TableNo' => $q->TableNo,
                'Status' => $q->Status,
            ];
        }

        // 最近已取餐
        $recent = \app\models\TblCallQueue::find()
            ->where(['Status' => '已取餐'])
            ->orderBy(['PickedTime' => SORT_DESC])
            ->limit(6)
            ->all();

        $recentData = [];
        foreach ($recent as $r) {
            $wait = (int)$r->WaitText;
            $waitText = $wait >= 60 ? floor($wait / 60) . ' 分 ' . ($wait % 60) . ' 秒' : $wait . ' 秒';
            $recentData[] = [
                'Id' => $r->Id,
                'CallNo' => $r->CallNo,
                'OrderType' => $r->OrderType,
                'TableNo' => $r->TableNo,
                'PickedTime' => date('H:i', strtotime($r->PickedTime)),
                'WaitText' => $waitText,
            ];
        }

        return [
            'code' => 200,
            'data' => [
                'calling' => $callingData,
                'queue' => $queueData,
                'recent' => $recentData,
            ]
        ];
    }


    public function actionRecall()
    {
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = json_decode(\Yii::$app->request->getRawBody(), true);

        $q = \app\models\CallQueue::findOne($data['id']);
        if (!$q) return ['success' => false];

        $q->call_count = $q->call_count + 1;
        $q->called_at = date('Y-m-d H:i:s');
        $q->save();

        return ['success' => true];
    }


    public function actionPicked()
    {
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = json_decode(\Yii::$app->request->getRawBody(), true);

        $q = \app\models\CallQueue::findOne($data['id']);
        if (!$q) return ['success' => false];

        $q->status = '已取餐';
        $q->picked_at = date('Y-m-d H:i:s');
        $q->wait_seconds = strtotime($q->picked_at) - strtotime($q->ready_at);
        $q->save();

        return ['success' => true];
    }

	
	public function actionCreditslist()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $credits = \app\models\TblCredits::find()
            ->orderBy(['DueDate' => SORT_ASC])
            ->all();

        $today = strtotime(date('Y-m-d'));
        $result = [];

        foreach ($credits as $c) {
            $due = strtotime($c->DueDate);
            $isOverdue = ($c->Status !== '已结清') && ($due < $today);
            $overdueDays = $isOverdue ? floor(($today - $due) / 86400) : 0;

            $result[] = [
                'Id' => $c->Id,
                'OrderNo' => $c->OrderNo,
                'CustomerName' => $c->CustomerName,
                'ContactName' => $c->ContactName,
                'ContactPhone' => $c->ContactPhone,
                'Amount' => (float)$c->Amount,
                'PaidAmount' => (float)$c->PaidAmount,
                'CreditTime' => date('m-d H:i', strtotime($c->CreditTime)),
                'DueDate' => date('m-d', strtotime($c->DueDate)),
                'Status' => $c->Status,
                'IsOverdue' => $isOverdue,
                'OverdueDays' => (int)$overdueDays,
            ];
        }

        return ['code' => 200, 'data' => $result];
    }


    public function actionCreditsSettle()
    {
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = json_decode(\Yii::$app->request->getRawBody(), true);

        $credit = \app\models\Credits::findOne($data['id']);
        if (!$credit) return ['success' => false, 'message' => '挂账记录不存在'];

        $credit->status = '已结清';
        $credit->paid_amount = $credit->amount;
        $credit->settled_at = date('Y-m-d H:i:s');
        $credit->save();

        return ['success' => true];
    }

	
	/* ---------------- 商品存取（设计稿 15 + 57） ---------------- */

	/** 存取记录列表 路由：index.php?r=tblgoods/storage-list */
	public function actionStorageList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();

		$page = max(1, (int)($data['page'] ?? 1));
		$pageSize = min(100, max(1, (int)($data['pageSize'] ?? 15)));
		$keyword = preg_replace('/\s+/', '', trim((string)($data['keyword'] ?? '')));
		$status = trim((string)($data['status'] ?? ''));   // ''=全部 | 在存 | 已取出

		$where = ['shop_code = :c'];
		$params = [':c' => $shopCode];
		if ($keyword !== '') {
			$where[] = '(member_name LIKE :kw OR member_phone LIKE :kw OR voucher_no LIKE :kw OR product_name LIKE :kw)';
			$params[':kw'] = '%' . $keyword . '%';
		}
		if ($status === '在存' || $status === '已取出') {
			$where[] = 'status = :st';
			$params[':st'] = $status;
		}
		$whereSql = implode(' AND ', $where);

		$total = (int)$db->createCommand("SELECT COUNT(*) FROM tbl_storages WHERE $whereSql", $params)->queryScalar();

		$cnt = $db->createCommand(
			"SELECT
				COUNT(*) AS allCnt,
				SUM(status = '在存') AS storedCnt,
				SUM(status = '已取出') AS pickedCnt,
				SUM(stored_at >= :t0) AS todayIn,
				SUM(picked_at >= :t0) AS todayOut
			 FROM tbl_storages WHERE shop_code = :c",
			[':c' => $shopCode, ':t0' => date('Y-m-01 00:00:00')])->queryOne();
		// 今日口径按自然日重算（上面 SQL 复用了 :t0，单独查一次今天）
		$today = (int)$db->createCommand(
			"SELECT SUM(stored_at >= :t) FROM tbl_storages WHERE shop_code = :c",
			[':c' => $shopCode, ':t' => date('Y-m-d 00:00:00')])->queryScalar();
		$todayOut = (int)$db->createCommand(
			"SELECT SUM(picked_at >= :t) FROM tbl_storages WHERE shop_code = :c",
			[':c' => $shopCode, ':t' => date('Y-m-d 00:00:00')])->queryScalar();

		$offset = ($page - 1) * $pageSize;
		$list = [];
		foreach ($db->createCommand(
			"SELECT * FROM tbl_storages WHERE $whereSql ORDER BY stored_at DESC, id DESC LIMIT $offset, $pageSize",
			$params)->queryAll() as $r) {
			$list[] = [
				'id' => (int)$r['id'],
				'voucherNo' => $r['voucher_no'],
				'memberName' => $r['member_name'],
				'memberPhone' => $r['member_phone'],
				'memberLevel' => (string)$r['member_level'],
				'productName' => $r['product_name'],
				'spec' => (string)$r['spec'],
				'quantity' => (int)$r['quantity'],
				'unit' => (string)$r['unit'],
				'location' => $r['location'],
				'remark' => (string)$r['remark'],
				'expectedPickup' => (string)$r['expected_pickup'],
				'status' => $r['status'],
				'storedAt' => $r['stored_at'] ? date('m-d H:i', strtotime($r['stored_at'])) : '',
				'storedAtFull' => (string)$r['stored_at'],
				'pickedAt' => $r['picked_at'] ? date('m-d H:i', strtotime($r['picked_at'])) : '',
				'pickedAtFull' => (string)$r['picked_at'],
			];
		}

		return $this->bossOk([
			'list' => $list,
			'total' => $total,
			'page' => $page,
			'pageSize' => $pageSize,
			'pages' => max(1, (int)ceil($total / $pageSize)),
			'summary' => [
				'stored' => (int)$cnt['storedCnt'],
				'todayIn' => $today,
				'todayOut' => $todayOut,
			],
			'counts' => [
				'all' => (int)$cnt['allCnt'],
				'stored' => (int)$cnt['storedCnt'],
				'picked' => (int)$cnt['pickedCnt'],
			],
		]);
	}


	/** 柜位预设读取/保存 路由：index.php?r=tblgoods/storage-locations */
	public function actionStorageLocations()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();

		if (isset($data['locations'])) {
			$locs = [];
			foreach ((array)$data['locations'] as $l) {
				$l = trim((string)$l);
				if ($l !== '' && !in_array($l, $locs, true)) $locs[] = mb_substr($l, 0, 30);
			}
			$this->setShopSetting($shopCode, 'storage_locations', json_encode($locs, JSON_UNESCAPED_UNICODE));
			$this->writeOpLog($data['operatorNo'] ?? '', '修改存取柜位设置', '', '共 ' . count($locs) . ' 个柜位', '', $data['device'] ?? '');
			return $this->bossOk(['locations' => $locs]);
		}

		$raw = $this->shopSetting($shopCode, 'storage_locations');
		$locs = json_decode((string)$raw, true);
		if (!is_array($locs) || !$locs) {
			$locs = ['A 区 1 号柜', 'A 区 2 号柜', 'A 区 3 号柜', 'A 区 4 号柜', 'B 区 1 号柜', 'B 区 2 号柜', 'B 区 3 号柜', 'C 区 1 号柜'];
		}
		return $this->bossOk(['locations' => $locs]);
	}


	/** 商品存入（会员/手动 · 支持多商品） 路由：index.php?r=tblgoods/storage-save */
	public function actionStorageSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();

		$mode = ($data['mode'] ?? 'manual') === 'member' ? 'member' : 'manual';
		$name = trim((string)($data['name'] ?? ''));
		$phone = trim((string)($data['phone'] ?? ''));
		$location = trim((string)($data['location'] ?? ''));
		$remark = mb_substr(trim((string)($data['remark'] ?? '')), 0, 200);
		$expectedPickup = trim((string)($data['expectedPickup'] ?? ''));
		$items = is_array($data['items'] ?? null) ? $data['items'] : [];
		$opNo = trim((string)($data['operatorNo'] ?? ''));
		$opName = trim((string)($data['operatorName'] ?? ''));
		$device = trim((string)($data['device'] ?? ''));

		if ($location === '') return $this->bossFail('请选择存放位置');
		if (!$items) return $this->bossFail('请至少登记一件商品');

		// 会员模式：按 id 反查本店会员，取真实姓名/手机/等级
		if ($mode === 'member') {
			$memberId = (int)($data['memberId'] ?? 0);
			$m = $db->createCommand(
				'SELECT name, phone, level FROM tbl_members WHERE id = :i AND shop_code = :c',
				[':i' => $memberId, ':c' => $shopCode])->queryOne();
			if (!$m) return $this->bossFail('未找到该会员');
			$name = (string)$m['name'];
			$phone = (string)$m['phone'];
			$level = (string)$m['level'];
		} else {
			$level = '';
			if ($name === '') return $this->bossFail('姓名必填：无姓名的寄存无法核销');
		}

		// 顺序凭证号：JY+Ymd-NNN（按当日已有最大序号递增，防冲突）
		$prefix = 'JY' . date('Ymd') . '-';
		$maxSeq = (int)$db->createCommand(
			"SELECT COALESCE(MAX(CAST(SUBSTRING(voucher_no, " . (strlen($prefix) + 1) . ") AS UNSIGNED)), 0)
			  FROM tbl_storages WHERE shop_code = :c AND voucher_no LIKE :p",
			[':c' => $shopCode, ':p' => $prefix . '%'])->queryScalar();

		$saved = [];
		$seq = $maxSeq;
		foreach ($items as $it) {
			$pname = trim((string)($it['name'] ?? ''));
			if ($pname === '') continue;
			$qty = max(1, (int)($it['qty'] ?? 1));
			$seq++;
			$voucher = $prefix . str_pad((string)$seq, 3, '0', STR_PAD_LEFT);
			$db->createCommand()->insert('tbl_storages', [
				'shop_code' => $shopCode,
				'voucher_no' => $voucher,
				'member_name' => mb_substr($name, 0, 50),
				'member_phone' => mb_substr($phone, 0, 20),
				'member_level' => mb_substr($level, 0, 20),
				'product_name' => mb_substr($pname, 0, 100),
				'spec' => mb_substr(trim((string)($it['spec'] ?? '')), 0, 50),
				'quantity' => $qty,
				'unit' => mb_substr(trim((string)($it['unit'] ?? '件')), 0, 10) ?: '件',
				'location' => mb_substr($location, 0, 50),
				'remark' => $remark,
				'expected_pickup' => mb_substr($expectedPickup, 0, 30),
				'status' => '在存',
				'stored_at' => date('Y-m-d H:i:s'),
				'created_at' => date('Y-m-d H:i:s'),
			])->execute();
			$saved[] = ['voucherNo' => $voucher, 'productName' => $pname, 'qty' => $qty];
		}
		if (!$saved) return $this->bossFail('商品名称不能为空');

		$this->writeOpLog($opNo, '商品存入登记', $name . ' ' . $phone, count($saved) . ' 件 · 柜位 ' . $location, '', $device, $opName);
		return $this->bossOk([
			'items' => $saved,
			'name' => $name,
			'phone' => $phone,
			'location' => $location,
			'remark' => $remark,
			'storedAt' => date('Y-m-d H:i'),
		]);
	}


	/** 取出（按记录 id 或凭证号扫码） 路由：index.php?r=tblgoods/storage-pick */
	public function actionStoragePick()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();
		$id = (int)($data['id'] ?? 0);
		$voucher = preg_replace('/\s+/', '', trim((string)($data['voucherNo'] ?? '')));
		$opNo = trim((string)($data['operatorNo'] ?? ''));
		$opName = trim((string)($data['operatorName'] ?? ''));
		$device = trim((string)($data['device'] ?? ''));

		if ($id > 0) {
			$row = $db->createCommand(
				'SELECT * FROM tbl_storages WHERE id = :i AND shop_code = :c',
				[':i' => $id, ':c' => $shopCode])->queryOne();
		} elseif ($voucher !== '') {
			$row = $db->createCommand(
				'SELECT * FROM tbl_storages WHERE voucher_no = :v AND shop_code = :c ORDER BY id DESC',
				[':v' => $voucher, ':c' => $shopCode])->queryOne();
		} else {
			return $this->bossFail('请提供记录 id 或凭证号');
		}

		if (!$row) return $this->bossFail('未找到该寄存记录');
		if ($row['status'] !== '在存') {
			return $this->bossFail('该记录已于 ' . date('m-d H:i', strtotime($row['picked_at'])) . ' 取出，请勿重复操作');
		}

		$db->createCommand()->update('tbl_storages', [
			'status' => '已取出',
			'picked_at' => date('Y-m-d H:i:s'),
		], ['id' => (int)$row['id']])->execute();

		$this->writeOpLog($opNo, '商品取出', $row['voucher_no'],
			$row['product_name'] . ' x' . $row['quantity'] . ' · ' . $row['member_name'], '', $device, $opName);

		return $this->bossOk([
			'id' => (int)$row['id'],
			'voucherNo' => $row['voucher_no'],
			'productName' => $row['product_name'],
			'quantity' => (int)$row['quantity'],
			'memberName' => $row['member_name'],
		]);
	}


	// ==================== 桌台预订与订金（reservation-*） ====================

	/** 预订单号：D+Ymd-NNN，本店当日递增 */
	private function nextDepositNo($db, $shopCode)
	{
		$day = str_replace('-', '', substr($this->shanghaiNow(), 0, 10));
		$max = (int)$db->createCommand(
			"SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(deposit_no, '-', -1) AS UNSIGNED)), 0)
			   FROM tbl_reservations WHERE shop_code = :c AND deposit_no LIKE :p",
			[':c' => $shopCode, ':p' => 'D' . $day . '-%'])->queryScalar();
		return 'D' . $day . '-' . sprintf('%03d', $max + 1);
	}


	/** 订金/预订列表（分页 + 汇总 + 状态筛选 + 关键字） 路由：index.php?r=tblgoods/reservation-list */
	public function actionReservationList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();

		// B5-07：列表查询时兜底过期，保证前端看到真实状态。
		$this->reservationSweep($shopCode);

		$page = max(1, (int)($data['page'] ?? 1));
		$pageSize = min(100, max(1, (int)($data['pageSize'] ?? 10)));
		$keyword = preg_replace('/\s+/', '', trim((string)($data['keyword'] ?? '')));
		$status = trim((string)($data['status'] ?? ''));   // ''=全部 | 待核销 | 已核销 | 已退 | 已过期
		$statusAlias = ['待处理' => '待核销', '已到店' => '已核销', '已取消' => '已退'];
		if (isset($statusAlias[$status])) $status = $statusAlias[$status];

		$where = ['shop_code = :c'];
		$params = [':c' => $shopCode];
		if ($keyword !== '') {
			$where[] = '(customer_name LIKE :kw OR phone LIKE :kw OR deposit_no LIKE :kw OR event_type LIKE :kw OR table_no LIKE :kw)';
			$params[':kw'] = '%' . $keyword . '%';
		}
		if (in_array($status, ['待核销', '已核销', '已退', '已过期'], true)) {
			$where[] = 'status = :st';
			$params[':st'] = $status;
		}
		$whereSql = implode(' AND ', $where);

		$total = (int)$db->createCommand("SELECT COUNT(*) FROM tbl_reservations WHERE $whereSql", $params)->queryScalar();
		$pages = max(1, (int)ceil($total / $pageSize));
		if ($page > $pages) { $page = $pages; }   // 页码越界回落到最后一页
		$offset = ($page - 1) * $pageSize;

		$list = [];
		foreach ($db->createCommand(
			"SELECT * FROM tbl_reservations WHERE $whereSql
			  ORDER BY start_at DESC, book_date DESC, book_time DESC, id DESC LIMIT $offset, $pageSize",
			$params)->queryAll() as $r) {
			$list[] = [
				'id'            => (int)$r['id'],
				'depositNo'     => $r['deposit_no'],
				'customerName'  => $r['customer_name'],
				'phone'         => $r['phone'],
				'eventType'     => (string)$r['event_type'],
				'tableId'       => (int)$r['table_id'],
				'tableNo'       => $r['table_no'],
				'area'          => $r['area'],
				'tableCount'    => (int)$r['table_count'],
				'guestCount'    => (int)$r['guest_count'],
				'bookDate'      => date('Y-m-d', strtotime($r['book_date'])),
				'bookDateShort' => date('m-d', strtotime($r['book_date'])),
				'bookTime'      => $r['book_time'],
				'startAt'       => (string)($r['start_at'] ?? ''),
				'endAt'         => (string)($r['end_at'] ?? ''),
				'meal'          => $r['meal'],
				'keepMode'      => (string)$r['keep_mode'],
				'depositAmount' => round((float)$r['deposit_amount'], 2),
				'payMethod'     => (string)$r['pay_method'],
				'remark'        => (string)$r['remark'],
				'status'        => $r['status'],
				'statusCode'    => $this->reservationStatusCode($r['status']),
				'releaseReason' => (string)($r['release_reason'] ?? ''),
				'releasedAt'    => $r['released_at'] ? date('Y-m-d H:i', strtotime($r['released_at'])) : '',
				'orderId'       => (int)($r['order_id'] ?? 0),
				'cancelReason'  => (string)$r['cancel_reason'],
				'depositDest'   => (string)$r['deposit_dest'],
				'cancelRemark'  => (string)$r['cancel_remark'],
				'verifiedAt'    => $r['verified_at'] ? date('Y-m-d H:i', strtotime($r['verified_at'])) : '',
				'canceledAt'    => $r['canceled_at'] ? date('Y-m-d H:i', strtotime($r['canceled_at'])) : '',
				'createdAt'     => date('Y-m-d H:i', strtotime($r['created_at'])),
			];
		}

		$today0 = date('Y-m-d 00:00:00');
		$month0 = date('Y-m-01 00:00:00');
		$base = [':c' => $shopCode];

		$counts = $db->createCommand(
			"SELECT COUNT(*) AS allCnt, SUM(status='待核销') AS pendingCnt, SUM(status='已核销') AS verifiedCnt,
			        SUM(status='已退') AS refundedCnt, SUM(status='已过期') AS expiredCnt
			   FROM tbl_reservations WHERE shop_code = :c", $base)->queryOne();

		// 今日收取（按 created_at 自然日，金额>0）
		$today = $db->createCommand(
			"SELECT COALESCE(SUM(deposit_amount),0) AS amt, COUNT(*) AS cnt,
			        SUM(pay_method='扫码支付') AS scanCnt, SUM(pay_method='现金') AS cashCnt,
			        SUM(pay_method='会员余额') AS balanceCnt
			   FROM tbl_reservations WHERE shop_code = :c AND deposit_amount > 0 AND created_at >= :t0",
			[':c' => $shopCode, ':t0' => $today0])->queryOne();

		// 待核销详情（金额 + 最近一笔）
		$pending = $db->createCommand(
			"SELECT COALESCE(SUM(deposit_amount),0) AS amt, COUNT(*) AS cnt
			   FROM tbl_reservations WHERE shop_code = :c AND status = '待核销'",
			$base)->queryOne();
		$pendingLast = $db->createCommand(
			"SELECT customer_name, book_date, book_time FROM tbl_reservations
			   WHERE shop_code = :c AND status = '待核销' ORDER BY created_at DESC LIMIT 1",
			$base)->queryOne();

		// 本月核销 / 已退
		$month = $db->createCommand(
			"SELECT SUM(status='已核销' AND verified_at >= :m0) AS verifiedCnt,
			        SUM(status='已退' AND canceled_at >= :m0) AS refundedCnt,
			        COALESCE(SUM(IF(status='已退' AND canceled_at >= :m0, deposit_amount, 0)),0) AS refundAmt
			   FROM tbl_reservations WHERE shop_code = :c",
			[':c' => $shopCode, ':m0' => $month0])->queryOne();

		// 台账汇总（本店全量，不受分页/筛选影响）
		$ledger = $db->createCommand(
			"SELECT COALESCE(SUM(status='已核销'),0) AS vCnt,
			        COALESCE(SUM(IF(status='已核销', deposit_amount, 0)),0) AS vAmt,
			        COALESCE(SUM(status='待核销'),0) AS pCnt,
			        COALESCE(SUM(IF(status='待核销', deposit_amount, 0)),0) AS pAmt,
			        COALESCE(SUM(IF(status='已退' AND deposit_dest <> '违约金没收', deposit_amount, 0)),0) AS rAmt,
			        COALESCE(SUM(IF(status='已退' AND deposit_dest = '违约金没收', deposit_amount, 0)),0) AS fAmt
			   FROM tbl_reservations WHERE shop_code = :c", $base)->queryOne();

		return $this->bossOk([
			'list' => $list, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize, 'pages' => $pages,
			'summary' => [
				'todayAmount'    => round((float)$today['amt'], 2),
				'todayCount'     => (int)$today['cnt'],
				'todayScan'      => (int)$today['scanCnt'],
				'todayCash'      => (int)$today['cashCnt'],
				'todayBalance'   => (int)$today['balanceCnt'],
				'pendingCount'   => (int)$pending['cnt'],
				'pendingAmount'  => round((float)$pending['amt'], 2),
				'pendingLast'    => $pendingLast ? (date('m-d H:i', strtotime($pendingLast['book_date'] . ' ' . $pendingLast['book_time'])) . ' ' . $pendingLast['customer_name']) : '',
				'monthVerified'  => (int)$month['verifiedCnt'],
				'monthRefunded'  => (int)$month['refundedCnt'],
				'refundAmount'   => round((float)$month['refundAmt'], 2),
			],
			'counts' => [
				'all' => (int)$counts['allCnt'],
				'pending' => (int)$counts['pendingCnt'],
				'verified' => (int)$counts['verifiedCnt'],
				'refunded' => (int)$counts['refundedCnt'],
				'canceled' => (int)$counts['refundedCnt'],
				'expired' => (int)$counts['expiredCnt'],
			],
			'ledger' => [
				'verifiedCount'  => (int)$ledger['vCnt'],
				'verifiedAmount' => round((float)$ledger['vAmt'], 2),
				'pendingCount'   => (int)$ledger['pCnt'],
				'pendingAmount'  => round((float)$ledger['pAmt'], 2),
				'refundedAmount' => round((float)$ledger['rAmt'], 2),
				'forfeitedAmount'=> round((float)$ledger['fAmt'], 2),
				'totalAmount'    => round((float)$ledger['vAmt'] + (float)$ledger['pAmt'] + (float)$ledger['rAmt'] + (float)$ledger['fAmt'], 2),
			],
		]);
	}


	/** 桌台某日期+餐段的预订占用（含当日用餐中状态） 路由：index.php?r=tblgoods/reservation-tables */
	public function actionReservationTables()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();
		$this->reservationSweep($shopCode);

		$date = trim((string)($data['date'] ?? substr($this->shanghaiNow(), 0, 10)));
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = substr($this->shanghaiNow(), 0, 10);
		$meal = trim((string)($data['meal'] ?? '晚餐'));
		if (!in_array($meal, ['午餐', '晚餐'], true)) $meal = '晚餐';
		$isToday = ($date === substr($this->shanghaiNow(), 0, 10));

		$tables = $db->createCommand(
			"SELECT Id, TableNo, Area, People, TableType, Bookable, Status, OrderId
			   FROM tbl_tables WHERE shop_code = :c AND Enabled = 1 ORDER BY Area ASC, TableNo ASC",
			[':c' => $shopCode])->queryAll();

		// 该日期+餐段的在订预订（待核销）
		$resv = [];
		foreach ($db->createCommand(
			"SELECT id, deposit_no, customer_name, phone, table_id, table_no, guest_count,
			        book_time, start_at, end_at, deposit_amount, status
			   FROM tbl_reservations
			  WHERE shop_code = :c AND book_date = :d AND meal = :m AND status = '待核销'
			  ORDER BY start_at ASC, id ASC",
			[':c' => $shopCode, ':d' => $date, ':m' => $meal])->queryAll() as $r) {
			// 同桌多时段时，卡片优先展示最近一个尚未结束的时段。
			if (!isset($resv[(int)$r['table_id']]) || $r['start_at'] === null || (string)$r['start_at'] <= $this->shanghaiNow()) {
				$resv[(int)$r['table_id']] = $r;
			}
		}

		$areas = [];
		$areaIdx = [];
		foreach ($tables as $t) {
			$tid = (int)$t['Id'];
			$rv = $resv[$tid] ?? null;
			$status = '可订';
			$customerName = ''; $bookTime = ''; $depositNo = ''; $depositAmount = 0; $guests = 0; $orderId = 0;
			if ($rv) {
				$status = '已预订';
				$customerName = $rv['customer_name'];
				$bookTime = $rv['book_time'];
				$depositNo = $rv['deposit_no'];
				$depositAmount = round((float)$rv['deposit_amount'], 2);
				$guests = (int)$rv['guest_count'];
			} elseif ($isToday && (string)$t['Status'] === '用餐中') {
				$status = '用餐中';
				$orderId = (int)$t['OrderId'];
			}
			$card = [
				'id' => $tid, 'tableNo' => $t['TableNo'], 'area' => (string)$t['Area'],
				'people' => (int)$t['People'], 'tableType' => (string)$t['TableType'],
				'bookable' => (int)$t['Bookable'] === 1,
				'status' => $status, 'customerName' => $customerName, 'bookTime' => $bookTime,
				'startAt' => (string)($rv['start_at'] ?? ''), 'endAt' => (string)($rv['end_at'] ?? ''),
				'reservationId' => (int)($rv['id'] ?? 0),
				'depositNo' => $depositNo, 'depositAmount' => $depositAmount,
				'guestCount' => $guests, 'orderId' => $orderId,
			];
			$areaName = (string)$t['Area'] !== '' ? (string)$t['Area'] : '未分区';
			if (!isset($areaIdx[$areaName])) { $areaIdx[$areaName] = count($areas); $areas[] = ['area' => $areaName, 'tables' => []]; }
			$areas[$areaIdx[$areaName]]['tables'][] = $card;
		}

		// 近三日「已订 N 桌」（日期卡片角标，跨餐段全算）
		$dateCounts = [];
		foreach ($db->createCommand(
			"SELECT DATE(book_date) d, COUNT(*) c FROM tbl_reservations
			   WHERE shop_code = :c AND status = '待核销' AND book_date BETWEEN :d0 AND :d2
			   GROUP BY DATE(book_date)",
			[':c' => $shopCode, ':d0' => date('Y-m-d', strtotime($date . ' -2 day')), ':d2' => date('Y-m-d', strtotime($date . ' +2 day'))])->queryAll() as $r) {
			$dateCounts[$r['d']] = (int)$r['c'];
		}

		return $this->bossOk([
			'date' => $date, 'meal' => $meal, 'dateCounts' => $dateCounts, 'areas' => $areas,
		]);
	}


	/** 新增预订（可仅登记 / 收定金锁台） 路由：index.php?r=tblgoods/reservation-save */
	public function actionReservationSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();

		$ctx = [
			'shopCode' => $shopCode,
			'opNo'     => trim((string)($data['operatorNo'] ?? '')),
			'opName'   => trim((string)($data['operatorName'] ?? '')),
			'source'   => '老板端',
			'device'   => trim((string)($data['device'] ?? '')) ?: '老板助手',
		];
		$r = $this->reservationCreateCore($ctx, $data, true, true);
		if (empty($r['ok'])) {
			return $this->bossFail((string)($r['message'] ?? '预订失败'));
		}
		return $this->bossOk((array)($r['data'] ?? []), (string)($r['message'] ?? '预订成功'));
	}


	/** 订金核销（到店消费） 路由：index.php?r=tblgoods/reservation-verify */
	public function actionReservationVerify()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();
		$opNo = trim((string)($data['operatorNo'] ?? ''));
		$opName = trim((string)($data['operatorName'] ?? ''));
		$device = trim((string)($data['device'] ?? ''));

		$tx = $db->beginTransaction();
		try {
			$row = $db->createCommand(
				"SELECT * FROM tbl_reservations WHERE id = :i AND shop_code = :c FOR UPDATE",
				[':i' => (int)($data['id'] ?? 0), ':c' => $shopCode])->queryOne();
			if (!$row) {
				$tx->rollBack();
				return $this->bossFail('预订单不存在');
			}
			if ((string)$row['status'] !== '待核销') {
				$tx->rollBack();
				return $this->bossFail('该预订已' . $row['status'] . '，请勿重复操作');
			}
			if ($row['end_at'] !== null && (string)$row['end_at'] <= $this->shanghaiNow()) {
				$tx->rollBack();
				return $this->bossFail('预约已过期，不能核销');
			}
			$n = (int)$db->createCommand(
				"UPDATE tbl_reservations
				    SET status='已核销', verified_at=:now, verified_by=:by
				  WHERE id=:i AND shop_code=:c AND status='待核销'",
				[
					':now' => $this->shanghaiNow(), ':by' => $opName,
					':i' => (int)$row['id'], ':c' => $shopCode,
				])->execute();
			if ($n !== 1) {
				$tx->rollBack();
				return $this->bossFail('该预订状态已变化，请刷新后重试');
			}
			$tx->commit();
		} catch (\Throwable $e) {
			if ($tx->isActive) $tx->rollBack();
			return $this->bossFail('核销失败：' . $e->getMessage());
		}

		$this->writeOpLog($opNo, '订金核销', $row['deposit_no'],
			$row['customer_name'] . ' · ' . $row['table_no'] . ' · 定金 ¥' . number_format((float)$row['deposit_amount'], 2),
			'', $device, $opName);

		return $this->bossOk([
			'id' => (int)$row['id'],
			'depositNo' => $row['deposit_no'],
			'customerName' => $row['customer_name'],
			'tableNo' => $row['table_no'],
			'depositAmount' => round((float)$row['deposit_amount'], 2),
		]);
	}


	/** 取消预订（定金去向：原路退回 / 转门店储值 / 违约金没收） 路由：index.php?r=tblgoods/reservation-cancel */
	public function actionReservationCancel()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();
		$opNo = trim((string)($data['operatorNo'] ?? ''));
		$opName = trim((string)($data['operatorName'] ?? ''));
		$device = trim((string)($data['device'] ?? ''));

		$id = (int)($data['id'] ?? 0);
		$dest = trim((string)($data['depositDest'] ?? ''));
		$reason = mb_substr(trim((string)($data['cancelReason'] ?? '')), 0, 20);
		$cancelRemark = mb_substr(trim((string)($data['cancelRemark'] ?? '')), 0, 200);
		if ($reason === '') return $this->bossFail('请选择取消原因');

		$tx = $db->beginTransaction();
		try {
			// 保持与开台/过期一致的锁顺序：先桌台，后预约。
			$peek = $db->createCommand(
				'SELECT table_id FROM tbl_reservations WHERE id = :i AND shop_code = :c',
				[':i' => $id, ':c' => $shopCode])->queryOne();
			if (!$peek) {
				$tx->rollBack();
				return $this->bossFail('预订单不存在');
			}
			$tableId = (int)$peek['table_id'];
			if ($tableId > 0) {
				$db->createCommand(
					'SELECT Id FROM tbl_tables WHERE Id = :i AND shop_code = :c FOR UPDATE',
					[':i' => $tableId, ':c' => $shopCode])->queryOne();
			}
			$row = $db->createCommand(
				'SELECT * FROM tbl_reservations WHERE id = :i AND shop_code = :c FOR UPDATE',
				[':i' => $id, ':c' => $shopCode])->queryOne();
			if (!$row) {
				$tx->rollBack();
				return $this->bossFail('预订单不存在');
			}
			if ((string)$row['status'] !== '待核销') {
				$tx->rollBack();
				return $this->bossFail('该预订已' . $row['status'] . '，请勿重复操作');
			}
			$amount = round((float)$row['deposit_amount'], 2);
			if ($amount > 0 && !in_array($dest, ['原路退回', '转门店储值', '违约金没收'], true)) {
				$tx->rollBack();
				return $this->bossFail('已收定金的预订必须指定定金去向');
			}
			$ctx = [
				'shopCode' => $shopCode, 'opNo' => $opNo, 'opName' => $opName,
				'source' => '收银端', 'device' => $device,
			];
			$cancelled = $this->cancelReservationLocked(
				$db, $row, $ctx, $reason, $cancelRemark, $dest, '预约取消'
			);
			if (empty($cancelled['ok'])) {
				$tx->rollBack();
				return $this->bossFail((string)($cancelled['message'] ?? '取消失败'));
			}
			$this->releaseTableReservationLocked($db, $shopCode, (int)$row['id']);
			$tx->commit();
		} catch (\Throwable $e) {
			if ($tx->isActive) $tx->rollBack();
			return $this->bossFail('取消失败：' . $e->getMessage());
		}
		$memberTip = (string)($cancelled['memberTip'] ?? '');

		$this->writeOpLog($opNo, '取消预订', $row['deposit_no'],
			$row['customer_name'] . ' · ' . $row['table_no'] . ' · 原因：' . $reason .
			($amount > 0 ? ' · 定金 ¥' . number_format($amount, 2) . '（' . $dest . '）' : ' · 未收定金'),
			'', $device, $opName);

		return $this->bossOk([
			'id' => (int)$row['id'],
			'depositNo' => $row['deposit_no'],
			'customerName' => $row['customer_name'],
			'depositAmount' => $amount,
			'depositDest' => $amount > 0 ? $dest : '',
			'memberTip' => $memberTip,
		]);
	}


	
	public function actionGroupcouponlist()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        // 模拟扫码：取一条未使用的券
        $coupon = \app\models\TblGroupCoupons::find()
            ->where(['status' => '未使用'])
            ->orderBy(['id' => SORT_ASC])
            ->one();

        $couponData = null;
        if ($coupon) {
            $couponData = [
                'Id' => $coupon->id,
                'Platform' => $coupon->platform,
                'coupon_name' => $coupon->coupon_name,
                'CouponCode' => $coupon->coupon_code,
                'DeductAmount' => (float)$coupon->deduct_amount,
                'ValidRange' => date('Y-m-d', strtotime($coupon->valid_from)) . ' 至 ' . date('Y-m-d', strtotime($coupon->valid_to)),
                'ApplyStore' => $coupon->apply_store,
                'PlatformSubsidy' => (float)$coupon->platform_subsidy,
                'Used' => false,
            ];
        }

        // 今日已核销记录
        $today = date('Y-m-d');
        $records = \app\models\TblGroupCoupons::find()
            ->where(['status' => '已核销'])
            ->andWhere(['>=', 'verified_at', $today . ' 00:00:00'])
            ->orderBy(['verified_at' => SORT_DESC])
            ->limit(20)
            ->all();

        $recordList = [];
        foreach ($records as $r) {
            $recordList[] = [
                'Id' => $r->id,
                'Platform' => $r->platform,
                'coupon_name' => $r->coupon_name,
                'DeductAmount' => (float)$r->deduct_amount,
                'Cashier' => $r->cashier,
                'VerifiedAt' => date('H:i', strtotime($r->verified_at)),
            ];
        }

        return [
            'code' => 200,
            'data' => [
                'coupon' => $couponData,
                'records' => $recordList,
            ]
        ];
    }


    public function actionGroupcouponVerify()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = json_decode(\Yii::$app->request->getRawBody(), true);

        $coupon = \app\models\TblGroupCoupons::findOne(['coupon_code' => $data['code']]);
        if (!$coupon) return ['success' => false, 'message' => '券码不存在'];
        if ($coupon->status === '已核销') return ['success' => false, 'message' => '该券已核销'];

        $coupon->status = '已核销';
        $coupon->cashier = '李梅';
        $coupon->verified_at = date('Y-m-d H:i:s');
        $coupon->save();

        return ['success' => true, 'message' => '核销成功'];
    }

	
	 public function actionCloudshop()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $config = \app\models\TblShopConfig::find()->one();
        $orders = \app\models\TblShopconfigOnlineorders::find()
            ->orderBy(['created_at' => SORT_DESC])
            ->limit(10)
            ->all();

        $orderList = [];
        foreach ($orders as $o) {
            $orderList[] = [
                'Id' => $o->id,
                'OrderNo' => $o->order_no,
                'Source' => $o->source,
                'CustomerName' => $o->customer_name,
                'ItemsText' => $o->items_text,
                'TotalAmount' => (float)$o->total_amount,
                'Status' => $o->status,
                'CreatedAt' => date('H:i', strtotime($o->created_at)),
            ];
        }

        return [
            'code' => 200,
            'data' => [
                'shop' => [
                    'ShopName' => $config ? $config->shop_name : '',
                    'OnlineUrl' => $config ? $config->online_url : '',
                    'Status' => $config ? $config->status : '营业中',
                    'TodayOrders' => $config ? (int)$config->today_orders : 0,
                    'TodayVisits' => $config ? (int)$config->today_visits : 0,
                    'OnSaleCount' => $config ? (int)$config->on_sale_count : 0,
                    'PendingCount' => $config ? (int)$config->pending_count : 0,
                ],
                'orders' => $orderList,
            ]
        ];
    }

	
	public function actionSettingslist()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $rows = \app\models\TblSystemSettings::find()->all();
        $result = [];
        foreach ($rows as $r) {
            $result[$r->setting_key] = $r->setting_value;
        }

        return ['code' => 200, 'data' => $result];
    }


    public function actionSettingsReset()
    {
         \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $defaults = [
            'auto_enter_cashier' => 'true',
            'auto_open_cashbox' => 'true',
            'receipt_print_count' => '1',
            'round_mode' => 'jiao',
            'max_discount' => '20',
            'call_prefix' => 'A-',
            'allow_negative_stock' => 'false',
            'force_cash_check' => 'true',
        ];

        foreach ($defaults as $key => $value) {
            $setting = \app\models\TblSystemSettings::findOne(['setting_key' => $key]);
            if ($setting) {
                $setting->setting_value = $value;
                $setting->save();
            }
        }

        return ['success' => true];
    }

	 public function actionSettingsAll()
    {
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        return [
            'code' => 200,
            'data' => [
                'shop' => $this->getShopInfo(),
                'cashier' => $this->getCashierSettings(),
                'payments' => $this->getPayments(),
                'printers' => $this->getPrinters(),
                'receipt' => $this->getReceipt(),
                'stalls' => $this->getStalls(),
                'categories' => $this->getCategories(),
                'staff' => $this->getStaff(),
                'upgrade' => [],
                'sync' => [],
                'about' => []
            ]
        ];
    }


	// ==================== 叫号取餐（设计稿 17） ====================

	/** 取餐号规则：收银点餐使用 B 号段，当日递增；桌台点餐不进入叫号。 */
	private function pickupEnqueue($shopCode, $orderId, $source, $tableNo, $opName)
	{
		$db = \Yii::$app->db;
		$existing = (string)$db->createCommand(
			'SELECT pickup_no FROM tbl_pickups WHERE shop_code = :c AND order_id = :o ORDER BY id DESC LIMIT 1',
			[':c' => $shopCode, ':o' => (int)$orderId])->queryScalar();
		if ($existing !== '') return $existing;
		$prefix = $source === '外带' ? 'B' : ($source === '线上' ? 'C' : 'A');
		$seq = (int)$db->createCommand(
			"SELECT COALESCE(MAX(seq),0) FROM tbl_pickups
			   WHERE shop_code = :c AND prefix = :p AND created_at >= :d0 AND created_at < :d1",
			[':c' => $shopCode, ':p' => $prefix,
			 ':d0' => date('Y-m-d 00:00:00'), ':d1' => date('Y-m-d 23:59:59')])->queryScalar() + 1;
		$pickupNo = $prefix . '-' . sprintf('%03d', $seq);
		$db->createCommand()->insert('tbl_pickups', [
			'shop_code' => $shopCode,
			'pickup_no' => $pickupNo,
			'prefix' => $prefix, 'seq' => $seq,
			'order_id' => (int)$orderId,
			'source' => $source, 'table_no' => (string)$tableNo,
			'status' => '制作中', 'created_by' => (string)$opName,
		])->execute();
		return $pickupNo;
	}


	/** 行结构 */
	private function pickupRow($r)
	{
		$tn = (string)$r['table_no'];
		$tnDisp = ctype_digit($tn) ? (ltrim($tn, '0') === '' ? '0' : ltrim($tn, '0')) : $tn;
		return [
			'id'        => (int)$r['id'],
			'pickupNo'  => $r['pickup_no'],
			'source'    => $r['source'],
			'tableNo'   => $tn,
			'tableDisp' => $r['source'] === '堂食' ? $tnDisp . '号桌' : ($r['source'] === '外带' ? '到店自取' : '线上单自取'),
			'status'    => $r['status'],
			'callCount' => (int)$r['call_count'],
			'createdAt' => date('H:i', strtotime($r['created_at'])),
			'cookedAt'  => $r['cooked_at'] ? date('H:i', strtotime($r['cooked_at'])) : '',
			'calledAt'  => $r['called_at'] ? date('H:i', strtotime($r['called_at'])) : '',
			'servedAt'  => $r['served_at'] ? date('H:i', strtotime($r['served_at'])) : '',
			'waitSec'   => $r['served_at']
				? max(0, strtotime($r['served_at']) - strtotime($r['created_at']))
				: max(0, time() - strtotime($r['created_at'])),
		];
	}


	/** 叫号取餐主页数据 路由：index.php?r=tblgoods/pickup-list */
	public function actionPickupList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();

		$page = max(1, (int)($data['page'] ?? 1));
		$pageSize = min(50, max(1, (int)($data['pageSize'] ?? 10)));
		$today0 = date('Y-m-d 00:00:00');
		$base = [':c' => $shopCode];

		// 正在叫号：最近一次「已叫号」未取
		$calling = $db->createCommand(
			"SELECT * FROM tbl_pickups WHERE shop_code = :c AND status = '已叫号' AND source <> '堂食'
			   ORDER BY called_at DESC, id DESC LIMIT 1", $base)->queryOne();

		// 待取餐队列（每页 10 条）：已叫号优先 → 已出餐待叫号 → 制作中
		$total = (int)$db->createCommand(
			"SELECT COUNT(*) FROM tbl_pickups
			   WHERE shop_code = :c AND source <> '堂食' AND status IN ('制作中','待叫号','已叫号')", $base)->queryScalar();
		$pages = max(1, (int)ceil($total / $pageSize));
		if ($page > $pages) { $page = $pages; }
		$offset = ($page - 1) * $pageSize;

		$queue = [];
		foreach ($db->createCommand(
			"SELECT * FROM tbl_pickups
			   WHERE shop_code = :c AND source <> '堂食' AND status IN ('制作中','待叫号','已叫号')
			   ORDER BY FIELD(status,'已叫号','待叫号','制作中'), created_at ASC, id ASC
			   LIMIT $offset, $pageSize", $base)->queryAll() as $r) {
			$queue[] = $this->pickupRow($r);
		}

		// 今日概况
		$dayCond = "shop_code = :c AND source <> '堂食' AND created_at >= :t0";
		$served = $db->createCommand(
			"SELECT COUNT(*) AS cnt, COALESCE(AVG(TIMESTAMPDIFF(SECOND, created_at, served_at)),0) AS avgWait
			   FROM tbl_pickups WHERE $dayCond AND status = '已取餐'",
			[':c' => $shopCode, ':t0' => $today0])->queryOne();
		$callingCnt = (int)$db->createCommand(
			"SELECT COUNT(*) FROM tbl_pickups WHERE $dayCond AND status = '已叫号'",
			[':c' => $shopCode, ':t0' => $today0])->queryScalar();

		$hours = (string)$db->createCommand(
			"SELECT business_hours FROM tbl_sys_shop_info WHERE shop_code = :c LIMIT 1", $base)->queryScalar();
		if ($hours === '') { $hours = '10:00~22:00'; }

		// 最近已取餐（今日最新 8 条）
		$recent = [];
		foreach ($db->createCommand(
			"SELECT * FROM tbl_pickups WHERE $dayCond AND status = '已取餐'
			   ORDER BY served_at DESC, id DESC LIMIT 8",
			[':c' => $shopCode, ':t0' => $today0])->queryAll() as $r) {
			$recent[] = $this->pickupRow($r);
		}

		return $this->bossOk([
			'calling' => $calling ? $this->pickupRow($calling) : null,
			'queue' => ['list' => $queue, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize, 'pages' => $pages],
			'summary' => [
				'servedCount' => (int)$served['cnt'],
				'waitingCount' => $total,
				'avgWaitSec' => (int)round((float)$served['avgWait']),
				'callingNotTaken' => $callingCnt,
				'businessHours' => $hours,
			],
			'recent' => $recent,
		]);
	}


	/** 出餐（制作中 → 已出餐·待叫号） 路由：index.php?r=tblgoods/pickup-cook */
	public function actionPickupCook()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();
		$id = (int)($data['id'] ?? 0);

		$r = $db->createCommand('SELECT * FROM tbl_pickups WHERE id = :id AND shop_code = :c',
			[':id' => $id, ':c' => $shopCode])->queryOne();
		if (!$r) { return $this->bossFail('取餐记录不存在'); }
		if ($r['status'] !== '制作中') { return $this->bossFail('该单当前状态不是「制作中」'); }

		$db->createCommand()->update('tbl_pickups',
			['status' => '待叫号', 'cooked_at' => date('Y-m-d H:i:s')], ['id' => $id])->execute();
		$this->writeOpLog((string)($data['operatorNo'] ?? ''), '取餐出餐',
			$r['pickup_no'], $r['source'] . ' · ' . $r['table_no'], '', (string)($data['device'] ?? ''), (string)($data['operatorName'] ?? ''));
		return $this->bossOk(['id' => $id, 'status' => '待叫号']);
	}


	/** 叫号 / 重新叫号（→ 已叫号，次数+1） 路由：index.php?r=tblgoods/pickup-call */
	public function actionPickupCall()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();
		$id = (int)($data['id'] ?? 0);

		$r = $db->createCommand('SELECT * FROM tbl_pickups WHERE id = :id AND shop_code = :c',
			[':id' => $id, ':c' => $shopCode])->queryOne();
		if (!$r) { return $this->bossFail('取餐记录不存在'); }
		if (in_array($r['status'], ['制作中', '已取餐'], true)) {
			return $this->bossFail($r['status'] === '制作中' ? '请先出餐再叫号' : '该单已取餐');
		}

		$db->createCommand()->update('tbl_pickups', [
			'status' => '已叫号',
			'call_count' => (int)$r['call_count'] + 1,
			'called_at' => date('Y-m-d H:i:s'),
		], ['id' => $id])->execute();
		$this->writeOpLog((string)($data['operatorNo'] ?? ''), '取餐叫号',
			$r['pickup_no'], $r['source'] . ' · ' . $r['table_no'] . ' · 第' . ((int)$r['call_count'] + 1) . '次', '', (string)($data['device'] ?? ''), (string)($data['operatorName'] ?? ''));
		$nr = $db->createCommand('SELECT * FROM tbl_pickups WHERE id = :id', [':id' => $id])->queryOne();
		return $this->bossOk($this->pickupRow($nr));
	}


	/** 顾客已取餐（→ 已取餐） 路由：index.php?r=tblgoods/pickup-serve */
	public function actionPickupServe()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();
		$id = (int)($data['id'] ?? 0);

		$r = $db->createCommand('SELECT * FROM tbl_pickups WHERE id = :id AND shop_code = :c',
			[':id' => $id, ':c' => $shopCode])->queryOne();
		if (!$r) { return $this->bossFail('取餐记录不存在'); }
		if ($r['status'] === '已取餐') { return $this->bossFail('该单已取餐'); }

		$db->createCommand()->update('tbl_pickups', [
			'status' => '已取餐', 'served_at' => date('Y-m-d H:i:s'),
			'served_by' => (string)($data['operatorName'] ?? ''),
		], ['id' => $id])->execute();
		$this->writeOpLog((string)($data['operatorNo'] ?? ''), '顾客已取餐',
			$r['pickup_no'], $r['source'] . ' · ' . $r['table_no'], '', (string)($data['device'] ?? ''), (string)($data['operatorName'] ?? ''));
		return $this->bossOk(['id' => $id, 'status' => '已取餐']);
	}


	/* ---------------- 挂账管理（credit-*，10-03 真实化） ---------------- */

	/** 挂账列表（分页 10/页 + 搜索 + 汇总） 路由：index.php?r=tblgoods/credit-list */
	public function actionCreditList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();

		$page = max(1, (int)($data['page'] ?? 1));
		$pageSize = min(100, max(1, (int)($data['pageSize'] ?? 10)));
		$keyword = preg_replace('/\s+/', '', trim((string)($data['keyword'] ?? '')));

		$where = ['shop_code = :c'];
		$params = [':c' => $shopCode];
		if ($keyword !== '') {
			$where[] = '(CustomerName LIKE :kw OR OrderNo LIKE :kw OR ContactName LIKE :kw OR ContactPhone LIKE :kw)';
			$params[':kw'] = '%' . $keyword . '%';
		}
		$whereSql = implode(' AND ', $where);

		$total = (int)$db->createCommand("SELECT COUNT(*) FROM tbl_credits WHERE $whereSql", $params)->queryScalar();
		$pages = max(1, (int)ceil($total / $pageSize));
		if ($page > $pages) $page = $pages;
		$offset = ($page - 1) * $pageSize;

		$today = date('Y-m-d');
		$rows = $db->createCommand(
			"SELECT Id, OrderNo, CustomerName, ContactName, ContactPhone, Amount, PaidAmount,
				CreditTime, DueDate, Status, remark, settled_at,
				(Status <> '已结清' AND DueDate < :td) AS isOverdue,
				CASE WHEN Status <> '已结清' AND DueDate < :td2 THEN DATEDIFF(:td3, DueDate) ELSE 0 END AS overdueDays
			 FROM tbl_credits WHERE $whereSql
			 ORDER BY (Status <> '已结清' AND DueDate < :td4) DESC, DueDate ASC, Id DESC
			 LIMIT $pageSize OFFSET $offset",
			array_merge($params, [':td' => $today, ':td2' => $today, ':td3' => $today, ':td4' => $today])
		)->queryAll();

		$list = [];
		foreach ($rows as $r) {
			$list[] = [
				'id' => (int)$r['Id'],
				'orderNo' => $r['OrderNo'],
				'customerName' => $r['CustomerName'],
				'contactName' => (string)$r['ContactName'],
				'contactPhone' => (string)$r['ContactPhone'],
				'amount' => (float)$r['Amount'],
				'paidAmount' => (float)$r['PaidAmount'],
				'remainAmount' => round((float)$r['Amount'] - (float)$r['PaidAmount'], 2),
				'creditTime' => $r['CreditTime'],
				'dueDate' => $r['DueDate'],
				'status' => $r['Status'],
				'remark' => (string)$r['remark'],
				'settledAt' => $r['settled_at'],
				'isOverdue' => (bool)$r['isOverdue'],
				'overdueDays' => (int)$r['overdueDays'],
			];
		}

		// 汇总（全店，不受分页/搜索影响）
		$s = $db->createCommand(
			"SELECT
				IFNULL(SUM(Status <> '已结清'), 0) AS unpaidCnt,
				IFNULL(SUM(CASE WHEN Status <> '已结清' THEN Amount - PaidAmount ELSE 0 END), 0) AS unpaidAmt,
				COUNT(DISTINCT CASE WHEN Status <> '已结清' THEN CustomerName END) AS customerCnt,
				IFNULL(SUM(Status <> '已结清' AND DueDate < :td), 0) AS overdueCnt,
				IFNULL(SUM(CASE WHEN Status <> '已结清' AND DueDate < :td2 THEN Amount - PaidAmount ELSE 0 END), 0) AS overdueAmt,
				IFNULL(MAX(CASE WHEN Status <> '已结清' AND DueDate < :td3 THEN DATEDIFF(:td4, DueDate) ELSE 0 END), 0) AS maxOverdueDays,
				IFNULL(SUM(CASE WHEN CreditTime >= :m0 THEN Amount ELSE 0 END), 0) AS monthCredit,
				IFNULL(SUM(CASE WHEN settled_at >= :m1 THEN Amount ELSE 0 END), 0) AS monthSettled
			 FROM tbl_credits WHERE shop_code = :c",
			[':c' => $shopCode, ':td' => $today, ':td2' => $today, ':td3' => $today, ':td4' => $today, ':m0' => date('Y-m-01'), ':m1' => date('Y-m-01')]
		)->queryOne();

		return $this->bossOk([
			'list' => $list, 'total' => $total, 'page' => $page,
			'pageSize' => $pageSize, 'pages' => $pages,
			'summary' => [
				'unpaidCount' => (int)$s['unpaidCnt'],
				'unpaidAmount' => (float)$s['unpaidAmt'],
				'customerCount' => (int)$s['customerCnt'],
				'overdueCount' => (int)$s['overdueCnt'],
				'overdueAmount' => (float)$s['overdueAmt'],
				'maxOverdueDays' => (int)$s['maxOverdueDays'],
				'monthCredit' => (float)$s['monthCredit'],
				'monthSettled' => (float)$s['monthSettled'],
			],
		]);
	}


	/** 挂账结清 路由：index.php?r=tblgoods/credit-settle */
	public function actionCreditSettle()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();

		$id = (int)($data['id'] ?? 0);
		$row = $db->createCommand(
			"SELECT Id, OrderNo, CustomerName, Amount, Status FROM tbl_credits WHERE Id = :id AND shop_code = :c",
			[':id' => $id, ':c' => $shopCode]
		)->queryOne();
		if (!$row) return $this->bossFail('挂账记录不存在');
		if ($row['Status'] === '已结清') return $this->bossFail('该笔已结清，无需重复操作');

		$db->createCommand(
			"UPDATE tbl_credits SET Status = '已结清', PaidAmount = Amount, settled_at = :t WHERE Id = :id",
			[':t' => date('Y-m-d H:i:s'), ':id' => $id]
		)->execute();

		$this->writeOpLog(
			(string)($data['operatorNo'] ?? ''), '挂账结清', $row['OrderNo'],
			$row['CustomerName'] . ' ¥' . number_format((float)$row['Amount'], 2),
			'', (string)($data['device'] ?? '收银台'), (string)($data['operatorName'] ?? '')
		);
		return $this->bossOk(['id' => $id]);
	}


	/** 新增挂账 路由：index.php?r=tblgoods/credit-save */
	public function actionCreditSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();

		$customerName = trim((string)($data['customerName'] ?? ''));
		$amount = round((float)($data['amount'] ?? 0), 2);
		$dueDate = trim((string)($data['dueDate'] ?? ''));
		if ($customerName === '') return $this->bossFail('请填写客户名称');
		if ($amount <= 0) return $this->bossFail('挂账金额必须大于 0');
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dueDate)) return $this->bossFail('请选择约定结清日期');

		// 单号 GZ+Ymd-NNN 本店当日递增
		$day = date('Ymd');
		$max = (int)$db->createCommand(
			"SELECT MAX(CAST(SUBSTRING_INDEX(OrderNo, '-', -1) AS UNSIGNED)) FROM tbl_credits
			 WHERE shop_code = :c AND OrderNo LIKE :p",
			[':c' => $shopCode, ':p' => 'GZ' . $day . '-%']
		)->queryScalar();
		$no = 'GZ' . $day . '-' . sprintf('%03d', $max + 1);

		$db->createCommand()->insert('tbl_credits', [
			'shop_code' => $shopCode,
			'OrderNo' => $no,
			'CustomerName' => $customerName,
			'event_desc' => trim((string)($data['eventDesc'] ?? '')) ?: null,
			'ContactName' => trim((string)($data['contactName'] ?? '')) ?: null,
			'ContactPhone' => trim((string)($data['contactPhone'] ?? '')) ?: null,
			'Amount' => $amount,
			'PaidAmount' => 0,
			'CreditTime' => date('Y-m-d H:i:s'),
			'DueDate' => $dueDate,
			'Status' => '未结清',
			'remark' => trim((string)($data['remark'] ?? '')) ?: null,
			'created_at' => date('Y-m-d H:i:s'),
		])->execute();
		$id = (int)$db->getLastInsertID();

		$this->writeOpLog(
			(string)($data['operatorNo'] ?? ''), '新增挂账', $no,
			$customerName . ' ¥' . number_format($amount, 2) . ' · 约定 ' . $dueDate,
			'', (string)($data['device'] ?? '收银台'), (string)($data['operatorName'] ?? '')
		);
		return $this->bossOk(['id' => $id, 'orderNo' => $no]);
	}


	/** 批量催收（记录日志并返回超期统计） 路由：index.php?r=tblgoods/credit-remind */
	public function actionCreditRemind()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();

		$cnt = (int)$db->createCommand(
			"SELECT COUNT(*) FROM tbl_credits WHERE shop_code = :c AND Status <> '已结清' AND DueDate < :td",
			[':c' => $shopCode, ':td' => date('Y-m-d')]
		)->queryScalar();
		if ($cnt === 0) return $this->bossFail('当前没有超期挂账，无需催收');

		$this->writeOpLog(
			(string)($data['operatorNo'] ?? ''), '挂账批量催收', '超期 ' . $cnt . ' 笔',
			'向 ' . $cnt . ' 位超期客户发送催收提醒',
			'', (string)($data['device'] ?? '收银台'), (string)($data['operatorName'] ?? '')
		);
		return $this->bossOk(['reminded' => $cnt]);
	}


	/* ---------------- 系统设置（settings-*，设计稿 18/42/48/49/43/44/45/51/71） ---------------- */

	/** 收银端 POS 设置默认值（pos_settings JSON） */
	private function posSettingsDefaults()
	{
		return [
			'cashier' => [
				'autoEnter' => false,          // 开机自动进入收银台
				'autoCashbox' => true,         // 结账后自动弹钱箱
				'receiptCount' => 1,           // 小票自动打印份数
				'roundMode' => 'jiao',         // 抹零 none/jiao/yuan
				'maxDiscount' => 20,           // 整单折扣上限 %
				'callPrefix' => 'A-',          // 取餐号前缀
				'allowNegative' => false,      // 允许负库存售卖
				'forceCashCheck' => true,      // 交接班强制点钞
				'cancelRequirePassword' => true, // 撤台/撤单需要密码（所有角色都要验密）
			],
			'hours' => [
				'segments' => [                // 每日营业时段（最多 4 段）
					['name' => '午市', 'start' => '10:00', 'end' => '14:00'],
					['name' => '晚市', 'start' => '17:00', 'end' => '22:00'],
				],
				'crossDay' => false,           // 跨零点营业
				'autoSwitch' => true,          // 按时段自动切换状态
				'offShowRest' => true,         // 非营业时段扫码点餐显示「休息中」
				'offlineAccept' => true,       // 关店中暂停线上接单
				'closeRemind' => true,         // 关店前提醒未结订单
			],
			'display' => [
				'cardLayout' => 'imgTop',      // imgTop/imgLeft/textOnly
				'perRow' => 4,                 // 每行卡片数 3-6
				'cardSize' => '中',            // 大/中/小
				'fontSize' => '中',            // 大/中/小
				'showMonthSales' => true,      // 显示月售
				'showStock' => true,           // 显示库存余量
			],
			'license' => [
				'edition' => '终身版',         // 试用版/终身版
				'activated' => true,
				'activatedAt' => '2026-03-11',
				'deviceNo' => 'POS-A1B2C3',
				'remindExpire' => true,        // 到期前提醒
				'expireRestrict' => true,      // 到期后限制
				'renewRestore' => true,        // 续费后自动恢复
			],
		];
	}


	/** 读取 POS 设置（默认值深合并） */
	private function posSettings($shopCode)
	{
		$raw = $this->shopSetting($shopCode, 'pos_settings', '');
		$saved = $raw !== '' ? json_decode($raw, true) : [];
		if (!is_array($saved)) $saved = [];
		return $this->settingsDeepMerge($this->posSettingsDefaults(), $saved);
	}


	private function settingsDeepMerge(array $base, array $over)
	{
		foreach ($over as $k => $v) {
			if (is_array($v) && isset($base[$k]) && is_array($base[$k]) && array_keys($v) !== range(0, count($v) - 1)) {
				$base[$k] = $this->settingsDeepMerge($base[$k], $v);
			} else {
				$base[$k] = $v;
			}
		}
		return $base;
	}


	/** 支付方式默认清单（表为空时自动播种） */
	private function ensurePaymentMethods($shopCode)
	{
		$db = \Yii::$app->db;
		$cnt = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_payment_methods')->queryScalar();
		if ($cnt > 0) return;
		$defaults = [
			['现金', '现金', 1, 0, 0, 1, 1],
			['扫码支付', '扫码', 0, 1, 0, 1, 2],
			['银行卡', '银行卡', 1, 1, 0, 1, 3],
			['会员余额', '会员', 0, 1, 0, 1, 4],
			['团购券核销', '团购券', 0, 1, 0, 1, 5],
			['挂账', '挂账', 0, 0, 0, 0, 6],
		];
		foreach ($defaults as $d) {
			$db->createCommand()->insert('tbl_payment_methods', [
				'name' => $d[0], 'type' => $d[1], 'count_in_cash' => $d[2],
				'open_to_customer' => $d[3], 'is_custom' => $d[4],
				'enabled' => $d[5], 'sort_order' => $d[6],
			])->execute();
		}
	}


	/** 设置总读取 路由：index.php?r=tblgoods/settings-get */
	public function actionSettingsGet()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();

		$shop = $db->createCommand(
			'SELECT shop_name, shop_code, business_type, phone, business_hours, address,
					invoice_title, logo_path, license_path, food_license_path,
					wifi_name, wifi_password, shop_intro
			 FROM tbl_sys_shop_info WHERE shop_code = :c LIMIT 1',
			[':c' => $shopCode]
		)->queryOne();

		$this->ensurePaymentMethods($shopCode);
		$payments = [];
		foreach ($db->createCommand('SELECT id, name, type, count_in_cash, open_to_customer, is_custom, enabled, sort_order, remark FROM tbl_payment_methods ORDER BY sort_order, id')->queryAll() as $r) {
			$payments[] = [
				'id' => (int)$r['id'], 'name' => $r['name'], 'type' => $r['type'],
				'countInCash' => (bool)$r['count_in_cash'], 'openToCustomer' => (bool)$r['open_to_customer'],
				'isCustom' => (bool)$r['is_custom'], 'enabled' => (bool)$r['enabled'],
				'remark' => (string)$r['remark'],
			];
		}

		// 本机数据概况（真实统计）
		$stats = [
			'products' => (int)$db->createCommand('SELECT COUNT(*) FROM tbl_products WHERE shop_code = :c', [':c' => $shopCode])->queryScalar(),
			'members' => (int)$db->createCommand('SELECT COUNT(*) FROM tbl_members WHERE shop_code = :c', [':c' => $shopCode])->queryScalar(),
			'orders' => (int)$db->createCommand('SELECT COUNT(*) FROM tbl_orders WHERE shop_code = :c', [':c' => $shopCode])->queryScalar(),
		];

		return $this->bossOk([
			'shop' => $shop ?: null,
			'pos' => $this->posSettings($shopCode),
			'payments' => $payments,
			'stats' => $stats,
		]);
	}


	/** 设置保存 路由：index.php?r=tblgoods/settings-save */
	public function actionSettingsSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();

		// 店铺主数据
		if (isset($data['shop']) && is_array($data['shop'])) {
			$s = $data['shop'];
			$allowed = ['shop_name', 'business_type', 'phone', 'business_hours', 'address', 'invoice_title', 'logo_path', 'license_path', 'food_license_path', 'wifi_name', 'wifi_password', 'shop_intro'];
			$upd = [];
			foreach ($allowed as $col) {
				if (array_key_exists($col, $s)) $upd[$col] = trim((string)$s[$col]) ?: null;
			}
			if (!empty($upd)) {
				$upd['updated_at'] = date('Y-m-d H:i:s');
				$db->createCommand()->update('tbl_sys_shop_info', $upd, ['shop_code' => $shopCode])->execute();
			}
		}

		// POS 设置（整包覆盖到 pos_settings）
		if (isset($data['pos']) && is_array($data['pos'])) {
			$merged = $this->settingsDeepMerge($this->posSettings($shopCode), $data['pos']);
			$this->setShopSetting($shopCode, 'pos_settings', json_encode($merged, JSON_UNESCAPED_UNICODE));
		}

		$this->writeOpLog(
			(string)($data['operatorNo'] ?? ''), '修改系统设置',
			(string)($data['section'] ?? ''), '门店 ' . $shopCode,
			'', (string)($data['device'] ?? '收银台'), (string)($data['operatorName'] ?? '')
		);
		return $this->bossOk(['saved' => true]);
	}


	/** 支付方式开关 路由：index.php?r=tblgoods/settings-payment-toggle */
	public function actionSettingsPaymentToggle()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();

		$id = (int)($data['id'] ?? 0);
		$field = ($data['field'] ?? '') === 'openToCustomer' ? 'open_to_customer' : 'enabled';
		$value = !empty($data['value']) ? 1 : 0;
		$n = $db->createCommand(
			"UPDATE tbl_payment_methods SET $field = :v WHERE id = :id",
			[':v' => $value, ':id' => $id]
		)->execute();
		if (!$n) return $this->bossFail('支付方式不存在');

		$name = (string)$db->createCommand('SELECT name FROM tbl_payment_methods WHERE id = :id', [':id' => $id])->queryScalar();
		$this->writeOpLog(
			(string)($data['operatorNo'] ?? ''), '支付方式开关', $name,
			($field === 'enabled' ? '启用' : '对顾客开放') . ' → ' . ($value ? '开' : '关'),
			'', (string)($data['device'] ?? '收银台'), (string)($data['operatorName'] ?? '')
		);
		return $this->bossOk(['id' => $id, 'field' => $field, 'value' => (bool)$value]);
	}}
