<?php

declare(strict_types=1);

/**
 * B5 M5 并发开台工作进程（真实 PHP 进程 + 隔离库）。
 * 用法：php tools/b5-m5-concurrency-worker.php <payload.json> <barrierDir>
 * payload: {tableId,mode,people,clientActionId[,depositDest]}
 * 输出一行 JSON：{ok,message,data,error}
 */

$root = dirname(__DIR__);
$dsnBase = getenv('M1_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('M1_TEST_USER') ?: '';
$pass = getenv('M1_TEST_PASS') ?: '';
const TEST_DB = 'cashreg_b5_m5_test';
const SHOP = 'SH-1027';

$payloadFile = (string)($argv[1] ?? '');
$barrierDir = (string)($argv[2] ?? '');
if ($user === '' || $payloadFile === '' || !is_file($payloadFile) || $barrierDir === '' || !is_dir($barrierDir)) {
    fwrite(STDERR, "usage: b5-m5-concurrency-worker.php <payload.json> <barrierDir>\n");
    exit(2);
}
$payload = json_decode((string)file_get_contents($payloadFile), true);
if (!is_array($payload)) {
    fwrite(STDERR, "invalid payload\n");
    exit(2);
}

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

class B5M5ConcurrencyController extends \app\controllers\TblgoodsController
{
    public function tOpenCore(array $ctx, array $data, string $cid): array
    {
        return $this->tableOpenCore($ctx, $data, $cid, hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE)));
    }
}

$ctl = new B5M5ConcurrencyController('tblgoods', \Yii::$app);
\Yii::$app->db->createCommand('SELECT 1')->queryScalar();

touch($barrierDir . '/ready-' . getmypid());
$deadline = microtime(true) + 30;
while (!is_file($barrierDir . '/go')) {
    if (microtime(true) > $deadline) {
        echo json_encode(['ok' => false, 'message' => 'barrier timeout'], JSON_UNESCAPED_UNICODE);
        exit(3);
    }
    usleep(1000);
}

try {
    $ctx = ['shopCode' => SHOP, 'opNo' => 'M5W1', 'opName' => '点餐服务员', 'source' => '点餐宝', 'device' => '点餐宝'];
    $data = [
        'tableId' => (int)($payload['tableId'] ?? 0),
        'mode' => (string)($payload['mode'] ?? ''),
        'people' => (int)($payload['people'] ?? 0),
    ];
    if (isset($payload['depositDest'])) $data['depositDest'] = (string)$payload['depositDest'];
    $cid = (string)($payload['clientActionId'] ?? '');
    $r = $ctl->tOpenCore($ctx, $data, $cid);
    echo json_encode([
        'ok' => !empty($r['ok']),
        'inFlight' => !empty($r['inFlight']),
        'message' => (string)($r['message'] ?? ''),
        'data' => $r['data'] ?? [],
        'pid' => getmypid(),
    ], JSON_UNESCAPED_UNICODE);
} catch (\Throwable $e) {
    echo json_encode([
        'ok' => false,
        'message' => $e->getMessage(),
        'pid' => getmypid(),
    ], JSON_UNESCAPED_UNICODE);
    exit(1);
}
