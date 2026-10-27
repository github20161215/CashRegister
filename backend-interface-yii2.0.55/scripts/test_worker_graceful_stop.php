<?php
/**
 * §57.4-2 / C43-01 生产加固验证：print-worker 优雅停机三场景语义。
 *
 * 场景（§59.4）：
 *   A 批内停机（保留）：PRINT_WORKER_STOP_AFTER_BATCH=1 → 第 1 批完整规划 3 事件后退出，
 *      batches=1、claimed=3、planned=3（信号不中断已认领事件的处理）；
 *   B 首批前已停机（§59.4-1）：PRINT_WORKER_PRESTOP=1 → 不领取任何批次，
 *      batches=0、事件保持 pending、tasks=0、worker_stop reason=signal total_claimed=0；
 *   C 批次间隔睡眠中停机（§59.4-2）：PRINT_WORKER_SIGNAL_DURING_SLEEP=1 → 第 1 批正常
 *      处理 1 事件，间隔睡眠期间信号到达 → 等待被打断、不再领取第二批，
 *      batches=1、事件 planned、tasks=1。
 *
 * 三场景共用同一 requestStop() 代码路径（与 pcntl SIGTERM/SIGINT 处理器同源），
 * 均要求 exit 0 且自行返回（不依赖人工停止）。
 *
 * 平台说明：
 *  - Windows PHP 无 pcntl，无法在进程内注入真实 SIGTERM；钩子与信号处理器代码级同源，
 *    且按 §59.4-4 覆盖「批前检查」（场景 B/C），不只覆盖「批后停机」。
 *  - 本机 PHP 8.3.33（Windows NTS）实测：exit() 会跳过 finally——结果输出与 exit
 *    置于清理之后。Linux 容器的真实 kill -TERM 联调列入部署检查单（§58.4-3）。
 */
define('YII_ENV', 'test');
define('YII_DEBUG', true);
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';
$config = require __DIR__ . '/../config/console.php';
new yii\console\Application($config);

$pdo = Yii::$app->db->getMasterPdo();   // 与 worker 同源（§57.4-1）
$uid = 'gs' . mt_rand(100000, 999999);
$shop = 'GS' . $uid;

/** 造 fixture：1 网口打印机 + 1 营业中档口 + N 个 pending make 事件。返回可清理的 id 集合 */
function makeFixture(PDO $pdo, string $shop, string $uid, int $eventCount): array
{
    $ids = ['printer' => 0, 'stall' => 0, 'events' => []];
    $pdo->prepare('INSERT INTO tbl_printers
        (shop_code, name, type, connection, address, local_name, enabled, status, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())')
        ->execute([$shop, 'GS验证网口-' . $uid, '厨打机', '网口', '127.0.0.1:19199', '', 1, '在线']);
    $ids['printer'] = (int)$pdo->lastInsertId();

    $pdo->prepare('INSERT INTO tbl_stalls
        (shop_code, name, code, printer_id, status, auto_print, copies, areas, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, \'\', NOW(), NOW())')
        ->execute([$shop, 'GS验证档口-' . $uid, 'GSKD' . substr($uid, 2), $ids['printer'], '营业中', 1, 1]);
    $ids['stall'] = (int)$pdo->lastInsertId();

    $ins = $pdo->prepare('INSERT INTO tbl_print_events
        (shop_code, request_id, event_id, event_type, source_code, device, biz_type, biz_no,
         order_id, payload, payload_hash, plan_status, plan_attempts, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, NOW())');
    for ($i = 1; $i <= $eventCount; $i++) {
        $eid = $uid . '_e' . $i;
        $payload = json_encode([
            'requestId' => $eid, 'shopCode' => $shop, 'eventType' => 'make',
            'sourceCode' => 'kds', 'device' => 'GS验证',
            'bizRef' => ['bizType' => 'order', 'bizNo' => 'GS-' . $i, 'orderId' => 0, 'tableNo' => 'A01'],
            'lines' => [['productId' => 90001 + $i, 'name' => '验证菜-' . $i, 'spec' => '',
                'qty' => 1, 'price' => 10.0]],
            'operatorName' => 'GS', 'occurredAt' => date('Y-m-d H:i:s'),
        ], JSON_UNESCAPED_UNICODE);
        $ins->execute([$shop, $eid, $eid, 'make', 'kds', 'GS验证',
            'order', 'GS-' . $i, $payload, hash('sha256', $payload), 'pending', 0]);
        $ids['events'][] = $eid;
    }
    return $ids;
}

/** 自清 fixture（含心跳新增行） */
function cleanupFixture(PDO $pdo, array $ids, array $preHbWorkers): void
{
    if ($ids['stall']) $pdo->prepare('DELETE FROM tbl_stalls WHERE id = ?')->execute([$ids['stall']]);
    if ($ids['printer']) $pdo->prepare('DELETE FROM tbl_printers WHERE id = ?')->execute([$ids['printer']]);
    foreach ($ids['events'] as $eid) {
        $pdo->prepare('DELETE FROM tbl_print_plan_items WHERE event_id = ?')->execute([$eid]);
        $pdo->prepare('DELETE FROM tbl_print_tasks WHERE event_id = ?')->execute([$eid]);
        $pdo->prepare('DELETE FROM tbl_print_events WHERE event_id = ?')->execute([$eid]);
    }
    $nowHbWorkers = $pdo->query("SELECT worker_id FROM tbl_print_worker_heartbeat
        WHERE shop_code = '_global_'")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    foreach (array_diff($nowHbWorkers, $preHbWorkers) as $gid) {
        $pdo->prepare("DELETE FROM tbl_print_worker_heartbeat
            WHERE shop_code = '_global_' AND worker_id = ?")->execute([$gid]);
    }
}

/** 事件终态统计：[pending, planned, claimed]（跨事件累加） */
function eventStates(PDO $pdo, array $events): array
{
    $out = ['pending' => 0, 'planned' => 0, 'claimed' => 0];
    if (!$events) return $out;
    $in = implode(',', array_fill(0, count($events), '?'));
    $st = $pdo->prepare("SELECT plan_status, COUNT(*) n FROM tbl_print_events
        WHERE event_id IN ($in) GROUP BY plan_status");
    $st->execute($events);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[$row['plan_status']] = (int)$row['n'];
    }
    return $out;
}

/**
 * 跑一个场景：造 fixture → 以钩子启动 worker → 断言 → 自清。
 * $assert 收到 [verdict 容器引用, 落库统计, 退出码, 耗时]。
 */
function runScenario(string $name, array $env, int $eventCount, callable $assert): array
{
    global $pdo;
    $uid = 'gs' . mt_rand(100000, 999999);
    $myShop = 'GS' . $uid;
    $verdict = ['scenario' => $name, 'verdict' => 'FAIL', 'stage' => 'init'];

    $preHbWorkers = $pdo->query("SELECT worker_id FROM tbl_print_worker_heartbeat
        WHERE shop_code = '_global_'")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    $ids = ['printer' => 0, 'stall' => 0, 'events' => []];
    try {
        $ids = makeFixture($pdo, $myShop, $uid, $eventCount);

        foreach ($env as $k => $v) putenv("$k=$v");
        $t0 = microtime(true);
        $out = [];
        $code = 0;
        $cmd = 'cd ' . escapeshellarg(dirname(__DIR__)) . ' && ' . escapeshellarg(PHP_BINARY)
             . ' yii print-worker/run --batch=20 --interval=8 2>&1';
        exec($cmd, $out, $code);
        foreach (array_keys($env) as $k) putenv($k);
        $secs = round(microtime(true) - $t0, 1);

        $batchLines = [];
        $stopLine = null;
        foreach ($out as $ln) {
            $j = json_decode($ln, true);
            if (!is_array($j)) continue;
            if (isset($j['batch'])) $batchLines[] = $j;
            if (($j['event'] ?? '') === 'worker_stop') $stopLine = $j;
        }
        $tasks = (int)$pdo->query("SELECT COUNT(*) FROM tbl_print_tasks
            WHERE shop_code = '{$myShop}'")->fetchColumn();
        $states = eventStates($pdo, $ids['events']);

        $verdict = [
            'scenario' => $name, 'exit_code' => $code, 'duration_s' => $secs,
            'batches' => count($batchLines), 'tasks' => $tasks,
            'claimed' => array_sum(array_map(fn($b) => (int)$b['claimed'], $batchLines)),
            'planned' => array_sum(array_map(fn($b) => (int)$b['planned'], $batchLines)),
            'stop_reason' => $stopLine['reason'] ?? null,
            'stop_batches' => $stopLine['batches'] ?? null,
            'stop_total_claimed' => $stopLine['total_claimed'] ?? null,
            'event_states' => $states,
            'worker_log' => implode(' | ', array_slice($out, -2)),
        ];
        $assert($verdict, $batchLines, $stopLine, $tasks, $states, $code, $secs);
    } catch (Throwable $e) {
        $verdict['verdict'] = 'FAIL';
        $verdict['error'] = $e->getMessage();
    } finally {
        try {
            cleanupFixture($pdo, $ids, $preHbWorkers);
        } catch (Throwable $cleanupEx) {
            $verdict['cleanup_error'] = $cleanupEx->getMessage();
            $verdict['verdict'] = 'FAIL';
        }
    }
    return $verdict;
}

$results = [];

// ---- 场景 A：批内停机（保留 §58 用例）——信号/钩子在当前批完成后生效 ----
$results[] = runScenario('A_batch_then_stop', ['PRINT_WORKER_STOP_AFTER_BATCH' => '1'], 3,
    function (array &$v, array $batchLines, $stopLine, int $tasks, array $states, int $code, float $secs) {
        $v['verdict'] = ($code === 0
            && count($batchLines) === 1
            && (int)$batchLines[0]['claimed'] === 3 && (int)$batchLines[0]['planned'] === 3
            && $stopLine !== null && $stopLine['reason'] === 'stop_after_batch'
            && (int)$stopLine['batches'] === 1 && (int)$stopLine['total_claimed'] === 3
            && $secs < 8 && $tasks === 3
            && $states['planned'] === 3 && $states['pending'] === 0 && $states['claimed'] === 0)
            ? 'PASS' : 'FAIL';
    });

// ---- 场景 B：进入首批前已停机（§59.4-1，C43-01 回归）——不领取任何批次 ----
$results[] = runScenario('B_prestop_no_batch', ['PRINT_WORKER_PRESTOP' => '1'], 1,
    function (array &$v, array $batchLines, $stopLine, int $tasks, array $states, int $code, float $secs) {
        $v['verdict'] = ($code === 0
            && count($batchLines) === 0                 // batches=0：未领取任何批次
            && $stopLine !== null && $stopLine['reason'] === 'signal'
            && (int)$stopLine['batches'] === 0 && (int)$stopLine['total_claimed'] === 0
            && $tasks === 0                             // tasks=0
            && $states['pending'] === 1                 // 事件保持 pending
            && $states['planned'] === 0 && $states['claimed'] === 0
            && $secs < 8)
            ? 'PASS' : 'FAIL';
    });

// ---- 场景 C：批次间隔睡眠中停机（§59.4-2）——第 1 批完成，等待被打断，不再领第二批 ----
$results[] = runScenario('C_stop_during_interval', ['PRINT_WORKER_SIGNAL_DURING_SLEEP' => '1'], 1,
    function (array &$v, array $batchLines, $stopLine, int $tasks, array $states, int $code, float $secs) {
        $v['verdict'] = ($code === 0
            && count($batchLines) === 1                 // 总批次数仍为 1
            && (int)$batchLines[0]['claimed'] === 1 && (int)$batchLines[0]['planned'] === 1
            && $stopLine !== null && $stopLine['reason'] === 'signal'
            && (int)$stopLine['batches'] === 1 && (int)$stopLine['total_claimed'] === 1
            && $secs < 8                                // 等待被打断（< interval=8s）
            && $tasks === 1 && $states['planned'] === 1 && $states['pending'] === 0)
            ? 'PASS' : 'FAIL';
    });

// 清理与结果输出在所有场景之后（本机 PHP 构建 exit() 跳过 finally，见文件头）
$allPass = true;
foreach ($results as $r) {
    echo json_encode($r, JSON_UNESCAPED_UNICODE), PHP_EOL;
    $allPass = $allPass && ($r['verdict'] === 'PASS');
}
echo json_encode(['total_verdict' => $allPass ? 'PASS' : 'FAIL',
    'scenarios' => count($results)], JSON_UNESCAPED_UNICODE), PHP_EOL;
exit($allPass ? 0 : 1);
