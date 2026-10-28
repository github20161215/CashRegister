<?php

declare(strict_types=1);

namespace app\services\license;

final class LicenseScope
{
    public function __construct(
        public readonly string $deploymentMode,
        public readonly string $shopCode = '',
        public readonly string $installationId = ''
    ) {
        if (!in_array($deploymentMode, ['cloud', 'offline'], true)) {
            throw new LicenseFailure('E_LICENSE_SCOPE_MODE', 'Unsupported deployment mode');
        }
        if ($deploymentMode === 'cloud' && $shopCode === '') {
            throw new LicenseFailure('E_LICENSE_SCOPE_SHOP', 'Cloud license scope requires shopCode');
        }
        if ($deploymentMode === 'offline' && $installationId === '') {
            throw new LicenseFailure('E_LICENSE_SCOPE_INSTALLATION', 'Offline license scope requires installationId');
        }
    }

    public function key(): string
    {
        return $this->deploymentMode . ':' . ($this->deploymentMode === 'cloud'
            ? $this->shopCode
            : $this->installationId);
    }
}
