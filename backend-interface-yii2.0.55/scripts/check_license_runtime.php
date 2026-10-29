<?php

declare(strict_types=1);

$requireQr = in_array('--require-qr', $argv, true);
$json = in_array('--json', $argv, true);
$config = require __DIR__ . '/../config/license.php';
$errors = [];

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

$qrKeys = is_array($config['qrKeys']) ? $config['qrKeys'] : [];
$currentVersion = (string)$config['qrCurrentKeyVersion'];
$keyBytes = defined('SODIUM_CRYPTO_AEAD_AES256GCM_KEYBYTES')
    ? (int)SODIUM_CRYPTO_AEAD_AES256GCM_KEYBYTES
    : 32;
if ($requireQr) {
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

$result = [
    'ok' => $errors === [],
    'deploymentMode' => (string)$config['deploymentMode'],
    'enforcement' => (bool)$config['enforcement'],
    'qrRequired' => $requireQr,
    'qrCurrentKey' => $currentVersion,
    'errors' => array_values(array_unique($errors)),
];
if ($json) {
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
} else {
    echo $result['ok'] ? "LICENSE_RUNTIME_PASS\n" : "LICENSE_RUNTIME_FAIL\n";
    if ($errors !== []) {
        echo 'Errors: ', implode(', ', $result['errors']), "\n";
    }
}
exit($result['ok'] ? 0 : 1);
