<?php

declare(strict_types=1);

/**
 * B5 M3 充值并发测试工作进程。
 * 由 tools/b5-m3-tests.php 启动两个独立 PHP 进程，共用文件起跑屏障后同时调用
 * 真实会员充值内核 memberRechargeCore()，验证幂等键与余额原子性。
 *
 * 用法（由测试脚本调用）：
 *   php tools/b5-m3-concurrency-worker.php <shopCode> <memberId> <amount> <promoId> <clientActionId> <barrierDir>
 * 输出：一行 JSON（含 ok/duplicate/balance 与起跑时间戳）。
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

$shopCode = (string)($argv[1] ?? '');
$memberId = (int)($argv[2] ?? 0);
$amount = (float)($argv[3] ?? 0);
$promoId = (int)($argv[4] ?? 0);
$actionId = (string)($argv[5] ?? '');
$barrierDir = (string)($argv[6] ?? '');
if ($shopCode === '' || $memberId <= 0 || $actionId === '' || $barrierDir === '' || !is_dir($barrierDir)) {
    fwrite(STDERR, "usage: b5-m3-concurrency-worker.php <shop> <memberId> <amount> <promoId> <actionId> <barrierDir>\n");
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

class B5M3ConcurrencyController extends \app\controllers\TblgoodsController
{
    public function tRecharge($shopCode, $data)
    {
        return $this->memberRechargeCore($shopCode, $data, 'C001', '收银员甲');
    }
}

$ctl = new B5M3ConcurrencyController('tblgoods', \Yii::$app);
// 预热连接，屏障之后只剩真实充值事务。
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
$r = $ctl->tRecharge($shopCode, [
    'memberId' => $memberId,
    'amount' => $amount,
    'promoId' => $promoId,
    'payMethod' => '现金',
    'clientActionId' => $actionId,
]);
$r['startedAt'] = $startedAt;
$r['finishedAt'] = microtime(true);
echo json_encode($r, JSON_UNESCAPED_UNICODE);
