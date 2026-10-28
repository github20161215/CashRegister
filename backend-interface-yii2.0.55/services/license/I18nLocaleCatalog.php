<?php

declare(strict_types=1);

namespace app\services\license;

final class I18nLocaleCatalog
{
    private array $locales = [];

    public function __construct(string $metadataPath)
    {
        $raw = @file_get_contents($metadataPath);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || !is_array($data['locales'] ?? null)) {
            throw new LicenseFailure('E_I18N_CATALOG_INVALID', 'Invalid i18n locale catalog');
        }
        foreach ($data['locales'] as $locale) {
            if (is_array($locale) && is_string($locale['code'] ?? null)) {
                $this->locales[(string)$locale['code']] = $locale;
            }
        }
        if ($this->locales === []) {
            throw new LicenseFailure('E_I18N_CATALOG_EMPTY', 'No i18n locales configured');
        }
    }

    public function normalize(string $locale, string $fallback = 'zh-CN'): string
    {
        $locale = trim($locale);
        if (isset($this->locales[$locale])) {
            return $locale;
        }
        $base = strtolower((string)preg_split('/[-_]/', $locale)[0]);
        foreach (array_keys($this->locales) as $code) {
            if (strtolower((string)preg_split('/[-_]/', $code)[0]) === $base) {
                return $code;
            }
        }
        return isset($this->locales[$fallback]) ? $fallback : (string)array_key_first($this->locales);
    }

    public function all(): array
    {
        return array_values($this->locales);
    }
}
