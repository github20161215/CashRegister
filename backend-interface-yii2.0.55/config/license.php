<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);

return [
    'enforcement' => getenv('LICENSE_ENFORCEMENT') === '1',
    'deploymentMode' => getenv('DEPLOYMENT_MODE') ?: 'cloud',
    'installationId' => getenv('LICENSE_INSTALLATION_ID') ?: '',
    'featureCatalog' => $root . '/shared/license/license-features-v1.json',
    'routeCatalog' => $root . '/shared/license/route-catalog-v1.json',
    'publicKeys' => json_decode(getenv('LICENSE_PUBLIC_KEYS_JSON') ?: '{}', true) ?: [],
    'qrKeys' => json_decode(getenv('LICENSE_QR_KEYS_JSON') ?: '{}', true) ?: [],
    'qrCurrentKeyVersion' => getenv('LICENSE_QR_CURRENT_KEY') ?: '',
    'hardwareFingerprintComponents' => json_decode(
        getenv('LICENSE_FINGERPRINT_COMPONENTS_JSON') ?: '{}',
        true
    ) ?: [],
    'vendorLicenseServiceUrl' => getenv('LICENSE_SERVICE_URL') ?: '',
    'vendorLicenseServiceToken' => getenv('LICENSE_SERVICE_TOKEN') ?: '',
    'vendorLicenseServiceCaFile' => getenv('LICENSE_SERVICE_CA_FILE') ?: '',
    'vendorLicenseServiceCertFile' => getenv('LICENSE_SERVICE_CERT_FILE') ?: '',
    'vendorLicenseServiceKeyFile' => getenv('LICENSE_SERVICE_KEY_FILE') ?: '',
    'vendorLicenseServiceTimeout' => max(1, (int)(getenv('LICENSE_SERVICE_TIMEOUT') ?: 10)),
    'rentalDeviceId' => getenv('LICENSE_RENTAL_DEVICE_ID') ?: '',
];
