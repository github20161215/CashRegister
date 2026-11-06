<?php

declare(strict_types=1);

/**
 * 并发冲减测试 worker：等待 start 文件后调用一次控制器动作。
 *
 * 用法：php order-reversal-concurrent-worker.php <job.json>
 * job.json: {shop, machine, action, body, start}
 * 数据库连接沿用 LICENSE_TEST_DSN / LICENSE_TEST_USER / LICENSE_TEST_PASS。
 * 输出：stdout 打印控制器响应 JSON。
 */

$root = dirname(__DIR__);
$jobFile = $argv[1] ?? '';
$job = $jobFile !== '' && is_file($jobFile) ? json_decode((string)file_get_contents($jobFile), true) : null;
$dsn = getenv('LICENSE_TEST_DSN') ?: '';
$user = getenv('LICENSE_TEST_USER') ?: '';
$pass = getenv('LICENSE_TEST_PASS') ?: '';
if (!is_array($job) || $dsn === '') {
    fwrite(STDERR, "worker job/dsn invalid\n");
    exit(2);
}
$shop = (string)($job['shop'] ?? '');
$machine = (string)($job['machine'] ?? '');
$action = (string)($job['action'] ?? '');
$body = (array)($job['body'] ?? []);
$start = (string)($job['start'] ?? '');
if ($shop === '' || $action === '') {
    fwrite(STDERR, "worker job missing shop/action\n");
    exit(2);
}

defined('YII_DEBUG') or define('YII_DEBUG', false);
defined('YII_ENV') or define('YII_ENV', 'test');
require $root . '/backend-interface-yii2.0.55/vendor/autoload.php';
require $root . '/backend-interface-yii2.0.55/vendor/yiisoft/yii2/Yii.php';
$config = require $root . '/backend-interface-yii2.0.55/config/web.php';
$config['components']['db'] = [
    'class' => \yii\db\Connection::class,
    'dsn' => $dsn, 'username' => $user, 'password' => $pass, 'charset' => 'utf8mb4',
];
new \yii\web\Application($config);
\Yii::$app->request->headers->set('X-Machine-Code', $machine);
$controller = new \app\controllers\TblgoodsController('tblgoods', \Yii::$app);

if ($start !== '') {
    $deadline = microtime(true) + 10;
    while (!is_file($start) && microtime(true) < $deadline) {
        usleep(5000);
    }
}
\Yii::$app->request->setRawBody(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
try {
    $res = $controller->{$action}();
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (\Throwable $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
