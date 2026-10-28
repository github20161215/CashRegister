<?php

declare(strict_types=1);

namespace app\services\license;

final class LicenseRentalValidator
{
    public function validate(array $payload, LicenseScope $scope, int $catalogVersion): array
    {
        if (($payload['documentType'] ?? '') !== 'rental'
            || !in_array($payload['deploymentMode'] ?? null, ['cloud', 'offline'], true)
            || !is_string($payload['licenseNo'] ?? null)
            || trim((string)$payload['licenseNo']) === ''
            || !is_int($payload['sequence'] ?? null)
            || (int)$payload['sequence'] < 1
            || !is_string($payload['nonce'] ?? null)
            || strlen((string)$payload['nonce']) < 16
            || !is_array($payload['entitlements'] ?? null)
            || !is_array($payload['devices'] ?? null)
        ) {
            throw new LicenseFailure('E_RENTAL_PAYLOAD_INVALID', 'Invalid rental payload');
        }
        if ((int)($payload['catalogVersion'] ?? 0) !== $catalogVersion) {
            throw new LicenseFailure('E_RENTAL_CATALOG_MISMATCH', 'Rental catalogVersion mismatch');
        }
        if ((string)$payload['deploymentMode'] !== $scope->deploymentMode) {
            throw new LicenseFailure('E_RENTAL_SCOPE_MISMATCH', 'Rental deployment mode mismatch');
        }
        if ($scope->deploymentMode === 'cloud'
            && (string)($payload['shopCode'] ?? '') !== $scope->shopCode) {
            throw new LicenseFailure('E_RENTAL_SHOP_MISMATCH', 'Rental shop does not match scope');
        }
        $installationId = (string)($payload['installationId'] ?? '');
        if ($scope->deploymentMode === 'offline' && $installationId !== $scope->installationId) {
            throw new LicenseFailure('E_RENTAL_INSTALLATION_MISMATCH', 'Rental installation does not match scope');
        }
        if ($installationId !== '' && $scope->installationId !== ''
            && $installationId !== $scope->installationId) {
            throw new LicenseFailure('E_RENTAL_INSTALLATION_MISMATCH', 'Rental installation does not match scope');
        }

        $serverTime = $this->date((string)($payload['serverTime'] ?? ''), 'serverTime');
        $issuedAt = $this->date((string)($payload['rentalIssuedAt'] ?? ''), 'rentalIssuedAt');
        $notBefore = $this->date((string)($payload['notBefore'] ?? ''), 'notBefore');
        $expiresAt = $this->date((string)($payload['rentalExpiresAt'] ?? ''), 'rentalExpiresAt');
        if ($issuedAt > $serverTime || $notBefore > $serverTime || $expiresAt <= $serverTime) {
            throw new LicenseFailure('E_RENTAL_TIME_INVALID', 'Invalid rental time window');
        }
        $graceDays = (int)($payload['graceDays'] ?? 0);
        if ($graceDays < 0 || $graceDays > 365) {
            throw new LicenseFailure('E_RENTAL_GRACE_INVALID', 'Invalid rental grace period');
        }
        if ((string)($payload['channel'] ?? '') === ''
            || !is_string($payload['channel'] ?? null)) {
            throw new LicenseFailure('E_RENTAL_CHANNEL_INVALID', 'Rental channel is required');
        }

        $codes = [];
        foreach ($payload['entitlements'] as $entitlement) {
            if (!is_array($entitlement) || !is_string($entitlement['code'] ?? null)
                || trim((string)$entitlement['code']) === ''
                || !is_int($entitlement['quantity'] ?? null)
                || (int)$entitlement['quantity'] < 0
                || !in_array($entitlement['status'] ?? 'active', ['active', 'grace'], true)) {
                throw new LicenseFailure('E_RENTAL_ENTITLEMENT_INVALID', 'Invalid rental entitlement');
            }
            if (isset($entitlement['validUntil']) && $entitlement['validUntil'] !== null) {
                $this->date((string)$entitlement['validUntil'], 'entitlements.validUntil');
            }
            $codes[(string)$entitlement['code']] = true;
        }
        if (!isset($codes['base.trial']) && !isset($codes['base.lifetime'])) {
            throw new LicenseFailure('E_RENTAL_BASE_MISSING', 'Rental base entitlement missing');
        }
        if (isset($codes['base.trial']) && isset($codes['base.lifetime'])) {
            throw new LicenseFailure('E_RENTAL_BASE_MISMATCH', 'Rental base entitlements conflict');
        }

        return [
            'serverTime' => $serverTime,
            'rentalIssuedAt' => $issuedAt,
            'notBefore' => $notBefore,
            'rentalExpiresAt' => $expiresAt,
            'graceDays' => $graceDays,
        ];
    }

    private function date(string $value, string $field): string
    {
        $timestamp = strtotime($value);
        if ($timestamp === false) {
            throw new LicenseFailure('E_RENTAL_DATE_INVALID', "Invalid {$field}");
        }
        return gmdate('Y-m-d H:i:s', $timestamp);
    }
}
