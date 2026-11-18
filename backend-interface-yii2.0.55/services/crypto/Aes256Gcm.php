<?php

declare(strict_types=1);

namespace app\services\crypto;

use InvalidArgumentException;
use RuntimeException;

/**
 * AES-256-GCM adapter.
 *
 * The wire format is exactly `ciphertext || 16-byte tag`, matching the
 * libsodium AEAD API already used for table QR tokens and encrypted backup
 * containers. libsodium (AES-NI) is always preferred. When the CPU/runtime has
 * no usable libsodium AES-GCM implementation, PHP OpenSSL's standard
 * aes-256-gcm software implementation is used instead. Both backends implement
 * the same AEAD construction, so existing ciphertexts stay interoperable and
 * no stored data needs migration.
 *
 * Additional authenticated data is always authenticated; callers must pass the
 * exact same value to encrypt() and decrypt().
 */
final class Aes256Gcm
{
    public const KEY_BYTES = 32;
    public const NONCE_BYTES = 12;
    public const TAG_BYTES = 16;
    public const CIPHER = 'aes-256-gcm';

    private const BACKEND_SODIUM = 'sodium';
    private const BACKEND_OPENSSL = 'openssl';
    private const BACKEND_UNAVAILABLE = 'unavailable';

    /** Test-only override; null restores automatic selection. */
    private static ?string $forcedBackend = null;

    public static function sodiumAvailable(): bool
    {
        return function_exists('sodium_crypto_aead_aes256gcm_is_available')
            && sodium_crypto_aead_aes256gcm_is_available() === true
            && function_exists('sodium_crypto_aead_aes256gcm_encrypt')
            && function_exists('sodium_crypto_aead_aes256gcm_decrypt');
    }

    public static function opensslAvailable(): bool
    {
        if (!function_exists('openssl_encrypt')
            || !function_exists('openssl_decrypt')
            || !function_exists('openssl_get_cipher_methods')) {
            return false;
        }
        foreach (openssl_get_cipher_methods() as $method) {
            if (strcasecmp((string)$method, self::CIPHER) === 0) return true;
        }
        return false;
    }

    /**
     * Resolve the backend used by every encrypt/decrypt call.
     *
     * A forced backend is honoured only when that backend is actually usable;
     * an unavailable backend is never silently replaced by the other one.
     */
    public static function backend(): string
    {
        if (self::$forcedBackend !== null) {
            if (self::$forcedBackend === self::BACKEND_SODIUM) {
                return self::sodiumAvailable() ? self::BACKEND_SODIUM : self::BACKEND_UNAVAILABLE;
            }
            if (self::$forcedBackend === self::BACKEND_OPENSSL) {
                return self::opensslAvailable() ? self::BACKEND_OPENSSL : self::BACKEND_UNAVAILABLE;
            }
            return self::BACKEND_UNAVAILABLE;
        }
        if (self::sodiumAvailable()) return self::BACKEND_SODIUM;
        if (self::opensslAvailable()) return self::BACKEND_OPENSSL;
        return self::BACKEND_UNAVAILABLE;
    }

    public static function isAvailable(): bool
    {
        return self::backend() !== self::BACKEND_UNAVAILABLE;
    }

    /**
     * Force a backend for tests. Passing an unsupported name is a programming
     * error; passing null restores automatic sodium -> openssl selection.
     */
    public static function forceBackend(?string $backend): void
    {
        if ($backend !== null && $backend !== self::BACKEND_SODIUM && $backend !== self::BACKEND_OPENSSL) {
            throw new InvalidArgumentException('unsupported AES-256-GCM backend');
        }
        self::$forcedBackend = $backend;
    }

    /**
     * @return string ciphertext concatenated with the 16-byte authentication tag
     */
    public static function encrypt(string $plaintext, string $ad, string $nonce, string $key): string
    {
        if (strlen($key) !== self::KEY_BYTES) {
            throw new InvalidArgumentException('AES-256-GCM key must be 32 bytes');
        }
        if (strlen($nonce) !== self::NONCE_BYTES) {
            throw new InvalidArgumentException('AES-256-GCM nonce must be 12 bytes');
        }

        $backend = self::backend();
        if ($backend === self::BACKEND_SODIUM) {
            $cipher = sodium_crypto_aead_aes256gcm_encrypt($plaintext, $ad, $nonce, $key);
            if (!is_string($cipher) || strlen($cipher) !== strlen($plaintext) + self::TAG_BYTES) {
                throw new RuntimeException('AES-256-GCM encryption failed');
            }
            return $cipher;
        }
        if ($backend === self::BACKEND_OPENSSL) {
            $tag = '';
            $cipher = openssl_encrypt(
                $plaintext,
                self::CIPHER,
                $key,
                OPENSSL_RAW_DATA,
                $nonce,
                $tag,
                $ad,
                self::TAG_BYTES
            );
            if (!is_string($cipher) || strlen($tag) !== self::TAG_BYTES) {
                throw new RuntimeException('AES-256-GCM encryption failed');
            }
            return $cipher . $tag;
        }
        throw new RuntimeException('AES-256-GCM is unavailable');
    }

    /**
     * @param string $ciphertextWithTag ciphertext concatenated with the 16-byte tag
     * @return string|false plaintext, or false for any authentication/format failure
     */
    public static function decrypt(string $ciphertextWithTag, string $ad, string $nonce, string $key): string|false
    {
        if (strlen($key) !== self::KEY_BYTES
            || strlen($nonce) !== self::NONCE_BYTES
            || strlen($ciphertextWithTag) < self::TAG_BYTES) {
            return false;
        }

        $backend = self::backend();
        if ($backend === self::BACKEND_SODIUM) {
            $plain = sodium_crypto_aead_aes256gcm_decrypt($ciphertextWithTag, $ad, $nonce, $key);
            return is_string($plain) ? $plain : false;
        }
        if ($backend === self::BACKEND_OPENSSL) {
            $tag = substr($ciphertextWithTag, -self::TAG_BYTES);
            $cipher = substr($ciphertextWithTag, 0, -self::TAG_BYTES);
            $plain = openssl_decrypt($cipher, self::CIPHER, $key, OPENSSL_RAW_DATA, $nonce, $tag, $ad);
            return is_string($plain) ? $plain : false;
        }
        return false;
    }
}
