<?php

declare(strict_types=1);

/**
 * 会员开卡权益 / 手工赠送回归测试（隔离库 + 真实 HTTP）。
 *
 * 覆盖 2026-11-16 反馈：
 *   1. 未配置活动时，开卡预览不再返回硬编码生日券；
 *   2. 开卡默认不发短信（notifySms 必须显式开启）；
 *   3. 店长/管理员可手工填写赠送金额，本金+赠送一起入余额；
 *   4. 收银员无手工赠送权限；
 *   5. 手工赠送与储值活动互斥；
 *   6. 同一 clientActionId 重试不重复入账。
 *
 * 用法：
 *   M1_TEST_USER=wsluser M1_TEST_PASS=wsluser php tools/member-benefit-tests.php
 */

$root = dirname(__DIR__);
$dsnBase = getenv('M1_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('M1_TEST_USER') ?: '';
$pass = getenv('M1_TEST_PASS') ?: '';
if ($user === '') {
    fwrite(STDERR, "M1_TEST_USER is required\n");
    exit(2);
}

const TEST_DB = 'cashreg_member_benefit_test';
const PORT = 8896;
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

$pdo->exec("INSERT INTO tbl_sys_shop_info(shop_name,shop_code,business_type,business_hours)
            VALUES('测试店','" . SHOP . "','中餐','00:00-23:59')");
$pdo->exec("INSERT INTO tbl_cashiers(employee_no,name,phone,password_hash,role,shop_code,status,must_change_password,token,token_expires_at)
            VALUES('MGR','店长','13800000001','x','管理员','" . SHOP . "','正常',0,'token-mgr','2030-01-01 00:00:00'),
                  ('CLERK','收银员','13800000002','x','收银员','" . SHOP . "','正常',0,'token-clerk','2030-01-01 00:00:00')");
$pdo->exec("INSERT INTO tbl_members(shop_code,card_no,name,phone,level,balance,gift_balance,recharge_total,gift_total,status)
            VALUES('" . SHOP . "','M-0001','测试会员','13700000000','普通',0,0,0,0,'正常')");
$memberId = (int)$pdo->lastInsertId();
$today = date('m-d');
$pdo->exec("UPDATE tbl_members SET birthday='" . date('Y') . '-' . $today . "' WHERE id=" . $memberId);

putenv('DB_DSN=' . $dsnBase . ';dbname=' . TEST_DB . ';charset=utf8mb4');
putenv('DB_USER=' . $user);
putenv('DB_PASS=' . $pass);
$web = $root . '/backend-interface-yii2.0.55/web';
$cmd = [PHP_BINARY, '-S', '127.0.0.1:' . PORT, '-t', $web, $web . '/index.php'];
$proc = proc_open($cmd, [
    0 => ['pipe', 'r'], 1 => ['file', sys_get_temp_dir() . '/member-benefit-test.out', 'a'],
    2 => ['file', sys_get_temp_dir() . '/member-benefit-test.err', 'a'],
], $pipes, $root);
if (!is_resource($proc) || !waitForServer()) {
    fwrite(STDERR, "failed to start test server\n");
    exit(2);
}

try {
    // 1. 未配置活动：不返回生日券
    $rules = httpPost('tblgoods/member-coupon-rules', [], ['Authorization' => 'Bearer token-mgr']);
    check('未配置活动时不返回开卡权益',
        isset($rules['data']['rules']) && count((array)$rules['data']['rules']) === 0,
        json_encode($rules, JSON_UNESCAPED_UNICODE));

    // 2. 生日当天开卡：不自动发券、不发短信
    $beforeCoupons = (int)$pdo->query("SELECT COUNT(*) FROM tbl_member_coupons")->fetchColumn();
    $created = httpPost('tblgoods/member-create', [
        'phone' => '13700000001', 'name' => '生日会员', 'gender' => '保密',
        'birthday' => date('Y-m-d'), 'level' => '普通', 'syncDining' => true,
        'operatorNo' => 'MGR',
    ], ['Authorization' => 'Bearer token-mgr']);
    check('生日当天开卡成功', !empty($created['success']),
        json_encode($created, JSON_UNESCAPED_UNICODE));
    $afterCoupons = (int)$pdo->query("SELECT COUNT(*) FROM tbl_member_coupons")->fetchColumn();
    check('未配置活动不自动发券', $afterCoupons === $beforeCoupons,
        "before={$beforeCoupons} after={$afterCoupons}");
    check('开卡默认不发短信', empty($created['data']['smsSent']),
        json_encode($created['data'] ?? [], JSON_UNESCAPED_UNICODE));

    // 3. 店长手工赠送：本金 + 赠送一起入余额
    $recharge = httpPost('tblgoods/member-recharge', [
        'memberId' => $memberId, 'amount' => 100, 'manualGift' => 20,
        'payMethod' => '现金', 'clientActionId' => 'manual-gift-1', 'operatorNo' => 'MGR',
    ], ['Authorization' => 'Bearer token-mgr']);
    check('店长手工赠送充值成功', !empty($recharge['success']),
        json_encode($recharge, JSON_UNESCAPED_UNICODE));
    $m = $pdo->query("SELECT balance,gift_balance,gift_total,recharge_total FROM tbl_members WHERE id=" . $memberId)->fetch();
    check('余额 = 本金 100 + 赠送 20', round((float)$m['balance'], 2) === 120.0,
        json_encode($m, JSON_UNESCAPED_UNICODE));
    check('赠送账本与累计赠送正确', round((float)$m['gift_balance'], 2) === 20.0
        && round((float)$m['gift_total'], 2) === 20.0, json_encode($m, JSON_UNESCAPED_UNICODE));
    $log = $pdo->query("SELECT principal_amount,gift_amount,promotion_name,client_action_id
                          FROM tbl_member_logs WHERE member_id={$memberId} AND client_action_id='manual-gift-1'")->fetch();
    check('充值流水记录本金/赠送/手工来源', $log && round((float)$log['principal_amount'], 2) === 100.0
        && round((float)$log['gift_amount'], 2) === 20.0
        && $log['promotion_name'] === '手工赠送', json_encode($log, JSON_UNESCAPED_UNICODE));

    // 4. 同一幂等键重复请求：不重复入账
    $dup = httpPost('tblgoods/member-recharge', [
        'memberId' => $memberId, 'amount' => 100, 'manualGift' => 20,
        'payMethod' => '现金', 'clientActionId' => 'manual-gift-1', 'operatorNo' => 'MGR',
    ], ['Authorization' => 'Bearer token-mgr']);
    $m2 = $pdo->query("SELECT balance FROM tbl_members WHERE id=" . $memberId)->fetch();
    check('重复请求返回首次快照且不重复加钱', !empty($dup['success'])
        && round((float)$m2['balance'], 2) === 120.0, json_encode($m2, JSON_UNESCAPED_UNICODE));

    // 5. 收银员无手工赠送权限
    $denied = httpPost('tblgoods/member-recharge', [
        'memberId' => $memberId, 'amount' => 10, 'manualGift' => 5,
        'payMethod' => '现金', 'clientActionId' => 'manual-gift-2', 'operatorNo' => 'CLERK',
    ], ['Authorization' => 'Bearer token-clerk']);
    check('收银员手工赠送被拒绝', empty($denied['success'])
        && strpos((string)($denied['message'] ?? ''), '店长') !== false,
        json_encode($denied, JSON_UNESCAPED_UNICODE));

    // 6. 手工赠送与活动档位互斥
    $conflict = httpPost('tblgoods/member-recharge', [
        'memberId' => $memberId, 'amount' => 10, 'manualGift' => 5, 'promoId' => 1,
        'payMethod' => '现金', 'clientActionId' => 'manual-gift-3', 'operatorNo' => 'MGR',
    ], ['Authorization' => 'Bearer token-mgr']);
    check('手工赠送与活动档位互斥', empty($conflict['success']),
        json_encode($conflict, JSON_UNESCAPED_UNICODE));

    // 7. 会员列表：当天生日会员 + 空券规则，不再 500
    $list1 = httpPost('tblgoods/memberslist', [], ['Authorization' => 'Bearer token-mgr']);
    check('生日会员+空券规则：memberslist 200',
        (int)($list1['code'] ?? 0) === 200 && is_array($list1['data'] ?? null),
        json_encode($list1, JSON_UNESCAPED_UNICODE));
    check('会员列表仍返回会员数据',
        is_array($list1['data'] ?? null) && count($list1['data']) >= 1,
        'count=' . (is_array($list1['data'] ?? null) ? count($list1['data']) : -1));

    // 8. 会员列表：无当天生日会员 + 空券规则，仍返回 200
    $pdo->exec("UPDATE tbl_members SET birthday='2000-01-01'");
    $list2 = httpPost('tblgoods/memberslist', [], ['Authorization' => 'Bearer token-mgr']);
    check('无生日会员+空券规则：memberslist 200',
        (int)($list2['code'] ?? 0) === 200 && is_array($list2['data'] ?? null),
        json_encode($list2, JSON_UNESCAPED_UNICODE));

    // 9. 券扫发内部异常：会员列表仍 200，并记录 Yii warning
    $pdo->exec("UPDATE tbl_members SET birthday=DATE_FORMAT(CURDATE(), '%Y-%m-%d')");
    $logFile = $root . '/backend-interface-yii2.0.55/runtime/logs/app.log';
    $pdo->exec("RENAME TABLE tbl_member_coupons TO tbl_member_coupons_sweep_test");
    try {
        $list3 = httpPost('tblgoods/memberslist', [], ['Authorization' => 'Bearer token-mgr']);
    } finally {
        $pdo->exec("RENAME TABLE tbl_member_coupons_sweep_test TO tbl_member_coupons");
    }
    check('券扫发异常：memberslist 仍 200',
        (int)($list3['code'] ?? 0) === 200 && is_array($list3['data'] ?? null),
        json_encode($list3, JSON_UNESCAPED_UNICODE));
    $logTail = '';
    if (is_file($logFile)) {
        $fh = fopen($logFile, 'rb');
        if ($fh) {
            $size = (int)filesize($logFile);
            fseek($fh, max(0, $size - 65536));
            $logTail = (string)stream_get_contents($fh);
            fclose($fh);
        }
    }
    check('券扫发异常记录 Yii warning',
        strpos($logTail, 'memberslist coupon sweep failed') !== false,
        'log=' . substr($logTail, -300));
} finally {
    proc_terminate($proc);
    proc_close($proc);
}

echo "\n===== MEMBER BENEFIT PASS={$passCount} FAIL={$failCount} =====\n";
exit($failCount === 0 ? 0 : 1);
