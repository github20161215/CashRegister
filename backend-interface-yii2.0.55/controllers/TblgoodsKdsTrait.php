<?php

namespace app\controllers;

use app\services\print\StallRoutingResolver;

/**
 * TblgoodsController 业务域拆分 — Kds
 * 后厨 KDS（kds-*）：设备登录/配置/出票轮询/划菜/回退/催单/退菜回执/补打。
 *
 * 本 trait 合并进 TblgoodsController（方法间 private 交叉调用不受影响）；
 * 路由、鉴权壳（AuthGate / publicRoutes / tokenRoutes / orderKeyRoutes）见 TblgoodsController.php。
 * 由拆分工具按语义方法块生成，增量修改正常进行。
 */
trait TblgoodsKdsTrait
{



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
		$returnQty = max(0, min($total, (int)($r['return_qty'] ?? 0)));
		// 剩余量必须同时扣掉已退数量：只扣 done_qty 会把部分退菜当成整票已处理，
		// 前端随后按 returned 隐藏卡片，导致未退的菜一起消失。
		$left = max(0, $total - $done - $returnQty);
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
			'leftQty'     => $left,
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
			// returned 仅表示「发生/发生过退菜」，供提示和退菜弹窗使用；
			// 是否整票退回由 fullyReturned 单独表达，禁止再用 returned 隐藏整张卡片。
			'returned'      => $returnQty > 0,
			'returnQty'     => $returnQty,
			'fullyReturned' => $left === 0,
			'lastReturnQty' => max(0, (int)($r['last_return_qty'] ?? 0)),
			'returnReason'  => (string)($r['return_reason'] ?? ''),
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
			'stagePrint' => $this->kdsStagePrintPayload($d),
			'stageRoutes' => $this->kdsStageRoutesPayload((string)$d['shop_code']),
			'templates'  => $this->kdsTemplatesPayload((string)$d['shop_code']),
		];
	}


	/** 五阶段开关出参 */
	private function kdsStagePrintPayload($d)
	{
		$cfg = $this->kdsStagePrintConfig((string)$d['shop_code']);
		return [
			'order'  => (int)($cfg['stage_order'] ?? 0) === 1,
			'prep'   => (int)($cfg['stage_prep'] ?? 1) === 1,
			'cook'   => (int)($cfg['stage_cook'] ?? 0) === 1,
			'serve'  => (int)($cfg['stage_serve'] ?? 0) === 1,
			'return' => (int)($cfg['stage_return'] ?? 1) === 1,
			'version'=> max(1, (int)($cfg['config_version'] ?? 1)),
		];
	}


	/**
	 * 门店级五阶段打印配置（下单/配菜/制作/传菜/退菜）。
	 * 无记录时返回默认值（配菜、退菜开；下单/制作/传菜关，与既有行为一致）。
	 */
	protected function kdsStagePrintConfig($shopCode, $forUpdate = false)
	{
		$db = \Yii::$app->db;
		$default = [
			'shop_code' => (string)$shopCode, 'stage_order' => 0, 'stage_prep' => 1,
			'stage_cook' => 0, 'stage_serve' => 0, 'stage_return' => 1, 'config_version' => 1,
		];
		try {
			$row = $db->createCommand(
				'SELECT * FROM kds_print_config WHERE shop_code = :c LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : ''),
				[':c' => (string)$shopCode])->queryOne();
			if ($row) return $row;
			try {
				$db->createCommand()->insert('kds_print_config', [
					'shop_code' => (string)$shopCode,
					'stage_order' => 0, 'stage_prep' => 1, 'stage_cook' => 0,
					'stage_serve' => 0, 'stage_return' => 1, 'config_version' => 1,
				])->execute();
			} catch (\Throwable $e) {
				// 并发首插冲突：忽略，下面重读
			}
			return $db->createCommand(
				'SELECT * FROM kds_print_config WHERE shop_code = :c LIMIT 1',
				[':c' => (string)$shopCode])->queryOne() ?: $default;
		} catch (\Throwable $e) {
			// 旧库尚未执行 M4 迁移：按既有默认行为返回，不阻断下单/划菜。
			return $default;
		}
	}


	/** 阶段开关 + 当前配置版本（阶段事件幂等键使用） */
	protected function kdsStageEnabled($shopCode, $stage)
	{
		$map = ['order' => 'stage_order', 'prep' => 'stage_prep', 'cook' => 'stage_cook',
			'serve' => 'stage_serve', 'return' => 'stage_return'];
		$col = $map[$stage] ?? '';
		if ($col === '') return [false, 1];
		$cfg = $this->kdsStagePrintConfig($shopCode);
		return [(int)($cfg[$col] ?? 0) === 1, max(1, (int)($cfg['config_version'] ?? 1))];
	}


	/** 阶段路由载荷（设置页） */
	private function kdsStageRoutesPayload($shopCode)
	{
		$out = [];
		foreach (\Yii::$app->db->createCommand(
			'SELECT r.id, r.stage, r.stall_id, r.printer_id, r.template_id, r.enabled, r.sort,
			        s.name AS stall_name, p.name AS printer_name, t.name AS template_name
			   FROM kds_stage_route r
			   LEFT JOIN tbl_stalls s ON s.id = r.stall_id AND s.shop_code = r.shop_code
			   LEFT JOIN tbl_printers p ON p.id = r.printer_id AND p.shop_code = r.shop_code
			   LEFT JOIN print_templates t ON t.id = r.template_id AND t.shop_code = r.shop_code
			  WHERE r.shop_code = :c
			  ORDER BY FIELD(r.stage, "order","prep","cook","serve","return"), r.sort ASC, r.id ASC',
			[':c' => (string)$shopCode])->queryAll() as $r) {
			$out[] = [
				'id' => (int)$r['id'], 'stage' => (string)$r['stage'],
				'stallId' => (int)$r['stall_id'], 'stallName' => (string)($r['stall_name'] ?? ''),
				'printerId' => (int)$r['printer_id'], 'printerName' => (string)($r['printer_name'] ?? ''),
				'templateId' => (int)$r['template_id'], 'templateName' => (string)($r['template_name'] ?? ''),
				'enabled' => (int)$r['enabled'] === 1, 'sort' => (int)$r['sort'],
			];
		}
		return $out;
	}


	/** 打印模板载荷（设置页） */
	private function kdsTemplatesPayload($shopCode)
	{
		$out = [];
		foreach (\Yii::$app->db->createCommand(
			'SELECT id, name, stage, title, subtitle, footer, enabled
			   FROM print_templates WHERE shop_code = :c ORDER BY id ASC',
			[':c' => (string)$shopCode])->queryAll() as $r) {
			$out[] = [
				'id' => (int)$r['id'], 'name' => (string)$r['name'], 'stage' => (string)$r['stage'],
				'title' => (string)$r['title'], 'subtitle' => (string)$r['subtitle'],
				'footer' => (string)$r['footer'], 'enabled' => (int)$r['enabled'] === 1,
			];
		}
		return $out;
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
		$shop = (string)$device['shop_code'];
		$db = \Yii::$app->db;
		$hasStagePrint = array_key_exists('stagePrint', $data) && is_array($data['stagePrint']);
		$hasRoutes = array_key_exists('stageRoutes', $data) && is_array($data['stageRoutes']);

		// ---- 先在事务外完成全部校验，避免「校验失败但前半段已写」 ----
		$routeRows = [];
		if ($hasRoutes) {
			try {
				$validStages = ['order', 'prep', 'cook', 'serve', 'return'];
				$validStalls = [];
				foreach ($db->createCommand('SELECT id FROM tbl_stalls WHERE shop_code = :c', [':c' => $shop])->queryColumn() as $sid) {
					$validStalls[(int)$sid] = true;
				}
				$validPrinters = [];
				foreach ($db->createCommand('SELECT id FROM tbl_printers WHERE shop_code = :c', [':c' => $shop])->queryColumn() as $pid) {
					$validPrinters[(int)$pid] = true;
				}
				$validTemplates = [];
				foreach ($db->createCommand('SELECT id FROM print_templates WHERE shop_code = :c', [':c' => $shop])->queryColumn() as $tid) {
					$validTemplates[(int)$tid] = true;
				}
				$sort = 0;
				$seen = [];
				foreach ($data['stageRoutes'] as $r) {
					if (!is_array($r)) continue;
					$stage = trim((string)($r['stage'] ?? ''));
					if (!in_array($stage, $validStages, true)) throw new \Exception('阶段参数错误：' . $stage);
					$stallId = max(0, (int)($r['stallId'] ?? 0));
					$printerId = max(0, (int)($r['printerId'] ?? 0));
					$templateId = max(0, (int)($r['templateId'] ?? 0));
					if ($stallId > 0 && !isset($validStalls[$stallId])) throw new \Exception('档口不存在或不属于本店：' . $stallId);
					if ($printerId > 0 && !isset($validPrinters[$printerId])) throw new \Exception('打印机不存在或不属于本店：' . $printerId);
					if ($templateId > 0 && !isset($validTemplates[$templateId])) throw new \Exception('打印模板不存在或不属于本店：' . $templateId);
					$uk = $stage . ':' . $stallId;
					if (isset($seen[$uk])) throw new \Exception('同一阶段/档口重复配置：' . $uk);
					$seen[$uk] = true;
					$routeRows[] = [
						'shop_code' => $shop, 'stage' => $stage, 'stall_id' => $stallId,
						'printer_id' => $printerId, 'template_id' => $templateId,
						'enabled' => array_key_exists('enabled', $r) && empty($r['enabled']) ? 0 : 1,
						'sort' => $sort++,
						'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
					];
				}
			} catch (\Throwable $e) {
				return $this->bossFail('保存阶段路由失败：' . $e->getMessage());
			}
		}

		// ---- 五阶段开关 / 阶段路由 / 设备字段同一次原子保存 ----
		$tx = $db->beginTransaction();
		try {
			if ($hasStagePrint) {
				$sp = $data['stagePrint'];
				$map = ['order' => 'stage_order', 'prep' => 'stage_prep', 'cook' => 'stage_cook',
					'serve' => 'stage_serve', 'return' => 'stage_return'];
				// 行锁读取当前配置；无记录时在同一事务内初始化，失败随事务回滚。
				$cur = $this->kdsStagePrintConfig($shop, true);
				if (!isset($cur['id'])) throw new \RuntimeException('五阶段打印配置初始化失败');
				$set = [];
				$changed = false;
				foreach ($map as $key => $col) {
					$val = !empty($sp[$key]) ? 1 : 0;
					$set[$col] = $val;
					if ((int)($cur[$col] ?? 0) !== $val) $changed = true;
				}
				$set['config_version'] = max(1, (int)($cur['config_version'] ?? 1)) + ($changed ? 1 : 0);
				$db->createCommand()->update('kds_print_config', $set, ['shop_code' => $shop])->execute();
			}
			if ($hasRoutes) {
				$db->createCommand()->delete('kds_stage_route', ['shop_code' => $shop])->execute();
				foreach ($routeRows as $row) {
					$db->createCommand()->insert('kds_stage_route', $row)->execute();
				}
			}
			if ($upd) {
				$db->createCommand()->update('tbl_kds_devices', $upd, ['id' => (int)$device['id']])->execute();
			}
			$tx->commit();
		} catch (\Throwable $e) {
			if ($tx->isActive) $tx->rollBack();
			return $this->bossFail('保存设置失败：' . $e->getMessage());
		}

		$this->writeOpLog((string)$device['logged_phone'], 'KDS 保存设置', (string)$device['name'],
			implode(',', array_keys($upd)), '', 'KDS');
		$fresh = \Yii::$app->db->createCommand(
			'SELECT * FROM tbl_kds_devices WHERE id = :i LIMIT 1', [':i' => (int)$device['id']])->queryOne();
		return $this->bossOk(['device' => $this->kdsDevicePayload($fresh)], '设置已保存');
	}


	/** KDS 打印模板列表 路由：index.php?r=tblgoods/kds-template-list */
	public function actionKdsTemplateList()
	{
		$device = $this->kdsDevice();
		if (!$device) return $this->bossFail('设备未登录或登录已过期', 401);
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		return $this->bossOk(['templates' => $this->kdsTemplatesPayload((string)$device['shop_code'])]);
	}


	/** KDS 打印模板保存（新增/编辑） 路由：index.php?r=tblgoods/kds-template-save */
	public function actionKdsTemplateSave()
	{
		$device = $this->kdsDevice();
		if (!$device) return $this->bossFail('设备未登录或登录已过期', 401);
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shop = (string)$device['shop_code'];
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id = (int)($data['id'] ?? 0);
		$name = mb_substr(trim((string)($data['name'] ?? '')), 0, 50);
		$stage = trim((string)($data['stage'] ?? ''));
		if ($name === '') return $this->bossFail('请填写模板名称');
		if ($stage !== '' && !in_array($stage, ['order', 'prep', 'cook', 'serve', 'return'], true)) {
			return $this->bossFail('模板适用阶段不正确');
		}
		$fields = [
			'name' => $name, 'stage' => $stage,
			'title' => mb_substr(trim((string)($data['title'] ?? '')), 0, 50),
			'subtitle' => mb_substr(trim((string)($data['subtitle'] ?? '')), 0, 100),
			'footer' => mb_substr(trim((string)($data['footer'] ?? '')), 0, 200),
			'enabled' => array_key_exists('enabled', $data) && empty($data['enabled']) ? 0 : 1,
			'updated_at' => date('Y-m-d H:i:s'),
		];
		$dup = $db->createCommand(
			'SELECT id FROM print_templates WHERE shop_code = :c AND name = :n AND id <> :i LIMIT 1',
			[':c' => $shop, ':n' => $name, ':i' => $id])->queryScalar();
		if ($dup) return $this->bossFail('模板名称已存在');
		if ($id > 0) {
			$exist = $db->createCommand('SELECT id FROM print_templates WHERE id = :i AND shop_code = :c',
				[':i' => $id, ':c' => $shop])->queryScalar();
			if (!$exist) return $this->bossFail('模板不存在或不属于本店');
			$db->createCommand()->update('print_templates', $fields, ['id' => $id])->execute();
		} else {
			$fields['shop_code'] = $shop;
			$fields['created_at'] = date('Y-m-d H:i:s');
			$db->createCommand()->insert('print_templates', $fields)->execute();
			$id = (int)$db->getLastInsertID();
		}
		$this->writeOpLog((string)$device['logged_phone'], 'KDS 打印模板', $name,
			($stage !== '' ? $stage . ' · ' : '') . '标题 ' . ($fields['title'] ?: '默认'), '', 'KDS');
		return $this->bossOk(['id' => $id, 'templates' => $this->kdsTemplatesPayload($shop)], '模板已保存');
	}


	/** KDS 打印模板删除 路由：index.php?r=tblgoods/kds-template-delete */
	public function actionKdsTemplateDelete()
	{
		$device = $this->kdsDevice();
		if (!$device) return $this->bossFail('设备未登录或登录已过期', 401);
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shop = (string)$device['shop_code'];
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id = (int)($data['id'] ?? 0);
		$row = $db->createCommand('SELECT id, name FROM print_templates WHERE id = :i AND shop_code = :c',
			[':i' => $id, ':c' => $shop])->queryOne();
		if (!$row) return $this->bossFail('模板不存在或不属于本店');
		$refN = (int)$db->createCommand(
			'SELECT COUNT(*) FROM kds_stage_route WHERE shop_code = :c AND template_id = :t',
			[':c' => $shop, ':t' => $id])->queryScalar();
		if ($refN > 0) return $this->bossFail('模板仍被 KDS 阶段路由引用，请先移除路由');
		$db->createCommand()->delete('print_templates', ['id' => $id, 'shop_code' => $shop])->execute();
		$this->writeOpLog((string)$device['logged_phone'], '删除打印模板', (string)$row['name'], '', 'KDS');
		return $this->bossOk(['templates' => $this->kdsTemplatesPayload($shop)], '模板已删除');
	}


	/**
	 * KDS：本店菜品名列表（设置页「不合并菜品」等选项用）。
	 * 脱敏：只回 name，不含价格/图片/成本——设置页此前误调 boss-goods-list 被鉴权拒绝。
	 * 路由：index.php?r=tblgoods/kds-goods-names
	 */
	public function actionKdsGoodsNames()
	{
		$device = $this->kdsDevice();
		if (!$device) return $this->bossFail('设备未登录或登录已过期', 401);
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$rows = \Yii::$app->db->createCommand(
			'SELECT name FROM tbl_products WHERE shop_code = :c ORDER BY category, id',
			[':c' => (string)$device['shop_code']])->queryAll();
		return $this->bossOk(['names' => array_values(array_filter(array_column($rows, 'name'), 'strlen'))]);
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
		// 注意：时间窗锚在「订单开台时间」，而加菜是后发生的事 —— 桌台开得久（超过 range_hours）时
		// 整单会滑出窗口，加菜的明细就永远不建票、后厨屏看不到。故额外兜两层：
		// ① 进行中订单只要有「尚未建票的明细」，无论开台多早都纳入（后厨确实还没看到这张单）；
		// ② 老订单只要有「窗口内的票」（即刚补建的加菜票），也必须留在列表里 —— 否则票建好后
		//    本条件①立即失效、订单掉出列表，下面的空列表提前返回会把刚显示的票全部抹掉
		//    （实测现象：加菜出票 → 刷新后消失）。
		$orders = $db->createCommand(
			"SELECT o.Id, o.OrderNo, o.TableNo, o.Status, o.Time, o.Remark, o.Dishes
			   FROM tbl_orders o
			  WHERE o.shop_code = :c
			    AND o.Status NOT IN ('已作废', '已取消', '已退款', '已退单')
			    AND o.Time REGEXP '^20[0-9]{2}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$'
			    AND ( o.Time >= :s
			          OR ( o.Status = '进行中'
			               AND EXISTS (SELECT 1 FROM tbl_order_items oi
			                            LEFT JOIN tbl_kds_tickets t ON t.item_id = oi.id
			                           WHERE oi.order_id = o.Id AND oi.shop_code = :c2 AND t.id IS NULL) )
			          OR EXISTS (SELECT 1 FROM tbl_order_items oi2
			                       JOIN tbl_kds_tickets t2 ON t2.item_id = oi2.id
			                      WHERE oi2.order_id = o.Id AND t2.shop_code = :c3 AND t2.order_time >= :s2) )
			  ORDER BY o.Time ASC",
			[':c' => $shop, ':s' => $since, ':c2' => $shop, ':c3' => $shop, ':s2' => $since])->queryAll();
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
			'SELECT id, order_id, product_id, product_name, qty, spec, item_note, return_qty, refunded_qty,
			        sku_name, spec_item_ids, addon_item_ids
			   FROM tbl_order_items WHERE shop_code = :c AND order_id IN (' . implode(',', $ph) . ')',
			$bind)->queryAll();

		// 规格 / 加料名称映射：只在本单确实用到 ID 时才查，惰性建票是后厨屏轮询的热路径
		$needSpecNames = false;
		$needAddonNames = false;
		foreach ($items as $it) {
			if (trim((string)($it['spec_item_ids'] ?? '')) !== '') $needSpecNames = true;
			if (trim((string)($it['addon_item_ids'] ?? '')) !== '') $needAddonNames = true;
		}
		$specNameMap  = $needSpecNames ? $this->specItemNameMap($shop) : [];
		$addonNameMap = $needAddonNames ? $this->addonItemNameMap($shop) : [];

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
				'SELECT id, item_id, total_qty, returned, return_qty, return_notified, item_note FROM tbl_kds_tickets
				  WHERE shop_code = :c AND item_id IN (' . implode(',', $ph2) . ')', $bind2)->queryAll() as $t) {
				$existMap[(int)$t['item_id']] = $t;
			}
		}

		// 档口路由上下文（与 PrintPlanner 共用 StallRoutingResolver）
		//    一次加载分类矩阵、单品例外与本批菜品的分类，禁止逐菜品查库（N+1）。
		//    禁止读取 tbl_products.stall_id 旧字段：KDS 与后厨制作单必须同一口径。
		$routing = StallRoutingResolver::forShop(
			$db->getMasterPdo(), $shop, array_column($items, 'product_id'));
		$stallCache = [];   // product_id => 有效档口 ID 列表（升序去重）

		// 4) 惰性建票 + 退菜/加菜同步
		foreach ($items as $it) {
			$itemId = (int)$it['id'];
			$oid = (int)$it['order_id'];
			$o = $orderMap[$oid];
			$exist = $existMap[$itemId] ?? null;
			if (!$exist) {
				$pid = (int)$it['product_id'];
				if (!isset($stallCache[$pid])) {
					$stallCache[$pid] = $routing->effectiveStalls($pid);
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
				// 票的时间 = 「进入后厨的时刻」：老订单（开台已超窗口）的加菜/补票用当前时间，
				// 否则票一出生就落在窗口外，后厨屏照样看不到。
				$tOrderTime = ((string)$o['Time'] >= $since) ? (string)$o['Time'] : date('Y-m-d H:i:s');
				// 规格 / 加料 / 做法拆开存票：后厨屏三块分区展示，加料混在规格括号里会被漏看
				$parts = $this->orderItemSpecParts((string)$it['spec'], (string)($it['spec_item_ids'] ?? ''),
					(string)($it['addon_item_ids'] ?? ''), (string)($it['sku_name'] ?? ''), $specNameMap, $addonNameMap);
				$initTotal = max(1, (int)$it['qty']);
				$initReturn = max(0, min($initTotal, (int)$it['return_qty'] + (int)($it['refunded_qty'] ?? 0)));
				$db->createCommand()->insert('tbl_kds_tickets', [
					'shop_code' => $shop, 'order_id' => $oid, 'order_no' => (string)$o['OrderNo'],
					'item_id' => $itemId, 'product_id' => $pid, 'product_name' => (string)$it['product_name'],
					'total_qty' => $initTotal, 'done_qty' => 0,
					'spec' => $parts['spec'], 'taste' => $parts['taste'], 'addon' => $parts['addon'],
					'item_note' => mb_substr((string)($it['item_note'] ?? ''), 0, 200),
					'order_remark' => mb_substr((string)$o['Remark'], 0, 200),
					'table_no' => $tableNo, 'order_type' => $orderType, 'source' => $src,
					// 兼容快照：首个有效档口；KDS 显示过滤始终按有效集合实时判定（见步骤 5）。
					'stall_id' => $stallCache[$pid] ? (int)$stallCache[$pid][0] : 0, 'state' => $firstState,
					'return_qty' => $initReturn, 'returned' => $initReturn > 0 ? 1 : 0,
					'return_notified' => 0, 'last_return_qty' => $initReturn,
					'order_time' => $tOrderTime,
				])->execute();
			} else {
				$newTotal = max(1, (int)$it['qty']);
				$oldReturn = max(0, (int)$exist['return_qty']);
				$rq = max(0, min($newTotal, (int)$it['return_qty'] + (int)($it['refunded_qty'] ?? 0)));
				$need = [];
				// 每次退菜都要同步：此前只在第一次退菜时写 return_qty，
				// 后续部分退菜永远不落票，KDS 剩余量就跟订单对不上。
				if ($rq !== $oldReturn || (bool)$exist['returned'] !== ($rq > 0)) {
					$need['return_qty'] = $rq;
					$need['returned'] = $rq > 0 ? 1 : 0;
					$need['return_notified'] = 0;
					$need['last_return_qty'] = max(0, $rq - $oldReturn);
				}
				if ($newTotal > (int)$exist['total_qty']) {
					$need['total_qty'] = $newTotal;
				}
				$note = mb_substr((string)($it['item_note'] ?? ''), 0, 200);
				if ($note !== (string)$exist['item_note']) {
					$need['item_note'] = $note;
				}
				if ($need) {
					$db->createCommand()->update('tbl_kds_tickets', $need, ['id' => (int)$exist['id']])->execute();
				}
			}
		}

		// 5) 查询全部相关票行（档口过滤在 PHP 侧按「当前有效配置」实时判定）
		//    设备未关联档口：显示全部（单机兼容）。
		//    设备已关联档口：只保留「有效档口 ∩ 设备档口」非空的票；未关联档口的菜品隐藏，
		//    不再使用 OR t.stall_id = 0 宽放，也不依赖建票时的 ticket.stall_id 快照。
		$stallFilter = [];
		foreach (explode(',', (string)$device['stalls']) as $sid) {
			$sid = (int)trim($sid);
			if ($sid > 0 && !in_array($sid, $stallFilter, true)) $stallFilter[] = $sid;
		}
		$where = 't.shop_code = :c AND t.order_time >= :s
		          AND o.Status NOT IN (\'已作废\', \'已取消\', \'已退款\', \'已退单\')';
		$bind3 = [':c' => $shop, ':s' => $since];
		// 已作废/已退单的订单可能已不在订单查询里，但历史票行还在 —— 必须按订单状态
		// 再过滤一次，否则结账后退单的票会永远留在 KDS 屏上。
		$tickets = $db->createCommand(
			"SELECT t.* FROM tbl_kds_tickets t
			   JOIN tbl_orders o ON o.Id = t.order_id
			  WHERE {$where} ORDER BY t.order_time ASC, t.id ASC", $bind3)->queryAll();
		if ($stallFilter) {
			$tickets = array_values(array_filter($tickets, function ($r) use ($routing, $stallFilter) {
				$effective = $routing->effectiveStalls((int)$r['product_id']);
				return $effective !== [] && array_intersect($stallFilter, $effective) !== [];
			}));
		}

		// counts 只统计「仍会在卡片区出现」的票：部分退菜按剩余量继续显示，
		// 整票退完且无待处理量的不再计入待配/待制作；前端顶部数字另由同一份卡片
		// 投影计算（合并卡片后会与票行数不同），此处保证接口口径不把退掉的票算回来。
		$counts = ['prep' => 0, 'cook' => 0, 'serve' => 0, 'done' => 0, 'call' => 0, 'cookFlag' => 0, 'rush' => 0, 'pack' => 0];
		$returns = [];
		$list = [];
		foreach ($tickets as $r) {
			$row = $this->kdsTicketRow($r);
			$active = !$row['fullyReturned'];
			if ($active) {
				if ($row['state'] === 'pending_prep') $counts['prep']++;
				elseif ($row['state'] === 'pending_cook') $counts['cook']++;
				elseif ($row['state'] === 'pending_serve') $counts['serve']++;
				if ($row['callFlag']) $counts['call']++;
				if ($row['cookFlag']) $counts['cookFlag']++;
				if ($row['rushFlag']) $counts['rush']++;
				if ($row['packed']) $counts['pack']++;
			}
			if ($row['state'] === 'done') $counts['done']++;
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
		$stagePrints = [];

		foreach ($items as $it) {
			$id = (int)($it['id'] ?? 0);
			$qty = (int)($it['qty'] ?? 0);
			if ($id <= 0 || $qty <= 0) continue;
			$row = $db->createCommand(
				'SELECT id, order_id, order_no, item_id, product_id, product_name, spec, addon, taste,
				        item_note, table_no, stall_id, total_qty, done_qty, return_qty, state
				   FROM tbl_kds_tickets WHERE id = :i AND shop_code = :c LIMIT 1',
				[':i' => $id, ':c' => $shop])->queryOne();
			if (!$row || $row['state'] !== $fromState) continue;
			// 可划数量 = 未退数量。已退的份数不能继续被划菜/推进环节，否则 KDS
			// 会把退掉的菜重新算成已制作，数量和订单又对不上。
			$effective = max(0, (int)$row['total_qty'] - (int)$row['return_qty']);
			if ($effective <= 0) continue;
			$newDone = min($effective, (int)$row['done_qty'] + $qty);
			$upd = ['done_qty' => $newDone];
			if ($newDone >= $effective) {
				$upd['state'] = $nextState;
				$upd['last_stage'] = $stage;
				// done_qty 是「本环节已划数量」（remaining = total_qty - done_qty），
				// 推进到下一环节时必须归零，否则下一环节剩余量 = total - total = 0，
				// 卡片会显示「×0」（客户反馈：点 3 份的菜，划菜后变成 0 份）。
				// 与 actionKdsRevert 的换状态归零保持一致。
				$upd['done_qty'] = 0;
				// B5-11：配菜完成 → 进入制作（cook）；制作完成 → 进入传菜（serve）。
				$nextPrintStage = $stage === 'prep' ? 'cook' : ($stage === 'cook' ? 'serve' : '');
				if ($nextPrintStage !== '') $stagePrints[] = [$row, $nextPrintStage, $effective];
			}
			$db->createCommand()->update('tbl_kds_tickets', $upd, ['id' => $id])->execute();
			$affected++;
		}
		if ($affected > 0) {
			$this->writeOpLog((string)$device['logged_phone'], 'KDS 划菜', (string)$device['name'],
				"环节 {$stage}，{$affected} 个菜品", '', 'KDS');
		}

		// 阶段打印：无打印机/事件写入失败都不得阻塞划菜业务。
		foreach ($stagePrints as [$ticket, $printStage, $printQty]) {
			list($on, $ver) = $this->kdsStageEnabled($shop, $printStage);
			if (!$on) continue;
			try {
				$catId = $this->kdsProductCategoryId($db, $shop, (int)$ticket['product_id']);
				$line = $this->stagePrintLine([
					'id' => (int)$ticket['item_id'],
					'product_id' => (int)$ticket['product_id'],
					'product_name' => (string)$ticket['product_name'],
					'spec' => (string)$ticket['spec'],
					'addon' => (string)$ticket['addon'],
					'taste' => (string)$ticket['taste'],
					'item_note' => (string)$ticket['item_note'],
					'price' => 0,
				], $printQty, $catId, (int)$ticket['stall_id']);
				$order = [
					'Id' => (int)$ticket['order_id'],
					'OrderNo' => (string)$ticket['order_no'],
					'TableNo' => (string)$ticket['table_no'],
				];
				$this->appendStagePrintEvent($db, $shop, $printStage, $order, [$line],
					['device' => 'KDS', 'opName' => (string)$device['name']],
					$ver, $this->stagePrintRequestId($printStage, (int)$ticket['order_id'],
						'K' . (int)$ticket['id'] . 'x' . $printQty, $ver));
			} catch (\Throwable $e) {
				\Yii::warning('KDS 阶段打印事件写入失败：' . $e->getMessage(), 'print');
			}
		}
		return $this->bossOk(['affected' => $affected, 'nextState' => $nextState], '划菜成功');
	}


	/** 菜品分类 id（KDS 阶段打印路由用，按请求缓存） */
	private function kdsProductCategoryId($db, $shop, $productId)
	{
		static $cache = [];
		$key = $shop . '|' . (int)$productId;
		if (array_key_exists($key, $cache)) return $cache[$key];
		$category = (string)$db->createCommand(
			'SELECT category FROM tbl_products WHERE id = :p AND shop_code = :c LIMIT 1',
			[':p' => (int)$productId, ':c' => $shop])->queryScalar();
		$cid = 0;
		if (trim($category) !== '') {
			$cid = (int)$db->createCommand(
				'SELECT id FROM tbl_product_categories WHERE shop_code = :c AND name = :n LIMIT 1',
				[':c' => $shop, ':n' => trim($category)])->queryScalar();
		}
		return $cache[$key] = $cid;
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
				'SELECT id, state, last_stage, total_qty, return_qty FROM tbl_kds_tickets WHERE id = :i AND shop_code = :c LIMIT 1',
				[':i' => $id, ':c' => $shop])->queryOne();
			if (!$row) continue;
			if ($row['state'] === $to) continue;
			if ((int)$row['total_qty'] - (int)$row['return_qty'] <= 0) continue;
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
		$rawBody = \Yii::$app->request->getRawBody();
		$data = json_decode($rawBody, true) ?: [];

		// R-2.5：clientActionId 必填（缺失 400 E_MISSING_ACTION_ID）
		$clientActionId = trim((string)($data['clientActionId'] ?? ''));
		if ($clientActionId === '') {
			return $this->clientActionError(400, 'E_MISSING_ACTION_ID', '缺少 clientActionId，请升级客户端后重试');
		}
		// 长度口径（C33-08/C49-01）：业务键 <id>#kds；事件键 <id>#kds#evt。
		// 事件键需拼 #kds#evt（8 字符），request_id 列宽 64 → 原始 ID 上限 56。
		if (strlen($clientActionId) > 56) {
			return $this->clientActionError(400, 'E_ACTION_ID_INVALID',
				'clientActionId 超长（KDS 端上限 56 字符：事件键需拼 #kds#evt 幂等域后缀）');
		}

		// 业务幂等三态判定（C33-01/R-2.8）：幂等域分离（C33-08）——kds-flag 业务键 =
		// <clientActionId>#kds（tbl_client_actions），rush 事件键 = <clientActionId>#kds#evt（uk_request），
		// 禁止共用，否则混合催菜的另一个子请求会被本记录吞掉。
		$payloadHash = hash('sha256', (string)$rawBody);
		$guard = $this->clientActionGuard($shop, $clientActionId . '#kds', 'kds-flag', $rawBody);
		if ($guard !== null) return $guard;

		$flag = (string)($data['flag'] ?? '');
		$on = !empty($data['on']);
		$colMap = ['call' => 'call_flag', 'cook' => 'cook_flag', 'rush' => 'rush_flag'];
		$db = \Yii::$app->db;
		$affected = 0;

		// 票号解析：KDS 屏传票号 id；收银端点餐页只有明细行号，传 itemId。
		// 两种都支持，避免为了催菜再让前端反查一次。
		$ids = [];
		foreach ((array)($data['items'] ?? []) as $it) {
			$id = (int)($it['id'] ?? 0);
			if ($id <= 0 && (int)($it['itemId'] ?? 0) > 0) {
				$id = (int)$db->createCommand(
					'SELECT id FROM tbl_kds_tickets WHERE item_id = :i AND shop_code = :c LIMIT 1',
					[':i' => (int)$it['itemId'], ':c' => $shop])->queryScalar();
			}
			if ($id > 0) $ids[] = $id;
		}

		// 标记更新 + rush 事件 + 幂等快照三者同事务（R-2.8：同动作重试只更新一次、只写一个 rush 事件；
		// 业务回滚则幂等记录随事务回滚，不留脏记录）
		$tx = $db->beginTransaction();
		try {
			if ($flag === 'none') {
				// 清除全部标记
				foreach ($ids as $id) {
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
				foreach ($ids as $id) {
					$db->createCommand()->update('tbl_kds_tickets', $upd, ['id' => $id, 'shop_code' => $shop])->execute();
					$affected++;
				}
			} else {
				$tx->rollBack();
				return $this->bossFail('标记类型错误');
			}

			// 催菜事件（WP-02）：rush 直发拆除，改走打印事件链由 Planner 出任务
			if ($flag === 'rush' && $on && $ids) {
				$ph = [];
				$pp = [':c' => $shop];
				foreach (array_values(array_unique($ids)) as $i => $id) {
					$ph[] = ':t' . $i;
					$pp[':t' . $i] = $id;
				}
				// C40-05：SELECT 带出 table_no（契约 O-06/§4：一次催菜限单笔订单，且要保留桌台号）
				$ticketRows = $db->createCommand(
					'SELECT t.id, t.order_id, t.order_no, t.item_id, t.product_id, t.product_name,
					        t.total_qty, t.spec, t.taste, t.addon, t.table_no, oi.price AS unit_price
					   FROM tbl_kds_tickets t
					   LEFT JOIN tbl_order_items oi ON oi.id = t.item_id
					  WHERE t.shop_code = :c AND t.id IN (' . implode(',', $ph) . ') ORDER BY t.id ASC', $pp)->queryAll();
				if ($ticketRows) {
					// C40-05：一次催菜只能属于同一订单——勾选票跨单时整请求 400 拒绝，
					// 禁止静默取第一行当 bizRef（KDS 开跨单合并时一张卡可能含多订单票）
					$orderIdsRush = array_values(array_unique(array_map('intval', array_column($ticketRows, 'order_id'))));
					if (count($orderIdsRush) !== 1) {
						$tx->rollBack();
						return $this->clientActionError(400, 'E_CROSS_ORDER_RUSH',
							'一次催菜只能属于同一订单，本次勾选的票跨 ' . count($orderIdsRush) . ' 个订单，请按订单分开催菜');
					}
					$first = $ticketRows[0];
					// 溯源字段服务端回填（契约 §4.1.2 / R-3.1）：催菜单同样要能按分类落档口，
					// 一次批量查 tbl_products（N+1 禁止）。
					// C40-01：P0 不读 tbl_products.stall_id 旧字段层，事件行 stallId 固定 0
					$traceOf = $this->productTraceMap($db, $shop, array_column($ticketRows, 'product_id'));
					$eventLines = [];
					foreach ($ticketRows as $t) {
						$pid = (int)$t['product_id'];
						$trace = isset($traceOf[$pid]) ? $traceOf[$pid] : ['categoryId' => 0];
						$eventLines[] = [
							'lineId' => (int)$t['item_id'],
							'productId' => $pid,
							'name' => (string)$t['product_name'],
							'spec' => (string)$t['spec'],
							'qty' => max(1, (int)$t['total_qty']),
							'stallId' => 0,
							'categoryId' => (int)$trace['categoryId'],
							'setParentLineId' => 0,
							'unitPrice' => round((float)($t['unit_price'] ?? 0), 2),
							'ticketId' => (int)$t['id'],
						];
					}
					$printEvent = [
						// 与无票 print-event（<base>#evt）分离；否则混合催菜会撞 uk_request。
						'requestId' => $clientActionId . '#kds#evt',
						'shopCode' => $shop,
						'eventType' => 'rush',
						// 契约 §4.2：sourceCode 由已认证通道决定；KDS 屏 = kds，
						// 老板助手（Bearer 令牌、非收银端）= unknown，原文保留在 device
						'sourceCode' => $device ? 'kds' : 'unknown',
						'device' => $device ? (string)$device['name'] : '老板助手',
						'bizRef' => [
							'bizType' => 'order',
							'bizNo' => (string)$first['order_no'],
							'orderId' => (int)$first['order_id'],
							// C40-05：桌台号随票带出，不再丢成空串
							'tableNo' => (string)$first['table_no'],
						],
						'lines' => $eventLines,
						'operatorName' => (string)$operator,
						'occurredAt' => date('Y-m-d H:i:s'),
					];
					$this->appendPrintEvent($db, $shop, $printEvent, $payloadHash);
				}
			}

			$flagText = ['call' => '等叫', 'cook' => '起菜', 'rush' => '催菜', 'none' => '清除标记'][$flag] ?? $flag;
			$opText = $on ? '已标记' : '已取消';
			$resp = $this->bossOk(['affected' => $affected], $opText);
			// 同事务写业务幂等快照（C33-01；快照=最终响应体）
			$this->clientActionRecord($db, $shop, $clientActionId . '#kds', 'kds-flag', $payloadHash, $resp);
			$tx->commit();

			$this->writeOpLog($operator, 'KDS ' . $flagText, (string)($data['deviceName'] ?? ''),
				$on ? '标记 ' . $affected . ' 个菜品' : '取消标记 ' . $affected . ' 个菜品', '', $device ? 'KDS' : '老板助手');
			return $resp;
		} catch (\Exception $e) {
			if ($tx && $tx->isActive) $tx->rollBack();
			// 并发首事务未提交（快照暂不可见）→ 409 让客户端退避重试（C33-01）
			if (strpos($e->getMessage(), 'E_ACTION_IN_FLIGHT') !== false) {
				return $this->clientActionError(409, 'E_ACTION_IN_FLIGHT', '请求处理中，请稍后重试');
			}
			return $this->bossFail('标记失败：' . $e->getMessage());
		}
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
				? max(0, (int)$t['total_qty'] - (int)$t['done_qty'] - (int)$t['return_qty'])     // 剩余未划且未退数量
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
				'addon'        => trim((string)$t['addon']),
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
			if ($this->dispatchNetPrint($shop, 'kds', (string)$order['OrderNo'], (int)$printer['id'], $printer['ip'], $printer['port'], $bytes, $err)) {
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

		if (!$preview && $okCount > 0 && !$this->printModeIsCloud($shop)) {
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
	 * @param array  $items     [{qty,product_name,spec,addon,note}]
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
			// 加料单独成行：后厨最容易漏的就是加料，塞在规格括号里会被一眼扫过去
			if (!empty($it['addon'])) {
				foreach ($this->wrapByWidth('  ＋加料：' . $it['addon'], $COL) as $t) {
					$body[] = ['t' => $t, 'a' => 'l', 'big' => false];
				}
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
	}}
