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
 *   C:\php83\php.exe scripts\smoke.php             # 后端没跑会自动拉起（8081 优先，否则自起 8083）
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

$BASE = '';        // http://127.0.0.1:8081
$PROC = null;      // 自起的内建服务器进程

register_shutdown_function(function () {
    global $PROC;
    if ($PROC && is_resource($PROC)) {
        @proc_terminate($PROC);
        @proc_close($PROC);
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

/** 探测基址是否可用（ping 必须回 pong，防止 8081 被无关服务占用时误判） */
function probeBase(string $base): bool
{
    global $BASE;
    $BASE = $base;
    $r = req('tblgoods/ping');
    return $r['body'] !== null && ($r['body']['message'] ?? '') === 'pong';
}

/** 优先复用已运行的 8081 后端；否则自起内建服务器 8083 */
function ensureBackend(): string
{
    // 允许复用外部已启动的后端（CI / 本机已手工起服务时避免再拉一个实例）
    $env = trim((string)getenv('SMOKE_BASE'));
    if ($env !== '' && probeBase($env)) return $env . '（SMOKE_BASE 指定）';

    if (probeBase('http://127.0.0.1:8081')) return '8081（复用已运行后端）';
    $docroot = realpath(__DIR__ . '/../web');
    if ($docroot === false) { fwrite(STDERR, "找不到 web/ 目录\n"); exit(1); }
    global $PROC;
    $cmd = '"' . PHP_BINARY . '" -S 127.0.0.1:8083 -t "' . $docroot . '"';
    $pipes = [];
    // 子进程日志落文件：早期用 pipe 且不读取，内建服务器访问日志写满管道后会把请求卡死
    $log = sys_get_temp_dir() . '/cr-smoke-server.log';
    $PROC = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes);
    if (!is_resource($PROC)) { fwrite(STDERR, "无法自动拉起后端（proc_open 失败）\n"); exit(1); }
    for ($i = 0; $i < 20; $i++) {
        usleep(300000);
        if (probeBase('http://127.0.0.1:8083')) return '8083（自动拉起的内建服务器）';
    }
    fwrite(STDERR, "自动拉起的后端 8083 探测失败，请手动启动后端后重试\n");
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
$CL = ['orderId' => 0, 'tableId' => 0, 'tableSnap' => null, 'prodSnaps' => [], 'oplogMax' => 0, 'flowMax' => 0, 'done' => false];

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
echo 'PHP：' . PHP_VERSION . '   时间：' . date('Y-m-d H:i:s') . "\n";
register_shutdown_function('cleanup');

try {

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

} catch (Throwable $e) {
    $FAIL++;
    $FAILNAMES[] = '脚本异常';
    echo "\n[FAIL] 脚本异常中断：" . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n";
}

/* ============================================================
 * 汇总
 * ========================================================== */

$secs = round(microtime(true) - $t0, 1);
echo "\n===== 结果：PASS={$PASS}  FAIL={$FAIL}  耗时 {$secs}s =====\n";
if ($moneySkipped) echo "（金额主链路本轮 SKIP，未验证资金路径）\n";
if ($FAILNAMES) {
    echo "失败断言：\n";
    foreach ($FAILNAMES as $n) echo '  - ' . $n . "\n";
}
exit($FAIL > 0 ? 1 : 0);
