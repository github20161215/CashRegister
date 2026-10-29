<?php

declare(strict_types=1);

namespace app\services\license;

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
        private readonly ?LicenseRevocationService $revocations = null
    ) {
    }

    public function getSnapshot(LicenseScope $scope): array
    {
        $licenses = $this->loadLicenses($scope);
        $hadLicenses = $licenses !== [];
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
        if ($licenses === [] && $rental === null) {
            return [
                'scope' => $scope->key(),
                'status' => $hadLicenses ? 'revoked' : 'not_activated',
                'license' => null,
                'entitlements' => [],
                'catalogVersion' => $this->catalog->version(),
            ];
        }

        $ids = array_map(static fn(array $row): int => (int)$row['id'], $licenses);
        $rows = [];
        foreach ($licenses as $license) {
            foreach ($this->loadEntitlements((int)$license['id']) as $entitlement) {
                $entitlement['code'] = (string)$entitlement['entitlement_code'];
                $entitlement['quantity'] = (int)$entitlement['quantity'];
                $entitlement['status'] = $this->effectiveStatus($license, $entitlement);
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

        return [
            'scope' => $scope->key(),
            'status' => $rental !== null ? (string)$rental['status'] : (string)$latest['status'],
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
        if (!$this->catalog->check($featureCode, $snapshot['entitlements'])) {
            throw new LicenseFailure('E_LICENSE_FEATURE_DENIED', 'License does not permit feature', [
                'feature' => $featureCode,
                'status' => $snapshot['status'],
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

    private function effectiveStatus(array $license, array $entitlement): string
    {
        if (in_array($license['status'], ['revoked', 'suspended'], true)) {
            return (string)$license['status'];
        }
        if (in_array($entitlement['status'], ['revoked', 'suspended', 'expired'], true)) {
            return (string)$entitlement['status'];
        }
        $until = $entitlement['valid_until'] ?: $license['valid_until'];
        if (is_string($until) && $until !== '' && strtotime($until) < time()) {
            $graceDays = max(0, (int)($license['grace_days'] ?? 0));
            if ($graceDays > 0 && time() <= strtotime($until) + $graceDays * 86400) {
                return 'grace';
            }
            return 'expired';
        }
        return (string)$entitlement['status'];
    }
}
