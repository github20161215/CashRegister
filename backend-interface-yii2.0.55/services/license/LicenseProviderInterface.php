<?php

declare(strict_types=1);

namespace app\services\license;

interface LicenseProviderInterface
{
    public function getSnapshot(string $scope): array;

    public function getFeatureCatalog(): FeatureCatalog;

    public function getEntitlement(string $scope, string $code): ?array;

    public function checkFeature(string $scope, string $featureCode): void;

    public function enrollDevice(string $scope, string $entitlementCode, array $device): array;

    public function releaseDevice(string $scope, int $deviceId, string $operator): void;

    public function verifyTrial(string $scope, string $trialLicense): array;
}
