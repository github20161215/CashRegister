<?php

declare(strict_types=1);

/**
 * 生成 20 种语言的 C# 原生 resx 与翻译对照 CSV。
 *
 * 用法：
 *   php tools/i18n-pack/csharp-resx-generate.php            # 写入
 *   php tools/i18n-pack/csharp-resx-generate.php --check    # 只校验是否最新（CI 用）
 *
 * 输入：
 *   tools/i18n-pack/csharp-UiStrings-source.csv             # 由 csharp-resx-export.php 生成
 *   tools/i18n-pack/csharp-UiStrings.shared-keys.json       # 已验收术语复用表
 *   tools/i18n-pack/csharp-UiStrings.translations-*.json    # 未命中术语的机器首轮译文
 *   shared/i18n/<locale>.json                               # 四端已上线译文
 *   CashRegister/UiStrings.en-US.resx                       # resx XML 结构模板
 *
 * 输出：
 *   tools/i18n-pack/csharp-UiStrings.<locale>.csv
 *   CashRegister/UiStrings.<locale>.resx
 *
 * 译文来源优先级：
 *   1. shared_key 命中的 shared/i18n 已验收术语（20 种语言一致复用）；
 *   2. translations-*.json 中的机器首轮译文（未经母语人工审校）。
 */

const ROOT = __DIR__ . '/../..';
const SOURCE_CSV = __DIR__ . '/csharp-UiStrings-source.csv';
const SHARED_MAP = __DIR__ . '/csharp-UiStrings.shared-keys.json';
const EN_RESX = ROOT . '/CashRegister/UiStrings.en-US.resx';
const SHARED_DIR = ROOT . '/shared/i18n';
const RESX_DIR = ROOT . '/CashRegister';
const TRANSLATION_FILES = [
    __DIR__ . '/csharp-UiStrings.translations-eu.json',
    __DIR__ . '/csharp-UiStrings.translations-latin.json',
    __DIR__ . '/csharp-UiStrings.translations-cjk-rtl.json',
    __DIR__ . '/csharp-UiStrings.translations-sea.json',
];

$checkOnly = in_array('--check', $argv, true);
$errors = [];

/**
 * @return array{order: list<string>, values: array<string, string>}
 */
function parse_resx(string $path): array
{
    $doc = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $loaded = $doc->load($path, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if (!$loaded) {
        fwrite(STDERR, "XML 无法解析：{$path}\n");
        exit(2);
    }
    $order = [];
    $values = [];
    foreach ($doc->getElementsByTagName('data') as $data) {
        $name = $data->getAttribute('name');
        if ($name === '') {
            continue;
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

function xml_escape(string $text): string
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $escaped = htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    return str_replace("\n", '&#10;', $escaped);
}

/**
 * @param array<string, mixed> $node
 */
function shared_value(array $node, string $path): ?string
{
    $cursor = $node;
    foreach (explode('.', $path) as $segment) {
        if (!is_array($cursor) || !array_key_exists($segment, $cursor)) {
            return null;
        }
        $cursor = $cursor[$segment];
    }
    return is_string($cursor) ? $cursor : null;
}

// ---------- 载入产物清单 ----------
$localesMeta = json_decode((string)file_get_contents(SHARED_DIR . '/locales.json'), true);
if (!is_array($localesMeta) || !isset($localesMeta['locales'])) {
    fwrite(STDERR, "locales.json 格式不正确\n");
    exit(2);
}
$targetLocales = [];
foreach ($localesMeta['locales'] as $locale) {
    if (($locale['code'] ?? '') !== 'zh-CN' && ($locale['code'] ?? '') !== 'zh-TW'
        && ($locale['code'] ?? '') !== 'en-US') {
        $targetLocales[] = $locale['code'];
    }
}
if (count($targetLocales) !== 20) {
    fwrite(STDERR, '目标语言应为 20 种，实际 ' . count($targetLocales) . " 种\n");
    exit(2);
}

$sourceHandle = fopen(SOURCE_CSV, 'rb');
if ($sourceHandle === false) {
    fwrite(STDERR, "缺少源表，请先运行 csharp-resx-export.php\n");
    exit(2);
}
$header = fgetcsv($sourceHandle, 0, ',', '"', '');
$header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$header[0]);
$expectedHeader = ['key', 'zh_CN', 'en_US', 'placeholders', 'newlines', 'shared_key', 'translation'];
if ($header !== $expectedHeader) {
    fwrite(STDERR, '源表表头不正确：' . json_encode($header, JSON_UNESCAPED_UNICODE) . "\n");
    exit(2);
}
$rows = [];
while (($row = fgetcsv($sourceHandle, 0, ',', '"', '')) !== false) {
    if ($row === [null]) {
        continue;
    }
    if (count($row) !== 7) {
        fwrite(STDERR, '源表行宽不正确：' . json_encode($row, JSON_UNESCAPED_UNICODE) . "\n");
        exit(2);
    }
    $rows[] = [
        'key' => (string)$row[0],
        'zh_CN' => (string)$row[1],
        'en_US' => (string)$row[2],
        'placeholders' => (string)$row[3],
        'newlines' => (int)$row[4],
        'shared_key' => (string)$row[5],
    ];
}
fclose($sourceHandle);
$rowCount = count($rows);
if ($rowCount < 1) {
    fwrite(STDERR, "source csv is empty");
    exit(2);
}

$sharedMap = [];
$decoded = json_decode((string)file_get_contents(SHARED_MAP), true);
if ($decoded !== null && isset($decoded['keys']) && is_array($decoded['keys'])) {
    $sharedMap = $decoded['keys'];
}

$explicit = [];
foreach (TRANSLATION_FILES as $file) {
    if (!is_file($file)) {
        fwrite(STDERR, "缺少译文文件：{$file}\n");
        exit(2);
    }
    $decoded = json_decode((string)file_get_contents($file), true);
    if (!is_array($decoded)) {
        fwrite(STDERR, "译文文件 JSON 无法解析：{$file}\n");
        exit(2);
    }
    foreach ($decoded as $locale => $entries) {
        if (!is_array($entries)) {
            continue;
        }
        $explicit[$locale] = array_merge($explicit[$locale] ?? [], $entries);
    }
}

$sharedNodes = [];
foreach ($targetLocales as $locale) {
    $path = SHARED_DIR . '/' . $locale . '.json';
    if (!is_file($path)) {
        fwrite(STDERR, "缺少四端共享译文：{$path}\n");
        exit(2);
    }
    $sharedNodes[$locale] = json_decode((string)file_get_contents($path), true);
}

$enTemplate = (string)file_get_contents(EN_RESX);
$baseHeader = substr($enTemplate, 0, (int)strpos($enTemplate, '<data'));

$report = [];
$stale = 0;

foreach ($targetLocales as $locale) {
    $translations = [];
    $resolvedShared = 0;

    foreach ($rows as $row) {
        $key = $row['key'];
        $value = null;
        $sharedKey = $sharedMap[$key] ?? '';
        if ($sharedKey !== '') {
            $value = shared_value($sharedNodes[$locale], $sharedKey);
            if ($value === null || trim($value) === '') {
                $errors[] = "{$locale} {$key} 复用术语 {$sharedKey} 缺失或为空";
            } else {
                $resolvedShared++;
            }
        }
        if ($value === null) {
            $value = $explicit[$locale][$key] ?? null;
            if ($value === null) {
                $errors[] = "{$locale} {$key} 缺少译文";
                continue;
            }
        }

        if (trim($value) === '') {
            $errors[] = "{$locale} {$key} 译文为空";
            continue;
        }
        // 日语汉字词与中文源文相同属正常，不视为未翻译。
        if ($locale !== 'ja-JP' && $value === $row['zh_CN']) {
            $errors[] = "{$locale} {$key} 译文与原中文相同";
        }

        $actualNumbers = array_filter(
            placeholder_counts($value),
            static fn (string $token): bool => (bool)preg_match('/^\{\d+\}$/', $token),
            ARRAY_FILTER_USE_KEY
        );
        $expectedNumbers = [];
        foreach (array_filter(
            array_keys(placeholder_counts($row['zh_CN'])),
            static fn (string $token): bool => (bool)preg_match('/^\{\d+\}$/', $token)
        ) as $token) {
            $expectedNumbers[$token] = placeholder_counts($row['zh_CN'])[$token];
        }
        ksort($actualNumbers, SORT_NATURAL);
        ksort($expectedNumbers, SORT_NATURAL);
        if ($actualNumbers !== $expectedNumbers) {
            $errors[] = "{$locale} {$key} 占位符不一致：" . json_encode($actualNumbers)
                . ' vs ' . json_encode($expectedNumbers);
        }
        $newlines = substr_count(str_replace(["\r\n", "\r"], "\n", $value), "\n");
        if ($newlines !== $row['newlines']) {
            $errors[] = "{$locale} {$key} 换行数 {$newlines}，应为 {$row['newlines']}";
        }

        $translations[$key] = $value;
    }

    if (count($translations) !== $rowCount) {
        $errors[] = "{$locale} 仅生成 " . count($translations) . " 条译文（应为 {$rowCount}）";
        continue;
    }

    // ---- 写对照 CSV ----
    $csvPath = __DIR__ . '/csharp-UiStrings.' . $locale . '.csv';
    $csvStream = fopen('php://temp', 'w+b');
    fputcsv($csvStream, $expectedHeader, ',', '"', '');
    foreach ($rows as $row) {
        fputcsv($csvStream, [
            $row['key'],
            $row['zh_CN'],
            $row['en_US'],
            $row['placeholders'],
            $row['newlines'],
            $row['shared_key'],
            $translations[$row['key']],
        ], ',', '"', '');
    }
    rewind($csvStream);
    $csv = stream_get_contents($csvStream);
    fclose($csvStream);

    // ---- 写 resx（复制英文 resx 结构，仅替换 value）----
    $resx = $enTemplate;
    foreach ($rows as $row) {
        $needle = '<data name="' . $row['key'] . '"><value>';
        $start = strpos($resx, $needle);
        if ($start === false) {
            $errors[] = "{$locale} resx 模板缺少键 {$row['key']}";
            continue;
        }
        $valueStart = $start + strlen($needle);
        $end = strpos($resx, '</value></data>', $valueStart);
        if ($end === false) {
            $errors[] = "{$locale} resx 模板键 {$row['key']} 结构异常";
            continue;
        }
        $resx = substr($resx, 0, $valueStart) . xml_escape($translations[$row['key']])
            . substr($resx, $end);
    }
    $resxPath = RESX_DIR . '/UiStrings.' . $locale . '.resx';

    foreach ([[$csvPath, $csv], [$resxPath, $resx]] as [$path, $content]) {
        $current = is_file($path) ? (string)file_get_contents($path) : null;
        if ($current !== $content) {
            $stale++;
            if ($checkOnly) {
                fwrite(STDERR, 'STALE ' . $path . "\n");
            } else {
                file_put_contents($path, $content);
            }
        }
    }

    $report[$locale] = [
        'keys' => count($translations),
        'shared' => $resolvedShared,
        'explicit' => $rowCount - $resolvedShared,
        'placeholders' => 'ok',
        'newlines' => 'ok',
        'resx' => $resxPath,
        'csv' => $csvPath,
    ];
}

if ($errors !== []) {
    foreach ($errors as $error) {
        fwrite(STDERR, 'ERROR ' . $error . "\n");
    }
    exit(1);
}

if ($checkOnly) {
    if ($stale > 0) {
        exit(1);
    }
    echo "RESX_GENERATE_PASS locales=" . count($targetLocales) . " keys={$rowCount}" . PHP_EOL;
    exit(0);
}

    echo "RESX_GENERATE_PASS locales=" . count($targetLocales) . " keys={$rowCount}" . PHP_EOL;
foreach ($report as $locale => $info) {
    echo sprintf(
        "  %-7s keys=%d shared=%d explicit=%d\n",
        $locale,
        $info['keys'],
        $info['shared'],
        $info['explicit']
    );
}
