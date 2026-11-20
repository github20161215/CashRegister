<?php

declare(strict_types=1);

namespace app\print;

/**
 * 后厨档口按单据类型独立开关/份数（2026-11-19）。
 *
 * 单一来源：stall-save/stall-list、PrintPlanner 都使用这里的枚举、
 * 归一化和旧数据兼容口径，禁止各处再维护一份 ticket_types/copies 规则。
 *
 * doc_type 固定四类：
 *   make            制作单
 *   refund_cancel   退菜 / 撤台（refund + cancel）
 *   transfer_merge  转台 / 并台（table_change + merge）
 *   rush            催菜单
 */
final class StallTicketRules
{
    public const DOC_TYPES = ['make', 'refund_cancel', 'transfer_merge', 'rush'];
    public const LABELS = [
        'make' => '制作单',
        'refund_cancel' => '退菜/撤台',
        'transfer_merge' => '转台/并台',
        'rush' => '催菜单',
    ];

    /** 新档口/无规则时的全关默认 */
    public static function allDisabled(): array
    {
        $out = [];
        foreach (self::DOC_TYPES as $type) {
            $out[$type] = ['enabled' => false, 'copies' => 1];
        }
        return $out;
    }

    /** 结构化规则归一化：白名单、1..5 份、固定顺序 */
    public static function normalize($raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) $raw = [];
        $out = [];
        foreach (self::DOC_TYPES as $type) {
            $r = is_array($raw[$type] ?? null) ? $raw[$type] : [];
            $copies = (int)($r['copies'] ?? 1);
            if ($copies < 1) $copies = 1;
            if ($copies > 5) $copies = 5;
            $out[$type] = [
                'enabled' => !empty($r['enabled']),
                'copies' => $copies,
            ];
        }
        return $out;
    }

    /**
     * 旧 ticket_types/copies → 四类规则（只用于迁移等价/旧客户端兼容）。
     * - make：旧值为空（旧默认制作单）或含「制作单」时开启；
     * - 客单丢弃，不生成后厨规则；
     * - refund_cancel/rush：当前事件链会自动打印，保留开启并使用旧份数；
     * - transfer_merge：当前没有事件，默认关闭。
     */
    public static function legacyDefaults($ticketTypes, $copies): array
    {
        $raw = trim((string)$ticketTypes);
        $hasMake = $raw === '';
        foreach (explode(',', $raw) as $t) {
            if (trim((string)$t) === '制作单') $hasMake = true;
        }
        $c = (int)$copies;
        if ($c < 1) $c = 1;
        if ($c > 5) $c = 5;
        return self::normalize([
            'make' => ['enabled' => $hasMake, 'copies' => $c],
            'refund_cancel' => ['enabled' => true, 'copies' => $c],
            'transfer_merge' => ['enabled' => false, 'copies' => 1],
            'rush' => ['enabled' => true, 'copies' => $c],
        ]);
    }

    /**
     * 某档口最终规则：
     *   - 有规则行：按规则行；缺失的 doc_type 用旧数据默认补齐（兼容部分迁移）。
     *   - 无规则行/旧表：按旧 ticket_types/copies 推导。
     */
    public static function forStall(array $rowsByType, array $stall): array
    {
        if (!$rowsByType) {
            return self::legacyDefaults($stall['ticket_types'] ?? '', $stall['copies'] ?? 1);
        }
        $legacy = self::legacyDefaults($stall['ticket_types'] ?? '', $stall['copies'] ?? 1);
        $out = [];
        foreach (self::DOC_TYPES as $type) {
            $r = $rowsByType[$type] ?? null;
            if (!is_array($r)) {
                $out[$type] = $legacy[$type];
                continue;
            }
            $copies = (int)($r['copies'] ?? $legacy[$type]['copies']);
            if ($copies < 1) $copies = 1;
            if ($copies > 5) $copies = 5;
            $out[$type] = [
                'enabled' => (int)($r['enabled'] ?? 0) === 1,
                'copies' => $copies,
            ];
        }
        return $out;
    }

    /** 事件类型 → 规则 key；非后厨规则事件返回 '' */
    public static function keyForEventType(string $eventType): string
    {
        switch ($eventType) {
            case 'make':
                return 'make';
            case 'rush':
                return 'rush';
            case 'refund':
            case 'cancel':
                return 'refund_cancel';
            case 'transfer':
            case 'merge':
            case 'table_change':
                return 'transfer_merge';
            default:
                return '';
        }
    }

    /** 规则摘要（日志/旧字段兼容），如“制作单×2、催菜单×1” */
    public static function summary(array $rules): string
    {
        $out = [];
        foreach (self::DOC_TYPES as $type) {
            $r = $rules[$type] ?? null;
            if (!is_array($r) || empty($r['enabled'])) continue;
            $out[] = self::LABELS[$type] . '×' . max(1, min(5, (int)($r['copies'] ?? 1)));
        }
        return implode('、', $out);
    }

    /** 规则行 → [stallId => [docType => row]] */
    public static function loadForShop(\PDO $pdo, string $shopCode): array
    {
        try {
            $st = $pdo->prepare(
                'SELECT stall_id, doc_type, copies, enabled FROM stall_ticket_rules
                  WHERE shop_code = ? ORDER BY stall_id ASC, doc_type ASC');
            $st->execute([$shopCode]);
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return [];   // 旧库未迁移：按旧 ticket_types/copies 兼容
        }
        $out = [];
        foreach ($rows as $r) {
            $sid = (int)$r['stall_id'];
            $type = (string)$r['doc_type'];
            if ($sid <= 0 || !in_array($type, self::DOC_TYPES, true)) continue;
            $out[$sid][$type] = $r;
        }
        return $out;
    }
}
