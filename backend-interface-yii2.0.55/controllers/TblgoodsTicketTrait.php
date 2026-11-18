<?php

namespace app\controllers;

use app\print\TicketTemplateRegistry;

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
	/** 票据类型白名单（2026-11-17：九页签统一由注册表维护；标签按界面语言本地化） */
	private function ticketTypeList()
	{
		return \app\print\TicketTemplateRegistry::typeList($this->requestLocale());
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


	/** 内置默认版式：kitchen 保持旧 sections；其它类型使用 v2 字段矩阵 */
	private function defaultTicketLayout($type)
	{
		$type = $this->tplTypeKey((string)$type);
		if ($type !== 'kitchen') {
			return \app\print\TicketTemplateRegistry::defaultLayout($type);
		}
		$sec = [];
		foreach ($this->ticketSectionKeys('kitchen') as $k) {
			$sec[] = [
				'k' => $k,
				'on' => 1,
				'align' => ($k === 'title' || $k === 'header' || $k === 'footer' || $k === 'stall') ? 'c' : 'l',
				'big' => $k === 'title' ? 1 : 0,
				'text' => '',
			];
		}
		return ['type' => 'kitchen', 'sections' => $sec];
	}


	/** 模板版式归一化：kitchen 走旧 sections；其它类型走 v2 字段注册表 */
	private function tplNormalizeLayout($raw, $type)
	{
		$type = $this->tplTypeKey((string)$type);
		if ($type !== 'kitchen') {
			return \app\print\TicketTemplateRegistry::normalize($type, $raw);
		}
		$def = $this->defaultTicketLayout('kitchen');
		$allowed = $this->ticketSectionKeys('kitchen');

		// P1 fail-closed：空对象 / 缺 sections / type 不匹配一律拒绝，禁止静默用默认版式
		if ($raw !== null) {
			\app\print\TicketTemplateRegistry::assertSupportedLayout('kitchen', $raw);
		}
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
		$type = $this->tplTypeKey((string)$type);
		if ($type !== 'kitchen') {
			// 2026-11-17：结账单/客单/撤退单/充值单使用 v2 字段模板
			return $this->ticketV2Layout($db, (string)$shopCode, (int)$stallId, $type);
		}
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
				// 损坏 JSON 必须 fail-closed：抛异常让调用方停止出票，不得回落默认版式
				$layout = $this->tplNormalizeLayout(
					TicketTemplateRegistry::decodeLayout((string)$raw), $type);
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
		$ctx = is_array($ctx) ? $ctx : [];
		// 2026-11-17：v2 字段版式（客单/撤退单等）走统一字段渲染；kitchen 仍走旧 sections
		$renderType = $this->tplTypeKey((string)($ctx['type'] ?? 'kitchen'));
		if (!is_array($layout) && $renderType !== 'kitchen') {
			$layout = \app\print\TicketTemplateRegistry::defaultLayout($renderType);
		}
		if (is_array($layout) && isset($layout['fields'])) {
			return $this->renderTicketV2Rows($layout, $this->tplEscposV2Context($ctx), $this->requestLocale());
		}
		$COL = self::RECEIPT_COLS;
		$hr = str_repeat('-', $COL);
		$type = $renderType === 'guest' ? 'guest' : 'kitchen';
		$defaultLayout = $this->defaultTicketLayout($type);
		$sections = (is_array($layout) && isset($layout['sections']) && is_array($layout['sections']))
			? $layout['sections'] : ($defaultLayout['sections'] ?? []);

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


	/** 模板页载荷（v2：九类型 + 字段矩阵） */
	private function tplListPayload($db, $shopCode, string $locale = 'zh-CN')
	{
		return $this->tplV2ListPayload($db, (string)$shopCode, self::RECEIPT_COLS, $locale);
	}


	/** 模板页 路由：index.php?r=tblgoods/tpl-list */
	public function actionTplList()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		return $this->bossOk($this->tplListPayload($db, $this->currentShopCode(), $this->requestLocale()));
	}


	/** 保存模板 路由：index.php?r=tblgoods/tpl-save */
	public function actionTplSave()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		list($ok, $payload) = $this->tplV2Save($db, $this->currentShopCode(), $data,
			self::RECEIPT_COLS, $this->requestLocale());
		if (!$ok) return $this->bossFail((string)$payload);
		return $this->bossOk($payload);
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
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$result = $this->tplV2Preview($db, $this->currentShopCode(), $data,
			self::RECEIPT_COLS, $this->requestLocale());
		if (empty($result['success'])) {
			\Yii::$app->response->statusCode = 200;
			return [
				'success' => false,
				'code' => 400,
				'errorCode' => (string)($result['errorCode'] ?? 'E_TPL_PREVIEW_FAILED'),
				'message' => (string)($result['message'] ?? '预览失败'),
			];
		}
		return $this->bossOk($result['data']);
	}


	/**
	 * 生效版式 路由：index.php?r=tblgoods/tpl-layout
	 * 入参 {type, stallId?, docType?}：无自定义模板时 hasTemplate=false（旧固定版式）。
	 * local 打印入口在出票前按任务上下文重新查询，禁止前端缓存过期版式。
	 */
	public function actionTplLayout()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$db = \Yii::$app->db;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$result = $this->tplV2Effective($db, $this->currentShopCode(), $data, $this->requestLocale());
		if (empty($result['success'])) {
			\Yii::$app->response->statusCode = 200;
			return [
				'success' => false,
				'code' => 400,
				'errorCode' => (string)($result['errorCode'] ?? 'E_TPL_LAYOUT_INVALID'),
				'message' => (string)($result['message'] ?? '模板数据损坏，已停止出票'),
			];
		}
		return $this->bossOk($result['data']);
	}


	/** 顶部图片上传 路由：index.php?r=tblgoods/tpl-image-upload */
	public function actionTplImageUpload()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$result = $this->tplV2UploadImage($this->currentShopCode(), $data);
		if (empty($result['success'])) {
			return $this->bossFail((string)($result['message'] ?? '图片上传失败'));
		}
		$this->writeOpLog($data['operatorNo'] ?? '', '小票模板图片', '上传',
			(string)($result['data']['path'] ?? ''), '', $data['device'] ?? '', $data['operatorName'] ?? '');
		return $this->bossOk($result['data']);
	}


	/** 顶部图片删除 路由：index.php?r=tblgoods/tpl-image-delete */
	public function actionTplImageDelete()
	{
		\Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
		$data = json_decode(\Yii::$app->request->getRawBody(), true) ?: [];
		$result = $this->tplV2DeleteImage($this->currentShopCode(), $data);
		if (empty($result['success'])) {
			return $this->bossFail((string)($result['message'] ?? '图片删除失败'));
		}
		$this->writeOpLog($data['operatorNo'] ?? '', '小票模板图片', '删除',
			(string)($result['data']['path'] ?? ''), '', $data['device'] ?? '', $data['operatorName'] ?? '');
		return $this->bossOk($result['data']);
	}
}
