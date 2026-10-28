<?php

declare(strict_types=1);

namespace app\services\license;

final class LicenseIssuer
{
    public static function sign(array $payload, string $keyId, string $privateKeyBase64): array
    {
        if (!function_exists('sodium_crypto_sign_detached')) {
            throw new LicenseFailure('E_LICENSE_SODIUM_MISSING', 'PHP sodium extension is required');
        }
        $privateKey = base64_decode($privateKeyBase64, true);
        if ($privateKey === false || strlen($privateKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new LicenseFailure('E_LICENSE_PRIVATE_KEY_FORMAT', 'Invalid Ed25519 private key');
        }

        $envelope = [
            'schemaVersion' => 1,
            'keyId' => $keyId,
            'payload' => $payload,
        ];
        $signature = sodium_crypto_sign_detached(
            LicenseCanonicalizer::digest($envelope),
            $privateKey
        );
        $envelope['signature'] = base64_encode($signature);
        return $envelope;
    }
}
