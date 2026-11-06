<?php

declare(strict_types=1);

final class LicenseSigner
{
    public function __construct(
        private readonly string $keyId,
        private readonly string $privateKeyFile
    ) {
        if (preg_match('/^[A-Za-z0-9._-]{1,80}$/', $keyId) !== 1) {
            throw new RuntimeException('License signing keyId is not configured');
        }
    }

    public function sign(array $payload): array
    {
        $privateKey = $this->loadPrivateKey();
        $envelope = [
            'schemaVersion' => 1,
            'keyId' => $this->keyId,
            'payload' => $payload,
        ];
        $signature = sodium_crypto_sign_detached($this->digest($envelope), $privateKey);
        $envelope['signature'] = base64_encode($signature);

        $publicKey = sodium_crypto_sign_publickey_from_secretkey($privateKey);
        $signed = $envelope;
        unset($signed['signature']);
        if (!sodium_crypto_sign_verify_detached($signature, $this->digest($signed), $publicKey)) {
            throw new RuntimeException('License signature self-check failed');
        }
        return $envelope;
    }

    public function keyId(): string
    {
        return $this->keyId;
    }

    private function loadPrivateKey(): string
    {
        if (!function_exists('sodium_crypto_sign_detached')) {
            throw new RuntimeException('PHP sodium extension is required');
        }
        $encoded = @file_get_contents($this->privateKeyFile);
        if ($encoded === false) {
            throw new RuntimeException('License signing key is unavailable');
        }
        $privateKey = base64_decode(trim($encoded), true);
        if ($privateKey === false || strlen($privateKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new RuntimeException('License signing key is invalid');
        }
        return $privateKey;
    }

    private function digest(array $value): string
    {
        return hash('sha256', $this->canonicalEncode($value), true);
    }

    public function canonicalEncode(array $value): string
    {
        return json_encode(
            $this->normalize($value, '$'),
            JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES
            | JSON_UNESCAPED_LINE_TERMINATORS
            | JSON_THROW_ON_ERROR
        );
    }

    private function normalize(mixed $value, string $path): mixed
    {
        if ($value === null || is_bool($value) || is_int($value) || is_string($value)) {
            if (is_string($value) && preg_match('//u', $value) !== 1) {
                throw new RuntimeException("Invalid UTF-8 at {$path}");
            }
            return $value;
        }
        if (is_float($value)) {
            throw new RuntimeException("Float is not supported at {$path}");
        }
        if (!is_array($value)) {
            throw new RuntimeException("Unsupported type at {$path}");
        }
        if (array_is_list($value)) {
            return array_map(fn(mixed $item, int $index): mixed => $this->normalize($item, "{$path}[{$index}]"), $value, array_keys($value));
        }
        $keys = array_keys($value);
        foreach ($keys as $key) {
            if (!is_string($key) || preg_match('/^[\x20-\x7E]+$/D', $key) !== 1) {
                throw new RuntimeException("Unsupported JSON key at {$path}");
            }
        }
        usort($keys, static fn(string $a, string $b): int => strcmp($a, $b));
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = $this->normalize($value[$key], "{$path}.{$key}");
        }
        return $out;
    }
}
