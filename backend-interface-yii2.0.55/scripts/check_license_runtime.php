<?php

declare(strict_types=1);

$requireQr = in_array('--require-qr', $argv, true);
$jsonOutput = in_array('--json', $argv, true);
$errors = [];
$loadError = null;

$offlineEnvFile = getenv('LSF_OFFLINE_ENV') ?: 'C:\\ProgramData\\Lishoufu\\config\\offline.env';
$offlineExists = is_file($offlineEnvFile);
$local = $offlineExists ? (parse_ini_file($offlineEnvFile, false, INI_SCANNER_NORMAL) ?: []) : [];

$envModeRaw = getenv('DEPLOYMENT_MODE');
$envMode = ($envModeRaw !== false && trim((string)$envModeRaw) !== '') ? trim((string)$envModeRaw) : '';
$fileMode = isset($local['DEPLOYMENT_MODE']) ? trim((string)$local['DEPLOYMENT_MODE']) : '';
if ($envMode !== '' && $fileMode !== '' && $envMode !== $fileMode) {
    $errors[] = 'deployment_mode_conflict';
}
if ($envMode === 'offline' && !$offlineExists) {
    $errors[] = 'offline_env_missing';
}

$envEnforcementRaw = getenv('LICENSE_ENFORCEMENT');
$envEnforcement = ($envEnforcementRaw !== false && trim((string)$envEnforcementRaw) !== '')
    ? trim((string)$envEnforcementRaw)
    : '';
$fileEnforcement = isset($local['LICENSE_ENFORCEMENT'])
    ? trim((string)$local['LICENSE_ENFORCEMENT'])
    : '';
if ($envEnforcement !== '' && $fileEnforcement !== '' && $envEnforcement !== $fileEnforcement) {
    $errors[] = 'enforcement_conflict';
}
$effectiveMode = $envMode !== '' ? $envMode : ($fileMode !== '' ? $fileMode : 'cloud');
$effectiveEnforcement = $envEnforcement !== '' ? $envEnforcement : $fileEnforcement;
if ($effectiveMode === 'offline' && $effectiveEnforcement !== '1') {
    $errors[] = 'offline_enforcement_not_1';
}
if ($effectiveMode === 'offline') {
    // Check the QR keyring before requiring config/license.php so a missing or
    // malformed keyring is reported explicitly even though config load fails.
    $qrEnv = getenv('LICENSE_QR_KEYS_JSON');
    $qrRaw = ($qrEnv !== false && trim((string)$qrEnv) !== '') ? trim((string)$qrEnv) : trim((string)($local['LICENSE_QR_KEYS_JSON'] ?? ''));
    $qrCurrentEnv = getenv('LICENSE_QR_CURRENT_KEY');
    $qrCurrentRaw = ($qrCurrentEnv !== false && trim((string)$qrCurrentEnv) !== '')
        ? trim((string)$qrCurrentEnv)
        : trim((string)($local['LICENSE_QR_CURRENT_KEY'] ?? ''));
    $qrDecoded = $qrRaw !== '' ? json_decode($qrRaw, true) : null;
    if (!is_array($qrDecoded) || $qrDecoded === [] || $qrCurrentRaw === '' || !isset($qrDecoded[$qrCurrentRaw])) {
        $errors[] = 'qr_keyring_incomplete';
    } else {
        $qrKeyBytes = defined('SODIUM_CRYPTO_AEAD_AES256GCM_KEYBYTES')
            ? (int)SODIUM_CRYPTO_AEAD_AES256GCM_KEYBYTES
            : 32;
        foreach ($qrDecoded as $version => $encoded) {
            $rawKey = is_string($encoded) ? base64_decode($encoded, true) : false;
            if ($rawKey === false || strlen($rawKey) !== $qrKeyBytes) {
                $errors[] = 'qr_key_invalid:' . (string)$version;
            }
        }
    }
}

$config = null;
try {
    $config = require __DIR__ . '/../config/license.php';
} catch (\Throwable $e) {
    $errors[] = 'config_load_failed';
    $loadError = $e->getMessage();
}

if (is_array($config)) {
    if (!in_array((string)$config['deploymentMode'], ['cloud', 'offline'], true)) {
        $errors[] = 'invalid_deployment_mode';
    }
    if (!function_exists('sodium_crypto_aead_aes256gcm_is_available')
        || !sodium_crypto_aead_aes256gcm_is_available()) {
        $errors[] = 'aes256gcm_unavailable';
    }
    foreach (['featureCatalog', 'routeCatalog'] as $key) {
        $path = (string)$config[$key];
        $decoded = is_file($path) ? json_decode((string)file_get_contents($path), true) : null;
        if (!is_array($decoded) || (int)($decoded['catalogVersion'] ?? 0) !== 1) {
            $errors[] = $key . '_invalid';
        }
    }

    // Offline enforcement needs the full identity/clock key material installed by
    // initialize-instance.php; fail closed rather than run without a clock.
    if ((string)$config['deploymentMode'] === 'offline') {
        if ((string)$config['installationId'] === '') $errors[] = 'installation_id_missing';
        if (!is_array($config['publicKeys']) || $config['publicKeys'] === []) $errors[] = 'public_keys_missing';
        if (!is_array($config['hardwareFingerprintComponents']) || $config['hardwareFingerprintComponents'] === []) {
            $errors[] = 'fingerprint_components_missing';
        }
        foreach (['machineGuid', 'systemVolume', 'baseboardUuid'] as $component) {
            $value = $config['hardwareFingerprintComponents'][$component] ?? '';
            if (!is_string($value) || preg_match('/^[a-f0-9]{64}$/iD', $value) !== 1) {
                $errors[] = 'fingerprint_component_invalid:' . $component;
            }
        }
        if (!extension_loaded('ffi')) $errors[] = 'ffi_missing';
        if (!is_file((string)$config['clockKeyFile'])) $errors[] = 'clock_key_missing';
        if (!is_file((string)$config['clockStateFile'])) $errors[] = 'clock_state_missing';
    }

    $qrKeys = is_array($config['qrKeys']) ? $config['qrKeys'] : [];
    $currentVersion = (string)$config['qrCurrentKeyVersion'];
    $keyBytes = defined('SODIUM_CRYPTO_AEAD_AES256GCM_KEYBYTES')
        ? (int)SODIUM_CRYPTO_AEAD_AES256GCM_KEYBYTES
        : 32;
    // Offline installs always need a QR keyring: customer table QR codes are
    // part of the LAN service, not an optional add-on.
    $qrRequired = $requireQr || (string)$config['deploymentMode'] === 'offline';
    if ($qrRequired) {
        if ($qrKeys === [] || $currentVersion === '' || !isset($qrKeys[$currentVersion])) {
            $errors[] = 'qr_keyring_incomplete';
        }
        foreach ($qrKeys as $version => $encoded) {
            $raw = is_string($encoded) ? base64_decode($encoded, true) : false;
            if ($raw === false || strlen($raw) !== $keyBytes) {
                $errors[] = 'qr_key_invalid:' . (string)$version;
            }
        }
    }
} else {
    $qrKeys = [];
    $currentVersion = '';
    $qrRequired = $requireQr;
}

$result = [
    'ok' => $errors === [],
    'deploymentMode' => is_array($config) ? (string)$config['deploymentMode'] : $effectiveMode,
    'enforcement' => is_array($config) ? (bool)$config['enforcement'] : ($effectiveEnforcement === '1'),
    'qrRequired' => $qrRequired,
    'qrCurrentKey' => $currentVersion,
    'loadError' => $loadError,
    'errors' => array_values(array_unique($errors)),
];
if ($jsonOutput) {
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
} else {
    echo $result['ok'] ? "LICENSE_RUNTIME_PASS\n" : "LICENSE_RUNTIME_FAIL\n";
    if ($result['errors'] !== []) {
        echo 'Errors: ', implode(', ', $result['errors']), "\n";
    }
}
exit($result['ok'] ? 0 : 1);
