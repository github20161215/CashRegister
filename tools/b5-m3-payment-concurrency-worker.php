<?php

declare(strict_types=1);

/**
 * B5 M3-R1 收款幂等并发测试工作进程。
 * 由 tools/b5-m3-tests.php 启动两个独立 PHP 进程，共用文件起跑屏障后同时调用
 * 真实 actionPosOrderPay()，验证同一 clientActionId 只写一笔支付。
 *
 * 用法（由测试脚本调用）：
 *   php tools/b5-m3-payment-concurrency-worker.php <payloadJsonFile> <barrierDir>
 * 输出：一行 JSON（action 的返回 + 起跑时间戳）。
 */

$root = dirname(__DIR__);
$dsnBase = getenv('M1_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('M1_TEST_USER') ?: '';
$pass = getenv('M1_TEST_PASS') ?: '';
if ($user === '') {
    fwrite(STDERR, "M1_TEST_USER is required\n");
    exit(2);
}

const TEST_DB = 'cashreg_b5_m3_test';

$payloadFile = (string)($argv[1] ?? '');
$barrierDir = (string)($argv[2] ?? '');
if ($payloadFile === '' || !is_file($payloadFile) || $barrierDir === '' || !is_dir($barrierDir)) {
    fwrite(STDERR, "usage: b5-m3-payment-concurrency-worker.php <payloadJsonFile> <barrierDir>\n");
    exit(2);
}
$payload = json_decode((string)file_get_contents($payloadFile), true);
if (!is_array($payload)) {
    fwrite(STDERR, "invalid payload json\n");
    exit(2);
}
$rawBody = json_encode($payload, JSON_UNESCAPED_UNICODE);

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

class B5M3PaymentConcurrencyController extends \app\controllers\TblgoodsController
{
    public function tPayRaw($rawBody)
    {
        \Yii::$app->request->headers->remove('Authorization');
        \Yii::$app->request->setRawBody((string)$rawBody);
        return $this->actionPosOrderPay();
    }
}

$ctl = new B5M3PaymentConcurrencyController('tblgoods', \Yii::$app);
\Yii::$app->db->createCommand('SELECT 1')->queryScalar();

touch($barrierDir . '/ready-' . getmypid());
$deadline = microtime(true) + 30;
while (!is_file($barrierDir . '/go')) {
    if (microtime(true) > $deadline) {
        echo json_encode(['success' => false, 'message' => 'barrier timeout'], JSON_UNESCAPED_UNICODE);
        exit(3);
    }
    usleep(1000);
}

$startedAt = microtime(true);
$r = $ctl->tPayRaw($rawBody);
$r['startedAt'] = $startedAt;
$r['finishedAt'] = microtime(true);
echo json_encode($r, JSON_UNESCAPED_UNICODE);
