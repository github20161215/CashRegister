<?php

namespace app\controllers;

/**
 * 打印细化：菜品级档口例外 + 半自定义小票模板
 *
 * 路由（均由 TblgoodsController 挂载，L1 设备级鉴权，与 stall-save 一致）：
 *   item-map       GET   单品例外矩阵载荷（产品 × 档口，含「分类默认」与「当前生效」）
 *   item-map-save  POST  保存单品例外（服务端按「分类默认」做差量，只存 add/exclude）
 *   tpl-list       GET   模板页载荷（档口列表 + 各模板 + 内置默认版式）
 *   tpl-save       POST  保存模板（全局 stall_id=0 / 档口专属 stall_id>0）
 *   tpl-preview    POST  用样例数据渲染票面文本（只读，不打印）
 *
 * 设计口径：
 *   · 档口分配以「分类 → 档口」为默认，单品只保存差异（add=额外加打 / exclude=本档口不打），
 *     因此分类调整后单品例外仍然保留，不会互相覆盖。
 *   · 模板为「半自定义」：区块顺序 + 开关 + 对齐 + 大字 + 票头/票尾文字，不支持任意占位符脚本，
 *     避免把打印链路变成模板引擎（ESC/POS 行宽固定 48 半角列）。
 *   · 模板优先级：档口专属 > 全局默认 > 内置版式（无模板记录时走原固定版式，行为完全不变）。
 */
trait TblgoodsTicketTrait
{
	/** 票据类型白名单（key = 存储值，name = 界面文案） */
	private function ticketTypeList()
	{
		return [
			['k' => 'kitchen', 'name' => '制作单'],
			['k' => 'guest',   'name' => '客单'],
		];
	}


	/** 单品例外映射：product_id => [stall_id => add|exclude] */
	private function itemStallMap($db, $shopCode)
	{
		$out = [];
		foreach ($db->createCommand(
			'SELECT product_id, stall_id, action FROM stall_item_map WHERE shop_code = :c',
			[':c' => (string)$shopCode])->queryAll() as $r) {
			$out[(int)$r['product_id']][(int)$r['stall_id']]
				= (string)$r['action'] === 'exclude' ? 'exclude' : 'add';
		}
		return $out;
	}


	/**
	 * 分类默认档口集合 + 单品例外 → 该菜品的最终档口集合。
	 * 规则：先按 exclude 剔除，再按 add 追加；同一档口只出现一次。
	 */
	private function applyItemStallRules($sidList, $rules)
	{
		$sidList = is_array($sidList) ? $sidList : [];
		$rules = is_array($rules) ? $rules : [];
		if (!$rules) {
			return array_values(array_unique(array_map('intval', $sidList)));
		}
		$out = [];
		foreach ($sidList as $sid) {
			$sid = (int)$sid;
			if (isset($rules[$sid]) && $rules[$sid] === 'exclude') continue;
			if (!in_array($sid, $out, true)) $out[] = $sid;
		}
		foreach ($rules as $sid => $act) {
			$sid = (int)$sid;
			if ($act === 'add' && !in_array($sid, $out, true)) $out[] = $sid;
		}
		return $out;
	}


	/** 单品例外矩阵载荷 */
	private function itemMapPayload($db, $shopCode)
	{
		list(, $byCat) = $this->stallMapLoad($db, $shopCode);
		$cats = $this->stallCategories($db, $shopCode);
		$catIdByName = [];
		foreach ($cats as $c) $catIdByName[(string)$c['name']] = (int)$c['id'];

		$stalls = [];
		foreach ($db->createCommand(
			'SELECT id, name, status FROM tbl_stalls WHERE shop_code = :c ORDER BY id ASC',
			[':c' => (string)$shopCode])->queryAll() as $s) {
			$stalls[] = ['id' => (int)$s['id'], 'name' => (string)$s['name'], 'status' => (string)$s['status']];
		}

		$itemMap = $this->itemStallMap($db, $shopCode);
		$list = [];
		$excCount = 0;
		foreach ($db->createCommand(
			'SELECT id, name, category FROM tbl_products WHERE shop_code = :c ORDER BY category ASC, id ASC',
			[':c' => (string)$shopCode])->queryAll() as $p) {
			$pid = (int)$p['id'];
			$cat = (string)$p['category'];
			$cid = isset($catIdByName[$cat]) ? $catIdByName[$cat] : 0;
			$def = ($cid && isset($byCat[$cid])) ? array_map('intval', $byCat[$cid]) : [];
			$rules = isset($itemMap[$pid]) ? $itemMap[$pid] : [];
			if ($rules) $excCount++;
			$list[] = [
				'id' => $pid,
				'name' => (string)$p['name'],
				'category' => $cat,
				'categoryId' => $cid,
				'defaultStallIds' => array_values(array_unique($def)),
				'stallIds' => $this->applyItemStallRules($def, $rules),
				'overrides' => $rules,
			];
		}

		return [
			'categories' => $cats,
			'stalls' => $stalls,
			'products' => $list,
			'summary' => ['products' => count($list), 'overrides' => $excCount],
		];
	}


	/** 单品例外矩阵 路由：index.php?r=tblgoods/item-map */
	public function actionItemMap()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		return $this->bossOk($this->itemMapPayload($db, $this->currentShopCode()));
	}


	/**
	 * 保存单品例外 路由：index.php?r=tblgoods/item-map-save
	 * 入参 rows: {productId: [stallId, ...]} —— 该菜品「最终应该打到哪些档口」。
	 * 服务端与分类默认做差量：多出的记 add，少掉的记 exclude，与默认一致的删记录。
	 */
	public function actionItemMapSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$rows = isset($data['rows']) && is_array($data['rows']) ? $data['rows'] : [];

		// 合法性：只接受本店菜品与本店档口
		list(, $byCat) = $this->stallMapLoad($db, $shopCode);
		$catIdByName = [];
		foreach ($this->stallCategories($db, $shopCode) as $c) $catIdByName[(string)$c['name']] = (int)$c['id'];
		$prodCat = [];
		foreach ($db->createCommand(
			'SELECT id, category FROM tbl_products WHERE shop_code = :c',
			[':c' => (string)$shopCode])->queryAll() as $p) {
			$prodCat[(int)$p['id']] = (string)$p['category'];
		}
		$validStalls = [];
		foreach ($db->createCommand(
			'SELECT id FROM tbl_stalls WHERE shop_code = :c', [':c' => (string)$shopCode])->queryColumn() as $sid) {
			$validStalls[(int)$sid] = true;
		}

		$tx = $db->beginTransaction();
		try {
			$db->createCommand()->delete('stall_item_map', ['shop_code' => $shopCode])->execute();
			$added = 0;
			$excluded = 0;
			foreach ($rows as $pid => $stallIds) {
				$pid = (int)$pid;
				if (!isset($prodCat[$pid])) continue;                       // 非本店菜品
				$cid = isset($catIdByName[$prodCat[$pid]]) ? $catIdByName[$prodCat[$pid]] : 0;
				$def = ($cid && isset($byCat[$cid])) ? array_map('intval', $byCat[$cid]) : [];
				$want = [];
				foreach ((array)$stallIds as $sid) {
					$sid = (int)$sid;
					if (isset($validStalls[$sid]) && !in_array($sid, $want, true)) $want[] = $sid;
				}
				foreach ($want as $sid) {
					if (!in_array($sid, $def, true)) {
						$db->createCommand()->insert('stall_item_map', [
							'shop_code' => $shopCode, 'product_id' => $pid, 'stall_id' => $sid, 'action' => 'add',
						])->execute();
						$added++;
					}
				}
				foreach ($def as $sid) {
					if (!in_array($sid, $want, true)) {
						$db->createCommand()->insert('stall_item_map', [
							'shop_code' => $shopCode, 'product_id' => $pid, 'stall_id' => $sid, 'action' => 'exclude',
						])->execute();
						$excluded++;
					}
				}
			}
			$tx->commit();
		} catch (\Exception $e) {
			if ($tx && $tx->isActive) $tx->rollBack();
			return $this->bossFail('保存失败：' . $e->getMessage());
		}

		$this->writeOpLog($data['operatorNo'] ?? '', '档口单品例外', '',
			'额外加打 ' . $added . ' 条 · 本档口不打 ' . $excluded . ' 条', '', $data['device'] ?? '', $data['operatorName'] ?? '');
		return $this->bossOk($this->itemMapPayload($db, $shopCode));
	}


	// ============================================================
	// 半自定义票面
	// ============================================================

	/** 各票据类型允许的区块（顺序即前端可选范围） */
	private function ticketSectionKeys($type)
	{
		if ((string)$type === 'guest') {
			return ['title', 'orderNo', 'table', 'time', 'stall', 'items', 'total', 'footer'];
		}
		return ['title', 'header', 'orderNo', 'table', 'time', 'items', 'total', 'remark', 'footer'];
	}


	/** 内置默认版式（与升级前的固定票面逐行一致） */
	private function defaultTicketLayout($type)
	{
		$type = (string)$type === 'guest' ? 'guest' : 'kitchen';
		$sec = [];
		foreach ($this->ticketSectionKeys($type) as $k) {
			$sec[] = [
				'k' => $k,
				'on' => 1,
				'align' => ($k === 'title' || $k === 'header' || $k === 'footer' || $k === 'stall') ? 'c' : 'l',
				'big' => $k === 'title' ? 1 : 0,
				'text' => '',
			];
		}
		return ['type' => $type, 'sections' => $sec];
	}


	/** 模板版式归一化：白名单 + 去重 + 缺失区块补为「关闭」，保证结构完整可控 */
	private function tplNormalizeLayout($raw, $type)
	{
		$type = (string)$type === 'guest' ? 'guest' : 'kitchen';
		$def = $this->defaultTicketLayout($type);
		$allowed = $this->ticketSectionKeys($type);

		$in = null;
		if (is_array($raw)) {
			if (isset($raw['sections']) && is_array($raw['sections'])) $in = $raw['sections'];
			elseif (isset($raw[0]) && is_array($raw[0])) $in = $raw;
		}
		if ($in === null) return $def;

		$out = [];
		$seen = [];
		foreach ($in as $s) {
			if (!is_array($s)) continue;
			$k = (string)($s['k'] ?? '');
			if (!in_array($k, $allowed, true) || isset($seen[$k])) continue;
			$seen[$k] = true;
			$align = (string)($s['align'] ?? 'l');
			$out[] = [
				'k' => $k,
				'on' => empty($s['on']) ? 0 : 1,
				'align' => in_array($align, ['l', 'c', 'r'], true) ? $align : 'l',
				'big' => empty($s['big']) ? 0 : 1,
				'text' => mb_substr(trim((string)($s['text'] ?? '')), 0, 200),
			];
		}
		if (!$out) return $def;
		foreach ($def['sections'] as $d) {
			if (!isset($seen[$d['k']])) {
				$d['on'] = 0;
				$out[] = $d;
			}
		}
		return ['type' => $type, 'sections' => $out];
	}


	/**
	 * 取生效模板：档口专属优先，其次全局默认；都没有返回 null（走内置固定版式）。
	 * 结果按请求缓存，避免一单多菜重复查库。
	 */
	private function ticketLayout($db, $shopCode, $stallId, $type)
	{
		$type = (string)$type === 'guest' ? 'guest' : 'kitchen';
		$stallId = (int)$stallId;
		$key = (string)$shopCode . '|' . $stallId . '|' . $type;
		if (array_key_exists($key, self::$tplLayoutCache)) return self::$tplLayoutCache[$key];

		$layout = null;
		foreach (($stallId > 0 ? [$stallId, 0] : [0]) as $sid) {
			$raw = $db->createCommand(
				'SELECT layout FROM tbl_ticket_templates
				  WHERE shop_code = :c AND stall_id = :s AND ticket_type = :t AND enabled = 1
				  LIMIT 1',
				[':c' => (string)$shopCode, ':s' => $sid, ':t' => $type])->queryScalar();
			if ($raw !== false && trim((string)$raw) !== '') {
				$layout = $this->tplNormalizeLayout(json_decode((string)$raw, true), $type);
				break;
			}
		}
		self::$tplLayoutCache[$key] = $layout;
		return $layout;
	}

	/** 模板缓存（按请求生命周期，键 = 店铺|档口|类型） */
	private static $tplLayoutCache = [];


	/**
	 * 票面渲染：把版式 + 上下文渲染成 ESC/POS 行数组（['t'=>文本,'a'=>对齐,'big'=>是否大字]）。
	 * 行宽固定 RECEIPT_COLS（48 半角列），超宽自动折行。
	 */
	private function renderTicketBody($layout, $ctx)
	{
		$COL = self::RECEIPT_COLS;
		$hr = str_repeat('-', $COL);
		$type = (string)($ctx['type'] ?? 'kitchen') === 'guest' ? 'guest' : 'kitchen';
		$sections = (is_array($layout) && isset($layout['sections']) && is_array($layout['sections']))
			? $layout['sections'] : $this->defaultTicketLayout($type)['sections'];

		$items = isset($ctx['items']) && is_array($ctx['items']) ? $ctx['items'] : [];
		$totalQty = 0;
		foreach ($items as $it) $totalQty += (int)($it['qty'] ?? 0);

		$body = [];
		foreach ($sections as $sec) {
			if (empty($sec['on'])) continue;
			$k = (string)($sec['k'] ?? '');
			$align = in_array(($sec['align'] ?? 'l'), ['l', 'c', 'r'], true) ? (string)$sec['align'] : 'l';
			$big = !empty($sec['big']);
			$text = trim((string)($sec['text'] ?? ''));

			switch ($k) {
				case 'title':
					$t = $type === 'guest' ? '客单' : '【' . (string)($ctx['stallName'] ?? '') . '】';
					$body[] = ['t' => $t, 'a' => 'c', 'big' => $big];
					break;

				case 'header':
					if ($text === '') $text = trim((string)($ctx['headerDefault'] ?? ''));
					foreach ($text !== '' ? $this->wrapByWidth($text, $COL) : [] as $line) {
						$body[] = ['t' => $line, 'a' => $align, 'big' => $big];
					}
					break;

				case 'orderNo':
					$body[] = ['t' => '单号 ' . (string)($ctx['orderNo'] ?? ''), 'a' => $align, 'big' => $big];
					break;

				case 'table':
					$body[] = ['t' => '桌台 ' . (string)($ctx['tableNo'] ?? ''), 'a' => $align, 'big' => $big];
					break;

				case 'time':
					$body[] = ['t' => '时间 ' . (string)($ctx['time'] ?? date('H:i:s')), 'a' => $align, 'big' => $big];
					break;

				case 'stall':
					$body[] = ['t' => '出品 ' . (string)($ctx['stallName'] ?? ''), 'a' => $align, 'big' => $big];
					break;

				case 'items':
					$body[] = ['t' => $hr, 'a' => 'l', 'big' => false];
					foreach ($items as $it) {
						$line = (int)($it['qty'] ?? 0) . ' x ' . (string)($it['product_name'] ?? '');
						if (!empty($it['spec'])) $line .= '（' . (string)$it['spec'] . '）';
						foreach ($this->wrapByWidth($line, $COL) as $t2) {
							$body[] = ['t' => $t2, 'a' => $align, 'big' => $big];
						}
					}
					$body[] = ['t' => $hr, 'a' => 'l', 'big' => false];
					break;

				case 'total':
					$body[] = ['t' => '共 ' . $totalQty . ' 件', 'a' => $align, 'big' => $big];
					break;

				case 'remark':
					$remark = trim((string)($ctx['remark'] ?? ''));
					if ($remark !== '') {
						foreach ($this->wrapByWidth('备注：' . $remark, $COL) as $t3) {
							$body[] = ['t' => $t3, 'a' => $align, 'big' => $big];
						}
					}
					break;

				case 'footer':
					if ($text === '') $text = trim((string)($ctx['footerDefault'] ?? ''));
					foreach ($text !== '' ? $this->wrapByWidth($text, $COL) : [] as $line) {
						$body[] = ['t' => $line, 'a' => $align, 'big' => $big];
					}
					break;
			}
		}
		return $body;
	}


	/** 模板页载荷：档口列表 + 已存模板 + 内置默认版式 */
	private function tplListPayload($db, $shopCode)
	{
		$stalls = [];
		foreach ($db->createCommand(
			'SELECT id, name, status, printer_id FROM tbl_stalls WHERE shop_code = :c ORDER BY id ASC',
			[':c' => (string)$shopCode])->queryAll() as $s) {
			$stalls[] = [
				'id' => (int)$s['id'], 'name' => (string)$s['name'],
				'status' => (string)$s['status'], 'printerId' => (int)$s['printer_id'],
			];
		}

		$templates = [];
		foreach ($db->createCommand(
			'SELECT stall_id, ticket_type, name, layout FROM tbl_ticket_templates
			  WHERE shop_code = :c ORDER BY stall_id ASC, ticket_type ASC',
			[':c' => (string)$shopCode])->queryAll() as $r) {
			$type = (string)$r['ticket_type'] === 'guest' ? 'guest' : 'kitchen';
			$templates[] = [
				'stallId' => (int)$r['stall_id'],
				'type' => $type,
				'name' => (string)$r['name'],
				'layout' => $this->tplNormalizeLayout(json_decode((string)$r['layout'], true), $type),
			];
		}

		return [
			'stalls' => $stalls,
			'types' => $this->ticketTypeList(),
			'templates' => $templates,
			'defaults' => [
				'kitchen' => $this->defaultTicketLayout('kitchen'),
				'guest' => $this->defaultTicketLayout('guest'),
			],
			'cols' => self::RECEIPT_COLS,
		];
	}


	/** 模板页 路由：index.php?r=tblgoods/tpl-list */
	public function actionTplList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		return $this->bossOk($this->tplListPayload($db, $this->currentShopCode()));
	}


	/** 保存模板 路由：index.php?r=tblgoods/tpl-save */
	public function actionTplSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$stallId = (int)($data['stallId'] ?? 0);
		$type = (string)($data['type'] ?? 'kitchen') === 'guest' ? 'guest' : 'kitchen';

		if ($stallId > 0) {
			$ok = $db->createCommand(
				'SELECT id FROM tbl_stalls WHERE id = :i AND shop_code = :c',
				[':i' => $stallId, ':c' => $shopCode])->queryScalar();
			if (!$ok) return $this->bossFail('档口不存在');
		}

		$layout = $this->tplNormalizeLayout($data['layout'] ?? null, $type);
		$name = mb_substr(trim((string)($data['name'] ?? '')), 0, 50);
		if ($name === '') $name = $stallId > 0 ? '档口专属模板' : '全局默认模板';
		$json = json_encode($layout, JSON_UNESCAPED_UNICODE);

		$db->createCommand(
			'INSERT INTO tbl_ticket_templates (shop_code, stall_id, ticket_type, name, layout, enabled)
			 VALUES (:c, :s, :t, :n, :l, 1)
			 ON DUPLICATE KEY UPDATE name = VALUES(name), layout = VALUES(layout), enabled = 1',
			[':c' => $shopCode, ':s' => $stallId, ':t' => $type, ':n' => $name, ':l' => $json])->execute();

		$scopeName = $stallId > 0
			? (string)$db->createCommand('SELECT name FROM tbl_stalls WHERE id = :i', [':i' => $stallId])->queryScalar()
			: '全局默认';
		$this->writeOpLog($data['operatorNo'] ?? '', '小票模板',
			$scopeName . ' / ' . ($type === 'guest' ? '客单' : '制作单'),
			'版式 ' . count($layout['sections']) . ' 个区块', '', $data['device'] ?? '', $data['operatorName'] ?? '');

		return $this->bossOk($this->tplListPayload($db, $shopCode));
	}


	/**
	 * 预览 路由：index.php?r=tblgoods/tpl-preview
	 * 入参 {type, stallId?, layout?}：layout 缺省时用该作用域已存模板（再退内置版式）。
	 * 只返回渲染后的行，不落库、不打印。
	 */
	public function actionTplPreview()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$shopCode = $this->currentShopCode();
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$type = (string)($data['type'] ?? 'kitchen') === 'guest' ? 'guest' : 'kitchen';
		$stallId = (int)($data['stallId'] ?? 0);

		$layout = null;
		if (isset($data['layout'])) {
			$layout = $this->tplNormalizeLayout($data['layout'], $type);
		} else {
			$layout = $this->ticketLayout($db, $shopCode, $stallId, $type);
			if ($layout === null) $layout = $this->defaultTicketLayout($type);
		}

		$stallName = '热菜档';
		if ($stallId > 0) {
			$n = $db->createCommand(
				'SELECT name FROM tbl_stalls WHERE id = :i AND shop_code = :c',
				[':i' => $stallId, ':c' => $shopCode])->queryScalar();
			if ($n !== false && (string)$n !== '') $stallName = (string)$n;
		}

		$items = [];
		foreach ($db->createCommand(
			'SELECT name FROM tbl_products WHERE shop_code = :c ORDER BY id ASC LIMIT 3',
			[':c' => $shopCode])->queryColumn() as $nm) {
			$items[] = ['product_name' => (string)$nm, 'qty' => 1, 'spec' => ''];
		}
		if (!$items) $items = [['product_name' => '宫保鸡丁', 'qty' => 1, 'spec' => '微辣']];

		$rows = $this->renderTicketBody($layout, [
			'type' => $type,
			'stallName' => $stallName,
			'orderNo' => '20261017001',
			'tableNo' => 'A08',
			'time' => date('H:i:s'),
			'items' => $items,
			'remark' => $type === 'guest' ? '' : '少辣，先上凉菜',
			'headerDefault' => '',
			'footerDefault' => $type === 'guest' ? '请核对菜品，如有出入请联系服务员' : '立收富 · 厨房单',
		]);

		return $this->bossOk([
			'rows' => $rows,
			'cols' => self::RECEIPT_COLS,
			'layout' => $layout,
			// 原样回传请求序号：前端用它丢弃「早发出、晚到达」的旧预览，避免串台
			'echo' => $data['echo'] ?? null,
		]);
	}
}
