<?php

namespace app\controllers;

use app\models\Tblgoods;
use app\models\Tblorders;
use app\models\TblTables;
use app\models\TblCheckoutRequest;
use app\models\TblShift;
use app\models\TblStock;
use app\models\TblOrdersTongji;
use app\models\TblOrderItems;
use yii\helpers\Json;

class TblgoodsController extends \yii\web\Controller
{
	use AuthGate;

	// 纯无状态 API（Bearer / 机器码 / KDS 自定义 header 鉴权，无 cookie/session），CSRF 不适用；决策依据见 controllers/AuthGate.php 头注
	public $enableCsrfValidation = false;

	/**
	 * L0 公开白名单：无需任何凭据。
	 * - 登录入口（login/boss-login/kds-login 自带防爆破/密码校验）
	 * - 顾客扫码点餐 H5（顾客手机无凭据，业务上必须匿名）
	 * - KDS 后厨屏（action 内部已做 X-Kds-Token 设备鉴权，kds-login/ping 除外）
	 * - bind-verify：新设备绑定，凭 8 位一次性绑定码（10 分钟有效）
	 */
	protected function publicRoutes()
	{
		return [
			'ping', 'login', 'boss-login', 'sms-login', 'sms-send', 'kds-login', 'kds-ping', 'bind-verify',
			'shop-info', 'table-list', 'pos-menu', 'table-open', 'table-order-submit', 'table-order-detail',
			'pos-order-pay-info', 'pos-pay-methods',
			'h5-member-login', 'h5-member-sendcode', 'h5-claim-coupon', 'h5-promo-coupons', 'h5-order-status',
			'kds-device-get', 'kds-device-save', 'kds-poll', 'kds-prep', 'kds-revert',
			'kds-flag', 'kds-return-ack', 'kds-print',
			// 资质图片上传（收银台设置页浏览器直传，不带自定义头；仅限内网 + 2MB 白名单放行）
			'upload-image',
		];
	}

	/**
	 * L1.5 订单凭据路由：收款必须「登录令牌 / 绑定设备 / 订单 orderKey」三者其一。
	 * 顾客 H5 凭下单时签发的 orderKey 支付自己的订单；
	 * 防止局域网内任意人对任意 orderId 伪造收款 / 免密结账。
	 */
	protected function orderKeyRoutes()
	{
		return ['pos-order-pay', 'table-checkout'];
	}

	/**
	 * L2 必须登录令牌：资金冲退 / 员工权限 / 系统配置 / 打印档口配置 / 库存写 / 会员卡务。
	 * 收银端与点餐宝登录后自动携带 token，正常业务不受影响。
	 * （含 ProductController 的写操作 id，两控制器共用本清单）
	 */
	protected function tokenRoutes()
	{
		return [
			// 退款 / 退卡 / 退菜（资金冲退）
			'pos-order-refund', 'pos-refund-approve', 'order-item-return',
			// 员工与权限管理
			'staff-create', 'staff-delete', 'staff-toggle', 'staff-reset-pwd', 'staff-perms-save',
			'role-delete', 'role-save', 'level-save', 'level-reset',
			// 系统设置
			'settings-save', 'settings-payment-toggle', 'settings-reset', 'service-fee-save', 'oplog-clear',
			// 打印机 / 档口配置
			'printer-save', 'printer-delete', 'printer-toggle', 'printer-set-default',
			'stall-save', 'stall-auto', 'stall-map-save',
			// 库存写操作
			'stock-count-create', 'stock-count-save', 'stock-count-submit',
			'stock-purchase-save', 'stock-purchase-stockin', 'stock-return',
			'stock-settings-save', 'stock-supplier-save', 'stock-supplier-toggle',
			// 会员资金与卡务
			'member-recharge', 'member-refund-card', 'credit-save', 'credit-settle', 'credits-settle',
			'deposits-verify', 'member-coupon-issue',
			// 商品写操作（ProductController）
			'save', 'price', 'batch-price', 'toggle', 'stock',
			'category-add', 'category-delete', 'category-rename',
			'combo-delete', 'combo-save', 'combo-toggle', 'promo-save', 'promo-toggle', 'promo-copy',
			// 桌台删除（TableController）
			'delete',
			// 规格加料写操作（SpecController）
			'group-save', 'group-delete', 'addon-save', 'addon-delete',
		];
	}

	/**
	 * 跨域放行：老板助手 H5、点餐 H5 等网页端与收银服务不同源，
	 * 浏览器会先发 OPTIONS 预检，这里统一放行并带上常用请求头。
	 */
	public function beforeAction($action)
	{
		$res = \Yii::$app->response;
		$res->headers->set('Access-Control-Allow-Origin', '*');
		$res->headers->set('Access-Control-Allow-Headers', 'Authorization, Content-Type, X-Machine-Code, X-Kds-Token, X-Requested-With');
		$res->headers->set('Access-Control-Allow-Methods', 'GET, POST, PUT, DELETE, OPTIONS');

		if (\Yii::$app->request->method === 'OPTIONS') {
			$res->statusCode = 200;
			$res->format = \yii\web\Response::FORMAT_JSON;
			$res->data = ['code' => 200, 'message' => 'ok'];
			return false;
		}

		// ===== 接口鉴权防火墙（三级：公开白名单 / 设备绑定 / 登录令牌） =====
		if (!$this->authGate($action->id)) {
			return false;
		}

		return parent::beforeAction($action);
	}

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

	/* ===================== 店铺绑定 ===================== */

	/** 设备机器码：收银端每次请求都通过请求头 X-Machine-Code 带上 */
	private function machineCode()
	{
		$h = (string)\Yii::$app->request->headers->get('X-Machine-Code', '');
		return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $h));
	}

	/**
	 * 当前设备绑定的店铺编号（数据隔离的依据）。
	 * 有绑定记录 → 取绑定的店铺；没有绑定 → 回落默认店铺（存量老数据都在默认店铺下，保证兼容）。
	 * 换绑后：旧数据仍在原店铺，新写入的数据归新店铺。
	 */
	protected function currentShopCode($default = 'SH-1027')
	{
		$mc = $this->machineCode();
		if ($mc !== '') {
			$row = \Yii::$app->db->createCommand(
				'SELECT shop_code FROM tbl_device_binds WHERE machine_code = :m AND status = :s ORDER BY id DESC LIMIT 1',
				[':m' => $mc, ':s' => '正常'])->queryOne();
			if ($row) return $row['shop_code'];
		}
		return $default;
	}

	/** 按工号/手机号查「本店铺」员工（数据隔离：跨店工号在本机不可见、不可操作） */
	private function findCashier($employeeNo)
	{
		return \app\models\TblCashiers::find()
			->where([
				'and',
				['or', ['employee_no' => $employeeNo], ['phone' => $employeeNo]],
				['shop_code' => $this->currentShopCode()],
			])->one();
	}

	/**
	 * 角色的数据范围（tbl_roles.data_scope）
	 * 这是「老板 vs 店长」的唯一区别：老板 = all（全部门店），其余默认 shop（仅本店）。
	 * 查表而非硬编码角色名，新增角色时无需改代码。
	 * @return string 'all' | 'shop'
	 */
	private function roleScope($roleName)
	{
		$roleName = (string)$roleName;
		if ($roleName === '') {
			return 'shop';
		}
		$scope = \Yii::$app->db->createCommand(
			'SELECT data_scope FROM tbl_roles WHERE `name` = :n LIMIT 1',
			[':n' => $roleName])->queryScalar();
		return $scope === 'all' ? 'all' : 'shop';
	}

	/** 该角色是否跨门店（老板） */
	private function isCrossShop($roleName)
	{
		return $this->roleScope($roleName) === 'all';
	}

	/**
	 * 按角色解析可见的店铺编号
	 * @return array ['all' => bool, 'codes' => string[]]  all=true 表示不限门店
	 */
	private function scopeShopCodes($roleName, $ownShopCode)
	{
		if ($this->isCrossShop($roleName)) {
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

	/* ===================== H5 扫码点餐（顾客端）=====================
	   与收银端共用同一套数据与桌台/订单/会员接口，差异：
	   1) 顾客手机没有机器码：桌台接口靠 shopCode 参数或回落默认店；
	   2) 会员登录用「手机号 + 短信验证码」（tbl_sms_codes，未接网关时 devCode 直接回传）；
	   3) 只读公开信息 + 下单/支付复用 table-open / table-order-submit / pos-order-pay。
	*/

	/**
	 * H5 会员验证码下发 路由：index.php?r=tblgoods/h5-member-sendcode
	 * POST JSON: { phone }
	 * 与老板端验证码同一套 tbl_sms_codes 机制（60 秒频控、5 分钟有效、旧码作废）；
	 * 未接短信网关时 devMode=true + devCode 直接回传（与 boss-login 一致的做法）。
	 */
	public function actionH5MemberSendcode()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data  = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$phone = preg_replace('/\D/', '', (string)($data['phone'] ?? ''));
		if (!preg_match('/^1[3-9]\d{9}$/', $phone)) {
			return ['success' => false, 'message' => '请输入正确的手机号'];
		}

		$db = \Yii::$app->db;
		$now = date('Y-m-d H:i:s');

		// 频控：同一手机号 60 秒内只能发一次
		$last = $db->createCommand(
			'SELECT created_at FROM tbl_sms_codes WHERE phone = :p ORDER BY id DESC LIMIT 1',
			[':p' => $phone])->queryScalar();
		if ($last && (time() - strtotime($last)) < 60) {
			$wait = 60 - (time() - strtotime($last));
			return ['success' => false, 'message' => "发送过于频繁，请 {$wait} 秒后再试"];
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
			'scene'      => '会员点餐',
			'shop_code'  => $this->currentShopCode(),
			'send_count' => 1,
			'try_count'  => 0,
			'ip'         => \Yii::$app->request->userIP,
			'created_at' => $now,
			'expires_at' => date('Y-m-d H:i:s', time() + $minutes * 60),
		])->execute();

		\Yii::info("H5 会员点餐验证码下发 {$phone} → {$code}", 'h5-sms');

		return ['success' => true, 'message' => '验证码已发送', 'data' => [
			'phone'     => $phone,
			'expiresIn' => $minutes * 60,
			'devMode'   => true,
			'devCode'   => $code,   // 未接短信网关，开发态直接回传
		]];
	}

	/**
	 * H5 会员验证码登录 路由：index.php?r=tblgoods/h5-member-login
	 * POST JSON: { phone, code }
	 * 校验 tbl_sms_codes → 按手机号匹配本店会员（复用 memberLookupCore 的三种匹配）；
	 * 验证通过后该验证码作废（防重放）。
	 */
	public function actionH5MemberLogin()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data  = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$phone = preg_replace('/\D/', '', (string)($data['phone'] ?? ''));
		$code  = preg_replace('/\D/', '', (string)($data['code'] ?? ''));
		if (!preg_match('/^1[3-9]\d{9}$/', $phone) || strlen($code) !== 6) {
			return ['success' => false, 'message' => '请输入手机号和 6 位验证码'];
		}

		$db = \Yii::$app->db;
		$row = $db->createCommand(
			'SELECT * FROM tbl_sms_codes WHERE phone = :p AND code = :c AND used_at IS NULL ORDER BY id DESC LIMIT 1',
			[':p' => $phone, ':c' => $code])->queryOne();
		if (!$row) {
			return ['success' => false, 'message' => '验证码错误或已使用'];
		}
		if (!empty($row['expires_at']) && date('Y-m-d H:i:s') > $row['expires_at']) {
			return ['success' => false, 'message' => '验证码已过期，请重新获取'];
		}
		// 尝试次数限制
		$tries = (int)$row['try_count'] + 1;
		if ($tries > 5) {
			return ['success' => false, 'message' => '尝试次数过多，请重新获取验证码'];
		}
		$db->createCommand()->update('tbl_sms_codes', ['try_count' => $tries], ['id' => (int)$row['id']])->execute();

		// 验证通过 → 作废验证码
		$db->createCommand()->update('tbl_sms_codes', ['used_at' => date('Y-m-d H:i:s')], ['id' => (int)$row['id']])->execute();

		// 按手机号明文匹配本店会员
		$digits = $phone;
		$shop = $this->currentShopCode();
		$m = $db->createCommand(
			'SELECT id, card_no, name, phone, level, balance, gift_balance, points, status
			   FROM tbl_members WHERE shop_code = :c AND phone = :p LIMIT 1',
			[':c' => $shop, ':p' => $digits])->queryOne();
		if (!$m) {
			return ['success' => false, 'message' => '该手机号尚未注册会员，可直接点餐'];
		}
		if (trim((string)$m['status']) === '已退卡') {
			return ['success' => false, 'message' => '该会员卡已退卡，无法登录'];
		}

		return ['success' => true, 'message' => '登录成功', 'data' => [
			'id'      => (int)$m['id'],
			'cardNo'  => (string)$m['card_no'],
			'name'    => (string)$m['name'],
			'phone'   => (string)$m['phone'],
			'level'   => (string)$m['level'],
			'balance' => round((float)$m['balance'], 2),
			'giftBalance' => round((float)$m['gift_balance'], 2),
			'points'  => (int)$m['points'],
			// 等级折扣率（95.00 → 0.95；未配置 = 1 不打折），与 pos-member-lookup 口径一致
			'levelRate' => (function () use ($shop, $m) {
				$lv = \Yii::$app->db->createCommand(
					'SELECT discount FROM tbl_member_level WHERE shop_code = :c AND name = :n',
					[':c' => $shop, ':n' => (string)$m['level']])->queryOne();
				return $lv ? round((float)$lv['discount'] / 100, 4) : 1;
			})(),
		]];
	}

	/**
	 * H5 订单状态（订单详情/同步状态/进度 timeline 共用）
	 * 路由：index.php?r=tblgoods/h5-order-status
	 * POST JSON: { orderId }
	 * 返回：订单 + 明细 + 取餐号 + 桌台状态 + 支付汇总（全部真实数据）。
	 */
	public function actionH5OrderStatus()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$orderId = (int)($data['orderId'] ?? 0);
		if ($orderId <= 0) {
			return ['success' => false, 'message' => '缺少 orderId'];
		}
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();

		$order = $db->createCommand(
			'SELECT * FROM tbl_orders WHERE Id = :i AND shop_code = :c LIMIT 1',
			[':i' => $orderId, ':c' => $shopCode])->queryOne();
		if (!$order) {
			return ['success' => false, 'message' => '订单不存在'];
		}

		// 明细
		$items = [];
		foreach ($db->createCommand(
			'SELECT id, product_id, product_name, price, qty, spec, served_qty, return_qty
			   FROM tbl_order_items WHERE order_id = :o AND shop_code = :c ORDER BY id ASC',
			[':o' => $orderId, ':c' => $shopCode])->queryAll() as $it) {
			$items[] = [
				'itemId'    => (int)$it['id'],
				'productId' => (int)$it['product_id'],
				'name'      => (string)$it['product_name'],
				'price'     => round((float)$it['price'], 2),
				'qty'       => (int)$it['qty'],
				'spec'      => (string)$it['spec'],
				'servedQty' => (int)$it['served_qty'],
				'isGift'    => round((float)$it['price'], 2) <= 0,
			];
		}

		// 取餐号（开台时自动入队生成）
		$pickup = $db->createCommand(
			'SELECT pickup_no, status, created_at FROM tbl_pickups WHERE order_id = :o AND shop_code = :c ORDER BY id DESC LIMIT 1',
			[':o' => $orderId, ':c' => $shopCode])->queryOne();

		// 桌台状态
		$table = $db->createCommand(
			'SELECT Id, TableNo, Area, Status, People FROM tbl_tables WHERE OrderId = :o AND shop_code = :c LIMIT 1',
			[':o' => $orderId, ':c' => $shopCode])->queryOne();

		// 支付记录（实收 = 现金/扫码入账 amount + 会员余额抵扣 balance_used）
		$payments = [];
		$received = 0.0;
		foreach ($db->createCommand(
			"SELECT method, amount, balance_used, paid_at FROM tbl_order_payment
			  WHERE order_id = :o AND shop_code = :c AND status = 'success' ORDER BY paid_at ASC",
			[':o' => $orderId, ':c' => $shopCode])->queryAll() as $p) {
			$received += (float)$p['amount'] + (float)$p['balance_used'];
			$payments[] = [
				'method' => (string)$p['method'],
				'amount' => round((float)$p['amount'] + (float)$p['balance_used'], 2),
				'paidAt' => (string)$p['paid_at'],
			];
		}

		$amount = round((float)$order['Amount'], 2);
		$status = trim((string)$order['Status']);

		// 应收 = 菜品金额 + 服务费 - 活动让利 - 会员折扣 - 券抵扣（与 recordPaymentCore 口径一致）
		$payable = round($amount
			+ (float)$order['ServiceFee']
			- (float)($order['PromoAmount'] ?? 0)
			- (float)($order['MemberDiscount'] ?? 0)
			- (float)($order['CouponDiscount'] ?? 0), 2);
		$settledFlag = $status === '已结账' || ($amount > 0 && $received >= $payable - 0.01 && $payable > 0);

		return ['success' => true, 'data' => [
			'orderId'   => $orderId,
			'orderNo'   => (string)$order['OrderNo'],
			'status'    => $status,
			'settleStatus' => $settledFlag ? '已结账' : '待收款',
			'tableNo'   => (string)$order['TableNo'],
			'people'    => (int)$order['People'],
			'amount'    => $amount,
			'payable'   => max(0, $payable),
			'promoDiscount' => round((float)($order['PromoAmount'] ?? 0), 2),
			'memberDiscount' => round((float)($order['MemberDiscount'] ?? 0), 2),
			'received'  => round($received, 2),
			'remain'    => max(0, round($payable - $received, 2)),
			'payMethod' => (string)$order['PayMethod'],
			'memberId'  => (int)$order['MemberId'],
			'memberName'=> (string)$order['MemberName'],
			'remark'    => (string)$order['Remark'],
			'createdAt' => (string)$order['Time'],
			'items'     => $items,
			'payments'  => $payments,
			'pickupNo'     => $pickup ? (string)$pickup['pickup_no'] : '',
			'pickupStatus' => $pickup ? (string)$pickup['status'] : '',
			'tableStatus'  => $table ? (string)$table['Status'] : '',
		]];
	}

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

	/** 按手机号查老板端账号（不限店铺：老板可能在多店都有账号，取最早注册的一条） */
	private function findBossByPhone($phone)
	{
		return \app\models\TblCashiers::find()
			->where(['phone' => $phone])
			->andWhere(['in', 'role', $this->bossRoles()])
			->orderBy(['id' => SORT_ASC])
			->one();
	}

	/** 签发登录令牌（有效期 7 天，重新登录会顶掉旧令牌） */
	private function issueBossToken($cashier)
	{
		$token = bin2hex(random_bytes(16));
		$now = date('Y-m-d H:i:s');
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
		$cross = $this->isCrossShop($boss->role);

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
		$addonCount  = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_goods_addon')->queryScalar();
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
					 'right' => $addonCount ? "{$addonCount} 项" : '未配置', 'ready' => $addonCount > 0],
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
		$cross = $this->isCrossShop($boss->role);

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

	// ============================================================
	// 操作日志远程打印（老板助手 H5 → 门店网络小票机）
	//
	// 手机浏览器没有原始 TCP 通道，因此由服务端（局域网内的 PHP）直连
	// 打印机 9100 端口发送 ESC/POS 指令，老板端只负责「发起 + 看结果」。
	// ============================================================

	/** 门店网络小票机兜底地址（tbl_printers 里没有可用配置时使用） */
	const NET_PRINTER_DEFAULT_IP   = '192.168.1.143';
	const NET_PRINTER_DEFAULT_PORT = 9100;
	/** 小票列数（80mm 热敏 / 12×24 字体 = 48 半角列） */
	const RECEIPT_COLS = 48;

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
		if (!$this->sendToNetPrinter($printer['ip'], $printer['port'], $payload, $err)) {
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
		if (!empty($printer['id'])) {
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
	 * 解析门店可用的网络打印机 → ['id','name','ip','port']；无可用返回 null
	 * 优先级：显式 printerId > 本店「小票机 + 网口」> 本店任意「网口」> 内置兜底地址
	 */
	private function resolveNetPrinter($shopCode, $printerId = 0)
	{
		$candidates = [];
		try {
			$candidates = \Yii::$app->db->createCommand(
				"SELECT id, name, type, connection, address, is_default
				   FROM tbl_printers
				  WHERE shop_code = :c AND enabled = 1
				    AND address IS NOT NULL AND address <> ''
				  ORDER BY is_default DESC, id ASC",
				[':c' => (string)$shopCode])->queryAll();
		} catch (\Throwable $e) {
			\Yii::warning('读打印机配置失败：' . $e->getMessage(), 'print');
		}

		$best = null;
		$bestScore = -1;
		foreach ($candidates as $p) {
			$addr = $this->parseNetAddress($p['address']);
			if (!$addr) continue;                       // 蓝牙 MAC / 虚拟端口等跳过
			$conn  = (string)$p['connection'];
			$isNet = in_array($conn, ['网口', '网络', '以太网', 'LAN', 'TCP'], true);
			$score = 10;
			if ($isNet) $score = 20;
			if ($isNet && (string)$p['type'] === '小票机') $score = 30;
			if ($printerId > 0 && (int)$p['id'] === $printerId) $score = 100;
			if ($score > $bestScore) {
				$bestScore = $score;
				$best = [
					'id'   => (int)$p['id'],
					'name' => (string)$p['name'] !== '' ? (string)$p['name'] : '网络打印机',
					'ip'   => $addr[0],
					'port' => $addr[1],
				];
			}
		}

		if ($printerId > 0) {
			return $bestScore === 100 ? $best : null;   // 指定了打印机但不可用
		}
		if ($best) return $best;

		// 兜底：门店尚未登记网络打印机时用内置默认地址
		return [
			'id'   => 0,
			'name' => 'XP-80TS（' . self::NET_PRINTER_DEFAULT_IP . '）',
			'ip'   => self::NET_PRINTER_DEFAULT_IP,
			'port' => self::NET_PRINTER_DEFAULT_PORT,
		];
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

	/** 向网络小票机发送原始字节（RAW / TCP 9100） */
	private function sendToNetPrinter($ip, $port, $bytes, &$err = '')
	{
		$err = '';
		$fp = @fsockopen($ip, $port, $errno, $errstr, 3);
		if (!$fp) {
			$err = '连接打印机 ' . $ip . ':' . $port . ' 失败（' . ($errstr !== '' ? $errstr : '网络不可达') . '）';
			return false;
		}
		stream_set_timeout($fp, 5);
		$total = strlen($bytes);
		$sent  = 0;
		while ($sent < $total) {
			$n = @fwrite($fp, substr($bytes, $sent));
			if ($n === false || $n === 0) break;
			$sent += $n;
		}
		@fflush($fp);
		$meta = stream_get_meta_data($fp);
		@fclose($fp);

		if ($sent < $total) {
			$err = '打印数据发送中断（' . $sent . '/' . $total . ' 字节）';
			return false;
		}
		if (!empty($meta['timed_out'])) {
			$err = '打印机响应超时';
			return false;
		}
		return true;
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
		if ($this->roleScope($boss->role) !== 'all') {
			return $this->bossFail('仅老板（全部门店范围）可管理老板账号', 403);
		}

		$db = \Yii::$app->db;
		$hiddenRoles = $db->createCommand('SELECT `name` FROM tbl_roles WHERE pos_visible = 0')->queryColumn();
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
		if ($this->roleScope($boss->role) !== 'all') {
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
			'SELECT COUNT(*) FROM tbl_roles WHERE `name` = :n AND pos_visible = 0',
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
		if ($this->roleScope($boss->role) !== 'all') {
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

	/* ==================== 员工账号与角色权限（老板助手） ==================== */

	/** 权限目录：组 => [键 => 标签]（与收银端 tbl_roles.permissions 共用键名，新增键对收银端透明） */
	private function permCatalog()
	{
		return [
			'营业数据' => [
				'view_report'  => '查看营业额与报表',
				'export_recon' => '导出对账报表',
				'view_cost'    => '查看菜品销售与毛利',
				'view_shift'   => '查看交班记录',
			],
			'订单与结账' => [
				'open_order' => '开台与点单',
				'checkout'   => '结账与收银',
				'refund'     => '退单 / 退菜',
				'discount'   => '折扣与改价',
				'hold_order' => '挂账',
			],
			'会员与营销' => [
				'member_edit'     => '会员新增与资料修改',
				'member_recharge' => '储值充值',
				'member_balance'  => '余额调整与退还',
				'coupon_verify'   => '优惠券核销',
				'gift'            => '赠菜与赠送',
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

	/** 员工管理可见角色（收银端可见角色），按 sort_order */
	private function staffRoles()
	{
		$rows = \Yii::$app->db->createCommand(
			'SELECT `name` FROM tbl_roles WHERE pos_visible = 1 ORDER BY sort_order ASC, id ASC')->queryColumn();
		return $rows ?: ['店长', '收银员', '服务员', '后厨'];
	}

	/** 员工管理操作权：老板（全部门店）或本店店长 */
	private function canManageStaff($boss)
	{
		return $this->roleScope($boss->role) === 'all' || (string)$boss->role === '店长';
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
		$shop = $this->currentShopCode();

		$roles = $this->staffRoles();
		$ph = [];
		$params = [':shop' => $shop];
		foreach ($roles as $i => $n) {
			$ph[] = ':r' . $i;
			$params[':r' . $i] = $n;
		}
		$rows = \Yii::$app->db->createCommand(
			'SELECT id, employee_no, name, phone, role, status, last_login_at, token, token_expires_at, created_at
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
	 * POST JSON: { id?, name, phone, password?, role, status? }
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

		if ($name === '' || mb_strlen($name) > 12) {
			return $this->bossFail('请输入姓名（12 字以内）');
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
		if (!in_array($role, $this->staffRoles(), true)) {
			return $this->bossFail('请选择正确的岗位角色');
		}

		$db = \Yii::$app->db;
		$shop = $this->currentShopCode();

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
			if ($this->roleScope($boss->role) !== 'all' && (string)$row['shop_code'] !== $shop) {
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
			$db->createCommand()->update('tbl_cashiers', $upd, ['id' => $id])->execute();
			if ($status === '停用') {
				$db->createCommand()->update('tbl_cashiers', ['token' => ''], ['id' => $id])->execute();
			}

			$this->writeOpLog($boss->employee_no, '修改员工账号', $row['employee_no'],
				"修改「{$name}」（{$role}）" . ($password !== '' ? '并重置密码' : ''), '重要', '老板助手');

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
			'shop_code'     => $shop,
			'status'        => $status,
			'permissions'   => '{}',
			'token'         => '',
		])->execute();
		$newId = (int)$db->getLastInsertID();

		$this->writeOpLog($boss->employee_no, '新建员工账号', $newNo,
			"新增「{$name}」（{$role}），手机号 {$phone}", '重要', '老板助手');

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
		if ($this->roleScope($boss->role) !== 'all' && (string)$row->shop_code !== $this->currentShopCode()) {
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

		$catalog = $this->permCatalog();
		$roles = $this->staffRoles();
		$permRows = \Yii::$app->db->createCommand(
			'SELECT `name`, permissions FROM tbl_roles')->queryAll();
		$permMap = [];
		foreach ($permRows as $r) {
			$permMap[$r['name']] = json_decode((string)$r['permissions'], true) ?: [];
		}

		$roleList = [];
		foreach ($roles as $name) {
			$p = $permMap[$name] ?? [];
			$checked = 0;
			foreach ($catalog as $items) {
				foreach (array_keys($items) as $k) {
					if (!empty($p[$k])) $checked++;
				}
			}
			$roleList[] = ['name' => $name, 'checked' => $checked, 'permissions' => $p];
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
		$role  = trim((string)($data['role'] ?? ''));
		$perms = (array)($data['permissions'] ?? []);
		if (!in_array($role, $this->staffRoles(), true)) {
			return $this->bossFail('请选择正确的岗位角色');
		}

		// 只接受目录内的键，值为 0/1
		$clean = [];
		foreach ($this->permCatalog() as $items) {
			foreach (array_keys($items) as $k) {
				$clean[$k] = empty($perms[$k]) ? 0 : 1;
			}
		}

		$row = \Yii::$app->db->createCommand(
			'SELECT id FROM tbl_roles WHERE `name` = :n LIMIT 1', [':n' => $role])->queryOne();
		if (!$row) {
			return $this->bossFail('角色不存在');
		}
		\Yii::$app->db->createCommand()->update('tbl_roles', [
			'permissions' => json_encode($clean, JSON_UNESCAPED_UNICODE),
			'updated_at'  => date('Y-m-d H:i:s'),
		], ['id' => $row['id']])->execute();

		$on = array_sum($clean);
		$this->writeOpLog($boss->employee_no, '修改角色权限', $role,
			"调整「{$role}」权限，开启 {$on} 项", '重要', '老板助手');

		return $this->bossOk(['role' => $role, 'checked' => $on], '权限已保存');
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

	/* ==================== 扫码点餐设置与桌台二维码（老板助手） ==================== */

	/** 用餐方式与规则键的合法集合 */
	private function dineModeList()
	{
		return ['堂食', '到店自取', '外带'];
	}

	/* ==================== 营销活动（老板助手） ==================== */

	/** 老板端可管理的活动类型 */
	private function bossPromoTypes()
	{
		return ['满减', '折扣', '优惠券'];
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

	/* ==================== KDS 后厨显示系统 ==================== */

	/** 取当前 KDS 设备（X-Kds-Token + X-Machine-Code），无效返回 null */
	private function kdsDevice()
	{
		$token = trim((string)\Yii::$app->request->headers->get('X-Kds-Token', ''));
		$code = trim((string)\Yii::$app->request->headers->get('X-Machine-Code', ''));
		if ($token === '' || $code === '') {
			$body = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
			$token = $token !== '' ? $token : trim((string)($body['token'] ?? ''));
			$code = $code !== '' ? $code : trim((string)($body['deviceCode'] ?? ''));
		}
		if ($token === '' || $code === '') {
			return null;
		}
		$row = \Yii::$app->db->createCommand(
			'SELECT * FROM tbl_kds_devices WHERE device_code = :d AND login_token = :t AND status = 1 LIMIT 1',
			[':d' => $code, ':t' => $token])->queryOne();
		return $row ?: null;
	}

	/** 模式数组 → 首个环节状态（未配模式默认从配菜开始） */
	private function kdsFirstState($modes)
	{
		if (in_array('prep', $modes, true)) return 'pending_prep';
		if (in_array('cook', $modes, true)) return 'pending_cook';
		if (in_array('serve', $modes, true)) return 'pending_serve';
		return 'pending_prep';
	}

	/** 划菜后状态推进（按设备启用环节链） */
	private function kdsNextState($state, $modes)
	{
		if ($state === 'pending_prep') {
			if (in_array('cook', $modes, true)) return 'pending_cook';
			if (in_array('serve', $modes, true)) return 'pending_serve';
			return 'done';
		}
		if ($state === 'pending_cook') {
			if (in_array('serve', $modes, true)) return 'pending_serve';
			return 'done';
		}
		if ($state === 'pending_serve') {
			return 'done';
		}
		return 'done';
	}

	/** 票行输出映射（camelCase） */
	private function kdsTicketRow($r)
	{
		$done = (int)$r['done_qty'];
		$total = (int)$r['total_qty'];
		$returned = (int)$r['returned'];
		$left = max(0, $total - $done);
		$orderTime = (string)($r['order_time'] ?? '');
		$waitMin = $orderTime !== '' ? max(0, (int)floor((time() - strtotime($orderTime)) / 60)) : 0;
		return [
			'id'          => (int)$r['id'],
			'orderId'     => (int)$r['order_id'],
			'orderNo'     => (string)$r['order_no'],
			'itemId'      => (int)$r['item_id'],
			'name'        => (string)$r['product_name'],
			'totalQty'    => $total,
			'doneQty'     => $done,
			'leftQty'     => $returned ? 0 : $left,
			'spec'        => (string)$r['spec'],
			'taste'       => (string)$r['taste'],
			'addon'       => (string)$r['addon'],
			'itemNote'    => (string)$r['item_note'],
			'orderRemark' => (string)$r['order_remark'],
			'tableNo'     => (string)$r['table_no'],
			'orderType'   => (string)$r['order_type'],
			'source'      => (string)$r['source'],
			'packed'      => (bool)$r['packed'],
			'stallId'     => (int)$r['stall_id'],
			'state'       => (string)$r['state'],
			'lastStage'   => (string)$r['last_stage'],
			'callFlag'    => (bool)$r['call_flag'],
			'cookFlag'    => (bool)$r['cook_flag'],
			'rushFlag'    => (bool)$r['rush_flag'],
			'returned'    => (bool)$r['returned'],
			'returnQty'   => (int)$r['return_qty'],
			'orderTime'   => $orderTime,
			'waitMin'     => $waitMin,
		];
	}

	/**
	 * KDS：连通探测（免鉴权，手动输 IP 时用）
	 * 路由：index.php?r=tblgoods/kds-ping
	 */
	public function actionKdsPing()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$shop = \Yii::$app->db->createCommand(
			'SELECT shop_name, shop_code FROM tbl_sys_shop_info ORDER BY id ASC LIMIT 1')->queryOne();
		return ['ok' => true, 'shop' => (string)($shop['shop_name'] ?? '立收富'),
			'shopCode' => (string)($shop['shop_code'] ?? ''), 'serverTime' => date('Y-m-d H:i:s')];
	}

	/**
	 * KDS：账号密码登录（复用收银账号体系），绑定/更新设备并签发设备令牌
	 * POST JSON: { phone, password, deviceCode, deviceName? }
	 * 路由：index.php?r=tblgoods/kds-login
	 */
	public function actionKdsLogin()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$phone = preg_replace('/\D/', '', (string)($data['phone'] ?? ''));
		$password = (string)($data['password'] ?? '');
		$deviceCode = trim((string)($data['deviceCode'] ?? ''));
		$deviceName = trim((string)($data['deviceName'] ?? ''));

		if (!preg_match('/^1[3-9]\d{9}$/', $phone)) return $this->bossFail('请输入正确的手机号');
		if ($password === '') return $this->bossFail('请输入密码');
		if ($deviceCode === '') return $this->bossFail('缺少设备标识');

		$cashier = \app\models\TblCashiers::find()
			->where(['phone' => $phone])->orderBy(['id' => SORT_ASC])->one();
		if (!$cashier) return $this->bossFail('账号不存在');
		if ($cashier->status !== '正常') return $this->bossFail('该账号已被停用，请联系管理员');
		if (!password_verify($password, $cashier->password_hash)) {
			return $this->bossFail('账号或密码错误');
		}

		$shop = (string)$cashier->shop_code;
		$token = bin2hex(random_bytes(16));
		$exists = \Yii::$app->db->createCommand(
			'SELECT id FROM tbl_kds_devices WHERE shop_code = :c AND device_code = :d LIMIT 1',
			[':c' => $shop, ':d' => $deviceCode])->queryScalar();
		if ($exists) {
			\Yii::$app->db->createCommand()->update('tbl_kds_devices', [
				'login_token' => $token, 'logged_phone' => $phone, 'status' => 1,
			], ['id' => (int)$exists])->execute();
			$deviceId = (int)$exists;
		} else {
			\Yii::$app->db->createCommand()->insert('tbl_kds_devices', [
				'shop_code' => $shop, 'device_code' => $deviceCode,
				'name' => $deviceName !== '' ? $deviceName : ('KDS-' . substr($deviceCode, -4)),
				'modes' => 'prep,cook,serve', 'login_token' => $token, 'logged_phone' => $phone,
			])->execute();
			$deviceId = (int)\Yii::$app->db->getLastInsertID();
		}
		$device = \Yii::$app->db->createCommand(
			'SELECT * FROM tbl_kds_devices WHERE id = :i LIMIT 1', [':i' => $deviceId])->queryOne();

		$shopRow = \Yii::$app->db->createCommand(
			'SELECT shop_name, shop_code FROM tbl_sys_shop_info WHERE shop_code = :c LIMIT 1',
			[':c' => $shop])->queryOne() ?: [];

		$this->writeOpLog((string)$cashier->employee_no, 'KDS 登录', (string)$device['name'],
			'设备 ' . $deviceCode, '', 'KDS', (string)$cashier->name);

		return $this->bossOk([
			'token' => $token,
			'device' => $this->kdsDevicePayload($device),
			'shop' => ['name' => (string)($shopRow['shop_name'] ?? ''), 'code' => $shop],
			'user' => ['name' => (string)$cashier->name, 'phone' => $phone],
		], '登录成功');
	}

	/** 设备配置输出（json 字段解码） */
	private function kdsDevicePayload($d)
	{
		return [
			'id'         => (int)$d['id'],
			'deviceCode' => (string)$d['device_code'],
			'name'       => (string)$d['name'],
			'modes'      => array_values(array_filter(explode(',', (string)$d['modes']))),
			'stalls'     => array_values(array_filter(explode(',', (string)$d['stalls']), 'strlen')),
			'sources'    => array_values(array_filter(explode(',', (string)$d['sources']))),
			'rangeHours' => (int)$d['range_hours'],
			'voice'      => (bool)$d['voice'],
			'voiceConf'  => json_decode((string)($d['voice_conf'] ?? ''), true) ?: ['newOrder' => true, 'addOrder' => true, 'times' => 1, 'volume' => 80],
			'returnNotify' => (bool)$d['return_notify'],
			'timeout1'   => (int)$d['timeout1'],
			'timeout2'   => (int)$d['timeout2'],
			'sortBy'     => (string)$d['sort_by'],
			'prepConf'   => json_decode((string)($d['prep_conf'] ?? ''), true) ?: null,
			'cookConf'   => json_decode((string)($d['cook_conf'] ?? ''), true) ?: null,
			'serveConf'  => json_decode((string)($d['serve_conf'] ?? ''), true) ?: null,
			'printConf'  => $this->kdsPrintConf($d),
		];
	}

	/** KDS 打印配置（缺省：仅配菜环节自动打印、自动择优打印机、1 份、按档口分单） */
	private function kdsPrintConf($d)
	{
		$def = ['auto' => ['prep' => true, 'cook' => false, 'serve' => false], 'printerId' => 0, 'copies' => 1, 'stallRoute' => true];
		$raw = json_decode((string)($d['print_conf'] ?? ''), true);
		if (!is_array($raw)) return $def;
		$auto = isset($raw['auto']) && is_array($raw['auto']) ? $raw['auto'] : [];
		return [
			'auto' => [
				'prep'  => !empty($auto['prep']),
				'cook'  => !empty($auto['cook']),
				'serve' => !empty($auto['serve']),
			],
			'printerId'  => max(0, (int)($raw['printerId'] ?? 0)),
			'copies'     => max(1, min(5, (int)($raw['copies'] ?? 1))),
			'stallRoute' => array_key_exists('stallRoute', $raw) ? !empty($raw['stallRoute']) : true,
		];
	}

	/** KDS 可选的网络打印机列表（仅网口/有地址，供设置页下拉） */
	private function kdsPrinterOptions($shopCode)
	{
		$out = [];
		try {
			foreach (\Yii::$app->db->createCommand(
				"SELECT id, name, type, connection, address, is_default
				   FROM tbl_printers
				  WHERE shop_code = :c AND enabled = 1
				    AND address IS NOT NULL AND address <> ''
				  ORDER BY is_default DESC, id ASC",
				[':c' => (string)$shopCode])->queryAll() as $p) {
				$addr = $this->parseNetAddress((string)$p['address']);
				if (!$addr) continue;                       // 蓝牙 MAC / 虚拟端口不参与服务端直打
				$out[] = [
					'id'        => (int)$p['id'],
					'name'      => (string)$p['name'],
					'type'      => (string)$p['type'],
					'connection'=> (string)$p['connection'],
					'address'   => $addr[0] . ':' . $addr[1],
					'isDefault' => (int)$p['is_default'] === 1,
				];
			}
		} catch (\Throwable $e) {
			\Yii::warning('KDS 读打印机列表失败：' . $e->getMessage(), 'print');
		}
		return $out;
	}

	/**
	 * KDS：拉取设备配置 + 档口列表
	 * 路由：index.php?r=tblgoods/kds-device-get
	 */
	public function actionKdsDeviceGet()
	{
		$device = $this->kdsDevice();
		if (!$device) return $this->bossFail('设备未登录或登录已过期', 401);
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$stalls = \Yii::$app->db->createCommand(
			"SELECT id, name, code FROM tbl_stalls WHERE shop_code = :c ORDER BY id",
			[':c' => (string)$device['shop_code']])->queryAll();
		return $this->bossOk([
			'device' => $this->kdsDevicePayload($device),
			'stalls' => array_map(function ($s) {
				return ['id' => (int)$s['id'], 'name' => (string)$s['name'], 'code' => (string)$s['code']];
			}, $stalls),
			'printers' => $this->kdsPrinterOptions((string)$device['shop_code']),
		]);
	}

	/**
	 * KDS：保存设备配置（部分更新）
	 * POST JSON: { name?, modes?, stalls?, sources?, rangeHours?, voice?, voiceConf?, returnNotify?, timeout1?, timeout2?, sortBy?, prepConf?, cookConf?, serveConf? }
	 * 路由：index.php?r=tblgoods/kds-device-save
	 */
	public function actionKdsDeviceSave()
	{
		$device = $this->kdsDevice();
		if (!$device) return $this->bossFail('设备未登录或登录已过期', 401);
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$upd = [];
		if (array_key_exists('name', $data))       $upd['name'] = mb_substr(trim((string)$data['name']), 0, 50);
		if (array_key_exists('modes', $data))      $upd['modes'] = implode(',', array_intersect((array)$data['modes'], ['prep', 'cook', 'serve']));
		if (array_key_exists('stalls', $data))     $upd['stalls'] = implode(',', array_map('strval', (array)$data['stalls']));
		if (array_key_exists('sources', $data))    $upd['sources'] = implode(',', array_map('strval', (array)$data['sources']));
		if (array_key_exists('rangeHours', $data)) $upd['range_hours'] = max(1, min(24, (int)$data['rangeHours']));
		if (array_key_exists('voice', $data))      $upd['voice'] = !empty($data['voice']) ? 1 : 0;
		if (array_key_exists('voiceConf', $data))  $upd['voice_conf'] = json_encode($data['voiceConf'], JSON_UNESCAPED_UNICODE);
		if (array_key_exists('returnNotify', $data)) $upd['return_notify'] = !empty($data['returnNotify']) ? 1 : 0;
		if (array_key_exists('timeout1', $data))   $upd['timeout1'] = max(1, min(120, (int)$data['timeout1']));
		if (array_key_exists('timeout2', $data))   $upd['timeout2'] = max(1, min(240, (int)$data['timeout2']));
		if (array_key_exists('sortBy', $data))     $upd['sort_by'] = in_array($data['sortBy'], ['time', 'table'], true) ? $data['sortBy'] : 'time';
		if (array_key_exists('prepConf', $data))   $upd['prep_conf'] = json_encode($data['prepConf'], JSON_UNESCAPED_UNICODE);
		if (array_key_exists('cookConf', $data))   $upd['cook_conf'] = json_encode($data['cookConf'], JSON_UNESCAPED_UNICODE);
		if (array_key_exists('serveConf', $data))  $upd['serve_conf'] = json_encode($data['serveConf'], JSON_UNESCAPED_UNICODE);
		if (array_key_exists('printConf', $data) && is_array($data['printConf'])) {
			$auto = isset($data['printConf']['auto']) && is_array($data['printConf']['auto']) ? $data['printConf']['auto'] : [];
			$upd['print_conf'] = json_encode([
				'auto' => [
					'prep'  => !empty($auto['prep']),
					'cook'  => !empty($auto['cook']),
					'serve' => !empty($auto['serve']),
				],
				'printerId'  => max(0, (int)($data['printConf']['printerId'] ?? 0)),
				'copies'     => max(1, min(5, (int)($data['printConf']['copies'] ?? 1))),
				'stallRoute' => array_key_exists('stallRoute', $data['printConf']) ? !empty($data['printConf']['stallRoute']) : true,
			], JSON_UNESCAPED_UNICODE);
		}
		if ($upd) {
			\Yii::$app->db->createCommand()->update('tbl_kds_devices', $upd, ['id' => (int)$device['id']])->execute();
		}
		$this->writeOpLog((string)$device['logged_phone'], 'KDS 保存设置', (string)$device['name'],
			implode(',', array_keys($upd)), '', 'KDS');
		$fresh = \Yii::$app->db->createCommand(
			'SELECT * FROM tbl_kds_devices WHERE id = :i LIMIT 1', [':i' => (int)$device['id']])->queryOne();
		return $this->bossOk(['device' => $this->kdsDevicePayload($fresh)], '设置已保存');
	}

	/**
	 * KDS：轮询拉单（惰性建票 + 退菜同步 + 各环节计数）
	 * 路由：index.php?r=tblgoods/kds-poll
	 */
	public function actionKdsPoll()
	{
		$device = $this->kdsDevice();
		if (!$device) return $this->bossFail('设备未登录或登录已过期', 401);
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$shop = (string)$device['shop_code'];
		$modes = array_values(array_filter(explode(',', (string)$device['modes'])));
		if (!$modes) $modes = ['prep', 'cook', 'serve'];
		$rangeHours = max(1, (int)$device['range_hours']);
		$since = date('Y-m-d H:i:s', time() - $rangeHours * 3600);
		$db = \Yii::$app->db;
		$firstState = $this->kdsFirstState($modes);

		// 1) 时间范围内订单（排除作废/取消；Time 为 varchar，仅取标准 'Y-m-d H:i:s' 格式，跳过历史脏数据）
		$orders = $db->createCommand(
			"SELECT Id, OrderNo, TableNo, Status, Time, Remark, Dishes
			   FROM tbl_orders
			  WHERE shop_code = :c AND Time >= :s AND Status NOT IN ('已作废', '已取消', '已退款')
			    AND Time REGEXP '^20[0-9]{2}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$'
			  ORDER BY Time ASC",
			[':c' => $shop, ':s' => $since])->queryAll();
		if (!$orders) {
			return $this->bossOk(['counts' => [], 'tickets' => [], 'returns' => [], 'serverTime' => date('Y-m-d H:i:s')]);
		}
		$orderMap = [];
		$orderIds = [];
		foreach ($orders as $o) {
			$orderMap[(int)$o['Id']] = $o;
			$orderIds[] = (int)$o['Id'];
		}

		// 2) 订单明细
		$ph = [];
		$bind = [':c' => $shop];
		foreach ($orderIds as $i => $oid) {
			$ph[] = ':o' . $i;
			$bind[':o' . $i] = $oid;
		}
		$items = $db->createCommand(
			'SELECT id, order_id, product_id, product_name, qty, spec, return_qty
			   FROM tbl_order_items WHERE shop_code = :c AND order_id IN (' . implode(',', $ph) . ')',
			$bind)->queryAll();

		// 3) 已有票行
		$existMap = [];
		if ($items) {
			$ph2 = [];
			$bind2 = [':c' => $shop];
			foreach ($items as $i => $it) {
				$ph2[] = ':i' . $i;
				$bind2[':i' . $i] = (int)$it['id'];
			}
			foreach ($db->createCommand(
				'SELECT id, item_id, total_qty, returned, return_qty FROM tbl_kds_tickets
				  WHERE shop_code = :c AND item_id IN (' . implode(',', $ph2) . ')', $bind2)->queryAll() as $t) {
				$existMap[(int)$t['item_id']] = $t;
			}
		}

		// 4) 惰性建票 + 退菜/加菜同步
		$stallCache = [];
		foreach ($items as $it) {
			$itemId = (int)$it['id'];
			$oid = (int)$it['order_id'];
			$o = $orderMap[$oid];
			$exist = $existMap[$itemId] ?? null;
			if (!$exist) {
				$pid = (int)$it['product_id'];
				if (!isset($stallCache[$pid])) {
					$stallCache[$pid] = (int)$db->createCommand(
						'SELECT stall_id FROM tbl_products WHERE id = :p LIMIT 1', [':p' => $pid])->queryScalar() ?: 0;
				}
				$tableNo = (string)$o['TableNo'];
				$orderType = $tableNo !== '' ? '堂食' : '自取';
				$dishes = json_decode((string)$o['Dishes'], true) ?: [];
				$src = '收银机';
				foreach ($dishes as $d) {
					if ((string)($d['name'] ?? '') === (string)$it['product_name'] && !empty($d['source'])) {
						$src = (string)$d['source'];
						break;
					}
				}
				$db->createCommand()->insert('tbl_kds_tickets', [
					'shop_code' => $shop, 'order_id' => $oid, 'order_no' => (string)$o['OrderNo'],
					'item_id' => $itemId, 'product_id' => $pid, 'product_name' => (string)$it['product_name'],
					'total_qty' => max(1, (int)$it['qty']), 'done_qty' => 0,
					'spec' => (string)$it['spec'], 'order_remark' => mb_substr((string)$o['Remark'], 0, 200),
					'table_no' => $tableNo, 'order_type' => $orderType, 'source' => $src,
					'stall_id' => $stallCache[$pid], 'state' => $firstState,
					'order_time' => (string)$o['Time'],
				])->execute();
			} else {
				$rq = (int)$it['return_qty'];
				$newTotal = max(1, (int)$it['qty']);
				$need = [];
				if ($rq > 0 && !(int)$exist['returned']) {
					$need['returned'] = 1;
					$need['return_qty'] = $rq;
				}
				if ($newTotal > (int)$exist['total_qty']) {
					$need['total_qty'] = $newTotal;
				}
				if ($need) {
					$db->createCommand()->update('tbl_kds_tickets', $need, ['id' => (int)$exist['id']])->execute();
				}
			}
		}

		// 5) 查询全部相关票行（档口过滤：未分配档口的菜品所有屏可见）
		$stallFilter = array_values(array_filter(explode(',', (string)$device['stalls']), 'strlen'));
		$where = 'shop_code = :c AND order_time >= :s';
		$bind3 = [':c' => $shop, ':s' => $since];
		if ($stallFilter) {
			$ph3 = [];
			foreach ($stallFilter as $i => $sid) {
				$ph3[] = ':st' . $i;
				$bind3[':st' . $i] = (int)$sid;
			}
			$where .= ' AND (stall_id IN (' . implode(',', $ph3) . ') OR stall_id = 0)';
		}
		$tickets = $db->createCommand(
			"SELECT * FROM tbl_kds_tickets WHERE {$where} ORDER BY order_time ASC, id ASC", $bind3)->queryAll();

		$counts = ['prep' => 0, 'cook' => 0, 'serve' => 0, 'done' => 0, 'call' => 0, 'cookFlag' => 0, 'rush' => 0, 'pack' => 0];
		$returns = [];
		$list = [];
		foreach ($tickets as $r) {
			$row = $this->kdsTicketRow($r);
			if ($row['state'] === 'pending_prep') $counts['prep']++;
			elseif ($row['state'] === 'pending_cook') $counts['cook']++;
			elseif ($row['state'] === 'pending_serve') $counts['serve']++;
			elseif ($row['state'] === 'done') $counts['done']++;
			if ($row['callFlag']) $counts['call']++;
			if ($row['cookFlag']) $counts['cookFlag']++;
			if ($row['rushFlag']) $counts['rush']++;
			if ($row['packed']) $counts['pack']++;
			if ($row['returned'] && !(int)$r['return_notified']) {
				$returns[] = $row;
			}
			$list[] = $row;
		}

		return $this->bossOk([
			'counts' => $counts,
			'tickets' => $list,
			'returns' => $returns,
			'serverTime' => date('Y-m-d H:i:s'),
		]);
	}

	/**
	 * KDS：划菜（支持分批：每行带本次数量）
	 * POST JSON: { stage: prep|cook|serve, items: [{id, qty}] }
	 * 路由：index.php?r=tblgoods/kds-prep
	 */
	public function actionKdsPrep()
	{
		$device = $this->kdsDevice();
		if (!$device) return $this->bossFail('设备未登录或登录已过期', 401);
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$stage = (string)($data['stage'] ?? '');
		$items = (array)($data['items'] ?? []);
		$stateMap = ['prep' => 'pending_prep', 'cook' => 'pending_cook', 'serve' => 'pending_serve'];
		if (!isset($stateMap[$stage])) return $this->bossFail('环节参数错误');
		$fromState = $stateMap[$stage];
		$modes = array_values(array_filter(explode(',', (string)$device['modes'])));
		if (!$modes) $modes = ['prep', 'cook', 'serve'];
		$nextState = $this->kdsNextState($fromState, $modes);
		$db = \Yii::$app->db;
		$shop = (string)$device['shop_code'];
		$affected = 0;

		foreach ($items as $it) {
			$id = (int)($it['id'] ?? 0);
			$qty = (int)($it['qty'] ?? 0);
			if ($id <= 0 || $qty <= 0) continue;
			$row = $db->createCommand(
				'SELECT id, total_qty, done_qty, state FROM tbl_kds_tickets WHERE id = :i AND shop_code = :c LIMIT 1',
				[':i' => $id, ':c' => $shop])->queryOne();
			if (!$row || $row['state'] !== $fromState) continue;
			$newDone = min((int)$row['total_qty'], (int)$row['done_qty'] + $qty);
			$upd = ['done_qty' => $newDone];
			if ($newDone >= (int)$row['total_qty']) {
				$upd['state'] = $nextState;
				$upd['last_stage'] = $stage;
			}
			$db->createCommand()->update('tbl_kds_tickets', $upd, ['id' => $id])->execute();
			$affected++;
		}
		if ($affected > 0) {
			$this->writeOpLog((string)$device['logged_phone'], 'KDS 划菜', (string)$device['name'],
				"环节 {$stage}，{$affected} 个菜品", '', 'KDS');
		}
		return $this->bossOk(['affected' => $affected, 'nextState' => $nextState], '划菜成功');
	}

	/**
	 * KDS：撤销划菜（整行回退到指定环节待处理状态）
	 * POST JSON: { to: pending_prep|pending_cook|pending_serve, items: [{id}] }
	 * 路由：index.php?r=tblgoods/kds-revert
	 */
	public function actionKdsRevert()
	{
		$device = $this->kdsDevice();
		if (!$device) return $this->bossFail('设备未登录或登录已过期', 401);
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$to = (string)($data['to'] ?? '');
		$valid = ['pending_prep', 'pending_cook', 'pending_serve'];
		if (!in_array($to, $valid, true)) return $this->bossFail('回退目标错误');
		$modes = array_values(array_filter(explode(',', (string)$device['modes'])));
		$need = ['pending_prep' => 'prep', 'pending_cook' => 'cook', 'pending_serve' => 'serve'];
		if (!in_array($need[$to], $modes, true)) return $this->bossFail('本机未启用该环节');
		$shop = (string)$device['shop_code'];
		$db = \Yii::$app->db;
		$affected = 0;
		foreach ((array)($data['items'] ?? []) as $it) {
			$id = (int)($it['id'] ?? 0);
			if ($id <= 0) continue;
			$row = $db->createCommand(
				'SELECT id, state, last_stage FROM tbl_kds_tickets WHERE id = :i AND shop_code = :c LIMIT 1',
				[':i' => $id, ':c' => $shop])->queryOne();
			if (!$row) continue;
			if ($row['state'] === $to) continue;
			$db->createCommand()->update('tbl_kds_tickets', ['state' => $to, 'done_qty' => 0], ['id' => $id])->execute();
			$affected++;
		}
		if ($affected > 0) {
			$this->writeOpLog((string)$device['logged_phone'], 'KDS 撤销划菜', (string)$device['name'],
				"回退到 {$to}，{$affected} 个菜品", '', 'KDS');
		}
		return $this->bossOk(['affected' => $affected], '已撤销');
	}

	/**
	 * KDS/收银：等叫 · 起菜 · 催菜 标记
	 * POST JSON: { flag: call|cook|rush|none, on: 0|1, items: [{id}] }
	 * 路由：index.php?r=tblgoods/kds-flag
	 */
	public function actionKdsFlag()
	{
		// 设备令牌 或 收银端 Bearer 令牌均可调用
		$device = $this->kdsDevice();
		$operator = '';
		$shop = '';
		if ($device) {
			$shop = (string)$device['shop_code'];
			$operator = (string)$device['logged_phone'];
		} else {
			$boss = $this->currentBoss();
			if (!$boss) return $this->bossFail('登录已过期，请重新登录', 401);
			$shop = (string)$boss->shop_code;
			$operator = (string)$boss->employee_no;
		}
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$flag = (string)($data['flag'] ?? '');
		$on = !empty($data['on']);
		$colMap = ['call' => 'call_flag', 'cook' => 'cook_flag', 'rush' => 'rush_flag'];
		$db = \Yii::$app->db;
		$affected = 0;

		if ($flag === 'none') {
			// 清除全部标记
			foreach ((array)($data['items'] ?? []) as $it) {
				$id = (int)($it['id'] ?? 0);
				if ($id <= 0) continue;
				$db->createCommand()->update('tbl_kds_tickets',
					['call_flag' => 0, 'cook_flag' => 0, 'rush_flag' => 0, 'rush_at' => null],
					['id' => $id, 'shop_code' => $shop])->execute();
				$affected++;
			}
		} elseif (isset($colMap[$flag])) {
			$upd = [$colMap[$flag] => $on ? 1 : 0];
			if ($flag === 'rush') $upd['rush_at'] = $on ? date('Y-m-d H:i:s') : null;
			if ($flag === 'call' && $on) $upd['cook_flag'] = 0;   // 等叫与起菜互斥
			if ($flag === 'cook' && $on) $upd['call_flag'] = 0;
			foreach ((array)($data['items'] ?? []) as $it) {
				$id = (int)($it['id'] ?? 0);
				if ($id <= 0) continue;
				$db->createCommand()->update('tbl_kds_tickets', $upd, ['id' => $id, 'shop_code' => $shop])->execute();
				$affected++;
			}
		} else {
			return $this->bossFail('标记类型错误');
		}
		$flagText = ['call' => '等叫', 'cook' => '起菜', 'rush' => '催菜', 'none' => '清除标记'][$flag] ?? $flag;
		$this->writeOpLog($operator, 'KDS ' . $flagText, (string)($data['deviceName'] ?? ''),
			$on ? '标记 ' . $affected . ' 个菜品' : '取消标记 ' . $affected . ' 个菜品', '', $device ? 'KDS' : '老板助手');
		return $this->bossOk(['affected' => $affected], $on ? '已标记' : '已取消');
	}

	/**
	 * KDS：退菜通知确认
	 * POST JSON: { items: [{id}] }
	 * 路由：index.php?r=tblgoods/kds-return-ack
	 */
	public function actionKdsReturnAck()
	{
		$device = $this->kdsDevice();
		if (!$device) return $this->bossFail('设备未登录或登录已过期', 401);
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shop = (string)$device['shop_code'];
		$db = \Yii::$app->db;
		foreach ((array)($data['items'] ?? []) as $it) {
			$id = (int)($it['id'] ?? 0);
			if ($id <= 0) continue;
			$db->createCommand()->update('tbl_kds_tickets', ['return_notified' => 1],
				['id' => $id, 'shop_code' => $shop])->execute();
		}
		return $this->bossOk([], '已确认');
	}

	/**
	 * KDS：打印划菜单（后端直发网络打印机）
	 * POST JSON: {
	 *   items: [{id, qty}],          // 票行 id + 本次要打的数量（不传 qty 则打剩余未划数量）
	 *   stage?: prep|cook|serve,     // 环节名，仅用于票面标注，默认 prep
	 *   printerId?: int,             // 指定打印机，0/不传 = 按设备配置再择优
	 *   copies?: int,                // 份数，1..5
	 *   stallRoute?: bool,           // true=按档口分开打印；false=合并成一张
	 *   preview?: bool               // true=只返回票面文本，不真正发送（调试/预览）
	 * }
	 * 路由：index.php?r=tblgoods/kds-print
	 */
	public function actionKdsPrint()
	{
		$device = $this->kdsDevice();
		if (!$device) return $this->bossFail('设备未登录或登录已过期', 401);
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shop = (string)$device['shop_code'];
		$db   = \Yii::$app->db;

		$stage = (string)($data['stage'] ?? 'prep');
		if (!in_array($stage, ['prep', 'cook', 'serve'], true)) $stage = 'prep';
		$stageName = ['prep' => '配菜', 'cook' => '制作', 'serve' => '传菜'][$stage];

		$conf = $this->kdsPrintConf($device);
		$copies    = isset($data['copies']) ? max(1, min(5, (int)$data['copies'])) : (int)$conf['copies'];
		$stallRoute = array_key_exists('stallRoute', $data) ? !empty($data['stallRoute']) : (bool)$conf['stallRoute'];
		$printerId = isset($data['printerId']) ? max(0, (int)$data['printerId']) : (int)$conf['printerId'];
		$preview   = !empty($data['preview']);

		// 1) 收集票行
		$want = [];
		foreach ((array)($data['items'] ?? []) as $it) {
			$id = (int)($it['id'] ?? 0);
			if ($id <= 0) continue;
			$want[$id] = isset($it['qty']) ? max(0, (int)$it['qty']) : -1;   // -1 = 未指定，取剩余
		}
		if (!$want) return $this->bossFail('请选择要打印的菜品');

		$ids = array_keys($want);
		$ph = [];
		$pp = [':c' => $shop];
		foreach ($ids as $i => $id) {
			$ph[] = ':t' . $i;
			$pp[':t' . $i] = $id;
		}
		$tickets = $db->createCommand(
			'SELECT * FROM tbl_kds_tickets WHERE shop_code = :c AND id IN (' . implode(',', $ph) . ')',
			$pp)->queryAll();
		if (!$tickets) return $this->bossFail('未找到对应的菜品');

		// 2) 订单信息（票面头：单号 / 桌台 / 备注）
		$orderIds = array_values(array_unique(array_map('intval', array_column($tickets, 'order_id'))));
		$orderMap = [];
		if ($orderIds) {
			$oh = [];
			$op = [];
			foreach ($orderIds as $i => $oid) {
				$oh[] = ':o' . $i;
				$op[':o' . $i] = $oid;
			}
			foreach ($db->createCommand(
				'SELECT Id, OrderNo, TableNo, Remark FROM tbl_orders WHERE Id IN (' . implode(',', $oh) . ')',
				$op)->queryAll() as $o) {
				$orderMap[(int)$o['Id']] = $o;
			}
		}

		// 3) 按档口分组（stallRoute=true）；否则全并入一组
		$stallNames = [];
		foreach ($db->createCommand('SELECT id, name FROM tbl_stalls WHERE shop_code = :c',
			[':c' => $shop])->queryAll() as $s) {
			$stallNames[(int)$s['id']] = (string)$s['name'];
		}

		$groups = [];   // key => ['stallId'=>int, 'stallName'=>string, 'orderId'=>int, 'items'=>[]]
		foreach ($tickets as $t) {
			$id  = (int)$t['id'];
			$qty = $want[$id] === -1
				? max(1, (int)$t['total_qty'] - (int)$t['done_qty'])     // 剩余未划数量
				: $want[$id];
			if ($qty <= 0) continue;
			$sid = (int)$t['stall_id'];
			$key = $stallRoute
				? ('o' . (int)$t['order_id'] . '-s' . $sid)
				: ('o' . (int)$t['order_id'] . '-all');
			if (!isset($groups[$key])) {
				$groups[$key] = [
					'stallId'   => $sid,
					'stallName' => $stallRoute ? ($stallNames[$sid] ?? '后厨') : '后厨合计',
					'orderId'   => (int)$t['order_id'],
					'items'     => [],
				];
			}
			$spec = trim((string)$t['spec']);
			if ($spec !== '' && trim((string)$t['taste']) !== '') $spec .= ' / ' . trim((string)$t['taste']);
			elseif ($spec === '') $spec = trim((string)$t['taste']);
			$groups[$key]['items'][] = [
				'qty'          => $qty,
				'product_name' => (string)$t['product_name'],
				'spec'         => $spec,
				'note'         => trim((string)$t['item_note']),
			];
		}
		if (!$groups) return $this->bossFail('所选菜品可打印数量为 0');

		// 4) 解析打印机
		$printer = $this->resolveNetPrinter($shop, $printerId);
		if (!$printer) {
			return $this->bossFail('指定的打印机不可用（未启用或无网络地址）', 400);
		}

		// 5) 逐组出票
		$results = [];
		$okCount = 0;
		foreach ($groups as $g) {
			$order = $orderMap[$g['orderId']] ?? ['OrderNo' => '-', 'TableNo' => '-', 'Remark' => ''];
			$body  = $this->kdsTicketBody($g['stallName'], $stageName, $device, $order, $g['items']);
			if ($preview) {
				$results[] = [
					'stallName' => $g['stallName'],
					'tableNo'   => (string)$order['TableNo'],
					'orderNo'   => (string)$order['OrderNo'],
					'count'     => count($g['items']),
					'ok'        => true,
					'preview'   => array_map(function ($ln) { return $ln['t']; }, $body),
				];
				$okCount++;
				continue;
			}
			$bytes = $this->buildEscPosReceipt($body);
			if ($copies > 1) $bytes = str_repeat($bytes, $copies);
			$err = '';
			if ($this->sendToNetPrinter($printer['ip'], $printer['port'], $bytes, $err)) {
				$okCount++;
				$results[] = [
					'stallName' => $g['stallName'],
					'tableNo'   => (string)$order['TableNo'],
					'orderNo'   => (string)$order['OrderNo'],
					'count'     => count($g['items']),
					'ok'        => true,
					'error'     => '',
				];
			} else {
				$results[] = [
					'stallName' => $g['stallName'],
					'tableNo'   => (string)$order['TableNo'],
					'orderNo'   => (string)$order['OrderNo'],
					'count'     => count($g['items']),
					'ok'        => false,
					'error'     => $err,
				];
			}
		}

		if (!$preview && $okCount > 0) {
			$db->createCommand(
				'UPDATE tbl_printers SET today_prints = CASE WHEN prints_date = :d THEN today_prints + 1 ELSE 1 END,
				        prints_date = :d, last_online_at = :t, status = :s, status_detail = :sd, last_check_at = :t
				  WHERE id = :i',
				[':d' => date('Y-m-d'), ':t' => date('Y-m-d H:i:s'), ':s' => '在线', ':sd' => 'KDS 直打正常',
					':i' => (int)$printer['id']])->execute();
		}

		$failMsg = [];
		foreach ($results as $r) {
			if (!$r['ok']) $failMsg[] = $r['stallName'] . '（' . $r['error'] . '）';
		}
		$this->writeOpLog((string)$device['logged_phone'], 'KDS 打印', (string)$device['name'],
			$stageName . '环节 ' . count($results) . ' 张 → ' . $printer['name']
			. ($failMsg ? '；失败：' . implode('；', $failMsg) : ''), '', 'KDS');

		return $this->bossOk([
			'printer'    => ['id' => (int)$printer['id'], 'name' => (string)$printer['name'],
				'ip' => $printer['ip'] . ':' . $printer['port']],
			'copies'     => $copies,
			'stage'      => $stage,
			'stageName'  => $stageName,
			'total'      => count($results),
			'success'    => $okCount,
			'results'    => $results,
		], $okCount > 0 ? ('已发送 ' . $okCount . ' 张到 ' . $printer['name']) : '打印失败');
	}

	/**
	 * KDS 划菜单票面（与档口厨打单同风格，多一行环节标注）
	 * @param string $stallName 档口名 / 合计
	 * @param string $stageName 环节名（配菜/制作/传菜）
	 * @param array  $device    KDS 设备行
	 * @param array  $order     订单行（OrderNo/TableNo/Remark）
	 * @param array  $items     [{qty,product_name,spec,note}]
	 */
	private function kdsTicketBody($stallName, $stageName, $device, $order, $items)
	{
		$COL = self::RECEIPT_COLS;
		$hr  = str_repeat('-', $COL);
		$body = [
			['t' => '【' . $stallName . '】', 'a' => 'c', 'big' => true],
			['t' => $stageName . '单 · ' . (string)$device['name'], 'a' => 'c', 'big' => false],
			['t' => '单号 ' . (string)($order['OrderNo'] ?? '-'), 'a' => 'l', 'big' => false],
			['t' => '桌台 ' . (string)($order['TableNo'] ?? '-'), 'a' => 'l', 'big' => false],
			['t' => '时间 ' . date('m-d H:i:s'), 'a' => 'l', 'big' => false],
			['t' => $hr, 'a' => 'l', 'big' => false],
		];
		$total = 0;
		foreach ($items as $it) {
			$qty = (int)$it['qty'];
			$total += $qty;
			$line = $qty . ' x ' . (string)$it['product_name'];
			if (!empty($it['spec'])) $line .= '（' . $it['spec'] . '）';
			foreach ($this->wrapByWidth($line, $COL) as $t) {
				$body[] = ['t' => $t, 'a' => 'l', 'big' => false];
			}
			if (!empty($it['note'])) {
				foreach ($this->wrapByWidth('  * ' . $it['note'], $COL) as $t) {
					$body[] = ['t' => $t, 'a' => 'l', 'big' => false];
				}
			}
		}
		$body[] = ['t' => $hr, 'a' => 'l', 'big' => false];
		$body[] = ['t' => '共 ' . $total . ' 件 / ' . count($items) . ' 个菜品', 'a' => 'l', 'big' => false];
		$remark = trim((string)($order['Remark'] ?? ''));
		if ($remark !== '') {
			$body[] = ['t' => '备注：' . $remark, 'a' => 'l', 'big' => false];
		}
		$body[] = ['t' => '立收富 · ' . $stageName . '单', 'a' => 'c', 'big' => false];
		return $body;
	}

	/**
	 * 点餐 H5：可领的优惠券列表（扫码点餐领券中心）
	 * POST JSON: { phone(可选，登录后传，用于标记已领) }
	 * 路由：index.php?r=tblgoods/h5-promo-coupons
	 */
	public function actionH5PromoCoupons()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shop = $this->currentShopCode();
		$today = date('Y-m-d');
		$db = \Yii::$app->db;

		$rows = $db->createCommand(
			"SELECT * FROM tbl_promotions
			  WHERE shop_code = :c AND ptype = '优惠券' AND enabled = 1
			    AND (date_start IS NULL OR date_start <= :d)
			    AND (date_end IS NULL OR date_end >= :d)
			  ORDER BY id DESC",
			[':c' => $shop, ':d' => $today])->queryAll();

		// 登录会员的领取计数（限领校验）
		$phone = preg_replace('/\D/', '', (string)($data['phone'] ?? ''));
		$memberId = 0;
		$claimedMap = [];
		if ($phone !== '') {
			$m = $db->createCommand('SELECT id FROM tbl_members WHERE shop_code = :c AND phone = :p LIMIT 1',
				[':c' => $shop, ':p' => $phone])->queryOne();
			if ($m) {
				$memberId = (int)$m['id'];
				foreach ($db->createCommand(
					'SELECT promo_id, COUNT(*) n FROM tbl_member_coupons
					  WHERE shop_code = :c AND member_id = :m AND promo_id > 0 GROUP BY promo_id',
					[':c' => $shop, ':m' => $memberId])->queryAll() as $r) {
					$claimedMap[(int)$r['promo_id']] = (int)$r['n'];
				}
			}
		}

		$list = [];
		foreach ($rows as $r) {
			$rule = json_decode((string)$r['rule_json'], true);
			$rule = is_array($rule) ? $rule : [];
			$perLimit = max(1, (int)($rule['perLimit'] ?? 1));
			$claimed = $memberId > 0 ? ($claimedMap[(int)$r['id']] ?? 0) : null;
			$vd = (int)($rule['validDays'] ?? 30);
			$list[] = [
				'promoId'    => (int)$r['id'],
				'name'       => (string)$r['name'],
				'amount'     => round((float)($rule['amount'] ?? 0), 2),
				'minConsume' => round((float)($rule['minConsume'] ?? 0), 2),
				'perLimit'   => $perLimit,
				'claimed'    => $claimed,           // null=未登录（未知）；数字=已领张数
				'canClaim'   => $memberId > 0 && $claimed < $perLimit,
				'validDays'  => $vd,
				'expireText' => $vd > 0 ? '领取后 ' . $vd . ' 天内有效' : '长期有效',
			];
		}
		return ['success' => true, 'message' => '', 'data' => ['list' => $list, 'memberId' => $memberId]];
	}

	/**
	 * 点餐 H5：领取优惠券（需会员）
	 * POST JSON: { phone, promoId }
	 * 路由：index.php?r=tblgoods/h5-claim-coupon
	 */
	public function actionH5ClaimCoupon()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shop = $this->currentShopCode();
		$phone = preg_replace('/\D/', '', (string)($data['phone'] ?? ''));
		$promoId = (int)($data['promoId'] ?? 0);
		if (!preg_match('/^1[3-9]\d{9}$/', $phone)) return ['success' => false, 'message' => '请先登录会员'];
		if ($promoId <= 0) return ['success' => false, 'message' => '缺少活动'];
		$db = \Yii::$app->db;

		$m = $db->createCommand('SELECT id, name, card_no, status FROM tbl_members WHERE shop_code = :c AND phone = :p LIMIT 1',
			[':c' => $shop, ':p' => $phone])->queryOne();
		if (!$m) return ['success' => false, 'message' => '会员不存在'];
		if ((string)$m['status'] !== '正常') return ['success' => false, 'message' => '该会员已退卡'];

		$p = $db->createCommand(
			"SELECT * FROM tbl_promotions WHERE id = :i AND shop_code = :c AND ptype = '优惠券' AND enabled = 1",
			[':i' => $promoId, ':c' => $shop])->queryOne();
		if (!$p) return ['success' => false, 'message' => '活动不存在或已下线'];
		$today = date('Y-m-d');
		$st = $this->promoStatusOf($p, $today);
		if ($st === '未开始') return ['success' => false, 'message' => '活动尚未开始'];
		if ($st === '已结束') return ['success' => false, 'message' => '活动已结束'];

		$rule = json_decode((string)$p['rule_json'], true);
		$rule = is_array($rule) ? $rule : [];
		$perLimit = max(1, (int)($rule['perLimit'] ?? 1));
		$had = (int)$db->createCommand(
			'SELECT COUNT(*) FROM tbl_member_coupons WHERE shop_code = :c AND member_id = :m AND promo_id = :p',
			[':c' => $shop, ':m' => (int)$m['id'], ':p' => $promoId])->queryScalar();
		if ($had >= $perLimit) return ['success' => false, 'message' => '每人限领 ' . $perLimit . ' 张，您已领取'];

		$amount = round((float)($rule['amount'] ?? 0), 2);
		$minConsume = round(max(0, (float)($rule['minConsume'] ?? 0)), 2);
		$validDays = max(0, (int)($rule['validDays'] ?? 30));
		$cid = $this->issueMemberCoupon($shop, (int)$m['id'], (string)$p['name'], $amount, $minConsume, '扫码领券', $validDays);
		if ($cid <= 0) return ['success' => false, 'message' => '领券失败，请稍后再试'];
		$db->createCommand()->update('tbl_member_coupons', ['promo_id' => $promoId], ['id' => $cid])->execute();
		return ['success' => true, 'message' => '领取成功', 'data' => [
			'couponId' => $cid, 'title' => (string)$p['name'], 'amount' => $amount,
			'minConsume' => $minConsume, 'validDays' => $validDays,
		]];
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

	/** 点餐 H5 基址：优先门店配置 h5_order_url，缺省用当前接口地址 */
	private function h5OrderBase($shop)
	{
		$base = trim((string)$this->shopSetting($shop, 'h5_order_url', ''));
		if ($base === '') {
			$base = \Yii::$app->request->getHostInfo();
		}
		$base = rtrim($base, '/');
		if (substr($base, -10) !== 'index.html') {
			$base .= '/index.html';
		}
		return $base;
	}

	/** 桌台二维码链接（扫码直达点餐首页并锁定桌台） */
	private function tableQrUrl($base, $shopCode, $tableId)
	{
		return $base . '#/pages/index/index?shopCode=' . rawurlencode($shopCode) . '&tableId=' . (int)$tableId;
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
		$shop = $this->currentShopCode();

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
		$base = $this->h5OrderBase($shop);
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
		$shop = $this->currentShopCode();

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
		$base = $this->h5OrderBase($shop);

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

		if (!$this->sendToNetPrinter($printer['ip'], $printer['port'], $bytes, $err)) {
			\Yii::warning('桌台二维码打印失败：' . $err, 'print');
			return $this->bossFail('打印失败：' . $err);
		}

		$this->writeOpLog($boss->employee_no, '打印桌台二维码', $shop,
			'打印 ' . count($rows) . ' 张（' . implode('、', array_column($rows, 'TableNo')) . '）· ' . $printer['name'],
			'', '老板助手');
		if (!empty($printer['id'])) {
			\Yii::$app->db->createCommand('UPDATE tbl_printers SET today_prints = today_prints + 1 WHERE id = :i',
				[':i' => (int)$printer['id']])->execute();
		}

		return $this->bossOk([
			'count'   => count($rows),
			'printer' => ['name' => $printer['name'], 'address' => $printer['ip'] . ':' . $printer['port']],
		], '已发送 ' . count($rows) . ' 张到 ' . $printer['name']);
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
		return $r['ok'] ? $this->bossOk($r['data'] ?? [], $r['message']) : $this->bossFail($r['message']);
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

		$payload = $this->buildEscPosReceipt($body);
		$err = '';
		if (!$this->sendToNetPrinter($printer['ip'], $printer['port'], $payload, $err)) {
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
		if (!empty($printer['id'])) {
			$db->createCommand('UPDATE tbl_printers SET today_prints = today_prints + 1 WHERE id = :i',
				[':i' => (int)$printer['id']])->execute();
		}

		return $this->bossOk([
			'id'      => $id,
			'printed' => true,
			'printer' => ['name' => $printer['name'], 'address' => $printer['ip'] . ':' . $printer['port']],
		], '已发送到打印机');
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

	/** 桌台列表数据（区域 + 状态 + 汇总 + 本店员工） */
	private function tableListCore($shopCode)
	{
		$db = \Yii::$app->db;
		$rows = $db->createCommand(
			'SELECT Id, TableNo, Area, People, Status, Waiter, OrderedCount, ServedCount, Amount,
			        Duration, OrderId, CustomerName, ReservedTime, RemainingTime, Deposit,
			        TableType, Bookable, Enabled
			   FROM tbl_tables WHERE shop_code = :c ORDER BY Id ASC',
			[':c' => $shopCode])->queryAll();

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

		$list = [];
		foreach ($rows as $r) {
			$state = (int)$r['Enabled'] === 0 ? 'disabled' : $this->tableState($r['Status']);
			$summary[$state]++;
			$area = trim((string)$r['Area']);
			if ($area === '') $area = '未分区';
			if (!in_array($area, $areas, true)) $areas[] = $area;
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
				'customerName'  => trim((string)$r['CustomerName']),
				'reservedTime'  => trim((string)$r['ReservedTime']),
				'remainingTime' => trim((string)$r['RemainingTime']),
				'deposit'       => round((float)$r['Deposit'], 2),
				'depositPaid'   => (float)$r['Deposit'] > 0,
				'tableType'     => trim((string)$r['TableType']) ?: '方桌',
				'bookable'      => (int)$r['Bookable'] === 1,
				'enabled'       => (int)$r['Enabled'] === 1,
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
		return ['areas' => $areas, 'list' => $list, 'summary' => $summary, 'staff' => $staff];
	}

	/** 新增 / 编辑桌台 */
	private function tableSaveCore($ctx, $data)
	{
		$id        = (int)($data['id'] ?? 0);
		$tableNo   = trim((string)($data['tableNo'] ?? ''));
		$area      = trim((string)($data['area'] ?? ''));
		$people    = max(1, min(99, (int)($data['people'] ?? 4)));
		$tableType = trim((string)($data['tableType'] ?? '方桌'));
		if (!in_array($tableType, ['方桌', '圆桌', '卡座', '包间'], true)) $tableType = '方桌';
		$bookable  = !empty($data['bookable']) ? 1 : 0;
		$enabled   = isset($data['enabled']) ? (!empty($data['enabled']) ? 1 : 0) : 1;
		$waiterNo  = trim((string)($data['waiterNo'] ?? ''));
		if ($tableNo === '' || $area === '') {
			return ['ok' => false, 'message' => '桌台编号和区域不能为空'];
		}

		$db = \Yii::$app->db;
		$shopCode = $ctx['shopCode'];
		$dup = $db->createCommand(
			'SELECT Id FROM tbl_tables WHERE shop_code = :c AND Area = :a AND TableNo = :n AND Id <> :id LIMIT 1',
			[':c' => $shopCode, ':a' => $area, ':n' => $tableNo, ':id' => $id])->queryScalar();
		if ($dup) {
			return ['ok' => false, 'message' => "该区域已存在桌台「{$tableNo}」"];
		}

		// 开台服务员：按工号在本店员工里解析姓名
		$waiter = '';
		if ($waiterNo !== '') {
			$waiter = (string)$db->createCommand(
				'SELECT name FROM tbl_cashiers WHERE shop_code = :c AND employee_no = :n AND status = :s LIMIT 1',
				[':c' => $shopCode, ':n' => $waiterNo, ':s' => '正常'])->queryScalar();
			if ($waiter === '') {
				return ['ok' => false, 'message' => '开台服务员不存在或已停用'];
			}
		}

		if ($id > 0) {
			$row = $db->createCommand('SELECT Id, Status, TableNo, Area FROM tbl_tables WHERE Id = :id AND shop_code = :c',
				[':id' => $id, ':c' => $shopCode])->queryOne();
			if (!$row) {
				return ['ok' => false, 'message' => '桌台不存在'];
			}
			$state = $this->tableState($row['Status']);
			$busy  = $state !== 'idle' && $state !== 'disabled';
			if ($busy && ($tableNo !== (string)$row['TableNo'] || $area !== (string)$row['Area'])) {
				return ['ok' => false, 'message' => '桌台使用中不能修改桌号/区域，请先结账清台'];
			}
			if ($busy && $enabled === 0) {
				return ['ok' => false, 'message' => '桌台使用中不能停用，请先结账清台'];
			}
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
			if ($waiter !== '') {
				$attrs['Waiter'] = $waiter;
			}
			$db->createCommand()->update('tbl_tables', $attrs, ['Id' => $id])->execute();
		} else {
			$db->createCommand()->insert('tbl_tables', [
				'shop_code' => $shopCode, 'TableNo' => $tableNo, 'Area' => $area,
				'People' => $people, 'TableType' => $tableType,
				'Bookable' => $bookable, 'Enabled' => $enabled,
				'Status' => $enabled === 1 ? '空闲' : '已停用',
				'Waiter' => $waiter,
			])->execute();
		}
		$this->writeOpLog($ctx['opNo'], $id > 0 ? '编辑桌台' : '添加桌台',
			"{$area}-{$tableNo}", "{$people} 人桌 · {$tableType}" . ($enabled ? '' : ' · 已停用'),
			'', $ctx['device'], $ctx['opName']);
		return ['ok' => true, 'message' => $id > 0 ? '桌台已更新' : '桌台已添加'];
	}

	/** 开台 */
	private function tableOpenCore($ctx, $data)
	{
		$db = \Yii::$app->db;
		$shopCode = $ctx['shopCode'];
		$id     = (int)($data['tableId'] ?? 0);
		$people = (int)($data['people'] ?? 0);

		$row = $db->createCommand('SELECT * FROM tbl_tables WHERE Id = :id AND shop_code = :c',
			[':id' => $id, ':c' => $shopCode])->queryOne();
		if (!$row) {
			return ['ok' => false, 'message' => '桌台不存在'];
		}
		$state = (int)$row['Enabled'] === 0 ? 'disabled' : $this->tableState($row['Status']);
		if ($state === 'disabled') {
			return ['ok' => false, 'message' => '桌台已停用，请先在桌台管理中启用'];
		}
		if ($state !== 'idle') {
			return ['ok' => false, 'message' => '桌台当前不是空闲状态'];
		}
		if ($people < 1) {
			$people = max(1, (int)$row['People']);
		}

		$db->createCommand()->insert('tbl_orders', [
			'shop_code' => $shopCode,
			'OrderNo'   => date('YmdHis') . mt_rand(100, 999),
			'TableNo'   => (string)$row['TableNo'],
			'People'    => $people,
			'Status'    => '进行中',
			'Time'      => date('Y-m-d H:i:s'),
			'Waiter'    => trim((string)$row['Waiter']) !== '' ? (string)$row['Waiter'] : $ctx['opName'],
			'Amount'    => 0, 'Subtotal' => 0, 'Discount' => 0,
			'ItemCount' => 0, 'QtyCount' => 0, 'Dishes' => '[]',
		])->execute();
		$orderId = (int)$db->getLastInsertID();

		$db->createCommand()->update('tbl_tables', [
			'Status' => '用餐中', 'People' => $people,
			'OrderedCount' => 0, 'ServedCount' => 0, 'Amount' => 0, 'Duration' => 0,
			'OrderId' => $orderId, 'CustomerName' => '', 'ReservedTime' => '', 'RemainingTime' => '', 'Deposit' => 0,
		], ['Id' => $id])->execute();

		$this->writeOpLog($ctx['opNo'], '桌台开台',
			"{$row['Area']}-{$row['TableNo']}", "{$people} 位 · 单号 {$orderId}", '', $ctx['device'], $ctx['opName']);

		// 叫号取餐：下单自动入队（0000 号桌 = 外带；入队失败不影响开台）
		try {
			$this->pickupEnqueue($shopCode, $orderId,
				(string)$row['TableNo'] === '0000' ? '外带' : '堂食',
				(string)$row['TableNo'], $ctx['opName']);
		} catch (\Throwable $e) { /* ignore */ }

		return ['ok' => true, 'message' => '已开台', 'data' => ['orderId' => $orderId]];
	}

	/** 默认桌台（0000 号）：取或建 → 续点 / 复位 → 自动开台 */
	private function tableDefaultCore($ctx, $data)
	{
		$db = \Yii::$app->db;
		$shopCode = $ctx['shopCode'];
		$no = '0000';

		$row = $db->createCommand(
			'SELECT * FROM tbl_tables WHERE shop_code = :c AND TableNo = :n ORDER BY Id ASC',
			[':c' => $shopCode, ':n' => $no])->queryOne();

		if (!$row) {
			// 首次使用：自动建一台不占桌位、不参与预订的「收银默认台」
			$db->createCommand()->insert('tbl_tables', [
				'shop_code' => $shopCode, 'TableNo' => $no, 'Area' => '默认',
				'People' => 1, 'TableType' => '收银台', 'Bookable' => 0, 'Enabled' => 1,
				'Status' => '空闲', 'Waiter' => '', 'OrderedCount' => 0, 'ServedCount' => 0,
				'Amount' => 0, 'Duration' => 0, 'OrderId' => 0,
				'CustomerName' => '', 'ReservedTime' => '', 'RemainingTime' => '', 'Deposit' => 0,
			])->execute();
			$row = $db->createCommand('SELECT * FROM tbl_tables WHERE Id = :id',
				[':id' => (int)$db->getLastInsertID()])->queryOne();
			$this->writeOpLog($ctx['opNo'], '创建默认桌台', '默认-0000',
				'收银点单默认台自动创建', '重要', $ctx['device'], $ctx['opName']);
		}

		$tableId = (int)$row['Id'];
		if ((int)$row['Enabled'] === 0) {
			return ['ok' => false, 'message' => '默认桌台 0000 已停用，请先在「桌台管理」中启用'];
		}

		// 1) 台上有未结订单（含挂单/待结账）→ 直接续点，不重复开台
		$orderId = (int)$row['OrderId'];
		$resumed = false;
		if ($orderId > 0) {
			$order = $db->createCommand('SELECT Id, Status FROM tbl_orders WHERE Id = :i AND shop_code = :c',
				[':i' => $orderId, ':c' => $shopCode])->queryOne();
			if ($order && in_array((string)$order['Status'], ['进行中', '待结账'], true)) {
				$resumed = true;
			} else {
				$orderId = 0;   // 订单已结账/已退单 → 视为残留
			}
		}

		// 2) 需要新开台：先把残留状态复位为空闲（结账后未清台、被预订、无单用餐中等）
		if (!$resumed) {
			if ($this->tableState($row['Status']) !== 'idle') {
				$db->createCommand()->update('tbl_tables', [
					'Status' => '空闲', 'Waiter' => '', 'OrderedCount' => 0, 'ServedCount' => 0,
					'Amount' => 0, 'Duration' => 0, 'OrderId' => 0,
					'CustomerName' => '', 'ReservedTime' => '', 'RemainingTime' => '', 'Deposit' => 0,
				], ['Id' => $tableId])->execute();
			}
			$open = $this->tableOpenCore($ctx, ['tableId' => $tableId, 'people' => 0]);
			if (!$open['ok']) {
				return ['ok' => false, 'message' => $open['message']];
			}
			$orderId = (int)($open['data']['orderId'] ?? 0);
			$row = $db->createCommand('SELECT * FROM tbl_tables WHERE Id = :id',
				[':id' => $tableId])->queryOne();
		}

		return ['ok' => true, 'message' => $resumed ? '已回到默认桌台 0000（账单未结）' : '已进入默认桌台 0000', 'data' => [
			'tableId' => $tableId,
			'tableNo' => (string)$row['TableNo'],
			'area'    => (string)$row['Area'],
			'people'  => (int)$row['People'],
			'waiter'  => (string)$row['Waiter'],
			'orderId' => $orderId,
			'state'   => $this->tableState($row['Status']),
			'resumed' => $resumed,
		]];
	}

	/** 清台 / 取消预订 */
	private function tableCleanCore($ctx, $data)
	{
		$db = \Yii::$app->db;
		$shopCode = $ctx['shopCode'];
		$id = (int)($data['tableId'] ?? 0);

		$row = $db->createCommand('SELECT * FROM tbl_tables WHERE Id = :id AND shop_code = :c',
			[':id' => $id, ':c' => $shopCode])->queryOne();
		if (!$row) {
			return ['ok' => false, 'message' => '桌台不存在'];
		}
		$state = $this->tableState($row['Status']);
		if ($state !== 'cleaning' && $state !== 'reserved') {
			return ['ok' => false, 'message' => '只有「待清台 / 已预订」的桌台可以执行此操作'];
		}

		$db->createCommand()->update('tbl_tables', [
			'Status' => '空闲', 'Waiter' => '', 'OrderedCount' => 0, 'ServedCount' => 0,
			'Amount' => 0, 'Duration' => 0, 'OrderId' => 0,
			'CustomerName' => '', 'ReservedTime' => '', 'RemainingTime' => '', 'Deposit' => 0,
		], ['Id' => $id])->execute();

		$isCancel = $state === 'reserved';
		$this->writeOpLog($ctx['opNo'], $isCancel ? '取消预订' : '桌台清台',
			"{$row['Area']}-{$row['TableNo']}",
			$isCancel ? "取消「{$row['CustomerName']}」的预订" : '已恢复空闲', '重要', $ctx['device'], $ctx['opName']);
		return ['ok' => true, 'message' => $isCancel ? '预订已取消' : '已清台'];
	}

	/** 新增预订 */
	private function tableReserveCore($ctx, $data)
	{
		$id       = (int)($data['tableId'] ?? 0);
		$name     = trim((string)($data['customerName'] ?? ''));
		$resvTime = trim((string)($data['reservedTime'] ?? ''));
		$deposit  = max(0, round((float)($data['deposit'] ?? 0), 2));
		$paid     = !empty($data['depositPaid']);
		if ($name === '' || !preg_match('/^\d{1,2}:\d{2}$/', $resvTime)) {
			return ['ok' => false, 'message' => '请填写预订人和到店时间（HH:MM）'];
		}

		$db = \Yii::$app->db;
		$shopCode = $ctx['shopCode'];
		$row = $db->createCommand('SELECT * FROM tbl_tables WHERE Id = :id AND shop_code = :c',
			[':id' => $id, ':c' => $shopCode])->queryOne();
		if (!$row) {
			return ['ok' => false, 'message' => '桌台不存在'];
		}
		if ((int)$row['Enabled'] === 0) {
			return ['ok' => false, 'message' => '桌台已停用，请先在桌台管理中启用'];
		}
		if ((int)$row['Bookable'] === 0) {
			return ['ok' => false, 'message' => '该桌台已关闭预订，请先在桌台管理中开启「可被预订」'];
		}
		if ($this->tableState($row['Status']) !== 'idle') {
			return ['ok' => false, 'message' => '只有空闲桌台可以预订'];
		}

		// 剩余时间：今天该时刻 - 现在；已过则按明天算
		$ts = strtotime(date('Y-m-d ') . $resvTime);
		if ($ts !== false && $ts <= time()) {
			$ts += 86400;
			$dayPrefix = '明天 ';
		} else {
			$dayPrefix = '';
		}
		$diff = max(0, $ts - time());
		$h = (int)floor($diff / 3600);
		$m = (int)round(($diff % 3600) / 60);
		$remaining = $h > 0 ? "{$h}小时{$m}分" : "{$m}分钟";

		$db->createCommand()->update('tbl_tables', [
			'Status' => '已预订', 'CustomerName' => $name, 'ReservedTime' => $resvTime,
			'RemainingTime' => $dayPrefix . $remaining, 'Deposit' => $paid ? $deposit : 0,
		], ['Id' => $id])->execute();

		$this->writeOpLog($ctx['opNo'], '新增桌台预订',
			"{$row['Area']}-{$row['TableNo']}",
			"「{$name}」预订 {$resvTime}" . ($deposit > 0 ? " · 预订金 ¥{$deposit}" . ($paid ? '（已付）' : '（未付）') : ''),
			'重要', $ctx['device'], $ctx['opName']);
		return ['ok' => true, 'message' => '预订成功'];
	}

	/** 换台 */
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
			'CustomerName' => '', 'ReservedTime' => '', 'RemainingTime' => '', 'Deposit' => 0,
		], ['Id' => $to['Id']])->execute();
		$db->createCommand()->update('tbl_tables', [
			'Status' => '空闲', 'Waiter' => '', 'OrderedCount' => 0, 'ServedCount' => 0,
			'Amount' => 0, 'Duration' => 0, 'OrderId' => 0,
			'CustomerName' => '', 'ReservedTime' => '', 'RemainingTime' => '', 'Deposit' => 0,
		], ['Id' => $from['Id']])->execute();
		if ((int)$from['OrderId'] > 0) {
			$db->createCommand()->update('tbl_orders',
				['TableNo' => (string)$to['TableNo']], ['Id' => (int)$from['OrderId']])->execute();
		}

		$this->writeOpLog($ctx['opNo'], '桌台换台',
			"{$from['Area']}-{$from['TableNo']} → {$to['Area']}-{$to['TableNo']}",
			"整单换至「{$to['TableNo']}」", '重要', $ctx['device'], $ctx['opName']);
		return ['ok' => true, 'message' => '换台成功'];
	}

	/** 并台 */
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

		$db->createCommand()->update('tbl_tables', [
			'People'       => min(99, (int)$to['People'] + (int)$from['People']),
			'OrderedCount' => (int)$to['OrderedCount'] + (int)$from['OrderedCount'],
			'ServedCount'  => (int)$to['ServedCount'] + (int)$from['ServedCount'],
			'Amount'       => round((float)$to['Amount'] + (float)$from['Amount'], 2),
			'Duration'     => max((int)$to['Duration'], (int)$from['Duration']),
		], ['Id' => $to['Id']])->execute();
		$db->createCommand()->update('tbl_tables', [
			'Status' => '空闲', 'Waiter' => '', 'OrderedCount' => 0, 'ServedCount' => 0,
			'Amount' => 0, 'Duration' => 0, 'OrderId' => 0,
			'CustomerName' => '', 'ReservedTime' => '', 'RemainingTime' => '', 'Deposit' => 0,
		], ['Id' => $from['Id']])->execute();
		if ((int)$from['OrderId'] > 0) {
			$db->createCommand()->update('tbl_orders',
				['Status' => '已并台', 'Waiter' => $to['Waiter']], ['Id' => (int)$from['OrderId']])->execute();
		}

		$this->writeOpLog($ctx['opNo'], '桌台并台',
			"{$from['Area']}-{$from['TableNo']} → {$to['Area']}-{$to['TableNo']}",
			"「{$from['TableNo']}」¥{$from['Amount']} 并入「{$to['TableNo']}」", '重要', $ctx['device'], $ctx['opName']);
		return ['ok' => true, 'message' => '并台成功'];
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

		$items = [];
		$orderedAmount = 0;
		$dishCount = 0;
		foreach ($db->createCommand(
			'SELECT i.id, i.product_id, i.product_name, i.price, i.qty, i.spec, i.served_qty, i.return_qty,
			        p.tax_rate AS tax_rate, p.tax_type AS tax_type
			   FROM tbl_order_items i
			   LEFT JOIN tbl_products p ON p.id = i.product_id
			    AND p.shop_code = i.shop_code COLLATE utf8mb4_unicode_ci
			  WHERE i.order_id = :o AND i.shop_code = :c ORDER BY i.id ASC',
			[':o' => $orderId, ':c' => $shopCode])->queryAll() as $r) {
			$qty = (int)$r['qty'];
			$returnQty = (int)($r['return_qty'] ?? 0);
			$effQty = max(0, $qty - $returnQty);
			$amount = round((float)$r['price'] * $effQty, 2);
			$orderedAmount += $amount;
			$dishCount += $effQty;
			$items[] = [
				'id'        => (int)$r['id'],
				'productId' => (int)$r['product_id'],
				'name'      => (string)$r['product_name'],
				'price'     => round((float)$r['price'], 2),
				'qty'       => $qty,
				'returnQty' => $returnQty,
				'effQty'    => $effQty,
				'spec'      => (string)$r['spec'],
				'servedQty' => (int)$r['served_qty'],
				'amount'    => $amount,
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
				'tableNo'       => (string)$order['TableNo'],
				'people'        => (int)$order['People'],
				'status'        => (string)$order['Status'],
				'waiter'        => (string)$order['Waiter'],
				'remark'        => (string)$order['Remark'],
				'openTime'      => date('H:i', $openTs),
				'openDate'      => date('Ymd', $openTs),
				'durationMin'   => $durationMin,
				'orderedAmount' => round($orderedAmount, 2),
				'dishCount'     => $dishCount,
				'itemCount'     => (int)$order['ItemCount'],
				'qtyCount'      => (int)$order['QtyCount'],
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

	/** 点菜 / 加菜下单：新加菜品入库并汇总到订单与桌台 */
	private function tableOrderSubmitCore($ctx, $data)
	{
		$db = \Yii::$app->db;
		$shopCode = $ctx['shopCode'];
		$orderId = (int)($data['orderId'] ?? 0);
		$itemsIn = isset($data['items']) && is_array($data['items']) ? $data['items'] : [];
		$remark = mb_substr(trim((string)($data['remark'] ?? '')), 0, 200);

		$order = $db->createCommand('SELECT * FROM tbl_orders WHERE Id = :id AND shop_code = :c',
			[':id' => $orderId, ':c' => $shopCode])->queryOne();
		if (!$order) {
			return ['ok' => false, 'message' => '订单不存在'];
		}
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
		foreach ($itemsIn as $it) {
			$pid = (int)($it['productId'] ?? $it['id'] ?? 0);
			$qty = (int)($it['qty'] ?? 0);
			if ($pid <= 0 || $qty <= 0) {
				return ['ok' => false, 'message' => '菜品数量不合法'];
			}
			$qty = min(99, $qty);
			$isGift = !empty($it['isGift']);
			$p = $db->createCommand(
				'SELECT id, name, price, soldout, use_stock, stock_qty FROM tbl_products WHERE id = :id AND shop_code = :c',
				[':id' => $pid, ':c' => $shopCode])->queryOne();
			if (!$p) {
				return ['ok' => false, 'message' => '菜品不存在或已删除（#' . $pid . '）'];
			}
			if (!$isGift && (int)$p['soldout'] === 1) {
				return ['ok' => false, 'message' => '「' . $p['name'] . '」已估清，暂时不能下单'];
			}
			// 启用库存管控的菜品：无货直接拒绝（防止卖不出的菜继续下单）
			if (!$isGift && (int)$p['use_stock'] === 1 && (float)$p['stock_qty'] <= 0) {
				$left = (float)$p['stock_qty'];
				return ['ok' => false, 'message' => '「' . $p['name'] . '」' . ($left < 0 ? '已超卖' : '库存为 0') . '，请先补货'];
			}
			$spec = mb_substr(trim((string)($it['spec'] ?? '')), 0, 100);
			if ($isGift) {
				$newItems[] = [
					'product_id' => $pid,
					'product_name' => (string)$p['name'],
					'price' => 0,
					'qty' => $qty,
					'spec' => $spec !== '' ? $spec : '赠品',
					'is_gift' => true,
				];
			} else {
				$paidQtyNew[$pid] = ($paidQtyNew[$pid] ?? 0) + $qty;
				$newItems[] = [
					'product_id' => $pid,
					'product_name' => (string)$p['name'],
					'price' => round((float)$p['price'], 2),
					'qty' => $qty,
					'spec' => $spec,
					'is_gift' => false,
				];
			}
		}

		// 库存硬拦截（店铺开关 stock_hard_block）：下单数量超过剩余库存 → 整单拒绝
		// 关闭时仅由 stockSaleOutCore 在扣减后返回提示（允许超卖，不阻塞营业）
		if ($paidQtyNew && $this->stockHardBlockOn($shopCode)) {
			foreach ($paidQtyNew as $pid => $q) {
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
			$paidQtyAll = $paidQtyNew;
			$giftedAlready = [];
			foreach ($db->createCommand(
				'SELECT product_id, qty, price FROM tbl_order_items WHERE order_id = :o AND shop_code = :c',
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
		$tx = $db->beginTransaction();
		try {
			$isNewOrder = (int)$order['QtyCount'] === 0;
			foreach ($newItems as $ni) {
				$db->createCommand()->insert('tbl_order_items', [
					'shop_code' => $shopCode,
					'order_id' => $orderId,
					'product_id' => $ni['product_id'],
					'product_name' => $ni['product_name'],
					'price' => $ni['price'],
					'qty' => $ni['qty'],
					'spec' => $ni['spec'],
					'served_qty' => 0,
				])->execute();
			}

			// 售卖出库：扣减启用库存管控的菜品（扣到 0 自动估清），逐笔写库存流水
			if ($newItems) {
				$stockAlerts = $this->stockSaleOutCore($db, $shopCode, array_map(function ($ni) {
					return ['product_id' => $ni['product_id'], 'qty' => $ni['qty'], 'price' => $ni['price']];
				}, $newItems), (string)$order['OrderNo'], $ctx['opName']);
			}

			// 重新汇总整单（含本次新加）
			$rows = $db->createCommand(
				'SELECT product_name, price, qty FROM tbl_order_items WHERE order_id = :o AND shop_code = :c',
				[':o' => $orderId, ':c' => $shopCode])->queryAll();
			$subtotal = 0;
			$qtyCount = 0;
			$names = [];
			$dishes = [];
			foreach ($rows as $r) {
				$subtotal += (float)$r['price'] * (int)$r['qty'];
				$qtyCount += (int)$r['qty'];
				if (!isset($names[$r['product_name']])) {
					$names[$r['product_name']] = true;
					$dishes[] = ['name' => $r['product_name'], 'price' => round((float)$r['price'], 2), 'qty' => (int)$r['qty']];
				}
			}
			$subtotal = round($subtotal, 2);

			$attrs = [
				'Subtotal' => $subtotal,
				'Amount' => $subtotal,
				'Discount' => 0,
				'ItemCount' => count($names),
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
			$tx->commit();
		} catch (\Exception $e) {
			if ($tx && $tx->isActive) $tx->rollBack();
			return ['ok' => false, 'message' => '下单失败：' . $e->getMessage()];
		}

		$this->writeOpLog($ctx['opNo'],
			$isNewOrder ? '桌台点菜下单' : '桌台加菜下单',
			(string)$order['TableNo'],
			(count($newItems) ? '新加 ' . count($newItems) . ' 项' : '仅整单备注') . ' · 整单 ¥' . $subtotal,
			'', $ctx['device'], $ctx['opName']);
		// 档口自动出单：按 分类→档口 分配，网口厨打机服务端直发（失败不影响下单）
		if ($newItems) {
			$this->stallKitchenPrint($db, $shopCode, $order, $newItems);
		}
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
		return ['ok' => true, 'message' => $msg,
			'data' => ['orderedAmount' => $subtotal, 'dishCount' => $qtyCount,
				'stockAlerts' => $stockAlerts, 'stockTip' => $stockTip]];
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
	protected function computeMemberDiscount($shopCode, $orderId, $memberId)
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
		$items = $db->createCommand(
			'SELECT i.product_id, i.price, i.qty, p.member_price, p.member_discount
			   FROM tbl_order_items i LEFT JOIN tbl_products p ON p.id = i.product_id
			  WHERE i.order_id = :o AND i.shop_code = :c AND i.price > 0',
			[':o' => $orderId, ':c' => $shopCode])->queryAll();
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

	/** 店铺券规则（新人/生日两档，内置默认；后续要可配时换成配置表即可） */
	protected function couponRules()
	{
		return [
			'新人' => ['title' => '新人券', 'amount' => 10.0, 'minConsume' => 0.0, 'validDays' => 30],
			'生日' => ['title' => '生日专属券', 'amount' => 20.0, 'minConsume' => 0.0, 'validDays' => 30],
		];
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
		$rule = $this->couponRules()['生日'];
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
	 * 收款内核（整单结清 / AA 分笔收款共用）
	 *
	 * 语义：每调用一次就往 tbl_order_payment 记一笔收款；累计（实收 + 会员余额抵扣）≥ 订单应收时
	 *      才把订单置「已结账」、桌台置「待清台」；没收齐则订单保持「进行中」，可继续收下一笔。
	 *      所以「收到多少现金算多少，剩下的尾款再用扫码/银行卡一次性结清」天然成立。
	 *
	 * 入参：orderId、method(现金/扫码支付/银行卡)、amount(本笔实收)、balanceUsed(本笔会员余额抵扣)、
	 *      memberId、changeAmount(本笔找零)、payerSeq/payerName/shareAmount(分摊信息,可选)、remark
	 */
	private function recordPaymentCore($ctx, $data)
	{
		$db = \Yii::$app->db;
		$shopCode = $ctx['shopCode'];
		$orderId = (int)($data['orderId'] ?? 0);
		$method = trim((string)($data['method'] ?? ($data['payMethod'] ?? '扫码支付')));
		$amount = round((float)($data['amount'] ?? 0), 2);           // 本笔实收（现金/扫码/刷卡入账额）
		$change = round((float)($data['changeAmount'] ?? 0), 2);     // 本笔找零（仅现金有意义）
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

		if ($orderId <= 0) {
			return ['ok' => false, 'message' => '缺少订单号'];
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
		try {
			$order = $db->createCommand('SELECT * FROM tbl_orders WHERE Id = :id AND shop_code = :c FOR UPDATE',
				[':id' => $orderId, ':c' => $shopCode])->queryOne();
			if (!$order) throw new \Exception('订单不存在');
			if (trim((string)$order['Status']) !== '进行中') {
				throw new \Exception('订单已结束（' . $order['Status'] . '），无需重复收款');
			}
			$tableNo = (string)$order['TableNo'];
			$orderNo = (string)$order['OrderNo'];
			$total = round((float)$order['Amount'], 2);

			// 服务费：仅首笔收款（尚无成功收款记录且订单行未落服务费）时按收银端上报值落到订单行
			//   应收 = 菜品金额(Amount) + 服务费(ServiceFee)；AA 分账按含服务费的总额均摊
			$hadPayments = (int)$db->createCommand(
				"SELECT COUNT(*) FROM tbl_order_payment WHERE order_id = :o AND status = 'success'",
				[':o' => $orderId])->queryScalar() > 0;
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
				$promoAmount = round(min($promoAmount, (float)$order['Amount']), 2);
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
				list($mbrCalc, $mbrLevel) = $this->computeMemberDiscount($shopCode, $orderId, $memberId);
				if ($mbrCalc > 0.001) {
					$mbrCalc = round(min($mbrCalc, (float)$order['Amount']), 2);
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
					if (round((float)$cpn['min_consume'], 2) > round((float)$order['Amount'], 2) + 0.001) {
						throw new \Exception('未达用券门槛（满 ¥' . number_format((float)$cpn['min_consume'], 2) . ' 可用）');
					}
					$cpnBase = round((float)$order['Amount'] - $orderPromo - $orderMbr, 2);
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
			if ($change > $amount) $change = 0;   // 找零不可能大于本笔实收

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

			$upd = [
				'PayMethod'      => $finalPay,
				'Cashier'        => (string)$ctx['opName'],
				'ReceivedAmount' => $received,
				'BalanceUsed'    => $receivedBalance,
				'ChangeAmount'   => round((float)$order['ChangeAmount'] + ($amount > 0 ? $change : 0), 2),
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
				$db->createCommand()->update('tbl_tables', ['Status' => '待清台'],
					'OrderId = :o AND shop_code = :c',
					[':o' => $orderId, ':c' => $shopCode])->execute();
			}
			$tx->commit();
		} catch (\Exception $e) {
			if ($tx && $tx->isActive) $tx->rollBack();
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

		return ['ok' => true, 'message' => $settled ? '结账成功，桌台已置为待清台' : '收款成功', 'data' => [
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
			'paidAmount'      => $amount,
			'balanceUsed'     => $balanceUsed,
			'memberName'      => $memberName,
			'changeAmount'    => $change,
			'received'        => $received,
			'receivedBalance' => $receivedBalance,
			'remain'          => max(0, $remain),
			'payMethod'       => $finalPay,
			'settled'         => $settled,
		]];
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
		$total = round((float)$order['Amount'] + $orderFee - $orderPromo - $orderMbr - $orderCpn, 2);
		$remain = round($total - $received - $receivedBalance, 2);

		return ['ok' => true, 'message' => '', 'data' => [
			'orderId'         => $orderId,
			'orderNo'         => (string)$order['OrderNo'],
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

	/** 新增/编辑桌台 路由：index.php?r=tblgoods/table-save */
	public function actionTableSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->tableSaveCore($this->posTableCtx($data), $data);
		return ['success' => $r['ok'], 'message' => $r['message'], 'data' => $r['data'] ?? []];
	}

	/** 开台 路由：index.php?r=tblgoods/table-open */
	public function actionTableOpen()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->withOrderKey($this->tableOpenCore($this->posTableCtx($data), $data));
		return ['success' => $r['ok'], 'message' => $r['message'], 'data' => $r['data'] ?? []];
	}

	/** 清台 / 取消预订 路由：index.php?r=tblgoods/table-clean */
	public function actionTableClean()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->tableCleanCore($this->posTableCtx($data), $data);
		return ['success' => $r['ok'], 'message' => $r['message'], 'data' => $r['data'] ?? []];
	}

	/**
	 * 收银默认桌台（0000 号）：首页「收银点单」直接进入，无需先选桌台
	 * 路由：index.php?r=tblgoods/table-default
	 * 入参：{ operatorNo?, device? }
	 * 返回：data:{tableId,tableNo,area,people,waiter,orderId,state,resumed}
	 * 逻辑：本店无 0000 台则自动创建；该台上有未结订单（进行中/待结账）则直接续点；
	 *       残留状态（待清台 / 已预订 / 无单用餐中）先复位为空闲再自动开台。
	 */
	public function actionTableDefault()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->tableDefaultCore($this->posTableCtx($data), $data);
		return ['success' => $r['ok'], 'message' => $r['message'], 'data' => $r['data'] ?? []];
	}

	/** 新增预订 路由：index.php?r=tblgoods/table-reserve */
	public function actionTableReserve()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->tableReserveCore($this->posTableCtx($data), $data);
		return ['success' => $r['ok'], 'message' => $r['message'], 'data' => $r['data'] ?? []];
	}

	/** 换台 路由：index.php?r=tblgoods/table-move */
	public function actionTableMove()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->tableMoveCore($this->posTableCtx($data), $data);
		return ['success' => $r['ok'], 'message' => $r['message'], 'data' => $r['data'] ?? []];
	}

	/** 并台 路由：index.php?r=tblgoods/table-merge */
	public function actionTableMerge()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->tableMergeCore($this->posTableCtx($data), $data);
		return ['success' => $r['ok'], 'message' => $r['message'], 'data' => $r['data'] ?? []];
	}

	/** 桌台订单明细（点餐页右侧已下单区） 路由：index.php?r=tblgoods/table-order-detail */
	/** 成功响应统一附带订单支付凭据 orderKey（优先取响应 data.orderId，兜底请求 orderId），顾客端凭它匿名支付 */
	private function withOrderKey($r, $fallbackOrderId = 0)
	{
		if (!empty($r['ok'])) {
			$oid = isset($r['data']['orderId']) ? (int)$r['data']['orderId'] : (int)$fallbackOrderId;
			if ($oid > 0) {
				$k = $this->orderKeyEnsure($oid);
				if ($k !== '') $r['data']['orderKey'] = $k;
			}
		}
		return $r;
	}

	public function actionTableOrderDetail()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->withOrderKey($this->tableOrderDetailCore($this->posTableCtx($data), $data), (int)($data['orderId'] ?? 0));
		return ['success' => $r['ok'], 'message' => $r['message'] ?? '', 'data' => $r['data'] ?? []];
	}

	/** 点菜 / 加菜下单 路由：index.php?r=tblgoods/table-order-submit */
	public function actionTableOrderSubmit()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->withOrderKey($this->tableOrderSubmitCore($this->posTableCtx($data), $data), (int)($data['orderId'] ?? 0));
		return ['success' => $r['ok'], 'message' => $r['message'], 'data' => $r['data'] ?? []];
	}

	/**
	 * 退菜（点餐宝/收银端：进行中订单按行退菜） 路由：index.php?r=tblgoods/order-item-return
	 * POST JSON: { orderId, itemId, qty, reason, operatorNo, device }
	 * 规则：
	 *   - 仅「进行中」订单可退；店长/管理员才可操作（服务员提示找店长）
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

		// 权限：店长/管理员
		$op = $this->findCashier($ctx['opNo']);
		if (!$op || !in_array($op->role, ['店长', '管理员'], true)) {
			return ['success' => false, 'message' => '退菜需要店长账号操作，请联系店长'];
		}

		if ($orderId <= 0 || $itemId <= 0 || $qty <= 0) {
			return ['success' => false, 'message' => '参数错误'];
		}

		$tx = $db->beginTransaction();
		try {
			$order = $db->createCommand('SELECT * FROM tbl_orders WHERE Id = :i AND shop_code = :c FOR UPDATE',
				[':i' => $orderId, ':c' => $ctx['shopCode']])->queryOne();
			if (!$order) throw new \Exception('订单不存在');
			if (trim((string)$order['Status']) !== '进行中') {
				throw new \Exception('订单已结束（' . $order['Status'] . '），不能退菜');
			}
			$item = $db->createCommand('SELECT * FROM tbl_order_items WHERE id = :i AND order_id = :o AND shop_code = :c FOR UPDATE',
				[':i' => $itemId, ':o' => $orderId, ':c' => $ctx['shopCode']])->queryOne();
			if (!$item) throw new \Exception('菜品行不存在或已删除');

			$effQty = (int)$item['qty'] - (int)$item['return_qty'];          // 行有效数量
			$returnable = $effQty - (int)$item['served_qty'];                 // 已上桌不可退
			if ($returnable <= 0) {
				throw new \Exception('「' . $item['product_name'] . '」已上桌，不可退菜');
			}
			if ($qty > $returnable) {
				throw new \Exception('「' . $item['product_name'] . '」最多可退 ' . $returnable . ' 份');
			}

			// 退菜标记 + 重算订单金额
			$db->createCommand()->update('tbl_order_items',
				['return_qty' => (int)$item['return_qty'] + $qty], ['id' => $itemId])->execute();
			$newAmount = round((float)$db->createCommand(
				'SELECT COALESCE(SUM(price * (qty - return_qty)), 0) FROM tbl_order_items WHERE order_id = :o AND shop_code = :c',
				[':o' => $orderId, ':c' => $ctx['shopCode']])->queryScalar(), 2);
			$db->createCommand()->update('tbl_orders', ['Amount' => $newAmount], ['Id' => $orderId])->execute();

			// 库存回补（启用库存管控的菜品）
			$this->stockReturnBackCore($db, $ctx['shopCode'],
				[['product_id' => (int)$item['product_id'], 'qty' => $qty, 'price' => (float)$item['price']]],
				'TH-' . (string)$order['OrderNo'], $op->name);

			$tx->commit();

			$this->writeOpLog($ctx['opNo'], '退菜',
				(string)$order['OrderNo'] . ' · ' . $item['product_name'],
				"退 {$qty} 份，原因：{$reason}，订单金额 → ¥" . number_format($newAmount, 2),
				'danger', $ctx['device'], $op->name);

			return ['success' => true, 'message' => "已退「{$item['product_name']}」× {$qty}", 'data' => [
				'orderAmount' => $newAmount,
			]];
		} catch (\Exception $e) {
			if ($tx->isActive) $tx->rollBack();
			return ['success' => false, 'message' => $e->getMessage()];
		}
	}

	/** 桌台结账 / 收款（一次性收清剩余） 路由：index.php?r=tblgoods/table-checkout */
	public function actionTableCheckout()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->recordPaymentCore($this->posTableCtx($data), $data);
		return ['success' => $r['ok'], 'message' => $r['message'], 'data' => $r['data'] ?? []];
	}

	/** AA 分账 / 分笔收款（可多次调用，收齐自动结账） 路由：index.php?r=tblgoods/pos-order-pay */
	public function actionPosOrderPay()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->recordPaymentCore($this->posTableCtx($data), $data);
		return ['success' => $r['ok'], 'message' => $r['message'], 'data' => $r['data'] ?? []];
	}

	/** 订单收款进度与分笔明细 路由：index.php?r=tblgoods/pos-order-pay-info */
	public function actionPosOrderPayInfo()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->withOrderKey($this->orderPayInfoCore($this->posTableCtx($data), $data), (int)($data['orderId'] ?? 0));
		return ['success' => $r['ok'], 'message' => $r['message'], 'data' => $r['data'] ?? []];
	}

	/** 会员查询（收银端结账页） 路由：index.php?r=tblgoods/pos-member-lookup */
	public function actionPosMemberLookup()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$r = $this->memberLookupCore($this->posTableCtx($data), $data);
		return ['success' => $r['ok'], 'message' => $r['message'], 'data' => $r['data'] ?? []];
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

	/** 储值档位：本店启用的「储值赠送」活动（按充值门槛升序） 路由：index.php?r=tblgoods/member-recharge-plans */
	public function actionMemberRechargePlans()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$shopCode = $this->currentShopCode();
		$today = date('Y-m-d');
		$rows = \Yii::$app->db->createCommand(
			'SELECT id, name, rule_json FROM tbl_promotions
			  WHERE shop_code = :c AND ptype = :t AND enabled = 1
			    AND (date_start IS NULL OR date_start <= :d)
			    AND (date_end IS NULL OR date_end >= :d)
			  ORDER BY id ASC',
			[':c' => $shopCode, ':t' => '储值赠送', ':d' => $today])->queryAll();
		$plans = [];
		foreach ($rows as $r) {
			$rule = json_decode((string)$r['rule_json'], true);
			$rule = is_array($rule) ? $rule : [];
			$recharge = round((float)($rule['recharge'] ?? 0), 2);
			$gift = round((float)($rule['giftAmount'] ?? 0), 2);
			if ($recharge <= 0) continue;
			$plans[] = [
				'promoId'    => (int)$r['id'],
				'name'       => (string)$r['name'],
				'recharge'   => $recharge,
				'giftAmount' => $gift,
			];
		}
		usort($plans, function ($a, $b) { return $a['recharge'] - $b['recharge']; });
		return ['success' => true, 'message' => '', 'data' => ['plans' => $plans]];
	}

	/**
	 * 会员储值充值 路由：index.php?r=tblgoods/member-recharge
	 * 入参：memberId、amount(实收金额)、promoId(可选,指定档位)、payMethod(现金/扫码支付/银行卡)、operatorNo
	 * 规则：不指定档位时自动匹配「门槛 ≤ 实收且赠送最多」的启用储值活动；不够门槛则无赠送。
	 */
	public function actionMemberRecharge()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();
		$memberId = (int)($data['memberId'] ?? 0);
		$amount = round((float)($data['amount'] ?? 0), 2);
		$payMethod = trim((string)($data['payMethod'] ?? '现金'));
		if (!in_array($payMethod, ['现金', '扫码支付', '银行卡'], true)) $payMethod = '现金';
		$operatorNo = trim((string)($data['operatorNo'] ?? ''));
		if ($memberId <= 0) return ['success' => false, 'message' => '缺少会员'];
		if ($amount <= 0) return ['success' => false, 'message' => '充值金额必须大于 0'];
		if ($amount > 100000) return ['success' => false, 'message' => '单笔充值不能超过 ¥100,000'];

		$txn = $db->beginTransaction();
		try {
			$m = $db->createCommand(
				'SELECT id, card_no, name, phone, balance, gift_balance, recharge_total, gift_total, status FROM tbl_members WHERE id = :id AND shop_code = :c FOR UPDATE',
				[':id' => $memberId, ':c' => $shopCode])->queryOne();
			if (!$m) throw new \Exception('会员不存在或不属于本店');
			if ((string)$m['status'] !== '正常') throw new \Exception('该会员已退卡，不能储值');

			// 匹配赠送档位
			$gift = 0.0;
			$promoId = 0;
			$promoName = '';
			$today = date('Y-m-d');
			$rows = $db->createCommand(
				'SELECT id, name, rule_json FROM tbl_promotions
				  WHERE shop_code = :c AND ptype = :t AND enabled = 1
				    AND (date_start IS NULL OR date_start <= :d)
				    AND (date_end IS NULL OR date_end >= :d)',
				[':c' => $shopCode, ':t' => '储值赠送', ':d' => $today])->queryAll();
			$wantId = (int)($data['promoId'] ?? 0);
			foreach ($rows as $r) {
				$rule = json_decode((string)$r['rule_json'], true);
				$rule = is_array($rule) ? $rule : [];
				$gate = round((float)($rule['recharge'] ?? 0), 2);
				$g = round((float)($rule['giftAmount'] ?? 0), 2);
				if ($gate <= 0 || $amount < $gate) continue;
				if ($wantId > 0 && (int)$r['id'] !== $wantId) continue;
				if ($g >= $gift) {   // 同额取后一条（档位更高的通常在后）
					$gift = $g; $promoId = (int)$r['id']; $promoName = (string)$r['name'];
				}
			}

            $newBalance = round((float)$m['balance'] + $amount + $gift, 2);
			$db->createCommand()->update('tbl_members', [
				'balance'        => $newBalance,
				'gift_balance'   => round((float)$m['gift_balance'] + $gift, 2),   // 赠送账本（退卡只退本金）
				'recharge_total' => round((float)$m['recharge_total'] + $amount, 2), // 累计充值（不含赠送）
				'gift_total'     => round((float)$m['gift_total'] + $gift, 2),       // 累计赠送
				'updated_at'     => date('Y-m-d H:i:s'),
			], ['id' => $memberId])->execute();

			$remark = '收银端充值 · 实收 ¥' . number_format($amount, 2);
			if ($gift > 0) $remark .= ' 赠 ¥' . number_format($gift, 2) . '（' . $promoName . '）';
			$db->createCommand()->insert('tbl_member_logs', [
				'member_id'     => $memberId,
				'type'          => '储值',
				'title'         => '储值充值',
				'amount'        => $amount,
				'pay_method'    => $payMethod,
				'points_change' => 0,
				'status'        => '已完成',
				'remark'        => $remark,
				'created_at'    => date('Y-m-d H:i:s'),
			])->execute();

			// 充值送联动升级：累计充值门槛（赠送金额计入）在事务内判断并升级，防止并发双升
			list($upgraded, $upFrom, $upTo) = $this->rechargeUpgradeCheck($shopCode, $memberId);

			$txn->commit();

			// 充值送联动升级（事务外补记操作日志；升级本身已在事务内完成——
			// 注意升级判断在 commit 前用事务内最新余额计算，这里只做日志）
			if ($upgraded) {
				$this->writeOpLog($operatorNo, '会员自动升级', $m['card_no'] . ' ' . $m['name'],
					$upFrom . ' → ' . $upTo . '（累计充值满门槛，赠送金额计入）');
			}
			// 储值短信通知（模拟通道；notifySms 默认开）
			$smsSent = false;
			if (!isset($data['notifySms']) || !empty($data['notifySms'])) {
				$smsSent = $this->sendSmsCore($shopCode, (string)$m['phone'], '储值',
					'【立收富】' . $m['name'] . '，储值成功：实收' . number_format($amount, 2) . '元' .
					($gift > 0 ? '，赠送' . number_format($gift, 2) . '元' : '') .
					'，余额' . number_format($newBalance, 2) . '元。立收富收银');
			}
			$this->writeOpLog($operatorNo, '会员储值', $m['card_no'] . ' ' . $m['name'],
				'实收 ¥' . number_format($amount, 2) . ($gift > 0 ? '，赠送 ¥' . number_format($gift, 2) . '（' . $promoName . '）' : '，无赠送') . '，付款方式 ' . $payMethod .
				($upgraded ? '；' . $upFrom . ' → ' . $upTo : '') . ($smsSent ? '；已发短信' : ''));
			return ['success' => true, 'message' => '', 'data' => [
				'memberId'    => $memberId,
				'name'        => (string)$m['name'],
				'amount'      => $amount,
				'gift'        => $gift,
				'promoId'     => $promoId,
				'promoName'   => $promoName,
				'balance'     => $newBalance,
				'payMethod'   => $payMethod,
				'upgraded'    => $upgraded,
				'upgradeFrom' => $upFrom,
				'upgradeTo'   => $upTo,
				'smsSent'     => $smsSent,
			]];
		} catch (\Exception $e) {
			if ($txn->isActive) $txn->rollBack();
			return ['success' => false, 'message' => $e->getMessage()];
		}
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

		// 开卡自动发新人券（设计稿 20 屏「开卡可领」）
		$rule = $this->couponRules()['新人'];
		$couponId = 0;
		if ($rule['amount'] > 0) {
			$couponId = $this->issueMemberCoupon($shopCode, $mid, $rule['title'], $rule['amount'], $rule['minConsume'], '新人', $rule['validDays']);
		}
		// 生日当天开卡：再发一张生日专属券
		$bdCoupon = false;
		$bRule = $this->couponRules()['生日'];
		if ($birthday !== null && date('m-d', strtotime($birthday)) === date('m-d') && $bRule['amount'] > 0) {
			$this->issueMemberCoupon($shopCode, $mid, $bRule['title'], $bRule['amount'], $bRule['minConsume'], '生日', $bRule['validDays']);
			$bdCoupon = true;
		}
		// 开卡短信通知（模拟通道，notifySms 默认开）
		$smsSent = false;
		if (!isset($data['notifySms']) || !empty($data['notifySms'])) {
			$smsSent = $this->sendSmsCore($shopCode, $phone, '开卡',
				'【立收富】' . $name . '，欢迎成为本店会员！卡号 ' . $cardNo . '（' . $level . '会员）' .
				($couponId > 0 ? '，新人券 ¥' . (int)$rule['amount'] . ' 已到账，30 天内到店可用' : '') . '。立收富收银');
		}

		$this->writeOpLog($data['operatorNo'] ?? '', '会员开卡', $cardNo . ' ' . $name,
			$level . '会员 · ' . $phone . ($recommender !== '' ? ' · 推荐人 ' . $recommender : '') .
			($couponId > 0 ? ' · 自动发' . $rule['title'] . '¥' . (int)$rule['amount'] : '') .
			($bdCoupon ? ' + 生日券' : '') . ($smsSent ? ' · 已发短信' : ''));
		return ['success' => true, 'message' => '开卡成功', 'data' => [
			'id' => $mid, 'cardNo' => $cardNo, 'name' => $name, 'phone' => $phone,
			'level' => $level, 'gender' => $gender, 'birthday' => (string)$birthday,
			'balance' => 0, 'giftBalance' => 0, 'points' => 0,
			'couponId' => $couponId,
			'couponTitle' => $couponId > 0 ? $rule['title'] : '',
			'couponAmount' => $couponId > 0 ? $rule['amount'] : 0,
			'couponValidDays' => $couponId > 0 ? $rule['validDays'] : 0,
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
		// 顺带给开卡预览一条最优惠的储值档位（同 member-recharge-plans 的取法）
		$top = \Yii::$app->db->createCommand(
			"SELECT rule_json FROM tbl_promotions
			  WHERE shop_code = :c AND ptype = '储值赠送' AND enabled = 1
			    AND (date_start IS NULL OR date_start <= :d) AND (date_end IS NULL OR date_end >= :d)
			  ORDER BY id ASC LIMIT 12",
			[':c' => $shopCode, ':d' => date('Y-m-d')])->queryAll();
		$best = null;
		foreach ($top as $p) {
			$rule = json_decode((string)$p['rule_json'], true);
			$rule = is_array($rule) ? $rule : [];
			$rc = round((float)($rule['recharge'] ?? 0), 2);
			$gf = round((float)($rule['giftAmount'] ?? 0), 2);
			if ($rc > 0 && ($best === null || $gf > $best['giftAmount'])) {
				$best = ['recharge' => $rc, 'giftAmount' => $gf];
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
		$rows = \Yii::$app->db->createCommand(
			'SELECT id, name, category, price, orig_price, stock_qty, sales, soldout, use_stock, alert_qty, tax_rate, tax_type, member_price, member_discount, promo_discount, image
			   FROM tbl_products WHERE shop_code = :c ORDER BY category ASC, id ASC',
			[':c' => $this->currentShopCode()])->queryAll();
		$list = [];
		foreach ($rows as $r) {
			$stock = (float)$r['stock_qty'];
			$useStock = (int)$r['use_stock'] === 1;
			$alertQty = (float)$r['alert_qty'];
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
			];
		}
		return ['success' => true, 'data' => $list];
	}

	/**
	 * 老板端经营总览（设计稿 02-经营总览）
	 * 路由：index.php?r=tblgoods/boss-dashboard
	 * 返回：今日营收卡（较昨日增幅）+ 订单数/客单价/退款单 + 近7天营业额 + 今日支付构成
	 * 口径与 reportsummary 一致：营业日起 08:00，实收 = amount - change_amount + balance_used，不含已退单
	 */
	public function actionBossDashboard()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$shop = $this->currentShopCode();
		$now = time();
		$sToday = strtotime(date('Y-m-d 08:00:00'));
		$eToday = $now;

		// —— 今日核心指标（复用 reportStats：订单数/实收/客单价）——
		$today = $this->reportStats($sToday, $eToday);

		// —— 昨日全天（08:00–23:59）用于环比 ——
		$yest = $this->reportStats($sToday - 86400, $sToday - 1);
		$growth = null;
		if ($yest['revenue'] > 0.005) {
			$growth = round(($today['revenue'] - $yest['revenue']) / $yest['revenue'] * 100, 1);
		}

		// —— 退款单：今日成功收款、订单状态为已退单的去重单数 ——
		$refunds = (int)\Yii::$app->db->createCommand(
			"SELECT COUNT(DISTINCT p.order_id)
			 FROM tbl_order_payment p JOIN tbl_orders o ON o.Id = p.order_id
			 WHERE p.status='success' AND p.shop_code=:shop AND o.Status='已退单'
			   AND p.paid_at BETWEEN :s AND :e",
			[':shop' => $shop, ':s' => date('Y-m-d H:i:s', $sToday), ':e' => date('Y-m-d H:i:s', $eToday)]
		)->queryScalar();

		// —— 近 7 天营业额（自然日聚合，今天到当前时刻）——
		$wStart = strtotime(date('Y-m-d 00:00:00', strtotime('-6 days')));
		$wRows = \Yii::$app->db->createCommand(
			"SELECT DATE_FORMAT(p.paid_at, '%Y-%m-%d') d, ROUND(SUM(p.amount - p.change_amount + p.balance_used), 2) amt
			 FROM tbl_order_payment p JOIN tbl_orders o ON o.Id = p.order_id
			 WHERE p.status='success' AND p.shop_code=:shop AND o.Status<>'已退单'
			   AND p.paid_at >= :s AND p.paid_at < :e
			 GROUP BY d",
			[':shop' => $shop, ':s' => date('Y-m-d H:i:s', $wStart), ':e' => date('Y-m-d H:i:s', strtotime(date('Y-m-d 00:00:00')) + 86400)]
		)->queryAll();
		$wMap = [];
		foreach ($wRows as $r) $wMap[$r['d']] = (float)$r['amt'];
		$weekNames = ['周日', '周一', '周二', '周三', '周四', '周五', '周六']; // date('w') 0=周日
		$week = [];
		for ($i = 6; $i >= 0; $i--) {
			$t = strtotime(date('Y-m-d 00:00:00')) - $i * 86400;
			$key = date('Y-m-d', $t);
			$week[] = [
				'Date'   => date('m-d', $t),
				'Label'  => $i === 0 ? '今天' : ($weekNames[date('w', $t)] ?? ''),
				'Amount' => $wMap[$key] ?? 0.0,
			];
		}

		// —— 今日支付构成（实收流水，口径同 reportsummary）——
		$payRows = \Yii::$app->db->createCommand(
			"SELECT p.method m, ROUND(SUM(p.amount - p.change_amount + p.balance_used), 2) amt
			 FROM tbl_order_payment p
			 WHERE p.status='success' AND p.shop_code=:shop AND p.paid_at BETWEEN :s AND :e
			 GROUP BY m",
			[':shop' => $shop, ':s' => date('Y-m-d H:i:s', $sToday), ':e' => date('Y-m-d H:i:s', $eToday)]
		)->queryAll();
		$payments = ['scan' => 0.0, 'cash' => 0.0, 'card' => 0.0, 'member' => 0.0, 'group' => 0.0];
		foreach ($payRows as $r) {
			switch (trim((string)$r['m'])) {
				case '现金': $payments['cash'] += (float)$r['amt']; break;
				case '银行卡': $payments['card'] += (float)$r['amt']; break;
				case '会员余额': $payments['member'] += (float)$r['amt']; break;
				case '团购券核销': $payments['group'] += (float)$r['amt']; break;
				default: $payments['scan'] += (float)$r['amt'];
			}
		}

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
			'Payments' => $payments,
		]];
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

		// —— 核心指标（实收流水口径）——
		$rev = (float)$db->createCommand(
			"SELECT COALESCE(SUM(p.amount - p.change_amount + p.balance_used),0) FROM tbl_order_payment p
			 WHERE p.status='success' AND p.shop_code=:c AND p.paid_at BETWEEN :s AND :e",
			[':c' => $shop, ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e)])->queryScalar();
		$recv = (float)$db->createCommand(
			"SELECT COALESCE(SUM(p.amount + p.balance_used),0) FROM tbl_order_payment p
			 WHERE p.status='success' AND p.shop_code=:c AND p.paid_at BETWEEN :s AND :e",
			[':c' => $shop, ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e)])->queryScalar();

		// 订单数 / 菜品数（已结账 + 进行中，排除已退单）
		$agg = $db->createCommand(
			"SELECT COUNT(*) n, COALESCE(SUM(o.QtyCount),0) qty
			 FROM tbl_orders o WHERE o.shop_code=:c AND o.Status<>'已退单'
			   AND o.Time BETWEEN :s AND :e",
			[':c' => $shop, ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e)])->queryOne();
		$orders = (int)($agg['n'] ?? 0);
		$qty = (float)($agg['qty'] ?? 0);

		// —— 较上期增幅（等长前置区间）——
		$prevRev = (float)$db->createCommand(
			"SELECT COALESCE(SUM(p.amount - p.change_amount + p.balance_used),0) FROM tbl_order_payment p
			 WHERE p.status='success' AND p.shop_code=:c AND p.paid_at BETWEEN :s AND :e",
			[':c' => $shop, ':s' => date('Y-m-d H:i:s', $s - ($e - $s)), ':e' => date('Y-m-d H:i:s', $s)])->queryScalar();
		$growth = null;
		if ($range === 'today') {
			$prevRev = (float)$db->createCommand(
				"SELECT COALESCE(SUM(p.amount - p.change_amount + p.balance_used),0) FROM tbl_order_payment p
				 WHERE p.status='success' AND p.shop_code=:c AND p.paid_at BETWEEN :s AND :e",
				[':c' => $shop, ':s' => date('Y-m-d H:i:s', $s - 86400), ':e' => date('Y-m-d H:i:s', $s - 86400 + ($e - $s))])->queryScalar();
		}
		if ($prevRev > 0.005) $growth = round(($rev - $prevRev) / $prevRev * 100, 1);

		// —— 支付构成 ——
		$payments = ['scan' => 0.0, 'cash' => 0.0, 'card' => 0.0, 'member' => 0.0, 'group' => 0.0];
		foreach ($db->createCommand(
			"SELECT p.method m, ROUND(SUM(p.amount - p.change_amount + p.balance_used), 2) amt
			 FROM tbl_order_payment p
			 WHERE p.status='success' AND p.shop_code=:c AND p.paid_at BETWEEN :s AND :e GROUP BY m",
			[':c' => $shop, ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e)])->queryAll() as $r) {
			switch (trim((string)$r['m'])) {
				case '现金': $payments['cash'] += (float)$r['amt']; break;
				case '银行卡': $payments['card'] += (float)$r['amt']; break;
				case '会员余额': $payments['member'] += (float)$r['amt']; break;
				case '团购券核销': $payments['group'] += (float)$r['amt']; break;
				default: $payments['scan'] += (float)$r['amt'];
			}
		}

		// —— 分布图：today 按小时（08–22），其余按日 ——
		$dist = [];
		if ($range === 'today') {
			$map = [];
			foreach ($db->createCommand(
				"SELECT DATE_FORMAT(p.paid_at, '%H') h, ROUND(SUM(p.amount - p.change_amount + p.balance_used),2) amt
				 FROM tbl_order_payment p
				 WHERE p.status='success' AND p.shop_code=:c AND p.paid_at BETWEEN :s AND :e GROUP BY h",
				[':c' => $shop, ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e)])->queryAll() as $r) {
				$map[(int)$r['h']] = (float)$r['amt'];
			}
			for ($h = 8; $h <= 22; $h++) {
				$dist[] = ['Label' => $h . '时', 'Amount' => $map[$h] ?? 0.0];
			}
			$distLabel = '时段分布';
		} else {
			$map = [];
			foreach ($db->createCommand(
				"SELECT DATE_FORMAT(p.paid_at, '%Y-%m-%d') d, ROUND(SUM(p.amount - p.change_amount + p.balance_used),2) amt
				 FROM tbl_order_payment p
				 WHERE p.status='success' AND p.shop_code=:c AND p.paid_at BETWEEN :s AND :e GROUP BY d",
				[':c' => $shop, ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e)])->queryAll() as $r) {
				$map[$r['d']] = (float)$r['amt'];
			}
			for ($t = strtotime(date('Y-m-d 00:00:00', $s)); $t <= $today0; $t += 86400) {
				$key = date('Y-m-d', $t);
				$dist[] = ['Label' => date('m-d', $t), 'Amount' => $map[$key] ?? 0.0];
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
			'Payments' => $payments,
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
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$tab = (string)($data['tab'] ?? 'all');
		$page = max(1, (int)($data['page'] ?? 1));
		$pageSize = (int)($data['pageSize'] ?? 20);
		if ($pageSize < 1 || $pageSize > 50) $pageSize = 20;

		// 来源：POS 点餐（Cashier 非空）= 堂食；无收银员 = 扫码点餐；外卖暂无渠道
		$tabWhere = [
			'all'    => '1=1',
			'dine'   => "o.Cashier <> ''",
			'scan'   => "o.Cashier = ''",
			'takeout'=> '1=0',
		];
		$tw = $tabWhere[$tab] ?? '1=1';

		$base = "FROM tbl_orders o WHERE o.shop_code = :c AND $tw";
		$params = [':c' => $shop];

		$counts = [];
		foreach ($tabWhere as $k => $w2) {
			$counts[$k] = $k === 'takeout' ? 0 : (int)$db->createCommand(
				"SELECT COUNT(*) FROM tbl_orders o WHERE o.shop_code = :c AND $w2", [':c' => $shop])->queryScalar();
		}

		$total = (int)$db->createCommand("SELECT COUNT(*) $base", $params)->queryScalar();
		$sum = (float)$db->createCommand("SELECT COALESCE(SUM(o.Amount),0) $base AND o.Status <> '已退单'", $params)->queryScalar();

		$rows = $db->createCommand(
			"SELECT o.* $base ORDER BY o.Id DESC LIMIT " . (($page - 1) * $pageSize) . ', ' . $pageSize,
			$params)->queryAll();
		$list = [];
		foreach ($rows as $r) {
			// 菜品摘要：前两个菜名 × 数量
			$dishes = json_decode((string)$r['Dishes'], true) ?: [];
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
				'amount'    => round((float)$r['Amount'], 2),
				'refundAmount' => round((float)$r['RefundAmount'], 2),
			];
		}
		return $this->bossOk([
			'list' => $list, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize,
			'pages' => (int)ceil($total / max(1, $pageSize)),
			'counts' => $counts,
			'sum' => round($sum, 2),
			'summaryText' => date('Y-m-d') . ' 全部订单',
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

		$dishes = json_decode((string)$row['Dishes'], true) ?: [];
		$payments = [];
		foreach ($db->createCommand(
			"SELECT method, amount, balance_used, change_amount, payer_name, paid_at
			   FROM tbl_order_payment WHERE order_id = :i AND status = 'success' ORDER BY id ASC",
			[':i' => $id])->queryAll() as $p) {
			$payments[] = [
				'method' => (string)$p['method'],
				'amount' => round((float)$p['amount'], 2),
				'balanceUsed' => round((float)$p['balance_used'], 2),
				'changeAmount' => round((float)$p['change_amount'], 2),
				'paidAt' => (string)$p['paid_at'],
			];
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

		// 营业额（应收口径：订单金额，排除已退单）
		$revenue = (float)$db->createCommand(
			"SELECT COALESCE(SUM(o.Amount),0) FROM tbl_orders o
			 WHERE o.shop_code=:c AND o.Status<>'已退单' AND o.Time BETWEEN :s AND :e",
			[':c' => $shop, ':s' => $s, ':e' => $e])->queryScalar();
		// 实收合计（收款流水）
		$received = (float)$db->createCommand(
			"SELECT COALESCE(SUM(p.amount - p.change_amount + p.balance_used),0) FROM tbl_order_payment p
			 WHERE p.status='success' AND p.shop_code=:c AND p.paid_at BETWEEN :s AND :e",
			[':c' => $shop, ':s' => $s, ':e' => $e])->queryScalar();
		// 退款
		$refund = (float)$db->createCommand(
			"SELECT COALESCE(SUM(p.amount - p.change_amount + p.balance_used),0) FROM tbl_order_payment p
			 JOIN tbl_orders o ON o.Id = p.order_id
			 WHERE p.status='success' AND p.shop_code=:c AND o.Status='已退单' AND p.paid_at BETWEEN :s AND :e",
			[':c' => $shop, ':s' => $s, ':e' => $e])->queryScalar();
		// 优惠让利（活动+会员折扣+优惠券）
		$discount = (float)$db->createCommand(
			"SELECT COALESCE(SUM(PromoAmount + MemberDiscount + CouponDiscount),0) FROM tbl_orders
			 WHERE shop_code=:c AND Status<>'已退单' AND Time BETWEEN :s AND :e",
			[':c' => $shop, ':s' => $s, ':e' => $e])->queryScalar();

		// 支付渠道分账
		$channels = [];
		foreach ($db->createCommand(
			"SELECT p.method m, COUNT(*) n, ROUND(SUM(p.amount - p.change_amount + p.balance_used),2) amt
			 FROM tbl_order_payment p
			 WHERE p.status='success' AND p.shop_code=:c AND p.paid_at BETWEEN :s AND :e GROUP BY m ORDER BY amt DESC",
			[':c' => $shop, ':s' => $s, ':e' => $e])->queryAll() as $r) {
			$channels[] = ['method' => (string)$r['m'], 'count' => (int)$r['n'], 'amount' => (float)$r['amt']];
		}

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

		// 菜品销售（当日，从订单 Dishes JSON 聚合）
		$dishMap = [];
		foreach ($db->createCommand(
			"SELECT Dishes FROM tbl_orders WHERE shop_code=:c AND Status<>'已退单' AND Time BETWEEN :s AND :e",
			[':c' => $shop, ':s' => $s, ':e' => $e])->queryAll() as $row) {
			foreach (json_decode((string)$row['Dishes'], true) ?: [] as $d) {
				$key = (string)($d['name'] ?? '');
				if ($key === '') continue;
				if (!isset($dishMap[$key])) $dishMap[$key] = ['name' => $key, 'qty' => 0.0, 'amount' => 0.0];
				$dishMap[$key]['qty'] += (float)($d['qty'] ?? 0);
				$dishMap[$key]['amount'] += (float)($d['price'] ?? 0) * (float)($d['qty'] ?? 0);
			}
		}
		$dishes = array_values($dishMap);
		usort($dishes, function ($a, $b) { return $b['amount'] <=> $a['amount']; });
		foreach ($dishes as &$d) { $d['qty'] = round($d['qty'], 1); $d['amount'] = round($d['amount'], 2); }
		unset($d);

		return $this->bossOk([
			'Date' => $date,
			'Weekday' => ['周日','周一','周二','周三','周四','周五','周六'][(int)date('w', strtotime($date))],
			'Revenue' => round($revenue, 2),
			'Received' => round($received, 2),
			'Refund' => round($refund, 2),
			'Discount' => round($discount, 2),
			'Channels' => $channels,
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
			'SELECT id, type, title, amount, pay_method, points_change, status, remark, created_at
			 FROM tbl_member_logs WHERE member_id = :i ORDER BY id DESC LIMIT 15',
			[':i' => $id])->queryAll() as $r) {
			$logs[] = [
				'id' => (int)$r['id'],
				'type' => (string)$r['type'],
				'title' => (string)$r['title'],
				'amount' => round((float)$r['amount'], 2),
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
			'balance' => round((float)$m['balance'] + (float)$m['gift_balance'], 2),
			'balanceBase' => round((float)$m['balance'], 2),
			'balanceGift' => round((float)$m['gift_balance'], 2),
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

	/* ==================== 老板端：菜品 / 分类 / 规格 / 套餐 ==================== */

	/** 汉字转拼音首字母（GBK 区间法，用于「搜索菜品名称 / 拼音首字母」） */
	private static $pyRanges = [
		[0xB0A1, 0xB0C4, 'A'], [0xB0C5, 0xB2C0, 'B'], [0xB2C1, 0xB4ED, 'C'], [0xB4EE, 0xB6E9, 'D'],
		[0xB6EA, 0xB7A1, 'E'], [0xB7A2, 0xB8C0, 'F'], [0xB8C1, 0xB9FD, 'G'], [0xB9FE, 0xBBF6, 'H'],
		[0xBBF7, 0xBFA5, 'J'], [0xBFA6, 0xC0AB, 'K'], [0xC0AC, 0xC2E7, 'L'], [0xC2E8, 0xC4C2, 'M'],
		[0xC4C3, 0xC5B5, 'N'], [0xC5B6, 0xC5BD, 'O'], [0xC5BE, 0xC6D9, 'P'], [0xC6DA, 0xC8BA, 'Q'],
		[0xC8BB, 0xC8F5, 'R'], [0xC8F6, 0xCBF9, 'S'], [0xCBFA, 0xCDD9, 'T'], [0xCDDA, 0xCEF3, 'W'],
		[0xCEF4, 0xD188, 'X'], [0xD189, 0xD4D0, 'Y'], [0xD4D1, 0xD7F9, 'Z'],
	];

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
			'soldout'     => (int)$r['soldout'],
			'sales'       => (int)$r['sales'],
			'useStock'    => (int)$r['use_stock'],
			'stockQty'    => (float)$r['stock_qty'],
			'alertQty'    => (float)$r['alert_qty'],
			'soldoutAuto' => (int)$r['soldout_auto'],
		];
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
			        unit, tag, spec, addons, soldout, sales, use_stock, stock_qty, alert_qty, soldout_auto
			   FROM tbl_products WHERE shop_code = :c ORDER BY category, id',
			[':c' => $shop])->queryAll();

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
			$list[] = $this->goodsRowOf($r);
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
			$this->writeOpLog($boss->employee_no, '删除菜品', (string)$g['name'], '', '', '老板助手', (string)$boss->name);
			return $this->bossOk([], '已删除');
		}

		if ($action === 'batch') {
			$ids = array_map('intval', (array)($body['ids'] ?? []));
			$op = (string)($body['op'] ?? '');
			if (!$ids) return $this->bossFail('请选择菜品');
			$conds = ['shop_code' => $shop];
			if ($op === 'on')  $db->createCommand()->update('tbl_products', ['soldout' => 0, 'soldout_at' => null], $conds)->execute();
			if ($op === 'off') $db->createCommand()->update('tbl_products', ['soldout' => 1, 'soldout_at' => date('Y-m-d H:i:s')], $conds)->execute();
			if ($op === 'delete') $db->createCommand()->delete('tbl_products', $conds)->execute();
			$this->writeOpLog($boss->employee_no, '批量' . ($op === 'on' ? '上架' : ($op === 'off' ? '下架' : '删除')),
				count($ids) . '个菜品', '', '', '老板助手', (string)$boss->name);
			return $this->bossOk([], '批量操作成功');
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
		$data = [
			'name'         => $name,
			'category'     => $category,
			'price'        => $price,
			'orig_price'   => $body['origPrice'] !== null && $body['origPrice'] !== '' ? round((float)$body['origPrice'], 2) : null,
			'member_price' => $body['memberPrice'] !== null && $body['memberPrice'] !== '' ? round((float)$body['memberPrice'], 2) : null,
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
			'updated_at'   => date('Y-m-d H:i:s'),
		];
		if ($id > 0) {
			$old = $db->createCommand('SELECT id, name FROM tbl_products WHERE shop_code = :c AND id = :i',
				[':c' => $shop, ':i' => $id])->queryOne();
			if (!$old) return $this->bossFail('菜品不存在');
			$db->createCommand()->update('tbl_products', $data, ['id' => $id])->execute();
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
		$this->writeOpLog($boss->employee_no, '新增菜品', $data['code'] . ' ' . $name,
			'¥' . $price, '', '老板助手', (string)$boss->name);
		return $this->bossOk(['id' => $newId, 'code' => $data['code']], '菜品已创建');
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
		$db = \Yii::$app->db;
		$shop = $this->currentShopCode();
		$body = $this->requestBody();
		$action = (string)($body['action'] ?? 'save');

		if ($action === 'order') {
			$ids = array_map('intval', (array)($body['ids'] ?? []));
			foreach ($ids as $i => $cid) {
				$db->createCommand()->update('tbl_product_categories', ['sort' => $i + 1],
					['id' => $cid, 'shop_code' => $shop])->execute();
			}
			return $this->bossOk([], '排序已保存');
		}
		if ($action === 'trash') {
			// 移入回收站（30 天内可恢复）
			$id = (int)($body['id'] ?? 0);
			$name = (string)$db->createCommand('SELECT name FROM tbl_product_categories WHERE shop_code = :c AND id = :i',
				[':c' => $shop, ':i' => $id])->queryScalar();
			$db->createCommand()->update('tbl_product_categories', ['deleted_at' => date('Y-m-d H:i:s')],
				['id' => $id, 'shop_code' => $shop])->execute();
			$this->writeOpLog($boss->employee_no, '删除分类', (string)$name, '', '', '老板助手', (string)$boss->name);
			return $this->bossOk([], '已移入回收站');
		}
		if ($action === 'restore') {
			$id = (int)($body['id'] ?? 0);
			$db->createCommand()->update('tbl_product_categories', ['deleted_at' => null],
				['id' => $id, 'shop_code' => $shop])->execute();
			return $this->bossOk([], '已恢复');
		}
		if ($action === 'purge') {
			$id = (int)($body['id'] ?? 0);
			$db->createCommand()->delete('tbl_product_categories', ['id' => $id, 'shop_code' => $shop])->execute();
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
			$db->createCommand()->update('tbl_product_categories', ['name' => $name, 'sort' => (int)($body['sort'] ?? 0)],
				['id' => $id, 'shop_code' => $shop])->execute();
			$oldName = (string)$oldName;
			if ($oldName !== $name) {
				// 分类改名后同步商品上的分类文本
				$db->createCommand('UPDATE tbl_products SET category = :n WHERE shop_code = :c AND category = :o',
					[':n' => $name, ':c' => $shop, ':o' => $oldName])->execute();
			}
			return $this->bossOk(['id' => $id], '分类已保存');
		}
		$maxSort = (int)$db->createCommand('SELECT IFNULL(MAX(sort), 0) FROM tbl_product_categories WHERE shop_code = :c AND deleted_at IS NULL',
			[':c' => $shop])->queryScalar();
		$db->createCommand()->insert('tbl_product_categories', [
			'shop_code' => $shop, 'name' => $name, 'sort' => $maxSort + 1,
			'status' => (int)($body['status'] ?? 1), 'created_at' => date('Y-m-d H:i:s'),
		])->execute();
		return $this->bossOk(['id' => (int)$db->getLastInsertID()], '分类已创建');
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
		$db = \Yii::$app->db;
		$body = $this->requestBody();
		$id = (int)($body['id'] ?? 0);
		$on = (int)!empty($body['on']);
		$db->createCommand()->update('tbl_product_categories', ['status' => $on],
			['id' => $id, 'shop_code' => $this->currentShopCode()])->execute();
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
			'SELECT id, name, type, required, sort FROM tbl_goods_spec_group
			  WHERE shop_code = :c AND status = 1 ORDER BY sort, id',
			[':c' => $shop])->queryAll();
		$list = [];
		foreach ($groups as $g) {
			$items = $db->createCommand(
				'SELECT id, name, price_diff FROM tbl_goods_spec_item WHERE group_id = :g AND status = 1 ORDER BY sort, id',
				[':g' => (int)$g['id']])->queryAll();
			$relate = (int)$db->createCommand(
				'SELECT COUNT(*) FROM tbl_products WHERE shop_code = :c AND spec LIKE :kw AND soldout = 0',
				[':c' => $shop, ':kw' => '%' . $g['name'] . '%'])->queryScalar();
			$itemsOut = [];
			foreach ($items as $it) {
				$itemsOut[] = ['id' => (int)$it['id'], 'name' => (string)$it['name'], 'priceDiff' => (float)$it['price_diff']];
			}
			$list[] = [
				'id'       => (int)$g['id'],
				'name'     => (string)$g['name'],
				'required' => (int)$g['required'],
				'multi'    => (int)$g['type'] === 2,
				'relate'   => $relate,
				'items'    => $itemsOut,
			];
		}
		return $this->bossOk(['list' => $list]);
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
		$db = \Yii::$app->db;
		$shop = $this->currentShopCode();
		$body = $this->requestBody();
		$action = (string)($body['action'] ?? 'save');

		if ($action === 'delete') {
			$id = (int)($body['id'] ?? 0);
			$db->createCommand()->update('tbl_goods_spec_group', ['status' => 0],
				['id' => $id, 'shop_code' => $shop])->execute();
			return $this->bossOk([], '规格组已删除');
		}

		$id = (int)($body['id'] ?? 0);
		$name = trim((string)($body['name'] ?? ''));
		$required = (int)!empty($body['required']);
		$multi = (int)!empty($body['multi']);
		if ($name === '') return $this->bossFail('请填写规格组名称');
		$itemsIn = (array)($body['items'] ?? []);
		if ($id === 0 && !$itemsIn) return $this->bossFail('请至少添加一个规格项');

		$now = date('Y-m-d H:i:s');
		if ($id > 0) {
			$db->createCommand()->update('tbl_goods_spec_group',
				['name' => $name, 'required' => $required, 'type' => $multi ? 2 : 1, 'updated_at' => $now],
				['id' => $id, 'shop_code' => $shop])->execute();
		} else {
			$maxSort = (int)$db->createCommand('SELECT IFNULL(MAX(sort), 0) FROM tbl_goods_spec_group WHERE shop_code = :c',
				[':c' => $shop])->queryScalar();
			$db->createCommand()->insert('tbl_goods_spec_group', [
				'store_id' => 0, 'shop_code' => $shop, 'name' => $name,
				'type' => $multi ? 2 : 1, 'required' => $required,
				'sort' => $maxSort + 1, 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
			])->execute();
			$id = (int)$db->getLastInsertID();
		}
		// 重建规格项
		$db->createCommand()->delete('tbl_goods_spec_item', ['group_id' => $id])->execute();
		$sort = 0;
		foreach ($itemsIn as $it) {
			$iname = trim((string)($it['name'] ?? ''));
			if ($iname === '') continue;
			$db->createCommand()->insert('tbl_goods_spec_item', [
				'group_id' => $id, 'name' => $iname,
				'price_diff' => round((float)($it['priceDiff'] ?? 0), 2),
				'sort' => $sort++, 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
			])->execute();
		}
		return $this->bossOk(['id' => $id], '规格组已保存');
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
			'SELECT id, name, multi, required, sort FROM tbl_addon_group
			  WHERE shop_code = :c AND status = 1 ORDER BY sort, id',
			[':c' => $shop])->queryAll();
		$list = [];
		foreach ($groups as $g) {
			$items = $db->createCommand(
				'SELECT id, name, price FROM tbl_addon_item WHERE group_id = :g AND status = 1 ORDER BY sort, id',
				[':g' => (int)$g['id']])->queryAll();
			$relate = (int)$db->createCommand(
				'SELECT COUNT(*) FROM tbl_products WHERE shop_code = :c AND soldout = 0
				   AND (addons = :a OR addons LIKE :l OR addons LIKE :r OR addons LIKE :b)',
				[':c' => $shop, ':a' => $g['name'], ':l' => $g['name'] . ',%', ':r' => '%,' . $g['name'], ':b' => '%,' . $g['name'] . ',%'])->queryScalar();
			$itemsOut = [];
			foreach ($items as $it) {
				$itemsOut[] = ['id' => (int)$it['id'], 'name' => (string)$it['name'], 'price' => (float)$it['price']];
			}
			$list[] = [
				'id'       => (int)$g['id'],
				'name'     => (string)$g['name'],
				'required' => (int)$g['required'],
				'multi'    => (int)$g['multi'] === 1,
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
		if ($name === '') return $this->bossFail('请填写加料组名称');
		$itemsIn = (array)($body['items'] ?? []);
		if ($id === 0 && !$itemsIn) return $this->bossFail('请至少添加一个加料项');

		$now = date('Y-m-d H:i:s');
		if ($id > 0) {
			$db->createCommand()->update('tbl_addon_group',
				['name' => $name, 'multi' => $multi, 'required' => $required, 'updated_at' => $now],
				['id' => $id, 'shop_code' => $shop])->execute();
		} else {
			$maxSort = (int)$db->createCommand('SELECT IFNULL(MAX(sort), 0) FROM tbl_addon_group WHERE shop_code = :c',
				[':c' => $shop])->queryScalar();
			$db->createCommand()->insert('tbl_addon_group', [
				'shop_code' => $shop, 'name' => $name, 'multi' => $multi, 'required' => $required,
				'sort' => $maxSort + 1, 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
			])->execute();
			$id = (int)$db->getLastInsertID();
		}
		$db->createCommand()->delete('tbl_addon_item', ['group_id' => $id])->execute();
		$sort = 0;
		foreach ($itemsIn as $it) {
			$iname = trim((string)($it['name'] ?? ''));
			if ($iname === '') continue;
			$db->createCommand()->insert('tbl_addon_item', [
				'group_id' => $id, 'name' => $iname,
				'price' => round((float)($it['price'] ?? 0), 2),
				'sort' => $sort++, 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
			])->execute();
		}
		$this->writeOpLog($boss->employee_no, '保存加料组', $name, count($itemsIn) . ' 个加料项', '', '老板助手', (string)$boss->name);
		return $this->bossOk(['id' => $id], '加料组已保存');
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

		$c = $db->createCommand('SELECT * FROM tbl_combos WHERE shop_code = :c AND id = :i',
			[':c' => $shop, ':i' => $id])->queryOne();
		if (!$c) return $this->bossFail('套餐不存在');

		$groups = [];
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
		$pool = [];
		foreach ($db->createCommand(
			'SELECT id, name, price, category FROM tbl_products WHERE shop_code = :c AND soldout = 0 ORDER BY category, id',
			[':c' => $shop])->queryAll() as $p) {
			$pool[] = ['id' => (int)$p['id'], 'name' => (string)$p['name'], 'price' => (float)$p['price'], 'category' => (string)$p['category']];
		}
		return $this->bossOk([
			'id' => $id, 'name' => (string)$c['name'], 'price' => (float)$c['price'],
			'timeType' => (string)$c['time_type'], 'timeDesc' => (string)$c['time_desc'],
			'status' => (string)$c['status'] === '在用' ? 1 : 0,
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
		$db = \Yii::$app->db;
		$shop = $this->currentShopCode();
		$body = $this->requestBody();
		$id = (int)($body['id'] ?? 0);

		$c = $db->createCommand('SELECT id FROM tbl_combos WHERE shop_code = :c AND id = :i',
			[':c' => $shop, ':i' => $id])->queryOne();
		if (!$c) return $this->bossFail('套餐不存在');

		if ((string)($body['action'] ?? '') === 'toggle') {
			$on = (int)!empty($body['on']);
			$db->createCommand()->update('tbl_combos', ['status' => $on ? '在用' : '停用', 'updated_at' => date('Y-m-d H:i:s')],
				['id' => $id])->execute();
			return $this->bossOk([], $on ? '套餐已上架' : '套餐已下架');
		}

		$name = trim((string)($body['name'] ?? ''));
		$price = round((float)($body['price'] ?? 0), 2);
		if ($name === '' || $price <= 0) return $this->bossFail('请填写套餐名称与售价');
		$timeType = trim((string)($body['timeType'] ?? '全天')) ?: '全天';
		$timeDesc = trim((string)($body['timeDesc'] ?? ''));

		$txn = $db->beginTransaction();
		try {
			$db->createCommand()->update('tbl_combos', [
				'name' => $name, 'price' => $price,
				'time_type' => $timeType, 'time_desc' => $timeDesc,
				'updated_at' => date('Y-m-d H:i:s'),
			], ['id' => $id])->execute();

			$groupsIn = (array)($body['groups'] ?? []);
			if ($groupsIn) {
				$oldGroupIds = [];
				foreach ($db->createCommand('SELECT id FROM tbl_combo_groups WHERE combo_id = :i', [':i' => $id])->queryAll() as $g) {
					$oldGroupIds[] = (int)$g['id'];
				}
				$db->createCommand()->delete('tbl_combo_items', ['group_id' => $oldGroupIds])->execute();
				$db->createCommand()->delete('tbl_combo_groups', ['combo_id' => $id])->execute();
				$sort = 0;
				foreach ($groupsIn as $gIn) {
					$gName = trim((string)($gIn['name'] ?? ''));
					if ($gName === '') continue;
					$db->createCommand()->insert('tbl_combo_groups', [
						'combo_id' => $id, 'name' => $gName,
						'pick_count' => max(1, (int)($gIn['pickCount'] ?? 1)),
						'required' => (int)!empty($gIn['required']), 'sort' => $sort++,
					])->execute();
					$gid = (int)$db->getLastInsertID();
					$isort = 0;
					foreach ((array)($gIn['productIds'] ?? []) as $pid) {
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
		} catch (\Exception $e) {
			if ($txn->isActive) $txn->rollBack();
			return $this->bossFail('保存失败：' . $e->getMessage());
		}
		$this->writeOpLog($boss->employee_no, '编辑套餐', (string)$name, '¥' . $price, '', '老板助手', (string)$boss->name);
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
		if( 1 == 2 ){		
			$cashier = new \app\models\TblCashiers();
			$cashier = $cashier::findOne(1);
			if(!$cashier) return ['code'=>404,'msg'=>'不存在'];
			$cashier->employee_no = 'GX1027';
			$cashier->password_hash = password_hash('123456', PASSWORD_DEFAULT);
			if(!$cashier->save()){
				var_dump($cashier->getErrors());//打印验证错误
			}
		}
		
		//return;
        $data = json_decode(\Yii::$app->request->getRawBody(), true);

        $employeeNo = $data['employeeNo'] ?? '';
        $password = $data['password'] ?? '';

        if (!$employeeNo || !$password) {
            return ['success' => false, 'message' => '请输入工号和密码'];
        }

        $cashier = $this->findCashier($employeeNo);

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
        ];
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
     * 重置员工密码：生成6位数字初始密码，同步清零锁定与失败计数
     * POST JSON: { employeeNo }
     */
    public function actionStaffResetPwd()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $data = json_decode(\Yii::$app->request->getRawBody(), true);
        $employeeNo = $data['employeeNo'] ?? '';

        $cashier = $this->findCashier($employeeNo);
        if (!$cashier) {
            return ['success' => false, 'message' => '工号不存在'];
        }

        $newPwd = (string)random_int(100000, 999999);
        $cashier->password_hash = password_hash($newPwd, PASSWORD_DEFAULT);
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
            "重置为初始密码 {$newPwd}",
            '',
            $data['device'] ?? ''
        );
        return [
            'success' => true,
            'message' => "已重置 {$cashier->name}（{$cashier->employee_no}）的密码，新密码：{$newPwd}",
            'newPwd' => $newPwd,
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
            "SELECT `name` FROM tbl_roles WHERE pos_visible = 0"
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
        // 角色白名单改为查角色表：新建/自定义角色（如「经理」）无需再改代码
        $roleExists = (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM tbl_roles WHERE `name` = :n', [':n' => $role])->queryScalar() > 0;
        if (!$roleExists) {
            return ['success' => false, 'message' => '无效的角色'];
        }
        // 老板等 pos_visible=0 的角色不在收银端开放创建（只在老板助手侧维护）
        $roleHidden = (int)\Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM tbl_roles WHERE `name` = :n AND pos_visible = 0', [':n' => $role])->queryScalar() > 0;
        if ($roleHidden) {
            return ['success' => false, 'message' => "角色「{$role}」仅在老板助手侧管理，收银端不可创建"];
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
                'ip'            => \Yii::$app->request->userIP,
                'created_at'    => date('Y-m-d H:i:s'),
            ])->execute();
        } catch (\Throwable $e) {
            \Yii::warning('写操作日志失败: ' . $e->getMessage(), 'oplog');
        }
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
        return in_array($op->role, ['店长', '管理员']) || $this->isCrossShop($op->role);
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
     * 角色与权限清单（员工管理页初始化）
     * GET r=tblgoods/role-list
     * 仅返回 pos_visible=1 的角色——老板等管理侧角色不在收银端出现
     */
    public function actionRoleList()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $roles = \Yii::$app->db->createCommand(
            "SELECT id, `name`, is_system, permissions, data_scope, remark
               FROM tbl_roles WHERE pos_visible = 1
              ORDER BY sort_order ASC, id ASC"
        )->queryAll();

        $permRows = \Yii::$app->db->createCommand(
            "SELECT perm_key, `name`, group_label, description, is_sensitive
             FROM tbl_perms ORDER BY sort_order ASC, id ASC"
        )->queryAll();

        $out = [];
        foreach ($roles as $r) {
            $out[] = [
                'id'          => (int)$r['id'],
                'name'        => $r['name'],
                'isSystem'    => (int)$r['is_system'],
                'permissions' => $r['permissions'] ?: '{}',
                // shop = 仅本店 / all = 全部门店（老板）
                'dataScope'   => $r['data_scope'] === 'all' ? 'all' : 'shop',
                'remark'      => $r['remark'],
                'staffCount'  => (int)\app\models\TblCashiers::find()
                    ->where(['role' => $r['name'], 'shop_code' => $this->currentShopCode()])->count(),
            ];
        }

        $perms = [];
        foreach ($permRows as $p) {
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
     */
    public function actionRoleSave()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $data = json_decode(\Yii::$app->request->getRawBody(), true);
        $id = (int)($data['id'] ?? 0);
        $name = trim($data['name'] ?? '');
        $remark = trim($data['remark'] ?? '');
        $perms = $data['permissions'] ?? [];
        $operatorNo = $data['operatorNo'] ?? '';
        // 数据范围：shop=仅本店（默认）/ all=全部门店
        $scope = ($data['dataScope'] ?? 'shop') === 'all' ? 'all' : 'shop';

        if ($name === '') {
            return ['success' => false, 'message' => '请输入角色名称'];
        }
        if (!is_array($perms)) {
            return ['success' => false, 'message' => '权限数据无效'];
        }
        // 「老板」是这个系统的最高权限角色，范围固定为全部门店，避免误改后把自己锁在单店里
        if ($name === '老板') {
            $scope = 'all';
        }

        $db = \Yii::$app->db;
        $exist = $db->createCommand('SELECT id, `name`, is_system FROM tbl_roles WHERE `name` = :n', [':n' => $name])->queryOne();
        if ($exist && (int)$exist['id'] !== $id) {
            return ['success' => false, 'message' => '已存在同名角色'];
        }

        $permJson = json_encode($perms, JSON_UNESCAPED_UNICODE);
        // 权限项数量校验（防止空权限角色误存）
        $onCount = count(array_filter($perms));

        if ($id > 0) {
            $old = $db->createCommand('SELECT `name` FROM tbl_roles WHERE id = :id', [':id' => $id])->queryOne();
            if (!$old) {
                return ['success' => false, 'message' => '角色不存在'];
            }
            $db->createCommand()->update('tbl_roles',
                ['name' => $name, 'permissions' => $permJson, 'data_scope' => $scope, 'remark' => $remark],
                ['id' => $id])->execute();

            // 角色改名 → 同步该角色下的员工
            if ($old['name'] !== $name) {
                $db->createCommand()->update('tbl_cashiers', ['role' => $name],
                    ['role' => $old['name'], 'shop_code' => $this->currentShopCode()])->execute();
            }
            $scopeText = $scope === 'all' ? '全部门店' : '仅本店';
            $this->writeOpLog($operatorNo, '保存角色', $name,
                "修改角色默认权限（开启 {$onCount} 项，数据范围：{$scopeText}）");
            return ['success' => true, 'message' => "角色「{$name}」已保存", 'id' => $id];
        }

        $db->createCommand()->insert('tbl_roles', [
            'name' => $name,
            'is_system' => 0,
            'permissions' => $permJson,
            'data_scope' => $scope,
            'remark' => $remark,
            'sort_order' => (int)$db->createCommand('SELECT IFNULL(MAX(sort_order),0)+1 FROM tbl_roles')->queryScalar(),
        ])->execute();
        $newId = (int)$db->getLastInsertID();

        $scopeText = $scope === 'all' ? '全部门店' : '仅本店';
        $this->writeOpLog($operatorNo, '新建角色', $name,
            "新增角色（开启 {$onCount} 项权限，数据范围：{$scopeText}）");
        return ['success' => true, 'message' => "角色「{$name}」已创建", 'id' => $newId];
    }

    /**
     * 删除角色（系统内置角色不可删；有员工使用时不可删）
     * POST JSON: { id, operatorNo }
     */
    public function actionRoleDelete()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $data = json_decode(\Yii::$app->request->getRawBody(), true);
        $id = (int)($data['id'] ?? 0);
        $operatorNo = $data['operatorNo'] ?? '';

        $db = \Yii::$app->db;
        $role = $db->createCommand('SELECT `name`, is_system FROM tbl_roles WHERE id = :id', [':id' => $id])->queryOne();
        if (!$role) {
            return ['success' => false, 'message' => '角色不存在'];
        }
        if ((int)$role['is_system'] === 1) {
            return ['success' => false, 'message' => '系统内置角色不可删除'];
        }

        $used = (int)\app\models\TblCashiers::find()
            ->where(['role' => $role['name'], 'shop_code' => $this->currentShopCode()])->count();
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

	/* ===================== 订单查询 / 退单 / 挂单（收银端订单页） ===================== */

	const POS_ORDER_STATUSES = ['已结账', '待结账', '已退单'];

	/** 订单操作人（工号 → 员工） */
	protected function posOperator($operatorNo)
	{
		$no = trim((string)$operatorNo);
		if ($no === '') return null;
		return $this->findCashier($no);
	}

	/** 组装订单查询的 WHERE（状态除外，供列表/计数/导出共用） */
	private function posOrderWhere($data, &$params)
	{
		$where = ['o.shop_code = :c'];
		$params = [':c' => $this->currentShopCode()];

		$keyword = trim((string)($data['keyword'] ?? ''));
		if ($keyword !== '') {
			$where[] = '(o.OrderNo LIKE :kw OR o.TableNo LIKE :kw OR o.MemberName LIKE :kw OR o.Cashier LIKE :kw OR o.Waiter LIKE :kw)';
			$params[':kw'] = '%' . $keyword . '%';
		}
		// 日期：Time 列格式混杂不可靠 → 已结账/已退单按收款时间 EXISTS，未结账单不受日期限制
		$dateFrom = trim((string)($data['dateFrom'] ?? ''));
		$dateTo = trim((string)($data['dateTo'] ?? ''));
		if ($dateFrom !== '') {
			$where[] = "(EXISTS (SELECT 1 FROM tbl_order_payment pf WHERE pf.order_id = o.Id AND pf.status = 'success' AND pf.paid_at >= :df) OR o.Status <> '已结账')";
			$params[':df'] = $dateFrom . ' 00:00:00';
		}
		if ($dateTo !== '') {
			$where[] = "(EXISTS (SELECT 1 FROM tbl_order_payment pt WHERE pt.order_id = o.Id AND pt.status = 'success' AND pt.paid_at < :dt) OR o.Status <> '已结账')";
			$params[':dt'] = date('Y-m-d', strtotime($dateTo) + 86400) . ' 00:00:00';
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
		return [
			'id'           => (int)$r['Id'],
			'orderNo'      => (string)$r['OrderNo'],
			'tableNo'      => (string)$r['TableNo'],
			'people'       => (int)$r['People'],
			'status'       => (string)$r['Status'],
			'time'         => (string)$r['Time'],
			'payMethod'    => (string)$r['PayMethod'],
			'amount'       => round((float)$r['Amount'], 2),
			'subtotal'     => round((float)$r['Subtotal'], 2),
			'discount'     => round((float)$r['Discount'], 2),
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
			if ($pid <= 0 || $qty <= 0) continue;
			if (!isset($merged[$pid])) $merged[$pid] = ['qty' => 0, 'price' => 0];
			$merged[$pid]['qty'] += $qty;
			if (empty($merged[$pid]['price'])) $merged[$pid]['price'] = (float)($it['price'] ?? 0);
		}
		$alerts = [];
		foreach ($merged as $pid => $m) {
			$p = $db->createCommand(
				'SELECT id, name, stock_qty, alert_qty, use_stock, soldout FROM tbl_products
				  WHERE id = :i AND shop_code = :c FOR UPDATE',
				[':i' => $pid, ':c' => $shopCode])->queryOne();
			if (!$p || (int)$p['use_stock'] !== 1) continue;
			$before = (float)$p['stock_qty'];
			$after = round($before - $m['qty'], 2);
			$attrs = ['stock_qty' => $after, 'updated_at' => date('Y-m-d H:i:s')];
			if ($after <= 0 && (int)$p['soldout'] !== 1) {
				$attrs['soldout'] = 1;
				$attrs['soldout_at'] = date('Y-m-d H:i:s');
				$attrs['soldout_auto'] = 1;
			}
			$db->createCommand()->update('tbl_products', $attrs, ['id' => $pid])->execute();
			$db->createCommand()->insert('tbl_stock_flows', [
				'shop_code' => $shopCode, 'product_id' => $pid,
				'product_name' => (string)$p['name'], 'type' => '售卖出库',
				'change_qty' => -$m['qty'], 'before_qty' => $before, 'after_qty' => $after,
				'price' => round($m['price'], 2), 'ref_no' => $refNo, 'operator_name' => $opName,
			])->execute();
			if ($after <= 0) {
				$alerts[] = ['productId' => $pid, 'name' => (string)$p['name'],
					'left' => max(0, $after), 'oversold' => $after < 0, 'state' => 'soldout'];
			} elseif ($after < (float)$p['alert_qty']) {
				$alerts[] = ['productId' => $pid, 'name' => (string)$p['name'],
					'left' => $after, 'oversold' => false, 'state' => 'low'];
			}
		}
		return $alerts;
	}

	/**
	 * 退单回补：把订单明细退回库存（须在事务内调用）；回补后 >0 自动解除自动估清。
	 * @param array $items [['product_id'=>int,'qty'=>float,'price'=>float], ...]
	 */
	private function stockReturnBackCore($db, $shopCode, $items, $refNo, $opName)
	{
		$merged = [];
		foreach ($items as $it) {
			$pid = (int)($it['product_id'] ?? 0);
			$qty = (float)($it['qty'] ?? 0);
			if ($pid <= 0 || $qty <= 0) continue;
			$merged[$pid] = ($merged[$pid] ?? 0) + $qty;
		}
		foreach ($merged as $pid => $qty) {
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
			$st = $this->shiftStatsCore($shopCode, date('Y-m-d 00:00:00'));
			return $this->bossOk([
				'list' => $list, 'total' => $pendingCount, 'page' => 1, 'pageSize' => $pageSize,
				'pages' => 1,
				'counts' => ['all' => (int)$db->createCommand('SELECT COUNT(*) FROM tbl_orders WHERE shop_code = :c', [':c' => $shopCode])->queryScalar(),
					'done' => 0, 'pending' => 0, 'refunded' => 0, 'approval' => $pendingCount],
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
			'SELECT o.* FROM tbl_orders o' . $w . '
			 ORDER BY o.Id DESC
			 LIMIT ' . (($page - 1) * $pageSize) . ', ' . $pageSize, $params)->queryAll();

		$list = [];
		foreach ($rows as $r) $list[] = $this->posOrderRow($r);

		// tab 计数（同筛选、不含状态）
		$counts = [];
		foreach (self::POS_ORDER_STATUSES as $s) {
			$counts[$s === '已结账' ? 'done' : ($s === '待结账' ? 'pending' : 'refunded')]
				= (int)$db->createCommand('SELECT COUNT(*) FROM tbl_orders o' . $w . ' AND o.Status = :st',
					array_merge($params, [':st' => $s]))->queryScalar();
		}
		$counts['all'] = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_orders o' . $w, $params)->queryScalar();
		$counts['approval'] = (int)$db->createCommand(
			'SELECT COUNT(*) FROM tbl_order_refunds WHERE shop_code = :c AND status = :st',
			[':c' => $shopCode, ':st' => '待审批'])->queryScalar();

		$st = $this->shiftStatsCore($shopCode, date('Y-m-d 00:00:00'));

		return $this->bossOk([
			'list' => $list, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize,
			'pages' => (int)ceil($total / max(1, $pageSize)),
			'counts' => $counts,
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

		$dishes = json_decode((string)$row['Dishes'], true) ?: [];
		$payments = [];
		foreach ($db->createCommand(
			"SELECT method, amount, balance_used, change_amount, payer_name, paid_at
			   FROM tbl_order_payment WHERE order_id = :i AND status = 'success' ORDER BY id ASC",
			[':i' => $id])->queryAll() as $p) {
			$payments[] = [
				'method'       => (string)$p['method'],
				'amount'       => round((float)$p['amount'], 2),
				'balanceUsed'  => round((float)$p['balance_used'], 2),
				'changeAmount' => round((float)$p['change_amount'], 2),
				'payerName'    => (string)$p['payer_name'],
				'paidAt'       => (string)$p['paid_at'],
			];
		}
		$refund = $db->createCommand(
			'SELECT * FROM tbl_order_refunds WHERE order_id = :i ORDER BY id DESC LIMIT 1',
			[':i' => $id])->queryOne();

		$out = $this->posOrderRow($row);
		$out['dishes'] = array_map(function ($d) {
			return [
				'name'  => (string)($d['name'] ?? ''),
				'spec'  => (string)($d['spec'] ?? ''),
				'price' => round((float)($d['price'] ?? 0), 2),
				'qty'   => round((float)($d['qty'] ?? 0), 2),
			];
		}, $dishes);
		$out['payments'] = $payments;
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
			"SELECT COALESCE(SUM(amount - change_amount + balance_used),0) FROM tbl_order_payment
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
		$fundMode = trim((string)($data['fundMode'] ?? 'origin'));
		if ($orderId <= 0 || $reason === '') return $this->bossFail('参数错误');
		if (!in_array($fundMode, ['origin', 'cash', 'balance'], true)) $fundMode = 'origin';

		$order = $db->createCommand('SELECT * FROM tbl_orders WHERE Id = :i AND shop_code = :c',
			[':i' => $orderId, ':c' => $this->currentShopCode()])->queryOne();
		if (!$order) return $this->bossFail('订单不存在');
		if ((string)$order['Status'] === '已退单') return $this->bossFail('该订单已退单');
		if ((string)$order['Status'] !== '已结账') return $this->bossFail('仅已结账订单可以退单');

		$dup = $db->createCommand(
			'SELECT id FROM tbl_order_refunds WHERE order_id = :i AND status = :st LIMIT 1',
			[':i' => $orderId, ':st' => '待审批'])->queryScalar();
		if ($dup) return $this->bossFail('该订单已有待审批的退单申请');

		$op = $this->posOperator($data['operatorNo'] ?? '');
		$opNo = $op ? (string)$op->employee_no : trim((string)($data['operatorNo'] ?? ''));
		$opName = $op ? (string)$op->name : '';
		$role = $op ? (string)$op->role : '';
		$amount = $this->posOrderPaidTotal($db, $order);

		// 店长及以上 → 直接退款
		if ($role === '店长' || $role === '管理员') {
			$err = $this->refundExec($db, $order, $amount, $reason, trim((string)($data['reasonText'] ?? '')),
				$fundMode, trim((string)($data['remark'] ?? '')), $opNo, $opName);
			if ($err !== '') return $this->bossFail($err);
			return $this->bossOk(['executed' => true, 'amount' => $amount], '退单成功，资金已' .
				($fundMode === 'balance' ? '转入会员储值' : ($fundMode === 'cash' ? '现金退还' : '原路退回')));
		}

		// 收银员 → 提交审批
		$db->createCommand()->insert('tbl_order_refunds', [
			'shop_code'      => $this->currentShopCode(),
			'order_id'       => $orderId,
			'order_no'       => (string)$order['OrderNo'],
			'amount'         => $amount,
			'reason'         => $reason,
			'reason_text'    => trim((string)($data['reasonText'] ?? '')),
			'fund_mode'      => $fundMode,
			'remark'         => trim((string)($data['remark'] ?? '')),
			'status'         => '待审批',
			'requested_no'   => $opNo,
			'requested_name' => $opName,
			'requested_at'   => date('Y-m-d H:i:s'),
		])->execute();
		$this->writeOpLog($opNo, '提交退单申请', (string)$order['OrderNo'],
			'金额 ¥' . number_format($amount, 2) . ' · 原因：' . $reason, '', '收银端', $opName);
		return $this->bossOk(['executed' => false, 'amount' => $amount], '退单申请已提交，等待店长审批');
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

		$err = $this->refundExec($db, $order, round((float)$refund['amount'], 2),
			(string)$refund['reason'], (string)$refund['reason_text'], (string)$refund['fund_mode'],
			(string)$refund['remark'], (string)$op->employee_no, (string)$op->name, (int)$refund['id']);
		if ($err !== '') return $this->bossFail($err);
		return $this->bossOk(['approved' => true, 'amount' => round((float)$refund['amount'], 2)], '已批准并完成退款');
	}

	/**
	 * 执行退款（事务）：订单置已退单 + 退款记录落库 + 转储值时退回会员余额。
	 * @return string 错误信息（''=成功）
	 */
	private function refundExec($db, $order, $amount, $reason, $reasonText, $fundMode, $remark, $opNo, $opName, $refundId = 0)
	{
		$txn = $db->beginTransaction();
		try {
			$now = date('Y-m-d H:i:s');
			$db->createCommand()->update('tbl_orders', [
				'Status' => '已退单',
				'RefundAmount' => $amount,
				'RefundAt' => $now,
			], 'Id = :i', [':i' => (int)$order['Id']])->execute();

			if ($refundId > 0) {
				$db->createCommand()->update('tbl_order_refunds', [
					'status' => '已退款',
					'approved_no' => $opNo,
					'approved_name' => $opName,
					'approved_at' => $now,
				], 'id = :i', [':i' => $refundId])->execute();
			} else {
				$db->createCommand()->insert('tbl_order_refunds', [
					'shop_code'      => $this->currentShopCode(),
					'order_id'       => (int)$order['Id'],
					'order_no'       => (string)$order['OrderNo'],
					'amount'         => $amount,
					'reason'         => $reason,
					'reason_text'    => $reasonText,
					'fund_mode'      => $fundMode,
					'remark'         => $remark,
					'status'         => '已退款',
					'requested_no'   => $opNo,
					'requested_name' => $opName,
					'requested_at'   => $now,
					'approved_no'    => $opNo,
					'approved_name'  => $opName,
					'approved_at'    => $now,
				])->execute();
			}

			// 转储值：退回会员余额
			if ($fundMode === 'balance' && (int)$order['MemberId'] > 0) {
				$member = $db->createCommand('SELECT Id, Name, Balance FROM tbl_members WHERE Id = :i FOR UPDATE',
					[':i' => (int)$order['MemberId']])->queryOne();
				if ($member) {
					$db->createCommand('UPDATE tbl_members SET Balance = Balance + :a WHERE Id = :i',
						[':a' => $amount, ':i' => (int)$member['Id']])->execute();
					$db->createCommand()->insert('tbl_member_logs', [
						'member_id' => (int)$member['Id'],
						'type' => 'refund',
						'title' => '退单退款转入储值',
						'amount' => $amount,
						'status' => '正常',
						'remark' => '退单 ' . (string)$order['OrderNo'] . ' · ' . ($opName ?: '店长'),
						'created_at' => $now,
					])->execute();
				}
			}
			// 退单回补：订单内菜品退回库存（仅启用库存管控的菜品），并解除「库存耗尽自动估清」
			$refundItems = $db->createCommand(
				'SELECT product_id, qty FROM tbl_order_items WHERE order_id = :o',
				[':o' => (int)$order['Id']])->queryAll();
			if ($refundItems) {
				$this->stockReturnBackCore($db, $this->currentShopCode(), $refundItems,
					(string)$order['OrderNo'], $opName !== '' ? $opName : '系统');
			}
			$txn->commit();
		} catch (\Throwable $e) {
			if ($txn->isActive) $txn->rollBack();
			\Yii::error('退单失败：' . $e->getMessage(), 'refund');
			return '退单失败：' . $e->getMessage();
		}
		$this->writeOpLog($opNo, '订单退单', (string)$order['OrderNo'],
			'退款 ¥' . number_format($amount, 2) . ' · ' . $reason .
			($remark !== '' ? ' · ' . $remark : '') . ' · ' .
			($fundMode === 'balance' ? '转储值' : ($fundMode === 'cash' ? '退现金' : '原路退回')),
			'', '收银端', $opName);
		return '';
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

		$db->createCommand()->update('tbl_orders', ['HoldFlag' => 0], 'Id = :i', [':i' => $orderId])->execute();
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
			$got = round((float)$p['amount'] - (float)$p['change_amount'] + (float)$p['balance_used'], 2);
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
		// 会员页加载：券懒过期 + 生日扫发（当天生日的会员自动领生日券）
		$this->couponExpireSweep($shopCode);
		$this->birthdayCouponSweep($shopCode);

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
				"SELECT DATE_FORMAT(p.paid_at, '%H:00') h, ROUND(SUM(p.amount - p.change_amount + p.balance_used), 2) amt
				 FROM tbl_order_payment p JOIN tbl_orders o ON o.Id = p.order_id
				 WHERE p.status='success' AND p.shop_code=:shop AND o.Status<>'已退单'
				   AND p.paid_at BETWEEN :s AND :e GROUP BY h",
				[':shop' => $this->currentShopCode(), ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e)]
			)->queryAll();
			$map = [];
			foreach ($rows as $r) $map[$r['h']] = (float)$r['amt'];
			$hourly = [];
			for ($h = 8; $h <= 22; $h++) {
				$key = str_pad($h, 2, '0', STR_PAD_LEFT) . ':00';
				$hourly[] = ['Hour' => $key, 'Amount' => $map[$key] ?? 0.0];
			}
			$granularity = 'hour';
		} else {
			$rows = \Yii::$app->db->createCommand(
				"SELECT DATE_FORMAT(p.paid_at, '%m-%d') d, ROUND(SUM(p.amount - p.change_amount + p.balance_used), 2) amt
				 FROM tbl_order_payment p JOIN tbl_orders o ON o.Id = p.order_id
				 WHERE p.status='success' AND p.shop_code=:shop AND o.Status<>'已退单'
				   AND p.paid_at BETWEEN :s AND :e GROUP BY d",
				[':shop' => $this->currentShopCode(), ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e)]
			)->queryAll();
			$map = [];
			foreach ($rows as $r) $map[$r['d']] = (float)$r['amt'];
			$hourly = [];
			for ($t = $s; $t <= $e; $t += 86400) {
				$key = date('m-d', $t);
				$hourly[] = ['Hour' => $key, 'Amount' => $map[$key] ?? 0.0];
			}
			$granularity = 'day';
		}

		// 支付方式构成（按实收流水）
		$payRows = \Yii::$app->db->createCommand(
			"SELECT p.method m, ROUND(SUM(p.amount - p.change_amount + p.balance_used), 2) amt
			 FROM tbl_order_payment p
			 WHERE p.status='success' AND p.shop_code=:shop AND p.paid_at BETWEEN :s AND :e
			 GROUP BY m",
			[':shop' => $this->currentShopCode(), ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e)]
		)->queryAll();
		$payments = ['scan' => 0.0, 'cash' => 0.0, 'card' => 0.0, 'member' => 0.0, 'group' => 0.0];
		foreach ($payRows as $r) {
			switch (trim((string)$r['m'])) {
				case '现金': $payments['cash'] += (float)$r['amt']; break;
				case '银行卡': $payments['card'] += (float)$r['amt']; break;
				case '会员余额': $payments['member'] += (float)$r['amt']; break;
				case '团购券核销': $payments['group'] += (float)$r['amt']; break;
				default: $payments['scan'] += (float)$r['amt'];
			}
		}

		// 菜品销量 TOP5（已收款的订单）
		$top = \Yii::$app->db->createCommand(
			"SELECT i.product_name name, SUM(i.qty) qty, ROUND(SUM(i.qty * i.price), 2) amt
			 FROM tbl_order_items i
			 INNER JOIN tbl_orders o ON o.Id = i.order_id
			 WHERE o.shop_code=:shop AND o.Status IN ('已结账','已退单')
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
					'Turnover' => $cur['turnover'],
					'DineIn' => $cur['dineIn'],
					'Takeaway' => $cur['orders'] - $cur['dineIn'],
					'LunchTurnover' => $cur['lunchTurnover'],
					'RevPrev' => $prev['revenue'],
					'RevPrevWeek' => $week ? $week['revenue'] : null,
					'AvgPrev' => $prev['avg'],
					'TurnoverPrev' => $prev['turnover'],
				],
				'Granularity' => $granularity,
				'Hourly' => $hourly,
				'Payments' => $payments,
				'TopProducts' => $topList,
				'PeakText' => $peakText,
			],
		];
	}

	/** 区间内实收统计（不含已退单） */
	private function reportStats($s, $e)
	{
		$row = \Yii::$app->db->createCommand(
			"SELECT COUNT(DISTINCT p.order_id) orders,
					ROUND(SUM(p.amount - p.change_amount + p.balance_used), 2) revenue,
					COUNT(DISTINCT CASE WHEN o.TableNo <> '' THEN p.order_id END) dine_cnt,
					COUNT(DISTINCT CASE WHEN p.paid_at >= DATE_FORMAT(p.paid_at, '%Y-%m-%d 11:00:00')
						  AND p.paid_at <  DATE_FORMAT(p.paid_at, '%Y-%m-%d 14:00:00') THEN p.order_id END) lunch_cnt
			 FROM tbl_order_payment p JOIN tbl_orders o ON o.Id = p.order_id
			 WHERE p.status='success' AND p.shop_code=:shop AND o.Status<>'已退单'
			   AND p.paid_at BETWEEN :s AND :e",
			[':shop' => $this->currentShopCode(), ':s' => date('Y-m-d H:i:s', $s), ':e' => date('Y-m-d H:i:s', $e)]
		)->queryOne();

		$orders = (int)($row['orders'] ?? 0);
		$revenue = (float)($row['revenue'] ?? 0);
		$dineIn = (int)($row['dine_cnt'] ?? 0);
		$lunchCnt = (int)($row['lunch_cnt'] ?? 0);
		$tables = (int)\Yii::$app->db->createCommand(
			"SELECT COUNT(*) FROM tbl_tables WHERE shop_code=:shop AND Enabled=1 AND Status<>'已停用'",
			[':shop' => $this->currentShopCode()]
		)->queryScalar();

		return [
			'revenue' => $revenue,
			'orders' => $orders,
			'avg' => $orders > 0 ? round($revenue / $orders, 2) : 0.0,
			'turnover' => $tables > 0 ? round($orders / $tables, 1) : 0.0,
			'dineIn' => $dineIn,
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
						ROUND(SUM(p.amount - p.change_amount + p.balance_used), 2) revenue
				 FROM tbl_order_payment p JOIN tbl_orders o ON o.Id = p.order_id
				 WHERE p.status='success' AND p.shop_code=:shop AND o.Status<>'已退单'
				   AND p.paid_at BETWEEN :s AND :e
				 GROUP BY d ORDER BY d",
				[':shop' => $shop, ':s' => $sd, ':e' => $ed]
			)->queryAll();
		}

		// ② 订单明细（逐单，最多 5000 行）
		if ($has('detail')) {
			$out['detail'] = \Yii::$app->db->createCommand(
				"SELECT o.Time t, o.OrderNo no, o.TableNo tbl, o.Status st, o.PayMethod pm,
						o.Cashier cashier, ROUND(CASE WHEN o.Status='已退单' THEN o.RefundAmount ELSE 0 END, 2) refund,
						ROUND((SELECT SUM(p.amount - p.change_amount + p.balance_used)
							   FROM tbl_order_payment p WHERE p.order_id = o.Id AND p.status='success'), 2) received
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
				"SELECT i.product_name name, SUM(i.qty) qty, ROUND(SUM(i.qty * i.price), 2) amt
				 FROM tbl_order_items i
				 INNER JOIN tbl_orders o ON o.Id = i.order_id
				 WHERE o.shop_code=:shop AND o.Status IN ('已结账','已退单')
				   AND EXISTS (SELECT 1 FROM tbl_order_payment p WHERE p.order_id = o.Id AND p.status='success' AND p.paid_at BETWEEN :s AND :e)
				 GROUP BY i.product_name ORDER BY qty DESC LIMIT 50",
				[':shop' => $shop, ':s' => $sd, ':e' => $ed]
			)->queryAll();
		}

		// ④ 支付方式构成
		if ($has('pay')) {
			$out['pay'] = \Yii::$app->db->createCommand(
				"SELECT p.method m, COUNT(*) cnt, ROUND(SUM(p.amount - p.change_amount + p.balance_used), 2) amt
				 FROM tbl_order_payment p
				 WHERE p.status='success' AND p.shop_code=:shop AND p.paid_at BETWEEN :s AND :e
				 GROUP BY m ORDER BY amt DESC",
				[':shop' => $shop, ':s' => $sd, ':e' => $ed]
			)->queryAll();
		}

		return ['code' => 200, 'data' => [
			'range' => ['from' => date('Y-m-d', $s), 'to' => date('Y-m-d', $e)],
			'rows' => $out,
		]];
	}

	// ============================================================
	// 档口管理（设计稿 12 / 33）：卡片 + 分类→档口打印项分配 + 下单自动厨打分单
	// 路由：stall-list / stall-save / stall-auto / stall-status /
	//       stall-map / stall-map-save / stall-recommend / stall-reconnect
	// ============================================================

	/** 档口↔分类映射：[stall_id=>[catId..]], [catId=>[stallId..]] */
	private function stallMapLoad($db, $shopCode)
	{
		$byStall = [];
		$byCat = [];
		foreach ($db->createCommand(
			'SELECT stall_id, category_id FROM stall_category_map WHERE shop_code = :c AND category_id > 0',
			[':c' => $shopCode])->queryAll() as $r) {
			$byStall[(int)$r['stall_id']][] = (int)$r['category_id'];
			$byCat[(int)$r['category_id']][] = (int)$r['stall_id'];
		}
		return [$byStall, $byCat];
	}

	/** 本店分类（含每分类菜品数） */
	private function stallCategories($db, $shopCode)
	{
		$cats = $db->createCommand(
			'SELECT id, name FROM tbl_product_categories WHERE shop_code = :c ORDER BY sort ASC, id ASC',
			[':c' => $shopCode])->queryAll();
		$counts = [];
		foreach ($db->createCommand(
			'SELECT category, COUNT(*) n FROM tbl_products WHERE shop_code = :c GROUP BY category',
			[':c' => $shopCode])->queryAll() as $r) {
			$counts[(string)$r['category']] = (int)$r['n'];
		}
		$out = [];
		foreach ($cats as $c) {
			$out[] = ['id' => (int)$c['id'], 'name' => (string)$c['name'],
				'productCount' => isset($counts[$c['name']]) ? $counts[$c['name']] : 0];
		}
		return $out;
	}

	/** 档口列表载荷（列表/保存/开关/重连共用） */
	private function stallListPayload($db, $shopCode)
	{
		list($byStall, $byCat) = $this->stallMapLoad($db, $shopCode);
		$cats = $this->stallCategories($db, $shopCode);
		$catName = [];
		$catProd = [];
		foreach ($cats as $c) {
			$catName[$c['id']] = $c['name'];
			$catProd[$c['id']] = $c['productCount'];
		}

		$printers = [];
		foreach ($db->createCommand(
			'SELECT id, name, connection, address, status, local_name FROM tbl_printers WHERE shop_code = :c ORDER BY id ASC',
			[':c' => $shopCode])->queryAll() as $p) {
			$printers[(int)$p['id']] = $p;
		}

		// 今日真实经营：订单明细 → 菜品分类 → 档口
		$today = date('Y-m-d 00:00:00');
		$prodCat = [];
		foreach ($db->createCommand(
			'SELECT id, category FROM tbl_products WHERE shop_code = :c', [':c' => $shopCode])->queryAll() as $r) {
			$prodCat[(int)$r['id']] = (string)$r['category'];
		}
		$stallOfCat = [];
		foreach ($byStall as $sid => $cids) {
			foreach ($cids as $cid) {
				if (isset($catName[$cid])) $stallOfCat[$catName[$cid]][] = $sid;
			}
		}
		$stat = [];
		if ($stallOfCat) {
			$rows = $db->createCommand(
				"SELECT oi.product_id, oi.price, oi.qty, o.Id oid
				   FROM tbl_order_items oi
				   JOIN tbl_orders o ON o.Id = oi.order_id
				  WHERE oi.shop_code = :c AND o.shop_code = :c
				    AND o.Time >= :t AND o.Status NOT IN ('已退单','已取消')",
				[':c' => $shopCode, ':t' => $today])->queryAll();
			foreach ($rows as $r) {
				$cat = isset($prodCat[(int)$r['product_id']]) ? $prodCat[(int)$r['product_id']] : '';
				if (!isset($stallOfCat[$cat])) continue;
				foreach (array_unique($stallOfCat[$cat]) as $sid) {
					if (!isset($stat[$sid])) $stat[$sid] = ['rev' => 0.0, 'oids' => []];
					$stat[$sid]['rev'] += (float)$r['price'] * (int)$r['qty'];
					$stat[$sid]['oids'][(int)$r['oid']] = true;
				}
			}
		}

		$list = [];
		$openCnt = 0;
		$boundCnt = 0;
		foreach ($db->createCommand(
			'SELECT * FROM tbl_stalls WHERE shop_code = :c ORDER BY id ASC', [':c' => $shopCode])->queryAll() as $s) {
			$sid = (int)$s['id'];
			$p = isset($printers[(int)$s['printer_id']]) ? $printers[(int)$s['printer_id']] : null;
			$ps = $p ? (string)$p['status'] : '';
			$st = isset($stat[$sid]) ? $stat[$sid] : null;
			$pcnt = 0;
			foreach (isset($byStall[$sid]) ? $byStall[$sid] : [] as $cid) {
				$pcnt += isset($catProd[$cid]) ? $catProd[$cid] : 0;
			}
			if ((string)$s['status'] === '营业中') $openCnt++;
			if ($p) $boundCnt++;
			$list[] = [
				'id' => $sid,
				'name' => (string)$s['name'],
				'code' => (string)$s['code'],
				'status' => (string)$s['status'],
				'autoPrint' => (int)$s['auto_print'] === 1,
				'printerId' => (int)$s['printer_id'],
				'printerName' => $p ? (string)$p['name'] : '',
				'printerConnection' => $p ? (string)$p['connection'] : '',
				'printerAddress' => $p ? (string)$p['address'] : '',
				'printerStatus' => $p ? ($ps !== '' ? $ps : '停用') : '未绑定',
				'printerLocalName' => $p ? (string)$p['local_name'] : '',
				'offlineMinutes' => (int)$s['offline_minutes'],
				'todayRevenue' => round($st ? $st['rev'] : 0, 2),
				'todayOrders' => $st ? count($st['oids']) : 0,
				'todayTickets' => $st ? count($st['oids']) : 0,
				'productCount' => $pcnt,
			];
		}

		$unmapped = 0;
		foreach ($cats as $c) {
			if (!isset($byCat[$c['id']]) || !count($byCat[$c['id']])) $unmapped++;
		}

		$plist = [];
		foreach ($printers as $p) {
			$plist[] = ['id' => (int)$p['id'], 'name' => (string)$p['name'],
				'connection' => (string)$p['connection'], 'address' => (string)$p['address'],
				'status' => (string)$p['status']];
		}

		return [
			'list' => $list,
			'summary' => [
				'total' => count($list), 'open' => $openCnt, 'closed' => count($list) - $openCnt,
				'bound' => $boundCnt, 'unmapped' => $unmapped,
			],
			'printers' => $plist,
		];
	}

	/** 档口列表 路由：index.php?r=tblgoods/stall-list */
	public function actionStallList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		return $this->bossOk($this->stallListPayload($db, $this->currentShopCode()));
	}

	/** 新增/编辑档口 路由：index.php?r=tblgoods/stall-save */
	public function actionStallSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id = (int)($data['id'] ?? 0);
		$name = trim((string)($data['name'] ?? ''));
		$code = trim((string)($data['code'] ?? ''));
		$printerId = (int)($data['printerId'] ?? 0);
		$autoPrint = !empty($data['autoPrint']) ? 1 : 0;
		if ($name === '') return $this->bossFail('请填写档口名称');

		$printerNo = null;
		if ($printerId > 0) {
			$printerNo = $db->createCommand(
				'SELECT name FROM tbl_printers WHERE id = :i AND shop_code = :c',
				[':i' => $printerId, ':c' => $shopCode])->queryScalar();
			if ($printerNo === false) return $this->bossFail('绑定的打印机不存在');
		}

		if ($id > 0) {
			$exist = $db->createCommand(
				'SELECT id FROM tbl_stalls WHERE id = :i AND shop_code = :c', [':i' => $id, ':c' => $shopCode])->queryScalar();
			if (!$exist) return $this->bossFail('档口不存在');
			$db->createCommand()->update('tbl_stalls', [
				'name' => $name, 'code' => $code, 'printer_id' => $printerId,
				'printer_no' => $printerNo, 'auto_print' => $autoPrint,
				'printer_status' => $printerNo !== null ? '在线' : '未绑定',
				'updated_at' => date('Y-m-d H:i:s'),
			], ['id' => $id])->execute();
			$this->writeOpLog($data['operatorNo'] ?? '', '编辑档口', $name, '编号 ' . ($code ?: '-') . ' · 绑定 ' . ($printerNo ?: '无'), '', $data['device'] ?? '', $data['operatorName'] ?? '');
		} else {
			$db->createCommand()->insert('tbl_stalls', [
				'shop_code' => $shopCode, 'name' => $name, 'code' => $code,
				'printer_id' => $printerId, 'printer_no' => $printerNo,
				'auto_print' => $autoPrint, 'status' => '营业中',
				'printer_status' => $printerNo !== null ? '在线' : '未绑定',
				'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
			])->execute();
			$this->writeOpLog($data['operatorNo'] ?? '', '新增档口', $name, '编号 ' . ($code ?: '-') . ' · 绑定 ' . ($printerNo ?: '无'), '', $data['device'] ?? '', $data['operatorName'] ?? '');
		}
		return $this->bossOk($this->stallListPayload($db, $shopCode));
	}

	/** 档口出单打印开关 路由：index.php?r=tblgoods/stall-auto */
	public function actionStallAuto()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id = (int)($data['id'] ?? 0);
		$on = !empty($data['autoPrint']) ? 1 : 0;
		$n = $db->createCommand()->update('tbl_stalls',
			['auto_print' => $on, 'updated_at' => date('Y-m-d H:i:s')],
			['id' => $id, 'shop_code' => $shopCode])->execute();
		if (!$n) return $this->bossFail('档口不存在');
		$name = (string)$db->createCommand('SELECT name FROM tbl_stalls WHERE id = :i', [':i' => $id])->queryScalar();
		$this->writeOpLog($data['operatorNo'] ?? '', '档口出单打印', $name, $on ? '已开启 · 下单后自动出厨房单' : '已关闭 · 该档口不打印厨房单', '', $data['device'] ?? '', $data['operatorName'] ?? '');
		return $this->bossOk($this->stallListPayload($db, $shopCode));
	}

	/** 档口营业/停业 路由：index.php?r=tblgoods/stall-status */
	public function actionStallStatus()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id = (int)($data['id'] ?? 0);
		$status = ($data['status'] ?? '') === '已停业' ? '已停业' : '营业中';
		$n = $db->createCommand()->update('tbl_stalls',
			['status' => $status, 'updated_at' => date('Y-m-d H:i:s')],
			['id' => $id, 'shop_code' => $shopCode])->execute();
		if (!$n) return $this->bossFail('档口不存在');
		$name = (string)$db->createCommand('SELECT name FROM tbl_stalls WHERE id = :i', [':i' => $id])->queryScalar();
		$this->writeOpLog($data['operatorNo'] ?? '', $status === '营业中' ? '档口恢复营业' : '档口停业', $name, $status, '', $data['device'] ?? '', $data['operatorName'] ?? '');
		return $this->bossOk($this->stallListPayload($db, $shopCode));
	}

	/** 分类→档口分配矩阵 路由：index.php?r=tblgoods/stall-map */
	public function actionStallMap()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		return $this->bossOk($this->stallMapPayload($db, $shopCode));
	}

	/** 分配矩阵载荷 */
	private function stallMapPayload($db, $shopCode)
	{
		list(, $byCat) = $this->stallMapLoad($db, $shopCode);
		$cats = $this->stallCategories($db, $shopCode);
		$out = [];
		$unmapped = 0;
		foreach ($cats as $c) {
			$ids = isset($byCat[$c['id']]) ? array_values($byCat[$c['id']]) : [];
			if (!count($ids)) $unmapped++;
			$out[] = ['id' => $c['id'], 'name' => $c['name'], 'productCount' => $c['productCount'], 'stallIds' => $ids];
		}
		$stalls = [];
		foreach ($db->createCommand(
			'SELECT id, name, status FROM tbl_stalls WHERE shop_code = :c ORDER BY id ASC',
			[':c' => $shopCode])->queryAll() as $s) {
			$stalls[] = ['id' => (int)$s['id'], 'name' => (string)$s['name'], 'status' => (string)$s['status']];
		}
		return ['categories' => $out, 'stalls' => $stalls, 'unmapped' => $unmapped];
	}

	/** 保存分配 路由：index.php?r=tblgoods/stall-map-save */
	public function actionStallMapSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$map = is_array($data['map'] ?? null) ? $data['map'] : [];

		// 合法性：分类/档口都必须属于本店
		$validCats = [];
		foreach ($this->stallCategories($db, $shopCode) as $c) $validCats[(int)$c['id']] = true;
		$validStalls = [];
		foreach ($db->createCommand('SELECT id FROM tbl_stalls WHERE shop_code = :c', [':c' => $shopCode])->queryAll() as $s) {
			$validStalls[(int)$s['id']] = true;
		}

		$tx = $db->beginTransaction();
		try {
			$db->createCommand()->delete('stall_category_map', ['shop_code' => $shopCode])->execute();
			$rows = 0;
			foreach ($map as $catId => $stallIds) {
				$catId = (int)$catId;
				if (!isset($validCats[$catId])) continue;
				foreach ((array)$stallIds as $sid) {
					$sid = (int)$sid;
					if (!isset($validStalls[$sid])) continue;
					$db->createCommand()->insert('stall_category_map', [
						'shop_code' => $shopCode, 'category_id' => $catId, 'stall_id' => $sid,
					])->execute();
					$rows++;
				}
			}
			$tx->commit();
		} catch (\Exception $e) {
			if ($tx && $tx->isActive) $tx->rollBack();
			return $this->bossFail('保存失败：' . $e->getMessage());
		}
		$this->writeOpLog($data['operatorNo'] ?? '', '档口打印项分配', '', '保存 ' . $rows . ' 条分类→档口映射', '', $data['device'] ?? '', $data['operatorName'] ?? '');
		return $this->bossOk($this->stallMapPayload($db, $shopCode));
	}

	/** 按分类一键推荐（不落库，前端确认后走 stall-map-save） 路由：index.php?r=tblgoods/stall-recommend */
	public function actionStallRecommend()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$cats = $this->stallCategories($db, $shopCode);
		// 候选：营业中档口优先，其余作兜底
		$stalls = $db->createCommand(
			"SELECT id, name, status FROM tbl_stalls WHERE shop_code = :c ORDER BY (status = '营业中') DESC, id ASC",
			[':c' => $shopCode])->queryAll();

		$map = [];
		foreach ($cats as $c) {
			$best = 0;
			$bestScore = 0;
			foreach ($stalls as $s) {
				similar_text($c['name'], (string)$s['name'], $pct);
				if ($pct > $bestScore) {
					$bestScore = $pct;
					$best = (int)$s['id'];
				}
			}
			// 名称完全无相似 → 归到第一个营业中档口，保证尽量不留未分配
			if (!$best) {
				foreach ($stalls as $s) {
					if ((string)$s['status'] === '营业中') {
						$best = (int)$s['id'];
						break;
					}
				}
			}
			if ($best) $map[] = ['id' => $c['id'], 'name' => $c['name'], 'productCount' => $c['productCount'], 'stallIds' => [$best]];
			else $map[] = ['id' => $c['id'], 'name' => $c['name'], 'productCount' => $c['productCount'], 'stallIds' => []];
		}
		$stallList = [];
		foreach ($stalls as $s) {
			$stallList[] = ['id' => (int)$s['id'], 'name' => (string)$s['name'], 'status' => (string)$s['status']];
		}
		$unmapped = 0;
		foreach ($map as $m) if (!count($m['stallIds'])) $unmapped++;
		return $this->bossOk(['categories' => $map, 'stalls' => $stallList, 'unmapped' => $unmapped]);
	}

	/** 全部重连（网口厨打机逐台探测，刷新在线状态） 路由：index.php?r=tblgoods/stall-reconnect */
	public function actionStallReconnect()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$checked = 0;
		$online = 0;
		foreach ($db->createCommand(
			'SELECT s.id sid, s.name sname, p.id pid, p.connection conn, p.address addr
			   FROM tbl_stalls s JOIN tbl_printers p ON p.id = s.printer_id
			  WHERE s.shop_code = :c AND s.printer_id > 0', [':c' => $shopCode])->queryAll() as $r) {
			if ((string)$r['conn'] !== '网口') continue;
			$addr = $this->parseNetAddress((string)$r['addr']);
			if (!$addr) continue;
			$checked++;
			$fp = @fsockopen($addr[0], $addr[1], $errno, $errstr, 2);
			if ($fp) {
				@fclose($fp);
				$online++;
				$db->createCommand()->update('tbl_printers', [
					'status' => '在线', 'status_detail' => '探测成功', 'offline_minutes' => 0,
					'last_check_at' => date('Y-m-d H:i:s'), 'last_online_at' => date('Y-m-d H:i:s'),
				], ['id' => (int)$r['pid']])->execute();
			} else {
				$db->createCommand()->update('tbl_printers', [
					'status' => '离线', 'status_detail' => '重连失败：' . ($errstr !== '' ? $errstr : '网络不可达'),
					'last_check_at' => date('Y-m-d H:i:s'),
				], ['id' => (int)$r['pid']])->execute();
			}
		}
		if ($checked) {
			$this->writeOpLog('', '档口厨打机重连', '', '探测 ' . $checked . ' 台 · 在线 ' . $online . ' 台', '', '', '');
		}
		return $this->bossOk($this->stallListPayload($db, $shopCode));
	}

	/** 下单后按 分类→档口 自动出厨房单（网口直发，失败不影响下单） */
	private function stallKitchenPrint($db, $shopCode, $order, $newItems)
	{
		try {
			list(, $byCat) = $this->stallMapLoad($db, $shopCode);
			if (!$byCat) return;
			$catName = [];
			foreach ($db->createCommand(
				'SELECT id, name FROM tbl_product_categories WHERE shop_code = :c', [':c' => $shopCode])->queryAll() as $c) {
				$catName[(int)$c['id']] = (string)$c['name'];
			}
			if (!$catName) return;

			$catOfProd = [];
			$ids = array_values(array_unique(array_map('intval', array_column($newItems, 'product_id'))));
			if ($ids) {
				$ph = [];
				$pp = [':c' => $shopCode];
				foreach ($ids as $i => $pid) {
					$ph[] = ':p' . $i;
					$pp[':p' . $i] = $pid;
				}
				foreach ($db->createCommand(
					'SELECT id, category FROM tbl_products WHERE shop_code = :c AND id IN (' . implode(',', $ph) . ')', $pp)->queryAll() as $r) {
					$catOfProd[(int)$r['id']] = (string)$r['category'];
				}
			}

			$stalls = [];
			foreach ($db->createCommand(
				"SELECT s.*, p.name pname, p.connection conn, p.address addr
				   FROM tbl_stalls s LEFT JOIN tbl_printers p ON p.id = s.printer_id
				  WHERE s.shop_code = :c AND s.status = '营业中' AND s.auto_print = 1", [':c' => $shopCode])->queryAll() as $s) {
				$stalls[(int)$s['id']] = $s;
			}
			if (!$stalls) return;

			$groups = [];
			foreach ($newItems as $ni) {
				$cat = isset($catOfProd[(int)$ni['product_id']]) ? $catOfProd[(int)$ni['product_id']] : '';
				$cid = 0;
				foreach ($catName as $cid2 => $nm) {
					if ($nm === $cat) {
						$cid = $cid2;
						break;
					}
				}
				if (!$cid || !isset($byCat[$cid])) continue;
				foreach ($byCat[$cid] as $sid) {
					if (isset($stalls[$sid])) $groups[$sid][] = $ni;
				}
			}
			if (!$groups) return;

			$okStalls = [];
			$fails = [];
			foreach ($groups as $sid => $items) {
				$s = $stalls[$sid];
				$addr = ((string)$s['conn'] === '网口') ? $this->parseNetAddress((string)$s['addr']) : null;
				if (!$addr) {
					$fails[] = (string)$s['name'] . '（' . ((string)$s['pname'] !== '' ? $s['pname'] : '未绑定网口厨打机') . '，无法服务端直打）';
					continue;
				}
				$body = $this->kitchenTicketBody((string)$s['name'], $order, $items);
				$err = '';
				if ($this->sendToNetPrinter($addr[0], $addr[1], $this->buildEscPosReceipt($body), $err)) {
					$okStalls[] = (string)$s['name'];
				} else {
					$fails[] = (string)$s['name'] . '（' . $err . '）';
				}
			}
			if ($okStalls || $fails) {
				$this->writeOpLog('', '档口出单', (string)$order['TableNo'],
					'单号 ' . $order['OrderNo'] . ($okStalls ? ' → ' . implode('、', $okStalls) : '')
					. ($fails ? '；失败：' . implode('；', $fails) : ''), '', '', '');
			}
		} catch (\Exception $e) {
			// 厨打失败不影响下单
		}
	}

	/** 厨房单票面 */
	private function kitchenTicketBody($stallName, $order, $items)
	{
		$COL = self::RECEIPT_COLS;
		$hr = str_repeat('-', $COL);
		$body = [
			['t' => '【' . $stallName . '】', 'a' => 'c', 'big' => true],
			['t' => '单号 ' . (string)$order['OrderNo'], 'a' => 'l', 'big' => false],
			['t' => '桌台 ' . (string)$order['TableNo'], 'a' => 'l', 'big' => false],
			['t' => '时间 ' . date('H:i:s'), 'a' => 'l', 'big' => false],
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
		$remark = trim((string)($order['Remark'] ?? ''));
		if ($remark !== '') {
			$body[] = ['t' => '备注：' . $remark, 'a' => 'l', 'big' => false];
		}
		$body[] = ['t' => '立收富 · 厨房单', 'a' => 'c', 'big' => false];
		return $body;
	}

	public  function actionStallsList(){
		 \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $stalls = \app\models\TblStalls::find()->all();
        $result = [];

        foreach ($stalls as $s) {
            $result[] = [
                'Id' => $s->id,
                'Name' => $s->name,
                'Code' => $s->code,
                'PrinterNo' => $s->printer_no,
                'Status' => $s->status,
                'PrinterStatus' => $s->printer_status,
                'OfflineMinutes' => (int)$s->offline_minutes,
                'TodayRevenue' => (float)$s->today_revenue,
                'TodayOrders' => (int)$s->today_orders,
            ];
        }

        return ['code' => 200, 'data' => $result];
	}
	public function actionUpdateStallsStatus()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $rawBody = Yii::$app->request->getRawBody();
        $data = json_decode($rawBody, true);

        $stall = \app\models\Stalls::findOne($data['id']);
        if (!$stall) {
            return ['success' => false, 'message' => '档口不存在'];
        }

        $stall->status = $data['status'];
        if ($stall->save()) {
            return ['success' => true, 'message' => '更新成功'];
        }
        return ['success' => false, 'message' => json_encode($stall->getErrors())];
    }
	// ============================================================
	// 打印机管理（收银机端）
	// 列表 = 数据库里本店登记的「远程 / 蓝牙」设备；本机 USB 设备由收银端
	//        用 winspool 枚举后与 local_name 合并，页面拿到的是一份合并列表。
	// 状态一律来自真实探测：网口 → TCP 9100 连通性；本机 → 打印队列状态。
	// ============================================================

	/** 允许的设备类型 */
	const PRINTER_TYPES = ['小票机', '厨打机', '标签机'];
	/** 允许的连接方式 */
	const PRINTER_CONNS = ['USB', '网口', '蓝牙'];

	public function actionPrinterslist()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		return ['code' => 200, 'data' => $this->printerRows($this->currentShopCode())];
	}

	/** 本店打印机列表（含跨日归零处理） */
	private function printerRows($shopCode)
	{
		$db = \Yii::$app->db;
		$rows = $db->createCommand(
			"SELECT id, name, type, connection, address, local_name, paper_spec, `extra`,
			        status, status_detail, offline_minutes, is_default, today_prints, prints_date,
			        enabled, last_online_at, last_check_at
			   FROM tbl_printers
			  WHERE shop_code = :c
			  ORDER BY enabled DESC, is_default DESC, id ASC",
			[':c' => (string)$shopCode])->queryAll();

		$today = date('Y-m-d');
		$out   = [];
		foreach ($rows as $r) {
			// 「今日打印」跨日自动归零
			$prints = (int)$r['today_prints'];
			if ((string)$r['prints_date'] !== $today) {
				$prints = 0;
				$db->createCommand('UPDATE tbl_printers SET today_prints = 0, prints_date = :d WHERE id = :i',
					[':d' => $today, ':i' => (int)$r['id']])->execute();
			}
			$enabled = (int)$r['enabled'] === 1;
			$out[] = [
				'id'             => (int)$r['id'],
				'source'         => 'db',
				'name'           => (string)$r['name'],
				'type'           => (string)$r['type'],
				'connection'     => (string)$r['connection'],
				'address'        => (string)$r['address'],
				'localName'      => (string)$r['local_name'],
				'paperSpec'      => (string)$r['paper_spec'],
				'extra'          => (string)$r['extra'],
				'status'         => $enabled ? (string)$r['status'] : '停用',
				'statusDetail'   => (string)$r['status_detail'],
				'offlineMinutes' => (int)$r['offline_minutes'],
				'isDefault'      => (int)$r['is_default'] === 1,
				'todayPrints'    => $prints,
				'enabled'        => $enabled,
				'lastOnlineAt'   => (string)($r['last_online_at'] ?: ''),
				'lastCheckAt'    => (string)($r['last_check_at'] ?: ''),
			];
		}
		return $out;
	}

	/**
	 * 全部检测：对本店「网口」设备做真实 TCP 探测并回写状态。
	 * 本机 USB / 蓝牙设备不在这里下结论（由收银端本机枚举判定）。
	 * POST JSON: { ids?: [] }   不传即全店
	 * 路由：tblgoods/printer-detect
	 */
	public function actionPrinterDetect()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

		$shop = $this->currentShopCode();
		$db   = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$ids  = array_values(array_filter(array_map('intval', (array)($data['ids'] ?? []))));

		$params = [':c' => $shop];
		$sql = "SELECT id, name, connection, address FROM tbl_printers
		         WHERE shop_code = :c AND enabled = 1";
		if ($ids) {
			$ph = [];
			foreach ($ids as $i => $v) {
				$ph[] = ":pid{$i}";
				$params[":pid{$i}"] = $v;
			}
			$sql .= ' AND id IN (' . implode(',', $ph) . ')';
		}
		$rows = $db->createCommand($sql, $params)->queryAll();

		$now    = date('Y-m-d H:i:s');
		$result = [];
		foreach ($rows as $r) {
			$id    = (int)$r['id'];
			$addr  = $this->parseNetAddress($r['address']);
			$conn  = (string)$r['connection'];
			$isNet = in_array($conn, ['网口', '网络', '以太网', 'LAN', 'TCP'], true);

			if (!$isNet || !$addr) {
				$result[$id] = ['checked' => false, 'reason' => '本机设备由收银端检测'];
				continue;
			}

			$t0     = microtime(true);
			$online = $this->tcpProbe($addr[0], $addr[1], 2.0);
			$ms     = (int)round((microtime(true) - $t0) * 1000);

			if ($online) {
				$db->createCommand(
					"UPDATE tbl_printers
					    SET status = '在线', status_detail = '', offline_minutes = 0,
					        last_online_at = :n, last_check_at = :n
					  WHERE id = :i",
					[':n' => $now, ':i' => $id])->execute();
			} else {
				// 离线时长：从「最近一次在线时刻」起算
				$db->createCommand(
					"UPDATE tbl_printers
					    SET status = '离线',
					        status_detail = '网络不可达',
					        offline_minutes = CASE
					            WHEN last_online_at IS NULL THEN offline_minutes
					            ELSE TIMESTAMPDIFF(MINUTE, last_online_at, :n) END,
					        last_check_at = :n
					  WHERE id = :i",
					[':n' => $now, ':i' => $id])->execute();
			}

			$result[$id] = [
				'checked' => true,
				'online'  => $online,
				'ms'      => $ms,
				'address' => $addr[0] . ':' . $addr[1],
			];
		}

		return [
			'code'    => 200,
			'data'    => [
				'checked'   => $result,
				'list'      => $this->printerRows($shop),
				'checkedAt' => $now,
			],
			'message' => '检测完成',
		];
	}

	/**
	 * 新增 / 修改打印机配置
	 * POST JSON: { id?, name, type, connection, address?, localName?, paperSpec?, extra?, isDefault?, enabled?, operatorNo? }
	 * 路由：tblgoods/printer-save
	 */
	public function actionPrinterSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

		$db   = \Yii::$app->db;
		$shop = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id   = (int)($data['id'] ?? 0);

		$name = trim((string)($data['name'] ?? ''));
		if ($name === '') {
			return ['code' => 400, 'message' => '请填写设备名称'];
		}

		$type = trim((string)($data['type'] ?? '小票机'));
		if (!in_array($type, self::PRINTER_TYPES, true)) $type = '小票机';

		$conn = trim((string)($data['connection'] ?? 'USB'));
		if (!in_array($conn, self::PRINTER_CONNS, true)) $conn = 'USB';

		$address   = trim((string)($data['address'] ?? ''));
		$localName = trim((string)($data['localName'] ?? ''));

		if ($conn === '网口') {
			if (!$this->parseNetAddress($address)) {
				return ['code' => 400, 'message' => '网口设备请填写合法的 IP 或 IP:端口（如 192.168.1.143:9100）'];
			}
			if (strpos($address, ':') === false) $address .= ':9100';
			$localName = '';
		} elseif ($conn === 'USB') {
			if ($localName === '') {
				return ['code' => 400, 'message' => 'USB 设备请选择对应的本机打印机'];
			}
			$address = '';
		} else { // 蓝牙
			if ($address === '') {
				return ['code' => 400, 'message' => '蓝牙设备请填写设备地址（MAC）'];
			}
			$localName = '';
		}

		$fields = [
			'name'       => mb_substr($name, 0, 50),
			'type'       => $type,
			'connection' => $conn,
			'address'    => mb_substr($address, 0, 100),
			'local_name' => mb_substr($localName, 0, 120),
			'paper_spec' => mb_substr(trim((string)($data['paperSpec'] ?? '')), 0, 30),
			'extra'      => mb_substr(trim((string)($data['extra'] ?? '')), 0, 100),
			'enabled'    => !empty($data['enabled']) ? 1 : 0,
			'is_default' => !empty($data['isDefault']) ? 1 : 0,
			'shop_code'  => $shop,
		];
		if ($fields['enabled'] !== 1) $fields['is_default'] = 0;   // 停用的设备不能是默认

		if ($id > 0) {
			$exist = $db->createCommand('SELECT id FROM tbl_printers WHERE id = :i AND shop_code = :c',
				[':i' => $id, ':c' => $shop])->queryScalar();
			if (!$exist) {
				return ['code' => 404, 'message' => '设备不存在或不属于本店'];
			}
			$db->createCommand()->update('tbl_printers', $fields, ['id' => $id])->execute();
			$act = '修改打印机';
		} else {
			$fields['status']      = '未知';
			$fields['prints_date'] = date('Y-m-d');
			$db->createCommand()->insert('tbl_printers', $fields)->execute();
			$id  = (int)$db->getLastInsertID();
			$act = '新增打印机';
		}

		// 默认设备唯一
		if ((int)$fields['is_default'] === 1) {
			$db->createCommand('UPDATE tbl_printers SET is_default = 0 WHERE shop_code = :c AND id <> :i',
				[':c' => $shop, ':i' => $id])->execute();
		}
		$this->ensureShopDefaultPrinter($shop);

		$logTarget = $fields['type'] . ' · ' . $fields['connection']
			. ($fields['address'] !== '' ? ' ' . $fields['address'] : '')
			. ($fields['local_name'] !== '' ? ' ' . $fields['local_name'] : '');
		$this->writeOpLog((string)($data['operatorNo'] ?? ''), $act, $name, $logTarget);

		return [
			'code'    => 200,
			'data'    => ['id' => $id, 'list' => $this->printerRows($shop)],
			'message' => $act . '成功',
		];
	}

	/** 确保本店至少有一台默认设备 */
	private function ensureShopDefaultPrinter($shop)
	{
		$db  = \Yii::$app->db;
		$has = (int)$db->createCommand('SELECT COUNT(*) FROM tbl_printers WHERE shop_code = :c AND is_default = 1 AND enabled = 1',
			[':c' => $shop])->queryScalar();
		if ($has > 0) return;
		$first = $db->createCommand('SELECT id FROM tbl_printers WHERE shop_code = :c AND enabled = 1 ORDER BY id ASC LIMIT 1',
			[':c' => $shop])->queryScalar();
		if ($first) {
			$db->createCommand('UPDATE tbl_printers SET is_default = 1 WHERE id = :i', [':i' => $first])->execute();
		}
	}

	/**
	 * 删除打印机
	 * POST JSON: { id, operatorNo? }
	 * 路由：tblgoods/printer-delete
	 */
	public function actionPrinterDelete()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

		$db   = \Yii::$app->db;
		$shop = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id   = (int)($data['id'] ?? 0);

		$row = $db->createCommand('SELECT id, name FROM tbl_printers WHERE id = :i AND shop_code = :c',
			[':i' => $id, ':c' => $shop])->queryOne();
		if (!$row) {
			return ['code' => 404, 'message' => '设备不存在或不属于本店'];
		}

		$db->createCommand()->delete('tbl_printers', ['id' => $id])->execute();
		$this->ensureShopDefaultPrinter($shop);

		$this->writeOpLog((string)($data['operatorNo'] ?? ''), '删除打印机', (string)$row['name'], '设备已移除');

		return [
			'code'    => 200,
			'data'    => ['list' => $this->printerRows($shop)],
			'message' => '已删除「' . $row['name'] . '」',
		];
	}

	/**
	 * 启用 / 停用打印机
	 * POST JSON: { id, enabled, operatorNo? }
	 * 路由：tblgoods/printer-toggle
	 */
	public function actionPrinterToggle()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

		$db   = \Yii::$app->db;
		$shop = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id   = (int)($data['id'] ?? 0);
		$on   = !empty($data['enabled']);

		$row = $db->createCommand('SELECT id, name FROM tbl_printers WHERE id = :i AND shop_code = :c',
			[':i' => $id, ':c' => $shop])->queryOne();
		if (!$row) {
			return ['code' => 404, 'message' => '设备不存在或不属于本店'];
		}

		$upd = ['enabled' => $on ? 1 : 0];
		if (!$on) {
			$upd['is_default'] = 0;
			$upd['status']     = '停用';
		}
		$db->createCommand()->update('tbl_printers', $upd, ['id' => $id])->execute();
		$this->ensureShopDefaultPrinter($shop);

		$act = $on ? '启用打印机' : '停用打印机';
		$this->writeOpLog((string)($data['operatorNo'] ?? ''), $act, (string)$row['name'], '');

		return [
			'code'    => 200,
			'data'    => ['list' => $this->printerRows($shop)],
			'message' => $act . '成功',
		];
	}

	/**
	 * 设为默认打印机
	 * POST JSON: { id, operatorNo? }
	 * 路由：tblgoods/printer-set-default
	 */
	public function actionPrinterSetDefault()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

		$db   = \Yii::$app->db;
		$shop = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id   = (int)($data['id'] ?? 0);

		$row = $db->createCommand('SELECT id, name, enabled FROM tbl_printers WHERE id = :i AND shop_code = :c',
			[':i' => $id, ':c' => $shop])->queryOne();
		if (!$row) {
			return ['code' => 404, 'message' => '设备不存在或不属于本店'];
		}
		if ((int)$row['enabled'] !== 1) {
			return ['code' => 400, 'message' => '设备已停用，不能设为默认'];
		}

		$db->createCommand('UPDATE tbl_printers SET is_default = 0 WHERE shop_code = :c', [':c' => $shop])->execute();
		$db->createCommand('UPDATE tbl_printers SET is_default = 1 WHERE id = :i', [':i' => $id])->execute();

		$this->writeOpLog((string)($data['operatorNo'] ?? ''), '设置默认打印机', (string)$row['name'], '');

		return [
			'code'    => 200,
			'data'    => ['list' => $this->printerRows($shop)],
			'message' => '已把「' . $row['name'] . '」设为默认',
		];
	}

	/**
	 * 网口打印机测试页（真实出纸）
	 * POST JSON: { id, operatorNo? }
	 * 路由：tblgoods/printer-test
	 */
	public function actionPrinterTest()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

		$db   = \Yii::$app->db;
		$shop = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id   = (int)($data['id'] ?? 0);

		$p = $db->createCommand('SELECT * FROM tbl_printers WHERE id = :i AND shop_code = :c',
			[':i' => $id, ':c' => $shop])->queryOne();
		if (!$p) {
			return ['code' => 404, 'message' => '设备不存在或不属于本店'];
		}
		if ((int)$p['enabled'] !== 1) {
			return ['code' => 400, 'message' => '设备已停用，请先启用再测试'];
		}
		$addr = $this->parseNetAddress($p['address']);
		if (!$addr) {
			return ['code' => 400, 'message' => '该设备不是网口设备，本机打印机请在收银端直接测试'];
		}

		$now      = date('Y-m-d H:i:s');
		$shopName = (string)$db->createCommand('SELECT shop_name FROM tbl_sys_shop_info WHERE shop_code = :c LIMIT 1',
			[':c' => $shop])->queryScalar();
		if ($shopName === '') $shopName = $shop;

		$body = $this->printerTestBody($shopName, $p, $addr[0] . ':' . $addr[1]);
		$err  = '';
		if (!$this->sendToNetPrinter($addr[0], $addr[1], $this->buildEscPosReceipt($body), $err)) {
			$db->createCommand(
				"UPDATE tbl_printers SET status='离线', status_detail=:d, last_check_at=:n WHERE id=:i",
				[':d' => mb_substr($err, 0, 50), ':n' => $now, ':i' => $id])->execute();
			return [
				'code'    => 500,
				'message' => '打印失败：' . $err,
				'data'    => ['list' => $this->printerRows($shop)],
			];
		}

		$db->createCommand(
			"UPDATE tbl_printers
			    SET status='在线', status_detail='', offline_minutes=0,
			        last_online_at=:n, last_check_at=:n,
			        today_prints = CASE WHEN prints_date = :d THEN today_prints + 1 ELSE 1 END,
			        prints_date  = :d
			  WHERE id = :i",
			[':n' => $now, ':d' => date('Y-m-d'), ':i' => $id])->execute();

		$this->writeOpLog((string)($data['operatorNo'] ?? ''), '打印测试页', (string)$p['name'],
			$addr[0] . ':' . $addr[1], '', '收银台');

		return [
			'code'    => 200,
			'data'    => ['list' => $this->printerRows($shop)],
			'message' => '测试页已发送到 ' . $p['name'],
		];
	}

	/**
	 * 打印计数 +1（收银端用本机驱动打完一张后回调，保证「今日打印」是真实数字）
	 * POST JSON: { id }
	 * 路由：tblgoods/printer-count
	 */
	public function actionPrinterCount()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

		$db   = \Yii::$app->db;
		$shop = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id   = (int)($data['id'] ?? 0);
		if ($id <= 0) {
			return ['code' => 400, 'message' => '缺少设备 id'];
		}

		$db->createCommand(
			"UPDATE tbl_printers
			    SET today_prints = CASE WHEN prints_date = :d THEN today_prints + 1 ELSE 1 END,
			        prints_date  = :d
			  WHERE id = :i AND shop_code = :c",
			[':d' => date('Y-m-d'), ':i' => $id, ':c' => $shop])->execute();

		$n = (int)$db->createCommand('SELECT today_prints FROM tbl_printers WHERE id = :i', [':i' => $id])->queryScalar();
		return ['code' => 200, 'data' => ['todayPrints' => $n]];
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

	/** 测试页票面（纯文本行，复用 ESC/POS 渲染） */
	private function printerTestBody($shopName, $printer, $address)
	{
		$COL = self::RECEIPT_COLS;
		$hr  = str_repeat('-', $COL);
		$body = [
			['t' => '打印机测试页', 'a' => 'c', 'big' => true],
			['t' => $shopName, 'a' => 'c', 'big' => false],
			['t' => $hr, 'a' => 'l', 'big' => false],
			['t' => '设备名称：' . (string)$printer['name'], 'a' => 'l', 'big' => false],
			['t' => '设备类型：' . (string)$printer['type'], 'a' => 'l', 'big' => false],
			['t' => '连接方式：' . (string)$printer['connection'], 'a' => 'l', 'big' => false],
			['t' => '通信地址：' . $address, 'a' => 'l', 'big' => false],
			['t' => $hr, 'a' => 'l', 'big' => false],
			['t' => '打印时间：' . date('Y-m-d H:i:s'), 'a' => 'l', 'big' => false],
			['t' => '本页由收银系统「打印机管理」发出', 'a' => 'l', 'big' => false],
			['t' => $hr, 'a' => 'l', 'big' => false],
			['t' => '如果您能看到这张小票，', 'a' => 'l', 'big' => false],
			['t' => '说明该打印机连接与走纸均正常。', 'a' => 'l', 'big' => false],
			['t' => '', 'a' => 'l', 'big' => false],
			['t' => '立收富 · 收银系统', 'a' => 'c', 'big' => false],
		];
		return $body;
	}

	
	// ============================================================
	// 沽清管理（设计稿 14）：soldout-list / soldout-toggle /
	//   soldout-restore-all / soldout-all / soldout-by-qty
	// 语义与库存模块一致：人工沽清 soldout_auto=0（补货不自动恢复），
	//   库存卖空自动估清 soldout_auto=1（补货自动恢复）。
	// ============================================================

	/** 「剩余不足」阈值（设计稿固定 3 份） */
	const SOLDOUT_LOW_QTY = 3;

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
		$day = date('Ymd');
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

		$page = max(1, (int)($data['page'] ?? 1));
		$pageSize = min(100, max(1, (int)($data['pageSize'] ?? 10)));
		$keyword = preg_replace('/\s+/', '', trim((string)($data['keyword'] ?? '')));
		$status = trim((string)($data['status'] ?? ''));   // ''=全部 | 待核销 | 已核销 | 已退

		$where = ['shop_code = :c'];
		$params = [':c' => $shopCode];
		if ($keyword !== '') {
			$where[] = '(customer_name LIKE :kw OR phone LIKE :kw OR deposit_no LIKE :kw OR event_type LIKE :kw OR table_no LIKE :kw)';
			$params[':kw'] = '%' . $keyword . '%';
		}
		if (in_array($status, ['待核销', '已核销', '已退'], true)) {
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
			  ORDER BY book_date DESC, book_time DESC, id DESC LIMIT $offset, $pageSize",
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
				'meal'          => $r['meal'],
				'keepMode'      => (string)$r['keep_mode'],
				'depositAmount' => round((float)$r['deposit_amount'], 2),
				'payMethod'     => (string)$r['pay_method'],
				'remark'        => (string)$r['remark'],
				'status'        => $r['status'],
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
			        SUM(status='已退') AS refundedCnt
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

		$date = trim((string)($data['date'] ?? date('Y-m-d')));
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = date('Y-m-d');
		$meal = trim((string)($data['meal'] ?? '晚餐'));
		if (!in_array($meal, ['午餐', '晚餐'], true)) $meal = '晚餐';
		$isToday = ($date === date('Y-m-d'));

		$tables = $db->createCommand(
			"SELECT Id, TableNo, Area, People, TableType, Bookable, Status, OrderId
			   FROM tbl_tables WHERE shop_code = :c AND Enabled = 1 ORDER BY Area ASC, TableNo ASC",
			[':c' => $shopCode])->queryAll();

		// 该日期+餐段的在订预订（待核销）
		$resv = [];
		foreach ($db->createCommand(
			"SELECT id, deposit_no, customer_name, phone, table_id, table_no, guest_count, book_time, deposit_amount
			   FROM tbl_reservations WHERE shop_code = :c AND book_date = :d AND meal = :m AND status = '待核销'",
			[':c' => $shopCode, ':d' => $date, ':m' => $meal])->queryAll() as $r) {
			$resv[(int)$r['table_id']] = $r;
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
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$shopCode = $this->currentShopCode();

		$name = trim((string)($data['customerName'] ?? ''));
		$phone = preg_replace('/[\s\-]/', '', trim((string)($data['phone'] ?? '')));
		$eventType = mb_substr(trim((string)($data['eventType'] ?? '')), 0, 50);
		$tableId = (int)($data['tableId'] ?? 0);
		$guests = max(0, (int)($data['guestCount'] ?? 0));
		$bookDate = trim((string)($data['bookDate'] ?? ''));
		$bookTime = trim((string)($data['bookTime'] ?? ''));
		$meal = in_array(($data['meal'] ?? ''), ['午餐', '晚餐'], true) ? $data['meal'] : '晚餐';
		$keepMode = trim((string)($data['keepMode'] ?? ''));
		$depositAmount = round((float)($data['depositAmount'] ?? 0), 2);
		$payMethod = trim((string)($data['payMethod'] ?? ''));
		$remark = mb_substr(trim((string)($data['remark'] ?? '')), 0, 200);
		$opNo = trim((string)($data['operatorNo'] ?? ''));
		$opName = trim((string)($data['operatorName'] ?? ''));
		$device = trim((string)($data['device'] ?? ''));

		if ($name === '') return $this->bossFail('请填写客户姓名');
		if ($phone === '') return $this->bossFail('请填写联系电话');
		if ($bookDate === '' || !strtotime($bookDate)) return $this->bossFail('请选择到店日期');
		if ($bookTime === '' || !preg_match('/^\d{2}:\d{2}$/', $bookTime)) return $this->bossFail('请选择到店时间');
		if ($depositAmount < 0) return $this->bossFail('定金金额不正确');
		if ($depositAmount > 0 && $payMethod === '') return $this->bossFail('收取定金必须选择支付方式');

		// 桌台校验（本店、启用）
		$table = $db->createCommand(
			"SELECT Id, TableNo, Area FROM tbl_tables WHERE Id = :i AND shop_code = :c AND Enabled = 1",
			[':i' => $tableId, ':c' => $shopCode])->queryOne();
		if (!$table) return $this->bossFail('请选择有效的桌台');

		// 同桌同日期同餐段只允许一张在订
		$dup = $db->createCommand(
			"SELECT id FROM tbl_reservations WHERE shop_code = :c AND table_id = :i AND book_date = :d AND meal = :m AND status = '待核销' LIMIT 1",
			[':c' => $shopCode, ':i' => $tableId, ':d' => date('Y-m-d', strtotime($bookDate)), ':m' => $meal])->queryScalar();
		if ($dup) return $this->bossFail('该桌台「' . $meal . '」时段已有预订，请换桌或换时段');

		$depositNo = $this->nextDepositNo($db, $shopCode);
		$now = date('Y-m-d H:i:s');
		$db->createCommand()->insert('tbl_reservations', [
			'shop_code' => $shopCode,
			'deposit_no' => $depositNo,
			'customer_name' => $name,
			'phone' => $phone,
			'event_type' => $eventType,
			'table_id' => (int)$table['Id'],
			'table_no' => $table['TableNo'],
			'area' => (string)$table['Area'],
			'table_count' => 1,
			'guest_count' => $guests,
			'book_date' => date('Y-m-d', strtotime($bookDate)),
			'book_time' => $bookTime,
			'meal' => $meal,
			'keep_mode' => in_array($keepMode, ['15分钟', '30分钟', '到店为止'], true) ? $keepMode : '',
			'deposit_amount' => $depositAmount,
			'pay_method' => $depositAmount > 0 ? $payMethod : '',
			'remark' => $remark,
			'status' => '待核销',
			'created_at' => $now,
			'created_by' => $opName,
		])->execute();
		$id = (int)$db->getLastInsertID();

		$this->writeOpLog($opNo,
			$depositAmount > 0 ? '收取订金' : '新增预订（仅登记）',
			$depositNo,
			$name . ' · ' . $table['TableNo'] . ' · ' . date('m-d', strtotime($bookDate)) . ' ' . $bookTime .
			($depositAmount > 0 ? ' · 定金 ¥' . number_format($depositAmount, 2) . '（' . $payMethod . '）' : ''),
			'', $device, $opName);

		return $this->bossOk([
			'id' => $id,
			'depositNo' => $depositNo,
			'customerName' => $name,
			'phone' => $phone,
			'eventType' => $eventType,
			'tableNo' => $table['TableNo'],
			'area' => (string)$table['Area'],
			'guestCount' => $guests,
			'bookDate' => date('Y-m-d', strtotime($bookDate)),
			'bookTime' => $bookTime,
			'meal' => $meal,
			'depositAmount' => $depositAmount,
			'payMethod' => $depositAmount > 0 ? $payMethod : '',
			'remark' => $remark,
		]);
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

		$row = $db->createCommand(
			"SELECT * FROM tbl_reservations WHERE id = :i AND shop_code = :c",
			[':i' => (int)($data['id'] ?? 0), ':c' => $shopCode])->queryOne();
		if (!$row) return $this->bossFail('预订单不存在');
		if ($row['status'] !== '待核销') return $this->bossFail('该预订已' . $row['status'] . '，请勿重复操作');

		$db->createCommand()->update('tbl_reservations', [
			'status' => '已核销',
			'verified_at' => date('Y-m-d H:i:s'),
			'verified_by' => $opName,
		], ['id' => (int)$row['id']])->execute();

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

		$row = $db->createCommand(
			"SELECT * FROM tbl_reservations WHERE id = :i AND shop_code = :c",
			[':i' => (int)($data['id'] ?? 0), ':c' => $shopCode])->queryOne();
		if (!$row) return $this->bossFail('预订单不存在');
		if ($row['status'] !== '待核销') return $this->bossFail('该预订已' . $row['status'] . '，请勿重复操作');

		$dest = trim((string)($data['depositDest'] ?? ''));
		$reason = mb_substr(trim((string)($data['cancelReason'] ?? '')), 0, 20);
		$cancelRemark = mb_substr(trim((string)($data['cancelRemark'] ?? '')), 0, 200);
		if ($reason === '') return $this->bossFail('请选择取消原因');
		$amount = round((float)$row['deposit_amount'], 2);
		if ($amount > 0 && !in_array($dest, ['原路退回', '转门店储值', '违约金没收'], true)) {
			return $this->bossFail('已收定金的预订必须指定定金去向');
		}

		$memberTip = '';
		if ($amount > 0 && $dest === '转门店储值') {
			// 按预订手机号找本店会员（明文精确 / 后四位兜底）
			$digits = preg_replace('/\D/', '', (string)$row['phone']);
			$m = $db->createCommand("SELECT id, name, phone, balance FROM tbl_members WHERE shop_code = :c AND phone = :p LIMIT 1",
				[':c' => $shopCode, ':p' => (string)$row['phone']])->queryOne();
			if (!$m && $digits !== (string)$row['phone']) {
				$m = $db->createCommand("SELECT id, name, phone, balance FROM tbl_members WHERE shop_code = :c AND phone = :p LIMIT 1",
					[':c' => $shopCode, ':p' => $digits])->queryOne();
			}
			if (!$m && strlen($digits) >= 4) {
				$m = $db->createCommand("SELECT id, name, phone, balance FROM tbl_members WHERE shop_code = :c AND phone LIKE :p ORDER BY id ASC LIMIT 1",
					[':c' => $shopCode, ':p' => '%' . substr($digits, -4)])->queryOne();
			}
			if (!$m) return $this->bossFail('未找到手机号 ' . $row['phone'] . ' 对应的会员，无法转门店储值');

			$db->createCommand("UPDATE tbl_members SET balance = balance + :a, updated_at = :t WHERE id = :i",
				[':a' => $amount, ':t' => date('Y-m-d H:i:s'), ':i' => (int)$m['id']])->execute();
			$db->createCommand()->insert('tbl_member_logs', [
				'member_id' => (int)$m['id'],
				'type' => '储值',
				'title' => '预订定金转储值',
				'amount' => $amount,
				'pay_method' => '订金转储值',
				'points_change' => 0,
				'status' => '已完成',
				'remark' => '预订 ' . $row['deposit_no'] . '（' . $row['table_no'] . '）取消，定金转入储值余额',
				'created_at' => date('Y-m-d H:i:s'),
			])->execute();
			$memberTip = '已转入会员「' . $m['name'] . '（' . $m['phone'] . '）」储值余额';
		}

		$db->createCommand()->update('tbl_reservations', [
			'status' => '已退',
			'deposit_dest' => $amount > 0 ? $dest : '',
			'cancel_reason' => $reason,
			'cancel_remark' => $cancelRemark,
			'canceled_at' => date('Y-m-d H:i:s'),
			'canceled_by' => $opName,
		], ['id' => (int)$row['id']])->execute();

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

	/** 取餐号规则：A=堂食 B=外带(0000号桌) C=线上，当日号段递增；下单即入队（状态=制作中） */
	private function pickupEnqueue($shopCode, $orderId, $source, $tableNo, $opName)
	{
		$db = \Yii::$app->db;
		$prefix = $source === '外带' ? 'B' : ($source === '线上' ? 'C' : 'A');
		$seq = (int)$db->createCommand(
			"SELECT COALESCE(MAX(seq),0) FROM tbl_pickups
			   WHERE shop_code = :c AND prefix = :p AND created_at >= :d0 AND created_at < :d1",
			[':c' => $shopCode, ':p' => $prefix,
			 ':d0' => date('Y-m-d 00:00:00'), ':d1' => date('Y-m-d 23:59:59')])->queryScalar() + 1;
		$db->createCommand()->insert('tbl_pickups', [
			'shop_code' => $shopCode,
			'pickup_no' => $prefix . '-' . sprintf('%03d', $seq),
			'prefix' => $prefix, 'seq' => $seq,
			'order_id' => (int)$orderId,
			'source' => $source, 'table_no' => (string)$tableNo,
			'status' => '制作中', 'created_by' => (string)$opName,
		])->execute();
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
			"SELECT * FROM tbl_pickups WHERE shop_code = :c AND status = '已叫号'
			   ORDER BY called_at DESC, id DESC LIMIT 1", $base)->queryOne();

		// 待取餐队列（每页 10 条）：已叫号优先 → 已出餐待叫号 → 制作中
		$total = (int)$db->createCommand(
			"SELECT COUNT(*) FROM tbl_pickups
			   WHERE shop_code = :c AND status IN ('制作中','待叫号','已叫号')", $base)->queryScalar();
		$pages = max(1, (int)ceil($total / $pageSize));
		if ($page > $pages) { $page = $pages; }
		$offset = ($page - 1) * $pageSize;

		$queue = [];
		foreach ($db->createCommand(
			"SELECT * FROM tbl_pickups
			   WHERE shop_code = :c AND status IN ('制作中','待叫号','已叫号')
			   ORDER BY FIELD(status,'已叫号','待叫号','制作中'), created_at ASC, id ASC
			   LIMIT $offset, $pageSize", $base)->queryAll() as $r) {
			$queue[] = $this->pickupRow($r);
		}

		// 今日概况
		$dayCond = "shop_code = :c AND created_at >= :t0";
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
	}
}
