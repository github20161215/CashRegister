<?php

namespace app\controllers;

use app\print\TicketTemplateRegistry;

/**
 * 小票模板 V2（2026-11-17 需求）：九类型注册、字段矩阵、隐私脱敏、
 * v1→v2 归一化、保存/预览。
 *
 * 与旧 TblgoodsTicketTrait 的分工：
 *   · kitchen 继续用旧的 sections 版式（老模板/打印链路零改动）；
 *   · settle / guest / cancel_refund / recharge 使用 layoutVersion=2 的 fields；
 *   · 旧 guest 模板的 sections 在读取时归一化为 v2 字段，不丢配置。
 */
trait TblgoodsTicketV2Trait
{
    /** 事件类型/别名 → 模板类型键 */
    private function tplTypeKey(string $type): string
    {
        $type = trim($type);
        if ($type === 'cancel' || $type === 'refund') return 'cancel_refund';
        if ($type === 'make' || $type === 'rush') return 'kitchen';
        return isset(TicketTemplateRegistry::TYPES[$type]) ? $type : 'kitchen';
    }

    /** 保存/预览前校验：类型必须已开放 */
    private function tplTypeGuard(string $type): ?string
    {
        if (!isset(TicketTemplateRegistry::TYPES[$type])) {
            return '未知票据类型';
        }
        if (!TicketTemplateRegistry::isImplemented($type)) {
            return '该票据类型尚未开放配置（等待正式字段设计）';
        }
        return null;
    }

    private function tplDocTitle(string $type, string $docType = '', string $locale = 'zh-CN'): string
    {
        return \app\print\TicketV2Renderer::docTitle($type, $docType, $locale);
    }

    /** 模板页载荷：九页签 + 字段矩阵 + 默认版式 + 已存模板 */
    private function tplV2ListPayload($db, string $shopCode, int $cols, string $locale = 'zh-CN'): array
    {
        $stalls = [];
        foreach ($db->createCommand(
            'SELECT id, name, status, printer_id FROM tbl_stalls WHERE shop_code = :c ORDER BY id ASC',
            [':c' => $shopCode])->queryAll() as $s) {
            $stalls[] = [
                'id' => (int)$s['id'], 'name' => (string)$s['name'],
                'status' => (string)$s['status'], 'printerId' => (int)$s['printer_id'],
            ];
        }

        $templates = [];
        foreach ($db->createCommand(
            'SELECT stall_id, ticket_type, name, layout FROM tbl_ticket_templates
              WHERE shop_code = :c ORDER BY stall_id ASC, ticket_type ASC',
            [':c' => $shopCode])->queryAll() as $r) {
            $type = $this->tplTypeKey((string)$r['ticket_type']);
            // 前台类型只认全店模板：历史遗留的档口专属行不再展示，避免误导
            if (TicketTemplateRegistry::isGlobalOnly($type) && (int)$r['stall_id'] > 0) continue;
            try {
                $raw = TicketTemplateRegistry::decodeLayout((string)$r['layout']);
                $layout = $type === 'kitchen'
                    ? $this->tplNormalizeLayout($raw, 'kitchen')
                    : TicketTemplateRegistry::normalize($type, $raw);
                $templates[] = [
                    'stallId' => (int)$r['stall_id'],
                    'type' => $type,
                    'name' => (string)$r['name'],
                    'layout' => $layout,
                ];
            } catch (\Throwable $e) {
                // 损坏/结构不完整：不得静默回落默认版式；列表显式标记，编辑器提示恢复
                $code = str_starts_with($e->getMessage(), 'E_TPL_')
                    ? strtok($e->getMessage(), ':')
                    : 'E_TPL_LAYOUT_INVALID';
                $templates[] = [
                    'stallId' => (int)$r['stall_id'],
                    'type' => $type,
                    'name' => (string)$r['name'],
                    'layout' => null,
                    'invalid' => true,
                    'errorCode' => $code !== '' ? $code : 'E_TPL_LAYOUT_INVALID',
                ];
            }
        }

        $defaults = ['kitchen' => $this->tplNormalizeLayout(null, 'kitchen')];
        $fields = [];
        foreach (['settle', 'guest', 'cancel_refund', 'recharge'] as $type) {
            $defaults[$type] = TicketTemplateRegistry::defaultLayout($type);
            $fields[$type] = TicketTemplateRegistry::fieldsFor($type, $locale);
        }

        return [
            'stalls' => $stalls,
            'types' => TicketTemplateRegistry::typeList($locale),
            'groups' => TicketTemplateRegistry::groups($locale),
            'fields' => $fields,
            'templates' => $templates,
            'defaults' => $defaults,
            'cols' => $cols,
            'layoutVersion' => TicketTemplateRegistry::LAYOUT_VERSION,
        ];
    }

    /** 保存（由 actionTplSave 调用）；返回 [ok, payload|error] */
    private function tplV2Save($db, string $shopCode, array $data, int $cols, string $locale = 'zh-CN'): array
    {
        $type = $this->tplTypeKey((string)($data['type'] ?? ''));
        $err = $this->tplTypeGuard($type);
        if ($err !== null) return [false, $err];

        $stallId = (int)($data['stallId'] ?? 0);
        if (TicketTemplateRegistry::isGlobalOnly($type)) {
            $stallId = 0; // 充值单只保存全店模板，不生成档口副本
        }
        if ($stallId > 0 && !TicketTemplateRegistry::isImplemented($type)) {
            return [false, '该票据类型不支持档口模板'];
        }
        if ($stallId > 0) {
            $ok = $db->createCommand(
                'SELECT id FROM tbl_stalls WHERE id = :i AND shop_code = :c',
                [':i' => $stallId, ':c' => $shopCode])->queryScalar();
            if (!$ok) return [false, '档口不存在'];
        }

        if (!array_key_exists('layout', $data) || $data['layout'] === null) {
            return [false, '模板数据损坏（E_TPL_LAYOUT_INVALID），请恢复内置版式后重新保存'];
        }
        try {
            $layout = $type === 'kitchen'
                ? $this->tplNormalizeLayout($data['layout'], 'kitchen')
                : TicketTemplateRegistry::normalize($type, $data['layout']);
        } catch (\Throwable $e) {
            return [false, '模板数据损坏（E_TPL_LAYOUT_INVALID），请恢复内置版式后重试'];
        }
        $name = mb_substr(trim((string)($data['name'] ?? '')), 0, 50);
        if ($name === '') $name = $stallId > 0 ? '档口专属模板' : '全局默认模板';
        $json = json_encode($layout, JSON_UNESCAPED_UNICODE);

        $db->createCommand(
            'INSERT INTO tbl_ticket_templates (shop_code, stall_id, ticket_type, name, layout, enabled)
             VALUES (:c, :s, :t, :n, :l, 1)
             ON DUPLICATE KEY UPDATE name = VALUES(name), layout = VALUES(layout), enabled = 1',
            [':c' => $shopCode, ':s' => $stallId, ':t' => $type, ':n' => $name, ':l' => $json])->execute();

        // 前台类型只允许全店模板：清掉历史档口专属行，避免「保存成功但永不生效」
        if (TicketTemplateRegistry::isGlobalOnly($type)) {
            $db->createCommand(
                'DELETE FROM tbl_ticket_templates
                  WHERE shop_code = :c AND ticket_type = :t AND stall_id > 0',
                [':c' => $shopCode, ':t' => $type])->execute();
        }

        $scopeName = $stallId > 0
            ? (string)$db->createCommand('SELECT name FROM tbl_stalls WHERE id = :i', [':i' => $stallId])->queryScalar()
            : '全局默认';
        $this->writeOpLog(
            $data['operatorNo'] ?? '', '小票模板',
            $scopeName . ' / ' . TicketTemplateRegistry::displayName($type, $locale),
            $type === 'kitchen' ? '版式 ' . count($layout['sections'] ?? []) . ' 个区块'
                : '字段 ' . count($layout['fields'] ?? []) . ' 项',
            '', $data['device'] ?? '', $data['operatorName'] ?? '');

        return [true, $this->tplV2ListPayload($db, $shopCode, $cols, $locale)];
    }

    /** 预览（由 actionTplPreview 调用） */
    private function tplV2Preview($db, string $shopCode, array $data, int $cols,
                                  string $locale = 'zh-CN'): array
    {
        $type = $this->tplTypeKey((string)($data['type'] ?? ''));
        $err = $this->tplTypeGuard($type);
        if ($err !== null) return ['success' => false, 'message' => $err, 'data' => null];

        $stallId = (int)($data['stallId'] ?? 0);
        if (TicketTemplateRegistry::isGlobalOnly($type)) $stallId = 0;

        try {
            if (isset($data['layout'])) {
                $layout = $type === 'kitchen'
                    ? $this->tplNormalizeLayout($data['layout'], 'kitchen')
                    : TicketTemplateRegistry::normalize($type, $data['layout']);
            } else {
                $layout = $type === 'kitchen'
                    ? $this->ticketLayout($db, $shopCode, $stallId, 'kitchen')
                    : $this->ticketV2Layout($db, $shopCode, $stallId, $type);
                if ($layout === null) {
                    $layout = $type === 'kitchen'
                        ? $this->tplNormalizeLayout(null, 'kitchen')
                        : TicketTemplateRegistry::defaultLayout($type);
                }
            }

            if ($type === 'kitchen') {
                $rows = $this->renderTicketBody($layout, $this->tplKitchenSampleContext($db, $shopCode, $stallId));
            } else {
                $ctx = $this->tplSampleContext($type);
                if ($type === 'cancel_refund') {
                    // 撤单/退单共用模板，预览按 docType 切换单据头
                    $ctx['docType'] = ($data['docType'] ?? 'refund') === 'cancel' ? 'cancel' : 'refund';
                }
                if (!empty($layout['image']['on'])) {
                    $ctx['image'] = (string)($layout['image']['path'] ?? '');
                }
                $rows = $this->renderTicketV2Rows($layout, $ctx, $locale);
            }
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'errorCode' => 'E_TPL_LAYOUT_INVALID',
                'message' => '模板数据损坏（E_TPL_LAYOUT_INVALID），请恢复内置版式后重新保存',
                'data' => null,
            ];
        }

        $imageDataUrl = '';
        if (!empty($layout['image']['on'])) {
            $imageDataUrl = $this->tplImageDataUrl((string)($layout['image']['path'] ?? ''), $shopCode);
            if ($imageDataUrl === '') {
                return [
                    'success' => false,
                    'errorCode' => 'E_TPL_IMAGE_INVALID',
                    'message' => '模板图片不存在或不可读，已停止预览/出票',
                    'data' => null,
                ];
            }
        }
        return [
            'success' => true,
            'data' => [
                'rows' => $rows,
                'cols' => $cols,
                'layout' => $layout,
                'fields' => TicketTemplateRegistry::fieldsFor($type, $locale),
                'imageDataUrl' => $imageDataUrl,
                'echo' => $data['echo'] ?? null,
            ],
        ];
    }

    /** v2 生效模板：档口专属优先，其次全局；没有返回 null */
    private function ticketV2Layout($db, string $shopCode, int $stallId, string $type): ?array
    {
        $stallId = (int)$stallId;
        $key = $shopCode . '|' . $stallId . '|' . $type .
            ($stallId > 0 && TicketTemplateRegistry::isGlobalOnly($type) ? '|global' : '');
        if (array_key_exists($key, self::$tplV2LayoutCache)) return self::$tplV2LayoutCache[$key];

        $layout = null;
        $scopes = $stallId > 0 && !TicketTemplateRegistry::isGlobalOnly($type) ? [$stallId, 0] : [0];
        foreach ($scopes as $sid) {
            $raw = $db->createCommand(
                'SELECT layout FROM tbl_ticket_templates
                  WHERE shop_code = :c AND stall_id = :s AND ticket_type = :t AND enabled = 1
                  LIMIT 1',
                [':c' => $shopCode, ':s' => $sid, ':t' => $type])->queryScalar();
            if ($raw !== false && trim((string)$raw) !== '') {
                $layout = TicketTemplateRegistry::normalize(
                    $type,
                    TicketTemplateRegistry::decodeLayout((string)$raw));
                break;
            }
        }
        return self::$tplV2LayoutCache[$key] = $layout;
    }

    private static array $tplV2LayoutCache = [];

    /** 预览样例上下文（真实字段结构；金额/会员/退款/充值按类型给值） */
    private function tplSampleContext(string $type): array
    {
        $base = [
            'type' => $type,
            'docType' => $type,
            'shopName' => '示范门店',
            'subtitle' => '',
            'pickupNo' => 'B-004',
            'tableNo' => 'A08',
            'people' => 2,
            'source' => '堂食',
            'orderNo' => '20261117001',
            'operatedAt' => '2026-11-17 12:30:00',
            'operator' => '苏',
            'waiter' => '苏',
            'contact' => '020-88886666',
            'address' => '广州市天河区示例路 1 号',
            'remark' => '少辣，先上凉菜',
            'footer' => '谢谢光临，欢迎再来！',
            'image' => '',
        ];
        $member = [
            'memberCardNo' => '6222021234567890',
            'memberFaceNo' => 'FC-0001234567',
            'memberName' => '张三丰',
            'memberLevel' => '金卡',
            'memberPhone' => '13800138000',
            'balance' => '100.00',
            'points' => '320',
        ];
        $items = [
            ['name' => '宫保鸡丁', 'qty' => 1, 'unit' => '份', 'price' => '38.00', 'amount' => '38.00',
                'spec' => '微辣', 'note' => '不要花生', 'comboItems' => []],
            ['name' => '米饭', 'qty' => 2, 'unit' => '碗', 'price' => '2.00', 'amount' => '4.00',
                'spec' => '', 'note' => '', 'comboItems' => []],
        ];

        if ($type === 'guest') {
            return $base + ['items' => $items];
        }
        if ($type === 'recharge') {
            return $base + $member + [
                'items' => [],
                'rechargeAmount' => '100.00',
                'giftAmount' => '10.00',
                'giftPoints' => '100',
                'creditedAmount' => '110.00',
                'payment' => '现金 100.00',
            ];
        }
        if ($type === 'cancel_refund') {
            return $base + [
                'docType' => 'refund',
                'orderTime' => '2026-11-17 11:50:00',
                'items' => [
                    ['name' => '啤酒', 'qty' => 1, 'unit' => '瓶', 'price' => '8.00', 'amount' => '8.00',
                        'spec' => '', 'note' => '', 'comboItems' => []],
                ],
                'refundTotal' => '8.00',
                'refundMethod' => '原路退回',
                'remark' => '顾客退菜',
            ];
        }
        return $base + $member + [
            'items' => $items,
            'total' => '42.00',
            'discount' => '0.00',
            'couponDiscount' => '0.00',
            'earnPoints' => '42',
            'amountDue' => '42.00',
            'payment' => '微信支付 42.00',
        ];
    }

    private function tplKitchenSampleContext($db, string $shopCode, int $stallId): array
    {
        $stallName = '热菜档';
        if ($stallId > 0) {
            $n = $db->createCommand(
                'SELECT name FROM tbl_stalls WHERE id = :i AND shop_code = :c',
                [':i' => $stallId, ':c' => $shopCode])->queryScalar();
            if ($n !== false && (string)$n !== '') $stallName = (string)$n;
        }
        return [
            'type' => 'kitchen',
            'stallName' => $stallName,
            'orderNo' => '20261117001',
            'tableNo' => 'A08',
            'time' => date('H:i:s'),
            'items' => [
                ['product_name' => '宫保鸡丁', 'qty' => 1, 'spec' => '微辣'],
                ['product_name' => '米饭', 'qty' => 2, 'spec' => ''],
            ],
            'remark' => '少辣，先上凉菜',
            'headerDefault' => '',
            'footerDefault' => '立收富 · 厨房单',
        ];
    }

    /** 旧打印入口 ctx → v2 渲染 ctx（字段名对齐；缺值保持缺值） */
    private function tplEscposV2Context(array $ctx): array
    {
        $items = [];
        foreach ((is_array($ctx['items'] ?? null) ? $ctx['items'] : []) as $it) {
            $items[] = [
                'name' => (string)($it['product_name'] ?? ($it['name'] ?? '')),
                'qty' => (int)($it['qty'] ?? 0),
                'spec' => (string)($it['spec'] ?? ''),
                'unit' => (string)($it['unit'] ?? ''),
                'price' => $it['price'] ?? null,
                'amount' => $it['amount'] ?? null,
                'note' => (string)($it['item_note'] ?? ($it['note'] ?? '')),
                'comboItems' => is_array($it['comboItems'] ?? null) ? $it['comboItems'] : [],
            ];
        }
        $type = (string)($ctx['type'] ?? 'guest');
        return [
            'type' => $type,
            'docType' => (string)($ctx['docType'] ?? $type),
            'shopName' => (string)($ctx['shopName'] ?? ''),
            'subtitle' => (string)($ctx['subtitle'] ?? ''),
            'pickupNo' => (string)($ctx['pickupNo'] ?? ''),
            'tableNo' => (string)($ctx['tableNo'] ?? ''),
            'people' => $ctx['people'] ?? null,
            'source' => (string)($ctx['source'] ?? ''),
            'orderNo' => (string)($ctx['orderNo'] ?? ''),
            'operatedAt' => (string)($ctx['time'] ?? ''),
            'operator' => (string)($ctx['operator'] ?? ''),
            'waiter' => (string)($ctx['waiter'] ?? ''),
            'contact' => (string)($ctx['contact'] ?? ''),
            'address' => (string)($ctx['address'] ?? ''),
            'remark' => (string)($ctx['remark'] ?? ''),
            'footer' => (string)($ctx['footerDefault'] ?? ''),
            'items' => $items,
        ];
    }

    /** v2 字段版式 → 预览行（语义唯一来源：app\print\TicketV2Renderer） */
    private function renderTicketV2Rows(array $layout, array $ctx, string $locale = 'zh-CN'): array
    {
        return \app\print\TicketV2Renderer::rows($layout, $ctx, $locale);
    }

    // ============================================================
    // 真实打印：生效版式 / 图片资源（2026-11-18 P0/P2）
    // ============================================================

    /** 生效版式（local 打印入口按任务上下文重新查询；无模板返回 null） */
    private function tplV2Effective($db, string $shopCode, array $data, string $locale = 'zh-CN'): array
    {
        $type = $this->tplTypeKey((string)($data['type'] ?? ''));
        $err = $this->tplTypeGuard($type);
        if ($err !== null) return ['success' => false, 'errorCode' => 'E_TPL_TYPE_INVALID', 'message' => $err];
        $stallId = (int)($data['stallId'] ?? 0);
        if (TicketTemplateRegistry::isGlobalOnly($type)) $stallId = 0;
        $docType = (string)($data['docType'] ?? '');
        try {
            $layout = $type === 'kitchen'
                ? $this->ticketLayout($db, $shopCode, $stallId, 'kitchen')
                : $this->ticketV2Layout($db, $shopCode, $stallId, $type);
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'errorCode' => 'E_TPL_LAYOUT_INVALID',
                'message' => '模板数据损坏（E_TPL_LAYOUT_INVALID），已停止出票',
            ];
        }
        if ($layout === null) {
            return ['success' => true, 'data' => [
                'hasTemplate' => false, 'ticketType' => $type, 'layout' => null,
                'docTitle' => $this->tplDocTitle($type, $docType, $locale),
            ]];
        }
        $imageDataUrl = '';
        if (!empty($layout['image']['on'])) {
            $imageDataUrl = $this->tplImageDataUrl((string)($layout['image']['path'] ?? ''), $shopCode);
            if ($imageDataUrl === '') {
                return [
                    'success' => false,
                    'errorCode' => 'E_TPL_IMAGE_INVALID',
                    'message' => '模板图片不存在或不可读，已停止出票',
                ];
            }
        }
        return ['success' => true, 'data' => [
            'hasTemplate' => true,
            'ticketType' => $type,
            'layout' => $layout,
            'docTitle' => $this->tplDocTitle($type, $docType, $locale),
            'imageDataUrl' => $imageDataUrl,
        ]];
    }

    /** 受管图片 → data URL（预览/GDI 共用同一资源；最多 2MB，仅限本店目录） */
    private function tplImageDataUrl(string $path, string $shopCode = ''): string
    {
        if ($shopCode !== '') {
            $shopDir = preg_replace('/[^A-Za-z0-9_-]/', '_', $shopCode);
            if (!str_starts_with($path, 'receipt-assets/' . $shopDir . '/')) return '';
        }
        $webRoot = $this->tplWebRoot();
        $full = TicketTemplateRegistry::resolveManagedAsset($webRoot, $path);
        if ($full === null || !is_file($full) || filesize($full) > 2 * 1024 * 1024) return '';
        $bytes = @file_get_contents($full);
        if ($bytes === false || $bytes === '') return '';
        $mime = preg_match('/\.png$/i', $path) ? 'image/png'
            : (preg_match('/\.webp$/i', $path) ? 'image/webp' : 'image/jpeg');
        return 'data:' . $mime . ';base64,' . base64_encode($bytes);
    }

    private function tplWebRoot(): string
    {
        $root = (string)\Yii::getAlias('@webroot');
        return str_replace(chr(92), '/', rtrim($root, '/'));
    }

    /** 本店图片目录（防符号链接/目录穿越） */
    private function tplShopAssetDir(string $shopCode): ?string
    {
        $webRoot = $this->tplWebRoot();
        $assets = $webRoot . '/receipt-assets';
        if (is_link($assets)) return null;
        if (!is_dir($assets) && !@mkdir($assets, 0755, true)) return null;
        $realAssets = realpath($assets);
        if ($realAssets === false) return null;
        $shopDir = preg_replace('/[^A-Za-z0-9_-]/', '_', $shopCode);
        if ($shopDir === '') return null;
        $dir = $assets . '/' . $shopDir;
        if (is_link($dir)) return null;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return null;
        $realDir = realpath($dir);
        if ($realDir === false) return null;
        $a = rtrim(str_replace(chr(92), '/', $realAssets), '/') . '/';
        $d = rtrim(str_replace(chr(92), '/', $realDir), '/') . '/';
        return str_starts_with($d, $a) ? str_replace(chr(92), '/', $realDir) : null;
    }

    /** 图片魔数 + getimagesize 双重校验；返回 [ext, mime] 或 null */
    private function tplSniffImage(string $bytes): ?array
    {
        $ext = '';
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) $ext = 'png';
        elseif (str_starts_with($bytes, "\xFF\xD8\xFF")) $ext = 'jpg';
        elseif (strlen($bytes) > 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP') $ext = 'webp';
        else return null;
        $info = @getimagesizefromstring($bytes);
        if (!is_array($info)) return null;
        $type = (int)($info[2] ?? 0);
        $expect = ['png' => IMAGETYPE_PNG, 'jpg' => IMAGETYPE_JPEG, 'webp' => IMAGETYPE_WEBP];
        if (($expect[$ext] ?? 0) !== $type) return null;
        if ((int)($info[0] ?? 0) <= 0 || (int)($info[1] ?? 0) <= 0) return null;
        $mime = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'][$ext];
        return [$ext, $mime];
    }

    /** 上传/替换顶部图片：只允许 png/jpg/jpeg/webp，写入受管目录 */
    private function tplV2UploadImage(string $shopCode, array $data): array
    {
        $b64 = (string)($data['data'] ?? '');
        if ($b64 === '' || strlen($b64) > 3 * 1024 * 1024) {
            return ['success' => false, 'errorCode' => 'E_TPL_IMAGE_INVALID', 'message' => '图片为空或超过大小限制'];
        }
        $b64 = preg_replace('/\s+/', '', preg_replace('/^data:[^,]*,/', '', $b64));
        $bytes = base64_decode($b64, true);
        if ($bytes === false || $bytes === '') {
            return ['success' => false, 'errorCode' => 'E_TPL_IMAGE_INVALID', 'message' => '图片 Base64 非法'];
        }
        if (strlen($bytes) > 2 * 1024 * 1024) {
            return ['success' => false, 'errorCode' => 'E_TPL_IMAGE_INVALID', 'message' => '图片不能超过 2MB'];
        }
        $sniff = $this->tplSniffImage($bytes);
        if ($sniff === null) {
            return ['success' => false, 'errorCode' => 'E_TPL_IMAGE_INVALID', 'message' => '只允许真实的 PNG/JPG/WEBP 图片'];
        }
        [$ext, $mime] = $sniff;
        $declared = strtolower(pathinfo((string)($data['filename'] ?? ''), PATHINFO_EXTENSION));
        if ($declared !== '' && !in_array($declared, ['png', 'jpg', 'jpeg', 'webp'], true)) {
            return ['success' => false, 'errorCode' => 'E_TPL_IMAGE_INVALID', 'message' => '扩展名只允许 png/jpg/jpeg/webp'];
        }
        $dir = $this->tplShopAssetDir($shopCode);
        if ($dir === null) {
            return ['success' => false, 'errorCode' => 'E_TPL_IMAGE_INVALID', 'message' => '图片目录不可用（禁止符号链接/穿越）'];
        }
        $shopDir = basename($dir);
        $name = bin2hex(random_bytes(24)) . '.' . ($ext === 'jpg' ? 'jpg' : $ext);
        $full = $dir . '/' . $name;
        if (@file_put_contents($full, $bytes, LOCK_EX) !== strlen($bytes)) {
            @unlink($full);
            return ['success' => false, 'errorCode' => 'E_TPL_IMAGE_INVALID', 'message' => '图片写入失败'];
        }
        $real = realpath($full);
        $assetsRoot = realpath($this->tplWebRoot() . '/receipt-assets');
        if ($real === false || $assetsRoot === false) {
            @unlink($full);
            return ['success' => false, 'errorCode' => 'E_TPL_IMAGE_INVALID', 'message' => '图片落盘校验失败'];
        }
        $r = rtrim(str_replace(chr(92), '/', $real), '/');
        $root = rtrim(str_replace(chr(92), '/', $assetsRoot), '/') . '/';
        if (!str_starts_with($r, $root)) {
            @unlink($full);
            return ['success' => false, 'errorCode' => 'E_TPL_IMAGE_INVALID', 'message' => '图片路径越界'];
        }
        $path = 'receipt-assets/' . $shopDir . '/' . $name;
        return ['success' => true, 'data' => [
            'path' => $path,
            'dataUrl' => 'data:' . $mime . ';base64,' . base64_encode($bytes),
        ]];
    }

    /** 删除本店受管图片（不得误删其他门店资源） */
    private function tplV2DeleteImage(string $shopCode, array $data): array
    {
        $path = trim((string)($data['path'] ?? ''));
        $shopDir = preg_replace('/[^A-Za-z0-9_-]/', '_', $shopCode);
        if (!TicketTemplateRegistry::isManagedAssetPath($path)
            || !str_starts_with($path, 'receipt-assets/' . $shopDir . '/')) {
            return ['success' => false, 'errorCode' => 'E_TPL_IMAGE_INVALID', 'message' => '不是本店受管图片'];
        }
        $full = TicketTemplateRegistry::resolveManagedAsset($this->tplWebRoot(), $path);
        if ($full === null) {
            return ['success' => false, 'errorCode' => 'E_TPL_IMAGE_INVALID', 'message' => '图片不存在或路径非法'];
        }
        if (is_link($full) || !@unlink($full)) {
            return ['success' => false, 'errorCode' => 'E_TPL_IMAGE_INVALID', 'message' => '图片删除失败'];
        }
        return ['success' => true, 'data' => ['path' => $path]];
    }
}
