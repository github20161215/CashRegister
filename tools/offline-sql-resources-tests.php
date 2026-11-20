<?php

declare(strict_types=1);

/**
 * 离线安装包 SQL 资源一致性守卫（2026-11-19）。
 *
 * 背景：根目录 db/schema.sql 更新但 offline/install-resources/db 未同步，
 * 会导致安装包缺表；测试如果只跑根目录 db 发现不了。
 *
 * 校验：
 *   1. offline/install-resources/db/schema.sql 与根目录 db/schema.sql 完全一致；
 *   2. manifest 的 schema / 每个 migration 与 offline 文件 size + SHA-256 一致；
 *   3. offline migrations 目录中的每个 .sql 都在 manifest 与
 *      build-migrations-manifest.php 的硬编码清单中；
 *   4. 新撤单审计迁移包含 tbl_order_cancel_audits；
 *   5. 若 offline/staging/server/migrations 存在，staging 也必须与 manifest 一致；
 *   6. 安装顺序：迁移初始化先于服务注册/启动，PrintWorker 晚于 MySQL/PHP。
 *
 * 用法：php tools/offline-sql-resources-tests.php
 */

$root = dirname(__DIR__);
$rootSchema = $root . '/db/schema.sql';
$offlineDb = $root . '/offline/install-resources/db';
$offlineSchema = $offlineDb . '/schema.sql';
$manifestPath = $root . '/offline/migrations-manifest.json';
$builderPath = $root . '/offline/scripts/build-migrations-manifest.php';
$migration = '20261119_01_order_cancel_audit.sql';
$frontDocMigration = '20261119_02_front_doc_types.sql';
$stallRulesMigration = '20261119_03_stall_ticket_rules.sql';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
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

check('根目录 schema 包含 tbl_order_cancel_audits',
    is_file($rootSchema) && str_contains((string)file_get_contents($rootSchema), 'tbl_order_cancel_audits'));
check('offline schema 存在且与根目录 schema 完全一致',
    is_file($offlineSchema) && is_file($rootSchema)
    && filesize($offlineSchema) === filesize($rootSchema)
    && hash_equals(hash_file('sha256', $rootSchema), hash_file('sha256', $offlineSchema)),
    'root=' . (is_file($rootSchema) ? hash_file('sha256', $rootSchema) : 'missing')
    . ' offline=' . (is_file($offlineSchema) ? hash_file('sha256', $offlineSchema) : 'missing'));
check('offline schema 包含 tbl_order_cancel_audits',
    is_file($offlineSchema) && str_contains((string)file_get_contents($offlineSchema), 'tbl_order_cancel_audits'));

$manifest = is_file($manifestPath) ? json_decode((string)file_get_contents($manifestPath), true) : null;
check('migrations-manifest.json 可解析且 schemaVersion=1',
    is_array($manifest) && (int)($manifest['schemaVersion'] ?? 0) === 1);

$manifestPaths = [];
if (is_array($manifest)) {
    $schemaEntry = $manifest['schema'] ?? [];
    check('manifest schema size/SHA-256 与 offline schema 一致',
        is_file($offlineSchema)
        && (int)($schemaEntry['size'] ?? -1) === filesize($offlineSchema)
        && (string)($schemaEntry['sha256'] ?? '') === hash_file('sha256', $offlineSchema));

    foreach ((array)($manifest['migrations'] ?? []) as $entry) {
        $file = $offlineDb . '/migrations/' . (string)($entry['path'] ?? '');
        $manifestPaths[(string)($entry['path'] ?? '')] = true;
        check('manifest migration 文件存在且 size/SHA-256 一致：' . ($entry['path'] ?? '?'),
            is_file($file)
            && (int)($entry['size'] ?? -1) === filesize($file)
            && (string)($entry['sha256'] ?? '') === hash_file('sha256', $file));
    }
}

$offlineMigrations = glob($offlineDb . '/migrations/*.sql') ?: [];
$offlineNames = array_map('basename', $offlineMigrations);
sort($offlineNames);
$manifestNames = array_keys($manifestPaths);
sort($manifestNames);
check('offline migrations 目录与 manifest 一一对应',
    $offlineNames === $manifestNames,
    'dir=' . json_encode($offlineNames, JSON_UNESCAPED_UNICODE)
    . ' manifest=' . json_encode($manifestNames, JSON_UNESCAPED_UNICODE));

$builder = is_file($builderPath) ? (string)file_get_contents($builderPath) : '';
preg_match_all("/['\"]([0-9][A-Za-z0-9_.-]*\\.sql)['\"]/", $builder, $m);
$builderNames = array_values(array_unique($m[1] ?? []));
sort($builderNames);
check('build-migrations-manifest.php 清单覆盖全部 offline migrations',
    $builderNames === $offlineNames,
    'builder=' . json_encode($builderNames, JSON_UNESCAPED_UNICODE)
    . ' offline=' . json_encode($offlineNames, JSON_UNESCAPED_UNICODE));

$migrationFile = $offlineDb . '/migrations/' . $migration;
check('撤单审计迁移存在且创建 tbl_order_cancel_audits',
    is_file($migrationFile)
    && str_contains((string)file_get_contents($migrationFile), 'tbl_order_cancel_audits'));

$frontDocFile = $offlineDb . '/migrations/' . $frontDocMigration;
check('前台单据开关迁移存在且包含 front_doc_types',
    is_file($frontDocFile)
    && str_contains((string)file_get_contents($frontDocFile), 'front_doc_types')
    && str_contains((string)file_get_contents($offlineSchema), 'front_doc_types'));

$stallRulesFile = $offlineDb . '/migrations/' . $stallRulesMigration;
check('档口单据规则迁移存在且创建 stall_ticket_rules',
    is_file($stallRulesFile)
    && str_contains((string)file_get_contents($stallRulesFile), 'stall_ticket_rules')
    && str_contains((string)file_get_contents($offlineSchema), 'stall_ticket_rules'));

$staged = $root . '/offline/staging/server/migrations';
if (is_dir($staged)) {
    check('staging schema 与 manifest 一致',
        is_file($staged . '/schema.sql')
        && (int)($manifest['schema']['size'] ?? -1) === filesize($staged . '/schema.sql')
        && (string)($manifest['schema']['sha256'] ?? '') === hash_file('sha256', $staged . '/schema.sql'));
    foreach ((array)($manifest['migrations'] ?? []) as $entry) {
        $file = $staged . '/' . (string)($entry['path'] ?? '');
        check('staging migration 一致：' . ($entry['path'] ?? '?'),
            is_file($file)
            && (int)($entry['size'] ?? -1) === filesize($file)
            && (string)($entry['sha256'] ?? '') === hash_file('sha256', $file));
    }
} else {
    echo "SKIP staging 不存在，本轮只校验 install-resources\n";
}

// ---- 升级顺序守卫（2026-11-20）：迁移必须先于打印 worker 启动 ----
// 安装器在 CurStepChanged 中先跑 initialize-instance.php（应用 manifest 迁移），
// 成功后才注册并启动服务；服务启动顺序固定 MySQL → PHP → Web → Svc → PrintWorker。
// 旧库未迁移时 Planner 已有 ticket_types 兼容回退，但正式升级仍要求迁移先行。
$setupIss = $root . '/offline/installer/setup.iss';
$setup = is_file($setupIss) ? (string)file_get_contents($setupIss) : '';
$initPos = strpos($setup, 'RunInitializer(AppDir, PhpExe, InitScript)');
$servicesPos = strpos($setup, 'RunChecked(ExpandConstant(\'{sys}\\WindowsPowerShell\\v1.0\\powershell.exe\'), Params');
check('安装器先执行迁移初始化、再注册并启动服务',
    $initPos !== false && $servicesPos !== false && $initPos < $servicesPos,
    'init=' . var_export($initPos, true) . ' services=' . var_export($servicesPos, true));

$installServices = $root . '/offline/services/install-services.ps1';
$servicesPs = is_file($installServices) ? (string)file_get_contents($installServices) : '';
preg_match('/\$services\s*=\s*@\(([^)]*)\)/', $servicesPs, $sm);
$order = array_map(
    static fn($s) => trim($s, " \t\"'"),
    $sm ? explode(',', $sm[1]) : []
);
check('服务启动顺序 MySQL/PHP 先于 PrintWorker',
    $order !== []
    && in_array('LishoufuMySQL', $order, true)
    && in_array('LishoufuPHP', $order, true)
    && in_array('LishoufuPrintWorker', $order, true)
    && array_search('LishoufuMySQL', $order, true) < array_search('LishoufuPrintWorker', $order, true)
    && array_search('LishoufuPHP', $order, true) < array_search('LishoufuPrintWorker', $order, true),
    json_encode($order, JSON_UNESCAPED_UNICODE));

$workerXml = $root . '/offline/services/LishoufuPrintWorker.xml';
$worker = is_file($workerXml) ? (string)file_get_contents($workerXml) : '';
check('PrintWorker 服务声明依赖 MySQL 与 PHP',
    str_contains($worker, '<depend>LishoufuMySQL</depend>')
    && str_contains($worker, '<depend>LishoufuPHP</depend>'),
    $workerXml);

echo "\nOFFLINE SQL RESOURCES PASS={$pass} FAIL={$fail}\n";
exit($fail === 0 ? 0 : 1);
