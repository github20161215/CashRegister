<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$dsn = getenv('LICENSE_TEST_DSN') ?: '';
$user = getenv('LICENSE_TEST_USER') ?: '';
$pass = getenv('LICENSE_TEST_PASS') ?: '';
if ($dsn === '') {
    fwrite(STDERR, "LICENSE_TEST_DSN is required\n");
    exit(2);
}

defined('YII_DEBUG') or define('YII_DEBUG', false);
defined('YII_ENV') or define('YII_ENV', 'test');
require $root . '/backend-interface-yii2.0.55/vendor/autoload.php';
require $root . '/backend-interface-yii2.0.55/vendor/yiisoft/yii2/Yii.php';

$config = require $root . '/backend-interface-yii2.0.55/config/web.php';
$config['components']['db'] = [
    'class' => \yii\db\Connection::class,
    'dsn' => $dsn,
    'username' => $user,
    'password' => $pass,
    'charset' => 'utf8mb4',
];
new \yii\web\Application($config);

use app\controllers\TblgoodsController;

$pdo = Yii::$app->db->getMasterPdo();
$shop = 'S-I18N';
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

function requestJson(array $body): void
{
    Yii::$app->request->setRawBody(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

$whereByTable = [
    'tbl_goods_spec_item' => 'group_id IN (SELECT id FROM tbl_goods_spec_group WHERE shop_code=:shop)',
    'tbl_addon_item' => 'group_id IN (SELECT id FROM tbl_addon_group WHERE shop_code=:shop)',
    'tbl_combo_items' => 'group_id IN (SELECT id FROM tbl_combo_groups WHERE combo_id IN (SELECT id FROM tbl_combos WHERE shop_code=:shop))',
    'tbl_combo_groups' => 'combo_id IN (SELECT id FROM tbl_combos WHERE shop_code=:shop)',
];
foreach ([
    'tbl_i18n_translations', 'tbl_product_spec_group', 'tbl_product_addon_group',
    'tbl_goods_spec_item', 'tbl_goods_spec_group', 'tbl_addon_item', 'tbl_addon_group',
    'tbl_combo_items', 'tbl_combo_groups', 'tbl_combos', 'tbl_products', 'tbl_stalls',
] as $table) {
    $where = $whereByTable[$table] ?? 'shop_code=:shop';
    $st = $pdo->prepare("DELETE FROM `{$table}` WHERE " . $where);
    $st->execute([':shop' => $shop]);
}
$pdo->prepare('DELETE FROM tbl_device_binds WHERE machine_code=:machine')->execute([':machine' => 'I18NMACHINE']);
$pdo->prepare('DELETE FROM tbl_cashiers WHERE employee_no=:employee')->execute([':employee' => 'I18N-OWNER']);

$pdo->prepare(
    "INSERT INTO tbl_products (shop_code,code,name,category,price,soldout,use_stock,price_mode)
     VALUES (:shop,'I18N-P1','宫保鸡丁','热菜',38,0,0,'unit')"
)->execute([':shop' => $shop]);
$productId = (int)$pdo->lastInsertId();

$pdo->prepare("INSERT INTO tbl_goods_spec_group (shop_code,name,type,required,sort,status) VALUES (:shop,'辣度',1,1,0,1)")
    ->execute([':shop' => $shop]);
$specGroupId = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO tbl_goods_spec_item (group_id,name,is_default,price_diff,sort,status) VALUES (:group,'中辣',1,0,0,1)")
    ->execute([':group' => $specGroupId]);
$specItemId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO tbl_product_spec_group (shop_code,product_id,group_id,sort) VALUES (:shop,:product,:group,0)')
    ->execute([':shop' => $shop, ':product' => $productId, ':group' => $specGroupId]);

$pdo->prepare("INSERT INTO tbl_addon_group (shop_code,name,multi,required,sort,status) VALUES (:shop,'加料',1,0,0,1)")
    ->execute([':shop' => $shop]);
$addonGroupId = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO tbl_addon_item (group_id,name,price,sort,status) VALUES (:group,'加蛋',2,0,1)")
    ->execute([':group' => $addonGroupId]);
$addonItemId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO tbl_product_addon_group (shop_code,product_id,group_id,sort) VALUES (:shop,:product,:group,0)')
    ->execute([':shop' => $shop, ':product' => $productId, ':group' => $addonGroupId]);

$pdo->prepare("INSERT INTO tbl_combos (shop_code,name,price,status,sort) VALUES (:shop,'双人餐',88,'在用',0)")
    ->execute([':shop' => $shop]);
$comboId = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO tbl_combo_groups (combo_id,name,pick_count,required,sort) VALUES (:combo,'主菜',1,1,0)")
    ->execute([':combo' => $comboId]);
$comboGroupId = (int)$pdo->lastInsertId();
$pdo->prepare(
    'INSERT INTO tbl_combo_items (group_id,product_id,product_name,product_price,extra_price,sort)
     VALUES (:group,:product,:name,38,0,0)'
)->execute([':group' => $comboGroupId, ':product' => $productId, ':name' => '宫保鸡丁']);

$pdo->prepare("INSERT INTO tbl_stalls (shop_code,name,code,status) VALUES (:shop,'热菜档','I18N-A','营业中')")
    ->execute([':shop' => $shop]);
$stallId = (int)$pdo->lastInsertId();

$pdo->prepare(
    "INSERT INTO tbl_cashiers
     (employee_no,name,password_hash,role,shop_code,status,token,token_expires_at)
     VALUES ('I18N-OWNER','翻译店长','x','店长',:shop,'正常','i18n-owner-token',:expires)"
)->execute([':shop' => $shop, ':expires' => date('Y-m-d H:i:s', time() + 3600)]);
$pdo->prepare(
    "INSERT INTO tbl_device_binds (machine_code,shop_code,terminal_no,bound_at,status,created_at)
     VALUES ('I18NMACHINE',:shop,'01',:now,'正常',:now)"
)->execute([':shop' => $shop, ':now' => date('Y-m-d H:i:s')]);

Yii::$app->request->headers->set('Authorization', 'Bearer i18n-owner-token');
$controller = new TblgoodsController('tblgoods', Yii::$app);

requestJson([
    'items' => [
        ['entityType' => 'product', 'entityId' => $productId, 'field' => 'name', 'locale' => 'en-US', 'value' => 'Kung Pao Chicken'],
        ['entityType' => 'product', 'entityId' => $productId, 'field' => 'category', 'locale' => 'en-US', 'value' => 'Hot Dishes'],
        ['entityType' => 'spec_group', 'entityId' => $specGroupId, 'field' => 'name', 'locale' => 'en-US', 'value' => 'Spice Level'],
        ['entityType' => 'spec_item', 'entityId' => $specItemId, 'field' => 'name', 'locale' => 'en-US', 'value' => 'Medium'],
        ['entityType' => 'addon_group', 'entityId' => $addonGroupId, 'field' => 'name', 'locale' => 'en-US', 'value' => 'Add-ons'],
        ['entityType' => 'addon_item', 'entityId' => $addonItemId, 'field' => 'name', 'locale' => 'en-US', 'value' => 'Extra Egg'],
        ['entityType' => 'combo', 'entityId' => $comboId, 'field' => 'name', 'locale' => 'en-US', 'value' => 'Meal for Two'],
        ['entityType' => 'combo_group', 'entityId' => $comboGroupId, 'field' => 'name', 'locale' => 'en-US', 'value' => 'Main Course'],
        ['entityType' => 'stall', 'entityId' => $stallId, 'field' => 'name', 'locale' => 'en-US', 'value' => 'Hot Kitchen'],
    ],
]);
$saved = $controller->actionBossI18nSave();
check('业务翻译：批量保存', ($saved['code'] ?? 0) === 200 && (int)($saved['data']['saved'] ?? 0) === 9);

requestJson([]);
Yii::$app->request->headers->set('X-Machine-Code', 'I18N-MACHINE');
Yii::$app->request->headers->set('X-Locale', 'en');
$menu = $controller->actionPosMenu();
$product = $menu['data'][0] ?? [];
$spec = $product['specGroups'][0] ?? [];
$addon = $product['addonGroups'][0] ?? [];
$combo = $menu['combos'][0] ?? [];
check(
    '菜单：菜品与分类按 en-US 下发',
    ($menu['locale'] ?? '') === 'en-US'
        && ($product['name'] ?? '') === 'Kung Pao Chicken'
        && ($product['category'] ?? '') === 'Hot Dishes',
    json_encode($product, JSON_UNESCAPED_UNICODE)
);
check(
    '菜单：规格和加料翻译生效',
    ($spec['name'] ?? '') === 'Spice Level'
        && ($spec['items'][0]['name'] ?? '') === 'Medium'
        && ($addon['name'] ?? '') === 'Add-ons'
        && ($addon['items'][0]['name'] ?? '') === 'Extra Egg',
    json_encode(['spec' => $spec, 'addon' => $addon], JSON_UNESCAPED_UNICODE)
);
check(
    '菜单：套餐和分组翻译生效',
    ($combo['name'] ?? '') === 'Meal for Two'
        && ($combo['groups'][0]['name'] ?? '') === 'Main Course'
        && ($combo['groups'][0]['items'][0]['name'] ?? '') === 'Kung Pao Chicken',
    json_encode($combo, JSON_UNESCAPED_UNICODE)
);

requestJson(['entityType' => 'stall', 'locale' => 'en-US', 'entityIds' => [$stallId]]);
$matrix = $controller->actionBossI18nMatrix();
check(
    '翻译矩阵：档口译文可回读',
    ($matrix['data']['items'][0]['fields'][0]['translation'] ?? '') === 'Hot Kitchen'
);

$pdo->exec("DELETE FROM tbl_products WHERE shop_code='S-OTHER' AND code='OTHER-1'");
$pdo->prepare(
    "INSERT INTO tbl_products (shop_code,code,name,category,price,soldout,use_stock,price_mode)
     VALUES ('S-OTHER','OTHER-1','Other Shop','Other',1,0,0,'unit')"
)->execute();
$otherId = (int)$pdo->lastInsertId();
requestJson(['items' => [[
    'entityType' => 'product', 'entityId' => $otherId, 'field' => 'name',
    'locale' => 'en-US', 'value' => 'Cross Shop',
]]]);
$crossShop = $controller->actionBossI18nSave();
check(
    '业务翻译：跨店对象拒绝写入',
    ($crossShop['code'] ?? 0) === 400 && ($crossShop['errorCode'] ?? '') === 'E_I18N_ENTITY_SCOPE'
);

echo "\n===== I18N BUSINESS PASS={$passCount} FAIL={$failCount} =====\n";
exit($failCount === 0 ? 0 : 1);
