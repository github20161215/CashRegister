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

	/** 档口↔打印机映射：[stall_id=>[printerId..]] */
	private function stallPrinterMapLoad($db, $shopCode)
	{
		$out = [];
		foreach ($db->createCommand(
			'SELECT stall_id, printer_id FROM stall_printer_map WHERE shop_code = :c ORDER BY printer_id ASC',
			[':c' => $shopCode])->queryAll() as $r) {
			$out[(int)$r['stall_id']][] = (int)$r['printer_id'];
		}
		return $out;
	}


	/** 打印机↔档口映射：[printer_id=>[stallId..]] */
	private function printerStallMapLoad($db, $shopCode)
	{
		$out = [];
		foreach ($db->createCommand(
			'SELECT printer_id, stall_id FROM stall_printer_map WHERE shop_code = :c ORDER BY stall_id ASC',
			[':c' => $shopCode])->queryAll() as $r) {
			$out[(int)$r['printer_id']][] = (int)$r['stall_id'];
		}
		return $out;
	}


	/**
	 * 按多对多映射回写档口的「主打印机」兼容列（tbl_stalls.printer_id/printer_no）。
	 * 主打印机 = 映射中 id 最小的打印机；无映射则回到未绑定。
	 */
	private function syncStallPrimaryPrinter($db, $shopCode, $stallId)
	{
		$stallId = (int)$stallId;
		if ($stallId <= 0) return;
		$pid = (int)$db->createCommand(
			'SELECT MIN(printer_id) FROM stall_printer_map WHERE shop_code = :c AND stall_id = :s',
			[':c' => $shopCode, ':s' => $stallId])->queryScalar();
		if ($pid > 0) {
			$p = $db->createCommand(
				'SELECT name, enabled, status FROM tbl_printers WHERE id = :i AND shop_code = :c',
				[':i' => $pid, ':c' => $shopCode])->queryOne();
			if ($p) {
				$db->createCommand()->update('tbl_stalls', [
					'printer_id'     => $pid,
					'printer_no'     => (string)$p['name'],
					'printer_status' => (int)$p['enabled'] === 1 ? '在线' : '未绑定',
					'updated_at'     => date('Y-m-d H:i:s'),
				], ['id' => $stallId, 'shop_code' => $shopCode])->execute();
				return;
			}
		}
		$db->createCommand()->update('tbl_stalls', [
			'printer_id'     => 0,
			'printer_no'     => null,
			'printer_status' => '未绑定',
			'updated_at'     => date('Y-m-d H:i:s'),
		], ['id' => $stallId, 'shop_code' => $shopCode])->execute();
	}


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


	/** 票据类型归一化：只认「制作单 / 客单」，逗号拼接；空则回「制作单」 */
	private function stallNormalizeTicketTypes($raw)
	{
		$in = is_array($raw) ? $raw : explode(',', (string)$raw);
		$out = [];
		foreach ($in as $t) {
			$t = trim((string)$t);
			if (($t === '制作单' || $t === '客单') && !in_array($t, $out, true)) $out[] = $t;
		}
		if (!$out) $out[] = '制作单';
		return implode(',', $out);
	}


	/** 生效桌台区域归一化：只保留本店真实存在的区域；全部无效/为空 = 不限区域 */
	private function stallNormalizeAreas($db, $shopCode, $raw)
	{
		$in = is_array($raw) ? $raw : explode(',', (string)$raw);
		$valid = [];
		foreach ($db->createCommand(
			"SELECT DISTINCT Area FROM tbl_tables WHERE shop_code = :c AND Area IS NOT NULL AND Area <> ''",
			[':c' => $shopCode])->queryColumn() as $a) {
			$valid[trim((string)$a)] = true;
		}
		$out = [];
		foreach ($in as $a) {
			$a = trim((string)$a);
			if ($a !== '' && isset($valid[$a]) && !in_array($a, $out, true)) $out[] = $a;
		}
		return implode(',', $out);
	}


	/** 本店桌台区域清单（档口「生效区域」多选的数据源） */
	private function shopAreaList($db, $shopCode)
	{
		$out = [];
		foreach ($db->createCommand(
			"SELECT Area, COUNT(*) n FROM tbl_tables
			  WHERE shop_code = :c AND Area IS NOT NULL AND Area <> ''
			  GROUP BY Area ORDER BY Area ASC", [':c' => $shopCode])->queryAll() as $r) {
			$out[] = ['name' => (string)$r['Area'], 'tableCount' => (int)$r['n']];
		}
		return $out;
	}


	/** 档口列表载荷（列表/保存/开关/重连共用） */
	private function stallListPayload($db, $shopCode)
	{
		list($byStall, $byCat) = $this->stallMapLoad($db, $shopCode);
		$stallPrinters = $this->stallPrinterMapLoad($db, $shopCode);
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
				'printerIds' => $stallPrinters[$sid] ?? ((int)$s['printer_id'] > 0 ? [(int)$s['printer_id']] : []),
				'printers' => array_values(array_map(function ($pid) use ($printers) {
					return ['id' => (int)$pid, 'name' => isset($printers[(int)$pid]) ? (string)$printers[(int)$pid]['name'] : ''];
				}, $stallPrinters[$sid] ?? ((int)$s['printer_id'] > 0 ? [(int)$s['printer_id']] : []))),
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
				// 打印规则（反馈「档口管理」第 2 条）
				'ticketTypes'  => (string)($s['ticket_types'] ?? '') !== '' ? (string)$s['ticket_types'] : '制作单',
				'copies'       => max(1, (int)($s['copies'] ?? 1)),
				'areas'        => array_values(array_filter(array_map('trim', explode(',', (string)($s['areas'] ?? ''))))),
				'tplHeader'    => (string)($s['tpl_header'] ?? ''),
				'tplFooter'    => (string)($s['tpl_footer'] ?? ''),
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
			'areas' => $this->shopAreaList($db, $shopCode),   // 档口「生效桌台区域」多选源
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
		$codeVal = $code === '' ? null : $code;   // 空编号存 NULL，允许同店连续新增多个无编号档口
		$autoPrint = !empty($data['autoPrint']) ? 1 : 0;
		if ($name === '') return $this->bossFail('请填写档口名称');

		// 打印规则：票据类型 / 份数 / 生效桌台区域 / 自定义模板
		$ticketTypes = $this->stallNormalizeTicketTypes($data['ticketTypes'] ?? '制作单');
		$copies = (int)($data['copies'] ?? 1);
		if ($copies < 1) $copies = 1;
		if ($copies > 5) $copies = 5;
		$areas = $this->stallNormalizeAreas($db, $shopCode, $data['areas'] ?? '');
		$tplHeader = mb_substr(trim((string)($data['tplHeader'] ?? '')), 0, 200);
		$tplFooter = mb_substr(trim((string)($data['tplFooter'] ?? '')), 0, 200);
		$ruleFields = [
			'ticket_types' => $ticketTypes,
			'copies'       => $copies,
			'areas'        => $areas,
			'tpl_header'   => $tplHeader,
			'tpl_footer'   => $tplFooter,
		];

		// 多对多打印机：printerIds 优先；旧客户端只传 printerId 时按单台兼容。
		$replacePrinters = array_key_exists('printerIds', $data) || array_key_exists('printerId', $data);
		$rawPrinterIds = [];
		if (array_key_exists('printerIds', $data)) {
			$rawPrinterIds = is_array($data['printerIds'])
				? $data['printerIds']
				: explode(',', (string)$data['printerIds']);
		} elseif (array_key_exists('printerId', $data)) {
			$rawPrinterIds = [(int)$data['printerId']];
		}
		$validPrinters = [];
		foreach ($rawPrinterIds as $pid) {
			$pid = (int)$pid;
			if ($pid <= 0) continue;
			$p = $db->createCommand(
				'SELECT id, name, enabled FROM tbl_printers WHERE id = :i AND shop_code = :c',
				[':i' => $pid, ':c' => $shopCode])->queryOne();
			if (!$p) return $this->bossFail('绑定的打印机不存在或不属于本店');
			$validPrinters[$pid] = $p;
		}
		$legacyPrimary = (int)($data['printerId'] ?? 0);
		$primaryId = ($legacyPrimary > 0 && isset($validPrinters[$legacyPrimary]))
			? $legacyPrimary
			: (int)(array_key_first($validPrinters) ?: 0);
		$printerNo = $primaryId > 0 ? (string)$validPrinters[$primaryId]['name'] : null;
		$printerStatus = $primaryId > 0
			? ((int)$validPrinters[$primaryId]['enabled'] === 1 ? '在线' : '未绑定')
			: '未绑定';

		$tx = $db->beginTransaction();
		try {
			if ($id > 0) {
				$exist = $db->createCommand(
					'SELECT id FROM tbl_stalls WHERE id = :i AND shop_code = :c', [':i' => $id, ':c' => $shopCode])->queryScalar();
				if (!$exist) throw new \Exception('档口不存在');
				$upd = array_merge([
					'name' => $name, 'code' => $codeVal, 'auto_print' => $autoPrint,
					'updated_at' => date('Y-m-d H:i:s'),
				], $ruleFields);
				if ($replacePrinters) {
					$upd['printer_id'] = $primaryId;
					$upd['printer_no'] = $printerNo;
					$upd['printer_status'] = $printerStatus;
				}
				$db->createCommand()->update('tbl_stalls', $upd, ['id' => $id])->execute();
			} else {
				$db->createCommand()->insert('tbl_stalls', array_merge([
					'shop_code' => $shopCode, 'name' => $name, 'code' => $codeVal,
					'printer_id' => $primaryId, 'printer_no' => $printerNo,
					'auto_print' => $autoPrint, 'status' => '营业中',
					'printer_status' => $printerStatus,
					'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
				], $ruleFields))->execute();
				$id = (int)$db->getLastInsertID();
			}

			if ($replacePrinters) {
				$db->createCommand()->delete('stall_printer_map',
					['shop_code' => $shopCode, 'stall_id' => $id])->execute();
				foreach (array_keys($validPrinters) as $pid) {
					$db->createCommand()->insert('stall_printer_map', [
						'shop_code' => $shopCode, 'stall_id' => $id, 'printer_id' => (int)$pid,
						'created_at' => date('Y-m-d H:i:s'),
					])->execute();
				}
				$this->syncStallPrimaryPrinter($db, $shopCode, $id);
			}
			$tx->commit();
		} catch (\Exception $e) {
			if ($tx->isActive) $tx->rollBack();
			return $this->bossFail('保存档口失败：' . $e->getMessage());
		}

		$boundNames = array_map(static fn($p) => (string)$p['name'], array_values($validPrinters));
		$bindText = $replacePrinters ? (' · 绑定 ' . ($boundNames ? implode('、', $boundNames) : '无')) : '';
		$this->writeOpLog($data['operatorNo'] ?? '', $id > 0 ? '编辑档口' : '新增档口', $name,
			'编号 ' . ($code ?: '-') . $bindText . ' · 票据 ' . $ticketTypes . ' × ' . $copies . ' 份'
			. ($areas !== '' ? ' · 区域 ' . $areas : ' · 全区域'),
			'', $data['device'] ?? '', $data['operatorName'] ?? '');
		return $this->bossOk($this->stallListPayload($db, $shopCode));
	}


	/** 删除档口：仍被分类矩阵/单品规则/KDS 设备/阶段路由引用时拒绝 路由：tblgoods/stall-delete */
	public function actionStallDelete()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id = (int)($data['id'] ?? 0);
		$row = $db->createCommand(
			'SELECT id, name FROM tbl_stalls WHERE id = :i AND shop_code = :c',
			[':i' => $id, ':c' => $shopCode])->queryOne();
		if (!$row) return $this->bossFail('档口不存在或不属于本店');

		$refs = [];
		$catN = (int)$db->createCommand(
			'SELECT COUNT(*) FROM stall_category_map WHERE shop_code = :c AND stall_id = :s',
			[':c' => $shopCode, ':s' => $id])->queryScalar();
		if ($catN > 0) $refs[] = '分类打印项 ' . $catN . ' 条';
		$itemN = (int)$db->createCommand(
			'SELECT COUNT(*) FROM stall_item_map WHERE shop_code = :c AND stall_id = :s',
			[':c' => $shopCode, ':s' => $id])->queryScalar();
		if ($itemN > 0) $refs[] = '单品例外 ' . $itemN . ' 条';
		$kdsN = (int)$db->createCommand(
			'SELECT COUNT(*) FROM tbl_kds_devices WHERE shop_code = :c AND FIND_IN_SET(:s, stalls)',
			[':c' => $shopCode, ':s' => (string)$id])->queryScalar();
		if ($kdsN > 0) $refs[] = 'KDS 设备 ' . $kdsN . ' 台';
		$routeN = (int)$db->createCommand(
			'SELECT COUNT(*) FROM kds_stage_route WHERE shop_code = :c AND stall_id = :s',
			[':c' => $shopCode, ':s' => $id])->queryScalar();
		if ($routeN > 0) $refs[] = 'KDS 阶段路由 ' . $routeN . ' 条';
		if ($refs) {
			return $this->bossFail('档口仍被引用（' . implode('、', $refs) . '），请先解绑/移除规则后再删除');
		}

		$tx = $db->beginTransaction();
		try {
			$db->createCommand()->delete('stall_printer_map',
				['shop_code' => $shopCode, 'stall_id' => $id])->execute();
			$db->createCommand()->delete('tbl_stalls', ['id' => $id, 'shop_code' => $shopCode])->execute();
			$tx->commit();
		} catch (\Exception $e) {
			if ($tx->isActive) $tx->rollBack();
			return $this->bossFail('删除档口失败：' . $e->getMessage());
		}
		$this->writeOpLog($data['operatorNo'] ?? '', '删除档口', (string)$row['name'], '已解绑并删除',
			'重要', $data['device'] ?? '', $data['operatorName'] ?? '');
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


	/**
	 * 下单后按 分类→档口 自动出厨房单（网口直发，失败不影响下单）。
	 *
	 * 兜底规则（修「没开通 KDS 后厨不打印」）：菜品若「分类未分配档口」或
	 * 「所辖档口未绑定可用网口机」，改投本店默认网口厨打机——门店只有一台
	 * 厨打机、还没逐个档口绑定时，下单同样能出单，不再一张都打不出来。
	 * 每个菜品只会落到唯一目标，不会重复出单。
	 *
	 * @param string $device 下单来源（收银台 / 点餐宝 / H5扫码点餐…）。
	 *        手机、平板这类端没有本地小票机，客单只能由服务端出，见 $autoGuest。
	 * @param bool $guestOnly true=只出客单、不直发厨打（M2/C33-03：make/rush 迁入打印
	 *        事件链走 Planner，服务端不再直发厨打；仅保留 mobileSrc 整单客单直发，行为零改动）。
	 */
	private function stallKitchenPrint($db, $shopCode, $order, $newItems, $device = '', $guestOnly = false)
	{
		try {
			// 扫码/点餐宝客单没有本地小票机：走 guest 打印事件，由 Planner 明确路由到
			// 「本店启用且默认的小票机」。绝不能再用 kitchenFallbackTarget 的任意网口机兜底，
			// 否则客单会落到后厨 192.168.1.5:9100（本次问题 4 的根因）。
			if ($guestOnly) {
				$this->enqueueGuestPrintEvent($db, $shopCode, $order, $device);
				return;
			}
			list(, $byCat) = $this->stallMapLoad($db, $shopCode);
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

			$cidOfName = [];
			foreach ($catName as $cid2 => $nm) $cidOfName[$nm] = $cid2;

			// 本单桌台区域：档口「生效桌台区域」规则的判定依据
			$tableArea = (string)$db->createCommand(
				'SELECT Area FROM tbl_tables WHERE shop_code = :c AND TableNo = :t ORDER BY Id ASC LIMIT 1',
				[':c' => $shopCode, ':t' => (string)$order['TableNo']])->queryScalar();

			// 兜底目标：本店启用中的网口打印机（优先默认机）
			$fb = $this->kitchenFallbackTarget($db, $shopCode);

			// 归组：key = 's{档口id}' 或 '__default'；同一菜品只会进一个目标
			$jobs  = [];
			$fails = [];
			$itemRules = $this->itemStallMap($db, $shopCode);   // 单品例外：分类默认之外的差异
			foreach ($newItems as $ni) {
				// 套餐主行（product_id=0）只承载套餐价，不是菜品 → 不出制作单；
				// 套餐的菜由子菜行（真实 product_id）按各自档口正常出单
				if ((int)$ni['product_id'] <= 0) continue;
				$cat = isset($catOfProd[(int)$ni['product_id']]) ? $catOfProd[(int)$ni['product_id']] : '';
				$cid = isset($cidOfName[$cat]) ? $cidOfName[$cat] : 0;
				$sidList = ($cid && isset($byCat[$cid])) ? $byCat[$cid] : [];
				// 单品例外：先剔除 exclude，再追加 add（分类规则不动）
				$pid = (int)$ni['product_id'];
				if (isset($itemRules[$pid])) {
					$sidList = $this->applyItemStallRules($sidList, $itemRules[$pid]);
				}

				$placed = false;
				$blockedArea = false;    // 桌台区域不在该档口范围（有意排除）
				$blockedState = false;   // 档口停业 / 关了自动出单
				foreach ($sidList as $sid) {
					if (!isset($stalls[$sid])) { $blockedState = true; continue; }
					$s = $stalls[$sid];
					if (!$this->stallAreaHit($s, $tableArea)) { $blockedArea = true; continue; }
					$addr = ((string)$s['conn'] === '网口') ? $this->parseNetAddress((string)$s['addr']) : null;
					if (!$addr) continue;                                              // 未绑网口机 → 交给兜底
					$k = 's' . $sid;
					if (!isset($jobs[$k])) {
						$jobs[$k] = ['label' => (string)$s['name'], 'printer_id' => (int)$s['printer_id'],
							'stall_id' => $sid,
							'ip' => $addr[0], 'port' => $addr[1], 'items' => [],
							'copies' => max(1, min(5, (int)$s['copies'])),
							'header' => (string)$s['tpl_header'], 'footer' => (string)$s['tpl_footer'],
							'layout' => $this->ticketLayout($db, $shopCode, $sid, 'kitchen'),
							'guest' => $this->stallWantsTicket($s, '客单')];
					}
					$jobs[$k]['items'][] = $ni;
					$placed = true;
				}

				// 兜底只补「未配置」，不补「被排除」——否则档口停业 / 区域限制就形同虚设
				if (!$placed && !$blockedArea && !$blockedState && $fb) {
					$k = '__default';
					if (!isset($jobs[$k])) {
						$jobs[$k] = ['label' => $fb['name'], 'printer_id' => (int)$fb['printer_id'],
							'ip' => $fb['ip'], 'port' => $fb['port'], 'items' => [],
							'copies' => 1, 'header' => '', 'footer' => '', 'layout' => null, 'guest' => false];
					}
					$jobs[$k]['items'][] = $ni;
					$placed = true;
				}
				if (!$placed) {
					if ($blockedArea && $blockedState) $why = '档口未营业且桌台区域不在该档口范围';
					elseif ($blockedArea) $why = '桌台区域不在该档口范围';
					elseif ($blockedState) $why = '档口未营业 / 已关闭自动出单';
					elseif ($sidList) $why = '所辖档口未绑定网口厨打机';
					else $why = '菜品分类未分配档口';
					$fails[] = (string)$ni['product_name'] . '（' . $why . '）';
				}
			}

			// 全单明细：档口勾了「客单」时按整单出票（不是只出本次新加）
			$needFull = false;
			foreach ($jobs as $j) {
				if (!empty($j['guest'])) { $needFull = true; break; }
			}
			// 手机/平板端（点餐宝、扫码点餐）下单：本机没有小票机，客单只能由服务端出。
			// 收银端自己会用本机驱动打客单，这里不重复出，避免一张单两张纸。
			// 口径统一走 isMobileSource()，禁止各处重复正则（C33-03）
			$mobileSrc = $this->isMobileSource($device);
			$autoGuest = (!$needFull && $mobileSrc);
			$fullItems = ($needFull || $autoGuest) ? $db->createCommand(
				'SELECT product_name, price, qty, spec FROM tbl_order_items
				  WHERE order_id = :o AND shop_code = :c ORDER BY id ASC',
				[':o' => (int)$order['Id'], ':c' => $shopCode])->queryAll() : [];

			$okStalls = [];
			foreach ($jobs as $j) {
				$err = '';
				// M2/C33-03：厨打直发拆除（走打印事件链由 Planner 出任务）；
				// guestOnly 时档口勾了「客单」仍照旧随单出 guest 票（本段行为零改动）
				if (!$guestOnly) {
					$body = $this->kitchenTicketBody((string)$j['label'], $order, $j['items'],
						(string)$j['header'], (string)$j['footer'], $j['layout'] ?? null);
					if (!$this->dispatchNetPrint($shopCode, 'kitchen', (string)$order['OrderNo'],
						(int)$j['printer_id'], $j['ip'], $j['port'], $this->buildEscPosReceipt($body), $err, (int)$j['copies'])) {
						$fails[] = $j['label'] . '（' . $err . '）';
						continue;
					}
				}
				// 客单：另出一张「整单」小票给顾客核对（同一台网口机）
				if (!empty($j['guest']) && $fullItems) {
					$gerr = '';
					$glayout = $this->ticketLayout($db, $shopCode, (int)($j['stall_id'] ?? 0), 'guest');
					if (!$this->dispatchNetPrint($shopCode, 'guest', (string)$order['OrderNo'],
						(int)$j['printer_id'], $j['ip'], $j['port'],
						$this->buildEscPosReceipt($this->guestTicketBody((string)$j['label'], $order, $fullItems, $glayout)), $gerr, 1)) {
						$fails[] = $j['label'] . ' 客单（' . $gerr . '）';
					} else {
						$okStalls[] = $j['label'] . '（含客单）';
					}
				} else {
					$okStalls[] = (string)$j['label'];
				}
			}
			// 手机/平板端下单的整单客单：同样走前台事件，不再用后厨网口机兜底。
			if ($autoGuest && $fullItems) {
				$this->enqueueGuestPrintEvent($db, $shopCode, $order, $device);
			}
			if ($okStalls || $fails) {
				$this->writeOpLog('', '档口出单', (string)$order['TableNo'],
					'单号 ' . $order['OrderNo'] . ($okStalls ? ' → ' . implode('、', $okStalls) : '')
					. ($fails ? '；失败：' . implode('；', array_values(array_unique($fails))) : ''), '', '', '');
			}
		} catch (\Exception $e) {
			// 厨打失败不影响下单
		}
	}


	/**
	 * 扫码/点餐宝客单：落 guest 打印事件，由 PrintPlanner 路由到前台小票机。
	 * 事件写失败只记日志，不影响已经提交的订单（客单可补打）。
	 */
	private function enqueueGuestPrintEvent($db, $shopCode, $order, $device)
	{
		try {
			$items = $db->createCommand(
				'SELECT id, product_id, product_name, price, qty, spec, item_note, sku_name
				   FROM tbl_order_items WHERE order_id = :o AND shop_code = :c ORDER BY id ASC',
				[':o' => (int)$order['Id'], ':c' => (string)$shopCode])->queryAll();
			if (!$items) return;
			$traceOf = $this->productTraceMap($db, $shopCode, array_column($items, 'product_id'));
			$lines = [];
			$lineIds = [];
			foreach ($items as $it) {
				if ((int)$it['product_id'] <= 0) continue;
				$lineIds[] = (int)$it['id'];
				$pid = (int)$it['product_id'];
				$lines[] = [
					'lineId' => (int)$it['id'],
					'productId' => $pid,
					'name' => (string)$it['product_name'],
					'spec' => (string)$it['spec'],
					'itemNote' => (string)($it['item_note'] ?? ''),
					'skuName' => (string)($it['sku_name'] ?? ''),
					'qty' => max(1, (int)$it['qty']),
					'stallId' => 0,
					'categoryId' => (int)($traceOf[$pid]['categoryId'] ?? 0),
					'setParentLineId' => 0,
					'unitPrice' => round((float)$it['price'], 2),
					'price' => round((float)$it['price'], 2),
				];
			}
			if (!$lines) return;
			sort($lineIds);
			$requestId = 'evt_guest_' . sha1($shopCode . '|' . (int)$order['Id'] . '|' . implode(',', $lineIds));
			$event = [
				'requestId' => $requestId,
				'shopCode' => (string)$shopCode,
				'eventType' => 'guest',
				'sourceCode' => $this->sourceFromDevice($device),
				'device' => mb_substr((string)$device, 0, 60),
				'bizRef' => [
					'bizType' => 'order',
					'bizNo' => (string)$order['OrderNo'],
					'orderId' => (int)$order['Id'],
					'tableNo' => (string)$order['TableNo'],
				],
				'lines' => $lines,
				'operatorName' => (string)($order['Waiter'] ?? $order['Cashier'] ?? ''),
				'occurredAt' => date('Y-m-d H:i:s'),
			];
			$payloadJson = json_encode($event, JSON_UNESCAPED_UNICODE);
			$this->appendPrintEvent($db, $shopCode, $event, hash('sha256', $payloadJson));
		} catch (\Throwable $e) {
			// 唯一键=同一单已入队；其它异常留痕供排查，不阻断下单
			if (strpos($e->getMessage(), 'SQLSTATE[23000]') === false) {
				\Yii::warning('客单打印事件写入失败：' . $e->getMessage(), 'print');
			}
		}
	}


	/**
	 * 档口「生效桌台区域」判定：areas 为空或取不到区域时一律放行
	 * （取不到区域宁可多打一张，也不要静默漏单）。
	 */
	private function stallAreaHit($stallRow, $area)
	{
		$cfg = trim((string)($stallRow['areas'] ?? ''));
		if ($cfg === '') return true;
		$area = trim((string)$area);
		if ($area === '') return true;
		foreach (explode(',', $cfg) as $a) {
			if (trim($a) === $area) return true;
		}
		return false;
	}


	/** 档口「票据类型」判定：ticket_types 含该类型则为真（空值按「制作单」处理） */
	private function stallWantsTicket($stallRow, $type)
	{
		$cfg = trim((string)($stallRow['ticket_types'] ?? ''));
		if ($cfg === '') return $type === '制作单';
		foreach (explode(',', $cfg) as $t) {
			if (trim($t) === $type) return true;
		}
		return false;
	}


	/** 兜底厨打目标：本店「启用中的网口打印机」，优先默认机 → ['name','printer_id','ip','port']；无则 null */
	private function kitchenFallbackTarget($db, $shopCode)
	{
		foreach ($db->createCommand(
			"SELECT id, name, address FROM tbl_printers
			  WHERE shop_code = :c AND enabled = 1 AND connection = '网口'
			    AND address IS NOT NULL AND address <> ''
			  ORDER BY is_default DESC, id ASC", [':c' => (string)$shopCode])->queryAll() as $p) {
			$addr = $this->parseNetAddress((string)$p['address']);
			if (!$addr) continue;
			return [
				'name'       => (string)$p['name'] !== '' ? (string)$p['name'] : '默认厨打机',
				'printer_id' => (int)$p['id'],
				'ip'         => $addr[0],
				'port'       => $addr[1],
			];
		}
		return null;
	}


	// ============================================================
	// M2 打印改造（WP-02）：打印事件 Outbox + 业务幂等 + receipt_json 骨架
	// 依据：《立收富-P0编码清单-v1.3》§4（R-2.1~R-2.11）、《统一打印契约 v1.5》
	// §4.1（事件表语义）/ §6.3（receipt_json schema）/ §11（幂等口径）。
	// ============================================================

	/**
	 * 旧链路 $device 中文文本 → 契约 §4.2 sourceCode 映射：
	 * 点餐宝/平板 → waiter；H5/扫码/手机 → qr；其余（收银台等）→ pos。
	 * 映射结果写入 source_code，原文保留在 device 字段供审计。
	 */
	private function sourceFromDevice($device)
	{
		$device = (string)$device;
		if (preg_match('/点餐宝|平板|pad|Pad|PAD/u', $device)) return 'waiter';
		if (preg_match('/H5|扫码|手机|h5|H5支付/u', $device)) return 'qr';
		return 'pos';
	}


	/**
	 * POST tblgoods/print-event（WP-09 R-9.1）
	 *
	 * 供“无 KDS 票”的催菜行走事件链。客户端只提交本店 orderId 与 lineId；
	 * 商品名、价格、数量、规格、分类等全部由服务端按库内订单明细重建，禁止采信
	 * 请求中的展示字段。requestId 即客户端稳定幂等键（R-9.2 的 <id>#evt 域）。
	 *
	 * P0 当前只开放 eventType=rush；其余前台票仍走旧通道，待 P2 统一迁移。
	 */
	public function actionPrintEvent()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$rawBody = (string)\Yii::$app->request->getRawBody();
		$data = json_decode($rawBody, true);
		if (!is_array($data)) {
			return $this->clientActionError(400, 'E_PARAM_INVALID', '请求体必须是 JSON 对象');
		}

		$eventType = trim((string)($data['eventType'] ?? ''));
		if (!in_array($eventType, ['rush', 'refund', 'cancel'], true)) {
			return $this->clientActionError(400, 'E_BAD_TYPE',
				'print-event 仅接受 eventType=rush/refund/cancel');
		}
		$requestId = trim((string)($data['requestId'] ?? ''));
		if ($requestId === '' || strlen($requestId) > 64) {
			return $this->clientActionError(400, 'E_PARAM_INVALID', 'requestId 缺失或超长（上限 64）');
		}
		// request_id 使用大小写不敏感 collation，因此这里必须规范化并禁止大小写变体：
		// base 仅允许小写字母/数字/下划线/连字符，且不得为空或再含域分隔符。
		if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,55}#evt$/D', $requestId)) {
			return $this->clientActionError(400, 'E_REQUEST_ID_INVALID',
				'无票 print-event 的 requestId 必须使用 <base>#evt 域');
		}

		$bizRef = (array)($data['bizRef'] ?? []);
		$orderId = (int)($bizRef['orderId'] ?? 0);
		if ($orderId <= 0 || (string)($bizRef['bizType'] ?? 'order') !== 'order') {
			return $this->clientActionError(400, 'E_PARAM_INVALID', '催菜事件必须归属单笔订单');
		}

		$lineIds = [];
		$lineQty = [];
		foreach ((array)($data['lines'] ?? []) as $line) {
			$lid = (int)(is_array($line) ? ($line['lineId'] ?? 0) : 0);
			if ($lid > 0) {
				$lineIds[$lid] = $lid;
				$lineQty[$lid] = max(0, (int)($line['qty'] ?? 0));
			}
		}
		$lineIds = array_values($lineIds);
		if (!$lineIds || count($lineIds) > 200) {
			return $this->clientActionError(400, 'E_PARAM_INVALID', 'lines 必须包含 1~200 个有效 lineId');
		}

		// 新写接口不沿用 currentShopCode 的 SH-1027 默认回落：
		// 必须使用已绑定设备确定租户，防止 token-only 客户端把事件写入默认店。
		$mc = $this->machineCode();
		$bind = $mc === '' ? null : $db->createCommand(
			'SELECT shop_code FROM tbl_device_binds
			  WHERE machine_code = :m AND status = :s ORDER BY id DESC LIMIT 1',
			[':m' => $mc, ':s' => '正常']
		)->queryOne();
		if (!$bind) {
			return $this->clientActionError(401, 'E_DEVICE_REQUIRED',
				'print-event 必须由已绑定收银设备调用');
		}
		$shop = (string)$bind['shop_code'];
		$payloadHash = hash('sha256', $rawBody);
		$existing = $db->createCommand(
			'SELECT event_id, payload_hash, plan_status FROM tbl_print_events
			  WHERE shop_code = :c AND request_id = :r LIMIT 1',
			[':c' => $shop, ':r' => $requestId]
		)->queryOne();
		if ($existing) {
			if (!hash_equals((string)$existing['payload_hash'], $payloadHash)) {
				return $this->clientActionError(400, 'E_IDEMPOTENCY_CONFLICT',
					'同一 requestId 携带了不同载荷');
			}
			return [
				'success' => true,
				'message' => '重复请求，返回原事件',
				'data' => [
					'eventId' => (string)$existing['event_id'],
					'planStatus' => (string)$existing['plan_status'],
					'duplicate' => true,
				],
			];
		}

		$order = $db->createCommand(
			'SELECT Id, OrderNo, TableNo, Status FROM tbl_orders
			  WHERE Id = :o AND shop_code = :c LIMIT 1',
			[':o' => $orderId, ':c' => $shop]
		)->queryOne();
		if (!$order) {
			return $this->clientActionError(400, 'E_PARAM_INVALID', '订单不存在或不属于本店');
		}
		$orderStatus = (string)$order['Status'];
		if ($eventType === 'rush' && $orderStatus !== '进行中') {
			return $this->clientActionError(400, 'E_PARAM_INVALID', '仅进行中订单可催菜');
		}
		if ($eventType === 'refund' && !in_array($orderStatus, ['进行中', '已结账'], true)) {
			return $this->clientActionError(400, 'E_PARAM_INVALID', '仅进行中/已结账订单可退菜');
		}
		if ($eventType === 'cancel' && !in_array($orderStatus, ['进行中', '已作废', '已取消'], true)) {
			return $this->clientActionError(400, 'E_PARAM_INVALID', '仅进行中/已作废订单可撤单');
		}

		$ph = [];
		$binds = [':o' => $orderId, ':c' => $shop];
		foreach ($lineIds as $i => $lid) {
			$ph[] = ':l' . $i;
			$binds[':l' . $i] = $lid;
		}
		$rows = $db->createCommand(
			'SELECT id, product_id, product_name, price, qty, return_qty, refunded_qty, spec, item_note,
			        combo_id, sku_name, spec_item_ids, addon_item_ids
			   FROM tbl_order_items
			  WHERE shop_code = :c AND order_id = :o AND id IN (' . implode(',', $ph) . ')
			  ORDER BY id ASC',
			$binds
		)->queryAll();
		if (count($rows) !== count($lineIds)) {
			return $this->clientActionError(400, 'E_PARAM_INVALID', '存在不属于该订单的明细行');
		}

		$ticketPh = [];
		$ticketBinds = [':c' => $shop];
		foreach ($lineIds as $i => $lid) {
			$ticketPh[] = ':i' . $i;
			$ticketBinds[':i' . $i] = $lid;
		}
		$hasTicket = $db->createCommand(
			'SELECT id FROM tbl_kds_tickets
			  WHERE shop_code = :c AND item_id IN (' . implode(',', $ticketPh) . ') LIMIT 1',
			$ticketBinds
		)->queryScalar();
		if ($hasTicket) {
			return $this->clientActionError(400, 'E_LINE_HAS_TICKET',
				'所选明细已生成 KDS 票，请走 kds-flag 催菜分区');
		}

		$trace = $this->productTraceMap($db, $shop, array_column($rows, 'product_id'));
		$specNameMap = $this->specItemNameMap($shop);
		$addonNameMap = $this->addonItemNameMap($shop);
		$eventLines = [];
		foreach ($rows as $row) {
			$available = max(0, (int)$row['qty'] - (int)($row['return_qty'] ?? 0)
				- (int)($row['refunded_qty'] ?? 0));
			$wantQty = $lineQty[(int)$row['id']] ?? 0;
			// 退/撤单必须明确本次数量且不得超过剩余有效数量；催菜沿用剩余量。
			if ($eventType !== 'rush' && $wantQty > $available) {
				return $this->clientActionError(400, 'E_PARAM_INVALID',
					'明细 ' . (int)$row['id'] . ' 本次数量 ' . $wantQty . ' 超过剩余有效数量 ' . $available);
			}
			$qty = $eventType === 'rush' || $wantQty <= 0 ? $available : $wantQty;
			if ($qty <= 0) {
				return $this->clientActionError(400, 'E_PARAM_INVALID',
					'明细 ' . (int)$row['id'] . ' 已无有效数量');
			}
			$parts = $this->orderItemSpecParts((string)$row['spec'],
				(string)($row['spec_item_ids'] ?? ''), (string)($row['addon_item_ids'] ?? ''),
				(string)($row['sku_name'] ?? ''), $specNameMap, $addonNameMap);
			$pid = (int)$row['product_id'];
			$eventLines[] = [
				'lineId' => (int)$row['id'],
				'productId' => $pid,
				'name' => (string)$row['product_name'],
				'spec' => (string)$parts['spec'],
				'addon' => (string)$parts['addon'],
				'taste' => (string)$parts['taste'],
				'skuName' => (string)($row['sku_name'] ?? ''),
				'itemNote' => (string)($row['item_note'] ?? ''),
				'qty' => $qty,
				'stallId' => 0,
				'categoryId' => (int)($trace[$pid]['categoryId'] ?? 0),
				'setParentLineId' => (int)($row['combo_id'] ?? 0),
				'unitPrice' => round((float)$row['price'], 2),
			];
		}

		$ctx = $this->posTableCtx($data);
		$device = (string)($data['device'] ?? '');
		$sourceCode = $this->machineCode() !== '' ? 'pos' : $this->sourceFromDevice($device);
		$reason = mb_substr(trim((string)($data['reason'] ?? '')), 0, 200);
		if (in_array($eventType, ['refund', 'cancel'], true) && $reason === '') {
			$reason = $eventType === 'cancel' ? '手动撤单' : '顾客退菜';
		}
		$event = [
			'requestId' => $requestId,
			'shopCode' => $shop,
			'eventType' => $eventType,
			'sourceCode' => $sourceCode,
			'device' => mb_substr($device, 0, 60),
			'bizRef' => [
				'bizType' => 'order',
				'bizNo' => (string)$order['OrderNo'],
				'orderId' => $orderId,
				'tableNo' => (string)$order['TableNo'],
			],
			'lines' => $eventLines,
			'reason' => $reason,
			'operatorName' => (string)($ctx['opName'] ?? ''),
			'occurredAt' => date('Y-m-d H:i:s'),
		];

		$tx = $db->beginTransaction();
		try {
			$eventId = $this->appendPrintEvent($db, $shop, $event, $payloadHash);
			$tx->commit();
			$this->writeOpLog(
				(string)($ctx['opNo'] ?? ''),
				'提交打印事件',
				'订单 ' . (string)$order['OrderNo'],
				'eventType=' . $eventType . ' · lines=' . count($eventLines) . ' · eventId=' . $eventId,
				'', $device, (string)($ctx['opName'] ?? '')
			);
			$typeText = ['rush' => '催菜', 'refund' => '退菜', 'cancel' => '撤单'][$eventType] ?? $eventType;
			return [
				'success' => true,
				'message' => $typeText . '事件已提交',
				'data' => ['eventId' => $eventId, 'planStatus' => 'pending', 'duplicate' => false],
			];
		} catch (\Throwable $e) {
			if ($tx->isActive) $tx->rollBack();
			// 并发同 requestId：唯一键冲突后读取已提交事件；同键异载荷严格冲突。
			$race = $db->createCommand(
				'SELECT event_id, payload_hash, plan_status FROM tbl_print_events
				  WHERE shop_code = :c AND request_id = :r LIMIT 1',
				[':c' => $shop, ':r' => $requestId]
			)->queryOne();
			if ($race) {
				if (!hash_equals((string)$race['payload_hash'], $payloadHash)) {
					return $this->clientActionError(400, 'E_IDEMPOTENCY_CONFLICT',
						'同一 requestId 携带了不同载荷');
				}
				return [
					'success' => true,
					'message' => '重复请求，返回原事件',
					'data' => [
						'eventId' => (string)$race['event_id'],
						'planStatus' => (string)$race['plan_status'],
						'duplicate' => true,
					],
				];
			}
			\Yii::error('print-event 写入失败：' . $e->getMessage(), 'print');
			return $this->clientActionError(500, 'E_EVENT_WRITE_FAILED', '打印事件写入失败');
		}
	}


	/**
	 * 手机/平板端判定（点餐宝 / H5 扫码 / 手机 / 平板）：这类端没有本地小票机，
	 * 客单只能由服务端出（见 stallKitchenPrint 的 $autoGuest）。
	 * 全工程唯一口径，禁止各处再抄一遍正则（C33-03）。
	 */
	private function isMobileSource($device)
	{
		return (bool)preg_match('/点餐宝|H5|扫码|手机|pad|Pad|平板/u', (string)$device);
	}


	/**
	 * 兜底 requestId（C33-04，固定 49 字符）：
	 * evt_make_<sha1(shopCode|orderId|sortedLineIds 升序逗号拼接)>。
	 * 禁止拼接原始 lineIds 列表或门店名（长度不可控 → 截断 → 幂等失效）。
	 */
	private function evtMakeRequestId($shopCode, $orderId, array $newItems)
	{
		$lineIds = [];
		foreach ($newItems as $ni) {
			if (!empty($ni['line_id'])) $lineIds[] = (int)$ni['line_id'];
		}
		sort($lineIds);
		return 'evt_make_' . sha1($shopCode . '|' . (int)$orderId . '|' . implode(',', $lineIds));
	}


	/**
	 * 事件 lines 的溯源字段服务端回填（契约 §4.1.2 / R-3.1）：Planner 靠
	 * line.categoryId 走分类矩阵解析档口，客户端传的展示字段一律不采信，
	 * 必须从库里回填。
	 * P0 冻结边界（C40-01）：本方法**只回填 categoryId**，不读取
	 * tbl_products.stall_id 旧字段层——该层属 P1/T-40；事件行 stallId 固定 0，
	 * 档口落点完全交给 M3 Planner 按 item_map→分类矩阵→默认档口解析。
	 * 批量：一次查 tbl_products、一次查 tbl_product_categories，禁止逐行查库（N+1）。
	 *
	 * @param array $productIds 本事件涉及的菜品 ID 列表
	 * @return array [productId => ['categoryId' => int]]
	 */
	private function productTraceMap($db, $shopCode, array $productIds)
	{
		$ids = [];
		foreach ($productIds as $pid) {
			$pid = (int)$pid;
			if ($pid > 0) $ids[$pid] = $pid;
		}
		if (!$ids) return [];

		$ph = [];
		$pp = [':c' => (string)$shopCode];
		foreach (array_values($ids) as $i => $pid) {
			$ph[] = ':p' . $i;
			$pp[':p' . $i] = $pid;
		}
		// C40-01：不再 SELECT stall_id（P0 不读旧字段层）
		$rows = $db->createCommand(
			'SELECT id, category FROM tbl_products
			  WHERE shop_code = :c AND id IN (' . implode(',', $ph) . ')', $pp)->queryAll();

		// 分类名 → 分类ID：tbl_products.category 存的是分类名，一次查全本批涉及的分类
		$names = [];
		foreach ($rows as $r) {
			$nm = trim((string)$r['category']);
			if ($nm !== '') $names[$nm] = $nm;
		}
		$cidOfName = [];
		if ($names) {
			$ph2 = [];
			$pp2 = [':c' => (string)$shopCode];
			foreach (array_values($names) as $i => $nm) {
				$ph2[] = ':n' . $i;
				$pp2[':n' . $i] = $nm;
			}
			foreach ($db->createCommand(
				'SELECT id, name FROM tbl_product_categories
				  WHERE shop_code = :c AND name IN (' . implode(',', $ph2) . ')', $pp2)->queryAll() as $c) {
				$cidOfName[(string)$c['name']] = (int)$c['id'];
			}
		}

		$out = [];
		foreach ($rows as $r) {
			$nm = trim((string)$r['category']);
			// C40-01：只回填 categoryId；stallId 不从库回填（P0 冻结边界）
			$out[(int)$r['id']] = [
				'categoryId' => ($nm !== '' && isset($cidOfName[$nm])) ? $cidOfName[$nm] : 0,
			];
		}
		return $out;
	}


	/**
	 * 打印事件落 Outbox（R-2.1~R-2.4）：必须在业务事务内、取得新行 ID 之后、
	 * $tx->commit() 之前调用；写入失败抛异常 → 整个业务事务回滚
	 * （不允许「订单成了、打印静默消失」）。禁止事务提交后再补写（禁止双路径）。
	 *
	 * @return string 服务端事件 ID（event_id，≤40 字符）
	 */
	private function appendPrintEvent($db, $shopCode, array $event, $payloadHash)
	{
		// 事件落库时固化界面语言：服务端 ESC/POS 票面标签按该语言输出
		if (empty($event['locale'])) $event['locale'] = $this->requestLocale();
		$eventId = 'ev_' . date('Ymd') . '_' . substr(bin2hex(random_bytes(12)), 0, 16);
		$db->createCommand()->insert('tbl_print_events', [
			'shop_code'    => (string)$shopCode,
			'request_id'   => (string)$event['requestId'],
			'event_id'     => $eventId,
			'event_type'   => (string)$event['eventType'],
			'source_code'  => (string)($event['sourceCode'] ?? 'unknown'),
			'device'       => mb_substr((string)($event['device'] ?? ''), 0, 60),
			'biz_type'     => (string)($event['bizRef']['bizType'] ?? 'order'),
			'biz_no'       => mb_substr((string)($event['bizRef']['bizNo'] ?? ''), 0, 64),
			'order_id'     => (int)($event['bizRef']['orderId'] ?? 0),
			'payload'      => json_encode($event, JSON_UNESCAPED_UNICODE),
			'payload_hash' => (string)$payloadHash,
			'plan_status'  => 'pending',
			'created_at'   => date('Y-m-d H:i:s'),
		])->execute();
		return $eventId;
	}


	/** 阶段打印事件幂等 requestId（≤64）：stage + 订单 + 行/批次指纹 + 配置版本 */
	protected function stagePrintRequestId($stage, $orderId, $suffix, $version)
	{
		$suffix = preg_replace('/[^A-Za-z0-9_-]/', '', (string)$suffix);
		return substr('kds-' . $stage . ':' . (int)$orderId . ':' . mb_substr($suffix, 0, 24) . ':v' . (int)$version, 0, 64);
	}


	/**
	 * 追加 KDS 阶段打印事件（B5-11/B5-12）。
	 * 同一 requestId 已存在时静默忽略（幂等）；其他数据库异常继续抛出，由调用方决定是否阻断业务。
	 *
	 * @param string $stage order/prep/cook/serve/return
	 * @param array  $order 订单行（OrderNo/TableNo/Id）
	 * @param array  $lines 打印行（lineId/productId/name/spec/qty/categoryId/stallId...）
	 * @param array  $ctx   操作上下文
	 * @return bool true=新事件已写入；false=幂等命中
	 */
	protected function appendStagePrintEvent($db, $shopCode, $stage, $order, array $lines,
		array $ctx = [], $configVersion = 1, $requestId = '')
	{
		if (!$lines) return false;
		if ($requestId === '') {
			$requestId = $this->stagePrintRequestId($stage, (int)($order['Id'] ?? 0), md5(json_encode($lines)), $configVersion);
		}
		$eventType = $stage === 'return' ? 'refund' : 'make';
		$event = [
			'requestId' => $requestId,
			'shopCode' => (string)$shopCode,
			'eventType' => $eventType,
			'sourceCode' => $this->sourceFromDevice((string)($ctx['device'] ?? 'KDS')),
			'device' => mb_substr((string)($ctx['device'] ?? 'KDS'), 0, 60),
			'bizRef' => [
				'bizType' => 'order',
				'bizNo' => (string)($order['OrderNo'] ?? ''),
				'orderId' => (int)($order['Id'] ?? 0),
				'tableNo' => (string)($order['TableNo'] ?? ''),
			],
			'lines' => array_values($lines),
			'operatorName' => (string)($ctx['opName'] ?? 'KDS'),
			'occurredAt' => date('Y-m-d H:i:s'),
			'stage' => (string)$stage,
			'stagePrint' => true,
			'configVersion' => (int)$configVersion,
		];
		$payloadJson = json_encode($event, JSON_UNESCAPED_UNICODE);
		try {
			$this->appendPrintEvent($db, $shopCode, $event, hash('sha256', $payloadJson));
			return true;
		} catch (\Exception $e) {
			// 同一 requestId 已存在 → 幂等命中，不重复出票。
			// 只吞 1062 唯一键冲突；其他完整性错误必须上抛，不能被静默当成幂等。
			$dup = false;
			if ($e instanceof \yii\db\IntegrityException || $e instanceof \PDOException) {
				$dup = (int)($e->errorInfo[1] ?? 0) === 1062;
			} else {
				$dup = strpos($e->getMessage(), '1062') !== false
					&& stripos($e->getMessage(), 'Duplicate entry') !== false;
			}
			if ($dup) return false;
			throw $e;
		}
	}


	/** 订单明细 → 阶段打印行（categoryId/stallId 用于 Planner 路由） */
	protected function stagePrintLine($item, $qty, $categoryId = 0, $stallId = 0)
	{
		return [
			'lineId' => (int)($item['id'] ?? $item['item_id'] ?? 0),
			'productId' => (int)($item['product_id'] ?? 0),
			'name' => (string)($item['product_name'] ?? $item['name'] ?? ''),
			'spec' => (string)($item['spec'] ?? ''),
			'addon' => (string)($item['addon'] ?? ''),
			'taste' => (string)($item['taste'] ?? ''),
			'skuName' => (string)($item['sku_name'] ?? ''),
			'itemNote' => (string)($item['item_note'] ?? ''),
			'qty' => max(1, (int)$qty),
			'stallId' => (int)$stallId,
			'categoryId' => (int)$categoryId,
			'setParentLineId' => 0,
			'unitPrice' => round((float)($item['price'] ?? 0), 2),
			'price' => round((float)($item['price'] ?? 0), 2),
		];
	}


	/**
	 * 业务幂等三态判定（C33-01，写业务数据之前调用）：
	 *   无记录 → 返回 null，调用方继续执行业务（同事务写记录，见 clientActionRecord）；
	 *   命中且 payload_hash 一致 → 返回首次响应快照（HTTP 200 原样返回，不重复执行业务）；
	 *   命中但 payload_hash 不一致 → HTTP 400 E_ACTION_CONFLICT，禁止静默返回旧响应。
	 *
	 * 长度口径（C33-08/C49-01）：$clientActionId 是**实际落库的幂等键**。
	 * tbl_client_actions.client_action_id 列宽 64；KDS rush 事件键还要拼 `#kds#evt`
	 * （8 字符），故 kds-flag 的原始 ID 上限单独收紧为 56。
	 *
	 * @return null|array null=可继续业务；array=命中幂等，action 直接原样返回
	 */
	private function clientActionGuard($shopCode, $clientActionId, $actionType, $rawBody)
	{
		$clientActionId = trim((string)$clientActionId);
		if ($clientActionId === '' || strlen($clientActionId) > 64) {
			return $this->clientActionError(400, 'E_ACTION_ID_INVALID',
				'clientActionId 缺失或超长（落库键列宽 64；KDS 事件需拼 #kds#evt，原始 ID 上限 56）');
		}
		$row = \Yii::$app->db->createCommand(
			'SELECT payload_hash, response_snapshot FROM tbl_client_actions
			  WHERE shop_code = :c AND client_action_id = :a LIMIT 1',
			[':c' => (string)$shopCode, ':a' => $clientActionId])->queryOne();
		if (!$row) return null;
		if (!hash_equals((string)$row['payload_hash'], hash('sha256', (string)$rawBody))) {
			return $this->clientActionError(400, 'E_ACTION_CONFLICT',
				'同一 clientActionId 携带了不同内容，禁止复用幂等键提交另一笔业务');
		}
		$snap = json_decode((string)$row['response_snapshot'], true);
		if (!is_array($snap)) {
			// 记录在但快照不可读（理论上是并发窗口）→ 让客户端退避重试
			return $this->clientActionError(409, 'E_ACTION_IN_FLIGHT', '请求处理中，请稍后重试');
		}
		return $snap;
	}


	/**
	 * 同事务写入业务幂等记录（C33-01）：response_snapshot 必须是事务内生成的
	 * 最终响应体 {success,message,data}（服务端最终值，禁止请求回显）。
	 * 业务回滚则本记录随事务回滚，不留脏记录（单终态：只记「成功事实」）。
	 * 并发首事务未提交（快照暂不可见）→ 唯一键冲突 → 抛 E_ACTION_IN_FLIGHT 标记，
	 * 由调用方整单回滚后返回 HTTP 409。
	 */
	private function clientActionRecord($db, $shopCode, $clientActionId, $actionType, $payloadHash, array $response)
	{
		try {
			$db->createCommand()->insert('tbl_client_actions', [
				'shop_code'         => (string)$shopCode,
				'client_action_id'  => (string)$clientActionId,
				'action_type'       => (string)$actionType,
				'payload_hash'      => (string)$payloadHash,
				'response_snapshot' => json_encode($response, JSON_UNESCAPED_UNICODE),
				'created_at'        => date('Y-m-d H:i:s'),
			])->execute();
		} catch (\Exception $e) {
			// 23000 = 唯一键冲突：并发首事务已写但未提交（快照暂不可见）
			if (strpos($e->getMessage(), 'SQLSTATE[23000]') !== false) {
				throw new \Exception('E_ACTION_IN_FLIGHT: ' . $e->getMessage(), 0, $e);
			}
			throw $e;
		}
	}


	/** 幂等域错误响应：契约 §10.1 参数/校验类错误用真实 HTTP 状态码 + code 错误码 */
	private function clientActionError($httpCode, $errorCode, $message)
	{
		$res = \Yii::$app->response;
		$res->statusCode = (int)$httpCode;
		$res->format = \yii\web\Response::FORMAT_JSON;
		return ['success' => false, 'code' => $errorCode, 'message' => (string)$message, 'data' => null];
	}


	/**
	 * receipt_json 公共生成器（R-3.5/C33-06，契约 §6.3 schema，schemaVersion=1）：
	 * Planner 写 local 任务时调用，产出结构化票面 JSON；
	 * WP-07 的 ESC/POS 渲染复用同一数据骨架，禁止两套口径。
	 *
	 * @param array $event  打印事件（含 eventType/sourceCode/occurredAt/operatorName，可含 subtitle/footer）
	 * @param array $order  订单行（OrderNo/TableNo/pickupNo）
	 * @param array $lines  明细行（name/spec/addon/taste/skuName/qty/price|unitPrice）
	 * @throws \RuntimeException E_PAYLOAD_INVALID：未知 docType / 订单类缺 orderNo / items 为空 /
	 *                          qty<=0 / amount 与等式不符——非法载荷整票失败，零出纸（C40-02）
	 */
	private function buildReceiptJson(array $event, array $order, array $lines): array
	{
		// WP-03/R-3.5（C33-06）：实现收敛到公共生成器 app\print\ReceiptJsonBuilder
		//（与 M3 Planner / WP-07 ESC/POS 渲染共用同一数据骨架，禁止两套口径）。
		// 校验与 schema 行为零改动（E_PAYLOAD_INVALID 硬校验同在生成器内）。
		return \app\print\ReceiptJsonBuilder::build($event, $order, $lines);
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

	/**
	 * 打印路由模式：direct=后端直连打印机；cloud=由收银端 PrintAgent 轮询执行。
	 * 在线部署且打印机在门店内网时必须使用 cloud。
	 */
	public function actionPrinterModeSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$shop = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$mode = trim((string)($data['mode'] ?? ''));
		if (!in_array($mode, ['direct', 'cloud'], true)) {
			return ['code' => 400, 'message' => '打印模式必须是 direct 或 cloud'];
		}
		$this->setShopSetting($shop, 'print_mode', $mode);
		$this->writeOpLog(
			(string)($data['operatorNo'] ?? ''),
			'修改打印模式',
			$shop,
			$mode === 'cloud' ? '云端入队，由门店 PrintAgent 执行' : '后端直连打印机',
			'重要',
			'收银台'
		);
		return [
			'code' => 200,
			'data' => ['id' => 0, 'list' => $this->printerRows($shop)],
			'message' => $mode === 'cloud' ? '已切换为 PrintAgent 云打印模式' : '已切换为后端直连模式',
		];
	}


	/** 本店打印机列表（含跨日归零处理） */
	private function printerRows($shopCode)
	{
		$db = \Yii::$app->db;
		$printMode = $this->printModeIsCloud((string)$shopCode) ? 'cloud' : 'direct';
		$rows = $db->createCommand(
			"SELECT id, name, type, connection, address, local_name, bound_machine_code, paper_spec, `extra`,
			        status, status_detail, offline_minutes, is_default, today_prints, prints_date,
			        enabled, last_online_at, last_check_at
			   FROM tbl_printers
			  WHERE shop_code = :c
			  ORDER BY enabled DESC, is_default DESC, id ASC",
			[':c' => (string)$shopCode])->queryAll();

		$printerStalls = $this->printerStallMapLoad($db, $shopCode);
		$stallNameOf = [];
		foreach ($db->createCommand(
			'SELECT id, name FROM tbl_stalls WHERE shop_code = :c', [':c' => (string)$shopCode])->queryAll() as $s) {
			$stallNameOf[(int)$s['id']] = (string)$s['name'];
		}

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
				'stallIds'       => $printerStalls[(int)$r['id']] ?? [],
				'stallNames'     => array_values(array_map(
					fn($sid) => $stallNameOf[$sid] ?? ('#' . $sid),
					$printerStalls[(int)$r['id']] ?? [])),
				'boundMachineCode' => (string)($r['bound_machine_code'] ?? ''),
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
				'printMode'      => $printMode,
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
		$boundMachine = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($data['boundMachineCode'] ?? '')));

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
			'bound_machine_code' => $conn === 'USB' ? mb_substr($boundMachine, 0, 64) : '',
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
		}

		// 关联档口参数先校验（只读），再与打印机本体同事务写入。
		$stallIdsProvided = isset($data['stallIds']) && is_array($data['stallIds']);
		$validStallIds = [];
		$boundStallNames = [];
		if ($stallIdsProvided) {
			$stallIds = array_values(array_unique(array_filter(array_map('intval', $data['stallIds']))));
			foreach ($stallIds as $sid) {
				$nm = $db->createCommand('SELECT name FROM tbl_stalls WHERE id = :i AND shop_code = :c',
					[':i' => $sid, ':c' => $shop])->queryScalar();
				if ($nm === false) continue;   // 不属于本店的档口忽略
				$validStallIds[] = $sid;
				$boundStallNames[] = (string)$nm;
			}
		}

		$act = $id > 0 ? '修改打印机' : '新增打印机';
		$stallNote = '';
		$tx = $db->beginTransaction();
		try {
			if ($id > 0) {
				$db->createCommand()->update('tbl_printers', $fields, ['id' => $id])->execute();
			} else {
				$fields['status']      = '未知';
				$fields['prints_date'] = date('Y-m-d');
				$db->createCommand()->insert('tbl_printers', $fields)->execute();
				$id  = (int)$db->getLastInsertID();
			}

			// 默认设备唯一
			if ((int)$fields['is_default'] === 1) {
				$db->createCommand('UPDATE tbl_printers SET is_default = 0 WHERE shop_code = :c AND id <> :i',
					[':c' => $shop, ':i' => $id])->execute();
			}
			$this->ensureShopDefaultPrinter($shop);

			// 关联档口（持久化多对多：stall_printer_map；tbl_stalls.printer_id 仅保留主打印机兼容列）
			// 传了 stallIds 才处理：一次保存完成「这台设备负责哪些档口」的整体配置。
			if ($stallIdsProvided) {
				$oldIds = array_map('intval',
					$db->createCommand('SELECT stall_id FROM stall_printer_map WHERE shop_code = :c AND printer_id = :p',
						[':c' => $shop, ':p' => $id])->queryColumn());
				$db->createCommand()->delete('stall_printer_map',
					['shop_code' => $shop, 'printer_id' => $id])->execute();
				foreach ($validStallIds as $sid) {
					$db->createCommand()->insert('stall_printer_map', [
						'shop_code' => $shop, 'stall_id' => $sid, 'printer_id' => $id,
						'created_at' => date('Y-m-d H:i:s'),
					])->execute();
				}
				foreach (array_unique(array_merge($oldIds, $validStallIds)) as $sid) {
					$this->syncStallPrimaryPrinter($db, $shop, $sid);
				}
				$stallNote = ' · 关联档口 ' . ($boundStallNames ? implode('、', $boundStallNames) : '无');
			}
			$tx->commit();
		} catch (\Throwable $e) {
			if ($tx->isActive) $tx->rollBack();
			return ['code' => 500, 'message' => '保存打印机失败，已回滚：' . $e->getMessage()];
		}

		$logTarget = $fields['type'] . ' · ' . $fields['connection']
			. ($fields['address'] !== '' ? ' ' . $fields['address'] : '')
			. ($fields['local_name'] !== '' ? ' ' . $fields['local_name'] : '')
			. $stallNote;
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

		// 删除保护：仍被档口 / KDS 阶段路由引用时拒绝，避免悬空路由。
		$refs = [];
		$mapN = (int)$db->createCommand(
			'SELECT COUNT(*) FROM stall_printer_map WHERE shop_code = :c AND printer_id = :p',
			[':c' => $shop, ':p' => $id])->queryScalar();
		if ($mapN > 0) $refs[] = '档口绑定 ' . $mapN . ' 条';
		$stallN = (int)$db->createCommand(
			'SELECT COUNT(*) FROM tbl_stalls WHERE shop_code = :c AND printer_id = :p',
			[':c' => $shop, ':p' => $id])->queryScalar();
		if ($stallN > 0) $refs[] = '主打印机 ' . $stallN . ' 个档口';
		$routeN = (int)$db->createCommand(
			'SELECT COUNT(*) FROM kds_stage_route WHERE shop_code = :c AND printer_id = :p',
			[':c' => $shop, ':p' => $id])->queryScalar();
		if ($routeN > 0) $refs[] = 'KDS 阶段路由 ' . $routeN . ' 条';
		if ($refs) {
			return ['code' => 400, 'message' => '打印机仍被引用（' . implode('、', $refs) . '），请先解绑后再删除'];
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
		if (!$this->dispatchNetPrint(
			$shop, 'test', (string)$p['name'], $id, $addr[0], $addr[1],
			$this->buildEscPosReceipt($body), $err, 1, $this->machineCode()
		)) {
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
