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
        if (($route['kind'] ?? '') === 'exportReadOnly') {
            // Exact whitelist (OFF-04 review): only a genuine license history
            // may export data. Never-activated, suspended and fingerprint
            // mismatches are rejected like business routes.
            $snapshot = $this->provider->getSnapshot($scope);
            $status = (string)($snapshot['status'] ?? '');
            if ($status === 'not_activated') {
                throw new LicenseFailure('E_LICENSE_NOT_ACTIVATED', 'License is not activated');
            }
            if ($status === 'suspended') {
                throw new LicenseFailure('E_LICENSE_SUSPENDED', 'License is suspended');
            }
            if ($status === 'fingerprint_mismatch') {
                throw new LicenseFailure('E_LICENSE_FINGERPRINT_MISMATCH', 'Hardware fingerprint does not match');
            }
            if (!in_array($status, ['active', 'grace', 'expired', 'revoked', 'clock_anomaly'], true)) {
                throw new LicenseFailure('E_LICENSE_STATUS_UNKNOWN', 'License status does not permit export', [
                    'status' => $status,
                ]);
            }
            return $route;
        }
        if (is_string($route['feature'] ?? null) && $route['feature'] !== '') {
            $this->provider->checkFeature($scope, $route['feature']);
        }
        return $route;
    }
}
