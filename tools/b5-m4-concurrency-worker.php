<?php

declare(strict_types=1);

/**
 * B5 M4 阶段打印事件并发工作进程。
 * 由 tools/b5-m4-tests.php 启动两个独立 PHP 进程，共用文件起跑屏障后
 * 同时以同一 requestId 写入 KDS 阶段打印事件，验证唯一键幂等（只落一条）。
 *
 * 用法（由测试脚本调用）：
 *   php tools/b5-m4-concurrency-worker.php <shop> <stage> <orderId> <orderNo> \
 *       <productId> <lineId> <stallId> <categoryId> <requestId> <version> <barrierDir>
 * 输出：一行 JSON（created=是否真正写入 / duplicate=幂等命中 / 时间戳）。
 */

$root = dirname(__DIR__);
$dsnBase = getenv('M1_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('M1_TEST_USER') ?: '';
$pass = getenv('M1_TEST_PASS') ?: '';
if ($user === '') {
    fwrite(STDERR, "M1_TEST_USER is required\n");
    exit(2);
}

const TEST_DB = 'cashreg_b5_m4_test';

$shop = (string)($argv[1] ?? '');
$stage = (string)($argv[2] ?? '');
$orderId = (int)($argv[3] ?? 0);
$orderNo = (string)($argv[4] ?? '');
$productId = (int)($argv[5] ?? 0);
$lineId = (int)($argv[6] ?? 0);
$stallId = (int)($argv[7] ?? 0);
$categoryId = (int)($argv[8] ?? 0);
$requestId = (string)($argv[9] ?? '');
$version = (int)($argv[10] ?? 1);
$barrierDir = (string)($argv[11] ?? '');
if ($shop === '' || $stage === '' || $orderId <= 0 || $productId <= 0
    || $requestId === '' || $barrierDir === '' || !is_dir($barrierDir)) {
    fwrite(STDERR, "invalid arguments\n");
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

class B5M4ConcurrencyController extends \app\controllers\TblgoodsController
{
    public function tLine(array $item, int $qty, int $categoryId, int $stallId): array
    {
        return $this->stagePrintLine($item, $qty, $categoryId, $stallId);
    }

    public function tAppend(string $shop, string $stage, array $order, array $lines,
                            int $version, string $requestId): bool
    {
        return $this->appendStagePrintEvent(\Yii::$app->db, $shop, $stage, $order, $lines,
            ['device' => 'KDS', 'opName' => '并发测试'], $version, $requestId);
    }
}

$ctl = new B5M4ConcurrencyController('tblgoods', \Yii::$app);
\Yii::$app->db->createCommand('SELECT 1')->queryScalar();

touch($barrierDir . '/ready-' . getmypid());
$deadline = microtime(true) + 30;
while (!is_file($barrierDir . '/go')) {
    if (microtime(true) > $deadline) {
        echo json_encode(['created' => null, 'message' => 'barrier timeout'], JSON_UNESCAPED_UNICODE);
        exit(3);
    }
    usleep(1000);
}

$startedAt = microtime(true);
try {
    $line = $ctl->tLine([
        'id' => $lineId,
        'product_id' => $productId,
        'product_name' => '并发阶段菜',
        'spec' => '',
        'addon' => '',
        'taste' => '',
        'item_note' => '',
        'price' => 10,
    ], 1, $categoryId, $stallId);
    $created = $ctl->tAppend($shop, $stage,
        ['Id' => $orderId, 'OrderNo' => $orderNo, 'TableNo' => ''],
        [$line], $version, $requestId);
    echo json_encode([
        'created' => $created,
        'duplicate' => !$created,
        'pid' => getmypid(),
        'startedAt' => $startedAt,
        'finishedAt' => microtime(true),
    ], JSON_UNESCAPED_UNICODE);
} catch (\Throwable $e) {
    echo json_encode([
        'created' => null,
        'error' => $e->getMessage(),
        'pid' => getmypid(),
        'startedAt' => $startedAt,
        'finishedAt' => microtime(true),
    ], JSON_UNESCAPED_UNICODE);
    exit(1);
}
