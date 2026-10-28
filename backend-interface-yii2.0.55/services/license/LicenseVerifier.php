<?php

declare(strict_types=1);

namespace app\services\license;

final class LicenseVerifier
{
    /**
     * @param array<string,string> $publicKeys keyId => base64 raw Ed25519 public key
     */
    public function __construct(
        private readonly array $publicKeys,
        private readonly int $minSchemaVersion = 1,
        private readonly int $maxSchemaVersion = 1
    ) {
    }

    public function verify(array $envelope): array
    {
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            throw new LicenseFailure('E_LICENSE_SODIUM_MISSING', 'PHP sodium extension is required');
        }

        $signature = $envelope['signature'] ?? null;
        $keyId = $envelope['keyId'] ?? null;
        $schemaVersion = $envelope['schemaVersion'] ?? null;
        $payload = $envelope['payload'] ?? null;

        if (!is_string($signature) || $signature === ''
            || !is_string($keyId) || $keyId === ''
            || !is_int($schemaVersion) || !is_array($payload)) {
            throw new LicenseFailure('E_LICENSE_ENVELOPE_INVALID', 'Invalid license envelope');
        }
        if ($schemaVersion < $this->minSchemaVersion || $schemaVersion > $this->maxSchemaVersion) {
            throw new LicenseFailure('E_LICENSE_SCHEMA_UNSUPPORTED', 'Unsupported license schema version', [
                'schemaVersion' => $schemaVersion,
            ]);
        }
        if (!isset($this->publicKeys[$keyId])) {
            throw new LicenseFailure('E_LICENSE_KEY_UNKNOWN', 'Unknown license signing key', [
                'keyId' => $keyId,
            ]);
        }

        $signatureBytes = base64_decode($signature, true);
        $publicKey = base64_decode($this->publicKeys[$keyId], true);
        if ($signatureBytes === false || $publicKey === false
            || strlen($signatureBytes) !== SODIUM_CRYPTO_SIGN_BYTES
            || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new LicenseFailure('E_LICENSE_KEY_FORMAT', 'Invalid key or signature encoding');
        }

        $signed = $envelope;
        unset($signed['signature']);
        $digest = LicenseCanonicalizer::digest($signed);
        if (!sodium_crypto_sign_verify_detached($signatureBytes, $digest, $publicKey)) {
            throw new LicenseFailure('E_LICENSE_SIGNATURE_INVALID', 'License signature verification failed');
        }

        return [
            'payload' => $payload,
            'payloadHash' => hash('sha256', LicenseCanonicalizer::encode($payload)),
            'keyId' => $keyId,
            'schemaVersion' => $schemaVersion,
        ];
    }
}
