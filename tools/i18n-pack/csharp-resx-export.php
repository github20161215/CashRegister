<?php

declare(strict_types=1);

/**
 * 导出收银端 C# 原生资源源表（简体中文源 + 英文参考）。
 *
 * 用法：
 *   php tools/i18n-pack/csharp-resx-export.php
 *
 * 输出：
 *   tools/i18n-pack/csharp-UiStrings-source.csv
 *
 * 列：
 *   key,zh_CN,en_US,placeholders,newlines,shared_key,translation
 *
 * - zh_CN 取自 CashRegister/UiStrings.resx（中性资源，简体中文源文）。
 * - en_US 取自 CashRegister/UiStrings.en-US.resx（英文参考）。
 * - placeholders 形如 {0}x2;{1}x1，空表示无占位符。
 * - newlines 是原文中换行实体 &#10; 的数量。
 * - shared_key 指向 shared/i18n 已验收术语键（可空）。
 * - translation 留给翻译阶段填写，源表为空。
 *
 * 固定 148 行；键集合必须与两份 resx 完全一致。
 */

const ROOT = __DIR__ . '/../..';
const ZH_RESX = ROOT . '/CashRegister/UiStrings.resx';
const EN_RESX = ROOT . '/CashRegister/UiStrings.en-US.resx';
const SHARED_MAP = __DIR__ . '/csharp-UiStrings.shared-keys.json';
const OUT_CSV = __DIR__ . '/csharp-UiStrings-source.csv';

/**
 * @return array{order: list<string>, values: array<string, string>}
 */
function parse_resx(string $path): array
{
    if (!is_file($path)) {
        fwrite(STDERR, "缺少资源文件：{$path}\n");
        exit(2);
    }

    $doc = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $loaded = $doc->load($path, LIBXML_NONET);
    $errors = libxml_get_errors();
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    if (!$loaded) {
        $detail = $errors === [] ? 'unknown' : trim($errors[0]->message);
        fwrite(STDERR, "XML 无法解析：{$path}（{$detail}）\n");
        exit(2);
    }

    $order = [];
    $values = [];
    foreach ($doc->getElementsByTagName('data') as $data) {
        $name = $data->getAttribute('name');
        if ($name === '') {
            continue;
        }
        if (isset($values[$name])) {
            fwrite(STDERR, "资源键重复：{$name}（{$path}）\n");
            exit(2);
        }
        $value = '';
        foreach ($data->childNodes as $child) {
            if ($child instanceof DOMElement && $child->tagName === 'value') {
                $value = $child->textContent;
                break;
            }
        }
        $order[] = $name;
        $values[$name] = $value;
    }

    return ['order' => $order, 'values' => $values];
}

/**
 * @return array<string, int>
 */
function placeholder_counts(string $text): array
{
    $counts = [];
    if (preg_match_all('/\{[A-Za-z0-9_]+\}/', $text, $matches)) {
        foreach ($matches[0] as $token) {
            $counts[$token] = ($counts[$token] ?? 0) + 1;
        }
    }
    ksort($counts, SORT_NATURAL);
    return $counts;
}

function placeholder_text(string $text): string
{
    $parts = [];
    foreach (placeholder_counts($text) as $token => $count) {
        $parts[] = $token . 'x' . $count;
    }
    return implode(';', $parts);
}

$zh = parse_resx(ZH_RESX);
$en = parse_resx(EN_RESX);

$expectedKeys = count($zh['order']);
if ($expectedKeys < 1) {
    fwrite(STDERR, "Chinese resx is empty");
    exit(2);
}
if ($zh['order'] !== $en['order']) {
    $missingEn = array_values(array_diff($zh['order'], $en['order']));
    $missingZh = array_values(array_diff($en['order'], $zh['order']));
    fwrite(STDERR, '中英文资源键集合/顺序不一致：en 缺 ' . implode(',', $missingEn)
        . '；zh 缺 ' . implode(',', $missingZh) . "\n");
    exit(2);
}

$sharedMap = [];
if (is_file(SHARED_MAP)) {
    $decoded = json_decode((string)file_get_contents(SHARED_MAP), true);
    if (!is_array($decoded) || !isset($decoded['keys']) || !is_array($decoded['keys'])) {
        fwrite(STDERR, "shared-keys.json 格式不正确\n");
        exit(2);
    }
    $sharedMap = $decoded['keys'];
}
foreach (array_keys($sharedMap) as $key) {
    if (!isset($zh['values'][$key])) {
        fwrite(STDERR, "shared-keys.json 含未知资源键：{$key}\n");
        exit(2);
    }
}

$fh = fopen(OUT_CSV, 'wb');
if ($fh === false) {
    fwrite(STDERR, "无法写入 {$OUT_CSV}\n");
    exit(2);
}
fputcsv($fh, ['key', 'zh_CN', 'en_US', 'placeholders', 'newlines', 'shared_key', 'translation'], ',', '"', '');

$rows = 0;
foreach ($zh['order'] as $key) {
    $zhValue = $zh['values'][$key];
    $enValue = $en['values'][$key];
    if (trim($zhValue) === '') {
        fwrite(STDERR, "简体中文值为空：{$key}\n");
        exit(2);
    }
    if (trim($enValue) === '') {
        fwrite(STDERR, "英文值为空：{$key}\n");
        exit(2);
    }
    fputcsv($fh, [
        $key,
        $zhValue,
        $enValue,
        placeholder_text($zhValue),
        substr_count($zhValue, "\n"),
        $sharedMap[$key] ?? '',
        '',
    ], ',', '"', '');
    $rows++;
}
fclose($fh);

if ($rows !== $expectedKeys) {
    fwrite(STDERR, "row count {$rows}, expected {$expectedKeys}");
    exit(2);
}

echo 'RESX_EXPORT_PASS keys=' . $rows
    . ' shared=' . count($sharedMap)
    . ' out=' . OUT_CSV . "\n";
