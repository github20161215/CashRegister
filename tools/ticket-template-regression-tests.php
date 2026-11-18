<?php

declare(strict_types=1);

/**
 * 小票模板 V2 回归测试（2026-11-17 小票模板需求）。
 *
 * 覆盖：
 *  1. 九页签注册：4 个本轮类型 + kitchen 兼容，其余仅占位；
 *  2. v1 {type,sections} → layoutVersion=2 字段归一化；
 *  3. 字段开关/字号/对齐/顺序/隐私脱敏（预览路径）；
 *  4. 客单不输出金额/支付；
 *  5. 撤单/退单共用模板、标题切换；
 *  6. 充值单金额字段；
 *  7. 未开放类型拒绝保存；
 *  8. 充值单只保存全店模板（stallId 强制 0）。
 *
 * 使用测试库 + 本机 PHP 内置服务器；所有模板/设备绑定在 finally 中删除。
 */

$root = dirname(__DIR__);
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
foreach (['tbl_ticket_templates', 'tbl_device_binds'] as $table) {
    $st = $pdo->prepare('SHOW TABLES LIKE ?');
    $st->execute([$table]);
    if (!$st->fetchColumn()) {
        fwrite(STDERR, "SKIP: test DB is missing {$table}\n");
        exit(2);
    }
}

$testStart = date('Y-m-d H:i:s');
$suffix = strtoupper(bin2hex(random_bytes(3)));
$shop = 'T-TPL-' . $suffix;
$machineCode = 'TPL' . $suffix;
$cleanup = static function (PDO $pdo, string $shopCode, string $machineCode, string $testStart): void {
    $pdo->prepare('DELETE FROM tbl_ticket_templates WHERE shop_code = ?')->execute([$shopCode]);
    $pdo->prepare('DELETE FROM tbl_device_binds WHERE machine_code = ?')->execute([$machineCode]);
    // 模板保存审计日志（tbl_op_logs 无 shop_code）：按测试开始时间清理，避免残留
    try {
        $pdo->prepare("DELETE FROM tbl_op_logs
                        WHERE action IN ('小票模板', '小票模板图片') AND created_at >= ?")
            ->execute([$testStart]);
    } catch (Throwable $e) {
        // 旧测试库可能没有 tbl_op_logs：忽略
    }
};
$cleanup($pdo, $shop, $machineCode, $testStart);

$probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($probe === false) {
    fwrite(STDERR, "SKIP: cannot allocate a local test port: {$errstr}\n");
    exit(2);
}
$name = stream_socket_get_name($probe, false);
$port = (int)substr($name, strrpos($name, ':') + 1);
fclose($probe);

$logFile = tempnam(sys_get_temp_dir(), 'lsf-tpl-test-');
$env = getenv();
$env['DB_DSN'] = $dsn;
$env['DB_USER'] = $user;
$env['DB_PASS'] = $pass;
$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $root . '/backend-interface-yii2.0.55/web'],
    [0 => ['pipe', 'r'], 1 => ['file', $logFile, 'a'], 2 => ['file', $logFile, 'a']],
    $pipes,
    $root,
    $env);
if (!is_resource($server)) {
    @unlink($logFile);
    fwrite(STDERR, "SKIP: cannot start the PHP test server\n");
    exit(2);
}

$base = "http://127.0.0.1:{$port}/index.php";
$passCount = 0;
$failCount = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $passCount, $failCount;
    if ($ok) { $passCount++; echo "PASS {$name}\n"; }
    else { $failCount++; echo "FAIL {$name}" . ($detail !== '' ? " — {$detail}" : ''), "\n"; }
}

/** @return array{0:int,1:array} */
function httpJson(string $url, array $body, array $headers = []): array
{
    $lines = ['Content-Type: application/json'];
    foreach ($headers as $k => $v) $lines[] = $k . ': ' . $v;
    $ctx = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => implode("\r\n", $lines),
        'content' => json_encode($body, JSON_UNESCAPED_UNICODE),
        'ignore_errors' => true,
        'timeout' => 5,
    ]]);
    $raw = @file_get_contents($url, false, $ctx);
    $status = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $status = (int)$m[1];
    }
    return [$status, json_decode($raw === false ? '' : (string)$raw, true) ?: []];
}

function waitForPing(string $base, int $timeoutSeconds = 15): bool
{
    $deadline = microtime(true) + $timeoutSeconds;
    do {
        [$status] = httpJson($base . '?r=tblgoods/ping', []);
        if ($status === 200) return true;
        usleep(200000);
    } while (microtime(true) < $deadline);
    return false;
}

function rowsText(array $rows): string
{
    $out = [];
    foreach ($rows as $r) $out[] = (string)($r['t'] ?? '');
    return implode("\n", $out);
}

function findField(array $layout, string $key): ?array
{
    foreach (($layout['fields'] ?? []) as $f) {
        if (($f['k'] ?? '') === $key) return $f;
    }
    return null;
}

try {
    if (!waitForPing($base)) {
        check('PHP 测试服务器启动', false, 'ping timeout; log=' . $logFile);
        throw new RuntimeException('server not ready');
    }
    check('PHP 测试服务器启动', true);

    $pdo->prepare(
        "INSERT INTO tbl_device_binds
           (machine_code,shop_code,terminal_no,bind_code,device_name,bound_at,status,created_at)
         VALUES (?,?,'01',?,'tpl-regression',NOW(),'正常',NOW())"
    )->execute([$machineCode, $shop, (string)random_int(10000000, 99999999)]);
    $headers = ['X-Machine-Code' => $machineCode];

    /* 1. 九页签与默认版式 */
    [$s, $list] = httpJson($base . '?r=tblgoods/tpl-list', [], $headers);
    $data = $list['data'] ?? [];
    $types = $data['types'] ?? [];
    $keys = array_column($types, 'k');
    $implemented = [];
    foreach ($types as $t) if (!empty($t['implemented'])) $implemented[] = $t['k'];
    $reserved = ['exchange', 'takeaway_merchant', 'takeaway_customer', 'takeaway_kitchen'];
    check('九页签注册完整', $s === 200 && count($types) === 9 && count(array_intersect($reserved, $keys)) === 4,
        json_encode($keys));
    check('本轮四类 + kitchen 已开放',
        count(array_intersect(['settle', 'guest', 'cancel_refund', 'recharge', 'kitchen'], $implemented)) === 5,
        json_encode($implemented));
    check('默认版式含 kitchen(sections) + 四类(v2)',
        isset($data['defaults']['kitchen']['sections']) && count($data['defaults']['kitchen']['sections']) > 0
        && (int)($data['defaults']['settle']['layoutVersion'] ?? 0) === 2
        && (int)($data['defaults']['guest']['layoutVersion'] ?? 0) === 2
        && (int)($data['defaults']['cancel_refund']['layoutVersion'] ?? 0) === 2
        && (int)($data['defaults']['recharge']['layoutVersion'] ?? 0) === 2,
        json_encode(array_keys($data['defaults'] ?? [])));

    $settleLayout = $data['defaults']['settle'];
    $guestLayout = $data['defaults']['guest'];
    $cancelLayout = $data['defaults']['cancel_refund'];
    $rechargeLayout = $data['defaults']['recharge'];

    /* 2. 结账单：会员、金额、支付；隐私脱敏 */
    [$s, $pv] = httpJson($base . '?r=tblgoods/tpl-preview',
        ['type' => 'settle', 'layout' => $settleLayout, 'echo' => 1], $headers);
    $text = rowsText($pv['data']['rows'] ?? []);
    check('结账单预览含单据头/会员/应付/支付',
        $s === 200 && str_contains($text, '结账单') && str_contains($text, '会员卡号')
        && str_contains($text, '应付金额 42.00') && str_contains($text, '支付信息 微信支付 42.00'),
        $text);

    $privacyLayout = $settleLayout;
    foreach ($privacyLayout['fields'] as &$f) {
        if (in_array($f['k'], ['memberCardNo', 'memberFaceNo', 'memberName', 'memberPhone'], true)) {
            $f['privacy'] = 1;
        }
    }
    unset($f);
    [$s, $pv] = httpJson($base . '?r=tblgoods/tpl-preview',
        ['type' => 'settle', 'layout' => $privacyLayout], $headers);
    $text = rowsText($pv['data']['rows'] ?? []);
    check('结账单隐私字段服务端脱敏',
        $s === 200 && str_contains($text, '6222********7890') && str_contains($text, '138****8000')
        && str_contains($text, '张**') && !str_contains($text, '13800138000')
        && !str_contains($text, '张三丰') && !str_contains($text, '6222021234567890'),
        $text);

    /* 2.1 字段顺序：footer 移到第一位后预览/回传顺序保持一致 */
    $reorder = $settleLayout;
    $footerField = null;
    $rest = [];
    foreach ($reorder['fields'] as $f) {
        if (($f['k'] ?? '') === 'footer') $footerField = $f;
        else $rest[] = $f;
    }
    array_unshift($rest, $footerField);
    $reorder['fields'] = $rest;
    [$s, $pv] = httpJson($base . '?r=tblgoods/tpl-preview',
        ['type' => 'settle', 'layout' => $reorder], $headers);
    $firstRow = (string)($pv['data']['rows'][0]['t'] ?? '');
    $firstKey = (string)(($pv['data']['layout']['fields'][0]['k'] ?? ''));
    check('字段顺序按编辑器提交顺序生效',
        $s === 200 && $firstKey === 'footer' && str_contains($firstRow, '谢谢光临'),
        json_encode(['firstKey' => $firstKey, 'firstRow' => $firstRow]));

    /* 3. 客单不得输出金额/支付（即使注入金额字段也会被归一化丢弃） */
    $guestLayoutInjected = $guestLayout;
    $guestLayoutInjected['fields'][] = ['k' => 'amountDue', 'on' => 1, 'fontSize' => 'large', 'align' => 'right', 'privacy' => 0, 'text' => '', 'order' => 999];
    $guestLayoutInjected['fields'][] = ['k' => 'payment', 'on' => 1, 'fontSize' => 'normal', 'align' => 'left', 'privacy' => 0, 'text' => '', 'order' => 1000];
    [$s, $pv] = httpJson($base . '?r=tblgoods/tpl-preview',
        ['type' => 'guest', 'layout' => $guestLayoutInjected], $headers);
    $text = rowsText($pv['data']['rows'] ?? []);
    $normalizedGuest = $pv['data']['layout'] ?? [];
    check('客单不输出金额/支付（注入字段被丢弃）',
        $s === 200 && str_contains($text, '取餐号 B-004') && str_contains($text, '共 3 件')
        && !str_contains($text, '应付金额') && !str_contains($text, '42.00')
        && !str_contains($text, '支付信息') && findField($normalizedGuest, 'amountDue') === null
        && findField($normalizedGuest, 'payment') === null,
        $text);

    /* 3.1 客单字段矩阵不得含 orderNo */
    check('客单字段矩阵移除订单号',
        findField($guestLayout, 'orderNo') === null,
        json_encode(array_column($guestLayout['fields'] ?? [], 'k')));

    /* 3.2 字号 small/normal/large 由字段配置决定，不被票据类型强制覆盖 */
    $sizeLayout = $settleLayout;
    foreach ($sizeLayout['fields'] as &$f) {
        if ($f['k'] === 'docType') $f['fontSize'] = 'small';
        if ($f['k'] === 'amountDue') $f['fontSize'] = 'normal';
        if ($f['k'] === 'shopName') $f['fontSize'] = 'large';
    }
    unset($f);
    [$s, $pv] = httpJson($base . '?r=tblgoods/tpl-preview',
        ['type' => 'settle', 'layout' => $sizeLayout], $headers);
    $sizeOf = [];
    foreach (($pv['data']['rows'] ?? []) as $row) {
        $t = (string)($row['t'] ?? '');
        if (str_starts_with($t, '结账单')) $sizeOf['docType'] = $row['size'] ?? '';
        if (str_starts_with($t, '应付金额')) $sizeOf['amountDue'] = $row['size'] ?? '';
        if (str_starts_with($t, '示范门店')) $sizeOf['shopName'] = $row['size'] ?? '';
    }
    check('字号配置生效（small/normal/large 不被类型强制覆盖）',
        $s === 200 && ($sizeOf['docType'] ?? '') === 'small'
        && ($sizeOf['amountDue'] ?? '') === 'normal'
        && ($sizeOf['shopName'] ?? '') === 'large',
        json_encode($sizeOf));

    /* 3.3 图片路径：绝对路径/URL/穿越全部拒绝，受管相对路径允许 */
    $badPaths = ['C:/tmp/x.png', '/abs/x.png', 'http://evil/x.png', 'receipt-assets/../x.png',
        'receipt-assets/SH-0001/ABCDEF1234567890.png', 'receipt-assets/SH-0001/abcdef1234567890.gif'];
    $badOk = true;
    $badDetail = '';
    foreach ($badPaths as $badPath) {
        $badLayout = $settleLayout;
        $badLayout['image'] = ['path' => $badPath, 'on' => 1];
        [$sBad, $rBad] = httpJson($base . '?r=tblgoods/tpl-save',
            ['type' => 'settle', 'stallId' => 0, 'layout' => $badLayout], $headers);
        $isOk = $sBad === 200
            && ((int)($rBad['code'] ?? 0) === 200 || !empty($rBad['success']));
        if ($isOk) {
            $badOk = false;
            $badDetail = $badPath . ' => ' . json_encode($rBad, JSON_UNESCAPED_UNICODE);
            break;
        }
    }
    check('非受管图片路径全部拒绝', $badOk, $badDetail ?? json_encode($badPaths));
    $goodLayout = $settleLayout;
    $goodLayout['image'] = ['path' => 'receipt-assets/Shop-1/abcdef1234567890.png', 'on' => 1];
    [$sGood, $rGood] = httpJson($base . '?r=tblgoods/tpl-save',
        ['type' => 'settle', 'stallId' => 0, 'layout' => $goodLayout], $headers);
    check('受管相对图片路径允许保存',
        $sGood === 200 && (int)($rGood['code'] ?? 0) === 200,
        json_encode(['code' => $rGood['code'] ?? null, 'message' => $rGood['message'] ?? '']));

    /* 4. 撤单/退单共用模板，标题切换 */
    [$s1, $pv1] = httpJson($base . '?r=tblgoods/tpl-preview',
        ['type' => 'cancel_refund', 'docType' => 'cancel', 'layout' => $cancelLayout], $headers);
    [$s2, $pv2] = httpJson($base . '?r=tblgoods/tpl-preview',
        ['type' => 'cancel_refund', 'docType' => 'refund', 'layout' => $cancelLayout], $headers);
    $t1 = rowsText($pv1['data']['rows'] ?? []);
    $t2 = rowsText($pv2['data']['rows'] ?? []);
    check('撤单/退单共用模板且标题切换',
        $s1 === 200 && $s2 === 200 && str_contains($t1, '撤单') && str_contains($t2, '退菜单')
        && str_contains($t2, '退款合计 8.00') && str_contains($t2, '退款方式 原路退回')
        && str_contains($t2, '订单时间'),
        $t1 . ' || ' . $t2);

    /* 5. 充值单金额字段 */
    [$s, $pv] = httpJson($base . '?r=tblgoods/tpl-preview',
        ['type' => 'recharge', 'layout' => $rechargeLayout], $headers);
    $text = rowsText($pv['data']['rows'] ?? []);
    check('充值单包含本金/赠送/到账/支付',
        $s === 200 && str_contains($text, '充值单') && str_contains($text, '充值金额 100.00')
        && str_contains($text, '赠送金额 10.00') && str_contains($text, '到账金额 110.00')
        && str_contains($text, '支付信息 现金 100.00'),
        $text);

    /* 6. 保存：撤退单自定义副标题 + 充值单强制全店 */
    $cancelCustom = $cancelLayout;
    foreach ($cancelCustom['fields'] as &$f) {
        if ($f['k'] === 'subtitle') { $f['on'] = 1; $f['text'] = '自定义副标题'; }
    }
    unset($f);
    [$s, $save] = httpJson($base . '?r=tblgoods/tpl-save',
        ['type' => 'cancel_refund', 'stallId' => 0, 'layout' => $cancelCustom], $headers);
    check('保存撤退单模板成功', $s === 200 && (int)($save['code'] ?? 0) === 200,
        json_encode(['code' => $save['code'] ?? null, 'message' => $save['message'] ?? '']));

    [$s, $pv] = httpJson($base . '?r=tblgoods/tpl-preview',
        ['type' => 'cancel_refund'], $headers);
    $text = rowsText($pv['data']['rows'] ?? []);
    check('已保存模板被预览使用（自定义副标题）',
        $s === 200 && str_contains($text, '自定义副标题'), $text);

    [$s, $save] = httpJson($base . '?r=tblgoods/tpl-save',
        ['type' => 'recharge', 'stallId' => 12, 'layout' => $rechargeLayout], $headers);
    $savedRecharge = null;
    foreach (($save['data']['templates'] ?? []) as $tpl) {
        if (($tpl['type'] ?? '') === 'recharge') $savedRecharge = $tpl;
    }
    check('充值单只保存全店模板（stallId 强制 0）',
        $s === 200 && (int)($save['code'] ?? 0) === 200
        && $savedRecharge !== null && (int)$savedRecharge['stallId'] === 0,
        json_encode($savedRecharge));

    /* 7. 未开放类型拒绝保存 */
    [$s, $save] = httpJson($base . '?r=tblgoods/tpl-save',
        ['type' => 'exchange', 'layout' => []], $headers);
    check('未开放类型拒绝保存', $s === 200 && empty($save['success']),
        json_encode(['success' => $save['success'] ?? null, 'message' => $save['message'] ?? '']));

    /* 7.1 损坏 JSON：列表标记 invalid，预览明确失败，不回落默认版式 */
    $pdo->prepare(
        "INSERT INTO tbl_ticket_templates (shop_code,stall_id,ticket_type,name,layout,enabled)
         VALUES (?,0,'settle','损坏JSON','{not-json',1)
         ON DUPLICATE KEY UPDATE layout=VALUES(layout), name=VALUES(name)"
    )->execute([$shop]);
    [$s, $list] = httpJson($base . '?r=tblgoods/tpl-list', [], $headers);
    $badTpl = null;
    foreach (($list['data']['templates'] ?? []) as $tpl) {
        if (($tpl['type'] ?? '') === 'settle') $badTpl = $tpl;
    }
    [$s2, $pvBad] = httpJson($base . '?r=tblgoods/tpl-preview',
        ['type' => 'settle'], $headers);
    check('损坏 JSON：列表标记 invalid 且预览明确失败',
        $s === 200 && !empty($badTpl['invalid'])
        && ($badTpl['errorCode'] ?? '') === 'E_TPL_LAYOUT_INVALID'
        && $s2 === 200 && empty($pvBad['success'])
        && ($pvBad['errorCode'] ?? '') === 'E_TPL_LAYOUT_INVALID',
        json_encode(['list' => $badTpl, 'preview' => $pvBad]));

    /* 8. 旧版 guest sections → v2 归一化 */
    $v1 = json_encode(['type' => 'guest', 'sections' => [
        ['k' => 'title', 'on' => 1, 'align' => 'c', 'big' => 1, 'text' => ''],
        ['k' => 'table', 'on' => 1, 'align' => 'l', 'big' => 0, 'text' => ''],
        ['k' => 'time', 'on' => 1, 'align' => 'l', 'big' => 0, 'text' => ''],
        ['k' => 'stall', 'on' => 1, 'align' => 'c', 'big' => 0, 'text' => ''],
        ['k' => 'items', 'on' => 1, 'align' => 'l', 'big' => 0, 'text' => ''],
        ['k' => 'total', 'on' => 1, 'align' => 'r', 'big' => 0, 'text' => ''],
        ['k' => 'footer', 'on' => 1, 'align' => 'c', 'big' => 0, 'text' => ''],
    ]], JSON_UNESCAPED_UNICODE);
    $pdo->prepare(
        "INSERT INTO tbl_ticket_templates (shop_code,stall_id,ticket_type,name,layout,enabled)
         VALUES (?,0,'guest','v1回归',?,1)
         ON DUPLICATE KEY UPDATE layout=VALUES(layout), name=VALUES(name)"
    )->execute([$shop, $v1]);
    [$s, $list] = httpJson($base . '?r=tblgoods/tpl-list', [], $headers);
    $guestTpl = null;
    foreach (($list['data']['templates'] ?? []) as $tpl) {
        if (($tpl['type'] ?? '') === 'guest' && (int)$tpl['stallId'] === 0) $guestTpl = $tpl;
    }
    $layout = $guestTpl['layout'] ?? [];
    check('旧版 guest sections 归一化为 layoutVersion=2',
        $s === 200 && (int)($layout['layoutVersion'] ?? 0) === 2
        && findField($layout, 'docType') !== null && findField($layout, 'tableNo') !== null
        && findField($layout, 'operatedAt') !== null && findField($layout, 'source') !== null
        && findField($layout, 'itemCount') !== null
        && (int)(findField($layout, 'docType')['on'] ?? 0) === 1
        && (findField($layout, 'docType')['fontSize'] ?? '') === 'large',
        json_encode($layout, JSON_UNESCAPED_UNICODE));
} catch (Throwable $e) {
    $failCount++;
    echo "FAIL 未处理异常 — {$e->getMessage()}\n";
} finally {
    $cleanup($pdo, $shop, $machineCode, $testStart);
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    @unlink($logFile);
}

echo "\n===== TICKET TEMPLATE PASS={$passCount} FAIL={$failCount} =====\n";
exit($failCount === 0 ? 0 : 1);
