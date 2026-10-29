<?php

declare(strict_types=1);

/**
 * Export a translation batch from a translator CSV.
 *
 * Usage:
 *   php tools/i18n-pack/export_batch.php <source.csv> <module[,module...]> <out.json>
 *
 * The CSV columns are: key,module,zh_CN,en_US,placeholders,translation
 * Only rows whose module is in the list are exported. The output is a JSON
 * object keyed by `key` so the translation step can fill `translation`.
 */

if ($argc < 4) {
    fwrite(STDERR, "Usage: php export_batch.php <source.csv> <module[,module...]> <out.json>\n");
    exit(2);
}

[, $source, $moduleArg, $out] = $argv;
$modules = array_values(array_filter(array_map('trim', explode(',', $moduleArg))));
if ($modules === []) {
    fwrite(STDERR, "No modules given\n");
    exit(2);
}

$fh = fopen($source, 'rb');
if ($fh === false) {
    fwrite(STDERR, "Cannot open source: {$source}\n");
    exit(2);
}

$header = fgetcsv($fh, 0, ',', '"', '');
if ($header === false) {
    fwrite(STDERR, "Empty source\n");
    exit(2);
}
$header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$header[0]);
$expected = ['key', 'module', 'zh_CN', 'en_US', 'placeholders', 'translation'];
if ($header !== $expected) {
    fwrite(STDERR, 'Unexpected header: ' . json_encode($header, JSON_UNESCAPED_UNICODE) . "\n");
    exit(2);
}

$rows = [];
$rowNo = 0;
while (($row = fgetcsv($fh, 0, ',', '"', '')) !== false) {
    if ($row === [null]) {
        continue;
    }
    $rowNo++;
    if (count($row) !== 6) {
        fwrite(STDERR, "Row {$rowNo} has " . count($row) . " columns\n");
        exit(2);
    }
    $module = (string)$row[1];
    if (!in_array($module, $modules, true)) {
        continue;
    }
    $rows[] = [
        'row' => $rowNo,
        'key' => (string)$row[0],
        'module' => $module,
        'zh_CN' => (string)$row[2],
        'en_US' => (string)$row[3],
        'placeholders' => (string)$row[4],
    ];
}
fclose($fh);

$payload = [
    'source' => $source,
    'modules' => $modules,
    'count' => count($rows),
    'rows' => $rows,
];
file_put_contents(
    $out,
    json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n"
);

echo 'EXPORTED ' . count($rows) . ' rows -> ' . $out . "\n";
