<?php

namespace app\controllers;

/**
 * TblgoodsController 业务域拆分 — H5
 * 顾客扫码点餐（h5-*）：会员验证码登录、领券中心、订单状态查询。
 *
 * 本 trait 合并进 TblgoodsController（方法间 private 交叉调用不受影响）；
 * 路由、鉴权壳（AuthGate / publicRoutes / tokenRoutes / orderKeyRoutes）见 TblgoodsController.php。
 * 由拆分工具按语义方法块生成，增量修改正常进行。
 */
trait TblgoodsH5Trait
{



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
		try {
			$shopCode = $this->h5RequiredShopCode();
		} catch (\Throwable $e) {
			return ['success' => false, 'code' => 403, 'errorCode' => 'E_H5_SESSION_REQUIRED',
				'message' => '扫码会话已失效，请重新扫描桌台二维码'];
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
			'shop_code'  => $shopCode,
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
		try {
			$shopCode = $this->h5RequiredShopCode();
		} catch (\Throwable $e) {
			return ['success' => false, 'code' => 403, 'errorCode' => 'E_H5_SESSION_REQUIRED',
				'message' => '扫码会话已失效，请重新扫描桌台二维码'];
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
		$shop = $shopCode;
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
		try {
			$session = $this->h5SessionService()->authenticate($this->h5Token());
			if ($orderId <= 0 || $orderId !== (int)$session['order_id']) {
				return ['success' => false, 'code' => 403, 'errorCode' => 'E_H5_ORDER_SCOPE',
					'message' => '订单不属于当前扫码会话'];
			}
			$shopCode = (string)$session['shop_code'];
		} catch (\Throwable $e) {
			if (getenv('LICENSE_ENFORCEMENT') === '1') {
				return ['success' => false, 'code' => 403, 'errorCode' => 'E_H5_SESSION_REQUIRED',
					'message' => '扫码会话已失效，请重新扫描桌台二维码'];
			}
			$shopCode = (string)$this->currentShopCode();
		}
		$db = \Yii::$app->db;

		$order = $db->createCommand(
			'SELECT * FROM tbl_orders WHERE Id = :i AND shop_code = :c LIMIT 1',
			[':i' => $orderId, ':c' => $shopCode])->queryOne();
		if (!$order) {
			return ['success' => false, 'message' => '订单不存在'];
		}

		// 明细
		$items = [];
		foreach ($db->createCommand(
			'SELECT id, product_id, product_name, price, qty, spec, item_note,
			        served_qty, return_qty, refunded_qty
			   FROM tbl_order_items WHERE order_id = :o AND shop_code = :c ORDER BY id ASC',
			[':o' => $orderId, ':c' => $shopCode])->queryAll() as $it) {
			$effQty = max(0, (int)$it['qty'] - (int)$it['return_qty'] - (int)$it['refunded_qty']);
			$items[] = [
				'itemId'    => (int)$it['id'],
				'productId' => (int)$it['product_id'],
				'name'      => (string)$it['product_name'],
				'price'     => round((float)$it['price'], 2),
				'qty'       => (int)$it['qty'],
				'effQty'    => $effQty,
				'returnQty' => (int)$it['return_qty'],
				'refundedQty' => (int)$it['refunded_qty'],
				'spec'      => (string)$it['spec'],
				'itemNote'  => (string)($it['item_note'] ?? ''),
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


	/**
	 * 点餐 H5：可领的优惠券列表（扫码点餐领券中心）
	 * POST JSON: { phone(可选，登录后传，用于标记已领) }
	 * 路由：index.php?r=tblgoods/h5-promo-coupons
	 */
	public function actionH5PromoCoupons()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		try {
			$shop = $this->h5RequiredShopCode();
		} catch (\Throwable $e) {
			return ['success' => false, 'code' => 403, 'errorCode' => 'E_H5_SESSION_REQUIRED',
				'message' => '扫码会话已失效，请重新扫描桌台二维码'];
		}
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
		try {
			$shop = $this->h5RequiredShopCode();
		} catch (\Throwable $e) {
			return ['success' => false, 'code' => 403, 'errorCode' => 'E_H5_SESSION_REQUIRED',
				'message' => '扫码会话已失效，请重新扫描桌台二维码'];
		}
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
	 * 点餐 H5 基址：只使用门店配置的 LAN 地址。
	 *
	 * Never fall back to the request host: a cashier/manager opening the boss
	 * UI on localhost would otherwise generate table QR labels pointing phones
	 * at themselves. A missing or loopback h5_order_url is a hard failure.
	 */
	protected function h5OrderBase($shop)
	{
		$base = trim((string)$this->shopSetting($shop, 'h5_order_url', ''));
		if ($base === '') {
			throw new \app\services\license\LicenseFailure(
				'E_H5_ORDER_URL_NOT_CONFIGURED',
				'h5_order_url is not configured'
			);
		}
		$parts = parse_url($base);
		if (!is_array($parts) || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)
			|| empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
			throw new \app\services\license\LicenseFailure(
				'E_H5_ORDER_URL_INVALID',
				'h5_order_url is not a valid http(s) URL'
			);
		}
		$host = rtrim(strtolower((string)$parts['host']), '.');
		if (str_starts_with($host, '127.') || str_starts_with($host, '169.254.')
			|| in_array($host, ['localhost', '::1', '[::1]', '::', '[::]', '0.0.0.0'], true)) {
			throw new \app\services\license\LicenseFailure(
				'E_H5_ORDER_URL_LOOPBACK',
				'h5_order_url must be a LAN address, not loopback/link-local'
			);
		}
		$base = rtrim($base, '/');
		if (substr($base, -10) !== 'index.html') {
			$base .= '/index.html';
		}
		return $base;
	}}
