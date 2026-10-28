<?php

declare(strict_types=1);

namespace app\services\license;

final class LicensePayloadValidator
{
    public function validate(array $payload, int $catalogVersion): void
    {
        $licenseNo = $payload['licenseNo'] ?? null;
        $mode = $payload['deploymentMode'] ?? null;
        $licenseType = $payload['software']['licenseType'] ?? null;
        $sequence = $payload['sequence'] ?? null;
        $entitlements = $payload['entitlements'] ?? null;

        if (!is_string($licenseNo) || $licenseNo === ''
            || !in_array($mode, ['cloud', 'offline'], true)
            || !in_array($licenseType, ['trial', 'lifetime'], true)
            || !is_int($sequence) || $sequence < 1
            || !is_array($entitlements)) {
            throw new LicenseFailure('E_LICENSE_PAYLOAD_INVALID', 'Invalid license payload');
        }
        if ((int)($payload['catalogVersion'] ?? 0) !== $catalogVersion) {
            throw new LicenseFailure('E_LICENSE_CATALOG_MISMATCH', 'License catalogVersion mismatch');
        }

        $codes = [];
        foreach ($entitlements as $item) {
            if (!is_array($item) || !is_string($item['code'] ?? null)) {
                throw new LicenseFailure('E_LICENSE_ENTITLEMENT_INVALID', 'Invalid entitlement');
            }
            $codes[$item['code']] = true;
        }

        $baseCode = $licenseType === 'trial' ? 'base.trial' : 'base.lifetime';
        if (!isset($codes[$baseCode])) {
            throw new LicenseFailure('E_LICENSE_BASE_MISSING', 'Base entitlement missing');
        }
        $otherBase = $licenseType === 'trial' ? 'base.lifetime' : 'base.trial';
        if (isset($codes[$otherBase])) {
            throw new LicenseFailure('E_LICENSE_BASE_MISMATCH', 'Base entitlement mismatch');
        }
        if ($licenseType === 'trial'
            && (!isset($codes['scan_order']) || !isset($codes['tablet_seat']) || !isset($codes['kds_seat']))) {
            throw new LicenseFailure('E_LICENSE_TRIAL_INCOMPLETE', 'Trial entitlements are incomplete');
        }
    }
}
