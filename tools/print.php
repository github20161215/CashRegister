<?php
/**
 * 网络小票打印机命令行工具（RAW / TCP 9100，ESC/POS）
 *
 * 用法：
 *   php tools/print.php "标题" "内容"
 *   php tools/print.php "标题" "第一行\n第二行"
 *   php tools/print.php "标题"              # 只打标题
 *   echo "多行内容" | php tools/print.php "标题" -    # 内容为 - 时读标准输入
 *
 * 可选参数（放在标题前）：
 *   --ip=192.168.1.143:9100   指定打印机（默认读 tbl_printers 的默认网口机）
 *   --cols=48                 每行半角字符数（80mm 纸=48，58mm 纸=32）
 *   --no-cut                  打完不切纸
 *   --dry                     只打印指令预览，不真的发到打印机
 *
 * 示例：
 *   C:\php83\php.exe tools\print.php "后厨通知" "今日 18:00 开始接单"
 *   C:\php83\php.exe tools\print.php --ip=192.168.1.143:9100 "测试页" "打印机连通正常"
 */

const NET_IP   = '192.168.1.143';   // 兜底默认（与后端 NET_PRINTER_DEFAULT_IP 一致）
const NET_PORT = 9100;

// ---------- 参数解析 ----------
$argvList = array_slice($argv, 1);
$opts = ['ip' => '', 'cols' => 48, 'cut' => true, 'dry' => false];
$positional = [];

foreach ($argvList as $a) {
    if (preg_match('/^--ip=(.+)$/', $a, $m))        { $opts['ip'] = trim($m[1]); }
    elseif (preg_match('/^--cols=(\d+)$/', $a, $m)) { $opts['cols'] = max(16, (int)$m[1]); }
    elseif ($a === '--no-cut')                      { $opts['cut'] = false; }
    elseif ($a === '--dry')                         { $opts['dry'] = true; }
    elseif ($a === '-h' || $a === '--help')         { usage(); exit(0); }
    else                                            { $positional[] = $a; }
}

$title = isset($positional[0]) ? toUtf8($positional[0]) : '';
$body  = isset($positional[1]) ? toUtf8($positional[1]) : '';

// 内容为 "-" 时从标准输入读取（显式，避免无内容时阻塞）
if ($body === '-' && defined('STDIN')) {
    $stdin = stream_get_contents(STDIN);
    $body = ($stdin === false) ? '' : toUtf8(rtrim($stdin, "\r\n"));
}

if ($title === '' && $body === '') { usage(); exit(1); }

// ---------- 解析打印机地址 ----------
[$ip, $port, $printerName] = resolvePrinter($opts['ip']);

// ---------- 组装 ESC/POS ----------
$bytes = "\x1b\x40";        // 初始化
$bytes .= "\x1c\x26";       // 进入中文模式

if ($title !== '') {
    foreach (splitLines($title) as $tl) {
        $w = width($tl);
        // 标题 ≤12 个中文时用倍宽倍高，否则普通字号（避免溢出纸宽）
        $big = ($w * 2 <= $opts['cols']);
        if ($big) $bytes .= "\x1d\x21\x11";
        $bytes .= "\x1b\x61\x01" . gb($tl) . "\n";
        if ($big) $bytes .= "\x1d\x21\x00";
    }
    $bytes .= "\x1b\x61\x00";                        // 恢复左对齐
    $bytes .= str_repeat('-', (int)($opts['cols'] / 2)) . "\n";   // 分隔线
}

if ($body !== '') {
    foreach (splitLines($body) as $line) {
        foreach (wrapByWidth($line, $opts['cols']) as $seg) {
            $bytes .= gb($seg) . "\n";
        }
    }
}

$bytes .= "\n\n\n";                                  // 走纸
if ($opts['cut']) $bytes .= "\x1d\x56\x42\x00";      // 部分切纸

// ---------- 输出 / 发送 ----------
echo "打印机 : {$printerName}  ({$ip}:{$port})\n";
echo "标题   : " . ($title !== '' ? $title : '(无)') . "\n";
echo "内容   : " . str_replace("\n", ' / ', $body) . "\n";
echo "指令   : " . strlen($bytes) . " 字节" . ($opts['cut'] ? '（含切纸）' : '') . "\n";

if ($opts['dry']) { echo "[dry] 仅预览，未发送。\n"; exit(0); }

$fp = @fsockopen($ip, $port, $errno, $errstr, 3);
if (!$fp) {
    fwrite(STDERR, "✗ 连接打印机失败：{$ip}:{$port} " . ($errstr !== '' ? $errstr : '网络不可达') . "\n");
    exit(2);
}
stream_set_timeout($fp, 5);
$written = @fwrite($fp, $bytes);
fclose($fp);

if ($written === false || $written < strlen($bytes)) {
    fwrite(STDERR, "✗ 发送不完整（已发 " . (int)$written . "/" . strlen($bytes) . " 字节）\n");
    exit(3);
}
echo "✓ 已发送，请查看出纸。\n";

// ================= 辅助函数 =================

function usage()
{
    echo <<<'TXT'
网络小票打印机命令行工具

用法：
  php print.php "标题" "内容"
  php print.php "标题" "第一行\n第二行"
  php print.php "标题"                    只打标题
  echo "内容" | php print.php "标题" -    内容为 - 时读标准输入

可选：
  --ip=IP:端口    指定打印机（默认取 tbl_printers 里的默认网口机）
  --cols=N        每行半角字符数（80mm=48，58mm=32）
  --no-cut        不切纸
  --dry           只预览指令，不发送

示例：
  php print.php "后厨通知" "今日 18:00 开始接单"
  php print.php --ip=192.168.1.143:9100 "测试页" "连通正常"

TXT;
}

/** 命令行参数可能是 GBK（Windows ANSI），统一转 UTF-8 */
function toUtf8($s)
{
    $s = (string)$s;
    if ($s === '') return '';
    if (mb_check_encoding($s, 'UTF-8')) return $s;
    $t = @mb_convert_encoding($s, 'UTF-8', 'GB18030');
    return $t === false ? $s : $t;
}

/** UTF-8 → GB18030（小票机中文编码） */
function gb($text)
{
    $text = (string)$text;
    $s = @iconv('UTF-8', 'GB18030//IGNORE', $text);
    if ($s === false) $s = @mb_convert_encoding($text, 'GB18030', 'UTF-8');
    return ($s === false || $s === null) ? $text : $s;
}

/** 显示宽度：中文/全角 = 2，其余 = 1 */
function width($text)
{
    return mb_strwidth((string)$text, 'UTF-8');
}

/** 把字面量 \n 和真实换行统一拆成行数组 */
function splitLines($text)
{
    $text = str_replace(["\r\n", "\r", '\\n'], "\n", (string)$text);
    return explode("\n", $text);
}

/** 按显示宽度折行（中文占 2 列） */
function wrapByWidth($text, $cols)
{
    $text = (string)$text;
    if (trim($text) === '') return [''];
    $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
    if (!$chars) return [''];
    $out = '';
    $w = 0;
    $lines = [];
    foreach ($chars as $ch) {
        $cw = mb_strwidth($ch, 'UTF-8');
        if ($w + $cw > $cols && $w > 0) { $lines[] = $out; $out = ''; $w = 0; }
        $out .= $ch;
        $w += $cw;
    }
    if ($out !== '') $lines[] = $out;
    return $lines;
}

/**
 * 解析打印机地址
 * 优先 --ip 参数，其次读数据库 tbl_printers 里 enabled=1 且网口的默认机
 * 返回 [$ip, $port, $名称]
 */
function resolvePrinter($ipOpt)
{
    if ($ipOpt !== '') {
        [$ip, $port] = parseAddr($ipOpt);
        return [$ip, $port, '指定打印机'];
    }

    try {
        $pdo = new PDO('mysql:host=127.0.0.1;port=3306;dbname=CashRegister;charset=utf8mb4',
            getenv('DB_USER') ?: 'wsluser', getenv('DB_PASS') ?: 'wsluser', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 2,
        ]);
        $rows = $pdo->query("SELECT name, connection, address, is_default FROM tbl_printers
                              WHERE enabled = 1 AND address IS NOT NULL AND address <> ''
                              ORDER BY is_default DESC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $addr = parseAddr($r['address']);
            if (!$addr) continue;                                  // 蓝牙/USB 跳过
            if (!in_array($r['connection'], ['网口', '网络', '以太网', 'LAN', 'TCP'], true)) continue;
            return [$addr[0], $addr[1], (string)$r['name']];
        }
    } catch (Throwable $e) {
        // 读库失败就用兜底地址
    }

    return [NET_IP, NET_PORT, 'XP-80TS（默认兜底）'];
}

/** "192.168.1.143:9100" / "192.168.1.143" / "tcp://ip:port" → [ip, port] */
function parseAddr($address, $defaultPort = NET_PORT)
{
    $s = trim((string)$address);
    if ($s === '') return null;
    $s = (string)preg_replace('#^[a-zA-Z][a-zA-Z0-9+.\-]*://#', '', $s);
    if (strpos($s, ':') !== false) {
        [$ip, $p] = explode(':', $s, 2);
        $ip = trim($ip);
        $port = (int)$p;
    } else {
        $ip = $s;
        $port = $defaultPort;
    }
    if (!filter_var($ip, FILTER_VALIDATE_IP)) return null;
    if ($port < 1 || $port > 65535) $port = $defaultPort;
    return [$ip, $port];
}
