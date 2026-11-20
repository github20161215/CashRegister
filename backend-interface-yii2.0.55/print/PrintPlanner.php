<?php

declare(strict_types=1);

namespace app\print;

use app\services\print\StallRoutingResolver;

require_once __DIR__ . '/FrontDocTypes.php';
require_once __DIR__ . '/StallTicketRules.php';
require_once __DIR__ . '/TicketTemplateRegistry.php';
require_once __DIR__ . '/../services/print/StallRoutingResolver.php';
require_once __DIR__ . '/TicketFieldLabels.php';
require_once __DIR__ . '/ReceiptContext.php';
require_once __DIR__ . '/ReceiptJsonBuilder.php';
require_once __DIR__ . '/EscPosRenderer.php';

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
 *      例外（2026-11-17）：制作单/催菜单在门店已配置档口路由、且菜品分类明确
 *      但未勾选任何档口时**不兜底**（skipped=unmapped_item），避免后厨多收一张
 *      「默认制作单」；全店无档口配置或分类缺失时仍兜底，兼容单机门店。
 *
 * 份数矩阵（2026-11-19）：后厨类读 stall_ticket_rules 按 make/refund_cancel/
 * transfer_merge/rush 的独立开关与份数（1..5）；旧 tbl_stalls.copies 只作为迁移来源。
 * 前台类/系统类固定 1 份。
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
    /**
     * Planner 支持的事件类型（退菜单/撤菜单与制作单共用档口路由）。
     * 2026-11-18：settle/prebill/recharge 只出前台小票（不参与档口路由），
     * 与 guest 一样按模板类型 settle/recharge 出票。
     */
    public const SUPPORTED_TYPES = [
        'make', 'rush', 'refund', 'cancel', 'transfer', 'merge', 'table_change',
        'guest', 'settle', 'prebill', 'recharge',
    ];

    /** 前台单据（单张，不走档口矩阵） */
    public const FRONT_DOC_TYPES = ['guest', 'settle', 'prebill', 'recharge'];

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
        if (!$lines && $eventType !== 'recharge') {
            return $this->finish($pdo, $eventRow, $now, [], [], 'no_lines');
        }

        // 前台单张票（客单/结账单/预结单/充值单）：只投本店默认小票机，
        // 绝不走档口/后厨网口兜底。
        if (in_array($eventType, self::FRONT_DOC_TYPES, true)) {
            return $this->planFrontDocument($pdo, $eventRow, $now, $shopCode, $payload, $lines);
        }

        // ---- 解析上下文（批量查询，禁止 N+1）----
        $stalls   = $this->loadStalls($pdo, $shopCode);          // stall_id => 行（含打印机联表）
        $stallRulesRaw = StallTicketRules::loadForShop($pdo, $shopCode); // stall_id => [docType => row]
        $ruleKey = StallTicketRules::keyForEventType($eventType);
        $stallPrinters = $this->loadStallPrinters($pdo, $shopCode); // stall_id => [绑定打印机..]
        $byCat    = StallRoutingResolver::loadCategoryMatrix($pdo, $shopCode);  // category_id => [stall_id..]
        $itemRule = StallRoutingResolver::loadItemRules($pdo, $shopCode);       // product_id => [stall_id => add|exclude]
        $fallback = $this->loadFallback($pdo, $shopCode);        // 默认档口（网口兜底打印机）
        $tableArea = $this->loadTableArea($pdo, $shopCode, $tableNo);
        $stage    = (string)($payload['stage'] ?? '');
        $kdsRoutes = $stage !== '' ? $this->loadStageRoutes($pdo, $shopCode, $stage) : [];
        $templates = $stage !== '' ? $this->loadTemplates($pdo, $shopCode) : [];
        // 门店是否配置过档口路由（分类矩阵 / 单品例外任一非空）。有配置时，未勾选
        // 档口的菜品视为「有意不出后厨票」；全店都没配置才按单机模式兜底。
        $hasStallRouting = $byCat !== [] || $itemRule !== [];
        // frontOnly：stage_return 关闭但前台退款/撤台副本开启时，OrderReversalService
        // 仍会创建事件；此时只允许前台路由，不能再次生成后厨档口任务。
        $frontOnly = !empty($payload['frontOnly']);

        // ---- 逐行解析 ----
        // $targets[target_key] => ticket 骨架；$skipRows[uk] => skip 行；$skipCount
        $targets = [];
        $skipRows = [];
        $this->lastDetail = [];

        if (!$frontOnly) {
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
                    $sidList = StallRoutingResolver::applyItemRules($sidList, $itemRule[$pid]);
                    $via = 'item_map';
                }
            }
            $this->lastDetail[] = 'line:' . $lineId . '@' . $via . '=[' . implode(',', $sidList) . ']';

            // ---- KDS 阶段/档口路由优先（B5-12）：命中后不再走档口/打印机回退规则 ----
            if ($kdsRoutes) {
                $route = $this->matchStageRoute($kdsRoutes, $sidList);
                if ($route !== null) {
                    $tk = 'kds:' . $stage . ':' . (int)$route['stall_id'] . ':' . (int)$route['printer_id'];
                    // 档口单据规则：阶段路由同样受 make/rush/refund_cancel/transfer_merge 控制；
                    // 未勾选时记录 doc_disabled，不回退默认机/前台机。
                    // stall_id=0 的通配阶段路由聚合本行全部候选档口，份数取已启用规则
                    // 的最大值（多档口不同份数不能退化成 1 份，否则聚合任务少打）。
                    $ruleSids = (int)$route['stall_id'] > 0 ? [(int)$route['stall_id']] : array_map('intval', $sidList);
                    [$ruleCopies, $anyRuleEnabled] = $this->stageRouteRule(
                        $stallRulesRaw, $stalls, $ruleSids, $eventType);
                    if ($ruleKey !== '' && $ruleSids && !$anyRuleEnabled) {
                        $skipRows[$tk] = [
                            'target_key' => $tk, 'skip_reason' => 'doc_disabled',
                            'stall_id' => (int)$route['stall_id'],
                            'template_id' => (int)$route['template_id'],
                            'config_source' => 'kds_stage',
                        ];
                        $lineSkipped = true;
                        continue;
                    }
                    $dest = (int)$route['printer_id'] > 0
                        ? $this->printerDestinationById($pdo, $shopCode, (int)$route['printer_id'])
                        : null;
                    if ($dest === null) {
                        $skipRows[$tk] = [
                            'target_key' => $tk, 'skip_reason' => 'no_printer',
                            'stall_id' => (int)$route['stall_id'],
                            'template_id' => (int)$route['template_id'],
                            'config_source' => 'kds_stage',
                        ];
                        $lineSkipped = true;
                    } else {
                        // 模板停用/不存在时不套用票面；任务快照记录实际生效的模板（0=默认票面），
                        // 避免历史任务显示「用了模板」但内容仍是默认票面的审计歧义。
                        $tplId = (int)$route['template_id'];
                        $tplOn = $tplId > 0 && isset($templates[$tplId]);
                        if (isset($targets[$tk])) {
                            // 同一通配阶段路由会聚合多行/多档口：份数取各行的最大需求，
                            // 不能只沿用首行，否则后续档口的高份数会被丢掉。
                            $targets[$tk]['copies'] = max((int)$targets[$tk]['copies'], $ruleCopies);
                        } else {
                            $targets[$tk] = [
                                'target_key' => $tk, 'printer_id' => (int)$dest['printer_id'],
                                'route' => $dest['route'], 'copies' => $ruleCopies,
                                'ip' => (string)$dest['ip'], 'port' => (int)$dest['port'],
                                'local_name' => (string)$dest['local_name'],
                                'target_agent_id' => (string)$dest['target_agent_id'],
                                'stall_name' => (string)($route['stall_name'] ?? ('KDS-' . $stage)),
                                'stall_id' => (int)$route['stall_id'],
                                'template_id' => $tplOn ? $tplId : 0,
                                'template_name' => $tplOn ? (string)($route['template_name'] ?? '') : '',
                                'config_source' => 'kds_stage',
                                'lines' => [],
                            ];
                        }
                        $targets[$tk]['lines'][] = $ln;
                    }
                    continue;
                }
            }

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
                // 单据规则（2026-11-19）：四类独立开关 + 独立份数 1..5。
                // 未勾选时明确 doc_disabled，不生成任务、不回退前台/其它档口机。
                $rule = $this->stallRuleForEvent($stallRulesRaw, $s, $eventType);
                if ($ruleKey !== '' && empty($rule['enabled'])) {
                    $skipRows[$tk] = ['target_key' => $tk, 'skip_reason' => 'doc_disabled'];
                    $lineSkipped = true;
                    $blockedRule = true;
                    continue;
                }
                $copies = max(1, min(5, (int)($rule['copies'] ?? 1)));
                // 多对多：档口可绑定多台打印机；该行同时进入全部可用打印机。
                $printerRows = $stallPrinters[$sid] ?? null;
                if ($printerRows === null) {
                    // 无多对多记录：回退到主打印机兼容列
                    $printerRows = [[
                        'printer_id' => (int)$s['printer_id'],
                        'conn' => (string)($s['conn'] ?? ''),
                        'addr' => (string)($s['addr'] ?? ''),
                        'plocal' => (string)($s['plocal'] ?? ''),
                        'pen' => (int)($s['pen'] ?? 1),
                    ]];
                }
                $placedAny = false;
                foreach ($printerRows as $pr) {
                    if ((int)($pr['pen'] ?? 1) !== 1) {
                        $pkt = 'stall:' . $sid . ':p' . (int)$pr['printer_id'];
                        $skipRows[$pkt] = ['target_key' => $pkt, 'skip_reason' => 'printer_disabled'];
                        $lineSkipped = true;
                        continue;
                    }
                    $dest = $this->printerDestination($pr);
                    if ($dest === null) continue;
                    $pkt = count($printerRows) > 1
                        ? 'stall:' . $sid . ':p' . (int)$dest['printer_id']
                        : $tk;
                    $targets[$pkt] = $targets[$pkt] ?? [
                        'target_key' => $pkt, 'printer_id' => (int)$dest['printer_id'],
                        'route' => $dest['route'], 'copies' => $copies,
                        'ip' => (string)$dest['ip'], 'port' => (int)$dest['port'],
                        'local_name' => (string)$dest['local_name'],
                        'target_agent_id' => (string)$dest['target_agent_id'],
                        'stall_name' => (string)$s['name'], 'lines' => [],
                        'stall_id' => (int)$sid, 'template_id' => 0, 'template_name' => '',
                        'config_source' => $stage !== '' ? 'kds_fallback' : 'stall_fallback',
                    ];
                    $targets[$pkt]['lines'][] = $ln;
                    $placedAny = true;
                }
                if (!$placedAny) {
                    // 已匹配到档口，但该档口未绑定可用打印机。
                    // 这是「规则性排除」：菜品已经被分配给这个档口，不能再由默认
                    // 打印机兜底，否则会把炖菜的票打到热菜机上（2026-11-16 反馈）。
                    // 仍继续检查其他候选档口；只有所有候选都不可用时才不兜底。
                    $skipRows[$tk] = ['target_key' => $tk, 'skip_reason' => 'no_printer'];
                    $lineSkipped = true;
                    $blockedRule = true;
                    continue;
                }
                $placed = true;
                break;   // 一行只落一个档口，但进入该档口绑定的全部打印机
            }

            // ---- ④ 默认档口兜底：只补「未配置」，不补「被规则排除」（legacy 同源）----
            // 2026-11-17 现场反馈：门店已按档口勾选菜品后，未勾选的菜又走默认网口机
            // 打出一张「默认制作单」，后厨一次收到两张。制作单/催菜单在**已有档口路由
            // 配置**时不再兜底——分类明确但未勾选档口的菜不出票（skipped=unmapped_item）；
            // 全店从未配置过档口（单机模式）时才保留默认机兜底。只要本店配置过
            // 档口路由，制作单/催菜单就只允许命中档口；分类未知或未勾选档口的
            // 菜品必须跳过，不能再次投到默认机生成第二张“前台制作单”。
            $kitchenEvent = in_array($eventType, ['make', 'rush', 'transfer', 'merge', 'table_change'], true);
            $suppressFallback = $kitchenEvent && $hasStallRouting;
            if (!$placed && !$blockedRule && $fallback !== null && !$suppressFallback) {
                $tk = 'printer:' . $fallback['printer_id'];
                $targets[$tk] = $targets[$tk] ?? [
                    'target_key' => $tk, 'printer_id' => (int)$fallback['printer_id'],
                    'route' => 'net', 'copies' => 1,
                    'ip' => (string)$fallback['ip'], 'port' => (int)$fallback['port'],
                    'local_name' => '', 'target_agent_id' => '',
                    'stall_name' => (string)$fallback['name'], 'lines' => [],
                    'stall_id' => 0, 'template_id' => 0, 'template_name' => '',
                    'config_source' => $stage !== '' ? 'kds_fallback' : 'stall_fallback',
                ];
                $targets[$tk]['lines'][] = $ln;
                $placed = true;
            }

            if (!$placed && !$lineSkipped) {
                // 整行无候选可判（无显式/无矩阵/无例外，且无兜底）：逐行落 skipped
                //（target_key=none + line 桶，保证 uk_item 唯一；档口级 skip 已记录时不补，防双重计数）
                $uk = 'none|line:' . $lineId;
                $skipRows[$uk] = [
                    'target_key' => 'none',
                    'skip_reason' => $suppressFallback ? 'unmapped_item' : 'no_target',
                    'bucket' => 'line:' . $lineId,
                ];
            }
        }
        }

        // 退菜单/撤菜单是「前后台双路由」：后厨档口按分类出票，同时给前台小票机一份。
        // 前台副本受 front_doc_types.refund_cancel 控制；前台解析/开关失败只记录
        // skipped，不阻断后厨出票，也不影响退菜/撤台业务本身。
        $frontDisabled = false;
        if (in_array($eventType, ['refund', 'cancel'], true)) {
            $gate = $this->frontDocGate($pdo, $shopCode, $eventType);
            $frontDisabled = $gate['has_printer'] === true && !$gate['enabled'];
            if ($frontDisabled) {
                $skipRows['front:front_doc_disabled'] = [
                    'target_key' => 'front:front_doc_disabled',
                    'skip_reason' => 'front_doc_disabled',
                ];
            } else {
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
                        'stage' => $stage,
                        'stall_id' => 0,
                        'template_id' => 0,
                        'template_name' => '',
                        'config_source' => 'front',
                    ];
                }
            }
        }

        // ---- 生成票面数据骨架（R-3.5：一律走 ReceiptJsonBuilder）----
        $order = ['OrderNo' => $bizNo, 'TableNo' => $tableNo, 'pickupNo' => ''];
        $eventLike = [
            'eventType' => $eventType, 'occurredAt' => (string)($payload['occurredAt'] ?? $now),
            'operatorName' => (string)($payload['operatorName'] ?? ''),
            'reason' => (string)($payload['reason'] ?? ''),
        ];
        $shopInfo = $this->loadShopInfo($pdo, $shopCode);
        $ticketType = ReceiptContext::ticketType($eventType);
        $locale = TicketFieldLabels::normalizeLocale((string)($payload['locale'] ?? ''));

        // 撤单/退单共用 cancel_refund 模板：只作用于前台票（后厨联仍是后厨制作版式）。
        // 版式损坏/图片不可读 → 抛异常，整事件零出纸（fail-closed）。
        $frontOpts = null;
        if (in_array($eventType, ['refund', 'cancel'], true)) {
            $crLayout = $this->loadTicketLayout($pdo, $shopCode, 0, 'cancel_refund');
            if ($crLayout !== null) {
                $img = $this->ticketImageDataUrl($crLayout, $shopCode);
                if ($img === null) {
                    throw new \RuntimeException('E_TPL_IMAGE_INVALID: 模板图片不可读（shop=' . $shopCode . '）');
                }
                $frontOpts = [
                    'ticketType' => 'cancel_refund',
                    'locale' => $locale,
                    'layout' => $crLayout,
                    'context' => ReceiptContext::fromEvent($eventType, $payload, $order, $lines, $shopInfo),
                    'shopInfo' => $shopInfo,
                ];
                if ($img !== '') $frontOpts['imageDataUrl'] = $img;
            }
        }
        $plannedRows = [];
        $feedCol = self::columnExists($pdo, 'tbl_printers', 'feed_lines');
        $paperCol = self::columnExists($pdo, 'tbl_printers', 'paper_spec');
        $bindCol = self::columnExists($pdo, 'tbl_printers', 'bound_machine_code');
        foreach ($targets as $tk => $t) {
            // 副标题 = 档口名（契约 §6.3 示例 subtitle）
            $ev = $eventLike + ['subtitle' => $t['stall_name'] !== '' ? $t['stall_name'] : ''];
            // 模板只覆盖票面展示字段，不改变明细与金额；历史任务已落 payload，模板变更不回写。
            $tpl = ((int)($t['template_id'] ?? 0) > 0) ? ($templates[(int)$t['template_id']] ?? null) : null;
            if ($tpl) {
                if (trim((string)($tpl['subtitle'] ?? '')) !== '') $ev['subtitle'] = (string)$tpl['subtitle'];
                if (trim((string)($tpl['footer'] ?? '')) !== '') $ev['footer'] = (string)$tpl['footer'];
            }
            $opts = ['ticketType' => $ticketType, 'shopInfo' => $shopInfo, 'locale' => $locale];
            if ($frontOpts !== null && (string)($t['config_source'] ?? '') === 'front') {
                $opts = $frontOpts;
            }
            $receipt = ReceiptJsonBuilder::build($ev, $order, $t['lines'], $opts);
            if ($tpl && trim((string)($tpl['title'] ?? '')) !== '') $receipt['title'] = (string)$tpl['title'];
            $paperWidth = 80;
            if ($paperCol && (int)($t['printer_id'] ?? 0) > 0) {
                $ps = $pdo->prepare('SELECT paper_spec FROM tbl_printers WHERE id = ?');
                $ps->execute([(int)$t['printer_id']]);
                $paperWidth = self::paperWidthFromSpec((string)($ps->fetchColumn() ?: ''));
            }
            $receipt['paperWidth'] = $paperWidth;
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
                        'paperWidth' => $paperWidth, 'feedLines' => $feed, 'webRoot' => self::webRoot(),
                        'locale' => $locale,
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

        $planError = '';
        if ($plannedRows === []) {
            if ($frontDisabled) {
                $planError = 'front_doc_disabled';
            } else {
                foreach ($skipRows as $sk) {
                    if ((string)($sk['skip_reason'] ?? '') === 'doc_disabled') {
                        $planError = 'doc_disabled';
                        break;
                    }
                }
            }
        }
        return $this->finish($pdo, $eventRow, $now, $plannedRows, $skipRows, $planError);
    }

    /**
     * 前台单张票（客单/结账单/预结单/充值单）：只投本店默认小票机，
     * 不参与档口矩阵、不使用后厨兜底。
     *
     * 生效版式按任务上下文重新查询（tbl_ticket_templates）；无自定义模板时
     * 保持旧固定版式。版式损坏/图片不可读 → 抛异常，整票不出纸。
     */
    private function planFrontDocument(\PDO $pdo, array $eventRow, string $now, string $shopCode,
                                       array $payload, array $lines): array
    {
        $eventType = (string)($payload['eventType'] ?? ($eventRow['event_type'] ?? 'guest'));

        // 前台单据开关必须先于打印机解析：关闭时明确 skipped/front_doc_disabled，
        // 不能误报成 no_front_printer / no_front_agent，也不能回退到后厨网口机。
        $gate = $this->frontDocGate($pdo, $shopCode, $eventType);
        if ($gate['has_printer'] === true && !$gate['enabled']) {
            return $this->finish($pdo, $eventRow, $now, [], [[
                'target_key' => 'front:front_doc_disabled',
                'skip_reason' => 'front_doc_disabled',
            ]], 'front_doc_disabled');
        }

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
            'pickupNo' => (string)($payload['pickupNo'] ?? ''),
        ];
        $shopInfo = $this->loadShopInfo($pdo, $shopCode);
        $ticketType = ReceiptContext::ticketType($eventType);
        $layout = $this->loadTicketLayout($pdo, $shopCode, 0, $ticketType);
        $locale = TicketFieldLabels::normalizeLocale((string)($payload['locale'] ?? ''));

        $eventLike = [
            'eventType' => $eventType,
            'occurredAt' => (string)($payload['occurredAt'] ?? $now),
            'operatorName' => (string)($payload['operatorName'] ?? ''),
            'reason' => (string)($payload['reason'] ?? ''),
        ];
        // legacyContext 只供无自定义模板时的旧固定版式补充结账金额摘要；
        // 有 V2 模板时仍走统一 ReceiptContext（不改变模板字段设计）。
        $options = [
            'ticketType' => $ticketType,
            'shopInfo' => $shopInfo,
            'locale' => $locale,
            'legacyContext' => (array)($payload['context'] ?? []),
        ];
        if ($layout !== null) {
            $options['layout'] = $layout;
            $options['context'] = ReceiptContext::fromEvent($eventType, $payload, $order, $lines, $shopInfo);
            $img = $this->ticketImageDataUrl($layout, $shopCode);
            if ($img === null) {
                throw new \RuntimeException('E_TPL_IMAGE_INVALID: 模板图片不可读（shop=' . $shopCode . '）');
            }
            if ($img !== '') $options['imageDataUrl'] = $img;
        } else {
            // 无自定义模板：保持旧固定版式的副标题行为
            $eventLike['subtitle'] = '前台';
        }
        $receipt = ReceiptJsonBuilder::build($eventLike, $order, $lines, $options);
        $paperWidth = (int)($front['paper_width'] ?? 80);
        $receipt['paperWidth'] = $paperWidth;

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
                    'paperWidth' => $paperWidth, 'feedLines' => $feed, 'webRoot' => self::webRoot(),
                    'locale' => $locale,
                ])),
                'payload_format' => 'escpos_raw',
                'payload_version' => 1,
                'feed_lines' => $feed,
            ];
        }
        return $this->finish($pdo, $eventRow, $now, [$row], [], '');
    }

    /** 本店生效模板（档口专属 > 全局 > null）；解码/结构错误抛异常（fail-closed） */
    private function loadTicketLayout(\PDO $pdo, string $shopCode, int $stallId, string $type): ?array
    {
        if ($type === 'kitchen') return null;   // 后厨继续走旧 sections 链路
        foreach (($stallId > 0 ? [$stallId, 0] : [0]) as $sid) {
            try {
                $st = $pdo->prepare(
                    'SELECT layout FROM tbl_ticket_templates
                      WHERE shop_code = ? AND stall_id = ? AND ticket_type = ? AND enabled = 1
                      LIMIT 1');
                $st->execute([$shopCode, (int)$sid, $type]);
                $raw = $st->fetchColumn();
            } catch (\PDOException $e) {
                // 仅「表不存在」视为旧库无自定义模板；其它数据库错误必须上抛（fail-closed）
                if ((string)$e->getCode() === '42S02'
                    || str_contains($e->getMessage(), 'tbl_ticket_templates')) {
                    return null;
                }
                throw $e;
            }
            if ($raw === false || trim((string)$raw) === '') continue;
            return TicketTemplateRegistry::normalize(
                $type,
                TicketTemplateRegistry::decodeLayout((string)$raw));
        }
        return null;
    }

    /** 模板图片 → data URL；未启用返回空串；启用但不可读返回 null（调用方 fail-closed） */
    private function ticketImageDataUrl(array $layout, string $shopCode = ''): ?string
    {
        if (empty($layout['image']['on'])) return '';
        $path = (string)($layout['image']['path'] ?? '');
        if ($shopCode !== '') {
            $shopDir = preg_replace('/[^A-Za-z0-9_-]/', '_', $shopCode);
            if (!str_starts_with($path, 'receipt-assets/' . $shopDir . '/')) return null;
        }
        $full = TicketTemplateRegistry::resolveManagedAsset(self::webRoot(), $path);
        if ($full === null || !is_file($full) || filesize($full) > 2 * 1024 * 1024) return null;
        $bytes = @file_get_contents($full);
        if ($bytes === false || $bytes === '') return null;
        $mime = preg_match('/\.png$/i', $path) ? 'image/png'
            : (preg_match('/\.webp$/i', $path) ? 'image/webp' : 'image/jpeg');
        return 'data:' . $mime . ';base64,' . base64_encode($bytes);
    }

    /** 后端 web 根（console/web 共用）；EscPosRenderer 解析受管图片用 */
    private static function webRoot(): string
    {
        return str_replace(chr(92), '/', dirname(__DIR__) . '/web');
    }

    /**
     * 打印机纸张规格 → ESC/POS 列制式。
     * 前台既有 58mm 也有 80mm 热敏机，不能统一按 80mm/48 列下发；
     * 未知或空值沿用 80mm 兼容旧数据。
     */
    private static function paperWidthFromSpec(string $paperSpec): int
    {
        if (preg_match('/(^|[^0-9])58(?:\s*mm)?([^0-9]|$)/i', trim($paperSpec)) === 1) {
            return 58;
        }
        return 80;
    }

    /** 门店抬头信息（模板 shopName/address/contact 字段） */
    private function loadShopInfo(\PDO $pdo, string $shopCode): array
    {
        try {
            $st = $pdo->prepare(
                'SELECT shop_name, address, phone FROM tbl_sys_shop_info WHERE shop_code = ? LIMIT 1');
            $st->execute([$shopCode]);
            $r = $st->fetch(\PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return [];
        }
        if (!is_array($r)) return [];
        return [
            'shopName' => (string)($r['shop_name'] ?? ''),
            'address' => (string)($r['address'] ?? ''),
            'contact' => (string)($r['phone'] ?? ''),
        ];
    }

    /**
     * 前台单据开关门禁：读取「默认前台小票机」的 front_doc_types。
     *
     * 返回值：
     *   has_printer=true/false/null（null=旧库无该列，按旧行为放行）
     *   enabled=true/false
     *   key=开关 key（settle/guest/recharge/refund_cancel/storage/shift）
     *
     * 没有前台小票机时返回 has_printer=false；调用方仍走原有 no_front_printer，
     * 不能把「没配置打印机」误报成「单据开关关闭」。
     */
    private function frontDocGate(\PDO $pdo, string $shopCode, string $eventType): array
    {
        $key = FrontDocTypes::keyForEventType($eventType);
        if (!self::columnExists($pdo, 'tbl_printers', 'front_doc_types')) {
            return ['has_printer' => null, 'enabled' => true, 'key' => $key, 'printer_id' => 0];
        }
        $st = $pdo->prepare(
            "SELECT id, front_doc_types FROM tbl_printers
              WHERE shop_code = ? AND enabled = 1 AND type = '小票机'
              ORDER BY is_default DESC, id ASC LIMIT 1");
        $st->execute([$shopCode]);
        $p = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$p) {
            return ['has_printer' => false, 'enabled' => false, 'key' => $key, 'printer_id' => 0];
        }
        return [
            'has_printer' => true,
            'enabled' => $key !== '' && FrontDocTypes::enabled((string)($p['front_doc_types'] ?? ''), $eventType),
            'key' => $key,
            'printer_id' => (int)$p['id'],
        ];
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
            "SELECT id, name, connection, address, local_name, paper_spec"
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
                'ip' => $net[0], 'port' => $net[1], 'local_name' => '', 'target_agent_id' => '',
                'paper_width' => self::paperWidthFromSpec((string)($p['paper_spec'] ?? ''))];
        }

        if ($localName === '') return ['error' => 'no_front_local_name'];
        // 显式绑定优先：USB 小票机绑定哪台收银机，就把 local 任务投给哪台。
        // 兼容旧配置：未绑定时才用 10 分钟内心跳的代理。
        $bound = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($p['bound_machine_code'] ?? '')));
        if ($bound !== '') {
            return ['route' => 'local', 'printer_id' => (int)$p['id'], 'ip' => '', 'port' => 0,
                'local_name' => $localName, 'target_agent_id' => $bound,
                'paper_width' => self::paperWidthFromSpec((string)($p['paper_spec'] ?? ''))];
        }
        $hb = $pdo->prepare(
            'SELECT machine_code FROM tbl_print_agent_heartbeat
              WHERE shop_code = ? AND last_beat_at >= ? ORDER BY last_beat_at DESC LIMIT 1');
        $hb->execute([$shopCode, date('Y-m-d H:i:s', time() - 600)]);
        $agent = (string)($hb->fetchColumn() ?: '');
        if ($agent === '') return ['error' => 'no_front_agent'];
        return ['route' => 'local', 'printer_id' => (int)$p['id'], 'ip' => '', 'port' => 0,
            'local_name' => $localName, 'target_agent_id' => $agent,
            'paper_width' => self::paperWidthFromSpec((string)($p['paper_spec'] ?? ''))];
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
        $stage = is_array($payload) ? (string)($payload['stage'] ?? '') : '';
        $requestId = is_array($payload) ? (string)($payload['requestId'] ?? '') : '';
        $isStageEvent = $stage !== '' && !empty($payload['stagePrint']);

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
                stage, stall_id, template_id, template_name, config_source, task_key,
                route, printer_id, target_ip, target_port, local_name, target_agent_id,
                payload, payload_format, payload_version, copies, status, attempts, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');

        // skipped 行（全量落库，R-3.3/R-3.7）；KDS 阶段事件在无可用打印机时
        // 额外落一条 status=skipped_no_printer 的任务行，保证「明确结果」可查询、不阻塞业务。
        foreach ($skips as $sk) {
            $taskId = 0;
            $skipReason = (string)$sk['skip_reason'];
            if ($isStageEvent && in_array($skipReason, ['no_printer', 'printer_disabled'], true)) {
                $taskKey = $requestId !== ''
                    ? substr($requestId . '|' . $sk['target_key'] . '|' . $eventType, 0, 160)
                    : null;
                $insTask->execute([
                    $shopCode, $eventType, $bizNo, $eventId, (string)$sk['target_key'], $eventType, 'all',
                    $stage, (int)($sk['stall_id'] ?? 0), (int)($sk['template_id'] ?? 0), '',
                    (string)($sk['config_source'] ?? 'kds_stage'), $taskKey,
                    '', 0, '', 0, '', '',
                    '', 'escpos_raw', 1, 0, 'skipped_no_printer', 0, $now,
                ]);
                $taskId = (int)$pdo->lastInsertId();
            }
            $insItem->execute([$shopCode, $eventId, (string)$sk['target_key'], $eventType,
                (string)($sk['bucket'] ?? 'all'), 'skipped', $skipReason,
                0, '', 0, $taskId, $now]);
        }

        // planned 行 + 任务
        foreach ($planned as $p) {
            $taskKey = $requestId !== ''
                ? substr($requestId . '|' . $p['target_key'] . '|' . $eventType, 0, 160)
                : null;
            $insTask->execute([
                $shopCode, $eventType, $bizNo, $eventId, $p['target_key'], $eventType, 'all',
                (string)($p['stage'] ?? $stage), (int)($p['stall_id'] ?? 0),
                (int)($p['template_id'] ?? 0), (string)($p['template_name'] ?? ''),
                (string)($p['config_source'] ?? ''), $taskKey,
                $p['route'], (int)$p['printer_id'],
                (string)($p['target_ip'] ?? ''), (int)($p['target_port'] ?? 0),
                (string)$p['local_name'], (string)$p['target_agent_id'],
                (string)$p['payload'], (string)$p['payload_format'],
                1, (int)$p['copies'], 'pending', 0, $now,
            ]);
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

    /** 某档口/某事件类型的最终规则；非后厨规则事件放行 1 份 */
    private function stallRuleForEvent(array $rulesRaw, array $stall, string $eventType): array
    {
        $key = StallTicketRules::keyForEventType($eventType);
        if ($key === '') return ['enabled' => true, 'copies' => 1];
        $sid = (int)($stall['id'] ?? 0);
        $rules = StallTicketRules::forStall($rulesRaw[$sid] ?? [], $stall);
        return $rules[$key] ?? ['enabled' => false, 'copies' => 1];
    }

    /**
     * KDS 阶段路由的份数与开关判定。
     *
     * 精确档口路由（route.stall_id>0）只取该档口规则；
     * 通配路由（stall_id=0）聚合本行全部候选档口，份数取“已启用规则”的最大值
     * （1..5）——多档口不同份数时不能退化成 1 份，否则聚合票少打。
     * 档口不存在或规则未启用的候选不参与份数计算。
     *
     * @return array{0:int,1:bool} [copies, anyEnabled]
     */
    private function stageRouteRule(array $rulesRaw, array $stalls, array $sidList, string $eventType): array
    {
        $copies = 1;
        $anyEnabled = false;
        foreach (array_unique(array_map('intval', $sidList)) as $sid) {
            if (!isset($stalls[$sid])) continue;
            $rule = $this->stallRuleForEvent($rulesRaw, $stalls[$sid], $eventType);
            if (empty($rule['enabled'])) continue;
            $anyEnabled = true;
            $copies = max($copies, max(1, min(5, (int)($rule['copies'] ?? 1))));
        }
        return [$copies, $anyEnabled];
    }

    /** 本店档口（全量，含停业/关自动出单——跳过判定要用），联出绑定打印机 */
    private function loadStalls(\PDO $pdo, string $shopCode): array
    {
        // 旧库兼容：旧版档口用 ticket_types 描述可出的单据。stall_ticket_rules
        // 表不存在（迁移未执行）或规则行不完整时，StallTicketRules::forStall()
        // 依赖该字段补齐缺失规则；不读取它会把「未配置制作单」的老档口误判成
        // 制作单开启（空值=旧默认制作单）。0008 迁移之前的库没有该列，
        // 此时按旧默认「制作单」兼容，避免 Planner 直接报未知列。
        $hasTicketTypes = self::columnExists($pdo, 'tbl_stalls', 'ticket_types');
        $rows = $pdo->prepare(
            'SELECT s.id, s.name, s.printer_id, s.status, s.auto_print, s.copies, s.areas,'
            . ($hasTicketTypes ? ' s.ticket_types,' : " '制作单' AS ticket_types,")
            . ' p.connection AS conn, p.address AS addr, p.enabled AS pen,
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

    /** 档口绑定打印机（多对多）：stall_id => [打印机行..] */
    private function loadStallPrinters(\PDO $pdo, string $shopCode): array
    {
        try {
            $st = $pdo->prepare(
                'SELECT sp.stall_id, p.id AS printer_id, p.connection AS conn, p.address AS addr,
                        p.enabled AS pen, p.local_name AS plocal, p.status AS pstatus
                   FROM stall_printer_map sp
                   JOIN tbl_printers p ON p.id = sp.printer_id
                  WHERE sp.shop_code = ?
                  ORDER BY sp.stall_id ASC, p.id ASC');
            $st->execute([$shopCode]);
        } catch (\Throwable $e) {
            return [];   // 旧库未执行 M4 迁移：回退到主打印机兼容列
        }
        $out = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['stall_id']][] = $r;
        }
        return $out;
    }


    /** KDS 阶段路由（启用中，按 sort/id 升序） */
    private function loadStageRoutes(\PDO $pdo, string $shopCode, string $stage): array
    {
        try {
            $st = $pdo->prepare(
                'SELECT r.id, r.stage, r.stall_id, r.printer_id, r.template_id,
                        s.name AS stall_name, t.name AS template_name
                   FROM kds_stage_route r
                   LEFT JOIN tbl_stalls s ON s.id = r.stall_id AND s.shop_code = r.shop_code
                   LEFT JOIN print_templates t ON t.id = r.template_id AND t.shop_code = r.shop_code
                  WHERE r.shop_code = ? AND r.stage = ? AND r.enabled = 1
                  ORDER BY r.sort ASC, r.id ASC');
            $st->execute([$shopCode, $stage]);
        } catch (\Throwable $e) {
            return [];   // 旧库未执行 M4 迁移：按档口/打印机回退
        }
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }


    /** 匹配阶段路由：优先档口精确匹配；否则使用 stall_id=0 的通配路由 */
    private function matchStageRoute(array $routes, array $sidList): ?array
    {
        $wildcard = null;
        foreach ($routes as $r) {
            $sid = (int)$r['stall_id'];
            if ($sid > 0 && in_array($sid, array_map('intval', $sidList), true)) {
                return $r;
            }
            if ($sid === 0 && $wildcard === null) $wildcard = $r;
        }
        return $wildcard;
    }


    /** 打印模板：id => 行（仅本店启用） */
    private function loadTemplates(\PDO $pdo, string $shopCode): array
    {
        try {
            $st = $pdo->prepare(
                'SELECT id, name, stage, title, subtitle, footer
                   FROM print_templates WHERE shop_code = ? AND enabled = 1');
            $st->execute([$shopCode]);
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['id']] = $r;
        }
        return $out;
    }


    /** 按打印机 id 解析目标（KDS 阶段路由用；停用视为不可用） */
    private function printerDestinationById(\PDO $pdo, string $shopCode, int $printerId): ?array
    {
        if ($printerId <= 0) return null;
        $st = $pdo->prepare(
            'SELECT id AS printer_id, connection AS conn, address AS addr,
                    local_name AS plocal, enabled AS pen
               FROM tbl_printers WHERE id = ? AND shop_code = ? LIMIT 1');
        $st->execute([$printerId, $shopCode]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row) || (int)$row['pen'] !== 1) return null;
        return $this->printerDestination($row);
    }


    /**
     * 默认档口（P0）：本店启用中的网口打印机兜底，优先默认机（legacy kitchenFallbackTarget 同源）。
     *
     * 打印机类型排序：厨打机优先，其次其它网口设备，小票机最后——避免门店只有
     * 一台默认网口小票机时，后厨制作单被打到前台小票机上（2026-11-17 现场反馈：
     * 默认制作单副标题显示「前台」）。仍保留小票机兜底，兼容单机门店。
     */
    private function loadFallback(\PDO $pdo, string $shopCode): ?array
    {
        $st = $pdo->prepare(
            "SELECT id, name, address FROM tbl_printers
              WHERE shop_code = ? AND enabled = 1 AND connection = '网口'
                AND address IS NOT NULL AND address <> ''
              ORDER BY CASE WHEN type = '厨打机' THEN 0 WHEN type = '小票机' THEN 2 ELSE 1 END,
                       is_default DESC, id ASC");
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
