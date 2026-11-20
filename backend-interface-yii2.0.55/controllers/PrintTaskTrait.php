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

	/** ack 失败重试退避（秒）：第 1/2 次失败后的 next_try_at 间隔（与规划退避一致） */
	const PRINT_TASK_BACKOFF = [10, 30, 90];

	/**
	 * 不可重试错误码（C44-03，契约 §8.2）：命中即终态 failed，**不写 next_try_at**，
	 * 保留供升级 / 人工修配置后补打。大小写不敏感（agent 侧有 E_ 前缀与裸小写两套写法）。
	 */
	const PRINT_TASK_NON_RETRYABLE = [
		'E_PAYLOAD_VERSION',   // 载荷结构版本不支持（需升级客户端）
		'E_PAYLOAD_FORMAT',    // 载荷格式非法 / 与路由不匹配 / base64 或 JSON 解析失败
		'E_LOCAL_NO_PRINTER',  // local 任务缺目标打印机
		'no_driver',           // 本机无该打印机驱动
		'printer_missing',     // 打印机不存在/未就绪
		'payload_too_large',   // 载荷超限
		'E_TPL_LAYOUT_INVALID',// 小票模板结构损坏（重试同一份坏版式无意义，必须修模板）
		'E_TPL_IMAGE_INVALID', // 模板图片缺失/不可解码
	];

	/** ack 允许的 execState（C44-03：非法值整体 400，不改任何任务状态） */
	const PRINT_TASK_EXEC_STATES = ['done', 'failed', 'uncertain'];


	/**
	 * 是否已切换到云端打印模式（后端在 ECS 时用）。
	 * 读 tbl_shop_settings 的 print_mode 键；缺省 direct（保持现有行为）。
	 */
	private function printModeIsCloud($shopCode)
	{
		return $this->shopSetting($shopCode, 'print_mode', 'direct') === 'cloud';
	}


	/**
	 * 不可重试错误码判定（C44-03）：大小写不敏感，容忍 `E_` 前缀缺失/存在两种写法。
	 * 命中者 ack 后直接终态 failed（重试同一份坏载荷 / 不存在的打印机没有意义）。
	 */
	private function isNonRetryablePrintError($errorCode)
	{
		$code = mb_strtolower(trim((string)$errorCode));
		if ($code === '') return false;
		foreach (self::PRINT_TASK_NON_RETRYABLE as $x) {
			if (mb_strtolower($x) === $code) return true;
		}
		// 兼容 `no_driver` 写成 `E_NO_DRIVER`、`printer_missing` 写成 `E_PRINTER_MISSING`
		$bare = preg_replace('/^e_/', '', $code);
		foreach (self::PRINT_TASK_NON_RETRYABLE as $x) {
			if (preg_replace('/^e_/', '', mb_strtolower($x)) === $bare) return true;
		}
		return false;
	}


	/**
	 * 把 ESC/POS 字节流写入打印任务队列，由收银端代理拉取投递。
	 * 调用方：sendToNetPrinter() 在 cloud 模式下的替代路径。
	 *
	 * WP-05（R-5.5/C38-05）：direct 确定失败（零字节）转 cloud 必须走**原行重置**
	 * （$resetTaskId>0 → UPDATE 原行：attempts+1、claimed_by 清空、exec_state='none'、
	 * last_error 结构化前缀 error_code:<码>|<详情>），**禁止 INSERT 第二行**——
	 * 任务表无 error_code 列，失败分类写入现有 last_error 前缀（C38-05）。
	 * 任务不变式：全程同一事件对应任务始终 1 行（T-30/T-32）。
	 *
	 * @param string $shopCode  门店码
	 * @param string $docType   kitchen / kds / test / qr / oplog / shift
	 * @param string $ref       订单号/票号/桌号（排查用）
	 * @param int    $printerId 目标打印机ID（0=用 resolveNetPrinter 兜底）
	 * @param string $ip        网口打印机IP
	 * @param int    $port      网口打印机端口
	 * @param string $bytes     ESC/POS 原始字节
	 * @param int    $copies    份数
	 * @param int    $resetTaskId >0 时为「原行重置」模式：UPDATE 该行转 cloud（不 INSERT）
	 * @param string $lastError  原行重置时的失败分类（error_code:<码>|<详情>）
	 * @return bool true=入队/重置成功（不代表已出纸）
	 */
	private function enqueueNetPrint($shopCode, $docType, $ref, $printerId, $ip, $port, $bytes, $copies = 1,
		$resetTaskId = 0, $lastError = '', $targetAgentId = '')
	{
		try {
			if ((int)$resetTaskId > 0) {
				// ---- WP-05 原行重置：确定失败转 cloud，禁止新增 INSERT（C38-05）----
				$n = \Yii::$app->db->createCommand(
					"UPDATE tbl_print_tasks
					    SET status = 'pending', attempts = attempts + 1,
					        claimed_by = '', claimed_at = NULL, lease_until = NULL,
					        exec_state = 'none',
					        target_ip = :ip, target_port = :port, payload = :payload, copies = :copies,
					        target_agent_id = :target_agent, last_error = :err
					      WHERE id = :id AND status NOT IN ('uncertain', 'done')",
					[
						':ip' => (string)$ip, ':port' => (int)$port,
						':payload' => base64_encode($bytes), ':copies' => max(1, (int)$copies),
						':target_agent' => mb_substr((string)$targetAgentId, 0, 64),
						':err' => mb_substr((string)$lastError, 0, 250),
						':id' => (int)$resetTaskId,
					])->execute();
				return $n > 0;
			}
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
				'target_agent_id' => mb_substr((string)$targetAgentId, 0, 64),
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
	 * 任务项含 payloadFormat/payloadVersion（C38-04）：agent 先校验版本再按格式分支（R-8.6）。
	 *
	 * 认领规则（WP-06，C28-01/C33-07）：
	 *   - pending + next_try_at 到期 + 限原机/限目标机（local 叠加 target_agent_id 过滤）；
	 *   - 租约过期只允许 claimed_by=本机 恢复（双机抢单 B 机抢不到，T-37）；
	 *   - exec_state='intent' 的 claimed 行不参与认领（已写字节/疑似崩溃 → uncertain 语义，
	 *     由 agent 台账对账 ack uncertain，禁止重打出纸）；
	 *   - 排除 direct 首轨（R-5.4）：direct 门店的 route=net & pending & attempts=0 归
	 *     print-worker 独占（R-5.1），poll 侧写成严格互补条件；
	 *   - status<>'uncertain'（终态待人工，不参与认领）。
	 *
	 * 兜底消费（§4.1.4）：仅当 print-worker 心跳超 30s（不健康）时触发 Outbox 兜底规划，
	 * 每店 30s 限频 1 次、单次 ≤5 条、失败不影响 poll 返回。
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
		// 门店级单值（兼容既有 UI/日志）+ 逐机行（C44-06 离线回收依据）
		$this->setShopSetting($shop, 'print_agent_heartbeat', $mc . '|' . $now);
		$this->touchAgentHeartbeat($db, $shop, $mc);

		// —— 2. 顺带清理过期任务 ——
		$this->cleanExpiredPrintTasks($shop);

		// —— 2.5 兜底消费（§4.1.4）：worker 心跳超 30s 才触发，限频/失败隔离 ——
		$this->printPollFallbackConsume($shop);

		// —— 3. 原子认领：SKIP LOCKED 防多收银端抢单 ——
		// direct 首轨排除（R-5.4）：仅 direct 门店需要排除，cloud 门店无 worker 首轨
		$directMode = !$this->printModeIsCloud($shop);
		$excludeDirect = $directMode ? "AND NOT (route = 'net' AND attempts = 0)" : '';
		$tasks = [];
		$tx    = $db->beginTransaction();
		try {
			$rows = $db->createCommand(
				"SELECT id, doc_type, ref, route, printer_id, target_ip, target_port,
				        local_name, payload, copies, attempts, payload_format, payload_version
				   FROM tbl_print_tasks
				  WHERE shop_code = :c
				    AND status <> 'uncertain'
				    AND (
				          (status = 'pending'
				           AND (next_try_at IS NULL OR next_try_at <= :n)
				           {$excludeDirect}
				           AND target_agent_id IN ('', :mc))
				          OR
				          (status = 'claimed' AND lease_until < :n
				           AND claimed_by = :mc AND exec_state <> 'intent')
				        )
				  ORDER BY id ASC
				  LIMIT :m
				  FOR UPDATE SKIP LOCKED",
				[':c' => $shop, ':n' => $now, ':mc' => $mc, ':m' => $max]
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
					'id'             => (int)$r['id'],
					'route'          => (string)$r['route'],
					'ip'             => (string)$r['target_ip'],
					'port'           => (int)$r['target_port'],
					'printerId'      => (int)$r['printer_id'],
					'localName'      => (string)$r['local_name'],
					'docType'        => (string)$r['doc_type'],
					'payload'        => (string)$r['payload'],
					'copies'         => (int)$r['copies'],
					// 本次认领是第几次尝试（上面 UPDATE 已 +1；行被 FOR UPDATE 锁住，
					// 用旧值 +1 与落库后的 attempts 一致）。agent 台账 attempt 用它，
					// 不能再用 copies 冒充（2026-11-20 审计字段修复）。
					'attempts'       => (int)$r['attempts'] + 1,
					// C38-04：载荷格式/版本随 poll 下发，agent 先校验版本再分支（R-8.6）
					'payloadFormat'  => (string)($r['payload_format'] ?? 'escpos_raw'),
					'payloadVersion' => (int)($r['payload_version'] ?? 1),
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
	 * POST tblgoods/print-task-heartbeat（C47-02 新增）
	 *
	 * heartbeat-only：**只**刷新「本机在线」事实，不认领任务、不改写打印任务。
	 *
	 * 为什么需要它：ack 积压（outbox 接近容量）或台账写入降级时，agent 会暂停领取/打印、
	 * 只做补发；若这期间完全不 poll，逐机心跳（唯一写在 poll 里的）就停了。超过
	 * OfflineTaskRecovery 的 10min 心跳阈值 + 60min 认领阈值后，明明在线的机器会被
	 * 批量判 `E_AGENT_OFFLINE → uncertain`，把本可自动确认的打印结果推进人工处置。
	 *
	 * 鉴权与 poll 一致（L1 设备级：X-Machine-Code + 绑定关系 → currentShopCode/machineCode）；
	 * **只写 tbl_print_agent_heartbeat**，不认领、不改写任何打印任务；
	 * 不触发清理、不触发兜底规划——避免心跳变成「隐式 poll」。
	 *
	 * 请求：{ "device": "MACHINE_CODE" }
	 * 响应：{ success, data: { serverTime } }
	 */
	public function actionPrintTaskHeartbeat()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

		$shop = $this->currentShopCode();
		$db   = \Yii::$app->db;
		$mc   = $this->machineCode();
		$now  = date('Y-m-d H:i:s');

		// 只写逐机心跳表（离线判定的唯一依据，C44-06）。
		// 有意**不**写门店级单值 tbl_shop_settings.print_agent_heartbeat：
		//   - 它不是离线判定的数据源（多机门店会互相覆盖），只是既有 UI 的展示值；
		//   - 心跳接口越"轻"越好：一次 UPSERT、一张表，绝不碰任务表。
		// 展示值仍由 poll 顺带刷新（暂停领取期间会短暂变旧，恢复领取后立刻更新）。
		$this->touchAgentHeartbeat($db, $shop, $mc);

		// 只读回执：不回吐任务、不写任务表，调用方可据此确认通道可用
		return [
			'success' => true,
			'data'    => [
				'serverTime' => $now,
				'shopCode'   => $shop,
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

	// —— 1. 处理打印结果（幂等；WP-06 新增 execState/errorCode，§8.2） ——
	$results = (array)($data['results'] ?? []);

	// C44-03：execState 白名单前置校验——非法值整体 400，且不落任何状态（避免半批生效）
	foreach ($results as $rv) {
		$es = strtolower(trim((string)($rv['execState'] ?? '')));
		if ($es !== '' && !in_array($es, self::PRINT_TASK_EXEC_STATES, true)) {
			return $this->clientActionError(400, 'E_PARAM_INVALID',
				'execState 必须为 done/failed/uncertain（收到：' . $es . '）');
		}
	}

	foreach ($results as $r) {
		$id    = (int)($r['id'] ?? 0);
		$ok    = !empty($r['ok']);
		$error = trim((string)($r['error'] ?? ''));
		// C27-02：execState ∈ done/failed/uncertain（空 = 旧协议，按 ok 兼容）
		$execState = strtolower(trim((string)($r['execState'] ?? '')));
		$errorCode = trim((string)($r['errorCode'] ?? ''));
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

		if ($execState === 'uncertain') {
			// —— uncertain 终态（C27-02/§8.4）：结果不可判定的唯一出口，
			// 禁止写成 failed 自动重试，禁止计为 done ——
			$db->createCommand(
				"UPDATE tbl_print_tasks
				        SET status = 'uncertain', exec_state = 'uncertain', lease_until = NULL,
				            last_error = :e
				      WHERE id = :i",
				[':e' => mb_substr('error_code:' . ($errorCode !== '' ? $errorCode : 'E_AGENT_UNCERTAIN')
					. '|' . $error, 0, 250), ':i' => $id]
			)->execute();
		} elseif ($execState === 'done' || $ok) {
			// 成功：done + exec_state='done'（ack 覆盖，无 intent 残留）+ today_prints +1
			$db->createCommand(
				"UPDATE tbl_print_tasks
				        SET status = 'done', done_at = :n, exec_state = 'done', last_error = ''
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
			// 失败：attempts 已在认领时 +1。
			// C44-03：不可重试错误码（版本/格式/无驱动/打印机不存在/超限）→ 直接终态 failed，
			// 不写 next_try_at；其余（连接失败等可恢复错误）按 attempts 退避 10/30/90s。
			$attempts = (int)$task['attempts'];
			$nonRetryable = $this->isNonRetryablePrintError($errorCode);
			if ($nonRetryable || $attempts >= self::PRINT_TASK_MAX_ATTEMPTS) {
				$db->createCommand(
					"UPDATE tbl_print_tasks
					        SET status = 'failed', exec_state = 'failed', lease_until = NULL,
					            next_try_at = NULL, last_error = :e
					      WHERE id = :i",
					[':e' => mb_substr('error_code:' . ($errorCode !== '' ? $errorCode : 'E_AGENT_FAILED')
						. '|' . $error, 0, 250), ':i' => $id]
				)->execute();
			} else {
				// 退回 pending：C44-02 —— exec_state 必须复位 none，
				// 否则重试会被 agent 本地/服务端残留的 intent 静默拦成 uncertain，永远打不出来。
				$backoff = self::PRINT_TASK_BACKOFF[min($attempts, count(self::PRINT_TASK_BACKOFF)) - 1] ?? 90;
				$db->createCommand(
					"UPDATE tbl_print_tasks
					        SET status = 'pending', exec_state = 'none', last_error = :e,
					            next_try_at = DATE_ADD(:n, INTERVAL " . (int)$backoff . " SECOND),
					            claimed_by = '', claimed_at = NULL, lease_until = NULL
					      WHERE id = :i",
					[':e' => mb_substr('error_code:' . ($errorCode !== '' ? $errorCode : 'E_AGENT_FAILED')
						. '|' . $error, 0, 250), ':n' => $now, ':i' => $id]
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
	 * POST tblgoods/print-task-intent（WP-06 新增，C28-01）
	 * 收银端代理在调用驱动 / 写 9100 **之前**回报执行意图：exec_state='intent'。
	 * 与本地台账 intent 双写（服务端也必须持有 intent，不能只有 agent 本地记录）；
	 * ack 丢失时服务端可凭 intent 近似"结果不确定"，作为人工处置依据（§8.4.2）。
	 *
	 * 请求：{ "taskId": 128 }
	 * 响应：{ success, data: { accepted: 1 } }；非认领机 → 400 E_NOT_OWNER（T-45，状态不变）
	 */
	public function actionPrintTaskIntent()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

		$shop = $this->currentShopCode();
		$db   = \Yii::$app->db;
		$mc   = $this->machineCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id   = (int)($data['taskId'] ?? 0);
		if ($id <= 0) {
			return $this->clientActionError(400, 'E_PARAM_INVALID', '缺少 taskId');
		}

		$task = $db->createCommand(
			"SELECT id, status, claimed_by, route, target_agent_id, exec_state FROM tbl_print_tasks
			  WHERE id = :i AND shop_code = :c LIMIT 1",
			[':i' => $id, ':c' => $shop]
		)->queryOne();
		if (!$task) {
			return $this->clientActionError(400, 'E_TASK_NOT_FOUND', "任务 {$id} 不存在");
		}

		// —— 校验机器归属：machineCode == claimed_by（local 还需 == target_agent_id，C28-01）——
		// P0 的 target_agent_id 未绑定时为空串 → 不叠加限制；P1 绑定后天然收紧
		$ownerOk = ($task['status'] === 'claimed' && $task['claimed_by'] === $mc)
			&& ((string)$task['route'] !== 'local'
				|| (string)$task['target_agent_id'] === ''
				|| (string)$task['target_agent_id'] === $mc);
		if (!$ownerOk) {
			return $this->clientActionError(400, 'E_NOT_OWNER', '任务不属于本机（非认领机禁止回报 intent）');
		}

		// 幂等：仅 claimed 态写 intent；已被 ack 覆盖（done/uncertain）时不回退
		$db->createCommand(
			"UPDATE tbl_print_tasks SET exec_state = 'intent'
			  WHERE id = :i AND status = 'claimed' AND claimed_by = :mc",
			[':i' => $id, ':mc' => $mc]
		)->execute();

		return ['success' => true, 'data' => ['accepted' => 1]];
	}


	/**
	 * POST tblgoods/print-task-resolve（WP-06 新增，C29-02/§8.4.3）
	 * 人工处置 uncertain 任务（收银端「打印异常」列表）：
	 *   action=printed     → 任务置 done（resolution='printed'，不补打）；
	 *   action=not_printed → 任务置 failed + resolution='not_printed'（人工确认未出纸，
	 *                         语义上即打印失败终态；契约未指定原行终态，取 failed 保证
	 *                         状态守恒且脱离 uncertain 待处置集），并生成 reprintOf
	 *                         补打事件（新 request_id='rp_<taskId>' 幂等，原 taskId 记入 payload）。
	 * 记 resolution/resolved_by/resolved_at 审计三列（T-43）。
	 *
	 * 请求：{ "taskId": 128, "action": "printed" | "not_printed" }
	 */
	public function actionPrintTaskResolve()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

		$shop = $this->currentShopCode();
		$db   = \Yii::$app->db;
		$mc   = $this->machineCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$id   = (int)($data['taskId'] ?? 0);
		$action = trim((string)($data['action'] ?? ''));
		if ($id <= 0) {
			return $this->clientActionError(400, 'E_PARAM_INVALID', '缺少 taskId');
		}
		if (!in_array($action, ['printed', 'not_printed'], true)) {
			return $this->clientActionError(400, 'E_PARAM_INVALID', 'action 必须为 printed 或 not_printed');
		}

		$task = $db->createCommand(
			"SELECT * FROM tbl_print_tasks WHERE id = :i AND shop_code = :c LIMIT 1",
			[':i' => $id, ':c' => $shop]
		)->queryOne();
		if (!$task) {
			return $this->clientActionError(400, 'E_TASK_NOT_FOUND', "任务 {$id} 不存在");
		}
		// 幂等：已按同方向处置过 → 原样成功；已按另一方向处置过 → 冲突
		if ((string)$task['resolution'] !== '') {
			if ($task['resolution'] === $action) {
				return ['success' => true, 'data' => ['resolution' => $action, 'reprintEventId' => '']];
			}
			return $this->clientActionError(400, 'E_ALREADY_RESOLVED',
				'任务已被处置为 ' . $task['resolution'] . '，禁止改判');
		}
		if ($task['status'] !== 'uncertain') {
			return $this->clientActionError(400, 'E_TASK_STATE',
				'仅 uncertain 任务需要人工处置（当前 ' . $task['status'] . '）');
		}

		$now = date('Y-m-d H:i:s');
		$reprintEventId = '';
		if ($action === 'printed') {
			$db->createCommand(
				"UPDATE tbl_print_tasks
				    SET status = 'done', done_at = :n, exec_state = 'done',
				        resolution = 'printed', resolved_by = :by, resolved_at = :n
				  WHERE id = :i AND status = 'uncertain'",
				[':n' => $now, ':by' => $mc, ':i' => $id]
			)->execute();
		} else {
			// not_printed：原行置 failed + 审计；同事务生成 reprintOf 补打事件
			$tx = $db->beginTransaction();
			try {
				$db->createCommand(
					"UPDATE tbl_print_tasks
					    SET status = 'failed', exec_state = 'uncertain',
					        resolution = 'not_printed', resolved_by = :by, resolved_at = :n
					  WHERE id = :i AND status = 'uncertain'",
					[':by' => $mc, ':n' => $now, ':i' => $id]
				)->execute();

				$reprintEventId = $this->createReprintEvent($db, $shop, $task, $mc);
				$tx->commit();
			} catch (\Throwable $e) {
				$tx->rollBack();
				\Yii::error('print-task-resolve not_printed 失败：' . $e->getMessage(), 'print-task');
				return $this->clientActionError(500, 'E_RESOLVE_FAILED', '处置失败：' . $e->getMessage());
			}
		}

		return ['success' => true, 'data' => ['resolution' => $action, 'reprintEventId' => $reprintEventId]];
	}


	/**
	 * not_printed 处置的 reprintOf 补打事件（§8.4.3：新 requestId，原 taskId 记入 payload）。
	 * request_id='rp_<taskId>' 确定性幂等：重复 resolve 不产生第二张补打票（uk_request 兜底）。
	 * 原事件载荷可读时复用其 lines/order 结构（Planner 可直接重规划）；
	 * legacy 任务（无事件链）只记审计、不出补打票。
	 *
	 * @return string 新事件 ID（无补打事件时返回空串）
	 */
	private function createReprintEvent($db, $shopCode, array $task, string $by)
	{
		$srcEventId = (string)$task['event_id'];
		if ($srcEventId === '' || strpos($srcEventId, 'legacy_') === 0) {
			return '';
		}
		$src = $db->createCommand(
			"SELECT event_type, source_code, device, biz_type, biz_no, order_id, payload
			   FROM tbl_print_events WHERE shop_code = :c AND event_id = :e LIMIT 1",
			[':c' => $shopCode, ':e' => $srcEventId]
		)->queryOne();
		if (!$src) return '';

		$payload = json_decode((string)$src['payload'], true);
		if (!is_array($payload)) return '';

		$eventId = 'ev_' . date('Ymd') . '_' . substr(bin2hex(random_bytes(12)), 0, 16);
		$requestId = 'rp_' . (int)$task['id'];
		if (strlen($requestId) > 64) $requestId = substr($requestId, 0, 64);
		$payload['requestId'] = $requestId;
		$payload['reprintOf'] = (int)$task['id'];
		$payload['reprintBy'] = $by;

		$db->createCommand()->insert('tbl_print_events', [
			'shop_code'    => (string)$shopCode,
			'request_id'   => $requestId,
			'event_id'     => $eventId,
			'event_type'   => (string)$src['event_type'],
			'source_code'  => (string)$src['source_code'],
			'device'       => mb_substr((string)$src['device'], 0, 60),
			'biz_type'     => (string)$src['biz_type'],
			'biz_no'       => mb_substr((string)$src['biz_no'], 0, 64),
			'order_id'     => (int)$src['order_id'],
			'payload'      => json_encode($payload, JSON_UNESCAPED_UNICODE),
			'payload_hash' => hash('sha256', (string)json_encode($payload, JSON_UNESCAPED_UNICODE)),
			'plan_status'  => 'pending',
			'created_at'   => date('Y-m-d H:i:s'),
		])->execute();
		return $eventId;
	}


	/**
	 * GET/POST tblgoods/print-task-list（WP-06 新增，C33-09 契约 §10 正式入表）
	 * 待处置任务查询：filter ∈ {uncertain, local_pending, all}。
	 *   - all：仅未终态（pending/claimed/failed/uncertain，不含 done/expired）；
	 *   - local_pending：route='local' AND status='pending'（附加视图）；
	 *   - uncertain：终态待人工。
	 * counts 与列表同 WHERE 统计；counts.pending 含 local_pending；
	 * 分页 page/pageSize（≤50，按 id 倒序）。
	 */
	public function actionPrintTaskList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

		$shop = $this->currentShopCode();
		$db   = \Yii::$app->db;
		$data = array_merge($_GET, json_decode(\Yii::$app->request->getRawBody(), true) ?: []);
		$filter = trim((string)($data['filter'] ?? 'all'));
		if (!in_array($filter, ['uncertain', 'local_pending', 'all'], true)) {
			return $this->clientActionError(400, 'E_PARAM_INVALID', 'filter 必须为 uncertain/local_pending/all');
		}
		$page = max(1, (int)($data['page'] ?? 1));
		$pageSize = min(50, max(1, (int)($data['pageSize'] ?? 20)));

		$where = "shop_code = :c";
		if ($filter === 'uncertain') {
			$where .= " AND status = 'uncertain'";
		} elseif ($filter === 'local_pending') {
			$where .= " AND route = 'local' AND status = 'pending'";
		} else {
			$where .= " AND status IN ('pending','claimed','failed','uncertain')"; // all 仅未终态
		}

		$total = (int)$db->createCommand(
			"SELECT COUNT(*) FROM tbl_print_tasks WHERE {$where}", [':c' => $shop])->queryScalar();

		// counts 与列表同 WHERE（C33-09）；pending 口径含 local_pending（其子集）
		$counts = $db->createCommand(
			"SELECT SUM(status = 'pending') AS pending,
			        SUM(status = 'claimed') AS claimed,
			        SUM(status = 'failed') AS failed,
			        SUM(status = 'uncertain') AS uncertain,
			        SUM(route = 'local' AND status = 'pending') AS local_pending
			   FROM tbl_print_tasks WHERE {$where}", [':c' => $shop])->queryOne();
		$counts = array_map('intval', array_map(function ($v) { return $v ?? 0; }, (array)$counts));

		$offset = ($page - 1) * $pageSize;
		$rows = $db->createCommand(
			"SELECT id, doc_type, ref, route, printer_id, local_name, target_agent_id,
			        payload_format, payload_version, copies, status, attempts, last_error,
			        claimed_by, exec_state, resolution, created_at, done_at
			   FROM tbl_print_tasks
			  WHERE {$where}
			  ORDER BY id DESC
			  LIMIT {$pageSize} OFFSET {$offset}",
			[':c' => $shop]
		)->queryAll();

		$tasks = [];
		foreach ((array)$rows as $r) {
			$tasks[] = [
				'id'             => (int)$r['id'],
				'docType'        => (string)$r['doc_type'],
				'ref'            => (string)$r['ref'],
				'route'          => (string)$r['route'],
				'printerId'      => (int)$r['printer_id'],
				'localName'      => (string)$r['local_name'],
				'targetAgentId'  => (string)$r['target_agent_id'],
				'payloadFormat'  => (string)$r['payload_format'],
				'payloadVersion' => (int)$r['payload_version'],
				'copies'         => (int)$r['copies'],
				'status'         => (string)$r['status'],
				'attempts'       => (int)$r['attempts'],
				'lastError'      => (string)$r['last_error'],
				'claimedBy'      => (string)$r['claimed_by'],
				'execState'      => (string)$r['exec_state'],
				'resolution'     => (string)$r['resolution'],
				'createdAt'      => (string)$r['created_at'],
				'doneAt'         => (string)($r['done_at'] ?? ''),
			];
		}

		return [
			'success' => true,
			'data'    => [
				'tasks'    => $tasks,
				'counts'   => $counts,
				'total'    => $total,
				'page'     => $page,
				'pageSize' => $pageSize,
			],
		];
	}


	/**
	 * poll 兜底消费（§4.1.4，C27-05 → C44-04/C44-05）：
	 * 仅当 print-worker 心跳不健康（心跳表 MAX(last_beat_at) 超 30s）时，
	 * 由 poll 顺手把**本店**待规划事件规划掉，避免 worker 挂掉后整晚不出票。
	 * 逻辑集中在 {@see \app\print\PollFallback}（健康判定 MAX / 原子限频 / ≤5 条 / 2s 截止）；
	 * 失败隔离——任何异常都不影响 poll 主流程返回。
	 */
	private function printPollFallbackConsume($shopCode)
	{
		try {
			// C48-02：绝对 deadline 从本入口算起——workerHealthy/acquireRateLimit 等
			// 前置检查的耗时一并计入 2s 预算，传给 supervisor，保证端到端 ≤2s。
			$t0 = microtime(true);
			$pdo = \Yii::$app->db->getMasterPdo();
			$fallback = new \app\print\PollFallback();

			// ① 触发条件仍在父请求里判定（便宜，且「这一次机会」只属于本店本次 poll）
			if ($fallback->workerHealthy($pdo)) return;
			if (!$fallback->acquireRateLimit($pdo, (string)$shopCode)) return;

			// ② 真正规划放进**可终止子进程**（C47-03）：到终止线（预算-预留）直接 kill 进程树。
			//    受控执行不可用（proc_open 被禁 / 找不到 php CLI / 无 yii 入口）时跳过，
			//    绝不在 Web 请求里跑一段无法中断的规划。
			$sup = new \app\print\FallbackSupervisor(\app\print\PollFallback::DEADLINE_MS);
			if (!$sup->isSupported()) {
				\Yii::warning('poll 兜底：受控执行不可用（proc_open/php CLI/yii 入口），本轮跳过', 'print-task');
				return;
			}

			$r = $sup->run((string)$shopCode, null, $t0);
			\Yii::info('print-task-poll 兜底消费：' . json_encode($r, JSON_UNESCAPED_UNICODE), 'print-task');

			if (!empty($r['timed_out'])) {
				\Yii::warning(
					'poll 兜底超时：子进程' . (!empty($r['terminated']) ? '已终止' : '未能终止')
						. '（事件保持 claimed，30s 租约回收）' . json_encode($r, JSON_UNESCAPED_UNICODE),
					'print-task');
			}
		} catch (\Throwable $e) {
			// 兜底失败不影响 poll 返回（§4.1.4 隔离要求）
			\Yii::warning('poll 兜底消费失败（忽略）：' . $e->getMessage(), 'print-task');
		}
	}


	/**
	 * 逐机心跳（C44-06）：poll 每次 upsert 一行 (shop_code, machine_code) → last_beat_at。
	 * 与门店级单值 `print_agent_heartbeat` 并存（后者保留给既有 UI/日志），
	 * 但离线判定只认本表——单值在多机门店里会被互相覆盖，无法判断「原认领机」是否离线。
	 */
	private function touchAgentHeartbeat($db, $shopCode, $machineCode)
	{
		try {
			$db->createCommand(
				'INSERT INTO tbl_print_agent_heartbeat (shop_code, machine_code, last_beat_at, created_at)
				 VALUES (:c, :m, :n, :n)
				 ON DUPLICATE KEY UPDATE last_beat_at = VALUES(last_beat_at)',
				[':c' => (string)$shopCode, ':m' => (string)$machineCode, ':n' => date('Y-m-d H:i:s')]
			)->execute();
		} catch (\Throwable $e) {
			// 心跳表缺失/写失败不影响 poll（升级中的库可能还没跑迁移）
			\Yii::warning('print_agent_heartbeat 写入失败（忽略）：' . $e->getMessage(), 'print-task');
		}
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
	private function dispatchNetPrint($shopCode, $docType, $ref, $printerId, $ip, $port, $bytes,
		&$err = '', $copies = 1, $targetAgentId = '')
	{
		$err = '';
		$copies = max(1, min(5, (int)$copies));
		if ($this->printModeIsCloud($shopCode)) {
			$ok = $this->enqueueNetPrint(
				$shopCode, $docType, $ref, $printerId, $ip, $port, $bytes, $copies,
				0, '', $targetAgentId
			);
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
