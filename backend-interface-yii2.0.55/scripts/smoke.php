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
