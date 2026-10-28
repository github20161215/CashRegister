<?php

declare(strict_types=1);

namespace app\services\license;

interface LicenseProviderInterface
{
    public function getSnapshot(LicenseScope $scope): array;

    public function getFeatureCatalog(): FeatureCatalog;

    public function getEntitlement(LicenseScope $scope, string $code): ?array;

    public function checkFeature(LicenseScope $scope, string $featureCode): void;

    public function enrollDevice(LicenseScope $scope, string $entitlementCode, array $device): array;

    public function releaseDevice(LicenseScope $scope, int $deviceId, string $operator): void;

    public function verifyTrial(LicenseScope $scope, string $trialLicense): array;
}
