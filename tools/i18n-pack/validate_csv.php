<?php

declare(strict_types=1);

/**
 * Validate a filled translator CSV against its source.
 *
 * Usage:
 *   php tools/i18n-pack/validate_csv.php <source.csv> <out.csv> [module[,module...]]
 *
 * With modules, every row in those modules must have a non-empty translation.
 * Without modules, every row must have a non-empty translation.
 *
 * Checks:
 *   - exact header and 6 columns
 *   - same row count and key order
 *   - key/module/zh_CN/en_US/placeholders unchanged
 *   - translation non-empty (for selected modules)
 *   - placeholder set in translation equals the source zh_CN/en_US set
 *   - no CR/LF changes in non-translation fields
 */

if ($argc < 3) {
    fwrite(STDERR, "Usage: php validate_csv.php <source.csv> <out.csv> [module[,module...]]\n");
    exit(2);
}

[, $source, $out] = $argv;
$modules = [];
if (isset($argv[3]) && trim($argv[3]) !== '') {
    $modules = array_values(array_filter(array_map('trim', explode(',', $argv[3]))));
}

function readCsv(string $path): array
{
    $fh = fopen($path, 'rb');
    if ($fh === false) {
        throw new RuntimeException("Cannot open {$path}");
    }
    $header = fgetcsv($fh, 0, ',', '"', '');
    if ($header === false) {
        throw new RuntimeException("Empty CSV {$path}");
    }
    $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$header[0]);
    $rows = [];
    while (($row = fgetcsv($fh, 0, ',', '"', '')) !== false) {
        if ($row === [null]) {
            continue;
        }
        $rows[] = $row;
    }
    fclose($fh);
    return ['header' => $header, 'rows' => $rows];
}

function placeholders(string $value): array
{
    preg_match_all('/\{[A-Za-z0-9_]+\}|%[sd]|\{\{[^}]+\}\}|<[^>]+>/', $value, $matches);
    $set = array_values(array_unique($matches[0]));
    sort($set);
    return $set;
}

$expectedHeader = ['key', 'module', 'zh_CN', 'en_US', 'placeholders', 'translation'];
$src = readCsv($source);
$dst = readCsv($out);
$errors = [];

if ($src['header'] !== $expectedHeader) {
    $errors[] = 'source header mismatch: ' . json_encode($src['header'], JSON_UNESCAPED_UNICODE);
}
if ($dst['header'] !== $expectedHeader) {
    $errors[] = 'output header mismatch: ' . json_encode($dst['header'], JSON_UNESCAPED_UNICODE);
}
if (count($src['rows']) !== count($dst['rows'])) {
    $errors[] = 'row count mismatch: source=' . count($src['rows']) . ' output=' . count($dst['rows']);
}

$limit = min(count($src['rows']), count($dst['rows']));
$filled = 0;
$required = 0;
for ($i = 0; $i < $limit; $i++) {
    $s = $src['rows'][$i];
    $d = $dst['rows'][$i];
    $rowNo = $i + 1;
    if (count($s) !== 6 || count($d) !== 6) {
        $errors[] = "row {$rowNo}: column count source=" . count($s) . ' output=' . count($d);
        continue;
    }
    for ($c = 0; $c < 5; $c++) {
        if ((string)$s[$c] !== (string)$d[$c]) {
            $errors[] = "row {$rowNo} key={$s[0]} column " . ($c + 1) . ' changed';
        }
    }
    if ((string)$s[0] !== (string)$d[0]) {
        $errors[] = "row {$rowNo}: key order changed";
    }
    $module = (string)$s[1];
    $mustFill = $modules === [] || in_array($module, $modules, true);
    $translation = (string)$d[5];
    if ($mustFill) {
        $required++;
        if (trim($translation) === '') {
            $errors[] = "row {$rowNo} key={$s[0]}: empty translation";
        } else {
            $filled++;
        }
        $expected = placeholders((string)$s[2] . ' ' . (string)$s[3]);
        $actual = placeholders($translation);
        if ($expected !== $actual) {
            $errors[] = "row {$rowNo} key={$s[0]}: placeholder mismatch expected="
                . json_encode($expected, JSON_UNESCAPED_UNICODE)
                . ' actual=' . json_encode($actual, JSON_UNESCAPED_UNICODE);
        }
    }
}

if ($errors !== []) {
    echo "VALIDATE_FAIL errors=" . count($errors) . "\n";
    foreach (array_slice($errors, 0, 50) as $error) {
        echo '  ' . $error . "\n";
    }
    exit(1);
}

echo "VALIDATE_PASS rows=" . count($dst['rows']) . " required={$required} filled={$filled}\n";
