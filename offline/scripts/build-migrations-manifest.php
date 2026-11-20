<?php

declare(strict_types=1);

$opts = [];
foreach ($argv as $arg) {
    if (preg_match('/^--([a-z0-9-]+)=(.*)$/', $arg, $m)) $opts[$m[1]] = $m[2];
}
$source = rtrim((string)($opts['source'] ?? (dirname(__DIR__, 2) . '/db')), "\\/");
$out = (string)($opts['out'] ?? (dirname(__DIR__) . '/migrations-manifest.json'));
$schema = $source . '/schema.sql';
$migrations = [
    '20261031_01_order_reversal.sql',
    '20261031_02_front_printer_binding.sql',
    '20261031_03_cashier_must_change_password.sql',
    '20261031_04_license_clock_sync.sql',
    '20261106_01_m1_categories_roles.sql',
    '20261106_02_m1_role_scope.sql',
    '20261106_03_m1_role_shops_guard.sql',
    '20261106_04_m2_tables_reservations.sql',
    '20261107_01_m3_payment_recharge_coupon.sql',
    '20261107_02_m4_stall_print_kds.sql',
    '20261119_01_order_cancel_audit.sql',
    '20261119_02_front_doc_types.sql',
    '20261119_03_stall_ticket_rules.sql',
];
if (!is_file($schema)) { fwrite(STDERR, "schema missing: {$schema}\n"); exit(2); }
// P1（2026-11-17）：强制改密迁移必须在正式清单中，且位于 01/02 之后。
// 这里做打包期静态检查；真正的结构校验由安装器在迁移后执行只读查询。
$requiredMigration = '20261031_03_cashier_must_change_password.sql';
if (!in_array($requiredMigration, $migrations, true)) {
    fwrite(STDERR, "required migration missing from manifest: {$requiredMigration}\n");
    exit(2);
}
$requiredSql = $source . '/migrations/' . $requiredMigration;
if (!is_file($requiredSql) || stripos((string)file_get_contents($requiredSql), 'must_change_password') === false) {
    fwrite(STDERR, "required migration does not add must_change_password: {$requiredSql}\n");
    exit(2);
}
$entry = static function (string $path, string $relative) use ($source): array {
    $full = $source . '/' . $path;
    if (!is_file($full)) { fwrite(STDERR, "migration missing: {$full}\n"); exit(2); }
    return ['path' => $relative, 'size' => filesize($full), 'sha256' => hash_file('sha256', $full)];
};
$manifest = [
    'schemaVersion' => 1,
    'schema' => $entry('schema.sql', 'schema.sql'),
    'migrations' => [],
];
foreach ($migrations as $file) {
    $manifest['migrations'][] = $entry('migrations/' . $file, $file);
}
file_put_contents($out, json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n", LOCK_EX);
echo "MIGRATIONS_MANIFEST_WRITTEN {$out}\n";
