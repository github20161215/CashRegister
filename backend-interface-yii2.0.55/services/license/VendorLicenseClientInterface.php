<?php

declare(strict_types=1);

namespace app\services\license;

interface VendorLicenseClientInterface
{
    public function fetchRental(LicenseScope $scope, string $deviceId): array;
}
