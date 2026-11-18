<?php

declare(strict_types=1);

/**
 * 多端门店作用域回归测试（隔离库 + 真实 HTTP）。
 *
 * 背景：老板端/点餐宝网页没有机器码，只带 Bearer 令牌。2026-11-16 之前
 * currentShopCode() 在没有机器码时回落到 SH-1027，导致：
 *   - Boss 建的菜品/规格写到 SH-1027，收银端（SH-0001）看不到；
 *   - 点餐宝桌台/菜单查询 SH-1027，显示 0 桌；
 *   - Boss 看板显示错误门店。
 *
 * 覆盖：
 *   1. Boss 令牌 → 看板/菜品列表使用令牌所属门店；
 *   2. Boss 新建菜品落到令牌门店；
 *   3. 点餐宝令牌 → 桌台/菜单可见收银端同店数据；
 *   4. 收银端机器码 → 仍按绑定门店；
 *   5. 机器码优先于令牌（换绑后旧令牌不能把收银端拉回原店）；
 *   6. 无令牌无机器码的单店实例 → 唯一门店兜底；
 *   7. Boss 门店资料保存 → 只改令牌门店，且权限受限。
 *
 * 用法：
 *   M1_TEST_USER=wsluser M1_TEST_PASS=wsluser php tools/shop-scope-endpoints-tests.php
 */

$root = dirname(__DIR__);
$dsnBase = getenv('M1_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('M1_TEST_USER') ?: '';
$pass = getenv('M1_TEST_PASS') ?: '';
if ($user === '') {
    fwrite(STDERR, "M1_TEST_USER is required\n");
    exit(2);
}

const TEST_DB = 'cashreg_shop_scope_test';
const PORT = 8897;
const SHOP1 = 'SH-0001';
const SHOP2 = 'SH-0002';
const MACHINE = 'SCOPEMACHINE01';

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
    foreach (splitSql((string)file_get_contents($file)) as $stmt) {
        if (preg_match('/^(SELECT|EXECUTE|SHOW|DESCRIBE)\b/i', ltrim($stmt))) {
            $st = $pdo->query($stmt);
            if ($st) $st->fetchAll();
        } else {
            $pdo->exec($stmt);
        }
    }
}

function httpPost(string $route, array $body = [], array $headers = []): array
{
    $lines = ['Content-Type: application/json'];
    foreach ($headers as $k => $v) $lines[] = $k . ': ' . $v;
    $ctx = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => implode("\r\n", $lines),
        'content' => json_encode($body, JSON_UNESCAPED_UNICODE),
        'timeout' => 15,
        'ignore_errors' => true,
    ]]);
    $raw = @file_get_contents('http://127.0.0.1:' . PORT . '/index.php?r=' . $route, false, $ctx);
    $json = json_decode((string)$raw, true);
    return is_array($json) ? $json : ['_raw' => $raw];
}

function waitForServer(int $tries = 50): bool
{
    for ($i = 0; $i < $tries; $i++) {
        $fp = @fsockopen('127.0.0.1', PORT, $errno, $errstr, 0.2);
        if ($fp) { fclose($fp); return true; }
        usleep(100000);
    }
    return false;
}

$base = new PDO($dsnBase, $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
]);
$base->exec('DROP DATABASE IF EXISTS `' . TEST_DB . '`');
$base->exec('CREATE DATABASE `' . TEST_DB . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci');
runFile($base, TEST_DB, $root . '/db/schema.sql');

$pdo = new PDO($dsnBase . ';dbname=' . TEST_DB, $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
]);

// ---- 夹具 ----
$pdo->exec("INSERT INTO tbl_sys_shop_info(shop_name,shop_code,business_type,business_hours,address)
            VALUES('示范门店','" . SHOP1 . "','中餐','00:00-23:59','旧地址'),
                  ('二店','" . SHOP2 . "','中餐','00:00-23:59','二店地址')");
$pdo->exec("INSERT INTO tbl_cashiers(employee_no,name,phone,password_hash,role,shop_code,status,must_change_password,token,token_expires_at)
            VALUES('ADMIN','管理员','13800000001','x','管理员','" . SHOP1 . "','正常',0,'token-shop1','2030-01-01 00:00:00'),
                  ('CLERK','收银员','13800000002','x','收银员','" . SHOP1 . "','正常',0,'token-clerk','2030-01-01 00:00:00'),
                  ('B2','二店员工','13900000000','x','管理员','" . SHOP2 . "','正常',0,'token-shop2','2030-01-01 00:00:00')");
$pdo->exec("INSERT INTO tbl_device_binds(machine_code,shop_code,status,bound_at,created_at)
            VALUES('" . MACHINE . "','" . SHOP1 . "','正常',NOW(),NOW())");
$pdo->exec("INSERT INTO tbl_product_categories(shop_code,name,sort,created_at,status)
            VALUES('" . SHOP1 . "','热菜',1,NOW(),1),('" . SHOP2 . "','二店菜',1,NOW(),1)");
$pdo->exec("INSERT INTO tbl_products(shop_code,code,name,image,category,price,stock_qty,use_stock,soldout,created_at,updated_at)
            VALUES('" . SHOP1 . "','D-0001','一店测试菜','','热菜',11.00,100,0,0,NOW(),NOW()),
                  ('" . SHOP2 . "','D-0001','二店测试菜','','二店菜',22.00,100,0,0,NOW(),NOW())");
$pdo->exec("INSERT INTO tbl_tables(shop_code,TableNo,Area,Status,People)
            VALUES('" . SHOP1 . "','001','大厅','空闲',4),('" . SHOP2 . "','901','二店区','空闲',2)");

// ---- 启动隔离后端 ----
putenv('DB_DSN=' . $dsnBase . ';dbname=' . TEST_DB . ';charset=utf8mb4');
putenv('DB_USER=' . $user);
putenv('DB_PASS=' . $pass);
$web = $root . '/backend-interface-yii2.0.55/web';
$cmd = [PHP_BINARY, '-S', '127.0.0.1:' . PORT, '-t', $web, $web . '/index.php'];
$proc = proc_open($cmd, [
    0 => ['pipe', 'r'], 1 => ['file', sys_get_temp_dir() . '/shop-scope-test.out', 'a'],
    2 => ['file', sys_get_temp_dir() . '/shop-scope-test.err', 'a'],
], $pipes, $root);
if (!is_resource($proc) || !waitForServer()) {
    fwrite(STDERR, "failed to start test server\n");
    exit(2);
}

try {
    // 1. Boss 看板/菜品列表走令牌门店
    $dashboard = httpPost('tblgoods/boss-dashboard', [], ['Authorization' => 'Bearer token-shop1']);
    $shopCode = (string)($dashboard['data']['Shop']['ShopCode'] ?? '');
    check('Boss 看板使用令牌门店', $shopCode === SHOP1, 'got=' . $shopCode);

    $goods = httpPost('tblgoods/boss-goods-list', [], ['Authorization' => 'Bearer token-shop1']);
    $names = array_column((array)($goods['data']['list'] ?? []), 'name');
    check('Boss 菜品列表能看到收银端同店菜品', in_array('一店测试菜', $names, true),
        json_encode($names, JSON_UNESCAPED_UNICODE));

    // 2. Boss 新建菜品落到令牌门店
    $saved = httpPost('tblgoods/boss-goods-save', [
        'name' => 'Boss 新建菜', 'category' => '热菜', 'price' => 18,
        'specGroups' => [], 'addonGroups' => [],
    ], ['Authorization' => 'Bearer token-shop1']);
    check('Boss 新建菜品成功', (int)($saved['code'] ?? 0) === 200,
        json_encode($saved, JSON_UNESCAPED_UNICODE));
    $createdShop = (string)$pdo->query(
        "SELECT shop_code FROM tbl_products WHERE name='Boss 新建菜' LIMIT 1")->fetchColumn();
    check('Boss 新建菜品落在令牌门店', $createdShop === SHOP1, 'got=' . $createdShop);

    // 3. 点餐宝令牌 → 桌台/菜单
    $tables = httpPost('tblgoods/table-list', [], ['Authorization' => 'Bearer token-shop1']);
    $tableNos = array_column((array)($tables['data']['list'] ?? []), 'tableNo');
    check('点餐宝令牌能看到同店桌台', in_array('001', $tableNos, true),
        json_encode($tableNos, JSON_UNESCAPED_UNICODE));

    $menu = httpPost('tblgoods/pos-menu', [], ['Authorization' => 'Bearer token-shop1']);
    $menuNames = array_column((array)($menu['data'] ?? []), 'name');
    check('点餐宝令牌能看到同店菜单', in_array('一店测试菜', $menuNames, true),
        json_encode($menuNames, JSON_UNESCAPED_UNICODE));

    // 4. 收银端机器码
    $cashierPage = httpPost('product/page-list', ['page' => 1], ['X-Machine-Code' => MACHINE]);
    $cashierNames = array_column((array)($cashierPage['data']['list'] ?? []), 'name');
    check('收银端机器码仍按绑定门店取数', in_array('一店测试菜', $cashierNames, true),
        json_encode($cashierNames, JSON_UNESCAPED_UNICODE));

    // 5. 机器码优先于旧令牌（二店令牌 + 一店机器码）
    $mixed = httpPost('tblgoods/table-list', [],
        ['Authorization' => 'Bearer token-shop2', 'X-Machine-Code' => MACHINE]);
    $mixedNos = array_column((array)($mixed['data']['list'] ?? []), 'tableNo');
    check('机器码优先于令牌：仍看一店桌台', in_array('001', $mixedNos, true)
        && !in_array('901', $mixedNos, true), json_encode($mixedNos, JSON_UNESCAPED_UNICODE));

    // 6. 单店实例：无令牌无机器码 → 唯一门店
    $pdo->exec("DELETE FROM tbl_products WHERE shop_code='" . SHOP2 . "'");
    $pdo->exec("DELETE FROM tbl_tables WHERE shop_code='" . SHOP2 . "'");
    $pdo->exec("DELETE FROM tbl_sys_shop_info WHERE shop_code='" . SHOP2 . "'");
    $single = httpPost('tblgoods/table-list', []);
    $singleNos = array_column((array)($single['data']['list'] ?? []), 'tableNo');
    check('单店实例无令牌无机器码回落到唯一门店', in_array('001', $singleNos, true),
        json_encode($singleNos, JSON_UNESCAPED_UNICODE));

    // 7. Boss 保存门店资料：只改令牌门店
    $saveShop = httpPost('tblgoods/boss-shop-save', [
        'shopName' => '示范门店（新）', 'address' => '新地址 88 号', 'phone' => '010-12345678',
    ], ['Authorization' => 'Bearer token-shop1']);
    check('Boss 保存门店资料成功', (int)($saveShop['code'] ?? 0) === 200,
        json_encode($saveShop, JSON_UNESCAPED_UNICODE));
    $row = $pdo->query("SELECT shop_name,address FROM tbl_sys_shop_info WHERE shop_code='" . SHOP1 . "'")->fetch();
    check('门店资料写入令牌门店', ($row['shop_name'] ?? '') === '示范门店（新）'
        && ($row['address'] ?? '') === '新地址 88 号', json_encode($row, JSON_UNESCAPED_UNICODE));

    $denied = httpPost('tblgoods/boss-shop-save', ['shopName' => '越权修改'],
        ['Authorization' => 'Bearer token-clerk']);
    check('收银员无门店资料编辑权限', (int)($denied['code'] ?? 0) === 403,
        json_encode($denied, JSON_UNESCAPED_UNICODE));
} finally {
    proc_terminate($proc);
    proc_close($proc);
}

echo "\n===== SHOP SCOPE ENDPOINTS PASS={$passCount} FAIL={$failCount} =====\n";
exit($failCount === 0 ? 0 : 1);
