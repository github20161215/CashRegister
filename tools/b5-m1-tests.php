<?php

declare(strict_types=1);

/**
 * 业务问题5 M1 契约测试（分类 / 规格双向关联 / 套餐 / 角色权限）。
 *
 * 隔离库：cashreg_b5_m1_test（每次重跑重建，不触碰业务库）。
 * 用法：
 *   M1_TEST_USER=wsluser M1_TEST_PASS=wsluser php tools/b5-m1-tests.php
 *
 * 覆盖：
 *   - B5-01 分类新增/改名/排序/启停/删除保护；菜品只能选启用分类；pos-menu 分类同步
 *   - B5-02 规格页关联/解除菜品；菜品编辑侧读到同一关系；被引用规格组删除拒绝
 *   - B5-03 套餐新增/编辑/启停/删除；pos-menu 套餐可见性；删除不影响普通菜品
 *   - B5-05 角色新增/重命名/复制/删除；allowlist 校验；系统角色保护；
 *            员工分配自定义角色并登录；权限关闭后对应 API 403
 */

$root = dirname(__DIR__);
$dsnBase = getenv('M1_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('M1_TEST_USER') ?: '';
$pass = getenv('M1_TEST_PASS') ?: '';
if ($user === '') {
    fwrite(STDERR, "M1_TEST_USER is required\n");
    exit(2);
}

const TEST_DB = 'cashreg_b5_m1_test';

$passCount = 0;
$failCount = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $passCount, $failCount;
    if ($ok) {
        $passCount++;
        echo "PASS {$name}\n";
    } else {
        $failCount++;
        echo "FAIL {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

function pdoBase(string $dsnBase, string $user, string $pass, string $db = ''): PDO
{
    return new PDO($dsnBase . ($db !== '' ? ';dbname=' . $db : ''), $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
        PDO::ATTR_EMULATE_PREPARES => true,
    ]);
}

function splitSql(string $sql): array
{
    $stmts = [];
    $cur = '';
    $inStr = false;
    $esc = false;
    $len = strlen($sql);
    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        if ($inStr) {
            $cur .= $ch;
            if ($esc) { $esc = false; continue; }
            if ($ch === '\\') { $esc = true; continue; }
            if ($ch === "'") {
                if ($i + 1 < $len && $sql[$i + 1] === "'") { $cur .= "'"; $i++; continue; }
                $inStr = false;
            }
            continue;
        }
        if ($ch === "'") { $inStr = true; $cur .= $ch; continue; }
        if ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-') {
            while ($i < $len && $sql[$i] !== "\n") $i++;
            $cur .= "\n";
            continue;
        }
        if ($ch === ';') { $stmts[] = trim($cur); $cur = ''; continue; }
        $cur .= $ch;
    }
    if (trim($cur) !== '') $stmts[] = trim($cur);
    return array_values(array_filter($stmts, static fn($s) => $s !== ''));
}

function runFile(PDO $pdo, string $db, string $file): void
{
    $pdo->exec("USE `{$db}`");
    foreach (splitSql(file_get_contents($file)) as $stmt) {
        if (preg_match('/^(SELECT|EXECUTE|SHOW|DESCRIBE)\b/i', ltrim($stmt))) {
            $st = $pdo->query($stmt);
            if ($st) $st->fetchAll();
        } else {
            $pdo->exec($stmt);
        }
    }
}

// ---------- 隔离库 ----------
$base = pdoBase($dsnBase, $user, $pass);
$base->exec('DROP DATABASE IF EXISTS `' . TEST_DB . '`');
$base->exec('CREATE DATABASE `' . TEST_DB . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci');
$pdo = pdoBase($dsnBase, $user, $pass, TEST_DB);
runFile($pdo, TEST_DB, $root . '/db/schema.sql');
runFile($pdo, TEST_DB, $root . '/db/migrations/20261106_01_m1_categories_roles.sql');

// ---------- Yii 启动 ----------
defined('YII_DEBUG') or define('YII_DEBUG', false);
defined('YII_ENV') or define('YII_ENV', 'test');
require $root . '/backend-interface-yii2.0.55/vendor/autoload.php';
require $root . '/backend-interface-yii2.0.55/vendor/yiisoft/yii2/Yii.php';
$config = require $root . '/backend-interface-yii2.0.55/config/web.php';
$config['components']['db'] = [
    'class' => \yii\db\Connection::class,
    'dsn' => $dsnBase . ';dbname=' . TEST_DB,
    'username' => $user,
    'password' => $pass,
    'charset' => 'utf8mb4',
];
new \yii\web\Application($config);

use app\controllers\TblgoodsController;

class B5M1TestController extends TblgoodsController
{
    public function checkRoutePermission(string $routeId): bool
    {
        return $this->enforceRoutePermission($routeId);
    }

    public function testRoleLockName(): string
    {
        return $this->roleNameLockName();
    }

    public function testAcquireRoleLock(int $timeout = 1): string
    {
        return $this->acquireRoleNameLock($timeout);
    }

    public function testReleaseRoleLock(string $name): void
    {
        $this->releaseRoleNameLock($name);
    }
}

$shop = 'SH-1027'; // currentShopCode() 默认店铺（老板 H5 不带机器码）

// ---------- 权限矩阵 ----------
$catalog = [
    'view_report' => 1, 'export_recon' => 1, 'view_shift' => 1,
    'open_order' => 1, 'checkout' => 1, 'refund' => 1, 'hold_order' => 1,
    'member_edit' => 1, 'member_recharge' => 1, 'member_balance' => 1, 'coupon_verify' => 1,
    'soldout' => 1, 'price_change' => 1,
    'do_shift' => 1, 'view_log' => 1,
];
function permJson(array $on = [], array $off = []): string
{
    global $catalog;
    $p = [];
    foreach (array_keys($catalog) as $k) $p[$k] = in_array($k, $on, true) ? 1 : 0;
    foreach ($off as $k) if (array_key_exists($k, $p)) $p[$k] = 0;
    return json_encode($p, JSON_UNESCAPED_UNICODE);
}

$allOn = array_keys($catalog);
$shopB = 'SH-B';
$ins = $pdo->prepare(
    'INSERT INTO tbl_roles (`name`, `shop_code`, is_system, permissions, data_scope, pos_visible, remark, sort_order)
     VALUES (:n, :shop, :sys, :p, :scope, :vis, :remark, :sort)'
);
$seedRole = static function (string $name, int $sys, string $perm, string $scope, int $vis, string $remark, int $sort, string $shopCode = '') use ($ins): void {
    $ins->execute([':n' => $name, ':shop' => $shopCode, ':sys' => $sys, ':p' => $perm, ':scope' => $scope,
        ':vis' => $vis, ':remark' => $remark, ':sort' => $sort]);
};
$seedRole('店长', 1, permJson($allOn), 'shop', 1, '门店最高权限', 1);
$seedRole('收银员', 1, permJson(['open_order', 'checkout', 'refund', 'member_recharge', 'coupon_verify', 'soldout', 'price_change', 'do_shift']), 'shop', 1, '管理桌台', 2);
$seedRole('服务员', 1, permJson(['open_order', 'coupon_verify', 'soldout']), 'shop', 1, '点单传菜', 3);
$seedRole('后厨', 1, permJson(['soldout']), 'shop', 1, '仅可沽清', 4);
$seedRole('老板', 1, '[]', 'all', 0, '全部门店最高权限', 0);
// 门店 B 自定义角色（用于跨门店隔离测试）
$seedRole('B店经理', 0, permJson(['open_order', 'view_report']), 'shop', 1, 'B 店自定义', 50, $shopB);
// 门店 A 自定义角色
$seedRole('A店经理', 0, permJson(['open_order', 'refund']), 'shop', 1, 'A 店自定义', 51, $shop);

$insCashier = $pdo->prepare(
    'INSERT INTO tbl_cashiers (employee_no, name, phone, password_hash, role, shop_code, status, permissions, token, token_expires_at)
     VALUES (:no, :name, :phone, :pwd, :role, :shop, :status, :perms, :token, :exp)'
);
$addCashier = static function (string $no, string $name, string $phone, string $role, string $token, string $shopCode = '') use ($insCashier, $shop): void {
    $insCashier->execute([
        ':no' => $no, ':name' => $name, ':phone' => $phone,
        ':pwd' => password_hash('pass123', PASSWORD_DEFAULT),
        ':role' => $role, ':shop' => ($shopCode !== '' ? $shopCode : $shop), ':status' => '正常', ':perms' => '{}',
        ':token' => $token, ':exp' => date('Y-m-d H:i:s', time() + 86400),
    ]);
};
$addCashier('GX0000', '老板甲', '13800000000', '老板', 'owner-token-1');
$addCashier('GX0001', '店长甲', '13800000001', '店长', 'boss-token-1');
$addCashier('GX0002', '收银乙', '13800000002', '收银员', 'clerk-token-1');
$addCashier('GX0003', '店长乙', '13800000003', '店长', 'boss-b-token-1', $shopB);
$addCashier('GX0004', 'B店收银', '13800000004', '收银员', 'clerk-b-token-1', $shopB);

$controller = new B5M1TestController('tblgoods', Yii::$app);

/** 调用控制器 action；返回 action 的原始返回值 */
function callAction(B5M1TestController $c, string $method, array $body = [], string $token = ''): array
{
    $res = Yii::$app->response;
    $res->statusCode = 200;
    $res->data = null;
    $res->format = \yii\web\Response::FORMAT_JSON;
    Yii::$app->request->headers->remove('Authorization');
    if ($token !== '') Yii::$app->request->headers->set('Authorization', 'Bearer ' . $token);
    Yii::$app->request->setRawBody(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $r = $c->$method();
    return is_array($r) ? $r : ['_raw' => $r];
}

function dbOne(PDO $pdo, string $sql, array $params = []): ?array
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $r = $st->fetch();
    return $r === false ? null : $r;
}

function dbScalar(PDO $pdo, string $sql, array $params = [])
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchColumn();
}

// =====================================================================
// B5-01 分类
// =====================================================================
echo "\n== B5-01 分类 ==\n";
$r = callAction($controller, 'actionBossCategorySave', ['name' => '热菜'], 'boss-token-1');
check('B5-01 新增分类', ($r['code'] ?? 0) === 200 && (int)($r['data']['id'] ?? 0) > 0, json_encode($r, JSON_UNESCAPED_UNICODE));
$catA = (int)($r['data']['id'] ?? 0);
$r = callAction($controller, 'actionBossCategorySave', ['name' => '凉菜'], 'boss-token-1');
$catB = (int)($r['data']['id'] ?? 0);
check('B5-01 新增第二个分类', ($r['code'] ?? 0) === 200 && $catB > 0);
$r = callAction($controller, 'actionBossCategorySave', ['name' => '热菜'], 'boss-token-1');
check('B5-01 重名分类被拒绝', ($r['code'] ?? 0) === 400, json_encode($r, JSON_UNESCAPED_UNICODE));

$r = callAction($controller, 'actionBossGoodsSave', [
    'action' => 'save', 'id' => 0, 'name' => '牛肉面', 'category' => '热菜', 'price' => 12,
], 'boss-token-1');
check('B5-01 新建菜品（启用分类）', ($r['code'] ?? 0) === 200, json_encode($r, JSON_UNESCAPED_UNICODE));
$p1 = (int)($r['data']['id'] ?? 0);

$r = callAction($controller, 'actionBossCategoryToggle', ['id' => $catA, 'on' => false], 'boss-token-1');
check('B5-01 停用分类', ($r['code'] ?? 0) === 200);
$r = callAction($controller, 'actionBossGoodsSave', [
    'action' => 'save', 'id' => 0, 'name' => '停用分类新菜', 'category' => '热菜', 'price' => 9,
], 'boss-token-1');
check('B5-01 仅可选启用分类（停用分类被拒绝）', ($r['code'] ?? 0) === 400, json_encode($r, JSON_UNESCAPED_UNICODE));

$r = callAction($controller, 'actionPosMenu', []);
$menuIds = array_column($r['data'] ?? [], 'id');
check('B5-01 停用分类菜品不在 pos-menu', !in_array($p1, array_map('intval', $menuIds), true), json_encode($menuIds));
check('B5-01 pos-menu 下发分类顺序（空分类也下发）', in_array('凉菜', $r['categories'] ?? [], true), json_encode($r['categories'] ?? []));

$r = callAction($controller, 'actionBossCategoryToggle', ['id' => $catA, 'on' => true], 'boss-token-1');
$r = callAction($controller, 'actionPosMenu', []);
$menuIds = array_map('intval', array_column($r['data'] ?? [], 'id'));
check('B5-01 启用分类后 pos-menu 立即出现', in_array($p1, $menuIds, true), json_encode($menuIds));
check('B5-01 pos-menu 分类列表包含启用分类', in_array('热菜', $r['categories'] ?? [], true) && in_array('凉菜', $r['categories'] ?? [], true));

$r = callAction($controller, 'actionBossCategorySave', ['id' => $catA, 'name' => '热菜改'], 'boss-token-1');
$p1Cat = (string)dbScalar($pdo, 'SELECT category FROM tbl_products WHERE id=:i', [':i' => $p1]);
check('B5-01 分类改名同步菜品', ($r['code'] ?? 0) === 200 && $p1Cat === '热菜改', $p1Cat);

$r = callAction($controller, 'actionBossCategorySave', ['action' => 'order', 'ids' => [$catB, $catA]], 'boss-token-1');
$sortA = (int)dbScalar($pdo, 'SELECT sort FROM tbl_product_categories WHERE id=:i', [':i' => $catA]);
$sortB = (int)dbScalar($pdo, 'SELECT sort FROM tbl_product_categories WHERE id=:i', [':i' => $catB]);
check('B5-01 分类排序保存', ($r['code'] ?? 0) === 200 && $sortB < $sortA, "sortA={$sortA} sortB={$sortB}");

$r = callAction($controller, 'actionBossCategorySave', ['action' => 'trash', 'id' => $catA], 'boss-token-1');
check('B5-01 有菜品的分类删除被拒绝', ($r['code'] ?? 0) === 400 && mb_strpos((string)$r['message'], '菜品') !== false, json_encode($r, JSON_UNESCAPED_UNICODE));

$r = callAction($controller, 'actionBossGoodsSave', [
    'action' => 'save', 'id' => $p1, 'name' => '牛肉面', 'category' => '凉菜', 'price' => 12,
], 'boss-token-1');
check('B5-01 菜品迁移分类', ($r['code'] ?? 0) === 200);
$r = callAction($controller, 'actionBossCategorySave', ['action' => 'trash', 'id' => $catA], 'boss-token-1');
check('B5-01 迁移后分类可删除', ($r['code'] ?? 0) === 200);
$r = callAction($controller, 'actionBossCategorySave', ['action' => 'restore', 'id' => $catA], 'boss-token-1');
check('B5-01 回收站恢复', ($r['code'] ?? 0) === 200);

$r = callAction($controller, 'actionBossCategorySave', ['name' => '收银员越权分类'], 'clerk-token-1');
check('B5-01 非店长无权限角色不能修改分类', ($r['code'] ?? 0) === 403, json_encode($r, JSON_UNESCAPED_UNICODE));

// =====================================================================
// B5-02 规格与菜品双向关联
// =====================================================================
echo "\n== B5-02 规格 ==\n";
$r = callAction($controller, 'actionBossSpecSave', [
    'id' => 0, 'name' => '份量', 'required' => true, 'multi' => false, 'inSku' => false,
    'items' => [
        ['id' => 0, 'name' => '小份', 'priceDiff' => 0],
        ['id' => 0, 'name' => '大份', 'priceDiff' => 5],
    ],
], 'boss-token-1');
check('B5-02 新增规格组', ($r['code'] ?? 0) === 200 && (int)($r['data']['id'] ?? 0) > 0, json_encode($r, JSON_UNESCAPED_UNICODE));
$g1 = (int)($r['data']['id'] ?? 0);

$r = callAction($controller, 'actionBossGoodsSave', [
    'action' => 'save', 'id' => 0, 'name' => '招牌饭', 'category' => '凉菜', 'price' => 20,
], 'boss-token-1');
check('B5-02 新建第二个菜品', ($r['code'] ?? 0) === 200);
$p2 = (int)($r['data']['id'] ?? 0);

$r = callAction($controller, 'actionBossSpecSave', [
    'action' => 'relate', 'id' => $g1, 'productIds' => [$p2],
], 'boss-token-1');
check('B5-02 规格管理页关联菜品', ($r['code'] ?? 0) === 200 && (int)($r['data']['count'] ?? 0) === 1, json_encode($r, JSON_UNESCAPED_UNICODE));

$r = callAction($controller, 'actionBossSpecList', [], 'boss-token-1');
$g = null;
foreach ($r['data']['list'] ?? [] as $row) if ((int)$row['id'] === $g1) $g = $row;
check('B5-02 规格列表回显关联菜品', $g && in_array($p2, array_map('intval', $g['productIds']), true), json_encode($g['productIds'] ?? []));
check('B5-02 规格列表下发菜品池', count($r['data']['products'] ?? []) >= 2);

$r = callAction($controller, 'actionBossGoodsList', [], 'boss-token-1');
$g2 = null;
foreach ($r['data']['list'] ?? [] as $row) if ((int)$row['id'] === $p2) $g2 = $row;
$rels = array_map(static fn($x) => (int)(is_array($x) ? $x['groupId'] : $x), $g2['specGroupIds'] ?? []);
check('B5-02 菜品编辑页读到同一关系', in_array($g1, $rels, true), json_encode($rels));

$r = callAction($controller, 'actionBossSpecSave', ['action' => 'delete', 'id' => $g1], 'boss-token-1');
check('B5-02 被引用规格组删除被拒绝并列出菜品', ($r['code'] ?? 0) === 400
    && mb_strpos((string)$r['message'], '招牌饭') !== false
    && count($r['products'] ?? []) === 1, json_encode($r, JSON_UNESCAPED_UNICODE));

// 修改规格选项加价 → 收银端价格同步
$r = callAction($controller, 'actionBossSpecSave', [
    'id' => $g1, 'name' => '份量', 'required' => true, 'multi' => false, 'inSku' => false,
    'items' => [
        ['id' => 0, 'name' => '小份', 'priceDiff' => 0],
        ['id' => 0, 'name' => '大份', 'priceDiff' => 8],
    ],
], 'boss-token-1');
check('B5-02 修改规格选项', ($r['code'] ?? 0) === 200);
$r = callAction($controller, 'actionPosMenu', []);
$specItems = [];
foreach ($r['data'] ?? [] as $row) {
    if ((int)$row['id'] !== $p2) continue;
    foreach ($row['specGroups'] ?? [] as $sg) foreach ($sg['items'] ?? [] as $it) $specItems[(string)$it['name']] = (float)$it['priceDiff'];
}
check('B5-02 收银端规格加价同步', (($specItems['大份'] ?? -1) === 8.0), json_encode($specItems));

$r = callAction($controller, 'actionBossSpecSave', ['action' => 'relate', 'id' => $g1, 'productIds' => []], 'boss-token-1');
check('B5-02 解除关联', ($r['code'] ?? 0) === 200 && (int)($r['data']['count'] ?? -1) === 0);
$r = callAction($controller, 'actionBossSpecSave', ['action' => 'delete', 'id' => $g1], 'boss-token-1');
check('B5-02 无引用规格组可删除', ($r['code'] ?? 0) === 200);

// =====================================================================
// B5-03 套餐
// =====================================================================
echo "\n== B5-03 套餐 ==\n";
$r = callAction($controller, 'actionBossComboSave', [
    'id' => 0, 'name' => '双人餐', 'price' => 88, 'timeType' => '全天', 'space' => '',
    'status' => true,
    'groups' => [[
        'name' => '主食', 'required' => true, 'pickCount' => 1, 'productIds' => [$p1, $p2],
    ]],
], 'boss-token-1');
check('B5-03 新增套餐', ($r['code'] ?? 0) === 200 && (int)($r['data']['id'] ?? 0) > 0, json_encode($r, JSON_UNESCAPED_UNICODE));
$comboId = (int)($r['data']['id'] ?? 0);
$comboRow = dbOne($pdo, 'SELECT * FROM tbl_combos WHERE id=:i', [':i' => $comboId]);
check('B5-03 套餐主表落库', $comboRow && (string)$comboRow['name'] === '双人餐' && (float)$comboRow['price'] === 88.0);
$groupCount = (int)dbScalar($pdo, 'SELECT COUNT(*) FROM tbl_combo_groups WHERE combo_id=:i', [':i' => $comboId]);
$itemCount = (int)dbScalar($pdo, 'SELECT COUNT(*) FROM tbl_combo_items WHERE group_id IN (SELECT id FROM tbl_combo_groups WHERE combo_id=:i)', [':i' => $comboId]);
check('B5-03 套餐分组与菜品明细', $groupCount === 1 && $itemCount === 2, "groups={$groupCount} items={$itemCount}");

$r = callAction($controller, 'actionPosMenu', []);
$comboIds = array_map('intval', array_column($r['combos'] ?? [], 'id'));
check('B5-03 收银端套餐菜单立即可见', in_array($comboId, $comboIds, true), json_encode($comboIds));

$r = callAction($controller, 'actionBossComboSave', ['id' => $comboId, 'action' => 'toggle', 'on' => false], 'boss-token-1');
check('B5-03 停用套餐', ($r['code'] ?? 0) === 200);
$r = callAction($controller, 'actionPosMenu', []);
$comboIds = array_map('intval', array_column($r['combos'] ?? [], 'id'));
check('B5-03 停用后收银端不可下单', !in_array($comboId, $comboIds, true), json_encode($comboIds));

$r = callAction($controller, 'actionBossComboSave', ['id' => $comboId, 'action' => 'delete'], 'boss-token-1');
check('B5-03 删除套餐', ($r['code'] ?? 0) === 200);
check('B5-03 删除套餐不影响普通菜品',
    (int)dbScalar($pdo, 'SELECT COUNT(*) FROM tbl_products WHERE id IN (SELECT id FROM tbl_products WHERE id IN (' . $p1 . ',' . $p2 . '))') === 2);
check('B5-03 套餐分组级联清理',
    (int)dbScalar($pdo, 'SELECT COUNT(*) FROM tbl_combo_groups WHERE combo_id=:i', [':i' => $comboId]) === 0);

// =====================================================================
// B5-05 角色权限
// =====================================================================
echo "\n== B5-05 角色权限 ==\n";

// ---- P1：老板角色在老板视角显示全部权限；店长视角不显示老板 ----
$r = callAction($controller, 'actionBossRoleList', [], 'owner-token-1');
$roleRows = $r['data']['roles'] ?? [];
$byName = [];
foreach ($roleRows as $row) $byName[(string)$row['name']] = $row;
check('B5-05/P1 老板角色列表显示全部权限',
    !empty($byName['老板']['allPermissions']) && (int)$byName['老板']['checked'] === count($catalog)
    && empty($byName['老板']['canEdit']), json_encode($byName['老板'] ?? [], JSON_UNESCAPED_UNICODE));
check('B5-05/P0-3 权限目录不再包含 discount/gift/view_cost',
    !isset($r['data']['catalog']['订单与结账']['discount'])
    && !isset($r['data']['catalog']['会员与营销']['gift'])
    && !isset($r['data']['catalog']['营业数据']['view_cost']),
    json_encode(array_keys($r['data']['catalog'] ?? []), JSON_UNESCAPED_UNICODE));

$r = callAction($controller, 'actionBossRolePerm', [], 'owner-token-1');
$permRoleNames = array_column($r['data']['roles'] ?? [], 'name');
check('B5-05/P1 老板角色不出现在可编辑权限列表', !in_array('老板', $permRoleNames, true), json_encode($permRoleNames));
$r = callAction($controller, 'actionBossRoleList', [], 'boss-token-1');
$roleNames = array_column($r['data']['roles'] ?? [], 'name');
check('B5-05/P0-2 店长角色列表仅全局模板+本店角色', in_array('店长', $roleNames, true)
    && in_array('A店经理', $roleNames, true) && !in_array('B店经理', $roleNames, true)
    && !in_array('老板', $roleNames, true), json_encode($roleNames));
$globalShop = null;
foreach ($r['data']['roles'] ?? [] as $row) if ($row['name'] === '店长') $globalShop = $row;
check('B5-05/P0-2 店长视角全局模板只读', $globalShop && empty($globalShop['canEdit']) && empty($globalShop['canDelete']), json_encode($globalShop));

// ---- P0-1：店长创建 dataScope=all → 强制 shop ----
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'create', 'name' => '测试经理', 'permissions' => ['open_order' => 1, 'refund' => 0],
    'remark' => 'M1 测试', 'dataScope' => 'all',
], 'boss-token-1');
check('B5-05/P0-1 店长创建角色强制 shop', ($r['code'] ?? 0) === 200
    && (int)($r['data']['id'] ?? 0) > 0, json_encode($r, JSON_UNESCAPED_UNICODE));
$customRoleId = (int)($r['data']['id'] ?? 0);
$customRow = dbOne($pdo, 'SELECT * FROM tbl_roles WHERE id=:i', [':i' => $customRoleId]);
check('B5-05/P0-1 dataScope 落库为 shop 且归属本店',
    $customRow && $customRow['data_scope'] === 'shop' && (string)$customRow['shop_code'] === $shop,
    json_encode($customRow, JSON_UNESCAPED_UNICODE));

$ownerRoleId = (int)dbScalar($pdo, 'SELECT id FROM tbl_roles WHERE name=:n AND shop_code=\'\'', [':n' => '老板']);
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'update', 'id' => $customRoleId, 'name' => '测试经理', 'dataScope' => 'all',
    'permissions' => ['open_order' => 1],
], 'boss-token-1');
$customRow2 = dbOne($pdo, 'SELECT * FROM tbl_roles WHERE id=:i', [':i' => $customRoleId]);
check('B5-05/P0-1 店长更新角色仍强制 shop', ($r['code'] ?? 0) === 200
    && $customRow2 && $customRow2['data_scope'] === 'shop', json_encode($customRow2));

$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'copy', 'id' => $ownerRoleId, 'name' => '老板副本',
], 'boss-token-1');
check('B5-05/P0-1 店长复制老板角色被拒绝', ($r['code'] ?? 0) === 400, json_encode($r, JSON_UNESCAPED_UNICODE));

// 老板可以创建全门店角色（反向证明限制只针对店长）
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'create', 'name' => '全店测试角色', 'dataScope' => 'all',
    'permissions' => ['view_report' => 1],
], 'owner-token-1');
$ownerAllRow = dbOne($pdo, 'SELECT * FROM tbl_roles WHERE name=:n', [':n' => '全店测试角色']);
check('B5-05/P0-1 老板可创建全门店角色', ($r['code'] ?? 0) === 200
    && $ownerAllRow && $ownerAllRow['data_scope'] === 'all' && (string)$ownerAllRow['shop_code'] === '',
    json_encode($ownerAllRow));

$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'create', 'name' => '非法权限角色', 'permissions' => ['not_a_perm' => 1],
], 'boss-token-1');
check('B5-05 未知权限 key 被后端拒绝', ($r['code'] ?? 0) === 400
    && in_array('not_a_perm', $r['unknownPermissions'] ?? [], true), json_encode($r, JSON_UNESCAPED_UNICODE));
foreach (['discount', 'gift', 'view_cost'] as $removedPerm) {
    $r = callAction($controller, 'actionBossRoleSave', [
        'action' => 'create', 'name' => '已移除权限-' . $removedPerm, 'permissions' => [$removedPerm => 1],
    ], 'boss-token-1');
    check('B5-05/P0-3 ' . $removedPerm . ' 已不在 allowlist', ($r['code'] ?? 0) === 400
        && in_array($removedPerm, $r['unknownPermissions'] ?? [], true), json_encode($r, JSON_UNESCAPED_UNICODE));
}

$customPerm = json_decode((string)dbScalar($pdo, 'SELECT permissions FROM tbl_roles WHERE id=:i', [':i' => $customRoleId]), true);
check('B5-05 权限按 allowlist 规范化为完整矩阵',
    is_array($customPerm) && count($customPerm) === count($catalog)
    && (int)$customPerm['open_order'] === 1 && (int)$customPerm['refund'] === 0, json_encode($customPerm));

$r = callAction($controller, 'actionBossStaffSave', [
    'name' => '测试员工', 'phone' => '13800000099', 'password' => 'pass123', 'role' => '测试经理', 'status' => '正常',
], 'boss-token-1');
check('B5-05 员工可分配最新角色', ($r['code'] ?? 0) === 200, json_encode($r, JSON_UNESCAPED_UNICODE));
$staffNo = (string)($r['data']['employeeNo'] ?? '');
$staffId = (int)($r['data']['id'] ?? 0);

// 本夹具是多门店库；登录必须带门店作用域（令牌），不能依赖默认店。
$r = callAction($controller, 'actionLogin', ['employeeNo' => $staffNo, 'password' => 'pass123'], 'boss-token-1');
check('B5-05 新角色员工可登录', !empty($r['success']) && (string)($r['role'] ?? '') === '测试经理', json_encode($r, JSON_UNESCAPED_UNICODE));

$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'update', 'id' => $customRoleId, 'name' => '测试经理改', 'permissions' => $customPerm,
], 'boss-token-1');
$staffRoleNow = (string)dbScalar($pdo, 'SELECT role FROM tbl_cashiers WHERE id=:i', [':i' => $staffId]);
check('B5-05 角色重命名同步员工列表', ($r['code'] ?? 0) === 200 && $staffRoleNow === '测试经理改', $staffRoleNow);

$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'copy', 'id' => $customRoleId, 'name' => '测试经理副本',
], 'boss-token-1');
check('B5-05 复制角色', ($r['code'] ?? 0) === 200 && (int)($r['data']['id'] ?? 0) > 0, json_encode($r, JSON_UNESCAPED_UNICODE));
$copyId = (int)($r['data']['id'] ?? 0);
$copyRow = dbOne($pdo, 'SELECT * FROM tbl_roles WHERE id=:i', [':i' => $copyId]);
check('B5-05 店长复制角色落为本店 shop', $copyRow && $copyRow['data_scope'] === 'shop' && (string)$copyRow['shop_code'] === $shop);

$r = callAction($controller, 'actionBossRoleDelete', ['id' => $copyId], 'boss-token-1');
check('B5-05 无员工角色可删除', ($r['code'] ?? 0) === 200);

$r = callAction($controller, 'actionBossRoleDelete', ['id' => $customRoleId], 'boss-token-1');
check('B5-05 有员工角色删除被拒绝', ($r['code'] ?? 0) === 400 && (int)($r['staffCount'] ?? 0) === 1, json_encode($r, JSON_UNESCAPED_UNICODE));

// ---- P0-2：店长不能改全局内置角色；老板可以 ----
$globalMgrId = (int)dbScalar($pdo, 'SELECT id FROM tbl_roles WHERE name=:n AND shop_code=\'\'', [':n' => '店长']);
$r = callAction($controller, 'actionBossRolePermSave', [
    'roleId' => $globalMgrId, 'role' => '店长', 'permissions' => array_fill_keys(array_keys($catalog), 0),
], 'boss-token-1');
check('B5-05/P0-2 店长不能修改全局内置角色', ($r['code'] ?? 0) === 403, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = callAction($controller, 'actionBossRolePermSave', [
    'roleId' => $globalMgrId, 'role' => '店长', 'permissions' => array_fill_keys(array_keys($catalog), 0),
], 'owner-token-1');
check('B5-05/P0-2 老板可修改全局内置角色', ($r['code'] ?? 0) === 200 && (int)$r['data']['checked'] === 0, json_encode($r, JSON_UNESCAPED_UNICODE));
callAction($controller, 'actionBossRolePermSave', [
    'roleId' => $globalMgrId, 'role' => '店长', 'permissions' => array_fill_keys(array_keys($catalog), 1),
], 'owner-token-1');

$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'update', 'id' => $globalMgrId, 'name' => '店长改', 'permissions' => $customPerm,
], 'boss-token-1');
check('B5-05/P0-2 店长不能重命名全局内置角色', ($r['code'] ?? 0) === 403, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = callAction($controller, 'actionBossRoleDelete', ['id' => $globalMgrId], 'boss-token-1');
check('B5-05/P0-2 店长不能删除全局内置角色', in_array(($r['code'] ?? 0), [400, 403], true), json_encode($r, JSON_UNESCAPED_UNICODE));

// ---- P0-2：跨门店角色不可见/不可改/不可删 ----
$bRoleId = (int)dbScalar($pdo, 'SELECT id FROM tbl_roles WHERE name=:n AND shop_code=:s', [':n' => 'B店经理', ':s' => $shopB]);
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'update', 'id' => $bRoleId, 'name' => 'B店经理改', 'permissions' => $customPerm,
], 'boss-token-1');
check('B5-05/P0-2 店长不能修改其他门店角色', ($r['code'] ?? 0) === 403, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = callAction($controller, 'actionBossRoleDelete', ['id' => $bRoleId], 'boss-token-1');
check('B5-05/P0-2 店长不能删除其他门店角色', ($r['code'] ?? 0) === 403, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'update', 'id' => $bRoleId, 'name' => 'B店经理改', 'permissions' => $customPerm,
], 'owner-token-1');
check('B5-05/P0-2 老板可跨店修改角色', ($r['code'] ?? 0) === 200, json_encode($r, JSON_UNESCAPED_UNICODE));

// 全局角色改名：只同步没有同名门店角色的员工
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'create', 'name' => '全局重命名旧', 'shopCode' => '', 'permissions' => ['open_order' => 1],
], 'owner-token-1');
$globalRenameId = (int)($r['data']['id'] ?? 0);
$addCashier('GX0090', '全局改名A', '13800000090', '全局重命名旧', 'global-rename-a', $shop);
$addCashier('GX0089', '全局改名B', '13800000089', '全局重命名旧', 'global-rename-b', $shopB);
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'update', 'id' => $globalRenameId, 'name' => '全局重命名新', 'permissions' => ['open_order' => 1],
], 'owner-token-1');
$renamedA = (string)dbScalar($pdo, 'SELECT role FROM tbl_cashiers WHERE employee_no=:n', [':n' => 'GX0090']);
$renamedB = (string)dbScalar($pdo, 'SELECT role FROM tbl_cashiers WHERE employee_no=:n', [':n' => 'GX0089']);
check('B5-05/P0-2 全局角色改名同步全部门店员工',
    ($r['code'] ?? 0) === 200 && $renamedA === '全局重命名新' && $renamedB === '全局重命名新',
    "A={$renamedA} B={$renamedB} resp=" . json_encode($r, JSON_UNESCAPED_UNICODE));

// ---- 两店可创建同名自定义角色 ----
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'create', 'name' => '同名经理', 'permissions' => ['open_order' => 1],
], 'boss-token-1');
check('B5-05/P0-2 A 店创建同名角色', ($r['code'] ?? 0) === 200);
$aSameId = (int)($r['data']['id'] ?? 0);
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'create', 'name' => '同名经理', 'permissions' => ['open_order' => 1],
], 'boss-b-token-1');
check('B5-05/P0-2 B 店创建同名角色', ($r['code'] ?? 0) === 200);
$bSameId = (int)($r['data']['id'] ?? 0);
$sameCount = (int)dbScalar($pdo, 'SELECT COUNT(*) FROM tbl_roles WHERE name=:n', [':n' => '同名经理']);
check('B5-05/P0-2 同名角色按门店各存一行', $sameCount === 2 && $aSameId > 0 && $bSameId > 0, "count={$sameCount}");

// ---- 店长只能分配本店角色 ----
$r = callAction($controller, 'actionBossStaffSave', [
    'name' => '越权分配员工', 'phone' => '13800000096', 'password' => 'pass123', 'role' => 'B店经理改', 'status' => '正常',
], 'boss-token-1');
check('B5-05/P0-2 店长不能分配其他门店角色', ($r['code'] ?? 0) === 400, json_encode($r, JSON_UNESCAPED_UNICODE));

// 收银端员工创建接口同样不能分配其他门店角色
$r = callAction($controller, 'actionStaffCreate', [
    'name' => '收银端越权员工', 'phone' => '13800000093', 'initPwd' => 'pass123', 'role' => 'B店经理改',
], 'boss-token-1');
check('B5-05/P0-2 staff-create 不能分配其他门店角色', !empty($r['success']) === false, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = callAction($controller, 'actionStaffCreate', [
    'name' => '收银端本店员工', 'phone' => '13800000092', 'initPwd' => 'pass123', 'role' => 'A店经理',
], 'boss-token-1');
check('B5-05/P0-2 staff-create 可分配本店角色', !empty($r['success']), json_encode($r, JSON_UNESCAPED_UNICODE));
$r = callAction($controller, 'actionBossStaffSave', [
    'name' => '本店分配员工', 'phone' => '13800000096', 'password' => 'pass123', 'role' => 'A店经理', 'status' => '正常',
], 'boss-token-1');
check('B5-05/P0-2 店长可分配本店角色', ($r['code'] ?? 0) === 200, json_encode($r, JSON_UNESCAPED_UNICODE));
$assignStaffId = (int)($r['data']['id'] ?? 0);

// ---- 删除统计范围 ----
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'create', 'name' => 'A有员工角色', 'permissions' => ['open_order' => 1],
], 'boss-token-1');
$aUsedRoleId = (int)($r['data']['id'] ?? 0);
callAction($controller, 'actionBossStaffSave', [
    'id' => $assignStaffId, 'name' => '本店分配员工', 'phone' => '13800000096', 'role' => 'A有员工角色', 'status' => '正常',
], 'boss-token-1');
$r = callAction($controller, 'actionBossRoleDelete', ['id' => $aUsedRoleId], 'boss-token-1');
check('B5-05/P0-2 店长删除角色只统计本店引用', ($r['code'] ?? 0) === 400 && (int)($r['staffCount'] ?? 0) === 1,
    json_encode($r, JSON_UNESCAPED_UNICODE));

// 全局角色：老板删除时统计全部门店
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'create', 'name' => '全局统计角色', 'shopCode' => '', 'permissions' => ['open_order' => 1],
], 'owner-token-1');
$globalRoleId = (int)($r['data']['id'] ?? 0);
$globalRoleShop = (string)dbScalar($pdo, 'SELECT shop_code FROM tbl_roles WHERE id=:i', [':i' => $globalRoleId]);
$addCashier('GX0095', '全局统计A', '13800000095', '全局统计角色', 'global-a-token', $shop);
$addCashier('GX0094', '全局统计B', '13800000094', '全局统计角色', 'global-b-token', $shopB);
$r = callAction($controller, 'actionBossRoleDelete', ['id' => $globalRoleId], 'owner-token-1');
check('B5-05/P0-2 老板删除全局角色统计全部门店', $globalRoleShop === ''
    && ($r['code'] ?? 0) === 400 && (int)($r['staffCount'] ?? 0) === 2,
    json_encode($r, JSON_UNESCAPED_UNICODE));

// ---- 清理：员工迁回收银员后删除测试角色 ----
callAction($controller, 'actionBossStaffSave', [
    'id' => $staffId, 'name' => '测试员工', 'phone' => '13800000099', 'role' => '收银员', 'status' => '正常',
], 'boss-token-1');
callAction($controller, 'actionBossStaffSave', [
    'id' => $assignStaffId, 'name' => '本店分配员工', 'phone' => '13800000096', 'role' => '收银员', 'status' => '正常',
], 'boss-token-1');
$r = callAction($controller, 'actionBossRoleDelete', ['id' => $customRoleId], 'boss-token-1');
check('B5-05 迁移员工后角色可删除', ($r['code'] ?? 0) === 200, json_encode($r, JSON_UNESCAPED_UNICODE));
callAction($controller, 'actionBossRoleDelete', ['id' => $aUsedRoleId], 'boss-token-1');

// ---- 内置角色保护（老板视角） ----
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'update', 'id' => $globalMgrId, 'name' => '店长改', 'permissions' => $customPerm,
], 'owner-token-1');
check('B5-05 内置角色不可重命名', ($r['code'] ?? 0) === 400, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = callAction($controller, 'actionBossRoleDelete', ['id' => $globalMgrId], 'owner-token-1');
check('B5-05 内置角色不可删除', ($r['code'] ?? 0) === 400, json_encode($r, JSON_UNESCAPED_UNICODE));

// =====================================================================
// M1-R2：全门店角色不可分配给普通员工
// =====================================================================
echo "\n== M1-R2 全门店角色分配提权链 ==\n";
$allScopeRole = '全店测试角色';
$allScopeRow = dbOne($pdo, "SELECT * FROM tbl_roles WHERE name=:n AND shop_code=''", [':n' => $allScopeRole]);
check('M1-R2 前置：老板已创建全局全门店角色',
    $allScopeRow && $allScopeRow['data_scope'] === 'all' && (string)$allScopeRow['shop_code'] === '',
    json_encode($allScopeRow, JSON_UNESCAPED_UNICODE));

$r = callAction($controller, 'actionBossStaffList', [], 'boss-token-1');
$staffListRoles = $r['data']['roles'] ?? [];
check('M1-R2 店长 boss-staff-list 不返回全门店角色', !in_array($allScopeRole, $staffListRoles, true),
    json_encode($staffListRoles, JSON_UNESCAPED_UNICODE));

$r = callAction($controller, 'actionRoleList', [], 'boss-token-1');
$cashierRoleNames = array_column($r['data']['roles'] ?? [], 'name');
check('M1-R2 收银端旧 role-list 不返回全门店角色', !in_array($allScopeRole, $cashierRoleNames, true),
    json_encode($cashierRoleNames, JSON_UNESCAPED_UNICODE));

$r = callAction($controller, 'actionBossStaffSave', [
    'name' => '越权All员工', 'phone' => '13800000088', 'password' => 'pass123',
    'role' => $allScopeRole, 'status' => 'active',
], 'boss-token-1');
check('M1-R2 店长 boss-staff-save 分配全门店角色被拒绝', ($r['code'] ?? 0) === 403,
    json_encode($r, JSON_UNESCAPED_UNICODE));

$r = callAction($controller, 'actionStaffCreate', [
    'name' => '越权All收银', 'phone' => '13800000087', 'initPwd' => 'pass123', 'role' => $allScopeRole,
], 'boss-token-1');
check('M1-R2 店长 staff-create 分配全门店角色被拒绝', empty($r['success']),
    json_encode($r, JSON_UNESCAPED_UNICODE));

// 老板把已有门店角色原地改 all → 拒绝
$aManagerId = (int)dbScalar($pdo, "SELECT id FROM tbl_roles WHERE name='A店经理' AND shop_code=:s", [':s' => $shop]);
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'update', 'id' => $aManagerId, 'name' => 'A店经理', 'dataScope' => 'all',
    'permissions' => ['open_order' => 1],
], 'owner-token-1');
$aManagerRow = dbOne($pdo, 'SELECT data_scope, shop_code FROM tbl_roles WHERE id=:i', [':i' => $aManagerId]);
check('M1-R2 门店角色不能原地改为全门店', ($r['code'] ?? 0) === 400
    && $aManagerRow && $aManagerRow['data_scope'] === 'shop', json_encode($r, JSON_UNESCAPED_UNICODE));

// 数据库层拒绝非法组合
$constraintOk = false;
try {
    $pdo->exec("INSERT INTO tbl_roles (`name`, shop_code, is_system, permissions, data_scope, pos_visible, sort_order)
                VALUES ('M1R2-DB-Illegal', 'SH-X', 0, '{}', 'all', 1, 999)");
} catch (Throwable $e) {
    $constraintOk = true;
}
check('M1-R2 数据库 CHECK 拒绝 shop_code<>"" 且 data_scope=all', $constraintOk);

// 老板 owner-only 分配路径：普通创建员工 → 显式确认分配全门店角色
$r = callAction($controller, 'actionBossStaffSave', [
    'name' => 'OwnerAll', 'phone' => '13800000086', 'password' => 'pass123',
    'role' => '收银员', 'status' => 'active',
], 'owner-token-1');
check('M1-R2 老板先用普通角色创建员工', ($r['code'] ?? 0) === 200, json_encode($r, JSON_UNESCAPED_UNICODE));
$ownerTargetId = (int)($r['data']['id'] ?? 0);
$ownerTargetNo = (string)($r['data']['employeeNo'] ?? '');

$r = callAction($controller, 'actionBossStaffAssignOwnerRole', [
    'id' => $ownerTargetId, 'role' => $allScopeRole,
], 'owner-token-1');
check('M1-R2 owner-only 分配缺少显式确认被拒绝', ($r['code'] ?? 0) === 400, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = callAction($controller, 'actionBossStaffAssignOwnerRole', [
    'id' => $ownerTargetId, 'role' => $allScopeRole, 'confirm' => 'ASSIGN_ALL_SCOPE_ROLE',
], 'boss-token-1');
check('M1-R2 店长调用 owner-only 分配被拒绝', ($r['code'] ?? 0) === 403, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = callAction($controller, 'actionBossStaffAssignOwnerRole', [
    'id' => $ownerTargetId, 'role' => $allScopeRole, 'confirm' => 'ASSIGN_ALL_SCOPE_ROLE',
], 'owner-token-1');
$targetRoleNow = (string)dbScalar($pdo, 'SELECT role FROM tbl_cashiers WHERE id=:i', [':i' => $ownerTargetId]);
check('M1-R2 老板 owner-only 分配成功', ($r['code'] ?? 0) === 200 && $targetRoleNow === $allScopeRole,
    json_encode($r, JSON_UNESCAPED_UNICODE));

// 老板编辑该员工资料（角色未变化）不被锁死
$r = callAction($controller, 'actionBossStaffSave', [
    'id' => $ownerTargetId, 'name' => 'OwnerAll2', 'phone' => '13800000086',
    'role' => $allScopeRole, 'status' => 'active',
], 'owner-token-1');
check('M1-R2 老板可保留既有全门店角色编辑员工', ($r['code'] ?? 0) === 200, json_encode($r, JSON_UNESCAPED_UNICODE));

// 全门店角色登录后实际全放行
$r = callAction($controller, 'actionLogin', ['employeeNo' => $ownerTargetNo, 'password' => 'pass123'], 'owner-token-1');
$ownerTargetToken = (string)($r['token'] ?? '');
check('M1-R2 全门店角色员工可登录', !empty($r['success']) && $ownerTargetToken !== '',
    json_encode($r, JSON_UNESCAPED_UNICODE));
Yii::$app->request->headers->set('Authorization', 'Bearer ' . $ownerTargetToken);
$res = Yii::$app->response;
$res->statusCode = 200;
check('M1-R2 owner-only 分配后全门店权限生效',
    $controller->checkRoutePermission('pos-order-refund') === true);

// =====================================================================
// M1-R3：全门店角色与门店角色同名冲突（fail closed）
// =====================================================================
echo "\n== M1-R3 全门店角色同名冲突 ==\n";

// 1) 无同名冲突时 owner-only 仍成功（Shop B 无同名门店角色）
$r = callAction($controller, 'actionBossStaffSave', [
    'name' => 'M1R3BStaff', 'phone' => '13800000083', 'password' => 'pass123',
    'role' => '收银员', 'status' => 'active',
], 'boss-b-token-1');
$m1r3BStaffId = (int)($r['data']['id'] ?? 0);
$r = callAction($controller, 'actionBossStaffAssignOwnerRole', [
    'id' => $m1r3BStaffId, 'role' => $allScopeRole, 'confirm' => 'ASSIGN_ALL_SCOPE_ROLE',
], 'owner-token-1');
$m1r3BRole = (string)dbScalar($pdo, 'SELECT role FROM tbl_cashiers WHERE id=:i', [':i' => $m1r3BStaffId]);
check('M1-R3 无同名冲突时 owner-only 分配成功', ($r['code'] ?? 0) === 200 && $m1r3BRole === $allScopeRole,
    json_encode($r, JSON_UNESCAPED_UNICODE));

// 2) 构造历史冲突：全局 all 角色 + 同门店同名 shop 角色
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'create', 'name' => 'M1R3Conflict', 'dataScope' => 'all',
    'permissions' => ['open_order' => 1],
], 'owner-token-1');
check('M1-R3 创建全局 all 角色（无冲突）', ($r['code'] ?? 0) === 200);
$r = callAction($controller, 'actionBossStaffSave', [
    'name' => 'M1R3Target', 'phone' => '13800000082', 'password' => 'pass123',
    'role' => '收银员', 'status' => 'active',
], 'boss-token-1');
$m1r3TargetId = (int)($r['data']['id'] ?? 0);
// 直接写库模拟历史冲突（新接口已不允许创建该组合）
$pdo->prepare("INSERT INTO tbl_roles (`name`, shop_code, is_system, permissions, data_scope, pos_visible, sort_order)
               VALUES ('M1R3Conflict', :s, 0, '{}', 'shop', 1, 500)")
    ->execute([':s' => $shop]);
$beforeRole = (string)dbScalar($pdo, 'SELECT role FROM tbl_cashiers WHERE id=:i', [':i' => $m1r3TargetId]);
$beforeToken = (string)dbScalar($pdo, 'SELECT token FROM tbl_cashiers WHERE id=:i', [':i' => $m1r3TargetId]);
$beforeStatus = (string)dbScalar($pdo, 'SELECT status FROM tbl_cashiers WHERE id=:i', [':i' => $m1r3TargetId]);
$r = callAction($controller, 'actionBossStaffAssignOwnerRole', [
    'id' => $m1r3TargetId, 'role' => 'M1R3Conflict', 'confirm' => 'ASSIGN_ALL_SCOPE_ROLE',
], 'owner-token-1');
$afterRole = (string)dbScalar($pdo, 'SELECT role FROM tbl_cashiers WHERE id=:i', [':i' => $m1r3TargetId]);
$afterToken = (string)dbScalar($pdo, 'SELECT token FROM tbl_cashiers WHERE id=:i', [':i' => $m1r3TargetId]);
$afterStatus = (string)dbScalar($pdo, 'SELECT status FROM tbl_cashiers WHERE id=:i', [':i' => $m1r3TargetId]);
check('M1-R3 历史同名冲突时 owner-only 分配 fail closed（409）',
    ($r['code'] ?? 0) === 409 && $afterRole === $beforeRole && $afterToken === $beforeToken && $afterStatus === $beforeStatus,
    json_encode($r, JSON_UNESCAPED_UNICODE) . " role={$afterRole}");
$pdo->prepare("DELETE FROM tbl_roles WHERE name='M1R3Conflict' AND shop_code=:s")->execute([':s' => $shop]);

// 3) 店长调用 owner-only 仍 403
$r = callAction($controller, 'actionBossStaffAssignOwnerRole', [
    'id' => $m1r3TargetId, 'role' => $allScopeRole, 'confirm' => 'ASSIGN_ALL_SCOPE_ROLE',
], 'boss-token-1');
check('M1-R3 店长调用 owner-only 仍 403', ($r['code'] ?? 0) === 403, json_encode($r, JSON_UNESCAPED_UNICODE));

// 4) 新建全局 all 角色时，任一门店已有同名角色 → 拒绝
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'create', 'name' => 'M1R3ShopName', 'permissions' => ['open_order' => 1],
], 'boss-token-1');
check('M1-R3 先创建门店角色 M1R3ShopName', ($r['code'] ?? 0) === 200);
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'create', 'name' => 'M1R3ShopName', 'dataScope' => 'all',
    'permissions' => ['open_order' => 1],
], 'owner-token-1');
check('M1-R3 新建全门店角色拒绝与门店角色重名', ($r['code'] ?? 0) === 400, json_encode($r, JSON_UNESCAPED_UNICODE));

// 5) 新建门店角色时，已有同名全门店角色 → 拒绝
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'create', 'name' => $allScopeRole, 'permissions' => ['open_order' => 1],
], 'boss-token-1');
check('M1-R3 新建门店角色拒绝与全门店角色重名', ($r['code'] ?? 0) === 400, json_encode($r, JSON_UNESCAPED_UNICODE));

// 6) 复制角色不能绕过冲突检查
$aManagerId = (int)dbScalar($pdo, "SELECT id FROM tbl_roles WHERE name='A店经理' AND shop_code=:s", [':s' => $shop]);
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'copy', 'id' => $aManagerId, 'name' => $allScopeRole,
], 'boss-token-1');
check('M1-R3 复制角色拒绝生成全门店同名冲突', ($r['code'] ?? 0) === 400, json_encode($r, JSON_UNESCAPED_UNICODE));

// 7) 重命名门店角色不能产生与全门店角色同名
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'create', 'name' => 'M1R3Rename', 'permissions' => ['open_order' => 1],
], 'boss-token-1');
$m1r3RenameId = (int)($r['data']['id'] ?? 0);
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'update', 'id' => $m1r3RenameId, 'name' => $allScopeRole,
    'permissions' => ['open_order' => 1],
], 'boss-token-1');
$m1r3RenameNow = (string)dbScalar($pdo, 'SELECT name FROM tbl_roles WHERE id=:i', [':i' => $m1r3RenameId]);
check('M1-R3 重命名门店角色拒绝与全门店角色同名',
    ($r['code'] ?? 0) === 400 && $m1r3RenameNow === 'M1R3Rename', json_encode($r, JSON_UNESCAPED_UNICODE));

// 8) 收银端旧 role-save 两个入口同样覆盖
$r = callAction($controller, 'actionRoleSave', [
    'name' => $allScopeRole, 'permissions' => ['open_order' => 1], 'dataScope' => 'shop',
], 'boss-token-1');
check('M1-R3 旧 role-save 新建门店角色拒绝与全门店角色同名', empty($r['success']),
    json_encode($r, JSON_UNESCAPED_UNICODE));
$r = callAction($controller, 'actionRoleSave', [
    'id' => $m1r3RenameId, 'name' => $allScopeRole, 'permissions' => ['open_order' => 1],
], 'boss-token-1');
check('M1-R3 旧 role-save 重命名拒绝与全门店角色同名', empty($r['success']),
    json_encode($r, JSON_UNESCAPED_UNICODE));
$r = callAction($controller, 'actionRoleSave', [
    'name' => 'M1R3ShopName', 'permissions' => ['open_order' => 1], 'dataScope' => 'all',
], 'owner-token-1');
check('M1-R3 旧 role-save 新建全门店角色拒绝与门店角色同名', empty($r['success']),
    json_encode($r, JSON_UNESCAPED_UNICODE));

// 9) 两个门店之间同名本店角色仍允许
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'create', 'name' => 'M1R3Same', 'permissions' => ['open_order' => 1],
], 'boss-token-1');
$sameA = ($r['code'] ?? 0) === 200;
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'create', 'name' => 'M1R3Same', 'permissions' => ['open_order' => 1],
], 'boss-b-token-1');
$sameB = ($r['code'] ?? 0) === 200;
check('M1-R3 两个门店同名本店角色仍允许', $sameA && $sameB);

// =====================================================================
// M1-R4：禁止既有 non-all 角色原地升级为 all；冲突检查 + 写入串行化
// =====================================================================
echo "\n== M1-R4 原地升级与角色写锁 ==\n";

// 1) 全局普通角色 + 门店同名角色
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'create', 'name' => 'M1R4Global', 'shopCode' => '',
    'permissions' => ['open_order' => 1],
], 'owner-token-1');
$m1r4GlobalId = (int)($r['data']['id'] ?? 0);
$m1r4GlobalRow = dbOne($pdo, 'SELECT id, data_scope, shop_code FROM tbl_roles WHERE id=:i', [':i' => $m1r4GlobalId]);
check('M1-R4 前置：创建全局普通角色',
    ($r['code'] ?? 0) === 200 && $m1r4GlobalRow && $m1r4GlobalRow['data_scope'] === 'shop'
    && (string)$m1r4GlobalRow['shop_code'] === '', json_encode($m1r4GlobalRow));

$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'create', 'name' => 'M1R4Global', 'permissions' => ['open_order' => 1],
], 'boss-b-token-1');
check('M1-R4 前置：B店创建同名普通角色', ($r['code'] ?? 0) === 200, json_encode($r, JSON_UNESCAPED_UNICODE));

$r = callAction($controller, 'actionBossStaffSave', [
    'name' => 'M1R4BStaff', 'phone' => '13800000079', 'password' => 'pass123',
    'role' => 'M1R4Global', 'status' => 'active',
], 'boss-b-token-1');
$m1r4BStaffId = (int)($r['data']['id'] ?? 0);
$m1r4BeforeRole = (string)dbScalar($pdo, 'SELECT role FROM tbl_cashiers WHERE id=:i', [':i' => $m1r4BStaffId]);
check('M1-R4 前置：B店员工引用全局普通角色', ($r['code'] ?? 0) === 200 && $m1r4BeforeRole === 'M1R4Global',
    json_encode($r, JSON_UNESCAPED_UNICODE));

// 2) boss-role-save 名称不变、范围改 all → 拒绝，数据与员工引用不变
$beforePerm = (string)dbScalar($pdo, 'SELECT permissions FROM tbl_roles WHERE id=:i', [':i' => $m1r4GlobalId]);
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'update', 'id' => $m1r4GlobalId, 'name' => 'M1R4Global', 'dataScope' => 'all',
    'permissions' => ['open_order' => 1],
], 'owner-token-1');
$m1r4After = dbOne($pdo, 'SELECT data_scope, permissions FROM tbl_roles WHERE id=:i', [':i' => $m1r4GlobalId]);
$m1r4AfterRole = (string)dbScalar($pdo, 'SELECT role FROM tbl_cashiers WHERE id=:i', [':i' => $m1r4BStaffId]);
check('M1-R4 boss-role-save 既有全局普通角色原地升级 all 被拒绝',
    ($r['code'] ?? 0) === 400 && $m1r4After && $m1r4After['data_scope'] === 'shop'
    && $m1r4AfterRole === $m1r4BeforeRole && (string)$m1r4After['permissions'] === $beforePerm,
    json_encode($r, JSON_UNESCAPED_UNICODE));

// 3) 旧 role-save 同样拒绝
$r = callAction($controller, 'actionRoleSave', [
    'id' => $m1r4GlobalId, 'name' => 'M1R4Global', 'dataScope' => 'all',
    'permissions' => ['open_order' => 1],
], 'owner-token-1');
$m1r4After2 = dbOne($pdo, 'SELECT data_scope, permissions FROM tbl_roles WHERE id=:i', [':i' => $m1r4GlobalId]);
$m1r4AfterRole2 = (string)dbScalar($pdo, 'SELECT role FROM tbl_cashiers WHERE id=:i', [':i' => $m1r4BStaffId]);
check('M1-R4 旧 role-save 既有全局普通角色原地升级 all 被拒绝',
    empty($r['success']) && $m1r4After2 && $m1r4After2['data_scope'] === 'shop'
    && $m1r4AfterRole2 === $m1r4BeforeRole, json_encode($r, JSON_UNESCAPED_UNICODE));

// 4) 没有同名门店角色时也必须拒绝原地升级（推荐策略）
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'create', 'name' => 'M1R4Global2', 'shopCode' => '',
    'permissions' => ['open_order' => 1],
], 'owner-token-1');
$m1r4Global2Id = (int)($r['data']['id'] ?? 0);
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'update', 'id' => $m1r4Global2Id, 'name' => 'M1R4Global2', 'dataScope' => 'all',
    'permissions' => ['open_order' => 1],
], 'owner-token-1');
$m1r4Global2Scope = (string)dbScalar($pdo, 'SELECT data_scope FROM tbl_roles WHERE id=:i', [':i' => $m1r4Global2Id]);
check('M1-R4 无同名门店角色时也拒绝原地升级',
    ($r['code'] ?? 0) === 400 && $m1r4Global2Scope === 'shop', json_encode($r, JSON_UNESCAPED_UNICODE));

// 5) 新建独立全门店角色 + owner-only 分配仍成功
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'create', 'name' => 'M1R4NewAll', 'dataScope' => 'all',
    'permissions' => ['open_order' => 1],
], 'owner-token-1');
$m1r4NewAllId = (int)($r['data']['id'] ?? 0);
check('M1-R4 可新建独立全门店角色',
    ($r['code'] ?? 0) === 200 && $m1r4NewAllId > 0, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = callAction($controller, 'actionBossStaffAssignOwnerRole', [
    'id' => $m1r4BStaffId, 'role' => 'M1R4NewAll', 'confirm' => 'ASSIGN_ALL_SCOPE_ROLE',
], 'owner-token-1');
$m1r4Assigned = (string)dbScalar($pdo, 'SELECT role FROM tbl_cashiers WHERE id=:i', [':i' => $m1r4BStaffId]);
check('M1-R4 新建独立全门店角色 owner-only 分配成功',
    ($r['code'] ?? 0) === 200 && $m1r4Assigned === 'M1R4NewAll', json_encode($r, JSON_UNESCAPED_UNICODE));

// 6) P2：角色写锁跨连接互斥
$lockName = $controller->testRoleLockName();
$lock = $controller->testAcquireRoleLock(1);
check('M1-R4 角色写锁获取成功', $lockName !== '' && $lock !== '', "name={$lockName}");
$p2 = pdoBase($dsnBase, $user, $pass, TEST_DB);
$st = $p2->prepare('SELECT GET_LOCK(:n, 0)');
$st->execute([':n' => $lockName]);
$otherGot = (string)$st->fetchColumn();
$st->closeCursor();
check('M1-R4 第二连接不能同时获取同名角色锁', $otherGot === '0', "other={$otherGot}");
$controller->testReleaseRoleLock($lock);
$st = $p2->prepare('SELECT GET_LOCK(:n, 0)');
$st->execute([':n' => $lockName]);
$otherAfter = (string)$st->fetchColumn();
$st->closeCursor();
check('M1-R4 释放后第二连接可获取角色锁', $otherAfter === '1', "other={$otherAfter}");
$p2->prepare('SELECT RELEASE_LOCK(:n)')->execute([':n' => $lockName]);

// ---------- 权限关闭后 API 403 ----------
$seedRole('受限角色', 0, permJson([], []), 'shop', 1, 'M1 权限测试', 90);
$addCashier('GX0098', '受限员工', '13800000098', '受限角色', 'limited-token-1');
Yii::$app->request->headers->set('Authorization', 'Bearer limited-token-1');
$res = Yii::$app->response;
$res->statusCode = 200;
$ok = $controller->checkRoutePermission('pos-order-refund');
check('B5-05 权限关闭后退款 API 返回 403', $ok === false && (int)$res->statusCode === 403,
    'ok=' . var_export($ok, true) . ' status=' . $res->statusCode);
$res->statusCode = 200;
$ok = $controller->checkRoutePermission('table-open');
check('B5-05 权限关闭后开台 API 返回 403', $ok === false && (int)$res->statusCode === 403,
    'ok=' . var_export($ok, true) . ' status=' . $res->statusCode);

// 打开 refund 权限后放行
$pdo->prepare('UPDATE tbl_roles SET permissions=:p WHERE name=:n')
    ->execute([':p' => permJson(['refund'], []), ':n' => '受限角色']);
$res->statusCode = 200;
$ok = $controller->checkRoutePermission('pos-order-refund');
check('B5-05 权限打开后 API 放行', $ok === true && (int)$res->statusCode === 200, 'status=' . $res->statusCode);

// 旧角色未配置 key → 兼容放行
$seedRole('老角色', 0, '{}', 'shop', 1, '未配置新权限键', 91);
$addCashier('GX0097', '老员工', '13800000097', '老角色', 'legacy-token-1');
Yii::$app->request->headers->set('Authorization', 'Bearer legacy-token-1');
$res->statusCode = 200;
check('B5-05 旧角色未配置 key 兼容放行', $controller->checkRoutePermission('pos-order-refund') === true);

// 店长权限全关时退款被拒绝
Yii::$app->request->headers->set('Authorization', 'Bearer boss-token-1');
$pdo->prepare("UPDATE tbl_roles SET permissions=:p WHERE name=:n AND shop_code=''")
    ->execute([':p' => permJson([], []), ':n' => '店长']);
$res->statusCode = 200;
check('B5-05 店长权限全关时退款被拒绝',
    $controller->checkRoutePermission('pos-order-refund') === false && (int)$res->statusCode === 403);

// 老板全门店权限绕过（权限矩阵为空也放行）
$pdo->prepare("UPDATE tbl_roles SET permissions='[]' WHERE name=:n AND shop_code=''")->execute([':n' => '老板']);
Yii::$app->request->headers->set('Authorization', 'Bearer owner-token-1');
$res->statusCode = 200;
check('B5-05/P1 老板角色实际全放行', $controller->checkRoutePermission('pos-order-refund') === true
    && (int)$res->statusCode === 200);

// 全局旧角色（shop_code=''）对门店员工继续生效：收银员 refund=1
Yii::$app->request->headers->set('Authorization', 'Bearer clerk-token-1');
$res->statusCode = 200;
check('B5-05/P0-2 旧全局角色员工登录后权限兼容', $controller->checkRoutePermission('pos-order-refund') === true,
    'status=' . $res->statusCode);
$r = callAction($controller, 'actionLogin', ['employeeNo' => 'GX0002', 'password' => 'pass123'], 'clerk-token-1');
check('B5-05/P0-2 旧全局角色员工可登录', !empty($r['success']) && (string)($r['role'] ?? '') === '收银员',
    json_encode($r, JSON_UNESCAPED_UNICODE));

// 门店同名角色覆盖全局模板：B 店创建同名「收银员」，refund=0，权限解析必须优先本店
$r = callAction($controller, 'actionBossRoleSave', [
    'action' => 'create', 'name' => '收银员', 'permissions' => ['open_order' => 1, 'checkout' => 1, 'refund' => 0],
], 'boss-b-token-1');
check('B5-05/P0-2 门店同名角色可创建', ($r['code'] ?? 0) === 200, json_encode($r, JSON_UNESCAPED_UNICODE));
$addCashier('GX0091', 'B店同名收银', '13800000091', '收银员', 'shop-b-clerk-token', $shopB);
Yii::$app->request->headers->set('Authorization', 'Bearer shop-b-clerk-token');
$res->statusCode = 200;
check('B5-05/P0-2 门店同名角色权限优先于全局模板',
    $controller->checkRoutePermission('pos-order-refund') === false && (int)$res->statusCode === 403,
    'status=' . $res->statusCode);

// 旧 role-save 接口：店长 dataScope=all 同样强制 shop
$r = callAction($controller, 'actionRoleSave', [
    'name' => '旧接口角色', 'permissions' => ['open_order' => 1], 'dataScope' => 'all',
], 'boss-token-1');
$legacyRole = dbOne($pdo, 'SELECT * FROM tbl_roles WHERE name=:n AND shop_code=:s', [':n' => '旧接口角色', ':s' => $shop]);
check('B5-05/P0-1 旧 role-save 店长 dataScope 强制 shop',
    ($r['success'] ?? false) && $legacyRole && $legacyRole['data_scope'] === 'shop', json_encode($legacyRole));
if ($legacyRole) callAction($controller, 'actionRoleDelete', ['id' => (int)$legacyRole['id']], 'boss-token-1');

// 旧 role-list 不再返回已移除的权限 key
$r = callAction($controller, 'actionRoleList', [], 'owner-token-1');
$permKeys = array_column($r['data']['perms'] ?? [], 'permKey');
check('B5-05/P0-3 旧 role-list 过滤 discount/gift/view_cost',
    !in_array('discount', $permKeys, true) && !in_array('gift', $permKeys, true)
    && !in_array('view_cost', $permKeys, true), json_encode($permKeys));

Yii::$app->request->headers->remove('Authorization');
$res->statusCode = 200;
check('B5-05 无令牌设备级请求不套用角色权限', $controller->checkRoutePermission('pos-order-refund') === true);

// 恢复
$pdo->prepare("UPDATE tbl_roles SET permissions=:p WHERE name=:n AND shop_code=''")
    ->execute([':p' => permJson($allOn), ':n' => '店长']);

// =====================================================================
echo "\n" . ($failCount === 0 ? 'B5_M1_TESTS_PASS' : "B5_M1_TESTS_FAIL failures={$failCount}") .
    " pass={$passCount} fail={$failCount}\n";
exit($failCount === 0 ? 0 : 1);
