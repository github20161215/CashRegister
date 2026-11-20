<?php

declare(strict_types=1);

/**
 * 打印规划器：档口未绑打印机时的兜底回归测试（隔离库）。
 *
 * 覆盖：
 *   1. 分类已映射到档口、档口未绑打印机 → 只落 no_printer，不得由默认打印机兜底；
 *   2. 分类存在但未映射档口（门店已有档口配置）→ skipped=unmapped_item，
 *      不得再生成“默认制作单”（2026-11-17 现场问题 ①）；
 *   3. 分类映射到档口且档口已绑打印机 → 打到档口绑定的打印机；
 *   4. 全店无任何档口配置（单机门店）→ 仍由默认网口打印机兜底。
 *
 * 用法：
 *   M1_TEST_USER=wsluser M1_TEST_PASS=wsluser php tools/print-planner-stall-tests.php
 */

$root = dirname(__DIR__);
$dsnBase = getenv('M1_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('M1_TEST_USER') ?: '';
$pass = getenv('M1_TEST_PASS') ?: '';
if ($user === '') {
    fwrite(STDERR, "M1_TEST_USER is required\n");
    exit(2);
}

const TEST_DB = 'cashreg_print_planner_test';
const SHOP = 'SH-0001';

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

/** 引号感知拆分 SQL（与 login-shop-scope-tests.php 同源）。 */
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

require_once $root . '/backend-interface-yii2.0.55/print/PrintPlanner.php';
require_once $root . '/backend-interface-yii2.0.55/print/ReceiptJsonBuilder.php';
require_once $root . '/backend-interface-yii2.0.55/print/EscPosRenderer.php';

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

// ---- 夹具：门店/分类/菜品/档口/打印机 ----
$pdo->exec("INSERT INTO tbl_sys_shop_info(shop_name,shop_code) VALUES('测试店','" . SHOP . "')");
$pdo->exec("INSERT INTO tbl_product_categories(shop_code,name,sort,created_at,status)
            VALUES('" . SHOP . "','热菜',1,NOW(),1),('" . SHOP . "','炖菜',2,NOW(),1),('" . SHOP . "','凉菜',3,NOW(),1)");
$pdo->exec("INSERT INTO tbl_products(shop_code,code,name,image,category,price,stock_qty,use_stock,soldout,created_at,updated_at)
            VALUES('" . SHOP . "','D-0001','测试菜','','炖菜',11.00,100,0,0,NOW(),NOW())");
$pdo->exec("INSERT INTO tbl_stalls(shop_code,name,code,status,auto_print,copies)
            VALUES('" . SHOP . "','热菜档','R','营业中',1,1),('" . SHOP . "','炖菜档','D','营业中',1,1),('" . SHOP . "','凉菜档','C','营业中',1,1)");
$pdo->exec("INSERT INTO tbl_printers(shop_code,name,type,connection,address,status,enabled,is_default)
            VALUES('" . SHOP . "','默认热菜机','厨打机','网口','127.0.0.1:9100','在线',1,1),
                  ('" . SHOP . "','炖菜机','厨打机','网口','127.0.0.1:9101','在线',1,0)");

$cat = [];
foreach ($pdo->query("SELECT id,name FROM tbl_product_categories WHERE shop_code='" . SHOP . "'") as $r) {
    $cat[$r['name']] = (int)$r['id'];
}
$stall = [];
foreach ($pdo->query("SELECT id,name FROM tbl_stalls WHERE shop_code='" . SHOP . "'") as $r) {
    $stall[$r['name']] = (int)$r['id'];
}
$printer = [];
foreach ($pdo->query("SELECT id,name FROM tbl_printers WHERE shop_code='" . SHOP . "'") as $r) {
    $printer[$r['name']] = (int)$r['id'];
}
$productId = (int)$pdo->query("SELECT id FROM tbl_products LIMIT 1")->fetchColumn();

function planEvent(PDO $pdo, int $productId, int $categoryId, string $tag): array
{
    $eventId = $tag . '-' . bin2hex(random_bytes(4));
    $payload = [
        'eventType' => 'make',
        'sourceCode' => 'test',
        'bizRef' => ['bizNo' => $tag, 'tableNo' => ''],
        'lines' => [[
            'lineId' => 1, 'productId' => $productId, 'categoryId' => $categoryId,
            'name' => '测试菜', 'price' => 11, 'qty' => 1,
        ]],
    ];
    $st = $pdo->prepare("INSERT INTO tbl_print_events(shop_code,request_id,event_id,event_type,source_code,biz_type,biz_no,payload,plan_status,created_at)
                         VALUES(?,?,?,?,?,?,?,?,'pending',NOW())");
    $st->execute([SHOP, 'req-' . $eventId, $eventId, 'make', 'test', 'order', $tag,
        json_encode($payload, JSON_UNESCAPED_UNICODE)]);
    $row = $pdo->query("SELECT * FROM tbl_print_events WHERE event_id=" . $pdo->quote($eventId))->fetch();
    $pdo->beginTransaction();
    $planner = new app\print\PrintPlanner();
    $planner->planEvent($pdo, $row);
    $pdo->commit();
    $tasks = $pdo->query("SELECT target_key,printer_id,config_source,status,stall_id FROM tbl_print_tasks WHERE event_id="
        . $pdo->quote($eventId))->fetchAll();
    $skips = $pdo->query("SELECT target_key,skip_reason FROM tbl_print_plan_items WHERE event_id="
        . $pdo->quote($eventId) . " AND decision='skipped'")->fetchAll();
    return [$tasks, $skips];
}

// ---- 1. 炖菜分类 → 炖菜档口（未绑打印机）→ 不得落到默认热菜机 ----
$pdo->exec("INSERT INTO stall_category_map(shop_code,category_id,category_name,stall_id)
            VALUES('" . SHOP . "'," . $cat['炖菜'] . ",'炖菜'," . $stall['炖菜档'] . ")");
[$tasks, $skips] = planEvent($pdo, $productId, $cat['炖菜'], 'case-no-printer');
$reasons = array_column($skips, 'skip_reason');
check('档口未绑打印机：不产生默认机任务', count($tasks) === 0,
    json_encode($tasks, JSON_UNESCAPED_UNICODE));
check('档口未绑打印机：记录 no_printer', in_array('no_printer', $reasons, true),
    json_encode($skips, JSON_UNESCAPED_UNICODE));

// ---- 2. 凉菜分类存在但未映射 → 不允许默认制作单 ----
[$tasks, $skips] = planEvent($pdo, $productId, $cat['凉菜'], 'case-unmapped');
$reasons = array_column($skips, 'skip_reason');
check('分类存在但未映射档口：不生成默认制作单', count($tasks) === 0,
    json_encode($tasks, JSON_UNESCAPED_UNICODE));
check('分类存在但未映射档口：记录 unmapped_item', in_array('unmapped_item', $reasons, true),
    json_encode($skips, JSON_UNESCAPED_UNICODE));

// ---- 3. 热菜分类 → 热菜档口（已绑打印机）→ 打到档口机 ----
$pdo->exec("INSERT INTO stall_category_map(shop_code,category_id,category_name,stall_id)
            VALUES('" . SHOP . "'," . $cat['热菜'] . ",'热菜'," . $stall['热菜档'] . ")");
$pdo->exec("INSERT INTO stall_printer_map(shop_code,stall_id,printer_id)
            VALUES('" . SHOP . "'," . $stall['热菜档'] . "," . $printer['默认热菜机'] . ")");
[$tasks, $skips] = planEvent($pdo, $productId, $cat['热菜'], 'case-bound');
check('档口已绑打印机：打到档口绑定机', count($tasks) === 1
    && (int)$tasks[0]['printer_id'] === $printer['默认热菜机']
    && (int)$tasks[0]['stall_id'] === $stall['热菜档'],
    json_encode($tasks, JSON_UNESCAPED_UNICODE));

// ---- 4. 全店无档口配置（单机门店）→ 仍由默认机兜底 ----
$pdo->exec("DELETE FROM stall_category_map WHERE shop_code='" . SHOP . "'");
$pdo->exec("DELETE FROM stall_item_map WHERE shop_code='" . SHOP . "'");
[$tasks, $skips] = planEvent($pdo, $productId, $cat['凉菜'], 'case-single-mode');
check('全店无档口配置：仍由默认机兜底', count($tasks) === 1
    && (int)$tasks[0]['printer_id'] === $printer['默认热菜机']
    && $tasks[0]['config_source'] === 'stall_fallback',
    json_encode($tasks, JSON_UNESCAPED_UNICODE));

echo "\n===== PRINT PLANNER STALL PASS={$passCount} FAIL={$failCount} =====\n";
exit($failCount === 0 ? 0 : 1);
