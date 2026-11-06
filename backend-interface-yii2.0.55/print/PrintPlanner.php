<?php

declare(strict_types=1);

namespace app\print;

/**
 * 打印目标解析与规划落库（WP-03，M3）。
 *
 * 解析顺序（R-3.1/C37-07，P0 冻结口径）：
 *   ① line.stallId 显式指定
 *   ② stall_item_map 单品例外（exclude 剔除 / add 追加，作用在分类矩阵结果上）
 *   ③ 分类→档口矩阵（stall_category_map）
 *   ④ 默认档口 = 本店启用中的网口打印机兜底（kitchenFallbackTarget 同源口径，
 *      target_key=printer:<id>）——**P0 严禁读取 tbl_products.stall_id 旧字段层**
 *     （该层属 P1/T-40；M2 事件行 stallId 固定 0，即由本 Planner 兜底）。
 *
 * 份数矩阵（R-3.2）：后厨类读 tbl_stalls.copies 现有列（夹取 0~3，0=不打印）；
 * 前台类/系统类固定 1 份。**不引入 P1 的 type_copies/front_docs 等 4+7 规则列**。
 * P0 固定 split_mode=stall（按档口合并一票）/ set_menu_split=legacy（子菜按各自
 * 档口出票），故 split_bucket='all'。
 *
 * 一次规划一次写全（R-3.3）：tbl_print_plan_items（planned + skipped 全量）+
 * tbl_print_tasks + 事件 plan_status/plan_summary **同一事务**。
 *
 * 本类**事务无关**：调用方（PrintPlanConsumer / poll 兜底）负责开事务、锁事件行、
 * 提交/回滚；planEvent() 只在给定连接上做读取与写入。
 *
 * 本类使用 **PDO** 直连（不依赖 Yii ActiveRecord）：console worker 与 smoke
 * （无 Yii 容器）共用同一实现。
 */
final class PrintPlanner
{
    /** Planner 支持的事件类型（退菜单/撤菜单与制作单共用档口路由） */
    public const SUPPORTED_TYPES = ['make', 'rush', 'refund', 'cancel', 'guest'];

    /** P1 规则列存在性缓存（feed_lines / bound_machine_code 属 tbl_printers P1 迁移） */
    private static array $colCache = [];

    /** 规划诊断（上次 planEvent 的明细，供调用方日志） */
    public array $lastDetail = [];

    /**
     * 规划单个事件（调用方已持锁/开事务）。
     *
     * @param \PDO  $pdo      数据库连接（调用方事务内）
     * @param array $eventRow tbl_print_events 行（含 shop_code/event_id/payload/plan_status）
     * @return array ['status' => 'planned'|'skipped', 'summary' => ['planned'=>n,'skipped'=>m], 'detail' => [...]]
     * @throws \RuntimeException 基础设施/载荷损坏类异常（调用方按退避重试，3 次后 failed）
     */
    public function planEvent(\PDO $pdo, array $eventRow): array
    {
        $shopCode = (string)$eventRow['shop_code'];
        $eventId  = (string)$eventRow['event_id'];
        $now      = date('Y-m-d H:i:s');

        $payload = json_decode((string)($eventRow['payload'] ?? ''), true);
        if (!is_array($payload)) {
            // 载荷损坏：重试不会自愈，但按退避走满 3 次再 failed，全程留痕
            throw new \RuntimeException('E_PLAN_PAYLOAD_CORRUPT: 事件 payload 非 JSON（event_id=' . $eventId . '）');
        }

        $eventType = (string)($payload['eventType'] ?? ($eventRow['event_type'] ?? ''));
        if (!in_array($eventType, self::SUPPORTED_TYPES, true)) {
            // 未支持类型（P0 只有 make/rush）：不重试，落 skipped 留审计
            return $this->finish($pdo, $eventRow, $now, [], [], 'unsupported_type:' . $eventType);
        }

        $bizNo   = (string)($payload['bizRef']['bizNo'] ?? '');
        $tableNo = (string)($payload['bizRef']['tableNo'] ?? '');
        $source  = (string)($payload['sourceCode'] ?? 'unknown');

        // ---- 明细行：套餐主行（productId<=0）不承载菜品（legacy 行为），不入规划 ----
        $lines = [];
        foreach ((array)($payload['lines'] ?? []) as $ln) {
            if ((int)($ln['productId'] ?? 0) > 0) $lines[] = $ln;
        }
        if (!$lines) {
            return $this->finish($pdo, $eventRow, $now, [], [], 'no_lines');
        }

        // 客单是前台票：明确解析本店默认「小票机」，绝不走档口/后厨网口兜底。
        if ($eventType === 'guest') {
            return $this->planGuest($pdo, $eventRow, $now, $shopCode, $payload, $lines);
        }

        // ---- 解析上下文（批量查询，禁止 N+1）----
        $stalls   = $this->loadStalls($pdo, $shopCode);          // stall_id => 行（含打印机联表）
        $byCat    = $this->loadCategoryMatrix($pdo, $shopCode);  // category_id => [stall_id..]
        $itemRule = $this->loadItemRules($pdo, $shopCode);       // product_id => [stall_id => add|exclude]
        $fallback = $this->loadFallback($pdo, $shopCode);        // 默认档口（网口兜底打印机）
        $tableArea = $this->loadTableArea($pdo, $shopCode, $tableNo);

        // ---- 逐行解析 ----
        // $targets[target_key] => ticket 骨架；$skipRows[uk] => skip 行；$skipCount
        $targets = [];
        $skipRows = [];
        $this->lastDetail = [];

        foreach ($lines as $ln) {
            $lineId = (int)($ln['lineId'] ?? 0);
            $pid    = (int)($ln['productId'] ?? 0);
            $explicitStall = (int)($ln['stallId'] ?? 0);

            // ---- 四层解析（R-3.1）----
            if ($explicitStall > 0) {
                $sidList = [$explicitStall];
                $via = 'explicit';
            } else {
                $sidList = $byCat[(int)($ln['categoryId'] ?? 0)] ?? [];
                $via = 'category_matrix';
                // ② 单品例外：先按 exclude 剔除、再按 add 追加（分类规则不动）
                if (isset($itemRule[$pid])) {
                    $sidList = $this->applyItemRules($sidList, $itemRule[$pid]);
                    $via = 'item_map';
                }
            }
            $this->lastDetail[] = 'line:' . $lineId . '@' . $via . '=[' . implode(',', $sidList) . ']';

            // ---- 逐候选档口判定（§5.2 跳过语义）----
            $placed = false;
            $blockedRule = false;   // 命中规则性排除（停业/auto_print=0/区域/份数0）→ 不许兜底
            $lineSkipped = false;   // 本行已产生档口级 skip 行（无目标时不再补 none 行，防双重计数）
            foreach ($sidList as $sid) {
                $tk = 'stall:' . $sid;
                if (!isset($stalls[$sid])) {
                    $skipRows[$tk] = ['target_key' => $tk, 'skip_reason' => 'stall_closed'];
                    $lineSkipped = true;
                    $blockedRule = true;
                    continue;
                }
                $s = $stalls[$sid];
                if ((string)$s['status'] !== '营业中') {
                    // 档口停业：规则性跳过（不出票、不兜底）
                    $skipRows[$tk] = ['target_key' => $tk, 'skip_reason' => 'stall_closed'];
                    $lineSkipped = true;
                    $blockedRule = true;
                    continue;
                }
                if ((int)$s['auto_print'] !== 1) {
                    $skipRows[$tk] = ['target_key' => $tk, 'skip_reason' => 'auto_print_off'];
                    $lineSkipped = true;
                    $blockedRule = true;
                    continue;
                }
                if (!$this->areaHit((string)($s['areas'] ?? ''), $tableArea)) {
                    // 桌台区域不在档口范围（有意排除，同 legacy）
                    $skipRows[$tk] = ['target_key' => $tk, 'skip_reason' => 'area_filtered'];
                    $lineSkipped = true;
                    $blockedRule = true;
                    continue;
                }
                // 份数矩阵（R-3.2）：tbl_stalls.copies 夹取 0~3，0=不打印
                $copies = max(0, min(3, (int)($s['copies'] ?? 1)));
                if ($copies === 0) {
                    $skipRows[$tk] = ['target_key' => $tk, 'skip_reason' => 'zero_copies'];
                    $lineSkipped = true;
                    $blockedRule = true;
                    continue;
                }
                $dest = $this->printerDestination($s);
                if ($dest === null) {
                    // 未绑定打印机 / 打印机不可用（无网口地址也无本机名）
                    $skipRows[$tk] = ['target_key' => $tk, 'skip_reason' => 'no_printer'];
                    $lineSkipped = true;
                    continue;   // 不算规则排除：可能其他候选档口可用
                }
                if ((int)$dest['printer_id'] > 0 && (int)($s['pen'] ?? 1) !== 1) {
                    $skipRows[$tk] = ['target_key' => $tk, 'skip_reason' => 'printer_disabled'];
                    $lineSkipped = true;
                    continue;
                }
                // 命中：并入该目标的票（split_mode=stall → 同目标合并一票，bucket=all）
                $targets[$tk] = $targets[$tk] ?? [
                    'target_key' => $tk, 'printer_id' => (int)$dest['printer_id'],
                    'route' => $dest['route'], 'copies' => $copies,
                    'ip' => (string)$dest['ip'], 'port' => (int)$dest['port'],
                    'local_name' => (string)$dest['local_name'],
                    'target_agent_id' => (string)$dest['target_agent_id'],
                    'stall_name' => (string)$s['name'], 'lines' => [],
                ];
                $targets[$tk]['lines'][] = $ln;
                $placed = true;
                break;   // 一行只落一个目标（legacy：同一菜品只进一个档口票）
            }

            // ---- ④ 默认档口兜底：只补「未配置」，不补「被规则排除」（legacy 同源）----
            if (!$placed && !$blockedRule && $fallback !== null) {
                $tk = 'printer:' . $fallback['printer_id'];
                $targets[$tk] = $targets[$tk] ?? [
                    'target_key' => $tk, 'printer_id' => (int)$fallback['printer_id'],
                    'route' => 'net', 'copies' => 1,
                    'ip' => (string)$fallback['ip'], 'port' => (int)$fallback['port'],
                    'local_name' => '', 'target_agent_id' => '',
                    'stall_name' => (string)$fallback['name'], 'lines' => [],
                ];
                $targets[$tk]['lines'][] = $ln;
                $placed = true;
            }

            if (!$placed && !$lineSkipped) {
                // 整行无候选可判（无显式/无矩阵/无例外，且无兜底）：逐行落 skipped
                //（target_key=none + line 桶，保证 uk_item 唯一；档口级 skip 已记录时不补，防双重计数）
                $uk = 'none|line:' . $lineId;
                $skipRows[$uk] = ['target_key' => 'none', 'skip_reason' => 'no_target', 'bucket' => 'line:' . $lineId];
            }
        }

        // 退菜单/撤菜单是「前后台双路由」：后厨档口按分类出票，同时给前台小票机一份。
        // 前台解析失败只记录 skipped，不阻断后厨出票。
        if (in_array($eventType, ['refund', 'cancel'], true)) {
            $front = $this->frontPrinterDestination($pdo, $shopCode);
            if (isset($front['error'])) {
                $skipRows['front:' . $front['error']] = [
                    'target_key' => 'front:' . $front['error'],
                    'skip_reason' => $front['error'],
                ];
            } else {
                $targets['front:' . $front['printer_id']] = [
                    'target_key' => 'front:' . $front['printer_id'],
                    'printer_id' => (int)$front['printer_id'],
                    'route' => $front['route'],
                    'copies' => 1,
                    'ip' => (string)$front['ip'],
                    'port' => (int)$front['port'],
                    'local_name' => (string)$front['local_name'],
                    'target_agent_id' => (string)$front['target_agent_id'],
                    'stall_name' => '前台',
                    'lines' => $lines,
                ];
            }
        }

        // ---- 生成票面数据骨架（R-3.5：一律走 ReceiptJsonBuilder）----
        $order = ['OrderNo' => $bizNo, 'TableNo' => $tableNo, 'pickupNo' => ''];
        $eventLike = [
            'eventType' => $eventType, 'occurredAt' => (string)($payload['occurredAt'] ?? $now),
            'operatorName' => (string)($payload['operatorName'] ?? ''),
            'reason' => (string)($payload['reason'] ?? ''),
        ];
        $plannedRows = [];
        $feedCol = self::columnExists($pdo, 'tbl_printers', 'feed_lines');
        $bindCol = self::columnExists($pdo, 'tbl_printers', 'bound_machine_code');
        foreach ($targets as $tk => $t) {
            // 副标题 = 档口名（契约 §6.3 示例 subtitle）
            $ev = $eventLike + ['subtitle' => $t['stall_name'] !== '' ? $t['stall_name'] : ''];
            $receipt = ReceiptJsonBuilder::build($ev, $order, $t['lines']);
            $feed = 3;
            if ($feedCol && $t['printer_id'] > 0) {
                $fl = $pdo->prepare('SELECT feed_lines FROM tbl_printers WHERE id = ?');
                $fl->execute([(int)$t['printer_id']]);
                $feed = max(0, min(10, (int)($fl->fetchColumn() ?: 3)));
            }
            if ($t['route'] === 'local') {
                // R-3.6：local 任务必写 6 字段
                $plannedRows[] = $t + [
                    'payload' => json_encode($receipt, JSON_UNESCAPED_UNICODE),
                    'payload_format' => 'receipt_json', 'payload_version' => 1,
                    'target_ip' => '', 'target_port' => 0, 'feed_lines' => $feed,
                    'target_agent_id' => $bindCol ? $t['target_agent_id'] : '',
                ];
            } else {
                $plannedRows[] = $t + [
                    'payload' => base64_encode(EscPosRenderer::render($receipt, [
                        'paperWidth' => 80, 'feedLines' => $feed,
                    ])),
                    'payload_format' => 'escpos_raw', 'payload_version' => 1,
                    // 网口任务必须落实际目标地址；skeleton 里字段名是 ip/port，
                    // tbl_print_tasks 落库读的是 target_ip/target_port，缺这一步会生成空目标任务。
                    'target_ip' => (string)($t['ip'] ?? ''),
                    'target_port' => (int)($t['port'] ?? 0),
                    'target_agent_id' => '',
                ];
            }
        }

        return $this->finish($pdo, $eventRow, $now, $plannedRows, $skipRows, '');
    }

    /**
     * 客单规划：只投本店默认小票机（前台），不参与档口矩阵、不使用后厨兜底。
     */
    private function planGuest(\PDO $pdo, array $eventRow, string $now, string $shopCode,
                               array $payload, array $lines): array
    {
        $front = $this->frontPrinterDestination($pdo, $shopCode);
        if (isset($front['error'])) {
            error_log('PRINT_FRONT_AGENT_MISSING shop=' . $shopCode . ' reason=' . $front['error']);
            return $this->finish($pdo, $eventRow, $now, [],
                [['target_key' => 'front:' . $front['error'], 'skip_reason' => $front['error']]],
                $front['error']);
        }

        $order = [
            'OrderNo' => (string)($payload['bizRef']['bizNo'] ?? ''),
            'TableNo' => (string)($payload['bizRef']['tableNo'] ?? ''),
            'pickupNo' => '',
        ];
        $receipt = ReceiptJsonBuilder::build([
            'eventType' => 'guest',
            'occurredAt' => (string)($payload['occurredAt'] ?? $now),
            'operatorName' => (string)($payload['operatorName'] ?? ''),
            'reason' => (string)($payload['reason'] ?? ''),
            'subtitle' => '前台',
        ], $order, $lines);

        if ($front['route'] === 'local') {
            $row = [
                'target_key' => 'printer:' . $front['printer_id'],
                'printer_id' => (int)$front['printer_id'],
                'route' => 'local',
                'copies' => 1,
                'ip' => '', 'port' => 0,
                'target_ip' => '', 'target_port' => 0,
                'local_name' => (string)$front['local_name'],
                'target_agent_id' => (string)$front['target_agent_id'],
                'stall_name' => '前台',
                'payload' => json_encode($receipt, JSON_UNESCAPED_UNICODE),
                'payload_format' => 'receipt_json',
                'payload_version' => 1,
                'feed_lines' => 3,
            ];
        } else {
            $feed = 3;
            if (self::columnExists($pdo, 'tbl_printers', 'feed_lines')) {
                $fl = $pdo->prepare('SELECT feed_lines FROM tbl_printers WHERE id = ?');
                $fl->execute([(int)$front['printer_id']]);
                $feed = max(0, min(10, (int)($fl->fetchColumn() ?: 3)));
            }
            $row = [
                'target_key' => 'printer:' . $front['printer_id'],
                'printer_id' => (int)$front['printer_id'],
                'route' => 'net',
                'copies' => 1,
                'ip' => (string)$front['ip'], 'port' => (int)$front['port'],
                'target_ip' => (string)$front['ip'], 'target_port' => (int)$front['port'],
                'local_name' => '',
                'target_agent_id' => '',
                'stall_name' => '前台',
                'payload' => base64_encode(EscPosRenderer::render($receipt, [
                    'paperWidth' => 80, 'feedLines' => $feed,
                ])),
                'payload_format' => 'escpos_raw',
                'payload_version' => 1,
                'feed_lines' => $feed,
            ];
        }
        return $this->finish($pdo, $eventRow, $now, [$row], [], '');
    }

    /**
     * 前台小票机：启用且默认的 type=小票机。
     * USB/蓝牙必须有本机名 + 10 分钟内的心跳（收银代理在线），否则明确 no_front_agent；
     * 任何情况下都不回退到后厨网口机。
     */
    private function frontPrinterDestination(\PDO $pdo, string $shopCode): array
    {
        $hasBind = self::columnExists($pdo, 'tbl_printers', 'bound_machine_code');
        $st = $pdo->prepare(
            "SELECT id, name, connection, address, local_name"
            . ($hasBind ? ", bound_machine_code" : "") . " FROM tbl_printers
              WHERE shop_code = ? AND enabled = 1 AND type = '小票机'
              ORDER BY is_default DESC, id ASC LIMIT 1");
        $st->execute([$shopCode]);
        $p = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$p) return ['error' => 'no_front_printer'];

        $conn = (string)$p['connection'];
        $localName = trim((string)$p['local_name']);
        if ($conn === '网口') {
            $net = $this->parseNetAddress((string)$p['address']);
            if ($net === null) return ['error' => 'no_front_address'];
            return ['route' => 'net', 'printer_id' => (int)$p['id'],
                'ip' => $net[0], 'port' => $net[1], 'local_name' => '', 'target_agent_id' => ''];
        }

        if ($localName === '') return ['error' => 'no_front_local_name'];
        // 显式绑定优先：USB 小票机绑定哪台收银机，就把 local 任务投给哪台。
        // 兼容旧配置：未绑定时才用 10 分钟内心跳的代理。
        $bound = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($p['bound_machine_code'] ?? '')));
        if ($bound !== '') {
            return ['route' => 'local', 'printer_id' => (int)$p['id'], 'ip' => '', 'port' => 0,
                'local_name' => $localName, 'target_agent_id' => $bound];
        }
        $hb = $pdo->prepare(
            'SELECT machine_code FROM tbl_print_agent_heartbeat
              WHERE shop_code = ? AND last_beat_at >= ? ORDER BY last_beat_at DESC LIMIT 1');
        $hb->execute([$shopCode, date('Y-m-d H:i:s', time() - 600)]);
        $agent = (string)($hb->fetchColumn() ?: '');
        if ($agent === '') return ['error' => 'no_front_agent'];
        return ['route' => 'local', 'printer_id' => (int)$p['id'], 'ip' => '', 'port' => 0,
            'local_name' => $localName, 'target_agent_id' => $agent];
    }

    // ============================================================
    // 落库（R-3.3：plan_items + print_tasks + 事件回写 同事务——由调用方包事务）
    // ============================================================

    private function finish(\PDO $pdo, array $eventRow, string $now, array $planned, array $skips, string $planError): array
    {
        $shopCode = (string)$eventRow['shop_code'];
        $eventId  = (string)$eventRow['event_id'];
        $eventType = (string)($eventRow['event_type'] ?? '');
        $bizNo = '';
        $payload = json_decode((string)($eventRow['payload'] ?? ''), true);
        if (is_array($payload)) $bizNo = (string)($payload['bizRef']['bizNo'] ?? '');

        $insItem = $pdo->prepare(
            'INSERT INTO tbl_print_plan_items
               (shop_code, event_id, target_key, ticket_type, split_bucket, decision,
                skip_reason, printer_id, route, copies, task_id, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE decision=VALUES(decision), skip_reason=VALUES(skip_reason),
                printer_id=VALUES(printer_id), route=VALUES(route), copies=VALUES(copies),
                task_id=VALUES(task_id)');
        $insTask = $pdo->prepare(
            'INSERT INTO tbl_print_tasks
               (shop_code, doc_type, ref, event_id, target_key, ticket_type, split_bucket,
                route, printer_id, target_ip, target_port, local_name, target_agent_id,
                payload, payload_format, payload_version, copies, status, attempts, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, 0, ?)');

        // skipped 行（全量落库，R-3.3/R-3.7）
        foreach ($skips as $sk) {
            $insItem->execute([$shopCode, $eventId, (string)$sk['target_key'], $eventType,
                (string)($sk['bucket'] ?? 'all'), 'skipped', (string)$sk['skip_reason'],
                0, '', 0, 0, $now]);
        }

        // planned 行 + 任务
        foreach ($planned as $p) {
            $insTask->execute([$shopCode, $eventType, $bizNo, $eventId, $p['target_key'],
                $eventType, 'all', $p['route'], (int)$p['printer_id'],
                (string)($p['target_ip'] ?? ''), (int)($p['target_port'] ?? 0),
                (string)$p['local_name'], (string)$p['target_agent_id'],
                (string)$p['payload'], (string)$p['payload_format'],
                (int)$p['copies'], 'pending', $now]);
            $taskId = (int)$pdo->lastInsertId();
            $insItem->execute([$shopCode, $eventId, $p['target_key'], $eventType, 'all',
                'planned', '', (int)$p['printer_id'], $p['route'], (int)$p['copies'], $taskId, $now]);
        }

        // ---- 事件回写（R-3.3/R-3.4）：planned 或 skipped 终态，不重试 ----
        $plannedN = count($planned);
        $skippedN = count($skips);
        if ($plannedN === 0 && $skippedN === 0 && $planError === '') {
            $planError = 'no_target';
        }
        $status = $plannedN > 0 ? 'planned' : 'skipped';
        $summary = json_encode(['planned' => $plannedN, 'skipped' => $skippedN], JSON_UNESCAPED_UNICODE);
        $upd = $pdo->prepare(
            "UPDATE tbl_print_events
                SET plan_status = ?, plan_summary = ?, plan_error = ?, planned_at = ?,
                    plan_lease_until = NULL
              WHERE id = ?");
        $upd->execute([$status, $summary, mb_substr($planError, 0, 250), $now, (int)$eventRow['id']]);

        return ['status' => $status, 'summary' => ['planned' => $plannedN, 'skipped' => $skippedN],
            'detail' => $this->lastDetail];
    }

    // ============================================================
    // 上下文加载与规则判定
    // ============================================================

    /** 本店档口（全量，含停业/关自动出单——跳过判定要用），联出绑定打印机 */
    private function loadStalls(\PDO $pdo, string $shopCode): array
    {
        $rows = $pdo->prepare(
            'SELECT s.id, s.name, s.printer_id, s.status, s.auto_print, s.copies, s.areas,
                    p.connection AS conn, p.address AS addr, p.enabled AS pen,
                    p.local_name AS plocal, p.status AS pstatus
               FROM tbl_stalls s
               LEFT JOIN tbl_printers p ON p.id = s.printer_id
              WHERE s.shop_code = ?');
        $rows->execute([$shopCode]);
        $out = [];
        foreach ($rows->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['id']] = $r;
        }
        return $out;
    }

    /** 分类→档口矩阵：category_id => [stall_id..] */
    private function loadCategoryMatrix(\PDO $pdo, string $shopCode): array
    {
        $st = $pdo->prepare(
            'SELECT stall_id, category_id FROM stall_category_map
              WHERE shop_code = ? AND category_id > 0');
        $st->execute([$shopCode]);
        $out = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['category_id']][] = (int)$r['stall_id'];
        }
        return $out;
    }

    /** 单品例外：product_id => [stall_id => add|exclude] */
    private function loadItemRules(\PDO $pdo, string $shopCode): array
    {
        $st = $pdo->prepare(
            'SELECT product_id, stall_id, action FROM stall_item_map WHERE shop_code = ?');
        $st->execute([$shopCode]);
        $out = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['product_id']][(int)$r['stall_id']]
                = (string)$r['action'] === 'exclude' ? 'exclude' : 'add';
        }
        return $out;
    }

    /** 默认档口（P0）：本店启用中的网口打印机兜底，优先默认机（legacy kitchenFallbackTarget 同源） */
    private function loadFallback(\PDO $pdo, string $shopCode): ?array
    {
        $st = $pdo->prepare(
            "SELECT id, name, address FROM tbl_printers
              WHERE shop_code = ? AND enabled = 1 AND connection = '网口'
                AND address IS NOT NULL AND address <> ''
              ORDER BY is_default DESC, id ASC");
        $st->execute([$shopCode]);
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $p) {
            $addr = $this->parseNetAddress((string)$p['address']);
            if ($addr === null) continue;
            return ['printer_id' => (int)$p['id'], 'name' => (string)$p['name'],
                'ip' => $addr[0], 'port' => $addr[1]];
        }
        return null;
    }

    /** 订单桌台区域（档口 areas 规则判定依据）；取不到返回空串（= 不限区域） */
    private function loadTableArea(\PDO $pdo, string $shopCode, string $tableNo): string
    {
        if ($tableNo === '') return '';
        $st = $pdo->prepare(
            'SELECT Area FROM tbl_tables WHERE shop_code = ? AND TableNo = ? ORDER BY Id ASC LIMIT 1');
        $st->execute([$shopCode, $tableNo]);
        return (string)$st->fetchColumn();
    }

    /**
     * 档口绑定打印机的投递目的地：net（网口+地址）/ local（USB/蓝牙+本机名）/ null（不可用）。
     * P0 的 target_agent_id 取 bound_machine_code（P1 列，不存在时由调用方清空）。
     */
    private function printerDestination(array $stallRow): ?array
    {
        $conn = (string)($stallRow['conn'] ?? '');
        $addr = (string)($stallRow['addr'] ?? '');
        $localName = (string)($stallRow['plocal'] ?? '');
        if ($conn === '网口') {
            $net = $this->parseNetAddress($addr);
            if ($net !== null) {
                return ['route' => 'net', 'printer_id' => (int)$stallRow['printer_id'],
                    'ip' => $net[0], 'port' => $net[1], 'local_name' => '', 'target_agent_id' => ''];
            }
        }
        if ($localName !== '') {
            return ['route' => 'local', 'printer_id' => (int)$stallRow['printer_id'],
                'ip' => '', 'port' => 0, 'local_name' => $localName, 'target_agent_id' => ''];
        }
        return null;
    }

    /** 档口 areas 规则：空配置或取不到区域一律放行（legacy stallAreaHit 同源） */
    private function areaHit(string $areas, string $area): bool
    {
        if (trim($areas) === '' || trim($area) === '') return true;
        foreach (explode(',', $areas) as $a) {
            if (trim($a) === trim($area)) return true;
        }
        return false;
    }

    /** 单品例外：先 exclude 剔除、再 add 追加（legacy applyItemStallRules 同源） */
    private function applyItemRules(array $sidList, array $rules): array
    {
        $out = [];
        foreach ($sidList as $sid) {
            $sid = (int)$sid;
            if (($rules[$sid] ?? '') === 'exclude') continue;
            if (!in_array($sid, $out, true)) $out[] = $sid;
        }
        foreach ($rules as $sid => $act) {
            $sid = (int)$sid;
            if ($act === 'add' && !in_array($sid, $out, true)) $out[] = $sid;
        }
        return $out;
    }

    /** 网口地址解析 ip[:port]（legacy parseNetAddress 同源，默认 9100） */
    private function parseNetAddress(string $address, int $defaultPort = 9100): ?array
    {
        $address = trim($address);
        if ($address === '') return null;
        if (strpos($address, '/') !== false) $address = strstr($address, '/', true);   // "ip/备注"
        if (strpos($address, ':') !== false) {
            $p = strrpos($address, ':');
            $ip = trim(substr($address, 0, $p));
            $port = (int)substr($address, $p + 1);
        } else {
            $ip = $address;
            $port = $defaultPort;
        }
        $ip = filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
        if ($ip === '' || $port <= 0 || $port > 65535) return null;
        return [$ip, $port];
    }

    /** P1 规则列存在性检测（缓存）：tbl_printers.feed_lines / bound_machine_code */
    public static function columnExists(\PDO $pdo, string $table, string $column): bool
    {
        $key = $table . '.' . $column;
        if (array_key_exists($key, self::$colCache)) return self::$colCache[$key];
        $st = $pdo->prepare('SHOW COLUMNS FROM `' . str_replace('`', '', $table) . '` LIKE ?');
        $st->execute([$column]);
        return self::$colCache[$key] = (bool)$st->fetch();
    }
}
