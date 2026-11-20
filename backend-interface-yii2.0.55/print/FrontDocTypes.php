<?php

declare(strict_types=1);

namespace app\print;

/**
 * 前台小票机单据白名单（2026-11-19）。
 *
 * 单一来源：打印机保存/列表、PrintPlanner 前台路由、老板助手远程交班单
 * 都使用这里的枚举与归一化，禁止各自维护一份字符串。
 *
 * 存储格式：tbl_printers.front_doc_types，逗号分隔，顺序固定。
 * 映射：
 *   - prebill（预结单）→ settle（结账单）
 *   - refund / cancel → refund_cancel（退菜/撤台单）
 *   - deposit（订金收据）→ storage（寄存类；需求未单列订金选项）
 */
final class FrontDocTypes
{
    public const ALL = ['settle', 'guest', 'recharge', 'refund_cancel', 'storage', 'shift'];

    /** 事件类型/单据类型 → 开关 key；未知返回 '' */
    public static function keyForEventType(string $eventType): string
    {
        switch ($eventType) {
            case 'prebill':
                return 'settle';
            case 'refund':
            case 'cancel':
                return 'refund_cancel';
            case 'deposit':
                return 'storage';
            default:
                return in_array($eventType, self::ALL, true) ? $eventType : '';
        }
    }

    /** 数组/逗号字符串 → 规范化逗号字符串（未知值忽略、去重、固定顺序） */
    public static function normalize($input): string
    {
        if (is_string($input)) {
            $input = $input === '' ? [] : explode(',', $input);
        }
        if (!is_array($input)) return '';
        $picked = [];
        foreach ($input as $v) {
            $v = trim((string)$v);
            if ($v !== '' && in_array($v, self::ALL, true)) $picked[$v] = true;
        }
        $out = [];
        foreach (self::ALL as $v) {
            if (isset($picked[$v])) $out[] = $v;
        }
        return implode(',', $out);
    }

    /** 数据库字符串 → 数组（顺序按 ALL） */
    public static function parse($raw): array
    {
        $s = self::normalize($raw);
        return $s === '' ? [] : explode(',', $s);
    }

    /** 某单据类型是否在已保存白名单中 */
    public static function enabled($raw, string $docType): bool
    {
        $key = self::keyForEventType($docType);
        if ($key === '') return false;
        return in_array($key, self::parse($raw), true);
    }
}
