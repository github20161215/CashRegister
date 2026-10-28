<?php

declare(strict_types=1);

namespace app\services\license;

final class CurlVendorLicenseClient implements VendorLicenseClientInterface
{
    public function __construct(
        private readonly string $url,
        private readonly string $bearerToken = '',
        private readonly string $caFile = '',
        private readonly string $clientCertFile = '',
        private readonly string $clientKeyFile = '',
        private readonly int $timeoutSeconds = 10
    ) {
    }

    public function fetchRental(LicenseScope $scope, string $deviceId): array
    {
        if (!function_exists('curl_init')) {
            throw new LicenseFailure('E_LICENSE_CURL_MISSING', 'PHP curl extension is required');
        }
        if (!preg_match('#^https://#i', $this->url)) {
            throw new LicenseFailure('E_LICENSE_SERVICE_TLS_REQUIRED', 'Vendor License Service must use HTTPS');
        }
        $body = LicenseCanonicalizer::encode([
            'deploymentMode' => $scope->deploymentMode,
            'shopCode' => $scope->shopCode,
            'installationId' => $scope->installationId,
            'deviceId' => $deviceId,
            'catalogVersion' => 1,
        ]);
        $ch = curl_init($this->url);
        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if ($this->bearerToken !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->bearerToken;
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(5, $this->timeoutSeconds),
            CURLOPT_TIMEOUT => max(1, $this->timeoutSeconds),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($this->caFile !== '') {
            curl_setopt($ch, CURLOPT_CAINFO, $this->caFile);
        }
        if ($this->clientCertFile !== '' && $this->clientKeyFile !== '') {
            curl_setopt($ch, CURLOPT_SSLCERT, $this->clientCertFile);
            curl_setopt($ch, CURLOPT_SSLKEY, $this->clientKeyFile);
        }
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($raw === false || $status < 200 || $status >= 300) {
            throw new LicenseFailure('E_LICENSE_SERVICE_UNAVAILABLE', 'Vendor License Service request failed', [
                'status' => $status,
                'error' => $error,
            ]);
        }
        $envelope = json_decode((string)$raw, true);
        if (!is_array($envelope)) {
            throw new LicenseFailure('E_LICENSE_SERVICE_RESPONSE', 'Vendor License Service returned invalid JSON');
        }
        return $envelope;
    }
}
