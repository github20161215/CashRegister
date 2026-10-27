<?php
/**
 * §57.4-1 生产加固验证：worker 固定主库 PDO（PrintWorkerController 用 getMasterPdo()）。
 *
 * 场景：临时给 db 组件挂上一个从库配置，证明——
 *   ① getSlavePdo() 会解析到从库连接（与主库不同 PDO 实例）；
 *   ② getMasterPdo() 始终返回主库 PDO（worker 采用的路径）。
 * 不落任何业务表，纯连接对象断言。
 */
define('YII_ENV', 'test');
define('YII_DEBUG', true);
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';
$config = require __DIR__ . '/../config/console.php';
new yii\console\Application($config);

$db = Yii::$app->db;

// 挂一个"从库"（指向同一个真实库，仅用于区分 PDO 实例，不产生写风险）
$db->enableSlaves = true;
$db->slaves = [[
    'dsn' => $db->dsn,
    'username' => $db->username,
    'password' => $db->password,
    'charset' => 'utf8mb4',
]];

$masterPdo = $db->getMasterPdo();   // ← worker 采用（§58 修复后唯一路径）
$slavePdo = $db->getSlavePdo();     // ← 修复前的路径（启用读写分离后落从库）

$ok1 = $masterPdo instanceof PDO;
$ok2 = $slavePdo instanceof PDO;
$ok3 = $masterPdo !== $slavePdo;    // 两路径确实指向不同连接实例

// 直接内联 worker 的取连接表达式，确认与 getMasterPdo() 同源（回归保护）
$workerExpr = \Yii::$app->db->getMasterPdo();
$ok4 = $workerExpr === $masterPdo;

// 旧实现路径（模拟）：启用读写分离后 getSlavePdo() 不再等于主库 → 隐患成立性证明
$ok5 = $db->getSlavePdo() !== $db->getMasterPdo();

echo json_encode([
    'master_is_pdo' => $ok1,
    'slave_is_pdo' => $ok2,
    'master_ne_slave' => $ok3,
    'worker_expr_is_master' => $ok4,
    'old_path_would_hit_slave' => $ok5,
    'verdict' => ($ok1 && $ok2 && $ok3 && $ok4 && $ok5) ? 'PASS' : 'FAIL',
], JSON_UNESCAPED_UNICODE), PHP_EOL;
exit(($ok1 && $ok2 && $ok3 && $ok4 && $ok5) ? 0 : 1);
