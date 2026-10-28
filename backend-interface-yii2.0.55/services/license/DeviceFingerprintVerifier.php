<?php

declare(strict_types=1);

namespace app\services\license;

final class DeviceFingerprintVerifier
{
    /**
     * @param array<string,string> $currentComponents component => sha256 hex
     * @param array{version?:int,matchMin?:int,components?:array<string,string>} $expected
     */
    public function verify(array $currentComponents, array $expected): bool
    {
        $expectedComponents = (array)($expected['components'] ?? []);
        $matchMin = (int)($expected['matchMin'] ?? 0);
        if ($matchMin < 1 || $matchMin > count($expectedComponents)) {
            throw new LicenseFailure('E_LICENSE_FINGERPRINT_POLICY', 'Invalid fingerprint match policy');
        }

        $matched = 0;
        foreach ($expectedComponents as $name => $hash) {
            $current = $currentComponents[$name] ?? null;
            if (is_string($current) && is_string($hash) && $hash !== ''
                && hash_equals(strtolower($hash), strtolower($current))) {
                $matched++;
            }
        }
        return $matched >= $matchMin;
    }
}
