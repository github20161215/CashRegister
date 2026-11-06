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
];
if (!is_file($schema)) { fwrite(STDERR, "schema missing: {$schema}\n"); exit(2); }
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
