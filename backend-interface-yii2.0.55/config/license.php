<?php

declare(strict_types=1);

/**
 * License runtime configuration.
 *
 * Offline installs read %ProgramData%\Lishoufu\config\offline.env (ACL
 * restricted) so the WinSW XML does not need to duplicate secrets/keys.
 * Explicit process environment variables win over the file, which keeps
 * container/cloud deployments and tests working.
 */
$offlineEnvFile = getenv('LSF_OFFLINE_ENV') ?: 'C:\\ProgramData\\Lishoufu\\config\\offline.env';
$offlineEnvExists = is_file($offlineEnvFile);
$offlineValues = $offlineEnvExists
    ? (parse_ini_file($offlineEnvFile, false, INI_SCANNER_NORMAL) ?: [])
    : [];

// The WinSW services inject DEPLOYMENT_MODE=offline / LICENSE_ENFORCEMENT=1.
// Any conflict with offline.env, missing file or incomplete offline license
// fields is a hard failure (v1.3 fail-closed requirement).
$envModeRaw = getenv('DEPLOYMENT_MODE');
$envMode = ($envModeRaw !== false && trim((string)$envModeRaw) !== '') ? trim((string)$envModeRaw) : null;
$fileMode = isset($offlineValues['DEPLOYMENT_MODE']) ? trim((string)$offlineValues['DEPLOYMENT_MODE']) : '';
if ($envMode !== null && $fileMode !== '' && $envMode !== $fileMode) {
    throw new RuntimeException('DEPLOYMENT_MODE conflict between process environment and offline.env');
}
$deploymentMode = $envMode ?? ($fileMode !== '' ? $fileMode : 'cloud');
if (!in_array($deploymentMode, ['cloud', 'offline'], true)) {
    throw new RuntimeException('Unsupported DEPLOYMENT_MODE: ' . $deploymentMode);
}

$envEnforcementRaw = getenv('LICENSE_ENFORCEMENT');
$envEnforcement = ($envEnforcementRaw !== false && trim((string)$envEnforcementRaw) !== '')
    ? trim((string)$envEnforcementRaw)
    : null;
$fileEnforcement = isset($offlineValues['LICENSE_ENFORCEMENT'])
    ? trim((string)$offlineValues['LICENSE_ENFORCEMENT'])
    : '';
if ($envEnforcement !== null && $fileEnforcement !== '' && $envEnforcement !== $fileEnforcement) {
    throw new RuntimeException('LICENSE_ENFORCEMENT conflict between process environment and offline.env');
}
$enforcement = $envEnforcement !== null ? ($envEnforcement === '1') : ($fileEnforcement === '1');

$value = static function (string $key, string $default = '') use ($offlineValues): string {
    $env = getenv($key);
    if ($env !== false && $env !== '') {
        return (string)$env;
    }
    return array_key_exists($key, $offlineValues) ? (string)$offlineValues[$key] : $default;
};
$json = static function (string $key) use ($value): array {
    $decoded = json_decode($value($key, '{}'), true);
    return is_array($decoded) ? $decoded : [];
};

$root = dirname(__DIR__, 2);
$dataDir = rtrim($value('LSF_DATA_DIR', 'C:\\ProgramData\\Lishoufu\\data'), "\\/");
$licenseDir = rtrim($value('LSF_LICENSE_DIR', dirname($dataDir) . DIRECTORY_SEPARATOR . 'license'), "\\/");
$clockKeyFile = $value('LICENSE_CLOCK_KEY_FILE', $licenseDir . DIRECTORY_SEPARATOR . 'clock.key');
$clockStateFile = $value('LICENSE_CLOCK_STATE_FILE', $licenseDir . DIRECTORY_SEPARATOR . 'clock.state');

if ($deploymentMode === 'offline') {
    if (!$offlineEnvExists) {
        throw new RuntimeException('offline.env is missing for offline deployment: ' . $offlineEnvFile);
    }
    if (!$enforcement) {
        throw new RuntimeException('LICENSE_ENFORCEMENT must be 1 for offline deployment');
    }
    foreach ([
        'LICENSE_INSTALLATION_ID', 'LICENSE_PUBLIC_KEYS_JSON',
        'LICENSE_FINGERPRINT_COMPONENTS_JSON', 'LICENSE_QR_KEYS_JSON',
        'LICENSE_QR_CURRENT_KEY', 'LICENSE_CLOCK_KEY_FILE',
        'LICENSE_CLOCK_STATE_FILE', 'LSF_DATA_DIR',
    ] as $requiredField) {
        if (trim($value($requiredField)) === '') {
            throw new RuntimeException("offline.env is missing {$requiredField}");
        }
    }
    if ($json('LICENSE_PUBLIC_KEYS_JSON') === []) {
        throw new RuntimeException('offline.env has no vendor license public keys');
    }
    $components = $json('LICENSE_FINGERPRINT_COMPONENTS_JSON');
    foreach (['machineGuid', 'systemVolume', 'baseboardUuid'] as $component) {
        if (!isset($components[$component]) || !is_string($components[$component])
            || preg_match('/^[a-f0-9]{64}$/iD', $components[$component]) !== 1) {
            throw new RuntimeException("offline.env fingerprint component is invalid: {$component}");
        }
    }
    $qrKeys = $json('LICENSE_QR_KEYS_JSON');
    $qrCurrent = $value('LICENSE_QR_CURRENT_KEY');
    if ($qrKeys === [] || $qrCurrent === '' || !isset($qrKeys[$qrCurrent])) {
        throw new RuntimeException('offline.env QR keyring is missing or has no current key');
    }
    $qrKeyBytes = defined('SODIUM_CRYPTO_AEAD_AES256GCM_KEYBYTES')
        ? (int)SODIUM_CRYPTO_AEAD_AES256GCM_KEYBYTES
        : 32;
    foreach ($qrKeys as $version => $encoded) {
        $raw = is_string($encoded) ? base64_decode($encoded, true) : false;
        if (preg_match('/^[A-Za-z0-9._-]{1,40}$/D', (string)$version) !== 1
            || $raw === false || strlen($raw) !== $qrKeyBytes) {
            throw new RuntimeException('offline.env QR key is invalid: ' . (string)$version);
        }
    }
    if (!is_file($clockKeyFile)) {
        throw new RuntimeException('offline clock key is missing: ' . $clockKeyFile);
    }
}

return [
    'enforcement' => $enforcement,
    'deploymentMode' => $deploymentMode,
    // Repo backend: dirname($root) is not the install root, so prefer the
    // repository root when its offline scripts exist. Installed layout:
    // C:\Lishoufu\server -> C:\Lishoufu.
    'installRoot' => is_dir($root . '/backend-interface-yii2.0.55') ? $root : dirname($root),
    'dataRoot' => dirname($dataDir),
    'installationId' => $value('LICENSE_INSTALLATION_ID'),
    'productVersion' => $value('LICENSE_PRODUCT_VERSION', '2026.10.31.1'),
    'featureCatalog' => $root . '/shared/license/license-features-v1.json',
    'routeCatalog' => $root . '/shared/license/route-catalog-v1.json',
    'publicKeys' => $json('LICENSE_PUBLIC_KEYS_JSON'),
    'qrKeys' => $json('LICENSE_QR_KEYS_JSON'),
    'qrCurrentKeyVersion' => $value('LICENSE_QR_CURRENT_KEY'),
    'hardwareFingerprintComponents' => $json('LICENSE_FINGERPRINT_COMPONENTS_JSON'),
    'licenseDir' => $licenseDir,
    'clockKeyFile' => $clockKeyFile,
    'clockStateFile' => $clockStateFile,
    'clockKeyId' => $value('LICENSE_CLOCK_KEY_ID', 'clock-v1'),
    'clockRollbackToleranceSeconds' => max(60, (int)$value('LICENSE_CLOCK_ROLLBACK_SECONDS', '600')),
    'clockFutureToleranceSeconds' => max(3600, (int)$value('LICENSE_CLOCK_FUTURE_SECONDS', '86400')),
    'vendorLicenseServiceUrl' => $value('LICENSE_SERVICE_URL'),
    'vendorLicenseServiceToken' => $value('LICENSE_SERVICE_TOKEN'),
    'vendorLicenseServiceCaFile' => $value('LICENSE_SERVICE_CA_FILE'),
    'vendorLicenseServiceCertFile' => $value('LICENSE_SERVICE_CERT_FILE'),
    'vendorLicenseServiceKeyFile' => $value('LICENSE_SERVICE_KEY_FILE'),
    'vendorLicenseServiceTimeout' => max(1, (int)$value('LICENSE_SERVICE_TIMEOUT', '10')),
    'rentalDeviceId' => $value('LICENSE_RENTAL_DEVICE_ID'),
];
