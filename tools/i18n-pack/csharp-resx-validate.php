<?php

declare(strict_types=1);

/**
 * 校验 23 份收银端 C# 资源：键集合、空值、占位符、换行、XML 合法性、文字体系。
 *
 * 用法：
 *   php tools/i18n-pack/csharp-resx-validate.php
 *
 * 退出码 0 = 全部通过。
 */

const ROOT = __DIR__ . '/../..';
const RESX_DIR = ROOT . '/CashRegister';
const SHARED_DIR = ROOT . '/shared/i18n';

$failures = [];
$warnings = [];

/**
 * @return array{order: list<string>, values: array<string, string>}|null
 */
function load_resx(string $path): ?array
{
    $doc = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $loaded = $doc->load($path, LIBXML_NONET);
    $errors = libxml_get_errors();
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if (!$loaded) {
        fwrite(STDERR, 'XML_INVALID ' . basename($path) . ' ' . ($errors[0]->message ?? '') . "\n");
        return null;
    }
    $order = [];
    $values = [];
    foreach ($doc->getElementsByTagName('data') as $data) {
        $name = $data->getAttribute('name');
        if ($name === '') {
            continue;
        }
        if (isset($values[$name])) {
            fwrite(STDERR, 'DUPLICATE_KEY ' . basename($path) . ' ' . $name . "\n");
            return null;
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

/**
 * @param array<string, int> $a
 * @param array<string, int> $b
 */
function same_counts(array $a, array $b): bool
{
    return $a === $b;
}

$localesMeta = json_decode((string)file_get_contents(SHARED_DIR . '/locales.json'), true);
$metaByCode = [];
foreach ($localesMeta['locales'] as $entry) {
    $metaByCode[$entry['code']] = $entry;
}

$targets = [];
$targets['zh-CN'] = 'UiStrings.resx';
foreach (['zh-TW', 'en-US'] as $code) {
    $targets[$code] = 'UiStrings.' . $code . '.resx';
}
foreach ($metaByCode as $code => $entry) {
    if (in_array($code, ['zh-CN', 'zh-TW', 'en-US'], true)) {
        continue;
    }
    $targets[$code] = 'UiStrings.' . $code . '.resx';
}
ksort($targets);

if (count($targets) !== 23) {
    $failures[] = '资源语言应为 23 种，实际 ' . count($targets) . ' 种';
}

$neutral = load_resx(RESX_DIR . '/UiStrings.resx');
if ($neutral === null) {
    fwrite(STDERR, "FATAL 无法解析中性资源\n");
    exit(2);
}
$neutralKeys = $neutral['order'];
$neutralSet = array_flip($neutralKeys);
$neutralCount = count($neutralKeys);
if ($neutralCount < 1) {
    $failures[] = '中性资源为空';
}

$enHeader = substr((string)file_get_contents(RESX_DIR . '/UiStrings.en-US.resx'), 0,
    (int)strpos((string)file_get_contents(RESX_DIR . '/UiStrings.en-US.resx'), '<data'));
$en = load_resx(RESX_DIR . '/UiStrings.en-US.resx');
$enValues = $en['values'];

$scriptRules = [
    'ja-JP' => ['/[\x{3040}-\x{30FF}]/u', 0.40, 'Hiragana/Katakana'],
    'ko-KR' => ['/[\x{AC00}-\x{D7AF}]/u', 0.40, 'Hangul'],
    'ru-RU' => ['/[\x{0400}-\x{04FF}]/u', 0.40, 'Cyrillic'],
    'th-TH' => ['/[\x{0E00}-\x{0E7F}]/u', 0.40, 'Thai'],
    'lo-LA' => ['/[\x{0E80}-\x{0EFF}]/u', 0.40, 'Lao'],
    'km-KH' => ['/[\x{1780}-\x{17FF}]/u', 0.40, 'Khmer'],
    'my-MM' => ['/[\x{1000}-\x{109F}]/u', 0.40, 'Myanmar'],
    'bo-CN' => ['/[\x{0F00}-\x{0FFF}]/u', 0.40, 'Tibetan'],
    'ar-SA' => ['/[\x{0600}-\x{06FF}]/u', 0.40, 'Arabic'],
    'ug-CN' => ['/[\x{0600}-\x{06FF}]/u', 0.40, 'Arabic (Uyghur)'],
];

foreach ($targets as $code => $filename) {
    $path = RESX_DIR . '/' . $filename;
    if (!is_file($path)) {
        $failures[] = "{$code} 资源文件不存在：{$filename}";
        continue;
    }
    $resx = load_resx($path);
    if ($resx === null) {
        $failures[] = "{$code} XML 不合法或键重复";
        continue;
    }

    $keys = $resx['order'];
    $values = $resx['values'];
    if (count($keys) !== $neutralCount) {
        $failures[] = "{$code} 键数为 " . count($keys) . "（应为 {$neutralCount}）";
    }
    $missing = array_values(array_diff($neutralKeys, $keys));
    $extra = array_values(array_diff($keys, $neutralKeys));
    if ($missing !== []) {
        $failures[] = "{$code} 缺少键：" . implode(',', $missing);
    }
    if ($extra !== []) {
        $failures[] = "{$code} 多出键：" . implode(',', $extra);
    }

    $empty = 0;
    $placeholderMismatch = 0;
    $newlineMismatch = 0;
    $sameAsChinese = 0;
    $sameAsEnglish = 0;
    $scriptHits = 0;
    foreach ($neutralKeys as $key) {
        if (!array_key_exists($key, $values)) {
            continue;
        }
        $value = $values[$key];
        if (trim($value) === '') {
            $empty++;
            continue;
        }
        if (!same_counts(placeholder_counts($value), placeholder_counts($neutral['values'][$key]))) {
            $placeholderMismatch++;
        }
        $newlines = substr_count(str_replace(["\r\n", "\r"], "\n", $value), "\n");
        if ($newlines !== substr_count($neutral['values'][$key], "\n")) {
            $newlineMismatch++;
        }
        // 日语汉字词（人数 / 数量 / 品名 等）与中文源文相同属正常现象，不按未翻译处理。
        if (!in_array($code, ['zh-CN', 'zh-TW', 'ja-JP'], true) && $value === $neutral['values'][$key]) {
            $sameAsChinese++;
        }
        if ($value === ($enValues[$key] ?? null)) {
            $sameAsEnglish++;
        }
        if (isset($scriptRules[$code]) && preg_match($scriptRules[$code][0], $value)) {
            $scriptHits++;
        }
    }

    if ($empty > 0) {
        $failures[] = "{$code} 空值 {$empty} 个";
    }
    if ($placeholderMismatch > 0) {
        $failures[] = "{$code} 占位符不一致 {$placeholderMismatch} 个键";
    }
    if ($newlineMismatch > 0) {
        $failures[] = "{$code} 换行数不一致 {$newlineMismatch} 个键";
    }
    if ($sameAsChinese > 0) {
        $failures[] = "{$code} 有 {$sameAsChinese} 个键的译文与中文源文相同";
    }

    $header = substr((string)file_get_contents($path), 0, (int)strpos((string)file_get_contents($path), '<data'));
    if ($header !== $enHeader) {
        $failures[] = "{$code} resx 头/resheader 与 en-US 不一致";
    }

    if (isset($scriptRules[$code])) {
        [$pattern, $ratio, $label] = $scriptRules[$code];
        $actualRatio = $scriptHits / max(1, $neutralCount);
        if ($actualRatio < $ratio) {
            $failures[] = sprintf(
                '%s %s 文字覆盖率 %.1f%% 低于 %.0f%%',
                $code,
                $label,
                $actualRatio * 100,
                $ratio * 100
            );
        }
    } elseif ($code !== 'en-US') {
        $translatedRatio = ($neutralCount - $sameAsEnglish) / max(1, $neutralCount);
        if ($translatedRatio < 0.50) {
            $failures[] = sprintf(
                '%s 与英文完全相同 %d 个键（本地化覆盖率 %.1f%% 过低）',
                $code,
                $sameAsEnglish,
                $translatedRatio * 100
            );
        }
    }

    $meta = $metaByCode[$code] ?? null;
    $expectDirection = $meta['direction'] ?? 'ltr';
    if (!in_array($expectDirection, ['ltr', 'rtl'], true)) {
        $failures[] = "{$code} locales.json direction 非法";
    }

    echo sprintf(
        "LOCALE %-6s keys=%d empty=%d placeholders=%s newlines=%s same_zh=%d same_en=%d script=%s direction=%s status=%s\n",
        $code,
        count($keys),
        $empty,
        $placeholderMismatch === 0 ? 'ok' : 'FAIL',
        $newlineMismatch === 0 ? 'ok' : 'FAIL',
        $sameAsChinese,
        $sameAsEnglish,
        isset($scriptRules[$code])
            ? sprintf('%d/%d', $scriptHits, $neutralCount)
            : sprintf('n/a'),
        $expectDirection,
        $meta['status'] ?? '?'
    );
}

// RTL 必须且只必须为 ar-SA / ug-CN
foreach ($metaByCode as $code => $entry) {
    $expected = in_array($code, ['ar-SA', 'ug-CN'], true) ? 'rtl' : 'ltr';
    if (($entry['direction'] ?? '') !== $expected) {
        $failures[] = "locales.json {$code} direction 应为 {$expected}";
    }
}

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'FAIL ' . $failure . "\n");
    }
    fwrite(STDERR, 'RESX_VALIDATE_FAIL failures=' . count($failures) . "\n");
    exit(1);
}

    echo "RESX_VALIDATE_PASS locales=23 keys={$neutralCount}" . PHP_EOL;
