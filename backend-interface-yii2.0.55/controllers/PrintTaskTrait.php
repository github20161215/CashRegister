<?php

namespace app\controllers;

/**
 * TblgoodsController 业务域拆分 — PrintTask
 * 打印任务队列（print-task-poll / print-task-ack）：后端上云后，
 * 网络打印机的投递动作从云端后端移交店内收银端代理。
 *
 * 本 trait 合并进 TblgoodsController（方法间 private 交叉调用不受影响）；
 * 路由、鉴权壳见 TblgoodsController.php。
 * 设计依据：docs/print-agent-design.html
 */
trait PrintTaskTrait
{
	/** 过保留期（秒），超期 pending 置 expired，避免次日补打昨晚厨房单 */
	const PRINT_TASK_TTL = 86400; // 12h

	/** 认领租约（秒），过期可被重新认领 */
	const PRINT_TASK_LEASE = 60;

	/** 最大失败重试次数，超过则置 failed */
	const PRINT_TASK_MAX_ATTEMPTS = 3;


	/**
	 * 是否已切换到云端打印模式（后端在 ECS 时用）。
	 * 读 tbl_shop_settings 的 print_mode 键；缺省 direct（保持现有行为）。
	 */
	private function printModeIsCloud($shopCode)
	{
		return $this->shopSetting($shopCode, 'print_mode', 'direct') === 'cloud';
	}


	/**
	 * 把 ESC/POS 字节流写入打印任务队列，由收银端代理拉取投递。
	 * 调用方：sendToNetPrinter() 在 cloud 模式下的替代路径。
	 *
	 * @param string $shopCode  门店码
	 * @param string $docType   kitchen / kds / test / qr / oplog / shift
	 * @param string $ref       订单号/票号/桌号（排查用）
	 * @param int    $printerId 目标打印机ID（0=用 resolveNetPrinter 兜底）
	 * @param string $ip        网口打印机IP
	 * @param int    $port      网口打印机端口
	 * @param string $bytes     ESC/POS 原始字节
	 * @param int    $copies    份数
	 * @return bool true=入队成功（不代表已出纸）
	 */
	private function enqueueNetPrint($shopCode, $docType, $ref, $printerId, $ip, $port, $bytes, $copies = 1)
	{
		try {
			\Yii::$app->db->createCommand()->insert('tbl_print_tasks', [
				'shop_code'   => (string)$shopCode,
				'doc_type'    => (string)$docType,
				'ref'         => (string)$ref,
				// 幂等唯一键 uk_event_target(shop_code,event_id,target_key,ticket_type,split_bucket)
				// 四列必须每行唯一，否则空串落库 → 同店第二条必撞 Duplicate entry 'SH-xxxx----all'，
				// 异常被调用方 catch 吞掉 → 客单静默不出。旧链路的本地直发任务不写
				// tbl_print_events（不引入第二条事件链），这里用 per-row 随机 event_id 占位：
				// 'legacy_' 7 + 16 位十六进制（bin2hex(random_bytes(8))）= 23 字符（列宽 40）。
				'event_id'     => 'legacy_' . substr(bin2hex(random_bytes(8)), 0, 20),
				'target_key'   => 'legacy',
				'ticket_type'  => (string)$docType,
				'split_bucket' => 'all',
				'route'       => 'net',
				'printer_id'  => (int)$printerId,
				'target_ip'   => (string)$ip,
				'target_port' => (int)$port,
				'local_name'  => '',
				'payload'     => base64_encode($bytes),
				'copies'      => max(1, (int)$copies),
				'status'      => 'pending',
				'attempts'    => 0,
				'created_at'  => date('Y-m-d H:i:s'),
			])->execute();
			return true;
		} catch (\Throwable $e) {
			\Yii::error('enqueueNetPrint 失败：' . $e->getMessage(), 'print-task');
			return false;
		}
	}


	/**
	 * POST tblgoods/print-task-poll
	 * 收银端代理每 3 秒调用：拉取并原子认领本店待打印任务 + 下发探测清单。
	 *
	 * 请求：{ "max": 5 }
	 * 响应：{ success, data: { tasks: [...], probe: [...], serverTime } }
	 *
	 * 鉴权：L1 设备级（X-Machine-Code 已绑定设备）。
	 */
	public function actionPrintTaskPoll()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

		$shop = $this->currentShopCode();
		$db   = \Yii::$app->db;
		$mc   = $this->machineCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$max  = max(1, min(20, (int)($data['max'] ?? 5)));

		$now = date('Y-m-d H:i:s');

		// —— 1. 心跳：记录代理在线 ——
		$this->setShopSetting($shop, 'print_agent_heartbeat', $mc . '|' . $now);

		// —— 2. 顺带清理过期任务 ——
		$this->cleanExpiredPrintTasks($shop);

		// —— 3. 原子认领：SKIP LOCKED 防多收银端抢单 ——
		$tasks = [];
		$tx    = $db->beginTransaction();
		try {
			$rows = $db->createCommand(
				"SELECT id, doc_type, ref, route, printer_id, target_ip, target_port,
				        local_name, payload, copies
				   FROM tbl_print_tasks
				  WHERE shop_code = :c
				    AND (status = 'pending'
				         OR (status = 'claimed' AND lease_until < :n))
				  ORDER BY id ASC
				  LIMIT :m
				  FOR UPDATE SKIP LOCKED",
				[':c' => $shop, ':n' => $now, ':m' => $max]
			)->queryAll();

			foreach ($rows as $r) {
				$db->createCommand(
					"UPDATE tbl_print_tasks
				        SET status = 'claimed',
				            claimed_by = :mc,
				            claimed_at = :n,
				            lease_until = DATE_ADD(:n, INTERVAL " . self::PRINT_TASK_LEASE . " SECOND),
				            attempts = attempts + 1
				      WHERE id = :id",
					[':mc' => $mc, ':n' => $now, ':id' => (int)$r['id']]
				)->execute();

				$tasks[] = [
					'id'        => (int)$r['id'],
					'route'     => (string)$r['route'],
					'ip'        => (string)$r['target_ip'],
					'port'      => (int)$r['target_port'],
					'printerId' => (int)$r['printer_id'],
					'localName' => (string)$r['local_name'],
					'docType'   => (string)$r['doc_type'],
					'payload'   => (string)$r['payload'],
					'copies'    => (int)$r['copies'],
				];
			}
			$tx->commit();
		} catch (\Throwable $e) {
			$tx->rollBack();
			\Yii::warning('print-task-poll 认领失败：' . $e->getMessage(), 'print-task');
		}

		// —— 4. 探测清单：本店所有启用的网口打印机 ——
		$probe = [];
		try {
			$probeRows = $db->createCommand(
				"SELECT id, address FROM tbl_printers
				  WHERE shop_code = :c AND enabled = 1
				    AND connection IN ('网口','网络','以太网','LAN','TCP')
				    AND address IS NOT NULL AND address <> ''",
				[':c' => $shop]
			)->queryAll();
			foreach ($probeRows as $r) {
				$addr = $this->parseNetAddress($r['address']);
				if ($addr) {
					$probe[] = [
						'printerId' => (int)$r['id'],
						'ip'        => $addr[0],
						'port'      => $addr[1],
					];
				}
			}
		} catch (\Throwable $e) {
			// 探测清单失败不阻断 poll
		}

		return [
			'success' => true,
			'data'    => [
				'tasks'     => $tasks,
				'probe'     => $probe,
				'serverTime' => $now,
			],
		];
	}


	/**
	 * POST tblgoods/print-task-ack
	 * 收银端代理回传打印结果 + 探测结果。
	 *
	 * 请求：{ "device": "MACHINE_CODE",
	 *         "results": [ { "id": 128, "ok": true, "error": "" }, ... ],
	 *         "probe":   [ { "printerId": 6, "online": true }, ... ] }
	 * 响应：{ success, data: { accepted: N } }
	 *
	 * 鉴权：L1 设备级。
	 */
	public function actionPrintTaskAck()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

		$shop = $this->currentShopCode();
		$db   = \Yii::$app->db;
		$mc   = $this->machineCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];

		$now      = date('Y-m-d H:i:s');
		$today    = date('Y-m-d');
		$accepted = 0;

		// —— 1. 处理打印结果（幂等） ——
		$results = (array)($data['results'] ?? []);
		foreach ($results as $r) {
			$id    = (int)($r['id'] ?? 0);
			$ok    = !empty($r['ok']);
			$error = trim((string)($r['error'] ?? ''));
			if ($id <= 0) continue;

			// 幂等：只有 claimed 且 claimed_by 匹配时才处理
			$task = $db->createCommand(
				"SELECT id, status, claimed_by, printer_id, attempts FROM tbl_print_tasks
				  WHERE id = :i AND shop_code = :c LIMIT 1",
				[':i' => $id, ':c' => $shop]
			)->queryOne();

			if (!$task) continue;

			if ($task['status'] !== 'claimed' || $task['claimed_by'] !== $mc) {
				// 已被其他代理认领或已处理，跳过（幂等）
				$accepted++;
				continue;
			}

			if ($ok) {
				// 成功：done + today_prints +1
				$db->createCommand(
					"UPDATE tbl_print_tasks
				        SET status = 'done', done_at = :n, last_error = ''
				      WHERE id = :i",
					[':n' => $now, ':i' => $id]
				)->execute();

				// 打印机今日计数 +1（跨日归零）
				$pid = (int)$task['printer_id'];
				if ($pid > 0) {
					$db->createCommand(
						"UPDATE tbl_printers
						    SET status = '在线', status_detail = '', offline_minutes = 0,
						        last_online_at = :n, last_check_at = :n,
						        today_prints = CASE WHEN prints_date = :d THEN today_prints + 1 ELSE 1 END,
						        prints_date = :d
						  WHERE id = :i",
						[':n' => $now, ':d' => $today, ':i' => $pid]
					)->execute();
				}
			} else {
				// 失败：attempts 已在认领时 +1，这里判断是否超限
				$attempts = (int)$task['attempts'] ?? 1;
				if ($attempts >= self::PRINT_TASK_MAX_ATTEMPTS) {
					$db->createCommand(
						"UPDATE tbl_print_tasks
					        SET status = 'failed', last_error = :e
					      WHERE id = :i",
						[':e' => mb_substr($error, 0, 250), ':i' => $id]
					)->execute();
				} else {
					// 退回 pending，可被重新认领
					$db->createCommand(
						"UPDATE tbl_print_tasks
					        SET status = 'pending', last_error = :e,
					            claimed_by = '', claimed_at = NULL, lease_until = NULL
					      WHERE id = :i",
						[':e' => mb_substr($error, 0, 250), ':i' => $id]
					)->execute();
				}
			}
			$accepted++;
		}

		// —— 2. 处理探测结果：复用 printer-detect 的状态回写逻辑 ——
		$probes = (array)($data['probe'] ?? []);
		foreach ($probes as $p) {
			$pid = (int)($p['printerId'] ?? 0);
			if ($pid <= 0) continue;
			$online = !empty($p['online']);

			if ($online) {
				$db->createCommand(
					"UPDATE tbl_printers
				        SET status = '在线', status_detail = '', offline_minutes = 0,
				            last_online_at = :n, last_check_at = :n
				      WHERE id = :i",
					[':n' => $now, ':i' => $pid]
				)->execute();
			} else {
				$db->createCommand(
					"UPDATE tbl_printers
				        SET status = '离线',
				            status_detail = '网络不可达',
				            offline_minutes = CASE
				                WHEN last_online_at IS NULL THEN offline_minutes
				                ELSE TIMESTAMPDIFF(MINUTE, last_online_at, :n) END,
				            last_check_at = :n
				      WHERE id = :i",
					[':n' => $now, ':i' => $pid]
				)->execute();
			}
		}

		return [
			'success' => true,
			'data'    => ['accepted' => $accepted],
		];
	}


	/**
	 * 统一打印入口：根据 print_mode 决定 direct（直连）还是 cloud（入队）。
	 * 6 个打印调用点全部改为走此方法，实现模式切换时只改这里。
	 *
	 * @param string $shopCode  门店码
	 * @param string $docType   kitchen/kds/test/qr/oplog/shift
	 * @param string $ref       订单号/票号（排查用）
	 * @param int    $printerId 打印机ID（0=兜底地址）
	 * @param string $ip        网口打印机IP
	 * @param int    $port      端口
	 * @param string $bytes     ESC/POS 字节流
	 * @param string $err       [out] 失败原因
	 * @return bool direct=true=已出纸；cloud=true=已入队
	 */
	private function dispatchNetPrint($shopCode, $docType, $ref, $printerId, $ip, $port, $bytes, &$err = '', $copies = 1)
	{
		$err = '';
		$copies = max(1, min(5, (int)$copies));
		if ($this->printModeIsCloud($shopCode)) {
			$ok = $this->enqueueNetPrint($shopCode, $docType, $ref, $printerId, $ip, $port, $bytes, $copies);
			if (!$ok) $err = '打印任务入队失败';
			return $ok;
		}
		// 直连模式：打印机自身不做份数，由服务端把同一字节流重复投递
		for ($i = 0; $i < $copies; $i++) {
			if (!$this->sendToNetPrinter($ip, $port, $bytes, $err)) return false;
		}
		return true;
	}


	/**
	 * 清理过期任务：超保留期的 pending 置 expired。
	 * 挂在 poll 里顺带执行，不引入新定时器。
	 */
	private function cleanExpiredPrintTasks($shopCode)
	{
		\Yii::$app->db->createCommand(
			"UPDATE tbl_print_tasks
		        SET status = 'expired'
		      WHERE shop_code = :c
		        AND status = 'pending'
		        AND created_at < DATE_SUB(NOW(), INTERVAL " . self::PRINT_TASK_TTL . " SECOND)",
			[':c' => $shopCode]
		)->execute();
	}
}
