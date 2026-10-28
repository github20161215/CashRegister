<?php
/**
 * M5 / WP-10 数据库门禁：
 *   1) 打印任务状态守恒（含 uncertain，不漏算）；
 *   2) 规划台账 planned 行数与对应任务数一致；
 *   3) 历史任务均有 event_id/split_bucket；
 *   4) 门禁⑨：stall_id>0 且分类矩阵未命中的在售菜品必须为零。
 *
 * 只读脚本，不修改业务数据。配置应指向隔离库 cashregister_m2_20261027。
 */
declare(strict_types=1);

define('YII_ENV', 'test');
define('YII_DEBUG', true);
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';
$config = require __DIR__ . '/../config/console.php';
new yii\console\Application($config);

$pdo = Yii::$app->db->getMasterPdo();
$pass = 0;
$fail = 0;

function gate(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "PASS {$name}\n";
    } else {
        $fail++;
        echo "FAIL {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

$known = ['pending', 'claimed', 'done', 'failed', 'uncertain', 'expired'];
$ph = implode(',', array_fill(0, count($known), '?'));
$st = $pdo->prepare("SELECT id, shop_code, status FROM tbl_print_tasks WHERE status NOT IN ({$ph})");
$st->execute($known);
$badStatuses = $st->fetchAll(PDO::FETCH_ASSOC);
gate('任务状态均在 pending/claimed/done/failed/uncertain/expired 枚举内',
    $badStatuses === [], json_encode($badStatuses, JSON_UNESCAPED_UNICODE));

$badSums = $pdo->query(
    "SELECT shop_code, COUNT(*) total,
            SUM(status='pending') p, SUM(status='claimed') c, SUM(status='done') d,
            SUM(status='failed') f, SUM(status='uncertain') u, SUM(status='expired') x
       FROM tbl_print_tasks
      GROUP BY shop_code
     HAVING total <> p+c+d+f+u+x"
)->fetchAll(PDO::FETCH_ASSOC);
gate('各状态之和 = 任务总数（uncertain 独立计入）', $badSums === [],
    json_encode($badSums, JSON_UNESCAPED_UNICODE));

$missingIds = (int)$pdo->query(
    "SELECT COUNT(*) FROM tbl_print_tasks WHERE event_id='' OR split_bucket=''"
)->fetchColumn();
gate('历史任务 event_id / split_bucket 均非空', $missingIds === 0, 'missing=' . $missingIds);

$planDiff = $pdo->query(
    "SELECT e.event_id, e.plan_status, e.plan_summary,
            COALESCE(SUM(i.decision='planned'),0) items_planned,
            (SELECT COUNT(*) FROM tbl_print_tasks t WHERE t.event_id=e.event_id) tasks
       FROM tbl_print_events e
       LEFT JOIN tbl_print_plan_items i ON i.event_id=e.event_id
      WHERE e.plan_status IN ('planned','skipped')
      GROUP BY e.event_id, e.plan_status, e.plan_summary
     HAVING items_planned <> tasks
         OR (e.plan_status='planned' AND items_planned=0)"
)->fetchAll(PDO::FETCH_ASSOC);
gate('规划台账：planned 事件必须有 planned 行且行数 = 任务数', $planDiff === [],
    json_encode($planDiff, JSON_UNESCAPED_UNICODE));

// 分类名与分类 ID 两表 collation 不同，按服务端口径在 PHP 内映射，
// 不能只按 category_name 判断（classification matrix 的正式键是 category_id）。
$categoryIdByName = [];
foreach ($pdo->query('SELECT shop_code, id, name FROM tbl_product_categories') as $c) {
    $categoryIdByName[(string)$c['shop_code']][(string)$c['name']] = (int)$c['id'];
}
$mapped = [];
foreach ($pdo->query('SELECT shop_code, category_id FROM stall_category_map') as $m) {
    $mapped[(string)$m['shop_code']][(int)$m['category_id']] = true;
}
$unmapped = [];
foreach ($pdo->query(
    "SELECT shop_code, id, name, category, stall_id
       FROM tbl_products
      WHERE soldout=0 AND stall_id>0
      ORDER BY shop_code, id"
) as $p) {
    $shopCode = (string)$p['shop_code'];
    $categoryId = $categoryIdByName[$shopCode][(string)$p['category']] ?? 0;
    if ($categoryId <= 0 || empty($mapped[$shopCode][$categoryId])) {
        $unmapped[] = $p;
    }
}
gate('门禁⑨：旧 stall_id 未映射到分类矩阵的在售菜品为 0',
    $unmapped === [], json_encode($unmapped, JSON_UNESCAPED_UNICODE));

echo "\n===== RESULT PASS={$pass} FAIL={$fail} =====\n";
exit($fail > 0 ? 1 : 0);
