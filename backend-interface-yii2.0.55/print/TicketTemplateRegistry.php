<?php

declare(strict_types=1);

namespace app\print;

require_once __DIR__ . '/TicketFieldLabels.php';

/**
 * 小票模板类型/字段注册表（2026-11-17 小票模板需求）。
 *
 * 单一来源：类型键、显示名、字段白名单、分组、默认字号/对齐、敏感字段、
 * 自定义文字字段、默认版式与隐私脱敏规则都在这里定义。前端编辑器、服务端
 * 保存/预览和后续打印链路只消费本注册表，禁止各自硬编码类型或字段名。
 *
 * 零外部依赖（不依赖 Yii/PDO），console 测试可以直接加载。
 */
final class TicketTemplateRegistry
{
    /** 模板布局版本：旧版 {type,sections} = 1；新版 fields = 2 */
    public const LAYOUT_VERSION = 2;

    /** 九个页签；implemented=false 的只是占位，不接收保存/预览配置。 */
    public const TYPES = [
        // 2026-11-18：settle/cancel_refund 与 recharge 一样是「前台票」，打印链路
        // 没有档口上下文（前台查询固定 stallId=0）。为避免「可保存但永不生效」，
        // 这三类只允许全店模板；guest 仍可档口专属（档口客单直打链路会用到）。
        'settle' => ['name' => '结账单', 'implemented' => true, 'global_only' => true],
        'recharge' => ['name' => '充值单', 'implemented' => true, 'global_only' => true],
        'exchange' => ['name' => '兑换单', 'implemented' => false],
        'guest' => ['name' => '客单', 'implemented' => true],
        'cancel_refund' => ['name' => '撤单/退单', 'implemented' => true, 'global_only' => true],
        'kitchen' => ['name' => '后厨单', 'implemented' => true, 'legacy_sections' => true],
        'takeaway_merchant' => ['name' => '外卖商家联', 'implemented' => false],
        'takeaway_customer' => ['name' => '外卖顾客联', 'implemented' => false],
        'takeaway_kitchen' => ['name' => '外卖后厨联', 'implemented' => false],
    ];

    /** 字段元数据：label/group/sensitive/custom/size/align */
    private const FIELDS = [
        'image' => ['label' => '顶部图片', 'group' => 'header', 'size' => 'normal', 'align' => 'center'],
        'docType' => ['label' => '单据类型', 'group' => 'header', 'size' => 'large', 'align' => 'center'],
        'shopName' => ['label' => '店铺名称', 'group' => 'header', 'size' => 'large', 'align' => 'center'],
        'subtitle' => ['label' => '副标题', 'group' => 'header', 'custom' => true, 'size' => 'normal', 'align' => 'center'],
        'pickupNo' => ['label' => '取餐号', 'group' => 'header', 'size' => 'large', 'align' => 'center'],
        'tableNo' => ['label' => '桌台', 'group' => 'header', 'size' => 'normal', 'align' => 'left'],
        'people' => ['label' => '就餐人数', 'group' => 'header', 'size' => 'normal', 'align' => 'left'],
        'source' => ['label' => '来源', 'group' => 'header', 'size' => 'normal', 'align' => 'left'],
        'orderNo' => ['label' => '订单号', 'group' => 'header', 'size' => 'normal', 'align' => 'left'],
        'orderTime' => ['label' => '订单时间', 'group' => 'header', 'size' => 'normal', 'align' => 'left'],

        'memberCardNo' => ['label' => '会员卡号', 'group' => 'member', 'sensitive' => true],
        'memberFaceNo' => ['label' => '卡面号', 'group' => 'member', 'sensitive' => true],
        'memberName' => ['label' => '会员姓名', 'group' => 'member', 'sensitive' => true],
        'memberLevel' => ['label' => '会员等级', 'group' => 'member'],
        'memberPhone' => ['label' => '手机号码', 'group' => 'member', 'sensitive' => true],
        'balance' => ['label' => '账户余额', 'group' => 'member'],
        'points' => ['label' => '账户积分', 'group' => 'member'],
        'receiver' => ['label' => '收货人', 'group' => 'member'],
        'receiverPhone' => ['label' => '联系电话', 'group' => 'member', 'sensitive' => true],
        'deliveryAddress' => ['label' => '配送地址', 'group' => 'member'],
        'deliveryTime' => ['label' => '指定时间', 'group' => 'member'],

        'items' => ['label' => '菜品', 'group' => 'items', 'align' => 'left'],
        'unitPrice' => ['label' => '单价', 'group' => 'items', 'align' => 'right'],
        'qty' => ['label' => '数量', 'group' => 'items', 'align' => 'right'],
        'subtotal' => ['label' => '小计', 'group' => 'items', 'align' => 'right'],
        'itemNote' => ['label' => '单品备注', 'group' => 'items', 'align' => 'left'],
        'itemNo' => ['label' => '显示序号', 'group' => 'items', 'align' => 'left'],
        'itemNameOwnLine' => ['label' => '菜品名称独占一行', 'group' => 'items', 'align' => 'left'],
        'qtyUnit' => ['label' => '数量显示单位', 'group' => 'items', 'align' => 'right'],
        'qtyBeforePrice' => ['label' => '数量在单价前', 'group' => 'items', 'align' => 'right'],
        'comboDetail' => ['label' => '套餐打印明细', 'group' => 'items', 'align' => 'left'],
        'itemCount' => ['label' => '菜品总数', 'group' => 'items', 'align' => 'right'],

        'total' => ['label' => '消费合计', 'group' => 'payment', 'align' => 'right'],
        'discount' => ['label' => '优惠金额', 'group' => 'payment', 'align' => 'right'],
        'couponDiscount' => ['label' => '优惠券抵扣', 'group' => 'payment', 'align' => 'right'],
        'earnPoints' => ['label' => '获得积分', 'group' => 'payment', 'align' => 'right'],
        'amountDue' => ['label' => '应付金额', 'group' => 'payment', 'size' => 'large', 'align' => 'right'],
        'payment' => ['label' => '支付信息', 'group' => 'payment', 'align' => 'left'],
        'refundTotal' => ['label' => '退款合计', 'group' => 'payment', 'size' => 'large', 'align' => 'right'],
        'refundMethod' => ['label' => '退款方式', 'group' => 'payment', 'align' => 'left'],
        'rechargeAmount' => ['label' => '充值金额', 'group' => 'payment', 'size' => 'large', 'align' => 'right'],
        'giftAmount' => ['label' => '赠送金额', 'group' => 'payment', 'align' => 'right'],
        'giftPoints' => ['label' => '赠送积分', 'group' => 'payment', 'align' => 'right'],
        'creditedAmount' => ['label' => '到账金额', 'group' => 'payment', 'size' => 'large', 'align' => 'right'],

        'remark' => ['label' => '备注', 'group' => 'bottom', 'align' => 'left'],
        'operatedAt' => ['label' => '操作时间', 'group' => 'bottom', 'align' => 'left'],
        'operator' => ['label' => '操作员', 'group' => 'bottom', 'align' => 'left'],
        'waiter' => ['label' => '服务员', 'group' => 'bottom', 'align' => 'left'],
        'contact' => ['label' => '联系方式', 'group' => 'bottom', 'align' => 'left'],
        'address' => ['label' => '地址', 'group' => 'bottom', 'align' => 'left'],
        'footer' => ['label' => '脚注', 'group' => 'bottom', 'custom' => true, 'size' => 'small', 'align' => 'center'],
    ];

    /** 各类型字段顺序（未列出的字段不会出现在该类型模板中） */
    private const TYPE_FIELDS = [
        'settle' => [
            'image', 'docType', 'shopName', 'subtitle', 'pickupNo', 'tableNo', 'people', 'source', 'orderNo',
            'memberCardNo', 'memberFaceNo', 'memberName', 'memberLevel', 'memberPhone', 'balance', 'points',
            'receiver', 'receiverPhone', 'deliveryAddress', 'deliveryTime',
            'items', 'unitPrice', 'qty', 'subtotal', 'itemNote', 'itemNameOwnLine', 'qtyUnit', 'qtyBeforePrice',
            'comboDetail', 'itemCount',
            'total', 'discount', 'couponDiscount', 'earnPoints', 'amountDue', 'payment',
            'remark', 'operatedAt', 'operator', 'waiter', 'contact', 'address', 'footer',
        ],
        'guest' => [
            'image', 'docType', 'shopName', 'subtitle', 'pickupNo', 'tableNo', 'people', 'source',
            'items', 'qty', 'itemNote', 'itemNo', 'qtyUnit', 'comboDetail', 'itemCount',
            'remark', 'operatedAt', 'operator', 'waiter', 'contact', 'address', 'footer',
        ],
        'cancel_refund' => [
            'image', 'docType', 'shopName', 'subtitle', 'pickupNo', 'tableNo', 'orderNo', 'orderTime',
            'items', 'qty', 'subtotal', 'itemNameOwnLine', 'qtyUnit', 'comboDetail',
            'refundTotal', 'refundMethod',
            'remark', 'contact', 'address', 'footer',
        ],
        'recharge' => [
            'image', 'docType', 'shopName', 'subtitle', 'source', 'orderNo',
            'memberCardNo', 'memberFaceNo', 'memberName', 'memberLevel', 'memberPhone', 'balance', 'points',
            'rechargeAmount', 'giftAmount', 'giftPoints', 'creditedAmount', 'payment',
            'remark', 'operatedAt', 'operator', 'contact', 'address', 'footer',
        ],
    ];

    /** 分组顺序与显示名 */
    public const GROUPS = [
        'header' => '标题 / 单据区域',
        'member' => '会员区域',
        'items' => '菜品区域',
        'payment' => '支付 / 充值区域',
        'bottom' => '底部区域',
    ];

    /** 默认关闭的字段（其余默认开启；无值的字段渲染时仍跳过） */
    private const DEFAULT_OFF = ['image', 'subtitle', 'receiver', 'receiverPhone', 'deliveryAddress', 'deliveryTime', 'itemNo'];

    public static function typeList(string $locale = 'zh-CN'): array
    {
        $out = [];
        foreach (self::TYPES as $key => $meta) {
            $out[] = [
                'k' => $key,
                'name' => TicketFieldLabels::typeName($key, $locale),
                'implemented' => (bool)$meta['implemented'],
                'globalOnly' => !empty($meta['global_only']),
                'legacySections' => !empty($meta['legacy_sections']),
            ];
        }
        return $out;
    }

    /** 字段分组名（编辑器页签/分组标题） */
    public static function groups(string $locale = 'zh-CN'): array
    {
        $out = [];
        foreach (array_keys(self::GROUPS) as $key) {
            $out[$key] = TicketFieldLabels::groupName($key, $locale);
        }
        return $out;
    }

    public static function isImplemented(string $type): bool
    {
        return !empty(self::TYPES[$type]['implemented']);
    }

    public static function isGlobalOnly(string $type): bool
    {
        return !empty(self::TYPES[$type]['global_only']);
    }

    public static function isLegacySections(string $type): bool
    {
        return !empty(self::TYPES[$type]['legacy_sections']);
    }

    public static function displayName(string $type, string $locale = 'zh-CN'): string
    {
        if (isset(self::TYPES[$type])) return TicketFieldLabels::typeName($type, $locale);
        return $type;
    }

    /** 某类型的字段元数据（按打印顺序；label 按语言本地化） */
    public static function fieldsFor(string $type, string $locale = 'zh-CN'): array
    {
        $keys = self::TYPE_FIELDS[$type] ?? [];
        $out = [];
        foreach ($keys as $key) {
            $meta = self::FIELDS[$key] ?? [];
            $out[] = [
                'k' => $key,
                'label' => TicketFieldLabels::label($key, $locale),
                'group' => (string)($meta['group'] ?? 'header'),
                'sensitive' => !empty($meta['sensitive']),
                'custom' => !empty($meta['custom']),
                'defaultOn' => !in_array($key, self::DEFAULT_OFF, true),
                'defaultSize' => (string)($meta['size'] ?? 'normal'),
                'defaultAlign' => (string)($meta['align'] ?? 'left'),
            ];
        }
        return $out;
    }

    /** 默认 v2 版式 */
    public static function defaultLayout(string $type): array
    {
        $fields = [];
        $order = 0;
        foreach (self::fieldsFor($type) as $f) {
            $fields[] = [
                'k' => $f['k'],
                'on' => $f['defaultOn'] ? 1 : 0,
                'fontSize' => $f['defaultSize'],
                'align' => $f['defaultAlign'],
                'privacy' => 0,
                'text' => '',
                'order' => $order++,
            ];
        }
        return [
            'layoutVersion' => self::LAYOUT_VERSION,
            'type' => $type,
            'image' => ['path' => '', 'on' => 0],
            'fields' => $fields,
        ];
    }

    /**
     * 归一化 v2 / v1 版式。
     * v1 {type,sections}：按字段映射转换（section k → field k）。
     * 未知字段/类型键一律丢弃；缺失字段补默认（关闭）。
     */
    /**
     * 解析数据库中的 layout JSON。损坏 JSON 必须显式失败（fail-closed），
     * 不能静默回落默认版式继续打印。
     * @throws \InvalidArgumentException
     */
    public static function decodeLayout(string $json): array
    {
        $raw = json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($raw)) {
            throw new \InvalidArgumentException('E_TPL_LAYOUT_INVALID');
        }
        return $raw;
    }

    /**
     * 严格结构校验（fail-closed）：空对象、空 fields、缺 fields/sections、
     * type/layoutVersion 与结构不匹配一律拒绝，禁止静默回落默认版式。
     * kitchen 走旧 sections 结构；其余类型接受 v2 fields 或 v1 sections。
     * @throws \InvalidArgumentException E_TPL_LAYOUT_INVALID
     */
    public static function assertSupportedLayout(string $type, $raw): void
    {
        if (!isset(self::TYPES[$type])) {
            throw new \InvalidArgumentException('E_TPL_LAYOUT_INVALID');
        }
        if (!is_array($raw) || $raw === []) {
            throw new \InvalidArgumentException('E_TPL_LAYOUT_INVALID');
        }
        $hasFields = array_key_exists('fields', $raw);
        $hasSections = array_key_exists('sections', $raw);
        $isBareList = !$hasFields && !$hasSections && isset($raw[0]) && is_array($raw[0]);
        if (!$hasFields && !$hasSections && !$isBareList) {
            throw new \InvalidArgumentException('E_TPL_LAYOUT_INVALID');
        }
        if ($hasFields && !is_array($raw['fields'])) {
            throw new \InvalidArgumentException('E_TPL_LAYOUT_INVALID');
        }
        if ($hasSections && !is_array($raw['sections'])) {
            throw new \InvalidArgumentException('E_TPL_LAYOUT_INVALID');
        }
        if (array_key_exists('image', $raw) && !is_array($raw['image'])) {
            throw new \InvalidArgumentException('E_TPL_LAYOUT_INVALID');
        }
        $declaredType = array_key_exists('type', $raw) ? (string)$raw['type'] : '';
        if ($declaredType !== '' && $declaredType !== $type) {
            throw new \InvalidArgumentException('E_TPL_LAYOUT_INVALID');
        }
        $version = array_key_exists('layoutVersion', $raw) ? (int)$raw['layoutVersion'] : null;
        if ($version !== null && !in_array($version, [1, 2], true)) {
            throw new \InvalidArgumentException('E_TPL_LAYOUT_INVALID');
        }
        if ($version === 2 && !$hasFields) {
            throw new \InvalidArgumentException('E_TPL_LAYOUT_INVALID');
        }
        if ($version === 1 && !$hasSections && !$isBareList) {
            throw new \InvalidArgumentException('E_TPL_LAYOUT_INVALID');
        }

        if ($type === 'kitchen') {
            // kitchen 只有旧 sections 语义；fields 不得静默改写为默认版式
            if (!$hasSections && !$isBareList) {
                throw new \InvalidArgumentException('E_TPL_LAYOUT_INVALID');
            }
            $rows = $hasSections ? $raw['sections'] : $raw;
            $allowed = self::KITCHEN_SECTION_KEYS;
            $seen = 0;
            foreach ($rows as $s) {
                if (is_array($s) && in_array((string)($s['k'] ?? ''), $allowed, true)) $seen++;
            }
            if ($seen === 0) throw new \InvalidArgumentException('E_TPL_LAYOUT_INVALID');
            return;
        }

        if ($hasFields) {
            if ($raw['fields'] === []) {
                throw new \InvalidArgumentException('E_TPL_LAYOUT_INVALID');
            }
            $seen = 0;
            foreach ($raw['fields'] as $f) {
                if (is_array($f) && isset(self::FIELDS[(string)($f['k'] ?? '')])) $seen++;
            }
            if ($seen === 0) throw new \InvalidArgumentException('E_TPL_LAYOUT_INVALID');
            return;
        }
        $rows = $hasSections ? $raw['sections'] : $raw;
        $legacyMap = [
            'title' => 'docType', 'header' => 'subtitle', 'table' => 'tableNo',
            'time' => 'operatedAt', 'stall' => 'source', 'total' => 'itemCount',
        ];
        $seen = 0;
        foreach ($rows as $s) {
            if (!is_array($s)) continue;
            $k = (string)($s['k'] ?? '');
            $k = $legacyMap[$k] ?? $k;
            if (isset(self::FIELDS[$k])) $seen++;
        }
        if ($seen === 0) throw new \InvalidArgumentException('E_TPL_LAYOUT_INVALID');
    }

    /** kitchen 旧版 sections 的合法键（与 TblgoodsTicketTrait 的旧版式保持一致） */
    public const KITCHEN_SECTION_KEYS = [
        'title', 'header', 'orderNo', 'table', 'time', 'stall', 'items', 'total', 'remark', 'footer',
    ];

    /**
     * 归一化版式。结构类型不匹配（fields/sections 非数组等）抛异常；
     * 未知字段键属于可扩展空间，按白名单丢弃。
     * @throws \InvalidArgumentException
     */
    public static function normalize(string $type, $raw): array
    {
        if (!isset(self::TYPES[$type])) {
            $type = 'kitchen';
        }
        if ($raw !== null) {
            self::assertSupportedLayout($type, $raw);
        }
        if ($raw !== null && !is_array($raw)) {
            throw new \InvalidArgumentException('E_TPL_LAYOUT_INVALID');
        }
        $def = self::defaultLayout($type);
        $defByKey = [];
        foreach ($def['fields'] as $f) $defByKey[$f['k']] = $f;

        $incoming = [];
        if (is_array($raw)) {
            if (!empty($raw['fields']) && is_array($raw['fields'])) {
                $incoming = $raw['fields'];
            } elseif (!empty($raw['sections']) && is_array($raw['sections'])) {
                foreach ($raw['sections'] as $s) {
                    if (!is_array($s)) continue;
                    $incoming[] = [
                        'k' => (string)($s['k'] ?? ''),
                        'on' => !empty($s['on']) ? 1 : 0,
                        'fontSize' => !empty($s['big']) ? 'large' : 'normal',
                        'align' => $s['align'] ?? 'left',
                        'privacy' => 0,
                        'text' => $s['text'] ?? '',
                    ];
                }
            } elseif (isset($raw[0]) && is_array($raw[0])) {
                foreach ($raw as $s) {
                    if (!is_array($s)) continue;
                    $incoming[] = [
                        'k' => (string)($s['k'] ?? ''),
                        'on' => !empty($s['on']) ? 1 : 0,
                        'fontSize' => !empty($s['big']) ? 'large' : 'normal',
                        'align' => $s['align'] ?? 'left',
                        'privacy' => 0,
                        'text' => $s['text'] ?? '',
                    ];
                }
            }
        }

        // v1 section 键 → v2 字段键（兼容旧 guest 模板）
        $legacyMap = [
            'title' => 'docType', 'header' => 'subtitle', 'table' => 'tableNo',
            'time' => 'operatedAt', 'stall' => 'source', 'total' => 'itemCount',
        ];
        $byKey = [];
        foreach ($incoming as $f) {
            if (!is_array($f)) continue;
            $k = (string)($f['k'] ?? '');
            $k = $legacyMap[$k] ?? $k;
            if (!isset($defByKey[$k]) || isset($byKey[$k])) continue;
            $size = (string)($f['fontSize'] ?? $defByKey[$k]['fontSize']);
            if (!in_array($size, ['small', 'normal', 'large'], true)) $size = 'normal';
            $align = (string)($f['align'] ?? $defByKey[$k]['align']);
            if (in_array($align, ['l', 'left'], true)) $align = 'left';
            elseif (in_array($align, ['c', 'center'], true)) $align = 'center';
            elseif (in_array($align, ['r', 'right'], true)) $align = 'right';
            else $align = 'left';
            $byKey[$k] = [
                'k' => $k,
                'on' => empty($f['on']) ? 0 : 1,
                'fontSize' => $size,
                'align' => $align,
                'privacy' => empty($f['privacy']) ? 0 : 1,
                'text' => mb_substr(trim((string)($f['text'] ?? '')), 0, 200),
            ];
        }

        // 保留编辑器提交的顺序：先按 incoming 出现顺序，再补未出现的默认字段（关闭）。
        // 没有 incoming 字段时直接返回默认版式，避免把默认开启的字段误关。
        $fields = [];
        if (!$byKey) {
            $fields = $def['fields'];
        } else {
            $seen = [];
            foreach ($incoming as $f) {
                if (!is_array($f)) continue;
                $k = (string)($f['k'] ?? '');
                $k = $legacyMap[$k] ?? $k;
                if (!isset($byKey[$k]) || isset($seen[$k])) continue;
                $seen[$k] = true;
                $fields[] = $byKey[$k];
            }
            foreach ($def['fields'] as $f) {
                if (!isset($seen[$f['k']])) {
                    $row = $f;
                    $row['on'] = 0;
                    $fields[] = $row;
                }
            }
        }
        foreach ($fields as $i => &$row) $row['order'] = $i;
        unset($row);
        $image = ['path' => '', 'on' => 0];
        if (is_array($raw) && isset($raw['image']) && is_array($raw['image'])) {
            $path = trim((string)($raw['image']['path'] ?? ''));
            // 只接受受管目录下的规范相对路径：
            //   receipt-assets/<shop_code>/<hex>.(png|jpg|jpeg|webp)
            // 非空但不符合规范（绝对路径/URL/穿越/反斜杠/未知扩展名）直接拒绝，
            // 不做静默清空，避免看起来保存成功但图片不打印。
            if ($path !== '' && !self::isManagedAssetPath($path)) {
                throw new \InvalidArgumentException('E_TPL_IMAGE_PATH_INVALID');
            }
            $safe = $path !== '';
            $image = ['path' => $safe ? $path : '', 'on' => $safe && !empty($raw['image']['on']) ? 1 : 0];
        }
        return [
            'layoutVersion' => self::LAYOUT_VERSION,
            'type' => $type,
            'image' => $image,
            'fields' => $fields,
        ];
    }

    /** 顶部图片是否受管相对路径（防绝对路径/URL/目录穿越/符号链接逃逸） */
    public static function isManagedAssetPath(string $path): bool
    {
        if ($path === '' || strlen($path) > 200) return false;
        $backslash = chr(92);
        $nul = chr(0);
        if (strpos($path, '..') !== false || strpos($path, $backslash) !== false
            || strpos($path, $nul) !== false) return false;
        if ($path[0] === '/' || $path[0] === $backslash) return false;
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $path)) return false; // C:/ 或 scheme
        return (bool)preg_match('#^receipt-assets/[A-Za-z0-9_-]+/[a-f0-9]{16,64}\.[a-z]+$#', $path)
            && (bool)preg_match('#\.(png|jpe?g|webp)$#', $path);
    }

    /**
     * 把受管相对路径解析为真实文件路径，确保 realpath 仍落在
     * <webRoot>/receipt-assets 下（防符号链接逃逸）。不存在或不安全返回 null。
     */
    public static function resolveManagedAsset(string $webRoot, string $path): ?string
    {
        if (!self::isManagedAssetPath($path)) return null;
        $base = str_replace(chr(92), '/', rtrim($webRoot, '/'));
        $root = realpath($base . '/receipt-assets');
        $full = realpath($base . '/' . $path);
        if ($root === false || $full === false) return null;
        $rootNorm = rtrim(str_replace(chr(92), '/', $root), '/') . '/';
        $fullNorm = str_replace(chr(92), '/', $full);
        return str_starts_with($fullNorm, $rootNorm) ? $full : null;
    }

    /**
     * 校验「已归一化」的 v2 版式（打印链路/前端打印载荷使用）。
     * 与 assertSupportedLayout 不同：这里只接受 layoutVersion=2 + 非空 fields，
     * 防止调用方绕过归一化直接塞入默认/空结构造成静默出票。
     * @throws \InvalidArgumentException E_TPL_LAYOUT_INVALID
     */
    public static function assertNormalizedLayout(string $expectedType, $layout): void
    {
        if (!is_array($layout)) {
            throw new \InvalidArgumentException('E_TPL_LAYOUT_INVALID');
        }
        $type = (string)($layout['type'] ?? '');
        if ($expectedType !== '' && $type !== '' && $type !== $expectedType) {
            throw new \InvalidArgumentException('E_TPL_LAYOUT_INVALID');
        }
        if ((int)($layout['layoutVersion'] ?? 0) !== self::LAYOUT_VERSION) {
            throw new \InvalidArgumentException('E_TPL_LAYOUT_INVALID');
        }
        $fields = $layout['fields'] ?? null;
        if (!is_array($fields) || $fields === []) {
            throw new \InvalidArgumentException('E_TPL_LAYOUT_INVALID');
        }
        $seen = 0;
        foreach ($fields as $f) {
            if (is_array($f) && isset(self::FIELDS[(string)($f['k'] ?? '')])) $seen++;
        }
        if ($seen === 0) {
            throw new \InvalidArgumentException('E_TPL_LAYOUT_INVALID');
        }
        if (array_key_exists('image', $layout)) {
            if (!is_array($layout['image'])) {
                throw new \InvalidArgumentException('E_TPL_LAYOUT_INVALID');
            }
            $path = trim((string)($layout['image']['path'] ?? ''));
            if ($path !== '' && !self::isManagedAssetPath($path)) {
                throw new \InvalidArgumentException('E_TPL_IMAGE_PATH_INVALID');
            }
        }
    }

    /** 单据事件类型 → 模板类型键（settle/recharge/cancel_refund/guest/kitchen） */
    public static function templateTypeForDocType(string $docType): string
    {
        $docType = strtolower(trim($docType));
        if (in_array($docType, ['cancel', 'refund'], true)) return 'cancel_refund';
        if (in_array($docType, ['settle', 'prebill'], true)) return 'settle';
        if ($docType === 'recharge') return 'recharge';
        if ($docType === 'guest') return 'guest';
        return 'kitchen';
    }

    /** 字段是否敏感（隐私开关只对这些字段生效） */
    public static function isSensitive(string $key): bool
    {
        return !empty(self::FIELDS[$key]['sensitive']);
    }

    /** 手机号：138****8000 */
    public static function maskPhone(string $value): string
    {
        $value = trim($value);
        if ($value === '') return '';
        $digits = preg_replace('/\D/', '', $value) ?? '';
        if (strlen($digits) >= 11) return substr($digits, 0, 3) . '****' . substr($digits, -4);
        if (strlen($digits) >= 7) return substr($digits, 0, 2) . '****' . substr($digits, -2);
        return str_repeat('*', max(0, mb_strlen($value) - 1)) . mb_substr($value, -1);
    }

    /** 姓名：保留首字，其余 * */
    public static function maskName(string $value): string
    {
        $value = trim($value);
        if ($value === '') return '';
        $chars = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($chars) <= 1) return $value;
        return $chars[0] . str_repeat('*', count($chars) - 1);
    }

    /** 卡号/卡面号：首尾各 4 位，中间 * */
    public static function maskCard(string $value): string
    {
        $value = trim($value);
        if ($value === '') return '';
        $len = mb_strlen($value);
        if ($len <= 8) return mb_substr($value, 0, 1) . str_repeat('*', max(0, $len - 1));
        return mb_substr($value, 0, 4) . str_repeat('*', max(0, $len - 8)) . mb_substr($value, -4);
    }

    /** 按字段键脱敏；privacy=0 或非敏感字段原样返回 */
    public static function maskField(string $key, string $value, bool $privacy): string
    {
        if (!$privacy || !self::isSensitive($key)) return $value;
        if ($key === 'memberPhone' || $key === 'receiverPhone') return self::maskPhone($value);
        if ($key === 'memberName') return self::maskName($value);
        return self::maskCard($value);
    }
}
