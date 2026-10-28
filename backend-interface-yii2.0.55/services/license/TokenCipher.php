<?php

declare(strict_types=1);

namespace app\services\license;

final class TokenCipher
{
    /**
     * @param array<string,string> $keys keyVersion => base64 32-byte key
     */
    public function __construct(
        private readonly array $keys,
        private readonly string $currentKeyVersion
    ) {
        if (!isset($keys[$currentKeyVersion])) {
            throw new LicenseFailure('E_TOKEN_KEY_MISSING', 'Current token encryption key is missing');
        }
        foreach ($keys as $version => $raw) {
            $key = base64_decode($raw, true);
            if ($key === false || strlen($key) !== SODIUM_CRYPTO_AEAD_AES256GCM_KEYBYTES) {
                throw new LicenseFailure('E_TOKEN_KEY_FORMAT', "Invalid token key: {$version}");
            }
        }
    }

    public function encrypt(string $plaintext): array
    {
        $version = $this->currentKeyVersion;
        $key = base64_decode($this->keys[$version], true);
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_AES256GCM_NPUBBYTES);
        $additional = 'lsf-table-qr:' . $version;
        $cipher = sodium_crypto_aead_aes256gcm_encrypt($plaintext, $additional, $nonce, $key);
        $tag = substr($cipher, -SODIUM_CRYPTO_AEAD_AES256GCM_ABYTES);
        $data = substr($cipher, 0, -SODIUM_CRYPTO_AEAD_AES256GCM_ABYTES);
        return [
            'version' => $version,
            'nonce' => base64_encode($nonce),
            'tag' => base64_encode($tag),
            'ciphertext' => base64_encode($data),
        ];
    }

    public function decrypt(array $payload): string
    {
        $version = (string)($payload['version'] ?? '');
        if (!isset($this->keys[$version])) {
            throw new LicenseFailure('E_TOKEN_KEY_UNKNOWN', 'Unknown token key version');
        }
        $key = base64_decode($this->keys[$version], true);
        $nonce = base64_decode((string)($payload['nonce'] ?? ''), true);
        $tag = base64_decode((string)($payload['tag'] ?? ''), true);
        $data = base64_decode((string)($payload['ciphertext'] ?? ''), true);
        if ($key === false || $nonce === false || $tag === false || $data === false
            || strlen($nonce) !== SODIUM_CRYPTO_AEAD_AES256GCM_NPUBBYTES
            || strlen($tag) !== SODIUM_CRYPTO_AEAD_AES256GCM_ABYTES) {
            throw new LicenseFailure('E_TOKEN_CIPHERTEXT_INVALID', 'Invalid token ciphertext');
        }
        $plain = sodium_crypto_aead_aes256gcm_decrypt(
            $data . $tag,
            'lsf-table-qr:' . $version,
            $nonce,
            $key
        );
        if ($plain === false) {
            throw new LicenseFailure('E_TOKEN_DECRYPT_FAILED', 'Token authentication failed');
        }
        return $plain;
    }
}
