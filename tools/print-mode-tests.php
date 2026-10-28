<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$dsn = getenv('LICENSE_TEST_DSN') ?: '';
$user = getenv('LICENSE_TEST_USER') ?: '';
$pass = getenv('LICENSE_TEST_PASS') ?: '';
if ($dsn === '') {
    fwrite(STDERR, "LICENSE_TEST_DSN is required\n");
    exit(2);
}

defined('YII_DEBUG') or define('YII_DEBUG', false);
defined('YII_ENV') or define('YII_ENV', 'test');
require $root . '/backend-interface-yii2.0.55/vendor/autoload.php';
require $root . '/backend-interface-yii2.0.55/vendor/yiisoft/yii2/Yii.php';
$config = require $root . '/backend-interface-yii2.0.55/config/web.php';
$config['components']['db'] = [
    'class' => \yii\db\Connection::class,
    'dsn' => $dsn,
    'username' => $user,
    'password' => $pass,
    'charset' => 'utf8mb4',
];
new \yii\web\Application($config);

use app\controllers\TblgoodsController;

$pdo = Yii::$app->db->getMasterPdo();
$shop = 'S-PRINT-MODE';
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
function body(array $data): void
{
    Yii::$app->request->setRawBody(json_encode($data, JSON_UNESCAPED_SLASHES));
}

$pdo->prepare('DELETE FROM tbl_shop_settings WHERE shop_code=:shop')->execute([':shop' => $shop]);
$pdo->prepare('DELETE FROM tbl_device_binds WHERE machine_code=:machine')->execute([':machine' => 'PRINTMODE01']);
$pdo->prepare(
    "INSERT INTO tbl_device_binds (machine_code,shop_code,terminal_no,bound_at,status,created_at)
     VALUES ('PRINTMODE01',:shop,'01',:now,'正常',:now)"
)->execute([':shop' => $shop, ':now' => date('Y-m-d H:i:s')]);
Yii::$app->request->headers->set('X-Machine-Code', 'PRINT-MODE-01');
$controller = new TblgoodsController('tblgoods', Yii::$app);

body(['mode' => 'cloud', 'operatorNo' => 'tester']);
$cloud = $controller->actionPrinterModeSave();
check('打印模式：切换 cloud', ($cloud['code'] ?? 0) === 200);
$stored = $pdo->prepare(
    "SELECT svalue FROM tbl_shop_settings WHERE shop_code=:shop AND skey='print_mode' LIMIT 1"
);
$stored->execute([':shop' => $shop]);
check('打印模式：cloud 已持久化', $stored->fetchColumn() === 'cloud');

body(['mode' => 'direct', 'operatorNo' => 'tester']);
$direct = $controller->actionPrinterModeSave();
check('打印模式：切回 direct', ($direct['code'] ?? 0) === 200);

body(['mode' => 'invalid']);
$invalid = $controller->actionPrinterModeSave();
check('打印模式：非法值拒绝', ($invalid['code'] ?? 0) === 400);

$policy = new \app\services\license\LicenseRoutePolicy($root . '/shared/license/route-catalog-v1.json');
check(
    '打印模式：路由归入收银渠道',
    $policy->classify('printer-mode-save', 'cashier')['feature'] === 'cashier.basic'
);

$pdo->prepare('DELETE FROM tbl_shop_settings WHERE shop_code=:shop')->execute([':shop' => $shop]);
$pdo->prepare('DELETE FROM tbl_device_binds WHERE machine_code=:machine')->execute([':machine' => 'PRINTMODE01']);

echo "\n===== PRINT MODE PASS={$passCount} FAIL={$failCount} =====\n";
exit($failCount === 0 ? 0 : 1);
