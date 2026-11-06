<?php

declare(strict_types=1);

namespace app\services\license;

/**
 * DPAPI-protected 32-byte HMAC key for clock.state.
 *
 * File format (JSON, ACL restricted to SYSTEM/Administrators/service):
 *   {"version":1,"keyId":"clock-v1","cipher":"dpapi-localmachine","protected":"<base64>"}
 *
 * The plaintext key never touches disk. The key file and clock.state are
 * separate files; losing or corrupting either is a clock anomaly (never
 * silently generate a replacement key at runtime).
 */
final class ClockKey
{
    public const KEY_BYTES = 32;

    public static function generate(): string
    {
        return random_bytes(self::KEY_BYTES);
    }

    public static function storeProtected(string $path, string $key, string $keyId): void
    {
        if (strlen($key) !== self::KEY_BYTES) {
            throw new LicenseFailure('E_LICENSE_CLOCK_KEY_INVALID', 'Clock key must be 32 bytes');
        }
        if ($keyId === '' || preg_match('/^[A-Za-z0-9._-]{1,40}$/D', $keyId) !== 1) {
            throw new LicenseFailure('E_LICENSE_CLOCK_KEY_INVALID', 'Clock keyId is invalid');
        }
        $document = [
            'version' => 1,
            'keyId' => $keyId,
            'cipher' => 'dpapi-localmachine',
            'protected' => base64_encode(Dpapi::protect($key)),
        ];
        $json = json_encode($document, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (!AtomicFile::replace($path, $json . "\n")) {
            throw new LicenseFailure('E_LICENSE_CLOCK_KEY_INVALID', 'Cannot install clock key atomically');
        }
    }

    /**
     * @return array{key:string,keyId:string}
     */
    public static function load(string $path): array
    {
        if (!is_file($path)) {
            throw new LicenseFailure('E_LICENSE_CLOCK_KEY_MISSING', 'Clock key file is missing');
        }
        $raw = @file_get_contents($path);
        $document = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($document)
            || (int)($document['version'] ?? 0) !== 1
            || ($document['cipher'] ?? '') !== 'dpapi-localmachine'
            || !is_string($document['keyId'] ?? null)
            || $document['keyId'] === ''
            || !is_string($document['protected'] ?? null)) {
            throw new LicenseFailure('E_LICENSE_CLOCK_KEY_INVALID', 'Clock key file is invalid');
        }
        $protected = base64_decode((string)$document['protected'], true);
        if ($protected === false || $protected === '') {
            throw new LicenseFailure('E_LICENSE_CLOCK_KEY_INVALID', 'Clock key payload is invalid');
        }
        $key = Dpapi::unprotect($protected);
        if (strlen($key) !== self::KEY_BYTES) {
            throw new LicenseFailure('E_LICENSE_CLOCK_KEY_INVALID', 'Clock key length is invalid');
        }
        return ['key' => $key, 'keyId' => (string)$document['keyId']];
    }
}
