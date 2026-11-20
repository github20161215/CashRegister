<?php

declare(strict_types=1);

/**
 * print-task-poll 认领次数下发回归（2026-11-20）。
 *
 * 背景：打印代理本地台账把 t.Copies 当成 attempt 写入，台账无法区分
 * 「第几次认领」与「打印份数」。poll 现在必须同时下发：
 *   attempts = 本次认领是第几次（首次 1，重认领递增）
 *   copies   = 打印份数（1..5）
 *
 * 覆盖：
 *   1. 首次认领：tasks[].attempts=1、copies=2，数据库 attempts=1；
 *   2. 同任务再次认领：tasks[].attempts=2、copies=2，数据库 attempts=2。
 *
 * 隔离库：cashreg_print_task_poll_test（每次重跑重建；通过后删除）。
 * 用法：M1_TEST_USER=wsluser M1_TEST_PASS=wsluser php tools/print-task-poll-tests.php
 */

$root = dirname(__DIR__);
$dsnBase = getenv('M1_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('M1_TEST_USER') ?: '';
$pass = getenv('M1_TEST_PASS') ?: '';
if ($user === '') {
    fwrite(STDERR, "M1_TEST_USER is required\n");
    exit(2);
}

const TEST_DB = 'cashreg_print_task_poll_test';
const SHOP = 'SH-POLL-01';
const MACHINE = 'POLLTEST01';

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

/** 引号感知拆分 SQL（与 print-planner-stall-tests.php 同源）。 */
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

$base = new PDO($dsnBase, $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
]);
$base->exec('DROP DATABASE IF EXISTS `' . TEST_DB . '`');
$base->exec('CREATE DATABASE `' . TEST_DB . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci');
runFile($base, TEST_DB, $root . '/db/schema.sql');

defined('YII_DEBUG') or define('YII_DEBUG', false);
defined('YII_ENV') or define('YII_ENV', 'test');
require $root . '/backend-interface-yii2.0.55/vendor/autoload.php';
require $root . '/backend-interface-yii2.0.55/vendor/yiisoft/yii2/Yii.php';

$dsn = $dsnBase . ';dbname=' . TEST_DB;
$config = require $root . '/backend-interface-yii2.0.55/config/web.php';
$config['components']['db'] = [
    'class' => \yii\db\Connection::class,
    'dsn' => $dsn, 'username' => $user, 'password' => $pass, 'charset' => 'utf8mb4',
];
new \yii\web\Application($config);

$pdo = \Yii::$app->db->getMasterPdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$now = date('Y-m-d H:i:s');

$pdo->exec("INSERT INTO tbl_sys_shop_info(shop_name,shop_code) VALUES('Poll 测试店','" . SHOP . "')");
$pdo->exec("INSERT INTO tbl_shop_settings(shop_code,skey,svalue,updated_at)
            VALUES('" . SHOP . "','print_mode','cloud','" . $now . "')");
$pdo->exec("INSERT INTO tbl_device_binds(machine_code,shop_code,terminal_no,bind_code,device_name,bound_at,status,created_at)
            VALUES('" . MACHINE . "','" . SHOP . "','01','POLL','poll 测试','" . $now . "','正常','" . $now . "')");
$pdo->exec("INSERT INTO tbl_printers(shop_code,name,type,connection,address,status,enabled,is_default)
            VALUES('" . SHOP . "','Poll 网口机','厨打机','网口','192.0.2.10:9100','在线',1,1)");
$printerId = (int)$pdo->lastInsertId();

$payload = base64_encode("\x1B@POLL");
$st = $pdo->prepare(
    'INSERT INTO tbl_print_tasks(shop_code,doc_type,ref,event_id,target_key,ticket_type,split_bucket,
        route,printer_id,target_ip,target_port,payload,payload_format,payload_version,
        copies,status,attempts,next_try_at,exec_state,created_at)
     VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
$st->execute([SHOP, 'make', 'POLL-REF', 'ev_poll_' . bin2hex(random_bytes(6)), 'stall:1', 'make', 'all',
    'net', $printerId, '192.0.2.10', 9100, $payload, 'escpos_raw', 1,
    2, 'pending', 0, null, 'none', $now]);
$taskId = (int)$pdo->lastInsertId();

\Yii::$app->request->headers->set('X-Machine-Code', MACHINE);
$controller = new \app\controllers\TblgoodsController('tblgoods', \Yii::$app);

function poll(\yii\web\Controller $controller, int $taskId): array
{
    \Yii::$app->request->setRawBody(json_encode(['max' => 5], JSON_UNESCAPED_UNICODE));
    $resp = $controller->actionPrintTaskPoll();
    foreach ((array)($resp['data']['tasks'] ?? []) as $t) {
        if ((int)($t['id'] ?? 0) === $taskId) return $t;
    }
    return [];
}

$first = poll($controller, $taskId);
$dbAttempts1 = (int)$pdo->query('SELECT attempts FROM tbl_print_tasks WHERE id=' . $taskId)->fetchColumn();
check('首次认领下发 attempts=1（不是份数）',
    (int)($first['attempts'] ?? -1) === 1, json_encode($first, JSON_UNESCAPED_UNICODE));
check('首次认领下发 copies=2',
    (int)($first['copies'] ?? -1) === 2, json_encode($first, JSON_UNESCAPED_UNICODE));
check('首次认领数据库 attempts=1', $dbAttempts1 === 1, 'attempts=' . $dbAttempts1);

// 模拟租约回收后同一任务再次下发（后端认领时 attempts+1）。
$pdo->exec('UPDATE tbl_print_tasks SET status=\'pending\', claimed_by=\'\', claimed_at=NULL,
            lease_until=NULL, exec_state=\'none\', next_try_at=NULL WHERE id=' . $taskId);
$second = poll($controller, $taskId);
$dbAttempts2 = (int)$pdo->query('SELECT attempts FROM tbl_print_tasks WHERE id=' . $taskId)->fetchColumn();
check('再次认领下发 attempts=2',
    (int)($second['attempts'] ?? -1) === 2, json_encode($second, JSON_UNESCAPED_UNICODE));
check('再次认领 copies 仍为 2（与 attempts 不混用）',
    (int)($second['copies'] ?? -1) === 2, json_encode($second, JSON_UNESCAPED_UNICODE));
check('再次认领数据库 attempts=2', $dbAttempts2 === 2, 'attempts=' . $dbAttempts2);

echo "\nPRINT TASK POLL PASS={$passCount} FAIL={$failCount}\n";
if ($failCount === 0) {
    $base->exec('DROP DATABASE IF EXISTS `' . TEST_DB . '`');
    echo "TEST_DB_DROPPED " . TEST_DB . "\n";
}
exit($failCount === 0 ? 0 : 1);
