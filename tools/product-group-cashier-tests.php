<?php

declare(strict_types=1);

/**
 * 收银端规格组 / 加料组回归测试（隔离库 + 真实 HTTP）。
 *
 * 覆盖 2026-11-16 反馈「收银端也要有添加规格加料，并与老板端同步」：
 *   1. 收银端可新建规格组 / 加料组（按机器码门店写入）；
 *   2. 菜品保存可关联组，page-list 返回 groupIds；
 *   3. 收银端点餐菜单 pos-menu 立即下发组的选项；
 *   4. 清空勾选时解除关系，但保留手填的「规格说明」文本；
 *   5. 老板端规格列表能看到收银端新建的组（同表同店）。
 *
 * 用法：
 *   M1_TEST_USER=wsluser M1_TEST_PASS=wsluser php tools/product-group-cashier-tests.php
 */

$root = dirname(__DIR__);
$dsnBase = getenv('M1_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('M1_TEST_USER') ?: '';
$pass = getenv('M1_TEST_PASS') ?: '';
if ($user === '') {
    fwrite(STDERR, "M1_TEST_USER is required\n");
    exit(2);
}

const TEST_DB = 'cashreg_product_group_test';
const PORT = 8895;
const SHOP = 'SH-0001';
const MACHINE = 'GROUPMACHINE01';

$passCount = 0;
$failCount = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $passCount, $failCount;
    if ($ok) { $passCount++; echo "PASS {$name}\n"; }
    else { $failCount++; echo "FAIL {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

function splitSql(string $sql): array
{
    $stmts = []; $cur = ''; $inStr = false; $esc = false; $len = strlen($sql);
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
            $cur .= "\n"; continue;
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
        'method' => 'POST', 'header' => implode("\r\n", $lines),
        'content' => json_encode($body, JSON_UNESCAPED_UNICODE),
        'timeout' => 15, 'ignore_errors' => true,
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
$pdo->exec("INSERT INTO tbl_sys_shop_info(shop_name,shop_code) VALUES('测试店','" . SHOP . "')");
$pdo->exec("INSERT INTO tbl_device_binds(machine_code,shop_code,status,bound_at,created_at)
            VALUES('" . MACHINE . "','" . SHOP . "','正常',NOW(),NOW())");
$pdo->exec("INSERT INTO tbl_cashiers(employee_no,name,phone,password_hash,role,shop_code,status,must_change_password,token,token_expires_at)
            VALUES('ADMIN','管理员','13800000001','x','管理员','" . SHOP . "','正常',0,'token-admin','2030-01-01 00:00:00')");
$pdo->exec("INSERT INTO tbl_product_categories(shop_code,name,sort,created_at,status)
            VALUES('" . SHOP . "','热菜',1,NOW(),1)");
$pdo->exec("INSERT INTO tbl_products(shop_code,code,name,image,category,price,stock_qty,use_stock,soldout,created_at,updated_at)
            VALUES('" . SHOP . "','D-0001','测试菜','','热菜',11.00,100,0,0,NOW(),NOW())");
$productId = (int)$pdo->lastInsertId();

putenv('DB_DSN=' . $dsnBase . ';dbname=' . TEST_DB . ';charset=utf8mb4');
putenv('DB_USER=' . $user);
putenv('DB_PASS=' . $pass);
$web = $root . '/backend-interface-yii2.0.55/web';
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . PORT, '-t', $web, $web . '/index.php'],
    [0 => ['pipe', 'r'], 1 => ['file', sys_get_temp_dir() . '/product-group-test.out', 'a'],
     2 => ['file', sys_get_temp_dir() . '/product-group-test.err', 'a']], $pipes, $root);
if (!is_resource($proc) || !waitForServer()) {
    fwrite(STDERR, "failed to start test server\n");
    exit(2);
}

$headers = ['X-Machine-Code' => MACHINE, 'Authorization' => 'Bearer token-admin'];
try {
    $empty = httpPost('product/group-options', [], $headers);
    check('初始无规格/加料组', isset($empty['data']['specGroups'])
        && count($empty['data']['specGroups']) === 0, json_encode($empty, JSON_UNESCAPED_UNICODE));

    $spec = httpPost('product/group-save', [
        'kind' => 'spec', 'name' => '份量',
        'items' => [['name' => '大份', 'price' => 5], ['name' => '小份', 'price' => 0]],
    ], $headers);
    check('收银端新建规格组', !empty($spec['success']) && (int)($spec['data']['id'] ?? 0) > 0,
        json_encode($spec, JSON_UNESCAPED_UNICODE));

    $addon = httpPost('product/group-save', [
        'kind' => 'addon', 'name' => '加料',
        'items' => [['name' => '加蛋', 'price' => 2]],
    ], $headers);
    check('收银端新增加料组', !empty($addon['success']) && (int)($addon['data']['id'] ?? 0) > 0,
        json_encode($addon, JSON_UNESCAPED_UNICODE));

    $specId = (int)$spec['data']['id'];
    $addonId = (int)$addon['data']['id'];

    $save = httpPost('product/save', [
        'id' => $productId, 'name' => '测试菜', 'category' => '热菜', 'price' => 11, 'stock' => 100,
        'spec' => '', 'unit' => '份', 'taxRate' => 6, 'taxName' => '餐饮服务费', 'taxType' => '价内含税',
        'tag' => '', 'memberPrice' => null, 'memberDiscount' => true, 'promoDiscount' => true,
        'useStock' => false, 'alertQty' => 10, 'operatorNo' => 'ADMIN',
        'specGroupIds' => [$specId], 'addonGroupIds' => [$addonId],
    ], $headers);
    check('菜品关联规格/加料组', !empty($save['success']), json_encode($save, JSON_UNESCAPED_UNICODE));

    $page = httpPost('product/page-list', ['page' => 1], $headers);
    $row = $page['data']['list'][0] ?? [];
    check('列表返回 specGroupIds/addonGroupIds',
        ($row['specGroupIds'] ?? []) === [$specId] && ($row['addonGroupIds'] ?? []) === [$addonId],
        json_encode($row, JSON_UNESCAPED_UNICODE));

    $menu = httpPost('tblgoods/pos-menu', [], $headers);
    $item = $menu['data'][0] ?? [];
    check('点餐菜单立即下发规格/加料组', count((array)($item['specGroups'] ?? [])) === 1
        && count((array)($item['addonGroups'] ?? [])) === 1,
        json_encode($item, JSON_UNESCAPED_UNICODE));

    // 老板端同一张表：boss-spec-list 能看到收银端新建的「份量」
    $bossSpec = httpPost('tblgoods/boss-spec-list', [], $headers);
    $bossNames = array_column((array)($bossSpec['data']['list'] ?? []), 'name');
    check('老板端能看到收银端新建的规格组', in_array('份量', $bossNames, true),
        json_encode($bossNames, JSON_UNESCAPED_UNICODE));

    // 清空勾选：解除关系但保留手填规格说明
    $clear = httpPost('product/save', [
        'id' => $productId, 'name' => '测试菜', 'category' => '热菜', 'price' => 11, 'stock' => 100,
        'spec' => '大份 / 小份', 'unit' => '份', 'taxRate' => 6, 'taxName' => '餐饮服务费',
        'taxType' => '价内含税', 'tag' => '', 'memberPrice' => null, 'memberDiscount' => true,
        'promoDiscount' => true, 'useStock' => false, 'alertQty' => 10, 'operatorNo' => 'ADMIN',
        'specGroupIds' => [], 'addonGroupIds' => [],
    ], $headers);
    $after = $pdo->query("SELECT spec, addons FROM tbl_products WHERE id=" . $productId)->fetch();
    $rels = (int)$pdo->query("SELECT COUNT(*) FROM tbl_product_spec_group WHERE product_id=" . $productId)->fetchColumn();
    check('清空勾选解除关系且保留规格说明', !empty($clear['success'])
        && $rels === 0 && ($after['spec'] ?? '') === '大份 / 小份',
        json_encode(['row' => $after, 'rels' => $rels], JSON_UNESCAPED_UNICODE));
} finally {
    proc_terminate($proc);
    proc_close($proc);
}

echo "\n===== PRODUCT GROUP CASHIER PASS={$passCount} FAIL={$failCount} =====\n";
exit($failCount === 0 ? 0 : 1);
