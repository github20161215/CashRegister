<?php

namespace app\controllers;

/**
 * TblgoodsController 业务域拆分 — Printer
 * 打印机与档口（printer-* / stall-*）：网络打印机增删改测、档口绑定打印机、出单配置。
 *
 * 本 trait 合并进 TblgoodsController（方法间 private 交叉调用不受影响）；
 * 路由、鉴权壳（AuthGate / publicRoutes / tokenRoutes / orderKeyRoutes）见 TblgoodsController.php。
 * 由拆分工具按语义方法块生成，增量修改正常进行。
 */
trait TblgoodsPrinterTrait
{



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
		// cloud 模式：探测由打印代理 ack 回报，后端不再直连
		if ($this->printModeIsCloud($shopCode)) {
			return $this->bossOk($this->stallListPayload($db, $shopCode));
		}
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
				if ($this->dispatchNetPrint($shopCode, 'kitchen', (string)$order['OrderNo'], (int)$s['printer_id'], $addr[0], $addr[1], $this->buildEscPosReceipt($body), $err)) {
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
		// cloud 模式：探测由打印代理 ack 回报，直接返回当前缓存状态
		if ($this->printModeIsCloud($shop)) {
			return [
				'code'    => 200,
				'data'    => [
					'list'      => $this->printerRows($shop),
					'checkedAt' => date('Y-m-d H:i:s'),
				],
				'message' => '云模式：打印机状态由代理探测',
			];
		}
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
		$isCloud = $this->printModeIsCloud($shop);
		if (!$this->dispatchNetPrint($shop, 'test', (string)$p['name'], $id, $addr[0], $addr[1], $this->buildEscPosReceipt($body), $err)) {
			if (!$isCloud) {
				$db->createCommand(
					"UPDATE tbl_printers SET status='离线', status_detail=:d, last_check_at=:n WHERE id=:i",
					[':d' => mb_substr($err, 0, 50), ':n' => $now, ':i' => $id])->execute();
			}
			return [
				'code'    => 500,
				'message' => $isCloud ? '打印任务入队失败：' . $err : '打印失败：' . $err,
				'data'    => ['list' => $this->printerRows($shop)],
			];
		}

		// cloud 模式：已入队，不更新打印机和计数（由 ack 回传时处理）
		if ($isCloud) {
			return [
				'code'    => 200,
				'data'    => ['list' => $this->printerRows($shop)],
				'message' => '测试页已下发到打印队列，约3秒内出纸',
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
	}}
