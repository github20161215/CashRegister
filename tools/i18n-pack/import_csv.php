<?php

declare(strict_types=1);

/**
 * Merge a completed translator CSV into a locale JSON file.
 *
 * Usage:
 *   php tools/i18n-pack/import_csv.php <translations.csv> <locale.json>
 */

if ($argc !== 3) {
    fwrite(STDERR, "Usage: php import_csv.php <translations.csv> <locale.json>\n");
    exit(2);
}

[, $csvPath, $jsonPath] = $argv;

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

function flatten(array $node, string $prefix = ''): array
{
    $out = [];
    foreach ($node as $key => $value) {
        $path = $prefix === '' ? (string)$key : $prefix . '.' . $key;
        if (is_array($value)) {
            $out += flatten($value, $path);
        } else {
            $out[$path] = (string)$value;
        }
    }
    return $out;
}

function setPath(array &$node, string $path, string $value): bool
{
    $parts = explode('.', $path);
    $cursor = &$node;
    foreach ($parts as $index => $part) {
        $last = $index === count($parts) - 1;
        if ($last) {
            if (!array_key_exists($part, $cursor)) {
                return false;
            }
            $cursor[$part] = $value;
            return true;
        }
        if (!isset($cursor[$part]) || !is_array($cursor[$part])) {
            return false;
        }
        $cursor = &$cursor[$part];
    }
    return false;
}

function placeholders(string $value): array
{
    preg_match_all('/\{[A-Za-z0-9_]+\}|%[sd]|\{\{[^}]+\}\}|<[^>]+>/', $value, $matches);
    $set = array_values(array_unique($matches[0]));
    sort($set);
    return $set;
}

$json = json_decode((string)file_get_contents($jsonPath), true);
if (!is_array($json)) {
    fail('Invalid locale JSON: ' . $jsonPath);
}
$existing = flatten($json);

$fh = fopen($csvPath, 'rb');
if ($fh === false) {
    fail('Cannot open CSV: ' . $csvPath);
}
$header = fgetcsv($fh, 0, ',', '"', '');
$header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$header[0]);
$expectedHeader = ['key', 'module', 'zh_CN', 'en_US', 'placeholders', 'translation'];
if ($header !== $expectedHeader) {
    fail('Unexpected CSV header');
}

$updated = 0;
$seen = [];
while (($row = fgetcsv($fh, 0, ',', '"', '')) !== false) {
    if ($row === [null]) {
        continue;
    }
    if (count($row) !== 6) {
        fail('CSV row has invalid column count');
    }
    [$key, , $zh, $en, , $translation] = $row;
    $key = (string)$key;
    $translation = (string)$translation;
    if (isset($seen[$key])) {
        fail('Duplicate CSV key: ' . $key);
    }
    $seen[$key] = true;
    if (!array_key_exists($key, $existing)) {
        fail('Unknown locale key: ' . $key);
    }
    if (trim($translation) === '') {
        fail('Empty translation: ' . $key);
    }
    $expectedPlaceholders = placeholders((string)$zh . ' ' . (string)$en);
    $actualPlaceholders = placeholders($translation);
    if ($expectedPlaceholders !== $actualPlaceholders) {
        fail('Placeholder mismatch: ' . $key);
    }
    if (!setPath($json, $key, $translation)) {
        fail('Cannot set locale key: ' . $key);
    }
    $updated++;
}
fclose($fh);

$encoded = json_encode(
    $json,
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
);
if ($encoded === false) {
    fail('Cannot encode locale JSON');
}
$encoded = preg_replace_callback(
    '/^( +)/m',
    static fn(array $matches): string => str_repeat(' ', intdiv(strlen($matches[1]), 2)),
    $encoded
);
file_put_contents($jsonPath, $encoded . "\n");
echo "IMPORTED {$updated} strings -> {$jsonPath}\n";
