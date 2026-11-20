<?php

declare(strict_types=1);

namespace app\services\print;

use PDO;

/**
 * 菜品 → 有效档口集合解析（PrintPlanner 与 KDS 共用，2026-11-19 固化）。
 *
 * 口径与收银端「后厨档口 → 菜品单品→档口」当前生效列一致：
 *   1. 基础集合：stall_category_map 中该菜品分类对应的全部档口；
 *   2. 单品例外：stall_item_map[product_id]
 *        - action=exclude 先从基础集合剔除（分类矩阵不能再把它加回）；
 *        - action=add 再加入（即使分类未映射也能加入）；
 *   3. 输出按 stall_id 升序去重。
 *
 * 禁止读取 tbl_products.stall_id 旧字段：该字段是历史单档口路由，与
 * 「分类默认 + 单品例外」的打印规划口径不一致，会继续造成 KDS 与后厨
 * 制作单显示不一致（2026-11-19 KDS 关联档口过滤修复）。
 *
 * 本类同时提供批量的 PDO 加载方法，KDS 轮询/打印规划每请求调用一次即可，
 * 不要逐菜品查询（N+1）。
 */
final class StallRoutingResolver
{
    /** @var array<int,array<int,int>> category_id => [stall_id..] */
    private array $byCategory;

    /** @var array<int,array<int,string>> product_id => [stall_id => add|exclude] */
    private array $itemRules;

    /** @var array<int,int> product_id => category_id（仅构造时给定集合） */
    private array $productCategory;

    /** @var array<string,array<int,int>> "product_id:category_id" => 有效档口 */
    private array $cache = [];

    public function __construct(array $byCategory, array $itemRules, array $productCategory = [])
    {
        $this->byCategory = $byCategory;
        $this->itemRules = $itemRules;
        $this->productCategory = $productCategory;
    }

    /**
     * 一次批量加载分类矩阵、单品例外与指定菜品的分类。
     *
     * @param array<int,int|string> $productIds 本批次涉及的菜品 ID（可为空）
     */
    public static function forShop(PDO $pdo, string $shopCode, array $productIds = []): self
    {
        return new self(
            self::loadCategoryMatrix($pdo, $shopCode),
            self::loadItemRules($pdo, $shopCode),
            self::loadProductCategoryIds($pdo, $shopCode, $productIds)
        );
    }

    /** 分类→档口矩阵：category_id => [stall_id..] */
    public static function loadCategoryMatrix(PDO $pdo, string $shopCode): array
    {
        $st = $pdo->prepare(
            'SELECT stall_id, category_id FROM stall_category_map
              WHERE shop_code = ? AND category_id > 0');
        $st->execute([$shopCode]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['category_id']][] = (int)$r['stall_id'];
        }
        return $out;
    }

    /** 单品例外：product_id => [stall_id => add|exclude] */
    public static function loadItemRules(PDO $pdo, string $shopCode): array
    {
        $st = $pdo->prepare(
            'SELECT product_id, stall_id, action FROM stall_item_map WHERE shop_code = ?');
        $st->execute([$shopCode]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['product_id']][(int)$r['stall_id']]
                = (string)$r['action'] === 'exclude' ? 'exclude' : 'add';
        }
        return $out;
    }

    /**
     * 批量取菜品分类 ID（category 名称 → tbl_product_categories.id）。
     * 与 itemMapPayload()/kdsProductCategoryId() 同口径：按分类名称精确匹配，取首个。
     *
     * @param array<int,int|string> $productIds
     * @return array<int,int> product_id => category_id（查不到为 0）
     */
    public static function loadProductCategoryIds(PDO $pdo, string $shopCode, array $productIds): array
    {
        $ids = [];
        foreach ($productIds as $pid) {
            $pid = (int)$pid;
            if ($pid > 0) $ids[$pid] = true;
        }
        if (!$ids) return [];
        $ids = array_keys($ids);

        $catIdByName = [];
        $st = $pdo->prepare(
            'SELECT id, name FROM tbl_product_categories WHERE shop_code = ? ORDER BY id ASC');
        $st->execute([$shopCode]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $name = trim((string)($c['name'] ?? ''));
            if ($name !== '' && !isset($catIdByName[$name])) {
                $catIdByName[$name] = (int)$c['id'];
            }
        }

        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare(
            'SELECT id, category FROM tbl_products WHERE shop_code = ? AND id IN (' . $ph . ')');
        $st->execute(array_merge([$shopCode], $ids));
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $name = trim((string)($r['category'] ?? ''));
            $out[(int)$r['id']] = $name !== '' ? (int)($catIdByName[$name] ?? 0) : 0;
        }
        return $out;
    }

    /**
     * 应用单品例外：先 exclude 剔除、再 add 追加，输出升序去重。
     *
     * @param array<int,int|string> $baseStalls
     * @param array<int|string,string> $rules stall_id => add|exclude
     * @return array<int,int>
     */
    public static function applyItemRules(array $baseStalls, array $rules): array
    {
        $out = [];
        foreach ($baseStalls as $sid) {
            $sid = (int)$sid;
            if (($rules[$sid] ?? '') === 'exclude') continue;
            if (!in_array($sid, $out, true)) $out[] = $sid;
        }
        foreach ($rules as $sid => $action) {
            $sid = (int)$sid;
            if ((string)$action !== 'add') continue;
            if (!in_array($sid, $out, true)) $out[] = $sid;
        }
        sort($out, SORT_NUMERIC);
        return $out;
    }

    /**
     * 单个菜品的有效档口集合。
     *
     * @param int      $productId  菜品 ID（用于取单品例外）
     * @param int|null $categoryId 分类 ID；null 时用构造时批量加载的分类映射
     * @return array<int,int> 升序去重的 stall_id 列表；空数组表示「未关联档口」
     */
    public function effectiveStalls(int $productId, ?int $categoryId = null): array
    {
        if ($categoryId === null) {
            $categoryId = (int)($this->productCategory[$productId] ?? 0);
        }
        $categoryId = (int)$categoryId;
        $key = $productId . ':' . $categoryId;
        if (array_key_exists($key, $this->cache)) return $this->cache[$key];

        $base = $this->byCategory[$categoryId] ?? [];
        return $this->cache[$key] = self::applyItemRules($base, $this->itemRules[$productId] ?? []);
    }
}
