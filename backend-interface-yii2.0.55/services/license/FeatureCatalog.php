<?php

declare(strict_types=1);

namespace app\services\license;

final class FeatureCatalog
{
    private array $catalog;

    public function __construct(
        string $catalogPath,
        private readonly int $minSupportedVersion = 1,
        private readonly int $maxSupportedVersion = 1
    ) {
        $raw = @file_get_contents($catalogPath);
        if ($raw === false) {
            throw new LicenseFailure('E_LICENSE_CATALOG_MISSING', 'Feature catalog missing');
        }
        try {
            $this->catalog = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new LicenseFailure('E_LICENSE_CATALOG_INVALID', $e->getMessage());
        }

        $version = $this->catalog['catalogVersion'] ?? null;
        if (!is_int($version) || $version < $this->minSupportedVersion || $version > $this->maxSupportedVersion) {
            throw new LicenseFailure('E_LICENSE_CATALOG_UNSUPPORTED', 'Unsupported feature catalog version', [
                'catalogVersion' => $version,
            ]);
        }
    }

    public function version(): int
    {
        return (int)$this->catalog['catalogVersion'];
    }

    /**
     * @param array<string,array{status:string,quantity:int}> $entitlements
     */
    public function check(string $featureCode, array $entitlements): bool
    {
        $feature = $this->catalog['features'][$featureCode] ?? null;
        if (!is_array($feature)) {
            throw new LicenseFailure('E_LICENSE_FEATURE_UNKNOWN', 'Unknown licensed feature', [
                'feature' => $featureCode,
            ]);
        }
        if (($feature['alwaysEnabled'] ?? false) === true) {
            return true;
        }

        foreach ((array)($feature['requiresAll'] ?? []) as $code) {
            if (!$this->matches((string)$code, $entitlements)) {
                return false;
            }
        }
        $any = (array)($feature['requiresAny'] ?? []);
        if ($any !== [] && !$this->matchesAny($any, $entitlements)) {
            return false;
        }
        return true;
    }

    /**
     * Direct (non-virtual) entitlement codes referenced by a feature. Used to
     * return an accurate expired/revoked error instead of a generic denial.
     *
     * @return list<string>
     */
    public function directRequirements(string $featureCode): array
    {
        $feature = $this->catalog['features'][$featureCode] ?? null;
        if (!is_array($feature)) {
            return [];
        }
        return array_values(array_unique(array_merge(
            (array)($feature['requiresAll'] ?? []),
            (array)($feature['requiresAny'] ?? [])
        )));
    }

    private function matches(string $code, array $entitlements): bool
    {
        $virtual = $this->catalog['virtualEntitlements'][$code] ?? null;
        if (is_array($virtual)) {
            $validStates = (array)($virtual['validStates'] ?? ['active', 'grace']);
            if (isset($virtual['anyOf'])) {
                foreach ((array)$virtual['anyOf'] as $candidate) {
                    if ($this->stateMatches((string)$candidate, $validStates, $entitlements)) {
                        return true;
                    }
                }
                return false;
            }
            if (isset($virtual['allOf'])) {
                foreach ((array)$virtual['allOf'] as $candidate) {
                    if (!$this->stateMatches((string)$candidate, $validStates, $entitlements)) {
                        return false;
                    }
                }
                return true;
            }
            return false;
        }
        return $this->stateMatches($code, ['active', 'grace'], $entitlements);
    }

    private function matchesAny(array $codes, array $entitlements): bool
    {
        foreach ($codes as $code) {
            if ($this->matches((string)$code, $entitlements)) {
                return true;
            }
        }
        return false;
    }

    private function stateMatches(string $code, array $validStates, array $entitlements): bool
    {
        $row = $entitlements[$code] ?? null;
        return is_array($row)
            && in_array((string)($row['status'] ?? ''), $validStates, true)
            && (int)($row['quantity'] ?? 0) > 0;
    }
}
