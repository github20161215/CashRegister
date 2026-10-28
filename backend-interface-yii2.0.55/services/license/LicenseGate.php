<?php

declare(strict_types=1);

namespace app\services\license;

final class LicenseGate
{
    public function __construct(
        private readonly LicenseRoutePolicy $policy,
        private readonly LicenseProviderInterface $provider,
        private readonly ?H5SessionService $h5Sessions
    ) {
    }

    public function authorize(
        string $actionId,
        string $channel,
        LicenseScope $scope,
        string $h5SessionToken = ''
    ): array {
        $route = $this->policy->classify($actionId, $channel);
        if (($route['requiresSession'] ?? false) === true) {
            if ($h5SessionToken === '') {
                throw new LicenseFailure('E_H5_SESSION_REQUIRED', 'H5 session token is required');
            }
            if ($this->h5Sessions === null) {
                throw new LicenseFailure('E_H5_SESSION_UNAVAILABLE', 'H5 session service is not configured');
            }
            $session = $this->h5Sessions->authenticate($h5SessionToken);
            if ($session['shop_code'] !== $scope->shopCode) {
                throw new LicenseFailure('E_H5_SESSION_SCOPE', 'H5 session belongs to another shop');
            }
        }
        if (is_string($route['feature'] ?? null) && $route['feature'] !== '') {
            $this->provider->checkFeature($scope, $route['feature']);
        }
        return $route;
    }
}
