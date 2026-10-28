<?php
/**
 * 兜底规划「可终止执行」验证（C47-03 / C47-05）。
 *
 * 契约：poll 兜底单次端到端 ≤ 2s（wall-clock，含认领、规划、序列化、进程启停）。
 * 实现：FallbackSupervisor 把整段规划放进子进程（php yii print-worker/fallback），
 *       父请求到 2s 立即终止进程树；被终止时事件保持 claimed，由 30s 租约回收。
 *
 * 覆盖：
 *   ① 受控执行可用性（php CLI + yii 入口 + proc_open）与 hardCeiling=2000；
 *   ② 正常路径：预算内完成 → timed_out=0、结果文件可读、事件真的被规划；
 *   ③ 纯 PHP 阻塞 3s（SLEEP 在 PHP 侧，MySQL max_execution_time 拿它没办法）：
 *      父调用 ≈2s 返回、子进程被终止且进程已消失、事件仍是 claimed、无临时文件残留；
 *      之后租约回收（30s）把事件放回 pending —— 不丢事件；
 *   ④ 无法受控（php CLI 不可用）→ supported=0 且 hard_ceiling_ms=0（unknown，不谎报）；
 *   ⑤ 无残留：子进程 pid 已消失、无监听端口、临时结果/日志文件已清理。
 *
 * 隔离库运行，自清（事件/计划/任务/打印机/门店）。
 */
define('YII_ENV', 'test');
define('YII_DEBUG', true);
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';
$config = require __DIR__ . '/../config/console.php';
new yii\console\Application($config);

use app\print\FallbackSupervisor;
use app\print\PollFallback;
use app\print\PrintPlanConsumer;

$pdo = Yii::$app->db->getMasterPdo();
$uid = 'fbs' . mt_rand(100000, 999999);
$GLOBALS['checks'] = [];
$GLOBALS['shops'] = [];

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
}

function mkPrinter(PDO $pdo, string $shop, string $addr = '127.0.0.1:9100'): int
{
    $pdo->prepare('INSERT INTO tbl_printers
        (shop_code, name, type, connection, address, local_name, enabled, status, created_at)
        VALUES (?, ?, ?, ?, ?, \'\', 1, ?, NOW())')
        ->execute([$shop, 'FBS-' . $shop, '厨打机', '网口', $addr, '在线']);
    return (int)$pdo->lastInsertId();
}

function mkEvent(PDO $pdo, string $shop, string $eid): int
{
    $payload = json_encode([
        'requestId' => $eid, 'shopCode' => $shop, 'eventType' => 'make',
        'sourceCode' => 'kds', 'device' => 'FBS探针',
        'bizRef' => ['bizType' => 'order', 'bizNo' => 'FBS-' . $eid, 'orderId' => 0, 'tableNo' => 'T01'],
        'lines' => [['productId' => 90001, 'name' => 'FBS菜', 'qty' => 1, 'price' => 5.0]],
        'operatorName' => 'FBS', 'occurredAt' => date('Y-m-d H:i:s'),
    ], JSON_UNESCAPED_UNICODE);
    $pdo->prepare('INSERT INTO tbl_print_events
        (shop_code, request_id, event_id, event_type, source_code, device, biz_type, biz_no,
         order_id, payload, payload_hash, plan_status, plan_attempts, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, \'pending\', 0, NOW())')
        ->execute([$shop, $eid, $eid, 'make', 'kds', 'FBS探针', 'order', 'FBS-' . $eid, $payload,
            hash('sha256', $payload)]);
    return (int)$pdo->lastInsertId();
}

/** OS 级「原进程实例已消失」确认（受控 helper 轮询 + StartTime 身份比对；true=已消失） */
function osGone(int $pid, ?string $expectedIdentity): ?bool
{
    return FallbackSupervisor::osConfirmGoneStandalone($pid, $expectedIdentity, 5000);
}

/** 临时目录里 pfb_* 残留数（结果/日志文件必须被清掉） */
function tempResidue(): int
{
    $n = 0;
    foreach ((array)glob(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pfb_*') as $f) {
        if (is_file($f)) $n++;
    }
    return $n;
}

echo "== 兜底规划可终止执行（C47-03）==\n";
$residueBefore = tempResidue();

/* ================= ① 受控执行可用性 ================= */
$sup = new FallbackSupervisor(PollFallback::DEADLINE_MS);
check('C47-03 受控执行可用（php CLI + yii 入口 + proc_open）', $sup->isSupported(),
    'php=' . $sup->phpBinary());
check('C47-03 可证明时 hardCeilingMs = 2000（契约 2s）',
    $sup->hardCeilingMs() === 2000, 'got=' . $sup->hardCeilingMs());

/* ================= ② 正常路径：预算内完成 ================= */
$shopFast = 'FBSA' . $uid;
mkShop($pdo, $shopFast);
mkPrinter($pdo, $shopFast);
for ($i = 1; $i <= 2; $i++) mkEvent($pdo, $shopFast, $uid . '_a' . $i);

$rFast = $sup->run($shopFast);
$fastTasks = cnt($pdo, 'SELECT COUNT(*) FROM tbl_print_tasks WHERE shop_code = ?', [$shopFast]);

check('C47-03 正常路径：预算内完成（timed_out=0、terminated=0）',
    ($rFast['timed_out'] ?? -1) === 0 && ($rFast['terminated'] ?? -1) === 0,
    json_encode(['wall' => $rFast['wall_ms'] ?? -1, 'exit' => $rFast['child_exit'] ?? null]));
check('C47-03 正常路径：墙钟 < 2000ms', ($rFast['wall_ms'] ?? 9999) < 2000, ($rFast['wall_ms'] ?? -1) . 'ms');
check('C47-03 正常路径：可证明上界报 2000', ($rFast['hard_ceiling_ms'] ?? 0) === 2000,
    'got=' . ($rFast['hard_ceiling_ms'] ?? -1));
check('C47-03 正常路径：子进程结果可读（ok=1 且真的规划了事件）',
    !empty($rFast['result']['ok']) && ($rFast['result']['planned'] ?? 0) >= 1,
    json_encode($rFast['result'] ?? null, JSON_UNESCAPED_UNICODE));
check('C47-03 正常路径：事件真的落成 print_tasks（兜底确实干活了）', $fastTasks >= 1,
    'tasks=' . $fastTasks);
check('C47-03 正常路径：被认领的事件不再停留在 pending',
    cnt($pdo, "SELECT COUNT(*) FROM tbl_print_events WHERE shop_code = ? AND plan_status = 'pending'",
        [$shopFast]) === 0);

/* ================= ③ 纯 PHP 阻塞 3s：2s 必须硬终止 ================= */
$shopSlow = 'FBSB' . $uid;
mkShop($pdo, $shopSlow);
mkPrinter($pdo, $shopSlow);
$slowEvent = mkEvent($pdo, $shopSlow, $uid . '_b1');

putenv('PRINT_FALLBACK_TEST_PHP_SLEEP_MS=3000');   // 子进程在纯 PHP 段睡 3s（不可被 MySQL 抢占）
$tSlow = microtime(true);
$rSlow = $sup->run($shopSlow, null, $tSlow);       // C48-02：从入口 t0 计预算
$slowWall = (int)round((microtime(true) - $tSlow) * 1000);
putenv('PRINT_FALLBACK_TEST_PHP_SLEEP_MS');        // 清除

check('C48-02 纯 PHP 阻塞 3s：父调用端到端 ≤ 2000ms（wall-clock，含入口）',
    $slowWall <= 2000, $slowWall . 'ms');
check('C48-02 纯 PHP 阻塞 3s：supervisor 报告的 wall 与实测一致且 ≤ budget',
    ($rSlow['wall_ms'] ?? 9999) <= 2000 && abs(($rSlow['wall_ms'] ?? 0) - $slowWall) <= 60,
    'reported=' . ($rSlow['wall_ms'] ?? -1) . ' measured=' . $slowWall);
check('C47-03 纯 PHP 阻塞 3s：timed_out=1 且 terminated=1（OS 级证据确认子进程被终止）',
    ($rSlow['timed_out'] ?? 0) === 1 && ($rSlow['terminated'] ?? 0) === 1,
    json_encode(['timeout' => $rSlow['timed_out'] ?? -1, 'term' => $rSlow['terminated'] ?? -1,
        'kill_ms' => $rSlow['kill_ms'] ?? -1,
        'os_backend' => $rSlow['os_backend'] ?? '', 'os_evidence' => $rSlow['os_evidence'] ?? '']));
check('C48-02 纯 PHP 阻塞 3s：wall ≤ budget 且清理完成 → 才可报 hard_ceiling=2000',
    ($rSlow['hard_ceiling_ms'] ?? 0) === 2000, 'got=' . ($rSlow['hard_ceiling_ms'] ?? -1));
check('C47-03 纯 PHP 阻塞 3s：被杀后无结果文件（不把半成品当成功）',
    ($rSlow['result'] ?? null) === null);

// C48-01/C48-05：supervisor 返回后等 3.5s，再断言原进程实例/文件/数据库均无残留。
// 只按 kill 前捕获的 StartTime.Ticks 身份判定：PID 被复用但 ticks 不同，仍说明原实例已消失。
// 不再使用 tasklist 的纯 PID 快照作为并列条件，避免 Windows 将刚释放的 PID 分配给检查进程自身。
sleep(4);
$slowPid = (int)($rSlow['child_pid'] ?? 0);
$slowIdentity = $rSlow['child_identity'] ?? null;
$standalone = osGone($slowPid, is_string($slowIdentity) ? $slowIdentity : null);
check('C48-01 返回 3.5s 后：子进程原实例已从 OS 进程表消失（StartTime.Ticks 身份比对）',
    is_string($slowIdentity) && $slowIdentity !== '' && $standalone === true,
    'pid=' . $slowPid . ' identity=' . var_export($slowIdentity, true)
        . ' osConfirm=' . var_export($standalone, true));
check('C48-01 返回 3.5s 后：无临时 pfb_* 文件残留',
    tempResidue() === $residueBefore,
    'before=' . $residueBefore . ' after=' . tempResidue());
check('C48-01 返回 3.5s 后：被杀那轮没有新增 print_tasks（无半成品出纸计划）',
    cnt($pdo, 'SELECT COUNT(*) FROM tbl_print_tasks WHERE shop_code = ?', [$shopSlow]) === 0);

$slowRow = one($pdo, 'SELECT * FROM tbl_print_events WHERE id = ?', [$slowEvent]);
check('C47-03 纯 PHP 阻塞 3s：事件保持 claimed（不丢、不重复规划）',
    ($slowRow['plan_status'] ?? '') === 'claimed', (string)($slowRow['plan_status'] ?? ''));

// 30s 租约回收：被终止的 claimed 事件回到 pending，下一轮可再次规划
$pdo->prepare("UPDATE tbl_print_events
    SET plan_lease_until = DATE_SUB(NOW(), INTERVAL 5 SECOND)
    WHERE shop_code = ? AND plan_status = 'claimed'")->execute([$shopSlow]);
$recovered = (new PrintPlanConsumer())->recoverExpiredLeases($pdo);
check('C47-03 被终止的事件由 30s 租约回收（回到 pending，事件不丢）',
    $recovered >= 1
    && one($pdo, 'SELECT plan_status FROM tbl_print_events WHERE id = ?', [$slowEvent])['plan_status'] === 'pending',
    'recovered=' . $recovered);

/* ================= ③b 入口前置耗时计入 2s 预算（C48-02） ================= */
$shopEntry = 'FBSD' . $uid;
mkShop($pdo, $shopEntry);
mkPrinter($pdo, $shopEntry);
mkEvent($pdo, $shopEntry, $uid . '_d1');

putenv('PRINT_FALLBACK_TEST_PHP_SLEEP_MS=3000');
$tEntry = microtime(true) - 0.4;                   // 模拟入口处已消耗 400ms（健康检查/限频等）
$tRun = microtime(true);
$rEntry = $sup->run($shopEntry, null, $tEntry);
$runSpan = (int)round((microtime(true) - $tRun) * 1000);
putenv('PRINT_FALLBACK_TEST_PHP_SLEEP_MS');

check('C48-02 入口前置消耗 400ms：终止发起线随之前移（run 自身跨度 ≤ 2000ms，不做下界假设）',
    $runSpan <= 2000, 'span=' . $runSpan . 'ms');
check('C48-02 入口前置消耗 400ms：wall_ms 从入口 t0 起算且 ≤ 2000ms（不做下界假设）',
    ($rEntry['wall_ms'] ?? 9999) <= 2000,
    'wall=' . ($rEntry['wall_ms'] ?? -1) . 'ms');
check('C48-02 入口前置消耗 400ms：wall ≤ budget 且终止确认 → hard_ceiling=2000',
    ($rEntry['hard_ceiling_ms'] ?? 0) === 2000, 'got=' . ($rEntry['hard_ceiling_ms'] ?? -1));
check('C48-02 入口预算耗尽：剩余 < 200ms 时不再启动子进程（budget_exhausted，ceiling=0）',
    (function () use ($sup, $shopEntry) {
        putenv('PRINT_FALLBACK_TEST_PHP_SLEEP_MS=3000');
        $t = microtime(true) - 1.95;               // 入口已耗 1950ms → 只剩 50ms
        $r = $sup->run($shopEntry, null, $t);
        putenv('PRINT_FALLBACK_TEST_PHP_SLEEP_MS');
        return ($r['error'] ?? '') === 'budget_exhausted' && ($r['hard_ceiling_ms'] ?? -1) === 0;
    })());

/* ================= ④ 无法受控 → hard_ceiling 报 unknown（0） ================= */
$shopNo = 'FBSC' . $uid;
mkShop($pdo, $shopNo);
$noEvent = mkEvent($pdo, $shopNo, $uid . '_c1');

putenv('PRINT_PHP_BINARY=off');   // 运维开关：显式禁用受控执行
$supNo = new FallbackSupervisor(PollFallback::DEADLINE_MS);
$supportedNo = $supNo->isSupported();          // 先取值，再清环境（isSupported 是懒计算的）
$rNo = $supNo->run($shopNo);
putenv('PRINT_PHP_BINARY');

check('C47-03 受控执行被禁用（PRINT_PHP_BINARY=off）→ isSupported=false', !$supportedNo);
check('C47-03 无法受控 → hard_ceiling_ms=0（unknown，不谎报 3000ms）',
    ($rNo['hard_ceiling_ms'] ?? -1) === 0 && ($rNo['supported'] ?? 1) === 0,
    json_encode(['ceiling' => $rNo['hard_ceiling_ms'] ?? -1, 'supported' => $rNo['supported'] ?? -1]));
check('C47-03 无法受控 → 干脆不规划（不在请求里跑不可中断的活）',
    one($pdo, 'SELECT plan_status FROM tbl_print_events WHERE id = ?', [$noEvent])['plan_status'] === 'pending'
    && cnt($pdo, 'SELECT COUNT(*) FROM tbl_print_tasks WHERE shop_code = ?', [$shopNo]) === 0);

/* ================= ⑤ 无残留 ================= */
sleep(0);   // 留出文件系统/进程回收的极小窗口
check('C47-03 临时结果/日志文件零残留', tempResidue() === $residueBefore,
    'before=' . $residueBefore . ' after=' . tempResidue());

/* ================= 清理 ================= */
foreach ($GLOBALS['shops'] as $shop) {
    $pdo->prepare('DELETE FROM tbl_print_tasks WHERE shop_code = ?')->execute([$shop]);
    $pdo->prepare('DELETE FROM tbl_print_plan_items WHERE shop_code = ?')->execute([$shop]);
    $pdo->prepare('DELETE FROM tbl_print_events WHERE shop_code = ?')->execute([$shop]);
    $pdo->prepare('DELETE FROM tbl_printers WHERE shop_code = ?')->execute([$shop]);
}

$pass = 0;
$fail = 0;
$names = [];
foreach ($GLOBALS['checks'] as $c) {
    if ($c['ok']) $pass++;
    else { $fail++; $names[] = $c['name']; }
}
echo "\n===== 结果：PASS={$pass} FAIL={$fail} =====\n";
if ($names) {
    echo "失败断言：\n";
    foreach ($names as $n) echo '  - ' . $n . "\n";
}
exit($fail > 0 ? 1 : 0);
