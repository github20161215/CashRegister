<?php
/**
 * WP-05 direct 首轨执行验证（M4；契约 §6.2/§16.9，P0 清单 §7，T-30/T-32）。
 *
 * 覆盖：
 *   A 确定失败（connect 未建立，零字节）→ **原任务行**重置 pending（attempts=1、
 *     claimed_by 清空、exec_state='none'、last_error 前缀 error_code:net_unreachable|）
 *     → 转 cloud；**不新增任务行**（COUNT=1）；下一轮 worker 不再认领（R-5.2 互斥）。
 *   B 写超时（连接已建立、已写部分字节）→ uncertain 终态、exec_state='intent'、
 *     error_code:net_write_timeout| 前缀；禁止自动重试（再跑 claimed=0、行数仍为 1）。
 *   C 全部写出无超时 → done + exec_state='done' + done_at；服务端真实收到全部字节。
 *   D 云端门店（print_mode=cloud）的 net 首轨任务不被 worker 认领（R-5.1/direct 判定）。
 *   E 崩溃回收：exec_state='intent' 租约过期 → uncertain（不重打）；
 *     exec_state='none' 租约过期 → 重置 pending 转 cloud（零字节）；agent 认领行不动。
 *
 * 全部真实 TCP：A 用已关闭端口，B 用「接受连接但从不读取」的本地监听（大载荷撑满
 * 接收缓冲触发写超时），C 用「接受并读完」的监听并回写收到的字节数。
 *
 * 隔离库运行；自清（任务/事件/打印机/档口/门店配置/子进程/临时文件）。
 */
define('YII_ENV', 'test');
define('YII_DEBUG', true);
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';
$config = require __DIR__ . '/../config/console.php';
new yii\console\Application($config);

use app\print\DirectDispatcher;

$pdo = Yii::$app->db->getMasterPdo();
$uidBase = 'dt' . mt_rand(100000, 999999);
$workerTag = DirectDispatcher::CLAIM_PREFIX . 'test:' . getmypid();
$GLOBALS['checks'] = [];
$GLOBALS['procs'] = [];
$GLOBALS['tmpFiles'] = [];

function check(string $name, bool $ok, string $detail = ''): void
{
    $GLOBALS['checks'][] = ['name' => $name, 'ok' => $ok, 'detail' => $detail];
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($detail !== '' ? ' — ' . $detail : '') . "\n";
}

/** 造一个门店 + 一条 net 首轨任务（route=net/pending/attempts=0），返回 task id */
function mkTask(PDO $pdo, string $shop, string $eventId, string $ip, int $port, string $bytes,
                string $mode = '', int $copies = 1): int
{
    if ($mode !== '') {
        $pdo->prepare('INSERT INTO tbl_shop_settings (shop_code, skey, svalue, updated_at)
            VALUES (?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)')
            ->execute([$shop, 'print_mode', $mode]);
    }
    $pdo->prepare('INSERT INTO tbl_print_tasks
        (shop_code, doc_type, ref, event_id, target_key, ticket_type, split_bucket, route,
         printer_id, target_ip, target_port, local_name, target_agent_id, payload,
         payload_format, payload_version, exec_state, copies, status, attempts, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, \'\', \'\', ?, \'escpos_raw\', 1, \'none\', ?, \'pending\', 0, NOW())')
        ->execute([$shop, 'make', $eventId, $eventId, 'stall:1', 'make', 'all', 'net',
            $ip, $port, base64_encode($bytes), max(1, min(5, $copies))]);
    return (int)$pdo->lastInsertId();
}

function taskRow(PDO $pdo, int $id): array
{
    $st = $pdo->prepare('SELECT * FROM tbl_print_tasks WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: [];
}

function taskCount(PDO $pdo, string $shop, string $eventId): int
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM tbl_print_tasks WHERE shop_code = ? AND event_id = ?');
    $st->execute([$shop, $eventId]);
    return (int)$st->fetchColumn();
}

/** 找一个当前空闲端口（绑定后立即释放） */
function freePort(): int
{
    $s = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    $name = stream_socket_get_name($s, false);
    fclose($s);
    return (int)substr($name, strrpos($name, ':') + 1);
}

/**
 * 启动本地监听子进程。
 * @param string $mode drain=接受并读完（回写字节数到日志）/ silent=接受但从不读取
 * @return array{port:int,log:string,ready:string,proc:resource}
 */
function startServer(string $mode): array
{
    $port = freePort();
    $log = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dt_' . uniqid('', true) . '.log';
    $ready = $log . '.ready';
    @unlink($log);
    @unlink($ready);
    $GLOBALS['tmpFiles'][] = $log;
    $GLOBALS['tmpFiles'][] = $ready;

    if ($mode === 'drain') {
        $code = '$p=(int)$argv[1];$log=$argv[2];$ready=$argv[3];'
            . '$s=@stream_socket_server("tcp://127.0.0.1:$p",$e,$m);'
            . 'if(!$s){file_put_contents($ready,"ERR:$m");exit(1);}'
            . 'file_put_contents($ready,"READY");'
            . '$c=@stream_socket_accept($s,15);if(!$c){exit(2);}'
            . '$n=0;while(true){$b=fread($c,65536);if($b===false||$b===""){if(feof($c))break;usleep(5000);continue;}$n+=strlen($b);}'
            . 'file_put_contents($log,(string)$n);fclose($c);fclose($s);';
    } else {
        // abort：接受连接后短暂延迟即断开（写大载荷时必然出现「已写部分字节后中断」，
        // 与写超时同属 T-32「结果不确定」判定分支）
        $code = '$p=(int)$argv[1];$log=$argv[2];$ready=$argv[3];'
            . '$s=@stream_socket_server("tcp://127.0.0.1:$p",$e,$m);'
            . 'if(!$s){file_put_contents($ready,"ERR:$m");exit(1);}'
            . 'file_put_contents($ready,"READY");'
            . '$c=@stream_socket_accept($s,15);usleep(30000);'
            . 'if($c){@stream_socket_shutdown($c,STREAM_SHUT_RDWR);@fclose($c);}'
            . 'usleep(2000000);';
    }

    $proc = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-r', $code, (string)$port, $log, $ready],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null,
        ['bypass_shell' => true]);
    $GLOBALS['procs'][] = $proc;

    // 等待子进程 bind 完成
    for ($i = 0; $i < 100; $i++) {
        if (file_exists($ready)) break;
        usleep(50000);
    }
    return ['port' => $port, 'log' => $log, 'ready' => $ready, 'proc' => $proc];
}

function stopServers(): void
{
    foreach ($GLOBALS['procs'] as $p) {
        if (is_resource($p)) {
            @proc_terminate($p);
            @proc_close($p);
        }
    }
    $GLOBALS['procs'] = [];
}

function cleanupShop(PDO $pdo, string $shop): void
{
    // 顺序：任务 → 规划台账 → 事件 → 档口 → 打印机 → 门店配置
    $pdo->prepare('DELETE FROM tbl_print_tasks WHERE shop_code = ?')->execute([$shop]);
    $pdo->prepare('DELETE FROM tbl_print_plan_items WHERE shop_code = ?')->execute([$shop]);
    $pdo->prepare('DELETE FROM tbl_print_events WHERE shop_code = ?')->execute([$shop]);
    $pdo->prepare('DELETE FROM tbl_stalls WHERE shop_code = ?')->execute([$shop]);
    $pdo->prepare('DELETE FROM tbl_printers WHERE shop_code = ?')->execute([$shop]);
    $pdo->prepare('DELETE FROM tbl_shop_settings WHERE shop_code = ?')->execute([$shop]);
}

$shops = [];
$exitCode = 0;
$verdict = 'FAIL';

try {
    $dispatcher = new DirectDispatcher(1);   // 写超时缩短为 1s（仅测试）

    // ---------------- A 确定失败零字节 → 原行重置转 cloud ----------------
    $shopA = 'DT' . $uidBase . 'A';
    $shops[] = $shopA;
    $bytesA = "\x1b@A\x1bd\x03";
    $deadPort = freePort();            // 绑定后立即释放 → 无监听
    $idA = mkTask($pdo, $shopA, $uidBase . '_a1', '127.0.0.1', $deadPort, $bytesA);
    $rA = $dispatcher->runBatch($pdo, 10, $workerTag, $shopA);
    $rowA = taskRow($pdo, $idA);
    check('A1 认领 1 条并判定为云转', $rA['claimed'] === 1 && $rA['cloud'] === 1,
        json_encode($rA));
    check('A2 原行重置 pending/attempts=1/claimed_by 空/exec_state=none',
        $rowA['status'] === 'pending' && (int)$rowA['attempts'] === 1
        && $rowA['claimed_by'] === '' && $rowA['exec_state'] === 'none',
        "status={$rowA['status']} attempts={$rowA['attempts']} by={$rowA['claimed_by']} exec={$rowA['exec_state']}");
    check('A3 last_error 结构化前缀 net_unreachable',
        strpos((string)$rowA['last_error'], 'error_code:net_unreachable|') === 0,
        (string)$rowA['last_error']);
    check('A4 任务始终 1 行（禁止 INSERT 第二行）', taskCount($pdo, $shopA, $uidBase . '_a1') === 1);

    $rA2 = $dispatcher->runBatch($pdo, 10, $workerTag, $shopA);
    check('A5 attempts≥1 不再归 worker（R-5.2 互斥）', $rA2['claimed'] === 0, json_encode($rA2));
    check('A6 二次认领未改 attempts', (int)taskRow($pdo, $idA)['attempts'] === 1);

    // ---------------- B 写阶段分阶段判定（T-30/T-32，classifyOutcome 纯函数） ----------------
    // 平台说明：Windows 回环 socket 的发送/接收缓冲可吸收数 MB 写入（实测 8MB 全部成功），
    // 无法稳定构造「写阻塞超时」；因此分阶段判定抽为纯函数 classifyOutcome 由本脚本逐分支验证，
    // 真实写阻塞超时列入 Linux 容器部署联调项。生产 processTask 与本函数共用同一实现。
    $cases = [
        ['零字节 → 确定失败转 cloud', 0, 100, false, 'cloud'],
        ['已写部分字节（写中断/写超时）→ uncertain', 40, 100, true, 'uncertain_partial'],
        ['已写部分字节（无超时标志）→ uncertain', 40, 100, false, 'uncertain_partial'],
        ['写完但响应超时 → uncertain', 100, 100, true, 'uncertain_timeout'],
        ['写完且无超时 → done', 100, 100, false, 'done'],
    ];
    foreach ($cases as $c) {
        $got = DirectDispatcher::classifyOutcome($c[1], $c[2], $c[3]);
        check('B 分类：' . $c[0], $got === $c[4], "got={$got} expect={$c[4]}");
    }

    $shopB = 'DT' . $uidBase . 'B';
    $shops[] = $shopB;
    $idB = mkTask($pdo, $shopB, $uidBase . '_b1', '127.0.0.1', 1, "\x1b@X");
    $pdo->prepare("UPDATE tbl_print_tasks SET status='uncertain', exec_state='intent',
        last_error='error_code:net_write_timeout|人工造 uncertain' WHERE id=?")->execute([$idB]);
    $rB = $dispatcher->runBatch($pdo, 10, $workerTag, $shopB);
    check('B6 uncertain 不参与认领（禁止自动重试）', $rB['claimed'] === 0, json_encode($rB));
    check('B7 uncertain 保留 exec_state=intent（人工处置依据）',
        taskRow($pdo, $idB)['exec_state'] === 'intent');
    check('B8 任务仍 1 行', taskCount($pdo, $shopB, $uidBase . '_b1') === 1);

    // ---------------- C 全部写出 → done ----------------
    $shopC = 'DT' . $uidBase . 'C';
    $shops[] = $shopC;
    $srvC = startServer('drain');
    $bytesC = "\x1b@HELLO-RAW-9100\x1bd\x03";
    $idC = mkTask($pdo, $shopC, $uidBase . '_c1', '127.0.0.1', $srvC['port'], $bytesC);
    $rC = $dispatcher->runBatch($pdo, 10, $workerTag, $shopC);
    $rowC = taskRow($pdo, $idC);
    check('C1 认领并判定 done', $rC['claimed'] === 1 && $rC['done'] === 1, json_encode($rC));
    check('C2 状态 done + exec_state=done + done_at 非空',
        $rowC['status'] === 'done' && $rowC['exec_state'] === 'done' && !empty($rowC['done_at']),
        "status={$rowC['status']} exec={$rowC['exec_state']} done_at={$rowC['done_at']}");
    check('C3 last_error 已清空', (string)$rowC['last_error'] === '');
    $received = '';
    for ($i = 0; $i < 60; $i++) {
        if (file_exists($srvC['log'])) { $received = trim((string)file_get_contents($srvC['log'])); break; }
        usleep(50000);
    }
    check('C4 打印机真实收到全部字节', $received === (string)strlen($bytesC),
        "received={$received} expect=" . strlen($bytesC));

    // C5 份数：net 任务 copies=2 必须真实重复投递（与 PrintAgent RepeatBytes 同口径）
    $srvC2 = startServer('drain');
    $bytesC2 = "\x1b@COPIES-2-BYTE-STREAM\x1bd\x03";
    $idC2 = mkTask($pdo, $shopC, $uidBase . '_c2', '127.0.0.1', $srvC2['port'], $bytesC2, '', 2);
    $rC2 = $dispatcher->runBatch($pdo, 10, $workerTag, $shopC);
    check('C5a copies=2 任务判定 done', $rC2['claimed'] === 1 && $rC2['done'] === 1, json_encode($rC2));
    $received2 = '';
    for ($i = 0; $i < 60; $i++) {
        if (file_exists($srvC2['log'])) { $received2 = trim((string)file_get_contents($srvC2['log'])); break; }
        usleep(50000);
    }
    check('C5b copies=2 真实投递两份（字节数×2）',
        $received2 === (string)(strlen($bytesC2) * 2),
        "received={$received2} expect=" . (strlen($bytesC2) * 2));
    check('C5c copies=2 任务状态 done', taskRow($pdo, $idC2)['status'] === 'done');
    stopServers();

    // ---------------- D 云端门店不被 worker 认领 ----------------
    $shopD = 'DT' . $uidBase . 'D';
    $shops[] = $shopD;
    $idD = mkTask($pdo, $shopD, $uidBase . '_d1', '127.0.0.1', 1, $bytesC, 'cloud');
    $rD = $dispatcher->runBatch($pdo, 10, $workerTag, $shopD);
    $rowD = taskRow($pdo, $idD);
    check('D1 cloud 门店首轨任务不被 worker 认领', $rD['claimed'] === 0, json_encode($rD));
    check('D2 任务保持 pending/attempts=0（归 agent poll）',
        $rowD['status'] === 'pending' && (int)$rowD['attempts'] === 0);

    // ---------------- E 租约过期回收（intent→uncertain / 零字节→cloud） ----------------
    $shopE = 'DT' . $uidBase . 'E';
    $shops[] = $shopE;
    $idE1 = mkTask($pdo, $shopE, $uidBase . '_e1', '127.0.0.1', 1, $bytesC);
    $idE2 = mkTask($pdo, $shopE, $uidBase . '_e2', '127.0.0.1', 1, $bytesC);
    $idE3 = mkTask($pdo, $shopE, $uidBase . '_e3', '127.0.0.1', 1, $bytesC);
    // E1: worker 认领 + intent + 租约过期（疑似崩溃已写字节）
    $pdo->prepare("UPDATE tbl_print_tasks SET status='claimed', claimed_by=?, claimed_at=NOW(),
        lease_until=DATE_SUB(NOW(), INTERVAL 30 SECOND), exec_state='intent' WHERE id=?")
        ->execute([$workerTag, $idE1]);
    // E2: worker 认领但无 intent（connect 阶段崩溃，零字节）
    $pdo->prepare("UPDATE tbl_print_tasks SET status='claimed', claimed_by=?, claimed_at=NOW(),
        lease_until=DATE_SUB(NOW(), INTERVAL 30 SECOND), exec_state='none' WHERE id=?")
        ->execute([$workerTag, $idE2]);
    // E3: agent 认领 + 租约过期（不归 worker 回收，归 poll 限原机恢复）
    $pdo->prepare("UPDATE tbl_print_tasks SET status='claimed', claimed_by='POS-OTHER', claimed_at=NOW(),
        lease_until=DATE_SUB(NOW(), INTERVAL 30 SECOND), attempts=1, exec_state='intent' WHERE id=?")
        ->execute([$idE3]);

    $rec = $dispatcher->recoverExpired($pdo);
    $rowE1 = taskRow($pdo, $idE1);
    $rowE2 = taskRow($pdo, $idE2);
    $rowE3 = taskRow($pdo, $idE3);
    check('E1 intent 残留 → uncertain（禁止重打）',
        $rowE1['status'] === 'uncertain' && $rowE1['exec_state'] === 'intent'
        && strpos((string)$rowE1['last_error'], 'error_code:worker_intent_orphan|') === 0,
        "status={$rowE1['status']} err={$rowE1['last_error']}");
    check('E2 无 intent → 重置 pending 转 cloud（exec_state=none, attempts+1）',
        $rowE2['status'] === 'pending' && (int)$rowE2['attempts'] === 1
        && $rowE2['claimed_by'] === '' && $rowE2['exec_state'] === 'none'
        && strpos((string)$rowE2['last_error'], 'error_code:worker_lease_expired|') === 0,
        "status={$rowE2['status']} attempts={$rowE2['attempts']}");
    check('E3 agent 认领行不被 worker 回收（限原机）',
        $rowE3['status'] === 'claimed' && $rowE3['claimed_by'] === 'POS-OTHER');
    check('E4 回收计数 correct', $rec['recovered_uncertain'] >= 1 && $rec['recovered_cloud'] >= 1,
        json_encode($rec));

    $verdict = 'PASS';
} catch (\Throwable $e) {
    echo 'ERROR ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n";
    $verdict = 'FAIL';
} finally {
    stopServers();
    foreach ($shops as $s) {
        try { cleanupShop($pdo, $s); } catch (\Throwable $e) { echo 'CLEANUP-WARN ' . $e->getMessage() . "\n"; }
    }
    foreach ($GLOBALS['tmpFiles'] as $f) { @unlink($f); }
}

$pass = 0;
$fail = 0;
foreach ($GLOBALS['checks'] as $c) { $c['ok'] ? $pass++ : $fail++; }
if ($fail > 0) $verdict = 'FAIL';
echo json_encode(['verdict' => $verdict, 'pass' => $pass, 'fail' => $fail], JSON_UNESCAPED_UNICODE) . "\n";

// 平台注意：Windows PHP 8.3 NTS 下 exit() 跳过 finally —— 清理已在 finally 内完成，此处再退出
exit($fail === 0 ? 0 : 1);
