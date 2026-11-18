<?php

namespace app\controllers;

use yii\web\Controller;
use Yii;
use yii\web\Response;

/**
 * 商品管理控制器（收银机端，tbl_products + tbl_product_categories）
 *
 * 从 TblgoodsController 拆分而来；继承以复用 currentShopCode / writeOpLog 等公共方法。
 * 路由：index.php?r=product/<kebab-case>
 *   GET/POST  product/page-list        分页列表 + 统计 + 分类计数
 *   POST      product/save             新增 / 修改商品（含图片/编号/税率/折扣规则）
 *   POST      product/upload-image     菜品图片上传（base64 → web/uploads/products）
 *   POST      product/price            改价（临时价/恢复/转正式）
 *   POST      product/stock            改库存
 *   POST      product/toggle           停售 / 恢复在售
 *   POST      product/batch-price      批量改价
 *   POST      product/category-add     新增分类
 *   POST      product/category-rename  重命名分类
 *   POST      product/category-delete  删除分类
 */
class ProductController extends TblgoodsController
{
    /** 商品字段校验用枚举 */
    private const UNITS = ['份', '称重'];
    private const TAX_TYPES = ['价内含税', '价外加税', '固定金额'];
    private const TAGS = ['', '招牌', '新品'];

    // 纯无状态 API（Bearer / 机器码 / KDS 自定义 header 鉴权，无 cookie/session），CSRF 不适用；决策依据见 controllers/AuthGate.php 头注
    public $enableCsrfValidation = false;

    // ==================== 辅助 ====================

    /** 单行状态推导：已停售/已沽清/临时价/即将售罄/在售 */
    private function productRowStatus($soldout, $stock, $price, $origPrice)
    {
        if ((int)$soldout === 1) {
            return $stock > 0 ? '已停售' : '已沽清';
        }
        if ($stock <= 0) return '已沽清';
        if ($origPrice !== null && abs((float)$price - (float)$origPrice) > 0.001) return '临时价';
        if ($stock <= 5) return '即将售罄';
        return '在售';
    }

    /**
     * 本店分类列表（tbl_product_categories；只返回启用且未删除的分类）。
     * 分类表完全为空的历史库才回源 tbl_products 去重，避免隐藏分类被兜底逻辑重新显示。
     */
    private function productCategoryList($shopCode)
    {
        $total = (int)Yii::$app->db->createCommand(
            'SELECT COUNT(*) FROM tbl_product_categories WHERE shop_code = :c',
            [':c' => $shopCode])->queryScalar();
        if ($total === 0) {
            return Yii::$app->db->createCommand(
                "SELECT DISTINCT category FROM tbl_products WHERE shop_code = :c AND category <> '' ORDER BY category",
                [':c' => $shopCode])->queryColumn();
        }
        return Yii::$app->db->createCommand(
            'SELECT name FROM tbl_product_categories
              WHERE shop_code = :c AND deleted_at IS NULL AND status = 1
              ORDER BY sort ASC, id ASC',
            [':c' => $shopCode])->queryColumn();
    }

    /** 生成下一个菜品编号（本店 D-0001 递增，撞号自动跳过） */
    private function nextProductCode($db, $shop)
    {
        $max = (int)$db->createCommand(
            "SELECT COALESCE(MAX(CAST(RIGHT(code, 4) AS UNSIGNED)), 0)
               FROM tbl_products WHERE shop_code = :c AND code LIKE 'D-%'",
            [':c' => $shop])->queryScalar();
        for ($i = $max + 1; $i < $max + 1000; $i++) {
            $code = 'D-' . str_pad($i, 4, '0', STR_PAD_LEFT);
            $exists = $db->createCommand(
                'SELECT COUNT(*) FROM tbl_products WHERE shop_code = :c AND code = :k',
                [':c' => $shop, ':k' => $code])->queryScalar();
            if (!$exists) return $code;
        }
        return 'D-' . date('His');  // 理论兜底
    }

    private function body()
    {
        return json_decode(Yii::$app->request->getRawBody(), true) ?: [];
    }

    // ==================== 列表 ====================

    /**
     * 分页列表 + 统计 + 分类计数
     * 入参：{ page, category('全部'|'停售'|分类名), keyword }
     */
    public function actionPageList()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $db = Yii::$app->db;
        $shop = $this->currentShopCode();
        $data = $this->body();

        $page = max(1, (int)($data['page'] ?? 1));
        $pageSize = 15;
        $category = trim((string)($data['category'] ?? '全部'));
        $keyword = trim((string)($data['keyword'] ?? ''));

        // 分类计数（全量，不受搜索影响）
        $catCount = [];
        foreach ($db->createCommand(
            'SELECT category, COUNT(*) n FROM tbl_products WHERE shop_code = :c GROUP BY category',
            [':c' => $shop])->queryAll() as $r) {
            $catCount[(string)$r['category']] = (int)$r['n'];
        }
        $categories = [];
        foreach ($this->productCategoryList($shop) as $name) {
            $categories[] = ['name' => (string)$name, 'count' => $catCount[$name] ?? 0];
        }
        // 商品里有、分类表里没有的孤儿分类也补进来（历史数据兜底）
        foreach ($catCount as $name => $n) {
            if ($name !== '' && !in_array($name, array_column($categories, 'name'))) {
                $categories[] = ['name' => $name, 'count' => $n];
            }
        }

        // 统计
        $onSale = (int)$db->createCommand(
            'SELECT COUNT(*) FROM tbl_products WHERE shop_code = :c AND soldout = 0', [':c' => $shop])->queryScalar();
        $offSale = (int)$db->createCommand(
            'SELECT COUNT(*) FROM tbl_products WHERE shop_code = :c AND soldout = 1', [':c' => $shop])->queryScalar();
        $tempPrice = (int)$db->createCommand(
            'SELECT COUNT(*) FROM tbl_products WHERE shop_code = :c AND orig_price IS NOT NULL AND ABS(price - orig_price) > 0.001',
            [':c' => $shop])->queryScalar();

        // 组装 where
        $where = 'shop_code = :c';
        $params = [':c' => $shop];
        if ($category === '停售') {
            $where .= ' AND soldout = 1';
        } elseif ($category !== '' && $category !== '全部') {
            $where .= ' AND category = :cat';
            $params[':cat'] = $category;
        }
        if ($keyword !== '') {
            $where .= ' AND (name LIKE :kw OR code LIKE :kw)';
            $params[':kw'] = '%' . $keyword . '%';
        }

        $total = (int)$db->createCommand(
            "SELECT COUNT(*) FROM tbl_products WHERE $where", $params)->queryScalar();
        $rows = $db->createCommand(
            "SELECT id, code, name, image, category, soldout, tag, spec, unit, stock_qty, use_stock, alert_qty,
                    price, orig_price, member_price, tax_rate, tax_name, tax_type,
                    member_discount, promo_discount, sales
               FROM tbl_products WHERE $where ORDER BY category ASC, id ASC
              LIMIT $pageSize OFFSET " . (($page - 1) * $pageSize), $params)->queryAll();

        // 规格/加料组关系按店铺一次取全量，供菜品编辑抽屉勾选（B5-02：按 ID 关联）
        $specRel = [];
        foreach ($db->createCommand(
            'SELECT product_id, group_id FROM tbl_product_spec_group WHERE shop_code = :c',
            [':c' => $shop])->queryAll() as $r) {
            $specRel[(int)$r['product_id']][] = (int)$r['group_id'];
        }
        $addonRel = [];
        foreach ($db->createCommand(
            'SELECT product_id, group_id FROM tbl_product_addon_group WHERE shop_code = :c',
            [':c' => $shop])->queryAll() as $r) {
            $addonRel[(int)$r['product_id']][] = (int)$r['group_id'];
        }

        $list = [];
        foreach ($rows as $r) {
            $stock = (float)$r['stock_qty'];
            $stockOut = ($stock == floor($stock)) ? (int)$stock : round($stock, 2);
            $orig = $r['orig_price'] === null ? null : round((float)$r['orig_price'], 2);
            $list[] = [
                'id'             => (int)$r['id'],
                'code'           => (string)$r['code'],
                'name'           => (string)$r['name'],
                'image'          => $this->imagePath($r['image'] ?? ''),
                'category'       => (string)$r['category'],
                'soldout'        => (int)$r['soldout'] === 1,
                'tag'            => $r['tag'] !== null ? (string)$r['tag'] : '',
                'spec'           => $r['spec'] !== null ? (string)$r['spec'] : '',
                'unit'           => (string)$r['unit'],
                'stockQty'       => $stockOut,
                'useStock'       => (int)$r['use_stock'] === 1,
                'alertQty'       => round((float)$r['alert_qty'], 2),
                'price'          => round((float)$r['price'], 2),
                'origPrice'      => $orig,
                'memberPrice'    => $r['member_price'] === null ? null : round((float)$r['member_price'], 2),
                'taxRate'        => round((float)$r['tax_rate'], 2),
                'taxName'        => (string)$r['tax_name'],
                'taxType'        => (string)$r['tax_type'],
                'memberDiscount' => (int)$r['member_discount'] === 1,
                'promoDiscount'  => (int)$r['promo_discount'] === 1,
                'sales'          => (int)$r['sales'],
                'specGroupIds'   => $specRel[(int)$r['id']] ?? [],
                'addonGroupIds'  => $addonRel[(int)$r['id']] ?? [],
                'status'         => $this->productRowStatus($r['soldout'], $stock, $r['price'], $r['orig_price']),
            ];
        }

        return ['success' => true, 'data' => [
            'list' => $list,
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
            'stats' => ['onSale' => $onSale, 'offSale' => $offSale, 'tempPrice' => $tempPrice],
            'categories' => $categories,
        ]];
    }

    // ==================== 规格 / 加料组（收银端） ====================

    /**
     * 规格组 / 加料组选项（菜品编辑抽屉勾选用）
     * 路由：index.php?r=product/group-options
     * 数据按当前设备门店过滤；与老板端规格/加料管理共用同一批表。
     */
    public function actionGroupOptions()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $db = Yii::$app->db;
        $shop = $this->currentShopCode();

        $spec = [];
        foreach ($db->createCommand(
            'SELECT id, name, type, required FROM tbl_goods_spec_group
              WHERE shop_code = :c AND status = 1 ORDER BY sort, id',
            [':c' => $shop])->queryAll() as $g) {
            $spec[] = [
                'id'       => (int)$g['id'],
                'name'     => (string)$g['name'],
                'multi'    => (int)$g['type'] === 2,
                'required' => (int)$g['required'] === 1,
            ];
        }

        $addon = [];
        foreach ($db->createCommand(
            'SELECT id, name, multi, required FROM tbl_addon_group
              WHERE shop_code = :c AND status = 1 ORDER BY sort, id',
            [':c' => $shop])->queryAll() as $g) {
            $addon[] = [
                'id'       => (int)$g['id'],
                'name'     => (string)$g['name'],
                'multi'    => (int)$g['multi'] === 1,
                'required' => (int)$g['required'] === 1,
            ];
        }

        return ['success' => true, 'message' => '', 'data' => [
            'specGroups' => $spec, 'addonGroups' => $addon,
        ]];
    }

    /**
     * 新建规格组 / 加料组（收银端）
     * 入参：{ kind:'spec'|'addon', name, items:[{name, price}] }
     * 路由：index.php?r=product/group-save
     *
     * 只创建组和选项；组与菜品的关联在菜品编辑抽屉保存时写关系表。
     * 老板端会立刻看到同一个组（同一张表、同一 shop_code）。
     */
    public function actionGroupSave()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $db = Yii::$app->db;
        $shop = $this->currentShopCode();
        $data = $this->body();

        $kind = (string)($data['kind'] ?? '');
        $name = mb_substr(trim((string)($data['name'] ?? '')), 0, 100);
        if ($name === '') return ['success' => false, 'message' => '请填写组名称'];
        if (!in_array($kind, ['spec', 'addon'], true)) {
            return ['success' => false, 'message' => '未知的组类型'];
        }

        $itemsIn = (array)($data['items'] ?? []);
        $items = [];
        foreach ($itemsIn as $it) {
            $iname = mb_substr(trim((string)($it['name'] ?? '')), 0, 100);
            if ($iname === '') continue;
            $items[] = [
                'name'  => $iname,
                'price' => round((float)($it['price'] ?? 0), 2),
            ];
        }
        if (!$items) return ['success' => false, 'message' => '请至少添加一个规格项/加料项'];

        $now = date('Y-m-d H:i:s');
        $tx = $db->beginTransaction();
        try {
            if ($kind === 'spec') {
                $sort = (int)$db->createCommand(
                    'SELECT COALESCE(MAX(sort), 0) FROM tbl_goods_spec_group WHERE shop_code = :c',
                    [':c' => $shop])->queryScalar();
                $db->createCommand()->insert('tbl_goods_spec_group', [
                    'shop_code' => $shop, 'name' => $name, 'type' => 1, 'required' => 0,
                    'sort' => $sort + 1, 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
                ])->execute();
                $gid = (int)$db->getLastInsertID();
                foreach ($items as $i => $it) {
                    $db->createCommand()->insert('tbl_goods_spec_item', [
                        'group_id' => $gid, 'name' => $it['name'], 'price_diff' => $it['price'],
                        'sort' => $i, 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
                    ])->execute();
                }
            } else {
                $sort = (int)$db->createCommand(
                    'SELECT COALESCE(MAX(sort), 0) FROM tbl_addon_group WHERE shop_code = :c',
                    [':c' => $shop])->queryScalar();
                $db->createCommand()->insert('tbl_addon_group', [
                    'shop_code' => $shop, 'name' => $name, 'multi' => 1, 'required' => 0,
                    'min_sel' => 0, 'max_sel' => 0, 'sort' => $sort + 1, 'status' => 1,
                    'created_at' => $now, 'updated_at' => $now,
                ])->execute();
                $gid = (int)$db->getLastInsertID();
                foreach ($items as $i => $it) {
                    $db->createCommand()->insert('tbl_addon_item', [
                        'group_id' => $gid, 'name' => $it['name'], 'price' => $it['price'],
                        'sort' => $i, 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
                    ])->execute();
                }
            }
            $tx->commit();
        } catch (\Throwable $e) {
            if ($tx->isActive) $tx->rollBack();
            return ['success' => false, 'message' => '保存失败：' . $e->getMessage()];
        }

        $this->writeOpLog((string)($data['operatorNo'] ?? ''), $kind === 'spec' ? '新增规格组' : '新增加料组',
            $name, '选项 ' . count($items) . ' 个', '', '收银台');

        return ['success' => true, 'message' => '已新增「' . $name . '」', 'data' => [
            'id' => $gid, 'name' => $name, 'kind' => $kind,
        ]];
    }

    /**
     * 菜品-规格组/加料组关系整体重写（调用前已完成组归属校验）。
     * 关系表是各端菜单/点餐页的唯一数据源；同时回写 spec/addons 文本兼容老接口。
     */
    private function writeProductGroups($db, $shop, $productId, $specIds, $addonIds): void
    {
        if ($specIds !== null) {
            $db->createCommand()->delete('tbl_product_spec_group',
                ['shop_code' => $shop, 'product_id' => $productId])->execute();
            foreach (array_values($specIds) as $i => $gid) {
                $db->createCommand()->insert('tbl_product_spec_group', [
                    'shop_code' => $shop, 'product_id' => $productId, 'group_id' => $gid,
                    'in_sku' => 0, 'sort' => $i, 'created_at' => date('Y-m-d H:i:s'),
                ])->execute();
            }
        }
        if ($addonIds !== null) {
            $db->createCommand()->delete('tbl_product_addon_group',
                ['shop_code' => $shop, 'product_id' => $productId])->execute();
            foreach (array_values($addonIds) as $i => $gid) {
                $db->createCommand()->insert('tbl_product_addon_group', [
                    'shop_code' => $shop, 'product_id' => $productId, 'group_id' => $gid,
                    'sort' => $i, 'created_at' => date('Y-m-d H:i:s'),
                ])->execute();
            }
        }
    }

    // ==================== 新增 / 修改 ====================

    /**
     * 新增 / 修改商品（图34 全字段）
     * 入参：{ id(0=新增), name, category, price, stock, tag(''|招牌|新品), spec,
     *         image(''=清除图片), unit('份'|'称重'),
     *         memberPrice(null=按等级折扣), taxRate, taxName, taxType,
     *         memberDiscount, promoDiscount, operatorNo }
     */
    public function actionSave()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $db = Yii::$app->db;
        $shop = $this->currentShopCode();
        $data = $this->body();

        $id = (int)($data['id'] ?? 0);
        $name = trim((string)($data['name'] ?? ''));
        $category = trim((string)($data['category'] ?? ''));
        $price = round((float)($data['price'] ?? 0), 2);
        $stock = round((float)($data['stock'] ?? 0), 2);
        $tag = trim((string)($data['tag'] ?? ''));
        $spec = trim((string)($data['spec'] ?? ''));
        $image = $this->imagePath($data['image'] ?? '');
        $unit = (string)($data['unit'] ?? '份');
        if (!in_array($unit, self::UNITS, true)) $unit = '份';
        $taxType = (string)($data['taxType'] ?? '价内含税');
        if (!in_array($taxType, self::TAX_TYPES, true)) $taxType = '价内含税';
        $taxRate = round((float)($data['taxRate'] ?? 6), 2);
        $taxName = trim((string)($data['taxName'] ?? '餐饮服务费'));
        $memberPrice = isset($data['memberPrice']) && $data['memberPrice'] !== null && $data['memberPrice'] !== ''
            ? round((float)$data['memberPrice'], 2) : null;
        $memberDiscount = !isset($data['memberDiscount']) || !empty($data['memberDiscount']) ? 1 : 0;
        $promoDiscount = !isset($data['promoDiscount']) || !empty($data['promoDiscount']) ? 1 : 0;
        $useStock = !empty($data['useStock']) ? 1 : 0;
        $alertQty = round(max(0, (float)($data['alertQty'] ?? 10)), 2);

        // 规格组 / 加料组关系：不传=不动（兼容老客户端）；传数组=整体重写。
        // 先校验组归属，再写菜品，避免菜品已保存但关系失败留下半套数据。
        $specIdsIn = array_key_exists('specGroupIds', $data)
            ? array_values(array_unique(array_filter(array_map('intval', (array)$data['specGroupIds']))))
            : null;
        $addonIdsIn = array_key_exists('addonGroupIds', $data)
            ? array_values(array_unique(array_filter(array_map('intval', (array)$data['addonGroupIds']))))
            : null;
        $specGroupNames = [];
        $addonGroupNames = [];
        if ($specIdsIn !== null && $specIdsIn) {
            $ph = []; $bind = [':c' => $shop];
            foreach ($specIdsIn as $i => $gid) { $ph[] = ':g' . $i; $bind[':g' . $i] = $gid; }
            $rows = $db->createCommand(
                'SELECT id, name FROM tbl_goods_spec_group
                  WHERE shop_code = :c AND status = 1 AND id IN (' . implode(',', $ph) . ')',
                $bind)->queryAll();
            if (count($rows) !== count($specIdsIn)) {
                return ['success' => false, 'message' => '规格组不存在或已停用，请刷新后重试'];
            }
            $nameById = array_column($rows, 'name', 'id');
            foreach ($specIdsIn as $gid) $specGroupNames[] = (string)$nameById[$gid];
        }
        if ($addonIdsIn !== null && $addonIdsIn) {
            $ph = []; $bind = [':c' => $shop];
            foreach ($addonIdsIn as $i => $gid) { $ph[] = ':g' . $i; $bind[':g' . $i] = $gid; }
            $rows = $db->createCommand(
                'SELECT id, name FROM tbl_addon_group
                  WHERE shop_code = :c AND status = 1 AND id IN (' . implode(',', $ph) . ')',
                $bind)->queryAll();
            if (count($rows) !== count($addonIdsIn)) {
                return ['success' => false, 'message' => '加料组不存在或已停用，请刷新后重试'];
            }
            $nameById = array_column($rows, 'name', 'id');
            foreach ($addonIdsIn as $gid) $addonGroupNames[] = (string)$nameById[$gid];
        }
        // 兼容文本层跟随 ID 关系更新，老接口/搜索仍能读到组名。
        // 未勾选任何规格组时保留用户手填的「规格说明」，不能被空数组覆盖。
        if ($specIdsIn !== null && $specIdsIn) $spec = implode(', ', $specGroupNames);
        $addonsText = $addonIdsIn !== null ? implode(', ', $addonGroupNames) : null;

        if ($name === '') return ['success' => false, 'message' => '请填写菜品名称'];
        if (mb_strlen($name) > 60) return ['success' => false, 'message' => '菜品名称不超过 60 个字'];
        if ($category === '') return ['success' => false, 'message' => '请选择所属分类'];
        if ($price <= 0) return ['success' => false, 'message' => '请填写正确的售价'];
        if ($stock < 0) return ['success' => false, 'message' => '库存不能为负数'];
        if (!in_array($tag, self::TAGS, true)) return ['success' => false, 'message' => '标签不合法'];
        if ($taxRate < 0 || $taxRate > 100) return ['success' => false, 'message' => '税率应在 0-100 之间'];
        if ($memberPrice !== null && $memberPrice < 0) return ['success' => false, 'message' => '会员价不能为负数'];
        if ($memberPrice !== null && $memberPrice > $price) return ['success' => false, 'message' => '会员价不能高于售价'];

        // 用到的新分类自动登记
        $exists = $db->createCommand(
            'SELECT COUNT(*) FROM tbl_product_categories WHERE shop_code = :c AND name = :n',
            [':c' => $shop, ':n' => $category])->queryScalar();
        if (!$exists) {
            $maxSort = (int)$db->createCommand(
                'SELECT COALESCE(MAX(sort), 0) FROM tbl_product_categories WHERE shop_code = :c',
                [':c' => $shop])->queryScalar();
            $db->createCommand()->insert('tbl_product_categories', [
                'shop_code' => $shop, 'name' => $category, 'sort' => $maxSort + 1, 'created_at' => date('Y-m-d H:i:s'),
            ])->execute();
        }

        if ($id > 0) {
            $old = $db->createCommand(
                'SELECT id, code, price FROM tbl_products WHERE id = :i AND shop_code = :c',
                [':i' => $id, ':c' => $shop])->queryOne();
            if (!$old) return ['success' => false, 'message' => '菜品不存在'];

            $upd = [
                'name' => $name, 'category' => $category, 'price' => $price,
                'stock_qty' => $stock, 'tag' => $tag !== '' ? $tag : null, 'spec' => $spec !== '' ? $spec : null,
                'unit' => $unit, 'tax_type' => $taxType, 'tax_rate' => $taxRate, 'tax_name' => $taxName,
                'member_price' => $memberPrice,
                'member_discount' => $memberDiscount, 'promo_discount' => $promoDiscount,
                'use_stock' => $useStock, 'alert_qty' => $alertQty,
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            if ($addonIdsIn !== null) $upd['addons'] = $addonsText;
            // image：显式传 ''=清除；传 URL=换图；不传=不动
            if (array_key_exists('image', $data)) {
                $upd['image'] = $image !== '' ? $image : null;
            }
            $db->createCommand()->update('tbl_products', $upd, ['id' => $id])->execute();
            $this->writeProductGroups($db, $shop, $id, $specIdsIn, $addonIdsIn);
            $this->writeOpLog((string)($data['operatorNo'] ?? ''), '修改商品', $name,
                '编号 ' . $old['code'] . '，售价 ¥' . number_format($price, 2));
            return ['success' => true, 'message' => '已保存「' . $name . '」', 'code' => $old['code']];
        }

        $code = $this->nextProductCode($db, $shop);
        $db->createCommand()->insert('tbl_products', [
            'shop_code' => $shop, 'code' => $code, 'name' => $name, 'category' => $category,
            'soldout' => 0, 'tag' => $tag !== '' ? $tag : null, 'spec' => $spec !== '' ? $spec : null,
            'unit' => $unit, 'stock_qty' => $stock, 'soldout_at' => null,
            'price' => $price, 'orig_price' => null, 'member_price' => $memberPrice,
            'tax_rate' => $taxRate, 'tax_name' => $taxName, 'tax_type' => $taxType,
            'member_discount' => $memberDiscount, 'promo_discount' => $promoDiscount,
            'use_stock' => $useStock, 'alert_qty' => $alertQty,
            'addons' => $addonsText,
            'image' => $image !== '' ? $image : null,
            'sales' => 0, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ])->execute();
        $newId = (int)$db->getLastInsertID();
        $this->writeProductGroups($db, $shop, $newId, $specIdsIn, $addonIdsIn);
        $this->writeOpLog((string)($data['operatorNo'] ?? ''), '新增商品', $name,
            '编号 ' . $code . '，售价 ¥' . number_format($price, 2));
        return ['success' => true, 'message' => '已新增「' . $name . '」，编号 ' . $code, 'id' => $newId, 'code' => $code];
    }

    // ==================== 菜品图片上传 ====================

    /**
     * base64 图片上传 → web/uploads/products/{shop}/{Ym}/xxx.jpg
     * 入参：{ base64(纯base64或dataURL), ext('jpg'|'png') }
     * 返回：{ success, url, path }
     *
     * 注意：url / path 一律返回「相对路径」（uploads/products/...），不拼主机名。
     * 早期版本用 request->hostInfo 拼了绝对地址，收银台以 localhost:8081 调接口时
     * 就会存成 http://localhost:8081/uploads/...，顾客手机的点餐 H5 根本打不开。
     * 现在由各端拿相对路径自行拼自己的后端基址（收银台 App.imgUrl / uniapp imgUrl）。
     */
    public function actionUploadImage()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $shop = $this->currentShopCode();
        $data = $this->body();

        $raw = (string)($data['base64'] ?? '');
        if ($raw === '') return ['success' => false, 'message' => '没有收到图片数据'];
        // 兼容 dataURL 前缀
        if (preg_match('#^data:image/(\w+);base64,#i', $raw, $m)) {
            $ext = strtolower($m[1]) === 'png' ? 'png' : 'jpg';
            $raw = substr($raw, strlen($m[0]));
        } else {
            $ext = strtolower((string)($data['ext'] ?? 'jpg')) === 'png' ? 'png' : 'jpg';
        }
        $ext = in_array($ext, ['jpg', 'jpeg', 'png']) ? ($ext === 'jpeg' ? 'jpg' : $ext) : 'jpg';

        $bin = base64_decode($raw, true);
        if ($bin === false) return ['success' => false, 'message' => '图片数据解析失败'];
        if (strlen($bin) > 2 * 1024 * 1024) return ['success' => false, 'message' => '图片不能超过 2MB'];
        $info = @getimagesizefromstring($bin);
        if (!$info || empty($info['mime']) || !in_array($info['mime'], ['image/jpeg', 'image/png'], true)) {
            return ['success' => false, 'message' => '仅支持 JPG / PNG 图片'];
        }

        $dir = Yii::getAlias('@app') . '/web/uploads/products/' . $shop . '/' . date('Ym');
        if (!is_dir($dir) && !@mkdir($dir, 0777, true)) {
            return ['success' => false, 'message' => '创建图片目录失败'];
        }
        $file = 'p' . date('YmdHis') . substr(bin2hex(random_bytes(4)), 0, 8) . '.' . $ext;
        if (@file_put_contents($dir . '/' . $file, $bin) === false) {
            return ['success' => false, 'message' => '图片保存失败'];
        }
        $rel = 'uploads/products/' . $shop . '/' . date('Ym') . '/' . $file;
        return ['success' => true, 'url' => $rel, 'path' => $rel, 'message' => '图片已上传'];
    }

    // ==================== 改价 ====================

    /**
     * 改价（保留原价 → 临时价；restore=true 恢复原价；confirm=true 转正式价）
     * 入参：{ id, price, restore, confirm }
     */
    public function actionPrice()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $db = Yii::$app->db;
        $shop = $this->currentShopCode();
        $data = $this->body();
        $id = (int)($data['id'] ?? 0);

        $row = $db->createCommand(
            'SELECT id, price, orig_price FROM tbl_products WHERE id = :i AND shop_code = :c',
            [':i' => $id, ':c' => $shop])->queryOne();
        if (!$row) return ['success' => false, 'message' => '商品不存在'];

        if (!empty($data['restore'])) {
            if ($row['orig_price'] === null) return ['success' => false, 'message' => '该商品没有临时价'];
            $db->createCommand()->update('tbl_products',
                ['price' => $row['orig_price'], 'orig_price' => null, 'updated_at' => date('Y-m-d H:i:s')],
                ['id' => $id])->execute();
            return ['success' => true, 'message' => '已恢复原价 ¥' . number_format((float)$row['orig_price'], 2)];
        }

        // 转正式价：当前价采纳为标准售价，去掉「临时价」标记（原价不再保留）
        if (!empty($data['confirm'])) {
            if ($row['orig_price'] === null) return ['success' => false, 'message' => '该商品不是临时价，无需转正式'];
            $now = round((float)$row['price'], 2);
            $db->createCommand()->update('tbl_products',
                ['orig_price' => null, 'updated_at' => date('Y-m-d H:i:s')],
                ['id' => $id])->execute();
            return ['success' => true, 'message' => '¥' . number_format($now, 2) . ' 已转为正式价'];
        }

        $price = round((float)($data['price'] ?? 0), 2);
        if ($price <= 0) return ['success' => false, 'message' => '请输入正确的售价'];
        $old = round((float)$row['price'], 2);
        $orig = $row['orig_price'] === null ? null : round((float)$row['orig_price'], 2);

        // 新价 = 原价 → 视为恢复原价；否则首次改价记原价
        if ($orig === null) $orig = $old;
        if (abs($price - $orig) < 0.005) {
            $db->createCommand()->update('tbl_products',
                ['price' => $orig, 'orig_price' => null, 'updated_at' => date('Y-m-d H:i:s')],
                ['id' => $id])->execute();
            return ['success' => true, 'message' => '已恢复原价 ¥' . number_format($orig, 2)];
        }
        $db->createCommand()->update('tbl_products',
            ['price' => $price, 'orig_price' => $orig, 'updated_at' => date('Y-m-d H:i:s')],
            ['id' => $id])->execute();
        return ['success' => true, 'message' => '已改价 ¥' . number_format($price, 2)];
    }

    // ==================== 改库存 ====================

    /**
     * 改库存（补货 > 0 自动恢复在售）
     * 入参：{ id, stock }
     */
    public function actionStock()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $db = Yii::$app->db;
        $shop = $this->currentShopCode();
        $data = $this->body();
        $id = (int)($data['id'] ?? 0);
        $stock = round((float)($data['stock'] ?? 0), 2);
        if ($stock < 0) return ['success' => false, 'message' => '库存不能为负数'];

        $row = $db->createCommand(
            'SELECT id, soldout FROM tbl_products WHERE id = :i AND shop_code = :c', [':i' => $id, ':c' => $shop])->queryOne();
        if (!$row) return ['success' => false, 'message' => '商品不存在'];

        $upd = ['stock_qty' => $stock, 'updated_at' => date('Y-m-d H:i:s')];
        $msg = '库存已更新';
        if ($stock > 0 && (int)$row['soldout'] === 1) {
            $upd['soldout'] = 0;
            $upd['soldout_at'] = null;
            $msg = '库存已更新，商品已恢复在售';
        }
        $db->createCommand()->update('tbl_products', $upd, ['id' => $id])->execute();
        return ['success' => true, 'message' => $msg];
    }

    // ==================== 停售 / 恢复 ====================

    /**
     * 停售 / 恢复在售
     * 入参：{ id, soldout }
     */
    public function actionToggle()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $db = Yii::$app->db;
        $shop = $this->currentShopCode();
        $data = $this->body();
        $id = (int)($data['id'] ?? 0);
        $soldout = !empty($data['soldout']);

        $row = $db->createCommand(
            'SELECT id, name FROM tbl_products WHERE id = :i AND shop_code = :c', [':i' => $id, ':c' => $shop])->queryOne();
        if (!$row) return ['success' => false, 'message' => '商品不存在'];

        $db->createCommand()->update('tbl_products', [
            'soldout' => $soldout ? 1 : 0,
            'soldout_at' => $soldout ? date('Y-m-d H:i:s') : null,
            // 人工停售/恢复 → 标记为非自动，补货时不会被自动恢复在售
            'soldout_auto' => 0,
            'updated_at' => date('Y-m-d H:i:s'),
        ], ['id' => $id])->execute();
        return ['success' => true, 'message' => '「' . $row['name'] . '」已' . ($soldout ? '停售' : '恢复在售')];
    }

    // ==================== 批量改价 ====================

    /**
     * 批量改价（仅作用在售商品）
     * 入参：{ category('全部'|分类名), mode('percent'|'amount'), value, permanent }
     *       permanent=true 直接把新价作为正式价（不留原价、不显示临时价）
     */
    public function actionBatchPrice()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $db = Yii::$app->db;
        $shop = $this->currentShopCode();
        $data = $this->body();

        $category = trim((string)($data['category'] ?? '全部'));
        $mode = ($data['mode'] ?? 'percent') === 'amount' ? 'amount' : 'percent';
        $value = round((float)($data['value'] ?? 0), 2);
        $permanent = !empty($data['permanent']);
        if ($value == 0) return ['success' => false, 'message' => '调整幅度不能为 0'];
        if ($mode === 'percent' && abs($value) > 90) return ['success' => false, 'message' => '比例幅度请控制在 ±90% 内'];

        $where = 'shop_code = :c AND soldout = 0';
        $params = [':c' => $shop];
        if ($category !== '' && $category !== '全部') {
            $where .= ' AND category = :cat';
            $params[':cat'] = $category;
        }

        $rows = $db->createCommand(
            "SELECT id, price, orig_price FROM tbl_products WHERE $where", $params)->queryAll();
        $n = 0;
        foreach ($rows as $r) {
            $old = round((float)$r['price'], 2);
            $new = $mode === 'percent'
                ? round($old * (1 + $value / 100), 2)
                : round($old + $value, 2);
            if ($new < 0) $new = 0;
            if (abs($new - $old) < 0.001) continue;
            if ($permanent) {
                $orig = null;
            } else {
                $orig = $r['orig_price'] === null ? $old : round((float)$r['orig_price'], 2);
                if (abs($new - $orig) < 0.005) $orig = null;
            }
            $db->createCommand()->update('tbl_products',
                ['price' => $new, 'orig_price' => $orig, 'updated_at' => date('Y-m-d H:i:s')],
                ['id' => $r['id']])->execute();
            $n++;
        }
        if ($n === 0) return ['success' => false, 'message' => '没有需要调整的商品'];
        return ['success' => true, 'message' => '已调整 ' . $n . ' 个商品的' . ($permanent ? '正式' : '临时') . '价', 'updated' => $n];
    }

    // ==================== 分类管理 ====================

    /**
     * 新增分类
     * 入参：{ name }
     */
    public function actionCategoryAdd()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $db = Yii::$app->db;
        $shop = $this->currentShopCode();
        $data = $this->body();
        $name = trim((string)($data['name'] ?? ''));
        if ($name === '') return ['success' => false, 'message' => '请填写分类名称'];
        if (mb_strlen($name) > 10) return ['success' => false, 'message' => '分类名称不超过 10 个字'];

        $exists = $db->createCommand(
            'SELECT COUNT(*) FROM tbl_product_categories WHERE shop_code = :c AND name = :n',
            [':c' => $shop, ':n' => $name])->queryScalar();
        $existsProd = $db->createCommand(
            "SELECT COUNT(*) FROM tbl_products WHERE shop_code = :c AND category = :n",
            [':c' => $shop, ':n' => $name])->queryScalar();
        if ($exists || $existsProd) return ['success' => false, 'message' => '分类「' . $name . '」已存在'];

        $maxSort = (int)$db->createCommand(
            'SELECT COALESCE(MAX(sort), 0) FROM tbl_product_categories WHERE shop_code = :c', [':c' => $shop])->queryScalar();
        $db->createCommand()->insert('tbl_product_categories', [
            'shop_code' => $shop, 'name' => $name, 'sort' => $maxSort + 1, 'created_at' => date('Y-m-d H:i:s'),
        ])->execute();
        return ['success' => true, 'message' => '已新增分类「' . $name . '」'];
    }

    /**
     * 重命名分类（级联更新商品）
     * 入参：{ from, to }
     */
    public function actionCategoryRename()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $db = Yii::$app->db;
        $shop = $this->currentShopCode();
        $data = $this->body();
        $from = trim((string)($data['from'] ?? ''));
        $to = trim((string)($data['to'] ?? ''));
        if ($from === '' || $to === '') return ['success' => false, 'message' => '请填写分类名称'];
        if ($from === $to) return ['success' => true, 'message' => '名称未变化'];

        $conflict = $db->createCommand(
            'SELECT COUNT(*) FROM tbl_products WHERE shop_code = :c AND category = :n',
            [':c' => $shop, ':n' => $to])->queryScalar();
        $conflictCat = $db->createCommand(
            'SELECT COUNT(*) FROM tbl_product_categories WHERE shop_code = :c AND name = :n',
            [':c' => $shop, ':n' => $to])->queryScalar();
        if ($conflict > 0 || $conflictCat > 0) return ['success' => false, 'message' => '分类「' . $to . '」已存在，不能重名'];

        $tx = $db->beginTransaction();
        try {
            $db->createCommand()->update('tbl_products', ['category' => $to],
                ['shop_code' => $shop, 'category' => $from])->execute();
            $db->createCommand()->update('tbl_product_categories', ['name' => $to],
                ['shop_code' => $shop, 'name' => $from])->execute();
            $tx->commit();
        } catch (\Exception $e) {
            if ($tx->isActive()) $tx->rollBack();
            return ['success' => false, 'message' => '重命名失败：' . $e->getMessage()];
        }
        return ['success' => true, 'message' => '已重命名为「' . $to . '」'];
    }

    /**
     * 删除分类（该分类下无商品才允许）
     * 入参：{ name }
     */
    public function actionCategoryDelete()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $db = Yii::$app->db;
        $shop = $this->currentShopCode();
        $data = $this->body();
        $name = trim((string)($data['name'] ?? ''));

        $inUse = (int)$db->createCommand(
            'SELECT COUNT(*) FROM tbl_products WHERE shop_code = :c AND category = :n',
            [':c' => $shop, ':n' => $name])->queryScalar();
        if ($inUse > 0) return ['success' => false, 'message' => '该分类下还有 ' . $inUse . ' 个商品，先移走或改分类后再删'];

        $db->createCommand()->delete('tbl_product_categories',
            ['shop_code' => $shop, 'name' => $name])->execute();
        return ['success' => true, 'message' => '已删除分类「' . $name . '」'];
    }

    // ==================== 套餐设置（图35） ====================

    /**
     * 原价合计（自动算）：必选组取 pick_count 份 × 组内最贵菜品单价之和；选做组不计。
     */
    private function comboOrigTotal(array $groups): float
    {
        $total = 0.0;
        foreach ($groups as $g) {
            if (empty($g['required'])) continue;
            $pick = max(0, (int)($g['pickCount'] ?? 0));
            if ($pick === 0) continue;
            $prices = [];
            foreach ($g['items'] ?? [] as $it) {
                $prices[] = (float)($it['price'] ?? 0);
            }
            rsort($prices);
            $total += array_sum(array_slice($prices, 0, $pick));
        }
        return round($total, 2);
    }

    /** 组内统计：N 选 M / 选做 文案所需字段 */
    private function comboGroupOut(array $g): array
    {
        return [
            'id'        => (int)$g['id'],
            'name'      => (string)$g['name'],
            'pickCount' => (int)$g['pick_count'],
            'required'  => (int)$g['required'] === 1,
            'itemCount' => count($g['items'] ?? []),
            'items'     => $g['items'] ?? [],
        ];
    }

    /**
     * 套餐列表 + 在售菜品（供选菜弹窗一次带出）
     */
    public function actionComboList()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $db = Yii::$app->db;
        $shop = $this->currentShopCode();

        $combos = $db->createCommand(
            'SELECT id, name, price, time_type, time_desc, status FROM tbl_combos
              WHERE shop_code = :c ORDER BY sort ASC, id ASC', [':c' => $shop])->queryAll();

        // 一次取全部组与菜品，内存组装
        $allGroups = $db->createCommand(
            'SELECT id, combo_id, name, pick_count, required, sort FROM tbl_combo_groups
              WHERE combo_id IN (SELECT id FROM tbl_combos WHERE shop_code = :c)
              ORDER BY sort ASC, id ASC', [':c' => $shop])->queryAll();
        $allItems = $db->createCommand(
            'SELECT i.id, i.group_id, i.product_id, i.product_name name, i.product_price price, i.extra_price extraPrice
               FROM tbl_combo_items i
              WHERE i.group_id IN (SELECT g.id FROM tbl_combo_groups g
                                    JOIN tbl_combos c ON c.id = g.combo_id WHERE c.shop_code = :c)
              ORDER BY i.sort ASC, i.id ASC', [':c' => $shop])->queryAll();
        $itemsByGroup = [];
        foreach ($allItems as $it) {
            $gid = (int)$it['group_id'];
            $it['id'] = (int)$it['id'];
            $it['productId'] = (int)$it['product_id'];
            $it['price'] = round((float)$it['price'], 2);
            $it['extraPrice'] = round((float)$it['extraPrice'], 2);
            unset($it['group_id'], $it['product_id'], $it['product_price'], $it['extra_price']);
            $itemsByGroup[$gid][] = $it;
        }
        $groupsByCombo = [];
        foreach ($allGroups as $g) {
            $g['items'] = $itemsByGroup[$g['id']] ?? [];
            $groupsByCombo[$g['combo_id']][] = $g;
        }

        $list = [];
        $active = 0;
        foreach ($combos as $c) {
            $groups = $groupsByCombo[$c['id']] ?? [];
            $itemCount = 0;
            foreach ($groups as $g) $itemCount += count($g['items']);
            if ($c['status'] === '在用') $active++;
            $list[] = [
                'id'         => (int)$c['id'],
                'name'       => (string)$c['name'],
                'price'      => round((float)$c['price'], 2),
                'timeType'   => (string)$c['time_type'],
                'timeDesc'   => (string)$c['time_desc'],
                'status'     => (string)$c['status'],
                'groupCount' => count($groups),
                'itemCount'  => $itemCount,
                'origTotal'  => $this->comboOrigTotal(array_map([$this, 'comboGroupOut'], $groups)),
            ];
        }

        // 在售菜品（选菜弹窗数据源）
        $products = [];
        foreach ($db->createCommand(
            'SELECT id, name, category, price FROM tbl_products
              WHERE shop_code = :c AND soldout = 0 ORDER BY category ASC, id ASC', [':c' => $shop])->queryAll() as $p) {
            $products[] = [
                'id' => (int)$p['id'], 'name' => (string)$p['name'],
                'category' => (string)$p['category'], 'price' => round((float)$p['price'], 2),
            ];
        }

        return ['success' => true, 'data' => [
            'list' => $list,
            'total' => count($list),
            'activeCount' => $active,
            'products' => $products,
        ]];
    }

    /**
     * 套餐详情（编辑回显）
     */
    public function actionComboDetail()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $db = Yii::$app->db;
        $shop = $this->currentShopCode();
        $id = (int)($this->body()['id'] ?? 0);

        $c = $db->createCommand(
            'SELECT id, name, price, time_type, time_desc, status FROM tbl_combos
              WHERE id = :id AND shop_code = :c', [':id' => $id, ':c' => $shop])->queryOne();
        if (!$c) return ['success' => false, 'message' => '套餐不存在'];

        $groups = [];
        foreach ($db->createCommand(
            'SELECT id, name, pick_count, required, sort FROM tbl_combo_groups
              WHERE combo_id = :id ORDER BY sort ASC, id ASC', [':id' => $id])->queryAll() as $g) {
            $items = [];
            foreach ($db->createCommand(
                'SELECT id, product_id, product_name name, product_price price, extra_price extraPrice
                   FROM tbl_combo_items WHERE group_id = :g ORDER BY sort ASC, id ASC', [':g' => $g['id']])->queryAll() as $it) {
                $items[] = [
                    'id' => (int)$it['id'], 'productId' => (int)$it['product_id'],
                    'name' => (string)$it['name'], 'price' => round((float)$it['price'], 2),
                    'extraPrice' => round((float)$it['extraPrice'], 2),
                ];
            }
            $g['items'] = $items;
            $groups[] = $this->comboGroupOut($g);
        }

        return ['success' => true, 'data' => [
            'combo' => [
                'id' => (int)$c['id'], 'name' => (string)$c['name'],
                'price' => round((float)$c['price'], 2),
                'timeType' => (string)$c['time_type'], 'timeDesc' => (string)$c['time_desc'],
                'status' => (string)$c['status'],
            ],
            'groups' => $groups,
            'origTotal' => $this->comboOrigTotal($groups),
        ]];
    }

    /**
     * 新增 / 编辑套餐（事务：删除旧组重插）
     * 入参：{ id(0=新增), name, price, timeType, timeDesc, status, operatorNo,
     *        groups: [{ name, pickCount, required, items: [{ productId, extraPrice }] }] }
     */
    public function actionComboSave()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $db = Yii::$app->db;
        $shop = $this->currentShopCode();
        $d = $this->body();

        $id = (int)($d['id'] ?? 0);
        $name = trim((string)($d['name'] ?? ''));
        $price = round((float)($d['price'] ?? 0), 2);
        $timeType = in_array($d['timeType'] ?? '全天', ['全天', '时段'], true) ? ($d['timeType'] ?? '全天') : '全天';
        $timeDesc = trim((string)($d['timeDesc'] ?? ''));
        $status = in_array($d['status'] ?? '在用', ['在用', '停用'], true) ? ($d['status'] ?? '在用') : '在用';
        $groups = is_array($d['groups'] ?? null) ? $d['groups'] : [];

        if ($name === '') return ['success' => false, 'message' => '请填写套餐名称'];
        if ($price <= 0) return ['success' => false, 'message' => '请填写正确的套餐价'];
        if ($timeType === '时段' && $timeDesc === '') return ['success' => false, 'message' => '选择时段时请填写可用时段描述'];
        if (!count($groups)) return ['success' => false, 'message' => '请至少添加一个分组'];

        // 校验组与菜品
        $productIds = [];
        foreach ($groups as $g) {
            if (trim((string)($g['name'] ?? '')) === '') return ['success' => false, 'message' => '分组名称不能为空'];
            $pick = (int)($g['pickCount'] ?? 0);
            if ($pick < 0) return ['success' => false, 'message' => '选几份不能为负数'];
            $items = is_array($g['items'] ?? null) ? $g['items'] : [];
            if (!count($items)) return ['success' => false, 'message' => '分组「' . $g['name'] . '」请至少选择一道菜品'];
            if (!empty($g['required']) && $pick > count($items)) {
                return ['success' => false, 'message' => '分组「' . $g['name'] . '」必选 ' . $pick . ' 份，但只选了 ' . count($items) . ' 道菜品'];
            }
            foreach ($items as $it) {
                $pid = (int)($it['productId'] ?? 0);
                if ($pid <= 0) return ['success' => false, 'message' => '分组「' . $g['name'] . '」存在无效菜品'];
                $productIds[] = $pid;
            }
        }
        // 校验菜品归属本店
        $productIds = array_values(array_unique($productIds));
        $ph = [];
        foreach ($productIds as $i => $pid) { $ph[":p$i"] = $pid; }
        $valid = $db->createCommand(
            'SELECT id FROM tbl_products WHERE shop_code = :c AND id IN (' . implode(',', array_keys($ph)) . ')',
            array_merge([':c' => $shop], $ph))->queryColumn();
        if (count($valid) !== count($productIds)) return ['success' => false, 'message' => '存在本店不存在的菜品，请重新选择'];

        $txn = $db->beginTransaction();
        try {
            if ($id > 0) {
                $exist = $db->createCommand('SELECT id FROM tbl_combos WHERE id = :id AND shop_code = :c',
                    [':id' => $id, ':c' => $shop])->queryScalar();
                if (!$exist) { $txn->rollBack(); return ['success' => false, 'message' => '套餐不存在']; }
                $db->createCommand()->update('tbl_combos', [
                    'name' => $name, 'price' => $price, 'time_type' => $timeType,
                    'time_desc' => $timeDesc, 'status' => $status,
                ], ['id' => $id])->execute();
            } else {
                $db->createCommand()->insert('tbl_combos', [
                    'shop_code' => $shop, 'name' => $name, 'price' => $price,
                    'time_type' => $timeType, 'time_desc' => $timeDesc, 'status' => $status,
                ])->execute();
                $id = (int)$db->getLastInsertID();
            }
            // 重建分组
            $oldGroupIds = $db->createCommand('SELECT id FROM tbl_combo_groups WHERE combo_id = :id',
                [':id' => $id])->queryColumn();
            if ($oldGroupIds) {
                $db->createCommand()->delete('tbl_combo_items', ['group_id' => $oldGroupIds])->execute();
                $db->createCommand()->delete('tbl_combo_groups', ['combo_id' => $id])->execute();
            }
            foreach ($groups as $gi => $g) {
                $db->createCommand()->insert('tbl_combo_groups', [
                    'combo_id' => $id, 'name' => trim((string)$g['name']),
                    'pick_count' => (int)($g['pickCount'] ?? 0),
                    'required' => !empty($g['required']) ? 1 : 0, 'sort' => $gi,
                ])->execute();
                $gid = (int)$db->getLastInsertID();
                foreach (array_values($g['items']) as $ii => $it) {
                    $pname = $db->createCommand('SELECT name, price FROM tbl_products WHERE id = :id',
                        [':id' => (int)$it['productId']])->queryOne();
                    $db->createCommand()->insert('tbl_combo_items', [
                        'group_id' => $gid, 'product_id' => (int)$it['productId'],
                        'product_name' => (string)$pname['name'],
                        'product_price' => round((float)$pname['price'], 2),
                        'extra_price' => round((float)($it['extraPrice'] ?? 0), 2),
                        'sort' => $ii,
                    ])->execute();
                }
            }
            $txn->commit();
        } catch (\Exception $e) {
            if ($txn->isActive) $txn->rollBack();
            return ['success' => false, 'message' => '保存失败：' . $e->getMessage()];
        }

        $this->writeOpLog($d['operatorNo'] ?? '', $id > 0 && isset($exist) ? '编辑套餐' : '新建套餐',
            $name, '套餐价 ¥' . $price . '，' . count($groups) . ' 个分组');
        return ['success' => true, 'message' => '已保存', 'data' => ['id' => $id]];
    }

    /** 在用 / 停用 */
    public function actionComboToggle()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $db = Yii::$app->db;
        $shop = $this->currentShopCode();
        $d = $this->body();
        $id = (int)($d['id'] ?? 0);
        $status = ($d['status'] ?? '') === '停用' ? '停用' : '在用';

        $row = $db->createCommand('SELECT name FROM tbl_combos WHERE id = :id AND shop_code = :c',
            [':id' => $id, ':c' => $shop])->queryOne();
        if (!$row) return ['success' => false, 'message' => '套餐不存在'];
        $db->createCommand()->update('tbl_combos', ['status' => $status], ['id' => $id])->execute();
        $this->writeOpLog($d['operatorNo'] ?? '', $status === '在用' ? '启用套餐' : '停用套餐', $row['name'], '');
        return ['success' => true, 'message' => $status === '在用' ? '已启用' : '已停用'];
    }

    /** 删除 */
    public function actionComboDelete()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $db = Yii::$app->db;
        $shop = $this->currentShopCode();
        $d = $this->body();
        $id = (int)($d['id'] ?? 0);

        $row = $db->createCommand('SELECT name FROM tbl_combos WHERE id = :id AND shop_code = :c',
            [':id' => $id, ':c' => $shop])->queryOne();
        if (!$row) return ['success' => false, 'message' => '套餐不存在'];
        $txn = $db->beginTransaction();
        try {
            $gids = $db->createCommand('SELECT id FROM tbl_combo_groups WHERE combo_id = :id', [':id' => $id])->queryColumn();
            if ($gids) $db->createCommand()->delete('tbl_combo_items', ['group_id' => $gids])->execute();
            $db->createCommand()->delete('tbl_combo_groups', ['combo_id' => $id])->execute();
            $db->createCommand()->delete('tbl_combos', ['id' => $id])->execute();
            $txn->commit();
        } catch (\Exception $e) {
            if ($txn->isActive) $txn->rollBack();
            return ['success' => false, 'message' => '删除失败：' . $e->getMessage()];
        }
        $this->writeOpLog($d['operatorNo'] ?? '', '删除套餐', $row['name'], '');
        return ['success' => true, 'message' => '已删除'];
    }

    // ==================== 优惠活动（tbl_promotions） ====================

    /** 活动类型枚举 */
    private const PROMO_TYPES = ['满减', '折扣', '第二件半价', '会员日', '储值赠送', '买赠'];

    /** 按开关 + 日期推导活动展示状态 */
    private function promoState(array $r): string
    {
        $today = date('Y-m-d');
        $end = (string)($r['date_end'] ?? '');
        $start = (string)($r['date_start'] ?? '');
        if (!(int)$r['enabled']) {
            return ($end !== '' && $end < $today) ? '已结束' : '已停用';
        }
        if ($start !== '' && $start > $today) return '待开始';
        if ($end !== '' && $end < $today) return '已结束';
        return '进行中';
    }

    /** 适用范围显示文案（全店 / 分类名 / 指定菜品数） */
    private function promoScopeDesc(string $type, string $valuesJson): string
    {
        $v = json_decode($valuesJson, true);
        $v = is_array($v) ? $v : [];
        if ($type === '分类') return $v ? implode('、', $v) : '全店通用';
        if ($type === '菜品') return $v ? ('指定菜品（' . count($v) . '）') : '全店通用';
        return '全店通用';
    }

    private function promoRow(array $r): array
    {
        $scopeType = (string)($r['scope_type'] ?? '全店');
        $scopeRaw = (string)($r['scope_values'] ?? '');
        $scopeVals = json_decode($scopeRaw, true);
        if (!is_array($scopeVals)) $scopeVals = [];
        return [
            'id'            => (int)$r['id'],
            'name'          => (string)$r['name'],
            'ptype'         => (string)$r['ptype'],
            'rule'          => json_decode((string)$r['rule_json'], true) ?: (object)[],
            'dateStart'     => (string)($r['date_start'] ?? ''),
            'dateEnd'       => (string)($r['date_end'] ?? ''),
            'timeStart'     => (string)$r['time_start'],
            'timeEnd'       => (string)$r['time_end'],
            'weekDays'      => (string)$r['week_days'],
            'scope'         => (string)$r['scope'],
            'scopeType'     => $scopeType,
            'scopeValues'   => $scopeVals,
            'scopeDesc'     => $this->promoScopeDesc($scopeType, $scopeRaw),
            'memberOnly'    => (int)$r['member_only'] === 1,
            'noMemberStack' => (int)$r['no_member_stack'] === 1,
            'enabled'       => (int)$r['enabled'] === 1,
            'usedCount'     => (int)$r['used_count'],
            'usedMonth'     => (int)$r['used_month'],
            'benefitTotal'  => round((float)$r['benefit_total'], 2),
            'benefitMonth'  => round((float)$r['benefit_month'], 2),
            'state'         => $this->promoState($r),
        ];
    }

    /** 活动列表 + 顶部统计 + 类型计数（含所有活动，前端按 tab 过滤） */
    public function actionPromoList()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $shop = $this->currentShopCode();
        $rows = Yii::$app->db->createCommand(
            'SELECT * FROM tbl_promotions WHERE shop_code = :c ORDER BY sort_order ASC, id ASC',
            [':c' => $shop])->queryAll();

        $items = [];
        $stats = ['进行中' => 0, '待开始' => 0, '已结束' => 0, '已停用' => 0];
        $typeCounts = [];
        $monthBenefit = 0.0;
        foreach ($rows as $r) {
            $items[] = $this->promoRow($r);
            $state = $this->promoState($r);
            if (isset($stats[$state])) $stats[$state]++;
            $typeCounts[(string)$r['ptype']] = ($typeCounts[(string)$r['ptype']] ?? 0) + 1;
            $monthBenefit += (float)$r['benefit_month'];
        }
        // 适用范围选择器素材：本店分类 + 在售菜品
        $categories = $this->productCategoryList($shop);
        $products = [];
        foreach (Yii::$app->db->createCommand(
            'SELECT id, name, category, price FROM tbl_products
              WHERE shop_code = :c AND soldout = 0 ORDER BY category ASC, id ASC',
            [':c' => $shop])->queryAll() as $p) {
            $products[] = [
                'id'       => (int)$p['id'],
                'name'     => (string)$p['name'],
                'category' => (string)$p['category'],
                'price'    => round((float)$p['price'], 2),
            ];
        }

        return ['success' => true, 'message' => '', 'data' => [
            'items'        => $items,
            'stats'        => $stats,
            'typeCounts'   => $typeCounts,
            'monthBenefit' => round($monthBenefit, 2),
            'categories'   => $categories,
            'products'     => $products,
        ]];
    }

    /** 新建 / 编辑活动 */
    public function actionPromoSave()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $db = Yii::$app->db;
        $shop = $this->currentShopCode();
        $d = $this->body();
        $id = (int)($d['id'] ?? 0);
        $name = trim((string)($d['name'] ?? ''));
        $ptype = trim((string)($d['ptype'] ?? ''));
        if ($name === '') return ['success' => false, 'message' => '请填写活动名称'];
        if (mb_strlen($name) > 50) return ['success' => false, 'message' => '活动名称过长'];
        if (!in_array($ptype, self::PROMO_TYPES, true)) return ['success' => false, 'message' => '活动类型不合法'];

        $rule = $d['rule'] ?? (object)[];
        if (!is_array($rule) && !is_object($rule)) return ['success' => false, 'message' => '活动规则不合法'];
        $ruleJson = json_encode($rule, JSON_UNESCAPED_UNICODE);
        if (strlen($ruleJson) > 500) return ['success' => false, 'message' => '活动规则内容过长'];

        $dateStart = trim((string)($d['dateStart'] ?? ''));
        $dateEnd = trim((string)($d['dateEnd'] ?? ''));
        foreach ([$dateStart, $dateEnd] as $dt) {
            if ($dt !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dt)) {
                return ['success' => false, 'message' => '日期格式不合法'];
            }
        }
        if ($dateStart !== '' && $dateEnd !== '' && $dateStart > $dateEnd) {
            return ['success' => false, 'message' => '开始日期不能晚于结束日期'];
        }
        $timeStart = trim((string)($d['timeStart'] ?? ''));
        $timeEnd = trim((string)($d['timeEnd'] ?? ''));
        foreach ([$timeStart, $timeEnd] as $tm) {
            if ($tm !== '' && !preg_match('/^\d{2}:\d{2}$/', $tm)) {
                return ['success' => false, 'message' => '时段格式不合法'];
            }
        }
        if ($timeStart !== '' && $timeEnd !== '' && $timeStart >= $timeEnd) {
            return ['success' => false, 'message' => '开始时间必须早于结束时间'];
        }
        $weekDays = trim((string)($d['weekDays'] ?? ''));
        if ($weekDays !== '') {
            $parts = explode(',', $weekDays);
            foreach ($parts as $p) {
                if (!ctype_digit($p) || (int)$p < 1 || (int)$p > 7) {
                    return ['success' => false, 'message' => '周期设置不合法'];
                }
            }
        }
        // 适用范围（结构化）：全店 / 分类（分类名数组）/ 菜品（菜品 id 数组）
        $scopeType = trim((string)($d['scopeType'] ?? '全店'));
        if (!in_array($scopeType, ['全店', '分类', '菜品'], true)) {
            return ['success' => false, 'message' => '适用范围类型不合法'];
        }
        $rawVals = $d['scopeValues'] ?? [];
        if (!is_array($rawVals)) $rawVals = [];
        $scopeVals = [];
        foreach ($rawVals as $v) {
            if ($scopeType === '菜品') {
                $iv = (int)$v;
                if ($iv > 0 && !in_array($iv, $scopeVals, true)) $scopeVals[] = $iv;
            } else {
                $sv = mb_substr(trim((string)$v), 0, 30);
                if ($sv !== '' && !in_array($sv, $scopeVals, true)) $scopeVals[] = $sv;
            }
        }
        if ($scopeType !== '全店' && !$scopeVals) {
            return ['success' => false, 'message' => $scopeType === '分类' ? '请选择适用分类' : '请选择适用菜品'];
        }
        if ($scopeType === '菜品') {
            $ph = [];
            $bind = [':c' => $shop];
            foreach ($scopeVals as $i => $iv) { $ph[] = ':p' . $i; $bind[':p' . $i] = $iv; }
            $cnt = (int)$db->createCommand(
                'SELECT COUNT(*) FROM tbl_products WHERE shop_code = :c AND id IN (' . implode(',', $ph) . ')',
                $bind)->queryScalar();
            if ($cnt !== count($scopeVals)) {
                return ['success' => false, 'message' => '所选菜品不属于本店或已删除'];
            }
        }
        $scopeValuesJson = $scopeType === '全店' ? '' : json_encode($scopeVals, JSON_UNESCAPED_UNICODE);
        if (strlen($scopeValuesJson) > 500) {
            return ['success' => false, 'message' => '适用范围过多，请精简'];
        }
        // scope 文本列保留（向后兼容 + 列表兜底展示）
        $scope = $scopeType === '全店'
            ? '全店通用'
            : mb_substr(implode('、', array_slice(array_map('strval', $scopeVals), 0, 4)), 0, 60);

        $memberOnly = !empty($d['memberOnly']) ? 1 : 0;
        $noStack = !empty($d['noMemberStack']) ? 1 : 0;
        $enabled = !isset($d['enabled']) || !empty($d['enabled']) ? 1 : 0;

        $now = date('Y-m-d H:i:s');
        if ($id > 0) {
            $exist = $db->createCommand('SELECT id, name FROM tbl_promotions WHERE id = :id AND shop_code = :c',
                [':id' => $id, ':c' => $shop])->queryOne();
            if (!$exist) return ['success' => false, 'message' => '活动不存在'];
            $db->createCommand()->update('tbl_promotions', [
                'name' => $name, 'ptype' => $ptype, 'rule_json' => $ruleJson,
                'date_start' => $dateStart ?: null, 'date_end' => $dateEnd ?: null,
                'time_start' => $timeStart, 'time_end' => $timeEnd, 'week_days' => $weekDays,
                'scope' => $scope, 'scope_type' => $scopeType, 'scope_values' => $scopeValuesJson,
                'member_only' => $memberOnly, 'no_member_stack' => $noStack,
                'enabled' => $enabled, 'updated_at' => $now,
            ], ['id' => $id, 'shop_code' => $shop])->execute();
            $this->writeOpLog((string)($d['operatorNo'] ?? ''), '编辑优惠活动', $name, '');
            return ['success' => true, 'message' => '已保存', 'data' => ['id' => $id]];
        }

        $maxSort = (int)$db->createCommand('SELECT COALESCE(MAX(sort_order),0) FROM tbl_promotions WHERE shop_code = :c',
            [':c' => $shop])->queryScalar();
        $db->createCommand()->insert('tbl_promotions', [
            'shop_code' => $shop, 'name' => $name, 'ptype' => $ptype, 'rule_json' => $ruleJson,
            'date_start' => $dateStart ?: null, 'date_end' => $dateEnd ?: null,
            'time_start' => $timeStart, 'time_end' => $timeEnd, 'week_days' => $weekDays,
            'scope' => $scope, 'scope_type' => $scopeType, 'scope_values' => $scopeValuesJson,
            'member_only' => $memberOnly, 'no_member_stack' => $noStack,
            'enabled' => $enabled, 'sort_order' => $maxSort + 1, 'created_at' => $now,
        ])->execute();
        $newId = (int)$db->getLastInsertID();
        $this->writeOpLog((string)($d['operatorNo'] ?? ''), '新建优惠活动', $name, '');
        return ['success' => true, 'message' => '已创建', 'data' => ['id' => $newId]];
    }

    /** 启用 / 停用 */
    public function actionPromoToggle()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $db = Yii::$app->db;
        $shop = $this->currentShopCode();
        $d = $this->body();
        $id = (int)($d['id'] ?? 0);
        $row = $db->createCommand('SELECT id, name, enabled, date_end FROM tbl_promotions WHERE id = :id AND shop_code = :c',
            [':id' => $id, ':c' => $shop])->queryOne();
        if (!$row) return ['success' => false, 'message' => '活动不存在'];
        $newStatus = (int)$row['enabled'] ? 0 : 1;
        if ($newStatus === 1 && (string)$row['date_end'] !== '' && (string)$row['date_end'] < date('Y-m-d')) {
            return ['success' => false, 'message' => '活动已过期，请用「复制重开」创建新一轮'];
        }
        $db->createCommand()->update('tbl_promotions', ['enabled' => $newStatus, 'updated_at' => date('Y-m-d H:i:s')],
            ['id' => $id, 'shop_code' => $shop])->execute();
        $this->writeOpLog((string)($d['operatorNo'] ?? ''), $newStatus ? '启用优惠活动' : '停用优惠活动', $row['name'], '');
        return ['success' => true, 'message' => $newStatus ? '已启用' : '已停用'];
    }

    /** 复制重开：复制规则为新活动，日期重置为今天起 7 天，默认停用待编辑 */
    public function actionPromoCopy()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $db = Yii::$app->db;
        $shop = $this->currentShopCode();
        $d = $this->body();
        $id = (int)($d['id'] ?? 0);
        $row = $db->createCommand('SELECT * FROM tbl_promotions WHERE id = :id AND shop_code = :c',
            [':id' => $id, ':c' => $shop])->queryOne();
        if (!$row) return ['success' => false, 'message' => '活动不存在'];

        $start = date('Y-m-d');
        $end = date('Y-m-d', strtotime('+7 days'));
        $db->createCommand()->insert('tbl_promotions', [
            'shop_code' => $shop,
            'name' => (string)$row['name'],
            'ptype' => (string)$row['ptype'],
            'rule_json' => (string)$row['rule_json'],
            'date_start' => $start, 'date_end' => $end,
            'time_start' => (string)$row['time_start'], 'time_end' => (string)$row['time_end'],
            'week_days' => (string)$row['week_days'],
            'scope' => (string)$row['scope'],
            'scope_type' => (string)($row['scope_type'] ?? '全店'),
            'scope_values' => (string)($row['scope_values'] ?? ''),
            'member_only' => (int)$row['member_only'],
            'no_member_stack' => (int)$row['no_member_stack'],
            'enabled' => 0,
            'sort_order' => (int)$row['sort_order'],
            'created_at' => date('Y-m-d H:i:s'),
        ])->execute();
        $newId = (int)$db->getLastInsertID();
        $this->writeOpLog((string)($d['operatorNo'] ?? ''), '复制重开优惠活动', $row['name'], "新活动 #{$newId}");
        return ['success' => true, 'message' => '已复制，请编辑后启用', 'data' => ['id' => $newId]];
    }

    /**
     * 收银端活动匹配（结账页调用）
     * 入参：items[{productId,name,category,price,qty}] / memberId / at(可选，默认当前时刻)
     * 出参：matched（按让利额降序）/ best（最优惠一条）/ skipped（命中失败原因）/ subtotal
     *
     * 规则要点：
     *   1. 只对「适用菜品」的金额计算让利（全店活动 = 整单）
     *   2. 多条命中时前端默认取让利最大的一条（best），收银员可手动切换
     *   3. 买赠 / 储值赠送 不减免本单金额，只作为提示返回
     */
    public function actionPosPromoMatch()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $d = $this->body();
        try {
            $shopCode = $this->h5OptionalShopCode() ?? $this->currentShopCode();
        } catch (\Throwable $e) {
            return ['success' => false, 'code' => 403, 'errorCode' => 'E_H5_SESSION_INVALID',
                'message' => '扫码会话已失效，请重新扫描桌台二维码'];
        }
        return ['success' => true, 'message' => '', 'data' => $this->promoMatchCore($shopCode, $d)];
    }

    private function promoMatchCore($shop, array $d): array
    {
        $items = [];
        foreach ((array)($d['items'] ?? []) as $it) {
            $qty = (float)($it['qty'] ?? 0);
            $price = round((float)($it['price'] ?? 0), 2);
            if ($qty <= 0 || $price <= 0) continue;
            $items[] = [
                'productId' => (int)($it['productId'] ?? 0),
                'name'      => mb_substr(trim((string)($it['name'] ?? '')), 0, 50),
                'category'  => mb_substr(trim((string)($it['category'] ?? '')), 0, 30),
                'price'     => $price,
                'qty'       => $qty,
            ];
        }
        $subtotal = round(array_sum(array_map(function ($i) { return $i['price'] * $i['qty']; }, $items)), 2);
        $memberId = (int)($d['memberId'] ?? 0);

        $at = trim((string)($d['at'] ?? ''));
        $ts = $at !== '' ? strtotime($at) : false;
        if ($ts === false) $ts = time();
        $today = date('Y-m-d', $ts);
        $hhmm = date('H:i', $ts);
        $weekday = (int)date('N', $ts);

        $rows = Yii::$app->db->createCommand(
            'SELECT * FROM tbl_promotions WHERE shop_code = :c AND enabled = 1 ORDER BY sort_order ASC, id ASC',
            [':c' => $shop])->queryAll();

        $matched = [];
        $skipped = [];
        $gifts = [];
        $hints = [];
        foreach ($rows as $r) {
            $pid = (int)$r['id'];
            $name = (string)$r['name'];
            $ptype = (string)$r['ptype'];
            $skip = function ($reason) use (&$skipped, $pid, $name) {
                $skipped[] = ['id' => $pid, 'name' => $name, 'reason' => $reason];
            };

            // 1) 日期 / 时段 / 周几 / 仅会员
            $gateReason = '';
            if (!$this->promoGatePass($r, $today, $hhmm, $weekday, $memberId, $gateReason)) {
                $skip($gateReason);
                continue;
            }

            $rule = json_decode((string)$r['rule_json'], true);
            $rule = is_array($rule) ? $rule : [];

            // 2) 储值赠送：不减免本单金额，只作为「引导顾客储值」的提示
            if ($ptype === '储值赠送') {
                $ruleText = $this->promoRuleText('储值赠送', $rule);
                if ($ruleText === '') { $skip('规则未配置完整'); continue; }
                $hints[] = [
                    'id' => $pid, 'name' => $name, 'ptype' => $ptype,
                    'ruleText' => $ruleText, 'scopeDesc' => '',
                    'tip' => '本单不减免，可引导顾客储值',
                ];
                continue;
            }

            // 3) 适用范围 → 适用菜品（菜品勾了「不参与优惠活动」的先剔除）
            $scopeType = (string)($r['scope_type'] ?? '全店');
            $vals = json_decode((string)($r['scope_values'] ?? ''), true);
            $vals = is_array($vals) ? $vals : [];
            $valIds = $scopeType === '菜品' ? array_map('intval', $vals) : [];
            $part = array_values(array_filter($items, function ($it) use ($scopeType, $vals, $valIds) {
                if (array_key_exists('promoDiscount', $it) && $it['promoDiscount'] === false) return false;
                if ($scopeType === '分类') return in_array($it['category'], $vals, true);
                if ($scopeType === '菜品') return in_array($it['productId'], $valIds, true);
                return true;
            }));
            if (!$part) { $skip('本单无适用菜品'); continue; }
            $partAmt = round(array_sum(array_map(function ($i) { return $i['price'] * $i['qty']; }, $part)), 2);
            $scopeDesc = $this->promoScopeDesc($scopeType, (string)($r['scope_values'] ?? ''));

            // 4) 买赠：不减免本单金额，算出应赠份数供点餐页自动加赠品行
            if ($ptype === '买赠') {
                $buy = (float)($rule['buyQty'] ?? 0);
                $give = (float)($rule['giftQty'] ?? 0);
                $ruleText = $this->promoRuleText('买赠', $rule);
                if ($buy <= 0 || $give <= 0) { $skip('规则未配置完整'); continue; }
                // 同款累计件数才算「买 N」
                $grp = [];
                foreach ($part as $it) {
                    $k = $it['productId'] > 0 ? ('p' . $it['productId']) : ('n' . $it['name']);
                    if (!isset($grp[$k])) $grp[$k] = ['productId' => $it['productId'], 'name' => $it['name'], 'qty' => 0.0];
                    $grp[$k]['qty'] += $it['qty'];
                }
                $earned = 0;
                $maxQty = 0;
                foreach ($grp as $gv) {
                    $maxQty = max($maxQty, (int)$gv['qty']);
                    $n = (int)floor($gv['qty'] / $buy) * (int)$give;
                    if ($n <= 0) continue;
                    $earned += $n;
                    $gifts[] = [
                        'promoId'     => $pid,
                        'promoName'   => $name,
                        'ruleText'    => $ruleText,
                        'productId'   => (int)$gv['productId'],
                        'productName' => $gv['name'],
                        'paidQty'     => (int)$gv['qty'],
                        'giftQty'     => $n,
                        'scopeDesc'   => $scopeDesc,
                    ];
                }
                if ($earned > 0) {
                    $hints[] = [
                        'id' => $pid, 'name' => $name, 'ptype' => $ptype,
                        'ruleText' => $ruleText, 'scopeDesc' => $scopeDesc,
                        'tip' => '点餐页已自动加入赠品 ' . $earned . ' 份',
                    ];
                } else {
                    $skip($ruleText . '：件数不足（本单同款最多 ' . $maxQty . ' 件）');
                }
                continue;
            }

            // 5) 按类型算让利
            $off = 0.0;
            $cond = '';
            if ($ptype === '满减') {
                $th = round((float)($rule['threshold'] ?? 0), 2);
                $oa = round((float)($rule['offAmount'] ?? 0), 2);
                if ($th <= 0 || $oa <= 0) { $skip('规则未配置完整'); continue; }
                if ($partAmt < $th) {
                    $skip('未达门槛（适用 ¥' . number_format($partAmt, 2) . ' / 需满 ¥' . number_format($th, 2) . '）');
                    continue;
                }
                $off = min($oa, $partAmt);
                $cond = '满 ' . rtrim(rtrim(number_format($th, 2, '.', ''), '0'), '.') . ' 减 ' . rtrim(rtrim(number_format($oa, 2, '.', ''), '0'), '.');
            } elseif ($ptype === '折扣' || $ptype === '会员日') {
                $rate = round((float)($rule['discountRate'] ?? 0), 2);
                if ($rate <= 0 || $rate >= 10) { $skip('折扣规则异常'); continue; }
                $off = $partAmt * (10 - $rate) / 10;
                $cond = rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.') . ' 折';
            } elseif ($ptype === '第二件半价') {
                $rate = round((float)($rule['rate'] ?? 50), 2);
                if ($rate <= 0 || $rate > 100) { $skip('优惠比例异常'); continue; }
                $g = [];
                foreach ($part as $it) {
                    $k = $it['productId'] > 0 ? ('p' . $it['productId']) : ('n' . $it['name']);
                    if (!isset($g[$k])) $g[$k] = ['qty' => 0.0, 'price' => $it['price']];
                    $g[$k]['qty'] += $it['qty'];
                }
                $pairs = 0;
                foreach ($g as $gv) {
                    $n = (int)floor($gv['qty'] / 2);
                    $pairs += $n;
                    $off += $n * $gv['price'] * $rate / 100;
                }
                if ($pairs <= 0) { $skip('件数不足（同款满 2 件才有优惠）'); continue; }
                $cond = '第 2 件 ' . rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.') . '% · 共 ' . $pairs . ' 件';
            } else {
                $skip('该类型暂不参与结账计算');
                continue;
            }

            $off = round(min($off, $partAmt), 2);
            if ($off <= 0.005) { $skip('本单让利为 0'); continue; }

            $matched[] = [
                'id'        => $pid,
                'name'      => $name,
                'ptype'     => $ptype,
                'amount'    => $off,
                'condition' => $cond,
                'scopeDesc' => $scopeDesc,
                'partAmount'=> $partAmt,
                'noStack'   => (int)$r['no_member_stack'] === 1,
            ];
        }

        // 赠品按「买赠」让利优先级收敛：同菜品只保留应赠最多的一条活动
        $giftByProduct = [];
        foreach ($gifts as $g) {
            $k = $g['productId'] > 0 ? ('p' . $g['productId']) : ('n' . $g['productName']);
            if (!isset($giftByProduct[$k]) || $g['giftQty'] > $giftByProduct[$k]['giftQty']) {
                $giftByProduct[$k] = $g;
            }
        }
        $gifts = array_values($giftByProduct);
        usort($gifts, function ($a, $b) { return $a['promoId'] - $b['promoId'] ?: $a['productId'] - $b['productId']; });

        usort($matched, function ($a, $b) {
            if (abs($b['amount'] - $a['amount']) > 0.0001) return $b['amount'] > $a['amount'] ? 1 : -1;
            return $a['id'] - $b['id'];
        });

        return [
            'subtotal' => $subtotal,
            'matched'  => $matched,
            'best'     => $matched ? $matched[0] : null,
            'skipped'  => $skipped,
            'gifts'    => $gifts,
            'hints'    => $hints,
            'seq'      => (int)($d['seq'] ?? 0),
            'checkedAt'=> date('Y-m-d H:i', $ts),
        ];
    }
}
