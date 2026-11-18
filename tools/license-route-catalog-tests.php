<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$catalogPath = $root . '/shared/license/route-catalog-v1.json';
$controllerDir = $root . '/backend-interface-yii2.0.55/controllers';

$catalog = json_decode((string) file_get_contents($catalogPath), true);
if (!is_array($catalog) || (int) ($catalog['catalogVersion'] ?? 0) !== 1) {
    fwrite(STDERR, "FAIL invalid route catalog\n");
    exit(1);
}

$known = [];
foreach ((array) ($catalog['groups'] ?? []) as $actions) {
    foreach ((array) $actions as $action) {
        $known[(string) $action] = true;
    }
}

$missing = [];
foreach (glob($controllerDir . '/*.php') ?: [] as $file) {
    $source = (string) file_get_contents($file);
    preg_match_all('/function\s+action([A-Za-z0-9_]+)\s*\(/', $source, $matches);
    foreach ($matches[1] as $method) {
        $action = strtolower((string) preg_replace('/(?<!^)([A-Z])/', '-$1', $method));
        if (!isset($known[$action])) {
            $missing[$action] = true;
        }
    }
}

$requiredCashierRoutes = [
    'pos-promo-match',
    'settings-get',
    'stock-settings',
    'table-order-detail',
    'table-order-submit',
    'tpl-layout',
];
$cashier = array_fill_keys((array) ($catalog['groups']['cashier'] ?? []), true);

$failures = [];
foreach (array_keys($missing) as $action) {
    $failures[] = 'unmapped controller action: ' . $action;
}
foreach ($requiredCashierRoutes as $action) {
    if (!isset($cashier[$action])) {
        $failures[] = 'cashier route missing: ' . $action;
    }
}

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'FAIL ' . $failure . "\n");
    }
    exit(1);
}

echo 'PASS controllerActions=' . count($known) . ' cashierRequired=' . count($requiredCashierRoutes) . "\n";
