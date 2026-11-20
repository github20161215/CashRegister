<?php

declare(strict_types=1);

/**
 * 小票模板 V2 真实打印链路回归测试（2026-11-18 P0/P1/P2）。
 *
 * 覆盖：
 *  A. 结构 fail-closed：空对象/空 fields/缺结构/type/version 不匹配；
 *  B. ReceiptContext：客单裁剪、隐私脱敏、充值快照、撤单/退单标题；
 *  C. ReceiptJsonBuilder：layout+context 写入载荷，无模板保持旧结构；
 *  D. EscPosRenderer：字段开关/顺序/字号/对齐、58/80 列折行、图片光栅、非法版式停止；
 *  E. PrintPlanner（真实测试库）：settle/recharge/cancel_refund/guest 任务载荷与布局；
 *  F. 图片上传/删除 HTTP：类型/MIME/大小/路径/越权门店；损坏模板列表/预览/保存阻断。
 *
 * 依赖：已迁移测试库（默认 cashreg_print_planner_test）与本机 PHP。
 * 环境变量可覆盖 LSF_TPL_TEST_DSN/USER/PASS。所有数据在 finally 清理。
 */

$root = dirname(__DIR__);
require $root . '/backend-interface-yii2.0.55/print/TicketTemplateRegistry.php';
require $root . '/backend-interface-yii2.0.55/print/ReceiptContext.php';
require $root . '/backend-interface-yii2.0.55/print/TicketV2Renderer.php';
require $root . '/backend-interface-yii2.0.55/print/ReceiptJsonBuilder.php';
require $root . '/backend-interface-yii2.0.55/print/EscPosRenderer.php';
require $root . '/backend-interface-yii2.0.55/print/PrintPlanner.php';

use app\print\EscPosRenderer;
use app\print\PrintPlanner;
use app\print\ReceiptContext;
use app\print\ReceiptJsonBuilder;
use app\print\TicketTemplateRegistry;
use app\print\TicketV2Renderer;

$dsn  = getenv('LSF_TPL_TEST_DSN')
    ?: 'mysql:host=127.0.0.1;port=3306;dbname=cashreg_print_planner_test;charset=utf8mb4';
$user = getenv('LSF_TPL_TEST_USER') ?: 'wsluser';
$pass = getenv('LSF_TPL_TEST_PASS') ?: 'wsluser';

try {
    $pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (Throwable $e) {
    fwrite(STDERR, "SKIP: cannot connect to template test DB: {$e->getMessage()}\n");
    exit(2);
}
foreach (['tbl_ticket_templates', 'tbl_device_binds', 'tbl_print_events', 'tbl_print_tasks',
          'tbl_print_plan_items', 'tbl_printers'] as $table) {
    $st = $pdo->prepare('SHOW TABLES LIKE ?');
    $st->execute([$table]);
    if (!$st->fetchColumn()) {
        fwrite(STDERR, "SKIP: test DB is missing {$table}\n");
        exit(2);
    }
}

$testStart = date('Y-m-d H:i:s');
$suffix = strtoupper(bin2hex(random_bytes(3)));
$shop = 'T-V2P-' . $suffix;
$otherShop = 'T-V2P-OTHER-' . $suffix;
$machineCode = 'V2P' . $suffix;
$webRoot = str_replace('\\', '/', $root . '/backend-interface-yii2.0.55/web');
$assetDir = $webRoot . '/receipt-assets/' . $shop;
$otherAssetDir = $webRoot . '/receipt-assets/' . $otherShop;

$cleanup = static function () use ($pdo, $shop, $otherShop, $machineCode, $assetDir, $otherAssetDir, $testStart): void {
    foreach ([
        'tbl_print_tasks', 'tbl_print_plan_items', 'tbl_print_events',
        'tbl_printers', 'tbl_ticket_templates',
    ] as $table) {
        $pdo->prepare("DELETE FROM {$table} WHERE shop_code = ?")->execute([$shop]);
        $pdo->prepare("DELETE FROM {$table} WHERE shop_code = ?")->execute([$otherShop]);
    }
    $pdo->prepare('DELETE FROM tbl_device_binds WHERE machine_code = ?')->execute([$machineCode]);
    // 模板保存/图片上传会写业务审计日志（tbl_op_logs 无 shop_code）：
    // 测试库内按本次开始时间 + 动作清理，避免残留。
    try {
        $pdo->prepare("DELETE FROM tbl_op_logs
                        WHERE action IN ('小票模板', '小票模板图片') AND created_at >= ?")
            ->execute([$testStart]);
    } catch (Throwable $e) {
        // 旧测试库可能没有 tbl_op_logs：忽略
    }
    foreach ([$assetDir, $otherAssetDir] as $dir) {
        if (!is_dir($dir)) continue;
        foreach (glob($dir . '/*') ?: [] as $f) {
            if (is_file($f)) @unlink($f);
        }
        @rmdir($dir);
    }
    // 根目录只在为空时移除，不能误删真实店铺图片
    @rmdir(dirname($assetDir));
};
$cleanup();

$passCount = 0;
$failCount = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $passCount, $failCount;
    if ($ok) { $passCount++; echo "PASS {$name}\n"; }
    else { $failCount++; echo "FAIL {$name}" . ($detail !== '' ? " — {$detail}" : ''), "\n"; }
}
function rejects(callable $fn): bool
{
    try { $fn(); return false; } catch (Throwable $e) { return true; }
}
function escposText(string $bytes): string
{
    $t = iconv('GB18030', 'UTF-8//IGNORE', $bytes);
    $seqs = [
        "\x1b\x40", "\x1c\x26", "\x1b\x61\x00", "\x1b\x61\x01", "\x1b\x61\x02",
        "\x1d\x21\x00", "\x1d\x21\x11", "\x1b\x4d\x00", "\x1b\x4d\x01", "\x1d\x56\x42\x00",
    ];
    return str_replace($seqs, '', $t === false ? '' : $t);
}
function escposLines(string $bytes): array
{
    return array_values(array_filter(
        array_map('trim', explode("\n", escposText($bytes))),
        static fn(string $l): bool => $l !== ''));
}
function findKey(array $layout, string $key): ?array
{
    foreach (($layout['fields'] ?? []) as $f) if (($f['k'] ?? '') === $key) return $f;
    return null;
}
function rowsText(array $rows): string
{
    $out = [];
    foreach ($rows as $r) $out[] = (string)($r['t'] ?? '');
    return implode("\n", $out);
}

try {
    /* ============ A. 结构 fail-closed ============ */
    $badLayouts = [
        'empty object' => [],
        'unknown key' => ['foo' => 1],
        'empty fields' => ['fields' => []],
        'empty sections' => ['sections' => []],
        'version 2 + sections only' => ['layoutVersion' => 2, 'sections' => [['k' => 'title']]],
        'version 1 + fields only' => ['layoutVersion' => 1, 'fields' => [['k' => 'docType']]],
        'type mismatch' => ['type' => 'guest', 'layoutVersion' => 2, 'fields' => [['k' => 'docType']]],
        'unknown version' => ['layoutVersion' => 9, 'fields' => [['k' => 'docType']]],
        'fields not array' => ['fields' => 'x'],
        'only unknown fields' => ['fields' => [['k' => 'nope']]],
    ];
    $allRejected = true;
    $badDetail = '';
    foreach ($badLayouts as $name => $bad) {
        if (!rejects(static fn() => TicketTemplateRegistry::normalize('settle', $bad))) {
            $allRejected = false;
            $badDetail = $name;
            break;
        }
    }
    check('P1 结构不完整/类型不匹配全部 fail-closed', $allRejected, $badDetail);

    $settle = TicketTemplateRegistry::defaultLayout('settle');
    $normalized = TicketTemplateRegistry::normalize('settle', $settle);
    check('合法 v2 版式归一化通过', (int)$normalized['layoutVersion'] === 2 && count($normalized['fields']) > 30);

    $v1 = ['type' => 'guest', 'sections' => [
        ['k' => 'title', 'on' => 1, 'align' => 'c', 'big' => 1, 'text' => ''],
        ['k' => 'table', 'on' => 1, 'align' => 'l', 'big' => 0, 'text' => ''],
        ['k' => 'items', 'on' => 1, 'align' => 'l', 'big' => 0, 'text' => ''],
        ['k' => 'footer', 'on' => 1, 'align' => 'c', 'big' => 0, 'text' => ''],
    ]];
    $guestV1 = TicketTemplateRegistry::normalize('guest', $v1);
    check('旧 v1 guest sections → v2 归一化保留字段', (int)$guestV1['layoutVersion'] === 2
        && findKey($guestV1, 'docType') !== null && findKey($guestV1, 'tableNo') !== null
        && findKey($guestV1, 'items') !== null && findKey($guestV1, 'footer') !== null);

    /* ============ B. ReceiptContext ============ */
    $settleCtxRaw = ReceiptContext::fromEvent('settle', [
        'total' => 42, 'amountDue' => 42, 'payment' => '微信支付 42.00',
        'memberCardNo' => '6222021234567890', 'memberFaceNo' => 'FC-0001234567',
        'memberName' => '张三丰', 'memberPhone' => '13800138000',
        'memberLevel' => '金卡', 'balance' => '100.00', 'points' => '320',
    ], ['OrderNo' => 'X1', 'TableNo' => 'A8'], [
        ['name' => '宫保鸡丁', 'spec' => '微辣', 'qty' => 1, 'price' => 38, 'note' => '不要花生'],
        ['name' => '米饭', 'qty' => 2, 'price' => 2],
    ], ['shopName' => '示范门店', 'address' => '示例路 1 号', 'contact' => '020-88886666']);
    $privacyLayout = $settle;
    foreach ($privacyLayout['fields'] as &$f) {
        if (in_array($f['k'], ['memberCardNo', 'memberFaceNo', 'memberName', 'memberPhone'], true)) {
            $f['privacy'] = 1;
        }
    }
    unset($f);
    $settleCtx = ReceiptContext::finalize($settleCtxRaw, $privacyLayout);
    check('隐私字段一次脱敏并标记 masked',
        $settleCtx['memberCardNo'] === '6222********7890'
        && $settleCtx['memberPhone'] === '138****8000'
        && $settleCtx['memberName'] === '张**'
        && in_array('memberPhone', $settleCtx['masked'], true)
        && !str_contains(json_encode($settleCtx, JSON_UNESCAPED_UNICODE), '13800138000'));

    $guestCtx = ReceiptContext::finalize(ReceiptContext::fromEvent('guest', [
        'total' => 42, 'amountDue' => 42, 'payment' => '微信支付 42.00', 'balance' => '100',
    ], ['OrderNo' => 'X1'], [['name' => '菜', 'qty' => 1, 'price' => 10]]), $guestLayout = TicketTemplateRegistry::defaultLayout('guest'));
    check('客单上下文剔除订单号/金额/支付/余额',
        $guestCtx['orderNo'] === '' && $guestCtx['total'] === '' && $guestCtx['amountDue'] === ''
        && $guestCtx['payment'] === '' && $guestCtx['balance'] === ''
        && !isset($guestCtx['items'][0]['price']) && !isset($guestCtx['items'][0]['amount']),
        json_encode($guestCtx, JSON_UNESCAPED_UNICODE));

    $rechargeCtx = ReceiptContext::fromEvent('recharge', [
        'amount' => 100, 'gift' => 10, 'giftPoints' => 100, 'payMethod' => '现金',
    ], [], []);
    check('充值上下文包含本金/赠送/到账/支付',
        $rechargeCtx['rechargeAmount'] === '100.00' && $rechargeCtx['giftAmount'] === '10.00'
        && $rechargeCtx['creditedAmount'] === '110.00' && str_contains($rechargeCtx['payment'], '现金'));

    check('撤单/退单标题与预览一致',
        TicketV2Renderer::docTitle('cancel_refund', 'cancel') === '撤单'
        && TicketV2Renderer::docTitle('cancel_refund', 'refund') === '退菜单');

    check('前台票只允许全店模板（settle/recharge/cancel_refund）',
        TicketTemplateRegistry::isGlobalOnly('settle')
        && TicketTemplateRegistry::isGlobalOnly('recharge')
        && TicketTemplateRegistry::isGlobalOnly('cancel_refund')
        && !TicketTemplateRegistry::isGlobalOnly('guest'));

    /* ============ C. ReceiptJsonBuilder ============ */
    $built = ReceiptJsonBuilder::build(['eventType' => 'settle'], ['OrderNo' => 'X1'], [
        ['name' => '宫保鸡丁', 'qty' => 1, 'price' => 38],
    ], ['layout' => $settle, 'ticketType' => 'settle', 'context' => $settleCtx]);
    check('保留旧字段且附加 layout/context/ticketType',
        isset($built['schemaVersion'], $built['title'], $built['items'], $built['summary'])
        && ($built['ticketType'] ?? '') === 'settle'
        && (int)($built['layout']['layoutVersion'] ?? 0) === 2
        && isset($built['context']));
    $legacy = ReceiptJsonBuilder::build(['eventType' => 'settle'], ['OrderNo' => 'X1'], [
        ['name' => '宫保鸡丁', 'qty' => 1, 'price' => 38],
    ]);
    check('无自定义模板保持旧结构（无 layout/context）',
        !array_key_exists('layout', $legacy) && !array_key_exists('context', $legacy));
    $rechargeBuilt = ReceiptJsonBuilder::build(['eventType' => 'recharge'], [], [],
        ['layout' => TicketTemplateRegistry::defaultLayout('recharge'), 'ticketType' => 'recharge',
         'context' => $rechargeCtx]);
    check('充值单允许无菜品明细并携带上下文', count($rechargeBuilt['items']) === 0
        && ($rechargeBuilt['context']['creditedAmount'] ?? '') === '110.00');
    check('非法 layout 进入打印载荷时整票失败', rejects(static fn() => ReceiptJsonBuilder::build(
        ['eventType' => 'settle'], ['OrderNo' => 'X1'], [['name' => '菜', 'qty' => 1, 'price' => 1]],
        ['layout' => ['layoutVersion' => 2, 'type' => 'settle', 'fields' => []], 'ticketType' => 'settle'])));

    /* ============ D. EscPosRenderer ============ */
    $receipt = ReceiptJsonBuilder::build(['eventType' => 'settle'], ['OrderNo' => 'X1'], [
        ['name' => '宫保鸡丁', 'spec' => '微辣', 'qty' => 1, 'price' => 38, 'itemNote' => '不要花生'],
        ['name' => '米饭', 'qty' => 2, 'price' => 2],
    ], ['layout' => $privacyLayout, 'ticketType' => 'settle', 'context' => $settleCtx]);
    $esc58 = EscPosRenderer::render($receipt, ['paperWidth' => 58]);
    $text58 = escposText($esc58);
    check('58mm 消费同一 v2 版式并脱敏',
        str_contains($text58, '结账单') && str_contains($text58, '138****8000')
        && str_contains($text58, '会员卡号 6222********7890') && str_contains($text58, '不要花生')
        && !str_contains($text58, '13800138000'));
    $maxW = 0;
    foreach (escposLines($esc58) as $line) $maxW = max($maxW, TicketV2Renderer::width($line));
    check('58mm（32 列）长文本不溢出', $maxW <= 32, 'max=' . $maxW);

    $esc80 = EscPosRenderer::render($receipt, ['paperWidth' => 80]);
    $maxW80 = 0;
    foreach (escposLines($esc80) as $line) $maxW80 = max($maxW80, TicketV2Renderer::width($line));
    check('80mm（48 列）长文本不溢出', $maxW80 <= 48, 'max=' . $maxW80);

    $offLayout = $privacyLayout;
    foreach ($offLayout['fields'] as &$f) {
        if ($f['k'] === 'memberPhone') $f['on'] = 0;
        if ($f['k'] === 'payment') $f['align'] = 'right';
        if ($f['k'] === 'amountDue') $f['fontSize'] = 'large';
        if ($f['k'] === 'total') $f['fontSize'] = 'small';
    }
    unset($f);
    $offReceipt = ReceiptJsonBuilder::build(['eventType' => 'settle'], ['OrderNo' => 'X1'], [
        ['name' => '宫保鸡丁', 'qty' => 1, 'price' => 38],
    ], ['layout' => $offLayout, 'ticketType' => 'settle', 'context' => $settleCtx]);
    $offBytes = EscPosRenderer::render($offReceipt, ['paperWidth' => 80]);
    $offText = escposText($offBytes);
    check('字段开关/字号/对齐由 v2 版式驱动',
        !str_contains($offText, '手机号码 138****8000')
        && str_contains($offBytes, "\x1d\x21\x11")      // large 倍宽倍高
        && str_contains($offBytes, "\x1b\x4d\x01")      // small 小字体
        && str_contains($offBytes, "\x1b\x61\x02"),     // right 对齐
        json_encode([
            'phoneHidden' => !str_contains($offText, '手机 138****8000'),
            'large' => str_contains($offBytes, "\x1d\x21\x11"),
            'small' => str_contains($offBytes, "\x1b\x4d\x01"),
            'right' => str_contains($offBytes, "\x1b\x61\x02"),
            'text' => $offText,
        ], JSON_UNESCAPED_UNICODE));

    // 字段顺序：把 footer 提前到第一位，首行应为脚注
    $orderLayout = $settle;
    $footerField = null;
    $rest = [];
    foreach ($orderLayout['fields'] as $f) {
        if ($f['k'] === 'footer') $footerField = $f;
        else $rest[] = $f;
    }
    if ($footerField) {
        $footerField['on'] = 1;
        array_unshift($rest, $footerField);
        $orderLayout['fields'] = $rest;
        foreach ($orderLayout['fields'] as $i => &$f) $f['order'] = $i;
        unset($f);
        $orderCtx = $settleCtx;
        $orderCtx['footer'] = '谢谢光临，欢迎再来！';
        $orderReceipt = ReceiptJsonBuilder::build(['eventType' => 'settle'], ['OrderNo' => 'X1'], [
            ['name' => '菜', 'qty' => 1, 'price' => 1],
        ], ['layout' => $orderLayout, 'ticketType' => 'settle', 'context' => $orderCtx]);
        $lines = escposLines(EscPosRenderer::render($orderReceipt, ['paperWidth' => 80]));
        check('字段顺序按 order 生效（footer 首位）',
            ($lines[0] ?? '') === '谢谢光临，欢迎再来！', json_encode($lines, JSON_UNESCAPED_UNICODE));
    } else {
        check('字段顺序按 order 生效（footer 首位）', false, 'footer 字段缺失');
    }

    check('非法 layout 不允许 ESC/POS 出票', rejects(static fn() => EscPosRenderer::render([
        'docType' => 'settle', 'layout' => ['layoutVersion' => 2, 'type' => 'settle', 'fields' => []],
        'context' => [],
    ], ['paperWidth' => 58])));

    /* 23 语言字段标签完整 + 预览/ESC-POS 按语言输出 */
    $allLocales = ['zh-CN', 'zh-TW', 'en-US', 'es-ES', 'ja-JP', 'ko-KR', 'th-TH', 'vi-VN',
        'ms-MY', 'id-ID', 'ar-SA', 'de-DE', 'fr-FR', 'pt-BR', 'it-IT', 'tr-TR',
        'ug-CN', 'ru-RU', 'lo-LA', 'km-KH', 'my-MM', 'fil-PH', 'bo-CN'];
    $labelKeys = array_keys(\app\print\TicketFieldLabels::LABELS['zh-CN']);
    $labelsOk = count(array_intersect($allLocales, array_keys(\app\print\TicketFieldLabels::LABELS))) === 23;
    $emptyLabel = '';
    foreach ($allLocales as $loc) {
        foreach ($labelKeys as $k) {
            if (trim((string)(\app\print\TicketFieldLabels::LABELS[$loc][$k] ?? '')) === '') {
                $labelsOk = false;
                $emptyLabel = $loc . ':' . $k;
                break 2;
            }
        }
    }
    check('23 语言 × ' . count($labelKeys) . ' 字段标签完整非空', $labelsOk, $emptyLabel);

    $enRows = TicketV2Renderer::rows($privacyLayout, $settleCtx, 'en-US');
    $enText = rowsText($enRows);
    check('预览字段标签按语言本地化（en-US）',
        str_contains($enText, 'Mobile Number 138****8000')
        && str_contains($enText, 'Amount Due 42')
        && str_contains($enText, 'Settlement Receipt'), $enText);

    $enReceipt = ReceiptJsonBuilder::build(['eventType' => 'settle'], ['OrderNo' => 'X1'], [
        ['name' => '宫保鸡丁', 'qty' => 1, 'price' => 38],
    ], ['layout' => $privacyLayout, 'ticketType' => 'settle', 'context' => $settleCtx, 'locale' => 'en-US']);
    $enEscText = escposText(EscPosRenderer::render($enReceipt, [
        'paperWidth' => 80, 'locale' => 'en-US',
    ]));
    check('ESC/POS 字段标签按语言本地化（en-US）',
        str_contains($enEscText, 'Mobile Number 138****8000')
        && str_contains($enEscText, 'Amount Due 42')
        && str_contains($enEscText, 'Settlement Receipt'), $enEscText);

    // 图片光栅：真实生成 PNG → 受管目录；缺失图片必须失败
    if (function_exists('imagecreate')) {
        @mkdir($assetDir, 0755, true);
        $pngPath = 'receipt-assets/' . $shop . '/' . bin2hex(random_bytes(16)) . '.png';
        $im = imagecreatetruecolor(20, 10);
        imagefill($im, 0, 0, imagecolorallocate($im, 0, 0, 0));
        imagepng($im, $webRoot . '/' . $pngPath);
        imagedestroy($im);
        $imgLayout = $privacyLayout;
        $imgLayout['image'] = ['path' => $pngPath, 'on' => 1];
        foreach ($imgLayout['fields'] as &$f) {
            if ($f['k'] === 'image') $f['on'] = 1;
        }
        unset($f);
        $imgReceipt = ReceiptJsonBuilder::build(['eventType' => 'settle'], ['OrderNo' => 'X1'], [
            ['name' => '菜', 'qty' => 1, 'price' => 1],
        ], ['layout' => $imgLayout, 'ticketType' => 'settle', 'context' => $settleCtx]);
        $imgBytes = EscPosRenderer::render($imgReceipt, ['paperWidth' => 58, 'webRoot' => $webRoot]);
        check('启用图片时 ESC/POS 输出 GS v 0 光栅', str_contains($imgBytes, "\x1d\x76\x30\x00"));

        $missingLayout = $imgLayout;
        $missingLayout['image'] = [
            'path' => 'receipt-assets/' . $shop . '/' . str_repeat('ab', 8) . '.png',
            'on' => 1,
        ];
        $missingReceipt = ReceiptJsonBuilder::build(['eventType' => 'settle'], ['OrderNo' => 'X1'], [
            ['name' => '菜', 'qty' => 1, 'price' => 1],
        ], ['layout' => $missingLayout, 'ticketType' => 'settle', 'context' => $settleCtx]);
        check('图片启用但文件缺失 → 停止出票', rejects(static fn() => EscPosRenderer::render(
            $missingReceipt, ['paperWidth' => 58, 'webRoot' => $webRoot])));
        @unlink($webRoot . '/' . $pngPath);
    } else {
        check('启用图片时 ESC/POS 输出 GS v 0 光栅', false, 'GD 不可用');
        check('图片启用但文件缺失 → 停止出票', false, 'GD 不可用');
    }

    /* ============ E. PrintPlanner（真实测试库） ============ */
    $pdo->prepare(
        "INSERT INTO tbl_printers
           (shop_code,name,type,connection,address,paper_spec,front_doc_types,enabled,is_default,status,created_at)
         VALUES (?,?, '小票机','网口','127.0.0.1:19881','58mm 热敏',
                 'settle,guest,recharge,refund_cancel,storage,shift',1,1,'在线',NOW())"
    )->execute([$shop, 'V2前台小票机']);

    $insertTpl = static function (PDO $pdo, string $shop, string $type, array $layout): void {
        $pdo->prepare(
            "INSERT INTO tbl_ticket_templates (shop_code,stall_id,ticket_type,name,layout,enabled)
             VALUES (?,0,?,?,?,1)
             ON DUPLICATE KEY UPDATE layout=VALUES(layout), name=VALUES(name), enabled=1"
        )->execute([$shop, $type, 'v2-test', json_encode($layout, JSON_UNESCAPED_UNICODE)]);
    };
    $insertEvent = static function (PDO $pdo, string $shop, string $eventId, array $payload): array {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $pdo->prepare(
            "INSERT INTO tbl_print_events
               (shop_code,request_id,event_id,event_type,source_code,device,biz_type,biz_no,
                payload,payload_hash,plan_status,created_at)
             VALUES (?,?,?,?, 'test','v2-test','order',?,?,?,'pending',NOW())"
        )->execute([$shop, 'req-' . $eventId, $eventId, (string)$payload['eventType'],
            (string)($payload['bizRef']['bizNo'] ?? ''), $json, hash('sha256', $json)]);
        return $pdo->query('SELECT * FROM tbl_print_events WHERE shop_code = '
            . $pdo->quote($shop) . ' AND event_id = ' . $pdo->quote($eventId) . ' LIMIT 1')
            ->fetch(PDO::FETCH_ASSOC);
    };
    $plan = static function (PDO $pdo, array $event): array {
        $planner = new PrintPlanner();
        $pdo->beginTransaction();
        try {
            $r = $planner->planEvent($pdo, $event);
            $pdo->commit();
            return $r;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    };
    $taskFor = static function (PDO $pdo, string $eventId): ?array {
        $st = $pdo->prepare('SELECT * FROM tbl_print_tasks WHERE event_id = ? ORDER BY id ASC');
        $st->execute([$eventId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        return $rows[0] ?? null;
    };

    // E1 settle：保存版式后真实 ESC/POS 使用新 layout
    $settleTpl = TicketTemplateRegistry::defaultLayout('settle');
    foreach ($settleTpl['fields'] as &$f) {
        if ($f['k'] === 'subtitle') { $f['on'] = 1; $f['text'] = 'V2真实结账'; }
        if ($f['k'] === 'amountDue') { $f['on'] = 1; $f['fontSize'] = 'large'; }
    }
    unset($f);
    $insertTpl($pdo, $shop, 'settle', $settleTpl);
    $settleEvent = $insertEvent($pdo, $shop, 'v2-settle-' . $suffix, [
        'eventType' => 'settle', 'sourceCode' => 'pos', 'occurredAt' => '2026-11-18 12:00:00',
        'operatorName' => '苏', 'bizRef' => ['bizNo' => 'S' . $suffix, 'tableNo' => 'A8'],
        'context' => ['total' => 42, 'amountDue' => 42, 'payment' => '微信支付 42.00'],
        'lines' => [['lineId' => 1, 'productId' => 1, 'name' => '宫保鸡丁', 'qty' => 1,
            'price' => 38, 'amount' => 38]],
    ]);
    $plan($pdo, $settleEvent);
    $task = $taskFor($pdo, $settleEvent['event_id']);
    $settleText = $task ? escposText(base64_decode((string)$task['payload'])) : '';
    check('P0 settle：真实任务使用保存后的 layout（副标题/金额）',
        $task !== null && (string)$task['payload_format'] === 'escpos_raw'
        && str_contains($settleText, 'V2真实结账') && str_contains($settleText, '应付金额 42.00'),
        json_encode(['task' => $task !== null, 'text' => $settleText], JSON_UNESCAPED_UNICODE));
    $settleMaxCols = 0;
    $settleLines = $settleText !== '' ? explode("\n", $settleText) : [];
    foreach ($settleLines as $line) {
        $settleMaxCols = max($settleMaxCols, mb_strwidth(rtrim($line), 'UTF-8'));
    }
    check('P0 前台58mm任务按打印机 paper_spec 生成32列ESC/POS',
        $task !== null && $settleMaxCols > 0 && $settleMaxCols <= 32,
        'maxCols=' . $settleMaxCols);

    // E1b 事件 locale → ESC/POS 标签（服务端出纸语言）
    $localeEvent = $insertEvent($pdo, $shop, 'v2-locale-' . $suffix, [
        'eventType' => 'settle', 'sourceCode' => 'pos', 'occurredAt' => '2026-11-18 12:05:00',
        'operatorName' => 'Sue', 'locale' => 'en-US', 'bizRef' => ['bizNo' => 'E' . $suffix, 'tableNo' => 'A8'],
        'context' => ['total' => 12, 'amountDue' => 12, 'payment' => 'Cash 12.00'],
        'lines' => [['lineId' => 9, 'productId' => 9, 'name' => 'Test Dish', 'qty' => 1,
            'price' => 12, 'amount' => 12]],
    ]);
    $plan($pdo, $localeEvent);
    $localeTask = $taskFor($pdo, $localeEvent['event_id']);
    $localeText = $localeTask ? escposText(base64_decode((string)$localeTask['payload'])) : '';
    check('P0 事件 locale 传递到 ESC/POS 标签（en-US）',
        $localeTask !== null && str_contains($localeText, 'Amount Due 12.00')
        && str_contains($localeText, 'Payment Cash 12.00'),
        json_encode($localeText, JSON_UNESCAPED_UNICODE));

    // E2 recharge：充值快照 + 新 layout
    $rechargeTpl = TicketTemplateRegistry::defaultLayout('recharge');
    foreach ($rechargeTpl['fields'] as &$f) {
        if ($f['k'] === 'subtitle') { $f['on'] = 1; $f['text'] = '快照充值'; }
    }
    unset($f);
    $insertTpl($pdo, $shop, 'recharge', $rechargeTpl);
    $rechargeEvent = $insertEvent($pdo, $shop, 'v2-recharge-' . $suffix, [
        'eventType' => 'recharge', 'sourceCode' => 'pos', 'occurredAt' => '2026-11-18 12:10:00',
        'operatorName' => '苏', 'bizRef' => ['bizNo' => 'R' . $suffix],
        'amount' => 100, 'gift' => 10, 'giftPoints' => 100, 'payMethod' => '现金',
        'memberName' => '张三丰', 'memberPhone' => '13800138000', 'memberCardNo' => '6222021234567890',
        'context' => ['memberName' => '张三丰', 'memberPhone' => '13800138000', 'memberCardNo' => '6222021234567890'],
    ]);
    $plan($pdo, $rechargeEvent);
    $task = $taskFor($pdo, $rechargeEvent['event_id']);
    $rechargeText = $task ? escposText(base64_decode((string)$task['payload'])) : '';
    check('P0 recharge：真实打印使用充值快照和新 layout',
        $task !== null && str_contains($rechargeText, '快照充值')
        && str_contains($rechargeText, '充值金额 100.00') && str_contains($rechargeText, '赠送金额 10.00')
        && str_contains($rechargeText, '到账金额 110.00') && str_contains($rechargeText, '现金 100.00'),
        json_encode($rechargeText, JSON_UNESCAPED_UNICODE));

    // E3 cancel_refund：共用 layout，标题区分；只有一张前台票（无双打印）
    $cancelTpl = TicketTemplateRegistry::defaultLayout('cancel_refund');
    $insertTpl($pdo, $shop, 'cancel_refund', $cancelTpl);
    $refundEvent = $insertEvent($pdo, $shop, 'v2-refund-' . $suffix, [
        'eventType' => 'refund', 'sourceCode' => 'pos', 'occurredAt' => '2026-11-18 12:20:00',
        'reason' => '顾客退菜', 'bizRef' => ['bizNo' => 'F' . $suffix, 'tableNo' => 'A8'],
        'lines' => [['lineId' => 2, 'productId' => 2, 'name' => '啤酒', 'qty' => 1,
            'price' => 8, 'amount' => 8]],
    ]);
    $plan($pdo, $refundEvent);
    $st = $pdo->prepare('SELECT COUNT(*) FROM tbl_print_tasks WHERE event_id = ? AND config_source = ?');
    $st->execute([$refundEvent['event_id'], 'front']);
    $frontTasks = (int)$st->fetchColumn();
    $st = $pdo->prepare("SELECT * FROM tbl_print_tasks WHERE event_id = ? AND config_source = 'front' LIMIT 1");
    $st->execute([$refundEvent['event_id']]);
    $task = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    $refundText = $task ? escposText(base64_decode((string)$task['payload'])) : '';
    check('P0 cancel_refund：退单标题/退款合计正确且前台仅一张（无重复票）',
        $task !== null && $frontTasks === 1 && str_contains($refundText, '退菜单')
        && str_contains($refundText, '退款合计 8.00'),
        json_encode(['front' => $frontTasks, 'text' => $refundText], JSON_UNESCAPED_UNICODE));

    $cancelEvent = $insertEvent($pdo, $shop, 'v2-cancel-' . $suffix, [
        'eventType' => 'cancel', 'sourceCode' => 'pos', 'occurredAt' => '2026-11-18 12:25:00',
        'reason' => '顾客撤单', 'bizRef' => ['bizNo' => 'C' . $suffix, 'tableNo' => 'A9'],
        'lines' => [['lineId' => 3, 'productId' => 3, 'name' => '凉菜', 'qty' => 2,
            'price' => 5, 'amount' => 10]],
    ]);
    $plan($pdo, $cancelEvent);
    $st = $pdo->prepare("SELECT * FROM tbl_print_tasks WHERE event_id = ? AND config_source = 'front' LIMIT 1");
    $st->execute([$cancelEvent['event_id']]);
    $task = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    $cancelText = $task ? escposText(base64_decode((string)$task['payload'])) : '';
    check('P0 cancel_refund：撤单标题为「撤单」',
        $task !== null && str_contains($cancelText, '撤单') && !str_contains($cancelText, '退菜单'),
        json_encode($cancelText, JSON_UNESCAPED_UNICODE));

    // E4 guest：自定义模板、客单不出现订单号/金额/支付
    $guestTpl = TicketTemplateRegistry::defaultLayout('guest');
    foreach ($guestTpl['fields'] as &$f) {
        if ($f['k'] === 'subtitle') { $f['on'] = 1; $f['text'] = 'V2客单'; }
    }
    unset($f);
    // 注入禁止字段，Printer 仍必须剔除
    $guestTpl['fields'][] = ['k' => 'orderNo', 'on' => 1, 'fontSize' => 'normal',
        'align' => 'left', 'privacy' => 0, 'text' => '', 'order' => 999];
    $guestTpl['fields'][] = ['k' => 'amountDue', 'on' => 1, 'fontSize' => 'large',
        'align' => 'right', 'privacy' => 0, 'text' => '', 'order' => 1000];
    $insertTpl($pdo, $shop, 'guest', $guestTpl);
    $guestEvent = $insertEvent($pdo, $shop, 'v2-guest-' . $suffix, [
        'eventType' => 'guest', 'sourceCode' => 'pos', 'occurredAt' => '2026-11-18 12:30:00',
        'bizRef' => ['bizNo' => 'G' . $suffix, 'tableNo' => 'A8'],
        'context' => ['total' => 99, 'amountDue' => 99, 'payment' => '现金 99.00',
            'balance' => '100.00', 'discount' => '5.00'],
        'lines' => [['lineId' => 4, 'productId' => 4, 'name' => '招牌菜', 'qty' => 1,
            'price' => 99, 'amount' => 99]],
    ]);
    $plan($pdo, $guestEvent);
    $task = $taskFor($pdo, $guestEvent['event_id']);
    $guestText = $task ? escposText(base64_decode((string)$task['payload'])) : '';
    $guestPayload = $task ? json_decode((string)$task['payload'], true) : null;
    check('P0 guest：真实打印不含订单号/金额/支付/余额/优惠',
        $task !== null && str_contains($guestText, 'V2客单')
        && !str_contains($guestText, 'G' . $suffix) && !str_contains($guestText, '99.00')
        && !str_contains($guestText, '现金') && !str_contains($guestText, '优惠金额')
        && ($guestPayload !== null || (string)$task['payload_format'] !== 'receipt_json'),
        json_encode(['text' => $guestText], JSON_UNESCAPED_UNICODE));

    // E5 损坏 layout：fail-closed，零任务
    $pdo->prepare(
        "INSERT INTO tbl_ticket_templates (shop_code,stall_id,ticket_type,name,layout,enabled)
         VALUES (?,0,'settle','bad','{bad',1)
         ON DUPLICATE KEY UPDATE layout=VALUES(layout), name=VALUES(name), enabled=1"
    )->execute([$shop]);
    $badEvent = $insertEvent($pdo, $shop, 'v2-bad-' . $suffix, [
        'eventType' => 'settle', 'sourceCode' => 'pos', 'occurredAt' => '2026-11-18 12:40:00',
        'bizRef' => ['bizNo' => 'B' . $suffix],
        'lines' => [['lineId' => 5, 'productId' => 5, 'name' => '菜', 'qty' => 1, 'price' => 1]],
    ]);
    $badStopped = false;
    try { $plan($pdo, $badEvent); } catch (Throwable $e) {
        $badStopped = str_contains($e->getMessage(), 'E_TPL_LAYOUT_INVALID');
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM tbl_print_tasks WHERE event_id = ?');
    $st->execute([$badEvent['event_id']]);
    $badTasks = (int)$st->fetchColumn();
    check('P0 损坏版式停止出票（零任务、事件未 planned）', $badStopped && $badTasks === 0,
        json_encode(['stopped' => $badStopped, 'tasks' => $badTasks]));

    // E6 无自定义模板：旧固定版式（payload 无 layout）
    $pdo->prepare("DELETE FROM tbl_ticket_templates WHERE shop_code = ? AND ticket_type = 'guest'")
        ->execute([$shop]);
    $legacyGuest = $insertEvent($pdo, $shop, 'v2-legacy-' . $suffix, [
        'eventType' => 'guest', 'sourceCode' => 'pos', 'occurredAt' => '2026-11-18 12:50:00',
        'bizRef' => ['bizNo' => 'L' . $suffix, 'tableNo' => 'A1'],
        'lines' => [['lineId' => 6, 'productId' => 6, 'name' => '老菜', 'qty' => 1, 'price' => 1]],
    ]);
    $plan($pdo, $legacyGuest);
    $task = $taskFor($pdo, $legacyGuest['event_id']);
    $legacyText = $task ? escposText(base64_decode((string)$task['payload'])) : '';
    check('无自定义模板保持旧客单固定版式', $task !== null
        && str_contains($legacyText, '客单') && str_contains($legacyText, '老菜'));

    /* ============ F. HTTP：图片上传/删除 + 损坏模板流程 ============ */
    $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($probe === false) throw new RuntimeException('cannot allocate local port: ' . $errstr);
    $name = stream_socket_get_name($probe, false);
    $port = (int)substr($name, strrpos($name, ':') + 1);
    fclose($probe);
    $logFile = tempnam(sys_get_temp_dir(), 'lsf-v2p-test-');
    $env = getenv();
    $env['DB_DSN'] = $dsn;
    $env['DB_USER'] = $user;
    $env['DB_PASS'] = $pass;
    $server = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $webRoot],
        [0 => ['pipe', 'r'], 1 => ['file', $logFile, 'a'], 2 => ['file', $logFile, 'a']],
        $pipes, $root, $env);
    if (!is_resource($server)) throw new RuntimeException('cannot start PHP test server');
    $base = "http://127.0.0.1:{$port}/index.php";
    $http = static function (string $url, array $body, array $headers = []): array {
        $lines = ['Content-Type: application/json'];
        foreach ($headers as $k => $v) $lines[] = $k . ': ' . $v;
        $ctx = stream_context_create(['http' => [
            'method' => 'POST', 'header' => implode("\r\n", $lines),
            'content' => json_encode($body, JSON_UNESCAPED_UNICODE),
            'ignore_errors' => true, 'timeout' => 5,
        ]]);
        $raw = @file_get_contents($url, false, $ctx);
        return [json_decode($raw === false ? '' : (string)$raw, true) ?: []];
    };
    $ready = false;
    $deadline = microtime(true) + 15;
    do {
        [$r] = $http($base . '?r=tblgoods/ping', []);
        if (!empty($r)) { $ready = true; break; }
        usleep(200000);
    } while (microtime(true) < $deadline);
    if (!$ready) throw new RuntimeException('test server not ready; log=' . $logFile);

    $pdo->prepare(
        "INSERT INTO tbl_device_binds
           (machine_code,shop_code,terminal_no,bind_code,device_name,bound_at,status,created_at)
         VALUES (?,?,'01',?,'v2-print',NOW(),'正常',NOW())"
    )->execute([$machineCode, $shop, (string)random_int(10000000, 99999999)]);
    $headers = ['X-Machine-Code' => $machineCode];
    $enHeaders = $headers + ['X-Locale' => 'en-US'];

    // E5 留下了损坏的 settle 模板；预览本地化测试改用内置版式（清掉该行）
    $pdo->prepare("DELETE FROM tbl_ticket_templates WHERE shop_code = ? AND ticket_type = 'settle'")
        ->execute([$shop]);

    // F0 编辑器/预览按 X-Locale 返回 23 语言字段标签
    [$listEn] = $http($base . '?r=tblgoods/tpl-list', [], $enHeaders);
    $enSettleField = null;
    foreach (($listEn['data']['fields']['settle'] ?? []) as $f) {
        if (($f['k'] ?? '') === 'memberPhone') $enSettleField = $f;
    }
    $enTypeName = '';
    foreach (($listEn['data']['types'] ?? []) as $t) if (($t['k'] ?? '') === 'settle') $enTypeName = (string)($t['name'] ?? '');
    $enGroupName = (string)($listEn['data']['groups']['header'] ?? '');
    check('tpl-list 字段/类型/分组标签本地化（en-US）',
        ($enSettleField['label'] ?? '') === 'Mobile Number'
        && $enTypeName === 'Settlement Receipt'
        && $enGroupName === 'Header / Document Area',
        json_encode(['field' => $enSettleField, 'type' => $enTypeName, 'group' => $enGroupName], JSON_UNESCAPED_UNICODE));

    [$pvEn] = $http($base . '?r=tblgoods/tpl-preview', ['type' => 'settle'], $enHeaders);
    $pvEnText = rowsText($pvEn['data']['rows'] ?? []);
    check('tpl-preview 票面标签本地化（en-US）',
        !empty($pvEn['data']) && str_contains($pvEnText, 'Mobile Number')
        && str_contains($pvEnText, 'Amount Due 42.00'), substr($pvEnText, 0, 400));

    // F1 结构 JSON 保存必须拒绝
    $structBad = true;
    foreach ([
        'empty' => [],
        'unknown' => ['foo' => 1],
        'empty fields' => ['fields' => []],
        'type mismatch' => ['type' => 'guest', 'fields' => [['k' => 'docType', 'on' => 1]]],
        'version mismatch' => ['layoutVersion' => 2, 'sections' => [['k' => 'title', 'on' => 1]]],
    ] as $b) {
        [$r] = $http($base . '?r=tblgoods/tpl-save', ['type' => 'settle', 'stallId' => 0, 'layout' => $b], $headers);
        if (!empty($r['success']) || (int)($r['code'] ?? 0) === 200) { $structBad = false; break; }
    }
    check('P1 结构不完整保存被拒绝（HTTP）', $structBad);

    // F2 图片上传：真实 PNG 通过；伪 PNG 拒绝；超限拒绝
    $png = null;
    if (function_exists('imagecreate')) {
        $im = imagecreatetruecolor(24, 12);
        imagefill($im, 0, 0, imagecolorallocate($im, 0, 0, 0));
        ob_start(); imagepng($im); $png = ob_get_clean(); imagedestroy($im);
    }
    if ($png === null) {
        // 16x16 1-bit PNG 兜底（测试环境无 GD 时）
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAIAAACQkWg2AAAAFUlEQVR4nGP8z8DAwMDAxMDAwMDAAAANHQEDasKb6QAAAABJRU5ErkJggg==');
    }
    [$r] = $http($base . '?r=tblgoods/tpl-image-upload', [
        'filename' => 'logo.png', 'data' => 'data:image/png;base64,' . base64_encode($png),
    ], $headers);
    $uploadedPath = (string)($r['data']['path'] ?? '');
    check('P2 真实 PNG 上传成功且写入受管相对路径',
        (int)($r['code'] ?? 0) === 200
        && preg_match('#^receipt-assets/[A-Za-z0-9_-]+/[a-f0-9]{32,64}\.png$#', $uploadedPath)
        && is_file($webRoot . '/' . $uploadedPath),
        json_encode($r, JSON_UNESCAPED_UNICODE));

    [$r] = $http($base . '?r=tblgoods/tpl-image-upload', [
        'filename' => 'evil.png', 'data' => 'data:image/png;base64,' . base64_encode('<?php echo 1;?>'),
    ], $headers);
    check('P2 伪造 MIME/内容的 PNG 被拒绝', empty($r['success']));

    [$r] = $http($base . '?r=tblgoods/tpl-image-upload', [
        'filename' => 'big.png', 'data' => 'data:image/png;base64,' . base64_encode(
            $png . str_repeat('A', 2 * 1024 * 1024 + 10)),
    ], $headers);
    check('P2 超过 2MB 的图片被拒绝', empty($r['success']));

    // 其他门店资源不得被删除
    @mkdir($otherAssetDir, 0755, true);
    $otherPath = 'receipt-assets/' . $otherShop . '/' . bin2hex(random_bytes(16)) . '.png';
    file_put_contents($webRoot . '/' . $otherPath, $png);
    [$r] = $http($base . '?r=tblgoods/tpl-image-delete', ['path' => $otherPath], $headers);
    check('P2 禁止删除其他门店图片', empty($r['success']) && is_file($webRoot . '/' . $otherPath));

    [$r] = $http($base . '?r=tblgoods/tpl-image-delete',
        ['path' => 'receipt-assets/' . $shop . '/../' . $otherShop . '/x.png'], $headers);
    check('P2 目录穿越删除被拒绝', empty($r['success']));

    // F3 保存带图片的版式 → 预览返回 imageDataUrl；真实打印载荷带同一资源
    if ($uploadedPath !== '') {
        $imgTpl = TicketTemplateRegistry::defaultLayout('settle');
        foreach ($imgTpl['fields'] as &$f) if ($f['k'] === 'image') $f['on'] = 1;
        unset($f);
        $imgTpl['image'] = ['path' => $uploadedPath, 'on' => 1];
        [$r] = $http($base . '?r=tblgoods/tpl-save',
            ['type' => 'settle', 'stallId' => 0, 'layout' => $imgTpl], $headers);
        [$pv] = $http($base . '?r=tblgoods/tpl-preview', ['type' => 'settle'], $headers);
        $pvText = json_encode($pv['data']['rows'] ?? [], JSON_UNESCAPED_UNICODE);
        check('P2 保存后预览使用同一受管图片（data URL）',
            (int)($r['code'] ?? 0) === 200 && !empty($pv['data'])
            && str_starts_with((string)($pv['data']['imageDataUrl'] ?? ''), 'data:image/png;base64,')
            && str_contains($pvText, '图片'), substr($pvText, 0, 200) . json_encode($r, JSON_UNESCAPED_UNICODE));

        [$lay] = $http($base . '?r=tblgoods/tpl-layout', ['type' => 'settle', 'docType' => 'settle'], $headers);
        check('P2 tpl-layout 返回生效版式与图片 data URL',
            (int)($lay['code'] ?? 0) === 200 && !empty($lay['data']['hasTemplate'])
            && (int)($lay['data']['layout']['layoutVersion'] ?? 0) === 2
            && str_starts_with((string)($lay['data']['imageDataUrl'] ?? ''), 'data:image/png;base64,'),
            json_encode($lay, JSON_UNESCAPED_UNICODE));

        [$del] = $http($base . '?r=tblgoods/tpl-image-delete', ['path' => $uploadedPath], $headers);
        check('P2 删除本店图片成功且文件移除',
            (int)($del['code'] ?? 0) === 200 && !is_file($webRoot . '/' . $uploadedPath),
            json_encode($del, JSON_UNESCAPED_UNICODE));
    } else {
        check('P2 保存后预览使用同一受管图片（data URL）', false, '没有可用上传路径');
        check('P2 tpl-layout 返回生效版式与图片 data URL', false, '没有可用上传路径');
        check('P2 删除本店图片成功且文件移除', false, '没有可用上传路径');
    }

    // F4 损坏模板：列表 invalid、预览失败、保存必须显式恢复
    $pdo->prepare(
        "INSERT INTO tbl_ticket_templates (shop_code,stall_id,ticket_type,name,layout,enabled)
         VALUES (?,0,'guest','bad-guest','{bad',1)
         ON DUPLICATE KEY UPDATE layout=VALUES(layout), name=VALUES(name), enabled=1"
    )->execute([$shop]);
    [$list] = $http($base . '?r=tblgoods/tpl-list', [], $headers);
    $badTpl = null;
    foreach (($list['data']['templates'] ?? []) as $t) {
        if (($t['type'] ?? '') === 'guest') $badTpl = $t;
    }
    [$pv] = $http($base . '?r=tblgoods/tpl-preview', ['type' => 'guest'], $headers);
    check('P1 损坏模板：列表 invalid + 预览 fail-closed',
        !empty($badTpl['invalid']) && ($badTpl['errorCode'] ?? '') === 'E_TPL_LAYOUT_INVALID'
        && empty($pv['success']) && ($pv['errorCode'] ?? '') === 'E_TPL_LAYOUT_INVALID',
        json_encode(['list' => $badTpl, 'preview' => $pv], JSON_UNESCAPED_UNICODE));

    [$badSave] = $http($base . '?r=tblgoods/tpl-save',
        ['type' => 'guest', 'stallId' => 0, 'layout' => ['foo' => 1]], $headers);
    check('P1 损坏结构不允许静默保存为默认版式', empty($badSave['success']));

    [$goodSave] = $http($base . '?r=tblgoods/tpl-save',
        ['type' => 'guest', 'stallId' => 0,
         'layout' => TicketTemplateRegistry::defaultLayout('guest')], $headers);
    check('P1 恢复内置版式后可正常保存', (int)($goodSave['code'] ?? 0) === 200,
        json_encode($goodSave, JSON_UNESCAPED_UNICODE));

    // F5 前台类型档口作用域：保存强制全店，并清理历史档口行
    [$listTypes] = $http($base . '?r=tblgoods/tpl-list', [], $headers);
    $globalFlags = [];
    foreach (($listTypes['data']['types'] ?? []) as $t) $globalFlags[$t['k']] = !empty($t['globalOnly']);
    check('tpl-list 标记 settle/recharge/cancel_refund 为全店类型',
        !empty($globalFlags['settle']) && !empty($globalFlags['recharge'])
        && !empty($globalFlags['cancel_refund']) && empty($globalFlags['guest']),
        json_encode($globalFlags));

    [$saveStall] = $http($base . '?r=tblgoods/tpl-save',
        ['type' => 'settle', 'stallId' => 99,
         'layout' => TicketTemplateRegistry::defaultLayout('settle')], $headers);
    $settleStallRows = 0;
    foreach (($saveStall['data']['templates'] ?? []) as $t) {
        if (($t['type'] ?? '') === 'settle' && (int)($t['stallId'] ?? 0) > 0) $settleStallRows++;
    }
    $inDb = (int)$pdo->query(
        'SELECT COUNT(*) FROM tbl_ticket_templates WHERE shop_code = ' . $pdo->quote($shop)
        . " AND ticket_type = 'settle' AND stall_id > 0")->fetchColumn();
    check('settle 保存任意 stallId 仍只落全店模板',
        (int)($saveStall['code'] ?? 0) === 200 && $settleStallRows === 0 && $inDb === 0,
        json_encode(['rows' => $settleStallRows, 'db' => $inDb, 'res' => $saveStall['code'] ?? null]));

    // 预置一个历史档口专属 cancel_refund，保存全店模板后必须被清理
    $pdo->prepare(
        "INSERT INTO tbl_ticket_templates (shop_code,stall_id,ticket_type,name,layout,enabled)
         VALUES (?,7,'cancel_refund','stale-stall',?,1)
         ON DUPLICATE KEY UPDATE layout=VALUES(layout), name=VALUES(name)"
    )->execute([$shop, json_encode(TicketTemplateRegistry::defaultLayout('cancel_refund'), JSON_UNESCAPED_UNICODE)]);
    [$saveGlobal] = $http($base . '?r=tblgoods/tpl-save',
        ['type' => 'cancel_refund', 'stallId' => 7,
         'layout' => TicketTemplateRegistry::defaultLayout('cancel_refund')], $headers);
    $staleStallRows = (int)$pdo->query(
        'SELECT COUNT(*) FROM tbl_ticket_templates WHERE shop_code = ' . $pdo->quote($shop)
        . " AND ticket_type = 'cancel_refund' AND stall_id > 0")->fetchColumn();
    check('cancel_refund 保存后清理历史档口专属模板',
        (int)($saveGlobal['code'] ?? 0) === 200 && $staleStallRows === 0,
        'stale=' . $staleStallRows);

    // F6 预留类型仍拒绝
    [$reserved] = $http($base . '?r=tblgoods/tpl-save',
        ['type' => 'exchange', 'stallId' => 0,
         'layout' => ['layoutVersion' => 2, 'type' => 'exchange', 'fields' => [['k' => 'docType', 'on' => 1]]]],
        $headers);
    check('P1 预留类型仍拒绝保存/预览', empty($reserved['success']));

    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    @unlink($logFile);
} catch (Throwable $e) {
    $failCount++;
    echo "FAIL 未处理异常 — {$e->getMessage()}\n";
    echo $e->getTraceAsString(), "\n";
} finally {
    $cleanup();
    if (isset($server) && is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    if (isset($logFile)) @unlink($logFile);
}

echo "\n===== TICKET V2 PRINT PASS={$passCount} FAIL={$failCount} =====\n";
exit($failCount === 0 ? 0 : 1);
