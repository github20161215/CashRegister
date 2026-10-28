<?php
/**
 * 后端接口冒烟测试 —— 业务规则的机器可校验副本
 *
 * 为什么要有它：本项目的业务代码几乎全部由 AI 会话产出，会话之间互无记忆，
 * 业务行为只存在于代码里，没人能靠脑子记住「原本应该是什么行为」。
 * 本脚本就是那份副本：每次大改（trait 拆分 / 鉴权调整 / 算价重构 / 依赖升级……）后跑一遍，
 * 几分钟内回答「37 个断言全过」还是「第 N 条挂了」。
 *
 * 用法（必须用与后端相同的 PHP 版本）：
 *   C:\php83\php.exe scripts\smoke.php             # 后端没跑会自动拉起（复用 8081 优先，否则动态空闲端口自起）
 *   C:\php83\php.exe scripts\smoke.php --keep      # 保留测试数据不清理（人工检查用）
 *   退出码：0 = 全部通过；1 = 有 FAIL（可直接接 CI / pre-commit 钩子）
 *
 * 断言分组：
 *   G0 环境       后端可达
 *   G1 L0 白名单  匿名可用接口 + 响应形状（前端合同）
 *   G2 防火墙     匿名/伪造凭据必须 401（L1/L1.5/L2 抽样）+ 跨域预检
 *   G3 登录令牌   错密码拒绝 / 登录发 token / token 放行 L2
 *   G4 金额主链路 开台→下单→收款(orderKey 匿名支付)→自动结账→详情→退款→重复退款护栏
 *   G5 业务合同   会员储值档位 / 会员查询放行
 *
 * 副作用与清理（自造自清）：
 *   - 全部请求打真实本地后端 + 真实 CashRegister 库
 *   - G4 会造一笔真实订单（remark 含 SMOKE），结束时自动删除订单/明细/收款/退款/库存流水/操作日志，
 *     并把桌台与商品库存还原为测试前快照（--keep 可跳过清理）
 *   - 挑菜自动避开「已绑档口」的分类，不会向下厨打印机真实出纸
 *   - 除 G4 造单外全部断言无副作用（匿名拒绝类断言本来就进不了业务层）
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');
date_default_timezone_set('Asia/Shanghai');

if (PHP_SAPI !== 'cli') { exit("只能命令行运行\n"); }

const MC       = 'A07C-95D8-5FF0-52D5-B6C1-345A-63F7-A3C8'; // 收银机完整机器码（tbl_device_binds 归一化后 32 位）
const MC_FAKE  = 'DEAD-BEEF-0000-0000';      // 伪造机器码
const EMP      = 'GX1027';                   // 演示环境收银员（陈晓丽）
const PWD      = '123456';                   // 演示环境收银员密码（1..6 顺序六位）
const SMOKE    = 'SMOKE冒烟测试';            // 造单标记（remark / 退款原因）

$KEEP = in_array('--keep', $argv, true);

/** 本机机器码绑定的店铺码（与后端 currentShopCode() 同口径：status='正常' 的最后一条绑定） */
function shopCode(): string
{
    static $s = null;
    if ($s !== null) return $s;
    $st = db()->prepare("SELECT shop_code FROM tbl_device_binds
                          WHERE REPLACE(machine_code, '-', '') = REPLACE(?, '-', '') AND status = '正常'
                          ORDER BY id DESC LIMIT 1");
    $st->execute([MC]);
    $s = (string)($st->fetchColumn() ?: 'SH-1027');
    return $s;
}

/* ============================================================
 * 基础设施：数据库 / HTTP / 内建服务器
 * ========================================================== */

/** 读 backend config/db.php 并解析 dsn，返回 PDO */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $cfg = @include __DIR__ . '/../config/db.php';
    if (!is_array($cfg) || empty($cfg['dsn'])) {
        fwrite(STDERR, "读不到 config/db.php，请在本目录结构内运行\n");
        exit(1);
    }
    $dsn = (string)$cfg['dsn'];
    preg_match('/host=([^;]+)/', $dsn, $m)   ? $host = $m[1] : $host = '127.0.0.1';
    preg_match('/port=(\d+)/', $dsn, $m)     ? $port = $m[1] : $port = '3306';
    preg_match('/dbname=([^;]+)/', $dsn, $m) ? $name = $m[1] : $name = 'CashRegister';
    $pdo = new PDO(
        "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
        (string)$cfg['username'],
        (string)$cfg['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    return $pdo;
}

$BASE = '';        // http://127.0.0.1:<port>
$PROC = null;      // 自起的内建服务器进程
$SMOKE_PORT = 0;   // 自起服务器端口（复用外部后端时保持 0，退出时不碰外部进程）
$SMOKE_LISTENER_PIDS = [];  // 启动成功时固化的实际监听 PID（§51.4-2，清理时优先使用）

/**
 * C41-03/§51.4-1：读取占用指定端口的实际监听 PID（跨环境兜底）。
 * ① 优先 PowerShell Get-NetTCPConnection（受管环境可能拒绝访问）；
 * ② 失败/为空 → 解析 netstat -ano -p TCP 的 LISTENING 行（不依赖 PS，受限环境可用）；
 * ③ 两种都无结果 → 明确输出查询失败，绝不静默返回空数组。
 * proc_open PID 与真实监听 PID 在 Windows 上可能不同（命令包装层/子进程），
 * 清理必须以端口实际 owner 为准（§51.2 实测：proc_open 3092 ≠ 监听 24896）。
 * @return int[] 实际监听该端口的进程 PID 列表（确认无监听或查询失败返回空数组，差异见输出）
 */
function listeningPids(int $port, bool $verbose = false): array
{
    // ① PowerShell Get-NetTCPConnection
    $out = [];
    @exec('powershell -NoProfile -Command "'
         . '(Get-NetTCPConnection -LocalPort ' . $port . ' -State Listen -ErrorAction SilentlyContinue)'
         . ' | Select-Object -ExpandProperty OwningProcess -Unique"', $out);
    $pids = [];
    foreach ($out as $line) {
        $pid = (int)trim($line);
        if ($pid > 0) $pids[] = $pid;
    }
    if ($pids) return array_values(array_unique($pids));

    // ② netstat 兜底：解析本地地址以 :port 结尾且状态为 LISTENING 的行
    $out = [];
    @exec('netstat -ano -p TCP', $out);
    foreach ($out as $line) {
        if (strpos($line, 'LISTENING') === false) continue;
        // 本地地址列形如 127.0.0.1:59265 / 0.0.0.0:80 / [::]:80，:port 后必须紧跟空白防误匹配
        if (!preg_match('#\s\S+:' . $port . '\s+#', $line)) continue;
        $cols = preg_split('#\s+#', trim($line));
        $last = (int)end($cols);
        if ($last > 0) $pids[] = $last;
    }
    $pids = array_values(array_unique($pids));
    if ($pids) return $pids;

    // ③ 两种方式都无结果：区分「确实无监听」与「查询失败」，不静默
    if ($verbose) {
        if (portListening($port)) {
            fwrite(STDERR, "[警告] 端口 {$port} 仍在监听，但 Get-NetTCPConnection 与 netstat 均未能取得监听 PID（查询失败，非无监听）\n");
        }
    }
    return [];
}

/**
 * C41-03/§51.4-3：读取进程命令行 —— best-effort。
 * 受限环境（Get-CimInstance 拒绝访问）会返回空字符串；调用方不得把「查询失败」
 * 当成「不是本轮实例」而跳过清理（§51.2 的教训），只把它当成无法二次确认。
 */
function pidCommandLine(int $pid): string
{
    $cmd = 'powershell -NoProfile -Command "'
         . 'Get-CimInstance Win32_Process | Where-Object { $_.ProcessId -eq ' . $pid . ' }'
         . ' | Select-Object -ExpandProperty CommandLine"';
    $out = [];
    @exec($cmd, $out);
    return trim(implode(' ', $out));
}

/**
 * C41-03/§51.4+§53.4：清理本轮自起的后端进程并确认端口释放（主流程与 shutdown 共用）。
 * 终止手段优先级（§53.3/§53.4 实测：受限环境下 taskkill 会被 Access denied 拒绝，
 * 而 bypass_shell 方式下 proc_terminate 直接终止监听进程，约 1.2s 内端口释放）：
 *   A. proc_terminate($PROC)（主手段，bypass_shell 下 $PROC 即监听进程）→ 轮询端口；
 *   B. 仍监听 → taskkill proc_open PID 进程树（次要兜底，受限环境可能被拒，失败不阻塞）；
 *   C. 仍监听 → 终止「启动时固化」的监听 PID（$SMOKE_LISTENER_PIDS，taskkill，best-effort；
 *      命令行查询失败不能成为跳过清理的理由，只有「查得到且明确不是本次实例」才跳过）；
 *   D. 仍监听 → 现场重查 listeningPids（含 netstat 兜底），启动清单之外的陌生 PID
 *      必须命令行匹配本次实例才终止（防误杀外部服务；命令行查不到则不杀并如实失败）。
 * 复用外部后端模式（$PROC=null / $SMOKE_PORT=0）一律不清理。
 * @return bool true=端口已释放；false=清理失败（主流程计入 $FAIL 并 exit(1)）
 */
function cleanupBackend(): bool
{
    global $PROC, $SMOKE_PORT, $SMOKE_LISTENER_PIDS;
    if (!($PROC && is_resource($PROC))) return true;   // 复用外部后端：无清理动作
    // A. 主手段：直接终止 $PROC 持有的监听进程（bypass_shell 下无 cmd 包装层）
    @proc_terminate($PROC);
    @proc_close($PROC);
    $PROC = null;
    if ($SMOKE_PORT <= 0) return true;

    // 第一轮轮询：proc_terminate 已送达，端口通常立即释放
    for ($i = 0; $i < 8; $i++) {
        if (!portListening($SMOKE_PORT)) return true;
        usleep(250000);
    }
    // B. 次要兜底：taskkill 原 proc_open PID 进程树（受限环境可能 Access denied，尽力而为）
    foreach ($SMOKE_LISTENER_PIDS as $pid) {
        @exec('taskkill /F /T /PID ' . (int)$pid . ' 2>NUL');
    }
    // C. 第二轮轮询
    for ($i = 0; $i < 8; $i++) {
        if (!portListening($SMOKE_PORT)) return true;
        usleep(250000);
    }
    // D. 仍监听 → 现场重查（netstat 兜底），处理启动后新出现的监听 PID：
    //    陌生 PID 必须命令行匹配本次实例才终止；查不到命令行的不杀，如实报失败。
    foreach (listeningPids($SMOKE_PORT) as $pid) {
        if (in_array($pid, $SMOKE_LISTENER_PIDS, true)) continue;   // 已在 B 处理
        $cl = pidCommandLine($pid);
        if (strpos($cl, '127.0.0.1:' . $SMOKE_PORT) !== false
            || strpos($cl, '-S 127.0.0.1:' . $SMOKE_PORT) !== false) {
            @exec('taskkill /F /T /PID ' . (int)$pid . ' 2>NUL');
        }
    }
    // E. 最终确认
    for ($i = 0; $i < 8; $i++) {
        if (!portListening($SMOKE_PORT)) return true;
        usleep(250000);
    }
    return false;
}

// 兜底：die()/exit()/未捕获异常等异常退出路径也要保证后端被清理（正常结束走主流程显式清理，
// 两者共用 cleanupBackend 与同一份结果）。异常退出路径的退出码本身非 0，这里保证不留残留监听。
register_shutdown_function(function () {
    global $PROC, $SMOKE_PORT;
    if ($PROC && is_resource($PROC)) {
        $ok = cleanupBackend();
        if ($SMOKE_PORT > 0) {
            echo $ok
                ? "\n后端进程清理：OK（端口 {$SMOKE_PORT} 已释放，无残留监听）[异常退出路径兜底]\n"
                : "\n后端进程清理：失败！端口 {$SMOKE_PORT} 仍有进程监听（异常退出路径），请手工排查：netstat -ano | findstr {$SMOKE_PORT}\n";
        }
    }
});

/** 发起 POST/GET/OPTIONS，返回 ['status'=>int, 'body'=>array|null, 'raw'=>string] */
function req(string $route, array $body = [], array $headers = [], string $method = 'POST'): array
{
    global $BASE;
    $url = $BASE . '/index.php?r=' . $route;
    $hdr = 'Content-Type: application/json';
    foreach ($headers as $k => $v) $hdr .= "\r\n{$k}: {$v}";
    $opts = ['http' => [
        'method'        => $method,
        'header'        => $hdr,
        'timeout'       => 20,
        'ignore_errors' => true,
    ]];
    if ($method !== 'GET' && $method !== 'OPTIONS') {
        $opts['http']['content'] = json_encode($body, JSON_UNESCAPED_UNICODE);
    }
    $raw = @file_get_contents($url, false, stream_context_create($opts));
    $status = 0;
    foreach ((array)($http_response_header ?? []) as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) { $status = (int)$m[1]; break; }
    }
    $json = json_decode((string)$raw, true);
    return ['status' => $status, 'body' => is_array($json) ? $json : null, 'raw' => (string)$raw];
}

/**
 * 并发发起同一请求 N 次（curl_multi）：用于验证「同一 clientActionId 并发/重放不双执行业务」。
 * 返回 [{status, body}, ...]。
 */
function reqParallel(string $route, array $body, array $headers = [], int $n = 2): array
{
    global $BASE;
    $url = $BASE . '/index.php?r=' . $route;
    $payload = json_encode($body, JSON_UNESCAPED_UNICODE);
    $hdr = ['Content-Type: application/json'];
    foreach ($headers as $k => $v) $hdr[] = $k . ': ' . $v;

    $mh = curl_multi_init();
    $handles = [];
    for ($i = 0; $i < $n; $i++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => $hdr,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[] = $ch;
    }
    $running = null;
    do {
        curl_multi_exec($mh, $running);
        curl_multi_select($mh, 0.05);
    } while ($running > 0);

    $out = [];
    foreach ($handles as $ch) {
        $raw = (string)curl_multi_getcontent($ch);
        $json = json_decode($raw, true);
        $out[] = [
            'status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
            'body'   => is_array($json) ? $json : null,
        ];
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);
    return $out;
}

/** 探测基址是否可用（ping 必须回 pong，防止端口被无关服务占用时误判） */
function probeBase(string $base): bool
{
    global $BASE;
    $BASE = $base;
    $r = req('tblgoods/ping');
    return $r['body'] !== null && ($r['body']['message'] ?? '') === 'pong';
}

/** C41-03：端口是否有进程监听（fsockopen 快速探测，连接被拒 = 空闲） */
function portListening(int $port): bool
{
    $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.5);
    if ($sock) { fclose($sock); return true; }
    return false;
}

/** C41-03：取一个当前空闲的 TCP 端口（内核分配，不落固定端口） */
function findFreePort(): int
{
    // 多试几次规避 TOCTOU（拿到端口到真正监听之间被抢占的概率极低）
    for ($i = 0; $i < 10; $i++) {
        $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($sock) {
            $name = (string)stream_socket_get_name($sock, false);
            $port = (int)substr($name, strrpos($name, ':') + 1);
            fclose($sock);
            if ($port > 0) return $port;
        }
    }
    fwrite(STDERR, "无法分配本地空闲端口\n");
    exit(1);
}

/** 优先复用已运行的后端（SMOKE_BASE / 8081，报告标注复用模式）；否则在动态空闲端口自起（C41-03） */
function ensureBackend(): string
{
    global $PROC, $SMOKE_PORT, $SMOKE_LISTENER_PIDS;
    // 允许复用外部已启动的后端（CI / 本机已手工起服务时避免再拉一个实例）。
    // 复用模式在返回值里明确标注：退出时不清理外部进程，测试者须知基址指向的是既有服务。
    $env = trim((string)getenv('SMOKE_BASE'));
    if ($env !== '' && probeBase($env)) return $env . '（SMOKE_BASE 指定，复用外部进程，退出时不清理）';

    if (probeBase('http://127.0.0.1:8081')) return '8081（复用已运行后端，退出时不清理）';

    $docroot = realpath(__DIR__ . '/../web');
    if ($docroot === false) { fwrite(STDERR, "找不到 web/ 目录\n"); exit(1); }
    // C41-03：动态空闲端口——固定 8083 会探测/复用到残留的旧服务，
    // 造成「跑的是新代码、测的是旧服务」或与残留进程互相干扰。
    // 端口分配后立即被本脚本独占监听，此端口上的 pong 必然来自本次拉起的实例。
    $port = findFreePort();
    $SMOKE_PORT = $port;
    // C41-03/§53.4：数组命令 + bypass_shell——绕过 Windows 的 cmd 包装层，
    // $PROC 直接持有真正的 php -S 监听进程（proc_open PID == 实际监听 PID），
    // 清理时 proc_terminate($PROC) 即可终止监听进程，不再依赖 taskkill
    // （taskkill 在受限执行环境会被 Access denied 拒绝，§53.3 实测）。
    $cmd = [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $docroot];
    // 子进程日志落文件：早期用 pipe 且不读取，内建服务器访问日志写满管道后会把请求卡死
    $log = sys_get_temp_dir() . '/cr-smoke-server.log';
    $PROC = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes,
        null, null, ['bypass_shell' => true]);
    if (!is_resource($PROC)) { fwrite(STDERR, "无法自动拉起后端（proc_open 失败）\n"); exit(1); }
    for ($i = 0; $i < 20; $i++) {
        usleep(300000);
        // C41-03：探测的同时校验自起进程仍存活——进程意外退出立即失败，
        // 不允许「端口碰巧有别的服务回 pong」被当成测试环境就绪
        $st = @proc_get_status($PROC);
        if (is_array($st) && empty($st['running'])) {
            fwrite(STDERR, "自起后端进程意外退出（端口 {$port}），详见日志 {$log}\n");
            exit(1);
        }
        if (probeBase('http://127.0.0.1:' . $port)) {
            // §51.4-2：启动成功立即固化本轮实际监听 PID（PowerShell 失败走 netstat 兜底），
            // 清理阶段优先终止这份已确认的 PID 集合
            $SMOKE_LISTENER_PIDS = listeningPids($port, true);
            return $port . '（本次动态端口自起的内建服务器）';
        }
    }
    fwrite(STDERR, "自动拉起的后端端口 {$port} 探测失败，请手动启动后端后重试\n");
    exit(1);
}

/** KDS 轮询：取某订单的票行（需同时带 X-Kds-Token 与 device_code，见 KdsTrait::kdsDevice） */
function kdsTickets(array $hKds, int $orderId): array
{
    $r = req('tblgoods/kds-poll', [], $hKds);
    $list = [];
    foreach ((array)($r['body']['data']['tickets'] ?? []) as $t) {
        if ((int)($t['orderId'] ?? 0) === $orderId) $list[] = $t;
    }
    return $list;
}

/* ============================================================
 * 断言器
 * ========================================================== */
$PASS = 0; $FAIL = 0; $FAILNAMES = [];

function section(string $t): void { echo "\n== {$t} ==\n"; }

function chk(string $name, bool $cond, string $extra = ''): void
{
    global $PASS, $FAIL, $FAILNAMES;
    if ($cond) {
        $PASS++;
        echo "  [PASS] {$name}\n";
    } else {
        $FAIL++;
        $FAILNAMES[] = $name;
        echo "  [FAIL] {$name}" . ($extra !== '' ? '   ← ' . $extra : '') . "\n";
    }
}

/** 在列表响应中查找指定订单 ID */
function listHasOrder(array $body, int $orderId): bool
{
    foreach ((array)($body['data']['list'] ?? []) as $row) {
        if ((int)($row['id'] ?? 0) === $orderId) return true;
    }
    return false;
}

/* ============================================================
 * 清理（自造自清）
 * ========================================================== */

/** @var array 清理登记：orderId / 桌台快照 / 商品快照 / 日志流水水位 */
$CL = ['orderId' => 0, 'tableId' => 0, 'tableSnap' => null, 'prodSnaps' => [], 'oplogMax' => 0, 'flowMax' => 0,
        'printEventMax' => 0, 'printEventReady' => false,
        'planItemMax' => 0, 'planItemReady' => false, 'done' => false];

function cleanup(): void
{
    global $CL, $KEEP;
    if ($CL['done']) return;
    $CL['done'] = true;
    if ($CL['orderId'] <= 0) { echo "\n清理：本轮无造单数据\n"; return; }
    if ($KEEP) { echo "\n清理：--keep 生效，保留测试数据（订单 Id={$CL['orderId']}，请手工处理）\n"; return; }
    try {
        $pdo = db();
        $n = 0;
        foreach (['tbl_order_payment' => 'order_id', 'tbl_order_refunds' => 'order_id',
                  'tbl_kds_tickets' => 'order_id',
                  'tbl_print_events' => 'order_id',   // M2：下单事务内写入的打印事件（Outbox）
                  'tbl_pickups' => 'order_id',        // 收银点餐取餐号
                  'tbl_order_items' => 'order_id', 'tbl_orders' => 'Id'] as $t => $col) {
            $st = $pdo->prepare("DELETE FROM {$t} WHERE {$col} = ?");
            $st->execute([$CL['orderId']]);
            $n += $st->rowCount();
        }
        // 库存还原（只还原本次动过的商品）
        foreach ($CL['prodSnaps'] as $p) {
            $st = $pdo->prepare('UPDATE tbl_products SET stock_qty = ?, soldout = ?, soldout_at = ?, soldout_auto = ? WHERE id = ?');
            $st->execute([$p['stock_qty'], $p['soldout'], $p['soldout_at'], $p['soldout_auto'], $p['id']]);
            $n++;
        }
        // 桌台整行还原
        if ($CL['tableId'] > 0 && is_array($CL['tableSnap'])) {
            $sets = []; $args = [];
            foreach ($CL['tableSnap'] as $k => $v) {
                if ($k === 'Id') continue;
                $sets[] = "`{$k}` = ?";
                $args[] = $v;
            }
            $args[] = $CL['tableId'];
            $pdo->prepare('UPDATE tbl_tables SET ' . implode(', ', $sets) . ' WHERE Id = ?')->execute($args);
            $n++;
        }
        // 测试窗口内新增的库存流水 / 操作日志（水位之后 = 全部是本脚本产出）
        $st = $pdo->prepare('DELETE FROM tbl_stock_flows WHERE id > ?');
        $st->execute([$CL['flowMax']]);  $n += $st->rowCount();
        $st = $pdo->prepare('DELETE FROM tbl_op_logs WHERE id > ?');
        $st->execute([$CL['oplogMax']]); $n += $st->rowCount();
        // M2：本轮所有测试订单产生的打印事件（Outbox）——各分组自造自清，这里兜底清掉
        // 水位之后的行（全部是本脚本产出），避免留下指向已删订单的孤儿事件
        if ($CL['planItemReady']) {
            try {
                $st = $pdo->prepare('DELETE FROM tbl_print_plan_items WHERE id > ?');
                $st->execute([$CL['planItemMax']]); $n += $st->rowCount();
            } catch (Throwable $e) { /* 规划台账迁移未应用时忽略 */ }
        }
        if ($CL['printEventReady']) {
            try {
                $st = $pdo->prepare('DELETE FROM tbl_print_events WHERE id > ?');
                $st->execute([$CL['printEventMax']]); $n += $st->rowCount();
            } catch (Throwable $e) { /* 打印域迁移未应用时忽略 */ }
        }
        echo "\n清理：已删除/还原 {$n} 行（订单 {$CL['orderId']} 连带收款/退款/明细 + 库存/桌台还原 + 流水/日志）\n";
    } catch (Throwable $e) {
        echo "\n清理失败！请手工处理：订单 Id={$CL['orderId']}（" . $e->getMessage() . "）\n";
    }
}

/* ============================================================
 * 开始
 * ========================================================== */

$t0 = microtime(true);
echo "===== 后端接口冒烟测试 =====\n";
$where = ensureBackend();
echo "后端：http://127.0.0.1:" . (parse_url($BASE, PHP_URL_PORT)) . "  [{$where}]\n";
// C41-03/§49.4-5：报告启动 PID 与实际监听 PID（Windows 上两者可能不同，以实际监听为准清理）
if ($SMOKE_PORT > 0) {
    $st = @proc_get_status($PROC);
    $procPid = is_array($st) && !empty($st['pid']) ? (int)$st['pid'] : 0;
    // §51.4-5：报告启动 PID 与实际监听 PID（ensureBackend 已用 PS/netstat 双通道固化）
    echo '后端进程：proc_open PID=' . $procPid
       . '  实际监听 PID=' . ($SMOKE_LISTENER_PIDS ? implode('/', $SMOKE_LISTENER_PIDS) : '（查询失败！两通道均未取得，清理将退化为按进程树+端口轮询）')
       . "\n";
}
echo 'PHP：' . PHP_VERSION . '   时间：' . date('Y-m-d H:i:s') . "\n";
register_shutdown_function('cleanup');

// 回归验证钩子（§49.4-4 异常退出路径）：SMOKE_EXIT_AFTER_START=exit → 启动后立即 die(1)；
// =throw → 启动后抛未捕获异常。用于验证异常退出也不留残留监听，正常跑完整轮时不要设置。
$exitHook = trim((string)getenv('SMOKE_EXIT_AFTER_START'));
if ($exitHook === 'exit') {
    fwrite(STDERR, "[SMOKE_EXIT_AFTER_START] 启动后立即 exit(1)（异常退出路径回归）\n");
    exit(1);
}
if ($exitHook === 'throw') {
    throw new RuntimeException('[SMOKE_EXIT_AFTER_START] 启动后立即抛出未捕获异常（异常退出路径回归）');
}

try {

    // M2：打印事件表水位（清理用；打印域迁移未应用时 printEventReady=false = 跳过清理）
    try {
        $CL['printEventMax'] = (int)db()->query('SELECT COALESCE(MAX(id),0) FROM tbl_print_events')->fetchColumn();
        $CL['printEventReady'] = true;
    } catch (Throwable $e) {
        $CL['printEventReady'] = false;
    }
    try {
        $CL['planItemMax'] = (int)db()->query('SELECT COALESCE(MAX(id),0) FROM tbl_print_plan_items')->fetchColumn();
        $CL['planItemReady'] = true;
    } catch (Throwable $e) {
        $CL['planItemReady'] = false;
    }

    /* ---------- G0 环境 ---------- */
    section('G0 环境');
    $r = req('tblgoods/ping');
    chk('后端可达（ping→pong）', $r['body']['success'] === true && ($r['body']['message'] ?? '') === 'pong',
        json_encode($r['body'], JSON_UNESCAPED_UNICODE));

    /* ---------- G1 L0 公开白名单 ---------- */
    section('G1 L0 公开白名单（匿名 + 前端合同）');
    $r = req('tblgoods/pos-menu');
    $menu = is_array($r['body']['data'] ?? null) ? $r['body']['data'] : [];
    $first = $menu[0] ?? [];
    chk('pos-menu 匿名可用且返回数组', $r['body']['success'] === true && count($menu) > 0,
        'success=' . var_export($r['body']['success'] ?? null, true) . ' count=' . count($menu));
    chk('pos-menu 菜品行含 price/soldout/id 契约字段',
        isset($first['price'], $first['soldout'], $first['id'], $first['name']),
        json_encode($first, JSON_UNESCAPED_UNICODE));
    $r = req('tblgoods/table-list');
    $tlist = $r['body']['data']['list'] ?? null;
    chk('table-list 匿名可用且 data.list[].state 枚举齐全',
        $r['body']['success'] === true && is_array($tlist)
        && isset($tlist[0]['state'], $tlist[0]['tableNo'], $tlist[0]['orderId']),
        json_encode($r['body'], JSON_UNESCAPED_UNICODE));
    $r = req('tblgoods/shop-info');
    chk('shop-info 匿名放行', $r['status'] === 200 && ($r['body']['code'] ?? 0) !== 401,
        json_encode($r['body'], JSON_UNESCAPED_UNICODE));
    $r = req('tblgoods/pos-pay-methods');
    chk('pos-pay-methods 返回支付方式列表',
        $r['body']['success'] === true && is_array($r['body']['data']['list'] ?? null),
        json_encode($r['body'], JSON_UNESCAPED_UNICODE));
    $r = req('tblgoods/pos-menu', [], ['X-Machine-Code' => MC_FAKE]);
    chk('白名单不受伪造机器码影响', $r['status'] === 200 && $r['body']['success'] === true,
        json_encode($r['body'], JSON_UNESCAPED_UNICODE));

    /* ---------- G2 三级防火墙 ---------- */
    section('G2 防火墙（匿名/伪造凭据必须 401）');
    $denyCases = [
        ['payment/refund',                ['orderId' => 1],                                        'L2 payment/refund'],
        ['member/recharge',               ['memberId' => 1, 'amount' => 9999],                     'L2 member/recharge'],
        ['tblgoods/staff-reset-pwd',      ['employeeNo' => EMP],                                   'L2 staff-reset-pwd'],
        ['tblgoods/printer-save',         ['name' => 'x'],                                         'L2 printer-save'],
        ['product/save',                  ['name' => '黑客商品', 'price' => 0.01],                  'L2 product/save（商品写）'],
        ['category/delete',               ['id' => 1],                                             'L2 category/delete'],
        ['tblgoods/pos-order-refund',     ['orderId' => 1, 'reason' => 'x'],                       'L2 pos-order-refund（资金冲退）'],
        ['tblgoods/settings-save',        ['key' => 'stock_hard_block', 'value' => '0'],           'L2 settings-save（店铺配置）'],
        ['tblgoods/pos-order-pay',        ['orderId' => 1, 'method' => '现金', 'amount' => 1],     'L1.5 匿名收款（无凭据）'],
        ['tblgoods/pos-order-pay',        ['orderId' => 1, 'orderKey' => str_repeat('0', 32), 'method' => '现金', 'amount' => 1], 'L1.5 伪造 orderKey'],
        ['tblgoods/pos-order-detail',     ['id' => 1],                                             'L1 匿名订单详情'],
        ['tblgoods/print-event',          ['eventType' => 'rush'],                               'L1 匿名打印事件'],
    ];
    foreach ($denyCases as [$route, $body, $name]) {
        $r = req($route, $body);
        chk($name . ' → 401', ($r['body']['code'] ?? 0) === 401, json_encode($r['body'], JSON_UNESCAPED_UNICODE));
    }
    $r = req('tblgoods/pos-order-pay', ['orderId' => 1, 'orderKey' => str_repeat('f', 32), 'method' => '现金', 'amount' => 1], ['X-Machine-Code' => MC_FAKE]);
    chk('L1.5 伪造机器码+假 orderKey → 401', ($r['body']['code'] ?? 0) === 401, json_encode($r['body'], JSON_UNESCAPED_UNICODE));
    $r = req('tblgoods/ping', [], [], 'OPTIONS');
    chk('跨域预检 OPTIONS → 200', $r['status'] === 200 && ($r['body']['code'] ?? 0) === 200,
        json_encode($r['body'], JSON_UNESCAPED_UNICODE));

    /* ---------- G3 登录令牌 ---------- */
    section('G3 登录令牌');
    // 注意：不用真实账号打错密码——login 有连续失败锁定（fail_count/locked_until，15 分钟），
    // 多次重跑冒烟会把真实账号锁死。用「不存在的工号」验证拒绝路径，零副作用。
    $r = req('tblgoods/login', ['employeeNo' => 'NO-SUCH-SMOKE', 'password' => 'whatever']);
    chk('不存在工号拒绝', $r['body']['success'] !== true, json_encode($r['body'], JSON_UNESCAPED_UNICODE));
    $r = req('tblgoods/login', ['employeeNo' => EMP, 'password' => PWD]);
    $token = (string)($r['body']['token'] ?? '');
    chk('正确登录成功且 token 在顶层', $r['body']['success'] === true && $token !== '',
        json_encode(array_diff_key($r['body'] ?? [], ['data' => 1]), JSON_UNESCAPED_UNICODE));
    $r = req('tblgoods/staff-toggle', ['employeeNo' => 'NO-SUCH-999', 'targetStatus' => '停用', 'operatorNo' => EMP],
        ['Authorization' => 'Bearer ' . $token]);
    chk('token 放行 L2（业务报错=已过防火墙）', ($r['body']['code'] ?? 0) !== 401,
        json_encode($r['body'], JSON_UNESCAPED_UNICODE));

    /* ---------- G4 金额主链路 ---------- */
    section('G4 金额主链路（自造自清，remark=' . SMOKE . '）');
    $moneySkipped = false;

    // 挑桌：空闲优先；没有则尝试把「待清台」清成空闲
    $r = req('tblgoods/table-list');
    $tables = is_array($r['body']['data']['list'] ?? null) ? $r['body']['data']['list'] : [];
    $table = null;
    foreach ($tables as $t) { if (($t['state'] ?? '') === 'idle') { $table = $t; break; } }
    if (!$table) {
        foreach ($tables as $t) {
            if (($t['state'] ?? '') === 'cleaning') {
                $c = req('tblgoods/table-clean', ['tableId' => $t['id'], 'operatorNo' => EMP, 'device' => SMOKE], ['X-Machine-Code' => MC]);
                if ($c['body']['success'] === true) { $table = $t; $table['state'] = 'idle'; break; }
            }
        }
    }

    // 挑菜：未估清 + 有价；优先未绑档口的分类（stall_category_map 按分类名绑定，命中则下单会真实出厨打单）
    $boundNames = db()->query('SELECT DISTINCT category_name FROM stall_category_map')->fetchAll(PDO::FETCH_COLUMN);
    $boundNames = array_values(array_filter(array_map('strval', $boundNames)));
    $pick = null; $fallback = null;
    foreach ($menu as $g) {
        if (!empty($g['soldout']) || (float)($g['price'] ?? 0) <= 0) continue;
        if (!empty($g['useStock']) && (float)($g['stockQty'] ?? 0) < 1) continue;
        if ($fallback === null) $fallback = $g;
        if (!in_array((string)($g['category'] ?? ''), $boundNames, true)) { $pick = $g; break; }
    }
    $pick = $pick ?: $fallback;

    if (!$table) {
        $moneySkipped = true;
        echo "  [SKIP] 金额主链路：没有可用空闲桌台（请先结账/清台）\n";
    } elseif (!$pick) {
        $moneySkipped = true;
        echo "  [SKIP] 金额主链路：pos-menu 无可下单菜品\n";
    } else {
        $tid = (int)$table['id'];
        $pid = (int)$pick['id'];

        // 快照（清理要用）
        $st = db()->prepare('SELECT * FROM tbl_tables WHERE Id = ?');
        $st->execute([$tid]);
        $CL['tableId'] = $tid;
        $CL['tableSnap'] = $st->fetch() ?: null;
        $st = db()->prepare('SELECT id, stock_qty, soldout, soldout_at, soldout_auto FROM tbl_products WHERE id = ?');
        $st->execute([$pid]);
        $CL['prodSnaps'] = $st->fetchAll();
        $CL['oplogMax'] = (int)db()->query('SELECT COALESCE(MAX(id),0) FROM tbl_op_logs')->fetchColumn();
        $CL['flowMax']  = (int)db()->query('SELECT COALESCE(MAX(id),0) FROM tbl_stock_flows')->fetchColumn();

        $hMC = ['X-Machine-Code' => MC];

        // 1) 开台（公开路由，匿名即可；带 MC 保证店铺隔离正确）
        $r = req('tblgoods/table-open', ['tableId' => $tid, 'people' => 1, 'operatorNo' => EMP, 'device' => SMOKE], $hMC);
        $orderId = (int)($r['body']['data']['orderId'] ?? 0);
        $orderKey = (string)($r['body']['data']['orderKey'] ?? '');
        chk('开台成功返回 orderId', $r['body']['success'] === true && $orderId > 0,
            json_encode($r['body'], JSON_UNESCAPED_UNICODE));
        chk('开台响应携带 orderKey', $orderKey !== '', substr(json_encode($r['body'], JSON_UNESCAPED_UNICODE), 0, 160));
        $CL['orderId'] = $orderId;

        // 2) 下单 1 份
        $r = req('tblgoods/table-order-submit',
            ['orderId' => $orderId, 'items' => [['productId' => $pid, 'qty' => 1]], 'operatorNo' => EMP, 'device' => SMOKE, 'remark' => SMOKE],
            $hMC);
        $amount = round((float)($r['body']['data']['orderedAmount'] ?? 0), 2);
        chk('下单成功（服务端权威计价）', $r['body']['success'] === true && $amount > 0,
            json_encode($r['body'], JSON_UNESCAPED_UNICODE));

        // 2b) KDS 出票链路：下单即出票；老桌（开台时间超出 range_hours）加菜也必须出票
        //     历史 bug：票的时间窗锚在开台时间，桌台开得久 → 整单被排除 → 加菜永远进不了后厨屏
        section('G4b KDS 出票链路（含老桌加菜的时间窗兜底）');
        $kdev = db()->query(
            "SELECT device_code, login_token FROM tbl_kds_devices
              WHERE status = 1 AND login_token <> ''
                AND shop_code = (SELECT shop_code FROM tbl_device_binds
                                  WHERE REPLACE(machine_code, '-', '') = REPLACE(" . db()->quote(MC) . ", '-', '') LIMIT 1)
              ORDER BY (stalls = '') DESC, id DESC LIMIT 1")->fetch();
        if (!$kdev) {
            echo "  [SKIP] KDS 出票链路：本店没有已登录的 KDS 设备\n";
        } else {
            $hKds = ['X-Kds-Token' => (string)$kdev['login_token'], 'X-Machine-Code' => (string)$kdev['device_code']];
            $tk1 = kdsTickets($hKds, $orderId);
            chk('KDS：下单即出票', count($tk1) === 1 && (string)($tk1[0]['name'] ?? '') !== '',
                json_encode($tk1, JSON_UNESCAPED_UNICODE));

            // 模拟「桌台已开 3 小时」：订单与其已有票一起回拨到时间窗外
            $back = date('Y-m-d H:i:s', time() - 3 * 3600);
            db()->prepare('UPDATE tbl_orders SET Time = ? WHERE Id = ?')->execute([$back, $orderId]);
            db()->prepare('UPDATE tbl_kds_tickets SET order_time = ? WHERE order_id = ?')->execute([$back, $orderId]);
            chk('KDS：老桌原有票已滑出时间窗（前置条件）', count(kdsTickets($hKds, $orderId)) === 0, '');

            // 老桌加菜 1 份 → 必须重新出票且落在窗口内
            $r = req('tblgoods/table-order-submit',
                ['orderId' => $orderId, 'items' => [['productId' => $pid, 'qty' => 1]], 'operatorNo' => EMP, 'device' => SMOKE],
                $hMC);
            $amount = round((float)($r['body']['data']['orderedAmount'] ?? 0), 2);   // 加菜后金额变化，后续收款按新金额
            chk('KDS：老桌加菜成功', $r['body']['success'] === true && $amount > 0,
                json_encode($r['body'], JSON_UNESCAPED_UNICODE));
            $tk2 = kdsTickets($hKds, $orderId);
            chk('KDS：老桌加菜仍能出票（时间窗兜底）',
                count($tk2) === 1 && (int)($tk2[0]['waitMin'] ?? 99) <= 1,
                json_encode($tk2, JSON_UNESCAPED_UNICODE));
            // 二次轮询必须仍然看得到票：老订单在「票已建完」后不再满足「有未建票明细」，
            // 若因此掉出订单列表、进而空列表提前返回，刚显示的票会被抹掉（实测过该回归）。
            $tk2b = kdsTickets($hKds, $orderId);
            chk('KDS：老桌票在后续轮询中不消失', count($tk2b) === 1,
                json_encode($tk2b, JSON_UNESCAPED_UNICODE));
            $st = db()->prepare('SELECT (SELECT COUNT(*) FROM tbl_order_items WHERE order_id = ?) AS items,
                                        (SELECT COUNT(*) FROM tbl_kds_tickets WHERE order_id = ?) AS tickets');
            $st->execute([$orderId, $orderId]);
            $cnt = $st->fetch();
            chk('KDS：明细与票行一一对应', (int)$cnt['items'] === 2 && (int)$cnt['tickets'] === 2,
                json_encode($cnt, JSON_UNESCAPED_UNICODE));
        }

        // 3) 顾客 H5 凭 orderKey 匿名收款（不带 token、不带机器码 —— L1.5 关键路径）
        $r = req('tblgoods/pos-order-pay',
            ['orderId' => $orderId, 'orderKey' => $orderKey, 'method' => '现金', 'amount' => $amount, 'remark' => SMOKE]);
        $pdata = is_array($r['body']['data'] ?? null) ? $r['body']['data'] : [];
        chk('orderKey 匿名收款放行且成功', ($r['body']['code'] ?? 0) !== 401 && $r['body']['success'] === true,
            json_encode($r['body'], JSON_UNESCAPED_UNICODE));
        chk('收齐自动结账（settled=true，remain=0）',
            ($pdata['settled'] ?? false) === true && abs((float)($pdata['remain'] ?? -1)) < 0.001
            && (string)($pdata['orderNo'] ?? '') !== '',
            json_encode($pdata, JSON_UNESCAPED_UNICODE));

        // 4) 桌台应转为待清台
        $r = req('tblgoods/table-list', [], $hMC);
        $stNow = '';
        foreach ((array)($r['body']['data']['list'] ?? []) as $t) {
            if ((int)$t['id'] === $tid) { $stNow = (string)$t['state']; break; }
        }
        chk('结账后桌台置为待清台', $stNow === 'cleaning', 'state=' . $stNow);

        // 5) 收款进度接口（公开路由）
        $r = req('tblgoods/pos-order-pay-info', ['orderId' => $orderId]);
        chk('pos-order-pay-info 可查进度', $r['body']['success'] === true && is_array($r['body']['data'] ?? null),
            json_encode($r['body'], JSON_UNESCAPED_UNICODE));

        // 6) 订单详情（L1 凭机器码）：明细 + 收款记录
        $r = req('tblgoods/pos-order-detail', ['id' => $orderId], $hMC);
        $dd = is_array($r['body']['data'] ?? null) ? $r['body']['data'] : [];
        chk('pos-order-detail 返回明细与收款（bossOk 形状）',
            ($r['body']['code'] ?? 0) === 200 && count($dd['dishes'] ?? []) >= 1 && count($dd['payments'] ?? []) >= 1,
            json_encode($r['body'], JSON_UNESCAPED_UNICODE));
        chk('收款金额与下单金额一致', abs((float)($dd['payments'][0]['amount'] ?? -1) - $amount) < 0.001,
            'detail=' . json_encode($dd['payments'][0] ?? null) . ' expect=' . $amount);

        // 7) 退款（L2 token + 店长 operatorNo → 直接执行）
        $boss = db()->query("SELECT employee_no FROM tbl_cashiers WHERE status = '正常' AND role IN ('店长','管理员') ORDER BY id LIMIT 1")->fetch();
        $r = req('tblgoods/pos-order-refund',
            ['orderId' => $orderId, 'reason' => SMOKE, 'fundMode' => 'origin',
             'operatorNo' => (string)($boss['employee_no'] ?? EMP), 'remark' => SMOKE],
            ['Authorization' => 'Bearer ' . $token]);
        $rdata = is_array($r['body']['data'] ?? null) ? $r['body']['data'] : [];
        if ($boss) {
            chk('店长退款直接执行（executed=true）',
                ($r['body']['code'] ?? 0) === 200 && ($rdata['executed'] ?? false) === true
                && abs((float)($rdata['amount'] ?? 0) - $amount) < 0.001,
                json_encode($r['body'], JSON_UNESCAPED_UNICODE));
            $r2 = req('tblgoods/pos-order-detail', ['id' => $orderId], $hMC);
            chk('退款后详情含 refund 块', is_array($r2['body']['data']['refund'] ?? null),
                json_encode($r2['body'], JSON_UNESCAPED_UNICODE));
        } else {
            chk('无店长账号 → 转待审批（executed=false）',
                ($r['body']['code'] ?? 0) === 200 && ($rdata['executed'] ?? true) === false,
                json_encode($r['body'], JSON_UNESCAPED_UNICODE));
        }

        // 8) 重复退款护栏
        $r = req('tblgoods/pos-order-refund',
            ['orderId' => $orderId, 'reason' => SMOKE . '二', 'operatorNo' => EMP],
            ['Authorization' => 'Bearer ' . $token]);
        chk('重复退款被拒绝（幂等护栏）', ($r['body']['code'] ?? 0) !== 200,
            json_encode($r['body'], JSON_UNESCAPED_UNICODE));
    }

    /* ---------- G5 业务合同 ---------- */
    section('G5 业务合同（L1 机器码放行）');
    $r = req('tblgoods/member-recharge-plans', [], ['X-Machine-Code' => MC]);
    chk('储值档位 plans 数组形状', $r['body']['success'] === true && is_array($r['body']['data']['plans'] ?? null),
        json_encode($r['body'], JSON_UNESCAPED_UNICODE));
    $r = req('tblgoods/pos-member-lookup', ['keyword' => '13800005511'], ['X-Machine-Code' => MC]);
    chk('会员查询放行（业务结果不锁定）',
        $r['status'] === 200 && ($r['body']['code'] ?? 0) !== 401 && isset($r['body']['success']),
        json_encode($r['body'], JSON_UNESCAPED_UNICODE));

    /* ---------- G6 订单列表口径一致性 ---------- */
    section('G6 订单列表口径一致性');

    // a) 收银端列表的 all 计数必须等于库内本店订单总数（店铺隔离 / 过滤条件回归）。
    //    口径与 actionPosOrderList 一致：「全部」排除已作废（zombieSweep 产物，0 菜品无资金意义）
    $r = req('tblgoods/pos-order-list', ['page' => 1, 'pageSize' => 5], ['X-Machine-Code' => MC]);
    $dbAll = (int)db()->query("SELECT COUNT(*) FROM tbl_orders WHERE shop_code = " . db()->quote(shopCode()) . " AND Status <> '已作废'")->fetchColumn();
    chk('收银端订单列表 all 计数 = 库内本店订单数',
        (int)($r['body']['data']['counts']['all'] ?? -1) === $dbAll,
        'api=' . json_encode($r['body']['data']['counts'] ?? null, JSON_UNESCAPED_UNICODE) . ' db=' . $dbAll);

    // b) 老板端来源分组的 SQL 不变量：Cashier 可能为 NULL，必须 COALESCE 归一后比较，
    //    否则这些单既不在堂食也不在自助里（counts 加不齐、tab 里丢单）。表达式须与
    //    TblgoodsBossTrait::actionBossOrderList 的 $tabWhere 保持一致。
    $g = db()->query("SELECT COUNT(*) a,
                             SUM(COALESCE(Cashier, '') <> '') d,
                             SUM(COALESCE(Cashier, '') = '') s
                        FROM tbl_orders WHERE shop_code = " . db()->quote(shopCode()))->fetch();
    chk('老板端来源分组可加齐（NULL 收银员不漏单）',
        (int)$g['a'] === (int)$g['d'] + (int)$g['s'] + 0, json_encode($g, JSON_UNESCAPED_UNICODE));

    // c) 桌台幽灵占用自愈：桌台 OrderId 指向已不存在的订单时，table-list 必须就地把桌台复位为空闲，
    //    否则前端会显示「用餐中 + 幽灵金额」、点进去查不到单。
    $ghostNo = 'SMOKE-GH';
    db()->prepare("DELETE FROM tbl_tables WHERE shop_code = ? AND TableNo = ?")->execute([shopCode(), $ghostNo]);
    db()->prepare("INSERT INTO tbl_tables (shop_code, TableNo, Area, People, TableType, Bookable, Enabled, Status, Amount, OrderId, OrderedCount)
                   VALUES (?, ?, '测试', 2, '方桌', 0, 1, '用餐中', 88.88, 999999999, 3)")
        ->execute([shopCode(), $ghostNo]);
    $r = req('tblgoods/table-list');
    $ghost = null;
    foreach ((array)($r['body']['data']['list'] ?? []) as $t) {
        if ((string)$t['tableNo'] === $ghostNo) { $ghost = $t; break; }
    }
    $grow = db()->prepare("SELECT Status, Amount, OrderId FROM tbl_tables WHERE shop_code = ? AND TableNo = ?");
    $grow->execute([shopCode(), $ghostNo]);
    $gdb = $grow->fetch();
    chk('桌台幽灵占用被自愈为空闲（接口 + 库内同时复位）',
        $ghost !== null && ($ghost['state'] ?? '') === 'idle'
        && (string)($gdb['Status'] ?? '') === '空闲' && (int)($gdb['OrderId'] ?? -1) === 0,
        'api=' . json_encode($ghost, JSON_UNESCAPED_UNICODE) . ' db=' . json_encode($gdb, JSON_UNESCAPED_UNICODE));
    db()->prepare("DELETE FROM tbl_tables WHERE shop_code = ? AND TableNo = ?")->execute([shopCode(), $ghostNo]);

    /* ---------- G7 2026-10-22 二次修复回归 ---------- */
    section('G7 历史明细 / 日期口径 / 老板筛选 / 图片字段');
    $fixOrderId = 0;
    $fixStaffId = 0;
    $summaryOrderIds = [];
    $summaryRefundId = 0;
    try {
        $fixShop = shopCode();
        $fixToday = date('Y-m-d');
        $fixYesterday = date('Y-m-d', strtotime('-1 day'));
        $fixOrderNo = 'SMOKE-FIX-' . date('YmdHis') . mt_rand(100, 999);
        $fixProduct = db()->query("SELECT id, name, image FROM tbl_products WHERE shop_code = " . db()->quote($fixShop) . " ORDER BY id LIMIT 1")->fetch();
        $fixPid = (int)($fixProduct['id'] ?? 0);

        db()->prepare("INSERT INTO tbl_orders
            (shop_code, OrderNo, TableNo, People, Status, Time, Waiter, Amount, Subtotal, Discount,
             ItemCount, QtyCount, Dishes, Remark, Cashier)
            VALUES (?, ?, 'SMOKE', 2, '已结账', ?, '测试', 30, 30, 0, 1, 3, ?, ?, '测试')")
            ->execute([
                $fixShop, $fixOrderNo, $fixYesterday . ' 12:00:00',
                json_encode([['name' => '测试同菜', 'price' => 10, 'qty' => 1]], JSON_UNESCAPED_UNICODE),
                'SMOKE-BUGFIX',
            ]);
        $fixOrderId = (int)db()->lastInsertId();
        $itemStmt = db()->prepare("INSERT INTO tbl_order_items
            (shop_code, order_id, product_id, product_name, price, qty, spec, combo_id, served_qty, return_qty)
            VALUES (?, ?, ?, '测试同菜', 10, ?, '', 0, 0, 0)");
        $itemStmt->execute([$fixShop, $fixOrderId, $fixPid, 1]);
        $itemStmt->execute([$fixShop, $fixOrderId, $fixPid, 2]);
        db()->prepare("INSERT INTO tbl_order_payment
            (shop_code, order_id, order_no, method, amount, status, paid_at, pay_seq, operator_name)
            VALUES (?, ?, ?, '现金', 30, 'success', ?, 1, '测试')")
            ->execute([$fixShop, $fixOrderId, $fixOrderNo, $fixToday . ' 09:00:00']);

        $r = req('tblgoods/pos-order-list',
            ['page' => 1, 'pageSize' => 50, 'status' => '', 'dateFrom' => $fixYesterday, 'dateTo' => $fixYesterday],
            ['X-Machine-Code' => MC]);
        chk('收银订单按「下单日期」包含昨日单', listHasOrder($r['body'] ?? [], $fixOrderId),
            json_encode($r['body'] ?? [], JSON_UNESCAPED_UNICODE));
        $r = req('tblgoods/pos-order-list',
            ['page' => 1, 'pageSize' => 50, 'status' => '', 'dateFrom' => $fixToday, 'dateTo' => $fixToday],
            ['X-Machine-Code' => MC]);
        chk('收银订单按「下单日期」排除今日结账的昨日单', !listHasOrder($r['body'] ?? [], $fixOrderId),
            json_encode($r['body'] ?? [], JSON_UNESCAPED_UNICODE));
        $r = req('tblgoods/pos-order-list',
            ['page' => 1, 'pageSize' => 50, 'status' => '', 'dateFrom' => $fixToday, 'dateTo' => $fixToday, 'dateMode' => 'payment'],
            ['X-Machine-Code' => MC]);
        chk('显式「收款日期」筛选仍可按今日命中', listHasOrder($r['body'] ?? [], $fixOrderId),
            json_encode($r['body'] ?? [], JSON_UNESCAPED_UNICODE));

        $r = req('tblgoods/pos-order-detail', ['id' => $fixOrderId], ['X-Machine-Code' => MC]);
        $fixDishes = (array)($r['body']['data']['dishes'] ?? []);
        chk('历史订单详情从真实明细重建同名菜数量',
            count($fixDishes) === 1 && (int)($fixDishes[0]['qty'] ?? 0) === 3,
            json_encode($fixDishes, JSON_UNESCAPED_UNICODE));

        $fixToken = 'smoke-fix-' . bin2hex(random_bytes(8));
        db()->prepare("INSERT INTO tbl_cashiers
            (employee_no, name, phone, password_hash, role, shop_code, status, token, token_expires_at)
            VALUES (?, '冒烟测试老板', NULL, ?, '老板', ?, '正常', ?, ?)")
            ->execute(['SMOKE-FIX-BOSS-' . mt_rand(1000, 9999), password_hash('123456', PASSWORD_DEFAULT), $fixShop, $fixToken, date('Y-m-d H:i:s', time() + 3600)]);
        $fixStaffId = (int)db()->lastInsertId();
        $hBoss = ['Authorization' => 'Bearer ' . $fixToken];

        $r = req('tblgoods/boss-order-list',
            ['page' => 1, 'pageSize' => 50, 'tab' => 'all', 'dateFrom' => $fixYesterday, 'dateTo' => $fixYesterday],
            $hBoss);
        $bossRow = null;
        foreach ((array)($r['body']['data']['list'] ?? []) as $row) {
            if ((int)($row['id'] ?? 0) === $fixOrderId) { $bossRow = $row; break; }
        }
        chk('老板订单日期筛选命中昨日下单单', $bossRow !== null,
            json_encode($r['body'] ?? [], JSON_UNESCAPED_UNICODE));
        chk('老板订单摘要使用真实明细数量', $bossRow !== null && (float)($bossRow['qty'] ?? 0) === 3.0,
            json_encode($bossRow, JSON_UNESCAPED_UNICODE));

        $r = req('tblgoods/boss-order-detail', ['id' => $fixOrderId], $hBoss);
        $bossDishes = (array)($r['body']['data']['dishes'] ?? []);
        chk('老板订单详情使用真实明细数量',
            count($bossDishes) === 1 && (int)($bossDishes[0]['qty'] ?? 0) === 3,
            json_encode($bossDishes, JSON_UNESCAPED_UNICODE));

        $r = req('tblgoods/pos-menu', [], ['X-Machine-Code' => MC]);
        $imgRow = null;
        foreach ((array)($r['body']['data'] ?? []) as $row) {
            if ((string)($row['image'] ?? '') !== '') { $imgRow = $row; break; }
        }
        chk('点餐菜单保留菜品图片相对路径', $imgRow !== null && strpos((string)$imgRow['image'], 'uploads/') === 0,
            json_encode($imgRow, JSON_UNESCAPED_UNICODE));

        /* 订单顶部汇总必须与左侧列表使用完全相同的日期、状态、搜索和金额口径。 */
        section('G8 订单列表与顶部汇总同口径');
        $summaryDay = '2026-09-30';
        $summaryPrev = '2026-09-29';
        $summaryPrefix = 'SMOKE-SUM-' . date('YmdHis') . '-';
        $summaryInsert = db()->prepare("INSERT INTO tbl_orders
            (shop_code, OrderNo, TableNo, People, Status, Time, Waiter, Amount, Subtotal, Discount,
             ItemCount, QtyCount, Dishes, Remark, Cashier, PayMethod,
             ServiceFee, PromoAmount, MemberDiscount, CouponDiscount)
            VALUES (?, ?, '汇总测试', 2, ?, ?, '测试', ?, ?, 0, 1, 1, '[]', 'SMOKE-SUMMARY', ?, ?, ?, ?, ?, ?)");
        $summaryInsert->execute([
            $fixShop, $summaryPrefix . 'A', '已结账', $summaryDay . ' 12:00:00',
            100, 100, '汇总测试甲', '现金', 10, 5, 1, 2,
        ]);
        $summaryA = (int)db()->lastInsertId();
        $summaryOrderIds[] = $summaryA;
        $summaryInsert->execute([
            $fixShop, $summaryPrefix . 'B', '待结账', $summaryDay . ' 13:00:00',
            50, 50, '汇总测试乙', '', 5, 0, 0, 0,
        ]);
        $summaryB = (int)db()->lastInsertId();
        $summaryOrderIds[] = $summaryB;
        $summaryInsert->execute([
            $fixShop, $summaryPrefix . 'C', '已退单', $summaryPrev . ' 18:00:00',
            25, 25, '汇总测试甲', '扫码', 0, 0, 0, 0,
        ]);
        $summaryC = (int)db()->lastInsertId();
        $summaryOrderIds[] = $summaryC;

        $summaryPayment = db()->prepare("INSERT INTO tbl_order_payment
            (shop_code, order_id, order_no, method, amount, balance_used, status, paid_at, pay_seq, operator_name)
            VALUES (?, ?, ?, ?, ?, ?, 'success', ?, ?, '测试')");
        // A 单有两笔成功收款，汇总必须按订单计 1 单且金额累计为 102。
        $summaryPayment->execute([$fixShop, $summaryA, $summaryPrefix . 'A', '现金', 40, 0, $summaryDay . ' 12:10:00', 1]);
        $summaryPayment->execute([$fixShop, $summaryA, $summaryPrefix . 'A', '现金', 0, 62, $summaryDay . ' 12:11:00', 2]);
        // C 单昨日下单、汇总日收款，默认下单一览不得把它计入汇总日。
        $summaryPayment->execute([$fixShop, $summaryC, $summaryPrefix . 'C', '扫码', 25, 0, $summaryDay . ' 08:00:00', 1]);

        db()->prepare("INSERT INTO tbl_order_refunds
            (shop_code, order_id, order_no, amount, reason, status, requested_no, requested_name, requested_at)
            VALUES (?, ?, ?, 102, '其它', '待审批', 'SMOKE-SUM', '测试', ?)")
            ->execute([$fixShop, $summaryA, $summaryPrefix . 'A', $summaryDay . ' 12:20:00']);
        $summaryRefundId = (int)db()->lastInsertId();

        $r = req('tblgoods/pos-order-list', [
            'page' => 1, 'pageSize' => 50, 'status' => '',
            'dateFrom' => $summaryDay, 'dateTo' => $summaryDay,
            'keyword' => $summaryPrefix,
        ], ['X-Machine-Code' => MC]);
        $s = (array)($r['body']['data']['summary'] ?? []);
        chk('顶部汇总只计筛选范围内的订单数', (int)($s['count'] ?? -1) === 2,
            json_encode($r['body'] ?? [], JSON_UNESCAPED_UNICODE));
        chk('顶部汇总累计实收并按 AA 多笔收款只计一单', abs((float)($s['amount'] ?? -1) - 157.0) < 0.005,
            json_encode($s, JSON_UNESCAPED_UNICODE));
        $summaryListAmount = 0.0;
        foreach ((array)($r['body']['data']['list'] ?? []) as $row) {
            $summaryListAmount += (float)($row['settledAmount'] ?? $row['amount'] ?? 0);
        }
        chk('顶部汇总金额等于同筛选左侧列表行金额之和', abs($summaryListAmount - 157.0) < 0.005,
            'list=' . $summaryListAmount);

        $r = req('tblgoods/pos-order-list', [
            'page' => 1, 'pageSize' => 1, 'status' => '',
            'dateFrom' => $summaryDay, 'dateTo' => $summaryDay,
            'keyword' => $summaryPrefix,
        ], ['X-Machine-Code' => MC]);
        $s = (array)($r['body']['data']['summary'] ?? []);
        chk('分页时顶部汇总仍覆盖全部筛选结果',
            count((array)($r['body']['data']['list'] ?? [])) === 1
            && (int)($s['count'] ?? -1) === 2
            && abs((float)($s['amount'] ?? -1) - 157.0) < 0.005,
            json_encode($r['body'] ?? [], JSON_UNESCAPED_UNICODE));

        $r = req('tblgoods/pos-order-list', [
            'page' => 1, 'pageSize' => 50, 'status' => '已结账',
            'dateFrom' => $summaryDay, 'dateTo' => $summaryDay,
            'keyword' => $summaryPrefix,
        ], ['X-Machine-Code' => MC]);
        $s = (array)($r['body']['data']['summary'] ?? []);
        chk('状态筛选同步约束列表与顶部汇总',
            (int)($s['count'] ?? -1) === 1 && abs((float)($s['amount'] ?? -1) - 102.0) < 0.005,
            json_encode($r['body'] ?? [], JSON_UNESCAPED_UNICODE));

        $r = req('tblgoods/pos-order-list', [
            'page' => 1, 'pageSize' => 50, 'status' => '',
            'dateFrom' => $summaryDay, 'dateTo' => $summaryDay,
            'keyword' => $summaryPrefix, 'cashier' => '汇总测试甲', 'payMethod' => '现金',
        ], ['X-Machine-Code' => MC]);
        $s = (array)($r['body']['data']['summary'] ?? []);
        chk('收银员和支付方式筛选同步约束顶部汇总',
            (int)($s['count'] ?? -1) === 1 && abs((float)($s['amount'] ?? -1) - 102.0) < 0.005,
            json_encode($r['body'] ?? [], JSON_UNESCAPED_UNICODE));

        $r = req('tblgoods/pos-order-list', [
            'page' => 1, 'pageSize' => 50, 'status' => '',
            'dateFrom' => $summaryDay, 'dateTo' => $summaryDay,
            'dateMode' => 'payment', 'keyword' => $summaryPrefix,
        ], ['X-Machine-Code' => MC]);
        $s = (array)($r['body']['data']['summary'] ?? []);
        chk('显式收款日期筛选时列表与汇总同时纳入昨日订单',
            (int)($s['count'] ?? -1) === 2 && abs((float)($s['amount'] ?? -1) - 127.0) < 0.005,
            json_encode($r['body'] ?? [], JSON_UNESCAPED_UNICODE));

        $r = req('tblgoods/pos-order-list',
            ['page' => 1, 'pageSize' => 50, 'status' => '待审批'],
            ['X-Machine-Code' => MC]);
        $s = (array)($r['body']['data']['summary'] ?? []);
        $approvalAmount = 0.0;
        foreach ((array)($r['body']['data']['list'] ?? []) as $row) {
            $approvalAmount += (float)($row['amount'] ?? 0);
        }
        chk('待审批页签顶部汇总等于审批列表金额之和',
            (int)($s['count'] ?? -1) === count((array)($r['body']['data']['list'] ?? []))
            && abs((float)($s['amount'] ?? -1) - $approvalAmount) < 0.005,
            json_encode($s, JSON_UNESCAPED_UNICODE) . ' list=' . $approvalAmount);
    } finally {
        if ($summaryRefundId > 0) db()->prepare('DELETE FROM tbl_order_refunds WHERE id = ?')->execute([$summaryRefundId]);
        foreach ($summaryOrderIds as $summaryOrderId) {
            db()->prepare('DELETE FROM tbl_order_payment WHERE order_id = ?')->execute([$summaryOrderId]);
            db()->prepare('DELETE FROM tbl_order_items WHERE order_id = ?')->execute([$summaryOrderId]);
            db()->prepare('DELETE FROM tbl_orders WHERE Id = ?')->execute([$summaryOrderId]);
        }
        if ($fixOrderId > 0) {
            db()->prepare('DELETE FROM tbl_order_payment WHERE order_id = ?')->execute([$fixOrderId]);
            db()->prepare('DELETE FROM tbl_order_items WHERE order_id = ?')->execute([$fixOrderId]);
            db()->prepare('DELETE FROM tbl_orders WHERE Id = ?')->execute([$fixOrderId]);
        }
        if ($fixStaffId > 0) db()->prepare('DELETE FROM tbl_cashiers WHERE id = ?')->execute([$fixStaffId]);
    }

    /* ---------- G9 规格 / 加料 / SKU ---------- */
    // 覆盖「只认 ID」这条改造主线：必选拦截、归属拦截、多选上限、服务端重算价、
    // 明细回写、改名不断链、SKU 组合价与 SKU 级库存，以及票面的规格/加料/做法拆分。
    section('G9 规格 / 加料 / SKU（自造自清）');
    $shop9 = shopCode();
    $hMC9  = ['X-Machine-Code' => MC];
    $c9    = ['specGroups' => [], 'addonGroups' => [], 'skus' => [], 'orderId' => 0,
              'tableId' => 0, 'staffId' => 0, 'tableSnap' => null, 'prodSnap' => null,
              'oplogMax' => (int)db()->query('SELECT COALESCE(MAX(id),0) FROM tbl_op_logs')->fetchColumn(),
              'flowMax'  => (int)db()->query('SELECT COALESCE(MAX(id),0) FROM tbl_stock_flows')->fetchColumn()];
    $pid9 = 0;
    try {
        // 老板端身份：批量上下架用例走 boss-goods-save，需要老板 token
        $b9Token = 'smoke-g9-' . bin2hex(random_bytes(8));
        db()->prepare("INSERT INTO tbl_cashiers
            (employee_no, name, phone, password_hash, role, shop_code, status, token, token_expires_at)
            VALUES (?, '冒烟测试老板G9', NULL, ?, '老板', ?, '正常', ?, ?)")
            ->execute(['SMOKE-G9-BOSS-' . mt_rand(1000, 9999), password_hash('123456', PASSWORD_DEFAULT),
                       $shop9, $b9Token, date('Y-m-d H:i:s', time() + 3600)]);
        $c9['staffId'] = (int)db()->lastInsertId();
        $hB9 = ['Authorization' => 'Bearer ' . $b9Token];

        // 造规格组（单选 + 必选）：标准 +0、大份 +5
        db()->prepare('INSERT INTO tbl_goods_spec_group (store_id, shop_code, name, type, required, sort, status)
                       VALUES (1, ?, ?, 1, 1, 999, 1)')->execute([$shop9, 'SMOKE规格组']);
        $specGid = (int)db()->lastInsertId();
        $c9['specGroups'][] = $specGid;
        $insSpecItem = db()->prepare('INSERT INTO tbl_goods_spec_item (group_id, name, price_diff, sort, status)
                                      VALUES (?,?,?,?,1)');
        $insSpecItem->execute([$specGid, 'SMOKE-标准', 0, 1]);
        $specStd = (int)db()->lastInsertId();
        $insSpecItem->execute([$specGid, 'SMOKE-大份', 5, 2]);
        $specBig = (int)db()->lastInsertId();

        // 造加料组（多选，最多 2 项）：加蛋 +2、加肠 +3、加辣 +0
        db()->prepare('INSERT INTO tbl_addon_group (shop_code, name, multi, required, min_sel, max_sel, sort, status)
                       VALUES (?,?,1,0,0,2,999,1)')->execute([$shop9, 'SMOKE加料组']);
        $addonGid = (int)db()->lastInsertId();
        $c9['addonGroups'][] = $addonGid;
        $insAddon = db()->prepare('INSERT INTO tbl_addon_item (group_id, name, price, sort, status) VALUES (?,?,?,?,1)');
        $insAddon->execute([$addonGid, 'SMOKE-加蛋', 2, 1]);
        $adEgg = (int)db()->lastInsertId();
        $insAddon->execute([$addonGid, 'SMOKE-加肠', 3, 2]);
        $adSau = (int)db()->lastInsertId();
        $insAddon->execute([$addonGid, 'SMOKE-加辣', 0, 3]);
        $adHot = (int)db()->lastInsertId();

        // 挑菜：优先未绑档口的分类（绑定分类下单会真实出厨打单）
        $boundNames = array_values(array_filter(array_map('strval',
            db()->query('SELECT DISTINCT category_name FROM stall_category_map')->fetchAll(PDO::FETCH_COLUMN))));
        $prod9 = null;
        foreach ($menu as $g) {
            if (!empty($g['soldout']) || (float)($g['price'] ?? 0) <= 0) continue;
            if (in_array((string)($g['category'] ?? ''), $boundNames, true)) continue;
            $prod9 = $g;
            break;
        }
        if (!$prod9) {
            foreach ($menu as $g) {
                if (empty($g['soldout']) && (float)($g['price'] ?? 0) > 0) { $prod9 = $g; break; }
            }
        }
        // 挑桌：空闲优先
        $rl = req('tblgoods/table-list');
        $tb9 = null;
        foreach ((array)($rl['body']['data']['list'] ?? []) as $t) {
            if (($t['state'] ?? '') === 'idle') { $tb9 = $t; break; }
        }

        if (!$prod9 || !$tb9) {
            echo "  [SKIP] 规格加料：无可下单菜品或空闲桌台\n";
        } else {
            $pid9 = (int)$prod9['id'];
            $base9 = round((float)$prod9['price'], 2);
            $c9['tableId'] = (int)$tb9['id'];

            $stp = db()->prepare('SELECT * FROM tbl_tables WHERE Id = ?');
            $stp->execute([$c9['tableId']]);
            $c9['tableSnap'] = $stp->fetch() ?: null;
            $stp = db()->prepare('SELECT id, price_mode, use_stock, stock_qty, soldout FROM tbl_products WHERE id = ?');
            $stp->execute([$pid9]);
            $c9['prodSnap'] = $stp->fetch() ?: null;
            // 菜品级库存先摘掉，避免与 SKU 级库存口径混在一起
            db()->prepare("UPDATE tbl_products SET price_mode='unit', use_stock=0, stock_qty=999, soldout=0 WHERE id = ?")
                ->execute([$pid9]);
            db()->prepare('INSERT INTO tbl_product_spec_group (shop_code, product_id, group_id, in_sku, sort)
                           VALUES (?,?,?,0,1)')->execute([$shop9, $pid9, $specGid]);
            db()->prepare('INSERT INTO tbl_product_addon_group (shop_code, product_id, group_id, sort)
                           VALUES (?,?,?,1)')->execute([$shop9, $pid9, $addonGid]);

            $ro = req('tblgoods/table-open',
                ['tableId' => $c9['tableId'], 'people' => 1, 'operatorNo' => EMP, 'device' => SMOKE], $hMC9);
            $oid9 = (int)($ro['body']['data']['orderId'] ?? 0);
            if ($oid9 <= 0) {
                echo "  [SKIP] 规格加料：开台失败\n";
            } else {
                $c9['orderId'] = $oid9;
                $sti = db()->prepare('SELECT id, price, sku_id, sku_name, spec_item_ids, addon_item_ids, spec
                                        FROM tbl_order_items WHERE order_id = ? ORDER BY id DESC LIMIT 1');

                // 1) 必选规格未选 → 拦截
                $r = req('tblgoods/table-order-submit', [
                    'orderId' => $oid9, 'items' => [['productId' => $pid9, 'qty' => 1, 'specItemIds' => []]],
                    'operatorNo' => EMP, 'device' => SMOKE, 'remark' => SMOKE], $hMC9);
                chk('G9 必选规格未选被拦截',
                    $r['body']['success'] !== true && strpos((string)($r['body']['message'] ?? ''), '请选择') !== false,
                    json_encode($r['body'] ?? [], JSON_UNESCAPED_UNICODE));

                // 2) 规格项不属于该菜品 → 拦截
                $r = req('tblgoods/table-order-submit', [
                    'orderId' => $oid9, 'items' => [['productId' => $pid9, 'qty' => 1, 'specItemIds' => [999999]]],
                    'operatorNo' => EMP, 'device' => SMOKE], $hMC9);
                chk('G9 不属于该菜品的规格项被拦截',
                    $r['body']['success'] !== true
                    && strpos((string)($r['body']['message'] ?? ''), '无效的规格选项') !== false,
                    json_encode($r['body'] ?? [], JSON_UNESCAPED_UNICODE));

                // 3) 加料超过「最多选 2 项」→ 拦截
                $r = req('tblgoods/table-order-submit', [
                    'orderId' => $oid9,
                    'items' => [['productId' => $pid9, 'qty' => 1, 'specItemIds' => [$specBig],
                                 'addonItemIds' => [$adEgg, $adSau, $adHot]]],
                    'operatorNo' => EMP, 'device' => SMOKE], $hMC9);
                chk('G9 加料超过上限被拦截',
                    $r['body']['success'] !== true && strpos((string)($r['body']['message'] ?? ''), '最多选 2 项') !== false,
                    json_encode($r['body'] ?? [], JSON_UNESCAPED_UNICODE));

                // 4) 统一价模式：服务端重算 = 菜品价 + 规格加价 5 + 加料 2
                $r = req('tblgoods/table-order-submit', [
                    'orderId' => $oid9,
                    'items' => [['productId' => $pid9, 'qty' => 1, 'specItemIds' => [$specBig],
                                 'addonItemIds' => [$adEgg], 'spec' => 'SMOKE-大份·SMOKE-加蛋·不要香菜']],
                    'operatorNo' => EMP, 'device' => SMOKE], $hMC9);
                chk('G9 统一价模式服务端重算价成功', $r['body']['success'] === true,
                    json_encode($r['body'] ?? [], JSON_UNESCAPED_UNICODE));
                $sti->execute([$oid9]);
                $row9 = $sti->fetch() ?: [];
                chk('G9 明细单价 = 菜品价 + 规格加价 5 + 加料 2',
                    abs((float)($row9['price'] ?? 0) - ($base9 + 7)) < 0.005,
                    'price=' . ($row9['price'] ?? 'null') . ' base=' . $base9);
                chk('G9 明细回写 spec_item_ids / addon_item_ids',
                    (string)($row9['spec_item_ids'] ?? '') === (string)$specBig
                    && (string)($row9['addon_item_ids'] ?? '') === (string)$adEgg,
                    json_encode($row9, JSON_UNESCAPED_UNICODE));

                // 5) 票面三段文本：规格 / 加料 / 做法（后厨最容易漏的就是加料）
                $rd = req('tblgoods/table-order-detail', ['tableId' => $c9['tableId'], 'orderId' => $oid9], $hMC9);
                $it9 = (array)($rd['body']['data']['items'][0] ?? []);
                chk('G9 订单详情拆分规格 / 加料 / 做法',
                    strpos((string)($it9['specText'] ?? ''), 'SMOKE-大份') !== false
                    && (string)($it9['addonText'] ?? '') === 'SMOKE-加蛋'
                    && (string)($it9['tasteText'] ?? '') === '不要香菜',
                    json_encode($it9, JSON_UNESCAPED_UNICODE));

                $kdev9 = db()->query(
                    'SELECT device_code, login_token FROM tbl_kds_devices
                      WHERE status = 1 AND login_token <> \'\' AND shop_code = ' . db()->quote($shop9) . '
                      ORDER BY (stalls = \'\') DESC, id DESC LIMIT 1')->fetch();
                if (!$kdev9) {
                    echo "  [SKIP] G9 KDS 票面拆分：本店没有已登录的 KDS 设备\n";
                } else {
                    $hK9 = ['X-Kds-Token' => (string)$kdev9['login_token'],
                            'X-Machine-Code' => (string)$kdev9['device_code']];
                    $tk9 = kdsTickets($hK9, $oid9);
                    $t9  = $tk9[0] ?? [];
                    chk('G9 KDS 票拆分规格 / 加料 / 做法',
                        count($tk9) === 1
                        && strpos((string)($t9['spec'] ?? ''), 'SMOKE-大份') !== false
                        && (string)($t9['addon'] ?? '') === 'SMOKE-加蛋'
                        && (string)($t9['taste'] ?? '') === '不要香菜',
                        json_encode($tk9, JSON_UNESCAPED_UNICODE));
                }

                // 6) 组名 / 规格项改名后按 ID 仍可下单，且加价不变（老的按名关联会直接断链）
                db()->prepare("UPDATE tbl_goods_spec_group SET name = 'SMOKE规格组改名' WHERE id = ?")->execute([$specGid]);
                db()->prepare("UPDATE tbl_goods_spec_item SET name = 'SMOKE-超大份' WHERE id = ?")->execute([$specBig]);
                $r = req('tblgoods/table-order-submit', [
                    'orderId' => $oid9,
                    'items' => [['productId' => $pid9, 'qty' => 1, 'specItemIds' => [$specBig],
                                 'addonItemIds' => [$adEgg]]],
                    'operatorNo' => EMP, 'device' => SMOKE], $hMC9);
                $sti->execute([$oid9]);
                $row9b = $sti->fetch() ?: [];
                chk('G9 规格改名后按 ID 仍可下单且加价不变',
                    $r['body']['success'] === true && abs((float)($row9b['price'] ?? 0) - ($base9 + 7)) < 0.005,
                    json_encode($r['body'] ?? [], JSON_UNESCAPED_UNICODE) . ' price=' . ($row9b['price'] ?? 'null'));

                // 7) 切 SKU 定价：只给「大份」定组合价 18.88
                //    服务端只把 in_sku=1 的组纳入 combo_key，切模式前必须同步标记，
                //    否则组合永远命中不了（这是上一轮 G9 出现 4 个误报失败的根因）
                db()->prepare('UPDATE tbl_product_spec_group SET in_sku = 1
                                WHERE shop_code = ? AND product_id = ? AND group_id = ?')
                    ->execute([$shop9, $pid9, $specGid]);
                db()->prepare("UPDATE tbl_products SET price_mode = 'sku' WHERE id = ?")->execute([$pid9]);
                db()->prepare('INSERT INTO tbl_product_sku
                                (shop_code, product_id, combo_key, spec_item_ids, sku_name, price, stock_qty, use_stock, status, sort)
                               VALUES (?,?,?,?,?,?,0,0,1,1)')
                    ->execute([$shop9, $pid9, (string)$specBig, (string)$specBig, 'SMOKE-超大份组合', 18.88]);
                $skuId9 = (int)db()->lastInsertId();
                $c9['skus'][] = $skuId9;

                $r = req('tblgoods/table-order-submit', [
                    'orderId' => $oid9, 'items' => [['productId' => $pid9, 'qty' => 1, 'specItemIds' => [$specStd]]],
                    'operatorNo' => EMP, 'device' => SMOKE], $hMC9);
                chk('G9 SKU 模式未定价组合被拦截',
                    $r['body']['success'] !== true && strpos((string)($r['body']['message'] ?? ''), '尚未定价') !== false,
                    json_encode($r['body'] ?? [], JSON_UNESCAPED_UNICODE));

                $r = req('tblgoods/table-order-submit', [
                    'orderId' => $oid9,
                    'items' => [['productId' => $pid9, 'qty' => 2, 'specItemIds' => [$specBig],
                                 'addonItemIds' => [$adEgg]]],
                    'operatorNo' => EMP, 'device' => SMOKE], $hMC9);
                $sti->execute([$oid9]);
                $row9c = $sti->fetch() ?: [];
                chk('G9 SKU 模式按组合售价计价（18.88 + 加料 2）',
                    $r['body']['success'] === true && abs((float)($row9c['price'] ?? 0) - 20.88) < 0.005
                    && (int)($row9c['sku_id'] ?? 0) === $skuId9,
                    json_encode($r['body'] ?? [], JSON_UNESCAPED_UNICODE) . ' price=' . ($row9c['price'] ?? 'null'));

                // 8) SKU 级库存：售罄拦截 → 补货后原子扣减
                db()->prepare('UPDATE tbl_product_sku SET use_stock = 1, stock_qty = 0 WHERE id = ?')->execute([$skuId9]);
                $r = req('tblgoods/table-order-submit', [
                    'orderId' => $oid9, 'items' => [['productId' => $pid9, 'qty' => 1, 'specItemIds' => [$specBig]]],
                    'operatorNo' => EMP, 'device' => SMOKE], $hMC9);
                chk('G9 SKU 售罄被拦截',
                    $r['body']['success'] !== true && strpos((string)($r['body']['message'] ?? ''), '已售完') !== false,
                    json_encode($r['body'] ?? [], JSON_UNESCAPED_UNICODE));

                db()->prepare('UPDATE tbl_product_sku SET stock_qty = 5 WHERE id = ?')->execute([$skuId9]);
                $r = req('tblgoods/table-order-submit', [
                    'orderId' => $oid9, 'items' => [['productId' => $pid9, 'qty' => 2, 'specItemIds' => [$specBig]]],
                    'operatorNo' => EMP, 'device' => SMOKE], $hMC9);
                $left9 = (float)db()->query('SELECT stock_qty FROM tbl_product_sku WHERE id = ' . $skuId9)->fetchColumn();
                chk('G9 SKU 级库存原子扣减（5 → 3）',
                    $r['body']['success'] === true && abs($left9 - 3.0) < 0.005,
                    json_encode($r['body'] ?? [], JSON_UNESCAPED_UNICODE) . ' left=' . $left9);

                // 9) 必选加料：请求完全不传 addonItemIds 也必须被拦
                //    （旧实现把整段加料校验包在 if ($addonIds) 里，这条路径直接绕过）
                db()->prepare('INSERT INTO tbl_addon_group
                                (shop_code, name, multi, required, min_sel, max_sel, sort, status)
                               VALUES (?,?,0,1,0,0,998,1)')->execute([$shop9, 'SMOKE必选加料组']);
                $reqAddonGid = (int)db()->lastInsertId();
                $c9['addonGroups'][] = $reqAddonGid;
                db()->prepare('INSERT INTO tbl_addon_item (group_id, name, price, sort, status) VALUES (?,?,?,?,1)')
                    ->execute([$reqAddonGid, 'SMOKE-必选加料', 1, 1]);
                $reqAddonItem = (int)db()->lastInsertId();
                db()->prepare('INSERT INTO tbl_product_addon_group (shop_code, product_id, group_id, sort)
                               VALUES (?,?,?,2)')->execute([$shop9, $pid9, $reqAddonGid]);

                $r = req('tblgoods/table-order-submit', [
                    'orderId' => $oid9, 'items' => [['productId' => $pid9, 'qty' => 1, 'specItemIds' => [$specBig]]],
                    'operatorNo' => EMP, 'device' => SMOKE], $hMC9);
                chk('G9 必选加料未选（完全不传 addonItemIds）被拦截',
                    $r['body']['success'] !== true
                    && strpos((string)($r['body']['message'] ?? ''), 'SMOKE必选加料组') !== false,
                    json_encode($r['body'] ?? [], JSON_UNESCAPED_UNICODE));

                // 选了就该通过，避免上面的拦截是「一律拒绝」造成的假阳性
                $r = req('tblgoods/table-order-submit', [
                    'orderId' => $oid9,
                    'items' => [['productId' => $pid9, 'qty' => 1, 'specItemIds' => [$specBig],
                                 'addonItemIds' => [$reqAddonItem]]],
                    'operatorNo' => EMP, 'device' => SMOKE], $hMC9);
                chk('G9 选了必选加料后放行', $r['body']['success'] === true,
                    json_encode($r['body'] ?? [], JSON_UNESCAPED_UNICODE));

                // 必选加料组撤掉，避免影响后面的批量下架用例
                db()->prepare('DELETE FROM tbl_product_addon_group
                                WHERE shop_code = ? AND product_id = ? AND group_id = ?')
                    ->execute([$shop9, $pid9, $reqAddonGid]);

                // 10) 批量下架只作用于提交的 ID（曾经整店菜品都被更新）
                $pid9b = 0;
                foreach ($menu as $g) {
                    if ((int)($g['id'] ?? 0) !== $pid9 && (float)($g['price'] ?? 0) > 0) { $pid9b = (int)$g['id']; break; }
                }
                if (!$pid9b) {
                    echo "  [SKIP] G9 批量下架：找不到第二个菜品做对照\n";
                } else {
                    $soldout9bBefore = (int)db()->query('SELECT soldout FROM tbl_products WHERE id = ' . $pid9b)->fetchColumn();
                    $r = req('tblgoods/boss-goods-save', ['action' => 'batch', 'op' => 'off', 'ids' => [$pid9]], $hB9);
                    $soldout9a = (int)db()->query('SELECT soldout FROM tbl_products WHERE id = ' . $pid9)->fetchColumn();
                    $soldout9b = (int)db()->query('SELECT soldout FROM tbl_products WHERE id = ' . $pid9b)->fetchColumn();
                    chk('G9 批量下架只作用于提交的 ID',
                        (int)($r['body']['code'] ?? 0) === 200
                        && (int)($r['body']['data']['affected'] ?? -1) === 1
                        && $soldout9a === 1 && $soldout9b === $soldout9bBefore,
                        json_encode($r['body'] ?? [], JSON_UNESCAPED_UNICODE)
                        . " target={$soldout9a} other={$soldout9b}/{$soldout9bBefore}");
                    // 还原对照菜品的沽清状态（目标菜品由 prodSnap 统一还原）
                    db()->prepare('UPDATE tbl_products SET soldout = ? WHERE id = ?')->execute([$soldout9bBefore, $pid9b]);
                }
            }
        }
    } finally {
        // 逆序清理：票 → 明细 → 订单 → 流水/日志 → SKU → 关系 → 菜品 → 组与项 → 桌台
        if ($c9['orderId'] > 0) {
            db()->prepare('DELETE FROM tbl_kds_tickets WHERE order_id = ?')->execute([$c9['orderId']]);
            db()->prepare('DELETE FROM tbl_order_items WHERE order_id = ?')->execute([$c9['orderId']]);
            db()->prepare('DELETE FROM tbl_orders WHERE Id = ?')->execute([$c9['orderId']]);
        }
        db()->prepare('DELETE FROM tbl_stock_flows WHERE id > ?')->execute([$c9['flowMax']]);
        if ($c9['staffId'] > 0) {
            db()->prepare('DELETE FROM tbl_cashiers WHERE id = ?')->execute([$c9['staffId']]);
        }
        db()->prepare('DELETE FROM tbl_op_logs WHERE id > ?')->execute([$c9['oplogMax']]);
        foreach ($c9['skus'] as $sid9) {
            db()->prepare('DELETE FROM tbl_product_sku WHERE id = ?')->execute([$sid9]);
        }
        if ($pid9 > 0) {
            db()->prepare('DELETE FROM tbl_product_spec_group WHERE shop_code = ? AND product_id = ?')
                ->execute([$shop9, $pid9]);
            db()->prepare('DELETE FROM tbl_product_addon_group WHERE shop_code = ? AND product_id = ?')
                ->execute([$shop9, $pid9]);
            if ($c9['prodSnap']) {
                db()->prepare('UPDATE tbl_products SET price_mode = ?, use_stock = ?, stock_qty = ?, soldout = ? WHERE id = ?')
                    ->execute([$c9['prodSnap']['price_mode'], $c9['prodSnap']['use_stock'],
                               $c9['prodSnap']['stock_qty'], $c9['prodSnap']['soldout'], $pid9]);
            }
        }
        foreach ($c9['specGroups'] as $gid9) {
            db()->prepare('DELETE FROM tbl_goods_spec_item WHERE group_id = ?')->execute([$gid9]);
            db()->prepare('DELETE FROM tbl_goods_spec_group WHERE id = ?')->execute([$gid9]);
        }
        foreach ($c9['addonGroups'] as $gid9) {
            db()->prepare('DELETE FROM tbl_addon_item WHERE group_id = ?')->execute([$gid9]);
            db()->prepare('DELETE FROM tbl_addon_group WHERE id = ?')->execute([$gid9]);
        }
        if ($c9['tableId'] > 0 && $c9['tableSnap']) {
            $set9 = implode(', ', array_map(function ($c) { return "`$c` = ?"; }, array_keys($c9['tableSnap'])));
            $vals9 = array_values($c9['tableSnap']);
            $vals9[] = $c9['tableId'];
            db()->prepare("UPDATE tbl_tables SET {$set9} WHERE Id = ?")->execute($vals9);
        }
    }

    /* ---------- G10 菜品级库存并发 / 原子扣减 ---------- */
    // 菜品级库存以前是「读出来减完再写回」，并发下会丢失更新；
    // 这里用双连接 + 条件更新验三件事：服务端的余量判断用的是最新值、
    // 未提交的第二单会被行锁挡住、库存流水的 before/after 首尾相接。
    section('G10 菜品级库存并发（自造自清）');
    $shop10  = shopCode();
    $hMC10   = ['X-Machine-Code' => MC];
    $c10     = ['orderId' => 0, 'tableId' => 0, 'tableSnap' => null, 'prodSnap' => null,
                'settingHad' => false, 'settingVal' => null,
                'oplogMax' => (int)db()->query('SELECT COALESCE(MAX(id),0) FROM tbl_op_logs')->fetchColumn(),
                'flowMax'  => (int)db()->query('SELECT COALESCE(MAX(id),0) FROM tbl_stock_flows')->fetchColumn()];
    $pid10 = 0;
    try {
        // 挑菜：优先无规格组、无加料组、未沽清的在售菜品（避免必选规格挡住下单）
        $prodA = null;
        foreach ($menu as $g) {
            if (!empty($g['soldout']) || (float)($g['price'] ?? 0) <= 0) continue;
            if (!empty($g['specGroups']) || !empty($g['addonGroups'])) continue;
            $prodA = $g; break;
        }
        if (!$prodA) {
            foreach ($menu as $g) {
                if (empty($g['soldout']) && (float)($g['price'] ?? 0) > 0) { $prodA = $g; break; }
            }
        }
        $rl10  = req('tblgoods/table-list');
        $tbA   = null;
        foreach ((array)($rl10['body']['data']['list'] ?? []) as $t) {
            if (($t['state'] ?? '') === 'idle') { $tbA = $t; break; }
        }
        if (!$prodA || !$tbA) {
            echo "  [SKIP] G10 库存并发：无可下单菜品或空闲桌台\n";
        } else {
            $pid10  = (int)$prodA['id'];
            $c10['tableId'] = (int)$tbA['id'];
            $st = db()->prepare('SELECT * FROM tbl_tables WHERE Id = ?');
            $st->execute([$c10['tableId']]);
            $c10['tableSnap'] = $st->fetch() ?: null;
            $st = db()->prepare('SELECT id, use_stock, stock_qty, soldout, soldout_auto FROM tbl_products WHERE id = ?');
            $st->execute([$pid10]);
            $c10['prodSnap'] = $st->fetch() ?: null;

            // 库存硬拦截开关：先记住原值
            $oldSet = db()->prepare('SELECT svalue FROM tbl_shop_settings WHERE shop_code = ? AND skey = ?');
            $oldSet->execute([$shop10, 'stock_hard_block']);
            $c10['settingVal'] = $oldSet->fetchColumn();
            $c10['settingHad'] = $c10['settingVal'] !== false;
            $setHardBlock = function ($v) use ($shop10) {
                db()->prepare('INSERT INTO tbl_shop_settings (shop_code, skey, svalue, updated_at)
                               VALUES (?,?,?,?)
                               ON DUPLICATE KEY UPDATE svalue = VALUES(svalue), updated_at = VALUES(updated_at)')
                    ->execute([$shop10, 'stock_hard_block', $v, date('Y-m-d H:i:s')]);
            };

            db()->prepare('UPDATE tbl_products SET use_stock = 1, stock_qty = 5, soldout = 0, soldout_auto = 0 WHERE id = ?')
                ->execute([$pid10]);
            $stockAfter = function () use ($pid10) {
                return (float)db()->query('SELECT stock_qty FROM tbl_products WHERE id = ' . $pid10)->fetchColumn();
            };
            $flows10 = function () use ($pid10, $c10) {
                $st = db()->prepare('SELECT before_qty, after_qty, change_qty FROM tbl_stock_flows
                                      WHERE product_id = ? AND id > ? ORDER BY id');
                $st->execute([$pid10, $c10['flowMax']]);
                return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
            };

            // 1) 关闭硬拦截（允许超卖）：库存 5 卖 8 → 允许成交，库存变 -3
            $setHardBlock('0');
            $ro10 = req('tblgoods/table-open',
                ['tableId' => $c10['tableId'], 'people' => 1, 'operatorNo' => EMP, 'device' => SMOKE], $hMC10);
            $oid10 = (int)($ro10['body']['data']['orderId'] ?? 0);
            if ($oid10 <= 0) {
                echo "  [SKIP] G10 库存并发：开台失败\n";
            } else {
                $c10['orderId'] = $oid10;
                $r = req('tblgoods/table-order-submit', [
                    'orderId' => $oid10, 'items' => [['productId' => $pid10, 'qty' => 8]],
                    'operatorNo' => EMP, 'device' => SMOKE, 'remark' => SMOKE], $hMC10);
                chk('G10 允许超卖时允许成交', $r['body']['success'] === true,
                    json_encode($r['body'] ?? [], JSON_UNESCAPED_UNICODE));
                chk('G10 超卖后库存 = 5 - 8 = -3', abs($stockAfter() - (-3.0)) < 0.005, 'left=' . $stockAfter());

                // 流水必须首尾相接：5 → -3，且没有任何丢失的中间值
                $fl = $flows10();
                $chainOk = count($fl) >= 1
                    && abs((float)$fl[0]['before_qty'] - 5.0) < 0.005
                    && abs((float)$fl[count($fl) - 1]['after_qty'] - (-3.0)) < 0.005;
                for ($i = 1; $i < count($fl); $i++) {
                    if (abs((float)$fl[$i]['before_qty'] - (float)$fl[$i - 1]['after_qty']) > 0.005) $chainOk = false;
                }
                chk('G10 库存流水 before/after 连续且与最终库存一致', $chainOk,
                    json_encode($fl, JSON_UNESCAPED_UNICODE));

                // 2) 开启硬拦截：库存不足必须整单失败，且库存一动不动
                // 超卖会把菜品自动估清（after<=0），重开硬拦截前要把估清标记一并清掉，
                // 否则下一步会在「已估清」这里被拦，验不到库存不足那条分支
                db()->prepare('UPDATE tbl_products
                                  SET stock_qty = 5, soldout = 0, soldout_auto = 0, soldout_at = NULL
                                WHERE id = ?')->execute([$pid10]);
                $setHardBlock('1');
                $r = req('tblgoods/table-order-submit', [
                    'orderId' => $oid10, 'items' => [['productId' => $pid10, 'qty' => 6]],
                    'operatorNo' => EMP, 'device' => SMOKE], $hMC10);
                chk('G10 硬拦截下库存不足被拒绝',
                    $r['body']['success'] !== true
                    && strpos((string)($r['body']['message'] ?? ''), '库存不足') !== false,
                    json_encode($r['body'] ?? [], JSON_UNESCAPED_UNICODE));
                chk('G10 被拒绝的订单不扣库存', abs($stockAfter() - 5.0) < 0.005, 'left=' . $stockAfter());

                // 3) 双连接：未提交的第一单占着行，第二单拿不到锁（不会两单同时扣到同一份库存）
                $cfgA = @include __DIR__ . '/../config/db.php';
                preg_match('/host=([^;]+)/', (string)$cfgA['dsn'], $mm) ? $hA = $mm[1] : $hA = '127.0.0.1';
                preg_match('/port=(\d+)/', (string)$cfgA['dsn'], $mm) ? $pA = $mm[1] : $pA = '3306';
                preg_match('/dbname=([^;]+)/', (string)$cfgA['dsn'], $mm) ? $nA = $mm[1] : $nA = 'CashRegister';
                db()->prepare('UPDATE tbl_products SET stock_qty = 3 WHERE id = ?')->execute([$pid10]);

                $t2 = new PDO("mysql:host={$hA};port={$pA};dbname={$nA};charset=utf8mb4",
                    (string)$cfgA['username'], (string)$cfgA['password'],
                    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $guardUpd = 'UPDATE tbl_products SET stock_qty = stock_qty - 2, updated_at = :t'
                    . ' WHERE id = :i AND shop_code = :c AND use_stock = 1 AND stock_qty >= :q';
                $bindA = [':t' => date('Y-m-d H:i:s'), ':i' => $pid10, ':c' => $shop10, ':q' => 2];

                db()->beginTransaction();
                $s1 = db()->prepare($guardUpd);
                $s1->execute($bindA);
                chk('G10 条件更新命中（库存足够影响 1 行）', $s1->rowCount() === 1, 'rowCount=' . $s1->rowCount());

                $t2->exec('SET SESSION innodb_lock_wait_timeout = 2');
                $blocked = false;
                $err2 = '';
                try {
                    $s2 = $t2->prepare($guardUpd);
                    $s2->execute($bindA);
                } catch (Throwable $e2) {
                    $blocked = true;
                    $err2 = $e2->getMessage();
                }
                chk('G10 并发第二单被行锁挡住（不会同时扣到同一份库存）', $blocked, $err2);

                db()->commit();     // 第一单落地：库存 3 → 1
                chk('G10 第一单提交后库存 = 1', abs($stockAfter() - 1.0) < 0.005, 'left=' . $stockAfter());

                // 余量只剩 1，再来一笔 2 份必须一行都扣不动（这就是异常回滚的依据）
                $s3 = $t2->prepare($guardUpd);
                $s3->execute($bindA);
                chk('G10 余量不足时条件更新影响 0 行', $s3->rowCount() === 0, 'rowCount=' . $s3->rowCount());
                chk('G10 扣不动时库存保持 1', abs($stockAfter() - 1.0) < 0.005, 'left=' . $stockAfter());
                $t2 = null;
            }
        }
    } finally {
        if ($c10['orderId'] > 0) {
            db()->prepare('DELETE FROM tbl_kds_tickets WHERE order_id = ?')->execute([$c10['orderId']]);
            db()->prepare('DELETE FROM tbl_order_items WHERE order_id = ?')->execute([$c10['orderId']]);
            db()->prepare('DELETE FROM tbl_orders WHERE Id = ?')->execute([$c10['orderId']]);
        }
        db()->prepare('DELETE FROM tbl_stock_flows WHERE id > ?')->execute([$c10['flowMax']]);
        db()->prepare('DELETE FROM tbl_op_logs WHERE id > ?')->execute([$c10['oplogMax']]);
        if ($pid10 > 0 && $c10['prodSnap']) {
            db()->prepare('UPDATE tbl_products SET use_stock = ?, stock_qty = ?, soldout = ?, soldout_auto = ? WHERE id = ?')
                ->execute([$c10['prodSnap']['use_stock'], $c10['prodSnap']['stock_qty'],
                           $c10['prodSnap']['soldout'], $c10['prodSnap']['soldout_auto'], $pid10]);
        }
        if ($c10['settingHad']) {
            db()->prepare('UPDATE tbl_shop_settings SET svalue = ? WHERE shop_code = ? AND skey = ?')
                ->execute([$c10['settingVal'], $shop10, 'stock_hard_block']);
        } else {
            db()->prepare('DELETE FROM tbl_shop_settings WHERE shop_code = ? AND skey = ?')
                ->execute([$shop10, 'stock_hard_block']);
        }
        if ($c10['tableId'] > 0 && $c10['tableSnap']) {
            $setA = implode(', ', array_map(function ($c) { return "`$c` = ?"; }, array_keys($c10['tableSnap'])));
            $valsA = array_values($c10['tableSnap']);
            $valsA[] = $c10['tableId'];
            db()->prepare("UPDATE tbl_tables SET {$setA} WHERE Id = ?")->execute($valsA);
        }
    }

    /* ---------- G11 M2 打印事件 / 业务幂等 / 移动端客单回归（WP-02） ---------- */
    section('G11 M2 打印事件 / 业务幂等 / 移动端客单回归（WP-02）');
    $g11Ready = (bool)db()->query("SHOW TABLES LIKE 'tbl_print_events'")->fetchColumn()
        && (bool)db()->query("SHOW TABLES LIKE 'tbl_client_actions'")->fetchColumn();
    if (!$g11Ready) {
        // 未应用打印域迁移（20261027_01/03）的库：整组跳过，不阻塞其余断言
        echo "  [SKIP] G11：打印域迁移（20261027_01/03）未应用，跳过\n";
    } else {
    $g11 = ['orders' => [], 'caMax' => 0, 'ptMax' => 0, 'opMax' => 0];
    try {
        $g11['caMax'] = (int)db()->query('SELECT COALESCE(MAX(id),0) FROM tbl_client_actions')->fetchColumn();
        $g11['ptMax'] = (int)db()->query('SELECT COALESCE(MAX(id),0) FROM tbl_print_tasks')->fetchColumn();
        $g11['opMax'] = (int)db()->query('SELECT COALESCE(MAX(id),0) FROM tbl_op_logs')->fetchColumn();
        $shop11 = shopCode();
        $hMC11  = ['X-Machine-Code' => MC];
        $uid    = 'sm' . mt_rand(100000, 999999);

        // 挑测试菜：有价 / 未沽清 / 不管库存 / 无规格组（避免必选规格拦截）；
        // 优先「分类未分配档口」的菜，让 mobileSrc 客单只走默认机兜底，便于稳定断言张数；
        // 同时要求分类能在 tbl_product_categories 里找到（服务端回填 categoryId 才有非 0 值可断言）
        $boundCats11 = array_map('intval',
            db()->query('SELECT DISTINCT category_id FROM stall_category_map')->fetchAll(PDO::FETCH_COLUMN));
        // 分类名 → 分类ID：两表 collation 不同（unicode_ci / 0900_ai_ci），SQL 直连会报
        // Illegal mix of collations，这里照服务端做法在 PHP 内映射
        $catIdOf11 = [];
        foreach (db()->query('SELECT id, name FROM tbl_product_categories WHERE shop_code = '
            . db()->quote($shop11))->fetchAll(PDO::FETCH_ASSOC) as $c11) {
            $catIdOf11[(string)$c11['name']] = (int)$c11['id'];
        }
        $st11 = db()->prepare('SELECT p.id, p.name, p.category, p.stall_id FROM tbl_products p
                                WHERE p.shop_code = ? AND p.soldout = 0 AND p.price > 0 AND p.use_stock = 0
                                  AND NOT EXISTS (SELECT 1 FROM tbl_product_spec_group g
                                                   WHERE g.product_id = p.id AND g.shop_code = p.shop_code)
                                ORDER BY p.id ASC');
        $st11->execute([$shop11]);
        $p11 = null;
        foreach ($st11->fetchAll(PDO::FETCH_ASSOC) as $row11) {
            if ($p11 === null) $p11 = $row11;
            $cid11 = isset($catIdOf11[(string)$row11['category']]) ? $catIdOf11[(string)$row11['category']] : 0;
            if ($cid11 > 0 && !in_array($cid11, $boundCats11, true)) { $p11 = $row11; break; }
        }

        if (!$p11) {
            echo "  [SKIP] G11：没有可下单的测试菜品\n";
        } else {
            $pid11 = (int)$p11['id'];
            $mkOrder11 = function (array $body) use ($hMC11) {
                return req('tblgoods/table-order-submit', $body, $hMC11);
            };
            $base11 = ['orderId' => 0, 'orderMode' => 'quick',
                'items' => [['productId' => $pid11, 'qty' => 1]], 'operatorNo' => EMP, 'device' => SMOKE];
            $one11  = function ($sql, array $bind = []) {
                $st = db()->prepare($sql);
                $st->execute($bind);
                return $st->fetch(PDO::FETCH_ASSOC);
            };
            $cnt11 = function ($sql, array $bind = []) {
                $st = db()->prepare($sql);
                $st->execute($bind);
                return (int)$st->fetchColumn();
            };

            // 探针：真调 trait 私有方法（不再把公式抄进 smoke 自证，S6）
            $probe11 = null;
            try {
                require_once __DIR__ . '/../controllers/TblgoodsPrinterTrait.php';
                // WP-03：M2 buildReceiptJson 已委托公共生成器 app\print\ReceiptJsonBuilder
                //（smoke 进程无 Yii 容器，必须显式加载；生成器零依赖可直接 include）
                require_once __DIR__ . '/../print/ReceiptJsonBuilder.php';
                if (!class_exists('SmokePrintProbe')) {
                    // trait 的 private 方法在类内可调：用探针类验证兜底键定长 / receipt_json 骨架
                    eval('class SmokePrintProbe { use \\app\\controllers\\TblgoodsPrinterTrait;'
                        . ' public function evtMake($shop, $oid, array $items) { return $this->evtMakeRequestId($shop, $oid, $items); }'
                        . ' public function receipt(array $e, array $o, array $l) { return $this->buildReceiptJson($e, $o, $l); } }');
                }
                $probe11 = new SmokePrintProbe();
            } catch (Throwable $eProbe) {
                $probe11 = null;
            }

            /* --- ① 事件写入（R-2.1~R-2.4）+ 幂等快照（C33-01/R-2.10） --- */
            $idA  = 'pos_' . $uid . '_evt';
            $bodyA = $base11;
            $bodyA['clientActionId'] = $idA;
            $hashA = hash('sha256', json_encode($bodyA, JSON_UNESCAPED_UNICODE));
            $rA = $mkOrder11($bodyA);
            $oidA = (int)($rA['body']['data']['orderId'] ?? 0);
            if ($oidA > 0) $g11['orders'][] = $oidA;
            chk('G11 下单成功并返回 orderId / orderKey / pickupNo',
                ($rA['body']['success'] ?? false) === true && $oidA > 0
                && (string)($rA['body']['data']['orderKey'] ?? '') !== ''
                && (string)($rA['body']['data']['pickupNo'] ?? '') !== '',
                json_encode($rA['body'] ?? [], JSON_UNESCAPED_UNICODE));

            $evA = $one11('SELECT * FROM tbl_print_events WHERE shop_code = ? AND request_id = ?', [$shop11, $idA]);
            chk('G11 make 事件在业务事务内落库（pending）',
                is_array($evA) && (string)$evA['event_type'] === 'make'
                && (string)$evA['plan_status'] === 'pending' && (int)$evA['order_id'] === $oidA,
                json_encode($evA, JSON_UNESCAPED_UNICODE));
            chk('G11 事件 source_code=pos（按 device 映射）、request_id=客户端幂等键',
                is_array($evA) && (string)$evA['source_code'] === 'pos'
                && (string)$evA['request_id'] === $idA,
                json_encode($evA, JSON_UNESCAPED_UNICODE));
            chk('G11 事件 payload_hash = 请求体 SHA-256（R-2.4）',
                is_array($evA) && hash_equals((string)$evA['payload_hash'], $hashA),
                'expect=' . $hashA);
            $evAj = is_array($evA) ? (json_decode((string)$evA['payload'], true) ?: []) : [];
            chk('G11 事件 payload 自包含明细行（lineId>0、含菜名/数量/单价）',
                count((array)($evAj['lines'] ?? [])) === 1
                && (int)($evAj['lines'][0]['lineId'] ?? 0) > 0
                && (string)($evAj['lines'][0]['name'] ?? '') !== ''
                && (int)($evAj['lines'][0]['qty'] ?? 0) === 1,
                json_encode($evAj, JSON_UNESCAPED_UNICODE));
            // B2（C40-01 修正后口径）：事件 lines 只服务端回填 categoryId（与库中分类实值一致，
            // 至少 1 行非 0）；stallId 固定 0——P0 不读 tbl_products.stall_id 旧字段层，
            // 档口落点由 M3 Planner 按 item_map→分类矩阵→默认档口解析（R-3.1）
            $traceOk11 = true;
            $traceBad11 = [];
            foreach ((array)($evAj['lines'] ?? []) as $ln11) {
                $pr11 = $one11('SELECT category FROM tbl_products WHERE id = ?', [(int)($ln11['productId'] ?? 0)]);
                $catNm11 = (string)($pr11['category'] ?? '');
                $expCat11 = isset($catIdOf11[$catNm11]) ? $catIdOf11[$catNm11] : 0;
                if ((int)($ln11['categoryId'] ?? -1) !== $expCat11
                    || (int)($ln11['stallId'] ?? 0) !== 0) {
                    $traceOk11 = false;
                    $traceBad11[] = json_encode($ln11, JSON_UNESCAPED_UNICODE)
                        . '≠期望分类=' . $expCat11 . '/stallId=0';
                }
            }
            $catIdDb11 = isset($catIdOf11[(string)$p11['category']]) ? $catIdOf11[(string)$p11['category']] : 0;
            chk('G11 事件 lines 只回填 categoryId（与库实值一致且至少 1 行非 0）、stallId 固定 0'
                . '（C40-01：P0 不读 tbl_products.stall_id 旧字段层，R-3.1）',
                $traceOk11 && count((array)($evAj['lines'] ?? [])) > 0 && $catIdDb11 > 0,
                'bad=' . implode(';', $traceBad11) . ' 期望分类=' . $catIdDb11);
            $caA = $one11('SELECT * FROM tbl_client_actions WHERE shop_code = ? AND client_action_id = ?', [$shop11, $idA]);
            $snapA = is_array($caA) ? (json_decode((string)$caA['response_snapshot'], true) ?: []) : [];
            chk('G11 幂等快照同事务落库，且为最终响应体（含 orderKey/pickupNo/orderId）',
                is_array($caA) && ($snapA['success'] ?? false) === true
                && (int)($snapA['data']['orderId'] ?? 0) === $oidA
                && (string)($snapA['data']['orderKey'] ?? '') === (string)($rA['body']['data']['orderKey'] ?? '-')
                && (string)($snapA['data']['pickupNo'] ?? '') === (string)($rA['body']['data']['pickupNo'] ?? '-'),
                json_encode($snapA, JSON_UNESCAPED_UNICODE));

            /* --- ② 幂等重试 / 载荷冲突（三态判定） --- */
            $rA2 = $mkOrder11($bodyA);
            chk('G11 同 ID 重试原样返回快照（orderId/orderKey/pickupNo 逐字段一致，R-2.11）',
                ($rA2['body']['success'] ?? false) === true
                && (int)($rA2['body']['data']['orderId'] ?? 0) === $oidA
                && (string)($rA2['body']['data']['orderKey'] ?? '') === (string)($rA['body']['data']['orderKey'] ?? '-')
                && (string)($rA2['body']['data']['pickupNo'] ?? '') === (string)($rA['body']['data']['pickupNo'] ?? '-'),
                json_encode($rA2['body'] ?? [], JSON_UNESCAPED_UNICODE));
            chk('G11 重试不重复执行业务（明细仍 1 行）',
                $cnt11('SELECT COUNT(*) FROM tbl_order_items WHERE order_id = ?', [$oidA]) === 1,
                'items=' . $cnt11('SELECT COUNT(*) FROM tbl_order_items WHERE order_id = ?', [$oidA]));
            chk('G11 重试不新增事件、不新增幂等记录',
                $cnt11('SELECT COUNT(*) FROM tbl_print_events WHERE shop_code = ? AND request_id = ?', [$shop11, $idA]) === 1
                && $cnt11('SELECT COUNT(*) FROM tbl_client_actions WHERE shop_code = ? AND client_action_id = ?', [$shop11, $idA]) === 1,
                '');

            $bodyA3 = $base11;
            $bodyA3['clientActionId'] = $idA;
            $bodyA3['items'] = [['productId' => $pid11, 'qty' => 2]];
            $rA3 = $mkOrder11($bodyA3);
            chk('G11 同 ID 不同载荷 → HTTP 400 E_ACTION_CONFLICT',
                $rA3['status'] === 400 && (string)($rA3['body']['code'] ?? '') === 'E_ACTION_CONFLICT',
                'status=' . $rA3['status'] . ' body=' . json_encode($rA3['body'] ?? [], JSON_UNESCAPED_UNICODE));
            chk('G11 冲突请求未写入任何业务数据（明细仍 1 行）',
                $cnt11('SELECT COUNT(*) FROM tbl_order_items WHERE order_id = ?', [$oidA]) === 1, '');

            /* --- ②-2 事件原子性（§4.1.2）：commit 前 appendPrintEvent 失败 → 整单回滚 --- */
            // 注入方式：先用同一 request_id 占住 uk_request（模拟并发脏数据），客户端带同一
            // clientActionId 下单 → 事件 INSERT 撞唯一键抛异常 → 业务事务整体回滚（订单不落库）。
            $idAtomic = 'pos_' . $uid . '_atomic';
            db()->prepare('INSERT INTO tbl_print_events
                            (shop_code, request_id, event_id, event_type, source_code, device,
                             biz_type, biz_no, order_id, payload, payload_hash, plan_status, created_at)
                           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$shop11, $idAtomic, 'ev_seed_' . $uid, 'make', 'pos', 'seed',
                    'order', '', 0, '{}', '', 'pending', date('Y-m-d H:i:s')]);
            $ordersAll11 = function () {
                return (int)db()->query('SELECT COUNT(*) FROM tbl_orders')->fetchColumn();
            };
            $eventsAll11 = function () {
                return (int)db()->query('SELECT COUNT(*) FROM tbl_print_events')->fetchColumn();
            };
            $oBefore11 = $ordersAll11();
            $eBefore11 = $eventsAll11();
            $bodyAt = $base11;
            $bodyAt['clientActionId'] = $idAtomic;
            $rAt = $mkOrder11($bodyAt);
            $oAfter11 = $ordersAll11();
            $eAfter11 = $eventsAll11();
            chk('G11 事件写入失败 → 业务整单回滚（tbl_orders / tbl_print_events 行数均未增）',
                ($rAt['body']['success'] ?? true) === false
                && $oAfter11 === $oBefore11 && $eAfter11 === $eBefore11,
                'resp=' . json_encode($rAt['body'] ?? [], JSON_UNESCAPED_UNICODE)
                . ' orders=' . $oBefore11 . '→' . $oAfter11 . ' events=' . $eBefore11 . '→' . $eAfter11);
            chk('G11 事件写入失败不留幂等脏记录（同事务回滚）',
                $cnt11('SELECT COUNT(*) FROM tbl_client_actions WHERE shop_code = ? AND client_action_id = ?',
                    [$shop11, $idAtomic]) === 0, '');

            /* --- ③ 兜底 requestId 定长（C33-04） --- */
            $rB = $mkOrder11($base11);          // 不带 clientActionId
            $oidB = (int)($rB['body']['data']['orderId'] ?? 0);
            if ($oidB > 0) $g11['orders'][] = $oidB;
            $evB = $one11('SELECT * FROM tbl_print_events WHERE shop_code = ? AND order_id = ? AND event_type = ?',
                [$shop11, $oidB, 'make']);
            $ridB = is_array($evB) ? (string)$evB['request_id'] : '';
            chk('G11 无 clientActionId 时兜底 evt_make_ 定长 49 字符', strlen($ridB) === 49
                && preg_match('/^evt_make_[0-9a-f]{40}$/', $ridB) === 1, 'rid=' . $ridB);
            $lineIdsB = array_map('intval', db()->query('SELECT id FROM tbl_order_items WHERE order_id = '
                . (int)$oidB . ' ORDER BY id ASC')->fetchAll(PDO::FETCH_COLUMN));
            chk('G11 兜底键 = evt_make_ + sha1(shopCode|orderId|sortedLineIds)',
                $ridB === 'evt_make_' . sha1($shop11 . '|' . $oidB . '|' . implode(',', $lineIdsB)),
                'rid=' . $ridB);
            // 边界：真调 evtMakeRequestId（探针），32 位门店码 + 200 行 → 49 字符，且与行序无关（稳定）
            $bigItems11 = [];
            for ($i = 1; $i <= 200; $i++) $bigItems11[] = ['line_id' => $i];
            $ridBig11  = $probe11 ? (string)$probe11->evtMake(str_repeat('S', 32), 9999999999, $bigItems11) : '';
            $ridBig11b = $probe11 ? (string)$probe11->evtMake(str_repeat('S', 32), 9999999999, array_reverse($bigItems11)) : '';
            chk('G11 兜底键边界：真调 evtMakeRequestId(32 位门店码 + 200 行) → 49 字符且行序无关',
                strlen($ridBig11) === 49 && preg_match('/^evt_make_[0-9a-f]{40}$/', $ridBig11) === 1
                && $ridBig11 === $ridBig11b,
                'rid=' . $ridBig11 . ' len=' . strlen($ridBig11));

            /* --- ④ 409：记录在但快照不可见（并发首事务未提交） --- */
            $idI  = 'pos_' . $uid . '_409';
            $bodyI = $base11;
            $bodyI['clientActionId'] = $idI;
            db()->prepare('INSERT INTO tbl_client_actions
                            (shop_code, client_action_id, action_type, payload_hash, response_snapshot, created_at)
                           VALUES (?,?,?,?,?,?)')
                ->execute([$shop11, $idI, 'table-order-submit',
                    hash('sha256', json_encode($bodyI, JSON_UNESCAPED_UNICODE)), '', date('Y-m-d H:i:s')]);
            $rI = $mkOrder11($bodyI);
            chk('G11 记录存在但快照不可见（手工空快照分支）→ HTTP 409 E_ACTION_IN_FLIGHT',
                $rI['status'] === 409 && (string)($rI['body']['code'] ?? '') === 'E_ACTION_IN_FLIGHT',
                'status=' . $rI['status'] . ' body=' . json_encode($rI['body'] ?? [], JSON_UNESCAPED_UNICODE));

            /* --- ④-2 真实并发双请求（同 ID）：不得双执行业务 ---
             * 半覆盖说明：DB 唯一键冲突分支（clientActionRecord 撞 uk_client_action → 抛
             * E_ACTION_IN_FLIGHT → 409）只在「首事务已写但未提交」的并发窗口出现。单线程
             * 内置服务器（单进程，C41-03 起为动态端口）会把两请求串行化 → 第二个命中快照分支（HTTP 200 原样返回），
             * 该分支无法稳定复现；这里只断言可观测口径：只新建 1 单、1 行、1 条幂等记录，
             * 两路要么返回同一 orderId，要么一路 409。 */
            $idC = 'pos_' . $uid . '_conc';
            $bodyC = $base11;
            $bodyC['clientActionId'] = $idC;
            $oMaxC = (int)db()->query('SELECT COALESCE(MAX(Id),0) FROM tbl_orders')->fetchColumn();
            $parC = reqParallel('tblgoods/table-order-submit', $bodyC, $hMC11, 2);
            $oidC = 0;
            $sameC = true;
            $n409C = 0;
            foreach ($parC as $pC) {
                if ($pC['status'] === 409 && (string)($pC['body']['code'] ?? '') === 'E_ACTION_IN_FLIGHT') {
                    $n409C++;
                    continue;
                }
                if (($pC['body']['success'] ?? false) === true) {
                    $oidC = (int)($pC['body']['data']['orderId'] ?? 0);
                    if ($oidC <= 0) $sameC = false;
                }
            }
            foreach ($parC as $pC) {
                if (($pC['body']['success'] ?? false) === true
                    && (int)($pC['body']['data']['orderId'] ?? 0) !== $oidC) $sameC = false;
            }
            if ($oidC > 0) $g11['orders'][] = $oidC;
            $newOrdersC = (int)db()->query('SELECT COUNT(*) FROM tbl_orders WHERE Id > ' . $oMaxC)->fetchColumn();
            chk('G11 并发/重放同一 ID 不双执行业务（只新建 1 单 1 行 1 条幂等记录，R-2.11）',
                $newOrdersC === 1 && $oidC > 0 && $sameC
                && $cnt11('SELECT COUNT(*) FROM tbl_order_items WHERE order_id = ?', [$oidC]) === 1
                && $cnt11('SELECT COUNT(*) FROM tbl_client_actions WHERE shop_code = ? AND client_action_id = ?',
                    [$shop11, $idC]) === 1,
                'statuses=' . json_encode(array_column($parC, 'status')) . ' 409数=' . $n409C
                . ' 新单=' . $newOrdersC . ' oid=' . $oidC);

            /* --- ⑤ kds-flag 幂等（R-2.5~R-2.8，幂等域分离 #kds / #evt） --- */
            $kdev11 = db()->query("SELECT device_code, login_token FROM tbl_kds_devices
                                    WHERE status = 1 AND login_token <> '' AND shop_code = "
                . db()->quote($shop11) . " ORDER BY (stalls = '') DESC, id DESC LIMIT 1")->fetch();
            if (!$kdev11) {
                echo "  [SKIP] G11 kds-flag：本店没有已登录的 KDS 设备\n";
            } else {
                $hKds11 = ['X-Kds-Token' => (string)$kdev11['login_token'],
                    'X-Machine-Code' => (string)$kdev11['device_code']];
                $tk11 = [];
                for ($i = 0; $i < 3 && !$tk11; $i++) $tk11 = kdsTickets($hKds11, $oidB);
                $ticket11 = (int)($tk11[0]['id'] ?? 0);
                chk('G11 前置：KDS 已为该单建票', $ticket11 > 0, json_encode($tk11, JSON_UNESCAPED_UNICODE));

                $rNoId = req('tblgoods/kds-flag', ['flag' => 'rush', 'on' => 1, 'items' => [['id' => $ticket11]]], $hKds11);
                chk('G11 kds-flag 缺 clientActionId → HTTP 400 E_MISSING_ACTION_ID',
                    $rNoId['status'] === 400 && (string)($rNoId['body']['code'] ?? '') === 'E_MISSING_ACTION_ID',
                    'status=' . $rNoId['status'] . ' body=' . json_encode($rNoId['body'] ?? [], JSON_UNESCAPED_UNICODE));

                // 长度口径（C33-08/C49-01）：业务键 <id>#kds；事件键 <id>#kds#evt，原始 ID 上限 56
                $rLong = req('tblgoods/kds-flag', ['flag' => 'rush', 'on' => 1,
                    'items' => [['id' => $ticket11]], 'clientActionId' => 'kds_' . str_repeat('x', 57)], $hKds11);
                chk('G11 kds-flag clientActionId 超长（61 > 56）→ HTTP 400 E_ACTION_ID_INVALID',
                    $rLong['status'] === 400 && (string)($rLong['body']['code'] ?? '') === 'E_ACTION_ID_INVALID',
                    'status=' . $rLong['status'] . ' body=' . json_encode($rLong['body'] ?? [], JSON_UNESCAPED_UNICODE));
                $rLong57 = req('tblgoods/kds-flag', ['flag' => 'rush', 'on' => 1,
                    'items' => [['id' => $ticket11]], 'clientActionId' => 'kds_' . str_repeat('x', 53)], $hKds11);
                chk('G11 kds-flag clientActionId 长度 57 > 56 → 400（为 #kds#evt 留足 64 列宽）',
                    $rLong57['status'] === 400 && (string)($rLong57['body']['code'] ?? '') === 'E_ACTION_ID_INVALID',
                    'status=' . $rLong57['status'] . ' body=' . json_encode($rLong57['body'] ?? [], JSON_UNESCAPED_UNICODE));

                $idK = 'kds_' . $uid . '_rush';
                $bodyK = ['flag' => 'rush', 'on' => 1, 'items' => [['id' => $ticket11]], 'clientActionId' => $idK];
                $hashK = hash('sha256', json_encode($bodyK, JSON_UNESCAPED_UNICODE));
                $rK = req('tblgoods/kds-flag', $bodyK, $hKds11);
                chk('G11 kds-flag 催菜成功（affected=1）',
                    (int)($rK['body']['code'] ?? 0) === 200 && (int)($rK['body']['data']['affected'] ?? 0) === 1,
                    json_encode($rK['body'] ?? [], JSON_UNESCAPED_UNICODE));
                $tkRow1 = $one11('SELECT rush_flag, rush_at FROM tbl_kds_tickets WHERE id = ?', [$ticket11]);
                chk('G11 催菜标记落库（rush_flag=1、rush_at 非空）',
                    (int)($tkRow1['rush_flag'] ?? 0) === 1 && !empty($tkRow1['rush_at']),
                    json_encode($tkRow1, JSON_UNESCAPED_UNICODE));
                $evK = $one11('SELECT * FROM tbl_print_events WHERE shop_code = ? AND request_id = ?', [$shop11, $idK . '#kds#evt']);
                chk('G11 rush 事件写入（request_id=<id>#kds#evt、event_type=rush）',
                    is_array($evK) && (string)$evK['event_type'] === 'rush'
                    && (int)$evK['order_id'] === $oidB
                    && hash_equals((string)$evK['payload_hash'], $hashK),
                    json_encode($evK, JSON_UNESCAPED_UNICODE));
                $caK = $one11('SELECT * FROM tbl_client_actions WHERE shop_code = ? AND client_action_id = ?', [$shop11, $idK . '#kds']);
                chk('G11 kds 业务幂等记录写入（#kds 域，与事件键 #evt 分离）',
                    is_array($caK) && (string)$caK['action_type'] === 'kds-flag', json_encode($caK, JSON_UNESCAPED_UNICODE));

                $rK2 = req('tblgoods/kds-flag', $bodyK, $hKds11);
                $tkRow2 = $one11('SELECT rush_flag, rush_at FROM tbl_kds_tickets WHERE id = ?', [$ticket11]);
                chk('G11 同 ID 重试原样返回快照（affected 一致、不重复执行）',
                    (int)($rK2['body']['code'] ?? 0) === 200 && (int)($rK2['body']['data']['affected'] ?? 0) === 1, '');
                chk('G11 同 ID 重试只更新一次 rush_flag/rush_at（R-2.8）',
                    (string)($tkRow2['rush_at'] ?? '-') === (string)($tkRow1['rush_at'] ?? 'x'),
                    'before=' . ($tkRow1['rush_at'] ?? '-') . ' after=' . ($tkRow2['rush_at'] ?? '-'));
                chk('G11 同 ID 重试只写一个 rush 事件',
                    $cnt11('SELECT COUNT(*) FROM tbl_print_events WHERE shop_code = ? AND event_type = ? AND request_id = ?',
                        [$shop11, 'rush', $idK . '#kds#evt']) === 1, '');

                $bodyK3 = $bodyK;
                $bodyK3['clientActionId'] = 'kds_' . $uid . '_rush2';
                $rK3 = req('tblgoods/kds-flag', $bodyK3, $hKds11);
                chk('G11 新动作（新 ID）各出新票：第二个 rush 事件',
                    (int)($rK3['body']['code'] ?? 0) === 200
                    && $cnt11('SELECT COUNT(*) FROM tbl_print_events WHERE shop_code = ? AND event_type = ? AND order_id = ?', [$shop11, 'rush', $oidB]) === 2,
                    '');

                $bodyK4 = ['flag' => 'call', 'on' => 1, 'items' => [['id' => $ticket11]], 'clientActionId' => $idK];
                $rK4 = req('tblgoods/kds-flag', $bodyK4, $hKds11);
                chk('G11 kds-flag 同 ID 不同载荷 → HTTP 400 E_ACTION_CONFLICT',
                    $rK4['status'] === 400 && (string)($rK4['body']['code'] ?? '') === 'E_ACTION_CONFLICT',
                    'status=' . $rK4['status'] . ' body=' . json_encode($rK4['body'] ?? [], JSON_UNESCAPED_UNICODE));

                /* --- ⑤-2 C40-05：一次催菜限单笔订单 + 桌台号保留 --- */
                // 同单多行：给 $oidB 加一道菜 → 同单第二张票；两行一起催必须成功，
                // 且事件 bizRef.tableNo 与票实值一致（不再丢成空串）
                $idAdd = 'pos_' . $uid . '_add';
                $bodyAdd = $base11;
                $bodyAdd['orderId'] = $oidB;
                $bodyAdd['clientActionId'] = $idAdd;
                $rAdd = $mkOrder11($bodyAdd);
                $okAdd = ($rAdd['body']['success'] ?? false) === true;
                $tkTwo = [];
                for ($i = 0; $okAdd && $i < 3 && count($tkTwo) < 2; $i++) $tkTwo = kdsTickets($hKds11, $oidB);
                $tkItems11 = array_map(function ($t11) { return ['id' => (int)$t11['id']]; }, $tkTwo);
                $idKm = 'kds_' . $uid . '_rush_multi';
                $rKm = req('tblgoods/kds-flag',
                    ['flag' => 'rush', 'on' => 1, 'items' => $tkItems11, 'clientActionId' => $idKm], $hKds11);
                $evKm = $one11('SELECT payload FROM tbl_print_events WHERE shop_code = ? AND request_id = ?',
                    [$shop11, $idKm . '#kds#evt']);
                $evKmJ = is_array($evKm) ? (json_decode((string)$evKm['payload'], true) ?: []) : [];
                $tnDb11 = (string)db()->query('SELECT table_no FROM tbl_kds_tickets
                                                WHERE order_id = ' . (int)$oidB . ' LIMIT 1')->fetchColumn();
                chk('G11 kds-flag 同单多行催菜成功，bizRef.tableNo 与票实值一致（C40-05）',
                    (int)($rKm['body']['code'] ?? 0) === 200 && count($tkItems11) >= 2
                    && is_array($evKm) && count((array)($evKmJ['lines'] ?? [])) === count($tkItems11)
                    && (string)($evKmJ['bizRef']['tableNo'] ?? '∅') === $tnDb11,
                    'resp=' . json_encode($rKm['body'] ?? [], JSON_UNESCAPED_UNICODE)
                    . ' tableNo事件=' . (string)($evKmJ['bizRef']['tableNo'] ?? '∅') . ' 票实值=' . $tnDb11);

                // 跨单勾选：两张票分属两个订单 → 整请求 400 拒绝（E_CROSS_ORDER_RUSH），不留事件
                $idX = 'pos_' . $uid . '_x2';
                $bodyX = $base11;
                $bodyX['clientActionId'] = $idX;
                $rX = $mkOrder11($bodyX);
                $oidX = (int)($rX['body']['data']['orderId'] ?? 0);
                if ($oidX > 0) $g11['orders'][] = $oidX;
                $tkX = [];
                for ($i = 0; $i < 3 && !$tkX; $i++) $tkX = kdsTickets($hKds11, $oidX);
                $ticketX = (int)($tkX[0]['id'] ?? 0);
                $evCrossBefore11 = $cnt11('SELECT COUNT(*) FROM tbl_print_events WHERE shop_code = ?', [$shop11]);
                $idKc = 'kds_' . $uid . '_rush_cross';
                $rKc = req('tblgoods/kds-flag', ['flag' => 'rush', 'on' => 1,
                    'items' => [['id' => $ticket11], ['id' => $ticketX]], 'clientActionId' => $idKc], $hKds11);
                chk('G11 kds-flag 跨单勾选 → HTTP 400 E_CROSS_ORDER_RUSH，整请求拒绝（C40-05）',
                    $ticketX > 0 && $rKc['status'] === 400
                    && (string)($rKc['body']['code'] ?? '') === 'E_CROSS_ORDER_RUSH'
                    && $cnt11('SELECT COUNT(*) FROM tbl_print_events WHERE shop_code = ?', [$shop11]) === $evCrossBefore11,
                    'status=' . $rKc['status'] . ' body=' . json_encode($rKc['body'] ?? [], JSON_UNESCAPED_UNICODE));

                /* --- ⑤-4 WP-09：无票行 print-event 分区 + 同 requestId 幂等/冲突 --- */
                $prLineRow11 = $one11(
                    'SELECT i.id, i.product_id
                       FROM tbl_order_items i
                       JOIN tbl_kds_tickets t ON t.item_id = i.id AND t.shop_code = i.shop_code
                      WHERE i.shop_code = ? AND i.order_id = ?
                      ORDER BY i.id ASC LIMIT 1',
                    [$shop11, $oidB]
                );
                $prLineId11 = (int)($prLineRow11['id'] ?? 0);
                if ($prLineId11 > 0) {
                    db()->prepare('DELETE FROM tbl_kds_tickets WHERE shop_code = ? AND order_id = ? AND item_id = ?')
                        ->execute([$shop11, $oidB, $prLineId11]);
                }
                $prReqId11 = 'pos_' . $uid . '_mixed#evt';
                $prBody11 = [
                    'eventType' => 'rush',
                    'requestId' => $prReqId11,
                    'bizRef' => ['bizType' => 'order', 'bizNo' => '', 'orderId' => $oidB, 'tableNo' => ''],
                    // 只上送 lineId；菜名/价格/分类均由服务端从订单明细重建
                    'lines' => [['lineId' => $prLineId11]],
                    'operatorNo' => EMP,
                    'device' => SMOKE,
                ];
                $rPr11 = req('tblgoods/print-event', $prBody11, $hMC11);
                $evPr11 = $one11('SELECT * FROM tbl_print_events WHERE shop_code = ? AND request_id = ?',
                    [$shop11, $prReqId11]);
                $evPrJ11 = is_array($evPr11) ? (json_decode((string)$evPr11['payload'], true) ?: []) : [];
                chk('G11 print-event 无票催菜成功且返回 eventId/pending',
                    $prLineId11 > 0 && ($rPr11['body']['success'] ?? false) === true
                    && (string)($rPr11['body']['data']['eventId'] ?? '') !== ''
                    && (string)($rPr11['body']['data']['planStatus'] ?? '') === 'pending',
                    json_encode($rPr11['body'] ?? [], JSON_UNESCAPED_UNICODE));
                chk('G11 print-event 只信任服务端明细：source=pos、lineId/分类/订单均按库重建',
                    is_array($evPr11) && (string)$evPr11['event_type'] === 'rush'
                    && (string)$evPr11['source_code'] === 'pos'
                    && (int)$evPr11['order_id'] === $oidB
                    && count((array)($evPrJ11['lines'] ?? [])) === 1
                    && (int)($evPrJ11['lines'][0]['lineId'] ?? 0) === $prLineId11
                    && (int)($evPrJ11['lines'][0]['productId'] ?? 0) === (int)$prLineRow11['product_id']
                    && (int)($evPrJ11['lines'][0]['categoryId'] ?? 0) === $catIdDb11,
                    json_encode($evPrJ11, JSON_UNESCAPED_UNICODE));
                $evPrId11 = (string)($rPr11['body']['data']['eventId'] ?? '');
                $opPr11 = $one11('SELECT id FROM tbl_op_logs
                                    WHERE detail LIKE ?
                                    ORDER BY id DESC LIMIT 1',
                    ['%eventId=' . $evPrId11 . '%']);
                chk('G11 print-event 成功后写操作审计日志', is_array($opPr11),
                    'eventId=' . $evPrId11);
                require_once __DIR__ . '/../print/PrintPlanner.php';
                require_once __DIR__ . '/../print/PrintPlanConsumer.php';
                $eventIdPr11 = (string)($rPr11['body']['data']['eventId'] ?? '');
                db()->prepare("UPDATE tbl_print_events SET plan_status='claimed',
                                      plan_lease_until=DATE_ADD(NOW(), INTERVAL 30 SECOND)
                                WHERE shop_code=? AND event_id=?")
                    ->execute([$shop11, $eventIdPr11]);
                $planRowPr11 = $one11('SELECT * FROM tbl_print_events WHERE shop_code=? AND event_id=?',
                    [$shop11, $eventIdPr11]);
                $planResPr11 = (new \app\print\PrintPlanConsumer())->processEvent(db(), $planRowPr11 ?: []);
                $planTasksPr11 = $cnt11('SELECT COUNT(*) FROM tbl_print_tasks WHERE shop_code=? AND event_id=?',
                    [$shop11, $eventIdPr11]);
                chk('G11 print-event 经 Planner 真正生成催菜任务',
                    $eventIdPr11 !== '' && $planResPr11 === 'planned' && $planTasksPr11 > 0,
                    'plan=' . $planResPr11 . ' tasks=' . $planTasksPr11);
                $rPrRetry11 = req('tblgoods/print-event', $prBody11, $hMC11);
                chk('G11 print-event 同 requestId 重试返回原 eventId、duplicate=true、只一条事件',
                    ($rPrRetry11['body']['success'] ?? false) === true
                    && (string)($rPrRetry11['body']['data']['eventId'] ?? '-')
                        === (string)($rPr11['body']['data']['eventId'] ?? 'x')
                    && ($rPrRetry11['body']['data']['duplicate'] ?? false) === true
                    && $cnt11('SELECT COUNT(*) FROM tbl_print_events WHERE shop_code = ? AND request_id = ?',
                        [$shop11, $prReqId11]) === 1,
                    json_encode($rPrRetry11['body'] ?? [], JSON_UNESCAPED_UNICODE));
                $prConflict11 = $prBody11;
                $prConflict11['lines'] = [['lineId' => $prLineId11]];
                $prConflict11['bizRef']['tableNo'] = '改变载荷';
                $rPrConflict11 = req('tblgoods/print-event', $prConflict11, $hMC11);
                chk('G11 print-event 同 requestId 不同载荷 → 400 E_IDEMPOTENCY_CONFLICT',
                    $rPrConflict11['status'] === 400
                    && (string)($rPrConflict11['body']['code'] ?? '') === 'E_IDEMPOTENCY_CONFLICT',
                    'status=' . $rPrConflict11['status'] . ' body='
                    . json_encode($rPrConflict11['body'] ?? [], JSON_UNESCAPED_UNICODE));
                $prForged11 = $prBody11;
                $prForged11['requestId'] = 'pos_' . $uid . '_forged#evt';
                $prForged11['lines'] = [['lineId' => 999999999]];
                $rPrForged11 = req('tblgoods/print-event', $prForged11, $hMC11);
                chk('G11 print-event 伪造/跨单 lineId → 400 E_PARAM_INVALID 且不写事件',
                    $rPrForged11['status'] === 400
                    && (string)($rPrForged11['body']['code'] ?? '') === 'E_PARAM_INVALID'
                    && $cnt11('SELECT COUNT(*) FROM tbl_print_events WHERE shop_code = ? AND request_id = ?',
                        [$shop11, (string)$prForged11['requestId']]) === 0,
                    'status=' . $rPrForged11['status'] . ' body='
                    . json_encode($rPrForged11['body'] ?? [], JSON_UNESCAPED_UNICODE));
                $tokenOnlyBody11 = $prBody11;
                $tokenOnlyBody11['requestId'] = 'pos_' . $uid . '_token_only#evt';
                $rTokenOnly11 = req('tblgoods/print-event', $tokenOnlyBody11,
                    ['Authorization' => 'Bearer ' . $token]);
                chk('G11 print-event 仅 Bearer、无绑定机器码 → 401 E_DEVICE_REQUIRED（不回落默认店）',
                    $rTokenOnly11['status'] === 401
                    && (string)($rTokenOnly11['body']['code'] ?? '') === 'E_DEVICE_REQUIRED'
                    && $cnt11('SELECT COUNT(*) FROM tbl_print_events WHERE request_id = ?',
                        [(string)$tokenOnlyBody11['requestId']]) === 0,
                    'status=' . $rTokenOnly11['status'] . ' body='
                    . json_encode($rTokenOnly11['body'] ?? [], JSON_UNESCAPED_UNICODE));
                $hasTicketLine11 = $one11(
                    'SELECT i.id AS line_id, t.id AS ticket_id FROM tbl_order_items i
                       JOIN tbl_kds_tickets t ON t.item_id = i.id AND t.shop_code = i.shop_code
                      WHERE i.shop_code = ? AND i.order_id = ? ORDER BY i.id ASC LIMIT 1',
                    [$shop11, $oidB]
                );
                $rPrHasTicket11 = req('tblgoods/print-event', [
                    'eventType' => 'rush',
                    'requestId' => 'pos_' . $uid . '_has_ticket#evt',
                    'bizRef' => ['bizType' => 'order', 'orderId' => $oidB],
                    'lines' => [['lineId' => (int)($hasTicketLine11['line_id'] ?? 0)]],
                    'operatorNo' => EMP, 'device' => SMOKE,
                ], $hMC11);
                chk('G11 print-event 已建 KDS 票的行被拒绝（R-9.3，禁止双路径）',
                    $rPrHasTicket11['status'] === 400
                    && (string)($rPrHasTicket11['body']['code'] ?? '') === 'E_LINE_HAS_TICKET',
                    'status=' . $rPrHasTicket11['status'] . ' body='
                    . json_encode($rPrHasTicket11['body'] ?? [], JSON_UNESCAPED_UNICODE));

                $badPrintBodies11 = [
                    ['name' => 'requestId 缺失', 'patch' => function ($b) { unset($b['requestId']); return $b; }],
                    ['name' => 'requestId 超长', 'patch' => function ($b) { $b['requestId'] = str_repeat('x', 65); return $b; }],
                    ['name' => 'requestId 大小写变体 KDS 域', 'patch' => function ($b) {
                        $b['requestId'] = 'pos_test#KDS#evt'; return $b;
                    }],
                    ['name' => 'requestId 空 base', 'patch' => function ($b) {
                        $b['requestId'] = '#evt'; return $b;
                    }],
                    ['name' => 'requestId base 再含 #', 'patch' => function ($b) {
                        $b['requestId'] = 'pos_test#x#evt'; return $b;
                    }],
                    ['name' => 'eventType 非 rush', 'patch' => function ($b) { $b['eventType'] = 'make'; return $b; }],
                    ['name' => '超过 200 行', 'patch' => function ($b) {
                        $b['lines'] = [];
                        for ($bi = 1; $bi <= 201; $bi++) $b['lines'][] = ['lineId' => $bi];
                        return $b;
                    }],
                ];
                foreach ($badPrintBodies11 as $bad11) {
                    $bb11 = ($bad11['patch'])($prBody11);
                    $rr11 = req('tblgoods/print-event', $bb11, $hMC11);
                    $expectCode11 = $bad11['name'] === 'eventType 非 rush'
                        ? 'E_BAD_TYPE'
                        : (strpos($bad11['name'], 'requestId ') === 0
                            && $bad11['name'] !== 'requestId 缺失'
                            && $bad11['name'] !== 'requestId 超长'
                            ? 'E_REQUEST_ID_INVALID' : 'E_PARAM_INVALID');
                    chk('G11 print-event 参数负向：' . $bad11['name'] . ' → 400 ' . $expectCode11,
                        $rr11['status'] === 400
                        && (string)($rr11['body']['code'] ?? '') === $expectCode11,
                        'status=' . $rr11['status'] . ' body='
                        . json_encode($rr11['body'] ?? [], JSON_UNESCAPED_UNICODE));
                }

                $otherLine11 = (int)db()->query('SELECT id FROM tbl_order_items WHERE shop_code = '
                    . db()->quote($shop11) . ' AND order_id = ' . (int)$oidX . ' ORDER BY id ASC LIMIT 1')
                    ->fetchColumn();
                $crossOrderBody11 = $prBody11;
                $crossOrderBody11['requestId'] = 'pos_' . $uid . '_cross_order#evt';
                $crossOrderBody11['lines'] = [['lineId' => $otherLine11]];
                $rCrossOrder11 = req('tblgoods/print-event', $crossOrderBody11, $hMC11);
                chk('G11 print-event 有效 lineId 属于另一订单 → 400 E_PARAM_INVALID',
                    $otherLine11 > 0 && $rCrossOrder11['status'] === 400
                    && (string)($rCrossOrder11['body']['code'] ?? '') === 'E_PARAM_INVALID',
                    'line=' . $otherLine11 . ' status=' . $rCrossOrder11['status']
                    . ' body=' . json_encode($rCrossOrder11['body'] ?? [], JSON_UNESCAPED_UNICODE));

                $orderStatusSnap11 = (string)db()->query('SELECT Status FROM tbl_orders WHERE Id = ' . (int)$oidB)->fetchColumn();
                db()->prepare('UPDATE tbl_orders SET Status = ? WHERE Id = ?')->execute(['已结账', $oidB]);
                $closedBody11 = $prBody11;
                $closedBody11['requestId'] = 'pos_' . $uid . '_closed#evt';
                $rClosed11 = req('tblgoods/print-event', $closedBody11, $hMC11);
                db()->prepare('UPDATE tbl_orders SET Status = ? WHERE Id = ?')->execute([$orderStatusSnap11, $oidB]);
                chk('G11 print-event 非进行中订单 → 400 E_PARAM_INVALID',
                    $rClosed11['status'] === 400
                    && (string)($rClosed11['body']['code'] ?? '') === 'E_PARAM_INVALID',
                    'status=' . $rClosed11['status'] . ' body='
                    . json_encode($rClosed11['body'] ?? [], JSON_UNESCAPED_UNICODE));

                $returnSnap11 = $one11('SELECT qty, return_qty FROM tbl_order_items WHERE id = ?', [$prLineId11]);
                db()->prepare('UPDATE tbl_order_items SET return_qty = qty WHERE id = ?')->execute([$prLineId11]);
                $returnedBody11 = $prBody11;
                $returnedBody11['requestId'] = 'pos_' . $uid . '_returned#evt';
                $rReturned11 = req('tblgoods/print-event', $returnedBody11, $hMC11);
                db()->prepare('UPDATE tbl_order_items SET return_qty = ? WHERE id = ?')
                    ->execute([(int)($returnSnap11['return_qty'] ?? 0), $prLineId11]);
                chk('G11 print-event 已全退行 → 400（无有效可催数量）',
                    $rReturned11['status'] === 400
                    && (string)($rReturned11['body']['code'] ?? '') === 'E_PARAM_INVALID',
                    'status=' . $rReturned11['status'] . ' body='
                    . json_encode($rReturned11['body'] ?? [], JSON_UNESCAPED_UNICODE));

                /* --- ⑤-5 同一 base 的混合催菜：kds-flag + print-event 必须各自成功 --- */
                $mixBase11 = 'pos_' . $uid . '_mix';
                $rMixK11 = req('tblgoods/kds-flag', [
                    'flag' => 'rush', 'on' => 1,
                    'items' => [['id' => (int)($hasTicketLine11['ticket_id'] ?? 0)]],
                    'clientActionId' => $mixBase11,
                ], $hKds11);
                $rMixE11 = req('tblgoods/print-event', [
                    'eventType' => 'rush',
                    'requestId' => $mixBase11 . '#evt',
                    'bizRef' => ['bizType' => 'order', 'orderId' => $oidB],
                    'lines' => [['lineId' => $prLineId11]],
                    'operatorNo' => EMP, 'device' => SMOKE,
                ], $hMC11);
                $mixRows11 = db()->prepare('SELECT request_id, payload FROM tbl_print_events
                                             WHERE shop_code = ? AND request_id IN (?, ?)
                                             ORDER BY request_id');
                $mixRows11->execute([$shop11, $mixBase11 . '#evt', $mixBase11 . '#kds#evt']);
                $mixEv11 = $mixRows11->fetchAll(PDO::FETCH_ASSOC);
                $mixLineIds11 = [];
                foreach ($mixEv11 as $me11) {
                    $mj11 = json_decode((string)$me11['payload'], true) ?: [];
                    foreach ((array)($mj11['lines'] ?? []) as $ml11) {
                        $mixLineIds11[] = (int)($ml11['lineId'] ?? 0);
                    }
                }
                sort($mixLineIds11);
                $mixExpectedIds11 = [(int)($hasTicketLine11['line_id'] ?? 0), $prLineId11];
                sort($mixExpectedIds11);
                chk('G11 混合催菜同一 base：kds 与 print-event 各自成功且两条事件 request_id 不同',
                    (int)($rMixK11['body']['code'] ?? 0) === 200
                    && ($rMixE11['body']['success'] ?? false) === true
                    && count($mixEv11) === 2
                    && $mixEv11[0]['request_id'] !== $mixEv11[1]['request_id'],
                    'kds=' . json_encode($rMixK11['body'] ?? [], JSON_UNESCAPED_UNICODE)
                    . ' event=' . json_encode($rMixE11['body'] ?? [], JSON_UNESCAPED_UNICODE)
                    . ' rows=' . json_encode(array_column($mixEv11, 'request_id')));
                chk('G11 混合催菜两分区 lineId 互斥且各出现一次',
                    $mixLineIds11 === $mixExpectedIds11,
                    json_encode(['actual' => $mixLineIds11, 'expected' => $mixExpectedIds11]));
            }

            /* --- ⑤-3 C40-01：tbl_products.stall_id 旧字段层隔离 --- */
            // 造一行带 stall_id 的菜：旧字段有值时事件行 stallId 仍必须为 0、categoryId 照常回填
            $dbStallSnap11 = (int)db()->query('SELECT stall_id FROM tbl_products WHERE id = ' . $pid11)->fetchColumn();
            db()->prepare('UPDATE tbl_products SET stall_id = 99 WHERE id = ?')->execute([$pid11]);
            $idS = 'pos_' . $uid . '_stall';
            $bodyS = $base11;
            $bodyS['clientActionId'] = $idS;
            $rS = $mkOrder11($bodyS);
            $oidS = (int)($rS['body']['data']['orderId'] ?? 0);
            if ($oidS > 0) $g11['orders'][] = $oidS;
            $evS = $one11('SELECT payload FROM tbl_print_events WHERE shop_code = ? AND request_id = ?', [$shop11, $idS]);
            $evSj = is_array($evS) ? (json_decode((string)$evS['payload'], true) ?: []) : [];
            $lnS = (array)($evSj['lines'][0] ?? []);
            chk('G11 旧字段隔离：tbl_products.stall_id=99 时事件行 stallId 仍为 0、categoryId 照常回填（C40-01）',
                (int)($lnS['stallId'] ?? 0) === 0
                && (int)($lnS['categoryId'] ?? -1) === $catIdDb11,
                json_encode($lnS, JSON_UNESCAPED_UNICODE));
            db()->prepare('UPDATE tbl_products SET stall_id = ? WHERE id = ?')->execute([$dbStallSnap11, $pid11]);

            /* --- ⑥ 客单回归（C33-03）：pos 不再直发厨打；点餐宝/H5 各出 1 张整单客单 --- */
            $tasksOf11 = function ($ref11, $ptMax11) use ($shop11) {
                $st = db()->prepare('SELECT doc_type FROM tbl_print_tasks WHERE shop_code = ? AND id > ? AND ref = ?');
                $st->execute([$shop11, $ptMax11, $ref11]);
                return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
            };
            $rP = $mkOrder11($base11);                    // device=SMOKE → pos
            $oidP = (int)($rP['body']['data']['orderId'] ?? 0);
            if ($oidP > 0) $g11['orders'][] = $oidP;
            $noP = (string)db()->query('SELECT OrderNo FROM tbl_orders WHERE Id = ' . (int)$oidP)->fetchColumn();
            $dtP = $tasksOf11($noP, $g11['ptMax']);
            chk('G11 pos 下单不再服务端直发厨打（无 kitchen 任务）',
                !in_array('kitchen', $dtP, true), json_encode($dtP, JSON_UNESCAPED_UNICODE));

            $bodyW = $base11;
            $bodyW['device'] = '点餐宝';
            $bodyW['clientActionId'] = 'waiter_' . $uid . '_order';
            $rW = $mkOrder11($bodyW);
            $oidW = (int)($rW['body']['data']['orderId'] ?? 0);
            if ($oidW > 0) $g11['orders'][] = $oidW;
            $rW2 = $mkOrder11($bodyW);
            chk('G11 点餐宝同 clientActionId 重试不重复下单',
                $oidW > 0 && (int)($rW2['body']['data']['orderId'] ?? 0) === $oidW
                && $cnt11('SELECT COUNT(*) FROM tbl_client_actions WHERE shop_code = ? AND client_action_id = ?',
                    [$shop11, $bodyW['clientActionId']]) === 1,
                json_encode($rW2['body'] ?? [], JSON_UNESCAPED_UNICODE));
            $noW = (string)db()->query('SELECT OrderNo FROM tbl_orders WHERE Id = ' . (int)$oidW)->fetchColumn();
            $dtW = $tasksOf11($noW, $g11['ptMax']);
            chk('G11 点餐宝下单：整单客单照旧直发（guest 任务 1 条）',
                count(array_keys($dtW, 'guest', true)) === 1, json_encode($dtW, JSON_UNESCAPED_UNICODE));
            chk('G11 点餐宝下单：厨打改走事件链（无 kitchen 任务）',
                !in_array('kitchen', $dtW, true), json_encode($dtW, JSON_UNESCAPED_UNICODE));

            // B1：legacy enqueueNetPrint 必须给 uk_event_target 四列写「每行唯一」值，
            // 否则同店第二条任务必撞 Duplicate entry 'SH-xxxx----all' 被静默吞掉。
            // 这里不再清表掩盖，连续两个移动端用例各出 1 张客单（累计 2 张）即证明两条都能入队。
            $bodyQ = $base11;
            $bodyQ['device'] = 'H5扫码点餐';
            $bodyQ['clientActionId'] = 'qr_' . $uid . '_order';
            $rQ = $mkOrder11($bodyQ);
            $oidQ = (int)($rQ['body']['data']['orderId'] ?? 0);
            if ($oidQ > 0) $g11['orders'][] = $oidQ;
            $rQ2 = $mkOrder11($bodyQ);
            chk('G11 H5 同 clientActionId 重试不重复下单',
                $oidQ > 0 && (int)($rQ2['body']['data']['orderId'] ?? 0) === $oidQ
                && $cnt11('SELECT COUNT(*) FROM tbl_client_actions WHERE shop_code = ? AND client_action_id = ?',
                    [$shop11, $bodyQ['clientActionId']]) === 1,
                json_encode($rQ2['body'] ?? [], JSON_UNESCAPED_UNICODE));
            $noQ = (string)db()->query('SELECT OrderNo FROM tbl_orders WHERE Id = ' . (int)$oidQ)->fetchColumn();
            $dtQ = $tasksOf11($noQ, $g11['ptMax']);
            chk('G11 H5 下单：整单客单照旧直发（guest 任务 1 条，与前一张并存不撞唯一键）',
                count(array_keys($dtQ, 'guest', true)) === 1,
                'tasks=' . json_encode($dtQ, JSON_UNESCAPED_UNICODE) . ' oid=' . $oidQ . ' no=' . $noQ);
            chk('G11 H5 下单：厨打改走事件链（无 kitchen 任务）',
                !in_array('kitchen', $dtQ, true), json_encode($dtQ, JSON_UNESCAPED_UNICODE));

            // 累计断言：点餐宝 + H5 两张客单同时存在（B1 修复前第二张会被吞）
            $guestAll11 = $cnt11('SELECT COUNT(*) FROM tbl_print_tasks WHERE shop_code = ? AND id > ? AND doc_type = ?',
                [$shop11, $g11['ptMax'], 'guest']);
            $legacyOk11 = $cnt11('SELECT COUNT(*) FROM tbl_print_tasks
                                   WHERE shop_code = ? AND id > ? AND doc_type = ?
                                     AND event_id <> \'\' AND target_key = \'legacy\'
                                     AND ticket_type = doc_type AND split_bucket = \'all\'',
                [$shop11, $g11['ptMax'], 'guest']);
            chk('G11 连续两个移动端用例各出 1 张客单，累计 2 张（B1：legacy 任务不再撞 uk_event_target）',
                $guestAll11 === 2 && $legacyOk11 === $guestAll11,
                'guest累计=' . $guestAll11 . ' 四列合规=' . $legacyOk11);

            /* --- ⑦ receipt_json 公共生成器骨架（R-3.5/C33-06，契约 §6.3） --- */
            try {
                if (!$probe11) throw new Exception('探针类不可用（TblgoodsPrinterTrait 加载失败）');
                $mk11 = $probe11->receipt(['eventType' => 'make', 'operatorName' => '张三'],
                    ['OrderNo' => '20261027-0001', 'TableNo' => 'A01', 'pickupNo' => ''],
                    [['name' => '测试菜', 'spec' => '大份', 'qty' => 2, 'price' => 25.5]]);
                chk('G11 receipt_json 骨架：schemaVersion=1 / docType / title / orderNo / items 必填',
                    (int)($mk11['schemaVersion'] ?? 0) === 1 && (string)($mk11['docType'] ?? '') === 'make'
                    && (string)($mk11['title'] ?? '') !== '' && (string)($mk11['orderNo'] ?? '') === '20261027-0001'
                    && count((array)($mk11['items'] ?? [])) === 1,
                    json_encode($mk11, JSON_UNESCAPED_UNICODE));
                chk('G11 receipt_json：amount = round(price×qty,2)，后厨类 summary 为空数组',
                    abs((float)($mk11['items'][0]['amount'] ?? 0) - 51.0) < 0.005
                    && ($mk11['summary'] ?? null) === [],
                    json_encode($mk11['items'][0] ?? [], JSON_UNESCAPED_UNICODE));
                $mk12 = $probe11->receipt(['eventType' => 'settle'],
                    ['OrderNo' => '20261027-0002', 'TableNo' => 'A02'],
                    [['name' => '测试菜', 'qty' => 2, 'price' => 25.5], ['name' => '米饭', 'qty' => 1, 'price' => 2]]);
                chk('G11 receipt_json：前台类 summary 合计 = 明细金额之和',
                    abs((float)($mk12['summary'][0]['value'] ?? 0) - 53.0) < 0.005
                    && (string)($mk12['summary'][0]['label'] ?? '') === '合计',
                    json_encode($mk12['summary'] ?? [], JSON_UNESCAPED_UNICODE));

                // C40-02：非法载荷整票失败（抛 E_PAYLOAD_INVALID，无部分 receipt_json 产生），
                // 禁止静默丢行 / 未知 docType 回退「小票」/ 缺 orderNo / items 为空 / 金额不等式
                $badVec11 = [
                    '混合行 qty<=0（旧口径为「跳过该行」）' => [
                        ['eventType' => 'make'], ['OrderNo' => 'N1'],
                        [['name' => '零份行', 'qty' => 0, 'price' => 9], ['name' => '正常行', 'qty' => 1, 'price' => 9]]],
                    'qty 为负' => [
                        ['eventType' => 'make'], ['OrderNo' => 'N2'],
                        [['name' => '负份行', 'qty' => -1, 'price' => 9]]],
                    '未知 docType（旧口径回退「小票」）' => [
                        ['eventType' => 'unknown_type'], ['OrderNo' => 'N3'],
                        [['name' => '菜', 'qty' => 1, 'price' => 9]]],
                    '订单类缺 orderNo' => [
                        ['eventType' => 'make'], [],
                        [['name' => '菜', 'qty' => 1, 'price' => 9]]],
                    'items 为空' => [
                        ['eventType' => 'make'], ['OrderNo' => 'N4'], []],
                    'amount 与 round(price×qty,2) 不等式' => [
                        ['eventType' => 'settle'], ['OrderNo' => 'N5'],
                        [['name' => '菜', 'qty' => 2, 'price' => 9, 'amount' => 1]]],
                ];
                foreach ($badVec11 as $badName11 => $badArgs11) {
                    $thrown11 = false;
                    $partial11 = null;
                    try { $partial11 = $probe11->receipt(...$badArgs11); }
                    catch (Throwable $eBad11) {
                        $thrown11 = strpos($eBad11->getMessage(), 'E_PAYLOAD_INVALID') !== false;
                    }
                    chk('G11 receipt_json 非法载荷整票失败：' . $badName11 . ' → E_PAYLOAD_INVALID 且无部分票（C40-02）',
                        $thrown11 && $partial11 === null, '抛出=' . var_export($thrown11, true));
                }

                // S1：前台四类单据（契约 §3.2 中文名）+ meta 时间项 label 按类型对齐
                $wantTitle11 = ['deposit' => '订金收据', 'recharge' => '充值单（储值凭证）',
                    'shift' => '交班单', 'storage' => '寄存单（商品寄存凭证）'];
                $titleBad11 = [];
                foreach ($wantTitle11 as $code11 => $want11) {
                    $got11 = (string)($probe11->receipt(['eventType' => $code11], ['OrderNo' => 'X1'],
                        [['name' => '菜', 'qty' => 1, 'price' => 1]])['title'] ?? '');
                    if ($got11 !== $want11) $titleBad11[] = $code11 . '=' . $got11;
                }
                chk('G11 receipt_json：deposit/recharge/shift/storage 标题按契约 §3.2（S1）',
                    !$titleBad11, implode(';', $titleBad11));
                $rushMeta11 = (array)($probe11->receipt(['eventType' => 'rush'], ['OrderNo' => 'X2'],
                    [['name' => '菜', 'qty' => 1, 'price' => 1]])['meta'] ?? []);
                $settleMeta11 = (array)($probe11->receipt(['eventType' => 'settle'], ['OrderNo' => 'X3'],
                    [['name' => '菜', 'qty' => 1, 'price' => 1]])['meta'] ?? []);
                chk('G11 receipt_json：meta 时间项 label 按类型对齐（催菜=催菜时间 / 结账=结账时间）',
                    (string)($rushMeta11[0]['label'] ?? '') === '催菜时间'
                    && (string)($settleMeta11[0]['label'] ?? '') === '结账时间',
                    json_encode([$rushMeta11, $settleMeta11], JSON_UNESCAPED_UNICODE));
            } catch (Throwable $e11) {
                chk('G11 receipt_json 生成器可加载并通过结构校验', false, $e11->getMessage());
            }
        }
    } finally {
        // 自造自清：G11 的临时单据 / 事件 / 幂等记录 / 打印任务 / 日志
        foreach (array_unique($g11['orders']) as $oid11) {
            foreach (['tbl_kds_tickets', 'tbl_order_items', 'tbl_pickups', 'tbl_print_events'] as $t11) {
                db()->prepare("DELETE FROM {$t11} WHERE order_id = ?")->execute([$oid11]);
            }
            db()->prepare('DELETE FROM tbl_orders WHERE Id = ?')->execute([$oid11]);
        }
        db()->prepare('DELETE FROM tbl_client_actions WHERE id > ?')->execute([$g11['caMax']]);
        db()->prepare('DELETE FROM tbl_print_tasks WHERE id > ?')->execute([$g11['ptMax']]);
        db()->prepare('DELETE FROM tbl_op_logs WHERE id > ?')->execute([$g11['opMax']]);
        // 事件原子性注入用的 seed 事件（order_id=0，复审记录②）：按 event_id 精确清理，避免残留 pending 事件
        db()->prepare("DELETE FROM tbl_print_events WHERE event_id = ?")->execute(['ev_seed_' . $uid]);
    }
    }

    /* ---------- G12 M3 规划侧：Planner / Outbox worker / ESC-POS（WP-03/04/07） ---------- */
    section('G12 M3 规划侧：Planner / Outbox worker / ESC-POS（WP-03/04/07）');
    $g12Ready = (bool)db()->query("SHOW TABLES LIKE 'tbl_print_events'")->fetchColumn()
        && (bool)db()->query("SHOW TABLES LIKE 'tbl_print_plan_items'")->fetchColumn()
        && (bool)db()->query("SHOW TABLES LIKE 'tbl_print_worker_heartbeat'")->fetchColumn()
        && is_file(__DIR__ . '/../print/PrintPlanner.php')
        && is_file(__DIR__ . '/../console/controllers/PrintWorkerController.php');
    if (!$g12Ready) {
        echo "  [SKIP] G12：打印域迁移或 M3 代码（print/、console/）不齐，跳过\n";
    } else {
    $g12 = ['events' => [], 'ptMax' => 0, 'piMax' => 0,
        'printers' => [], 'stalls' => [], 'scm' => [], 'sim' => []];
    // 既有心跳 worker 快照（必须在任何 runWorker 之前拍，否则本组 w1~w4 的行会被当既有残留）
    $hbWorkers12 = db()->query("SELECT DISTINCT worker_id FROM tbl_print_worker_heartbeat WHERE shop_code = '_global_'")
        ->fetchAll(PDO::FETCH_COLUMN) ?: [];
    try {
        $shop12   = shopCode();
        $uid12    = 'm3' . mt_rand(100000, 999999);
        $one12 = function ($sql, array $bind = []) {
            $st = db()->prepare($sql); $st->execute($bind);
            return $st->fetch(PDO::FETCH_ASSOC);
        };
        $cnt12 = function ($sql, array $bind = []) {
            $st = db()->prepare($sql); $st->execute($bind);
            return (int)$st->fetchColumn();
        };
        $runWorker = function () {
            // worker 走 console 直连隔离库（db.php 已切换），不依赖 smoke 自起的 HTTP 后端
            $out = [];
            $code = 0;
            @exec('cd ' . escapeshellarg(dirname(__DIR__)) . ' && ' . escapeshellarg(PHP_BINARY)
                . ' yii print-worker/run --once --batch=20 2>&1', $out, $code);
            return ['out' => implode("\n", $out), 'code' => $code];
        };
        $insEvent = function (string $eventId, string $eventType, array $lines, string $planStatus = 'pending',
                              int $attempts = 0, ?string $lease = null) use ($shop12, $uid12, &$g12) {
            $payload = json_encode([
                'requestId' => $uid12 . '_' . $eventId, 'shopCode' => $shop12,
                'eventType' => $eventType, 'sourceCode' => 'kds', 'device' => 'G12探针',
                'bizRef' => ['bizType' => 'order', 'bizNo' => 'M3-' . strtoupper($eventId),
                    'orderId' => 0, 'tableNo' => 'A03'],
                'lines' => $lines, 'operatorName' => 'G12', 'occurredAt' => date('Y-m-d H:i:s'),
            ], JSON_UNESCAPED_UNICODE);
            db()->prepare('INSERT INTO tbl_print_events
                (shop_code, request_id, event_id, event_type, source_code, device, biz_type, biz_no,
                 order_id, payload, payload_hash, plan_status, plan_attempts, plan_lease_until, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, NOW())')
                ->execute([$shop12, $uid12 . '_' . $eventId, $uid12 . '_' . $eventId, $eventType, 'kds', 'G12探针',
                    'order', 'M3-' . strtoupper($eventId), $payload, hash('sha256', $payload),
                    $planStatus, $attempts, $lease]);
            $g12['events'][] = $eventId;
        };
        // 任务/plan_items 水位：G12 worker 也会把 G11 遗留 pending 事件规划出任务，
        // 这些任务 event_id 不带 G12 前缀，按 id > 水位统一清理
        $g12['ptMax'] = (int)db()->query('SELECT COALESCE(MAX(id),0) FROM tbl_print_tasks')->fetchColumn();
        $g12['piMax'] = (int)db()->query('SELECT COALESCE(MAX(id),0) FROM tbl_print_plan_items')->fetchColumn();

        // ---- fixtures：打印机 / 档口 / 分类矩阵 / 单品例外（自造自清） ----
        $mkPrinter = function (string $name, string $conn, string $addr, string $local, int $enabled)
                use ($shop12, &$g12) {
            db()->prepare('INSERT INTO tbl_printers
                (shop_code, name, type, connection, address, local_name, enabled, status, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())')
                ->execute([$shop12, $name, '厨打机', $conn, $addr, $local, $enabled, '在线']);
            $id = (int)db()->lastInsertId();
            $g12['printers'][] = $id;
            return $id;
        };
        $mkStall = function (string $name, string $code, int $printerId, int $auto, int $copies, string $status)
                use ($shop12, &$g12) {
            db()->prepare('INSERT INTO tbl_stalls
                (shop_code, name, code, printer_id, status, auto_print, copies, areas, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, \'\', NOW(), NOW())')
                ->execute([$shop12, $name, $code, $printerId, $status, $auto, $copies]);
            $id = (int)db()->lastInsertId();
            $g12['stalls'][] = $id;
            return $id;
        };
        $netP  = $mkPrinter('M3网口厨打-' . $uid12, '网口', '127.0.0.1:19101', '', 1);
        $offP  = $mkPrinter('M3停用厨打-' . $uid12, '网口', '127.0.0.1:19102', '', 0);
        $usbP  = $mkPrinter('M3USB厨打-' . $uid12, 'USB', '', 'LPT-M3-' . $uid12, 1);
        $sOk   = $mkStall('M3正常档口-' . $uid12, 'M3A', $netP, 1, 2, '营业中');     // copies=2 → 任务份数 2
        $sAuto = $mkStall('M3关自动档口-' . $uid12, 'M3B', $netP, 0, 1, '营业中');   // auto_print=0 → auto_print_off
        $sOff  = $mkStall('M3停业档口-' . $uid12, 'M3C', $netP, 1, 1, '已停业');     // 停业 → stall_closed
        $sUsb  = $mkStall('M3USB档口-' . $uid12, 'M3D', $usbP, 1, 1, '营业中');      // USB → local 任务
        // 分类矩阵：cat 88 → [sOk, sAuto]；单品例外：pid 910002 exclude sOk + add sUsb
        foreach ([[$sOk, 88], [$sAuto, 88]] as $scm12) {
            db()->prepare('INSERT INTO stall_category_map (shop_code, category_id, category_name, stall_id)
                VALUES (?, ?, ?, ?)')->execute([$shop12, $scm12[1], 'M3分类', $scm12[0]]);
            $g12['scm'][] = db()->lastInsertId();
        }
        foreach ([[910002, $sOk, 'exclude'], [910002, $sUsb, 'add']] as $sim12) {
            db()->prepare('INSERT INTO stall_item_map (shop_code, product_id, stall_id, action)
                VALUES (?, ?, ?, ?)')->execute([$shop12, $sim12[0], $sim12[1], $sim12[2]]);
            $g12['sim'][] = db()->lastInsertId();
        }
        // 记录 sUsb 档口在 tbl_products.stall_id 上的旧字段值（P0 严禁读取——用反证断言）
        $g12['sUsbId'] = $sUsb;

        /* --- ① 四层解析 + 一次写全（R-3.1/R-3.3） --- */
        $insEvent('e1', 'make', [
            ['lineId' => 101, 'productId' => 910001, 'name' => 'M3矩阵菜', 'spec' => '大份',
                'qty' => 1, 'stallId' => 0, 'categoryId' => 88, 'setParentLineId' => 0, 'unitPrice' => 10],
            ['lineId' => 102, 'productId' => 910002, 'name' => 'M3例外菜', 'spec' => '',
                'qty' => 2, 'stallId' => 0, 'categoryId' => 88, 'setParentLineId' => 0, 'unitPrice' => 5],
            ['lineId' => 103, 'productId' => 910003, 'name' => 'M3兜底菜', 'spec' => '',
                'qty' => 1, 'stallId' => 0, 'categoryId' => 0, 'setParentLineId' => 0, 'unitPrice' => 8],
            ['lineId' => 104, 'productId' => 910004, 'name' => 'M3旧字段菜', 'spec' => '',
                'qty' => 1, 'stallId' => 0, 'categoryId' => 0, 'setParentLineId' => 0, 'unitPrice' => 8],
            ['lineId' => 105, 'productId' => 910005, 'name' => 'M3显式停业菜', 'spec' => '',
                'qty' => 1, 'stallId' => $sOff, 'categoryId' => 0, 'setParentLineId' => 0, 'unitPrice' => 8],
        ]);
        $w1 = $runWorker();
        $ev1 = $one12('SELECT * FROM tbl_print_events WHERE event_id = ?', [$uid12 . '_e1']);
        chk('G12 make 事件规划 planned（R-3.1 四层解析）',
            is_array($ev1) && $ev1['plan_status'] === 'planned', json_encode($ev1, JSON_UNESCAPED_UNICODE));
        $sum1 = is_array($ev1) ? (json_decode((string)$ev1['plan_summary'], true) ?: []) : [];
        chk('G12 plan_summary = {"planned":3,"skipped":2}（R-3.4 计数摘要）',
            (int)($sum1['planned'] ?? 0) === 3 && (int)($sum1['skipped'] ?? 0) === 2,
            json_encode($sum1, JSON_UNESCAPED_UNICODE));
        $pi1 = [];
        $stPi1 = db()->prepare('SELECT * FROM tbl_print_plan_items WHERE shop_code = ? AND event_id = ?');
        $stPi1->execute([$shop12, $uid12 . '_e1']);
        foreach ($stPi1->fetchAll(PDO::FETCH_ASSOC) as $r) $pi1[$r['target_key'] . '|' . $r['split_bucket']] = $r;
        chk('G12 plan_items 全量落库 5 行（planned 3 + skipped 2，R-3.3）', count($pi1) === 5,
            json_encode(array_keys($pi1), JSON_UNESCAPED_UNICODE));
        chk('G12 分类矩阵命中 → stall:S1 planned（copies=2，route=net）',
            ($pi1['stall:' . $sOk . '|all']['decision'] ?? '') === 'planned'
            && (int)($pi1['stall:' . $sOk . '|all']['copies'] ?? 0) === 2
            && ($pi1['stall:' . $sOk . '|all']['route'] ?? '') === 'net',
            json_encode($pi1['stall:' . $sOk . '|all'] ?? [], JSON_UNESCAPED_UNICODE));
        chk('G12 auto_print=0 档口 skipped auto_print_off（§5.2）',
            ($pi1['stall:' . $sAuto . '|all']['decision'] ?? '') === 'skipped'
            && ($pi1['stall:' . $sAuto . '|all']['skip_reason'] ?? '') === 'auto_print_off',
            json_encode($pi1['stall:' . $sAuto . '|all'] ?? [], JSON_UNESCAPED_UNICODE));
        chk('G12 停业档口 skipped stall_closed（显式 stallId 层；§5.2）',
            ($pi1['stall:' . $sOff . '|all']['decision'] ?? '') === 'skipped'
            && ($pi1['stall:' . $sOff . '|all']['skip_reason'] ?? '') === 'stall_closed',
            json_encode($pi1['stall:' . $sOff . '|all'] ?? [], JSON_UNESCAPED_UNICODE));

        $tk1 = [];
        $stTk1 = db()->prepare('SELECT * FROM tbl_print_tasks WHERE shop_code = ? AND event_id = ?');
        $stTk1->execute([$shop12, $uid12 . '_e1']);
        foreach ($stTk1->fetchAll(PDO::FETCH_ASSOC) as $r) $tk1[$r['target_key']] = $r;
        $printerKeys12 = preg_grep('/^printer:\d+$/', array_keys($tk1)) ?: [];
        chk('G12 任务 3 张：stall:S1 / stall:S4(USB) / printer:兜底（uk_event_target 五元组）',
            count($tk1) === 3 && isset($tk1['stall:' . $sOk], $tk1['stall:' . $sUsb])
            && count($printerKeys12) === 1,
            json_encode(array_keys($tk1), JSON_UNESCAPED_UNICODE));
        $netTask1 = $tk1['stall:' . $sOk] ?? [];
        chk('G12 net 任务：doc_type/ref/payload_format=escpos_raw/payload_version=1/copies=2（R-3.2 矩阵）',
            ($netTask1['doc_type'] ?? '') === 'make' && ($netTask1['ref'] ?? '') === 'M3-E1'
            && ($netTask1['payload_format'] ?? '') === 'escpos_raw'
            && (int)($netTask1['payload_version'] ?? 0) === 1
            && (int)($netTask1['copies'] ?? 0) === 2
            && (int)($netTask1['printer_id'] ?? 0) === $netP,
            json_encode($netTask1, JSON_UNESCAPED_UNICODE));
        // P0 严禁读 tbl_products.stall_id：pid 910004 的旧字段值指向 USB 档口（sUsb），
        // 但 categoryId=0 无矩阵命中 → 必须走默认档口兜底（printer:<id>），不得落 stall:S4
        $legacyTask12 = $cnt12('SELECT COUNT(*) FROM tbl_print_tasks
            WHERE shop_code = ? AND event_id = ? AND target_key = ?',
            [$shop12, $uid12 . '_e1', 'stall:' . $sUsb]);
        $onlyTwo12 = $cnt12('SELECT COUNT(*) FROM tbl_print_tasks WHERE shop_code = ? AND event_id = ?',
            [$shop12, $uid12 . '_e1']);
        chk('G12 P0 不读旧字段：stall:S4 只收单品例外（add）1 张，旧字段菜落默认档口 printer 兜底（C40-01/R-3.1）',
            $legacyTask12 === 1 && $onlyTwo12 === 3 && count($printerKeys12) === 1,
            'stall:S4任务=' . $legacyTask12 . ' 任务总数=' . $onlyTwo12);
        $localTask1 = $tk1['stall:' . $sUsb] ?? [];
        $localJson1 = json_decode((string)($localTask1['payload'] ?? ''), true);
        chk('G12 local 任务六字段齐写：printer_id/local_name/route/payload_format/payload_version/target_agent_id（R-3.6）',
            ($localTask1['route'] ?? '') === 'local'
            && (int)($localTask1['printer_id'] ?? 0) === $usbP
            && ($localTask1['local_name'] ?? '') === 'LPT-M3-' . $uid12
            && ($localTask1['payload_format'] ?? '') === 'receipt_json'
            && (int)($localTask1['payload_version'] ?? 0) === 1
            && array_key_exists('target_agent_id', $localTask1)
            && ($localTask1['target_agent_id'] ?? 'x') === '',
            json_encode($localTask1, JSON_UNESCAPED_UNICODE));
        chk('G12 local 载荷 = receipt_json 骨架（schemaVersion=1/items 与事件行一致，R-3.5）',
            is_array($localJson1) && (int)($localJson1['schemaVersion'] ?? 0) === 1
            && ($localJson1['docType'] ?? '') === 'make'
            && ($localJson1['orderNo'] ?? '') === 'M3-E1'
            && count((array)($localJson1['items'] ?? [])) === 1
            && (int)($localJson1['items'][0]['qty'] ?? 0) === 2,
            json_encode($localJson1, JSON_UNESCAPED_UNICODE));
        // net 任务载荷：base64 → ESC/POS 字节 → GB18030 文本回读，菜名必须完整（T-10）
        $netBytes1 = (string)base64_decode((string)($netTask1['payload'] ?? ''), true);
        $netText1 = function_exists('mb_convert_encoding') && $netBytes1 !== ''
            ? @mb_convert_encoding($netBytes1, 'UTF-8', 'GB18030') : '';
        chk('G12 net 载荷 = ESC/POS 字节（init/切刀指令），菜名完整不截断（T-10）',
            $netBytes1 !== '' && strpos($netBytes1, "\x1b\x40") === 0
            && strpos($netBytes1, "\x1d\x56\x42\x00") !== false
            && $netText1 !== '' && strpos($netText1, 'M3矩阵菜') !== false,
            'len=' . strlen($netBytes1) . ' text含菜名=' . var_export(strpos($netText1, 'M3矩阵菜') !== false, true));
        chk('G12 走纸默认 3 行（P0 无 feed_lines 列 → 默认 \\n\\n\\n，C25-15）',
            $netBytes1 !== '' && substr($netBytes1, strpos($netBytes1, "\x1d\x56\x42\x00") - 3, 3) === "\n\n\n",
            'tail=' . bin2hex(substr($netBytes1, -8)));

        /* --- ② 不重复消费（幂等规划） --- */
        $w2 = $runWorker();
        $tasksAfter2 = $cnt12('SELECT COUNT(*) FROM tbl_print_tasks WHERE shop_code = ? AND event_id = ?',
            [$shop12, $uid12 . '_e1']);
        chk('G12 二次 run 不重复消费（planned 事件不再认领，任务仍 3 张）',
            $tasksAfter2 === 3 && ($ev1['plan_status'] ?? '') === 'planned',
            'w2=' . $w2['out'] . ' tasks=' . $tasksAfter2);

        /* --- ③ 租约回收（崩溃/重启恢复） --- */
        $insEvent('e2', 'rush', [
            ['lineId' => 201, 'productId' => 910001, 'name' => 'M3催菜', 'spec' => '',
                'qty' => 1, 'stallId' => 0, 'categoryId' => 88, 'setParentLineId' => 0, 'unitPrice' => 10],
        ], 'claimed', 0, date('Y-m-d H:i:s', time() - 120));   // 租约 120s 前已过期
        $w3 = $runWorker();
        $ev2 = $one12('SELECT plan_status, plan_summary FROM tbl_print_events WHERE event_id = ?', [$uid12 . '_e2']);
        chk('G12 失效租约回收：claimed+过期 → 重新认领并规划 planned（R-5.1 邻接语义）',
            is_array($ev2) && $ev2['plan_status'] === 'planned',
            json_encode($ev2, JSON_UNESCAPED_UNICODE) . ' w3=' . $w3['out']);

        /* --- ④ 失败退避 10/30/90s，3 次后 failed（C26-05） --- */
        db()->prepare('INSERT INTO tbl_print_events
            (shop_code, request_id, event_id, event_type, source_code, device, biz_type, biz_no,
             order_id, payload, payload_hash, plan_status, plan_attempts, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, 0, NOW())')
            ->execute([$shop12, $uid12 . '_e3', $uid12 . '_e3', 'make', 'kds', 'G12探针', 'order', 'M3-E3',
                '{corrupted-not-json', hash('sha256', 'x'), 'pending']);
        $g12['events'][] = 'e3';
        $evProbe = function () use ($one12, $uid12) {
            return $one12('SELECT plan_status, plan_attempts, plan_lease_until, plan_error
                            FROM tbl_print_events WHERE event_id = ?', [$uid12 . '_e3']);
        };
        $w4a = $runWorker();
        $e3a = $evProbe();
        $leaseOk = is_array($e3a) && $e3a['plan_lease_until'] !== null
            && (strtotime($e3a['plan_lease_until']) - time()) >= 5
            && (strtotime($e3a['plan_lease_until']) - time()) <= 15;
        chk('G12 第 1 次规划失败 → attempts=1 + 10s 退避租约（C26-05）',
            is_array($e3a) && $e3a['plan_status'] === 'claimed' && (int)$e3a['plan_attempts'] === 1 && $leaseOk,
            json_encode($e3a, JSON_UNESCAPED_UNICODE));
        db()->prepare('UPDATE tbl_print_events SET plan_lease_until = ? WHERE event_id = ?')
            ->execute([date('Y-m-d H:i:s', time() - 5), $uid12 . '_e3']);
        $w4b = $runWorker();
        $e3b = $evProbe();
        chk('G12 第 2 次失败 → attempts=2 + 30s 退避',
            is_array($e3b) && $e3b['plan_status'] === 'claimed' && (int)$e3b['plan_attempts'] === 2
            && $e3b['plan_lease_until'] !== null
            && (strtotime($e3b['plan_lease_until']) - time()) >= 20
            && (strtotime($e3b['plan_lease_until']) - time()) <= 40,
            json_encode($e3b, JSON_UNESCAPED_UNICODE));
        db()->prepare('UPDATE tbl_print_events SET plan_lease_until = ? WHERE event_id = ?')
            ->execute([date('Y-m-d H:i:s', time() - 5), $uid12 . '_e3']);
        $w4c = $runWorker();
        $e3c = $evProbe();
        chk('G12 第 3 次失败 → failed 终态（不再重试，plan_error 留痕）',
            is_array($e3c) && $e3c['plan_status'] === 'failed' && (int)$e3c['plan_attempts'] === 3
            && ($e3c['plan_error'] ?? '') !== '' && $e3c['plan_lease_until'] === null,
            json_encode($e3c, JSON_UNESCAPED_UNICODE));

        /* --- ⑤ 空批心跳（C37-02） --- */
        $hbBefore12 = (string)db()->query("SELECT COALESCE(MAX(last_beat_at),'') FROM tbl_print_worker_heartbeat
            WHERE shop_code = '_global_'")->fetchColumn();
        sleep(1);   // 心跳时间戳秒级精度：隔开 1s 保证 last_beat_at 必然前进
        $w5 = $runWorker();   // 此时无 pending 事件 → 空批
        $hbAfter12 = (string)db()->query("SELECT COALESCE(MAX(last_beat_at),'') FROM tbl_print_worker_heartbeat
            WHERE shop_code = '_global_'")->fetchColumn();
        $hbRows12 = (int)db()->query("SELECT COUNT(*) FROM tbl_print_worker_heartbeat WHERE shop_code = '_global_'")->fetchColumn();
        chk('G12 _global_ 心跳行存在且空批也写（max(last_beat_at) 更新，C37-02）',
            $hbAfter12 !== '' && $hbAfter12 >= $hbBefore12 && $hbAfter12 > $hbBefore12,
            "before={$hbBefore12} after={$hbAfter12} rows={$hbRows12} w5=" . $w5['out']);

        /* --- ⑥ ESC/POS 渲染探针：58/80mm 折行不截断（T-10），feed_lines 默认 3 --- */
        try {
            require_once __DIR__ . '/../print/ReceiptJsonBuilder.php';
            require_once __DIR__ . '/../print/EscPosRenderer.php';
            $longName = '超级至尊满汉全席大满足豪华双拼套餐加量不加价纪念版';
            $longSpec = '微辣少油不要香菜多加一份酸萝卜额外附赠例汤纸巾';
            $rcpt58 = app\print\ReceiptJsonBuilder::build(['eventType' => 'settle'],
                ['OrderNo' => 'M3-T58', 'TableNo' => 'A03'], [
                    ['name' => $longName, 'spec' => $longSpec, 'qty' => 3, 'price' => 33.33],
                ]);
            foreach ([58, 80] as $pw12) {
                $bytes12 = app\print\EscPosRenderer::render($rcpt58, ['paperWidth' => $pw12, 'feedLines' => 3]);
                $text12 = function_exists('mb_convert_encoding')
                    ? @mb_convert_encoding($bytes12, 'UTF-8', 'GB18030') : '';
                // 折行不截断的判定口径：先剥 ESC/FS/GS 控制序列（转义符+后随字节，序列中的
                // 'a'/'!'/'&' 等可打印字节若不剥会割裂文本），再剥控制符/换行/缩进空格。
                // 金额右对齐会把折行菜名从中间隔开 → 菜名在「剥离金额」后的扁平文本中
                // 必须连续；规格独立成行不受金额影响，直接判。
                $flat12 = preg_replace('/[\x1b\x1c\x1d]./s', '', (string)$text12);
                $flat12 = preg_replace('/[\x00-\x1f\x7f ]+/', '', (string)$flat12);
                $flatNoAmt12 = str_replace('99.99', '', (string)$flat12);
                $cutPos12 = strpos($bytes12, "\x1d\x56\x42\x00");
                $feedOk12 = $cutPos12 !== false
                    && substr($bytes12, $cutPos12 - 3, 3) === "\n\n\n";
                chk("G12 ESC/POS {$pw12}mm：长菜名+长规格+金额完整渲染（不截断，缩进换行）+ 走纸 3 行 + 切刀",
                    $bytes12 !== '' && strpos((string)$flatNoAmt12, $longName) !== false
                    && strpos((string)$flat12, $longSpec) !== false
                    && strpos((string)$flat12, '99.99') !== false   // 3 × 33.33 = 99.99，来自 summary 骨架
                    && $feedOk12,
                    'len=' . strlen($bytes12) . ' name=' . var_export(strpos((string)$flatNoAmt12, $longName) !== false, true)
                    . ' spec=' . var_export(strpos((string)$flat12, $longSpec) !== false, true)
                    . ' amount=' . var_export(strpos((string)$flat12, '99.99') !== false, true)
                    . ' feed=' . var_export($feedOk12, true));
            }
            // 前台类金额右对齐行宽不超列宽（32 列 @58mm）
            $b58 = app\print\EscPosRenderer::render($rcpt58, ['paperWidth' => 58, 'feedLines' => 3]);
            $t58 = @mb_convert_encoding($b58, 'UTF-8', 'GB18030');
            $tooWide12 = [];
            foreach (preg_split('/\n/', $t58) as $ln12) {
                if ($ln12 === '' || strpos($ln12, "\x1b") !== false) continue;
                if (function_exists('mb_strwidth') && mb_strwidth($ln12, 'UTF-8') > 32) $tooWide12[] = $ln12;
            }
            chk('G12 ESC/POS 58mm 输出行宽均 ≤32 列（§9.3 列宽基准）',
                !$tooWide12, json_encode(array_slice($tooWide12, 0, 3), JSON_UNESCAPED_UNICODE));
        } catch (Throwable $eR12) {
            chk('G12 ESC/POS 渲染器可加载并通过断言', false, $eR12->getMessage());
        }

        /* --- ⑦ Planner 直接探针：默认档口=网口兜底、USB 档口 local 化（与 ① 互证） --- */
        try {
            require_once __DIR__ . '/../print/PrintPlanner.php';
            require_once __DIR__ . '/../print/PrintPlanConsumer.php';
            $probe12 = new app\print\PrintPlanner();
            $fb12 = null;
            $rp = new ReflectionClass($probe12);
            $m = $rp->getMethod('loadFallback'); $m->setAccessible(true);
            $fb12 = $m->invoke($probe12, db(), $shop12);
            chk('G12 默认档口 = 本店启用中的网口打印机兜底（legacy kitchenFallbackTarget 同源）',
                is_array($fb12) && (int)$fb12['printer_id'] > 0
                && ($fb12['ip'] ?? '') !== '' && (int)($fb12['port'] ?? 0) > 0,
                json_encode($fb12, JSON_UNESCAPED_UNICODE));
            $m2 = $rp->getMethod('printerDestination'); $m2->setAccessible(true);
            $usbDest12 = $m2->invoke($probe12, [
                'printer_id' => $usbP, 'conn' => 'USB', 'addr' => '',
                'plocal' => 'LPT-M3-' . $uid12, 'pen' => 1]);
            $usbDest12['target_agent_id'] = '';   // P0 无 bound_machine_code 列 → 恒空
            chk('G12 USB 档口 → local 目的地（route=local + local_name）',
                is_array($usbDest12) && $usbDest12['route'] === 'local'
                && $usbDest12['local_name'] === 'LPT-M3-' . $uid12,
                json_encode($usbDest12, JSON_UNESCAPED_UNICODE));
        } catch (Throwable $eP12) {
            chk('G12 Planner 探针可用', false, $eP12->getMessage());
        }
    } finally {
        // 自造自清：任务/plan_items 按水位（含 worker 把 G11 遗留事件规划出的任务）；
        // 事件/档口/打印机/矩阵按精确 ID；心跳按 worker_id 差集
        db()->prepare('DELETE FROM tbl_print_tasks WHERE id > ?')->execute([$g12['ptMax']]);
        db()->prepare('DELETE FROM tbl_print_plan_items WHERE id > ?')->execute([$g12['piMax']]);
        foreach ($g12['events'] as $eid12) {
            db()->prepare('DELETE FROM tbl_print_events WHERE event_id = ?')->execute([$uid12 . '_' . $eid12]);
        }
        foreach ($g12['scm'] as $id12) db()->prepare('DELETE FROM stall_category_map WHERE id = ?')->execute([$id12]);
        foreach ($g12['sim'] as $id12) db()->prepare('DELETE FROM stall_item_map WHERE id = ?')->execute([$id12]);
        foreach ($g12['stalls'] as $id12) db()->prepare('DELETE FROM tbl_stalls WHERE id = ?')->execute([$id12]);
        foreach ($g12['printers'] as $id12) db()->prepare('DELETE FROM tbl_printers WHERE id = ?')->execute([$id12]);
        // 心跳：仅清理 G12 各轮 worker（worker_id = 主机名:pid，与既有行精确区分）
        $g12HbWorkers = db()->query("SELECT DISTINCT worker_id FROM tbl_print_worker_heartbeat WHERE shop_code = '_global_'")
            ->fetchAll(PDO::FETCH_COLUMN) ?: [];
        foreach (array_diff($g12HbWorkers, $hbWorkers12) as $wid12) {
            db()->prepare("DELETE FROM tbl_print_worker_heartbeat WHERE shop_code = '_global_' AND worker_id = ?")
                ->execute([$wid12]);
        }
    }
    }

    /* ---------- G13 M4 通道侧：poll / intent / ack / resolve / list（WP-06 + WP-05 互斥） ---------- */
    section('G13 M4 通道侧：poll / intent / ack / resolve / list（WP-06 + WP-05 互斥）');
    // 独立门店 + 两台临时绑定机器：不触碰 SH-1027 的存量任务（76 条 legacy pending）
    // 与真实绑定；G13 结束后按 shop/machine 精确清理。
    $g13Ready = is_file(__DIR__ . '/../print/DirectDispatcher.php')
        && is_file(__DIR__ . '/../print/PrintPlanConsumer.php')
        && (bool)db()->query("SHOW COLUMNS FROM tbl_print_tasks LIKE 'exec_state'")->fetchColumn();
    if (!$g13Ready) {
        echo "  [SKIP] G13：M4 代码或任务表 M1 列不齐，跳过\n";
    } else {
    $uid13  = 'm4' . mt_rand(100000, 999999);
    $shop13 = 'G13S' . substr($uid13, 2);
    $mc13   = 'G13MC' . substr($uid13, 2);   // A 机（原机）
    $mc13b  = 'G13MB' . substr($uid13, 2);   // B 机（抢单方）
    $h13    = ['X-Machine-Code' => $mc13];
    $h13b   = ['X-Machine-Code' => $mc13b];
    $g13Hb  = 'smoke13-' . $uid13;
    try {
        // 绑定两台机到临时门店（L1 设备级鉴权 + currentShopCode 都依赖绑定）
        foreach ([$mc13, $mc13b] as $m13) {
            db()->prepare("INSERT INTO tbl_device_binds
                (machine_code, shop_code, terminal_no, bind_code, device_name, bound_at, status, created_at)
                VALUES (?, ?, '99', '', 'G13探针', NOW(), '正常', NOW())")
                ->execute([$m13, $shop13]);
        }
        // 临时门店 print_mode=cloud（poll 接管；direct 首轨互斥在 G13-11 单独切换）
        db()->prepare("INSERT INTO tbl_shop_settings (shop_code, skey, svalue, updated_at)
            VALUES (?, 'print_mode', 'cloud', NOW())")->execute([$shop13]);
        // 新鲜 worker 心跳：阻止 poll 兜底消费触发全局规划（G13 不需要，避免副作用）
        db()->prepare("INSERT INTO tbl_print_worker_heartbeat
            (shop_code, worker_id, last_beat_at, last_batch_no, processed_total, version)
            VALUES ('_global_', ?, NOW(), 0, 0, 'smoke-g13')")->execute([$g13Hb]);

        $one13 = function (string $sql, array $b = []) {
            $st = db()->prepare($sql); $st->execute($b); return $st->fetch(PDO::FETCH_ASSOC) ?: [];
        };
        $cnt13 = function (string $sql, array $b = []) {
            $st = db()->prepare($sql); $st->execute($b); return (int)$st->fetchColumn();
        };
        /** 造任务（默认 net/pending/attempts=0，escpos_raw） */
        $mkTask13 = function (string $tag, string $route = 'net', int $attempts = 0,
                              string $status = 'pending', string $payload = '',
                              string $targetAgent = '') use ($shop13, $uid13) {
            $eid = $uid13 . '_' . $tag;
            $fmt = $route === 'local' ? 'receipt_json' : 'escpos_raw';
            $pl  = $route === 'local'
                ? $payload
                : base64_encode("\x1b@G13-" . $tag . "\x1bd\x03");
            db()->prepare('INSERT INTO tbl_print_tasks
                (shop_code, doc_type, ref, event_id, target_key, ticket_type, split_bucket, route,
                 printer_id, target_ip, target_port, local_name, target_agent_id, payload,
                 payload_format, payload_version, exec_state, copies, status, attempts, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, 1, \'none\', 1, ?, ?, NOW())')
                ->execute([$shop13, 'make', 'G13-' . $tag, $eid, 'stall:1', 'make', 'all', $route,
                    $route === 'net' ? '127.0.0.1' : '', 1,
                    $route === 'local' ? 'G13-LOCAL-' . $tag : '', $targetAgent, $pl, $fmt, $status, $attempts]);
            return ['id' => (int)db()->lastInsertId(), 'eventId' => $eid];
        };
        $poll13 = function (array $h) {
            return req('tblgoods/print-task-poll', ['max' => 10], $h);
        };
        $findTask = function (array $r, int $id): ?array {
            foreach ((array)($r['body']['data']['tasks'] ?? []) as $t) {
                if ((int)($t['id'] ?? 0) === $id) return $t;
            }
            return null;
        };
        $ack13 = function (array $h, array $items) {
            return req('tblgoods/print-task-ack', ['device' => 'G13', 'results' => $items, 'probe' => []], $h);
        };

        /* --- 13-1 poll 认领 + payloadFormat/Version 下发（R-5.4/C38-04） --- */
        $t1 = $mkTask13('t1');
        $p1 = $poll13($h13);
        $it1 = $findTask($p1, $t1['id']);
        chk('G13 poll 返回本店待打印任务', $p1['status'] === 200 && $it1 !== null,
            json_encode($p1['body']['data']['tasks'] ?? [], JSON_UNESCAPED_UNICODE));
        chk('G13 poll 下发 payloadFormat/payloadVersion（C38-04）',
            $it1 !== null && ($it1['payloadFormat'] ?? '') === 'escpos_raw'
            && (int)($it1['payloadVersion'] ?? 0) === 1,
            json_encode($it1, JSON_UNESCAPED_UNICODE));
        $r13 = $one13('SELECT * FROM tbl_print_tasks WHERE id = ?', [$t1['id']]);
        chk('G13 认领写 claimed_by/attempts=1',
            $r13['status'] === 'claimed' && $r13['claimed_by'] === $mc13 && (int)$r13['attempts'] === 1,
            "status={$r13['status']} by={$r13['claimed_by']} attempts={$r13['attempts']}");

        /* --- 13-2 双机抢单：B 抢不到；租约过期只允许原机恢复（T-37/R-5.3） --- */
        $pb = $poll13($h13b);
        chk('G13 双机抢单：B 机抢不到 A 已认领任务', $findTask($pb, $t1['id']) === null);
        db()->prepare('UPDATE tbl_print_tasks SET lease_until = DATE_SUB(NOW(), INTERVAL 5 SECOND) WHERE id = ?')
            ->execute([$t1['id']]);
        $pb2 = $poll13($h13b);
        chk('G13 租约过期：B 机仍抢不到（限原机恢复）', $findTask($pb2, $t1['id']) === null);
        $pa2 = $poll13($h13);
        chk('G13 租约过期：原机 A 可恢复认领', $findTask($pa2, $t1['id']) !== null);
        $r13 = $one13('SELECT * FROM tbl_print_tasks WHERE id = ?', [$t1['id']]);
        chk('G13 恢复认领 attempts 递增且仍归 A 机',
            $r13['claimed_by'] === $mc13 && (int)$r13['attempts'] === 2,
            "attempts={$r13['attempts']} by={$r13['claimed_by']}");

        /* --- 13-3 intent：非认领机 400 E_NOT_OWNER；认领机写 exec_state=intent（T-45/C28-01） --- */
        $ri = req('tblgoods/print-task-intent', ['taskId' => $t1['id']], $h13b);
        chk('G13 非认领机 intent → HTTP 400 E_NOT_OWNER',
            $ri['status'] === 400 && ($ri['body']['code'] ?? '') === 'E_NOT_OWNER',
            json_encode($ri['body'], JSON_UNESCAPED_UNICODE));
        $r13 = $one13('SELECT exec_state FROM tbl_print_tasks WHERE id = ?', [$t1['id']]);
        chk('G13 非认领机 intent 不改任务状态', $r13['exec_state'] === 'none', $r13['exec_state'] ?? '');
        $ri2 = req('tblgoods/print-task-intent', ['taskId' => $t1['id']], $h13);
        $r13 = $one13('SELECT exec_state FROM tbl_print_tasks WHERE id = ?', [$t1['id']]);
        chk('G13 认领机 intent 成功且 exec_state=intent',
            $ri2['body']['success'] === true && $r13['exec_state'] === 'intent',
            json_encode($ri2['body'], JSON_UNESCAPED_UNICODE));

        /* --- 13-4 intent 行不参与重认领（已上报意图 = 可能已出纸，禁止自动重打） --- */
        db()->prepare('UPDATE tbl_print_tasks SET lease_until = DATE_SUB(NOW(), INTERVAL 5 SECOND) WHERE id = ?')
            ->execute([$t1['id']]);
        $pa3 = $poll13($h13);
        chk('G13 exec_state=intent 的过期认领不被重新下发（T-33 防重打）',
            $findTask($pa3, $t1['id']) === null);

        /* --- 13-5 ack(done) + 幂等 --- */
        $ak1 = $ack13($h13, [['id' => $t1['id'], 'ok' => true, 'execState' => 'done', 'error' => '']]);
        $r13 = $one13('SELECT * FROM tbl_print_tasks WHERE id = ?', [$t1['id']]);
        chk('G13 ack(done) → done + exec_state=done + done_at',
            $ak1['body']['success'] === true && $r13['status'] === 'done'
            && $r13['exec_state'] === 'done' && !empty($r13['done_at']),
            "status={$r13['status']} exec={$r13['exec_state']}");
        $ak2 = $ack13($h13, [['id' => $t1['id'], 'ok' => true, 'execState' => 'done', 'error' => '']]);
        $r13 = $one13('SELECT status FROM tbl_print_tasks WHERE id = ?', [$t1['id']]);
        chk('G13 重复 ack 幂等（accepted 且状态不变）',
            ($ak2['body']['data']['accepted'] ?? 0) === 1 && $r13['status'] === 'done');

        /* --- 13-6 ack(uncertain)：终态 + 不参与认领 + list/counts（C27-02/§8.4） --- */
        $t2 = $mkTask13('t2');
        $poll13($h13);
        req('tblgoods/print-task-intent', ['taskId' => $t2['id']], $h13);
        $ak3 = $ack13($h13, [['id' => $t2['id'], 'ok' => false, 'execState' => 'uncertain',
            'errorCode' => 'E_AGENT_WRITE_UNCERTAIN', 'error' => '写超时']]);
        $r13 = $one13('SELECT * FROM tbl_print_tasks WHERE id = ?', [$t2['id']]);
        chk('G13 ack(uncertain) → 终态 uncertain + exec_state=uncertain',
            $ak3['body']['success'] === true && $r13['status'] === 'uncertain'
            && $r13['exec_state'] === 'uncertain',
            "status={$r13['status']} exec={$r13['exec_state']}");
        chk('G13 uncertain 的 last_error 带 error_code 前缀',
            strpos((string)$r13['last_error'], 'error_code:E_AGENT_WRITE_UNCERTAIN|') === 0,
            (string)$r13['last_error']);
        $pa4 = $poll13($h13);
        chk('G13 uncertain 不参与认领', $findTask($pa4, $t2['id']) === null);
        $ls1 = req('tblgoods/print-task-list', ['filter' => 'uncertain', 'page' => 1, 'pageSize' => 50], $h13);
        $ids13 = array_map(function ($x) { return (int)$x['id']; }, (array)($ls1['body']['data']['tasks'] ?? []));
        chk('G13 list(filter=uncertain) 含该任务且 counts.uncertain≥1',
            in_array($t2['id'], $ids13, true) && (int)($ls1['body']['data']['counts']['uncertain'] ?? 0) >= 1,
            json_encode($ls1['body']['data']['counts'] ?? [], JSON_UNESCAPED_UNICODE));

        /* --- 13-7 resolve printed（审计三列 + 幂等 + 改判拦截，C29-02/T-43） --- */
        $rv1 = req('tblgoods/print-task-resolve', ['taskId' => $t2['id'], 'action' => 'printed'], $h13);
        $r13 = $one13('SELECT * FROM tbl_print_tasks WHERE id = ?', [$t2['id']]);
        chk('G13 resolve(printed) → done + resolution/resolved_by/resolved_at',
            $rv1['body']['success'] === true && $r13['status'] === 'done'
            && $r13['resolution'] === 'printed' && $r13['resolved_by'] === $mc13 && !empty($r13['resolved_at']),
            "status={$r13['status']} res={$r13['resolution']}");
        $rv2 = req('tblgoods/print-task-resolve', ['taskId' => $t2['id'], 'action' => 'printed'], $h13);
        chk('G13 resolve 同方向重复处置幂等', $rv2['body']['success'] === true);
        $rv3 = req('tblgoods/print-task-resolve', ['taskId' => $t2['id'], 'action' => 'not_printed'], $h13);
        chk('G13 已处置任务改判 → HTTP 400 E_ALREADY_RESOLVED',
            $rv3['status'] === 400 && ($rv3['body']['code'] ?? '') === 'E_ALREADY_RESOLVED',
            json_encode($rv3['body'], JSON_UNESCAPED_UNICODE));

        /* --- 13-8 resolve not_printed：failed + reprintOf 补打事件（§8.4.3） --- */
        $t4 = $mkTask13('t4');
        $pl4 = json_encode([
            'requestId' => $t4['eventId'], 'shopCode' => $shop13, 'eventType' => 'make',
            'sourceCode' => 'kds', 'device' => 'G13探针',
            'bizRef' => ['bizType' => 'order', 'bizNo' => 'G13-T4', 'orderId' => 0, 'tableNo' => 'A09'],
            'lines' => [['productId' => 90013, 'name' => 'G13菜', 'qty' => 1, 'price' => 8.0]],
            'operatorName' => 'G13', 'occurredAt' => date('Y-m-d H:i:s'),
        ], JSON_UNESCAPED_UNICODE);
        db()->prepare('INSERT INTO tbl_print_events
            (shop_code, request_id, event_id, event_type, source_code, device, biz_type, biz_no,
             order_id, payload, payload_hash, plan_status, plan_attempts, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, 0, NOW())')
            ->execute([$shop13, $t4['eventId'], $t4['eventId'], 'make', 'kds', 'G13探针',
                'order', 'G13-T4', $pl4, hash('sha256', $pl4), 'planned']);
        $poll13($h13);
        req('tblgoods/print-task-intent', ['taskId' => $t4['id']], $h13);
        $ack13($h13, [['id' => $t4['id'], 'ok' => false, 'execState' => 'uncertain',
            'errorCode' => 'E_INTENT_NO_DONE', 'error' => 'ack 丢失']]);
        $rv4 = req('tblgoods/print-task-resolve', ['taskId' => $t4['id'], 'action' => 'not_printed'], $h13);
        $r13 = $one13('SELECT * FROM tbl_print_tasks WHERE id = ?', [$t4['id']]);
        chk('G13 resolve(not_printed) → failed + resolution=not_printed（脱离待处置集）',
            $rv4['body']['success'] === true && $r13['status'] === 'failed'
            && $r13['resolution'] === 'not_printed',
            "status={$r13['status']} res={$r13['resolution']}");
        $rp13 = $one13('SELECT * FROM tbl_print_events WHERE shop_code = ? AND request_id = ?',
            [$shop13, 'rp_' . $t4['id']]);
        chk('G13 not_printed 生成 reprintOf 补打事件（rp_<taskId> 幂等键）',
            !empty($rp13) && $rp13['event_type'] === 'make' && $rp13['plan_status'] === 'pending',
            json_encode($rp13, JSON_UNESCAPED_UNICODE));
        $rpPayload = json_decode((string)($rp13['payload'] ?? ''), true) ?: [];
        chk('G13 补打事件 payload 记录 reprintOf=原任务ID',
            (int)($rpPayload['reprintOf'] ?? 0) === $t4['id'], json_encode($rpPayload, JSON_UNESCAPED_UNICODE));
        chk('G13 not_printed 原任务仍 1 行（不变式）',
            $cnt13('SELECT COUNT(*) FROM tbl_print_tasks WHERE event_id = ?', [$t4['eventId']]) === 1);

        /* --- 13-9 ack(failed)：退避 next_try_at，到期前不再下发（§74） --- */
        $t3 = $mkTask13('t3');
        $poll13($h13);
        $ack13($h13, [['id' => $t3['id'], 'ok' => false, 'execState' => 'failed',
            'errorCode' => 'E_PRINT_FAILED', 'error' => '驱动报错']]);
        $r13 = $one13('SELECT * FROM tbl_print_tasks WHERE id = ?', [$t3['id']]);
        chk('G13 ack(failed) 未超限 → pending + claimed_by 清空 + next_try_at 退避',
            $r13['status'] === 'pending' && $r13['claimed_by'] === ''
            && !empty($r13['next_try_at']) && strtotime($r13['next_try_at']) > time(),
            "status={$r13['status']} next={$r13['next_try_at']}");
        $pa5 = $poll13($h13);
        chk('G13 next_try_at 未到期前不再下发', $findTask($pa5, $t3['id']) === null);

        /* --- 13-10 list 口径 / 分页 / counts 同 WHERE（C33-09） --- */
        $t5 = $mkTask13('t5', 'local', 0, 'pending', json_encode([
            'schemaVersion' => 1, 'docType' => 'make', 'title' => '制作单', 'orderNo' => 'G13-T5',
            'meta' => [['label' => '时间', 'value' => date('Y-m-d H:i:s')]],
            'items' => [['name' => 'G13本机菜', 'qty' => 1, 'price' => 6.0, 'amount' => 6.0]],
            'summary' => [], 'printedAt' => date('Y-m-d H:i:s'),
        ], JSON_UNESCAPED_UNICODE));
        $lsp = req('tblgoods/print-task-list', ['filter' => 'local_pending', 'page' => 1, 'pageSize' => 50], $h13);
        $idsLp = array_map(function ($x) { return (int)$x['id']; }, (array)($lsp['body']['data']['tasks'] ?? []));
        $cntLp = $lsp['body']['data']['counts'] ?? [];
        chk('G13 list(local_pending) 含本机任务且 counts.pending 口径含 local_pending',
            in_array($t5['id'], $idsLp, true)
            && (int)($cntLp['local_pending'] ?? 0) >= 1
            && (int)($cntLp['pending'] ?? 0) >= (int)($cntLp['local_pending'] ?? 0),
            json_encode($cntLp, JSON_UNESCAPED_UNICODE));
        $lsa = req('tblgoods/print-task-list', ['filter' => 'all', 'page' => 1, 'pageSize' => 50], $h13);
        $idsAll = array_map(function ($x) { return (int)$x['id']; }, (array)($lsa['body']['data']['tasks'] ?? []));
        chk('G13 list(all) 仅未终态（含 pending/failed，不含 done）',
            in_array($t5['id'], $idsAll, true) && in_array($t4['id'], $idsAll, true)
            && !in_array($t1['id'], $idsAll, true) && !in_array($t2['id'], $idsAll, true),
            json_encode(array_slice($idsAll, 0, 8)));
        chk('G13 list 按 id 倒序', count($idsAll) < 2 || $idsAll[0] > $idsAll[count($idsAll) - 1]);
        $lsb = req('tblgoods/print-task-list', ['filter' => 'all', 'page' => 1, 'pageSize' => 100], $h13);
        chk('G13 pageSize 上限夹到 50', (int)($lsb['body']['data']['pageSize'] ?? 0) === 50,
            'pageSize=' . ($lsb['body']['data']['pageSize'] ?? 'null'));
        $lsi = req('tblgoods/print-task-list', ['filter' => 'bogus'], $h13);
        chk('G13 非法 filter → HTTP 400', $lsi['status'] === 400, json_encode($lsi['body'], JSON_UNESCAPED_UNICODE));

        /* --- 13-11 direct 首轨与 poll 严格互补（R-5.4/R-5.3） --- */
        db()->prepare("UPDATE tbl_shop_settings SET svalue = 'direct' WHERE shop_code = ? AND skey = 'print_mode'")
            ->execute([$shop13]);
        $t6 = $mkTask13('t6');
        $pa6 = $poll13($h13);
        chk('G13 direct 门店：net+pending+attempts=0 不被 poll 认领（归 worker 首轨）',
            $findTask($pa6, $t6['id']) === null);
        db()->prepare('UPDATE tbl_print_tasks SET attempts = 1 WHERE id = ?')->execute([$t6['id']]);
        $pa7 = $poll13($h13);
        chk('G13 direct 门店：attempts=1（已转 cloud）归 poll 认领（并集完备）',
            $findTask($pa7, $t6['id']) !== null);
    } catch (Throwable $eG13) {
        chk('G13 通道侧探针可用', false, $eG13->getMessage());
    } finally {
        db()->prepare('DELETE FROM tbl_print_tasks WHERE shop_code = ?')->execute([$shop13]);
        db()->prepare('DELETE FROM tbl_print_plan_items WHERE shop_code = ?')->execute([$shop13]);
        db()->prepare('DELETE FROM tbl_print_events WHERE shop_code = ?')->execute([$shop13]);
        db()->prepare('DELETE FROM tbl_shop_settings WHERE shop_code = ? AND skey IN (?, ?, ?)')
            ->execute([$shop13, 'print_mode', 'print_agent_heartbeat', 'print_poll_fallback_at']);
        db()->prepare('DELETE FROM tbl_device_binds WHERE machine_code IN (?, ?)')->execute([$mc13, $mc13b]);
        db()->prepare('DELETE FROM tbl_print_agent_heartbeat WHERE shop_code = ?')->execute([$shop13]);
        db()->prepare("DELETE FROM tbl_print_worker_heartbeat WHERE shop_code = '_global_' AND worker_id = ?")
            ->execute([$g13Hb]);
    }
    }

    /* ---------- G14 M4 加固：ack 错误状态机（C44-02 / C44-03 / C44-06 心跳源） ---------- */
    section('G14 M4 加固：ack 错误状态机（可重试退避 / 不可重试终态 / 非法 execState）');
    $uid14  = 'g14' . mt_rand(100000, 999999);
    $shop14 = 'G14S' . substr($uid14, 2);
    $mc14   = 'G14MC' . substr($uid14, 2);
    $h14    = ['X-Machine-Code' => $mc14];
    $g14Hb  = 'smoke14-' . $uid14;
    try {
        db()->prepare("INSERT INTO tbl_device_binds
            (machine_code, shop_code, terminal_no, bind_code, device_name, bound_at, status, created_at)
            VALUES (?, ?, '98', '', 'G14探针', NOW(), '正常', NOW())")->execute([$mc14, $shop14]);
        db()->prepare("INSERT INTO tbl_shop_settings (shop_code, skey, svalue, updated_at)
            VALUES (?, 'print_mode', 'cloud', NOW())")->execute([$shop14]);
        // 新鲜 worker 心跳：避免 poll 兜底规划（G14 只验证 ack 状态机）
        db()->prepare("INSERT INTO tbl_print_worker_heartbeat
            (shop_code, worker_id, last_beat_at, last_batch_no, processed_total, version)
            VALUES ('_global_', ?, NOW(), 0, 0, 'smoke-g14')")->execute([$g14Hb]);

        $one14 = function (string $sql, array $b = []) {
            $st = db()->prepare($sql); $st->execute($b); return $st->fetch(PDO::FETCH_ASSOC) ?: [];
        };
        $mk14 = function (string $tag) use ($shop14, $uid14) {
            $eid = $uid14 . '_g14' . $tag;
            db()->prepare('INSERT INTO tbl_print_tasks
                (shop_code, doc_type, ref, event_id, target_key, ticket_type, split_bucket, route,
                 printer_id, target_ip, target_port, local_name, target_agent_id, payload,
                 payload_format, payload_version, exec_state, copies, status, attempts, created_at)
                VALUES (?, \'make\', ?, ?, \'stall:1\', \'make\', \'all\', \'net\',
                        0, \'127.0.0.1\', 9100, \'\', \'\', ?, \'escpos_raw\', 1, \'none\', 1, \'pending\', 0, NOW())')
                ->execute([$shop14, 'G14-' . $tag, $eid, base64_encode("\x1b@G14\x1bd\x03")]);
            return (int)db()->lastInsertId();
        };
        $poll14 = function () use ($h14) {
            return req('tblgoods/print-task-poll', ['max' => 10], $h14);
        };
        $ack14 = function (array $items) use ($h14) {
            return req('tblgoods/print-task-ack', ['device' => 'G14', 'results' => $items, 'probe' => []], $h14);
        };
        $find14 = function (array $r, int $id): ?array {
            foreach ((array)($r['body']['data']['tasks'] ?? []) as $t) {
                if ((int)($t['id'] ?? 0) === $id) return $t;
            }
            return null;
        };

        /* --- 14-1 poll 写逐机心跳（C44-06 数据源） --- */
        $t14a = $mk14('a');
        $poll14();
        $hb14 = $one14('SELECT * FROM tbl_print_agent_heartbeat WHERE shop_code = ? AND machine_code = ?',
            [$shop14, $mc14]);
        chk('G14 poll 写逐机心跳（C44-06 离线判定数据源）',
            !empty($hb14) && strtotime((string)$hb14['last_beat_at']) > time() - 10,
            json_encode($hb14, JSON_UNESCAPED_UNICODE));

        /* --- 14-2 可重试失败：pending + exec_state 复位 none + next_try_at 退避（C44-02） --- */
        $ak14a = $ack14([['id' => $t14a, 'ok' => false, 'execState' => 'failed',
            'errorCode' => 'E_NET_UNREACHABLE', 'error' => '连接被拒绝（零字节）']]);
        $r14a = $one14('SELECT * FROM tbl_print_tasks WHERE id = ?', [$t14a]);
        chk('G14 可重试失败 → pending + exec_state=none（C44-02 复位）',
            $ak14a['body']['success'] === true && $r14a['status'] === 'pending'
            && $r14a['exec_state'] === 'none' && $r14a['claimed_by'] === '',
            "status={$r14a['status']} exec={$r14a['exec_state']}");
        chk('G14 可重试失败写 next_try_at 退避（10/30/90s）',
            !empty($r14a['next_try_at']) && strtotime((string)$r14a['next_try_at']) > time(),
            (string)$r14a['next_try_at']);

        /* --- 14-3 退避到期重新下发（attempts 递增） --- */
        db()->prepare('UPDATE tbl_print_tasks SET next_try_at = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE id = ?')
            ->execute([$t14a]);
        $p14b = $poll14();
        $it14b = $find14($p14b, $t14a);
        chk('G14 退避到期后重新下发且 attempts=2',
            $it14b !== null && (int)($one14('SELECT attempts FROM tbl_print_tasks WHERE id = ?', [$t14a])['attempts']) === 2,
            json_encode($it14b, JSON_UNESCAPED_UNICODE));

        /* --- 14-4 端到端：确定失败 → 重试 → 成功出纸 --- */
        $ak14b = $ack14([['id' => $t14a, 'ok' => true, 'execState' => 'done', 'error' => '']]);
        $r14b = $one14('SELECT * FROM tbl_print_tasks WHERE id = ?', [$t14a]);
        chk('G14 重试后成功 → done + exec_state=done（端到端闭环）',
            $ak14b['body']['success'] === true && $r14b['status'] === 'done'
            && $r14b['exec_state'] === 'done' && !empty($r14b['done_at']),
            "status={$r14b['status']} exec={$r14b['exec_state']}");

        /* --- 14-5 不可重试错误码：直接 failed 终态，不写 next_try_at（C44-03） --- */
        $t14c = $mk14('c');
        $poll14();
        $ack14([['id' => $t14c, 'ok' => false, 'execState' => 'failed',
            'errorCode' => 'E_PAYLOAD_VERSION', 'error' => 'payloadVersion=2 不支持']]);
        $r14c = $one14('SELECT * FROM tbl_print_tasks WHERE id = ?', [$t14c]);
        chk('G14 E_PAYLOAD_VERSION → 直接 failed（不进入 10/30/90 退避）',
            $r14c['status'] === 'failed' && $r14c['exec_state'] === 'failed'
            && $r14c['next_try_at'] === null && (int)$r14c['attempts'] === 1,
            "status={$r14c['status']} attempts={$r14c['attempts']} next={$r14c['next_try_at']}");

        /* --- 14-6 不可重试码大小写不敏感（printer_missing / E_LOCAL_NO_PRINTER） --- */
        $t14d = $mk14('d');
        $poll14();
        $ack14([['id' => $t14d, 'ok' => false, 'execState' => 'failed',
            'errorCode' => 'printer_missing', 'error' => '打印机不可用']]);
        $r14d = $one14('SELECT * FROM tbl_print_tasks WHERE id = ?', [$t14d]);
        chk('G14 printer_missing（小写）同样直接 failed',
            $r14d['status'] === 'failed' && $r14d['next_try_at'] === null,
            "status={$r14d['status']} next={$r14d['next_try_at']}");
        $t14e = $mk14('e');
        $poll14();
        $ack14([['id' => $t14e, 'ok' => false, 'execState' => 'failed',
            'errorCode' => 'E_LOCAL_NO_PRINTER', 'error' => '缺 localName']]);
        $r14e = $one14('SELECT * FROM tbl_print_tasks WHERE id = ?', [$t14e]);
        chk('G14 E_LOCAL_NO_PRINTER 直接 failed', $r14e['status'] === 'failed', $r14e['status']);

        /* --- 14-7 非法 execState：HTTP 400 且整批不落库（状态不变） --- */
        $t14f = $mk14('f');
        $t14g = $mk14('g');
        $poll14();
        $bad = $ack14([
            ['id' => $t14f, 'ok' => true, 'execState' => 'done', 'error' => ''],
            ['id' => $t14g, 'ok' => false, 'execState' => 'printing', 'error' => '非法状态'],
        ]);
        $r14f = $one14('SELECT status FROM tbl_print_tasks WHERE id = ?', [$t14f]);
        $r14g = $one14('SELECT status FROM tbl_print_tasks WHERE id = ?', [$t14g]);
        chk('G14 非法 execState → HTTP 400 E_PARAM_INVALID',
            $bad['status'] === 400 && ($bad['body']['code'] ?? '') === 'E_PARAM_INVALID',
            json_encode($bad['body'], JSON_UNESCAPED_UNICODE));
        chk('G14 非法 execState 整批不落库（同批合法项也未生效）',
            $r14f['status'] === 'claimed' && $r14g['status'] === 'claimed',
            "f={$r14f['status']} g={$r14g['status']}");
    } catch (Throwable $eG14) {
        chk('G14 ack 状态机探针可用', false, $eG14->getMessage());
    } finally {
        db()->prepare('DELETE FROM tbl_print_tasks WHERE shop_code = ?')->execute([$shop14]);
        db()->prepare('DELETE FROM tbl_print_plan_items WHERE shop_code = ?')->execute([$shop14]);
        db()->prepare('DELETE FROM tbl_print_events WHERE shop_code = ?')->execute([$shop14]);
        db()->prepare('DELETE FROM tbl_shop_settings WHERE shop_code = ?')->execute([$shop14]);
        db()->prepare('DELETE FROM tbl_device_binds WHERE machine_code = ?')->execute([$mc14]);
        db()->prepare('DELETE FROM tbl_print_agent_heartbeat WHERE shop_code = ?')->execute([$shop14]);
        db()->prepare("DELETE FROM tbl_print_worker_heartbeat WHERE shop_code = '_global_' AND worker_id = ?")
            ->execute([$g14Hb]);
    }


    /* ---------- G15 M4 通道侧：heartbeat-only 与领取解耦（C47-02） ---------- */
    section('G15 heartbeat-only 心跳解耦（C47-02）与离线回收边界');
    $g15Ready = is_file(__DIR__ . '/../print/OfflineTaskRecovery.php')
        && (bool)db()->query("SHOW COLUMNS FROM tbl_print_tasks LIKE 'exec_state'")->fetchColumn();
    if (!$g15Ready) {
        echo "  [SKIP] G15：离线回收组件或任务表 M1 列不齐，跳过\n";
    } else {
    require_once __DIR__ . '/../print/OfflineTaskRecovery.php';
    $uid15  = 'g15' . mt_rand(100000, 999999);
    $shop15 = 'G15S' . substr($uid15, 3);
    $mc15   = 'G15MC' . substr($uid15, 3);
    $h15    = ['X-Machine-Code' => $mc15];
    $g15Hb  = 'smoke15-' . $uid15;
    try {
        db()->prepare("INSERT INTO tbl_device_binds
            (machine_code, shop_code, terminal_no, bind_code, device_name, bound_at, status, created_at)
            VALUES (?, ?, '97', '', 'G15探针', NOW(), '正常', NOW())")->execute([$mc15, $shop15]);
        db()->prepare("INSERT INTO tbl_shop_settings (shop_code, skey, svalue, updated_at)
            VALUES (?, 'print_mode', 'cloud', NOW())")->execute([$shop15]);
        // 新鲜 worker 心跳：让 poll 的兜底消费不触发（本组只验证心跳与离线判定）
        db()->prepare("INSERT INTO tbl_print_worker_heartbeat
            (shop_code, worker_id, last_beat_at, last_batch_no, processed_total, version)
            VALUES ('_global_', ?, NOW(), 0, 0, 'smoke-g15')")->execute([$g15Hb]);

        $one15 = function (string $sql, array $b = []) {
            $st = db()->prepare($sql); $st->execute($b); return $st->fetch(PDO::FETCH_ASSOC) ?: [];
        };
        $cnt15 = function (string $sql, array $b = []) {
            $st = db()->prepare($sql); $st->execute($b); return (int)$st->fetchColumn();
        };
        /** 造任务；$claimMinAgo>0 时直接造「已认领 N 分钟前」的 intent 行 */
        $mk15 = function (string $tag, int $claimMinAgo = 0) use ($shop15, $uid15, $mc15) {
            $eid = $uid15 . '_' . $tag;
            $claimed = $claimMinAgo > 0;
            db()->prepare('INSERT INTO tbl_print_tasks
                (shop_code, doc_type, ref, event_id, target_key, ticket_type, split_bucket, route,
                 printer_id, target_ip, target_port, local_name, target_agent_id, payload,
                 payload_format, payload_version, exec_state, copies, status, attempts,
                 claimed_by, claimed_at, created_at)
                VALUES (?, \'make\', ?, ?, \'stall:1\', \'make\', \'all\', \'net\',
                        0, \'127.0.0.1\', 9100, \'\', \'\', ?, \'escpos_raw\', 1,
                        ?, 1, ?, ?, ?, ?, NOW())')
                ->execute([$shop15, 'G15-' . $tag, $eid,
                    base64_encode("\x1b@G15-" . $tag . "\x1bd\x03"),
                    $claimed ? 'intent' : 'none',
                    $claimed ? 'claimed' : 'pending',
                    $claimed ? 1 : 0,
                    $claimed ? $mc15 : '',
                    $claimed ? date('Y-m-d H:i:s', time() - $claimMinAgo * 60) : null]);
            return (int)db()->lastInsertId();
        };
        $hb15 = function () use ($shop15, $mc15, $h15) {
            return req('tblgoods/print-task-heartbeat', ['device' => $mc15], $h15);
        };

        // 先清一次历史遗留的「超 1h 未 ack」claimed 行，避免它们干扰后续统计
        try { (new \app\print\OfflineTaskRecovery())->recover(db(), 500); } catch (Throwable $eSkip) { }

        /* --- 15-1 heartbeat-only：只刷心跳，不认领任务 --- */
        $t15p = $mk15('p');
        $r15hb = $hb15();
        chk('G15 heartbeat 接口返回 success + serverTime',
            $r15hb['status'] === 200 && ($r15hb['body']['success'] ?? false) === true
            && !empty($r15hb['body']['data']['serverTime']),
            json_encode($r15hb['body'], JSON_UNESCAPED_UNICODE));
        $hb15row = $one15('SELECT * FROM tbl_print_agent_heartbeat WHERE shop_code = ? AND machine_code = ?',
            [$shop15, $mc15]);
        chk('G15 heartbeat 写入逐机心跳（离线判定数据源）',
            !empty($hb15row) && strtotime((string)$hb15row['last_beat_at']) > time() - 10,
            json_encode($hb15row, JSON_UNESCAPED_UNICODE));
        $rowP15 = $one15('SELECT status, attempts, claimed_by FROM tbl_print_tasks WHERE id = ?', [$t15p]);
        chk('G15 heartbeat 不认领任务（仍 pending、attempts=0、claimed_by 空）',
            $rowP15['status'] === 'pending' && (int)$rowP15['attempts'] === 0
            && (string)$rowP15['claimed_by'] === '',
            json_encode($rowP15, JSON_UNESCAPED_UNICODE));
        chk('G15 heartbeat 不触发规划（本店没有 print_plan_items）',
            $cnt15('SELECT COUNT(*) FROM tbl_print_plan_items WHERE shop_code = ?', [$shop15]) === 0);
        chk('G15 heartbeat 只写逐机表（不写门店级单值 print_agent_heartbeat）',
            $cnt15("SELECT COUNT(*) FROM tbl_shop_settings WHERE shop_code = ? AND skey = 'print_agent_heartbeat'",
                [$shop15]) === 0);

        /* --- 15-2 暂停领取 >1h：心跳保鲜 → 不触发 E_AGENT_OFFLINE；恢复后 done ack 正常落库 --- */
        $t15long = $mk15('l', 120);   // 已认领 2 小时、exec_state=intent（模拟「已出纸但 ack 未上送」）
        $hb15();
        $rec15 = (new \app\print\OfflineTaskRecovery())->recover(db(), 500);
        $rowL15 = $one15('SELECT * FROM tbl_print_tasks WHERE id = ?', [$t15long]);
        chk('G15 暂停 >1h 但心跳保鲜 → 不被判 E_AGENT_OFFLINE（任务仍 claimed/intent）',
            $rowL15['status'] === 'claimed' && $rowL15['exec_state'] === 'intent'
            && (string)$rowL15['last_error'] === '',
            json_encode(['status' => $rowL15['status'], 'exec' => $rowL15['exec_state'],
                'err' => $rowL15['last_error'], 'recovered' => $rec15['recovered'] ?? -1], JSON_UNESCAPED_UNICODE));
        $ak15 = req('tblgoods/print-task-ack',
            ['device' => $mc15, 'results' => [['id' => $t15long, 'ok' => true, 'execState' => 'done', 'error' => '']],
             'probe' => []], $h15);
        $rowL15b = $one15('SELECT * FROM tbl_print_tasks WHERE id = ?', [$t15long]);
        chk('G15 恢复后 done ack 正常落库（status=done + exec_state=done）',
            $ak15['body']['success'] === true && $rowL15b['status'] === 'done'
            && $rowL15b['exec_state'] === 'done' && !empty($rowL15b['done_at']),
            json_encode(['status' => $rowL15b['status'], 'exec' => $rowL15b['exec_state']], JSON_UNESCAPED_UNICODE));

        /* --- 15-3 反证：心跳缺失 >10min 且认领 >1h 才回收（证明 15-2 不是因为条件不成立） --- */
        $t15dead = $mk15('d', 120);
        db()->prepare('DELETE FROM tbl_print_agent_heartbeat WHERE shop_code = ? AND machine_code = ?')
            ->execute([$shop15, $mc15]);
        $rec15b = (new \app\print\OfflineTaskRecovery())->recover(db(), 500);
        $rowD15 = $one15('SELECT * FROM tbl_print_tasks WHERE id = ?', [$t15dead]);
        chk('G15 反证：心跳缺失 >10min + 认领 >1h → 才判 uncertain（E_AGENT_OFFLINE）',
            $rowD15['status'] === 'uncertain'
            && strpos((string)$rowD15['last_error'], 'error_code:E_AGENT_OFFLINE|') === 0,
            json_encode(['status' => $rowD15['status'], 'err' => $rowD15['last_error'],
                'recovered' => $rec15b['recovered'] ?? -1], JSON_UNESCAPED_UNICODE));
        /* --- 15-4 poll → 兜底改走受控子进程（C47-03 端到端：Web 请求里也能 spawn/kill） --- */
        // 造一条本店事件 + 一台网口打印机（否则规划会 skipped）
        db()->prepare("INSERT INTO tbl_printers
            (shop_code, name, type, connection, address, local_name, enabled, status, created_at)
            VALUES (?, ?, '厨打机', '网口', '127.0.0.1:9100', '', 1, '在线', NOW())")
            ->execute([$shop15, 'G15-PRN-' . $uid15]);
        $ev15 = $uid15 . '_ev';
        $payload15 = json_encode([
            'requestId' => $ev15, 'shopCode' => $shop15, 'eventType' => 'make',
            'sourceCode' => 'kds', 'device' => 'G15探针',
            'bizRef' => ['bizType' => 'order', 'bizNo' => 'G15-' . $ev15, 'orderId' => 0, 'tableNo' => 'T01'],
            'lines' => [['productId' => 90001, 'name' => 'G15菜', 'qty' => 1, 'price' => 5.0]],
            'operatorName' => 'G15', 'occurredAt' => date('Y-m-d H:i:s'),
        ], JSON_UNESCAPED_UNICODE);
        db()->prepare('INSERT INTO tbl_print_events
            (shop_code, request_id, event_id, event_type, source_code, device, biz_type, biz_no,
             order_id, payload, payload_hash, plan_status, plan_attempts, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, \'pending\', 0, NOW())')
            ->execute([$shop15, $ev15, $ev15, 'make', 'kds', 'G15探针', 'order', 'G15-' . $ev15,
                $payload15, hash('sha256', $payload15)]);

        // 让 worker 心跳过期（兜底触发条件），poll 一次 → 应 spawn 子进程规划并在 ≤2s 返回
        // （C48-05：慢阻塞注入（PRINT_FALLBACK_TEST_PHP_SLEEP_MS）时断言语义切换：
        //   「准时返回 + 子进程被终止（无新任务）」，不强迫慢进程完成规划——§75.3.5）
        $slowInjected = getenv('PRINT_FALLBACK_TEST_PHP_SLEEP_MS') !== false;
        db()->exec("DELETE FROM tbl_print_worker_heartbeat WHERE shop_code = '_global_'");
        $tPoll15 = microtime(true);
        $poll15 = req('tblgoods/print-task-poll', ['max' => 10], $h15);
        $poll15Ms = (int)round((microtime(true) - $tPoll15) * 1000);
        echo "  [INFO] G15-4 完整 HTTP 慢路径实测 wall={$poll15Ms}ms（注入=" . ($slowInjected ? 'on' : 'off') . "）\n";
        chk('G15 poll 兜底端到端 ≤ 2000ms（完整 HTTP 慢路径，受控子进程 + 到点 kill）',
            $poll15['status'] === 200 && $poll15Ms <= 2000, $poll15Ms . 'ms');
        if ($slowInjected) {
            chk('G15 poll 兜底（慢注入 3s）：准时返回且子进程被终止（本店无新任务）',
                $cnt15('SELECT COUNT(*) FROM tbl_print_tasks WHERE shop_code = ? AND event_id = ?',
                    [$shop15, $ev15]) === 0,
                'tasks=' . $cnt15('SELECT COUNT(*) FROM tbl_print_tasks WHERE shop_code = ? AND event_id = ?',
                    [$shop15, $ev15]));
        } else {
            chk('G15 poll 兜底真的规划了本店事件（子进程确实干活）',
                $cnt15('SELECT COUNT(*) FROM tbl_print_tasks WHERE shop_code = ? AND event_id = ?',
                    [$shop15, $ev15]) >= 1,
                'tasks=' . $cnt15('SELECT COUNT(*) FROM tbl_print_tasks WHERE shop_code = ? AND event_id = ?',
                    [$shop15, $ev15]));
        }
        // 恢复 worker 心跳（后续组依赖它判健康）
        db()->prepare("INSERT INTO tbl_print_worker_heartbeat
            (shop_code, worker_id, last_beat_at, last_batch_no, processed_total, version)
            VALUES ('_global_', ?, NOW(), 0, 0, 'smoke-g15')")->execute([$g15Hb]);

    } catch (Throwable $eG15) {
        chk('G15 heartbeat 解耦探针可用', false, $eG15->getMessage());
    } finally {
        db()->prepare('DELETE FROM tbl_print_tasks WHERE shop_code = ?')->execute([$shop15]);
        db()->prepare('DELETE FROM tbl_print_plan_items WHERE shop_code = ?')->execute([$shop15]);
        db()->prepare('DELETE FROM tbl_print_events WHERE shop_code = ?')->execute([$shop15]);
        db()->prepare('DELETE FROM tbl_shop_settings WHERE shop_code = ?')->execute([$shop15]);
        db()->prepare('DELETE FROM tbl_device_binds WHERE machine_code = ?')->execute([$mc15]);
        db()->prepare('DELETE FROM tbl_print_agent_heartbeat WHERE shop_code = ?')->execute([$shop15]);
        db()->prepare("DELETE FROM tbl_print_worker_heartbeat WHERE shop_code = '_global_' AND worker_id = ?")
            ->execute([$g15Hb]);
    }
    }

} catch (Throwable $e) {
    $FAIL++;
    $FAILNAMES[] = '脚本异常';
    echo "\n[FAIL] 脚本异常中断：" . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n";
}

/* ============================================================
 * 汇总（C41-03/§49.4-2：后端清理失败必须让测试失败，不能只打印）
 * ========================================================== */

// 正常结束路径：主流程显式清理后端并计入 FAIL/退出码（异常退出路径由 shutdown 兜底清理）
$backendCleanupOk = cleanupBackend();
if ($SMOKE_PORT > 0) {
    if ($backendCleanupOk) {
        echo "\n后端进程清理：OK（端口 {$SMOKE_PORT} 已释放，无残留监听）\n";
    } else {
        $FAIL++;
        $FAILNAMES[] = '后端进程清理失败（端口 ' . $SMOKE_PORT . ' 残留监听，请 netstat -ano | findstr ' . $SMOKE_PORT . ' 手工排查）';
        echo "\n后端进程清理：失败！端口 {$SMOKE_PORT} 仍有进程监听 —— 计入 FAIL，测试不得以 PASS 收尾\n";
    }
} else {
    echo "\n后端进程清理：复用外部后端（SMOKE_BASE/8081），本脚本未拉起进程，无清理动作\n";
}

$secs = round(microtime(true) - $t0, 1);
echo "\n===== 结果：PASS={$PASS}  FAIL={$FAIL}  耗时 {$secs}s =====\n";
if ($moneySkipped) echo "（金额主链路本轮 SKIP，未验证资金路径）\n";
if ($FAILNAMES) {
    echo "失败断言：\n";
    foreach ($FAILNAMES as $n) echo '  - ' . $n . "\n";
}
exit($FAIL > 0 ? 1 : 0);
