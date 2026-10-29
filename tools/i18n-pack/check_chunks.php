<?php

declare(strict_types=1);

/**
 * Check chunked translation JSON files against an exported source.
 *
 * Usage:
 *   php tools/i18n-pack/check_chunks.php <locale> <module> <chunkCount>
 *
 * Reads <locale>-<module>-source.json and <locale>-<module>-<n>.json for
 * n = 1..chunkCount from the current directory. Chunks are expected to be
 * the source rows split into chunkCount consecutive slices. Each chunk JSON
 * must contain exactly the source keys, in source order, with non-empty
 * translations and the same placeholder set as the source.
 */

if ($argc < 4) {
    fwrite(STDERR, "Usage: php check_chunks.php <locale> <module> <chunkCount>\n");
    exit(2);
}

[, $locale, $module, $chunkArg] = $argv;
$chunkCount = (int)$chunkArg;
if ($chunkCount < 1) {
    fwrite(STDERR, "Invalid chunk count\n");
    exit(2);
}

$sourcePath = "{$locale}-{$module}-source.json";
if (!is_file($sourcePath)) {
    fwrite(STDERR, "Missing source: {$sourcePath}\n");
    exit(2);
}
$source = json_decode((string)file_get_contents($sourcePath), true);
if (!is_array($source) || !isset($source['rows'])) {
    fwrite(STDERR, "Invalid source JSON: {$sourcePath}\n");
    exit(2);
}
$rows = $source['rows'];
$rowCount = count($rows);
$perChunk = (int)ceil($rowCount / $chunkCount);

function placeholders(string $value): array
{
    preg_match_all('/\{[A-Za-z0-9_]+\}|%[sd]|\{\{[^}]+\}\}|<[^>]+>/', $value, $matches);
    $set = array_values(array_unique($matches[0]));
    sort($set);
    return $set;
}

$errors = [];
$total = 0;
for ($chunk = 1; $chunk <= $chunkCount; $chunk++) {
    $path = "{$locale}-{$module}-{$chunk}.json";
    if (!is_file($path)) {
        $errors[] = "missing chunk file: {$path}";
        continue;
    }
    $translations = json_decode((string)file_get_contents($path), true);
    if (!is_array($translations)) {
        $errors[] = "invalid JSON: {$path}";
        continue;
    }
    $expectedRows = array_slice($rows, ($chunk - 1) * $perChunk, $perChunk);
    $expectedKeys = array_map(static fn(array $row): string => (string)$row['key'], $expectedRows);
    $actualKeys = array_keys($translations);
    if ($expectedKeys !== $actualKeys) {
        $missing = array_diff($expectedKeys, $actualKeys);
        $extra = array_diff($actualKeys, $expectedKeys);
        if ($missing !== []) {
            $errors[] = "chunk {$chunk}: missing keys: " . implode(', ', array_slice($missing, 0, 10));
        }
        if ($extra !== []) {
            $errors[] = "chunk {$chunk}: extra keys: " . implode(', ', array_slice($extra, 0, 10));
        }
        if ($missing === [] && $extra === []) {
            $errors[] = "chunk {$chunk}: key order differs from source";
        }
        continue;
    }
    foreach ($expectedRows as $index => $row) {
        $key = (string)$row['key'];
        $translation = (string)$translations[$key];
        $rowNo = (int)$row['row'];
        if (trim($translation) === '') {
            $errors[] = "chunk {$chunk} row {$rowNo} key={$key}: empty translation";
            continue;
        }
        $expected = placeholders((string)$row['zh_CN'] . ' ' . (string)$row['en_US']);
        $actual = placeholders($translation);
        if ($expected !== $actual) {
            $errors[] = "chunk {$chunk} row {$rowNo} key={$key}: placeholder mismatch expected="
                . json_encode($expected, JSON_UNESCAPED_UNICODE)
                . ' actual=' . json_encode($actual, JSON_UNESCAPED_UNICODE);
        }
        $total++;
    }
}

if ($errors !== []) {
    echo "CHUNK_CHECK_FAIL errors=" . count($errors) . "\n";
    foreach (array_slice($errors, 0, 60) as $error) {
        echo '  ' . $error . "\n";
    }
    exit(1);
}

echo "CHUNK_CHECK_PASS locale={$locale} module={$module} chunks={$chunkCount} rows={$total}\n";
