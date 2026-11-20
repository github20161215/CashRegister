<?php

namespace app\controllers;

use app\models\Tblgoods;
use app\models\Tblorders;
use app\models\TblTables;
use app\models\TblCheckoutRequest;
use app\models\TblShift;
use app\models\TblStock;
use app\models\TblOrdersTongji;
use app\models\TblOrderItems;
use yii\helpers\Json;

class TblgoodsController extends \yii\web\Controller
{
	use AuthGate;
	use LicenseGateTrait;
	use TblgoodsCommonTrait;
	use TblgoodsBossTrait;
	use TblgoodsKdsTrait;
	use TblgoodsH5Trait;
	use TblgoodsPrinterTrait;
	use TblgoodsTicketTrait;
	use TblgoodsTicketV2Trait;
	use PrintTaskTrait;
	use TblgoodsWaiterTrait;
	use TblgoodsLicenseTrait;
	use TblgoodsH5SessionTrait;
	use TblgoodsI18nTrait;
// 纯无状态 API（Bearer / 机器码 / KDS 自定义 header 鉴权，无 cookie/session），CSRF 不适用；决策依据见 controllers/AuthGate.php 头注
	public $enableCsrfValidation = false;

	// ============================================================
	// 操作日志远程打印（老板助手 H5 → 门店网络小票机）
	//
	// 手机浏览器没有原始 TCP 通道，因此由服务端（局域网内的 PHP）直连
	// 打印机 9100 端口发送 ESC/POS 指令，老板端只负责「发起 + 看结果」。
	// ============================================================

	/** 门店网络小票机兜底地址（tbl_printers 里没有可用配置时使用） */
	const NET_PRINTER_DEFAULT_IP   = '192.168.1.143';
	const NET_PRINTER_DEFAULT_PORT = 9100;
	/** 小票列数（80mm 热敏 / 12×24 字体 = 48 半角列） */
	const RECEIPT_COLS = 48;

	/* ==================== 老板端：菜品 / 分类 / 规格 / 套餐 ==================== */

	/** 汉字转拼音首字母（GBK 区间法，用于「搜索菜品名称 / 拼音首字母」） */
	private static $pyRanges = [
		[0xB0A1, 0xB0C4, 'A'], [0xB0C5, 0xB2C0, 'B'], [0xB2C1, 0xB4ED, 'C'], [0xB4EE, 0xB6E9, 'D'],
		[0xB6EA, 0xB7A1, 'E'], [0xB7A2, 0xB8C0, 'F'], [0xB8C1, 0xB9FD, 'G'], [0xB9FE, 0xBBF6, 'H'],
		[0xBBF7, 0xBFA5, 'J'], [0xBFA6, 0xC0AB, 'K'], [0xC0AC, 0xC2E7, 'L'], [0xC2E8, 0xC4C2, 'M'],
		[0xC4C3, 0xC5B5, 'N'], [0xC5B6, 0xC5BD, 'O'], [0xC5BE, 0xC6D9, 'P'], [0xC6DA, 0xC8BA, 'Q'],
		[0xC8BB, 0xC8F5, 'R'], [0xC8F6, 0xCBF9, 'S'], [0xCBFA, 0xCDD9, 'T'], [0xCDDA, 0xCEF3, 'W'],
		[0xCEF4, 0xD188, 'X'], [0xD189, 0xD4D0, 'Y'], [0xD4D1, 0xD7F9, 'Z'],
	];

	/* ===================== 订单查询 / 退单 / 挂单（收银端订单页） ===================== */

	const POS_ORDER_STATUSES = ['进行中', '已结账', '待结账', '已退单'];
	// ============================================================
	// 打印机管理（收银机端）
	// 列表 = 数据库里本店登记的「远程 / 蓝牙」设备；本机 USB 设备由收银端
	//        用 winspool 枚举后与 local_name 合并，页面拿到的是一份合并列表。
	// 状态一律来自真实探测：网口 → TCP 9100 连通性；本机 → 打印队列状态。
	// ============================================================

	/** 允许的设备类型 */
	const PRINTER_TYPES = ['小票机', '厨打机', '标签机'];
	/** 允许的连接方式 */
	const PRINTER_CONNS = ['USB', '网口', '蓝牙'];

	
	// ============================================================
	// 沽清管理（设计稿 14）：soldout-list / soldout-toggle /
	//   soldout-restore-all / soldout-all / soldout-by-qty
	// 语义与库存模块一致：人工沽清 soldout_auto=0（补货不自动恢复），
	//   库存卖空自动估清 soldout_auto=1（补货自动恢复）。
	// ============================================================

	/** 「剩余不足」阈值（设计稿固定 3 份） */
	const SOLDOUT_LOW_QTY = 3;



	/**
	 * L0 公开白名单：无需任何凭据。
	 * - 登录入口（login/boss-login/kds-login 自带防爆破/密码校验）
	 * - 顾客扫码点餐 H5（顾客手机无凭据，业务上必须匿名）
	 * - KDS 后厨屏（action 内部已做 X-Kds-Token 设备鉴权，kds-login/ping 除外）
	 * - bind-verify：新设备绑定，凭 8 位一次性绑定码（10 分钟有效）
	 */
	protected function publicRoutes()
	{
		return [
			'ping', 'login', 'boss-login', 'sms-login', 'sms-send', 'kds-login', 'kds-ping', 'bind-verify',
			'staff-roster',   // 点餐宝登录页员工名册（只含工号/姓名/角色，TblgoodsWaiterTrait）
			'shop-info', 'table-list', 'pos-menu', 'pos-promo-match',
			// 员工开台/点餐必须走 token 或绑定设备（M5-R1 P0）；顾客匿名走 h5-table-open/h5-order-submit。
			'table-order-detail',
			'pos-order-pay-info', 'pos-pay-methods',
			'h5-member-login', 'h5-member-sendcode', 'h5-claim-coupon', 'h5-promo-coupons', 'h5-order-status',
			'h5-session-open', 'h5-table-open', 'h5-table-detail', 'h5-order-recover',
			'h5-order-submit', 'h5-order-pay',
			'kds-device-get', 'kds-device-save', 'kds-poll', 'kds-prep', 'kds-revert',
			'kds-flag', 'kds-return-ack', 'kds-print', 'kds-goods-names',
			// 资质图片上传（收银台设置页浏览器直传，不带自定义头；仅限内网 + 2MB 白名单放行）
			'upload-image',
		];
	}


	/**
	 * L1.5 订单凭据路由：收款必须「登录令牌 / 绑定设备 / 订单 orderKey」三者其一。
	 * 顾客 H5 凭下单时签发的 orderKey 支付自己的订单；
	 * 防止局域网内任意人对任意 orderId 伪造收款 / 免密结账。
	 */
	protected function orderKeyRoutes()
	{
		return ['pos-order-pay', 'table-checkout'];
	}


	/**
	 * KDS 设备级：后厨屏设置页要用的本店打印机/档口管理接口。
	 * 凭 X-Kds-Token 设备令牌放行（收银端令牌/绑定设备照常可用，见 AuthGate）。
	 * 这些 action 的店铺归属走 currentShopCode()；菜品数据走脱敏的 kds-goods-names。
	 */
	protected function kdsDeviceRoutes()
	{
		return [
			'printerslist', 'printer-detect', 'printer-test', 'printer-save',
			'printer-delete', 'printer-toggle', 'printer-set-default',
			'stall-list', 'stall-save', 'stall-auto', 'stall-delete',
			'kds-template-list', 'kds-template-save', 'kds-template-delete',
		];
	}


	/**
	 * 只读导出（v1.3 §7.6）：过期/吊销/时钟异常时仍允许老板/店长/管理员取回数据；
	 * 无证、普通员工、H5/KDS/仅绑定设备一律拒绝。
	 */
	protected function exportReadOnlyRoutes()
	{
		return ['reportexport', 'pos-order-export', 'stock-export'];
	}

	/**
	 * L2 必须登录令牌：资金冲退 / 员工权限 / 系统配置 / 打印档口配置 / 库存写 / 会员卡务。
	 * 收银端与点餐宝登录后自动携带 token，正常业务不受影响。
	 * （含 ProductController 的写操作 id，两控制器共用本清单）
	 */
	protected function tokenRoutes()
	{
		return [
			// 退款 / 退卡 / 退菜 / 撤台（资金冲退与订单作废）
			'pos-order-refund', 'pos-refund-approve', 'order-item-return', 'table-order-cancel',
			// 撤单审计查询（仅老板/店长/管理员，action 内再做角色判定）
			'cancel-audits',
			// 点餐宝结账单真实打印状态 / 重打（登录 + 当前门店作用域）
			'settle-print-status', 'settle-reprint',
			// 点餐宝预约详情（含客户信息；必须登录令牌 + 本店作用域）
			'waiter-reservation-detail',
			// 员工与权限管理
			'staff-create', 'staff-delete', 'staff-toggle', 'staff-reset-pwd', 'staff-perms-save',
			'role-delete', 'role-save', 'level-save', 'level-reset',
			// License administration
			'license-import', 'license-request-code', 'license-diagnostics', 'license-rental', 'backup-now', 'backup-status', 'change-password',
			'boss-i18n-save',
			'license-device-enable', 'license-device-release', 'license-device-replace',
			// 系统设置
			'settings-save', 'settings-payment-toggle', 'settings-reset', 'service-fee-save', 'oplog-clear',
			'boss-table-qr-rotate',
			// 打印机 / 档口配置中 KDS 也要用的部分 → kdsDeviceRoutes（后厨屏设置页管理本店设备）
			'stall-map-save',
			// 库存写操作
			'stock-count-create', 'stock-count-save', 'stock-count-submit',
			'stock-purchase-save', 'stock-purchase-stockin', 'stock-return',
			'stock-settings-save', 'stock-supplier-save', 'stock-supplier-toggle',
			// 会员资金与卡务
			'member-recharge', 'member-refund-card', 'credit-save', 'credit-settle', 'credits-settle',
			'deposits-verify', 'member-coupon-issue',
			// 商品写操作（ProductController）
			'save', 'price', 'batch-price', 'toggle', 'stock',
			'category-add', 'category-delete', 'category-rename',
			'combo-delete', 'combo-save', 'combo-toggle', 'promo-save', 'promo-toggle', 'promo-copy',
			// 桌台删除（TableController）
			'delete',
			// 规格加料写操作（SpecController）
			'group-save', 'group-delete', 'addon-save', 'addon-delete',
			// 规格 SKU 写操作（老板端：生成组合、批量定价/库存/上下架）
			'boss-sku-save', 'boss-sku-generate',
			];
	}


	/**
	 * 跨域放行：老板助手 H5、点餐 H5 等网页端与收银服务不同源，
	 * 浏览器会先发 OPTIONS 预检，这里统一放行并带上常用请求头。
	 */

	/**
	 * 首次登录/管理员重置后必须改密。除登录、改密和 license recovery 外，
	 * 所有携带 must_change_password=1 的员工 token 一律 403。
	 */
	private function enforcePasswordChange(string $actionId): bool
	{
		$allowed = ['login', 'boss-login', 'change-password', 'ping'];
		if (in_array($actionId, $allowed, true) || str_starts_with($actionId, 'license-')) {
			return true;
		}
		$header = (string)\Yii::$app->request->headers->get('Authorization', '');
		$token = trim(preg_replace('/^Bearer\s+/i', '', $header));
		if ($token === '') return true;
		$row = \Yii::$app->db->createCommand(
			'SELECT id, must_change_password FROM tbl_cashiers WHERE token=:t AND status=:s LIMIT 1',
			[':t' => $token, ':s' => '正常']
		)->queryOne();
		if (!$row || (int)($row['must_change_password'] ?? 0) !== 1) return true;
		$res = \Yii::$app->response;
		$res->statusCode = 403;
		$res->format = \yii\web\Response::FORMAT_JSON;
		$res->data = [
			'success' => false, 'code' => 403, 'errorCode' => 'E_PASSWORD_CHANGE_REQUIRED',
			'message' => '首次登录或管理员重置后必须修改密码',
		];
		return false;
	}

	/**
	 * 路由 → 角色权限 key（B5-05）。
	 * 只映射收银端已有权限目录内的操作；未列出的路由保持原行为。
	 * 权限 key 与老板端「角色权限」页、收银端 tbl_roles.permissions 完全一致。
	 */
	protected function routePermissionMap()
	{
		return [
			// 订单与结账
			'table-open'            => 'open_order',
			'table-order-submit'    => 'open_order',
			'pos-order-pay'         => 'checkout',
			'table-checkout'        => 'checkout',
			'pos-order-hold'        => 'hold_order',
			'pos-order-refund'      => 'refund',
			'pos-refund-approve'    => 'refund',
			'order-item-return'     => 'refund',
			'table-order-cancel'    => 'refund',
			// 会员与营销
			'member-create'         => 'member_edit',
			'member-recharge'       => 'member_recharge',
			'member-refund-card'    => 'member_balance',
			'credit-save'           => 'member_balance',
			'credit-settle'         => 'member_balance',
			'credits-settle'        => 'member_balance',
			'groupcoupon-verify'    => 'coupon_verify',
			'member-coupon-issue'   => 'coupon_verify',
			// 商品与库存
			'product-toggle'        => 'soldout',
			'toggle'                => 'soldout',
			'soldout-toggle'        => 'soldout',
			'soldout-restore-all'   => 'soldout',
			'soldout-all'           => 'soldout',
			'soldout-by-qty'        => 'soldout',
			'price'                 => 'price_change',
			'batch-price'           => 'price_change',
			// 报表与交班
			'reportsummary'         => 'view_report',
			'reportexport'          => 'export_recon',
			'pos-order-export'      => 'export_recon',
			'stock-export'          => 'export_recon',
			'shiftsummary'          => 'view_shift',
			'shiftcurrent'          => 'view_shift',
			'shiftopen'             => 'do_shift',
			'shiftcashout'          => 'do_shift',
			'shiftconfirm'          => 'do_shift',
			'oplog-list'            => 'view_log',
		];
	}

	public function beforeAction($action)
	{
		$res = \Yii::$app->response;
		$res->headers->set('Access-Control-Allow-Origin', '*');
		$res->headers->set('Access-Control-Allow-Headers', 'Authorization, Content-Type, X-Machine-Code, X-Device-Code, X-Kds-Token, X-H5-Session, X-Locale, X-Requested-With');
		$res->headers->set('Access-Control-Allow-Methods', 'GET, POST, PUT, DELETE, OPTIONS');

		if (\Yii::$app->request->method === 'OPTIONS') {
			$res->statusCode = 200;
			$res->format = \yii\web\Response::FORMAT_JSON;
			$res->data = ['code' => 200, 'message' => 'ok'];
			return false;
		}

		// ===== 接口鉴权防火墙（三级：公开白名单 / 设备绑定 / 登录令牌） =====
		if (!$this->authGate($action->id)) {
			return false;
		}
		// P1（2026-11-17）：登录/改密前做只读结构检查。缺迁移时明确 503 +
		// E_SCHEMA_MIGRATION_REQUIRED，不能在 enforcePasswordChange/登录动作里
		// 以 500 Unknown column 暴露，更不允许吞错继续登录。
		if (in_array($action->id, ['login', 'boss-login', 'sms-login', 'change-password'], true)) {
			$schemaError = $this->cashierSchemaError();
			if ($schemaError !== null) {
				$res->format = \yii\web\Response::FORMAT_JSON;
				$res->data = $schemaError;
				return false;
			}
		}
		if (!$this->enforcePasswordChange($action->id)) {
			return false;
		}
		// ===== 角色权限（B5-05）：权限显式关闭时后端必须 403，不能只靠前端隐藏按钮 =====
		if (!$this->enforceRoutePermission($action->id)) {
			return false;
		}
		if (!$this->checkLicenseAdminGate($action->id)) {
			return false;
		}
		if (!$this->checkLicenseGate($action->id)) {
			return false;
		}

		return parent::beforeAction($action);
	}


	/** 桌台订单明细（点餐页右侧已下单区） 路由：index.php?r=tblgoods/table-order-detail */
	/** 成功响应统一附带订单支付凭据 orderKey（优先取响应 data.orderId，兜底请求 orderId），顾客端凭它匿名支付 */
	private function withOrderKey($r, $fallbackOrderId = 0)
	{
		if (!empty($r['ok'])) {
			$oid = isset($r['data']['orderId']) ? (int)$r['data']['orderId'] : (int)$fallbackOrderId;
			if ($oid > 0) {
				$k = $this->orderKeyEnsure($oid);
				if ($k !== '') $r['data']['orderKey'] = $k;
			}
		}
		return $r;
	}
}
