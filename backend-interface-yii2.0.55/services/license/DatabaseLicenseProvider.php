<?php

declare(strict_types=1);

namespace app\services\license;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

final class DatabaseLicenseProvider implements LicenseProviderInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly FeatureCatalog $catalog,
        private readonly LicenseVerifier $verifier,
        private readonly LicensePayloadValidator $payloadValidator,
        private readonly DeviceSeatService $seats,
        private readonly ?LicenseRentalService $rentals = null,
        private readonly ?LicenseRevocationService $revocations = null,
        private readonly ?LicenseClock $clock = null,
        private readonly array $currentFingerprintComponents = [],
        private readonly ?DeviceFingerprintVerifier $fingerprints = null
    ) {
    }

    public function getSnapshot(LicenseScope $scope): array
    {
        $licenses = $this->loadLicenses($scope);
        $hadLicenses = $licenses !== [];
        // An inactive newest license is an explicit off state. Do not fall
        // back to an older active row: that would silently resurrect a license
        // the operator disabled. The snapshot becomes not_activated.
        if ($licenses !== [] && (string)($licenses[0]['status'] ?? '') === 'inactive') {
            $licenses = [];
            $hadLicenses = false;
        }
        $issuedAtFloor = $this->latestIssuedAt($licenses);
        $clockSnapshot = $this->clock?->observe($issuedAtFloor);
        $nowTs = $clockSnapshot !== null
            ? (int)strtotime((string)$clockSnapshot['effectiveNow'])
            : time();

        if ($this->revocations !== null) {
            $licenses = array_values(array_filter($licenses, function (array $license) use ($scope): bool {
                return !$this->revocations->isRevoked($scope, (string)$license['license_no']);
            }));
        }
        $rental = $this->rentals?->current($scope);
        if ($rental !== null && !in_array((string)($rental['status'] ?? ''), ['active', 'grace'], true)) {
            $rental = null;
        }
        if ($rental !== null && $this->revocations !== null
            && $this->revocations->isRevoked($scope, (string)$rental['licenseNo'])) {
            $rental = null;
        }

        $fingerprintMismatch = false;
        if ($licenses !== [] && $rental === null
            && $scope->deploymentMode === 'offline'
            && $this->fingerprints !== null
            && $this->currentFingerprintComponents !== []) {
            $matched = [];
            foreach ($licenses as $license) {
                $payload = json_decode((string)$license['payload_json'], true);
                $fingerprint = is_array($payload) ? ($payload['hardwareFingerprint'] ?? null) : null;
                if (!is_array($fingerprint)
                    || !$this->fingerprints->verify($this->currentFingerprintComponents, $fingerprint)) {
                    continue;
                }
                $matched[] = $license;
            }
            if ($matched === []) {
                $fingerprintMismatch = true;
            } else {
                $licenses = $matched;
            }
        }

        if ($licenses === [] && $rental === null) {
            return [
                'scope' => $scope->key(),
                'status' => $fingerprintMismatch
                    ? 'fingerprint_mismatch'
                    : ($hadLicenses ? 'revoked' : 'not_activated'),
                'license' => null,
                'entitlements' => [],
                'catalogVersion' => $this->catalog->version(),
                'clock' => $clockSnapshot,
                'fingerprintMatched' => !$fingerprintMismatch,
                'effectiveNow' => $clockSnapshot['effectiveNow'] ?? gmdate('Y-m-d\TH:i:s\Z'),
            ];
        }

        $ids = array_map(static fn(array $row): int => (int)$row['id'], $licenses);
        $rows = [];
        foreach ($licenses as $license) {
            foreach ($this->loadEntitlements((int)$license['id']) as $entitlement) {
                $entitlement['code'] = (string)$entitlement['entitlement_code'];
                $entitlement['quantity'] = (int)$entitlement['quantity'];
                $entitlement['status'] = $this->effectiveStatus($license, $entitlement, $nowTs);
                $entitlement['validUntil'] = $entitlement['valid_until'] ?: $license['valid_until'];
                $entitlement['sourceSequence'] = (int)$license['sequence'];
                $rows[] = $entitlement;
            }
        }
        $entitlements = (new EntitlementProjector())->project($rows);
        $latest = $licenses[0] ?? null;

        if ($rental !== null) {
            foreach ($rental['entitlements'] as $code => $entitlement) {
                $entitlements[(string)$code] = $entitlement;
            }
        }

        $baseStatus = null;
        foreach (['base.lifetime', 'base.trial'] as $baseCode) {
            if (isset($entitlements[$baseCode])) {
                $baseStatus = (string)$entitlements[$baseCode]['status'];
                break;
            }
        }

        $status = 'active';
        if ($fingerprintMismatch) {
            $status = 'fingerprint_mismatch';
        } elseif ($baseStatus === 'inactive') {
            // An explicitly inactive base entitlement is not "active with a
            // missing feature"; it means the license is not activated.
            $status = 'not_activated';
        } elseif ($latest !== null && (string)$latest['status'] === 'suspended') {
            $status = 'suspended';
        } elseif ($clockSnapshot !== null && ($clockSnapshot['anomaly'] ?? false) === true) {
            $status = 'clock_anomaly';
        } elseif (in_array($baseStatus, ['expired', 'revoked', 'suspended'], true)) {
            $status = (string)$baseStatus;
        } elseif ($baseStatus === 'grace') {
            $status = 'grace';
        } elseif ($rental !== null) {
            $status = (string)$rental['status'];
        }

        return [
            'scope' => $scope->key(),
            'status' => $status,
            'license' => $latest !== null ? [
                'id' => (int)$latest['id'],
                'licenseNo' => (string)$latest['license_no'],
                'sequence' => (int)$latest['sequence'],
                'catalogVersion' => (int)$latest['catalog_version'],
                'validFrom' => $latest['valid_from'],
                'validUntil' => $latest['valid_until'],
                'perpetual' => (bool)$latest['perpetual'],
            ] : [
                'id' => 0,
                'licenseNo' => (string)$rental['licenseNo'],
                'sequence' => (int)$rental['sequence'],
                'catalogVersion' => $this->catalog->version(),
                'validFrom' => $rental['issuedAt'],
                'validUntil' => $rental['expiresAt'],
                'perpetual' => false,
            ],
            'entitlements' => $entitlements,
            'catalogVersion' => $this->catalog->version(),
            'licenseIds' => $ids,
            'rental' => $rental,
            'clock' => $clockSnapshot,
            'fingerprintMatched' => !$fingerprintMismatch,
            'effectiveNow' => $clockSnapshot['effectiveNow'] ?? gmdate('Y-m-d\TH:i:s\Z'),
        ];
    }

    public function getFeatureCatalog(): FeatureCatalog
    {
        return $this->catalog;
    }

    public function getEntitlement(LicenseScope $scope, string $code): ?array
    {
        return $this->getSnapshot($scope)['entitlements'][$code] ?? null;
    }

    public function checkFeature(LicenseScope $scope, string $featureCode): void
    {
        $snapshot = $this->getSnapshot($scope);
        $status = (string)($snapshot['status'] ?? 'not_activated');
        if ($status === 'not_activated') {
            throw new LicenseFailure('E_LICENSE_NOT_ACTIVATED', 'License is not activated', ['status' => $status]);
        }
        if ($status === 'revoked') {
            throw new LicenseFailure('E_LICENSE_REVOKED', 'License is revoked', ['status' => $status]);
        }
        if ($status === 'suspended') {
            throw new LicenseFailure('E_LICENSE_SUSPENDED', 'License is suspended', ['status' => $status]);
        }
        if ($status === 'fingerprint_mismatch') {
            throw new LicenseFailure('E_LICENSE_FINGERPRINT_MISMATCH', 'Hardware fingerprint does not match', ['status' => $status]);
        }
        if ($status === 'clock_anomaly') {
            throw new LicenseFailure('E_LICENSE_CLOCK_ANOMALY', 'License clock anomaly', ['status' => $status]);
        }
        if ($status === 'expired') {
            throw new LicenseFailure('E_LICENSE_EXPIRED', 'License has expired', ['status' => $status]);
        }
        if (!$this->catalog->check($featureCode, $snapshot['entitlements'])) {
            foreach ($this->catalog->directRequirements($featureCode) as $code) {
                $row = $snapshot['entitlements'][$code] ?? null;
                if (is_array($row) && (string)$row['status'] === 'inactive') {
                    throw new LicenseFailure('E_LICENSE_NOT_ACTIVATED', 'License entitlement is inactive', [
                        'feature' => $featureCode,
                        'entitlement' => $code,
                        'status' => 'inactive',
                    ]);
                }
                if (is_array($row) && in_array((string)$row['status'], ['expired', 'revoked', 'suspended'], true)) {
                    $error = 'E_LICENSE_EXPIRED';
                    if ((string)$row['status'] === 'revoked') $error = 'E_LICENSE_REVOKED';
                    if ((string)$row['status'] === 'suspended') $error = 'E_LICENSE_SUSPENDED';
                    throw new LicenseFailure($error, 'License entitlement is not active', [
                        'feature' => $featureCode,
                        'entitlement' => $code,
                        'status' => (string)$row['status'],
                    ]);
                }
            }
            throw new LicenseFailure('E_LICENSE_FEATURE_DENIED', 'License does not permit feature', [
                'feature' => $featureCode,
                'status' => $status,
            ]);
        }
    }

    public function enrollDevice(LicenseScope $scope, string $entitlementCode, array $device): array
    {
        return $this->seats->enroll($scope, $entitlementCode, $device);
    }

    public function releaseDevice(LicenseScope $scope, int $deviceId, string $operator): void
    {
        $this->seats->release($scope, $deviceId, $operator);
    }

    public function verifyTrial(LicenseScope $scope, string $trialLicense): array
    {
        $envelope = json_decode($trialLicense, true);
        if (!is_array($envelope)) {
            throw new LicenseFailure('E_LICENSE_TRIAL_INVALID', 'Trial license is not valid JSON');
        }
        $payload = $this->verifier->verify($envelope)['payload'];
        $this->payloadValidator->validate($payload, $this->catalog->version());
        if ($payload['software']['licenseType'] !== 'trial'
            || $payload['deploymentMode'] !== $scope->deploymentMode) {
            throw new LicenseFailure('E_LICENSE_TRIAL_INVALID', 'Not a matching trial license');
        }
        return $payload;
    }

    private function loadLicenses(LicenseScope $scope): array
    {
        $where = $scope->deploymentMode === 'cloud'
            ? 'shop_code=:scope_shop'
            : 'installation_id=:scope_installation';
        $st = $this->pdo->prepare(
            "SELECT * FROM tbl_licenses
              WHERE deployment_mode=:mode AND status<>'revoked' AND {$where}
              ORDER BY sequence DESC,id DESC"
        );
        $params = [
            ':mode' => $scope->deploymentMode,
            $scope->deploymentMode === 'cloud' ? ':scope_shop' : ':scope_installation' =>
                $scope->deploymentMode === 'cloud' ? $scope->shopCode : $scope->installationId,
        ];
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }
        $versions = array_unique(array_map(static fn(array $r): int => (int)$r['catalog_version'], $rows));
        if (count($versions) !== 1 || (int)reset($versions) !== $this->catalog->version()) {
            throw new LicenseFailure('E_LICENSE_CATALOG_MIXED', 'License catalog versions are incompatible');
        }
        return $rows;
    }

    private function loadEntitlements(int $licenseId): array
    {
        $st = $this->pdo->prepare(
            'SELECT * FROM tbl_license_entitlements WHERE license_id=:id ORDER BY source_sequence DESC,id DESC'
        );
        $st->execute([':id' => $licenseId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    private function effectiveStatus(array $license, array $entitlement, int $nowTs): string
    {
        if (in_array($license['status'], ['revoked', 'suspended'], true)) {
            return (string)$license['status'];
        }
        if (in_array($entitlement['status'], ['revoked', 'suspended', 'expired'], true)) {
            return (string)$entitlement['status'];
        }
        $until = $entitlement['valid_until'] ?: $license['valid_until'];
        $untilTs = $this->utcTimestamp($until);
        if ($untilTs !== null && $untilTs < $nowTs) {
            $graceDays = max(0, (int)($license['grace_days'] ?? 0));
            if ($graceDays > 0 && $nowTs <= $untilTs + $graceDays * 86400) {
                return 'grace';
            }
            return 'expired';
        }
        return (string)$entitlement['status'];
    }

    private function latestIssuedAt(array $licenses): ?DateTimeImmutable
    {
        $latest = null;
        foreach ($licenses as $license) {
            $payload = json_decode((string)$license['payload_json'], true);
            $issuedAt = is_array($payload) ? ($payload['issuedAt'] ?? null) : null;
            if (!is_string($issuedAt) || trim($issuedAt) === '') {
                continue;
            }
            try {
                $date = (new DateTimeImmutable($issuedAt))->setTimezone(new DateTimeZone('UTC'));
            } catch (\Throwable) {
                continue;
            }
            if ($latest === null || $date->getTimestamp() > $latest->getTimestamp()) {
                $latest = $date;
            }
        }
        return $latest;
    }

    private function utcTimestamp(mixed $value): ?int
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->getTimestamp();
        } catch (\Throwable) {
            return null;
        }
    }
}
