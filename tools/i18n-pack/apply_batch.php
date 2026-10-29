<?php

declare(strict_types=1);

/**
 * Apply a translation map to a translator CSV.
 *
 * Usage:
 *   php tools/i18n-pack/apply_batch.php <source.csv> <translations.json> <out.csv>
 *
 * translations.json is a flat object: { "<key>": "<translation>", ... }
 * Only the `translation` column is changed. Columns, row order, row count,
 * BOM and CRLF row endings are preserved. All fields are quoted like the
 * source pack.
 */

if ($argc < 4) {
    fwrite(STDERR, "Usage: php apply_batch.php <source.csv> <translations.json> <out.csv>\n");
    exit(2);
}

[, $source, $translationsPath, $out] = $argv;
$translations = json_decode((string)file_get_contents($translationsPath), true);
if (!is_array($translations)) {
    fwrite(STDERR, "Invalid translations JSON: {$translationsPath}\n");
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

$outFh = fopen($out, 'wb');
if ($outFh === false) {
    fwrite(STDERR, "Cannot write output: {$out}\n");
    exit(2);
}

$quote = static function (string $value): string {
    return '"' . str_replace('"', '""', $value) . '"';
};
$writeRow = static function (array $row) use ($outFh, $quote): void {
    fwrite($outFh, implode(',', array_map($quote, $row)) . "\r\n");
};

fwrite($outFh, "\xEF\xBB\xBF" . implode(',', $header) . "\r\n");

$rowNo = 0;
$used = [];
$changed = 0;
while (($row = fgetcsv($fh, 0, ',', '"', '')) !== false) {
    if ($row === [null]) {
        continue;
    }
    $rowNo++;
    if (count($row) !== 6) {
        fwrite(STDERR, "Row {$rowNo} has " . count($row) . " columns\n");
        exit(2);
    }
    $key = (string)$row[0];
    if (array_key_exists($key, $translations)) {
        if (array_key_exists($key, $used)) {
            fwrite(STDERR, "Duplicate translation key: {$key}\n");
            exit(2);
        }
        $used[$key] = true;
        $translation = str_replace(["\r\n", "\r"], "\n", (string)$translations[$key]);
        if (trim($translation) === '') {
            fwrite(STDERR, "Empty translation for filled key: {$key}\n");
            exit(2);
        }
        $row[5] = $translation;
        $changed++;
    }
    $writeRow($row);
}
fclose($fh);
fclose($outFh);

$unknown = array_diff(array_keys($translations), array_keys($used));
if ($unknown !== []) {
    fwrite(STDERR, 'Translations contain unknown keys: ' . implode(', ', array_slice($unknown, 0, 20)) . "\n");
    exit(2);
}

echo "APPLIED {$changed} translations -> {$out}\n";
