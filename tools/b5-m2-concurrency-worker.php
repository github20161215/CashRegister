<?php

declare(strict_types=1);

/**
 * M2-R1 真实并发开台测试的工作进程。
 * 由 tools/b5-m2-tests.php 启动两个独立 PHP 进程，共用同一起跑屏障后同时调用
 * 真实控制器 tableOpenCore()，用于替换原来「同进程两条顺序 SQL」的伪并发断言。
 *
 * 用法（由测试脚本调用）：
 *   php tools/b5-m2-concurrency-worker.php <tableId> <mode> <barrierDir>
 * 输出：一行 JSON（含 ok/message/orderId 与起跑时间戳）。
 */

$root = dirname(__DIR__);
$dsnBase = getenv('M1_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('M1_TEST_USER') ?: '';
$pass = getenv('M1_TEST_PASS') ?: '';
if ($user === '') {
    fwrite(STDERR, "M1_TEST_USER is required\n");
    exit(2);
}

const TEST_DB = 'cashreg_b5_m2_test';
const SHOP = 'SH-M2TEST';

$tableId = (int)($argv[1] ?? 0);
$mode = (string)($argv[2] ?? 'reservation');
$barrierDir = (string)($argv[3] ?? '');
if ($tableId <= 0 || $barrierDir === '' || !is_dir($barrierDir)) {
    fwrite(STDERR, "usage: b5-m2-concurrency-worker.php <tableId> <mode> <barrierDir>\n");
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

class B5M2ConcurrencyController extends \app\controllers\TblgoodsController
{
    public function tTableOpen($ctx, $data)
    {
        return $this->tableOpenCore($ctx, $data);
    }
}

$ctl = new B5M2ConcurrencyController('tblgoods', \Yii::$app);
$ctx = [
    'shopCode' => SHOP,
    'opNo' => 'T001',
    'opName' => 'M2Tester',
    'source' => '测试',
    'device' => 'PHP CLI',
];

// 先完成数据库连接等一次性初始化，屏障之后只剩真实开台事务。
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

$startedAt = microtime(true);
$result = $ctl->tTableOpen($ctx, ['tableId' => $tableId, 'mode' => $mode]);
$result['startedAt'] = $startedAt;
$result['finishedAt'] = microtime(true);
echo json_encode($result, JSON_UNESCAPED_UNICODE);
