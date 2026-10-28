<?php

declare(strict_types=1);

/**
 * Runtime extension gate shared by Docker health checks and release jobs.
 *
 * Usage:
 *   php scripts/check_runtime_extensions.php --profile=cloud
 *   php scripts/check_runtime_extensions.php --profile=windows
 *   php scripts/check_runtime_extensions.php --profile=cloud --json
 *   php scripts/check_runtime_extensions.php --list
 */

$profile = 'cloud';
$json = false;
$listOnly = false;

foreach ($argv as $arg) {
    if (str_starts_with($arg, '--profile=')) {
        $profile = substr($arg, 10);
    } elseif ($arg === '--json') {
        $json = true;
    } elseif ($arg === '--list') {
        $listOnly = true;
    }
}

$requirements = require __DIR__ . '/../config/runtime-extensions.php';

if (!isset($requirements[$profile])) {
    fwrite(STDERR, "Unknown profile: {$profile}\n");
    exit(2);
}

$required = array_values(array_unique(array_merge(
    $requirements['common'],
    $requirements[$profile]
)));
$loaded = array_map('strtolower', get_loaded_extensions());
$extensionAliases = [
    'opcache' => 'Zend OPcache',
];
$missing = array_values(array_filter(
    $required,
    static function (string $name) use ($loaded, $extensionAliases): bool {
        $reportedName = $extensionAliases[strtolower($name)] ?? $name;
        return !in_array(strtolower($reportedName), $loaded, true);
    }
));

$result = [
    'ok' => $missing === [],
    'profile' => $profile,
    'php' => PHP_VERSION,
    'required' => $required,
    'missing' => $missing,
];

if ($listOnly) {
    echo implode("\n", $required), "\n";
    exit(0);
}

if ($json) {
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
} else {
    echo $result['ok'] ? "PHP_RUNTIME_EXTENSIONS_PASS\n" : "PHP_RUNTIME_EXTENSIONS_FAIL\n";
    if ($missing !== []) {
        echo 'Missing: ', implode(', ', $missing), "\n";
    }
}

exit($result['ok'] ? 0 : 1);
