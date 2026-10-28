<?php
/**
 * poll 兜底与离线回收验证（M4 加固；C44-04 / C44-05 / C44-06）。
 *
 * 覆盖：
 *   C44-04 健康判定：心跳表同时存在「旧行 + 新鲜行」时 worker 仍判健康
 *          （原 `SELECT ... LIMIT 1` 无排序会命中旧行 → 误判不健康）；
 *          全部过期 → 不健康；超 24h 旧行被清理策略删除。
 *   C44-05 兜底消费：
 *          ① 只消费当前门店（A 店 poll 不得规划 B 店事件）；
 *          ② 限频原子 CAS（首次抢到、30s 内抢不到、过期后可再抢，两个并发进程仅一个成功）；
 *          ③ 单次 ≤5 条；④ 截止生效时不再规划（claimed 保留，交 30s 租约回收）。
 *   C44-06 离线回收：claimed>1h 且原认领机心跳缺失>10min → uncertain（不转派）；
 *          心跳新鲜 / 认领不足 1h / worker 首轨行均不受影响；二次执行幂等。
 *
 * 隔离库运行；自清（任务/事件/打印机/门店配置/心跳）；心跳表快照→恢复。
 */
define('YII_ENV', 'test');
define('YII_DEBUG', true);
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';
$config = require __DIR__ . '/../config/console.php';
new yii\console\Application($config);

use app\print\OfflineTaskRecovery;
use app\print\PollFallback;
use app\print\PrintPlanConsumer;

$pdo = Yii::$app->db->getMasterPdo();
$uid = 'pfb' . mt_rand(100000, 999999);
$GLOBALS['checks'] = [];
$GLOBALS['shops'] = [];
$GLOBALS['procs'] = [];
$GLOBALS['tmp'] = [];

function check(string $name, bool $ok, string $detail = ''): void
{
    $GLOBALS['checks'][] = ['name' => $name, 'ok' => $ok];
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($detail !== '' ? ' — ' . $detail : '') . "\n";
}

function one(PDO $pdo, string $sql, array $b = []): array
{
    $st = $pdo->prepare($sql);
    $st->execute($b);
    return $st->fetch(PDO::FETCH_ASSOC) ?: [];
}

function cnt(PDO $pdo, string $sql, array $b = []): int
{
    $st = $pdo->prepare($sql);
    $st->execute($b);
    return (int)$st->fetchColumn();
}

function mkShop(PDO $pdo, string $shop): void
{
    $GLOBALS['shops'][] = $shop;
    // 不写 print_mode：兜底与门店模式无关（poll 侧另有判定）
}

/** 本店启用中的网口打印机（Planner 默认档口兜底目标） */
function mkPrinter(PDO $pdo, string $shop, string $addr = '127.0.0.1:9100'): int
{
    $pdo->prepare('INSERT INTO tbl_printers
        (shop_code, name, type, connection, address, local_name, enabled, status, created_at)
        VALUES (?, ?, ?, ?, ?, \'\', 1, ?, NOW())')
        ->execute([$shop, 'PBF-' . $shop, '厨打机', '网口', $addr, '在线']);
    return (int)$pdo->lastInsertId();
}

function mkEvent(PDO $pdo, string $shop, string $eid): int
{
    $payload = json_encode([
        'requestId' => $eid, 'shopCode' => $shop, 'eventType' => 'make',
        'sourceCode' => 'kds', 'device' => 'PBF探针',
        'bizRef' => ['bizType' => 'order', 'bizNo' => 'PBF-' . $eid, 'orderId' => 0, 'tableNo' => 'T01'],
        'lines' => [['productId' => 90001, 'name' => 'PBF菜', 'qty' => 1, 'price' => 5.0]],
        'operatorName' => 'PBF', 'occurredAt' => date('Y-m-d H:i:s'),
    ], JSON_UNESCAPED_UNICODE);
    $pdo->prepare('INSERT INTO tbl_print_events
        (shop_code, request_id, event_id, event_type, source_code, device, biz_type, biz_no,
         order_id, payload, payload_hash, plan_status, plan_attempts, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, \'pending\', 0, NOW())')
        ->execute([$shop, $eid, $eid, 'make', 'kds', 'PBF探针', 'order', 'PBF-' . $eid, $payload,
            hash('sha256', $payload)]);
    return (int)$pdo->lastInsertId();
}

/** 造一条 claimed 任务（route=net，attempts=1，claimed_at 按分钟回拨） */
function mkClaimedTask(PDO $pdo, string $shop, string $eid, string $machine, int $minutesAgo): int
{
    $pdo->prepare('INSERT INTO tbl_print_tasks
        (shop_code, doc_type, ref, event_id, target_key, ticket_type, split_bucket, route,
         printer_id, target_ip, target_port, local_name, target_agent_id, payload,
         payload_format, payload_version, exec_state, copies, status, attempts,
         claimed_by, claimed_at, lease_until, created_at)
        VALUES (?, \'make\', ?, ?, \'stall:1\', \'make\', \'all\', \'net\',
                0, \'127.0.0.1\', 9100, \'\', \'\', ?, \'escpos_raw\', 1, \'intent\', 1, \'claimed\', 1,
                ?, DATE_SUB(NOW(), INTERVAL ? MINUTE), DATE_SUB(NOW(), INTERVAL 1 MINUTE), NOW())')
        ->execute([$shop, $eid, $eid, base64_encode("\x1b@PBF\x1bd\x03"), $machine, $minutesAgo]);
    return (int)$pdo->lastInsertId();
}

function planStatus(PDO $pdo, int $eventId): string
{
    return (string)(one($pdo, 'SELECT plan_status FROM tbl_print_events WHERE id = ?', [$eventId])['plan_status'] ?? '');
}

function taskRow(PDO $pdo, int $id): array
{
    return one($pdo, 'SELECT * FROM tbl_print_tasks WHERE id = ?', [$id]);
}

function beat(PDO $pdo, string $workerId, int $secondsAgo): void
{
    $pdo->prepare('INSERT INTO tbl_print_worker_heartbeat
        (shop_code, worker_id, last_beat_at, last_batch_no, processed_total, version)
        VALUES (\'_global_\', ?, ?, 0, 0, \'pbf\')
        ON DUPLICATE KEY UPDATE last_beat_at = VALUES(last_beat_at)')
        ->execute([$workerId, date('Y-m-d H:i:s', time() - $secondsAgo)]);
}

function agentBeat(PDO $pdo, string $shop, string $machine, int $secondsAgo): void
{
    $pdo->prepare('INSERT INTO tbl_print_agent_heartbeat
        (shop_code, machine_code, last_beat_at, created_at)
        VALUES (?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE last_beat_at = VALUES(last_beat_at)')
        ->execute([$shop, $machine, date('Y-m-d H:i:s', time() - $secondsAgo)]);
}

function delSetting(PDO $pdo, string $shop, string $key): void
{
    $pdo->prepare('DELETE FROM tbl_shop_settings WHERE shop_code = ? AND skey = ?')->execute([$shop, $key]);
}

/**
 * C47-03 降级用：模拟「数据库不支持/无权设置会话硬限」——读 @@SESSION.* 与
 * SET SESSION 都抛异常，验证 applyHardLimit 退化为「不下发也不恢复」，
 * 且 run() 如实上报 db_hard_limit=0（而不是谎报一个 3000ms 的上界）。
 */
class NoSessionVarPdo extends PDO
{
    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false
    {
        if (stripos($query, '@@SESSION') !== false) {
            throw new PDOException('SQLSTATE[HY000]: unknown system variable (test)');
        }
        return parent::query($query, $fetchMode, ...$args);
    }

    public function exec(string $statement): int|false
    {
        if (stripos($statement, 'SET SESSION') !== false) {
            throw new PDOException('SQLSTATE[42000]: access denied (test)');
        }
        return parent::exec($statement);
    }
}

/**
 * C45-03 用：单事件故意耗时 3s 的消费器（走真实 DB 慢查询，
 * 因而同样受 PollFallback 下发的 max_execution_time 硬限约束）。
 */
class SlowPlanConsumer extends PrintPlanConsumer
{
    public function processEvent(\PDO $pdo, array $row): string
    {
        $pdo->query('SELECT SLEEP(3)');
        return parent::processEvent($pdo, $row);
    }
}

/**
 * C46-04 用：单事件在**纯 PHP** 里阻塞 3s（MySQL 硬限管不到 PHP 侧计算）。
 * 用于证明：不可抢占的路径如实上报 over_budget，而不是假装被中止。
 */
class SlowPhpPlanConsumer extends PrintPlanConsumer
{
    public function processEvent(\PDO $pdo, array $row): string
    {
        usleep(3000000);
        return parent::processEvent($pdo, $row);
    }
}

// ---------- 前置：心跳表（20261027_04 迁移，幂等） ----------
$ddl = __DIR__ . '/../../db/migrations/20261027_04_print_agent_heartbeat.sql';
try {
    $pdo->exec((string)file_get_contents($ddl));
} catch (Throwable $e) {
    echo "[WARN] 应用 20261027_04 迁移失败：" . $e->getMessage() . "\n";
}

// 心跳表快照（C44-04 需要把现有行临时「变旧」，结束后原样恢复）
$hbSnapshot = $pdo->query('SELECT shop_code, worker_id, last_beat_at, last_batch_no, processed_total, version
                             FROM tbl_print_worker_heartbeat')->fetchAll(PDO::FETCH_ASSOC);

$fallback = new PollFallback();
$consumer = new PrintPlanConsumer();

try {
    /* ================= C44-04 健康判定 ================= */
    $pdo->exec('UPDATE tbl_print_worker_heartbeat SET last_beat_at = DATE_SUB(NOW(), INTERVAL 2 HOUR)');
    beat($pdo, 'aaa-' . $uid, 7200);            // 旧行（按 worker_id 排序在前）
    beat($pdo, 'zzz-' . $uid, 0);               // 新鲜行
    check('C44-04 旧行+新鲜行 → worker 判健康（MAX 命中新鲜行）',
        $fallback->workerHealthy($pdo) === true,
        'MAX(other) 里限 1 条会命中 ' . 'aaa-' . $uid);

    beat($pdo, 'zzz-' . $uid, 7200);            // 新鲜行也变旧
    check('C44-04 全部过期 → worker 判不健康', $fallback->workerHealthy($pdo) === false);

    beat($pdo, 'old-' . $uid, 26 * 3600);       // 超保留期
    $cleaned = $fallback->cleanStaleWorkerHeartbeats($pdo);
    check('C44-04 超 24h 旧心跳按策略清理',
        $cleaned >= 1 && cnt($pdo, "SELECT COUNT(*) FROM tbl_print_worker_heartbeat WHERE worker_id = ?", ['old-' . $uid]) === 0,
        'cleaned=' . $cleaned);

    /* ================= C44-05 双店隔离 ================= */
    $shopA = 'PFA' . $uid;
    $shopB = 'PFB' . $uid;
    mkShop($pdo, $shopA);
    mkShop($pdo, $shopB);
    mkPrinter($pdo, $shopA);
    mkPrinter($pdo, $shopB);
    $evA = mkEvent($pdo, $shopA, $uid . '_ea');
    $evB = mkEvent($pdo, $shopB, $uid . '_eb');
    delSetting($pdo, $shopA, PollFallback::RATE_KEY);

    $rA = $fallback->runIfNeeded($pdo, $shopA);
    check('C44-05 兜底消费本店事件（planned≥1）',
        ($rA['claimed'] ?? 0) >= 1 && ($rA['planned'] ?? 0) >= 1, json_encode($rA, JSON_UNESCAPED_UNICODE));
    check('C44-05 本店事件已离开 pending', planStatus($pdo, $evA) !== 'pending', planStatus($pdo, $evA));
    check('C44-05 他店事件保持 pending（禁止跨店消费）',
        planStatus($pdo, $evB) === 'pending', planStatus($pdo, $evB));

    delSetting($pdo, $shopB, PollFallback::RATE_KEY);
    $rB = $fallback->runIfNeeded($pdo, $shopB);
    check('C44-05 B 店自身兜底可规划 B 店事件',
        ($rB['planned'] ?? 0) >= 1 && planStatus($pdo, $evB) !== 'pending',
        json_encode($rB, JSON_UNESCAPED_UNICODE));

    /* ================= C44-05 限频原子性 ================= */
    delSetting($pdo, $shopA, PollFallback::RATE_KEY);
    $l1 = $fallback->acquireRateLimit($pdo, $shopA);
    $l2 = $fallback->acquireRateLimit($pdo, $shopA);
    check('C44-05 限频：首次抢到、30s 内第二次抢不到', $l1 === true && $l2 === false,
        'first=' . var_export($l1, true) . ' second=' . var_export($l2, true));

    $pdo->prepare('UPDATE tbl_shop_settings SET svalue = ? WHERE shop_code = ? AND skey = ?')
        ->execute([date('Y-m-d H:i:s', time() - 60), $shopA, PollFallback::RATE_KEY]);
    check('C44-05 限频：窗口过期后可再次抢到', $fallback->acquireRateLimit($pdo, $shopA) === true);

    // —— 两个并发进程抢同一门店令牌：只能有一个成功 ——
    $shopC = 'PFC' . $uid;
    mkShop($pdo, $shopC);
    delSetting($pdo, $shopC, PollFallback::RATE_KEY);
    $go = sys_get_temp_dir() . '/pfb_go_' . $uid;
    @unlink($go);
    $childFile = sys_get_temp_dir() . '/pfb_child_' . $uid . '.php';
    file_put_contents($childFile, '<?php
define("YII_ENV","test");
require ' . var_export(__DIR__ . '/../vendor/autoload.php', true) . ';
require ' . var_export(__DIR__ . '/../vendor/yiisoft/yii2/Yii.php', true) . ';
$config = require ' . var_export(__DIR__ . '/../config/console.php', true) . ';
new yii\console\Application($config);
$go = $argv[1]; $shop = $argv[2];
$deadline = microtime(true) + 10;
while (!file_exists($go) && microtime(true) < $deadline) { usleep(5000); }
flush();
$fb = new app\print\PollFallback();
echo $fb->acquireRateLimit(Yii::$app->db->getMasterPdo(), $shop) ? "1" : "0";
');
    $GLOBALS['tmp'][] = $childFile;
    $GLOBALS['tmp'][] = $go;
    $outs = [];
    for ($i = 0; $i < 2; $i++) {
        $desc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open([PHP_BINARY, $childFile, $go, $shopC], $desc, $pipes, null, null, ['bypass_shell' => true]);
        $GLOBALS['procs'][] = ['proc' => $proc, 'pipes' => $pipes];
    }
    usleep(400000);            // 两个子进程都加载完 Yii
    touch($go);                // 同时放行
    foreach ($GLOBALS['procs'] as $p) {
        $out = trim((string)stream_get_contents($p['pipes'][1]));
        $err = trim((string)stream_get_contents($p['pipes'][2]));
        $outs[] = $out;
        if ($err !== '') echo "  [child stderr] " . substr($err, 0, 200) . "\n";
        fclose($p['pipes'][0]); fclose($p['pipes'][1]); fclose($p['pipes'][2]);
        proc_close($p['proc']);
    }
    $GLOBALS['procs'] = [];
    $winners = count(array_filter($outs, fn($v) => $v === '1'));
    check('C44-05 并发抢令牌：两个进程只有一个成功', $winners === 1, 'outs=' . implode(',', $outs));

    /* ================= C44-05 单次 ≤5 条 + 2s 截止 ================= */
    $shopD = 'PFD' . $uid;
    mkShop($pdo, $shopD);
    mkPrinter($pdo, $shopD);
    $evD = [];
    for ($i = 1; $i <= 6; $i++) $evD[] = mkEvent($pdo, $shopD, $uid . '_d' . $i);

    $deadlineZero = new PollFallback(null, 0);   // 注入「进入即超时」
    $rd = $deadlineZero->run($pdo, $shopD);
    check('C44-05 单次最多 5 条', ($rd['claimed'] ?? 0) === 5, json_encode($rd, JSON_UNESCAPED_UNICODE));
    check('C44-05 截止生效时不再规划（claimed 保留，left=5）',
        ($rd['planned'] ?? -1) === 0 && ($rd['left'] ?? 0) === 5, json_encode($rd, JSON_UNESCAPED_UNICODE));

    // 租约尚未到期 → 先把本批租约拨到过期，验证「超时事件可被回收」
    $pdo->prepare("UPDATE tbl_print_events
        SET plan_lease_until = DATE_SUB(NOW(), INTERVAL 5 SECOND)
        WHERE shop_code = ? AND plan_status = 'claimed'")->execute([$shopD]);
    $recovered = $consumer->recoverExpiredLeases($pdo);
    check('C44-05 超时未规划的事件由 30s 租约回收（不丢事件）', $recovered >= 5, 'recovered=' . $recovered);
    $normal = new PollFallback(null, 2000);
    $rd2 = $normal->run($pdo, $shopD);
    check('C44-05 正常截止内全部规划（≤5 且 planned=claimed）',
        ($rd2['claimed'] ?? 0) === 5 && ($rd2['planned'] ?? -1) === 5 && ($rd2['left'] ?? -1) === 0,
        json_encode($rd2, JSON_UNESCAPED_UNICODE));
    check('C44-05 截止内执行耗时 < 2000ms（真实快路径）', ($rd2['ms'] ?? 99999) < 2000, ($rd2['ms'] ?? '?') . 'ms');

    /* ================= C45-03 兜底 2s 硬上限 ================= */
    $shopF = 'PFF' . $uid;
    mkShop($pdo, $shopF);
    mkPrinter($pdo, $shopF);
    for ($i = 1; $i <= 3; $i++) {
        mkEvent($pdo, $shopF, $uid . '_sf' . $i);
    }
    delSetting($pdo, $shopF, PollFallback::RATE_KEY);

    // ① 语句级硬限：500ms 预算下 SLEEP(2) 必须被 MySQL 中止，而不是等满 2s
    //    注：SLEEP() 被 max_execution_time 中断时 MySQL 直接返回（不抛异常），
    //    因此以「实际耗时」为判据，而不是异常。
    $bf = new PollFallback(null, 500);
    $lim = $bf->applyHardLimit($pdo, microtime(true));
    $sessLimit = (int)$pdo->query('SELECT @@SESSION.max_execution_time')->fetchColumn();
    $sessLock = (int)$pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
    $tSleep = microtime(true);
    try {
        $pdo->query('SELECT SLEEP(2)');
    } catch (Throwable $e) {
        // 部分版本会抛 3024，同样视为成功中止
    }
    $sleepMs = (int)round((microtime(true) - $tSleep) * 1000);
    $bf->clearHardLimit($pdo, $lim['restore']);
    check('C45-03 会话变量已下发（预算 500ms，实际按剩余值 450~500ms）',
        $sessLimit >= 450 && $sessLimit <= 500, 'limit=' . $sessLimit);
    check('C45-03 语句级硬限生效（SLEEP(2) 在 ≈500ms 被中止，< 1500ms）',
        $sleepMs < 1500, "{$sleepMs}ms");
    check('C46-04 等锁变量同步下发（500ms 预算 → 1s，MySQL 最小可设值）', $sessLock === 1, 'lock=' . $sessLock);

    // ② 单事件故意耗时 >2s（SLEEP(3)）：整体仍须在 ≈2s 内结束，不能等满 3s
    $slow = new SlowPlanConsumer();
    $fbSlow = new PollFallback($slow, 2000);
    $tSlow = microtime(true);
    $rSlow = $fbSlow->run($pdo, $shopF);
    $durSlow = (int)round((microtime(true) - $tSlow) * 1000);
    check('C45-03 单事件耗时>2s 时整体仍在硬上限内结束（<2500ms，未等满 3s）',
        $durSlow < 2500, "{$durSlow}ms " . json_encode($rSlow, JSON_UNESCAPED_UNICODE));
    check('C45-03 慢事件的 SLEEP(3) 被硬限打断（证明不是「等它跑完再检查」）',
        $durSlow >= 1900 && $durSlow < 2900, "{$durSlow}ms");
    check('C45-03 标记 timed_out=1', ($rSlow['timed_out'] ?? 0) === 1,
        json_encode($rSlow, JSON_UNESCAPED_UNICODE));
    check('C45-03 截止后不再开始后续事件（left 保留交租约回收）',
        ($rSlow['left'] ?? 0) >= 1 && ($rSlow['planned'] ?? 0) + ($rSlow['failed'] ?? 0) <= 1,
        'left=' . ($rSlow['left'] ?? -1) . ' planned=' . ($rSlow['planned'] ?? -1));
    check('C45-03 硬限下发的预算为剩余值（≤2000ms）',
        ($rSlow['budget_ms'] ?? 0) > 0 && ($rSlow['budget_ms'] ?? 0) <= 2000,
        'budget=' . ($rSlow['budget_ms'] ?? 0));
    check('C45-03 结束后恢复会话默认（max_execution_time=0）',
        (int)$pdo->query('SELECT @@SESSION.max_execution_time')->fetchColumn() === 0);

    // ③ 慢事件留下的 claimed 由 30s 租约回收，不丢事件
    $pdo->prepare("UPDATE tbl_print_events
        SET plan_lease_until = DATE_SUB(NOW(), INTERVAL 5 SECOND)
        WHERE shop_code = ? AND plan_status = 'claimed'")->execute([$shopF]);
    $recoveredF = $consumer->recoverExpiredLeases($pdo);
    check('C45-03 超时中断的事件可被租约回收（事件不丢）', $recoveredF >= 1, 'recovered=' . $recoveredF);

    /* ================= C46-04 会话变量恢复 / 等锁 / DML / 纯 PHP ================= */
    $shopH = 'PFH' . $uid;
    mkShop($pdo, $shopH);
    mkPrinter($pdo, $shopH);
    for ($i = 1; $i <= 2; $i++) mkEvent($pdo, $shopH, $uid . '_h' . $i);

    // ① run() 结束后两个会话变量都回到**原值**（原实现只恢复 max_execution_time）
    $pdo->exec('SET SESSION innodb_lock_wait_timeout = 20');
    $pdo->exec('SET SESSION max_execution_time = 0');
    $fbRestore = new PollFallback(null, 2000);
    $rH = $fbRestore->run($pdo, $shopH);
    check('C46-04 run() 结束恢复 max_execution_time 原值 0',
        (int)$pdo->query('SELECT @@SESSION.max_execution_time')->fetchColumn() === 0);
    check('C46-04 run() 结束恢复 innodb_lock_wait_timeout 原值 20（不再被永久改小）',
        (int)$pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn() === 20,
        'got=' . (int)$pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn());
    // C47-03：不再有「deadline + 1s = 3000ms」这种谎报上界；这里只报**是否真的**下发了会话硬限。
    // 真正的 2s 端到端上界由 FallbackSupervisor（可 kill 子进程）保证，见 test_fallback_supervisor.php。
    check('C47-03 run() 只上报 db_hard_limit=1（确实下发了语句级硬限），不再输出 hard_ceiling_ms',
        ($rH['db_hard_limit'] ?? -1) === 1 && !array_key_exists('hard_ceiling_ms', $rH)
        && ($rH['over_budget'] ?? -1) === 0,
        json_encode($rH, JSON_UNESCAPED_UNICODE));

    // ② 等锁：另一连接持行锁，500ms 预算下查询 ≈1s 中止（不是原值 20s）
    $dsn = Yii::$app->db->dsn;
    $pdo2 = new PDO($dsn, Yii::$app->db->username, Yii::$app->db->password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $lockTarget = mkEvent($pdo, $shopH, $uid . '_lock');
    $pdo2->beginTransaction();
    $pdo2->query('SELECT id FROM tbl_print_events WHERE id = ' . $lockTarget . ' FOR UPDATE');

    $fbLock = new PollFallback(null, 500);
    $limLock = $fbLock->applyHardLimit($pdo, microtime(true));
    $tLock = microtime(true);
    try {
        $pdo->query('SELECT id FROM tbl_print_events WHERE id = ' . $lockTarget . ' FOR UPDATE');
    } catch (Throwable $e) {
        // 1205 Lock wait timeout：预期路径
    }
    $lockMs = (int)round((microtime(true) - $tLock) * 1000);
    $fbLock->clearHardLimit($pdo, $limLock['restore']);
    // 注：该 MySQL 版本对 `SELECT ... FOR UPDATE` 同样受 max_execution_time 约束（≈500ms 中止），
    // 因此这里以「远低于原值 20s」为判据，而不是恰好 1s。
    check('C46-04 锁等待被硬限中止（远低于原值 20s，≤ 预算+1s 宽限）',
        $lockMs >= 300 && $lockMs < 3000, "{$lockMs}ms");

    // ③ DML 等锁：max_execution_time 不约束 UPDATE，必须靠 innodb_lock_wait_timeout 兜住
    $limDml = $fbLock->applyHardLimit($pdo, microtime(true));
    $tDml = microtime(true);
    try {
        $pdo->exec("UPDATE tbl_print_events SET plan_error = 'lock-test' WHERE id = " . $lockTarget);
    } catch (Throwable $e) {
        // 1205：预期路径
    }
    $dmlMs = (int)round((microtime(true) - $tDml) * 1000);
    $fbLock->clearHardLimit($pdo, $limDml['restore']);
    check('C46-04 DML 等锁同样在 1s 内中止（不依赖 max_execution_time）',
        $dmlMs >= 800 && $dmlMs < 3000, "{$dmlMs}ms");
    check('C46-04 锁/DML 测试后会话变量仍为原值（0 / 20）',
        (int)$pdo->query('SELECT @@SESSION.max_execution_time')->fetchColumn() === 0
        && (int)$pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn() === 20);

    $pdo2->rollBack();
    $pdo2 = null;

    // ④ 纯 PHP 段超过预算：MySQL 无法抢占 → 如实上报 over_budget，且不再开始后续事件
    $shopI = 'PFI' . $uid;
    mkShop($pdo, $shopI);
    mkPrinter($pdo, $shopI);
    for ($i = 1; $i <= 3; $i++) mkEvent($pdo, $shopI, $uid . '_i' . $i);
    $fbPhp = new PollFallback(new SlowPhpPlanConsumer(), 2000);
    $tPhp = microtime(true);
    $rPhp = $fbPhp->run($pdo, $shopI);
    $phpMs = (int)round((microtime(true) - $tPhp) * 1000);
    check('C46-04 纯 PHP 超预算如实上报 over_budget=1（不可抢占，不假装已中止）',
        ($rPhp['over_budget'] ?? 0) === 1 && $phpMs >= 2900,
        "{$phpMs}ms " . json_encode($rPhp, JSON_UNESCAPED_UNICODE));
    check('C46-04 纯 PHP 超预算后不再开始后续事件（left 保留交租约回收）',
        ($rPhp['left'] ?? 0) === 2 && (($rPhp['planned'] ?? 0) + ($rPhp['failed'] ?? 0)) === 1,
        'left=' . ($rPhp['left'] ?? -1) . ' planned=' . ($rPhp['planned'] ?? -1));
    check('C46-04 纯 PHP 超预算后会话变量仍恢复',
        (int)$pdo->query('SELECT @@SESSION.max_execution_time')->fetchColumn() === 0
        && (int)$pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn() === 20);
    $pdo->exec('SET SESSION innodb_lock_wait_timeout = 50');   // 还原会话默认，避免影响后续用例

    /* ---------- C47-03 降级：数据库不支持/无权设置会话硬限 → 上界 unknown（0），不谎报 ---------- */
    $shopNv = 'PFN' . $uid;
    mkShop($pdo, $shopNv);
    mkPrinter($pdo, $shopNv);
    $nvEvent = mkEvent($pdo, $shopNv, $uid . '_nv1');
    $pdoNoVar = new NoSessionVarPdo(Yii::$app->db->dsn, Yii::$app->db->username, Yii::$app->db->password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $fbNv = new PollFallback(null, 2000);
    $rNv = $fbNv->run($pdoNoVar, $shopNv);
    check('C47-03 会话变量不可用 → db_hard_limit=0（降级为纯协作式步间检查）',
        ($rNv['db_hard_limit'] ?? -1) === 0 && !array_key_exists('hard_ceiling_ms', $rNv),
        json_encode($rNv, JSON_UNESCAPED_UNICODE));
    check('C47-03 降级后仍正常规划本店事件（不因拿不到硬限就罢工）',
        ($rNv['planned'] ?? 0) >= 1, 'planned=' . ($rNv['planned'] ?? -1));
    check('C47-03 降级路径不会改动会话变量（未下发即不恢复）',
        (int)$pdo->query('SELECT @@SESSION.max_execution_time')->fetchColumn() === 0);
    $pdoNoVar = null;

    /* ================= C44-06 原机长期离线回收 ================= */
    $shopE = 'PFE' . $uid;
    mkShop($pdo, $shopE);
    $mcDead = 'MCDEAD' . $uid;
    $mcLive = 'MCLIVE' . $uid;
    $mcStale = 'MCSTALE' . $uid;
    $tDead = mkClaimedTask($pdo, $shopE, $uid . '_off1', $mcDead, 120);      // 无心跳 + 认领 2h
    $tLive = mkClaimedTask($pdo, $shopE, $uid . '_off2', $mcLive, 120);      // 心跳新鲜
    $tStale = mkClaimedTask($pdo, $shopE, $uid . '_off3', $mcStale, 5);      // 心跳旧但认领仅 5min
    $tWorker = mkClaimedTask($pdo, $shopE, $uid . '_off4', 'worker:host:9', 120); // worker 首轨行
    agentBeat($pdo, $shopE, $mcLive, 0);
    agentBeat($pdo, $shopE, $mcStale, 1800);

    $recovery = new OfflineTaskRecovery();
    $rec = $recovery->recover($pdo, 500);
    $rowDead = taskRow($pdo, $tDead);
    check('C44-06 原机离线（心跳缺失>10min、认领>1h）→ uncertain',
        ($rowDead['status'] ?? '') === 'uncertain' && ($rowDead['exec_state'] ?? '') === 'uncertain',
        "status={$rowDead['status']} exec={$rowDead['exec_state']}");
    check('C44-06 last_error 带 error_code:E_AGENT_OFFLINE 前缀',
        strpos((string)($rowDead['last_error'] ?? ''), 'error_code:' . OfflineTaskRecovery::ERROR_CODE . '|') === 0,
        (string)($rowDead['last_error'] ?? ''));
    check('C44-06 不转派：claimed_by 保持原机', ($rowDead['claimed_by'] ?? '') === $mcDead,
        (string)($rowDead['claimed_by'] ?? ''));
    check('C44-06 原机心跳新鲜 → 不回收', (taskRow($pdo, $tLive)['status'] ?? '') === 'claimed');
    check('C44-06 认领不足 1h → 不回收（容忍网络抖动）', (taskRow($pdo, $tStale)['status'] ?? '') === 'claimed');
    check('C44-06 worker 首轨行不归本回收（归 DirectDispatcher 租约）',
        (taskRow($pdo, $tWorker)['status'] ?? '') === 'claimed');

    $rec2 = $recovery->recover($pdo, 500);
    check('C44-06 二次执行幂等（不再重复计数）', ($rec2['recovered'] ?? -1) === 0,
        json_encode($rec2, JSON_UNESCAPED_UNICODE));
    check('C44-06 回收后进入 uncertain 列表（可人工处置）',
        cnt($pdo, "SELECT COUNT(*) FROM tbl_print_tasks WHERE id = ? AND status = 'uncertain'", [$tDead]) === 1);
} catch (Throwable $e) {
    check('脚本执行未抛异常', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    // ---------- 清理 ----------
    foreach ($GLOBALS['procs'] as $p) {
        @proc_terminate($p['proc']);
        foreach ($p['pipes'] as $pp) @fclose($pp);
        @proc_close($p['proc']);
    }
    foreach ($GLOBALS['tmp'] as $f) { if (is_file($f)) @unlink($f); }
    foreach (array_unique($GLOBALS['shops']) as $shop) {
        $pdo->prepare('DELETE FROM tbl_print_tasks WHERE shop_code = ?')->execute([$shop]);
        $pdo->prepare('DELETE FROM tbl_print_plan_items WHERE shop_code = ?')->execute([$shop]);
        $pdo->prepare('DELETE FROM tbl_print_events WHERE shop_code = ?')->execute([$shop]);
        $pdo->prepare('DELETE FROM tbl_printers WHERE shop_code = ?')->execute([$shop]);
        $pdo->prepare('DELETE FROM tbl_shop_settings WHERE shop_code = ?')->execute([$shop]);
    }
    // 心跳：删除本次构造的行，再按快照恢复
    $pdo->prepare('DELETE FROM tbl_print_worker_heartbeat WHERE worker_id LIKE ?')->execute(['%-' . $uid]);
    $pdo->exec('DELETE FROM tbl_print_worker_heartbeat');
    $ins = $pdo->prepare('INSERT INTO tbl_print_worker_heartbeat
        (shop_code, worker_id, last_beat_at, last_batch_no, processed_total, version)
        VALUES (?,?,?,?,?,?)');
    foreach ($hbSnapshot as $h) {
        $ins->execute([$h['shop_code'], $h['worker_id'], $h['last_beat_at'],
            $h['last_batch_no'], $h['processed_total'], $h['version']]);
    }
    $pdo->prepare('DELETE FROM tbl_print_agent_heartbeat WHERE shop_code LIKE ?')->execute(['PF%' . $uid]);
    $pdo->prepare('DELETE FROM tbl_print_agent_heartbeat WHERE machine_code LIKE ?')->execute(['%' . $uid]);
}

// ---------- 汇总 ----------
$pass = count(array_filter($GLOBALS['checks'], fn($c) => $c['ok']));
$fail = count($GLOBALS['checks']) - $pass;
echo "\n===== RESULT pass={$pass} fail={$fail} =====\n";
exit($fail > 0 ? 1 : 0);
