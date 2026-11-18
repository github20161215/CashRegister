<?php

declare(strict_types=1);

/**
 * 点餐宝/收银端登录门店作用域回归测试（隔离库，不触碰业务库）。
 *
 * 覆盖：
 *   1. 唯一门店、无令牌、无机器码：名册与登录命中同一门店；
 *   2. 同一工号存在多个门店：只命中解析出的门店，不串店；
 *   3. 机器码绑定优先于“唯一门店”/多门店回退；
 *   4. 多门店且无令牌、无绑定：拒绝登录、名册为空，不执行无作用域查询；
 *   5. 原有密码、停用、连续失败锁定、成功签发令牌逻辑保持。
 *
 * 用法：
 *   M1_TEST_USER=wsluser M1_TEST_PASS=wsluser php tools/login-shop-scope-tests.php
 */

$root = dirname(__DIR__);
$dsnBase = getenv('M1_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('M1_TEST_USER') ?: '';
$pass = getenv('M1_TEST_PASS') ?: '';
if ($user === '') {
    fwrite(STDERR, "M1_TEST_USER is required\n");
    exit(2);
}

const TEST_DB = 'cashreg_login_scope_test';
const SHOP_PRIMARY = 'SH-0001';
const SHOP_SECONDARY = 'SH-0002';
const MACHINE = 'SCOPETEST01';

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

function pdoBase(string $dsnBase, string $user, string $pass, string $db = ''): PDO
{
    return new PDO($dsnBase . ($db !== '' ? ';dbname=' . $db : ''), $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
        PDO::ATTR_EMULATE_PREPARES => true,
    ]);
}

/** 引号感知拆分 SQL：单引号字符串内的 ; 不切分，忽略 -- 注释行。 */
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

function dbScalar(PDO $pdo, string $sql, array $params = [])
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchColumn();
}

function addShop(PDO $pdo, string $shopCode, string $name): void
{
    $pdo->prepare(
        'INSERT INTO tbl_sys_shop_info(shop_name,shop_code,business_type,business_hours)
         VALUES(:name,:code,\'中餐\',\'00:00-23:59\')'
    )->execute([':name' => $name, ':code' => $shopCode]);
}

function addCashier(
    PDO $pdo,
    string $employeeNo,
    string $name,
    string $password,
    string $role,
    string $shopCode,
    string $status = '正常'
): int {
    $pdo->prepare(
        'INSERT INTO tbl_cashiers
         (employee_no,name,password_hash,role,shop_code,status,created_at)
         VALUES(:no,:name,:hash,:role,:shop,:status,NOW())'
    )->execute([
        ':no' => $employeeNo,
        ':name' => $name,
        ':hash' => password_hash($password, PASSWORD_DEFAULT),
        ':role' => $role,
        ':shop' => $shopCode,
        ':status' => $status,
    ]);
    return (int)$pdo->lastInsertId();
}

// ---------- 隔离库 ----------
$base = pdoBase($dsnBase, $user, $pass);
$base->exec('DROP DATABASE IF EXISTS `' . TEST_DB . '`');
$base->exec('CREATE DATABASE `' . TEST_DB . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci');
$pdo = pdoBase($dsnBase, $user, $pass, TEST_DB);
runFile($pdo, TEST_DB, $root . '/db/schema.sql');
// 本用例需要模拟“旧库/历史数据允许跨店同工号”的场景；只改隔离测试库，
// 不改产品 schema 与迁移。
try {
    $pdo->exec('ALTER TABLE tbl_cashiers DROP INDEX uk_employee_no');
} catch (Throwable $e) {
    // 索引不存在时忽略。
}

// ---------- Yii 启动 ----------
defined('YII_DEBUG') or define('YII_DEBUG', false);
defined('YII_ENV') or define('YII_ENV', 'test');
require $root . '/backend-interface-yii2.0.55/vendor/autoload.php';
require $root . '/backend-interface-yii2.0.55/vendor/yiisoft/yii2/Yii.php';
$config = require $root . '/backend-interface-yii2.0.55/config/web.php';
$config['components']['db'] = [
    'class' => \yii\db\Connection::class,
    'dsn' => $dsnBase . ';dbname=' . TEST_DB,
    'username' => $user,
    'password' => $pass,
    'charset' => 'utf8mb4',
];
new \yii\web\Application($config);

use app\controllers\TblgoodsController;

function callAction(
    TblgoodsController $controller,
    string $method,
    array $body = [],
    string $token = '',
    string $machineCode = ''
): array {
    $response = Yii::$app->response;
    $response->statusCode = 200;
    $response->data = null;
    $response->format = \yii\web\Response::FORMAT_JSON;
    Yii::$app->request->headers->remove('Authorization');
    Yii::$app->request->headers->remove('X-Machine-Code');
    if ($token !== '') {
        Yii::$app->request->headers->set('Authorization', 'Bearer ' . $token);
    }
    if ($machineCode !== '') {
        Yii::$app->request->headers->set('X-Machine-Code', $machineCode);
    }
    Yii::$app->request->setRawBody(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $result = $controller->$method();
    return is_array($result) ? $result : ['_raw' => $result];
}

function rosterEmployeeNos(array $result): array
{
    $nos = [];
    foreach (($result['data'] ?? []) as $row) {
        if (is_array($row) && isset($row['employeeNo'])) {
            $nos[] = (string)$row['employeeNo'];
        }
    }
    sort($nos);
    return $nos;
}

$controller = new TblgoodsController('tblgoods', Yii::$app);

// ---------- 场景 1：唯一门店、无令牌、无机器码 ----------
echo "\n== 场景 1：唯一门店 ==\n";
addShop($pdo, SHOP_PRIMARY, '唯一门店');
addCashier($pdo, 'ADMIN', '管理员', 'AdminPass123!', '管理员', SHOP_PRIMARY);
addCashier($pdo, 'suke', '服务员', 'SukePass123!', '服务员', SHOP_PRIMARY);
addCashier($pdo, '1001', '服务员1001', 'SukePass123!', '服务员', SHOP_PRIMARY);
addCashier($pdo, 'DISABLED', '停用员工', 'Disabled123!', '服务员', SHOP_PRIMARY, '停用');
addCashier($pdo, 'LOCKME', '锁定测试', 'LockMe123!', '服务员', SHOP_PRIMARY);

$r = callAction($controller, 'actionStaffRoster');
$nos = rosterEmployeeNos($r);
check('唯一门店名册包含 ADMIN', in_array('ADMIN', $nos, true), json_encode($nos, JSON_UNESCAPED_UNICODE));
check('唯一门店名册包含 suke/1001', in_array('suke', $nos, true) && in_array('1001', $nos, true), json_encode($nos, JSON_UNESCAPED_UNICODE));

$r = callAction($controller, 'actionLogin', ['employeeNo' => 'ADMIN', 'password' => 'AdminPass123!']);
check(
    '唯一门店 ADMIN 登录成功且返回本店',
    ($r['success'] ?? false) === true && (string)($r['shopCode'] ?? '') === SHOP_PRIMARY && ($r['token'] ?? '') !== '',
    json_encode($r, JSON_UNESCAPED_UNICODE)
);
$r = callAction($controller, 'actionLogin', ['employeeNo' => 'suke', 'password' => 'SukePass123!']);
check(
    '唯一门店 suke 登录成功且返回本店',
    ($r['success'] ?? false) === true && (string)($r['shopCode'] ?? '') === SHOP_PRIMARY && ($r['token'] ?? '') !== '',
    json_encode($r, JSON_UNESCAPED_UNICODE)
);
$r = callAction($controller, 'actionLogin', ['employeeNo' => '1001', 'password' => 'SukePass123!']);
check(
    '唯一门店 1001 登录成功且返回本店',
    ($r['success'] ?? false) === true && (string)($r['shopCode'] ?? '') === SHOP_PRIMARY,
    json_encode($r, JSON_UNESCAPED_UNICODE)
);

// ---------- 场景 2：多门店、无令牌、无绑定 ----------
echo "\n== 场景 2：多门店无作用域 ==\n";
addShop($pdo, SHOP_SECONDARY, '第二门店');
$dupOneId = addCashier($pdo, 'DUP', '串店一号', 'DupOne123!', '服务员', SHOP_PRIMARY);
$dupTwoId = addCashier($pdo, 'DUP', '串店二号', 'DupTwo123!', '服务员', SHOP_SECONDARY);
addCashier($pdo, 'ONLY2', '仅二店', 'OnlyTwo123!', '服务员', SHOP_SECONDARY);

$r = callAction($controller, 'actionStaffRoster');
check('多门店无名册作用域时返回空列表', ($r['data'] ?? null) === [], json_encode($r, JSON_UNESCAPED_UNICODE));

$r = callAction($controller, 'actionLogin', ['employeeNo' => 'suke', 'password' => 'SukePass123!']);
check(
    '多门店无作用域拒绝登录（不跨店匹配）',
    ($r['success'] ?? true) === false
        && str_contains((string)($r['message'] ?? ''), '无法确定当前门店')
        && !isset($r['token']),
    json_encode($r, JSON_UNESCAPED_UNICODE)
);
$r = callAction($controller, 'actionLogin', ['employeeNo' => 'DUP', 'password' => 'DupOne123!']);
check(
    '多门店无作用域时同工号也不得命中',
    ($r['success'] ?? true) === false && !isset($r['token']),
    json_encode($r, JSON_UNESCAPED_UNICODE)
);

// ---------- 场景 3：机器码绑定优先 ----------
echo "\n== 场景 3：机器码绑定 ==\n";
$now = date('Y-m-d H:i:s');
$pdo->prepare(
    "INSERT INTO tbl_device_binds(machine_code,shop_code,terminal_no,bind_code,device_name,bound_at,status,created_at)
     VALUES(:machine,:shop,'01','TEST','作用域测试',:now,'正常',:now)"
)->execute([':machine' => MACHINE, ':shop' => SHOP_PRIMARY, ':now' => $now]);

$r = callAction($controller, 'actionStaffRoster', [], '', MACHINE);
$nos = rosterEmployeeNos($r);
check(
    '绑定机器码后名册使用绑定门店',
    in_array('ADMIN', $nos, true) && in_array('suke', $nos, true) && !in_array('ONLY2', $nos, true),
    json_encode($nos, JSON_UNESCAPED_UNICODE)
);
$r = callAction($controller, 'actionLogin', ['employeeNo' => 'DUP', 'password' => 'DupOne123!'], '', MACHINE);
check(
    '绑定机器码后同工号命中绑定门店',
    ($r['success'] ?? false) === true && (string)($r['shopCode'] ?? '') === SHOP_PRIMARY,
    json_encode($r, JSON_UNESCAPED_UNICODE)
);
$r = callAction($controller, 'actionLogin', ['employeeNo' => 'DUP', 'password' => 'DupTwo123!'], '', MACHINE);
check(
    '绑定机器码后不能串到另一门店的同工号',
    ($r['success'] ?? true) === false,
    json_encode($r, JSON_UNESCAPED_UNICODE)
);

// ---------- 场景 4：令牌优先于机器码绑定 ----------
echo "\n== 场景 4：令牌优先 ==\n";
$tokenExpires = date('Y-m-d H:i:s', time() + 3600);
$pdo->prepare('UPDATE tbl_cashiers SET token=:token, token_expires_at=:expires WHERE id=:id')
    ->execute([':token' => 'dup-shop2-token', ':expires' => $tokenExpires, ':id' => $dupTwoId]);

$r = callAction(
    $controller,
    'actionLogin',
    ['employeeNo' => 'DUP', 'password' => 'DupTwo123!'],
    'dup-shop2-token',
    MACHINE
);
check(
    '令牌门店优先于机器码绑定门店',
    ($r['success'] ?? false) === true && (string)($r['shopCode'] ?? '') === SHOP_SECONDARY,
    json_encode($r, JSON_UNESCAPED_UNICODE)
);
// 刚才的登录会重新签发令牌，名册必须使用这次登录返回的令牌。
$shop2Token = (string)($r['token'] ?? '');
$r = callAction($controller, 'actionStaffRoster', [], $shop2Token, MACHINE);
$nos = rosterEmployeeNos($r);
check(
    '名册同样使用令牌门店',
    $nos === ['DUP', 'ONLY2'],
    json_encode($nos, JSON_UNESCAPED_UNICODE)
);

// ---------- 场景 5：机器码绑定优先于“唯一门店”回退 ----------
echo "\n== 场景 5：绑定优先于唯一门店 ==\n";
// 门店信息表只保留 SH-0001，但机器码绑定到 SH-0002；绑定必须优先。
$pdo->prepare('DELETE FROM tbl_sys_shop_info WHERE shop_code=:shop')
    ->execute([':shop' => SHOP_SECONDARY]);
$pdo->prepare(
    "INSERT INTO tbl_device_binds(machine_code,shop_code,terminal_no,bind_code,device_name,bound_at,status,created_at)
     VALUES('SCOPETEST02',:shop,'01','TEST','绑定优先测试',:now,'正常',:now)"
)->execute([':shop' => SHOP_SECONDARY, ':now' => $now]);
addCashier($pdo, 'CONFLICT', '绑定优先员工', 'Conflict123!', '服务员', SHOP_SECONDARY);
$r = callAction($controller, 'actionLogin', ['employeeNo' => 'CONFLICT', 'password' => 'Conflict123!'], '', 'SCOPETEST02');
check(
    '机器码绑定优先于唯一门店回退',
    ($r['success'] ?? false) === true && (string)($r['shopCode'] ?? '') === SHOP_SECONDARY,
    json_encode($r, JSON_UNESCAPED_UNICODE)
);
$r = callAction($controller, 'actionStaffRoster', [], '', 'SCOPETEST02');
$nos = rosterEmployeeNos($r);
check(
    '绑定机器码名册使用绑定门店（不回落唯一门店）',
    in_array('CONFLICT', $nos, true) && !in_array('ADMIN', $nos, true),
    json_encode($nos, JSON_UNESCAPED_UNICODE)
);

// ---------- 场景 6：原有安全逻辑 ----------
echo "\n== 场景 6：密码/停用/锁定/令牌 ==\n";
$pdo->prepare('UPDATE tbl_cashiers SET fail_count=0, locked_until=NULL WHERE employee_no=:no AND shop_code=:shop')
    ->execute([':no' => 'ADMIN', ':shop' => SHOP_PRIMARY]);
$r = callAction($controller, 'actionLogin', ['employeeNo' => 'ADMIN', 'password' => 'wrong-pass'], '', MACHINE);
check(
    '错误密码仍返回密码错误',
    ($r['success'] ?? true) === false && str_contains((string)($r['message'] ?? ''), '密码错误'),
    json_encode($r, JSON_UNESCAPED_UNICODE)
);
$r = callAction($controller, 'actionLogin', ['employeeNo' => 'DISABLED', 'password' => 'Disabled123!'], '', MACHINE);
check(
    '停用账号仍返回停用',
    ($r['success'] ?? true) === false && str_contains((string)($r['message'] ?? ''), '停用'),
    json_encode($r, JSON_UNESCAPED_UNICODE)
);

$lockedRuns = [];
for ($i = 0; $i < 6; $i++) {
    $r = callAction($controller, 'actionLogin', ['employeeNo' => 'LOCKME', 'password' => 'wrong-pass'], '', MACHINE);
    $lockedRuns[] = [
        'success' => $r['success'] ?? null,
        'locked' => $r['locked'] ?? false,
        'message' => (string)($r['message'] ?? ''),
    ];
}
check(
    '连续 5 次失败后锁定并持续锁定',
    ($lockedRuns[4]['locked'] ?? false) === true && ($lockedRuns[5]['locked'] ?? false) === true,
    json_encode($lockedRuns, JSON_UNESCAPED_UNICODE)
);
$lockRow = $pdo->prepare('SELECT fail_count, locked_until FROM tbl_cashiers WHERE employee_no=:no AND shop_code=:shop');
$lockRow->execute([':no' => 'LOCKME', ':shop' => SHOP_PRIMARY]);
$lock = $lockRow->fetch();
check(
    '锁定计数与截止时间已落库',
    (int)($lock['fail_count'] ?? 0) >= 5 && !empty($lock['locked_until']),
    json_encode($lock, JSON_UNESCAPED_UNICODE)
);

$r = callAction($controller, 'actionLogin', ['employeeNo' => 'suke', 'password' => 'SukePass123!'], '', MACHINE);
$returnedToken = (string)($r['token'] ?? '');
check(
    '登录成功仍返回令牌与门店',
    ($r['success'] ?? false) === true && $returnedToken !== '' && (string)($r['shopCode'] ?? '') === SHOP_PRIMARY,
    json_encode($r, JSON_UNESCAPED_UNICODE)
);
check(
    '返回令牌已写入员工记录',
    dbScalar($pdo, 'SELECT token FROM tbl_cashiers WHERE employee_no=:no AND shop_code=:shop', [
        ':no' => 'suke', ':shop' => SHOP_PRIMARY,
    ]) === $returnedToken
);

echo "\n===== LOGIN SHOP SCOPE PASS={$passCount} FAIL={$failCount} =====\n";
exit($failCount === 0 ? 0 : 1);
