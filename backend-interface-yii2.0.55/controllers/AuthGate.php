<?php

namespace app\controllers;

/**
 * 接口鉴权防火墙（trait，供独立控制器复用；TblgoodsController 也使用同一套判定）。
 *
 * 三级访问控制：
 *   L0 公开白名单 publicRoutes()   —— 无需任何凭据（登录入口、顾客扫码点餐 H5 等）
 *   L2 令牌级   tokenRoutes()      —— 必须携带有效登录令牌（退款/员工/密码/配置等高危操作）
 *   L1 设备级   其余全部路由       —— 「已绑定机器码」或「有效登录令牌」二者其一
 *
 * 凭据说明：
 *   - 令牌：Authorization: Bearer <token>（或 body.token），对应 tbl_cashiers.token，
 *           收银员/店长/老板登录时签发，7 天有效；有请求即滑动续期（剩余<3天时顺延7天）。
 *   - 机器码：X-Machine-Code 请求头，必须在 tbl_device_binds 中存在且状态=正常。
 *
 * 拒绝响应统一 HTTP 200 + { success:false, code:401, message }，
 * 各端 request 层按业务码/ success 字段展示提示。
 *
 * ── 为什么不开 CSRF（enableCsrfValidation=false）─────────────────────────────
 * 本服务是纯无状态 API：凭据只经 Bearer / X-Machine-Code / X-Kds-Token 自定义
 * header 与 JSON body 传递，浏览器从不获得可自动附带的 cookie/session
 * （config/web.php 已设 user.enableSession=false，实测响应无 Set-Cookie）。
 * 经典 CSRF 依赖浏览器自动附带的跨站凭据：
 *   - 自定义 header 跨站页面无法伪造（同源策略）→ Bearer/机器码/KDS 凭据免疫；
 *   - 跨站可发 simple 表单 POST，但本接口全部 json_decode(raw body)，
 *     form 编码解析不出 JSON → 无效。
 * 因此当前无需 CSRF token。若未来引入 cookie/session 鉴权（如后台网页直接
 * 挂 session），必须同步开启 CSRF 校验——这是本注释存在的意义。
 * ────────────────────────────────────────────────────────────────────────────
 */
trait AuthGate
{
	/** L0 公开白名单（子类按需覆盖） */
	protected function publicRoutes()
	{
		return [];
	}

	/** L2 必须登录令牌（子类按需覆盖） */
	protected function tokenRoutes()
	{
		return [];
	}

	/**
	 * 只读导出路由（v1.3 §7.6）：必须 Bearer 令牌且角色 ∈ {老板,店长,管理员}；
	 * 不接受 H5 Session / KDS token / 仅绑定设备。许可证判断在 LicenseGate。
	 */
	protected function exportReadOnlyRoutes()
	{
		return [];
	}

	/**
	 * L1.5 订单凭据路由：登录令牌 / 绑定设备 / 订单凭据 orderKey 三者其一。
	 * 用于顾客匿名支付（pos-order-pay 等）——防止局域网内任意人对任意订单伪造收款。
	 * 顾客凭下单/读单时签发的 orderKey 支付自己的订单；收银端与点餐宝凭登录令牌。
	 */
	protected function orderKeyRoutes()
	{
		return [];
	}

	/**
	 * KDS 设备级路由：后厨屏凭「X-Kds-Token + X-Machine-Code(设备码)」访问，
	 * 收银端的登录令牌 / 绑定设备照常可用（见 authGate 判定顺序）。
	 * 只放打印机/档口配置这类本店设备管理接口——不放员工/资金等 L2 高危操作。
	 */
	protected function kdsDeviceRoutes()
	{
		return [];
	}

	/**
	 * 路由 → 角色权限 key 映射（B5-05）。
	 * 子类按需覆盖；未映射的路由不做角色权限判定（保持原有设备级/令牌级行为）。
	 * 只有请求携带「有效登录令牌」时才按令牌所属角色判定——绑定设备、
	 * KDS 设备令牌、顾客 H5 匿名请求不带员工身份，无法归属角色，继续走原授权路径。
	 */
	protected function routePermissionMap()
	{
		return [];
	}

	/**
	 * 当前令牌对应的员工（无效/无令牌返回 null）。
	 * 与 hasValidToken 的查询口径一致，但不做滑动续期。
	 */
	protected function requestTokenCashier()
	{
		$token = $this->requestBearerToken();
		if ($token === '') return null;
		$row = \Yii::$app->db->createCommand(
			'SELECT id, employee_no, name, role, shop_code FROM tbl_cashiers
			  WHERE token = :t AND status = :s
			    AND (token_expires_at IS NULL OR token_expires_at >= :now)
			  LIMIT 1',
			[':t' => $token, ':s' => '正常', ':now' => date('Y-m-d H:i:s')]
		)->queryOne();
		return $row ?: null;
	}

	/**
	 * 按权限 key 校验当前登录员工角色（B5-05）。
	 *
	 * 兼容口径：角色权限 JSON 里「没有这个 key」视为旧版本未配置，放行；
	 * 只有显式保存为 0 才拒绝。这样 2026-09 之前创建的角色不会因为后来新增
	 * 的权限键（checkout/export_recon 等）被整体锁死；新版老板端保存权限时
	 * 会按完整目录写入 0/1，之后就能精确控制。
	 *
	 * data_scope=all（老板）始终放行，避免误把老板本人锁在门外。
	 *
	 * @return bool true=放行；false=已输出 403
	 */
	protected function enforceRoutePermission($routeId)
	{
		$map = $this->routePermissionMap();
		$key = isset($map[$routeId]) ? (string)$map[$routeId] : '';
		if ($key === '') return true;

		$cashier = $this->requestTokenCashier();
		if (!$cashier) return true; // 设备级 / 匿名顾客：不是员工角色操作

		// B5 M1-R1：先找本门店角色，再回落全局模板
		$row = \Yii::$app->db->createCommand(
			"SELECT data_scope, permissions FROM tbl_roles
			  WHERE `name` = :n AND (shop_code = :s OR shop_code = '')
			  ORDER BY CASE WHEN shop_code = :s2 THEN 0 ELSE 1 END LIMIT 1",
			[':n' => (string)$cashier['role'], ':s' => (string)($cashier['shop_code'] ?? ''),
			 ':s2' => (string)($cashier['shop_code'] ?? '')]
		)->queryOne();
		if (!$row) return true;
		if ((string)$row['data_scope'] === 'all') return true;

		$perms = json_decode((string)($row['permissions'] ?? ''), true);
		if (!is_array($perms) || !array_key_exists($key, $perms)) {
			return true; // 旧角色未配置该权限键 → 兼容放行
		}
		if (!empty($perms[$key])) return true;

		$label = method_exists($this, 'permissionLabel') ? $this->permissionLabel($key) : $key;
		$this->denyWithStatus(403, 'E_PERMISSION_DENIED',
			'当前角色没有「' . $label . '」权限');
		return false;
	}

	public function beforeAction($action)
	{
		$res = \Yii::$app->response;
		$res->headers->set('Access-Control-Allow-Origin', '*');
		$res->headers->set('Access-Control-Allow-Headers', 'Authorization, Content-Type, X-Machine-Code, X-Device-Code, X-Kds-Token, X-H5-Session, X-Locale, X-Requested-With');
		$res->headers->set('Access-Control-Allow-Methods', 'GET, POST, PUT, DELETE, OPTIONS');

		if (\Yii::$app->request->method === 'OPTIONS') {
			$res->statusCode = 200;
			$res->format = \yii\web\Response::FORMAT_JSON;
			$res->data = ['code' => 200, 'message' => 'ok'];
			return false;
		}

		if (!$this->authGate($action->id)) {
			return false;
		}
		if (method_exists($this, 'checkLicenseGate')
			&& !$this->checkLicenseGate($action->id)) {
			return false;
		}

		return parent::beforeAction($action);
	}

	/** 鉴权判定：true=放行；false=已输出拒绝响应 */
	protected function authGate($routeId)
	{
		if (in_array($routeId, $this->publicRoutes(), true)) {
			// 公开路由携带登录令牌时也做一次滑动续期：点餐宝日常只轮询 table-list
			// （公开路由），若从不碰受保护接口，7 天后令牌静默过期，用户点「开台」
			// 才突然被踢回登录页（2026-11-17 现场反馈）。
			// 只看 Authorization 头（各端请求层统一携带），不读 body——公开路由含
			// upload-image 等文件上传，不能为取 token 去消费原始请求体。
			$header = (string)\Yii::$app->request->headers->get('Authorization', '');
			if (trim(preg_replace('/^Bearer\s+/i', '', $header)) !== '') {
				$this->hasValidToken();
			}
			return true;
		}

		// 只读导出：令牌 + 老板/店长/管理员角色。必须先于 tokenRoutes/L1 判定，
		// 否则普通员工令牌或绑定设备会绕过角色限制。
		if (in_array($routeId, $this->exportReadOnlyRoutes(), true)) {
			$token = $this->requestBearerToken();
			if ($token === '') {
				$this->denyWithStatus(401, 'E_AUTH_REQUIRED', '该操作需要老板/店长/管理员登录后才能执行');
				return false;
			}
			$row = \Yii::$app->db->createCommand(
				'SELECT role FROM tbl_cashiers WHERE token=:t AND status=:s
				   AND (token_expires_at IS NULL OR token_expires_at>=:now) LIMIT 1',
				[':t' => $token, ':s' => '正常', ':now' => date('Y-m-d H:i:s')]
			)->queryOne();
			$role = is_array($row) ? (string)($row['role'] ?? '') : '';
			if ($role === '') {
				$this->denyWithStatus(401, 'E_UNAUTHORIZED', '登录已失效，请重新登录');
				return false;
			}
			if (!in_array($role, ['老板', '店长', '管理员', 'owner', 'manager', 'admin'], true)) {
				$this->denyWithStatus(403, 'E_EXPORT_ROLE', '只读导出仅限老板/店长/管理员');
				return false;
			}
			return true;
		}

		$tokenOk = $this->hasValidToken();

		if (in_array($routeId, $this->tokenRoutes(), true)) {
			if ($tokenOk) return true;
			$this->deny('该操作需要登录后才能执行，请重新登录');
			// change-password is the recovery route: callers need a real HTTP
			// 401, not a 200 envelope with code=401. Other legacy routes keep
			// their existing 200 envelope until OFF-09 normalizes them.
			// 点餐宝结账打印状态/重打也必须是真实 401，否则 request.js 不会清理
			// 过期会话并回到登录页，成功页会停在“查询失败”。
			if (in_array($routeId, [
				'change-password', 'backup-now', 'backup-status',
				'settle-print-status', 'settle-reprint',
			], true)) {
				\Yii::$app->response->statusCode = 401;
			}
			return false;
		}

		// KDS 设备级：后厨屏设备令牌 / 登录令牌均可；都不满足时继续走 L1
		// （绑定设备的收银端保持原有放行路径，不因本层收窄）
		if (in_array($routeId, $this->kdsDeviceRoutes(), true)) {
			if ($tokenOk || $this->hasValidKdsDevice()) return true;
		}

		// L1.5 订单凭据：登录令牌 / 绑定设备 / 订单 orderKey（orderId+orderKey 必须成对匹配）
		if (in_array($routeId, $this->orderKeyRoutes(), true)) {
			if ($tokenOk || $this->hasBoundDevice()) return true;
			$body = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
			$key = trim((string)($body['orderKey'] ?? ''));
			$orderId = (int)($body['orderId'] ?? 0);
			if ($key !== '' && $orderId > 0 && $this->orderKeyMatch($key, $orderId)) {
				return true;
			}
			$this->deny('支付凭据缺失或不匹配，请从点餐页面重新进入结账');
			return false;
		}

		// L1 设备级：已绑定设备 或 有效令牌
		if ($tokenOk || $this->hasBoundDevice()) {
			return true;
		}
		// 开台/点餐是资金与桌台状态写操作，匿名或无设备请求必须真实 HTTP 401，
		// 不能沿用旧版 200 + code=401 信封（否则调用方/网关会误判为业务失败）。
		if (in_array($routeId, ['table-open', 'table-order-submit'], true)) {
			$this->denyWithStatus(401, 'E_AUTH_REQUIRED',
				'未授权的设备或会话已失效，请在本机完成登录绑定');
			return false;
		}
		$this->deny('未授权的设备或会话已失效，请在本机完成登录绑定');
		return false;
	}

	/** 请求头机器码（归一化，与收银端口径一致） */
	protected function machineCode()
	{
		$h = (string)\Yii::$app->request->headers->get('X-Machine-Code', '');
		return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $h));
	}

	/** 机器码是否已绑定且状态正常 */
	protected function hasBoundDevice()
	{
		$mc = $this->machineCode();
		if ($mc === '') return false;
		$row = \Yii::$app->db->createCommand(
			'SELECT id FROM tbl_device_binds WHERE machine_code = :m AND status = :s LIMIT 1',
			[':m' => $mc, ':s' => '正常'])->queryOne();
		return !empty($row);
	}

	/** 是否携带有效登录令牌（收银员/店长/老板同一账号表） */
	protected function hasValidToken()
	{
		$header = (string)\Yii::$app->request->headers->get('Authorization', '');
		$token = trim(preg_replace('/^Bearer\s+/i', '', $header));
		if ($token === '') {
			$body = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
			$token = trim((string)($body['token'] ?? ''));
		}
		if ($token === '') return false;
		$row = \Yii::$app->db->createCommand(
			'SELECT id, status, token_expires_at FROM tbl_cashiers WHERE token = :t LIMIT 1',
			[':t' => $token])->queryOne();
		if (!$row) return false;
		if (!empty($row['token_expires_at']) && date('Y-m-d H:i:s') > $row['token_expires_at']) return false;
		// 停用账号的令牌不得滑动续期：先判状态再续期，避免账号停用后令牌仍被
		// 公开路由（如点餐宝 table-list 轮询）不断延长寿命。
		if ((string)$row['status'] !== '正常') return false;

		// 滑动续期：剩余不足 3 天时自动顺延 7 天。
		// 门店日常使用（收银端打印轮询 3 秒/次）即视为活跃，只有连续 4 天无任何请求才会真正过期。
		// 阈值判断保证单会话最多每 4 天才写库一次，不会每请求都 UPDATE。
		if (!empty($row['token_expires_at'])
			&& strtotime($row['token_expires_at']) - time() < 86400 * 3) {
			\Yii::$app->db->createCommand(
				'UPDATE tbl_cashiers SET token_expires_at = :e WHERE id = :i AND token = :t',
				[':e' => date('Y-m-d H:i:s', time() + 86400 * 7), ':i' => $row['id'], ':t' => $token]
			)->execute();
		}

		return true;
	}

	/** 是否携带有效 KDS 设备令牌（X-Kds-Token + X-Machine-Code=tbl_kds_devices.device_code） */
	protected function hasValidKdsDevice()
	{
		$token = trim((string)\Yii::$app->request->headers->get('X-Kds-Token', ''));
		$code = trim((string)\Yii::$app->request->headers->get('X-Machine-Code', ''));
		if ($token === '' || $code === '') return false;
		$row = \Yii::$app->db->createCommand(
			'SELECT id FROM tbl_kds_devices WHERE device_code = :d AND login_token = :t AND status = 1 LIMIT 1',
			[':d' => $code, ':t' => $token])->queryOne();
		return !empty($row);
	}

	/** 订单支付凭据校验：orderKey 必须与 orderId 成对存在 */
	protected function orderKeyMatch($key, $orderId)
	{
		$row = \Yii::$app->db->createCommand(
			'SELECT order_id FROM tbl_order_keys WHERE order_key = :k AND order_id = :o LIMIT 1',
			[':k' => (string)$key, ':o' => $orderId])->queryOne();
		return !empty($row);
	}

	/**
	 * 惰性签发/读取订单凭据（下单、读单详情时调用，随响应带给顾客端）。
	 * 同一订单重复调用返回同一 key；key 为 32 位十六进制随机串，不可枚举。
	 */
	protected function orderKeyEnsure($orderId)
	{
		$orderId = (int)$orderId;
		if ($orderId <= 0) return '';
		$row = \Yii::$app->db->createCommand(
			'SELECT order_key FROM tbl_order_keys WHERE order_id = :o LIMIT 1',
			[':o' => $orderId])->queryOne();
		if ($row) return (string)$row['order_key'];
		$key = bin2hex(random_bytes(16));
		try {
			\Yii::$app->db->createCommand()->insert('tbl_order_keys', [
				'order_id' => $orderId,
				'order_key' => $key,
				'created_at' => date('Y-m-d H:i:s'),
			])->execute();
			return $key;
		} catch (\Throwable $e) {
			// 并发下唯一键冲突 → 重读
			$row = \Yii::$app->db->createCommand(
				'SELECT order_key FROM tbl_order_keys WHERE order_id = :o LIMIT 1',
				[':o' => $orderId])->queryOne();
			return $row ? (string)$row['order_key'] : '';
		}
	}

	/** Authorization: Bearer 令牌（或 body.token），与收银端口径一致 */
	protected function requestBearerToken()
	{
		$header = (string)\Yii::$app->request->headers->get('Authorization', '');
		$token = trim(preg_replace('/^Bearer\s+/i', '', $header));
		if ($token === '') {
			$body = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
			$token = trim((string)($body['token'] ?? ''));
		}
		return $token;
	}

	/** 输出带真实 HTTP 状态码的拒绝响应并终止 action（OFF-04 起的授权/导出路径） */
	protected function denyWithStatus($statusCode, $errorCode, $message)
	{
		\Yii::warning('鉴权拒绝(' . $statusCode . ' ' . $errorCode . '): ' . $message . ' route=' . (\Yii::$app->requestedRoute ?: '-'), 'auth-gate');
		$res = \Yii::$app->response;
		$res->statusCode = (int)$statusCode;
		$res->format = \yii\web\Response::FORMAT_JSON;
		$res->data = [
			'success' => false,
			'code' => (int)$statusCode,
			'errorCode' => (string)$errorCode,
			'message' => $message,
		];
	}

	/** 输出统一拒绝响应并终止 action */
	protected function deny($message)
	{
		\Yii::warning('鉴权拒绝: ' . $message . ' route=' . (\Yii::$app->requestedRoute ?: '-'), 'auth-gate');
		$res = \Yii::$app->response;
		$res->statusCode = 200;
		$res->format = \yii\web\Response::FORMAT_JSON;
		$res->data = ['success' => false, 'code' => 401, 'message' => $message];
	}
}
